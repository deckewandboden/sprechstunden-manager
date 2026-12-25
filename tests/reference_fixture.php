<?php
declare(strict_types=1);
/** Visual acceptance fixture only, NEVER part of the install ZIP. Uses the user's R02 reference assets. */
require dirname(__DIR__).'/app/bootstrap.php';
require dirname(__DIR__).'/app/PortalController.php';
use SprechstundenManager\{Config,PortalStore,PortalAuth,PortalController,PortalImages,ConsultationTypes,ThemeDesigner,ThemeDesign,Organization};
$config=Config::load(dirname(__DIR__).'/private/config.json');
$db=SprechstundenManager\database($config['database']);
if($db->query('SELECT DATABASE()')->fetchColumn()!=='sm_web_test')throw new RuntimeException('CI only');
$org=(int)$db->query('SELECT id FROM organizations LIMIT 1')->fetchColumn();$id=(int)$db->query("SELECT id FROM users WHERE email='webadmin@example.invalid'")->fetchColumn();
$s=new PortalStore($db,$org,['id'=>$id,'organization_id'=>$org,'email'=>'webadmin@example.invalid','roles'=>PortalAuth::roles($db,$id),'session_version'=>PortalAuth::version($db,$id)]);
$zone=new DateTimeZone($s->organization()['timezone']);$first=new DateTimeImmutable('2027-01-11',$zone);
if($first<=new DateTimeImmutable('today',$zone))$first=new DateTimeImmutable('next monday',$zone);
$draft=['title'=>'Offene KI-Sprechstunde','lead'=>'Sie haben Fragen zu KI? Wir nehmen uns Zeit für Sie.','intro'=>'Stellen Sie Ihre Fragen rund um künstliche Intelligenz – von den ersten Schritten über den Einsatz im Unternehmen bis hin zur Automatisierung von Prozessen. Auch Unsicherheiten und Bedenken haben hier ihren Platz.','claim'=>'Kostenlos, unverbindlich und ohne Anmeldung.','privacy'=>'https://www.netstyle.de/datenschutzerklaerung/','imprint'=>'https://www.netstyle.de/impressum/','logo_tint'=>'primary','host_caption'=>'digital.navigator · netstyle','header_phone'=>'+49 2732 59 28 0','header_email'=>'info@netstyle.de','header_site'=>'https://www.netstyle.de/','footer_address'=>'netstyle Informationstechnik GmbH · Am Bühl 2 · 57223 Kreuztal','footer_contact_url'=>'https://example.invalid/kontakt','question_title'=>'Haben Sie bereits eine konkrete Frage?','question_intro'=>'Schicken Sie uns Ihr Anliegen gerne vorab. So können wir in der Sprechstunde direkt auf Ihre Fragen eingehen.','question_label'=>'Was möchten Sie über KI wissen?','join_label'=>'Zur KI-Sprechstunde','sections'=>['appointment','advisors','questions'],'open_settings'=>['enabled'=>'1','host'=>(string)$id,'first'=>$first->format('Y-m-d'),'last'=>$first->modify('+12 weeks')->format('Y-m-d'),'start'=>'11:00','end'=>'12:00','repeat'=>'weekly','format'=>'online','place'=>'','link'=>'https://teams.microsoft.com/l/meetup-join/ci-no-network','exceptions'=>'']];
$theme=array_replace(ThemeDesign::DEFAULT,['primary_color'=>'#014ba4','secondary_color'=>'#041b4a','button_color'=>'#014ba4','light_background'=>'#f5f7fa','light_panel'=>'#ffffff','light_text'=>'#081b35','theme'=>'light','font_family'=>'humanist','font_size'=>'16','heading_size'=>'27','corner_radius'=>'8','button_radius'=>'8','header_layout'=>'split','logo_mode'=>'logo','footer_layout'=>'split']);
$demo=['format'=>\SprechstundenManager\OfferDemo::FORMAT,'name'=>'R02 Visual Reference','duration'=>60,'brand'=>'netstyle','profile'=>['name'=>'Markus Wacker','email'=>'info@netstyle.de','phone'=>'+49 2732 59 28 0','bio'=>''],'landing'=>$draft,'design'=>$theme];
$media=['organization_logo'=>base64_decode(trim(file_get_contents(__DIR__.'/reference_logo.webp.b64')),true),'internal_avatar'=>base64_decode(trim(file_get_contents(__DIR__.'/reference_portrait.webp.b64')),true),'public_avatar'=>base64_decode(trim(file_get_contents(__DIR__.'/reference_portrait.webp.b64')),true)];
$type=\SprechstundenManager\OfferDemo::import($s,json_encode($demo,JSON_THROW_ON_ERROR),$id,'https://teams.microsoft.com/l/meetup-join/ci-no-network',true,true,$media);
file_put_contents('/tmp/sm-reference-type',(string)$type);
echo "R02 reference fixture $type ready\n";
