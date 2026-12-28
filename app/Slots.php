<?php
declare(strict_types=1);
namespace SprechstundenManager;
require_once __DIR__.'/PortalStore.php';
final class Slots {
    public static function create(\PDO $db,int $org,int $type,int $advisor,\DateTimeImmutable $start,\DateTimeImmutable $end): int {
        if ($end <= $start) throw new \InvalidArgumentException('Invalid interval');
        $store=new PortalStore($db,$org);
        $from=PortalStore::utc($start);
        $to=PortalStore::utc($end);
        if($to<=$from)throw new \InvalidArgumentException('Invalid interval');
        return $store->transaction(function()use($store,$db,$org,$advisor,$type,$start,$end,$from,$to){
            $q=$db->prepare('SELECT id FROM users WHERE id=? AND organization_id=? AND active=1 FOR UPDATE');
            $q->execute([$advisor,$org]);
            if (!$q->fetchColumn()) throw new \RuntimeException('Advisor unavailable');
            $q=$db->prepare('SELECT id FROM consultation_types WHERE id=? AND organization_id=? AND active=1');
            $q->execute([$type,$org]);
            if (!$q->fetchColumn()) throw new \RuntimeException('Type unavailable');
            $minutes=(new BookingPolicy($store))->get($type)['buffer_minutes'];
            $until=BookingPolicy::bufferedEnd($end,$minutes);
            if(OpenConsultation::localConflict($store,$advisor,$start,$until)!==null)
                throw new \RuntimeException('Overlapping slot');
            $q=$db->prepare('INSERT INTO consultation_slots (organization_id,type_id,advisor_id,starts_at,ends_at) VALUES (?,?,?,?,?)');
            $q->execute([$org,$type,$advisor,$from,$to]);
            $id=(int)$db->lastInsertId();
            if($minutes)$store->run('INSERT INTO slot_buffers(slot_id,minutes) VALUES(?,?)',[$id,$minutes]);
            return $id;
        });
    }
}
