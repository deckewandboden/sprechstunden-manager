<?php
declare(strict_types=1);
namespace SprechstundenManager;
use SprechstundenManager\PortalView as V;

/** Personal rooms are reusable templates. Plans keep independent copies of their join URLs. */
final class PersonalConnections {
    public const NAMES=['teams'=>'Microsoft Teams','zoom'=>'Zoom','meet'=>'Google Meet','webex'=>'Webex','jitsi'=>'Jitsi Meet'];
    public function __construct(private PortalStore $s){}
    public static function provider(string $link):string {
        $host=strtolower((string)parse_url($link,PHP_URL_HOST));
        return match(true){
            in_array($host,['teams.microsoft.com','teams.live.com','teams.cloud.microsoft'],true)=>'teams',
            $host==='meet.google.com'=>'meet',
            $host==='meet.jit.si'=>'jitsi',
            $host==='zoom.us'||str_ends_with($host,'.zoom.us')||$host==='zoom.com'||str_ends_with($host,'.zoom.com')=>'zoom',
            str_ends_with($host,'.webex.com')=>'webex',
            default=>''
        };
    }
    public static function join(string $link):string {
        if($link==='')return '';
        $id=self::provider($link);
        if($id==='teams')return OpenConsultation::url($link);
        $path=(string)parse_url($link,PHP_URL_PATH);
        if(!$id||parse_url($link,PHP_URL_PORT)!==null||str_contains($link,chr(92))||
            !match($id){
                'zoom'=>preg_match('~^/(?:j/[0-9]+|my/[a-z0-9._-]+|wc/[0-9]+/join)/?$~iD',$path),
                'meet'=>preg_match('~^/[a-z]{3}-[a-z]{4}-[a-z]{3}/?$~iD',$path),
                'webex'=>preg_match('~^/(?:(?:meet|join)/[a-z0-9._-]+|[a-z0-9_-]+/(?:j\.php|join/[a-z0-9._-]+))/?$~iD',$path),
                'jitsi'=>preg_match('~^/[a-z0-9_-]+/?$~iD',$path),default=>false
            })throw new \InvalidArgumentException('Bitte einen gültigen Teilnahme-Link für Teams, Zoom, Google Meet, Webex oder meet.jit.si eingeben.');
        return PortalStore::legalUrl($link);
    }
    public static function label(array $cfg):string {
        if(($cfg['meeting_mode']??'')==='graph')return 'Microsoft Teams';
        if(!empty($cfg['preview_has_link']))return self::NAMES[$cfg['preview_provider']??'teams']??'Online';
        return self::NAMES[self::provider($cfg['link']??'')]??'Online';
    }
    private function policy():array {
        $r=$this->s->one('SELECT * FROM meeting_provider_policy WHERE organization_id=?',[$this->s->org]);
        return $r?[array_intersect_key(self::NAMES,array_flip(json_decode($r['allowed_json'],true,8,JSON_THROW_ON_ERROR))),$r['revision']]:[self::NAMES,'0'];
    }
    private function rooms(int $id):array {
        return array_column($this->s->rows('SELECT * FROM personal_meeting_rooms WHERE organization_id=? AND user_id=?',[$this->s->org,$id]),null,'provider');
    }
    private function key(int $id,string $provider,bool $create):string {
        return hash_hmac('sha256','room:v1:'.$this->s->org.':'.$id.':'.$provider,MfaKey::load($this->s->privateFile('mfa.key'),$create),true);
    }
    private function decrypt(array $row):string {
        $blob=base64_decode($row['sealed_link'],true);
        if($blob===false||strlen($blob)<29)throw new \RuntimeException('Ungültiger Raum.');
        $url=openssl_decrypt(substr($blob,28),'aes-256-gcm',$this->key((int)$row['user_id'],$row['provider'],false),OPENSSL_RAW_DATA,substr($blob,0,12),substr($blob,12,16),$row['revision']);
        if(!is_string($url)||self::provider($url)!==$row['provider'])throw new \InvalidArgumentException('Raum nicht lesbar. Installationsschlüssel prüfen.');
        return self::join($url);
    }
    public static function checkKeys(\PDO $db,int $org):void {
        $store=new PortalStore($db,$org,null,null,dirname(__DIR__).'/private/config.json');
        $service=new self($store);
        foreach($db->query('SELECT * FROM personal_meeting_rooms') as $row){
            if((int)$row['organization_id']!==$org)throw new \RuntimeException('Organisation stimmt nicht überein.');
            $service->decrypt($row);
        }
    }
    public function options():array {
        $s=$this->s;$s->requireRole('administrator');
        [$allowed]=$this->policy();$out=[];
        foreach($s->rows('SELECT user_id,provider,revision,is_default FROM personal_meeting_rooms WHERE organization_id=? ORDER BY is_default DESC,provider',[$s->org]) as $r){
            if(isset($allowed[$r['provider']]))$out[$r['user_id']]['room:'.$r['revision']]=$allowed[$r['provider']].' · persönlicher Raum'.($r['is_default']?' (Standard)':'');
        }
        return $out;
    }
    public function resolve(int $id,string $mode):string {
        $this->s->requireRole('administrator');
        if(!OpenConsultation::host($this->s,$id,false))throw new \InvalidArgumentException('Gastgeber nicht verfügbar.');[$allowed]=$this->policy();
        foreach($this->rooms($id) as $p=>$row)if(isset($allowed[$p])&&hash_equals('room:'.$row['revision'],$mode))return $this->decrypt($row);
        throw new \InvalidArgumentException('Raum geändert oder nicht für diesen Berater verfügbar. Bitte erneut auswählen.');
    }
    public function save(string $action,array $post):string {
        $s=$this->s;
        return $s->transaction(function()use($s,$action,$post){
            $id=$s->actor();
            if(!$id||!empty($s->user['mfa_setup_required']))throw new PortalDenied('Anmeldung erforderlich.');
            if($action==='calendar_view_save'){
                $s->requireRole('advisor');$s->requireModule('calendar');
                $value=$post['include_outlook']??null;
                if(!in_array($value,['yes','no'],true))throw new \InvalidArgumentException('Ungültige Kalenderauswahl.');
                if($value==='yes'&&(!$s->enabled('integrations')||!$s->graph||$s->graph->configurationError()||!$s->graph->mapped($id)))throw new PortalDenied('Outlook ist nicht verfügbar.');
                $s->run('INSERT INTO personal_calendar_view(organization_id,user_id,include_outlook) VALUES(?,?,?) ON DUPLICATE KEY UPDATE include_outlook=VALUES(include_outlook)',[$s->org,$id,(int)($value==='yes')]);
                $s->audit('calendar.view','user',$id);
                return 'Persönliche Kalenderansicht gespeichert.';
            }
            [$allowed,$version]=$this->policy();
            if($action==='provider_policy'){
                $s->requireRole('administrator');
                if(($post['revision']??null)!==$version)throw new \InvalidArgumentException('Freigaben wurden geändert. Bitte neu laden.');
                $keys=[];foreach(self::NAMES as $k=>$label){
                    $value=$post['allow_'.$k]??null;
                    if(!in_array($value,['yes','no'],true))throw new \InvalidArgumentException('Freigabe fehlt.');
                    if($value==='yes')$keys[]=$k;
                }
                $s->run('INSERT INTO meeting_provider_policy(organization_id,allowed_json,revision) VALUES(?,?,?) ON DUPLICATE KEY UPDATE allowed_json=VALUES(allowed_json),revision=VALUES(revision)',[$s->org,json_encode($keys,JSON_THROW_ON_ERROR),bin2hex(random_bytes(16))]);
                $s->audit('providers.policy','organization',$s->org);
                return 'Freigaben für persönliche Räume gespeichert.';
            }
            $s->requireRole('administrator','advisor','editor','viewer');
            $p=$post['provider']??null;
            if(!is_string($p)||!isset(self::NAMES[$p]))throw new \InvalidArgumentException('Anbieter fehlt.');
            $rooms=$this->rooms($id);$old=$rooms[$p]??null;
            if(($post['revision']??null)!==($old['revision']??'0'))throw new \InvalidArgumentException('Raum zwischenzeitlich geändert. Bitte neu laden.');
            if($action==='room_remove'&&$old){
                $s->run('DELETE FROM personal_meeting_rooms WHERE organization_id=? AND user_id=? AND provider=?',[$s->org,$id,$p]);
                $s->audit('room.remove','user',$id);
                return 'Persönlicher Raum entfernt. Geplante Termine bleiben unverändert.';
            }
            if($action!=='room_save'||!isset($allowed[$p]))throw new PortalDenied('Anbieter ist nicht freigegeben.');
            $link=trim(is_string($post['room_url']??null)?$post['room_url']:'');
            if($link===''&&$old)$link=$this->decrypt($old);
            if(self::provider($link)!==$p)throw new \InvalidArgumentException('Der Teilnahme-Link passt nicht zum Anbieter.');
            $link=self::join($link);
            $default=($post['favorite']??'')==='yes';
            $rev=bin2hex(random_bytes(16));$iv=random_bytes(12);
            $cipher=openssl_encrypt($link,'aes-256-gcm',$this->key($id,$p,true),OPENSSL_RAW_DATA,$iv,$tag,$rev);
            if($cipher===false)throw new \RuntimeException('Raum konnte nicht gespeichert werden.');
            if($default)$s->run('UPDATE personal_meeting_rooms SET is_default=0 WHERE organization_id=? AND user_id=?',[$s->org,$id]);
            $s->run('INSERT INTO personal_meeting_rooms(organization_id,user_id,provider,sealed_link,revision,is_default) VALUES(?,?,?,?,?,?) ON DUPLICATE KEY UPDATE sealed_link=VALUES(sealed_link),revision=VALUES(revision),is_default=VALUES(is_default)',[$s->org,$id,$p,base64_encode($iv.$tag.$cipher),$rev,(int)$default]);
            $s->audit('room.save','user',$id);
            return 'Persönlicher Raum gespeichert. Bestehende Termine bleiben unverändert.';
        });
    }
    public function showOutlook():bool {
        $s=$this->s;
        return $s->role('advisor')&&$s->enabled('integrations')&&$s->graph&&!$s->graph->configurationError()&&$s->graph->mapped($s->actor())
            &&!empty($s->one('SELECT include_outlook FROM personal_calendar_view WHERE organization_id=? AND user_id=?',[$s->org,$s->actor()])['include_outlook']);
    }
    private function ownCalendar():?array {
        $s=$this->s;
        if(!$s->actor()||!$s->role('advisor')||!empty($s->user['mfa_setup_required']))return null;
        $id=$s->actor();
        if($s->graph?->configurationError())return null;
        foreach(GraphSetup::connections($s->privateConfig()['graph']??null) as $entry){
            if(!is_array($entry)||!is_string($entry['mailboxes'][$id]??null))continue;
            $entry['mailboxes']=[$id=>$entry['mailboxes'][$id]];
            $entry['mailbox_users']=array_intersect_key((array)($entry['mailbox_users']??[]),[$id=>true]);
            return $entry;
        }
        return null;
    }
    public function testCalendar(?\Closure $transport=null):string {
        $s=$this->s;$s->requireRole('advisor');$s->requireModule('integrations');
        if(!PortalAuth::rate($s->db,'own-calendar:'.$s->actor(),10,600))throw new PortalDenied('Zu viele Prüfungen. Bitte später erneut versuchen.');
        $s->transaction(function()use($s){$s->requireRole('advisor');$s->requireModule('integrations');});
        $entry=$this->ownCalendar();
        if(empty($entry['readonly_enabled'])||!$s->graph||$s->graph->configurationError()||!$s->graph->mapped($s->actor()))throw new PortalDenied('Kein aktives Postfach zugeordnet.');
        (new GraphSetup($s,dirname($s->privateFile('mfa.key')).'/config.json',$transport))->probe($entry);
        return 'Outlook hat die Abfrage der eigenen Kalenderbelegung erfolgreich beantwortet.';
    }
    public function organization():string {
        $s=$this->s;$s->requireRole('administrator');
        [$allowed,$version]=$this->policy();$fields='';
        foreach(self::NAMES as $p=>$name)$fields.=V::select('allow_'.$p,$name,['yes'=>'Freigegeben','no'=>'Gesperrt'],isset($allowed[$p])?'yes':'no');
        $content='<p>Die Auswahl gilt für persönliche Raumvorlagen in neuen Planungen. Gespeicherte Termine, manuelle Einzellinks und automatische Teams-Meetings bleiben erhalten.</p>';
        $content.=V::form('provider_policy','<div class="form-wide theme-field-grid">'.$fields.'</div>','Freigaben speichern',['revision'=>$version]);
        return V::panel('Persönliche Meetingräume',$content).V::panel('Gemeinsamer E-Mail-Versand','<p>Absender, Vorlagen und Versandstatus zentral prüfen.</p>','<a class="button" href="?page=mail">E-Mail-Versand öffnen</a>');
    }
    public function render(string $edit=''):string {
        $s=$this->s;$id=$s->actor();
        if(!$id||!empty($s->user['mfa_setup_required']))throw new PortalDenied('Anmeldung erforderlich.');
        [$allowed]=$this->policy();$rooms=$this->rooms($id);
        $rows=[];$base='?page=account&amp;section=connections';
        foreach($rooms as $p=>$row){
            if(!isset(self::NAMES[$p]))continue;
            $buttons=isset($allowed[$p])?'<a class="button" href="'.$base.'&amp;room='.$p.'#room-editor">Bearbeiten</a>':'';
            $buttons.=V::form('room_remove','','Entfernen',['provider'=>$p,'revision'=>$row['revision']],true,'Raum entfernen? Bereits geplante Termine behalten ihren Link.');
            $rows[]=[V::e(self::NAMES[$p]),isset($allowed[$p])?V::badge('Verfügbar'):V::badge('Gesperrt'),$row['is_default']?'Ja':'–','<div class="actions">'.$buttons.'</div>'];
        }
        $add=array_diff_key($allowed,$rooms);
        $actions=$add?'<a class="button primary-action" href="'.$base.'&amp;room=new#room-editor">+ Raum hinzufügen</a>':'';
        $h=V::panel('Meine Videokonferenzen','<p>Hinterlegen Sie je Anbieter einen wiederverwendbaren Teilnahme-Link. Die Planung kann ihn für Ihre Termine übernehmen. Verwenden Sie keine Moderatoren-Links.</p>'.($rows?V::table(['Anbieter','Freigabe','Standard','Aktionen'],$rows):'<p>Keine persönlichen Räume gespeichert.</p>'),$actions);
        if($edit!==''&&($edit==='new'?$add:isset($allowed[$edit],$rooms[$edit]))){
            $old=$rooms[$edit]??null;
            $fields=V::select('provider','Anbieter',$old?[$edit=>self::NAMES[$edit]]:$add,$edit)
                .V::select('favorite','Als Standard für neue Sprechstunden',['yes'=>'Ja','no'=>'Nein'],($old?$old['is_default']:!$rooms)?'yes':'no')
                .V::field('room_url',$old?'Neuer Teilnahme-Link (leer lassen zum Beibehalten)':'Teilnahme-Link','','url',!$old);
            $h.='<div id="room-editor">'.V::panel($old?'Raum bearbeiten':'Raum hinzufügen',V::form('room_save',$fields,'Speichern',['revision'=>$old['revision']??'0']),'<a class="button" href="'.$base.'">Zurück</a>').'</div>';
        }
        $c=$this->ownCalendar();$test='';
        $active=$c&&!empty($c['readonly_enabled'])&&$s->enabled('integrations')&&$s->graph&&!$s->graph->configurationError()&&$s->graph->mapped($id);
        if($active)$test=V::form('own_calendar_test','','Kalenderzugriff prüfen');
        $cal=[['Interner Kalender','–',$s->enabled('calendar')?'Aktiv':'Inaktiv','–']];
        if($s->role('advisor'))$cal[]=['Outlook',V::e($c['mailboxes'][$id]??'–'),$active?'Zugeordnet':($c?'Inaktiv':'Keine Zuordnung'),$test?:'–'];
        $view='';
        if($active&&$s->enabled('calendar')){
            $view=V::form('calendar_view_save',V::select('include_outlook','Kalender beim Öffnen',['no'=>'Interner Kalender','yes'=>'Mein Kalender mit Outlook-Belegung'],$this->showOutlook()?'yes':'no'),'Ansicht speichern');
            $view.='<p class="muted">Diese Einstellung ändert nur Ihre Startansicht. Die Prüfung auf Terminkonflikte bleibt aktiv.</p>';
        }
        $h.=V::panel('Meine Kalender',V::table(['Dienst','Postfach','Status','Aktionen'],$cal).$view);
        try{$smtp=SmtpProbe::deliverySettings($s->privateConfig()??[]);}catch(\Throwable){$smtp=null;}
        $h.=V::panel('E-Mail-Versand',V::table(['Versandweg','Absender','Status'],[['Organisation · SMTP',V::e($smtp['sender']??'–'),$smtp?($smtp['staging']?'Testbetrieb':'Konfiguriert'):'Nicht freigegeben']]));
        if($s->role('administrator'))$h.=V::panel('Administration','<p>Gemeinsame Zugänge und Freigaben werden in der Organisation verwaltet.</p>','<a class="button" href="?page=integrations">Anbieter &amp; Dienste</a>');
        return $h;
    }
}
