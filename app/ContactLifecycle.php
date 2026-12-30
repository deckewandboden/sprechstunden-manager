<?php
declare(strict_types=1);
namespace SprechstundenManager;
require_once __DIR__.'/PortalStore.php';
final class ContactLifecycle {
    public function __construct(private PortalStore $s){}
    /** The caller is already inside the organization transaction. Preserve identity and never restore consent. */
    public static function findOrReactivate(PortalStore $s,string $email,string $name,string $company='',string $source='unknown',?int $owner=null,string $first='',string $last=''):int {
        $id=Contacts::createOrFind($s->db,$s->org,$email,$name,$company,$source,$owner,$first,$last);
        if($s->run('DELETE FROM contact_archives WHERE contact_id=?',[$id]))$s->audit('contact.returned','contact',$id);
        return $id;
    }
    /** Validate the displayed row and its archive status under the organization lock. */
    private function lockedContact(int $id,?string $revision):array {
        $s=$this->s;
        $row=$s->one('SELECT c.id,c.email,c.display_name,c.company,c.first_name,c.last_name,c.source,c.owner_user_id,c.notes,a.archived_at FROM contacts c LEFT JOIN contact_archives a ON a.contact_id=c.id WHERE c.organization_id=? AND c.id=? FOR UPDATE',[$s->org,$id]);
        if(!$row)throw new \InvalidArgumentException('Kontakt fehlt.');
        if($revision!==null&&!hash_equals(Contacts::revision($s->org,$id,$row),$revision))
            throw new \InvalidArgumentException('Kontakt oder Archivstatus wurde geändert. Bitte die aktuelle Zeile prüfen und die Aktion erneut auswählen.');
        return $row;
    }
    public function archive(int $id,?string $revision=null):void {
        $s=$this->s;$s->requireRole('administrator');$s->requireModule('contacts');
        $s->transaction(function()use($s,$id,$revision){
            $s->requireModule('contacts');
            if(PrivacyRetention::placeholder($s,$id))throw new PortalDenied('Anonymisierte Historie ist schreibgeschützt.');
            if($this->lockedContact($id,$revision)['archived_at']!==null)throw new \InvalidArgumentException('Kontakt bereits archiviert.');
            if($s->one("SELECT b.id FROM bookings b JOIN consultation_slots sl ON sl.id=b.slot_id WHERE sl.organization_id=? AND b.contact_id=? AND sl.status='booked' AND sl.ends_at>UTC_TIMESTAMP() LIMIT 1",[$s->org,$id]))throw new \InvalidArgumentException('Kontakt besitzt einen zukünftigen gebuchten Termin.');
            if($s->one("SELECT id FROM questions WHERE organization_id=? AND contact_id=? AND status<>'closed' LIMIT 1",[$s->org,$id]))throw new \InvalidArgumentException('Offene Fragen zuerst abschließen.');
            if($s->one("SELECT id FROM reminder_subscriptions WHERE contact_id=? AND status<>'revoked' LIMIT 1",[$id]))throw new \InvalidArgumentException('Einwilligungen zuerst widerrufen.');
            if($s->one("SELECT g.id FROM group_registrations g JOIN open_session_occurrences o ON o.id=g.occurrence_id WHERE g.contact_id=? AND g.status IN ('confirmed','waiting') AND o.ends_at>UTC_TIMESTAMP() LIMIT 1",[$id]))throw new \InvalidArgumentException('Kontakt besitzt eine zukünftige Gruppenanmeldung.');
            $s->run('INSERT INTO contact_archives(contact_id,actor_id) VALUES(?,?)',[$id,$s->actor()]);$s->audit('contact.archived','contact',$id);
        });
    }
    public function delete(int $id,?string $revision=null):void {
        $s=$this->s;$s->requireRole('administrator');$s->requireModule('contacts');
        $s->transaction(function()use($s,$id,$revision){
            $s->requireModule('contacts');
            if(PrivacyRetention::placeholder($s,$id))throw new PortalDenied('Anonymisierte Historie ist schreibgeschützt.');
            PrivacyRetention::requireNoHold($s,'contact',$id);
            $contact=$this->lockedContact($id,$revision);
            foreach(['bookings','questions','reminder_subscriptions','group_registrations'] as $table)if($s->one('SELECT id FROM '.$table.' WHERE contact_id=? LIMIT 1',[$id]))throw new \InvalidArgumentException('Dieser Kontakt hat verknüpfte Termine, Fragen oder Einwilligungen. Bitte archivieren, statt die Historie zu löschen.');
            foreach(["SELECT a.record_key FROM open_session_attendees a JOIN open_session_occurrences o ON o.id=a.occurrence_id JOIN open_session_plans p ON p.id=o.plan_id WHERE p.organization_id=? AND a.email=? LIMIT 1","SELECT g.id FROM group_registrations g JOIN open_session_occurrences o ON o.id=g.occurrence_id JOIN open_session_plans p ON p.id=o.plan_id WHERE p.organization_id=? AND g.email=? LIMIT 1","SELECT id FROM booking_requests WHERE organization_id=? AND email=? LIMIT 1","SELECT id FROM message_outbox WHERE organization_id=? AND recipient=? AND kind<>'password_reset' LIMIT 1"] as $query)if($s->one($query,[$s->org,$contact['email']]))throw new \InvalidArgumentException('Dieser Kontakt besitzt weitere personenbezogene Verlaufsdaten. Bitte archivieren und Aufbewahrungsregeln anwenden.');
            $s->run('DELETE FROM contact_archives WHERE contact_id=?',[$id]);$s->run('DELETE FROM contacts WHERE organization_id=? AND id=?',[$s->org,$id]);$s->audit('contact.deleted','contact',$id);
        });
    }
    public function restore(int $id,?string $revision=null):void {
        $s=$this->s;$s->requireRole('administrator');$s->requireModule('contacts');
        $s->transaction(function()use($s,$id,$revision){
            $s->requireModule('contacts');
            if(PrivacyRetention::placeholder($s,$id))throw new PortalDenied('Anonymisierte Historie ist schreibgeschützt.');
            if($this->lockedContact($id,$revision)['archived_at']===null||!$s->run('DELETE FROM contact_archives WHERE contact_id=?',[$id]))throw new \InvalidArgumentException('Archivierter Kontakt fehlt.');
            $s->audit('contact.restored','contact',$id);
        });
    }
}
