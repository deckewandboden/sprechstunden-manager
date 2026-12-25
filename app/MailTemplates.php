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
