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
if(in_array($state,['calendar-order','calendar-clean'],true)){
    $row=$s->one('SELECT p.advisor_id,o.starts_at FROM open_session_plans p JOIN open_session_occurrences o ON o.plan_id=p.id WHERE p.organization_id=? AND p.id=? ORDER BY o.starts_at LIMIT 1',[$org,$rows[0]['pid']]);
    $start=PortalStore::fromUtc($row['starts_at']);
    foreach([-2,2] as $hours){
        $at=$start->modify($hours.' hours');
        $args=[$org,$row['advisor_id'],PortalStore::utc($at),PortalStore::utc($at->modify('+30 minutes')),'CI Kalender '.$hours];
        $s->run("DELETE FROM calendar_blocks WHERE organization_id=? AND advisor_id=? AND starts_at=? AND ends_at=? AND kind='absence' AND label=?",$args);
        if($state==='calendar-order')$s->run("INSERT INTO calendar_blocks(organization_id,advisor_id,starts_at,ends_at,kind,label) VALUES(?,?,?,?,'absence',?)",$args);
    }
    exit;
}
if($state==='question-visibility'){
    $admin=$s->one("SELECT * FROM users WHERE organization_id=? AND email='webadmin@example.invalid'",[$org]);
    $admin['roles']=['administrator'];
    $portal=new \SprechstundenManager\PortalController(new PortalStore($db,$org,$admin));
    $db->beginTransaction();
    try{
        $page=$s->one('SELECT l.id,l.type_id,l.draft_json FROM landing_page_records l JOIN open_session_plans p ON p.page_id=l.id AND p.organization_id=l.organization_id WHERE p.id=? AND l.organization_id=? FOR UPDATE',[$rows[0]['pid'],$org]);
        $draft=json_decode($page['draft_json'],true,32,JSON_THROW_ON_ERROR);
        $pageId=(int)$page['id'];$typeId=(int)$page['type_id'];
        $s->publicPageId=$pageId;
        $draft['privacy']='https://example.invalid/datenschutz';
        $draft['imprint']='https://example.invalid/impressum';
        $notice=PortalStore::noticeRevision($pageId,$typeId,'questions',$draft['privacy']);
        $publish=function(array $landing)use($s,$org,$pageId,$typeId){
            $s->run('UPDATE landing_page_records SET published_json=?,published_type_id=?,published_at=UTC_TIMESTAMP() WHERE organization_id=? AND id=?',[json_encode($landing,JSON_THROW_ON_ERROR),$typeId,$org,$pageId]);
        };
        $accepts=function()use($s,$typeId,$notice){
            try{$s->checkPublicNotice($typeId,'questions',$notice);return true;}
            catch(InvalidArgumentException $e){
                if(!str_contains($e->getMessage(),'Frageformular ist nicht mehr verfügbar'))throw $e;
                return false;
            }
        };
        $enabled=$draft;
        $enabled['design']=\SprechstundenManager\ThemeDesign::DEFAULT;
        $publish($enabled);
        $visible=[];
        foreach(['message_align','question_button_align','message_label_align','question_text_align'] as $key){
            $draft['design']=\SprechstundenManager\ThemeDesign::DEFAULT;
            $draft['design'][$key]='off';
            $s->run('UPDATE landing_page_records SET draft_json=? WHERE id=? AND organization_id=?',[json_encode($draft,JSON_THROW_ON_ERROR),$page['id'],$org]);
            $html=$portal->publicPage((int)$page['id'],true);
            $visible[]=str_contains($html,'id="reference-question"');
            if(end($visible)!==str_contains($html,'id="theme-contact-preview"'))throw new RuntimeException('Orphan contact dialog');
            if(!$accepts())throw new RuntimeException('Draft affected published submission');
            $publish($draft);
            if($accepts()!==end($visible))throw new RuntimeException('Submission does not match published visibility: '.$key);
            $publish($enabled);
        }
        $inherited=$enabled;unset($inherited['design']);
        $s->run("INSERT INTO organization_settings(organization_id,setting_key,setting_value) VALUES(?,'theme_design',?) ON DUPLICATE KEY UPDATE setting_value=VALUES(setting_value)",[$org,json_encode(['question_button_align'=>'off'],JSON_THROW_ON_ERROR)]);
        if(!$accepts())throw new RuntimeException('Global design overrode an independent landing page');
        $publish($inherited);
        if($accepts())throw new RuntimeException('Inherited hidden form still accepts stale submissions');
        $publish($enabled);
        if(!$accepts())throw new RuntimeException('Re-enabled form still blocked');
        echo json_encode($visible,JSON_THROW_ON_ERROR);
    }finally{$db->rollBack();}
    exit;
}
if(in_array($state,['buffer-active','buffer-cancelled','buffer-cleanup'],true)){
    $slot=$s->one("SELECT sl.* FROM consultation_slots sl JOIN bookings b ON b.slot_id=sl.id WHERE b.id=? AND sl.organization_id=?",[$rows[0]['bid'],$org]);
    $id=(int)$slot['id'];$advisor=(int)$slot['advisor_id'];
    $policy=new \SprechstundenManager\BookingPolicy($s);
    if($state==='buffer-active'){
        if($slot['status']!=='booked'||$policy->minutes($id)!==0)throw new RuntimeException('Unexpected demo slot');
        $s->run('INSERT INTO slot_buffers(slot_id,minutes) VALUES(?,15)',[$id]);
    }elseif($state==='buffer-cleanup'){
        $s->run("UPDATE consultation_slots SET status='booked' WHERE id=?",[$id]);
        $s->run('DELETE FROM slot_buffers WHERE slot_id=? AND minutes=15',[$id]);
        exit;
    }else{
        $s->run("UPDATE consultation_slots SET status='cancelled' WHERE id=?",[$id]);
    }
    $end=PortalStore::fromUtc($slot['ends_at']);$release=$end->modify('+15 minutes');
    $zone=new DateTimeZone($s->organization()['timezone']);
    echo json_encode(['id'=>$id,'advisor'=>$advisor,'date'=>PortalStore::fromUtc($slot['starts_at'])->setTimezone($zone)->format('Y-m-d'),
        'end'=>$end->setTimezone($zone)->format('H:i'),'release'=>$release->setTimezone($zone)->format('H:i'),
        'blocked'=>$policy->slotOverlap($advisor,$end,$release),'after'=>$policy->slotOverlap($advisor,$release,$release->modify('+1 minute'))],JSON_THROW_ON_ERROR);
    exit;
}
if(in_array($state,['join-device','leave-device'],true)){
    $e=$s->one("SELECT o.id,o.starts_at,o.ends_at,a.participant_key,a.email,a.display_name
        FROM open_session_occurrences o JOIN open_session_attendees a ON a.occurrence_id=o.id
        WHERE o.plan_id=? AND a.email=? ORDER BY a.first_join_at LIMIT 1",[$rows[0]['pid'],$rows[0]['email']]);
    if(!$e)throw new RuntimeException('Missing synthetic attendance');
    $key=hash('sha256','ci-device-'.$e['id']);
    if($state==='leave-device'){
        $s->run('DELETE FROM open_session_attendees WHERE occurrence_id=? AND record_key=?',[$e['id'],$key]);
        exit;
    }
    $join=gmdate('Y-m-d H:i:s',strtotime($e['starts_at'].' UTC')+2700);
    $intervals=json_encode([['join'=>$join,'leave'=>$e['ends_at'],'seconds'=>900]],JSON_THROW_ON_ERROR);
    $s->run('INSERT INTO open_session_attendees(occurrence_id,record_key,participant_key,display_name,email,seconds_attended,first_join_at,last_leave_at,intervals_json) VALUES(?,?,?,?,?,900,?,?,?)',
        [$e['id'],$key,$e['participant_key'],$e['display_name'],$e['email'],$join,$e['ends_at'],$intervals]);
    exit;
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
foreach($map as $topicId)$s->run('DELETE FROM topic_defaults WHERE topic_id=?',[$topicId]);
$s->run("DELETE FROM organization_settings WHERE organization_id=? AND setting_key='portal_examples_topic_defaults_v1'",[$org]);
$s->run("DELETE FROM organization_settings WHERE organization_id=? AND setting_key='portal_examples_topics_v2'",[$org]);
$db->commit();
