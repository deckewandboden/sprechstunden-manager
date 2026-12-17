<?php
declare(strict_types=1);
namespace SprechstundenManager;
require_once __DIR__.'/PortalStore.php';
final class PortalImages {
    const MAX_UPLOAD=10*1024*1024;
    private static function iniBytes(string $name):int {
        $raw=trim((string)ini_get($name));if($raw===''||$raw==='-1'||$raw==='0')return PHP_INT_MAX;
        $n=(int)$raw;return $n*match(strtolower(substr($raw,-1))){'g'=>1073741824,'m'=>1048576,'k'=>1024,default=>1};
    }
    public static function uploadLimit():int{return max(0,min(self::MAX_UPLOAD,self::iniBytes('upload_max_filesize'),self::iniBytes('post_max_size')===PHP_INT_MAX?PHP_INT_MAX:self::iniBytes('post_max_size')-65536));}

    public static function permitted(PortalStore $s,string $kind,int $owner):void {
        if($kind==='organization_logo'){$s->requireRole('administrator');if($owner!==$s->org)throw new PortalDenied('Unbekannte Organisation.');}
        elseif(in_array($kind,['public_avatar','internal_avatar'],true)){
            if(!$s->actor()||!empty($s->user['mfa_setup_required'])||(!$s->role('administrator')&&$s->actor()!==$owner))throw new PortalDenied('Nur eigene Bilder oder Administration.');
            if(!($u=$s->one('SELECT id FROM users WHERE organization_id=? AND id=? AND active=1',[$s->org,$owner])))throw new PortalDenied('Benutzer nicht verfügbar.');
            if($kind==='public_avatar'&&!array_intersect(['administrator','advisor'],PortalAuth::roles($s->db,$owner)))throw new PortalDenied('Öffentlicher Avatar nur für Berater oder Administratoren.');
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
    public static function save(PortalStore $s,string $kind,int $owner,string $bytes):void {
        self::permitted($s,$kind,$owner);$png=self::normalize($bytes,$kind==='internal_avatar'?768:2048);
        $s->transaction(function()use($s,$kind,$owner,$png){
            self::permitted($s,$kind,$owner);
            $s->run("INSERT INTO portal_images(organization_id,owner_id,kind,mime,image_data,updated_at) VALUES(?,?,?,'image/png',?,UTC_TIMESTAMP()) ON DUPLICATE KEY UPDATE image_data=VALUES(image_data),mime=VALUES(mime),updated_at=VALUES(updated_at)",[$s->org,$owner,$kind,$png]);
            $s->audit('image.saved',$kind,$owner);
        });
    }
    public static function remove(PortalStore $s,string $kind,int $owner):void {
        $s->transaction(function()use($s,$kind,$owner){self::permitted($s,$kind,$owner);$s->run('DELETE FROM portal_images WHERE organization_id=? AND owner_id=? AND kind=?',[$s->org,$owner,$kind]);$s->audit('image.removed',$kind,$owner);});
    }
    public static function exists(PortalStore $s,string $kind,int $owner):bool {return (bool)$s->one('SELECT owner_id FROM portal_images WHERE organization_id=? AND kind=? AND owner_id=?',[$s->org,$kind,$owner]);}
    public static function read(PortalStore $s,string $kind,int $owner):?array {
        if($kind==='organization_logo'){if($owner!==$s->org)throw new PortalDenied('Bild nicht verfügbar.');}
        elseif($kind==='public_avatar'){
            if($s->role('administrator')||$s->actor()===$owner)self::permitted($s,$kind,$owner);
            else{
                $s->requireModule('consultations');
                if(!$s->one("SELECT p.user_id FROM advisor_profiles p JOIN users u ON u.id=p.user_id AND u.active=1 JOIN user_roles ur ON ur.user_id=u.id JOIN roles r ON r.id=ur.role_id AND r.code IN ('advisor','administrator') WHERE u.organization_id=? AND p.user_id=? AND p.published=1",[$s->org,$owner]))throw new PortalDenied('Bild nicht verfügbar.');
            }
        }elseif($kind==='internal_avatar')self::permitted($s,$kind,$owner);
        else throw new PortalDenied('Bild nicht verfügbar.');
        return $s->one('SELECT mime,image_data FROM portal_images WHERE organization_id=? AND kind=? AND owner_id=?',[$s->org,$kind,$owner]);
    }
    public static function form(PortalStore $s,string $kind,int $owner,string $label,string $return=''):string {
        self::permitted($s,$kind,$owner);
        $exists=self::exists($s,$kind,$owner);$h='<div class="image-control"><h3>'.PortalView::e($label).'</h3>';
        $detail=match($kind){'internal_avatar'=>'Nur im Portal und in der Benutzerverwaltung.','public_avatar'=>'Für die Landingpage. Freigestelltes PNG oder WebP empfohlen.',default=>'Original-Logo der Organisation.'};
        $h.='<p class="muted">'.PortalView::e($detail).'</p><div class="image-preview-stage'.($kind==='organization_logo'?' logo-stage':'').'">';
        $h.=$exists?'<img class="preview-image" alt="'.PortalView::e($label).'" src="?image='.PortalView::e($kind).'&amp;owner='.$owner.'">':'<span class="muted">Kein Bild hinterlegt</span>';
        $h.='</div>';
        $hidden=['kind'=>$kind,'owner'=>$owner,'return_page'=>$return];
        if(extension_loaded('gd')){
            $h.='<form class="form image-upload-form" method="post" enctype="multipart/form-data"><input type="hidden" name="csrf" value="'.PortalView::e(Security::csrf()).'"><input type="hidden" name="action" value="image_upload">';
            foreach($hidden as $k=>$v)$h.='<input type="hidden" name="'.$k.'" value="'.PortalView::e($v).'">';
            $h.='<label>PNG, JPEG oder WebP (max. '.PortalView::e(number_format(self::uploadLimit()/1048576,1,',','.')).' MiB gemäß Serverlimit; max. 4 Megapixel)<input type="file" name="image" accept="image/png,image/jpeg,image/webp" required></label><div class="actions"><button class="save">Bild speichern</button><button type="reset" class="cancel">Abbrechen</button>'.($exists?'<button class="danger" type="submit" name="action" value="image_remove" formnovalidate data-confirm="Wirklich löschen?">Bild entfernen</button>':'').'</div></form>';
        }else {$h.='<p>Bild-Upload benötigt die PHP-Erweiterung GD.</p>';if($exists)$h.=PortalView::form('image_remove','','Bild entfernen',$hidden,true);}
        return $h.'</div>';
    }
}
