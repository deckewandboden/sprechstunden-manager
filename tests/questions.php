<?php
declare(strict_types=1);
require dirname(__DIR__).'/app/bootstrap.php';
require dirname(__DIR__).'/app/Questions.php';
use SprechstundenManager\Questions;
$db=SprechstundenManager\database(['dsn'=>getenv('TEST_DSN'),'username'=>getenv('TEST_DB_USER'),'password'=>getenv('TEST_DB_PASSWORD')]);
if ($db->query('SELECT DATABASE()')->fetchColumn()!=='sm_test') throw new RuntimeException('Unexpected database');
$c=$db->query('SELECT id,organization_id FROM contacts LIMIT 1')->fetch();
$t=(int)$db->query('SELECT id FROM consultation_types LIMIT 1')->fetchColumn();
$id=Questions::create($db,(int)$c['organization_id'],(int)$c['id'],$t,'Test','Test question');
if ($id<1) throw new RuntimeException('Question missing');
try { Questions::create($db,0,(int)$c['id'],$t,'Test','Test question'); throw new LogicException('Cross organization accepted'); } catch (RuntimeException $e) { if ($e->getMessage()!=='Contact or consultation type unavailable') throw $e; }
echo "Question smoke test PASS\n";
