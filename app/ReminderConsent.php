<?php
declare(strict_types=1);
namespace SprechstundenManager;
require_once __DIR__.'/PortalStore.php';
/** Independent consent for future announcements. No active marketing without address verification. */
final class ReminderConsent {
    public function __construct(private PortalStore $s){}
    public function request(int $type,string $email,string $name,?string $notice=null):?string {
        $s=$this->s;return $s->transaction(function()use($s,$type,$email,$name,$notice){
            $s->requireModule('reminders');$s->checkPublicNotice($type,'reminders',$notice);
            $contact=ContactLifecycle::findOrReactivate($s,$email,$name,'','reminder');
            $r=$s->one('SELECT id,status FROM reminder_subscriptions WHERE contact_id=? AND type_id=?',[$contact,$type]);
            // Repeated anonymous opt-in cannot cancel or alter an existing verified subscription.
            if($r&&in_array($r['status'],['active','paused'],true))return null;
            $token=bin2hex(random_bytes(32));$hash=hash('sha256',$token);
            if($r){$id=(int)$r['id'];$s->run("UPDATE reminder_subscriptions SET status='pending',consent_at=NULL,token_hash=? WHERE id=?",[$hash,$id]);}
            else{$s->run("INSERT INTO reminder_subscriptions(contact_id,type_id,status,token_hash) VALUES(?,?,'pending',?)",[$contact,$type,$hash]);$id=$s->id();}
            $s->run("INSERT INTO subscription_tokens(subscription_id,purpose,token_hash,expires_at) VALUES(?,'confirm',?,DATE_ADD(UTC_TIMESTAMP(),INTERVAL 24 HOUR)) ON DUPLICATE KEY UPDATE purpose='confirm',token_hash=VALUES(token_hash),expires_at=VALUES(expires_at)",[$id,$hash]);
            $s->audit('subscription.requested','subscription',$id);
            (new MessageOutbox($s))->subscriptionMail($id,$token,true);
            // Return token only to internal caller for an approved mail adapter; never display or log it.
            return $token;
        });
    }
    public function confirm(string $token):string {
        $s=$this->s;if(!preg_match('/^[a-f0-9]{64}$/D',$token))throw new \InvalidArgumentException('Link ungültig oder abgelaufen.');
        return $s->transaction(function()use($s,$token){
            $s->requireModule('reminders');
            $r=$s->one("SELECT r.id,r.type_id FROM subscription_tokens k JOIN reminder_subscriptions r ON r.id=k.subscription_id JOIN contacts c ON c.id=r.contact_id WHERE c.organization_id=? AND k.token_hash=? AND k.purpose='confirm' AND k.expires_at>UTC_TIMESTAMP() AND r.status='pending' FOR UPDATE",[$s->org,hash('sha256',$token)])??throw new \InvalidArgumentException('Link ungültig oder abgelaufen.');
            $s->publicSection((int)$r['type_id'],'reminders');
            $revoke=bin2hex(random_bytes(32));$hash=hash('sha256',$revoke);
            $s->run("UPDATE reminder_subscriptions SET status='active',consent_at=UTC_TIMESTAMP(),token_hash=? WHERE id=?",[$hash,$r['id']]);
            $s->run("UPDATE subscription_tokens SET purpose='revoke',token_hash=?,expires_at=DATE_ADD(UTC_TIMESTAMP(),INTERVAL 10 YEAR) WHERE subscription_id=?",[$hash,$r['id']]);
            $s->audit('subscription.confirmed','subscription',(int)$r['id']);
            (new MessageOutbox($s))->subscriptionMail((int)$r['id'],$revoke,false);
            return $revoke;
        });
    }
    public function revoke(string $token):void {
        $s=$this->s;if(!preg_match('/^[a-f0-9]{64}$/D',$token))throw new \InvalidArgumentException('Link ungültig.');
        $s->transaction(function()use($s,$token){
            // Withdrawal remains available even when the reminder module is disabled.
            $r=$s->one("SELECT r.id FROM subscription_tokens k JOIN reminder_subscriptions r ON r.id=k.subscription_id JOIN contacts c ON c.id=r.contact_id WHERE c.organization_id=? AND k.token_hash=? AND k.purpose='revoke' AND r.status IN ('active','paused') FOR UPDATE",[$s->org,hash('sha256',$token)])??throw new \InvalidArgumentException('Link ungültig.');
            $s->run("UPDATE reminder_subscriptions SET status='revoked' WHERE id=?",[$r['id']]);
            $s->run('DELETE FROM subscription_mail_tokens WHERE subscription_id=?',[$r['id']]);
            $s->run('DELETE FROM subscription_tokens WHERE subscription_id=?',[$r['id']]);$s->audit('subscription.revoked','subscription',(int)$r['id']);
        });
    }
    public function setPaused(int $id,bool $paused):void {
        $s=$this->s;$s->requireRole('administrator');$s->requireModule('reminders');
        $s->transaction(function()use($s,$id,$paused){
            $s->requireModule('reminders');
            $r=$s->one('SELECT r.status,r.consent_at FROM reminder_subscriptions r JOIN contacts c ON c.id=r.contact_id WHERE r.id=? AND c.organization_id=?',[$id,$s->org])??throw new \InvalidArgumentException('Eintrag fehlt.');
            if(!$r['consent_at']||!in_array($r['status'],['active','paused'],true))throw new \InvalidArgumentException('Nur bestätigte Einwilligungen können pausiert werden.');
            $s->run('UPDATE reminder_subscriptions SET status=? WHERE id=?',[$paused?'paused':'active',$id]);$s->audit($paused?'subscription.paused':'subscription.resumed','subscription',$id);
        });
    }
    public function adminRevoke(int $id):void {
        $s=$this->s;$s->requireRole('administrator');
        $s->transaction(function()use($s,$id){
            if(!$s->one('SELECT r.id FROM reminder_subscriptions r JOIN contacts c ON c.id=r.contact_id WHERE r.id=? AND c.organization_id=?',[$id,$s->org]))throw new \InvalidArgumentException('Eintrag fehlt.');
            $s->run("UPDATE reminder_subscriptions SET status='revoked' WHERE id=?",[$id]);
            $s->run('DELETE FROM subscription_mail_tokens WHERE subscription_id=?',[$id]);
            $s->run('DELETE FROM subscription_tokens WHERE subscription_id=?',[$id]);$s->audit('subscription.revoked','subscription',$id);
        });
    }
}
