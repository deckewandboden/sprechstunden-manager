<?php
declare(strict_types=1);
namespace SM;
if(PHP_SAPI!=='cli'){http_response_code(403);exit(1);}
foreach(['Core','Install','Users','Schedule','Domain','Graph','GraphWorker'] as $f)require __DIR__.'/../app/'.$f.'.php';
try{$p=db(getConfig());if((string)scalar($p,'SELECT MAX(version) FROM sm_migrations')!==SCHEMA)throw new \RuntimeException('Schema');echo 'Graph-Aufträge verarbeitet: '.graphWorker($p)."\n";}catch(\Throwable){fwrite(STDERR,"Graph-Aufträge nicht verarbeitbar. Systemstatus prüfen.\n");exit(1);}
