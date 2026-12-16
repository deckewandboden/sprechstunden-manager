<?php
declare(strict_types=1);
namespace SM;
use PDO;
use DateTimeImmutable;
use Throwable;

final class GraphFailure extends InputError {
    public function __construct(public readonly string $reason,public readonly int $http=0) {parent::__construct('Microsoft-365-Kalender nicht verfügbar. Verbindung und Systemstatus prüfen.');}
}
function graphConfig(PDO $p): array {return one($p,'SELECT * FROM sm_graph_config WHERE id=1')??throw new GraphFailure('config_missing');}
function graphMode(PDO $p): string {return graphConfig($p)['mode'];}
function graphUuid(string $v): bool {return (bool)preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/iD',$v);}
function graphTxid(): string {$b=random_bytes(16);$b[6]=chr((ord($b[6])&15)|64);$b[8]=chr((ord($b[8])&63)|128);$h=bin2hex($b);return substr($h,0,8).'-'.substr($h,8,4).'-'.substr($h,12,4).'-'.substr($h,16,4).'-'.substr($h,20);}
function graphKey(): string {
    $path=STORAGE.'/graph.key';$lock=fopen(STORAGE.'/.graph-key.lock','c');
    if($lock===false||!flock($lock,LOCK_EX))throw new GraphFailure('key_lock');
    try{
        if(!is_file($path))writePrivate($path,bin2hex(random_bytes(32)));
        $h=trim((string)file_get_contents($path));
        if(!preg_match('/^[a-f0-9]{64}$/D',$h))throw new GraphFailure('key_invalid');
        return hex2bin($h);
    }finally{flock($lock,LOCK_UN);fclose($lock);}
}
function graphSeal(array $data,string $context): string {
    $nonce=random_bytes(12);$tag='';
    $cipher=openssl_encrypt(json_encode($data,JSON_THROW_ON_ERROR),'aes-256-gcm',graphKey(),OPENSSL_RAW_DATA,$nonce,$tag,$context,16);
    if($cipher===false)throw new GraphFailure('encrypt');
    return base64_encode($nonce.$tag.$cipher);
}
function graphOpen(string $box,string $context): array {
    $b=base64_decode($box,true);if($b===false||strlen($b)<29)throw new GraphFailure('decrypt');
    $plain=openssl_decrypt(substr($b,28),'aes-256-gcm',graphKey(),OPENSSL_RAW_DATA,substr($b,0,12),substr($b,12,16),$context);
    if($plain===false)throw new GraphFailure('decrypt');
    try{$data=json_decode($plain,true,32,JSON_THROW_ON_ERROR);}catch(Throwable){throw new GraphFailure('decrypt');}
    if(!is_array($data))throw new GraphFailure('decrypt');return $data;
}
function graphRedirectUri(string $v): bool {
    $x=parse_url($v);return filter_var($v,FILTER_VALIDATE_URL)!==false&&is_array($x)&&($x['scheme']??'')==='https'&&!isset($x['user'],$x['pass'])&&!isset($x['user'])&&!isset($x['pass'])&&!isset($x['query'])&&!isset($x['fragment'])&&str_ends_with($x['path']??'','/graph-callback.php');
}
function graphSaveConfig(PDO $p,array $u,array $a): void {
    needAdmin($u);$mode=choice($a,'mode',['off','read','write']);
    $tenant=strtolower(text($a,'tenant',64,false));$client=strtolower(text($a,'client_id',64,false));$redirect=text($a,'redirect_uri',512,false);
    $secret=$a['client_secret']??'';if(!is_string($secret)||strlen($secret)>2048||str_contains($secret,"\0"))throw new InputError('Client Secret ungültig.');
    if($mode!=='off'||$tenant!==''||$client!==''||$redirect!==''||$secret!==''){
        if(!graphUuid($client)||($tenant!=='organizations'&&!graphUuid($tenant))||!graphRedirectUri($redirect))throw new InputError('Client-ID, Mandant und exakte HTTPS-Callback-URL prüfen.');
    }
    if($mode!=='off'&&!extension_loaded('curl'))throw new InputError('PHP cURL fehlt.');
    if($mode==='write'&&!checked($a,'approve_write'))throw new InputError('Schreibzugriffe und Einladungserstellung ausdrücklich freigeben.');
    schedulingTx($p,function()use($p,$u,$mode,$tenant,$client,$redirect,$secret){
        $old=graphConfig($p);$changed=$old['tenant']!==$tenant||$old['client_id']!==$client||$old['redirect_uri']!==$redirect;
        if($changed&&(int)scalar($p,'SELECT COUNT(*) FROM sm_graph_accounts WHERE token_box IS NOT NULL OR subject_id IS NOT NULL'))throw new InputError('Vor Änderung der App-Zuordnung alle Microsoft-Konten trennen und die Zuordnungen entfernen.');
        $box=$secret!==''?graphSeal(['secret'=>$secret],'graph-config'):($changed?null:$old['secret_box']);
        if($mode!=='off'&&!$box)throw new InputError('Client Secret fehlt.');
        run($p,'UPDATE sm_graph_config SET mode=?,tenant=?,client_id=?,redirect_uri=?,secret_box=? WHERE id=1',[$mode,$tenant,$client,$redirect,$box]);
        audit($p,$u,'graph',null,'config_saved',['mode'=>$mode,'credentials_changed'=>$changed||$secret!=='']);
    });
}
function graphAccount(PDO $p,int $id): ?array {return one($p,'SELECT * FROM sm_graph_accounts WHERE user_id=?',[$id]);}
function graphHasLiveReference(PDO $p,int $id): bool {
    return (int)scalar($p,"SELECT COUNT(*) FROM sm_bookings b WHERE b.advisor_id=? AND (b.sync_status='pending' OR b.sync_status='error' OR (b.sync_status='synced' AND b.status<>'cancelled' AND b.ends_at>UTC_TIMESTAMP()))",[$id])>0;
}
function graphMap(PDO $p,array $u,array $a): void {
    needAdmin($u);$id=integer($a,'id');$upn=email($a,'upn',false);
    schedulingTx($p,function()use($p,$u,$id,$upn){
        counselor($p,$id);$old=graphAccount($p,$id);
        if($old&&$old['expected_upn']!==$upn&&($old['token_box']||graphHasLiveReference($p,$id)))throw new InputError('Zuerst Microsoft-Verbindung trennen und offene externe Termine klären.');
        if($upn===''){run($p,'DELETE FROM sm_graph_accounts WHERE user_id=?',[$id]);}
        elseif(!$old){run($p,'INSERT INTO sm_graph_accounts(user_id,expected_upn) VALUES(?,?)',[$id,$upn]);}
        elseif($old['expected_upn']!==$upn){run($p,"UPDATE sm_graph_accounts SET expected_upn=?,subject_id=NULL,token_box=NULL,scope='',expires_at=0,revision=revision+1,checked_at=NULL WHERE user_id=?",[$upn,$id]);}
        audit($p,$u,'graph_account',$id,'mapping_saved');
    });
}
function graphDisconnect(PDO $p,array $u): void {
    $id=(int)$u['id'];needWrite($u);
    schedulingTx($p,function()use($p,$u,$id){
        run($p,"UPDATE sm_graph_accounts SET token_box=NULL,scope='',expires_at=0,revision=revision+1,checked_at=NULL WHERE user_id=?",[$id]);
        audit($p,$u,'graph_account',$id,'disconnected');
    });
}
function graphScope(string $mode): string {return 'offline_access User.Read '.($mode==='write'?'Calendars.ReadWrite':'Calendars.ReadBasic');}
function graphScopeAllows(string $scope,bool $write=false): bool {
    $s=explode(' ',strtolower($scope));
    return $write?in_array('calendars.readwrite',$s,true):(bool)array_intersect(['calendars.readbasic','calendars.read','calendars.readwrite'],$s);
}
function graphEndpoint(string $url,string $kind): bool {
    $p=parse_url($url);
    if(!is_array($p)||($p['scheme']??'')!=='https'||isset($p['user'])||isset($p['pass'])||isset($p['fragment'])||(isset($p['port'])&&$p['port']!==443))return false;
    $path=$p['path']??'';
    if($kind==='token')return ($p['host']??'')==='login.microsoftonline.com'&&!isset($p['query'])&&(bool)preg_match('~^/(?:organizations|[0-9a-fA-F-]{36})/oauth2/v2\.0/token$~D',$path);
    return ($p['host']??'')==='graph.microsoft.com'&&($path==='/v1.0/me'||$path==='/v1.0/me/calendarView'||$path==='/v1.0/me/events'||(bool)preg_match('~^/v1\.0/me/events/[a-zA-Z0-9%._=+-]+(?:/cancel)?$~D',$path));
}
function graphHttp(string $url,string $kind,string $method,array $headers,?string $body=null): array {
    if(!graphEndpoint($url,$kind))throw new GraphFailure('endpoint_rejected');
    // Only the isolated CLI test harness may inject an in-memory transport. No HTTP-accessible stub.
    if(PHP_SAPI==='cli'&&getenv('SM_TEST_ISOLATED')==='1'&&isset($GLOBALS['SM_GRAPH_TEST_TRANSPORT']))return ($GLOBALS['SM_GRAPH_TEST_TRANSPORT'])($url,$kind,$method,$headers,$body);
    if(!extension_loaded('curl'))throw new GraphFailure('curl_missing');
    $ch=curl_init($url);$data='';$overflow=false;
    $opts=[CURLOPT_CUSTOMREQUEST=>$method,CURLOPT_HTTPHEADER=>$headers,CURLOPT_FOLLOWLOCATION=>false,CURLOPT_CONNECTTIMEOUT=>5,CURLOPT_TIMEOUT=>15,CURLOPT_SSL_VERIFYPEER=>true,CURLOPT_SSL_VERIFYHOST=>2,CURLOPT_PROTOCOLS=>CURLPROTO_HTTPS,CURLOPT_WRITEFUNCTION=>function($ch,string $chunk)use(&$data,&$overflow){if(strlen($data)+strlen($chunk)>3000000){$overflow=true;return 0;}$data.=$chunk;return strlen($chunk);}];
    if($body!==null)$opts[CURLOPT_POSTFIELDS]=$body;
    curl_setopt_array($ch,$opts);$ok=curl_exec($ch);$status=(int)curl_getinfo($ch,CURLINFO_RESPONSE_CODE);curl_close($ch);
    if($ok===false||$overflow)throw new GraphFailure('transport',$status);
    if($status<200||$status>=300)throw new GraphFailure('http_'.$status,$status);
    if($data==='')return [];
    try{$json=json_decode($data,true,64,JSON_THROW_ON_ERROR);}catch(Throwable){throw new GraphFailure('invalid_response',$status);}
    if(!is_array($json))throw new GraphFailure('invalid_response',$status);return $json;
}
function graphTokenRequest(array $cfg,array $fields): array {
    if(!$cfg['secret_box'])throw new GraphFailure('config_missing');
    $secret=graphOpen($cfg['secret_box'],'graph-config')['secret']??null;if(!is_string($secret)||$secret==='')throw new GraphFailure('config_missing');
    return graphHttp('https://login.microsoftonline.com/'.$cfg['tenant'].'/oauth2/v2.0/token','token','POST',['Content-Type: application/x-www-form-urlencoded','Accept: application/json'],http_build_query(['client_id'=>$cfg['client_id'],'client_secret'=>$secret]+$fields,'','&',PHP_QUERY_RFC3986));
}
function graphTokenData(array $t,?array $old=null): array {
    $access=$t['access_token']??null;$refresh=$t['refresh_token']??($old['refresh']??null);$scope=$t['scope']??($old['scope']??'');$expires=filter_var($t['expires_in']??null,FILTER_VALIDATE_INT);
    if(!is_string($access)||$access===''||strlen($access)>32000||preg_match('/[\r\n]/',$access)||!is_string($refresh)||$refresh===''||strlen($refresh)>32000||!is_string($scope)||!graphScopeAllows($scope)||$expires===false||$expires<60||$expires>86400)throw new GraphFailure('token_invalid');
    return ['access'=>$access,'refresh'=>$refresh,'scope'=>$scope,'expires'=>time()+$expires];
}
function graphApi(string $token,string $method,string $url,?array $body=null): array {
    if(str_contains($token,"\r")||str_contains($token,"\n"))throw new GraphFailure('token_invalid');
    $headers=['Authorization: Bearer '.$token,'Accept: application/json','Prefer: outlook.timezone="UTC", IdType="ImmutableId"'];
    if($body!==null)$headers[]='Content-Type: application/json';
    return graphHttp($url,'graph',$method,$headers,$body===null?null:json_encode($body,JSON_THROW_ON_ERROR));
}
function graphBegin(PDO $p,array $u): never {
    needWrite($u);$id=(int)$u['id'];$cfg=graphConfig($p);$account=graphAccount($p,$id);
    if($cfg['mode']==='off'||!$account||!$cfg['secret_box'])throw new InputError('Microsoft-Verbindung zuerst administrativ einrichten.');
    $state=bin2hex(random_bytes(32));$verifier=bin2hex(random_bytes(48));$challenge=rtrim(strtr(base64_encode(hash('sha256',$verifier,true)),'+/','-_'),'=');
    $_SESSION['graph_oauth']=['state'=>$state,'verifier'=>$verifier,'id'=>$id,'epoch'=>(int)$u['auth_epoch'],'at'=>time(),'config'=>hash('sha256',$cfg['mode'].$cfg['tenant'].$cfg['client_id'].$cfg['redirect_uri']),'upn'=>$account['expected_upn']];
    $params=['client_id'=>$cfg['client_id'],'response_type'=>'code','redirect_uri'=>$cfg['redirect_uri'],'response_mode'=>'query','scope'=>graphScope($cfg['mode']),'state'=>$state,'code_challenge'=>$challenge,'code_challenge_method'=>'S256','login_hint'=>$account['expected_upn'],'prompt'=>'select_account'];
    header('Location: https://login.microsoftonline.com/'.$cfg['tenant'].'/oauth2/v2.0/authorize?'.http_build_query($params,'','&',PHP_QUERY_RFC3986),true,303);exit;
}
function graphCallback(PDO $p,array $u,array $a): void {
    needWrite($u);$s=$_SESSION['graph_oauth']??null;unset($_SESSION['graph_oauth']);
    $cfg=graphConfig($p);$id=(int)$u['id'];$account=graphAccount($p,$id);
    if(!$s||!is_string($a['state']??null)||!hash_equals($s['state'],$a['state'])||$s['id']!==$id||$s['epoch']!==(int)$u['auth_epoch']||time()-$s['at']>600||!$account||$s['upn']!==$account['expected_upn']||$s['config']!==hash('sha256',$cfg['mode'].$cfg['tenant'].$cfg['client_id'].$cfg['redirect_uri'])||$cfg['mode']==='off')throw new Denied('Microsoft-Anmeldevorgang ungültig oder abgelaufen. Bitte erneut verbinden.');
    if(isset($a['error']))throw new InputError('Microsoft-Anmeldung wurde nicht abgeschlossen.');
    $code=text($a,'code',8192);
    $t=graphTokenData(graphTokenRequest($cfg,['grant_type'=>'authorization_code','code'=>$code,'redirect_uri'=>$cfg['redirect_uri'],'code_verifier'=>$s['verifier'],'scope'=>graphScope($cfg['mode'])]));
    if($cfg['mode']==='write'&&!graphScopeAllows($t['scope'],true))throw new GraphFailure('write_scope_missing');
    $me=graphApi($t['access'],'GET','https://graph.microsoft.com/v1.0/me?$select=id,userPrincipalName');
    $subject=$me['id']??null;$upn=$me['userPrincipalName']??null;
    if(!is_string($subject)||!graphUuid($subject)||!is_string($upn)||strtolower($upn)!==$account['expected_upn']||($account['subject_id']&&$account['subject_id']!==$subject))throw new Denied('Das Microsoft-Konto entspricht nicht der zugewiesenen Identität.');
    schedulingTx($p,function()use($p,$u,$id,$account,$subject,$t,$cfg){
        $now=graphAccount($p,$id);$c=graphConfig($p);
        if(!$now||$now['expected_upn']!==$account['expected_upn']||$now['revision']!==$account['revision']||$c['mode']!==$cfg['mode']||$c['client_id']!==$cfg['client_id']||$c['tenant']!==$cfg['tenant'])throw new Denied('Konfiguration geändert. Bitte erneut verbinden.');
        run($p,'UPDATE sm_graph_accounts SET subject_id=?,token_box=?,scope=?,expires_at=?,revision=revision+1,checked_at=UTC_TIMESTAMP() WHERE user_id=?',[$subject,graphSeal($t,'graph-user-'.$id),$t['scope'],$t['expires'],$id]);
        audit($p,$u,'graph_account',$id,'connected');
    });
}
function graphToken(PDO $p,int $id,bool $write=false): string {
    counselor($p,$id);$cfg=graphConfig($p);
    if($cfg['mode']==='off'||($write&&$cfg['mode']!=='write'))throw new GraphFailure('disabled');
    if(!$p->inTransaction())return tx($p,fn()=>graphToken($p,$id,$write));
    $a=one($p,'SELECT * FROM sm_graph_accounts WHERE user_id=? FOR UPDATE',[$id]);if(!$a||!$a['token_box']||!$a['subject_id']||!graphScopeAllows($a['scope'],$write))throw new GraphFailure('not_connected');
    $t=graphOpen($a['token_box'],'graph-user-'.$id);
    if((int)$a['expires_at']<=time()+120){
        $t=graphTokenData(graphTokenRequest($cfg,['grant_type'=>'refresh_token','refresh_token'=>$t['refresh'],'scope'=>graphScope($cfg['mode']==='write'&&graphScopeAllows($a['scope'],true)?'write':'read')]),$t);
        if(!graphScopeAllows($t['scope'],$write))throw new GraphFailure('scope_missing');
        $updated=run($p,'UPDATE sm_graph_accounts SET token_box=?,scope=?,expires_at=?,revision=revision+1 WHERE user_id=? AND revision=?',[graphSeal($t,'graph-user-'.$id),$t['scope'],$t['expires'],$id,$a['revision']]);
        if($updated->rowCount()!==1)throw new GraphFailure('account_changed');
    }
    if(!is_string($t['access']??null)||$t['access']==='')throw new GraphFailure('token_invalid');
    return $t['access'];
}
function graphDate(array $value): string {
    $s=$value['dateTime']??null;$tz=$value['timeZone']??null;
    if(!is_string($s)||!is_string($tz)||strtoupper($tz)!=='UTC'||!preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d{1,7})?Z?$/D',$s))throw new GraphFailure('calendar_time_invalid');
    $d=DateTimeImmutable::createFromFormat('!Y-m-d\TH:i:s',substr($s,0,19),utc());
    if(!$d||$d->format('Y-m-d\TH:i:s')!==substr($s,0,19))throw new GraphFailure('calendar_time_invalid');
    return utcString($d);
}
function graphEvents(string $token,string $from,string $to,bool $own): array {
    $query=['startDateTime'=>str_replace(' ','T',$from).'Z','endDateTime'=>str_replace(' ','T',$to).'Z','$select'=>'start,end,showAs,isCancelled'.($own?',subject,sensitivity':''),'$top'=>100];
    $url='https://graph.microsoft.com/v1.0/me/calendarView?'.http_build_query($query,'','&',PHP_QUERY_RFC3986);$result=[];
    for($page=0;$page<12;$page++){
        $path=parse_url($url,PHP_URL_PATH);if($path!=='/v1.0/me/calendarView'||!graphEndpoint($url,'graph'))throw new GraphFailure('pagination_rejected');
        $data=graphApi($token,'GET',$url);
        if(!is_array($data['value']??null))throw new GraphFailure('calendar_response_invalid');
        foreach($data['value'] as $x){
            if(!is_array($x)||!isset($x['isCancelled'],$x['showAs'],$x['start'],$x['end'])||!is_bool($x['isCancelled'])||!is_string($x['showAs'])||!is_array($x['start'])||!is_array($x['end']))throw new GraphFailure('calendar_response_invalid');
            if($x['isCancelled'])continue;
            $start=graphDate($x['start']);$end=graphDate($x['end']);if($end<=$start)throw new GraphFailure('calendar_time_invalid');
            if($start>=$to||$end<=$from)continue;
            $busy=strtolower($x['showAs'])!=='free';
            if(!$own&&!$busy)continue;
            // Do not request subject/body/participants for anybody other than the signed-in owner.
            $result[]=['start'=>$start,'end'=>$end,'busy'=>$busy,'title'=>$own?mb_substr((string)($x['subject']??'Outlook-Termin'),0,250):'Termin reserviert'];
        }
        if(!isset($data['@odata.nextLink']))return $result;
        if(!is_string($data['@odata.nextLink']))throw new GraphFailure('pagination_rejected');$url=$data['@odata.nextLink'];
    }
    throw new GraphFailure('calendar_page_limit');
}
function graphOverlaps(array $events,string $start,string $end): bool {
    foreach($events as $x)if($x['busy']&&$x['start']<$end&&$x['end']>$start)return true;return false;
}
function graphAvailability(PDO $p,int $who,string $start,string $end): array {
    if(graphMode($p)==='off')return [];
    return graphEvents(graphToken($p,$who),$start,$end,false);
}
function graphAssertFree(PDO $p,int $who,string $start,string $end): void {
    if(graphOverlaps(graphAvailability($p,$who,$start,$end),$start,$end))throw new InputError('Termin im Outlook-Kalender bereits reserviert.');
}
function graphCheckOwn(PDO $p,array $u): void {
    needWrite($u);$id=(int)$u['id'];$from=gmdate('Y-m-d H:i:s');$to=gmdate('Y-m-d H:i:s',time()+86400);
    graphEvents(graphToken($p,$id),$from,$to,true);
    run($p,'UPDATE sm_graph_accounts SET checked_at=UTC_TIMESTAMP() WHERE user_id=? AND token_box IS NOT NULL',[$id]);
    audit($p,$u,'graph_account',$id,'calendar_checked');
}
function graphQueue(PDO $p,array $u,array $b,string $kind): void {
    if(graphMode($p)!=='write')throw new InputError('Microsoft-Schreibzugriff ist nicht freigegeben.');
    $a=graphAccount($p,(int)$b['advisor_id']);
    if(!$a||!$a['token_box']||!graphScopeAllows($a['scope'],true))throw new InputError('Berater muss Microsoft-Konto mit Schreibberechtigung verbinden.');
    if($kind==='create'){
        if($b['status']!=='requested'||$b['sync_status']!=='local')throw new InputError('Vorgang bereits verarbeitet.');
    }elseif($kind==='cancel'){
        if($b['status']!=='confirmed'||$b['sync_status']!=='synced'||!graphJobEvent($p,(int)$b['id']))throw new InputError('Kein extern bestätigter Termin.');
    }else throw new InputError('Vorgang ungültig.');
    run($p,'INSERT INTO sm_graph_jobs(booking_id,kind,txid) VALUES(?,?,?)',[$b['id'],$kind,graphTxid()]);
    run($p,"UPDATE sm_bookings SET sync_status='pending' WHERE id=?",[$b['id']]);audit($p,$u,'booking',(int)$b['id'],'graph_'.$kind.'_queued');
}
function graphJobEvent(PDO $p,int $booking): ?string {
    $e=scalar($p,"SELECT event_id FROM sm_graph_jobs WHERE booking_id=? AND kind='create' AND status='done'",[$booking]);return is_string($e)&&$e!==''?$e:null;
}
function graphJobStatus(PDO $p,int $booking): ?array {
    return one($p,'SELECT id,kind,status,result_code,attempts FROM sm_graph_jobs WHERE booking_id=? ORDER BY id DESC LIMIT 1',[$booking]);
}
function graphJoin(mixed $v): string {
    if(!is_string($v)||strlen($v)>1000||!filter_var($v,FILTER_VALIDATE_URL))return '';
    $p=parse_url($v);return ($p['scheme']??'')==='https'&&in_array(strtolower($p['host']??''),['teams.microsoft.com','teams.live.com','teams.cloud.microsoft'],true)&&!isset($p['user'])&&!isset($p['pass'])?$v:'';
}
function graphEventPayload(array $b,array $job): array {
    $date=fn(string $s)=>['dateTime'=>str_replace(' ','T',$s),'timeZone'=>'UTC'];
    return ['subject'=>'Beratung: '.$b['topic'],'body'=>['contentType'=>'text','content'=>'Ihr vereinbarter persönlicher Beratungstermin.'],'start'=>$date($b['starts_at']),'end'=>$date($b['ends_at']),'showAs'=>'busy','sensitivity'=>'private','isOnlineMeeting'=>true,'onlineMeetingProvider'=>'teamsForBusiness','isReminderOn'=>true,'reminderMinutesBeforeStart'=>15,'transactionId'=>$job['txid'],'attendees'=>[['emailAddress'=>['address'=>$b['email'],'name'=>$b['first_name'].' '.$b['last_name']],'type'=>'required']]];
}
function graphRetry(PDO $p,array $u,int $id): void {
    needWrite($u);needModule($p,'bookings');
    schedulingTx($p,function()use($p,$u,$id){$b=one($p,'SELECT * FROM sm_bookings WHERE id=?',[$id]);if(!$b)throw new InputError('Termin fehlt.');own($u,(int)$b['advisor_id']);$j=graphJobStatus($p,$id);
        if(!$j||$j['status']!=='failed'||graphMode($p)!=='write')throw new InputError('Nur eindeutig vor dem Versand gescheiterte Vorgänge können erneut gestartet werden.');
        run($p,"UPDATE sm_graph_jobs SET status='queued',result_code='',started_at=NULL,finished_at=NULL WHERE id=?",[$j['id']]);run($p,"UPDATE sm_bookings SET sync_status='pending' WHERE id=?",[$id]);audit($p,$u,'booking',$id,'graph_retry');
    });
}
// A failed preflight may be abandoned. Uncertain outcomes must never be resubmitted or deleted.
// Preserve graph-created meetings on failed cancellation until the user can retry.
function graphAbandon(PDO $p,array $u,int $id): void {
    needWrite($u);needModule($p,'bookings');
    schedulingTx($p,function()use($p,$u,$id){$b=one($p,'SELECT * FROM sm_bookings WHERE id=?',[$id]);if(!$b)throw new InputError('Termin fehlt.');own($u,(int)$b['advisor_id']);$j=graphJobStatus($p,$id);
        if(!$j||$j['status']!=='failed')throw new InputError('Nur eindeutig nicht ausgeführte Vorgänge können verworfen werden.');
        // Delete the failed job so a deliberate new confirmation/cancellation can be scheduled.
        run($p,'DELETE FROM sm_graph_jobs WHERE id=?',[$j['id']]);run($p,'UPDATE sm_bookings SET sync_status=? WHERE id=?',[$j['kind']==='create'?'local':'synced',$id]);audit($p,$u,'booking',$id,'graph_abandoned',['kind'=>$j['kind']]);
    });
}
