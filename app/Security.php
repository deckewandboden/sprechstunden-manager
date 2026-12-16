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
        $q=$db->prepare('SELECT id,password_hash FROM users WHERE email=? AND active=1 LIMIT 2');
        $q->execute([strtolower(trim($email))]);
        $rows=$q->fetchAll();
        if (count($rows)!==1 || !password_verify($password,$rows[0]['password_hash'])) return false;
        session_regenerate_id(true);
        $_SESSION=['user_id'=>(int)$rows[0]['id'],'csrf'=>bin2hex(random_bytes(32)),'last_activity'=>time()];
        return true;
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
