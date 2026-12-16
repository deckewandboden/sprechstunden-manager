<?php
declare(strict_types=1);
require dirname(__DIR__).'/app/bootstrap.php';
require dirname(__DIR__).'/app/BookingManagement.php';
use SprechstundenManager\BookingManagement as B;
$db=SprechstundenManager\database(['dsn'=>getenv('TEST_DSN'),'username'=>getenv('TEST_DB_USER'),'password'=>getenv('TEST_DB_PASSWORD')]);
if($db->query('SELECT DATABASE()')->fetchColumn()!=='sm_test')throw new RuntimeException('Unexpected database');
function ck(bool $ok):void{if(!$ok)throw new RuntimeException('Booking management check failed');}
$org=(int)$db->query('SELECT id FROM organizations LIMIT 1')->fetchColumn();
$type=(int)$db->query('SELECT id FROM consultation_types LIMIT 1')->fetchColumn();
$b=B::list($db,$org);
ck(count($b)===1);
ck(B::list($db,0)===[]);
ck(B::list($db,$org,1,1)===[]);
$id=(int)$b[0]['id'];
ck(!B::cancel($db,0,$id,'Test'));
ck(B::cancel($db,$org,$id,'Test'));
ck(!B::cancel($db,$org,$id,'Repeat'));
ck(B::list($db,$org)[0]['status']==='cancelled');
ck((int)$db->query('SELECT COUNT(*) FROM booking_cancellations')->fetchColumn()===1);
$from=new DateTimeImmutable('2030-01-01T00:00:00Z');$to=$from->modify('+1 day');
ck(count(B::openSlots($db,$org,$type,$from,$to))===1);
ck(B::openSlots($db,0,$type,$from,$to)===[]);
echo "Booking management checks PASS\n";
