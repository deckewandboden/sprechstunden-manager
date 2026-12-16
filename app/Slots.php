<?php
declare(strict_types=1);
namespace SprechstundenManager;
final class Slots {
    public static function create(\PDO $db,int $org,int $type,int $advisor,\DateTimeImmutable $start,\DateTimeImmutable $end): int {
        if ($end <= $start) throw new \InvalidArgumentException('Invalid interval');
        $utc=new \DateTimeZone('UTC');
        $from=$start->setTimezone($utc)->format('Y-m-d H:i:s');
        $to=$end->setTimezone($utc)->format('Y-m-d H:i:s');
        $db->beginTransaction();
        try {
            $q=$db->prepare('SELECT id FROM users WHERE id=? AND organization_id=? AND active=1 FOR UPDATE');
            $q->execute([$advisor,$org]);
            if (!$q->fetchColumn()) throw new \RuntimeException('Advisor unavailable');
            $q=$db->prepare('SELECT id FROM consultation_types WHERE id=? AND organization_id=? AND active=1');
            $q->execute([$type,$org]);
            if (!$q->fetchColumn()) throw new \RuntimeException('Type unavailable');
            $q=$db->prepare("SELECT id FROM consultation_slots WHERE advisor_id=? AND status<>'cancelled' AND starts_at<? AND ends_at>? LIMIT 1 FOR UPDATE");
            $q->execute([$advisor,$to,$from]);
            if ($q->fetchColumn()) throw new \RuntimeException('Overlapping slot');
            $q=$db->prepare('INSERT INTO consultation_slots (organization_id,type_id,advisor_id,starts_at,ends_at) VALUES (?,?,?,?,?)');
            $q->execute([$org,$type,$advisor,$from,$to]);
            $id=(int)$db->lastInsertId();
            $db->commit();
            return $id;
        } catch (\Throwable $e) {
            if ($db->inTransaction()) $db->rollBack();
            throw $e;
        }
    }
}
