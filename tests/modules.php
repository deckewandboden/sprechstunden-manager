<?php
declare(strict_types=1);
require dirname(__DIR__).'/app/Modules.php';
use SprechstundenManager\Modules;
foreach ([
 [[], 'appointments', false],
 [['appointments'=>1], 'appointments', false],
 [['appointments'=>1,'consultations'=>1], 'appointments', false],
 [['appointments'=>1,'consultations'=>1,'contacts'=>1], 'appointments', false],
 [['appointments'=>1,'consultations'=>1,'contacts'=>1,'calendar'=>1], 'appointments', true],
 [['questions'=>1,'consultations'=>1], 'questions', false],
 [['questions'=>1,'consultations'=>1,'contacts'=>1], 'questions', true],
 [['calendar'=>1,'consultations'=>1], 'calendar', true],
 [['integrations'=>1,'calendar'=>1,'appointments'=>1], 'integrations', false],
 [['integrations'=>1,'calendar'=>1,'appointments'=>1,'consultations'=>1], 'integrations', true],
 [['unknown'=>1], 'unknown', false]
] as [$flags,$module,$expected]) {
 if (Modules::effective($flags,$module)!==$expected) throw new RuntimeException('Module dependency failure: '.$module);
}
if(Modules::activationPlan('questions')!==['consultations','contacts','questions'])throw new RuntimeException('Question activation plan');
if(Modules::missing(['questions'=>1,'consultations'=>1],'questions')!==['contacts'])throw new RuntimeException('Missing contact module');
// Independent business-rule oracle; all 256 configurations x 8 modules.
$required=[
 'consultations'=>['consultations'],
 'contacts'=>['contacts'],
 'calendar'=>['consultations','calendar'],
 'appointments'=>['consultations','contacts','calendar','appointments'],
 'questions'=>['consultations','contacts','questions'],
 'reminders'=>['consultations','contacts','calendar','appointments','reminders'],
 'integrations'=>['consultations','integrations'],
 'reports'=>['consultations','reports'],
];
$codes=array_keys($required);$checks=0;
for($mask=0;$mask<256;$mask++){
 $flags=[];foreach($codes as $i=>$code)$flags[$code]=(bool)($mask&(1<<$i));
 foreach($required as $code=>$needs){
  $missing=array_values(array_filter($needs,fn($n)=>!$flags[$n]));sort($missing);
  $actual=Modules::missing($flags,$code);sort($actual);
  if($actual!==$missing||Modules::effective($flags,$code)!==(!$missing))throw new RuntimeException("Dependency matrix: $mask $code");
  $plan=Modules::activationPlan($code);sort($plan);sort($needs);
  if($plan!==$needs)throw new RuntimeException("Activation plan: $code");
  $checks++;
 }
}
echo "Module dependency test PASS ($checks combinations)\n";
