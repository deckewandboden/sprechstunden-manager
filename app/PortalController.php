<?php
declare(strict_types=1);
namespace SprechstundenManager;
require_once __DIR__.'/PortalStore.php';
require_once __DIR__.'/PortalView.php';
require_once __DIR__.'/PortalImages.php';
require_once __DIR__.'/ReminderConsent.php';
require_once __DIR__.'/CalendarWorkspace.php';
require_once __DIR__.'/QuestionWorkflow.php';
require_once __DIR__.'/AccountSecurityView.php';
require_once __DIR__.'/Reporting.php';
require_once __DIR__.'/WorkerMonitor.php';
require_once __DIR__.'/ConfigurationTransfer.php';
require_once __DIR__.'/ThemeDesigner.php';
require_once __DIR__.'/GraphSetup.php';
require_once __DIR__.'/LandingReference.php';
require_once __DIR__.'/PersonalPortal.php';
require_once __DIR__.'/OfferDemo.php';
require_once __DIR__.'/SessionWorkspace.php';
require_once __DIR__.'/PortalDesignWorkspace.php';
use SprechstundenManager\PortalView as V;
final class PortalController {
    const PAGES=[
        'dashboard'=>['Dashboard','', ['administrator','advisor','editor','viewer']],
        'sessions'=>['Sprechstunden','consultations',['administrator','advisor']],
        'my_sessions'=>['Meine Sprechstunden','consultations',['administrator','advisor']],
        'bookings'=>['Beratungstermine','appointments',['administrator','advisor']],
        'questions'=>['Fragen','questions',['administrator','advisor']],
        'contacts'=>['Kontakte','contacts',['administrator']],
        'reports'=>['Auswertungen','reports',['administrator','viewer']],
        'types'=>['Sprechstundentypen & Themen','consultations',['administrator','editor']],
        'landing'=>['Landingpages','consultations',['administrator','editor']],
        'calendar'=>['Arbeitszeiten & Kalender','calendar',['administrator','advisor']],
        'profiles'=>['Beraterprofile','consultations',['administrator','advisor']],
        'organization'=>['Organisation & Branding','',['administrator']],
        'theme'=>['Landingpage-Designer','',['administrator']],
        'portal_design'=>['Portal-Design & Farbprofile','',['administrator']],
        'configuration'=>['Konfiguration übertragen','',['administrator']],
        'users'=>['Benutzer & Rollen','',['administrator']],
        'modules'=>['Module','',['administrator']],
        'reminders'=>['Warteschlange','reminders',['administrator']],
        'integrations'=>['Integrationen & Konnektoren','',['administrator']],
        'audit'=>['Änderungsprotokoll','',['administrator']],
        'account'=>['Mein Konto','',['administrator','advisor','editor','viewer']]
    ];
    public function __construct(private PortalStore $s,private ?string $graphPath=null){}
    public function allowed(string $page):bool {if(!empty($this->s->user['mfa_setup_required'])&&$page!=='account')return false;if(!isset(self::PAGES[$page]))return false;[,$module,$roles]=self::PAGES[$page];return $this->s->role(...$roles)&&($module===''||$this->s->enabled($module));}
    public function guard(string $page):void{if(!$this->allowed($page))throw new PortalDenied('Keine Berechtigung oder Modul deaktiviert.');}
    public function nav():array {
        $groups=['Arbeitsbereich'=>['dashboard','sessions','bookings','questions','contacts','reports'],'Organisation / Stammdaten'=>['types','landing','calendar','profiles','organization','theme','portal_design','configuration','users','modules','reminders','integrations','audit'],'Konto'=>['account']];
        $out=[];foreach($groups as $g=>$pages)foreach($pages as $p)if($this->allowed($p))$out[$g][$p]=self::PAGES[$p][0];return $out;
    }
    private static function plain(array $r):array{return array_map([V::class,'e'],array_values($r));}
    private function list(string $caption,array $headers,array $rows):string{return V::panel($caption,V::table($headers,$rows));}
    private function advisors():array {return V::options(array_values(array_filter($this->s->advisors(),fn($r)=>$this->s->role('administrator')||(int)$r['id']===$this->s->actor())));}
    private function types():array{return V::options(ConsultationTypes::list($this->s->db,$this->s->org,true));}
    private function counts():array{
        $s=$this->s;[$scope,$args]=$s->scope('s.advisor_id');$counts=[];
        if($this->allowed('bookings'))$counts['Zukünftige Termine']=$s->one("SELECT COUNT(*) n FROM consultation_slots s WHERE s.organization_id=? AND s.status<>'cancelled' AND s.starts_at>UTC_TIMESTAMP()".$scope,[$s->org,...$args])['n'];
        if($this->allowed('questions')){[$scope,$args]=$s->scope('a.advisor_id');$counts['Offene Fragen']=$s->one("SELECT COUNT(*) n FROM questions q LEFT JOIN question_assignments a ON a.question_id=q.id WHERE q.organization_id=? AND q.status<>'closed'".$scope,[$s->org,...$args])['n'];}
        if($this->allowed('contacts'))$counts['Kontakte']=$s->one('SELECT COUNT(*) n FROM contacts WHERE organization_id=?',[$s->org])['n'];
        if($this->allowed('reports')&&$s->enabled('appointments'))$counts['Buchungen gesamt']=$s->one('SELECT COUNT(*) n FROM bookings b JOIN consultation_slots s ON s.id=b.slot_id WHERE s.organization_id=?',[$s->org])['n'];
        return $counts;
    }
    public function page(string $p,string $message='',bool $error=false,array $filters=[]):string {
        $this->guard($p);$s=$this->s;$org=$s->org;
        $h=match($p){
            'dashboard'=>$this->dashboard($p),
            'reports'=>(new Reporting($s))->render($filters),
            'organization'=>$this->organization(),
            'theme'=>(new ThemeDesigner($s))->render($filters),
            'portal_design'=>(new PortalDesignWorkspace($s))->render(is_string($filters['profile']??'')?($filters['profile']??''):''),
            'configuration'=>(new ConfigurationTransfer($s))->render(),
            'modules'=>$this->modules(),
            'users'=>$this->users(),
            'types'=>$this->typePage(),
            'landing'=>$this->landing($filters),
            'sessions','my_sessions'=>(new SessionWorkspace($s))->render($p==='my_sessions',is_string($filters['month']??'')?($filters['month']??''):''),
            'profiles'=>$this->profiles(),
            'calendar'=>$this->calendar($filters),
            'bookings'=>$this->bookings(),
            'questions'=>$this->questions(),
            'contacts'=>$this->contacts($filters),
            'reminders'=>$this->reminders(),
            'integrations'=>!$s->enabled('integrations')?V::panel('Microsoft 365 / Graph','<p>Der Konnektor ist deaktiviert.</p><a class="button" href="?page=modules">Module konfigurieren</a>'):($this->graphPath!==null?(new GraphSetup($s,$this->graphPath))->render(is_array($filters['graph_draft']??null)?$filters['graph_draft']:[]):V::panel('Microsoft Graph / SMTP',($s->graph?($s->graph->configurationError()?'<p class="notice error">Graph-Konfiguration ungültig oder cURL nicht verfügbar. Bei aktivem Integrationsmodul werden keine Termine als verfügbar angenommen. Korrigieren Sie die private Konfiguration oder deaktivieren Sie das Integrationsmodul.</p>':'<p>Graph-Leseadapter in privater Konfiguration aktiviert; '.V::e($s->graph->mappingCount()).' Postfachzuordnung(en). Verbindungsfehler sperren betroffene Zeitfenster. Live-Abnahme erforderlich.</p>'):'<p>Graph-Leseadapter nicht konfiguriert. Externe Belegung kann manuell als Sperre erfasst werden.</p>').'<p>Outlook-/Teams-Einladungsdaten können vorbereitet werden; externe Schreibzugriffe sind gesperrt. SMTP: separater TLS-Testadapter für ein freigegebenes Testpostfach per CLI, kein Versand aus dem Portal.</p>')),
            'audit'=>$this->list('Protokoll',['Zeit (UTC)','Benutzer','Ereignis','Objekt','ID'],array_map([self::class,'plain'],$s->rows('SELECT a.created_at,COALESCE(u.email,\'Öffentlich/System\'),a.event_code,a.entity_type,a.entity_id FROM audit_events a LEFT JOIN users u ON a.actor_id=u.id WHERE u.organization_id=? OR a.actor_id IS NULL ORDER BY a.id DESC LIMIT 200',[$org]))),
            'account'=>AccountSecurityView::account($s),
        };
        return V::shell(self::PAGES[$p][0],$h,$s,$this->nav(),$p,$message,$error);
    }
    private function dashboard(string $page):string {
        $h='<div class="grid">';foreach($this->counts() as $title=>$n)$h.=V::panel($title,'<div class="metric">'.V::e($n).'</div>');$h.='</div>';
        if($this->s->role('administrator')&&!$this->s->enabled('consultations'))$h.=V::panel('Einrichtung','<p>Aktivieren Sie die benötigten Module, legen Sie Berater und Sprechstundentypen an und veröffentlichen Sie anschließend eine Landingpage.</p><a class="button" href="?page=modules">Module einrichten</a>');
        return $h;
    }
    private function organization():string{
        $o=$this->s->organization();$b=Organization::settings($this->s->db,$this->s->org);
        return V::panel('Corporate Design','<p>Farben, Typografie, Header, Footer und Designvorlagen zentral konfigurieren.</p><a class="button" href="?page=theme">Landingpage-Designer öffnen</a> <a class="button" href="?page=portal_design">Portal-Design &amp; Farbprofile</a>').V::panel('Stammdaten',V::form('organization',V::field('name','Organisationsname',$o['name']).V::field('timezone','IANA-Zeitzone',$o['timezone'])))
        .V::panel('Organisationslogo',PortalImages::form($this->s,'organization_logo',$this->s->org,'Logo')).V::panel('Erscheinungsbild',V::form('branding',V::field('brand_name','Anzeigename',$b['brand_name']??$o['name']).V::field('primary_color','Primärfarbe',$b['primary_color']??'#1769d2','color').V::field('secondary_color','Sidebarfarbe',$b['secondary_color']??'#0b1f38','color').V::select('theme','Darstellung',['system'=>'System','light'=>'Hell','dark'=>'Dunkel'],$b['theme']??'system').V::select('density','Dichte',['comfortable'=>'Komfortabel','compact'=>'Kompakt'],$b['density']??'comfortable')));
    }
    private function modules():string{
        $s=$this->s;$values=array_column($s->rows('SELECT module_code,enabled FROM organization_modules WHERE organization_id=?',[$s->org]),'enabled','module_code');$f='';
        $names=['consultations'=>'Sprechstunden','appointments'=>'Buchungen','contacts'=>'Kontakte','questions'=>'Fragen','calendar'=>'Kalender / Arbeitszeiten','reminders'=>'Erinnerungen (Testmodus)','integrations'=>'Integrationen (Graph-Lesezugriff)','reports'=>'Auswertungen'];
        foreach(PortalStore::MODULES as $m)$f.='<label class="check"><input type="checkbox" name="modules[]" value="'.V::e($m).'"'.(!empty($values[$m])?' checked':'').'>'.V::e($names[$m]).' · '.($s->enabled($m)?'aktiv':'inaktiv / Abhängigkeit fehlt').'</label>';
        return V::panel('Module konfigurieren','<p>Deaktivierung erhält bestehende Daten. Abhängige Module bleiben bis zur Aktivierung der Voraussetzungen gesperrt.</p>'.V::form('modules',$f));
    }
    private function users():string{
        $roles=['administrator'=>'Administrator','advisor'=>'Berater','editor'=>'Redaktion','viewer'=>'Auswertung'];
        $h=V::panel('Benutzer anlegen',V::form('user_create',V::field('email','Login-E-Mail','','email').V::field('password','Initialpasswort (14–72 Byte)','','password').V::select('role','Rolle',$roles)));
        $rows=[];foreach(Users::list($this->s->db,$this->s->org) as $r){$id=(int)$r['id'];$rs=PortalAuth::roles($this->s->db,$id,false);
            $actions=$id===$this->s->actor()?'Eigenes Konto':V::form('user_active','',$r['active']?'Deaktivieren':'Aktivieren',['id'=>$id,'active'=>$r['active']?0:1],(bool)$r['active']).V::form('user_role',V::select('role','Rolle',$roles,$rs[0]??''),'Rolle setzen',['id'=>$id]);
            if($id!==$this->s->actor()&&$r['active'])$actions.='<p><a href="?reset_user='.$id.'">Wiederherstellungscode ausstellen</a></p>';
            $rows[]=[V::e($r['email']),V::e(implode(', ',$rs)),V::badge($r['active']?'Aktiv':'Inaktiv'),V::badge(AccountSecurity::enabled($this->s->db,$id)?'Aktiv':'Nicht eingerichtet'),$actions];}
        return $h.$this->list('Benutzer',['E-Mail','Rollen','Status','Mehrfaktor','Aktion'],$rows);
    }
    private function typePage():string {
        $s=$this->s;$h=V::panel('Sprechstundentyp anlegen',V::form('type_create',V::field('name','Bezeichnung').V::field('duration','Dauer (Minuten)','30','number')));
        
        $rows=[];foreach(ConsultationTypes::list($s->db,$s->org) as $r)$rows[]=[V::e($r['name']),V::e($r['duration_minutes']),V::badge($r['active']?'Aktiv':'Archiviert'),V::form('type_update',V::field('name','Name',$r['name']).V::field('duration','Minuten',(string)$r['duration_minutes'],'number'), 'Ändern',['id'=>$r['id']]).($s->role('administrator')?V::form('offer_duplicate',V::field('name','Name der Kopie',$r['name'].' – Kopie'),'Duplizieren',['id'=>$r['id']]).V::form('offer_delete','','Angebot löschen',['id'=>$r['id']],true):V::form('type_delete','','Löschen',['id'=>$r['id']],true)).V::form('type_active','',$r['active']?'Archivieren':'Aktivieren',['id'=>$r['id'],'active'=>$r['active']?0:1],(bool)$r['active'])];
        $h.=$this->list('Sprechstundentypen',['Name','Minuten','Status','Aktion'],$rows);
        $policy=new BookingPolicy($s);$policies='';
        foreach(ConsultationTypes::list($s->db,$s->org,true) as $t){
            $p=$policy->get((int)$t['id']);
            $policies.=V::panel($t['name'],V::form('type_policy',
                V::field('lead_hours','Buchungsvorlauf (0–168 Stunden)',(string)$p['lead_hours'],'number').
                V::field('horizon_days','Buchungshorizont (1–90 Tage)',(string)$p['horizon_days'],'number').
                V::field('buffer_minutes','Nachlauf pro neuem Termin (0–120 Min.)',(string)$p['buffer_minutes'],'number').
                V::field('reminder_hours','Erinnerung vorher (0 = aus; max. 168 Std.)',(string)$p['reminder_hours'],'number'),'Speichern',['id'=>$t['id']]));
        }
        if($policies)$h.=V::panel('Buchungsregeln','<p>Vorlauf und Horizont gelten sofort für öffentliche Buchungen. Nachlauf wird bei neuen Terminen festgeschrieben. Erinnerungsregeln gelten für neue oder verschobene Buchungen; bereits vorbereitete Nachrichten bleiben unverändert.</p>'.$policies);

        $topics=$s->rows('SELECT id,name,active FROM consultation_topics WHERE organization_id=? ORDER BY name',[$s->org]);
        $h.=V::panel('Beratungsthema anlegen',V::form('topic_create',V::field('name','Thema')));
        $h.=$this->list('Themen',['Thema','Status','Aktion'],array_map(fn($r)=>[V::e($r['name']),V::badge($r['active']?'Aktiv':'Archiviert'),V::form('topic_update',V::field('name','Thema',$r['name']),'Speichern',['id'=>$r['id']]).V::form('topic_delete','','Löschen',['id'=>$r['id']],true).V::form('topic_active','',$r['active']?'Archivieren':'Aktivieren',['id'=>$r['id'],'active'=>$r['active']?0:1],(bool)$r['active'])],$topics));
        $h.=V::panel('Thema zuordnen',V::form('topic_link',V::select('type','Sprechstundentyp',$this->types()).V::select('topic','Thema',V::options(array_filter($topics,fn($r)=>$r['active'])))));
        $links=$s->rows('SELECT t.name type_name,c.name topic_name,t.id type_id,c.id topic_id FROM type_topics x JOIN consultation_types t ON t.id=x.type_id JOIN consultation_topics c ON c.id=x.topic_id WHERE t.organization_id=? AND c.organization_id=? ORDER BY t.name,c.name',[$s->org,$s->org]);
        return $h.$this->list('Zuordnungen',['Typ','Thema','Aktion'],array_map(fn($r)=>[V::e($r['type_name']),V::e($r['topic_name']),V::form('topic_unlink','','Entfernen',['type'=>$r['type_id'],'topic'=>$r['topic_id']],true)],$links));
    }
    private function landing(array $filters=[]):string{
        $s=$this->s;$h='';$edit=isset($filters['edit'])?PortalStore::positive($filters['edit']):0;$rows=[];
        foreach(ConsultationTypes::list($s->db,$s->org,true) as $t){
            $r=$s->one('SELECT draft_json,published_json FROM landing_pages WHERE type_id=?',[$t['id']]);
            $d=$r?json_decode($r['draft_json'],true,16,JSON_THROW_ON_ERROR):[];
            $host=isset($d['open'])?OpenConsultation::host($s,(int)$d['open']['host'],false):null;
            $id=(int)$t['id'];$rows[]=[V::e($t['name']),V::e($host['public_name']??'–'),V::badge(!empty($r['published_json'])?'Veröffentlicht':'Entwurf'),'<div class="inline-actions"><a class="button" href="?page=landing&amp;edit='.$id.'#landing-edit">Bearbeiten</a>'.($r?'<a class="button" href="?preview='.$id.'">Vorschau</a>':'').($r&&$s->role('administrator')?'<a class="button" href="?page=theme&amp;theme_type='.$id.'">Design</a>':'').'</div>'];
        }
        $h=$this->list('Landingpages verwalten',['Angebot','Gastgeber','Status','Aktionen'],$rows);
        if($edit)$s->type($edit,true);
        foreach(ConsultationTypes::list($s->db,$s->org,true) as $t){
            $r=$s->one('SELECT draft_json,published_json,published_at FROM landing_pages WHERE type_id=?',[$t['id']]);
            $d=$r?json_decode($r['draft_json'],true,16,JSON_THROW_ON_ERROR):[];
            $fields=V::field('title','Überschrift',$d['title']??$t['name']).V::field('lead','Unterüberschrift',$d['lead']??'Stellen Sie Ihre Fragen – wir nehmen uns Zeit für Sie.','text',false).V::area('intro','Einleitung',$d['intro']??'').V::field('claim','Abschließender Leitsatz',$d['claim']??'Kostenlos, unverbindlich und ohne Anmeldung.','text',false).V::field('privacy','Datenschutz (HTTPS)',$d['privacy']??'','url').V::field('imprint','Impressum (HTTPS)',$d['imprint']??'','url');
            $fields.=LandingReference::fields($d);
            $ordered=$r?LandingSections::get($d):['appointment','advisors','questions'];$fields.='<p class="form-wide">Reihenfolge der öffentlichen Module. Nicht benötigte Positionen auf „Ausblenden“ setzen. Jedes Modul höchstens einmal.</p>';
            for($i=0;$i<count(LandingSections::LABELS);$i++)$fields.=V::select('section_'.$i,'Position '.($i+1),['none'=>'Ausblenden']+LandingSections::LABELS,$ordered[$i]??'none');
            if($s->role('administrator'))$fields.=OpenConsultation::fields($s,$d);
            $fields.='<label class="check"><input type="checkbox" name="publish" value="1"> Entwurf jetzt veröffentlichen</label>';
            $links=$r&&$r['published_json']?'<p>Veröffentlicht: '.V::e($r['published_at']).' UTC · <a href="?public='.$t['id'].'">Öffentliche Seite</a></p>'.V::form('landing_unpublish','','Veröffentlichung zurücknehmen',['id'=>$t['id']],true):'<p>Entwurf / nicht veröffentlicht</p>';
            if($r){
                $links.='<p><a href="?preview='.$t['id'].'">Entwurf ansehen</a></p>';
                if($s->role('administrator'))$links.='<p><a href="?page=theme&amp;theme_type='.$t['id'].'">Landingpage-Design bearbeiten</a> · '.(isset($d['design'])?'Individuelles Design':'Organisationsdesign').'</p>';
            }
            $versions=$s->rows('SELECT id,published_at FROM landing_versions WHERE organization_id=? AND type_id=? ORDER BY id DESC LIMIT 20',[$s->org,$t['id']]);
            if($versions)$links.='<details><summary>Veröffentlichte Versionen</summary>'.(!$s->role('administrator')?'<p>Redaktion stellt Inhalte wieder her; das aktuelle Design bleibt unverändert.</p>':'').V::table(['Version','Veröffentlicht (UTC)','Aktion'],array_map(fn($v)=>[V::e($v['id']),V::e($v['published_at']),V::form('landing_restore','','Als Entwurf übernehmen',['id'=>$t['id'],'version'=>$v['id']])],$versions)).'</details>';
            $h.=($edit===(int)$t['id']?'<div id="landing-edit">':'').V::panel($t['name'],$links.V::form('landing_save',$fields,'Speichern',['id'=>$t['id']])).($edit===(int)$t['id']?'</div>':'');
        }
        return $h?:V::panel('Landingpages','<p>Keine aktiven Sprechstundentypen.</p>');
    }
    public static function profilePermit(PortalStore $s,int $id):void {
        if(!$s->actor()||!empty($s->user['mfa_setup_required'])||(!$s->role('administrator')&&$s->actor()!==$id))throw new PortalDenied('Nur eigenes Profil.');
        if(!$s->one('SELECT id FROM users WHERE organization_id=? AND id=? AND active=1',[$s->org,$id])||!array_intersect(['administrator','advisor'],PortalAuth::roles($s->db,$id)))throw new PortalDenied('Öffentliches Beraterprofil nicht verfügbar.');
    }
    public static function profileFields(PortalStore $s,int $id,string $return='profiles'):string {
        self::profilePermit($s,$id);
        $p=$s->one('SELECT * FROM advisor_profiles WHERE user_id=?',[$id])??[];
        return V::form($return==='account'?'profile_self':'profile',V::field('name','Öffentlicher Name',$p['public_name']??'').V::field('email','Öffentliche Kontakt-E-Mail',$p['public_email']??'','email',false).V::field('phone','Öffentliches Telefon',$p['public_phone']??'','tel',false).'<label>Kurzprofil<textarea name="bio" rows="4">'.V::e($p['bio']??'').'</textarea></label><label class="check"><input type="checkbox" name="published" value="1"'.(!empty($p['published'])?' checked':'').'> Profil veröffentlichen</label>','Speichern',['id'=>$id]).LandingLayout::forms($s,$id,$return);
    }
    private function profiles():string{
        $h=$this->s->role('administrator')?V::panel('Berater anlegen',V::form('advisor_create',V::field('name','Name').V::field('email','Login-E-Mail','','email').V::field('password','Initialpasswort (14–72 Byte)','','password'))):'';$owners=$this->advisors();if($this->s->role('administrator'))$owners=[$this->s->actor()=>'Eigenes Profil']+$owners;
        foreach($owners as $id=>$name)$h.=V::panel($name,self::profileFields($this->s,(int)$id).'<div class="image-grid">'.PortalImages::form($this->s,'internal_avatar',(int)$id,'Profilbild','profiles').PortalImages::form($this->s,'public_avatar',(int)$id,'Landingpage-Avatar','profiles').'</div>');
        return $h?:V::panel('Profile','Keine Berater vorhanden.');
    }
    private function calendar(array $filters=[]):string{
        $s=$this->s;$adv=$this->advisors();$days=[1=>'Montag',2=>'Dienstag',3=>'Mittwoch',4=>'Donnerstag',5=>'Freitag',6=>'Samstag',7=>'Sonntag'];
        $date=$filters['week']??'';$filter=$filters['advisor_filter']??'0';if(!is_string($date)||!is_string($filter))throw new \InvalidArgumentException('Ungültiger Kalenderfilter.');
        $advisorFilter=$filter==='0'?0:PortalStore::positive($filter);
        $h=(new CalendarWorkspace($s))->render($date,$advisorFilter).V::panel('Arbeitszeiten',V::form('hours_add',V::select('advisor','Berater',$adv).V::select('weekday','Wochentag',$days).V::field('start','Beginn','09:00','time').V::field('end','Ende','17:00','time')));
        [$scope,$args]=$s->scope('h.advisor_id');
        $rows=$s->rows('SELECT h.*,COALESCE(p.public_name,u.email) name FROM working_hours h JOIN users u ON u.id=h.advisor_id LEFT JOIN advisor_profiles p ON p.user_id=u.id WHERE h.organization_id=?'.$scope.' ORDER BY name,weekday,start_time',[$s->org,...$args]);
        $h.=$this->list('Arbeitszeitfenster',['Berater','Tag','Beginn','Ende','Aktion'],array_map(fn($r)=>[V::e($r['name']),$days[$r['weekday']],V::e($r['start_time']),V::e($r['end_time']),V::form('hours_remove','','Entfernen',['id'=>$r['id']],true)],$rows));
        $h.=V::panel('Ausnahmen und Sperrzeiten',V::form('block_add',V::select('advisor','Geltungsbereich',($s->role('administrator')?[0=>'Ganze Organisation']:[])+$adv).V::select('kind','Art',['absence'=>'Abwesenheit','holiday'=>'Feiertag','break'=>'Pause','external'=>'Manuelle externe Belegung']).V::field('start','Beginn','','datetime-local').V::field('end','Ende','','datetime-local').V::field('label','Bezeichnung')));
        if($s->role('administrator'))$h.=V::panel('Feiertage importieren','<p>Eine Zeile pro Datum: JJJJ-MM-TT;Bezeichnung. Ganze lokale Kalendertage, maximal 100. Bei Terminkollision wird der gesamte Import zurückgesetzt.</p>'.V::form('holidays_import',V::area('holidays','Feiertagsliste')));
        [$scope,$args]=$s->role('administrator')?['',[]]:[' AND (b.advisor_id=? OR b.advisor_id IS NULL)',[$s->actor()]];
        $blocks=$s->rows('SELECT b.*,COALESCE(p.public_name,u.email,\'Alle\') name FROM calendar_blocks b LEFT JOIN users u ON u.id=b.advisor_id LEFT JOIN advisor_profiles p ON p.user_id=u.id WHERE b.organization_id=?'.$scope.' ORDER BY starts_at DESC LIMIT 300',[$s->org,...$args]);
        return $h.$this->list('Sperrzeiten',['Geltung','Beginn','Ende','Art','Bezeichnung','Aktion'],array_map(fn($r)=>[V::e($r['name']),V::e($s->display($r['starts_at'])),V::e($s->display($r['ends_at'])),V::e($r['kind']),V::e($r['label']),($s->role('administrator')||$r['advisor_id']!==null)?V::form('block_remove','','Entfernen',['id'=>$r['id']],true):'–'],$blocks));
    }
    private function bookings():string{
        $s=$this->s;$h='';
        if($s->enabled('calendar')){
            $f=V::select('type','Sprechstundentyp',$this->types()).V::select('advisor','Berater',$this->advisors()).V::field('start','Beginn','','datetime-local');
            $h.=V::panel('Einzeltermin erstellen',V::form('slot_create',$f));
            $h.=V::panel('Wiederkehrende Termine', '<p>Alle Termine der Serie werden gemeinsam gespeichert oder bei einem Konflikt vollständig zurückgesetzt.</p>'.V::form('series_create',$f.V::field('until','Bis einschließlich','','date').V::field('weeks','Intervall (Wochen)','1','number')));
        }
        if($s->enabled('calendar')){
            $h.=V::panel('Tagesraster erstellen',V::form('slots_generate',V::select('type','Sprechstundentyp',$this->types()).V::select('advisor','Berater',$this->advisors()).V::field('date','Datum','','date').V::field('from','Beginn','09:00','time').V::field('to','Ende','17:00','time').'<label class="check"><input type="checkbox" name="skip" value="1"> Konflikte überspringen, statt komplett abzubrechen</label>'));
            [$seriesScope,$seriesArgs]=$s->scope('x.advisor_id');
            $series=$s->rows("SELECT x.id,x.start_date,x.end_date,x.interval_weeks,t.name,COALESCE(p.public_name,u.email) advisor,SUM(CASE WHEN sl.status='open' AND sl.starts_at>UTC_TIMESTAMP() THEN 1 ELSE 0 END) future_open,SUM(CASE WHEN sl.status='booked' AND sl.starts_at>UTC_TIMESTAMP() THEN 1 ELSE 0 END) future_booked FROM session_series x JOIN consultation_types t ON t.id=x.type_id JOIN users u ON u.id=x.advisor_id LEFT JOIN advisor_profiles p ON p.user_id=u.id LEFT JOIN series_slots ss ON ss.series_id=x.id LEFT JOIN consultation_slots sl ON sl.id=ss.slot_id AND sl.organization_id=x.organization_id WHERE x.organization_id=?".$seriesScope." GROUP BY x.id,x.start_date,x.end_date,x.interval_weeks,t.name,advisor ORDER BY x.start_date DESC LIMIT 200",[$s->org,...$seriesArgs]);
            $h.=$this->list('Terminserien',['Typ','Berater','Von','Bis','Wochenintervall','Frei (zukünftig)','Gebucht (zukünftig)','Aktion'],array_map(fn($r)=>[V::e($r['name']),V::e($r['advisor']),V::e($r['start_date']),V::e($r['end_date']),V::e($r['interval_weeks']),V::e($r['future_open']),V::e($r['future_booked']),((int)$r['future_open']+(int)$r['future_booked'])?V::form('series_cancel',V::field('reason','Grund').'<label class="check"><input type="checkbox" name="include_booked" value="1"> Auch gebuchte Termine stornieren</label>','Zukünftige Serie stornieren',['id'=>$r['id']],true):'–'],$series));
        }
        [$scope,$args]=$s->scope('s.advisor_id');
        $rows=$s->rows("SELECT s.*,COALESCE(bf.minutes,0) buffer,t.name type_name,COALESCE(p.public_name,u.email) advisor,c.display_name,c.email,bc.reason,b.id booking_id FROM consultation_slots s LEFT JOIN slot_buffers bf ON bf.slot_id=s.id JOIN consultation_types t ON t.id=s.type_id JOIN users u ON u.id=s.advisor_id LEFT JOIN advisor_profiles p ON p.user_id=u.id LEFT JOIN bookings b ON b.slot_id=s.id LEFT JOIN contacts c ON c.id=b.contact_id AND c.organization_id=s.organization_id LEFT JOIN booking_cancellations bc ON bc.booking_id=b.id WHERE s.organization_id=?".$scope.' ORDER BY s.starts_at DESC LIMIT 500',[$s->org,...$args]);
        $data=[];foreach($rows as $r){
            $future=strtotime($r['starts_at'].' UTC')>time();$action=$r['status']!=='cancelled'&&$future?V::form('slot_cancel',V::field('reason','Grund'),'Stornieren',['id'=>$r['id']],true):V::e($r['reason']??'');
            if($s->role('administrator')&&$s->enabled('calendar')&&$r['status']!=='cancelled'&&strtotime($r['starts_at'].' UTC')>time())$action.=V::form('slot_transfer',V::select('advisor','Vertretung',$this->advisors()),'Übertragen',['id'=>$r['id']]);
            if($r['status']!=='cancelled'&&$future&&$s->enabled('calendar'))$action.=V::form('slot_reschedule',V::field('start','Neuer Beginn','','datetime-local'),'Termin verschieben',['id'=>$r['id']]);
            if($r['booking_id'])$action.='<p><a href="?calendar_export='.(int)$r['id'].'">Kalenderdatei (.ics)</a></p>';
            if($r['status']==='open'&&$s->enabled('contacts')&&$s->enabled('calendar')&&strtotime($r['starts_at'].' UTC')>time())$action.=V::form('book_internal',V::field('name','Kontaktname').V::field('email','E-Mail','','email'),'Buchen',['id'=>$r['id'],'type'=>$r['type_id']]);
            $data[]=[V::e($s->display($r['starts_at'])),V::e($s->display($r['ends_at'])).((int)$r['buffer']?' <small>+ '.(int)$r['buffer'].' Min. Puffer</small>':''),V::e($r['type_name']),V::e($r['advisor']),V::badge($r['status']),$s->enabled('contacts')?V::e($r['display_name']??'').' '.V::e($r['email']??''):'–',$action];}
        $history=$s->rows('SELECT h.slot_id,h.change_kind,h.old_starts_at,h.new_starts_at,COALESCE(op.public_name,ou.email) old_advisor,COALESCE(np.public_name,nu.email) new_advisor,h.created_at FROM slot_revisions h JOIN consultation_slots s ON s.id=h.slot_id AND s.organization_id=h.organization_id JOIN users ou ON ou.id=h.old_advisor_id JOIN users nu ON nu.id=h.new_advisor_id LEFT JOIN advisor_profiles op ON op.user_id=ou.id LEFT JOIN advisor_profiles np ON np.user_id=nu.id WHERE h.organization_id=?'.$scope.' ORDER BY h.id DESC LIMIT 200',[$s->org,...$args]);
        return $h.$this->list('Termine und Buchungen',['Beginn','Ende','Typ','Berater','Status','Kontakt','Aktion'],$data).$this->list('Terminänderungen',['Termin-ID','Änderung','Alter Beginn (UTC)','Neuer Beginn (UTC)','Bisheriger Berater','Neuer Berater','Geändert (UTC)'],array_map(fn($r)=>self::plain($s->role('administrator')?$r:array_replace($r,['old_advisor'=>str_contains($r['old_advisor'],'@')?'Beratungsteam':$r['old_advisor'],'new_advisor'=>str_contains($r['new_advisor'],'@')?'Beratungsteam':$r['new_advisor']])),$history));
    }
    private function questions():string{
        $s=$this->s;[$scope,$args]=$s->scope('a.advisor_id');
        $rows=$s->rows('SELECT q.*,c.display_name,c.email,t.name type_name,a.advisor_id FROM questions q JOIN contacts c ON c.id=q.contact_id AND c.organization_id=q.organization_id JOIN consultation_types t ON t.id=q.type_id LEFT JOIN question_assignments a ON a.question_id=q.id WHERE q.organization_id=?'.$scope.' ORDER BY q.id DESC LIMIT 300',[$s->org,...$args]);
        return $this->list('Eingang',['Kontakt','Typ','Frage','Status','Aktion'],array_map(function($r)use($s){$f=V::select('status','Status',['open'=>'Offen','in_progress'=>'In Bearbeitung','closed'=>'Abgeschlossen'],$r['status']);if($s->role('administrator'))$f.=V::select('advisor','Zuweisung',[0=>'Unverändert']+$this->advisors(),$r['advisor_id']??0);
            return [V::e($r['display_name']).'<br>'.V::e($r['email']),V::e($r['type_name']),'<strong>'.V::e($r['subject']).'</strong><div class="prewrap">'.V::e($r['body']).'</div><p><a href="?question_detail='.(int)$r['id'].'">Frage bearbeiten</a></p>',V::badge($r['status']),V::form('question',$f,'Speichern',['id'=>$r['id']])];},$rows));
    }
    private function contacts(array $filters=[]):string{
        $s=$this->s;$q=$filters['q']??'';if(!is_string($q))throw new \InvalidArgumentException('Ungültige Suche.');$q=PortalStore::text($q,190,false);$query=$q!==''?' AND (LOCATE(?,c.display_name)>0 OR LOCATE(?,c.email)>0)':'';
        $rows=$s->rows('SELECT c.id,c.display_name,c.email,a.archived_at,(SELECT COUNT(*) FROM bookings b JOIN consultation_slots sl ON sl.id=b.slot_id WHERE b.contact_id=c.id AND sl.organization_id=c.organization_id) bookings,(SELECT COUNT(*) FROM questions q WHERE q.contact_id=c.id AND q.organization_id=c.organization_id) questions FROM contacts c LEFT JOIN contact_archives a ON a.contact_id=c.id WHERE c.organization_id=?'.$query.' ORDER BY c.display_name LIMIT 500',[$s->org,...($q!==''?[$q,$q]:[])]);
        $active=[];$archived=[];
        foreach($rows as $r){
            $base=[V::e($r['display_name']),V::e($r['email']),V::e($r['bookings']),V::e($r['questions'])];
            if($r['archived_at']!==null)$archived[]=[...$base,V::e($r['archived_at']),V::form('contact_restore','','Reaktivieren',['id'=>$r['id']])];
            else $active[]=[...$base,V::form('contact_rename',V::field('name','Name',$r['display_name']),'Speichern',['id'=>$r['id']]).V::form('contact_archive','','Archivieren',['id'=>$r['id']],true)];
        }
        return ($q!==''?V::panel('Suchergebnisse','<p>Suche: '.V::e($q).' · '.count($rows).' Treffer · <a href="?page=contacts">Suche zurücksetzen</a></p>'):'').V::panel('Kontakt anlegen',V::form('contact_create',V::field('name','Name').V::field('email','E-Mail','','email')).'<a href="?export=contacts">Aktive Kontakte als CSV exportieren</a>')
        .$this->list('Aktive Kontakte',['Name','E-Mail','Buchungen','Fragen','Aktion'],$active)
        .$this->list('Archivierte Kontakte',['Name','E-Mail','Buchungen','Fragen','Archiviert (UTC)','Aktion'],$archived);
    }
    private function reminders():string{
        $h=(new WorkerMonitor($this->s))->render().V::panel('Testwarteschlange','<p>Es werden keine Nachrichten versendet. Fällige Einträge werden als Mail- und Kalenderentwurf gerendert. Kein Versand, begrenzte automatische Wiederholungen bei Renderfehlern.</p>'.V::form('jobs_test','','Fällige Jobs im Testmodus verarbeiten'));
        $subs=$this->s->rows('SELECT r.id,c.display_name,c.email,t.name,r.status,r.consent_at FROM reminder_subscriptions r JOIN contacts c ON c.id=r.contact_id JOIN consultation_types t ON t.id=r.type_id WHERE c.organization_id=? ORDER BY r.id DESC LIMIT 300',[$this->s->org]);
        $h.=$this->list('Separate Terminankündigungs-Einwilligungen',['Kontakt','E-Mail','Typ','Status','Bestätigt (UTC)','Aktion'],array_map(fn($r)=>[V::e($r['display_name']),V::e($r['email']),V::e($r['name']),V::badge($r['status']),V::e($r['consent_at']),($r['status']!=='revoked'?V::form('subscription_revoke','','Widerrufen',['id'=>$r['id']],true):'–').(in_array($r['status'],['active','paused'],true)?V::form('subscription_pause','',$r['status']==='active'?'Pausieren':'Fortsetzen',['id'=>$r['id'],'paused'=>$r['status']==='active'?1:0]):'')],$subs));
        $jobs=$this->s->rows('SELECT j.id,j.booking_id,j.kind,j.due_at,j.state,j.processed_at,a.attempts,a.result,a.next_attempt_at,a.error_code,a.rendered_bytes FROM delivery_jobs j LEFT JOIN delivery_attempts a ON a.job_id=j.id WHERE j.organization_id=? ORDER BY j.id DESC LIMIT 300',[$this->s->org]);
        return $h.$this->list('Jobs',['Buchung','Art','Fällig (UTC)','Status','Versuche','Nächster Versuch (UTC)','Fehlercode','Größe','Aktion'],array_map(fn($r)=>[V::e($r['booking_id']),V::e($r['kind']),V::e($r['due_at']),V::badge($r['state']==='cancelled'?'cancelled':($r['result']??$r['state'])),V::e($r['attempts']??0),V::e($r['next_attempt_at']),V::e($r['error_code']),V::e($r['rendered_bytes']),'<a href="?mail_preview='.(int)$r['id'].'">Entwurf ansehen</a>'.($r['state']==='pending'&&$r['result']==='failed'?V::form('job_retry','','Wiederholen',['id'=>$r['id']]):'')],$jobs));
    }
    public function consentPage(string $purpose,string $result=''):string {
        if(!in_array($purpose,['confirm','revoke'],true))throw new \InvalidArgumentException('Ungültiger Vorgang.');
        $title=$purpose==='confirm'?'Terminankündigungen bestätigen':'Terminankündigungen abbestellen';
        $body=$result!==''?'<p class="notice">'.V::e($result).'</p>':'<p>Der Link allein ändert noch keine Einstellung. Bitte bestätigen Sie den Vorgang.</p>'.V::form('consent_'.$purpose,V::field('token','Bestätigungscode','','password'),$purpose==='confirm'?'Einwilligung bestätigen':'Einwilligung widerrufen');
        return V::shell($title,V::panel($title,$body),$this->s);
    }
    public function publicPage(int $type,bool $preview=false,string $message='',bool $designer=false):string {
        $s=$this->s;
        if($designer){
            $s->requireRole('administrator');
            if(!empty($s->user['mfa_setup_required']))throw new PortalDenied('Mehrfaktor-Anmeldung zuerst einrichten.');
            if($type){$this->guard('landing');$s->type($type,true);$r=$s->one('SELECT draft_json FROM landing_pages WHERE type_id=?',[$type])??throw new PortalDenied('Kein Entwurf.');$d=json_decode($r['draft_json'],true,16,JSON_THROW_ON_ERROR);}
            else $d=['title'=>'Offene KI-Sprechstunde','lead'=>'Sie haben Fragen zu KI? Wir nehmen uns Zeit für Sie.','intro'=>'Stellen Sie Ihre Fragen rund um künstliche Intelligenz – von den ersten Schritten über den Einsatz im Unternehmen bis hin zur Automatisierung von Prozessen. Auch Unsicherheiten und Bedenken haben hier ihren Platz.','claim'=>'Kostenlos, unverbindlich und ohne Anmeldung.','question_label'=>'Was möchten Sie über KI wissen?','join_label'=>'Zur KI-Sprechstunde','sections'=>['appointment','advisors','questions'],'privacy'=>'','imprint'=>''];
        }elseif($preview){$this->guard('landing');$s->type($type,true);$r=$s->one('SELECT draft_json FROM landing_pages WHERE type_id=?',[$type])??throw new PortalDenied('Kein Entwurf.');$d=json_decode($r['draft_json'],true,16,JSON_THROW_ON_ERROR);}
        else $d=$s->publicLanding($type);
        $h=$preview&&!$designer?'<div class="notice" role="status">Entwurf (nicht öffentlich) – keine Übermittlung möglich.</div>':'';
        // Verified R02 landing design, 16 December 2026: asymmetric blue hero, portrait and question-first form.
        $profiles=[];
        if(in_array('advisors',LandingSections::get($d),true)){
            $profiles=$s->rows("SELECT DISTINCT p.user_id,p.public_name,p.public_email,p.public_phone,p.bio FROM advisor_profiles p JOIN users u ON u.id=p.user_id AND u.active=1 JOIN user_roles ur ON ur.user_id=u.id JOIN roles r ON r.id=ur.role_id AND r.code='advisor' JOIN consultation_slots sl ON sl.advisor_id=u.id AND sl.organization_id=u.organization_id WHERE u.organization_id=? AND p.published=1 AND sl.type_id=? AND sl.status<>'cancelled' AND sl.ends_at>UTC_TIMESTAMP() ORDER BY p.public_name",[$s->org,$type]);
        }
        if(in_array('advisors',LandingSections::get($d),true)){
            $host=$d['open']['host']??($designer&&!$type?$s->actor():0);
            if($host&&($p=OpenConsultation::host($s,(int)$host,!$preview||!$s->role('administrator')))){
                if($p['public_name']!==null){$p['user_id']=$p['id'];$profiles=array_values(array_filter($profiles,fn($r)=>(int)$r['user_id']!==(int)$p['id']));array_unshift($profiles,$p);}
                elseif($designer&&PortalImages::exists($s,'public_avatar',(int)$host))array_unshift($profiles,['user_id'=>$host,'public_name'=>'Gastgeber','bio'=>'','public_phone'=>'','public_email'=>'']);
            }
        }
        $portrait='';$heroCaption='';$portraitOwner=0;$portraitProfile=null;
        $design=ThemeDesigner::effective($d,ThemeDesigner::global($s));
        // Assigned open-session host always wins. Otherwise retain the original first-avatar preference.
        $hostId=(int)($d['open']['host']??0);
        foreach($profiles as $p)if((int)$p['user_id']===$hostId){$portraitProfile=$p;break;}
        if(!$portraitProfile)foreach($profiles as $p)if(PortalImages::exists($s,'public_avatar',(int)$p['user_id'])){$portraitProfile=$p;break;}
        $portraitProfile??=$profiles[0]??null;
        $layout=LandingLayout::resolve($s,$design,(int)($portraitProfile['user_id']??0),$type);$design=$layout['design'];
        if($portraitProfile){
            $p=$portraitProfile;$owner=(int)$p['user_id'];$hasAvatar=PortalImages::exists($s,'public_avatar',$owner);
            if($hasAvatar||$designer||($design['nameplate_position']!=='original'&&$design['nameplate_position']!=='off')){
                if($hasAvatar||($design['nameplate_position']!=='original'&&$design['nameplate_position']!=='off'))$portraitOwner=$owner;
                $heroCaption='<div class="portrait-caption hero-nameplate"><strong>'.V::e($p['public_name']).'</strong><span>'.V::e($layout['label']!==''?$layout['label']:($d['host_caption']??'')).'</span></div>';
                $portrait='<div class="portrait-panel landing-portrait'.(!$hasAvatar?' no-avatar':'').'">'.($hasAvatar?'<img class="portrait-image" alt="'.V::e($p['public_name']).'" src="?image=public_avatar&amp;owner='.$owner.'">':'').'<div class="portrait-caption"><strong>'.V::e($p['public_name']).'</strong><span>'.V::e($layout['label']!==''?$layout['label']:($d['host_caption']??'')).'</span></div></div>';
            }
        }
        $eyebrow='';
        if(isset($d['open'])&&in_array('appointment',LandingSections::get($d),true)){
            $o=$d['open'];$weekday=['Montag','Dienstag','Mittwoch','Donnerstag','Freitag','Samstag','Sonntag'][(int)(new \DateTimeImmutable($o['first']))->format('N')-1];
            $eyebrow=($o['repeat']==='weekly'?'Jeden '.$weekday:'Einmaliger Termin').' · '.($o['format']==='online'?'Online':($o['format']==='hybrid'?'Hybrid':'Vor Ort'));
        }
        $title=V::e($d['title']);
        if(preg_match('/^(Offene[rns]?) (.+)$/u',$d['title'],$parts))$title='<span>'.V::e($parts[1]).'</span><span>'.V::e($parts[2]).'</span>';
        $appointment=in_array('appointment',LandingSections::get($d),true)?OpenConsultation::panel($s,$d,$preview,$type):'';
        $hero='<section class="landing-hero hero'.($portrait!==''?' has-portrait':'').'" aria-labelledby="headline"><div class="wrap hero-inner"><div class="hero-content">'.($eyebrow!==''?'<p class="eyebrow">'.V::e($eyebrow).'</p>':'').'<h1 id="headline">'.$title.'</h1>'.(!empty($d['lead'])?'<p class="lead">'.V::e($d['lead']).'</p>':'').'<p class="desc"><span class="hero-intro-text">'.nl2br(V::e($d['intro'])).'</span>'.(!empty($d['claim'])?' <strong class="hero-claim">'.V::e($d['claim']).'</strong>':'').'</p>'.($appointment!==''?'<div class="hero-appointment">'.$appointment.'</div>':'').'</div></div>'.$portrait.$heroCaption.'</section>';


        $topics=$s->rows('SELECT c.id,c.name FROM consultation_topics c JOIN type_topics x ON x.topic_id=c.id WHERE c.organization_id=? AND c.active=1 AND x.type_id=? ORDER BY c.name',[$s->org,$type]);
        $contact=V::field('name','Name').V::field('email','E-Mail','','email').'<label class="check"><input type="checkbox" name="privacy" value="1" required> Datenschutzhinweise zur Kenntnis genommen.</label>';
        foreach(LandingSections::get($d) as $section){
            if($section==='appointment'){
                // Appointment is part of the hero, as in R02.
            }elseif($section==='topics'){
                if($topics)$h.=V::panel('Beratungsthemen','<ul>'.implode('',array_map(fn($r)=>'<li>'.V::e($r['name']).'</li>',$topics)).'</ul>');
                elseif($preview)$h.=V::panel('Beratungsthemen','<p>Keine zugeordneten Themen.</p>');
            }elseif($section==='advisors'){
                foreach($profiles as $p)if((int)$p['user_id']!==$portraitOwner)$h.=V::panel($p['public_name'],(PortalImages::exists($s,'public_avatar',(int)$p['user_id'])?'<img class="preview-image" alt="Öffentlicher Avatar" src="?image=public_avatar&amp;owner='.(int)$p['user_id'].'">':'').'<div class="prewrap">'.V::e($p['bio']).'</div><p>'.V::e($p['public_email']).' '.V::e($p['public_phone']).'</p>');
                if($preview&&!$profiles)$h.=V::panel('Ihr Ansprechpartner','<p>Den gewünschten Gastgeber und öffentlichen Avatar im Profil hinterlegen.</p>');
            }elseif($section==='bookings'&&($designer||($s->enabled('appointments')&&$s->enabled('calendar')&&$s->enabled('contacts')))){
                if($preview){$h.=V::panel('Persönlichen Beratungstermin vereinbaren','<fieldset disabled class="landing-preview-fields">'.V::select('slot','Verfügbare Termine',[0=>'Termin auswählen']).$contact.'<button class="landing-cta">Termin buchen</button></fieldset>');continue;}
                $options=[];foreach($s->publicSlots($type) as $r)$options[$r['id']]=$s->display($r['starts_at']).' – '.$r['advisor'];
                $p=(new BookingPolicy($s))->get($type);$info='<p class="muted">Buchbar bis zu '.(int)$p['horizon_days'].' Tage im Voraus'.($p['lead_hours']?', mindestens '.(int)$p['lead_hours'].' Stunden Vorlauf':'').'.</p>';
                $h.=V::panel('Persönlichen Beratungstermin vereinbaren',$info.($options?V::form('public_book',V::select('slot','Verfügbare Termine ('.$s->organization()['timezone'].')',$options).$contact,'Verbindlich buchen',['type'=>$type]):'<p>Derzeit keine freien Termine.</p>'));
            }elseif($section==='reminders'&&($designer||$s->enabled('reminders'))){
                if($preview){$h.=V::panel('Erinnern Sie mich an die Sprechstunde','<fieldset disabled class="landing-preview-fields">'.$contact.'<button class="landing-cta">Einwilligung anfragen</button></fieldset>');continue;}
                $h.=V::panel('Erinnern Sie mich an die Sprechstunde','<p>Freiwillig und unabhängig von Buchung oder Frage. Im Staging wird keine Bestätigungsmail versendet; eine Anfrage bleibt unbestätigt. <a href="?consent=revoke">Einwilligung widerrufen</a>.</p>'.V::form('public_subscribe',$contact.'<label class="check"><input type="checkbox" name="consent" value="1" required> Ich möchte Terminankündigungen per E-Mail erhalten.</label>','Einwilligung anfragen',['type'=>$type]));
            }elseif($section==='questions'&&($designer||$s->enabled('questions'))){
                $topic=$topics?V::select('topic','Beratungsthema',[0=>'Ohne Zuordnung']+V::options($topics)):'';
                $h.=LandingReference::question($type,$d,$topic,$preview);
            }elseif($preview)$h.=V::panel(LandingSections::LABELS[$section],'<p>Organisationsmodul deaktiviert.</p>');
        }
        return V::shell($d['title'],$h,$s,[],'',$message,false,$design,['privacy'=>$d['privacy'],'imprint'=>$d['imprint']],($preview?'?preview=':'?public=').$type,$hero,['phone'=>$d['header_phone']??($profiles[0]['public_phone']??''),'email'=>$d['header_email']??($profiles[0]['public_email']??''),'site'=>$d['header_site']??'','address'=>$d['footer_address']??'','logo_tint'=>$d['logo_tint']??'original','layout_keys'=>$layout['keys']],$designer);
    }
    public function act(string $action,array $f):string {
        $s=$this->s;$org=$s->org;
        $str=static function(string $k)use($f):string{if(!is_string($f[$k]??''))throw new \InvalidArgumentException('Ungültige Eingabe.');return $f[$k]??'';};
        $i=static fn($k)=>PortalStore::positive($str($k));
        $bool=static function(string $k)use($str):bool{$v=$str($k);if(!in_array($v,['0','1'],true))throw new \InvalidArgumentException('Ungültiger Status.');return $v==='1';};
        $page=match($action){
            'modules'=>'modules','portal_design_save'=>'portal_design','organization','branding'=>'organization','user_create','user_active','user_role'=>'users',
            'offer_duplicate','offer_delete','type_create','type_update','type_active','type_delete','type_policy','topic_create','topic_update','topic_delete','topic_active','topic_link','topic_unlink'=>'types',
            'landing_save','landing_unpublish','landing_restore'=>'landing','advisor_create','profile','public_layout_admin'=>'profiles','profile_self','public_layout_self','personal_preferences'=>'account',
            'hours_add','hours_remove','block_add','block_remove','holidays_import'=>'calendar','slot_create','series_create','slot_cancel','slot_transfer','slot_reschedule','series_cancel','slots_generate','book_internal'=>'bookings',
            'question','question_note','question_answer'=>'questions','contact_create','contact_rename','contact_archive','contact_restore'=>'contacts','jobs_test','job_retry','subscription_revoke','subscription_pause'=>'reminders','password'=>'account',default=>throw new PortalDenied('Aktion nicht verfügbar.')
        };
        $this->guard($page);
        $s->mutationModule(self::PAGES[$page][1]?:null);
        try{switch($action){
            case 'modules':$values=$f['modules']??[];if(!is_array($values))throw new \InvalidArgumentException('Ungültige Module.');$s->setModules($values);break;
            case 'organization':$s->transaction(function()use($s,$org,$str){
                // Timezone changes cannot silently reinterpret working hours or booked intervals.
                if($str('timezone')!==$s->organization()['timezone']&&($s->one('SELECT id FROM working_hours WHERE organization_id=? LIMIT 1',[$org])||$s->one('SELECT id FROM calendar_blocks WHERE organization_id=? AND ends_at>UTC_TIMESTAMP() LIMIT 1',[$org])||$s->one("SELECT id FROM consultation_slots WHERE organization_id=? AND status<>'cancelled' AND ends_at>UTC_TIMESTAMP() LIMIT 1",[$org])))throw new \InvalidArgumentException('Vor Zeitzonenwechsel Arbeitszeiten, künftige Termine und Sperren bereinigen.');
                Organization::update($s->db,$org,$str('name'),$str('timezone'));$s->audit('organization.updated','organization',$org);});break;
            case 'portal_design_save':(new PortalDesignWorkspace($s))->save($f);break;
            case 'branding':$b=[];foreach(['brand_name','primary_color','secondary_color','theme','density'] as $k)$b[$k]=$str($k);$s->transaction(function()use($s,$org,$b){Organization::saveBranding($s->db,$org,$b);$s->audit('branding.updated','organization',$org);});break;
            case 'user_create':$s->transaction(function()use($s,$org,$str){$id=Users::create($s->db,$org,$str('email'),$str('password'),$str('role'));$s->audit('user.created','user',$id);});break;
            case 'user_active':$s->setUser($i('id'),$bool('active'));break;
            case 'user_role':$s->changeRole($i('id'),$str('role'));break;
            case 'offer_duplicate':OfferDemo::duplicate($s,$i('id'),$str('name'));break;
            case 'offer_delete':OfferDemo::delete($s,$i('id'));break;
            case 'type_create':$s->transaction(function()use($s,$org,$str,$i){$id=ConsultationTypes::create($s->db,$org,$str('name'),$i('duration'));$s->audit('type.created','type',$id);});break;
            case 'type_update':case 'type_active':$s->transaction(function()use($s,$org,$str,$i,$action,$bool){$id=$i('id');$s->type($id);if($action==='type_update')ConsultationTypes::update($s->db,$org,$id,$str('name'),$i('duration'));else ConsultationTypes::setActive($s->db,$org,$id,$bool('active'));$s->audit($action,'type',$id);});break;
            case 'type_delete':$s->transaction(function()use($s,$org,$i){
                $id=$i('id');$s->type($id);
                foreach(['consultation_slots','questions','session_series','reminder_subscriptions','landing_versions','landing_pages','type_topics'] as $table)
                    if($s->one('SELECT type_id FROM '.$table.' WHERE type_id=? LIMIT 1',[$id]))throw new \InvalidArgumentException('Verknüpften Sprechstundentyp archivieren statt löschen.');
                $s->run('DELETE FROM type_booking_policies WHERE type_id=?',[$id]);
                $s->run('DELETE FROM consultation_types WHERE id=? AND organization_id=?',[$id,$org]);$s->audit('type.deleted','type',$id);
            });break;
            case 'type_policy':$p=[];foreach(array_keys(BookingPolicy::DEFAULT) as $k)$p[$k]=$str($k);(new BookingPolicy($s))->save($i('id'),$p);break;
            case 'topic_create':$s->transaction(function()use($s,$org,$str){$s->run('INSERT INTO consultation_topics(organization_id,name) VALUES(?,?)',[$org,ContactInput::name($str('name'))]);$s->audit('topic.created','topic',$s->id());});break;
            case 'topic_update':case 'topic_delete':$s->transaction(function()use($s,$org,$str,$i,$action){
                $id=$i('id');
                if(!$s->one('SELECT id FROM consultation_topics WHERE organization_id=? AND id=?',[$org,$id]))throw new \InvalidArgumentException('Thema fehlt.');
                if($action==='topic_update')$s->run('UPDATE consultation_topics SET name=? WHERE organization_id=? AND id=?',[ContactInput::name($str('name')),$org,$id]);
                else{
                    if($s->one('SELECT topic_id FROM type_topics WHERE topic_id=? LIMIT 1',[$id])||$s->one('SELECT topic_id FROM question_topics WHERE topic_id=? LIMIT 1',[$id]))throw new \InvalidArgumentException('Verknüpftes Thema archivieren oder Zuordnung entfernen.');
                    $s->run('DELETE FROM consultation_topics WHERE organization_id=? AND id=?',[$org,$id]);
                }$s->audit($action,'topic',$id);
            });break;
            case 'topic_active':$s->transaction(function()use($s,$org,$bool,$i){$id=$i('id');if(!$s->one('SELECT id FROM consultation_topics WHERE organization_id=? AND id=?',[$org,$id]))throw new \InvalidArgumentException('Thema fehlt.');$s->run('UPDATE consultation_topics SET active=? WHERE organization_id=? AND id=?',[(int)$bool('active'),$org,$id]);$s->audit('topic.updated','topic',$id);});break;
            case 'topic_link':case 'topic_unlink':$s->transaction(function()use($s,$org,$i,$action){$t=$i('type');$c=$i('topic');$s->type($t,$action==='topic_link');if(!$s->one('SELECT id FROM consultation_topics WHERE organization_id=? AND id=?'.($action==='topic_link'?' AND active=1':''),[$org,$c]))throw new \InvalidArgumentException('Thema fehlt.');if($action==='topic_link')$s->run('INSERT INTO type_topics(type_id,topic_id) VALUES(?,?) ON DUPLICATE KEY UPDATE topic_id=VALUES(topic_id)',[$t,$c]);else $s->run('DELETE FROM type_topics WHERE type_id=? AND topic_id=?',[$t,$c]);$s->audit($action,'type',$t);});break;
            case 'landing_save':
                $sections=LandingSections::DEFAULT;if(array_key_exists('section_0',$f)){$sections=[];for($j=0;$j<count(LandingSections::LABELS);$j++)$sections[]=array_key_exists('section_'.$j,$f)?$str('section_'.$j):'none';}
                $draft=['title'=>$str('title'),'intro'=>$str('intro'),'lead'=>$str('lead'),'claim'=>$str('claim'),'privacy'=>$str('privacy'),'imprint'=>$str('imprint'),'sections'=>$sections];
                foreach(LandingReference::FIELDS as $key=>$label)if(array_key_exists($key,$f))$draft[$key]=$str($key);
                if($s->role('administrator')&&array_key_exists('open_host',$f)){
                    $draft['open_settings']=[];foreach(['enabled','host','first','last','start','end','repeat','format','place','link','exceptions'] as $k)$draft['open_settings'][$k]=$str('open_'.$k);
                }
                $s->saveLanding($i('id'),$draft,$str('publish')==='1');break;
            case 'landing_restore':$s->restoreLanding($i('id'),$i('version'));break;
            case 'landing_unpublish':$s->transaction(function()use($s,$i){$id=$i('id');$s->type($id);$previous=$s->one('SELECT published_json,published_at FROM landing_pages WHERE type_id=?',[$id]);if(!empty($previous['published_json'])&&!$s->one('SELECT id FROM landing_versions WHERE type_id=? AND organization_id=? LIMIT 1',[$id,$s->org]))$s->run('INSERT INTO landing_versions(type_id,organization_id,actor_id,published_json,published_at) VALUES(?,?,?,?,?)',[$id,$s->org,$s->actor(),$previous['published_json'],$previous['published_at']]);$s->run('UPDATE landing_pages SET published_json=NULL,published_at=NULL WHERE type_id=?',[$id]);$s->audit('landing.unpublished','type',$id);});break;
            case 'personal_preferences':PersonalPortal::save($s,['name'=>$str('name'),'mode'=>$str('mode'),'colors'=>$str('colors'),'density'=>$str('density'),'motion'=>$str('motion')==='1'?'1':'0']);break;
            case 'public_layout_admin':case 'public_layout_self':$id=$i('id');if($action==='public_layout_self'&&$id!==$s->actor())throw new PortalDenied('Nur eigenes Profil.');LandingLayout::save($s,$id,$str('offer')==='0'?0:$i('offer'),$f);break;
            case 'advisor_create':$s->requireRole('administrator');$s->transaction(function()use($s,$org,$str){$id=Users::create($s->db,$org,$str('email'),$str('password'),'advisor');$s->run('INSERT INTO advisor_profiles(user_id,public_name,bio) VALUES(?,?,?)',[$id,ContactInput::name($str('name')),'']);$s->audit('user.created','user',$id);});break;
            case 'profile':case 'profile_self':$s->transaction(function()use($s,$str,$i,$action){$id=$i('id');if($action==='profile_self'&&$id!==$s->actor())throw new PortalDenied('Nur eigenes Profil.');self::profilePermit($s,$id);$email=$str('email')!==''?ContactInput::email($str('email')):'';$s->run('INSERT INTO advisor_profiles(user_id,public_name,public_email,public_phone,bio,published) VALUES(?,?,?,?,?,?) ON DUPLICATE KEY UPDATE public_name=VALUES(public_name),public_email=VALUES(public_email),public_phone=VALUES(public_phone),bio=VALUES(bio),published=VALUES(published)',[$id,ContactInput::name($str('name')),$email,PortalStore::text($str('phone'),80,false),PortalStore::text($str('bio'),5000,false),(int)($str('published')==='1')]);$s->audit('profile.updated','user',$id);});break;
            case 'hours_add':$s->addHours($i('advisor'),$i('weekday'),$str('start'),$str('end'));break;
            case 'hours_remove':$s->removeHours($i('id'));break;
            case 'block_add':$s->addBlock($str('advisor')==='0'?null:$i('advisor'),$str('start'),$str('end'),$str('kind'),$str('label'));break;
            case 'block_remove':$s->removeBlock($i('id'));break;
            case 'holidays_import':$s->importHolidays($str('holidays'));break;
            case 'slot_create':$s->createSlot($i('type'),$i('advisor'),$str('start'));break;
            case 'series_create':$s->series($i('type'),$i('advisor'),$str('start'),$str('until'),$i('weeks'));break;
            case 'slots_generate':$s->generateDay($i('type'),$i('advisor'),$str('date'),$str('from'),$str('to'),$str('skip')==='1');break;
            case 'series_cancel':$s->cancelSeries($i('id'),$str('reason'),$str('include_booked')==='1');break;
            case 'slot_reschedule':$s->reschedule($i('id'),$str('start'));break;
            case 'slot_transfer':$s->transfer($i('id'),$i('advisor'));break;
            case 'slot_cancel':$s->cancelSlot($i('id'),$str('reason'));break;
            case 'book_internal':$s->book($i('type'),$i('id'),$str('email'),$str('name'),false);break;
            case 'question_note':(new QuestionWorkflow($s))->note($i('id'),$str('note'));break;
            case 'question_answer':(new QuestionWorkflow($s))->answer($i('id'),$str('answer'),$str('prepared')==='1');break;
            case 'contact_archive':(new ContactLifecycle($s))->archive($i('id'));break;
            case 'contact_restore':(new ContactLifecycle($s))->restore($i('id'));break;
            case 'question':$s->question($i('id'),$str('status'),in_array($str('advisor'),['','0'],true)?null:$i('advisor'));break;
            case 'contact_create':$s->transaction(function()use($s,$org,$str){$id=ContactLifecycle::findOrReactivate($s,$str('email'),$str('name'));$s->audit('contact.saved','contact',$id);});break;
            case 'contact_rename':$s->transaction(function()use($s,$org,$i,$str){$id=$i('id');if(!Contacts::find($s->db,$org,$id)||$s->one('SELECT contact_id FROM contact_archives WHERE contact_id=?',[$id]))throw new \InvalidArgumentException('Aktiver Kontakt fehlt.');Contacts::rename($s->db,$org,$id,$str('name'));$s->audit('contact.updated','contact',$id);});break;
            case 'subscription_revoke':(new ReminderConsent($s))->adminRevoke($i('id'));break;
            case 'job_retry':(new DeliveryQueue($s))->retry($i('id'));break;
            case 'subscription_pause':(new ReminderConsent($s))->setPaused($i('id'),$bool('paused'));break;
            case 'jobs_test':(new WorkerMonitor($s))->run('manual');break;
            case 'password':if($str('new')!==$str('confirm'))throw new \InvalidArgumentException('Passwörter stimmen nicht überein.');PortalAuth::password($s->db,$s->actor(),$str('old'),$str('new'),$str('second'),$s->user['session_version']??null);$s->audit('password.changed','user',$s->actor());break;
        }}finally{$s->mutationModule(null);}
        return $page;
    }
    public function questionDetail(int $id):string {
        $this->guard('questions');$w=new QuestionWorkflow($this->s);$q=$w->question($id);$draft=$w->draft($id);
        $h=V::panel($q['subject'],'<p>'.V::e($q['display_name']).' · '.V::e($q['email']).'</p><p>'.V::e($q['type_name']).' · '.V::e($q['topic_name']??'Ohne Thema').' '.V::badge($q['status']).'</p><div class="prewrap">'.V::e($q['body']).'</div>');
        $h.=V::panel('Interne Notizen',V::form('question_note',V::area('note','Notiz'),'Notiz hinzufügen',['id'=>$id]).V::table(['Zeit (UTC)','Bearbeiter','Notiz'],array_map(fn($r)=>[V::e($r['created_at']),V::e($r['actor_name']),'<div class="prewrap">'.V::e($r['note_body']).'</div>'],$w->notes($id))));
        $h.=V::panel('Antwort vorbereiten','<p>Interner Entwurf. Kein E-Mail-Versand und keine Veröffentlichung. '.V::badge($draft['state']??'draft').'</p>'.V::form('question_answer',V::area('answer','Antworttext',$draft['draft_body']??'').'<label class="check"><input type="checkbox" name="prepared" value="1"> Antwort bei diesem Speichervorgang zur späteren Zustellung vorbereiten</label>','Speichern',['id'=>$id]));
        return V::shell('Frage bearbeiten',$h.'<p><a href="?page=questions">Zurück zu Fragen</a></p>',$this->s,$this->nav(),'questions');
    }
    public function mailPreview(int $id):string {
        $this->guard('reminders');$m=(new DeliveryQueue($this->s))->preview($id);
        return V::shell('Nachrichtenentwurf',V::panel('Nur Vorschau – nicht versendet','<p><strong>Empfänger:</strong> '.V::e($m->to).'</p><p><strong>Betreff:</strong> '.V::e($m->subject).'</p><div class="prewrap">'.V::e($m->text).'</div>'.($m->calendar!==null?'<p><a href="?mail_ics='.$id.'">Kalenderanhang herunterladen</a></p>':'').'<p><a href="?page=reminders">Zurück zur Warteschlange</a></p>'),$this->s,$this->nav(),'reminders');
    }
    public function export():void{
        $this->guard('contacts');$s=$this->s;
        header('Content-Type: text/csv; charset=UTF-8');header('Content-Disposition: attachment; filename="kontakte.csv"');
        $out=fopen('php://output','wb');fwrite($out,"\xEF\xBB\xBF");fputcsv($out,['Name','E-Mail'],';','"','');
        foreach($s->rows('SELECT c.display_name,c.email FROM contacts c LEFT JOIN contact_archives a ON a.contact_id=c.id WHERE c.organization_id=? AND a.contact_id IS NULL ORDER BY c.display_name',[$s->org]) as $r)fputcsv($out,array_map(fn($v)=>preg_match('/^[\s]*[=+@-]|^[\t\r\n]/u',$v)?"'".$v:$v,$r),';','"','');
        fclose($out);
    }
}
