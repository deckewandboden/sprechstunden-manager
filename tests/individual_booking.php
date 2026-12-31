<?php
declare(strict_types=1);
require_once __DIR__.'/profile_revision_fixture.php';
require dirname(__DIR__).'/app/bootstrap.php';
require dirname(__DIR__).'/app/PortalController.php';
use SprechstundenManager\{PortalStore,PortalAuth,Users,ConsultationTypes,PortalController,IndividualBooking,MessageOutbox,SmtpChannel,SmtpFailure,Config,PortalDenied,DeliveryQueue};
$db=SprechstundenManager\database(['dsn'=>getenv('TEST_DSN'),'username'=>getenv('TEST_DB_USER'),'password'=>getenv('TEST_DB_PASSWORD')]);
if($db->query('SELECT DATABASE()')->fetchColumn()!=='sm_test')throw new RuntimeException('CI only');
if(($argv[1]??'')==='--reserve'){
    $public=new PortalStore($db,(int)$argv[2],null,null,$argv[3]);
    echo "ready\n";fflush(STDOUT);
    if(trim((string)fgets(STDIN))!=='start')exit(2);
    (new IndividualBooking($public))->request((int)$argv[4],(int)$argv[5],(int)$argv[6],'person@example.invalid','Person',$argv[7]);
    exit(0);
}
function ck($v,$msg){if(!$v)throw new RuntimeException('FAIL '.$msg);echo 'PASS '.$msg.PHP_EOL;}
function deny(callable $f,string $msg){try{$f();}catch(InvalidArgumentException|PortalDenied){ck(true,$msg);return;}throw new RuntimeException('FAIL accepted '.$msg);}
final class IndividualFixtureChannel implements SmtpChannel{
 public array $writes=[];private array $replies=['220 ready','250 STARTTLS','220 go','250 AUTH PLAIN','235 accepted','250 sender','250 recipient','354 data','250 accepted','221 bye'];
 public function read():string{if(!$this->replies)throw new SmtpFailure('response_unavailable');return array_shift($this->replies);} public function write(string $data):void{$this->writes[]=$data;} public function startTls():void{} public function close():void{}
 public function token(string $kind):string{$mime=implode('',$this->writes);if(!preg_match('/Content-Transfer-Encoding: base64\r\n\r\n(.*?)\r\n\.\r\n/s',$mime,$m)||!preg_match('/\?booking='.$kind.'#([a-f0-9]{64})/',base64_decode($m[1]),$matches))throw new RuntimeException('Missing token in captured MIME');return $matches[1];}
}
$db->exec("INSERT INTO organizations(name,timezone) VALUES('Individual booking CI','Europe/Berlin')");$org=(int)$db->lastInsertId();
$admin=Users::create($db,$org,'individual-admin@example.invalid','CI-individual-password-123!','administrator');
$dir=sys_get_temp_dir().'/sm-individual-'.bin2hex(random_bytes(8));mkdir($dir,0700);$path=$dir.'/config.json';
$cfg=['mode'=>'production','public_base_url'=>'https://example.invalid/sm/','database'=>['dsn'=>'mysql:dbname=sm_test','username'=>'test','password'=>'test'],'smtp_delivery'=>['enabled'=>true,'live_approved'=>true,'host'=>'smtp.example.invalid','port'=>587,'username'=>'fixture','password'=>'fixture-secret','sender'=>'stage@example.invalid']];
Config::create($path,$cfg);
try {
 $s=new PortalStore($db,$org,['id'=>$admin,'organization_id'=>$org,'email'=>'individual-admin@example.invalid','roles'=>PortalAuth::roles($db,$admin)],null,$path);
 $guest=new PortalStore($db,$org,null,null,$path);$manager=new IndividualBooking($guest);$out=new MessageOutbox($guest);
 $s->setModules(PortalStore::MODULES);
 $advisor=Users::create($db,$org,'individual-advisor@example.invalid','CI-individual-advisor-123!','advisor');
 (new PortalController($s))->act('profile',['profile_revision'=>renderedProfileRevision($s,$advisor),'id'=>(string)$advisor,'name'=>'CI Host','email'=>'','phone'=>'','bio'=>'','published'=>'1']);
 $type=ConsultationTypes::create($db,$org,'Individual CI',30);
 $page=$s->saveLanding($type,['title'=>'Independent booking landing','intro'=>'CI','privacy'=>'https://example.invalid/privacy','imprint'=>'https://example.invalid/imprint','sections'=>['bookings']],true,0);
 $date=(new DateTimeImmutable('+7 days',new DateTimeZone('Europe/Berlin')))->format('Y-m-d');
 for($day=1;$day<=7;$day++)$s->addHours($advisor,$day,'09:00','17:00');
 $first=$s->createSlot($type,$advisor,$date.'T10:00');$second=$s->createSlot($type,$advisor,$date.'T11:00');$third=$s->createSlot($type,$advisor,$date.'T12:00');
 $unused=$s->createSlot($type,$advisor,$date.'T16:00');
 $other=Users::create($db,$org,'individual-other@example.invalid','CI-individual-other-123!','advisor');
 $owner=new PortalStore($db,$org,['id'=>$advisor,'organization_id'=>$org,'email'=>'individual-advisor@example.invalid','roles'=>PortalAuth::roles($db,$advisor)],null,$path);
 $foreign=new PortalStore($db,$org,['id'=>$other,'organization_id'=>$org,'email'=>'individual-other@example.invalid','roles'=>PortalAuth::roles($db,$other)],null,$path);
 ck($s->organizationHours()===null&&!$s->hasWorkingHours($other),'existing organization does not inherit silently');
 $standard=[];foreach(range(1,7) as $day)$standard[$day]=['active'=>true,'start'=>'09:00','end'=>'17:00','pause'=>60];
 deny(fn()=>$owner->saveOrganizationHours($standard),'advisor cannot change organization hours');
 $bad=$standard;$bad[1]['pause']=480;deny(fn()=>$s->saveOrganizationHours($bad),'invalid pause rejected');
 $form=[];foreach($standard as $day=>$r){$form['work_active_'.$day]='1';$form['work_start_'.$day]=$r['start'];$form['work_end_'.$day]=$r['end'];$form['work_pause_'.$day]=(string)$r['pause'];}
 deny(fn()=>(new PortalController($s))->act('hours_org_save',$form),'missing edit version cannot change organization hours');
 $form['expected']=PortalStore::hoursProfileDigest($s->organizationHours()??[]);
 ck((new PortalController($s))->act('hours_org_save',$form)==='hours','organization hours save routed to own page');
 ck($s->organizationHours()===$standard,'organization standard persisted');
 ck(count($s->effectiveWorkingHours($other))===14,'inherited days and split pauses');
 ck(count($s->effectiveWorkingHours($advisor))===7,'individual hours take precedence');
 $standardView=(new PortalController($foreign))->page('my_hours');
 ck(str_contains($standardView,'<div>Mo 09:00–17:00 · 60 Min. Pause</div>')&&str_contains($standardView,'<div>So 09:00–17:00 · 60 Min. Pause</div>'),'inherited working-hours table displays the actual daily rule and pause on separate lines');
 ck(!str_contains($standardView,'09:00–12:30, 13:30–17:00'),'inherited summary describes the explicit rule instead of its internal split windows');
 $workday=(int)$s->local($date.'T10:00')->format('N');
 $herited=$s->createSlot($type,$other,$date.'T10:00');
 deny(fn()=>$s->createSlot($type,$other,$date.'T12:30'),'standard pause blocks appointment');
 $changed=$standard;$changed[$workday]['active']=false;
 deny(fn()=>$s->saveOrganizationHours($changed),'default edit cannot invalidate inherited appointment');
 ck($s->organizationHours()===$standard,'conflicting standard update rolled back');
 deny(fn()=>$s->addHours($other,$workday,'13:00','17:00'),'first individual override cannot invalidate inherited appointment');
 ck(count($s->effectiveWorkingHours($other))===14,'invalid individual override rolled back');
 $s->deleteSlot($herited);
 $personal=$s->addHours($other,$workday,'13:00','17:00');
 ck(count($s->effectiveWorkingHours($other))===1,'individual override replaces full standard');
 $s->removeHours($personal);
 ck(count($s->effectiveWorkingHours($other))===14,'removed override restores inheritance');
 // Grouped profile editor: atomic updates, stable window identity and stale-write protection.
 $empty=PortalStore::hoursProfileDigest($s->hoursProfile($other));
 $week=$standard;foreach($week as &$day){$day['active']=false;$day['pause']=0;}unset($day);
 $week[$workday]=['active'=>true,'start'=>'09:00','end'=>'12:00','pause'=>0];
 $extras=[['weekday'=>$workday,'start_time'=>'14:00','end_time'=>'17:00']];
 $withBreak=$week;
 $withBreak[$workday]['pause']=30;
 $s->saveHoursProfile($other,'individual',$withBreak,$extras,$empty);
 $breakRows=$s->hoursProfile($other);
 $editProfile=fn()=>(new PortalController($s))->page('hours','',false,['edit'=>'profile-'.$other]);
 $editHtml=$editProfile();
 ck(count($breakRows)===3&&str_contains($editHtml,'name="work_pause_'.$workday.'" value="30"')&&str_contains($editHtml,'name="work_end_'.$workday.'" value="12:00"')&&str_contains($editHtml,'name="extra[0][start_time]"')&&!str_contains($editHtml,'name="extra[1][start_time]"'),'profile reopens with original break and separate additional window');
 ck(!$s->withinWorkingHours($other,$s->local($date.'T10:20'),$s->local($date.'T10:40')),'midpoint break remains unavailable');
 $s->saveHoursProfile($other,'individual',$withBreak,$extras,PortalStore::hoursProfileDigest($breakRows));
 ck($breakRows===$s->hoursProfile($other),'saving unchanged break retains window IDs');
 $morning=(int)$breakRows[0]['id'];
 $s->addHours($other,$workday,'09:00','10:00',$morning);
 $s->addHours($other,$workday,'09:00','10:15',$morning);
 ck(str_contains($editProfile(),'name="work_pause_'.$workday.'" value="0"')&&str_contains($editProfile(),'name="extra[1][start_time]"'),'editing an individual segment clears obsolete pause grouping permanently');
 $s->saveHoursProfile($other,'individual',$week,$extras,PortalStore::hoursProfileDigest($breakRows));
 ck(str_contains($editProfile(),'name="work_pause_'.$workday.'" value="0"')&&$s->withinWorkingHours($other,$s->local($date.'T10:20'),$s->local($date.'T10:40')),'removing break restores actual availability');
 $rows=$s->hoursProfile($other);ck(count($rows)===2,'individual atomic profile includes additional time window');
 $dayLabel=[1=>'Mo',2=>'Di',3=>'Mi',4=>'Do',5=>'Fr',6=>'Sa',7=>'So'][$workday];
 $individualView=(new PortalController($foreign))->page('my_hours');
 ck(str_contains($individualView,'<div>'.$dayLabel.' 09:00–12:00, 14:00–17:00</div>')&&!str_contains($individualView,'Min. Pause'),'individual table preserves both actual time windows without inventing a pause');
 $digest=PortalStore::hoursProfileDigest($rows);
 $s->saveHoursProfile($other,'individual',$week,$extras,$digest);
 ck($s->hoursProfile($other)===$rows,'unchanged time windows retain identity');
 deny(fn()=>$s->saveHoursProfile($other,'individual',$week,$extras,$empty),'stale profile update rejected');
 $overlap=[['weekday'=>$workday,'start_time'=>'11:00','end_time'=>'13:00']];
 deny(fn()=>$s->saveHoursProfile($other,'individual',$week,$overlap,$digest),'profile overlap refused');
 $reserved=$s->createSlot($type,$other,$date.'T10:00');
 $short=$week;$short[$workday]['active']=false;
 deny(fn()=>$s->saveHoursProfile($other,'individual',$short,$extras,$digest),'profile cannot invalidate existing reservation');
 ck($s->hoursProfile($other)===$rows,'profile conflict rolls back all windows');
 deny(fn()=>$owner->saveHoursProfile($other,'standard',[],[],$digest),'advisor cannot reset foreign profile');
 $s->deleteSlot($reserved);
 $s->saveHoursProfile($other,'standard',[],[],$digest);
 ck(count($s->effectiveWorkingHours($other))===14,'profile reset restores organization standard');

 deny(fn()=>$foreign->deleteSlot($unused),'foreign slot deletion denied');
 ck($owner->slotDeletionReason($unused)===null,'unused future slot deletable');
 $owner->deleteSlot($unused);
 ck(!$s->one('SELECT id FROM consultation_slots WHERE id=?',[$unused]),'unused slot removed');
 ck((bool)$s->one("SELECT id FROM audit_events WHERE entity_type='slot' AND entity_id=? AND event_code='slot.deleted'",[$unused]),'slot deletion audit preserved');
 $html=(new PortalController($guest))->publicPage($page);ck(str_contains($html,'public_book')&&str_contains($html,'Bestätigungslink anfordern'),'live booking form requires verification');
 $noMail=new PortalStore($db,$org);ck(!str_contains((new PortalController($noMail))->publicPage($page),'value="public_book"'),'public form closed without verified mail configuration');
 deny(fn()=>(new IndividualBooking($noMail))->request($page,$type,$first,'person@example.invalid','Person'),'direct request denied without mail configuration');
 deny(fn()=>$manager->request(999999,$type,$first,'person@example.invalid','Person'),'wrong page rejected');
 $email='person@example.invalid';
 $offerFor=static function(string $html,int $slot):string{
    if(!preg_match('/name="offer_revision_'.$slot.'" value="([a-f0-9]{64})"/',$html,$m))throw new RuntimeException('Missing public offer revision');
    return $m[1];
 };
 deny(fn()=>$manager->request($page,$type,$first,$email,'Person',$offerFor($html,$second)),'another slot revision cannot reserve the chosen appointment');
 $s->reschedule($second,$date.'T11:15');
 deny(fn()=>$manager->request($page,$type,$second,$email,'Person',$offerFor($html,$second)),'obsolete booking form cannot silently reserve a moved appointment');
 ck(!$s->one('SELECT id FROM booking_requests WHERE organization_id=?',[$org]),'no pending request after stale offer');
 $s->reschedule($second,$date.'T11:00');
 $offer=$offerFor((new PortalController($guest))->publicPage($page),$first);
 // Two independent PHP processes and database connections start together.
 $workers=[];
 try{
     for($i=0;$i<2;$i++){
         $proc=proc_open([PHP_BINARY,__FILE__,'--reserve',(string)$org,$path,(string)$page,(string)$type,(string)$first,$offer],
             [0=>['pipe','r'],1=>['pipe','w'],2=>STDERR],$pipes);
         if(!is_resource($proc))throw new RuntimeException('Cannot start parallel reservation');
         $workers[]=[$proc,$pipes];stream_set_timeout($pipes[1],15);
         if(trim((string)fgets($pipes[1]))!=='ready')throw new RuntimeException('Reservation worker not ready');
     }
     foreach($workers as [$proc,$pipes]){fwrite($pipes[0],"start\n");fclose($pipes[0]);}
     foreach($workers as [$proc,$pipes]){fclose($pipes[1]);ck(proc_close($proc)===0,'parallel reservation handled');}
 }finally{
     foreach($workers as [$proc,$pipes])if(is_resource($proc)){proc_terminate($proc);proc_close($proc);}
 }
 ck((int)$s->one("SELECT COUNT(*) n FROM message_outbox WHERE organization_id=? AND kind='booking_verify'",[$org])['n']===1,'parallel requests generate only one verification message');
 $manager->request($page,$type,$first,'other@example.invalid','Other');
 ck((int)$s->one('SELECT COUNT(*) n FROM booking_requests WHERE organization_id=?',[$org])['n']===1,'only one active hold');
 ck(!$s->one('SELECT id FROM contacts WHERE organization_id=?',[$org]),'no contact before verification');
 ck(!in_array($first,array_map('intval',array_column($guest->publicSlots($type),'id')),true),'hold hidden from public availability');
 deny(fn()=>$owner->deleteSlot($first),'held slot cannot delete');
 deny(fn()=>$owner->reschedule($first,$date.'T15:00'),'pending verification protects the selected time');
 deny(fn()=>$s->transfer($first,$other),'pending verification protects the selected advisor');
 ck(!$s->one('SELECT slot_id FROM slot_revisions WHERE slot_id=?',[$first]),'rejected changes leave no slot revision');
 ck((int)$s->one('SELECT COUNT(*) n FROM booking_requests WHERE slot_id=?',[$first])['n']===1,'held request history preserved');
 deny(fn()=>$s->book($type,$first,'staff@example.invalid','Staff',false),'admin cannot book concurrently held slot');
 $channels=[];$connector=function()use(&$channels){$ch=new IndividualFixtureChannel();$channels[]=$ch;return $ch;};
 ck($out->dispatch($cfg,$connector)===1,'verification mail dispatched once');
 $token=$channels[0]->token('confirm');
 // Simulate expiration during processing, after the initial verification.
 $db->exec("CREATE TRIGGER ci_expire_request AFTER INSERT ON booking_access FOR EACH ROW UPDATE booking_requests SET verify_until=UTC_TIMESTAMP() WHERE organization_id=NEW.organization_id AND email=NEW.email");
 try{
    deny(fn()=>$manager->confirm($token),'expired during final write');
    ck(!$s->one('SELECT id FROM bookings WHERE slot_id=?',[$first])&&!$s->one('SELECT id FROM contacts WHERE organization_id=?',[$org])&&$s->one('SELECT status FROM consultation_slots WHERE id=?',[$first])['status']==='open','expired confirmation rolls back booking, identity and slot');
 }finally{$db->exec('DROP TRIGGER ci_expire_request');}
 $manage=$manager->confirm($token);$r=$manager->manage($manage);$id=(int)$r['booking_id'];
 ck($r['status']==='booked'&&(int)$r['slot_id']===$first,'verified request creates booking');
 deny(fn()=>$s->deleteSlot($first),'booked slot permanently protected');
 deny(fn()=>$manager->confirm($token),'single-use confirmation');
 deny(fn()=>$manager->manage(str_repeat('a',64)),'invalid management token');
 ck($out->dispatch($cfg,$connector)===1&&$channels[1]->token('manage')===$manage,'personal management mail delivered');
 $uid=DeliveryQueue::identity($s,$id);
 ck(str_contains($manager->screen('manage',$manage),'booking_move'),'personal management includes rebooking action');
 $parallel=$s->createSlot($type,$other,$date.'T11:00');
 $s->book($type,$parallel,$email,'Person',false);
 $option='<option value="'.$second.'"';
 ck(in_array($second,array_map('intval',array_column($guest->publicSlots($type),'id')),true),'other visitors may still book the free advisor');
 ck(!str_contains($manager->screen('manage',$manage),$option),'personal rebooking hides contact conflict with another advisor');
 deny(fn()=>$manager->move($manage,$second),'personal rebooking rejects same conflict on submit');
 $s->cancelSlot($parallel,'CI release');
 ck(str_contains($manager->screen('manage',$manage),$option),'cancelled contact conflict restores choice');
 // A confirmed group with a different host overlaps the requested
 // destination. Anonymous listings remain generic, personal choices do not.
 $s->run("INSERT INTO open_session_plans(organization_id,type_id,page_id,advisor_id,status,config_json) VALUES(?,?,?,?,'planned',?)",[$org,$type,$page,$other,json_encode(['host'=>$other,'capacity'=>1])]);
 $planId=$s->id();
 $s->run("INSERT INTO open_session_occurrences(plan_id,local_date,starts_at,ends_at) SELECT ?,?,starts_at,ends_at FROM consultation_slots WHERE id=?",[$planId,$date,$second]);
 $occurrenceId=$s->id();
 $s->run("INSERT INTO group_registrations(occurrence_id,contact_id,email,display_name,status,hold_seat,verified_at,privacy_url) VALUES(?,?,?,'Person','confirmed',0,UTC_TIMESTAMP(),?)",[$occurrenceId,$r['contact_id'],$email,'https://example.invalid/privacy']);
 $registrationId=$s->id();
 ck(in_array($second,array_map('intval',array_column($guest->publicSlots($type),'id')),true),'anonymous listing does not expose a contact calendar');
 ck(!str_contains($manager->screen('manage',$manage),$option),'personal rebooking hides confirmed group conflict');
 deny(fn()=>$manager->move($manage,$second),'personal rebooking protects group participant across different advisors');
 ck((int)$manager->manage($manage)['slot_id']===$first,'failed cross-module move retains the original slot');
 $s->run("UPDATE group_registrations SET status='cancelled' WHERE id=?",[$registrationId]);
 ck(str_contains($manager->screen('manage',$manage),$option),'cancelled group registration releases personal availability');
 $s->run("DELETE FROM group_registrations WHERE id=?",[$registrationId]);
 $s->run("DELETE FROM open_session_occurrences WHERE id=?",[$occurrenceId]);
 $s->run("DELETE FROM open_session_plans WHERE organization_id=? AND id=?",[$org,$planId]);
 $beforeMove=$manager->screen('manage',$manage);
 $revision=static function(string $html,string $name):string{
     if(!preg_match('/name="'.preg_quote($name,'/').'" value="([a-f0-9]{64})"/',$html,$m))throw new RuntimeException('Missing revision '.$name);
     return $m[1];
 };
 $expected=$revision($beforeMove,'booking_revision');
 $destination=$revision($beforeMove,'destination_'.$second);
 $s->reschedule($second,$date.'T11:15');
 deny(fn()=>$manager->move($manage,$second,$expected,$destination),'rebooking rejects destination moved after rendering');
 ck((int)$manager->manage($manage)['slot_id']===$first,'stale destination leaves original booking intact');
 $s->reschedule($second,$date.'T11:00');
 $manager->move($manage,$second,$expected,$destination);$r=$manager->manage($manage);
 deny(fn()=>$manager->cancel($manage,$expected),'old browser tab cannot cancel the rescheduled appointment');
 deny(fn()=>$manager->move($manage,$first,$expected),'old browser tab cannot move booking back');
 ck((int)$manager->manage($manage)['slot_id']===$second,'stale personal actions leave new appointment intact');
 ck((int)$r['booking_id']===$id&&(int)$r['slot_id']===$second&&DeliveryQueue::identity($s,$id)===$uid,'stable booking and calendar identity after move');
 ck($s->one('SELECT status FROM consultation_slots WHERE id=?',[$first])['status']==='open','previous slot released');
 deny(fn()=>$owner->deleteSlot($first),'released slot referenced by booking move protected');
 ck((int)$s->one('SELECT COUNT(*) n FROM booking_self_changes WHERE booking_id=?',[$id])['n']===1,'change history retained');
 $manager->request($page,$type,$third,'other@example.invalid','Other');
 deny(fn()=>$manager->move($manage,$third),'rebooking into held slot rejected');
 ck((int)$manager->manage($manage)['slot_id']===$second,'failed move atomic');
 $s->run('UPDATE booking_requests SET verify_until=DATE_SUB(UTC_TIMESTAMP(),INTERVAL 1 SECOND) WHERE slot_id=?',[$third]);
 $manager->sweep();ck($s->one('SELECT id FROM booking_requests WHERE slot_id=?',[$third])!==null,'expired request retained with disabled retention');
 deny(fn()=>$s->deleteSlot($third),'expired request remains protected until retention processing');
 ck($s->one("SELECT m.state FROM message_outbox m JOIN booking_requests r ON r.id=m.entity_id AND r.organization_id=m.organization_id WHERE r.slot_id=? AND m.kind='booking_verify'",[$third])['state']==='superseded','expired verification mail superseded');
 $manager->move($manage,$third);
 ck((int)$manager->manage($manage)['slot_id']===$third,'expired hold released');
 $publishNotice=fn(string $url)=>$s->saveLanding($type,['title'=>'Independent booking landing','intro'=>'CI','privacy'=>$url,'imprint'=>'https://example.invalid/imprint','sections'=>['bookings']],true,$page);
 $publishNotice('https://example.invalid/new-notice');
 $changedNotice=$manager->screen('manage',$manage);
 ck(!str_contains($changedNotice,'booking_move')&&str_contains($changedNotice,'booking_cancel')&&str_contains($changedNotice,'Datenschutzhinweise wurden geändert'),'new privacy notice blocks old management link for moves only');
 deny(fn()=>$manager->move($manage,$first),'stale privacy notice rejected under the booking lock');
 ck((int)$manager->manage($manage)['slot_id']===$third,'notice change retains original appointment');
 $manager->cancel($manage);$manager->cancel($manage);
 $publishNotice('https://example.invalid/privacy');
 ck($manager->manage($manage)['status']==='cancelled','participant cancellation idempotent');
 ck((int)$s->one('SELECT COUNT(*) n FROM booking_self_changes WHERE booking_id=?',[$id])['n']===3,'two reschedules and cancellation retained');
 ck((int)$s->one('SELECT COUNT(*) n FROM booking_cancellations WHERE booking_id=?',[$id])['n']===1,'one cancellation record');
 deny(fn()=>$manager->move($manage,$first),'cancelled booking cannot rebook');
 $jobs=$s->rows('SELECT kind,state FROM delivery_jobs WHERE booking_id=?',[$id]);ck(in_array('cancellation',array_column($jobs,'kind'),true),'cancellation queued');
 $manager->request($page,$type,$first,$email,'Person');
 $s->saveLanding($type,['title'=>'Independent booking landing','intro'=>'CI','privacy'=>'https://example.invalid/Privacy','imprint'=>'https://example.invalid/imprint','sections'=>['bookings']],true,$page);
 ck(in_array($first,array_map('intval',array_column($guest->publicSlots($type),'id')),true),'a changed published notice releases the former pending slot');
 deny(fn()=>$manager->request($page,$type,$first,$email,'Person',$offer),'previously displayed privacy URL cannot authorize a new hold after publication');
 ck(in_array($first,array_map('intval',array_column($guest->publicSlots($type),'id')),true),'stale privacy submission keeps slot available');
 ck($manager->manage($manage)['status']==='cancelled','publishing keeps verified booking history');
 $other=new PortalStore($db,$org+10000,null,null,$path);deny(fn()=>(new IndividualBooking($other))->manage($manage),'tenant scope prevents cross-organization token access');
 echo "Individual booking suite PASS\n";
} finally {foreach(glob($dir.'/*')?:[] as $f)unlink($f);rmdir($dir);}
