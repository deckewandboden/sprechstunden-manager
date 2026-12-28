<?php
declare(strict_types=1);
require dirname(__DIR__).'/app/bootstrap.php';
require dirname(__DIR__).'/app/Installer.php';
require dirname(__DIR__).'/app/PortalController.php';
use SprechstundenManager\{Installer,Config,PortalStore,PortalAuth,PortalController,ConsultationTypes,PortalImages,Users};
if(getenv('CI')!=='true'||getenv('SM_TEST_ISOLATED')!=='1')throw new RuntimeException('CI only');
$c=['database'=>['dsn'=>'mysql:host=127.0.0.1;port=3306;dbname=sm_web_test;charset=utf8mb4','username'=>'sm_web_test','password'=>'ci-web-db-only']];
$db=\SprechstundenManager\database($c['database']);
Installer::initialize($db,'CI netstyle Referenzprüfung','webadmin@example.invalid','CI-web-only-password-123!');
Config::create(dirname(__DIR__).'/private/config.json',$c);
$org=(int)$db->query('SELECT id FROM organizations')->fetchColumn();
$admin=(int)$db->query('SELECT id FROM users')->fetchColumn();
$s=new PortalStore($db,$org,['id'=>$admin,'organization_id'=>$org,'email'=>'webadmin@example.invalid','roles'=>PortalAuth::roles($db,$admin)]);
$s->setModules(PortalStore::MODULES);
$controller=new PortalController($s);
$controller->act('advisor_grant',['id'=>(string)$admin]);
$s->user['roles']=PortalAuth::roles($db,$admin);
$s->run('INSERT INTO advisor_profiles(user_id,public_name,bio,published) VALUES(?,?,?,1) ON DUPLICATE KEY UPDATE public_name=VALUES(public_name),published=1',[$admin,'Markus Wacker','']);
foreach(range(1,10) as $i){
  $controller->act('advisor_create',['name'=>'CI Berater '.$i,'email'=>'advisor'.$i.'@example.invalid','password'=>'CI-only-password-123!','confirm_password'=>'CI-only-password-123!','function'=>'Trainer / Berater']);
}
$first=new DateTimeImmutable('2027-01-11',new DateTimeZone('UTC'));
if($first<=new DateTimeImmutable('today',new DateTimeZone('UTC')))$first=new DateTimeImmutable('next monday',new DateTimeZone('UTC'));
$draft=['title'=>'Offene KI-Sprechstunde','intro'=>'Stellen Sie Ihre Fragen rund um künstliche Intelligenz – von den ersten Schritten über den Einsatz im Unternehmen bis hin zur Automatisierung von Prozessen. Auch Unsicherheiten und Bedenken haben hier ihren Platz.','lead'=>'Sie haben Fragen zu KI? Wir nehmen uns Zeit für Sie.','claim'=>'Kostenlos, unverbindlich und ohne Anmeldung.','host_caption'=>'digital.navigator · netstyle','logo_tint'=>'primary','footer_address'=>'netstyle Informationstechnik GmbH · Am Bühl 2 · 57223 Kreuztal','footer_contact_url'=>'https://example.invalid/kontakt','header_phone'=>'+49 2732 59 28 0','header_email'=>'info@netstyle.de','header_site'=>'https://www.netstyle.de/','question_title'=>'Haben Sie bereits eine konkrete Frage?','question_intro'=>'Schicken Sie uns Ihr Anliegen gerne vorab. So können wir in der Sprechstunde direkt auf Ihre Fragen eingehen.','question_label'=>'Was möchten Sie über KI wissen?','join_label'=>'Zur KI-Sprechstunde','privacy'=>'https://example.invalid/privacy','imprint'=>'https://example.invalid/imprint','sections'=>['appointment','advisors','questions'],'open_settings'=>['enabled'=>'1','host'=>(string)$admin,'first'=>$first->format('Y-m-d'),'last'=>$first->modify('+12 weeks')->format('Y-m-d'),'start'=>'11:00','end'=>'12:00','repeat'=>'weekly','format'=>'online','place'=>'','link'=>'https://teams.microsoft.com/l/meetup-join/ci-no-network','exceptions'=>'']];
$t=ConsultationTypes::create($db,$org,'Offene KI-Sprechstunde',60);
$pid=$s->saveLanding($t,$draft,true,0);
$design=array_replace(\SprechstundenManager\ThemeDesign::DEFAULT,['primary_color'=>'#014ba4','secondary_color'=>'#041b4a','button_color'=>'#014ba4','light_background'=>'#f5f7fa','light_panel'=>'#ffffff','light_text'=>'#081b35','theme'=>'light','font_family'=>'humanist','font_size'=>'16','heading_size'=>'27','corner_radius'=>'8','button_radius'=>'8','header_layout'=>'split','logo_mode'=>'logo','footer_layout'=>'split']);
(new \SprechstundenManager\ThemeDesigner($s))->save($pid,$design);
$controller->act('landing_publish',['id'=>(string)$pid,'landing_revision'=>PortalStore::landingRevision($s->landingRecord($pid))]);

unset($draft['open_settings']); // Other drafts have no independent calendar reservation.
foreach(['Offene Cybersicherheits-Sprechstunde','Offene ERP-Sprechstunde'] as $name){
 $id=ConsultationTypes::create($db,$org,$name,60);
 $s->saveLanding($id,array_replace($draft,['title'=>$name]),false,0);
}
$ind=$s->saveLanding(0,['title'=>'Eigenständige Landingpage ohne Zuordnung'],false,0);
$s->saveLanding($t,array_replace($draft,['title'=>'Zweite Landingpage zum selben Typ']),false,0);
foreach(['KI im Unternehmen'=>30,'Automatisierung'=>45,'KI-Grundlagen & Orientierung'=>30,'Datenschutz und sicherer KI-Einsatz'=>45] as $name=>$duration)$s->run('INSERT INTO consultation_topics(organization_id,name,duration_minutes) VALUES(?,?,?)',[$org,$name,$duration]);
$logo=base64_decode(trim(file_get_contents(__DIR__.'/reference_logo.webp.b64')),true);
$parts=glob(__DIR__.'/reference_original_portrait/*.b64');sort($parts,SORT_STRING);
if(count($parts)!==8)throw new RuntimeException('Original reference portrait missing');
$photo=base64_decode(implode('',array_map('file_get_contents',$parts)),true);
if(!$photo||!getimagesizefromstring($photo))throw new RuntimeException('Reference portrait invalid');
PortalImages::save($s,'organization_logo',$org,$logo);
PortalImages::save($s,'internal_avatar',$admin,$photo);
PortalImages::save($s,'public_avatar',$admin,$photo);
\SprechstundenManager\Organization::saveBranding($db,$org,['brand_name'=>'netstyle']);
$contact=\SprechstundenManager\Contacts::createOrFind($db,$org,'workflow-contact@example.invalid','CI Kontakt','CI Beispiel GmbH');
file_put_contents('/tmp/sm-r0856-fixture.json',json_encode(['type'=>$t,'published'=>$pid,'unassigned'=>$ind,'admin'=>$admin,'contact'=>$contact,'month'=>$first->format('Y-m'),'date'=>$first->format('Y-m-d')],JSON_THROW_ON_ERROR));
echo "PASS fresh fixture: 11 accounts, 5 independent pages, 3 types and recurring appointments\n";
