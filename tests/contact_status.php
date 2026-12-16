<?php
declare(strict_types=1);
require dirname(__DIR__).'/app/bootstrap.php';
require dirname(__DIR__).'/app/Contacts.php';
require dirname(__DIR__).'/app/QuestionStatus.php';
use SprechstundenManager\ContactInput as I;
use SprechstundenManager\Contacts as C;
use SprechstundenManager\QuestionStatus as S;
$n=0;
function ck(bool $ok):void {global $n; ++$n;if(!$ok)throw new RuntimeException("Check $n failed");}
function bad(callable $f):bool {try{$f();return false;}catch(InvalidArgumentException $e){return true;}}
ck(I::email(' A@EXAMPLE.INVALID ')==='a@example.invalid');
ck(I::email('a+b@example.invalid')==='a+b@example.invalid');
foreach(['','abc','a@','@example.invalid','a b@example.invalid',str_repeat('a',255).'@example.invalid'] as $v)ck(bad(fn()=>I::email($v)));
ck(I::name(' Anna ')==='Anna');
ck(I::name('Müller')==='Müller');
ck(I::name(str_repeat('ä',190))===str_repeat('ä',190));
foreach(['','   ',str_repeat('a',191),"a\nb","a\0b"] as $v)ck(bad(fn()=>I::name($v)));
ck(I::subject(' Frage ')==='Frage');
ck(bad(fn()=>I::subject('')));
ck(I::body(" a\nb ")==="a\nb");
ck(strlen(I::body(str_repeat('a',10000)))===10000);
foreach(['',' ',str_repeat('a',10001),"a\0b"] as $v)ck(bad(fn()=>I::body($v)));
foreach([['open','in_progress',true],['open','closed',true],['in_progress','open',true],['in_progress','closed',true],['closed','open',true],['closed','in_progress',false],['open','open',false],['closed','closed',false],['unknown','open',false],['open','unknown',false]] as [$a,$b,$ok])ck(S::allowed($a,$b)===$ok);
$db=SprechstundenManager\database(['dsn'=>getenv('TEST_DSN'),'username'=>getenv('TEST_DB_USER'),'password'=>getenv('TEST_DB_PASSWORD')]);
if($db->query('SELECT DATABASE()')->fetchColumn()!=='sm_test')throw new RuntimeException('Unexpected database');
$org=(int)$db->query('SELECT id FROM organizations LIMIT 1')->fetchColumn();
$id=C::createOrFind($db,$org,'new@example.invalid','Original');
ck($id>0);
ck(C::createOrFind($db,$org,'NEW@example.invalid','Replacement')===$id);
ck(C::find($db,$org,$id)['display_name']==='Original');
ck(C::find($db,0,$id)===null);
C::rename($db,$org,$id,'Updated');
ck(C::find($db,$org,$id)['display_name']==='Updated');
$q=(int)$db->query('SELECT id FROM questions LIMIT 1')->fetchColumn();
ck(S::change($db,$org,$q,'open','in_progress'));
if($n!==40)throw new RuntimeException("Expected 40 checks, got $n");
echo "$n contact and question checks PASS\n";
