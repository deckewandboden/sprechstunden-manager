<?php
declare(strict_types=1);
namespace SprechstundenManager;
require_once __DIR__.'/ContactInput.php';
final class Contacts {
 public static function createOrFind(\PDO $db,int $org,string $email,string $name,string $company=''): int {
  $email=ContactInput::email($email); $name=ContactInput::name($name); $company=ContactInput::company($company);
  $q=$db->prepare('INSERT INTO contacts (organization_id,email,display_name,company) VALUES (?,?,?,?) ON DUPLICATE KEY UPDATE id=LAST_INSERT_ID(id)');
  $q->execute([$org,$email,$name,$company]); return (int)$db->lastInsertId();
 }
 public static function find(\PDO $db,int $org,int $id): ?array {
  $q=$db->prepare('SELECT id,email,display_name,company FROM contacts WHERE organization_id=? AND id=?');
  $q->execute([$org,$id]); return $q->fetch()?:null;
 }
 public static function rename(\PDO $db,int $org,int $id,string $name,?string $company=null): void {
  $name=ContactInput::name($name);
  // A legacy caller that does not supply company must not erase it.
  if($company===null){$q=$db->prepare('UPDATE contacts SET display_name=? WHERE organization_id=? AND id=?');$q->execute([$name,$org,$id]);}
  else {$q=$db->prepare('UPDATE contacts SET display_name=?,company=? WHERE organization_id=? AND id=?');$q->execute([$name,ContactInput::company($company),$org,$id]);}
 }
}
