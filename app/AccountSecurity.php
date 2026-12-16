<?php
declare(strict_types=1);
namespace SprechstundenManager;
require_once __DIR__.'/Totp.php';
require_once __DIR__.'/MfaKey.php';
/** All credential changes serialize on the user row; MFA consumption also locks its credential. */
final class AccountSecurity {
    public function __construct(private PortalStore $s,private ?string $keyPath=null){}
    public static function enabled(\PDO $db,int $id):bool {
        $q=$db->prepare('SELECT 1 FROM user_mfa WHERE user_id=?');$q->execute([$id]);return (bool)$q->fetchColumn();
    }
    public static function remaining(\PDO $db,int $id):int {
        $q=$db->prepare('SELECT COUNT(*) FROM user_recovery_codes WHERE user_id=?');$q->execute([$id]);return (int)$q->fetchColumn();
    }
    public static function passwordHashLocked(\PDO $db,int $id):string {
        if(!$db->inTransaction())throw new \LogicException('Credential transaction required');
        $q=$db->prepare('SELECT password_hash FROM users WHERE id=? AND active=1 FOR UPDATE');$q->execute([$id]);
        $hash=$q->fetchColumn();if(!$hash)throw new \InvalidArgumentException('Anmeldung ungültig.');return $hash;
    }
    public static function passwordMatches(string $password,string $hash):bool {
        return strlen($password)<=72&&!str_contains($password,"\0")&&password_verify($password,$hash);
    }
    public static function verifySecondLocked(\PDO $db,int $id,string $code,?string $path=null,?int $now=null):bool {
        if(!$db->inTransaction())throw new \LogicException('Credential transaction required');
        $q=$db->prepare('SELECT encrypted_secret,last_counter FROM user_mfa WHERE user_id=? FOR UPDATE');$q->execute([$id]);$row=$q->fetch();
        if(!$row)return false;
        $code=trim($code);
        // High-entropy single-use recovery codes do not require the encryption key.
        if(preg_match('/^[a-fA-F0-9]{8}-[a-fA-F0-9]{8}$/D',$code)){
            $q=$db->prepare('DELETE FROM user_recovery_codes WHERE user_id=? AND code_hash=?');$q->execute([$id,hash('sha256',strtolower($code))]);return $q->rowCount()===1;
        }
        if(!preg_match('/^[0-9]{6}$/D',$code))return false;
        $secret=MfaKey::open($row['encrypted_secret'],$id,MfaKey::load($path??MfaKey::path()));
        $counter=Totp::match($secret,$code,$now??time(),(int)$row['last_counter']);
        if($counter===null)return false;
        $q=$db->prepare('UPDATE user_mfa SET last_counter=? WHERE user_id=? AND last_counter<?');$q->execute([$counter,$id,$counter]);return $q->rowCount()===1;
    }
    private function identity():int {
        $this->s->requireRole('administrator','advisor','editor','viewer');return $this->s->actor();
    }
    private function checkPassword(int $id,string $password):void {
        if(!self::passwordMatches($password,self::passwordHashLocked($this->s->db,$id)))throw new \InvalidArgumentException('Bisheriges Passwort stimmt nicht.');
    }
    private function checkCurrent(int $id,string $password,string $code):void {
        $this->checkPassword($id,$password);
        if(!self::verifySecondLocked($this->s->db,$id,$code,$this->keyPath))throw new \InvalidArgumentException('Zweitfaktor ungültig oder bereits verwendet.');
    }
    private function codes(int $id):array {
        $s=$this->s;$s->run('DELETE FROM user_recovery_codes WHERE user_id=?',[$id]);$codes=[];
        for($i=0;$i<10;$i++){
            $c=bin2hex(random_bytes(4)).'-'.bin2hex(random_bytes(4));
            $s->run('INSERT INTO user_recovery_codes(user_id,code_hash) VALUES(?,?)',[$id,hash('sha256',$c)]);$codes[]=$c;
        }
        return $codes;
    }
    public function begin(string $password):string {
        $id=$this->identity();
        return $this->s->transaction(function()use($id,$password){
            $this->checkPassword($id,$password);
            if(self::enabled($this->s->db,$id))throw new \InvalidArgumentException('Mehrfaktor-Anmeldung ist bereits aktiv.');
            return Totp::secret();
        });
    }
    public function enable(string $password,string $secret,string $code,?int $now=null):array {
        $s=$this->s;$id=$this->identity();$counter=Totp::match($secret,trim($code),$now??time());
        if($counter===null)throw new \InvalidArgumentException('Authenticator-Code ungültig.');
        return $s->transaction(function()use($s,$id,$password,$secret,$counter){
            $this->checkPassword($id,$password);
            if(self::enabled($s->db,$id))throw new \InvalidArgumentException('Mehrfaktor-Anmeldung ist bereits aktiv.');
            // Never replace a missing installation key while other encrypted credentials exist.
            $create=!$s->one('SELECT user_id FROM user_mfa LIMIT 1');
            $key=MfaKey::load($this->keyPath??MfaKey::path(),$create);
            $s->run('INSERT INTO user_mfa(user_id,encrypted_secret,last_counter) VALUES(?,?,?)',[$id,MfaKey::seal($secret,$id,$key),$counter]);
            $codes=$this->codes($id);PortalAuth::invalidate($s->db,$id);$s->audit('user.mfa_enabled','user',$id);return $codes;
        });
    }
    public function regenerate(string $password,string $code):array {
        $s=$this->s;$id=$this->identity();
        return $s->transaction(function()use($s,$id,$password,$code){
            $this->checkCurrent($id,$password,$code);$codes=$this->codes($id);
            PortalAuth::invalidate($s->db,$id);$s->audit('user.recovery_codes_replaced','user',$id);return $codes;
        });
    }
    public function disable(string $password,string $code):void {
        $s=$this->s;$id=$this->identity();
        if(!empty($s->user['mfa_required_policy']))throw new PortalDenied('Mehrfaktor-Anmeldung ist für Administratoren verpflichtend.');
        $s->transaction(function()use($s,$id,$password,$code){
            $this->checkCurrent($id,$password,$code);
            self::clearLocked($s,$id);$s->audit('user.mfa_disabled','user',$id);
        });
    }
    public static function clearLocked(PortalStore $s,int $id):void {
        self::passwordHashLocked($s->db,$id);
        $s->run('DELETE FROM user_recovery_codes WHERE user_id=?',[$id]);
        $s->run('DELETE FROM user_mfa WHERE user_id=?',[$id]);
        $s->run('DELETE FROM password_reset_tokens WHERE user_id=?',[$id]);
        PortalAuth::invalidate($s->db,$id);
    }
}
