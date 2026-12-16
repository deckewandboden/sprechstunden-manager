<?php
declare(strict_types=1);
namespace SM;
use PDO;
function saveOrganization(PDO $p,array $u,array $a): void {
    needAdmin($u);$name=text($a,'organization',180);$mail=email($a,'public_email',false);
    $tz=choice($a,'timezone',['Europe/Berlin','Europe/Vienna','Europe/Zurich','UTC']);
    $accent=text($a,'accent',7);if(!preg_match('/^#[0-9a-f]{6}$/iD',$accent))throw new InputError('Farbwert ungültig.');
    $values=['organization'=>$name,'public_email'=>$mail,'timezone'=>$tz,'phone'=>text($a,'phone',60,false),'website'=>httpsUrl($a,'website'),'imprint'=>httpsUrl($a,'imprint'),'privacy'=>httpsUrl($a,'privacy'),'accent'=>$accent];
    schedulingTx($p,function()use($p,$u,$values,$tz){
        $old=settings($p);if($tz!==$old['timezone']&&((int)scalar($p,'SELECT COUNT(*) FROM sm_sessions')||(int)scalar($p,'SELECT COUNT(*) FROM sm_bookings')))throw new InputError('Zeitzone nur vor Anlage von Terminen ändern.');
        foreach($values as $k=>$v)setSetting($p,$k,$v);audit($p,$u,'organization',null,'updated',['fields'=>array_keys(array_filter($values,fn($v,$k)=>($old[$k]??null)!==$v,ARRAY_FILTER_USE_BOTH))]);
    });
}
function saveModules(PDO $p,array $u,array $a): void {
    needAdmin($u);$m=[];foreach(moduleRegistry() as $code=>$v)$m[$code]=checked($a,$code);validateModules($m);
    schedulingTx($p,function()use($p,$u,$m){$old=moduleMap($p);foreach($m as $k=>$v)run($p,'UPDATE sm_modules SET enabled=? WHERE code=?',[$v,$k]);audit($p,$u,'modules',null,'updated',['before'=>$old,'after'=>$m]);});
}
function saveType(PDO $p,array $u,array $a): int {
    needAdmin($u);needModule($p,'sessions');$id=integer($a,'id',0);$title=text($a,'title',180);$slug=text($a,'slug',120);if(!preg_match('/^[a-z0-9]+(?:-[a-z0-9]+)*$/D',$slug))throw new InputError('URL-Kennung: Kleinbuchstaben, Zahlen und Bindestriche.');
    $who=integer($a,'advisor_id');$desc=text($a,'description',4000,false);$enabled=checked($a,'enabled');
    return schedulingTx($p,function()use($p,$u,$id,$title,$slug,$who,$desc,$enabled,$a){
        counselor($p,$who);
        if($id){$old=one($p,'SELECT * FROM sm_types WHERE id=?',[$id]);if(!$old)throw new InputError('Typ fehlt.');run($p,'UPDATE sm_types SET title=?,slug=?,description=?,advisor_id=?,enabled=? WHERE id=?',[$title,$slug,$desc,$who,$enabled,$id]);}
        else{run($p,'INSERT INTO sm_types(title,slug,description,advisor_id,enabled) VALUES(?,?,?,?,?)',[$title,$slug,$desc,$who,$enabled]);$id=(int)$p->lastInsertId();}
        audit($p,$u,'type',$id,'saved',['title'=>$title,'enabled'=>$enabled]);return $id;
    });
}
function saveTopic(PDO $p,array $u,array $a): int {
    needAdmin($u);needModule($p,'bookings');$id=integer($a,'id',0);$title=text($a,'title',180);$who=integer($a,'advisor_id');$duration=integer($a,'duration',15,180);if($duration%15)throw new InputError('Dauer in 15-Minuten-Schritten.');$enabled=checked($a,'enabled');
    return schedulingTx($p,function()use($p,$u,$id,$title,$who,$duration,$enabled){
        counselor($p,$who);
        if($id){if(!one($p,'SELECT id FROM sm_topics WHERE id=?',[$id]))throw new InputError('Thema fehlt.');run($p,'UPDATE sm_topics SET title=?,advisor_id=?,duration=?,enabled=? WHERE id=?',[$title,$who,$duration,$enabled,$id]);}
        else{run($p,'INSERT INTO sm_topics(title,advisor_id,duration,enabled) VALUES(?,?,?,?)',[$title,$who,$duration,$enabled]);$id=(int)$p->lastInsertId();}
        audit($p,$u,'topic',$id,'saved',['title'=>$title,'advisor'=>$who,'duration'=>$duration,'enabled'=>$enabled]);return $id;
    });
}
function deleteMaster(PDO $p,array $u,string $kind,int $id): void {
    needAdmin($u);$tables=['type'=>['sm_types','sessions'],'topic'=>['sm_topics','bookings'],'contact'=>['sm_contacts','contacts']];if(!isset($tables[$kind]))throw new InputError('Unbekannter Datensatz.');[$table,$m]=$tables[$kind];needModule($p,$m);
    schedulingTx($p,function()use($p,$u,$table,$kind,$id){
        if(!one($p,"SELECT id FROM $table WHERE id=?",[$id]))throw new InputError('Datensatz fehlt.');
        if($kind==='topic'){
            foreach(rows($p,'SELECT draft_json,published_json FROM sm_landingpages') as $l)foreach(['draft_json','published_json'] as $k)if($l[$k]&&in_array($id,json_decode($l[$k],true)['topic_ids']??[],true))throw new InputError('Thema wird auf einer Landingpage verwendet. Bitte zuerst dort entfernen.');
        }
        run($p,"DELETE FROM $table WHERE id=?",[$id]);audit($p,$u,$kind,$id,'deleted');
    });
}
function landingConfig(PDO $p,int $type): array {
    $t=one($p,'SELECT * FROM sm_types WHERE id=?',[$type]);if(!$t)throw new InputError('Typ fehlt.');
    $row=one($p,'SELECT * FROM sm_landingpages WHERE type_id=?',[$type]);
    if($row)return json_decode($row['draft_json'],true,512,JSON_THROW_ON_ERROR);
    return ['title'=>$t['title'],'intro'=>$t['description'],'claim'=>'Kostenlos, unverbindlich und ohne Anmeldung.','modules'=>['hero','appointment','advisor','question','booking','reminder','footer'],'topic_ids'=>[]];
}
function landingModules(): array {return ['hero'=>'Einführung','appointment'=>'Nächster Termin','advisor'=>'Berater','question'=>'Fragen','booking'=>'Beratung buchen','reminder'=>'Erinnerung vormerken','footer'=>'Rechtliche Links'];}
function configFrom(PDO $p,array $a): array {
    $mods=$a['module_order']??[];if(!is_array($mods))throw new InputError('Modulreihenfolge ungültig.');
    $enabled=$a['modules']??[];if(!is_array($enabled))throw new InputError('Module ungültig.');
    $known=array_keys(landingModules());$order=[];foreach($mods as $m)if(is_string($m)&&in_array($m,$known,true)&&$m!=='footer'&&in_array($m,$enabled,true)&&!in_array($m,$order,true))$order[]=$m;
    // Footer immutable; every enabled module must belong to known order.
    foreach($known as $m)if($m!=='footer'&&in_array($m,$enabled,true)&&!in_array($m,$order,true))$order[]=$m;
    $order[]='footer';$topics=[];
    $raw=$a['topic_ids']??[];if(!is_array($raw))throw new InputError('Themen ungültig.');
    foreach($raw as $v)if(filter_var($v,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]])&&one($p,'SELECT id FROM sm_topics WHERE id=? AND enabled=1',[(int)$v]))$topics[]=(int)$v;
    return ['title'=>text($a,'title',180),'intro'=>text($a,'intro',4000,false),'claim'=>text($a,'claim',250,false),'modules'=>$order,'topic_ids'=>array_values(array_unique($topics))];
}
function saveLanding(PDO $p,array $u,array $a): void {
    needAdmin($u);needModule($p,'landing');$type=integer($a,'type_id');$action=choice($a,'mode',['draft','publish','unpublish']);
    schedulingTx($p,function()use($p,$u,$a,$type,$action){
        $t=one($p,'SELECT * FROM sm_types WHERE id=?',[$type]);if(!$t)throw new InputError('Typ fehlt.');
        if($action==='unpublish'){run($p,'UPDATE sm_landingpages SET published_json=NULL WHERE type_id=?',[$type]);audit($p,$u,'landing',$type,'unpublished');return;}
        $cfg=configFrom($p,$a);$json=json_encode($cfg,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE);
        if($action==='publish'){
            $org=settings($p);if(!$t['enabled']||!$org['imprint']||!$org['privacy'])throw new InputError('Aktiven Typ und beide Rechtstexte hinterlegen.');
            foreach(['question'=>'questions','booking'=>'bookings','reminder'=>'reminders'] as $m=>$code)if(in_array($m,$cfg['modules'],true)&&!moduleOn($p,$code))throw new InputError('Modul '.$m.' nicht verfügbar.');
            if(in_array('booking',$cfg['modules'],true)&&!$cfg['topic_ids'])throw new InputError('Bitte Beratungsthemen zuordnen oder das Buchungsmodul deaktivieren.');
            run($p,'INSERT INTO sm_landingpages(type_id,draft_json,published_json) VALUES(?,?,?) ON DUPLICATE KEY UPDATE draft_json=VALUES(draft_json),published_json=VALUES(published_json)',[$type,$json,$json]);
            run($p,'DELETE FROM sm_topics_types WHERE type_id=?',[$type]);foreach($cfg['topic_ids'] as $id)run($p,'INSERT INTO sm_topics_types(type_id,topic_id) VALUES(?,?)',[$type,$id]);
        }else run($p,'INSERT INTO sm_landingpages(type_id,draft_json) VALUES(?,?) ON DUPLICATE KEY UPDATE draft_json=VALUES(draft_json)',[$type,$json]);
        audit($p,$u,'landing',$type,$action);
    });
}
function publishedPage(PDO $p,int $type): array {
    needModule($p,'landing');$row=one($p,'SELECT l.published_json FROM sm_landingpages l JOIN sm_types t ON t.id=l.type_id WHERE t.id=? AND t.enabled=1 AND l.published_json IS NOT NULL',[$type]);
    if(!$row)throw new Denied('Sprechstunde nicht veröffentlicht.');
    $cfg=json_decode($row['published_json'],true,512,JSON_THROW_ON_ERROR);$s=settings($p);if(!$s['imprint']||!$s['privacy'])throw new Denied('Sprechstunde nicht veröffentlicht.');
    foreach(['question'=>'questions','booking'=>'bookings','reminder'=>'reminders'] as $m=>$code)if(!moduleOn($p,$code))$cfg['modules']=array_values(array_diff($cfg['modules'],[$m]));
    return $cfg;
}
function nextSession(PDO $p,int $type): ?array {
    return one($p,"SELECT s.*,u.name advisor_name FROM sm_sessions s JOIN sm_users u ON u.id=s.advisor_id JOIN sm_types t ON t.id=s.type_id WHERE t.enabled=1 AND s.type_id=? AND s.status='scheduled' AND s.ends_at>UTC_TIMESTAMP() AND u.enabled=1 AND u.role IN ('admin','advisor') ORDER BY s.starts_at,s.id LIMIT 1",[$type]);
}
function publicProfile(PDO $p,int $who): array {
    try{$u=counselor($p,$who);}catch(InputError){return ['name'=>'','company'=>'','job_title'=>'','bio'=>'','phone'=>'','email'=>'','website'=>'','avatar'=>''];}
    $s=settings($p);$allowed=(int)$u['public_contact']===1;
    return ['name'=>$u['name'],'company'=>$u['company']?:$s['organization'],'job_title'=>$u['job_title'],'bio'=>$allowed?$u['bio']:'','phone'=>$allowed?($u['phone']?:$s['phone']):'','email'=>$allowed?($u['public_email']?:$s['public_email']):'','website'=>$allowed?($u['website']?:$s['website']):'','avatar'=>$u['avatar_image']];
}
function publicQuestion(PDO $p,int $type,array $a): int {
    needModule($p,'questions');$body=text($a,'question',4000);
    return schedulingTx($p,function()use($p,$type,$a,$body){$cfg=publishedPage($p,$type);if(!in_array('question',$cfg['modules'],true))throw new Denied('Fragen nicht verfügbar.');
        $session=nextSession($p,$type);$t=one($p,'SELECT * FROM sm_types WHERE id=?',[$type]);$who=(int)($session['advisor_id']??$t['advisor_id']);counselor($p,$who);
        $id=contactFrom($p,$a);run($p,'INSERT INTO sm_questions(type_id,contact_id,advisor_id,session_id,body) VALUES(?,?,?,?,?)',[$type,$id,$who,$session['id']??null,$body]);$q=(int)$p->lastInsertId();audit($p,null,'question',$q,'created',['type'=>$type]);return $q;
    });
}
function saveQuestion(PDO $p,array $u,array $a): void {
    needModule($p,'questions');needWrite($u);$id=integer($a,'id');$status=choice($a,'status',['open','working','done']);$who=integer($a,'advisor_id');
    schedulingTx($p,function()use($p,$u,$id,$status,$who){counselor($p,$who);$old=one($p,'SELECT * FROM sm_questions WHERE id=? FOR UPDATE',[$id]);if(!$old)throw new InputError('Frage fehlt.');own($u,(int)$old['advisor_id']);own($u,$who);run($p,'UPDATE sm_questions SET status=?,advisor_id=? WHERE id=?',[$status,$who,$id]);audit($p,$u,'question',$id,'updated',['status'=>[$old['status'],$status],'advisor'=>[(int)$old['advisor_id'],$who]]);});
}
function publicReminder(PDO $p,int $type,array $a): void {
    needModule($p,'reminders');if(!checked($a,'consent'))throw new InputError('Einwilligung erforderlich.');
    schedulingTx($p,function()use($p,$type,$a){$cfg=publishedPage($p,$type);if(!in_array('reminder',$cfg['modules'],true))throw new Denied('Erinnerungen nicht verfügbar.');
        $contact=contactFrom($p,$a);$old=one($p,'SELECT id,status FROM sm_reminders WHERE type_id=? AND contact_id=?',[$type,$contact]);if($old)return;
        run($p,"INSERT INTO sm_reminders(type_id,contact_id,status) VALUES(?,?,'pending')",[$type,$contact]);audit($p,null,'reminder',(int)$p->lastInsertId(),'consent_pending');
    });
}
function reminderAction(PDO $p,array $u,int $id,string $action): void {
    needAdmin($u);needModule($p,'reminders');
    tx($p,function()use($p,$u,$id,$action){$old=one($p,'SELECT * FROM sm_reminders WHERE id=? FOR UPDATE',[$id]);if(!$old)throw new InputError('Vormerkung fehlt.');
        if($action==='delete')run($p,'DELETE FROM sm_reminders WHERE id=?',[$id]);elseif($action==='withdraw')run($p,"UPDATE sm_reminders SET status='withdrawn' WHERE id=?",[$id]);elseif($action==='pause'&&$old['status']==='active')run($p,"UPDATE sm_reminders SET status='paused' WHERE id=?",[$id]);elseif($action==='resume'&&$old['status']==='paused')run($p,"UPDATE sm_reminders SET status='active' WHERE id=?",[$id]);else throw new InputError('Statuswechsel nicht möglich.');
        audit($p,$u,'reminder',$id,$action,['before'=>$old['status']]);
    });
}
function contactsFor(PDO $p,array $u): array {
    if(admin($u))return rows($p,'SELECT * FROM sm_contacts ORDER BY last_name,first_name LIMIT 1000');
    // Access only through an owned booking or question, never by global contact search.
    return rows($p,'SELECT c.* FROM sm_contacts c WHERE EXISTS(SELECT 1 FROM sm_questions q WHERE q.contact_id=c.id AND q.advisor_id=?) OR EXISTS(SELECT 1 FROM sm_bookings b WHERE b.contact_id=c.id AND b.advisor_id=?) ORDER BY last_name,first_name LIMIT 1000',[$u['id'],$u['id']]);
}
function csvCell(mixed $v): string {$s=(string)$v;return preg_match('/^[\x00-\x20]*[=+@-]|^[\t\r\n]/',$s)?"'".$s:$s;}
