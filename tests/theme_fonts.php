<?php
declare(strict_types=1);
require dirname(__DIR__).'/app/bootstrap.php';
require dirname(__DIR__).'/app/PortalController.php';
use SprechstundenManager\{PortalStore,PortalAuth,PortalController,PortalDenied,Users,ThemeDesign,ThemeDesigner,ThemeFonts,ConfigurationTransfer,Security};
$db=SprechstundenManager\database(['dsn'=>getenv('TEST_DSN'),'username'=>getenv('TEST_DB_USER'),'password'=>getenv('TEST_DB_PASSWORD')]);
if($db->query('SELECT DATABASE()')->fetchColumn()!=='sm_test')throw new RuntimeException('CI only');
Security::start(false);
$checks=[];
function ck(bool $b,string $label):void{global $checks;if(!$b)throw new RuntimeException('FAIL '.$label);$checks[]=$label;}
function denied(callable $fn,string $label):void{try{$fn();}catch(InvalidArgumentException|PortalDenied|PDOException){ck(true,$label);return;}throw new RuntimeException('FAIL accepted '.$label);}
$fixture=base64_decode(trim(file_get_contents(__DIR__.'/theme_font_fixture.b64')),true);
ck(is_string($fixture)&&substr($fixture,0,4)==='wOF2','synthetic WOFF2 fixture');
ThemeFonts::validate($fixture);ck(true,'valid font container');
foreach(['',str_repeat('x',48),substr($fixture,0,40),$fixture.'x',str_repeat('x',ThemeFonts::MAX_BYTES+1)] as $data)denied(fn()=>ThemeFonts::validate($data),'invalid container rejected');
foreach([[4,pack('N',0)],[8,pack('N',1)],[12,pack('n',0)],[12,pack('n',129)],[14,pack('n',1)],[16,pack('N',9*ThemeFonts::MAX_BYTES)],[20,pack('N',0)],[20,pack('N',1000)],[28,pack('N',999999)],[32,pack('N',99)],[36,pack('N',1)],[40,pack('N',999999)],[44,pack('N',99)]] as [$offset,$bytes]){
    $bad=substr_replace($fixture,$bytes,$offset,strlen($bytes));denied(fn()=>ThemeFonts::validate($bad),'invalid WOFF2 header field '.$offset);
}
foreach(['0','500','800','400.0','0400','-1','javascript:1'] as $weight)denied(fn()=>ThemeFonts::weight($weight),'invalid font weight rejected');
ck(ThemeFonts::weight('400')===400&&ThemeFonts::weight('700')===700,'supported font weights');
$create=function(string $name,string $email,string $role='administrator',?int $org=null)use($db):PortalStore{
    if($org===null){$q=$db->prepare('INSERT INTO organizations(name) VALUES(?)');$q->execute([$name]);$org=(int)$db->lastInsertId();}
    $id=Users::create($db,$org,$email,'CI-font-only-password-123!',$role);
    return new PortalStore($db,$org,['id'=>$id,'organization_id'=>$org,'email'=>$email,'roles'=>PortalAuth::roles($db,$id),'session_version'=>PortalAuth::version($db,$id)]);
};
$s=$create('Font source','font-source@example.invalid');$target=$create('Font target','font-target@example.invalid');$viewer=$create('','font-viewer@example.invalid','viewer',$s->org);$guest=new PortalStore($db,$s->org);
$f=new ThemeFonts($s);$d=new ThemeDesigner($s);
ck(ThemeFonts::available($s)===[]&&ThemeFonts::css($s)==='','empty installation no font declarations');
denied(fn()=>$f->save(400,$fixture,false),'explicit usage permission required');
denied(fn()=>$f->save(700,$fixture,true),'bold requires regular');
denied(fn()=>(new ThemeFonts($viewer))->save(400,$fixture,true),'viewer upload denied');
denied(fn()=>(new ThemeFonts($guest))->save(400,$fixture,true),'anonymous upload denied');
$f->save(400,$fixture,true);ck(ThemeFonts::available($s)===[400],'regular font installed');
$row=ThemeFonts::read($guest,400);ck($row['font_data']===$fixture&&$row['sha256']===hash('sha256',$fixture)&&(int)$row['byte_count']===strlen($fixture),'public font data integrity');
ck(ThemeFonts::read($target,400)===null,'organization font isolated');
ck(str_contains(ThemeFonts::css($s),'font-weight:400')&&!str_contains(ThemeFonts::css($s),'font-weight:700'),'regular font declaration only');
$f->save(700,$fixture,true);ck(ThemeFonts::available($s)===[400,700],'bold installed');
ck(str_contains(ThemeFonts::css($s),'font-weight:700'),'bold font declaration');
denied(fn()=>$f->remove(400),'regular removal protected when bold exists');
denied(fn()=>(new ThemeFonts($viewer))->remove(700),'viewer removal denied');
$theme=array_replace(ThemeDesign::DEFAULT,['font_family'=>'corporate']);$d->save(0,$theme);
ck($d->get()['font_family']==='corporate','custom font selection stored');
ck(str_contains(ThemeDesign::css($theme),'--theme-font:SMCorporate'),'custom font stack with local fallback');
$portal=(new PortalController($s))->page('theme','',false,['theme_type'=>'0']);
ck(str_contains($portal,'Eigene Corporate-Schrift')&&str_contains($portal,'font_approved'),'font controls rendered');
ck(str_contains($portal,'@font-face')&&str_contains($portal,'?font=400'),'self-hosted CSS declaration');
$template=$d->saveTemplate('Corporate font',$theme);
$export=$d->export($template);ck(ThemeDesign::decode($export)['design']['font_family']==='corporate'&&!str_contains($export,base64_encode($fixture)),'template has font token not binary data');
$doc=ConfigurationTransfer::decode((new ConfigurationTransfer($s))->export());
(new ConfigurationTransfer($target))->import($doc);
ck((new ThemeDesigner($target))->get()['font_family']==='corporate','configuration transfers corporate font choice');
ck(ThemeFonts::available($target)===[]&&ThemeFonts::css($target)==='','target uses fallback until independent font upload');
$f->remove(700);ck(ThemeFonts::available($s)===[400],'bold removable');
$f->remove(400);ck(ThemeFonts::read($guest,400)===null,'regular removed');
ck($d->get()['font_family']==='corporate','font removal preserves design selection and falls back');
denied(fn()=>$f->remove(400),'missing font rejected');
ck((int)$s->one("SELECT COUNT(*) n FROM audit_events WHERE actor_id=? AND event_code IN ('theme.font_saved','theme.font_removed')",[$s->actor()])['n']===4,'font changes audited');
session_destroy();
foreach($checks as $i=>$label)echo 'PASS '.($i+1).' '.$label.PHP_EOL;
echo 'Corporate font '.count($checks)." checks PASS\n";
