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
        $this->s->requireRole('administrator');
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
    public static function candidate(array $f,mixed $old,array $advisorIds,bool $allowEmpty=false):array {
        $old=is_array($old)?$old:[];
        $tenant=strtolower(trim(self::string($f,'tenant_id')));$client=strtolower(trim(self::string($f,'client_id')));
        foreach([$tenant,$client] as $id)if(!preg_match('/^[0-9a-f]{8}-(?:[0-9a-f]{4}-){3}[0-9a-f]{12}$/D',$id))throw new \InvalidArgumentException('Tenant-ID und Client-ID müssen gültige GUIDs sein.');
        $secret=self::string($f,'client_secret');
        if($secret===''&&strcasecmp($tenant,is_string($old['tenant_id']??null)?$old['tenant_id']:'')===0&&strcasecmp($client,is_string($old['client_id']??null)?$old['client_id']:'')===0)$secret=is_string($old['client_secret']??null)?$old['client_secret']:'';
        if($secret===''||strlen($secret)>2048||preg_match('/[\x00-\x20\x7f]/',$secret))throw new \InvalidArgumentException('Gültigen Client Secret-Wert eingeben. Bei neuer App ist ein neuer Schlüssel erforderlich.');
        $mailboxes=$f['mailboxes']??($allowEmpty?[]:null);$users=$f['mailbox_users']??[];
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
        if((!$allowEmpty&&!$mapped)||count($mapped)>20)throw new \InvalidArgumentException('Mindestens ein und höchstens 20 aktive Beraterpostfächer zuordnen.');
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
        if(array_key_exists('connection_id',$fields))return $this->processConnection($action,$fields);
        $this->guard();$s=$this->s;
        if(!in_array($action,['graph_save','graph_test','graph_disable','graph_remove'],true))throw new PortalDenied('Unbekannte Graph-Aktion.');
        if(!PortalAuth::rate($s->db,'graph-admin:'.$s->actor(),12,600))throw new PortalDenied('Zu viele Graph-Prüfungen. Bitte später erneut versuchen.');
        // Verify current role and module under the transaction lock before any outbound request.
        $s->transaction(function(){$this->guard();});
        $raw=Config::load($this->path)['graph']??null;
        if(is_array($raw)&&isset($raw['connections']))throw new \InvalidArgumentException('Bitte die neue Mandantenverwaltung verwenden.');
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
    /** Convert the existing flat connection to a named list in memory; no destructive migration. */
    public static function connections(mixed $raw):array {
        if(!is_array($raw))return [];
        if(array_key_exists('connections',$raw)){if(!is_array($raw['connections']))throw new \InvalidArgumentException('Graph-Konfiguration ungültig.');return $raw['connections'];}
        if(empty($raw['tenant_id']))return [];
        return ['legacy'=>['name'=>'Microsoft Graph']+$raw];
    }
    private function processConnection(string $action,array $fields):string {
        $this->guard();$s=$this->s;
        if(!in_array($action,['graph_save','graph_test','graph_disable','graph_remove'],true))throw new PortalDenied('Unbekannte Graph-Aktion.');
        if(!PortalAuth::rate($s->db,'graph-admin:'.$s->actor(),12,600))throw new PortalDenied('Zu viele Graph-Prüfungen. Bitte später erneut versuchen.');
        $s->transaction(function(){$this->guard();});
        $raw=Config::load($this->path)['graph']??null;$entries=self::connections($raw);
        if(self::string($fields,'revision')!==self::revision($raw))throw new \InvalidArgumentException('Graph-Konfiguration zwischenzeitlich geändert. Seite neu laden.');
        $id=self::string($fields,'connection_id');
        if($id==='new'&&$action==='graph_save'){if(count($entries)>=20)throw new \InvalidArgumentException('Maximal 20 Verbindungen.');$id=bin2hex(random_bytes(12));$old=[];}
        else {$old=$entries[$id]??throw new \InvalidArgumentException('Verbindung nicht vorhanden.');}
        if($action==='graph_disable'||$action==='graph_remove'){
            if(self::string($fields,'confirm')!=='1')throw new \InvalidArgumentException('Aktion ausdrücklich bestätigen.');
            if($action==='graph_remove'){unset($entries[$id]);$message='Verbindung gelöscht.';}
            else {$entries[$id]['readonly_enabled']=false;unset($entries[$id]['verified_at']);$message='Verbindung deaktiviert.';}
        }else{
            if($action==='graph_save'){
                if(self::string($fields,'confirm')!=='1')throw new \InvalidArgumentException('Zugriff auf freigegebene Postfächer bestätigen.');
                $name=PortalStore::text(self::string($fields,'connection_name'),100);
                if(isset($fields['return_advisor'])){
                    $advisor=PortalStore::positive($fields['return_advisor']);PortalController::profilePermit($s,$advisor);
                    if(!in_array($advisor,$this->advisors(),true))throw new \InvalidArgumentException('Bitte dem Profil zuerst die Beraterrolle zuweisen.');
                    $posted=$fields['mailboxes']??[];$postedUsers=$fields['mailbox_users']??[];
                    if(!is_array($posted)||!is_array($postedUsers)||!array_key_exists($advisor,$posted))throw new \InvalidArgumentException('Postfach dieses Beraters fehlt.');
                    $fields['mailboxes']=($old['mailboxes']??[]);$fields['mailboxes'][$advisor]=$posted[$advisor];
                    $fields['mailbox_users']=($old['mailbox_users']??[]);$fields['mailbox_users'][$advisor]=$postedUsers[$advisor]??'';
                }
                $next=self::candidate($fields,$old,$this->advisors(),true);
            }else{
                if(($old['readonly_enabled']??false)!==true)throw new \InvalidArgumentException('Verbindung zuerst aktivieren.');
                $name=$old['name']??'Microsoft Graph';
                $next=self::candidate(['tenant_id'=>$old['tenant_id']??null,'client_id'=>$old['client_id']??null,'client_secret'=>'','mailboxes'=>$old['mailboxes']??null,'mailbox_users'=>$old['mailbox_users']??[]],$old,$this->advisors(),true);
            }
            foreach($entries as $other=>$entry)if($other!==$id&&array_intersect_key($entry['mailboxes']??[],$next['mailboxes']))throw new \InvalidArgumentException('Ein Berater ist bereits einer anderen Verbindung zugeordnet. Entfernen Sie zuerst die bisherige Zuordnung.');
            $count=$this->probe($next);$next['name']=$name;$next['verified_at']=gmdate('Y-m-d H:i:s');$entries[$id]=$next;
            $message='Microsoft Graph: Entra-Anmeldung erfolgreich. '.$count.' Postfachprüfung(en) erfolgreich.';
        }
        $active=false;foreach($entries as $entry)if(($entry['readonly_enabled']??false)===true)$active=true;
        $next=['readonly_enabled'=>$active,'connections'=>$entries,'revision'=>bin2hex(random_bytes(16))];
        $s->transaction(function()use($s,$raw,$next,$action){
            $this->guard();
            foreach($next['connections'] as $entry)if(($entry['readonly_enabled']??false)===true&&array_diff(array_keys($entry['mailboxes']),$this->advisors()))throw new \InvalidArgumentException('Beraterzuordnung hat sich geändert. Erneut prüfen.');
            $s->audit('graph.'.substr($action,6),'organization',$s->org);Config::replaceGraph($this->path,$raw,$next);
        });
        return $message;
    }
    public function render(array $draft=[],string $selected='',int $advisor=0,bool $inProfile=false,string $returnPage='profiles'):string {
        $this->guard();$explicit=$selected!==''||$inProfile||$draft;$raw=Config::load($this->path)['graph']??null;$entries=self::connections($raw);$revision=self::revision($raw);
        if($advisor&&!$selected)foreach($entries as $id=>$entry)if(isset($entry['mailboxes'][$advisor])){$selected=$id;break;}
        if(!$selected)$selected=(string)(array_key_first($entries)??'new');
        if($selected!=='new'&&!isset($entries[$selected]))$selected='new';
        $g=$entries[$selected]??[];$val=static fn(string $k):string=>is_string($g[$k]??null)?$g[$k]:'';
        $rows=[];foreach($entries as $id=>$entry){
            $hidden=['revision'=>$revision,'connection_id'=>$id,'confirm'=>'1'];
            $rows[]=[V::e($entry['name']??'Microsoft Graph'),V::e($entry['tenant_id']??''),V::e($entry['client_id']??''),V::badge(!empty($entry['readonly_enabled'])?'Aktiv':'Inaktiv'),V::e($entry['verified_at']??'–'),'<a class="button" href="?page=integrations&amp;graph_connection='.V::e($id).'#graph-edit">Bearbeiten</a>'.(!empty($entry['readonly_enabled'])?str_replace('>Testen<',' aria-label="Gespeicherte Verbindung prüfen">Testen<',V::form('graph_test','','Testen',$hidden)).V::form('graph_disable','','Deaktivieren',$hidden,true):'').V::form('graph_remove','','Löschen',$hidden,true)];
        }
        $h=V::panel('Microsoft Graph · Mandanten','<div class="panel-actions"><a class="button" href="?page=integrations&amp;graph_connection=new#graph-edit">+ Verbindung anlegen</a></div>'.V::table(['Verbindung','Tenant-ID','Client-ID','Status','Letzte erfolgreiche Prüfung','Aktionen'],$rows));
        $advisors=$this->s->advisors();$mapping=[];foreach($advisors as $a){
            $id=(int)$a['id'];$assigned='';$mail='';$conn='';$status='Nicht zugeordnet';
            foreach($entries as $key=>$entry)if(isset($entry['mailboxes'][$id])){$assigned=$entry['name']??'Microsoft Graph';$mail=$entry['mailboxes'][$id];$conn=$key;$status=!empty($entry['readonly_enabled'])?'Zugeordnet':'Inaktiv';break;}
            $mapping[]=[V::e($a['name']),V::e($assigned?:'–'),V::e($mail?:'–'),V::badge($status),'<a class="button" href="?page=profiles&amp;advisor='.$id.($conn?'&amp;graph_connection='.V::e($conn):'').'#graph-assignment">Zuordnen</a>'];
        }
        $h.=V::panel('Kalenderzuordnung',V::table(['Berater','Graph-Verbindung','Outlook-Postfach','Status','Aktionen'],$mapping));
        $status=V::panel('Verbindungsstatus',($this->s->enabled('integrations')?'<p>Integrationsmodul aktiv.</p>':'<p>Integrationsmodul separat deaktiviert oder Voraussetzung fehlt. Einrichtung und Test sind unabhängig möglich. <a href="?page=modules">Module verwalten</a></p>').'<p>Nur Kalender-Lesezugriff. Kein Outlook-Schreibzugriff, kein Teams-Link und kein SMTP-Versand.</p>');
        if(!$explicit)return $h.$status;
        if(!$inProfile)$h='';
        if($inProfile){$h='';if(!in_array($advisor,$this->advisors(),true))return V::panel('Microsoft Graph','<p>Für die Kalenderzuordnung ist die Beraterrolle erforderlich. Diese kann in der Benutzerverwaltung ergänzt werden.</p>');}
        $choices=['new'=>'Neue Verbindung'];foreach($entries as $id=>$entry)$choices[$id]=$entry['name']??'Microsoft Graph';
        $h.='<div id="graph-edit">'.V::panel('Verbindung bearbeiten','<form method="get" class="inline-select-action"><input type="hidden" name="page" value="'.($inProfile?$returnPage:'integrations').'"><input type="hidden" name="'.($inProfile?($returnPage==='users'?'edit':($returnPage==='account'?'section':'advisor')):'graph_advisor').'" value="'.($inProfile&&$returnPage==='account'?'profile':$advisor).'">'.V::select('graph_connection','Verbindung',$choices,$selected).'<button type="submit">Laden</button></form>').'</div>';
        $text=static fn(mixed $v):string=>is_string($v)&&strlen($v)<=254?$v:'';
        $form=V::field('connection_name','Bezeichnung',$text($draft['connection_name']??$val('name'))).V::field('tenant_id','Tenant-ID',$text($draft['tenant_id']??$val('tenant_id'))).V::field('client_id','Client-ID',$text($draft['client_id']??$val('client_id'))).'<label>Client Secret (Wert)<input name="client_secret" type="password" value="" autocomplete="new-password" maxlength="2048"></label><p class="form-wide muted">Bei unveränderter App leer lassen, um den gespeicherten Schlüssel beizubehalten. Der Schlüssel wird niemals angezeigt.</p>';
        $mailboxes=is_array($draft['mailboxes']??null)?$draft['mailboxes']:($g['mailboxes']??[]);$users=is_array($draft['mailbox_users']??null)?$draft['mailbox_users']:($g['mailbox_users']??[]);
        $form.='<fieldset id="graph-assignment" class="form-wide"><legend>Individuelle Postfachzuordnung</legend><p class="muted">Für Teams-Anwesenheitsberichte die Entra-Objekt-ID des Organisators angeben. Zusätzlich zur Kalender-Leseberechtigung sind die Anwendungsberechtigungen OnlineMeetings.Read.All und OnlineMeetingArtifact.Read.All sowie eine dem Organisator zugewiesene Teams-Anwendungszugriffsrichtlinie erforderlich. Kalenderprüfung allein bestätigt diese Rechte nicht.</p>';
        if($inProfile)$form.='<p class="muted">Hier wird das Postfach dieses Beraters einer Entra-App zugeordnet. Die Registrierung kann von mehreren Beratern verwendet werden. Andere Postfachzuordnungen bleiben unverändert. Änderungen an Tenant-ID, Client-ID oder Secret betreffen jedoch die gemeinsame Registrierung.</p>';
        foreach($advisors as $a){$id=(int)$a['id'];$other=false;foreach($entries as $key=>$entry)if($key!==$selected&&isset($entry['mailboxes'][$id]))$other=true;if($other){if($inProfile&&$id===$advisor)$form.='<p>Dieses Postfach ist bereits einer anderen Verbindung zugeordnet. Diese Verbindung auswählen und die Zuordnung dort bearbeiten.</p>';continue;}if($inProfile&&$id!==$advisor)continue;$form.='<fieldset class="theme-fields" id="graph-advisor-'.$id.'"><legend>'.V::e($a['name']).'</legend><div class="theme-field-grid">'.V::field('mailboxes['.$id.']','Primäre SMTP-Adresse',$text($mailboxes[$id]??''),'email',false).V::field('mailbox_users['.$id.']','UPN / Objekt-ID (optional)',$text($users[$id]??''),'text',false).'</div></fieldset>';}
        $form.='</fieldset><label class="check"><input type="checkbox" name="confirm" value="1" required> Ich habe den lesenden Zugriff auf die angegebenen Postfächer freigegeben.</label>';
        // A tenant may be created without any mailboxes; only Entra authentication is then tested.
        $h.=V::panel('Microsoft Graph – Einrichtung',V::form('graph_save',$form,'Verbindung prüfen und speichern',['revision'=>$revision,'connection_id'=>$selected]+($inProfile?['return_advisor'=>$advisor,'return_page'=>$returnPage]:[])));
        if($inProfile&&isset($entries[$selected])&&!empty($g['readonly_enabled']))$h.=V::panel('Verbindung prüfen',V::form('graph_test','','Verbindung testen',['revision'=>$revision,'connection_id'=>$selected,'return_advisor'=>$advisor,'return_page'=>$returnPage]));
        if($inProfile)$h.='<p><a href="?page=integrations">Gemeinsame Entra-App-Registrierungen verwalten</a></p>';
        return $h.$status;
    }
}
