<?php
declare(strict_types=1);
require dirname(__DIR__).'/app/bootstrap.php';
require dirname(__DIR__).'/app/PortalController.php';
use SprechstundenManager\{GraphAvailability as G,GraphConnectionError,GraphCalendarWriter as W};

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
// The same fail-closed local proxy also exercises the actual native cURL
// write adapter, not an injected transport. These are isolated mock-only
// fixtures. No Microsoft tenant, user, event or invitation is touched.
$writeCfg=['mode'=>'staging','graph'=>['connections'=>[$a,$b]],'graph_write'=>['enabled'=>true,'live_approved'=>true,'advisor_ids'=>[11,12],'booking_enabled'=>true,'booking_test_recipient'=>'booking-ci@example.invalid']];
$denied=$writeCfg;$denied['graph_write']['live_approved']=false;
fail(fn()=>new W($denied),'nicht freigegeben');
$w=new W($writeCfg);
ck($w->identity(11)!==$w->identity(12)&&$w->identity(14)===null,'write access isolated by advisor and tenant');
ck($w->bookingAllowed(11,'booking-ci@example.invalid')&&!$w->bookingAllowed(11,'wrong@example.invalid'),'staging invitation recipient allowlist');
$start='2027-01-15 10:00:00';$end='2027-01-15 11:00:00';
$payload=W::payload('CI synthetic event',$start,$end,'Microsoft Teams',true);
$txn='00000000-0000-4000-8000-000000000011';$txn2='00000000-0000-4000-8000-000000000012';$txn3='00000000-0000-4000-8000-000000000013';
$join='https://teams.microsoft.com/l/meetup-join/ci-write-only';
fail(fn()=>$w->create(14,$payload,$txn),'Kein freigegebenes Postfach');
fail(fn()=>$w->create(11,W::bookingPayload('CI denied booking',$start,$end,'wrong@example.invalid'),$txn2),'Einladung nicht freigegeben');
$created=$w->create(11,$payload+['transactionId'=>$txn3],$txn);
ck($created===['id'=>'ci-write-event','join'=>$join],'native Outlook POST returns Teams link and durable event ID; supplied payload cannot override transaction');
ck($w->inspectOwned(11,'ci-write-event',$txn,true)===$created,'native ownership GET verifies original transaction ID');
fail(fn()=>$w->inspectOwned(11,'ci-write-event',$txn2,true),'Eigentum');
ck($w->inspectOwned(11,'ci-missing',$txn,true)===null,'native known missing event is handled safely');
$moved=W::payload('CI moved event','2027-01-15 11:00:00','2027-01-15 12:00:00','Microsoft Teams',true);
ck($w->update(11,'ci-write-event',$moved)===$created,'native Outlook PATCH retains Teams join URL');
fail(fn()=>$w->update(11,'ci-forbidden',$moved),'403');
$booking=$w->create(11,W::bookingPayload('CI allowed booking',$start,$end,'booking-ci@example.invalid'),$txn3);
ck($booking===['id'=>'ci-booking-event','join'=>$join],'native invitation POST uses allowed synthetic recipient');
ck($w->create(12,$payload,$txn2)===['id'=>'ci-other-tenant','join'=>$join],'native separate tenant and mailbox POST');
fail(fn()=>$w->create(12,$payload,$txn3),'Teilnahmelink ungültig');
$w->delete(11,'ci-write-event');ck(true,'native Outlook DELETE accepts 204');
$w->delete(11,'ci-missing');ck(true,'native repeated Outlook DELETE accepts 404');
echo "Native Graph cURL via Dev Proxy: $n checks PASS\n";
