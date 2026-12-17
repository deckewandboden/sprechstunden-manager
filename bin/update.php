<?php
declare(strict_types=1);
use SprechstundenManager\{Config,Migrator};
require dirname(__DIR__).'/app/bootstrap.php';
require dirname(__DIR__).'/app/Config.php';
require dirname(__DIR__).'/app/Migrator.php';
if(PHP_SAPI!=='cli')exit(1);
if(!in_array('--backup-confirmed',$argv,true)){fwrite(STDERR,"Backup first; pass --backup-confirmed only after a verified backup.\n");exit(1);}
try {
    $config=Config::load(dirname(__DIR__).'/private/config.json');
    $db=\SprechstundenManager\database($config['database']);
    Migrator::apply($db);
    require_once dirname(__DIR__).'/app/PortalImages.php';
    \SprechstundenManager\PortalImages::upgrade($db);
    echo "Migrations applied\n";
}catch(Throwable $e){fwrite(STDERR,"Migration failed; do not activate release. Restore verified backup if needed.\n");exit(1);}
