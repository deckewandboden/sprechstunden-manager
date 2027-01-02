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
    private function verifyDirectory(array $fields):string {
        $this->guard();$s=$this->s;$advisor=PortalStore::positive($fields['return_advisor']??null);
        if(!PortalAuth::rate($s->db,'graph-admin:'.$s->actor(),12,600))throw new PortalDenied('Zu viele Graph-Prüfungen. Bitte später erneut versuchen.');
        $s->transaction(function()use($s,$advisor){$this->guard();$s->advisor($advisor);});
        $raw=Config::load($this->path)['graph']??null;
        if(self::string($fields,'revision')!==self::revision($raw))throw new StaleGraphConfiguration('Graph-Konfiguration zwischenzeitlich geändert. Seite neu laden.');
        $entry=self::connections($raw)[self::string($fields,'connection_id')]??null;
        if(!$entry||empty($entry['readonly_enabled'])||!isset($entry['mailboxes'][$advisor]))throw new \InvalidArgumentException('Aktive Postfachzuordnung fehlt.');
        try{$result=(new GraphAvailability($entry,$this->transport))->directory($advisor);}
        catch(GraphConnectionError $e){throw new \InvalidArgumentException('Entra-Benutzerprüfung fehlgeschlagen. User.Read.All (Anwendung), Administratorzustimmung und die Postfachzuordnung prüfen.');}
        $s->transaction(function()use($s,$raw,$advisor){$this->guard();$s->advisor($advisor);if((Config::load($this->path)['graph']??null)!==$raw)throw new StaleGraphConfiguration('Zuordnung inzwischen geändert.');$s->audit('graph.directory_verified','user',$advisor);});
        return 'Entra-Benutzer und primäre SMTP-Adresse bestätigt. Objekt-ID: '.$result['id'].' · UPN: '.$result['upn'].'. Kalender- und Teams-Berechtigungen separat prüfen.';
    }
    // A missing control (e.g. PHP max_input_vars) is not an explicit blank value.
    private function requireMappingFields(array $fields,array $old,?int $only=null):void {
        $boxes=$fields['mailboxes']??null;$users=$fields['mailbox_users']??null;
        foreach($this->advisors() as $id){
            if(($only!==null&&$id!==$only)||!isset($old['mailboxes'][$id]))continue;
            if(!is_array($boxes)||!array_key_exists($id,$boxes)||
                (isset($old['mailbox_users'][$id])&&(!is_array($users)||!array_key_exists($id,$users))))
                throw new \InvalidArgumentException('Postfachdaten unvollständig übertragen. Bitte Seite neu laden und Zuordnungen prüfen.');
        }
    }
    public function process(string $action,array $fields):string {
        if($action==='graph_test_directory')return $this->verifyDirectory($fields);
        if(array_key_exists('connection_id',$fields))return $this->processConnection($action,$fields);
        $this->guard();$s=$this->s;
        if(!in_array($action,['graph_save','graph_test','graph_disable','graph_remove'],true))throw new PortalDenied('Unbekannte Graph-Aktion.');
        if(!PortalAuth::rate($s->db,'graph-admin:'.$s->actor(),12,600))throw new PortalDenied('Zu viele Graph-Prüfungen. Bitte später erneut versuchen.');
        // Verify current role and module under the transaction lock before any outbound request.
        $s->transaction(function(){$this->guard();});
        $raw=Config::load($this->path)['graph']??null;
        if(is_array($raw)&&isset($raw['connections']))throw new \InvalidArgumentException('Bitte die neue Mandantenverwaltung verwenden.');
        if(self::string($fields,'revision')!==self::revision($raw))throw new StaleGraphConfiguration('Graph-Konfiguration zwischenzeitlich geändert. Seite neu laden.');
        if(in_array($action,['graph_disable','graph_remove'],true)){
            if(self::string($fields,'confirm')!=='1')throw new \InvalidArgumentException('Deaktivierung ausdrücklich bestätigen.');
            $next=$action==='graph_remove'?[]:(is_array($raw)?$raw:[]);
            $next['readonly_enabled']=false;
            unset($next['verified_at']);
            $message=$action==='graph_remove'?'Graph-Zugangsdaten entfernt. Nur lokale Verfügbarkeit.':'Graph deaktiviert. Nur lokale Verfügbarkeit.';
        }else{
            if($action==='graph_save'){
                if(self::string($fields,'confirm')!=='1')throw new \InvalidArgumentException('Zugriff auf freigegebene Postfächer bestätigen.');
                $this->requireMappingFields($fields,is_array($raw)?$raw:[]);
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
        if(!in_array($action,['graph_save','graph_test','graph_disable','graph_remove','graph_unassign'],true))throw new PortalDenied('Unbekannte Graph-Aktion.');
        if(!PortalAuth::rate($s->db,'graph-admin:'.$s->actor(),12,600))throw new PortalDenied('Zu viele Graph-Prüfungen. Bitte später erneut versuchen.');
        $s->transaction(function(){$this->guard();});
        $raw=Config::load($this->path)['graph']??null;$entries=self::connections($raw);
        if(self::string($fields,'revision')!==self::revision($raw))throw new StaleGraphConfiguration('Graph-Konfiguration zwischenzeitlich geändert. Seite neu laden.');
        $id=self::string($fields,'connection_id');
        if($id==='new'&&$action==='graph_save'){if(count($entries)>=20)throw new \InvalidArgumentException('Maximal 20 Verbindungen.');$id=bin2hex(random_bytes(12));$old=[];}
        else {$old=$entries[$id]??throw new \InvalidArgumentException('Verbindung nicht vorhanden.');}
        if($action==='graph_unassign'){
            if(self::string($fields,'confirm')!=='1')throw new \InvalidArgumentException('Entfernen ausdrücklich bestätigen.');
            $advisor=PortalStore::positive($fields['return_advisor']??'');PortalController::profilePermit($s,$advisor);
            if(!isset($old['mailboxes'][$advisor]))throw new \InvalidArgumentException('Dieses Postfach ist nicht zugeordnet.');
            unset($entries[$id]['mailboxes'][$advisor],$entries[$id]['mailbox_users'][$advisor]);
            $message='Persönliche Postfachzuordnung entfernt. Die gemeinsame Verbindung bleibt erhalten.';
        }elseif($action==='graph_disable'||$action==='graph_remove'){
            if(self::string($fields,'confirm')!=='1')throw new \InvalidArgumentException('Aktion ausdrücklich bestätigen.');
            if($action==='graph_remove'){unset($entries[$id]);$message='Verbindung gelöscht.';}
            else {$entries[$id]['readonly_enabled']=false;unset($entries[$id]['verified_at']);$message='Verbindung deaktiviert.';}
        }else{
            if($action==='graph_save'){
                if(self::string($fields,'confirm')!=='1')throw new \InvalidArgumentException('Zugriff auf freigegebene Postfächer bestätigen.');
                // A shared application registration is edited only in the central connection editor.
                if(isset($fields['return_advisor'])&&$old){
                    if(empty($old['readonly_enabled']))throw new \InvalidArgumentException('Die Verbindung zuerst in Integrationen aktivieren.');
                    foreach(['tenant_id','client_id'] as $key)$fields[$key]=$old[$key];
                    $fields['client_secret']='';$fields['connection_name']=$old['name']??'Microsoft Graph';
                }
                $name=PortalStore::text(self::string($fields,'connection_name'),100);
                if(isset($fields['return_advisor'])){
                    $advisor=PortalStore::positive($fields['return_advisor']);PortalController::profilePermit($s,$advisor);
                    if(!in_array($advisor,$this->advisors(),true))throw new \InvalidArgumentException('Bitte dem Profil zuerst die Beraterrolle zuweisen.');
                    $this->requireMappingFields($fields,$old,$advisor);
                    $posted=$fields['mailboxes']??[];$postedUsers=$fields['mailbox_users']??[];
                    if(!is_array($posted)||!is_array($postedUsers)||!array_key_exists($advisor,$posted))throw new \InvalidArgumentException('Postfach dieses Beraters fehlt.');
                    if(!is_string($posted[$advisor])||trim($posted[$advisor])==='')throw new \InvalidArgumentException('Bitte die primäre SMTP-Adresse dieses Beraters eingeben. Zum Entfernen der Zuordnung die separate Aktion verwenden.');
                    $fields['mailboxes']=($old['mailboxes']??[]);$fields['mailboxes'][$advisor]=$posted[$advisor];
                    $fields['mailbox_users']=($old['mailbox_users']??[]);$fields['mailbox_users'][$advisor]=$postedUsers[$advisor]??'';
                }else $this->requireMappingFields($fields,$old);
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
        $this->guard();$raw=Config::load($this->path)['graph']??null;$entries=self::connections($raw);$revision=self::revision($raw);
        // A retry is valid only for the same configuration. A second admin
        // may also have committed between a validation error and rendering.
        if(($draft['revision']??null)!==$revision)$draft=[];
        // One-shot, session-local handover. Never populate a stored connection.
        $start=$_SESSION['new_advisor_graph']??null;
        if($start&&$inProfile&&$returnPage==='profiles'&&$selected==='new'&&$advisor===$start['uid']){
            unset($_SESSION['new_advisor_graph']);
            if(!$draft&&$start['actor']===$this->s->actor()&&$start['org']===$this->s->org&&$start['until']>=time()){
                $v=$start['values'];
                $draft=['tenant_id'=>$v['tenant_id'],'client_id'=>$v['client_id'],'mailboxes'=>[$advisor=>$v['mail']]];
            }
        }
        $advisors=$this->s->advisors();
        $context=$inProfile?match($returnPage){'users'=>['page'=>'users','edit'=>$advisor],'account'=>['page'=>'account','section'=>'profile'],default=>['page'=>'profiles','advisor'=>$advisor]}:['page'=>'integrations'];
        $url=static fn(array $extra=[],string $anchor='graph-assignment'):string=>V::e('?'.http_build_query($context+$extra).($inProfile||$anchor==='graph-edit'?'#'.$anchor:''));
        $hidden=['revision'=>$revision]+($inProfile?['return_advisor'=>$advisor,'return_page'=>$returnPage]:[]);
        $status=V::panel('Verbindungsstatus',($this->s->enabled('integrations')?'<p>Integrationsmodul aktiv.</p>':'<p>Integrationsmodul separat deaktiviert oder Voraussetzung fehlt. Einrichtung und Test sind unabhängig möglich. <a href="?page=modules">Module verwalten</a></p>').'<p>Kalender-Lesezugriff und Teams-Anwesenheitsberichte sind getrennt zu prüfen. Outlook-Schreibzugriffe und Teams-Einladungen werden nur nach gesonderter Betreiberfreigabe durch den Hintergrunddienst verarbeitet. E-Mail-Versand separat konfigurieren.</p>');
        $newLink='<a class="button" href="'.$url(['graph_connection'=>'new'],'graph-edit').'">+ Verbindung anlegen</a>';
        // Presentation only. Never add mock connections to configuration or selection lists.
        $showExample=!$entries&&$selected===''&&class_exists(PortalExamples::class,false)
            &&PortalExamples::available()&&(new PortalExamples($this->s))->present();
        $assigned='';foreach($entries as $id=>$entry)if($advisor&&isset($entry['mailboxes'][$advisor])){$assigned=(string)$id;break;}
        $h='';
        if($inProfile){
            if(!in_array($advisor,$this->advisors(),true))return '<div id="graph-assignment">'.V::panel('Microsoft Graph','<p>Für die Kalenderzuordnung ist die aktive Beraterrolle erforderlich.</p>').'</div>';
            $rows=[];
            foreach($entries as $id=>$entry){
                $isAssigned=$assigned===(string)$id;$active=!empty($entry['readonly_enabled']);
                if($assigned!==''&&!$isAssigned)continue;
                $actions='';
                if($isAssigned&&$active)$actions.=V::form('graph_test_directory','','Entra prüfen',$hidden+['connection_id'=>$id]);
                if($isAssigned)$actions.=V::form('graph_unassign','','Zuordnung entfernen',$hidden+['connection_id'=>$id,'confirm'=>'1'],true,'Postfachzuordnung dieses Beraters entfernen? Die gemeinsame Graph-Verbindung und andere Berater bleiben erhalten.');
                if($active)$actions.='<a class="button" href="'.$url(['graph_connection'=>$id],'graph-edit').'">'.($isAssigned?'Bearbeiten':'Zuordnen').'</a>';
                else $actions.='<a class="button" href="?page=integrations&amp;graph_connection='.V::e($id).'#graph-edit">Verbindung aktivieren</a>';
                $rows[]=[V::e($entry['name']??'Microsoft Graph'),V::e($entry['mailboxes'][$advisor]??'–'),V::badge($active?($isAssigned?'Zugeordnet':'Verfügbar'):'Inaktiv'),$actions];
            }
            $body=$assigned!==''?'<p>Dieser Berater ist einer Microsoft-Graph-Verbindung zugeordnet.</p>':($entries?'<p>Vorhandene Verbindung auswählen oder eine neue Registrierung anlegen.</p>':'<p>Keine Graph-Verbindung eingerichtet. Legen Sie eine Verbindung mit einer Microsoft-Entra-App an.</p>');
            if($showExample){
                $rows[]=['Demo · Microsoft 365','beratung@example.invalid',V::badge('Simulation'),'Nur Vorschau'];
                $body='<p>Beispiel ohne Microsoft-Verbindung. Das Postfach ist diesem Konto nicht zugeordnet.</p>';
            }
            $body.=V::table(['Verbindung','Outlook-Postfach','Status','Aktionen'],$rows);
            $actions=$assigned===''&&count($entries)<20&&$selected!=='new'?$newLink:'';
            $h='<div id="graph-assignment">'.V::panel('Microsoft Graph · persönliche Postfachzuordnung',$body,$actions).'</div>';
            if($selected==='')return $h.$status;
            if($assigned!==''&&$selected!==$assigned)return $h.V::panel('Zuordnung bereits vorhanden','<p>Entfernen Sie zuerst die bestehende Zuordnung, wenn Sie den Mandanten wechseln möchten.</p>').$status;
            if($selected!=='new'&&(!isset($entries[$selected])||empty($entries[$selected]['readonly_enabled'])))return $h.V::panel('Verbindung nicht verfügbar','<p>Die gewählte Verbindung ist nicht vorhanden oder inaktiv. Verwenden Sie die Aktionen in der Übersicht.</p>').$status;
        }else{
            if($selected===''){
                $rows=[];foreach($entries as $id=>$entry){
                    $fields=['revision'=>$revision,'connection_id'=>$id,'confirm'=>'1'];
                    $rows[]=[V::e($entry['name']??'Microsoft Graph'),V::e($entry['tenant_id']??''),V::e($entry['client_id']??''),V::badge(!empty($entry['readonly_enabled'])?'Aktiv':'Inaktiv'),V::e($entry['verified_at']??'–'),'<a class="button" href="'.$url(['graph_connection'=>$id],'graph-edit').'">Bearbeiten</a>'.(!empty($entry['readonly_enabled'])?str_replace('>Testen<',' aria-label="Gespeicherte Verbindung prüfen">Testen<',V::form('graph_test','','Testen',$fields)).V::form('graph_disable','','Deaktivieren',$fields,true):'').V::form('graph_remove','','Löschen',$fields,true)];
                }
                if($showExample)$rows[]=['Demo · Microsoft 365','Beispielmandant','Beispielanwendung',V::badge('Simulation'),'Keine Live-Prüfung','Nur Vorschau'];
                $registrations='<div id="graph-registrations">'.V::panel('Microsoft Graph · Mandanten',V::table(['Verbindung','Tenant-ID','Client-ID','Status','Letzte erfolgreiche Prüfung','Aktionen'],$rows),count($entries)<20?$newLink:'').'</div>';
                $mapping=[];foreach($advisors as $a){
                    $id=(int)$a['id'];$name='';$mail='';$tenant='';$state='Nicht zugeordnet';
                    foreach($entries as $entry)if(isset($entry['mailboxes'][$id])){$name=$entry['name']??'Microsoft Graph';$mail=$entry['mailboxes'][$id];$tenant=$entry['tenant_id']??'';$state=!empty($entry['readonly_enabled'])?'Zugeordnet':'Inaktiv';break;}
                    $mapping[]=[V::e($a['name']),V::e($mail?:'–'),V::e($tenant?:'–'),V::e($name?:'–'),V::badge($state),'<a class="button" href="?page=profiles&amp;advisor='.$id.'#graph-assignment">Bearbeiten</a>'];
                }
                // Personal mapping is the main workspace, shared registrations are
                // a separate administration table. No credentials or mappings are changed.
                $overview='<div id="graph-overview">'.V::panel('Microsoft Graph · Übersicht',V::table(['Berater','Outlook-Postfach','Tenant-ID','Graph-Verbindung','Status','Aktionen'],$mapping),'','Integrationsmodul: '.($this->s->enabled('integrations')?'Aktiv':'Inaktiv').'. Postfachzuordnungen werden im jeweiligen Beraterprofil bearbeitet.').'</div>';
                return $overview.$registrations.$status;
            }
            if($selected!=='new'&&!isset($entries[$selected]))return V::panel('Verbindung nicht vorhanden','<p>Die Verbindung existiert nicht mehr.</p><p><a class="button" href="?page=integrations">Zur Übersicht</a></p>').$status;
        }
        if($selected==='new'&&count($entries)>=20)return $h.V::panel('Verbindung anlegen','<p>Maximal 20 Verbindungen möglich.</p>').$status;
        $g=$entries[$selected]??[];$val=static fn(string $k):string=>is_string($g[$k]??null)?$g[$k]:'';
        $text=static fn(mixed $v):string=>is_string($v)&&strlen($v)<=254?$v:'';
        $personal=$inProfile&&$selected!=='new';
        $form='';
        if($personal){
            $form='<p class="form-wide">Verbindung: <strong>'.V::e($val('name')?:'Microsoft Graph').'</strong>. Die gemeinsamen App-Zugangsdaten werden in <a href="?page=integrations&amp;graph_connection='.V::e($selected).'#graph-edit">Organisation · Anbieter &amp; Dienste</a> verwaltet.</p>';
        }else{
            $form='<p class="form-wide" id="graph-app-access"><strong>Microsoft 365 für Organisationen</strong> · Diese Verbindung benötigt eine App-Registrierung in Microsoft Entra ID. Private Microsoft-Konten mit Microsoft 365 Family können hier nicht angemeldet werden.</p>';
            $form.='<details class="form-wide" id="graph-setup-guide"><summary>Wo finde ich die Zugangsdaten?</summary>'
                .'<ol><li>Öffne das <a href="https://entra.microsoft.com/" target="_blank" rel="noopener noreferrer">Microsoft Entra Admin Center</a> mit einem berechtigten Geschäftskonto. Prüfe, ob die richtige Organisation ausgewählt ist.</li>'
                .'<li>Wähle unter <strong>Entra ID → App-Registrierungen</strong> die App für den SprechstundenManager aus. Falls sie fehlt, registriere sie für diesen Mandanten.</li>'
                .'<li>Übernimm aus der Übersicht die <strong>Verzeichnis-ID</strong> als Tenant-ID und die <strong>Anwendungs-ID</strong> als Client-ID.</li>'
                .'<li>Unter <strong>Zertifikate &amp; Geheimnisse</strong> kannst du einen geheimen Clientschlüssel erstellen. Kopiere sofort den einmal sichtbaren <strong>Wert</strong> ins Feld Client Secret. Die Geheimnis-ID und ein Token aus dem Graph Explorer sind dafür ungeeignet.</li>'
                .'<li>Lass die erforderlichen Anwendungsberechtigungen für Microsoft Graph von der Administration genehmigen. Ordne im Beraterprofil das Outlook-Postfach und für Teams-Berichte die Objekt-ID des Organisators aus <strong>Entra ID → Benutzer</strong> zu.</li></ol></details>';
            $form.=V::field('connection_name','Bezeichnung',$text($draft['connection_name']??$val('name'))).V::field('tenant_id','Tenant-ID',$text($draft['tenant_id']??$val('tenant_id'))).V::field('client_id','Client-ID',$text($draft['client_id']??$val('client_id'))).'<label>Client Secret (Wert)<input name="client_secret" type="password" value="" autocomplete="new-password" maxlength="2048" aria-describedby="graph-app-access graph-secret-help"'.($selected==='new'?' required':'').'></label>';
            $form.='<p class="form-wide muted" id="graph-secret-help">Verwende den Wert des geheimen Clientschlüssels aus der App-Registrierung. Gib hier niemals dein Microsoft-Passwort ein.'.($selected==='new'?'':' Bei unveränderter App leer lassen, um den gespeicherten Schlüssel beizubehalten. Änderungen betreffen alle zugeordneten Berater.').'</p>';
        }
        $mailboxes=is_array($draft['mailboxes']??null)?$draft['mailboxes']:($g['mailboxes']??[]);$users=is_array($draft['mailbox_users']??null)?$draft['mailbox_users']:($g['mailbox_users']??[]);
        $form.='<fieldset class="form-wide"><legend>Outlook-Postfach'.($inProfile?'':' / Beraterzuordnung').'</legend>';
        foreach($advisors as $a){
            $id=(int)$a['id'];if($inProfile&&$id!==$advisor)continue;
            $other=false;foreach($entries as $key=>$entry)if($key!==$selected&&isset($entry['mailboxes'][$id]))$other=true;if($other)continue;
            $form.='<fieldset class="theme-fields" id="graph-advisor-'.$id.'"><legend>'.V::e($a['name']).'</legend><div class="theme-field-grid">'.V::field('mailboxes['.$id.']','Primäre SMTP-Adresse',$text($mailboxes[$id]??''),'email',$inProfile).V::field('mailbox_users['.$id.']','UPN / Entra-Objekt-ID (optional)',$text($users[$id]??''),'text',false).'</div></fieldset>';
        }
        $form.='<details><summary>Voraussetzungen für Teams-Anwesenheitsberichte</summary><p>Entra-Objekt-ID des Organisators, OnlineMeetings.Read.All und OnlineMeetingArtifact.Read.All sowie eine dem Organisator zugewiesene Teams-Anwendungszugriffsrichtlinie erforderlich. Kalenderprüfung allein bestätigt diese Rechte nicht.</p></details></fieldset>';
        $form.='<label class="check"><input type="checkbox" name="confirm" value="1" required> Ich habe den lesenden Zugriff auf die angegebenen Postfächer freigegeben.</label>';
        $button=$personal?'Postfach prüfen und zuordnen':'Verbindung prüfen und speichern';
        $editor=V::form('graph_save',$form,$button,$hidden+['connection_id'=>$selected]);
        $editor=str_replace('<button type="reset" class="cancel">Abbrechen</button>','<a class="button cancel" href="'.$url().'">Abbrechen</a>',$editor);
        $title=$personal?($assigned!==''?'Postfachzuordnung bearbeiten':'Postfach zuordnen'):($selected==='new'?'Neue Microsoft-Graph-Verbindung anlegen':'Microsoft-Graph-Verbindung bearbeiten');
        $h.='<div id="graph-edit">'.V::panel($title,$editor).'</div>';
        if($personal&&$assigned!=='')$h.=V::panel('Verbindung prüfen',V::form('graph_test','','Verbindung testen',$hidden+['connection_id'=>$selected]));
        return $h.$status;
    }
}
