<?php
declare(strict_types=1);
namespace SprechstundenManager;
require_once __DIR__.'/GraphAvailability.php';
/** Separate write adapter. A configured read connection alone can never authorize writes. */
final class GraphCalendarWriter {
    private array $accounts=[];
    private array $tokens=[];
    private array $bookingApproval=[];
    private string $approvalFingerprint;
    private \Closure $transport;
    public function __construct(array $config,?callable $transport=null){
        $approval=$config['graph_write']??[];
        $this->bookingApproval=['enabled'=>($approval['booking_enabled']??false)===true,'staging'=>($config['mode']??'')==='staging','recipient'=>$approval['booking_test_recipient']??null];
        $this->approvalFingerprint=self::fingerprint($config);
        if(($approval['enabled']??false)!==true||($approval['live_approved']??false)!==true||!in_array($config['mode']??'', ['staging','production'],true))throw new GraphConnectionError('Graph-Schreibzugriff nicht freigegeben.');
        $raw=$config['graph']??[];$entries=$raw['connections']??[$raw];$allowed=$approval['advisor_ids']??[];
        if(!is_array($entries)||!is_array($allowed)||!array_is_list($allowed))throw new GraphConnectionError('Graph-Schreibkonfiguration ungültig.');
        foreach($allowed as $id)if(!is_int($id)||$id<1)throw new GraphConnectionError('Graph-Schreibkonfiguration ungültig.');
        foreach($entries as $entry){
            if(($entry['readonly_enabled']??false)!==true)continue;
            // Enforce the same validation as the established read adapter.
            new GraphAvailability($entry,static fn()=>[]);
            foreach($entry['mailboxes'] as $id=>$email){
                if(!in_array((int)$id,$allowed,true))continue;
                if(isset($this->accounts[$id]))throw new GraphConnectionError('Graph-Postfach mehrfach zugeordnet.');
                $user=$entry['mailbox_users'][$id]??$email;
                $key=hash('sha256',json_encode([$entry['tenant_id'],$entry['client_id'],$user],JSON_THROW_ON_ERROR));
                $this->accounts[$id]=['tenant'=>$entry['tenant_id'],'client'=>$entry['client_id'],'secret'=>$entry['client_secret'],'user'=>$user,'key'=>$key];
            }
        }
        $this->transport=$transport?\Closure::fromCallable($transport):self::http(...);
    }
    private static function fingerprint(array $config):string {return hash('sha256',json_encode([$config['mode']??null,$config['graph_write']??null,$config['graph']??null],JSON_THROW_ON_ERROR));}
    public function stillApproved(?array $current):bool {return $current===null||hash_equals($this->approvalFingerprint,self::fingerprint($current));}
    public static function enabled(array $config):bool{return ($config['graph_write']['enabled']??false)===true;}
    public function identity(int $advisor):?string{return $this->accounts[$advisor]['key']??null;}
    public static function bookingEnabled(?array $config):bool {return ($config['graph_write']['enabled']??false)===true&&($config['graph_write']['live_approved']??false)===true&&($config['graph_write']['booking_enabled']??false)===true;}
    public function bookingAllowed(int $advisor,string $email):bool {
        return $this->bookingApproval['enabled']&&$this->identity($advisor)!==null&&(!$this->bookingApproval['staging']||(is_string($this->bookingApproval['recipient'])&&strcasecmp($email,$this->bookingApproval['recipient'])===0));
    }
    private function authorizeAttendee(int $advisor,array $payload):void {
        if(!array_key_exists('attendees',$payload))return;
        if(!is_array($payload['attendees'])||count($payload['attendees'])!==1||!is_string($payload['attendees'][0]['emailAddress']['address']??null)||!$this->bookingAllowed($advisor,$payload['attendees'][0]['emailAddress']['address']))throw new GraphConnectionError('Einladung nicht freigegeben.');
    }
    public static function bookingPayload(string $title,string $start,string $end,string $email):array {
        return self::payload($title,$start,$end,'Microsoft Teams',true)+['attendees'=>[['emailAddress'=>['address'=>ContactInput::email($email)],'type'=>'required']]];
    }
    private static function http(string $method,string $url,array $headers,string $body):array {
        $h=curl_init($url);$response='';
        curl_setopt_array($h,[CURLOPT_CUSTOMREQUEST=>$method,CURLOPT_HTTPHEADER=>$headers,CURLOPT_CONNECTTIMEOUT=>4,CURLOPT_TIMEOUT=>15,CURLOPT_FOLLOWLOCATION=>false,CURLOPT_PROTOCOLS=>CURLPROTO_HTTPS,CURLOPT_SSL_VERIFYPEER=>true,CURLOPT_SSL_VERIFYHOST=>2,CURLOPT_WRITEFUNCTION=>static function($ch,string $chunk)use(&$response){if(strlen($response)+strlen($chunk)>2000000)return 0;$response.=$chunk;return strlen($chunk);}]);
        if($body!=='')curl_setopt($h,CURLOPT_POSTFIELDS,$body);
        try{if(curl_exec($h)===false)throw new GraphConnectionError('Graph-Antwort nicht verfügbar.');$status=(int)curl_getinfo($h,CURLINFO_RESPONSE_CODE);}finally{curl_close($h);}
        $payload=$response!==''?json_decode($response,true,64):[];
        return [$status,is_array($payload)?$payload:[]];
    }
    private function token(array $a):string {
        if(isset($this->tokens[$a['key']]))return $this->tokens[$a['key']];
        [$status,$payload]=($this->transport)('POST','https://login.microsoftonline.com/'.$a['tenant'].'/oauth2/v2.0/token',['Content-Type: application/x-www-form-urlencoded'],http_build_query(['grant_type'=>'client_credentials','client_id'=>$a['client'],'client_secret'=>$a['secret'],'scope'=>'https://graph.microsoft.com/.default']));
        if($status!==200)throw GraphAvailability::httpFailure(true,$status,$payload);
        $token=$payload['access_token']??null;
        if(!is_string($token)||strlen($token)>20000||!preg_match('/^[A-Za-z0-9._~+\/=-]+$/D',$token))throw new GraphConnectionError('Entra-Zugriffstoken ungültig.');
        return $this->tokens[$a['key']]=$token;
    }
    private function request(int $advisor,string $method,?string $event,array $body=[]):array {
        $a=$this->accounts[$advisor]??throw new GraphConnectionError('Kein freigegebenes Postfach für Graph-Schreibzugriff.');
        if($event!==null&&($event===''||strlen($event)>1024||preg_match('/[\x00-\x20\x7f]/',$event)))throw new GraphConnectionError('Ungültige Microsoft-Termin-ID.');
        $url='https://graph.microsoft.com/v1.0/users/'.rawurlencode($a['user']).'/events'.($event===null?'':'/'.rawurlencode($event));
        [$status,$payload]=($this->transport)($method,$url,['Authorization: Bearer '.$this->token($a),'Content-Type: application/json','Accept: application/json','Prefer: IdType="ImmutableId"'],$body?json_encode($body,JSON_THROW_ON_ERROR):'');
        if($method==='DELETE'&&in_array($status,[204,404],true))return [];
        if($status!==($method==='POST'?201:200))throw GraphAvailability::httpFailure(false,$status,$payload);
        return $payload;
    }
    /** Read an explicitly identified event; never search or expose another person's calendar details. */
    public function inspectOwned(int $advisor,string $event,string $transaction,bool $known):?array {
        $a=$this->accounts[$advisor]??throw new GraphConnectionError('Kein freigegebenes Postfach.');
        if($event===''||strlen($event)>1024||preg_match('/[\x00-\x20\x7f]/',$event))throw new \InvalidArgumentException('Ungültige Microsoft-Termin-ID.');
        $url='https://graph.microsoft.com/v1.0/users/'.rawurlencode($a['user']).'/events/'.rawurlencode($event).'?%24select=id,transactionId,isOnlineMeeting,onlineMeeting,isCancelled,attendees';
        [$status,$payload]=($this->transport)('GET',$url,['Authorization: Bearer '.$this->token($a),'Accept: application/json','Prefer: IdType="ImmutableId"'],'');
        if($status===404&&$known&&($payload['error']['code']??'')==='ErrorItemNotFound')return null;
        if($status!==200)throw GraphAvailability::httpFailure(false,$status,$payload);
        if(($payload['id']??null)!==$event||!is_string($payload['transactionId']??null)||!hash_equals($transaction,$payload['transactionId'])||!is_bool($payload['isOnlineMeeting']??null)||!is_bool($payload['isCancelled']??null))throw new GraphConnectionError('Eigentum des Microsoft-Termins nicht eindeutig bestätigt.');
        if($payload['isCancelled'])throw new GraphConnectionError('Microsoft-Termin ist als abgesagt markiert.');
        if(!is_array($payload['attendees']??null)||!array_is_list($payload['attendees']))throw new GraphConnectionError('Teilnehmer nicht prüfbar.');
        if($payload['attendees'])$this->authorizeAttendee($advisor,$payload);
        return self::result($payload,$payload['isOnlineMeeting']);
    }
    public static function payload(string $name,string $start,string $end,string $place,bool $online):array {
        $a=PortalStore::fromUtc($start);$b=PortalStore::fromUtc($end);if($a>=$b)throw new \InvalidArgumentException('Ungültiger Termin.');
        $fmt=static fn($d)=>['dateTime'=>$d->format('Y-m-d\TH:i:s'),'timeZone'=>'UTC'];
        return ['subject'=>PortalStore::text($name,190),'start'=>$fmt($a),'end'=>$fmt($b),'location'=>['displayName'=>PortalStore::text($place,300,false)],'showAs'=>'busy','isOnlineMeeting'=>$online]+($online?['onlineMeetingProvider'=>'teamsForBusiness']:[]);
    }
    public function create(int $advisor,array $payload,string $transaction):array {
        if(!preg_match('/^[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12}$/D',$transaction))throw new \InvalidArgumentException('Ungültige Transaktions-ID.');
        $this->authorizeAttendee($advisor,$payload);
        $payload['transactionId']=$transaction; // The locally owned idempotency key is authoritative.
        $r=$this->request($advisor,'POST',null,$payload);return self::result($r,(bool)$payload['isOnlineMeeting']);
    }
    public function update(int $advisor,string $event,array $payload):array {
        $this->authorizeAttendee($advisor,$payload);
        $online=(bool)$payload['isOnlineMeeting'];unset($payload['isOnlineMeeting'],$payload['onlineMeetingProvider'],$payload['transactionId']); // preserve Microsoft's meeting blob, provider and original idempotency key
        return self::result($this->request($advisor,'PATCH',$event,$payload),$online);
    }
    public function delete(int $advisor,string $event):void{$this->request($advisor,'DELETE',$event);}
    private static function result(array $r,bool $online):array {
        $id=$r['id']??null;$url=$r['onlineMeeting']['joinUrl']??'';
        if(!is_string($id)||$id===''||strlen($id)>1024||preg_match('/[\x00-\x20\x7f]/',$id))throw new GraphConnectionError('Microsoft-Termin-ID fehlt.');
        if(!is_string($url)||strlen($url)>2048||($online&&$url===''))throw new GraphConnectionError('Microsoft-Teilnahmelink fehlt.');
        try{$url=$online?OpenConsultation::url($url):'';}catch(\InvalidArgumentException){throw new GraphConnectionError('Microsoft-Teilnahmelink ungültig.');}
        return ['id'=>$id,'join'=>$url];
    }
}
