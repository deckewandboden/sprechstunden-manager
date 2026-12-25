<?php
declare(strict_types=1);
require dirname(__DIR__).'/app/bootstrap.php';
require dirname(__DIR__).'/app/PortalController.php';
use SprechstundenManager\{Config,Questions,PortalStore};
if(getenv('CI')!=='true'||getenv('SM_TEST_ISOLATED')!=='1')throw new RuntimeException('CI only');
$c=Config::load(dirname(__DIR__).'/private/config.json');
$db=\SprechstundenManager\database($c['database']);
if($db->query('SELECT DATABASE()')->fetchColumn()!=='sm_web_test')throw new RuntimeException('Isolated database required');
$state='/tmp/sm-r0873-reference.json';
if(($argv[1]??'')==='cleanup'){
    if(!is_file($state))exit(0);
    $x=json_decode(file_get_contents($state),true,512,JSON_THROW_ON_ERROR);
    $db->beginTransaction();
    try{
        $db->prepare('DELETE FROM open_session_reports WHERE occurrence_id=? AND report_key=?')->execute([$x['occurrence'],$x['report_key']]);
        $db->prepare('DELETE FROM open_session_occurrences WHERE id=? AND plan_id=?')->execute([$x['occurrence'],$x['plan']]);
        $db->prepare('DELETE FROM questions WHERE id=? AND subject=?')->execute([$x['question'],'CI design reference question']);
        $db->commit();unlink($state);
    }catch(Throwable $e){$db->rollBack();throw $e;}
    exit(0);
}
if(is_file($state))throw new RuntimeException('Reference fixture already exists');
$f=json_decode(file_get_contents('/tmp/sm-r0856-fixture.json'),true,512,JSON_THROW_ON_ERROR);
$org=(int)$db->query('SELECT id FROM organizations')->fetchColumn();
$p=$db->prepare("SELECT id FROM open_session_plans WHERE organization_id=? AND page_id=? AND status='planned' ORDER BY id LIMIT 1");$p->execute([$org,$f['published']]);$plan=(int)$p->fetchColumn();
if(!$plan)throw new RuntimeException('Reference plan missing');
$y=(new DateTimeImmutable('yesterday',new DateTimeZone('Europe/Berlin')))->setTime(11,0);
$a=PortalStore::utc($y);$b=PortalStore::utc($y->modify('+1 hour'));
$rk=hash('sha256','ci-r0873-design-report');$pk=hash('sha256','julia@example.invalid');
$db->beginTransaction();
try{
    $db->prepare('INSERT INTO open_session_occurrences(plan_id,local_date,starts_at,ends_at) VALUES(?,?,?,?)')->execute([$plan,$y->format('Y-m-d'),$a,$b]);$id=(int)$db->lastInsertId();
    $db->prepare('INSERT INTO open_session_reports(occurrence_id,report_key,received_at,meeting_start,meeting_end) VALUES(?,?,UTC_TIMESTAMP(),?,?)')->execute([$id,$rk,$a,$b]);
    $db->prepare('INSERT INTO open_session_attendees(occurrence_id,record_key,participant_key,display_name,email,seconds_attended,first_join_at,last_leave_at,intervals_json) VALUES(?,?,?,?,?,?,?,?,?)')->execute([$id,hash('sha256','ci-r0873-attendee'),$pk,'Julia Muster','julia@example.invalid',1800,$a,PortalStore::utc($y->modify('+30 minutes')),'[]']);
    $question=Questions::create($db,$org,(int)$f['contact'],(int)$f['type'],'CI design reference question','Wie lassen sich KI-Werkzeuge sinnvoll einsetzen?');
    $db->commit();
    file_put_contents($state,json_encode(['plan'=>$plan,'occurrence'=>$id,'report_key'=>$rk,'person'=>hash('sha256',$pk),'question'=>$question],JSON_THROW_ON_ERROR));
}catch(Throwable $e){if($db->inTransaction())$db->rollBack();throw $e;}
