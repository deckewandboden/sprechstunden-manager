<?php
declare(strict_types=1);
namespace SprechstundenManager;
use SprechstundenManager\PortalView as V;
/** Capacity and waiting-list state belong to the occurrence, never the landingpage.
 * All mutations run under the same organization lock as planning and bookings. */
final class StaleGroupAttendance extends \InvalidArgumentException {}
final class GroupRegistration {
    public function __construct(private PortalStore $s){}
    public static function capacity(array $cfg):int{return (int)($cfg['capacity']??0);}
    public function event(int $occurrence):array {
        $s=$this->s;
        return $s->one('SELECT p.*,o.id occurrence_id,o.starts_at,o.ends_at,o.cancelled,t.name,t.active,l.published_json FROM open_session_occurrences o JOIN open_session_plans p ON p.id=o.plan_id JOIN consultation_types t ON t.id=p.type_id JOIN landing_page_records l ON l.id=p.page_id WHERE p.organization_id=? AND o.id=?',[$s->org,$occurrence])??throw new PortalDenied('Sprechstunde nicht verfügbar.');
    }
    private function available(array $e,bool $checkConflict=true):bool {
        return $this->s->enabled('consultations')&&$this->s->enabled('contacts')&&self::capacity(OpenSessionPlans::config($e))>0&&$e['status']==='planned'&&!$e['cancelled']&&$e['active']&&$e['published_json']&&in_array('appointment',LandingSections::get(json_decode($e['published_json'],true,16,JSON_THROW_ON_ERROR)),true)&&OpenConsultation::host($this->s,(int)$e['advisor_id'])&&$e['starts_at']>gmdate('Y-m-d H:i:s')&&(!$checkConflict||OpenConsultation::occurrenceConflict($this->s,$e)===null);
    }
    public function occupied(int $oid):int {
        return (int)$this->s->one("SELECT COUNT(*) n FROM group_registrations WHERE occurrence_id=? AND (status='confirmed' OR (status='pending' AND hold_seat=1 AND verify_until>UTC_TIMESTAMP()))",[$oid])['n'];
    }
    // Apply conflict checks before LIMIT. A busy guest keeps the original
    // waiting position for the next sweep without blocking other guests.
    private const READY_WAITER="g.status='waiting' AND g.contact_id IS NOT NULL AND g.verified_at IS NOT NULL
        AND NOT EXISTS(".PortalStore::CONTACT_BOOKING_SQL." AND x.organization_id=p.organization_id AND busy.contact_id=g.contact_id AND x.starts_at<o.ends_at AND x.ends_at>o.starts_at)
        AND NOT EXISTS(".PortalStore::CONTACT_GROUP_SQL." AND cgplan.organization_id=p.organization_id AND enrolled.contact_id=g.contact_id AND occ.starts_at<o.ends_at AND occ.ends_at>o.starts_at)";
    private const CANDIDATES=" FROM group_registrations g
        JOIN open_session_occurrences o ON o.id=g.occurrence_id
        JOIN open_session_plans p ON p.id=o.plan_id
        WHERE p.organization_id=? AND g.occurrence_id=?";
    /** Seats available to a new guest after eligible wait-list guests advance. */
    private function remaining(array $event):int {
        $reserved=$this->s->one("SELECT COUNT(*) n".self::CANDIDATES." AND (g.status='confirmed' OR (g.status='pending' AND g.hold_seat=1 AND g.verify_until>UTC_TIMESTAMP()) OR (".self::READY_WAITER."))",[$this->s->org,$event['occurrence_id']]);
        return max(0,self::capacity(OpenSessionPlans::config($event))-(int)$reserved['n']);
    }
    private function checkCalendar(int $contact,array $target,int $source=0):void {
        $this->s->assertContactAvailable($contact,PortalStore::fromUtc($target['starts_at']),PortalStore::fromUtc($target['ends_at']),0,$source);
    }
    private function base():?string{return MessageOutbox::base($this->s->privateConfig());}
    private function enqueue(array $r,array $e,string $kind,string $subject,string $body,string $guard):void {
        (new MessageOutbox($this->s))->queue($kind,(int)$r['id'],$r['email'],$subject,$body,$guard,(int)$e['occurrence_id'],$e['starts_at']);
    }
    private function date(array $e):string{return $e['name'].' · '.$this->s->display($e['starts_at']);}
    private function promote(array $e):void {
        $s=$this->s;$oid=(int)$e['occurrence_id'];
        $s->run("UPDATE group_registrations SET status='expired',verify_hash=NULL,hold_seat=0,updated_at=UTC_TIMESTAMP() WHERE occurrence_id=? AND status='pending' AND verify_until<=UTC_TIMESTAMP()",[$oid]);
        if(!$this->available($e)||!$this->base())return;
        $n=self::capacity(OpenSessionPlans::config($e))-$this->occupied($oid);
        if($n<=0)return;
        foreach($s->rows("SELECT g.*".self::CANDIDATES." AND ".self::READY_WAITER." ORDER BY g.verified_at,g.id LIMIT ".$n,[$s->org,$oid]) as $r){
            $s->run("UPDATE group_registrations SET status='confirmed',updated_at=UTC_TIMESTAMP() WHERE id=?",[$r['id']]);
            (new MessageOutbox($s))->promoteGroup($r,$e,$this->date($e));
            $s->audit('group.promoted','group_registration',(int)$r['id']);
        }
    }
    private static function offerRevision(array $event,?string $privacy=null):string {
        $privacy??=json_decode($event['published_json'],true,16,JSON_THROW_ON_ERROR)['privacy'];
        return hash('sha256',implode('|',[$event['page_id'],$event['type_id'],$event['occurrence_id'],
            $event['advisor_id'],$event['starts_at'],$event['ends_at'],PortalStore::legalUrl($privacy)]));
    }
    private static function checkOffer(array $event,?string $expected):void {
        if($expected!==null&&!hash_equals(self::offerRevision($event),$expected))
            throw new \InvalidArgumentException('Termin, Gastgeber oder Datenschutzhinweise wurden geändert. Bitte prüfen Sie die aktuelle Auswahl erneut.');
    }
    private function choice(array $event):string {
        $host=OpenConsultation::host($this->s,(int)$event['advisor_id']);
        $name=trim($host['public_name']??'');
        return $this->date($event).($name!==''?' · '.$name:'');
    }
    public function request(int $page,int $oid,string $email,string $name,?string $expected=null):void {
        $s=$this->s;$email=ContactInput::email($email);$name=ContactInput::name($name);
        $s->transaction(function()use($s,$page,$oid,$email,$name,$expected){
            $e=$this->event($oid);$base=$this->base();if(!$base||!$this->available($e)||(int)$e['page_id']!==$page)throw new PortalDenied('Anmeldung derzeit nicht verfügbar.');
            self::checkOffer($e,$expected);
            $cfg=$s->privateConfig();$smtp=SmtpProbe::deliverySettings($cfg);if($smtp['staging']&&strcasecmp($smtp['test_recipient'],$email)!==0)throw new PortalDenied('In dieser Testinstallation sind nur freigegebene Testadressen möglich.');
            $this->promote($e);
            // Keep each finished registration immutable. Only an ongoing attempt is unique.
            if($s->one('SELECT id FROM group_registrations WHERE occurrence_id=? AND active_email=?',[$oid,$email]))return;
            $token=bin2hex(random_bytes(32));$hash=hash('sha256',$token);$hold=(int)($this->remaining($e)>0);
            $privacy=PortalStore::legalUrl(json_decode($e['published_json'],true,16,JSON_THROW_ON_ERROR)['privacy']);
            $s->run("INSERT INTO group_registrations(occurrence_id,email,display_name,status,hold_seat,verify_hash,verify_until,privacy_url) VALUES(?,?,?,'pending',?,?,DATE_ADD(UTC_TIMESTAMP(),INTERVAL 30 MINUTE),?)",[$oid,$email,$name,$hold,$hash,$privacy]);$id=$s->id();
            $this->enqueue(['id'=>$id,'email'=>$email],$e,'group_verify','Anmeldung bestätigen',$this->date($e)."\nBestätigen Sie Ihre Adresse innerhalb von 30 Minuten:\n".$base.'?group=confirm#'.$token,$hash);
            $s->audit('group.requested','group_registration',$id);
        });
    }
    private function token(string $token,string $column):array {
        if(!preg_match('/^[a-f0-9]{64}$/D',$token)||!in_array($column,['verify_hash','manage_hash'],true))throw new PortalDenied('Link ungültig oder abgelaufen.');
        return $this->s->one('SELECT g.* FROM group_registrations g JOIN open_session_occurrences o ON o.id=g.occurrence_id JOIN open_session_plans p ON p.id=o.plan_id WHERE p.organization_id=? AND g.'.$column.'=?',[$this->s->org,hash('sha256',$token)])??throw new PortalDenied('Link ungültig oder abgelaufen.');
    }
    public function confirm(string $token):string {
        $s=$this->s;
        return $s->transaction(function()use($s,$token){
            $r=$this->token($token,'verify_hash');$e=$this->event((int)$r['occurrence_id']);$base=$this->base();
            if(!$base||!$this->available($e)||$r['status']!=='pending'||$r['verify_until']<=gmdate('Y-m-d H:i:s'))throw new PortalDenied('Link ungültig oder abgelaufen.');
            if($r['privacy_url']!==PortalStore::legalUrl(json_decode($e['published_json'],true,16,JSON_THROW_ON_ERROR)['privacy']))throw new PortalDenied('Die Datenschutzhinweise wurden geändert. Bitte neu anmelden.');
            $this->promote($e);$status=($r['hold_seat']||$this->remaining($e)>0)?'confirmed':'waiting';
            $manage=bin2hex(random_bytes(32));$hash=hash('sha256',$manage);
            $contact=ContactLifecycle::findOrReactivate($s,$r['email'],$r['display_name'],'','group',(int)$e['advisor_id']);
            if($status==='confirmed')$this->checkCalendar($contact,$e);
            // Promotion may have consumed an expiring hold. Check the database clock
            // again on the final write and roll back all changes on a stale token.
            if($s->run("UPDATE group_registrations SET contact_id=?,status=?,hold_seat=0,verify_hash=NULL,verify_until=NULL,manage_hash=?,verified_at=UTC_TIMESTAMP(),updated_at=UTC_TIMESTAMP() WHERE id=? AND status='pending' AND verify_hash=? AND verify_until>UTC_TIMESTAMP() AND UTC_TIMESTAMP()<?",[$contact,$status,$hash,$r['id'],$r['verify_hash'],$e['starts_at']])!==1)
                throw new PortalDenied('Link ungültig oder abgelaufen.');
            $this->enqueue($r,$e,'group_ack',$status==='confirmed'?'Anmeldung bestätigt':'Warteliste bestätigt',$this->date($e)."\n".($status==='confirmed'?'Ihr Platz ist reserviert.':'Sie stehen auf der Warteliste.')."\nIhr persönlicher Verwaltungslink:\n".$base.'?group=manage#'.$manage,$hash);
            $s->audit('group.verified','group_registration',(int)$r['id']);return $manage;
        });
    }
    public function manage(string $token):array {
        $r=$this->token($token,'manage_hash');$e=$this->event((int)$r['occurrence_id']);
        if($e['ends_at']<gmdate('Y-m-d H:i:s',time()-30*86400))throw new PortalDenied('Verwaltungslink abgelaufen.');
        $r['event']=$e;$r['join']='';
        if($r['status']==='confirmed'&&$this->s->enabled('consultations')&&$e['status']==='planned'&&!$e['cancelled']&&$e['active']&&$e['published_json']&&OpenConsultation::host($this->s,(int)$e['advisor_id'])&&in_array('appointment',LandingSections::get(json_decode($e['published_json'],true,16,JSON_THROW_ON_ERROR)),true)&&$e['starts_at']<=gmdate('Y-m-d H:i:s')&&$e['ends_at']>gmdate('Y-m-d H:i:s')&&OpenConsultation::occurrenceConflict($this->s,$e)===null)$r['join']=OpenSessionGraphSync::link($this->s,(int)$e['occurrence_id'],OpenSessionPlans::config($e));
        return $r;
    }
    private static function sourceRevision(array $r,array $event):string {
        return hash('sha256',implode('|',[$r['id'],$r['status'],$r['occurrence_id'],$event['advisor_id'],$event['starts_at'],$event['ends_at']]));
    }
    private static function checkSource(array $r,array $event,?string $expected):void {
        if($expected!==null&&!hash_equals(self::sourceRevision($r,$event),$expected))
            throw new \InvalidArgumentException('Ihre Anmeldung oder der bisherige Termin hat sich geändert. Bitte prüfen Sie den aktuellen Status erneut.');
    }
    public function cancel(string $token,?string $source=null):void {
        $s=$this->s;$s->transaction(function()use($s,$token,$source){$r=$this->token($token,'manage_hash');$e=$this->event((int)$r['occurrence_id']);if($r['status']==='cancelled')return;self::checkSource($r,$e,$source);if(!in_array($r['status'],['confirmed','waiting'],true)||$e['starts_at']<=gmdate('Y-m-d H:i:s'))throw new PortalDenied('Absage nicht mehr möglich.');$s->run("UPDATE group_registrations SET status='cancelled',updated_at=UTC_TIMESTAMP() WHERE id=?",[$r['id']]);$this->enqueue($r,$e,'group_cancelled','Anmeldung abgesagt',$this->date($e)."\nIhre Anmeldung wurde abgesagt.",$r['manage_hash']);$this->promote($e);$s->audit('group.cancelled','group_registration',(int)$r['id']);});
    }
    /** Only independent future occurrences of the same published offering are eligible.
     * Moving a registration never releases its old seat until the new seat is secured.
     * The old record remains as cancelled history and the new record receives a new token. */
    private function moveOptions(array $r,array $e,array &$revisions):array {
        $s=$this->s;if(!in_array($r['status'],['confirmed','waiting'],true)||!$this->available($e,false)||!$this->base()||!$r['contact_id']||!$r['verified_at'])return [];
        $out=[];
        // Limit the displayed choices, not the candidates examined. Full or otherwise
        // unavailable occurrences must not hide a later genuinely available seat.
        $after=['1000-01-01 00:00:00',0];
        do{
            $batch=$s->rows("SELECT o.id,o.starts_at FROM open_session_occurrences o JOIN open_session_plans p ON p.id=o.plan_id WHERE p.organization_id=? AND p.type_id=? AND p.page_id=? AND p.status='planned' AND o.cancelled=0 AND o.id<>? AND o.starts_at>UTC_TIMESTAMP() AND NOT EXISTS(SELECT 1 FROM group_registrations g WHERE g.occurrence_id=o.id AND g.active_email=? AND (g.status<>'pending' OR g.verify_until IS NULL OR g.verify_until>UTC_TIMESTAMP())) AND (o.starts_at>? OR (o.starts_at=? AND o.id>?)) ORDER BY o.starts_at,o.id LIMIT 100",[$s->org,$e['type_id'],$e['page_id'],$e['occurrence_id'],$r['email'],$after[0],$after[0],$after[1]]);
            foreach($batch as $candidate){
                $after=[$candidate['starts_at'],(int)$candidate['id']];
                $target=$this->event((int)$candidate['id']);
                if(!$this->available($target)||!$this->remaining($target))continue;
                try{$this->checkCalendar((int)$r['contact_id'],$target,(int)$r['id']);}catch(\InvalidArgumentException){continue;}
                if(PortalStore::legalUrl(json_decode($target['published_json'],true,16,JSON_THROW_ON_ERROR)['privacy'])!==$r['privacy_url'])continue;
                $out[(int)$target['occurrence_id']]=$this->choice($target);
                $revisions['group_target_'.$target['occurrence_id']]=self::offerRevision($target);
                if(count($out)>=100)break 2;
            }
        }while(count($batch)===100);
        return $out;
    }
    public function move(string $token,int $targetId,?string $expected=null,?string $source=null):string {
        $s=$this->s;return $s->transaction(function()use($s,$token,$targetId,$expected,$source){
            $r=$this->token($token,'manage_hash');$old=$this->event((int)$r['occurrence_id']);self::checkSource($r,$old,$source);$target=$this->event($targetId);$base=$this->base();
            if(!$base||!$this->available($old,false)||!$this->available($target)||!in_array($r['status'],['confirmed','waiting'],true)||$targetId===(int)$old['occurrence_id']||(int)$old['type_id']!==(int)$target['type_id']||(int)$old['page_id']!==(int)$target['page_id']||!$r['contact_id']||!$r['verified_at'])throw new PortalDenied('Umbuchung nicht verfügbar.');
            self::checkOffer($target,$expected);
            $this->checkCalendar((int)$r['contact_id'],$target,(int)$r['id']);
            $smtp=SmtpProbe::deliverySettings($s->privateConfig());if($smtp['staging']&&strcasecmp($smtp['test_recipient'],$r['email'])!==0)throw new PortalDenied('In dieser Testinstallation sind nur freigegebene Testadressen möglich.');
            $this->promote($target);
            if($s->one('SELECT id FROM group_registrations WHERE occurrence_id=? AND active_email=?',[$targetId,$r['email']]))throw new \InvalidArgumentException('Zu diesem Termin besteht bereits ein Anmeldungsvorgang. Bitte wählen Sie einen anderen Termin.');
            if(!$this->remaining($target))throw new \InvalidArgumentException('Der gewählte Termin ist inzwischen belegt. Ihre bisherige Anmeldung bleibt unverändert.');
            $privacy=PortalStore::legalUrl(json_decode($target['published_json'],true,16,JSON_THROW_ON_ERROR)['privacy']);
            // The terms must be the same as those the verified participant accepted.
            if($privacy!==$r['privacy_url'])throw new \InvalidArgumentException('Die Datenschutzhinweise wurden geändert. Bitte melden Sie sich für den gewünschten Termin neu an.');
            $manage=bin2hex(random_bytes(32));$hash=hash('sha256',$manage);
            $s->run("INSERT INTO group_registrations(occurrence_id,contact_id,email,display_name,status,hold_seat,manage_hash,verified_at,privacy_url) VALUES(?,?,?,?,'confirmed',0,?,UTC_TIMESTAMP(),?)",[$targetId,$r['contact_id'],$r['email'],$r['display_name'],$hash,$privacy]);$newId=$s->id();
            $s->run("UPDATE group_registrations SET status='cancelled',hold_seat=0,updated_at=UTC_TIMESTAMP() WHERE id=?",[$r['id']]);
            $this->enqueue($r,$old,'group_cancelled','Bisherigen Termin freigegeben',$this->date($old)."\nIhre Anmeldung wurde auf einen anderen Termin umgebucht.",$r['manage_hash']);
            $this->enqueue(['id'=>$newId,'email'=>$r['email']],$target,'group_ack','Umbuchung bestätigt',$this->date($target)."\nIhr Platz ist bestätigt. Ihr neuer persönlicher Verwaltungslink:\n".$base.'?group=manage#'.$manage,$hash);
            $this->promote($old);$s->audit('group.moved_from','group_registration',(int)$r['id']);$s->audit('group.moved_to','group_registration',$newId);
            return $manage;
        });
    }
    /** Called under the planning transaction. Retain all participants and send only to verified identities. */
    public function cancelEvent(int $oid):void {
        $s=$this->s;$e=$this->event($oid);
        foreach($s->rows("SELECT * FROM group_registrations WHERE occurrence_id=? AND status IN ('pending','confirmed','waiting')",[$oid]) as $r){
            $s->run("UPDATE group_registrations SET status='event_cancelled',hold_seat=0,verify_hash=NULL,updated_at=UTC_TIMESTAMP() WHERE id=?",[$r['id']]);
            if($r['manage_hash'])$this->enqueue($r,$e,'group_event_cancelled','Sprechstunde abgesagt',$this->date($e)."\nDie Veranstaltung wurde abgesagt.",$r['manage_hash']);
        }
    }
    public function guardMail(array $mail,bool $checkConflict=true):bool {
        $s=$this->s;$r=$s->one('SELECT g.* FROM group_registrations g JOIN open_session_occurrences o ON o.id=g.occurrence_id JOIN open_session_plans p ON p.id=o.plan_id WHERE p.organization_id=? AND g.id=?',[$s->org,$mail['entity_id']]);
        if(!$r||$r['email']!==$mail['recipient'])return false;$e=$this->event((int)$r['occurrence_id']);
        if($mail['kind']==='group_verify')return $this->available($e,$checkConflict)&&$r['privacy_url']===(json_decode($e['published_json'],true,16,JSON_THROW_ON_ERROR)['privacy']??null)&&$r['status']==='pending'&&$r['verify_until']>gmdate('Y-m-d H:i:s')&&hash_equals((string)$r['verify_hash'],$mail['guard_hash'])&&$e['starts_at']===$mail['occurrence_start'];
        if(!$r['manage_hash']||!hash_equals($r['manage_hash'],$mail['guard_hash']))return false;
        return match($mail['kind']){'group_ack'=>in_array($r['status'],['confirmed','waiting'],true)&&$this->available($e,$checkConflict),'group_promoted'=>$r['status']==='confirmed'&&$this->available($e,$checkConflict),'group_cancelled'=>$r['status']==='cancelled','group_event_cancelled'=>$r['status']==='event_cancelled',default=>false};
    }
    public function sweep():void {
        $s=$this->s;if(!$s->enabled('consultations')||!$s->enabled('contacts'))return;
        // Take bounded batches under the organization lock. Waiting lists on
        // full early occurrences may remain unchanged, so use a forward cursor
        // instead of selecting the same first 200 on every worker run.
        $after=0;
        do{
            $batch=$s->transaction(function()use($s,$after){
                if(!$s->enabled('consultations')||!$s->enabled('contacts'))return [];
                $rows=$s->rows("SELECT DISTINCT g.occurrence_id FROM group_registrations g JOIN open_session_occurrences o ON o.id=g.occurrence_id JOIN open_session_plans p ON p.id=o.plan_id WHERE p.organization_id=? AND g.occurrence_id>? AND (g.status='pending' OR (g.status='waiting' AND o.starts_at>UTC_TIMESTAMP())) ORDER BY g.occurrence_id LIMIT 200",[$s->org,$after]);
                foreach($rows as $r)$this->promote($this->event((int)$r['occurrence_id']));
                return $rows;
            });
            if($batch)$after=(int)end($batch)['occurrence_id'];
        }while(count($batch)===200);
    }
    public static function label(string $state):string{return match($state){'pending'=>'Bestätigung ausstehend','confirmed'=>'Bestätigt','waiting'=>'Warteliste','cancelled'=>'Abgesagt','event_cancelled'=>'Termin abgesagt','expired'=>'Abgelaufen',default=>'Unbekannt'};}
    public function publicForm(array $d,int $page,bool $preview):string {
        $o=$d['open'];$oid=(int)$o['occurrence_id'];$capacity=self::capacity($o);$e=$this->event($oid);$n=$this->remaining($e);
        $h='<p>'.V::e($n.' von '.$capacity.' Plätzen verfügbar').'. Bei voller Belegung ist eine Wartelistenanmeldung möglich.</p>';
        if($preview)return V::panel('Anmeldung zur Sprechstunde',$h.'<p>Vorschau – keine Anmeldung möglich.</p>');
        if(!$this->available($e)||!$this->base())return V::panel('Anmeldung zur Sprechstunde','<p>Die Anmeldung ist derzeit geschlossen.</p>');
        return V::panel('Anmeldung zur Sprechstunde',$h.V::form('group_request',V::field('name','Name').V::field('email','E-Mail','','email').'<label class="check"><input type="checkbox" name="privacy" value="1" required> Datenschutzhinweise zur Kenntnis genommen.</label>','Anmeldung anfragen',['type'=>$page,'occurrence'=>$oid,'group_revision'=>self::offerRevision($e,$d['privacy']??null)]));
    }
    public function screen(string $purpose,string $token='',string $message='',bool $error=false):string {
        $title=match($purpose){'confirm'=>'Anmeldung bestätigen','manage'=>'Meine Anmeldung',default=>throw new PortalDenied('Link ungültig.')};
        $h=$message?'<p class="notice'.($error?' error':'').'">'.V::e($message).'</p>':'';
        if($token===''||$purpose==='confirm')$h.=V::form('group_'.$purpose,V::field('token','Persönlicher Code',$token,'password'),$purpose==='confirm'?'Anmeldung bestätigen':'Anmeldung öffnen');
        else{$r=$this->manage($token);$e=$r['event'];$h.='<p>'.V::e($this->choice($e)).'</p><p>Status: '.V::e(self::label($r['status'])).'</p>';if($r['join'])$h.='<p><a class="button primary-action" href="'.V::e(PersonalConnections::join($r['join'])).'" target="_blank" rel="noopener noreferrer">Teilnehmen</a></p>';if(in_array($r['status'],['confirmed','waiting'],true)&&$e['starts_at']>gmdate('Y-m-d H:i:s')){
            $hidden=['token'=>$token,'group_source'=>self::sourceRevision($r,$e)];
            $revisions=[];$options=$this->moveOptions($r,$e,$revisions);
            if($options)$h.=V::panel('Anmeldung umbuchen','<p>Ihr bisheriger Platz bleibt erhalten, bis der neue Termin verbindlich gesichert ist.</p>'.V::form('group_move',V::select('occurrence','Neuer Termin',[0=>'Bitte wählen']+$options),'Umbuchung bestätigen',$hidden+$revisions,true,'Bisherigen Termin freigeben und den ausgewählten neuen Termin verbindlich buchen?'));
            $h.=V::form('group_cancel','','Anmeldung absagen',$hidden,true,'Möchten Sie Ihren Platz verbindlich freigeben?');
        }}
        return V::shell($title,V::panel($title,$h),$this->s);
    }
    public function adminTable(int $oid):string {
        $s=$this->s;$e=$this->event($oid);$s->requireRole('administrator','advisor');if(!$s->role('administrator')&&(int)$e['advisor_id']!==$s->actor())throw new PortalDenied('Nur eigene Vorgänge.');
        $rows=[];foreach($s->rows('SELECT * FROM group_registrations WHERE occurrence_id=? ORDER BY requested_at,id',[$oid]) as $r)$rows[]=[V::e($r['display_name']),V::e(str_ends_with($r['email'],'@privacy.invalid')?'–':$r['email']),V::e(self::label($r['status'])),V::e(match($r['attendance']){'present'=>'Teilgenommen','absent'=>'Nicht erschienen',default=>'Nicht erfasst'}),!$e['cancelled']&&$e['status']!=='cancelled'&&$e['ends_at']<=gmdate('Y-m-d H:i:s')&&$r['status']==='confirmed'&&!str_ends_with($r['email'],'@privacy.invalid')?V::form('group_attendance',V::select('attendance','Anwesenheit',['unknown'=>'Nicht erfasst','present'=>'Teilgenommen','absent'=>'Nicht erschienen'],$r['attendance']),'Speichern',['id'=>$r['id'],'occurrence'=>$oid,'plan'=>$e['id'],'attendance_revision'=>self::attendanceRevision($r,$e)]):''];
        return V::panel('Gruppenanmeldungen',V::table(['Name','E-Mail','Anmeldestatus','Anwesenheit','Aktionen'],$rows));
    }
    private static function attendanceRevision(array $r,array $event):string {
        return hash('sha256',serialize([(int)$r['id'],(int)$r['occurrence_id'],$r['attendance'],$r['updated_at'],
            (int)$event['id'],(int)$event['advisor_id'],$event['starts_at'],$event['ends_at']]));
    }
    public function attendance(int $id,int $oid,string $state,?string $revision=null):int {
        $s=$this->s;
        if(!in_array($state,['unknown','present','absent'],true))throw new \InvalidArgumentException('Ungültiger Status.');
        return $s->transaction(function()use($s,$id,$oid,$state,$revision){
            $e=$this->event($oid);
            $s->requireRole('administrator','advisor');
            if(!$s->role('administrator')&&(int)$e['advisor_id']!==$s->actor())throw new PortalDenied('Nur eigene Vorgänge.');
            $row=$s->one("SELECT * FROM group_registrations WHERE id=? AND occurrence_id=? AND status='confirmed' AND email NOT LIKE '%@privacy.invalid' FOR UPDATE",[$id,$oid]);
            if($e['cancelled']||$e['status']==='cancelled'||$e['ends_at']>gmdate('Y-m-d H:i:s')||!$row)throw new PortalDenied('Anwesenheit nicht verfügbar.');
            if($revision!==null&&!hash_equals(self::attendanceRevision($row,$e),$revision))
                throw new StaleGroupAttendance('Die Anwesenheit oder der Termin wurde inzwischen geändert. Bitte den aktuellen Stand prüfen.');
            $s->run('UPDATE group_registrations SET attendance=?,updated_at=UTC_TIMESTAMP() WHERE id=?',[$state,$id]);
            $s->audit('group.attendance','group_registration',$id);
            return (int)$e['id'];
        });
    }
}
