<?php
declare(strict_types=1);
namespace SM;
use PDO;
function userById(PDO $p,int $id): array {
    $u=one($p,'SELECT * FROM sm_users WHERE id=?',[$id]);if(!$u)throw new InputError('Benutzer fehlt.');return $u;
}
function counselor(PDO $p,int $id): array {
    $u=userById($p,$id);if(!(int)$u['enabled']||!in_array($u['role'],['admin','advisor'],true))throw new InputError('Berater nicht verfügbar.');return $u;
}
function saveUser(PDO $p,array $actor,array $a): int {
    needAdmin($actor);$id=integer($a,'id',0);
    $name=text($a,'name',160);$login=email($a,'login_email');$r=choice($a,'role',['admin','advisor','reader']);$enabled=checked($a,'enabled');
    $data=profileInput($a);
    if($id===(int)$actor['id']&&($r!=='admin'||!$enabled||$login!==$actor['login_email']))throw new InputError('Eigenes Administratorkonto nur über die persönlichen Einstellungen ändern; es kann nicht gesperrt/herabgestuft werden.');
    return schedulingTx($p,function()use($p,$actor,$id,$name,$login,$r,$enabled,$data,$a){
        if($id){
            $old=one($p,'SELECT * FROM sm_users WHERE id=? FOR UPDATE',[$id]);if(!$old)throw new InputError('Benutzer fehlt.');
            if((!$enabled||$r==='reader')&&(int)scalar($p,"SELECT (SELECT COUNT(*) FROM sm_sessions WHERE advisor_id=? AND status='scheduled' AND ends_at>UTC_TIMESTAMP())+(SELECT COUNT(*) FROM sm_bookings WHERE advisor_id=? AND status<>'cancelled' AND ends_at>UTC_TIMESTAMP())+(SELECT COUNT(*) FROM sm_types WHERE advisor_id=? AND enabled=1)+(SELECT COUNT(*) FROM sm_topics WHERE advisor_id=? AND enabled=1)+(SELECT COUNT(*) FROM sm_questions WHERE advisor_id=? AND status<>'done')",[$id,$id,$id,$id,$id])>0)throw new InputError('Bitte zuerst offene Termine und aktive Zuordnungen übertragen.');
            $epoch=($r!==$old['role']||$enabled!==(int)$old['enabled']||$login!==$old['login_email'])?1:0;
            run($p,'UPDATE sm_users SET name=?,login_email=?,role=?,enabled=?,auth_epoch=auth_epoch+?,company=?,job_title=?,phone=?,public_email=?,website=?,bio=?,public_contact=? WHERE id=?',array_merge([$name,$login,$r,$enabled,$epoch],array_values($data),[$id]));
            if(!empty($a['new_password'])){
                if($id===(int)$actor['id'])throw new InputError('Eigenes Passwort in Meine Einstellungen ändern.');
                $pw=password($a,'new_password');run($p,'UPDATE sm_users SET password_hash=?,auth_epoch=auth_epoch+1 WHERE id=?',[password_hash($pw,PASSWORD_DEFAULT),$id]);
            }
            audit($p,$actor,'user',$id,'updated',['name'=>[$old['name'],$name],'role'=>[$old['role'],$r],'enabled'=>[(int)$old['enabled'],$enabled],'password_reset'=>!empty($a['new_password'])]);
            return $id;
        }
        $pw=password($a,'new_password');
        run($p,'INSERT INTO sm_users(name,login_email,password_hash,role,enabled,company,job_title,phone,public_email,website,bio,public_contact) VALUES(?,?,?,?,?,?,?,?,?,?,?,?)',array_merge([$name,$login,password_hash($pw,PASSWORD_DEFAULT),$r,$enabled],array_values($data)));
        $id=(int)$p->lastInsertId();audit($p,$actor,'user',$id,'created',['name'=>$name,'role'=>$r]);return $id;
    });
}
function profileInput(array $a): array {return [
    'company'=>text($a,'company',180,false),'job_title'=>text($a,'job_title',180,false),'phone'=>text($a,'phone',60,false),'public_email'=>email($a,'public_email',false),'website'=>httpsUrl($a,'website'),'bio'=>text($a,'bio',3000,false),'public_contact'=>checked($a,'public_contact')
];}
function saveProfile(PDO $p,array $u,array $a): void {
    $id=(int)$u['id'];$d=profileInput($a);$theme=choice($a,'theme',['system','light','dark']);$name=text($a,'name',160);
    tx($p,function()use($p,$u,$d,$id,$theme,$name){
        run($p,'UPDATE sm_users SET name=?,theme=?,company=?,job_title=?,phone=?,public_email=?,website=?,bio=?,public_contact=? WHERE id=?',array_merge([$name,$theme],array_values($d),[$id]));
        audit($p,$u,'user',$id,'profile_updated',['theme'=>$theme]);
    });
}
function changePassword(PDO $p,array $u,array $a): void {
    $pw=password($a);if($pw!==($a['confirm']??null))throw new InputError('Passwörter stimmen nicht überein.');
    $old=$a['current']??'';if(!is_string($old)||strlen($old)>256||!password_verify($old,$u['password_hash']))throw new InputError('Aktuelles Passwort stimmt nicht.');
    tx($p,function()use($p,$u,$pw){$r=run($p,'UPDATE sm_users SET password_hash=?,auth_epoch=auth_epoch+1 WHERE id=? AND auth_epoch=?',[password_hash($pw,PASSWORD_DEFAULT),$u['id'],$u['auth_epoch']]);if($r->rowCount()!==1)throw new Denied('Sitzung abgelaufen.');audit($p,$u,'user',(int)$u['id'],'password_changed');});
    session_regenerate_id(true);$_SESSION['epoch']=(int)$u['auth_epoch']+1;$_SESSION['csrf']=bin2hex(random_bytes(32));
}
function deleteUser(PDO $p,array $actor,int $id): void {
    needAdmin($actor);if((int)$actor['id']===$id)throw new InputError('Eigenes Konto kann nicht gelöscht werden.');
    schedulingTx($p,function()use($p,$actor,$id){
        $old=one($p,'SELECT * FROM sm_users WHERE id=? FOR UPDATE',[$id]);if(!$old)throw new InputError('Benutzer fehlt.');
        // Restrictive references are enforced by DB. The audit FK retains actor name.
        run($p,'DELETE FROM sm_users WHERE id=?',[$id]);audit($p,$actor,'user',$id,'deleted',['name'=>$old['name']]);
    });
}
function imageUpload(array $file): string {
    if(($file['error']??UPLOAD_ERR_NO_FILE)!==UPLOAD_ERR_OK||($file['size']??0)<1||$file['size']>3000000||!is_uploaded_file($file['tmp_name']))throw new InputError('Bitte eine Bilddatei bis 3 MB auswählen.');
    $mime=(new \finfo(FILEINFO_MIME_TYPE))->file($file['tmp_name']);$extensions=['image/png'=>'png','image/jpeg'=>'jpg','image/webp'=>'webp'];
    $size=@getimagesize($file['tmp_name']);if(!isset($extensions[$mime])||!$size||$size[0]>5000||$size[1]>5000||$size[0]*$size[1]>12000000)throw new InputError('Ungültiges Bildformat oder Auflösung.');
    $dir=STORAGE.'/images';if(!is_dir($dir)&&!mkdir($dir,0700)&&!is_dir($dir))throw new \RuntimeException('Bildspeicher nicht verfügbar.');
    $name=bin2hex(random_bytes(24)).'.'.$extensions[$mime];
    if(!move_uploaded_file($file['tmp_name'],$dir.'/'.$name))throw new \RuntimeException('Bild konnte nicht gespeichert werden.');
    chmod($dir.'/'.$name,0600);return $name;
}
function imagePath(string $name): string {
    if(!preg_match('/^[a-f0-9]{48}\.(?:png|jpg|webp)$/D',$name)||!is_file(STORAGE.'/images/'.$name))throw new InputError('Bild nicht gefunden.');return STORAGE.'/images/'.$name;
}
function serveImage(string $name): never {$path=imagePath($name);$mime=['png'=>'image/png','jpg'=>'image/jpeg','webp'=>'image/webp'][pathinfo($path,PATHINFO_EXTENSION)];header('Content-Type: '.$mime);header('Content-Length: '.filesize($path));readfile($path);exit;}
function setImage(PDO $p,array $actor,int $id,string $kind,array $files,bool $remove=false): void {
    own($actor,$id);if($kind==='avatar_image'&&!admin($actor))throw new Denied('Avatar-Freigabe nur durch Administrator.');
    if(!in_array($kind,['profile_image','avatar_image'],true))throw new InputError('Unbekanntes Bild.');
    $name=$remove?'':imageUpload($files['image']??[]);
    try{tx($p,function()use($p,$actor,$id,$kind,$name){userById($p,$id);run($p,"UPDATE sm_users SET $kind=? WHERE id=?",[$name,$id]);audit($p,$actor,'user',$id,'image_updated',['kind'=>$kind,'removed'=>$name==='']);});}catch(\Throwable $e){if($name!=='')@unlink(imagePath($name));throw $e;}
    // Old images remain inaccessible until scheduled cleanup; never expose storage by URL.
}
