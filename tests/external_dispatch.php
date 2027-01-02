<?php
declare(strict_types=1);
require_once __DIR__.'/profile_revision_fixture.php';
require dirname(__DIR__).'/app/bootstrap.php';
require dirname(__DIR__).'/app/PortalController.php';
use SprechstundenManager\{PortalStore,PortalAuth,PortalController,Users,ConsultationTypes,Contacts,GraphAvailability,GraphConnectionError,GraphCalendarWriter,OpenSessionPlans,OpenSessionGraphSync,DeliveryQueue,SmtpChannel,SmtpFailure,Config,PortalDenied,WorkerMonitor};
$db=SprechstundenManager\database(['dsn'=>getenv('TEST_DSN'),'username'=>getenv('TEST_DB_USER'),'password'=>getenv('TEST_DB_PASSWORD')]);
if($db->query('SELECT DATABASE()')->fetchColumn()!=='sm_test')throw new RuntimeException('CI only');
$n=0;function ck($v,$msg){global $n;if(!$v)throw new RuntimeException('FAIL '.$msg);echo 'PASS '.(++$n).' '.$msg.PHP_EOL;}
$db->exec("INSERT INTO organizations(name,timezone) VALUES('Dispatch CI','Europe/Berlin')");$org=(int)$db->lastInsertId();
$admin=Users::create($db,$org,'dispatch-admin@example.invalid','CI-dispatch-password-123!','administrator');
$entry=['readonly_enabled'=>true,'tenant_id'=>'00000000-0000-0000-0000-000000000001','client_id'=>'00000000-0000-0000-0000-000000000002','client_secret'=>'fixture','mailboxes'=>[$admin=>'organizer@example.invalid']];
$read=new GraphAvailability($entry,static fn($url)=>str_contains($url,'oauth2')?['access_token'=>'fixture-token']:(str_contains($url,'calendarView')?['value'=>[]]:['value'=>[['scheduleId'=>'organizer@example.invalid','scheduleItems'=>[]]] ]));
$s=new PortalStore($db,$org,['id'=>$admin,'organization_id'=>$org,'email'=>'dispatch-admin@example.invalid','roles'=>PortalAuth::roles($db,$admin)],$read);
$worker=new PortalStore($db,$org);$s->setModules(PortalStore::MODULES);
(new PortalController($s))->act('profile',['profile_revision'=>renderedProfileRevision($s,$admin),'id'=>(string)$admin,'name'=>'Dispatch Host','email'=>'','phone'=>'','bio'=>'','published'=>'1']);
$type=ConsultationTypes::create($db,$org,'Dispatch Type',30);
$page=$s->saveLanding(0,['title'=>'Dispatch page','intro'=>'CI','privacy'=>'https://example.invalid/privacy','imprint'=>'https://example.invalid/imprint'],true,0);
$date=(new DateTimeImmutable('next monday',new DateTimeZone('Europe/Berlin')))->format('Y-m-d');
$fields=['host'=>(string)$admin,'first'=>$date,'last'=>$date,'start'=>'11:00','end'=>'12:00','repeat'=>'once','format'=>'online','place'=>'','link'=>'','exceptions'=>'','meeting_mode'=>'graph'];
$existing=['enabled'=>'1','meeting_mode'=>'existing']+$fields;
try{\SprechstundenManager\OpenConsultation::validated($s,$existing);throw new RuntimeException('missing Teams link accepted');}catch(InvalidArgumentException $e){ck(str_contains($e->getMessage(),'Meeting-Link'),'explicit existing link required');}
$existing['link']='https://teams.microsoft.com/l/meetup-join/shared-test';
$existing['repeat']='weekly';$existing['last']=$s->local($date.'T11:00')->modify('+7 days')->format('Y-m-d');
$shared=\SprechstundenManager\OpenConsultation::validated($s,$existing);
final class DispatchChannel implements SmtpChannel{
    public array $writes=[];public function __construct(private array $replies){} public function read():string{if(!$this->replies)throw new SmtpFailure('response_unavailable');return array_shift($this->replies);}public function write(string $data):void{$this->writes[]=$data;}public function startTls():void{}public function close():void{}
}
$dir=sys_get_temp_dir().'/sm-connections-'.bin2hex(random_bytes(10));
mkdir($dir,0700);
try{
    file_put_contents($dir.'/config.json',json_encode(['mode'=>'staging','public_base_url'=>'https://ci.example.invalid','smtp_test'=>['enabled'=>true,'test_recipient'=>'probe@example.invalid'],'database'=>['dsn'=>'mysql:dbname=sm_test','username'=>'fixture','password'=>'fixture']],JSON_THROW_ON_ERROR));
    $other=Users::create($db,$org,'dispatch-viewer@example.invalid','CI-dispatch-password-123!','viewer');
    $selfStore=new PortalStore($db,$org,$s->user,$read,$dir.'/config.json');
    $otherStore=new PortalStore($db,$org,['id'=>$other,'organization_id'=>$org,'email'=>'dispatch-viewer@example.invalid','roles'=>PortalAuth::roles($db,$other)],null,$dir.'/config.json');
    $rooms=new \SprechstundenManager\PersonalConnections($selfStore);
    $room=['provider'=>'meet','favorite'=>'yes','revision'=>'0','room_url'=>'https://meet.google.com/abc-defg-hij'];
    $rooms->save('room_save',$room);
    $mode=array_key_first($rooms->options()[$admin]);
    $captured=\SprechstundenManager\OpenConsultation::validated($selfStore,['meeting_mode'=>$mode,'enabled'=>'1']+$fields);
    ck($captured['link']===$room['room_url']&&$captured['meeting_mode']==='manual','meeting room copied into independent plan');
    $rooms->save('room_save',['revision'=>substr($mode,5),'room_url'=>'https://meet.google.com/klm-nopq-rst']+$room);
    $blocked=static function(callable $fn,string $label){
        try{$fn();}catch(PortalDenied|InvalidArgumentException){ck(true,$label);return;}
        throw new RuntimeException('Unexpected access: '.$label);
    };
    $blocked(fn()=>$rooms->resolve($admin,$mode),'old meeting choice must be reselected');
    $token=array_key_first($rooms->options()[$admin]);
    $blocked(fn()=>(new \SprechstundenManager\PersonalConnections($otherStore))->resolve($admin,$token),'viewer cannot read another advisor room');
    $rooms->save('room_remove',['revision'=>substr($token,5),'provider'=>'meet']);
    ck(!$rooms->options()&&$captured['link']===$room['room_url'],'removing changed room keeps previous plan link');
    $mailAccounts=new \SprechstundenManager\PersonalMail($selfStore);
    $mailAccounts->configure(['provider'=>'smtp','enabled'=>'yes','hosts'=>'smtp.example.invalid','revision'=>'0']);
    $mailAccounts->begin(['provider'=>'smtp','label'=>'CI','sender'=>'sender@example.invalid','username'=>'sender','password'=>'fixture-password','host'=>'smtp.example.invalid','port'=>'587']);
    $account=$s->one('SELECT id,revision FROM personal_mail_accounts WHERE organization_id=? AND user_id=?',[$org,$admin]);
    $blocked(fn()=>(new \SprechstundenManager\PersonalMail($otherStore))->action('pm_remove',$account),'viewer cannot delete administrator mailbox');
    $blocked(fn()=>$mailAccounts->action('pm_default',$account),'untested mailbox cannot be made default');
    $mailAccounts->action('pm_remove',$account);
    foreach(['microsoft','google'] as $provider){
        $grants=[];$gmail=0;
        $fakeHttp=static function($url,$body,$headers)use(&$grants,&$gmail){
            if(str_ends_with($url,'/token')){
                parse_str($body,$form);$grants[]=$form['grant_type'];
                return [200,json_encode(['access_token'=>'mock-access','refresh_token'=>'mock-refresh','expires_in'=>60])];
            }
            if(str_ends_with($url,'/userinfo'))return [200,'{"email":"sender@example.invalid","verified_email":true}'];
            if(str_ends_with($url,'/messages/send')&&in_array('Authorization: Bearer mock-access',$headers,true)){
                $gmail++;return [200,'{"id":"test-only"}'];
            }
            throw new RuntimeException('Unexpected provider request');
        };
        $channel=new DispatchChannel(['220 ready','250 STARTTLS','220 go','250 AUTH XOAUTH2','235 accepted','250 sender','250 recipient','354 data','250 accepted','221 bye']);
        $service=new \SprechstundenManager\PersonalMail($selfStore,new \SprechstundenManager\MailOAuth($fakeHttp),fn()=>$channel);
        $service->configure(['provider'=>$provider,'enabled'=>'yes','revision'=>'0','client'=>'fixture','secret'=>'fixture-only','tenant'=>'organizations']);
        $url=$service->begin(['provider'=>$provider,'label'=>'CI OAuth','sender'=>'sender@example.invalid']);
        parse_str(parse_url($url,PHP_URL_QUERY),$args);
        ck($args['code_challenge_method']==='S256'&&!str_contains($url,'fixture-only'),$provider.' starts with PKCE and no client secret in redirect');
        $reply=['mail_callback'=>$provider,'state'=>$args['state'],'code'=>'ci-only'];
        $blocked(fn()=>$service->callback(['state'=>'expired']+$reply),$provider.' rejects invalid state');
        $service->callback($reply);
        $blocked(fn()=>$service->callback($reply),$provider.' rejects duplicate callback');
        $account=$s->one('SELECT id,revision FROM personal_mail_accounts WHERE organization_id=? AND user_id=? AND provider=?',[$org,$admin,$provider]);
        $service->action('pm_test',$account);
        ck($grants===['authorization_code','refresh_token'],$provider.' expired token renewed');
        ck($provider==='google'?($gmail===1&&!$channel->writes):($gmail===0&&str_contains(implode('',$channel->writes),'AUTH XOAUTH2 ')),$provider.' uses only the selected mail transport');
        $service->action('pm_default',$account);
        $blocked(fn()=>$service->action('pm_remove',$account),$provider.' default account protected');
        $service->action('pm_reset',$account);
        $service->action('pm_remove',$account);
    }
    $s->run('DELETE FROM mail_provider_settings WHERE organization_id=?',[$org]);
}finally{
    @unlink($dir.'/mfa.key');@unlink($dir.'/config.json');@rmdir($dir);
}

ck($shared['meeting_mode']==='manual'&&$shared['link']===$existing['link'],'existing series link preserves worker-compatible storage');
$plans=new OpenSessionPlans($s);$plan=$plans->save(0,$type,$page,$fields,'planned');$oid=(int)$s->one('SELECT id FROM open_session_occurrences WHERE plan_id=?',[$plan])['id'];
$cfg=OpenSessionPlans::config($plans->find($plan));ck(OpenSessionGraphSync::link($s,$oid,$cfg)==='','no fake Teams link before synchronization');
$config=['mode'=>'staging','graph'=>$entry,'graph_write'=>['enabled'=>true,'live_approved'=>true,'advisor_ids'=>[$admin]]];
$calls=[];$transport=static function($method,$url,$headers,$body)use(&$calls){$calls[]=[$method,$url,$headers,$body];if(str_contains($url,'oauth2'))return [200,['access_token'=>'fixture-token']];if($method==='DELETE')return [204,[]];return [$method==='POST'?201:200,['id'=>'fixture-event-1','onlineMeeting'=>['joinUrl'=>'https://teams.microsoft.com/l/meetup-join/fixture-only']]];};
$bad=$config;$bad['graph_write']['live_approved']=false;try{new GraphCalendarWriter($bad,$transport);throw new RuntimeException('unapproved accepted');}catch(GraphConnectionError){ck(!$calls,'unapproved Graph performs no calls');}
$sync=new OpenSessionGraphSync($worker,new GraphCalendarWriter($config,$transport));
ck($sync->run()['synced']===1,'Graph event created');ck(count($calls)===2&&$calls[1][0]==='POST'&&str_contains($calls[1][1],'/users/organizer%40example.invalid/events'),'correct organizer resource');
$body=json_decode($calls[1][3],true);ck($body['isOnlineMeeting']&&$body['onlineMeetingProvider']==='teamsForBusiness'&&isset($body['transactionId']),'real Teams event payload');
ck(OpenSessionGraphSync::link($s,$oid,$cfg)==='https://teams.microsoft.com/l/meetup-join/fixture-only','confirmed provider link persisted');
$dialog=fn()=>(new PortalController($s))->page('sessions','',false,['edit'=>(string)$plan,'occurrence'=>(string)$oid]);
ck(str_contains($dialog(),'Synchronisiert'),'confirmed event shows synchronized state');
ck($sync->run()['synced']===0&&count($calls)===2,'second worker does not recreate event');
$changed=$entry;$changed['mailboxes'][$admin]='other-organizer@example.invalid';
$remapped=new PortalStore($db,$org,null,new GraphAvailability($changed));
ck(OpenSessionGraphSync::link($remapped,$oid,$cfg)==='','remapped organizer never publishes previous Teams URL before worker');
ck(OpenSessionGraphSync::link($worker,$oid,$cfg)==='','missing current mapping cannot publish future Graph link');
$db->prepare("UPDATE open_session_graph_events SET mapping_key=? WHERE organization_id=? AND occurrence_id=?")->execute([$remapped->graph->calendarIdentity($admin),$org,$oid]);
ck($sync->run()['failed']===1&&count($calls)===2,'mapping mismatch counted exactly once without an external write');
ck($sync->run()['failed']===0&&count($calls)===2,'mapping failure held for review');
$db->prepare("UPDATE open_session_graph_events SET state='synced',error_code=NULL,mapping_key=? WHERE organization_id=? AND occurrence_id=?")->execute([$read->calendarIdentity($admin),$org,$oid]);
$plans->move($plan,$oid,$date,'13:00','14:00');ck(OpenSessionGraphSync::link($s,$oid,$cfg)==='','old link withheld during change');
ck(str_contains($dialog(),'Aktualisierung ausstehend')&&!OpenSessionGraphSync::isCurrent($s,$oid),'stale event no longer shown as synchronized');
ck($sync->run()['synced']===1&&$calls[2][0]==='PATCH','same event updated');ck(!isset(json_decode($calls[2][3],true)['isOnlineMeeting']),'meeting provider preserved on PATCH');
ck(OpenSessionGraphSync::isCurrent($s,$oid),'updated event current again');
$plans->remove($plan,'cancel_occurrence',$oid);
ck(str_contains($dialog(),'Entfernung in Outlook ausstehend'),'cancelled event pending remote removal');
ck($sync->run()['deleted']===1&&$calls[3][0]==='DELETE','cancel only owned event');ck($sync->run()['deleted']===0,'cancel idempotent');
ck($plans->find($plan)['status']==='cancelled','last individual cancellation closes the plan');
// Simulate a worker which crosses the end of another meeting during its first request.
$batchPlan=$plans->save(0,$type,$page,array_replace($fields,['repeat'=>'weekly','last'=>(new DateTimeImmutable($date))->modify('+7 days')->format('Y-m-d')]),'planned');
$batchDates=$s->rows('SELECT id,ends_at FROM open_session_occurrences WHERE plan_id=? ORDER BY id',[$batchPlan]);
$timeShift=false;$writes=[];$created=0;
$batchTransport=static function($method,$url,$headers,$body)use(&$writes,&$created,&$timeShift,$db,$batchDates){
    if(str_contains($url,'oauth2'))return [200,['access_token'=>'fixture-token']];
    $writes[]=$method;
    if($method==='DELETE')return [204,[]];
    if($timeShift&&$method==='PATCH')$db->exec('SET timestamp='.PortalStore::fromUtc($batchDates[1]['ends_at'])->getTimestamp());
    $event=$method==='POST'?++$created:1;
    return [$method==='POST'?201:200,['id'=>'batch-event-'.$event,'onlineMeeting'=>['joinUrl'=>'https://teams.microsoft.com/l/meetup-join/batch-'.$event]]];
};
$batchSync=new OpenSessionGraphSync($worker,new GraphCalendarWriter($config,$batchTransport));
ck($batchSync->run()['synced']===2,'two meetings confirmed before worker clock change');
$plans->move($batchPlan,(int)$batchDates[0]['id'],$date,'13:00','14:00');
$timeShift=true;
try{
    $batchResult=$batchSync->run();
    ck($batchResult['synced']===1&&$batchResult['deleted']===0&&$writes===['POST','POST','PATCH'],'meeting ending during batch is never deleted from Outlook');
    ck(OpenSessionGraphSync::isCurrent($s,(int)$batchDates[1]['id']),'historical Teams meeting stays available for attendance');
}finally{$db->exec('SET timestamp=0');}
$plans->remove($batchPlan,'cancel');
ck($batchSync->run()['deleted']===2,'explicit cancellation still removes both Outlook events');
$series=$plans->save(0,$type,$page,array_replace($fields,['repeat'=>'weekly','last'=>(new DateTimeImmutable($date))->modify('+7 days')->format('Y-m-d'),'meeting_mode'=>'manual']),'planned');
$pair=$s->rows('SELECT id FROM open_session_occurrences WHERE plan_id=? ORDER BY starts_at',[$series]);
ck(count($pair)===2,'two dates for status transition');
$plans->remove($series,'cancel_occurrence',(int)$pair[0]['id']);
ck($plans->find($series)['status']==='planned','one remaining date keeps the series open');
$plans->remove($series,'delete_occurrence',(int)$pair[1]['id']);
ck($plans->find($series)['status']==='cancelled','deleting last active date closes remaining cancelled series');
$plans->remove($series,'delete');
$series=$plans->save(0,$type,$page,array_replace($fields,['repeat'=>'weekly','last'=>(new DateTimeImmutable($date))->modify('+7 days')->format('Y-m-d'),'meeting_mode'=>'manual']),'planned');
$pair=$s->rows('SELECT id FROM open_session_occurrences WHERE plan_id=? ORDER BY starts_at',[$series]);
$plans->remove($series,'cancel_occurrence',(int)$pair[1]['id']);
$split=$plans->editOccurrence($series,(int)$pair[0]['id'],$type,$page,array_replace($fields,['meeting_mode'=>'manual']),'planned',[]);
ck($series!==$split&&$plans->find($series)['status']==='cancelled'&&$plans->find($split)['status']==='planned','detached live date does not leave a phantom planned series');
$plans->remove($split,'delete');
$plans->remove($series,'delete');
$plan=$plans->save(0,$type,$page,array_replace($fields,['start'=>'15:00','end'=>'16:00']),'planned');$oid=(int)$s->one('SELECT id FROM open_session_occurrences WHERE plan_id=?',[$plan])['id'];
$failedCalls=0;$fail=new OpenSessionGraphSync($worker,new GraphCalendarWriter($config,static function($method,$url)use(&$failedCalls){if(str_contains($url,'oauth2'))return [200,['access_token'=>'fixture-token']];$failedCalls++;throw new GraphConnectionError('unknown');}));
ck($fail->run()['failed']===1,'ambiguous Graph write recorded');ck($fail->run()['failed']===0&&$failedCalls===1,'ambiguous creation not blindly repeated');
// Recovery is explicit and read-only; a foreign event ID is rejected.
$unknown=$s->one('SELECT transaction_id FROM open_session_graph_events WHERE occurrence_id=?',[$oid]);
$recoveryCalls=[];$readOwned=new GraphCalendarWriter($config,static function($method,$url)use(&$recoveryCalls,$unknown){if(str_contains($url,'oauth2'))return [200,['access_token'=>'fixture-token']];$recoveryCalls[]=$method;$event=str_contains($url,'foreign-id')?'foreign-id':'recovered-id';return [200,['id'=>$event,'transactionId'=>$event==='foreign-id'?'not-owned':$unknown['transaction_id'],'isOnlineMeeting'=>true,'isCancelled'=>false,'attendees'=>[],'onlineMeeting'=>['joinUrl'=>'https://teams.microsoft.com/l/meetup-join/recovered-fixture']]];});
$recovery=new \SprechstundenManager\GraphRecovery($s,$readOwned);
try{$recovery->reconcile('open',$oid,'foreign-id',true);throw new RuntimeException('foreign event accepted');}catch(InvalidArgumentException){ck(true,'foreign transaction rejected');}
ck($s->one('SELECT state FROM open_session_graph_events WHERE occurrence_id=?',[$oid])['state']==='unknown','failed verification preserves uncertainty');
$recovery->reconcile('open',$oid,'recovered-id',true);
$recovered=$s->one('SELECT state,event_id,payload_hash FROM open_session_graph_events WHERE occurrence_id=?',[$oid]);
ck($recovered['state']==='synced'&&$recovered['event_id']==='recovered-id'&&$recovered['payload_hash']===null&&$recoveryCalls===['GET','GET'],'read-only recovery records proven ownership and schedules current-state reconciliation');
ck(OpenSessionGraphSync::link($s,$oid,OpenSessionPlans::config($plans->find($plan)))===''&&!OpenSessionGraphSync::isCurrent($s,$oid),'recovered future session cannot expose a link before payload confirmation');
// SMTP: direct fixture records for a dedicated isolated organization.
$contact=Contacts::createOrFind($db,$org,'probe@example.invalid','CI recipient');
$add=function($time)use($s,$org,$admin,$type,$contact,$date){$start=$s->local($date.'T'.$time);$s->run("INSERT INTO consultation_slots(organization_id,type_id,advisor_id,starts_at,ends_at,status) VALUES(?,?,?,?,?,'booked')",[$org,$type,$admin,PortalStore::utc($start),PortalStore::utc($start->modify('+30 minutes'))]);$slot=$s->id();$s->run('INSERT INTO bookings(slot_id,contact_id) VALUES(?,?)',[$slot,$contact]);$booking=$s->id();$s->transaction(fn()=>DeliveryQueue::enqueue($s,$booking,'confirmation',gmdate('Y-m-d H:i:s')));return (int)$s->one('SELECT id FROM delivery_jobs WHERE booking_id=?',[$booking])['id'];};
$j=$add('08:00');$smtp=['mode'=>'staging','smtp_delivery'=>['enabled'=>true,'live_approved'=>true,'host'=>'smtp.example.invalid','port'=>587,'username'=>'fixture','password'=>'fixture-secret','sender'=>'stage@example.invalid','test_recipient'=>'probe@example.invalid']];
$replies=['220 ready','250 STARTTLS','220 go','250 AUTH PLAIN','235 accepted','250 sender','250 recipient','354 data'];$ch=new DispatchChannel([...$replies,'250 accepted','221 bye']);$q=new DeliveryQueue($worker);
ck($q->dispatch($smtp,1,fn()=>$ch)===1,'SMTP real MIME protocol adapter accepted fixture');ck($s->one('SELECT state FROM delivery_transmissions WHERE job_id=?',[$j])['state']==='sent','acceptance durably persisted');
ck($q->dispatch($smtp,1,fn()=>throw new RuntimeException('duplicate'))===0,'accepted generation never resent');
$j=$add('09:00');$ch=new DispatchChannel($replies);ck($q->dispatch($smtp,1,fn()=>$ch)===0,'unknown SMTP response not counted as sent');ck($s->one('SELECT state FROM delivery_transmissions WHERE job_id=?',[$j])['state']==='unknown','ambiguous SMTP result persisted');ck($q->dispatch($smtp,1,fn()=>throw new RuntimeException('duplicate'))===0,'unknown SMTP result not retried');
// Operator-enabled dispatch cannot be accidentally consumed by the manual renderer.
$private=tempnam(sys_get_temp_dir(),'sm-dispatch-fixture-');
try{
    $privateConfig=$smtp+['database'=>['dsn'=>'mysql:dbname=sm_test','username'=>'fixture','password'=>'fixture']];
    file_put_contents($private,json_encode($privateConfig,JSON_THROW_ON_ERROR));chmod($private,0600);
    $web=new PortalStore($db,$org,$s->user,null,$private);$j=$add('10:00');
    ck(!str_contains((new PortalController($web))->page('reminders'),'Fällige Jobs im Testmodus verarbeiten'),'live-enabled queue hides manual consumer');
    try{(new WorkerMonitor($web))->run('manual');throw new RuntimeException('manual worker allowed');}catch(PortalDenied){ck(true,'manual worker rejected at server');}
    try{(new DeliveryQueue($web))->process();throw new RuntimeException('renderer allowed');}catch(PortalDenied){ck(true,'direct renderer rejected under transaction lock');}
    ck($web->one('SELECT state FROM delivery_jobs WHERE id=?',[$j])['state']==='pending','manual run preserves pending dispatch');
    ck((new GraphCalendarWriter($config,$transport))->stillApproved($config+['ignored'=>true]),'same Graph approval unaffected by unrelated config');
    $changed=$config;$changed['graph_write']['live_approved']=false;
    ck(!(new GraphCalendarWriter($config,$transport))->stillApproved($changed),'changed Graph approval invalidates worker snapshot');
}finally{@unlink($private);}
$db->exec("INSERT INTO organizations(name,timezone) VALUES('Dispatch recovery second tenant','Europe/Berlin')");$recoveryOrg=(int)$db->lastInsertId();
$recoveryAdmin=Users::create($db,$recoveryOrg,'dispatch-recovery-other@example.invalid','CI-dispatch-other-123!','administrator');
$otherStore=new PortalStore($db,$recoveryOrg,['id'=>$recoveryAdmin,'organization_id'=>$recoveryOrg,'roles'=>PortalAuth::roles($db,$recoveryAdmin)]);
$db->beginTransaction();
try {
    // These are isolated synchronization log fixtures, not real appointments;
    // no worker is invoked during list, filter and pagination tests.
    $mapping=str_repeat('a',64);$transaction='00000000-0000-0000-0000-000000000001';
    foreach(['open_session_graph_events'=>'occurrence_id','booking_graph_events'=>'booking_id'] as $tableName=>$key){
        for($i=0;$i<105;$i++){
            $id=900000+$i;
            $when=(new DateTimeImmutable('2097-01-01 10:00:00',new DateTimeZone('UTC')))->modify('+'.$i.' minutes')->format('Y-m-d H:i:s');
            $s->run("INSERT INTO $tableName($key,organization_id,advisor_id,mapping_key,transaction_id,state,updated_at,error_code) VALUES(?,?,?,?,?,?,?,?)",[$id,$org,$admin,$mapping,$transaction,$i%2===0?'unknown':'failed',$when,'CI-RECOVERY-'.$i]);
        }
    }
    $otherStore->run("INSERT INTO booking_graph_events(booking_id,organization_id,advisor_id,mapping_key,transaction_id,state,updated_at,error_code) VALUES(?,?,?,?,?,?,?,?)",[999999,$recoveryOrg,$recoveryAdmin,$mapping,$transaction,'unknown','2097-01-01 12:00:00','CI-RECOVERY-FOREIGN']);
    $filter=['scope'=>'graph-recovery','q'=>'CI-RECOVERY-'];
    $screen=$recovery->render($filter);
    ck(str_contains($screen,'210 von ')&&str_contains($screen,'data-label="Vorgang">Sprechstunde #900104<')&&str_contains($screen,'data-label="Vorgang">Beratungstermin #900104<')&&!str_contains($screen,'data-label="Vorgang">Beratungstermin #900000<')&&!str_contains($screen,'CI-RECOVERY-FOREIGN'),'complete graph case list combines both types and restricts tenant');
    $oldest=$recovery->render($filter+['p'=>'5']);
    ck(str_contains($oldest,'Seite 5 / 5')&&str_contains($oldest,'data-label="Vorgang">Sprechstunde #900000<')&&str_contains($oldest,'data-label="Vorgang">Beratungstermin #900000<'),'graph case history beyond both former 100 limits');
    $single=$recovery->render($filter+['column'=>'0','contains'=>'Beratungstermin #900000','quick'=>[2=>'Synchronisationsstatus unklar'],'from'=>'2097-01-01','to'=>'2097-01-01']);
    ck(str_contains($single,'1 von ')&&str_contains($single,'data-label="Vorgang">Beratungstermin #900000<')&&!str_contains($single,'data-label="Vorgang">Sprechstunde #900000<'),'graph case type, localized status and date filters');
    $foreign=(new \SprechstundenManager\GraphRecovery($otherStore))->render($filter);
    ck(str_contains($foreign,'data-label="Vorgang">Beratungstermin #999999<')&&!str_contains($foreign,'900104'),'second tenant sees only its own graph case');
    ck($recoveryCalls===['GET','GET'],'graph case display never performs a Microsoft request');
}finally{$db->rollBack();}
echo "External dispatch: $n checks PASS\n";
