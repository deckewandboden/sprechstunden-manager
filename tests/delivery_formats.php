<?php
declare(strict_types=1);
require dirname(__DIR__).'/app/CalendarInvitation.php';
require dirname(__DIR__).'/app/SmtpProbe.php';
use SprechstundenManager\{CalendarInvitation as I,MailMessage,SmtpProbe,SmtpChannel,SmtpFailure};
$n=0;function ck(bool $b,string $label):void{global $n;if(!$b)throw new RuntimeException('FAIL '.$label);echo 'PASS '.(++$n).' '.$label.PHP_EOL;}
function denied(callable $f,string $label):void{try{$f();}catch(InvalidArgumentException|SmtpFailure){ck(true,$label);return;}throw new RuntimeException('FAIL accepted '.$label);}
$uid=str_repeat('a',64);$a=new DateTimeImmutable('2027-01-15T10:00:00+01:00');$b=$a->modify('+30 minutes');
$ics=I::ics($uid,2,"Beratung, Thema;\nZweite Zeile",$a,$b,false,$a);
ck(str_contains($ics,'DTSTART:20270115T090000Z'),'calendar UTC start');
ck(str_contains($ics,'DTEND:20270115T093000Z'),'calendar UTC end');
ck(str_contains($ics,'SEQUENCE:2'),'calendar revision');
ck(str_contains($ics,'SUMMARY:Beratung\, Thema\;\nZweite Zeile'),'calendar text escaped');
ck(!str_contains($ics,"\r\nZweite Zeile"),'no calendar property injection');
ck(str_contains(I::ics($uid,3,'Termin',$a,$b,true),'STATUS:CANCELLED'),'cancellation calendar status');
ck(str_contains(str_replace("\r\n ",'',$ics),'UID:'.$uid.'@sprechstunden.invalid'),'stable UID');
$fold=I::fold('SUMMARY:'.str_repeat('Ä',80));
ck(max(array_map('strlen',explode("\r\n",$fold)))<=75,'ICS octet line length');
ck(mb_check_encoding($fold,'UTF-8'),'fold preserves Unicode');
ck(str_replace("\r\n ",'',$fold)==='SUMMARY:'.str_repeat('Ä',80),'fold reversible');
denied(fn()=>I::ics('bad',0,'Test',$a,$b),'invalid UID rejected');
denied(fn()=>I::ics($uid,0,'Test',$b,$a),'invalid calendar interval rejected');
$graph=I::graphPlan($uid,'advisor@example.invalid','visitor@example.invalid','Beratung',$a,$b,true);
ck($graph['dispatch']==='blocked_pending_live_approval','Graph plan cannot dispatch');
ck($graph['body']['onlineMeetingProvider']==='teamsForBusiness'&&$graph['body']['isOnlineMeeting'],'Teams plan explicit');
ck($graph['body']['start']['timeZone']==='UTC','Graph start UTC');
ck($graph['body']['attendees'][0]['emailAddress']['address']==='visitor@example.invalid','explicit test attendee');
ck($graph['body']['transactionId']===I::graphPlan($uid,'advisor@example.invalid','visitor@example.invalid','Other',$a,$b,false)['body']['transactionId'],'Graph transaction stable');
ck(!isset(I::graphPlan($uid,'advisor@example.invalid','visitor@example.invalid','Other',$a,$b,false)['body']['onlineMeetingProvider']),'offline event provider absent');
denied(fn()=>I::graphPlan($uid,'bad','visitor@example.invalid','Other',$a,$b,false),'invalid Graph mailbox');
$m=new MailMessage('visitor@example.invalid','Terminbestätigung','Nur Test',$ics);
$mime=$m->mime('stage@example.invalid',str_repeat('b',32));
ck(str_contains($mime,'multipart/mixed'),'calendar MIME attachment');
ck(str_contains($mime,'multipart/alternative')&&str_contains($mime,'Content-Type: text/plain; charset=UTF-8')&&str_contains($mime,'Content-Type: text/html; charset=UTF-8'),'calendar MIME contains nested plain and HTML alternatives');
ck(preg_match('~Content-Type: text/html; charset=UTF-8\\r\\nContent-Transfer-Encoding: base64\\r\\n\\r\\n([A-Za-z0-9+/=\\r\\n]+)\\r\\n--sma_~',$mime,$encoded)===1&&base64_decode($encoded[1],true)===$m->html(),'HTML MIME payload equals the preview renderer');
$unsafe=new MailMessage('visitor@example.invalid','<img src=x onerror=alert(1)>',"<script>alert(1)</script>\nhttps://example.invalid/join?x=1&y=2.\nhttps://u:pass@example.invalid/private");
$html=$unsafe->html();
ck(!str_contains($html,'<script>')&&!str_contains($html,'<img')&&str_contains($html,'&lt;script&gt;')&&str_contains($html,'&lt;img'),'HTML subject and body escape active markup');
ck(str_contains($html,'href="https://example.invalid/join?x=1&amp;y=2"')&&!str_contains($html,'href="https://u:pass@'),'only validated HTTPS links are made clickable');
ck(!str_contains($unsafe->htmlBody(false),' href=')&&str_contains($unsafe->htmlBody(false),'https://example.invalid/join?x=1&amp;y=2'),'HTML preview renders links without navigation');
ck(str_contains($unsafe->mime('stage@example.invalid',str_repeat('c',64)),'multipart/alternative; boundary="sma_'.str_repeat('c',64).'"'),'plain/HTML mail is a standards-bounded alternative MIME');
ck(str_contains($mime,'filename="termin.ics"'),'named calendar attachment');
ck(str_contains($mime,'=?UTF-8?B?'),'UTF-8 MIME subject encoded');
ck(str_contains($mime,base64_encode('Nur Test')),'plain message content encoded');
ck(str_contains((new MailMessage('a@example.invalid','Test','Text'))->mime('b@example.invalid',str_repeat('c',32)),'text/plain'),'plain mail supported');
denied(fn()=>new MailMessage('bad','Test','Text'),'invalid mail recipient');
denied(fn()=>new MailMessage('a@example.invalid',"Test\r\nBcc: other@example.invalid",'Text'),'subject injection rejected');
denied(fn()=>$m->mime("a@example.invalid\r\nBcc: other@example.invalid",str_repeat('c',32)),'sender injection rejected');
denied(fn()=>$m->mime('a@example.invalid','bad'),'message id injection rejected');
final class FixtureSmtp implements SmtpChannel{
    public array $writes=[];public bool $tls=false;public bool $closed=false;public array $order=[];
    public function __construct(private array $replies){}
    public function read():string{if(!$this->replies)throw new SmtpFailure('response_unavailable');return array_shift($this->replies);}
    public function write(string $data):void{$this->writes[]=$data;$this->order[]=$this->tls?'tls':'plain';}
    public function startTls():void{$this->tls=true;}
    public function close():void{$this->closed=true;}
}
$config=['mode'=>'staging','smtp_test'=>['enabled'=>true,'host'=>'smtp.example.invalid','port'=>587,'username'=>'test-user','password'=>'fixture-only-secret','sender'=>'stage@example.invalid','test_recipient'=>'probe@example.invalid']];
$connects=0;$connector=function()use(&$connects){$connects++;throw new RuntimeException('network must not open');};
denied(fn()=>SmtpProbe::execute($config,false,$connector),'SMTP explicit approval required');
ck($connects===0,'no network before approval');
$off=$config;$off['smtp_test']['enabled']='true';denied(fn()=>SmtpProbe::execute($off,true,$connector),'SMTP boolean strict');
$prod=$config;$prod['mode']='production';denied(fn()=>SmtpProbe::execute($prod,true,$connector),'SMTP production gate');
$bad=$config;$bad['smtp_test']['port']=25;denied(fn()=>SmtpProbe::execute($bad,true,$connector),'plaintext SMTP port denied');
$bad=$config;$bad['smtp_test']['host']='http://smtp.example.invalid';denied(fn()=>SmtpProbe::execute($bad,true,$connector),'invalid SMTP host denied');
$bad=$config;$bad['smtp_test']['test_recipient']='a@example.invalid,b@example.invalid';denied(fn()=>SmtpProbe::execute($bad,true,$connector),'multiple SMTP recipients denied');
$ch=new FixtureSmtp(['220 ready','250-hello','250 STARTTLS','220 go','250-hello','250 AUTH PLAIN LOGIN','235 accepted','250 sender','250 recipient','354 data','250 accepted','221 bye']);
SmtpProbe::execute($config,true,fn()=>$ch);
ck($ch->closed&&$ch->tls,'SMTP TLS and close');
ck($ch->writes[1]==="STARTTLS\r\n",'SMTP requests STARTTLS');
ck($ch->order[3]==='tls'&&str_starts_with($ch->writes[3],'AUTH PLAIN '),'authentication after TLS only');
ck(in_array("RCPT TO:<probe@example.invalid>\r\n",$ch->writes,true),'single configured test recipient');
ck(str_contains($ch->writes[7],"Message-ID:")&&str_ends_with($ch->writes[7],".\r\n"),'SMTP MIME and DATA termination');
ck(!str_contains($ch->writes[7],'fixture-only-secret'),'no credential in mail');
$noTls=new FixtureSmtp(['220 ready','250 AUTH PLAIN']);denied(fn()=>SmtpProbe::execute($config,true,fn()=>$noTls),'no STARTTLS capability fails closed');
ck(count($noTls->writes)===1&&$noTls->closed,'no plaintext AUTH');
$reject=new FixtureSmtp(['220 ready','250 STARTTLS','220 ready','250 AUTH PLAIN','235 accepted','250 sender','550 denied']);denied(fn()=>SmtpProbe::execute($config,true,fn()=>$reject),'recipient rejection handled');
ck(!in_array("DATA\r\n",$reject->writes,true),'rejected recipient no message');
$unknown=new FixtureSmtp(['220 ready','250 STARTTLS','220 ready','250 AUTH PLAIN','235 accepted','250 sender','250 recipient','354 data']);
try{SmtpProbe::execute($config,true,fn()=>$unknown);throw new RuntimeException('Accepted ambiguous send');}catch(SmtpFailure $e){ck($e->getMessage()==='acceptance_unknown','unknown acceptance not silently retried');}
ck($unknown->closed,'ambiguous connection closed');
$implicit=$config;$implicit['smtp_test']['port']=465;
$login=new FixtureSmtp(['220 ready','250 AUTH LOGIN','334 user','334 pass','235 ok','250 sender','250 recipient','354 data','250 accepted','221 bye']);
SmtpProbe::execute($implicit,true,fn()=>$login);
ck(in_array("AUTH LOGIN\r\n",$login->writes,true),'AUTH LOGIN supported on implicit TLS channel');
ck(!in_array("STARTTLS\r\n",$login->writes,true),'implicit TLS no STARTTLS');
// No external credentials, mailbox, Graph or network access in this test.
$exchange=['enabled'=>true,'live_approved'=>true,'auth'=>'exchange_app','host'=>'smtp.office365.com','port'=>587,
    'sender'=>'stage@example.invalid','username'=>'stage@example.invalid','test_recipient'=>'probe@example.invalid',
    'tenant_id'=>'11111111-2222-3333-4444-555555555555','client_id'=>'22222222-3333-4444-5555-666666666666','client_secret'=>'fixture+&= only'];
$oauthConfig=['mode'=>'staging','smtp_test'=>$exchange,'smtp_delivery'=>$exchange];
$handshake=['220 ready','250-hello','250 STARTTLS','220 go','250-hello','250 AUTH LOGIN PLAIN XOAUTH2'];
$oauthChannel=new FixtureSmtp([...$handshake,'235 authenticated','250 sender','250 recipient','354 data','250 accepted','221 bye']);
$requests=[];
$exchangeMock=static function($url,$body)use(&$requests,$oauthChannel){
    parse_str($body,$params);$requests[]=[$url,$params,$oauthChannel->tls];
    return [200,json_encode(['token_type'=>'Bearer','access_token'=>'mock.token-123'])];
};
$testMessage=new MailMessage('probe@example.invalid','OAuth','Test');
SmtpProbe::deliver($oauthConfig,$testMessage,$uid,fn()=>$oauthChannel,$exchangeMock);
ck($requests===[['https://login.microsoftonline.com/'.$exchange['tenant_id'].'/oauth2/v2.0/token',
    ['grant_type'=>'client_credentials','scope'=>'https://outlook.office365.com/.default','client_id'=>$exchange['client_id'],'client_secret'=>$exchange['client_secret']],true]],'Exchange-only app token after STARTTLS');
ck($oauthChannel->writes[3]==='AUTH XOAUTH2 '.base64_encode("user=stage@example.invalid\x01auth=Bearer mock.token-123\x01\x01")."\r\n"&&$oauthChannel->order[3]==='tls','SMTP SASL XOAUTH2 preferred over password methods');
ck(!str_contains(implode('',$oauthChannel->writes),$exchange['client_secret']),'application secret never goes to SMTP');
foreach([['host'=>'smtp.example.invalid'],['auth'=>'unknown'],['password'=>'no-fallback'],['username'=>'other@example.invalid'],['tenant_id'=>'common'],['port'=>465]] as $override){
    denied(fn()=>SmtpProbe::deliverySettings(['mode'=>'staging','smtp_delivery'=>$override+$exchange]),'invalid Exchange configuration rejected');
}
$noOAuth=new FixtureSmtp([...array_slice($handshake,0,5),'250 AUTH PLAIN LOGIN']);
denied(fn()=>SmtpProbe::execute($oauthConfig,true,fn()=>$noOAuth,$exchangeMock),'no password fallback');
denied(fn()=>SmtpProbe::deliver($oauthConfig,new MailMessage('other@example.invalid','Test','Test'),$uid,fn()=>$noOAuth,$exchangeMock),'staging recipient protection before OAuth');
ck(count($requests)===1&&count($noOAuth->writes)===3&&$noOAuth->closed,'no token or credentials sent when unsupported');
foreach([[302,'{}'],[401,'{"error":"private-body"}'],[200,'{}'],[200,'{"access_token":"x","token_type":"Basic"}'],[200,'{"access_token":"bad\\nvalue","token_type":"Bearer"}']] as $fake){
    $deniedChannel=new FixtureSmtp($handshake);
    try{SmtpProbe::execute($oauthConfig,true,fn()=>$deniedChannel,fn()=>$fake);throw new RuntimeException('Unexpected token acceptance');}
    catch(SmtpFailure $error){ck($error->getMessage()==='exchange_token_unavailable'&&count($deniedChannel->writes)===3&&$deniedChannel->closed,'token failure is sanitized and closes the channel');}
}
echo "Delivery formats and SMTP fixture $n checks PASS\n";
