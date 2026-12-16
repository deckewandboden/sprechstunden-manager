<?php
declare(strict_types=1);
require dirname(__DIR__).'/app/Modules.php';
use SprechstundenManager\Modules;
foreach ([
 [[], 'appointments', false],
 [['appointments'=>1], 'appointments', false],
 [['appointments'=>1,'consultations'=>1], 'appointments', true],
 [['integrations'=>1,'calendar'=>1,'appointments'=>1], 'integrations', false],
 [['integrations'=>1,'calendar'=>1,'appointments'=>1,'consultations'=>1], 'integrations', true],
 [['unknown'=>1], 'unknown', false]
] as [$flags,$module,$expected]) {
 if (Modules::effective($flags,$module)!==$expected) throw new RuntimeException('Module dependency failure: '.$module);
}
echo "Module dependency test PASS\n";
