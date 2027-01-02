<?php
declare(strict_types=1);
namespace SprechstundenManager;
require_once __DIR__.'/MailMessage.php';
interface SmtpChannel {
    public function read():string;
    public function write(string $data):void;
    public function startTls():void;
    public function close():void;
}
final class SmtpFailure extends \RuntimeException {}
/** Network channel with enforced certificate validation and no plaintext authentication. */
final class StreamSmtpChannel implements SmtpChannel {
    private $stream;
    public function __construct(string $host,int $port){
        $context=stream_context_create(['ssl'=>['verify_peer'=>true,'verify_peer_name'=>true,'peer_name'=>$host,'allow_self_signed'=>false,'SNI_enabled'=>true]]);
        $address=($port===465?'tls://':'tcp://').$host.':'.$port;
        $method=STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT|(defined('STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT')?STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT:0);
        stream_context_set_option($context,'ssl','crypto_method',$method);
        $this->stream=@stream_socket_client($address,$errno,$errstr,8,STREAM_CLIENT_CONNECT,$context);
        if(!is_resource($this->stream))throw new SmtpFailure('connection_failed');
        stream_set_timeout($this->stream,8);
    }
    public function read():string{
        $line=@fgets($this->stream,2048);
        if($line===false||!str_ends_with($line,"\n")||stream_get_meta_data($this->stream)['timed_out'])throw new SmtpFailure('response_unavailable');
        return rtrim($line,"\r\n");
    }
    public function write(string $data):void{
        for($offset=0,$len=strlen($data);$offset<$len;){
            $n=@fwrite($this->stream,substr($data,$offset));
            if(!$n||stream_get_meta_data($this->stream)['timed_out'])throw new SmtpFailure('write_failed');
            $offset+=$n;
        }
    }
    public function startTls():void{
        $method=STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT|(defined('STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT')?STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT:0);
        if(@stream_socket_enable_crypto($this->stream,true,$method)!==true)throw new SmtpFailure('tls_failed');
    }
    public function close():void{if(is_resource($this->stream))fclose($this->stream);}
}
final class SmtpProbe {
    /** Strict opt-in, dedicated test mailbox only, no booking data accepted. */
    public static function settings(array $config,bool $approved):array {
        if(!$approved||($config['mode']??'')!=='staging'||($config['smtp_test']['enabled']??false)!==true)throw new SmtpFailure('test_not_approved');
        $c=$config['smtp_test'];
        $auth=array_key_exists('auth',$c)?$c['auth']:'password';
        if(!in_array($auth,['password','exchange_app'],true))throw new SmtpFailure('configuration_invalid');
        $required=['host','username','sender','test_recipient'];
        if($auth==='exchange_app'){
            if(($c['host']??null)!=='smtp.office365.com'||($c['port']??null)!==587||array_key_exists('password',$c))throw new SmtpFailure('configuration_invalid');
            foreach(['tenant_id','client_id'] as $id){
                if(!is_string($c[$id]??null)||!preg_match('/^[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12}$/iD',$c[$id]))throw new SmtpFailure('configuration_invalid');
            }
            $required[]='client_secret';
        }else $required[]='password';
        foreach($required as $k)if(!is_string($c[$k]??null)||$c[$k]===''||strlen($c[$k])>1024||preg_match('/[\x00-\x1f\x7f]/',$c[$k]))throw new SmtpFailure('configuration_invalid');
        if(!filter_var($c['host'],FILTER_VALIDATE_DOMAIN,FILTER_FLAG_HOSTNAME)||strlen($c['host'])>253||!in_array($c['port']??null,[465,587],true))throw new SmtpFailure('configuration_invalid');
        if($auth==='exchange_app'){
            $c['username']=ContactInput::email($c['username']);
            if(strcasecmp($c['username'],$c['sender'])!==0)throw new SmtpFailure('configuration_invalid');
        }
        $c['sender']=ContactInput::email($c['sender']);$c['test_recipient']=ContactInput::email($c['test_recipient']);return $c;
    }
    /** Exchange Online client credentials. No Graph access, token persistence or redirects. */
    private static function exchangeToken(array $c,?callable $transport):string {
        $url='https://login.microsoftonline.com/'.$c['tenant_id'].'/oauth2/v2.0/token';
        $body=http_build_query(['grant_type'=>'client_credentials','scope'=>'https://outlook.office365.com/.default',
            'client_id'=>$c['client_id'],'client_secret'=>$c['client_secret']],'','&',PHP_QUERY_RFC3986);
        try{
            if($transport!==null)[$status,$raw]=$transport($url,$body);
            else{
                $http=curl_init($url);
                curl_setopt_array($http,[CURLOPT_POST=>true,CURLOPT_POSTFIELDS=>$body,
                    CURLOPT_HTTPHEADER=>['Content-Type: application/x-www-form-urlencoded','Accept: application/json'],
                    CURLOPT_FOLLOWLOCATION=>false,CURLOPT_SSL_VERIFYPEER=>true,CURLOPT_SSL_VERIFYHOST=>2,
                    CURLOPT_CONNECTTIMEOUT=>5,CURLOPT_TIMEOUT=>10,CURLOPT_RETURNTRANSFER=>true]);
                $raw=curl_exec($http);$status=curl_getinfo($http,CURLINFO_RESPONSE_CODE);
            }
            $result=$status===200&&is_string($raw)&&strlen($raw)<=65536?json_decode($raw,true,8):null;
            $token=$result['access_token']??null;
            if(is_string($token)&&strlen($token)<=16384&&preg_match('~^[A-Za-z0-9._+/=-]+$~D',$token)
                &&strtolower($result['token_type']??'')==='bearer')return $token;
        }catch(\Throwable){}
        throw new SmtpFailure('exchange_token_unavailable');
    }
    private static function reply(SmtpChannel $ch,array $codes):array {
        $parts=[];$first=null;
        for($n=0;$n<100;$n++){
            $line=$ch->read();
            if(!preg_match('/^([0-9]{3})([ -])(.*)$/D',$line,$m))throw new SmtpFailure('response_invalid');
            $code=(int)$m[1];$first??=$code;
            if($code!==$first)throw new SmtpFailure('response_invalid');
            $parts[]=$m[3];
            if($m[2]===' '){
                if(!in_array($code,$codes,true))throw new SmtpFailure('command_rejected_'.$code);
                return $parts;
            }
        }
        throw new SmtpFailure('response_invalid');
    }
    private static function cmd(SmtpChannel $ch,string $command,array $codes):array {
        if(preg_match('/[\r\n\x00]/',$command))throw new SmtpFailure('command_invalid');
        $ch->write($command."\r\n");return self::reply($ch,$codes);
    }
    public static function execute(array $config,bool $approved,?callable $connector=null,?callable $tokenTransport=null):void {
        $c=self::settings($config,$approved);
        $message=new MailMessage($c['test_recipient'],'SprechstundenManager SMTP-Test',"Synthetische Staging-Testnachricht.\nKeine Buchungsdaten und keine produktiven Benachrichtigungen.");
        self::transmit($c,$message,bin2hex(random_bytes(16)),$connector,$tokenTransport);
    }
    /** Explicit operator acceptance required; in staging, only the configured test mailbox is allowed. */
    public static function deliverySettings(array $config):?array {
        $c=$config['smtp_delivery']??null;
        if(!is_array($c)||($c['enabled']??false)!==true)return null;
        if(($c['live_approved']??false)!==true||!in_array($config['mode']??'', ['staging','production'],true))throw new SmtpFailure('delivery_not_approved');
        $c['test_recipient']=$c['test_recipient']??$c['sender']??'';
        $validated=self::settings(['mode'=>'staging','smtp_test'=>$c],true);
        $validated['staging']=$config['mode']==='staging';return $validated;
    }
    public static function deliver(array $config,MailMessage $message,string $id,?callable $connector=null,?callable $tokenTransport=null):void {
        $c=self::deliverySettings($config);if(!$c)throw new SmtpFailure('delivery_not_approved');
        if($c['staging']&&strcasecmp($message->to,$c['test_recipient'])!==0)throw new SmtpFailure('recipient_not_approved');
        self::transmit($c,$message,$id,$connector,$tokenTransport);
    }
    public static function personal(array $data,string $sender,MailMessage $message,string $key,?callable $channel=null):void{
        $c=self::settings(['mode'=>'staging','smtp_test'=>['enabled'=>true,'sender'=>$sender,'test_recipient'=>$message->to]+$data],true);
        self::transmit($c,$message,$key,$channel);
    }
    public static function sendMicrosoft(string $sender,string $token,MailMessage $message,string $id,?callable $connector=null):void {
        $sender=ContactInput::email($sender);
        if($token===''||preg_match('/[\x00-\x20\x7f]/',$token))throw new SmtpFailure('oauth_login_required');
        self::transmit(['host'=>'smtp.office365.com','port'=>587,'sender'=>$sender,'username'=>$sender,'oauth_token'=>$token],$message,$id,$connector);
    }
    private static function transmit(array $c,MailMessage $message,string $id,?callable $connector,?callable $tokenTransport=null):void {
        // Validate the entire MIME payload before opening a connection.
        $mime=$message->mime($c['sender'],$id);
        $ch=$connector?$connector($c['host'],$c['port']):new StreamSmtpChannel($c['host'],$c['port']);
        if(!$ch instanceof SmtpChannel)throw new SmtpFailure('connection_failed');
        try{
            self::reply($ch,[220]);
            $caps=self::cmd($ch,'EHLO sprechstunden.invalid',[250]);
            if($c['port']===587){
                if(!in_array('STARTTLS',array_map('strtoupper',$caps),true))throw new SmtpFailure('tls_required');
                self::cmd($ch,'STARTTLS',[220]);$ch->startTls();
                $caps=self::cmd($ch,'EHLO sprechstunden.invalid',[250]);
            }
            $auth='';
            foreach($caps as $cap)if(preg_match('/^AUTH[ =](.*)$/iD',$cap,$m))$auth.=' '.strtoupper($m[1]);
            $methods=preg_split('/\s+/',trim($auth))?:[];
            if(($c['auth']??'password')==='exchange_app'){
                if(!in_array('XOAUTH2',$methods,true))throw new SmtpFailure('authentication_unavailable');
                $token=self::exchangeToken($c,$tokenTransport);
                $payload=base64_encode('user='.$c['username']."\x01auth=Bearer ".$token."\x01\x01");
                self::cmd($ch,'AUTH XOAUTH2 '.$payload,[235]);
            }elseif(isset($c['oauth_token'])){
                if(!in_array('XOAUTH2',$methods,true))throw new SmtpFailure('xoauth2_unavailable');
                $auth='user='.$c['username'].chr(1).'auth=Bearer '.$c['oauth_token'].chr(1).chr(1);
                self::cmd($ch,'AUTH XOAUTH2 '.base64_encode($auth),[235]);
            }elseif(in_array('PLAIN',$methods,true))self::cmd($ch,'AUTH PLAIN '.base64_encode("\0".$c['username']."\0".$c['password']),[235]);
            elseif(in_array('LOGIN',$methods,true)){
                self::cmd($ch,'AUTH LOGIN',[334]);self::cmd($ch,base64_encode($c['username']),[334]);self::cmd($ch,base64_encode($c['password']),[235]);
            }else throw new SmtpFailure('authentication_unavailable');
            self::cmd($ch,'MAIL FROM:<'.$c['sender'].'>',[250]);
            self::cmd($ch,'RCPT TO:<'.$message->to.'>',[250,251]);
            self::cmd($ch,'DATA',[354]);
            // Dot transparency; never retry a send whose final acceptance is unknown.
            try{$ch->write(preg_replace('/(?m)^\./','..',$mime).(str_ends_with($mime,"\r\n")?'':"\r\n").".\r\n");self::reply($ch,[250]);}
            catch(SmtpFailure $e){if(str_starts_with($e->getMessage(),'command_rejected_'))throw $e;throw new SmtpFailure('acceptance_unknown');}
            try{self::cmd($ch,'QUIT',[221]);}catch(SmtpFailure){} // Server already accepted; quit failure is not a failed send.
        }finally{$ch->close();}
    }
}
