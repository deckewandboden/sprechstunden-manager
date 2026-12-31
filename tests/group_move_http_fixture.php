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
$s->run('UPDATE open_session_occurrences SET local_date=?,starts_at=?,ends_at=? WHERE id=?',[$past,$past.' 10:00:00',$past.' 11:00:00',$pastId]);
$s->run("INSERT INTO group_registrations(occurrence_id,contact_id,email,display_name,status,hold_seat,manage_hash,verified_at,privacy_url) VALUES(?,?,?,?,'confirmed',0,?,UTC_TIMESTAMP(),?)",[$pastId,$contact,$email,'Anwesenheit Browser',hash('sha256',random_bytes(32)),'https://example.invalid/privacy']);
$s->run("INSERT INTO open_session_reports(occurrence_id,report_key,received_at,meeting_start,meeting_end) VALUES(?,?,UTC_TIMESTAMP(),?,?)",[$pastId,hash('sha256','group-browser-report'),$past.' 10:00:00',$past.' 10:59:00']);
$oldReport=(new \SprechstundenManager\OpenSessionAttendance($s))->deletionRevision($pastId);
$s->run('UPDATE open_session_reports SET meeting_end=? WHERE occurrence_id=?',[$past.' 11:00:00',$pastId]);
echo json_encode(['oldReport'=>$oldReport,'token'=>$token,'from'=>$ids[0],'to'=>$ids[1],'date'=>$next->format('d.m.Y'),'advisor'=>$advisor,'past'=>$past,'pastPlan'=>$pastPlan,'pastId'=>$pastId],JSON_THROW_ON_ERROR);
