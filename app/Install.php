<?php
declare(strict_types=1);
namespace SM;
use PDO;
use Throwable;
function checkEnvironment(): array {
    $errors=[];
    if(PHP_VERSION_ID<80200)$errors[]='PHP 8.2 oder neuer wird benötigt (empfohlen 8.3/8.4).';
    foreach(['pdo_mysql','mbstring','openssl','fileinfo','session'] as $x)if(!extension_loaded($x))$errors[]='PHP-Erweiterung fehlt: '.$x;
    $root=realpath($_SERVER['DOCUMENT_ROOT']??'');$private=realpath(ROOT);
    if($root===false||$private===false||$root!==realpath(ROOT.'/public'))$errors[]='Webroot muss auf das Unterverzeichnis public zeigen.';
    if(realpath(STORAGE)!==false&&$root!==false&&str_starts_with(realpath(STORAGE).DIRECTORY_SEPARATOR,$root.DIRECTORY_SEPARATOR))$errors[]='Das private storage-Verzeichnis liegt im Webroot.';
    if(!is_dir(STORAGE)||!is_writable(STORAGE))$errors[]='Privates Verzeichnis storage ist nicht beschreibbar.';
    if(!secureRequest()&&!localRequest())$errors[]='HTTPS ist erforderlich.';
    return $errors;
}
function migrate(PDO $p): void {
    // Migrations contain only controlled DDL, no semicolons in strings/comments.
    $files=glob(ROOT.'/migrations/*.sql');sort($files);
    foreach($files as $file){
        $version=substr(basename($file),0,3);
        $exists=scalar($p,"SELECT COUNT(*) FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name='sm_migrations'");
        if($exists&&scalar($p,'SELECT COUNT(*) FROM sm_migrations WHERE version=?',[$version]))continue;
        foreach(explode(';',(string)file_get_contents($file)) as $sql)if(trim($sql)!=='')$p->exec(trim($sql));
        run($p,'INSERT INTO sm_migrations(version) VALUES(?)',[$version]);
    }
}
function writePrivate(string $path,string $contents): void {
    if(is_file($path))throw new InputError('Konfiguration existiert bereits.');
    $temp=tempnam(STORAGE,'.private-');if($temp===false)throw new \RuntimeException('Konfigurationsdatei nicht schreibbar.');
    try{
        chmod($temp,0600);
        if(file_put_contents($temp,$contents,LOCK_EX)!==strlen($contents))throw new \RuntimeException('Konfigurationsdatei nicht schreibbar.');
        if(!rename($temp,$path))throw new \RuntimeException('Konfiguration konnte nicht aktiviert werden.');
    }finally{if(is_file($temp))unlink($temp);}
}
function install(array $a): void {
    if(checkEnvironment())throw new InputError('Bitte zuerst die Systemvoraussetzungen herstellen.');
    $lock=fopen(STORAGE.'/.install.lock','c');if($lock===false||!flock($lock,LOCK_EX|LOCK_NB))throw new InputError('Eine Einrichtung läuft bereits.');
    $p=null;$locked=false;$lockName='';
    try {
        if(is_file(CONFIG)||is_file(STORAGE.'/config.pending.json'))throw new Denied('Installation abgeschlossen oder unterbrochen. Bitte Konfiguration prüfen.');
        $key=is_file(SETUP_KEY)?trim((string)file_get_contents(SETUP_KEY)):'';
        if(!preg_match('/^[a-f0-9]{64}$/D',$key)||!hash_equals($key,text($a,'setup_key',64)))throw new Denied('Ungültiger Installationsschlüssel.');
        $org=text($a,'organization',180);
        $name=text($a,'admin_name',160);$mail=email($a,'admin_email');$pw=password($a);if($pw!==($a['confirm']??null))throw new InputError('Passwörter stimmen nicht überein.');
        // Check a private config file can be created before creating accounts.
        $c=['host'=>text($a,'host',190),'port'=>integer($a,'port',1,65535),'database'=>text($a,'database',64),'username'=>text($a,'db_user',128),'password'=>$a['db_password']??''];
        if(!is_string($c['password'])||strlen($c['password'])>512)throw new InputError('Datenbankpasswort ungültig.');
        $p=db($c);$lockName='sm-install-'.substr(hash('sha256',$c['database']),0,40);
        $locked=(int)scalar($p,'SELECT GET_LOCK(?,5)',[$lockName])===1;if(!$locked)throw new InputError('Datenbankinstallation läuft bereits.');
        $tables=rows($p,'SELECT TABLE_NAME AS table_name FROM information_schema.tables WHERE table_schema=DATABASE()');
        // Dedicated DB only. Never run DDL on a foreign application DB.
        $allowed=['sm_migrations','sm_settings','sm_users','sm_modules','sm_audit','sm_rate','sm_contacts','sm_types','sm_topics','sm_topics_types','sm_landingpages','sm_worktime','sm_absences','sm_closed_days','sm_sessions','sm_bookings','sm_questions','sm_reminders','sm_graph_config','sm_graph_accounts','sm_graph_jobs','sm_org_worktime','sm_worktime_modes','sm_calendar_periods','sm_series','sm_series_days'];
        foreach($tables as $t)if(!in_array($t['table_name'],$allowed,true))throw new InputError('Bitte eine eigene leere Datenbank verwenden.');
        if(in_array('sm_users',array_column($tables,'table_name'),true)&&(int)scalar($p,'SELECT COUNT(*) FROM sm_users')!==0)throw new InputError('Datenbank enthält bereits Benutzer. Keine Neuinstallation darüber möglich.');
        migrate($p);
        $p->beginTransaction();
        try{
            foreach(['organization'=>$org,'timezone'=>'Europe/Berlin','public_email'=>'','phone'=>'','website'=>'','imprint'=>'','privacy'=>'','calendar_lock'=>'1','accent'=>'#0054a6','logo'=>'','logo_dark'=>''] as $k=>$v)setSetting($p,$k,$v);
            foreach(moduleRegistry() as $code=>$entry)run($p,'INSERT INTO sm_modules(code,enabled) VALUES(?,1) ON DUPLICATE KEY UPDATE enabled=1',[$code]);
            run($p,"INSERT INTO sm_users(name,login_email,password_hash,role,bio) VALUES(?,?,?,'admin','')",[$name,$mail,password_hash($pw,PASSWORD_DEFAULT)]);
            $id=(int)$p->lastInsertId();audit($p,['id'=>$id,'name'=>$name],'installation',null,'created',['version'=>VERSION]);
            // Stage file outside webroot first; DB commit before public activation.
            writePrivate(STORAGE.'/config.pending.json',json_encode($c,JSON_PRETTY_PRINT|JSON_THROW_ON_ERROR));
            $p->commit();
        }catch(Throwable $e){if($p->inTransaction())$p->rollBack();if(is_file(STORAGE.'/config.pending.json'))unlink(STORAGE.'/config.pending.json');throw $e;}
        if(!rename(STORAGE.'/config.pending.json',CONFIG))throw new \RuntimeException('Einrichtung nicht aktiviert. Konfiguration manuell prüfen.');
        if(is_file(SETUP_KEY))unlink(SETUP_KEY);
    }finally{
        if($locked&&$p instanceof PDO)scalar($p,'SELECT RELEASE_LOCK(?)',[$lockName]);
        flock($lock,LOCK_UN);fclose($lock);
    }
}
function getConfig(): array {
    if(!is_file(CONFIG))throw new InputError('Installation fehlt.');
    $c=json_decode((string)file_get_contents(CONFIG),true,512,JSON_THROW_ON_ERROR);
    if(!is_array($c))throw new \RuntimeException('Konfigurationsfehler.');return $c;
}
