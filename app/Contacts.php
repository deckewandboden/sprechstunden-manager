<?php
declare(strict_types=1);
namespace SprechstundenManager;
require_once __DIR__.'/ContactInput.php';
final class Contacts {
 public static function createOrFind(\PDO $db,int $org,string $email,string $name): int {
  $email=ContactInput::email($email); $name=ContactInput::name($name);
  $q=$db->prepare('INSERT INTO contacts (organization_id,email,display_name) VALUES (?,?,?) ON DUPLICATE KEY UPDATE id=LAST_INSERT_ID(id)');
  $q->execute([$org,$email,$name]); return (int)$db->lastInsertId();
 }
 public static function find(\PDO $db,int $org,int $id): ?array {
  $q=$db->prepare('SELECT id,email,display_name FROM contacts WHERE organization_id=? AND id=?');
  $q->execute([$org,$id]); return $q->fetch()?:null;
 }
 public static function rename(\PDO $db,int $org,int $id,string $name): void {
  $q=$db->prepare('UPDATE contacts SET display_name=? WHERE organization_id=? AND id=?');
  $q->execute([ContactInput::name($name),$org,$id]);
 }
}
