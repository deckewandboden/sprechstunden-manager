<?php
declare(strict_types=1);
require_once __DIR__.'/profile_revision_fixture.php';
// Only for the disposable integrated browser database; no external transport.
require dirname(__DIR__).'/app/bootstrap.php';
require dirname(__DIR__).'/app/PortalController.php';
use SprechstundenManager\{Config,PortalStore,PortalAuth,PortalController,Users,ConsultationTypes,OpenSessionPlans,Contacts};
if(getenv('CI')!=='true'||getenv('SM_TEST_ISOLATED')!=='1')throw new RuntimeException('CI only');
$path=dirname(__DIR__).'/private/config.json';$cfg=Config::load($path);
if(($cfg['mode']??'')!=='staging'||($cfg['smtp_delivery']['test_recipient']??'')!=='group-move-browser@example.invalid')throw new RuntimeException('Synthetic staging configuration required');
$db=\SprechstundenManager\database($cfg['database']);
if($db->query('SELECT DATABASE()')->fetchColumn()!=='sm_web_test')throw new RuntimeException('Isolated database required');
$org=(int)$db->query('SELECT id FROM organizations')->fetchColumn();$f=json_decode(file_get_contents('/tmp/sm-r0856-fixture.json'),true,512,JSON_THROW_ON_ERROR);
$admin=(int)$f['admin'];$s=new PortalStore($db,$org,['id'=>$admin,'organization_id'=>$org,'email'=>'webadmin@example.invalid','roles'=>PortalAuth::roles($db,$admin)],null,$path);
if(($argv[1]??'')==='redact-fixture'){
    $row=$s->one("SELECT o.id FROM open_session_occurrences o JOIN open_session_plans p ON p.id=o.plan_id JOIN open_session_reports r ON r.occurrence_id=o.id WHERE p.organization_id=? AND r.report_key=?",[$org,hash('sha256','group-browser-report')]);
    if(!$row)throw new RuntimeException('Missing isolated attendance fixture.');
    // Exercise the production mask on the isolated report, including deduplication.
    $mask=new ReflectionMethod(\SprechstundenManager\PrivacyRetention::class,'maskAttendance');
    $s->transaction(static function()use($mask,$s,$row){
        $mask->invoke(new \SprechstundenManager\PrivacyRetention($s),(int)$row['id']);
    });
    exit;
}
$advisor=Users::create($db,$org,'group-host-browser@example.invalid','CI-group-browser-123!','advisor');
(new PortalController($s))->act('profile',['profile_revision'=>renderedProfileRevision($s,$advisor),'id'=>(string)$advisor,'name'=>'Gruppenberatung Test','email'=>'','phone'=>'','bio'=>'','published'=>'1']);
$type=ConsultationTypes::create($db,$org,'Gruppenumbuchung Browser',60);
// Deterministic validation race: the editor rereads the row after another
// transaction has changed it. A retry must show the current stored values.
$editorController=new PortalController($s);
$topicId=(int)$db->query('SELECT id FROM consultation_topics WHERE organization_id='.$org.' LIMIT 1')->fetchColumn();
if(!$topicId)throw new RuntimeException('Missing topic for retry regression');
foreach(['type'=>$type,'topic'=>$topicId] as $entity=>$recordId){
    $render=new ReflectionMethod($editorController,$entity==='type'?'typePage':'topicsPage');
    $markup=$render->invoke($editorController,['edit'=>(string)$recordId,$entity.'_draft'=>['name'=>'OBSOLETE_RETRY_VALUE',$entity.'_revision'=>str_repeat('0',64)]]);
    if(str_contains($markup,'OBSOLETE_RETRY_VALUE')||!str_contains($markup,'Angezeigt wird der aktuelle Stand.'))throw new RuntimeException('Stale retry on '.$entity);
}
$landing=$s->saveLanding(0,['title'=>'Gruppenumbuchung Browser','intro'=>'CI','privacy'=>'https://example.invalid/privacy','imprint'=>'https://example.invalid/imprint','sections'=>['appointment']],true,0);
$start=(new DateTimeImmutable('today',new DateTimeZone('Europe/Berlin')))->modify('+70 days');$next=$start->modify('+7 days');
$plans=new OpenSessionPlans($s);$cfg=['host'=>(string)$advisor,'start'=>'11:00','end'=>'12:00','repeat'=>'once','format'=>'online','place'=>'','link'=>'','exceptions'=>'','capacity'=>'1'];
$ids=[];
foreach([$start,$next] as $day){$d=$day->format('Y-m-d');$plan=$plans->save(0,$type,$landing,$cfg+['first'=>$d,'last'=>$d],'planned');$ids[]=(int)$s->one('SELECT id FROM open_session_occurrences WHERE plan_id=?',[$plan])['id'];}
$email='group-move-browser@example.invalid';$contact=Contacts::createOrFind($db,$org,$email,'Gruppenteilnehmer Browser');
$token=bin2hex(random_bytes(32));$s->run("INSERT INTO group_registrations(occurrence_id,contact_id,email,display_name,status,hold_seat,manage_hash,verified_at,privacy_url) VALUES(?,?,?,?,'confirmed',0,?,UTC_TIMESTAMP(),?)",[$ids[0],$contact,$email,'Gruppenteilnehmer Browser',hash('sha256',$token),'https://example.invalid/privacy']);
// Isolated past occurrence for attendance navigation. Keep both future
// reservations and their public management tokens independent of this case.
$day=$next->modify('+7 days')->format('Y-m-d');
$pastPlan=$plans->save(0,$type,$landing,$cfg+['first'=>$day,'last'=>$day],'planned');
$pastId=(int)$s->one('SELECT id FROM open_session_occurrences WHERE plan_id=?',[$pastPlan])['id'];
$past=$start->modify('-100 days')->format('Y-m-d');
$s->run('UPDATE open_session_occurrences SET local_date=?,starts_at=?,ends_at=? WHERE id=?',[$start->modify('-101 days')->format('Y-m-d'),$past.' 10:00:00',$past.' 11:00:00',$pastId]);
$s->run("INSERT INTO group_registrations(occurrence_id,contact_id,email,display_name,status,hold_seat,manage_hash,verified_at,privacy_url) VALUES(?,?,?,?,'confirmed',0,?,UTC_TIMESTAMP(),?)",[$pastId,$contact,$email,'Anwesenheit Browser',hash('sha256',random_bytes(32)),'https://example.invalid/privacy']);
$s->run("INSERT INTO open_session_reports(occurrence_id,report_key,received_at,meeting_start,meeting_end) VALUES(?,?,UTC_TIMESTAMP(),?,?)",[$pastId,hash('sha256','group-browser-report'),$past.' 10:00:00',$past.' 10:59:00']);
// Two overlapping connections to the same meeting must yield one row and 15 minutes.
foreach([['10:00:00','10:10:00'],['10:05:00','10:15:00']] as [$joined,$left]){
    $join=$past.' '.$joined;$leave=$past.' '.$left;
    $s->run("INSERT INTO open_session_attendees(occurrence_id,record_key,participant_key,display_name,email,seconds_attended,first_join_at,last_leave_at,intervals_json) VALUES(?,?,?,?,?,600,?,?,?)",[$pastId,hash('sha256',$join),hash('sha256',$email),'Berichtsprüfung',$email,$join,$leave,json_encode([['join'=>$join,'leave'=>$leave]],JSON_THROW_ON_ERROR)]);
}
$oldReport=(new \SprechstundenManager\OpenSessionAttendance($s))->deletionRevision($pastId);
$s->run('UPDATE open_session_reports SET meeting_end=? WHERE occurrence_id=?',[$past.' 11:00:00',$pastId]);
// Test the local archive independently from Graph's remote report window.
// Use a previous complete year and roll back all additional rows before the UI tests.
$year=(int)date('Y')-2;
$db->beginTransaction();
try{
    $idsInOrder=[];
    $base=new DateTimeImmutable($year.'-02-01',new DateTimeZone('UTC'));
    for($i=0;$i<55;$i++){
        $d=$base->modify("+$i days")->format('Y-m-d');
        $startAt=$d.' 10:00:00';$endAt=$d.' 11:00:00';
        $s->run('INSERT INTO open_session_occurrences(plan_id,local_date,starts_at,ends_at) VALUES(?,?,?,?)',[$pastPlan,$d,$startAt,$endAt]);
        $oid=(int)$db->lastInsertId();$idsInOrder[]=$oid;
        $s->run('INSERT INTO open_session_reports(occurrence_id,report_key,received_at,meeting_start,meeting_end) VALUES(?,?,UTC_TIMESTAMP(),?,?)',[$oid,hash('sha256','archive-'.$i),$startAt,$endAt]);
        $s->run('INSERT INTO open_session_attendees(occurrence_id,record_key,participant_key,display_name,email,seconds_attended,first_join_at,last_leave_at,intervals_json) VALUES(?,?,?,?,?,3600,?,?,?)',[$oid,hash('sha256','record-'.$i),hash('sha256',$email),'Archivtest',$email,$startAt,$endAt,json_encode([['join'=>$startAt,'leave'=>$endAt]],JSON_THROW_ON_ERROR)]);
    }
    $reporting=new \SprechstundenManager\Reporting($s);
    $query=['year'=>(string)$year,'type_filter'=>(string)$type];
    $stats=$reporting->data($query)['sessions'];
    $person=$stats['participants'][0]??null;
    if($stats['total']['reports']!==55||$stats['total']['participations']!==55||$stats['total']['identified']!==1||
        $stats['total']['repeat']!==1||count($stats['participants'])!==1||$person['seconds']!==55*3600||
        array_column($person['history'],'id')!==array_reverse($idsInOrder))
        throw new RuntimeException('Archive totals or visit chronology inconsistent across report batches.');
    foreach(['sessions'=>55,'participants'=>1,'person'=>55,'attendance'=>1] as $kind=>$expected){
        $csv=$reporting->csv($kind,$query+['report_person'=>$person['id'],'occurrence'=>(string)$idsInOrder[0]]);
        if(substr_count($csv,"\n")!==$expected+1)throw new RuntimeException("Incomplete archive export: $kind");
    }
}finally{$db->rollBack();}
echo json_encode(['oldReport'=>$oldReport,'token'=>$token,'from'=>$ids[0],'to'=>$ids[1],'date'=>$next->format('d.m.Y'),'advisor'=>$advisor,'past'=>$past,'pastPlan'=>$pastPlan,'pastId'=>$pastId],JSON_THROW_ON_ERROR);
