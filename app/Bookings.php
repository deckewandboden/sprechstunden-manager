<?php
declare(strict_types=1);
namespace SprechstundenManager;
require_once __DIR__.'/PortalStore.php';
final class Bookings {
    public static function create(\PDO $db,int $org,int $slot,int $contact): int {
        $store=new PortalStore($db,$org);
        return $store->transaction(function()use($store,$db,$org,$slot,$contact){
            $row=$store->one("SELECT advisor_id,starts_at,ends_at FROM consultation_slots WHERE id=? AND organization_id=? AND status='open' AND starts_at>UTC_TIMESTAMP() FOR UPDATE",[$slot,$org]);
            if(!$row||$store->one('SELECT id FROM booking_requests WHERE organization_id=? AND slot_id=? AND verify_until>UTC_TIMESTAMP() LIMIT 1',[$org,$slot]))throw new \RuntimeException('Slot unavailable');
            $start=PortalStore::fromUtc($row['starts_at']);
            $end=PortalStore::fromUtc($row['ends_at']);
            $until=BookingPolicy::bufferedEnd($end,(new BookingPolicy($store))->minutes($slot));
            if($start>=$end||OpenConsultation::localConflict($store,(int)$row['advisor_id'],$start,$until,excludeSlot:$slot)!==null)throw new \RuntimeException('Slot unavailable');
            $q=$db->prepare('SELECT id FROM contacts WHERE id=? AND organization_id=? FOR UPDATE');
            $q->execute([$contact,$org]);
            if (!$q->fetchColumn()) throw new \RuntimeException('Contact unavailable');
            $store->assertContactAvailable($contact,$start,$end);
            $q=$db->prepare('INSERT INTO bookings (slot_id,contact_id) VALUES (?,?)');
            $q->execute([$slot,$contact]);
            $id=(int)$db->lastInsertId();
            $q=$db->prepare("UPDATE consultation_slots SET status='booked' WHERE id=?");
            $q->execute([$slot]);
            return $id;
        });
    }
}
