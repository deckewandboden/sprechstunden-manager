<?php
declare(strict_types=1);
require dirname(__DIR__).'/app/bootstrap.php';
require dirname(__DIR__).'/app/PortalController.php';
use SprechstundenManager\{PortalStore,PortalAuth,Users,ConsultationTypes,Contacts,GraphCalendarWriter,BookingGraphSync,GraphConnectionError,DeliveryQueue};
$db=SprechstundenManager\database(['dsn'=>getenv('TEST_DSN'),'username'=>getenv('TEST_DB_USER'),'password'=>getenv('TEST_DB_PASSWORD')]);
if($db->query('SELECT DATABASE()')->fetchColumn()!=='sm_test')throw new RuntimeException('CI only');
function ck($v,$msg){if(!$v)throw new RuntimeException('FAIL '.$msg);echo 'PASS '.$msg.PHP_EOL;}
$db->exec("INSERT INTO organizations(name,timezone) VALUES('Booking graph CI','Europe/Berlin')");$org=(int)$db->lastInsertId();
$admin=Users::create($db,$org,'bg-admin@example.invalid','CI-booking-graph-123!','administrator');
$db->exec("INSERT INTO roles(code) VALUES('advisor') ON DUPLICATE KEY UPDATE id=id");
$db->exec("INSERT IGNORE INTO user_roles(user_id,role_id) SELECT ".(int)$admin.",id FROM roles WHERE code='advisor'");
$s=new PortalStore($db,$org,['id'=>$admin,'organization_id'=>$org,'email'=>'bg-admin@example.invalid','roles'=>PortalAuth::roles($db,$admin)]);$worker=new PortalStore($db,$org);
$s->setModules(PortalStore::MODULES);
$hours=array_fill(1,7,['active'=>true,'start'=>'08:00','end'=>'18:00','pause'=>0]);
$s->saveOrganizationHours($hours);
$type=ConsultationTypes::create($db,$org,'Graph booking',30);
$email='graph-contact@example.invalid';$contact=Contacts::createOrFind($db,$org,$email,'CI contact');
$date=gmdate('Y-m-d',time()+86400*12);
$slot=function($time,$recipient)use($s,$org,$admin,$type,$date){$contact=Contacts::createOrFind($s->db,$org,$recipient,'CI contact');$start=$s->local($date.'T'.$time);$s->run("INSERT INTO consultation_slots(organization_id,type_id,advisor_id,starts_at,ends_at,status) VALUES(?,?,?,?,?,'booked')",[$org,$type,$admin,PortalStore::utc($start),PortalStore::utc($start->modify('+30 minutes'))]);$id=$s->id();$s->run('INSERT INTO bookings(slot_id,contact_id) VALUES(?,?)',[$id,$contact]);return [$id,$s->id()];};
[$sid,$bid]=$slot('10:00',$email);[$sid2,$bid2]=$slot('11:00','other-contact@example.invalid');
$cfg=['mode'=>'staging','graph'=>['readonly_enabled'=>true,'tenant_id'=>'00000000-0000-0000-0000-000000000001','client_id'=>'00000000-0000-0000-0000-000000000002','client_secret'=>'fixture','mailboxes'=>[$admin=>'organizer@example.invalid']],'graph_write'=>['enabled'=>true,'live_approved'=>true,'advisor_ids'=>[$admin],'booking_enabled'=>true,'booking_test_recipient'=>$email]];
$calls=[];$transport=static function($method,$url,$headers,$body)use(&$calls){$calls[]=[$method,$url,$headers,$body];if(str_contains($url,'oauth2'))return [200,['access_token'=>'fixture-token']];if($method==='DELETE')return [204,[]];return [$method==='POST'?201:200,['id'=>'fixture-bk-1','onlineMeeting'=>['joinUrl'=>'https://teams.microsoft.com/l/meetup-join/booking-ci']]];};
$writer=new GraphCalendarWriter($cfg,$transport);$sync=new BookingGraphSync($worker,$writer);
ck(!$writer->bookingAllowed($admin,'other-contact@example.invalid'),'staging recipient gateway');
ck(BookingGraphSync::link($s,$bid)==='','no synthetic link before write');
$path=sys_get_temp_dir().'/sm-booking-list-'.bin2hex(random_bytes(8)).'.json';
SprechstundenManager\Config::create($path,$cfg+['database'=>['dsn'=>'mysql:dbname=sm_test','username'=>'fixture','password'=>'fixture']]);
try{
    $web=new PortalStore($db,$org,$s->user,null,$path);$controller=new SprechstundenManager\PortalController($web);
    $filter=['scope'=>'list','quick'=>[6=>'Ausstehend']];
    $page=$controller->page('bookings','',false,$filter);
    ck(str_contains($page,'1 von 2')&&str_contains($page,'id="slot-'.$sid.'"')&&!str_contains($page,'id="slot-'.$sid2.'"'),'booking list pending only approved staging recipient');
    $page=$controller->page('bookings','',false,['scope'=>'list','quick'=>[6=>'Nicht freigegeben']]);
    ck(str_contains($page,'1 von 2')&&!str_contains($page,'id="slot-'.$sid.'"')&&str_contains($page,'id="slot-'.$sid2.'"'),'booking list unapproved staging recipient');
    ck(count($calls)===0,'booking list never calls Microsoft Graph');
}finally{unlink($path);}

ck($sync->run()['synced']===1,'booked appointment created');
ck(count($calls)===2&&json_decode($calls[1][3],true)['attendees'][0]['emailAddress']['address']===$email,'only approved attendee invited');
ck(BookingGraphSync::link($s,$bid)!=='','confirmed Teams link stored');
ck(BookingGraphSync::link($s,$bid2)==='','unapproved attendee excluded');
ck($sync->run()['synced']===0&&count($calls)===2,'second run idempotent');
$s->transaction(fn()=>DeliveryQueue::enqueue($s,$bid,'confirmation',gmdate('Y-m-d H:i:s')));
$jid=(int)$s->one('SELECT id FROM delivery_jobs WHERE booking_id=?',[$bid])['id'];$m=(new DeliveryQueue($s))->preview($jid);
ck(str_contains($m->text,'https://teams.microsoft.com/')&&$m->calendar===null,'mail contains actual Teams link without duplicate calendar attachment');
$s->reschedule($sid,$date.'T14:00');
$controller=new SprechstundenManager\PortalController($s);
$pendingList=fn()=>$controller->page('bookings','',false,['scope'=>'list','quick'=>[6=>'Outlook-Aktualisierung ausstehend']]);
$pendingDetail=fn()=>$controller->page('bookings','',false,['edit'=>(string)$sid,'record'=>'details']);
ck(str_contains($pendingList(),'id="slot-'.$sid.'"')&&str_contains($pendingDetail(),'Outlook-Aktualisierung ausstehend'),'moved booking flagged in list filter and details before sync');
ck(count($calls)===2,'displaying moved appointment never initiates Graph writes');
ck(BookingGraphSync::link($s,$bid)==='','outdated link withheld until update');
ck($sync->run()['synced']===1&&$calls[2][0]==='PATCH','same event updated');
ck(!str_contains($pendingList(),'id="slot-'.$sid.'"')&&!str_contains($pendingDetail(),'Outlook-Aktualisierung ausstehend')&&BookingGraphSync::link($s,$bid)!=='','successful patch clears pending status and restores link');
ck(!array_key_exists('transactionId',json_decode($calls[2][3],true))&&!array_key_exists('isOnlineMeeting',json_decode($calls[2][3],true))&&!array_key_exists('onlineMeetingProvider',json_decode($calls[2][3],true)),'PATCH preserves provider, meeting and original idempotency key');
$s->run("UPDATE consultation_slots SET status='cancelled' WHERE id=?",[$sid]);
ck($sync->run()['deleted']===1&&$calls[3][0]==='DELETE','cancel only owned event');
ck($sync->run()['deleted']===0,'repeat cancellation does nothing');
