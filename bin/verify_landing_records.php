<?php
declare(strict_types=1);
// Only on a separate test installation. Transaction rolled back; AUTO_INCREMENT may advance.
if(PHP_SAPI!=='cli'||!in_array('--test-database-confirmed',$argv,true))exit(1);
require dirname(__DIR__).'/app/bootstrap.php';
require dirname(__DIR__).'/app/PortalController.php';
use SprechstundenManager\{Config,PortalStore,PortalAuth,ConsultationTypes,PortalDenied};
$db=null;
try{
    $path=dirname(__DIR__).'/private/config.json';$cfg=Config::load($path);
    $db=\SprechstundenManager\database($cfg['database']);
    $org=(int)$db->query('SELECT id FROM organizations LIMIT 1')->fetchColumn();
    $q=$db->prepare("SELECT u.id,u.email FROM users u WHERE u.organization_id=? AND u.active=1 AND EXISTS(SELECT 1 FROM user_roles ur JOIN roles r ON r.id=ur.role_id WHERE ur.user_id=u.id AND r.code='administrator') LIMIT 1");$q->execute([$org]);$admin=$q->fetch();
    if(!$admin)throw new RuntimeException('Admin fehlt.');
    $admin['roles']=PortalAuth::roles($db,(int)$admin['id']);$admin['organization_id']=$org;
    $s=new PortalStore($db,$org,$admin);
    if(!$s->enabled('consultations'))throw new RuntimeException('Sprechstundenmodul inaktiv.');
    $db->beginTransaction();$s->one('SELECT id FROM organizations WHERE id=? FOR UPDATE',[$org]);
    $tag=bin2hex(random_bytes(5));
    $a=ConsultationTypes::create($db,$org,'Prüfung A '.$tag,30);
    $b=ConsultationTypes::create($db,$org,'Prüfung B '.$tag,60);
    $draft=['title'=>'Prüfung A','intro'=>'Testdaten','privacy'=>'https://example.invalid/privacy','imprint'=>'https://example.invalid/imprint','sections'=>['questions']];
    $independent=$s->saveLandingLocked(0,['title'=>'Eigenständiger Entwurf','intro'=>'','privacy'=>'','imprint'=>''],false,0);
    if($s->landingType($independent)!==0||$s->landingRecord($independent)['type_id']!==null)throw new RuntimeException('Entwurf ohne Typ nicht möglich.');
    $s->saveLandingLocked(0,$draft,true,$independent);
    $s->publicPageId=$independent;
    if($s->landingType($independent,true)!==0||$s->publicLanding(0)['title']!=='Prüfung A')throw new RuntimeException('Typunabhängige Veröffentlichung fehlgeschlagen.');
    $s->publicPageId=0;
    $s->saveLandingLocked($a,$draft,false,$independent);
    if($s->landingType($independent)!==$a)throw new RuntimeException('Nachträgliche Zuordnung fehlgeschlagen.');
    echo "OK unabhängiger Entwurf, Veröffentlichung ohne Typ und nachträgliche optionale Zuordnung\n";
    $one=$s->saveLandingLocked($a,$draft,true,0);
    $two=$s->saveLandingLocked($a,array_replace($draft,['title'=>'Prüfung B']),false,0);
    if($one===$two||$s->landingType($one,true)!==$a||$s->landingType($two)!==$a)throw new RuntimeException('Unabhängige IDs fehlgeschlagen.');
    echo "OK zwei Landingpages zum gleichen Typ\n";
    $s->publicPageId=$two;
    try{$s->publicLanding($a);throw new RuntimeException('Entwurf öffentlich.');}catch(PortalDenied){}
    echo "OK Entwurf nicht öffentlich\n";
    $s->saveLandingLocked($b,array_replace($draft,['title'=>'Entwurf geändert']),false,$one);
    if($s->landingType($one)!==$b||$s->landingType($one,true)!==$a)throw new RuntimeException('Veröffentlichten Typ überschrieben.');
    $s->publicPageId=$one;
    if($s->publicLanding($a)['title']!=='Prüfung A')throw new RuntimeException('Snapshot überschrieben.');
    echo "OK Typwechsel und Inhalt bleiben bis zur Veröffentlichung Entwurf\n";
    $s->saveLandingLocked($b,array_replace($draft,['title'=>'Neu veröffentlicht']),true,$one);
    if($s->landingType($one,true)!==$b||$s->publicLanding($b)['title']!=='Neu veröffentlicht')throw new RuntimeException('Veröffentlichung fehlgeschlagen.');
    if(count($s->rows('SELECT id FROM landing_page_versions WHERE page_id=?',[$one]))!==2)throw new RuntimeException('Versionierung fehlgeschlagen.');
    if(json_decode($s->landingRecord($two)['draft_json'],true)['title']!=='Prüfung B')throw new RuntimeException('Zweite Seite überschrieben.');
    echo "OK erneute Veröffentlichung, Versionshistorie, unabhängiger zweiter Entwurf\n";
    $db->rollBack();echo "PASS (Transaktion zurückgesetzt; IDs können übersprungen werden).\n";
}catch(Throwable $e){if($db&&$db->inTransaction())$db->rollBack();fwrite(STDERR,"FAIL: ".get_class($e)." in ".basename($e->getFile()).":".$e->getLine()."\n");exit(1);}
