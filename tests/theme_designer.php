<?php
declare(strict_types=1);
require_once __DIR__.'/profile_revision_fixture.php';
require dirname(__DIR__).'/app/bootstrap.php';
require dirname(__DIR__).'/app/PortalController.php';
use SprechstundenManager\{PortalStore,PortalAuth,PortalController,PortalDenied,PortalView,Users,Organization,ConsultationTypes,ThemeDesign,ThemeDesigner,ConfigurationTransfer,Security};
$db=SprechstundenManager\database(['dsn'=>getenv('TEST_DSN'),'username'=>getenv('TEST_DB_USER'),'password'=>getenv('TEST_DB_PASSWORD')]);
if($db->query('SELECT DATABASE()')->fetchColumn()!=='sm_test')throw new RuntimeException('CI only');
Security::start(false);
$checks=[];
function ck(bool $b,string $label):void{global $checks;if(!$b)throw new RuntimeException('FAIL '.$label);$checks[]=$label;}
function denied(callable $fn,string $label):void{try{$fn();}catch(InvalidArgumentException|PortalDenied|PDOException){ck(true,$label);return;}throw new RuntimeException('FAIL accepted '.$label);}
$create=function(string $name,string $email)use($db):PortalStore{
    $q=$db->prepare('INSERT INTO organizations(name,timezone) VALUES(?,?)');$q->execute([$name,'Europe/Berlin']);$org=(int)$db->lastInsertId();
    $id=Users::create($db,$org,$email,'CI-theme-only-password-123!','administrator');
    return new PortalStore($db,$org,['id'=>$id,'organization_id'=>$org,'email'=>$email,'roles'=>PortalAuth::roles($db,$id),'session_version'=>PortalAuth::version($db,$id)]);
};
$s=$create('Theme source','theme-source@example.invalid');$target=$create('Theme target','theme-target@example.invalid');$other=$create('Theme other','theme-other@example.invalid');
$org=$s->org;$s->setModules(PortalStore::MODULES);
$make=function(string $role)use($s,$db,$org){$id=Users::create($db,$org,'theme-'.$role.'@example.invalid','CI-theme-only-password-123!',$role);return new PortalStore($db,$org,['id'=>$id,'organization_id'=>$org,'email'=>'theme-'.$role.'@example.invalid','roles'=>PortalAuth::roles($db,$id),'session_version'=>PortalAuth::version($db,$id)]);};
$v=$make('viewer');$ed=$make('editor');$a=$make('advisor');$guest=new PortalStore($db,$org);$theme=new ThemeDesigner($s);
ck($theme->get()===ThemeDesign::DEFAULT,'neutral defaults');
Organization::saveBranding($db,$org,['primary_color'=>'#123456','secondary_color'=>'#654321','theme'=>'dark','density'=>'compact']);
$old=$theme->get();
$legacy=array_diff_key(ThemeDesign::DEFAULT,ThemeDesign::EXTRA,\SprechstundenManager\PortalPalette::DEFAULT);
ck(ThemeDesign::validated($legacy)===ThemeDesign::DEFAULT,'R08.39 theme automatically receives unchanged R02 background defaults');
ck(count(\SprechstundenManager\PortalPalette::PROFILES)===6,'six original Technikportal presets');
ck(count(\SprechstundenManager\PortalPalette::LABELS)===21,'21 individual tokens for each display mode');
foreach(\SprechstundenManager\PortalPalette::PROFILES as $id=>$preset){
    $configured=ThemeDesign::validated(array_replace(ThemeDesign::DEFAULT,$preset['values']));
    ck(count($preset['values'])===43,'complete two mode palette '.$id);
    ck(str_contains(\SprechstundenManager\PortalPalette::css($configured),'--tp-nav-active-bg:'),'actual authenticated CSS '.$id);
    ck($configured['primary_color']===ThemeDesign::DEFAULT['primary_color'],'portal profile does not change public colors '.$id);
}
foreach(['none','circles','lines','diagonal','triangles','grid','dots'] as $pattern){
    $variant=ThemeDesign::validated(array_replace(ThemeDesign::DEFAULT,['hero_pattern'=>$pattern,'portrait_pattern'=>$pattern,'hero_background'=>'gradient','portrait_background'=>'solid']));
    ck($variant['hero_pattern']===$pattern&&$variant['portrait_pattern']===$pattern,'independent allowed patterns '.$pattern);
}
$effective=\SprechstundenManager\PortalPalette::effective(array_replace(ThemeDesign::DEFAULT,['primary_color'=>'#123456']));
ck($effective['portal_palette']==='custom'&&$effective['portal_light_heading']==='#101828'&&$effective['portal_light_text']==='#172033'&&$effective['portal_light_nav_text']==='#d7e5f5','legacy portal uses reference palette without custom branding drift');
ck($effective['primary_color']==='#123456','public branding left unchanged by portal fallback');
$violet=array_replace($effective,\SprechstundenManager\PortalPalette::PROFILES['violett']['values']);
ck(\SprechstundenManager\PortalPalette::effective($violet)===$violet,'saved custom portal palette preserved');
$portalCSS=\SprechstundenManager\PortalPalette::css($effective);
ck(str_contains($portalCSS,'--tp-worktime-surface:#15253b;')&&str_contains($portalCSS,'--tp-worktime-surface:#202020;')&&str_contains($portalCSS,'--tp-worktime-surface:#090909;'),'Reference night surfaces for company, monochrome and high contrast worktime');
$customNight=array_replace($effective,['portal_dark_surface_raised'=>'#eeeeee']);
$customNightCSS=\SprechstundenManager\PortalPalette::css($customNight);
ck(preg_match('/--tp-worktime-surface:#eeeeee;--tp-worktime-ink:(#[0-9a-f]{6});/i',$customNightCSS,$worktimeInk)===1&&ThemeDesign::contrast('#eeeeee',$worktimeInk[1])>=4.5,'Customized worktime raised surface preserved and readable');
ck(str_contains($portalCSS,'--tp-dropzone-surface:#f8fbff;'),'original netstyle light logo dropzone');
$customUpload=array_replace($effective,['portal_light_surface_card'=>'#101010','portal_light_primary'=>'#efaa22','portal_light_text'=>'#ffffff','portal_light_text_secondary'=>'#ffffff']);
foreach([$customUpload,...array_map(fn($profile)=>array_replace($effective,$profile['values']),\SprechstundenManager\PortalPalette::PROFILES)] as $uploadDesign){
    $compiled=\SprechstundenManager\PortalPalette::css($uploadDesign);
    $count=preg_match_all('/html\[data-personal-colors="organization"\][^{}]*\{([^{}]+)\}/',$compiled,$rules);
    ck($count>=2,'both company modes and system-color preference have generated CSS');
    foreach($rules[1] as $rule){
        preg_match('/--tp-dropzone-surface:(#[0-9a-f]{6});/i',$rule,$surface);
        preg_match('/--tp-text:(#[0-9a-f]{6});/i',$rule,$text);
        preg_match('/--tp-text-secondary:(#[0-9a-f]{6});/i',$rule,$secondary);
        ck(isset($surface[1],$text[1],$secondary[1])&&ThemeDesign::contrast($surface[1],$text[1])>=4.5&&ThemeDesign::contrast($surface[1],$secondary[1])>=4.5,'logo dropzone respects configured contrast');
    }
}

ck(str_contains($portalCSS,'--tp-heading:#101828')&&str_contains($portalCSS,'--tp-nav-text:#d7e5f5'),'reference foreground tokens actually emitted');
ck(str_contains($portalCSS,'--tp-nav-active-bg:#ffd400')&&str_contains($portalCSS,'data-personal-colors="contrast"'),'original high contrast actual tokens');
ck(str_contains($portalCSS,'data-personal-colors="monochrome"'),'personal monochrome separate from organization');
ck(\SprechstundenManager\PortalImages::MAX_UPLOAD===10*1024*1024,'image input hard limit 10 MiB');
ck(\SprechstundenManager\PortalImages::uploadLimit()<=\SprechstundenManager\PortalImages::MAX_UPLOAD,'effective image upload respects application limit');

ck($old['primary_color']==='#123456'&&$old['button_color']==='#123456'&&$old['theme']==='dark','legacy branding carried forward');
ck(ThemeDesign::validated($old)===$old,'canonical model');
foreach(ThemeDesign::COLORS as $key){
    denied(fn()=>ThemeDesign::validated(array_replace($old,[$key=>'red;}</style><script>'])), 'injection rejected '.$key);
    denied(fn()=>ThemeDesign::validated(array_replace($old,[$key=>'#fff'])), 'short or invalid color rejected '.$key);
}
foreach(ThemeDesign::OPTIONS as $key=>$values){
    denied(fn()=>ThemeDesign::validated(array_replace($old,[$key=>'arbitrary-value'])),'unlisted option rejected '.$key);
}
denied(fn()=>ThemeDesign::validated(array_replace($old,['font_size'=>16])),'ambiguous numeric token rejected');
denied(fn()=>ThemeDesign::validated($old+['custom_css'=>'body{display:none}']),'arbitrary CSS rejected');
$missing=$old;unset($missing['font_size']);denied(fn()=>ThemeDesign::validated($missing),'missing setting rejected');
denied(fn()=>ThemeDesign::validated(array_replace($old,['header_text'=>"Bad\nHeader"])),'header control characters rejected');
denied(fn()=>ThemeDesign::validated(array_replace($old,['footer_text'=>str_repeat('x',241)])),'footer length bound');
$design=array_replace($old,['primary_color'=>'#F0E000','secondary_color'=>'#ffffff','theme'=>'light','density'=>'comfortable','button_color'=>'#ffee00','font_family'=>'serif','font_size'=>'17','heading_size'=>'34','corner_radius'=>'16','button_radius'=>'999','public_width'=>'1024','light_background'=>'#000000','light_panel'=>'#ffffff','light_text'=>'#777777','dark_background'=>'#ffffff','dark_panel'=>'#000000','dark_text'=>'#777777','header_surface'=>'custom','header_color'=>'#ffffff','header_layout'=>'center','logo_mode'=>'text','header_text'=>'CI public header','footer_surface'=>'custom','footer_color'=>'#000000','footer_layout'=>'split','footer_text'=>'CI public footer']);
$design=ThemeDesign::validated($design);
$originalPalette=ThemeDesign::palette(array_replace(ThemeDesign::DEFAULT,['font_family'=>'humanist','light_panel'=>'#ffffff','light_text'=>'#081b35','header_surface'=>'panel']),'light');
ck($originalPalette['--header-ink']==='#081b35'&&$originalPalette['--footer-ink']==='#081b35','original header and footer use corporate text ink against white');
ck($originalPalette['--theme-font']==='"Segoe UI", Aptos, Arial, sans-serif','original humanist font stack');
$originalFooter=ThemeDesign::palette(array_replace(ThemeDesign::DEFAULT,['primary_color'=>'#014ba4','secondary_color'=>'#041b4a','light_panel'=>'#ffffff','light_text'=>'#081b35']),'light');
ck($originalFooter['--footer-note-ink']==='#607186'&&$originalFooter['--footer-link-ink']==='#355575','original R02 footer text and links');
$customFooter=ThemeDesign::palette(array_replace(ThemeDesign::DEFAULT,['primary_color'=>'#014ba4','secondary_color'=>'#041b4a','footer_surface'=>'custom','footer_color'=>'#050505']),'light');
ck($customFooter['--footer-note-ink']===$customFooter['--footer-ink']&&$customFooter['--footer-link-ink']===$customFooter['--footer-ink'],'custom footer uses contrast-safe configured text');

ck($design['primary_color']==='#f0e000','hex normalization');
foreach(['light','dark'] as $mode){
    $p=ThemeDesign::palette($design,$mode);
    foreach([['--text','--panel'],['--body-ink','--background'],['--muted','--panel'],['--link','--panel'],['--body-link','--background'],['--primary-ink','--primary'],['--sidebar-ink','--sidebar'],['--button-ink','--button-color'],['--header-ink','--header-bg'],['--footer-ink','--footer-bg'],['--footer-note-ink','--footer-bg'],['--footer-link-ink','--footer-bg']] as [$ink,$bg])
        ck(ThemeDesign::contrast($p[$ink],$p[$bg])>=4.5,$mode.' readable '.$ink);
    ck(ThemeDesign::contrast($p['--hero-end'],'#ffffff')>=4.5,$mode.' readable hero');
    ck($p['--base-size']==='17px'&&$p['--heading-size']==='34px'&&$p['--public-width']==='1024px','layout values in '.$mode);
}
$css=ThemeDesign::css($design);
ck(str_contains($css,'prefers-color-scheme:dark')&&str_contains($css,'html[data-theme=dark]'),'system theme stylesheet');
ck(str_contains($css,'--theme-font:Georgia')&&str_contains($css,'--button-color:#ffee00'),'typography and button stylesheet');
ck(!str_contains($css,'CI public header')&&!str_contains($css,'CI public footer'),'plain text not injected into CSS');
foreach([$v,$ed,$a,$guest] as $unauthorized){
    $x=new ThemeDesigner($unauthorized);
    denied(fn()=>$x->get(),'unauthorized designer read');
    denied(fn()=>$x->save(0,$design),'unauthorized global save');
    denied(fn()=>$x->saveTemplate('Forbidden',$design),'unauthorized template creation');
    denied(fn()=>$x->export(),'unauthorized export');
}
$theme->save(0,$design);ck($theme->get()===$design,'global design persists');
ck(Organization::settings($db,$org)['primary_color']==='#f0e000','legacy settings synchronized');
ck((new ThemeDesigner($other))->get()===ThemeDesign::DEFAULT,'other organization unaffected');
ck((bool)$s->one("SELECT id FROM audit_events WHERE actor_id=? AND event_code='theme.organization_saved'",[$s->actor()]),'global design audited');
$globalPage=(new PortalController($s))->page('theme','',false,['theme_type'=>'0']);
ck(str_contains($globalPage,'id="theme-editor"')&&str_contains($globalPage,'id="theme-preview"'),'designer with preview');
$portalOverview=(new PortalController($s))->page('portal_design','',false,[]);
ck(substr_count($portalOverview,'class="profile-list-swatches"')===7,'active and six reference profiles show palette strips');
ck(str_contains($portalOverview,'data-swatch="#1769d2"'),'reference blue visible in profile list');
$portalPage=(new PortalController($s))->page('portal_design','',false,['edit'=>'active']);
ck(strpos($portalPage,'branding-preset-grid')<strpos($portalPage,'name="portal_font_family"'),'reference palette selection precedes typography');

foreach(array_keys(ThemeDesign::DEFAULT) as $key)ck(str_contains($globalPage,'name="'.$key.'"')||str_contains($portalPage,'name="'.$key.'"'),'UI field '.$key);
$one=ConsultationTypes::create($db,$org,'Theme one',30);$two=ConsultationTypes::create($db,$org,'Theme two',30);
$landing=['title'=>'Theme landing','intro'=>'CI landing','privacy'=>'https://example.invalid/privacy','imprint'=>'https://example.invalid/imprint'];
denied(fn()=>$theme->save($one,$design),'landing design requires existing draft');
$s->saveLanding($one,$landing,true);$s->saveLanding($two,$landing,true);
$c=new PortalController($s);$public=new PortalController($guest);
ck(str_contains($public->publicPage($one),'CI public header')&&str_contains($public->publicPage($one),'CI public footer'),'unmodified landing inherits global design');
ck(str_contains($public->publicPage($one),'class="public-legal"'),'legal links remain visible');
$individual=array_replace($design,['header_text'=>'Individual draft header','footer_text'=>'Individual draft footer','public_width'=>'640','theme'=>'dark','button_color'=>'#00ff00','header_layout'=>'split','footer_layout'=>'center','font_family'=>'geometric']);
$theme->save($one,$individual);
ck(!str_contains($public->publicPage($one),'Individual draft header'),'unpublished design not public');
ck(str_contains($c->publicPage($one,true),'Individual draft header'),'actual draft preview displays override');
ck(str_contains($c->publicPage($one,true),'data-header-layout="split"'),'header variant applied');
ck(str_contains($c->publicPage($one,true),'data-footer-layout="center"'),'footer variant applied');
ck(str_contains($c->publicPage($one,true),'--public-width:640px'),'public width applied');
ck($theme->get($two)===$design,'other landing unaffected');
$ed->saveLanding($one,array_replace($landing,['intro'=>'Editor changed content','design'=>ThemeDesign::DEFAULT]),false);
ck($theme->get($one)===$individual,'content save preserves design despite forged design field');
$ed->saveLanding($one,array_replace($landing,['intro'=>'Published by editor']),true);
ck(str_contains($public->publicPage($one),'Individual draft header')&&str_contains($public->publicPage($one),'Individual draft footer'),'published landing uses selected design');
$version=(int)$s->one('SELECT id FROM landing_page_versions WHERE type_id=? ORDER BY id DESC LIMIT 1',[$one])['id'];
$changed=array_replace($design,['header_text'=>'New global header']);
$theme->save(0,$changed);
ck(str_contains($public->publicPage($two),'New global header'),'inherited landing follows global change');
ck(!str_contains($public->publicPage($one),'New global header'),'published override independent of global');
$theme->inherit($one);
ck($theme->get($one)===$changed,'inheritance restored in draft');
ck(str_contains($public->publicPage($one),'Individual draft header'),'inherit change waits for publication');
$ed->restoreLanding($one,$version);
ck($theme->get($one)===$changed,'editor restore preserves inherited draft design');
$restored=json_decode($s->one('SELECT draft_json FROM landing_page_records WHERE type_id=?',[$one])['draft_json'],true,16,JSON_THROW_ON_ERROR);
ck(!isset($restored['design'])&&$restored['intro']==='Published by editor','editor can restore historical content without historical design');
$current=array_replace($individual,['header_text'=>'Current administrator draft']);
$theme->save($one,$current);
$ed->restoreLanding($one,$version);
ck($theme->get($one)===$current,'editor restore preserves administrator custom draft');
ck(str_contains($public->publicPage($one),'Individual draft header'),'editor restore never changes published design');
$s->restoreLanding($one,$version);
ck($theme->get($one)===$individual,'historical version restores design along with content');
$theme->inherit($one);$s->saveLanding($one,$landing,true);
ck(str_contains($public->publicPage($one),'New global header'),'published inherited design follows global');
$theme->save($one,array_replace($individual,['header_text'=>'<script>alert(1)</script>']));
$html=$c->publicPage($one,true);
ck(str_contains($html,'&lt;script&gt;alert(1)&lt;/script&gt;')&&!str_contains($html,'<script>alert(1)</script>'),'free text escaped');
$theme->save($one,$individual);
$readStamp=static function(string $html,string $field):string{
    if(!preg_match('/name="'.preg_quote($field,'/').'" value="([a-f0-9]{64})"/',$html,$matches))throw new RuntimeException('Missing designer revision '.$field);
    return $matches[1];
};
$editor=['theme_type'=>(string)$one];
$opened=$readStamp($theme->render($editor),'design_revision');
$stale=$editor+['design_revision'=>$opened];
$theme->save($one,$changed);
denied(fn()=>$theme->act('theme_inherit',$stale),'old designer cannot reset revised landing design');
denied(fn()=>$theme->act('theme_save',$stale+$individual),'old designer cannot overwrite revised landing design');
ck($theme->get($one)===$changed,'both stale operations leave new design intact');
$fresh=$readStamp($theme->render($editor),'design_revision');
$theme->act('theme_save',$editor+['design_revision'=>$fresh]+$individual);
ck($theme->get($one)===$individual,'fresh designer saves revised landing design');
$template=$theme->saveTemplate('Verein design',$individual);
ck(count($theme->templates())===1,'template created');
ck(ThemeDesign::decode($theme->export($template))['design']===$individual,'template export roundtrip');
ck($theme->get()===$changed,'template creation leaves active design unchanged');
ck($theme->get($one)===$individual,'template creation leaves landing unchanged');
denied(fn()=>$theme->saveTemplate('Verein design',$design),'duplicate template rejected');
$copy=ThemeDesign::decode($theme->export($template));$copy['name']='Company design';
$newId=$theme->import(json_encode($copy,JSON_THROW_ON_ERROR));ck($newId!==$template&&count($theme->templates())===2,'import creates independent template');
$oldTemplate=['theme_type'=>'0','template_id'=>(string)$newId,'template_revision'=>$readStamp($theme->render(['theme_type'=>'0','theme_template'=>(string)$newId]),'template_revision')];
$theme->saveTemplate('Company revised',$changed,$newId);
denied(fn()=>$theme->act('theme_template_delete',$oldTemplate),'old template list cannot delete revised template');
denied(fn()=>$theme->act('theme_save',$oldTemplate+['theme_operation'=>'template_update','template_name'=>'Old name']+$individual),'old template cannot replace newer edits');
ck(ThemeDesign::decode($theme->export($newId))['name']==='Company revised','template rename');
ck(ThemeDesign::decode($theme->export($newId))['design']===$changed,'template update');
ck(ThemeDesign::decode($theme->export($template))['design']===$individual,'other template not altered');
denied(fn()=>$theme->saveTemplate('Verein design',$changed,$newId),'rename conflict rejected');
$foreign=new ThemeDesigner($other);
denied(fn()=>$foreign->template($template),'cross-organization read rejected');
denied(fn()=>$foreign->delete($template),'cross-organization delete rejected');
denied(fn()=>$foreign->saveTemplate('Forged',$design,$template),'cross-organization overwrite rejected');
denied(fn()=>$theme->export($template,$one),'ambiguous export scope rejected');
denied(fn()=>$theme->import('not json'),'invalid import file rejected');
denied(fn()=>$theme->import(str_repeat('x',ThemeDesign::MAX_BYTES+1)),'oversized template rejected');
$bad=$copy;$bad['design']['external_css']='https://example.invalid/inject.css';denied(fn()=>$theme->import(json_encode($bad,JSON_THROW_ON_ERROR)),'unknown CSS token rejected');
$bad=$copy;$bad['users']=[];denied(fn()=>$theme->import(json_encode($bad,JSON_THROW_ON_ERROR)),'unexpected private data field rejected');
$loaded=$theme->render(['theme_type'=>(string)$one,'theme_template'=>(string)$newId]);
ck(str_contains($loaded,'Company revised')&&str_contains($loaded,'Erst Speichern'),'template load preview not apply');
ck($theme->get($one)===$individual,'template load does not mutate draft');
$theme->delete($newId);ck(count($theme->templates())===1&&$theme->get($one)===$individual,'deletion does not change copied design');
$s->setModules(['contacts']);denied(fn()=>$theme->save($one,$design),'disabled landing module denies theme mutation');
ck($theme->get()===$changed,'organization designer independent of optional modules');
$s->setModules(PortalStore::MODULES);
$portable=(new ConfigurationTransfer($s))->export();$doc=ConfigurationTransfer::decode($portable);
ck($doc['format']===ConfigurationTransfer::FORMAT&&$doc['theme']===$changed,'configuration v2 includes global theme');
ck(count($doc['templates'])===1&&$doc['templates'][0]['design']===$individual,'configuration v2 includes template');
$active=array_values(array_filter($doc['types'],fn($t)=>$t['name']==='Theme one'))[0];ck($active['landings'][0]['design']===$individual,'configuration v2 includes landing draft design');
ck(!str_contains($portable,'theme-source@example.invalid'),'configuration does not export user credentials');
$legacy=$doc;$legacy['format']=ConfigurationTransfer::LEGACY;foreach($legacy['topics'] as &$topic)unset($topic['reminder']);unset($topic);unset($legacy['organization']['calendar_policy'],$legacy['organization']['calendar_default_hours']);unset($legacy['theme'],$legacy['templates'],$legacy['unassigned_landings']);foreach($legacy['types'] as &$t){$t['landing']=$t['landings'][0]??null;unset($t['landings'],$t['defaults'],$t['announcement']);if($t['landing'])unset($t['landing']['design']);}unset($t);
$upgraded=ConfigurationTransfer::validate($legacy);ck($upgraded['format']===ConfigurationTransfer::FORMAT&&$upgraded['templates']===[],'legacy configuration upgrades');
ck($upgraded['theme']['primary_color']===$doc['branding']['primary_color'],'legacy branding preserved');
$bad=$doc;$bad['theme']['theme']='dark';denied(fn()=>ConfigurationTransfer::validate($bad),'inconsistent base theme rejected');
$bad=$doc;$bad['templates'][]=$bad['templates'][0];denied(fn()=>ConfigurationTransfer::validate($bad),'duplicate portable template rejected');
(new ConfigurationTransfer($target))->import($doc);
$targetTheme=new ThemeDesigner($target);ck($targetTheme->get()===$changed,'global design transferred');
ck(count($targetTheme->templates())===1,'named template transferred');
$targetType=(int)$target->one('SELECT id FROM consultation_types WHERE organization_id=? AND name=?',[$target->org,'Theme one'])['id'];
ck($targetTheme->get((int)$target->one('SELECT id FROM landing_page_records WHERE type_id=? AND organization_id=?',[$targetType,$target->org])['id'])===$individual,'landing design transferred');
ck($target->one('SELECT published_json FROM landing_page_records WHERE type_id=?',[$targetType])['published_json']===null,'configuration transfer never publishes');
$busy=$create('Existing template target','theme-busy@example.invalid');(new ThemeDesigner($busy))->saveTemplate('Existing',$design);
ck(!(new ConfigurationTransfer($busy))->ready(),'configuration import protects existing design templates');
// Source-exact Hotspot Studio designs, all prior designs and independent scale/direction.
foreach(['hotspot_circles','hotspot_halo','hotspot_lines','hotspot_diagonal','hotspot_triangles','hotspot_grid','hotspot_dots'] as $pattern){
    $variant=ThemeDesign::validated(array_replace(ThemeDesign::DEFAULT,['hero_pattern'=>$pattern,'portrait_pattern'=>$pattern]));
    ck($variant['hero_pattern']===$pattern&&$variant['portrait_pattern']===$pattern,'original Hotspot motif '.$pattern);
}
foreach(['hotspot_outer','hotspot_stage','hotspot_contact','hotspot_details'] as $background){
    $variant=ThemeDesign::validated(array_replace(ThemeDesign::DEFAULT,['hero_background'=>$background,'portrait_background'=>$background]));
    ck($variant['hero_background']===$background&&$variant['portrait_background']===$background,'original Hotspot surface '.$background);
}
foreach(['right','left','bottom','top','radial','original'] as $direction){
    $variant=ThemeDesign::validated(array_replace(ThemeDesign::DEFAULT,['hero_gradient_direction'=>$direction,'portrait_gradient_direction'=>$direction]));
    ck($variant['hero_gradient_direction']===$direction&&$variant['portrait_gradient_direction']===$direction,'gradient direction '.$direction);
}
foreach(['25','100','175','400'] as $scale){
    $variant=ThemeDesign::validated(array_replace(ThemeDesign::DEFAULT,['hero_pattern_scale'=>$scale]));
    ck((float)ThemeDesign::palette($variant,'light')['--hero-pattern-scale']===(float)((int)$scale/100),'validated pattern scale '.$scale);
    ck(ThemeDesign::palette($variant,'light')['--portrait-pattern-scale']==='1','portrait scale independent '.$scale);
}
foreach(['24','401','-5','100.1','100px','1e2','100; color:red','0100'] as $badScale)denied(fn()=>ThemeDesign::validated(array_replace(ThemeDesign::DEFAULT,['hero_pattern_scale'=>$badScale])),'invalid scale rejected '.$badScale);
$custom=array_replace(ThemeDesign::DEFAULT,['hero_pattern'=>'hotspot_circles','portrait_pattern'=>'hotspot_halo','hero_pattern_scale'=>'200','portrait_pattern_scale'=>'75','hero_gradient_direction'=>'right','portrait_gradient_direction'=>'top','hero_background'=>'gradient','portrait_background'=>'hotspot_stage','portrait_hotspot_palette'=>'custom']);
$theme->save($one,$custom);ck($theme->get($one)===$custom,'Hotspot independent settings saved');
ck(str_contains($c->publicPage($one,true),'data-hero-pattern="hotspot_circles"'),'actual Hotspot draft pattern');
ck(!str_contains($public->publicPage($one),'data-hero-pattern="hotspot_circles"'),'Hotspot draft separated from public');
$s->saveLanding($one,$landing,true);
ck(str_contains($public->publicPage($one),'data-hero-gradient-direction="right"')&&str_contains($public->publicPage($one),'--portrait-pattern-scale:0.75'),'published geometry and scale from saved design');
ck($theme->get($two)===$changed,'new settings do not leak to other offer');
ck(ThemeDesign::decode($theme->export(0,$one))['design']===$custom,'Hotspot portable design roundtrip');
// R08.42 modular layout, inheritance, validation, authorization and persisted individual overrides.
$L=\SprechstundenManager\LandingLayout::class;
ck($L::DEFAULT===array_intersect_key(ThemeDesign::DEFAULT,$L::DEFAULT),'layout defaults R02');
ck(ThemeDesign::validated(array_diff_key(ThemeDesign::DEFAULT,$L::DEFAULT))===ThemeDesign::DEFAULT,'old design gets all layout defaults');
foreach($L::OPTIONS as $k=>$opts)foreach(array_keys($opts) as $value){
    ck(ThemeDesign::validated(array_replace(ThemeDesign::DEFAULT,[$k=>$value]))[$k]===$value,'valid layout '.$k.' '.$value);
}
$base=array_replace(ThemeDesign::DEFAULT,['avatar_position'=>'left','nameplate_position'=>'right','hero_heading_align'=>'center']);
$merged=$L::merge($base,['avatar_position'=>'right','public_role_label'=>'Trainer'],['avatar_position'=>'inherit','nameplate_position'=>'left','public_role_label'=>'Coach']);
ck($merged['design']['avatar_position']==='right','person overrides offer');
ck($merged['design']['nameplate_position']==='left','person-offer overrides person default');
ck($merged['design']['hero_heading_align']==='center','untouched offer field follows offer');
ck($merged['label']==='Coach','public role label inherits independently');
ck($merged['keys']===['avatar_position','nameplate_position'],'only explicit fields locked');
ck($L::merge($base,['avatar_position'=>'original'])['design']['avatar_position']==='original','explicit R02 distinct from inherit');
denied(fn()=>$L::clean(['avatar_position'=>'javascript:bad']),'invalid person position denied');
denied(fn()=>$L::clean(['footer_links_align'=>'off']),'legal links cannot be hidden');
denied(fn()=>$L::clean(['role'=>'administrator']),'display settings cannot assign permissions');
denied(fn()=>$L::clean(['public_role_label'=>str_repeat('x',101)]),'public label length bounded');
$L::save($a,$a->actor(),0,['layout_mode'=>'individual','avatar_position'=>'left','nameplate_position'=>'center','public_role_label'=>'Trainer']);
ck($L::preferences($a,$a->actor())===['avatar_position'=>'left','nameplate_position'=>'center','public_role_label'=>'Trainer'],'person settings persist');
ck($L::resolve($guest,$base,$a->actor(),$one)['design']['avatar_position']==='left','actual resolution for public');
denied(fn()=>$L::save($a,$s->actor(),0,['layout_mode'=>'default']),'advisor cannot alter other profile');
denied(fn()=>$L::save($other,$a->actor(),0,['layout_mode'=>'default']),'foreign organization blocked');
denied(fn()=>$L::save($v,$v->actor(),0,['layout_mode'=>'individual']),'viewer cannot write public host layout');
denied(fn()=>$L::save($a,$a->actor(),$one,['layout_mode'=>'individual','avatar_position'=>'right']),'unassigned offer denied');
ck(!isset($L::offers($a,$a->actor())[$one]),'unassigned offer absent from profile form');
$future=(new DateTimeImmutable('next monday',new DateTimeZone('Europe/Berlin')))->format('Y-m-d');
$openDraft=array_replace($landing,['sections'=>['appointment','advisors','questions'],'open_settings'=>['enabled'=>'1','host'=>(string)$a->actor(),'first'=>$future,'last'=>$future,'start'=>'11:00','end'=>'12:00','repeat'=>'once','format'=>'online','place'=>'','link'=>'https://teams.microsoft.com/l/meetup-join/test','exceptions'=>'']]);
$c->act('profile',['profile_revision'=>renderedProfileRevision($s,$a->actor()),'id'=>(string)$a->actor(),'name'=>'CI Trainer','email'=>'','phone'=>'','bio'=>'','published'=>'1']);
$s->saveLanding($one,$openDraft,true);
ck(isset($L::offers($a,$a->actor())[$one]),'assigned offer shown');
(new PortalController($a))->act('public_layout_self',['id'=>(string)$a->actor(),'offer'=>(string)$one,'layout_mode'=>'individual','avatar_position'=>'off','nameplate_position'=>'right','public_role_label'=>'Coach']);
$actual=$public->publicPage($one);
ck(str_contains($actual,'data-avatar-position="off"')&&str_contains($actual,'data-nameplate-position="right"'),'public page resolves per-offer personal layout');
ck(str_contains($actual,'CI Trainer')&&str_contains($actual,'Coach'),'public nameplate without avatar');
ck(str_contains($actual,'class="public-legal"'),'personal layout preserves legal links');
ck($L::resolve($guest,$base,$a->actor(),$two)['design']['avatar_position']==='left','other offer unaffected');
$L::save($a,$a->actor(),$one,['layout_mode'=>'default']);
ck($L::resolve($guest,$base,$a->actor(),$one)['design']['avatar_position']==='left','offer reset restores personal defaults');
$L::save($a,$a->actor(),0,['layout_mode'=>'default']);
ck($L::resolve($guest,$base,$a->actor(),$one)['keys']===[],'person default resets completely');
ck($L::resolve($guest,$base,$a->actor(),$one)['design']===$base,'person default follows offer exactly');
// R08.43: source-based portal typography, fine positions and component design.
$LS=\SprechstundenManager\LandingStyle::class;
ck(ThemeDesign::DEFAULT['portal_font_size']==='13'&&ThemeDesign::DEFAULT['portal_heading_size']==='24','master desktop typography separate from R02');
ck(ThemeDesign::DEFAULT['font_size']==='15','legacy landing font stays unchanged');
ck(ThemeDesign::validated(array_diff_key(ThemeDesign::DEFAULT,$LS::DEFAULT))===ThemeDesign::DEFAULT,'old design gets original component styles');
foreach($LS::RANGES as $k=>[$lo,$hi]){
    foreach([$lo,$hi] as $n)ck($LS::clean($k,(string)$n)===(string)$n,'validated range '.$k.' '.$n);
    denied(fn()=>$LS::clean($k,(string)($hi+1)),'range overflow '.$k);
    denied(fn()=>$LS::clean($k,'0;display:none'),'CSS injection '.$k);
}
$componentUi=$theme->render(['theme_type'=>'0']);foreach($LS::DEFAULT as $k=>$v)ck(str_contains($componentUi,'name="'.$k.'"'),'component control '.$k);
$cd=array_replace(ThemeDesign::DEFAULT,['question_section_style'=>'custom','question_bg'=>'#ffffff','question_ink'=>'#ffffff','avatar_offset_x'=>'-25','avatar_scale'=>'120','portal_font_size'=>'12']);
$vars=ThemeDesign::palette($cd,'light');
// Explicit custom colors must be rendered exactly; automatic contrast is a separate action.
ck($vars['--ls-question-ink']==='#ffffff','component explicit color preserved');
ck($vars['--ls-question-bg']==='#ffffff','component explicit background preserved');
ck(ThemeDesign::ink('#ffffff','#ffffff')==='#000000','contrast helper resolves unreadable colors');
ck($vars['--ls-avatar-offset-x']==='-25px'&&$vars['--ls-avatar-scale']==='1.2','component server positioning tokens');
ck($vars['--portal-base-size']==='12px'&&$vars['--base-size']==='15px','portal and landing typography independent');
ck($L::merge($cd,['avatar_offset_x'=>'42','question_field_bg'=>'#112233'])['design']['avatar_offset_x']==='42','personal fine positioning');
ck($L::clean(['avatar_offset_x'=>'','question_field_bg'=>''])===[],'empty personal controls inherit');
denied(fn()=>$L::clean(['question_field_bg'=>'red;display:none']),'personal color injection refused');
// Fully persisted offer import, duplication and complete deletion with normal DB paths.
$O=\SprechstundenManager\OfferDemo::class;
$demo=['format'=>$O::FORMAT,'name'=>'CI complete demo','duration'=>60,'brand'=>'CI demo','profile'=>['name'=>'CI Demo Host','email'=>'demo@example.invalid','phone'=>'','bio'=>''],'landing'=>$openDraft,'design'=>['primary_color'=>'#014ba4']];
$demo['landing']['title']='CI Demo Offer';
$demoJson=json_encode($demo,JSON_THROW_ON_ERROR);
denied(fn()=>$O::import($a,$demoJson,$a->actor(),'',false,true),'non-admin demo import refused');
denied(fn()=>$O::import($s,json_encode($demo+['images'=>['logo'=>'data:image/png;base64,abc']],JSON_THROW_ON_ERROR),$s->actor(),'',false,true),'image payload in JSON rejected');
denied(fn()=>$O::import($s,$demoJson,$s->actor(),'',true,true),'branding import requires separate images');
$demoId=$O::import($s,$demoJson,$s->actor(),'',false,true);
$guest->publicPageId=0;
ck($s->type($demoId)['name']==='CI complete demo','demo normal type in database');
ck($guest->publicLanding($demoId)['title']==='CI Demo Offer','demo actually publicly published');
ck($guest->publicLanding($demoId)['open']['host']===$s->actor(),'import binds actual existing user');
ck($guest->publicLanding($demoId)['open']['link']==='','no invented Teams link');
ck($guest->publicLanding($demoId)['design']['primary_color']==='#014ba4','imported actual theme');
ck((bool)$s->one('SELECT id FROM theme_templates WHERE organization_id=? AND name=?',[$s->org,'CI complete demo – Design']),'independent editable design template');
denied(fn()=>$O::import($s,$demoJson,$s->actor(),'',false,true),'duplicate demo import prevented');
$copied=$O::duplicate($s,$demoId,'CI copied offer');
ck($s->type($copied)['name']==='CI copied offer','normal duplicate type');
ck($s->one('SELECT published_json FROM landing_page_records WHERE type_id=?',[$copied])['published_json']===null,'copy remains unpublished');
denied(fn()=>$O::delete($s,$copied),'type with associated landing protected');
$actionFields=static function(int $page)use($s):array{
    return ['id'=>(string)$page,'landing_revision'=>PortalStore::landingRevision($s->landingRecord($page))];
};
$copiedPage=(int)$s->one('SELECT id FROM landing_page_records WHERE type_id=?',[$copied])['id'];$c->act('landing_delete',$actionFields($copiedPage));
$O::delete($s,$copied);ck(!$s->one('SELECT id FROM consultation_types WHERE id=?',[$copied]),'copy deleted with landing data');
denied(fn()=>$O::delete($s,$demoId),'published type protected');
$demoPage=(int)$s->one('SELECT id FROM landing_page_records WHERE type_id=?',[$demoId])['id'];$c->act('landing_unpublish',$actionFields($demoPage));denied(fn()=>$c->act('landing_delete',$actionFields($demoPage)),'planned sessions protected from landing deletion');foreach($s->rows('SELECT id FROM open_session_plans WHERE page_id=?',[$demoPage]) as $plan)(new \SprechstundenManager\OpenSessionPlans($s))->remove((int)$plan['id'],'delete');$c->act('landing_delete',$actionFields($demoPage));
denied(fn()=>$O::delete($s,$demoId),'publication history preserved after page deletion');
ck((bool)$s->one('SELECT id FROM users WHERE id=?',[$s->actor()]),'existing login survives demo deletion');
session_destroy();
foreach($checks as $i=>$label)echo 'PASS '.($i+1).' '.$label.PHP_EOL;
echo 'Theme designer '.count($checks)." checks PASS\n";
