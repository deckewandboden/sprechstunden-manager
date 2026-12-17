<?php
declare(strict_types=1);
require dirname(__DIR__).'/app/bootstrap.php';
require dirname(__DIR__).'/app/PortalController.php';
require dirname(__DIR__).'/app/Installer.php';
use SprechstundenManager\{PortalStore,PortalAuth,PortalController,PortalDenied,Users,Organization,ContactInput,Questions,ConsultationTypes,GraphAvailability,CalendarRules,ReminderConsent,Security,Installer};
$db=SprechstundenManager\database(['dsn'=>getenv('TEST_DSN'),'username'=>getenv('TEST_DB_USER'),'password'=>getenv('TEST_DB_PASSWORD')]);
if($db->query('SELECT DATABASE()')->fetchColumn()!=='sm_test')throw new RuntimeException('CI only');
Security::start(false);
$checks=[];
function ck(bool $b,string $label):void{global $checks;if(!$b)throw new RuntimeException('FAIL '.$label);$checks[]=$label;}
function denied(callable $fn,string $label):void{try{$fn();}catch(InvalidArgumentException|PortalDenied|PDOException){ck(true,$label);return;}throw new RuntimeException('FAIL accepted '.$label);}
$db->exec("INSERT INTO organizations(name,timezone) VALUES('Audit organization','Europe/Berlin')");
$org=(int)$db->lastInsertId();$pass='CI-audit-only-password-123!';
$admin=Users::create($db,$org,'audit-admin@example.invalid',$pass,'administrator');
$operator=Users::create($db,$org,'audit-operator@example.invalid',$pass,'administrator');
$advisor=Users::create($db,$org,'audit-advisor@example.invalid',$pass,'advisor');
$viewer=Users::create($db,$org,'audit-viewer@example.invalid',$pass,'viewer');
$make=fn($id)=>new PortalStore($db,$org,['id'=>$id,'organization_id'=>$org,'email'=>'audit-fixture@example.invalid','roles'=>PortalAuth::roles($db,$id),'session_version'=>PortalAuth::version($db,$id)]);
$s=$make($admin);$old=$make($operator);$a=$make($advisor);$v=$make($viewer);$guest=new PortalStore($db,$org);$c=new PortalController($s);
$s->setModules(PortalStore::MODULES);
$brand=['brand_name'=>'Audit Brand','primary_color'=>'#ffffff','secondary_color'=>'#ffffff','theme'=>'light','density'=>'compact'];
$c->act('branding',$brand);ck(Organization::settings($db,$org)['brand_name']==='Audit Brand','branding saves in organization transaction');
ck((bool)$s->one("SELECT id FROM audit_events WHERE actor_id=? AND event_code='branding.updated'",[$admin]),'branding audit saved');
$created=$c->act('user_create',['email'=>'audit-created@example.invalid','password'=>$pass,'role'=>'viewer']);
ck($created==='users'&&(bool)$s->one('SELECT id FROM users WHERE organization_id=? AND email=?',[$org,'audit-created@example.invalid']),'user creation commits together with audit');
ck((bool)$s->one("SELECT id FROM audit_events WHERE actor_id=? AND event_code='user.created'",[$admin]),'user audit saved');
$s->changeRole($operator,'viewer');$stale=new PortalController($old);
denied(fn()=>$stale->act('branding',array_replace($brand,['brand_name'=>'Forged'])),'stale administrator branding denied inside lock');
ck(Organization::settings($db,$org)['brand_name']==='Audit Brand','stale branding unchanged');
denied(fn()=>$stale->act('user_create',['email'=>'audit-forged@example.invalid','password'=>$pass,'role'=>'administrator']),'stale administrator user create denied inside lock');
ck(!$s->one('SELECT id FROM users WHERE email=?',['audit-forged@example.invalid']),'no unauthorized account');
try{$s->transaction(function()use($db,$org,$pass){Users::create($db,$org,'audit-rollback@example.invalid',$pass,'viewer');throw new InvalidArgumentException('rollback');});}catch(InvalidArgumentException){}
ck(!$s->one('SELECT id FROM users WHERE email=?',['audit-rollback@example.invalid']),'outer rollback also rolls back nested user insert');
try{$s->transaction(function()use($db,$org,$brand){Organization::saveBranding($db,$org,array_replace($brand,['brand_name'=>'Rollback']));throw new InvalidArgumentException('rollback');});}catch(InvalidArgumentException){}
ck(Organization::settings($db,$org)['brand_name']==='Audit Brand','outer rollback also rolls back nested settings');
$type=ConsultationTypes::create($db,$org,'Audit type',30);
$c->act('topic_create',['name'=>'Audit topic']);$topic=(int)$s->one('SELECT id FROM consultation_topics WHERE organization_id=?',[$org])['id'];
foreach([[],['active'=>'no'],['active'=>['1']]] as $bad){
  denied(fn()=>$c->act('user_active',$bad+['id'=>(string)$advisor]),'invalid explicit account status');
  denied(fn()=>$c->act('type_active',$bad+['id'=>(string)$type]),'invalid explicit type status');
  denied(fn()=>$c->act('topic_active',$bad+['id'=>(string)$topic]),'invalid explicit topic status');
}
ck($s->advisor($advisor)['id']==$advisor&&$s->type($type,true)['id']==$type,'invalid toggles preserve state');
denied(fn()=>$c->act('topic_active',['id'=>'999999999','active'=>'0']),'nonexistent topic rejected');
$c->act('topic_active',['id'=>(string)$topic,'active'=>'0']);
denied(fn()=>$c->act('topic_link',['type'=>(string)$type,'topic'=>(string)$topic]),'archived topic cannot be newly linked');
$c->act('topic_active',['id'=>(string)$topic,'active'=>'1']);$c->act('topic_link',['type'=>(string)$type,'topic'=>(string)$topic]);
ck((bool)$s->one('SELECT topic_id FROM type_topics WHERE type_id=? AND topic_id=?',[$type,$topic]),'active association permitted');
foreach([true,false,1.0,[],null,'999999999999999999999999'] as $bad)denied(fn()=>PortalStore::positive($bad),'ambiguous or overflow identifier rejected');
ck(PortalStore::positive('1')===1&&PortalStore::positive(1)===1,'valid identifiers accepted');
foreach(["bad\xff","\xc3\x28","bad\0"] as $bad){
  denied(fn()=>ContactInput::name($bad),'invalid name encoding/control rejected');
  denied(fn()=>ContactInput::body($bad),'invalid body encoding/control rejected');
}
denied(fn()=>ContactInput::email("audit@example.invalid\0"),'raw email control rejected');
ck(ContactInput::name('Äußere Beratung')==='Äußere Beratung','valid multilingual text');
ck(ContactInput::body("Zeile 1\nZeile 2")==="Zeile 1\nZeile 2",'valid multiline text');
$day=(new DateTimeImmutable('today',CalendarRules::timezone('Europe/Berlin')))->modify('+7 days');
$hours=$s->addHours($advisor,(int)$day->format('N'),'09:00','12:00');
$block=$s->addBlock($advisor,$day->format('Y-m-d').'T13:00',$day->format('Y-m-d').'T14:00','break','Pause');
$s->setUser($advisor,false);
ck(PortalAuth::roles($db,$advisor)===[]&&PortalAuth::roles($db,$advisor,false)===['advisor'],'inactive role shown without granting rights');
denied(fn()=>$a->removeHours($hours),'inactive advisor cannot mutate hours');
$s->removeHours($hours);ck(!$s->one('SELECT id FROM working_hours WHERE id=?',[$hours]),'admin removes inactive advisor hours');
$s->removeBlock($block);ck(!$s->one('SELECT id FROM calendar_blocks WHERE id=?',[$block]),'admin removes inactive advisor block');
$future=$s->addBlock(null,$day->format('Y-m-d').'T13:00',$day->format('Y-m-d').'T14:00','holiday','Test');
denied(fn()=>$c->act('organization',['name'=>'Audit organization','timezone'=>'UTC']),'future block protects timezone');
ck($s->organization()['timezone']==='Europe/Berlin','timezone preserved on conflict');
$s->removeBlock($future);$c->act('organization',['name'=>'Audit organization','timezone'=>'UTC']);
ck($s->organization()['timezone']==='UTC','timezone change after cleanup');
$s->setUser($advisor,true);$a=$make($advisor);
$delivery=$s->addHours($advisor,(int)$day->format('N'),'09:00','12:00');
$extra=$s->addHours($advisor,(int)$day->format('N'),'13:00','15:00');
$slot=$s->createSlot($type,$advisor,$day->format('Y-m-d').'T09:30');
denied(fn()=>$s->removeHours($delivery),'hours with dependent booking window protected');
ck((bool)$s->one('SELECT id FROM working_hours WHERE id=?',[$delivery]),'dependent hours rollback');
$graphConfig=['tenant_id'=>'00000000-0000-0000-0000-000000000001','client_id'=>'00000000-0000-0000-0000-000000000002','client_secret'=>'fixture','mailboxes'=>[$advisor=>'audit-graph@example.invalid']];
$graph=new GraphAvailability($graphConfig,fn()=>throw new RuntimeException('offline fixture'));
$withGraph=new PortalStore($db,$org,$s->user,$graph);
$withGraph->removeHours($extra);ck(!$s->one('SELECT id FROM working_hours WHERE id=?',[$extra]),'irrelevant hour removal does not depend on external provider');
$start=PortalStore::fromUtc('2027-01-15 10:00:00');$end=$start->modify('+30 minutes');
ck(!$graph->free($advisor,$end,$start)&&!$graph->free($viewer,$end,$start),'invalid Graph ranges never free');
ck(!$graph->free($advisor,$start,$start)&&!$graph->free($viewer,$start,$start),'empty Graph ranges never free');
denied(fn()=>$graph->warm($viewer,$end,$start),'invalid unmapped range rejected');
$mail='audit-graph@example.invalid';
foreach([['value'=>[1=>['scheduleId'=>$mail,'scheduleItems'=>[]]]],['value'=>[['scheduleId'=>[], 'scheduleItems'=>[]]]],['value'=>[['scheduleId'=>$mail,'scheduleItems'=>['x'=>[]]]]]] as $invalid){
 try{GraphAvailability::parse($invalid,$mail);throw new LogicException('invalid response accepted');}catch(RuntimeException){ck(true,'malformed provider payload rejected');}
}
$landing=['title'=>'Audit landing','intro'=>'CI','privacy'=>'https://example.invalid/privacy','imprint'=>'https://example.invalid/imprint'];
$s->saveLanding($type,$landing,true);
$token=(new ReminderConsent($guest))->request($type,'audit-visitor@example.invalid','Audit visitor');
$revoke=(new ReminderConsent($guest))->confirm($token);
$s->run("UPDATE subscription_tokens SET expires_at=DATE_SUB(UTC_TIMESTAMP(),INTERVAL 1 DAY) WHERE token_hash=?",[hash('sha256',$revoke)]);
(new ReminderConsent($guest))->revoke($revoke);
ck((bool)$s->one("SELECT id FROM reminder_subscriptions WHERE status='revoked' AND type_id=?",[$type]),'old withdrawal link remains effective');
denied(fn()=>(new ReminderConsent($guest))->revoke($revoke),'withdrawal remains single use');
$booking=$guest->book($type,$slot,'audit-booking@example.invalid','Audit booking');
ck(str_contains((new PortalController($v))->page('dashboard'),'Buchungen gesamt'),'enabled dashboard report contains bookings');
$s->setModules(['consultations','contacts','questions','reports']);
ck(!str_contains((new PortalController($v))->page('dashboard'),'Buchungen gesamt'),'disabled appointment data absent from dashboard');
$s->mutationModule('appointments');
denied(fn()=>$s->transaction(fn()=>$s->run("UPDATE organizations SET name='Bad' WHERE id=?",[$org])),'mutation module checked inside lock');
$s->mutationModule(null);
ck($s->organization()['name']==='Audit organization','failed mutation rolled back');
$s->setModules(PortalStore::MODULES);
$ip='ci-audit-address';
for($i=0;$i<30;$i++)PortalAuth::rate($db,'login-ip:'.$ip,30);
ck(!PortalAuth::login($db,'audit-flood@example.invalid',$pass,$ip),'IP limit denies authentication');
ck(!$s->one('SELECT bucket FROM login_limits WHERE bucket=?',[hash('sha256','login-account:audit-flood@example.invalid')]),'IP limit prevents new account bucket');
ck(!PortalAuth::login($db,'not-an-email',$pass,'ci-audit-invalid'),'invalid email rejected');
ck(!$s->one('SELECT bucket FROM login_limits WHERE bucket=?',[hash('sha256','login-account:not-an-email')]),'invalid email does not allocate account bucket');
try{Installer::initialize($db,'Second installation','audit-second@example.invalid',$pass);throw new LogicException('reinstall accepted');}catch(RuntimeException $e){ck($e->getMessage()==='Installation already initialized','initialized database rejected before migrations');}
ck(!$s->one('SELECT id FROM users WHERE email=?',['audit-second@example.invalid']),'reinstall did not create account');
// Public pagination must count genuinely bookable slots rather than only the first candidates.
$bulkType=ConsultationTypes::create($db,$org,'Audit paging',5);
$s->saveLanding($bulkType,$landing,true);
$bulkDate=(new DateTimeImmutable('today',new DateTimeZone('UTC')))->modify('+8 days');
$s->addHours($advisor,(int)$bulkDate->format('N'),'00:00','23:59');
$base=$bulkDate->setTime(1,0);$ids=[];
for($j=0;$j<201;$j++){
 $from=$base->modify('+'.($j*5).' minutes');$to=$from->modify('+5 minutes');
 $s->run("INSERT INTO consultation_slots(organization_id,type_id,advisor_id,starts_at,ends_at) VALUES(?,?,?,?,?)",[$org,$bulkType,$advisor,PortalStore::utc($from),PortalStore::utc($to)]);
 $ids[]=$s->id();
}
$localSlots=$guest->publicSlots($bulkType);
ck(count($localSlots)===200,'local public availability remains capped at 200');
ck((int)$localSlots[0]['id']===$ids[0]&&(int)$localSlots[199]['id']===$ids[199],'public slot ordering stable');
$requests=0;
$bulkResponse=['value'=>[['scheduleId'=>$mail,'scheduleItems'=>[['start'=>['dateTime'=>$base->format('Y-m-d\TH:i:s'),'timeZone'=>'UTC'],'end'=>['dateTime'=>$base->modify('+1000 minutes')->format('Y-m-d\TH:i:s'),'timeZone'=>'UTC'],'status'=>'busy']]]]];
$bulkGraph=new GraphAvailability($graphConfig,function($url,$headers,$body)use(&$requests,$bulkResponse){$requests++;return str_contains($url,'login.microsoftonline.com')?['access_token'=>'fixture.test.token']:$bulkResponse;});
$graphGuest=new PortalStore($db,$org,null,$bulkGraph);
$available=$graphGuest->publicSlots($bulkType);
ck(count($available)===1&&(int)$available[0]['id']===$ids[200],'free slot after 200 external busy slots remains visible');
ck($requests===2,'pagination reuses one OAuth request and one schedule read');
denied(fn()=>$graphGuest->book($bulkType,$ids[0],'audit-busy@example.invalid','Busy fixture'),'direct booking of external busy slot denied');
$badConfig=GraphAvailability::forPortal(['graph'=>['readonly_enabled'=>true]]);
$badGuest=new PortalStore($db,$org,null,$badConfig);
ck($badGuest->publicSlots($bulkType)===[],'broken external config never reports free bookings');
denied(fn()=>$badGuest->book($bulkType,$ids[200],'audit-busy@example.invalid','Busy fixture'),'direct booking with broken configuration denied');
ck(str_contains((new PortalController(new PortalStore($db,$org,$s->user,$badConfig)))->page('integrations'),'Graph-Konfiguration ungültig'),'administrators can diagnose misconfiguration');
$s->setModules(array_values(array_diff(PortalStore::MODULES,['integrations'])));
ck(count($badGuest->publicSlots($bulkType))===200,'disabled module allows local availability despite broken private config');
$s->setModules(PortalStore::MODULES);
ck(!$s->one('SELECT id FROM bookings WHERE slot_id IN (?,?)',[$ids[0],$ids[200]]),'denied bookings never create records');
$former=Users::create($db,$org,'audit-former@example.invalid',$pass,'advisor');
$formerHours=$s->addHours($former,(int)$bulkDate->format('N'),'08:00','10:00');
$calendar=new \SprechstundenManager\CalendarWorkspace($s);
$hourAdvisors=function()use($calendar,$bulkDate){$ids=[];foreach($calendar->week($bulkDate->format('Y-m-d'))['days'] as $d)foreach($d['hours'] as $h)$ids[]=(int)$h['advisor_id'];return $ids;};
ck(in_array($former,$hourAdvisors(),true),'active advisor hours visible');
$s->changeRole($former,'viewer');
ck((bool)$s->one('SELECT id FROM working_hours WHERE id=?',[$formerHours]),'old hours retained after role change');
ck(!in_array($former,$hourAdvisors(),true),'former advisor hours excluded from week view');
denied(fn()=>$calendar->week($bulkDate->format('Y-m-d'),$former),'former advisor calendar filter denied');
$s->changeRole($former,'advisor');
ck(in_array($former,$hourAdvisors(),true),'restored advisor role restores hours');
$s->setUser($former,false);
ck(!in_array($former,$hourAdvisors(),true),'inactive advisor hours excluded');
session_destroy();
foreach($checks as $i=>$label)echo 'PASS '.($i+1).' '.$label.PHP_EOL;
echo 'Code audit '.count($checks)." checks PASS\n";
