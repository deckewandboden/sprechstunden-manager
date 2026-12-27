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
        // Only the isolated question created by this fixture may be removed.
        // The browser now exercises its notes and session association.
        foreach(['question_notes','question_occurrences','question_assignments','question_topics','question_answers'] as $child){
            $db->prepare('DELETE c FROM '.$child.' c JOIN questions q ON q.id=c.question_id WHERE q.id=? AND q.organization_id=? AND q.subject=?')->execute([$x['question'],$x['org'],'CI design reference question']);
        }
        $db->prepare('DELETE FROM questions WHERE id=? AND organization_id=? AND subject=?')->execute([$x['question'],$x['org'],'CI design reference question']);
        foreach($x['fixture_plans'] as $pid){
            // Real schema intentionally protects historical reports from accidental
            // parent deletion. Remove only this isolated fixture's child reports first.
            $db->prepare('DELETE r FROM open_session_reports r JOIN open_session_occurrences o ON o.id=r.occurrence_id JOIN open_session_plans p ON p.id=o.plan_id WHERE p.id=? AND p.organization_id=? AND p.legacy_kind IS NULL')->execute([$pid,$x['org']]);
            $db->prepare('DELETE FROM open_session_plans WHERE id=? AND organization_id=? AND legacy_kind IS NULL')->execute([$pid,$x['org']]);
        }
        if(isset($x['fixture_holiday']))$db->prepare("DELETE FROM calendar_blocks WHERE id=? AND organization_id=? AND kind='holiday' AND label=?")->execute([$x['fixture_holiday'],$x['org'],'Neujahr (CI Referenz)']);
        if(isset($x['fixture_subscription']))$db->prepare('DELETE FROM reminder_subscriptions WHERE id=? AND contact_id=?')->execute([$x['fixture_subscription'],$x['booking']['bookingContact']]);
        foreach($x['fixture_periods']??[] as $pid)$db->prepare('DELETE FROM calendar_periods WHERE id=? AND organization_id=?')->execute([$pid,$x['org']]);
        if(isset($x['booking'])) {
            $b=$x['booking'];
            foreach($b['fixtureHours']??[] as $hid)$db->prepare('DELETE FROM working_hours WHERE id=? AND organization_id=?')->execute([$hid,$x['org']]);
            foreach($b['previousHours']??[] as $w)$db->prepare('INSERT INTO working_hours(id,organization_id,advisor_id,weekday,start_time,end_time) VALUES(?,?,?,?,?,?)')->execute([$w['id'],$w['organization_id'],$w['advisor_id'],$w['weekday'],$w['start_time'],$w['end_time']]);
            foreach(['delivery_transmissions','delivery_attempts'] as $child){
                $db->prepare('DELETE d FROM '.$child.' d JOIN delivery_jobs j ON j.id=d.job_id WHERE j.booking_id=? AND j.organization_id=?')->execute([$b['bookingId'],$x['org']]);
            }
            $db->prepare('DELETE FROM delivery_jobs WHERE booking_id=? AND organization_id=?')->execute([$b['bookingId'],$x['org']]);
            $db->prepare('DELETE FROM booking_graph_events WHERE booking_id=? AND organization_id=?')->execute([$b['bookingId'],$x['org']]);
            $db->prepare('DELETE FROM booking_calendar_identity WHERE booking_id=?')->execute([$b['bookingId']]);
            $db->prepare('DELETE FROM booking_details WHERE booking_id=?')->execute([$b['bookingId']]);
            $db->prepare('DELETE FROM bookings WHERE id=? AND slot_id=?')->execute([$b['bookingId'],$b['bookingSlot']]);
            $db->prepare('DELETE FROM consultation_slots WHERE id=? AND organization_id=?')->execute([$b['bookingSlot'],$x['org']]);
            $db->prepare('DELETE FROM contacts WHERE id=? AND organization_id=? AND email=?')->execute([$b['bookingContact'],$x['org'],'thomas@example.invalid']);
            $db->prepare('DELETE FROM calendar_blocks WHERE id=? AND organization_id=?')->execute([$b['absenceBlock'],$x['org']]);
        }
        foreach($x['fixture_topics'] as $tid)$db->prepare('DELETE FROM consultation_topics WHERE id=? AND organization_id=?')->execute([$tid,$x['org']]);
        $db->commit();unlink($state);
    }catch(Throwable $e){$db->rollBack();throw $e;}
    exit(0);
}
if(is_file($state))throw new RuntimeException('Reference fixture already exists');
$f=json_decode(file_get_contents('/tmp/sm-r0856-fixture.json'),true,512,JSON_THROW_ON_ERROR);
$org=(int)$db->query('SELECT id FROM organizations')->fetchColumn();
// The exact seven historical dates, identities, durations and missing/empty
// reports in the approved R08.61 reference. No real tenant is involved.
$reference=[
    ['2026-09-07',0,0,0,[0,1,2]],
    ['2026-10-12',0,1,0,[0,2,3,4]],
    ['2026-11-09',0,2,0,[0,1,4]],
    ['2026-11-18',1,3,1,[1,3]],
    ['2026-12-07',0,0,0,[0,2,3,4,'anonymous']],
    ['2026-12-14',0,1,0,[]],
    ['2026-12-16',1,3,1,null],
];
$names=['Julia Muster','Nina Demo','Tobias Beispiel','Miriam Test','Daniel Muster'];
$emails=['julia@example.invalid','nina@example.invalid','tobias@example.invalid','miriam@example.invalid','daniel@example.invalid'];
$topics=['KI im Unternehmen','Automatisierung','KI-Grundlagen & Orientierung','Datenschutz und sicherer KI-Einsatz'];
$fixturePlans=[];$fixtureTopics=[];
$store=new PortalStore($db,$org);
$base=$store->one("SELECT config_json FROM open_session_plans WHERE organization_id=? AND page_id=? AND status='planned' ORDER BY id LIMIT 1",[$org,$f['published']]);
if(!$base)throw new RuntimeException('Reference plan missing');
$cfg=json_decode($base['config_json'],true,16,JSON_THROW_ON_ERROR);
// Explicit selection by name, not alphabetical coincidence.
$types=[];
foreach(['Offene KI-Sprechstunde','Offene Cybersicherheits-Sprechstunde'] as $name){
    $types[]=$store->one('SELECT t.id,MIN(p.id) page FROM consultation_types t JOIN landing_page_records p ON p.type_id=t.id AND p.organization_id=t.organization_id WHERE t.organization_id=? AND t.name=? GROUP BY t.id',[$org,$name])??throw new RuntimeException('Reference type missing');
}
$advisors=[(int)$f['admin'],(int)($store->one("SELECT id FROM users WHERE organization_id=? AND email='advisor1@example.invalid'",[$org])['id']??0)];
if(!$advisors[1])throw new RuntimeException('Reference advisor missing');
$db->beginTransaction();
try{
    $topicIds=[];
    foreach($topics as $name){
        $r=$store->one('SELECT id FROM consultation_topics WHERE organization_id=? AND name=?',[$org,$name]);
        if($r)$topicIds[]=(int)$r['id'];else{
            $store->run('INSERT INTO consultation_topics(organization_id,name) VALUES(?,?)',[$org,$name]);
            $topicIds[]=$fixtureTopics[]=$store->id();
        }
    }
    foreach($reference as $ix=>[$date,$type,$topic,$advisor,$participants]){
        $y=new DateTimeImmutable($date.' 11:00:00',new DateTimeZone('Europe/Berlin'));
        $a=PortalStore::utc($y);$b=PortalStore::utc($y->modify('+1 hour'));
        // A scheduled Graph meeting with no external artifact is a missing report.
        $data=array_replace($cfg,['first'=>$date,'last'=>$date,'repeat'=>'once','host'=>(string)$advisors[$advisor],'start'=>'11:00','end'=>'12:00','format'=>'online','place'=>'','meeting_mode'=>'graph','link'=>'','exceptions'=>[]]);
        $store->run("INSERT INTO open_session_plans(organization_id,type_id,page_id,advisor_id,status,config_json) VALUES(?,?,?,?, 'planned',?)",[$org,$types[$type]['id'],$types[$type]['page'],$advisors[$advisor],json_encode($data,JSON_THROW_ON_ERROR)]);
        $plan=$fixturePlans[]=$store->id();
        $store->run('INSERT INTO open_session_topics(plan_id,topic_id) VALUES(?,?)',[$plan,$topicIds[$topic]]);
        $store->run('INSERT INTO open_session_occurrences(plan_id,local_date,starts_at,ends_at) VALUES(?,?,?,?)',[$plan,$date,$a,$b]);
        $id=$store->id();if($ix===0)$firstId=$id;
        if($participants===null)continue;
        $rk=hash('sha256','ci-r0874-reference-'.$ix);
        $store->run('INSERT INTO open_session_reports(occurrence_id,report_key,received_at,meeting_start,meeting_end) VALUES(?,?,UTC_TIMESTAMP(),?,?)',[$id,$rk,$a,$b]);
        foreach($participants as $j=>$person){
            $from=$j%3;$until=49+$j%4*3;
            $name=$person==='anonymous'?'Anonymer Gast':$names[$person];$email=$person==='anonymous'?null:$emails[$person];
            $join=PortalStore::utc($y->modify('+'.$from.' minutes'));$leave=PortalStore::utc($y->modify('+'.$until.' minutes'));$seconds=($until-$from)*60;
            $store->run('INSERT INTO open_session_attendees(occurrence_id,record_key,participant_key,display_name,email,seconds_attended,first_join_at,last_leave_at,intervals_json) VALUES(?,?,?,?,?,?,?,?,?)',[$id,hash('sha256','ci-r0874-reference-'.$ix.'-'.$j),$email?hash('sha256',$email):null,$name,$email,$seconds,$join,$leave,json_encode([['join'=>$join,'leave'=>$leave,'seconds'=>$seconds]],JSON_THROW_ON_ERROR)]);
        }
    }
    $adminStore=new PortalStore($db,$org,['id'=>(int)$f['admin'],'organization_id'=>$org,'email'=>'webadmin@example.invalid','roles'=>['administrator','advisor']]);
    $report=(new \SprechstundenManager\Reporting($adminStore))->data(['year'=>'2026'])['sessions'];
    $expected=['past'=>7,'reports'=>6,'missing'=>1,'participations'=>17,'identified'=>5,'unknown'=>1,'topics'=>4,'repeat'=>5];
    foreach($expected as $key=>$value)if($report['total'][$key]!==$value)throw new RuntimeException('Reference aggregate mismatch: '.$key);
    $question=Questions::create($db,$org,(int)$f['contact'],(int)$f['type'],'CI design reference question','Wie lassen sich KI-Werkzeuge sinnvoll einsetzen?');
    // Dedicated same-data booking/absence fixtures for real record dialogs.
    // Queue real local reminder records, but do not run the worker or send anything.
    $store->run('INSERT INTO contacts(organization_id,email,display_name) VALUES(?,?,?)',[$org,'thomas@example.invalid','Thomas Beispiel']);
    $bookingContact=$store->id();
    $store->run("INSERT INTO consultation_slots(organization_id,type_id,advisor_id,starts_at,ends_at,status) VALUES(?,?,?,?,?,'booked')",[$org,$f['type'],$advisors[0],PortalStore::utc($store->local('2027-01-13T16:00')),PortalStore::utc($store->local('2027-01-13T16:30'))]);
    $bookingSlot=$store->id();
    $store->run('INSERT INTO bookings(slot_id,contact_id) VALUES(?,?)',[$bookingSlot,$bookingContact]);
    $bookingId=$store->id();
    $store->run('INSERT INTO booking_details(booking_id,topic_id,topic_name,reminder_minutes,advisor_reminder) VALUES(?,?,?,?,1)',[$bookingId,$topicIds[0],$topics[0],30]);
    // Exercise the real queue producer. All recipients use .invalid, and
    // neither dispatch() nor the external Graph connector is invoked.
    \SprechstundenManager\DeliveryQueue::enqueue($store,$bookingId,'confirmation',PortalStore::utc($store->local('2027-01-12T09:00')));
    \SprechstundenManager\DeliveryQueue::scheduleReminders($store,$bookingId,(new \SprechstundenManager\BookingPolicy($store))->get((int)$f['type']),$store->local('2027-01-13T16:00')->getTimestamp(),['reminder_minutes'=>30,'advisor_reminder'=>1]);
    // A failed Graph transport with retry pending is represented honestly
    // by its local record. No external event id or join URL is fabricated.
    $store->run("INSERT INTO booking_graph_events(booking_id,organization_id,advisor_id,mapping_key,transaction_id,state,error_code) VALUES(?,?,?,?,?,'retry','ci_transport_fixture')",[$bookingId,$org,$advisors[0],str_repeat('a',64),'00000000-0000-4000-8000-000000000001']);
    $store->run("INSERT INTO calendar_blocks(organization_id,advisor_id,starts_at,ends_at,kind,label) VALUES(?,?,?,?,'absence',?)",[$org,$advisors[0],PortalStore::utc($store->local('2027-01-25T00:00')),PortalStore::utc($store->local('2027-01-30T00:00')),'Urlaub']);
    $absenceBlock=$store->id();
    // The reference has a Monday open consultation and Wednesday consultation
    // availability. Individual hours override the inherited week entirely;
    // a Wednesday-only fixture unintentionally makes every Monday invalid.
    // Restore all touched rows verbatim before the independent functional suite.
    $previousHours=$store->rows('SELECT id,organization_id,advisor_id,weekday,start_time,end_time FROM working_hours WHERE organization_id=? AND advisor_id=? AND weekday IN (1,3)',[$org,$advisors[0]]);
    $store->run('DELETE FROM working_hours WHERE organization_id=? AND advisor_id=? AND weekday IN (1,3)',[$org,$advisors[0]]);
    $fixtureHours=[];
    foreach([[1,'09:00','17:00'],[3,'09:00','10:00'],[3,'11:00','17:00']] as [$weekday,$start,$end]){
        $store->run('INSERT INTO working_hours(organization_id,advisor_id,weekday,start_time,end_time) VALUES(?,?,?,?,?)',[$org,$advisors[0],$weekday,$start,$end]);
        $fixtureHours[]=$store->id();
    }
    $firstOpen=$store->one("SELECT p.*,o.id AS occurrence_id,o.starts_at,o.ends_at,o.cancelled FROM open_session_occurrences o JOIN open_session_plans p ON p.id=o.plan_id WHERE p.organization_id=? AND p.page_id=? AND p.status='planned' AND o.cancelled=0 AND o.starts_at>UTC_TIMESTAMP() ORDER BY o.starts_at,o.id LIMIT 1",[$org,$f['published']]);
    if(!$firstOpen||\SprechstundenManager\OpenConsultation::occurrenceConflict($store,$firstOpen)!==null)throw new RuntimeException('Reference next appointment must be a valid, available occurrence');
    $advisorId=$advisors[0];
    $booking=compact('bookingContact','bookingSlot','bookingId','absenceBlock','previousHours','fixtureHours','advisorId');
    $db->commit();
    $fixturePeriods=[];foreach([
        ['school','Beispiel-Schulferien','2027-01-01','2027-01-07',0],
        ['company','Betriebsferien (Beispiel)','2027-12-27','2027-12-31',1],
    ] as [$kind,$label,$from,$until,$closed]){
        $store->run('INSERT INTO calendar_periods (organization_id,starts_at,ends_at,kind,label,region,closed) VALUES(?,?,?,?,?,?,?)',[$org,PortalStore::utc($store->local($from.'T00:00')),PortalStore::utc($store->local($until.'T00:00')),$kind,$label,'Nordrhein-Westfalen',$closed]);
        $fixturePeriods[]=$store->id();
    }
    $store->run("INSERT INTO calendar_blocks(organization_id,advisor_id,starts_at,ends_at,kind,label) VALUES(?,NULL,?,?,'holiday',?)",[$org,PortalStore::utc($store->local('2027-01-01T00:00')),PortalStore::utc($store->local('2027-01-02T00:00')),'Neujahr (CI Referenz)']);
    $fixtureHoliday=$store->id();
    $store->run("INSERT INTO reminder_subscriptions(contact_id,type_id,status,token_hash,consent_at) VALUES(?,?,'active',?,UTC_TIMESTAMP())",[$bookingContact,$f['type'],hash('sha256','ci-r0874-reference-confirmation-only')]);
    $fixtureSubscription=$store->id();
    file_put_contents($state,json_encode(['org'=>$org,'fixture_holiday'=>$fixtureHoliday,'fixture_subscription'=>$fixtureSubscription,'fixture_plans'=>$fixturePlans,'fixture_topics'=>$fixtureTopics,'fixture_periods'=>$fixturePeriods,'occurrence'=>$firstId,'person'=>hash('sha256',hash('sha256',$emails[0])),'question'=>$question,'booking'=>$booking],JSON_THROW_ON_ERROR));
}catch(Throwable $e){if($db->inTransaction())$db->rollBack();throw $e;}
