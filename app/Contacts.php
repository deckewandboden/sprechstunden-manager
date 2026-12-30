<?php
declare(strict_types=1);
namespace SprechstundenManager;
require_once __DIR__.'/ContactInput.php';
final class Contacts {
 public const SOURCES=['unknown'=>'Nicht erfasst','question'=>'Frage','booking'=>'Beratungstermin','group'=>'Sprechstunde','reminder'=>'Erinnerung','manual'=>'Manuell'];
 public static function createOrFind(\PDO $db,int $org,string $email,string $name,string $company='',string $source='unknown',?int $owner=null,string $first='',string $last=''): int {
  $email=ContactInput::email($email); $name=ContactInput::name($name); $company=ContactInput::company($company);
  if($first!==''||$last!==''){
   $first=ContactInput::name($first);$last=ContactInput::name($last);
   if(mb_strlen($first)>80||mb_strlen($last)>80||self::structuredName($first,$last)!==$name)throw new \InvalidArgumentException('Ungültiger Vor- oder Nachname.');
  }
  self::checkAssignment($db,$org,$source,$owner);
  $q=$db->prepare('INSERT INTO contacts (organization_id,email,display_name,company,source,owner_user_id,first_name,last_name) VALUES (?,?,?,?,?,?,?,?) ON DUPLICATE KEY UPDATE id=LAST_INSERT_ID(id)');
  $q->execute([$org,$email,$name,$company,$source,$owner,$first,$last]); return (int)$db->lastInsertId();
 }
 public static function revision(int $org,int $id,array $c):string {
  $fields=[$org,$id];
  foreach(['display_name','first_name','last_name','company','email','source','owner_user_id','notes','archived_at'] as $key)$fields[]=$c[$key]??null;
  return hash('sha256',json_encode($fields,JSON_THROW_ON_ERROR));
 }
 public static function find(\PDO $db,int $org,int $id): ?array {
  $q=$db->prepare('SELECT id,email,display_name,company,first_name,last_name,source,owner_user_id,notes FROM contacts WHERE organization_id=? AND id=?');
  $q->execute([$org,$id]); return $q->fetch()?:null;
 }
 private static function checkAssignment(\PDO $db,int $org,string $source,?int $owner):void {
  if(!array_key_exists($source,self::SOURCES))throw new \InvalidArgumentException('Ungültige Kontaktquelle.');
  if($owner!==null){$q=$db->prepare('SELECT id FROM users WHERE organization_id=? AND id=?');$q->execute([$org,$owner]);if(!$q->fetchColumn())throw new \InvalidArgumentException('Ungültige Zuständigkeit.');}
 }
 public static function structuredName(string $first,string $last):string{
  foreach([$first,$last] as $part)if(!mb_check_encoding($part,'UTF-8')||preg_match('/[\x00-\x1F\x7F]/u',$part))throw new \InvalidArgumentException('Ungültiger Vor- oder Nachname.');
  $first=trim($first);$last=trim($last);
  $name=trim($first.' '.$last);
  if($name===''||mb_strlen($name)>190)throw new \InvalidArgumentException('Vor- und Nachname dürfen zusammen höchstens 190 Zeichen enthalten und nicht beide leer sein.');
  return ContactInput::name($name);
 }
 public static function details(\PDO $db,int $org,int $id,string $first,string $last,string $company,string $source,?int $owner,string $notes):void{
  $old=self::find($db,$org,$id);
  if(!$old)throw new \InvalidArgumentException('Kontakt nicht gefunden.');
  $first=trim($first);$last=trim($last);
  // Legacy full names are kept as recorded unless the administrator explicitly
  // enters structured fields. Do not guess how a person's name is divided.
  if($first===''&&$last===''){
   if($old['first_name']!==''||$old['last_name']!=='')throw new \InvalidArgumentException('Bitte einen Namen eingeben.');
   $name=$old['display_name'];
  }else $name=self::structuredName($first,$last);
  $company=ContactInput::company($company);self::checkAssignment($db,$org,$source,$owner);
  if(!mb_check_encoding($notes,'UTF-8')||str_contains($notes,"\0")||mb_strlen($notes)>10000)throw new \InvalidArgumentException('Notizen dürfen höchstens 10.000 Zeichen enthalten.');
  $q=$db->prepare('UPDATE contacts SET display_name=?,first_name=?,last_name=?,company=?,source=?,owner_user_id=?,notes=? WHERE organization_id=? AND id=?');
  $q->execute([$name,$first,$last,$company,$source,$owner,trim($notes),$org,$id]);
 }
 public static function rename(\PDO $db,int $org,int $id,string $name,?string $company=null): void {
  $name=ContactInput::name($name);
  // Legacy callers must not erase company or structured names on a no-op.
  // If the old unstructured name actually changes, its old spelling must not
  // remain in the new structured fields.
  $q=$db->prepare('UPDATE contacts SET first_name=IF(BINARY display_name=BINARY ?,first_name,\'\'),last_name=IF(BINARY display_name=BINARY ?,last_name,\'\'),display_name=?'.($company!==null?',company=?':'').' WHERE organization_id=? AND id=?');
  $args=[$name,$name,$name];if($company!==null)$args[]=ContactInput::company($company);$args[]=$org;$args[]=$id;$q->execute($args);
 }
}
