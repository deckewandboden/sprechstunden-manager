<?php
declare(strict_types=1);
use SprechstundenManager\{Config,Migrator};
if(PHP_SAPI!=='cli')exit(1);
// Run this before loading application code. It reads only the distribution
// manifest and program directories, never private data or a database.
if($argv===[$argv[0],'--check-files']){
    $root=dirname(__DIR__);
    $manifest=$root.'/SHA256SUMS';
    $dirs=['app','bin','database','public'];
    $expected=[];$problems=0;
    $issue=static function(string $reason,string $name)use(&$problems):void{
        ++$problems;fwrite(STDERR,$reason.' '.json_encode($name,JSON_INVALID_UTF8_SUBSTITUTE|JSON_UNESCAPED_SLASHES).PHP_EOL);
    };
    try{
        if(is_link($manifest)||!is_file($manifest)||!is_readable($manifest))throw new RuntimeException();
        foreach(file($manifest,FILE_IGNORE_NEW_LINES)?:[] as $line){
            if(!preg_match('/\A([a-f0-9]{64})  (.+)\z/D',$line,$m))throw new RuntimeException();
            $name=$m[2];
            if(!in_array(explode('/',$name,2)[0],$dirs,true))continue;
            if(isset($expected[$name]))throw new RuntimeException();
            $expected[$name]=$m[1];
        }
        foreach(['public/index.php','public/.htaccess','app/bootstrap.php','bin/update.php','database/migrations/001_core.sql'] as $required){
            if(!isset($expected[$required]))throw new RuntimeException();
        }
        $count=count($expected);
        foreach($dirs as $dir){
            $path=$root.'/'.$dir;
            if(is_link($path)||!is_dir($path))throw new RuntimeException();
            $nodes=new RecursiveIteratorIterator(new RecursiveDirectoryIterator($path,FilesystemIterator::SKIP_DOTS),RecursiveIteratorIterator::SELF_FIRST);
            foreach($nodes as $node){
                $name=str_replace(DIRECTORY_SEPARATOR,'/',substr($node->getPathname(),strlen($root)+1));
                if($node->isLink()){$issue('Verknüpfung prüfen:',$name);continue;}
                if($node->isDir())continue;
                if(!isset($expected[$name])){$issue('Zusätzliche Datei prüfen:',$name);continue;}
                if(!$node->isFile()||!$node->isReadable()||hash_file('sha256',$node->getPathname())!==$expected[$name])$issue('Datei abweichend:',$name);
                unset($expected[$name]);
            }
        }
        foreach(array_keys($expected) as $name)$issue('Datei fehlt:',$name);
        if($problems)exit(1);
        echo $count." Programmdateien entsprechen dem ZIP. Keine Änderungen durchgeführt.\n";
        exit(0);
    }catch(Throwable $e){fwrite(STDERR,"Dateiprüfung nicht möglich. SHA256SUMS und Programmordner prüfen.\n");exit(1);}
}
require dirname(__DIR__).'/app/bootstrap.php';
require dirname(__DIR__).'/app/Config.php';
require dirname(__DIR__).'/app/Migrator.php';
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
