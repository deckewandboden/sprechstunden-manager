<?php
declare(strict_types=1);
namespace SM;
use PDO;
use RuntimeException;
use Throwable;

const VERSION = 'R08-alpha.1';
const SCHEMA = '001';
const ROOT = __DIR__ . '/..';
const STORAGE = ROOT . '/storage';
const CONFIG = STORAGE . '/config.json';
const SETUP_KEY = STORAGE . '/setup.key';

final class InputError extends RuntimeException {}
final class Denied extends RuntimeException {}
function e(mixed $v): string {return htmlspecialchars((string)$v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');}
function url(string $route, array $params = []): string {return 'index.php?' . http_build_query(['r'=>$route]+$params);}
function redirect(string $route, array $params = []): never {header('Location: '.url($route,$params),true,303);exit;}
function post(): bool {return ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST';}
function text(array $a,string $k,int $max=180,bool $required=true): string {
    $v=$a[$k]??''; if(!is_string($v))throw new InputError('Ungültige Eingabe.');
    $v=trim($v);
    if(($required&&$v==='')||mb_strlen($v,'UTF-8')>$max||str_contains($v,"\0"))throw new InputError('Bitte Angaben prüfen: '.$k);
    return $v;
}
function email(array $a,string $k,bool $required=true): string {
    $v=strtolower(text($a,$k,254,$required));
    if($v!==''&&!filter_var($v,FILTER_VALIDATE_EMAIL))throw new InputError('Ungültige E-Mail-Adresse.');
    return $v;
}
function integer(array $a,string $k,int $min=1,int $max=2147483647): int {
    $v=filter_var($a[$k]??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>$min,'max_range'=>$max]]);
    if($v===false)throw new InputError('Ungültige Nummer: '.$k);return $v;
}
function choice(array $a,string $k,array $values): string {
    $v=text($a,$k,100);if(!in_array($v,$values,true))throw new InputError('Ungültige Auswahl.');return $v;
}
function httpsUrl(array $a,string $k,bool $required=false,int $max=512): string {
    $v=text($a,$k,$max,$required);
    if($v!==''&&(!filter_var($v,FILTER_VALIDATE_URL)||parse_url($v,PHP_URL_SCHEME)!=='https'||parse_url($v,PHP_URL_USER)!==null))throw new InputError('Bitte eine gültige HTTPS-Adresse angeben.');
    return $v;
}
function checked(array $a,string $k): int {return isset($a[$k])&&$a[$k]==='1'?1:0;}
function dateValue(array $a,string $k): string {
    $v=text($a,$k,10);$d=\DateTimeImmutable::createFromFormat('!Y-m-d',$v,new \DateTimeZone('UTC'));
    if(!$d||$d->format('Y-m-d')!==$v)throw new InputError('Ungültiges Datum.');return $v;
}
function clock(array $a,string $k): string {
    $v=text($a,$k,5);if(!preg_match('/^(?:[01][0-9]|2[0-3]):[0-5][0-9]$/D',$v))throw new InputError('Ungültige Uhrzeit.');return $v;
}
function password(array $a,string $k='password'): string {
    // Limit bytes for PHP PASSWORD_DEFAULT when bcrypt is used.
    $v=$a[$k]??null;if(!is_string($v)||mb_strlen($v,'UTF-8')<12||strlen($v)>72||str_contains($v,"\0"))throw new InputError('Passwort: mindestens 12 Zeichen und maximal 72 Bytes.');return $v;
}
function db(array $config): PDO {
    $host=$config['host']??'';$name=$config['database']??'';$port=$config['port']??3306;
    if(!is_string($host)||!preg_match('/^[a-zA-Z0-9_.-]+$/D',$host)||!is_string($name)||!preg_match('/^[a-zA-Z0-9_-]+$/D',$name)||!is_int($port)||$port<1||$port>65535)throw new InputError('Datenbankverbindung ungültig.');
    $p=new PDO("mysql:host=$host;port=$port;dbname=$name;charset=utf8mb4",$config['username'],$config['password'],[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,PDO::ATTR_EMULATE_PREPARES=>false,PDO::ATTR_TIMEOUT=>5]);
    $p->exec("SET time_zone = '+00:00'");return $p;
}
function run(PDO $p,string $sql,array $args=[]): \PDOStatement {$s=$p->prepare($sql);$s->execute($args);return $s;}
function rows(PDO $p,string $sql,array $args=[]): array {return run($p,$sql,$args)->fetchAll();}
function one(PDO $p,string $sql,array $args=[]): ?array {$r=run($p,$sql,$args)->fetch();return $r===false?null:$r;}
function scalar(PDO $p,string $sql,array $args=[]): mixed {return run($p,$sql,$args)->fetchColumn();}
function tx(PDO $p,callable $fn): mixed {
    $p->beginTransaction();try{$v=$fn();$p->commit();return $v;}catch(Throwable $e){if($p->inTransaction())$p->rollBack();throw $e;}
}
function settings(PDO $p): array {return array_column(rows($p,'SELECT name,value FROM sm_settings'),'value','name');}
function setSetting(PDO $p,string $key,string $value): void {run($p,'INSERT INTO sm_settings(name,value) VALUES(?,?) ON DUPLICATE KEY UPDATE value=VALUES(value)',[$key,$value]);}
function audit(PDO $p,?array $user,string $entity,?int $id,string $action,array $changes=[]): void {
    run($p,'INSERT INTO sm_audit(user_id,actor,entity,entity_id,action,changes) VALUES(?,?,?,?,?,?)',[$user['id']??null,$user['name']??'Öffentlich',$entity,$id,$action,json_encode($changes,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE)]);
}
function moduleMap(PDO $p): array {return array_map('intval',array_column(rows($p,'SELECT code,enabled FROM sm_modules'),'enabled','code'));}
function moduleRegistry(): array {return [
    'sessions'=>['Sprechstunden',['calendar']],
    'calendar'=>['Kalender & Verfügbarkeit',[]],
    'contacts'=>['Kontakte',[]],
    'bookings'=>['Beratungstermine',['calendar','contacts']],
    'questions'=>['Fragen',['sessions','contacts']],
    'landing'=>['Landingpages',['sessions']],
    'reminders'=>['Erinnerungsvormerkungen',['sessions','contacts']],
];}
function moduleOn(PDO $p,string $code): bool {
    $m=moduleMap($p);$reg=moduleRegistry();if(!isset($reg[$code])||empty($m[$code]))return false;
    foreach($reg[$code][1] as $dep)if(empty($m[$dep]))return false;return true;
}
function needModule(PDO $p,string $code): void {if(!moduleOn($p,$code))throw new Denied('Modul nicht verfügbar.');}
function validateModules(array $m): void {foreach(moduleRegistry() as $code=>$data)if(!empty($m[$code]))foreach($data[1] as $dep)if(empty($m[$dep]))throw new InputError($data[0].' benötigt '.moduleRegistry()[$dep][0].'.');}
function admin(array $u): bool {return $u['role']==='admin';}
function needAdmin(array $u): void {if(!admin($u))throw new Denied('Nur für Administratoren.');}
function needWrite(array $u): void {if(!in_array($u['role'],['admin','advisor'],true))throw new Denied('Keine Schreibberechtigung.');}
function own(array $u,int $id): void {if(!admin($u)&&(int)$u['id']!==$id)throw new Denied('Kein Zugriff auf fremde Daten.');}
function secureRequest(): bool {return !empty($_SERVER['HTTPS'])&&strtolower((string)$_SERVER['HTTPS'])!=='off';}
function localRequest(): bool {return PHP_SAPI==='cli-server'&&in_array($_SERVER['REMOTE_ADDR']??'',['127.0.0.1','::1'],true);}
function startSession(): void {
    ini_set('session.use_strict_mode','1');ini_set('session.use_only_cookies','1');ini_set('session.use_trans_sid','0');
    session_name('SM'.substr(hash('sha256',realpath(ROOT)?:ROOT),0,16));
    $path=str_replace('\\','/',dirname($_SERVER['SCRIPT_NAME']??'/index.php'));if($path==='.'||$path==='\\')$path='/';
    session_set_cookie_params(['lifetime'=>0,'path'=>rtrim($path,'/').'/','secure'=>secureRequest(),'httponly'=>true,'samesite'=>'Strict']);
    session_start();if(!isset($_SESSION['csrf']))$_SESSION['csrf']=bin2hex(random_bytes(32));
}
function csrf(): string {return (string)($_SESSION['csrf']??'');}
function csrfInput(): string {return '<input type="hidden" name="csrf" value="'.e(csrf()).'">';}
function checkCsrf(array $a): void {if(!is_string($a['csrf']??null)||csrf()===''||!hash_equals(csrf(),$a['csrf']))throw new Denied('Sitzung abgelaufen. Bitte Seite neu laden.');}
function flash(string $msg): void {$_SESSION['flash']=$msg;}
function takeFlash(): string {$m=$_SESSION['flash']??'';unset($_SESSION['flash']);return (string)$m;}
function rate(PDO $p,string $key,int $limit,int $minutes): void {
    // Fixed-window counter is incremented atomically even if a later request fails.
    $key=hash('sha256',$key);$minutes=max(1,min(60,$minutes));
    run($p,"INSERT INTO sm_rate(rate_key,window_start,attempts) VALUES(?,UTC_TIMESTAMP(),1) ON DUPLICATE KEY UPDATE attempts=IF(window_start<UTC_TIMESTAMP()-INTERVAL $minutes MINUTE,1,attempts+1),window_start=IF(window_start<UTC_TIMESTAMP()-INTERVAL $minutes MINUTE,UTC_TIMESTAMP(),window_start)",[$key]);
    if((int)scalar($p,'SELECT attempts FROM sm_rate WHERE rate_key=?',[$key])>$limit)throw new Denied('Zu viele Anfragen. Bitte später erneut versuchen.');
}
function current(PDO $p): ?array {
    if(!isset($_SESSION['uid'],$_SESSION['epoch'],$_SESSION['last'],$_SESSION['started']))return null;
    if(time()-$_SESSION['last']>3600||time()-$_SESSION['started']>28800){unset($_SESSION['uid'],$_SESSION['epoch'],$_SESSION['last'],$_SESSION['started']);return null;}
    $u=one($p,'SELECT * FROM sm_users WHERE id=? AND enabled=1',[$_SESSION['uid']]);
    if(!$u||(int)$u['auth_epoch']!==$_SESSION['epoch']){unset($_SESSION['uid'],$_SESSION['epoch'],$_SESSION['last'],$_SESSION['started']);return null;}
    $_SESSION['last']=time();return $u;
}
function login(PDO $p,array $a): bool {
    $mail=email($a,'email');$pw=$a['password']??'';if(!is_string($pw)||strlen($pw)>256)return false;
    rate($p,'login-ip:'.($_SERVER['REMOTE_ADDR']??''),30,15);
    rate($p,'login-user:'.$mail,10,15);
    $u=one($p,'SELECT * FROM sm_users WHERE login_email=? AND enabled=1',[$mail]);
    $ok=password_verify($pw,$u['password_hash']??'$2y$12$4PqBEvniquYsR8rXjHBUg.DuYuPTkd7ZMbmZK/Hc/pBv7aebtU6Ni');
    if(!$ok||!$u)return false;
    if(password_needs_rehash($u['password_hash'],PASSWORD_DEFAULT))run($p,'UPDATE sm_users SET password_hash=? WHERE id=? AND password_hash=?',[password_hash($pw,PASSWORD_DEFAULT),$u['id'],$u['password_hash']]);
    session_regenerate_id(true);$_SESSION=['uid'=>(int)$u['id'],'epoch'=>(int)$u['auth_epoch'],'last'=>time(),'started'=>time(),'csrf'=>bin2hex(random_bytes(32))];
    audit($p,$u,'user',(int)$u['id'],'login');return true;
}
function logout(): void {$_SESSION=[];$c=session_get_cookie_params();setcookie(session_name(),'',time()-3600,$c['path'],$c['domain'],$c['secure'],$c['httponly']);session_destroy();}
