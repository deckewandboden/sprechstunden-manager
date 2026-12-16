<?php
declare(strict_types=1);
namespace SprechstundenManager;
final class BookingManagement {
 public static function list(\PDO $db,int $org,int $limit=100,int $offset=0): array {
  if($limit<1 || $limit>200 || $offset<0) throw new \InvalidArgumentException('Invalid pagination');
  $q=$db->prepare('SELECT b.id,s.starts_at,s.ends_at,s.status,c.display_name,c.email FROM bookings b JOIN consultation_slots s ON s.id=b.slot_id JOIN contacts c ON c.id=b.contact_id AND c.organization_id=s.organization_id WHERE s.organization_id=? ORDER BY s.starts_at,b.id LIMIT '.$limit.' OFFSET '.$offset);
  $q->execute([$org]); return $q->fetchAll();
 }
 public static function cancel(\PDO $db,int $org,int $booking,string $reason): bool {
  $reason=trim($reason);
  if($reason==='' || mb_strlen($reason)>190) throw new \InvalidArgumentException('Invalid cancellation reason');
  $db->beginTransaction();
  try {
   $q=$db->prepare("SELECT s.id FROM bookings b JOIN consultation_slots s ON s.id=b.slot_id WHERE b.id=? AND s.organization_id=? AND s.status='booked' FOR UPDATE");
   $q->execute([$booking,$org]); $slot=$q->fetchColumn();
   if(!$slot){$db->rollBack();return false;}
   $q=$db->prepare('INSERT INTO booking_cancellations (booking_id,organization_id,reason) VALUES (?,?,?)');
   $q->execute([$booking,$org,$reason]);
   $q=$db->prepare("UPDATE consultation_slots SET status='cancelled' WHERE id=?");
   $q->execute([$slot]); $db->commit(); return true;
  } catch(\Throwable $e){if($db->inTransaction())$db->rollBack();throw $e;}
 }
 public static function openSlots(\PDO $db,int $org,int $type,\DateTimeImmutable $from,\DateTimeImmutable $to): array {
  if($from >= $to || $to->getTimestamp()-$from->getTimestamp()>2678400) throw new \InvalidArgumentException('Invalid date range');
  $utc=new \DateTimeZone('UTC');
  $q=$db->prepare("SELECT s.id,s.starts_at,s.ends_at FROM consultation_slots s JOIN consultation_types t ON t.id=s.type_id AND t.organization_id=s.organization_id JOIN users u ON u.id=s.advisor_id AND u.organization_id=s.organization_id WHERE s.organization_id=? AND s.type_id=? AND s.status='open' AND t.active=1 AND u.active=1 AND s.starts_at>UTC_TIMESTAMP() AND s.starts_at>=? AND s.ends_at<=? ORDER BY s.starts_at,s.id LIMIT 1000");
  $q->execute([$org,$type,$from->setTimezone($utc)->format('Y-m-d H:i:s'),$to->setTimezone($utc)->format('Y-m-d H:i:s')]);return $q->fetchAll();
 }
}
