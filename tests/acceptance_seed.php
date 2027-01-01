<?php
declare(strict_types=1);
require dirname(__DIR__).'/app/bootstrap.php';
require dirname(__DIR__).'/app/PortalController.php';
require dirname(__DIR__).'/app/AcceptanceSeed.php';
use SprechstundenManager\{PortalStore,PortalAuth,PortalController,PortalImages,PortalDenied,Users,Security,AcceptanceSeed,SessionWorkspace,ThemeDesign,PortalView};
$db=SprechstundenManager\database(['dsn'=>getenv('TEST_DSN'),'username'=>getenv('TEST_DB_USER'),'password'=>getenv('TEST_DB_PASSWORD')]);
if($db->query('SELECT DATABASE()')->fetchColumn()!=='sm_test')throw new RuntimeException('CI only');
Security::start(false);
$checks=0;function ck($v,$msg){global $checks;if(!$v)throw new RuntimeException('FAIL '.$msg);echo 'PASS '.(++$checks).' '.$msg.PHP_EOL;}
$db->exec("INSERT INTO organizations(name,timezone) VALUES('Acceptance CI','Europe/Berlin')");$org=(int)$db->lastInsertId();
$admin=Users::create($db,$org,'acceptance-admin@example.invalid','ci-local-admin-password-123','administrator');
$make=fn($id)=>new PortalStore($db,$org,['id'=>$id,'organization_id'=>$org,'email'=>'ci@example.invalid','roles'=>PortalAuth::roles($db,$id),'session_version'=>PortalAuth::version($db,$id)]);
$s=$make($admin);$folder=sys_get_temp_dir().'/sm-seed-'.bin2hex(random_bytes(6));mkdir($folder,0700);
$f=['users'=>[['id'=>1,'name'=>'CI Host'],['id'=>2,'name'=>'CI Alex','email'=>'accept-alex@example.invalid'],['id'=>3,'name'=>'CI Sam','email'=>'accept-sam@example.invalid']],
'sessionTypes'=>[['id'=>1,'name'=>'CI KI','advisor'=>1],['id'=>2,'name'=>'CI Cyber','advisor'=>2,'description'=>'Cyber questions','start'=>'10:00','end'=>'11:00'],['id'=>3,'name'=>'CI ERP','advisor'=>1,'description'=>'ERP questions','start'=>'14:00','end'=>'15:00']],
'sessions'=>[['typeId'=>1,'date'=>'2027-01-11'],['typeId'=>1,'date'=>'2027-04-05'],['typeId'=>2,'date'=>'2027-02-02'],['typeId'=>3,'date'=>'2027-02-03']],
'topics'=>[['name'=>'KI Thema']], 'contacts'=>[['id'=>1,'first'=>'CI','last'=>'Person','email'=>'accept-contact@example.invalid']],
'questions'=>[['typeId'=>1,'contact'=>1,'owner'=>1,'text'=>'What is AI?','status'=>'Offen'],['typeId'=>2,'contact'=>1,'owner'=>2,'text'=>'Cyber?','status'=>'Erledigt']],
'hours'=>[['advisor'=>1,'days'=>[1,2,3,4,5],'start'=>'09:00','end'=>'17:00'],['advisor'=>2,'days'=>[1,2,3,4],'start'=>'10:00','end'=>'16:00']],
'absences'=>[['advisor'=>1,'start'=>'2027-01-25','end'=>'2027-01-29','kind'=>'Urlaub']],
'holidays'=>['2027-01-01'],'holidayInfo'=>['2027-01-01'=>'Neujahr'],
'outlook'=>[['advisor'=>2,'date'=>'2027-01-12','time'=>'11:00','duration'=>60,'busy'=>true,'private'=>true,'title'=>'Private detail']],
'bookings'=>[['advisor'=>1,'date'=>'2027-01-13','time'=>'16:00','duration'=>30,'contact'=>1]],'reminders'=>[['typeId'=>1,'contact'=>1]]];
$base=['profile'=>['email'=>'','phone'=>''],'design'=>[],'landing'=>['title'=>'CI KI','intro'=>'CI text','privacy'=>'https://example.invalid/privacy','imprint'=>'https://example.invalid/imprint','sections'=>['appointment','advisors','questions'],'open_settings'=>['enabled'=>'1','first'=>'2027-01-11','last'=>'2027-04-05','start'=>'11:00','end'=>'12:00','repeat'=>'weekly','format'=>'online','place'=>'','exceptions'=>'','link'=>'']]];
file_put_contents($folder.'/fixture.json',json_encode($f));file_put_contents($folder.'/landing.json',json_encode($base));
$im=imagecreatetruecolor(8,8);foreach(['logo.webp','profile.webp','avatar.png'] as $name)imagepng($im,$folder.'/'.$name);imagedestroy($im);
$seed=new AcceptanceSeed($s,$folder);
try{
ck(!$seed->done(),'initial state');
try{(new AcceptanceSeed(new PortalStore($db,$org),$folder))->apply();throw new RuntimeException('anonymous accepted');}catch(PortalDenied){ck(true,'anonymous blocked');}
$seed->apply();$s=$make($admin);$seed=new AcceptanceSeed($s,$folder);
ck($seed->done(),'one-time marker');
ck(in_array('advisor',PortalAuth::roles($db,$admin),true),'host can advise');
$count=fn($sql)=>(int)$s->one($sql,[$org])['n'];
ck($count('SELECT COUNT(*) n FROM consultation_types WHERE organization_id=?')===3,'three offers');
ck($count('SELECT COUNT(*) n FROM consultation_types t JOIN landing_page_records l ON l.type_id=t.id WHERE t.organization_id=? AND l.published_json IS NULL')===3,'three draft pages only');
ck($count('SELECT COUNT(*) n FROM users WHERE organization_id=?')===3,'three users');
ck($count('SELECT COUNT(*) n FROM contacts WHERE organization_id=?')===1,'contact');
ck($count('SELECT COUNT(*) n FROM questions WHERE organization_id=?')===2,'questions');
ck($count('SELECT COUNT(*) n FROM working_hours WHERE organization_id=?')===9,'hours');
ck($count('SELECT COUNT(*) n FROM calendar_blocks WHERE organization_id=?')===3,'blocks');
ck($count('SELECT COUNT(*) n FROM calendar_blocks WHERE organization_id=? AND label="Reserviert"')===1,'private calendar label');
ck($count('SELECT COUNT(*) n FROM consultation_slots WHERE organization_id=?')===1,'booking slot');
ck($count('SELECT COUNT(*) n FROM delivery_jobs WHERE organization_id=?')===0,'no delivery jobs');
ck($count('SELECT COUNT(*) n FROM theme_templates WHERE organization_id=?')===3,'templates');
ck(PortalImages::exists($s,'organization_logo',$org)&&PortalImages::exists($s,'internal_avatar',$admin)&&PortalImages::exists($s,'public_avatar',$admin),'separate image files');
ck($seed->apply()['already']===true,'idempotent');
ck($count('SELECT COUNT(*) n FROM questions WHERE organization_id=?')===2,'no duplicates');
$controller=new PortalController($s);
ck(str_contains($controller->page('account'),'Meine Sprechstunden'),'account menu');
ck(!str_contains($controller->page('types'),'Vollständiges Angebot importieren'),'no import panel');
$e=new SessionWorkspace($s);
ck(count($e->events(false))===15,'all recurrences');
ck(count($e->events(true))===14,'own admin recurrences only');
$alex=(int)$s->one('SELECT id FROM users WHERE organization_id=? AND email=?',[$org,'accept-alex@example.invalid'])['id'];
ck(count((new SessionWorkspace($make($alex)))->events(false))===1,'advisor scope');
ck(str_contains($controller->page('sessions','',false,['month'=>'2027-02']),'CI Cyber'),'month view');
ck(str_contains($controller->page('landing'),'inline-actions'),'landing action row');
ck(ThemeDesign::validated(array_replace(ThemeDesign::DEFAULT,['portal_font_size'=>'10']))['portal_font_size']==='10','free font size');
foreach([[],[[PortalView::badge('Bearbeitet')]]] as $auditRows){
    $auditTable=PortalView::table(['Aktion'],$auditRows);
    ck(str_contains($auditTable,'status-cell dn-status-col')&&!str_contains($auditTable,'action-cell')&&str_contains($auditTable,'aria-sort="none"')&&str_contains($auditTable,'Alle Aktionen'),'audit value is sortable and filterable, even when empty');
}
$actionsTable=PortalView::table(['Aktionen'],[['–']]);
ck(str_contains($actionsTable,'action-cell dn-action-col')&&!str_contains($actionsTable,'aria-sort=')&&!str_contains($actionsTable,'Alle Aktionen'),'action controls excluded from data filters, even without permission');
\SprechstundenManager\Config::create($folder.'/graph.json',['database'=>['dsn'=>'mysql:test','username'=>'fixture','password'=>'fixture']]);
$graphController=new PortalController($s,$folder.'/graph.json');
ck(str_contains($graphController->page('integrations'),'Einrichtung und Test sind unabhängig möglich'),'visible inactive integration');
$palette=\SprechstundenManager\ThemeDesigner::global($s);
$portalFields=array_intersect_key($palette,array_flip(\SprechstundenManager\PortalDesignWorkspace::SETTINGS)+\SprechstundenManager\PortalPalette::DEFAULT);
$portalFields['portal_font_size']='10';$portalFields['portal_palette']='custom';
$controller->act('portal_design_save',$portalFields+['operation'=>'profile','profile_name'=>'CI Farbe']);
ck(str_contains($controller->page('portal_design'),'CI Farbe'),'named color profile persisted');
$paletteEditor=$controller->page('portal_design','',false,['edit'=>'profile','profile'=>'CI Farbe']);
ck(preg_match('/name="active_revision" value="([a-f0-9]{64})"/',$paletteEditor,$liveStamp)===1,'company design revision rendered');
ck(preg_match('/name="profile_revision" value="([a-f0-9]{64})"/',$paletteEditor,$savedStamp)===1,'saved palette revision rendered');
$controller->act('portal_design_save',$portalFields+['operation'=>'save','active_revision'=>$liveStamp[1],'selected_profile'=>'CI Farbe','profile_revision'=>$savedStamp[1]]);
ck(\SprechstundenManager\ThemeDesigner::global($s)['portal_font_size']==='10','company typography persisted');
ck(\SprechstundenManager\ThemeDesigner::global($s)['font_size']===$palette['font_size'],'public typography unchanged');
$controller->act('portal_design_save',['operation'=>'delete','selected_profile'=>'CI Farbe','profile_revision'=>$savedStamp[1]]);
ck(!str_contains($controller->page('portal_design'),'CI Farbe'),'named profile deleted');

$examples=new \SprechstundenManager\PortalExamples($s);
$_SERVER['HTTP_HOST']='example.invalid';
try{$examples->apply();throw new RuntimeException('Unexpected demo access');}catch(PortalDenied){}
$_SERVER['HTTP_HOST']='sprechstunde.decke-wand-boden.de';
$counts=fn()=>array_map(fn($table)=>(int)$db->query("SELECT COUNT(*) FROM ".$table)->fetchColumn(),['contacts','questions','bookings','open_session_occurrences','open_session_reports','open_session_attendees']);
$before=$counts();
$examples->apply();
$after=$counts();
ck(array_map(fn($a,$b)=>$a-$b,$after,$before)===[6,6,6,12,8,23],'linked demo records');
$examples->apply();
ck($examples->present()&&$counts()===$after,'idempotent demo data');
// An explicit preview must keep its host, even if a different advisor has a future slot.
$fixture=$s->one("SELECT o.id occurrence_id,p.advisor_id,p.page_id,p.type_id,p.id plan_id,p.config_json FROM open_session_plans p JOIN open_session_occurrences o ON o.plan_id=p.id JOIN advisor_profiles ap ON ap.user_id=p.advisor_id WHERE p.organization_id=? AND ap.public_name='Demo · Lea Sommer' AND p.status='draft' ORDER BY o.starts_at LIMIT 1",[$org]);
$oid=(int)$fixture['occurrence_id'];$pid=(int)$fixture['page_id'];
$alt=$s->one("SELECT user_id FROM advisor_profiles WHERE public_name='Demo · Niklas Winter' AND user_id IN (SELECT id FROM users WHERE organization_id=?)",[$org]);
$s->run('UPDATE advisor_profiles SET published=1 WHERE user_id=?',[$alt['user_id']]);
$s->run("INSERT INTO consultation_slots(organization_id,type_id,advisor_id,starts_at,ends_at,status) VALUES(?,?,?,'2038-05-04 10:00:00','2038-05-04 11:00:00','open')",[$org,$fixture['type_id'],$alt['user_id']]);
$preview=fn()=>$controller->publicPage($pid,true,occurrence:$oid);
$html=$preview();
ck(str_contains($html,'Demo · Lea Sommer')&&!str_contains($html,'Niklas Winter'),'specific preview excludes unrelated advisor');
ck(str_contains($html,'href="?preview='.$pid.'&amp;preview_occurrence='.$oid.'"'),'brand link keeps occurrence');
$otherPage=$s->one('SELECT page_id FROM open_session_plans WHERE organization_id=? AND advisor_id=? AND page_id<>? LIMIT 1',[$org,$alt['user_id'],$pid]);
ck((int)$otherPage['page_id']>0,'second landing page for isolation test');
try{$controller->publicPage((int)$otherPage['page_id'],true,occurrence:$oid);throw new RuntimeException('Unexpected landing access');}catch(PortalDenied|InvalidArgumentException){}
$config=json_decode($fixture['config_json'],true,16,JSON_THROW_ON_ERROR);
$config['format']='online';$config['link']='https://teams.microsoft.com/l/meetup-join/test-only';$config['capacity']=4;
$s->run('UPDATE open_session_plans SET config_json=? WHERE id=?',[json_encode($config,JSON_THROW_ON_ERROR),$fixture['plan_id']]);
$html=$preview();
ck(str_contains($html,'Microsoft Teams')&&!str_contains($html,'meetup-join/test-only'),'preview retains meeting type without revealing URL');
$s->run('UPDATE open_session_occurrences SET cancelled=1 WHERE id=?',[$oid]);
$html=$preview();
ck(str_contains($html,'Dieser Termin wurde abgesagt.')&&!str_contains($html,'group-register')&&!str_contains($html,'Nächster Termin')&&!str_contains($html,'Termin speichern'),'cancelled preview has no registration or upcoming countdown');
$s->run('UPDATE open_session_occurrences SET cancelled=0 WHERE id=?',[$oid]);
$s->run('UPDATE open_session_plans SET config_json=? WHERE id=?',[$fixture['config_json'],$fixture['plan_id']]);
$s->run('UPDATE users SET active=0 WHERE id=?',[$fixture['advisor_id']]);
$html=$preview();
ck(str_contains($html,'kein aktiver Gastgeber')&&!str_contains($html,'Niklas Winter'),'inactive host cannot be replaced with another advisor');
$s->run('UPDATE users SET active=1 WHERE id=?',[$fixture['advisor_id']]);
$past=$s->one('SELECT o.id FROM open_session_occurrences o JOIN open_session_plans p ON p.id=o.plan_id WHERE p.page_id=? AND o.ends_at<UTC_TIMESTAMP() LIMIT 1',[$pid]);
$html=$controller->publicPage($pid,true,occurrence:(int)$past['id']);
ck(str_contains($html,'Diese Sprechstunde ist beendet.')&&!str_contains($html,'ohne vorherige Buchung'),'ended preview has no invitation');
$other=$s->one("SELECT id,type_id FROM consultation_slots WHERE organization_id=? AND advisor_id<>? LIMIT 1",[$org,$admin]);
$s->run("INSERT INTO consultation_slots(organization_id,type_id,advisor_id,starts_at,ends_at,status) VALUES(?,?,?,'2038-05-04 10:00:00','2038-05-04 11:00:00','open')",[$org,$other['type_id'],$admin]);
$own=$s->id();
foreach([['mine'=>'1'],['mine'=>'1','scope'=>'list','reset'=>'1'],['mine'=>'1','scope'=>'list','sort'=>'0','direction'=>'asc']] as $query){
 $mine=$controller->page('bookings','',false,$query);
 ck(str_contains($mine,'id="slot-'.$own.'"')&&!str_contains($mine,'id="slot-'.$other['id'].'"'),'personal administrator bookings by actor');
 ck(str_contains($mine,'name="mine" value="1"')&&str_contains($mine,'mine=1&amp;edit='.$own),'personal context kept');
}
ck(str_contains($controller->page('bookings'),'id="slot-'.$other['id'].'"'),'administrator overview retains colleague bookings');
$origin=['scope'=>'list','q'=>'Daten & Test','mine'=>'1','sort'=>'0','direction'=>'asc'];
$plan=$controller->page('bookings','Bitte Termin prüfen.',true,$origin+['edit'=>'plan','booking_draft'=>['advisor'=>(string)$admin]]);
$destination=PortalView::e('?page=bookings&'.http_build_query(PortalController::bookingState($origin)));
ck(str_contains($plan,'data-return="'.$destination.'"')&&substr_count($plan,'href="'.$destination.'"')>=2,'invalid booking keeps escaped personal return path for all exits');
foreach(['contacts','questions','types','topics','profiles','landing','reports'] as $p){
 $html=$controller->page($p,'',false,$p==='reports'?['report_tab'=>'participants']:[]);
 ck(str_contains($html,'Demo ·')||str_contains($html,'demo-'),'demo visible '.$p);
}
}finally{foreach(glob($folder.'/*') as $file)unlink($file);rmdir($folder);}
echo "Acceptance seed: $checks checks PASS\n";
