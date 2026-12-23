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
$s->run('INSERT INTO advisor_profiles(user_id,public_name,bio,published) VALUES(?,?,?,1) ON DUPLICATE KEY UPDATE public_name=VALUES(public_name),published=1',[$admin,'CI Gastgeber','']);
foreach(range(1,10) as $i){
  $controller->act('advisor_create',['name'=>'CI Berater '.$i,'email'=>'advisor'.$i.'@example.invalid','password'=>'CI-only-password-123!','confirm_password'=>'CI-only-password-123!','function'=>'Trainer / Berater']);
}
$first=new DateTimeImmutable('next monday',new DateTimeZone('UTC'));
$draft=['title'=>'Offene KI-Sprechstunde','intro'=>'CI Referenztext, Fragen zu KI und Automatisierung.','lead'=>'Wir nehmen uns Zeit für Sie.','privacy'=>'https://example.invalid/privacy','imprint'=>'https://example.invalid/imprint','sections'=>['appointment','advisors','questions'],'open_settings'=>['enabled'=>'1','host'=>(string)$admin,'first'=>$first->format('Y-m-d'),'last'=>$first->modify('+12 weeks')->format('Y-m-d'),'start'=>'11:00','end'=>'12:00','repeat'=>'weekly','format'=>'online','place'=>'','link'=>'','exceptions'=>'']];
$t=ConsultationTypes::create($db,$org,'Offene KI-Sprechstunde',60);
$pid=$s->saveLanding($t,$draft,true,0);
unset($draft['open_settings']); // Other drafts have no independent calendar reservation.
foreach(['Offene Cybersicherheits-Sprechstunde','Offene ERP-Sprechstunde'] as $name){
 $id=ConsultationTypes::create($db,$org,$name,60);
 $s->saveLanding($id,array_replace($draft,['title'=>$name]),false,0);
}
$ind=$s->saveLanding(0,['title'=>'Eigenständige Landingpage ohne Zuordnung'],false,0);
$s->saveLanding($t,array_replace($draft,['title'=>'Zweite Landingpage zum selben Typ']),false,0);
$s->run('INSERT INTO consultation_topics(organization_id,name) VALUES(?,?)',[$org,'KI im Unternehmen']);
$logo=base64_decode(trim(file_get_contents(__DIR__.'/reference_logo.webp.b64')),true);
$photo=base64_decode(trim(file_get_contents(__DIR__.'/reference_portrait.webp.b64')),true);
PortalImages::save($s,'organization_logo',$org,$logo);
PortalImages::save($s,'internal_avatar',$admin,$photo);
PortalImages::save($s,'public_avatar',$admin,$photo);
\SprechstundenManager\Organization::saveBranding($db,$org,['brand_name'=>'netstyle']);
$contact=\SprechstundenManager\Contacts::createOrFind($db,$org,'workflow-contact@example.invalid','CI Kontakt');
file_put_contents('/tmp/sm-r0856-fixture.json',json_encode(['type'=>$t,'published'=>$pid,'unassigned'=>$ind,'admin'=>$admin,'contact'=>$contact,'month'=>$first->format('Y-m'),'date'=>$first->format('Y-m-d')],JSON_THROW_ON_ERROR));
echo "PASS fresh fixture: 11 accounts, 5 independent pages, 3 types and recurring appointments\n";
