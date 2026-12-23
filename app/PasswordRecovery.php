<?php
declare(strict_types=1);
namespace SprechstundenManager;
require_once __DIR__.'/AccountSecurity.php';
/** Operator-assisted recovery: no public account lookup, no email transport, no automatic login. */
final class PasswordRecovery {
    public function __construct(private PortalStore $s){}
    private function issueLocked(int $target):string {
        $s=$this->s;
        if(!$s->one('SELECT id FROM users WHERE organization_id=? AND id=? AND active=1 FOR UPDATE',[$s->org,$target]))throw new \InvalidArgumentException('Aktives Konto nicht gefunden.');
        $token=bin2hex(random_bytes(32));
        $s->run('INSERT INTO password_reset_tokens(user_id,token_hash,session_version,expires_at) VALUES(?,?,?,DATE_ADD(UTC_TIMESTAMP(),INTERVAL 30 MINUTE)) ON DUPLICATE KEY UPDATE token_hash=VALUES(token_hash),session_version=VALUES(session_version),expires_at=VALUES(expires_at),issued_at=UTC_TIMESTAMP()',[$target,hash('sha256',$token),PortalAuth::version($s->db,$target)]);
        $s->audit('user.reset_issued','user',$target);return $token;
    }
    public function issue(int $target,string $password,string $second=''):string {
        $s=$this->s;$s->requireRole('administrator');$actor=$s->actor();
        if($target===$actor)throw new \InvalidArgumentException('Für das eigene Konto Passwort ändern oder Betreiber-Wiederherstellung nutzen.');
        return $s->transaction(function()use($s,$actor,$target,$password,$second){
            if(!AccountSecurity::passwordMatches($password,AccountSecurity::passwordHashLocked($s->db,$actor)))throw new \InvalidArgumentException('Bisheriges Passwort stimmt nicht.');
            if(AccountSecurity::enabled($s->db,$actor)&&!AccountSecurity::verifySecondLocked($s->db,$actor,$second))throw new \InvalidArgumentException('Zweitfaktor ungültig oder bereits verwendet.');
            return $this->issueLocked($target);
        });
    }
    public function requestEmail(string $email):void {
        $s=$this->s;$outbox=new MessageOutbox($s);$base=MessageOutbox::base($s->privateConfig());
        if(!$base)return;
        try{$email=ContactInput::email($email);}catch(\InvalidArgumentException){return;}
        $s->transaction(function()use($s,$outbox,$base,$email){
            $u=$s->one('SELECT id,email FROM users WHERE organization_id=? AND email=? AND active=1',[$s->org,$email]);if(!$u)return;
            $id=(int)$u['id'];
            if($s->one('SELECT user_id FROM password_reset_tokens WHERE user_id=? AND expires_at>UTC_TIMESTAMP()',[$id]))return;
            $token=$this->issueLocked($id);
            $outbox->queue('password_reset',$id,$u['email'],'Passwort wiederherstellen',"Sie haben einen Wiederherstellungscode angefordert. Er ist 30 Minuten gültig. Falls Sie diese Anfrage nicht gestellt haben, ignorieren Sie die Nachricht.\n\n".$base.'?recover=1#'.$token,hash('sha256',$token));
        });
    }
    public function issueOperator(int $target):string {
        if(PHP_SAPI!=='cli'||$this->s->user!==null)throw new PortalDenied('Nur Betreiber-CLI.');
        return $this->s->transaction(fn()=>$this->issueLocked($target));
    }
    public function clearOperator(int $target):void {
        $s=$this->s;if(PHP_SAPI!=='cli'||$s->user!==null)throw new PortalDenied('Nur Betreiber-CLI.');
        $s->transaction(function()use($s,$target){
            if(!$s->one('SELECT id FROM users WHERE organization_id=? AND id=? AND active=1 FOR UPDATE',[$s->org,$target]))throw new \InvalidArgumentException('Aktives Konto nicht gefunden.');
            AccountSecurity::clearLocked($s,$target);$s->audit('user.mfa_operator_cleared','user',$target);
        });
    }
    public function reset(string $token,string $password):void {
        $s=$this->s;
        if(!preg_match('/^[a-f0-9]{64}$/D',$token))throw new \InvalidArgumentException('Code ungültig oder abgelaufen.');
        PortalAuth::validatePassword($password);
        $s->transaction(function()use($s,$token,$password){
            // Organization lock serializes issue, consumption and lifecycle mutations.
            $r=$s->one('SELECT t.user_id,t.session_version FROM password_reset_tokens t JOIN users u ON u.id=t.user_id WHERE u.organization_id=? AND u.active=1 AND t.token_hash=? AND t.expires_at>UTC_TIMESTAMP() FOR UPDATE',[$s->org,hash('sha256',$token)]);
            if(!$r||(int)$r['session_version']!==PortalAuth::version($s->db,(int)$r['user_id']))throw new \InvalidArgumentException('Code ungültig oder abgelaufen.');
            $id=(int)$r['user_id'];
            $s->run('UPDATE users SET password_hash=? WHERE id=? AND organization_id=?',[password_hash($password,PASSWORD_DEFAULT),$id,$s->org]);
            $s->run('DELETE FROM password_reset_tokens WHERE user_id=?',[$id]);PortalAuth::invalidate($s->db,$id);$s->audit('user.password_reset','user',$id);
        });
    }
}
