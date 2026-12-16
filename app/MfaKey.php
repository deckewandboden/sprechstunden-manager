<?php
declare(strict_types=1);
namespace SprechstundenManager;
/** Installation-scoped secret kept outside the web root and never included in release ZIPs. */
final class MfaKey {
    public static function path():string{return dirname(__DIR__).'/private/mfa.key';}
    public static function load(string $path,bool $create=false):string {
        if(is_link($path))throw new \RuntimeException('MFA key unavailable');
        if(!is_file($path)&&$create){
            $old=umask(0077);
            try{$f=@fopen($path,'xb');}finally{umask($old);}
            if($f!==false){
                try{if(fwrite($f,bin2hex(random_bytes(32)))!==64||!fflush($f))throw new \RuntimeException('MFA key write failed');}
                catch(\Throwable $e){fclose($f);@unlink($path);throw $e;}
                fclose($f);
            }
        }
        clearstatcache(true,$path);
        $raw=is_file($path)&&!is_link($path)&&(fileperms($path)&0077)===0?file_get_contents($path):false;
        if(!is_string($raw)||!preg_match('/^[a-f0-9]{64}$/D',$raw))throw new \RuntimeException('MFA key unavailable');
        return hex2bin($raw);
    }
    public static function seal(string $secret,int $id,string $key):string {
        $iv=random_bytes(12);$tag='';
        $out=openssl_encrypt($secret,'aes-256-gcm',$key,OPENSSL_RAW_DATA,$iv,$tag,'sm-mfa-v1:'.$id,16);
        if($out===false||strlen($tag)!==16)throw new \RuntimeException('MFA encryption failed');
        return $iv.$tag.$out;
    }
    public static function open(string $blob,int $id,string $key):string {
        if(strlen($blob)!==60)throw new \RuntimeException('MFA credential unavailable');
        $out=openssl_decrypt(substr($blob,28),'aes-256-gcm',$key,OPENSSL_RAW_DATA,substr($blob,0,12),substr($blob,12,16),'sm-mfa-v1:'.$id);
        if($out===false)throw new \RuntimeException('MFA credential unavailable');
        Totp::decode($out);return $out;
    }
}
