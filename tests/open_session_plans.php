<?php
declare(strict_types=1);
require_once __DIR__.'/profile_revision_fixture.php';
require dirname(__DIR__).'/app/bootstrap.php';
require dirname(__DIR__).'/app/PortalController.php';
require_once dirname(__DIR__).'/app/Slots.php';
require_once dirname(__DIR__).'/app/Bookings.php';
use SprechstundenManager\{PortalStore,PortalAuth,PortalController,PortalDenied,OpenSessionPlans,SessionWorkspace,ConsultationTypes,Users,OpenConsultation};
$db=SprechstundenManager\database(['dsn'=>getenv('TEST_DSN'),'username'=>getenv('TEST_DB_USER'),'password'=>getenv('TEST_DB_PASSWORD')]);
if($db->query('SELECT DATABASE()')->fetchColumn()!=='sm_test')throw new RuntimeException('CI only');
$n=0;function ck($v,$msg){global $n;if(!$v)throw new RuntimeException('FAIL '.$msg);echo 'PASS '.(++$n).' '.$msg.PHP_EOL;}
function deny(callable $f,string $msg){try{$f();}catch(InvalidArgumentException|PortalDenied){ck(true,$msg);return;}throw new RuntimeException('FAIL accepted '.$msg);}
$db->exec("INSERT INTO organizations(name,timezone) VALUES('Plan CI','Europe/Berlin')");$org=(int)$db->lastInsertId();
$a=Users::create($db,$org,'plan-ci-admin@example.invalid','CI-open-only-password-123!','administrator');
$b=Users::create($db,$org,'plan-ci-advisor@example.invalid','CI-open-only-password-123!','advisor');
// The same person must be eligible for both workflows. Administrator alone
// can host an open session but would fail advisor validation before overlap.
$db->prepare("INSERT INTO user_roles(user_id,role_id) SELECT ?,id FROM roles WHERE code='advisor'")->execute([$a]);
$make=fn($id)=>new PortalStore($db,$org,['id'=>$id,'organization_id'=>$org,'email'=>'test@example.invalid','roles'=>PortalAuth::roles($db,$id),'session_version'=>PortalAuth::version($db,$id)]);
$s=$make($a);$c=new PortalController($s);$plans=new OpenSessionPlans($s);$guest=new PortalStore($db,$org);
$s->setModules(PortalStore::MODULES);
$c->act('profile',['profile_revision'=>renderedProfileRevision($s,$a),'id'=>(string)$a,'name'=>'Plan Host','email'=>'','phone'=>'','bio'=>'','published'=>'1']);
$c->act('profile',['profile_revision'=>renderedProfileRevision($s,$b),'id'=>(string)$b,'name'=>'Plan Trainer','email'=>'','phone'=>'','bio'=>'','published'=>'1']);
$type=ConsultationTypes::create($db,$org,'Plan Type',30);$other=ConsultationTypes::create($db,$org,'Other Plan Type',30);
$page=$s->saveLanding(0,['title'=>'Independent landing'],false,0);
$page2=$s->saveLanding($other,['title'=>'Other landing'],false,0);
$first=new DateTimeImmutable('next monday',new DateTimeZone('Europe/Berlin'));$date=$first->format('Y-m-d');$next=$first->modify('+7 days')->format('Y-m-d');
$calendar=new \SprechstundenManager\CalendarWorkspace($s);
$onlySlot=$first->modify('+63 days')->setTime(10,0);
$s->run("INSERT INTO consultation_slots(organization_id,type_id,advisor_id,starts_at,ends_at,status) VALUES(?,?,?,?,?,'booked')",[$org,$type,$b,PortalStore::utc($onlySlot),PortalStore::utc($onlySlot->modify('+30 minutes'))]);
$singleSlot=$s->id();
ck(str_contains($calendar->render('',$b),'value="'.$onlySlot->format('Y-m-d').'"'),'default week finds individual appointment without sessions');
ck(str_contains($calendar->renderMonth('',$b),'value="'.$onlySlot->format('Y-m').'"'),'month and week select the same individual appointment');
ck(!str_contains($calendar->render('',$a),'value="'.$onlySlot->format('Y-m-d').'"'),'automatic week respects advisor filter');
ck(str_contains($calendar->render($date,$b),'value="'.$date.'"'),'explicit week does not jump');
$s->run("UPDATE consultation_slots SET status='cancelled' WHERE id=?",[$singleSlot]);
ck(!str_contains($calendar->render('',$b),'value="'.$onlySlot->format('Y-m-d').'"'),'cancelled appointment no longer selects week');
$late=$onlySlot->modify('first day of next month')->modify('+20 days');
$lateMonth=$late->format('Y-m');
$weekHref=static fn($day,$host)=>'href="?page=calendar&amp;week='.$day->format('Y-m-d').'&amp;advisor_filter='.$host;
$s->run("UPDATE consultation_slots SET status='booked',starts_at=?,ends_at=? WHERE id=?",[PortalStore::utc($late),PortalStore::utc($late->modify('+30 minutes')),$singleSlot]);
$chosen=$late->modify('-14 days');
ck(str_contains($calendar->render($chosen->format('Y-m-d'),$b,true),'&amp;focus_day='.$chosen->format('Y-m-d').'">Monatskalender'),'month switch remembers selected day');
$monthWithFocus=fn($day)=>$c->page('calendar','',false,['month'=>$lateMonth,'advisor_filter'=>(string)$b,'focus_day'=>$day]);
ck(str_contains($monthWithFocus($chosen->format('Y-m-d')),$weekHref($chosen,$b)),'explicit week preserved over automatic appointment selection');
foreach([$lateMonth.'-32',$chosen->modify('-1 month')->format('Y-m-d'),['invalid']] as $badFocus)
    ck(str_contains($monthWithFocus($badFocus),$weekHref($late,$b)),'invalid or stale week focus falls back to the next appointment');
ck(str_contains($calendar->renderMonth('',$b),$weekHref($late,$b)),'automatic month opens week containing next appointment');
ck(str_contains($calendar->renderMonth($lateMonth,$b,true),$weekHref($late,$b).'&amp;outlook=1"'),'week link keeps month appointment, selected advisor and Outlook');
ck(!str_contains($calendar->renderMonth($lateMonth,$a),$weekHref($late,$a)),'another advisor does not shift the week link');
$s->run("UPDATE consultation_slots SET status='cancelled' WHERE id=?",[$singleSlot]);
ck(str_contains($calendar->renderMonth($lateMonth,$b),$weekHref($late->modify('first day of this month'),$b)),'cancelled appointment does not shift an empty future month');
$s->run('DELETE FROM consultation_slots WHERE id=?',[$singleSlot]);
$f=['host'=>(string)$a,'first'=>$date,'last'=>$date,'start'=>'11:00','end'=>'12:00','repeat'=>'once','format'=>'online','place'=>'','link'=>'','exceptions'=>''];
ck(!str_contains($c->page('landing','',false,['edit'=>(string)$page]),'name="open_host"'),'landing editor has no planning fields');
ck(str_contains($c->page('sessions','',false,['edit'=>'new']),'id="session-plan-dialog"'),'planning dialog follows table');
$standalone=$s->saveLanding(0,['title'=>'Independent public page','intro'=>'Standalone','privacy'=>'https://example.invalid/privacy','imprint'=>'https://example.invalid/imprint'],true,0);
$guest->publicPageId=$standalone;ck($guest->landingType($standalone,true)===0&&$guest->publicLanding(0)['title']==='Independent public page','standalone published page without planning or default type');$guest->publicPageId=0;
$closure=$s->saveCalendarPeriod('company','CI company close',$date,$date,'',true);
deny(fn()=>$plans->save(0,$type,$page,$f,'planned'),'company closure blocks open session planning');
ck($plans->previewConflicts(0,$type,$page,$a,$date,$date,'once','11:00','12:00')===[$date=>'Sperrzeit / Abwesenheit'],'preflight detects company closure');
$s->deleteCalendarPeriod($closure);
$hint=$s->saveCalendarPeriod('school','CI nonblocking school holiday',$date,$date,'CI Region',false);
$id=$plans->save(0,$type,$page,$f,'planned');
ck(!$s->hasWorkingHours($a),'host initially has no weekly restrictions');
deny(fn()=>$s->addHours($a,1,'09:00','11:30'),'first window must cover complete planned session even without organization defaults');
deny(fn()=>$s->addHours($a,2,'09:00','17:00'),'first window cannot omit existing session weekday');
ck(!$s->hasWorkingHours($a),'rejected first windows leave no partial schedule');
$mondayWindow=$s->addHours($a,1,'10:00','17:00');
$tuesdayWindow=$s->addHours($a,2,'10:00','17:00');
deny(fn()=>$s->removeHours($mondayWindow),'cannot remove Monday while another window keeps restrictions in effect');
deny(fn()=>$s->addHours($a,1,'11:01','17:00',$mondayWindow),'cannot trim the start of an occupied window');
$s->removeHours($tuesdayWindow);
$s->removeHours($mondayWindow);
ck(!$s->hasWorkingHours($a),'like profile reset, removing the last window restores unrestricted open session planning');
$rejectSlot=function(string $from,string $to,string $message)use($db,$org,$type,$a,$s,$date){
    try{\SprechstundenManager\Slots::create($db,$org,$type,$a,$s->local($date.'T'.$from),$s->local($date.'T'.$to));}
    catch(RuntimeException $e){ck($e->getMessage()==='Overlapping slot'&&!$db->inTransaction(),$message);return;}
    throw new RuntimeException('Unexpected slot accepted');
};
$rejectSlot('11:15','11:45','direct slot creation respects open session and rolls back');
$s->deleteCalendarPeriod($hint);
deny(fn()=>$s->saveCalendarPeriod('company','CI company close',$date,$date,'',true),'existing open session prevents company closure');
ck($s->landingType($page)===0,'planning never rewrites independent page');
ck(!isset(json_decode($s->landingRecord($page)['draft_json'],true)['open']),'no schedule in landing JSON');
$id2=$plans->save(0,$type,$page,array_replace($f,['first'=>$next,'last'=>$next,'host'=>(string)$b]),'planned');
ck($id!==$id2&&count((new SessionWorkspace($s))->events())===2,'multiple meetings for one landing');
deny(fn()=>$plans->save(0,$type,$page,$f,'planned'),'same host/time rejected');
deny(fn()=>$plans->save(0,$type,$page,array_replace($f,['host'=>(string)$b]),'planned'),'same landing/time with different advisor rejected');
deny(fn()=>$plans->save(0,$other,$page,$f,'planned'),'same page and host overlap across types rejected');
deny(fn()=>(new OpenSessionPlans($make($b)))->save(0,$type,$page,$f,'planned'),'advisor cannot create plans');
deny(fn()=>(new OpenSessionPlans($make($b)))->find($id),'advisor cannot access other plan');
ck(count((new SessionWorkspace($make($b)))->events())===1,'own calendar scoped');
$ownWorkspace=new SessionWorkspace($make($b));
$ownEvent=$ownWorkspace->events(true)[0];
$ownFilters=['edit'=>(string)$ownEvent['id'],'occurrence'=>(string)$ownEvent['occurrence_id']];
$ownView=$ownWorkspace->page(true,$ownFilters);
ck(str_contains($ownView,'data-session-detail="'.$ownEvent['occurrence_id'].'"')&&str_contains($ownView,'href="?page=my_sessions" aria-label="Schließen"')&&!str_contains($ownView,'value="session_edit_occurrence"'),'advisor opens a single read-only occurrence instead of recurring list');
$ownMonth=substr($ownEvent['date'],0,7);
$ownCalendar=$ownWorkspace->page(true,$ownFilters+['from_calendar'=>$ownMonth,'advisor_filter'=>(string)$b,'outlook'=>'1']);
ck(str_contains($ownCalendar,'href="?page=calendar&amp;month='.$ownMonth.'&amp;advisor_filter='.$b.'&amp;outlook=1" aria-label="Schließen"'),'advisor dialog returns to selected calendar');
deny(fn()=>$ownWorkspace->page(true,array_replace($ownFilters,['occurrence'=>'999999999'])),'unrelated occurrence cannot open in own session');
foreach(['my_sessions','sessions','calendar'] as $view){
    $html=$ownWorkspace->render($view==='my_sessions',$ownMonth,$view);
    ck(str_contains($html,'&amp;from_calendar='.$ownMonth.'&amp;from_view='.$view.'"'),'month origin on '.$view);
    $target=SessionWorkspace::calendarReturn(['from_calendar'=>$ownMonth,'from_view'=>$view]);
    ck($target==='?page='.$view.'&month='.$ownMonth.($view==='calendar'?'&advisor_filter=0':''),'return to month on '.$view);
}
ck(SessionWorkspace::calendarReturn(['from_calendar'=>'2027-02-29'])===null&&SessionWorkspace::calendarReturn(['from_calendar'=>'2027-02','advisor_filter'=>'3&x=1'])===null,'calendar return rejects invalid date and unrelated parameters');
$adminWorkspace=new SessionWorkspace($s);
$adminOccurrence=$adminWorkspace->events(true)[0]['occurrence_id'];
$ownLink='?page=sessions&amp;edit='.$id.'&amp;occurrence='.$adminOccurrence.'&amp;from_view=my_sessions';
ck(str_contains($adminWorkspace->render(true),$ownLink)&&!str_contains($adminWorkspace->render(false),$ownLink),'administrator personal list preserves origin independently of full list');
foreach([['occurrence'=>(string)$adminOccurrence],[]] as $selection){
    $dialog=$adminWorkspace->page(false,['edit'=>(string)$id,'from_view'=>'my_sessions']+$selection);
    ck(str_contains($dialog,'href="?page=my_sessions" aria-label="Schließen"')&&str_contains($dialog,'href="?page=my_sessions">Abbrechen</a>'),'personal list return for both close and cancel');
    ck(str_contains($dialog,'<h2>Meine Sprechstunden</h2>'),'personal dialog keeps own list behind it');
}
ck(SessionWorkspace::personalSaveReturn(['from_view'=>'my_sessions'],$a,$a)==='?page=my_sessions'&&
   SessionWorkspace::personalSaveReturn(['from_view'=>'my_sessions'],$a,$b)==='?page=sessions'&&
   SessionWorkspace::personalSaveReturn(['from_view'=>'my_sessions','from_calendar'=>$ownMonth],$a,$a)===null&&
   SessionWorkspace::personalSaveReturn([],$a,$a)===null,'personal save shows reassigned host in full list and respects calendar origin');
ck(SessionWorkspace::calendarReturn(['from_view'=>'my_sessions&edit=9'])===null,'list origin rejects appended parameters');
$preview=fn($id,$host,$landing,$from,$until,$repeat,$start,$end)=>$plans->previewConflicts($id,$type,$landing,$host,$from,$until,$repeat,$start,$end);
$attemptsBefore=(int)$s->one('SELECT COUNT(*) n FROM open_session_plans WHERE organization_id=?',[$org])['n'];
ck($preview(0,$a,$page,$date,$next,'weekly','11:00','12:00')===[$date=>'Berater belegt · Sprechstunde',$next=>'Landingpage belegt'],'series preflight distinguishes host and landingpage conflict');
ck($preview($id,$a,$page,$date,$date,'once','11:00','12:00')===[$date=>null],'editing excludes only its own plan');
ck($preview(0,$b,$page2,$date,$date,'once','11:00','12:00')===[$date=>null],'different advisor and page remain locally free');
deny(fn()=>(new OpenSessionPlans($make($b)))->previewConflicts(0,$type,$page,$a,$date,$date,'once','11:00','12:00'),'non-admin preflight denied');
deny(fn()=>$preview(0,$a,2147483647,$date,$date,'once','11:00','12:00'),'invalid landing scope denied');
deny(fn()=>$preview(0,$a,$page,$date,$date,'once','12:00','11:00'),'preflight rejects invalid time interval');
$slotStart=$s->local($date.'T13:00');
$s->run("INSERT INTO consultation_slots(organization_id,type_id,advisor_id,starts_at,ends_at,status) VALUES(?,?,?,?,?,'booked')",[$org,$type,$a,PortalStore::utc($slotStart),PortalStore::utc($slotStart->modify('+30 minutes'))]);$previewSlot=$s->id();
$s->run('INSERT INTO slot_buffers(slot_id,minutes) VALUES(?,?)',[$previewSlot,15]);
$rejectSlot('13:30','14:00','direct slot creation respects trailing buffer');
ck($preview(0,$a,$page2,$date,$date,'once','13:30','13:45')===[$date=>'Berater belegt · Beratungstermin'],'preview detects individual booking buffer');
deny(fn()=>$plans->save(0,$type,$page2,array_replace($f,['start'=>'13:30','end'=>'13:45']),'planned'),'save rejects same individual booking buffer');
ck($preview(0,$a,$page2,$date,$date,'once','13:45','14:00')===[$date=>null],'half-open interval permits exact buffer boundary');
$s->run("UPDATE consultation_slots SET status='cancelled' WHERE organization_id=? AND id=?",[$org,$previewSlot]);
ck($preview(0,$a,$page2,$date,$date,'once','13:30','13:45')===[$date=>null],'cancelled booking releases preflight conflict');
$s->run('DELETE FROM slot_buffers WHERE slot_id=?',[$previewSlot]);$s->run('DELETE FROM consultation_slots WHERE organization_id=? AND id=?',[$org,$previewSlot]);
ck((int)$s->one('SELECT COUNT(*) n FROM open_session_plans WHERE organization_id=?',[$org])['n']===$attemptsBefore,'local preflight and rejected save do not create plans');

$base=['title'=>'Independent landing','intro'=>'CI','privacy'=>'https://example.invalid/privacy','imprint'=>'https://example.invalid/imprint','sections'=>['appointment']];
$s->saveLanding($type,$base,true,$page);$guest->publicPageId=$page;
ck($guest->publicLanding($type)['open']['first']===$date,'public page resolves next planned occurrence');
$calendarStamp=static function()use($guest,$type,$page):string {
    $landing=$guest->publicLanding($type);
    $event=OpenConsultation::event($guest,$landing);
    $stamp=OpenConsultation::calendarStamp($landing,$event);
    ck(str_contains(OpenConsultation::panel($guest,$landing,false,$page),'?open_calendar='.$page.'&amp;appointment_stamp='.$stamp),'calendar download targets the visible occurrence');
    return $stamp;
};
$firstStamp=$calendarStamp();
$sequence=static fn()=>$guest->publicLanding($type)['open']['calendar_sequence'];
ck($sequence()===0,'initial calendar sequence');
// A rejected transfer must exercise the session conflict, not missing working hours.
$transferHours=$s->addHours($a,1,'10:00','17:00');
ck($s->withinWorkingHours($a,$s->local($date.'T11:10'),$s->local($date.'T11:40'))&&
   $s->availability($a,$s->local($date.'T12:00'),$s->local($date.'T12:30')),
   'target works through the session and is free at its exact end');
$transferSlot=SprechstundenManager\Slots::create($db,$org,$type,$b,$s->local($date.'T11:10'),$s->local($date.'T11:40'));
deny(fn()=>$s->transfer($transferSlot,$a),'advisor transfer into open consultation denied');
ck((int)$s->one('SELECT advisor_id FROM consultation_slots WHERE id=?',[$transferSlot])['advisor_id']===$b,'rejected transfer preserves advisor');
$s->run('DELETE FROM consultation_slots WHERE id=?',[$transferSlot]);
// An imported open slot may overlap a planned session even though new slots cannot.
$s->run("INSERT INTO contacts(organization_id,email,display_name) VALUES(?,?,'Import CI')",[$org,'import-ci@example.invalid']);
$importContact=$s->id();
// Edit a confirmed booking with a 15 minute buffer and a reminder. Both
// the preview and the final write must exclude even buffer-only conflicts.
$s->run("INSERT INTO consultation_slots(organization_id,type_id,advisor_id,starts_at,ends_at,status) VALUES(?,?,?,?,?,'booked')",
    [$org,$type,$a,PortalStore::utc($s->local($date.'T14:00')),PortalStore::utc($s->local($date.'T14:30'))]);
$moveSlot=$s->id();
$s->run('INSERT INTO slot_buffers(slot_id,minutes) VALUES(?,15)',[$moveSlot]);
$s->run('INSERT INTO bookings(slot_id,contact_id) VALUES(?,?)',[$moveSlot,$importContact]);
$moveBooking=$s->id();
$s->run('INSERT INTO booking_details(booking_id,reminder_minutes,advisor_reminder) VALUES(?,30,1)',[$moveBooking]);
$snapshotMove=fn()=>$s->one('SELECT sl.*,d.reminder_minutes,d.advisor_reminder,(SELECT COUNT(*) FROM slot_revisions WHERE slot_id=sl.id) revisions FROM consultation_slots sl JOIN bookings b ON b.slot_id=sl.id JOIN booking_details d ON d.booking_id=b.id WHERE sl.id=?',[$moveSlot]);
$beforeMove=$snapshotMove();
$available=$s->bookingAvailability($type,$a,$date,null,$importContact,$moveSlot);
ck($available['available']&&$available['duration']===30&&$available['buffer']===15&&
   in_array('10:15',$available['times'],true)&&in_array('12:00',$available['times'],true)&&in_array('14:00',$available['times'],true),
   'preview allows both exact boundaries and excludes the booking itself from occupancy');
foreach(['10:30','10:45','11:00','11:15','11:45'] as $blockedTime){
    ck(!in_array($blockedTime,$available['times'],true),'preview excludes conflict '.$blockedTime);
    deny(fn()=>$s->updateBooking($moveSlot,$a,$date.'T'.$blockedTime,60),'edit rejects conflicting appointment '.$blockedTime);
    deny(fn()=>$s->reschedule($moveSlot,$date.'T'.$blockedTime),'calendar rejects conflicting appointment '.$blockedTime);
    ck(!$db->inTransaction()&&$beforeMove===$snapshotMove(),'rejection rolls back revision, time, advisor and reminder '.$blockedTime);
}
// One additional second makes the previously valid 10:15 start conflict
// with the session at 11:00 once the full buffer is included.
$s->run('UPDATE consultation_slots SET ends_at=DATE_ADD(ends_at,INTERVAL 1 SECOND) WHERE id=?',[$moveSlot]);
$precise=$s->bookingAvailability($type,$a,$date,null,$importContact,$moveSlot);
ck($precise['duration_label']==='30 Min. 1 Sek.'&&!in_array('10:15',$precise['times'],true)&&
    in_array('10:00',$precise['times'],true)&&in_array('12:00',$precise['times'],true),'preview preserves imported seconds at buffer boundary');
$beforeMove=$snapshotMove();
deny(fn()=>$s->updateBooking($moveSlot,$a,$date.'T10:15',60),'save rejects one second overlap');
ck($snapshotMove()===$beforeMove,'rejected one second overlap leaves imported duration and reminder intact');
// The minute-only editor must not move imported records on a reminder edit.
$s->run('UPDATE consultation_slots SET starts_at=DATE_ADD(starts_at,INTERVAL 37 SECOND),ends_at=DATE_ADD(ends_at,INTERVAL 37 SECOND) WHERE id=?',[$moveSlot]);
$exactBefore=$snapshotMove();
$reminderJobs=fn()=>$s->rows("SELECT kind,due_at,generation FROM delivery_jobs WHERE organization_id=? AND booking_id=? ORDER BY CAST(kind AS CHAR)",[$org,$moveBooking]);
$s->updateBooking($moveSlot,$a,$date.'T14:00',60);
$exactAfter=$snapshotMove();
ck($exactAfter['starts_at']===$exactBefore['starts_at']&&$exactAfter['ends_at']===$exactBefore['ends_at']&&
   $exactAfter['revisions']===$exactBefore['revisions']&&(int)$exactAfter['reminder_minutes']===60,'minute-only reminder edit preserves exact start, end and revision history');
$jobs=$reminderJobs();
$due=PortalStore::utc(PortalStore::fromUtc($exactBefore['starts_at'])->modify('-60 minutes'));
ck(array_column($jobs,'kind')===['advisor_reminder','reminder']&&array_column($jobs,'due_at')===[$due,$due],'both reminders follow the exact start without reschedule mail');
$s->updateBooking($moveSlot,$a,$date.'T14:00',60);
deny(fn()=>$s->reschedule($moveSlot,$date.'T14:00'),'calendar rejects an unchanged displayed minute');
ck($reminderJobs()===$jobs&&$snapshotMove()===$exactAfter,'repeated save schedules no extra deliveries or revisions');
// A module pause must never resurrect superseded reminders. Keep other
// transactional mail independent and avoid creating jobs for new recipients.
$s->transaction(fn()=>\SprechstundenManager\DeliveryQueue::enqueue($s,$moveBooking,'confirmation',gmdate('Y-m-d H:i:s')));
$pendingKinds=fn()=>array_column($s->rows("SELECT kind,due_at FROM delivery_jobs WHERE organization_id=? AND booking_id=? AND state='pending' ORDER BY CAST(kind AS CHAR)",[$org,$moveBooking]),'due_at','kind');
$confirmationDue=$pendingKinds()['confirmation'];
$s->setModule('reminders',false);
$s->updateBooking($moveSlot,$a,$date.'T14:00',15);
$updatedDue=PortalStore::utc(PortalStore::fromUtc($exactBefore['starts_at'])->modify('-15 minutes'));
ck(!$s->enabled('reminders')&&$pendingKinds()===['advisor_reminder'=>$updatedDue,'confirmation'=>$confirmationDue,'reminder'=>$updatedDue],'paused module updates existing reminder schedules only');
$s->setModule('reminders',true);
ck($pendingKinds()['reminder']===$updatedDue,'resume cannot restore previous reminder time');
$s->setModule('reminders',false);
$s->updateBooking($moveSlot,$a,$date.'T14:00',0);
$s->setModule('reminders',true);
ck($pendingKinds()===['confirmation'=>$confirmationDue],'reminders disabled during pause remain cancelled on resume');
$s->setModule('reminders',false);
$s->updateBooking($moveSlot,$a,$date.'T14:00',20);
$restoredDue=PortalStore::utc(PortalStore::fromUtc($exactBefore['starts_at'])->modify('-20 minutes'));
ck($pendingKinds()===['advisor_reminder'=>$restoredDue,'confirmation'=>$confirmationDue,'reminder'=>$restoredDue],'explicit change restores both existing jobs with the new due time');
deny(fn()=>(new \SprechstundenManager\DeliveryQueue($s))->process(),'mail cannot run while paused');
$s->setModule('reminders',true);
ck($pendingKinds()['reminder']===$restoredDue&&$pendingKinds()['advisor_reminder']===$restoredDue,'both reactivated jobs use the final choice');
$s->setModule('reminders',false);
$s->updateBooking($moveSlot,$a,$date.'T14:00',0);
$s->updateBooking($moveSlot,$a,$date.'T14:00',20);
ck($pendingKinds()['advisor_reminder']===$restoredDue&&count($reminderJobs())===3,'off and back on within one pause do not duplicate jobs');
$s->run("DELETE FROM delivery_jobs WHERE booking_id=? AND kind='advisor_reminder'",[$moveBooking]);
$s->updateBooking($moveSlot,$a,$date.'T14:00',10);
ck(array_keys($pendingKinds())===['confirmation','reminder'],'pause cannot introduce a new recipient');
$s->setModule('reminders',true);
$s->updateBooking($moveSlot,$a,$date.'T14:00',25);
ck(count($pendingKinds())===3,'active reminder change restores both jobs');
$s->setModule('reminders',false);
$newUtc=PortalStore::utc($s->local($date.'T15:00'));
$s->run("UPDATE consultation_slots SET starts_at=?,ends_at=DATE_ADD(?,INTERVAL 30 MINUTE) WHERE id=?",[$newUtc,$newUtc,$moveSlot]);
$s->transaction(fn()=>\SprechstundenManager\DeliveryQueue::changed($s,$moveBooking,$newUtc));
$shiftedDue=PortalStore::utc($s->local($date.'T14:35'));
ck($pendingKinds()===['advisor_reminder'=>$shiftedDue,'reminder'=>$shiftedDue],'paused move recalculates both due times and suppresses outdated confirmation');
$s->setModule('reminders',true);
$s->transaction(fn()=>\SprechstundenManager\DeliveryQueue::cancelled($s,$moveBooking));
ck(array_keys($pendingKinds())===['cancellation'],'cancellation suppresses confirmation and both reminder recipients');
$s->run('DELETE FROM delivery_jobs WHERE organization_id=? AND booking_id=?',[$org,$moveBooking]);
$s->run('DELETE FROM booking_details WHERE booking_id=?',[$moveBooking]);
$s->run('DELETE FROM bookings WHERE id=?',[$moveBooking]);
$s->run('DELETE FROM slot_buffers WHERE slot_id=?',[$moveSlot]);
$s->run('DELETE FROM consultation_slots WHERE id=?',[$moveSlot]);
$s->removeHours($transferHours);
$s->run("INSERT INTO consultation_slots(organization_id,type_id,advisor_id,starts_at,ends_at) VALUES(?,?,?,?,?)",[$org,$type,$a,PortalStore::utc($s->local($date.'T11:10')),PortalStore::utc($s->local($date.'T11:40'))]);
$importSlot=$s->id();
$blockedImport=false;
try{SprechstundenManager\Bookings::create($db,$org,$importSlot,$importContact);}
catch(RuntimeException $e){$blockedImport=$e->getMessage()==='Slot unavailable';}
ck($blockedImport&&!$db->inTransaction()&&!$s->one('SELECT id FROM bookings WHERE slot_id=?',[$importSlot])&&$s->one('SELECT status FROM consultation_slots WHERE id=?',[$importSlot])['status']==='open','legacy booking rejects imported slot during open session without mutation');
$s->run('DELETE FROM consultation_slots WHERE id=?',[$importSlot]);
$s->run('DELETE FROM contacts WHERE id=?',[$importContact]);
// A raw import can predate conflict guards. Preserve it, identify it and
// never advertise that occurrence as available to visitors.
$legacyId=(int)$s->one('SELECT id FROM open_session_occurrences WHERE plan_id=?',[$id])['id'];
$s->run("INSERT INTO calendar_blocks(organization_id,advisor_id,starts_at,ends_at,kind,label) VALUES(?,?,?,?,'absence','CI imported absence')",[$org,$a,PortalStore::utc($s->local($date.'T10:30')),PortalStore::utc($s->local($date.'T11:30'))]);$legacyBlock=$s->id();
$blocked=array_values(array_filter((new SessionWorkspace($s))->events(),fn($e)=>$e['occurrence_id']===$legacyId))[0];
ck($blocked['status']==='Geplant'&&$blocked['display_status']==='Terminkonflikt'&&!$blocked['host_available']&&!$blocked['published'],'existing conflict explicit without rewriting planning state');
ck($guest->publicLanding($type)['open']['first']===$next,'public page skips conflicting legacy occurrence');
ck($calendarStamp()!==$firstStamp,'calendar link after public page skips conflicting legacy occurrence');
ck(str_contains($c->page('sessions','',false,['edit'=>(string)$id,'occurrence'=>(string)$legacyId]),'Die öffentliche Teilnahme ist bis dahin gesperrt'),'conflicting event retains actionable editor');
$s->run('DELETE FROM calendar_blocks WHERE id=? AND organization_id=?',[$legacyBlock,$org]);
ck($guest->publicLanding($type)['open']['first']===$date,'removing imported conflict restores availability immediately');
ck($calendarStamp()===$firstStamp,'calendar link after removing imported conflict restores availability immediately');
ck((int)$s->one('SELECT id FROM open_session_occurrences WHERE plan_id=?',[$id])['id']===$legacyId,'conflict readiness never rewrites the occurrence');

ck($plans->find($id)['status']==='planned','publishing content does not change planning status');
$c->act('landing_unpublish',['id'=>(string)$page,'landing_revision'=>PortalStore::landingRevision($s->landingRecord($page))]);
ck(count((new SessionWorkspace($s))->events())===2,'unpublishing never deletes plan');
deny(fn()=>$c->act('landing_delete',['id'=>(string)$page,'landing_revision'=>PortalStore::landingRevision($s->landingRecord($page))]),'linked page deletion protected');
$s->saveLanding($type,$base,true,$page);
$occ=$s->one('SELECT id FROM open_session_occurrences WHERE plan_id=?',[$id])['id'];
$planEditor=new SessionWorkspace($s);
$planInput=['edit'=>(string)$id];
$stamp=static function(string $html):string{
    if(!preg_match('/name="plan_revision" value="([a-f0-9]{64})"/',$html,$matches))throw new RuntimeException('Missing planning revision');
    return $matches[1];
};
$priorStamp=$stamp($planEditor->page(false,$planInput));
$eventStamp=static function()use($planEditor,$id,$occ,$s):string{
    foreach($planEditor->events() as $row)if($row['id']===$id&&$row['occurrence_id']===(int)$occ){
        $buttons=SessionWorkspace::actions($row,$s);
        if(substr_count($buttons,'name="occurrence_revision" value="'.$row['occurrence_revision'].'"')!==2)throw new RuntimeException('Missing row action revisions');
        return $row['occurrence_revision'];
    }
    throw new RuntimeException('Missing event');
};
$oldOccurrence=$eventStamp();
ck($priorStamp===$stamp($planEditor->page(false,$planInput+['occurrence'=>(string)$occ])),'single and series editors share a consistent baseline');
$plans->save($id,$type,$page,array_replace($f,['start'=>'10:00','end'=>'11:00']),'planned',[],$priorStamp);
$oldFields=['id'=>(string)$id,'type'=>(string)$type,'landing_id'=>(string)$page,'status'=>'planned','occurrence'=>(string)$occ,'date'=>$date,'start'=>'11:00','end'=>'12:00','plan_revision'=>$priorStamp];
foreach($f as $key=>$value)$oldFields['open_'.$key]=$value;
$oldFields['occurrence_revision']=$oldOccurrence;
foreach(['session_save','session_move','session_edit_occurrence','session_cancel','session_delete','session_cancel_occurrence','session_occurrence_delete'] as $action){
    try{$c->act($action,$oldFields);throw new RuntimeException('Stale plan edit accepted');}
    catch(InvalidArgumentException $e){ck(str_contains($e->getMessage(),'inzwischen geändert'),'stale '.$action.' rejected before write');}
}
ck($stamp($planEditor->page(false,$planInput+['session_draft'=>$oldFields]))===$priorStamp,'validation redisplay cannot silently refresh outdated plan');
ck($stamp($planEditor->page(false,$planInput))!==$priorStamp,'reopening loads current schedule revision');
ck($s->one('SELECT id FROM open_session_occurrences WHERE plan_id=?',[$id])['id']===$occ,'occurrence ID stable on time edit');
ck($sequence()===1,'calendar sequence advances when the plan start changes');
$plans->save($id,$type,$page,array_replace($f,['start'=>'10:00','end'=>'11:00']),'planned');
ck($sequence()===1,'unchanged time does not advance calendar sequence');
deny(fn()=>$plans->move($id,(int)$occ,$date,'10:00','11:00'),'identical move does not create a calendar revision');
// A previously free draft must be checked again before it becomes public.
$originalGraph=$s->graph;
$draftFields=array_replace($f,['start'=>'10:00','end'=>'11:00']);
$guid='00000000-0000-0000-0000-000000000123';
$checks=0;
$calendarStub=static function(string $mode)use($a,$guid,$first,&$checks){
    $mail='plan-ci-admin@example.invalid';
    return new \SprechstundenManager\GraphAvailability(['tenant_id'=>$guid,'client_id'=>$guid,'client_secret'=>'test-only','mailboxes'=>[$a=>$mail]],
        static function(string $url)use($mail,$mode,$first,&$checks){
            if(str_contains($url,'/token'))return ['access_token'=>'mock-access-token'];
            if(!str_ends_with($url,'/getSchedule'))throw new RuntimeException('Unexpected provider call');
            ++$checks;
            if($mode==='offline')throw new RuntimeException('Simulated outage');
            $moment=static fn(int $minute)=>['dateTime'=>$first->setTime(10,$minute)->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s'),'timeZone'=>'UTC'];
            return ['value'=>[['scheduleId'=>$mail,'scheduleItems'=>[['start'=>$moment(15),'end'=>$moment(45),'status'=>$mode]]]]];
        });
};
$s->run("UPDATE open_session_plans SET status='draft' WHERE id=?",[$id]);
try{
    foreach(['busy','offline'] as $reason){
        $s->graph=$calendarStub($reason);$blocked=false;
        try{$plans->editOccurrence($id,(int)$occ,$type,$page,$draftFields,'planned',[]);}
        catch(InvalidArgumentException $e){$blocked=str_contains($e->getMessage(),'Outlook');}
        $stored=$s->one('SELECT plan_id,calendar_sequence FROM open_session_occurrences WHERE id=?',[$occ]);
        ck($blocked&&$plans->find($id)['status']==='draft'&&(int)$stored['plan_id']===(int)$id&&(int)$stored['calendar_sequence']===1,'unchanged draft activation blocked, no changes: '.$reason);
    }
    ck($checks===2,'both draft activation attempts reached Outlook');
}finally{
    $s->graph=$originalGraph;
    $s->run("UPDATE open_session_plans SET status='planned' WHERE id=?",[$id]);
}
// A single, reused provider object must not carry a free preview into a write.
$withoutRevision=$oldFields;unset($withoutRevision['plan_revision']);
deny(fn()=>$c->act('session_move',$withoutRevision),'unversioned move cannot bypass concurrency protection');
$moveChecks=0;
$entry=['readonly_enabled'=>true,'tenant_id'=>$guid,'client_id'=>$guid,'client_secret'=>'test-only','mailboxes'=>[$a=>'move@example.invalid']];
foreach([$entry,['connections'=>[$entry]]] as $settings){
    $moveChecks=0;
    $s->graph=new \SprechstundenManager\GraphAvailability($settings,static function(string $url)use($first,&$moveChecks){
        if(str_contains($url,'/token'))return ['access_token'=>'mock-token'];
        ++$moveChecks;
        $at=static fn(int $m)=>['dateTime'=>$first->setTime(9,$m)->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s'),'timeZone'=>'UTC'];
        return ['value'=>[['scheduleId'=>'move@example.invalid','scheduleItems'=>$moveChecks===1?[]:[['status'=>'busy','start'=>$at(20),'end'=>$at(40)]]]]];
    });
    try{
        ck($s->graph->free($a,$first->setTime(9,0),$first->setTime(10,0)),'initial Outlook preview is free');
        $moveFields=array_replace($oldFields,['plan_revision'=>$plans->revision($plans->find($id)),'start'=>'09:00','end'=>'10:00']);
        $busy=false;
        try{$c->act('session_move',$moveFields);}
        catch(InvalidArgumentException $error){$busy=str_contains($error->getMessage(),'Outlook');}
        ck($busy&&$moveChecks===2&&$sequence()===1,'move refreshes preview and rejects intervening Outlook booking');
    }finally{$s->graph=$originalGraph;}
}
$beforeGraph=$plans->find($id)['config_json'];
$graphConfig=array_replace(json_decode($beforeGraph,true),['meeting_mode'=>'graph','link'=>'']);
$s->run('UPDATE open_session_plans SET config_json=? WHERE id=?',[json_encode($graphConfig),$id]);
try{
    $blockedGraph=false;
    try{$plans->move($id,(int)$occ,$date,'09:00','10:00');}
    catch(InvalidArgumentException $error){$blockedGraph=str_contains($error->getMessage(),'Microsoft Graph');}
    ck($blockedGraph,'moving an automatic Teams meeting requires its advisor mapping');
}finally{$s->run('UPDATE open_session_plans SET config_json=? WHERE id=?',[$beforeGraph,$id]);}
ck($sequence()===1,'rejected moves do not change calendar sequence');
$plans->move($id,(int)$occ,$date,'09:00','10:00');
ck($guest->publicLanding($type)['open']['start']==='09:00','public page uses moved individual occurrence time');
ck($sequence()===2,'individual move advances calendar sequence again');
// Two moves can restore every displayed value. Never revive a stale confirmation.
$beforeRoundTrip=$eventStamp();
$priorPlanVersion=$plans->revision($plans->find($id));
$plans->move($id,(int)$occ,$date,'10:00','11:00',$priorPlanVersion);
$plans->move($id,(int)$occ,$date,'09:00','10:00',$plans->revision($plans->find($id)));
ck($sequence()===4&&$beforeRoundTrip!==$eventStamp(),'calendar sequence invalidates restored occurrence time');
foreach(['cancel_occurrence','delete_occurrence'] as $operation)
    deny(fn()=>$plans->remove($id,$operation,(int)$occ,$beforeRoundTrip),'stale '.$operation.' after round trip');
deny(fn()=>$plans->remove($id,'cancel',0,$priorPlanVersion),'stale series cancellation after round trip');
ck($sequence()===4,'rejected stale operations preserve restored event');
ck($calendarStamp()!==$firstStamp,'calendar link after public page uses moved individual occurrence time');
ck(str_contains($c->page('sessions','',false,['edit'=>(string)$id,'occurrence'=>(string)$occ]),'Einzeltermin speichern'),'calendar opens individual editor');
$c->act('session_cancel_occurrence',['id'=>(string)$id,'occurrence'=>(string)$occ,'occurrence_revision'=>$eventStamp()]);
ck($guest->publicLanding($type)['open']['first']===$next,'cancelled occurrence not publicly rendered');
ck(!OpenConsultation::reserved($s,$a,$s->local($date.'T09:00'),$s->local($date.'T10:00')),'cancellation releases reservation');
$plans->remove($id,'delete');
ck(!$s->one('SELECT id FROM open_session_occurrences WHERE plan_id=?',[$id]),'deleting future plan cascades only its occurrences');
ck(count((new SessionWorkspace($s))->events())===1,'other plan unaffected');
ck(!str_contains($c->page('sessions'),'session-month-grid'),'list and calendar distinct');
ck(str_contains($c->page('calendar'),'Kalender'),'calendar route');
$topic=$s->transaction(function()use($s){$s->run('INSERT INTO consultation_topics(organization_id,name,active) VALUES(?,?,1)',[$s->org,'CI custom topic']);return $s->id();});
$seriesFields=array_replace($f,['start'=>'14:00','end'=>'15:00','repeat'=>'weekly','last'=>$next]);
$id3=$plans->save(0,$type,$page,$seriesFields,'draft',[(string)$topic]);
$firstInSeries=(int)$s->one('SELECT id FROM open_session_occurrences WHERE plan_id=? ORDER BY starts_at LIMIT 1',[$id3])['id'];
ck($plans->previewConflicts($id3,$type,$page,$a,$date,$date,'once','14:00','15:00',$firstInSeries)===[$date=>null],'single preview excludes current event');
ck($plans->previewConflicts($id3,$type,$page,$a,$next,$next,'once','14:00','15:00',$firstInSeries)===[$next=>'Berater belegt · Sprechstunde'],'single preview retains sibling advisor conflicts');
ck($plans->previewConflicts($id3,$type,$page,$b,$next,$next,'once','14:00','15:00',$firstInSeries)===[$next=>'Landingpage belegt'],'changing host still checks page collision');
deny(fn()=>$plans->previewConflicts($id,$type,$page,$a,$date,$date,'once','14:00','15:00',$firstInSeries),'cannot exclude another plan occurrence');
$requests=[];$busySecond=true;
$bindCalendar=static function(string $mail)use($a,$guid,$first,&$requests,&$busySecond){
    return new \SprechstundenManager\GraphAvailability(['tenant_id'=>$guid,'client_id'=>$guid,'client_secret'=>'test-only','mailboxes'=>[$a=>$mail]],
        static function(string $url,array $headers,string $payload)use($mail,$first,&$requests,&$busySecond){
            if(str_contains($url,'/token'))return ['access_token'=>'mock-access-token'];
            $request=json_decode($payload,true,16,JSON_THROW_ON_ERROR);
            $requests[]=$request['schedules'];
            $moment=static fn(int $minute)=>['dateTime'=>$first->modify('+7 days')->setTime(14,$minute)->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s'),'timeZone'=>'UTC'];
            return ['value'=>[['scheduleId'=>$mail,'scheduleItems'=>$busySecond?[['start'=>$moment(15),'end'=>$moment(45),'status'=>'busy']]:[]]]];
        });
};
try{
    $s->graph=$bindCalendar('first@example.invalid');
    $conflict='';
    try{$plans->save($id3,$type,$page,$seriesFields,'planned',[(string)$topic]);}
    catch(InvalidArgumentException $error){$conflict=$error->getMessage();}
    ck(str_contains($conflict,$first->modify('+7 days')->format('d.m.Y').' 14:00')&&$plans->find($id3)['status']==='draft','second weekly Outlook conflict blocks entire series');
    ck($requests===[['first@example.invalid']],'one schedule request covers two weekly dates');
    $busySecond=false;
    $s->graph=$bindCalendar('second@example.invalid');
    $plans->save($id3,$type,$page,$seriesFields,'planned',[(string)$topic]);
    ck($requests===[['first@example.invalid'],['second@example.invalid']]&&$plans->find($id3)['status']==='planned','rebound advisor uses fresh mailbox for series activation');
    $busySecond=true;
    deny(fn()=>$plans->save($id3,$type,$page,$seriesFields,'planned',[(string)$topic]),'rechecking the same series never reuses the previous available schedule');
    ck(count($requests)===3,'new transaction refreshes availability');
}finally{$s->graph=$originalGraph;}
$s->run('UPDATE consultation_topics SET active=0 WHERE id=?',[$topic]);
deny(fn()=>(new OpenSessionPlans($make($b)))->topicChoices($id3),'other advisor cannot inspect archived plan topics');
ck(str_contains($c->page('sessions','',false,['edit'=>(string)$id3]),'name="topics[]" value="'.$topic.'" checked'),'archived topic remains checked on series');
$plans->save($id3,$type,$page,$seriesFields,'planned',[(string)$topic]);
ck((int)$s->one('SELECT topic_id FROM open_session_topics WHERE plan_id=?',[$id3])['topic_id']===$topic,'series edit retains archived topic');
$occ3=(int)$s->one('SELECT id FROM open_session_occurrences WHERE plan_id=? ORDER BY local_date LIMIT 1',[$id3])['id'];
$plans->remove($id3,'cancel_occurrence',$occ3);
deny(fn()=>$plans->save($id3,$type,$page,array_replace($f,['start'=>'14:00','end'=>'15:00','repeat'=>'weekly','last'=>$next]),'planned'),'series edit cannot recreate cancelled occurrence');
// A future occurrence is an independent editable object even after another occurrence was cancelled.
$future=(int)$s->one('SELECT id FROM open_session_occurrences WHERE plan_id=? AND cancelled=0',[$id3])['id'];
$change=['first'=>$next,'start'=>'15:00','end'=>'16:00','host'=>(string)$b,'format'=>'onsite','place'=>'CI test location','link'=>''];
deny(fn()=>$plans->editOccurrence($id3,$future,$other,$page,$change,'planned',[99999999]),'invalid topic rolls back complete occurrence edit');
ck((int)$s->one('SELECT plan_id FROM open_session_occurrences WHERE id=?',[$future])['plan_id']===$id3,'failed edit preserves original series');
$new=$plans->editOccurrence($id3,$future,$other,$page,$change,'planned',[(string)$topic]);
ck($new!==$id3&&(int)$s->one('SELECT plan_id FROM open_session_occurrences WHERE id=?',[$future])['plan_id']===$new,'individual edit preserves stable occurrence ID');
ck((int)$plans->find($new)['type_id']===$other&&(int)$plans->find($new)['advisor_id']===$b,'type and host changed independently');
ck(OpenSessionPlans::config($plans->find($new))['place']==='CI test location','individual format and place saved');
ck((int)$s->one('SELECT topic_id FROM open_session_topics WHERE plan_id=?',[$new])['topic_id']===$topic,'individual topic association saved');
$s->run('UPDATE consultation_topics SET active=0 WHERE id=?',[$topic]);
ck(!str_contains($c->page('sessions','',false,['edit'=>'new']),'CI custom topic'),'archived topic hidden for new sessions');
ck(str_contains($c->page('sessions','',false,['edit'=>(string)$new,'occurrence'=>(string)$future]),'CI custom topic (archiviert)'),'assigned archived topic visible when editing');
ck(!in_array($topic,array_map('intval',array_column($plans->topicChoices($id2),'id')),true),'other plan does not inherit archived topic');
deny(fn()=>$plans->save($id2,$type,$page,array_replace($f,['first'=>$next,'last'=>$next,'host'=>(string)$b]),'planned',[(string)$topic]),'no new archived assignment on other plan');
$plans->editOccurrence($new,$future,$other,$page,$change,'planned',[(string)$topic]);
ck((int)$s->one('SELECT topic_id FROM open_session_topics WHERE plan_id=?',[$new])['topic_id']===$topic,'editing preserves the linked archived topic');

ck((int)$s->one('SELECT cancelled FROM open_session_occurrences WHERE id=?',[$occ3])['cancelled']===1,'original cancelled occurrence unaffected');
ck($s->landingType($page)===$type,'same landing reused across types without rewriting form default');
$plans->remove($id2,'delete');
ck($guest->landingType($page,true)===$other&&$guest->publicLanding($other)['open']['type_id']===$other,'public page resolves reusable next appointment from another type');
$plans->remove($new,'delete');
$s->run("UPDATE open_session_plans SET status='planned' WHERE id=?",[$id3]);
$legacyView=explode('Verknüpfte Sprechstunden',$c->page('types','',false,['edit'=>(string)$type]),2)[1]??'';
ck(str_contains($legacyView,'Abgesagt')&&!str_contains($legacyView,'Geplant'),'type overview recognizes cancelled pre-fix series');
ck($plans->find($id3)['status']==='planned','view leaves historical plan untouched');
ck(!str_contains($c->page('sessions','',false,['edit'=>(string)$id3]),'Zukünftige Termine absagen'),'no cancellation action when no date remains');
$plans->remove($id3,'cancel');
deny(fn()=>$plans->save($id3,$type,$page,array_replace($f,['start'=>'14:00','end'=>'15:00','repeat'=>'weekly','last'=>$next]),'planned'),'cancelled series cannot be silently reactivated');
$plans->remove($id3,'delete');
$draftPlan=$plans->save(0,$type,$page,$f,'draft');
$draftPanel=explode('Einzeltermine',$c->page('sessions','',false,['edit'=>(string)$draftPlan]),2)[1]??'';
ck(str_contains($draftPanel,'Entwurf')&&str_contains($draftPanel,'Zukünftige Termine absagen'),'draft occurrence status and available cancellation');
$plans->remove($draftPlan,'delete');
// A fresh booking must survive an older bulk cancellation, even with the checkbox selected.
$seriesStart=$first->modify('+21 days')->format('Y-m-d');
$seriesEnd=$first->modify('+28 days')->format('Y-m-d');
$s->addHours($b,1,'08:00','17:00');
// Only the second week conflicts. The first slot must not survive rollback.
$blocking=$plans->save(0,$type,$page,array_replace($f,['host'=>(string)$b,'first'=>$seriesEnd,'last'=>$seriesEnd]),'planned');
$counts=static fn()=>array_map(static fn($table)=>(int)$s->one("SELECT COUNT(*) n FROM ".$table." WHERE organization_id=?",[$org])['n'],['session_series','consultation_slots']);
$initial=$counts();
foreach(['series','grid'] as $mode){
    $conflict='';
    try{
        if($mode==='series')$s->series($type,$b,$seriesStart.'T11:00',$seriesEnd,1);
        else $s->generateDay($type,$b,$seriesEnd,'10:30','12:30',false);
    }catch(InvalidArgumentException $problem){$conflict=$problem->getMessage();}
    ck(str_contains($conflict,$first->modify('+28 days')->format('d.m.Y'))&&str_contains($conflict,'11:00')&&$counts()===$initial,$mode.' identifies conflicting slot and rolls back earlier slots');
}
$plans->remove($blocking,'delete');
$draftFields=['type'=>(string)$other,'advisor'=>(string)$b,'start'=>$seriesStart.'T11:00','until'=>$seriesEnd,'weeks'=>'2','date'=>$seriesEnd,'from'=>'10:30','to'=>'12:30','skip'=>'1'];
foreach(['new','series','grid'] as $mode){
    $retry=$c->page('bookings','Konflikt',true,['edit'=>$mode,'slot_draft'=>$draftFields]);
    ck(str_contains($retry,'value="'.$other.'" selected')&&str_contains($retry,'value="'.$b.'" selected'),$mode.' retains type and advisor');
    foreach(match($mode){'new'=>['start'],'series'=>['start','until','weeks'],'grid'=>['date','from','to']} as $name)
        ck(str_contains($retry,'value="'.$draftFields[$name].'"'),$mode.' keeps '.$name);
    if($mode==='grid')ck(str_contains($retry,'name="skip" value="1" checked'),'skip conflict choice preserved');
}
$bulk=$s->series($type,$b,$seriesStart.'T10:00',$seriesEnd,1);
$seriesToken=static function()use($c):string{
    $html=$c->page('bookings','',false,['view'=>'series']);
    if(!preg_match('/name="series_revision" value="([a-f0-9]{64})"/',$html,$m))throw new RuntimeException('Missing series confirmation');
    return $m[1];
};
$before=$seriesToken();
$bulkSlot=(int)$s->one('SELECT MIN(slot_id) id FROM series_slots WHERE series_id=?',[$bulk])['id'];
$s->book($type,$bulkSlot,'series-confirm@example.invalid','CI Buchung',false);
$command=['id'=>(string)$bulk,'reason'=>'CI Storno','include_booked'=>'1','series_revision'=>$before];
deny(fn()=>$c->act('series_cancel',$command),'bulk cancellation rejects intervening booking');
[$free,$booked,$fresh]=$s->seriesSummary($bulk);
ck($free===1&&$booked===1&&$fresh!==$before&&$seriesToken()===$fresh,'both series slots survive obsolete confirmation');
$s->updateBooking($bulkSlot,$b,$seriesStart.'T10:00',47);
deny(fn()=>$c->act('series_cancel',array_replace($command,['series_revision'=>$fresh])),'changed booking reminder invalidates prior series confirmation');
$afterReminder=$seriesToken();
$s->run('INSERT INTO slot_buffers(slot_id,minutes) VALUES(?,7) ON DUPLICATE KEY UPDATE minutes=7',[$bulkSlot]);
deny(fn()=>$c->act('series_cancel',array_replace($command,['series_revision'=>$afterReminder])),'changed buffer invalidates prior series confirmation');
[$free,$booked,$fresh]=$s->seriesSummary($bulk);
ck($free===1&&$booked===1&&$fresh!==$afterReminder&&$fresh===$seriesToken(),'both slots preserved after stale reminder and buffer confirmations');
$c->act('series_cancel',array_replace($command,['series_revision'=>$fresh,'include_booked'=>'0']));
[$free,$booked]=$s->seriesSummary($bulk);
ck($free===0&&$booked===1,'fresh open-only cancellation retains booking');
deny(fn()=>$c->act('series_cancel',array_replace($command,['series_revision'=>$fresh])),'bulk cancellation rejects replay with changed checkbox');
$c->act('series_cancel',array_replace($command,['series_revision'=>$seriesToken()]));
ck($s->seriesSummary($bulk)[1]===0,'fresh explicit cancellation includes booked slot');
// Pending confirmations and transferred slots must not be silently cancelled.
$heldSeries=$s->series($type,$b,$seriesStart.'T12:00',$seriesEnd,1);
$heldSlot=(int)$s->one('SELECT MIN(slot_id) id FROM series_slots WHERE series_id=?',[$heldSeries])['id'];
$preHold=$s->seriesSummary($heldSeries)[2];
$s->run("INSERT INTO booking_requests(organization_id,page_id,type_id,slot_id,starts_at,email,display_name,privacy_url,verify_hash,verify_until)
 SELECT organization_id,?,type_id,id,starts_at,?,?,?, ?,DATE_ADD(UTC_TIMESTAMP(),INTERVAL 30 MINUTE) FROM consultation_slots WHERE id=?",[$page,'pending@example.invalid','Pending CI','https://example.invalid/privacy',hash('sha256','pending series '.$org),$heldSlot]);
$checkHoldViews=static function(bool $locked)use($c,$calendar,$heldSlot,$seriesStart,$b):void{
    $state=$locked?'reserved':'open';
    $list=$c->page('bookings');
    $row=explode('</tr>',explode('id="slot-'.$heldSlot.'"',$list,2)[1]??'',2)[0];
    ck(str_contains($row,'data-status="'.$state.'"')&&str_contains($row,'>Details</a>')&&str_contains($row,'>Bearbeiten</a>')!==$locked,'individual slot actions and status '.$state);
    foreach([$calendar->render($seriesStart,$b),$calendar->renderMonth(substr($seriesStart,0,7),$b)] as $view){
        $event=explode('</a>',explode('slot_edit='.$heldSlot.'"',$view,2)[1]??'',2)[0];
        ck(str_contains($event,'data-status="'.$state.'"'),'calendar reservation state '.$state);
    }
    $detail=$c->page('bookings','',false,['edit'=>(string)$heldSlot,'record'=>'edit']);
    ck(str_contains($detail,'Ablauf der Reservierung')===$locked&&str_contains($detail,'value="slot_cancel"')!==$locked,'reservation guards direct edit '.$state);
};
$checkHoldViews(true);
deny(fn()=>$s->cancelSeries($heldSeries,'Stale',true,$preHold),'new reservation invalidates stale series action');
deny(fn()=>$s->cancelSlot($heldSlot,'Stale'),'reservation blocks individual cancellation');
[$free,$booked,$revision,$held]=$s->seriesSummary($heldSeries);
ck([$free,$booked,$held]===[1,0,1]&&$seriesToken()===$revision,'pending verification separate from genuinely free slots');
ck($s->cancelSeries($heldSeries,'Only available',true,$revision)===1&&$s->seriesSummary($heldSeries)[3]===1,'pending slot survives confirmed bulk operation');
$s->run('UPDATE booking_requests SET verify_until=UTC_TIMESTAMP() WHERE organization_id=? AND slot_id=?',[$org,$heldSlot]);
ck($s->seriesSummary($heldSeries)[0]===1,'expiry releases slot');
$checkHoldViews(false);
$s->cancelSeries($heldSeries,'Expired',false,$s->seriesSummary($heldSeries)[2]);
$delegate=Users::create($db,$org,'series-delegate@example.invalid','CI-delegate-only-password-123!','advisor');
$s->addHours($delegate,1,'08:00','17:00');
$delegated=$s->series($type,$b,$seriesStart.'T15:00',$seriesEnd,1);
$oldOwner=$make($b);
$previous=$oldOwner->seriesSummary($delegated)[2];
$delegatedSlot=(int)$s->one('SELECT MIN(slot_id) id FROM series_slots WHERE series_id=?',[$delegated])['id'];
$s->transfer($delegatedSlot,$delegate);
deny(fn()=>$oldOwner->cancelSeries($delegated,'Old view',true,$previous),'transfer invalidates previous advisor view');
$s->transfer($delegatedSlot,$b);
deny(fn()=>$oldOwner->cancelSeries($delegated,'Old view',true,$previous),'return transfer must not restore stale series approval');
ck($oldOwner->seriesSummary($delegated)[0]===2,'both returned slots retained after stale cancellation');
$s->transfer($delegatedSlot,$delegate);
[$remaining,,$current]=$oldOwner->seriesSummary($delegated);
ck($remaining===1&&$s->seriesSummary($delegated)[0]===2,'advisor sees own remaining slot, admin sees complete series');
ck($oldOwner->cancelSeries($delegated,'Own only',true,$current)===1&&$s->seriesSummary($delegated)[0]===1,'advisor cancellation leaves reassigned slot intact');
$s->cancelSeries($delegated,'Cleanup',false,$s->seriesSummary($delegated)[2]);
// Test restart-safe migration of an existing document without altering historical records.
$cfg=OpenConsultation::validated($s,['enabled'=>'1']+$f);
$s->run('UPDATE landing_page_records SET draft_json=? WHERE id=?',[json_encode($base+['open'=>$cfg]),$page]);
OpenSessionPlans::migrateLegacy($db);OpenSessionPlans::migrateLegacy($db);
ck((int)$s->one('SELECT COUNT(*) n FROM open_session_plans WHERE page_id=?',[$page])['n']===1,'legacy conversion is idempotent');
ck(!isset(json_decode($s->landingRecord($page)['draft_json'],true)['open']),'legacy JSON stripped after conversion');
echo "Independent planning: $n checks PASS\n";
