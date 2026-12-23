<?php
declare(strict_types=1);
require dirname(__DIR__).'/app/ContactInput.php';
require dirname(__DIR__).'/app/SmtpProbe.php';
use SprechstundenManager\{SmtpProbe,SmtpFailure,MailMessage};
if(getenv('CI')!=='true'||getenv('SM_TEST_ISOLATED')!=='1')throw new RuntimeException('CI only');
function ck($v,$m){if(!$v)throw new RuntimeException('FAIL '.$m);echo 'PASS '.$m.PHP_EOL;}
$cfg=['mode'=>'staging','smtp_delivery'=>['enabled'=>true,'live_approved'=>true,'host'=>'localhost','port'=>587,'username'=>'fixture','password'=>'fixture-secret','sender'=>'stage@example.invalid','test_recipient'=>'capture@example.invalid']];
foreach([587,465] as $port){$cfg['smtp_delivery']['port']=$port;SmtpProbe::deliver($cfg,new MailMessage('capture@example.invalid','Echter TLS-Test Ä',"Test\n.line\nTermin 11 Uhr"),hash('sha256','ci-'.$port));ck(true,'native TLS '.$port.' accepted');}
try{SmtpProbe::deliver($cfg,new MailMessage('foreign@example.invalid','Blocked','Body'),hash('sha256','blocked'));throw new RuntimeException('foreign mail accepted');}catch(SmtpFailure $e){ck($e->getMessage()==='recipient_not_approved','staging recipient protection');}
$cfg['smtp_delivery']['port']=587;
foreach(['reject'=>'command_rejected_550','unknown'=>'acceptance_unknown'] as $name=>$expect){$email=$name.'@example.invalid';$cfg['smtp_delivery']['test_recipient']=$email;try{SmtpProbe::deliver($cfg,new MailMessage($email,'CI '.$name,'Body'),hash('sha256',$name));throw new RuntimeException('failure accepted');}catch(SmtpFailure $e){ck($e->getMessage()===$expect,'native SMTP '.$name);}}
$cfg['smtp_delivery']['host']='127.0.0.1';$cfg['smtp_delivery']['test_recipient']='capture@example.invalid';
try{SmtpProbe::deliver($cfg,new MailMessage('capture@example.invalid','Invalid certificate','Body'),hash('sha256','bad-host'));throw new RuntimeException('wrong peer accepted');}catch(SmtpFailure $e){ck($e->getMessage()==='tls_failed','wrong certificate identity rejected');}
