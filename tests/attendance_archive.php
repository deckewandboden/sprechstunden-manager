<?php
declare(strict_types=1);
require_once __DIR__.'/profile_revision_fixture.php';
require dirname(__DIR__).'/app/bootstrap.php';
require dirname(__DIR__).'/app/PortalController.php';
use SprechstundenManager\{PortalStore,PortalAuth,PortalController,PortalDenied,OpenSessionPlans,OpenSessionAttendance,GraphAvailability,GraphConnectionError,ConsultationTypes,Users,Reporting};
$db=SprechstundenManager\database(['dsn'=>getenv('TEST_DSN'),'username'=>getenv('TEST_DB_USER'),'password'=>getenv('TEST_DB_PASSWORD')]);
if($db->query('SELECT DATABASE()')->fetchColumn()!=='sm_test')throw new RuntimeException('CI only');
$n=0;function ck($v,$msg){global $n;if(!$v)throw new RuntimeException('FAIL '.$msg);echo 'PASS '.(++$n).' '.$msg.PHP_EOL;}
function deny(callable $f,string $msg){try{$f();}catch(InvalidArgumentException|PortalDenied|GraphConnectionError){ck(true,$msg);return;}throw new RuntimeException('FAIL accepted '.$msg);}
$db->exec("INSERT INTO organizations(name,timezone) VALUES('Archive CI','Europe/Berlin')");$org=(int)$db->lastInsertId();
$a=Users::create($db,$org,'archive-ci-admin@example.invalid','CI-open-only-password-123!','administrator');
$v=Users::create($db,$org,'archive-ci-viewer@example.invalid','CI-open-only-password-123!','viewer');
$make=fn($id)=>new PortalStore($db,$org,['id'=>$id,'organization_id'=>$org,'email'=>'test@example.invalid','roles'=>PortalAuth::roles($db,$id),'session_version'=>PortalAuth::version($db,$id)]);
$s=$make($a);$s->setModules(PortalStore::MODULES);
$c=new PortalController($s);$c->act('profile',['profile_revision'=>renderedProfileRevision($s,$a),'id'=>(string)$a,'name'=>'Host CI','email'=>'','phone'=>'','bio'=>'','published'=>'1']);
$type=ConsultationTypes::create($db,$org,'Archive CI',60);
$yesterday=new DateTimeImmutable('yesterday',new DateTimeZone('Europe/Berlin'));$date=$yesterday->format('Y-m-d');$next=$yesterday->modify('-1 day')->format('Y-m-d');
$link='https://teams.microsoft.com/l/meetup-join/mock-only';
$base=['title'=>'Attendance page','intro'=>'CI','privacy'=>'https://example.invalid/privacy','imprint'=>'https://example.invalid/imprint','sections'=>['appointment']];
$fields=['enabled'=>'1','host'=>(string)$a,'first'=>$date,'last'=>$date,'start'=>'11:00','end'=>'12:00','repeat'=>'once','format'=>'online','place'=>'','link'=>$link,'exceptions'=>''];
$page=$s->saveLanding($type,$base+['open_settings'=>$fields],true,0);

$plan=(int)$s->one('SELECT id FROM open_session_plans WHERE organization_id=?',[$org])['id'];
$s->run('DELETE FROM open_session_occurrences WHERE plan_id=?',[$plan]);
$config=['tenant_id'=>'00000000-0000-0000-0000-000000000001','client_id'=>'00000000-0000-0000-0000-000000000002','client_secret'=>'fixture-only','mailboxes'=>[$a=>'host@example.invalid'],'mailbox_users'=>[$a=>'00000000-0000-0000-0000-000000000003']];
$response=null;$visible=[];$calls=0;$fail=false;$during=null;
$transport=function($url,$headers,$body)use(&$response,&$visible,&$calls,&$fail,&$during){
    $calls++;
    if(str_contains($url,'login.microsoftonline.com'))return ['access_token'=>'mock-only'];
    if($body!=='')throw new LogicException('Unexpected write');
    if($fail)throw new GraphConnectionError('Simulierter Graph-Fehler');
    if(str_contains($url,'?%24filter='))return ['value'=>[['id'=>'same-meeting']]];
    if(str_ends_with($url,'/attendanceReports'))return ['value'=>array_slice(array_reverse($visible),0,50)];
    if(str_ends_with($url,'/attendanceRecords')){
        if($response!==null)return $response;
        if($during){$f=$during;$during=null;$f();}
        return ['value'=>[['id'=>'same-person','role'=>'Attendee','emailAddress'=>'history@example.invalid','identity'=>['displayName'=>'Archive History'],'totalAttendanceInSeconds'=>1200]]];
    }
    throw new LogicException('Unexpected URL');
};
$s->graph=new GraphAvailability($config,$transport);
$workerStore=new PortalStore($db,$org,null,new GraphAvailability($config,$transport));
$worker=new OpenSessionAttendance($workerStore);$archive=new OpenSessionAttendance($s);
$insert=function(int $i)use($s,$plan,&$visible,$yesterday){
    $d=$yesterday->modify('-100 days')->modify("+$i days")->setTime(11,0);
    $e=$d->modify('+1 hour');
    $s->run('INSERT INTO open_session_occurrences(plan_id,local_date,starts_at,ends_at) VALUES(?,?,?,?)',[$plan,$d->format('Y-m-d'),PortalStore::utc($d),PortalStore::utc($e)]);
    $id=$s->id();
    $visible[]=['id'=>'report-'.$i,'meetingStartDateTime'=>$d->format(DATE_ATOM),'meetingEndDateTime'=>$e->format(DATE_ATOM)];
    return $id;
};
$first=$insert(0);
ck(!$archive->enabled()&&$worker->run()['imported']===0&&$calls===0,'disabled by default, no Graph call');
deny(fn()=>(new OpenSessionAttendance($make($v)))->configure(true),'viewer cannot enable automatic archive');
deny(fn()=>$archive->run(),'logged-in user cannot execute internal worker');
$c->act('attendance_archive_enable',[]);
ck($archive->enabled(),'admin action enables archive');
$s->setModule('reminders',false);
ck($worker->run()['imported']===1,'first meeting archived independent of reminders');
$archiveIds=[$first];
for($i=1;$i<55;$i++){
    $last=$insert($i);
    $archiveIds[]=$last;
    if($i===2){
        // Two simultaneous devices, followed by a separate five-minute visit.
        // This report will rotate out of the provider window before the export.
        $baseTime=new DateTimeImmutable($visible[$i]['meetingStartDateTime']);
        $device=static function(string $id,int $start,int $minutes)use($baseTime):array{
            $join=$baseTime->modify("+$start minutes");
            return ['id'=>$id,'role'=>'Attendee','emailAddress'=>'history@example.invalid',
                'identity'=>['displayName'=>'Archive History'],'totalAttendanceInSeconds'=>$minutes*60,
                'attendanceIntervals'=>[['joinDateTime'=>$join->format(DATE_ATOM),
                    'leaveDateTime'=>$join->modify("+$minutes minutes")->format(DATE_ATOM),'durationInSeconds'=>$minutes*60]]];
        };
        $response=['@odata.count'=>3,'value'=>[$device('desktop',0,10),$device('mobile',5,10),$device('rejoin',20,5)]];
    }
    if($worker->run()['imported']!==1)throw new RuntimeException('FAIL automatic import '.$i);
    $response=null;
}
ck(count(array_slice(array_reverse($visible),0,50))===50,'provider returns only latest 50 reports');
$stored=fn()=>(int)$s->one('SELECT COUNT(*) n FROM open_session_reports r JOIN open_session_occurrences o ON o.id=r.occurrence_id WHERE o.plan_id=?',[$plan])['n'];
ck($stored()===55&&$s->one('SELECT occurrence_id FROM open_session_reports WHERE occurrence_id=?',[$first])!==null,'55 archived reports including inaccessible oldest report');
$before=$calls;ck($worker->run()['imported']===0&&$calls===$before,'already archived reports never automatically fetched again');
$f=['from'=>$yesterday->modify('-101 days')->format('Y-m-d'),'until'=>$yesterday->format('Y-m-d')];
$selects=static fn():int=>(int)$db->query("SHOW SESSION STATUS LIKE 'Com_select'")->fetchColumn(1);
$before=$selects();
$data=(new Reporting($s))->data($f)['sessions'];
ck($selects()-$before<55,'annual report avoids a separate SELECT for every archived meeting');
ck($data['total']['reports']===55&&$data['total']['participations']===55&&$data['total']['identified']===1,'historical statistics use complete local report archive');
ck(count($data['participants'])===1&&$data['participants'][0]['visits']===55,'participant history across all 55 occurrences');
$historyReport=new Reporting($s);
$historyFilter=$f+['report_tab'=>'participants','report_person'=>$data['participants'][0]['id']];
$historyCalls=$calls;
$historyHtml=$historyReport->render($historyFilter);
preg_match_all('/[?&](?:amp;)?report_session=([0-9]+)&amp;via_person=/',$historyHtml,$historyLinks);
$recentFirst=array_reverse($archiveIds);
ck(array_map('intval',$historyLinks[1])===$recentFirst,'all 55 history links point to the exact archived occurrences in reverse order');
$historyCsv=$historyReport->csv('person',$historyFilter);
$visitLines=array_map(static fn($line)=>str_getcsv($line,';','"',''),preg_split('/\r?\n/',trim($historyCsv)));
array_shift($visitLines);
ck(count($visitLines)===55&&array_map('intval',array_column($visitLines,11))===$recentFirst,'CSV includes all visits in the same order as the participant view');
ck(array_sum(array_column($visitLines,8))===66000&&$data['participants'][0]['seconds']===66000,'overlapping connections count once and a separate rejoin counts towards the duration');
ck($visitLines[52][6]===PortalStore::utc($baseTime)&&$visitLines[52][7]===PortalStore::utc($baseTime->modify('+25 minutes'))&&(int)$visitLines[52][8]===1200,'archived rejoin retains first arrival, last departure and net attendance');
$oldestCsv=$historyReport->csv('attendance',$f+['occurrence'=>(string)$first]);
ck(substr_count($oldestCsv,'history@example.invalid')===1&&$calls===$historyCalls,'oldest attendance, participant history and CSV load without Graph access');
$snapshot=fn()=>$s->one('SELECT r.*,a.* FROM open_session_reports r JOIN open_session_attendees a ON a.occurrence_id=r.occurrence_id WHERE r.occurrence_id=?',[$last]);
$original=$snapshot();
deny(fn()=>$archive->fetch($first),'refresh outside rotating Graph window rejected');
ck((new Reporting($s))->data($f)['sessions']['total']['participations']===55,'oldest participation still available after failed manual refresh');
$response=['value'=>[]];
deny(fn()=>$archive->fetch($last),'empty refresh cannot erase existing participants');
$response=['@odata.count'=>2,'value'=>[['id'=>'other','role'=>'Attendee','totalAttendanceInSeconds'=>20]]];
deny(fn()=>$archive->fetch($last),'truncated collection cannot replace archived records');
ck($original!==null&&$original===$snapshot(),'rejected refresh preserves meeting and attendee data');
$response=null;
$during=function()use($archive,$last){ck($archive->fetch($last)===1,'concurrent report refresh completes');};
deny(fn()=>$archive->fetch($last),'older response cannot overwrite a concurrent refresh');
$origin=$f+['from_report'=>'1','type_filter'=>(string)$type,'advisor_filter'=>(string)$a,'report_session'=>'999','page'=>'foreign'];
$back=(new Reporting($s))->occurrenceReturn($first,$origin);
parse_str(parse_url($back,PHP_URL_QUERY),$args);
ck($args['page']==='reports'&&$args['report_session']===(string)$first&&$args['from']===$f['from']&&$args['until']===$f['until']&&$args['advisor_filter']===(string)$a&&$args['type_filter']===(string)$type,'oldest local meeting retains report scope and ignores submitted destinations');
ck((new Reporting($make($v)))->occurrenceReturn($first,$origin)===null,'viewer cannot acquire attendance details via return state');
$retry=$insert(55);
$guest=['id'=>'guest-1','role'=>'Attendee','totalAttendanceInSeconds'=>20];
$response=['@odata.count'=>2,'value'=>[$guest,$guest]];
deny(fn()=>$archive->fetch($retry),'duplicate ID must not disguise a missing record during initial import');
ck($stored()===55,'duplicate response does not mark import complete');
$visible[55]['totalParticipantCount']=1;
$response=['value'=>[]];
deny(fn()=>$archive->fetch($retry),'positive headcount with zero raw records cannot be archived as complete');
ck($stored()===55,'incomplete first response remains eligible for automatic import');
$response=null;$fail=true;
ck($worker->run()['pending']===1&&$stored()===55,'provider error is not recorded as zero attendance');
$state=$s->one('SELECT state,attempts,next_attempt_at FROM open_session_attendance_state WHERE occurrence_id=?',[$retry]);
ck($state['state']==='retry'&&(int)$state['attempts']===1&&$state['next_attempt_at']>gmdate('Y-m-d H:i:s'),'retry state and backoff stored');
$before=$calls;ck($worker->run()['pending']===0&&$calls===$before,'retry backoff respected');
$status=$archive->status();
ck($status['result']==='pending'&&$status['waiting']===1&&$status['retry']===1,'quiet cron run keeps pending status during retry backoff');
$s->run('UPDATE open_session_attendance_state SET next_attempt_at=UTC_TIMESTAMP()-INTERVAL 1 MINUTE WHERE occurrence_id=?',[$retry]);
$fail=false;ck($worker->run()['imported']===1&&$stored()===56,'retry recovers missing report');
$status=$archive->status();
ck($status['result']==='ok'&&$status['waiting']===0&&$status['retry']===0,'archive reports success only after backlog cleared');
$known=['id'=>'same-person','role'=>'Attendee','emailAddress'=>'history@example.invalid','identity'=>['displayName'=>'Archive History'],'totalAttendanceInSeconds'=>1200];
foreach([[$guest],[$guest,['id'=>'guest-2']+$guest]] as $replacement){
    $response=['@odata.count'=>count($replacement),'value'=>$replacement];
    deny(fn()=>$archive->fetch($retry),'same or greater count cannot mask a missing prior attendee');
    ck($s->one('SELECT email FROM open_session_attendees WHERE occurrence_id=?',[$retry])['email']==='history@example.invalid','original identity retained after incomplete refresh');
}
$identitySnapshot=static fn()=>[
    $s->one('SELECT * FROM open_session_reports WHERE occurrence_id=?',[$retry]),
    $s->rows('SELECT * FROM open_session_attendees WHERE occurrence_id=? ORDER BY record_key',[$retry])
];
$identified=$identitySnapshot();
foreach([null,[],['displayName'=>'  '],['displayName'=>null]] as $identity){
    $response=['@odata.count'=>2,'value'=>[['identity'=>$identity]+$known,$guest]];
    deny(fn()=>$archive->fetch($retry),'a larger partial response cannot erase an archived display name');
    ck($identitySnapshot()===$identified,'missing name leaves archive, original receipt and retention clock unchanged');
}
$response=['@odata.count'=>1,'value'=>[['identity'=>['displayName'=>'Archive History corrected']]+$known]];
ck($archive->fetch($retry)===1&&$identitySnapshot()[1][0]['display_name']==='Archive History corrected','complete name correction remains possible');
$response=['@odata.count'=>1,'value'=>[$known]];
ck($archive->fetch($retry)===1,'restore complete identified fixture');
$identified=$identitySnapshot();
foreach(['','invalid','other@example.invalid'] as $mail){
    $response=['@odata.count'=>2,'value'=>[['emailAddress'=>$mail]+$known,$guest]];
    deny(fn()=>$archive->fetch($retry),'stable record ID cannot silently remove or reassign a known participant');
    ck($identitySnapshot()===$identified,'identity conflict leaves receipt, guests and prior attendance intact');
}
$response=['@odata.count'=>1,'value'=>[['emailAddress'=>' HISTORY@EXAMPLE.INVALID ']+$known]];
ck($archive->fetch($retry)===1&&$identitySnapshot()===$identified,'normalized address remains the same participant');
$meeting=new DateTimeImmutable($visible[array_key_last($visible)]['meetingStartDateTime']);
$interval=static fn(int $offset)=>['joinDateTime'=>$meeting->modify("+$offset minutes")->format(DATE_ATOM),'leaveDateTime'=>$meeting->modify('+'.($offset+10).' minutes')->format(DATE_ATOM),'durationInSeconds'=>600];
$known['attendanceIntervals']=[$interval(20),$interval(0)];
$response=['@odata.count'=>3,'value'=>[$known,$guest,['id'=>'guest-2']+$guest]];
ck($archive->fetch($retry)===3,'different anonymous guest IDs remain separate');
$originalGuests=$response;
$response['value'][1]['identity']=['displayName'=>'Gast mit Namen'];
ck($archive->fetch($retry)===3,'guest name can be added to an unnamed record');
$namedGuest=$identitySnapshot();
$response=$originalGuests;
deny(fn()=>$archive->fetch($retry),'partial refresh cannot erase a guest display name');
ck($identitySnapshot()===$namedGuest,'guest snapshot intact after name loss');
$response['value'][1]['identity']=['displayName'=>'Nicht identifizierter Gast'];
ck($archive->fetch($retry)===3,'explicitly supplied guest label is a valid correction');
$response=$originalGuests;
$s->run('UPDATE open_session_reports SET received_at=meeting_end WHERE occurrence_id=?',[$retry]);
$response['value']=array_reverse($response['value']);
ck($archive->fetch($retry)===3&&$s->one('SELECT occurrence_id FROM open_session_reports WHERE occurrence_id=? AND received_at=meeting_end',[$retry]),'reordered guests preserve receipt date');
$response['value'][2]['attendanceIntervals']=array_reverse($known['attendanceIntervals']);
$storedIntervals=static fn()=>json_decode($s->one("SELECT intervals_json FROM open_session_attendees WHERE occurrence_id=? AND email='history@example.invalid'",[$retry])['intervals_json'],true,16,JSON_THROW_ON_ERROR);
$chronological=$storedIntervals();
ck(count($chronological)===2&&$chronological[0]['join']<$chronological[1]['join'],'multiple visits stored chronologically');
$historical=json_encode(array_reverse($chronological),JSON_THROW_ON_ERROR);
$s->run("UPDATE open_session_attendees SET intervals_json=? WHERE occurrence_id=? AND email='history@example.invalid'",[$historical,$retry]);
ck($archive->fetch($retry)===3&&$storedIntervals()===array_reverse($chronological)&&$s->one('SELECT occurrence_id FROM open_session_reports WHERE occurrence_id=? AND received_at=meeting_end',[$retry]),'reordered visits preserve historical rows and retention clock');
$response['value'][2]['attendanceIntervals'][1]=$interval(25);
ck($archive->fetch($retry)===3&&$storedIntervals()[1]['join']!==$chronological[1]['join']&&$s->one('SELECT occurrence_id FROM open_session_reports WHERE occurrence_id=? AND received_at>meeting_end',[$retry]),'corrected visit updates report with unchanged total duration');
$s->run('UPDATE open_session_reports SET received_at=meeting_end WHERE occurrence_id=?',[$retry]);
$completeResponse=$response;
$beforeVisits=$storedIntervals();
foreach(['missing','empty','short','duplicate','duplicateWithCorrection','paddedDuplicates','joinDateTime','leaveDateTime'] as $loss){
    $response=$completeResponse;
    if($loss==='missing')unset($response['value'][2]['attendanceIntervals']);
    elseif($loss==='empty')$response['value'][2]['attendanceIntervals']=[];
    elseif($loss==='short')array_pop($response['value'][2]['attendanceIntervals']);
    elseif(in_array($loss,['duplicate','duplicateWithCorrection','paddedDuplicates'],true)){
        $visit=$response['value'][2]['attendanceIntervals'][0];
        $response['value'][2]['attendanceIntervals']=[$visit,$visit];
        if($loss==='duplicateWithCorrection')$response['value'][2]['attendanceIntervals'][1]['durationInSeconds']=599;
        if($loss==='paddedDuplicates')$response['value'][2]['attendanceIntervals'][]=$visit;
    }
    else $response['value'][2]['attendanceIntervals'][0][$loss]=null;
    deny(fn()=>$archive->fetch($retry),'incomplete visit details rejected '.$loss);
    ck($beforeVisits===$storedIntervals()&&$s->one('SELECT occurrence_id FROM open_session_reports WHERE occurrence_id=? AND received_at=meeting_end',[$retry]),'archive and retention clock intact '.$loss);
}
$response=$completeResponse;
$response['value'][0]['totalAttendanceInSeconds']=25;
ck($archive->fetch($retry)===3&&$s->one('SELECT occurrence_id FROM open_session_reports WHERE occurrence_id=? AND received_at>meeting_end',[$retry]),'corrected duration is new data');
$response=['value'=>[$guest]];
deny(fn()=>$archive->fetch($retry),'nonempty partial response cannot erase previous guests');
ck(count($s->rows('SELECT record_key FROM open_session_attendees WHERE occurrence_id=?',[$retry]))===3,'original participant and both guest records preserved');
$response=null;
// A browser tab opened before deletion must not be able to undo that deletion.
$archiveForm=static function(string $intent)use($s,$last,$plan):array{
    $state=$s->one('SELECT revision FROM open_session_attendance_state WHERE occurrence_id=?',[$last]);
    return ['id'=>(string)$plan,'occurrence'=>(string)$last,'archive_revision'=>(string)$state['revision'],'archive_intent'=>$intent];
};
$staleFetch=$archiveForm('fetch');
$archive->delete($last);
$before=$calls;
$restoreForm=$archiveForm('restore');
foreach([$staleFetch,$archiveForm('fetch'),array_replace($restoreForm,['id'=>(string)($plan+1)]),array_diff_key($restoreForm,['archive_revision'=>1])] as $rejected){
    try{$c->act('session_attendance',$rejected);throw new RuntimeException('Stale archive request accepted');}
    catch(\SprechstundenManager\StaleAttendanceReport $e){ck($calls===$before&&$stored()===55,'stale or mismatched import rejected before Graph');}
}
$before=$calls;ck($worker->run()['imported']===0&&$calls===$before&&$stored()===55,'deleted report not resurrected by cron');
$c->act('session_attendance',$restoreForm);
ck($stored()===56,'explicit admin reimport restores report');
$before=$calls;
deny(fn()=>$c->act('session_attendance',$restoreForm),'cannot replay a completed restoration');
ck($before===$calls,'restore replay made no network request');
$new=$insert(56);
$during=fn()=>$archive->configure(false);
ck($worker->run()['pending']===1&&$stored()===56&&!$archive->enabled(),'disable during Graph request prevents stale write');
$before=$calls;ck($worker->run()['imported']===0&&$calls===$before,'disabled archive no calls');
$archive->configure(true);
$s->setModule('integrations',false);
$before=$calls;ck($worker->run()['imported']===0&&$calls===$before,'disabled integrations no calls');
$s->setModule('integrations',true);
ck($worker->run()['imported']===1&&$stored()===57,'resume imports missing report');
$workerStore->graph=null;
$before=$calls;ck($worker->run()['imported']===0&&$calls===$before,'no network when Graph mapping unavailable');
ck($archive->status()['result']==='unmapped','missing Graph mapping visible in admin archive status');
ck(str_contains((new Reporting($s))->render($f),'Archivierung deaktivieren'),'admin sees archive control');
ck(!str_contains((new Reporting($make($v)))->render($f),'Archivierung deaktivieren'),'viewer does not see archive control');
$workerStore->graph=new GraphAvailability($config,$transport);
$legacy=$insert(57);
$s->audit('open_session.attendance_deleted','open_session_occurrence',$legacy);
// Re-execute restart-safe migration statements to simulate an upgrade from pre-archive deletion history.
foreach(explode(';',file_get_contents(dirname(__DIR__).'/database/migrations/022_attendance_archive.sql')) as $sql)if(trim($sql)!=='')$db->exec($sql);
ck($s->one('SELECT state FROM open_session_attendance_state WHERE occurrence_id=?',[$legacy])['state']==='deleted','previously deleted reports protected during migration');
$before=$calls;ck($worker->run()['imported']===0&&$calls===$before&&$stored()===57,'historical deletion never reimported automatically');
// Automatic Graph links are stored per occurrence, not in the plan's manual link field.
$graphConfig=OpenSessionPlans::config($s->one('SELECT config_json FROM open_session_plans WHERE id=?',[$plan]));
$graphConfig['meeting_mode']='graph';$graphConfig['link']='';
$s->run("INSERT INTO open_session_plans(organization_id,type_id,page_id,advisor_id,status,config_json) VALUES(?,?,?,?,'planned',?)",[$org,$type,$page,$a,json_encode($graphConfig,JSON_THROW_ON_ERROR)]);
$graphPlan=$s->id();
$insertGraph=function(int $days,int $organizer,bool $locked=false)use($s,$org,$graphPlan,$yesterday,&$visible){
    $start=$yesterday->modify("-$days days")->setTime(11,0);$end=$start->modify('+1 hour');
    $s->run('INSERT INTO open_session_occurrences(plan_id,local_date,starts_at,ends_at) VALUES(?,?,?,?)',[$graphPlan,$start->format('Y-m-d'),PortalStore::utc($start),PortalStore::utc($end)]);
    $id=$s->id();$url='https://teams.microsoft.com/l/meetup-join/mock-only-auto';
    $s->run("INSERT INTO open_session_graph_events(occurrence_id,organization_id,advisor_id,mapping_key,transaction_id,event_id,join_url,state) VALUES(?,?,?,?,?,?,?,'synced')",[$id,$org,$organizer,$s->graph->calendarIdentity($organizer)??str_repeat('a',64),'00000000-0000-0000-0000-000000000004','mock-event-'.$id,$url]);
    if($locked)$s->run('INSERT INTO privacy_attendance_locked(organization_id,occurrence_id,fully_redacted) VALUES(?,?,1)',[$org,$id]);
    $visible[]=['id'=>'graph-report-'.$id,'meetingStartDateTime'=>$start->format(DATE_ATOM),'meetingEndDateTime'=>$end->format(DATE_ATOM)];
    return $id;
};
// Enough older unusable records to fill a full batch unless the worker filters them before LIMIT.
for($days=35;$days>=24;$days--)$insertGraph($days,$v);
$privacyLocked=$insertGraph(22,$a,true);
$autoGraph=$insertGraph(20,$a);
ck($archive->status()['waiting']===1,'archive monitor counts actual automatic Graph link and excludes stale organizers and privacy locks');
ck($worker->run()['imported']===1&&$s->one('SELECT occurrence_id FROM open_session_reports WHERE occurrence_id=?',[$autoGraph])!==null,'automatic Graph occurrence archived despite earlier unusable meetings');
$before=$calls;ck($archive->status()['waiting']===0&&$worker->run()['imported']===0&&$calls===$before&&!$s->one('SELECT occurrence_id FROM open_session_reports WHERE occurrence_id=?',[$privacyLocked]),'monitor and worker agree after import; no repeat request for privacy-locked or mismatched Graph meetings');
for($i=84;$i<95;$i++)$insert($i);
$batch=$worker->run();
$status=$archive->status();
ck($batch['imported']===10&&$batch['pending']===0&&$status['result']==='pending'&&$status['waiting']===1,'batch limit keeps remaining meeting visible despite ten successful imports');
ck($worker->run()['imported']===1&&$archive->status()['result']==='ok'&&$archive->status()['waiting']===0,'next batch clears backlog');
// A privacy cleanup may finish while Graph is streaming an older report.
$privacy=new SprechstundenManager\PrivacyRetention($s);
$privacy->save(array_replace($privacy->policy()['rules'],['attendance'=>30]),false);
$s->run('UPDATE open_session_reports SET received_at=meeting_end WHERE occurrence_id=?',[$last]);
$beforeCheck=$snapshot();
$revision=fn()=>(int)$s->one('SELECT revision FROM open_session_attendance_state WHERE occurrence_id=?',[$last])['revision'];
$beforeRevision=$revision();
ck($archive->fetch($last)===1&&$beforeCheck===$snapshot(),'unchanged Teams response preserves original receipt and participant data');
ck($revision()===$beforeRevision+1,'unchanged check still invalidates pending concurrent imports');
$cleanup=$privacy->preview();
ck(array_keys($cleanup['plan']['attendance'])===[$last],'only the backdated report qualifies for cleanup');
$applied=false;
$during=function()use($privacy,$cleanup,&$applied){
    $counts=$privacy->apply($cleanup['digest'],true);
    $applied=$counts['attendance']===1;
};
deny(fn()=>$archive->fetch($last),'in-flight Graph read must not undo attendance cleanup');
$afterCleanup=$s->rows('SELECT * FROM open_session_attendees WHERE occurrence_id=?',[$last]);
ck($applied&&count($afterCleanup)===1&&OpenSessionAttendance::redacted($afterCleanup[0]),'concurrent cleanup preserves anonymous count without identity or intervals');
$before=$calls;
deny(fn()=>$archive->fetch($last),'manual refresh cannot restore a privacy-redacted report');
ck($worker->run()['imported']===0&&$calls===$before,'manual and automatic imports skip the protected report before network access');
// Same advisor, different original app/mailbox. Do not query another account
// and do not let an entire batch of stale mappings block a matching report.
$staleIds=[];
for($day=124;$day>114;$day--){
    $staleIds[]=$oldId=$insertGraph($day,$a);
    $s->run('UPDATE open_session_graph_events SET mapping_key=? WHERE occurrence_id=?',[str_repeat('b',64),$oldId]);
}
$currentId=$insertGraph(113,$a);
$before=$calls;
deny(fn()=>$archive->fetch($oldId),'manual fetch rejects remapped historical organizer');
ck($before===$calls&&str_contains($archive->refreshBlockedReason($oldId)??'','Zuordnung'),'mapping changes are explained without an external request');
$status=$archive->status();
ck($status['waiting']===11&&$status['unmapped']===10,'archive distinguishes obsolete mailbox connections');
ck(str_contains((new Reporting($s))->render($f),'10 ausstehende Berichte'),'archive surfaces unavailable connections');
ck($worker->run()['imported']===1&&$s->one('SELECT occurrence_id FROM open_session_reports WHERE occurrence_id=?',[$currentId]),'matching meeting imported after ten stale connections');
$before=$calls;
ck($worker->run()['imported']===0&&$calls===$before&&$archive->status()['result']==='pending','stale connections stay visible without repeated Graph reads');
$s->run('UPDATE open_session_graph_events SET mapping_key=? WHERE occurrence_id=?',[$s->graph->calendarIdentity($a),$oldId]);
ck($worker->run()['imported']===1&&$archive->status()['unmapped']===9,'restore original mailbox mapping to resume archive');
// Ten older, unreachable reports from one host must not displace a second host.
$second=Users::create($db,$org,'archive-second@example.invalid','CI-open-only-password-456!','advisor');
$secondConfig=$config;
$secondConfig['mailboxes'][$second]='archive-second@example.invalid';
$secondConfig['mailbox_users'][$second]='00000000-0000-0000-0000-000000000005';
$hostTransport=static function($url,$headers,$body)use($transport){
    if(str_contains($url,'/users/00000000-0000-0000-0000-000000000003/'))throw new GraphConnectionError('Simulierter Fehler beim ersten Gastgeber');
    return $transport($url,$headers,$body);
};
$workerStore->graph=new GraphAvailability($secondConfig,$hostTransport);
$secondPlanConfig=OpenSessionPlans::config($s->one('SELECT config_json FROM open_session_plans WHERE id=?',[$plan]));
$secondPlanConfig['host']=$second;
$s->run("INSERT INTO open_session_plans(organization_id,type_id,page_id,advisor_id,status,config_json) VALUES(?,?,?,?,'planned',?)",[$org,$type,$page,$second,json_encode($secondPlanConfig,JSON_THROW_ON_ERROR)]);
$secondPlan=$s->id();
for($i=-110;$i< -100;$i++)$insert($i);
$day=$yesterday->modify('-160 days')->setTime(11,0);$end=$day->modify('+1 hour');
$s->run('INSERT INTO open_session_occurrences(plan_id,local_date,starts_at,ends_at) VALUES(?,?,?,?)',[$secondPlan,$day->format('Y-m-d'),PortalStore::utc($day),PortalStore::utc($end)]);
$secondId=$s->id();
$visible[]=['id'=>'report-second-advisor','meetingStartDateTime'=>$day->format(DATE_ATOM),'meetingEndDateTime'=>$end->format(DATE_ATOM)];
$batch=$worker->run();
ck($batch['imported']===1&&$batch['pending']===9&&$s->one('SELECT occurrence_id FROM open_session_reports WHERE occurrence_id=?',[$secondId]),'failed host cannot consume all ten slots while another host has a due report');
echo "Attendance archive: $n checks PASS\n";
