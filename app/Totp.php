<?php
declare(strict_types=1);
namespace SprechstundenManager;
/** RFC 6238, HMAC-SHA1, 6 digits, 30-second step, one adjacent step. */
final class Totp {
    private const ALPHABET='ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
    public static function encode(string $bytes):string {
        $out='';$buffer=0;$bits=0;
        foreach(str_split($bytes) as $char){
            $buffer=($buffer<<8)|ord($char);$bits+=8;
            while($bits>=5){$bits-=5;$out.=self::ALPHABET[($buffer>>$bits)&31];}
            $buffer&=(1<<$bits)-1;
        }
        if($bits)$out.=self::ALPHABET[($buffer<<(5-$bits))&31];
        return $out;
    }
    public static function decode(string $secret):string {
        if(!preg_match('/^[A-Z2-7]{32}$/D',$secret))throw new \InvalidArgumentException('Ungültiger Authenticator-Schlüssel.');
        $out='';$buffer=0;$bits=0;
        foreach(str_split($secret) as $char){
            $buffer=($buffer<<5)|strpos(self::ALPHABET,$char);$bits+=5;
            if($bits>=8){$bits-=8;$out.=chr(($buffer>>$bits)&255);$buffer&=(1<<$bits)-1;}
        }
        if(strlen($out)!==20)throw new \InvalidArgumentException('Ungültiger Authenticator-Schlüssel.');
        return $out;
    }
    public static function secret():string{return self::encode(random_bytes(20));}
    public static function code(string $secret,int $counter,int $digits=6):string {
        if($counter<0||!in_array($digits,[6,8],true))throw new \InvalidArgumentException('Ungültiger Zähler.');
        $hash=hash_hmac('sha1',pack('N2',intdiv($counter,4294967296),$counter%4294967296),self::decode($secret),true);
        $offset=ord($hash[19])&15;
        $value=unpack('N',substr($hash,$offset,4))[1]&0x7fffffff;
        return str_pad((string)($value%(10**$digits)),$digits,'0',STR_PAD_LEFT);
    }
    public static function match(string $secret,string $code,int $now,int $last=-1):?int {
        if(!preg_match('/^[0-9]{6}$/D',$code))return null;
        $step=intdiv($now,30);
        foreach([$step,$step-1,$step+1] as $c)if($c>=0&&$c>$last&&hash_equals(self::code($secret,$c),$code))return $c;
        return null;
    }
}
