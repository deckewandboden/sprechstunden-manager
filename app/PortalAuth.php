<?php
declare(strict_types=1);
namespace SprechstundenManager;
require_once __DIR__.'/Security.php';
final class PortalAuth {
    public static function roles(\PDO $db,int $id): array {
        $q=$db->prepare('SELECT r.code FROM roles r JOIN user_roles ur ON ur.role_id=r.id JOIN users u ON u.id=ur.user_id WHERE u.active=1 AND u.id=?');
        $q->execute([$id]);$roles=$q->fetchAll(\PDO::FETCH_COLUMN);sort($roles);return $roles;
    }
    public static function version(\PDO $db,int $id): int {
        $q=$db->prepare('SELECT session_version FROM user_security WHERE user_id=?');$q->execute([$id]);return (int)($q->fetchColumn()?:1);
    }
    public static function invalidate(\PDO $db,int $id):void {
        $db->prepare('INSERT INTO user_security(user_id,session_version) VALUES(?,2) ON DUPLICATE KEY UPDATE session_version=session_version+1')->execute([$id]);
    }
    public static function rate(\PDO $db,string $key,int $max=10,int $seconds=900):bool {
        $key=hash('sha256',$key);$now=time();
        $db->prepare('INSERT INTO login_limits(bucket,window_start,attempts) VALUES(?,?,1) ON DUPLICATE KEY UPDATE attempts=IF(window_start<=?,1,LEAST(attempts+1,100000)),window_start=IF(window_start<=?,VALUES(window_start),window_start)')->execute([$key,$now,$now-$seconds,$now-$seconds]);
        $q=$db->prepare('SELECT attempts FROM login_limits WHERE bucket=?');$q->execute([$key]);return (int)$q->fetchColumn()<=$max;
    }
    public static function login(\PDO $db,string $email,string $password,string $ip):bool {
        $a=self::rate($db,'login-ip:'.$ip,30);$b=self::rate($db,'login-account:'.strtolower(trim($email)),12);
        if(!$a||!$b||strlen($email)>254||strlen($password)>72||str_contains($password,"\0"))return false;
        if(!Security::login($db,$email,$password))return false;
        $_SESSION['issued']=time();$_SESSION['version']=self::version($db,(int)$_SESSION['user_id']);return true;
    }
    public static function user(\PDO $db):?array {
        if(!isset($_SESSION['user_id']))return null;
        $u=Security::user($db);
        if(!$u || !isset($_SESSION['issued'],$_SESSION['version']) || time()-$_SESSION['issued']>43200 || $_SESSION['version']!==self::version($db,(int)$u['id'])){$_SESSION=[];return null;}
        $u['roles']=self::roles($db,(int)$u['id']);return $u;
    }
    public static function logout():void {
        $_SESSION=[];
        if(session_status()===PHP_SESSION_ACTIVE){$p=session_get_cookie_params();setcookie(session_name(),'', ['expires'=>time()-3600,'path'=>$p['path'],'secure'=>$p['secure'],'httponly'=>true,'samesite'=>'Lax']);session_destroy();}
    }
    public static function password(\PDO $db,int $id,string $old,string $new):void {
        if(strlen($new)<14||strlen($new)>72||str_contains($new,"\0"))throw new \InvalidArgumentException('Das Passwort muss 14–72 Byte lang sein.');
        $db->beginTransaction();
        try{
            $q=$db->prepare('SELECT password_hash FROM users WHERE id=? AND active=1 FOR UPDATE');$q->execute([$id]);$hash=$q->fetchColumn();
            if(!$hash||!password_verify($old,$hash))throw new \InvalidArgumentException('Bisheriges Passwort stimmt nicht.');
            $db->prepare('UPDATE users SET password_hash=? WHERE id=?')->execute([password_hash($new,PASSWORD_DEFAULT),$id]);self::invalidate($db,$id);
            $db->commit();
        }catch(\Throwable $e){if($db->inTransaction())$db->rollBack();throw $e;}
        $_SESSION['version']=self::version($db,$id);session_regenerate_id(true);
    }
}
