<?php
declare(strict_types=1);
use SprechstundenManager\{Config,SmtpProbe,SmtpFailure};
if(PHP_SAPI!=='cli')exit(1);
require dirname(__DIR__).'/app/Config.php';
require dirname(__DIR__).'/app/SmtpProbe.php';
try{
    $config=Config::load(dirname(__DIR__).'/private/config.json');
    SmtpProbe::execute($config,in_array('--approved-test',$argv,true));
    echo "Synthetischer SMTP-Test angenommen.\n";
}catch(SmtpFailure $e){fwrite(STDERR,"SMTP-Test: ".$e->getMessage().PHP_EOL);exit(1);}
catch(Throwable){fwrite(STDERR,"SMTP-Test: Konfiguration oder Verbindung ungültig.\n");exit(1);}
