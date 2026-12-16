<?php
declare(strict_types=1);
use SprechstundenManager\{Config,PortalStore,PasswordRecovery};
require dirname(__DIR__).'/app/bootstrap.php';
require dirname(__DIR__).'/app/PortalStore.php';
require dirname(__DIR__).'/app/PasswordRecovery.php';
if(PHP_SAPI!=='cli'){http_response_code(403);exit(1);}
try{
    if(count($argv)!==4||!in_array($argv[1],['--issue-reset','--clear-mfa'],true)||$argv[3]!=='--confirmed-owner'){
        fwrite(STDERR,"Usage: php bin/account-recovery.php --issue-reset|--clear-mfa account@example.invalid --confirmed-owner\n");exit(2);
    }
    $db=\SprechstundenManager\database(Config::load(dirname(__DIR__).'/private/config.json')['database']);
    $orgs=$db->query('SELECT id FROM organizations LIMIT 2')->fetchAll();if(count($orgs)!==1)throw new RuntimeException('Unexpected organization count');
    $s=new PortalStore($db,(int)$orgs[0]['id']);
    $u=$s->one('SELECT id FROM users WHERE organization_id=? AND email=? AND active=1',[$s->org,strtolower(trim($argv[2]))]);
    if(!$u)throw new InvalidArgumentException('Active account not found');
    $recovery=new PasswordRecovery($s);
    if($argv[1]==='--issue-reset'){
        // Output on the protected operator terminal only; never in an application log.
        echo "Einmalcode (30 Minuten): ".$recovery->issueOperator((int)$u['id']).PHP_EOL;
    }else{$recovery->clearOperator((int)$u['id']);echo "Mehrfaktor-Anmeldung und bestehende Sitzungen widerrufen. Neue Einrichtung erforderlich.".PHP_EOL;}
}catch(Throwable){fwrite(STDERR,"Wiederherstellung fehlgeschlagen. Konfiguration, Konto und Optionen prüfen.\n");exit(1);}
