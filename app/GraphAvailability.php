<?php
declare(strict_types=1);
namespace SprechstundenManager;
/** Only fixed, localized diagnostics may escape to the administrator. */
final class GraphConnectionError extends \RuntimeException {}
/** Read-only Microsoft Graph getSchedule adapter. No calendar creation or invitation API. */
final class GraphAvailability {
    private bool $configurationError=false;
    private ?string $token=null;
    private array $cache=[];
    private array $delegates=[];
    private bool $aggregate=false;
    private \Closure $transport;
    public function __construct(private array $config,?callable $transport=null) {
        if(array_key_exists('connections',$config)){
            $this->aggregate=true;
            if(!is_array($config['connections'])||count($config['connections'])>20)throw new \InvalidArgumentException('Graph configuration invalid');
            foreach($config['connections'] as $entry){
                if(!is_array($entry)||array_key_exists('connections',$entry))throw new \InvalidArgumentException('Graph configuration invalid');
                if(($entry['readonly_enabled']??false)!==true)continue;
                $child=new self($entry,$transport);
                foreach($entry['mailboxes'] as $id=>$email){
                    if(isset($this->delegates[$id]))throw new \InvalidArgumentException('Graph mailbox assigned more than once');
                    $this->delegates[$id]=$child;
                }
            }
            return;
        }
        foreach(['tenant_id','client_id'] as $k)if(!is_string($config[$k]??null)||!preg_match('/^[0-9a-f]{8}-(?:[0-9a-f]{4}-){3}[0-9a-f]{12}$/iD',$config[$k]))throw new \InvalidArgumentException('Graph configuration invalid');
        if(!is_string($config['client_secret']??null)||$config['client_secret']===''||!is_array($config['mailboxes']??null))throw new \InvalidArgumentException('Graph configuration invalid');
        foreach($config['mailboxes'] as $id=>$email)if(!preg_match('/^[1-9][0-9]*$/D',(string)$id)||!is_string($email)||!filter_var($email,FILTER_VALIDATE_EMAIL))throw new \InvalidArgumentException('Graph mailbox invalid');
        $users=$config['mailbox_users']??[];
        if(!is_array($users))throw new \InvalidArgumentException('Graph mailbox user invalid');
        foreach($users as $id=>$user)if(!isset($config['mailboxes'][$id])||!is_string($user)||!self::validUser($user))throw new \InvalidArgumentException('Graph mailbox user invalid');
        if($transport===null&&!extension_loaded('curl'))throw new \RuntimeException('Graph requires cURL');
        $this->transport=$transport!==null?\Closure::fromCallable($transport):self::http(...);
    }
    public static function validUser(string $user):bool {
        return strlen($user)<=254&&(filter_var($user,FILTER_VALIDATE_EMAIL)!==false||preg_match('/^[0-9a-f]{8}-(?:[0-9a-f]{4}-){3}[0-9a-f]{12}$/iD',$user)===1);
    }
    public static function configured(array $config):?self {return ($config['graph']['readonly_enabled']??false)===true?new self($config['graph']):null;}
    /** Malformed private configuration blocks availability when integrations are enabled, not administration.
     *  Construct even before a module toggle; the store rechecks the module under its mutation lock. No network here. */
    public static function forPortal(array $config):?self {
        if(!array_key_exists('graph',$config))return null;
        $raw=$config['graph'];
        if(is_array($raw)&&(!array_key_exists('readonly_enabled',$raw)||$raw['readonly_enabled']===false))return null;
        try{
            if(!is_array($raw)||($raw['readonly_enabled']??null)!==true)throw new \InvalidArgumentException('Graph configuration invalid');
            return self::configured($config);
        }catch(\InvalidArgumentException|\RuntimeException){
            $unavailable=new self(['tenant_id'=>'00000000-0000-0000-0000-000000000000','client_id'=>'00000000-0000-0000-0000-000000000000','client_secret'=>'unavailable','mailboxes'=>[]],static fn()=>throw new \RuntimeException('Graph configuration unavailable'));
            $unavailable->configurationError=true;return $unavailable;
        }
    }
    /** A preview result is valid only within its read operation. Keep the
     * transport and access token, never a prior transaction's calendar data. */
    public function discardAvailability():void {
        $this->cache=[];
        $this->previewView=null;
        foreach($this->delegates as $delegate)$delegate->discardAvailability();
    }
    public function configurationError():bool{return $this->configurationError;}
    public function mapped(int $advisor):bool{return $this->configurationError||($this->aggregate?isset($this->delegates[$advisor]):isset($this->config['mailboxes'][$advisor]));}
    /** Stable in-memory fingerprint of the current organizer mapping; never persisted. */
    public function attendanceIdentity(int $advisor):?string {
        if($this->configurationError)return null;
        if($this->aggregate)return isset($this->delegates[$advisor])?$this->delegates[$advisor]->attendanceIdentity($advisor):null;
        $user=$this->config['mailbox_users'][$advisor]??'';
        if(!isset($this->config['mailboxes'][$advisor])||!preg_match('/^[0-9a-f]{8}-(?:[0-9a-f]{4}-){3}[0-9a-f]{12}$/iD',$user))return null;
        return hash('sha256',json_encode([$this->config['tenant_id'],$this->config['client_id'],$this->config['mailboxes'][$advisor],$user,$this->config['client_secret']],JSON_THROW_ON_ERROR));
    }
    public function mappingCount():int{return $this->aggregate?count($this->delegates):count($this->config['mailboxes']);}
    /** Classify only known codes; never return Microsoft error_description, response bodies or credentials. */
    public static function httpFailure(bool $oauth,int $status,array $payload,bool $teams=false):GraphConnectionError {
        if($oauth){
            $codes=is_array($payload['error_codes']??null)?$payload['error_codes']:[];
            if(in_array(7000222,$codes,true))return new GraphConnectionError('Client Secret abgelaufen. Einen neuen geheimen Clientschlüssel erstellen.');
            if(in_array(7000215,$codes,true)||in_array(7000218,$codes,true))return new GraphConnectionError('Client Secret ungültig. Den Wert des Schlüssels verwenden, nicht die Secret-ID.');
            if(in_array(700016,$codes,true))return new GraphConnectionError('App nicht gefunden. Client-ID und Tenant-ID prüfen.');
            if(in_array(90002,$codes,true))return new GraphConnectionError('Tenant nicht gefunden. Verzeichnis-ID prüfen.');
            if(in_array(65001,$codes,true))return new GraphConnectionError('Administratorzustimmung fehlt. Anwendungsberechtigungen in Entra prüfen.');
            if(($payload['error']??null)==='invalid_client')return new GraphConnectionError('Entra lehnt die App-Anmeldung ab. Tenant-ID, Client-ID und Client Secret prüfen.');
        }
        return new GraphConnectionError(match($status){
            400=>'Microsoft weist die Anfrage zurück. App- und Postfachdaten prüfen (HTTP 400).',
            401=>'Microsoft akzeptiert die Anmeldung nicht (HTTP 401).',
            403=>$teams?'Teams-Zugriff verweigert (HTTP 403). Anwendungsberechtigungen, Administratorzustimmung und Teams-Anwendungszugriffsrichtlinie prüfen.':'Kalenderzugriff verweigert (HTTP 403). Anwendungsberechtigungen, Administratorzustimmung und Exchange-Postfachfreigabe prüfen.',
            404=>$teams?'Teams-Besprechung oder Bericht nicht gefunden (HTTP 404). Organisator, Besprechung und Bericht prüfen.':'Postfach oder Benutzer nicht gefunden (HTTP 404). Primäre SMTP-Adresse und UPN bzw. Objekt-ID prüfen.',
            429=>'Microsoft begrenzt derzeit die Anfragen (HTTP 429). Bitte später erneut testen.',
            500,502,503,504=>'Microsoft-Dienst vorübergehend nicht verfügbar (HTTP '.$status.').',
            default=>'Microsoft-Anfrage fehlgeschlagen (HTTP '.$status.').'
        });
    }
    private static function http(string $url,array $headers,string $body):array {
        $curl=curl_init($url);$response='';
        curl_setopt_array($curl,[CURLOPT_CUSTOMREQUEST=>$body===''?'GET':'POST',CURLOPT_HTTPHEADER=>$headers,CURLOPT_CONNECTTIMEOUT=>4,CURLOPT_TIMEOUT=>10,CURLOPT_FOLLOWLOCATION=>false,CURLOPT_PROTOCOLS=>CURLPROTO_HTTPS,CURLOPT_SSL_VERIFYPEER=>true,CURLOPT_SSL_VERIFYHOST=>2,CURLOPT_WRITEFUNCTION=>static function($ch,string $chunk)use(&$response){if(strlen($response)+strlen($chunk)>2000000)return 0;$response.=$chunk;return strlen($chunk);}]);
        if($body!=='')curl_setopt($curl,CURLOPT_POSTFIELDS,$body);
        try{
            if(curl_exec($curl)===false){
                $errno=curl_errno($curl);
                throw new GraphConnectionError(match($errno){
                    6=>'Microsoft-Host nicht auflösbar. DNS prüfen.',
                    7=>'Microsoft nicht erreichbar. Ausgehendes HTTPS prüfen.',
                    28=>'Zeitüberschreitung. Netzwerk oder Microsoft-Dienst prüfen.',
                    35,51,60,77=>'TLS-Zertifikatsprüfung fehlgeschlagen. CA-Zertifikate und Serverzeit prüfen.',
                    default=>'HTTPS-Verbindung zu Microsoft fehlgeschlagen.'
                });
            }
            $status=(int)curl_getinfo($curl,CURLINFO_RESPONSE_CODE);
        }finally{curl_close($curl);}
        $payload=json_decode($response,true,64);
        if($status!==200)throw self::httpFailure(str_starts_with($url,'https://login.microsoftonline.com/'),$status,is_array($payload)?$payload:[],str_contains((string)parse_url($url,PHP_URL_PATH),'/onlineMeetings'));
        if(!is_array($payload))throw new GraphConnectionError('Microsoft hat keine gültige JSON-Antwort geliefert.');
        return $payload;
    }
    private function accessToken():string {
        if($this->token!==null)return $this->token;
        $r=($this->transport)('https://login.microsoftonline.com/'.$this->config['tenant_id'].'/oauth2/v2.0/token',['Content-Type: application/x-www-form-urlencoded'],http_build_query(['grant_type'=>'client_credentials','client_id'=>$this->config['client_id'],'client_secret'=>$this->config['client_secret'],'scope'=>'https://graph.microsoft.com/.default']));
        if(!is_string($r['access_token']??null)||!preg_match('/^[A-Za-z0-9._~+\/=-]+$/D',$r['access_token'])||strlen($r['access_token'])>20000)throw new GraphConnectionError('Entra hat kein gültiges Zugriffstoken geliefert.');
        return $this->token=$r['access_token'];
    }
    public function authenticate():void {
        if($this->configurationError)throw new GraphConnectionError('Graph-Konfiguration ungültig.');
        if($this->aggregate){foreach($this->delegates as $child)$child->authenticate();return;}
        $this->accessToken();
    }
    public static function scheduleTime(array $v):\DateTimeImmutable {
        if(($v['timeZone']??null)!=='UTC'||!is_string($v['dateTime']??null)||!preg_match('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d(?:\.\d{1,7})?Z?$/D',$v['dateTime']))throw new \RuntimeException('Graph time invalid');
        $d=\DateTimeImmutable::createFromFormat('!Y-m-d\TH:i:s',substr($v['dateTime'],0,19),new \DateTimeZone('UTC'));
        if(!$d||$d->format('Y-m-d\TH:i:s')!==substr($v['dateTime'],0,19))throw new \RuntimeException('Graph time invalid');
        // Busy windows must not shrink on fractional timestamps; handled by whole-second conservative overlap.
        return $d;
    }
    public static function parse(array $response,string $mailbox):array {
        // A partial or failed response must never be cached as an empty calendar.
        if(isset($response['error'])||isset($response['@odata.nextLink']))throw new \RuntimeException('Graph schedule incomplete');
        $rows=$response['value']??null;
        if(is_array($rows)&&isset($rows[0]['error'])&&is_array($rows[0]['error'])){
            $code=$rows[0]['error']['responseCode']??null;
            throw new GraphConnectionError(match($code){
                '5006',5006=>'Der Kalender enthält zu viele Einträge. Einen kleineren Zeitraum bzw. ein Testpostfach verwenden.',
                'ErrorMailRecipientNotFound','ErrorInvalidUser','ErrorMailboxNotEnabledForRESTAPI'=>'Postfach nicht gefunden oder nicht für Exchange Online verfügbar.',
                'ErrorAccessDenied'=>'Postfachzugriff verweigert. Exchange-Freigabe prüfen.',
                default=>'Microsoft konnte die Frei/Gebucht-Informationen für das Postfach nicht liefern.'
            });
        }
        if(!is_array($rows)||!array_is_list($rows)||count($rows)!==1||!is_array($rows[0])||isset($rows[0]['error'])||!is_string($rows[0]['scheduleId']??null)||strcasecmp($rows[0]['scheduleId'],$mailbox)!==0||!is_array($rows[0]['scheduleItems']??null)||!array_is_list($rows[0]['scheduleItems']))throw new \RuntimeException('Graph schedule unavailable');
        if(isset($rows[0]['scheduleItems@odata.nextLink']))throw new \RuntimeException('Graph schedule incomplete');
        $busy=[];
        foreach($rows[0]['scheduleItems'] as $item){
            if(!is_array($item)||!is_array($item['start']??null)||!is_array($item['end']??null))throw new \RuntimeException('Graph schedule invalid');
            $start=self::scheduleTime($item['start']);$end=self::scheduleTime($item['end']);
            // Compare the original 100 ns precision before rounding conservatively to seconds.
            $fraction=static function(string $value):int{preg_match('/\.(\d{1,7})Z?$/D',$value,$m);return isset($m[1])?(int)str_pad($m[1],7,'0'):0;};
            $startFraction=$fraction($item['start']['dateTime']);$endFraction=$fraction($item['end']['dateTime']);
            if($end<$start||($end==$start&&$endFraction<=$startFraction))throw new \RuntimeException('Graph interval invalid');
            if($endFraction>0)$end=$end->modify('+1 second');
            if(($item['status']??'unknown')!=='free')$busy[]=[$start,$end];
        }
        // Subjects, locations and all other Graph metadata are discarded.
        return $busy;
    }
    public function warm(int $advisor,\DateTimeImmutable $start,\DateTimeImmutable $end):void {
        if($start>=$end||$end->getTimestamp()-$start->getTimestamp()>31*86400)throw new \InvalidArgumentException('Graph interval must be at most 31 days');
        if($this->configurationError)throw new \RuntimeException('Graph configuration unavailable');
        if(!$this->mapped($advisor))return;
        if($this->aggregate){$this->delegates[$advisor]->warm($advisor,$start,$end);return;}
        // Explicit refresh must invalidate stale data even if Microsoft returns an error.
        unset($this->cache[$advisor]);
        $mailbox=$this->config['mailboxes'][$advisor];$user=$this->config['mailbox_users'][$advisor]??$mailbox;$utc=new \DateTimeZone('UTC');
        $format=static fn(\DateTimeImmutable $v)=>['dateTime'=>$v->setTimezone($utc)->format('Y-m-d\TH:i:s'),'timeZone'=>'UTC'];
        $response=($this->transport)('https://graph.microsoft.com/v1.0/users/'.rawurlencode($user).'/calendar/getSchedule',['Authorization: Bearer '.$this->accessToken(),'Content-Type: application/json','Prefer: outlook.timezone="UTC"'],json_encode(['schedules'=>[$mailbox],'startTime'=>$format($start),'endTime'=>$format($end),'availabilityViewInterval'=>5],JSON_THROW_ON_ERROR));
        $this->cache[$advisor]=[$start,$end,self::parse($response,$mailbox)];
    }
    /** Explicit read-only calendar overlay. No subjects or locations are returned or persisted. */
    public function busyIntervals(int $advisor,\DateTimeImmutable $start,\DateTimeImmutable $end):array {
        if($this->configurationError||!$this->mapped($advisor))throw new GraphConnectionError('Kein prüfbarer Microsoft-Graph-Zugang.');
        if($this->aggregate)return $this->delegates[$advisor]->busyIntervals($advisor,$start,$end);
        $this->warm($advisor,$start,$end);
        return $this->cache[$advisor][2]??throw new GraphConnectionError('Microsoft-Kalender nicht verfügbar.');
    }
    /** GET-only artifact retrieval. Fixed Graph origin, bounded pagination, no token in URLs. */
    private function graphCollection(string $url):array {
        $items=[];$expected=null;$path=parse_url($url,PHP_URL_PATH);$visited=[];
        for($page=0;$page<30;$page++){
            if(!str_starts_with($url,'https://graph.microsoft.com/v1.0/')||parse_url($url,PHP_URL_PATH)!==$path||isset($visited[$url]))throw new GraphConnectionError('Ungültige Microsoft-Folgeseite.');
            $visited[$url]=true;
            $r=($this->transport)($url,['Authorization: Bearer '.$this->accessToken(),'Accept: application/json'],'');
            if(isset($r['error'])||!isset($r['value'])||!is_array($r['value'])||!array_is_list($r['value']))throw new GraphConnectionError('Microsoft-Anwesenheitsdaten sind unvollständig.');
            foreach($r['value'] as $item){if(!is_array($item))throw new GraphConnectionError('Ungültige Microsoft-Anwesenheitsdaten.');$items[]=$item;if(count($items)>10000)throw new GraphConnectionError('Anwesenheitsbericht überschreitet die Verarbeitungsgrenze.');}
            if(array_key_exists('@odata.count',$r)){
                $count=$r['@odata.count'];
                if(is_string($count)&&preg_match('/^[0-9]+$/D',$count))$count=(int)$count;
                if(!is_int($count)||$count<0||($expected!==null&&$expected!==$count))throw new GraphConnectionError('Widersprüchliche Anzahl an Microsoft-Datensätzen.');
                $expected=$count;
            }
            if(!isset($r['@odata.nextLink'])){
                if($expected!==null){
                    $ids=[];
                    foreach($items as $item){
                        if(!is_string($item['id']??null)||trim($item['id'])===''||isset($ids[$item['id']]))throw new GraphConnectionError('Microsoft liefert fehlende oder doppelte Datensatz-IDs.');
                        $ids[$item['id']]=true;
                    }
                }
                if($expected!==null&&count($items)!==$expected)throw new GraphConnectionError('Microsoft-Anwesenheitsdaten sind unvollständig.');
                return $items;
            }
            if(!is_string($r['@odata.nextLink']))throw new GraphConnectionError('Ungültige Microsoft-Folgeseite.');
            $url=$r['@odata.nextLink'];
        }
        throw new GraphConnectionError('Microsoft-Anwesenheitsbericht ist nicht vollständig abrufbar.');
    }
    public static function attendanceTime(string $value):\DateTimeImmutable {
        if(!preg_match('/^([0-9]{4})-([0-9]{2})-([0-9]{2})T([0-9]{2}):([0-9]{2}):([0-9]{2})(?:\.[0-9]{1,7})?(?:Z|[+-]([0-9]{2}):([0-9]{2}))$/D',$value,$m)
          ||!checkdate((int)$m[2],(int)$m[3],(int)$m[1])||(int)$m[4]>23||(int)$m[5]>59||(int)$m[6]>59
          ||(isset($m[7])&&((int)$m[7]>14||(int)$m[8]>59||((int)$m[7]===14&&(int)$m[8]!==0))))throw new GraphConnectionError('Ungültige Microsoft-Zeitdaten.');
        try{$t=new \DateTimeImmutable($value);$errors=\DateTimeImmutable::getLastErrors();}catch(\Exception){throw new GraphConnectionError('Ungültige Microsoft-Zeitdaten.');}
        if($errors!==false&&($errors['warning_count']||$errors['error_count']))throw new GraphConnectionError('Ungültige Microsoft-Zeitdaten.');
        return $t;
    }
    public function attendance(int $advisor,string $join,\DateTimeImmutable $start,\DateTimeImmutable $end):array {
        if($start>=$end)throw new GraphConnectionError('Ungültiger Sprechstundenzeitraum.');
        if($this->configurationError||!$this->mapped($advisor))throw new GraphConnectionError('Kein prüfbarer Microsoft-Graph-Zugang für diesen Gastgeber.');
        if($this->aggregate)return $this->delegates[$advisor]->attendance($advisor,$join,$start,$end);
        $user=$this->config['mailbox_users'][$advisor]??'';
        if(!preg_match('/^[0-9a-f]{8}-(?:[0-9a-f]{4}-){3}[0-9a-f]{12}$/iD',$user))throw new GraphConnectionError('Für Teams-Anwesenheit die Entra-Objekt-ID des Organisators im Beraterprofil hinterlegen.');
        $join=OpenConsultation::url($join);
        if($join==='')throw new GraphConnectionError('Teams-Besprechungslink fehlt.');
        $base='https://graph.microsoft.com/v1.0/users/'.rawurlencode($user).'/onlineMeetings';
        $meetings=$this->graphCollection($base.'?%24filter='.rawurlencode("JoinWebUrl eq '".str_replace("'","''",$join)."'"));
        if(count($meetings)!==1||!is_string($meetings[0]['id']??null)||$meetings[0]['id']==='')throw new GraphConnectionError('Teams-Besprechung nicht eindeutig gefunden.');
        $meeting=$meetings[0]['id'];$url=$base.'/'.rawurlencode($meeting).'/attendanceReports';
        $matches=[];
        foreach($this->graphCollection($url) as $report){
            if(!is_string($report['id']??null)||$report['id']===''||!is_string($report['meetingStartDateTime']??null)||!is_string($report['meetingEndDateTime']??null))throw new GraphConnectionError('Microsoft-Anwesenheitsbericht enthält keine eindeutigen Zeitdaten.');
            $a=self::attendanceTime($report['meetingStartDateTime']);$b=self::attendanceTime($report['meetingEndDateTime']);
            // DateTimeImmutable truncates the seventh fractional digit. Preserve
            // which side of a whole-second slot boundary this end falls on.
            if(preg_match('/\.000000[1-9](?:Z|[+-]\d\d:\d\d)$/D',$report['meetingEndDateTime']))$b=$b->modify('+1 microsecond');
            if($a>=$b)throw new GraphConnectionError('Ungültige Microsoft-Zeitdaten.');
            if($a<$end&&$b>$start)$matches[]=[$report['id'],$a,$b,$report['totalParticipantCount']??null];
        }
        if(count($matches)!==1)throw new GraphConnectionError(!$matches?'Noch kein passender Anwesenheitsbericht verfügbar.':'Mehrere Anwesenheitsberichte überlappen den Termin. Keine automatische Zuordnung.');
        [$report,$a,$b,$participants]=$matches[0];
        $records=$this->graphCollection($url.'/'.rawurlencode($report).'/attendanceRecords');
        // Compare before organizer exclusion. A positive headcount with no raw
        // records is not a completed zero-guest meeting and needs a retry.
        if($participants!==null&&(!is_int($participants)||$participants<0||($participants>0&&!$records)))throw new GraphConnectionError('Microsoft-Anwesenheitsbericht ohne passende Teilnehmerdaten.');
        return ['key'=>hash('sha256',$this->config['tenant_id']."\0".$meeting."\0".$report),'start'=>$a,'end'=>$b,'records'=>$records,'mailbox'=>strtolower($this->config['mailboxes'][$advisor])];
    }
    /** Verify the explicitly assigned directory identity, not a tenant-wide directory dump. */
    public function directory(int $advisor):array {
        if($this->configurationError||!$this->mapped($advisor))throw new GraphConnectionError('Postfach nicht zugeordnet.');
        if($this->aggregate)return $this->delegates[$advisor]->directory($advisor);
        $user=$this->config['mailbox_users'][$advisor]??$this->config['mailboxes'][$advisor];
        $r=($this->transport)('https://graph.microsoft.com/v1.0/users/'.rawurlencode($user).'?%24select=id,displayName,userPrincipalName,mail',['Authorization: Bearer '.$this->accessToken(),'Accept: application/json'],'');
        if(!is_string($r['id']??null)||!preg_match('/^[0-9a-f]{8}-(?:[0-9a-f]{4}-){3}[0-9a-f]{12}$/iD',$r['id'])||!is_string($r['userPrincipalName']??null)||!is_string($r['mail']??null)||strcasecmp($r['mail'],$this->config['mailboxes'][$advisor])!==0||(strcasecmp($r['id'],$user)!==0&&strcasecmp($r['userPrincipalName'],$user)!==0))throw new GraphConnectionError('Entra-Benutzer und primäre SMTP-Zuordnung stimmen nicht überein.');
        return ['id'=>$r['id'],'upn'=>$r['userPrincipalName'],'mail'=>$r['mail']];
    }
    /** Same mapping as writer; no credentials included in the persisted key. */
    /** Read the identity map without querying any remote calendar or returning addresses. */
    public function calendarIdentities():array {
        if($this->configurationError)return [];
        $out=[];
        foreach(array_keys($this->aggregate?$this->delegates:$this->config['mailboxes']) as $id){
            $identity=$this->calendarIdentity((int)$id);
            if($identity!==null)$out[(int)$id]=$identity;
        }
        return $out;
    }
    public function calendarIdentity(int $advisor):?string {
        if($this->configurationError||!$this->mapped($advisor))return null;
        if($this->aggregate)return $this->delegates[$advisor]->calendarIdentity($advisor);
        return hash('sha256',json_encode([$this->config['tenant_id'],$this->config['client_id'],$this->config['mailbox_users'][$advisor]??$this->config['mailboxes'][$advisor]],JSON_THROW_ON_ERROR));
    }
    /** A getSchedule response has no event identity. Use calendarView with immutable IDs
     * only when excluding an owned, previously confirmed calendar object. */
    public function freeExcept(int $advisor,\DateTimeImmutable $start,\DateTimeImmutable $end,array $ids):bool {
        if(!$ids)return $this->free($advisor,$start,$end);
        if($this->configurationError||$start>=$end||!$this->mapped($advisor))return false;
        if($this->aggregate)return $this->delegates[$advisor]->freeExcept($advisor,$start,$end,$ids);
        $snapshot=$this->previewView;
        $busy=$snapshot&&$snapshot['advisor']===$advisor&&$snapshot['ids']===$ids&&$start>=$snapshot['start']&&$end<=$snapshot['end']
            ?$snapshot['busy']:$this->calendarBusyExcept($advisor,$start,$end,$ids);
        if($busy===null)return false;
        foreach($busy as [$a,$b])if($start<$b&&$end>$a)return false;
        return true;
    }
    private ?array $previewView=null;
    /** Reuse one complete calendarView only while enumerating a single day's alternatives. */
    public function withPreviewView(int $advisor,\DateTimeImmutable $start,\DateTimeImmutable $end,array $ids,callable $enumerate):array {
        if(!$ids||$start>=$end||$this->configurationError||!$this->mapped($advisor))throw new GraphConnectionError('Outlook derzeit nicht prüfbar.');
        if($this->aggregate)return $this->delegates[$advisor]->withPreviewView($advisor,$start,$end,$ids,$enumerate);
        $busy=$this->calendarBusyExcept($advisor,$start,$end,$ids);
        if($busy===null)throw new GraphConnectionError('Outlook derzeit nicht prüfbar.');
        $prior=$this->previewView;
        $this->previewView=compact('advisor','start','end','ids','busy');
        try{return $enumerate();}finally{$this->previewView=$prior;}
    }
    private function calendarBusyExcept(int $advisor,\DateTimeImmutable $start,\DateTimeImmutable $end,array $ids):?array {
        try{
            $utc=new \DateTimeZone('UTC');$user=$this->config['mailbox_users'][$advisor]??$this->config['mailboxes'][$advisor];
            $path='/v1.0/users/'.rawurlencode($user).'/calendarView';
            $url='https://graph.microsoft.com'.$path.'?'.http_build_query(['startDateTime'=>$start->setTimezone($utc)->format('c'),'endDateTime'=>$end->setTimezone($utc)->format('c'),'$select'=>'id,start,end,showAs,isCancelled','$top'=>100]);
            $visited=[];$expected=null;$received=0;$busy=[];$seen=[];
            for($page=0;$page<30;$page++){
                if(!str_starts_with($url,'https://graph.microsoft.com/v1.0/')||parse_url($url,PHP_URL_PATH)!==$path||isset($visited[$url]))return null;
                $visited[$url]=true;
                $r=($this->transport)($url,['Authorization: Bearer '.$this->accessToken(),'Accept: application/json','Prefer: IdType="ImmutableId", outlook.timezone="UTC"'],'');
                if(isset($r['error'])||!is_array($r['value']??null)||!array_is_list($r['value']))return null;
                if(array_key_exists('@odata.count',$r)){
                    $count=$r['@odata.count'];
                    if(is_string($count)&&preg_match('/^[0-9]+$/D',$count))$count=(int)$count;
                    if(!is_int($count)||$count<0||($expected!==null&&$expected!==$count))return null;
                    $expected=$count;
                }
                $received+=count($r['value']);
                foreach($r['value'] as $event){
                    if(!is_array($event)||!is_string($event['id']??null)||$event['id']===''||!is_bool($event['isCancelled']??null)||!is_string($event['showAs']??null))return null;
                    if(isset($seen[$event['id']]))return null;
                    $seen[$event['id']]=true;
                    if(in_array($event['id'],$ids,true)||$event['isCancelled']||$event['showAs']==='free')continue;
                    $a=self::scheduleTime($event['start']);$b=self::scheduleTime($event['end']);
                    if(preg_match('/\.\d*[1-9]\d*Z?$/D',$event['end']['dateTime']))$b=$b->modify('+1 second');
                    if($a>=$b)return null;
                    $busy[]=[$a,$b];
                }
                if(!isset($r['@odata.nextLink']))return ($expected===null||$received===$expected)?$busy:null;
                if(!is_string($r['@odata.nextLink']))return null;$url=$r['@odata.nextLink'];
            }
        }catch(\Throwable){}
        return null;
    }
    public function free(int $advisor,\DateTimeImmutable $start,\DateTimeImmutable $end):bool {
        if($start>=$end)return false;
        if(!$this->mapped($advisor))return true;
        if($this->aggregate)return $this->delegates[$advisor]->free($advisor,$start,$end);
        try{
            $cached=$this->cache[$advisor]??null;
            if(!$cached||$cached[0]>$start||$cached[1]<$end){$this->warm($advisor,$start,$end);$cached=$this->cache[$advisor];}
            foreach($cached[2] as [$a,$b])if($start<$b&&$end>$a)return false;
            return true;
        }catch(\Throwable){return false;} // Fail closed; do not pretend external availability.
    }
}
