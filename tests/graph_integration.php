<?php
declare(strict_types=1);
namespace SM;
if(PHP_SAPI!=='cli'||getenv('SM_TEST_ISOLATED')!=='1'||getenv('SM_TEST_DB_NAME')!=='sm_test')throw new \RuntimeException('Isolated CI only');
foreach(['Core','Install','Users','Schedule','Domain','Graph','GraphWorker'] as $f)require __DIR__.'/../app/'.$f.'.php';
$p=db(getConfig());$cfg=getConfig();if($cfg['database']!=='sm_test'||$cfg['host']!=='127.0.0.1')throw new \RuntimeException('Unexpected test DB');
$n=0;
function verify(bool $ok,string $label): void {global $n;if(!$ok)throw new \RuntimeException('FAIL '.$label);$n++;echo "PASS $label\n";}
function mustReject(callable $f): bool {try{$f();return false;}catch(InputError|Denied){return true;}}
// Recreate the R08 schema state on the isolated DB only; preserve existing R08 users and data.
$oldUsers=(int)scalar($p,'SELECT COUNT(*) FROM sm_users');$oldBookings=(int)scalar($p,'SELECT COUNT(*) FROM sm_bookings');
foreach(['sm_graph_jobs','sm_graph_accounts','sm_graph_config'] as $t)$p->exec('DROP TABLE '.$t);
run($p,"DELETE FROM sm_migrations WHERE version='002'");
migrate($p);migrate($p);
verify((int)scalar($p,"SELECT COUNT(*) FROM sm_migrations WHERE version='002'")===1&&(int)scalar($p,'SELECT COUNT(*) FROM sm_users')===$oldUsers&&(int)scalar($p,'SELECT COUNT(*) FROM sm_bookings')===$oldBookings&&graphMode($p)==='off','R08 to R09 upgrade preserves users/bookings, idempotent and disabled by default');
$admin=userById($p,1);$advisor=userById($p,2);$reader=userById($p,3);
$a=['mode'=>'write','tenant'=>'organizations','client_id'=>'11111111-1111-4111-8111-111111111111','redirect_uri'=>'https://staging.example.invalid/graph-callback.php','client_secret'=>'synthetic-secret','approve_write'=>'1'];
verify(mustReject(fn()=>graphSaveConfig($p,$advisor,$a)),'advisor cannot configure Graph');
graphSaveConfig($p,$admin,$a);
graphMap($p,$admin,['id'=>'2','upn'=>'advisor@example.invalid']);
graphMap($p,$admin,['id'=>'1','upn'=>'admin@example.invalid']);
verify(graphConfig($p)['secret_box']!=='synthetic-secret'&&graphOpen(graphConfig($p)['secret_box'],'graph-config')['secret']==='synthetic-secret','secret encrypted and recoverable');
verify(mustReject(fn()=>graphOpen(graphConfig($p)['secret_box'],'graph-user-2')),'encrypted secret bound to context');
verify(mustReject(fn()=>graphMap($p,$advisor,['id'=>'1','upn'=>'evil@example.invalid'])),'advisor cannot remap another mailbox');
verify(mustReject(fn()=>graphToken($p,2)),'missing consent fails closed');
$transport=null;$calls=[];$writes=0;$mode='free';$busyStart='';$busyEnd='';$refreshes=0;
$events=function()use(&$mode,&$busyStart,&$busyEnd){
    if($mode==='read_error')throw new GraphFailure('http_503',503);
    if($mode==='free'||$mode==='write_timeout'||$mode==='cancel')return [];
    $dt=fn($v)=>['dateTime'=>str_replace(' ','T',$v).'.0000000','timeZone'=>'UTC'];
    return [['start'=>$dt($busyStart),'end'=>$dt($busyEnd),'showAs'=>'busy','isCancelled'=>false,'subject'=>'GEHEIM Fremdtermin','body'=>['content'=>'Niemals anzeigen']]];
};
$GLOBALS['SM_GRAPH_TEST_TRANSPORT']=function($url,$kind,$method,$headers,$body)use(&$calls,&$writes,&$mode,&$refreshes,$events){
    $calls[]=[$url,$method,$body];
    if($kind==='token'){$refreshes++;return ['access_token'=>'synthetic-access-new','refresh_token'=>'synthetic-refresh-new','scope'=>'Calendars.ReadWrite User.Read','expires_in'=>3600];}
    if($method==='GET'&&str_contains($url,'calendarView'))return ['value'=>$events()];
    if($method==='POST'&&str_ends_with($url,'/events')){$writes++;if($mode==='write_timeout')throw new GraphFailure('transport');return ['id'=>'synthetic-event-'.$writes,'onlineMeeting'=>['joinUrl'=>'https://teams.microsoft.com/l/meetup-join/test-'.$writes]];}
    if($method==='POST'&&str_ends_with($url,'/cancel')){$writes++;return [];}
    throw new \RuntimeException('Unexpected mocked graph call');
};
$token=['access'=>'synthetic-access','refresh'=>'synthetic-refresh','scope'=>'Calendars.ReadWrite User.Read','expires'=>time()-1];
run($p,'UPDATE sm_graph_accounts SET subject_id=?,token_box=?,scope=?,expires_at=? WHERE user_id=2',['22222222-2222-4222-8222-222222222222',graphSeal($token,'graph-user-2'),$token['scope'],$token['expires']]);
verify(graphToken($p,2)==='synthetic-access-new'&&$refreshes===1&&graphToken($p,2)==='synthetic-access-new'&&$refreshes===1,'refresh token rotation and cache');
$day=(new \DateTimeImmutable('+7 days',zone($p)))->format('Y-m-d');$make=fn($t)=>utcString(localDateTime($day,$t,zone($p)));
$busyStart=$make('15:00');$busyEnd=$make('15:30');$mode='busy';
$own=graphEvents('synthetic-access-new',$make('09:00'),$make('18:00'),true);
$foreign=graphEvents('synthetic-access-new',$make('09:00'),$make('18:00'),false);
verify($own[0]['title']==='GEHEIM Fremdtermin'&&$foreign[0]['title']==='Termin reserviert'&&!str_contains(json_encode($foreign),'GEHEIM')&&!str_contains(end($calls)[0],'subject'),'own calendar subjects, foreign busy-only fetch and projection');
$topic=one($p,'SELECT * FROM sm_topics WHERE id=1');$times=slots($p,$topic,$day);
verify(!in_array('15:00',$times,true)&&in_array('15:30',$times,true),'Outlook busy interval blocks overlapping booking');
$mode='read_error';verify(mustReject(fn()=>slots($p,$topic,$day)),'Graph outage blocks slots rather than local fallback');
$mode='free';
$c=['first_name'=>'Graph','last_name'=>'Test','company'=>'Test only','email'=>'graph-visitor@example.invalid'];
$id=requestBooking($p,$advisor,1,$day,'15:00',$c);
confirmBooking($p,$advisor,$id);
verify($writes===0&&one($p,'SELECT status,sync_status FROM sm_bookings WHERE id=?',[$id])===['status'=>'requested','sync_status'=>'pending'],'approval queues without external write or premature confirmation');
verify(mustReject(fn()=>cancelBooking($p,$advisor,$id)),'pending booking cannot be cancelled locally');
verify(graphWorker($p)===1&&$writes===1,'worker sends one creation');
$b=one($p,'SELECT * FROM sm_bookings WHERE id=?',[$id]);$j=graphJobStatus($p,$id);
verify($b['status']==='confirmed'&&$b['sync_status']==='synced'&&str_contains($b['join_url'],'teams.microsoft.com')&&$j['status']==='done','Graph event ID and Teams link confirm only successful booking');
$created=array_values(array_filter($calls,fn($x)=>$x[1]==='POST'&&str_ends_with($x[0],'/events')));
$payload=json_decode($created[0][2],true);
verify($payload['transactionId']&&$payload['onlineMeetingProvider']==='teamsForBusiness'&&$payload['attendees'][0]['emailAddress']['address']===$c['email']&&$payload['sensitivity']==='private','private Teams event payload with contact attendee and transaction ID');
verify(graphWorker($p)===0&&$writes===1,'worker does not duplicate successful invitations');
cancelBooking($p,$advisor,$id);verify(graphWorker($p)===1&&$writes===2&&one($p,'SELECT status FROM sm_bookings WHERE id=?',[$id])['status']==='cancelled','external cancellation updates local status after success');
cancelBooking($p,$advisor,$id,true);verify(!one($p,'SELECT id FROM sm_bookings WHERE id=?',[$id]),'confirmed cancellation can be deleted');
$id2=requestBooking($p,$advisor,1,$day,'15:30',$c);confirmBooking($p,$advisor,$id2);
$mode='busy';$busyStart=$make('15:30');$busyEnd=$make('16:00');
graphWorker($p);verify(graphJobStatus($p,$id2)['status']==='failed'&&$writes===2,'last-minute Outlook conflict before send');
$mode='free';graphRetry($p,$advisor,$id2);graphWorker($p);verify(graphJobStatus($p,$id2)['status']==='done'&&$writes===3,'safe preflight rejection can be retried');
$id3=requestBooking($p,$advisor,1,$day,'16:00',$c);confirmBooking($p,$advisor,$id3);$mode='write_timeout';
graphWorker($p);verify(graphJobStatus($p,$id3)['status']==='uncertain'&&$writes===4&&mustReject(fn()=>graphRetry($p,$advisor,$id3))&&mustReject(fn()=>cancelBooking($p,$advisor,$id3,true)),'uncertain write cannot be retried or deleted');
verify(graphWorker($p)===0&&$writes===4,'uncertain jobs never replay automatically');
$mode='free';$id4=requestBooking($p,$advisor,1,$day,'16:30',$c);confirmBooking($p,$advisor,$id4);
run($p,"UPDATE sm_graph_jobs SET status='running' WHERE booking_id=?",[$id4]);graphWorker($p);
verify(graphJobStatus($p,$id4)['status']==='uncertain'&&$writes===4,'interrupted worker job held for reconciliation');
graphDisconnect($p,$advisor);
verify(mustReject(fn()=>graphToken($p,2))&&mustReject(fn()=>graphMap($p,$admin,['id'=>'2','upn'=>'replacement@example.invalid'])),'disconnect blocks availability and prevents reassignment of unresolved events');
echo "$n Graph integration groups PASS (synthetic transport, actual MariaDB)\n";
