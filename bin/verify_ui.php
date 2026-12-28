<?php
declare(strict_types=1);
// Server-side read-only render smoke check. No network, no app actions, no displayed personal data.
if(PHP_SAPI!=='cli')exit(1);
require dirname(__DIR__).'/app/bootstrap.php';
require dirname(__DIR__).'/app/PortalController.php';
use SprechstundenManager\{Config,PortalStore,PortalController,PortalAuth,SessionWorkspace};
$db=null;$failed=0;
try{
    if(\SprechstundenManager\requirements())throw new RuntimeException('PHP requirements');
    $path=dirname(__DIR__).'/private/config.json';$cfg=Config::load($path);
    $db=\SprechstundenManager\database($cfg['database']);
    $db->exec('SET TRANSACTION READ ONLY');$db->beginTransaction();
    $orgs=$db->query('SELECT id FROM organizations LIMIT 2')->fetchAll();
    if(count($orgs)!==1)throw new RuntimeException('Organization count');
    $org=(int)$orgs[0]['id'];
    $q=$db->prepare("SELECT u.id,u.email FROM users u WHERE u.organization_id=? AND u.active=1 AND EXISTS(SELECT 1 FROM user_roles ur JOIN roles r ON r.id=ur.role_id WHERE ur.user_id=u.id AND r.code='administrator') ORDER BY u.id LIMIT 1");
    $q->execute([$org]);$admin=$q->fetch();if(!$admin)throw new RuntimeException('No admin');
    $admin['roles']=PortalAuth::roles($db,(int)$admin['id']);$admin['organization_id']=$org;
    $s=new PortalStore($db,$org,$admin,null,$path);$c=new PortalController($s,$path);
    foreach(PortalController::PAGES as $page=>$_){
        if(!$c->allowed($page)){echo "SKIP $page (Modul inaktiv)\n";continue;}
        try{
            $html=$c->page($page);
            if(!str_contains($html,'R08.74 Prüfstand')||!str_contains($html,'<main'))throw new RuntimeException('Markup missing');
            if($page==='dashboard'){
                foreach(['class="layout app-shell"','class="page-heading"','class="kpi-grid"','class="dashboard-main"','class="dashboard-side dn-stack"','Systemstatus','portal-reference.css?v='.substr(hash_file('sha256',dirname(__DIR__).'/public/assets/portal-reference.css'),0,20)] as $marker)if(!str_contains($html,$marker))throw new RuntimeException('Reference component missing');
                if(substr_count($html,'class="kpi-card ')!==4)throw new RuntimeException('Four KPI cards required');
            }
            if($page==='theme'&&$c->allowed('landing')&&(!preg_match('~<a\b[^>]*\bhref="\?page=landing&amp;edit=new&amp;from=theme"[^>]*>(.*?)</a>~s',$html,$createLink)||trim(strip_tags($createLink[1]))!=='＋ Landingpage anlegen'||!str_contains($html,'table-scroll')))throw new RuntimeException('Designerübersicht fehlt');
            if($page==='portal_design'){if(!str_contains($html,'table-scroll'))throw new RuntimeException('Farbprofilübersicht fehlt');$detail=$c->page($page,'',false,['edit'=>'active']);foreach(['branding-preset-grid','branding-token-grid','data-palette-contrast','data-profile-import','data-profile-export','data-preview-mode'] as $marker)if(!str_contains($detail,$marker))throw new RuntimeException('Portalbranding fehlt');}
            if($page==='integrations'&&(!str_contains($html,'table-scroll')||!str_contains($c->page($page,'',false,['graph_connection'=>'new']),'name="tenant_id"')))throw new RuntimeException('Connector form missing');
            echo "OK $page\n";
        }catch(Throwable $e){echo "FAIL $page (".get_class($e).")\n";$failed++;}
    }
    if($c->allowed('types')){
        foreach([['edit'=>'new'],...array_map(fn($r)=>['edit'=>(string)$r['id']],$s->rows('SELECT id FROM consultation_types WHERE organization_id=? LIMIT 20',[$org]))] as $filter){
            try{if(!str_contains($c->page('types','',false,$filter),'name="duration"'))throw new RuntimeException('Typeditor');echo "OK Typeditor\n";}catch(Throwable $e){echo "FAIL Typeditor (".get_class($e).")\n";$failed++;}
        }
    }
    if($c->allowed('landing')){
        $pages=$s->rows('SELECT l.id,l.published_json,t.active FROM landing_page_records l LEFT JOIN consultation_types t ON t.id=l.type_id AND t.organization_id=l.organization_id WHERE l.organization_id=? ORDER BY l.id LIMIT 30',[$org]);
        try{if(!str_contains($c->page('landing','',false,['edit'=>'new']),'Landingpage anlegen'))throw new RuntimeException('Landingpage anlegen');echo "OK Landingpage Neu\n";}catch(Throwable $e){echo "FAIL Landingpage Neu (".get_class($e).")\n";$failed++;}
        foreach($pages as $r){$id=(int)$r['id'];
            try{
                if(!str_contains($c->page('landing','',false,['edit'=>(string)$id]),'name="title"'))throw new RuntimeException('Landingpage Editor');
                if(!str_contains($c->publicPage($id,true),'Entwurf'))throw new RuntimeException('Vorschau');
                if(!str_contains($c->page('theme','',false,['theme_type'=>(string)$id]),'theme-editor'))throw new RuntimeException('Designer');
                if($r['published_json']&&$s->one('SELECT id FROM consultation_types WHERE id=(SELECT published_type_id FROM landing_page_records WHERE id=?) AND active=1',[$id])){
                    if(!str_contains($c->publicPage($id),'landing-hero'))throw new RuntimeException('Livepage');
                }
                echo "OK Landingpage Editor/Vorschau/Designer\n";
            }catch(Throwable $e){echo "FAIL Landingpage (".get_class($e).")\n";$failed++;}
        }
    }
    if($c->allowed('profiles'))foreach($s->advisors() as $advisor){
        try{if(!str_contains($c->page('profiles','',false,['advisor'=>(string)$advisor['id']]),'graph-assignment'))throw new RuntimeException('Graph Feld fehlt');echo "OK Beraterprofil / Graph\n";}catch(Throwable $e){echo "FAIL Beraterprofil (".get_class($e).")\n";$failed++;}
    }
    if($c->allowed('sessions'))echo 'Sprechstunden im Datenbestand: '.count((new SessionWorkspace($s))->events())."\n";
    $db->rollBack();echo $failed?"FEHLER: $failed\n":"Alle verfuegbaren Seiten gerendert. Keine Schreib- oder Live-Graph-Tests.\n";
    exit($failed?1:0);
}catch(Throwable $e){if($db&&$db->inTransaction())$db->rollBack();fwrite(STDERR,"Pruefung abgebrochen (".get_class($e).").\n");exit(1);}
