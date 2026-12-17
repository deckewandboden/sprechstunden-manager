<?php
declare(strict_types=1);
namespace SprechstundenManager;
require_once __DIR__.'/Config.php';
require_once __DIR__.'/GraphAvailability.php';
require_once __DIR__.'/PortalView.php';
use SprechstundenManager\PortalView as V;

/** Administrator-only, private configuration and live read-only verification.
 *  Injectable transport is used only by tests; production always calls Microsoft over TLS. */
final class GraphSetup {
    public function __construct(private PortalStore $s,private string $path,private ?\Closure $transport=null){}
    private function guard():void {
        $this->s->requireRole('administrator');$this->s->requireModule('integrations');
        if(!empty($this->s->user['mfa_setup_required']))throw new PortalDenied('Mehrfaktor-Anmeldung zuerst einrichten.');
    }
    private static function string(array $input,string $key):string {
        if(!is_string($input[$key]??null))throw new \InvalidArgumentException('Ungültige Eingabe: '.$key.'.');
        return $input[$key];
    }
    private static function revision(mixed $raw):string {
        return is_array($raw)&&is_string($raw['revision']??null)&&preg_match('/^[a-f0-9]{32}$/D',$raw['revision'])?$raw['revision']:'legacy';
    }
    /** Strictly allowlist fields and validate against current active advisors. */
    public static function candidate(array $f,mixed $old,array $advisorIds):array {
        $old=is_array($old)?$old:[];
        $tenant=strtolower(trim(self::string($f,'tenant_id')));$client=strtolower(trim(self::string($f,'client_id')));
        foreach([$tenant,$client] as $id)if(!preg_match('/^[0-9a-f]{8}-(?:[0-9a-f]{4}-){3}[0-9a-f]{12}$/D',$id))throw new \InvalidArgumentException('Tenant-ID und Client-ID müssen gültige GUIDs sein.');
        $secret=self::string($f,'client_secret');
        if($secret===''&&strcasecmp($tenant,is_string($old['tenant_id']??null)?$old['tenant_id']:'')===0&&strcasecmp($client,is_string($old['client_id']??null)?$old['client_id']:'')===0)$secret=is_string($old['client_secret']??null)?$old['client_secret']:'';
        if($secret===''||strlen($secret)>2048||preg_match('/[\x00-\x20\x7f]/',$secret))throw new \InvalidArgumentException('Gültigen Client Secret-Wert eingeben. Bei neuer App ist ein neuer Schlüssel erforderlich.');
        $mailboxes=$f['mailboxes']??null;$users=$f['mailbox_users']??[];
        if(!is_array($mailboxes)||!is_array($users))throw new \InvalidArgumentException('Ungültige Postfachzuordnung.');
        $mapped=[];$principals=[];$valid=array_fill_keys(array_map('intval',$advisorIds),true);
        foreach($mailboxes as $id=>$email){
            if(!is_int($id)||$id<1||!isset($valid[$id])||!is_string($email))throw new \InvalidArgumentException('Postfachzuordnung erfordert einen aktiven Berater.');
            $email=trim($email);$user=$users[$id]??'';
            if(!is_string($user))throw new \InvalidArgumentException('Ungültige Benutzerkennung.');
            $user=trim($user);
            if($email===''){if($user!=='')throw new \InvalidArgumentException('Zur Benutzerkennung fehlt die primäre SMTP-Adresse.');continue;}
            if(strlen($email)>254||!filter_var($email,FILTER_VALIDATE_EMAIL))throw new \InvalidArgumentException('Gültige primäre SMTP-Adresse für das Postfach eingeben.');
            if($user!==''&&!GraphAvailability::validUser($user))throw new \InvalidArgumentException('Benutzerkennung muss eine UPN-Adresse oder Entra-Objekt-ID sein.');
            $mapped[$id]=$email;if($user!=='')$principals[$id]=$user;
        }
        foreach($users as $id=>$user)if(!array_key_exists($id,$mailboxes))throw new \InvalidArgumentException('Ungültige Postfachzuordnung.');
        if(!$mapped||count($mapped)>20)throw new \InvalidArgumentException('Mindestens ein und höchstens 20 aktive Beraterpostfächer zuordnen.');
        ksort($mapped);ksort($principals);
        return ['readonly_enabled'=>true,'tenant_id'=>$tenant,'client_id'=>$client,'client_secret'=>$secret,'mailboxes'=>$mapped,'mailbox_users'=>$principals];
    }
    private function advisors():array{return array_map('intval',array_column($this->s->advisors(),'id'));}
    /** Use the same endpoint and 30-day range as the public booking flow. No returned calendar details. */
    public function probe(array $config):int {
        if(!extension_loaded('curl')&&$this->transport===null)throw new \InvalidArgumentException('PHP-cURL fehlt. Im Webspace aktivieren und erneut testen.');
        $step='Entra-Anmeldung';$count=0;$deadline=microtime(true)+25;
        try{
            $graph=new GraphAvailability($config,$this->transport);$graph->authenticate();
            $now=new \DateTimeImmutable('@'.time());
            foreach($config['mailboxes'] as $id=>$email){
                $step='Postfach '.$id.' ('.$email.')';
                if(microtime(true)>$deadline)throw new GraphConnectionError('Prüfzeit überschritten. Weniger Postfächer gleichzeitig prüfen oder Netzwerk prüfen.');
                $graph->warm((int)$id,$now,$now->modify('+30 days'));$count++;
            }
        }catch(GraphConnectionError $e){throw new \InvalidArgumentException($step.': '.$e->getMessage());}
        catch(\Throwable){throw new \InvalidArgumentException($step.': Prüfung fehlgeschlagen. Konfiguration, Microsoft-Antwort und Verbindung prüfen.');}
        return $count;
    }
    public function process(string $action,array $fields):string {
        $this->guard();$s=$this->s;
        if(!in_array($action,['graph_save','graph_test','graph_disable','graph_remove'],true))throw new PortalDenied('Unbekannte Graph-Aktion.');
        if(!PortalAuth::rate($s->db,'graph-admin:'.$s->actor(),12,600))throw new PortalDenied('Zu viele Graph-Prüfungen. Bitte später erneut versuchen.');
        // Verify current role and module under the transaction lock before any outbound request.
        $s->transaction(function(){$this->guard();});
        $raw=Config::load($this->path)['graph']??null;
        if(self::string($fields,'revision')!==self::revision($raw))throw new \InvalidArgumentException('Graph-Konfiguration zwischenzeitlich geändert. Seite neu laden.');
        if(in_array($action,['graph_disable','graph_remove'],true)){
            if(self::string($fields,'confirm')!=='1')throw new \InvalidArgumentException('Deaktivierung ausdrücklich bestätigen.');
            $next=$action==='graph_remove'?[]:(is_array($raw)?$raw:[]);
            $next['readonly_enabled']=false;
            unset($next['verified_at']);
            $message=$action==='graph_remove'?'Graph-Zugangsdaten entfernt. Nur lokale Verfügbarkeit.':'Graph deaktiviert. Nur lokale Verfügbarkeit.';
        }else{
            if($action==='graph_save'){
                if(self::string($fields,'confirm')!=='1')throw new \InvalidArgumentException('Zugriff auf freigegebene Postfächer bestätigen.');
                $next=self::candidate($fields,$raw,$this->advisors());
            }else{
                $stored=is_array($raw)?$raw:[];
                if(($stored['readonly_enabled']??false)!==true)throw new \InvalidArgumentException('Noch keine aktive Konfiguration. Zuerst einrichten.');
                $next=self::candidate(['tenant_id'=>$stored['tenant_id']??null,'client_id'=>$stored['client_id']??null,'client_secret'=>'','mailboxes'=>$stored['mailboxes']??null,'mailbox_users'=>$stored['mailbox_users']??[]],$stored,$this->advisors());
            }
            $count=$this->probe($next);$next['verified_at']=gmdate('Y-m-d H:i:s');
            $message='Microsoft Graph: Entra-Anmeldung und '.$count.' Postfachprüfung(en) erfolgreich. '.($action==='graph_save'?'Konfiguration gespeichert und Lesezugriff aktiviert.':'Gespeicherte Verbindung erneut geprüft.');
        }
        $next['revision']=bin2hex(random_bytes(16));
        // Recheck identity, module, advisor assignment and config after the network round trip.
        $s->transaction(function()use($s,$raw,$next,$action){
            $this->guard();
            if(($next['readonly_enabled']??false)===true&&array_diff(array_keys($next['mailboxes']),$this->advisors()))throw new \InvalidArgumentException('Beraterzuordnung hat sich geändert. Erneut prüfen.');
            $s->audit('graph.'.substr($action,6),'organization',$s->org);
            Config::replaceGraph($this->path,$raw,$next);
        });
        return $message;
    }
    public function render(array $draft=[]):string {
        $this->guard();$raw=Config::load($this->path)['graph']??null;$g=is_array($raw)?$raw:[];
        $val=static fn(string $k):string=>is_string($g[$k]??null)?$g[$k]:'';
        $mailboxes=is_array($g['mailboxes']??null)?$g['mailboxes']:[];$users=is_array($g['mailbox_users']??null)?$g['mailbox_users']:[];
        $active=($g['readonly_enabled']??null)===true;$revision=self::revision($raw);
        $h='<p>'.V::badge($active?'Lesezugriff aktiviert':'Nicht aktiviert').' '.V::badge($val('client_secret')!==''?'Client Secret gespeichert':'Kein Client Secret gespeichert').'</p>';
        if($this->s->graph?->configurationError())$h.='<p class="notice error">Graph-Konfiguration ungültig oder cURL nicht verfügbar. Bei aktivem Integrationsmodul werden keine Termine als verfügbar angenommen.</p>';
        if(!extension_loaded('curl'))$h.='<p class="notice error">PHP-cURL fehlt. Die Live-Verbindung kann erst nach Aktivierung getestet werden.</p>';
        if($val('verified_at')!=='')$h.='<p>Letzte erfolgreiche Prüfung: '.V::e($val('verified_at')).' UTC. Keine laufende Verfügbarkeitsgarantie; bei Buchungen wird erneut geprüft.</p>';
        $text=static fn(mixed $v):string=>is_string($v)&&strlen($v)<=254?$v:'';
        $form=V::field('tenant_id','Verzeichnis-ID (Tenant-ID)',$text($draft['tenant_id']??$val('tenant_id'))).V::field('client_id','Anwendungs-ID (Client-ID)',$text($draft['client_id']??$val('client_id')));
        $draftMail=is_array($draft['mailboxes']??null)?$draft['mailboxes']:$mailboxes;
        $draftUsers=is_array($draft['mailbox_users']??null)?$draft['mailbox_users']:$users;
        $form.='<label>Client Secret (Wert, nicht Secret-ID)<input name="client_secret" type="password" value="" autocomplete="new-password" maxlength="2048"></label><p class="muted">Leer lassen, um den bestehenden Schlüssel derselben App beizubehalten. Der gespeicherte Schlüssel wird nie angezeigt. Nach einem fehlgeschlagenen Test den neuen Schlüssel erneut eingeben.</p>';
        $form.='<h3>Beraterpostfächer</h3><p>Primäre SMTP-Adresse für jeden zu prüfenden Berater. Ist der UPN abweichend, zusätzlich UPN oder Entra-Objekt-ID eintragen. Leere Zuordnungen verwenden ausschließlich lokale Kalenderregeln.</p>';
        $advisors=$this->s->advisors();
        foreach($advisors as $a){
            $id=(int)$a['id'];
            $form.='<fieldset class="theme-fields"><legend>'.V::e($a['name']).'</legend>'.V::field('mailboxes['.$id.']','Primäre SMTP-Adresse',$text($draftMail[$id]??''),'email',false).V::field('mailbox_users['.$id.']','UPN / Objekt-ID (optional)',$text($draftUsers[$id]??''),'text',false).'</fieldset>';
        }
        if(!$advisors)$form.='<p class="notice error">Zuerst einen aktiven Berater anlegen.</p>';
        if(array_diff(array_keys($mailboxes),array_column($advisors,'id')))$h.='<p class="notice error">Gespeicherte Zuordnungen enthalten nicht mehr aktive Berater. Nach Korrektur neu prüfen und speichern.</p>';
        $form.='<label class="check"><input type="checkbox" name="confirm" value="1" required> Ich habe den lesenden Zugriff auf die angegebenen Testpostfächer freigegeben.</label>';
        $h.=V::form('graph_save',$form,'Verbindung prüfen und aktivieren',['revision'=>$revision]);
        if($active)$h.=V::form('graph_test','','Gespeicherte Verbindung prüfen',['revision'=>$revision]);
        if($active||$val('client_secret')!==''){
            if($active)$h.=V::form('graph_disable','<label class="check"><input type="checkbox" name="confirm" value="1" required> Externe Prüfung deaktivieren; Termine werden nur lokal geprüft.</label>','Deaktivieren',['revision'=>$revision],true);
            $h.=V::form('graph_remove','<label class="check"><input type="checkbox" name="confirm" value="1" required> Graph-Zugangsdaten dauerhaft aus dieser Installation entfernen.</label>','Zugangsdaten entfernen',['revision'=>$revision],true);
        }
        return V::panel('Microsoft 365 / Graph – Einrichtung',$h).V::panel('Voraussetzungen und Grenzen','<p>Microsoft Entra-App im eigenen Tenant, Anwendungsberechtigung Calendars.ReadBasic.All (oder entsprechend eng begrenzter Kalender-Lesezugriff), Administratorzustimmung und Exchange-Postfachfreigabe. Kein Benutzerpasswort verwenden.</p><p><a href="https://learn.microsoft.com/en-us/graph/api/calendar-getschedule?view=graph-rest-1.0" target="_blank" rel="noopener noreferrer">Microsoft-Dokumentation: getSchedule</a> · <a href="https://learn.microsoft.com/en-us/entra/identity-platform/v2-oauth2-client-creds-grant-flow" target="_blank" rel="noopener noreferrer">App-Anmeldung</a></p><p>Es werden nur freie und belegte Zeiten geprüft. Kein Outlook-Schreibzugriff, keine Teams-Besprechungserstellung, kein SMTP-Versand.</p>');
    }
}
