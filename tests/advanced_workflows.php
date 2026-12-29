<?php
declare(strict_types=1);
require dirname(__DIR__).'/app/bootstrap.php';
require dirname(__DIR__).'/app/PortalController.php';
use SprechstundenManager\{PortalStore,PortalAuth,PortalDenied,PortalController,Users,ConsultationTypes,CalendarRules,CalendarWorkspace,DeliveryQueue,ReminderConsent};
$db=SprechstundenManager\database(['dsn'=>getenv('TEST_DSN'),'username'=>getenv('TEST_DB_USER'),'password'=>getenv('TEST_DB_PASSWORD')]);
if($db->query('SELECT DATABASE()')->fetchColumn()!=='sm_test')throw new RuntimeException('CI only');
$n=0;function ck(bool $b,string $label):void{global $n;if(!$b)throw new RuntimeException('FAIL '.$label);echo 'PASS '.(++$n).' '.$label.PHP_EOL;}
function denied(callable $f,string $label):void{try{$f();}catch(InvalidArgumentException|PortalDenied){ck(true,$label);return;}throw new RuntimeException('FAIL accepted '.$label);}
$org=(int)$db->query('SELECT id FROM organizations LIMIT 1')->fetchColumn();
$admin=(int)$db->query("SELECT id FROM users WHERE email='admin@example.invalid'")->fetchColumn();
$viewer=(int)$db->query("SELECT id FROM users WHERE email='portal-viewer@example.invalid'")->fetchColumn();
$advisor=Users::create($db,$org,'workflow-advisor@example.invalid','CI-only-password-123!','advisor');
$other=Users::create($db,$org,'workflow-other@example.invalid','CI-only-password-123!','advisor');
$make=fn($id)=>new PortalStore($db,$org,['id'=>$id,'organization_id'=>$org,'email'=>'test@example.invalid','roles'=>PortalAuth::roles($db,$id)]);
$s=$make($admin);$a=$make($advisor);$o=$make($other);$v=$make($viewer);$p=new PortalStore($db,$org);
$s->setModules(PortalStore::MODULES);
// Dashboard, table and confirmation must agree on inclusive local dates; keep timed absences precise.
$absenceStart=(new DateTimeImmutable('today',CalendarRules::timezone($s->organization()['timezone'])))->modify('+2 days');
$absenceLast=$absenceStart->modify('+2 days');$timedDay=$absenceLast->modify('+1 day');
$absenceId=$s->saveAbsence($advisor,'vacation','days',$absenceStart->format('Y-m-d'),$absenceLast->format('Y-m-d'),'00:00','00:00','CI date-only dashboard absence',0,$other);
$timedId=$s->saveAbsence($advisor,'other','time',$timedDay->format('Y-m-d'),$timedDay->format('Y-m-d'),'09:15','11:30','CI timed dashboard absence',0,null);
$myController=new PortalController($a);
$myDashboard=$myController->page('dashboard');
$inclusiveRange=$absenceStart->format('d.m.Y').' – '.$absenceLast->format('d.m.Y');
$timedRange=$timedDay->format('d.m.Y').' 09:15 – '.$timedDay->format('d.m.Y').' 11:30';
ck(str_contains($myDashboard,$inclusiveRange)&&str_contains($myDashboard,'CI date-only dashboard absence')&&str_contains($myDashboard,'Vertretung:'),'dashboard displays inclusive day-only absence and replacement');
ck(str_contains($myDashboard,$timedRange)&&str_contains($myDashboard,'CI timed dashboard absence'),'dashboard keeps exact timed absence range');
$myAbsenceTable=$myController->page('my_absences');
ck(str_contains($myAbsenceTable,$inclusiveRange)&&str_contains($myAbsenceTable,$timedRange),'absence deletion confirmations use the same local dates as dashboard');
$s->removeBlock($absenceId);$s->removeBlock($timedId);
$type=ConsultationTypes::create($db,$org,'Workflow CI consultation',30);
$s->saveLanding($type,['title'=>'Workflow CI','intro'=>'Test','privacy'=>'https://example.invalid/privacy','imprint'=>'https://example.invalid/imprint'],true);
$d=(new DateTimeImmutable('today',CalendarRules::timezone($s->organization()['timezone'])))->modify('+28 days');$date=$d->format('Y-m-d');$day=(int)$d->format('N');
foreach([$advisor,$other] as $u)$s->addHours($u,$day,'09:00','17:00');
ck($a->generateDay($type,$advisor,$date,'09:00','10:00')===2,'first raster');
denied(fn()=>$a->generateDay($type,$advisor,$date,'09:00','11:00'),'raster strict conflict');
ck(count($s->rows('SELECT id FROM consultation_slots WHERE type_id=?',[$type]))===2,'raster rollback');
ck($a->generateDay($type,$advisor,$date,'09:00','11:00',true)===2,'raster skip existing');
ck(count($s->rows('SELECT id FROM consultation_slots WHERE type_id=?',[$type]))===4,'raster no duplicates');
denied(fn()=>$a->generateDay($type,$advisor,$date,'09:00','11:00',true),'empty raster denied');
denied(fn()=>$a->generateDay($type,$other,$date,'09:00','11:00'),'foreign raster denied');
denied(fn()=>$a->generateDay($type,$advisor,$date,'18:00','19:00'),'outside hours denied');
$slots=$s->rows('SELECT id,starts_at FROM consultation_slots WHERE type_id=? ORDER BY starts_at',[$type]);$slot=(int)$slots[0]['id'];$second=(int)$slots[1]['id'];
$id=$p->book($type,$slot,'workflow-contact@example.invalid','CI Workflow');
ck(str_contains((new PortalController($s))->page('bookings','',false,['edit'=>(string)$slot,'record'=>'details']),'<span class="badge" data-status="booked">Bestätigt</span>'),'confirmed booking consistently labeled');
$uid=$s->one('SELECT uid FROM booking_calendar_identity WHERE booking_id=?',[$id])['uid'];
ck(strlen($uid)===64,'persistent calendar UID');
$before=(new CalendarWorkspace($a))->export($slot);
ck(str_contains($before,'UID:'.$uid)&&str_contains($before,'SEQUENCE:0'),'booked export stable');
denied(fn()=>(new CalendarWorkspace($o))->export($slot),'foreign calendar export denied');
denied(fn()=>$a->reschedule($slot,$date.'T09:30'),'reschedule collision denied');
ck($s->one('SELECT starts_at FROM consultation_slots WHERE id=?',[$slot])['starts_at']===$slots[0]['starts_at'],'collision leaves old time');
denied(fn()=>$o->reschedule($slot,$date.'T11:00'),'foreign reschedule denied');
$a->reschedule($slot,$date.'T11:00');
ck((int)$s->one('SELECT id FROM bookings WHERE slot_id=?',[$slot])['id']===$id,'reschedule preserves booking');
ck(str_contains((new CalendarWorkspace($a))->export($slot),'SEQUENCE:1'),'reschedule sequence incremented');
ck($s->one("SELECT state FROM delivery_jobs WHERE booking_id=? AND kind='confirmation'",[$id])['state']==='cancelled','obsolete pending confirmation cancelled');
ck((bool)$s->one("SELECT id FROM delivery_jobs WHERE booking_id=? AND kind='reschedule'",[$id]),'reschedule job queued');
$a->reschedule($slot,$date.'T11:30');
ck(count($s->rows("SELECT id FROM delivery_jobs WHERE booking_id=? AND kind='reschedule'",[$id]))===1,'repeated reschedule deduplicated');
$s->transfer($slot,$other);
ck((int)$s->one('SELECT advisor_id FROM consultation_slots WHERE id=?',[$slot])['advisor_id']===$other,'booked slot transferred');
denied(fn()=>(new CalendarWorkspace($a))->export($slot),'old advisor access revoked');
ck(str_contains((new CalendarWorkspace($o))->export($slot),'SEQUENCE:3'),'new advisor sees same revisioned booking');
ck(count($s->rows('SELECT id FROM slot_revisions WHERE slot_id=?',[$slot]))===3,'full immutable move history');
$o->cancelSlot($slot,'Internal confidential reason');
ck(str_contains((new CalendarWorkspace($o))->export($slot),'STATUS:CANCELLED'),'cancelled calendar export');
ck(str_contains((new CalendarWorkspace($o))->export($slot),'SEQUENCE:4'),'cancel sequence incremented');
$cancelJob=(int)$s->one("SELECT id FROM delivery_jobs WHERE booking_id=? AND kind='cancellation'",[$id])['id'];
$q=new DeliveryQueue($s);
ck(!str_contains($q->preview($cancelJob)->text,'Internal confidential reason'),'private cancellation note not in message');
ck(str_contains($q->preview($cancelJob)->text,'Terminabsage'),'cancellation message rendered');
denied(fn()=>(new DeliveryQueue($a))->preview($cancelJob),'advisor denied global mail preview');
denied(fn()=>(new DeliveryQueue($v))->process(),'viewer denied queue worker');
ck((new CalendarWorkspace($s))->week($date)['advisor']===0,'admin all calendars');
ck((new CalendarWorkspace($a))->week($date)['advisor']===$advisor,'advisor scoped by default');
denied(fn()=>(new CalendarWorkspace($a))->week($date,$other),'advisor foreign week denied');
denied(fn()=>(new CalendarWorkspace($v))->week($date),'viewer calendar denied');
denied(fn()=>(new CalendarWorkspace($s))->week('2027-02-31'),'invalid calendar date');
$week=(new CalendarWorkspace($s))->week($date,$other);
ck(count($week['days'])===7,'seven day calendar');
ck(array_sum(array_map(fn($day)=>count($day['slots']),$week['days']))===1,'filtered calendar includes only target slot');
ck(str_contains((new CalendarWorkspace($s))->render($date,$other),'Wochenkalender'),'week HTML rendered');
// A private Outlook interval crosses midnight. Only the busy slices may be rendered.
$overlayStore=$make($admin);
$overlayMailbox='private-calendar@example.invalid';
$overlayCalls=0;$failAt=0;
$overlayStart=new DateTimeImmutable('2027-01-13 23:40',CalendarRules::timezone($s->organization()['timezone']));
$overlayUtc=static fn($d)=>['dateTime'=>$d->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s'),'timeZone'=>'UTC'];
$overlayStore->graph=new SprechstundenManager\GraphAvailability([
 'tenant_id'=>'00000000-0000-0000-0000-000000000001','client_id'=>'00000000-0000-0000-0000-000000000002',
 'client_secret'=>'fixture-only','mailboxes'=>[$other=>$overlayMailbox]
],function($url,$headers,$body)use(&$overlayCalls,&$failAt,$overlayMailbox,$overlayStart,$overlayUtc){
 if(str_contains($url,'login.microsoftonline.com'))return ['access_token'=>'fixture.test.token'];
 ++$overlayCalls;
 if($failAt===$overlayCalls)throw new RuntimeException('Confidential fixture failure');
 return ['value'=>[['scheduleId'=>$overlayMailbox,'scheduleItems'=>[[
 'start'=>$overlayUtc($overlayStart),'end'=>$overlayUtc($overlayStart->modify('+40 minutes')),
 'status'=>'busy','subject'=>'Private fixture subject','location'=>'Private fixture room'
 ]]]]];
});
$overlayWorkspace=new CalendarWorkspace($overlayStore);
$overlayWorkspace->render('2027-01-13',$other);
$overlayWorkspace->render('2027-01-13',$advisor,true);
ck($overlayCalls===0,'no Outlook query when hidden or advisor unmapped');
$overlayWeek=$overlayWorkspace->render('2027-01-13',$other,true);
ck($overlayCalls===1&&substr_count($overlayWeek,'Belegt (Outlook)')===2,'one week lookup, two busy days');
ck(str_contains($overlayWeek,'23:40–24:00')&&str_contains($overlayWeek,'00:00–00:20'),'split at local midnight');
ck(!str_contains($overlayWeek,'Private fixture')&&!str_contains($overlayWeek,$overlayMailbox),'no private Outlook metadata rendered');
$failAt=$overlayCalls+1;
$failedWeek=$overlayWorkspace->render('2027-01-13',$other,true);
ck(str_contains($failedWeek,'Leere Zeiten sind nicht als frei bestätigt')&&str_contains($failedWeek,'Outlook ungeprüft')&&!str_contains($failedWeek,'Keine Termine oder Sperren'),'outage does not imply a free calendar');
$failAt=$overlayCalls+2;
$failedMonth=$overlayWorkspace->renderMonth('2027-01',$other,true);
ck($overlayCalls===$failAt&&str_contains($failedMonth,'Leere Zeiten sind nicht als frei bestätigt')&&!str_contains($failedMonth,'Belegt (Outlook)')&&!str_contains($failedMonth,'Confidential fixture failure'),'second month request failure suppresses partial data and internal errors');
$recoveredWeek=$overlayWorkspace->render('2027-01-13',$other,true);
ck(!str_contains($recoveredWeek,'Outlook ungeprüft')&&substr_count($recoveredWeek,'Belegt (Outlook)')===2,'fresh response clears warning and restores overlay');
$series=$s->series($type,$advisor,$date.'T14:00',$d->modify('+14 days')->format('Y-m-d'),1);
$seriesSlots=$s->rows('SELECT sl.id FROM series_slots x JOIN consultation_slots sl ON sl.id=x.slot_id WHERE x.series_id=? ORDER BY sl.starts_at',[$series]);
denied(fn()=>$s->deleteSlot((int)$seriesSlots[1]['id']),'individual deletion of series slot denied');
$seriesBooked=(int)$seriesSlots[0]['id'];$p->book($type,$seriesBooked,'workflow-series@example.invalid','Series contact');
ck($s->cancelSeries($series,'Cancel open only')===2,'series cancels only unbooked by default');
ck($s->one('SELECT status FROM consultation_slots WHERE id=?',[$seriesBooked])['status']==='booked','series preserves booking');
ck($s->cancelSeries($series,'Explicit all',true)===1,'explicit booked cancellation');
ck($s->cancelSeries($series,'Repeat',true)===0,'series cancellation idempotent');
$otherSeries=$s->series($type,$advisor,$date.'T15:00',$d->modify('+7 days')->format('Y-m-d'),1);
$sr=$s->rows('SELECT slot_id FROM series_slots WHERE series_id=? ORDER BY slot_id',[$otherSeries]);$s->transfer((int)$sr[1]['slot_id'],$other);
denied(fn()=>$a->cancelSeries($otherSeries,'Foreign transfer',true),'transferred series ownership protected');
ck($s->one('SELECT status FROM consultation_slots WHERE id=?',[$sr[0]['slot_id']])['status']==='open','series scope failure atomic rollback');
ck($s->cancelSeries($otherSeries,'Admin all',true)===2,'admin cancels transferred series');
 // The historical views must not lose records after the previous 200-row
 // SQL ceilings. Create isolated, non-dispatchable records and roll back.
$db->beginTransaction();
try{
    for($i=0;$i<205;$i++){
        $seriesDate=(new DateTimeImmutable('2090-01-01'))->modify('+'.$i.' days')->format('Y-m-d');
        $s->run("INSERT INTO session_series(organization_id,type_id,advisor_id,start_date,end_date,local_time,interval_weeks) VALUES(?,?,?,?,?,'09:00:00',1)",[$org,$type,$i===204?$other:$advisor,$seriesDate,$seriesDate]);
        $revisionDate=(new DateTimeImmutable('2091-01-01'))->modify('+'.$i.' days')->format('Y-m-d').' 12:00:00';
        $s->run("INSERT INTO slot_revisions(slot_id,organization_id,actor_id,old_advisor_id,new_advisor_id,old_starts_at,old_ends_at,new_starts_at,new_ends_at,change_kind,created_at) VALUES(?,?,?,?,?,'2089-01-01 09:00:00','2089-01-01 09:30:00','2089-01-01 10:00:00','2089-01-01 10:30:00','rescheduled',?)",[$slot,$org,$admin,$advisor,$other,$revisionDate]);
    }
    $controller=new PortalController($s);$advisorController=new PortalController($a);$otherController=new PortalController($o);
    $seriesFilter=['scope'=>'series','column'=>'2','contains'=>'2090-'];
    $list=$controller->page('bookings','',false,$seriesFilter);
    ck(str_contains($list,'205 von ')&&str_contains($list,' name="scope" value="series"')&&!str_contains($list,'2090-01-01'),'series first page preserved');
    $list=$controller->page('bookings','',false,$seriesFilter+['p'=>'5']);
    ck(str_contains($list,'Seite 5 / 5')&&str_contains($list,'2090-01-01'),'oldest series reachable');
    ck(str_contains($advisorController->page('bookings','',false,$seriesFilter),'204 von '),'series advisor scope');
    ck(str_contains($otherController->page('bookings','',false,$seriesFilter),'1 von '),'series other advisor scope');
    $historyFilter=['scope'=>'history','from'=>'2091-01-01','to'=>'2091-12-31'];
    $history=$controller->page('bookings','',false,$historyFilter);
    ck(str_contains($history,'205 von ')&&str_contains($history,'Verschoben')&&!str_contains($history,'2091-01-01 12:00:00'),'revision first page preserved');
    $history=$controller->page('bookings','',false,$historyFilter+['p'=>'5']);
    ck(str_contains($history,'Seite 5 / 5')&&str_contains($history,'2091-01-01 12:00:00'),'oldest revision reachable');
    ck(str_contains($advisorController->page('bookings','',false,$historyFilter),'0 von '),'revision former advisor denied');
    $history=$otherController->page('bookings','',false,$historyFilter);
    ck(str_contains($history,'205 von ')&&!str_contains($history,'workflow-advisor@example.invalid'),'revision assigned advisor and privacy boundary');
    $history=$otherController->page('bookings','',false,$historyFilter+['column'=>'4','contains'=>'workflow-advisor@example.invalid']);
    ck(str_contains($history,'0 von '),'masked advisor address not searchable');
    $history=$controller->page('bookings','',false,['scope'=>'history','from'=>'2091-01-01','to'=>'2091-01-01','column'=>'1','contains'=>'Verschoben']);
    ck(str_contains($history,'1 von ')&&str_contains($history,'2091-01-01 12:00:00'),'revision UTC range and translated event search');
    $history=$controller->page('bookings','',false,['scope'=>'history','from'=>'2091-02-31','to'=>'2091-01-01']);
    ck(str_contains($history,'Bitte einen gültigen Zeitraum eingeben.'),'invalid historical date range explicit');
    // More than 500 historical individual appointments. Search local display
    // dates/times, preserve state and scoped visibility, never dispatch mail.
    $archiveType=ConsultationTypes::create($db,$org,'CI historical booking archive',30);
    $historyContact=SprechstundenManager\Contacts::createOrFind($db,$org,'archived-booking@example.invalid','Historischer Kontakt');
    $firstUtc=new DateTimeImmutable('2095-07-01 22:30:00',new DateTimeZone('UTC'));
    for($i=0;$i<505;$i++){
        $start=$firstUtc->modify('+'.$i.' days');
        $s->run('INSERT INTO consultation_slots(organization_id,type_id,advisor_id,starts_at,ends_at,status) VALUES(?,?,?,?,?,?)',[$org,$archiveType,$i===504?$other:$advisor,PortalStore::utc($start),PortalStore::utc($start->modify('+30 minutes')),$i===0?'booked':'open']);
        $sid=$s->id();
        if($i===0){$oldestSlot=$sid;$s->run('INSERT INTO bookings(slot_id,contact_id) VALUES(?,?)',[$sid,$historyContact]);}
        if($i===504)$newestSlot=$sid;
    }
    $bookingFilter=['scope'=>'list','q'=>'CI historical booking archive'];
    $list=$controller->page('bookings','',false,$bookingFilter);
    ck(str_contains($list,'505 von ')&&str_contains($list,'id="slot-'.$newestSlot.'"')&&!str_contains($list,'id="slot-'.$oldestSlot.'"'),'booking archive first page');
    $list=$controller->page('bookings','',false,$bookingFilter+['p'=>'11']);
    ck(str_contains($list,'Seite 11 / 11')&&str_contains($list,'id="slot-'.$oldestSlot.'"'),'booking archive oldest page accessible');
    $list=$advisorController->page('bookings','',false,$bookingFilter);
    ck(str_contains($list,'504 von ')&&!str_contains($list,'id="slot-'.$newestSlot.'"'),'booking archive assigned advisor restricted');
    $list=$otherController->page('bookings','',false,$bookingFilter);
    ck(str_contains($list,'1 von ')&&str_contains($list,'id="slot-'.$newestSlot.'"'),'booking archive other advisor isolated');
    $local=$firstUtc->setTimezone(CalendarRules::timezone($s->organization()['timezone']));
    $dateFilter=$local->format('Y-m-d');
    $list=$advisorController->page('bookings','',false,$bookingFilter+['quick'=>[5=>'Bestätigt',6=>'Nicht freigegeben'],'from'=>$dateFilter,'to'=>$dateFilter,'column'=>'1','contains'=>$local->format('H:i')]);
    ck(str_contains($list,'1 von ')&&str_contains($list,'id="slot-'.$oldestSlot.'"')&&str_contains($list,'archived-booking@example.invalid'),'booking archive local date time and actual graph status');
    $list=$controller->page('bookings','',false,$bookingFilter+['column'=>'0','contains'=>$local->format('d.m.Y')]);
    ck(str_contains($list,'1 von ')&&str_contains($list,'id="slot-'.$oldestSlot.'"'),'booking archive visible German date searched');
    $list=$controller->page('bookings','',false,$bookingFilter+['order'=>'0.asc']);
    ck(str_contains($list,'id="slot-'.$oldestSlot.'"')&&!str_contains($list,'id="slot-'.$newestSlot.'"'),'booking archive full-result date sort');
    // The test organization may use UTC or local time. Use explicit local hours
    // on a separate day, independent of the midnight-boundary fixture above.
    $local=$local->modify('-7 days')->setTime(9,0);
    $dateFilter=$local->format('Y-m-d');
    $s->run("INSERT INTO consultation_slots(organization_id,type_id,advisor_id,starts_at,ends_at,status) VALUES(?,?,?,?,?,'open')",[$org,$archiveType,$advisor,PortalStore::utc($local),PortalStore::utc($local->modify('+30 minutes'))]);
    $earlierId=$s->id();
    $later=$local->setTime(16,30);
    $s->run("INSERT INTO consultation_slots(organization_id,type_id,advisor_id,starts_at,ends_at,status) VALUES(?,?,?,?,?,'open')",[$org,$archiveType,$advisor,PortalStore::utc($later),PortalStore::utc($later->modify('+30 minutes'))]);
    $laterId=$s->id();
    $dayFilter=$bookingFilter+['from'=>$dateFilter,'to'=>$dateFilter];
    foreach(['asc','desc'] as $dir){
        $list=$advisorController->page('bookings','',false,$dayFilter+['order'=>'0.'.$dir]);
        $earlyPos=strpos($list,'id="slot-'.$earlierId.'"');
        $latePos=strpos($list,'id="slot-'.$laterId.'"');
        ck($earlyPos!==false&&$latePos!==false&&($dir==='asc'?$earlyPos<$latePos:$latePos<$earlyPos),'same-day appointment chronology '.$dir);
    }
    $tomorrow=$local->modify('+1 day')->format('Y-m-d');
    $list=$advisorController->page('bookings','',false,$bookingFilter+['from'=>$tomorrow,'to'=>$dateFilter]);
    ck(str_contains($list,'Bitte einen gültigen Zeitraum')&&str_contains($list,'0 von ')&&!str_contains($list,'id="slot-')&&str_contains($list,'name="from" value="'.$tomorrow.'"')&&str_contains($list,'name="to" value="'.$dateFilter.'"'),'reversed range retains dates and does not expose an unfiltered page');
    $list=$advisorController->page('bookings','',false,$bookingFilter+['from'=>'2095-02-31']);
    ck(str_contains($list,'Bitte einen gültigen Zeitraum')&&str_contains($list,'0 von ')&&!str_contains($list,'id="slot-'),'invalid calendar date never broadens result');
    $list=$advisorController->page('bookings','',false,$dayFilter+['order'=>'0.asc']);
    ck(str_contains($list,'2 von '),'correcting the date range restores only matching appointments');
    // A real MariaDB query uses PHP zone transitions rather than requiring
    // host-admin installation of MySQL time-zone tables.
    $pageHelper=new SprechstundenManager\PortalTablePage($s);$tz=new DateTimeZone('Europe/Berlin');
    $localSql=$pageHelper->localTimestamp('x.starts_at','2032-03-27 21:00:00','2032-10-31 23:00:00',$tz);
    foreach(['2032-03-27 23:30:00','2032-03-28 01:30:00','2032-10-31 00:30:00','2032-10-31 02:30:00'] as $utc){
        $found=$s->one("SELECT DATE_FORMAT(".$localSql.",'%Y-%m-%d %H:%i') value FROM (SELECT CAST(? AS DATETIME) starts_at) x",[$utc])['value'];
        ck($found===PortalStore::fromUtc($utc)->setTimezone($tz)->format('Y-m-d H:i'),'booking archive SQL DST matches PHP '.$utc);
    }

}finally{$db->rollBack();}

$h1=$d->modify('+80 days')->format('Y-m-d');$h2=$d->modify('+81 days')->format('Y-m-d');$h3=$d->modify('+82 days')->format('Y-m-d');
ck($s->importHolidays($h1.';CI Holiday A'."\n".$h2.';CI Holiday B')===2,'two holidays imported');
ck($s->importHolidays($h1.';CI Holiday A')===0,'holiday import idempotent');
denied(fn()=>$s->importHolidays($h1.';Different label'),'existing holiday not overwritten');
denied(fn()=>$s->importHolidays($h3.';New'."\n".$date.';Collision'),'holiday import conflict rollback');
ck(!$s->one("SELECT id FROM calendar_blocks WHERE organization_id=? AND label='New'",[$org]),'holiday partial import prevented');
denied(fn()=>$s->importHolidays('2027-02-31;Invalid'),'invalid holiday rejected');
denied(fn()=>$s->importHolidays($h3.';One'."\n".$h3.';Two'),'duplicate holiday date rejected');
denied(fn()=>$a->importHolidays($h3.';Forbidden'),'advisor holiday import denied');
// Calendar policy is shared by open appointments and individual booking checks.
$span=fn($date)=>[$s->local($date.'T12:00'),$s->local($date.'T12:30')];
ck($s->calendarPolicy()===['holiday'=>true,'school'=>true],'legacy holiday policy remains blocking');
ck($s->blockConflict($advisor,...$span($h1)),'imported holiday blocks');
$s->saveCalendarPolicy(false,true);
ck(!$s->blockConflict($advisor,...$span($h1)),'disabled holiday is only a hint');
ck($s->importHolidays($date.';Policy collision allowed as hint')===1,'disabled holiday may overlap existing bookings');
denied(fn()=>$s->saveCalendarPolicy(true,true),'reactivating holiday conflict rejected');
ck(!$s->calendarPolicy()['holiday'],'policy change rolled back');
$holiday=(int)$s->one("SELECT id FROM calendar_blocks WHERE organization_id=? AND label='Policy collision allowed as hint'",[$org])['id'];$s->removeBlock($holiday);
$s->saveCalendarPolicy(true,true);
ck($s->blockConflict($advisor,...$span($h1)),'holiday blocking restored');
$manualDate='2032-03-28';$manual=$s->saveHoliday($manualDate,'CI manual holiday');
$manualRow=$s->one('SELECT * FROM calendar_blocks WHERE organization_id=? AND id=?',[$org,$manual]);
$localStart=$s->local($manualDate.'T00:00');$localEnd=$s->local('2032-03-29T00:00');
ck($manualRow['advisor_id']===null&&$manualRow['kind']==='holiday'&&$manualRow['starts_at']===PortalStore::utc($localStart)&&$manualRow['ends_at']===PortalStore::utc($localEnd),'manual holiday spans the exact local calendar day across DST');
if($s->organization()['timezone']==='Europe/Berlin')ck($localEnd->getTimestamp()-$localStart->getTimestamp()===23*3600,'spring daylight-saving holiday not a fixed 24 hours');
denied(fn()=>$s->saveHoliday($manualDate,'Duplicate'),'duplicate manual holiday rejected');
denied(fn()=>$s->saveHoliday('2032-02-31','Invalid'),'invalid manual holiday date rejected');
denied(fn()=>$a->saveHoliday($h3,'Forbidden'),'advisor cannot maintain organization holiday');
denied(fn()=>$s->saveHoliday($date,'Conflict'),'manual holiday cannot overlap existing appointment');
denied(fn()=>$s->saveHoliday($h1,'Duplicate import',$manual),'editing cannot overwrite imported holiday');
ck($s->one('SELECT label FROM calendar_blocks WHERE id=?',[$manual])['label']==='CI manual holiday','failed edit keeps original manual holiday');
ck($s->saveHoliday($manualDate,'CI renamed holiday',$manual)===$manual,'manual holiday edit preserves ID');
$historical=$s->addBlock(null,$h3.'T08:00',$h3.'T09:00','holiday','CI historical hourly holiday');
denied(fn()=>$s->saveHoliday($h3,'Do not silently convert',$historical),'historical timed holiday retains original interval');
$s->removeBlock($historical);$historical=$s->addBlock(null,$h3.'T08:00',$h3.'T09:00','absence','CI other historical block');
denied(fn()=>$s->saveHoliday($h3,'Do not convert absence',$historical),'manual holiday editor cannot convert a different record type');
$s->removeBlock($historical);$s->removeBlock($manual);

$school=$s->saveCalendarPeriod('school','CI school period',$date,$date,'CI Region',false,0,'Nur interner Planungshinweis.');
ck($s->one('SELECT region,notes FROM calendar_periods WHERE id=?',[$school])===['region'=>'CI Region','notes'=>'Nur interner Planungshinweis.'],'calendar region and optional note are persisted');
denied(fn()=>$s->saveCalendarPeriod('bridge','Forbidden conversion',$date,$date,'',false,$school),'school cannot be converted to a business period');
denied(fn()=>$s->saveCalendarPeriod('school','Long note',$date,$date,'CI Region',false,$school,str_repeat('x',1001)),'calendar note length validated');
ck(!$s->blockConflict($advisor,...$span($date)),'school period is not a booking block');
ck(str_contains((new CalendarWorkspace($s))->renderMonth(substr($date,0,7)),'CI school period'),'school hint appears in actual calendar');
$s->saveCalendarPolicy(true,false);
ck(!str_contains((new CalendarWorkspace($s))->renderMonth(substr($date,0,7)),'CI school period'),'school hint hidden by policy');
$s->saveCalendarPolicy(true,true);
denied(fn()=>$s->saveCalendarPeriod('school','Illegal school closure',$date,$date,'CI',true),'school cannot be made blocking');
denied(fn()=>$s->saveCalendarPeriod('company','Collision closure',$date,$date,'',true),'closure collides with existing individual slots');
$special=$s->saveCalendarPeriod('bridge','CI bridge hint',$h3,$h3,'Nordrhein-Westfalen',false,0,'Brückentag intern');
ck($s->one('SELECT kind FROM calendar_periods WHERE id=?',[$special])['kind']==='bridge','bridge is a distinct persisted period kind');
ck(str_contains((new CalendarWorkspace($s))->renderMonth(substr($h3,0,7)),'CI bridge hint'),'bridge hint appears in month calendar');
ck(!$s->blockConflict($advisor,...$span($h3)),'special day may be a nonblocking hint');
ck($s->saveCalendarPeriod('company','CI company close',$h3,$h3,'Nordrhein-Westfalen',true,$special,'Geändert')===$special,'period editing preserves id');
ck($s->blockConflict($advisor,...$span($h3))&&$s->blockConflict($other,...$span($h3)),'company closure blocks every advisor');
ck($s->one('SELECT notes FROM calendar_periods WHERE id=?',[$special])['notes']==='Geändert','period editor updates the real note');
$s->saveCalendarPeriod('company','CI company close',$h3,$h3,'Nordrhein-Westfalen',true,$special);
ck($s->one('SELECT notes FROM calendar_periods WHERE id=?',[$special])['notes']==='Geändert','editing through an earlier form preserves an omitted note');
denied(fn()=>$a->deleteCalendarPeriod($special),'advisor cannot remove organizational closures');
denied(fn()=>$a->saveCalendarPolicy(false,false),'advisor cannot change organization policy');
$db->beginTransaction();
try{
    foreach(['   '=>'Nicht ausgewählt','Nordrhein-Westfalen'=>'Nordrhein-Westfalen'] as $raw=>$expected){
        $s->run("INSERT INTO organization_settings(organization_id,setting_key,setting_value) VALUES(?,'company_region',?) ON DUPLICATE KEY UPDATE setting_value=VALUES(setting_value)",[$org,$raw]);
        $calendarHtml=(new PortalController($s))->page('organization_calendar','',false,['year'=>substr($date,0,4)]);
        ck(str_contains($calendarHtml,'Zentraler Arbeitskalender · '.$expected)&&str_contains($calendarHtml,'Region: '.$expected.'.'),'consistent region in header and calendar year '.$expected);
    }
}finally{$db->rollBack();}
$annual=(new PortalController($s))->page('organization_calendar','',false,['year'=>substr($date,0,4)]);
ck(str_contains($annual,'CI school period')&&str_contains($annual,'Kalenderregeln'),'annual calendar UI uses persisted periods');
$s->deleteCalendarPeriod($special);$s->deleteCalendarPeriod($school);
ck(!$s->blockConflict($advisor,...$span($h3)),'deleted closure no longer blocks');
$failure=$p->book($type,$second,'workflow-failure@example.invalid','CI failure');
$job=(int)$s->one("SELECT id FROM delivery_jobs WHERE booking_id=? AND kind='confirmation'",[$failure])['id'];
$fixture=static function($m){if($m->to==='workflow-failure@example.invalid')throw new RuntimeException('fixture secret should not appear');};
$q->process(100,$fixture);
$attempt=$s->one('SELECT * FROM delivery_attempts WHERE job_id=?',[$job]);
ck($attempt['result']==='retry'&&(int)$attempt['attempts']===1,'failed render backoff');
ck($attempt['error_code']==='render_failed','sanitized failure code');
$q->process(100,$fixture);
ck((int)$s->one('SELECT attempts FROM delivery_attempts WHERE job_id=?',[$job])['attempts']===1,'no early retry');
for($i=0;$i<2;$i++){$s->run('UPDATE delivery_attempts SET next_attempt_at=UTC_TIMESTAMP() WHERE job_id=?',[$job]);$q->process(100,$fixture);}
ck($s->one('SELECT result FROM delivery_attempts WHERE job_id=?',[$job])['result']==='failed','bounded terminal retry');
denied(fn()=>(new DeliveryQueue($a))->retry($job),'advisor cannot retry global job');
$q->retry($job);ck(!$s->one('SELECT job_id FROM delivery_attempts WHERE job_id=?',[$job]),'admin retry reset');
$q->process();
ck($s->one('SELECT state FROM delivery_jobs WHERE id=?',[$job])['state']==='test_processed','render rerun succeeded');
ck((int)$s->one('SELECT rendered_bytes FROM delivery_attempts WHERE job_id=?',[$job])['rendered_bytes']>100,'MIME generated without delivery');
ck($q->process()===0,'queue idempotent');
ck($s->one('SELECT state FROM delivery_jobs WHERE id=?',[$cancelJob])['state']==='test_processed','cancellation actually prepared');
$consent=new ReminderConsent($p);$token=$consent->request($type,'workflow-consent@example.invalid','Consent test');
$sub=(int)$s->one("SELECT r.id FROM reminder_subscriptions r JOIN contacts c ON c.id=r.contact_id WHERE c.email='workflow-consent@example.invalid'")['id'];
denied(fn()=>(new ReminderConsent($s))->setPaused($sub,false),'pending cannot activate');
$rev=$consent->confirm($token);
(new ReminderConsent($s))->setPaused($sub,true);
ck($s->one('SELECT status FROM reminder_subscriptions WHERE id=?',[$sub])['status']==='paused','verified consent paused');
(new ReminderConsent($s))->setPaused($sub,false);
ck($s->one('SELECT status FROM reminder_subscriptions WHERE id=?',[$sub])['status']==='active','verified consent resumed');
$s->setModules(['contacts','consultations']);
$consent->revoke($rev);
ck($s->one('SELECT status FROM reminder_subscriptions WHERE id=?',[$sub])['status']==='revoked','withdraw even module disabled');
$s->setModules(PortalStore::MODULES);
ck(str_contains((new PortalController($s))->mailPreview($cancelJob),'Nur Vorschau'),'mail preview explicit');
ck(str_contains((new PortalController($s))->page('bookings'),'Terminänderungen'),'history integrated in UI');
ck(str_contains((new PortalController($s))->page('organization_calendar'),'Feiertage importieren'),'holiday UI separate from calendar');
ck(str_contains((new PortalController($s))->page('calendar','',false,['edit'=>'holidays']),'Feiertagsliste'),'legacy holiday editor link remains functional');
echo "Advanced workflows $n checks PASS\n";
