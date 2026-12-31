<?php
declare(strict_types=1);
namespace SprechstundenManager;
require_once __DIR__.'/PortalStore.php';
final class StalePortalImage extends \InvalidArgumentException {}
final class PortalImages {
    private static function revision(PortalStore $s,string $kind,int $owner,?array $row):string {
        return hash('sha256',json_encode([$s->org,$kind,$owner,$row['file_path']??null],JSON_THROW_ON_ERROR));
    }
    private static function checkRevision(PortalStore $s,string $kind,int $owner,?string $expected):void {
        if($expected===null)return;
        $row=$s->one('SELECT file_path FROM portal_image_files WHERE organization_id=? AND kind=? AND owner_id=? FOR UPDATE',[$s->org,$kind,$owner]);
        if(!hash_equals(self::revision($s,$kind,$owner,$row?:null),$expected))throw new StalePortalImage('Das Bild wurde inzwischen geändert. Bitte prüfen Sie das aktuelle Bild vor dem Speichern oder Entfernen.');
    }
    const MAX_UPLOAD=10*1024*1024;
    const MAX_SOURCE=20*1024*1024; // locally optimized source; unchanged server decode/upload cap
    private static function iniBytes(string $name):int {
        $raw=trim((string)ini_get($name));if($raw===''||$raw==='-1'||$raw==='0')return PHP_INT_MAX;
        $n=(int)$raw;return $n*match(strtolower(substr($raw,-1))){'g'=>1073741824,'m'=>1048576,'k'=>1024,default=>1};
    }
    public static function uploadLimit(int $files=1):int{return max(0,min(self::MAX_UPLOAD,self::iniBytes('upload_max_filesize'),self::iniBytes('post_max_size')===PHP_INT_MAX?PHP_INT_MAX:intdiv(max(0,self::iniBytes('post_max_size')-65536),max(1,$files))));}

    public static function permitted(PortalStore $s,string $kind,int $owner):void {
        if(in_array($kind,['organization_logo','organization_logo_dark'],true)){$s->requireRole('administrator');if($owner!==$s->org)throw new PortalDenied('Unbekannte Organisation.');}
        elseif(in_array($kind,['public_avatar','internal_avatar'],true)){
            if(!$s->actor()||!empty($s->user['mfa_setup_required'])||(!$s->role('administrator')&&$s->actor()!==$owner))throw new PortalDenied('Nur eigene Bilder oder Administration.');
            if(!($u=$s->one('SELECT id FROM users WHERE organization_id=? AND id=?'.($s->role('administrator')?'':' AND active=1'),[$s->org,$owner])))throw new PortalDenied('Benutzer nicht verfügbar.');
            if($kind==='public_avatar'&&!array_intersect(['administrator','advisor'],PortalAuth::roles($s->db,$owner,!$s->role('administrator')))&&!($s->role('administrator')&&self::exists($s,$kind,$owner)))throw new PortalDenied('Öffentlicher Avatar nur für Berater oder Administratoren.');
        }
        else throw new \InvalidArgumentException('Ungültiger Bildtyp.');
    }
    public static function normalize(string $data,int $maxDimension=768):string {
        if(!extension_loaded('gd'))throw new \RuntimeException('GD image extension unavailable');
        if(strlen($data)>self::MAX_UPLOAD||strlen($data)<16)throw new \InvalidArgumentException('Bild darf höchstens 10 MiB groß sein.');
        $size=@getimagesizefromstring($data);
        if(!$size||!in_array($size['mime'],['image/png','image/jpeg','image/webp'],true)||$size[0]<1||$size[1]<1||$size[0]>4096||$size[1]>4096||$size[0]*$size[1]>4000000)throw new \InvalidArgumentException('Nur PNG, JPEG oder WebP bis 4 Megapixel.');
        $source=@imagecreatefromstring($data);if(!$source)throw new \InvalidArgumentException('Bilddatei beschädigt.');
        // Decode and re-encode, never serve original metadata or appended content.
        $factor=min(1,$maxDimension/max($size[0],$size[1]));$w=max(1,(int)round($size[0]*$factor));$h=max(1,(int)round($size[1]*$factor));
        $target=imagecreatetruecolor($w,$h);imagealphablending($target,false);imagesavealpha($target,true);
        imagecopyresampled($target,$source,0,0,0,0,$w,$h,$size[0],$size[1]);
        ob_start();imagepng($target,null,6);$png=ob_get_clean();imagedestroy($source);imagedestroy($target);
        if(!is_string($png)||strlen($png)>4194304)throw new \InvalidArgumentException('Bild konnte nicht verarbeitet werden.');return $png;
    }
    /** Files are stored outside the public webroot. Database contains relative paths only.
     * Each upload receives a new immutable filename so successful saves never overwrite
     * an older file before the database transaction has committed. */
    private static function path(string $relative):string {
        if(!preg_match('~^uploads/images/[1-9][0-9]*/[a-f0-9]{48}\.(?:png|jpg|webp)$~D',$relative))throw new \RuntimeException('Invalid image file path');
        $root=dirname(__DIR__).'/private';
        $current=$root;
        foreach(explode('/',$relative) as $part){
            $current.='/'.$part;
            if(is_link($current))throw new \RuntimeException('Image symlink forbidden');
        }
        return $current;
    }
    /** Check copied files without modifying or migrating legacy images. */
    public static function checkUpgradeFiles(\PDO $db):void {
        foreach($db->query('SELECT organization_id,file_path,byte_count,sha256 FROM portal_image_files') as $row){
            $path=self::path($row['file_path']);
            clearstatcache(true,$path);
            if(!str_starts_with($row['file_path'],'uploads/images/'.$row['organization_id'].'/')
                ||!is_file($path)||!is_readable($path)||filesize($path)!==(int)$row['byte_count']
                ||!hash_equals($row['sha256'],(string)hash_file('sha256',$path))){
                throw new \RuntimeException('Stored image missing or different.');
            }
        }
    }
    private static function createFile(int $org,string $bytes,string $mime):array {
        $ext=match($mime){'image/png'=>'png','image/jpeg'=>'jpg','image/webp'=>'webp',default=>throw new \RuntimeException('Invalid image MIME')};
        if($org<1||strlen($bytes)<16||strlen($bytes)>self::MAX_UPLOAD||(@getimagesizefromstring($bytes)['mime']??null)!==$mime)throw new \RuntimeException('Invalid image content');
        $relative='uploads/images/'.$org.'/'.bin2hex(random_bytes(24)).'.'.$ext;
        $path=self::path($relative);$directory=dirname($path);
        if(!is_dir($directory)&&!@mkdir($directory,0700,true)&&!is_dir($directory))throw new \RuntimeException('Image directory not writable');
        $path=self::path($relative);
        $fp=@fopen($path,'xb');if(!$fp)throw new \RuntimeException('Image file not writable');
        try{
            @chmod($path,0600);
            if(fwrite($fp,$bytes)!==strlen($bytes)||!fflush($fp)||!hash_equals(hash('sha256',$bytes),(string)hash_file('sha256',$path)))throw new \RuntimeException('Image file write failed');
        }catch(\Throwable $e){fclose($fp);@unlink($path);throw $e;}
        fclose($fp);
        return ['file_path'=>$relative,'byte_count'=>strlen($bytes),'sha256'=>hash('sha256',$bytes),'mime'=>$mime];
    }
    private static function discardUnreferenced(\PDO $db,array $paths):void {
        foreach(array_unique($paths) as $relative)try{
            $q=$db->prepare('SELECT 1 FROM portal_image_files WHERE file_path=?');$q->execute([$relative]);
            if(!$q->fetchColumn()){@unlink(self::path($relative));}
        }catch(\Throwable){/* Preserve a file if database state is uncertain. */}
    }
    /** The caller supplies file operations for an atomic database write; clean up only
     * after commit/rollback. This also covers a multi-image offer import. */
    public static function transaction(PortalStore $s,callable $work):mixed {
        $files=[];
        try{return $s->transaction(function()use($work,&$files){return $work($files);});}
        finally{self::discardUnreferenced($s->db,$files);}
    }
    public static function saveLocked(PortalStore $s,string $kind,int $owner,string $png,array &$files):void {
        self::permitted($s,$kind,$owner);
        if(!$s->db->inTransaction())throw new \LogicException('Image write requires transaction');
        $old=$s->one('SELECT file_path FROM portal_image_files WHERE organization_id=? AND kind=? AND owner_id=?',[$s->org,$kind,$owner]);
        $file=self::createFile($s->org,$png,'image/png');$files[]=$file['file_path'];
        if($old)$files[]=$old['file_path'];
        $s->run("INSERT INTO portal_image_files(organization_id,owner_id,kind,mime,file_path,byte_count,sha256,updated_at) VALUES(?,?,?,?,?,?,?,UTC_TIMESTAMP()) ON DUPLICATE KEY UPDATE file_path=VALUES(file_path),mime=VALUES(mime),byte_count=VALUES(byte_count),sha256=VALUES(sha256),updated_at=VALUES(updated_at)",[$s->org,$owner,$kind,$file['mime'],$file['file_path'],$file['byte_count'],$file['sha256']]);
        $s->audit('image.saved',$kind,$owner);
    }
    public static function save(PortalStore $s,string $kind,int $owner,string $bytes,?string $expected=null):void {
        self::permitted($s,$kind,$owner);$png=self::normalize($bytes,$kind==='internal_avatar'?768:2048);
        self::transaction($s,function(array &$files)use($s,$kind,$owner,$png,$expected){self::checkRevision($s,$kind,$owner,$expected);self::saveLocked($s,$kind,$owner,$png,$files);});
    }
    public static function remove(PortalStore $s,string $kind,int $owner,?string $expected=null):void {
        self::transaction($s,function(array &$files)use($s,$kind,$owner,$expected){
            self::permitted($s,$kind,$owner);
            self::checkRevision($s,$kind,$owner,$expected);
            $row=$s->one('SELECT file_path FROM portal_image_files WHERE organization_id=? AND owner_id=? AND kind=?',[$s->org,$owner,$kind]);
            if($row)$files[]=$row['file_path'];
            $s->run('DELETE FROM portal_image_files WHERE organization_id=? AND owner_id=? AND kind=?',[$s->org,$owner,$kind]);$s->audit('image.removed',$kind,$owner);
        });
    }
    /** Automatic, restartable transfer of pre-R08.43 binary records. Never remove a
     * legacy record without a verified file and its committed path. */
    public static function upgrade(\PDO $db):void {
        require_once __DIR__.'/Migrator.php';
        if(!$db->query("SELECT 1 FROM schema_migrations WHERE version='017_image_files.sql'")->fetchColumn())Migrator::apply($db);
        if(!$db->query('SELECT 1 FROM portal_images LIMIT 1')->fetchColumn())return;
        if((int)$db->query("SELECT GET_LOCK('sm_image_files',10)")->fetchColumn()!==1)throw new \RuntimeException('Image migration lock unavailable');
        try{
            while(true){
                $files=[];$db->beginTransaction();
                try{
                    $row=$db->query('SELECT organization_id,owner_id,kind,mime,image_data,updated_at FROM portal_images ORDER BY organization_id,owner_id,kind LIMIT 1 FOR UPDATE')->fetch();
                    if(!$row){$db->commit();break;}
                    $key=[$row['organization_id'],$row['owner_id'],$row['kind']];
                    $lock=$db->prepare('SELECT id FROM organizations WHERE id=? FOR UPDATE');$lock->execute([$row['organization_id']]);$lock->fetchColumn();
                    $check=$db->prepare('SELECT file_path FROM portal_image_files WHERE organization_id=? AND owner_id=? AND kind=?');$check->execute($key);
                    if(!$check->fetchColumn()){
                        $file=self::createFile((int)$row['organization_id'],$row['image_data'],$row['mime']);$files[]=$file['file_path'];
                        $db->prepare('INSERT INTO portal_image_files(organization_id,owner_id,kind,mime,file_path,byte_count,sha256,updated_at) VALUES(?,?,?,?,?,?,?,?)')->execute([...$key,$file['mime'],$file['file_path'],$file['byte_count'],$file['sha256'],$row['updated_at']]);
                    }
                    $db->prepare('DELETE FROM portal_images WHERE organization_id=? AND owner_id=? AND kind=?')->execute($key);
                    $db->commit();
                }catch(\Throwable $e){if($db->inTransaction())$db->rollBack();throw $e;}
                finally{self::discardUnreferenced($db,$files);}
            }
        }finally{$db->query("SELECT RELEASE_LOCK('sm_image_files')");}
    }
    public static function exists(PortalStore $s,string $kind,int $owner):bool {return (bool)$s->one('SELECT owner_id FROM portal_image_files WHERE organization_id=? AND kind=? AND owner_id=?',[$s->org,$kind,$owner]);}
    public static function read(PortalStore $s,string $kind,int $owner):?array {
        if(in_array($kind,['organization_logo','organization_logo_dark'],true)){if($owner!==$s->org)throw new PortalDenied('Bild nicht verfügbar.');}
        elseif($kind==='public_avatar'){
            if($s->role('administrator')||$s->actor()===$owner)self::permitted($s,$kind,$owner);
            else{
                $s->requireModule('consultations');
                if(!$s->one("SELECT p.user_id FROM advisor_profiles p JOIN users u ON u.id=p.user_id AND u.active=1 JOIN user_roles ur ON ur.user_id=u.id JOIN roles r ON r.id=ur.role_id AND r.code IN ('advisor','administrator') WHERE u.organization_id=? AND p.user_id=? AND p.published=1",[$s->org,$owner]))throw new PortalDenied('Bild nicht verfügbar.');
            }
        }elseif($kind==='internal_avatar')self::permitted($s,$kind,$owner);
        else throw new PortalDenied('Bild nicht verfügbar.');
        for($attempt=0;$attempt<2;$attempt++){
            $row=$s->one('SELECT mime,file_path,byte_count,sha256 FROM portal_image_files WHERE organization_id=? AND kind=? AND owner_id=?',[$s->org,$kind,$owner]);
            if(!$row)return null;
            $file=self::path($row['file_path']);
            $bytes=@file_get_contents($file);
            if(is_string($bytes)&&strlen($bytes)===(int)$row['byte_count']&&hash_equals($row['sha256'],hash('sha256',$bytes)))return ['mime'=>$row['mime'],'bytes'=>$bytes];
        }
        return null;
    }
    /** Optional images in a new-user transaction. File bytes never enter form drafts. */
    public static function creationFiles(array $uploads):array {
        $images=[];
        foreach(['internal_avatar'=>'internal_avatar_file','public_avatar'=>'public_avatar_file'] as $kind=>$field){
            $file=$uploads[$field]??null;
            if($file===null||(is_array($file)&&($file['error']??null)===UPLOAD_ERR_NO_FILE))continue;
            if(!extension_loaded('gd'))throw new \InvalidArgumentException('Bild-Upload benötigt die PHP-Erweiterung GD.');
            if(!is_array($file)||($file['error']??null)!==UPLOAD_ERR_OK||!is_int($file['size']??null)||$file['size']>self::uploadLimit()||!is_string($file['tmp_name']??null)||!is_uploaded_file($file['tmp_name']))throw new \InvalidArgumentException('Ungültiger Bild-Upload. Bitte die Bilddatei erneut auswählen.');
            $data=file_get_contents($file['tmp_name'],false,null,0,self::uploadLimit()+1);if($data===false)throw new \InvalidArgumentException('Bild nicht lesbar.');
            $images[$kind]=self::normalize($data,$kind==='internal_avatar'?768:2048);
        }
        return $images;
    }
    public static function creationCard(string $kind,string $label,string $detail,string $field):string {
        $h='<div class="dn-upload-card image-control dn-create-upload" data-image-kind="'.PortalView::e($kind).'" data-image-upload-limit="'.self::uploadLimit(2).'" data-image-source-limit="'.self::MAX_SOURCE.'"><h3>'.PortalView::e($label).'</h3><p class="muted">'.PortalView::e($detail).'</p><div class="dn-editor-image image-preview-stage"><span class="muted">Kein Bild hinterlegt</span><canvas class="local-image-preview" width="1" height="1" hidden aria-label="Vorschau der ausgewählten Bilddatei"></canvas></div>';
        if(!extension_loaded('gd'))return $h.'<p>Bild-Upload benötigt die PHP-Erweiterung GD.</p></div>';
        return $h.'<div class="dn-create-image-fields"><label class="dn-native-image-field"><span>Bilddatei</span><input type="file" name="'.PortalView::e($field).'" accept="image/png,image/jpeg,image/webp"></label><div class="dn-upload-pick"><button type="button" class="secondary-button dn-image-browse" hidden>Datei auswählen</button><button type="button" class="secondary-button dn-image-clear" hidden>Entfernen</button></div><small data-image-limit-label>PNG, JPEG oder WebP · max. '.PortalView::e(number_format(self::uploadLimit(2)/1048576,1,',','.')).' MiB · max. 4 Megapixel</small><p class="image-upload-status" role="status">Keine neue Datei ausgewählt</p></div></div>';
    }
    public static function form(PortalStore $s,string $kind,int $owner,string $label,string $return=''):string {
        self::permitted($s,$kind,$owner);
        $current=$s->one('SELECT file_path FROM portal_image_files WHERE organization_id=? AND kind=? AND owner_id=?',[$s->org,$kind,$owner]);
        $exists=(bool)$current;$accountPhoto=$kind==='internal_avatar'&&$return==='account';$isLogo=in_array($kind,['organization_logo','organization_logo_dark'],true);
        $h='<div class="image-control dn-upload-card'.($accountPhoto?' account-profile-photo':'').'" data-image-kind="'.PortalView::e($kind).'" data-image-upload-limit="'.self::uploadLimit().'" data-image-source-limit="'.self::MAX_SOURCE.'">';
        $detail=match($kind){'internal_avatar'=>'Nur im Portal und in der Benutzerverwaltung.','public_avatar'=>'Für die Landingpage. Freigestelltes PNG oder WebP empfohlen.','organization_logo_dark'=>'Optional – ohne eigenes Logo wird das Standardlogo genutzt',default=>'Logo für die Standardoberfläche'};
        $h.=$isLogo?'<div class="logo-variant-head"><strong>'.PortalView::e($label).'</strong><small>'.PortalView::e($detail).'</small></div>':'<h3>'.PortalView::e($label).'</h3><p class="muted">'.PortalView::e($detail).'</p>';
        $h.='<div class="image-preview-stage dn-editor-image'.($isLogo?' logo-stage':'').'">';
        $previewKind=$exists?$kind:($kind==='organization_logo_dark'&&self::exists($s,'organization_logo',$owner)?'organization_logo':'');
        $h.=$previewKind!==''?'<img class="preview-image" alt="'.PortalView::e($label).'" src="?image='.PortalView::e($previewKind).'&amp;owner='.$owner.'">':'<span class="muted">Kein Bild hinterlegt</span>';
        $h.='<canvas class="local-image-preview" width="1" height="1" hidden aria-label="Vorschau der ausgewählten Bilddatei"></canvas></div>';
        $hidden=['kind'=>$kind,'owner'=>$owner,'return_page'=>$return,'image_revision'=>self::revision($s,$kind,$owner,$current?:null)];
        if(extension_loaded('gd')){
            $h.='<form class="form image-upload-form" method="post" enctype="multipart/form-data"><input type="hidden" name="csrf" value="'.PortalView::e(Security::csrf()).'"><input type="hidden" name="action" value="image_upload">';
            foreach($hidden as $k=>$v)$h.='<input type="hidden" name="'.$k.'" value="'.PortalView::e($v).'">';
            $h.='<div class="portal-dropzone portal-dropzone--builder dn-upload-zone"><strong>'.($accountPhoto?'Profilbild ablegen oder auswählen':'Datei ablegen oder auswählen').'</strong><small data-image-limit-label>PNG, JPG, WebP · max. '.PortalView::e(number_format(self::uploadLimit()/1048576,1,',','.')).' MiB · 4 MP</small><label class="dn-native-image-field"><span>Bilddatei</span><input type="file" name="image" accept="image/png,image/jpeg,image/webp" required></label><div class="dn-upload-pick"><button type="button" class="secondary-button dn-image-browse" hidden>Datei auswählen</button>'.($exists?'<button class="danger'.($isLogo?' logo-remove':'').'" type="submit" name="action" value="image_remove" formnovalidate data-confirm="Wirklich löschen?"'.(($isLogo||$accountPhoto)?' aria-label="Bild entfernen"':'').'>'.(($isLogo||$accountPhoto)?'Entfernen':'Bild entfernen').'</button>':'').'</div><p class="image-upload-status" role="status">Keine neue Datei ausgewählt</p></div><div class="actions dn-upload-actions"><button type="reset" class="cancel">Abbrechen</button><button type="submit" class="save">Bild speichern</button></div></form>';
        }else {$h.='<p>Bild-Upload benötigt die PHP-Erweiterung GD.</p>';if($exists)$h.=PortalView::form('image_remove','','Bild entfernen',$hidden,true);}
        return $h.'</div>';
    }
}
