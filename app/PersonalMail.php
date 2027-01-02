<?php
declare(strict_types=1);
namespace SprechstundenManager;
require_once __DIR__.'/MailOAuth.php';
require_once __DIR__.'/MfaKey.php';
require_once __DIR__.'/PersonalMailView.php';
final class PersonalMail {
    use PersonalMailView;
    public const PROVIDERS=['smtp'=>'SMTP','microsoft'=>'Microsoft 365 · SMTP OAuth','google'=>'Google · Gmail OAuth'];
    public function __construct(private PortalStore $s,private MailOAuth $oauth=new MailOAuth(),private ?\Closure $channel=null){}
    private function guard():int {
        $s=$this->s;
        if(!$s->actor()||!empty($s->user['mfa_setup_required']))throw new PortalDenied('Anmeldung erforderlich.');
        $s->requireRole('administrator','advisor','editor','viewer');
        return $s->actor();
    }
    private static function str(array $f,string $k):string {
        if(!is_string($f[$k]??''))throw new \InvalidArgumentException('Eingaben prüfen.');
        return $f[$k]??'';
    }
    private function key(bool $create):string{
        $master=MfaKey::load($this->s->privateFile('mfa.key'),$create);
        return hash_hmac('sha256','sm.personal.mail.1:'.$this->s->org,$master,true);
    }
    private function seal(string $ctx,array $data):string {
        $iv=random_bytes(12);
        $cipher=openssl_encrypt(json_encode($data,JSON_THROW_ON_ERROR),'aes-256-gcm',$this->key(true),OPENSSL_RAW_DATA,$iv,$tag,$ctx);
        if($cipher===false)throw new \RuntimeException('Kontoschutz fehlgeschlagen.');
        return base64_encode($iv.$tag.$cipher);
    }
    private function open(string $ctx,string $blob):array {
        $b=base64_decode($blob,true);
        if($b===false||strlen($b)<29)throw new SmtpFailure('mail_key_error');
        $raw=openssl_decrypt(substr($b,28),'aes-256-gcm',$this->key(false),OPENSSL_RAW_DATA,substr($b,0,12),substr($b,12,16),$ctx);
        if(!is_string($raw))throw new SmtpFailure('mail_key_error');
        return json_decode($raw,true,16,JSON_THROW_ON_ERROR);
    }
    private static function ctx(array $r):string{return implode(':',[$r['user_id'],$r['provider'],$r['id'],$r['revision'],$r['sender']]);}
    public static function checkKeys(\PDO $db,int $org):void{
        $m=new self(new PortalStore($db,$org,null,null,dirname(__DIR__).'/private/config.json'));
        foreach($db->query('SELECT * FROM mail_provider_settings') as $r)$m->open('app:'.$r['provider'],$r['settings']);
        foreach($db->query('SELECT * FROM personal_mail_accounts') as $r)$m->open(self::ctx($r),$r['sealed']);
    }
    private function app(string $p,bool $active=true):array{
        $r=$this->s->one('SELECT * FROM mail_provider_settings WHERE organization_id=? AND provider=?',[$this->s->org,$p]);
        $a=$r?($this->open('app:'.$p,$r['settings'])+['revision'=>$r['revision']]):['enabled'=>false,'revision'=>'0'];
        if($active&&!$a['enabled'])throw new SmtpFailure('provider_disabled');
        return $a;
    }
    public function configure(array $f):string{
        $this->guard();$s=$this->s;$s->requireRole('administrator');
        return $s->transaction(function()use($f,$s){
            $p=self::str($f,'provider');if(!isset(self::PROVIDERS[$p]))throw new PortalDenied('Anbieter fehlt.');
            $old=$this->app($p,false);
            if($old['revision']!==self::str($f,'revision'))throw new \InvalidArgumentException('Einstellungen wurden geändert. Bitte neu laden.');
            $data=['enabled'=>self::str($f,'enabled')==='yes'];
            if($p==='smtp'){
                $hosts=preg_split('/[\s,;]+/',strtolower(trim(self::str($f,'hosts'))),-1,PREG_SPLIT_NO_EMPTY);
                if(count($hosts)>50||(!$hosts&&$data['enabled']))throw new \InvalidArgumentException('Bitte 1 bis 50 freigegebene SMTP-Server angeben.');
                foreach($hosts as $h)if(!preg_match('/^[a-z0-9.-]+\.[a-z]{2,}$/D',$h)||!filter_var($h,FILTER_VALIDATE_DOMAIN,FILTER_FLAG_HOSTNAME))throw new \InvalidArgumentException('Bitte nur gültige SMTP-Hostnamen angeben.');
                $data['hosts']=array_values(array_unique($hosts));
            }else{
                $data['tenant']=$p==='microsoft'?trim(self::str($f,'tenant')):'';
                $data['client']=trim(self::str($f,'client'));
                $data['secret']=self::str($f,'secret');
                if($data['secret']===''&&$data['client']===($old['client']??null)&&$data['tenant']===($old['tenant']??null))$data['secret']=$old['secret'];
                if($data['enabled']){
                    MailOAuth::callback($s->privateConfig()??[],$p);
                    if(!extension_loaded('curl'))throw new \InvalidArgumentException('PHP-cURL aktivieren.');
                    if($p==='microsoft'&&!preg_match('/^(organizations|[0-9a-f]{8}-(?:[0-9a-f]{4}-){3}[0-9a-f]{12})$/iD',$data['tenant']))throw new \InvalidArgumentException('Mandanten-ID oder organizations eingeben.');
                    foreach(['client','secret'] as $k)if($data[$k]===''||strlen($data[$k])>2048||preg_match('/[\x00-\x20\x7f]/',$data[$k]))throw new \InvalidArgumentException('Client-ID und Secret prüfen. Bei App-Wechsel neues Secret eintragen.');
                }
            }
            $s->run('INSERT INTO mail_provider_settings(organization_id,provider,revision,settings) VALUES(?,?,?,?) ON DUPLICATE KEY UPDATE revision=VALUES(revision),settings=VALUES(settings)',[$s->org,$p,bin2hex(random_bytes(16)),$this->seal('app:'.$p,$data)]);
            $s->audit('mail.provider.'.$p,'organization',$s->org);
            return 'Freigabe für persönliche Versandkonten gespeichert.';
        });
    }
    private function own(string $id):array{
        return $this->s->one('SELECT * FROM personal_mail_accounts WHERE organization_id=? AND user_id=? AND id=?',[$this->s->org,$this->guard(),$id])??throw new PortalDenied('Konto nicht verfügbar.');
    }
    private function check(array $f):array{
        $r=$this->own(self::str($f,'id'));
        if($r['revision']!==self::str($f,'revision'))throw new \InvalidArgumentException('Konto wurde geändert. Seite neu laden.');
        return $r;
    }
    private function store(array $f,array $data):void{
        $s=$this->s;$user=$this->guard();
        $s->transaction(function()use($s,$user,$f,$data){
            $old=$f['id']!==''?$this->check($f):null;
            if($old&&$old['provider']!==$f['provider'])throw new PortalDenied('Anbieterwechsel nicht möglich.');
            if($old&&$old['is_default'])throw new \InvalidArgumentException('Vor Änderungen zuerst auf Organisationsversand umstellen.');
            if($this->app($f['provider'])['revision']!==$f['app_version'])throw new \InvalidArgumentException('Anbieter geändert. Bitte neu verbinden.');
            $id=$old['id']??bin2hex(random_bytes(16));$rev=bin2hex(random_bytes(16));
            $ctx=self::ctx(['id'=>$id,'revision'=>$rev,'provider'=>$f['provider'],'sender'=>$f['sender'],'user_id'=>$user]);
            $args=[$f['label'],$f['sender'],$rev,$this->seal($ctx,$data),$s->org,$user,$id];
            if($old)$s->run('UPDATE personal_mail_accounts SET label=?,sender=?,revision=?,sealed=?,tested_at=NULL,last_error=NULL WHERE organization_id=? AND user_id=? AND id=?',$args);
            else $s->run('INSERT INTO personal_mail_accounts(label,sender,revision,sealed,organization_id,user_id,id,provider) VALUES(?,?,?,?,?,?,?,?)',[...$args,$f['provider']]);
            $s->audit('mail.account.save','user',$user);
        });
    }
    public function begin(array $post):?string{
        $s=$this->s;$user=$this->guard();$p=self::str($post,'provider');
        if(!isset(self::PROVIDERS[$p]))throw new PortalDenied('Unbekannter Anbieter.');
        $app=$this->app($p);
        $f=['id'=>self::str($post,'id'),'revision'=>self::str($post,'revision'),'label'=>PortalStore::text(self::str($post,'label'),100),
            'sender'=>ContactInput::email(self::str($post,'sender')),'app_version'=>$app['revision'],'org'=>$s->org,'user'=>$user,'provider'=>$p];
        $old=$f['id']!==''?$this->check($f):null;
        if(!empty($old['is_default']))throw new \InvalidArgumentException('Zuerst auf Organisationsversand umstellen.');
        if($p!=='smtp'){
            $f['redirect']=MailOAuth::callback($s->privateConfig()??[],$p);
            return MailOAuth::start($p,$app,$f);
        }
        $host=self::str($post,'host');$port=self::str($post,'port');$username=trim(self::str($post,'username'));
        if(!in_array($host,$app['hosts'],true)||!in_array($port,['465','587'],true))throw new PortalDenied('SMTP-Server oder Port nicht freigegeben.');
        $pass=self::str($post,'password');
        if($pass===''&&$old&&$old['provider']==='smtp'){
            $prev=$this->open(self::ctx($old),$old['sealed']);
            if($host===$prev['host']&&$username===$prev['username']&&(int)$port===$prev['port'])$pass=$prev['password'];
        }
        if($pass===''||$username===''||strlen($pass)>1024||strlen($username)>1024||preg_match('/[\x00-\x1f\x7f]/',$pass.$username))throw new \InvalidArgumentException('Benutzername und Passwort prüfen. Bei Serverwechsel Passwort erneut eingeben.');
        $this->store($f,['host'=>$host,'port'=>(int)$port,'username'=>$username,'password'=>$pass]);
        return null;
    }
    public function callback(array $query):void{
        $f=MailOAuth::consume($this->s->org,$this->guard(),$query);
        $p=$f['provider'];$a=$this->app($p);
        if($f['app_version']!==$a['revision']||$f['redirect']!==MailOAuth::callback($this->s->privateConfig()??[],$p))throw new \InvalidArgumentException('App geändert. Bitte neu anmelden.');
        $data=$this->oauth->tokens($p,$a,['grant_type'=>'authorization_code','code'=>$query['code'],'redirect_uri'=>$f['redirect'],'code_verifier'=>$f['pkce']]);
        if($p==='google')$this->oauth->checkGoogle($data['access'],$f['sender']);
        $this->store($f,$data);
    }
    public function action(string $action,array $post):string{
        $u=$this->guard();$s=$this->s;
        if($action==='pm_test'&&!PortalAuth::rate($s->db,'mail-test:'.$u,8,600))throw new PortalDenied('Zu viele Testmails. Bitte später erneut versuchen.');
        $result=$s->transaction(function()use($u,$s,$action,$post){
            $r=$this->check($post);$id=$r['id'];
            switch($action){
                case 'pm_test':
                    $cfg=$s->privateConfig()??[];
                    if(($cfg['mode']??'')==='staging'){
                        $to=!empty($cfg['smtp_test']['enabled'])?($cfg['smtp_test']['test_recipient']??''):(SmtpProbe::deliverySettings($cfg)['test_recipient']??'');
                        if(!$to)throw new \InvalidArgumentException('Bitte zuerst die Testadresse im Staging freigeben.');
                    }elseif(($cfg['mode']??'')==='production')$to=$s->user['email'];
                    else throw new PortalDenied('Betriebsart nicht freigegeben.');
                    try{$this->transmit($r,new MailMessage(ContactInput::email($to),'Test des persönlichen Versandkontos','Dies ist eine Testnachricht des SprechstundenManagers.'),bin2hex(random_bytes(24)));}
                    catch(SmtpFailure $e){$this->markError($r,$e);return $e;}
                    $s->run('UPDATE personal_mail_accounts SET tested_at=UTC_TIMESTAMP(),last_error=NULL WHERE id=?',[$id]);
                    $msg='Testnachricht vom Anbieter angenommen. Bitte den Eingang prüfen.';break;
                case 'pm_default':
                    if(!$r['tested_at']||$r['last_error'])throw new \InvalidArgumentException('Zuerst eine erfolgreiche Testmail senden.');
                    $this->usable($r);
                    $s->run('UPDATE personal_mail_accounts SET is_default=(id=?) WHERE organization_id=? AND user_id=?',[$id,$s->org,$u]);
                    $msg='Persönlicher Versand aktiviert.';break;
                case 'pm_reset':
                    $s->run('UPDATE personal_mail_accounts SET is_default=0 WHERE id=?',[$id]);
                    $msg='Organisationsversand ausgewählt.';break;
                case 'pm_remove':
                    if($r['is_default'])throw new \InvalidArgumentException('Vor dem Entfernen auf Organisationsversand umstellen.');
                    $s->run('DELETE FROM personal_mail_accounts WHERE id=?',[$id]);
                    $msg='Konto lokal entfernt. Bei OAuth zusätzlich die App-Freigabe beim Anbieter prüfen.';break;
                default:throw new PortalDenied('Unbekannte Aktion.');
            }
            $s->audit('mail.'.$action,'user',$u);
            return $msg;
        });
        if($result instanceof SmtpFailure)throw $result;
        return $result;
    }
    private function usable(array $r):array{
        $a=$this->app($r['provider']);$d=$this->open(self::ctx($r),$r['sealed']);
        if($r['provider']==='smtp'){
            if(!in_array($d['host'],$a['hosts'],true))throw new SmtpFailure('provider_disabled');
        }elseif($a['client']!==$d['client']||$a['tenant']!==$d['tenant'])throw new SmtpFailure('oauth_login_required');
        return [$a,$d];
    }
    private function transmit(array $r,MailMessage $message,string $key):void{
        [$a,$data]=$this->usable($r);$p=$r['provider'];
        if($p==='smtp'){
            SmtpProbe::personal($data,$r['sender'],$message,$key,$this->channel);
            return;
        }
        if($data['until']<=time()){
            $data=$this->oauth->tokens($p,$a,['grant_type'=>'refresh_token','refresh_token'=>$data['refresh']]);
            $this->s->run('UPDATE personal_mail_accounts SET sealed=? WHERE id=? AND revision=?',[$this->seal(self::ctx($r),$data),$r['id'],$r['revision']]);
        }
        if($p==='microsoft')SmtpProbe::sendMicrosoft($r['sender'],$data['access'],$message,$key,$this->channel);
        elseif($p==='google')$this->oauth->gmail($data['access'],$message->mime($r['sender'],$key));
        else throw new SmtpFailure('provider_disabled');
    }
    private function markError(array $r,SmtpFailure $e):void{
        $this->s->run('UPDATE personal_mail_accounts SET last_error=? WHERE id=?',[self::safeError($e),$r['id']]);
    }
    private static function safeError(SmtpFailure $e):string{
        return preg_match('/^[a-z0-9_]{1,40}$/D',$e->getMessage())?$e->getMessage():'mail_failed';
    }
    public static function explain(string $code):string {
        return match($code){
            'oauth_login_required','command_rejected_535'=>'Anmeldung prüfen. Bei Microsoft auch SMTP AUTH und Postfachrechte prüfen.',
            'oauth_request_failed'=>'OAuth-Anfrage fehlgeschlagen. App, Freigabe und Rückrufadresse prüfen.',
            'provider_disabled'=>'Anbieter oder Server für dieses Konto gesperrt.',
            'gmail_rejected'=>'Google hat die Nachricht abgelehnt. Gmail API und Versandfreigabe prüfen.',
            'xoauth2_unavailable'=>'Server bietet keine OAuth-Anmeldung an.',
            'acceptance_unknown'=>'Annahme unklar. Vor erneutem Versand Postfach prüfen.',
            'curl_required'=>'PHP-cURL aktivieren.',
            'mail_key_error'=>'Installationsschlüssel prüfen.',
            default=>'Versand fehlgeschlagen. Verbindung und Anmeldedaten prüfen.'
        };
    }
    public function owner(array $row):int{
        $kind=$row['kind'];$id=(int)$row['entity_id'];
        if($kind==='group_verify')return 0;
        if($kind==='question_reply')$sql='SELECT a.actor_id AS owner FROM question_answers a JOIN questions q ON q.id=a.question_id WHERE q.organization_id=? AND q.id=?';
        elseif(in_array($kind,['booking_cancelled','booking_moved'],true))$sql='SELECT sl.advisor_id AS owner FROM bookings b JOIN consultation_slots sl ON sl.id=b.slot_id WHERE sl.organization_id=? AND b.id=?';
        elseif(str_starts_with($kind,'group_')||$kind==='announcement'){
            $id=(int)$row['occurrence_id'];
            $sql='SELECT p.advisor_id AS owner FROM open_session_plans p JOIN open_session_occurrences o ON o.plan_id=p.id WHERE p.organization_id=? AND o.id=?';
        }else return 0;
        return (int)($this->s->one($sql,[$this->s->org,$id])['owner']??0);
    }
    /** Called under the existing organization lock. System mail has no personal owner. */
    public function deliver(array $cfg,int $owner,MailMessage $m,string $key):void{
        $s=$this->s;
        $r=$owner?$s->one('SELECT a.* FROM personal_mail_accounts a JOIN users u ON a.user_id=u.id AND a.organization_id=u.organization_id WHERE a.organization_id=? AND a.user_id=? AND u.active=1 AND a.is_default=1',[$s->org,$owner]):null;
        if(!$r){SmtpProbe::deliver($cfg,$m,$key,$this->channel);return;}
        $org=SmtpProbe::deliverySettings($cfg);
        if(!$org)throw new SmtpFailure('delivery_not_approved');
        if($org['staging']&&strcasecmp($m->to,$org['test_recipient'])!==0)throw new SmtpFailure('recipient_not_approved');
        try{
            $this->transmit($r,$m,$key);
            if($r['last_error'])$s->run('UPDATE personal_mail_accounts SET last_error=NULL WHERE id=?',[$r['id']]);
        }catch(SmtpFailure $e){$this->markError($r,$e);throw $e;}
    }
}
