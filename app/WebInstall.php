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
            $config=['database'=>['dsn'=>"mysql:host=$host;port=$port;dbname=$name;charset=utf8mb4",'username'=>(string)($form['db_user']??''),'password'=>(string)($form['db_password']??'')],'mode'=>'staging','instance_key'=>bin2hex(random_bytes(32))];
            $db=database($config['database']);
            // Exclusive private config first; existing DB initialization is never overwritten.
            Config::create($configPath,$config);
            try {Installer::initialize($db,(string)($form['organization']??''),(string)($form['admin_email']??''),(string)($form['admin_password']??''));}
            catch(\Throwable $e){unlink($configPath);throw $e;}
            @unlink($keyPath);
        }finally{flock($lock,LOCK_UN);fclose($lock);}
    }
    public static function form(string $error=''):string {
        $fields=['setup_key'=>['Installationsschlüssel','password'],'db_host'=>['Datenbankserver','text'],'db_port'=>['Port','number'],'db_name'=>['Datenbankname','text'],'db_user'=>['Datenbankbenutzer','text'],'db_password'=>['Datenbankpasswort','password'],'organization'=>['Organisation','text'],'admin_email'=>['Administrator-E-Mail','email'],'admin_password'=>['Administrator-Passwort (mind. 14 Zeichen)','password'],'confirm_password'=>['Passwort bestätigen','password']];
        $html='<div class="panel"><p>Einrichtung einer separaten Staging-Installation mit leerer Datenbank. Kein E-Mail-Versand.</p>'.($error?'<p role="alert" class="error">'.PortalView::e($error).'</p>':'').'<form method="post"><input type="hidden" name="action" value="install"><input type="hidden" name="csrf" value="'.PortalView::e(Security::csrf()).'">';
        foreach($fields as $name=>[$label,$type]){$html.='<label>'.PortalView::e($label).'<input name="'.$name.'" type="'.$type.'"'.($name==='db_port'?' value="3306"':'').' required autocomplete="off"></label>';}
        return PortalView::shell('Installation',$html.'<button>Installation starten</button></form></div>');
    }
}
