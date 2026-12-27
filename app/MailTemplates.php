<?php
declare(strict_types=1);
namespace SprechstundenManager;
require_once __DIR__.'/MailMessage.php';

/** Organization templates are wrappers around mandatory operation data.
 * Password/reset/withdrawal links and appointment details cannot be removed by editing a template. */
final class MailTemplates {
    const NAMES=['confirmation'=>'Buchungsbestätigung','reminder'=>'Terminerinnerung (Teilnehmer)','advisor_reminder'=>'Terminerinnerung (Berater)','reschedule'=>'Terminänderung','cancellation'=>'Terminabsage','consent_confirm'=>'Einwilligung bestätigen','consent_ack'=>'Einwilligung bestätigt','announcement'=>'Terminankündigung','question_reply'=>'Antwort auf Frage','password_reset'=>'Passwort-Wiederherstellung','group_verify'=>'Gruppenanmeldung bestätigen','group_ack'=>'Gruppenanmeldung / Warteliste','group_promoted'=>'Nachrückerbestätigung','group_cancelled'=>'Teilnahmeabsage','group_event_cancelled'=>'Gruppentermin abgesagt','booking_verify'=>'Einzelberatung bestätigen','booking_access'=>'Persönlicher Terminlink','booking_moved'=>'Einzelberatung umgebucht','booking_cancelled'=>'Einzelberatung abgesagt'];
    public function __construct(private PortalStore $s){}
    public function get(string $kind):array {
        if(!isset(self::NAMES[$kind]))throw new \InvalidArgumentException('E-Mail-Vorlage fehlt.');
        $r=$this->s->one('SELECT setting_value FROM organization_settings WHERE organization_id=? AND setting_key=?',[$this->s->org,'mail_template_'.$kind]);
        return $r?json_decode($r['setting_value'],true,16,JSON_THROW_ON_ERROR)+['custom'=>true]:['subject'=>'{{betreff}}','body'=>'{{inhalt}}','custom'=>false];
    }
    public function save(string $kind,string $subject,string $body):void {
        $s=$this->s;$s->requireRole('administrator');$this->get($kind);
        $subject=PortalStore::text($subject,250);$body=PortalStore::text($body,5000);
        if(substr_count($subject,'{{betreff}}')!==1||substr_count($body,'{{inhalt}}')!==1||preg_match('/[\x00-\x1f\x7f]/',$subject)||preg_match('/\{\{[^}]*\}\}/',str_replace('{{betreff}}','',$subject))||preg_match('/\{\{[^}]*\}\}/',str_replace('{{inhalt}}','',$body)))throw new \InvalidArgumentException('Bitte die Pflichtplatzhalter {{betreff}} und {{inhalt}} jeweils einmal beibehalten.');
        // Verify worst-case length before persisting.
        if(mb_strlen(str_replace('{{betreff}}',str_repeat('X',235),$subject))>250)throw new \InvalidArgumentException('Betreffzusatz zu lang (maximal 15 Zeichen).');
        $s->transaction(function()use($s,$kind,$subject,$body){$s->setting('mail_template_'.$kind,json_encode(['subject'=>$subject,'body'=>$body],JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE));$s->audit('mail_template.saved','organization',$s->org);});
    }
    public function reset(string $kind):void {
        $s=$this->s;$s->requireRole('administrator');$this->get($kind);
        $s->transaction(function()use($s,$kind){$s->run('DELETE FROM organization_settings WHERE organization_id=? AND setting_key=?',[$s->org,'mail_template_'.$kind]);$s->audit('mail_template.reset','organization',$s->org);});
    }
    public function apply(string $kind,MailMessage $message):MailMessage {
        $t=$this->get($kind);
        return new MailMessage($message->to,str_replace('{{betreff}}',$message->subject,$t['subject']),str_replace('{{inhalt}}',$message->text,$t['body']),$message->calendar);
    }
}

/** Individual Sprechstundentyp reminder settings. Existing types without a
 * setting deliberately keep the original rolling 24-hour delivery window. */
final class AnnouncementTemplates {
    public function __construct(private PortalStore $s){}
    public function get(int $type):array {
        $s=$this->s;$t=$s->type($type);
        $r=$s->one('SELECT setting_value FROM organization_settings WHERE organization_id=? AND setting_key=?',[$s->org,'announcement_type_'.$type]);
        $defaults=['subject'=>'Nächste Sprechstunde: '.mb_substr($t['name'],0,180),'body'=>'','send_at'=>'08:00','custom'=>false,'name'=>$t['name']];
        return $r?array_replace($defaults,json_decode($r['setting_value'],true,16,JSON_THROW_ON_ERROR),['custom'=>true,'name'=>$t['name']]):$defaults;
    }
    public function save(int $type,string $subject,string $body,string $time):void {
        $s=$this->s;$s->requireRole('administrator');$s->type($type);
        $data=self::validated($subject,$body,$time);
        $s->transaction(function()use($s,$type,$data){$s->setting('announcement_type_'.$type,json_encode($data,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE));$s->audit('announcement_template.saved','type',$type);});
    }
    public static function validated(string $subject,string $body,string $time):array {
        $subject=PortalStore::text($subject,200);$body=PortalStore::text($body,4000,false);
        if(preg_match('/[\x00-\x1f\x7f]/u',$subject))throw new \InvalidArgumentException('Der Betreff darf keine Zeilenumbrüche enthalten.');
        if(!preg_match('/^(?:[01][0-9]|2[0-3]):[0-5][0-9]$/D',$time))throw new \InvalidArgumentException('Bitte eine gültige Versandzeit (HH:MM) eingeben.');
        return ['subject'=>$subject,'body'=>$body,'send_at'=>$time];
    }
    public function reset(int $type):void {
        $s=$this->s;$s->requireRole('administrator');$s->type($type);
        $s->transaction(function()use($s,$type){$s->run('DELETE FROM organization_settings WHERE organization_id=? AND setting_key=?',[$s->org,'announcement_type_'.$type]);$s->audit('announcement_template.reset','type',$type);});
    }
    public static function due(array $t,\DateTimeImmutable $start,\DateTimeImmutable $now,\DateTimeZone $zone):bool {
        if($start<=$now||$start->getTimestamp()-$now->getTimestamp()>86400)return false;
        if(!$t['custom'])return true;
        [$hour,$minute]=array_map('intval',explode(':',$t['send_at']));
        $send=$start->setTimezone($zone)->setTime($hour,$minute);
        return $send<$start&&$now>=$send;
    }
    /** The editable greeting is additive. Date, link and withdrawal information
     * are always appended by the service; administrators cannot remove them. */
    public static function message(array $t,string $recipient,\DateTimeImmutable $start,\DateTimeZone $zone,string $url,string $withdraw):MailMessage {
        $date=$start->setTimezone($zone)->format('d.m.Y H:i');
        $body=($t['body']!==''?$t['body']."\n\n":'').$t['name']."\n".$date." Uhr (".$zone->getName().")\n".$url."\n\nEinwilligung widerrufen: ".$withdraw;
        return new MailMessage($recipient,$t['subject'],$body);
    }
    public function preview(int $type):MailMessage {
        $t=$this->get($type);$zone=new \DateTimeZone($this->s->organization()['timezone']);
        return (new MailTemplates($this->s))->apply('announcement',self::message($t,'vorschau@example.invalid',new \DateTimeImmutable('2030-01-07 11:00',$zone),$zone,'https://example.invalid/sprechstunde/','https://example.invalid/widerruf/'));
    }
}
