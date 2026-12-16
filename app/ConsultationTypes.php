<?php
declare(strict_types=1);
namespace SprechstundenManager;
require_once __DIR__.'/CalendarRules.php';
require_once __DIR__.'/ContactInput.php';
final class ConsultationTypes {
 public static function create(\PDO $db,int $org,string $name,int $duration): int {
  $q=$db->prepare('INSERT INTO consultation_types (organization_id,name,duration_minutes) VALUES (?,?,?)');
  $q->execute([$org,ContactInput::name($name),CalendarRules::duration($duration)]);return (int)$db->lastInsertId();
 }
 public static function list(\PDO $db,int $org,bool $activeOnly=false): array {
  $q=$db->prepare('SELECT id,name,duration_minutes,active FROM consultation_types WHERE organization_id=?'.($activeOnly?' AND active=1':'').' ORDER BY name,id');$q->execute([$org]);return $q->fetchAll();
 }
 public static function update(\PDO $db,int $org,int $id,string $name,int $duration): void {
  $q=$db->prepare('UPDATE consultation_types SET name=?,duration_minutes=? WHERE organization_id=? AND id=?');
  $q->execute([ContactInput::name($name),CalendarRules::duration($duration),$org,$id]);
 }
 public static function setActive(\PDO $db,int $org,int $id,bool $active): void {
  $q=$db->prepare('UPDATE consultation_types SET active=? WHERE organization_id=? AND id=?');$q->execute([(int)$active,$org,$id]);
 }
}
