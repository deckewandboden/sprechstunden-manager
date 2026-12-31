<?php
declare(strict_types=1);
require dirname(__DIR__).'/app/bootstrap.php';
require dirname(__DIR__).'/app/PortalController.php';
use SprechstundenManager\{GraphAvailability,GraphConnectionError,GraphSetup,Config,PortalStore,PortalAuth,PortalController,PortalDenied,Security,Users,ConfigurationTransfer};
$db=SprechstundenManager\database(['dsn'=>getenv('TEST_DSN'),'username'=>getenv('TEST_DB_USER'),'password'=>getenv('TEST_DB_PASSWORD')]);
if($db->query('SELECT DATABASE()')->fetchColumn()!=='sm_test')throw new RuntimeException('CI only');
$n=0;function ck(bool $b,string $label):void{global $n;if(!$b)throw new RuntimeException('FAIL '.$label);echo 'PASS '.(++$n).' '.$label.PHP_EOL;}
function denied(callable $f,string $label,string $contains=''):void{try{$f();}catch(InvalidArgumentException|PortalDenied $e){ck($contains===''||str_contains($e->getMessage(),$contains),$label);return;}throw new RuntimeException('FAIL accepted '.$label);}
Security::start(false);
$org=(int)$db->query('SELECT id FROM organizations ORDER BY id LIMIT 1')->fetchColumn();
$pass='CI-graph-only-password-123!';
$admin=Users::create($db,$org,'graph-admin@example.invalid',$pass,'administrator');
$viewer=Users::create($db,$org,'graph-viewer@example.invalid',$pass,'viewer');
$a=Users::create($db,$org,'graph-a@example.invalid',$pass,'advisor');
$b=Users::create($db,$org,'graph-b@example.invalid',$pass,'advisor');
$make=fn($id)=>new PortalStore($db,$org,['id'=>$id,'organization_id'=>$org,'email'=>'ci@example.invalid','roles'=>PortalAuth::roles($db,$id),'session_version'=>PortalAuth::version($db,$id)]);
$s=$make($admin);$s->setModules(PortalStore::MODULES);
$dir=sys_get_temp_dir().'/graph-setup-'.bin2hex(random_bytes(8));mkdir($dir,0700);$path=$dir.'/config.json';
$base=['database'=>['dsn'=>'mysql:test','username'=>'fixture','password'=>'db-private-only'],'smtp'=>['password'=>'smtp-private-only'],'security'=>['require_admin_mfa'=>false]];
Config::create($path,$base);
$secret='client-fixture+VALUE/!%';$token='fixture.access.token';$mail='calendar@example.invalid';$upn='login@example.invalid';
$fields=['tenant_id'=>'00000000-0000-0000-0000-000000000001','client_id'=>'00000000-0000-0000-0000-000000000002','client_secret'=>$secret,'mailboxes'=>[$a=>$mail,$b=>'calendar2@example.invalid'],'mailbox_users'=>[$a=>$upn,$b=>''],'confirm'=>'1','revision'=>'legacy'];
$requests=[];$fail=false;$failCalendar=false;
$transport=function($url,$headers,$body)use(&$requests,&$fail,&$failCalendar,$token){
    $requests[]=[$url,$headers,$body];
    if(str_contains($url,'login.microsoftonline.com')){
        if($fail)throw GraphAvailability::httpFailure(true,400,['error_codes'=>[7000215],'error_description'=>'DO-NOT-LEAK']);
        return ['access_token'=>$token];
    }
    if($failCalendar)throw GraphAvailability::httpFailure(false,403,['error'=>['message'=>'DO-NOT-LEAK']]);
    $d=json_decode($body,true,16,JSON_THROW_ON_ERROR);
    return ['value'=>[['scheduleId'=>$d['schedules'][0],'scheduleItems'=>[]]]];
};
try{
    $setup=new GraphSetup($s,$path,$transport);
    ck(str_contains($setup->render([],'new'),'Verbindung prüfen und speichern'),'setup rendered');
    $empty=$setup->render([],'',$a,true);
    ck(str_contains($empty,'Keine Graph-Verbindung eingerichtet')&&str_contains($empty,'+ Verbindung anlegen')&&!str_contains($empty,'name="client_secret"')&&!str_contains($empty,'>Laden<'),'empty profile shows only explicit create action');
    ck(str_contains($setup->render([],'new',$a,true),'Neue Microsoft-Graph-Verbindung anlegen')&&!str_contains($setup->render([],'new',$a,true),'>Laden<'),'new profile opens real dedicated editor');
    ck(!str_contains($setup->render(),'db-private-only')&&!str_contains($setup->render(),'smtp-private-only'),'unrelated secrets not rendered');
    $candidate=GraphSetup::candidate($fields,null,[$a,$b]);
    ck($candidate['readonly_enabled']&&count($candidate['mailboxes'])===2,'validated multiple mappings');
    ck($candidate['mailbox_users']===[$a=>$upn],'separate UPN supported');
    ck(GraphSetup::candidate(array_replace($fields,['client_secret'=>'']),$candidate,[$a,$b])['client_secret']===$secret,'blank secret retains same app credential');
    foreach([
        ['tenant_id'=>'bad'],['client_id'=>[]],['client_secret'=>''],['client_secret'=>"bad\nsecret"],
        ['mailboxes'=>[]],['mailboxes'=>[$a=>'not-mail']],['mailboxes'=>[$a=>[]]],['mailboxes'=>[99999999=>$mail]],
        ['mailbox_users'=>[$a=>'bad']],['mailbox_users'=>[$a=>[]]],['mailboxes'=>[$a=>''],'mailbox_users'=>[$a=>$upn]],
        ['mailboxes'=>[$a=>$mail],'mailbox_users'=>[$b=>$upn]]
    ] as $i=>$bad)denied(fn()=>GraphSetup::candidate(array_replace($fields,$bad),null,[$a,$b]),'invalid input '.$i);
    denied(fn()=>GraphSetup::candidate(array_replace($fields,['client_id'=>'00000000-0000-0000-0000-000000000003','client_secret'=>'']),$candidate,[$a,$b]),'different app requires new secret');
    ck(GraphAvailability::validUser('00000000-0000-0000-0000-000000000003'),'Entra object ID accepted');
    denied(fn()=>(new GraphSetup($make($viewer),$path,$transport))->render(),'viewer cannot read settings');
    denied(fn()=>(new GraphSetup($make($a),$path,$transport))->process('graph_save',$fields),'advisor cannot save settings');
    denied(fn()=>(new GraphSetup(new PortalStore($db,$org),$path,$transport))->process('graph_save',$fields),'guest cannot save settings');
    denied(fn()=>$setup->process('graph_save',array_replace($fields,['confirm'=>'0'])),'explicit consent required');
    ck(!$requests&&Config::load($path)===$base,'unauthorized and invalid actions perform no network or writes');
    $fail=true;denied(fn()=>$setup->process('graph_save',$fields),'wrong secret diagnostic','Client Secret ungültig');
    ck(Config::load($path)===$base,'OAuth failure leaves original configuration intact');
    $fail=false;$failCalendar=true;denied(fn()=>$setup->process('graph_save',$fields),'calendar permission failure','HTTP 403');
    ck(Config::load($path)===$base,'calendar failure does not activate');
    $failCalendar=false;$requests=[];$message=$setup->process('graph_save',$fields);
    ck(str_contains($message,'2 Postfachprüfung(en) erfolgreich'),'both mailbox probes passed');
    ck(count($requests)===3,'one token request plus two calendar requests');
    parse_str($requests[0][2],$oauth);
    ck($oauth['client_secret']===$secret&&$oauth['scope']==='https://graph.microsoft.com/.default'&&$oauth['grant_type']==='client_credentials','OAuth form encoded without credential corruption');
    ck(str_contains($requests[1][0],rawurlencode($upn))&&str_contains($requests[2][0],rawurlencode('calendar2@example.invalid')),'correct user principal paths');
    $schedule=json_decode($requests[1][2],true);
    ck($schedule['schedules']===[$mail]&&in_array('Authorization: Bearer '.$token,$requests[1][1],true),'correct SMTP address and access token');
    ck(strtotime($schedule['endTime']['dateTime'].'Z')-strtotime($schedule['startTime']['dateTime'].'Z')===30*86400,'actual 30 day booking range tested');
    $stored=Config::load($path);$old=$stored['graph'];
    ck($old['readonly_enabled']&&$old['client_secret']===$secret&&isset($old['verified_at']),'successful connection stored');
    ck($stored['database']===$base['database']&&$stored['smtp']===$base['smtp']&&$stored['security']===$base['security'],'unrelated settings preserved');
    clearstatcache(true,$path);ck((fileperms($path)&0777)===0600,'private file mode');
    $html=$setup->render();$editor=$setup->render([],'legacy');ck(!str_contains($html.$editor,$secret)&&!str_contains($html.$editor,$token)&&!str_contains($html,'name="client_secret"')&&str_contains($editor,'type="password" value=""'),'secret and token never echoed; credentials only in separate editor');
    ck(str_contains($html,'Letzte erfolgreiche Prüfung')&&str_contains($html,'Gespeicherte Verbindung prüfen'),'last successful status and retest shown');
    ck(!str_contains((new ConfigurationTransfer($s))->export(),$secret),'portable configuration excludes credentials');
    ck((bool)$s->one("SELECT id FROM audit_events WHERE actor_id=? AND event_code='graph.save'",[$admin]),'activation audit event');
    denied(fn()=>$setup->process('graph_save',$fields),'stale form rejected');
    $failCalendar=true;
    denied(fn()=>$setup->process('graph_test',['revision'=>$old['revision']]),'retest reports failure','HTTP 403');
    ck(Config::load($path)['graph']===$old,'failed retest leaves previous verified configuration intact');
    $failCalendar=false;$setup->process('graph_test',['revision'=>$old['revision']]);$current=Config::load($path)['graph'];
    ck($current['revision']!==$old['revision'],'successful retest creates revision');
    denied(fn()=>$setup->process('graph_disable',['revision'=>$current['revision'],'confirm'=>'0']),'disable requires consent');
    $setup->process('graph_disable',['revision'=>$current['revision'],'confirm'=>'1']);$disabled=Config::load($path)['graph'];
    ck(!$disabled['readonly_enabled']&&$disabled['client_secret']===$secret,'disable preserves credentials');
    ck(GraphAvailability::forPortal(Config::load($path))===null,'disabled config uses local calendar');
    $setup->process('graph_remove',['revision'=>$disabled['revision'],'confirm'=>'1']);$removed=Config::load($path)['graph'];
    ck(!$removed['readonly_enabled']&&!isset($removed['client_secret']),'remove deletes secret');
    ck(!str_contains(file_get_contents($path),$secret),'secret absent from private configuration after removal');
    denied(fn()=>Config::replaceGraph($path,$old,$candidate),'stale atomic update rejected');
    $race=new PortalStore($db,$org,null,null,$path);
    Config::replaceGraph($path,$removed,['readonly_enabled'=>true]);
    ck($race->transaction(fn()=>$race->graph?->configurationError())===true,'booking mutation reloads Graph settings under lock');
    ck(count(glob($dir.'/.config-*')?:[])===0,'no private temporary files left');
    foreach([[7000222,'abgelaufen'],[7000215,'ungültig'],[700016,'App nicht gefunden'],[90002,'Tenant nicht gefunden'],[65001,'Administratorzustimmung']] as [$code,$label]){
        $e=GraphAvailability::httpFailure(true,400,['error_codes'=>[$code],'error_description'=>'DO-NOT-LEAK']);
        ck(str_contains($e->getMessage(),$label)&&!str_contains($e->getMessage(),'DO-NOT-LEAK'),'sanitized Entra code '.$code);
    }
    foreach([400,401,403,404,429,503] as $status)ck(str_contains(GraphAvailability::httpFailure(false,$status,['error'=>['message'=>'DO-NOT-LEAK']])->getMessage(),(string)$status),'safe HTTP diagnosis '.$status);
    $s->setModules(array_values(array_diff(PortalStore::MODULES,['integrations'])));
    ck(str_contains($setup->render(),'Einrichtung und Test sind unabhängig möglich'),'configuration and connection test remain available when sync disabled');
    $s->setModules(PortalStore::MODULES);
    // New production path: multiple Entra registrations and per-profile assignments.
    $secondAdmin=Users::create($db,$org,'graph-multi-admin@example.invalid',$pass,'administrator');
    $multiStore=$make($secondAdmin);
    $multiPath=$dir.'/multi.json';Config::create($multiPath,$base);
    $multi=new GraphSetup($multiStore,$multiPath,$transport);
    try {
        $fieldsA=array_replace($fields,['connection_id'=>'new','connection_name'=>'CI Tenant A','return_advisor'=>(string)$a,'mailboxes'=>[$a=>$mail],'mailbox_users'=>[$a=>$upn]]);
        $multi->process('graph_save',$fieldsA);
        $raw=Config::load($multiPath)['graph'];$idA=array_key_first($raw['connections']);
        ck(count($raw['connections'])===1&&$raw['connections'][$idA]['mailboxes']===[$a=>$mail],'individual advisor connection A saved');
        $fieldsB=array_replace($fields,['connection_id'=>'new','connection_name'=>'CI Tenant B','return_advisor'=>(string)$b,'revision'=>$raw['revision'],'tenant_id'=>'00000000-0000-0000-0000-000000000003','client_id'=>'00000000-0000-0000-0000-000000000004','mailboxes'=>[$b=>'calendar2@example.invalid'],'mailbox_users'=>[]]);
        $multi->process('graph_save',$fieldsB);
        $raw=Config::load($multiPath)['graph'];$idB=array_key_last($raw['connections']);
        ck(count($raw['connections'])===2&&$raw['connections'][$idB]['mailboxes']===[$b=>'calendar2@example.invalid'],'second advisor separate tenant saved');
        $editA=array_replace($fieldsA,['connection_id'=>$idA,'revision'=>$raw['revision'],'client_secret'=>'','mailboxes'=>[$a=>'modified@example.invalid'],'mailbox_users'=>[$a=>'']]);
        $partial=$editA;unset($partial['mailbox_users']);
        $requestCount=count($requests);
        denied(fn()=>$multi->process('graph_save',$partial),'missing personal principal cannot silently erase UPN','unvollständig');
        unset($partial['return_advisor'],$partial['mailboxes']);
        denied(fn()=>$multi->process('graph_save',$partial),'truncated central save cannot drop mappings','unvollständig');
        ck(count($requests)===$requestCount&&Config::load($multiPath)['graph']===$raw,'incomplete submissions neither probe nor modify either tenant');
        $beforeB=$raw['connections'][$idB];
        $multi->process('graph_save',$editA);
        $raw=Config::load($multiPath)['graph'];ck($raw['connections'][$idA]['mailboxes']===[$a=>'modified@example.invalid']&&empty($raw['connections'][$idA]['mailbox_users'])&&$raw['connections'][$idB]===$beforeB,'profile edit cannot change other tenant');
        $profileA=$multi->render([],$idA,$a,true);
        ck(!str_contains($profileA,'name="tenant_id"')&&!str_contains($profileA,'name="client_secret"'),'existing personal assignment cannot edit shared credentials');
        ck(!str_contains($multi->render([],'',$a,true),'name="connection_name"')&&str_contains($multi->render([],'',$a,true),'Zuordnung entfernen'),'assigned profile shows explicit actions');
        ck(str_contains($profileA,'name="mailboxes['.$a.']"')&&!str_contains($profileA,'name="mailboxes['.$b.']"')&&!str_contains($profileA,$secret),'profile setup exposes only its own mapping and no secret');
        denied(fn()=>$multi->process('graph_save',array_replace($fieldsB,['revision'=>$raw['revision'],'connection_id'=>$idB,'return_advisor'=>(string)$a,'mailboxes'=>[$a=>$mail],'mailbox_users'=>[]])),'cross-tenant duplicate advisor rejected');
        $multi->process('graph_unassign',['revision'=>$raw['revision'],'connection_id'=>$idA,'confirm'=>'1','return_advisor'=>(string)$a]);
        $raw=Config::load($multiPath)['graph'];
        ck(count($raw['connections'])===2&&!$raw['connections'][$idA]['mailboxes']&&$raw['connections'][$idB]===$beforeB,'detach retains shared connection and other advisor');
        ck(str_contains($multi->render([],'',$a,true),'Zuordnen'),'existing connections offered after detach');
        $multi->process('graph_remove',['revision'=>$raw['revision'],'connection_id'=>$idA,'confirm'=>'1']);
        $raw=Config::load($multiPath)['graph'];ck(count($raw['connections'])===1&&$raw['connections'][$idB]===$beforeB,'remove connection preserves other tenant');
    }finally{unlink($multiPath);}
}finally{
    unlink($path);rmdir($dir);session_destroy();
}
echo "Graph setup $n checks PASS\n";
