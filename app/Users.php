<?php
declare(strict_types=1);
namespace SprechstundenManager;
require_once __DIR__.'/ContactInput.php';
final class Users {
 private const ROLES=['administrator','advisor','editor','viewer'];
 public static function list(\PDO $db,int $org): array {
  $q=$db->prepare('SELECT id,email,active FROM users WHERE organization_id=? ORDER BY email,id');$q->execute([$org]);return $q->fetchAll();
 }
 public static function create(\PDO $db,int $org,string $email,string $password,string $role): int {
  $email=ContactInput::email($email);
  if(strlen($password)<14 || strlen($password)>72 || str_contains($password,"\0"))throw new \InvalidArgumentException('Das Passwort muss 14–72 UTF-8-Bytes umfassen und darf kein Nullzeichen enthalten.');
  if(!in_array($role,self::ROLES,true))throw new \InvalidArgumentException('Ungültige Rolle.');
  $own=!$db->inTransaction();
  if($own)$db->beginTransaction();
  try{
   $q=$db->prepare('SELECT id FROM organizations WHERE id=? FOR UPDATE');$q->execute([$org]);if(!$q->fetchColumn())throw new \InvalidArgumentException('Organization unavailable');
   $q=$db->prepare('INSERT INTO users (organization_id,email,password_hash) VALUES (?,?,?)');$q->execute([$org,$email,password_hash($password,PASSWORD_DEFAULT)]);$id=(int)$db->lastInsertId();
   $q=$db->prepare('INSERT INTO roles (code) VALUES (?) ON DUPLICATE KEY UPDATE id=LAST_INSERT_ID(id)');$q->execute([$role]);$rid=(int)$db->lastInsertId();
   $q=$db->prepare('INSERT INTO user_roles (user_id,role_id) VALUES (?,?)');$q->execute([$id,$rid]);if($own)$db->commit();return $id;
  }catch(\Throwable $e){if($own&&$db->inTransaction())$db->rollBack();throw $e;}
 }
 public static function setActive(\PDO $db,int $org,int $id,bool $active): bool {
  $db->beginTransaction();
  try{
   $q=$db->prepare('SELECT id FROM organizations WHERE id=? FOR UPDATE');$q->execute([$org]);if(!$q->fetchColumn()){$db->rollBack();return false;}
   $q=$db->prepare('SELECT id FROM users WHERE organization_id=? AND id=? FOR UPDATE');$q->execute([$org,$id]);if(!$q->fetchColumn()){$db->rollBack();return false;}
   if(!$active){
    $q=$db->prepare("SELECT COUNT(*) FROM users u JOIN user_roles ur ON ur.user_id=u.id JOIN roles r ON r.id=ur.role_id WHERE u.organization_id=? AND u.active=1 AND u.id<>? AND r.code='administrator'");$q->execute([$org,$id]);
    if((int)$q->fetchColumn()===0)throw new \RuntimeException('Last administrator protection');
   }
   $q=$db->prepare('UPDATE users SET active=? WHERE organization_id=? AND id=?');$q->execute([(int)$active,$org,$id]);$db->commit();return true;
  }catch(\Throwable $e){if($db->inTransaction())$db->rollBack();throw $e;}
 }
}
