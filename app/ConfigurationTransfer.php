<?php
declare(strict_types=1);
namespace SprechstundenManager;
require_once __DIR__.'/PortalStore.php';
require_once __DIR__.'/PortalView.php';
require_once __DIR__.'/ThemeDesigner.php';
require_once __DIR__.'/MailTemplates.php';
use SprechstundenManager\PortalView as V;
/** Portable configuration only. No raw database export, users, visitors, private credentials, images or jobs. */
final class ConfigurationTransfer {
    const FORMAT='sprechstunden-manager/configuration/v9';
    const V8='sprechstunden-manager/configuration/v8';
    const V7='sprechstunden-manager/configuration/v7';
    const V6='sprechstunden-manager/configuration/v6';
    const V5='sprechstunden-manager/configuration/v5';
    const V4='sprechstunden-manager/configuration/v4';
    const V3='sprechstunden-manager/configuration/v3';
    const V2='sprechstunden-manager/configuration/v2';
    const LEGACY='sprechstunden-manager/configuration/v1';
    const MAX_BYTES=1048576;
    private const COMPANY=['company_street','company_house_number','company_postal_code','company_city','company_country','company_region','company_phone','company_email','company_website','company_imprint','company_privacy'];
    private const BRANDING=['brand_name','primary_color','secondary_color','theme','density'];
    public function __construct(private PortalStore $s){}
    private function guard():void{$this->s->requireRole('administrator');}
    private static function fields(array $value,array $keys):void {
        if(array_diff(array_keys($value),$keys)||array_diff($keys,array_keys($value)))throw new \InvalidArgumentException('Unbekanntes oder fehlendes Konfigurationsfeld.');
    }
    private static function text(mixed $v):string{if(!is_string($v)||!mb_check_encoding($v,'UTF-8'))throw new \InvalidArgumentException('Ungültiger Konfigurationstext.');return $v;}
    private static function boolean(mixed $v):bool{if(!is_bool($v))throw new \InvalidArgumentException('Ungültiger Konfigurationsstatus.');return $v;}
    private static function sequence(mixed $v,int $max):array{if(!is_array($v)||!array_is_list($v)||count($v)>$max)throw new \InvalidArgumentException('Ungültige oder zu umfangreiche Konfigurationsliste.');return $v;}
    private static function object(mixed $v):array {if(!is_array($v)||array_is_list($v))throw new \InvalidArgumentException('Ungültiges Konfigurationsobjekt.');return $v;}
    private static function landing(mixed $v,bool $legacy=false):?array {
        if($v===null)return null;$d=self::object($v);$hasDesign=array_key_exists('design',$d);self::fields($d,['title','intro','privacy','imprint','sections',...array_keys(array_intersect_key($d,array_flip(['lead','claim','internal_name',...array_keys(LandingReference::FIELDS)]))),...(!$legacy&&$hasDesign?['design']:[])]);
        $out=['title'=>PortalStore::text(self::text($d['title']),190),'intro'=>PortalStore::text(self::text($d['intro']),5000,false),'privacy'=>$d['privacy']===''?'':PortalStore::legalUrl(self::text($d['privacy'])),'imprint'=>$d['imprint']===''?'':PortalStore::legalUrl(self::text($d['imprint'])),'sections'=>LandingSections::normalize(self::sequence($d['sections'],count(LandingSections::LABELS)))];
        foreach(['lead','claim'] as $field)if(array_key_exists($field,$d))$out[$field]=PortalStore::text(self::text($d[$field]),300,false);
        if(array_key_exists('internal_name',$d))$out['internal_name']=PortalStore::text(self::text($d['internal_name']),190);
        $out+=LandingReference::clean($d);if($hasDesign)$out['design']=ThemeDesign::validated($d['design']);return $out;
    }
    private static function branding(mixed $v):array {
        if(!is_array($v))throw new \InvalidArgumentException('Ungültige Erscheinungsbild-Konfiguration.');self::fields($v,self::BRANDING);
        $b=[];
        foreach($v as $k=>$value){
            $value=self::text($value);
            $b[$k]=match($k){
                'brand_name'=>ContactInput::name($value),
                'primary_color','secondary_color'=>preg_match('/^#[0-9a-fA-F]{6}$/D',$value)?strtolower($value):throw new \InvalidArgumentException('Ungültige Farbe.'),
                'theme'=>in_array($value,['system','light','dark'],true)?$value:throw new \InvalidArgumentException('Ungültige Darstellung.'),
                'density'=>in_array($value,['compact','comfortable'],true)?$value:throw new \InvalidArgumentException('Ungültige Dichte.')
            };
        }return $b;
    }
    private static function ref(mixed $v):string {
        $ref=self::text($v);if(!preg_match('/^topic-[1-9][0-9]{0,18}$/D',$ref))throw new \InvalidArgumentException('Ungültige Themenreferenz.');return $ref;
    }
    public static function decode(string $json):array {
        if(strlen($json)>self::MAX_BYTES||strlen($json)<2)throw new \InvalidArgumentException('Konfigurationsdatei: maximal 1 MB.');
        try{$doc=json_decode($json,true,16,JSON_THROW_ON_ERROR);}catch(\JsonException){throw new \InvalidArgumentException('Ungültige JSON-Konfigurationsdatei.');}
        return self::validate($doc);
    }
    public static function validate(mixed $doc):array {
        $d=self::object($doc);$legacy=($d['format']??null)===self::LEGACY;
        $v9=($d['format']??null)===self::FORMAT;$v8=$v9||($d['format']??null)===self::V8;$v7=$v8||($d['format']??null)===self::V7;$v6=$v7||($d['format']??null)===self::V6;$v5=$v6||($d['format']??null)===self::V5;$v4=$v5||($d['format']??null)===self::V4;$v3=$v4||($d['format']??null)===self::V3;
        if(!$legacy&&!$v3&&($d['format']??null)!==self::V2)throw new \InvalidArgumentException('Konfigurationsformat wird nicht unterstützt.');
        self::fields($d,['format','organization','branding','modules','topics','types',...($legacy?[]:['theme','templates']),...($v4?['unassigned_landings']:[])]);
        $branding=self::branding($d['branding']);
        $theme=$legacy?ThemeDesign::fromSettings($branding):ThemeDesign::validated($d['theme']);
        foreach(ThemeDesign::BASE as $key)if($branding[$key]!==$theme[$key])throw new \InvalidArgumentException('Widersprüchliche Designkonfiguration.');
        $templates=[];$templateNames=[];
        foreach(self::sequence($legacy?[]:$d['templates'],ThemeDesigner::LIMIT) as $raw){
            $t=ThemeDesign::template($raw);$nameKey=mb_strtolower($t['name'],'UTF-8');
            if(isset($templateNames[$nameKey]))throw new \InvalidArgumentException('Doppelter Vorlagenname.');
            $templateNames[$nameKey]=true;$templates[]=$t;
        }
        $org=self::object($d['organization']);self::fields($org,['name','timezone',...array_keys(array_intersect_key($org,array_flip(self::COMPANY))),...($v6&&array_key_exists('calendar_default_hours',$org)?['calendar_default_hours']:[]),...($v6&&array_key_exists('calendar_policy',$org)?['calendar_policy']:[])]);
        $company=[];foreach(self::COMPANY as $key)if(array_key_exists($key,$org)){$v=PortalStore::text(self::text($org[$key]),in_array($key,['company_imprint','company_privacy'],true)?2000:254,false);if($v!==''&&$key==='company_email')$v=ContactInput::email($v);if($v!==''&&in_array($key,['company_website','company_imprint','company_privacy'],true))$v=PortalStore::legalUrl($v);$company[$key]=$v;}
        if($v6&&array_key_exists('calendar_default_hours',$org)){
            if(!is_array($org['calendar_default_hours']))throw new \InvalidArgumentException('Ungültiger Arbeitszeitstandard.');
            $company['calendar_default_hours']=PortalStore::validatedOrganizationHours($org['calendar_default_hours']);
        }
        if($v6&&array_key_exists('calendar_policy',$org)){
            $policy=self::object($org['calendar_policy']);self::fields($policy,['holiday','school']);
            $company['calendar_policy']=['holiday'=>self::boolean($policy['holiday']),'school'=>self::boolean($policy['school'])];
        }
        $name=ContactInput::name(self::text($org['name']));$zone=CalendarRules::timezone(self::text($org['timezone']))->getName();
        $modules=self::sequence($d['modules'],count(PortalStore::MODULES));
        foreach($modules as $m)if(!is_string($m)||!in_array($m,PortalStore::MODULES,true)||$m==='integrations')throw new \InvalidArgumentException('Unzulässiges Modul im Konfigurationspaket.');
        if(count(array_unique($modules))!==count($modules))throw new \InvalidArgumentException('Doppeltes Modul.');
        $closure=[];foreach($modules as $m)$closure=array_merge($closure,Modules::activationPlan($m));$modules=array_values(array_unique($closure));
        $topics=[];$refs=[];$names=[];
        foreach(self::sequence($d['topics'],200) as $raw){
            $t=self::object($raw);self::fields($t,['ref','name','active',...(array_key_exists('duration',$t)?['duration']:[]),...($v7&&array_key_exists('reminder',$t)?['reminder']:[])]);$duration=$t['duration']??null;if($duration!==null&&!is_int($duration))throw new \InvalidArgumentException('Ungültige Themendauer.');if($duration!==null)$duration=CalendarRules::duration($duration);
            $reminder=$v7?($t['reminder']??null):null;if($reminder!==null&&(!is_int($reminder)||!array_key_exists($reminder,PortalStore::TOPIC_REMINDERS)))throw new \InvalidArgumentException('Ungültige Themenerinnerung.');
            $ref=self::ref($t['ref']);$n=ContactInput::name(self::text($t['name']));$normalized=mb_strtolower($n,'UTF-8');
            if(isset($refs[$ref])||isset($names[$normalized]))throw new \InvalidArgumentException('Doppeltes Thema oder Referenz.');
            $refs[$ref]=true;$names[$normalized]=true;$topics[]=['ref'=>$ref,'name'=>$n,'active'=>self::boolean($t['active']),'duration'=>$duration,'reminder'=>$reminder];
        }
        $types=[];
        foreach(self::sequence($d['types'],100) as $raw){
            $t=self::object($raw);self::fields($t,['name','duration','active','policy','topic_refs',$v3?'landings':'landing',...($v8&&array_key_exists('defaults',$t)?['defaults']:[]),...($v9&&array_key_exists('announcement',$t)?['announcement']:[])]);
            if(!is_int($t['duration']))throw new \InvalidArgumentException('Ungültige Termindauer.');
            $policy=self::object($t['policy']);self::fields($policy,array_keys(BookingPolicy::DEFAULT));
            foreach($policy as $v)if(!is_int($v))throw new \InvalidArgumentException('Buchungsregeln müssen ganze Zahlen sein.');
            $links=[];foreach(self::sequence($t['topic_refs'],200) as $v){$ref=self::ref($v);if(!isset($refs[$ref])||in_array($ref,$links,true))throw new \InvalidArgumentException('Fehlende oder doppelte Themenzuordnung.');$links[]=$ref;}
            $defaults=ConsultationTypes::DEFAULTS;
            if($v8&&array_key_exists('defaults',$t)){
                $v=self::object($t['defaults']);self::fields($v,['description','weekday','start_time','end_time']);
                if(($v['weekday']!==null&&!is_int($v['weekday']))||($v['start_time']!==null&&!is_string($v['start_time']))||($v['end_time']!==null&&!is_string($v['end_time'])))throw new \InvalidArgumentException('Ungültige Standardtermin-Konfiguration.');
                $defaults=ConsultationTypes::validatedDefaults(self::text($v['description']),$v['weekday'],$v['start_time'],$v['end_time']);
            }
            unset($defaults['advisor_id']);
            $announcement=null;
            if($v9&&isset($t['announcement'])){$a=self::object($t['announcement']);self::fields($a,['subject','body','send_at']);$announcement=AnnouncementTemplates::validated(self::text($a['subject']),self::text($a['body']),self::text($a['send_at']));}
            $types[]=['name'=>ContactInput::name(self::text($t['name'])),'duration'=>CalendarRules::duration($t['duration']),'defaults'=>$defaults,'announcement'=>$announcement,'active'=>self::boolean($t['active']),'policy'=>BookingPolicy::validated($policy),'topic_refs'=>$links,'landings'=>$v3?array_map(fn($v)=>self::landing($v)??throw new \InvalidArgumentException('Leere Landingpage.'),self::sequence($t['landings'],100)):($t['landing']===null?[]:[self::landing($t['landing'],$legacy)])];
        }
        return ['format'=>self::FORMAT,'organization'=>['name'=>$name,'timezone'=>$zone]+$company,'branding'=>$branding,'modules'=>$modules,'topics'=>$topics,'types'=>$types,'theme'=>$theme,'templates'=>$templates,'unassigned_landings'=>array_map(fn($v)=>self::landing($v)??throw new \InvalidArgumentException('Leere Landingpage.'),self::sequence($v4?$d['unassigned_landings']:[],1000))];
    }
    public function export():string {
        $this->guard();$s=$this->s;
        $s->db->beginTransaction();
        try{
            $org=$s->organization();$b=array_intersect_key(Organization::settings($s->db,$s->org),array_flip(self::BRANDING))+['brand_name'=>$org['name'],'primary_color'=>'#1769d2','secondary_color'=>'#0b1f38','theme'=>'system','density'=>'comfortable'];
            $modules=[];foreach(PortalStore::MODULES as $m)if($m!=='integrations'&&$s->enabled($m))$modules[]=$m;
            $topics=[];foreach($s->rows('SELECT t.id,t.name,t.active,t.duration_minutes,d.reminder_minutes FROM consultation_topics t LEFT JOIN topic_defaults d ON d.topic_id=t.id WHERE t.organization_id=? ORDER BY t.id',[$s->org]) as $t)$topics[]=['ref'=>'topic-'.$t['id'],'name'=>$t['name'],'active'=>(bool)$t['active'],'duration'=>$t['duration_minutes']===null?null:(int)$t['duration_minutes'],'reminder'=>$t['reminder_minutes']===null?null:(int)$t['reminder_minutes']];
            $types=[];foreach(ConsultationTypes::list($s->db,$s->org) as $t){
                $id=(int)$t['id'];$links=array_map(fn($r)=>'topic-'.$r['topic_id'],$s->rows('SELECT x.topic_id FROM type_topics x JOIN consultation_topics c ON c.id=x.topic_id WHERE x.type_id=? AND c.organization_id=? ORDER BY x.topic_id',[$id,$s->org]));
                $landings=[];foreach($s->rows('SELECT draft_json FROM landing_page_records WHERE type_id=? ORDER BY id',[$id]) as $r){$landing=json_decode($r['draft_json'],true,16,JSON_THROW_ON_ERROR);$landing['sections']=LandingSections::get($landing);unset($landing['open']);$landings[]=$landing;}
                $defaults=ConsultationTypes::defaults($s,$id);unset($defaults['advisor_id']);$a=(new AnnouncementTemplates($s))->get($id);$announcement=$a['custom']?array_intersect_key($a,array_flip(['subject','body','send_at'])):null;
                $types[]=['name'=>$t['name'],'duration'=>(int)$t['duration_minutes'],'defaults'=>$defaults,'announcement'=>$announcement,'active'=>(bool)$t['active'],'policy'=>(new BookingPolicy($s))->get($id),'topic_refs'=>$links,'landings'=>$landings];
            }
            $templates=array_map(fn($r)=>['format'=>ThemeDesign::FORMAT,'name'=>$r['name'],'design'=>json_decode($r['design_json'],true,16,JSON_THROW_ON_ERROR)],(new ThemeDesigner($s))->templates());
            $unassigned=[];foreach($s->rows('SELECT draft_json FROM landing_page_records WHERE organization_id=? AND type_id IS NULL ORDER BY id',[$s->org]) as $r){$draft=json_decode($r['draft_json'],true,16,JSON_THROW_ON_ERROR);$draft['sections']=LandingSections::get($draft);unset($draft['open']);$unassigned[]=$draft;}
            $data=self::validate(['format'=>self::FORMAT,'organization'=>['name'=>$org['name'],'timezone'=>$org['timezone']]+array_intersect_key(Organization::settings($s->db,$s->org),array_flip(self::COMPANY))+($s->organizationHours()===null?[]:['calendar_default_hours'=>$s->organizationHours()])+['calendar_policy'=>$s->calendarPolicy()],'branding'=>$b,'modules'=>$modules,'topics'=>$topics,'types'=>$types,'theme'=>ThemeDesigner::global($s),'templates'=>$templates,'unassigned_landings'=>$unassigned]);
            $json=json_encode($data,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE|JSON_PRETTY_PRINT);
            if(strlen($json)>self::MAX_BYTES)throw new \InvalidArgumentException('Konfiguration überschreitet das Transferlimit.');
            $s->db->commit();return $json;
        }catch(\Throwable $e){if($s->db->inTransaction())$s->db->rollBack();throw $e;}
    }
    public function ready():bool {
        $this->guard();$s=$this->s;
        if((int)$s->one('SELECT COUNT(*) n FROM users WHERE organization_id=?',[$s->org])['n']!==1)return false;
        if($s->one("SELECT id FROM audit_events WHERE organization_id=? AND event_code='configuration.imported' AND entity_type='organization' AND entity_id=? LIMIT 1",[$s->org,$s->org]))return false;
        foreach(['consultation_types','consultation_topics','contacts','consultation_slots','questions','working_hours','calendar_blocks','calendar_periods','session_series','delivery_jobs','theme_templates','landing_page_records'] as $table)
            if($s->one('SELECT 1 FROM '.$table.' WHERE organization_id=? LIMIT 1',[$s->org]))return false;
        return true;
    }
    public function import(array $doc):array {
        $this->guard();$s=$this->s;$d=self::validate($doc);
        return $s->transaction(function()use($s,$d){
            if(!$this->ready())throw new \InvalidArgumentException('Import nur in eine neue Installation ohne weitere Konten oder Vorgänge.');
            Organization::update($s->db,$s->org,$d['organization']['name'],$d['organization']['timezone']);
            foreach(self::COMPANY as $key)if(array_key_exists($key,$d['organization']))$s->setting($key,$d['organization'][$key]);
            if(isset($d['organization']['calendar_default_hours']))$s->setting('calendar_default_hours',json_encode($d['organization']['calendar_default_hours'],JSON_THROW_ON_ERROR));
            if(isset($d['organization']['calendar_policy']))$s->setting('calendar_policy',json_encode($d['organization']['calendar_policy'],JSON_THROW_ON_ERROR));
            foreach($d['branding'] as $k=>$value)$s->setting($k,$value);
            ThemeDesigner::persistGlobal($s,$d['theme']);
            foreach($d['templates'] as $template)ThemeDesigner::insertLocked($s,$template);
            foreach(PortalStore::MODULES as $m)$s->run('INSERT INTO organization_modules(organization_id,module_code,enabled) VALUES(?,?,?) ON DUPLICATE KEY UPDATE enabled=VALUES(enabled)',[$s->org,$m,(int)in_array($m,$d['modules'],true)]);
            $refs=[];foreach($d['topics'] as $t){$s->run('INSERT INTO consultation_topics(organization_id,name,active,duration_minutes) VALUES(?,?,?,?)',[$s->org,$t['name'],(int)$t['active'],$t['duration']]);$id=$s->id();$refs[$t['ref']]=$id;if($t['reminder']!==null)$s->run('INSERT INTO topic_defaults(topic_id,reminder_minutes) VALUES(?,?)',[$id,$t['reminder']]);}
            $count=0;foreach($d['types'] as $t){
                $id=ConsultationTypes::create($s->db,$s->org,$t['name'],$t['duration']);ConsultationTypes::setActive($s->db,$s->org,$id,$t['active']);ConsultationTypes::saveDefaults($s,$id,$t['defaults']);
                if($t['announcement']!==null)$s->setting('announcement_type_'.$id,json_encode($t['announcement'],JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE));
                $p=$t['policy'];$s->run('INSERT INTO type_booking_policies(type_id,lead_hours,horizon_days,buffer_minutes,reminder_hours) VALUES(?,?,?,?,?)',[$id,$p['lead_hours'],$p['horizon_days'],$p['buffer_minutes'],$p['reminder_hours']]);
                foreach($t['topic_refs'] as $ref)$s->run('INSERT INTO type_topics(type_id,topic_id) VALUES(?,?)',[$id,$refs[$ref]]);
                foreach($t['landings'] as $j=>$landing){$s->run('INSERT INTO landing_page_records(organization_id,type_id,draft_json) VALUES(?,?,?)',[$s->org,$id,json_encode($landing,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE)]);$count++;}
            }
            foreach($d['unassigned_landings'] as $landing){$s->run('INSERT INTO landing_page_records(organization_id,type_id,draft_json) VALUES(?,NULL,?)',[$s->org,json_encode($landing,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE)]);$count++;}
            $s->audit('configuration.imported','organization',$s->org);
            return ['types'=>count($d['types']),'topics'=>count($d['topics']),'drafts'=>$count];
        });
    }
    public function preview():?array {
        $this->guard();$s=$this->s;$p=$_SESSION['config_import_preview']??null;
        if(!is_array($p))return null;
        if($p['actor']!==$s->actor()||$p['org']!==$s->org||$p['version']!==PortalAuth::version($s->db,$s->actor())||$p['expires']<=time()){unset($_SESSION['config_import_preview']);return null;}
        return $p;
    }
    public function stage(string $json):void {
        $this->guard();if(!$this->ready())throw new \InvalidArgumentException('Import nur in eine neue Installation möglich.');unset($_SESSION['config_import_preview']);$d=self::decode($json);$s=$this->s;
        $_SESSION['config_import_preview']=['actor'=>$s->actor(),'org'=>$s->org,'version'=>PortalAuth::version($s->db,$s->actor()),'expires'=>time()+900,'token'=>bin2hex(random_bytes(32)),'data'=>$d];
    }
    public function confirm(string $token,bool $approved):array {
        $p=$this->preview();
        if(!$p||!$approved||!hash_equals($p['token'],$token))throw new \InvalidArgumentException('Import bestätigen oder Vorschau erneut laden.');
        $result=$this->import($p['data']);unset($_SESSION['config_import_preview']);return $result;
    }
    public function render():string {
        $this->guard();$s=$this->s;$ready=$this->ready();
        $action=$ready?'configuration_preview':'configuration_check';
        $label=$ready?'Importvorschau':'Datei prüfen';
        $form='<form method="post" class="dn-approval-actions" enctype="multipart/form-data">'
            .'<input type="hidden" name="csrf" value="'.V::e(Security::csrf()).'"><input type="hidden" name="action" value="'.$action.'">'
            .'<label class="form-field dn-config-picker">Konfigurationsdatei auswählen (max. 1 MB)<input type="file" name="configuration" accept=".json,application/json" required></label>'
            .'<a class="button secondary-button" href="?export=configuration">Konfiguration als JSON exportieren</a>'
            .'<button class="secondary-button" type="submit">'.$label.'</button></form>';
        $h=V::panel('Konfiguration','<div class="dn-pad config-transfer">'.$form.'</div>');
        $info=$ready?'Die Vorschau verändert keine Daten. Erst nach Bestätigung werden Landingpages als Entwürfe übernommen.':'Import gesperrt. Diese Installation enthält bereits Daten. „Datei prüfen“ kontrolliert nur das Dateiformat und die Konfiguration. Für den Import ist eine neue Installation erforderlich.';
        $h.=V::panel('Umfang der Übertragung','<p>'.V::e($info).'</p><p>Die Datei enthält Organisationsdaten, Standardarbeitszeiten, Design und Vorlagen, Module, Themen, Sprechstundentypen, Buchungsregeln, Erinnerungsvorlagen und Landingpage-Entwürfe. Benutzerkonten, Kontaktverzeichnis, Kalender, Einwilligungen, Bilder, Historie, Aufträge, Zugangsdaten und externe Verbindungen werden nicht übertragen.</p>');
        if($p=$this->preview()){
            $d=$p['data'];
            $rows=[];$drafts=[];
            foreach($d['types'] as $type){
                $typeName=V::e($type['name']);
                $rows[]=[$typeName,V::e($type['duration']),V::e(count($type['topic_refs'])),V::e(count($type['landings']))];
                foreach($type['landings'] as $landing)$drafts[]=[V::e($landing['title']),$typeName];
            }
            foreach($d['unassigned_landings'] as $landing)$drafts[]=[V::e($landing['title']),'<span class="muted">Nicht zugeordnet</span>'];
            $pages=$drafts?'<h3>Landingpages im Entwurf ('.count($drafts).')</h3>'.V::table(['Landingpage','Sprechstundentyp'],$drafts):'';
            $h.=V::panel('Importvorschau','<p><strong>'.V::e($d['organization']['name']).'</strong> · '.V::e($d['organization']['timezone']).'</p><p>'.count($d['types']).' Typen · '.count($d['topics']).' Themen · '.count($d['modules']).' Module · '.count($d['templates']).' Designvorlagen · '.count($d['unassigned_landings']).' nicht zugeordnete Landingpages. Externe Integrationen werden nicht aktiviert.</p>'.V::table(['Typ','Dauer (Min.)','Themen','Landingpages'],$rows).$pages.($ready?V::form('configuration_import','<label class="check"><input type="checkbox" name="approved" value="1" required> Konfiguration in diese neue Installation übernehmen.</label>','Importieren',['transfer_token'=>$p['token']]):'').V::form('configuration_cancel','','Vorschau verwerfen',[],true));
        }
        return $h;
    }
}
