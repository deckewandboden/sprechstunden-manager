<?php
declare(strict_types=1);
namespace SprechstundenManager;
final class StaleGraphConfiguration extends \InvalidArgumentException {}
final class Config {
    public static function load(string $path): array {
        if (!is_file($path) || is_link($path)) throw new \RuntimeException('Configuration unavailable');
        $raw = file_get_contents($path);
        if ($raw === false) throw new \RuntimeException('Configuration unreadable');
        $config = json_decode($raw,true,512,JSON_THROW_ON_ERROR);
        if (!is_array($config)) throw new \RuntimeException('Invalid configuration');
        self::validate($config);
        return $config;
    }
    public static function validate(array $config): void {
        foreach (['dsn','username','password'] as $key) {
            if (!isset($config['database'][$key]) || !is_string($config['database'][$key])) throw new \InvalidArgumentException('Invalid database configuration');
        }
        if (!str_starts_with($config['database']['dsn'],'mysql:')) throw new \InvalidArgumentException('Invalid database driver');
        if(array_key_exists('security',$config)&&(!is_array($config['security'])||(array_key_exists('require_admin_mfa',$config['security'])&&!is_bool($config['security']['require_admin_mfa']))))throw new \InvalidArgumentException('Invalid security policy');
    }
    /** Called under the organization lock. Atomic rename preserves the original on write failure. */
    public static function replaceGraph(string $path,mixed $expected,array $graph):void {
        $config=self::load($path);
        if(($config['graph']??null)!==$expected)throw new StaleGraphConfiguration('Graph-Konfiguration zwischenzeitlich geändert. Seite neu laden.');
        $original=$config;$config['graph']=$graph;self::validate($config);
        $data=json_encode($config,JSON_THROW_ON_ERROR|JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE);
        $dir=dirname($path);$temp=$dir.'/.config-'.bin2hex(random_bytes(16)).'.tmp';
        $old=umask(0077);
        try{$handle=@fopen($temp,'xb');}finally{umask($old);}
        if($handle===false)throw new \InvalidArgumentException('Private Konfiguration ist nicht schreibbar. Dateirechte auf dem Webspace prüfen.');
        try{
            if(!@chmod($temp,0600)||fwrite($handle,$data)!==strlen($data)||!fflush($handle))throw new \InvalidArgumentException('Private Konfiguration konnte nicht vollständig gespeichert werden.');
            if(function_exists('fsync')&&!fsync($handle))throw new \InvalidArgumentException('Private Konfiguration konnte nicht gesichert werden.');
            fclose($handle);$handle=null;
            if(is_link($path)||self::load($path)!==$original)throw new StaleGraphConfiguration('Private Konfiguration wurde zwischenzeitlich geändert. Seite neu laden.');
            if(!@rename($temp,$path))throw new \InvalidArgumentException('Private Konfiguration konnte nicht ersetzt werden. Dateirechte prüfen.');
        }finally{
            if(is_resource($handle))fclose($handle);
            if(is_file($temp))@unlink($temp);
        }
    }
    public static function create(string $path,array $config): void {
        self::validate($config);
        $data = json_encode($config,JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT);
        $old = umask(0077);
        try { $handle = @fopen($path,'xb'); } finally { umask($old); }
        if ($handle === false) throw new \RuntimeException('Configuration already exists or cannot be created');
        try {
            if (fwrite($handle,$data) !== strlen($data) || !fflush($handle)) throw new \RuntimeException('Configuration write failed');
        } catch (\Throwable $e) {
            fclose($handle);
            unlink($path);
            throw $e;
        }
        fclose($handle);
    }
}
