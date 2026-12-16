<?php
declare(strict_types=1);
require dirname(__DIR__).'/app/bootstrap.php';
require dirname(__DIR__).'/app/Security.php';
use SprechstundenManager\Security;
function verify(bool $ok,string $message): void { if (!$ok) throw new RuntimeException($message); }
$db=SprechstundenManager\database(['dsn'=>getenv('TEST_DSN'),'username'=>getenv('TEST_DB_USER'),'password'=>getenv('TEST_DB_PASSWORD')]);
verify($db->query('SELECT DATABASE()')->fetchColumn()==='sm_test','Unexpected database');
Security::start();
verify(!Security::verifyCsrf(''),'Missing CSRF accepted');
$token=Security::csrf();
verify(Security::verifyCsrf($token),'Valid CSRF rejected');
verify(!Security::verifyCsrf('invalid'),'Invalid CSRF accepted');
verify(!Security::login($db,'admin@example.invalid','wrong'),'Invalid password accepted');
verify(Security::login($db,'admin@example.invalid','CI-only-password-123!'),'Valid login rejected');
$user=Security::user($db);
verify($user!==null,'Session user missing');
verify(Security::hasRole($db,(int)$user['id'],'administrator'),'Administrator role missing');
verify(!Security::hasRole($db,(int)$user['id'],'unknown'),'Unknown role accepted');
$_SESSION['last_activity']=time()-1801;
verify(Security::user($db)===null,'Expired session accepted');
session_destroy();
echo "Security smoke test PASS\n";
