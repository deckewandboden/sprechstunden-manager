<?php
declare(strict_types=1);
require dirname(__DIR__).'/app/bootstrap.php';
require dirname(__DIR__).'/app/PortalController.php';
use SprechstundenManager\{PortalStore,PortalAuth,Users,ConsultationTypes,Contacts,Questions,PrivacyRetention,PortalController,ContactLifecycle,PortalDenied,OpenSessionAttendance,QuestionWorkflow};
$db=SprechstundenManager\database(['dsn'=>getenv('TEST_DSN'),'username'=>getenv('TEST_DB_USER'),'password'=>getenv('TEST_DB_PASSWORD')]);
if($db->query('SELECT DATABASE()')->fetchColumn()!=='sm_test')throw new RuntimeException('CI only');
function ck($v,$msg){if(!$v)throw new RuntimeException('FAIL '.$msg);echo 'PASS '.$msg.PHP_EOL;}
function deny(callable $f,string $msg){try{$f();}catch(InvalidArgumentException|PortalDenied){ck(true,$msg);return;}throw new RuntimeException('FAIL accepted '.$msg);}
$db->exec("INSERT INTO organizations(name,timezone) VALUES('Privacy CI','Europe/Berlin')");$org=(int)$db->lastInsertId();
$admin=Users::create($db,$org,'privacy-admin@example.invalid','CI-privacy-password-123!','administrator');
$viewer=Users::create($db,$org,'privacy-viewer@example.invalid','CI-privacy-password-123!','viewer');
$advisor=Users::create($db,$org,'privacy-advisor@example.invalid','CI-privacy-password-123!','advisor');
$s=new PortalStore($db,$org,['id'=>$admin,'roles'=>PortalAuth::roles($db,$admin)]);
$v=new PortalStore($db,$org,['id'=>$viewer,'roles'=>PortalAuth::roles($db,$viewer)]);
$s->setModules(PortalStore::MODULES);
$p=new PrivacyRetention($s);$c=new PortalController($s);
$maturity=new ReflectionMethod(PrivacyRetention::class,'mature');
foreach([null,'','0000-00-00 00:00:00','2021-02-29 10:00:00','2020-03-30 24:00:00','invalid'] as $invalidDate){
    ck(!$maturity->invoke($p,$invalidDate,30),'invalid timestamp never authorizes erasure');
}
ck($maturity->invoke($p,'2020-02-29 10:00:00',30),'valid UTC leap date accepted');
ck(!$maturity->invoke($p,'2020-02-29 10:00:00',0),'disabled retention preserves historical data');
$bookingReady=new ReflectionMethod(PrivacyRetention::class,'bookingReady');
foreach([['0000-00-00 00:00:00','2020-01-01 10:00:00'],['2020-01-01 10:00:00','0000-00-00 00:00:00']] as [$endAt,$cancelAt]){
    ck(!$bookingReady->invoke($p,['ends_at'=>$endAt,'cancelled_at'=>$cancelAt],30),'old date cannot hide an invalid companion timestamp');
}
ck(!$p->policy()['automatic']&&array_sum($p->policy()['rules'])===0,'migration defaults all retention disabled');
deny(fn()=>(new PrivacyRetention($v))->preview(),'viewer preview denied');
deny(fn()=>(new PortalController($v))->page('privacy'),'viewer route denied');
deny(fn()=>$p->automatic(),'browser user cannot start cron');
$rules=array_fill_keys(array_keys(PrivacyRetention::CATEGORIES),30);
deny(fn()=>$p->save(array_replace($rules,['contacts'=>-1]),false),'negative retention rejected');
$type=ConsultationTypes::create($db,$org,'Privacy CI',60);
$old='2020-01-01 10:00:00';$end='2020-01-01 11:00:00';
$contact=Contacts::createOrFind($db,$org,'privacy-subject@example.invalid','Sensitive name','Sensitive company');
Contacts::details($db,$org,$contact,'Sensitive','name','Sensitive company','manual',$advisor,'Sensitive contact note');
$held=Contacts::createOrFind($db,$org,'privacy-hold@example.invalid','Held person');
$recent=Contacts::createOrFind($db,$org,'privacy-recent@example.invalid','Recent person');
$active=Contacts::createOrFind($db,$org,'privacy-active@example.invalid','Active person');
foreach([$contact,$held,$recent] as $i)$s->run('INSERT INTO contact_archives(contact_id,actor_id,archived_at) VALUES(?,?,?)',[$i,$admin,$i===$recent?gmdate('Y-m-d H:i:s'):$old]);
$q=Questions::create($db,$org,$contact,$type,'Sensitive subject','Sensitive body');
$s->run("UPDATE questions SET status='closed',created_at=? WHERE id=?",[$old,$q]);
$s->run('INSERT INTO question_notes(question_id,actor_id,note_body,created_at) VALUES(?,?,?,?)',[$q,$admin,'Sensitive note',$old]);
$s->run("INSERT INTO question_answers(question_id,actor_id,draft_body,state,updated_at) VALUES(?,?,?,'prepared',?)",[$q,$admin,'Sensitive answer',$old]);
$s->run("INSERT INTO consultation_slots(organization_id,type_id,advisor_id,starts_at,ends_at,status) VALUES(?,?,?,?,?,'booked')",[$org,$type,$advisor,$old,$end]);$slot=$s->id();
$s->run('INSERT INTO bookings(slot_id,contact_id,created_at) VALUES(?,?,?)',[$slot,$contact,$old]);$booking=$s->id();
$s->run('INSERT INTO booking_access(booking_id,organization_id,page_id,email,token_hash,privacy_url) VALUES(?,?,?,?,?,?)',[$booking,$org,123,'privacy-subject@example.invalid',str_repeat('a',64),'https://example.invalid/privacy']);
$s->run("INSERT INTO reminder_subscriptions(contact_id,type_id,status,consent_at,token_hash) VALUES(?,?,'revoked',?,?)",[$contact,$type,$old,hash('sha256','privacy fixture consent')]);$sub=$s->id();
$page=$s->saveLanding($type,['title'=>'Privacy CI','intro'=>'CI','privacy'=>'https://example.invalid/privacy','imprint'=>'https://example.invalid/imprint','sections'=>['appointment']],true,0);
$cfg=['host'=>$advisor,'first'=>'2020-01-01','last'=>'2020-01-01','start'=>'10:00','end'=>'11:00','repeat'=>'once','format'=>'online','place'=>'','link'=>'https://teams.microsoft.com/l/meetup-join/privacy','exceptions'=>[],'capacity'=>5];
$s->run("INSERT INTO open_session_plans(organization_id,type_id,page_id,advisor_id,status,config_json) VALUES(?,?,?,?,'planned',?)",[$org,$type,$page,$advisor,json_encode($cfg)]);$plan=$s->id();
$s->run('INSERT INTO open_session_occurrences(plan_id,local_date,starts_at,ends_at) VALUES(?,?,?,?)',[$plan,'2020-01-01',$old,$end]);$oid=$s->id();
$s->run('INSERT INTO consultation_topics(organization_id,name) VALUES(?,?)',[$org,'Privacy question topic']);$questionTopic=$s->id();
$s->run('INSERT INTO question_topics(question_id,topic_id) VALUES(?,?)',[$q,$questionTopic]);
$s->run('INSERT INTO question_occurrences(question_id,occurrence_id,linked_at) VALUES(?,?,?)',[$q,$oid,$old]);
$s->run('INSERT INTO open_session_reports(occurrence_id,report_key,received_at,meeting_start,meeting_end) VALUES(?,?,?,?,?)',[$oid,hash('sha256','privacy-report'),$end,$old,$end]);
foreach([1,2] as $n)$s->run('INSERT INTO open_session_attendees(occurrence_id,record_key,participant_key,display_name,email,seconds_attended) VALUES(?,?,?,?,?,?)',[$oid,hash('sha256','record-'.$n),hash('sha256','privacy-subject@example.invalid'),'Sensitive name','privacy-subject@example.invalid',60*$n]);
$db->beginTransaction();
try{
    // One visitor joined twice. A distinct guest has a record ID matching the visitor's identity key.
    $s->run("INSERT INTO open_session_attendees(occurrence_id,record_key,participant_key,display_name,email,seconds_attended) VALUES(?,?,NULL,'Guest',NULL,20)",[$oid,hash('sha256','privacy-subject@example.invalid')]);
    $summary=fn()=>OpenSessionAttendance::summaries($s->rows('SELECT * FROM open_session_attendees WHERE occurrence_id=?',[$oid]));
    ck(count($summary())===2,'known visitor and guest counted separately before report cleanup');
    $mask=Closure::bind(function(int $id){$this->maskAttendance($id);},$p,PrivacyRetention::class);
    $mask($oid);
    $masked=$summary();
    ck(count($masked)===2&&count(array_filter($masked,[OpenSessionAttendance::class,'redacted']))===2,'report cleanup retains two anonymous counts without times or identities');
    $mask($oid);
    ck(count($summary())===2,'repeat cleanup keeps participation counts stable');
}finally{$db->rollBack();}
$s->run("INSERT INTO group_registrations(occurrence_id,contact_id,email,display_name,status,manage_hash,verified_at,privacy_url,requested_at,updated_at) VALUES(?,?,?,?,'confirmed',?,?,?, ?,?)",[$oid,$contact,'privacy-subject@example.invalid','Sensitive name',hash('sha256','privacy-group'),$old,'https://example.invalid/privacy',$old,$old]);$group=$s->id();
$s->run("INSERT INTO message_outbox(organization_id,kind,entity_id,dedupe,recipient,subject,guard_hash,state,created_at,updated_at) VALUES(?,'question_reply',?,?,?,?,?,'sent',?,?)",[$org,$q,hash('sha256','privacy-mail'),'privacy-subject@example.invalid','Sensitive mail',hash('sha256','privacy-guard'),$old,$old]);$mail=$s->id();
$s->run('INSERT INTO booking_details(booking_id,topic_name,reminder_minutes,advisor_reminder) VALUES(?,?,?,?)',[$booking,'Privacy fixture topic',30,1]);
$s->run("INSERT INTO booking_self_changes(booking_id,organization_id,old_slot_id,new_slot_id,old_starts_at,new_starts_at,revision_offset,kind,created_at) VALUES(?,?,?,?,?,?,0,'rescheduled',?)",[$booking,$org,$slot,$slot,'2019-12-30 10:00:00',$old,$old]);
$s->run("INSERT INTO delivery_jobs(organization_id,booking_id,kind,due_at,state,processed_at) VALUES(?,?,?,?,'test_processed',?)",[$org,$booking,'reminder',$old,$old]);$exportJob=$s->id();
$s->run("INSERT INTO delivery_transmissions(job_id,generation,state,updated_at) VALUES(?,1,'sent',?)",[$exportJob,$old]);
$s->run("UPDATE group_registrations SET attendance='present' WHERE id=?",[$group]);
$s->run('INSERT INTO booking_requests(organization_id,page_id,type_id,slot_id,starts_at,email,display_name,privacy_url,verify_hash,verify_until,created_at) VALUES(?,?,?,?,?,?,?,?,?,?,?)',[$org,$page,$type,$slot,$old,'privacy-subject@example.invalid','Sensitive name','https://example.invalid/privacy',hash('sha256','privacy-export-request'),$old,$old]);$exportRequest=$s->id();
ck(array_sum(array_map('count',$p->preview()['plan']))===0,'disabled policy leaves all records');
$p->hold('contact',$held,true,'Review pending');
$p->hold('attendance',$oid,true,'Report locked');
deny(fn()=>(new ContactLifecycle($s))->delete($held),'manual delete respects hold');
deny(fn()=>(new OpenSessionAttendance($s))->delete($oid),'manual attendance delete respects hold');
$p->save($rules,false);
$first=$p->preview();ck(!isset($first['plan']['contacts'][$contact])&&!isset($first['plan']['attendance'][$oid]),'hold blocks linked contact and report');
$p->hold('attendance',$oid,false);
$plan=$p->preview();ck(isset($plan['plan']['contacts'][$contact])&&!isset($plan['plan']['contacts'][$held])&&!isset($plan['plan']['contacts'][$recent]),'retention respects ages and contact hold');
deny(fn()=>$p->apply($first['digest'],true),'obsolete preview rejected');
deny(fn()=>$p->apply($plan['digest'],false),'explicit confirmation required');
// A held co-attendee blocks bulk redaction, but the contact remains eligible.
// Changes to any of its attendance records must invalidate approval as well.
$coKey=hash('sha256','held-co-attendee');
$s->run("INSERT INTO open_session_attendees(occurrence_id,record_key,participant_key,display_name,email,seconds_attended) VALUES(?,?,?,'Held person','privacy-hold@example.invalid',30)",[$oid,$coKey,hash('sha256','privacy-hold@example.invalid')]);
$partial=$p->preview();
ck(isset($partial['plan']['contacts'][$contact])&&!isset($partial['plan']['attendance'][$oid]),'only individual attendance redaction eligible');
$secondKey=hash('sha256','record-2');
$s->run('UPDATE open_session_attendees SET seconds_attended=121 WHERE occurrence_id=? AND record_key=?',[$oid,$secondKey]);
deny(fn()=>$p->apply($partial['digest'],true),'changed individual attendance requires fresh approval');
ck((int)$s->one('SELECT seconds_attended FROM open_session_attendees WHERE occurrence_id=? AND record_key=?',[$oid,$secondKey])['seconds_attended']===121,'stale approval retains corrected attendance');
$s->run('UPDATE open_session_attendees SET seconds_attended=120 WHERE occurrence_id=? AND record_key=?',[$oid,$secondKey]);
$s->run('DELETE FROM open_session_attendees WHERE occurrence_id=? AND record_key=?',[$oid,$coKey]);
ck($p->preview()['digest']===$plan['digest'],'original preview restored after fixture cleanup');
deny(fn()=>$p->exportContact($contact,false),'identity confirmation required for export');
$export=$p->exportContact($contact,true);
// Exercise the guard with a valid booking belonging to another contact.
$readBookings=Closure::bind(function(array $rows,int $owner){return $this->exportBookings($rows,$owner);},$p,PrivacyRetention::class);
try{
    $readBookings([['id'=>$booking]],$active);
    throw new RuntimeException('FAIL unrelated booking exported');
}catch(\LogicException $ex){
    ck($ex->getMessage()==='Unvollständiger Datenauszug.','inconsistent booking reference stops export without exposing unrelated data');
}
ck($export['contact']['company']==='Sensitive company','data access includes company');
ck($export['contact']['first_name']==='Sensitive'&&$export['contact']['last_name']==='name'&&$export['contact']['notes']==='Sensitive contact note'&&$export['contact']['source']==='Manuell'&&(int)$export['contact']['owner_user_id']===$advisor,'data access includes structured names, note, source and responsibility');
ck($export['questions'][0]['question']['body']==='Sensitive body'&&count($export['attendance'])===2,'export contains related question and attendance');
ck($export['questions'][0]['question']['topic_name']==='Privacy question topic'&&$export['questions'][0]['question']['consultation_type']==='Privacy CI'&&(int)$export['questions'][0]['occurrence']['occurrence_id']===$oid&&$export['questions'][0]['occurrence']['starts_at']===$old,'question export includes stored type, topic and linked occurrence context');
ck($export['attendance'][0]['consultation_type']==='Privacy CI'&&(int)$export['attendance'][0]['type_id']===$type&&$export['attendance'][0]['local_date']==='2020-01-01'&&$export['attendance'][0]['starts_at']===$old&&$export['attendance'][0]['meeting_end']===$end&&$export['attendance'][0]['report_received_at']===$end,'attendance export includes actual scheduled session and report timing');
ck(!str_contains(json_encode($export),hash('sha256','privacy-report'))&&!str_contains(json_encode($export),hash('sha256','record-1')),'attendance export excludes internal report and participant keys');
ck($export['bookings'][0]['topic_name']==='Privacy fixture topic'&&(int)$export['bookings'][0]['reminder_minutes']===30&&$export['bookings'][0]['self_changes'][0]['old_starts_at']==='2019-12-30 10:00:00'&&$export['bookings'][0]['deliveries'][0]['transmission_state']==='sent','export includes booking details, self-service history and delivery status');
ck($export['group_registrations'][0]['attendance']==='present'&&$export['group_registrations'][0]['email']==='privacy-subject@example.invalid'&&$export['group_registrations'][0]['privacy_url']==='https://example.invalid/privacy','export includes actual group attendance and recorded privacy URL');
ck((int)$export['consents'][0]['type_id']===$type&&$export['consents'][0]['status']==='revoked'&&$export['pending_requests'][0]['display_name']==='Sensitive name'&&(int)$export['pending_requests'][0]['id']===$exportRequest,'export includes consent scope and pending request identity data');
ck(!str_contains(json_encode($export),'verify_hash')&&!str_contains(json_encode($export),'manage_hash')&&!str_contains(json_encode($export),'sealed_body')&&!str_contains(json_encode($export),hash('sha256','privacy-export-request')),'expanded export still excludes secret tokens and encrypted messages');
ck(!str_contains(json_encode($export),'token_hash')&&!str_contains(json_encode($export),'guard_hash'),'export excludes credential and access tokens');
deny(fn()=>(new PrivacyRetention($v))->exportContact($contact,true),'viewer export denied');
deny(fn()=>$p->correct($contact,'Other','changed@example.invalid',true),'linked email not silently changed');
Contacts::details($db,$org,$active,'Active','person','','manual',$advisor,'');
$otherAddress='unlinked-request@example.invalid';
$s->run('UPDATE booking_requests SET email=? WHERE organization_id=? AND id=?',[$otherAddress,$org,$exportRequest]);
deny(fn()=>$p->correct($active,'Wrong person',$otherAddress,true,'Wrong firm'),'correction cannot claim a pending request without a contact');
$unchanged=Contacts::find($db,$org,$active);
ck($unchanged['email']==='privacy-active@example.invalid'&&$unchanged['display_name']==='Active person'&&$unchanged['company']===''&&!$p->exportContact($active,true)['pending_requests'],'rejected correction leaves contact and export unchanged');
$s->run('UPDATE booking_requests SET email=? WHERE organization_id=? AND id=?',['privacy-subject@example.invalid',$org,$exportRequest]);
$p->correct($active,'Verified name','privacy-corrected@example.invalid',true,'Verified company');
ck(Contacts::find($db,$org,$active)['company']==='Verified company','verified company correction');
ck(Contacts::find($db,$org,$active)['email']==='privacy-corrected@example.invalid','verified unlinked correction');
ck(Contacts::find($db,$org,$active)['first_name']===''&&Contacts::find($db,$org,$active)['last_name']==='','corrected name does not retain stale structured identity');
$exporter=new \SprechstundenManager\Reporting($s);
$yearFilter=['year'=>'2020'];
$attendanceFilter=$yearFilter+['occurrence'=>(string)$oid];
$oldPerson=$exporter->data($yearFilter)['sessions']['participants'][0]['id'];
$personFilter=$yearFilter+['report_person'=>$oldPerson];
foreach(['attendance'=>$attendanceFilter,'person'=>$personFilter,'participants'=>$yearFilter,'groups'=>$yearFilter] as $kind=>$filters){
    ck(str_contains($exporter->csv($kind,$filters),'privacy-subject@example.invalid'),'before cleanup export includes verified participant '.$kind);
}
// Mixed report: two connections by one erased person, plus a held attendee.
// Use the same archived records as the subsequent full cleanup, and roll
// back the entire mixed case before applying the approved retention plan.
$db->beginTransaction();
try {
    $s->run("INSERT INTO open_session_attendees(occurrence_id,record_key,participant_key,display_name,email,seconds_attended) VALUES(?,?,?,'Held person','privacy-hold@example.invalid',30)",[$oid,$coKey,hash('sha256','privacy-hold@example.invalid')]);
    // Erase the whole eligible contact, including its separate group registration.
    // Masking only Teams would intentionally retain the group member's name.
    $eraseOne=Closure::bind(function(int $id){$this->eraseContact($id);},$p,PrivacyRetention::class);
    $eraseOne($contact);
    ck(!Contacts::find($db,$org,$contact)&&Contacts::find($db,$org,$held),'only eligible contact erased in mixed case');
    ck(!str_contains($exporter->csv('groups',$yearFilter),'privacy-subject@example.invalid'),'group CSV redacts the same erased contact');
    $mixed=$exporter->data($yearFilter)['sessions'];
    $meeting=array_values(array_filter($mixed['meetings'],fn($row)=>$row['id']===$oid))[0];
    ck($meeting['count']===2&&$meeting['redacted']===1,'partial retention counts two visitors, not three connections');
    ck(count($mixed['participants'])===1&&$mixed['participants'][0]['email']==='privacy-hold@example.invalid'&&$mixed['participants'][0]['seconds']===30,'held attendee remains intact');
    $keptId=$mixed['participants'][0]['id'];
    $mixedHtml=$exporter->render($yearFilter+['report_tab'=>'sessions','report_session'=>(string)$oid,'via_person'=>$oldPerson]);
    ck(str_contains($mixedHtml,'Anonymisierte Teilnahmen: 1.')&&str_contains($mixedHtml,'personenbezogenen CSV')&&str_contains($exporter->detailActions,'report_attendance'),'mixed report explains export count and keeps the available download');
    ck(!str_contains($exporter->detailActions,$oldPerson),'no return link to erased person');
    foreach([$mixedHtml,$exporter->csv('attendance',$attendanceFilter),$exporter->csv('participants',$yearFilter),$exporter->csv('person',$yearFilter+['report_person'=>$keptId])] as $view){
        ck(str_contains($view,'privacy-hold@example.invalid')&&!str_contains($view,'privacy-subject@example.invalid')&&!str_contains($view,'Sensitive name')&&!str_contains($view,$oldPerson),'only retained identity visible in mixed report and exports');
    }
    deny(fn()=>$exporter->csv('person',$personFilter),'mixed report blocks stale person download');
    deny(fn()=>$exporter->render($personFilter+['report_tab'=>'participants']),'mixed report blocks stale participant page');
}finally{$db->rollBack();}
$counts=$p->apply($plan['digest'],true);
ck($counts['contacts']===1&&$counts['attendance']===1,'approved case and report retention executed');
ck(!Contacts::find($db,$org,$contact)&&Contacts::find($db,$org,$held)&&Contacts::find($db,$org,$recent),'only eligible contact removed');
$historic=(int)$s->one('SELECT contact_id FROM bookings WHERE id=?',[$booking])['contact_id'];
ck($historic!==$contact&&PrivacyRetention::placeholder($s,$historic),'booking survives with non-identifying statistic contact');
ck(Contacts::find($db,$org,$historic)['company']===''&&!$s->one('SELECT id FROM contacts WHERE organization_id=? AND company=?',[$org,'Sensitive company']),'retention erases company and never copies it into anonymous history');
$surrogate=Contacts::find($db,$org,$historic);ck($surrogate['first_name']===''&&$surrogate['last_name']===''&&$surrogate['notes']===null&&$surrogate['owner_user_id']===null&&$surrogate['source']==='unknown','anonymized history contains no contact metadata');
ck(!$s->one('SELECT booking_id FROM booking_access WHERE booking_id=?',[$booking]),'booking access token deleted');
ck(!$s->one('SELECT id FROM question_notes WHERE question_id=?',[$q])&&!$s->one('SELECT question_id FROM question_answers WHERE question_id=?',[$q]),'question notes and answers removed');
ck($s->one('SELECT body FROM questions WHERE id=?',[$q])['body']==='Bereinigt','question count preserved without content');
ck(!$s->one('SELECT id FROM reminder_subscriptions WHERE id=?',[$sub]),'retired consent and tokens deleted');
ck($s->one('SELECT contact_id,manage_hash FROM group_registrations WHERE id=?',[$group])===['contact_id'=>null,'manage_hash'=>null],'group identity and access removed');
ck((int)$s->one('SELECT COUNT(*) n FROM open_session_attendees WHERE occurrence_id=?',[$oid])['n']===1,'duplicate attendance deduplicated and count preserved');
ck($s->one('SELECT email,participant_key,seconds_attended FROM open_session_attendees WHERE occurrence_id=?',[$oid])['email']===null,'attendance identity removed');
ck(str_ends_with($s->one('SELECT recipient FROM message_outbox WHERE id=?',[$mail])['recipient'],'@privacy.invalid'),'terminal mail recipient removed');
deny(fn()=>(new OpenSessionAttendance($s))->fetch($oid),'redacted report cannot be imported again');
deny(fn()=>$s->question($q,'open',null),'redacted question cannot reopen');
deny(fn()=>$p->exportContact($historic,true),'statistics placeholder not exportable as person');
ck(!str_contains($c->page('contacts'),'Anonymisierte Historie'),'placeholder not listed as contact');
ck((int)$s->one('SELECT COUNT(*) n FROM privacy_runs WHERE organization_id=?',[$org])['n']===1,'retention run audited');
ck(array_sum(array_map('count',$p->preview()['plan']))===0,'repeated run idempotent');
ck((new PrivacyRetention(new PortalStore($db,$org)))->automatic()===[],'cron disabled by default');
$p->hold('contact',$held,false);$p->save($rules,true);
ck((new PrivacyRetention(new PortalStore($db,$org)))->automatic()['contacts']===1,'explicit cron enable processes next eligible contact');
ck(!Contacts::find($db,$org,$held),'released old contact removed');
$reports=(new \SprechstundenManager\Reporting($s))->data(['year'=>'2020']);
ck($reports['sessions']['total']['participations']===1,'redacted attendance aggregate remains');
ck($reports['sessions']['total']['redacted']===1&&$reports['sessions']['total']['unknown']===0,'retained counts distinct from unknown guests');
deny(fn()=>$exporter->csv('attendance',$attendanceFilter),'fully anonymized attendance export no longer available');
deny(fn()=>$exporter->csv('person',$personFilter),'old person export cannot retrieve erased history');
deny(fn()=>$exporter->render($personFilter+['report_tab'=>'participants']),'old person link cannot retrieve erased history');
foreach(['groups','participants','sessions'] as $kind){
    $cleanCsv=$exporter->csv($kind,$yearFilter);
    ck(!str_contains($cleanCsv,'privacy-subject@example.invalid')&&!str_contains($cleanCsv,'Sensitive name')&&!str_contains($cleanCsv,$oldPerson),'removed identity absent from '.$kind.' CSV');
    if($kind!=='sessions')ck(substr_count(trim($cleanCsv),"\n")===0,'no personal placeholder rows in '.$kind.' CSV');
}
$redactedReport=$exporter->render(['year'=>'2020','report_tab'=>'sessions','report_session'=>(string)$oid]);
ck(!str_contains($exporter->detailActions,'report_attendance'),'no empty attendance download after full anonymization');
ck(str_contains($redactedReport,'Anonymisierte Teilnahmen: 1.')&&!str_contains($redactedReport,'Verlauf öffnen'),'redaction disclosed without an individual history');
$redactedDialog=$c->page('sessions','',false,['edit'=>(string)$s->one('SELECT plan_id FROM open_session_occurrences WHERE id=?',[$oid])['plan_id'],'occurrence'=>(string)$oid]);
ck(str_contains($redactedDialog,'Anonymisierte Teilnahmen: 1.')&&!str_contains($redactedDialog,'>Anonymisierte Teilnahme<'),'no fabricated zero-minute attendance after erasure');
ck(count($reports['sessions']['participants'])===0&&count($reports['sessions']['registration_people'])===0,'redacted rows not exposed as identifiable personal histories');
deny(fn()=>(new \SprechstundenManager\GroupRegistration($s))->attendance($group,$oid,'present'),'redacted group person cannot be edited');
// Category deadlines must also work for a non-archived contact. Retain the active contact
// and unrelated ongoing questions; remove expired record identity, notes and access only.
$live=Contacts::createOrFind($db,$org,'privacy-live@example.invalid','Active contact for category tests');
$qOld=Questions::create($db,$org,$live,$type,'Old question','Expired question');
$qOpen=Questions::create($db,$org,$live,$type,'Active question','Current question');
$qMail=Questions::create($db,$org,$live,$type,'Unresolved delivery','Do not erase');
$s->run("UPDATE questions SET status='closed',created_at=? WHERE id IN (?,?)",[$old,$qOld,$qMail]);
$s->run("INSERT INTO message_outbox(organization_id,kind,entity_id,dedupe,recipient,subject,guard_hash,state,created_at,updated_at) VALUES(?,'question_reply',?,?,?,?,?,'unknown',?,?)",[$org,$qMail,hash('sha256','privacy-unknown'),'privacy-live@example.invalid','Unknown',str_repeat('c',64),$old,$old]);
$s->run("INSERT INTO consultation_slots(organization_id,type_id,advisor_id,starts_at,ends_at,status) VALUES(?,?,?,?,?,'booked')",[$org,$type,$advisor,'2020-02-01 10:00:00','2020-02-01 11:00:00']);$slot2=$s->id();
$s->run('INSERT INTO bookings(slot_id,contact_id,created_at) VALUES(?,?,?)',[$slot2,$live,$old]);$book2=$s->id();
$s->run("INSERT INTO reminder_subscriptions(contact_id,type_id,status,consent_at,token_hash) VALUES(?,?,'revoked',?,?)",[$live,$type,$old,hash('sha256','privacy-category-consent')]);$sub2=$s->id();
$s->run('INSERT INTO open_session_occurrences(plan_id,local_date,starts_at,ends_at) VALUES(?,?,?,?)',[(int)$s->one('SELECT plan_id FROM open_session_occurrences WHERE id=?',[$oid])['plan_id'],'2020-02-01','2020-02-01 10:00:00','2020-02-01 11:00:00']);$occ2=$s->id();
$s->run("INSERT INTO group_registrations(occurrence_id,contact_id,email,display_name,status,manage_hash,verified_at,privacy_url,requested_at,updated_at) VALUES(?,?,?,?,'confirmed',?,?,?,?,?)",[$occ2,$live,'privacy-live@example.invalid','Active contact',hash('sha256','privacy-category-group'),$old,'https://example.invalid/privacy',$old,$old]);$group2=$s->id();
$p->save(array_replace($rules,['contacts'=>0]),false);
$p->hold('contact',$live,true,'Category hold');$heldPreview=$p->preview();ck(!isset($heldPreview['plan']['bookings'][$book2])&&!isset($heldPreview['plan']['questions'][$qOld])&&!isset($heldPreview['plan']['registrations'][$group2])&&!isset($heldPreview['plan']['consents'][$sub2]),'contact hold protects all four independent categories');
$p->hold('contact',$live,false);$p->hold('attendance',$occ2,true,'Occurrence hold');$heldEvent=$p->preview();ck(!isset($heldEvent['plan']['registrations'][$group2]),'occurrence hold protects independent group history');
$p->hold('attendance',$occ2,false);$categoryPreview=$p->preview();
ck(isset($categoryPreview['plan']['bookings'][$book2],$categoryPreview['plan']['questions'][$qOld],$categoryPreview['plan']['registrations'][$group2],$categoryPreview['plan']['consents'][$sub2]),'independent category deadlines identify all four completed records');
ck(!isset($categoryPreview['plan']['questions'][$qMail])&&!isset($categoryPreview['plan']['questions'][$qOpen]),'open question and unknown mail retained');
$categoryCounts=$p->apply($categoryPreview['digest'],true);
ck($categoryCounts['contacts']===0&&$categoryCounts['bookings']===1&&$categoryCounts['questions']===1&&$categoryCounts['registrations']===1&&$categoryCounts['consents']===1,'category-specific execution counts');
ck(Contacts::find($db,$org,$live)['email']==='privacy-live@example.invalid','active contact retained');
ck(PrivacyRetention::placeholder($s,(int)$s->one('SELECT contact_id FROM bookings WHERE id=?',[$book2])['contact_id'])&&PrivacyRetention::placeholder($s,(int)$s->one('SELECT contact_id FROM questions WHERE id=?',[$qOld])['contact_id']),'closed booking and question retained without linkage to person');
ck((int)$s->one('SELECT contact_id FROM questions WHERE id=?',[$qOpen])['contact_id']===$live&&(int)$s->one('SELECT contact_id FROM questions WHERE id=?',[$qMail])['contact_id']===$live,'ongoing and unreconciled records unchanged');
ck(!$s->one('SELECT id FROM reminder_subscriptions WHERE id=?',[$sub2])&&$s->one('SELECT contact_id FROM group_registrations WHERE id=?',[$group2])['contact_id']===null,'retired consent removed and group identity erased');
ck(array_sum(array_map('count',$p->preview()['plan']))===0,'independent category execution idempotent');
// Unverified requests must not be erased by the completed registration rule,
 // nor by expiring an authentication token/reservation. Distinct retention and hold.
$s->run("INSERT INTO booking_requests(organization_id,page_id,type_id,slot_id,starts_at,email,display_name,privacy_url,verify_hash,verify_until) VALUES(?,?,?,?,?,?,?,?,?,?)",[$org,$page,$type,$slot2,$old,'privacy-live@example.invalid','Active contact','https://example.invalid/privacy',hash('sha256','privacy-pending-book'),$old]);$pending=$s->id();
$s->run("INSERT INTO group_registrations(occurrence_id,email,display_name,status,privacy_url,requested_at,updated_at) VALUES(?,?,?,'expired',?,?,?)",[$occ2,'privacy-live@example.invalid','Active contact','https://example.invalid/privacy',$old,$old]);$unverified=$s->id();
$s->run("INSERT INTO group_registrations(occurrence_id,email,display_name,status,privacy_url,requested_at,updated_at) VALUES(?,?,?,'expired',?,UTC_TIMESTAMP(),UTC_TIMESTAMP())",[$occ2,'privacy-recent-request@example.invalid','Recent request','https://example.invalid/privacy']);$recentRequest=$s->id();
$s->run("INSERT INTO group_registrations(occurrence_id,email,display_name,status,privacy_url,requested_at,updated_at) VALUES(?,?,?,'event_cancelled',?,?,?)",[$occ2,'privacy-cancelled-request@example.invalid','Cancelled before verification','https://example.invalid/privacy',$old,$old]);$eventCancelled=$s->id();
$p->save(array_replace($rules,['contacts'=>0,'pending'=>0]),false);
(new \SprechstundenManager\IndividualBooking(new PortalStore($db,$org)))->sweep();
$pendingOff=$p->preview()['plan'];
ck($s->one('SELECT id FROM booking_requests WHERE id=?',[$pending])!==null,'expired booking request data retained when privacy rule disabled');
ck(!isset($pendingOff['pending'][$pending])&&!isset($pendingOff['groups'][$unverified])&&!isset($pendingOff['registrations'][$unverified])&&!isset($pendingOff['groups'][$eventCancelled]),'disabled pending rule never uses completed group rule');
$p->save(array_replace($rules,['contacts'=>0]),false);
$p->hold('contact',$live,true,'Pending request hold');$heldPending=$p->preview()['plan'];
ck(!isset($heldPending['pending'][$pending])&&!isset($heldPending['groups'][$unverified]),'contact hold protects both pending request categories');
$p->hold('contact',$live,false);
$unreconciledPending=$p->preview()['plan'];
ck(!isset($unreconciledPending['pending'][$pending])&&!isset($unreconciledPending['groups'][$unverified]),'unreconciled delivery protects matching pending data');
$s->run("UPDATE message_outbox SET state='superseded' WHERE organization_id=? AND kind='question_reply' AND entity_id=? AND state='unknown'",[$org,$qMail]);
$pendingPlan=$p->preview();
ck(isset($pendingPlan['plan']['pending'][$pending],$pendingPlan['plan']['groups'][$unverified],$pendingPlan['plan']['groups'][$eventCancelled])&&!isset($pendingPlan['plan']['groups'][$recentRequest]),'pending category has own age limit');
$p->apply($pendingPlan['digest'],true);
ck(!$s->one('SELECT id FROM booking_requests WHERE id=?',[$pending])&&!$s->one('SELECT id FROM group_registrations WHERE id=?',[$unverified])&&!$s->one('SELECT id FROM group_registrations WHERE id=?',[$eventCancelled])&&$s->one('SELECT id FROM group_registrations WHERE id=?',[$recentRequest]),'approved pending cleanup removes only expired eligible requests');
// A historic announcement can be the only link of an archived contact to a held occurrence.
$noticeContact=Contacts::createOrFind($db,$org,'privacy-notice-only@example.invalid','Notice only');
$s->run('INSERT INTO contact_archives(contact_id,actor_id,archived_at) VALUES(?,?,?)',[$noticeContact,$admin,$old]);
$s->run("INSERT INTO message_outbox(organization_id,kind,entity_id,dedupe,recipient,subject,guard_hash,occurrence_id,state,created_at,updated_at) VALUES(?,'announcement',?,?,?,?,?,?,'sent',?,?)",[$org,$sub,hash('sha256','privacy-notice-only'),'privacy-notice-only@example.invalid','Historic announcement',hash('sha256','privacy-notice-only-guard'),$oid,$old,$old]);$noticeId=$s->id();
$p->save($rules,false);$p->hold('attendance',$oid,true,'Historic correspondence');
$noticeHeld=$p->preview();
ck(!isset($noticeHeld['plan']['contacts'][$noticeContact])&&!isset($noticeHeld['plan']['messages'][$noticeId]),'occurrence hold protects message-only contact in both retention paths');
$p->apply($noticeHeld['digest'],true);
ck(Contacts::find($db,$org,$noticeContact)!==null&&$s->one('SELECT recipient FROM message_outbox WHERE id=?',[$noticeId])['recipient']==='privacy-notice-only@example.invalid','held message and associated archived contact retained');
$p->hold('attendance',$oid,false);$noticeReady=$p->preview();
ck(isset($noticeReady['plan']['contacts'][$noticeContact],$noticeReady['plan']['messages'][$noticeId]),'released occurrence hold permits eligible historic correspondence');
$p->apply($noticeReady['digest'],true);
ck(!Contacts::find($db,$org,$noticeContact)&&str_ends_with($s->one('SELECT recipient FROM message_outbox WHERE id=?',[$noticeId])['recipient'],'@privacy.invalid'),'released contact and message anonymized');
// The outbox field occurrence_id is overloaded for self-service changes.
// Reproduce a collision between real rows in the two different ID domains.
$collision=(int)$db->query("SELECT GREATEST(COALESCE((SELECT MAX(id) FROM open_session_occurrences),0),COALESCE((SELECT MAX(id) FROM booking_self_changes),0))+1")->fetchColumn();
$s->run('INSERT INTO open_session_occurrences(id,plan_id,local_date,starts_at,ends_at) VALUES(?,?,?,?,?)',[$collision,(int)$s->one('SELECT plan_id FROM open_session_occurrences WHERE id=?',[$oid])['plan_id'],'2020-01-03','2020-01-03 10:00:00','2020-01-03 11:00:00']);
$collisionContact=Contacts::createOrFind($db,$org,'privacy-colliding-booking@example.invalid','Independent booking');
$s->run('INSERT INTO contact_archives(contact_id,actor_id,archived_at) VALUES(?,?,?)',[$collisionContact,$admin,$old]);
$s->run("INSERT INTO consultation_slots(organization_id,type_id,advisor_id,starts_at,ends_at,status) VALUES(?,?,?,?,?,'cancelled')",[$org,$type,$advisor,'2020-01-04 10:00:00','2020-01-04 11:00:00']);$collisionSlot=$s->id();
$s->run('INSERT INTO bookings(slot_id,contact_id,created_at) VALUES(?,?,?)',[$collisionSlot,$collisionContact,$old]);$collisionBooking=$s->id();
$s->run("INSERT INTO booking_self_changes(id,booking_id,organization_id,old_slot_id,new_slot_id,old_starts_at,new_starts_at,revision_offset,kind,created_at) VALUES(?,?,?,?,?,?,?,0,'cancelled',?)",[$collision,$collisionBooking,$org,$collisionSlot,$collisionSlot,'2020-01-04 10:00:00','2020-01-04 10:00:00',$old]);
$s->run("INSERT INTO message_outbox(organization_id,kind,entity_id,dedupe,recipient,subject,guard_hash,occurrence_id,state,created_at,updated_at) VALUES(?,'booking_cancelled',?,?,?,?,?,?,'sent',?,?)",[$org,$collisionBooking,hash('sha256','privacy-collision-mail'),'privacy-colliding-booking@example.invalid','Independent booking cancellation',hash('sha256','privacy-collision-guard'),$collision,$old,$old]);$collisionMail=$s->id();
$p->hold('attendance',$collision,true,'Unrelated group occurrence hold');
$p->save(array_replace($rules,['contacts'=>0]),false);
$collisionIndependent=$p->preview()['plan'];
ck(isset($collisionIndependent['bookings'][$collisionBooking],$collisionIndependent['messages'][$collisionMail]),'booking change numeric collision does not block independent booking or message retention');
$p->save($rules,false);$collisionFull=$p->preview();
ck(isset($collisionFull['plan']['contacts'][$collisionContact],$collisionFull['plan']['messages'][$collisionMail]),'booking change numeric collision does not block archived contact retention');
$p->apply($collisionFull['digest'],true);
ck(!Contacts::find($db,$org,$collisionContact)&&str_ends_with($s->one('SELECT recipient FROM message_outbox WHERE id=?',[$collisionMail])['recipient'],'@privacy.invalid'),'colliding booking data anonymized after approved retention');
ck(PrivacyRetention::held($s,'attendance',$collision)&&$s->one('SELECT id FROM open_session_occurrences WHERE id=?',[$collision])!==null,'unrelated actual occurrence and its hold retained');
$p->hold('attendance',$collision,false);
// Same email is not the same person across different tenants. Every preview,
// operation and unattended cleanup must retain the other tenant's own records.
$db->exec("INSERT INTO organizations(name,timezone) VALUES('Privacy CI second tenant','Europe/Berlin')");$orgB=(int)$db->lastInsertId();
$adminB=Users::create($db,$orgB,'privacy-admin-b@example.invalid','CI-privacy-password-123!','administrator');
$sB=new PortalStore($db,$orgB,['id'=>$adminB,'roles'=>PortalAuth::roles($db,$adminB)]);
$pB=new PrivacyRetention($sB);$sB->setModules(PortalStore::MODULES);
$sharedEmail='privacy-shared-across-tenants@example.invalid';
$contactA=Contacts::createOrFind($db,$org,$sharedEmail,'Tenant A person');
$contactB=Contacts::createOrFind($db,$orgB,$sharedEmail,'Tenant B person');
deny(fn()=>Contacts::details($db,$org,$contactA,'Foreign','owner','','manual',$adminB,'Forbidden'),'contact assignment rejects a user from another tenant');
deny(fn()=>Contacts::details($db,$org,$contactB,'Foreign','contact','','manual',$admin,'Forbidden'),'contact details reject a foreign contact');
Contacts::details($db,$org,$contactA,'Tenant A','person','','manual',$admin,'Tenant A note');
Contacts::details($db,$orgB,$contactB,'Tenant B','person','','manual',$adminB,'Tenant B note');
foreach([[$s,$contactA,$admin],[$sB,$contactB,$adminB]] as [$store,$contactId,$actor]){
    $store->run('INSERT INTO contact_archives(contact_id,actor_id,archived_at) VALUES(?,?,?)',[$contactId,$actor,$old]);
}
$typeB=ConsultationTypes::create($db,$orgB,'Tenant B consultation',60);
$questionB=Questions::create($db,$orgB,$contactB,$typeB,'Tenant B confidential question','Tenant B private answer');
$sB->run("UPDATE questions SET status='closed',created_at=? WHERE id=?",[$old,$questionB]);
$sB->run("INSERT INTO message_outbox(organization_id,kind,entity_id,dedupe,recipient,subject,guard_hash,state,created_at,updated_at) VALUES(?,'question_reply',?,?,?,?,?,'sent',?,?)",[$orgB,$questionB,hash('sha256','privacy-tenant-b-mail'),$sharedEmail,'Tenant B confidential mail',hash('sha256','privacy-tenant-b-guard'),$old,$old]);$mailB=$sB->id();
$p->save($rules,false);$pB->save($rules,false);
deny(fn()=>$p->exportContact($contactB,true),'other tenant contact export denied');
deny(fn()=>$p->correct($contactB,'Forbidden change',$sharedEmail,true),'other tenant correction denied');
deny(fn()=>$p->hold('contact',$contactB,true,'Forbidden hold'),'other tenant hold denied');
$pB->hold('contact',$contactB,true,'Tenant B hold');
$exportA=$p->exportContact($contactA,true);
ck($exportA['contact']['name']==='Tenant A person'&&$exportA['contact']['notes']==='Tenant A note'&&(int)$exportA['contact']['owner_user_id']===$admin&&$exportA['messages']===[]&&$exportA['questions']===[],'identity export scopes equal email to own tenant');
$previewA=$p->preview();$previewB=$pB->preview();
ck(isset($previewA['plan']['contacts'][$contactA])&&!isset($previewA['plan']['contacts'][$contactB])&&!isset($previewA['plan']['questions'][$questionB])&&!isset($previewA['plan']['messages'][$mailB]),'retention preview only own tenant');
deny(fn()=>$pB->apply($previewA['digest'],true),'foreign tenant preview token denied');
$p->apply($previewA['digest'],true);
ck(!Contacts::find($db,$org,$contactA)&&Contacts::find($db,$orgB,$contactB)['display_name']==='Tenant B person','approved cleanup erases only own archived contact');
$pB->hold('contact',$contactB,false);
$p->save($rules,true);(new PrivacyRetention(new PortalStore($db,$org)))->automatic();
ck(Contacts::find($db,$orgB,$contactB)['email']===$sharedEmail&&$sB->one('SELECT recipient FROM message_outbox WHERE id=?',[$mailB])['recipient']===$sharedEmail,'automatic cleanup leaves foreign tenant data unchanged');
$p->save(array_fill_keys(array_keys(PrivacyRetention::CATEGORIES),0),false);
$pB->save(array_fill_keys(array_keys(PrivacyRetention::CATEGORIES),0),false);
deny(fn()=>$pB->apply($p->preview()['digest'],true),'even empty retention preview token is tenant-bound');
$db->beginTransaction();
try {
    for($i=0;$i<105;$i++){
        $instant=(new DateTimeImmutable('2097-01-01 10:00:00',new DateTimeZone('UTC')))->modify('+'.$i.' minutes')->format('Y-m-d H:i:s');
        $s->run('INSERT INTO privacy_runs(organization_id,actor_id,created_at,contact_count,attendance_count,message_count,pending_count,category_counts_json) VALUES(?,?,?,?,?,?,?,?)',[$org,$admin,$instant,1001+$i,0,0,0,$i===0?null:($i===1?'invalid-category-JSON':json_encode(['bookings'=>2000+$i,'questions'=>3000+$i,'registrations'=>4000+$i,'consents'=>5000+$i],JSON_THROW_ON_ERROR))]);
    }
    $sB->run('INSERT INTO privacy_runs(organization_id,actor_id,created_at,contact_count,attendance_count,message_count,pending_count) VALUES(?,?,?,?,?,?,?)',[$orgB,$adminB,'2097-01-01 12:00:00',999999,0,0,0]);
    $filter=['scope'=>'retention-history','q'=>'2097-01-01'];
    $first=$c->page('privacy','',false,$filter);
    ck(str_contains($first,'105 von ')&&str_contains($first,'data-label="Kontaktakten">1105<')&&!str_contains($first,'data-label="Kontaktakten">1001<')&&!str_contains($first,'999999'),'retention protocol first page and tenant isolation');
    $oldest=$c->page('privacy','',false,$filter+['p'=>'3']);
    ck(str_contains($oldest,'Seite 3 / 3')&&str_contains($oldest,'data-label="Kontaktakten">1001<')&&!str_contains($oldest,'data-label="Kontaktakten">1105<'),'retention protocol oldest page');
    ck(str_contains($oldest,'data-label="Einzelberatungen">0<'),'legacy aggregate missing category JSON remains readable');
    ck(str_contains($oldest,'data-label="Einzelberatungen">–<'),'damaged category JSON shows unknown, not an invented zero');
    $sorted=$c->page('privacy','',false,$filter+['order'=>'5.asc']);
    ck(str_contains($sorted,'data-label="Kontaktakten">1001<')&&!str_contains($sorted,'data-label="Kontaktakten">1105<'),'retention protocol numeric category sorting');
    $filtered=$c->page('privacy','',false,$filter+['column'=>'6','contains'=>'3104','from'=>'2097-01-01','to'=>'2097-01-01']);
    ck(str_contains($filtered,'1 von ')&&str_contains($filtered,'data-label="Fragen">3104<')&&!str_contains($filtered,'data-label="Fragen">3103<'),'retention protocol category and date filtering');
    $foreign=(new PortalController($sB))->page('privacy','',false,$filter);
    ck(str_contains($foreign,'data-label="Kontaktakten">999999<')&&!str_contains($foreign,'data-label="Kontaktakten">1105<'),'retention protocol independent second tenant');
}finally{$db->rollBack();}
echo "Privacy retention PASS\n";
