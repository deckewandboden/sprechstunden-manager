<?php
declare(strict_types=1);
require dirname(__DIR__).'/app/CalendarRules.php';
use SprechstundenManager\CalendarRules as C;
$n=0;
function check(bool $ok): void { global $n; ++$n; if (!$ok) throw new RuntimeException('Calendar check '.$n.' failed'); }
function rejects(callable $f): bool { try {$f();return false;} catch (InvalidArgumentException $e) {return true;} }
$a=C::local('2027-01-04','09:00','Europe/Berlin');
$b=$a->modify('+30 minutes'); $c=$b->modify('+30 minutes'); $d=$c->modify('+30 minutes');
check(C::timezone('UTC')->getName()==='UTC');
check(rejects(fn()=>C::timezone('Invalid/Zone')));
check($a->format('P')==='+01:00');
check(C::local('2027-07-04','09:00','Europe/Berlin')->format('P')==='+02:00');
check(rejects(fn()=>C::local('2027-02-30','09:00','Europe/Berlin')));
check(rejects(fn()=>C::local('2027-03-28','02:30','Europe/Berlin')));
check(rejects(fn()=>C::local('2027-10-31','02:30','Europe/Berlin')));
check(rejects(fn()=>C::local('2027-01-04','25:00','UTC')));
check(C::duration(5)===5);
check(C::duration(480)===480);
check(rejects(fn()=>C::duration(4)));
check(rejects(fn()=>C::duration(481)));
check(!C::overlaps($a,$b,$b,$c));
check(C::overlaps($a,$c,$b,$d));
check(C::overlaps($a,$d,$b,$c));
check(rejects(fn()=>C::overlaps($b,$a,$c,$d)));
check(C::available($a,$b,[[$a,$d]],[]));
check(!C::available($a,$b,[],[]));
check(!C::available($a,$c,[[$a,$d]],[[$b,$c]]));
check(C::available($a,$b,[[$a,$d]],[[$b,$c]]));
check(!C::available($b,$a,[[$a,$d]],[]));
check(count(C::generate($a,$d,30))===3);
check(count(C::generate($a,$d,30,[[$b,$c]]))===2);
check(count(C::generate($a,$d,40))===2);
check(rejects(fn()=>C::generate($a,$a,30)));
check(rejects(fn()=>C::generate($a,$a->modify('+2 days'),30)));
echo "Calendar rules: $n checks PASS\n";
