<?php
declare(strict_types=1);
namespace SprechstundenManager;
use SprechstundenManager\PortalView as V;

/** A public reservation is not a booking until the participant proves control of the email address. */
final class IndividualBooking {
    public function __construct(private PortalStore $s){}
    private function base():?string{return MessageOutbox::base($this->s->privateConfig());}
    private function hash(string $token):string {
        if(!preg_match('/^[a-f0-9]{64}$/D',$token))throw new PortalDenied('Link ungültig oder abgelaufen.');
        return hash('sha256',$token);
    }
    private function page(int $page,int $type):array {
        $this->s->publicPageId=$page;
        if($this->s->landingType($page,true)!==$type)throw new PortalDenied('Das Angebot hat sich geändert.');
        return $this->s->publicSection($type,'bookings');
    }
    private function currentPrivacy(array $reservation):bool {
        $page=$this->page((int)$reservation['page_id'],(int)$reservation['type_id']);
        return PortalStore::legalUrl($page['privacy'])===$reservation['privacy_url'];
    }
    private function emailAllowed(string $email):string {
        $base=$this->base();if(!$base)throw new PortalDenied('Online-Buchungen sind derzeit nicht verfügbar.');
        $smtp=SmtpProbe::deliverySettings($this->s->privateConfig());
        if($smtp['staging']&&strcasecmp($smtp['test_recipient'],$email)!==0)throw new PortalDenied('In dieser Testinstallation sind nur freigegebene Testadressen möglich.');
        return $base;
    }
    /** Bind the selected row to the appointment and privacy notice shown before submission. */
    public static function offerRevision(int $page,int $type,array $slot,string $privacy):string {
        return hash('sha256',implode('|',[$page,$type,self::revision($slot),PortalStore::legalUrl($privacy)]));
    }
    public function request(int $page,int $type,int $slot,string $email,string $name,?string $expected=null):void {
        $s=$this->s;$email=ContactInput::email($email);$name=ContactInput::name($name);
        $s->transaction(function()use($s,$page,$type,$slot,$email,$name,$expected){
            $base=$this->emailAllowed($email);$this->page($page,$type);
            // Do not leak or renew an existing reservation, even when a client replays a request.
            if($s->one('SELECT id FROM booking_requests WHERE organization_id=? AND slot_id=? AND verify_until>UTC_TIMESTAMP()',[$s->org,$slot]))return;
            [$r]=$s->bookingSlotLocked($type,$slot);
            $privacy=PortalStore::legalUrl($s->publicSection($type,'bookings')['privacy']);
            if($expected!==null&&!hash_equals(self::offerRevision($page,$type,$r,$privacy),$expected))
                throw new \InvalidArgumentException('Termin oder Datenschutzhinweise wurden geändert. Bitte laden Sie die Buchungsseite neu und prüfen Sie Ihre Auswahl.');
            $token=bin2hex(random_bytes(32));$hash=$this->hash($token);
            $s->run('INSERT INTO booking_requests(organization_id,page_id,type_id,slot_id,starts_at,email,display_name,privacy_url,verify_hash,verify_until) VALUES(?,?,?,?,?,?,?,?,?,DATE_ADD(UTC_TIMESTAMP(),INTERVAL 30 MINUTE))',[$s->org,$page,$type,$slot,$r['starts_at'],$email,$name,$privacy,$hash]);$id=$s->id();
            if(!(new MessageOutbox($s))->queue('booking_verify',$id,$email,'Beratungstermin bestätigen',"Bestätigen Sie Ihre Anfrage für ".$s->display($r['starts_at'])." innerhalb von 30 Minuten:\n".$base.'?booking=confirm#'.$token,$hash))throw new PortalDenied('Bestätigung konnte nicht vorbereitet werden.');
            $s->audit('booking.requested','booking_request',$id);
        });
    }
    public function confirm(string $token):string {
        $s=$this->s;$hash=$this->hash($token);
        return $s->transaction(function()use($s,$hash){
            $r=$s->one('SELECT * FROM booking_requests WHERE organization_id=? AND verify_hash=? AND verify_until>UTC_TIMESTAMP()',[$s->org,$hash])??throw new PortalDenied('Link ungültig oder abgelaufen.');
            $base=$this->emailAllowed($r['email']);$this->page((int)$r['page_id'],(int)$r['type_id']);
            [$slot]=$s->bookingSlotLocked((int)$r['type_id'],(int)$r['slot_id'],true,(int)$r['id']);
            if(PortalStore::legalUrl($s->publicSection((int)$r['type_id'],'bookings')['privacy'])!==$r['privacy_url'])throw new PortalDenied('Die Datenschutzhinweise wurden geändert. Bitte neu anfragen.');
            if($slot['starts_at']!==$r['starts_at'])throw new PortalDenied('Der Termin wurde geändert. Bitte neu anfragen.');
            $booking=$s->bookLocked((int)$r['type_id'],(int)$r['slot_id'],$r['email'],$r['display_name'],true,(int)$r['id']);
            $manage=bin2hex(random_bytes(32));$mh=$this->hash($manage);
            $s->run('INSERT INTO booking_access(booking_id,organization_id,page_id,email,token_hash,privacy_url) VALUES(?,?,?,?,?,?)',[$booking,$s->org,$r['page_id'],$r['email'],$mh,$r['privacy_url']]);
            // The calendar check can outlast the remaining reservation. Consume
            // only a still-valid request or roll back the booking and all side effects.
            if($s->run('DELETE FROM booking_requests WHERE organization_id=? AND id=? AND verify_hash=? AND verify_until>UTC_TIMESTAMP() AND starts_at>UTC_TIMESTAMP()',[$s->org,$r['id'],$hash])!==1)
                throw new PortalDenied('Link ungültig oder abgelaufen.');
            if(!(new MessageOutbox($s))->queue('booking_access',$booking,$r['email'],'Ihr persönlicher Terminlink',"Ihr Beratungstermin wurde gebucht. Änderungen und Absagen können Sie hier vornehmen:\n".$base.'?booking=manage#'.$manage,$mh))throw new PortalDenied('Verwaltungslink konnte nicht vorbereitet werden.');
            $s->audit('booking.verified','booking',$booking);return $manage;
        });
    }
    public function manage(string $token):array {
        $s=$this->s;
        return $s->one("SELECT a.*,b.contact_id,(SELECT COUNT(*) FROM booking_self_changes sc WHERE sc.organization_id=a.organization_id AND sc.booking_id=b.id) self_count,sl.id slot_id,sl.type_id,sl.advisor_id,sl.status,sl.starts_at,sl.ends_at,t.name FROM booking_access a JOIN bookings b ON b.id=a.booking_id JOIN consultation_slots sl ON sl.id=b.slot_id AND sl.organization_id=a.organization_id JOIN contacts c ON c.id=b.contact_id AND c.organization_id=a.organization_id AND c.email=a.email JOIN consultation_types t ON t.id=sl.type_id WHERE a.organization_id=? AND a.token_hash=? AND sl.ends_at>DATE_SUB(UTC_TIMESTAMP(),INTERVAL 30 DAY)",[$s->org,$this->hash($token)])??throw new PortalDenied('Link ungültig oder abgelaufen.');
    }
    private function future(array $r):void {
        if($r['status']!=='booked'||$r['starts_at']<=gmdate('Y-m-d H:i:s'))throw new PortalDenied('Termin kann nicht mehr geändert werden.');
    }
    private function history(array $r,int $target,string $date,int $offset,string $kind):void {
        $s=$this->s;$s->run('INSERT INTO booking_self_changes(booking_id,organization_id,old_slot_id,new_slot_id,old_starts_at,new_starts_at,revision_offset,kind) VALUES(?,?,?,?,?,?,?,?)',[$r['booking_id'],$s->org,$r['slot_id'],$target,$r['starts_at'],$date,$offset,$kind]);
    }
    private function notice(array $r,string $kind,string $date,int $change):void {
        // Booking calendar messages are already handled by DeliveryQueue when reminders are enabled.
        // Otherwise still provide the verified participant a transactional notice.
        if($this->s->enabled('reminders'))return;
        (new MessageOutbox($this->s))->queue($kind,(int)$r['booking_id'],$r['email'],$kind==='booking_cancelled'?'Beratungstermin abgesagt':'Beratungstermin geändert',$kind==='booking_cancelled'?'Ihr Beratungstermin wurde abgesagt.':('Neuer Termin: '.$this->s->display($date)), $r['token_hash'],$change,$date);
    }
    private static function revision(array $row):string {
        return hash('sha256',implode('|',[$row['slot_id']??$row['id'],$row['advisor_id'],$row['starts_at'],$row['ends_at'],$row['self_count']??'']));
    }
    private static function ensureCurrent(array $row,?string $expected):void {
        if($expected!==null&&!hash_equals(self::revision($row),$expected))
            throw new \InvalidArgumentException('Der Termin wurde zwischenzeitlich geändert. Bitte öffnen Sie den persönlichen Terminlink erneut und prüfen Sie die Zeiten.');
    }
    public function cancel(string $token,?string $expected=null):void {
        $s=$this->s;
        $s->transaction(function()use($s,$token,$expected){
            $r=$this->manage($token);
            if($r['status']==='cancelled')return;
            self::ensureCurrent($r,$expected);
            $this->future($r);
            $s->run('INSERT INTO booking_cancellations(booking_id,organization_id,reason) VALUES(?,?,?)',[$r['booking_id'],$s->org,'Absage durch verifizierten Teilnehmer']);
            $s->run("UPDATE consultation_slots SET status='cancelled' WHERE id=?",[$r['slot_id']]);
            $this->history($r,(int)$r['slot_id'],$r['starts_at'],1,'cancelled');$change=$s->id();
            DeliveryQueue::cancelled($s,(int)$r['booking_id']);$this->notice($r,'booking_cancelled',$r['starts_at'],$change);
            $s->audit('booking.self_cancelled','booking',(int)$r['booking_id']);
        });
    }
    public function move(string $token,int $target,?string $expected=null,?string $destination=null):void {
        $s=$this->s;
        $s->transaction(function()use($s,$token,$target,$expected,$destination){
            $r=$this->manage($token);self::ensureCurrent($r,$expected);$this->future($r);$this->emailAllowed($r['email']);
            if(!$this->currentPrivacy($r))throw new \InvalidArgumentException('Die Datenschutzhinweise wurden geändert. Bitte buchen Sie den gewünschten Termin neu.');
            [$slot,,$start,$end]=$s->bookingSlotLocked((int)$r['type_id'],$target);
            self::ensureCurrent($slot,$destination);
            $s->assertContactAvailable((int)$r['contact_id'],$start,$end,(int)$r['slot_id']);
            $revisions=(int)$s->one('SELECT COUNT(*) n FROM slot_revisions WHERE slot_id=?',[$r['slot_id']])['n'];
            $s->run('UPDATE bookings SET slot_id=? WHERE id=?',[$target,$r['booking_id']]);
            $s->run("UPDATE consultation_slots SET status='open' WHERE id=?",[$r['slot_id']]);
            $s->run("UPDATE consultation_slots SET status='booked' WHERE id=?",[$target]);
            $this->history($r,$target,$slot['starts_at'],$revisions+1,'rescheduled');$change=$s->id();
            BookingGraphSync::moved($s,(int)$r['booking_id']);
            DeliveryQueue::changed($s,(int)$r['booking_id'],$slot['starts_at']);$this->notice($r,'booking_moved',$slot['starts_at'],$change);
            $s->audit('booking.self_rescheduled','booking',(int)$r['booking_id']);
        });
    }
    public function guardMail(array $mail):bool {
        $s=$this->s;
        if($mail['kind']==='booking_verify'){
            $r=$s->one("SELECT br.* FROM booking_requests br JOIN consultation_slots sl ON sl.id=br.slot_id AND sl.organization_id=br.organization_id AND sl.status='open' AND sl.starts_at=br.starts_at WHERE br.organization_id=? AND br.id=? AND br.verify_until>UTC_TIMESTAMP() AND br.starts_at>UTC_TIMESTAMP()",[$s->org,$mail['entity_id']]);
            if(!$r||$r['email']!==$mail['recipient']||!hash_equals($r['verify_hash'],$mail['guard_hash']))return false;
            try{$old=$s->publicPageId;$this->page((int)$r['page_id'],(int)$r['type_id']);return $s->enabled('appointments')&&$s->enabled('calendar')&&$s->enabled('contacts')&&$r['privacy_url']===PortalStore::legalUrl($s->publicSection((int)$r['type_id'],'bookings')['privacy']);}catch(\Throwable){return false;}finally{$s->publicPageId=$old;}
        }
        $r=$s->one('SELECT a.*,sl.status,sl.starts_at FROM booking_access a JOIN bookings b ON b.id=a.booking_id JOIN consultation_slots sl ON sl.id=b.slot_id JOIN contacts c ON c.id=b.contact_id AND c.email=a.email WHERE a.organization_id=? AND a.booking_id=?',[$s->org,$mail['entity_id']]);
        if(!$r||!$r['token_hash']||$r['email']!==$mail['recipient']||!hash_equals($r['token_hash'],$mail['guard_hash']))return false;
        return match($mail['kind']){
            'booking_access'=>$r['status']==='booked'&&$r['starts_at']>gmdate('Y-m-d H:i:s'),
            'booking_cancelled'=>$r['status']==='cancelled',
            'booking_moved'=>$r['status']==='booked'&&$r['starts_at']===$mail['occurrence_start']&&(int)$mail['occurrence_id']===(int)$s->one('SELECT MAX(id) id FROM booking_self_changes WHERE booking_id=?',[$r['booking_id']])['id'],
            default=>false
        };
    }
    /** Expiry releases the reservation and stops mail. Personal request records
     * are deleted only through the approved privacy retention workflow. */
    public function sweep():void {
        $s=$this->s;$s->transaction(function()use($s){
            $s->run("UPDATE message_outbox m JOIN booking_requests r ON m.entity_id=r.id AND m.organization_id=r.organization_id SET m.state='superseded',m.sealed_body=NULL WHERE m.organization_id=? AND m.kind='booking_verify' AND m.state IN ('queued','failed') AND r.verify_until<=UTC_TIMESTAMP()",[$s->org]);

            $s->run("UPDATE booking_access a JOIN bookings b ON b.id=a.booking_id JOIN consultation_slots sl ON sl.id=b.slot_id SET a.token_hash=NULL,a.email='' WHERE a.organization_id=? AND a.token_hash IS NOT NULL AND sl.ends_at<=DATE_SUB(UTC_TIMESTAMP(),INTERVAL 30 DAY)",[$s->org]);
        });
    }
    public function screen(string $purpose,string $token='',string $notice='',bool $error=false):string {
        if(!in_array($purpose,['confirm','manage'],true))throw new PortalDenied('Link ungültig.');
        $title=$purpose==='confirm'?'Beratungstermin bestätigen':'Beratungstermin verwalten';$h=$notice!==''?($error?'<p class="notice error" role="alert">':'<p class="notice" role="status">').V::e($notice).'</p>':'';
        if($token===''||$purpose==='confirm')$h.=V::form('booking_'.$purpose,V::field('token','Persönlicher Code',$token,'password'),$purpose==='confirm'?'Termin bestätigen':'Termin öffnen');
        else{
            $r=$this->manage($token);$s=$this->s;
            $h.='<p>'.V::e($r['name'].' · '.$s->display($r['starts_at'])).'</p><p>Status: '.($r['status']==='cancelled'?'Abgesagt':'Gebucht').'</p>';
            if($r['status']==='booked'&&$r['ends_at']>gmdate('Y-m-d H:i:s')){
                $link=BookingGraphSync::link($s,(int)$r['booking_id']);if($link!=='')$h.='<p><a class="button primary-action" href="'.V::e(OpenConsultation::url($link)).'" target="_blank" rel="noopener noreferrer">Teams-Besprechung öffnen</a></p>';
            }
            if($r['status']==='booked'&&$r['starts_at']>gmdate('Y-m-d H:i:s')){
                $options=[];$hidden=['token'=>$token,'booking_revision'=>self::revision($r)];$targets=[];
                try{
                    if(!$this->currentPrivacy($r)){
                        $h.='<p class="notice">Die Datenschutzhinweise wurden geändert. Für einen anderen Termin ist eine neue Buchung erforderlich. Sie können Ihren bisherigen Termin weiterhin absagen.</p>';
                    }else{
                        $this->emailAllowed($r['email']);
                        foreach($s->publicSlots((int)$r['type_id'],(int)$r['contact_id'],(int)$r['slot_id']) as $sl){
                            $options[$sl['id']]=$s->display($sl['starts_at']).' – '.$sl['advisor'];
                            $targets['destination_'.$sl['id']]=self::revision($sl);
                        }
                    }
                }catch(\Throwable){$options=[];$h.='<p class="notice">Eine Umbuchung ist zurzeit nicht verfügbar. Sie können den Termin weiterhin absagen.</p>';}
                if($options)$h.=V::form('booking_move',V::select('slot','Neuer Termin',$options),'Termin umbuchen',$hidden+$targets,true,'Möchten Sie den bisherigen Termin freigeben und den neuen Termin buchen?');
                $h.=V::form('booking_cancel','','Termin absagen',$hidden,true,'Möchten Sie Ihren Beratungstermin verbindlich absagen?');
            }
        }
        return V::shell($title,V::panel($title,$h),$this->s);
    }
}
