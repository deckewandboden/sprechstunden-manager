<?php
declare(strict_types=1);
require dirname(__DIR__).'/app/bootstrap.php';
require dirname(__DIR__).'/app/PortalController.php';
use SprechstundenManager\{GraphAvailability as G,GraphConnectionError};

// Never use a real tenant or secret. Native production cURL transport only.
if(getenv('CI')!=='true'||getenv('SM_GRAPH_MOCK_ONLY')!=='1')throw new RuntimeException('Isolated CI only');
$proxy=getenv('https_proxy');
if(!is_string($proxy)||!preg_match('~^http://(?:localhost|127\\.0\\.0\\.1):[0-9]+/?$~D',$proxy))throw new RuntimeException('Missing local Dev Proxy');
if(getenv('no_proxy')||getenv('NO_PROXY'))throw new RuntimeException('Proxy bypass enabled');
$n=0;function ck(bool $b,string $label):void{global $n;if(!$b)throw new RuntimeException('FAIL '.$label);echo 'PASS '.(++$n).' '.$label.PHP_EOL;}
function getFixture(string $path):array{
    $ch=curl_init('https://graph.microsoft.com/v1.0/'.$path);
    curl_setopt_array($ch,[CURLOPT_RETURNTRANSFER=>true,CURLOPT_TIMEOUT=>10,CURLOPT_SSL_VERIFYPEER=>true,CURLOPT_SSL_VERIFYHOST=>2,CURLOPT_FOLLOWLOCATION=>false]);
    $body=curl_exec($ch);$status=curl_getinfo($ch,CURLINFO_RESPONSE_CODE);curl_close($ch);
    return [$status,is_string($body)?json_decode($body,true):null];
}
ck(getFixture('ci-proxy-canary')===[200,['fixture'=>'sm-r0863-devproxy-only']],'mock-only HTTPS canary with certificate verification');
[$status]=getFixture('ci-proxy-unmatched');
ck($status===502,'unmatched Graph request blocked by mock configuration');
function fail(callable $fn,string $needle):void{
    try{$fn();}catch(GraphConnectionError $e){ck(str_contains($e->getMessage(),$needle)&&!str_contains($e->getMessage(),'NEVER-LEAK'),'safe error: '.$needle);return;}
    throw new LogicException('Expected failure: '.$needle);
}
$guid=fn($n)=>sprintf('00000000-0000-0000-0000-%012d',$n);
$cfg=fn($tenant,$mailboxes,$users)=>['readonly_enabled'=>true,'tenant_id'=>$guid($tenant),'client_id'=>$guid(200),'client_secret'=>'synthetic-not-a-secret','mailboxes'=>$mailboxes,'mailbox_users'=>$users];
$a=$cfg(1,[11=>'a@example.invalid',13=>'error13@example.invalid',14=>'error14@example.invalid',15=>'error15@example.invalid',16=>'error16@example.invalid',17=>'expected@example.invalid',18=>'missing@example.invalid'],array_combine([11,13,14,15,16,17,18],array_map($guid,[11,13,14,15,16,17,18])));
$b=$cfg(2,[12=>'b@example.invalid'],[12=>$guid(12)]);
$g=new G(['connections'=>[$a,$b]]);
$t=fn($s)=>new DateTimeImmutable('2027-01-15T'.$s.'Z');
$g->authenticate();ck($g->mappingCount()===8,'two separate synthetic tenant connections');
$g->warm(11,$t('09:00:00'),$t('14:00:00'));$g->warm(12,$t('09:00:00'),$t('14:00:00'));
ck(!$g->free(11,$t('10:01:00'),$t('10:15:00')),'Outlook busy blocks');
ck($g->free(12,$t('10:01:00'),$t('10:15:00')),'other advisor remains free');
ck($g->free(11,$t('10:30:00'),$t('11:00:00')),'adjacent boundary allowed');
ck($g->free(11,$t('11:01:00'),$t('11:15:00')),'explicit free allowed');
ck(!$g->free(11,$t('12:01:00'),$t('12:15:00')),'tentative blocks');
foreach([13=>401,14=>403,15=>429,16=>503] as $advisor=>$code){
    fail(fn()=>$g->warm($advisor,$t('09:00:00'),$t('14:00:00')), (string)$code);
    ck(!$g->free($advisor,$t('10:00:00'),$t('10:15:00')),'calendar fails closed HTTP '.$code);
}
ck(!$g->free(17,$t('10:00:00'),$t('10:15:00')),'foreign mailbox response rejected');
fail(fn()=>$g->warm(18,$t('09:00:00'),$t('14:00:00')),'Postfach nicht gefunden');
foreach([3=>'abgelaufen',4=>'ungültig',5=>'Administratorzustimmung'] as $tenant=>$expected){$auth=new G($cfg($tenant,[],[]));fail(fn()=>$auth->authenticate(),$expected);}
$link='https://teams.microsoft.com/l/meetup-join/ci-mock-only';
$r=$g->attendance(11,$link,$t('10:00:00'),$t('11:00:00'));
ck(count($r['records'])===2 && $r['mailbox']==='a@example.invalid','Teams attendance uses organizer and follows pagination');
$r2=$g->attendance(11,$link,new DateTimeImmutable('2027-01-22T10:00:00Z'),new DateTimeImmutable('2027-01-22T11:00:00Z'));
ck($r2['records']===[] && $r2['key']!==$r['key'],'reused meeting link distinct report, zero participants valid');
fail(fn()=>$g->attendance(11,$link,$t('12:00:00'),$t('13:00:00')),'Noch kein passender');
fail(fn()=>$g->attendance(14,$link,$t('10:00:00'),$t('11:00:00')),'Teams-Zugriff');
echo "Native Graph cURL via Dev Proxy: $n checks PASS\n";
