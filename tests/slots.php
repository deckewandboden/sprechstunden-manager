<?php
declare(strict_types=1);
require dirname(__DIR__).'/app/bootstrap.php';
require dirname(__DIR__).'/app/Slots.php';
use SprechstundenManager\Slots;
$db=SprechstundenManager\database(['dsn'=>getenv('TEST_DSN'),'username'=>getenv('TEST_DB_USER'),'password'=>getenv('TEST_DB_PASSWORD')]);
if ($db->query('SELECT DATABASE()')->fetchColumn()!=='sm_test') throw new RuntimeException('Unexpected database');
$user=$db->query('SELECT id,organization_id FROM users LIMIT 1')->fetch();
$org=(int)$user['organization_id']; $advisor=(int)$user['id'];
$db->prepare('INSERT INTO consultation_types (organization_id,name,duration_minutes) VALUES (?,?,?)')->execute([$org,'Test consultation',30]);
$type=(int)$db->lastInsertId();
$start=new DateTimeImmutable('2030-01-01T10:00:00+01:00');
$end=$start->modify('+30 minutes');
$id=Slots::create($db,$org,$type,$advisor,$start,$end);
$q=$db->prepare('SELECT starts_at FROM consultation_slots WHERE id=?');
$q->execute([$id]);
if ($q->fetchColumn()!=='2030-01-01 09:00:00') throw new RuntimeException('UTC conversion failed');
$blocked=false;
try { Slots::create($db,$org,$type,$advisor,$start->modify('+15 minutes'),$end->modify('+15 minutes')); }
catch (RuntimeException $e) { $blocked=$e->getMessage()==='Overlapping slot'; }
if (!$blocked) throw new RuntimeException('Overlap accepted');
Slots::create($db,$org,$type,$advisor,$end,$end->modify('+30 minutes'));
if ((int)$db->query('SELECT COUNT(*) FROM consultation_slots')->fetchColumn()!==2) throw new RuntimeException('Unexpected slot count');
echo "Slot smoke test PASS\n";
