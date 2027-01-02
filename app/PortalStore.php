<?php
declare(strict_types=1);
namespace SprechstundenManager;
require_once __DIR__.'/GraphAvailability.php';
require_once __DIR__.'/Config.php';
require_once __DIR__.'/DeliveryQueue.php';
require_once __DIR__.'/PersonalMail.php';
require_once __DIR__.'/MessageOutbox.php';
require_once __DIR__.'/LandingSections.php';
require_once __DIR__.'/OpenConsultation.php';
require_once __DIR__.'/OpenSessionPlans.php';
require_once __DIR__.'/GroupRegistration.php';
require_once __DIR__.'/IndividualBooking.php';
require_once __DIR__.'/OpenSessionGraphSync.php';
require_once __DIR__.'/BookingGraphSync.php';
require_once __DIR__.'/LandingReference.php';
require_once __DIR__.'/ThemeDesign.php';
require_once __DIR__.'/BookingPolicy.php';
require_once __DIR__.'/ContactLifecycle.php';
require_once __DIR__.'/PrivacyRetention.php';
foreach(['PortalAuth','Organization','Modules','Contacts','ConsultationTypes','Questions','QuestionStatus','Users'] as $class) require_once __DIR__.'/'.$class.'.php';

final class StaleCalendarPeriod extends \InvalidArgumentException {}
final class StaleHoursWindow extends \InvalidArgumentException {}
final class StaleBlock extends \InvalidArgumentException {}
final class StaleHoliday extends \InvalidArgumentException {}
final class StaleTopic extends \InvalidArgumentException {}
final class PortalStore {
    private ?string $mutationModule=null;
    public function mutationModule(?string $module):void{$this->mutationModule=$module;}
    public const MODULES=['consultations','appointments','contacts','questions','calendar','reminders','integrations','reports'];
    public function __construct(public \PDO $db,public int $org,public ?array $user=null,public ?GraphAvailability $graph=null,private ?string $graphConfigPath=null){}
    public function rows(string $sql,array $args=[]):array {$q=$this->db->prepare($sql);$q->execute($args);return $q->fetchAll();}
    public function one(string $sql,array $args=[]):?array {return $this->rows($sql,$args)[0]??null;}
    public function run(string $sql,array $args=[]):int {$q=$this->db->prepare($sql);$q->execute($args);return $q->rowCount();}
    public function id():int {return (int)$this->db->lastInsertId();}
    public function role(string ...$roles):bool {return (bool)array_intersect($roles,$this->user['roles']??[]);}
    public function requireRole(string ...$roles):void {if(!$this->role(...$roles))throw new PortalDenied('Keine Berechtigung.');}
    public function actor():int {return (int)($this->user['id']??0);}
    public function enabled(string $module):bool {return Modules::enabled($this->db,$this->org,$module);}
    public function requireModule(string $m):void {if(!$this->enabled($m))throw new PortalDenied('Modul nicht verfügbar.');}
    public function privateConfig():?array {return $this->graphConfigPath===null?null:Config::load($this->graphConfigPath);}
    public function privateFile(string $name):string {if($this->graphConfigPath===null||$name!=='mfa.key')throw new \LogicException('Private key unavailable');return dirname($this->graphConfigPath).'/'.$name;}
    public function smtpDispatchConfigured():bool {return ($this->privateConfig()['smtp_delivery']['enabled']??false)===true;}
    public function organization():array {return Organization::get($this->db,$this->org)??throw new \RuntimeException('Organisation fehlt.');}
    private ?bool $auditOrganizationColumn=null;
    public function audit(string $event,string $type,int $id):void {
        // The authenticated migration gate still permits necessary account security
        // updates before the new column exists. Preserve these legacy events too.
        $this->auditOrganizationColumn??=(bool)$this->one("SELECT 1 available FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='audit_events' AND COLUMN_NAME='organization_id'");
        if($this->auditOrganizationColumn)$this->run('INSERT INTO audit_events(organization_id,actor_id,event_code,entity_type,entity_id) VALUES(?,?,?,?,?)',[$this->org,$this->actor()?:null,$event,$type,$id]);
        else $this->run('INSERT INTO audit_events(actor_id,event_code,entity_type,entity_id) VALUES(?,?,?,?)',[$this->actor()?:null,$event,$type,$id]);
    }
    public function transaction(callable $fn):mixed {
        $this->db->beginTransaction();
        try {
            if(!$this->one('SELECT id FROM organizations WHERE id=? FOR UPDATE',[$this->org]))throw new \RuntimeException('Organisation fehlt.');
            if($this->user){
                $u=$this->one('SELECT active FROM users WHERE id=? AND organization_id=? FOR UPDATE',[$this->actor(),$this->org]);
                if(!$u||!$u['active']||PortalAuth::roles($this->db,$this->actor())!==$this->user['roles']||(isset($this->user['session_version'])&&$this->user['session_version']!==PortalAuth::version($this->db,$this->actor())))throw new PortalDenied('Sitzung nicht mehr gültig.');
            }
            // Reload the private Graph settings under the same lock as bookings and activation.
            if($this->graphConfigPath!==null)$this->graph=GraphAvailability::forPortal(Config::load($this->graphConfigPath));
            else $this->graph?->discardAvailability();
            if($this->mutationModule!==null)$this->requireModule($this->mutationModule);
            $result=$fn();$this->db->commit();return $result;
        }catch(\Throwable $e){if($this->db->inTransaction())$this->db->rollBack();throw $e;}
    }
    public static function positive(mixed $v):int {
        if(!is_int($v)&&!is_string($v))throw new \InvalidArgumentException('Ungültige Auswahl.');
        $id=filter_var($v,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
        if($id===false)throw new \InvalidArgumentException('Ungültige Auswahl.');return $id;
    }
    public static function text(string $s,int $max=10000,bool $required=true):string {
        if(!mb_check_encoding($s,'UTF-8')||str_contains($s,"\0"))throw new \InvalidArgumentException('Ungültiger Text.');
        $s=trim($s);if(($required&&$s==='')||mb_strlen($s)>$max)throw new \InvalidArgumentException('Ungültiger Text.');return $s;
    }
    public function type(int $id,bool $active=false):array {
        $r=$this->one('SELECT * FROM consultation_types WHERE organization_id=? AND id=?'.($active?' AND active=1':''),[$this->org,$id]);
        return $r??throw new \InvalidArgumentException('Sprechstundentyp nicht verfügbar.');
    }
    public function advisor(int $id):array {
        $r=$this->one("SELECT u.id,u.email FROM users u JOIN user_roles ur ON u.id=ur.user_id JOIN roles r ON r.id=ur.role_id WHERE u.organization_id=? AND u.id=? AND u.active=1 AND r.code='advisor'",[$this->org,$id]);
        return $r??throw new \InvalidArgumentException('Berater nicht verfügbar.');
    }
    public function advisorScope(int $id):void {
        $this->requireRole('administrator','advisor');
        if(!$this->role('administrator')&&$id!==$this->actor())throw new PortalDenied('Nur eigene Vorgänge.');
        $this->advisor($id);
    }
    public function advisors():array {return $this->rows("SELECT u.id,COALESCE(p.public_name,u.email) AS name FROM users u JOIN user_roles ur ON ur.user_id=u.id JOIN roles r ON r.id=ur.role_id LEFT JOIN advisor_profiles p ON p.user_id=u.id WHERE u.organization_id=? AND u.active=1 AND r.code='advisor' ORDER BY name",[$this->org]);}
    public function scope(string $column='advisor_id'):array {return $this->role('administrator')?['',[]]:[' AND '.$column.'=?',[$this->actor()]];}
    public function setting(string $key,string $value):void {$this->run('INSERT INTO organization_settings(organization_id,setting_key,setting_value) VALUES(?,?,?) ON DUPLICATE KEY UPDATE setting_value=VALUES(setting_value)',[$this->org,$key,$value]);}
    public function setModules(array $enabled):void {
        $this->requireRole('administrator');
        $this->transaction(function()use($enabled){
            $requested=[];foreach($enabled as $code){if(!is_string($code)||!in_array($code,self::MODULES,true))throw new \InvalidArgumentException('Unbekanntes Modul.');$requested=array_merge($requested,Modules::activationPlan($code));}$enabled=array_values(array_unique($requested));
            foreach(self::MODULES as $code)$this->run('INSERT INTO organization_modules(organization_id,module_code,enabled) VALUES(?,?,?) ON DUPLICATE KEY UPDATE enabled=VALUES(enabled)',[$this->org,$code,(int)in_array($code,$enabled,true)]);
            $this->audit('modules.updated','organization',$this->org);
        });
    }
    public function setModule(string $module,bool $enabled):void {
        $this->requireRole('administrator');
        if(!in_array($module,self::MODULES,true))throw new \InvalidArgumentException('Unbekanntes Modul.');
        $this->transaction(function()use($module,$enabled){
            if(!$this->one('SELECT module_code FROM organization_modules WHERE organization_id=? AND module_code=?',[$this->org,$module]))throw new \InvalidArgumentException('Modul zuerst hinzufügen.');
            if($enabled){
                foreach(Modules::activationPlan($module) as $code)$this->run('INSERT INTO organization_modules(organization_id,module_code,enabled) VALUES(?,?,1) ON DUPLICATE KEY UPDATE enabled=1',[$this->org,$code]);
            }else $this->run('UPDATE organization_modules SET enabled=0 WHERE organization_id=? AND module_code=?',[$this->org,$module]);
            $this->audit('modules.updated','organization',$this->org);
        });
    }
    public function addModule(string $module):void {
        $this->requireRole('administrator');
        if(!in_array($module,self::MODULES,true))throw new \InvalidArgumentException('Unbekanntes Modul.');
        $this->transaction(function()use($module){
            if($this->one('SELECT module_code FROM organization_modules WHERE organization_id=? AND module_code=?',[$this->org,$module]))throw new \InvalidArgumentException('Modul bereits vorhanden.');
            $this->run('INSERT INTO organization_modules(organization_id,module_code,enabled) VALUES(?,?,0)',[$this->org,$module]);
            $this->audit('module.added','organization',$this->org);
        });
    }
    public function removeModule(string $module):void {
        $this->requireRole('administrator');
        if(!in_array($module,self::MODULES,true))throw new \InvalidArgumentException('Unbekanntes Modul.');
        $this->transaction(function()use($module){
            $this->run('DELETE FROM organization_modules WHERE organization_id=? AND module_code=?',[$this->org,$module]);
            $this->audit('module.removed','organization',$this->org);
        });
    }
    private function assertNoUpcomingCover(int $id):void {
        if($this->one("SELECT b.id FROM absence_details d JOIN calendar_blocks b ON b.id=d.block_id WHERE b.organization_id=? AND b.kind='absence' AND d.replacement_id=? AND b.ends_at>UTC_TIMESTAMP() LIMIT 1",[$this->org,$id]))
            throw new \InvalidArgumentException('Bitte zuerst die laufende oder künftige Vertretung ändern.');
    }
    public function setUser(int $id,bool $active):void {
        $this->requireRole('administrator');
        $this->transaction(function()use($id,$active){
            if(!$this->one('SELECT id FROM users WHERE organization_id=? AND id=?',[$this->org,$id]))throw new \InvalidArgumentException('Benutzer fehlt.');
            if(!$active){
                $this->assertNoUpcomingCover($id);
                if(OpenConsultation::reserved($this,$id,new \DateTimeImmutable('now',new \DateTimeZone('UTC')),new \DateTimeImmutable('2101-01-02',new \DateTimeZone('UTC'))))throw new \InvalidArgumentException('Zuerst künftige Sprechstunden bearbeiten.');
                if($id===$this->actor())throw new \InvalidArgumentException('Eigenes Konto kann nicht deaktiviert werden.');
                if(!$this->one("SELECT u.id FROM users u JOIN user_roles ur ON ur.user_id=u.id JOIN roles r ON r.id=ur.role_id WHERE u.organization_id=? AND u.active=1 AND u.id<>? AND r.code='administrator' LIMIT 1",[$this->org,$id]))throw new \InvalidArgumentException('Letzter Administrator.');
                if($this->one("SELECT sl.id FROM consultation_slots sl LEFT JOIN slot_buffers bf ON bf.slot_id=sl.id WHERE sl.organization_id=? AND sl.advisor_id=? AND sl.status<>'cancelled' AND DATE_ADD(sl.ends_at,INTERVAL COALESCE(bf.minutes,0) MINUTE)>UTC_TIMESTAMP() LIMIT 1",[$this->org,$id]))throw new \InvalidArgumentException('Zuerst künftige Termine bearbeiten.');
                if($this->one("SELECT q.id FROM questions q JOIN question_assignments a ON a.question_id=q.id WHERE q.organization_id=? AND a.advisor_id=? AND q.status<>'closed' LIMIT 1",[$this->org,$id]))throw new \InvalidArgumentException('Offene Fragen zuerst übertragen oder abschließen.');
            }
            $this->run('UPDATE users SET active=? WHERE organization_id=? AND id=?',[(int)$active,$this->org,$id]);$this->run('DELETE FROM password_reset_tokens WHERE user_id=?',[$id]);PortalAuth::invalidate($this->db,$id);
            $this->audit('user.activation','user',$id);
        });
    }
    public function deleteUser(int $id):void {
        $this->requireRole('administrator');
        require_once __DIR__.'/PortalImages.php';
        PortalImages::transaction($this,function(array &$files)use($id){
            if($id===$this->actor()||!$this->one('SELECT id FROM users WHERE organization_id=? AND id=?',[$this->org,$id]))throw new \InvalidArgumentException('Eigenes oder unbekanntes Konto kann nicht gelöscht werden.');
            $this->assertNoUpcomingCover($id);
            if($this->graphConfigPath!==null){$raw=Config::load($this->graphConfigPath)['graph']??null;$entries=is_array($raw)?($raw['connections']??[$raw]):[];foreach($entries as $entry)if(isset($entry['mailboxes'][$id]))throw new \InvalidArgumentException('Bitte zuerst die Graph-Postfachzuordnung entfernen.');}
            if($this->graph&&$this->graph->mapped($id))throw new \InvalidArgumentException('Bitte zuerst die Graph-Postfachzuordnung entfernen.');
            if($this->one('SELECT id FROM open_session_plans WHERE organization_id=? AND advisor_id=? LIMIT 1',[$this->org,$id]))throw new \InvalidArgumentException('Konto ist mit Sprechstunden verknüpft. Bitte deaktivieren statt löschen.');
            // The delete confirmation covers the user's own images. Do not remove
            // any file until the account deletion has actually committed.
            foreach($this->rows("SELECT file_path FROM portal_image_files WHERE organization_id=? AND owner_id=? AND kind IN ('internal_avatar','public_avatar')",[$this->org,$id]) as $image)$files[]=$image['file_path'];
            foreach(['portal_images','portal_image_files'] as $table)$this->run("DELETE FROM ".$table." WHERE organization_id=? AND owner_id=? AND kind IN ('internal_avatar','public_avatar')",[$this->org,$id]);
            foreach(['user_recovery_codes','password_reset_tokens','user_mfa','user_security','advisor_profiles','user_roles'] as $table)$this->run('DELETE FROM '.$table.' WHERE user_id=?',[$id]);
            try{$this->run('DELETE FROM users WHERE organization_id=? AND id=?',[$this->org,$id]);}catch(\PDOException $e){if($e->getCode()==='23000')throw new \InvalidArgumentException('Das Konto ist mit Vorgängen oder der Historie verknüpft. Bitte deaktivieren statt löschen.');throw $e;}
            $this->run('DELETE FROM organization_settings WHERE organization_id=? AND (setting_key=? OR setting_key=? OR setting_key=? OR setting_key=? OR LEFT(setting_key,?)=?)',[$this->org,'hours_breaks_'.$id,'advisor_function_'.$id,'personal_'.$id,'public_layout_'.$id,strlen('public_layout_'.$id.'_'),'public_layout_'.$id.'_']);
            $this->audit('user.deleted','user',$id);
        });
    }
    public function changeRole(int $id,string $role):void {$this->changeRoles($id,[$role]);}
    public function changeRoles(int $id,array $roles):void {
        $this->requireRole('administrator');
        if(!$roles||count(array_filter($roles,'is_string'))!==count($roles)||array_diff($roles,['administrator','advisor','editor','viewer']))throw new \InvalidArgumentException('Ungültige Rolle.');
        $this->transaction(function()use($id,$roles){
            if($id===$this->actor()||!$this->one('SELECT id FROM users WHERE organization_id=? AND id=?',[$this->org,$id]))throw new \InvalidArgumentException('Eigenes oder unbekanntes Konto.');
            if(!in_array('advisor',$roles,true))$this->assertNoUpcomingCover($id);
            if(!array_intersect($roles,['administrator','advisor'])&&OpenConsultation::reserved($this,$id,new \DateTimeImmutable('now',new \DateTimeZone('UTC')),new \DateTimeImmutable('2101-01-02',new \DateTimeZone('UTC'))))throw new \InvalidArgumentException('Künftige Sprechstunden zuerst einem anderen Gastgeber zuweisen.');
            if(!in_array('advisor',$roles,true)&&$this->one("SELECT sl.id FROM consultation_slots sl LEFT JOIN slot_buffers bf ON bf.slot_id=sl.id WHERE sl.organization_id=? AND sl.advisor_id=? AND sl.status<>'cancelled' AND DATE_ADD(sl.ends_at,INTERVAL COALESCE(bf.minutes,0) MINUTE)>UTC_TIMESTAMP() LIMIT 1",[$this->org,$id]))throw new \InvalidArgumentException('Künftige Termine zuerst bearbeiten.');
            if(!in_array('advisor',$roles,true)&&$this->one("SELECT q.id FROM questions q JOIN question_assignments a ON a.question_id=q.id WHERE q.organization_id=? AND a.advisor_id=? AND q.status<>'closed' LIMIT 1",[$this->org,$id]))throw new \InvalidArgumentException('Offene Fragen zuerst übertragen oder abschließen.');
            $this->run('DELETE FROM user_roles WHERE user_id=?',[$id]);
            foreach(array_unique($roles) as $role){$this->run('INSERT INTO roles(code) VALUES(?) ON DUPLICATE KEY UPDATE id=id',[$role]);$this->run('INSERT INTO user_roles(user_id,role_id) SELECT ?,id FROM roles WHERE code=?',[$id,$role]);}$this->run('DELETE FROM password_reset_tokens WHERE user_id=?',[$id]);PortalAuth::invalidate($this->db,$id);
            $this->audit('user.role','user',$id);
        });
    }
    public int $publicPageId=0;
    public function landingRecord(int $id):array {
        return $this->one('SELECT l.*,t.name type_name FROM landing_page_records l LEFT JOIN consultation_types t ON t.id=l.type_id AND t.organization_id=l.organization_id WHERE l.id=? AND l.organization_id=?',[$id,$this->org])??throw new \InvalidArgumentException('Landingpage nicht vorhanden.');
    }
    public function landingType(int $id,bool $published=false):int {
        $r=$this->landingRecord($id);
        if($published&&empty($r['published_json']))throw new PortalDenied('Nicht veröffentlicht.');
        $type=(int)($published?$r['published_type_id']:$r['type_id']);
        if($published){
            $this->requireModule('consultations');
            $doc=(new OpenSessionPlans($this))->attach(json_decode($r['published_json'],true,16,JSON_THROW_ON_ERROR),$id,$type);
            $type=(int)($doc['open']['type_id']??$type);
        }
        if($type)$this->type($type,$published);return $type;
    }
    public static function landingRevision(array $page):string {
        return hash('sha256',json_encode([(int)$page['id'],(int)$page['type_id'],$page['draft_json'],(int)$page['published_type_id'],$page['published_json']],JSON_THROW_ON_ERROR));
    }
    public static function checkLandingRevision(array $page,?string $expected):void {
        if($expected!==null&&!hash_equals(self::landingRevision($page),$expected))throw new \InvalidArgumentException('Die Landingpage wurde inzwischen geändert. Bitte neu öffnen und die aktuelle Fassung prüfen.');
    }
    public function saveLanding(int $type,array $draft,bool $publish,?int $pageId=null,?string $expected=null):int {
        return $this->transaction(function()use($type,$draft,$publish,$pageId,$expected){
            if($pageId&&$expected!==null)self::checkLandingRevision($this->landingRecord($pageId),$expected);
            return $this->saveLandingLocked($type,$draft,$publish,$pageId);
        });
    }
    public function saveLandingLocked(int $type,array $draft,bool $publish,?int $pageId=null):int {
        if($pageId===null){$record=$type?$this->one('SELECT id FROM landing_page_records WHERE type_id=? AND organization_id=? ORDER BY (id=?) DESC,id LIMIT 1',[$type,$this->org,$type]):null;$pageId=$record?(int)$record['id']:($type&&!$this->one('SELECT id FROM landing_page_records WHERE id=?',[$type])?$type:0);}
        elseif($pageId!==0)$this->landingRecord($pageId);
        if(!$this->db->inTransaction())throw new \LogicException('Landingpage transaction required');
        $this->requireRole('administrator','editor');$this->requireModule('consultations');
        if($type)$this->type($type,$publish);
        $clean=['title'=>self::text((string)($draft['title']??''),190),'intro'=>self::text((string)($draft['intro']??''),5000,$publish),'privacy'=>(!$publish&&empty($draft['privacy'])?'':self::legalUrl((string)($draft['privacy']??''))),'imprint'=>(!$publish&&empty($draft['imprint'])?'':self::legalUrl((string)($draft['imprint']??''))),'sections'=>LandingSections::normalize($draft['sections']??LandingSections::DEFAULT)];
        foreach(['lead','claim'] as $field)if(array_key_exists($field,$draft))$clean[$field]=self::text((string)$draft[$field],300,false);
        $clean+=LandingReference::clean($draft);
            $existing=$this->one('SELECT draft_json FROM landing_page_records WHERE id=?',[$pageId]);
            if($existing){$old=json_decode($existing['draft_json'],true,16,JSON_THROW_ON_ERROR);if(isset($old['design']))$clean['design']=ThemeDesign::validated($old['design']);}
            // Missing internal_name is a legacy caller, not an instruction to erase it.
            if(array_key_exists('internal_name',$draft)){
                if(!is_string($draft['internal_name']))throw new \InvalidArgumentException('Ungültiger interner Landingpage-Name.');
                $clean['internal_name']=self::text($draft['internal_name'],190,false)?:$clean['title'];
            }elseif(isset($old['internal_name']))$clean['internal_name']=self::text((string)$old['internal_name'],190);
            $legacy=array_key_exists('open_settings',$draft);
            if($legacy){$this->requireRole('administrator');$open=OpenConsultation::validated($this,$draft['open_settings']);}
            $json=json_encode($clean,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE);
            if($pageId===0){
                $this->run('INSERT INTO landing_page_records(organization_id,type_id,draft_json) VALUES(?,?,?)',[$this->org,$type?:null,$json]);$pageId=$this->id();
            }else{
                $this->run('INSERT INTO landing_page_records(id,organization_id,type_id,draft_json) VALUES(?,?,?,?) ON DUPLICATE KEY UPDATE draft_json=VALUES(draft_json),type_id=VALUES(type_id)',[$pageId,$this->org,$type?:null,$json]);
            }
            if($legacy)(new OpenSessionPlans($this))->legacy($type,$pageId,$open,$publish);
            if($publish){
                $prior=$this->landingRecord($pageId);
                $last=$this->one('SELECT type_id,published_json FROM landing_page_versions WHERE page_id=? AND organization_id=? ORDER BY id DESC LIMIT 1',[$pageId,$this->org]);
                if(!$last&&!empty($prior['published_json']))$this->run('INSERT INTO landing_page_versions(page_id,type_id,organization_id,actor_id,published_json,published_at) VALUES(?,?,?,?,?,?)',[$pageId,$prior['published_type_id'],$this->org,$this->actor(),$prior['published_json'],$prior['published_at']]);
                $this->run('UPDATE landing_page_records SET published_type_id=?,published_json=draft_json,published_at=UTC_TIMESTAMP() WHERE id=?',[$type?:null,$pageId]);
                // Release only unverified holds tied to the previous notice. The
                // historical requests and all verified participation stay intact.
                if(!empty($prior['published_json'])&&(json_decode($prior['published_json'],true,16,JSON_THROW_ON_ERROR)['privacy']??null)!==$clean['privacy']){
                    $this->run("UPDATE booking_requests SET verify_until=UTC_TIMESTAMP() WHERE organization_id=? AND page_id=? AND verify_until>UTC_TIMESTAMP() AND BINARY privacy_url<>BINARY ?",[$this->org,$pageId,$clean['privacy']]);
                    $this->run("UPDATE group_registrations g JOIN open_session_occurrences o ON o.id=g.occurrence_id JOIN open_session_plans p ON p.id=o.plan_id SET g.status='expired',g.verify_hash=NULL,g.hold_seat=0,g.updated_at=UTC_TIMESTAMP() WHERE p.organization_id=? AND p.page_id=? AND g.status='pending' AND BINARY g.privacy_url<>BINARY ?",[$this->org,$pageId,$clean['privacy']]);
                }
                if(!$last||$last['published_json']!==$json||(int)$last['type_id']!==$type)$this->run('INSERT INTO landing_page_versions(page_id,type_id,organization_id,actor_id,published_json) VALUES(?,?,?,?,?)',[$pageId,$type?:null,$this->org,$this->actor(),$json]);
            }
            $this->audit($publish?'landing.published':'landing.saved','landingpage',$pageId);return $pageId;
    }
    public function restoreLanding(int $pageId,int $version,?string $expected=null):void {
        $this->requireRole('administrator','editor');$this->requireModule('consultations');
        $this->transaction(function()use($pageId,$version,$expected){
            $current=$this->landingRecord($pageId);
            self::checkLandingRevision($current,$expected);
            $v=$this->one('SELECT type_id,published_json FROM landing_page_versions WHERE id=? AND page_id=? AND organization_id=?',[$version,$pageId,$this->org])??throw new \InvalidArgumentException('Version fehlt.');
            $type=(int)$v['type_id'];if($type)$this->type($type,true);$json=$v['published_json'];
            if(!$this->role('administrator')){
                $restored=json_decode($json,true,16,JSON_THROW_ON_ERROR);unset($restored['design'],$restored['open']);
                $draft=json_decode($current['draft_json'],true,16,JSON_THROW_ON_ERROR);
                foreach(['design'] as $k)if(isset($draft[$k]))$restored[$k]=$draft[$k];
                $json=json_encode($restored,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE);$type=(int)$current['type_id'];
            }
            $candidate=json_decode($json,true,16,JSON_THROW_ON_ERROR);unset($candidate['open']);$json=json_encode($candidate,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE);
            $this->run('UPDATE landing_page_records SET draft_json=?,type_id=? WHERE id=?',[$json,$type?:null,$pageId]);
            $this->audit('landing.draft_restored','landingpage',$pageId);
        });
    }
    public function publicSection(int $type,string $section):array {
        if($this->publicPageId){if(!$type&&$section!=='appointment')throw new PortalDenied('Formular benötigt einen Sprechstundentyp.');$d=$this->publicLanding($type);if(in_array($section,LandingSections::get($d),true))return $d;}
        else{
            $this->requireModule('consultations');$this->type($type,true);
            foreach($this->rows('SELECT id,published_json FROM landing_page_records WHERE organization_id=? AND published_type_id=? AND published_json IS NOT NULL ORDER BY id',[$this->org,$type]) as $r){
                $d=json_decode($r['published_json'],true,16,JSON_THROW_ON_ERROR);if(in_array($section,LandingSections::get($d),true))return (new OpenSessionPlans($this))->attach($d,(int)$r['id'],$type);
            }
        }
        throw new PortalDenied('Formular nicht verfügbar.');
    }
    public static function legalUrl(string $s):string {
        $s=trim($s);if(strlen($s)>2000||!filter_var($s,FILTER_VALIDATE_URL)||parse_url($s,PHP_URL_SCHEME)!=='https'||parse_url($s,PHP_URL_USER)!==null||parse_url($s,PHP_URL_PASS)!==null)throw new \InvalidArgumentException('Rechtslinks müssen gültige HTTPS-Adressen sein.');return $s;
    }
    public function publicLanding(int $type):array {
        $this->requireModule('consultations');if($type)$this->type($type,true);
        if($this->publicPageId){
            $r=$this->landingRecord($this->publicPageId);if($r['published_json']===null)throw new PortalDenied('Nicht veröffentlicht.');
            $d=(new OpenSessionPlans($this))->attach(json_decode($r['published_json'],true,16,JSON_THROW_ON_ERROR),(int)$r['id'],$type);
            if((int)($d['open']['type_id']??$r['published_type_id'])!==$type)throw new PortalDenied('Der zugeordnete Termin hat sich geändert. Bitte die Landingpage neu laden.');return $d;
        }
        if(!$type)throw new PortalDenied('Nicht veröffentlicht.');
        $r=$this->one('SELECT id,published_json FROM landing_page_records WHERE organization_id=? AND published_type_id=? AND published_json IS NOT NULL ORDER BY (id=?) DESC,id LIMIT 1',[$this->org,$type,$type]);
        if(!$r)throw new PortalDenied('Nicht veröffentlicht.');
        $d=(new OpenSessionPlans($this))->attach(json_decode($r['published_json'],true,16,JSON_THROW_ON_ERROR),(int)$r['id'],$type);
        // Legacy type-based forms cannot point to an occurrence of another type.
        if(isset($d['open'])&&(int)$d['open']['type_id']!==$type)unset($d['open']);return $d;
    }

    /** Legacy organizations retain their previous rules until an administrator explicitly saves a standard. */
    public function organizationHours():?array {
        $r=$this->one("SELECT setting_value FROM organization_settings WHERE organization_id=? AND setting_key='calendar_default_hours'",[$this->org]);
        return $r?json_decode($r['setting_value'],true,16,JSON_THROW_ON_ERROR):null;
    }
    public static function validatedOrganizationHours(array $days):array {
        if(count($days)!==7||array_diff(array_keys($days),range(1,7)))throw new \InvalidArgumentException('Genau sieben Wochentage erforderlich.');
        $result=[];
        foreach(range(1,7) as $day){
            $r=$days[$day]??null;
            if(!is_array($r)||count($r)!==4||array_diff(array_keys($r),['active','start','end','pause'])||!in_array($r['active']??null,[true,false,'0','1'],true))throw new \InvalidArgumentException('Ungültiger Arbeitstag.');
            $start=$r['start']??null;$end=$r['end']??null;$pause=$r['pause']??null;
            if(!is_string($start)||!is_string($end)||!preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d$/D',$start)||!preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d$/D',$end)||$start>=$end||(!is_int($pause)&&(!is_string($pause)||!preg_match('/^\d{1,3}$/D',$pause))))throw new \InvalidArgumentException('Ungültige Wochenarbeitszeit.');
            $minute=static fn($time)=>(int)substr($time,0,2)*60+(int)substr($time,3,2);
            $length=$minute($end)-$minute($start);$pause=(int)$pause;
            if($pause<0||$pause>480||$pause>=$length)throw new \InvalidArgumentException('Die Pause muss kürzer als der Arbeitstag sein.');
            $result[$day]=['active'=>in_array($r['active'],[true,'1'],true),'start'=>$start,'end'=>$end,'pause'=>$pause];
        }
        return $result;
    }
    private function hasIndividualHours(int $advisor):bool {
        return (bool)$this->one('SELECT id FROM working_hours WHERE organization_id=? AND advisor_id=? LIMIT 1',[$this->org,$advisor]);
    }
    public function hasWorkingHours(int $advisor):bool {
        return $this->hasIndividualHours($advisor)||$this->organizationHours()!==null;
    }
    public function effectiveWorkingHours(int $advisor):array {
        $own=$this->rows('SELECT weekday,start_time,end_time FROM working_hours WHERE organization_id=? AND advisor_id=? ORDER BY weekday,start_time',[$this->org,$advisor]);
        if($own)return $own;
        $standard=$this->organizationHours();if($standard===null)return [];
        return self::windowsFromWeek($standard);
    }
    private static function windowsFromWeek(array $standard):array {
        $out=[];$minute=static fn($time)=>(int)substr($time,0,2)*60+(int)substr($time,3,2);
        $clock=static fn($m)=>sprintf('%02d:%02d',intdiv($m,60),$m%60);
        foreach(self::validatedOrganizationHours($standard) as $day=>$r){
            if(!$r['active'])continue;
            if(!$r['pause']){$out[]=['weekday'=>$day,'start_time'=>$r['start'],'end_time'=>$r['end']];continue;}
            $a=$minute($r['start']);$b=$minute($r['end']);$pauseStart=$a+intdiv($b-$a-$r['pause'],2);$pauseEnd=$pauseStart+$r['pause'];
            if($pauseStart>$a)$out[]=['weekday'=>$day,'start_time'=>$r['start'],'end_time'=>$clock($pauseStart)];
            if($pauseEnd<$b)$out[]=['weekday'=>$day,'start_time'=>$clock($pauseEnd),'end_time'=>$r['end']];
        }
        return $out;
    }
    public function hoursProfileScope(int $advisor):void {
        $this->requireRole('administrator','advisor');$this->requireModule('calendar');
        if(!$this->role('administrator')&&$advisor!==$this->actor())throw new PortalDenied('Nur eigene Vorgänge.');
        if(!OpenConsultation::host($this,$advisor,false)&&!($this->role('administrator')&&$this->hasIndividualHours($advisor)))throw new \InvalidArgumentException('Berater nicht verfügbar.');
    }
    public function hoursProfile(int $advisor):array {
        $this->hoursProfileScope($advisor);
        return $this->rows('SELECT id,weekday,start_time,end_time FROM working_hours WHERE organization_id=? AND advisor_id=? ORDER BY weekday,start_time,id',[$this->org,$advisor]);
    }
    public static function hoursProfileDigest(array $rows):string {
        return hash('sha256',json_encode($rows,JSON_THROW_ON_ERROR));
    }
    /** Restore only explicitly saved breaks whose actual availability windows still exist. */
    public function restoreProfileBreaks(int $advisor,array $rows,array &$week):array {
        $this->hoursProfileScope($advisor);
        $raw=$this->one('SELECT setting_value FROM organization_settings WHERE organization_id=? AND setting_key=?',[$this->org,'hours_breaks_'.$advisor]);
        if(!$raw)return $rows;
        $saved=json_decode($raw['setting_value'],true);
        if(!is_array($saved))return $rows;
        $windows=[];
        foreach($rows as $idx=>$r)$windows[(int)$r['weekday'].'/'.substr($r['start_time'],0,5).'/'.substr($r['end_time'],0,5)]=$idx;
        foreach($saved as $day=>$rule){
            if(!isset($week[$day])||!is_array($rule)||empty($rule['active'])||empty($rule['pause']))continue;
            $candidate=array_fill(1,7,['active'=>false,'start'=>'09:00','end'=>'17:00','pause'=>0]);
            $candidate[$day]=$rule;
            try{$parts=self::windowsFromWeek($candidate);}catch(\InvalidArgumentException){continue;}
            $matched=[];
            foreach($parts as $part){
                $key=$day.'/'.$part['start_time'].'/'.$part['end_time'];
                if(!isset($windows[$key]))continue 2;
                $matched[]=$windows[$key];
            }
            if(!$matched)continue;
            $week[$day]=$rule;
            foreach($matched as $idx)unset($rows[$idx]);
        }
        return $rows;
    }
    private function persistBreaks(int $advisor,array $breaks):void {
        if($breaks)$this->setting('hours_breaks_'.$advisor,json_encode($breaks,JSON_THROW_ON_ERROR));
        else $this->run('DELETE FROM organization_settings WHERE organization_id=? AND setting_key=?',[$this->org,'hours_breaks_'.$advisor]);
    }
    private function pruneBreaks(int $advisor):void {
        // After removing the last row an inactive advisor no longer has a readable profile.
        if(!$this->hasIndividualHours($advisor)){
            $this->persistBreaks($advisor,[]);
            return;
        }
        $week=array_fill(1,7,[]);
        $this->restoreProfileBreaks($advisor,$this->hoursProfile($advisor),$week);
        $this->persistBreaks($advisor,array_filter($week));
    }
    /** Replace a weekly profile atomically; retain unchanged window IDs. */
    public function saveHoursProfile(int $advisor,string $mode,array $days,array $extras,string $expected):void {
        $this->hoursProfileScope($advisor);
        if(!in_array($mode,['standard','individual'],true))throw new \InvalidArgumentException('Ungültige Arbeitszeitregel.');
        $windows=$mode==='individual'?self::windowsFromWeek($days):[];
        if($mode==='individual'){
            if(count($extras)>64)throw new \InvalidArgumentException('Zu viele zusätzliche Arbeitszeitfenster.');
            foreach($extras as $r){
                if(!is_array($r)||!isset($r['weekday'],$r['start_time'],$r['end_time'])||(!is_int($r['weekday'])&&!is_string($r['weekday']))||!in_array((string)$r['weekday'],array_map('strval',range(1,7)),true)||!is_string($r['start_time'])||!is_string($r['end_time'])||!preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d$/D',$r['start_time'])||!preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d$/D',$r['end_time'])||$r['start_time']>=$r['end_time'])throw new \InvalidArgumentException('Ungültiges zusätzliches Arbeitszeitfenster.');
                $windows[]=$r;
            }
            if(!$windows)throw new \InvalidArgumentException('Mindestens ein Arbeitstag erforderlich.');
        }
        usort($windows,static fn($a,$b)=>[(int)$a['weekday'],$a['start_time']]<=>[(int)$b['weekday'],$b['start_time']]);
        $previous=null;
        foreach($windows as $r){
            if($previous&&(int)$previous['weekday']===(int)$r['weekday']&&$previous['end_time']>$r['start_time'])throw new \InvalidArgumentException('Arbeitszeiten überlappen.');
            $previous=$r;
        }
        $breaks=$mode==='individual'?array_filter(self::validatedOrganizationHours($days),static fn($r)=>$r['active']&&$r['pause']>0):[];
        $this->transaction(function()use($advisor,$windows,$expected,$breaks){
            $old=$this->hoursProfile($advisor);
            if(!hash_equals(self::hoursProfileDigest($old),$expected))throw new \InvalidArgumentException('Das Arbeitszeitprofil wurde zwischenzeitlich geändert. Bitte neu laden.');
            $key=static fn($r)=>(int)$r['weekday'].'/'.substr($r['start_time'],0,5).'/'.substr($r['end_time'],0,5);
            $remaining=[];foreach($windows as $r)$remaining[$key($r)]=$r;
            foreach($old as $r){
                $k=$key($r);
                if(isset($remaining[$k])){unset($remaining[$k]);continue;}
                $this->run('DELETE FROM working_hours WHERE organization_id=? AND id=?',[$this->org,$r['id']]);
                $this->audit('hours.removed','working_hours',(int)$r['id']);
            }
            foreach($remaining as $r){
                $this->run('INSERT INTO working_hours(organization_id,advisor_id,weekday,start_time,end_time) VALUES(?,?,?,?,?)',[$this->org,$advisor,$r['weekday'],$r['start_time'],$r['end_time']]);
                $this->audit('hours.created','working_hours',$this->id());
            }
            $this->validateEffectiveHours($advisor);
            $this->persistBreaks($advisor,$breaks);
            $this->audit('hours.profile_updated','user',$advisor);
        });
    }
    public function saveOrganizationHours(array $days,?string $expected=null):void {
        $this->requireRole('administrator');$this->requireModule('calendar');$days=self::validatedOrganizationHours($days);
        $this->transaction(function()use($days,$expected){
            $this->requireModule('calendar');
            if($expected!==null&&!hash_equals(self::hoursProfileDigest($this->organizationHours()??[]),$expected)){
                throw new \InvalidArgumentException('Die Wochenarbeitszeiten wurden zwischenzeitlich geändert. Der aktuelle Stand wurde geladen. Bitte prüfen und erneut bearbeiten.');
            }
            $this->setting('calendar_default_hours',json_encode($days,JSON_THROW_ON_ERROR));
            foreach($this->rows("SELECT u.id FROM users u WHERE u.organization_id=? AND u.active=1 AND EXISTS(SELECT 1 FROM user_roles ur JOIN roles r ON r.id=ur.role_id WHERE ur.user_id=u.id AND r.code IN ('administrator','advisor'))",[$this->org]) as $host){$advisor=(int)$host['id'];if(!$this->hasIndividualHours($advisor))$this->validateEffectiveHours($advisor);}
            $this->audit('hours.organization_updated','organization',$this->org);
        });
    }
    /** Check all affected future records within the same organization lock as booking. */
    private function validateEffectiveHours(int $advisor):void {
        foreach($this->rows("SELECT sl.starts_at,sl.ends_at,COALESCE(b.minutes,0) buffer FROM consultation_slots sl LEFT JOIN slot_buffers b ON b.slot_id=sl.id WHERE sl.organization_id=? AND sl.advisor_id=? AND sl.status<>'cancelled' AND DATE_ADD(sl.ends_at,INTERVAL COALESCE(b.minutes,0) MINUTE)>UTC_TIMESTAMP()",[$this->org,$advisor]) as $r)
            if(!$this->withinWorkingHours($advisor,self::fromUtc($r['starts_at']),BookingPolicy::bufferedEnd(self::fromUtc($r['ends_at']),(int)$r['buffer'])))throw new \InvalidArgumentException('Arbeitszeiten kollidieren mit bestehenden Beratungsterminen. Bitte zuerst die Termine bearbeiten.');
        if(!$this->hasWorkingHours($advisor))return;
        foreach($this->rows("SELECT o.starts_at,o.ends_at FROM open_session_occurrences o JOIN open_session_plans p ON p.id=o.plan_id WHERE p.organization_id=? AND p.advisor_id=? AND p.status<>'cancelled' AND o.cancelled=0 AND o.ends_at>UTC_TIMESTAMP()",[$this->org,$advisor]) as $r)
            if(!$this->withinWorkingHours($advisor,self::fromUtc($r['starts_at']),self::fromUtc($r['ends_at'])))throw new \InvalidArgumentException('Arbeitszeiten kollidieren mit bestehenden Sprechstunden. Bitte zuerst die Termine bearbeiten.');
    }
    public function withinWorkingHours(int $advisor,\DateTimeImmutable $start,\DateTimeImmutable $end):bool {
        if($start>=$end)return false;
        $z=CalendarRules::timezone($this->organization()['timezone']);$a=$start->setTimezone($z);$b=$end->setTimezone($z);
        if($a->format('Y-m-d')!==$b->format('Y-m-d'))return false;
        $windows=array_filter($this->effectiveWorkingHours($advisor),static fn($w)=>(int)$w['weekday']===(int)$a->format('N'));
        $allowed=false;
        foreach($windows as $w) {
            try{$from=CalendarRules::local($a->format('Y-m-d'),substr($w['start_time'],0,5),$z->getName());$to=CalendarRules::local($a->format('Y-m-d'),substr($w['end_time'],0,5),$z->getName());if($from<=$start&&$end<=$to)$allowed=true;}catch(\InvalidArgumentException){}
        }
        return $allowed;
    }
    /** Defaults preserve existing holiday blocking. School holidays are informational only. */
    public function calendarPolicy():array {
        $r=$this->one("SELECT setting_value FROM organization_settings WHERE organization_id=? AND setting_key='calendar_policy'",[$this->org]);
        return $r?json_decode($r['setting_value'],true,8,JSON_THROW_ON_ERROR):['holiday'=>true,'school'=>true];
    }
    public function blockConflict(int $advisor,\DateTimeImmutable $a,\DateTimeImmutable $b):bool {
        $holiday=$this->calendarPolicy()['holiday']?'':" AND kind<>'holiday'";
        return (bool)$this->one('SELECT id FROM calendar_blocks WHERE organization_id=? AND (advisor_id IS NULL OR advisor_id=?) AND starts_at<? AND ends_at>?'.$holiday.' LIMIT 1',[$this->org,$advisor,self::utc($b),self::utc($a)])
            ||(bool)$this->one('SELECT id FROM calendar_periods WHERE organization_id=? AND closed=1 AND starts_at<? AND ends_at>? LIMIT 1',[$this->org,self::utc($b),self::utc($a)]);
    }
    private function assertCalendarBlockFree(?int $advisor,\DateTimeImmutable $a,\DateTimeImmutable $b):void {
        $args=[$this->org,self::utc($b),self::utc($a)];$scope='';if($advisor!==null){$scope=' AND sl.advisor_id=?';$args[]=$advisor;}
        if($this->one("SELECT sl.id FROM consultation_slots sl LEFT JOIN slot_buffers bf ON bf.slot_id=sl.id WHERE sl.organization_id=? AND sl.status<>'cancelled' AND sl.starts_at<? AND DATE_ADD(sl.ends_at,INTERVAL COALESCE(bf.minutes,0) MINUTE)>?".$scope.' LIMIT 1',$args))throw new \InvalidArgumentException('Sperre kollidiert mit bestehenden Beratungsterminen. Bitte zuerst die Termine bearbeiten.');
        if(OpenConsultation::reserved($this,$advisor,$a,$b))throw new \InvalidArgumentException('Sperre kollidiert mit bestehenden Sprechstunden. Bitte zuerst die Termine bearbeiten.');
    }
    public function saveCalendarPolicy(bool $holiday,bool $school):void {
        $this->requireRole('administrator');$this->requireModule('calendar');
        $this->transaction(function()use($holiday,$school){
            $this->requireModule('calendar');
            if($holiday&&!$this->calendarPolicy()['holiday']){
                $now=new \DateTimeImmutable('now',new \DateTimeZone('UTC'));
                foreach($this->rows("SELECT advisor_id,starts_at,ends_at FROM calendar_blocks WHERE organization_id=? AND kind='holiday' AND ends_at>UTC_TIMESTAMP()",[$this->org]) as $r)
                    $this->assertCalendarBlockFree($r['advisor_id']===null?null:(int)$r['advisor_id'],max($now,self::fromUtc($r['starts_at'])),self::fromUtc($r['ends_at']));
            }
            $this->setting('calendar_policy',json_encode(['holiday'=>$holiday,'school'=>$school],JSON_THROW_ON_ERROR));
            $this->audit('calendar.policy_updated','organization',$this->org);
        });
    }
    public static function periodRevision(array $row):string {
        return hash('sha256',json_encode([(int)$row['organization_id'],(int)$row['id'],$row['kind'],$row['starts_at'],$row['ends_at'],$row['label'],$row['region'],(int)$row['closed'],$row['notes']],JSON_THROW_ON_ERROR));
    }
    private function currentPeriod(int $id,?string $revision):array {
        $row=$this->one('SELECT * FROM calendar_periods WHERE organization_id=? AND id=? FOR UPDATE',[$this->org,$id]);
        if(!$row)throw new StaleCalendarPeriod('Der Kalenderzeitraum ist nicht mehr vorhanden.');
        if($revision!==null&&!hash_equals(self::periodRevision($row),$revision))throw new StaleCalendarPeriod('Der Kalenderzeitraum wurde inzwischen geändert. Bitte prüfen Sie den aktuellen Stand.');
        return $row;
    }
    public function saveCalendarPeriod(string $kind,string $label,string $start,string $end,string $region,bool $closed,int $id=0,?string $notes=null,?string $revision=null):int {
        $this->requireRole('administrator');$this->requireModule('calendar');
        if(!in_array($kind,['school','special','company','bridge'],true)||($kind==='school'&&$closed))throw new \InvalidArgumentException('Ungültiger Zeitraum.');
        $label=self::text($label,190);$region=self::text($region,190,$kind==='school');$notes=$notes===null?null:self::text($notes,1000,false);
        return $this->transaction(function()use($kind,$label,$region,$closed,$id,$start,$end,$notes,$revision){
            $this->requireModule('calendar');
            $a=$this->local($start.'T00:00');$last=$this->local($end.'T00:00');
            if($last<$a||(int)$a->format('Y')<2000||(int)$last->format('Y')>2100)throw new \InvalidArgumentException('Ungültiger Datumsbereich.');
            $b=$this->local($last->modify('+1 day')->format('Y-m-d').'T00:00');
            if($id){
                $previous=$this->currentPeriod($id,$revision);
                if(($previous['kind']==='school')!==($kind==='school'))throw new \InvalidArgumentException('Schulferien und betriebliche Kalenderzeiträume werden getrennt verwaltet.');
                $notes??=$previous['notes'];
            }
            $notes??='';
            if($closed)$this->assertCalendarBlockFree(null,$a,$b);
            if($id)$this->run('UPDATE calendar_periods SET starts_at=?,ends_at=?,kind=?,label=?,region=?,closed=?,notes=? WHERE organization_id=? AND id=?',[self::utc($a),self::utc($b),$kind,$label,$region,(int)$closed,$notes,$this->org,$id]);
            else {$this->run('INSERT INTO calendar_periods(organization_id,starts_at,ends_at,kind,label,region,closed,notes) VALUES(?,?,?,?,?,?,?,?)',[$this->org,self::utc($a),self::utc($b),$kind,$label,$region,(int)$closed,$notes]);$id=$this->id();}
            $this->audit('calendar.period_saved','calendar_period',$id);return $id;
        });
    }
    public function deleteCalendarPeriod(int $id,?string $revision=null):void {
        $this->requireRole('administrator');$this->requireModule('calendar');
        $this->transaction(function()use($id,$revision){
            $this->requireModule('calendar');
            $this->currentPeriod($id,$revision);
            if(!$this->run('DELETE FROM calendar_periods WHERE organization_id=? AND id=?',[$this->org,$id]))throw new \InvalidArgumentException('Zeitraum fehlt.');
            $this->audit('calendar.period_deleted','calendar_period',$id);
        });
    }
    private function ownCalendarEvents(int $advisor,int $except):array {
            $ids=[];$key=$this->graph->calendarIdentity($advisor);
            if($except&&$key){$r=$this->one("SELECT g.event_id FROM booking_graph_events g JOIN bookings b ON b.id=g.booking_id JOIN consultation_slots sl ON sl.id=b.slot_id WHERE g.organization_id=? AND sl.organization_id=? AND sl.id=? AND g.advisor_id=? AND g.mapping_key=? AND g.state='synced' AND g.event_id IS NOT NULL",[$this->org,$this->org,$except,$advisor,$key]);if($r)$ids[]=$r['event_id'];}
            return $ids;
    }
    public function availability(int $advisor,\DateTimeImmutable $start,\DateTimeImmutable $end,int $except=0):bool {
        if(!$this->withinWorkingHours($advisor,$start,$end))return false;
        if(OpenConsultation::reserved($this,$advisor,$start,$end))return false;
        if($this->enabled('integrations')&&$this->graph){
            $ids=$this->ownCalendarEvents($advisor,$except);
            if(!$this->graph->freeExcept($advisor,$start,$end,$ids))return false;
        }
        return !$this->blockConflict($advisor,$start,$end);
    }
    public static function utc(\DateTimeImmutable $d):string {return $d->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s');}
    public static function fromUtc(string $d):\DateTimeImmutable {return new \DateTimeImmutable($d,new \DateTimeZone('UTC'));}
    public function local(string $s):\DateTimeImmutable {
        if(!preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}$/D',$s))throw new \InvalidArgumentException('Ungültiger Zeitpunkt.');
        return CalendarRules::local(substr($s,0,10),substr($s,11),$this->organization()['timezone']);
    }
    public function display(string $s):string {return self::fromUtc($s)->setTimezone(CalendarRules::timezone($this->organization()['timezone']))->format('d.m.Y H:i');}
    public static function windowRevision(int $advisor,array $rows):string {
        // List rows include presentation data. Only the complete underlying
        // weekly schedule is relevant, including the other half of a break.
        $windows=[];
        foreach($rows as $row)$windows[(int)$row['id']]=[(int)$row['weekday'],$row['start_time'],$row['end_time']];
        ksort($windows,SORT_NUMERIC);
        return self::hoursProfileDigest([$advisor,$windows]);
    }
    private function checkWindowRevision(int $advisor,?string $revision):void {
        if($revision!==null&&!hash_equals(self::windowRevision($advisor,$this->hoursProfile($advisor)),$revision))
            throw new StaleHoursWindow('Das Arbeitszeitprofil wurde inzwischen geändert. Bitte prüfen Sie die aktuellen Zeitfenster.');
    }
    public function addHours(int $advisor,int $weekday,string $start,string $end,int $edit=0,?string $revision=null):int {
        $this->requireModule('calendar');$this->hoursProfileScope($advisor);
        if($weekday<1||$weekday>7||!preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d$/D',$start)||!preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d$/D',$end)||$start>=$end)throw new \InvalidArgumentException('Ungültiges Arbeitszeitfenster.');
        return $this->transaction(function()use($advisor,$weekday,$start,$end,$edit,$revision){
            $this->requireModule('calendar');$this->hoursProfileScope($advisor);
            $this->checkWindowRevision($advisor,$revision);
            $old=$edit?($this->one('SELECT * FROM working_hours WHERE organization_id=? AND id=? AND advisor_id=?',[$this->org,$edit,$advisor])??throw new \InvalidArgumentException('Arbeitszeit fehlt oder falscher Berater.')):null;
            if($this->one('SELECT id FROM working_hours WHERE advisor_id=? AND weekday=? AND start_time<? AND end_time>? AND id<>?',[$advisor,$weekday,$end,$start,$edit]))throw new \InvalidArgumentException('Arbeitszeiten überlappen.');
            if($old){
                $this->run('UPDATE working_hours SET weekday=?,start_time=?,end_time=? WHERE organization_id=? AND id=?',[$weekday,$start,$end,$this->org,$edit]);
                $this->validateEffectiveHours($advisor);
                $this->pruneBreaks($advisor);
                $this->audit('hours.updated','working_hours',$edit);return $edit;
            }
            // The first window also restricts previously unrestricted open sessions.
            $firstWindow=!$this->hasIndividualHours($advisor);
            $this->run('INSERT INTO working_hours(organization_id,advisor_id,weekday,start_time,end_time) VALUES(?,?,?,?,?)',[$this->org,$advisor,$weekday,$start,$end]);
            $id=$this->id();if($firstWindow)$this->validateEffectiveHours($advisor);$this->audit('hours.created','working_hours',$id);return $id;
        });
    }
    public function removeHours(int $id,?string $revision=null):void {
        $this->requireModule('calendar');
        $this->transaction(function()use($id,$revision){
            $this->requireModule('calendar');
            $r=$this->one('SELECT * FROM working_hours WHERE organization_id=? AND id=? FOR UPDATE',[$this->org,$id])??throw new StaleHoursWindow('Arbeitszeit fehlt.');
            $this->hoursProfileScope((int)$r['advisor_id']);
            $this->checkWindowRevision((int)$r['advisor_id'],$revision);
            $this->run('DELETE FROM working_hours WHERE id=?',[$id]);
            $this->validateEffectiveHours((int)$r['advisor_id']);
            $this->pruneBreaks((int)$r['advisor_id']);
            $this->audit('hours.removed','working_hours',$id);
        });
    }
    public const ABSENCE_REASONS=['vacation'=>'Urlaub','sickness'=>'Krankheit','other'=>'Sonstige'];
    /** Date-only absence ends at midnight after the inclusive last local date, including DST changes. */
    public static function blockRevision(array $r):string {
        if($r['kind']==='holiday')return self::holidayRevision($r);
        $replacement=$r['replacement_id']??null;
        return hash('sha256',json_encode([self::holidayRevision($r),$r['reason']??null,$replacement===null?null:(int)$replacement],JSON_THROW_ON_ERROR));
    }
    private function lockedBlock(int $id,?string $revision,bool $removal=false):array {
        $row=$this->one('SELECT b.*,d.reason,d.replacement_id FROM calendar_blocks b LEFT JOIN absence_details d ON d.block_id=b.id WHERE b.organization_id=? AND b.id=? FOR UPDATE',[$this->org,$id]);
        if(!$row)throw new StaleBlock('Die Sperrzeit ist nicht mehr vorhanden.');
        // Administrators can still remove historical blocks of inactive staff.
        if(!$removal||!$this->role('administrator')){
            if($row['advisor_id']===null)$this->requireRole('administrator');else $this->advisorScope((int)$row['advisor_id']);
        }
        if($row['kind']==='holiday')self::checkHolidayRevision($row,$revision);
        elseif($revision!==null&&!hash_equals(self::blockRevision($row),$revision))throw new StaleBlock('Die Sperrzeit oder Vertretung wurde inzwischen geändert. Bitte prüfen Sie den aktuellen Stand.');
        return $row;
    }
    public function saveAbsence(?int $advisor,string $kind,string $mode,string $from,string $until,string $fromTime,string $untilTime,string $label,int $edit,?int $replacement,?string $revision=null):int {
        if(!in_array($mode,['days','time'],true))throw new \InvalidArgumentException('Ungültiger Zeitraumtyp.');
        $reason=self::ABSENCE_REASONS[$kind]??null;
        $realKind=$reason!==null?'absence':$kind;
        if(!in_array($realKind,['absence','break','external'],true)||($replacement!==null&&($advisor===null||$realKind!=='absence')))throw new \InvalidArgumentException('Vertretung ist nur für eine persönliche Abwesenheit möglich.');
        $a=$this->local($from.'T'.($mode==='days'?'00:00':$fromTime));
        $last=$this->local($until.'T'.($mode==='days'?'00:00':$untilTime));
        if($mode==='days'&&$last<$a)throw new \InvalidArgumentException('Ungültiger Zeitraum.');
        $b=$mode==='days'?$last->modify('+1 day'):$last;
        if($label==='')$label=$reason??match($realKind){'absence'=>'Abwesenheit','break'=>'Pause','external'=>'Belegt (manuell)'};
        $meta=$realKind==='absence'?['reason'=>$reason!==null?$kind:'other','replacement'=>$replacement]:[];
        return $this->addBlock($advisor,$a->format('Y-m-d\TH:i'),$b->format('Y-m-d\TH:i'),$realKind,$label,$edit,$meta,$revision);
    }
    public function addBlock(?int $advisor,string $start,string $end,string $kind,string $label,int $edit=0,?array $metadata=null,?string $revision=null):int {
        $this->requireModule('calendar');if($advisor===null)$this->requireRole('administrator');else $this->advisorScope($advisor);
        if(!in_array($kind,['absence','holiday','break','external'],true))throw new \InvalidArgumentException('Ungültige Sperre.');
        $label=self::text($label,190);if($kind==='external')$label='Belegt (manuell)';
        return $this->transaction(function()use($advisor,$start,$end,$kind,$label,$edit,$metadata,$revision){
            $this->requireModule('calendar');if($advisor!==null)$this->advisorScope($advisor);
            if($edit){
                $old=$this->lockedBlock($edit,$revision);
            }
            $a=$this->local($start);$b=$this->local($end);if($a>=$b)throw new \InvalidArgumentException('Ungültiges Intervall.');
            // Old timed blocks remain editable; duplicate overlapping absences are rejected.
            if($kind==='absence'&&$this->one("SELECT id FROM calendar_blocks WHERE organization_id=? AND kind='absence' AND advisor_id <=> ? AND starts_at<? AND ends_at>? AND id<>? LIMIT 1",[$this->org,$advisor,self::utc($b),self::utc($a),$edit]))throw new \InvalidArgumentException('Für diesen Zeitraum besteht bereits eine überlappende Abwesenheit.');
            $meta=$metadata;
            if($meta===null&&$edit&&$kind==='absence'){
                $existing=$this->one('SELECT reason,replacement_id FROM absence_details WHERE block_id=?',[$edit]);
                if($existing)$meta=['reason'=>$existing['reason'],'replacement'=>$existing['replacement_id']===null?null:(int)$existing['replacement_id']];
            }
            if($meta&&$kind==='absence'){
                $reason=$meta['reason']??null;$replacement=$meta['replacement']??null;
                if(!is_string($reason)||!isset(self::ABSENCE_REASONS[$reason])||($replacement!==null&&(!is_int($replacement)||$advisor===null||$advisor===$replacement)))throw new \InvalidArgumentException('Ungültige Vertretung oder Abwesenheitsart.');
                if($replacement!==null){
                    $this->advisor($replacement);
                    if($this->one("SELECT id FROM calendar_blocks WHERE organization_id=? AND advisor_id=? AND kind='absence' AND starts_at<? AND ends_at>? AND id<>? LIMIT 1",[$this->org,$replacement,self::utc($b),self::utc($a),$edit]))
                        throw new \InvalidArgumentException('Die gewählte Vertretung ist in diesem Zeitraum selbst abwesend.');
                }
            }elseif($meta)throw new \InvalidArgumentException('Vertretung ist nur für Abwesenheiten möglich.');
            if($kind==='absence'&&$advisor!==null&&$this->one("SELECT b.id FROM calendar_blocks b JOIN absence_details d ON d.block_id=b.id WHERE b.organization_id=? AND b.kind='absence' AND d.replacement_id=? AND b.starts_at<? AND b.ends_at>? AND b.id<>? LIMIT 1",[$this->org,$advisor,self::utc($b),self::utc($a),$edit]))
                throw new \InvalidArgumentException('Für diesen Zeitraum ist bereits eine Vertretung übernommen. Bitte zuerst die Vertretung ändern oder die Administration informieren.');
            if($kind!=='holiday'||$this->calendarPolicy()['holiday'])$this->assertCalendarBlockFree($advisor,$a,$b);
            if($edit){
                $this->run('UPDATE calendar_blocks SET advisor_id=?,starts_at=?,ends_at=?,kind=?,label=? WHERE organization_id=? AND id=?',[$advisor,self::utc($a),self::utc($b),$kind,$label,$this->org,$edit]);
                $id=$edit;$this->audit('block.updated','calendar_block',$id);
            }else{
                $this->run('INSERT INTO calendar_blocks(organization_id,advisor_id,starts_at,ends_at,kind,label) VALUES(?,?,?,?,?,?)',[$this->org,$advisor,self::utc($a),self::utc($b),$kind,$label]);
                $id=$this->id();$this->audit('block.created','calendar_block',$id);
            }
            if($meta&&$kind==='absence')$this->run('INSERT INTO absence_details(block_id,reason,replacement_id) VALUES(?,?,?) ON DUPLICATE KEY UPDATE reason=VALUES(reason),replacement_id=VALUES(replacement_id)',[$id,$reason,$replacement]);
            elseif($kind!=='absence'||$meta!==null)$this->run('DELETE FROM absence_details WHERE block_id=?',[$id]);
            return $id;
        });
    }
    /** A manually maintained public holiday is a whole local calendar day, not a personal absence. */
    public static function holidayRevision(array $r):string {
        return hash('sha256',json_encode([(int)$r['id'],(int)$r['organization_id'],$r['kind'],$r['advisor_id']===null?null:(int)$r['advisor_id'],$r['starts_at'],$r['ends_at'],$r['label']],JSON_THROW_ON_ERROR));
    }
    private static function checkHolidayRevision(array $r,?string $revision):void {
        if($revision!==null&&!hash_equals(self::holidayRevision($r),$revision))throw new StaleHoliday('Der Feiertag wurde inzwischen geändert. Bitte prüfen Sie den aktuellen Stand.');
    }
    public function saveHoliday(string $date,string $label,int $id=0,?string $revision=null):int {
        $this->requireRole('administrator');$this->requireModule('calendar');
        $label=self::text($label,190);
        return $this->transaction(function()use($date,$label,$id,$revision){
            $this->requireModule('calendar');
            if(!preg_match('/^\d{4}-\d{2}-\d{2}$/D',$date)||(int)substr($date,0,4)<2000||(int)substr($date,0,4)>2100)throw new \InvalidArgumentException('Ungültiges Feiertagsdatum.');
            try{$a=$this->local($date.'T00:00');$b=$this->local($a->modify('+1 day')->format('Y-m-d').'T00:00');}catch(\InvalidArgumentException){throw new \InvalidArgumentException('Ungültiges Feiertagsdatum.');}
            if($id){
                $old=$this->one("SELECT * FROM calendar_blocks WHERE organization_id=? AND id=? AND kind='holiday' AND advisor_id IS NULL",[$this->org,$id])??throw new StaleHoliday('Feiertag nicht mehr vorhanden.');
                self::checkHolidayRevision($old,$revision);
                $zone=$a->getTimezone();$start=self::fromUtc($old['starts_at'])->setTimezone($zone);$end=self::fromUtc($old['ends_at'])->setTimezone($zone);
                if($start->format('H:i:s')!=='00:00:00'||$end!=$start->modify('+1 day'))throw new \InvalidArgumentException('Historische abweichende Sperre bitte im erweiterten Editor bearbeiten.');
            }
            if($this->one("SELECT id FROM calendar_blocks WHERE organization_id=? AND kind='holiday' AND advisor_id IS NULL AND starts_at<? AND ends_at>? AND id<>? LIMIT 1",[$this->org,self::utc($b),self::utc($a),$id]))throw new \InvalidArgumentException('Für dieses Datum ist bereits ein Feiertag hinterlegt.');
            if($this->calendarPolicy()['holiday'])$this->assertCalendarBlockFree(null,$a,$b);
            if($id){$this->run('UPDATE calendar_blocks SET starts_at=?,ends_at=?,label=? WHERE organization_id=? AND id=?',[self::utc($a),self::utc($b),$label,$this->org,$id]);$this->audit('holiday.updated','calendar_block',$id);}
            else{$this->run("INSERT INTO calendar_blocks(organization_id,advisor_id,starts_at,ends_at,kind,label) VALUES(?,NULL,?,?,'holiday',?)",[$this->org,self::utc($a),self::utc($b),$label]);$id=$this->id();$this->audit('holiday.created','calendar_block',$id);}
            return $id;
        });
    }
    public function removeBlock(int $id,?string $revision=null):void {
        $this->requireModule('calendar');$this->transaction(function()use($id,$revision){
            $this->requireModule('calendar');
            $this->lockedBlock($id,$revision,true);
            $this->run('DELETE FROM calendar_blocks WHERE id=?',[$id]);$this->audit('block.removed','calendar_block',$id);
        });
    }
    private function insertSlot(int $type,int $advisor,\DateTimeImmutable $a,?int $duration=null):int {
        $t=$this->type($type,true);$this->advisorScope($advisor);
        $b=$a->add(new \DateInterval('PT'.CalendarRules::duration($duration??(int)$t['duration_minutes']).'M'));
        $policy=new BookingPolicy($this);$buffer=$policy->get($type)['buffer_minutes'];
        if($a->getTimestamp()<=time()||$a->getTimestamp()>time()+366*86400||!$policy->available($advisor,$a,$b,$buffer))throw new \InvalidArgumentException('Zeit inklusive Terminpuffer nicht verfügbar.');
        $this->run('INSERT INTO consultation_slots(organization_id,type_id,advisor_id,starts_at,ends_at) VALUES(?,?,?,?,?)',[$this->org,$type,$advisor,self::utc($a),self::utc($b)]);
        $id=$this->id();if($buffer)$this->run('INSERT INTO slot_buffers(slot_id,minutes) VALUES(?,?)',[$id,$buffer]);$this->audit('slot.created','slot',$id);return $id;
    }
    /** Active contact choices scoped to this organization and, for advisors, their own assignments. */
    public function bookingContacts(?int $id=null):array {
        $this->requireRole('administrator','advisor');$this->requireModule('contacts');
        $sql='SELECT c.id,c.email,c.display_name FROM contacts c WHERE c.organization_id=? AND NOT EXISTS(SELECT 1 FROM contact_archives ca WHERE ca.contact_id=c.id) AND NOT EXISTS(SELECT 1 FROM privacy_history_contacts ph WHERE ph.organization_id=c.organization_id AND ph.contact_id=c.id)';
        $args=[$this->org];
        if(!$this->role('administrator')){
            $sql.=' AND (EXISTS(SELECT 1 FROM bookings b JOIN consultation_slots sl ON sl.id=b.slot_id WHERE b.contact_id=c.id AND sl.organization_id=c.organization_id AND sl.advisor_id=?) OR EXISTS(SELECT 1 FROM questions q JOIN question_assignments qa ON qa.question_id=q.id WHERE q.organization_id=c.organization_id AND q.contact_id=c.id AND qa.advisor_id=?))';
            $args[]=$this->actor();$args[]=$this->actor();
        }
        if($id!==null){$sql.=' AND c.id=?';$args[]=$id;}
        return $this->rows($sql.' ORDER BY c.display_name,c.id',$args);
    }
    /** Defaults are suggestions, not restrictions on the actual assigned advisor. */
    public const TOPIC_REMINDERS=['default'=>'Vorgabe des Sprechstundentyps',0=>'Keine Erinnerung',15=>'15 Minuten vorher',30=>'30 Minuten vorher',60=>'1 Stunde vorher',120=>'2 Stunden vorher',1440=>'1 Tag vorher',2880=>'2 Tage vorher',10080=>'7 Tage vorher'];
    public static function topicRevision(array $row):string {
        return hash('sha256',json_encode([(int)$row['id'],$row['name'],(int)$row['active'],
            $row['duration_minutes']===null?null:(int)$row['duration_minutes'],
            $row['advisor_id']===null?null:(int)$row['advisor_id'],
            $row['reminder_minutes']===null?null:(int)$row['reminder_minutes']],JSON_THROW_ON_ERROR));
    }
    public function topicSnapshot(int $id):array {
        return $this->one('SELECT t.id,t.name,t.active,t.duration_minutes,d.advisor_id,d.reminder_minutes FROM consultation_topics t LEFT JOIN topic_defaults d ON d.topic_id=t.id WHERE t.organization_id=? AND t.id=?',[$this->org,$id])
            ??throw new StaleTopic('Dieses Beratungsthema ist nicht mehr verfügbar.');
    }
    /** Validate after the organization lock, before any writes. */
    public function requireCurrentTopic(int $id,string $expected):array {
        $row=$this->topicSnapshot($id);
        if(!hash_equals(self::topicRevision($row),$expected))throw new StaleTopic('Das Beratungsthema wurde inzwischen geändert. Bitte prüfen Sie den aktuellen Stand in der Übersicht.');
        return $row;
    }
    public function topicDefaults(int $topic):array {
        return $this->one('SELECT d.advisor_id,d.reminder_minutes FROM consultation_topics t LEFT JOIN topic_defaults d ON d.topic_id=t.id WHERE t.organization_id=? AND t.id=?',[$this->org,$topic])??throw new \InvalidArgumentException('Beratungsthema fehlt.');
    }
    /** Called under the same organization transaction as topic creation/editing. */
    public function saveTopicDefaultsLocked(int $topic,?string $advisorValue,?string $reminderValue):void {
        $this->requireRole('administrator','editor');
        $old=$this->topicDefaults($topic);$advisor=$old['advisor_id']===null?null:(int)$old['advisor_id'];$reminder=$old['reminder_minutes']===null?null:(int)$old['reminder_minutes'];
        if($advisorValue!==null){
            $chosen=in_array($advisorValue,['','0'],true)?null:self::positive($advisorValue);
            if($chosen!==null&&$chosen!==$advisor)$this->advisor($chosen);
            $advisor=$chosen;
        }
        if($reminderValue!==null){
            if($reminderValue===''||$reminderValue==='default')$reminder=null;
            else{
                if(!in_array($reminderValue,array_map('strval',array_filter(array_keys(self::TOPIC_REMINDERS),'is_int')),true))throw new \InvalidArgumentException('Ungültiger Erinnerungszeitpunkt.');
                $reminder=(int)$reminderValue;
            }
        }
        if($advisor===null&&$reminder===null)$this->run('DELETE FROM topic_defaults WHERE topic_id=?',[$topic]);
        else $this->run('INSERT INTO topic_defaults(topic_id,advisor_id,reminder_minutes) VALUES(?,?,?) ON DUPLICATE KEY UPDATE advisor_id=VALUES(advisor_id),reminder_minutes=VALUES(reminder_minutes)',[$topic,$advisor,$reminder]);
    }
    /** Exact same type/topic duration rules for preview and atomic booking. */
    private function bookingTopic(int $type,?int $topic):array {
        $t=$this->type($type,true);
        $r=$topic===null?null:($this->one('SELECT t.name,t.duration_minutes,d.reminder_minutes FROM consultation_topics t LEFT JOIN topic_defaults d ON d.topic_id=t.id WHERE t.organization_id=? AND t.id=? AND t.active=1',[$this->org,$topic])??throw new \InvalidArgumentException('Beratungsthema nicht verfügbar.'));
        return ['name'=>$r['name']??null,'duration'=>CalendarRules::duration((int)($r['duration_minutes']??$t['duration_minutes'])),'reminder'=>isset($r['reminder_minutes'])?(int)$r['reminder_minutes']:null];
    }
    /** Imported slots can contain non-zero seconds. Preserve elapsed UTC
     * time across preview, transfer and calendar edits, including DST. */
    public static function slotSeconds(array $row):int {
        $seconds=self::fromUtc($row['ends_at'])->getTimestamp()-self::fromUtc($row['starts_at'])->getTimestamp();
        if($seconds<=0)throw new \InvalidArgumentException('Ungültige Termindauer.');
        return $seconds;
    }
    public static function durationLabel(int $seconds):string {
        $minutes=intdiv($seconds,60);$rest=$seconds%60;
        return $minutes.' Min.'.($rest?' '.$rest.' Sek.':'');
    }
    /** The edit controls only expose minutes. A reminder or advisor change
     * must preserve imported seconds and the original UTC offset on a DST fold. */
    private function slotEditStart(array $row,string $requested):\DateTimeImmutable {
        $original=self::fromUtc($row['starts_at'])->setTimezone(CalendarRules::timezone($this->organization()['timezone']));
        return $original->format('Y-m-d\TH:i')===$requested?$original:$this->local($requested);
    }
    /** Quarter-hour grid and optional typed start. Saving rechecks under the organization lock. */
    public function bookingAvailability(int $type,int $advisor,string $date,?int $topic=null,int $contact=0,int $slot=0,string $requestedTime=''):array {
        if($requestedTime!==''&&!preg_match('/^(?:[01][0-9]|2[0-3]):[0-5][0-9]$/D',$requestedTime))
            throw new \InvalidArgumentException('Ungültige Uhrzeit.');
        $this->requireModule('appointments');$this->requireModule('calendar');$this->requireModule('contacts');
        $this->advisorScope($advisor);
        if($slot){
            $row=$this->editableBooking($slot);
            $type=(int)$row['type_id'];$contact=(int)$row['contact_id'];
            $seconds=self::slotSeconds($row);$duration=intdiv($seconds,60);
        }else{
            if($contact<0||($contact&&!$this->bookingContacts($contact)))throw new \InvalidArgumentException('Aktiver Kontakt nicht verfügbar.');
            $detail=$this->bookingTopic($type,$topic);$duration=$detail['duration'];$seconds=$duration*60;
        }
        $day=$this->local($date.'T00:00');$next=$day->modify('+1 day');
        if($next->getTimestamp()<=time()||$day->getTimestamp()>time()+366*86400)throw new \InvalidArgumentException('Datum liegt außerhalb des Planungszeitraums.');
        $policy=new BookingPolicy($this);$buffer=$slot?$policy->minutes($slot):$policy->get($type)['buffer_minutes'];
        $original=$slot?self::fromUtc($row['starts_at'])->setTimezone($day->getTimezone()):null;
        $originalMinute=$original?->format('Y-m-d\TH:i');
        $starts=range(0,1425,15);
        if($requestedTime!==''){
            $minute=(int)substr($requestedTime,0,2)*60+(int)substr($requestedTime,3);
            if($minute%15!==0)$starts[]=$minute;
        }
        $enumerate=function()use($original,$originalMinute,$date,$seconds,$policy,$advisor,$buffer,$slot,$contact,$starts){
            $times=[];
            foreach($starts as $minute){
                $time=sprintf('%02d:%02d',intdiv($minute,60),$minute%60);
                try{$requested=$date.'T'.$time;$a=$requested===$originalMinute?$original:$this->local($requested);}catch(\InvalidArgumentException){continue;}
                if($a->getTimestamp()<=time()||$a->getTimestamp()>time()+366*86400)continue;
                $b=$a->setTimestamp($a->getTimestamp()+$seconds);
                if(!$policy->available($advisor,$a,$b,$buffer,$slot))continue;
                if($contact)try{$this->assertContactAvailable($contact,$a,$b,$slot);}catch(\InvalidArgumentException){continue;}
                $times[]=$time;
            }
            return $times;
        };
        $graph='Nicht zugeordnet – lokale Verfügbarkeit';
        if($this->enabled('integrations')&&$this->graph&&$this->graph->mapped($advisor)){
            $ids=$slot?$this->ownCalendarEvents($advisor,$slot):[];
            try{
                if($ids)$times=$this->graph->withPreviewView($advisor,$day,$next,$ids,$enumerate);
                else $this->graph->warm($advisor,$day,$next);
            }catch(\Throwable $failure){
                if($ids&&!($failure instanceof GraphConnectionError))throw $failure;
                return ['times'=>[],'duration'=>$duration,'duration_label'=>self::durationLabel($seconds),'buffer'=>$buffer,'graph'=>'Outlook derzeit nicht prüfbar','available'=>false];}
            $graph='Outlook-Belegung geprüft';
        }
        $times??=$enumerate();
        $result=[];
        if($requestedTime!==''){
            $result['requested_available']=in_array($requestedTime,$times,true);
            if((int)substr($requestedTime,3)%15!==0)$times=array_values(array_diff($times,[$requestedTime]));
        }
        return $result+['times'=>$times,'duration'=>$duration,'duration_label'=>self::durationLabel($seconds),'buffer'=>$buffer,'graph'=>$graph,'available'=>true];
    }
    /** Create the slot, booking, calendar identity and delivery jobs as one atomic operation. */
    public function planBooking(int $type,int $advisor,string $start,int $contact,string $email,string $name,?int $topic=null,?int $reminder=null):int {
        return $this->transaction(function()use($type,$advisor,$start,$contact,$email,$name,$topic,$reminder){
            $this->requireModule('appointments');$this->requireModule('calendar');$this->requireModule('contacts');
            $this->advisorScope($advisor);
            if($contact<0)throw new \InvalidArgumentException('Ungültiger Kontakt.');
            if($contact){
                $row=$this->bookingContacts($contact)[0]??throw new \InvalidArgumentException('Aktiver Kontakt nicht verfügbar.');
                $email=$row['email'];$name=$row['display_name'];
            }else{
                $email=ContactInput::email($email);$name=ContactInput::name($name);
                $old=$this->one('SELECT id FROM contacts WHERE organization_id=? AND email=?',[$this->org,$email]);
                if($old&&PrivacyRetention::placeholder($this,(int)$old['id']))throw new PortalDenied('Anonymisierte Historie ist schreibgeschützt.');
            }
            if($reminder!==null&&($reminder<0||$reminder>10080))throw new \InvalidArgumentException('Ungültiger Erinnerungszeitpunkt.');
            $detail=$this->bookingTopic($type,$topic);
            $slot=$this->insertSlot($type,$advisor,$this->local($start),$detail['duration']);
            return $this->bookLocked($type,$slot,$email,$name,false,0,['topic_id'=>$topic,'topic_name'=>$detail['name'],'reminder_minutes'=>$reminder??$detail['reminder']]);
        });
    }
    public function createSlot(int $type,int $advisor,string $start):int {
        $this->requireModule('appointments');$this->requireModule('calendar');return $this->transaction(function()use($type,$advisor,$start){$this->requireModule('appointments');$this->requireModule('calendar');return $this->insertSlot($type,$advisor,$this->local($start));});
    }
    public function series(int $type,int $advisor,string $start,string $until,int $weeks):int {
        $this->requireModule('appointments');$this->requireModule('calendar');
        return $this->transaction(function()use($type,$advisor,$start,$until,$weeks){
            $this->requireModule('appointments');$this->requireModule('calendar');$this->advisorScope($advisor);$this->type($type,true);
            $a=$this->local($start);$end=$this->local($until.'T23:59');
            if($weeks<1||$weeks>12||$end<$a||$end->getTimestamp()-$a->getTimestamp()>183*86400)throw new \InvalidArgumentException('Serie: höchstens sechs Monate und Intervall 1–12 Wochen.');
            $this->run('INSERT INTO session_series(organization_id,type_id,advisor_id,start_date,end_date,local_time,interval_weeks) VALUES(?,?,?,?,?,?,?)',[$this->org,$type,$advisor,$a->format('Y-m-d'),$end->format('Y-m-d'),$a->format('H:i'),$weeks]);
            $series=$this->id();$time=$a->format('H:i');
            for($d=$a;$d<=$end;$d=$d->modify('+'.$weeks.' weeks')){
                try{$slot=$this->insertSlot($type,$advisor,CalendarRules::local($d->format('Y-m-d'),$time,$a->getTimezone()->getName()));}
                catch(\InvalidArgumentException $problem){
                    throw new \InvalidArgumentException('Terminserie am '.$d->format('d.m.Y').' um '.$time.' Uhr: '.$problem->getMessage().' Keine Termine gespeichert.',0,$problem);
                }
                $this->run('INSERT INTO series_slots(series_id,slot_id) VALUES(?,?)',[$series,$slot]);
            }
            $this->audit('series.created','series',$series);return $series;
        });
    }
    private function recordRevision(array $old,int $advisor,string $start,string $end,string $kind):void {
        $this->run('INSERT INTO slot_revisions(slot_id,organization_id,actor_id,old_advisor_id,new_advisor_id,old_starts_at,old_ends_at,new_starts_at,new_ends_at,change_kind) VALUES(?,?,?,?,?,?,?,?,?,?)',[$old['id'],$this->org,$this->actor(),$old['advisor_id'],$advisor,$old['starts_at'],$old['ends_at'],$start,$end,$kind]);
    }
    private function cancelLocked(array $slot,string $reason):void {
        $id=(int)$slot['id'];$this->requireRole('administrator','advisor');if(!$this->role('administrator'))$this->advisorScope((int)$slot['advisor_id']);
        if($slot['status']==='cancelled'||self::fromUtc($slot['starts_at'])->getTimestamp()<=time())throw new \InvalidArgumentException('Nur zukünftige, aktive Termine stornierbar.');
        if($slot['status']==='open'&&$this->one('SELECT id FROM booking_requests WHERE organization_id=? AND slot_id=? AND verify_until>UTC_TIMESTAMP() LIMIT 1',[$this->org,$id]))
            throw new \InvalidArgumentException('Dieser Termin ist bis zur Buchungsbestätigung reserviert. Bitte prüfen Sie ihn nach Ablauf der Reservierung erneut.');
        if($slot['status']==='booked'){
            $b=$this->one('SELECT id FROM bookings WHERE slot_id=?',[$id])??throw new \RuntimeException('Buchung fehlt.');
            $this->run('INSERT INTO booking_cancellations(booking_id,organization_id,reason) VALUES(?,?,?)',[$b['id'],$this->org,$reason]);
            DeliveryQueue::cancelled($this,(int)$b['id']);
        }
        $this->run("UPDATE consultation_slots SET status='cancelled' WHERE id=?",[$id]);
        $this->recordRevision($slot,(int)$slot['advisor_id'],$slot['starts_at'],$slot['ends_at'],'cancelled');
        $this->audit('slot.cancelled','slot',$id);
    }
    /** Permanent removal is limited to unused, future, individual slots. Historical records are retained. */
    public function slotDeletionReason(int $id):?string {
        $this->requireModule('appointments');$this->requireRole('administrator','advisor');
        [$scope,$args]=$this->scope('sl.advisor_id');
        $r=$this->one("SELECT sl.starts_at,sl.status,EXISTS(SELECT 1 FROM bookings b WHERE b.slot_id=sl.id) booked,EXISTS(SELECT 1 FROM series_slots ss WHERE ss.slot_id=sl.id) in_series,EXISTS(SELECT 1 FROM slot_revisions sr WHERE sr.slot_id=sl.id) has_history,EXISTS(SELECT 1 FROM booking_requests br WHERE br.organization_id=sl.organization_id AND br.slot_id=sl.id) has_requests,EXISTS(SELECT 1 FROM booking_self_changes sc WHERE sc.organization_id=sl.organization_id AND (sc.old_slot_id=sl.id OR sc.new_slot_id=sl.id)) has_self_history FROM consultation_slots sl WHERE sl.organization_id=? AND sl.id=?".$scope,[$this->org,$id,...$args])??throw new \InvalidArgumentException('Termin nicht gefunden.');
        if($r['booked'])return 'Gebuchte Termine sind Teil der Buchungs- und Auswertungshistorie. Eine Absage bleibt möglich; personenbezogene Daten werden nach den Aufbewahrungsregeln anonymisiert.';
        if($r['has_requests'])return 'Zu diesem Zeitfenster sind Buchungsanfragen gespeichert. Bitte die vorgesehenen Aufbewahrungsregeln anwenden; eine manuelle Löschung würde die Anfragen entfernen.';
        if($r['has_self_history'])return 'Dieser Termin enthält Verweise aus der Umbuchungshistorie und bleibt deshalb erhalten.';
        if($r['in_series'])return 'Dieser Termin gehört zu einer Terminserie. Bitte den Termin stornieren oder die Serie verwalten.';
        if($r['has_history']||$r['status']!=='open'||strtotime($r['starts_at'].' UTC')<=time())return 'Vergangene, stornierte oder bereits geänderte Termine bleiben in der Verlaufshistorie erhalten.';
        return null;
    }
    /** Bind administrative commands to the exact slot and booking shown in the dialog. */
    public static function slotStatusSql(string $alias):string {
        if(!in_array($alias,['s','sl'],true))throw new \LogicException('Ungültiger Tabellenalias.');
        return "CASE WHEN {$alias}.status='open' AND EXISTS (SELECT 1 FROM booking_requests br WHERE br.organization_id={$alias}.organization_id AND br.slot_id={$alias}.id AND br.verify_until>UTC_TIMESTAMP()) THEN 'reserved' ELSE {$alias}.status END";
    }
    public static function slotRevision(array $row):string {
        $values=[];
        foreach(['organization_id','id','type_id','advisor_id','starts_at','ends_at','status','buffer','booking_id','contact_id','reminder_minutes','advisor_reminder','move_count'] as $key){
            $values[]=isset($row[$key])?(string)$row[$key]:null;
        }
        return hash('sha256',json_encode($values,JSON_THROW_ON_ERROR));
    }
    private function verifySlotRevision(int $slot,?string $expected):void {
        if($expected===null)return;
        $row=$this->one('SELECT s.*,COALESCE(bf.minutes,0) buffer,b.id booking_id,b.contact_id,bd.reminder_minutes,bd.advisor_reminder,
            (SELECT COUNT(*) FROM slot_revisions sr WHERE sr.slot_id=s.id AND sr.organization_id=s.organization_id) move_count
            FROM consultation_slots s LEFT JOIN slot_buffers bf ON bf.slot_id=s.id LEFT JOIN bookings b ON b.slot_id=s.id
            LEFT JOIN booking_details bd ON bd.booking_id=b.id WHERE s.organization_id=? AND s.id=? FOR UPDATE',[$this->org,$slot]);
        if(!$row||!hash_equals(self::slotRevision($row),$expected))
            throw new \InvalidArgumentException('Der Beratungstermin wurde inzwischen geändert. Bitte schließen Sie den Dialog und öffnen Sie den aktuellen Termin erneut.');
    }
    public function deleteSlot(int $id,?string $expected=null):void {
        $this->transaction(function()use($id,$expected){
            $this->verifySlotRevision($id,$expected);
            $reason=$this->slotDeletionReason($id);
            if($reason!==null)throw new \InvalidArgumentException($reason);
            $this->run('DELETE FROM slot_buffers WHERE slot_id=?',[$id]);
            $this->run('DELETE FROM consultation_slots WHERE organization_id=? AND id=?',[$this->org,$id]);
            $this->audit('slot.deleted','slot',$id);
        });
    }
    public function cancelSlot(int $id,string $reason,?string $expected=null):void {
        $this->requireModule('appointments');
        $this->transaction(function()use($id,$reason,$expected){
            $this->verifySlotRevision($id,$expected);
            $this->requireModule('appointments');
            $slot=$this->one('SELECT * FROM consultation_slots WHERE organization_id=? AND id=?',[$this->org,$id])??throw new \InvalidArgumentException('Termin fehlt.');
            $this->cancelLocked($slot,self::text($reason,190));
        });
    }
    /** Render counts and confirmation from one snapshot. A later booking,
     * transfer, move or pending verification changes the confirmation. */
    private function futureSeriesSlots(int $id):array {
        [$scope,$args]=$this->scope('parent.advisor_id');
        if(!$this->role('administrator'))$scope.=' AND s.advisor_id=parent.advisor_id';
        return $this->rows("SELECT s.*,b.id booking_id,b.contact_id,COALESCE(bf.minutes,0) buffer,bd.reminder_minutes,bd.advisor_reminder,
            (SELECT MAX(br.id) FROM booking_requests br WHERE br.organization_id=s.organization_id AND br.slot_id=s.id AND br.verify_until>UTC_TIMESTAMP()) hold_id,
            (SELECT COUNT(*) FROM slot_revisions sr WHERE sr.organization_id=s.organization_id AND sr.slot_id=s.id) move_count
            FROM series_slots x JOIN consultation_slots s ON s.id=x.slot_id AND s.organization_id=?
            JOIN session_series parent ON parent.id=x.series_id AND parent.organization_id=s.organization_id
            LEFT JOIN bookings b ON b.slot_id=s.id
            LEFT JOIN booking_details bd ON bd.booking_id=b.id
            LEFT JOIN slot_buffers bf ON bf.slot_id=s.id
            WHERE x.series_id=? AND s.starts_at>UTC_TIMESTAMP() AND s.status<>'cancelled'".$scope." ORDER BY s.id",[$this->org,$id,...$args]);
    }
    private static function seriesStamp(int $id,array $rows):string {
        return hash('sha256',json_encode([$id,array_map(static fn($row)=>[self::slotRevision($row),$row['hold_id']],$rows)],JSON_THROW_ON_ERROR));
    }
    public function seriesSummary(int $id):array {
        $this->requireModule('appointments');$this->requireModule('calendar');$this->requireRole('administrator','advisor');
        $rows=$this->futureSeriesSlots($id);
        $booked=count(array_filter($rows,static fn($r)=>$r['status']==='booked'));
        $held=count(array_filter($rows,static fn($r)=>$r['status']==='open'&&$r['hold_id']!==null));
        return [count($rows)-$booked-$held,$booked,self::seriesStamp($id,$rows),$held];
    }
    public function cancelSeries(int $id,string $reason,bool $includeBooked=false,?string $expected=null):int {
        $this->requireModule('appointments');$this->requireModule('calendar');$reason=self::text($reason,190);
        return $this->transaction(function()use($id,$reason,$includeBooked,$expected){
            $this->requireModule('appointments');$this->requireModule('calendar');
            $series=$this->one('SELECT * FROM session_series WHERE id=? AND organization_id=?',[$id,$this->org])??throw new \InvalidArgumentException('Serie fehlt.');
            if(!$this->role('administrator'))$this->advisorScope((int)$series['advisor_id']);
            // Unversioned callers request the entire series. Never silently
            // narrow that request to a subset after a transfer.
            if($expected===null&&!$this->role('administrator')&&$this->one("SELECT sl.id FROM series_slots ss JOIN consultation_slots sl ON sl.id=ss.slot_id WHERE ss.series_id=? AND sl.organization_id=? AND sl.advisor_id<>? AND sl.starts_at>UTC_TIMESTAMP() AND sl.status<>'cancelled' LIMIT 1",[$id,$this->org,$this->actor()]))
                throw new PortalDenied('Die Serie enthält übertragene Termine. Bitte prüfen Sie Ihre eigenen Termine in der aktuellen Übersicht.');
            $rows=$this->futureSeriesSlots($id);
            if($expected!==null&&!hash_equals(self::seriesStamp($id,$rows),$expected))
                throw new \InvalidArgumentException('Die Terminserie wurde inzwischen geändert. Bitte prüfen Sie die aktuellen Buchungen vor der Stornierung.');
            $rows=array_filter($rows,static fn($row)=>$row['status']!=='open'||$row['hold_id']===null);
            if($expected!==null&&!$rows)throw new \InvalidArgumentException('Keine stornierbaren Termine. Laufende Buchungsbestätigungen bleiben reserviert.');
            if($expected!==null&&!$includeBooked&&$rows&&!in_array('open',array_column($rows,'status'),true))
                throw new \InvalidArgumentException('Keine freien Termine vorhanden. Die gebuchten Termine bleiben bestehen.');
            $n=0;
            foreach($rows as $slot){
                if(!$includeBooked&&$slot['status']==='booked')continue;
                $this->cancelLocked($slot,$reason);$n++;
            }
            if($n)$this->audit('series.cancelled_future','series',$id);
            return $n;
        });
    }
    // Shared, tenant-scoped sources for confirmed participant conflicts. Pending
    // holds and waiting-list positions do not commit a participant's calendar.
    public const CONTACT_BOOKING_SQL="SELECT 1 FROM bookings busy
        JOIN consultation_slots x ON x.id=busy.slot_id WHERE x.status='booked'";
    public const CONTACT_GROUP_SQL="SELECT 1 FROM group_registrations enrolled
        JOIN open_session_occurrences occ ON occ.id=enrolled.occurrence_id
        JOIN open_session_plans cgplan ON cgplan.id=occ.plan_id
        WHERE enrolled.status='confirmed' AND occ.cancelled=0 AND cgplan.status='planned'";

    /** Call under the organization lock on writes. A move excludes its own
     * source record only, never a numerically equal ID from the other module. */
    public function assertContactAvailable(int $contact,\DateTimeImmutable $start,\DateTimeImmutable $end,int $except=0,int $exceptGroup=0):void {
        if($this->one(self::CONTACT_BOOKING_SQL." AND x.organization_id=? AND busy.contact_id=? AND x.id<>? AND x.starts_at<? AND x.ends_at>? LIMIT 1",[$this->org,$contact,$except,self::utc($end),self::utc($start)]))throw new \InvalidArgumentException('Der Kontakt hat bereits einen zeitgleichen Beratungstermin.');
        if($this->one(self::CONTACT_GROUP_SQL." AND cgplan.organization_id=? AND enrolled.contact_id=? AND enrolled.id<>? AND occ.starts_at<? AND occ.ends_at>? LIMIT 1",[$this->org,$contact,$exceptGroup,self::utc($end),self::utc($start)]))throw new \InvalidArgumentException('Der Kontakt ist bereits für eine zeitgleiche Sprechstunde angemeldet.');
    }
    private function moveLocked(array $r,int $target,\DateTimeImmutable $start,\DateTimeImmutable $end,string $kind,bool $reminderChanged=false):void {
        $this->advisor($target);
        if($r['status']==='open'&&$this->one('SELECT id FROM booking_requests WHERE organization_id=? AND slot_id=? AND verify_until>UTC_TIMESTAMP() LIMIT 1',[$this->org,$r['id']]))
            throw new \InvalidArgumentException('Dieser Termin ist bis zur Bestätigung vorübergehend reserviert. Bitte warten Sie mit Änderungen bis zum Ablauf der Reservierung.');
        $policy=new BookingPolicy($this);$buffer=$policy->minutes((int)$r['id']);
        if($start->getTimestamp()<=time()||$start->getTimestamp()>time()+366*86400||!$policy->available($target,$start,$end,$buffer,(int)$r['id']))throw new \InvalidArgumentException('Vertretung oder Zeit inklusive Terminpuffer nicht verfügbar.');
        if($r['status']==='booked'){
            $b=$this->one('SELECT contact_id FROM bookings WHERE slot_id=?',[$r['id']])??throw new \RuntimeException('Buchung fehlt.');
            $this->assertContactAvailable((int)$b['contact_id'],$start,$end,(int)$r['id']);
        }
        $this->run('UPDATE consultation_slots SET advisor_id=?,starts_at=?,ends_at=? WHERE id=?',[$target,self::utc($start),self::utc($end),$r['id']]);
        $this->recordRevision($r,$target,self::utc($start),self::utc($end),$kind);
        if($r['status']==='booked'){
            $b=$this->one('SELECT id FROM bookings WHERE slot_id=?',[$r['id']])??throw new \RuntimeException('Buchung fehlt.');
            BookingGraphSync::moved($this,(int)$b['id']);
            DeliveryQueue::changed($this,(int)$b['id'],self::utc($start),$reminderChanged);
        }
        $this->audit('slot.'.$kind,'slot',(int)$r['id']);
    }
    /** A booked future record is editable only by its assigned advisor or an administrator. */
    private function editableBooking(int $id,bool $lock=false):array {
        $this->requireModule('appointments');$this->requireModule('calendar');$this->requireModule('contacts');
        $this->requireRole('administrator','advisor');
        $r=$this->one("SELECT sl.*,b.id booking_id,b.contact_id,bd.reminder_minutes,bd.advisor_reminder FROM consultation_slots sl JOIN bookings b ON b.slot_id=sl.id LEFT JOIN booking_details bd ON bd.booking_id=b.id WHERE sl.organization_id=? AND sl.id=? AND sl.status='booked' AND sl.starts_at>UTC_TIMESTAMP()".($lock?' FOR UPDATE':''),[$this->org,$id])??throw new \InvalidArgumentException('Aktiver zukünftiger Beratungstermin nicht verfügbar.');
        if(!$this->role('administrator'))$this->advisorScope((int)$r['advisor_id']);
        if(PrivacyRetention::placeholder($this,(int)$r['contact_id']))throw new PortalDenied('Anonymisierte Historie ist schreibgeschützt.');
        return $r;
    }
    /** Save date, time, advisor and reminder in one transaction. Contact/topic binding remains historical. */
    public function updateBooking(int $id,int $advisor,string $newStart,?int $reminder,?string $expected=null):void {
        if($reminder!==null&&($reminder<0||$reminder>10080))throw new \InvalidArgumentException('Ungültiger Erinnerungszeitpunkt.');
        $this->transaction(function()use($id,$advisor,$newStart,$reminder,$expected){
            $this->verifySlotRevision($id,$expected);
            $r=$this->editableBooking($id,true);
            $this->advisorScope($advisor);
            $start=$this->slotEditStart($r,$newStart);$seconds=self::slotSeconds($r);
            $moved=self::utc($start)!==$r['starts_at']||$advisor!==(int)$r['advisor_id'];
            $old=$r['reminder_minutes']===null?null:(int)$r['reminder_minutes'];
            if($old!==$reminder){
                // Older bookings may have no detail row; preserve the type's historical name fallback.
                $this->run('INSERT INTO booking_details(booking_id,reminder_minutes,advisor_reminder) VALUES(?,?,1) ON DUPLICATE KEY UPDATE reminder_minutes=VALUES(reminder_minutes),advisor_reminder=1',[$r['booking_id'],$reminder]);
                $this->audit('booking.reminder_changed','booking',(int)$r['booking_id']);
            }
            if($moved)$this->moveLocked($r,$advisor,$start,$start->setTimestamp($start->getTimestamp()+$seconds),$advisor!==(int)$r['advisor_id']?'transferred':'rescheduled',$old!==$reminder);
            elseif($old!==$reminder)DeliveryQueue::scheduleReminders($this,(int)$r['booking_id'],(new BookingPolicy($this))->get((int)$r['type_id']),$start->getTimestamp(),['reminder_minutes'=>$reminder,'advisor_reminder'=>1],explicitChange:true);
        });
    }
    public function transfer(int $slot,int $target,?string $expected=null):void {
        $this->requireRole('administrator');$this->requireModule('appointments');$this->requireModule('calendar');
        $this->transaction(function()use($slot,$target,$expected){
            $this->verifySlotRevision($slot,$expected);
            $this->requireModule('appointments');$this->requireModule('calendar');
            $r=$this->one("SELECT * FROM consultation_slots WHERE organization_id=? AND id=? AND status<>'cancelled' AND starts_at>UTC_TIMESTAMP() FOR UPDATE",[$this->org,$slot])??throw new \InvalidArgumentException('Termin nicht verfügbar.');
            if((int)$r['advisor_id']===$target)throw new \InvalidArgumentException('Bereits diesem Berater zugeordnet.');
            $this->moveLocked($r,$target,self::fromUtc($r['starts_at']),self::fromUtc($r['ends_at']),'transferred');
        });
    }
    public function reschedule(int $id,string $newStart,?string $expected=null):void {
        $this->requireModule('appointments');$this->requireModule('calendar');
        $this->transaction(function()use($id,$newStart,$expected){
            $this->verifySlotRevision($id,$expected);
            $this->requireModule('appointments');$this->requireModule('calendar');
            $r=$this->one("SELECT * FROM consultation_slots WHERE organization_id=? AND id=? AND status<>'cancelled' AND starts_at>UTC_TIMESTAMP() FOR UPDATE",[$this->org,$id])??throw new \InvalidArgumentException('Termin nicht verfügbar.');
            $advisor=(int)$r['advisor_id'];$this->advisorScope($advisor);
            $start=$this->slotEditStart($r,$newStart);$seconds=self::slotSeconds($r);
            if(self::utc($start)===$r['starts_at'])throw new \InvalidArgumentException('Termin unverändert.');
            $this->moveLocked($r,$advisor,$start,$start->setTimestamp($start->getTimestamp()+$seconds),'rescheduled');
        });
    }
    /** Generate a day's contiguous time windows; overlaps either fail atomically or are explicitly skipped. */
    public function generateDay(int $type,int $advisor,string $date,string $from,string $to,bool $skip=false):int {
        $this->requireModule('appointments');$this->requireModule('calendar');$this->advisorScope($advisor);
        return $this->transaction(function()use($type,$advisor,$date,$from,$to,$skip){
            $this->requireModule('appointments');$this->requireModule('calendar');$this->advisorScope($advisor);
            $a=$this->local($date.'T'.$from);$b=$this->local($date.'T'.$to);
            if($a>=$b||$a->getTimestamp()<=time()||$a->getTimestamp()>time()+366*86400)throw new \InvalidArgumentException('Ungültiger Zeitraum.');
            $minutes=(int)$this->type($type,true)['duration_minutes'];$policy=new BookingPolicy($this);$buffer=$policy->get($type)['buffer_minutes'];$n=0;
            if($b->getTimestamp()-$a->getTimestamp()>86400)throw new \InvalidArgumentException('Raster umfasst maximal einen Kalendertag.');
            for($start=$a;$start<$b;$start=$next){
                $end=$start->add(new \DateInterval('PT'.$minutes.'M'));$next=BookingPolicy::bufferedEnd($end,$buffer);if($next>$b)break;
                $conflict=!$policy->available($advisor,$start,$end,$buffer);
                if($conflict&&$skip)continue;
                if($conflict)throw new \InvalidArgumentException('Konflikt im Terminraster am '.$start->format('d.m.Y H:i').' Uhr. Keine Termine gespeichert.');
                $this->insertSlot($type,$advisor,$start);$n++;
            }
            if(!$n)throw new \InvalidArgumentException('Keine freien Zeitfenster im gewählten Raster.');
            $this->audit('slots.generated','type',$type);return $n;
        });
    }
    /** Explicit dated holiday data, never claim regional holiday inference. */
    public function importHolidays(string $text):int {
        $this->requireRole('administrator');$this->requireModule('calendar');
        return $this->transaction(function()use($text){
        $this->requireModule('calendar');
        $rows=[];foreach(preg_split('/\R/u',self::text($text,15000))?:[] as $line){
            if(trim($line)==='')continue;
            $p=explode(';',$line,2);if(count($p)!==2)throw new \InvalidArgumentException('Format: JJJJ-MM-TT;Bezeichnung');
            $date=trim($p[0]);$label=self::text($p[1],190);
            if(isset($rows[$date]))throw new \InvalidArgumentException('Doppeltes Datum in der Importliste.');
            $a=$this->local($date.'T00:00');$b=$this->local($a->modify('+1 day')->format('Y-m-d').'T00:00');
            $rows[$date]=[$a,$b,$label];
        }
        if(!$rows||count($rows)>100)throw new \InvalidArgumentException('1–100 Feiertage pro Import.');
            $n=0;foreach($rows as [$a,$b,$label]){
                $from=self::utc($a);$to=self::utc($b);
                $old=$this->one("SELECT id,label FROM calendar_blocks WHERE organization_id=? AND advisor_id IS NULL AND kind='holiday' AND starts_at=? AND ends_at=?",[$this->org,$from,$to]);
                if($old){if($old['label']===$label)continue;throw new \InvalidArgumentException('Feiertag bereits mit anderer Bezeichnung vorhanden.');}
                if($this->calendarPolicy()['holiday'])$this->assertCalendarBlockFree(null,$a,$b);
                $this->run("INSERT INTO calendar_blocks(organization_id,advisor_id,starts_at,ends_at,kind,label) VALUES(?,NULL,?,?,'holiday',?)",[$this->org,$from,$to,$label]);
                $this->audit('holiday.imported','calendar_block',$this->id());$n++;
            }return $n;
        });
    }
    public function publicSlots(int $type,int $contact=0,int $replacing=0):array {
        // Only a verified personal management view supplies a contact and
        // the booking being replaced. Apply before paging to avoid hiding later openings.
        $free=$contact>0?" AND NOT EXISTS(".self::CONTACT_BOOKING_SQL." AND x.organization_id=s.organization_id AND busy.contact_id=? AND x.id<>? AND x.starts_at<s.ends_at AND x.ends_at>s.starts_at)
            AND NOT EXISTS(".self::CONTACT_GROUP_SQL." AND cgplan.organization_id=s.organization_id AND enrolled.contact_id=? AND occ.starts_at<s.ends_at AND occ.ends_at>s.starts_at)":"";
        $personal=$contact>0?[$contact,$replacing,$contact]:[];
        $this->publicSection($type,'bookings');$this->requireModule('appointments');$this->requireModule('calendar');$this->requireModule('contacts');
        $policy=new BookingPolicy($this);$p=$policy->get($type);$stamp=time();
        $result=[];$cursorTime=gmdate('Y-m-d H:i:s',max($stamp+1,$stamp+$p['lead_hours']*3600));$cursorId=0;
        $horizon=gmdate('Y-m-d H:i:s',$stamp+$p['horizon_days']*86400);
        $graphEnabled=$this->graph&&$this->enabled('integrations');$warmed=[];$failed=[];
        $now=new \DateTimeImmutable('@'.$stamp);$graphLimit=$now->modify('+30 days');
        // Keyset paging: an externally busy first batch must not hide a later free appointment.
        do{
            $list=$this->rows("SELECT s.id,s.advisor_id,s.starts_at,s.ends_at,COALESCE(bf.minutes,0) buffer,COALESCE(p.public_name,'Beratungsteam') AS advisor FROM consultation_slots s LEFT JOIN slot_buffers bf ON bf.slot_id=s.id JOIN users u ON u.id=s.advisor_id AND u.organization_id=s.organization_id AND u.active=1 JOIN user_roles ur ON ur.user_id=u.id JOIN roles r ON r.id=ur.role_id AND r.code='advisor' LEFT JOIN advisor_profiles p ON p.user_id=u.id AND p.published=1 WHERE s.organization_id=? AND s.type_id=? AND s.status='open' AND NOT EXISTS(SELECT 1 FROM booking_requests br WHERE br.organization_id=s.organization_id AND br.slot_id=s.id AND br.verify_until>UTC_TIMESTAMP())".$free." AND (s.starts_at>? OR (s.starts_at=? AND s.id>?)) AND DATE_ADD(s.ends_at,INTERVAL COALESCE(bf.minutes,0) MINUTE)<=? ORDER BY s.starts_at,s.id LIMIT 200",[$this->org,$type,...$personal,$cursorTime,$cursorTime,$cursorId,$horizon]);
            foreach($list as $row){
                $cursorTime=$row['starts_at'];$cursorId=(int)$row['id'];$advisor=(int)$row['advisor_id'];
                $start=self::fromUtc($row['starts_at']);$end=self::fromUtc($row['ends_at']);$buffer=(int)$row['buffer'];
                if($graphEnabled&&$this->graph->mapped($advisor)){
                    if(isset($failed[$advisor])||BookingPolicy::bufferedEnd($end,$buffer)>$graphLimit)continue;
                    if(!isset($warmed[$advisor])){
                        $warmed[$advisor]=true;
                        try{$this->graph->warm($advisor,$now,$graphLimit);}catch(\Throwable){$failed[$advisor]=true;continue;}
                    }
                }
                if($policy->available($advisor,$start,$end,$buffer,$cursorId))$result[]=$row;
                if(count($result)===200)return $result;
            }
        }while(count($list)===200);
        return $result;
    }
    public function bookingSlotLocked(int $type,int $slot,bool $public=true,int $request=0):array {
        if(!$this->db->inTransaction())throw new \LogicException('Booking transaction required');
            $this->requireModule('appointments');$this->requireModule('calendar');$this->requireModule('contacts');
            if($public)$this->publicSection($type,'bookings');else $this->requireRole('administrator','advisor');
            $this->type($type,true);
            if($this->one('SELECT id FROM booking_requests WHERE organization_id=? AND slot_id=? AND verify_until>UTC_TIMESTAMP() AND id<>? LIMIT 1',[$this->org,$slot,$request]))throw new \InvalidArgumentException('Termin ist vorübergehend reserviert.');
            $s=$this->one("SELECT * FROM consultation_slots WHERE organization_id=? AND type_id=? AND id=? AND status='open' AND starts_at>UTC_TIMESTAMP() FOR UPDATE",[$this->org,$type,$slot])??throw new \InvalidArgumentException('Termin nicht mehr verfügbar.');
            $this->advisor((int)$s['advisor_id']);if(!$public)$this->advisorScope((int)$s['advisor_id']);
            $policy=new BookingPolicy($this);$p=$policy->get($type);$buffer=$policy->minutes($slot);$start=self::fromUtc($s['starts_at']);$end=self::fromUtc($s['ends_at']);
            if($public){
                $mapped=$this->graph&&$this->enabled('integrations')&&$this->graph->mapped((int)$s['advisor_id']);
                if(!BookingPolicy::allowed($p,$start->getTimestamp(),BookingPolicy::bufferedEnd($end,$buffer)->getTimestamp(),time(),$mapped))throw new \InvalidArgumentException('Termin liegt außerhalb des Buchungszeitraums.');
            }
            if(!$policy->available((int)$s['advisor_id'],$start,$end,$buffer,$slot))throw new \InvalidArgumentException('Termin nicht mehr verfügbar.');
        return [$s,$p,$start,$end];
    }
    public function book(int $type,int $slot,string $email,string $name,bool $public=true,?string $expected=null):int {
        return $this->transaction(function()use($type,$slot,$email,$name,$public,$expected){
            $this->verifySlotRevision($slot,$expected);
            return $this->bookLocked($type,$slot,$email,$name,$public);
        });
    }
    public function bookLocked(int $type,int $slot,string $email,string $name,bool $public=true,int $request=0,?array $details=null):int {
        [$s,$p,$start,$end]=$this->bookingSlotLocked($type,$slot,$public,$request);
            $contact=ContactLifecycle::findOrReactivate($this,$email,$name,'','booking',(int)$s['advisor_id']);
            $this->assertContactAvailable($contact,$start,$end,$slot);
            $this->run('INSERT INTO bookings(slot_id,contact_id) VALUES(?,?)',[$slot,$contact]);$id=$this->id();
            $this->run('INSERT INTO booking_details(booking_id,topic_id,topic_name,reminder_minutes,advisor_reminder) VALUES(?,?,?,?,1)',[$id,$details['topic_id']??null,$details['topic_name']??null,$details['reminder_minutes']??null]);
            $this->run("UPDATE consultation_slots SET status='booked' WHERE id=?",[$slot]);
            DeliveryQueue::identity($this,$id);
            if($this->enabled('reminders')){
                DeliveryQueue::enqueue($this,$id,'confirmation',gmdate('Y-m-d H:i:s'));
                DeliveryQueue::scheduleReminders($this,$id,$p,$start->getTimestamp(),($details??[])+['advisor_reminder'=>1]);
            }
            $this->audit('booking.created','booking',$id);return $id;
    }
    public static function noticeRevision(int $page,int $type,string $section,string $url):string {
        return hash('sha256',implode('|',[$page,$type,$section,self::legalUrl($url)]));
    }
    // Resolve the currently published notice under the organization lock, before creating contacts.
    public function checkPublicNotice(int $type,string $section,?string $expected):void {
        $d=$this->publicSection($type,$section);
        if($section==='questions'){
            // Use the published snapshot, or the current organization design for
            // an inheriting page. Personal layout overrides exclude these controls.
            $design=isset($d['design'])?ThemeDesign::validated($d['design']):ThemeDesign::fromSettings(Organization::settings($this->db,$this->org));
            if(!ThemeDesign::questionFormVisible($design))
                throw new \InvalidArgumentException('Das Frageformular ist nicht mehr verfügbar. Bitte laden Sie die Seite neu.');
        }
        if($expected!==null&&!hash_equals(self::noticeRevision((int)$this->publicPageId,$type,$section,$d['privacy']),$expected))
            throw new \InvalidArgumentException('Die Datenschutzhinweise haben sich geändert. Bitte laden Sie die Seite neu und prüfen Sie die Hinweise erneut.');
    }
    public function intake(int $type,string $email,string $name,string $subject,string $body,?int $topic=null,string $company='',string $first='',string $last='',?string $notice=null):int {
        return $this->transaction(function()use($type,$email,$name,$subject,$body,$topic,$company,$first,$last,$notice){
            $this->requireModule('questions');$this->checkPublicNotice($type,'questions',$notice);
            if($topic!==null&&!$this->one('SELECT c.id FROM consultation_topics c JOIN type_topics x ON x.topic_id=c.id WHERE c.organization_id=? AND c.active=1 AND x.type_id=? AND c.id=?',[$this->org,$type,$topic]))throw new \InvalidArgumentException('Beratungsthema nicht verfügbar.');
            $contact=ContactLifecycle::findOrReactivate($this,$email,$name,$company,'question',null,$first,$last);
            $id=Questions::create($this->db,$this->org,$contact,$type,ContactInput::subject($subject),ContactInput::body($body));if($topic!==null)$this->run('INSERT INTO question_topics(question_id,topic_id) VALUES(?,?)',[$id,$topic]);$this->audit('question.created','question',$id);return $id;
        });
    }
    public function question(int $id,string $status,?int $advisor,?int $type=null,?int $occurrence=null):void {
        $this->requireModule('questions');$this->requireRole('administrator','advisor');
        $this->transaction(function()use($id,$status,$advisor,$type,$occurrence){
            $this->requireModule('questions');
            $q=$this->one('SELECT q.status,q.contact_id,q.type_id,a.advisor_id,qo.occurrence_id,qt.topic_id FROM questions q LEFT JOIN question_assignments a ON a.question_id=q.id LEFT JOIN question_occurrences qo ON qo.question_id=q.id LEFT JOIN question_topics qt ON qt.question_id=q.id WHERE q.organization_id=? AND q.id=?',[$this->org,$id])??throw new \InvalidArgumentException('Frage fehlt.');
            if(PrivacyRetention::placeholder($this,(int)$q['contact_id']))throw new PortalDenied('Anonymisierte Historie ist schreibgeschützt.');
            if(!$this->role('administrator')&&((int)$q['advisor_id']!==$this->actor()||$advisor!==null))throw new PortalDenied('Nur zugewiesene Fragen.');
            $nextType=$type??(int)$q['type_id'];
            $nextOccurrence=$occurrence??(int)$q['occurrence_id'];
            if($nextType!==(int)$q['type_id']){
                $this->type($nextType,true);
                if($q['topic_id']&&!$this->one('SELECT topic_id FROM type_topics WHERE type_id=? AND topic_id=?',[$nextType,$q['topic_id']]))throw new \InvalidArgumentException('Das zugeordnete Beratungsthema gehört nicht zum ausgewählten Sprechstundentyp.');
            }
            if($nextOccurrence){
                $linked=$this->one('SELECT p.type_id,p.advisor_id,p.status,o.cancelled FROM open_session_occurrences o JOIN open_session_plans p ON p.id=o.plan_id WHERE p.organization_id=? AND o.id=?',[$this->org,$nextOccurrence]);
                if(!$linked||(int)$linked['type_id']!==$nextType)throw new \InvalidArgumentException('Der Termin gehört nicht zum ausgewählten Sprechstundentyp.');
                if($nextOccurrence!==(int)$q['occurrence_id']){
                    if($linked['status']!=='planned'||$linked['cancelled'])throw new \InvalidArgumentException('Nur geplante, nicht abgesagte Termine können neu zugeordnet werden.');
                    if(!$this->role('administrator')&&(int)$linked['advisor_id']!==$this->actor())throw new PortalDenied('Nur eigene Sprechstunden zuordnen.');
                }
            }
            if($nextType!==(int)$q['type_id'])$this->run('UPDATE questions SET type_id=? WHERE id=? AND organization_id=?',[$nextType,$id,$this->org]);
            if($nextOccurrence!==(int)$q['occurrence_id']){
                if($nextOccurrence)$this->run('INSERT INTO question_occurrences(question_id,occurrence_id) VALUES(?,?) ON DUPLICATE KEY UPDATE occurrence_id=VALUES(occurrence_id),linked_at=UTC_TIMESTAMP()',[$id,$nextOccurrence]);
                else $this->run('DELETE FROM question_occurrences WHERE question_id=?',[$id]);
            }
            if($status!=='closed'&&$this->one('SELECT contact_id FROM contact_archives WHERE contact_id=?',[$q['contact_id']]))throw new \InvalidArgumentException('Kontakt zuerst reaktivieren.');
            if($status!=='closed'&&$advisor===null&&!empty($q['advisor_id']))$this->advisor((int)$q['advisor_id']);
            if($advisor!==null){$this->advisor($advisor);$this->run('INSERT INTO question_assignments(question_id,advisor_id) VALUES(?,?) ON DUPLICATE KEY UPDATE advisor_id=VALUES(advisor_id)',[$id,$advisor]);}
            if($q['status']!==$status&&!QuestionStatus::change($this->db,$this->org,$id,$q['status'],$status))throw new \InvalidArgumentException('Statuskonflikt.');
            if(!in_array($status,['open','closed','in_progress'],true))throw new \InvalidArgumentException('Ungültiger Status.');
            $this->audit('question.updated','question',$id);
        });
    }
    public function processJobs():int {return (new DeliveryQueue($this))->process();}
}
final class PortalDenied extends \RuntimeException {}
