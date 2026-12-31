<?php
declare(strict_types=1);
require_once __DIR__.'/profile_revision_fixture.php';
require dirname(__DIR__).'/app/bootstrap.php';
require dirname(__DIR__).'/app/PortalController.php';
use SprechstundenManager\{PortalStore,PortalAuth,PortalController,PortalDenied,OpenSessionPlans,OpenSessionAttendance,GraphAvailability,GraphConnectionError,ConsultationTypes,Users,Reporting,PrivacyRetention,Contacts};
$db=SprechstundenManager\database(['dsn'=>getenv('TEST_DSN'),'username'=>getenv('TEST_DB_USER'),'password'=>getenv('TEST_DB_PASSWORD')]);
if($db->query('SELECT DATABASE()')->fetchColumn()!=='sm_test')throw new RuntimeException('CI only');
$n=0;function ck($v,$msg){global $n;if(!$v)throw new RuntimeException('FAIL '.$msg);echo 'PASS '.(++$n).' '.$msg.PHP_EOL;}
function deny(callable $f,string $msg){try{$f();}catch(InvalidArgumentException|PortalDenied|GraphConnectionError){ck(true,$msg);return;}throw new RuntimeException('FAIL accepted '.$msg);}
$db->exec("INSERT INTO organizations(name,timezone) VALUES('Attendance CI','Europe/Berlin')");$org=(int)$db->lastInsertId();
$a=Users::create($db,$org,'attendance-ci-admin@example.invalid','CI-open-only-password-123!','administrator');
$v=Users::create($db,$org,'attendance-ci-viewer@example.invalid','CI-open-only-password-123!','viewer');
$make=fn($id)=>new PortalStore($db,$org,['id'=>$id,'organization_id'=>$org,'email'=>'test@example.invalid','roles'=>PortalAuth::roles($db,$id),'session_version'=>PortalAuth::version($db,$id)]);
$s=$make($a);$s->setModules(PortalStore::MODULES);
$c=new PortalController($s);$c->act('profile',['profile_revision'=>renderedProfileRevision($s,$a),'id'=>(string)$a,'name'=>'Host CI','email'=>'','phone'=>'','bio'=>'','published'=>'1']);
$type=ConsultationTypes::create($db,$org,'Attendance CI',60);
$yesterday=new DateTimeImmutable('yesterday',new DateTimeZone('Europe/Berlin'));$date=$yesterday->format('Y-m-d');$next=$yesterday->modify('-1 day')->format('Y-m-d');
$link='https://teams.microsoft.com/l/meetup-join/mock-only';
$base=['title'=>'Attendance page','intro'=>'CI','privacy'=>'https://example.invalid/privacy','imprint'=>'https://example.invalid/imprint','sections'=>['appointment']];
$fields=['enabled'=>'1','host'=>(string)$a,'first'=>$date,'last'=>$date,'start'=>'11:00','end'=>'12:00','repeat'=>'once','format'=>'online','place'=>'','link'=>$link,'exceptions'=>''];
$page=$s->saveLanding($type,$base+['open_settings'=>$fields],true,0);
$page2=$s->saveLanding($type,array_replace($base,['title'=>'Attendance page two','open_settings'=>array_replace($fields,['first'=>$next,'last'=>$next])]),true,0);
$ids=$s->rows('SELECT o.id,o.starts_at,o.ends_at FROM open_session_occurrences o JOIN open_session_plans p ON p.id=o.plan_id WHERE p.organization_id=? ORDER BY o.starts_at',[$org]);
$reportFor=fn($i)=>['id'=>'report-'.$i,'meetingStartDateTime'=>PortalStore::fromUtc($ids[$i]['starts_at'])->format(DATE_ATOM),'meetingEndDateTime'=>PortalStore::fromUtc($ids[$i]['ends_at'])->format(DATE_ATOM)];
$reports=[$reportFor(0),$reportFor(1)];
$records=[['id'=>'organizer','role'=>'Organizer','emailAddress'=>'host@example.invalid','identity'=>['displayName'=>'Host'],'totalAttendanceInSeconds'=>3600],['id'=>'visitor','role'=>'Attendee','emailAddress'=>'person@example.invalid','identity'=>['displayName'=>'CI Participant'],'totalAttendanceInSeconds'=>1200],['id'=>'anonymous','role'=>'Attendee','emailAddress'=>'','identity'=>['displayName'=>'Guest'],'totalAttendanceInSeconds'=>600],['id'=>'duplicate','role'=>'Attendee','emailAddress'=>'PERSON@example.invalid','identity'=>['displayName'=>'CI Participant'],'totalAttendanceInSeconds'=>400]];
$records[1]['attendanceIntervals']=[['joinDateTime'=>$reports[0]['meetingStartDateTime'],'leaveDateTime'=>PortalStore::fromUtc($ids[0]['starts_at'])->modify('+20 minutes')->format(DATE_ATOM),'durationInSeconds'=>1200]];
$config=['tenant_id'=>'00000000-0000-0000-0000-000000000001','client_id'=>'00000000-0000-0000-0000-000000000002','client_secret'=>'fixture-only','mailboxes'=>[$a=>'host@example.invalid'],'mailbox_users'=>[$a=>'00000000-0000-0000-0000-000000000003']];
$requests=[];$ambiguous=false;$evil=false;$duringRecords=null;
$s->graph=new GraphAvailability($config,function($url,$headers,$body)use(&$requests,&$reports,$records,&$ambiguous,&$evil,&$duringRecords){
    $requests[]=[$url,$body];
    if(str_starts_with($url,'https://login.microsoftonline.com/'))return ['access_token'=>'mock-only'];
    if(str_contains($url,'?%24filter='))return ['value'=>[['id'=>'meeting']]];
    if(str_ends_with($url,'/attendanceReports'))return ['value'=>$ambiguous?[$reports[0],array_replace($reports[0],['id'=>'ambiguous']),$reports[1]]:$reports];
    if(str_ends_with($url,'/attendanceRecords')){
        if($duringRecords!==null){$hook=$duringRecords;$duringRecords=null;$hook();}
        return $evil?['value'=>$records,'@odata.nextLink'=>'https://example.invalid/steal']:['value'=>$records];
    }
    throw new RuntimeException('Unexpected mocked URI');
});
$r=new Reporting($s);$f=['from'=>$next,'until'=>$date];
ck($r->data($f)['sessions']['total']['missing']===2,'missing reports not zero attendees');
$missingRows=$r->data($f)['sessions']['meetings'];
$db->beginTransaction();
try{
    // A session planned in UTC, now reported in Europe/Berlin, spans a reporting month boundary.
    $s->run("UPDATE open_session_occurrences SET local_date='2020-01-31',starts_at='2020-01-31 23:30:00',ends_at='2020-02-01 00:30:00' WHERE id=?",[$ids[0]['id']]);
    $boundary=['from'=>'2020-02-01','until'=>'2020-02-01'];
    $shifted=$r->data($boundary)['sessions'];
    ck(array_column($shifted['meetings'],'date')===['2020-02-01']&&str_starts_with($shifted['meetings'][0]['scheduled'],'01.02.2020 00:30'),'filter and displayed date agree after timezone change');
    ck(array_keys($shifted['groups']['month'])===['2020-02'],'monthly statistics use the displayed date');
    ck(str_contains($r->csv('sessions',$boundary),"\n2020-02-01;"),'session export uses the same calendar day as the report');
    ck(!$r->data(['from'=>'2020-01-31','until'=>'2020-01-31'])['sessions']['meetings'],'no duplicate in previous reporting month');
}finally{$db->rollBack();}
ck(array_column($missingRows,'page_name')===['Attendance page two','Attendance page'],'each report resolves its actual independently assigned landingpage');
$db->beginTransaction();
try{
    $s->run("UPDATE landing_page_records SET draft_json=JSON_SET(draft_json,'$.title',?) WHERE organization_id=? AND id=?",['Unpublished rename',$org,$page2]);
    $reportTitles=fn()=>array_column($r->data($f)['sessions']['meetings'],'page_name');
    ck($reportTitles()===['Attendance page two','Attendance page'],'unpublished landing title never replaces the public page in the attendance history');
    $s->run('UPDATE landing_page_records SET published_json=draft_json WHERE organization_id=? AND id=?',[$org,$page2]);
    ck($reportTitles()===['Unpublished rename','Attendance page'],'publication updates only the assigned landing title');
    $s->run('UPDATE landing_page_records SET published_json=NULL,published_at=NULL,published_type_id=NULL WHERE organization_id=? AND id=?',[$org,$page2]);
    ck($reportTitles()===['Landingpage #'.$page2,'Attendance page'],'withdrawn landing page uses a stable identifier');
    // Both historical revisions predate this occurrence. A later publication must
    // neither rewrite this visit nor leak across the other page in the same type.
    $atStart=$ids[0]['starts_at'];
    foreach(['Older title','Title at start'] as $title){
        $s->run('INSERT INTO landing_page_versions(page_id,type_id,organization_id,actor_id,published_json,published_at) VALUES(?,?,?,?,?,?)',
            [$page2,$type,$org,$a,json_encode(['title'=>$title],JSON_THROW_ON_ERROR),$atStart]);
    }
    ck($reportTitles()===['Title at start','Attendance page'],'historical title survives withdrawal and equal-second versions resolve by ID');
    $s->run('UPDATE landing_page_records SET published_json=draft_json,published_at=UTC_TIMESTAMP(),published_type_id=type_id WHERE organization_id=? AND id=?',[$org,$page2]);
    ck($reportTitles()===['Title at start','Attendance page'],'later republication cannot relabel a past session');
}finally{$db->rollBack();}
ck(array_column($missingRows,'report_status')===['Fehlt','Fehlt'],'missing attendance reports have separate report status');
$missingHtml=$r->render($f+['report_tab'=>'sessions']);
ck(str_contains($missingHtml,'Berichtsstatus')&&substr_count($missingHtml,'data-status="bericht fehlt"')===2&&!str_contains($missingHtml,'data-status="importiert"'),'sessions list has independent missing report badges');
ck(substr_count($missingHtml,'href="?export=report_sessions')===0&&str_contains($r->detailActions,'export=report_sessions'),'single accessible sessions export in page heading');
$missingCsv=$r->csv('sessions',$f);
ck(str_contains($missingCsv,'Berichtsstatus')&&substr_count($missingCsv,'Bericht fehlt')===2,'aggregate CSV explicitly preserves missing report status');
$missingViewer=new Reporting($make($v));
ck(str_contains($missingViewer->csv('sessions',$f),'Host CI'),'published host appears in session exports');
$db->prepare("UPDATE advisor_profiles SET published=0,public_name='Private draft CI' WHERE user_id=?")->execute([$a]);
$draftView=$missingViewer->render($f+['report_tab'=>'sessions']);
$draftCsv=$missingViewer->csv('sessions',$f);
foreach([$draftView,$draftCsv] as $output){
    ck(!str_contains($output,'Private draft CI')&&str_contains($output,'Berater #'.$a),'session list and export follow the advisor filter for unpublished profiles');
}
$db->prepare("UPDATE advisor_profiles SET published=1,public_name='Host CI' WHERE user_id=?")->execute([$a]);
$viewerHtml=$missingViewer->render($f+['report_tab'=>'sessions']);
ck(substr_count($viewerHtml,'data-status="bericht fehlt"')===2&&!str_contains($viewerHtml,'report_session='),'viewer can read aggregate status without individual attendance access');

ck($missingRows[0]['starts_at']===$ids[0]['starts_at']&&$missingRows[0]['ends_at']===$ids[0]['ends_at'],'report retains exact UTC occurrence interval');
// Missing automatically generated Teams links must count consistently in all breakdowns.
$planRow=$s->one('SELECT p.id,p.config_json FROM open_session_plans p JOIN open_session_occurrences o ON o.plan_id=p.id WHERE o.id=?',[$ids[0]['id']]);
$cfg=json_decode($planRow['config_json'],true,16,JSON_THROW_ON_ERROR);
$previousStatus=$s->one('SELECT status FROM open_session_plans WHERE id=?',[$planRow['id']])['status'];
try{
    $s->run("UPDATE open_session_plans SET status='draft' WHERE id=?",[$planRow['id']]);
    $draftRow=$r->data($f)['sessions']['meetings'][0];
    ck($draftRow['status']==='Entwurf'&&$draftRow['report_status']==='Nicht vorgesehen','draft appointment is not a missing attendance report');
}finally{$s->run('UPDATE open_session_plans SET status=? WHERE id=?',[$previousStatus,$planRow['id']]);}
$s->run('UPDATE open_session_plans SET config_json=? WHERE id=?',[json_encode(array_replace($cfg,['meeting_mode'=>'graph','link'=>'']),JSON_THROW_ON_ERROR),$planRow['id']]);
$missing=$r->data($f)['sessions'];
ck($missing['total']['missing']===2&&array_sum(array_column($missing['groups']['type'],'missing'))===2&&array_sum(array_column($missing['groups']['advisor'],'missing'))===2,'missing not-yet-generated Graph links counted consistently');
$s->run('UPDATE open_session_plans SET config_json=? WHERE id=?',[$planRow['config_json'],$planRow['id']]);
$attendanceRow=fn($id,$participant,$from,$until,$seconds,$intervals)=>['record_key'=>$id,'participant_key'=>$participant,'display_name'=>'CI','email'=>$participant?'person@example.invalid':null,'seconds_attended'=>$seconds,'first_join_at'=>$from,'last_leave_at'=>$until,'intervals_json'=>json_encode($intervals)];
$first=$attendanceRow('one','person','2025-01-01 10:00:00','2025-01-01 10:20:00',1200,[['join'=>'2025-01-01 10:00:00','leave'=>'2025-01-01 10:20:00','seconds'=>1200]]);
$second=$attendanceRow('two','person','2025-01-01 10:15:00','2025-01-01 10:30:00',900,[['join'=>'2025-01-01 10:15:00','leave'=>'2025-01-01 10:30:00','seconds'=>900]]);
$third=$attendanceRow('three','person','2025-01-01 10:40:00','2025-01-01 10:45:00',300,[['join'=>'2025-01-01 10:40:00','leave'=>'2025-01-01 10:45:00','seconds'=>300]]);
$overlap=array_replace($first,['seconds_attended'=>2100,'last_leave_at'=>$second['last_leave_at'],'intervals_json'=>json_encode(array_merge(json_decode($first['intervals_json'],true),json_decode($second['intervals_json'],true)))]);
ck(OpenSessionAttendance::summaries([$overlap])[0]['seconds_attended']===1800,'overlap inside one record counted once');
ck(OpenSessionAttendance::summaries([$overlap,$second])[0]['seconds_attended']===1800,'raw sum cannot inflate combined duration');
$shortRecord=array_replace($first,['seconds_attended'=>60]);
$uncertain=OpenSessionAttendance::summaries([$shortRecord,$third])[0];
ck($uncertain['duration_lower_bound']&&$uncertain['seconds_attended']===300,'contradictory 20-minute interval cannot inflate one reported minute plus five verified minutes');
$partial=array_replace($overlap,['seconds_attended'=>2160,'intervals_json'=>json_encode(array_merge(json_decode($overlap['intervals_json'],true),[['join'=>null,'leave'=>null,'seconds'=>60]]))]);
$uncertain=OpenSessionAttendance::summaries([$partial,$second])[0];
ck($uncertain['duration_lower_bound']&&$uncertain['seconds_attended']===1800,'unplaced time cannot inflate the verified multi-device lower bound');
$uncertain=OpenSessionAttendance::summaries([$partial])[0];
ck($uncertain['duration_lower_bound']&&$uncertain['seconds_attended']===1800,'a single incomplete multi-device record also displays a lower bound');
$alreadyUnioned=OpenSessionAttendance::summaries([array_replace($overlap,['seconds_attended'=>1800]),$third])[0];
ck($alreadyUnioned['seconds_attended']===2100&&!$alreadyUnioned['duration_lower_bound'],'already deduplicated provider total with returning visitor');
ck(OpenSessionAttendance::minutes(59,true)==='≥ 0.9'&&OpenSessionAttendance::minutes(59)==='1','lower bounds never round upwards');
$anonymous=$attendanceRow('four',null,null,null,300,[]);
$dedup=OpenSessionAttendance::summaries([$first,$second,$third,$anonymous]);
ck(count($dedup)===2&&$dedup[0]['seconds_attended']===2100&&!$dedup[0]['duration_lower_bound']&&$dedup[0]['first_join_at']==='2025-01-01 10:00:00'&&$dedup[0]['last_leave_at']==='2025-01-01 10:45:00','overlapping connections unioned and repeat arrival retained');
$dedup=OpenSessionAttendance::summaries([$first,array_replace($second,['intervals_json'=>null])]);
ck($dedup[0]['seconds_attended']===1200&&$dedup[0]['duration_lower_bound']&&OpenSessionAttendance::minutes(1200,true)==='≥ 20','incomplete multiple records labeled lower bound');
$att=new OpenSessionAttendance($s);
$strictDates=new GraphAvailability($config,function($url)use(&$badDate,$reports){
    if(str_contains($url,'login.microsoftonline.com'))return ['access_token'=>'mock-only'];
    if(str_contains($url,'?%24filter='))return ['value'=>[['id'=>'meeting']]];
    return ['value'=>[array_replace($reports[0],['meetingStartDateTime'=>$badDate])]];
});
foreach(['2027-02-30T10:00:00Z','2027-01-15T24:00:00Z','2027-01-15T10:00:00+15:00','2027-01-15T10:00:00+01:60'] as $badDate){
    try{$strictDates->attendance($a,$link,new DateTimeImmutable('2027-01-01'),new DateTimeImmutable('2028-01-01'));throw new LogicException('invalid report date accepted');}
    catch(GraphConnectionError $e){ck($e->getMessage()==='Ungültige Microsoft-Zeitdaten.','invalid report timestamp rejected, not normalized');}
}
deny(fn()=>$strictDates->attendance($a,$link,new DateTimeImmutable('2027-01-02'),new DateTimeImmutable('2027-01-01')),'reversed attendance interval rejected');
$ambiguous=true;deny(fn()=>$att->fetch((int)$ids[0]['id']),'ambiguous overlapping reports fail closed');$ambiguous=false;
$evil=true;deny(fn()=>$att->fetch((int)$ids[0]['id']),'foreign pagination denied');$evil=false;
// An overrun into the next occurrence of the same meeting must never
// be attributed to the first occurrence, even below SQL second precision.
$boundary=PortalStore::fromUtc($ids[1]['starts_at'])->format('Y-m-d\\TH:i:s');
foreach(['.2500000Z','.0000001+00:00'] as $fraction){
    $reports[0]['meetingEndDateTime']=$boundary.$fraction;
    try{
        $att->fetch((int)$ids[0]['id']);
        throw new RuntimeException('accepted a shared-link overrun '.$fraction);
    }catch(InvalidArgumentException $error){
        ck(str_contains($error->getMessage(),'überlappt mehrere Termine'),'reject fractional overrun '.$fraction);
    }
    ck(!$s->one('SELECT occurrence_id FROM open_session_reports WHERE occurrence_id=?',[$ids[0]['id']]),'ambiguous report not written');
}
$reports[0]['meetingEndDateTime']=$boundary.'.0000000Z';
ck($s->graph->attendance($a,$link,PortalStore::fromUtc($ids[1]['starts_at']),PortalStore::fromUtc($ids[1]['ends_at']))['start']==PortalStore::fromUtc($ids[1]['starts_at']),'exact boundary belongs only to next report');
$reports[0]=$reportFor(0);
$privacy=new PrivacyRetention($s);
$firstOccurrence=(int)$ids[0]['id'];$secondOccurrence=(int)$ids[1]['id'];
$privacy->hold('attendance',$firstOccurrence,true,'CI preserve evidence');
ck($att->fetch($firstOccurrence)===3,'first import adds evidence even when occurrence is already held');
$storedReport=fn($id)=>[$s->one('SELECT * FROM open_session_reports WHERE occurrence_id=?',[$id]),$s->rows('SELECT * FROM open_session_attendees WHERE occurrence_id=? ORDER BY record_key',[$id])];
$heldReport=$storedReport($firstOccurrence);$beforeRequests=count($requests);
$attendanceDetail=function(int $occurrence)use($s,$c):string{
    $plan=$s->one('SELECT plan_id FROM open_session_occurrences WHERE id=?',[$occurrence])['plan_id'];
    return $c->page('sessions','',false,['edit'=>(string)$plan,'occurrence'=>(string)$occurrence]);
};
$protectedUi=$attendanceDetail($firstOccurrence);
ck(str_contains($protectedUi,'Dieser Anwesenheitsbericht unterliegt einer Löschsperre.')&&str_contains($protectedUi,'data-confirm-blocked="Dieser Anwesenheitsbericht unterliegt einer Löschsperre."')&&str_contains($protectedUi,'disabled aria-describedby="attendance-refresh-protection"')&&!str_contains($protectedUi,'name="action" value="session_attendance"'),'held report detail explains blocked delete and disables refresh before submission');
deny(fn()=>$att->fetch($firstOccurrence),'held occurrence report cannot be overwritten by manual refresh');
deny(fn()=>$att->delete($firstOccurrence),'held occurrence report cannot be deleted');
ck(count($requests)===$beforeRequests&&$storedReport($firstOccurrence)===$heldReport,'occurrence hold blocks before external request and preserves exact local evidence');
$privacy->hold('attendance',$firstOccurrence,false);
ck(str_contains($attendanceDetail($firstOccurrence),'name="action" value="session_attendance"'),'release of occurrence hold restores refresh action');
$interval=$s->one('SELECT first_join_at,last_leave_at,intervals_json FROM open_session_attendees WHERE occurrence_id=? AND record_key=?',[$ids[0]['id'],hash('sha256','visitor')]);
ck($interval['first_join_at']===$ids[0]['starts_at']&&count(json_decode($interval['intervals_json'],true))===1,'actual Microsoft attendance interval archived');
ck($att->fetch((int)$ids[1]['id'])===3,'reused meeting link matched to correct occurrence');
ck($att->fetch($secondOccurrence)===3,'same report import idempotent');
$contact=Contacts::createOrFind($db,$org,'person@example.invalid','CI Participant');
$heldReport=$storedReport($secondOccurrence);
$privacy->hold('contact',$contact,true,'CI participant evidence');
$protectedUi=$attendanceDetail($secondOccurrence);
ck(str_contains($protectedUi,'Teilnehmer unterliegt einer Löschsperre.')&&str_contains($protectedUi,'data-confirm-blocked="Teilnehmer unterliegt einer Löschsperre."')&&!str_contains($protectedUi,'name="action" value="session_attendance"'),'held participant protection visible in actual report detail');
$beforeRequests=count($requests);
deny(fn()=>$att->fetch($secondOccurrence),'held participant prevents refresh of their attendance report');
deny(fn()=>$att->delete($secondOccurrence),'held participant prevents report deletion');
ck(count($requests)===$beforeRequests&&$storedReport($secondOccurrence)===$heldReport,'participant hold protects recorded identity, durations and intervals');
$privacy->hold('contact',$contact,false);
// A hold added after the external lookup but before the transaction commits
// must also stop replacement; the report should be byte-for-byte unchanged.
$duringRecords=function()use($privacy,$secondOccurrence){$privacy->hold('attendance',$secondOccurrence,true,'CI hold during Graph read');};
deny(fn()=>$att->fetch($secondOccurrence),'concurrent retention hold prevents committing refreshed report');
ck($storedReport($secondOccurrence)===$heldReport,'report unchanged when a hold is added during Graph request');
$privacy->hold('attendance',$secondOccurrence,false);
ck($att->fetch($secondOccurrence)===3,'authorized refresh works again after release of both holds');
// Fixture represents the persistent lock after policy-driven anonymization.
$s->run('INSERT INTO privacy_attendance_locked(organization_id,occurrence_id,fully_redacted) VALUES(?,?,1)',[$org,$secondOccurrence]);
try{
    $protectedUi=$attendanceDetail($secondOccurrence);
    ck(str_contains($protectedUi,'datenschutzbedingt bereinigt und darf nicht erneut importiert werden')&&str_contains($protectedUi,'disabled aria-describedby="attendance-refresh-protection"')&&!str_contains($protectedUi,'name="action" value="session_attendance"'),'anonymized report cannot expose a misleading active reimport button');
    deny(fn()=>$att->fetch($secondOccurrence),'direct reimport remains blocked independently of disabled control');
}finally{$s->run('DELETE FROM privacy_attendance_locked WHERE organization_id=? AND occurrence_id=?',[$org,$secondOccurrence]);}
$d=$r->data($f)['sessions'];
ck($d['total']['reports']===2&&$d['total']['missing']===0&&$d['total']['participations']===4&&$d['total']['identified']===1,'distinct email per meeting; repeat guests not merged');
ck($d['total']['repeat']===1&&$d['total']['unknown']===2,'repeat participants and unidentifiable visits separately counted');
ck(array_sum(array_column($d['groups']['month'],'sessions'))===2,'monthly session counts');
$person=array_values(array_filter($d['participants'],fn($p)=>$p['email']==='person@example.invalid'))[0];
ck(count($person['history'])===2&&$person['duration_lower_bound']&&$person['seconds']===2400,'individual participant history and conservative duration');
ck(array_column($person['history'],'date')===[$date,$next],'participant history starts with the latest documented meeting');
ck($d['participants'][0]['id']===$person['id'],'participant list prioritizes recurring guests');
$db->beginTransaction();
try{
    $s->run("UPDATE open_session_attendees SET display_name='CI New Name' WHERE occurrence_id=? AND email=?",[$secondOccurrence,'person@example.invalid']);
    $renamed=new Reporting($s);
    $visitors=$renamed->data($f)['sessions']['participants'];
    $current=array_values(array_filter($visitors,fn($v)=>$v['id']===$person['id']))[0];
    ck($current['name']==='CI New Name'&&$current['visits']===2&&$current['seconds']===$person['seconds'],'latest reported name without splitting visitors or changing time');
    ck(array_column($current['history'],'name')===['CI New Name','CI Participant'],'each occurrence keeps the attendee name reported for that date');
    $historyCsv=$renamed->csv('person',$f+['report_person'=>$person['id']]);
    ck(str_contains($historyCsv,'CI New Name')&&str_contains($historyCsv,'CI Participant'),'personal CSV preserves both names');
    foreach([[$firstOccurrence,'CI Participant','CI New Name'],[$secondOccurrence,'CI New Name','CI Participant']] as [$oid,$expected,$wrong]){
        $detailHtml=$renamed->render($f+['report_tab'=>'sessions','report_session'=>(string)$oid]);
        $detailCsv=$renamed->csv('attendance',$f+['occurrence'=>(string)$oid]);
        foreach([$detailHtml,$detailCsv] as $document)ck(str_contains($document,$expected)&&!str_contains($document,$wrong),'meeting report uses that occurrence identity only');
    }
}finally{$db->rollBack();}
$personCsv=$r->csv('person',$f+['report_person'=>$person['id']]);
$latestPos=strpos($personCsv,$date);$previousPos=strpos($personCsv,$next);
ck($latestPos!==false&&$previousPos!==false&&$latestPos<$previousPos,'personal export follows the same newest-first history');
$personDetail=$r->render($f+['report_tab'=>'participants','report_person'=>$person['id']]);
ck($r->detailTitle==='CI Participant'&&str_contains($personDetail,'Teilnehmerhistorie')&&str_contains($personDetail,'Besuchte Sprechstunden'),'participant detail accessible with correct identity and approved heading');
$visitId=(string)$ids[0]['id'];
$sessionQuery=$f+['report_tab'=>'sessions','report_session'=>$visitId];
$visitorQuery=$f+['report_tab'=>'participants','report_person'=>$person['id']];
ck(str_contains($personDetail,'report_session='.$visitId.'&amp;via_person='.$person['id']),'visitor timeline links carry the selected participant');
$viaHtml=$r->render($sessionQuery+['via_person'=>$person['id']]);
ck(str_contains($r->detailActions,'report_person='.$person['id'].'&amp;from='.$next)&&str_contains($viaHtml,'via_session='.$visitId),'meeting returns to the selected visitor and period');
ck(str_contains($viaHtml,'from_report=1&amp;via_person='.$person['id']),'session editor retains report origin');
$r->render($visitorQuery+['via_session'=>$visitId]);
ck(str_contains($r->detailActions,'report_session='.$visitId.'&amp;from='.$next),'participant detail returns to the selected meeting');
$r->render($visitorQuery+['via_session'=>'99999999']);
ck(str_contains($r->detailActions,'Zur Übersicht')&&!str_contains($r->detailActions,'99999999'),'unrelated session not linked');
$r->render($sessionQuery+['via_person'=>str_repeat('0',64)]);
ck(str_contains($r->detailActions,'Zur Übersicht')&&!str_contains($r->detailActions,'report_person='),'unavailable participant falls back to the report list');
ck(array_column($d['meetings'],'report_status')===['Importiert','Importiert'],'imported report status independent of appointment status');
$importList=$r->render($f+['report_tab'=>'sessions']);
ck(str_contains($importList,'Berichtsstatus')&&substr_count($importList,'data-status="importiert"')===2&&!str_contains($importList,'data-status="bericht fehlt"'),'successful imports appear in the same list without stale missing badges');
$importCsv=$r->csv('sessions',$f);
$localStamp=(new DateTimeImmutable($next))->format('d.m.Y').' 11:00 – 12:00';
ck(str_contains($importList,$localStamp)&&str_contains($personDetail,$localStamp),'planned local times in meeting and participant views');
foreach([$importCsv,$personCsv,$r->csv('attendance',$f+['occurrence'=>(string)$ids[0]['id']])] as $exported){
    $parsed=array_map(fn($line)=>str_getcsv($line,';','"',''),explode("\n",trim($exported)));
    ck(array_slice(array_shift($parsed),-3)===['Termin-ID','Beginn (UTC)','Ende (UTC)'],'export preserves existing columns and appends scheduled identity');
    ck(in_array([(string)$ids[0]['id'],$ids[0]['starts_at'],$ids[0]['ends_at']],array_map(fn($row)=>array_slice($row,-3),$parsed),true),'export connects exact occurrence to scheduled time independent of joins');
}
ck(substr_count($importCsv,'Importiert')===2&&!str_contains($importCsv,'Bericht fehlt'),'same CSV switches from missing to imported after actual local archive');

$meetingDetail=$r->render($f+['report_tab'=>'sessions','report_session'=>(string)$ids[0]['id']]);
ck(preg_match('~href="([^"]+)">Termin öffnen</a>~u',$meetingDetail,$link)===1,'meeting details link available');
parse_str(parse_url(html_entity_decode($link[1],ENT_QUOTES,'UTF-8'),PHP_URL_QUERY),$destination);
ck($destination['page']==='sessions'&&$destination['occurrence']===(string)$ids[0]['id']&&$destination['edit']===(string)$s->one('SELECT plan_id FROM open_session_occurrences WHERE id=?',[$ids[0]['id']])['plan_id'],'completed meeting opens correct read-only occurrence');
ck($destination['from_report']==='1'&&$destination['from']===$f['from']&&$destination['until']===$f['until'],'meeting link preserves selected report dates');
ck(str_contains($meetingDetail,'Termin &amp; Anwesenheitsbericht')&&str_contains($meetingDetail,'person@example.invalid')&&str_contains($meetingDetail,'report_person='),'meeting report detail links to participant journey');
ck(str_contains($meetingDetail,'Attendance page two')&&str_contains($meetingDetail,'Berichtsstatus')&&str_contains($meetingDetail,'Importiert')&&str_contains($meetingDetail,'Terminstatus'),'report detail shows actual landingpage and separate statuses');
ck($r->detailDescription===(new DateTimeImmutable($next))->format('d.m.Y').' · 11:00 – 12:00 Uhr','report heading shows correct local appointment time');
ck(str_contains($r->render($f+['report_tab'=>'participants','report_person'=>$person['id']]),'report_session='),'participant journey links back to corresponding meeting report');
deny(fn()=>(new Reporting($make($v)))->render($f+['report_tab'=>'sessions','report_session'=>(string)$ids[0]['id']]),'viewer cannot access individual attendance report');
deny(fn()=>$r->render($f+['report_tab'=>'sessions','report_session'=>'9999999']),'unknown or foreign meeting denied');

$topic=$s->db->prepare('INSERT INTO consultation_topics(organization_id,name,active) VALUES(?,?,1)');$topic->execute([$org,'Attendance subject']);$tid=(int)$s->db->lastInsertId();
$pid=$s->one('SELECT plan_id FROM open_session_occurrences WHERE id=?',[$ids[0]['id']])['plan_id'];$s->run('INSERT INTO open_session_topics(plan_id,topic_id) VALUES(?,?)',[$pid,$tid]);
ck($r->data($f+['topic_filter'=>(string)$tid])['sessions']['total']['past']===1,'session subject filter');
ck($r->filters(['year'=>'2028'])['from']==='2028-01-01'&&$r->filters(['year'=>'2028'])['until']==='2028-12-31','year filter leap year');
ck(count($d['participants'])===3,'one recurring identified participant and two anonymous guests');
ck($r->data(['year'=>'all'])['sessions']['total']['reports']===2,'all-year report retains historical records');
ck(str_contains($r->csv('participants',$f),'person@example.invalid'),'administrator participant CSV');
ck(str_contains($r->csv('person',$f+['report_person'=>$person['id']]),'person@example.invalid'),'administrator individual history CSV');
ck(str_contains($r->csv('attendance',$f+['occurrence'=>(string)$ids[0]['id']]),'person@example.invalid'),'administrator attendance report CSV for one occurrence');
foreach(['participants','person','attendance'] as $export)deny(fn()=>(new Reporting($make($v)))->csv($export,$f+['report_person'=>$person['id'],'occurrence'=>(string)$ids[0]['id']]),'viewer personal CSV denied: '.$export);
deny(fn()=>$r->csv('attendance',$f+['occurrence'=>'9999999']),'unknown or foreign occurrence CSV denied');

ck(!str_contains($r->csv('sessions',$f),'person@example.invalid'),'aggregate export excludes personal attendee data');
ck((new Reporting($make($v)))->data($f)['sessions']['participants']===[],'viewer sees aggregates only');
deny(fn()=>(new OpenSessionAttendance($make($v)))->fetch((int)$ids[0]['id']),'viewer cannot retrieve attendance');
foreach($requests as [$url,$body])if(str_starts_with($url,'https://graph.microsoft.com/'))ck($body==='','artifact requests are GET only');
ck(str_contains($r->render($f),'CI Participant'),'administrator participant history displayed');
$planId=$s->one('SELECT plan_id FROM open_session_occurrences WHERE id=?',[$ids[0]['id']])['plan_id'];
$detail=$c->page('sessions','',false,['edit'=>(string)$planId,'occurrence'=>(string)$ids[0]['id']]);
ck(preg_match('~href="([^"]+)">Zur Auswertung</a>~',$detail,$match)===1,'direct report link available');
parse_str(parse_url(html_entity_decode($match[1]),PHP_URL_QUERY),$query);
ck($query['page']==='reports'&&$query['report_tab']==='sessions'&&(int)$query['report_session']===(int)$ids[0]['id']&&str_contains($r->render($query),'person@example.invalid'),'open exact report from occurrence without restricting history to one day');
ck(str_contains($detail,'Teilnehmer dieser Sprechstunde')&&str_contains($detail,'CI Participant'),'individual meeting displays identified attendees');
ck(substr_count($detail,'person@example.invalid')===1,'individual meeting deduplicates identity and excludes organizer');
$att->delete((int)$ids[0]['id']);
ck($r->data($f)['sessions']['total']['missing']===0&&count($r->data($f)['sessions']['meetings'])===2,'local deletion preserves occurrences and is not an outstanding import');
ck(!$s->one('SELECT occurrence_id FROM open_session_attendees WHERE occurrence_id=?',[$ids[0]['id']]),'personal attendance rows deleted');
$afterDelete=$r->data($f)['sessions'];
ck($afterDelete['total']['deleted']===1&&array_sum(array_column($afterDelete['groups']['type'],'missing'))===0,'deleted report excluded from outstanding reports');
ck(str_contains($r->render($f+['report_tab'=>'sessions']),'data-status="gelöscht"')&&str_contains($r->csv('sessions',$f),'Gelöscht'),'report list and CSV distinguish manual deletion');
ck(str_contains($r->render($query),'Kein automatischer Wiederimport')&&!str_contains($r->detailActions,'report_attendance'),'deleted detail does not offer personal CSV');
ck($att->fetch((int)$ids[0]['id'])===3&&$r->data($f)['sessions']['total']['deleted']===0,'explicit reimport restores report status');
// Two independent organizations may connect the same Teams organizer. Only
// the original occurrence owns the unique report, even when the caller can read it.
$db->exec("INSERT INTO organizations(name,timezone) VALUES('Second archive CI','Europe/Berlin')");
$org2=(int)$db->lastInsertId();
$admin2=Users::create($db,$org2,'archive-other-org@example.invalid','CI-open-only-password-123!','administrator');
$otherStore=new PortalStore($db,$org2,['id'=>$admin2,'organization_id'=>$org2,'email'=>'archive-other-org@example.invalid','roles'=>PortalAuth::roles($db,$admin2),'session_version'=>PortalAuth::version($db,$admin2)]);
$otherStore->setModules(PortalStore::MODULES);
(new PortalController($otherStore))->act('profile',['profile_revision'=>renderedProfileRevision($otherStore,$admin2),'id'=>(string)$admin2,'name'=>'Host CI','email'=>'','phone'=>'','bio'=>'','published'=>'1']);
$otherType=ConsultationTypes::create($db,$org2,'Second archive',60);
$otherStore->saveLanding($otherType,$base+['open_settings'=>array_replace($fields,['host'=>(string)$admin2,'first'=>$next,'last'=>$next])],true,0);
$otherId=(int)$otherStore->one('SELECT o.id FROM open_session_occurrences o JOIN open_session_plans p ON p.id=o.plan_id WHERE p.organization_id=?',[$org2])['id'];
$otherConfig=array_replace($config,['mailboxes'=>[$admin2=>'host@example.invalid'],'mailbox_users'=>[$admin2=>$config['mailbox_users'][$a]]]);
$seenRecords=false;
$otherStore->graph=new GraphAvailability($otherConfig,function($url,$headers,$body)use($reports,$records,&$seenRecords){
    if(str_contains($url,'login.microsoftonline.com'))return ['access_token'=>'mock-only'];
    if(str_contains($url,'?%24filter='))return ['value'=>[['id'=>'meeting']]];
    if(str_ends_with($url,'/attendanceReports'))return ['value'=>[$reports[0]]];
    if(str_ends_with($url,'/attendanceRecords')){$seenRecords=true;return ['value'=>$records];}
    throw new LogicException('Unexpected URL');
});
$ownerSnapshot=$storedReport($firstOccurrence);
try{
    (new OpenSessionAttendance($otherStore))->fetch($otherId);
    throw new RuntimeException('Cross-organization report duplicate accepted');
}catch(InvalidArgumentException $e){
    ck($seenRecords&&str_contains($e->getMessage(),'anderen Termin')&&$e->getPrevious() instanceof PDOException,'database collision rejects duplicate report assignment after Graph read');
}
ck($storedReport($firstOccurrence)===$ownerSnapshot&&$storedReport($otherId)===[null,[]],'duplicate report preserves owner and leaves no foreign participants');
echo "Attendance: $n checks PASS\n";
