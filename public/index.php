<?php
declare(strict_types=1);
use SprechstundenManager\{Config,Security,PortalAuth,PortalStore,PortalController,PortalView,PortalDenied,WebInstall,PortalImages,GraphAvailability,ReminderConsent,CalendarWorkspace,DeliveryQueue,AccountSecurity,AccountSecurityView,PasswordRecovery,Reporting,ConfigurationTransfer,ThemeDesigner,ThemeDesign,ThemeFonts,GraphSetup,OpenConsultation,CalendarInvitation,ContactInput,MessageOutbox,GroupRegistration,IndividualBooking};
require dirname(__DIR__).'/app/bootstrap.php';
require dirname(__DIR__).'/app/PortalController.php';
require dirname(__DIR__).'/app/WebInstall.php';
header('Content-Type: text/html; charset=UTF-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: DENY');
header('Referrer-Policy: no-referrer');
header('Permissions-Policy: camera=(), microphone=(), geolocation=()');
$styleNonce=base64_encode(random_bytes(24));PortalView::styleNonce($styleNonce);
header("Content-Security-Policy: default-src 'self'; script-src 'self'; style-src 'self' 'nonce-$styleNonce'; img-src 'self'; object-src 'none'; base-uri 'none'; frame-ancestors 'none'; form-action 'self'");
ini_set('display_errors','0');
$localTest=PHP_SAPI==='cli-server'&&getenv('SM_TEST_HTTP')==='1'&&in_array($_SERVER['REMOTE_ADDR']??'',['127.0.0.1','::1'],true);
$tls=!empty($_SERVER['HTTPS'])&&strtolower((string)$_SERVER['HTTPS'])!=='off';
if(!$tls&&!$localTest){http_response_code(403);echo PortalView::shell('HTTPS erforderlich','Bitte öffnen Sie die Installation über HTTPS.');exit;}
if($tls)header('Strict-Transport-Security: max-age=31536000');
if(\SprechstundenManager\requirements()){http_response_code(503);echo PortalView::shell('Systemvoraussetzungen fehlen','PHP 8.2 und die erforderlichen PHP-Erweiterungen prüfen.');exit;}
session_name('sm_'.substr(hash('sha256',__DIR__),0,20));Security::start(!$localTest);
$private=dirname(__DIR__).'/private';$configPath=$private.'/config.json';
$post=$_SERVER['REQUEST_METHOD']==='POST';
$input=static function(array $a,string $k):string{if(!is_string($a[$k]??''))throw new \InvalidArgumentException('Ungültige Eingabe.');return $a[$k]??'';};
$redirect=static function(string $dest):never{header('Location: '.$dest,true,303);exit;};
$s=null;
$login=static function(string $msg='')use(&$s):string{return PortalView::auth('Anmelden',PortalView::authForm('login','<label>E-Mail<input type="email" name="email" autocomplete="username" required></label>'.AccountSecurityView::password('password','Passwort'),'Anmelden').'<p class="auth-forgot"><a href="?recover=1">Passwort vergessen?</a></p>',$s,$msg,'Mit Ihrem SprechstundenManager-Konto fortfahren.');};

/** Error paths retain the published public theme and a direct, validated return link.
 *  Never expose a draft, private provider data or a submitted URL; fall back if DB/design is unavailable. */
$failure=static function(string $title,string $message)use(&$s):string {
    if(!headers_sent()){header('Content-Type: text/html; charset=UTF-8');header_remove('Content-Disposition');}
    $back='./';$design=null;$legal=[];
    if($s){
        try{
            $publicActions=['public_book','public_question','public_subscribe','group_request'];
            $raw=($_SERVER['REQUEST_METHOD']==='POST'&&in_array($_POST['action']??null,$publicActions,true))?($_POST['type']??null):($_SERVER['REQUEST_METHOD']!=='POST'?($_GET['public']??null):null);
            if(is_string($raw)){
                $id=PortalStore::positive($raw);$s->publicPageId=$id;$d=$s->publicLanding($s->landingType($id,true));
                $design=ThemeDesigner::effective($d,ThemeDesigner::global($s));
                $legal=['privacy'=>PortalStore::legalUrl($d['privacy']),'imprint'=>PortalStore::legalUrl($d['imprint'])];$back='?public='.$id;
            }
        }catch(\Throwable){$back='./';$design=null;$legal=[];}
    }
    $body='<p>'.PortalView::e($message).'</p><p><a class="button" href="'.PortalView::e($back).'">Zurück</a></p>';
    if($s)try{return PortalView::shell($title,$body,$s,[],'','',false,$design,$legal,$back);}catch(\Throwable){}
    return PortalView::shell($title,$body);
};
try {
    if(!in_array($_SERVER['REQUEST_METHOD'],['GET','HEAD','POST'],true)){http_response_code(405);header('Allow: GET, HEAD, POST');exit;}
    if($post&&!Security::verifyCsrf($input($_POST,'csrf')))throw new PortalDenied('Sicherheitsprüfung fehlgeschlagen. Seite neu laden.');
    if(!is_file($configPath)){
        if(!is_file($private.'/setup.key')){http_response_code(503);echo PortalView::shell('Einrichtung ausstehend','Der Betreiber muss zuerst den privaten Installationsschlüssel bereitstellen.');exit;}
        if(!$post){echo WebInstall::form();exit;}
        if($input($_POST,'action')!=='install')throw new PortalDenied('Installation erforderlich.');
        WebInstall::install($private,$_POST);$redirect('./');
    }
    $config=Config::load($configPath);$db=\SprechstundenManager\database($config['database']);
    require_once dirname(__DIR__).'/app/Migrator.php';
    $pendingMigrations=\SprechstundenManager\Migrator::pending($db);
    if(!$pendingMigrations)PortalImages::upgrade($db);
    $orgs=$db->query('SELECT id FROM organizations LIMIT 2')->fetchAll();
    if(count($orgs)!==1)throw new \RuntimeException('Expected exactly one organization');
    $org=(int)$orgs[0]['id'];$user=PortalAuth::user($db);
    if($user&&in_array('administrator',$user['roles'],true)&&($config['security']['require_admin_mfa']??false)===true){
        $user['mfa_required_policy']=true;$user['mfa_setup_required']=!AccountSecurity::enabled($db,(int)$user['id']);
    }
    // Security::user clears anonymous sessions; preserve CSRF for subsequent anonymous form submissions.
    $graph=GraphAvailability::forPortal($config);
    $s=new PortalStore($db,$org,$user,$graph,$configPath);$controller=new PortalController($s,$configPath);
    $action=$post?$input($_POST,'action'):'';
    // When the operator requires admin MFA, password-only admins may only enroll, change their password, or log out.
    if(!empty($user['mfa_setup_required'])){
        if(!$post&&(!$_GET||(count($_GET)===1&&($_GET['page']??null)==='dashboard')))$redirect('?page=account');
        $accountGet=!$post&&($_GET['page']??null)==='account'&&(count($_GET)===1||(count($_GET)===2&&($_GET['section']??null)==='profile'));
        $accountPost=$post&&in_array($action,['mfa_begin','mfa_enable','mfa_cancel','password','logout'],true);
        $logoGet=!$post&&count($_GET)===2&&in_array($_GET['image']??null,['organization_logo','organization_logo_dark'],true)&&($_GET['owner']??null)===(string)$org;
        $fontGet=!$post&&count($_GET)===1&&in_array($_GET['font']??null,['400','700'],true);
        if(!$accountGet&&!$accountPost&&!$logoGet&&!$fontGet)throw new PortalDenied('Administrator: Mehrfaktor-Anmeldung zuerst einrichten.');
    }
    if(!$post&&isset($_GET['font'])){
        if(count($_GET)!==1)throw new PortalDenied('Schrift nicht verfügbar.');
        $font=ThemeFonts::read($s,ThemeFonts::weight($input($_GET,'font')));
        if(!$font){http_response_code(404);exit;}
        if(strlen($font['font_data'])!==(int)$font['byte_count']||!hash_equals($font['sha256'],hash('sha256',$font['font_data'])))throw new \RuntimeException('Font integrity failure');
        header('Content-Type: font/woff2');header('Content-Length: '.strlen($font['font_data']));echo $font['font_data'];exit;
    }
    if(!$post&&isset($_GET['image'])){
        $image=PortalImages::read($s,$input($_GET,'image'),PortalStore::positive($input($_GET,'owner')));
        if(!$image){http_response_code(404);exit;}
        header('Content-Type: '.$image['mime']);header('Content-Length: '.strlen($image['bytes']));echo $image['bytes'];exit;
    }
    if(!$pendingMigrations&&$post&&in_array($action,['image_upload','image_remove'],true)){
        $kind=$input($_POST,'kind');$owner=PortalStore::positive($input($_POST,'owner'));
        PortalImages::permitted($s,$kind,$owner);
        $expected=$input($_POST,'image_revision');
        try{
        if($action==='image_upload'){
                $file=$_FILES['image']??null;
                if(!is_array($file)||($file['error']??null)!==UPLOAD_ERR_OK||!is_int($file['size']??null)||$file['size']>PortalImages::uploadLimit()||!is_string($file['tmp_name']??null)||!is_uploaded_file($file['tmp_name']))throw new \InvalidArgumentException('Ungültiger Bild-Upload.');
                $data=file_get_contents($file['tmp_name']);if($data===false)throw new \InvalidArgumentException('Bild nicht lesbar.');
                PortalImages::save($s,$kind,$owner,$data,$expected);
            }else PortalImages::remove($s,$kind,$owner,$expected);
        }catch(\InvalidArgumentException $e){
            $return=$input($_POST,'return_page');
            [$page,$filters]=match(true){
                in_array($kind,['organization_logo','organization_logo_dark'],true)=>['organization',[]],
                $return==='users'&&$s->role('administrator')=>['users',['edit'=>(string)$owner]],
                $return==='account'&&$owner===$s->actor()=>['account',['section'=>'profile']],
                $controller->allowed('profiles')=>['profiles',['advisor'=>(string)$owner]],
                default=>['account',['section'=>'profile']]
            };
            http_response_code($e instanceof \SprechstundenManager\StalePortalImage?409:422);
            echo $controller->page($page,$e->getMessage(),true,$filters);exit;
        }
        $_SESSION['notice']='Bild aktualisiert.';$return=$input($_POST,'return_page');
        $redirect(in_array($kind,['organization_logo','organization_logo_dark'],true)?'?page=organization#firm-logos':($return==='users'&&$s->role('administrator')?'?page=users&edit='.$owner.'#user-images':($return==='account'&&$owner===$s->actor()?'?page=account&section=profile':($s->enabled('consultations')?'?page=profiles&advisor='.$owner.'#profile-edit':'?page=account&section=profile'))));
    }

    if($post&&$action==='login'){
        if(!PortalAuth::login($db,$input($_POST,'email'),$input($_POST,'password'),$_SERVER['REMOTE_ADDR']??'')){http_response_code(401);echo $login('Anmeldung fehlgeschlagen.');exit;}
        $redirect(PortalAuth::pending($db)?'?mfa=1':'?page=dashboard');
    }
    if($post&&$action==='logout'){PortalAuth::logout();$redirect('./');}
    if(!$post&&isset($_GET['mfa'])){
        if(!PortalAuth::pending($db)){http_response_code(401);echo $login('Bitte erneut anmelden.');exit;}
        echo AccountSecurityView::challenge($s);exit;
    }
    if($post&&$action==='mfa_login'){
        if(!PortalAuth::challenge($db,$input($_POST,'second'),$_SERVER['REMOTE_ADDR']??'')){
            http_response_code(401);echo PortalAuth::pending($db)?AccountSecurityView::challenge($s,'Code ungültig oder bereits verwendet.'):$login('Bitte erneut anmelden.');exit;
        }
        $redirect('?page=dashboard');
    }
    if(!$post&&isset($_GET['recover'])){
        if($user)throw new PortalDenied('Bitte zuerst abmelden.');
        echo AccountSecurityView::recover($s);exit;
    }
    if($post&&$action==='password_request'){
        if($user||$pendingMigrations)throw new PortalDenied('Funktion derzeit nicht verfügbar.');
        if(!PortalAuth::rate($db,'reset-mail-ip:'.($_SERVER['REMOTE_ADDR']??''),5,900))throw new PortalDenied('Bitte später erneut versuchen.');
        $email=$input($_POST,'email');
        if(PortalAuth::rate($db,'reset-mail-account:'.hash('sha256',strtolower(trim($email))),3,1800))
            (new PasswordRecovery(new PortalStore($db,$org,null,$graph,$configPath)))->requestEmail($email);
        echo AccountSecurityView::recover($s,'Wenn ein aktives Konto vorhanden ist, wird der Wiederherstellungslink zum Versand vorgemerkt.');exit;
    }
    if($post&&$action==='password_recover'){
        if($user)throw new PortalDenied('Bitte zuerst abmelden.');
        if(!PortalAuth::rate($db,'reset-ip:'.($_SERVER['REMOTE_ADDR']??''),15,900))throw new PortalDenied('Bitte später erneut versuchen.');
        if($input($_POST,'new')!==$input($_POST,'confirm'))throw new \InvalidArgumentException('Passwörter stimmen nicht überein.');
        (new PasswordRecovery(new PortalStore($db,$org)))->reset($input($_POST,'reset_token'),$input($_POST,'new'));
        PortalAuth::logout();$redirect('./');
    }

    // Update gate: existing database and accounts are preserved. No automatic DDL on ordinary requests.
    if($pendingMigrations){
        if(!$user){if(!$post&&!isset($_GET['public'])&&!isset($_GET['preview'])&&!isset($_GET['open_calendar'])){echo $login();exit;}http_response_code(503);echo $failure('Update ausstehend','Die Anwendung wird aktualisiert. Bitte später erneut versuchen.');exit;}
        // Account enrollment is permitted under the normal MFA restriction; all ordinary mutations wait.
        $accountFlow=!empty($user['mfa_setup_required'])&&((!$post&&($_GET['page']??'')==='account')||($post&&in_array($action,['mfa_begin','mfa_enable','mfa_cancel','password'],true)));
        if(!$accountFlow){
            $s->requireRole('administrator');
            if($post){
                if($action!=='update_database'||$input($_POST,'backup')!=='1')throw new PortalDenied('Vor der Datenbankmigration eine vollständige Sicherung bestätigen.');
                require_once dirname(__DIR__).'/app/Migrator.php';
                \SprechstundenManager\Migrator::apply($db,true);
                PortalImages::upgrade($db);
                $_SESSION['notice']='Datenbankupdate R08.74 abgeschlossen.';$redirect('?page=dashboard');
            }
            echo PortalView::shell('Datenbankupdate R08.74',PortalView::panel('Update durchführen','<p>Ausstehende Migrationen: '.count($pendingMigrations).'. Bestehende Konten, Landingpages, Termine, Konfiguration und Historie werden übernommen. Führen Sie das Update ausschließlich nach geprüfter vollständiger Sicherung und ohne parallele Nutzung durch.</p>'.PortalView::form('update_database','<label class="check"><input type="checkbox" name="backup" value="1" required> Vollständige Datei- und Datenbanksicherung vorhanden; Testinstallation vorbereitet.</label>','Datenbank aktualisieren')),$s,[]);exit;
        }
    }
    if(!$post&&isset($_GET['preview_frame'])){
        $controller->guard('landing');if(count($_GET)!==2)throw new PortalDenied('Ungültige Vorschau.');
        $id=PortalStore::positive($input($_GET,'preview_frame'));$variant=$input($_GET,'variant');
        if(!in_array($variant,['draft','live'],true))throw new PortalDenied('Ungültige Vorschau.');
        $html=$controller->publicPage($id,true,'',false,$variant);
        header('X-Frame-Options: SAMEORIGIN');
        header("Content-Security-Policy: default-src 'self'; script-src 'none'; style-src 'self' 'nonce-$styleNonce'; img-src 'self'; object-src 'none'; base-uri 'none'; frame-ancestors 'self'; form-action 'none'");
        echo $html;exit;
    }
    if(!$post&&isset($_GET['design_preview'])){
        $s->requireRole('administrator');if(count($_GET)!==1)throw new PortalDenied('Ungültige Vorschau.');
        $raw=$input($_GET,'design_preview');$type=$raw==='0'?0:PortalStore::positive($raw);
        $html=$controller->publicPage($type,true,'',true);
        header('X-Frame-Options: SAMEORIGIN');
        header("Content-Security-Policy: default-src 'self'; script-src 'none'; style-src 'self' 'nonce-$styleNonce'; img-src 'self'; object-src 'none'; base-uri 'none'; frame-ancestors 'self'; form-action 'none'");
        echo $html;exit;
    }
    if(!$post&&isset($_GET['open_calendar'])){
        $pageId=PortalStore::positive($input($_GET,'open_calendar'));$s->publicPageId=$pageId;$type=$s->landingType($pageId,true);$d=$s->publicSection($type,'appointment');
        $event=OpenConsultation::event($s,$d);if(!$event)throw new PortalDenied('Kein bevorstehender Termin.');
        // Keep legacy bare calendar links valid. New links refer to one exact time slot.
        if(isset($_GET['appointment_stamp'])&&$input($_GET,'appointment_stamp')!==OpenConsultation::calendarStamp($d,$event)){
            http_response_code(409);
            echo $failure('Termin geändert','Dieser Termin wurde verschoben oder ist nicht mehr verfügbar. Bitte öffnen Sie die Landingpage erneut und prüfen Sie den aktuellen Termin.');
            exit;
        }
        $uid=hash('sha256',$s->org.':open:'.($d['open']['occurrence_id']??($type.':'.$event['start']->getTimestamp())));
        header('Content-Type: text/calendar; charset=UTF-8');header('Content-Disposition: attachment; filename="sprechstunde.ics"');
        echo CalendarInvitation::ics($uid,(int)($d['open']['calendar_sequence']??0),$d['title'],$event['start'],$event['end']);exit;
    }
    if((!$post&&isset($_GET['booking']))||($post&&in_array($action,['booking_confirm','booking_manage','booking_move','booking_cancel'],true))){
        $manager=new IndividualBooking(new PortalStore($db,$org,null,$graph,$configPath));
        if(!$post){echo $manager->screen($input($_GET,'booking'));exit;}
        if(!PortalAuth::rate($db,'booking-link:'.($_SERVER['REMOTE_ADDR']??''),30,3600))throw new PortalDenied('Zu viele Anfragen. Bitte später erneut versuchen.');
        $token=$input($_POST,'token');
        $notice='';
        try{
            if($action==='booking_confirm'){
                $token=$manager->confirm($token);$notice='Ihr Beratungstermin wurde gebucht.';
            }elseif($action==='booking_cancel'){
                $manager->cancel($token,$input($_POST,'booking_revision'));$notice='Ihr Termin wurde abgesagt.';
            }elseif($action==='booking_move'){
                $target=PortalStore::positive($input($_POST,'slot'));
                $manager->move($token,$target,$input($_POST,'booking_revision'),$input($_POST,'destination_'.$target));
                $notice='Ihr Termin wurde umgebucht.';
            }
        }catch(\InvalidArgumentException $e){
            http_response_code(422);
            echo $action==='booking_confirm'
                ?$manager->screen('confirm','',$e->getMessage().' Die Buchung wurde nicht bestätigt. Bitte verwenden Sie für einen erneuten Versuch den Link aus Ihrer E-Mail.',true)
                :$manager->screen('manage',$token,$e->getMessage(),true);
            exit;
        }
        echo $manager->screen('manage',$token,$notice);
        exit;
    }
    if((!$post&&isset($_GET['group']))||($post&&in_array($action,['group_request','group_confirm','group_manage','group_cancel','group_move'],true))){
        $public=new PortalStore($db,$org,null,$graph,$configPath);$groups=new GroupRegistration($public);
        if(!$post){echo $groups->screen($input($_GET,'group'));exit;}
        if(!PortalAuth::rate($db,'group:'.($_SERVER['REMOTE_ADDR']??''),30,3600))throw new PortalDenied('Zu viele Anfragen. Bitte später erneut versuchen.');
        if($action==='group_request'){
            if($input($_POST,'privacy')!=='1')throw new \InvalidArgumentException('Bitte Datenschutzhinweise bestätigen.');
            $page=PortalStore::positive($input($_POST,'type'));$groups->request($page,PortalStore::positive($input($_POST,'occurrence')),$input($_POST,'email'),$input($_POST,'name'),$input($_POST,'group_revision'));
            $_SESSION['public_notice']='Wenn eine neue Anmeldung möglich ist, erhalten Sie einen Bestätigungslink per E-Mail.';$redirect('?public='.$page);
        }
        $token=$input($_POST,'token');
        if($action==='group_confirm'){
            try{$manage=$groups->confirm($token);}
            catch(\InvalidArgumentException $e){
                http_response_code(422);
                echo $groups->screen('confirm','',$e->getMessage().' Die Anmeldung wurde nicht bestätigt. Bitte verwenden Sie für einen erneuten Versuch den Link aus Ihrer E-Mail.',true);
                exit;
            }
            echo $groups->screen('manage',$manage,'E-Mail-Adresse bestätigt.');
        }
        elseif($action==='group_cancel'){try{$groups->cancel($token,$input($_POST,'group_source'));echo $groups->screen('manage',$token,'Anmeldung abgesagt.');}catch(\InvalidArgumentException $e){http_response_code(422);echo $groups->screen('manage',$token,$e->getMessage(),true);}}
        elseif($action==='group_move'){try{$target=PortalStore::positive($input($_POST,'occurrence'));$manage=$groups->move($token,$target,$input($_POST,'group_target_'.$target),$input($_POST,'group_source'));echo $groups->screen('manage',$manage,'Umbuchung bestätigt.');}catch(PortalDenied|\InvalidArgumentException $e){http_response_code(422);echo $groups->screen('manage',$token,$e->getMessage(),true);}}
        else echo $groups->screen('manage',$token);
        exit;
    }
    if(!$post&&isset($_GET['consent'])){echo $controller->consentPage($input($_GET,'consent'));exit;}
    if($post&&in_array($action,['consent_confirm','consent_revoke'],true)){
        if(!PortalAuth::rate($db,'consent:'.($_SERVER['REMOTE_ADDR']??''),20,3600))throw new PortalDenied('Zu viele Anfragen. Bitte später erneut versuchen.');
        $consent=new ReminderConsent(new PortalStore($db,$org,null,$graph,$configPath));
        if($action==='consent_confirm'){
            $revoke=$consent->confirm($input($_POST,'token'));
            // Only the holder of a valid one-use token receives the withdrawal link. Fragment avoids server logs.
            $h='<p class="notice">Einwilligung bestätigt.</p><p>Bewahren Sie diesen persönlichen Widerrufslink auf:</p><a href="?consent=revoke#'.PortalView::e($revoke).'">Einwilligung widerrufen</a>';
            echo PortalView::shell('Einwilligung bestätigt',PortalView::panel('Bestätigung',$h),$s);
        }else{$consent->revoke($input($_POST,'token'));echo $controller->consentPage('revoke','Einwilligung widerrufen.');}
        exit;
    }
    if($post&&in_array($action,['public_book','public_question','public_subscribe'],true)){
        if(!PortalAuth::rate($db,'public:'.($_SERVER['REMOTE_ADDR']??''),20,3600))throw new PortalDenied('Zu viele Anfragen. Bitte später erneut versuchen.');
        if($input($_POST,'privacy')!=='1')throw new \InvalidArgumentException('Bitte Datenschutzhinweise bestätigen.');
        $pageId=PortalStore::positive($input($_POST,'type'));$public=new PortalStore($db,$org,null,$graph,$configPath);$public->publicPageId=$pageId;$type=$public->landingType($pageId,true);
        $submitted=$input($_POST,'offer_type');$default=(int)$public->landingRecord($pageId)['published_type_id'];
        if(!$type||($submitted!==''?PortalStore::positive($submitted)!==$type:$default!==$type))throw new PortalDenied('Der zugeordnete Termin hat sich geändert. Bitte die Landingpage neu laden.');
        if($action==='public_book'){
            $slot=PortalStore::positive($input($_POST,'slot'));
            (new IndividualBooking($public))->request($pageId,$type,$slot,$input($_POST,'email'),$input($_POST,'name'),$input($_POST,'offer_revision_'.$slot));
        }
        elseif($action==='public_question'){
            $name=$input($_POST,'name');$body=$input($_POST,'body');$company=$first=$last='';
            if(isset($_POST['first_name'])||isset($_POST['last_name'])){
                $first=ContactInput::name($input($_POST,'first_name'));$last=ContactInput::name($input($_POST,'last_name'));
                // HTML forms submit CRLF for a single newline in a textarea.
                $body=str_replace(["\r\n","\r"],"\n",$body);
                if(mb_strlen($first)>80||mb_strlen($last)>80||mb_strlen($body)>2000)throw new \InvalidArgumentException('Eingaben zu lang.');
                $name=$first.' '.$last;$company=PortalStore::text($input($_POST,'company'),160,false);
                $body=ContactInput::body($body);if($company!=='')$body="Unternehmen: ".$company."\n\n".$body;
            }
            $public->intake($type,$input($_POST,'email'),$name,$input($_POST,'subject'),$body,in_array($input($_POST,'topic'),['','0'],true)?null:PortalStore::positive($input($_POST,'topic')),$company,$first,$last,$input($_POST,'notice_revision'));
        }
        else {
            if($input($_POST,'consent')!=='1')throw new \InvalidArgumentException('Einwilligung fehlt.');
            (new ReminderConsent($public))->request($type,$input($_POST,'email'),$input($_POST,'name'),$input($_POST,'notice_revision'));
            // Token is not disclosed or sent in staging.
        }
        $_SESSION['public_notice']=$action==='public_book'?'Wenn der Termin noch verfügbar ist, erhalten Sie einen Bestätigungslink per E-Mail. Erst danach wird verbindlich gebucht.':($action==='public_question'?'Ihre Frage wurde gespeichert.':((new MessageOutbox($public))->configured()?'Anfrage gespeichert. Wenn erforderlich, wurde eine Bestätigungsmail zum Versand vorgemerkt.':'Anfrage gespeichert. Es wurde keine Bestätigungsmail versendet.'));
        $redirect('?public='.$pageId);
    }
    if(!$post&&isset($_GET['public'])){$notice=$_SESSION['public_notice']??'';unset($_SESSION['public_notice']);echo $controller->publicPage(PortalStore::positive($input($_GET,'public')),false,$notice);exit;}
    if(!$user||(int)$user['organization_id']!==$org){
        if($post||isset($_GET['export'])||isset($_GET['preview'])||isset($_GET['page'])||isset($_GET['mail_preview'])||isset($_GET['mail_ics'])||isset($_GET['calendar_export'])||isset($_GET['question_detail'])||isset($_GET['reset_user'])){http_response_code(401);echo $login($post?'Bitte erneut anmelden.':'');}
        else{if(PortalAuth::pending($db))$redirect('?mfa=1');echo $login();}exit;
    }
    if((!$post&&isset($_GET['portal_examples']))||($post&&$action==='portal_examples_seed')){
        $examples=new \SprechstundenManager\PortalExamples($s);
        if($post){
            if($input($_POST,'confirm')!=='1')throw new PortalDenied('Demodaten bitte bestätigen.');
            $examples->apply($input($_POST,'repair_topics')==='1');$redirect('?portal_examples=1');
        }
        echo PortalView::shell('Demodaten',$examples->page(),$s,$controller->nav());exit;
    }
    if((!$post&&isset($_GET['acceptance_setup']))||($post&&$action==='acceptance_seed')){
        // Only the designated IONOS staging domain; not a normal menu or production installation.
        if(strtolower($_SERVER['HTTP_HOST']??'')!=='sprechstunde.decke-wand-boden.de'&&!$localTest)throw new PortalDenied('Abnahmedaten nur in der Testinstallation.');
        require_once dirname(__DIR__).'/app/AcceptanceSeed.php';
        $seed=new \SprechstundenManager\AcceptanceSeed($s,$private.'/acceptance-0846');
        if($post){if($input($_POST,'confirm')!=='1')throw new PortalDenied('Abnahmedaten bestätigen.');$seed->apply();$_SESSION['notice']='Abnahmedaten stehen zur Verfügung.';$redirect('?page=sessions&month=2027-01');}
        echo PortalView::shell('Abnahmedaten',$seed->page(),$s,$controller->nav());exit;
    }
    if($post&&$action==='portal_design_save'&&$input($_POST,'operation')==='export'){
        $controller->guard('portal_design');
        $document=(new \SprechstundenManager\PortalDesignWorkspace($s))->exportProfile($_POST);
        header('Content-Type: application/json; charset=UTF-8');
        header('Content-Disposition: attachment; filename="netstyle-farbprofil.json"');
        echo json_encode($document,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE|JSON_PRETTY_PRINT);exit;
    }
    if((!$post&&isset($_GET['mail_callback']))||($post&&in_array($action,['pm_provider','pm_connect','pm_test','pm_remove','pm_reset','pm_default'],true))){
        $admin=$post&&$action==='pm_provider';
        $page=$admin?'integrations':'account';
        $controller->guard($page);
        $mail=new \SprechstundenManager\PersonalMail($s);
        $back=$admin?'?page=integrations':'?page=account&section=email';
        try{
            if(!$post){
                $mail->callback($_GET);
                $_SESSION['notice']='Konto verbunden. Bitte Testmail senden.';
            }elseif($admin)$_SESSION['notice']=$mail->configure($_POST);
            elseif($action==='pm_connect'){
                $url=$mail->begin($_POST);
                if($url!==null){
                    $body=PortalView::panel('Anmeldung beim Anbieter','<a class="button" rel="noreferrer" href="'.PortalView::e($url).'">Weiter zu '.($input($_POST,'provider')==='google'?'Google':'Microsoft').'</a>');
                    echo PortalView::shell('E-Mail-Konto verbinden',$body,$s,$controller->nav());exit;
                }
                $_SESSION['notice']='SMTP-Konto gespeichert. Bitte Testmail senden.';
            }else $_SESSION['notice']=$mail->action($action,$_POST);
        }catch(\SprechstundenManager\SmtpFailure|\InvalidArgumentException $e){
            $_SESSION['notice']=$e instanceof \SprechstundenManager\SmtpFailure?$mail::explain($e->getMessage()):$e->getMessage();
        }
        $redirect($back);
    }
    if($post&&in_array($action,['room_save','room_remove','own_calendar_test','calendar_view_save','provider_policy'],true)){
        $admin=$action==='provider_policy';$page=$admin?'integrations':'account';
        $controller->guard($page);
        $service=new \SprechstundenManager\PersonalConnections($s);
        try{
            $_SESSION['notice']=$action==='own_calendar_test'?$service->testCalendar():$service->save($action,$_POST);
        }catch(\InvalidArgumentException $e){
            http_response_code(422);
            $edit=$action==='room_save'?($input($_POST,'revision')==='0'?'new':$input($_POST,'provider')):'';
            echo $controller->page($page,$e->getMessage(),true,$admin?[]:['section'=>'connections','room'=>$edit]);exit;
        }
        $redirect($admin?'?page=integrations':'?page=account&section=connections');
    }
    if($post&&$action==='session_plan_preview'){
        $controller->guard('sessions');$s->requireRole('administrator');
        $plan=$input($_POST,'id');$id=$plan==='0'?0:PortalStore::positive($plan);
        $conflicts=(new \SprechstundenManager\OpenSessionPlans($s))->previewConflicts($id,PortalStore::positive($input($_POST,'type')),PortalStore::positive($input($_POST,'landing_id')),PortalStore::positive($input($_POST,'open_host')),$input($_POST,'open_first'),$input($_POST,'open_last'),$input($_POST,'open_repeat'),$input($_POST,'open_start'),$input($_POST,'open_end'),isset($_POST['occurrence'])?PortalStore::positive($input($_POST,'occurrence')):0);
        header('Content-Type: application/json; charset=UTF-8');echo json_encode(['conflicts'=>$conflicts],JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE);exit;
    }
    if($post&&in_array($action,['graph_save','graph_test','graph_test_directory','graph_disable','graph_remove','graph_unassign'],true)){
        $controller->guard('integrations');$advisor=$input($_POST,'return_advisor')!==''?PortalStore::positive($input($_POST,'return_advisor')):0;
        $return=$input($_POST,'return_page');$target=$advisor?(in_array($return,['users','account'],true)?$return:'profiles'):'integrations';
        if($advisor){$controller->guard($target);if($target==='account'&&$advisor!==$s->actor())throw new PortalDenied('Nur eigenes Profil.');PortalController::profilePermit($s,$advisor);}
        $targetFilters=match($target){'users'=>['edit'=>(string)$advisor],'account'=>['section'=>'profile'],'profiles'=>['advisor'=>(string)$advisor],default=>[]};
        try{$_SESSION['notice']=(new GraphSetup($s,$configPath))->process($action,$_POST);}
        catch(\InvalidArgumentException $e){
            $conflict=$e instanceof \SprechstundenManager\StaleGraphConfiguration;
            http_response_code($conflict?409:422);
            $draft=$conflict?[]:array_intersect_key($_POST,array_flip(['revision','connection_name','tenant_id','client_id','mailboxes','mailbox_users']));
            echo $controller->page($target,$e->getMessage(),true,$targetFilters+['graph_connection'=>$input($_POST,'connection_id'),'graph_draft'=>$draft]);exit;
        }
        if($target==='account')$targetFilters=['section'=>'connections'];
        $redirect('?'.http_build_query(['page'=>$target]+$targetFilters).($advisor?'#graph-assignment':''));
    }
    if($post&&in_array($action,['theme_font_upload','theme_font_remove'],true)){
        $controller->guard('theme');$designer=new ThemeDesigner($s);$type=$input($_POST,'theme_type');$type=$type==='0'?0:PortalStore::positive($type);$designer->get($type);
        $fonts=new ThemeFonts($s);$weight=ThemeFonts::weight($input($_POST,'font_weight'));
        if($action==='theme_font_upload'){
            $file=$_FILES['font_file']??null;
            if(!is_array($file)||($file['error']??null)!==UPLOAD_ERR_OK||!is_int($file['size']??null)||$file['size']>ThemeFonts::MAX_BYTES||!is_string($file['tmp_name']??null)||!is_uploaded_file($file['tmp_name']))throw new \InvalidArgumentException('Ungültiger Schrift-Upload.');
            $raw=file_get_contents($file['tmp_name']);if($raw===false)throw new \InvalidArgumentException('Schriftdatei nicht lesbar.');
            $fonts->save($weight,$raw,$input($_POST,'font_approved')==='1');
        }else $fonts->remove($weight);
        $_SESSION['notice']='Schriftdateien aktualisiert.';$redirect('?page=theme&theme_type='.$type);
    }
    if($post&&$action==='offer_demo_import'){
        $controller->guard('types');$s->requireRole('administrator');
        $file=$_FILES['demo_file']??null;
        if(!is_array($file)||($file['error']??null)!==UPLOAD_ERR_OK||!is_int($file['size']??null)||$file['size']>\SprechstundenManager\OfferDemo::MAX_BYTES||!is_string($file['tmp_name']??null)||!is_uploaded_file($file['tmp_name']))throw new \InvalidArgumentException('Ungültige Demo-Datei.');
        $raw=file_get_contents($file['tmp_name']);if($raw===false)throw new \InvalidArgumentException('Demo-Datei nicht lesbar.');
        $images=[];if($input($_POST,'branding')==='1')foreach(['demo_logo'=>'organization_logo','demo_profile'=>'internal_avatar','demo_avatar'=>'public_avatar'] as $field=>$kind){
            $media=$_FILES[$field]??null;
            if(!is_array($media)||($media['error']??null)!==UPLOAD_ERR_OK||!is_int($media['size']??null)||$media['size']>PortalImages::MAX_UPLOAD||!is_string($media['tmp_name']??null)||!is_uploaded_file($media['tmp_name']))throw new \InvalidArgumentException('Separate Bilddatei fehlt oder ist zu groß: '.$field);
            $bytes=file_get_contents($media['tmp_name']);if($bytes===false)throw new \InvalidArgumentException('Bild nicht lesbar.');$images[$kind]=$bytes;
        }
        $id=\SprechstundenManager\OfferDemo::import($s,$raw,PortalStore::positive($input($_POST,'host')),$input($_POST,'teams_link'),$input($_POST,'branding')==='1',$input($_POST,'publish')==='1',$images);
        $_SESSION['notice']='Demodatensatz erfolgreich in der Datenbank angelegt.';$redirect('?page=theme&theme_type='.$id);
    }
    if($post&&in_array($action,['theme_save','theme_inherit','theme_template_delete','theme_template_import'],true)){
        $controller->guard('theme');$designer=new ThemeDesigner($s);
        if($action==='theme_template_import'){
            $file=$_FILES['theme_file']??null;
            if(!is_array($file)||($file['error']??null)!==UPLOAD_ERR_OK||!is_int($file['size']??null)||$file['size']>ThemeDesign::MAX_BYTES||!is_string($file['tmp_name']??null)||!is_uploaded_file($file['tmp_name']))throw new \InvalidArgumentException('Ungültige Vorlagendatei.');
            $raw=file_get_contents($file['tmp_name']);if($raw===false)throw new \InvalidArgumentException('Vorlagendatei nicht lesbar.');
            $type=$input($_POST,'theme_type');$type=$type==='0'?0:PortalStore::positive($type);
            $designer->get($type);$id=$designer->import($raw);$_SESSION['notice']='Designvorlage importiert. Das aktive Design bleibt unverändert.';$redirect('?page=theme&theme_type='.$type.'&theme_template='.$id);
        }
        $dest=$designer->act($action,$_POST);$_SESSION['notice']='Designänderungen gespeichert.';$redirect($dest);
    }
    if($post&&in_array($action,['configuration_check','configuration_preview','configuration_import','configuration_cancel'],true)){
        $controller->guard('configuration');$transfer=new ConfigurationTransfer($s);
        if($action==='configuration_cancel'){unset($_SESSION['config_import_preview']);$redirect('?page=configuration');}
        if($action==='configuration_preview'||$action==='configuration_check'){
            $file=$_FILES['configuration']??null;
            if(!is_array($file)||($file['error']??null)!==UPLOAD_ERR_OK||!is_int($file['size']??null)||$file['size']>ConfigurationTransfer::MAX_BYTES||!is_string($file['tmp_name']??null)||!is_uploaded_file($file['tmp_name']))throw new \InvalidArgumentException('Ungültige Konfigurationsdatei.');
            $raw=file_get_contents($file['tmp_name']);if($raw===false)throw new \InvalidArgumentException('Konfigurationsdatei nicht lesbar.');
            if($action==='configuration_check'){
                $doc=ConfigurationTransfer::decode($raw);
                $draftCount=count($doc['unassigned_landings']);
                foreach($doc['types'] as $entry)$draftCount+=count($entry['landings']);
                $_SESSION['notice']='Datei geprüft. Sprechstundentypen: '.count($doc['types']).' · Themen: '.count($doc['topics']).' · Landingpages: '.$draftCount.'. Es wurden keine Daten importiert.';
                $redirect('?page=configuration');
            }
            $transfer->stage($raw);$redirect('?page=configuration');
        }
        $result=$transfer->confirm($input($_POST,'transfer_token'),$input($_POST,'approved')==='1');
        $_SESSION['notice']='Import abgeschlossen: '.$result['types'].' Typen, '.$result['topics'].' Themen, '.$result['drafts'].' unveröffentlichte Entwürfe.';$redirect('?page=configuration');
    }
    if(!$post&&isset($_GET['reset_user'])){echo AccountSecurityView::issuePage($s,PortalStore::positive($input($_GET,'reset_user')));exit;}
    if($post&&$action==='user_reset_issue'){
        $s->requireRole('administrator');
        if(!PortalAuth::rate($db,'credential-admin:'.$s->actor(),10,600))throw new PortalDenied('Bitte später erneut versuchen.');
        $token=(new PasswordRecovery($s))->issue(PortalStore::positive($input($_POST,'id')),$input($_POST,'password'),$input($_POST,'second'));
        echo AccountSecurityView::issued($s,$token);exit;
    }
    if($post&&in_array($action,['mfa_begin','mfa_enable','mfa_cancel','mfa_regenerate','mfa_disable'],true)){
        $controller->guard('account');$account=new AccountSecurity($s);
        if(!PortalAuth::rate($db,'credential-user:'.$s->actor(),20,600))throw new PortalDenied('Bitte später erneut versuchen.');
        if($action==='mfa_cancel'){unset($_SESSION['mfa_enroll']);$redirect('?page=account&section=profile');}
        if($action==='mfa_begin'){
            $secret=$account->begin($input($_POST,'password'));
            $_SESSION['mfa_enroll']=['id'=>$s->actor(),'version'=>PortalAuth::version($db,$s->actor()),'secret'=>$secret,'expires'=>time()+300];
            $redirect('?page=account&section=profile');
        }
        if($action==='mfa_enable'){
            $p=AccountSecurityView::enrollment($s)??throw new \InvalidArgumentException('Einrichtung abgelaufen. Bitte erneut beginnen.');
            $codes=$account->enable($input($_POST,'password'),$p['secret'],$input($_POST,'second'));
        }elseif($action==='mfa_regenerate')$codes=$account->regenerate($input($_POST,'password'),$input($_POST,'second'));
        else{if(!empty($user['mfa_required_policy']))throw new PortalDenied('Mehrfaktor-Anmeldung ist für Administratoren verpflichtend.');$account->disable($input($_POST,'password'),$input($_POST,'second'));PortalAuth::logout();$redirect('./');}
        PortalAuth::logout();echo AccountSecurityView::recoveryCodes($codes,$s);exit;
    }
    if(!$post&&isset($_GET['mail_preview'])){echo $controller->mailPreview(PortalStore::positive($input($_GET,'mail_preview')),$input($_GET,'return_booking'),$_GET);exit;}
    if(!$post&&isset($_GET['mail_ics'])){
        $message=(new DeliveryQueue($s))->preview(PortalStore::positive($input($_GET,'mail_ics')));
        header('Content-Type: text/calendar; charset=UTF-8');header('Content-Disposition: attachment; filename="termin.ics"');echo $message->calendar;exit;
    }
    if(!$post&&isset($_GET['calendar_export'])){
        $ics=(new CalendarWorkspace($s))->export(PortalStore::positive($input($_GET,'calendar_export')));
        header('Content-Type: text/calendar; charset=UTF-8');header('Content-Disposition: attachment; filename="termin.ics"');echo $ics;exit;
    }
    if(!$post&&isset($_GET['booking_availability'])){
        $controller->guard('bookings');
        $s->requireRole('administrator','advisor');
        header('Content-Type: application/json; charset=UTF-8');header('Cache-Control: no-store');
        if(!PortalAuth::rate($db,'booking-availability:'.$s->actor(),90,60)){http_response_code(429);echo json_encode(['error'=>'Bitte kurz warten und erneut prüfen.']);exit;}
        try{
            $topic=$input($_GET,'topic');$contact=$input($_GET,'contact');$slot=$input($_GET,'slot');
            $result=$s->bookingAvailability(PortalStore::positive($input($_GET,'type')),PortalStore::positive($input($_GET,'advisor')),$input($_GET,'date'),$topic==='0'||$topic===''?null:PortalStore::positive($topic),$contact==='0'||$contact===''?0:PortalStore::positive($contact),$slot===''?0:PortalStore::positive($slot),$input($_GET,'requested_time'));
            echo json_encode($result,JSON_THROW_ON_ERROR);
        }catch(\InvalidArgumentException $e){http_response_code(422);echo json_encode(['error'=>$e->getMessage()],JSON_THROW_ON_ERROR);}
        exit;
    }
    if(!$post&&isset($_GET['question_detail'])){echo $controller->questionDetail(PortalStore::positive($input($_GET,'question_detail')),'',false,$_GET);exit;}
    if($post&&$action==='privacy_export_contact'){
        $controller->guard('privacy');
        $id=PortalStore::positive($input($_POST,'id'));
        try{$data=(new \SprechstundenManager\PrivacyRetention($s))->exportContact($id,$input($_POST,'verified')==='1',$input($_POST,'contact_revision'));}
        catch(\InvalidArgumentException $e){
            if($input($_POST,'return_contact')==='1'&&$controller->allowed('contacts')){http_response_code(422);echo $controller->page('contacts',$e->getMessage(),true,['contact'=>$id]);exit;}
            throw $e;
        }
        header('Cache-Control: no-store');header('Content-Type: application/json; charset=UTF-8');header('Content-Disposition: attachment; filename="kontakt-datenauszug.json"');echo json_encode($data,JSON_THROW_ON_ERROR|JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE);exit;
    }
    if($post){if($action==='password'&&!PortalAuth::rate($db,'credential-user:'.$s->actor(),20,600))throw new PortalDenied('Bitte später erneut versuchen.');try{$page=$controller->act($action,$_POST,$action==='advisor_create'?$_FILES:[]);}catch(\InvalidArgumentException $e){if($e instanceof \SprechstundenManager\StaleGroupAttendance||$e instanceof \SprechstundenManager\StaleAttendanceReport){
        $page=$s->role('administrator')?'sessions':'my_sessions';
        $controller->guard($page);
        $oid=PortalStore::positive($input($_POST,'occurrence'));
        $event=(new \SprechstundenManager\GroupRegistration($s))->event($oid);
        http_response_code(409);
        echo $controller->page($page,$e->getMessage(),true,['edit'=>(string)$event['id'],'occurrence'=>(string)$oid]+array_intersect_key($_GET,array_flip(['from_calendar','from_view','advisor_filter','outlook','focus_day']))+\SprechstundenManager\Reporting::origin($_GET));exit;
    }if($e instanceof \SprechstundenManager\StaleHoursWindow){
        $page=$controller->calendarReturnPage($action,$_POST);
        if(!in_array($page,['hours','my_hours'],true))$page=$s->role('administrator')?'hours':'my_hours';
        $controller->guard($page);
        http_response_code(409);
        echo $controller->page($page,$e->getMessage(),true);exit;
    }if($e instanceof \SprechstundenManager\StaleBlock){
        $page=$controller->calendarReturnPage($action,$_POST);
        if(!in_array($page,['absences','my_absences','organization_calendar'],true))$page=$s->role('administrator')?'absences':'my_absences';
        $controller->guard($page);
        http_response_code(409);
        echo $controller->page($page,$e->getMessage(),true);exit;
    }if($e instanceof \SprechstundenManager\StaleHoliday||$e instanceof \SprechstundenManager\StaleCalendarPeriod){$controller->guard('organization_calendar');$year=$input($_POST,'return_year');http_response_code(409);echo $controller->page('organization_calendar',$e->getMessage(),true,['year'=>preg_match('/^\d{4}$/D',$year)&&(int)$year>=2000&&(int)$year<=2100?$year:date('Y')]);exit;}if(in_array($action,['calendar_policy_save','calendar_period_save','calendar_period_delete','holiday_save','holidays_import'],true)){$controller->guard('organization_calendar');$year=$input($_POST,'return_year');if(!preg_match('/^\d{4}$/D',$year)||(int)$year<2000||(int)$year>2100)$year=date('Y');$f=['year'=>$year];if($action==='holidays_import'){$f['edit']='import';$f['import_draft']=$input($_POST,'holidays');}if($action==='holiday_save'){$id=$input($_POST,'id');$f['edit']=$id==='0'?'new':(string)PortalStore::positive($id);$f['holiday_draft']=array_intersect_key($_POST,array_flip(['date','label','holiday_revision']));}if($action==='calendar_period_save'){$id=$input($_POST,'id');$f['edit']='period-'.($id==='0'?($input($_POST,'kind')==='school'?'school':'new'):$id);$f['period_draft']=array_intersect_key($_POST,array_flip(['kind','label','start','end','region','notes','closed','period_revision']));}http_response_code(422);echo $controller->page('organization_calendar',$e->getMessage(),true,$f);exit;}if($action==='block_add'&&isset($_POST['absence_mode'])){$page=$controller->calendarReturnPage($action,$_POST);if(!in_array($page,['absences','my_absences'],true))$page=$s->role('administrator')?'absences':'my_absences';$controller->guard($page);$draft=array_filter(array_intersect_key($_POST,array_flip(['advisor','kind','absence_mode','start_day','end_day','start_time','end_time','label','replacement','block_revision'])),'is_string');$edit=in_array($input($_POST,'id'),['','0'],true)?'new':(string)PortalStore::positive($input($_POST,'id'));http_response_code(422);if($input($_POST,'return_absence_calendar')==='1'&&$edit!=='new'&&$controller->allowed('calendar')&&$s->enabled('calendar'))echo $controller->page('calendar',$e->getMessage(),true,['block_edit'=>$edit,'week'=>$input($_POST,'return_week'),'month'=>$input($_POST,'return_month'),'focus_day'=>$input($_POST,'return_focus_day'),'advisor_filter'=>$input($_POST,'return_advisor')?:'0','outlook'=>$input($_POST,'return_outlook'),'absence_draft'=>$draft]);else echo $controller->page($page,$e->getMessage(),true,['edit'=>$edit,'absence_draft'=>$draft]);exit;}if($e instanceof \SprechstundenManager\MissingConsultationType||(in_array($action,['type_active','type_delete'],true)&&$e instanceof \SprechstundenManager\StaleConsultationType)){$controller->guard('types');http_response_code(409);echo $controller->page('types',$e->getMessage(),true);exit;}if(in_array($action,['type_create','type_update'],true)){$controller->guard('types');$draft=array_filter(array_intersect_key($_POST,array_flip(['name','duration','active','description','weekday','default_advisor','default_start','default_end','type_revision'])),'is_string');$stale=$action==='type_update'&&$e instanceof \SprechstundenManager\StaleConsultationType;if($stale)$draft=[];http_response_code($stale?409:422);echo $controller->page('types',$e->getMessage(),true,['edit'=>$action==='type_create'?'new':(string)PortalStore::positive($input($_POST,'id')),'type_draft'=>$draft]);exit;}if($e instanceof \SprechstundenManager\StaleTopic){$controller->guard('topics');http_response_code(409);echo $controller->page('topics',$e->getMessage(),true);exit;}if(in_array($action,['topic_create','topic_update'],true)){$controller->guard('topics');$draft=array_filter(array_intersect_key($_POST,array_flip(['name','duration','default_advisor','reminder','topic_revision'])),'is_string');http_response_code(422);echo $controller->page('topics',$e->getMessage(),true,['edit'=>$action==='topic_create'?'new':(string)PortalStore::positive($input($_POST,'id')),'topic_draft'=>$draft]);exit;}if(in_array($action,['hours_profile_save','hours_profile_delete'],true)){$page=$controller->calendarReturnPage($action,$_POST);$controller->guard($page);$f=[];if($action==='hours_profile_save'){$advisor=PortalStore::positive($input($_POST,'advisor'));$s->hoursProfileScope($advisor);$f['edit']=$input($_POST,'profile_edit')==='profile-new'?'profile-new':'profile-'.$advisor;$draft=array_filter($_POST,static fn($k)=>preg_match('/^(?:work_(?:active|start|end|pause)_[1-7]|mode|advisor|expected)$/D',(string)$k),ARRAY_FILTER_USE_KEY);$draft=array_filter($draft,'is_string');$extra=$_POST['extra']??[];if(is_array($extra)){$draft['extra']=[];foreach(array_slice($extra,0,64,true) as $key=>$r)if(is_array($r)&&is_int($key))$draft['extra'][$key]=array_filter(array_intersect_key($r,array_flip(['weekday','start_time','end_time'])),'is_string');}$f['profile_draft']=$draft;}http_response_code(422);echo $controller->page($page,$e->getMessage(),true,$f);exit;}if($action==='hours_org_save'){$controller->guard('hours');http_response_code(422);echo $controller->page('hours',$e->getMessage(),true,['hours_expected'=>$_POST['expected']??null,'hours_draft'=>array_filter($_POST,static fn($k)=>preg_match('/^work_(?:active|start|end|pause)_[1-7]$/D',(string)$k),ARRAY_FILTER_USE_KEY)]);exit;}if($action==='slot_delete'){$controller->guard('bookings');http_response_code(422);echo $controller->page('bookings',$e->getMessage(),true,['edit'=>$input($_POST,'id'),'record'=>'delete']);exit;}if($action==='series_cancel'){$controller->guard('bookings');http_response_code(422);echo $controller->page('bookings',$e->getMessage(),true,['view'=>'series']);exit;}if(in_array($action,['slot_reschedule','slot_transfer','slot_cancel','book_internal'],true)){$id=PortalStore::positive($input($_POST,'id'));$controller->guard('bookings');http_response_code(422);if($input($_POST,'return_booking_calendar')==='1'&&$controller->allowed('calendar'))echo $controller->page('calendar',$e->getMessage(),true,['slot_edit'=>(string)$id,'week'=>$input($_POST,'return_week'),'month'=>$input($_POST,'return_month'),'focus_day'=>$input($_POST,'return_focus_day'),'advisor_filter'=>$input($_POST,'return_advisor')?:'0','outlook'=>$input($_POST,'return_outlook')]);else echo $controller->page('bookings',$e->getMessage(),true,['edit'=>(string)$id]+PortalController::bookingState($_GET));exit;}if($action==='booking_update'){$controller->guard('bookings');http_response_code(422);$id=(string)PortalStore::positive($input($_POST,'id'));$f=['edit'=>$id,'record'=>'edit','booking_edit_draft'=>array_intersect_key($_POST,array_flip(['advisor','date','time','reminder','slot_revision']))];if($input($_POST,'return_booking_calendar')==='1'&&$controller->allowed('calendar'))echo $controller->page('calendar',$e->getMessage(),true,$f+['slot_edit'=>$id,'week'=>$input($_POST,'return_week'),'month'=>$input($_POST,'return_month'),'focus_day'=>$input($_POST,'return_focus_day'),'advisor_filter'=>$input($_POST,'return_advisor')?:'0','outlook'=>$input($_POST,'return_outlook')]);else echo $controller->page('bookings',$e->getMessage(),true,$f+PortalController::bookingState($_GET));exit;}if($action==='booking_plan'){$controller->guard('bookings');http_response_code(422);echo $controller->page('bookings',$e->getMessage(),true,['edit'=>'plan','booking_draft'=>array_intersect_key($_POST,array_flip(['type','advisor','contact','date','time','email','name','topic','reminder']))]+PortalController::bookingState($_GET));exit;}if(in_array($action,['session_save','session_move','session_edit_occurrence','session_attendance','session_attendance_delete'],true)){$controller->guard('sessions');http_response_code(422);echo $controller->page('sessions',$e->getMessage(),true,['edit'=>$input($_POST,'id')==='0'?'new':$input($_POST,'id'),'occurrence'=>$input($_POST,'occurrence'),'session_draft'=>array_diff_key($_POST,array_flip(['csrf','action']))]+array_intersect_key($_GET,array_flip(['from_calendar','from_view','advisor_filter','outlook','focus_day']))+\SprechstundenManager\Reporting::origin($_GET));exit;}if(in_array($action,['question','question_note','question_answer','question_send'],true)&&($action!=='question'||$input($_POST,'return_detail')==='1')){http_response_code(422);echo $controller->questionDetail(PortalStore::positive($input($_POST,'id')),$e->getMessage(),true,PortalController::questionReturn($_GET));exit;}if($action==='advisor_create'){$controller->guard('profiles');http_response_code(422);echo $controller->page('profiles',$e->getMessage(),true,['edit'=>'new','advisor_draft'=>array_intersect_key($_POST,array_flip(['name','email','function','active','company','phone','public_email','website','show_contact','bio','published','configure_graph','graph_mailbox','graph_tenant','graph_client'])),'advisor_error'=>$e->getMessage()]);exit;}if(in_array($action,['profile','profile_user','profile_self'],true)){
        $target=PortalController::actionPage($action);
        $controller->guard($target);
        $retry=array_filter(array_intersect_key($_POST,array_flip(['id','profile_revision','original_login_email','login_email','name','email','phone','company','website','function','bio','show_contact','published'])),'is_string');
        $id=PortalStore::positive($input($_POST,'id'));
        $context=match($action){'profile'=>['advisor'=>$id],'profile_user'=>['edit'=>$id],default=>['section'=>'profile']};
        http_response_code(422);
        echo $controller->page($target,'',true,$context+['profile_retry'=>$retry+['message'=>$e->getMessage()]]);
        exit;
    }if(in_array($action,['advisor_active','advisor_delete','profile_state','advisor_grant'],true)){http_response_code(422);echo $controller->page('profiles',$e->getMessage(),true);exit;}if(in_array($action,['landing_publish','landing_unpublish','landing_save','landing_delete','landing_restore'],true)){http_response_code(422);echo $controller->page('landing',$e->getMessage(),true,($action==='landing_save'?['edit'=>$input($_POST,'id')==='0'?'new':$input($_POST,'id'),'type'=>$input($_POST,'type'),'from'=>$input($_POST,'from'),'landing_draft'=>array_diff_key($_POST,array_flip(['csrf','action']))]:($action==='landing_delete'?[]:['edit'=>$input($_POST,'id')])));exit;}if(($action==='privacy_correct'||($action==='privacy_hold'&&$input($_POST,'kind')==='contact'))&&$input($_POST,'return_contact')==='1'&&$controller->allowed('contacts')){$controller->guard('privacy');http_response_code(422);echo $controller->page('contacts',$e->getMessage(),true,['contact'=>PortalStore::positive($input($_POST,'id')),'privacy_draft'=>array_filter(array_intersect_key($_POST,array_flip(['name','company','email','reason','contact_revision'])),'is_string')]);exit;}$returnPage=$controller->calendarReturnPage($action,$_POST);$controller->guard($returnPage);http_response_code(422);echo $controller->page($returnPage,$e->getMessage(),true,match($action){'graph_reconcile'=>['sync_kind'=>$input($_POST,'kind'),'sync_id'=>$input($_POST,'id')],'mail_announcement_save'=>['announcement'=>$input($_POST,'type'),'announcement_draft'=>array_intersect_key($_POST,array_flip(['subject','body','send_at']))],'mail_template_save'=>['edit'=>$input($_POST,'kind'),'mail_draft'=>array_intersect_key($_POST,array_flip(['subject','body']))],'user_create'=>['edit'=>'new','user_draft'=>array_intersect_key($_POST,array_flip(['name','email','role']))],'user_identity'=>['edit'=>$input($_POST,'id'),'user_draft'=>array_intersect_key($_POST,array_flip(['name','email','identity_revision']))],'user_roles','user_advisor_grant'=>['edit'=>$input($_POST,'id')],'portal_design_save'=>\SprechstundenManager\PortalDesignWorkspace::retry($_POST),'contact_create','contact_rename'=>['edit'=>$action==='contact_create'?'new':$input($_POST,'id'),'contact_draft'=>array_filter(array_intersect_key($_POST,array_flip(['first_name','last_name','company','email','source','owner_user_id','notes','contact_revision'])),'is_string')],'type_create','topic_create'=>['edit'=>'new'],'type_update','type_policy','landing_assign','topic_update','user_role'=>['edit'=>$input($_POST,'id')],'topic_link','topic_unlink'=>['edit'=>'assign']+($input($_POST,'return_topic')==='1'?['topic'=>$input($_POST,'topic')]:[]),'topic_active'=>$input($_POST,'return_topic')==='1'?['edit'=>$input($_POST,'id'),'topic_settings'=>'1']:[],'hours_add'=>['edit'=>$returnPage==='calendar'?'hours':($input($_POST,'id')===''||$input($_POST,'id')==='0'?'new':$input($_POST,'id'))],'block_add'=>['edit'=>$returnPage==='calendar'?'block':($input($_POST,'id')===''||$input($_POST,'id')==='0'?'new':$input($_POST,'id'))],'holidays_import'=>['edit'=>$returnPage==='calendar'?'holidays':'import'],'slot_create','series_create','slots_generate'=>PortalController::bookingState($_GET)+['view'=>$action==='series_create'&&($_GET['view']??$_GET['scope']??'')==='series'?'series':'list','edit'=>['slot_create'=>'new','series_create'=>'series','slots_generate'=>'grid'][$action],'slot_draft'=>array_filter(array_intersect_key($_POST,array_flip(['type','advisor','start','until','weeks','date','from','to','skip'])),'is_string')],'jobs_test'=>['monitor'=>'1'],'personal_name'=>['section'=>'profile','identity_retry'=>array_filter(array_intersect_key($_POST,array_flip(['identity_revision','name','login_email'])),'is_string')],'public_layout_self','password'=>['section'=>'profile'],default=>[]});exit;}$_SESSION['notice']='Änderungen gespeichert.';if($action==='jobs_test')$redirect('?page=reminders&monitor=1#reminder-monitor');if(($action==='privacy_correct'||($action==='privacy_hold'&&$input($_POST,'kind')==='contact'))&&$input($_POST,'return_contact')==='1'&&$controller->allowed('contacts'))$redirect('?page=contacts&contact='.PortalStore::positive($input($_POST,'id')));if($action==='block_add'&&isset($_POST['absence_mode'])&&$input($_POST,'return_absence_calendar')==='1'&&$controller->allowed('calendar')&&$s->enabled('calendar'))$redirect('?page=calendar&'.($input($_POST,'return_week')!==''?'week='.rawurlencode($input($_POST,'return_week')):'month='.rawurlencode($input($_POST,'return_month'))).'&advisor_filter='.rawurlencode($input($_POST,'return_advisor')?:'0').($input($_POST,'return_outlook')==='1'?'&outlook=1':'').(($focus=\SprechstundenManager\SessionWorkspace::focusDay($input($_POST,'return_month'),$_POST['return_focus_day']??null))!==''?'&focus_day='.$focus:''));if($page==='organization_calendar'&&$action==='holiday_save')$redirect('?page=organization_calendar&year='.substr($input($_POST,'date'),0,4));if($page==='organization_calendar'&&preg_match('/^\d{4}$/D',$input($_POST,'return_year'))&&(int)$input($_POST,'return_year')>=2000&&(int)$input($_POST,'return_year')<=2100)$redirect('?page=organization_calendar&year='.$input($_POST,'return_year'));if(in_array($action,['series_create','series_cancel'],true))$redirect('?page=bookings&view=series');if(in_array($action,['slot_reschedule','slot_transfer','slot_cancel','book_internal','booking_update'],true)&&$input($_POST,'return_booking_calendar')==='1'&&$controller->allowed('calendar'))$redirect('?page=calendar&'.($input($_POST,'return_week')!==''?'week='.rawurlencode($input($_POST,'return_week')):'month='.rawurlencode($input($_POST,'return_month'))).'&advisor_filter='.rawurlencode($input($_POST,'return_advisor')?:'0').($input($_POST,'return_outlook')==='1'?'&outlook=1':'').(($focus=\SprechstundenManager\SessionWorkspace::focusDay($input($_POST,'return_month'),$_POST['return_focus_day']??null))!==''?'&focus_day='.$focus:'').'&slot_edit='.PortalStore::positive($input($_POST,'id')));if(($action==='module_add'||($action==='module_toggle'&&$input($_POST,'enabled')==='1'))&&$input($_POST,'module')==='reports'&&$input($_POST,'return_report')==='1')$redirect('?page=reports');if($action==='advisor_create'&&$input($_POST,'configure_graph')==='1'){
        $uid=$controller->savedUserId;
        if($controller->graphStart){
            $_SESSION['new_advisor_graph']=['uid'=>$uid,'actor'=>$s->actor(),'org'=>$s->org,'until'=>time()+300,'values'=>$controller->graphStart];
            $redirect('?page=profiles&advisor='.$uid.'&graph_connection=new#graph-edit');
        }
        $redirect('?page=profiles&advisor='.$uid.'#graph-assignment');
    }if($action==='user_create')$redirect('?page=users&edit='.$controller->savedUserId);if(in_array($action,['user_identity','user_roles','profile_user','user_advisor_grant'],true))$redirect('?page=users&edit='.PortalStore::positive($input($_POST,'id')));if(in_array($action,['session_save','session_edit_occurrence'],true)&&($personalBack=\SprechstundenManager\SessionWorkspace::personalSaveReturn($_GET,$s->actor(),(int)$input($_POST,'open_host')))!==null)$redirect($personalBack);if(in_array($action,['session_cancel','session_delete','session_cancel_occurrence','session_occurrence_delete'],true)&&((($_GET['page']??'')==='my_sessions')||\SprechstundenManager\SessionWorkspace::calendarReturn($_GET)==='?page=my_sessions'))$redirect('?page=my_sessions');if(in_array($action,['session_save','session_edit_occurrence','session_cancel_occurrence','session_cancel','session_delete','session_occurrence_delete'],true)&&($calendarBack=\SprechstundenManager\SessionWorkspace::calendarReturn($_GET))!==null)$redirect($calendarBack);if($action==='session_edit_occurrence')$redirect('?page=sessions&edit='.$controller->savedSessionId.'&occurrence='.PortalStore::positive($input($_POST,'occurrence')).\SprechstundenManager\Reporting::originSuffix($_GET));if($action==='group_attendance')$redirect('?page='.($s->role('administrator')?'sessions':'my_sessions').'&edit='.$controller->savedSessionId.'&occurrence='.PortalStore::positive($input($_POST,'occurrence')).\SprechstundenManager\SessionWorkspace::occurrenceOrigin($_GET));if(in_array($action,['session_move','session_attendance','session_attendance_delete'],true))$redirect('?page=sessions&edit='.PortalStore::positive($input($_POST,'id')).'&occurrence='.PortalStore::positive($input($_POST,'occurrence')).\SprechstundenManager\SessionWorkspace::occurrenceOrigin($_GET));if(in_array($action,['question_note','question_answer','question_send'],true)||($action==='question'&&$input($_POST,'return_detail')==='1'))$redirect('?'.http_build_query(['question_detail'=>PortalStore::positive($input($_POST,'id'))]+PortalController::questionReturn($_GET),'','&',PHP_QUERY_RFC3986));if($action==='landing_restore')$redirect('?page=landing&edit='.PortalStore::positive($input($_POST,'id')).'#landing-edit');if($action==='landing_save'&&$input($_POST,'from')==='theme'&&$s->role('administrator'))$redirect('?page=theme&theme_type='.$controller->savedLandingId);if(in_array($action,['landing_delete','landing_unpublish','landing_publish'],true)&&$input($_POST,'from')==='theme'&&$s->role('administrator'))$redirect('?page=theme');if(in_array($action,['landing_save','landing_unpublish','landing_publish','landing_delete'],true))$redirect('?page=landing');if(in_array($action,['topic_link','topic_unlink'],true)&&$input($_POST,'return_topic')==='1')$redirect('?page=topics&edit=assign&topic='.PortalStore::positive($input($_POST,'topic')));if($action==='topic_active'&&$input($_POST,'return_topic')==='1')$redirect('?page=topics&edit='.PortalStore::positive($input($_POST,'id')).'&topic_settings=1');if(in_array($action,['type_policy','landing_assign'],true))$redirect('?page=types&edit='.PortalStore::positive($input($_POST,'id')));if(in_array($action,['public_layout_admin','public_layout_self'],true))$redirect(($action==='public_layout_self'?'?page=account&section=profile':'?page=profiles&advisor='.PortalStore::positive($input($_POST,'id'))).'#profile-layout-'.(int)$input($_POST,'offer'));if(in_array($action,['profile','advisor_grant'],true))$redirect('?page=profiles&advisor='.PortalStore::positive($input($_POST,'id')).'#profile-edit');if($action==='personal_preferences'&&($_GET['section']??'')==='profile')$redirect('?page=account&section=profile#account-display');if(in_array($action,['profile_self','public_layout_self','personal_name','password'],true))$redirect('?page=account&section=profile');if(in_array($action,['hours_add','hours_remove'],true)&&in_array($page,['hours','my_hours'],true)&&$input($_POST,'return_hours_advisor')!==''){$advisor=PortalStore::positive($input($_POST,'return_hours_advisor'));$s->hoursProfileScope($advisor);$redirect('?page='.$page.'&edit=windows-'.$advisor);}if($page==='bookings'&&($state=PortalController::bookingState($_GET)))$redirect('?page=bookings&'.http_build_query($state));$redirect('?page='.$page);}
    if(isset($_GET['export'])){
        $export=$input($_GET,'export');
        if($export==='theme'){
            $controller->guard('theme');$t=$input($_GET,'theme_template');$p=$input($_GET,'theme_type');
            $json=(new ThemeDesigner($s))->export($t===''||$t==='0'?0:PortalStore::positive($t),$p===''||$p==='0'?0:PortalStore::positive($p));
            header('Content-Type: application/json; charset=UTF-8');header('Content-Disposition: attachment; filename="sprechstunden-design.json"');echo $json;exit;
        }
        if($export==='configuration'){
            $json=(new ConfigurationTransfer($s))->export();
            header('Content-Type: application/json; charset=UTF-8');header('Content-Disposition: attachment; filename="sprechstunden-konfiguration.json"');echo $json;exit;
        }
        if(in_array($export,['report_appointments','report_questions','report_sessions','report_participants','report_person','report_attendance','report_groups'],true)){
            $kind=substr($export,7);
            $csv=(new Reporting($s))->csv($kind,$_GET);
            header('Cache-Control: no-store');header('Content-Type: text/csv; charset=UTF-8');header('Content-Disposition: attachment; filename="auswertung-'.$kind.'.csv"');echo $csv;exit;
        }
        if($export!=='contacts')throw new PortalDenied('Export nicht verfügbar.');$controller->export();exit;
    }
    if(isset($_GET['preview'])){echo $controller->publicPage(PortalStore::positive($input($_GET,'preview')),true,occurrence:isset($_GET['preview_occurrence'])?PortalStore::positive($input($_GET,'preview_occurrence')):0);exit;}
    $page=$input($_GET,'page')?:'dashboard';$message=$_SESSION['notice']??'';unset($_SESSION['notice']);
    $filters=$_GET;
    // Retry values belong only to the validated POST error path. Never let
    // an editor URL overlay persisted data while retaining its fresh revision.
    foreach(array_keys($filters) as $key){
        if(str_ends_with((string)$key,'_draft') || str_ends_with((string)$key,'_retry'))unset($filters[$key]);
    }
    echo $controller->page($page,$message,false,$filters);
}catch(PortalDenied $e){http_response_code(403);echo $failure('Zugriff nicht möglich',$e->getMessage());}
catch(\InvalidArgumentException $e){http_response_code(422);if(!$s&&!is_file($configPath)&&is_file($private.'/setup.key')&&($_POST['action']??null)==='install')echo WebInstall::form($e->getMessage());elseif($s&&($action??'')==='password_recover')echo AccountSecurityView::recover($s,$e->getMessage());elseif($s&&$s->actor()&&in_array($action??'',['mfa_begin','mfa_enable','mfa_cancel','mfa_regenerate','mfa_disable'],true))echo $controller->page('account',$e->getMessage(),true,['section'=>'profile']);else echo $failure('Eingaben prüfen',$e->getMessage());}
catch(\Throwable $e){
    // No credentials, personal data or SQL error details in public response or error logging.
    error_log('SprechstundenManager request failed: '.get_class($e));
    http_response_code($e instanceof \PDOException&&$e->getCode()==='23000'?409:503);
    echo $failure('Vorgang nicht abgeschlossen','Der Vorgang konnte nicht gespeichert werden. Prüfen Sie Eingaben und Systemzustand.');
}
