<?php
declare(strict_types=1);
// Synthetic, non-dispatchable records only; run after the visual fixture.
require dirname(__DIR__).'/app/bootstrap.php';
require dirname(__DIR__).'/app/PortalController.php';
use SprechstundenManager\{Config,PortalStore};
if(getenv('CI')!=='true'||getenv('SM_TEST_ISOLATED')!=='1')throw new RuntimeException('CI only');
$c=Config::load(dirname(__DIR__).'/private/config.json');
$db=\SprechstundenManager\database($c['database']);
if($db->query('SELECT DATABASE()')->fetchColumn()!=='sm_web_test')throw new RuntimeException('Isolated database required');
$f=json_decode(file_get_contents('/tmp/sm-r0856-fixture.json'),true,512,JSON_THROW_ON_ERROR);
$org=(int)$db->query('SELECT organization_id FROM users WHERE email=\'webadmin@example.invalid\'')->fetchColumn();
$s=new PortalStore($db,$org);

$state=$argv[1]??'';
$owner=$s->one("SELECT u.email FROM users u JOIN organization_settings os ON os.organization_id=u.organization_id AND u.id=CAST(os.setting_value AS UNSIGNED) WHERE u.organization_id=? AND os.setting_key='portal_examples_v1'",[$org]);
if(!preg_match('/^(demo-[a-f0-9]{10}-)berater0@example\.invalid$/D',$owner['email']??'',$match))throw new RuntimeException('Missing synthetic advisor');
$rows=$s->rows("SELECT c.email,q.id qid,o.plan_id pid,b.id bid,qt.topic_id qtopic,ot.topic_id ptopic,bd.topic_id btopic,bd.topic_name
 FROM contacts c JOIN questions q ON q.contact_id=c.id JOIN question_topics qt ON qt.question_id=q.id
 JOIN question_occurrences qo ON qo.question_id=q.id JOIN open_session_occurrences o ON o.id=qo.occurrence_id
 JOIN open_session_topics ot ON ot.plan_id=o.plan_id JOIN bookings b ON b.contact_id=c.id JOIN booking_details bd ON bd.booking_id=b.id
 WHERE c.organization_id=? AND c.email LIKE ? ORDER BY c.email",[$org,$match[1].'%@example.invalid']);
if(count($rows)!==6)throw new RuntimeException('Expected six linked demo contacts');
$names=['Demo · KI im Büro','Demo · Datenschutz','Demo · Passwörter','Demo · Phishing'];
foreach($rows as $i=>$v){
    if($v['email']!==$match[1].$i.'@example.invalid')throw new RuntimeException('Wrong fixture');
    $map[[0,3,1,2][$i%4]]=$v['qtopic'];
}
if($state==='inspect'){echo json_encode($rows,JSON_THROW_ON_ERROR);exit;}
if($state!=='legacy')throw new RuntimeException('Unknown fixture state');
$db->beginTransaction();
foreach($rows as $i=>$v){
    $booking=2*($i%2);$old=$booking+intdiv($i,2)%2;
    $s->run('UPDATE question_topics SET topic_id=? WHERE question_id=?',[$map[$old],$v['qid']]);
    $s->run('UPDATE open_session_topics SET topic_id=? WHERE plan_id=?',[$map[$old],$v['pid']]);
    $s->run('UPDATE booking_details SET topic_id=?,topic_name=? WHERE booking_id=?',[$map[$booking],$names[$booking],$v['bid']]);
}
$s->run("DELETE FROM organization_settings WHERE organization_id=? AND setting_key='portal_examples_topics_v2'",[$org]);
$db->commit();
