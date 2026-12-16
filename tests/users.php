<?php
declare(strict_types=1);
require dirname(__DIR__).'/app/bootstrap.php';
require dirname(__DIR__).'/app/Users.php';
require dirname(__DIR__).'/app/Security.php';
use SprechstundenManager\Users as U;
use SprechstundenManager\Security as S;
$db=SprechstundenManager\database(['dsn'=>getenv('TEST_DSN'),'username'=>getenv('TEST_DB_USER'),'password'=>getenv('TEST_DB_PASSWORD')]);
if($db->query('SELECT DATABASE()')->fetchColumn()!=='sm_test')throw new RuntimeException('Unexpected database');
function ck(bool $ok):void{if(!$ok)throw new RuntimeException('User check failed');}
$org=(int)$db->query('SELECT id FROM organizations LIMIT 1')->fetchColumn();
$admin=(int)$db->query('SELECT id FROM users LIMIT 1')->fetchColumn();
$id=U::create($db,$org,'advisor@example.invalid','CI-only-password-456!','advisor');
ck($id>0);ck(S::hasRole($db,$id,'advisor'));ck(!S::hasRole($db,$id,'administrator'));
ck(count(U::list($db,$org))===2);ck(U::list($db,0)===[]);
ck(!U::setActive($db,0,$id,false));ck(U::setActive($db,$org,$id,false));ck(!S::hasRole($db,$id,'advisor'));
ck(U::setActive($db,$org,$id,true));ck(S::hasRole($db,$id,'advisor'));
try{U::setActive($db,$org,$admin,false);throw new LogicException('Last administrator disabled');}catch(RuntimeException $e){ck($e->getMessage()==='Last administrator protection');}
echo "User management checks PASS\n";
