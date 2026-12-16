<?php
declare(strict_types=1);
namespace SprechstundenManager;
/** Read-only Microsoft Graph getSchedule adapter. No calendar creation or invitation API. */
final class GraphAvailability {
    private ?string $token=null;
    private array $cache=[];
    private \Closure $transport;
    public function __construct(private array $config,?callable $transport=null) {
        foreach(['tenant_id','client_id'] as $k)if(!preg_match('/^[0-9a-f]{8}-(?:[0-9a-f]{4}-){3}[0-9a-f]{12}$/iD',(string)($config[$k]??'')))throw new \InvalidArgumentException('Graph configuration invalid');
        if(!is_string($config['client_secret']??null)||$config['client_secret']===''||!is_array($config['mailboxes']??null))throw new \InvalidArgumentException('Graph configuration invalid');
        foreach($config['mailboxes'] as $id=>$email)if(!ctype_digit((string)$id)||!is_string($email)||!filter_var($email,FILTER_VALIDATE_EMAIL))throw new \InvalidArgumentException('Graph mailbox invalid');
        if($transport===null&&!extension_loaded('curl'))throw new \RuntimeException('Graph requires cURL');
        $this->transport=$transport!==null?\Closure::fromCallable($transport):self::http(...);
    }
    public static function configured(array $config):?self {return ($config['graph']['readonly_enabled']??false)===true?new self($config['graph']):null;}
    public function mapped(int $advisor):bool{return isset($this->config['mailboxes'][$advisor]);}
    public function mappingCount():int{return count($this->config['mailboxes']);}
    private static function http(string $url,array $headers,string $body):array {
        $curl=curl_init($url);$response='';
        curl_setopt_array($curl,[CURLOPT_POST=>true,CURLOPT_POSTFIELDS=>$body,CURLOPT_HTTPHEADER=>$headers,CURLOPT_CONNECTTIMEOUT=>4,CURLOPT_TIMEOUT=>10,CURLOPT_FOLLOWLOCATION=>false,CURLOPT_PROTOCOLS=>CURLPROTO_HTTPS,CURLOPT_SSL_VERIFYPEER=>true,CURLOPT_SSL_VERIFYHOST=>2,CURLOPT_WRITEFUNCTION=>static function($ch,string $chunk)use(&$response){if(strlen($response)+strlen($chunk)>2000000)return 0;$response.=$chunk;return strlen($chunk);}]);
        try{if(curl_exec($curl)===false||curl_getinfo($curl,CURLINFO_RESPONSE_CODE)!==200)throw new \RuntimeException('Graph read request failed');}
        finally{curl_close($curl);}
        return json_decode($response,true,64,JSON_THROW_ON_ERROR);
    }
    private function accessToken():string {
        if($this->token!==null)return $this->token;
        $r=($this->transport)('https://login.microsoftonline.com/'.$this->config['tenant_id'].'/oauth2/v2.0/token',['Content-Type: application/x-www-form-urlencoded'],http_build_query(['grant_type'=>'client_credentials','client_id'=>$this->config['client_id'],'client_secret'=>$this->config['client_secret'],'scope'=>'https://graph.microsoft.com/.default']));
        if(!is_string($r['access_token']??null)||!preg_match('/^[A-Za-z0-9._~+\/=-]+$/D',$r['access_token'])||strlen($r['access_token'])>20000)throw new \RuntimeException('Graph token unavailable');
        return $this->token=$r['access_token'];
    }
    public static function scheduleTime(array $v):\DateTimeImmutable {
        if(($v['timeZone']??null)!=='UTC'||!is_string($v['dateTime']??null)||!preg_match('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d(?:\.\d{1,7})?Z?$/D',$v['dateTime']))throw new \RuntimeException('Graph time invalid');
        $d=\DateTimeImmutable::createFromFormat('!Y-m-d\TH:i:s',substr($v['dateTime'],0,19),new \DateTimeZone('UTC'));
        if(!$d||$d->format('Y-m-d\TH:i:s')!==substr($v['dateTime'],0,19))throw new \RuntimeException('Graph time invalid');
        // Busy windows must not shrink on fractional timestamps; handled by whole-second conservative overlap.
        return $d;
    }
    public static function parse(array $response,string $mailbox):array {
        $rows=$response['value']??null;
        if(!is_array($rows)||!array_is_list($rows)||count($rows)!==1||!is_array($rows[0])||isset($rows[0]['error'])||!is_string($rows[0]['scheduleId']??null)||strcasecmp($rows[0]['scheduleId'],$mailbox)!==0||!is_array($rows[0]['scheduleItems']??null)||!array_is_list($rows[0]['scheduleItems']))throw new \RuntimeException('Graph schedule unavailable');
        $busy=[];
        foreach($rows[0]['scheduleItems'] as $item){
            if(!is_array($item)||!is_array($item['start']??null)||!is_array($item['end']??null))throw new \RuntimeException('Graph schedule invalid');
            $start=self::scheduleTime($item['start']);$end=self::scheduleTime($item['end']);
            if(preg_match('/\.\d*[1-9]\d*Z?$/D',$item['end']['dateTime']))$end=$end->modify('+1 second');
            if($end<=$start)throw new \RuntimeException('Graph interval invalid');
            if(($item['status']??'unknown')!=='free')$busy[]=[$start,$end];
        }
        // Subjects, locations and all other Graph metadata are discarded.
        return $busy;
    }
    public function warm(int $advisor,\DateTimeImmutable $start,\DateTimeImmutable $end):void {
        if($start>=$end||$end->getTimestamp()-$start->getTimestamp()>31*86400)throw new \InvalidArgumentException('Graph interval must be at most 31 days');
        if(!$this->mapped($advisor))return;
        $mailbox=$this->config['mailboxes'][$advisor];$utc=new \DateTimeZone('UTC');
        $format=static fn(\DateTimeImmutable $v)=>['dateTime'=>$v->setTimezone($utc)->format('Y-m-d\TH:i:s'),'timeZone'=>'UTC'];
        $response=($this->transport)('https://graph.microsoft.com/v1.0/users/'.rawurlencode($mailbox).'/calendar/getSchedule',['Authorization: Bearer '.$this->accessToken(),'Content-Type: application/json','Prefer: outlook.timezone="UTC"'],json_encode(['schedules'=>[$mailbox],'startTime'=>$format($start),'endTime'=>$format($end),'availabilityViewInterval'=>5],JSON_THROW_ON_ERROR));
        $this->cache[$advisor]=[$start,$end,self::parse($response,$mailbox)];
    }
    public function free(int $advisor,\DateTimeImmutable $start,\DateTimeImmutable $end):bool {
        if($start>=$end)return false;
        if(!$this->mapped($advisor))return true;
        try{
            $cached=$this->cache[$advisor]??null;
            if(!$cached||$cached[0]>$start||$cached[1]<$end){$this->warm($advisor,$start,$end);$cached=$this->cache[$advisor];}
            foreach($cached[2] as [$a,$b])if($start<$b&&$end>$a)return false;
            return true;
        }catch(\Throwable){return false;} // Fail closed; do not pretend external availability.
    }
}
