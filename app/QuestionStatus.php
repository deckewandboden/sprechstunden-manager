<?php
declare(strict_types=1);
namespace SprechstundenManager;
final class QuestionStatus {
 public static function allowed(string $from,string $to): bool {
  return in_array($to,match($from){'open'=>['in_progress','closed'],'in_progress'=>['open','closed'],'closed'=>['open'],default=>[]},true);
 }
 public static function change(\PDO $db,int $org,int $id,string $from,string $to): bool {
  if (!self::allowed($from,$to)) throw new \InvalidArgumentException('Invalid status transition');
  $q=$db->prepare('UPDATE questions SET status=? WHERE organization_id=? AND id=? AND status=?');
  $q->execute([$to,$org,$id,$from]); return $q->rowCount()===1;
 }
}
