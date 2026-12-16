<?php
declare(strict_types=1);
namespace SM;
use PDOException;
use Throwable;
ini_set('display_errors','0');
header('Content-Type: text/html; charset=UTF-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: DENY');
header('Referrer-Policy: no-referrer');
header("Content-Security-Policy: default-src 'self'; script-src 'self'; style-src 'self' 'unsafe-inline'; img-src 'self' data:; font-src 'self' data:; connect-src 'self'; frame-ancestors 'none'; base-uri 'none'; form-action 'self'; object-src 'none'");
if(PHP_VERSION_ID<80200){http_response_code(503);echo 'PHP 8.2 oder neuer wird benötigt.';exit;}
foreach(['Core','Install','Users','Schedule','Domain','Graph','View','Pages','PublicPage','Controller'] as $x)require __DIR__.'/../app/'.$x.'.php';
$errors=checkEnvironment();
if($errors){http_response_code(503);echo '<h1>Systemvoraussetzungen</h1><ul>';foreach($errors as $error)echo '<li>'.e($error).'</li>';echo '</ul>';exit;}
startSession();
$route=is_string($_GET['r']??null)?$_GET['r']:'dashboard';
$p=null;$u=null;$publicType=null;$publicConfig=null;
function simpleError(int $status,string $msg): never {http_response_code($status);headHtml('Hinweis');echo '<body><main class="sm-pad"><h1>Hinweis</h1><p>'.e($msg).'</p><a href="'.e(url('dashboard')).'">Zur Startseite</a></main></body></html>';exit;}
try {
    if(!is_file(CONFIG)){
        if(post()){
            checkCsrf($_POST);if($route!=='install'||($_POST['action']??'')!=='install')throw new Denied('Installation erforderlich.');
            install($_POST);flash('Installation erfolgreich. Bitte anmelden.');redirect('login');
        }
        if(!is_file(SETUP_KEY)){$errors[]='Einmaligen Installationsschlüssel mit bin/setup-key.php oder bin/NEW_SETUP_KEY.ps1 erzeugen und privat als storage/setup.key ablegen.';}
        installView($errors);exit;
    }
    if($route==='install')throw new Denied('Einrichtung bereits abgeschlossen.');
    $p=db(getConfig());
    if((string)scalar($p,'SELECT MAX(version) FROM sm_migrations')!==SCHEMA)throw new \RuntimeException('Datenbankschema stimmt nicht überein.');
    if($route==='logo'){
        $s=settings($p);$kind=($_GET['variant']??'')==='dark'?'logo_dark':'logo';$name=$s[$kind]?:$s['logo'];serveImage($name);
    }
    if($route==='public-avatar'){
        $slug=text($_GET,'slug',120);$id=typeBySlug($p,$slug);$cfg=publishedPage($p,$id);if(!in_array('advisor',$cfg['modules'],true))throw new Denied('Kein öffentliches Bild.');
        $up=nextSession($p,$id);$t=one($p,'SELECT advisor_id FROM sm_types WHERE id=?',[$id]);$pr=publicProfile($p,(int)($up['advisor_id']??$t['advisor_id']));serveImage($pr['avatar']);
    }
    if($route==='session-ics'){if(post())throw new Denied('Ungültige Anfrage.');$slug=text($_GET,'slug',120);$id=typeBySlug($p,$slug);sessionIcs($p,$id,publishedPage($p,$id),$slug);}
    if($route==='landing'){
        $slug=text($_GET,'slug',120);$publicType=typeBySlug($p,$slug);$publicConfig=publishedPage($p,$publicType);
        if(post()){$msg=publicSubmit($p,$publicType,text($_POST,'action',50),$_POST);flash($msg);redirect('landing',['slug'=>$slug]);}
        landingRender($p,$publicType,$publicConfig,false,takeFlash());exit;
    }
    if($route==='login'){
        if(post()){checkCsrf($_POST);if(login($p,$_POST)){redirect('dashboard');}flash('Anmeldung fehlgeschlagen.');redirect('login');}
        if(current($p))redirect('dashboard');
        loginShell('Anmelden',formStart('login','login').field('email','E-Mail-Adresse','','email',true,'autocomplete="username"').field('password','Passwort','','password',true,'autocomplete="current-password"').formEnd('Anmelden'),settings($p),takeFlash());exit;
    }
    $u=current($p);
    if(!$u){if(post())throw new Denied('Bitte anmelden.');redirect('login');}
    if($route==='graph-callback'){if(post())throw new Denied('Ungültiger Microsoft-Rückruf.');graphCallback($p,$u,$_GET);flash('Microsoft-Konto verbunden. Bitte Verbindung testen.');redirect('profile');}
    if($route==='logout'){if(!post())throw new Denied('Abmeldung muss bestätigt werden.');checkCsrf($_POST);logout();redirect('login');}
    if($route==='profile-image'){$id=integer($_GET,'id');own($u,$id);serveImage(userById($p,$id)['profile_image']);}
    if($route==='admin-avatar'){needAdmin($u);serveImage(userById($p,integer($_GET,'id'))['avatar_image']);}
    if($route==='csv'){if(post())throw new Denied('Ungültige Anfrage.');csv($p,$u);}
    if($route==='landing-preview'){needAdmin($u);needModule($p,'landing');$id=integer($_GET,'id');landingRender($p,$id,landingConfig($p,$id),true);exit;}
    if(post()){
        $params=action($p,$u,$route,$_POST);
        flash('Änderung gespeichert.');redirect($route,$params);
    }
    shell($p,$u,$route,pageFor($p,$u,$route));
}catch(InputError|Denied $ex){
    $status=$ex instanceof Denied?403:400;http_response_code($status);
    if(!is_file(CONFIG)&&$route==='install'){installView(checkEnvironment(),$ex->getMessage());exit;}
    if($route==='login'&&$p instanceof \PDO){loginShell('Anmelden',formStart('login','login').field('email','E-Mail-Adresse','','email').field('password','Passwort','','password').formEnd('Anmelden'),settings($p),'Anmeldung fehlgeschlagen oder vorübergehend gesperrt.');exit;}
    if($publicType!==null&&$publicConfig&&$p instanceof \PDO&&post()){flash($ex->getMessage());redirect('landing',['slug'=>$slug]);}
    if($u&&post()&&$p instanceof \PDO){flash($ex->getMessage());redirect($route);}
    simpleError($status,$ex->getMessage());
}catch(PDOException $ex){
    // SQL errors may contain private data or connection strings. Do not send or log verbatim.
    error_log('SM database error ['.preg_replace('/[^a-zA-Z0-9]/','',(string)$ex->getCode()).'] route='.preg_replace('/[^a-z-]/','',$route));
    $msg=$ex->getCode()==='23000'?'Vorgang nicht möglich: doppelte oder noch verknüpfte Daten.':'Datenbankfehler. Bitte Konfiguration und Systemstatus prüfen.';
    if(!is_file(CONFIG)&&$route==='install'){http_response_code(400);installView(checkEnvironment(),$msg);exit;}
    if($u&&post()){flash($msg);redirect($route);}
    simpleError(500,$msg);
}catch(Throwable $ex){
    error_log('SM internal error: '.get_class($ex).' route='.preg_replace('/[^a-z-]/','',$route));
    simpleError(500,'Interner Fehler. Bitte Systemkonfiguration prüfen.');
}
