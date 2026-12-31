<?php
declare(strict_types=1);
namespace SprechstundenManager;
use SprechstundenManager\PortalView as V;
/** No production data is changed until a policy is explicitly saved and a preview is approved,
 * or the administrator separately enables automatic retention. All mutations share the org lock. */
final class PrivacyRetention {
    public const CATEGORIES=[
        'contacts'=>'Archivierte Kontakte','bookings'=>'Abgeschlossene Einzelberatungen',
        'questions'=>'Abgeschlossene Fragen & Antworten','groups'=>'Abgelaufene Gruppenanmeldungen',
        'consents'=>'Widerrufene Einwilligungen','attendance'=>'Teams-Anwesenheitsberichte',
        'messages'=>'Abgeschlossene Nachrichten','pending'=>'Abgelaufene unverifizierte Anfragen'
    ];
    // Legacy outbox occurrence_id is an event ID for group/announcement mail,
    // but a booking_self_changes ID for individual cancellation/rescheduling.
    // Unknown message kinds remain conservatively protected by an occurrence hold.
    private const BOOKING_CHANGE_MAIL=['booking_cancelled','booking_moved'];
    public function __construct(private PortalStore $s){}
    private function messageAttendanceHeld(array $message):bool {
        return $message['occurrence_id']!==null&&!in_array($message['kind'],self::BOOKING_CHANGE_MAIL,true)
            &&self::held($this->s,'attendance',(int)$message['occurrence_id']);
    }
    public function policy():array {
        $r=$this->s->one('SELECT * FROM privacy_policies WHERE organization_id=?',[$this->s->org]);
        return ['rules'=>array_replace(array_fill_keys(array_keys(self::CATEGORIES),0),$r?json_decode($r['rules_json'],true,16,JSON_THROW_ON_ERROR):[]),'automatic'=>(bool)($r['automatic']??false),'revision'=>(int)($r['revision']??0)];
    }
    public function save(array $rules,bool $auto):void {
        $s=$this->s;$s->requireRole('administrator');
        $clean=[];foreach(self::CATEGORIES as $key=>$label){
            $v=filter_var($rules[$key]??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>0,'max_range'=>36500]]);
            if($v===false||!isset($rules[$key]))throw new \InvalidArgumentException('Ungültige Frist für '.$label.'. 0 bedeutet keine automatische Bereinigung.');
            $clean[$key]=$v;
        }
        $s->transaction(function()use($s,$clean,$auto){
            $s->run('INSERT INTO privacy_policies(organization_id,rules_json,automatic) VALUES(?,?,?) ON DUPLICATE KEY UPDATE rules_json=VALUES(rules_json),automatic=VALUES(automatic),revision=revision+1',[$s->org,json_encode($clean,JSON_THROW_ON_ERROR),(int)$auto]);
            $s->audit('privacy.policy_updated','organization',$s->org);
        });
    }
    public static function held(PortalStore $s,string $kind,int $id):bool {
        return $s->one('SELECT entity_id FROM privacy_holds WHERE organization_id=? AND entity_kind=? AND entity_id=?',[$s->org,$kind,$id])!==null;
    }
    public static function placeholder(PortalStore $s,int $id):bool {
        return $s->one('SELECT contact_id FROM privacy_history_contacts WHERE organization_id=? AND contact_id=?',[$s->org,$id])!==null;
    }
    public static function requireNoHold(PortalStore $s,string $kind,int $id):void {
        if(self::held($s,$kind,$id))throw new \InvalidArgumentException('Dieser Datensatz unterliegt einer Löschsperre.');
    }
    private function target(string $kind,int $id):array {
        $s=$this->s;
        if($kind==='contact'){
            if(self::placeholder($s,$id))throw new \InvalidArgumentException('Statistikdatensatz nicht bearbeitbar.');
            $r=$s->one('SELECT c.*,a.archived_at FROM contacts c LEFT JOIN contact_archives a ON a.contact_id=c.id WHERE c.organization_id=? AND c.id=?',[$s->org,$id]);
        }elseif($kind==='attendance'){
            $r=$s->one('SELECT o.id,o.ends_at FROM open_session_occurrences o JOIN open_session_plans p ON p.id=o.plan_id WHERE p.organization_id=? AND o.id=? AND o.ends_at<=UTC_TIMESTAMP()',[$s->org,$id]);
        }else throw new \InvalidArgumentException('Unbekannter Datentyp.');
        return $r??throw new \InvalidArgumentException('Datensatz nicht gefunden.');
    }
    public function hold(string $kind,int $id,bool $on,string $reason=''):void {
        $s=$this->s;$s->requireRole('administrator');
        $s->transaction(function()use($s,$kind,$id,$on,$reason){
            $this->target($kind,$id);
            if($on){$reason=PortalStore::text($reason,190);$s->run('INSERT INTO privacy_holds(organization_id,entity_kind,entity_id,reason) VALUES(?,?,?,?) ON DUPLICATE KEY UPDATE reason=VALUES(reason)',[$s->org,$kind,$id,$reason]);}
            else $s->run('DELETE FROM privacy_holds WHERE organization_id=? AND entity_kind=? AND entity_id=?',[$s->org,$kind,$id]);
            $s->audit($on?'privacy.hold_set':'privacy.hold_removed',$kind,$id);
        });
    }
    private function mature(?string $date,int $days):bool {
        // A legacy zero date, a malformed string or an impossible calendar
        // date is not evidence that a retention period has elapsed.
        if($days<=0||$date===null||!preg_match('/\A[1-9]\d{3}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}\z/',$date))return false;
        $stamp=\DateTimeImmutable::createFromFormat('!Y-m-d H:i:s',$date,new \DateTimeZone('UTC'));
        return $stamp!==false&&$stamp->format('Y-m-d H:i:s')===$date&&$stamp->getTimestamp()<=time()-86400*$days;
    }
    private function lastAudit(string $kind,int $id,?string $fallback):?string {
        // IDs are globally unique inside their corresponding entity table. No notes or PII in audit.
        return $this->s->one('SELECT MAX(created_at) at_time FROM audit_events WHERE organization_id=? AND entity_type=? AND entity_id=?',[$this->s->org,$kind,$id])['at_time']??$fallback;
    }
    private function caseData(array $c):array {
        $s=$this->s;$id=(int)$c['id'];$email=$c['email'];$org=$s->org;
        return [
            'bookings'=>$s->rows("SELECT b.id,sl.starts_at,sl.ends_at,sl.status,bc.cancelled_at,g.state graph_state FROM bookings b JOIN consultation_slots sl ON sl.id=b.slot_id LEFT JOIN booking_cancellations bc ON bc.booking_id=b.id LEFT JOIN booking_graph_events g ON g.booking_id=b.id AND g.organization_id=sl.organization_id WHERE sl.organization_id=? AND b.contact_id=? ORDER BY b.id",[$org,$id]),
            'questions'=>$s->rows('SELECT id,status,created_at FROM questions WHERE organization_id=? AND contact_id=? ORDER BY id',[$org,$id]),
            'groups'=>$s->rows('SELECT g.id,g.status,g.updated_at,g.occurrence_id,g.verified_at,o.ends_at FROM group_registrations g JOIN open_session_occurrences o ON o.id=g.occurrence_id JOIN open_session_plans p ON p.id=o.plan_id WHERE p.organization_id=? AND (g.contact_id=? OR g.email=?) ORDER BY g.id',[$org,$id,$email]),
            'consents'=>$s->rows('SELECT r.id,r.status,r.consent_at FROM reminder_subscriptions r JOIN consultation_types t ON t.id=r.type_id WHERE t.organization_id=? AND r.contact_id=? ORDER BY r.id',[$org,$id]),
            'attendance'=>$s->rows('SELECT a.*,o.ends_at,r.received_at,r.report_key FROM open_session_attendees a JOIN open_session_occurrences o ON o.id=a.occurrence_id JOIN open_session_plans p ON p.id=o.plan_id JOIN open_session_reports r ON r.occurrence_id=o.id WHERE p.organization_id=? AND a.email=? ORDER BY a.occurrence_id,a.record_key',[$org,$email]),
            'messages'=>$s->rows("SELECT id,kind,state,updated_at,occurrence_id FROM message_outbox WHERE organization_id=? AND recipient=? AND kind<>'password_reset' ORDER BY id",[$org,$email]),
            'pending'=>$s->rows('SELECT id,verify_until FROM booking_requests WHERE organization_id=? AND email=? ORDER BY id',[$org,$email]),
        ];
    }
    private function bookingReady(array $r,int $days):bool {
        $s=$this->s;
            if(!$this->mature($r['ends_at'],$days)||($r['cancelled_at']!==null&&!$this->mature($r['cancelled_at'],$days)))return false;
            // Keep unresolved external writes and ambiguous SMTP transmissions for reconciliation.
            if($r['graph_state']!==null&&!in_array($r['graph_state'],['synced','deleted'],true))return false;
            if($r['status']==='cancelled'&&$r['graph_state']==='synced')return false;
            if($s->one("SELECT j.id FROM delivery_jobs j LEFT JOIN delivery_transmissions d ON d.job_id=j.id AND d.generation=j.generation WHERE j.organization_id=? AND j.booking_id=? AND (d.state IN ('sending','unknown','retry','failed') OR (j.state='pending' AND d.state IS NULL AND j.kind='cancellation')) LIMIT 1",[$s->org,$r['id']]))return false;
        return true;
    }
    /** A record is independently eligible only if its own related delivery history can
     * be anonymized too. Never discard unresolved external writes or sends. */
    private function relatedMail(string $kind,int $id,int $days):?array {
        $s=$this->s;$kinds=match($kind){
            'bookings'=>['booking_access','booking_cancelled','booking_moved'],
            'questions'=>['question_reply'],
            'registrations'=>['group_verify','group_ack','group_promoted','group_cancelled','group_event_cancelled'],
            'consents'=>['consent_confirm','consent_ack','announcement'],
        };
        $mark=implode(',',array_fill(0,count($kinds),'?'));
        $mail=$s->rows("SELECT id,kind,state,updated_at,recipient,occurrence_id FROM message_outbox WHERE organization_id=? AND entity_id=? AND recipient NOT LIKE '%@privacy.invalid' AND kind IN ($mark) ORDER BY id",[$s->org,$id,...$kinds]);
        foreach($mail as $m){
            if(!in_array($m['state'],['sent','superseded'],true)||!$this->mature($m['updated_at'],$days))return null;
            if($s->one("SELECT c.id FROM contacts c JOIN privacy_holds h ON h.organization_id=c.organization_id AND h.entity_kind='contact' AND h.entity_id=c.id WHERE c.organization_id=? AND c.email=?",[$s->org,$m['recipient']]))return null;
            if($this->messageAttendanceHeld($m))return null;
        }
        return $mail;
    }
    private function collectIndependent(array &$plan,array $rules,int &$blocked):void {
        $s=$this->s;if(!($rules['bookings']||$rules['questions']||$rules['groups']||$rules['consents']))return;
        // Scan only contacts having potentially eligible records. Full contact erasure
        // takes precedence, so a record is never counted or erased twice in one run.
        $contacts=$s->rows("SELECT c.* FROM contacts c LEFT JOIN privacy_history_contacts h ON h.contact_id=c.id WHERE c.organization_id=? AND h.contact_id IS NULL AND (EXISTS(SELECT 1 FROM bookings b JOIN consultation_slots sl ON sl.id=b.slot_id WHERE b.contact_id=c.id AND sl.ends_at<=UTC_TIMESTAMP()) OR EXISTS(SELECT 1 FROM questions q WHERE q.contact_id=c.id AND q.status='closed') OR EXISTS(SELECT 1 FROM group_registrations g JOIN open_session_occurrences o ON o.id=g.occurrence_id WHERE (g.contact_id=c.id OR g.email=c.email) AND o.ends_at<=UTC_TIMESTAMP()) OR EXISTS(SELECT 1 FROM reminder_subscriptions r WHERE r.contact_id=c.id AND r.status='revoked')) ORDER BY c.id",[$s->org]);
        foreach($contacts as $c){
            $cid=(int)$c['id'];if(isset($plan['contacts'][$cid])||self::held($s,'contact',$cid))continue;
            $d=$this->caseData($c);
            foreach(['bookings','questions','registrations','consents'] as $kind){
                $rule=$kind==='registrations'?'groups':$kind;if(!$rules[$rule]||count($plan[$kind])>=100)continue;
                foreach($d[$rule] as $r){
                    $id=(int)$r['id'];if(isset($plan[$kind][$id]))continue;
                    $eligible=match($kind){
                        'bookings'=>$this->bookingReady($r,$rules[$rule]),
                        'questions'=>$r['status']==='closed'&&$this->mature($this->lastAudit('question',$id,$r['created_at']),$rules[$rule]),
                        'registrations'=>$r['verified_at']!==null&&$r['status']!=='pending'&&($this->mature($r['ends_at'],$rules[$rule])&&$this->mature($r['updated_at'],$rules[$rule]))&&!self::held($s,'attendance',(int)$r['occurrence_id']),
                        'consents'=>$r['status']==='revoked'&&$this->mature($this->lastAudit('subscription',$id,$r['consent_at']),$rules[$rule]),
                    };
                    if(!$eligible)continue;
                    $mail=$this->relatedMail($kind,$id,$rules['messages']);if($mail===null){$blocked++;continue;}
                    $plan[$kind][$id]=['fingerprint'=>hash('sha256',serialize([$c,$r,$mail])),'mail'=>array_map('intval',array_column($mail,'id'))];
                    if(count($plan[$kind])>=100)break;
                }
            }
        }
    }
    private function caseEligible(array $c,array $rules,array $data):bool {
        $s=$this->s;$id=(int)$c['id'];
        if(!$this->mature($c['archived_at'],$rules['contacts'])||self::held($s,'contact',$id)||self::placeholder($s,$id))return false;
        foreach($data['bookings'] as $r)if(!$this->bookingReady($r,$rules['bookings']))return false;
        foreach($data['questions'] as $r)if($r['status']!=='closed'||!$this->mature($this->lastAudit('question',(int)$r['id'],$r['created_at']),$rules['questions']))return false;
        foreach($data['groups'] as $r){
            if(self::held($s,'attendance',(int)$r['occurrence_id']))return false;
            if($r['verified_at']===null){
                if(!in_array($r['status'],['expired','event_cancelled'],true)||!$this->mature($r['updated_at'],$rules['pending']))return false;
            }elseif(!($this->mature($r['ends_at'],$rules['groups'])&&$this->mature($r['updated_at'],$rules['groups'])))return false;
        }
        foreach($data['consents'] as $r)if($r['status']!=='revoked'||!$this->mature($this->lastAudit('subscription',(int)$r['id'],$r['consent_at']),$rules['consents']))return false;
        foreach($data['attendance'] as $r)if(!($this->mature($r['ends_at'],$rules['attendance'])&&$this->mature($r['received_at'],$rules['attendance']))||self::held($s,'attendance',(int)$r['occurrence_id']))return false;
        // The recipient's contact can have no other link to a held occurrence (e.g. historic announcement).
        // A complete erasure must respect the same occurrence hold as individual mail retention.
        foreach($data['messages'] as $r)if(!in_array($r['state'],['sent','superseded'],true)||!$this->mature($r['updated_at'],$rules['messages'])||$this->messageAttendanceHeld($r))return false;
        foreach($data['pending'] as $r)if(!$this->mature($r['verify_until'],$rules['pending']))return false;
        return true;
    }
    private function collect():array {
        $s=$this->s;$p=$this->policy();$r=$p['rules'];$plan=['contacts'=>[],'bookings'=>[],'questions'=>[],'registrations'=>[],'consents'=>[],'attendance'=>[],'messages'=>[],'pending'=>[],'groups'=>[]];$blocked=0;
        if($r['contacts']>0){
            foreach($s->rows('SELECT c.*,a.archived_at FROM contacts c JOIN contact_archives a ON a.contact_id=c.id LEFT JOIN privacy_history_contacts ph ON ph.contact_id=c.id WHERE c.organization_id=? AND ph.contact_id IS NULL ORDER BY c.id',[$s->org]) as $c){
                if(!$this->mature($c['archived_at'],$r['contacts']))continue;
                $data=$this->caseData($c);
                if(!$this->caseEligible($c,$r,$data)){$blocked++;continue;}
                $plan['contacts'][(int)$c['id']]=hash('sha256',serialize([$c,$data]));
                if(count($plan['contacts'])>=100)break;
            }
        }
        $this->collectIndependent($plan,$r,$blocked);
        if($r['attendance']>0)foreach($s->rows("SELECT a.occurrence_id,o.ends_at,a.received_at FROM open_session_reports a JOIN open_session_occurrences o ON o.id=a.occurrence_id JOIN open_session_plans p ON p.id=o.plan_id LEFT JOIN privacy_attendance_locked l ON l.occurrence_id=o.id AND l.organization_id=p.organization_id WHERE p.organization_id=? AND COALESCE(l.fully_redacted,0)=0 ORDER BY o.ends_at,o.id",[$s->org]) as $at){
            $id=(int)$at['occurrence_id'];if(!($this->mature($at['ends_at'],$r['attendance'])&&$this->mature($at['received_at'],$r['attendance'])))continue;
            if(self::held($s,'attendance',$id)||$s->one("SELECT a.record_key FROM open_session_attendees a JOIN contacts c ON c.organization_id=? AND c.email=a.email JOIN privacy_holds h ON h.organization_id=c.organization_id AND h.entity_kind='contact' AND h.entity_id=c.id WHERE a.occurrence_id=? LIMIT 1",[$s->org,$id])){$blocked++;continue;}
            $records=$s->rows('SELECT * FROM open_session_attendees WHERE occurrence_id=? ORDER BY record_key',[$id]);$plan['attendance'][$id]=hash('sha256',serialize([$at,$records]));if(count($plan['attendance'])>=100)break;
        }
        // Terminal messages only; preserve deduplication and status, remove message contents.
        if($r['messages']>0)foreach($s->rows("SELECT m.id,m.updated_at,m.recipient FROM message_outbox m LEFT JOIN contacts c ON c.organization_id=m.organization_id AND c.email=m.recipient LEFT JOIN privacy_holds h ON h.organization_id=c.organization_id AND h.entity_kind='contact' AND h.entity_id=c.id LEFT JOIN privacy_holds e ON e.organization_id=m.organization_id AND e.entity_kind='attendance' AND e.entity_id=m.occurrence_id AND m.kind NOT IN (?,?) WHERE m.organization_id=? AND m.state IN ('sent','superseded') AND m.kind<>'password_reset' AND m.recipient NOT LIKE '%@privacy.invalid' AND h.entity_id IS NULL AND e.entity_id IS NULL ORDER BY m.id",[...self::BOOKING_CHANGE_MAIL,$s->org]) as $m){
            if($this->mature($m['updated_at'],$r['messages']))$plan['messages'][(int)$m['id']]=hash('sha256',serialize($m));if(count($plan['messages'])>=500)break;
        }
        if($r['pending']>0){
            foreach($s->rows("SELECT b.id,b.verify_until FROM booking_requests b LEFT JOIN contacts c ON c.organization_id=b.organization_id AND c.email=b.email LEFT JOIN privacy_holds h ON h.organization_id=c.organization_id AND h.entity_kind='contact' AND h.entity_id=c.id WHERE b.organization_id=? AND h.entity_id IS NULL AND NOT EXISTS(SELECT 1 FROM message_outbox m WHERE m.organization_id=b.organization_id AND m.recipient=b.email AND m.state IN ('sending','unknown')) ORDER BY b.id",[$s->org]) as $b){if($this->mature($b['verify_until'],$r['pending']))$plan['pending'][(int)$b['id']]=$b['verify_until'];if(count($plan['pending'])>=500)break;}
            foreach($s->rows("SELECT g.id,g.updated_at FROM group_registrations g JOIN open_session_occurrences o ON o.id=g.occurrence_id JOIN open_session_plans p ON p.id=o.plan_id LEFT JOIN contacts c ON c.organization_id=p.organization_id AND c.email=g.email LEFT JOIN privacy_holds h ON h.organization_id=c.organization_id AND h.entity_kind='contact' AND h.entity_id=c.id LEFT JOIN privacy_holds e ON e.organization_id=p.organization_id AND e.entity_kind='attendance' AND e.entity_id=o.id WHERE p.organization_id=? AND g.verified_at IS NULL AND g.status IN ('expired','event_cancelled') AND h.entity_id IS NULL AND e.entity_id IS NULL AND NOT EXISTS(SELECT 1 FROM message_outbox m WHERE m.organization_id=p.organization_id AND m.recipient=g.email AND m.state IN ('sending','unknown')) ORDER BY g.id",[$s->org]) as $g){if(!isset($plan['registrations'][(int)$g['id']])&&$this->mature($g['updated_at'],$r['pending']))$plan['groups'][(int)$g['id']]=$g['updated_at'];if(count($plan['groups'])>=500)break;}
        }
        return ['plan'=>$plan,'blocked'=>$blocked,'digest'=>hash('sha256',serialize([$s->org,$p,$plan,$blocked]))];
    }
    public function preview():array {
        $this->s->requireRole('administrator');return $this->s->db->inTransaction()?$this->collect():$this->s->transaction(fn()=>$this->collect());
    }
    private function surrogate():int {
        $s=$this->s;$r=$s->one('SELECT contact_id FROM privacy_history_contacts WHERE organization_id=?',[$s->org]);
        if($r)return (int)$r['contact_id'];
        $s->run('INSERT INTO contacts(organization_id,email,display_name) VALUES(?,?,?)',[$s->org,'history-'.bin2hex(random_bytes(16)).'@privacy.invalid','Anonymisierte Historie']);$id=$s->id();
        $s->run('INSERT INTO privacy_history_contacts(organization_id,contact_id) VALUES(?,?)',[$s->org,$id]);return $id;
    }
    private function maskMail(int $id):void{
        $this->s->run("UPDATE message_outbox SET recipient=?,subject='Bereinigt',sealed_body=NULL,guard_hash=?,error_code=NULL WHERE organization_id=? AND id=? AND state IN ('sent','superseded') AND recipient NOT LIKE '%@privacy.invalid'",['mail-'.bin2hex(random_bytes(16)).'@privacy.invalid',bin2hex(random_bytes(32)),$this->s->org,$id]);
    }
    private function maskAttendance(int $id,?string $email=null):void {
        $s=$this->s;
        $rows=$s->rows('SELECT * FROM open_session_attendees WHERE occurrence_id=?'.($email!==null?' AND email=?':'').' ORDER BY seconds_attended DESC,record_key',$email!==null?[$id,$email]:[$id]);
        // Match the report grouping. Anonymous record identifiers and known
        // participant identifiers belong to independent namespaces.
        $seen=[];foreach($rows as $a){$key=$a['participant_key']??('anon:'.$a['record_key']);$s->run('DELETE FROM open_session_attendees WHERE occurrence_id=? AND record_key=?',[$id,$a['record_key']]);if(isset($seen[$key]))continue;$seen[$key]=true;
            // Preserve a count but no individual durations, intervals, identity or stable external record key.
            $s->run("INSERT INTO open_session_attendees(occurrence_id,record_key,participant_key,display_name,email,seconds_attended) VALUES(?,?,NULL,'Anonymisierte Teilnahme',NULL,0)",[$id,bin2hex(random_bytes(32))]);
        }
        $s->run('INSERT INTO privacy_attendance_locked(organization_id,occurrence_id,fully_redacted) VALUES(?,?,?) ON DUPLICATE KEY UPDATE fully_redacted=GREATEST(fully_redacted,VALUES(fully_redacted))',[$s->org,$id,$email===null?1:0]);
    }
    private function eraseBooking(int $bid,int $history):void {
        $s=$this->s;
        $s->run("UPDATE delivery_jobs SET state='cancelled' WHERE booking_id=? AND organization_id=? AND state='pending'",[$bid,$s->org]);
        $s->run('DELETE FROM booking_access WHERE booking_id=? AND organization_id=?',[$bid,$s->org]);
        $s->run('DELETE FROM booking_graph_events WHERE booking_id=? AND organization_id=?',[$bid,$s->org]);
        $s->run("UPDATE booking_cancellations SET reason='Bereinigt' WHERE booking_id=? AND organization_id=?",[$bid,$s->org]);
        $s->run('UPDATE bookings b JOIN consultation_slots sl ON sl.id=b.slot_id SET b.contact_id=? WHERE b.id=? AND sl.organization_id=?',[$history,$bid,$s->org]);
    }
    private function eraseQuestion(int $qid,int $history):void {
        $s=$this->s;$s->run('DELETE FROM question_notes WHERE question_id=?',[$qid]);$s->run('DELETE FROM question_answers WHERE question_id=?',[$qid]);
        $s->run("UPDATE questions SET contact_id=?,subject='Bereinigt',body='Bereinigt' WHERE id=? AND organization_id=?",[$history,$qid,$s->org]);
    }
    private function eraseRegistration(int $id):void {
        $this->s->run("UPDATE group_registrations SET contact_id=NULL,email=?,display_name='Anonymisierte Anmeldung',status=IF(status='pending','expired',status),verify_hash=NULL,verify_until=NULL,manage_hash=NULL,hold_seat=0,privacy_url='' WHERE id=?",['group-'.bin2hex(random_bytes(16)).'@privacy.invalid',$id]);
    }
    private function eraseConsent(int $sid):void {
        $s=$this->s;$s->run('DELETE FROM subscription_tokens WHERE subscription_id=?',[$sid]);$s->run('DELETE FROM subscription_mail_tokens WHERE subscription_id=?',[$sid]);$s->run('DELETE FROM reminder_subscriptions WHERE id=?',[$sid]);
    }
    private function eraseContact(int $id):void {
        $s=$this->s;$c=$this->target('contact',$id);$d=$this->caseData($c);
        $history=($d['bookings']||$d['questions'])?$this->surrogate():0;
        foreach($d['bookings'] as $b)$this->eraseBooking((int)$b['id'],$history);
        foreach($d['questions'] as $q)$this->eraseQuestion((int)$q['id'],$history);
        foreach($d['groups'] as $g){
            if($g['verified_at']===null)$s->run("DELETE g FROM group_registrations g JOIN open_session_occurrences o ON o.id=g.occurrence_id JOIN open_session_plans p ON p.id=o.plan_id WHERE p.organization_id=? AND g.id=? AND g.status IN ('expired','event_cancelled') AND g.verified_at IS NULL",[$s->org,$g['id']]);
            else $this->eraseRegistration((int)$g['id']);
        }
        foreach($d['consents'] as $r)$this->eraseConsent((int)$r['id']);
        foreach(array_unique(array_column($d['attendance'],'occurrence_id')) as $occurrence)$this->maskAttendance((int)$occurrence,$c['email']);
        foreach($d['messages'] as $m)$this->maskMail((int)$m['id']);
        foreach($d['pending'] as $b)$s->run('DELETE FROM booking_requests WHERE id=? AND organization_id=?',[$b['id'],$s->org]);
        $s->run('DELETE FROM contact_archives WHERE contact_id=?',[$id]);$s->run('DELETE FROM contacts WHERE id=? AND organization_id=?',[$id,$s->org]);$s->audit('privacy.contact_erased','contact',$id);
    }
    private function execute(array $snapshot):array {
        $s=$this->s;$p=$snapshot['plan'];$counts=array_map('count',$p);
        foreach(array_keys($p['contacts']) as $id)$this->eraseContact($id);
        foreach(['bookings','questions','registrations','consents'] as $kind)foreach($p[$kind] as $id=>$item){
            switch($kind){
                case 'bookings':$this->eraseBooking($id,$this->surrogate());break;
                case 'questions':$this->eraseQuestion($id,$this->surrogate());break;
                case 'registrations':$this->eraseRegistration($id);break;
                case 'consents':$this->eraseConsent($id);break;
            }
            foreach($item['mail'] as $mail)$this->maskMail($mail);
            $s->audit('privacy.'.$kind.'_redacted',$kind,$id);
        }
        foreach(array_keys($p['attendance']) as $id)$this->maskAttendance($id);
        foreach(array_keys($p['messages']) as $id)$this->maskMail($id);
        foreach(array_keys($p['pending']) as $id)$s->run('DELETE FROM booking_requests WHERE id=? AND organization_id=?',[$id,$s->org]);
        foreach(array_keys($p['groups']) as $id)$s->run("DELETE g FROM group_registrations g JOIN open_session_occurrences o ON o.id=g.occurrence_id JOIN open_session_plans p ON p.id=o.plan_id WHERE p.organization_id=? AND g.id=? AND g.status IN ('expired','event_cancelled') AND g.verified_at IS NULL",[$s->org,$id]);
        if(array_sum($counts)){$s->run('INSERT INTO privacy_runs(organization_id,actor_id,contact_count,attendance_count,message_count,pending_count,category_counts_json) VALUES(?,?,?,?,?,?,?)',[$s->org,$s->actor()?:null,$counts['contacts'],$counts['attendance'],$counts['messages'],$counts['pending']+$counts['groups'],json_encode(array_intersect_key($counts,array_flip(['bookings','questions','registrations','consents'])),JSON_THROW_ON_ERROR)]);$s->audit('privacy.retention_completed','organization',$s->org);}
        return $counts;
    }
    public function apply(string $digest,bool $approved):array {
        $s=$this->s;$s->requireRole('administrator');if(!$approved)throw new \InvalidArgumentException('Datensicherung und irreversible Bereinigung ausdrücklich bestätigen.');
        return $s->transaction(function()use($digest){$p=$this->collect();if(!hash_equals($p['digest'],$digest))throw new \InvalidArgumentException('Die Vorschau ist nicht mehr aktuell. Bitte erneut prüfen.');return $this->execute($p);});
    }
    public function automatic():array {
        $s=$this->s;if(PHP_SAPI!=='cli'||$s->user!==null)throw new PortalDenied('Nur interner Aufbewahrungsdienst.');
        return $s->transaction(fn()=>$this->policy()['automatic']?$this->execute($this->collect()):[]);
    }
    private function checkIdentity(int $id,array $c,?string $revision):void {
        if($revision!==null&&!hash_equals(Contacts::revision($this->s->org,$id,$c),$revision))
            throw new \InvalidArgumentException('Die Kontaktakte wurde geändert. Bitte die aktuellen Angaben und die Identität erneut prüfen.');
    }
    public function correct(int $id,string $name,string $email,bool $verified,?string $company=null,?string $revision=null):void {
        $s=$this->s;$s->requireRole('administrator');if(!$verified)throw new \InvalidArgumentException('Identität und neue Angaben bestätigen.');
        $name=ContactInput::name($name);$email=ContactInput::email($email);if($company!==null)$company=ContactInput::company($company);
        $s->transaction(function()use($s,$id,$name,$email,$company,$revision){
            $c=$this->target('contact',$id);$this->checkIdentity($id,$c,$revision);self::requireNoHold($s,'contact',$id);
            if($email!==$c['email']){
                $d=$this->caseData($c);
                if(array_sum(array_map('count',$d)))throw new \InvalidArgumentException('E-Mail-Änderung bei verknüpften Vorgängen erfordert eine manuelle Identitätsprüfung und Auflösung der Verknüpfungen; keine Historie wird überschrieben.');
                if($s->one('SELECT id FROM contacts WHERE organization_id=? AND email=? AND id<>?',[$s->org,$email,$id]))throw new \InvalidArgumentException('Diese E-Mail existiert bereits; keine automatische Zusammenführung.');
                // Email-only records can exist before a contact is created. Do not
                // attach them to a different person via a correction or later erase
                // them through that person's retention case.
                $destination=$this->caseData(['id'=>$id,'email'=>$email]);
                if(array_sum(array_map('count',$destination)))throw new \InvalidArgumentException('Zur neuen E-Mail-Adresse liegen bereits Vorgänge vor. Bitte die Zuordnung vor der Änderung prüfen.');
            }
            Contacts::rename($s->db,$s->org,$id,$name,$company);$s->run('UPDATE contacts SET email=? WHERE organization_id=? AND id=?',[$email,$s->org,$id]);
            $s->audit('privacy.contact_corrected','contact',$id);
        });
    }
    /** Enrich the authenticated case export without reading encrypted bodies, access
     * secrets, external meeting URLs, other participants or unrelated slot history. */
    private function exportBookings(array $rows,int $contact):array {
        $s=$this->s;
        foreach($rows as &$r){
            $id=(int)$r['id'];
            $details=$s->one('SELECT b.created_at,sl.type_id,t.name consultation_type,sl.advisor_id,bc.reason cancellation_reason,d.topic_id,d.topic_name,d.reminder_minutes,d.advisor_reminder,a.page_id,a.privacy_url,a.created_at access_created_at FROM bookings b JOIN consultation_slots sl ON sl.id=b.slot_id JOIN consultation_types t ON t.id=sl.type_id AND t.organization_id=sl.organization_id LEFT JOIN booking_cancellations bc ON bc.booking_id=b.id AND bc.organization_id=sl.organization_id LEFT JOIN booking_details d ON d.booking_id=b.id LEFT JOIN booking_access a ON a.booking_id=b.id AND a.organization_id=sl.organization_id WHERE sl.organization_id=? AND b.contact_id=? AND b.id=?',[$s->org,$contact,$id]);
            if($details===null)throw new \LogicException('Unvollständiger Datenauszug.');
            $r+=$details;
            $r['self_changes']=$s->rows('SELECT old_starts_at,new_starts_at,kind,created_at FROM booking_self_changes WHERE organization_id=? AND booking_id=? ORDER BY id',[$s->org,$id]);
            $r['deliveries']=$s->rows('SELECT j.kind,j.due_at,j.state,j.processed_at,j.generation,d.generation transmission_generation,d.state transmission_state,d.attempts,d.updated_at transmission_updated_at FROM delivery_jobs j LEFT JOIN delivery_transmissions d ON d.job_id=j.id WHERE j.organization_id=? AND j.booking_id=? ORDER BY j.id,d.generation',[$s->org,$id]);
        }
        unset($r);return $rows;
    }
    public function exportContact(int $id,bool $verified,?string $revision=null):array{
        $s=$this->s;$s->requireRole('administrator');if(!$verified)throw new \InvalidArgumentException('Identität der betroffenen Person bestätigen.');
        return $s->transaction(function()use($s,$id,$revision){
            $c=$this->target('contact',$id);$this->checkIdentity($id,$c,$revision);$r=$this->caseData($c);$questions=[];
            foreach($r['questions'] as $q){
                $qid=(int)$q['id'];
                $questions[]=[
                    'question'=>$s->one('SELECT q.id,q.type_id,t.name consultation_type,q.subject,q.body,q.status,q.created_at,topic.id topic_id,topic.name topic_name FROM questions q JOIN consultation_types t ON t.id=q.type_id AND t.organization_id=q.organization_id LEFT JOIN question_topics qt ON qt.question_id=q.id LEFT JOIN consultation_topics topic ON topic.id=qt.topic_id AND topic.organization_id=q.organization_id WHERE q.id=? AND q.organization_id=?',[$qid,$s->org]),
                    'occurrence'=>$s->one('SELECT o.id occurrence_id,o.local_date,o.starts_at,o.ends_at,o.cancelled,qo.linked_at FROM question_occurrences qo JOIN open_session_occurrences o ON o.id=qo.occurrence_id JOIN open_session_plans p ON p.id=o.plan_id WHERE qo.question_id=? AND p.organization_id=?',[$qid,$s->org]),
                    'answer'=>$s->one('SELECT draft_body,state,updated_at FROM question_answers WHERE question_id=?',[$qid]),
                    'notes'=>$s->rows('SELECT note_body,created_at FROM question_notes WHERE question_id=? ORDER BY id',[$qid])
                ];
            }
            $result=['contact'=>['name'=>$c['display_name'],'first_name'=>$c['first_name'],'last_name'=>$c['last_name'],'company'=>$c['company'],'email'=>$c['email'],'source'=>Contacts::SOURCES[$c['source']]??Contacts::SOURCES['unknown'],'owner_user_id'=>$c['owner_user_id'],'notes'=>$c['notes']??'','archived_at'=>$c['archived_at']],'bookings'=>$this->exportBookings($r['bookings'],$id),'questions'=>$questions,'group_registrations'=>$s->rows('SELECT g.id,g.occurrence_id,g.email,g.display_name,g.status,g.verified_at,g.attendance,g.privacy_url,g.requested_at,g.updated_at,o.starts_at,o.ends_at,p.type_id,t.name consultation_type FROM group_registrations g JOIN open_session_occurrences o ON o.id=g.occurrence_id JOIN open_session_plans p ON p.id=o.plan_id JOIN consultation_types t ON t.id=p.type_id AND t.organization_id=p.organization_id WHERE p.organization_id=? AND (g.contact_id=? OR g.email=?) ORDER BY g.id',[$s->org,$id,$c['email']]),'consents'=>$s->rows('SELECT r.id,r.type_id,t.name consultation_type,r.status,r.consent_at FROM reminder_subscriptions r JOIN consultation_types t ON t.id=r.type_id WHERE t.organization_id=? AND r.contact_id=? ORDER BY r.id',[$s->org,$id]),'attendance'=>$s->rows('SELECT a.occurrence_id,a.display_name,a.seconds_attended,a.first_join_at,a.last_leave_at,a.intervals_json,o.local_date,o.starts_at,o.ends_at,p.type_id,t.name consultation_type,r.meeting_start,r.meeting_end,r.received_at report_received_at FROM open_session_attendees a JOIN open_session_reports r ON r.occurrence_id=a.occurrence_id JOIN open_session_occurrences o ON o.id=a.occurrence_id JOIN open_session_plans p ON p.id=o.plan_id JOIN consultation_types t ON t.id=p.type_id AND t.organization_id=p.organization_id WHERE p.organization_id=? AND a.email=? ORDER BY o.starts_at,o.id,a.first_join_at,a.record_key',[$s->org,$c['email']]),'messages'=>$s->rows("SELECT kind,subject,state,created_at,updated_at FROM message_outbox WHERE organization_id=? AND recipient=? AND kind<>'password_reset'",[$s->org,$c['email']]),'pending_requests'=>$s->rows('SELECT id,page_id,type_id,slot_id,starts_at,email,display_name,privacy_url,verify_until,created_at FROM booking_requests WHERE organization_id=? AND email=? ORDER BY id',[$s->org,$c['email']]),'export_notes'=>'Interner Datenauszug zur Prüfung vor Weitergabe. Zugangsdaten, Hashes, Microsoft-Besprechungslinks und verschlüsselte Versandtexte mit möglichen Zugriffstoken werden nicht ausgegeben. Vor Weitergabe auf Daten Dritter prüfen.','exported_at'=>gmdate('c')];
            $s->audit('privacy.contact_exported','contact',$id);return $result;
        });
    }
    public function render(array $filters=[]):string {
        $s=$this->s;$s->requireRole('administrator');$p=$this->policy();$preview=$this->preview();$fields='';
        foreach(self::CATEGORIES as $k=>$label)$fields.='<label>'.V::e($label).' (Tage)<input type="number" min="0" max="36500" required name="days_'.$k.'" value="'.(int)$p['rules'][$k].'"></label>';
        $h=V::panel('Aufbewahrungsregeln','<p>0 = keine fristgesteuerte Bereinigung dieser Kategorie. Bestätigungslinks und Reservierungen laufen unabhängig davon ab, unverifizierte Anfragen werden nur nach der dafür freigegebenen Frist gelöscht. Abgeschlossene Vorgänge können unabhängig von einer weiterhin aktiven Kontaktakte anonymisiert werden. Die Kontaktakte selbst wird erst nach Ablauf aller zutreffenden Fristen und Abschluss aller Vorgänge gelöscht. Offene Zustellungen und Löschsperren verhindern die Bereinigung. Fristen müssen durch die Organisation freigegeben werden.</p>'.V::form('privacy_save','<div class="grid two">'.$fields.'</div>'.V::select('automatic','Automatische Ausführung per Cron',[0=>'Aus – nur manuell nach Vorschau',1=>'Ein – freigegebene Regeln ausführen'],$p['automatic']?1:0),'Regeln speichern'));
        $labels=['contacts'=>'Kontaktakten','bookings'=>'Einzelberatungen','questions'=>'Fragen & Antworten','registrations'=>'Gruppenanmeldungen','consents'=>'Einwilligungen','attendance'=>'Teams-Berichte','messages'=>'Nachrichten','pending'=>'Einzelbuchungsanfragen','groups'=>'Unverifizierte Gruppenanmeldungen'];$rows=[];foreach($preview['plan'] as $k=>$ids)$rows[]=[V::e($labels[$k]),V::e(count($ids))];
        $h.=V::panel('Vorschau der nächsten Bereinigung','<p>Nur Vorschau; keine Daten geändert. Gesperrte bzw. noch nicht bereinigungsfähige Fälle: '.(int)$preview['blocked'].'. Stapelgrenzen: 100 je Kontaktakte, Vorgangs- oder Berichtskategorie, 500 Nachrichten/Anfragen pro Lauf.</p>'.V::table(['Kategorie','Datensätze'],$rows).(array_sum(array_map('count',$preview['plan']))?V::form('privacy_apply','<label class="check"><input type="checkbox" name="approved" value="1" required> Sicherung geprüft, Fristen freigegeben und irreversible Bereinigung bestätigt.</label>','Bereinigung ausführen',['digest'=>$preview['digest']],true,'Die angezeigten Daten werden unwiderruflich bereinigt. Fortfahren?'):'<p>Keine fälligen Datensätze.</p>'));
        $holds=$s->rows('SELECT entity_kind,entity_id,reason,created_at FROM privacy_holds WHERE organization_id=? ORDER BY created_at DESC',[$s->org]);
        $rows=[];foreach($holds as $r)$rows[]=[V::e($r['entity_kind']==='contact'?'Kontakt':'Teams-Bericht'),V::e($r['entity_id']),V::e($r['reason']),V::e($r['created_at']),V::form('privacy_hold','','Sperre aufheben',['kind'=>$r['entity_kind'],'id'=>$r['entity_id'],'enabled'=>0],true)];
        $h.=V::panel('Löschsperren',V::table(['Kategorie','ID','Begründung','Zeit (UTC)','Aktionen'],$rows).V::form('privacy_hold',V::select('kind','Datentyp',['contact'=>'Kontakt','attendance'=>'Sprechstundentermin / Teams-Bericht']).V::field('id','Datensatz-ID','','number').V::field('reason','Begründung'),'Sperre setzen',['enabled'=>1]));
        // Historical cleanup records are indefinitely visible as anonymized
        // aggregate counts, regardless of the size of the processing batch.
        $table=new PortalTablePage($s);$json="IF(JSON_VALID(category_counts_json),category_counts_json,'{}')";
        $countColumns=[];foreach(['bookings','questions','registrations','consents'] as $name)$countColumns[]="CASE WHEN category_counts_json IS NOT NULL AND NOT JSON_VALID(category_counts_json) THEN NULL ELSE CAST(COALESCE(JSON_UNQUOTE(JSON_EXTRACT(".$json.",'$.".$name."')),0) AS UNSIGNED) END AS count_".$name;
        $runs='SELECT id,created_at,contact_count,attendance_count,message_count,pending_count,'.implode(',',$countColumns).' FROM privacy_runs WHERE organization_id=?';
        $h.=$table->panel('privacy','retention-history','Bereinigungsprotokoll',['Zeit (UTC)','Kontaktakten','Teams-Berichte','Nachrichten','Unverifizierte Anfragen','Einzelberatungen','Fragen','Gruppen','Einwilligungen'],$runs,
            ['x.created_at','x.contact_count','x.attendance_count','x.message_count','x.pending_count','x.count_bookings','x.count_questions','x.count_registrations','x.count_consents'],$filters,
            fn($row)=>array_map([V::class,'e'],[$row['created_at'],$row['contact_count'],$row['attendance_count'],$row['message_count'],$row['pending_count'],$row['count_bookings']??'–',$row['count_questions']??'–',$row['count_registrations']??'–',$row['count_consents']??'–']),[],'x.created_at');
        return $h.V::panel('Datensicherungen und externe Systeme','<p>Die Bereinigung betrifft diese lokale Datenbank. Microsoft 365, externe Mailarchive und vorhandene Sicherungen bleiben getrennt. Sicherungen vor Zugriff schützen, nach eigener Frist vernichten und eine Rücksicherung vor Freigabe auf bereits erfolgte Bereinigungen prüfen. Anonymisierte Statistikwerte dürfen keine Personenidentität mehr ausweisen.</p>');
    }
}
