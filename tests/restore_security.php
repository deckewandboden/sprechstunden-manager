<?php
declare(strict_types=1);
// Only CI's isolated restored database and its copied installation key.
require dirname(__DIR__).'/app/bootstrap.php';
require dirname(__DIR__).'/app/PortalController.php';
use SprechstundenManager\{PortalAuth,Security,MfaKey,Totp};
$db=SprechstundenManager\database(['dsn'=>getenv('RESTORE_DSN'),'username'=>getenv('RESTORE_DB_USER'),'password'=>getenv('RESTORE_DB_PASSWORD')]);
if($db->query('SELECT DATABASE()')->fetchColumn()!=='sm_restore_test')throw new RuntimeException('CI restore only');
$path=getenv('RESTORE_MFA_KEY');if(!is_string($path)||$path===''||!is_file($path))throw new RuntimeException('Missing copied MFA key');
$row=$db->query("SELECT u.id,m.encrypted_secret,m.last_counter FROM users u JOIN user_mfa m ON m.user_id=u.id WHERE u.email='websecure@example.invalid'")->fetch();
if(!$row)throw new RuntimeException('MFA restore fixture absent');
$key=MfaKey::load($path);$secret=MfaKey::open($row['encrypted_secret'],(int)$row['id'],$key);
$counter=max(intdiv(time(),30),(int)$row['last_counter']+1);
Security::start(false);
if(!PortalAuth::login($db,'websecure@example.invalid','CI-web-recovery-password-456!','ci-restored')||!PortalAuth::pending($db)||PortalAuth::user($db)!==null)throw new RuntimeException('Restored password stage failed');
if(!PortalAuth::challenge($db,Totp::code($secret,$counter),'ci-restored',$path,$counter*30)||!PortalAuth::user($db))throw new RuntimeException('Restored MFA challenge failed');
Security::start(false);session_destroy();
echo "Isolated restored DB and copied MFA key login PASS\n";
