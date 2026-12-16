<?php
declare(strict_types=1);
use SprechstundenManager\{Config,PortalStore,WorkerMonitor};
require dirname(__DIR__).'/app/bootstrap.php';
require dirname(__DIR__).'/app/Config.php';
require dirname(__DIR__).'/app/PortalStore.php';
require dirname(__DIR__).'/app/WorkerMonitor.php';
if(PHP_SAPI!=='cli')exit(1);
try {
    $cfg=Config::load(dirname(__DIR__).'/private/config.json');
    $db=\SprechstundenManager\database($cfg['database']);
    $ids=$db->query('SELECT id FROM organizations LIMIT 2')->fetchAll(PDO::FETCH_COLUMN);
    if(count($ids)!==1)throw new RuntimeException('Invalid installation');
    $store=new PortalStore($db,(int)$ids[0]);
    $count=(new WorkerMonitor($store))->run('cron');
    echo $store->enabled('reminders')?'Test jobs: '.$count.PHP_EOL:"Reminders disabled\n";
}catch(Throwable $e){fwrite(STDERR,"Job processing failed\n");exit(1);}
