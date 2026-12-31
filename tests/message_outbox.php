<?php
declare(strict_types=1);
require_once __DIR__.'/profile_revision_fixture.php';
require dirname(__DIR__).'/app/bootstrap.php';
require dirname(__DIR__).'/app/PortalController.php';
use SprechstundenManager\{PortalStore,PortalAuth,Users,ConsultationTypes,PortalController,QuestionWorkflow,ReminderConsent,PasswordRecovery,MessageOutbox,SmtpChannel,SmtpFailure,OpenSessionPlans,Config,MailTemplates,MailMessage,AnnouncementTemplates,OfferDemo};
$db=SprechstundenManager\database(['dsn'=>getenv('TEST_DSN'),'username'=>getenv('TEST_DB_USER'),'password'=>getenv('TEST_DB_PASSWORD')]);
if($db->query('SELECT DATABASE()')->fetchColumn()!=='sm_test')throw new RuntimeException('CI only');
function ck($v,$msg){if(!$v)throw new RuntimeException('FAIL '.$msg);echo 'PASS '.$msg.PHP_EOL;}
foreach(["\u{00A0}", "\u{200B}\u{2060} ", "\u{FEFF}\u{3000}"] as $blank){
    foreach(['name','body'] as $field){
        try{\SprechstundenManager\ContactInput::$field($blank);throw new RuntimeException('Invisible text accepted');}
        catch(InvalidArgumentException $error){ck($error->getMessage()==='Invalid '.$field,'reject invisible '.$field);}
        $visible="Anna".$blank."Test";
        ck(\SprechstundenManager\ContactInput::$field($visible)===$visible,'preserve internal characters in '.$field);
    }
}
final class NotificationChannel implements SmtpChannel{
 public array $writes=[];public function __construct(private array $replies){} public function read():string{if(!$this->replies)throw new SmtpFailure('response_unavailable');return array_shift($this->replies);} public function write(string $data):void{$this->writes[]=$data;} public function startTls():void{} public function close():void{}
}
$reply=['220 ready','250 STARTTLS','220 go','250 AUTH PLAIN','235 accepted','250 sender','250 recipient','354 data','250 accepted','221 bye'];
$db->exec("INSERT INTO organizations(name,timezone) VALUES('Message CI','Europe/Berlin')");$org=(int)$db->lastInsertId();
$email='notifications@example.invalid';$admin=Users::create($db,$org,$email,'CI-notifications123!','administrator');
$user=['id'=>$admin,'organization_id'=>$org,'email'=>$email,'roles'=>PortalAuth::roles($db,$admin)];
$dir=sys_get_temp_dir().'/sm-message-'.bin2hex(random_bytes(8));mkdir($dir,0700);$path=$dir.'/config.json';
$cfg=['mode'=>'staging','public_base_url'=>'https://example.invalid/sm/','database'=>['dsn'=>'mysql:dbname=sm_test','username'=>'test','password'=>'test'],'smtp_delivery'=>['enabled'=>true,'live_approved'=>true,'host'=>'smtp.example.invalid','port'=>587,'username'=>'fixture','password'=>'fixture-secret','sender'=>'stage@example.invalid','test_recipient'=>$email]];
Config::create($path,$cfg);
try{
$s=new PortalStore($db,$org,$user,null,$path);$public=new PortalStore($db,$org,null,null,$path);$out=new MessageOutbox($public);
$s->setModules(PortalStore::MODULES);
$type=ConsultationTypes::create($db,$org,'Mail CI',30);
$ann=new AnnouncementTemplates($s);
ck(!$ann->get($type)['custom'],'existing type retains legacy window');
$secondType=ConsultationTypes::create($db,$org,'Mail CI second',30);
(new PortalController($s))->act('mail_announcement_save',['type'=>(string)$type,'subject'=>'Individueller Betreff','body'=>'Individueller Text','send_at'=>'08:00']);
ck($ann->get($type)['custom']&&$ann->get($type)['send_at']==='08:00'&&!$ann->get($secondType)['custom'],'per-type independent settings persisted');
$zone=new DateTimeZone('Europe/Berlin');$event=new DateTimeImmutable('2030-07-08 11:00',$zone);
ck(!AnnouncementTemplates::due($ann->get($type),$event,new DateTimeImmutable('2030-07-08 07:59',$zone),$zone),'no early dispatch');
ck(AnnouncementTemplates::due($ann->get($type),$event,new DateTimeImmutable('2030-07-08 08:00',$zone),$zone),'due at configured local time');
ck(!AnnouncementTemplates::due($ann->get($type),$event,$event,$zone),'no dispatch at or after start');
ck(!AnnouncementTemplates::due($ann->get($type),new DateTimeImmutable('2030-07-08 07:00',$zone),new DateTimeImmutable('2030-07-08 06:00',$zone),$zone),'no premature fallback when start precedes send time');
ck(AnnouncementTemplates::due($ann->get($secondType),$event,new DateTimeImmutable('2030-07-07 12:00',$zone),$zone),'unchanged rolling 24-hour default');
$preview=$ann->preview($type);ck($preview->subject==='Individueller Betreff'&&str_contains($preview->text,'Individueller Text')&&str_contains($preview->text,'Einwilligung widerrufen:')&&str_contains($preview->text,'https://example.invalid/sprechstunde/'),'preview preserves mandatory date and links');
$beforePreview=$s->one('SELECT COUNT(*) n FROM message_outbox WHERE organization_id=?',[$org])['n'];
ck(str_contains((new PortalController($s))->page('mail','',false,['announcement'=>(string)$type,'mail_preview_mode'=>'test']),'MIME-Aufbereitung erfolgreich'),'simulation generates actual MIME without SMTP');
ck($s->one('SELECT COUNT(*) n FROM message_outbox WHERE organization_id=?',[$org])['n']===$beforePreview,'simulation does not enqueue messages');
try{$ann->save($type,'Invalid','Body','25:00');throw new RuntimeException('invalid time accepted');}catch(InvalidArgumentException){ck(true,'invalid delivery time rejected');}
try{(new AnnouncementTemplates($public))->save($type,'Forbidden','Body','08:00');throw new RuntimeException('public modification accepted');}catch(SprechstundenManager\PortalDenied){ck(true,'public cannot modify settings');}
$copy=OfferDemo::duplicate($s,$type,'Mail CI copy');ck($ann->get($copy)['custom']&&$ann->get($copy)['subject']===$ann->get($type)['subject'],'duplicated type retains reminder settings');
$ann->save($copy,'Only copy','Copy text','09:00');ck($ann->get($type)['subject']==='Individueller Betreff','duplicated type edits independent');
OfferDemo::delete($s,$copy);ck(!$s->one('SELECT setting_key FROM organization_settings WHERE organization_id=? AND setting_key=?',[$org,'announcement_type_'.$copy]),'deleted type removes reminder configuration');
$ann->reset($type);ck(!$ann->get($type)['custom'],'individual reset restores legacy delivery');
$page=$s->saveLanding($type,['title'=>'Mail CI','intro'=>'CI','privacy'=>'https://example.invalid/privacy','imprint'=>'https://example.invalid/imprint'],true);
$consent=new ReminderConsent($public);
$contactState=static fn()=>$s->one('SELECT (SELECT COUNT(*) FROM contacts WHERE organization_id=?) contacts,(SELECT COUNT(*) FROM reminder_subscriptions WHERE type_id=?) subscriptions,(SELECT COUNT(*) FROM message_outbox WHERE organization_id=?) messages',[$org,$type,$org]);
$beforeInvalid=$contactState();
foreach(['anna@firma','a..b@example.invalid','anna@privacy.invalid',str_repeat('a',65).'@example.invalid','anna@example.123'] as $invalid){
    try{$consent->request($type,$invalid,'Invalid address');throw new RuntimeException('Invalid address accepted');}
    catch(InvalidArgumentException $error){ck($error->getMessage()==='Invalid email','consent rejects invalid email');}
    ck($contactState()===$beforeInvalid,'no contact, subscription or message queued on rejected consent');
}
$token=$consent->request($type,$email,'CI recipient');
$r=$s->one("SELECT * FROM message_outbox WHERE organization_id=? AND kind='consent_confirm'",[$org]);
ck($r&&$r['state']==='queued'&&!str_contains($r['sealed_body'],$token),'confirmation queued encrypted');
$ch=new NotificationChannel($reply);ck($out->dispatch($cfg,fn()=>$ch)===1,'confirmation SMTP accepted');
$revoke=$consent->confirm($token);
ck($out->dispatch($cfg,fn()=>new NotificationChannel($reply))===1,'withdrawal link email accepted');
ck($out->dispatch($cfg,fn()=>throw new RuntimeException('duplicate'))===0,'no duplicate delivery');
$consent->revoke($revoke);ck(!$s->one('SELECT m.subscription_id FROM subscription_mail_tokens m JOIN reminder_subscriptions r ON r.id=m.subscription_id JOIN contacts c ON c.id=r.contact_id WHERE c.organization_id=?',[$org]),'withdrawal removes encrypted capability');
// A scheduled open session creates a single announcement inside its 24-hour window.
(new PortalController($s))->act('advisor_grant',['id'=>(string)$admin]);$s->user['roles']=PortalAuth::roles($db,$admin);
(new PortalController($s))->act('profile',['profile_revision'=>renderedProfileRevision($s,$admin),'id'=>(string)$admin,'name'=>'CI Gastgeber','email'=>'','phone'=>'','bio'=>'','published'=>'1']);
$start=(new DateTimeImmutable('now',new DateTimeZone('Europe/Berlin')))->modify('+2 hours');$start=$start->setTime((int)$start->format('H'),0);if($start->format('H')==='23')$start=$start->modify('+1 hour');$end=$start->modify('+30 minutes');
$plan=(new OpenSessionPlans($s))->save(0,$type,$page,['host'=>(string)$admin,'first'=>$start->format('Y-m-d'),'last'=>$start->format('Y-m-d'),'start'=>$start->format('H:i'),'end'=>$end->format('H:i'),'repeat'=>'once','format'=>'online','place'=>'','link'=>'','exceptions'=>''],'planned');
$token=$consent->request($type,$email,'CI recipient');ck($out->dispatch($cfg,fn()=>new NotificationChannel($reply))===1,'new consent mail accepted');
$revoke=$consent->confirm($token);
$oid=(int)$s->one('SELECT id FROM open_session_occurrences WHERE plan_id=?',[$plan])['id'];
$importConflict=function()use($s,$org,$admin,$oid){$s->run("INSERT INTO calendar_blocks(organization_id,advisor_id,starts_at,ends_at,kind,label) SELECT ?,?,starts_at,ends_at,'absence','CI imported conflict' FROM open_session_occurrences WHERE id=?",[$org,$admin,$oid]);return $s->id();};
$block=$importConflict();
ck($out->dispatch($cfg,fn()=>new NotificationChannel($reply))===1,'consent acknowledgement remains valid while occurrence conflicts');
ck(!$s->one("SELECT id FROM message_outbox WHERE organization_id=? AND kind='announcement'",[$org]),'conflicting session never creates new announcement');
$s->run('DELETE FROM calendar_blocks WHERE id=? AND organization_id=?',[$block,$org]);
// Test custom delivery through the real scheduling/dispatch flow. If the
// fixture crosses midnight the event is not due yet by definition.
$sameDay=$start->format('Y-m-d')===(new DateTimeImmutable('now',$zone))->format('Y-m-d');
$ann->save($type,'CI individuelle Erinnerung','CI Typtext','00:00');$out->scheduleAnnouncements();
if(!$sameDay){ck(!$s->one("SELECT id FROM message_outbox WHERE organization_id=? AND kind='announcement'",[$org]),'tomorrow reminder is not queued today');$ann->reset($type);$out->scheduleAnnouncements();}
else{ck(($s->one("SELECT subject FROM message_outbox WHERE organization_id=? AND kind='announcement'",[$org])['subject']??'')==='CI individuelle Erinnerung','scheduled message uses type-specific subject');}

$block=$importConflict();
ck($out->dispatch($cfg,fn()=>throw new RuntimeException('conflicting announcement sent'))===0,'existing announcement held without SMTP');
ck((bool)$s->one("SELECT id FROM message_outbox WHERE organization_id=? AND kind='announcement' AND state='queued' AND error_code='schedule_conflict' AND sealed_body IS NOT NULL",[$org]),'deferred announcement retains encrypted payload');
$s->run('DELETE FROM calendar_blocks WHERE id=? AND organization_id=?',[$block,$org]);
$annChannel=new NotificationChannel($reply);ck($out->dispatch($cfg,fn()=>$annChannel)===1,'resolved conflict sends original queued announcement');
if($sameDay){$mime=implode('', $annChannel->writes);ck(str_contains($mime,substr(base64_encode("CI Typtext\n\n"),0,12)),'custom greeting reaches SMTP MIME');}
$ann->reset($type);
ck($out->dispatch($cfg,fn()=>throw new RuntimeException('duplicate'))===0,'announcement deduplicated');
$consent->revoke($revoke);
$templates=new MailTemplates($s);
$templates->save('reminder','CI {{betreff}}',"Hallo,\n{{inhalt}}\nCI Gruß");
$queue=new \SprechstundenManager\DeliveryQueue($s);
$preview=$queue->previewTemplate('reminder');
ck($preview->to==='teilnehmer@example.invalid'&&$preview->subject==='CI Terminerinnerung'&&str_contains($preview->text,'CI Gruß')&&str_contains($preview->text,'Beispiel-Beratungsthema')&&str_contains($preview->text,'Microsoft Teams: https://example.invalid/')&&$preview->calendar===null,'booking template uses actual formatter and example link');
ck($queue->previewTemplate('reminder',false)->calendar!==null,'non-Teams preview contains calendar attachment');
ck($queue->previewTemplate('advisor_reminder')->to==='berater@example.invalid'&&str_contains($queue->previewTemplate('advisor_reminder')->text,'Beispiel-Teilnehmer'),'advisor template preview isolation');
ck($queue->previewTemplate('advisor_reminder')->calendar===null&&!str_contains($queue->previewTemplate('advisor_reminder',false)->text,'Microsoft Teams:'),'advisor reminder never attaches a participant calendar and permits non-Teams preview');
ck($queue->previewTemplate('cancellation')->calendar===null&&str_contains($queue->previewTemplate('cancellation')->text,'Terminabsage'),'Graph cancellation preview never duplicates provider cancellation');
$cancelIcs=$queue->previewTemplate('cancellation',false);
ck($cancelIcs->calendar!==null&&str_contains($cancelIcs->calendar,'STATUS:CANCELLED'),'non-Graph cancellation preview uses actual cancel ICS');
foreach(['confirmation'=>'Terminbestätigung','reschedule'=>'Terminänderung'] as $kind=>$expected){
 $teamsPreview=$queue->previewTemplate($kind);$icsPreview=$queue->previewTemplate($kind,false);
 ck($teamsPreview->subject===$expected&&$teamsPreview->calendar===null&&$icsPreview->subject===$expected&&$icsPreview->calendar!==null,'booking '.$kind.' preview supports both delivery modes');
}
try{(new \SprechstundenManager\DeliveryQueue($public))->previewTemplate('reminder');throw new RuntimeException('public booking preview accepted');}catch(SprechstundenManager\PortalDenied){ck(true,'booking template preview administrator only');}

$before=$s->one('SELECT COUNT(*) n FROM delivery_jobs WHERE organization_id=?',[$org])['n'];
ck(str_contains((new PortalController($s))->page('mail','',false,['edit'=>'reminder','mail_preview_mode'=>'test']),'MIME-Aufbereitung erfolgreich'),'booking MIME simulation available');
ck($s->one('SELECT COUNT(*) n FROM delivery_jobs WHERE organization_id=?',[$org])['n']===$before,'booking simulation does not create jobs');
$templates->reset('reminder');$templates->save('question_reply','CI {{betreff}}',"Hallo,\n{{inhalt}}\nCI Organisation");
$custom=$templates->apply('question_reply',new MailMessage($email,'Test','Text'));
ck($custom->subject==='CI Test'&&str_contains($custom->text,'Text'),'template preserves operation content');
try{$templates->save('question_reply','No mandatory placeholder','{{inhalt}}');throw new RuntimeException('invalid template accepted');}catch(InvalidArgumentException){ck(true,'required template placeholder enforced');}
ck(str_contains((new PortalController($s))->page('mail','',false,['edit'=>'question_reply']),'CI {{betreff}}'),'template persisted in editor');
$q=$public->intake($type,$email,'CI recipient','Test question','Body');$w=new QuestionWorkflow($s);$w->answer($q,'First prepared reply',true);$w->send($q);$w->answer($q,'Changed draft',false);
ck($out->dispatch($cfg,fn()=>throw new RuntimeException('stale'))===0,'edited reply superseded');
$w->answer($q,'Prior version',true);
$previous=QuestionWorkflow::answerVersion($w->question($q),$w->draft($q));
$w->answer($q,'Final reply',true,$previous);
$handler=new PortalController($s);
foreach(['question_answer','question_send'] as $action){
    try{$handler->act($action,['id'=>(string)$q,'answer'=>'Obsolete','prepared'=>'1','answer_version'=>$previous]);throw new RuntimeException('Stale reply accepted');}
    catch(InvalidArgumentException $e){ck(str_contains($e->getMessage(),'Empfänger oder Antwort'),'stale version rejected for '.$action);}
}
ck($w->draft($q)['draft_body']==='Final reply','fresh draft preserved');
$handler->act('question_send',['id'=>(string)$q,'answer_version'=>QuestionWorkflow::answerVersion($w->question($q),$w->draft($q))]);
$ch=new NotificationChannel($reply);ck($out->dispatch($cfg,fn()=>$ch)===1,'prepared reply sent');
$mime=implode('', $ch->writes);ck(str_contains($mime,chunk_split(base64_encode("Hallo,\nFinal reply\nCI Organisation"),76,"\r\n")),'custom template used on actual send');
$templates->reset('question_reply');ck(!$templates->get('question_reply')['custom'],'template reset');
$contact=(int)$s->one('SELECT id FROM contacts WHERE organization_id=? AND email=?',[$org,$email])['id'];
$history=(new PortalController($s))->page('contacts','',false,['contact'=>(string)$contact]);
ck(str_contains($history,'Kontaktakte')&&str_contains($history,'Test question')&&str_contains($history,'Einwilligungen'),'contact timeline linked to stored data');
ck(str_contains((new PortalController($s))->page('mail'),'Nachrichtenverlauf'),'mail archive rendered');
try{$w->send($q);throw new RuntimeException('duplicate accepted');}catch(InvalidArgumentException){ck(true,'duplicate reply denied');}
$recover=new PasswordRecovery($public);$recover->requestEmail($email);$recover->requestEmail($email);
ck(count($s->rows("SELECT id FROM message_outbox WHERE organization_id=? AND kind='password_reset'",[$org]))===1,'recovery deduplicated');
ck($out->dispatch($cfg,fn()=>new NotificationChannel($reply))===1,'recovery mail accepted');
$recover->requestEmail('absent@example.invalid');
ck(count($s->rows("SELECT id FROM message_outbox WHERE organization_id=? AND kind='password_reset'",[$org]))===1,'unknown recovery account ignored');
$w->answer($q,'Definitively rejected',true);$w->send($q);
ck($out->dispatch($cfg,fn()=>new NotificationChannel(['220 ready','250 STARTTLS','454 unavailable']))===0,'definite SMTP rejection recorded');
$failed=$s->one("SELECT id FROM message_outbox WHERE organization_id=? AND state='failed' AND sealed_body IS NOT NULL",[$org]);
ck((bool)$failed,'failed payload encrypted for explicit retry');(new MessageOutbox($s))->retry((int)$failed['id']);
ck($out->dispatch($cfg,fn()=>new NotificationChannel($reply))===1,'manual retry accepted');
$w->answer($q,'Ambiguous delivery',true);$w->send($q);
ck($out->dispatch($cfg,fn()=>new NotificationChannel(array_slice($reply,0,8)))===0,'unknown delivery not accepted');
ck((bool)$s->one("SELECT id FROM message_outbox WHERE organization_id=? AND state='unknown' AND sealed_body IS NULL",[$org]),'unknown outcome retained without token or payload');
ck($out->dispatch($cfg,fn()=>throw new RuntimeException('duplicate'))===0,'unknown outcome never retried');
ck(MessageOutbox::base(array_replace($cfg,['public_base_url'=>'https://user@example.invalid/']))===null,'unsafe public base rejected');
ck(MessageOutbox::base(array_replace($cfg,['public_base_url'=>'https://example.invalid/?redirect=evil']))===null,'query in base rejected');
 // Valid early failed messages must not starve supersession and erasure of
 // an old encrypted payload that sits beyond the first batch.
 $w->answer($q,'CI current reply for sweep',true);
 $row=$s->one('SELECT draft_body FROM question_answers WHERE question_id=?',[$q]);
 $guard=hash('sha256',$row['draft_body']);$first=0;$late=0;
 try{
     for($n=1;$n<=201;$n++){
         $s->run("INSERT INTO message_outbox(organization_id,kind,entity_id,dedupe,recipient,subject,sealed_body,guard_hash,state) VALUES(?,'question_reply',?,?,?,?,?,?,'failed')",[$org,$q,hash('sha256','ci-failed-sweep-'.$n),$email,'CI failed sweep fixture','fixture ciphertext',$n===201?hash('sha256','old body'):$guard]);
         if($n===1)$first=$s->id();if($n===201)$late=$s->id();
     }
     ck($out->dispatch($cfg,fn()=>throw new RuntimeException('failed cleanup must not send'))===0,'failed-payload sweep has no SMTP side effects');
     $valid=$s->one('SELECT state,sealed_body FROM message_outbox WHERE organization_id=? AND id=?',[$org,$first]);
     $stale=$s->one('SELECT state,sealed_body FROM message_outbox WHERE organization_id=? AND id=?',[$org,$late]);
     ck($valid['state']==='failed'&&$valid['sealed_body']!==null,'retryable early failed payload retained');
     ck($stale['state']==='superseded'&&$stale['sealed_body']===null,'stale payload beyond 200 valid failures superseded and erased');
 }finally{$s->run("DELETE FROM message_outbox WHERE organization_id=? AND subject='CI failed sweep fixture'",[$org]);}


/* Regression: each operational/history table must reach records older than
 * the former hard 300-row cap. Synthetic records are inserted only into the
 * isolated database, after dispatch tests, and rolled back after assertions. */
$db->beginTransaction();
try{
    for($i=0;$i<305;$i++){
        $address=sprintf('ci-history-%03d@example.invalid',$i);
        $old=$i===0;$date=$old?'2020-01-01 23:59:59':'2021-01-01 10:00:00';
        $s->run('INSERT INTO contacts(organization_id,email,display_name) VALUES(?,?,?)',[$org,$address,'CI Historie '.$i]);$contactId=$s->id();
        $s->run('INSERT INTO reminder_subscriptions(contact_id,type_id,status,token_hash,consent_at) VALUES(?,?,?,?,?)',[$contactId,$type,$old?'paused':'active',hash('sha256','ci-history-consent-'.$i),$date]);
        $s->run("INSERT INTO consultation_slots(organization_id,type_id,advisor_id,starts_at,ends_at,status) VALUES(?,?,?,?,?,'booked')",[$org,$type,$admin,'2021-01-01 09:00:00','2021-01-01 09:30:00']);$slot=$s->id();
        $s->run('INSERT INTO bookings(slot_id,contact_id) VALUES(?,?)',[$slot,$contactId]);$booking=$s->id();
        $s->run("INSERT INTO delivery_jobs(organization_id,booking_id,kind,due_at,state) VALUES(?,?,?,?,'test_processed')",[$org,$booking,'confirmation',$date]);$job=$s->id();
        $s->run('INSERT INTO delivery_transmissions(job_id,generation,state,updated_at) VALUES(?,1,?,?)',[$job,$old?'unknown':'sent',$date]);
        $s->run('INSERT INTO message_outbox(organization_id,kind,entity_id,dedupe,recipient,subject,guard_hash,state,created_at) VALUES(?,?,?,?,?,?,?,?,?)',[$org,'question_reply',$contactId,hash('sha256','ci-history-mail-'.$i),$address,'CI Archivserie '.$i,hash('sha256','ci-history-guard-'.$i),$old?'unknown':'sent',$date]);
    }
    $db->exec("INSERT INTO organizations(name,timezone) VALUES('CI Fremdmandant Historie','Europe/Berlin')");$foreign=(int)$db->lastInsertId();
    $s->run("INSERT INTO message_outbox(organization_id,kind,entity_id,dedupe,recipient,subject,guard_hash,state,created_at) VALUES(?,'question_reply',1,?,'ci-history-000@example.invalid','CI Fremdmandant nicht anzeigen',?,'sent','2020-01-01 00:00:00')",[$foreign,hash('sha256','ci-other-history'),hash('sha256','ci-other-guard')]);
    $controller=new PortalController($s);
    $section=static function(string $page,string $key,array $filters=[])use($controller):string{
        $html=$controller->page($page,'',false,$filters);
        $start=strpos($html,'id="server-table-'.$page.'-'.$key.'"');
        if($start===false)throw new RuntimeException('Missing server table '.$page.'-'.$key);
        $end=strpos($html,'</table>',$start);
        if($end===false)throw new RuntimeException('Missing table end');
        return substr($html,$start,$end-$start+8);
    };
    $countRows=static function(string $section):int{
        preg_match('~<tbody>(.*?)</tbody>~s',$section,$m);
        return substr_count($m[1]??'','<tr>');
    };
    foreach([
        ['reminders','consents',3,'Pausiert'],
        ['reminders','delivery',3,'Versandstatus unklar'],
        ['reminders','messages',3,'Versandstatus unklar'],
        ['mail','messages',3,'Versandstatus unklar'],
        ['mail','transmissions',4,'Versandstatus unklar']
    ] as [$page,$key,$statusIndex,$status]){
        $initial=$section($page,$key);
        ck($countRows($initial)===50&&!str_contains($initial,'ci-history-000@example.invalid')&&str_contains($initial,'ci-history-304@example.invalid'),$page.' '.$key.' bounded first page');
        $filtered=$section($page,$key,['scope'=>$key,'q'=>'ci-history-','quick'=>[$statusIndex=>$status],'from'=>'2020-01-01','to'=>'2020-01-01']);
        ck($countRows($filtered)===1&&str_contains($filtered,'ci-history-000@example.invalid')&&!str_contains($filtered,'ci-history-304@example.invalid')&&!str_contains($filtered,'CI Fremdmandant nicht anzeigen'),$page.' '.$key.' old record found by combined filters');
        ck(str_contains($filtered,'name="quick['.$statusIndex.']"')&&str_contains($filtered,'value="'.\SprechstundenManager\PortalView::e($status).'" selected'),$page.' '.$key.' persisted visible status');
        $last=$section($page,$key,['scope'=>$key,'q'=>'ci-history-','p'=>'7']);
        ck($countRows($last)===5&&str_contains($last,'ci-history-000@example.invalid')&&!str_contains($last,'ci-history-304@example.invalid'),$page.' '.$key.' seventh page all 305 records accessible');
        $reset=$section($page,$key,['scope'=>$key,'q'=>'ci-history-000','quick'=>[$statusIndex=>$status],'p'=>'7','reset'=>'1']);
        ck($countRows($reset)===50&&str_contains($reset,'ci-history-304@example.invalid'),$page.' '.$key.' reset restores first page');
    }
    $sorted=$section('mail','messages',['scope'=>'messages','q'=>'ci-history-','order'=>'4.asc']);
    ck($countRows($sorted)===50&&str_contains($sorted,'ci-history-000@example.invalid')&&!str_contains($sorted,'CI Fremdmandant nicht anzeigen'),'outbox date sorting across complete tenant history');
    $isolated=$section('reminders','consents',['scope'=>'messages','q'=>'ci-history-000']);
    ck($countRows($isolated)===50&&!str_contains($isolated,'ci-history-000@example.invalid'),'filters affect only the submitted table');
}finally{$db->rollBack();}
}finally{@unlink($dir.'/mfa.key');@unlink($path);@rmdir($dir);}
