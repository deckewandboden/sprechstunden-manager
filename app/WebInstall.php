<?php
declare(strict_types=1);
namespace SprechstundenManager;
require_once __DIR__.'/Installer.php';
require_once __DIR__.'/Config.php';
require_once __DIR__.'/PortalView.php';
final class WebInstall {
    public static function install(string $dir,array $form):void {
        foreach($form as $value)if(!is_string($value))throw new \InvalidArgumentException('Ungültige Eingabe.');
        $keyPath=$dir.'/setup.key';$configPath=$dir.'/config.json';
        $lock=fopen($dir.'/install.lock','c');
        if(!$lock || !flock($lock,LOCK_EX|LOCK_NB))throw new \RuntimeException('Installation läuft bereits.');
        try {
            if(file_exists($configPath)||!is_file($keyPath)||is_link($keyPath))throw new \RuntimeException('Installation gesperrt.');
            $key=trim((string)file_get_contents($keyPath));
            if(strlen($key)<32||!hash_equals($key,(string)($form['setup_key']??'')))throw new \InvalidArgumentException('Installationsschlüssel ungültig.');
            $host=(string)($form['db_host']??'');$name=(string)($form['db_name']??'');$port=filter_var($form['db_port']??3306,FILTER_VALIDATE_INT,['options'=>['min_range'=>1,'max_range'=>65535]]);
            if(!preg_match('/^[A-Za-z0-9.:-]{1,253}$/D',$host)||!preg_match('/^[A-Za-z0-9_-]{1,64}$/D',$name)||$port===false)throw new \InvalidArgumentException('Datenbankparameter ungültig.');
            if(($form['admin_password']??'')!==($form['confirm_password']??null))throw new \InvalidArgumentException('Passwörter stimmen nicht überein.');
            // Validate individual fields before any database connection or private-file write.
            try{$organization=ContactInput::name((string)($form['organization']??''));}
            catch(\InvalidArgumentException){throw new \InvalidArgumentException('Organisation: Bitte einen gültigen Namen (1–190 Zeichen ohne Steuerzeichen) eingeben.');}
            try{$email=ContactInput::email((string)($form['admin_email']??''));}
            catch(\InvalidArgumentException){throw new \InvalidArgumentException('Administrator-E-Mail: Bitte eine gültige E-Mail-Adresse eingeben.');}
            $password=(string)($form['admin_password']??'');
            if(strlen($password)<14||strlen($password)>72||str_contains($password,"\0"))throw new \InvalidArgumentException('Administrator-Passwort: 14–72 Byte ohne Nullzeichen erforderlich.');
            $config=['database'=>['dsn'=>"mysql:host=$host;port=$port;dbname=$name;charset=utf8mb4",'username'=>(string)($form['db_user']??''),'password'=>(string)($form['db_password']??'')],'mode'=>'staging','instance_key'=>bin2hex(random_bytes(32))];
            $db=null;$step='Datenbankverbindung';
            try{
                $db=database($config['database']);
                $step='Private Konfigurationsdatei';
                Config::create($configPath,$config);
                $step='Datenbankinitialisierung';
                try {Installer::initialize($db,$organization,$email,$password);}
                catch(\Throwable $e){@unlink($configPath);throw $e;}
                @unlink($keyPath);
            }catch(\Throwable $e){
                // Only reached after correct setup key. Do not expose SQL, raw messages,
                // paths, server names, identifiers supplied by the user or credentials.
                throw new \InvalidArgumentException(self::diagnostic($step,$e,$db),0,$e);
            }
        }finally{flock($lock,LOCK_UN);fclose($lock);}
    }
    private static function diagnostic(string $step,\Throwable $e,?\PDO $db):string {
        $parts=['Installation fehlgeschlagen: '.$step.'.'];
        if($e instanceof \PDOException){
            $info=$e->errorInfo??[];$state=(string)($info[0]??$e->getCode());$driver=(string)($info[1]??'');
            if(preg_match('/^[A-Z0-9]{5}$/D',$state))$parts[]='SQLSTATE '.$state.'.';
            if(preg_match('/^[0-9]{1,6}$/D',$driver))$parts[]='Datenbankfehler '.$driver.'.';
        }else{
            $reason=match($e->getMessage()){
                'Installation lock unavailable'=>'Installationssperre nicht verfügbar.',
                'Migration lock unavailable'=>'Migrationssperre nicht verfügbar.',
                'Installation already initialized'=>'Datenbank bereits eingerichtet. Nicht löschen oder erneut initialisieren.',
                'Configuration already exists or cannot be created'=>'Private Datei konnte nicht exklusiv angelegt werden.',
                'Configuration write failed'=>'Private Datei konnte nicht geschrieben werden.',
                'No migrations found'=>'Migrationsdateien fehlen.',
                'Unknown applied migration'=>'Unbekannte bereits angewandte Migration.',
                'Migration unreadable'=>'Migrationsdatei nicht lesbar.',
                'Applied migration checksum mismatch'=>'Prüfsumme einer bereits angewandten Migration weicht ab.',
                default=>'Interner Installationsfehler.'
            };
            $parts[]=$reason;
        }
        if($db!==null&&$step==='Datenbankinitialisierung'){
            try{
                $last=$db->query('SELECT version FROM schema_migrations ORDER BY version DESC LIMIT 1')->fetchColumn();
                $parts[]=is_string($last)&&preg_match('/^[0-9]{3}_[a-z0-9_]+\.sql$/D',$last)?'Letzte bestätigte Migration: '.$last.'.':'Keine bestätigte Migration.';
            }catch(\Throwable){$parts[]='Migrationsstatus nicht verfügbar.';}
            try{
                $present=(int)$db->query('SELECT COUNT(*) FROM organizations')->fetchColumn()>0;
                if($present)$parts[]='Organisation vorhanden; nicht erneut initialisieren.';
            }catch(\Throwable){}
        }
        return implode(' ',$parts);
    }
    public static function form(string $error=''):string {
        $field=static function(string $name,string $label,string $type='text',string $attributes=''):string {
            return '<label>'.PortalView::e($label).'<input name="'.$name.'" type="'.$type.'" required '.$attributes.'></label>';
        };
        $html='<form method="post" class="form installation-form"><input type="hidden" name="action" value="install"><input type="hidden" name="csrf" value="'.PortalView::e(Security::csrf()).'">'
            .'<fieldset><legend>Installationsschlüssel</legend>'.$field('setup_key','Installationsschlüssel','password','autocomplete="off"').'</fieldset>'
            .'<fieldset><legend>Datenbank (MariaDB)</legend><div class="installation-grid">'
            .$field('db_host','Datenbankserver','text','autocomplete="off"')
            .$field('db_port','Port','number','value="3306" min="1" max="65535"')
            .$field('db_name','Datenbankname','text','autocomplete="off"')
            .$field('db_user','Datenbankbenutzer','text','autocomplete="off"')
            .'<div class="installation-wide">'.$field('db_password','Datenbankpasswort','password','autocomplete="off"').'</div>'
            .'</div></fieldset>'
            .'<fieldset><legend>Organisation und Administrator</legend><div class="installation-grid">'
            .$field('organization','Organisation','text','autocomplete="organization"')
            .$field('admin_email','Administrator-E-Mail','email','autocomplete="email"')
            .$field('admin_password','Administrator-Passwort','password','autocomplete="new-password" aria-describedby="installation-password-help"')
            .$field('confirm_password','Passwort bestätigen','password','autocomplete="new-password"')
            .'<p class="installation-wide installation-hint" id="installation-password-help">14–72 UTF-8-Bytes ohne Nullzeichen. Beide Passwörter müssen übereinstimmen.</p><p class="installation-wide r52-field-error" data-password-error role="status" hidden></p>'
            .'</div></fieldset>'
            .'<div class="actions"><button type="submit">Installation starten</button></div></form>';
        return PortalView::auth('Installation',$html,null,$error,'Einrichtung einer separaten Staging-Installation mit leerer Datenbank. Kein E-Mail-Versand.');
    }
}
