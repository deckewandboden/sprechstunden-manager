<?php
declare(strict_types=1);
require dirname(__DIR__).'/app/CalendarRules.php';
use SprechstundenManager\CalendarRules as C;
$a=new DateTimeImmutable('2027-01-01T09:00:00Z');
$at=fn(int $m)=>$a->modify("+$m minutes");
$cases=[
 'identical intervals'=>C::overlaps($at(0),$at(30),$at(0),$at(30)),
 'contained interval'=>C::overlaps($at(0),$at(60),$at(15),$at(30)),
 'reverse containment'=>C::overlaps($at(15),$at(30),$at(0),$at(60)),
 'left overlap'=>C::overlaps($at(0),$at(30),$at(15),$at(60)),
 'right overlap'=>C::overlaps($at(15),$at(60),$at(0),$at(30)),
 'left adjacency'=>!C::overlaps($at(0),$at(30),$at(30),$at(60)),
 'right adjacency'=>!C::overlaps($at(30),$at(60),$at(0),$at(30)),
 'separated intervals'=>!C::overlaps($at(0),$at(15),$at(30),$at(60)),
 'exact work window'=>C::available($at(0),$at(60),[[$at(0),$at(60)]],[]),
 'before work window'=>!C::available($at(0),$at(30),[[$at(15),$at(60)]],[]),
 'after work window'=>!C::available($at(30),$at(90),[[$at(0),$at(60)]],[]),
 'split window gap'=>!C::available($at(15),$at(45),[[$at(0),$at(30)],[$at(40),$at(60)]],[]),
 'second work window'=>C::available($at(40),$at(60),[[$at(0),$at(30)],[$at(40),$at(60)]],[]),
 'full day blocked'=>!C::available($at(15),$at(30),[[$at(0),$at(60)]],[[$at(0),$at(60)]]),
 'multiple blockers'=>!C::available($at(30),$at(45),[[$at(0),$at(60)]],[[$at(0),$at(15)],[$at(40),$at(50)]]),
 'minimum duration'=>count(C::generate($at(0),$at(60),5))===12,
 'maximum duration'=>count(C::generate($at(0),$at(480),480))===1,
 'short remainder'=>count(C::generate($at(0),$at(59),30))===1,
 'all slots blocked'=>count(C::generate($at(0),$at(60),30,[[$at(0),$at(60)]]))===0,
 'cross timezone equality'=>!C::overlaps(new DateTimeImmutable('2027-01-01T10:00:00+01:00'),$at(30),$at(30),$at(60))
];
foreach ($cases as $name=>$ok) {if (!$ok) throw new RuntimeException('FAIL: '.$name); echo 'PASS: '.$name.PHP_EOL;}
echo count($cases)." calendar boundary checks PASS\n";
