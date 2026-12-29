<?php
declare(strict_types=1);
namespace SprechstundenManager;
require_once __DIR__.'/CalendarRules.php';
require_once __DIR__.'/ContactInput.php';
final class MissingConsultationType extends \InvalidArgumentException {}
final class StaleConsultationType extends \InvalidArgumentException {}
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
 public const DAYS=[0=>'Sonntag',1=>'Montag',2=>'Dienstag',3=>'Mittwoch',4=>'Donnerstag',5=>'Freitag',6=>'Samstag'];
 public const DEFAULTS=['description'=>'','weekday'=>null,'start_time'=>null,'end_time'=>null,'advisor_id'=>null];
 /** Optional recommendations only; never reserve or move calendar events. */
 public static function defaults(PortalStore $s,int $id):array {
  $s->type($id);
  $row=$s->one('SELECT description,weekday,start_time,end_time,advisor_id FROM consultation_type_defaults WHERE type_id=?',[$id]);
  return self::normalizeDefaults($row?:self::DEFAULTS);
 }
 private static function normalizeDefaults(array $row):array {
  foreach(['weekday','advisor_id'] as $k)$row[$k]=$row[$k]===null?null:(int)$row[$k];
  foreach(['start_time','end_time'] as $k)$row[$k]=$row[$k]===null?null:substr($row[$k],0,5);
  return $row;
 }
 /** Read each row and its planning defaults from the same database snapshot. */
 public static function managementRows(PortalStore $s):array {
  $rows=$s->rows('SELECT t.id,t.name,t.duration_minutes,t.active,d.description,d.weekday,d.start_time,d.end_time,d.advisor_id FROM consultation_types t LEFT JOIN consultation_type_defaults d ON d.type_id=t.id WHERE t.organization_id=? ORDER BY t.name,t.id',[$s->org]);
  foreach($rows as &$row){
   $d=self::normalizeDefaults(array_intersect_key($row,self::DEFAULTS));
   $d['description']??='';
   $row['type_revision']=self::revision($row,$d);
  }
  unset($row);
  return $rows;
 }
 public static function requireRevision(PortalStore $s,int $id,string $expected):void {
  $record=$s->one('SELECT id,name,duration_minutes,active FROM consultation_types WHERE organization_id=? AND id=?',[$s->org,$id])
   ??throw new MissingConsultationType('Dieser Sprechstundentyp ist nicht mehr verfügbar.');
  if(!hash_equals(self::revision($record,self::defaults($s,$id)),$expected))
   throw new StaleConsultationType('Der Sprechstundentyp wurde inzwischen geändert. Die aktuellen Angaben wurden neu geladen. Bitte erneut prüfen.');
 }
 public static function revision(array $record,array $defaults):string {
  return hash('sha256',json_encode([(int)$record['id'],$record['name'],(int)$record['duration_minutes'],(int)$record['active'],
   $defaults['description'],$defaults['weekday'],$defaults['start_time'],$defaults['end_time'],$defaults['advisor_id']],JSON_THROW_ON_ERROR));
 }
 public static function validatedDefaults(string $description,?int $weekday,?string $start,?string $end,?int $advisor=null):array {
  $description=PortalStore::text($description,5000,false);
  if($weekday!==null&&!array_key_exists($weekday,self::DAYS))throw new \InvalidArgumentException('Ungültiger Standard-Wochentag.');
  if(($start===null)!==($end===null)||($start!==null&&(!preg_match('/^(?:[01][0-9]|2[0-3]):[0-5][0-9]$/D',$start)||!preg_match('/^(?:[01][0-9]|2[0-3]):[0-5][0-9]$/D',$end)||$start>=$end)))throw new \InvalidArgumentException('Standardzeit: Beginn und Ende vollständig angeben; Ende muss nach Beginn liegen.');
  return ['description'=>$description,'weekday'=>$weekday,'start_time'=>$start,'end_time'=>$end,'advisor_id'=>$advisor];
 }
 public static function saveDefaults(PortalStore $s,int $id,array $values):void {
  $s->requireRole('administrator');$s->type($id);
  $v=array_replace(self::DEFAULTS,$values);$d=self::validatedDefaults($v['description'],$v['weekday'],$v['start_time'],$v['end_time'],$v['advisor_id']);
  if($d['advisor_id']!==null&&!OpenConsultation::host($s,$d['advisor_id'],false)){
   // An unchanged assignment to a since-deactivated host can be retained; it is never preselected.
   if(self::defaults($s,$id)['advisor_id']!==$d['advisor_id'])throw new \InvalidArgumentException('Standardberater nicht verfügbar.');
  }
  $s->run('INSERT INTO consultation_type_defaults(type_id,description,weekday,start_time,end_time,advisor_id) VALUES(?,?,?,?,?,?) ON DUPLICATE KEY UPDATE description=VALUES(description),weekday=VALUES(weekday),start_time=VALUES(start_time),end_time=VALUES(end_time),advisor_id=VALUES(advisor_id)',[$id,...array_values($d)]);
 }
}
