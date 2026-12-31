<?php
declare(strict_types=1);
use SprechstundenManager\{Config,PortalStore,WorkerMonitor,GraphAvailability,OpenSessionAttendance,Migrator,DeliveryQueue,SmtpProbe,GraphCalendarWriter,OpenSessionGraphSync,MessageOutbox,BookingGraphSync};
require dirname(__DIR__).'/app/bootstrap.php';
require dirname(__DIR__).'/app/Config.php';
require dirname(__DIR__).'/app/PortalStore.php';
require dirname(__DIR__).'/app/WorkerMonitor.php';
require dirname(__DIR__).'/app/OpenSessionAttendance.php';
require_once dirname(__DIR__).'/app/Migrator.php';
if(PHP_SAPI!=='cli')exit(1);
try {
    $path=dirname(__DIR__).'/private/config.json';
    $cfg=Config::load($path);
    $db=\SprechstundenManager\database($cfg['database']);
    if(Migrator::pending($db))throw new RuntimeException('Pending database migration');
    $ids=$db->query('SELECT id FROM organizations LIMIT 2')->fetchAll(PDO::FETCH_COLUMN);
    if(count($ids)!==1)throw new RuntimeException('Invalid installation');
    $store=new PortalStore($db,(int)$ids[0],null,null,$path);
    $failed=false;
    try{
        if(GraphCalendarWriter::bookingEnabled($cfg)){
            $b=(new BookingGraphSync($store,new GraphCalendarWriter($cfg)))->run();
            echo 'Booking Graph: '.$b['synced'].' synchronized, '.$b['deleted'].' removed, '.$b['failed']." failed or unconfirmed\n";
            if($b['failed']>0)$failed=true;
        }
    }catch(Throwable $e){fwrite(STDERR,"Booking Graph synchronization failed\n");$failed=true;}
    try{
        if(SmtpProbe::deliverySettings($cfg)){
            $sent=0;(new WorkerMonitor($store))->run('cron',function()use($store,$cfg,&$sent){$sent=(new DeliveryQueue($store))->dispatch($cfg);return 0;});$sent+=(new MessageOutbox($store))->dispatch($cfg);echo 'SMTP accepted: '.$sent.PHP_EOL;
        }else{
            $count=(new WorkerMonitor($store))->run('cron');
            echo $store->enabled('reminders')?'Test jobs: '.$count.PHP_EOL:"Reminders disabled\n";
        }
    }catch(Throwable $e){fwrite(STDERR,"Reminder processing failed\n");$failed=true;}
    try{
        if(GraphCalendarWriter::enabled($cfg)){
            $graphResult=(new OpenSessionGraphSync($store,new GraphCalendarWriter($cfg)))->run();
            echo 'Graph: '.$graphResult['synced'].' synchronized, '.$graphResult['deleted'].' removed, '.$graphResult['failed']." failed or unconfirmed\n";
            if($graphResult['failed']>0)$failed=true;
        }
    }catch(Throwable $e){fwrite(STDERR,"Graph synchronization failed\n");$failed=true;}
    try{
        $archive=new PortalStore($db,(int)$ids[0],null,GraphAvailability::forPortal($cfg),$path);
        $result=(new OpenSessionAttendance($archive))->run();
        echo 'Attendance archive: '.$result['imported'].' imported, '.$result['pending']." pending\n";
    }catch(Throwable $e){fwrite(STDERR,"Attendance processing failed\n");$failed=true;}
    try{
        $counts=(new \SprechstundenManager\PrivacyRetention($store))->automatic();
        if($counts)echo 'Retention: '.array_sum($counts)." processed\n";
    }catch(Throwable $e){fwrite(STDERR,"Retention processing failed\n");$failed=true;}
    if($failed)exit(1);
}catch(Throwable $e){fwrite(STDERR,"Job processing failed\n");exit(1);}
