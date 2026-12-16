<?php
declare(strict_types=1);
namespace SprechstundenManager;
require_once __DIR__.'/CalendarRules.php';
require_once __DIR__.'/ContactInput.php';
final class Organization {
 public static function get(\PDO $db,int $id): ?array {
  $q=$db->prepare('SELECT id,name,timezone FROM organizations WHERE id=?');$q->execute([$id]);return $q->fetch()?:null;
 }
 public static function update(\PDO $db,int $id,string $name,string $timezone): void {
  $name=ContactInput::name($name);CalendarRules::timezone($timezone);
  $q=$db->prepare('UPDATE organizations SET name=?,timezone=? WHERE id=?');$q->execute([$name,$timezone,$id]);
 }
 public static function settings(\PDO $db,int $id): array {
  $q=$db->prepare('SELECT setting_key,setting_value FROM organization_settings WHERE organization_id=?');$q->execute([$id]);return $q->fetchAll(\PDO::FETCH_KEY_PAIR);
 }
 public static function saveBranding(\PDO $db,int $id,array $values): void {
  $clean=[];
  foreach($values as $key=>$value){
   if(!is_string($value))throw new \InvalidArgumentException('Invalid value');
   $clean[$key]=match($key){
    'brand_name'=>ContactInput::name($value),
    'primary_color','secondary_color'=>preg_match('/^#[0-9a-fA-F]{6}$/D',$value)?strtolower($value):throw new \InvalidArgumentException('Invalid color'),
    'theme'=>in_array($value,['light','dark','system'],true)?$value:throw new \InvalidArgumentException('Invalid theme'),
    'density'=>in_array($value,['compact','comfortable'],true)?$value:throw new \InvalidArgumentException('Invalid density'),
    default=>throw new \InvalidArgumentException('Unknown setting')
   };
  }
  $own=!$db->inTransaction();
  if($own)$db->beginTransaction();
  try{
   $q=$db->prepare('SELECT id FROM organizations WHERE id=? FOR UPDATE');$q->execute([$id]);if(!$q->fetchColumn())throw new \InvalidArgumentException('Organization unavailable');
   $q=$db->prepare('INSERT INTO organization_settings (organization_id,setting_key,setting_value) VALUES (?,?,?) ON DUPLICATE KEY UPDATE setting_value=VALUES(setting_value)');
   foreach($clean as $key=>$value)$q->execute([$id,$key,$value]);
   if($own)$db->commit();
  }catch(\Throwable $e){if($own&&$db->inTransaction())$db->rollBack();throw $e;}
 }
}
