<?php
declare(strict_types=1);
namespace SprechstundenManager;
require_once __DIR__.'/MailTemplates.php';
require_once __DIR__.'/DeliveryQueue.php';
require_once __DIR__.'/PortalTablePage.php';
use SprechstundenManager\PortalView as V;
final class MailWorkspace {
    public function __construct(private PortalStore $s){}
    /** Local configuration only. A past SMTP acceptance does not verify today's connection. */
    public static function configuration(?array $cfg):array {
        $url=MessageOutbox::validatedBaseUrl($cfg);
        $base=$url?'Konfiguriert':(empty($cfg['public_base_url'])?'Nicht eingerichtet':'Adresse prüfen');
        $smtp='Nicht freigegeben';
        $settings=null;
        try{
            $settings=SmtpProbe::deliverySettings($cfg??[]);
            if($settings){
                $smtp=$settings['staging']?'Nur Testempfänger':'Konfiguriert';
            }
        }catch(SmtpFailure $e){
            if($e->getMessage()!=='delivery_not_approved')$smtp='Konfiguration prüfen';
        }catch(\Throwable){$smtp='Konfiguration prüfen';}
        $status=$settings&&!$url?'Basisadresse prüfen':$smtp;
        $method=match($cfg['smtp_delivery']['auth']??'password'){
            'exchange_app'=>'Microsoft 365 · OAuth 2.0 (Anwendung)',
            'password'=>'SMTP mit Passwort',
            default=>'Unbekannt'
        };
        return compact('base','smtp','status','method');
    }
    /** Shared table from the E-Mail-Versand and Erinnerungen views. */
    public function announcementList():string {
        $s=$this->s;$s->requireRole('administrator');$templates=new AnnouncementTemplates($s);$rows=[];
        foreach($s->rows('SELECT id,name,active FROM consultation_types WHERE organization_id=? ORDER BY name,id',[$s->org]) as $r){
            $id=(int)$r['id'];$t=$templates->get($id);
            $rows[]=[V::e($r['name']),V::e($t['custom']?$t['send_at'].' Uhr am Termintag':'Innerhalb 24 Stunden vor Beginn'),V::e($t['subject']),V::badge($r['active']?'active':'inactive'),'<a class="button" href="?page=mail&amp;announcement='.$id.'">Bearbeiten</a><a class="button" href="?page=mail&amp;announcement='.$id.'&amp;mail_preview_mode=1">Vorschau</a>'.($t['custom']?V::form('mail_announcement_reset','','Löschen',['type'=>$id],true,'Individuelle Erinnerungsvorlage löschen und bisherigen Standard wiederherstellen?',confirmationRecord:$r['name']):'')];
        }
        return V::panel('Sprechstunden · Terminerinnerung',V::table(['Sprechstundentyp','Versandzeit','Betreff','Status','Aktionen'],$rows));
    }
    private function announcement(array $filters):string {
        $id=PortalStore::positive($filters['announcement']);$templates=new AnnouncementTemplates($this->s);$t=$templates->get($id);
        $back='<a class="button" href="?page=mail&amp;announcement='.$id.'">Zurück zur Vorlage</a>';
        if(in_array($filters['mail_preview_mode']??'', ['1','test'],true)){
            return $this->previewPanel($templates->preview($id),$filters['mail_preview_mode']==='test',$back);
        }
        if(is_array($filters['announcement_draft']??null))foreach(['subject','body','send_at'] as $k)if(is_string($filters['announcement_draft'][$k]??null))$t[$k]=$filters['announcement_draft'][$k];
        $fields='<div class="structured-form-grid mail-editor-grid"><label>Sprechstundentyp<input type="text" value="'.V::e($t['name']).'" readonly></label>'.V::field('subject','Betreff',$t['subject']).V::field('send_at','Versandzeit',$t['send_at'],'time').'<div class="mail-editor-wide">'.V::area('body','Nachricht',$t['body'],false).'</div></div><p class="muted">Versand am Termintag in der Organisationszeitzone, nur an bestätigte Empfänger und vor Terminbeginn. Liegt der Beginn vor oder auf der eingestellten Versandzeit, wird keine verspätete Erinnerung versendet. Termin, Landingpage und Widerrufslink werden automatisch ergänzt. Bereits vorgemerkte Nachrichten bleiben unverändert.</p>';
        $form=V::editorForm('mail','mail_announcement_save',$fields,'Speichern',['type'=>$id]);
        $preview='<a class="button secondary-button" href="?page=mail&amp;announcement='.$id.'&amp;mail_preview_mode=1">HTML-Vorschau</a><a class="button secondary-button" href="?page=mail&amp;announcement='.$id.'&amp;mail_preview_mode=test">Testversand simulieren</a>';
        $form=self::editorActions($form,$preview,is_array($filters['announcement_draft']??null));
        return V::panel('Sprechstunden · Terminerinnerung',$form,'','Vorschau und Simulation verwenden die gespeicherte Vorlage.');
    }
    private static function editorActions(string $form,string $preview='',bool $retry=false):string {
        $form=str_replace('class="form"', 'class="form mail-template-editor"'.($retry?' data-mail-retry="1"':''),$form);
        return str_replace('<button class="save">Speichern</button>','<button class="save">Speichern</button>'.$preview,$form);
    }
    private function previewPanel(MailMessage $mail,bool $test,string $back):string {
        $simulation=$test?'<p class="notice">MIME-Aufbereitung erfolgreich · '.strlen($mail->mime('simulation@example.invalid',str_repeat('a',64))).' Byte · Keine SMTP-Verbindung.</p>':'';
        return V::panel($test?'Testversand simulieren':'HTML-Vorschau','<p class="notice">Beispieldaten · Es wird keine Nachricht versendet, kein Versandauftrag erzeugt und kein echter Empfänger verwendet.</p>'.$simulation.'<p><strong>Empfänger:</strong> <span>'.V::e($mail->to).'</span></p>'.$mail->htmlBody(false).($mail->calendar!==null?'<p><strong>Anhang:</strong> <span>termin.ics (Kalendereintrag)</span></p>':'').'<div class="actions mail-preview-actions">'.$back.'</div>');
    }
    /** Same tenant-scoped outbox, with mutation controls only in E-Mail-Versand. */
    // Never reconstruct historic message contents, reset tokens or recipients.
    private static function templateSample(string $kind):string {
        if(!isset(MailTemplates::NAMES[$kind]))return '';
        return '<a class="button" target="_blank" rel="noopener" href="?page=mail&amp;edit='.V::e($kind).'&amp;mail_preview_mode=1" title="Aktuelle Vorlage mit Beispieldaten in neuem Tab öffnen">Vorlagenvorschau</a>';
    }
    public function messageHistory(array $filters,string $page,bool $editable):string {
        $table=new PortalTablePage($this->s);
        $names=$editable?MailTemplates::NAMES:['question_reply'=>'Fragenantwort','password_reset'=>'Passwort-Wiederherstellung','consent_confirm'=>'Einwilligung anfragen','consent_ack'=>'Einwilligung bestätigt','announcement'=>'Terminankündigung']+MailTemplates::NAMES;
        $headers=['Empfänger','Betreff','Art','Status',$editable?'Zeit (UTC)':'Angelegt (UTC)','Fehlercode','Aktionen'];
        $source='SELECT id,recipient,subject,kind,state,created_at,error_code,(sealed_body IS NOT NULL) retryable FROM message_outbox WHERE organization_id=?';
        $error=$editable?"CASE WHEN x.error_code='schedule_conflict' THEN 'Terminkonflikt – Versand zurückgestellt' ELSE x.error_code END":'x.error_code';
        $cells=static function(array $r)use($editable,$names):array{
            $row=[V::e($r['recipient']),V::e($r['subject']),V::e($names[$r['kind']]??$r['kind']),V::badge($r['state']),V::e($r['created_at']),V::e($editable&&$r['error_code']==='schedule_conflict'?'Terminkonflikt – Versand zurückgestellt':$r['error_code'])];
            $actions=self::templateSample($r['kind']);
            if($editable)$actions.=($r['state']==='failed'&&$r['retryable']?V::form('mail_retry','','Erneut versuchen',['id'=>$r['id']]):'').(in_array($r['state'],['queued','failed'],true)?V::form('mail_cancel','','Verwerfen',['id'=>$r['id']],true,'Nachricht verwerfen? Sie wird nicht zugestellt.',confirmationRecord:$r['recipient'].' · '.$r['subject']):'');
            $row[]=$actions;
            return $row;
        };
        return $table->panel($page,'messages',$editable?'Nachrichtenverlauf':'Nachrichten & Versandhistorie',$headers,$source,
            ['x.recipient','x.subject',$table->labels('x.kind',$names),$table->labels('x.state',V::STATUS_LABELS),'x.created_at',$error],$filters,$cells,[2,3],'x.created_at');
    }
    public function render(array $filters):string {
        $s=$this->s;$s->requireRole('administrator');$templates=new MailTemplates($s);
        if(isset($filters['announcement']))return $this->announcement($filters);
        $edit=$filters['edit']??'';
        if($edit!==''){
            if(!is_string($edit))throw new \InvalidArgumentException('Ungültige Vorlage.');
            $t=$templates->get($edit);if(is_array($filters['mail_draft']??null))foreach(['subject','body'] as $k)if(is_string($filters['mail_draft'][$k]??null))$t[$k]=$filters['mail_draft'][$k];
            $bookingTemplate=in_array($edit,DeliveryQueue::KINDS,true);
            if(in_array($filters['mail_preview_mode']??'', ['1','test'],true)){
                $test=$filters['mail_preview_mode']==='test';$teams=($filters['calendar_attachment']??'')!=='1';
                $url='?page=mail&amp;edit='.V::e($edit).'&amp;mail_preview_mode='.($test?'test':'1');
                if(!$bookingTemplate){
                    $example=match($edit){
                        'consent_confirm'=>'Bitte bestätige deine Anmeldung für die Terminerinnerung.',
                        'consent_ack'=>'Du erhältst künftig Erinnerungen an die offene KI-Sprechstunde.',
                        'announcement'=>'Die nächste offene KI-Sprechstunde beginnt am Montag um 11 Uhr.',
                        'question_reply'=>"Deine Frage: Wie starte ich mit KI?\nAntwort: Beginne mit einem klar abgegrenzten Anwendungsfall.",
                        'password_reset'=>'Über den folgenden Link kannst du dein Passwort neu setzen.',
                        'group_verify'=>'Bitte bestätige deine Teilnahme an der offenen KI-Sprechstunde.',
                        'group_ack'=>'Deine Anmeldung ist eingegangen. Du stehst auf der Warteliste.',
                        'group_promoted'=>'Ein Platz ist frei geworden. Deine Teilnahme ist jetzt bestätigt.',
                        'group_cancelled'=>'Deine Teilnahme wurde storniert.',
                        'group_event_cancelled'=>'Die Sprechstunde am Montag entfällt.',
                        'booking_verify'=>'Bitte bestätige deine Einzelberatung am Dienstag um 10 Uhr.',
                        'booking_access'=>'Hier kannst du deine Buchung einsehen und verwalten.',
                        'booking_moved'=>'Deine Einzelberatung wurde auf Mittwoch um 14 Uhr verschoben.',
                        'booking_cancelled'=>'Dein Beratungstermin wurde abgesagt.'
                    };
                    if(in_array($edit,['consent_confirm','group_verify','password_reset','booking_verify','booking_access'],true))$example.="\nhttps://portal.example.invalid/beispiel";
                    $sample=new MailMessage('teilnehmer@example.invalid',MailTemplates::NAMES[$edit],"Hallo Alex,\n\n".$example."\n\nDein Beratungsteam");
                    return $this->previewPanel($templates->apply($edit,$sample),$test,'<a class="button" href="?page=mail&amp;edit='.V::e($edit).'">Zurück zur Vorlage</a>');
                }
                $switch=match($edit){
                    'cancellation'=>$teams?'Mit Kalenderanhang':'Ohne Kalenderanhang (Graph-Absage)',
                    'advisor_reminder'=>$teams?'Ohne Teams-Link':'Mit Teams-Link',
                    default=>$teams?'Ohne Teams-Link / Kalenderanhang':'Mit Teams-Link'
                };
                $back='<a class="button" href="'.$url.($teams?'&amp;calendar_attachment=1':'').'">'.V::e($switch).'</a><a class="button" href="?page=mail&amp;edit='.V::e($edit).'">Zurück zur Vorlage</a>';
                return $this->previewPanel((new DeliveryQueue($s))->previewTemplate($edit,$teams),$test,$back);
            }
            $form=V::editorForm('mail','mail_template_save','<div class="structured-form-grid mail-editor-grid">'.V::field('subject','Betreff',$t['subject']).'<div class="mail-editor-wide">'.V::area('body','Nachricht',$t['body']).'</div></div><p>Die Platzhalter <code>{{betreff}}</code> und <code>{{inhalt}}</code> werden beim Versand durch den fachlichen Betreff und Inhalt ersetzt. Termine und Sicherheitslinks bleiben erhalten.</p>','Speichern',['kind'=>$edit]);
            $url='?page=mail&amp;edit='.V::e($edit).'&amp;mail_preview_mode=';$preview='<a class="button secondary-button" href="'.$url.'1">HTML-Vorschau</a><a class="button secondary-button" href="'.$url.'test">Testversand simulieren</a>';
            $form=self::editorActions($form,$preview,is_array($filters['mail_draft']??null));
            return V::panel($edit==='reminder'?'Beratungstermin · Erinnerungs-E-Mail':MailTemplates::NAMES[$edit],$form,'','Vorschau und Simulation verwenden die gespeicherte Vorlage.');
        }
        $cfg=$s->privateConfig();
        $state=self::configuration($cfg);
        $h=V::panel('Versandkonfiguration','<div class="record-context"><p>SMTP '.V::badge($state['smtp']).'</p><p>Öffentliche Basisadresse '.V::badge($state['base']).'</p></div>'.(isset($cfg['smtp_delivery']['host'])?'<p>Anmeldung über '.V::e($state['method']).'</p>':'').'<p>Die Angaben zeigen die lokale Konfiguration. Der Versandverlauf zeigt, welche Nachrichten der SMTP-Server angenommen hat. Zugangsdaten und Freigabe werden in der privaten Betreiberkonfiguration eingerichtet.</p>');
        $rows=[];foreach(MailTemplates::NAMES as $k=>$label){$t=$templates->get($k);$rows[]=[V::e($label),V::e($t['custom']?'Individuell':'Standard'),'<a class="button" href="?page=mail&amp;edit='.V::e($k).'">Bearbeiten</a><a class="button" href="?page=mail&amp;edit='.V::e($k).'&amp;mail_preview_mode=1">Vorschau</a>'.($t['custom']?V::form('mail_template_reset','','Zurücksetzen',['kind'=>$k],true,'Individuelle E-Mail-Vorlage entfernen und Standard wiederherstellen?'):'')];}
        $h=$this->announcementList().$h;
        $h.=V::panel('E-Mail-Vorlagen',V::table(['Vorlage','Status','Aktionen'],$rows));
        $h.=$this->messageHistory($filters,'mail',true);
        $table=new PortalTablePage($s);
        $transmissions='SELECT j.id,j.booking_id,j.kind,d.generation,d.state,d.updated_at,CASE WHEN d.error_code=\'demo_no_send\' THEN \'Demo · Kein Versand\' ELSE d.error_code END error_code,CASE WHEN j.kind=\'advisor_reminder\' THEN NULL ELSE c.email END email FROM delivery_transmissions d JOIN delivery_jobs j ON j.id=d.job_id JOIN bookings b ON b.id=j.booking_id JOIN contacts c ON c.id=b.contact_id AND c.organization_id=j.organization_id WHERE j.organization_id=?';
        return $h.$table->panel('mail','transmissions','Buchungsversand',['Buchung','Empfänger','Art','Version','Status','Zeit (UTC)','Fehlercode','Aktionen'],$transmissions,
            ['x.booking_id',"COALESCE(x.email,'Berater (Versandauftrag)')",$table->labels('x.kind',MailTemplates::NAMES),'x.generation',$table->labels('x.state',V::STATUS_LABELS),'x.updated_at','x.error_code'],$filters,fn($r)=>[V::e($r['booking_id']),V::e($r['email']??'Berater (Versandauftrag)'),V::e(MailTemplates::NAMES[$r['kind']]??$r['kind']),V::e($r['generation']),V::badge($r['state']),V::e($r['updated_at']),V::e($r['error_code']),self::templateSample($r['kind'])],[2,4],'x.updated_at','x.updated_at DESC,x.id DESC,x.generation DESC','x.id DESC,x.generation DESC');
    }
}
