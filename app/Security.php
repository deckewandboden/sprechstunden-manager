<?php
declare(strict_types=1);
namespace SprechstundenManager;
final class Security {
    public static function start(bool $secure=true): void {
        if (session_status() === PHP_SESSION_ACTIVE) return;
        ini_set('session.use_strict_mode','1');
        ini_set('session.use_only_cookies','1');
        session_set_cookie_params(['lifetime'=>0,'path'=>'/','secure'=>$secure,'httponly'=>true,'samesite'=>'Lax']);
        if (!session_start()) throw new \RuntimeException('Session unavailable');
    }
    public static function csrf(): string {
        return $_SESSION['csrf'] ??= bin2hex(random_bytes(32));
    }
    public static function verifyCsrf(string $token): bool {
        return isset($_SESSION['csrf']) && hash_equals($_SESSION['csrf'],$token);
    }
    public static function login(\PDO $db,string $email,string $password): bool {
        // Compatibility entrypoint uses the same rate limit, MFA and session version as the portal.
        require_once __DIR__.'/PortalAuth.php';
        return PortalAuth::login($db,$email,$password,$_SERVER['REMOTE_ADDR']??'legacy-cli');
    }
    public static function user(\PDO $db): ?array {
        if (!isset($_SESSION['user_id'],$_SESSION['last_activity']) || time()-$_SESSION['last_activity']>1800) {
            $_SESSION=[]; return null;
        }
        $q=$db->prepare('SELECT id,organization_id,email FROM users WHERE id=? AND active=1');
        $q->execute([$_SESSION['user_id']]);
        $user=$q->fetch();
        if (!$user) { $_SESSION=[]; return null; }
        $_SESSION['last_activity']=time();
        return $user;
    }
    public static function hasRole(\PDO $db,int $userId,string $role): bool {
        $q=$db->prepare('SELECT 1 FROM user_roles ur JOIN roles r ON r.id=ur.role_id JOIN users u ON u.id=ur.user_id WHERE u.active=1 AND ur.user_id=? AND r.code=?');
        $q->execute([$userId,$role]);
        return (bool)$q->fetchColumn();
    }
}
