<?php
declare(strict_types=1);
require dirname(__DIR__).'/app/GraphAvailability.php';
use SprechstundenManager\GraphAvailability as G;
$n=0;function ck(bool $b,string $label):void{global $n;if(!$b)throw new RuntimeException($label);echo 'PASS '.(++$n).' '.$label.PHP_EOL;}
$when=fn($s)=>new DateTimeImmutable('2027-01-15T'.$s.'Z');
$item=fn($start,$end,$status)=>['start'=>['dateTime'=>'2027-01-15T'.$start,'timeZone'=>'UTC'],'end'=>['dateTime'=>'2027-01-15T'.$end,'timeZone'=>'UTC'],'status'=>$status,'subject'=>'PRIVATE','location'=>'PRIVATE'];
$mail='calendar@example.invalid';
$response=['value'=>[['scheduleId'=>$mail,'scheduleItems'=>[$item('10:00:00','10:30:00','busy'),$item('11:00:00','11:30:00','free'),$item('12:00:00','12:30:00','tentative'),$item('13:00:00','13:30:00','unknown')]]]];
$config=['tenant_id'=>'00000000-0000-0000-0000-000000000001','client_id'=>'00000000-0000-0000-0000-000000000002','client_secret'=>'fixture-only','mailboxes'=>[2=>$mail]];
$requests=[];$g=new G($config,function($url,$headers,$body)use(&$requests,$response){$requests[]=[$url,$headers,$body];return str_contains($url,'login.microsoftonline.com')?['access_token'=>'fixture.test.token']:$response;});
ck(G::configured([])===null,'default is disconnected');
ck($g->mapped(2)&&!$g->mapped(3),'mailboxes explicit');
ck($g->free(3,$when('10:00:00'),$when('10:30:00')),'unmapped local only');
ck(!$requests,'unmapped makes no requests');
$g->warm(2,$when('09:00:00'),$when('14:00:00'));
ck(count($requests)===2,'mocked OAuth and one read');
ck(str_ends_with($requests[1][0],'/calendar/getSchedule'),'read-only endpoint');
ck($g->free(2,$when('09:00:00'),$when('10:00:00')),'adjacent free');
ck(!$g->free(2,$when('10:05:00'),$when('10:20:00')),'busy denied');
ck($g->free(2,$when('11:05:00'),$when('11:20:00')),'free status allowed');
ck(!$g->free(2,$when('12:05:00'),$when('12:20:00')),'tentative denied');
ck(!$g->free(2,$when('13:05:00'),$when('13:20:00')),'unknown denied');
ck(count($requests)===2,'read cache scoped to request');
foreach([['error'=>['code'=>'ServiceUnavailable']],['@odata.nextLink'=>'https://example.invalid/more'],[]] as $extra){
    $row=['scheduleId'=>$mail,'scheduleItems'=>[]];
    if(!$extra)$row['scheduleItems@odata.nextLink']='https://example.invalid/more';
    $partial=new G($config,static fn($url)=>str_contains($url,'login.microsoftonline.com')?['access_token'=>'fixture.token']:$extra+['value'=>[$row]]);
    ck(!$partial->free(2,$when('09:00:00'),$when('10:00:00')),'partial or failed schedule does not authorize a booking');
}
ck(count(G::parse($response,$mail))===3,'only blocked intervals retained');
$overlay=$g->busyIntervals(2,$when('09:00:00'),$when('14:00:00'));
ck(count($overlay)===3&&count($overlay[0])===2&&$overlay[0][0] instanceof DateTimeImmutable&&$overlay[0][1] instanceof DateTimeImmutable&&!str_contains(json_encode($overlay),'PRIVATE'),'calendar overlay returns only busy intervals, no subjects or locations');
try{$g->busyIntervals(3,$when('09:00:00'),$when('14:00:00'));throw new LogicException('unmapped overlay allowed');}catch(RuntimeException){ck(true,'calendar overlay requires mapped advisor');}

$bad=new G($config,fn()=>throw new RuntimeException('fixture outage'));
ck(!$bad->free(2,$when('10:00:00'),$when('10:30:00')),'transport failure blocks');
ck(G::forPortal([])===null,'portal disconnected by default');
ck(G::forPortal(['graph'=>['readonly_enabled'=>false,'tenant_id'=>[]]])===null,'explicit disabled ignores malformed credentials');
foreach([['graph'=>['readonly_enabled'=>'true']],['graph'=>['readonly_enabled'=>true,'tenant_id'=>[]]],['graph'=>array_replace($config,['readonly_enabled'=>true,'mailboxes'=>[0=>$mail]])]] as $invalid){
 $unavailable=G::forPortal($invalid);
 ck($unavailable!==null&&$unavailable->configurationError(),'invalid portal config fails closed');
 ck($unavailable->mapped(3)&&$unavailable->mappingCount()===0,'unknown mappings safely blocked');
 ck(!$unavailable->free(3,$when('10:00:00'),$when('10:30:00')),'configuration fault blocks availability');
 try{$unavailable->warm(3,$when('10:00:00'),$when('10:30:00'));throw new LogicException('invalid config warmed');}catch(RuntimeException){ck(true,'invalid config cannot warm');}
}
$parse=fn($start,$end,$status='busy')=>G::parse(['value'=>[['scheduleId'=>$mail,'scheduleItems'=>[$item($start,$end,$status)]]]],$mail);
$micro=$parse('10:00:00.9000000','10:00:00.9000001');
ck($micro[0][0]==$when('10:00:00')&&$micro[0][1]==$when('10:00:01'),'100 ns busy window rounded outward');
foreach([['10:00:00.9','10:00:00.8'],['10:00:00.1','10:00:00.1000000'],['10:00:01.1','10:00:00.9']] as [$start,$end]){
 try{$parse($start,$end);throw new LogicException('invalid fraction accepted');}catch(RuntimeException){ck(true,'reversed or empty precise interval rejected');}
}
ck($parse('10:00:00.1','10:00:00.2','free')===[],'free fractional interval ignored');

$refreshFail=false;$refreshes=0;
$refresh=new G($config,function($url)use(&$refreshFail,&$refreshes,$mail){
    if(str_contains($url,'login.microsoftonline.com'))return ['access_token'=>'fixture.test.token'];
    $refreshes++;
    if($refreshFail)throw new RuntimeException('fixture outage');
    return ['value'=>[['scheduleId'=>$mail,'scheduleItems'=>[]]]];
});
$refresh->warm(2,$when('09:00:00'),$when('14:00:00'));
ck($refresh->free(2,$when('10:00:00'),$when('11:00:00')),'initial free calendar');
$refreshFail=true;
try{$refresh->warm(2,$when('09:00:00'),$when('14:00:00'));throw new LogicException('failed refresh accepted');}catch(RuntimeException){ck(true,'refresh failure detected');}
ck(!$refresh->free(2,$when('10:00:00'),$when('11:00:00')) && $refreshes===3,'failed refresh invalidates stale availability');
ck(str_contains(G::httpFailure(false,403,[],true)->getMessage(),'Teams-Zugriff'),'Teams permissions diagnostic distinct');
ck(str_contains(G::httpFailure(false,404,[],true)->getMessage(),'Bericht nicht gefunden'),'Teams missing report diagnostic distinct');
echo "Graph fixture $n checks PASS\n";

$event=fn($id,$status,$a,$b)=>['id'=>$id,'showAs'=>$status,'isCancelled'=>false,'start'=>['dateTime'=>'2027-01-15T'.$a,'timeZone'=>'UTC'],'end'=>['dateTime'=>'2027-01-15T'.$b,'timeZone'=>'UTC']];
$events=[$event('own-id','busy','10:00:00','10:30:00')];
$view=new G($config,function($url,$headers,$body)use(&$events){if(str_contains($url,'login.microsoftonline.com'))return ['access_token'=>'fixture.test.token'];if(!str_contains($url,'/calendarView?')||!str_contains(implode(' ',$headers),'ImmutableId'))throw new RuntimeException('wrong endpoint');return ['value'=>$events];});
ck($view->freeExcept(2,$when('10:15:00'),$when('10:45:00'),['own-id']),'owned immutable event does not block reschedule');
foreach([['error'=>['code'=>'ServiceUnavailable']],['@odata.count'=>2],['@odata.count'=>1]] as $index=>$meta){
    $partialView=new G($config,static fn($url)=>str_contains($url,'login.microsoftonline.com')?['access_token'=>'fixture.token']:$meta+['value'=>$events]);
    ck($partialView->freeExcept(2,$when('10:15:00'),$when('10:45:00'),['own-id'])===($index===2),'rescheduling requires a complete error-free calendar view '.$index);
}
$events[]=$event('foreign-id','busy','10:30:00','11:00:00');
ck(!$view->freeExcept(2,$when('10:15:00'),$when('10:45:00'),['own-id']),'foreign overlap still blocks');
ck(!$view->freeExcept(2,$when('10:15:00'),$when('10:25:00'),['different']),'unrelated event not excluded');

$reads=0;
$previewGraph=new G($config,function($url)use(&$reads,&$events){
    if(str_contains($url,'login.microsoftonline.com'))return ['access_token'=>'fixture.token'];
    $reads++;
    return ['value'=>$events,'@odata.count'=>count($events)];
});
$checkWindow=fn($a,$b)=>$previewGraph->freeExcept(2,$when($a),$when($b),['own-id']);
$results=$previewGraph->withPreviewView(2,$when('09:00:00'),$when('12:00:00'),['own-id'],fn()=>[
    $checkWindow('10:00:00','10:30:00'),$checkWindow('10:15:00','10:45:00'),$checkWindow('11:00:00','11:30:00')
]);
ck($reads===1&&$results===[true,false,true],'one calendar read covers preview including adjacent free intervals');
$events[]=$event('new-id','busy','11:00:00','11:30:00');
ck(!$checkWindow('11:00:00','11:30:00')&&$reads===2,'saving after preview detects newly added conflict');
$events=[$events[0],$events[0]];
ck(!$checkWindow('10:00:00','10:30:00'),'duplicated event ID cannot hide missing appointment');
// Separate identity check; successful calendar access is not equivalent to directory access.
$dirCfg=['tenant_id'=>'00000000-0000-0000-0000-000000000001','client_id'=>'00000000-0000-0000-0000-000000000002','client_secret'=>'fixture','mailboxes'=>[1=>'advisor@example.invalid']];
$dir=new \SprechstundenManager\GraphAvailability($dirCfg,static function($url){if(str_contains($url,'oauth2'))return ['access_token'=>'fixture'];if(!str_contains($url,'/users/advisor%40example.invalid?%24select='))throw new RuntimeException('Unexpected directory query');return ['id'=>'00000000-0000-0000-0000-000000000003','mail'=>'advisor@example.invalid','userPrincipalName'=>'advisor@example.invalid'];});
if($dir->directory(1)['mail']!=='advisor@example.invalid')throw new RuntimeException('Directory mismatch');
$dirFail=new \SprechstundenManager\GraphAvailability($dirCfg,static fn($url)=>str_contains($url,'oauth2')?['access_token'=>'fixture']:['id'=>'00000000-0000-0000-0000-000000000003','mail'=>'foreign@example.invalid','userPrincipalName'=>'advisor@example.invalid']);
try{$dirFail->directory(1);throw new RuntimeException('Foreign mailbox accepted');}catch(\SprechstundenManager\GraphConnectionError){}
echo "PASS directory identity and rejection of mismatched mailbox\n";
