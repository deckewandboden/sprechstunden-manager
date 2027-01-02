<?php
declare(strict_types=1);
namespace SprechstundenManager;
require_once __DIR__.'/SmtpProbe.php';
require_once __DIR__.'/MfaKey.php';
require_once __DIR__.'/MailTemplates.php';

/** Durable, approval-gated communications. Tokens and message bodies are encrypted at rest.
 * A committed sending claim is never automatically repeated after an uncertain SMTP result. */
final class MessageOutbox {
    public function __construct(private PortalStore $s){}
    public static function base(?array $cfg):?string {
        if(!$cfg)return null;
        try{if(!SmtpProbe::deliverySettings($cfg))return null;}catch(\Throwable){return null;}
        return self::validatedBaseUrl($cfg);
    }
    /** Configuration display only. All delivery paths still use base() with its approval guard. */
    public static function validatedBaseUrl(?array $cfg):?string {
        $url=$cfg['public_base_url']??null;
        if(!is_string($url)||strlen($url)>500||!filter_var($url,FILTER_VALIDATE_URL)||preg_match('/[\x00-\x20\x7f]/',$url))return null;
        $p=parse_url($url);
        return ($p['scheme']??'')==='https'&&!isset($p['user'],$p['pass'])&&!isset($p['user'])&&!isset($p['pass'])&&!isset($p['query'])&&!isset($p['fragment'])?rtrim($url,'/').'/':null;
    }
    public function configured():bool{return self::base($this->s->privateConfig())!==null;}
    private function key():string{return hash_hmac('sha256','sm-notification-v1',MfaKey::load($this->s->privateFile('mfa.key'),true),true);}
    private function seal(string $plain,string $context):string {
        $iv=random_bytes(12);$tag='';$body=openssl_encrypt($plain,'aes-256-gcm',$this->key(),OPENSSL_RAW_DATA,$iv,$tag,$context,16);
        if($body===false)throw new \RuntimeException('Nachricht konnte nicht verschlüsselt werden.');
        return $iv.$tag.$body;
    }
    private function open(string $blob,string $context):string {
        return self::decryptBody($blob,$context,$this->key());
    }
    /** Verify key continuity without generating a replacement or dispatching mail. */
    public static function checkUpgradeKey(\PDO $db,int $org):void {
        $key=null;
        $buffered=$db->getAttribute(\PDO::MYSQL_ATTR_USE_BUFFERED_QUERY);
        $db->setAttribute(\PDO::MYSQL_ATTR_USE_BUFFERED_QUERY,false);
        try{
        foreach(['SELECT dedupe AS context_id,sealed_body AS payload FROM message_outbox WHERE sealed_body IS NOT NULL',
                 "SELECT CONCAT('subscription:',subscription_id) AS context_id,sealed_token AS payload FROM subscription_mail_tokens"] as $query){
            $records=$db->query($query);
            while($row=$records->fetch(\PDO::FETCH_ASSOC)){
                $key??=hash_hmac('sha256','sm-notification-v1',MfaKey::load(MfaKey::path()),true);
                self::decryptBody($row['payload'],'sm-message-v1:'.$org.':'.$row['context_id'],$key);
            }
        }
        }finally{
            if(isset($records))$records->closeCursor();
            $db->setAttribute(\PDO::MYSQL_ATTR_USE_BUFFERED_QUERY,$buffered);
        }
    }
    private static function decryptBody(string $blob,string $context,string $key):string {
        $body=openssl_decrypt(substr($blob,28),'aes-256-gcm',$key,OPENSSL_RAW_DATA,substr($blob,0,12),substr($blob,12,16),$context);
        if($body===false)throw new \RuntimeException('Nachricht konnte nicht entschlüsselt werden.');
        return $body;
    }
    private function context(string $id):string{return 'sm-message-v1:'.$this->s->org.':'.$id;}
    public function queue(string $kind,int $id,string $recipient,string $subject,string $body,string $guard,?int $occurrence=null,?string $occurrenceStart=null):bool {
        $s=$this->s;
        if(!$s->db->inTransaction())throw new \LogicException('Queue requires transaction');
        if(!$this->configured())return false;
        $mail=(new MailTemplates($s))->apply($kind,new MailMessage($recipient,$subject,$body));
        $dedupe=hash('sha256',json_encode([$kind,$id,$guard,$occurrence,$occurrenceStart],JSON_THROW_ON_ERROR));
        if($s->one('SELECT id FROM message_outbox WHERE organization_id=? AND dedupe=?',[$s->org,$dedupe]))return false;
        $s->run('INSERT INTO message_outbox(organization_id,kind,entity_id,dedupe,recipient,subject,sealed_body,guard_hash,occurrence_id,occurrence_start) VALUES(?,?,?,?,?,?,?,?,?,?)',[$s->org,$kind,$id,$dedupe,$mail->to,$mail->subject,$this->seal($mail->text,$this->context($dedupe)),$guard,$occurrence,$occurrenceStart]);
        return true;
    }
    /** Called under the same organization lock as dispatch. A pending
     * waiting-list acknowledgement contains the only copy of the access link.
     * Carry it forward before retiring the obsolete notification. */
    public function promoteGroup(array $registration,array $event,string $date):void {
        $s=$this->s;
        if(!$s->db->inTransaction())throw new \LogicException('Promotion requires transaction');
        $id=(int)$registration['id'];$oid=(int)$event['occurrence_id'];
        $recipient=$registration['email'];$guard=$registration['manage_hash'];
        $prior=$s->one("SELECT id,state,dedupe,sealed_body FROM message_outbox
            WHERE organization_id=? AND kind='group_ack' AND entity_id=? AND occurrence_id=?
              AND recipient=? AND guard_hash=? AND state IN ('queued','failed','sending')
              AND sealed_body IS NOT NULL FOR UPDATE",[$s->org,$id,$oid,$recipient,$guard]);
        $body=$date."\nIhre Anmeldung ist bestätigt.";
        if($prior){
            // A damaged earlier notification must not roll back another person's
            // cancellation. Never regenerate the token or copy unverified text.
            $plain='';
            if(strlen($prior['sealed_body'])>28){
                try{$plain=$this->open($prior['sealed_body'],$this->context($prior['dedupe']));}
                catch(\RuntimeException){$plain='';}
            }
            preg_match_all('/\?group=manage#([a-f0-9]{64})(?![a-f0-9])/D',$plain,$matches);
            $link=null;
            foreach($matches[1] as $token)if(hash_equals($guard,hash('sha256',$token))){
                $link=self::base($s->privateConfig()).'?group=manage#'.$token;
                break;
            }
            if($link!==null)$body.="\nIhr persönlicher Verwaltungslink:\n".$link;
            else{
                $body.="\nIhr bisheriger Verwaltungslink bleibt gültig. Falls er Ihnen nicht vorliegt, wenden Sie sich bitte an den Veranstalter.";
                $s->audit('group.link_unavailable','group_registration',$id);
            }
        }else $body.=' Verwenden Sie Ihren bereits erhaltenen persönlichen Verwaltungslink.';
        if(!$this->queue('group_promoted',$id,$recipient,'Ihr Platz ist frei geworden',$body,$guard,$oid,$event['starts_at']))
            throw new \RuntimeException('Nachrückerbestätigung konnte nicht vorbereitet werden.');
        if($prior){
            // An interrupted SMTP claim may already have reached the server.
            $uncertain=$prior['state']==='sending';
            $s->run('UPDATE message_outbox SET state=?,error_code=?,sealed_body=NULL,updated_at=UTC_TIMESTAMP() WHERE organization_id=? AND id=?',
                [$uncertain?'unknown':'superseded',$uncertain?'acceptance_unknown':null,$s->org,$prior['id']]);
        }
    }
    private function subscription(int $id):?array {
        return $this->s->one('SELECT r.id,r.status,r.type_id,c.email,k.purpose,k.token_hash,k.expires_at FROM reminder_subscriptions r JOIN contacts c ON c.id=r.contact_id LEFT JOIN subscription_tokens k ON k.subscription_id=r.id WHERE c.organization_id=? AND r.id=?',[$this->s->org,$id]);
    }
    public function subscriptionMail(int $id,string $token,bool $confirm):void {
        $base=self::base($this->s->privateConfig());if(!$base)return;
        $r=$this->subscription($id);if(!$r)return;
        $purpose=$confirm?'confirm':'revoke';$hash=hash('sha256',$token);
        if(!$confirm)$this->s->run('INSERT INTO subscription_mail_tokens(subscription_id,sealed_token) VALUES(?,?) ON DUPLICATE KEY UPDATE sealed_token=VALUES(sealed_token)',[$id,$this->seal($token,$this->context('subscription:'.$id))]);
        $this->queue($confirm?'consent_confirm':'consent_ack',$id,$r['email'],$confirm?'Terminankündigungen bestätigen':'Terminankündigungen aktiviert',($confirm?'Bitte bestätigen Sie Ihre Einwilligung über diesen Link:':'Ihre Einwilligung wurde bestätigt. Sie können sie jederzeit hier widerrufen:')."\n\n".$base.'?consent='.$purpose.'#'.$token,$hash);
    }
    public function scheduleAnnouncements():void {
        $s=$this->s;$base=self::base($s->privateConfig());if(!$base||!$s->enabled('reminders')||!$s->enabled('consultations'))return;
        $s->transaction(function()use($s,$base){
            $zone=new \DateTimeZone($s->organization()['timezone']);$after=['1970-01-01 00:00:00',0,0];$queued=0;$eligible=[];$typeTemplates=[];$templates=new AnnouncementTemplates($s);
            // Scan ordered candidates in bounded batches. Conflicting rows in
            // the first batch must not starve valid later events/subscribers.
            do{
            $rows=$s->rows("SELECT r.id,r.token_hash,c.email,m.sealed_token,o.id occurrence_id,o.starts_at,o.ends_at,o.cancelled,p.page_id,p.advisor_id,p.status,p.legacy_kind,t.id type_id,t.name FROM reminder_subscriptions r JOIN contacts c ON c.id=r.contact_id JOIN subscription_mail_tokens m ON m.subscription_id=r.id JOIN subscription_tokens k ON k.subscription_id=r.id AND k.purpose='revoke' AND k.expires_at>UTC_TIMESTAMP() JOIN consultation_types t ON t.id=r.type_id AND t.active=1 JOIN open_session_plans p ON p.type_id=r.type_id AND p.status='planned' AND p.organization_id=c.organization_id JOIN open_session_occurrences o ON o.plan_id=p.id AND o.cancelled=0 JOIN landing_page_records l ON l.id=p.page_id AND l.published_json IS NOT NULL JOIN users u ON u.id=p.advisor_id AND u.active=1 LEFT JOIN message_outbox n ON n.organization_id=c.organization_id AND n.kind='announcement' AND n.entity_id=r.id AND n.occurrence_id=o.id AND n.guard_hash=r.token_hash AND n.occurrence_start=o.starts_at WHERE c.organization_id=? AND r.status='active' AND o.starts_at>UTC_TIMESTAMP() AND o.starts_at<=DATE_ADD(UTC_TIMESTAMP(),INTERVAL 24 HOUR) AND n.id IS NULL AND (o.starts_at>? OR (o.starts_at=? AND (r.id>? OR (r.id=? AND o.id>?)))) ORDER BY o.starts_at,r.id,o.id LIMIT 200",[$s->org,$after[0],$after[0],$after[1],$after[1],$after[2]]);
            foreach($rows as $r){
                $after=[$r['starts_at'],(int)$r['id'],(int)$r['occurrence_id']];
                $type=(int)$r['type_id'];$template=$typeTemplates[$type]??= $templates->get($type);
                $start=PortalStore::fromUtc($r['starts_at']);
                if(!AnnouncementTemplates::due($template,$start,new \DateTimeImmutable('now',new \DateTimeZone('UTC')),$zone))continue;
                $oid=(int)$r['occurrence_id'];
                if(!array_key_exists($oid,$eligible))$eligible[$oid]=(bool)OpenConsultation::host($s,(int)$r['advisor_id'])&&OpenConsultation::occurrenceConflict($s,$r)===null;
                if(!$eligible[$oid])continue;
                $token=$this->open($r['sealed_token'],$this->context('subscription:'.$r['id']));
                if(!hash_equals($r['token_hash'],hash('sha256',$token)))continue;
                $mail=AnnouncementTemplates::message($template,$r['email'],$start,$zone,$base.'?public='.$r['page_id'],$base.'?consent=revoke#'.$token);
                if($this->queue('announcement',(int)$r['id'],$r['email'],$mail->subject,$mail->text,$r['token_hash'],(int)$r['occurrence_id'],$r['starts_at'])&&++$queued>=200)break 2;
            }
            }while(count($rows)===200);
        });
    }
    private function valid(array $r,bool $checkConflict=true):bool {
        $s=$this->s;$id=(int)$r['entity_id'];$hash=$r['guard_hash'];
        if($r['kind']==='password_reset'){
            $u=$s->one('SELECT u.email,t.token_hash,t.session_version FROM users u JOIN password_reset_tokens t ON t.user_id=u.id WHERE u.organization_id=? AND u.id=? AND u.active=1 AND t.expires_at>UTC_TIMESTAMP()',[$s->org,$id]);
            return $u&&$u['email']===$r['recipient']&&hash_equals($u['token_hash'],$hash)&&(int)$u['session_version']===PortalAuth::version($s->db,$id);
        }
        if($r['kind']==='question_reply'){
            if(!$s->enabled('questions'))return false;
            $q=$s->one("SELECT c.email,a.draft_body,a.state FROM questions q JOIN contacts c ON c.id=q.contact_id JOIN question_answers a ON a.question_id=q.id LEFT JOIN contact_archives ca ON ca.contact_id=c.id WHERE ca.contact_id IS NULL AND q.organization_id=? AND q.id=?",[$s->org,$id]);
            return $q&&$q['email']===$r['recipient']&&$q['state']==='prepared'&&hash_equals(hash('sha256',$q['draft_body']),$hash);
        }
        if(str_starts_with($r['kind'],'booking_'))return (new IndividualBooking($s))->guardMail($r);
        if(str_starts_with($r['kind'],'group_'))return (new GroupRegistration($s))->guardMail($r,$checkConflict);
        if(!$s->enabled('reminders'))return false;
        $sub=$this->subscription($id);
        if(!$sub||$sub['email']!==$r['recipient']||!hash_equals((string)$sub['token_hash'],$hash)||$sub['expires_at']<=gmdate('Y-m-d H:i:s'))return false;
        if($r['kind']==='consent_confirm')return $sub['status']==='pending'&&$sub['purpose']==='confirm';
        if($sub['status']!=='active'||$sub['purpose']!=='revoke')return false;
        if($r['kind']==='consent_ack')return true;
        if($r['kind']!=='announcement'||!$s->enabled('consultations'))return false;
        $event=$s->one("SELECT p.*,o.id occurrence_id,o.starts_at,o.ends_at,o.cancelled FROM open_session_occurrences o JOIN open_session_plans p ON p.id=o.plan_id JOIN landing_page_records l ON l.id=p.page_id AND l.published_json IS NOT NULL JOIN consultation_types t ON t.id=p.type_id AND t.active=1 JOIN users u ON u.id=p.advisor_id AND u.active=1 WHERE p.organization_id=? AND p.type_id=? AND p.status='planned' AND o.id=? AND o.starts_at=? AND o.cancelled=0 AND o.starts_at>UTC_TIMESTAMP() AND o.starts_at<=DATE_ADD(UTC_TIMESTAMP(),INTERVAL 24 HOUR)",[$s->org,$sub['type_id'],$r['occurrence_id'],$r['occurrence_start']]);
        return $event&&OpenConsultation::host($s,(int)$event['advisor_id'])&&(!$checkConflict||OpenConsultation::occurrenceConflict($s,$event)===null);
    }
    /** Only definitively rejected messages are eligible for an explicit new attempt. */
    public function retry(int $id):void {
        $s=$this->s;$s->requireRole('administrator');
        $s->transaction(function()use($s,$id){
            $r=$s->one("SELECT * FROM message_outbox WHERE organization_id=? AND id=? AND state='failed' AND sealed_body IS NOT NULL",[$s->org,$id]);
            if(!$r||!$this->configured()||!$this->valid($r))throw new \InvalidArgumentException('Nachricht ist nicht mehr aktuell oder der Versand nicht freigegeben.');
            $s->run("UPDATE message_outbox SET state='queued',error_code=NULL,updated_at=UTC_TIMESTAMP() WHERE id=?",[$id]);$s->audit('message.retry','message',$id);
        });
    }
    public function cancel(int $id):void {
        $s=$this->s;$s->requireRole('administrator');
        $s->transaction(function()use($s,$id){
            if(!$s->run("UPDATE message_outbox SET state='superseded',sealed_body=NULL,error_code=NULL,updated_at=UTC_TIMESTAMP() WHERE organization_id=? AND id=? AND state IN ('queued','failed')",[$s->org,$id]))throw new \InvalidArgumentException('Nachricht kann nicht mehr verworfen werden.');
            $s->audit('message.cancelled','message',$id);
        });
    }
    public function dispatch(array $cfg,?callable $connector=null,int $limit=40):int {
        $s=$this->s;if(PHP_SAPI!=='cli'||$s->user!==null)throw new PortalDenied('Nur interner Versanddienst.');
        if(!$this->configured()||!self::base($cfg))return 0;
        (new GroupRegistration($s))->sweep();
        (new IndividualBooking($s))->sweep();
        $this->scheduleAnnouncements();
        $s->transaction(fn()=>$s->run("UPDATE message_outbox SET state='unknown',sealed_body=NULL,error_code='acceptance_unknown',updated_at=UTC_TIMESTAMP() WHERE organization_id=? AND state='sending' AND updated_at<DATE_SUB(UTC_TIMESTAMP(),INTERVAL 10 MINUTE)",[$s->org]));
        // Retryable failed messages at the front of the queue may remain valid
        // indefinitely. Walk all failed payloads in bounded locked batches so
        // an invalid later payload is still erased on this worker run.
        $after=0;
        do{
            $batch=$s->transaction(function()use($s,$after){
                $rows=$s->rows("SELECT * FROM message_outbox WHERE organization_id=? AND state='failed' AND sealed_body IS NOT NULL AND id>? ORDER BY id LIMIT 200",[$s->org,$after]);
                foreach($rows as $r)if(!$this->valid($r,false))$s->run("UPDATE message_outbox SET state='superseded',sealed_body=NULL,updated_at=UTC_TIMESTAMP() WHERE id=? AND organization_id=?",[$r['id'],$s->org]);
                return $rows;
            });
            if($batch)$after=(int)end($batch)['id'];
        }while(count($batch)===200);
        $sent=0;$limit=max(1,min(100,$limit));
        foreach($s->rows("SELECT id FROM message_outbox WHERE organization_id=? AND state='queued' ORDER BY updated_at,id LIMIT ".$limit,[$s->org]) as $item){
            $id=(int)$item['id'];
            $claim=$s->transaction(fn()=>$s->run("UPDATE message_outbox SET state='sending',updated_at=UTC_TIMESTAMP() WHERE organization_id=? AND id=? AND state='queued'",[$s->org,$id]));
            if(!$claim)continue;
            $sent+=$s->transaction(function()use($s,$cfg,$connector,$id){
                $r=$s->one("SELECT * FROM message_outbox WHERE organization_id=? AND id=? AND state='sending'",[$s->org,$id]);if(!$r)return 0;
                $state='superseded';$code=null;
                if($s->privateConfig()!==$cfg||!$this->configured()){$s->run("UPDATE message_outbox SET state='queued',updated_at=UTC_TIMESTAMP() WHERE id=?",[$id]);return 0;}
                $valid=$this->valid($r);
                if(!$valid&&$this->valid($r,false)){
                    // Only a temporary local calendar conflict blocks an otherwise
                    // current message. No SMTP call has happened; preserve its
                    // encrypted capability and reconsider after the conflict clears.
                    $s->run("UPDATE message_outbox SET state='queued',error_code='schedule_conflict',updated_at=UTC_TIMESTAMP() WHERE id=?",[$id]);
                    return 0;
                }
                if($valid){
                    try{$payload=$this->open($r['sealed_body'],$this->context($r['dedupe']));$mail=new PersonalMail($s,new MailOAuth(),$connector===null?null:\Closure::fromCallable($connector));$mail->deliver($cfg,$mail->owner($r),new MailMessage($r['recipient'],$r['subject'],$payload),$r['dedupe']);$state='sent';}
                    catch(SmtpFailure $e){$code=$e->getMessage();$state=$code==='acceptance_unknown'?'unknown':'failed';}
                    catch(\Throwable){$code='delivery_error';$state='unknown';}
                }
                $s->run('UPDATE message_outbox SET state=?,error_code=?,sealed_body=?,updated_at=UTC_TIMESTAMP() WHERE id=?',[$state,$code,$state==='failed'?$r['sealed_body']:null,$id]);
                return $state==='sent'?1:0;
            });
        }
        return $sent;
    }
}
