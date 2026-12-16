<?php
declare(strict_types=1);
namespace SprechstundenManager;
require_once __DIR__ . '/Migrator.php';
require_once __DIR__ . '/ContactInput.php';

final class Installer {
    public static function initialize(\PDO $db, string $name, string $email, string $password): void {
        $name = ContactInput::name($name);
        $email = ContactInput::email($email);
        if ($name === '' || mb_strlen($name) > 190 || !filter_var($email, FILTER_VALIDATE_EMAIL)
            || strlen($email) > 254 || strlen($password) < 14 || strlen($password) > 72 || str_contains($password,"\0")) {
            throw new \InvalidArgumentException('Invalid installation parameters');
        }
        if ((int)$db->query("SELECT GET_LOCK('sm_install', 10)")->fetchColumn() !== 1) {
            throw new \RuntimeException('Installation lock unavailable');
        }
        try {
            $exists=(int)$db->query("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name='organizations'")->fetchColumn();
            if($exists&&(int)$db->query('SELECT COUNT(*) FROM organizations')->fetchColumn()!==0)throw new \RuntimeException('Installation already initialized');
            Migrator::apply($db);
            $db->beginTransaction();
            if ((int)$db->query('SELECT COUNT(*) FROM organizations')->fetchColumn() !== 0) {
                throw new \RuntimeException('Installation already initialized');
            }
            $db->prepare('INSERT INTO organizations (name) VALUES (?)')->execute([$name]);
            $org = $db->lastInsertId();
            $db->prepare('INSERT INTO users (organization_id,email,password_hash) VALUES (?,?,?)')
                ->execute([$org,$email,password_hash($password,PASSWORD_DEFAULT)]);
            $user = $db->lastInsertId();
            $db->exec("INSERT INTO roles (code) VALUES ('administrator') ON DUPLICATE KEY UPDATE id=LAST_INSERT_ID(id)");
            $role = $db->lastInsertId();
            $db->prepare('INSERT INTO user_roles (user_id,role_id) VALUES (?,?)')->execute([$user,$role]);
            $db->prepare("INSERT INTO audit_events (actor_id,event_code,entity_type,entity_id) VALUES (?,'installation.created','organization',?)")
                ->execute([$user,$org]);
            $db->commit();
        } catch (\Throwable $e) {
            if ($db->inTransaction()) $db->rollBack();
            throw $e;
        } finally {
            $db->query("SELECT RELEASE_LOCK('sm_install')");
        }
    }
}
