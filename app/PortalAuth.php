<?php
declare(strict_types=1);
namespace SprechstundenManager;
require_once __DIR__.'/Security.php';
require_once __DIR__.'/AccountSecurity.php';
final class PortalAuth {
    public static function roles(\PDO $db,int $id,bool $activeOnly=true): array {
        $q=$db->prepare('SELECT r.code FROM roles r JOIN user_roles ur ON ur.role_id=r.id JOIN users u ON u.id=ur.user_id WHERE u.id=?'.($activeOnly?' AND u.active=1':''));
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
    private static function authenticated(int $id,int $version,bool $mfa):void {
        session_regenerate_id(true);
        $_SESSION=['user_id'=>$id,'csrf'=>bin2hex(random_bytes(32)),'last_activity'=>time(),'issued'=>time(),'version'=>$version,'mfa_verified'=>$mfa];
    }
    public static function login(\PDO $db,string $email,string $password,string $ip):bool {
        $email=strtolower(trim($email));
        if(!self::rate($db,'login-ip:'.$ip,30)||strlen($email)>254||!filter_var($email,FILTER_VALIDATE_EMAIL)||strlen($password)>72||str_contains($password,"\0"))return false;
        if(!self::rate($db,'login-account:'.$email,12))return false;
        $db->beginTransaction();
        try{
            $q=$db->prepare('SELECT id,password_hash FROM users WHERE email=? AND active=1 LIMIT 2 FOR UPDATE');
            $q->execute([$email]);$rows=$q->fetchAll();
            if(count($rows)!==1){password_hash('invalid-account-placeholder',PASSWORD_DEFAULT);$db->commit();return false;}
            if(!AccountSecurity::passwordMatches($password,$rows[0]['password_hash'])){$db->commit();return false;}
            $id=(int)$rows[0]['id'];$version=self::version($db,$id);$mfa=AccountSecurity::enabled($db,$id);$db->commit();
        }catch(\Throwable $e){if($db->inTransaction())$db->rollBack();throw $e;}
        if(!$mfa)self::authenticated($id,$version,false);
        else{
            session_regenerate_id(true);
            $_SESSION=['csrf'=>bin2hex(random_bytes(32)),'mfa_pending'=>['id'=>$id,'version'=>$version,'expires'=>time()+300,'attempts'=>0]];
        }
        return true;
    }
    public static function pending(\PDO $db):?array {
        $p=$_SESSION['mfa_pending']??null;if(!is_array($p))return null;
        $q=$db->prepare('SELECT id FROM users WHERE id=? AND active=1');$q->execute([$p['id']]);
        if($p['expires']<=time()||$p['attempts']>=5||!$q->fetchColumn()||$p['version']!==self::version($db,$p['id'])||!AccountSecurity::enabled($db,$p['id'])){
            unset($_SESSION['mfa_pending']);return null;
        }
        return $p;
    }
    public static function challenge(\PDO $db,string $code,string $ip,?string $path=null,?int $now=null):bool {
        $p=self::pending($db);if(!$p)return false;$id=$p['id'];
        $a=self::rate($db,'mfa-ip:'.$ip,25);$b=self::rate($db,'mfa-user:'.$id,10);
        if(!$a||!$b){unset($_SESSION['mfa_pending']);return false;}
        $_SESSION['mfa_pending']['attempts']++;
        $db->beginTransaction();
        try{
            AccountSecurity::passwordHashLocked($db,$id);
            if($p['version']!==self::version($db,$id)||!AccountSecurity::verifySecondLocked($db,$id,$code,$path,$now)){
                $db->rollBack();
                if($_SESSION['mfa_pending']['attempts']>=5)unset($_SESSION['mfa_pending']);
                return false;
            }
            $db->commit();
        }catch(\Throwable $e){if($db->inTransaction())$db->rollBack();throw $e;}
        self::authenticated($id,$p['version'],true);return true;
    }
    public static function user(\PDO $db):?array {
        if(!isset($_SESSION['user_id']))return null;
        $u=Security::user($db);
        if(!$u || !isset($_SESSION['issued'],$_SESSION['version']) || time()-$_SESSION['issued']>43200 || $_SESSION['version']!==self::version($db,(int)$u['id'])||(AccountSecurity::enabled($db,(int)$u['id'])&&empty($_SESSION['mfa_verified']))){$_SESSION=[];return null;}
        $u['roles']=self::roles($db,(int)$u['id']);
        if(!$u['roles']||$_SESSION['version']!==self::version($db,(int)$u['id'])){$_SESSION=[];return null;}
        $u['session_version']=$_SESSION['version'];return $u;
    }
    public static function refresh(int $id,int $version,bool $verified):void {
        if((int)($_SESSION['user_id']??0)!==$id)throw new \LogicException('Session owner mismatch');
        self::authenticated($id,$version,$verified);
    }
    public static function logout():void {
        $_SESSION=[];
        if(session_status()===PHP_SESSION_ACTIVE){$p=session_get_cookie_params();setcookie(session_name(),'', ['expires'=>time()-3600,'path'=>$p['path'],'secure'=>$p['secure'],'httponly'=>true,'samesite'=>'Lax']);session_destroy();}
    }
    public static function validatePassword(string $password):void {
        if(strlen($password)<14||strlen($password)>72||str_contains($password,"\0"))throw new \InvalidArgumentException('Das Passwort muss 14–72 Byte lang sein.');
    }
    public static function password(\PDO $db,int $id,string $old,string $new,string $code='',?int $expectedVersion=null):void {
        self::validatePassword($new);
        $db->beginTransaction();
        try{
            $hash=AccountSecurity::passwordHashLocked($db,$id);
            if($expectedVersion!==null&&$expectedVersion!==self::version($db,$id))throw new \InvalidArgumentException('Sitzung nicht mehr gültig.');
            if(!AccountSecurity::passwordMatches($old,$hash))throw new \InvalidArgumentException('Bisheriges Passwort stimmt nicht.');
            $mfa=AccountSecurity::enabled($db,$id);
            if($mfa&&!AccountSecurity::verifySecondLocked($db,$id,$code))throw new \InvalidArgumentException('Zweitfaktor ungültig oder bereits verwendet.');
            $db->prepare('UPDATE users SET password_hash=? WHERE id=?')->execute([password_hash($new,PASSWORD_DEFAULT),$id]);
            $db->prepare('DELETE FROM password_reset_tokens WHERE user_id=?')->execute([$id]);self::invalidate($db,$id);$version=self::version($db,$id);
            $db->commit();
        }catch(\Throwable $e){if($db->inTransaction())$db->rollBack();throw $e;}
        self::refresh($id,$version,$mfa);
    }
}
