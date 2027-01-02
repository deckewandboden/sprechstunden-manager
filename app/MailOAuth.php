<?php
declare(strict_types=1);
namespace SprechstundenManager;

/** Dedicated mail grants. No Graph client, directory queries or calendar permissions. */
final class MailOAuth {
    public function __construct(private ?\Closure $http=null){}
    private static function b64(string $bytes):string{return rtrim(strtr(base64_encode($bytes),'+/','-_'),'=');}
    public static function callback(array $cfg,string $provider):string {
        $base=$cfg['public_base_url']??'';
        if(!is_string($base)||!filter_var($base,FILTER_VALIDATE_URL)||parse_url($base,PHP_URL_SCHEME)!=='https'
            ||array_intersect(['user','pass','query','fragment'],array_keys(parse_url($base))))throw new \InvalidArgumentException('Öffentliche HTTPS-Basisadresse in private/config.json prüfen.');
        return rtrim($base,'/').'/index.php?mail_callback='.$provider;
    }
    private static function endpoints(string $provider,array $app):array{
        if($provider==='google')return ['https://accounts.google.com/o/oauth2/v2/auth','https://oauth2.googleapis.com/token','https://www.googleapis.com/auth/gmail.send https://www.googleapis.com/auth/userinfo.email'];
        $tenant=$app['tenant']??'';
        if($provider!=='microsoft'||!preg_match('/^(organizations|[0-9a-f]{8}-(?:[0-9a-f]{4}-){3}[0-9a-f]{12})$/iD',$tenant))throw new \InvalidArgumentException('Microsoft-Mandanten-ID prüfen.');
        $base='https://login.microsoftonline.com/'.$tenant.'/oauth2/v2.0/';
        return [$base.'authorize',$base.'token','offline_access https://outlook.office.com/SMTP.Send'];
    }
    public static function start(string $provider,array $app,array $flow):string{
        [$url,,$scope]=self::endpoints($provider,$app);
        $flow['state']=bin2hex(random_bytes(32));$flow['pkce']=self::b64(random_bytes(48));
        $flow['provider']=$provider;$flow['expires']=time()+600;
        $_SESSION['personal_mail_flow']=$flow;
        $q=['client_id'=>$app['client'],'response_type'=>'code','redirect_uri'=>$flow['redirect'],'scope'=>$scope,
            'state'=>$flow['state'],'login_hint'=>$flow['sender'],'code_challenge'=>self::b64(hash('sha256',$flow['pkce'],true)),'code_challenge_method'=>'S256'];
        if($provider==='google')$q+=['access_type'=>'offline','prompt'=>'consent select_account'];
        else $q['response_mode']='query';
        return $url.'?'.http_build_query($q,'','&',PHP_QUERY_RFC3986);
    }
    public static function consume(int $org,int $user,array $query):array {
        $f=$_SESSION['personal_mail_flow']??null;
        if(!$f||!is_string($query['state']??null)||!hash_equals($f['state'],$query['state'])||$f['provider']!==($query['mail_callback']??null)
            ||$f['org']!==$org||$f['user']!==$user||$f['expires']<time())throw new \InvalidArgumentException('Anmeldung abgelaufen oder Sitzung gewechselt. Bitte neu verbinden.');
        unset($_SESSION['personal_mail_flow']);
        if(isset($query['error'])||!is_string($query['code']??null)||empty($query['code']))throw new \InvalidArgumentException('Anmeldung abgebrochen oder Zustimmung fehlt.');
        return $f;
    }
    private function request(string $url,?string $body,?string $token=null,bool $send=false):array{
        if($token!==null&&($token===''||preg_match('/[\x00-\x20\x7f]/',$token)))throw new SmtpFailure('oauth_login_required');
        $headers=['Accept: application/json','Content-Type: '.($send?'application/json':'application/x-www-form-urlencoded')];
        if($token!==null)$headers[]='Authorization: Bearer '.$token;
        if($this->http)[$status,$raw]=($this->http)($url,$body,$headers);
        else{
            if(!extension_loaded('curl'))throw new SmtpFailure('curl_required');
            $ch=curl_init($url);
            curl_setopt_array($ch,[CURLOPT_HTTPHEADER=>$headers,CURLOPT_FOLLOWLOCATION=>false,CURLOPT_PROTOCOLS=>CURLPROTO_HTTPS,
                CURLOPT_SSL_VERIFYHOST=>2,CURLOPT_SSL_VERIFYPEER=>true,CURLOPT_CONNECTTIMEOUT=>5,CURLOPT_TIMEOUT=>15,CURLOPT_RETURNTRANSFER=>true]);
            if($body!==null)curl_setopt($ch,CURLOPT_POSTFIELDS,$body);
            $raw=curl_exec($ch);$status=curl_getinfo($ch,CURLINFO_RESPONSE_CODE);curl_close($ch);
        }
        $r=is_string($raw)?json_decode($raw,true):null;
        if($status===401||($r['error']??null)==='invalid_grant')throw new SmtpFailure('oauth_login_required');
        if($send&&(!$status||$status>=500||($status===200&&empty($r['id']))))throw new SmtpFailure('acceptance_unknown');
        if($status!==200||!is_array($r))throw new SmtpFailure($send?'gmail_rejected':'oauth_request_failed');
        return $r;
    }
    public function tokens(string $provider,array $app,array $grant):array{
        [, $endpoint]=self::endpoints($provider,$app);
        $args=['client_id'=>$app['client'],'client_secret'=>$app['secret']]+$grant;
        $r=$this->request($endpoint,http_build_query($args,'','&',PHP_QUERY_RFC3986));
        $refresh=$r['refresh_token']??$grant['refresh_token']??null;
        if(!is_string($refresh)||$refresh===''||!is_string($r['access_token']??null)||empty($r['access_token']))throw new SmtpFailure('oauth_login_required');
        return ['access'=>$r['access_token'],'refresh'=>$refresh,'until'=>time()+max(0,(int)($r['expires_in']??0)-120),'client'=>$app['client'],'tenant'=>$app['tenant']??''];
    }
    public function checkGoogle(string $token,string $sender):void {
        $user=$this->request('https://www.googleapis.com/oauth2/v2/userinfo',null,$token);
        if(empty($user['verified_email'])||strcasecmp($user['email']??'',$sender)!==0)throw new \InvalidArgumentException('Bitte mit der angegebenen Google-Hauptadresse anmelden.');
    }
    public function gmail(string $token,string $mime):void{
        $this->request('https://gmail.googleapis.com/gmail/v1/users/me/messages/send',json_encode(['raw'=>self::b64($mime)],JSON_THROW_ON_ERROR),$token,true);
    }
}
