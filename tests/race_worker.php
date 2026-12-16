<?php
declare(strict_types=1);
require dirname(__DIR__).'/app/bootstrap.php';
require dirname(__DIR__).'/app/PortalStore.php';
use SprechstundenManager\PortalStore;
if(PHP_SAPI!=='cli'||$argc!==5)exit(4);
$db=SprechstundenManager\database(['dsn'=>getenv('TEST_DSN'),'username'=>getenv('TEST_DB_USER'),'password'=>getenv('TEST_DB_PASSWORD')]);
if($db->query('SELECT DATABASE()')->fetchColumn()!=='sm_test')exit(4);
try{
    $s=new PortalStore($db,(int)$argv[1]);$s->book((int)$argv[2],(int)$argv[3],$argv[4],'Concurrency test');
    exit(0);
}catch(InvalidArgumentException){exit(2);}catch(Throwable){exit(3);}
