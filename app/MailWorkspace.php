<?php
declare(strict_types=1);
namespace SprechstundenManager;
require_once __DIR__.'/MailTemplates.php';
use SprechstundenManager\PortalView as V;
final class MailWorkspace {
    public function __construct(private PortalStore $s){}
    public function render(array $filters):string {
        $s=$this->s;$s->requireRole('administrator');$templates=new MailTemplates($s);
        $edit=$filters['edit']??'';
        if($edit!==''){
            if(!is_string($edit))throw new \InvalidArgumentException('Ungültige Vorlage.');
            $t=$templates->get($edit);if(is_array($filters['mail_draft']??null))foreach(['subject','body'] as $k)if(is_string($filters['mail_draft'][$k]??null))$t[$k]=$filters['mail_draft'][$k];
            return V::panel(MailTemplates::NAMES[$edit],V::editorForm('mail','mail_template_save','<p>Die Platzhalter <code>{{betreff}}</code> und <code>{{inhalt}}</code> werden beim Versand durch den fachlichen Betreff und Inhalt ersetzt. Termine und Sicherheitslinks bleiben erhalten.</p>'.V::field('subject','Betreff',$t['subject']).V::area('body','Nachricht',$t['body']),'Speichern',['kind'=>$edit]));
        }
        $cfg=$s->privateConfig();$dispatch=false;try{$dispatch=(bool)SmtpProbe::deliverySettings($cfg??[]);}catch(\Throwable){}
        $h=V::panel('Versandkonfiguration','<div class="record-context"><p>SMTP '.V::badge($dispatch?'active':'not_configured').'</p><p>Öffentliche Basisadresse '.V::badge(MessageOutbox::base($cfg)?'active':'not_configured').'</p></div><p>Der Versanddienst verarbeitet ausschließlich freigegebene Nachrichten. Die SMTP-Zugangsdaten und externe Freigabe werden in der privaten Betreiberkonfiguration eingerichtet.</p>');
        $rows=[];foreach(MailTemplates::NAMES as $k=>$label){$t=$templates->get($k);$rows[]=[V::e($label),V::e($t['custom']?'Individuell':'Standard'),'<a class="button" href="?page=mail&amp;edit='.V::e($k).'">Bearbeiten</a>'.($t['custom']?V::form('mail_template_reset','','Zurücksetzen',['kind'=>$k],true,'Individuelle E-Mail-Vorlage entfernen und Standard wiederherstellen?'):'')];}
        $h.=V::panel('E-Mail-Vorlagen',V::table(['Vorlage','Status','Aktionen'],$rows));
        $rows=$s->rows('SELECT id,recipient,subject,kind,state,created_at,error_code,(sealed_body IS NOT NULL) retryable FROM message_outbox WHERE organization_id=? ORDER BY id DESC LIMIT 300',[$s->org]);
        $h.=V::panel('Nachrichtenverlauf',V::table(['Empfänger','Betreff','Art','Status','Zeit (UTC)','Fehlercode','Aktionen'],array_map(fn($r)=>[V::e($r['recipient']),V::e($r['subject']),V::e(MailTemplates::NAMES[$r['kind']]??$r['kind']),V::badge($r['state']),V::e($r['created_at']),V::e($r['error_code']==='schedule_conflict'?'Terminkonflikt – Versand zurückgestellt':$r['error_code']),($r['state']==='failed'&&$r['retryable']?V::form('mail_retry','','Erneut versuchen',['id'=>$r['id']]):'').(in_array($r['state'],['queued','failed'],true)?V::form('mail_cancel','','Verwerfen',['id'=>$r['id']],true,'Nachricht verwerfen? Sie wird nicht zugestellt.'):'')],$rows)));
        $rows=$s->rows('SELECT j.id,j.booking_id,j.kind,d.generation,d.state,d.updated_at,d.error_code,CASE WHEN j.kind=\'advisor_reminder\' THEN NULL ELSE c.email END email FROM delivery_transmissions d JOIN delivery_jobs j ON j.id=d.job_id JOIN bookings b ON b.id=j.booking_id JOIN contacts c ON c.id=b.contact_id AND c.organization_id=j.organization_id WHERE j.organization_id=? ORDER BY d.updated_at DESC LIMIT 300',[$s->org]);
        return $h.V::panel('Buchungsversand',V::table(['Buchung','Empfänger','Art','Version','Status','Zeit (UTC)','Fehlercode'],array_map(fn($r)=>[V::e($r['booking_id']),V::e($r['email']??'Berater (Versandauftrag)'),V::e(MailTemplates::NAMES[$r['kind']]??$r['kind']),V::e($r['generation']),V::badge($r['state']),V::e($r['updated_at']),V::e($r['error_code'])],$rows)));
    }
}
