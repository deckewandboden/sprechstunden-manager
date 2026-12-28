<?php
declare(strict_types=1);
require dirname(__DIR__).'/app/bootstrap.php';require dirname(__DIR__).'/app/PortalController.php';
use SprechstundenManager\{Config,PortalStore,PortalAuth,PortalController,OfferDemo,ConsultationTypes,SessionWorkspace,ThemeDesigner,ThemeDesign,PortalPalette,PortalDesignWorkspace,Modules};
if(getenv('CI')!=='true'||getenv('SM_TEST_ISOLATED')!=='1')throw new RuntimeException('CI only');
$c=Config::load(dirname(__DIR__).'/private/config.json');$db=\SprechstundenManager\database($c['database']);$f=json_decode(file_get_contents('/tmp/sm-r0856-fixture.json'),true);
$admin=$f['admin'];$org=(int)$db->query('SELECT id FROM organizations')->fetchColumn();$s=new PortalStore($db,$org,['id'=>$admin,'organization_id'=>$org,'email'=>'webadmin@example.invalid','roles'=>PortalAuth::roles($db,$admin)]);$c=new PortalController($s);
function ck($v,$msg){if(!$v)throw new RuntimeException($msg);echo "PASS $msg\n";}
ck(count($s->rows('SELECT id FROM landing_page_records WHERE organization_id=?',[$org]))===5,'Five independent pages');
ck(count($s->advisors())===11,'Eleven advisors');
ck(count((new SessionWorkspace($s))->events())>=13,'Recurring calendar records');
$copy=OfferDemo::duplicate($s,$f['type'],'Kopie – CI');
ck(count($s->rows('SELECT id FROM landing_page_records WHERE organization_id=? AND type_id=?',[$org,$copy]))===2,'Type duplicate retains two independent drafts without ID collision');
foreach($s->rows('SELECT draft_json FROM landing_page_records WHERE type_id=?',[$copy]) as $r)ck(!isset(json_decode($r['draft_json'],true)['open']),'duplicate does not copy calendar reservation');
ck($s->landingRecord($f['unassigned'])['type_id']===null,'Independent unassigned page unchanged by duplicate');
$c->act('landing_assign',['id'=>(string)$copy,'landing_id'=>(string)$f['unassigned']]);
ck($s->landingType($f['unassigned'])===$copy,'Assign independent page');
$disposable=$s->saveLanding(0,['title'=>'CI disposable draft'],false,0);
$c->act('landing_delete',['id'=>(string)$disposable,'landing_revision'=>PortalStore::landingRevision($s->landingRecord($disposable))]);
ck(!$s->one('SELECT id FROM landing_page_records WHERE id=?',[$disposable]),'Delete draft');
$profile=array_intersect_key(ThemeDesigner::global($s),array_flip(PortalDesignWorkspace::SETTINGS)+PortalPalette::DEFAULT);
$profile['portal_light_primary']='#164a80';$profile['portal_dark_primary']='#74a5de';$profile['portal_palette']='custom';
$workspace=new PortalDesignWorkspace($s);
$beforeExport=ThemeDesigner::global($s);
$beforeSettings=$s->rows('SELECT setting_key,setting_value FROM organization_settings WHERE organization_id=? ORDER BY setting_key',[$org]);
$beforeAudit=$s->one('SELECT COUNT(*) AS n FROM audit_events')['n'];
$export=$workspace->exportProfile($profile+['operation'=>'export','profile_name'=>'unsaved export']);
ck($export['format']==='sprechstunden-manager/portal-palette/v1'&&$export['values']['portal_light_primary']==='#164a80'&&count($export['values'])===count($profile)&&count(array_filter($export['values'],'is_string'))===count($profile),'Portal palette export returns complete unsaved editor values as importable strings');
ck(ThemeDesigner::global($s)===$beforeExport&&$s->rows('SELECT setting_key,setting_value FROM organization_settings WHERE organization_id=? ORDER BY setting_key',[$org])===$beforeSettings&&$s->one('SELECT COUNT(*) AS n FROM audit_events')['n']===$beforeAudit,'Palette download never changes active design, stored profiles or audit log');
try{$workspace->exportProfile(['portal_light_primary'=>'#164a80']);throw new RuntimeException('Partial palette export accepted');}catch(\InvalidArgumentException $expected){echo "PASS Incomplete palette export rejected\n";}
$paletteStamps=static function(string $name='')use($workspace):array{
    $html=$workspace->render($name,true,$name===''?'active':'profile');
    $out=[];
    foreach(['active_revision','profile_revision'] as $key){
        if(preg_match('/name="'.$key.'" value="([a-f0-9]{64})"/',$html,$m))$out[$key]=$m[1];
    }
    return $out;
};
$beforeActive=$paletteStamps();
$c->act('portal_design_save',$profile+['operation'=>'profile','profile_name'=>'CI Palette']);
ck(str_contains($c->page('portal_design'),'CI Palette'),'Save named colour profile');
$c->act('portal_design_save',$paletteStamps('CI Palette')+$profile+['operation'=>'duplicate','selected_profile'=>'CI Palette','profile_name'=>'CI Palette copy']);
ck(str_contains($c->page('portal_design'),'CI Palette copy'),'Duplicate named colour profile');
$c->act('portal_design_save',$paletteStamps('CI Palette copy')+$profile+['operation'=>'rename','selected_profile'=>'CI Palette copy','profile_name'=>'CI Palette renamed']);
ck(str_contains($c->page('portal_design'),'CI Palette renamed'),'Rename named colour profile');
$c->act('portal_design_save',$paletteStamps('')+$profile+['operation'=>'save']);
try{$c->act('portal_design_save',$beforeActive+$profile+['operation'=>'save']);throw new RuntimeException('Outdated active editor accepted');}catch(\InvalidArgumentException $expected){ck(str_contains($expected->getMessage(),'Stand hat sich geändert'),'Stale active design rejected');}
$oldCopy=$paletteStamps('CI Palette renamed');
$revised=array_replace($profile,['portal_light_primary'=>'#234567']);
$c->act('portal_design_save',$oldCopy+$revised+['operation'=>'profile','selected_profile'=>'CI Palette renamed','profile_name'=>'CI Palette renamed']);
foreach(['delete','activate','rename','duplicate','profile','save'] as $op){
    try{$c->act('portal_design_save',$oldCopy+$profile+['operation'=>$op,'selected_profile'=>'CI Palette renamed','profile_name'=>'Stale profile']);throw new RuntimeException('Outdated profile accepted '.$op);}
    catch(\InvalidArgumentException $expected){ck(str_contains($expected->getMessage(),'Stand hat sich geändert'),'Stale profile rejected '.$op);}
}
ck(ThemeDesigner::global($s)['portal_light_primary']==='#164a80'&&ThemeDesigner::global($s)['portal_dark_primary']==='#74a5de','Persist independent light and dark colors');
$c->act('portal_design_save',$paletteStamps('CI Palette renamed')+['operation'=>'delete','selected_profile'=>'CI Palette renamed']);
ck(!str_contains($c->page('portal_design'),'CI Palette renamed'),'Delete named color profile');
ck(str_contains($c->page('portal_design'),'netstyle Blau'),'Built-in palette is listed as editable record');
$before=ThemeDesigner::global($s);
$c->act('portal_design_save',$paletteStamps('Violett')+['operation'=>'delete','selected_profile'=>'Violett']);
ck(!str_contains($c->page('portal_design'),'Violett'),'Deleted preset stays deleted');
ck(ThemeDesigner::global($s)===$before,'Deleting preset preserves live design');
$c->act('portal_design_save',$paletteStamps('CI Palette')+['operation'=>'activate','selected_profile'=>'CI Palette']);
ck(ThemeDesigner::global($s)['portal_light_primary']==='#164a80','Named profile activation works without editor fields');
ck(Modules::effective(['consultations'=>true,'integrations'=>true],'integrations'),'Graph independent of appointments/calendar');

// Independent numerical IDs may coincide; type deletion must never delete another page's style.
$page=(int)$f['published'];
ck(!$s->one('SELECT id FROM consultation_types WHERE id=?',[$page]),'Fixture page ID not yet used by a type');
$s->run('INSERT INTO consultation_types(id,organization_id,name,duration_minutes) VALUES(?,?,?,?)',[$page,$org,'CI unrelated colliding type',30]);
$key='public_layout_'.$admin.'_'.$page;
$s->setting($key,'{"nameplate_bg":"#9254d4"}');
OfferDemo::delete($s,$page);
ck($s->one('SELECT setting_value FROM organization_settings WHERE organization_id=? AND setting_key=?',[$org,$key])['setting_value']==='{"nameplate_bg":"#9254d4"}','Type ID collision preserves independent page override');
$s->run('DELETE FROM organization_settings WHERE organization_id=? AND setting_key=?',[$org,$key]);

/* A record editor must never depend on whether a contact is in a limited
 * overview or matches the previous global search. Test with 502 isolated
 * contacts, then roll back the entire fixture. */
$db->beginTransaction();
try{
    for($i=1;$i<=501;$i++)\SprechstundenManager\Contacts::createOrFind($db,$org,'contact-boundary-'.$i.'@example.invalid','AA CI Kontakt '.str_pad((string)$i,3,'0',STR_PAD_LEFT));
    $target=\SprechstundenManager\Contacts::createOrFind($db,$org,'contact-boundary-target@example.invalid','ZZZ CI Kontakt außerhalb der Liste');
    $html=$c->page('contacts','',false,['edit'=>(string)$target,'q'=>'nicht-passender-suchbegriff']);
    ck(str_contains($html,'Kontakt bearbeiten')&&str_contains($html,'contact-boundary-target@example.invalid')&&str_contains($html,'ZZZ CI Kontakt außerhalb der Liste'),'Direct contact editor independent from list limit and search');
    $html=$c->page('contacts','',false,['scope'=>'active','q'=>'contact-boundary-','p'=>'11']);
    ck(str_contains($html,'501–502 von 502 Einträgen')&&str_contains($html,'contact-boundary-target@example.invalid'),'Contact table reaches records beyond former 500-row cap');
    $html=$c->page('contacts','',false,['scope'=>'active','column'=>'1','contains'=>'contact-boundary-target@example.invalid']);
    ck(str_contains($html,'contact-boundary-target@example.invalid')&&!str_contains($html,'contact-boundary-1@example.invalid'),'Contact column filter searches all records, not a page');
    $html=$c->page('contacts','',false,['scope'=>'active','q'=>'contact-boundary-','order'=>'0.desc']);
    ck(str_contains($html,'aria-sort="descending"')&&str_contains($html,'contact-boundary-target@example.invalid'),'Server sort returns the last alphabetical contact first');
    $s->run('INSERT INTO contact_archives(contact_id,actor_id) VALUES(?,?)',[$target,$admin]);
    $html=$c->page('contacts','',false,['scope'=>'archived','q'=>'contact-boundary-target@example.invalid']);
    ck(str_contains($html,'Kontakt außerhalb der Liste')&&str_contains($html,'Reaktivieren'),'Archived contact remains independently searchable');
    $html=$c->page('contacts','',false,['q'=>'contact-boundary-target@example.invalid']);
    ck(str_contains($html,'1 Treffer'),'Global search counts archived and active results without a page cap');
}finally{$db->rollBack();}

/* Direct server-side history regression, before the browser. All records are
 * isolated and rolled back. This identifies SQL/filter problems independently
 * of browser navigation. */
$db->beginTransaction();
try{
    for($i=1;$i<=55;$i++)$s->audit('ci.audit.pagination','ci_pagination',$i);
    $other=(int)$s->one('SELECT id FROM users WHERE organization_id=? AND id<>? ORDER BY id LIMIT 1',[$org,$admin])['id'];
    $s->run('INSERT INTO audit_events(organization_id,actor_id,event_code,entity_type,entity_id) VALUES(?,?,?,?,?)',[$org,$other,'ci.audit.pagination','ci_pagination',9999]);
    $filter=['scope'=>'mine','q'=>'ci.audit.pagination'];
    $html=$c->page('audit','',false,$filter);
    ck(str_contains($html,'1–50 von 55 Einträgen')&&substr_count($html,'data-label="Ereignis">ci.audit.pagination')===50,'Audit server search returns 50 of all 55 matching own events');
    $html=$c->page('audit','',false,$filter+['p'=>'2']);
    ck(str_contains($html,'51–55 von 55 Einträgen')&&substr_count($html,'data-label="Ereignis">ci.audit.pagination')===5,'Audit second page returns remaining five, not truncated');
    $html=$c->page('audit','',false,['scope'=>'all','q'=>'ci.audit.pagination']);
    ck(str_contains($html,'1–50 von 56 Einträgen'),'All activities mode includes another authorized organization user');
    $html=$c->page('audit','',false,$filter+['column'=>'2','contains'=>'nonmatching']);
    ck(str_contains($html,'Keine Einträge entsprechen den Filtern.')&&!str_contains($html,'server-pagination'),'Audit advanced filter applies to the entire query');
    $html=$c->page('audit','',false,$filter+['order'=>'4.asc']);
    ck(str_contains($html,'aria-sort="ascending"')&&str_contains($html,'1–50 von 55 Einträgen'),'Audit server sort retains scoped search');
}finally{$db->rollBack();}
