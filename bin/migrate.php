<?php
declare(strict_types=1);
namespace SM;
if(PHP_SAPI!=='cli'||($argv[1]??'')!=='--backup-confirmed'){fwrite(STDERR,"Nur CLI. Vorher Datenbank und private Dateien sichern. Aufruf: php bin/migrate.php --backup-confirmed\n");exit(1);}
require __DIR__.'/../app/Core.php';require __DIR__.'/../app/Install.php';
try{$p=db(getConfig());$v=(string)scalar($p,'SELECT MAX(version) FROM sm_migrations');if(!in_array($v,['001','002',SCHEMA],true))throw new \RuntimeException('Schema');$lock='sm-migrate-'.substr(hash('sha256',getConfig()['database']),0,40);if((int)scalar($p,'SELECT GET_LOCK(?,5)',[$lock])!==1)throw new \RuntimeException('Sperre');try{migrate($p);}finally{scalar($p,'SELECT RELEASE_LOCK(?)',[$lock]);}echo 'Schema '.SCHEMA." bereit.\n";}catch(\Throwable){fwrite(STDERR,"Migration fehlgeschlagen. Keine weiteren Änderungen durchführen; Sicherung und Status prüfen.\n");exit(1);}
