<?php
declare(strict_types=1);
namespace SprechstundenManager;
final class Bookings {
    public static function create(\PDO $db,int $org,int $slot,int $contact): int {
        $db->beginTransaction();
        try {
            $q=$db->prepare("SELECT id FROM consultation_slots WHERE id=? AND organization_id=? AND status='open' AND starts_at>UTC_TIMESTAMP() FOR UPDATE");
            $q->execute([$slot,$org]);
            if (!$q->fetchColumn()) throw new \RuntimeException('Slot unavailable');
            $q=$db->prepare('SELECT id FROM contacts WHERE id=? AND organization_id=? FOR UPDATE');
            $q->execute([$contact,$org]);
            if (!$q->fetchColumn()) throw new \RuntimeException('Contact unavailable');
            $q=$db->prepare('INSERT INTO bookings (slot_id,contact_id) VALUES (?,?)');
            $q->execute([$slot,$contact]);
            $id=(int)$db->lastInsertId();
            $q=$db->prepare("UPDATE consultation_slots SET status='booked' WHERE id=?");
            $q->execute([$slot]);
            $db->commit();
            return $id;
        } catch (\Throwable $e) {
            if ($db->inTransaction()) $db->rollBack();
            throw $e;
        }
    }
}
