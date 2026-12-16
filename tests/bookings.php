<?php
declare(strict_types=1);
require dirname(__DIR__).'/app/bootstrap.php';
require dirname(__DIR__).'/app/Bookings.php';
use SprechstundenManager\Bookings;
$db=SprechstundenManager\database(['dsn'=>getenv('TEST_DSN'),'username'=>getenv('TEST_DB_USER'),'password'=>getenv('TEST_DB_PASSWORD')]);
if ($db->query('SELECT DATABASE()')->fetchColumn()!=='sm_test') throw new RuntimeException('Unexpected database');
$slot=$db->query("SELECT id,organization_id FROM consultation_slots WHERE status='open' ORDER BY id LIMIT 1")->fetch();
$org=(int)$slot['organization_id'];
$db->prepare('INSERT INTO contacts (organization_id,email,display_name) VALUES (?,?,?)')->execute([$org,'visitor@example.invalid','Test visitor']);
$contact=(int)$db->lastInsertId();
Bookings::create($db,$org,(int)$slot['id'],$contact);
$blocked=false;
try { Bookings::create($db,$org,(int)$slot['id'],$contact); }
catch (RuntimeException $e) { $blocked=$e->getMessage()==='Slot unavailable'; }
if (!$blocked || (int)$db->query('SELECT COUNT(*) FROM bookings')->fetchColumn()!==1) throw new RuntimeException('Duplicate booking check failed');
echo "Booking smoke test PASS\n";
