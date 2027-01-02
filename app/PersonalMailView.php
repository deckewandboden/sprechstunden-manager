<?php
declare(strict_types=1);
namespace SprechstundenManager;
use SprechstundenManager\PortalView as V;

trait PersonalMailView {
    private static function passwordField(string $name,string $label):string {
        return '<label>'.V::e($label).'<input type="password" autocomplete="new-password" name="'.$name.'"></label>';
    }
    public function providers(array $filters):string {
        $this->guard();$this->s->requireRole('administrator');
        $p=self::str($filters,'mail_provider');
        if($p===''){
            $rows=[];
            foreach(self::PROVIDERS as $key=>$name){
                $a=$this->app($key,false);
                $rows[]=[$name,$a['enabled']?'Freigegeben':'Deaktiviert','<a class="button secondary-button" href="?page=integrations&amp;mail_provider='.$key.'">Einrichten</a>'];
            }
            return V::panel('Persönliche E-Mail-Konten',V::table(['Anbieter','Freigabe','Aktionen'],$rows),'','Die Organisation gibt Anbieter frei. Jeder Benutzer verbindet sein eigenes Konto unter „Mein Konto“.');
        }
        if(!isset(self::PROVIDERS[$p]))throw new PortalDenied('Unbekannter Anbieter.');
        $a=$this->app($p,false);
        $fields=V::select('enabled','Persönliche Konten',['no'=>'Deaktiviert','yes'=>'Freigegeben'],$a['enabled']?'yes':'no');
        if($p==='smtp'){
            $fields.=V::area('hosts','Erlaubte SMTP-Server, ein Hostname je Zeile',implode("\n",$a['hosts']??[]),false);
            $info='Nur vertrauenswürdige Server freigeben. Benutzer können Port 465 mit TLS oder 587 mit STARTTLS wählen.';
        }else{
            try{$url=MailOAuth::callback($this->s->privateConfig()??[],$p);}catch(\InvalidArgumentException $e){$url=$e->getMessage();}
            $info=($p==='microsoft'?'Exchange Online mit SMTP.Send und offline_access. SMTP AUTH für das Postfach prüfen.':'Gmail API für den Versand und Zugriff auf die E-Mail-Adresse.').'</p><p>Rückrufadresse für die Webanwendung</p><p><code>'.V::e($url).'</code>';
            if($p==='microsoft')$fields.=V::field('tenant','Mandanten-ID oder organizations',$a['tenant']??'organizations','text',false);
            $fields.=V::field('client','Client-ID',$a['client']??'','text',false).self::passwordField('secret','Client-Secret'.(!empty($a['secret'])?' · zum Beibehalten leer lassen':''));
        }
        return V::panel(self::PROVIDERS[$p],'<p>'.$info.'</p>'.V::form('pm_provider',$fields,'Speichern',['provider'=>$p,'revision'=>$a['revision']]),'<a class="button secondary-button" href="?page=integrations">‹ Zurück</a>');
    }
    public function renderMail(array $filters):string{
        $u=$this->guard();$s=$this->s;
        $id=self::str($filters,'mail_id');
        $r=$id!==''?$this->own($id):null;
        $p=$r['provider']??self::str($filters,'provider');
        $base='?page=account&amp;section=email';
        if($p!==''){
            if(!isset(self::PROVIDERS[$p])||!empty($r['is_default']))throw new PortalDenied('Konto nicht bearbeitbar.');
            $a=$this->app($p,false);
            if(!$a['enabled'])return V::panel('Anbieter deaktiviert','<a href="'.$base.'">Zurück zu den Konten</a>');
            $fields=V::field('label','Kontoname',$r['label']??'').V::field('sender','E-Mail-Adresse',$r['sender']??$s->user['email'],'email');
            $hint='Melden Sie sich mit der angegebenen E-Mail-Adresse beim Anbieter an. Anschließend senden Sie eine Testmail.';
            if($p==='smtp'){
                $d=$r?$this->open(self::ctx($r),$r['sealed']):[];
                $fields.=V::select('host','SMTP-Server',array_combine($a['hosts'],$a['hosts']),$d['host']??'')
                    .V::select('port','Verschlüsselung',[587=>'587 · STARTTLS',465=>'465 · TLS'],$d['port']??587)
                    .V::field('username','Benutzername',$d['username']??'').self::passwordField('password','Passwort oder App-Passwort');
                $hint=$r?'Bei unverändertem Server, Port und Benutzernamen kann das Passwortfeld leer bleiben.':'Verwenden Sie die Zugangsdaten Ihres E-Mail-Anbieters.';
            }
            return V::panel(self::PROVIDERS[$p],V::form('pm_connect',$fields,$p==='smtp'?'Speichern':'Anmeldung starten',['provider'=>$p,'id'=>$id,'revision'=>$r['revision']??'']),'<a class="button secondary-button" href="'.$base.'">‹ Zur Übersicht</a>',$hint);
        }
        $buttons='';$rows=[];$default='Organisation';
        foreach(self::PROVIDERS as $key=>$name){
            $apps[$key]=$this->app($key,false);
            if($apps[$key]['enabled'])$buttons.='<a class="button secondary-button" href="'.$base.'&amp;provider='.$key.'">+ '.$name.'</a>';
        }
        foreach($s->rows('SELECT * FROM personal_mail_accounts WHERE organization_id=? AND user_id=? ORDER BY is_default DESC,label',[$s->org,$u]) as $r){
            $hidden=['id'=>$r['id'],'revision'=>$r['revision']];
            $enabled=$apps[$r['provider']]['enabled'];
            $status=!$enabled?'Deaktiviert':($r['last_error']?self::explain($r['last_error']):($r['tested_at']?'Getestet':'Test ausstehend'));
            $actions=$enabled?V::form('pm_test','','Testmail',$hidden):'';
            if($r['is_default']){
                $default=$r['sender'];
                $actions.=V::form('pm_reset','','Organisation verwenden',$hidden);
            }else{
                if($enabled){
                    if($r['tested_at']&&!$r['last_error'])$actions.=V::form('pm_default','','Als Standard',$hidden);
                    $actions.='<a class="button secondary-button" href="'.$base.'&amp;mail_id='.V::e($r['id']).'">'.($r['provider']==='smtp'?'Bearbeiten':'Neu verbinden').'</a>';
                }
                $actions.=V::form('pm_remove','','Entfernen',$hidden,true,'Persönliches E-Mail-Konto entfernen?');
            }
            $rows[]=[V::e($r['label']).'<br>'.V::e($r['sender']),self::PROVIDERS[$r['provider']],($r['is_default']?'<strong>Standard</strong><br>':'').V::e($status),'<div class="actions">'.$actions.'</div>'];
        }
        $content='<p>Versand für eigene Sprechstunden über <strong>'.V::e($default).'</strong>. Systemnachrichten versendet die Organisation.</p>';
        if(!$buttons)$content.='<p>Die Organisation hat noch keinen Anbieter freigegeben.</p>';
        if($rows)$content.='<div id="personal-mail-list">'.V::table(['Konto','Anbieter','Status','Aktionen'],$rows).'</div>';
        return V::panel('Versandkonten',$content,$buttons,'Erst nach erfolgreicher Testmail lässt sich ein Konto als Standard auswählen.');
    }
}
