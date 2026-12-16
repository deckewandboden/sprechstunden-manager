<?php
declare(strict_types=1);
require dirname(__DIR__).'/app/bootstrap.php';
require dirname(__DIR__).'/app/AdminController.php';
use SprechstundenManager\AdminController as A;
$db=SprechstundenManager\database(['dsn'=>getenv('TEST_DSN'),'username'=>getenv('TEST_DB_USER'),'password'=>getenv('TEST_DB_PASSWORD')]);
if($db->query('SELECT DATABASE()')->fetchColumn()!=='sm_test')throw new RuntimeException('Unexpected database');
$admin=$db->query("SELECT id,organization_id,email FROM users WHERE email='admin@example.invalid'")->fetch();
foreach(A::pages() as $page=>$label){$html=A::render($db,$admin,$page);if(!str_contains($html,$label)||!str_contains($html,'Abmelden'))throw new RuntimeException('Page failed: '.$page);}
$advisor=$db->query("SELECT id,organization_id,email FROM users WHERE email='advisor@example.invalid'")->fetch();
try{A::render($db,$advisor,'users');throw new LogicException('Unauthorized page accepted');}catch(RuntimeException $e){if($e->getMessage()!=='Access denied')throw $e;}
try{A::render($db,$admin,'unknown');throw new LogicException('Unknown page accepted');}catch(InvalidArgumentException $e){}
echo "Admin controller checks PASS\n";
