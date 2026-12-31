<?php
declare(strict_types=1);
require_once __DIR__.'/profile_revision_fixture.php';
require dirname(__DIR__).'/app/bootstrap.php';
require dirname(__DIR__).'/app/PortalController.php';
use SprechstundenManager\{PortalStore,PortalAuth,Users,ConsultationTypes,PortalController,GroupRegistration,MessageOutbox,SmtpChannel,SmtpFailure,OpenSessionPlans,Config,PortalDenied,ContactLifecycle};
$db=SprechstundenManager\database(['dsn'=>getenv('TEST_DSN'),'username'=>getenv('TEST_DB_USER'),'password'=>getenv('TEST_DB_PASSWORD')]);
if($db->query('SELECT DATABASE()')->fetchColumn()!=='sm_test')throw new RuntimeException('CI only');
function ck($v,$msg){if(!$v)throw new RuntimeException('FAIL '.$msg);echo 'PASS '.$msg.PHP_EOL;}
function deny(callable $f,string $msg){try{$f();}catch(InvalidArgumentException|PortalDenied){ck(true,$msg);return;}throw new RuntimeException('FAIL accepted '.$msg);}
final class GroupFixtureChannel implements SmtpChannel{
 public array $writes=[];private array $replies=['220 ready','250 STARTTLS','220 go','250 AUTH PLAIN','235 accepted','250 sender','250 recipient','354 data','250 accepted','221 bye'];
 public function read():string{if(!$this->replies)throw new SmtpFailure('response_unavailable');return array_shift($this->replies);} public function write(string $data):void{$this->writes[]=$data;} public function startTls():void{} public function close():void{}
 public function token(string $kind):string{$mime=implode('',$this->writes);if(!preg_match('/Content-Transfer-Encoding: base64\r\n\r\n(.*?)\r\n\.\r\n/s',$mime,$m)||!preg_match('/\?group='.$kind.'#([a-f0-9]{64})/',base64_decode($m[1]),$matches))throw new RuntimeException('Missing token in captured MIME');return $matches[1];}
}
// Exercise the exact migration DDL against an isolated copy of the pre-032
// group table containing a verified cancelled and a pending legacy record.
$legacy='ci_group_legacy_'.bin2hex(random_bytes(5));
$db->exec('CREATE TABLE '.$legacy.' LIKE group_registrations');
try {
    $db->exec('ALTER TABLE '.$legacy.' DROP INDEX uq_group_active_email, DROP INDEX ix_group_email_history, DROP COLUMN active_email, ADD UNIQUE KEY uq_group_email(occurrence_id,email)');
    $db->exec("INSERT INTO ".$legacy."(id,occurrence_id,email,display_name,status,manage_hash,verified_at,privacy_url) VALUES(81,11,'legacy@example.invalid','Legacy verified','cancelled',REPEAT('b',64),'2020-01-01 10:00:00','https://example.invalid/privacy'),(82,11,'pending@example.invalid','Legacy pending','pending',NULL,NULL,'https://example.invalid/privacy')");
    $before=$db->query('SELECT * FROM '.$legacy.' ORDER BY id')->fetchAll(\PDO::FETCH_ASSOC);
    $migration=str_replace('group_registrations',$legacy,file_get_contents(dirname(__DIR__).'/database/migrations/032_group_registration_history.sql'));
    foreach(explode(';',$migration) as $sql)if(trim($sql)!=='')$db->exec($sql);
    $after=$db->query('SELECT * FROM '.$legacy.' ORDER BY id')->fetchAll(\PDO::FETCH_ASSOC);
    ck($after[0]['active_email']===null&&$after[1]['active_email']==='pending@example.invalid','legacy cancelled and active grouping derived without rewriting rows');
    foreach($after as &$row)unset($row['active_email']);unset($row);
    ck($before===$after,'all previous group fields byte-for-byte unchanged after migration');
    foreach(explode(';',$migration) as $sql)if(trim($sql)!=='')$db->exec($sql);
    ck(true,'group history migration restart safe');
}finally{$db->exec('DROP TABLE '.$legacy);}
$db->exec("INSERT INTO organizations(name,timezone) VALUES('Groups CI','Europe/Berlin')");$org=(int)$db->lastInsertId();
$admin=Users::create($db,$org,'group-admin@example.invalid','CI-group-password-123!','administrator');
$dir=sys_get_temp_dir().'/sm-group-'.bin2hex(random_bytes(8));mkdir($dir,0700);$path=$dir.'/config.json';
$cfg=['mode'=>'production','public_base_url'=>'https://example.invalid/sm/','database'=>['dsn'=>'mysql:dbname=sm_test','username'=>'test','password'=>'test'],'smtp_delivery'=>['enabled'=>true,'live_approved'=>true,'host'=>'smtp.example.invalid','port'=>587,'username'=>'fixture','password'=>'fixture-secret','sender'=>'stage@example.invalid']];
Config::create($path,$cfg);
try {
 $s=new PortalStore($db,$org,['id'=>$admin,'organization_id'=>$org,'email'=>'group-admin@example.invalid','roles'=>PortalAuth::roles($db,$admin)],null,$path);
 $guest=new PortalStore($db,$org,null,null,$path);$groups=new GroupRegistration($guest);$plans=new OpenSessionPlans($s);$out=new MessageOutbox($guest);$c=new PortalController($s);
 $s->setModules(PortalStore::MODULES);
 $c->act('profile',['profile_revision'=>renderedProfileRevision($s,$admin),'id'=>(string)$admin,'name'=>'Group Host','email'=>'','phone'=>'','bio'=>'','published'=>'1']);
 $type=ConsultationTypes::create($db,$org,'Groups CI',60);
 $page=$s->saveLanding(0,['title'=>'Independent group landing','intro'=>'CI','privacy'=>'https://example.invalid/privacy','imprint'=>'https://example.invalid/imprint','sections'=>['appointment']],true,0);
 $date=(new DateTimeImmutable('next monday',new DateTimeZone('Europe/Berlin')))->format('Y-m-d');
 $fields=['host'=>(string)$admin,'first'=>$date,'last'=>$date,'start'=>'11:00','end'=>'12:00','repeat'=>'once','format'=>'online','place'=>'','link'=>'https://teams.microsoft.com/l/meetup-join/group-private','exceptions'=>'','capacity'=>'1'];
 $plan=$plans->save(0,$type,$page,$fields,'planned');$oid=(int)$s->one('SELECT id FROM open_session_occurrences WHERE plan_id=?',[$plan])['id'];
 $html=(new PortalController($guest))->publicPage($page);ck(str_contains($html,'group_request')&&str_contains($html,'1 von 1')&&!str_contains($html,'group-private'),'public form without private meeting link');
 deny(fn()=>$groups->request($page+1000,$oid,'a@example.invalid','A'),'wrong landingpage rejected');
 $s->run("INSERT INTO calendar_blocks(organization_id,advisor_id,starts_at,ends_at,kind,label) SELECT ?,?,starts_at,ends_at,'absence','CI legacy conflict' FROM open_session_occurrences WHERE id=?",[$org,$admin,$oid]);$block=$s->id();
 deny(fn()=>$groups->request($page,$oid,'blocked@example.invalid','Blocked'),'legacy conflict rejects new group registrations');
 ck(!$s->one("SELECT id FROM group_registrations WHERE occurrence_id=? AND email='blocked@example.invalid'",[$oid]),'blocked registration leaves no phantom seat');
 $s->run('DELETE FROM calendar_blocks WHERE id=? AND organization_id=?',[$block,$org]);
 $offerRevision=static function(string $html,string $name):string{
     if(!preg_match('/name="'.preg_quote($name,'/').'" value="([a-f0-9]{64})"/',$html,$m))throw new RuntimeException('Missing group revision '.$name);
     return $m[1];
 };
 $seen=$offerRevision($html,'group_revision');
 $s->run('UPDATE open_session_occurrences SET ends_at=DATE_ADD(ends_at,INTERVAL 1 MINUTE) WHERE id=?',[$oid]);
 deny(fn()=>$groups->request($page,$oid,'a@example.invalid','A',$seen),'stale group form rejected after duration change');
 ck(!$groups->occupied($oid),'stale form reserves no seat');
 $s->run('UPDATE open_session_occurrences SET ends_at=DATE_SUB(ends_at,INTERVAL 1 MINUTE) WHERE id=?',[$oid]);
 $groups->request($page,$oid,'a@example.invalid','A',$seen);$groups->request($page,$oid,'a@example.invalid','A');$groups->request($page,$oid,'b@example.invalid','B');
 ck($groups->occupied($oid)===1,'one temporary seat only');ck(!$s->one('SELECT id FROM contacts WHERE organization_id=?',[$org]),'unverified identities not in contact directory');
 $channels=[];$connector=function()use(&$channels){$ch=new GroupFixtureChannel();$channels[]=$ch;return $ch;};
 $s->run("INSERT INTO calendar_blocks(organization_id,advisor_id,starts_at,ends_at,kind,label) SELECT ?,?,starts_at,ends_at,'absence','CI imported queued conflict' FROM open_session_occurrences WHERE id=?",[$org,$admin,$oid]);$block=$s->id();
 ck($out->dispatch($cfg,$connector)===0&&count($channels)===0,'conflict defers already queued group verification without SMTP');
 ck(count($s->rows("SELECT id FROM message_outbox WHERE organization_id=? AND kind='group_verify' AND state='queued' AND error_code='schedule_conflict' AND sealed_body IS NOT NULL",[$org]))===2,'verification capabilities preserved');
 $s->run('DELETE FROM calendar_blocks WHERE id=? AND organization_id=?',[$block,$org]);
 ck($out->dispatch($cfg,$connector)===2&&count($channels)===2,'confirmation mail deduplicated and dispatched after conflict resolved');
 $a=$channels[0]->token('confirm');$b=$channels[1]->token('confirm');
 $mb=$groups->confirm($b);
 // Advance this connection's clock beyond A's hold while PHP still sees a valid token.
 $db->exec('SET timestamp='.(time()+1900));
 try{
     deny(fn()=>$groups->confirm($a),'expired seat cannot be claimed after waitlist promotion');
     ck(!$s->one("SELECT id FROM group_registrations WHERE occurrence_id=? AND status='confirmed'",[$oid]),'late confirmation and its provisional promotion rolled back together');
 }finally{$db->exec('SET timestamp=0');}
 // A different advisor remains free. The participant, however, has a
 // parallel individual booking that appeared after the verification email.
 $secondAdvisor=Users::create($db,$org,'group-other@example.invalid','CI-group-extra-541!','advisor');
 $parallelBooking=static function(int $contactId,int $occurrence)use($s,$org,$type,$secondAdvisor):int{
     $s->run("INSERT INTO consultation_slots(organization_id,type_id,advisor_id,starts_at,ends_at,status)
         SELECT ?,?,?,DATE_SUB(starts_at,INTERVAL 15 MINUTE),DATE_ADD(starts_at,INTERVAL 15 MINUTE),'booked' FROM open_session_occurrences WHERE id=?",[$org,$type,$secondAdvisor,$occurrence]);
     $slot=$s->id();
     $s->run("INSERT INTO bookings(slot_id,contact_id) VALUES(?,?)",[$slot,$contactId]);
     return $slot;
 };
 $removeFixture=static function(int $slot)use($s,$org):void{
     $s->run("DELETE FROM bookings WHERE slot_id=?",[$slot]);
     $s->run("DELETE FROM consultation_slots WHERE organization_id=? AND id=?",[$org,$slot]);
 };
 $contactA=$s->transaction(fn()=>ContactLifecycle::findOrReactivate($s,'a@example.invalid','A','','booking',$secondAdvisor));
 $conflictSlot=$parallelBooking($contactA,$oid);
 deny(fn()=>$groups->confirm($a),'partial overlap with individual booking blocks group confirmation');
 ck($groups->manage($mb)['status']==='waiting'&&$groups->occupied($oid)===1,'rejected confirmation preserves existing hold and waitlist');
 $s->run("UPDATE consultation_slots SET status='cancelled' WHERE id=?",[$conflictSlot]);
 $ma=$groups->confirm($a);
 $removeFixture($conflictSlot);
 ck($groups->manage($ma)['status']==='confirmed'&&$groups->manage($mb)['status']==='waiting','reserved seat and waitlist even on reversed confirmation order');
 // A pre-migration page can still reach the legacy plan importer. An
 // attempted replacement must roll back both the document and its schedule.
 $s->run("UPDATE open_session_plans SET legacy_kind='published' WHERE id=? AND organization_id=?",[$plan,$org]);
 $originalLanding=PortalStore::landingRevision($s->landingRecord($page));
 $originalTimes=$s->one('SELECT starts_at,ends_at,calendar_sequence FROM open_session_occurrences WHERE id=?',[$oid]);
 foreach([['enabled'=>'1','start'=>'13:00','end'=>'14:00']+$fields,['enabled'=>'0']] as $legacySettings){
     try{
         $s->saveLanding($type,['title'=>'Legacy reschedule','intro'=>'CI','privacy'=>'https://example.invalid/privacy','imprint'=>'https://example.invalid/imprint','sections'=>['appointment'],'open_settings'=>$legacySettings],true,$page);
         throw new RuntimeException('Legacy import changed an occupied plan');
     }catch(InvalidArgumentException $blocked){
         ck(str_contains($blocked->getMessage(),'Anmeldungen vorhanden'),'legacy import blocked by registrations');
     }
     ck($originalLanding===PortalStore::landingRevision($s->landingRecord($page))&&$originalTimes===$s->one('SELECT starts_at,ends_at,calendar_sequence FROM open_session_occurrences WHERE id=?',[$oid]),'rejected import preserves page revision, time and calendar sequence');
 }
 $s->run("UPDATE open_session_plans SET legacy_kind=NULL WHERE id=? AND organization_id=?",[$plan,$org]);
 deny(fn()=>$groups->confirm($a),'confirmation token single use');
 deny(fn()=>$groups->manage(str_repeat('a',64)),'invalid management token');
 ck($groups->manage($ma)['join']==='','no link before start');
 $s->run("INSERT INTO calendar_blocks(organization_id,advisor_id,starts_at,ends_at,kind,label) SELECT ?,?,starts_at,ends_at,'absence','CI imported acknowledgement conflict' FROM open_session_occurrences WHERE id=?",[$org,$admin,$oid]);$block=$s->id();
 $before=count($channels);ck($out->dispatch($cfg,$connector)===0&&count($channels)===$before,'conflict defers already queued management emails without losing enrollment');
 ck(count($s->rows("SELECT id FROM message_outbox WHERE organization_id=? AND kind='group_ack' AND state='queued' AND error_code='schedule_conflict' AND sealed_body IS NOT NULL",[$org]))===2,'personal management capabilities retained');
 $s->run('DELETE FROM calendar_blocks WHERE id=? AND organization_id=?',[$block,$org]);
 ck($out->dispatch($cfg,$connector)===2,'management emails dispatched after conflict resolved');
 $contact=(int)$s->one("SELECT id FROM contacts WHERE organization_id=? AND email='a@example.invalid'",[$org])['id'];
 ck(str_contains($c->page('contacts','',false,['contact'=>(string)$contact]),'Gruppenanmeldungen'),'contact history links group registration');
 deny(fn()=>(new ContactLifecycle($s))->delete($contact),'linked contact protected');
 $openDetail=fn()=>explode('id="session-plan-dialog"',$c->page('sessions','',false,['edit'=>(string)$plan,'occurrence'=>(string)$oid]),2)[1]??'';
 $detail=$openDetail();
 ck(str_contains($detail,'Anmeldungen vorhanden')&&str_contains($detail,'Einzeltermin absagen')&&!str_contains($detail,'session_edit_occurrence'),'registration prevents unsafe edits but still permits cancellation');
 $seriesDetail=explode('id="session-plan-dialog"',$c->page('sessions','',false,['edit'=>(string)$plan]),2)[1]??'';
 ck(str_contains($seriesDetail,'data-confirm-blocked="Anmeldungen vorhanden')&&!str_contains($seriesDetail,'value="session_save"'),'series deletion and editing guarded before submission');
 deny(fn()=>$plans->remove($plan,'delete_occurrence',$oid),'registered event cannot be deleted');
 deny(fn()=>$plans->move($plan,$oid,$date,'13:00','14:00'),'registered event cannot be silently moved');
 $contactB=(int)$groups->manage($mb)['contact_id'];
 $eventStart=PortalStore::fromUtc($groups->event($oid)['starts_at']);
 $eventEnd=PortalStore::fromUtc($groups->event($oid)['ends_at']);
 $s->assertContactAvailable($contactB,$eventStart,$eventEnd);
 $s->assertContactAvailable($contactA,$eventEnd,$eventEnd->modify('+30 minutes'));
 deny(fn()=>$s->assertContactAvailable($contactA,$eventStart,$eventEnd),'confirmed group participant cannot be assigned a simultaneous individual appointment');
 $conflictSlot=$parallelBooking($contactB,$oid);
 $groups->cancel($ma);
 ck($groups->manage($mb)['status']==='waiting'&&$groups->occupied($oid)===0,'new conflict prevents automatic promotion without deleting the waiting entry');
 ck(str_contains($groups->publicForm(['open'=>['occurrence_id'=>$oid,'capacity'=>1]],$page,false),'1 von 1 Plätzen verfügbar'),'blocked waiting entry does not reserve a seat');
 $s->run("UPDATE consultation_slots SET status='cancelled' WHERE id=?",[$conflictSlot]);
 $groups->sweep();
 $removeFixture($conflictSlot);
 ck($groups->manage($mb)['status']==='confirmed'&&$groups->occupied($oid)===1,'waiting list promoted after cancellation');
 ck($out->dispatch($cfg,$connector)===2,'cancellation and promotion mails dispatched');
 $s->run("UPDATE open_session_occurrences SET starts_at=DATE_SUB(UTC_TIMESTAMP(),INTERVAL 1 MINUTE),ends_at=DATE_ADD(UTC_TIMESTAMP(),INTERVAL 1 MINUTE) WHERE id=?",[$oid]);
 ck(str_contains($c->page('sessions'),'Läuft gerade'),'session list flags live occurrence');
 ck(str_contains($c->page('sessions','',false,['edit'=>(string)$plan]),'Läuft gerade'),'series view flags live occurrence');
 $liveReport=(new SprechstundenManager\Reporting($s))->data(['year'=>'all'])['sessions'];
 $liveMeeting=array_column($liveReport['meetings'],null,'id')[$oid];
 ck($liveMeeting['status']==='Läuft gerade'&&$liveMeeting['report_status']==='Ausstehend','live session not counted as overdue report');
 ck(str_contains($openDetail(),'Läuft gerade'),'ongoing event is not expired');
 ck(str_contains($groups->manage($mb)['join'],'group-private'),'confirmed guest obtains link only during meeting');
 $s->run("INSERT INTO calendar_blocks(organization_id,advisor_id,starts_at,ends_at,kind,label) SELECT ?,?,starts_at,ends_at,'absence','CI imported live conflict' FROM open_session_occurrences WHERE id=?",[$org,$admin,$oid]);$block=$s->id();
 ck($groups->manage($mb)['status']==='confirmed'&&$groups->manage($mb)['join']==='','conflicting live occurrence suppresses join without deleting registration');
 $s->run('DELETE FROM calendar_blocks WHERE id=? AND organization_id=?',[$block,$org]);
 ck(str_contains($groups->manage($mb)['join'],'group-private'),'removing conflict restores join without issuing a new token');
 ck(!str_contains((new PortalController($guest))->publicPage($page),'group-private'),'meeting link withheld even during meeting');
 $s->run("UPDATE open_session_occurrences SET starts_at=DATE_SUB(UTC_TIMESTAMP(),INTERVAL 2 HOUR),ends_at=DATE_SUB(UTC_TIMESTAMP(),INTERVAL 1 HOUR) WHERE id=?",[$oid]);
 $bid=(int)$s->one("SELECT id FROM group_registrations WHERE occurrence_id=? AND email='b@example.invalid'",[$oid])['id'];
 (new GroupRegistration($s))->attendance($bid,$oid,'present');
 ck($groups->manage($mb)['attendance']==='present'&&$groups->manage($mb)['join']==='','manual attendance stored after event, link expired');
 ck(str_contains((new GroupRegistration($s))->adminTable($oid),'Teilgenommen'),'attendance rendered for administrator');
 $report=new SprechstundenManager\Reporting($s);$reportData=$report->data(['year'=>'all'])['sessions'];
 foreach(['overview','sessions','participants'] as $tab){
     $html=$report->render(['report_tab'=>$tab,'year'=>'all','type_filter'=>(string)$type]);
     $prefix='?page=sessions&amp;edit='.$plan.'&amp;occurrence='.$oid.'&amp;from_report=1&amp;report_list='.$tab.'&amp;';
     ck(str_contains($html,$prefix),'group link retains source report tab '.$tab);
     $url=html_entity_decode($prefix.explode('"',explode($prefix,$html,2)[1],2)[0]);
     parse_str(parse_url($url,PHP_URL_QUERY),$query);
     $query['redirect']='https://example.invalid/';
     parse_str(ltrim($report::originSuffix($query),'&'),$afterSave);
     ck(!isset($afterSave['redirect'])&&!isset($afterSave['edit']),'only report filters cross redirect');
     $return=$report->occurrenceReturn($oid,$afterSave);
     ck(str_starts_with($return,'?page=reports&report_tab='.$tab.'&from=')&&str_contains($return,'type_filter='.$type.'&')&&str_ends_with($return,'year=all'),'filtered group return after save '.$tab);
     $dialog=$c->page('sessions','',false,$query);
     ck(str_contains($dialog,'href="'.htmlspecialchars($return,ENT_QUOTES,'UTF-8').'"'),'close dialog restores group report '.$tab);
 }
 ck($reportData['registration_meetings'][0]['present']===1&&$reportData['total']['participations']===0,'manual attendance reported separately without duplicate Teams counts');
 ck(str_contains($report->csv('groups',['year'=>'all']),$reportData['registration_meetings'][0]['starts_at']),'manual attendance export retains planned start');
 ck(str_contains($report->csv('groups',['year'=>'all']),'b@example.invalid'),'group participant CSV with attendance');
 ck($reportData['registration_totals']['past_confirmed']===1&&$reportData['registration_totals']['attendance_coverage']===100&&$reportData['registration_totals']['no_show_rate']===0,'classified participation statistics');
 (new GroupRegistration($s))->attendance($bid,$oid,'unknown');
 $tot=$report->data(['year'=>'all'])['sessions']['registration_totals'];
 ck($tot['past_confirmed']===1&&$tot['attendance_coverage']===0&&$tot['no_show_rate']===null,'unclassified attendance is not a no-show');
 (new GroupRegistration($s))->attendance($bid,$oid,'absent');
 $tot=$report->data(['year'=>'all'])['sessions']['registration_totals'];
 ck($tot['attendance_coverage']===100&&$tot['no_show_rate']===100,'explicit no-show is counted');
 (new GroupRegistration($s))->attendance($bid,$oid,'present');


 $plan2=$plans->save(0,$type,$page,$fields,'planned');$oid2=(int)$s->one('SELECT id FROM open_session_occurrences WHERE plan_id=?',[$plan2])['id'];
 $groups->request($page,$oid2,'c@example.invalid','C');$groups->request($page,$oid2,'d@example.invalid','D');$i=count($channels);ck($out->dispatch($cfg,$connector)===2,'new group confirmation mail');
 $md=$groups->confirm($channels[$i+1]->token('confirm'));ck($groups->manage($md)['status']==='waiting','new waiting guest');
 $s->run("UPDATE group_registrations SET verify_until=DATE_SUB(UTC_TIMESTAMP(),INTERVAL 1 SECOND) WHERE occurrence_id=? AND status='pending'",[$oid2]);
 ck($groups->occupied($oid2)===0&&str_contains($groups->publicForm(['open'=>['occurrence_id'=>$oid2,'capacity'=>1]],$page,false),'0 von 1 Plätzen verfügbar'),'landing page reserves the released seat for the verified waitlist before sweep');
 ck($groups->manage($md)['status']==='waiting','reading seat count does not trigger a promotion');
 $groups->sweep();
 ck($groups->manage($md)['status']==='confirmed','expired holds promote verified waiting guest');
 $plans->remove($plan2,'cancel_occurrence',$oid2);ck($groups->manage($md)['status']==='event_cancelled','event cancellation retains history');
 ck($out->dispatch($cfg,$connector)===1,'stale promotion superseded, event cancellation sent');
 deny(fn()=>$groups->request($page,$oid2,'c@example.invalid','C'),'cancelled event registration blocked');
 (new ContactLifecycle($s))->archive($contact);
 $plan3=$plans->save(0,$type,$page,$fields,'planned');$oid3=(int)$s->one('SELECT id FROM open_session_occurrences WHERE plan_id=?',[$plan3])['id'];
 $groups->request($page,$oid3,'a@example.invalid','A');
 ck((bool)$s->one('SELECT contact_id FROM contact_archives WHERE contact_id=?',[$contact]),'unverified registration cannot reactivate archived contact');
 $i=count($channels);ck($out->dispatch($cfg,$connector)===1,'verification mail for returning participant');
 $mr=$groups->confirm($channels[$i]->token('confirm'));
 ck(!$s->one('SELECT contact_id FROM contact_archives WHERE contact_id=?',[$contact])&&(int)$groups->manage($mr)['contact_id']===$contact,'verified returning participant reactivates immutable contact identity');
 ck($groups->manage($ma)['status']==='cancelled','previous cancellation retained for new occurrence');
 // Reschedule only to a compatible published occurrence, preserve old history, promote fairly.
 $nextDate=(new DateTimeImmutable($date))->modify('+7 days')->format('Y-m-d');
 $plan4=$plans->save(0,$type,$page,array_replace($fields,['first'=>$nextDate,'last'=>$nextDate]),'planned');
 $oid4=(int)$s->one('SELECT id FROM open_session_occurrences WHERE plan_id=?',[$plan4])['id'];
 $groups->request($page,$oid3,'waiting-move@example.invalid','Waiting guest');
 $i=count($channels);$out->dispatch($cfg,$connector);
 $tokens=[];foreach(array_slice($channels,$i) as $ch){try{$tokens[]=$ch->token('confirm');}catch(RuntimeException){}}
 ck(count($tokens)===1,'one new verification token for waiting guest');$mw=$groups->confirm($tokens[0]);
 ck($groups->manage($mw)['status']==='waiting','source waiting list before move');
 $s->run("INSERT INTO group_registrations(occurrence_id,email,display_name,status,hold_seat,verify_until,privacy_url) VALUES(?,?,?,'pending',1,DATE_ADD(UTC_TIMESTAMP(),INTERVAL 5 MINUTE),?)",[$oid4,$groups->manage($mr)['email'],'Prior attempt','https://example.invalid/privacy']);
 $attempt=$s->id();
 deny(fn()=>$groups->move($mr,$oid4),'live verification on target protects reserved seat');
 $s->run('UPDATE group_registrations SET verify_until=DATE_SUB(UTC_TIMESTAMP(),INTERVAL 1 MINUTE) WHERE id=?',[$attempt]);
 ck(str_contains($groups->screen('manage',$mr),'group_move'),'participant can choose a compatible free occurrence');
 deny(fn()=>$groups->move($mr,$oid2),'cancelled target rejected without releasing source');
 deny(fn()=>$groups->move($mr,$oid3),'same target rejected');
 ck($groups->manage($mr)['status']==='confirmed','source still confirmed after invalid move');
 $seenTarget=$offerRevision($groups->screen('manage',$mr),'group_target_'.$oid4);
 $s->run('UPDATE open_session_occurrences SET starts_at=DATE_ADD(starts_at,INTERVAL 1 MINUTE) WHERE id=?',[$oid4]);
 deny(fn()=>$groups->move($mr,$oid4,$seenTarget),'stale group destination rejected after time change');
 ck($groups->manage($mr)['status']==='confirmed'&&!$groups->occupied($oid4),'stale move preserves confirmed seat and leaves target free');
 $s->run('UPDATE open_session_occurrences SET starts_at=DATE_SUB(starts_at,INTERVAL 1 MINUTE) WHERE id=?',[$oid4]);
 $waitingSource=$offerRevision($groups->screen('manage',$mw),'group_source');
 $seenSource=$offerRevision($groups->screen('manage',$mr),'group_source');
 deny(fn()=>$groups->move($mr,$oid4,$seenTarget,''),'missing source revision rejected for public move');
 $conflictSlot=$parallelBooking($contactA,$oid4);
 ck(!str_contains($groups->screen('manage',$mr),'group_target_'.$oid4.'"'),'rebooking hides a destination with a new personal conflict');
 deny(fn()=>$groups->move($mr,$oid4,$seenTarget,$seenSource),'stale selection cannot book a group over a different advisor appointment');
 ck($groups->manage($mr)['status']==='confirmed'&&$groups->manage($mw)['status']==='waiting','failed move retains seat and prior queue order');
 $s->run("UPDATE consultation_slots SET status='cancelled' WHERE id=?",[$conflictSlot]);
 $new=$groups->move($mr,$oid4,$seenTarget,$seenSource);
 $removeFixture($conflictSlot);
 deny(fn()=>$groups->cancel($mw,$waitingSource),'old waitlist tab cannot cancel a newly promoted place');
 ck($groups->manage($mw)['status']==='confirmed','promoted seat preserved');
 ck($s->one('SELECT status FROM group_registrations WHERE id=?',[$attempt])['status']==='expired','move releases expired target attempt without a prior sweep');
 $s->run("DELETE FROM group_registrations WHERE id=? AND status='expired'",[$attempt]);
 ck($new!==$mr&&$groups->manage($new)['status']==='confirmed'&&(int)$groups->manage($new)['occurrence_id']===$oid4,'new distinct verified confirmed registration');
 ck($groups->manage($mr)['status']==='cancelled'&&$groups->manage($mw)['status']==='confirmed','old row retained, waiting guest promoted');
 $waitingId=(int)$groups->manage($mw)['id'];
 ck($s->one("SELECT id FROM message_outbox WHERE organization_id=? AND entity_id=? AND kind='group_ack' AND state='superseded' AND sealed_body IS NULL",[$org,$waitingId]),'obsolete queued waitlist notice retired on promotion');
 $offset=count($channels);$out->dispatch($cfg,$connector);
 $sentLinks=[];
 foreach(array_slice($channels,$offset) as $mail){
     try{$sentLinks[]=$mail->token('manage');}catch(RuntimeException){}
 }
 ck(count(array_keys($sentLinks,$mw,true))===1,'promotion delivers original management link exactly once');
 ck($s->one("SELECT id FROM message_outbox WHERE organization_id=? AND entity_id=? AND kind='group_promoted' AND state='sent' AND sealed_body IS NULL",[$org,$waitingId]),'current confirmation delivered and encrypted body cleared');
 ck((int)$groups->manage($new)['contact_id']===$contact,'same contact identity across rescheduling');
 deny(fn()=>$groups->move($mr,$oid4),'old cancellation token cannot move again');
 deny(fn()=>$groups->move($mw,$oid4),'full destination cannot release another participant');
 ck($groups->manage($mw)['status']==='confirmed'&&$groups->occupied($oid3)===1&&$groups->occupied($oid4)===1,'capacity preserved after failed rescheduling');
 ck(count($s->rows("SELECT id FROM group_registrations WHERE contact_id=? AND occurrence_id IN (?,?)",[$contact,$oid3,$oid4]))===2,'source and destination both retained in participant history');
 // Re-registering after a cancellation for the identical occurrence must not
 // overwrite the original verified row, attendance, privacy version or token.
 $previous=$groups->manage($new);
 $groups->cancel($new);
 $groups->request($page,$oid4,'a@example.invalid','Returning A');
 $groups->request($page,$oid4,'a@example.invalid','Duplicate attempt');
 $after=$s->rows("SELECT id,status,display_name,verified_at,privacy_url FROM group_registrations WHERE occurrence_id=? AND email=? ORDER BY id",[$oid4,'a@example.invalid']);
 ck(count($after)===2&&$after[0]['status']==='cancelled'&&$after[1]['status']==='pending','same occurrence re-registration creates exactly one new row');
 ck($after[0]['id']===$previous['id']&&$after[0]['verified_at']===$previous['verified_at']&&$after[0]['privacy_url']===$previous['privacy_url']&&$after[0]['display_name']===$previous['display_name'],'all previous history fields retained');
 ck($groups->manage($new)['status']==='cancelled','old management token cannot access the new registration');
 // Earlier occurrences with live holds are deliberately not changed by sweep.
 // The 201st expired hold must nevertheless be processed in this worker run.
 $seedDate=new DateTimeImmutable($nextDate.' 11:00:00',new DateTimeZone('Europe/Berlin'));
 $firstBlocked=0;$lateOpen=0;
 for($n=1;$n<=201;$n++){
     $start=$seedDate->modify('+'.$n.' days');$utc=$start->setTimezone(new DateTimeZone('UTC'));
     $s->run('INSERT INTO open_session_occurrences(plan_id,local_date,starts_at,ends_at) VALUES(?,?,?,?)',[$plan4,$start->format('Y-m-d'),$utc->format('Y-m-d H:i:s'),$utc->modify('+1 hour')->format('Y-m-d H:i:s')]);
     $id=$s->id();
     if($n===1)$firstBlocked=$id;if($n===201)$lateOpen=$id;
     $until=$n===201?gmdate('Y-m-d H:i:s',time()-60):gmdate('Y-m-d H:i:s',time()+3600);
     $s->run("INSERT INTO group_registrations(occurrence_id,email,display_name,status,hold_seat,verify_until,privacy_url) VALUES(?,?,?,'pending',1,?,?)",[$id,'blocked-'.$n.'@example.invalid','Hold fixture',$until,'https://example.invalid/privacy']);
 }
 $groups->sweep();
 ck($s->one('SELECT status FROM group_registrations WHERE occurrence_id=?',[$firstBlocked])['status']==='pending','valid early hold retained');
 ck($s->one('SELECT status FROM group_registrations WHERE occurrence_id=?',[$lateOpen])['status']==='expired','expiry sweep reaches occurrences beyond first 200 unchanged holds');
 $choices=$groups->screen('manage',$mw);
 ck(str_contains($choices,'value="'.$lateOpen.'"'),'reschedule reaches available occurrence beyond 100 full earlier candidates');
 // Corrupt only the unsent acknowledgement of a new waiting guest.
 $out->dispatch($cfg,$connector);
 $groups->request($page,$oid3,'next-guest@example.invalid','Next guest');
 $offset=count($channels);
 ck($out->dispatch($cfg,$connector)===1,'next guest receives verification');
 $nextToken=$groups->confirm($channels[$offset]->token('confirm'));
 $waiting=$groups->manage($nextToken);
 ck($waiting['status']==='waiting','next guest waits while the current guest holds the seat');
 ck($s->run("UPDATE message_outbox SET sealed_body=? WHERE organization_id=? AND entity_id=? AND kind='group_ack' AND state='queued'",[random_bytes(60),$org,$waiting['id']])===1,'one damaged unsent waiting notice');
 $groups->cancel($mw);
 ck($groups->manage($mw)['status']==='cancelled','another guest’s damaged mail cannot roll back cancellation');
 ck($groups->manage($nextToken)['status']==='confirmed'&&$groups->occupied($oid3)===1,'promotion preserves current guest token and capacity');
 ck($s->one("SELECT id FROM audit_events WHERE organization_id=? AND event_code='group.link_unavailable' AND entity_id=?",[$org,$waiting['id']]),'missing link recorded without storing the token');
 ck($out->dispatch($cfg,$connector)===2,'cancellation and updated confirmation still dispatched');
 ck($s->one("SELECT id FROM message_outbox WHERE organization_id=? AND entity_id=? AND kind='group_ack' AND state='superseded' AND sealed_body IS NULL",[$org,$waiting['id']]),'corrupt acknowledgement cannot be retried');
 $updated=['title'=>'Independent group landing','intro'=>'CI','privacy'=>'https://example.invalid/Privacy','imprint'=>'https://example.invalid/imprint','sections'=>['appointment']];
 $s->saveLanding(0,$updated,false,$page);
 ck($groups->occupied($firstBlocked)===1,'privacy draft does not affect a reservation');
 $s->saveLanding(0,$updated,true,$page);
 ck($groups->occupied($firstBlocked)===0&&$groups->manage($nextToken)['status']==='confirmed','new notice releases old holds without changing confirmed registrations');



 // A series cancellation must update the exact calendar rows whose guests are notified.
 $plans->remove($plan3,'cancel');
 ck((int)$s->one('SELECT cancelled FROM open_session_occurrences WHERE id=?',[$oid3])['cancelled']===1&&$groups->manage($nextToken)['status']==='event_cancelled','series cancellation releases the same event and confirmed guest');
 ck((int)$s->one('SELECT cancelled FROM open_session_occurrences WHERE id=?',[$oid4])['cancelled']===0,'other plan remains open');
 deny(fn()=>$plans->remove($plan3,'cancel_occurrence',$oid3),'duplicate cancellation cannot enqueue another notification');
 deny(fn()=>$plans->remove($plan3,'cancel_occurrence',$oid4),'cannot cancel an occurrence of another series');
} finally {@unlink($dir.'/mfa.key');@unlink($path);@rmdir($dir);}
