<?php
declare(strict_types=1);
namespace SM;
require __DIR__.'/../app/Core.php';
require __DIR__.'/../app/Schedule.php';
require __DIR__.'/../app/Domain.php';
require __DIR__.'/../app/PublicPage.php';
$n=0;
function test(string $label,callable $fn): void {global $n;if(!$fn())throw new \RuntimeException('FAIL '.$label);$n++;echo "PASS $label\n";}
function rejects(callable $fn): bool {try{$fn();return false;}catch(InputError|Denied){return true;}}
test('escaping',fn()=>e('<script>')==='&lt;script&gt;');
test('invalid url',fn()=>rejects(fn()=>httpsUrl(['link'=>'javascript:alert(1)'],'link')));
test('HTTPS',fn()=>httpsUrl(['link'=>'https://example.invalid/x'],'link')==='https://example.invalid/x');
test('invalid date',fn()=>rejects(fn()=>dateValue(['d'=>'2027-02-29'],'d')));
test('leap year',fn()=>dateValue(['d'=>'2028-02-29'],'d')==='2028-02-29');
test('invalid clock',fn()=>rejects(fn()=>clock(['t'=>'25:01'],'t')));
test('spring shift',fn()=>rejects(fn()=>localDateTime('2027-03-28','02:30',new \DateTimeZone('Europe/Berlin'))));
test('autumn duplicate',fn()=>rejects(fn()=>localDateTime('2027-10-31','02:30',new \DateTimeZone('Europe/Berlin'))));
test('UTC conversion',fn()=>utcString(localDateTime('2027-01-11','11:00',new \DateTimeZone('Europe/Berlin')))==='2027-01-11 10:00:00');
test('module dependency',fn()=>rejects(fn()=>validateModules(['bookings'=>1,'calendar'=>0,'contacts'=>1])));
test('module dependency valid',function(){validateModules(['bookings'=>1,'calendar'=>1,'contacts'=>1]);return true;});
test('advisor can own',function(){own(['id'=>2,'role'=>'advisor'],2);return true;});
test('foreign ownership denied',fn()=>rejects(fn()=>own(['id'=>2,'role'=>'advisor'],1)));
test('reader write denied',fn()=>rejects(fn()=>needWrite(['id'=>2,'role'=>'reader'])));
test('CSV formula safe',fn()=>csvCell('=2+2')==="'=2+2");
test('CSV normal',fn()=>csvCell('Name')==='Name');
test('short password',fn()=>rejects(fn()=>password(['password'=>'tiny'])));
test('password not trimmed',fn()=>password(['password'=>' Long enough! '])===' Long enough! ');
test('zero ID',fn()=>integer(['id'=>'0'],'id',0)===0);
test('bad integer array',fn()=>rejects(fn()=>integer(['id'=>[]],'id')));
test('calendar escaping',fn()=>icsEscape("A,B;C\nD")==='A\\,B\\;C\\nD');
test('calendar folding',fn()=>max(array_map('strlen',explode("\r\n",icsFold(str_repeat('ü',90)))))<=75);
echo "$n unit tests PASS\n";
