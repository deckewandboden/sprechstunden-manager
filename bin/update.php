<?php
declare(strict_types=1);
use SprechstundenManager\{Config,Migrator};
require dirname(__DIR__).'/app/bootstrap.php';
require dirname(__DIR__).'/app/Config.php';
require dirname(__DIR__).'/app/Migrator.php';
if(PHP_SAPI!=='cli')exit(1);
$check=$argv===[$argv[0],'--check'];
if(!$check&&$argv!==[$argv[0],'--backup-confirmed']){fwrite(STDERR,"Backup first; pass --backup-confirmed only after a verified backup.\n");exit(1);}
try {
    $config=Config::load(dirname(__DIR__).'/private/config.json');
    $db=\SprechstundenManager\database($config['database']);
    if($check){
        $pending=Migrator::checkUpgrade($db);
        echo 'Bestehende Installation erkannt. Ausstehende Migrationen: '.count($pending).PHP_EOL;
        foreach($pending as $file)echo basename($file).PHP_EOL;
        echo "Keine Änderungen durchgeführt.\n";
        exit(0);
    }
    Migrator::apply($db,true);
    require_once dirname(__DIR__).'/app/PortalImages.php';
    \SprechstundenManager\PortalImages::upgrade($db);
    echo "Migrations applied\n";
}catch(Throwable $e){if($check){fwrite(STDERR,"Vorprüfung fehlgeschlagen. Konfiguration, Datenbank, Organisation, Administrator, Migrationshistorie, private/mfa.key und private/uploads prüfen. Keine Änderungen durchgeführt.\n");exit(1);}fwrite(STDERR,"Migration failed; do not activate release. Restore verified backup if needed.\n");exit(1);}
