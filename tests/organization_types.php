<?php
declare(strict_types=1);
require dirname(__DIR__).'/app/bootstrap.php';
require dirname(__DIR__).'/app/Organization.php';
require dirname(__DIR__).'/app/ConsultationTypes.php';
use SprechstundenManager\Organization as O;
use SprechstundenManager\ConsultationTypes as T;
$db=SprechstundenManager\database(['dsn'=>getenv('TEST_DSN'),'username'=>getenv('TEST_DB_USER'),'password'=>getenv('TEST_DB_PASSWORD')]);
if($db->query('SELECT DATABASE()')->fetchColumn()!=='sm_test')throw new RuntimeException('Unexpected database');
$n=0;function ck(bool $ok):void{global $n;++$n;if(!$ok)throw new RuntimeException("Check $n failed");}
function bad(callable $f):bool{try{$f();return false;}catch(InvalidArgumentException $e){return true;}}
$org=(int)$db->query('SELECT id FROM organizations LIMIT 1')->fetchColumn();
ck(O::get($db,$org)!==null);ck(O::get($db,0)===null);
O::update($db,$org,'Test organization','UTC');
ck(O::get($db,$org)['name']==='Test organization');ck(O::get($db,$org)['timezone']==='UTC');
ck(bad(fn()=>O::update($db,$org,'','UTC')));ck(bad(fn()=>O::update($db,$org,'Test','invalid')));
O::saveBranding($db,$org,['brand_name'=>'Test brand','primary_color'=>'#AABBCC','secondary_color'=>'#112233','theme'=>'dark','density'=>'compact']);
$s=O::settings($db,$org);
ck($s['brand_name']==='Test brand');ck($s['primary_color']==='#aabbcc');ck($s['secondary_color']==='#112233');ck($s['theme']==='dark');ck($s['density']==='compact');
foreach([['primary_color'=>'red'],['theme'=>'invalid'],['density'=>'invalid'],['unknown'=>'x'],['brand_name'=>'']] as $v)ck(bad(fn()=>O::saveBranding($db,$org,$v)));
ck(O::settings($db,0)===[]);
$id=T::create($db,$org,'New type',45);ck($id>0);
ck(count(T::list($db,$org))>=2);ck(T::list($db,0)===[]);
T::update($db,$org,$id,'Updated type',60);
$find=fn()=>array_values(array_filter(T::list($db,$org),fn($r)=>(int)$r['id']===$id))[0];
ck($find()['name']==='Updated type');ck((int)$find()['duration_minutes']===60);
T::setActive($db,$org,$id,false);ck(!(bool)$find()['active']);
ck(!in_array($id,array_map(fn($r)=>(int)$r['id'],T::list($db,$org,true)),true));
T::setActive($db,$org,$id,true);ck((bool)$find()['active']);
ck(bad(fn()=>T::create($db,$org,'Invalid',4)));
ck(bad(fn()=>T::create($db,$org,'',30)));
T::update($db,0,$id,'Unauthorized',30);ck($find()['name']==='Updated type');
echo "$n organization and type checks PASS\n";
