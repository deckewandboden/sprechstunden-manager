<?php
declare(strict_types=1);
namespace SprechstundenManager;
require_once __DIR__.'/PortalStore.php';
require_once __DIR__.'/PortalView.php';
require_once __DIR__.'/PortalTablePage.php';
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
require_once __DIR__.'/OpenSessionAttendance.php';
require_once __DIR__.'/PortalDesignWorkspace.php';
require_once __DIR__.'/MailWorkspace.php';
require_once __DIR__.'/GraphRecovery.php';
require_once __DIR__.'/PrivacyRetention.php';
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
        'types'=>['Sprechstundentypen','consultations',['administrator','editor']],
        'topics'=>['Beratungsthemen','consultations',['administrator','editor']],
        'landing'=>['Landingpages','consultations',['administrator','editor']],
        'landing_preview'=>['Landingpage – Vorschau','consultations',['administrator','editor']],
        'calendar'=>['Terminplanung & Kalender','consultations',['administrator','advisor']],
        'hours'=>['Arbeitszeiten','calendar',['administrator']],
        'absences'=>['Abwesenheiten','calendar',['administrator']],
        'organization_calendar'=>['Feiertage & Ferien','calendar',['administrator']],
        'my_hours'=>['Meine Arbeitszeiten','calendar',['administrator','advisor']],
        'my_absences'=>['Meine Abwesenheiten','calendar',['administrator','advisor']],
        'profiles'=>['Beraterprofile','consultations',['administrator','advisor']],
        'organization'=>['Organisation & Branding','',['administrator']],
        'theme'=>['Landingpage-Designer','',['administrator']],
        'portal_design'=>['Portal-Design & Farbprofile','',['administrator']],
        'configuration'=>['Konfiguration übertragen','',['administrator']],
        'users'=>['Benutzer & Rollen','',['administrator']],
        'modules'=>['Module','',['administrator']],
        'reminders'=>['Erinnerungen','reminders',['administrator']],
        'mail'=>['E-Mail-Versand','',['administrator']],
        'integrations'=>['Anbieter & Dienste','',['administrator']],
        'privacy'=>['Datenschutz & Aufbewahrung','',['administrator']],
        'audit'=>['Änderungsprotokoll','',['administrator']],
        'account'=>['Mein Konto','',['administrator','advisor','editor','viewer']]
    ];
    public function __construct(private PortalStore $s,private ?string $graphPath=null){}
    public function allowed(string $page):bool {if(!empty($this->s->user['mfa_setup_required'])&&$page!=='account')return false;if(!isset(self::PAGES[$page]))return false;if(in_array($page,['my_hours','my_absences'],true)&&!$this->s->role('advisor'))return false;[,$module,$roles]=self::PAGES[$page];return $this->s->role(...$roles)&&($module===''||$this->s->enabled($module));}
    public function guard(string $page):void{if(!$this->allowed($page))throw new PortalDenied('Keine Berechtigung oder Modul deaktiviert.');}
    public function nav():array {
        $groups=['Arbeitsbereich'=>['dashboard','sessions','bookings','calendar','my_hours','my_absences','questions','contacts','reports'],'Organisation / Stammdaten'=>['types','topics','landing','profiles','hours','absences','organization_calendar','organization','portal_design','configuration','users','modules','reminders','mail','integrations','audit','privacy'],'Konto'=>['account']];
        $out=[];foreach($groups as $g=>$pages)foreach($pages as $p)if($this->allowed($p)||($p==='reports'&&$this->s->role('administrator')&&empty($this->s->user['mfa_setup_required'])))$out[$g][$p]=self::PAGES[$p][0];return $out;
    }
    private static function plain(array $r):array{return array_map([V::class,'e'],array_values($r));}
    private function list(string $caption,array $headers,array $rows):string{return V::panel($caption,V::table($headers,$rows));}
    private function advisors():array {return V::options(array_values(array_filter($this->s->advisors(),fn($r)=>$this->s->role('administrator')||(int)$r['id']===$this->s->actor())));}
    private function types():array{return V::options(ConsultationTypes::list($this->s->db,$this->s->org,true));}
    private function counts():array{
        $s=$this->s;[$scope,$args]=$s->scope('s.advisor_id');$counts=[];
        if($this->allowed('bookings'))$counts['Zukünftige Termine']=$s->one("SELECT COUNT(*) n FROM consultation_slots s WHERE s.organization_id=? AND s.status<>'cancelled' AND s.starts_at>UTC_TIMESTAMP()".$scope,[$s->org,...$args])['n'];
        if($this->allowed('questions')){[$scope,$args]=$s->scope('a.advisor_id');$counts['Offene Fragen']=$s->one("SELECT COUNT(*) n FROM questions q LEFT JOIN question_assignments a ON a.question_id=q.id WHERE q.organization_id=? AND q.status<>'closed'".$scope,[$s->org,...$args])['n'];}
        if($this->allowed('contacts'))$counts['Kontakte']=$s->one('SELECT COUNT(*) n FROM contacts WHERE organization_id=? AND id NOT IN (SELECT contact_id FROM privacy_history_contacts)',[$s->org])['n'];
        if($this->allowed('reports')&&$s->enabled('appointments'))$counts['Buchungen gesamt']=$s->one('SELECT COUNT(*) n FROM bookings b JOIN consultation_slots s ON s.id=b.slot_id WHERE s.organization_id=?',[$s->org])['n'];
        return $counts;
    }
    public function page(string $p,string $message='',bool $error=false,array $filters=[]):string {
        $s=$this->s;
        if($p==='reports'&&!$s->enabled('reports')&&$s->role('administrator')&&empty($s->user['mfa_setup_required'])){
            $installed=$s->one("SELECT module_code FROM organization_modules WHERE organization_id=? AND module_code='reports'",[$s->org]);
            $action=$installed?V::form('module_toggle','','Auswertungen aktivieren',['module'=>'reports','enabled'=>1,'return_report'=>1]):V::form('module_add','','Auswertungen hinzufügen',['module'=>'reports','return_report'=>1]);
            return V::shell('Auswertungen',V::panel('Auswertungen aktivieren','<p>Das Modul ist derzeit nicht aktiv. Nach der Aktivierung stehen die gespeicherten Sprechstunden- und Anwesenheitsdaten wieder zur Verfügung. Benötigte Module werden mit aktiviert.</p>',$action),$s,$this->nav(),$p,$message,$error);
        }
        $this->guard($p);
        if($p==='landing_preview')return isset($filters['id'])?$this->landingPreview($filters):$this->page('landing',$message,$error);
        $org=$s->org;$accountProfile=$p==='account'&&(($filters['section']??'')==='profile'||!empty($s->user['mfa_setup_required']));
        $emailAccounts=$p==='account'&&!$accountProfile&&($filters['section']??'')==='email';
        $connections=$p==='account'&&!$accountProfile&&($filters['section']??'')==='connections';
        $reporter=$p==='reports'?new Reporting($s):null;
        $planContext='';
        $h=match($p){
            'dashboard'=>$this->dashboard($p),
            'reports'=>$reporter->render($filters),
            'organization'=>$this->organization($filters),
            'theme'=>(new ThemeDesigner($s))->render($filters),
            'portal_design'=>(new PortalDesignWorkspace($s))->render(is_string($filters['profile']??'')?($filters['profile']??''):'',isset($filters['edit']),is_string($filters['edit']??null)?$filters['edit']:'',$error&&is_array($filters['palette_retry']??null)?$filters['palette_retry']:[]),
            'configuration'=>(new ConfigurationTransfer($s))->render(),
            'modules'=>$this->modules($filters),
            'users'=>$this->users($filters),
            'types'=>$this->typePage($filters),
            'topics'=>$this->topicsPage($filters),
            'landing'=>$this->landing($filters),
            'sessions','my_sessions'=>(new SessionWorkspace($s))->page($p==='my_sessions',$filters),
            'profiles'=>$this->profiles($filters),
            'calendar'=>$this->calendar($filters,$planContext),
            'hours','absences','organization_calendar','my_hours','my_absences'=>$this->calendarRecords($p,$filters),
            'bookings'=>$this->bookings($filters),
            'questions'=>$this->questions($filters),
            'contacts'=>$this->contacts($filters),
            'reminders'=>$this->reminders($filters),
            'mail'=>(new MailWorkspace($s))->render($filters),
            'integrations'=>(isset($filters['sync_kind'],$filters['sync_id'])?(new GraphRecovery($s))->editor(is_string($filters['sync_kind'])?$filters['sync_kind']:'',PortalStore::positive($filters['sync_id'])):($this->graphPath!==null?(new GraphSetup($s,$this->graphPath))->render(is_array($filters['graph_draft']??null)?$filters['graph_draft']:[],is_string($filters['graph_connection']??null)?$filters['graph_connection']:'',is_string($filters['graph_advisor']??null)?(int)$filters['graph_advisor']:0):V::panel('Microsoft Graph / SMTP',($s->graph?($s->graph->configurationError()?'<p class="notice error">Graph-Konfiguration ungültig oder cURL nicht verfügbar. Bei aktivem Integrationsmodul werden keine Termine als verfügbar angenommen. Korrigieren Sie die private Konfiguration oder deaktivieren Sie das Integrationsmodul.</p>':'<p>Graph-Leseadapter in privater Konfiguration aktiviert; '.V::e($s->graph->mappingCount()).' Postfachzuordnung(en). Verbindungsfehler sperren betroffene Zeitfenster. Live-Abnahme erforderlich.</p>'):'<p>Graph-Leseadapter nicht konfiguriert. Externe Belegung kann manuell als Sperre erfasst werden.</p>').'<p>Outlook-/Teams-Einladungsdaten können vorbereitet werden; externe Schreibzugriffe sind gesperrt. SMTP: separater TLS-Testadapter für ein freigegebenes Testpostfach per CLI, kein Versand aus dem Portal.</p>')) . (empty($filters['graph_connection'])?(new GraphRecovery($s))->render($filters):'')),
            'privacy'=>(new PrivacyRetention($s))->render($filters),
            'audit'=>$this->auditPage($filters),
            'account'=>$emailAccounts?(new PersonalMail($s))->renderMail($filters):($connections?(new PersonalConnections($s))->render(is_string($filters['room']??null)?$filters['room']:''):($accountProfile?AccountSecurityView::account($s,$filters['profile_retry']??[],$error&&is_array($filters['identity_retry']??null)?$filters['identity_retry']:[]).($this->graphPath!==null&&$s->role('administrator')&&empty($s->user['mfa_setup_required'])?(new GraphSetup($s,$this->graphPath))->render(is_array($filters['graph_draft']??null)?$filters['graph_draft']:[],is_string($filters['graph_connection']??null)?$filters['graph_connection']:'',$s->actor(),true,'account'):($s->role('advisor')?V::panel('Microsoft Graph','<p>Postfachzuordnung: '.V::badge($s->graph&&!$s->graph->configurationError()&&$s->graph->mapped($s->actor())?'Zugeordnet':'Nicht zugeordnet').'. Verwaltung durch die Administration.</p>'):'')):PersonalPortal::render($s))),
        };
        if($p==='integrations'&&empty($filters['graph_connection'])&&!isset($filters['sync_id'])){
            $mailPanel=(new PersonalMail($s))->providers($filters);
            $h=!empty($filters['mail_provider'])?$mailPanel:$h.(new PersonalConnections($s))->organization().$mailPanel;
        }
        if($p==='bookings'&&empty($filters['edit'])&&PortalExamples::available()&&$s->role('administrator')){
            $sampleView=self::bookingView($filters);
            if($sampleView!=='list'||($filters['mine']??null)==='1')
                $h.=(new PortalExamples($s))->bookingPreview($sampleView);
        }
        if(in_array($p,['my_hours','my_sessions','my_absences','integrations'],true)
            && empty($filters['edit']) && empty($filters['graph_connection']) && empty($filters['sync_kind'])
            && PortalExamples::available() && $s->role('administrator')){
            $h.=(new PortalExamples($s))->sample($p);
        }
        $headingActions='';
        $createAction=static function(string $page,string $label,string $edit='new',array $extra=[]):string{
            $url=V::e('?'.http_build_query(['page'=>$page,'edit'=>$edit]+$extra));
            $caption=V::e($label);
            return '<a class="button primary-action" href="'.$url.'" data-create-label aria-label="+ '.$caption.'">＋ '.$caption.'</a>';
        };
        if($p==='audit'){
            $mine=($filters['scope']??'')==='mine';
            $headingActions='<a class="button secondary-button" href="?page=audit&amp;scope=all"'.($mine?'':' aria-current="page"').'>Alle Aktivitäten</a><a class="button secondary-button" href="?page=audit&amp;scope=mine"'.($mine?' aria-current="page"':'').'>Meine Aktivitäten</a>';
        }
        if($p==='integrations'&&empty($filters['graph_connection'])&&!isset($filters['sync_id']))$headingActions='<a class="button primary-action" href="?page=profiles">Beraterprofile</a>';
        if(($p==='sessions'&&($s->role('administrator')||empty($filters['edit'])))||($p==='my_sessions'&&empty($filters['edit']))){
            $calendarFilter=$p==='my_sessions'?'&amp;advisor_filter='.$s->actor():'';
            $headingActions=$this->allowed('calendar')?'<a class="button secondary-button" href="?page=calendar'.$calendarFilter.'">Kalender</a>':'';
            if(in_array($p,['sessions','my_sessions'],true)&&$s->role('administrator'))$headingActions.='<a class="button primary-action dn-plan-action" href="?page=sessions&amp;edit=new'.($p==='my_sessions'?'&amp;from_view=my_sessions':'').'" aria-label="+ Sprechstunde planen">＋ Sprechstunde planen</a>';
        }
        if($p==='types'&&empty($filters['edit']))$headingActions=$createAction('types','Sprechstundentyp anlegen');
        if($p==='theme'&&!isset($filters['theme_type'])&&$s->enabled('consultations'))$headingActions=$createAction('landing','Landingpage anlegen','new',['from'=>'theme']);
        if($p==='landing'&&empty($filters['edit']))$headingActions=$createAction('landing','Landingpage anlegen');
        if($p==='profiles'&&$s->role('administrator')&&empty($filters['advisor'])&&empty($filters['edit']))$headingActions=$createAction('profiles','Berater anlegen');
        $newLabels=['topics'=>'Thema anlegen','users'=>'Benutzer anlegen','contacts'=>'Kontakt anlegen','portal_design'=>'Farbprofil anlegen'];
        if(isset($newLabels[$p])&&empty($filters['edit']))$headingActions=$createAction($p,$newLabels[$p]);
        if($p==='contacts'&&empty($filters['edit'])&&!isset($filters['contact']))$headingActions='<a class="button secondary-button" href="?export=contacts">CSV exportieren</a>'.$headingActions;
        if($p==='bookings'&&$s->enabled('calendar')&&(empty($filters['edit'])||$filters['edit']==='plan'||ctype_digit((string)$filters['edit'])))$headingActions=$s->enabled('contacts')?$createAction('bookings','Termin buchen','plan',self::bookingState($filters)):$createAction('bookings','Freies Zeitfenster','new',self::bookingState($filters));
        if($p==='calendar'&&$s->enabled('calendar')&&empty($filters['edit'])){
            $personal=!$s->role('administrator')||($filters['advisor_filter']??'')===(string)$s->actor();
            $headingActions='<a class="button secondary-button" href="?page='.($personal?'my_sessions':'sessions').'">Sprechstunden</a>'.($s->role('administrator')?'<a class="button primary-action dn-plan-action" href="?page=sessions&amp;edit=new'.$planContext.'" aria-label="+ Sprechstunde planen">＋ Sprechstunde planen</a>':'');
        }
        if(in_array($p,['hours','my_hours','absences','my_absences','organization_calendar'],true)&&empty($filters['edit'])){
            $headingActions=$createAction($p,(in_array($p,['hours','my_hours'],true)?'Arbeitszeit anlegen':($p==='organization_calendar'?'Feiertag anlegen':'Abwesenheit')));
            if(in_array($p,['hours','my_hours'],true))$headingActions=$createAction($p,'Arbeitszeitprofil','profile-new');
            if($p==='organization_calendar')$headingActions='';
        }
        if(($p==='contacts'&&isset($filters['contact']))||(!empty($filters['edit'])&&!($p==='sessions'&&$s->role('administrator'))&&!($p==='bookings'&&($filters['edit']==='plan'||ctype_digit((string)$filters['edit']))))||($p==='theme'&&array_key_exists('theme_type',$filters))||($p==='profiles'&&!empty($filters['advisor']))||($p==='integrations'&&(!empty($filters['graph_connection'])||isset($filters['sync_id']))))$headingActions='<a class="button secondary-button" href="?page='.($p==='landing'&&($filters['from']??'')==='theme'?'theme':$p).'">‹ Zur Übersicht</a>';
        if(in_array($p,['absences','my_absences'],true))$headingActions=$createAction($p,'Abwesenheit');
        if(in_array($p,['hours','my_hours'],true)&&is_string($filters['edit']??null)&&str_starts_with($filters['edit'],'profile-'))$headingActions=$createAction($p,'Arbeitszeitprofil','profile-new');
        if($p==='topics'&&!empty($filters['edit'])&&$filters['edit']!=='assign')$headingActions=$createAction('topics','Thema anlegen');
        if($p==='bookings'&&in_array($filters['edit']??'',['new','grid','series'],true)&&($origin=self::bookingState($filters)))
            $headingActions='<a class="button secondary-button" href="?page=bookings&amp;'.V::e(http_build_query($origin)).'">‹ Zur Übersicht</a>';
        if($p==='bookings'&&($filters['edit']??'')==='series'&&($filters['view']??$filters['scope']??'')==='series')$headingActions='<a class="button secondary-button" href="?page=bookings&amp;view=series">‹ Zur Übersicht</a>';
        if($p==='modules'&&empty($filters['edit']))$headingActions=$createAction('modules','Modul hinzufügen');
        if($p==='account'&&empty($s->user['mfa_setup_required']))$headingActions=$accountProfile?'':'<a class="button secondary-button" href="?page=account&amp;section=profile">Mein Konto</a><a class="button secondary-button" href="?page=dashboard">‹ Zurück</a>';
        $title=$p==='account'&&!$accountProfile?'Meine Einstellungen':self::PAGES[$p][0];
        if($p==='account'&&empty($s->user['mfa_setup_required'])){
            if($connections){
                $title='Meine Verbindungen';
                $headingActions=$s->role('administrator')?'<a class="button secondary-button" href="?page=users&amp;edit='.$s->actor().'#user-shortcuts">‹ Benutzer bearbeiten</a>':'<a class="button secondary-button" href="?page=account&amp;section=profile">‹ Profil</a>';
            }elseif($accountProfile){
                $h.=V::panel('Persönliche Verbindungen','<div class="profile-section-actions"><a class="button secondary-button" href="?page=account&amp;section=connections">Kalender und Besprechungsräume</a><a class="button secondary-button" href="?page=account&amp;section=email">E-Mail-Konten</a></div>');
            }
        }
        if($p==='landing'&&!empty($filters['edit']))$title=$filters['edit']==='new'?'Landingpage anlegen':'Landingpage bearbeiten';
        if($p==='theme'&&!empty($filters['theme_type']))$title='Landingpage bearbeiten';
        if($p==='profiles'&&(!empty($filters['advisor'])||!$s->role('administrator')))$title='Beraterprofil bearbeiten';
        elseif($p==='profiles'&&($filters['edit']??'')==='new')$title='Berater anlegen';
        $description=$p==='account'&&empty($s->user['mfa_setup_required'])?($accountProfile?'Persönliches Profil, Arbeitszeiten und Portal-Darstellung.':'Persönliche Darstellung – unabhängig von administrativen Organisationsrechten.'):null;
        if($emailAccounts){
            $title='Persönliche E-Mail-Konten';
            $description='E-Mail-Konten verbinden, testen und den Standardabsender festlegen.';
            $headingActions=$s->role('administrator')?'<a class="button secondary-button" href="?page=users&amp;edit='.$s->actor().'#user-shortcuts">‹ Benutzer bearbeiten</a>':'<a class="button secondary-button" href="?page=account&amp;section=profile">‹ Profil</a>';
        }elseif($connections&&empty($s->user['mfa_setup_required']))$headingActions='<a class="button secondary-button" href="?page=account&amp;section=email">E-Mail-Konten</a>'.$headingActions;
        if($connections)$description='Persönliche Räume, Kalenderzugriff und E-Mail-Versand.';
        if($p==='types'){
            $description='Bezeichnungen und Standarddauer verwalten.';
            if(!empty($filters['edit'])){$new=$filters['edit']==='new';$title=$new?'Sprechstundentyp anlegen':'Sprechstundentyp bearbeiten';$description=$new?'':$s->type(PortalStore::positive($filters['edit']))['name'];$headingActions='<a class="button secondary-button record-back" href="?page=types">‹ Zur Übersicht</a>';}
        }
        if($p==='topics'&&($filters['edit']??'')==='assign'&&!empty($filters['topic'])){
            $id=PortalStore::positive($filters['topic']);$record=$s->one('SELECT name FROM consultation_topics WHERE organization_id=? AND id=?',[$s->org,$id])??throw new \InvalidArgumentException('Beratungsthema nicht gefunden.');
            $title='Themenzuordnungen';$description=$record['name'];$headingActions='<a class="button secondary-button record-back" href="?page=topics&amp;edit='.$id.'&amp;topic_settings=1">‹ Zurück zum Beratungsthema</a>';
        }
        if($p==='audit')$description='Protokollierte Änderungen an operativen Vorgängen und Stammdaten.';
        if($p==='modules'&&($filters['edit']??'')==='new'){
            $title='Modul hinzufügen';$description='Verfügbare Module.';
            $headingActions='<a class="button secondary-button record-back" href="?page=modules">‹ Zur Übersicht</a>';
        }
        if($p==='hours')$description='Organisationsstandard und persönliche Arbeitszeitprofile.';
        if($p==='my_hours')$description='Meine Arbeitszeit und verfügbare Zeitfenster.';
        if(in_array($p,['absences','my_absences'],true)){$title=$p==='absences'?'Abwesenheiten & Vertretungen':'Meine Abwesenheiten & Vertretung';$description='Urlaub, Krankheit und sonstige Abwesenheit mit Vertretung.';}
        if($p==='profiles'&&($filters['edit']??'')==='new'){$description='';$headingActions='<a class="button secondary-button record-back" href="?page=profiles">‹ Zur Übersicht</a>';}
        if($p==='landing'&&!empty($filters['edit'])){
            $description=$filters['edit']==='new'?'':LandingReference::internalName(json_decode($s->landingRecord(PortalStore::positive($filters['edit']))['draft_json'],true,16,JSON_THROW_ON_ERROR));
            $headingActions='<a class="button secondary-button record-back" href="?page='.(($filters['from']??'')==='theme'?'theme':'landing').'">‹ Zur Übersicht</a>';
        }
        if($p==='profiles'&&$title==='Beraterprofil bearbeiten'){
            if($s->role('administrator'))$headingActions='<a class="button secondary-button advisor-back" href="?page=profiles">‹ Zur Übersicht</a>';
            $id=$s->role('administrator')?PortalStore::positive($filters['advisor']):$s->actor();
            $description=$s->one('SELECT public_name FROM advisor_profiles WHERE user_id=?',[$id])['public_name']??'';
        }
        if($p==='mail'&&empty($filters['edit']))$description='Erinnerungsvorlage und Versandzeitpunkt.';
        if($p==='theme'&&!array_key_exists('theme_type',$filters))$description='Systemstandard, Landingpage und Gastgeber.';
        if($p==='theme'&&array_key_exists('theme_type',$filters)&&empty($filters['theme_type'])){
            $title='Organisationsdesign bearbeiten';
            $headingActions='<a class="button secondary-button record-back" href="?page=organization">‹ Zurück zu den Unternehmensdaten</a>';
            $description='Standard für Landingpages, die das Organisationsdesign übernehmen.';
        }
        if($p==='theme'&&!empty($filters['theme_type'])){
            $doc=json_decode($s->landingRecord(PortalStore::positive($filters['theme_type']))['draft_json'],true,16,JSON_THROW_ON_ERROR);
            $description=LandingReference::internalName($doc);
            // The unchanged master returns both tabs of a landing record to
            // the same landingpage overview. Use the same heading component.
            $headingActions='<a class="button secondary-button record-back" href="?page=landing">‹ Zur Übersicht</a>';
        }
        if($p==='organization_calendar'&&empty($filters['edit']))$description='Zentraler Arbeitskalender · '.$this->calendarRegionLabel();
        if($reporter&&$reporter->detailTitle!==null){$title=$reporter->detailTitle;$description=$reporter->detailDescription;$headingActions=$reporter->detailActions;}
        return V::shell($title,$h,$s,$this->nav(),$p,$message,$error,headingActions:$headingActions,description:$description,navActive:($p==='theme'&&($filters['theme_type']??null)==='0')?'organization':null);
    }
    private function auditPage(array $filters):string {
        $s=$this->s;$mine=($filters['scope']??'')==='mine';
        $read=static fn(string $key):string=>is_string($filters[$key]??null)?trim($filters[$key]):'';
        $reset=$read('reset')==='1';$get=static fn(string $key):string=>$reset?'':$read($key);
        // Fixed SQL expressions, never raw column names or sort directions from a request.
        $columns=['a.created_at',"COALESCE(u.email,'Öffentlich/System')",'a.event_code','a.entity_type','a.entity_id'];
        $where=$mine?'a.organization_id=? AND a.actor_id=?':'a.organization_id=?';
        $args=$mine?[$s->org,$s->actor()]:[$s->org];
        $join=' FROM audit_events a LEFT JOIN users u ON a.actor_id=u.id AND u.organization_id=a.organization_id WHERE ';
        $total=(int)$s->one('SELECT COUNT(*) n'.$join.$where,$args)['n'];
        // Use the same organization and actor scope for the menu as for the results.
        $events=array_column($s->rows('SELECT DISTINCT a.event_code'.$join.$where,$args),'event_code');
        $event=!$reset&&is_array($filters['quick']??null)?($filters['quick'][2]??''):'';
        $selected=[];
        if(is_string($event)&&$event!==''&&in_array($event,$events,true)){
            $selected[2]=$event;$where.=' AND a.event_code=?';$args[]=$event;
        }
        $query=mb_substr($get('q'),0,250);$column=$get('column');$contains=mb_substr($get('contains'),0,250);
        if(!in_array($column,['0','1','2','3','4'],true))$column='';
        $like=static fn(string $value):string=>'%'.strtr($value,['!'=>'!!','%'=>'!%','_'=>'!_']).'%';
        // Normalize mixed textual, numeric and datetime columns explicitly; MariaDB
        // otherwise derives an incompatible collation for CONCAT_WS and LIKE.
        $searchColumns=array_map(static fn(string $expression):string=>'CONVERT('.$expression.' USING utf8mb4) COLLATE utf8mb4_unicode_ci',$columns);
        $pattern="CONVERT(? USING utf8mb4) COLLATE utf8mb4_unicode_ci";
        if($query!==''){$where.=" AND CONCAT_WS(' ', ".implode(', ',$searchColumns).") LIKE ".$pattern." ESCAPE '!'";$args[]=$like($query);}
        if($column!==''&&$contains!==''){$where.=" AND ".$searchColumns[(int)$column]." LIKE ".$pattern." ESCAPE '!'";$args[]=$like($contains);}
        $validDate=static function(string $date):bool{
            if(!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D',$date,$m))return false;
            return (int)$m[1]>=1000&&checkdate((int)$m[2],(int)$m[3],(int)$m[1]);
        };
        $from=$get('from');$to=$get('to');$error='';
        if($contains!==''&&$column==='')$error='Bitte wählen Sie für „Enthält“ eine Spalte aus.';
        if($event!==''&&!isset($selected[2]))$error='Dieses Ereignis ist nicht verfügbar. Bitte wählen Sie ein anderes Ereignis oder setzen Sie die Filter zurück.';
        if(($from!==''&&!$validDate($from))||($to!==''&&!$validDate($to))||($from!==''&&$to!==''&&$from>$to)){
            $error='Bitte einen gültigen Zeitraum eingeben. Das Bis-Datum darf nicht vor dem Von-Datum liegen.';if(!$validDate($from))$from='';
            if(!$validDate($to))$to='';
        }
        if($error!=='')$where.=' AND 1=0';
        if($from!==''){$where.=' AND a.created_at>=?';$args[]=$from.' 00:00:00';}
        if($to!==''){$where.=' AND a.created_at<=?';$args[]=$to.' 23:59:59';}
        $sort=$get('sort');if(!in_array($sort,['0','1','2','3','4'],true))$sort='0';
        $direction=$get('direction')==='asc'?'asc':'desc';
        if(preg_match('/^([0-4])\.(asc|desc)$/D',$get('order'),$order)){$sort=$order[1];$direction=$order[2];}
        $matched=(int)$s->one('SELECT COUNT(*) n'.$join.$where,$args)['n'];
        $size=50;$pages=max(1,(int)ceil($matched/$size));$current=max(1,min($pages,(int)$get('p')));$offset=($current-1)*$size;
        $rows=$s->rows('SELECT '.implode(',',$columns).$join.$where.' ORDER BY '.$columns[(int)$sort].' '.strtoupper($direction).', a.id DESC LIMIT '.$size.' OFFSET '.$offset,$args);
        $server=['id'=>'audit','quick'=>[2=>$events],'query'=>['quick'=>$selected,'page'=>'audit','scope'=>$mine?'mine':'','q'=>$query,'column'=>$column,'contains'=>$contains,'from'=>$from,'to'=>$to,'sort'=>$sort,'direction'=>$direction],'total'=>$total,'matched'=>$matched,'size'=>$size,'page'=>$current];
        return V::panel('Aktivitäten',($error!==''?'<p class="notice error" role="alert">'.V::e($error).'</p>':'').V::table(['Zeit (UTC)','Benutzer','Ereignis','Objekt','ID'],array_map([self::class,'plain'],$rows),$server));
    }
    private function dashboard(string $page):string {
        $s=$this->s;
        $canSessions=$this->allowed('sessions');$canBookings=$this->allowed('bookings');
        $canQuestions=$this->allowed('questions');$canContacts=$this->allowed('contacts');
        $admin=$s->role('administrator');
        $events=$canSessions?(new SessionWorkspace($s))->events():[];
        $now=new \DateTimeImmutable('now',new \DateTimeZone($s->organization()['timezone']));
        $future=array_values(array_filter($events,fn($e)=>!in_array($e['status'],['Archiviert','Gastgeber inaktiv','Abgesagt'],true)&&!$e['ended']));
        $next=$future[0]??null;
        $counts=$this->counts();
        $canBookingAggregate=isset($counts['Buchungen gesamt']);
        $booked=0;
        if($canBookings){[$scope,$args]=$s->scope('sl.advisor_id');$booked=(int)$s->one("SELECT COUNT(*) n FROM consultation_slots sl WHERE sl.organization_id=? AND sl.status='booked' AND sl.ends_at>UTC_TIMESTAMP()".$scope,[$s->org,...$args])['n'];}
        $kpi=static function(string $route,string $icon,string $label,string $value,string $sub,bool $available)use($admin):string{
            $content='<div class="kpi-icon" aria-hidden="true">'.$icon.'</div><div><span class="kpi-label">'.V::e($label).'</span><strong>'.V::e($available?$value:'–').'</strong><small>'.V::e($available?$sub:'Modul nicht verfügbar').'</small></div>';
            return $available?'<a class="kpi-card kpi-card-link dashboard-kpi-link" href="?page='.$route.'">'.$content.'</a>':($admin?'<a class="kpi-card kpi-card-link dashboard-kpi-link metric-unavailable" href="?page=modules">'.$content.'</a>':'<div class="kpi-card dashboard-kpi-link metric-unavailable">'.$content.'</div>');
        };
        $h='<div class="kpi-grid">'.
          $kpi('sessions','▦',!empty($next['ongoing'])?'Laufende Sprechstunde':'Nächste Sprechstunde',$next?SessionWorkspace::displayDate($next['date']):'–',$next?$next['name'].' · '.$next['start'].' – '.$next['end'].' Uhr':'Kein Termin',$canSessions).
          $kpi($canBookings?'bookings':'reports','▣','Beratungstermine',(string)($canBookings?$booked:($counts['Buchungen gesamt']??0)),$canBookings?'Bestätigt':'Buchungen gesamt',$canBookings||$canBookingAggregate).
          $kpi('questions','≡','Offene Fragen',(string)($counts['Offene Fragen']??0),'Vorab eingereicht',$canQuestions).
          $kpi('contacts','◎','Kontakte',(string)($counts['Kontakte']??0),'Erfasste Kontakte',$canContacts).'</div>';
        $disabled=static fn(string $title)=>V::panel($title,'<div class="dn-pad dn-muted">Für dieses Konto ist der Bereich nicht verfügbar.'.($admin?' <a href="?page=modules">Module verwalten</a>':'').'</div>');
        $link=static fn(string $route,string $caption)=>'<a class="button secondary-button" href="?page='.$route.'">'.V::e($caption).'</a>';
        $main='';
        if($canSessions)$main.=V::panel('Nächste Sprechstunden',SessionWorkspace::table(array_slice($future,0,5),$s,true),$link('sessions','Alle Sprechstunden'));
        else $main.=$disabled('Nächste Sprechstunden');
        if($canQuestions){
            [$scope,$args]=$s->scope('a.advisor_id');
            $rows=$s->rows("SELECT q.id,q.subject,q.status,t.name,c.display_name,COALESCE(p.public_name,u.email,'–') advisor FROM questions q JOIN consultation_types t ON t.id=q.type_id JOIN contacts c ON c.id=q.contact_id AND c.organization_id=q.organization_id LEFT JOIN question_assignments a ON a.question_id=q.id LEFT JOIN users u ON u.id=a.advisor_id LEFT JOIN advisor_profiles p ON p.user_id=u.id WHERE q.organization_id=? AND q.status<>'closed'".$scope.' ORDER BY q.id DESC LIMIT 20',[$s->org,...$args]);
            $main.=V::panel('Offene Fragen',V::table(['Sprechstundentyp','Kontakt','Frage','Zuständig','Status','Aktionen'],array_map(fn($r)=>[V::e($r['name']),V::e($r['display_name']),V::e($r['subject']),V::e($r['advisor']),V::badge($r['status']),'<a class="button" href="?question_detail='.(int)$r['id'].'">Öffnen</a>'],$rows)),$link('questions','Alle Fragen'));
        }else $main.=$disabled('Offene Fragen');
        if($canBookings){
            [$scope,$args]=$s->scope('sl.advisor_id');
            $rows=$s->rows("SELECT sl.id,sl.starts_at,sl.ends_at,sl.status,COALESCE(bd.topic_name,t.name) name,COALESCE(p.public_name,u.email) advisor FROM consultation_slots sl LEFT JOIN bookings b ON b.slot_id=sl.id LEFT JOIN booking_details bd ON bd.booking_id=b.id JOIN consultation_types t ON t.id=sl.type_id AND t.organization_id=sl.organization_id JOIN users u ON u.id=sl.advisor_id AND u.organization_id=sl.organization_id LEFT JOIN advisor_profiles p ON p.user_id=u.id WHERE sl.organization_id=? AND sl.status='booked' AND sl.ends_at>UTC_TIMESTAMP()".$scope.' ORDER BY sl.starts_at LIMIT 20',[$s->org,...$args]);
            $main.=V::panel('Beratungstermine',V::table(['Datum','Uhrzeit','Thema','Berater','Status','Aktionen'],array_map(fn($r)=>[V::e(substr($s->display($r['starts_at']),0,10)),V::e(substr($s->display($r['starts_at']),11,5)),V::e($r['name']),V::e($r['advisor']),'<span class="badge" data-status="booked">Bestätigt</span>','<a class="button" href="?page=bookings&amp;edit='.(int)$r['id'].'&amp;record=details">Details</a>'],$rows)),$link('bookings','Alle Termine'));
        }else $main.=$disabled('Beratungstermine');
        $format=$next?match($next['format']){'onsite'=>'Vor Ort','hybrid'=>'Hybrid',default=>'Online'}:'';
        $note='';
        if($next){
            if(!$next['published'])$note='Dieser Termin ist noch nicht öffentlich.';
            elseif($next['format']==='onsite')$note=$next['place'];
            elseif($next['link_missing'])$note='Teilnahme-Button bleibt deaktiviert.';
            else $note='Link hinterlegt. Freischaltung im Zeitfenster.';
        }
        $side=V::panel('Aktueller Termin','<div class="dn-pad current-session">'.($next?'<span class="dn-muted">'.V::e($next['name'].' · '.$format).'</span><h2>'.V::e(SessionWorkspace::displayDate($next['date'])).'</h2><p>'.V::e($next['start'].' – '.$next['end'].' Uhr').'<br>'.V::e($next['host']).'</p>'.V::badge($next['display_status']).'<p class="dn-muted">'.V::e($note).'</p><a class="button primary-action" href="'.SessionWorkspace::link($next,$s).'">'.($admin&&$next['future']&&empty($next['change_block'])?'Termin bearbeiten':'Termin öffnen').'</a>':'<p class="dn-muted">Kein verfügbarer Termin.</p>').'</div>');
        $absence='<div class="dn-pad dashboard-absences">';
        if($s->enabled('calendar')&&$this->allowed('calendar')){
            [$scope,$args]=$admin?['',[]]:[' AND (b.advisor_id=? OR b.advisor_id IS NULL)',[$s->actor()]];
            $blocks=$s->rows("SELECT b.starts_at,b.ends_at,b.label,COALESCE(p.public_name,u.email,'Alle') name,COALESCE(rp.public_name,ru.email) replacement_name,(ru.active=1 AND EXISTS(SELECT 1 FROM user_roles rr JOIN roles ro ON ro.id=rr.role_id WHERE rr.user_id=ru.id AND ro.code='advisor')) replacement_active FROM calendar_blocks b LEFT JOIN users u ON u.id=b.advisor_id LEFT JOIN advisor_profiles p ON p.user_id=u.id LEFT JOIN absence_details ad ON ad.block_id=b.id LEFT JOIN users ru ON ru.id=ad.replacement_id AND ru.organization_id=b.organization_id LEFT JOIN advisor_profiles rp ON rp.user_id=ru.id WHERE b.organization_id=? AND b.kind='absence' AND b.ends_at>UTC_TIMESTAMP()".$scope.' ORDER BY b.starts_at LIMIT 3',[$s->org,...$args]);
            if(!$blocks)$absence.='<p class="dn-muted">Keine bevorstehenden Abwesenheiten.</p>';
            foreach($blocks as $block)$absence.='<p><strong>'.V::e($block['name']).'</strong><br>'.V::e(implode(' – ',$this->absenceDisplayDates($block))).'<br>'.V::e($block['label']).($block['replacement_name']?' · Vertretung: '.V::e($block['replacement_name'].($block['replacement_active']?'':' (inaktiv)')):'').'</p>';
            $absence.=$link($admin?'absences':'my_absences','Abwesenheiten anzeigen');
        }else $absence.='<p class="dn-muted">Kalendermodul nicht verfügbar.</p>'.($admin?$link('modules','Module verwalten'):'');
        $side.=V::panel('Kalender & Vertretung',$absence.'</div>');
        if($admin){
            $graph=$s->graph&&!$s->graph->configurationError()&&$s->graph->mappingCount()>0?'Konfiguriert':'Nicht verbunden';
            $smtp=MailWorkspace::configuration($s->privateConfig())['status'];
            $side.=V::panel('Systemstatus','<div class="dn-pad dn-system"><p>Microsoft 365 '.V::badge($graph).'</p><p>E-Mail-Versand '.V::badge($smtp).'</p><p>Datenspeicherung '.V::badge('Serverdaten').'</p><div class="dn-system-actions">'.$link('modules','Module verwalten').$link('integrations','Konnektoren').'</div></div>');
        }
        $demoLink=$admin&&PortalExamples::available()?'<p class="actions"><a class="button secondary-button" href="?portal_examples=1">Demodaten</a></p>':'';
        return $h.'<div class="dashboard-main"><div class="dn-stack">'.$main.'</div><div class="dashboard-side dn-stack">'.$side.'</div></div>'.$demoLink;
    }
    private function organization(array $filters=[]):string{
        $s=$this->s;$o=$s->organization();$b=Organization::settings($s->db,$s->org);
        $wide=static fn(string $field):string=>str_replace('<label>','<label class="form-field-full">',$field);
        // R08.61 organization master: real select controls, with preservation
        // of legacy/imported regional values and all supported IANA timezones.
        $regions=[''=>'Nicht ausgewählt'];foreach(['Baden-Württemberg','Bayern','Berlin','Brandenburg','Bremen','Hamburg','Hessen','Mecklenburg-Vorpommern','Niedersachsen','Nordrhein-Westfalen','Rheinland-Pfalz','Saarland','Sachsen','Sachsen-Anhalt','Schleswig-Holstein','Thüringen'] as $region)$regions[$region]=$region;
        $currentRegion=(string)($b['company_region']??'');if(!array_key_exists($currentRegion,$regions))$regions[$currentRegion]=$currentRegion;
        $regionField=str_replace(' required>','>',V::select('company_region','Bundesland',$regions,$currentRegion));
        $zones=[];foreach(array_unique(array_merge(['Europe/Berlin','Europe/Vienna','Europe/Zurich',$o['timezone']],\DateTimeZone::listIdentifiers())) as $zone)$zones[$zone]=$zone;
        $company=$wide(V::field('name','Firmenname',$o['name'])).V::field('company_street','Straße',$b['company_street']??'','text',false).V::field('company_house_number','Hausnummer',$b['company_house_number']??'','text',false).V::field('company_postal_code','PLZ',$b['company_postal_code']??'','text',false).V::field('company_city','Ort',$b['company_city']??'','text',false).V::field('company_country','Land',$b['company_country']??'Deutschland','text',false).$regionField;
        $brand=V::form('organization_display_name',V::field('brand_name','Anzeigename',$b['brand_name']??$o['name']),'Anzeigename speichern');
        $contact=V::field('company_phone','Telefon',$b['company_phone']??'','tel',false).V::field('company_email','E-Mail',$b['company_email']??'','email',false).V::field('company_website','Website',$b['company_website']??'','url',false).V::field('company_imprint','Impressum (HTTPS)',$b['company_imprint']??'','url',false).V::field('company_privacy','Datenschutz (HTTPS)',$b['company_privacy']??'','url',false).V::select('timezone','Zeitzone',$zones,$o['timezone']);
        // One company record, one logo editor, one canonical color profile manager.
        // Old ?section=design deep links remain usable and render the same workspace.
        $logos='<div id="firm-logos" class="organization-logo-grid">'.PortalImages::form($s,'organization_logo',$s->org,'Standardlogo').PortalImages::form($s,'organization_logo_dark',$s->org,'Dark-Mode-Logo').'</div>';
        return V::panel('Unternehmensdaten',V::form('organization','<fieldset class="r52-section"><legend>Unternehmen</legend><div class="structured-form-grid theme-field-grid">'.$company.'</div></fieldset><fieldset class="r52-section"><legend>Kontakt &amp; System</legend><div class="structured-form-grid theme-field-grid">'.$contact.'</div></fieldset>','Unternehmensdaten speichern')).V::panel('Design und Farben',$brand.'<nav class="organization-design-links" aria-label="Design und Farben"><a class="button" href="?page=portal_design">Portal-Design &amp; Farbprofile</a>'.($this->allowed('theme')?'<a class="button secondary-button" href="?page=theme&amp;theme_type=0">Landingpage-Standarddesign</a>':'').'</nav>').V::panel('Firmenlogos',$logos);
    }
    private function modules(array $filters=[]):string{
        $s=$this->s;$values=array_column($s->rows('SELECT module_code,enabled FROM organization_modules WHERE organization_id=?',[$s->org]),'enabled','module_code');
        $names=['consultations'=>'Sprechstunden','appointments'=>'Beratungstermine','contacts'=>'Kontakte','questions'=>'Fragen','calendar'=>'Kalender / Arbeitszeiten','reminders'=>'Erinnerungen','integrations'=>'Anbieter & Dienste','reports'=>'Auswertungen'];$rows=[];$catalog=($filters['edit']??'')==='new';
        foreach(PortalStore::MODULES as $m){
            if($catalog===array_key_exists($m,$values))continue;
            $configured=!empty($values[$m]);$effective=$s->enabled($m);$deps=Modules::DEPENDENCIES[$m]??[];
            $base=[V::e($names[$m]),V::e(implode(', ',array_map(fn($k)=>$names[$k]??$k,$deps))?:'–')];
            $rows[]=$catalog?[...$base,V::form('module_add','','Hinzufügen',['module'=>$m])]:[...$base,V::badge($effective?'Aktiv':($configured?'Blockiert':'Inaktiv')),V::badge($effective?'Verfügbar':($configured?'Fehlt: '.implode(', ',array_map(fn($k)=>$names[$k]??$k,array_filter(Modules::missing($values,$m),fn($k)=>$k!==$m))):'Inaktiv')),V::form('module_toggle','',$effective?'Deaktivieren':($configured?'Voraussetzungen aktivieren':'Aktivieren'),['module'=>$m,'enabled'=>$effective?0:1],$effective,$effective?'Modul deaktivieren? Abhängige Module werden unverfügbar. Die gespeicherten Daten bleiben erhalten.':'',buttonStyle:'secondary-button',confirmationRecord:$names[$m],buttonHint:!$effective&&$deps?'Beim Aktivieren werden fehlende Voraussetzungen ebenfalls aktiviert.':'').V::form('module_delete','','Löschen',['module'=>$m],true,'Modul aus der Installation entfernen? Vorhandene Fach- und Konfigurationsdaten bleiben erhalten. Abhängige Module werden unverfügbar. Das Modul kann später erneut hinzugefügt werden.',confirmationRecord:$names[$m])];
        }
        if($catalog)return V::panel('Modulkatalog',V::table(['Modul','Voraussetzungen','Aktionen'],$rows));
        return V::panel('Module',V::table(['Modul','Voraussetzungen','Status','Verfügbarkeit','Aktionen'],$rows),'','Beim Deaktivieren oder Entfernen bleiben die fachlichen Daten erhalten.');
    }
    public int $savedUserId=0;
    public array $graphStart=[];
    private function users(array $filters=[]):string{
        $s=$this->s;$roles=['administrator'=>'Administrator','advisor'=>'Berater','editor'=>'Redaktion','viewer'=>'Auswertung'];
        $edit=$filters['edit']??'';$people=Users::list($s->db,$s->org);
        $draft=is_array($filters['user_draft']??null)?$filters['user_draft']:[];
        $val=static fn($k,$default='')=>is_string($draft[$k]??null)?$draft[$k]:$default;
        if($edit==='new')return V::panel('Benutzer anlegen',V::editorForm('users','user_create',V::field('name','Name',$val('name')).V::field('email','Login-E-Mail',$val('email'),'email').V::select('role','Rolle',$roles,$val('role','advisor')).str_replace('name="password"','name="password" title="Mindestens 14, höchstens 72 UTF-8-Bytes. Umlaute können mehrere Bytes belegen."',V::field('password','Initialpasswort (14–72 UTF-8-Bytes)','','password')).V::field('confirm_password','Passwort bestätigen','','password').'<p class="form-wide muted">Das Profil und die Bilder können nach dem Anlegen direkt bearbeitet werden.</p><p class="r52-field-error" data-password-error role="alert" hidden></p>'));
        if($edit!==''){
            $id=PortalStore::positive($edit);$r=array_column($people,null,'id')[$id]??throw new \InvalidArgumentException('Benutzer nicht gefunden.');
            $rs=PortalAuth::roles($s->db,$id,false);$self=$id===$s->actor();
            $name=PersonalPortal::displayName($s,$id);
            $revision=PersonalPortal::identityRevision($s,$id,$name,$r['email']);
            // Never stamp a stale retry with the latest revision.
            $retry=$val('identity_revision')===$revision;
            $h=V::panel('Benutzerdaten',V::form('user_identity',V::field('name','Name (intern)',$retry?$val('name',$name):$name).V::field('email','Login-E-Mail',$retry?$val('email',$r['email']):$r['email'],'email').'<p class="form-wide muted">Bei einer Änderung der Login-E-Mail werden bestehende Sitzungen beendet.</p>','Speichern',['id'=>$id,'identity_revision'=>$revision]));
            $quick='';
            if($self){
                $quick.='<a class="button secondary-button" href="?page=account&amp;section=connections">Kalender und Besprechungsräume</a><a class="button secondary-button" href="?page=account&amp;section=email">E-Mail-Konten</a>';
                $quick.='<a class="button secondary-button" href="?page=account">Darstellung</a>';
                $quick.='<a class="button secondary-button" href="?page=account&amp;section=profile#account-password">Passwort und Mehrfaktor-Anmeldung</a>';
                if($this->allowed('my_hours'))$quick.='<a class="button secondary-button" href="?page=my_hours">Meine Arbeitszeiten</a><a class="button secondary-button" href="?page=my_absences">Abwesenheiten &amp; Vertretung</a>';
            }
            if($r['active']&&in_array('advisor',$rs,true)&&$s->enabled('calendar')&&$this->allowed('calendar')){
                $quick.='<a class="button secondary-button" href="?page=calendar&amp;advisor_filter='.$id.'">Kalender öffnen</a>';
            }
            if($quick!=='')$h.=V::panel('Persönliche Einstellungen','<div class="profile-section-actions" id="user-shortcuts">'.$quick.'</div>');
            $roleFields='';foreach($roles as $code=>$label)$roleFields.='<label class="check"><input type="checkbox" name="roles[]" value="'.$code.'"'.(in_array($code,$rs,true)?' checked':'').'> '.V::e($label).'</label>';
            $h.=V::panel('Rollen und Berechtigungen',$self?'<p>'.V::e(implode(', ',array_intersect_key($roles,array_flip($rs)))).'</p><p>Die eigene Administratorrolle ist geschützt.</p>'.(in_array('advisor',$rs,true)?'':V::form('user_advisor_grant','','Beraterrolle ergänzen',['id'=>$id])):V::form('user_roles',$roleFields,'Rollen speichern',['id'=>$id]));
            $public=(bool)array_intersect(['administrator','advisor'],$rs);
            $imgs=PortalImages::form($s,'internal_avatar',$id,'Profilbild','users');
            if($public||PortalImages::exists($s,'public_avatar',$id))$imgs.=PortalImages::form($s,'public_avatar',$id,'Landingpage-Avatar','users');
            $h.='<div id="user-images">'.V::panel('Profilbild & Avatar','<div class="image-grid">'.$imgs.'</div>').'</div>';
            if($public){
                $h.=V::panel('Öffentliches Beraterprofil',self::profileFields($s,$id,'users',$filters['profile_retry']??[]));
                if($this->graphPath!==null&&$r['active'])$h.=(new GraphSetup($s,$this->graphPath))->render(is_array($filters['graph_draft']??null)?$filters['graph_draft']:[],is_string($filters['graph_connection']??null)?$filters['graph_connection']:'',$id,true,'users');
                elseif(!$r['active'])$h.=V::panel('Microsoft Graph','<p>Zur Postfachzuordnung das Benutzerkonto zuerst aktivieren.</p>');
            }else $h.=V::panel('Beraterprofil und Microsoft Graph','<p>Für öffentliche Profile und Kalenderzuordnungen muss das Konto aktiv sein und die Beraterrolle besitzen (öffentliches Profil auch für Administratoren).</p>');
            if(!$self)$h.=V::panel('Kontostatus','<div class="profile-section-actions">'.V::badge($r['active']?'Aktiv':'Inaktiv').V::form('user_active','',$r['active']?'Deaktivieren':'Aktivieren',['id'=>$id,'active'=>$r['active']?0:1],(bool)$r['active'],$r['active']?'Das Benutzerkonto deaktivieren? Bestehende Daten bleiben erhalten.':'',confirmationRecord:$name).'</div>');
            $h.=V::panel('Kontosicherheit','<p>Mehrfaktor-Anmeldung: '.V::badge(AccountSecurity::enabled($s->db,$id)?'Aktiv':'Nicht eingerichtet').'</p>'.($self?'<a class="button" href="?page=account&amp;section=profile#account-password">Passwort und Mehrfaktor-Anmeldung verwalten</a>':($r['active']?'<a class="button" href="?reset_user='.$id.'">Wiederherstellungscode</a>':'')));
            return $h;
        }
        $rows=[];foreach($people as $r){$id=(int)$r['id'];$rs=PortalAuth::roles($s->db,$id,false);
            $actions='<a class="button" href="?page=users&amp;edit='.$id.'">Bearbeiten</a>';
            if($id!==$s->actor())$actions=V::form('user_delete','','Löschen',['id'=>$id],true,'Konto mit Profilbild und Landingpage-Avatar löschen? Verknüpfte Konten bitte deaktivieren.',confirmationRecord:$r['email']).V::form('user_active','',$r['active']?'Deaktivieren':'Aktivieren',['id'=>$id,'active'=>$r['active']?0:1],(bool)$r['active'],$r['active']?'Das Benutzerkonto deaktivieren? Bestehende Daten bleiben erhalten.':'',buttonStyle:'secondary-button',confirmationRecord:$r['email']) .($r['active']?'<a class="button" href="?reset_user='.$id.'">Wiederherstellungscode</a>':'').$actions;
            $name=PersonalPortal::displayName($s,$id)?:'–';
            $person=$this->personCell($id,$name);
            $rows[]=[$person,V::e($r['email']),V::e(implode(', ',array_intersect_key($roles,array_flip($rs)))),V::badge($r['active']?'Aktiv':'Inaktiv'),V::badge(AccountSecurity::enabled($s->db,$id)?'Aktiv':'Nicht eingerichtet'),$actions];}
        return $this->list('Benutzer',['Name','E-Mail','Rolle','Status','Mehrfaktor','Aktionen'],$rows);
    }
    private function typePage(array $filters=[]):string {
        $s=$this->s;$edit=$filters['edit']??'';
        if($edit!==''){
            $id=$edit==='new'?0:PortalStore::positive($edit);
            $r=$id?$s->type($id):['name'=>'','duration_minutes'=>60,'active'=>1];
            $d=$id?ConsultationTypes::defaults($s,$id):ConsultationTypes::DEFAULTS;
            $values=['name'=>$r['name'],'duration'=>(string)$r['duration_minutes'],'active'=>(string)$r['active'],'description'=>$d['description'],'weekday'=>$d['weekday']===null?'none':(string)$d['weekday'],'default_advisor'=>(string)($d['advisor_id']??0),'default_start'=>$d['start_time']??'','default_end'=>$d['end_time']??''];
            // A second editor can commit after validation rolls back but before
            // this response reads the record. Never pair their new revision
            // with values submitted against an older snapshot.
            $revision=$id?ConsultationTypes::revision($r,$d):'';
            $draft=is_array($filters['type_draft']??null)?$filters['type_draft']:[];
            $changed=$id&&$draft&&($draft['type_revision']??null)!==$revision;
            if(!$changed)foreach($values as $key=>$v)if(is_string($draft[$key]??null))$values[$key]=$draft[$key];
            $hosts=[0=>'Kein Standardberater']+OpenConsultation::hosts($s);
            if($d['advisor_id']&&!isset($hosts[$d['advisor_id']]))$hosts[$d['advisor_id']]='Bisheriger Berater (nicht verfügbar)';
            $fields='<fieldset class="r52-section form-field-full"><legend>Sprechstundentyp</legend><div class="structured-form-grid theme-field-grid">'.V::field('name','Bezeichnung',$values['name']).V::field('duration','Standarddauer (Minuten)',$values['duration'],'number').V::select('active','Status',[1=>'Aktiv',0=>'Inaktiv'],$values['active']).V::area('description','Beschreibung',$values['description'],false).'</div></fieldset>';
            $defaults='<fieldset class="r52-section form-field-full"><legend>Standardtermin</legend><div class="structured-form-grid theme-field-grid">'.V::select('weekday','Wochentag',['none'=>'Keine Vorgabe']+ConsultationTypes::DAYS,$values['weekday']).V::select('default_advisor','Berater',$hosts,$values['default_advisor']).V::field('default_start','Beginn',$values['default_start'],'time',false).V::field('default_end','Ende',$values['default_end'],'time',false).'</div></fieldset>';
            $editor=V::editorForm('types',$id?'type_update':'type_create',$fields,'Speichern',$id?['id'=>$id,'type_revision'=>$revision]:[]);
            if($changed)$editor='<p role="alert">Der Sprechstundentyp wurde inzwischen geändert. Angezeigt wird der aktuelle Stand.</p>'.$editor;
            // Extra planning defaults belong to the same atomic save as the master record.
            $h=V::panel('Stammdaten',str_replace('<form method=', '<form id="type-editor" method=', $editor));
            $defaults=str_replace(['<select name=', '<input name='],['<select form="type-editor" name=', '<input form="type-editor" name='],$defaults);
            $h.=V::panel('Planungsvorgaben','<div class="form">'.$defaults.'<div class="actions"><button class="save" type="submit" form="type-editor">Alle Angaben speichern</button></div></div>');
            if($id){
                $p=(new BookingPolicy($s))->get($id);
                $h.=V::panel('Buchungsregeln',V::form('type_policy',
                    V::field('lead_hours','Buchungsvorlauf (0–168 Stunden)',(string)$p['lead_hours'],'number').
                    V::field('horizon_days','Buchungshorizont (1–90 Tage)',(string)$p['horizon_days'],'number').
                    V::field('buffer_minutes','Nachlauf pro neuem Termin (0–120 Min.)',(string)$p['buffer_minutes'],'number').
                    V::field('reminder_hours','Erinnerung vorher (0 = aus; max. 168 Std.)',(string)$p['reminder_hours'],'number'),'Speichern',['id'=>$id]));
                $rows=[];foreach($s->rows('SELECT l.id,l.draft_json,l.published_json FROM landing_page_records l WHERE type_id=? AND organization_id=? ORDER BY id',[$id,$s->org]) as $l){
                    $d=json_decode($l['draft_json'],true,16,JSON_THROW_ON_ERROR);
                    $hosts=array_column($s->rows("SELECT DISTINCT COALESCE(a.public_name,u.email) name FROM open_session_plans p JOIN users u ON u.id=p.advisor_id LEFT JOIN advisor_profiles a ON a.user_id=u.id WHERE p.organization_id=? AND p.type_id=? AND p.page_id=? AND p.status<>'cancelled' ORDER BY name",[$s->org,$id,$l['id']]),'name');
                    $rows[]=[V::e($d['title']),V::e($hosts?implode(', ',$hosts):'–'),V::badge($l['published_json']?'Veröffentlicht':'Entwurf'),'<a class="button" href="?page=landing&amp;edit='.$l['id'].'">Bearbeiten</a>'];
                }
                $choices=[];foreach($s->rows('SELECT id,draft_json FROM landing_page_records WHERE organization_id=? AND type_id IS NULL ORDER BY id',[$s->org]) as $candidate){$doc=json_decode($candidate['draft_json'],true,16,JSON_THROW_ON_ERROR);$choices[$candidate['id']]=$doc['title'];}
                $h.=V::panel('Verknüpfte Landingpages',V::table(['Landingpage','Gastgeber','Status','Aktionen'],$rows).($choices&&$r['active']?V::form('landing_assign',V::select('landing_id','Vorhandene Landingpage zuordnen',$choices),'Zuordnen',['id'=>$id]):'').'<div class="panel-actions"><a class="button" href="?page=landing&amp;edit=new&amp;type='.$id.'">+ Landingpage anlegen</a></div>');
                $plans=$s->rows("SELECT p.id,CASE WHEN COUNT(o.id)>0 AND MIN(o.cancelled)=1 THEN 'cancelled' ELSE p.status END AS status,COALESCE(a.public_name,u.email) advisor_name,COUNT(o.id) dates FROM open_session_plans p JOIN users u ON u.id=p.advisor_id LEFT JOIN advisor_profiles a ON a.user_id=u.id LEFT JOIN open_session_occurrences o ON o.plan_id=p.id WHERE p.organization_id=? AND p.type_id=? GROUP BY p.id,p.status,a.public_name,u.email ORDER BY p.id",[$s->org,$id]);
                $related=[];foreach($plans as $plan)$related[]=[V::e($plan['advisor_name']),V::e($plan['dates']),V::badge(match($plan['status']){'planned'=>'Geplant','cancelled'=>'Abgesagt',default=>'Entwurf'}),$this->allowed('sessions')?'<a class="button" href="?page=sessions&amp;edit='.$plan['id'].'">Bearbeiten</a>':'–'];
                $h.=V::panel('Verknüpfte Sprechstunden',V::table(['Berater','Termine','Status','Aktionen'],$related));
                if($s->role('administrator'))$h.=V::panel('Sprechstundentyp duplizieren',V::form('offer_duplicate',V::field('name','Name der Kopie',$r['name'].' – Kopie'),'Duplizieren',['id'=>$id]));
            }
            return $h;
        }
        $rows=[];foreach(ConsultationTypes::managementRows($s) as $r){
            $id=(int)$r['id'];
            $rows[]=[V::e($r['name']),V::e($r['duration_minutes']),V::badge($r['active']?'Aktiv':'Inaktiv'),'<a class="button" href="?page=types&amp;edit='.$id.'">Bearbeiten</a>'.V::form('type_active','',$r['active']?'Deaktivieren':'Aktivieren',['id'=>$id,'active'=>$r['active']?0:1,'type_revision'=>$r['type_revision']],(bool)$r['active'],buttonStyle:'secondary-button',confirmationRecord:$r['name']).V::form('type_delete','','Löschen',['id'=>$id,'type_revision'=>$r['type_revision']],true,confirmationRecord:$r['name'])];
        }
        return V::panel('Sprechstundentypen',V::table(['Sprechstundentyp','Dauer (Min.)','Status','Aktionen'],$rows));
    }
    private function topicsPage(array $filters=[]):string {
        $s=$this->s;$edit=$filters['edit']??'';
        $topics=$s->rows('SELECT t.id,t.name,t.active,t.duration_minutes,d.advisor_id,d.reminder_minutes,COALESCE(p.public_name,u.email) advisor_name,EXISTS(SELECT 1 FROM open_session_topics os WHERE os.topic_id=t.id) in_sessions,(EXISTS(SELECT 1 FROM type_topics tt WHERE tt.topic_id=t.id) OR EXISTS(SELECT 1 FROM question_topics qt WHERE qt.topic_id=t.id) OR EXISTS(SELECT 1 FROM booking_details bd WHERE bd.topic_id=t.id)) in_other_records FROM consultation_topics t LEFT JOIN topic_defaults d ON d.topic_id=t.id LEFT JOIN users u ON u.id=d.advisor_id AND u.organization_id=t.organization_id LEFT JOIN advisor_profiles p ON p.user_id=u.id WHERE t.organization_id=? ORDER BY t.name',[$s->org]);
        if($edit==='assign'){
            // Relation management belongs to the selected master record, not to the overview.
            // Retain the old unscoped entry point for existing bookmarks.
            if(empty($filters['topic']))return V::panel('Thema zuordnen',V::editorForm('topics','topic_link',V::select('type','Sprechstundentyp',$this->types()).V::select('topic','Thema',V::options(array_filter($topics,fn($r)=>$r['active']))),'Zuordnen'));
            $id=PortalStore::positive($filters['topic']);
            $r=array_column($topics,null,'id')[$id]??throw new \InvalidArgumentException('Beratungsthema nicht gefunden.');
            $links=$s->rows('SELECT t.id,t.name,t.active FROM type_topics x JOIN consultation_types t ON t.id=x.type_id WHERE x.topic_id=? AND t.organization_id=? ORDER BY t.name',[$id,$s->org]);
            $choices=array_diff_key($this->types(),array_column($links,null,'id'));
            $rows=[];foreach($links as $link)$rows[]=[V::e($link['name']),V::badge($link['active']?'Aktiv':'Inaktiv'),V::form('topic_unlink','','Entfernen',['type'=>$link['id'],'topic'=>$id,'return_topic'=>1],true,'Zuordnung zu diesem Sprechstundentyp entfernen? Bestehende Termine und Fragen bleiben erhalten.',confirmationRecord:$link['name'])];
            $h=V::panel('Zugeordnete Sprechstundentypen',V::table(['Sprechstundentyp','Status','Aktionen'],$rows));
            $h.=V::panel('Thema zuordnen',$r['active']?($choices?str_replace('href="?page=topics">Abbrechen','href="?page=topics&amp;edit='.$id.'&amp;topic_settings=1">Abbrechen',V::editorForm('topics','topic_link',V::select('type','Sprechstundentyp',$choices),'Zuordnen',['topic'=>$id,'return_topic'=>1])):'<p>Keine weiteren aktiven Sprechstundentypen verfügbar.</p>'):'<p>Archivierte Themen können nicht neu zugeordnet werden. Aktivieren Sie das Thema zuerst.</p>');
            return $h;
        }
        if($edit!==''){
            $new=$edit==='new';$id=$new?0:PortalStore::positive($edit);
            $r=$new?['name'=>'','duration_minutes'=>30,'advisor_id'=>null,'reminder_minutes'=>null]:array_column($topics,null,'id')[$id]??throw new \InvalidArgumentException('Beratungsthema nicht gefunden.');
            $choices=[0=>'Kein Standardberater']+V::options($s->advisors());
            if($r['advisor_id']!==null&&!isset($choices[$r['advisor_id']]))$choices[$r['advisor_id']]=($r['advisor_name']??'Berater').' (nicht verfügbar)';
            $draft=is_array($filters['topic_draft']??null)?$filters['topic_draft']:[];
            $revision=$new?'':PortalStore::topicRevision($r);
            $changed=!$new&&$draft&&($draft['topic_revision']??null)!==$revision;
            if($changed)$draft=[];
            $values=['name'=>$r['name'],'duration'=>(string)($r['duration_minutes']??''),'default_advisor'=>(string)($r['advisor_id']??0),'reminder'=>(string)($r['reminder_minutes']??'default')];
            foreach($values as $key=>$v)if(isset($draft[$key])&&is_string($draft[$key]))$values[$key]=$draft[$key];
            $fields=V::field('name','Thema',$values['name']).V::field('duration','Dauer (Min.)',$values['duration'],'number',false).V::select('default_advisor','Standardberater',$choices,$values['default_advisor']).V::select('reminder','Erinnerung an Berater und Teilnehmer',PortalStore::TOPIC_REMINDERS,$values['reminder']);
            $title=$new?'Beratungsthema anlegen':'Beratungsthema bearbeiten';$form=V::dialogForm('topics',$new?'topic_create':'topic_update',$fields,'Speichern',$new?[]:['id'=>$id,'topic_revision'=>$revision]);
            if($changed)$form='<p role="alert">Das Beratungsthema wurde inzwischen geändert. Angezeigt wird der aktuelle Stand.</p>'.$form;
            $more='';
            if(!$new)$more='<details class="r52-section topic-related-settings"'.(!empty($filters['topic_settings'])?' open':'').'><summary>Weitere Einstellungen</summary><div class="topic-related-content"><p>Änderungen an den Stammdaten zuerst speichern.</p><div class="profile-section-actions">'.V::badge($r['active']?'Aktiv':'Archiviert').V::form('topic_active','',$r['active']?'Archivieren':'Aktivieren',['id'=>$id,'active'=>$r['active']?0:1,'return_topic'=>1,'topic_revision'=>PortalStore::topicRevision($r)],(bool)$r['active'],confirmationRecord:$r['name']).'<a class="button" href="?page=topics&amp;edit=assign&amp;topic='.$id.'">Zuordnungen verwalten</a></div></div></details>';
            return $this->topicsPage().'<dialog class="r52-row-dialog session-plan-dialog topic-editor-dialog" id="topic-editor-dialog" aria-labelledby="topic-editor-title" data-return="?page=topics"><header><h2 id="topic-editor-title">'.V::e($title).'</h2><a class="button cancel" href="?page=topics" aria-label="Schließen">×</a></header><div class="session-plan-body"><div class="plan-errors"></div>'.$form.$more.'</div></dialog>';
        }
        return V::panel('Beratungsthemen',V::table(['Thema','Dauer','Standardberater','Erinnerung vorher','Status','Aktionen'],array_map(fn($r)=>[V::e($r['name']),V::e($r['duration_minutes']===null?'Typvorgabe':$r['duration_minutes'].' Min.'),V::e($r['advisor_name']??'–'),V::e(PortalStore::TOPIC_REMINDERS[$r['reminder_minutes']??'default']??($r['reminder_minutes'].' Min.')),V::badge($r['active']?'Aktiv':'Archiviert'),'<a class="button" href="?page=topics&amp;edit='.$r['id'].'">Bearbeiten</a>'.V::form('topic_delete','','Löschen',['id'=>$r['id'],'topic_revision'=>PortalStore::topicRevision($r)],true,confirmationRecord:$r['name'],blockedReason:$r['in_sessions']?'Thema in Sprechstunden verwendet. Bitte Zuordnung ändern oder das Thema archivieren.':($r['in_other_records']?'Dieses Thema wird bereits in anderen Datensätzen verwendet. Bitte Zuordnungen entfernen oder das Thema archivieren.':''))],$topics),advancedQuick:true));
    }
    public int $savedLandingId=0;
    public int $savedSessionId=0;
    private static function landingStatus(array $record):string {
        if(empty($record['published_json']))return 'Entwurf';
        return $record['draft_json']!==$record['published_json']||(int)$record['type_id']!==(int)$record['published_type_id']?'Änderungen offen':'Veröffentlicht';
    }
    private function landing(array $filters=[]):string{
        $s=$this->s;$edit=$filters['edit']??'';
        if($edit===''){
            $rows=[];
            foreach($s->rows('SELECT l.*,t.name type_name,(SELECT COUNT(*) FROM open_session_plans op WHERE op.organization_id=l.organization_id AND op.page_id=l.id) plan_count FROM landing_page_records l LEFT JOIN consultation_types t ON t.id=l.type_id AND t.organization_id=l.organization_id WHERE l.organization_id=? ORDER BY t.name,l.id',[$s->org]) as $r){
                $d=json_decode($r['draft_json'],true,16,JSON_THROW_ON_ERROR);$id=(int)$r['id'];$live=!empty($r['published_json']);
                $plans=$r['plan_count'];
                $actionFields=['id'=>$id,'landing_revision'=>PortalStore::landingRevision($r)];
                $actions='<a class="button" href="?page=landing&amp;edit='.$id.'">Bearbeiten</a>'.V::landingLinks($id,$live).V::form($live?'landing_unpublish':'landing_publish','',$live?'Zurückziehen':'Veröffentlichen',$actionFields,$live).($live&&($r['draft_json']!==$r['published_json']||(int)$r['type_id']!==(int)$r['published_type_id'])?V::form('landing_publish','','Änderungen veröffentlichen',$actionFields):'').V::form('landing_delete','','Löschen',$actionFields,true);
                $rows[]=[V::e(LandingReference::internalName($d)),V::e($d['title']),V::e($r['type_name']??'Nicht zugeordnet'),V::e($plans),V::badge(self::landingStatus($r)),$actions];
            }
            return V::panel('Landingpages',V::table(['Landingpage','Überschrift','Standardtyp (Formulare)','Planungen','Status','Aktionen'],$rows));
        }
        $id=$edit==='new'?0:PortalStore::positive($edit);
        try{$r=$id?$s->landingRecord($id):null;}
        catch(\InvalidArgumentException){return '<p class="notice error" role="alert">Diese Landingpage ist nicht mehr verfügbar.</p>'.$this->landing();}
        $type=$r?(int)$r['type_id']:(!empty($filters['type'])&&$filters['type']!=='0'?PortalStore::positive($filters['type']):0);
        $types=[0=>'Nicht zugeordnet']+$this->types();
        if($r&&!isset($types[$type]))$types[$type]=$r['type_name'].' (inaktiv)';

        $d=$r?json_decode($r['draft_json'],true,16,JSON_THROW_ON_ERROR):[];
        $persistedName=$r?LandingReference::internalName($d):'';
        // The reference initializes new pages with company contact data and
        // a generic participation caption, never with another offer's text.
        // Existing drafts and the user's explicitly empty fields are untouched.
        if(!$r){
            $company=Organization::settings($s->db,$s->org);
            $address=implode(' · ',array_filter([$s->organization()['name'],trim(($company['company_street']??'').' '.($company['company_house_number']??'')),trim(($company['company_postal_code']??'').' '.($company['company_city']??''))]));
            $d=['lead'=>'','claim'=>'','join_label'=>'Zur Sprechstunde','header_phone'=>$company['company_phone']??'','header_email'=>$company['company_email']??'','header_site'=>$company['company_website']??'','footer_address'=>$address,'privacy'=>$company['company_privacy']??'','imprint'=>$company['company_imprint']??''];
        }
        $revision=$r?PortalStore::landingRevision($r):'';
        $submitted=$filters['landing_draft']??null;
        $recovery='';
        if($r&&is_array($submitted)&&($submitted['landing_revision']??null)!==$revision){
            // Never give rejected content a new revision. Preserve differences as
            // escaped, read-only text outside all forms for manual reconciliation.
            $labels=['internal_name'=>'Interner Name','title'=>'Öffentliche Überschrift','lead'=>'Unterüberschrift','intro'=>'Einleitung','claim'=>'Abschließender Leitsatz','privacy'=>'Datenschutz','imprint'=>'Impressum']+LandingReference::FIELDS;
            $changes='';
            foreach($labels as $key=>$label){
                $value=$submitted[$key]??null;
                if(!is_string($value)||$value===($d[$key]??''))continue;
                $changes.='<dt>'.V::e($label).'</dt><dd class="prewrap">'.($value===''?'<em>Leer</em>':V::e($value)).'</dd>';
            }
            if($changes!=='')$recovery='<details class="landing-history"><summary>Abweichende Texte aus dem älteren Formular</summary><div class="dn-pad"><p>Das Formular unten zeigt den aktuellen Stand. Übernehmen Sie nur die gewünschten Änderungen.</p><dl>'.$changes.'</dl></div></details>';
            $submitted=null;
        }
        if(is_array($submitted)){
            foreach(['internal_name','title','lead','intro','claim','privacy','imprint',...array_keys(LandingReference::FIELDS)] as $key)if(isset($submitted[$key])&&is_string($submitted[$key]))$d[$key]=$submitted[$key];
            $postedSections=[];for($j=0;$j<count(LandingSections::LABELS);$j++)if(is_string($submitted['section_'.$j]??null)&&isset(LandingSections::LABELS[$submitted['section_'.$j]]))$postedSections[$j]=$submitted['section_'.$j];
            $d['sections']=$postedSections;
            if(isset($types[(int)($submitted['type']??0)]))$type=(int)$submitted['type'];
        }
        $h=$recovery;
        $links='';$history='';
        if($r){
            $live=!empty($r['published_json']);
            $status=self::landingStatus($r);
            $note=$live?($status==='Änderungen offen'?'Die öffentliche URL zeigt die zuletzt veröffentlichte Fassung.':'Die öffentliche URL führt zur veröffentlichten Fassung. Gespeicherte Entwürfe bleiben intern.'):'Die öffentliche URL ist erst nach der Veröffentlichung erreichbar.';
            $actionFields=['id'=>$id,'landing_revision'=>$revision];
            $links='<div class="landing-link-bar"><label for="landing-public-url">Öffentliche URL</label><div class="landing-url-group"><input id="landing-public-url" readonly class="public-url portal-input" value="?public='.$id.'">'.($live?'<button type="button" class="secondary-button copy-public-url">URL kopieren</button>':'').'</div><div class="inline-actions">'.V::form('landing_delete','','Löschen',$actionFields,true,buttonStyle:'secondary-button danger-outline',confirmationRecord:$persistedName).V::badge($status).'<a class="button secondary-button" target="_blank" rel="noopener" href="?page=landing_preview&amp;id='.$id.'&amp;variant=draft">Entwurf öffnen</a>'.($live?'<a class="button secondary-button" target="_blank" rel="noopener" href="?page=landing_preview&amp;id='.$id.'&amp;variant=live">Veröffentlichte Fassung</a><a class="button secondary-button" href="?public='.$id.'" target="_blank" rel="noopener">Öffentlich öffnen</a>':'').($s->role('administrator')?'<a class="button secondary-button" href="?page=theme&amp;theme_type='.$id.'">Design bearbeiten</a>':'').V::form($live?'landing_unpublish':'landing_publish','',$live?'Zurückziehen':'Veröffentlichen',$actionFields,$live,buttonStyle:$live?'secondary-button danger-outline':null,confirmationRecord:$persistedName).($live&&($status==='Änderungen offen')?V::form('landing_publish','','Änderungen veröffentlichen',$actionFields):'').'</div><small>'.V::e($note).'</small></div>';
            // Only version IDs and timestamps are loaded, not document snapshots.
            // Keep the existing local table paginator here so inspecting versions
            // never navigates away from the editor or discards unsaved inputs.
            $versions=$s->rows('SELECT id,published_at FROM landing_page_versions WHERE organization_id=? AND page_id=? ORDER BY id DESC',[$s->org,$id]);
            if($versions)$history='<details class="landing-history"><summary>Veröffentlichte Versionen</summary>'.V::table(['Version','Veröffentlicht (UTC)','Aktionen'],array_map(fn($v)=>[V::e($v['id']),V::e($v['published_at']),V::form('landing_restore','','Als Entwurf übernehmen',['id'=>$id,'version'=>$v['id'],'landing_revision'=>$revision],false,'Der aktuelle Entwurf wird durch diese Fassung ersetzt. Die veröffentlichte Landingpage bleibt unverändert. Fortfahren?','secondary-button','Version '.$v['id'].' · '.$v['published_at'].' UTC')],$versions)).'</details>';
        }
        $section=static fn(string $title,string $content):string=>'<fieldset class="r52-section form-field-full"><legend>'.V::e($title).'</legend><div class="structured-form-grid theme-field-grid">'.$content.'</div></fieldset>';
        $fields=$section('Allgemein',
            V::field('internal_name','Interner Name',LandingReference::internalName($d),'text',false)
            .V::field('title','Öffentliche Überschrift',$d['title']??($type?($types[$type]??''):''))
            .V::field('lead','Unterüberschrift',$d['lead']??'Stellen Sie Ihre Fragen – wir nehmen uns Zeit für Sie.','text',false)
            .V::field('join_label','Teilnahmebutton',$d['join_label']??'','text',false)
            .V::area('intro','Einleitung',$d['intro']??'',false)
            .V::area('claim','Abschließender Leitsatz',$d['claim']??'Kostenlos, unverbindlich und ohne Anmeldung.',false));
        $fields.=$section('Header & Footer',
            V::field('header_phone','Telefon',$d['header_phone']??'','tel',false)
            .V::field('header_email','E-Mail',$d['header_email']??'','email',false)
            .V::field('header_site','Website',$d['header_site']??'','url',false)
            .V::field('footer_address','Firmenanschrift',$d['footer_address']??'','text',false)
            .V::field('privacy','Datenschutz (HTTPS)',$d['privacy']??'','url',false)
            .V::field('imprint','Impressum (HTTPS)',$d['imprint']??'','url',false));
        $fields.=$section('Fragebereich',
            V::field('question_title','Überschrift',$d['question_title']??'','text',false)
            .V::field('question_label','Beschriftung Nachrichtenfeld',$d['question_label']??'','text',false)
            .V::area('question_intro','Einleitung',$d['question_intro']??'',false));
        // Retain all later editorial settings without duplicating any input.
        $extra=LandingReference::fields($d,['join_label','header_phone','header_email','header_site','footer_address','question_title','question_label','question_intro']);
        $ordered=($r||$submitted)?($d['sections']??LandingSections::DEFAULT):['appointment','advisors','questions'];
        $assign=V::select('type','Standardtyp für Formulare',$types,$type).'<p class="form-wide">Reihenfolge der öffentlichen Module. Nicht benötigte Positionen auf „Ausblenden“ setzen. Jedes Modul höchstens einmal.</p>';
        for($i=0;$i<count(LandingSections::LABELS);$i++)$assign.=V::select('section_'.$i,'Position '.($i+1),['none'=>'Ausblenden']+LandingSections::LABELS,$ordered[$i]??'none');
        $extra.=$section('Formularzuordnung und öffentliche Module',$assign);
        $fields.='<details class="landing-more"'.(is_array($submitted)?' open':'').'><summary><span class="landing-full-label">Vorlage, Formularzuordnung und Module</span><span class="landing-short-label">Einstellungen</span></summary>'.$extra.'</details>';
        $h.=V::landingTabs($id,'content',$s->role('administrator'));
        if($id)$h.=V::panel('Veröffentlichung & Vorschau','<div class="dn-pad landing-publication-body">'.$links.'</div>').$history;
        $save=$id&&!empty($r['published_json'])?'Entwurf speichern':'Speichern';
        $publish=$id&&!empty($r['published_json'])?'Änderungen veröffentlichen':'Veröffentlichen';
        $form=V::editorForm(($filters['from']??'')==='theme'?'theme':'landing','landing_save',$fields,$save,['id'=>$id,'landing_revision'=>$revision,'from'=>($filters['from']??'')==='theme'?'theme':'landing']);
        $form=str_replace('<button class="save">'.V::e($save).'</button>','<button class="save save-draft">'.V::e($save).'</button><button class="save" name="publish" value="1">'.V::e($publish).'</button>',$form);
        return $h.'<div id="landing-edit" class="landing-content-editor">'.V::panel('Inhalte',$form).'</div>';
    }
    public static function profilePermit(PortalStore $s,int $id,bool $allowInactiveAdmin=false):void {
        if(!$s->actor()||!empty($s->user['mfa_setup_required'])||(!$s->role('administrator')&&$s->actor()!==$id))throw new PortalDenied('Nur eigenes Profil.');
        if(!$s->one('SELECT id FROM users WHERE organization_id=? AND id=?'.($allowInactiveAdmin&&$s->role('administrator')?'':' AND active=1'),[$s->org,$id])||!array_intersect(['administrator','advisor'],PortalAuth::roles($s->db,$id,!($allowInactiveAdmin&&$s->role('administrator')))))throw new PortalDenied('Öffentliches Beraterprofil nicht verfügbar.');
    }
    // All profile editors and the publication shortcut act on the same public fields.
    private static function publicProfileSnapshot(PortalStore $s,int $id):array {
        $row=$s->one('SELECT p.public_name,p.public_company,p.public_phone,p.public_email,p.public_website,p.public_contact_visible,p.bio,p.published,os.setting_value AS job_title
            FROM users u LEFT JOIN advisor_profiles p ON p.user_id=u.id
            LEFT JOIN organization_settings os ON os.organization_id=u.organization_id AND os.setting_key=?
            WHERE u.organization_id=? AND u.id=?',['advisor_function_'.$id,$s->org,$id])??throw new PortalDenied('Benutzer nicht verfügbar.');
        $row['profile_revision']=hash('sha256',serialize([$s->org,$id,$row]));
        return $row;
    }
    private static function checkPublicProfile(PortalStore $s,int $id,string $revision):array {
        $row=self::publicProfileSnapshot($s,$id);
        if(!hash_equals($row['profile_revision'],$revision))
            throw new \InvalidArgumentException('Das öffentliche Profil wurde zwischenzeitlich geändert. Bitte die aktuellen Angaben prüfen.');
        return $row;
    }
    public static function profileFields(PortalStore $s,int $id,string $return='profiles',array $retry=[]):string {
        self::profilePermit($s,$id,$return==='users');
        $p=self::publicProfileSnapshot($s,$id);
        $hidden=['id'=>$id,'profile_revision'=>$p['profile_revision']];
        $identity=$s->one('SELECT email,active FROM users WHERE organization_id=? AND id=?',[$s->org,$id]);
        $login=$identity['email'];$notice='';
        if(($retry['id']??'')===(string)$id){
            $current=hash_equals($p['profile_revision'],$retry['profile_revision']??'')
                &&(!isset($retry['login_email'])||($retry['original_login_email']??null)===$login);
            $map=['name'=>'public_name','function'=>'job_title','company'=>'public_company','phone'=>'public_phone','email'=>'public_email','website'=>'public_website','bio'=>'bio','show_contact'=>'public_contact_visible','published'=>'published'];
            $labels=['name'=>'Öffentlicher Name','function'=>'Funktion','company'=>'Unternehmen','phone'=>'Telefon','email'=>'Öffentliche E-Mail','website'=>'Website','bio'=>'Kurzprofil','show_contact'=>'Kontaktdaten anzeigen','published'=>'Veröffentlicht','login_email'=>'Login-E-Mail'];
            $diff='';
            if($return==='profiles'&&$s->role('administrator'))$map['login_email']='login_email';
            foreach($map as $field=>$key){
                if(!isset($retry[$field]))continue;
                $value=$retry[$field];
                if(in_array($field,['published','show_contact'],true)&&!in_array($value,['0','1'],true))continue;
                if($current){
                    if($field==='login_email')$login=$value;
                    else $p[$key]=$value;
                }elseif($value!==($field==='login_email'?$login:(string)($p[$key]??''))){
                    $shown=in_array($field,['published','show_contact'],true)?($value==='1'?'Ja':'Nein'):$value;
                    $diff.='<dt>'.V::e($labels[$field]).'</dt><dd class="prewrap">'.($shown===''?'(leer)':V::e($shown)).'</dd>';
                }
            }
            $notice='<div class="notice error" role="alert" tabindex="-1" data-profile-retry>'.V::e($retry['message']??'Bitte die Angaben prüfen.').'</div>';
            if($diff!=='')$notice.='<details class="landing-history"><summary>Eigene abweichende Eingaben ansehen</summary><dl>'.$diff.'</dl></details>';
        }
        $roles=PortalAuth::roles($s->db,$id);
        $roleLabels=['administrator'=>'Administrator','advisor'=>'Berater','editor'=>'Redaktion','viewer'=>'Leser'];
        $account='';
        $sectionClass=$return==='profiles'?'r52-section form-field-full':'profile-section';
        $gridClass=$return==='profiles'?'structured-form-grid theme-field-grid':'theme-field-grid';
        if($return==='profiles'){
            $account='<fieldset class="'.$sectionClass.'"><legend>Benutzerkonto</legend><div class="'.$gridClass.'">'.V::field('name','Name',$p['public_name']??'').($s->role('administrator')?V::field('login_email','Login-E-Mail',$login,'email'):'<label>Login-E-Mail<input type="email" readonly value="'.V::e($identity['email']).'"></label>').'<label>Berechtigungsrolle<input readonly value="'.V::e(implode(' / ',array_map(fn($r)=>$roleLabels[$r]??$r,$roles))).'"></label><label>Kontostatus<input readonly value="'.($identity['active']?'Aktiv':'Inaktiv').'"></label></div></fieldset>';
        }
        $bio='<label class="profile-full form-field-full">Kurzprofil<textarea name="bio" rows="'.($return==='account'?3:4).'">'.V::e($p['bio']??'').'</textarea></label>';
        $publication=V::select('published','Profilstatus',[0=>'Entwurf',1=>'Veröffentlicht'],(int)($p['published']??0));
        $nameField=($return!=='profiles'?V::field('name','Öffentlicher Name',$p['public_name']??''):'');
        $companyField=V::field('company','Unternehmen / Partner',$p['public_company']??'','text',false);
        $jobField=V::field('function','Funktion / Titel',$p['job_title']??'','text',false);
        $phoneField=V::field('phone',$return==='account'?'Öffentliche Telefonnummer':'Telefon',$p['public_phone']??'','tel',false);
        $emailField=V::field('email','Öffentliche E-Mail',$p['public_email']??'','email',false);
        $websiteField=V::field('website',$return==='account'?'Öffentliche Website':'Website',$p['public_website']??'','url',false);
        $contacts=$return==='account'
            ?$phoneField.$emailField.$websiteField.$jobField.$nameField.$companyField
            :$nameField.$companyField.$jobField.$phoneField.$emailField.$websiteField;
        $fields=$account.'<fieldset class="'.$sectionClass.'"><legend>Öffentliches Beraterprofil</legend><div class="'.$gridClass.'">'.$contacts.V::select('show_contact',$return==='account'?'Kontaktdaten veröffentlichen':'Kontaktdaten anzeigen',[1=>'Ja',0=>'Nein'],(int)($p['public_contact_visible']??1)).($return==='account'?$publication.$bio:$bio.$publication).'</div></fieldset>';
        return $notice.($return==='profiles'?V::editorForm('profiles','profile',$fields,'Speichern',$hidden+($s->role('administrator')?['original_login_email'=>$identity['email']]:[])):V::form($return==='account'?'profile_self':'profile_user',$fields,$return==='account'?'Öffentliches Profil speichern':'Speichern',$hidden)) .($return==='users'?($s->enabled('consultations')&&$identity['active']?'<p><a class="button" href="?page=profiles&amp;advisor='.$id.'#profile-design">Persönliche Landingpage-Gestaltung bearbeiten</a></p>':''):'' );
    }
    /** Shared reference identity cell for advisor and account tables. */
    private function personCell(int $id,string $name):string {
        $s=$this->s;
        $initials=V::initials($name);
        $avatar=PortalImages::exists($s,'internal_avatar',$id)?'<img alt="" loading="lazy" src="?image=internal_avatar&amp;owner='.$id.'">':'';
        return '<div class="dn-usercell"><span class="dn-mini-avatar" aria-hidden="true" data-initials="'.V::e($initials).'">'.$avatar.'</span><strong>'.V::e($name).'</strong></div>';
    }
    private function profiles(array $filters=[]):string{
        $s=$this->s;$admin=$s->role('administrator');$selected=isset($filters['advisor'])?PortalStore::positive($filters['advisor']):0;$h='';
        if($admin&&!$selected){
            $people=$s->rows("SELECT u.id,u.email,u.active,p.public_name,p.published,EXISTS(SELECT 1 FROM user_roles ur JOIN roles r ON r.id=ur.role_id WHERE ur.user_id=u.id AND r.code='advisor') is_advisor FROM users u LEFT JOIN advisor_profiles p ON p.user_id=u.id WHERE u.organization_id=? AND EXISTS(SELECT 1 FROM user_roles ur JOIN roles r ON r.id=ur.role_id WHERE ur.user_id=u.id AND r.code IN ('administrator','advisor')) ORDER BY COALESCE(p.public_name,u.email)",[$s->org]);
            $rows=[];foreach($people as $person){
                $id=(int)$person['id'];$fun=$s->one('SELECT setting_value FROM organization_settings WHERE organization_id=? AND setting_key=?',[$s->org,'advisor_function_'.$id])['setting_value']??($person['is_advisor']?'Berater':'Administrator / Gastgeber');
                // R08.61 overview: a compact, predictable edit/delete action pair.
                $actions=$person['active']?'<a class="button" href="?page=profiles&amp;advisor='.$id.'#profile-edit">Bearbeiten</a>':'<a class="button" href="?page=users&amp;edit='.$id.'">Bearbeiten</a>';
                if($id!==$s->actor())$actions.=V::form('advisor_delete','','Löschen',['id'=>$id],true,'Konto mit Profilbild und Landingpage-Avatar löschen? Verknüpfte Konten bitte deaktivieren.',confirmationRecord:$person['public_name']?:$person['email']);
                else $actions.='<button class="button" type="button" disabled title="Das eigene Konto kann nicht gelöscht werden." aria-label="Löschen (eigenes Konto geschützt)">Löschen</button>';
                $calendar=!$s->enabled('integrations')?'Modul inaktiv':($s->graph&&!$s->graph->configurationError()&&$s->graph->mapped($id)?'Zugeordnet':'Nicht zugeordnet');
                $rows[]=[$this->personCell($id,$person['public_name']?:$person['email']),V::e($person['email']),V::e($fun),V::badge($person['active']?'Aktiv':'Inaktiv'),V::badge($person['published']?'Veröffentlicht':'Entwurf'),V::badge($calendar),$actions];
            }
            if(($filters['edit']??'')!=='new'&&!isset($filters['advisor_draft']))return V::panel('Berater, Trainer und Gastgeber',V::table(['Name','Login-E-Mail','Funktion','Status','Profilstatus','Kalender','Aktionen'],$rows),'<a class="button secondary-button" href="?page=users">Benutzer &amp; Rollen</a>');
            $draft=is_array($filters['advisor_draft']??null)?$filters['advisor_draft']:[];
            $val=static fn($k)=>is_string($draft[$k]??null)?$draft[$k]:'';
            $choice=static fn(string $k,string $default)=>in_array($val($k),['0','1'],true)?$val($k):$default;
            $create='<fieldset class="r52-section form-field-full"><legend>Benutzerkonto</legend><div class="structured-form-grid theme-field-grid">'
                .V::field('name','Name',$val('name')).V::field('email','Login-E-Mail',$val('email'),'email')
                .V::select('role','Berechtigungsrolle',['advisor'=>'Berater'],'advisor').V::select('active','Kontostatus',[1=>'Aktiv',0=>'Inaktiv'],$choice('active','1')).'</div></fieldset>';
            $create.='<fieldset class="r52-section form-field-full"><legend>Zugang einrichten</legend><div class="structured-form-grid theme-field-grid">'
                .str_replace('name="password"','name="password" aria-describedby="advisor-password-policy" title="Mindestens 14, höchstens 72 UTF-8-Bytes. Umlaute können mehrere Bytes belegen."',V::field('password','Initialpasswort (14–72 UTF-8-Bytes)','','password')).V::field('confirm_password','Passwort bestätigen','','password')
                .'</div><p class="visually-hidden-password-help" id="advisor-password-policy">Mindestens 14, höchstens 72 UTF-8-Bytes. Bei Umlauten kann ein Zeichen mehrere Bytes belegen.</p><p class="r52-field-error" data-password-error role="alert" hidden></p></fieldset>';
            $create.='<fieldset class="r52-section form-field-full"><legend>Öffentliches Beraterprofil</legend><div class="structured-form-grid theme-field-grid">'
                .V::field('company','Unternehmen / Partner',$val('company'),'text',false).V::field('function','Funktion / Titel',$val('function'),'text',false)
                .V::field('phone','Telefon',$val('phone'),'tel',false).V::field('public_email','Öffentliche E-Mail',$val('public_email'),'email',false)
                .V::field('website','Website',$val('website'),'url',false).V::select('show_contact','Kontaktdaten anzeigen',[1=>'Ja',0=>'Nein'],$choice('show_contact','1'))
                .V::area('bio','Kurzprofil',$val('bio'),false).V::select('published','Profilstatus',[0=>'Entwurf',1=>'Veröffentlicht'],$choice('published','0')).'</div></fieldset>';
            $create.='<fieldset class="r52-section form-field-full"><legend>Profilbild &amp; Landingpage-Avatar</legend><div class="image-grid">'.PortalImages::creationCard('internal_avatar','Profilbild','Portal und Benutzerliste','internal_avatar_file').PortalImages::creationCard('public_avatar','Landingpage-Avatar','Freigestelltes PNG oder WebP','public_avatar_file').'</div></fieldset>';
            if($this->graphPath!==null){
                $create.='<fieldset class="r52-section form-field-full" data-advisor-graph><legend>Microsoft Graph &amp; Outlook</legend><div class="structured-form-grid theme-field-grid">'
                    .V::select('configure_graph','Integration',[0=>'Später einrichten',1=>'Nach dem Speichern einrichten'],$choice('configure_graph','0'))
                    .V::field('graph_mailbox','Outlook-Postfach / UPN',$val('graph_mailbox'),'email',false)
                    .V::field('graph_tenant','Tenant-ID (Verzeichnis)',$val('graph_tenant'),'text',false)
                    .V::field('graph_client','Client-ID (Anwendung)',$val('graph_client'),'text',false)
                    .'<label class="form-field-full">Client-Secret (nur Serveranwendung)<input disabled type="password" autocomplete="off" placeholder="Erst nach dem Speichern im Verbindungsschritt eingeben"></label>'
                    .'<div class="form-field-full advisor-graph-check"><span class="badge" data-graph-stage>Inaktiv</span><button type="button" class="button secondary-button" data-check-graph-input hidden>Eingaben prüfen</button><span role="status">Für eine vorhandene Verbindung alle drei Felder leer lassen. Angaben für eine neue Verbindung werden einmalig übernommen.</span></div></div></fieldset>';
            }
            $form=str_replace('<form method="post" class="form">','<form method="post" class="form" enctype="multipart/form-data">',V::editorForm('profiles','advisor_create',$create));
            return '<div id="advisor-create">'.V::panel('Beraterprofil',$form).'</div>';
        }elseif(!$admin) $selected=$s->actor();
        if(!$selected)return $h;
        self::profilePermit($s,$selected);
        $profile=self::publicProfileSnapshot($s,$selected);
        $name=$profile['public_name']??'Profil';$published=!empty($profile['published']);
        $links='<a class="button" href="#profile-design">Persönliches Landingpage-Design</a>';
        if($admin)$links.='<a class="button secondary-button" href="?page=users&amp;edit='.$selected.'">Rollen und Kontostatus bearbeiten</a>';
        if($admin&&$this->graphPath!==null)$links.='<a class="button" href="#graph-assignment">Microsoft Graph &amp; Outlook</a>';
        if($admin){
            $links.=V::form('profile_state','',$published?'Zurückziehen':'Veröffentlichen',['id'=>$selected,'published'=>$published?0:1,'profile_revision'=>$profile['profile_revision']],$published,$published?'Das öffentliche Beraterprofil wird zurückgezogen.':'Dieses Beraterprofil öffentlich anzeigen?',confirmationRecord:$name);
            if($selected!==$s->actor())$links.=V::form('advisor_active','','Deaktivieren',['id'=>$selected,'active'=>0],true,'Das Beraterkonto deaktivieren? Bestehende Daten bleiben erhalten.',confirmationRecord:$name);
            if(!in_array('advisor',PortalAuth::roles($s->db,$selected),true))$links.=V::form('advisor_grant','','Beraterrolle ergänzen',['id'=>$selected]);
        }
        $details=V::panel('Weitere Einstellungen','<div id="profile-actions" class="profile-section-actions">'.$links.'</div>');
        return $h.'<div id="profile-edit">'.V::panel('Beraterprofil',self::profileFields($s,$selected,'profiles',$filters['profile_retry']??[]).'<fieldset class="profile-section"><legend>Profilbild &amp; Landingpage-Avatar</legend><div class="image-grid">'.PortalImages::form($s,'internal_avatar',$selected,'Profilbild','profiles').PortalImages::form($s,'public_avatar',$selected,'Landingpage-Avatar','profiles').'</div></fieldset>').'</div>'.$details.'<div id="profile-design">'.LandingLayout::forms($s,$selected,'profiles').'</div>'.($admin&&$this->graphPath!==null?(new GraphSetup($s,$this->graphPath))->render(is_array($filters['graph_draft']??null)?$filters['graph_draft']:[],is_string($filters['graph_connection']??null)?$filters['graph_connection']:'',$selected,true):'');
    }
    private function calendar(array $filters,string &$planContext):string{
        $s=$this->s;
        if(!$s->enabled('calendar'))return (new SessionWorkspace($s))->render(false,is_string($filters['month']??null)?$filters['month']:'','calendar').($s->role('administrator')?V::panel('Arbeitszeiten und Beratungstermine','<a class="button" href="?page=modules">Kalendermodul konfigurieren</a>'):'');
        // Old deep links remain functional; the normal calendar is a calendar only.
        $edit=$filters['edit']??'';
        if($edit==='hours')return $this->calendarRecords($s->role('administrator')?'hours':'my_hours',['edit'=>'new']);
        if($edit==='block')return $this->calendarRecords($s->role('administrator')?'absences':'my_absences',['edit'=>'new']);
        if($edit==='holidays'){$this->guard('organization_calendar');return $this->calendarRecords('organization_calendar',['edit'=>'import']);}
        if(!array_intersect(['week','month','advisor_filter','outlook','edit','focus_day'],array_keys($filters))&&(new PersonalConnections($s))->showOutlook()){
            $filters['outlook']='1';$filters['advisor_filter']=(string)$s->actor();
        }
        $date=$filters['week']??'';$month=$filters['month']??'';$filter=$filters['advisor_filter']??'0';if(!is_string($date)||!is_string($month)||!is_string($filter))throw new \InvalidArgumentException('Ungültiger Kalenderfilter.');
        $advisor=$filter==='0'?0:PortalStore::positive($filter);
        $workspace=new CalendarWorkspace($s);
        $weekly=$date!=='';
        if($advisor>0&&($filters['keep_outlook_for']??null)===(string)$advisor)$filters['outlook']='1';
        $view=$weekly?$workspace->render($date,$advisor,($filters['outlook']??'')==='1'):$workspace->renderMonth($month,$advisor,($filters['outlook']??'')==='1',$resolvedMonth,is_string($filters['focus_day']??null)?$filters['focus_day']:'');
        // Dialog return links must use the displayed period even when
        // the calendar picked the next active month automatically.
        $month=$weekly?'':$resolvedMonth;
        $focus=$weekly?'':SessionWorkspace::focusDay($resolvedMonth,$filters['focus_day']??null);
        $focusQuery=$focus!==''?'&focus_day='.$focus:'';
        $planContext=V::e('&'.http_build_query(['from_calendar'=>$weekly?$date:$resolvedMonth,'advisor_filter'=>$advisor]+($focus!==''?['focus_day'=>$focus]:[])+(($filters['outlook']??'')==='1'?['outlook'=>1]:[])));
        if(isset($filters['block_edit'])){
            if(isset($filters['slot_edit']))throw new \InvalidArgumentException('Bitte nur einen Kalendereintrag bearbeiten.');
            $id=(string)PortalStore::positive($filters['block_edit']);
            $back='?page=calendar&'.($weekly?'week='.rawurlencode($date):'month='.rawurlencode($month)).'&advisor_filter='.rawurlencode($filter).$focusQuery.(($filters['outlook']??'')==='1'?'&outlook=1':'');
            $origin=['back'=>$back,'return_absence_calendar'=>'1','return_week'=>$date,'return_month'=>$month,'return_focus_day'=>$focus,'return_advisor'=>$filter,'return_outlook'=>($filters['outlook']??'')==='1'?'1':'0'];
            $view.=$this->calendarRecords($s->role('administrator')?'absences':'my_absences',['edit'=>$id,'absence_draft'=>$filters['absence_draft']??[]],$origin);
        }
        if(isset($filters['slot_edit'])){
            $id=PortalStore::positive($filters['slot_edit']);
            $back='?page=calendar&'.($weekly?'week='.rawurlencode($date):'month='.rawurlencode($month)).'&advisor_filter='.rawurlencode($filter).$focusQuery;
            $showOutlook=($filters['outlook']??'')==='1';
            if($showOutlook)$back.='&outlook=1';
            $view.=$this->bookingDialog($id,$back,['return_booking_calendar'=>'1','return_week'=>$date,'return_month'=>$month,'return_focus_day'=>$focus,'return_advisor'=>$filter,'return_outlook'=>$showOutlook?'1':'0'],is_string($filters['record']??null)?$filters['record']:'calendar',is_array($filters['booking_edit_draft']??null)?$filters['booking_edit_draft']:[]);
        }
        return $view;
    }
    /** Date-only absences use an exclusive local end in storage. Display the inclusive last day on every surface. */
    private function absenceDisplayDates(array $row):array {
        $zone=CalendarRules::timezone($this->s->organization()['timezone']);
        $start=PortalStore::fromUtc($row['starts_at'])->setTimezone($zone);
        $end=PortalStore::fromUtc($row['ends_at'])->setTimezone($zone);
        $whole=$start->format('H:i:s')==='00:00:00'&&$end->format('H:i:s')==='00:00:00';
        return $whole?[$start->format('d.m.Y'),$end->modify('-1 day')->format('d.m.Y')]:[$start->format('d.m.Y H:i'),$end->format('d.m.Y H:i')];
    }
    /** Existing generic absence records sometimes carry the exact canonical
     * reason in their label rather than the newer absence_details row.
     * Resolve only exact known labels; never rewrite stored legacy data. */
    private static function absenceKind(array $row):string {
        if(isset(PortalStore::ABSENCE_REASONS[$row['reason']??'']))return $row['reason'];
        if($row['kind']==='absence'){
            $known=array_search($row['label']??'',PortalStore::ABSENCE_REASONS,true);
            if($known!==false)return $known;
        }
        return $row['kind'];
    }
    private function calendarRecords(string $page,array $filters,?array $calendarOrigin=null):string {
        $this->guard($page);$s=$this->s;
        $personal=in_array($page,['my_hours','my_absences'],true);
        $hours=in_array($page,['hours','my_hours'],true);
        $holidays=$page==='organization_calendar';
        $adv=$this->advisors();
        if($personal)$adv=array_intersect_key($adv,[$s->actor()=>true]);
        $days=[1=>'Montag',2=>'Dienstag',3=>'Mittwoch',4=>'Donnerstag',5=>'Freitag',6=>'Samstag',7=>'Sonntag'];
        $edit=$filters['edit']??'';if(!is_string($edit))throw new \InvalidArgumentException('Ungültige Auswahl.');
        $return=['return_calendar'=>$page];
        if($holidays&&isset($filters['year'])&&is_string($filters['year'])&&preg_match('/^\d{4}$/D',$filters['year']))$return['return_year']=$filters['year'];
        if($hours){
            $rows=$s->rows('SELECT h.*,COALESCE(p.public_name,u.email) name FROM working_hours h JOIN users u ON u.id=h.advisor_id LEFT JOIN advisor_profiles p ON p.user_id=u.id WHERE h.organization_id=?'.($personal?' AND h.advisor_id=?':'').' ORDER BY name,weekday,start_time',$personal?[$s->org,$s->actor()]:[$s->org]);
            $hosts=OpenConsultation::hosts($s);
            if($personal)$hosts=array_intersect_key($hosts,[$s->actor()=>true]);
            $grouped=[];foreach($rows as $r){$id=(int)$r['advisor_id'];$hosts[$id]??=$r['name'];$grouped[$id][]=$r;}
            if(str_starts_with($edit,'profile-')){
                $new=$edit==='profile-new';$id=$new?0:PortalStore::positive(substr($edit,8));
                if(!$new&&!isset($hosts[$id]))throw new \InvalidArgumentException('Arbeitszeitprofil fehlt.');
                $choices=$new?array_diff_key($hosts,$grouped):[$id=>$hosts[$id]];
                if(!$choices)return $this->hoursProfileDialog($page,'Arbeitszeitprofil anlegen','<p>Alle Berater haben bereits ein individuelles Profil. Bestehende Profile können in der Übersicht bearbeitet werden.</p><div class="actions"><a class="button" href="?page='.$page.'">Schließen</a></div>');
                $old=$new?[]:$s->hoursProfile($id);$standard=$s->organizationHours();$week=[];$extra=[];
                foreach($days as $d=>$name)$week[$d]=$old?['active'=>false,'start'=>'09:00','end'=>'17:00','pause'=>0]:($standard[$d]??['active'=>$d<=5,'start'=>'09:00','end'=>'17:00','pause'=>0]);
                $remaining=$old?$s->restoreProfileBreaks($id,$old,$week):[];
                foreach($remaining as $r){
                    $d=(int)$r['weekday'];$a=substr($r['start_time'],0,5);$b=substr($r['end_time'],0,5);
                    if(!$week[$d]['active'])$week[$d]=['active'=>true,'start'=>$a,'end'=>$b,'pause'=>0];
                    else $extra[]=['weekday'=>$d,'start_time'=>$a,'end_time'=>$b];
                }
                $draft=$filters['profile_draft']??[];
                if(is_array($draft)&&$draft&&isset($draft['mode'])){
                    foreach($days as $d=>$name){
                        $week[$d]['active']=($draft['work_active_'.$d]??'')==='1';
                        foreach(['start','end','pause'] as $k)if(isset($draft['work_'.$k.'_'.$d])&&is_string($draft['work_'.$k.'_'.$d])&&strlen($draft['work_'.$k.'_'.$d])<20)$week[$d][$k]=$draft['work_'.$k.'_'.$d];
                    }
                }
                $mode=$draft['mode']??($old?'individual':'standard');
                $fields=V::select('advisor','Berater',$choices,$draft['advisor']??$id).V::select('mode','Arbeitszeitregel',['standard'=>'Organisationsstandard verwenden','individual'=>'Individuelle Arbeitszeiten'],$mode);
                $fields.=$this->weekFields($days,$week,'Pausen liegen in der Mitte der Arbeitszeit. Der Wechsel zum Organisationsstandard löscht eigene Zeitfenster. Bestehende Termine werden geprüft.');
                if($extra){
                    $fields.='<fieldset><legend>Weitere Zeitfenster (bestehende individuelle Zeiten)</legend>';
                    foreach($extra as $n=>$r){
                        if(is_array($draft['extra']??null)&&isset($draft['extra'][$n])&&is_array($draft['extra'][$n]))$r=array_intersect_key($draft['extra'][$n],$r)+$r;
                        $fields.='<div class="organization-hours-row">'.V::select('extra['.$n.'][weekday]','Wochentag',$days,(string)$r['weekday']).V::field('extra['.$n.'][start_time]','Beginn',(string)$r['start_time'],'time').V::field('extra['.$n.'][end_time]','Ende',(string)$r['end_time'],'time').'</div>';
                    }
                    $fields.='</fieldset>';
                }
                $form=V::dialogForm($page,'hours_profile_save',$fields,'Speichern',$return+['profile_edit'=>$edit,'extra_count'=>count($extra),'expected'=>is_string($draft['expected']??null)?$draft['expected']:PortalStore::hoursProfileDigest($old)]);
                return $this->hoursProfileDialog($page,$new?'Arbeitszeitprofil anlegen':'Arbeitszeitprofil bearbeiten',str_replace('class="form"','class="form hours-profile-form"',$form));
            }
            if(str_starts_with($edit,'windows-')){
                $id=PortalStore::positive(substr($edit,8));if(!isset($hosts[$id]))throw new \InvalidArgumentException('Arbeitszeitprofil fehlt.');
                $s->hoursProfileScope($id);
                $revision=PortalStore::windowRevision($id,$grouped[$id]??[]);
                return V::panel('Zeitfenster · '.$hosts[$id],V::table(['Tag','Beginn','Ende','Aktionen'],array_map(fn($r)=>[$days[$r['weekday']],V::e(substr($r['start_time'],0,5)),V::e(substr($r['end_time'],0,5)),V::form('hours_remove','','Löschen',$return+['id'=>$r['id'],'return_hours_advisor'=>$id,'window_revision'=>$revision],true,'Dieses Zeitfenster wirklich löschen?',confirmationRecord:$hosts[$id].' · '.$days[$r['weekday']].' · '.substr($r['start_time'],0,5).' – '.substr($r['end_time'],0,5).' Uhr').'<a class="button" href="?page='.$page.'&amp;edit='.$r['id'].'&amp;hours_advisor='.$id.'">Bearbeiten</a>'],$grouped[$id]??[])),'<a class="button primary-action" href="?page='.$page.'&amp;edit=new&amp;hours_advisor='.$id.'">+ Zeitfenster</a>');
            }
            if($edit!==''){
                $r=$edit==='new'?null:($rows[array_search(PortalStore::positive($edit),array_map('intval',array_column($rows,'id')),true)]??null);
                if($edit!=='new'&&(!$r||(int)$r['id']!==PortalStore::positive($edit)))throw new \InvalidArgumentException('Arbeitszeit fehlt.');
                $windowAdvisor=isset($filters['hours_advisor'])?PortalStore::positive($filters['hours_advisor']):0;
                if($windowAdvisor){if(!isset($hosts[$windowAdvisor])||($r&&(int)$r['advisor_id']!==$windowAdvisor))throw new \InvalidArgumentException('Arbeitszeitprofil fehlt.');$return['return_hours_advisor']=$windowAdvisor;}
                $scopeAdvisor=(int)($r['advisor_id']??$windowAdvisor);
                $revision=$scopeAdvisor?PortalStore::windowRevision($scopeAdvisor,$grouped[$scopeAdvisor]??[]):'';
                return V::panel($r?'Arbeitszeit bearbeiten':'Arbeitszeit anlegen',V::editorForm($page,'hours_add',V::select('advisor','Berater',$r?[(int)$r['advisor_id']=>$r['name']]:($windowAdvisor?[$windowAdvisor=>$hosts[$windowAdvisor]]:$hosts),$r['advisor_id']??$windowAdvisor).V::select('weekday','Wochentag',$days,$r['weekday']??1).V::field('start','Beginn',substr($r['start_time']??'09:00',0,5),'time').V::field('end','Ende',substr($r['end_time']??'17:00',0,5),'time'),'Speichern',$return+['id'=>$r['id']??0,'window_revision'=>$revision]));
            }
            $standard=$s->organizationHours();$standardPanel='';
            if(!$personal){
                $version=PortalStore::hoursProfileDigest($standard??[]);
                if(($filters['hours_expected']??null)!==$version)unset($filters['hours_draft']);
                $week=[];foreach($days as $day=>$name){
                    $r=$standard[$day]??['active'=>$day<=5,'start'=>'09:00','end'=>'17:00','pause'=>0];
                    if(is_array($filters['hours_draft']??null)){$draft=$filters['hours_draft'];$r['active']=($draft['work_active_'.$day]??null)==='1';foreach(['start','end','pause'] as $key){$value=$draft['work_'.$key.'_'.$day]??null;if(is_string($value)&&strlen($value)<=20)$r[$key]=$value;}}
                    $week[$day]=$r;
                }
                $fields=$this->weekFields($days,$week,($standard===null?'Erst nach dem Speichern gültig. ':'').'Die Pause liegt in der Mitte des Arbeitstags. Eigene Arbeitszeitprofile ersetzen diese Vorgabe.');
                $form=str_replace('<form method="post" class="form">','<form method="post" class="form organization-hours-form">',V::form('hours_org_save',$fields,'Arbeitszeiten speichern',['expected'=>$version]));
                $form=str_replace('<button type="reset" class="cancel">Abbrechen</button>','',$form);
                $standardPanel=V::panel('Wochenarbeitszeiten der Organisation','<div class="dn-pad organization-hours-body">'.$form.'</div>','','Benutzer ohne individuelles Profil übernehmen diese Vorgabe.');
            }
            $records=[];
            foreach($hosts as $id=>$name){
                $own=$grouped[$id]??[];$effective=$s->effectiveWorkingHours((int)$id);
                $workdays=[];$times=[];
                foreach($effective as $r){$day=(int)$r['weekday'];$workdays[$day]=mb_substr($days[$day],0,2);$times[$day][]=substr($r['start_time'],0,5).'–'.substr($r['end_time'],0,5);}
                // The master presents a separate line for each workday.
                // For inherited hours the stored weekly rule supplies the exact pause;
                // individual profiles retain every actual window without inferring gaps.
                $display=[];foreach($times as $day=>$windows){
                    if(!$own&&isset($standard[$day])){
                        $rule=$standard[$day];$label=$workdays[$day].' '.$rule['start'].'–'.$rule['end'].($rule['pause']?' · '.$rule['pause'].' Min. Pause':'');
                    }else $label=$workdays[$day].' '.implode(', ',$windows);
                    $display[]='<div>'.V::e($label).'</div>';
                }
                $actions=$own?V::form('hours_profile_delete','','Löschen',$return+['advisor'=>$id,'expected'=>PortalStore::hoursProfileDigest($s->hoursProfile((int)$id))],true,'Individuelles Arbeitszeitprofil löschen und Organisationsstandard übernehmen?',confirmationRecord:$name.' · Individuelles Arbeitszeitprofil'):'';
                $actions.='<a class="button" href="?page='.$page.'&amp;edit=profile-'.$id.'">Bearbeiten</a>';
                if($own)$actions.='<a class="button" href="?page='.$page.'&amp;edit=windows-'.$id.'">Zeitfenster</a>';
                $records[]=[V::e($name),V::e($own?'Individuell':($standard!==null?'Organisationsstandard':'Nicht eingerichtet')),V::e(implode(', ',$workdays)?:'–'),(implode("\n",$display)?:'–'),$actions];
            }
            return $standardPanel.$this->list('Arbeitszeitprofile',['Berater','Arbeitszeitregel','Arbeitstage','Arbeitszeit','Aktionen'],$records);
        }
        if($holidays&&($edit===''||str_starts_with($edit,'period-')))return $this->organizationCalendar($filters,$edit);
        $scope=$holidays?" AND b.kind='holiday'":" AND b.kind<>'holiday'";
        if($personal)$scope.=' AND b.advisor_id=?';
        $rows=$s->rows("SELECT b.*,COALESCE(p.public_name,u.email,'Alle') name,d.reason,d.replacement_id,COALESCE(rp.public_name,ru.email) replacement_name,(ru.active=1 AND EXISTS(SELECT 1 FROM user_roles rr JOIN roles ro ON ro.id=rr.role_id WHERE rr.user_id=ru.id AND ro.code='advisor')) replacement_active FROM calendar_blocks b LEFT JOIN users u ON u.id=b.advisor_id LEFT JOIN advisor_profiles p ON p.user_id=u.id LEFT JOIN absence_details d ON d.block_id=b.id LEFT JOIN users ru ON ru.id=d.replacement_id AND ru.organization_id=b.organization_id LEFT JOIN advisor_profiles rp ON rp.user_id=ru.id WHERE b.organization_id=?".$scope.' ORDER BY starts_at DESC',$personal?[$s->org,$s->actor()]:[$s->org]);
        if($edit==='import'&&$holidays)return V::panel('Feiertage importieren','<p>Eine Zeile pro Datum: JJJJ-MM-TT;Bezeichnung. Ganze lokale Kalendertage, maximal 100. Bei Terminkollision wird der gesamte Import zurückgesetzt.</p>'.V::editorForm($page.(isset($return['return_year'])?'&year='.$return['return_year']:''),'holidays_import',V::area('holidays','Feiertagsliste',is_string($filters['import_draft']??null)?$filters['import_draft']:''),'Importieren',$return));
        $kinds=['absence'=>'Abwesenheit','holiday'=>'Feiertag','break'=>'Pause','external'=>'Manuelle externe Belegung'];
        if($edit!==''){
            $r=$edit==='new'?null:($rows[array_search(PortalStore::positive($edit),array_map('intval',array_column($rows,'id')),true)]??null);
            if($edit!=='new'&&(!$r||(int)$r['id']!==PortalStore::positive($edit)))throw new \InvalidArgumentException('Sperrzeit fehlt.');
            $local=fn($value)=>$value?PortalStore::fromUtc($value)->setTimezone(CalendarRules::timezone($s->organization()['timezone']))->format('Y-m-d\TH:i'):'';
            $choices=$holidays?['holiday'=>'Feiertag']:array_diff_key($kinds,['holiday'=>true]);
            $advisors=$personal?$adv:[0=>'Ganze Organisation']+$adv;
            if($r&&!isset($advisors[$r['advisor_id']??0]))$advisors[($r['advisor_id']??0)]=$r['name'];
            if($holidays){
                $zone=CalendarRules::timezone($s->organization()['timezone']);
                $year=$return['return_year']??(new \DateTimeImmutable('today',$zone))->format('Y');
                if((int)$year<2000||(int)$year>2100)throw new \InvalidArgumentException('Ungültiges Kalenderjahr.');
                $start=$r?PortalStore::fromUtc($r['starts_at'])->setTimezone($zone):new \DateTimeImmutable($year.'-01-01 00:00',$zone);
                $end=$r?PortalStore::fromUtc($r['ends_at'])->setTimezone($zone):$start->modify('+1 day');
                if($r&&($r['advisor_id']!==null||$start->format('H:i:s')!=='00:00:00'||$end!=$start->modify('+1 day'))){
                    // Preserve historical timed or personal exclusions rather than silently converting them.
                    return V::panel('Historische Feiertagssperre bearbeiten','<p class="notice">Dieser Bestandsdatensatz ist kein ganztägiger Organisationsfeiertag. Die bestehende Zeit und Zuordnung bleiben beim Öffnen unverändert.</p>'.V::editorForm($page,'block_add',V::select('advisor','Geltungsbereich',$advisors,$r['advisor_id']??0).V::select('kind','Art',$choices,$r['kind']).V::field('start','Beginn',$local($r['starts_at']),'datetime-local').V::field('end','Ende',$local($r['ends_at']),'datetime-local').V::field('label','Bezeichnung',$r['label']),'Speichern',$return+['id'=>$r['id'],'block_revision'=>PortalStore::blockRevision($r)]));
                }
                $draft=is_array($filters['holiday_draft']??null)?$filters['holiday_draft']:[];
                $revision=$r?PortalStore::holidayRevision($r):'';
                if($r&&($draft['holiday_revision']??null)!==$revision)$draft=[];
                $date=is_string($draft['date']??null)?$draft['date']:$start->format('Y-m-d');$label=is_string($draft['label']??null)?$draft['label']:($r['label']??'');
                $back='organization_calendar&amp;year='.V::e($year);
                $fields=V::field('date','Datum',$date,'date').V::field('label','Bezeichnung',$label);
                $form=V::dialogForm('organization_calendar&year='.$year,'holiday_save',$fields,'Speichern',['return_year'=>$year,'id'=>$r['id']??0,'holiday_revision'=>$revision]);
                return $this->organizationCalendar(['year'=>$year],'').'<dialog class="r52-row-dialog session-plan-dialog holiday-editor-dialog" id="holiday-editor-dialog" aria-labelledby="holiday-editor-title" data-return="?page='.$back.'"><header><h2 id="holiday-editor-title">'.($r?'Feiertag bearbeiten':'Feiertag anlegen').'</h2><a class="button cancel" href="?page='.$back.'" aria-label="Schließen">×</a></header><div class="session-plan-body"><div class="plan-errors"></div>'.$form.'</div></dialog>';
            }
            $zone=CalendarRules::timezone($s->organization()['timezone']);
            $start=$r?PortalStore::fromUtc($r['starts_at'])->setTimezone($zone):new \DateTimeImmutable('today',$zone);
            $end=$r?PortalStore::fromUtc($r['ends_at'])->setTimezone($zone):$start->modify('+1 day');
            $daysOnly=$start->format('H:i:s')==='00:00:00'&&$end->format('H:i:s')==='00:00:00';
            $values=['advisor'=>$r['advisor_id']??(isset($advisors[$s->actor()])?$s->actor():array_key_first($adv)??0),'kind'=>$r?self::absenceKind($r):'vacation','absence_mode'=>$daysOnly?'days':'time','start_day'=>$start->format('Y-m-d'),'end_day'=>($daysOnly?$end->modify('-1 day'):$end)->format('Y-m-d'),'start_time'=>$daysOnly?'09:00':$start->format('H:i'),'end_time'=>$daysOnly?'17:00':$end->format('H:i'),'replacement'=>$r['replacement_id']??0,'label'=>$r['label']??''];
            if($r&&$r['advisor_id']===null)$values['advisor']=0;
            $revision=$r?PortalStore::blockRevision($r):'';
            $draft=$filters['absence_draft']??[];
            if($r&&($draft['block_revision']??null)!==$revision)$draft=[];
            if(is_array($draft))foreach($values as $key=>$value)if(isset($draft[$key])&&is_string($draft[$key]))$values[$key]=$draft[$key];
            $substitutes=[0=>'Keine']+V::options($s->advisors());
            if($r&&$r['replacement_id']&&!isset($substitutes[$r['replacement_id']]))$substitutes[$r['replacement_id']]=($r['replacement_name']??'Ehemaliger Berater').' (nicht verfügbar)';
            // Keep the five reference fields visible. Time-specific and custom
            // metadata remain available, including after a failed save.
            $standardLabel=PortalStore::ABSENCE_REASONS[$values['kind']]??$choices[$values['kind']]??'';
            $moreOpen=$values['absence_mode']==='time'||($values['label']!==''&&$values['label']!==$standardLabel);
            $fields=V::select('advisor','Berater',$advisors,$values['advisor']).V::select('kind','Art',PortalStore::ABSENCE_REASONS+$choices,$values['kind']).V::field('start_day','Von',$values['start_day'],'date').V::field('end_day','Bis',$values['end_day'],'date').V::select('replacement','Vertretung',$substitutes,$values['replacement'])
                .'<details class="absence-options"'.($moreOpen?' open':'').'><summary aria-label="Weitere Angaben (Uhrzeiten, Bezeichnung)">Weitere Angaben <span>(Uhrzeiten, Bezeichnung)</span></summary><div class="absence-options-grid">'.V::select('absence_mode','Zeitraum',['days'=>'Ganze Tage','time'=>'Mit Uhrzeiten'],$values['absence_mode'])
                .'<div class="absence-time-fields">'.V::field('start_time','Beginn',$values['start_time'],'time').V::field('end_time','Ende',$values['end_time'],'time').'</div>'.V::field('label','Bezeichnung (optional)',$values['label'],'text',false).'<p class="record-context">Die Abwesenheit sperrt den gewählten Zeitraum. Eine Vertretung ist eine Zuordnung; bestehende Termine müssen gezielt übertragen oder verschoben werden.</p></div></details>';
            $back=$calendarOrigin['back']??('?page='.$page);
            $context=$calendarOrigin??[];unset($context['back']);
            $form=V::dialogForm($page,'block_add',$fields,'Speichern',$return+$context+['id'=>$r['id']??0,'block_revision'=>$revision]);
            if($calendarOrigin!==null)$form=str_replace('href="?page='.$page.'">Abbrechen','href="'.V::e($back).'">Abbrechen',$form);
            return ($calendarOrigin===null?$this->calendarRecords($page,[]):'').'<dialog class="r52-row-dialog session-plan-dialog absence-editor-dialog" id="absence-editor-dialog" aria-labelledby="absence-editor-title" data-return="'.V::e($back).'"><header><h2 id="absence-editor-title">'.($r?'Abwesenheit bearbeiten':'Abwesenheit anlegen').'</h2><a class="button cancel" href="'.V::e($back).'" aria-label="Schließen">×</a></header><div class="session-plan-body"><div class="plan-errors"></div>'.$form.'</div></dialog>';
        }
        return $this->list('Abwesenheiten',['Berater','Von','Bis','Art','Vertretung','Aktionen'],array_map(function($r)use($kinds,$return,$page){
            [$displayStart,$displayEnd]=$this->absenceDisplayDates($r);
            $reason=self::absenceKind($r);$kind=PortalStore::ABSENCE_REASONS[$reason]??($kinds[$reason]??$reason);
            $note=$r['label']!==''&&$r['label']!==$kind?'<small> · '.V::e($r['label']).'</small>':'';
            $replacement=$r['replacement_name']??'–';if($r['replacement_name']&&!$r['replacement_active'])$replacement.=' (inaktiv)';
            return [V::e($r['name']),V::e($displayStart),V::e($displayEnd),V::e($kind).$note,V::e($replacement),V::form('block_remove','','Löschen',$return+['id'=>$r['id'],'block_revision'=>PortalStore::blockRevision($r)],true,'Diese Abwesenheit wirklich löschen?',confirmationRecord:$r['name'].' · '.$kind.' · '.$displayStart.' – '.$displayEnd).'<a class="button" href="?page='.$page.'&amp;edit='.$r['id'].'">Bearbeiten</a>'];
        },$rows));
    }
    private function hoursProfileDialog(string $page,string $title,string $body):string {
        return $this->calendarRecords($page,[]).'<dialog class="r52-row-dialog session-plan-dialog hours-profile-dialog" id="hours-profile-dialog" aria-labelledby="hours-profile-title" data-return="?page='.V::e($page).'"><header><h2 id="hours-profile-title">'.V::e($title).'</h2><a class="button cancel" href="?page='.V::e($page).'" aria-label="Schließen">×</a></header><div class="session-plan-body"><div class="plan-errors"></div>'.$body.'</div></dialog>';
    }
    private function weekFields(array $days,array $week,string $hint=''):string {
        $fields='<fieldset class="organization-hours-grid"><legend>Arbeitstage und Zeiten</legend><div class="organization-hours-scroll dn-worktime-wrap" role="region" aria-label="Arbeitszeiten – bei Bedarf horizontal scrollen" tabindex="0"><div class="organization-hours-table dn-worktime-table"><div class="organization-hours-header worktime-row worktime-row--head" aria-hidden="true"><span>Wochentag</span><span>Beginn</span><span>Ende</span><span>Pause (Min.)</span></div>';
        foreach($days as $day=>$name){
            $r=$week[$day];
            $fields.='<div class="organization-hours-row worktime-row"><label class="organization-hours-day dn-day-toggle"><input type="checkbox" name="work_active_'.$day.'" value="1"'.($r['active']?' checked':'').'> '.V::e($name).'</label>'
                .'<label><span class="sr-only">Beginn '.V::e($name).'</span><input type="time" name="work_start_'.$day.'" value="'.V::e($r['start']).'" required></label>'
                .'<label><span class="sr-only">Ende '.V::e($name).'</span><input type="time" name="work_end_'.$day.'" value="'.V::e($r['end']).'" required></label>'
                .'<label><span class="sr-only">Pause '.V::e($name).'</span><input type="number" min="0" max="480" name="work_pause_'.$day.'" value="'.(int)$r['pause'].'" required></label></div>';
        }
        return $fields.'</div></div>'.($hint!==''?'<small class="organization-hours-hint">'.V::e($hint).'</small>':'').'</fieldset>';
    }
    private function calendarRegionLabel():string {
        $region=trim((string)(Organization::settings($this->s->db,$this->s->org)['company_region']??''));
        return $region!==''?$region:'Nicht ausgewählt';
    }
    private function organizationCalendar(array $filters,string $edit):string {
        $s=$this->s;$zone=CalendarRules::timezone($s->organization()['timezone']);
        $year=$filters['year']??(new \DateTimeImmutable('today',$zone))->format('Y');
        if(!is_string($year)||!preg_match('/^\d{4}$/D',$year)||(int)$year<2000||(int)$year>2100)throw new \InvalidArgumentException('Ungültiges Kalenderjahr.');
        $from=$s->local($year.'-01-01T00:00');$until=$from->modify('+1 year');
        $local=static fn($utc)=>PortalStore::fromUtc($utc)->setTimezone($zone);
        $return=['return_year'=>$year,'return_calendar'=>'organization_calendar'];
        if(str_starts_with($edit,'period-')){
            $which=substr($edit,7);$r=null;
            if(!in_array($which,['new','school'],true))$r=$s->one('SELECT * FROM calendar_periods WHERE organization_id=? AND id=?',[$s->org,PortalStore::positive($which)])??throw new \InvalidArgumentException('Zeitraum fehlt.');
            $kind=$r['kind']??($which==='school'?'school':'special');
            $draft=is_array($filters['period_draft']??null)?$filters['period_draft']:[];
            $revision=$r?PortalStore::periodRevision($r):'';
            if($r&&($draft['period_revision']??null)!==$revision)$draft=[];
            $field=static fn($key,$default)=>is_string($draft[$key]??null)?$draft[$key]:$default;
            $choices=$kind==='school'?['school'=>'Schulferien']:['special'=>'Sondertag','company'=>'Betriebsferien','bridge'=>'Brückentag'];
            if(array_key_exists($field('kind',$kind),$choices))$kind=$field('kind',$kind);
            $region=$field('region',$r['region']??(Organization::settings($s->db,$s->org)['company_region']??''));
            $regions=['Baden-Württemberg','Bayern','Berlin','Brandenburg','Bremen','Hamburg','Hessen','Mecklenburg-Vorpommern','Niedersachsen','Nordrhein-Westfalen','Rheinland-Pfalz','Saarland','Sachsen','Sachsen-Anhalt','Schleswig-Holstein','Thüringen'];
            // Existing or international organization regions remain selectable without silent conversion.
            $regionOptions=[''=>$kind==='school'?'Bitte Region auswählen':'Keine Region']+array_combine($regions,$regions);
            if($region!==''&&!isset($regionOptions[$region]))$regionOptions[$region]=$region;
            $fields=V::field('label','Bezeichnung',$field('label',$r['label']??'')).V::select('kind','Art',$choices,$kind).V::field('start','Von',$field('start',$r?$local($r['starts_at'])->format('Y-m-d'):$year.'-01-01'),'date').V::field('end','Bis',$field('end',$r?$local($r['ends_at'])->modify('-1 day')->format('Y-m-d'):$year.'-01-01'),'date');
            $regionField=V::select('region','Region',$regionOptions,$region);
            $fields.=$kind==='school'?$regionField:str_replace('name="region" required','name="region"',$regionField);
            $title=$kind==='school'?'Schulferien bearbeiten / anlegen':'Sondertag / Betriebsferien bearbeiten';
            if($kind==='school')$fields.='<p class="record-context form-field-full dn-muted">Schulferien sind nur ein Planungshinweis.</p>';
            else $fields.=V::select('closed','Auswirkung',[1=>'Arbeitsfrei – keine Termine',0=>'Nur Planungshinweis'],$field('closed',(string)($r['closed']??'1')));
            $fields.=str_replace(['<label>','rows="4"'],['<label class="form-field-full">','rows="4" maxlength="1000"'],V::area('notes','Notiz',$field('notes',$r['notes']??''),false));
            $form=V::dialogForm('organization_calendar&year='.$year,'calendar_period_save',$fields,'Speichern',$return+['id'=>$r['id']??0,'period_revision'=>$revision]);
            $back='?page=organization_calendar&amp;year='.V::e($year);
            return $this->organizationCalendar(['year'=>$year],'').'<dialog class="r52-row-dialog session-plan-dialog period-editor-dialog" id="period-editor-dialog" aria-labelledby="period-editor-title" data-return="'.$back.'"><header><h2 id="period-editor-title">'.V::e($title).'</h2><a class="button cancel" href="'.$back.'" aria-label="Schließen">×</a></header><div class="session-plan-body"><div class="plan-errors"></div>'.$form.'</div></dialog>';
        }
        $policy=$s->calendarPolicy();
        $cards='<div class="calendar-policy-grid">';
        foreach(['holiday'=>['Feiertage berücksichtigen','Gesetzliche Feiertage blockieren Buchungen und Sprechstunden.'],'school'=>['Schulferien anzeigen','Nur Planungshinweise, keine automatische Sperrung.']] as $key=>[$title,$desc])
            $cards.='<label class="calendar-toggle-card"><input type="checkbox" name="'.$key.'" value="1"'.($policy[$key]?' checked':'').'><span><strong>'.V::e($title).'</strong><small>'.V::e($desc).'</small></span></label>';
        $cards.='</div>';
        $form=str_replace('<form method="post" class="form">','<form method="post" class="form calendar-policy-form">',V::form('calendar_policy_save',$cards,'Regeln speichern',$return));
        $form=str_replace('<button type="reset" class="cancel">Abbrechen</button>','',$form);
        $h=V::panel('Kalenderregeln','<div class="dn-pad calendar-policy-body">'.$form.'</div>');
        $h.=V::panel('Kalenderjahr','<form method="get" class="calendar-year-form"><input type="hidden" name="page" value="organization_calendar"><label for="organization-calendar-year">Jahr</label><input id="organization-calendar-year" name="year" type="number" min="2000" max="2100" value="'.V::e($year).'" required><button class="primary-action">Jahr anzeigen</button></form><p class="muted">Region: '.V::e($this->calendarRegionLabel()).'. Manuell gepflegte Daten. Keine amtliche automatische Synchronisation eingerichtet.</p><div class="calendar-year-actions"><a class="button secondary-button" href="?page=organization_calendar&amp;year='.$year.'&amp;edit=import">Feiertage importieren</a></div>');
        $rows=$s->rows("SELECT * FROM calendar_blocks WHERE organization_id=? AND kind='holiday' AND starts_at<? AND ends_at>? ORDER BY starts_at,id",[$s->org,PortalStore::utc($until),PortalStore::utc($from)]);
        $days=[1=>'Montag','Dienstag','Mittwoch','Donnerstag','Freitag','Samstag','Sonntag'];
        // Preview empty calendar tables without inserting time blocks or affecting availability.
        $examples=PortalExamples::available()&&$s->role('administrator')&&(new PortalExamples($s))->present();
        $holidayRows=array_map(fn($r)=>[V::e($local($r['starts_at'])->format('d.m.Y')),V::e($days[(int)$local($r['starts_at'])->format('N')]),V::e($r['label']),'Manuell',V::form('block_remove','','Löschen',$return+['id'=>$r['id'],'holiday_revision'=>PortalStore::holidayRevision($r)],true,'Diesen Feiertag wirklich löschen?',confirmationRecord:$r['label'].' · '.$local($r['starts_at'])->format('d.m.Y')).'<a class="button" href="?page=organization_calendar&amp;year='.$year.'&amp;edit='.$r['id'].'">Bearbeiten</a>'],$rows);
        if(!$holidayRows&&$examples)$holidayRows[]=['01.01.'.$year,$days[(int)$from->format('N')],'Demo · Neujahr','Beispiel ohne Kalendersperre','Nur Vorschau'];
        $h.=V::panel('Feiertage',V::table(['Datum','Wochentag','Bezeichnung','Herkunft','Aktionen'],$holidayRows),'<a class="button primary-action" href="?page=organization_calendar&amp;year='.$year.'&amp;edit=new">+ Feiertag</a>');
        $periods=$s->rows('SELECT * FROM calendar_periods WHERE organization_id=? AND starts_at<? AND ends_at>? ORDER BY starts_at,id',[$s->org,PortalStore::utc($until),PortalStore::utc($from)]);
        foreach([false,true] as $school){
            $rows=[];foreach($periods as $r){if(($r['kind']==='school')!==$school)continue;
                $rows[]=[V::e($local($r['starts_at'])->format('d.m.Y')),V::e($local($r['ends_at'])->modify('-1 day')->format('d.m.Y')),V::e($r['label']),$school?V::e($r['region']):V::e(match($r['kind']){'bridge'=>'Brückentag','company'=>'Betriebsferien',default=>'Sondertag'}),$school?'Manuell':V::badge($r['closed']?'Arbeitsfrei':'Planungshinweis'),V::form('calendar_period_delete','','Löschen',$return+['id'=>$r['id'],'period_revision'=>PortalStore::periodRevision($r)],true,'Diesen Kalenderzeitraum wirklich löschen?',confirmationRecord:$r['label'].' · '.$local($r['starts_at'])->format('d.m.Y').' – '.$local($r['ends_at'])->modify('-1 day')->format('d.m.Y')).'<a class="button" href="?page=organization_calendar&amp;year='.$year.'&amp;edit=period-'.$r['id'].'">Bearbeiten</a>'];
            }
            if(!$rows&&$examples){
                $rows[]=$school
                    ?['12.07.'.$year,'23.07.'.$year,'Demo · Sommerferien','Beispielregion','Beispiel','Nur Vorschau']
                    :['27.12.'.$year,'31.12.'.$year,'Demo · Jahreswechsel','Betriebsferien','Keine Kalendersperre','Nur Vorschau'];
            }
            $h.=V::panel($school?'Schulferien':'Sondertage & Betriebsferien',V::table(['Von','Bis','Bezeichnung',$school?'Region':'Art',$school?'Quelle':'Status','Aktionen'],$rows),'<a class="button primary-action" href="?page=organization_calendar&amp;year='.$year.'&amp;edit=period-'.($school?'school':'new').'">+ '.($school?'Schulferien':'Sondertag / Betriebsferien').'</a>',$school?'Schulferien sind ausschließlich Planungshinweise.':'');
        }
        return $h;
    }
    public function calendarReturnPage(string $action,array $fields):string {
        $p=$fields['return_calendar']??'';
        $valid=match($action){'hours_add','hours_remove','hours_profile_save','hours_profile_delete'=>['hours','my_hours'],'block_add','block_remove'=>['absences','my_absences','organization_calendar'],'holidays_import'=>['organization_calendar'],default=>[]};
        return is_string($p)&&in_array($p,$valid,true)&&$this->allowed($p)?$p:self::actionPage($action);
    }
    /** Reference booking editor: distinct from delivery/meeting detail and destructive actions. */
    private function bookingEdit(array $r,string $back,array $return,array $draft=[]):string{
        $s=$this->s;$id=(int)$r['id'];
        $local=PortalStore::fromUtc($r['starts_at'])->setTimezone(CalendarRules::timezone($s->organization()['timezone']));
        $val=static fn(string $k,string $default):string=>is_string($draft[$k]??null)?$draft[$k]:$default;
        $advisors=$this->advisors();$advisor=$val('advisor',(string)$r['advisor_id']);
        if(!isset($advisors[$advisor]))$advisor=(string)$r['advisor_id'];
        if(!isset($advisors[$advisor]))$advisors[$advisor]=$r['advisor'];
        $reminders=PortalStore::TOPIC_REMINDERS;$reminder=$val('reminder',$r['reminder_minutes']===null?'default':(string)$r['reminder_minutes']);
        if(!isset($reminders[$reminder])&&ctype_digit($reminder)&&(int)$reminder<=10080)$reminders[$reminder]=$reminder.' Minuten vorher';
        $readonly=static fn(string $label,string $v):string=>'<label>'.V::e($label).'<input value="'.V::e($v).'" readonly></label>';
        $duration=PortalStore::durationLabel(PortalStore::slotSeconds($r));
        $fields=V::select('advisor','Berater',$advisors,$advisor)
            .$readonly('Kontakt',(string)($r['display_name']??'–'))
            .$readonly('Thema',($r['topic_name']??$r['type_name']).' ('.$duration.')')
            .V::field('date','Datum',$val('date',$local->format('Y-m-d')),'date')
            .V::field('time','Uhrzeit',$val('time',$local->format('H:i')),'time')
            .$readonly('Status','Bestätigt')
            .V::select('reminder','E-Mail-Erinnerung an beide Teilnehmer',$reminders,$reminder)
            .'<section class="booking-outlook-info"><strong>Outlook &amp; Teams</strong><p>'.($s->enabled('integrations')?'Bei eingerichteter Beraterverbindung wird die Outlook-Belegung geprüft. Änderungen werden über die freigegebene Synchronisation verarbeitet.':'Integrationen sind deaktiviert. Die Terminprüfung verwendet lokale Kalenderdaten.').'</p></section>'
            .'<section class="booking-availability"><details class="booking-rules"><summary>Verfügbarkeit <span class="booking-availability-detail"></span></summary><p>Verfügbarkeit: Sprechstunden, Beratungstermine, Arbeitszeiten, Abwesenheiten, Feiertage, Pausen und Outlook-Belegungen.</p></details><div class="booking-availability-title"><strong>Verfügbare Zeitfenster</strong><p class="booking-time-feedback" role="status" aria-live="polite">Zeitfenster werden geprüft.</p><button class="button" type="button" data-refresh-availability>Aktualisieren</button></div><div class="booking-time-grid"></div></section>';
        $hidden=['id'=>$id,'type'=>$r['type_id'],'topic'=>0,'contact'=>0,'slot_revision'=>$draft?$val('slot_revision',''):PortalStore::slotRevision($r)]+$return;
        $form=V::dialogForm('bookings','booking_update',$fields,'Speichern',$hidden);
        $form=str_replace('href="?page=bookings">Abbrechen','href="'.V::e($back).'">Abbrechen',$form);
        return '<dialog class="r52-row-dialog session-plan-dialog booking-plan-dialog" id="booking-plan-dialog" aria-labelledby="booking-plan-title" data-return="'.V::e($back).'" data-edit-booking="'.$id.'"><header><h2 id="booking-plan-title">Beratungstermin bearbeiten</h2><a class="button cancel" href="'.V::e($back).'" aria-label="Schließen">×</a></header><div class="session-plan-body"><div class="plan-errors"></div>'.$form.'</div></dialog>';
    }
    private function bookingDialog(int $id,string $back='?page=bookings',array $return=[],string $mode='edit',array $draft=[]):string{
        $s=$this->s;$this->guard('bookings');if(!in_array($mode,['edit','details','cancel','delete','calendar'],true))throw new \InvalidArgumentException('Unbekannte Terminaktion.');[$scope,$args]=$s->scope('s.advisor_id');
        $r=$s->one("SELECT s.*,".PortalStore::slotStatusSql('s')." AS display_status,COALESCE(bf.minutes,0) buffer,t.name type_name,bd.topic_name,bd.reminder_minutes,bd.advisor_reminder,COALESCE(p.public_name,u.email) advisor,u.email advisor_email,c.display_name,c.email,bc.reason,b.id booking_id,b.contact_id,(SELECT COUNT(*) FROM slot_revisions sr WHERE sr.slot_id=s.id AND sr.organization_id=s.organization_id) move_count FROM consultation_slots s LEFT JOIN slot_buffers bf ON bf.slot_id=s.id JOIN consultation_types t ON t.id=s.type_id JOIN users u ON u.id=s.advisor_id LEFT JOIN advisor_profiles p ON p.user_id=u.id LEFT JOIN bookings b ON b.slot_id=s.id LEFT JOIN booking_details bd ON bd.booking_id=b.id LEFT JOIN contacts c ON c.id=b.contact_id AND c.organization_id=s.organization_id LEFT JOIN booking_cancellations bc ON bc.booking_id=b.id WHERE s.organization_id=? AND s.id=?".$scope,[$s->org,$id,...$args])??throw new \InvalidArgumentException('Termin nicht gefunden.');
        if($r['display_status']==='reserved')$mode='details';
        if($mode==='calendar')$mode=$r['booking_id']?'details':'edit';
        if($mode==='edit'&&$r['booking_id']){
            if($s->enabled('calendar')&&$s->enabled('contacts')&&$r['status']==='booked'&&strtotime($r['starts_at'].' UTC')>time()&&!PrivacyRetention::placeholder($s,(int)$r['contact_id']))return $this->bookingEdit($r,$back,$return,$draft);
            $mode='details';
        }
        $footer='';$bookingMeta='';$bookingActions='';$previewContext=isset($return['return_booking_calendar'])?(!empty($return['return_week'])?'calendar-week':'calendar-month'):($mode==='details'?'details':'edit');
        // Carry only the generated filter keys. The preview resolves the slot again from the scoped job.
        parse_str(ltrim($back,'?'),$origin);
        $state=isset($return['return_booking_calendar'])
            ?array_intersect_key($origin,array_flip(['advisor_filter','outlook','week','month']))
            :self::bookingState($origin);
        if($state)$previewContext.='&amp;'.V::e(http_build_query($state));
        $bookedView=$r['booking_id']&&in_array($mode,['details','edit'],true);
        if($bookedView){
            $durationText=PortalStore::durationLabel(PortalStore::slotSeconds($r));
            $localStart=preg_replace('/^(\d{2}\.\d{2}\.\d{4}) /','$1 · ',$s->display($r['starts_at']));
            $h='<div class="dn-booking-detail"><div class="dn-question-summary">'.($r['status']==='booked'?'<span class="badge" data-status="booked">Bestätigt</span>':V::badge($r['status'])).'<span><small>Termin</small><strong>'.V::e($localStart).' Uhr · '.$durationText.'</strong></span></div><div class="dn-detail-grid"><div><small>Berater</small><strong>'.V::e($r['advisor']).'</strong><span>'.V::e($r['advisor_email']).'</span></div><div><small>Teilnehmer</small><strong>'.($s->enabled('contacts')?V::e($r['display_name']??'–'):'–').'</strong><span>'.($s->enabled('contacts')?V::e($r['email']??''):'').'</span></div></div>';
            $bookingMeta='<h3>Weitere Termindaten</h3><dl class="booking-meta"><div><dt>Sprechstundentyp</dt><dd>'.V::e($r['type_name']).'</dd></div><div><dt>Ende</dt><dd>'.V::e($s->display($r['ends_at'])).' Uhr</dd></div><div><dt>Terminpuffer</dt><dd>'.(int)$r['buffer'].' Min.</dd></div><div><dt>Beratungsthema</dt><dd>'.V::e($r['topic_name']??'–').'</dd></div></dl>';
        }else{
        $h='<dl class="booking-summary"><div><dt>Berater</dt><dd>'.V::e($r['advisor']).'</dd></div><div><dt>Kontakt</dt><dd>'.($s->enabled('contacts')?V::e($r['display_name']??'–').'<br>'.V::e($r['email']??''):'–').'</dd></div><div><dt>Sprechstundentyp</dt><dd>'.V::e($r['type_name']).'</dd></div><div><dt>Beratungsthema</dt><dd>'.V::e($r['topic_name']??'–').'</dd></div><div><dt>Beginn</dt><dd>'.V::e($s->display($r['starts_at'])).'</dd></div><div><dt>Ende</dt><dd>'.V::e($s->display($r['ends_at'])).'</dd></div><div><dt>Status</dt><dd>'.V::badge($r['display_status']).'</dd></div><div><dt>Terminpuffer</dt><dd>'.(int)$r['buffer'].' Min.</dd></div></dl>';
        }
        if($r['reason'])$h.='<p class="record-context">Absage: '.V::e($r['reason']).'</p>';
        if($r['display_status']==='reserved')$h.='<p class="notice">Dieses Zeitfenster ist bis zur Bestätigung oder bis zum Ablauf der Reservierung gesperrt.</p>';
        $forms='';$hidden=['id'=>$id,'slot_revision'=>PortalStore::slotRevision($r)]+$return;$future=strtotime($r['starts_at'].' UTC')>time()&&$r['status']!=='cancelled';
        if($mode==='edit'&&$future&&$s->enabled('calendar')){
            $local=PortalStore::fromUtc($r['starts_at'])->setTimezone(CalendarRules::timezone($s->organization()['timezone']))->format('Y-m-d\TH:i');
            $forms.=V::form('slot_reschedule',V::field('start','Neuer Beginn',$local,'datetime-local'),'Termin verschieben',$hidden);
            if($s->role('administrator'))$forms.=V::form('slot_transfer',V::select('advisor','Vertretung',$this->advisors(),$r['advisor_id']),'Übertragen',$hidden);
            if($r['status']==='open'&&$s->enabled('contacts'))$forms.=V::form('book_internal',V::field('name','Kontaktname').V::field('email','E-Mail','','email'),'Buchen',$hidden+['type'=>$r['type_id']]);
        }
        if($future&&in_array($mode,['edit','cancel'],true))$forms.=V::form('slot_cancel',V::field('reason','Grund'),'Stornieren',$hidden,true);
        if($mode==='cancel'&&!$future)$h.='<p class="notice error">Dieser Termin kann nicht mehr abgesagt werden.</p>';
        if($mode==='delete'){
            $reason=$s->slotDeletionReason($id);
            if($reason!==null)$h.='<p class="notice error">'.V::e($reason).'</p>';
            else $forms.=V::form('slot_delete','','Löschen',$hidden,true,'Dieses ungebuchte Zeitfenster endgültig löschen?');
        }
        if($forms!=='')$h.='<div class="booking-edit-actions">'.$forms.'</div>';
        if($bookedView){
            $url=isset($return['return_booking_calendar'])?$back.'&slot_edit='.$id:$back.'&edit='.$id;
            if($mode==='details'&&$future){
                $bookingActions='<div class="actions booking-detail-actions">';
                if($s->enabled('calendar')&&$s->enabled('contacts')&&!PrivacyRetention::placeholder($s,(int)$r['contact_id']))$bookingActions.='<a class="button secondary-button" href="'.V::e($url.'&record=edit').'">Bearbeiten</a>';
                $bookingActions.='<a class="button danger-outline" href="'.V::e($url.'&record=cancel').'">Absagen</a></div>';
            }
            $link=BookingGraphSync::link($s,(int)$r['booking_id']);$g=$s->one('SELECT state,error_code,updated_at,advisor_id,mapping_key FROM booking_graph_events WHERE organization_id=? AND booking_id=?',[$s->org,$r['booking_id']]);
            $cancelled=$r['status']==='cancelled';
            $graphState=$g['state']??'deleted';
            if(!$cancelled&&$graphState==='deleted')$graphState=BookingGraphSync::configuredFor($s,(int)$r['advisor_id'],(string)$r['email'])?'pending':'not_configured';
            if(!$cancelled&&$graphState==='synced'&&$link===''){
                $graphState=(int)$g['advisor_id']===(int)$r['advisor_id']&&!BookingGraphSync::currentMapping($s,(int)$r['advisor_id'],(string)$g['mapping_key'])?'mapping_changed':'update_pending';
            }
            if($cancelled){
                if($graphState==='deleted')$graphState='cancelled';
                elseif($graphState==='synced')$graphState='cancellation_pending';
            }
            $jobs=$s->rows('SELECT j.id,j.kind,j.due_at,j.state,d.state dispatch_state,a.result FROM delivery_jobs j LEFT JOIN delivery_transmissions d ON d.job_id=j.id AND d.generation=j.generation LEFT JOIN delivery_attempts a ON a.job_id=j.id WHERE j.organization_id=? AND j.booking_id=? ORDER BY j.due_at,j.id',[$s->org,$r['booking_id']]);
            $jobStatus=static fn($j)=>$j['dispatch_state']??($j['state']==='cancelled'?'cancelled':($j['result']??$j['state']));
            $reminders=array_values(array_filter($jobs,fn($j)=>in_array($j['kind'],['reminder','advisor_reminder'],true)));
            $canPreview=$s->role('administrator')&&$s->enabled('reminders');
            $h.='<h3>Outlook &amp; Teams</h3><div class="dn-workflow"><div class="booking-outlook"><strong>Outlook-Termin</strong>'.V::badge($graphState).'<small>'.($cancelled?'Der Beratungstermin wurde abgesagt.':($graphState==='synced'?'Outlook-Termin synchronisiert.':($graphState==='not_configured'?'Keine freigegebene Outlook-Schreibverbindung.':'Aktueller Synchronisationsstatus des Termins.'))).'</small>'.($cancelled?'':'<a class="button secondary-button" href="?calendar_export='.$id.'">Kalenderdatei (.ics)</a>').'</div><div><strong>Teams-Besprechung</strong>'.V::badge($link!==''?'synced':($cancelled?'cancelled':(in_array($graphState,['not_configured','mapping_changed'],true)?$graphState:'Link ausstehend'))).'<small>'.($link!==''?'Freigegebener Link des synchronisierten Termins.':($cancelled?'Für abgesagte Termine ist kein Beitritt möglich.':match($graphState){'mapping_changed'=>'Bitte prüfen Sie die Postfachzuordnung des Beraters.','not_configured'=>'Für diesen Termin ist kein Teams-Link freigegeben.',default=>'Microsoft 365 liefert den Link erst nach erfolgreicher Terminanlage.'})).'</small>'.($link!==''?'<a class="button secondary-button" rel="noopener noreferrer" target="_blank" href="'.V::e($link).'">Teams-Besprechung öffnen</a>':($cancelled?'':'<button class="secondary-button" type="button" disabled>Teams-Besprechung öffnen</button>')).'</div><div><strong>Erinnerungs-E-Mails</strong><small>'.($r['reminder_minutes']===null?'Standard des Sprechstundentyps':((int)$r['reminder_minutes']===0?'Keine Erinnerung vorgesehen':(int)$r['reminder_minutes'].' Minuten vor Beginn'.(!empty($r['advisor_reminder'])?' · beide Teilnehmer':''))).'</small>';
            if(!$s->enabled('reminders'))$h.=V::badge('Deaktiviert');
            elseif(!$reminders)$h.=V::badge('Keine Aufträge');
            else {
                $h.='<div class="booking-reminder-states">';
                foreach($reminders as $j)$h.='<span>'.V::e($j['kind']==='advisor_reminder'?'Berater: ':'Teilnehmer: ').V::badge($jobStatus($j)).'</span>';
                $h.='</div>';
            }
            $recipient=static function(array $j)use($s,$r):string{
                $advisor=$j['kind']==='advisor_reminder';$role=$advisor?'Berater':'Teilnehmer';
                // A pending job uses the current address. Do not present a
                // changed current address as the historical delivery recipient.
                if($j['state']!=='pending'||in_array($j['dispatch_state'],['sent','sending','unknown','superseded'],true)||!$s->enabled('contacts'))return V::e($role);
                $email=$advisor?$r['advisor_email']:$r['email'];
                return $email?V::e($email):V::e($role);
            };
            $jobRows=array_map(fn($j)=>[V::e(MailTemplates::NAMES[$j['kind']]??$j['kind']),$recipient($j),V::e($s->display($j['due_at'])),V::badge($jobStatus($j)),$canPreview?'<a class="button" href="?mail_preview='.(int)$j['id'].'&amp;return_booking='.$previewContext.'">E-Mail-Vorschau</a>':'–'],$jobs);
            // Only a persisted Graph event represents an actual synchronization
            // record. Use its last change rather than an invented scheduled time.
            if($g)$jobRows[]=['Outlook-Kalendereintrag','Berater',V::e($s->display($g['updated_at'])),V::badge($graphState),'–'];
            $h.='</div></div><h3>Versand- und Synchronisationsaufträge</h3>'.V::table(['Auftrag','Empfänger','Zeitpunkt','Status','Aktionen'],$jobRows);
            // Real recipient-specific previews: never manufacture a message or claim a scheduled dispatch.
            if($canPreview)foreach(['reminder'=>'Teilnehmer','advisor_reminder'=>'Berater'] as $kind=>$label){
                $matches=array_values(array_filter($reminders,fn($j)=>$j['kind']===$kind&&$j['state']!=='cancelled'));
                if($matches){$j=end($matches);$footer.='<a class="button secondary-button" href="?mail_preview='.(int)$j['id'].'&amp;return_booking='.$previewContext.'">E-Mail-Vorschau · '.$label.'</a>';}
            }
            $h.=$bookingMeta.$bookingActions.'</div>';
        }
        $modeLabel=match($mode){'details'=>'– Details','cancel'=>'absagen','delete'=>'löschen',default=>'bearbeiten'};
        return '<dialog class="r52-row-dialog session-plan-dialog booking-record-dialog" id="booking-record-dialog" aria-labelledby="booking-record-title" data-return="'.V::e($back).'"><header><h2 id="booking-record-title">'.($bookedView&&$mode==='details'?'Beratungstermin · '.V::e($r['topic_name']??$r['type_name']):($r['booking_id']?'Beratungstermin':'Zeitfenster').' '.$modeLabel).'</h2><a class="button cancel" href="'.V::e($back).'" aria-label="Schließen">×</a></header><div class="session-plan-body"><div class="plan-errors"></div>'.$h.'<div class="actions booking-record-footer">'.$footer.'<a class="button secondary-button" href="'.V::e($back).'">Schließen</a></div></div></dialog>';
    }
    private static function bookingView(array $filters):string {
        $requestedScope=$filters['scope']??'';
        $view=$filters['view']??(in_array($requestedScope,['series','history'],true)?$requestedScope:'list');
        if(!is_string($view)||!in_array($view,['list','series','history'],true))throw new \InvalidArgumentException('Ungültige Terminübersicht.');
        return $view;
    }
    private function bookings(array $filters=[]):string{
        $listState=self::bookingState($filters);
        $suffix=$listState?'&'.http_build_query($listState):'';
        $listBack='?page=bookings'.$suffix;
        $cancelPage='bookings'.$suffix;
        $s=$this->s;$h='';
        $edit=$filters['edit']??'';
        if($edit==='plan'){
            $s->requireModule('calendar');$s->requireModule('contacts');$s->requireRole('administrator','advisor');
            $draft=is_array($filters['booking_draft']??null)?$filters['booking_draft']:[];
            $val=static fn(string $key):string=>is_string($draft[$key]??null)?$draft[$key]:'';
            $contacts=[''=>'Kontakt auswählen',0=>'Neuen Kontakt eingeben'];foreach($s->bookingContacts() as $c)$contacts[$c['id']]=$c['display_name'].' · '.$c['email'];
            $selected=$val('contact');if(!array_key_exists($selected,$contacts))$selected='';
            $advisors=$this->advisors();$advisor=$val('advisor')?:((isset($advisors[$s->actor()]))?(string)$s->actor():'');
            $topics=[0=>'Kein Beratungsthema'];$defaults=[];
            foreach($s->rows('SELECT t.id,t.name,t.duration_minutes,d.advisor_id,d.reminder_minutes FROM consultation_topics t LEFT JOIN topic_defaults d ON d.topic_id=t.id WHERE t.organization_id=? AND t.active=1 ORDER BY t.name',[$s->org]) as $topic){
                $topics[$topic['id']]=$topic['name'].($topic['duration_minutes']!==null?' ('.$topic['duration_minutes'].' Min.)':'');
                $defaults[$topic['id']]=['advisor'=>isset($advisors[$topic['advisor_id']??0])?(int)$topic['advisor_id']:null,'reminder'=>isset($topic['reminder_minutes'])?(int)$topic['reminder_minutes']:null];
            }
            $reminders=PortalStore::TOPIC_REMINDERS;$reminders['default']='Vorgabe des Themas / Sprechstundentyps';
            $defaultDate=(new \DateTimeImmutable('tomorrow',CalendarRules::timezone($s->organization()['timezone'])))->format('Y-m-d');
            $fields=V::select('advisor','Berater',$advisors,$advisor).V::select('contact','Kontakt',$contacts,$selected)
                .'<div class="booking-new-contact">'.V::field('name','Name des Kontakts',$val('name')).V::field('email','E-Mail des Kontakts',$val('email'),'email').'</div>'
                .str_replace('<select name="topic"','<select name="topic" data-topic-defaults="'.V::e(json_encode($defaults,JSON_THROW_ON_ERROR)).'"',V::select('topic','Thema',$topics,$val('topic'))).V::field('date','Datum',$val('date')?:$defaultDate,'date').V::field('time','Uhrzeit',$val('time'),'time')
                .'<label>Status<input value="Bestätigt" readonly></label>'.V::select('reminder','E-Mail-Erinnerung an beide Teilnehmer',$reminders,$val('reminder')).V::select('type','Sprechstundentyp',$this->types(),$val('type'))
                .'<section class="booking-outlook-info"><strong>Outlook &amp; Teams</strong><p>'.($s->enabled('integrations')?'Bei eingerichteter Beraterverbindung wird die Outlook-Belegung geprüft. Teams-Link und Outlook-Termin werden erst nach erfolgreicher Synchronisation bereitgestellt.':'Integrationen sind deaktiviert. Die Terminprüfung verwendet lokale Kalenderdaten.').'</p></section>'
                .'<section class="booking-availability"><details class="booking-rules"><summary>Buchungsregeln'.($s->enabled('reminders')?'':' · Erinnerungen deaktiviert').' <span class="booking-availability-detail"></span></summary><p>Verfügbarkeit: Sprechstunden, Beratungstermine, Arbeitszeiten, Abwesenheiten, Feiertage, Pausen und Outlook-Belegungen.</p><p class="booking-policy-note">Dauer gemäß Beratungsthema, sonst gemäß Sprechstundentyp. Terminpuffer gemäß Typ. '.($s->enabled('reminders')?'Erinnerungen werden als zwei getrennte Versandaufträge angelegt.':'Das Erinnerungsmodul ist derzeit deaktiviert; es werden keine Versandaufträge angelegt.').'</p></details><div class="booking-availability-title"><strong>Verfügbare Zeitfenster</strong><p class="booking-time-feedback" role="status" aria-live="polite">Zeitfenster werden geprüft.</p><button class="button" type="button" data-refresh-availability>Aktualisieren</button></div><div class="booking-time-grid"></div></section>';
            return $this->bookings($listState).'<dialog class="r52-row-dialog session-plan-dialog booking-plan-dialog" data-return="'.V::e($listBack).'" id="booking-plan-dialog" aria-labelledby="booking-plan-title"><header><h2 id="booking-plan-title">Persönlichen Beratungstermin buchen</h2><a class="button cancel" href="'.V::e($listBack).'" aria-label="Schließen">×</a></header><div class="session-plan-body"><div class="plan-errors"></div>'.V::dialogForm($cancelPage,'booking_plan',$fields).'</div></dialog>';
        }
        if($edit!==''&&!in_array($edit,['new','series','grid'],true))return $this->bookings($listState).$this->bookingDialog(PortalStore::positive($edit),$listBack,[],is_string($filters['record']??null)?$filters['record']:'edit',is_array($filters['booking_edit_draft']??null)?$filters['booking_edit_draft']:[]);
        $view=self::bookingView($filters);
        if($view==='series')$s->requireModule('calendar');
        $tabs='<nav class="record-tabs" aria-label="Terminverwaltung">';
        foreach(['list'=>'Buchungen','series'=>'Terminserien','history'=>'Terminänderungen'] as $name=>$title){
            if($name==='series'&&!$s->enabled('calendar'))continue;
            $tabs.='<a class="secondary-button" href="?page=bookings'.($name==='list'?'':'&amp;view='.$name).'"'.($view===$name?' aria-current="page"':'').'>'.$title.'</a>';
        }
        $tabs.='</nav>';
        if($s->enabled('calendar')){
            $draft=$filters['slot_draft']??[];
            $value=static fn(string $key,string $default=''):string=>is_string($draft[$key]??null)?$draft[$key]:$default;
            $base=V::select('type','Sprechstundentyp',$this->types(),$value('type')).V::select('advisor','Berater',$this->advisors(),$value('advisor'));
            $f=$base.V::field('start','Beginn',$value('start'),'datetime-local');
            if($edit==='new')return V::panel('Einzeltermin erstellen',V::editorForm($cancelPage,'slot_create',$f));
            if($edit==='series'){
                $form=V::editorForm($cancelPage,'series_create',$f.V::field('until','Bis einschließlich',$value('until'),'date').V::field('weeks','Intervall (Wochen)',$value('weeks','1'),'number'));
                if($view==='series')$form=str_replace('href="?page=bookings"','href="?page=bookings&amp;view=series"',$form);
                return V::panel('Wiederkehrende Termine',$form);
            }
            if($edit==='grid')return V::panel('Tagesraster erstellen',V::editorForm($cancelPage,'slots_generate',$base.V::field('date','Datum',$value('date'),'date').V::field('from','Beginn',$value('from','09:00'),'time').V::field('to','Ende',$value('to','17:00'),'time').'<label class="check"><input type="checkbox" name="skip" value="1"'.($value('skip')==='1'?' checked':'').'> Konflikte überspringen, statt komplett abzubrechen</label>'));
            if($view==='series'){
                [$seriesScope,$seriesArgs]=$s->scope('x.advisor_id');$p=new PortalTablePage($s);
                $assigned=$s->role('administrator')?'':' AND sl.advisor_id=x.advisor_id';
                $held="EXISTS(SELECT 1 FROM booking_requests br WHERE br.organization_id=sl.organization_id AND br.slot_id=sl.id AND br.verify_until>UTC_TIMESTAMP())";
                $source="SELECT x.id,x.start_date,x.end_date,x.interval_weeks,t.name,COALESCE(p.public_name,u.email) advisor,SUM(CASE WHEN sl.status='open' AND sl.starts_at>UTC_TIMESTAMP() AND NOT $held THEN 1 ELSE 0 END) future_open,SUM(CASE WHEN sl.status='open' AND sl.starts_at>UTC_TIMESTAMP() AND $held THEN 1 ELSE 0 END) future_held,SUM(CASE WHEN sl.status='booked' AND sl.starts_at>UTC_TIMESTAMP() THEN 1 ELSE 0 END) future_booked FROM session_series x JOIN consultation_types t ON t.id=x.type_id JOIN users u ON u.id=x.advisor_id LEFT JOIN advisor_profiles p ON p.user_id=u.id LEFT JOIN series_slots ss ON ss.series_id=x.id LEFT JOIN consultation_slots sl ON sl.id=ss.slot_id AND sl.organization_id=x.organization_id$assigned WHERE x.organization_id=?".$seriesScope." GROUP BY x.id,x.start_date,x.end_date,x.interval_weeks,t.name,advisor";
                return $p->panel('bookings','series','Terminserien',['Typ','Berater','Von','Bis','Wochenintervall','Frei (zukünftig)','Reserviert','Gebucht (zukünftig)','Aktionen'],$source,['x.name','x.advisor','x.start_date','x.end_date','x.interval_weeks','x.future_open','x.future_held','x.future_booked'],$filters,function($r)use($s){
                    [$open,$booked,$revision,$heldCount]=$s->seriesSummary((int)$r['id']);
                    $label=($s->role('administrator')?'Gesamte Serie einschließlich übertragener Termine':'Nur eigene Termine').' · '.$r['name'].' · '.$r['advisor'].' · '.$r['start_date'].' – '.$r['end_date'].' · Frei '.$open.' · Gebucht '.$booked.($heldCount?' · '.$heldCount.' in Bestätigung bleiben reserviert':'');
                    $form=($open+$booked)?V::form('series_cancel',V::field('reason','Grund').'<label class="check"><input type="checkbox" name="include_booked" value="1"> Auch gebuchte Termine stornieren</label>',$s->role('administrator')?'Zukünftige Serie stornieren':'Eigene Termine stornieren',['id'=>$r['id'],'series_revision'=>$revision],true,confirmationRecord:$label):'–';
                    return [V::e($r['name']),V::e($r['advisor']),V::e($r['start_date']),V::e($r['end_date']),V::e($r['interval_weeks']),V::e($open),V::e($heldCount),V::e($booked),$form];
                },[1],null,'x.start_date DESC,x.id DESC','x.id DESC',$seriesArgs,['administrator','advisor'],null,$tabs.'<a class="button secondary-button" href="?page=bookings&amp;view=series&amp;edit=series">+ Terminserie</a>');
            }
        }
        $personal=$view==='list'&&isset($listState['mine']);
        [$scope,$args]=$personal?[' AND s.advisor_id=?',[$s->actor()]]:$s->scope('s.advisor_id');
        if($personal&&$s->role('administrator')){
            $tabs='<a class="button secondary-button" href="?page=bookings">Alle Beratungstermine</a>';
        }
        if($view==='history'){
            $p=new PortalTablePage($s);
            $visibleAdvisor=static function(string $value)use($s):string{
                if($s->role('administrator'))return $value;
                $text='CONVERT('.$value.' USING utf8mb4) COLLATE utf8mb4_unicode_ci';
                return "CASE WHEN LOCATE(CONVERT('@' USING utf8mb4) COLLATE utf8mb4_unicode_ci,".$text.")>0 THEN CONVERT('Beratungsteam' USING utf8mb4) COLLATE utf8mb4_unicode_ci ELSE ".$text." END";
            };
            $old=$visibleAdvisor('COALESCE(op.public_name,ou.email)');$new=$visibleAdvisor('COALESCE(np.public_name,nu.email)');
            $source='SELECT h.id,h.slot_id,h.change_kind,h.old_starts_at,h.new_starts_at,'.$old.' old_advisor,'.$new.' new_advisor,h.created_at FROM slot_revisions h JOIN consultation_slots s ON s.id=h.slot_id AND s.organization_id=h.organization_id JOIN users ou ON ou.id=h.old_advisor_id JOIN users nu ON nu.id=h.new_advisor_id LEFT JOIN advisor_profiles op ON op.user_id=ou.id LEFT JOIN advisor_profiles np ON np.user_id=nu.id WHERE h.organization_id=?'.$scope;
            $change=$p->labels('x.change_kind',['rescheduled'=>'Verschoben','transferred'=>'Übertragen','cancelled'=>'Storniert']);
            return $p->panel('bookings','history','Terminänderungen',['Termin-ID','Änderung','Alter Beginn (UTC)','Neuer Beginn (UTC)','Bisheriger Berater','Neuer Berater','Geändert (UTC)'],$source,['x.slot_id',$change,'x.old_starts_at','x.new_starts_at','x.old_advisor','x.new_advisor','x.created_at'],$filters,fn($r)=>self::plain([$r['slot_id'],['rescheduled'=>'Verschoben','transferred'=>'Übertragen','cancelled'=>'Storniert'][$r['change_kind']]??$r['change_kind'],$r['old_starts_at'],$r['new_starts_at'],$r['old_advisor'],$r['new_advisor'],$r['created_at']]),[],'x.created_at','x.id DESC','x.id DESC',$args,['administrator','advisor'],null,$tabs);
        }
        if($edit!=='')throw new \InvalidArgumentException('Termin nicht gefunden.');
        $p=new PortalTablePage($s);$zone=CalendarRules::timezone($s->organization()['timezone']);$contactsEnabled=$s->enabled('contacts');
        $approval=BookingGraphSync::listApprovals($s);$fallback="'not_configured'";
        if($approval['advisors']){
            $condition='s.advisor_id IN ('.implode(',',array_map('intval',$approval['advisors'])).')';
            // Staging is restricted to exactly the approved recipient.
            if($approval['recipient']!==null)$condition.=' AND BINARY LOWER(COALESCE(c.email,\'\'))=BINARY LOWER('.$s->db->quote($approval['recipient']).')';
            $fallback="CASE WHEN ".$condition." THEN 'pending' ELSE 'not_configured' END";
        }
        // Apply the same mailbox binding in the list, its filters and details.
        $directory=BookingGraphSync::organizerDirectory($s);$validMappings=[];
        foreach($directory?->calendarIdentities()??[] as $advisorId=>$identity)
            $validMappings[]='(g.advisor_id='.(int)$advisorId.' AND g.mapping_key='.$s->db->quote($identity).')';
        $mappingCase="WHEN g.state='synced' AND g.advisor_id=s.advisor_id AND NOT (".($validMappings?implode(' OR ',$validMappings):'0').") THEN 'mapping_changed' ";
        $contactColumns=$contactsEnabled?'c.display_name,c.email':"'–' display_name,'' email";
        $source="SELECT s.*,".PortalStore::slotStatusSql('s')." AS display_status,CASE WHEN s.status='cancelled' THEN 0 ELSE COALESCE(bf.minutes,0) END buffer,t.name type_name,bd.topic_name,bd.reminder_minutes,COALESCE(p.public_name,u.email) advisor,".$contactColumns.",bc.reason,b.id booking_id,CASE WHEN b.id IS NULL THEN '–' WHEN s.status='cancelled' AND (g.state IS NULL OR g.state='deleted') THEN 'cancelled' WHEN s.status='cancelled' AND g.state='synced' THEN 'cancellation_pending' WHEN g.state='deleted' THEN ".$fallback." ".$mappingCase."WHEN g.state='synced' AND (g.payload_hash IS NULL OR g.advisor_id<>s.advisor_id OR COALESCE(g.join_url,'')='') THEN 'update_pending' ELSE COALESCE(g.state,".$fallback.") END graph_state FROM consultation_slots s LEFT JOIN slot_buffers bf ON bf.slot_id=s.id JOIN consultation_types t ON t.id=s.type_id JOIN users u ON u.id=s.advisor_id LEFT JOIN advisor_profiles p ON p.user_id=u.id LEFT JOIN bookings b ON b.slot_id=s.id LEFT JOIN booking_details bd ON bd.booking_id=b.id LEFT JOIN contacts c ON c.id=b.contact_id AND c.organization_id=s.organization_id LEFT JOIN booking_cancellations bc ON bc.booking_id=b.id LEFT JOIN booking_graph_events g ON g.booking_id=b.id AND g.organization_id=s.organization_id WHERE s.organization_id=?".$scope;
        $bounds=$s->one('SELECT MIN(s.starts_at) range_min,MAX(s.starts_at) range_max FROM consultation_slots s WHERE s.organization_id=?'.$scope,[$s->org,...$args]);
        $local=$p->localTimestamp('x.starts_at',$bounds['range_min']??null,$bounds['range_max']??null,$zone);
        $string=static fn(string $field):string=>'CONVERT('.$field.' USING utf8mb4) COLLATE utf8mb4_unicode_ci';
        $topicName=$string('x.topic_name');$typeName=$string('x.type_name');
        $topic="CONCAT_WS(' ',COALESCE(".$topicName.",".$typeName."),CASE WHEN ".$topicName."<>".$typeName." THEN ".$typeName." END)";
        $contact="CONCAT_WS(' ',".$string('x.display_name').",".$string('x.email').")";
        $status=$p->labels('x.display_status',array_replace(V::STATUS_LABELS,['booked'=>'Bestätigt']));
        $graph=$p->labels('x.graph_state',V::STATUS_LABELS);
        // Sorting the date column must reverse the entire chronology, including times within a day.
        $columns=['x.starts_at','TIME('.$local.')',$topic,'x.advisor',$contact,$status,$graph];
        $displaySearch=["DATE_FORMAT(".$local.",'%d.%m.%Y')","CONCAT(DATE_FORMAT(".$local.",'%H:%i'),' Uhr · ',TIMESTAMPDIFF(MINUTE,x.starts_at,x.ends_at),' Min.',IF(x.buffer>0,CONCAT(' + ',x.buffer,' Min. Puffer'),''))"];
        $cells=function(array $r)use($zone,$contactsEnabled,$listBack):array {
            $url=V::e($listBack).'&amp;edit='.(int)$r['id'];
            $future=strtotime($r['starts_at'].' UTC')>time()&&$r['status']!=='cancelled';
            $action='<div class="inline-actions"><a class="button" href="'.$url.'&amp;record=details">Details</a><a class="button" href="'.$url.'">Bearbeiten</a>'.($future?'<a class="button danger-outline" href="'.$url.'&amp;record=cancel">Absagen</a>':'').'<a class="button danger-outline" href="'.$url.'&amp;record=delete">Löschen</a></div>';
            $a=PortalStore::fromUtc($r['starts_at'])->setTimezone($zone);$duration=(int)((strtotime($r['ends_at'].' UTC')-strtotime($r['starts_at'].' UTC'))/60);
            if($r['display_status']==='reserved')$action='<div class="inline-actions"><a class="button" href="'.$url.'&amp;record=details">Details</a></div>';
            $graph=$r['booking_id']?V::badge($r['graph_state']):'–';
            $topic=$r['topic_name']??$r['type_name'];
            return ['<span id="slot-'.(int)$r['id'].'">'.V::e($a->format('d.m.Y')).'</span>',V::e($a->format('H:i').' Uhr · '.$duration.' Min.').((int)$r['buffer']?' <small>+ '.(int)$r['buffer'].' Min. Puffer</small>':''),V::e($topic).($topic!==$r['type_name']?'<br><small>'.V::e($r['type_name']).'</small>':''),V::e($r['advisor']),$contactsEnabled?V::e($r['display_name']??'–').'<br><small>'.V::e($r['email']??'').'</small>':'–',$r['status']==='booked'?'<span class="badge" data-status="booked">Bestätigt</span>':V::badge($r['display_status']),$graph,$action];
        };
        return $p->panel('bookings','list',$personal?'Meine Beratungstermine':'Buchungen',['Datum','Uhrzeit','Thema','Berater','Kontakt','Status','Synchronisation','Aktionen'],$source,$columns,$filters,$cells,[3,5,6],'x.starts_at','x.starts_at DESC,x.id DESC','x.starts_at DESC,x.id DESC',$args,['administrator','advisor'],$zone,$tabs.($s->enabled('calendar')?'<a class="button secondary-button" href="?page=bookings&amp;edit=new'.V::e($suffix).'">+ Freies Zeitfenster</a><a class="button secondary-button" href="?page=bookings&amp;edit=series'.V::e($suffix).'">+ Terminserie</a><a class="button secondary-button" href="?page=bookings&amp;edit=grid'.V::e($suffix).'">+ Tagesraster</a>':''),'Outlook-Kalenderprüfung, Einladungen und Erinnerungsstatus. Termindaten werden aus der Datenbank angezeigt.',$displaySearch,$personal?['mine'=>'1']:[]);
    }
    /** Inbox state and question history use independent filters. No arbitrary return URL. */
    private static function inboxState(array $filters):array {
        return self::listState($filters,'inbox',[0,4,5]);
    }
    public static function bookingState(array $filters):array {
        $state=self::listState($filters,'list',[3,5,6]);
        if(($filters['mine']??null)==='1')$state['mine']='1';
        return $state;
    }
    private static function listState(array $filters,string $scope,array $indices):array {
        if(($filters['scope']??null)!==$scope||($filters['reset']??null)==='1')return [];
        $out=['scope'=>$scope];
        foreach(['q','column','contains','from','to','sort','direction','order','p'] as $name){
            $value=$filters[$name]??null;
            if(is_string($value)&&$value!=='')$out[$name]=mb_substr($value,0,250);
        }
        foreach($indices as $idx){
            $value=$filters['quick'][$idx]??null;
            if(is_string($value)&&$value!=='')$out['quick'][$idx]=mb_substr($value,0,250);
        }
        return $out;
    }
    public static function questionReturn(array $request):array {
        $raw=$request['inbox']??null;
        if(!is_string($raw)||strlen($raw)>14000)return [];
        $data=json_decode($raw,true,4);
        $state=is_array($data)?self::inboxState($data):[];
        return $state?['inbox'=>json_encode($state,JSON_UNESCAPED_UNICODE|JSON_INVALID_UTF8_SUBSTITUTE)]:[];
    }
    private function questions(array $filters=[]):string{
        $s=$this->s;[$scope,$args]=$s->scope('a.advisor_id');$p=new PortalTablePage($s);
        $source="SELECT q.*,c.display_name,c.email,t.name type_name,a.advisor_id,COALESCE(NULLIF(pr.public_name,''),u.email,'Nicht zugewiesen') advisor_name,CASE WHEN op.id IS NOT NULL THEN oo.starts_at END occurrence_starts,CASE WHEN op.id IS NOT NULL THEN oo.cancelled END occurrence_cancelled,op.status occurrence_status FROM questions q JOIN contacts c ON c.id=q.contact_id AND c.organization_id=q.organization_id JOIN consultation_types t ON t.id=q.type_id AND t.organization_id=q.organization_id LEFT JOIN question_assignments a ON a.question_id=q.id LEFT JOIN users u ON u.id=a.advisor_id AND u.organization_id=q.organization_id LEFT JOIN advisor_profiles pr ON pr.user_id=u.id LEFT JOIN question_occurrences qo ON qo.question_id=q.id LEFT JOIN open_session_occurrences oo ON oo.id=qo.occurrence_id LEFT JOIN open_session_plans op ON op.id=oo.plan_id AND op.organization_id=q.organization_id WHERE q.organization_id=?".$scope;
        $zone=CalendarRules::timezone($s->organization()['timezone']);
        $local=static fn(string $utc)=>PortalStore::fromUtc($utc)->setTimezone($zone)->format('d.m.Y, H:i');
        $columns=['x.type_name',"COALESCE(CAST(x.occurrence_starts AS CHAR),'Nicht zugeordnet')","CONCAT_WS(' ',x.display_name,x.email)","CONCAT_WS(' ',x.subject,x.body)",'x.advisor_name',$p->labels('x.status',V::STATUS_LABELS)];
        $search=[];
        if(($filters['scope']??null)==='inbox'&&($filters['reset']??null)!=='1'&&
           ((is_string($filters['q']??null)&&trim($filters['q'])!=='')||
            (($filters['column']??null)==='1'&&is_string($filters['contains']??null)&&trim($filters['contains'])!==''))){
            $bounds=$s->one('SELECT MIN(x.occurrence_starts) first_date,MAX(x.occurrence_starts) last_date FROM ('.$source.') x',[$s->org,...$args]);
            $time=$p->localTimestamp('x.occurrence_starts',$bounds['first_date'],$bounds['last_date'],$zone);
            $search[1]="CASE WHEN x.occurrence_starts IS NULL THEN 'Nicht zugeordnet' ELSE CONCAT(DATE_FORMAT(".$time.",'%d.%m.%Y, %H:%i'),CASE WHEN x.occurrence_cancelled=1 OR x.occurrence_status='cancelled' THEN ' (Abgesagt)' ELSE '' END) END";
        }
        $inbox=self::inboxState($filters);
        $suffix=$inbox?'&amp;inbox='.rawurlencode(json_encode($inbox,JSON_UNESCAPED_UNICODE|JSON_INVALID_UTF8_SUBSTITUTE)):'';
        return $p->panel('questions','inbox','Eingang',['Sprechstundentyp','Konkreter Termin','Kontakt','Frage','Zuständig','Status','Aktionen'],$source,$columns,$filters,fn($r)=>[V::e($r['type_name']),V::e($r['occurrence_starts']?$local($r['occurrence_starts']).($r['occurrence_cancelled']||$r['occurrence_status']==='cancelled'?' (Abgesagt)':''):'Nicht zugeordnet'),V::e($r['display_name']).'<br>'.V::e($r['email']),'<strong>'.V::e($r['subject']).'</strong><div class="prewrap">'.V::e($r['body']).'</div>',V::e($r['advisor_name']??'Nicht zugewiesen'),V::badge($r['status']),'<a class="button" href="?question_detail='.(int)$r['id'].$suffix.'">Bearbeiten</a>'.($s->role('administrator')?V::form('question_delete','','Löschen',['id'=>$r['id']],true):'')],[0,4,5],'x.occurrence_starts','x.id DESC','x.id DESC',$args,['administrator','advisor'],$zone,searchColumns:$search);
    }
    private function contacts(array $filters=[]):string{
        $s=$this->s;
        $edit=$filters['edit']??'';
        if(isset($filters['contact']))return $this->contactHistory(PortalStore::positive($filters['contact']),is_array($filters['privacy_draft']??null)?$filters['privacy_draft']:[]);
        if($edit!==''){
            $new=$edit==='new';$id=$new?0:PortalStore::positive($edit);
            $r=$new?['first_name'=>'','last_name'=>'','display_name'=>'','company'=>'','email'=>'','source'=>'manual','owner_user_id'=>$s->actor(),'notes'=>'']:Contacts::find($s->db,$s->org,$id);
            if(!$r||(!$new&&(PrivacyRetention::placeholder($s,$id)||$s->one('SELECT contact_id FROM contact_archives WHERE contact_id=?',[$id]))))throw new \InvalidArgumentException('Aktiver Kontakt fehlt.');
            $draft=is_array($filters['contact_draft']??null)?$filters['contact_draft']:[];
            $revision=$new?'':Contacts::revision($s->org,$id,$r);
            if(!$new&&($draft['contact_revision']??'')!==$revision)$draft=[];
            $value=static fn(string $key):string=>is_string($draft[$key]??null)?$draft[$key]:(string)($r[$key]??'');
            $owners=[0=>'Nicht zugewiesen']+V::options($s->rows("SELECT u.id,COALESCE(NULLIF(p.public_name,''),u.email) name FROM users u LEFT JOIN advisor_profiles p ON p.user_id=u.id WHERE u.organization_id=? ORDER BY name,u.id",[$s->org]));
            $legacy=!$new&&$r['first_name']===''&&$r['last_name']==='';
            $fields=$legacy?'<p class="record-context form-field-full">Bisheriger Name: <strong>'.V::e($r['display_name']).'</strong>. Die Einteilung in Vor- und Nachname kann ergänzt werden, ohne den bisherigen Namen automatisch zu verändern.</p>':'';
            $fields.=V::field('first_name','Vorname',$value('first_name'),'text',false).V::field('last_name','Nachname',$value('last_name'),'text',false)
                .V::field('company','Firma',$value('company'),'text',false)
                .($new?V::field('email','E-Mail',$value('email'),'email'):'<label>E-Mail<input name="email_readonly" type="email" readonly value="'.V::e($r['email']).'" aria-describedby="contact-email-note"></label>')
                .V::select('owner_user_id','Zuständig',$owners,$value('owner_user_id')?:'0')
                .V::select('source','Quelle',Contacts::SOURCES,$value('source'))
                .str_replace(['<label>','rows="4"'],['<label class="form-field-full">','rows="3"'],V::area('notes','Notizen',$value('notes'),false));
            if(!$new)$fields.='<p class="record-context form-field-full" id="contact-email-note">E-Mail-Änderungen sind nach Identitätsprüfung in der <a href="?page=contacts&amp;contact='.$id.'">Kontaktakte</a> möglich.</p>';
            $title=$new?'Kontakt anlegen':'Kontakt bearbeiten';
            $form=V::dialogForm('contacts',$new?'contact_create':'contact_rename',$fields,'Speichern',$new?[]:['id'=>$id,'contact_revision'=>$revision]);
            return $this->contacts([]).'<dialog class="r52-row-dialog session-plan-dialog contact-editor-dialog" id="contact-editor-dialog" aria-labelledby="contact-editor-title" data-return="?page=contacts"><header><h2 id="contact-editor-title">'.V::e($title).'</h2><a class="button cancel" href="?page=contacts" aria-label="Schließen">×</a></header><div class="session-plan-body"><div class="plan-errors"></div>'.$form.'</div></dialog>';
        }
        // A top-bar search spans both lists; each table can filter and page
        // through its complete own scope without loading unlimited rows.
        $scope=is_string($filters['scope']??null)?$filters['scope']:'';
        if(!in_array($scope,['active','archived'],true))$scope='';
        $reset=($filters['reset']??'')==='1';
        $get=static fn(string $key):string=>!$reset&&is_string($filters[$key]??null)?trim($filters[$key]):'';
        $q=PortalStore::text($get('q'),190,false);
        $base="SELECT c.id,c.display_name,c.company,c.email,c.first_name,c.last_name,c.source,c.owner_user_id,c.notes,a.archived_at,CASE c.source WHEN 'question' THEN 'Frage' WHEN 'booking' THEN 'Beratungstermin' WHEN 'group' THEN 'Sprechstunde' WHEN 'reminder' THEN 'Erinnerung' WHEN 'manual' THEN 'Manuell' ELSE 'Nicht erfasst' END source_label,COALESCE(NULLIF(p.public_name,''),u.email,'Nicht zugewiesen') owner_label,(SELECT COUNT(*) FROM bookings b JOIN consultation_slots sl ON sl.id=b.slot_id WHERE b.contact_id=c.id AND sl.organization_id=c.organization_id) bookings,(SELECT COUNT(*) FROM questions q WHERE q.contact_id=c.id AND q.organization_id=c.organization_id) questions FROM contacts c LEFT JOIN contact_archives a ON a.contact_id=c.id LEFT JOIN users u ON u.id=c.owner_user_id AND u.organization_id=c.organization_id LEFT JOIN advisor_profiles p ON p.user_id=u.id WHERE c.organization_id=? AND c.id NOT IN (SELECT contact_id FROM privacy_history_contacts)";
        $panels='';$totalMatched=0;
        foreach(['active'=>'Aktive Kontakte','archived'=>'Archivierte Kontakte'] as $key=>$caption){
            $archived=$key==='archived';
            $route=' FROM ('.$base.' AND a.archived_at IS '.($archived?'NOT ':'').'NULL) x';
            $columns=['x.display_name','x.company','x.email','x.source_label','x.owner_label','x.bookings','x.questions'];if($archived)$columns[]='x.archived_at';
            $total=(int)$s->one('SELECT COUNT(*) n'.$route,[$s->org])['n'];
            $inScope=$scope===''||$scope===$key;
            $query=$inScope?$q:'';
            $column=$inScope?$get('column'):'';
            $contains=$inScope?mb_substr($get('contains'),0,190):'';
            $allowed=array_map('strval',array_keys($columns));
            if(!in_array($column,$allowed,true))$column='';
            $normalized=array_map(static fn(string $field):string=>'CONVERT('.$field.' USING utf8mb4) COLLATE utf8mb4_unicode_ci',$columns);
            $needle='CONVERT(? USING utf8mb4) COLLATE utf8mb4_unicode_ci';
            $where=' WHERE 1=1';$args=[$s->org];
            if($query!==''){$where.=" AND LOCATE(".$needle.",CONCAT_WS(' ', ".implode(', ',$normalized)."))>0";$args[]=$query;}
            if($column!==''&&$contains!==''){$where.=' AND LOCATE('.$needle.','.$normalized[(int)$column].')>0';$args[]=$contains;}
            // The common Schnellfilter used to be rendered without a form
            // name and its client-side handler is skipped for remote tables.
            // Enumerate both labels over the full, tenant-isolated scope.
            $quickOptions=[];$quickSelected=[];$filterError='';
            if($contains!==''&&$column==='')$filterError='Bitte wählen Sie für „Enthält“ eine Spalte aus.';
            $requested=(!$reset&&$inScope)?($filters['quick']??[]):[];
            $invalidQuick='Dieser Schnellfilter ist nicht mehr verfügbar. Bitte neu auswählen oder die Filter zurücksetzen.';
            if(!is_array($requested)||array_diff_key($requested,[3=>true,4=>true])){
                $filterError=$invalidQuick;$requested=[];
            }
            foreach([3,4] as $idx){
                $quickOptions[$idx]=array_map('strval',array_column($s->rows('SELECT DISTINCT '.$columns[$idx].' AS label'.$route,[$s->org]),'label'));
                $option=is_string($requested[$idx]??null)?$requested[$idx]:'';
                if($option!==''&&in_array($option,$quickOptions[$idx],true)){
                    $quickSelected[$idx]=$option;$where.=' AND '.$normalized[$idx].'='.$needle;$args[]=$option;
                }elseif($option!==''||!is_string($requested[$idx]??''))$filterError=$invalidQuick;
            }
            // A stale bookmark or submitted value must never broaden this scope.
            if($filterError!=='')$where.=' AND 1=0';
            $matched=(int)$s->one('SELECT COUNT(*) n'.$route.$where,$args)['n'];
            $totalMatched+=$matched;
            $sort=$inScope?$get('sort'):'';
            if(!in_array($sort,$allowed,true))$sort='0';
            $direction=$inScope&&$get('direction')==='desc'?'desc':'asc';
            if($inScope&&preg_match('/^([0-9]+)\.(asc|desc)$/D',$get('order'),$order)&&in_array($order[1],$allowed,true)){$sort=$order[1];$direction=$order[2];}
            $size=50;$pages=max(1,(int)ceil($matched/$size));$current=$inScope?max(1,min($pages,(int)$get('p'))):1;
            $rows=$s->rows('SELECT x.*'.$route.$where.' ORDER BY '.$columns[(int)$sort].' '.strtoupper($direction).',x.id ASC LIMIT '.$size.' OFFSET '.(($current-1)*$size),$args);
            $view=[];foreach($rows as $r){
                $row=[V::e($r['display_name']),V::e($r['company']!==''?$r['company']:'–'),V::e($r['email']),V::e($r['source_label']),V::e($r['owner_label']),V::e($r['bookings']),V::e($r['questions'])];
                $actions='<a class="button" href="?page=contacts&amp;contact='.$r['id'].'">Verlauf</a>';
                $record=['id'=>$r['id'],'contact_revision'=>Contacts::revision($s->org,(int)$r['id'],$r)];
                if($archived){$row[]=V::e($r['archived_at']);$actions.=V::form('contact_restore','','Reaktivieren',$record);}
                else $actions.='<a class="button" href="?page=contacts&amp;edit='.$r['id'].'">Bearbeiten</a>'.V::form('contact_archive','','Archivieren',$record,true);
                $row[]=$actions.V::form('contact_delete','','Löschen',$record,true,'',null,$r['display_name']);$view[]=$row;
            }
            $headers=['Name','Firma','E-Mail','Quelle','Zuständig','Buchungen','Fragen'];if($archived)$headers[]='Archiviert (UTC)';$headers[]='Aktionen';
            $server=['id'=>'contacts-'.$key,'query'=>['page'=>'contacts','scope'=>$key,'q'=>$query,'column'=>$column,'contains'=>$contains,'quick'=>$quickSelected,'sort'=>$sort,'direction'=>$direction],'quick'=>$quickOptions,'total'=>$total,'matched'=>$matched,'size'=>$size,'page'=>$current];
            $notice=$filterError!==''?'<p role="alert" class="notice error">'.V::e($filterError).'</p>':'';
            $panels.=V::panel($caption,$notice.V::table($headers,$view,$server));
        }
        return ($scope===''&&$q!==''?V::panel('Suchergebnisse','<p>Suche: '.V::e($q).' · '.$totalMatched.' Treffer · <a href="?page=contacts">Suche zurücksetzen</a></p>'):'').$panels;
    }
    private function contactHistory(int $id,array $draft=[]):string {
        $s=$this->s;$s->requireRole('administrator');$s->requireModule('contacts');
        if(PrivacyRetention::placeholder($s,$id))throw new PortalDenied('Anonymisierte Statistikdaten.');
        $c=$s->one('SELECT c.display_name,c.first_name,c.last_name,c.owner_user_id,c.company,c.email,c.source,c.notes,a.archived_at,COALESCE(NULLIF(p.public_name,\'\'),u.email,\'Nicht zugewiesen\') owner_label FROM contacts c LEFT JOIN contact_archives a ON a.contact_id=c.id LEFT JOIN users u ON u.id=c.owner_user_id AND u.organization_id=c.organization_id LEFT JOIN advisor_profiles p ON p.user_id=u.id WHERE c.organization_id=? AND c.id=?',[$s->org,$id])??throw new \InvalidArgumentException('Kontakt nicht gefunden.');
        $h=V::panel('Kontaktakte','<p><strong>'.V::e($c['display_name']).'</strong></p>'.($c['company']!==''?'<p>'.V::e($c['company']).'</p>':'').'<p>'.V::e($c['email']).' · '.V::badge($c['archived_at']?'Archiviert':'active').'</p><p>Quelle: '.V::e(Contacts::SOURCES[$c['source']]??Contacts::SOURCES['unknown']).' · Zuständig: '.V::e($c['owner_label']).'</p>'.(!empty($c['notes'])?'<p class="prewrap">'.V::e($c['notes']).'</p>':''));
        $revision=Contacts::revision($s->org,$id,$c);
        $back=['id'=>$id,'return_contact'=>1];$hold=$back+['kind'=>'contact'];
        $back['contact_revision']=$revision;
        // A rejected stale form must not repopulate old data under a fresh revision.
        if(($draft['contact_revision']??'')!==$revision)$draft=array_intersect_key($draft,['reason'=>true]);
        $value=static fn(string $key,string $original):string=>is_string($draft[$key]??null)?$draft[$key]:$original;
        $h.=V::panel('Datenschutz',V::form('privacy_export_contact','<label class="check"><input type="checkbox" name="verified" value="1" required> Identität und Auskunftsberechtigung geprüft; Auszug vor Weitergabe auf Daten Dritter prüfen.</label>','Datenauszug (JSON)',$back).
            (PrivacyRetention::held($s,'contact',$id)?V::form('privacy_hold','','Löschsperre aufheben',$hold+['enabled'=>0],true):V::form('privacy_hold',V::field('reason','Begründung der Löschsperre',$value('reason','')),'Löschsperre setzen',$hold+['enabled'=>1])).
            V::form('privacy_correct',V::field('name','Bestätigter Name',$value('name',$c['display_name'])).V::field('company','Bestätigte Firma',$value('company',$c['company']),'text',false).V::field('email','Bestätigte E-Mail',$value('email',$c['email']),'email').'<label class="check"><input type="checkbox" name="verified" value="1" required> Identität und Richtigkeit der neuen Angaben geprüft.</label>','Daten berichtigen',$back));
        $bookings=$s->rows("SELECT sl.id,sl.status,sl.starts_at,sl.ends_at,t.name,COALESCE(p.public_name,'Beratungsteam') advisor FROM bookings b JOIN consultation_slots sl ON sl.id=b.slot_id JOIN consultation_types t ON t.id=sl.type_id AND t.organization_id=sl.organization_id LEFT JOIN advisor_profiles p ON p.user_id=sl.advisor_id WHERE sl.organization_id=? AND b.contact_id=? ORDER BY sl.starts_at DESC",[$s->org,$id]);
        $h.=$this->list('Beratungstermine',['Beginn','Ende','Typ','Berater','Status','Aktionen'],array_map(fn($r)=>[V::e($s->display($r['starts_at'])),V::e($s->display($r['ends_at'])),V::e($r['name']),V::e($r['advisor']),V::badge($r['status']),$this->allowed('bookings')?'<a class="button" href="?page=bookings&amp;edit='.$r['id'].'">Bearbeiten</a>':'–'],$bookings));
        $changes=$s->rows('SELECT x.kind,x.old_starts_at,x.new_starts_at,x.created_at FROM booking_self_changes x JOIN bookings b ON b.id=x.booking_id WHERE x.organization_id=? AND b.contact_id=? ORDER BY x.id DESC',[$s->org,$id]);
        if($changes)$h.=$this->list('Terminänderungen durch Teilnehmer',['Aktion','Bisheriger Termin','Neuer Termin','Erfasst'],array_map(fn($r)=>[V::e($r['kind']==='cancelled'?'Abgesagt':'Umgebucht'),V::e($s->display($r['old_starts_at'])),$r['kind']==='cancelled'?'–':V::e($s->display($r['new_starts_at'])),V::e($s->display($r['created_at']))],$changes));
        $questions=$s->rows('SELECT q.id,q.subject,q.status,t.name FROM questions q JOIN consultation_types t ON t.id=q.type_id WHERE q.organization_id=? AND q.contact_id=? ORDER BY q.id DESC',[$s->org,$id]);
        $h.=$this->list('Fragen',['Betreff','Typ','Status','Aktionen'],array_map(fn($r)=>[V::e($r['subject']),V::e($r['name']),V::badge($r['status']),$this->allowed('questions')?'<a class="button" href="?question_detail='.$r['id'].'">Bearbeiten</a>':'–'],$questions));
        $consents=$s->rows('SELECT r.status,r.consent_at,t.name FROM reminder_subscriptions r JOIN consultation_types t ON t.id=r.type_id AND t.organization_id=? WHERE r.contact_id=? ORDER BY r.id DESC',[$s->org,$id]);
        $h.=$this->list('Einwilligungen',['Typ','Status','Bestätigt (UTC)'],array_map(fn($r)=>[V::e($r['name']),V::badge($r['status']),V::e($r['consent_at'])],$consents));
        $group=$s->rows("SELECT g.status,g.attendance,o.starts_at,t.name,p.id plan_id,o.id occurrence_id FROM group_registrations g JOIN open_session_occurrences o ON o.id=g.occurrence_id JOIN open_session_plans p ON p.id=o.plan_id JOIN consultation_types t ON t.id=p.type_id WHERE p.organization_id=? AND g.contact_id=? ORDER BY o.starts_at DESC",[$s->org,$id]);
        if($group)$h.=$this->list('Gruppenanmeldungen',['Beginn','Typ','Status','Anwesenheit','Aktionen'],array_map(fn($r)=>[V::e($s->display($r['starts_at'])),V::e($r['name']),V::e(GroupRegistration::label($r['status'])),V::e(match($r['attendance']){'present'=>'Teilgenommen','absent'=>'Nicht erschienen',default=>'Nicht erfasst'}),$this->allowed('sessions')?'<a class="button" href="?page=sessions&amp;edit='.$r['plan_id'].'&amp;occurrence='.$r['occurrence_id'].'">Bearbeiten</a>':'–'],$group));
        // Use the same interval union as the report, scoped to one occurrence
        // at a time. Two devices in the same meeting are one participation.
        $records=$s->rows("SELECT o.id occurrence_id,o.starts_at,t.name,a.record_key,a.participant_key,
            a.seconds_attended,a.first_join_at,a.last_leave_at,a.intervals_json
            FROM open_session_attendees a JOIN open_session_occurrences o ON o.id=a.occurrence_id
            JOIN open_session_plans p ON p.id=o.plan_id JOIN consultation_types t ON t.id=p.type_id AND t.organization_id=p.organization_id
            WHERE p.organization_id=? AND a.email=? ORDER BY o.starts_at DESC,o.id DESC,a.record_key",[$s->org,$c['email']]);
        $byMeeting=[];$attendance=[];
        foreach($records as $record)$byMeeting[$record['occurrence_id']][]=$record;
        $canOpen=$this->allowed('reports')&&$s->enabled('consultations');
        foreach($byMeeting as $oid=>$entries){
            foreach(OpenSessionAttendance::summaries($entries) as $entry){
                $row=[V::e($s->display($entry['starts_at'])),V::e($entry['name']),V::e(($entry['duration_lower_bound']?'≥ ':'').$entry['seconds_attended'])];
                if($canOpen)$row[]='<a class="button" href="?page=reports&amp;report_tab=sessions&amp;year=all&amp;report_session='.(int)$oid.'&amp;via_contact='.$id.'">Bericht öffnen</a>';
                $attendance[]=$row;
            }
        }
        $columns=['Beginn','Typ','Sekunden anwesend'];
        if($canOpen)$columns[]='Aktionen';
        return $h.$this->list('Teilnahmen an offenen Sprechstunden',$columns,$attendance);
    }
    private function reminders(array $filters=[]):string{
        $h=(new WorkerMonitor($this->s))->render($filters).V::panel('Testwarteschlange','<p>Dieser manuelle Testlauf versendet keine Nachrichten. Der getrennte SMTP-Dienst verarbeitet ausschließlich ausdrücklich freigegebene Versandaufträge.</p>'.($this->s->smtpDispatchConfigured()?'<p>SMTP-Versand konfiguriert. Manuelle Testverarbeitung ist gesperrt.</p>':V::form('jobs_test','','Fällige Jobs im Testmodus verarbeiten')));
        $table=new PortalTablePage($this->s);
        $subs='SELECT r.id,c.display_name,c.email,t.name,r.status,r.consent_at FROM reminder_subscriptions r JOIN contacts c ON c.id=r.contact_id JOIN consultation_types t ON t.id=r.type_id AND t.organization_id=c.organization_id WHERE c.organization_id=?';
        $subscriptions=$table->panel('reminders','consents','Separate Terminankündigungs-Einwilligungen',['Kontakt','E-Mail','Typ','Status','Bestätigt (UTC)','Aktionen'],$subs,
            ['x.display_name','x.email','x.name',$table->labels('x.status',V::STATUS_LABELS),'x.consent_at'],$filters,fn($r)=>[V::e($r['display_name']),V::e($r['email']),V::e($r['name']),V::badge($r['status']),V::e($r['consent_at']),($r['status']!=='revoked'?V::form('subscription_revoke','','Widerrufen',['id'=>$r['id']],true,'Diese Einwilligung widerrufen? Der Einwilligungsnachweis wird nicht gelöscht.',confirmationRecord:$r['display_name'].' · '.$r['email'].' · '.$r['name']):'–').(in_array($r['status'],['active','paused'],true)?V::form('subscription_pause','',$r['status']==='active'?'Pausieren':'Fortsetzen',['id'=>$r['id'],'paused'=>$r['status']==='active'?1:0]):'')],[3],'x.consent_at');
        $jobs='SELECT COALESCE(d.state,CASE WHEN j.state=\'cancelled\' THEN \'cancelled\' ELSE COALESCE(a.result,j.state) END) status_key,COALESCE(d.attempts,a.attempts,0) attempt_count,COALESCE(d.next_attempt_at,a.next_attempt_at) next_attempt,j.id,j.booking_id,j.kind,j.due_at,j.state,j.processed_at,a.attempts,a.result,a.next_attempt_at,COALESCE(d.error_code,a.error_code) error_code,a.rendered_bytes,d.state dispatch_state,d.attempts dispatch_attempts,d.next_attempt_at dispatch_next,CASE WHEN j.kind=\'advisor_reminder\' THEN u.email ELSE c.email END current_recipient FROM delivery_jobs j LEFT JOIN delivery_attempts a ON a.job_id=j.id LEFT JOIN delivery_transmissions d ON d.job_id=j.id AND d.generation=j.generation LEFT JOIN bookings b ON b.id=j.booking_id LEFT JOIN consultation_slots sl ON sl.id=b.slot_id AND sl.organization_id=j.organization_id LEFT JOIN contacts c ON c.id=b.contact_id AND c.organization_id=j.organization_id AND sl.id IS NOT NULL LEFT JOIN users u ON u.id=sl.advisor_id AND u.organization_id=j.organization_id WHERE j.organization_id=?';
        $delivery=$table->panel('reminders','delivery','Beratungstermine · Versandaufträge',['Auftrag','Empfänger (aktuell)','Fällig (UTC)','Status','Buchung','Versuche','Nächster Versuch (UTC)','Fehlercode','Größe','Aktionen'],$jobs,
            [$table->labels('x.kind',MailTemplates::NAMES),"COALESCE(x.current_recipient,'–')",'x.due_at',$table->labels('x.status_key',V::STATUS_LABELS),'x.booking_id','x.attempt_count','x.next_attempt','x.error_code','x.rendered_bytes'],$filters,fn($r)=>[V::e(MailTemplates::NAMES[$r['kind']]??$r['kind']),V::e($r['current_recipient']??'–'),V::e($r['due_at']),V::badge($r['dispatch_state']??($r['state']==='cancelled'?'cancelled':($r['result']??$r['state']))),V::e($r['booking_id']),V::e($r['dispatch_attempts']??$r['attempts']??0),V::e($r['dispatch_next']??$r['next_attempt_at']),V::e($r['error_code']),V::e($r['rendered_bytes']),'<a class="button" href="?mail_preview='.(int)$r['id'].'">Entwurf ansehen</a>'.(!$r['dispatch_state']&&$r['state']==='pending'&&$r['result']==='failed'?V::form('job_retry','','Wiederholen',['id'=>$r['id']]):'')],[3],'x.due_at');
        $mail=new MailWorkspace($this->s);
        return $delivery.$subscriptions.$mail->announcementList().$mail->messageHistory($filters,'reminders',false).'<details class="reminder-operations" id="reminder-monitor"'.(($filters['monitor']??'')==='1'?' open':'').'><summary>Betriebsmonitor &amp; Testwarteschlange</summary><div class="reminder-operations-content">'.$h.'</div></details>';
    }
    public function consentPage(string $purpose,string $result=''):string {
        if(!in_array($purpose,['confirm','revoke'],true))throw new \InvalidArgumentException('Ungültiger Vorgang.');
        $title=$purpose==='confirm'?'Terminankündigungen bestätigen':'Terminankündigungen abbestellen';
        $body=$result!==''?'<p class="notice">'.V::e($result).'</p>':'<p>Der Link allein ändert noch keine Einstellung. Bitte bestätigen Sie den Vorgang.</p>'.V::form('consent_'.$purpose,V::field('token','Bestätigungscode','','password'),$purpose==='confirm'?'Einwilligung bestätigen':'Einwilligung widerrufen');
        return V::shell($title,V::panel($title,$body),$this->s);
    }
    private function landingPreview(array $filters):string {
        $id=PortalStore::positive($filters['id']??'');
        $variant=$filters['variant']??'draft';
        if(!is_string($variant)||!in_array($variant,['draft','live'],true))throw new PortalDenied('Ungültige Vorschau.');
        $r=$this->s->landingRecord($id);
        if($variant==='live'&&$r['published_json']===null)throw new PortalDenied('Nicht veröffentlicht.');
        $d=json_decode($variant==='live'?$r['published_json']:$r['draft_json'],true,16,JSON_THROW_ON_ERROR);
        $buttons='<a class="button" href="?page=landing&amp;edit='.$id.'">Zur Bearbeitung</a>'.($this->allowed('theme')?'<a class="button" href="?page=theme&amp;theme_type='.$id.'">Design</a>':'');
        $options='<option value="desktop">Desktop · 1366 px</option><option value="tablet">Tablet · 768 px</option><option value="mobile">Mobil · 390 px</option><option value="small">Mobil · 320 px</option>';
        $controls='<div class="theme-preview-switch"><label>Gerät<select id="landing-preview-width">'.$options.'</select></label><label>Darstellung<select id="landing-preview-mode"><option value="light">Hell</option><option value="dark">Dunkel</option></select></label><button type="button" class="secondary-button" id="landing-preview-dialog">Kontakt-Dialog</button><button type="button" class="secondary-button" id="landing-preview-header">Zum Header</button><button type="button" class="secondary-button" id="landing-preview-footer">Zum Footer</button></div>';
        $view='<div id="landing-preview-viewport" class="landing-inspection-viewport"><div class="landing-inspection-canvas"><iframe title="Landingpage – Vorschau" id="landing-preview-frame" sandbox="allow-same-origin" src="?preview_frame='.$id.'&amp;variant='.$variant.'"></iframe></div></div>';
        return V::shell($variant==='live'?'Landingpage – Veröffentlicht':'Landingpage – Entwurf',V::panel('Ansicht','<div class="landing-inspection">'.$controls.$view.'</div>'),$this->s,$this->nav(),'landing',headingActions:$buttons,description:($d['title']??'').' · Vorschau ohne Datenübermittlung.');
    }
    public function publicPage(int $type,bool $preview=false,string $message='',bool $designer=false,string $inspection='',int $occurrence=0):string {
        $s=$this->s;$pageId=$type;
        if($inspection!==''){
            if(!$pageId||$designer||!in_array($inspection,['draft','live'],true))throw new PortalDenied('Ungültige Vorschau.');
            $this->guard('landing');$preview=true;
        }
        $publishedInspection=$inspection==='live';
        if(($preview||$designer)&&$pageId)$this->guard('landing');if($pageId){$type=$s->landingType($pageId,$publishedInspection||(!$preview&&!$designer));$s->publicPageId=$pageId;}
        if($publishedInspection)$d=$s->publicLanding($type);
        elseif($designer){
            $s->requireRole('administrator');
            if(!empty($s->user['mfa_setup_required']))throw new PortalDenied('Mehrfaktor-Anmeldung zuerst einrichten.');
            if($pageId){$this->guard('landing');$r=$s->landingRecord($pageId);$d=json_decode($r['draft_json'],true,16,JSON_THROW_ON_ERROR);}
            else $d=['title'=>'Offene KI-Sprechstunde','lead'=>'Sie haben Fragen zu KI? Wir nehmen uns Zeit für Sie.','intro'=>'Stellen Sie Ihre Fragen rund um künstliche Intelligenz – von den ersten Schritten über den Einsatz im Unternehmen bis hin zur Automatisierung von Prozessen. Auch Unsicherheiten und Bedenken haben hier ihren Platz.','claim'=>'Kostenlos, unverbindlich und ohne Anmeldung.','question_label'=>'Was möchten Sie über KI wissen?','join_label'=>'Zur KI-Sprechstunde','sections'=>['appointment','advisors','questions'],'privacy'=>'','imprint'=>''];
        }elseif($preview){$this->guard('landing');$r=$s->landingRecord($pageId);$d=json_decode($r['draft_json'],true,16,JSON_THROW_ON_ERROR);}
        else $d=$s->publicLanding($type);
        if($pageId&&!$publishedInspection&&($preview||$designer)){$d=(new OpenSessionPlans($s))->attach($d,$pageId,$type,true,$occurrence);$type=(int)($d['open']['type_id']??$type);}
        $h=$preview&&!$designer&&$inspection===''?'<div class="notice" role="status">Entwurf (nicht öffentlich) – keine Übermittlung möglich.</div>':'';
        if($occurrence&&isset($d['open'])) {
            $chosen=$d['open'];
            $h.='<div class="notice" data-preview-occurrence="'.$occurrence.'">'.V::e($chosen['preview_label']).'</div>';
        }
        // Verified R02 landing design, 16 December 2026: asymmetric blue hero, portrait and question-first form.
        $profiles=[];
        if(in_array('advisors',LandingSections::get($d),true)){
            // A specific appointment preview must not inherit another advisor's identity.
            if(!$occurrence)$profiles=$s->rows("SELECT DISTINCT p.user_id,p.public_name,p.public_email,p.public_phone,p.bio,p.public_company,p.public_website,p.public_contact_visible FROM advisor_profiles p JOIN users u ON u.id=p.user_id AND u.active=1 JOIN user_roles ur ON ur.user_id=u.id JOIN roles r ON r.id=ur.role_id AND r.code='advisor' JOIN consultation_slots sl ON sl.advisor_id=u.id AND sl.organization_id=u.organization_id WHERE u.organization_id=? AND p.published=1 AND sl.type_id=? AND sl.status<>'cancelled' AND sl.ends_at>UTC_TIMESTAMP() ORDER BY p.public_name",[$s->org,$type]);
        }
        if(in_array('advisors',LandingSections::get($d),true)){
            $host=$d['open']['host']??($designer&&!$type?$s->actor():0);
            if($host&&($p=OpenConsultation::host($s,(int)$host,$publishedInspection||!$preview||!$s->role('administrator')))){
                if($p['public_name']!==null){$p['user_id']=$p['id'];$profiles=array_values(array_filter($profiles,fn($r)=>(int)$r['user_id']!==(int)$p['id']));array_unshift($profiles,$p);}
                elseif($designer&&PortalImages::exists($s,'public_avatar',(int)$host))array_unshift($profiles,['user_id'=>$host,'public_name'=>'Gastgeber','bio'=>'','public_phone'=>'','public_email'=>'']);
            }
        }
        foreach($profiles as &$publicProfile){
            if(isset($publicProfile['public_contact_visible'])&&!(int)$publicProfile['public_contact_visible']){
                foreach(['public_email','public_phone','public_website'] as $key)$publicProfile[$key]='';
            }
        }
        unset($publicProfile);
        $portrait='';$heroCaption='';$portraitOwner=0;$portraitProfile=null;
        $design=ThemeDesigner::effective($d,ThemeDesigner::global($s));
        // Assigned open-session host always wins. Otherwise retain the original first-avatar preference.
        $hostId=(int)($d['open']['host']??0);
        foreach($profiles as $p)if((int)$p['user_id']===$hostId){$portraitProfile=$p;break;}
        if(!$portraitProfile)foreach($profiles as $p)if(PortalImages::exists($s,'public_avatar',(int)$p['user_id'])){$portraitProfile=$p;break;}
        $portraitProfile??=$profiles[0]??null;
        $layout=LandingLayout::resolve($s,$design,(int)($portraitProfile['user_id']??0),$pageId);$design=$layout['design'];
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
            $eyebrow=(match($o['series_repeat']??$o['repeat']){'weekly'=>$weekday,'biweekly'=>'Alle zwei Wochen · '.$weekday,'monthly'=>'Monatlich',default=>'Einmaliger Termin'}).' · '.($o['format']==='online'?PersonalConnections::label($o):($o['format']==='hybrid'?'Hybrid':'Vor Ort'));
        }
        $title=V::e($d['title']);
        if(preg_match('/^(Offene[rns]?) (.+)$/u',$d['title'],$parts))$title='<span>'.V::e($parts[1]).'</span><span>'.V::e($parts[2]).'</span>';
        $appointment=in_array('appointment',LandingSections::get($d),true)?OpenConsultation::panel($s,$d,$preview,$pageId):'';
        $hero='<section class="landing-hero hero'.($portrait!==''?' has-portrait':'').'" aria-labelledby="headline"><div class="wrap hero-inner"><div class="hero-content">'.($eyebrow!==''?'<p class="eyebrow">'.V::e($eyebrow).'</p>':'').'<h1 id="headline">'.$title.'</h1>'.(!empty($d['lead'])?'<p class="lead">'.V::e($d['lead']).'</p>':'').'<p class="desc"><span class="hero-intro-text">'.nl2br(V::e($d['intro'])).'</span>'.(!empty($d['claim'])?' <strong class="hero-claim">'.V::e($d['claim']).'</strong>':'').'</p>'.($appointment!==''?'<div class="hero-appointment">'.$appointment.'</div>':'').'</div></div>'.$portrait.$heroCaption.'</section>';


        $topics=$s->rows('SELECT c.id,c.name FROM consultation_topics c JOIN type_topics x ON x.topic_id=c.id WHERE c.organization_id=? AND c.active=1 AND x.type_id=? ORDER BY c.name',[$s->org,$type]);
        if($pageId&&isset($d['open']['occurrence_id'])&&empty($d['open']['preview_state'])&&GroupRegistration::capacity($d['open'])>0&&in_array('appointment',LandingSections::get($d),true))$h.=str_replace('<section class="panel">','<section id="group-register" class="panel">',(new GroupRegistration($s))->publicForm($d,$pageId,$preview));
        $contact=V::field('name','Name').V::field('email','E-Mail','','email').'<label class="check"><input type="checkbox" name="privacy" value="1" required> Datenschutzhinweise zur Kenntnis genommen.</label>';
        // Only the neutral style sample may display modules unavailable to the organization.
        $sampleOnly=$designer&&!$pageId;
        foreach(LandingSections::get($d) as $section){
            if($section==='appointment'){
                // Appointment is part of the hero, as in R02.
            }elseif($section==='topics'){
                if($topics)$h.=V::panel('Beratungsthemen','<ul>'.implode('',array_map(fn($r)=>'<li>'.V::e($r['name']).'</li>',$topics)).'</ul>');
                elseif($preview)$h.=V::panel('Beratungsthemen','<p>Keine zugeordneten Themen.</p>');
            }elseif($section==='advisors'){
                foreach($profiles as $p)if((int)$p['user_id']!==$portraitOwner)$h.=V::panel($p['public_name'],(PortalImages::exists($s,'public_avatar',(int)$p['user_id'])?'<img class="preview-image" alt="Öffentlicher Avatar" src="?image=public_avatar&amp;owner='.(int)$p['user_id'].'">':'').'<div class="prewrap">'.V::e($p['bio']).'</div>'.(!empty($p['public_company'])?'<p>'.V::e($p['public_company']).'</p>':'').'<p>'.V::e($p['public_email']).' '.V::e($p['public_phone']).(!empty($p['public_website'])?' <a href="'.V::e($p['public_website']).'">Website ↗</a>':'').'</p>');
                if($preview&&!$profiles)$h.=V::panel('Ihr Ansprechpartner','<p>Den gewünschten Gastgeber und öffentlichen Avatar im Profil hinterlegen.</p>');
            }elseif($section==='bookings'&&($preview||$type)&&($sampleOnly||($s->enabled('appointments')&&$s->enabled('calendar')&&$s->enabled('contacts')))){
                if($preview){$h.=V::panel('Persönlichen Beratungstermin vereinbaren','<fieldset disabled class="landing-preview-fields">'.V::select('slot','Verfügbare Termine',[0=>'Termin auswählen']).$contact.'<button class="landing-cta">Bestätigungslink anfordern</button></fieldset>');continue;}
                $p=(new BookingPolicy($s))->get($type);$info='<p class="muted">Buchbar bis zu '.(int)$p['horizon_days'].' Tage im Voraus'.($p['lead_hours']?', mindestens '.(int)$p['lead_hours'].' Stunden Vorlauf':'').'.</p>';
                if(!(new MessageOutbox($s))->configured()){$h.=V::panel('Persönlichen Beratungstermin vereinbaren',$info.'<p>Die Online-Buchung ist noch nicht freigegeben. Bitte wenden Sie sich an die Organisation.</p>');continue;}
                $options=[];$offers=[];
                foreach($s->publicSlots($type) as $r){
                    $options[$r['id']]=$s->display($r['starts_at']).' – '.$r['advisor'];
                    $offers['offer_revision_'.$r['id']]=IndividualBooking::offerRevision($pageId,$type,$r,$d['privacy']);
                }
                $h.=V::panel('Persönlichen Beratungstermin vereinbaren',$info.($options?V::form('public_book',V::select('slot','Verfügbare Termine ('.$s->organization()['timezone'].')',$options).$contact,'Bestätigungslink anfordern',['type'=>$pageId,'offer_type'=>$type]+$offers):'<p>Derzeit keine freien Termine.</p>'));
            }elseif($section==='reminders'&&($preview||$type)&&($sampleOnly||$s->enabled('reminders'))){
                if($preview){$h.=V::panel('Erinnern Sie mich an die Sprechstunde','<fieldset disabled class="landing-preview-fields">'.$contact.'<button class="landing-cta">Einwilligung anfragen</button></fieldset>');continue;}
                $h.=V::panel('Erinnern Sie mich an die Sprechstunde','<p>Freiwillig und unabhängig von Buchung oder Frage. '.((new MessageOutbox($s))->configured()?'Bestätigen Sie Ihre Einwilligung über den Link in der Bestätigungsmail.':'Der E-Mail-Versand ist noch nicht freigegeben.'). ' <a href="?consent=revoke">Einwilligung widerrufen</a>.</p>'.V::form('public_subscribe',$contact.'<label class="check"><input type="checkbox" name="consent" value="1" required> Ich möchte Terminankündigungen per E-Mail erhalten.</label>','Einwilligung anfragen',['type'=>$pageId,'offer_type'=>$type,'notice_revision'=>PortalStore::noticeRevision($pageId,$type,'reminders',$d['privacy'])]));
            }elseif($section==='questions'&&($preview||$type)&&($sampleOnly||$s->enabled('questions'))){
                // The live editor needs the markup to toggle visibility without reloading.
                if(!$designer&&!ThemeDesign::questionFormVisible($design))continue;
                $topic=$topics?V::select('topic','Beratungsthema',[0=>'Ohne Zuordnung']+V::options($topics),disabled:$preview):'';
                $h.=LandingReference::question($pageId,$d,$topic,$preview,$type);
            }elseif($preview){
                $module=match($section){'bookings'=>'appointments','reminders'=>'reminders','questions'=>'questions',default=>null};
                $flags=array_column($s->rows('SELECT module_code,enabled FROM organization_modules WHERE organization_id=?',[$s->org]),'enabled','module_code');
                $missing=$module?Modules::missing($flags,$module):[];
                if($section==='bookings'&&!$s->enabled('calendar'))$missing=array_values(array_unique([...$missing,...Modules::missing($flags,'calendar')]));
                $labels=['consultations'=>'Sprechstunden','appointments'=>'Beratungstermine','contacts'=>'Kontakte','questions'=>'Fragen','calendar'=>'Kalender / Arbeitszeiten','reminders'=>'Erinnerungen','integrations'=>'Integrationen & Konnektoren','reports'=>'Auswertungen'];
                $h.=V::panel(LandingSections::LABELS[$section],'<p data-unavailable-section="'.V::e($section).'">'.V::e($missing?'Nicht verfügbar. Fehlende Module: '.implode(', ',array_map(fn($k)=>$labels[$k]??$k,$missing)).'.':'Formular derzeit nicht verfügbar.').'</p>');
            }
        }
        $company=Organization::settings($s->db,$s->org);
        $companyAddress=implode(' · ',array_filter([$s->organization()['name'],trim(($company['company_street']??'').' '.($company['company_house_number']??'')),trim(($company['company_postal_code']??'').' '.($company['company_city']??''))]));
        return V::shell($d['title'],$h,$s,[],'',$message,false,$design,['privacy'=>$d['privacy'],'imprint'=>$d['imprint'],'contact'=>$d['footer_contact_url']??''],($preview?'?preview=':'?public=').$pageId.($preview&&$occurrence?'&preview_occurrence='.$occurrence:''),$hero,['phone'=>$d['header_phone']??(($profiles[0]['public_phone']??'')?:($company['company_phone']??'')),'email'=>$d['header_email']??(($profiles[0]['public_email']??'')?:($company['company_email']??'')),'site'=>$d['header_site']??(($profiles[0]['public_website']??'')?:($company['company_website']??'')),'address'=>$d['footer_address']??$companyAddress,'logo_tint'=>$d['logo_tint']??'original','layout_keys'=>$layout['keys']],$designer||$inspection!=='');
    }
    public static function actionPage(string $action):string {
        return match($action){
            'attendance_archive_enable','attendance_archive_disable'=>'reports','modules','module_toggle','module_add','module_delete'=>'modules','portal_design_save'=>'portal_design','organization','branding','organization_display_name'=>'organization','user_create','user_active','user_role','user_roles','user_identity','profile_user','user_advisor_grant','user_delete'=>'users',
            'offer_duplicate','offer_delete','type_create','type_update','type_active','type_delete','type_policy','landing_assign'=>'types','topic_create','topic_update','topic_delete','topic_active','topic_link','topic_unlink'=>'topics',
            'group_attendance','session_save','session_move','session_edit_occurrence','session_attendance','session_attendance_delete','session_occurrence_delete','session_delete','session_cancel','session_cancel_occurrence'=>'sessions','landing_save','landing_publish','landing_unpublish','landing_restore','landing_delete'=>'landing','advisor_create','advisor_grant','advisor_active','advisor_delete','profile_state','profile','public_layout_admin'=>'profiles','profile_self','public_layout_self','personal_preferences','personal_name'=>'account',
            'calendar_policy_save','calendar_period_save','calendar_period_delete','holiday_save'=>'organization_calendar','hours_org_save'=>'hours','hours_add','hours_remove','hours_profile_save','hours_profile_delete','block_add','block_remove','holidays_import'=>'calendar','slot_create','series_create','slot_cancel','slot_delete','slot_transfer','slot_reschedule','series_cancel','slots_generate','book_internal','booking_plan','booking_update'=>'bookings',
            'privacy_save','privacy_apply','privacy_hold','privacy_correct'=>'privacy','graph_reconcile'=>'integrations','mail_announcement_save','mail_announcement_reset','mail_template_save','mail_template_reset','mail_retry','mail_cancel'=>'mail','question','question_note','question_answer','question_send','question_delete'=>'questions','contact_create','contact_rename','contact_archive','contact_restore','contact_delete'=>'contacts','jobs_test','job_retry','subscription_revoke','subscription_pause'=>'reminders','password'=>'account',default=>throw new PortalDenied('Aktion nicht verfügbar.')
        };
    }
    public function act(string $action,array $f,array $uploads=[]):string {
        $s=$this->s;$org=$s->org;
        $str=static function(string $k)use($f):string{if(!is_string($f[$k]??''))throw new \InvalidArgumentException('Ungültige Eingabe.');return $f[$k]??'';};
        $i=static fn($k)=>PortalStore::positive($str($k));
        $bool=static function(string $k)use($str):bool{$v=$str($k);if(!in_array($v,['0','1'],true))throw new \InvalidArgumentException('Ungültiger Status.');return $v==='1';};
        $page=self::actionPage($action);
        $this->guard($page);
        if($page==='calendar')$s->requireModule('calendar');
        $s->mutationModule($page==='calendar'?'calendar':(self::PAGES[$page][1]?:null));
        try{switch($action){
            case 'privacy_save':$rules=[];foreach(PrivacyRetention::CATEGORIES as $key=>$label)$rules[$key]=$str('days_'.$key);(new PrivacyRetention($s))->save($rules,$bool('automatic'));break;
            case 'privacy_apply':(new PrivacyRetention($s))->apply($str('digest'),$str('approved')==='1');break;
            case 'privacy_hold':(new PrivacyRetention($s))->hold($str('kind'),$i('id'),$bool('enabled'),$str('reason'));break;
            case 'privacy_correct':(new PrivacyRetention($s))->correct($i('id'),$str('name'),$str('email'),$str('verified')==='1',array_key_exists('company',$f)?$str('company'):null,$str('contact_revision'));break;
            case 'module_toggle':$s->setModule($str('module'),$bool('enabled'));break;
            case 'module_add':$s->addModule($str('module'));break;
            case 'module_delete':$s->removeModule($str('module'));break;
            case 'modules':$values=$f['modules']??[];if(!is_array($values))throw new \InvalidArgumentException('Ungültige Module.');$s->setModules($values);break;
            case 'organization':$s->transaction(function()use($s,$org,$str,$f){
                // Timezone changes cannot silently reinterpret working hours or booked intervals.
                if($str('timezone')!==$s->organization()['timezone']&&($s->one("SELECT p.id FROM open_session_plans p JOIN open_session_occurrences o ON o.plan_id=p.id WHERE p.organization_id=? AND p.status<>'cancelled' AND o.cancelled=0 AND o.ends_at>UTC_TIMESTAMP() LIMIT 1",[$org])||$s->one('SELECT id FROM working_hours WHERE organization_id=? LIMIT 1',[$org])||$s->one('SELECT id FROM calendar_blocks WHERE organization_id=? AND ends_at>UTC_TIMESTAMP() LIMIT 1',[$org])||$s->one('SELECT id FROM calendar_periods WHERE organization_id=? AND ends_at>UTC_TIMESTAMP() LIMIT 1',[$org])||$s->organizationHours()!==null||$s->one("SELECT id FROM consultation_slots WHERE organization_id=? AND status<>'cancelled' AND ends_at>UTC_TIMESTAMP() LIMIT 1",[$org])))throw new \InvalidArgumentException('Vor Zeitzonenwechsel Arbeitszeiten, künftige Termine und Sperren bereinigen.');
                Organization::update($s->db,$org,$str('name'),$str('timezone'));
                if(array_key_exists('brand_name',$f))Organization::saveBranding($s->db,$org,['brand_name'=>$str('brand_name')]);
                foreach(['company_street','company_house_number','company_postal_code','company_city','company_country','company_region','company_phone','company_email','company_website','company_imprint','company_privacy'] as $key)if(array_key_exists($key,$f)){
                    $v=PortalStore::text($str($key),in_array($key,['company_imprint','company_privacy'],true)?2000:254,false);
                    if($v!==''&&$key==='company_email')$v=ContactInput::email($v);
                    if($v!==''&&in_array($key,['company_website','company_imprint','company_privacy'],true))$v=PortalStore::legalUrl($v);
                    $s->setting($key,$v);
                }
                $s->audit('organization.updated','organization',$org);});break;
            case 'portal_design_save':(new PortalDesignWorkspace($s))->save($f);break;
            case 'organization_display_name':
                $s->transaction(function()use($s,$org,$str){
                    Organization::saveBranding($s->db,$org,['brand_name'=>$str('brand_name')]);
                    $s->audit('branding.updated','organization',$org);
                });
                break;
            case 'branding':$b=[];foreach(['brand_name','primary_color','secondary_color','theme','density'] as $k)$b[$k]=$str($k);$s->transaction(function()use($s,$org,$b){Organization::saveBranding($s->db,$org,$b);$s->audit('branding.updated','organization',$org);});break;
            case 'user_create':$s->transaction(function()use($s,$org,$str,$f){
                $email=ContactInput::email($str('email'));$name=array_key_exists('name',$f)?ContactInput::name($str('name')):'';
                if(array_key_exists('confirm_password',$f)&&$str('password')!==$str('confirm_password'))throw new \InvalidArgumentException('Die Passwörter stimmen nicht überein.');
                if($s->one('SELECT id FROM users WHERE organization_id=? AND email=?',[$org,$email]))throw new \InvalidArgumentException('Diese Login-E-Mail ist bereits vorhanden.');
                $id=Users::create($s->db,$org,$email,$str('password'),$str('role'));$this->savedUserId=$id;
                if($name!==''){$s->setting('personal_'.$id,json_encode(array_replace(PersonalPortal::DEFAULT,['name'=>$name]),JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE));if(in_array($str('role'),['advisor','administrator'],true))$s->run('INSERT INTO advisor_profiles(user_id,public_name,bio) VALUES(?,?,?)',[$id,$name,'']);}
                $s->audit('user.created','user',$id);
            });break;
            case 'user_identity':PersonalPortal::saveIdentity($s,$i('id'),$str('name'),$str('email'),$str('identity_revision'));break;
            case 'user_roles':$s->changeRoles($i('id'),is_array($f['roles']??null)?$f['roles']:[]);break;
            case 'user_delete':$s->deleteUser($i('id'));break;
            case 'user_active':$s->setUser($i('id'),$bool('active'));break;
            case 'user_role':$s->changeRole($i('id'),$str('role'));break;
            case 'offer_duplicate':OfferDemo::duplicate($s,$i('id'),$str('name'));break;
            case 'offer_delete':OfferDemo::delete($s,$i('id'));break;
            case 'type_create':case 'type_update':case 'type_active':
                $s->transaction(function()use($s,$org,$str,$i,$action,$bool,$f){
                    if($action==='type_create')$id=ConsultationTypes::create($s->db,$org,$str('name'),$i('duration'));
                    else {
                        $id=$i('id');ConsultationTypes::requireRevision($s,$id,$str('type_revision'));
                        if($action==='type_update'){
                            ConsultationTypes::update($s->db,$org,$id,$str('name'),$i('duration'));
                        }
                    }
                    if($action!=='type_active'&&array_key_exists('weekday',$f)){
                        $day=$str('weekday');if($day!=='none'&&!preg_match('/^[0-6]$/D',$day))throw new \InvalidArgumentException('Ungültiger Standard-Wochentag.');
                        $advisor=$str('default_advisor');$d=ConsultationTypes::validatedDefaults($str('description'),$day==='none'?null:(int)$day,$str('default_start')?:null,$str('default_end')?:null,$advisor==='0'||$advisor===''?null:PortalStore::positive($advisor));
                        ConsultationTypes::saveDefaults($s,$id,$d);
                    }
                    if($action==='type_active'||array_key_exists('active',$f)){
                        $active=$bool('active');
                        if(!$active&&$s->one("SELECT p.id FROM open_session_plans p JOIN open_session_occurrences o ON o.plan_id=p.id WHERE p.type_id=? AND p.status<>'cancelled' AND o.cancelled=0 AND o.ends_at>UTC_TIMESTAMP() LIMIT 1",[$id]))throw new \InvalidArgumentException('Bitte künftige Sprechstunden zuerst absagen.');
                        if(!$active&&$s->one('SELECT id FROM landing_page_records WHERE published_type_id=? AND published_json IS NOT NULL LIMIT 1',[$id]))throw new \InvalidArgumentException('Bitte veröffentlichte Landingpages zuerst zurückziehen.');
                        ConsultationTypes::setActive($s->db,$org,$id,$active);
                    }
                    $s->audit($action==='type_create'?'type.created':$action,'type',$id);
                });break;
            case 'type_delete':$s->transaction(function()use($s,$org,$i,$str){
                $id=$i('id');ConsultationTypes::requireRevision($s,$id,$str('type_revision'));
                if($s->one('SELECT id FROM landing_page_records WHERE type_id=? OR published_type_id=? LIMIT 1',[$id,$id])||$s->one('SELECT id FROM landing_page_versions WHERE type_id=? LIMIT 1',[$id]))throw new \InvalidArgumentException('Verknüpfte Landingpages zuerst entfernen; bei veröffentlichter Historie bitte deaktivieren.');
                foreach(['consultation_slots','questions','session_series','reminder_subscriptions','type_topics','open_session_plans'] as $table)
                    if($s->one('SELECT type_id FROM '.$table.' WHERE type_id=? LIMIT 1',[$id]))throw new \InvalidArgumentException('Verknüpften Sprechstundentyp archivieren statt löschen.');
                $s->run('DELETE FROM landing_versions WHERE type_id=?',[$id]);$s->run('DELETE FROM landing_pages WHERE type_id=?',[$id]);$s->run('DELETE FROM type_booking_policies WHERE type_id=?',[$id]);
                $s->run('DELETE FROM organization_settings WHERE organization_id=? AND setting_key=?',[$org,'announcement_type_'.$id]);$s->run('DELETE FROM consultation_types WHERE id=? AND organization_id=?',[$id,$org]);$s->audit('type.deleted','type',$id);
            });break;
            case 'type_policy':$p=[];foreach(array_keys(BookingPolicy::DEFAULT) as $k)$p[$k]=$str($k);(new BookingPolicy($s))->save($i('id'),$p);break;
            case 'topic_create':$s->transaction(function()use($s,$org,$str,$f){$duration=array_key_exists('duration',$f)&&$str('duration')!==''?CalendarRules::duration(PortalStore::positive($str('duration'))):null;$name=ContactInput::name($str('name'));if($s->one('SELECT id FROM consultation_topics WHERE organization_id=? AND name=?',[$org,$name]))throw new \InvalidArgumentException('Ein Beratungsthema mit diesem Namen besteht bereits.');$s->run('INSERT INTO consultation_topics(organization_id,name,duration_minutes) VALUES(?,?,?)',[$org,$name,$duration]);$id=$s->id();$s->saveTopicDefaultsLocked($id,array_key_exists('default_advisor',$f)?$str('default_advisor'):null,array_key_exists('reminder',$f)?$str('reminder'):null);$s->audit('topic.created','topic',$id);});break;
            case 'topic_update':case 'topic_delete':$s->transaction(function()use($s,$org,$str,$i,$action,$f){
                $id=$i('id');
                $old=$s->requireCurrentTopic($id,$str('topic_revision'));
                if($action==='topic_update'){$duration=array_key_exists('duration',$f)?($str('duration')===''?null:CalendarRules::duration(PortalStore::positive($str('duration')))):$old['duration_minutes'];$name=ContactInput::name($str('name'));if($s->one('SELECT id FROM consultation_topics WHERE organization_id=? AND name=? AND id<>?',[$org,$name,$id]))throw new \InvalidArgumentException('Ein Beratungsthema mit diesem Namen besteht bereits.');$s->run('UPDATE consultation_topics SET name=?,duration_minutes=? WHERE organization_id=? AND id=?',[$name,$duration,$org,$id]);$s->saveTopicDefaultsLocked($id,array_key_exists('default_advisor',$f)?$str('default_advisor'):null,array_key_exists('reminder',$f)?$str('reminder'):null);}
                else{
                    if($s->one('SELECT topic_id FROM type_topics WHERE topic_id=? LIMIT 1',[$id])||$s->one('SELECT topic_id FROM question_topics WHERE topic_id=? LIMIT 1',[$id])||$s->one('SELECT topic_id FROM open_session_topics WHERE topic_id=? LIMIT 1',[$id])||$s->one('SELECT topic_id FROM booking_details WHERE topic_id=? LIMIT 1',[$id]))throw new \InvalidArgumentException('Verknüpftes Thema archivieren oder Zuordnung entfernen.');
                    $s->run('DELETE FROM consultation_topics WHERE organization_id=? AND id=?',[$org,$id]);
                }$s->audit($action,'topic',$id);
            });break;
            case 'topic_active':$s->transaction(function()use($s,$org,$bool,$i,$str){$id=$i('id');$s->requireCurrentTopic($id,$str('topic_revision'));$s->run('UPDATE consultation_topics SET active=? WHERE organization_id=? AND id=?',[(int)$bool('active'),$org,$id]);$s->audit('topic.updated','topic',$id);});break;
            case 'topic_link':case 'topic_unlink':$s->transaction(function()use($s,$org,$i,$action){$t=$i('type');$c=$i('topic');$s->type($t,$action==='topic_link');if(!$s->one('SELECT id FROM consultation_topics WHERE organization_id=? AND id=?'.($action==='topic_link'?' AND active=1':''),[$org,$c]))throw new \InvalidArgumentException('Thema fehlt.');if($action==='topic_link')$s->run('INSERT INTO type_topics(type_id,topic_id) VALUES(?,?) ON DUPLICATE KEY UPDATE topic_id=VALUES(topic_id)',[$t,$c]);else $s->run('DELETE FROM type_topics WHERE type_id=? AND topic_id=?',[$t,$c]);$s->audit($action,'type',$t);});break;
            case 'landing_assign':$s->transaction(function()use($s,$i){$type=$i('id');$id=$i('landing_id');$s->type($type,true);$r=$s->landingRecord($id);if($r['type_id']!==null)throw new \InvalidArgumentException('Landingpage ist bereits zugeordnet.');$s->run('UPDATE landing_page_records SET type_id=? WHERE id=? AND organization_id=?',[$type,$id,$s->org]);$s->audit('landing.assigned','landingpage',$id);});break;
            case 'session_save':
                $fields=[];foreach(['host','first','last','start','end','repeat','format','place','link','exceptions','meeting_mode','capacity'] as $k)$fields[$k]=$str('open_'.$k);
                (new OpenSessionPlans($s))->save($str('id')==='0'?0:$i('id'),$i('type'),$i('landing_id'),$fields,$str('status'),is_array($f['topics']??null)?$f['topics']:[],$str('plan_revision'));break;
            case 'session_edit_occurrence':
                $fields=['first'=>$str('date'),'start'=>$str('start'),'end'=>$str('end')];foreach(['host','format','place','link','meeting_mode','capacity'] as $k)$fields[$k]=$str('open_'.$k);
                $this->savedSessionId=(new OpenSessionPlans($s))->editOccurrence($i('id'),$i('occurrence'),$i('type'),$i('landing_id'),$fields,$str('status'),is_array($f['topics']??null)?$f['topics']:[],$str('plan_revision'));break;
            case 'group_attendance':$this->savedSessionId=(new GroupRegistration($s))->attendance($i('id'),$i('occurrence'),$str('attendance'),$str('attendance_revision'));break;
            case 'session_move':(new OpenSessionPlans($s))->move($i('id'),$i('occurrence'),$str('date'),$str('start'),$str('end'),$str('plan_revision'));break;
            case 'attendance_archive_enable':case 'attendance_archive_disable':(new OpenSessionAttendance($s))->configure($action==='attendance_archive_enable');break;
            case 'session_attendance':(new OpenSessionAttendance($s))->fetchFromForm($i('occurrence'),$i('id'),$str('archive_revision'),$str('archive_intent'));break;
            case 'session_attendance_delete':(new OpenSessionAttendance($s))->delete($i('occurrence'),$str('report_revision'),$i('id'));break;
            case 'session_occurrence_delete':(new OpenSessionPlans($s))->remove($i('id'),'delete_occurrence',$i('occurrence'),$str('occurrence_revision'));break;
            case 'session_delete':case 'session_cancel':case 'session_cancel_occurrence':
                (new OpenSessionPlans($s))->remove($i('id'),substr($action,8),$action==='session_cancel_occurrence'?$i('occurrence'):0,$str($action==='session_cancel_occurrence'?'occurrence_revision':'plan_revision'));break;
            case 'landing_save':
                $sections=LandingSections::DEFAULT;if(array_key_exists('section_0',$f)){$sections=[];for($j=0;$j<count(LandingSections::LABELS);$j++)$sections[]=array_key_exists('section_'.$j,$f)?$str('section_'.$j):'none';}
                $draft=['title'=>$str('title'),'intro'=>$str('intro'),'lead'=>$str('lead'),'claim'=>$str('claim'),'privacy'=>$str('privacy'),'imprint'=>$str('imprint'),'sections'=>$sections];
                if(array_key_exists('internal_name',$f))$draft['internal_name']=$str('internal_name');
                foreach(LandingReference::FIELDS as $key=>$label)if(array_key_exists($key,$f))$draft[$key]=$str($key);
                $this->savedLandingId=$s->saveLanding($str('type')==='0'?0:$i('type'),$draft,$str('publish')==='1',$str('id')==='0'?0:$i('id'),$str('landing_revision'));break;
            case 'landing_restore':$s->restoreLanding($i('id'),$i('version'),$str('landing_revision'));break;
            case 'landing_unpublish':$s->transaction(function()use($s,$i,$str){
                $id=$i('id');$r=$s->landingRecord($id);PortalStore::checkLandingRevision($r,$str('landing_revision'));
                if(!empty($r['published_json'])&&!$s->one('SELECT id FROM landing_page_versions WHERE page_id=? AND organization_id=? LIMIT 1',[$id,$s->org]))$s->run('INSERT INTO landing_page_versions(page_id,type_id,organization_id,actor_id,published_json,published_at) VALUES(?,?,?,?,?,?)',[$id,$r['published_type_id'],$s->org,$s->actor(),$r['published_json'],$r['published_at']]);
                $s->run('UPDATE landing_page_records SET published_json=NULL,published_at=NULL,published_type_id=NULL WHERE id=?',[$id]);$s->audit('landing.unpublished','landingpage',$id);
            });break;
            case 'landing_delete':$s->transaction(function()use($s,$i,$str){
                $id=$i('id');$r=$s->landingRecord($id);PortalStore::checkLandingRevision($r,$str('landing_revision'));
                if(!empty($r['published_json']))throw new \InvalidArgumentException('Bitte die Landingpage zuerst zurückziehen.');
                if($s->one('SELECT id FROM open_session_plans WHERE organization_id=? AND page_id=? LIMIT 1',[$s->org,$id]))throw new \InvalidArgumentException('Landingpage ist mit Sprechstunden verknüpft. Bitte zuerst die Planungen bearbeiten.');
                $s->run('DELETE FROM landing_page_records WHERE id=?',[$id]);
                $s->run('DELETE FROM organization_settings WHERE organization_id=? AND setting_key REGEXP ?',[$s->org,'^public_layout_[0-9]+_'.$id.'$']);
                $s->audit('landing.deleted','landingpage',$id);
            });break;
            case 'personal_name':
                if(array_key_exists('login_email',$f)&&$str('login_email')!==$s->user['email']){
                    $s->requireRole('administrator');
                    if(!empty($s->user['mfa_setup_required']))throw new PortalDenied('Nur eigene Einstellungen.');
                    PersonalPortal::saveIdentity($s,$s->actor(),$str('name'),$str('login_email'),$str('identity_revision'));
                }else PersonalPortal::saveName($s,$str('name'),$str('identity_revision'));
                break;
            case 'personal_preferences':PersonalPortal::save($s,['appearance_only'=>$str('appearance_only'),'appearance_revision'=>$str('appearance_revision'),'name'=>$str('name'),'mode'=>$str('mode'),'colors'=>$str('colors'),'density'=>$str('density'),'motion'=>$str('motion')==='1'?'1':'0']);break;
            case 'public_layout_admin':case 'public_layout_self':$id=$i('id');if($action==='public_layout_self'&&$id!==$s->actor())throw new PortalDenied('Nur eigenes Profil.');LandingLayout::save($s,$id,$str('offer')==='0'?0:$i('offer'),$f);break;
            case 'user_advisor_grant':case 'advisor_grant':$s->requireRole('administrator');$s->transaction(function()use($s,$i){
                $id=$i('id');self::profilePermit($s,$id);
                if(!in_array('administrator',PortalAuth::roles($s->db,$id),true))throw new \InvalidArgumentException('Nur Administratoren können die zusätzliche Beraterrolle erhalten.');
                $s->run("INSERT INTO roles(code) VALUES('advisor') ON DUPLICATE KEY UPDATE id=id");
                $s->run("INSERT IGNORE INTO user_roles(user_id,role_id) SELECT ?,id FROM roles WHERE code='advisor'",[$id]);
                PortalAuth::invalidate($s->db,$id);$s->audit('user.advisor_granted','user',$id);
            });break;
            case 'advisor_create':$s->requireRole('administrator');$images=PortalImages::creationFiles($uploads);PortalImages::transaction($s,function(array &$files)use($s,$org,$str,$f,$images){
                $name=ContactInput::name($str('name'));$email=ContactInput::email($str('email'));
                if($str('password')!==$str('confirm_password'))throw new \InvalidArgumentException('Die Passwörter stimmen nicht überein.');
                if($s->one('SELECT id FROM users WHERE organization_id=? AND email=?',[$org,$email]))throw new \InvalidArgumentException('Diese Login-E-Mail ist bereits vorhanden.');
                if(isset($f['role'])&&$str('role')!=='advisor')throw new \InvalidArgumentException('Ungültige Berechtigungsrolle für ein Beraterprofil.');
                $flag=static function(string $key,string $default)use($f,$str):int{
                    $v=array_key_exists($key,$f)?$str($key):$default;
                    if(!in_array($v,['0','1'],true))throw new \InvalidArgumentException('Ungültiger Profil- oder Kontostatus.');
                    return (int)$v;
                };
                $active=$flag('active','1');$published=$flag('published','0');$visible=$flag('show_contact','1');$configure=$flag('configure_graph','0');
                if($configure&&(!$active||$this->graphPath===null))throw new \InvalidArgumentException('Für die Microsoft-Graph-Einrichtung muss das Beraterkonto aktiv sein.');
                if($configure){
                    $mail=trim($str('graph_mailbox'));$tenant=trim($str('graph_tenant'));$client=trim($str('graph_client'));
                    if($mail!==''||$tenant!==''||$client!==''){
                        foreach([$tenant,$client] as $guid)if($guid!==''&&!preg_match('/^[0-9a-f]{8}-(?:[0-9a-f]{4}-){3}[0-9a-f]{12}$/iD',$guid))throw new \InvalidArgumentException('Tenant-ID und Client-ID müssen gültige GUIDs sein.');
                        if(count(GraphSetup::connections(Config::load($this->graphPath)['graph']??null))>=20)throw new \InvalidArgumentException('Maximal 20 Verbindungen. Für eine vorhandene Verbindung die drei Graph-Felder leer lassen.');
                        $this->graphStart=['tenant_id'=>$tenant,'client_id'=>$client,'mail'=>$mail===''?'':ContactInput::email($mail)];
                    }
                }
                $publicEmail=$str('public_email')!==''?ContactInput::email($str('public_email')):'';
                $company=PortalStore::text($str('company'),190,false);$function=PortalStore::text($str('function'),190,false);
                $phone=PortalStore::text($str('phone'),80,false);$bio=PortalStore::text($str('bio'),5000,false);
                $website=trim($str('website'));if($website!=='')$website=PortalStore::legalUrl($website);
                $id=Users::create($s->db,$org,$email,$str('password'),'advisor');
                $s->setting('personal_'.$id,json_encode(array_replace(PersonalPortal::DEFAULT,['name'=>$name]),JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE));
                $s->run('INSERT INTO advisor_profiles(user_id,public_name,public_email,public_phone,bio,published,public_company,public_website,public_contact_visible) VALUES(?,?,?,?,?,?,?,?,?)',[$id,$name,$publicEmail,$phone,$bio,$published,$company,$website,$visible]);
                $s->setting('advisor_function_'.$id,$function);
                foreach($images as $kind=>$png)PortalImages::saveLocked($s,$kind,$id,$png,$files);
                $this->savedUserId=$id;
                if(!$active)$s->run('UPDATE users SET active=0 WHERE organization_id=? AND id=?',[$org,$id]);
                $s->audit('user.created','user',$id);
            });break;
            case 'advisor_active':$s->setUser($i('id'),$bool('active'));break;
            case 'advisor_delete':$s->deleteUser($i('id'));break;
            case 'profile_state':$s->requireRole('administrator');$s->transaction(function()use($s,$i,$bool,$str){
                $id=$i('id');self::profilePermit($s,$id);$profile=self::checkPublicProfile($s,$id,$str('profile_revision'));
                if(trim($profile['public_name']??'')==='')throw new \InvalidArgumentException('Bitte zunächst das Profil bearbeiten und einen öffentlichen Namen speichern.');
                $s->run('UPDATE advisor_profiles SET published=? WHERE user_id=?',[(int)$bool('published'),$id]);$s->audit('profile.publication','user',$id);
            });break;
            case 'landing_publish':$s->transaction(function()use($s,$i,$str){$id=$i('id');$r=$s->landingRecord($id);PortalStore::checkLandingRevision($r,$str('landing_revision'));$draft=json_decode($r['draft_json'],true,16,JSON_THROW_ON_ERROR);$s->saveLandingLocked((int)$r['type_id'],$draft,true,$id);});break;
            case 'profile':case 'profile_user':case 'profile_self':$s->transaction(function()use($s,$str,$i,$action,$f){$id=$i('id');if($action==='profile_self'&&$id!==$s->actor())throw new PortalDenied('Nur eigenes Profil.');self::profilePermit($s,$id,$action==='profile_user');
                self::checkPublicProfile($s,$id,$str('profile_revision'));
                if(array_key_exists('published',$f)&&!in_array($str('published'),['0','1'],true))throw new \InvalidArgumentException('Ungültiger Profilstatus.');
                if(array_key_exists('login_email',$f)){
                    if($action!=='profile'||!$s->role('administrator'))throw new PortalDenied('Login-E-Mail über das Benutzerkonto ändern.');
                    $current=$s->one('SELECT email FROM users WHERE organization_id=? AND id=? FOR UPDATE',[$s->org,$id]);
                    if(!$current||$str('original_login_email')!==$current['email'])throw new \InvalidArgumentException('Die Login-E-Mail wurde zwischenzeitlich geändert. Profil neu öffnen und Angaben prüfen.');
                    if($str('login_email')==='')throw new \InvalidArgumentException('Bitte die Login-E-Mail eingeben.');
                }
                $email=$str('email')!==''?ContactInput::email($str('email')):'';$s->run('INSERT INTO advisor_profiles(user_id,public_name,public_email,public_phone,bio,published) VALUES(?,?,?,?,?,?) ON DUPLICATE KEY UPDATE public_name=VALUES(public_name),public_email=VALUES(public_email),public_phone=VALUES(public_phone),bio=VALUES(bio),published=VALUES(published)',[$id,ContactInput::name($str('name')),$email,PortalStore::text($str('phone'),80,false),PortalStore::text($str('bio'),5000,false),(int)($str('published')==='1')]);if($s->role('administrator')&&$str('login_email')!==''){$login=ContactInput::email($str('login_email'));if($s->one('SELECT id FROM users WHERE organization_id=? AND email=? AND id<>?',[$s->org,$login,$id]))throw new \InvalidArgumentException('Diese Login-E-Mail ist bereits vorhanden.');if($s->one('SELECT email FROM users WHERE organization_id=? AND id=?',[$s->org,$id])['email']!==$login){$s->run('UPDATE users SET email=? WHERE organization_id=? AND id=?',[$login,$s->org,$id]);$s->run('DELETE FROM password_reset_tokens WHERE user_id=?',[$id]);PortalAuth::invalidate($s->db,$id);}}if(array_key_exists('function',$f))$s->setting('advisor_function_'.$id,PortalStore::text($str('function'),190,false));if(array_key_exists('company',$f))$s->run('UPDATE advisor_profiles SET public_company=? WHERE user_id=?',[PortalStore::text($str('company'),190,false),$id]);if(array_key_exists('website',$f)){$site=trim($str('website'));if($site!==''){
                    try{$site=PortalStore::legalUrl($site);}catch(\InvalidArgumentException){throw new \InvalidArgumentException('Bitte für die Website eine gültige HTTPS-Adresse ohne Zugangsdaten eingeben.');}
                }$s->run('UPDATE advisor_profiles SET public_website=? WHERE user_id=?',[$site,$id]);}if(array_key_exists('show_contact',$f)){if(!in_array($str('show_contact'),['0','1'],true))throw new \InvalidArgumentException('Ungültige Sichtbarkeit der Kontaktdaten.');$s->run('UPDATE advisor_profiles SET public_contact_visible=? WHERE user_id=?',[(int)$str('show_contact'),$id]);}$s->audit('profile.updated','user',$id);});break;
            case 'holiday_save':$s->saveHoliday($str('date'),$str('label'),$str('id')==='0'?0:$i('id'),$str('holiday_revision'));break;
            case 'calendar_policy_save':$s->saveCalendarPolicy(isset($f['holiday'])?$bool('holiday'):false,isset($f['school'])?$bool('school'):false);break;
            case 'calendar_period_save':$s->saveCalendarPeriod($str('kind'),$str('label'),$str('start'),$str('end'),$str('region'),isset($f['closed'])?$bool('closed'):false,$str('id')==='0'?0:$i('id'),array_key_exists('notes',$f)?$str('notes'):null,$str('period_revision'));break;
            case 'calendar_period_delete':$s->deleteCalendarPeriod($i('id'),$str('period_revision'));break;
            case 'hours_org_save':$days=[];foreach(range(1,7) as $day)$days[$day]=['active'=>array_key_exists('work_active_'.$day,$f)?$bool('work_active_'.$day):false,'start'=>$str('work_start_'.$day),'end'=>$str('work_end_'.$day),'pause'=>$str('work_pause_'.$day)];$s->saveOrganizationHours($days,$str('expected'));break;
            case 'hours_profile_save':
                $days=[];foreach(range(1,7) as $day)$days[$day]=['active'=>array_key_exists('work_active_'.$day,$f)?$bool('work_active_'.$day):false,'start'=>$str('work_start_'.$day),'end'=>$str('work_end_'.$day),'pause'=>$str('work_pause_'.$day)];
                $extras=$f['extra']??[];if(!is_array($extras)||($str('mode')==='individual'&&(!ctype_digit($str('extra_count'))||(int)$str('extra_count')!==count($extras))))throw new \InvalidArgumentException('Ungültige oder unvollständige Zeitfenster.');
                $s->saveHoursProfile($i('advisor'),$str('mode'),$days,$extras,$str('expected'));break;
            case 'hours_profile_delete':$s->saveHoursProfile($i('advisor'),'standard',[],[],$str('expected'));break;
            case 'hours_add':
                $windowId=in_array($str('id'),['','0'],true)?0:$i('id');
                $expected=$windowId||$str('return_hours_advisor')!==''?$str('window_revision'):null;
                $s->addHours($i('advisor'),$i('weekday'),$str('start'),$str('end'),$windowId,$expected);break;
            case 'hours_remove':$s->removeHours($i('id'),$str('window_revision'));break;
            case 'block_add':
                $advisor=$str('advisor')==='0'?null:$i('advisor');$id=$str('id')===''||$str('id')==='0'?0:$i('id');
                if(array_key_exists('absence_mode',$f))$s->saveAbsence($advisor,$str('kind'),$str('absence_mode'),$str('start_day'),$str('end_day'),$str('start_time'),$str('end_time'),$str('label'),$id,in_array($str('replacement'),['','0'],true)?null:$i('replacement'),$str('block_revision'));
                else $s->addBlock($advisor,$str('start'),$str('end'),$str('kind'),$str('label'),$id,null,$str('block_revision'));
                break;
            case 'block_remove':$s->removeBlock($i('id'),$str('block_revision')?:$str('holiday_revision'));break;
            case 'holidays_import':$s->importHolidays($str('holidays'));break;
            case 'slot_create':$s->createSlot($i('type'),$i('advisor'),$str('start'));break;
            case 'series_create':$s->series($i('type'),$i('advisor'),$str('start'),$str('until'),$i('weeks'));break;
            case 'slots_generate':$s->generateDay($i('type'),$i('advisor'),$str('date'),$str('from'),$str('to'),$str('skip')==='1');break;
            case 'series_cancel':$s->cancelSeries($i('id'),$str('reason'),$str('include_booked')==='1',$str('series_revision'));break;
            case 'slot_reschedule':$s->reschedule($i('id'),$str('start'),$str('slot_revision'));break;
            case 'slot_transfer':$s->transfer($i('id'),$i('advisor'),$str('slot_revision'));break;
            case 'slot_cancel':$s->cancelSlot($i('id'),$str('reason'),$str('slot_revision'));break;
            case 'slot_delete':$s->deleteSlot($i('id'),$str('slot_revision'));break;
            case 'booking_update':
                $reminder=$str('reminder');if($reminder!=='default'&&(!ctype_digit($reminder)||(int)$reminder>10080))throw new \InvalidArgumentException('Ungültiger Erinnerungszeitpunkt.');
                $s->updateBooking($i('id'),$i('advisor'),$str('date').'T'.$str('time'),$reminder==='default'?null:(int)$reminder,$str('slot_revision'));break;
            case 'booking_plan':
                if($str('contact')==='')throw new \InvalidArgumentException('Bitte einen Kontakt auswählen oder einen neuen Kontakt eingeben.');
                $reminder=$str('reminder');if($reminder!==''&&$reminder!=='default'&&!in_array($reminder,['0','15','30','60','120','1440','2880','10080'],true))throw new \InvalidArgumentException('Ungültiger Erinnerungszeitpunkt.');
                $s->planBooking($i('type'),$i('advisor'),$str('date').'T'.$str('time'),$str('contact')==='0'?0:$i('contact'),$str('email'),$str('name'),in_array($str('topic'),['','0'],true)?null:$i('topic'),in_array($reminder,['','default'],true)?null:(int)$reminder);break;
            case 'book_internal':$s->book($i('type'),$i('id'),$str('email'),$str('name'),false,$str('slot_revision'));break;
            case 'question_delete':(new QuestionWorkflow($s))->delete($i('id'));break;
            case 'question_note':(new QuestionWorkflow($s))->note($i('id'),$str('note'));break;
            case 'graph_reconcile':(new GraphRecovery($s))->reconcile($str('kind'),$i('id'),$str('event_id'),$bool('confirm'));break;
            case 'mail_retry':(new MessageOutbox($s))->retry($i('id'));break;
            case 'mail_cancel':(new MessageOutbox($s))->cancel($i('id'));break;
            case 'mail_announcement_save':(new AnnouncementTemplates($s))->save($i('type'),$str('subject'),$str('body'),$str('send_at'));break;
            case 'mail_announcement_reset':(new AnnouncementTemplates($s))->reset($i('type'));break;
            case 'mail_template_save':(new MailTemplates($s))->save($str('kind'),$str('subject'),$str('body'));break;
            case 'mail_template_reset':(new MailTemplates($s))->reset($str('kind'));break;
            case 'question_send':(new QuestionWorkflow($s))->send($i('id'),$str('answer_version'));break;
            case 'question_answer':(new QuestionWorkflow($s))->answer($i('id'),$str('answer'),$str('prepared')==='1',$str('answer_version'));break;
            case 'contact_archive':(new ContactLifecycle($s))->archive($i('id'),$str('contact_revision'));break;
            case 'contact_delete':(new ContactLifecycle($s))->delete($i('id'),$str('contact_revision'));break;
            case 'contact_restore':(new ContactLifecycle($s))->restore($i('id'),$str('contact_revision'));break;
            case 'question':$s->question($i('id'),$str('status'),in_array($str('advisor'),['','0'],true)?null:$i('advisor'),isset($f['type'])?$i('type'):null,isset($f['occurrence'])?($str('occurrence')==='0'?0:$i('occurrence')):null);break;
            case 'contact_create':$s->transaction(function()use($s,$org,$str,$f){
                $email=ContactInput::email($str('email'));
                if($s->one('SELECT id FROM contacts WHERE organization_id=? AND email=?',[$org,$email]))throw new \InvalidArgumentException('Diese E-Mail-Adresse ist bereits im Kontaktbuch vorhanden. Bitte den bestehenden Kontakt öffnen oder reaktivieren.');
                $structured=array_key_exists('first_name',$f)||array_key_exists('last_name',$f);
                $name=$structured?Contacts::structuredName($str('first_name'),$str('last_name')):$str('name');
                $owner=$structured?($str('owner_user_id')==='0'?null:PortalStore::positive($str('owner_user_id'))):$s->actor();
                $source=$structured?$str('source'):'manual';
                $id=Contacts::createOrFind($s->db,$org,$email,$name,$str('company'),$source,$owner);
                if($structured)Contacts::details($s->db,$org,$id,$str('first_name'),$str('last_name'),$str('company'),$source,$owner,$str('notes'));
                $s->audit('contact.saved','contact',$id);
            });break;
            case 'contact_rename':$s->transaction(function()use($s,$org,$i,$str,$f){
                $id=$i('id');$current=Contacts::find($s->db,$org,$id);
                if(PrivacyRetention::placeholder($s,$id)||!$current||$s->one('SELECT contact_id FROM contact_archives WHERE contact_id=?',[$id]))throw new \InvalidArgumentException('Aktiver Kontakt fehlt.');
                PrivacyRetention::requireNoHold($s,'contact',$id);
                if(!hash_equals(Contacts::revision($org,$id,$current),$str('contact_revision')))throw new \InvalidArgumentException('Kontakt wurde geändert. Bitte die aktuellen Daten prüfen.');
                if(array_key_exists('first_name',$f)||array_key_exists('last_name',$f)){
                    $owner=$str('owner_user_id')==='0'?null:PortalStore::positive($str('owner_user_id'));
                    Contacts::details($s->db,$org,$id,$str('first_name'),$str('last_name'),$str('company'),$str('source'),$owner,$str('notes'));
                }else Contacts::rename($s->db,$org,$id,$str('name'),array_key_exists('company',$f)?$str('company'):null);
                $s->audit('contact.updated','contact',$id);
            });break;
            case 'subscription_revoke':(new ReminderConsent($s))->adminRevoke($i('id'));break;
            case 'job_retry':(new DeliveryQueue($s))->retry($i('id'));break;
            case 'subscription_pause':(new ReminderConsent($s))->setPaused($i('id'),$bool('paused'));break;
            case 'jobs_test':(new WorkerMonitor($s))->run('manual');break;
            case 'password':if($str('new')!==$str('confirm'))throw new \InvalidArgumentException('Passwörter stimmen nicht überein.');PortalAuth::password($s->db,$s->actor(),$str('old'),$str('new'),$str('second'),$s->user['session_version']??null);$s->audit('password.changed','user',$s->actor());break;
        }}finally{$s->mutationModule(null);}
        return $this->calendarReturnPage($action,$f);
    }
    public function questionDetail(int $id,string $message='',bool $error=false,array $filters=[]):string {
        $this->guard('questions');$s=$this->s;$w=new QuestionWorkflow($s);$q=$w->question($id);$draft=$w->draft($id);
        $return=self::questionReturn($filters);
        $overview='questions'.($return?'&'.http_build_query(json_decode($return['inbox'],true),'','&',PHP_QUERY_RFC3986):'');
        $back='<a class="button secondary-button record-back" href="?page='.V::e($overview).'">‹ Zurück zur Übersicht</a>';
        $title='Frage '.str_pad((string)$id,4,'0',STR_PAD_LEFT);
        $anonymous=PrivacyRetention::placeholder($s,(int)$q['contact_id']);
        $local=static fn(string $utc)=>PortalStore::fromUtc($utc)->setTimezone(CalendarRules::timezone($s->organization()['timezone']))->format('d.m.Y, H:i');
        $owner=$q['advisor_id']?$s->one('SELECT COALESCE(p.public_name,u.email) name FROM users u LEFT JOIN advisor_profiles p ON p.user_id=u.id WHERE u.organization_id=? AND u.id=?',[$s->org,$q['advisor_id']]):null;
        $cell=static fn(string $label,string $value)=>'<span><small>'.V::e($label).'</small><strong>'.V::e($value).'</strong></span>';
        $h='<div class="dn-question-summary">'.V::badge($q['status']).$cell('Sprechstundentyp',$q['type_name']).(!empty($q['topic_name'])?$cell('Beratungsthema',$q['topic_name']):'').$cell('Konkreter Termin',$q['occurrence_starts']?$local($q['occurrence_starts']).($q['occurrence_cancelled']||$q['occurrence_status']==='cancelled'?' (Abgesagt)':''):'Nicht zugeordnet').$cell('Zuständig',$owner['name']??'Nicht zugewiesen').$cell('Eingereicht',$local($q['created_at'])).'</div>';
        $h.=V::panel('Fragestellung','<div class="dn-pad question-body"><div class="question-text prewrap">'.V::e($q['body']).'</div></div>','',$q['subject']);
        if($anonymous)return V::shell('Frage – anonymisierte Historie',$h.'<p>Die personenbezogenen Inhalte wurden bereinigt. Eine erneute Bearbeitung ist nicht möglich.</p>',$s,$this->nav(),'questions',$message,$error,headingActions:$back,description:'Anonymisierte Historie');
        $notePage=$w->notesPage($id,is_scalar($filters['notes_page']??null)?(int)$filters['notes_page']:1);$notes=$notePage['notes'];
        $notesBody=$notes?'<div class="question-notes">'.implode('',array_map(fn($r)=>'<article class="dn-note"><div><strong>'.V::e($r['actor_name']).'</strong><small>'.V::e($local($r['created_at'])).'</small></div><p class="prewrap">'.V::e($r['note_body']).'</p></article>',$notes)).'</div>':'<p class="muted question-empty-notes">Noch keine internen Notizen.</p>';
        if($notePage['pages']>1){
            $page=$notePage['page'];$pages=$notePage['pages'];$total=$notePage['total'];$size=$notePage['size'];
            // Keep the audit filter state on the same record; only the note
            // page parameter changes. No caller-supplied route can be used.
            $notesQuery=['question_detail'=>$id]+$return+array_intersect_key($filters,array_flip(['scope','q','column','contains','quick','from','to','sort','direction','order','p']));
            $link=static fn(int $n):string=>'?'.http_build_query($notesQuery+['notes_page'=>$n],'','&',PHP_QUERY_RFC3986);
            $previous=$page===1?'<button type="button" class="secondary-button" disabled aria-label="Vorherige Notizenseite">‹ Zurück</button>':'<a class="button secondary-button" aria-label="Vorherige Notizenseite" href="'.V::e($link($page-1)).'">‹ Zurück</a>';
            $next=$page===$pages?'<button type="button" class="secondary-button" disabled aria-label="Nächste Notizenseite">Weiter ›</button>':'<a class="button secondary-button" aria-label="Nächste Notizenseite" href="'.V::e($link($page+1)).'">Weiter ›</a>';
            $notesBody.='<nav class="pagination-bar question-notes-pagination" aria-label="Notizenseiten"><span class="pagination-current">'.(($page-1)*$size+1).'–'.min($page*$size,$total).' von '.$total.' Notizen · Seite '.$page.' / '.$pages.'</span><div class="pagination-actions">'.$previous.$next.'</div></nav>';
        }
        $h.=V::panel('Interne Notizen','<div class="dn-pad question-note-body">'.$notesBody.'</div>');
        $contact='<div class="dn-pad question-contact"><table class="dn-contact-columns"><thead><tr><th>Name</th><th>Unternehmen</th><th>E-Mail</th></tr></thead><tbody><tr><td>'.V::e($q['display_name']).'</td><td>'.V::e($q['company']!==''?$q['company']:'–').'</td><td>'.V::e($q['email']).'</td></tr></tbody></table>'.($this->allowed('contacts')?'<a class="button secondary-button" href="?page=contacts&amp;contact='.(int)$q['contact_id'].'">Kontakt öffnen</a>':'').'</div>';
        $h.=V::panel('Kontakt',$contact);
        $typeOptions=$this->types();
        $typeOptions[(int)$q['type_id']]=$q['type_name'];
        if($q['topic_name'])$typeOptions=array_filter($typeOptions,fn($name,$typeId)=>(int)$typeId===(int)$q['type_id']||$s->one('SELECT tt.topic_id FROM type_topics tt JOIN question_topics qt ON qt.topic_id=tt.topic_id WHERE qt.question_id=? AND tt.type_id=?',[$id,$typeId]),ARRAY_FILTER_USE_BOTH);
        $fields=V::select('type','Sprechstundentyp',$typeOptions,$q['type_id']);
        $current=(int)$q['occurrence_id'];
        $scope=$s->role('administrator')?'':' AND p.advisor_id=?';
        $args=[$s->org,$current,...($scope?[$s->actor()]:[])];
        $occurrences=$s->rows("SELECT o.id,o.starts_at,o.cancelled,p.status,p.type_id,t.name type_name,COALESCE(NULLIF(pr.public_name,''),u.email) host FROM open_session_occurrences o JOIN open_session_plans p ON p.id=o.plan_id AND p.organization_id=? JOIN consultation_types t ON t.id=p.type_id JOIN users u ON u.id=p.advisor_id LEFT JOIN advisor_profiles pr ON pr.user_id=u.id WHERE (o.id=? OR (p.status='planned' AND o.cancelled=0".$scope.")) ORDER BY o.starts_at DESC",$args);
        $fields.='<label>Konkreter Termin<select name="occurrence" data-question-occurrence required><option value="0">Nicht zugeordnet</option>';
        foreach($occurrences as $row){if(!isset($typeOptions[(int)$row['type_id']]))continue;$fields.='<option value="'.(int)$row['id'].'" data-type="'.(int)$row['type_id'].'"'.($current===(int)$row['id']?' selected':'').'>'.V::e($local($row['starts_at']).' · '.$row['type_name'].' · '.$row['host'].($row['cancelled']||$row['status']==='cancelled'?' (Abgesagt)':'')).'</option>';}
        $fields.='</select></label>';
        if($s->role('administrator'))$fields.=V::select('advisor','Zuständig',[0=>'Unverändert']+$this->advisors(),$q['advisor_id']??0);
        else $fields.='<label>Zuständig<input readonly value="'.V::e($owner['name']??''). '"></label>';
        $fields.=V::select('status','Status',['open'=>'Offen','in_progress'=>'In Bearbeitung','closed'=>'Abgeschlossen'],$q['status']);
        $h.=V::panel('Bearbeitung',V::editorForm($overview,'question','<div class="question-edit-fields">'.$fields.'</div>','Speichern',['id'=>$id,'return_detail'=>1]).V::form('question_note',V::area('note','Interne Notiz hinzufügen'),'Notiz hinzufügen',['id'=>$id]));
        $answerFields=['id'=>$id,'answer_version'=>QuestionWorkflow::answerVersion($q,$draft)];
        $h.=V::panel('Antwort vorbereiten','<p>Antwort speichern und anschließend gesondert zur Zustellung freigeben. '.V::badge($draft['state']??'draft').'</p>'.V::form('question_answer',V::area('answer','Antworttext',$draft['draft_body']??'').'<label class="check"><input type="checkbox" name="prepared" value="1"'.(($draft['state']??'')==='prepared'?' checked':'').'> Antwort zur Zustellung vorbereiten</label>','Speichern',$answerFields));
        $mailRows=$s->rows("SELECT subject,state,created_at,error_code FROM message_outbox WHERE organization_id=? AND kind='question_reply' AND entity_id=? ORDER BY id DESC",[$s->org,$id]);
        $h.=V::panel('Antwortversand',((new MessageOutbox($s))->configured()?((($draft['state']??'')==='prepared')?V::form('question_send','','Antwort senden',$answerFields,true,'Die gespeicherte Antwort an '.$q['email'].' senden?'):'<p>Speichern Sie zuerst eine vorbereitete Antwort.</p>'):'<p>E-Mail-Versand noch nicht freigegeben.</p>').V::table(['Betreff','Status','Angelegt (UTC)','Fehlercode'],array_map(fn($r)=>[V::e($r['subject']),V::badge($r['state']),V::e($r['created_at']),V::e($r['error_code'])],$mailRows)));
        $events="SELECT a.id,a.created_at,a.event_code,COALESCE(p.public_name,'System') actor_name FROM audit_events a LEFT JOIN users u ON u.id=a.actor_id AND u.organization_id=a.organization_id LEFT JOIN advisor_profiles p ON p.user_id=u.id WHERE a.organization_id=? AND a.entity_type='question' AND a.entity_id=?";
        $labels=['question.updated'=>'Bearbeitung gespeichert','question.note_added'=>'Interne Notiz hinzugefügt','question.answer_prepared'=>'Antwort vorbereitet','question.answer_draft'=>'Antwortentwurf gespeichert','question.answer_queued'=>'Antwort zur Zustellung vorgemerkt','question.created'=>'Frage eingereicht'];
        $history=new PortalTablePage($s);$zone=CalendarRules::timezone($s->organization()['timezone']);
        $bounds=$s->one('SELECT MIN(x.created_at) first_event,MAX(x.created_at) last_event FROM ('.$events.') x',[$s->org,$id]);
        $date=$history->localTimestamp('x.created_at',$bounds['first_event'],$bounds['last_event'],$zone);
        $h.=$history->panel('questions','question-history','Änderungshistorie',['Zeitpunkt','Benutzer','Aktion'],$events,['x.created_at','x.actor_name',$history->labels('x.event_code',$labels)],$filters,fn($row)=>[V::e($local($row['created_at'])),V::e($row['actor_name']),V::e($labels[$row['event_code']]??$row['event_code'])],[2],'x.created_at','x.id DESC','x.id DESC',[$id],['administrator','advisor'],$zone,'','Gespeicherte Vorgangsereignisse.',[0=>"DATE_FORMAT(".$date.",'%d.%m.%Y, %H:%i')"],['question_detail'=>$id]+$return+($notePage['page']>1?['notes_page'=>$notePage['page']]:[]));
        return V::shell($title,'<div class="question-detail-workspace">'.$h.'</div>',$s,$this->nav(),'questions',$message,$error,headingActions:$back,description:$q['display_name'].' · '.(trim((string)($q['company']??''))!==''?$q['company']:'Kontakt aus Anfrageformular'));
    }
    public function mailPreview(int $id,string $context='',array $origin=[]):string {
        $this->guard('reminders');$m=(new DeliveryQueue($this->s))->preview($id);
        $back='?page=reminders';$backLabel='Zurück zur Warteschlange';
        if(in_array($context,['details','edit','calendar-week','calendar-month'],true)&&$this->allowed('bookings')){
            $s=$this->s;[$scope,$args]=$s->scope('sl.advisor_id');
            $r=$s->one('SELECT sl.id,sl.starts_at,sl.advisor_id FROM delivery_jobs j JOIN bookings b ON b.id=j.booking_id JOIN consultation_slots sl ON sl.id=b.slot_id AND sl.organization_id=j.organization_id WHERE j.organization_id=? AND j.id=?'.$scope,[$s->org,$id,...$args]);
            if($r){
                $slot=(int)$r['id'];$backLabel='Zurück zum Termin';
                if(str_starts_with($context,'calendar-')&&$this->allowed('calendar')){
                    $day=PortalStore::fromUtc($r['starts_at'])->setTimezone(CalendarRules::timezone($s->organization()['timezone']));
                    $weekly=$context==='calendar-week';
                    $key=$weekly?'week':'month';
                    $back='?page=calendar&'.$key.'='.CalendarRules::returnFocus($day,$weekly,$origin[$key]??null).'&slot_edit='.$slot;
                    if(isset($origin['advisor_filter'])&&in_array($origin['advisor_filter'],['0',(string)$r['advisor_id']],true)){
                        $back.='&advisor_filter='.$origin['advisor_filter'];
                        if(($origin['outlook']??null)==='1')$back.='&outlook=1';
                    }
                }else {
                    $back='?page=bookings&edit='.$slot.($context==='details'?'&record=details':'');
                    if($state=self::bookingState($origin))$back.='&'.http_build_query($state);
                }
            }
        }
        return V::shell('Nachrichtenentwurf',V::panel('Nur Vorschau – nicht versendet','<p><strong>Empfänger:</strong> '.V::e($m->to).'</p><p><strong>Betreff:</strong> '.V::e($m->subject).'</p><div class="prewrap">'.V::e($m->text).'</div>'.($m->calendar!==null?'<p><a href="?mail_ics='.$id.'">Kalenderanhang herunterladen</a></p>':'').'<div class="actions"><a class="button secondary-button" href="'.V::e($back).'">'.V::e($backLabel).'</a></div>'),$this->s,$this->nav(),'reminders');
    }
    public function export():void{
        $this->guard('contacts');$s=$this->s;
        header('Content-Type: text/csv; charset=UTF-8');header('Content-Disposition: attachment; filename="kontakte.csv"');
        $out=fopen('php://output','wb');fwrite($out,"\xEF\xBB\xBF");fputcsv($out,['Name','Firma','E-Mail','Quelle','Zuständig','Vorname','Nachname'],';','"','');
        foreach($s->rows("SELECT c.display_name,c.company,c.email,c.source,COALESCE(NULLIF(p.public_name,''),u.email,'Nicht zugewiesen') owner_label,c.first_name,c.last_name FROM contacts c LEFT JOIN contact_archives a ON a.contact_id=c.id LEFT JOIN users u ON u.id=c.owner_user_id AND u.organization_id=c.organization_id LEFT JOIN advisor_profiles p ON p.user_id=u.id WHERE c.organization_id=? AND c.id NOT IN (SELECT contact_id FROM privacy_history_contacts) AND a.contact_id IS NULL ORDER BY c.display_name",[$s->org]) as $r){$r['source']=Contacts::SOURCES[$r['source']]??Contacts::SOURCES['unknown'];fputcsv($out,array_map(fn($v)=>preg_match('/^[\s]*[=+@-]|^[\t\r\n]/u',$v)?"'".$v:$v,$r),';','"','');}
        fclose($out);
    }
}

/** Separate optional data set for the staging portal. No external delivery jobs. */
final class PortalExamples {
    private const KEY='portal_examples_v1';
    private const MAIL_KEY='portal_examples_mail_v1';
    private const TOPIC_KEY='portal_examples_topics_v2';
    private const DESIGN_KEY='portal_examples_design_v1';
    private const DESIGN_NAME='Demo · Petrol mit Farbverlauf';
    private function designAvailable():bool {
        $s=$this->s;
        return !$s->one('SELECT setting_key FROM organization_settings WHERE organization_id=? AND setting_key=?',[$s->org,self::DESIGN_KEY])
            && !$s->one('SELECT id FROM theme_templates WHERE organization_id=? AND name=?',[$s->org,self::DESIGN_NAME])
            && (int)$s->one('SELECT COUNT(*) n FROM theme_templates WHERE organization_id=?',[$s->org])['n']<ThemeDesigner::LIMIT;
    }
    private function addDesign():void {
        if(!$this->designAvailable())return;
        $s=$this->s;
        $design=array_replace(ThemeDesign::DEFAULT,[
            'primary_color'=>'#00675f','secondary_color'=>'#073343','button_color'=>'#00675f',
            'hero_background'=>'gradient','hero_gradient_direction'=>'right','hero_color'=>'#075e58','hero_end_color'=>'#102a48',
            'portrait_background'=>'gradient','portrait_color'=>'#ecfdf5','portrait_end_color'=>'#cce8eb'
        ]);
        $id=ThemeDesigner::insertLocked($s,['format'=>ThemeDesign::FORMAT,'name'=>self::DESIGN_NAME,'design'=>$design]);
        $s->setting(self::DESIGN_KEY,(string)$id);
        $s->audit('acceptance.design_created','organization',$s->org);
    }
    private const SUBJECTS=['Wie erstelle ich ein Protokoll mit KI?','Woran erkenne ich Phishing?','Welche Daten darf ich eingeben?','Wie sichere ich mein Konto?','Wie fasse ich Dokumente zusammen?','Wie melde ich verdächtige Links?'];
    private const TOPICS=['KI im Büro','Datenschutz','Passwörter','Phishing'];
    private const SEQUENCE=[0,3,1,2];
    private const DEFAULTS_KEY='portal_examples_topic_defaults_v1';
    // Match only the original demo types and advisors. Never replace a saved default.
    private function demoTopicDefaults(bool $write):bool {
        $s=$this->s;
        if($s->one('SELECT setting_key FROM organization_settings WHERE organization_id=? AND setting_key=?',[$s->org,self::DEFAULTS_KEY]))return false;
        $prefix=$this->legacyPrefix();
        if($prefix===null)return false;
        $keys=self::fingerprints($prefix);
        $rows=$s->rows("SELECT r.report_key,u.id advisor,u.email,t.id topic,t.name
            FROM open_session_reports r JOIN open_session_occurrences o ON o.id=r.occurrence_id
            JOIN open_session_plans p ON p.id=o.plan_id
            JOIN users u ON u.id=p.advisor_id AND u.organization_id=p.organization_id AND u.active=1
            JOIN consultation_types ct ON ct.id=p.type_id AND ct.organization_id=p.organization_id AND ct.active=1
            JOIN type_topics tt ON tt.type_id=ct.id
            JOIN consultation_topics t ON t.id=tt.topic_id AND t.organization_id=p.organization_id AND t.active=1
            WHERE p.organization_id=? AND r.report_key IN (?,?)
            AND NOT EXISTS(SELECT 1 FROM topic_defaults d WHERE d.topic_id=t.id)
            AND NOT EXISTS(SELECT 1 FROM type_topics other WHERE other.topic_id=t.id AND other.type_id<>ct.id)
            AND EXISTS(SELECT 1 FROM user_roles ur JOIN roles role_row ON role_row.id=ur.role_id WHERE ur.user_id=u.id AND role_row.code='advisor')".($write?' FOR UPDATE':''),[$s->org,$keys[0],$keys[1]]);
        if(count($rows)!==4)return false;
        $defaults=[];
        foreach($rows as $row){
            $index=array_search($row['name'],array_map(static fn($v)=>'Demo · '.$v,self::TOPICS),true);
            if($index===false||isset($defaults[$index]))return false;
            $advisor=intdiv($index,2);
            if($row['email']!=='demo-'.$prefix.'-berater'.$advisor.'@example.invalid'||$row['report_key']!==$keys[$advisor])return false;
            $defaults[$index]=$row;
        }
        if($write){
            foreach($defaults as $row)$s->saveTopicDefaultsLocked((int)$row['topic'],(string)$row['advisor'],'30');
            $s->setting(self::DEFAULTS_KEY,'1');
            $s->audit('acceptance.topic_defaults','organization',$s->org);
        }
        return true;
    }
    private const ADVISORS=['Lea Sommer','Niklas Winter'];

    private const REPORT_KEY='portal_examples_reports_v1';

    /** Keep only the report fingerprints, never copies of names or attendance. */
    private static function fingerprints(string $prefix):array {
        return array_map(static fn(int $i)=>hash('sha256',$prefix.'-report-'.$i),range(0,7));
    }
    private function storedReports():array {
        $row=$this->s->one('SELECT setting_value FROM organization_settings WHERE organization_id=? AND setting_key=?',[$this->s->org,self::REPORT_KEY]);
        if(!$row)return [];
        $keys=json_decode($row['setting_value'],true,4,JSON_THROW_ON_ERROR);
        if(!is_array($keys)||count($keys)!==8)throw new \RuntimeException('Ungültige Kennzeichnung der Demoberichte.');
        foreach($keys as $key)if(!is_string($key)||!preg_match('/^[a-f0-9]{64}$/D',$key))throw new \RuntimeException('Ungültiger Demobericht.');
        return $keys;
    }
    /** Older demo installations may have renamed or removed the original account.
     * Accept a candidate from attendance only if its actual report fingerprint matches. */
    private function legacyPrefix():?string {
        $s=$this->s;
        $owner=$s->one("SELECT u.email FROM organization_settings os JOIN users u ON u.organization_id=os.organization_id AND u.id=CAST(os.setting_value AS UNSIGNED)
            WHERE os.organization_id=? AND os.setting_key=?",[$s->org,self::KEY]);
        if(preg_match('/^demo-([a-f0-9]{10})-berater0@example\.invalid$/D',$owner['email']??'',$match))return $match[1];
        $rows=$s->rows("SELECT DISTINCT a.email,r.report_key FROM open_session_plans p
            JOIN open_session_occurrences o ON o.plan_id=p.id
            JOIN open_session_reports r ON r.occurrence_id=o.id
            JOIN open_session_attendees a ON a.occurrence_id=o.id
            WHERE p.organization_id=? AND a.email LIKE 'demo-%@example.invalid'",[$s->org]);
        foreach($rows as $row){
            if(preg_match('/^demo-([a-f0-9]{10})-[0-5]@example\.invalid$/D',$row['email'],$match)
                &&in_array($row['report_key'],self::fingerprints($match[1]),true))return $match[1];
        }
        return null;
    }
    public function reportContext():array {
        $s=$this->s;
        if(!$this->present())return [];
        $keys=$this->storedReports();
        $staging=self::available();
        $prefix=(!$keys||($staging&&$s->role('administrator')))?$this->legacyPrefix():null;
        if(!$keys&&$prefix!==null)$keys=self::fingerprints($prefix);
        $context=['staging'=>$staging,'names'=>[],'reports'=>array_fill_keys($keys,true)];
        if($staging&&$s->role('administrator')&&$prefix!==null&&$keys===self::fingerprints($prefix)){
            foreach(self::ADVISORS as $i=>$name){
                $row=$s->one('SELECT id FROM users WHERE organization_id=? AND email=?',[$s->org,'demo-'.$prefix.'-berater'.$i.'@example.invalid']);
                if($row)$context['names'][(int)$row['id']]='Demo · '.$name;
            }
        }
        return $context;
    }
    /** Only the original, completed single demo appointment may become a sample group. */
    private function groupExample(bool $write):bool {
        $s=$this->s;
        if(!$s->enabled('contacts')||$s->one("SELECT setting_key FROM organization_settings WHERE organization_id=? AND setting_key='portal_examples_group_v1'",[$s->org]))return false;
        $prefix=$this->legacyPrefix();
        if($prefix===null)return false;
        $lock=$write?' FOR UPDATE':'';
        $row=$s->one("SELECT p.id,p.config_json,o.id occurrence_id,o.starts_at FROM open_session_plans p
            JOIN open_session_occurrences o ON o.plan_id=p.id
            JOIN open_session_reports r ON r.occurrence_id=o.id
            JOIN users u ON u.id=p.advisor_id AND u.organization_id=p.organization_id
            WHERE p.organization_id=? AND r.report_key=? AND u.email=? AND p.status='planned'
            AND o.cancelled=0 AND o.ends_at<UTC_TIMESTAMP()
            AND NOT EXISTS(SELECT 1 FROM open_session_occurrences other WHERE other.plan_id=p.id AND other.id<>o.id)
            AND NOT EXISTS(SELECT 1 FROM group_registrations g WHERE g.occurrence_id=o.id)".$lock,
            [$s->org,self::fingerprints($prefix)[6],'demo-'.$prefix.'-berater0@example.invalid']);
        if(!$row)return false;
        $cfg=OpenSessionPlans::config($row);
        if(GroupRegistration::capacity($cfg)||$cfg['repeat']!=='once'||$cfg['place']!=='Demo · Raum 1')return false;
        $people=[];
        foreach(['Mira Feld','Jan König','Emma Bauer','Paul Berg'] as $i=>$name){
            $c=$s->one('SELECT id,email,display_name FROM contacts WHERE organization_id=? AND email=?'.$lock,[$s->org,'demo-'.$prefix.'-'.$i.'@example.invalid']);
            if(!$c||$c['display_name']!=='Demo · '.$name)return false;
            $people[]=$c;
        }
        if(!$write)return true;
        $cfg['capacity']=4;
        $s->run('UPDATE open_session_plans SET config_json=? WHERE organization_id=? AND id=?',[json_encode($cfg,JSON_THROW_ON_ERROR),$s->org,$row['id']]);
        foreach($people as $i=>$c){
            $s->run("INSERT INTO group_registrations(occurrence_id,contact_id,email,display_name,status,hold_seat,manage_hash,requested_at,verified_at,privacy_url,attendance)
                VALUES(?,?,?,?,'confirmed',0,?,DATE_SUB(?,INTERVAL 2 DAY),DATE_SUB(?,INTERVAL 1 DAY),'https://example.invalid/datenschutz',?)",
                [$row['occurrence_id'],$c['id'],$c['email'],$c['display_name'],hash('sha256',random_bytes(32)),$row['starts_at'],$row['starts_at'],['present','present','absent','unknown'][$i]]);
        }
        $s->setting('portal_examples_group_v1','1');
        $s->audit('acceptance.group_created','organization',$s->org);
        return true;
    }
    /** Upgrade only the intact legacy sample set. Never infer identity from a name alone. */
    private function legacyTopics(bool $write):bool {
        $s=$this->s;
        if($s->one('SELECT setting_key FROM organization_settings WHERE organization_id=? AND setting_key=?',[$s->org,self::TOPIC_KEY]))return false;
        $prefix=$this->legacyPrefix();
        if($prefix===null)return false;
        $keys=self::fingerprints($prefix);
        $rows=$s->rows("SELECT r.report_key,q.id qid,q.subject,c.email,u.email advisor,p.id pid,b.id bid,
            qt.topic_id qtopic,ot.topic_id ptopic,bd.topic_id btopic,bd.topic_name,ct.name,ct.id tid
            FROM open_session_plans p
            JOIN users u ON u.id=p.advisor_id AND u.organization_id=p.organization_id
            JOIN open_session_occurrences o ON o.plan_id=p.id
            JOIN open_session_reports r ON r.occurrence_id=o.id
            JOIN question_occurrences qo ON qo.occurrence_id=o.id
            JOIN questions q ON q.id=qo.question_id AND q.organization_id=p.organization_id AND q.type_id=p.type_id
            JOIN contacts c ON c.id=q.contact_id AND c.organization_id=p.organization_id
            JOIN question_topics qt ON qt.question_id=q.id
            JOIN open_session_topics ot ON ot.plan_id=p.id
            JOIN bookings b ON b.contact_id=c.id
            JOIN booking_details bd ON bd.booking_id=b.id
            JOIN consultation_slots sl ON sl.id=b.slot_id AND sl.organization_id=p.organization_id AND sl.advisor_id=p.advisor_id AND sl.type_id=p.type_id
            JOIN type_topics tt ON tt.type_id=p.type_id
            JOIN consultation_topics ct ON ct.id=tt.topic_id AND ct.organization_id=p.organization_id
            WHERE p.organization_id=? AND r.report_key IN (?,?,?,?,?,?) AND p.status='planned' AND o.cancelled=0
            AND sl.status='booked' AND o.ends_at<UTC_TIMESTAMP()
            AND NOT EXISTS(SELECT 1 FROM open_session_occurrences oo WHERE oo.plan_id=p.id AND oo.id<>o.id)
            AND NOT EXISTS(SELECT 1 FROM question_occurrences qq WHERE qq.question_id=q.id AND qq.occurrence_id<>o.id)
            ORDER BY p.id,ct.id".($write?' FOR UPDATE':''),[$s->org,...array_slice($keys,0,6)]);
        if(count($rows)!==12)return false;
        $sets=[];
        foreach($rows as $row){
            $i=array_search($row['report_key'],$keys,true);
            $topic=array_search($row['name'],array_map(static fn($v)=>'Demo · '.$v,self::TOPICS),true);
            if($i===false||$topic===false||intdiv($topic,2)!==$i%2||isset($sets[$i][$topic])
                ||$row['subject']!=='Demo · '.self::SUBJECTS[$i]||$row['email']!=='demo-'.$prefix.'-'.$i.'@example.invalid'
                ||$row['advisor']!=='demo-'.$prefix.'-berater'.($i%2).'@example.invalid')return false;
            $sets[$i][$topic]=$row;
        }
        if(count($sets)!==6)return false;
        foreach($sets as $i=>$set){
            $first=2*($i%2);$old=$set[$first+intdiv($i,2)%2];$booking=$set[$first];
            if($old['qtopic']!==$old['tid']||$old['ptopic']!==$old['tid']||$old['btopic']!==$booking['tid']||$old['topic_name']!==$booking['name'])return false;
        }
        if(!$write)return true;
        foreach($sets as $i=>$set){
            $v=$set[self::SEQUENCE[$i%4]];
            if($v['qtopic']!==$v['tid']){
                $s->run('UPDATE question_topics SET topic_id=? WHERE question_id=? AND topic_id=?',[$v['tid'],$v['qid'],$v['qtopic']]);
                $s->run('UPDATE open_session_topics SET topic_id=? WHERE plan_id=? AND topic_id=?',[$v['tid'],$v['pid'],$v['ptopic']]);
            }
            if($v['btopic']!==$v['tid'])$s->run('UPDATE booking_details SET topic_id=?,topic_name=? WHERE booking_id=? AND topic_id=?',[$v['tid'],$v['name'],$v['bid'],$v['btopic']]);
        }
        $s->setting(self::TOPIC_KEY,'1');
        $s->audit('acceptance.topic_links','organization',$s->org);
        return true;
    }
    private function hasMailExamples():bool {
        return (bool)$this->s->one('SELECT setting_key FROM organization_settings WHERE organization_id=? AND setting_key=?',[$this->s->org,self::MAIL_KEY]);
    }
    private function addMailHistory():void {
        $s=$this->s;
        if($this->hasMailExamples())return;
        $owner=$s->one("SELECT u.email FROM organization_settings os JOIN users u ON u.organization_id=os.organization_id AND u.id=CAST(os.setting_value AS UNSIGNED)
            WHERE os.organization_id=? AND os.setting_key=?",[$s->org,self::KEY]);
        if(!preg_match('/^(demo-[a-f0-9]{10}-)berater0@example\.invalid$/D',$owner['email']??'',$match))return;
        $prefix=$match[1];
        $rows=$s->rows("SELECT b.id,c.email,u.email advisor FROM bookings b
            JOIN contacts c ON c.id=b.contact_id
            JOIN consultation_slots sl ON sl.id=b.slot_id AND sl.organization_id=c.organization_id
            JOIN users u ON u.id=sl.advisor_id AND u.organization_id=sl.organization_id
            JOIN booking_details bd ON bd.booking_id=b.id
            WHERE c.organization_id=? AND c.email LIKE ? AND bd.topic_name IN ('Demo · KI im Büro','Demo · Datenschutz','Demo · Passwörter','Demo · Phishing')
            AND NOT EXISTS(SELECT 1 FROM delivery_jobs j WHERE j.booking_id=b.id)
            ORDER BY b.id FOR UPDATE",[$s->org,$prefix.'%@example.invalid']);
        $seen=[];
        foreach($rows as $row){
            if(!preg_match('/^demo-[a-f0-9]{10}-([0-5])@example\.invalid$/D',$row['email'],$n)
                ||$row['advisor']!==$prefix.'berater'.($n[1]%2).'@example.invalid'||isset($seen[$row['email']]))continue;
            $seen[$row['email']]=true;
            // Terminal from insertion. No pending state, SMTP handoff or retry.
            $s->run("INSERT INTO delivery_jobs(organization_id,booking_id,kind,due_at,state,generation) VALUES(?,?,'confirmation',UTC_TIMESTAMP(),'cancelled',1)",[$s->org,$row['id']]);
            $s->run("INSERT INTO delivery_transmissions(job_id,generation,state,attempts,error_code) VALUES(?,1,'superseded',0,'demo_no_send')",[$s->id()]);
        }
        $s->setting(self::MAIL_KEY,(string)count($seen));
        $s->audit('acceptance.mail_examples','organization',$s->org);
    }
    public function __construct(private PortalStore $s){}
    public static function available():bool {
        return strtolower($_SERVER['HTTP_HOST']??'')==='sprechstunde.decke-wand-boden.de'
            || (PHP_SAPI==='cli-server'&&getenv('SM_TEST_HTTP')==='1'&&in_array($_SERVER['REMOTE_ADDR']??'',['127.0.0.1','::1'],true));
    }
    private function guard():void {
        $this->s->requireRole('administrator');
        if(!self::available()||!empty($this->s->user['mfa_setup_required']))throw new PortalDenied('Nur in der Testinstallation verfügbar.');
    }
    public function present():bool {
        return (bool)$this->s->one('SELECT setting_key FROM organization_settings WHERE organization_id=? AND setting_key=?',[$this->s->org,self::KEY]);
    }
    public function page():string {
        $this->guard();
        if($this->present()){
            $links='';$access=new PortalController($this->s);
            $groups=[
                'Termine'=>['dashboard','sessions','calendar','bookings','bookings&view=series','bookings&view=history'],
                'Kontakte und Teilnahme'=>['contacts','questions','reminders','reports&year=all','reports&year=all&report_tab=sessions','reports&year=all&report_tab=participants'],
                'Persönliche Ansichten'=>['account','my_sessions','bookings&mine=1','my_hours','my_absences'],
                'Stammdaten und Gestaltung'=>['organization','types','topics','profiles','landing','theme','portal_design'],
                'Verfügbarkeit'=>['hours','absences','organization_calendar'],
                'Verwaltung'=>['users','modules','integrations','mail','privacy','audit','configuration'],
            ];
            $titles=['calendar'=>'Kalender','reports&year=all&report_tab=sessions'=>'Sprechstundenberichte',
                'reports&year=all&report_tab=participants'=>'Teilnehmer','bookings&mine=1'=>'Meine Beratungstermine',
                'bookings&view=series'=>'Terminserien','bookings&view=history'=>'Terminänderungen','mail'=>'E-Mail-Vorlagen'];
            foreach($groups as $section=>$paths){
                $items='';
                foreach($paths as $path){
                    $route=explode('&',$path,2)[0];
                    if(!$access->allowed($route)||($path==='bookings&view=series'&&!$access->allowed('hours')))continue;
                    $title=$titles[$path]??PortalController::PAGES[$route][0];
                    $items.='<a class="button secondary-button" href="?page='.V::e($path).'">'.V::e($title).'</a>';
                }
                if($items!=='')$links.='<section><h3>'.V::e($section).'</h3><div>'.$items.'</div></section>';
            }
            $links=$this->linkedExample($access).'<nav class="demo-page-index" aria-label="Ansichten der Testinstallation">'.$links.'</nav>';
            $extras=[];
            $repair=$this->legacyTopics(false)?'<label><input type="checkbox" name="repair_topics" value="1"> Themen alter Demofragen, Demotermine und Demobuchungen abgleichen</label>':'';
            if(!$this->storedReports()&&$this->legacyPrefix()!==null)$extras[]='Herkunft der Demoberichte dauerhaft kennzeichnen';
            if($this->demoTopicDefaults(false))$extras[]='den vier unveränderten Demothemen die passenden Demoberater und 30 Minuten Erinnerungsvorlauf zuordnen';
            if($this->designAvailable())$extras[]='eine zusätzliche Designvorlage in Petrol anlegen';
            if(!$this->hasMailExamples())$extras[]='stornierte Versandbeispiele zu vorhandenen Demobuchungen ergänzen';
            if($this->groupExample(false))$extras[]='einen abgelaufenen KI-Demotermin auf vier Plätze begrenzen und vier Gruppenanmeldungen mit Anwesenheitsstatus ergänzen';
            if(!$extras&&$repair!=='')$repair=str_replace('name="repair_topics"','name="repair_topics" required',$repair);
            if($extras||$repair!=='')$links.=V::form('portal_examples_seed',$repair.'<label><input type="checkbox" name="confirm" value="1" required> '.V::e($extras?implode(' und ',$extras):'Ausgewählte Korrektur bestätigen').'. Kein Versand.</label>','Demodaten ergänzen');
            return V::panel('Demodaten vorhanden','<p>Die Auswertungen öffnen sich mit allen Jahren. Tabellen mit der Überschrift „Beispielansicht“ sind nur zur Ansicht. Änderungen an anderen Datensätzen werden gespeichert.</p>'.$links);
        }
        return V::panel('Demodaten für die Testinstallation',
            '<p>Ergänzt zwei Beispielberater, sechs Kontakte mit Fragen, vier Themen, zwei Landingpage-Entwürfe, Designvorlagen, Arbeitszeiten, Abwesenheiten, Beratungstermine, stornierte Versandbeispiele und Sprechstunden mit Teilnahmehistorie und vier Gruppenanmeldungen.</p>'
            .'<p>Die Datensätze bleiben in dieser Datenbank und zählen in Statistiken mit. Es werden keine E-Mails verschickt, keine Microsoft-Konten verbunden und keine Landingpages veröffentlicht. Vorher die Testdatenbank sichern. Die Wiederherstellung der Sicherung entfernt die Beispiele und spätere Änderungen.</p>'
            .V::form('portal_examples_seed','<label><input type="checkbox" name="confirm" value="1" required> Ich möchte die Beispiele dauerhaft ergänzen und alle acht Module in dieser Testinstallation aktivieren.</label>','Demodaten anlegen'));
    }
    /** Separate read-only fixtures. Never register synthetic slots, advisor changes or deliveries. */
    /** Resolve a real shared occurrence even when the calendar has moved on.
     * Never persist a second copy of the contact or resurrect erased attendance. */
    private function linkedExample(PortalController $access):string {
        $s=$this->s;
        foreach(['contacts','questions','sessions','reports'] as $page)if(!$access->allowed($page))return '';
        $prefix=$this->legacyPrefix();
        if($prefix===null)return '';
        $keys=self::fingerprints($prefix);
        $items=$s->rows("SELECT c.id contact,c.display_name,c.email,q.id question,o.id occurrence_id,
                o.starts_at,p.advisor_id,l.id page_id,r.report_key
            FROM open_session_plans p
            JOIN open_session_occurrences o ON o.plan_id=p.id
            JOIN open_session_reports r ON r.occurrence_id=o.id
            JOIN question_occurrences qo ON qo.occurrence_id=o.id
            JOIN questions q ON q.id=qo.question_id AND q.organization_id=p.organization_id AND q.type_id=p.type_id
            JOIN contacts c ON c.id=q.contact_id AND c.organization_id=p.organization_id
            JOIN open_session_attendees a ON a.occurrence_id=o.id AND a.email=c.email
            JOIN users u ON u.id=p.advisor_id AND u.organization_id=p.organization_id AND u.active=1
            JOIN consultation_types t ON t.id=p.type_id AND t.organization_id=p.organization_id AND t.active=1
            LEFT JOIN landing_page_records l ON l.id=p.page_id AND l.organization_id=p.organization_id
            WHERE p.organization_id=? AND r.report_key IN (?,?,?,?,?,?) AND p.status='planned'
                AND o.cancelled=0 AND o.ends_at<UTC_TIMESTAMP() AND c.email LIKE ?
                AND NOT EXISTS(SELECT 1 FROM contact_archives ca WHERE ca.contact_id=c.id)
            ORDER BY o.starts_at,o.id,q.id",[$s->org,...array_slice($keys,0,6),'demo-'.$prefix.'-%@example.invalid']);
        foreach($items as $item){
            $i=array_search($item['report_key'],$keys,true);
            if($i===false||$item['email']!=='demo-'.$prefix.'-'.$i.'@example.invalid')continue;
            $when=PortalStore::fromUtc($item['starts_at'])->setTimezone(new \DateTimeZone($s->organization()['timezone']));
            $id=(int)$item['occurrence_id'];$advisor=(int)$item['advisor_id'];
            $links=['Kontaktakte'=>'?page=contacts&contact='.(int)$item['contact'],'Frage'=>'?question_detail='.(int)$item['question']];
            if($access->allowed('calendar')&&$s->enabled('calendar')){
                $links['Kalendereintrag']='?page=calendar&month='.$when->format('Y-m').'&focus_day='.$when->format('Y-m-d').'&advisor_filter='.$advisor;
                $links['Beispielwoche']='?page=calendar&week='.$when->format('Y-m-d').'&advisor_filter='.$advisor;
            }
            if($item['page_id']&&$access->allowed('landing'))$links['Terminvorschau']='?preview='.(int)$item['page_id'].'&preview_occurrence='.$id;
            if($item['page_id']&&$access->allowed('theme')){
                $sample=$s->one('SELECT t.id FROM theme_templates t JOIN organization_settings os ON os.organization_id=t.organization_id AND os.setting_key=? AND os.setting_value=CAST(t.id AS CHAR) WHERE t.organization_id=? AND t.name=?',[self::DESIGN_KEY,$s->org,self::DESIGN_NAME]);
                if($sample)$links['Designbeispiel']='?page=theme&theme_type='.(int)$item['page_id'].'&theme_template='.(int)$sample['id'];
            }
            $links['Teilnahmebericht']='?page=reports&report_tab=sessions&year=all&report_session='.$id.'&advisor_filter='.$advisor;
            $html='';
            foreach($links as $title=>$url)$html.='<a class="button secondary-button" href="'.V::e($url).'">'.$title.'</a>';
            return '<nav class="demo-page-index" aria-label="Beispielfall"><section><h3>Beispielfall · '.V::e($item['display_name']).' · '.$when->format('d.m.Y H:i').' Uhr</h3><div>'.$html.'</div></section></nav>';
        }
        return '';
    }
    public function bookingPreview(string $view):string {
        $this->guard();
        if(!$this->present())return '';
        $zone=new \DateTimeZone($this->s->organization()['timezone']);
        $start=(new \DateTimeImmutable('next monday',$zone))->setTime(14,0);
        $date=static fn(int $week)=>$start->modify("+$week weeks")->format('d.m.Y');
        $utc=static fn(string $offset)=>$start->modify($offset)->setTimezone(new \DateTimeZone('UTC'))->format('d.m.Y H:i');
        [$title,$headers,$rows]=match($view){
            'series'=>['Terminserien',['Typ','Berater','Von','Bis','Wochenintervall','Frei (zukünftig)','Reserviert','Gebucht (zukünftig)'],[
                ['Demo · KI-Beratung','Demo · Team A',$date(0),$date(3),'1','2','1','1'],
                ['Demo · IT-Sicherheit','Demo · Team A',$date(1),$date(5),'2','1','0','2'],
            ]],
            'history'=>['Terminänderungen',['Termin-ID','Änderung','Alter Beginn (UTC)','Neuer Beginn (UTC)','Bisheriger Berater','Neuer Berater','Geändert (UTC)'],[
                ['Demo-01','Verschoben',$utc('-1 hour'),$utc('+0 hours'),'Demo · Team A','Demo · Team A',$utc('-10 days')],
                ['Demo-02','Berater gewechselt',$utc('+1 week +2 hours'),$utc('+1 week +2 hours'),'Demo · Team B','Demo · Team A',$utc('-9 days')],
            ]],
            'list'=>['Beratungstermine',['Datum','Uhrzeit','Thema','Berater','Kontakt','Status','Synchronisation'],[
                [$date(0),'14:00 – 15:00','Demo · KI im Büro','Demo · Team A','Demo · Mira Feld',V::badge('booked'),'Simulation'],
                [$date(1),'16:00 – 17:00','Demo · Phishing','Demo · Team A','Demo · Jan König',V::badge('booked'),'Simulation'],
                [$date(2),'14:00 – 15:00','Demo · Datenschutz','Demo · Team A','–',V::badge('Frei'),'Keine'],
            ]],
        };
        return '<section data-booking-preview="'.V::e($view).'">'.V::panel('Beispielansicht · '.$title,
            '<p>Fiktive Daten zur Ansicht. Diese Beispiele sind von der Liste oben getrennt und belegen keine Termine im Kalender.</p>'.V::table($headers,$rows)).'</section>';
    }
    public function sample(string $page):string {
        $this->guard();$s=$this->s;
        $demo=$s->one("SELECT u.id,u.email,p.public_name FROM organization_settings os
            JOIN users u ON u.organization_id=os.organization_id AND u.id=CAST(os.setting_value AS UNSIGNED)
            JOIN advisor_profiles p ON p.user_id=u.id WHERE os.organization_id=? AND os.setting_key=? AND u.email LIKE 'demo-%@example.invalid'",[$s->org,self::KEY]);
        if(!$demo)return '';
        if($page==='integrations'){
            return V::panel('Microsoft Graph · Beispiel ohne Verbindung',
                '<p>Beispiel für die Zuordnung im Testbetrieb. Der Dev Proxy läuft separat in den automatisierten Tests.</p>'
                .V::table(['Berater','Postfach','Dienste','Status'],[[V::e($demo['public_name']),V::e($demo['email']),'Kalender, Teams, Outlook','Simulation']]));
        }
        $params=[$s->org,$demo['id']];
        $rows=[];$tz=new \DateTimeZone($s->organization()['timezone']);
        $fmt=static fn($t)=>(new \DateTimeImmutable($t,new \DateTimeZone('UTC')))->setTimezone($tz)->format('d.m.Y H:i');
        if($page==='my_hours'){
            $headers=['Wochentag','Beginn','Ende'];
            foreach($s->rows('SELECT weekday,start_time,end_time FROM working_hours WHERE organization_id=? AND advisor_id=? ORDER BY weekday,start_time',$params) as $r)
                $rows[]=[['','Montag','Dienstag','Mittwoch','Donnerstag','Freitag','Samstag','Sonntag'][$r['weekday']],V::e(substr($r['start_time'],0,5)),V::e(substr($r['end_time'],0,5))];
        }else{
            $headers=['Bezeichnung','Beginn','Ende'];
            $sql=$page==='my_absences'?"SELECT label,starts_at,ends_at FROM calendar_blocks WHERE organization_id=? AND advisor_id=? AND kind='absence' ORDER BY starts_at":
                "SELECT t.name AS label,o.starts_at,o.ends_at FROM open_session_occurrences o JOIN open_session_plans p ON p.id=o.plan_id JOIN consultation_types t ON t.id=p.type_id WHERE p.organization_id=? AND p.advisor_id=? ORDER BY o.starts_at";
            foreach($s->rows($sql,$params) as $r)$rows[]=[V::e($r['label']),$fmt($r['starts_at']),$fmt($r['ends_at'])];
        }
        return $rows?V::panel('Beispielansicht · '.V::e($demo['public_name']),'<p>Nur zur Ansicht. Dein eigener Kalender bleibt unverändert.</p>'.V::table($headers,$rows)):'';
    }
    public function apply(bool $repairTopics=false):void {
        $this->guard();$s=$this->s;
        $s->transaction(function()use($s,$repairTopics){
            if($repairTopics&&!$this->present())throw new \InvalidArgumentException('Keine vorhandenen Demodaten.');
            if($this->present()){
                if($repairTopics&&!$this->legacyTopics(true))throw new \InvalidArgumentException('Die Demodaten wurden bereits aktualisiert oder geändert. Bitte neu laden.');
                if(!$this->storedReports()&&($prefix=$this->legacyPrefix())!==null){
                    $s->setting(self::REPORT_KEY,json_encode(self::fingerprints($prefix),JSON_THROW_ON_ERROR));
                    $s->audit('acceptance.report_sources','organization',$s->org);
                }
                $this->addMailHistory();$this->groupExample(true);$this->addDesign();$this->demoTopicDefaults(true);return;
            }
            $org=$s->org;$tz=new \DateTimeZone($s->organization()['timezone']);
            $today=new \DateTimeImmutable('today',$tz);
            $base=$today->modify('next monday');
            $prefix=bin2hex(random_bytes(5));
            foreach(PortalStore::MODULES as $code)
                $s->run('INSERT INTO organization_modules(organization_id,module_code,enabled) VALUES(?,?,1) ON DUPLICATE KEY UPDATE enabled=1',[$org,$code]);
            $advisors=$topics=$types=$pages=$contacts=$emails=$questions=[];
            foreach(self::ADVISORS as $i=>$name){
                $email='demo-'.$prefix.'-berater'.$i.'@example.invalid';
                $advisor=$advisors[]=Users::create($s->db,$org,$email,bin2hex(random_bytes(28)),'advisor');
                $s->run('INSERT INTO advisor_profiles(user_id,public_name,public_email,bio,published) VALUES(?,?,?,?,0)',[$advisor,'Demo · '.$name,$email,'Fiktives Beraterprofil für die Testinstallation']);
                foreach(range(1,5) as $day)$s->run('INSERT INTO working_hours(organization_id,advisor_id,weekday,start_time,end_time) VALUES(?,?,?,?,?)',[$org,$advisor,$day,'08:00:00','17:00:00']);
                $away=$base->modify('+'.(4+$i*7).' days');
                $s->run("INSERT INTO calendar_blocks(organization_id,advisor_id,starts_at,ends_at,kind,label) VALUES(?,?,?,?,'absence',?)",[$org,$advisor,PortalStore::utc($away),PortalStore::utc($away->modify('+1 day')),'Demo · Fortbildung']);
            }
            $s->run("INSERT INTO calendar_periods(organization_id,starts_at,ends_at,kind,label,region,closed) VALUES(?,?,?,'school',?,?,0)",[$org,PortalStore::utc($base),PortalStore::utc($base->modify('+5 days')),'Demo · Schulferien','Beispielregion']);
            $topicTitles=self::TOPICS;
            // Shared by question, individual booking and the matching open session.
            // Two KI and two security topics, then repeat for the next four appointments.
            $topicSequence=self::SEQUENCE;
            foreach($topicTitles as $title){
                $s->run('INSERT INTO consultation_topics(organization_id,name) VALUES(?,?)',[$org,'Demo · '.$title]);$topics[]=$s->id();
            }
            foreach(['Offene KI-Sprechstunde','IT-Sicherheit'] as $i=>$title){
                $title='Demo · '.$title;
                $type=$types[]=ConsultationTypes::create($s->db,$org,$title,60);
                foreach(array_slice($topics,2*$i,2) as $topic)$s->run('INSERT INTO type_topics(type_id,topic_id) VALUES(?,?)',[$type,$topic]);
                $pages[]=$s->saveLandingLocked($type,['title'=>$title,'lead'=>'Ihre Fragen im direkten Gespräch','intro'=>'Gemeinsam besprechen wir Beispiele aus dem Arbeitsalltag.','sections'=>['appointment','advisors','questions']],false,0);
                ThemeDesigner::insertLocked($s,['format'=>ThemeDesign::FORMAT,'name'=>$title.' – Design','design'=>ThemeDesign::DEFAULT]);
            }
            $names=['Mira Feld','Jan König','Emma Bauer','Paul Berg','Lina Wagner','Alex Sommer'];
            $subjects=self::SUBJECTS;
            foreach($names as $i=>$name){
                $t=$i%2;$topicIndex=$topicSequence[$i%4];$email=$emails[]='demo-'.$prefix.'-'.$i.'@example.invalid';
                $contact=$contacts[]=Contacts::createOrFind($s->db,$org,$email,'Demo · '.$name,'Demo · '.($t?'West':'Nord').' GmbH');
                $question=Questions::create($s->db,$org,$contact,$types[$t],'Demo · '.$subjects[$i],$subjects[$i].' Bitte zeigen Sie ein praktisches Beispiel.');
                $s->run('UPDATE questions SET status=? WHERE id=?',[['open','in_progress','closed'][$i%3],$question]);
                $s->run('INSERT INTO question_assignments(question_id,advisor_id) VALUES(?,?)',[$question,$advisors[$t]]);
                $questions[]=$question;
                $s->run('INSERT INTO question_topics(question_id,topic_id) VALUES(?,?)',[$question,$topics[$topicIndex]]);
                // Only historical examples. No message content, retry or delivery.
                if($i%3===2)$s->run("INSERT INTO message_outbox(organization_id,kind,entity_id,dedupe,recipient,subject,sealed_body,guard_hash,state) VALUES(?,'question_reply',?,?,?,?,NULL,?,'superseded')",
                    [$org,$question,hash('sha256',$prefix.'-mail-'.$i),$email,'Demo · Antwort auf '.$subjects[$i],hash('sha256',$prefix.'-guard-'.$i)]);
                $s->audit('question.created','question',$question);
                $s->run("INSERT INTO reminder_subscriptions(contact_id,type_id,status,token_hash) VALUES(?,?,'pending',?)",[$contact,$types[$t],hash('sha256',random_bytes(32))]);
                $date=$base->modify((7*($i-3)+2).' days')->setTime(14,0);
                $s->run("INSERT INTO consultation_slots(organization_id,type_id,advisor_id,starts_at,ends_at,status) VALUES(?,?,?,?,?,'booked')",[$org,$types[$t],$advisors[$t],PortalStore::utc($date),PortalStore::utc($date->modify('+1 hour'))]);
                $slot=$s->id();$s->run('INSERT INTO bookings(slot_id,contact_id) VALUES(?,?)',[$slot,$contact]);$booking=$s->id();
                $s->run('INSERT INTO booking_details(booking_id,topic_id,topic_name,reminder_minutes,advisor_reminder) VALUES(?,?,?,30,0)',[$booking,$topics[$topicIndex],'Demo · '.$topicTitles[$topicIndex]]);
                DeliveryQueue::identity($s,$booking);$s->audit('booking.created','booking',$booking);
            }
            foreach([-63,-56,-49,-42,-35,-28,-21,-14,0,7,14,21] as $i=>$offset){
                $t=$i%2;$when=$base->modify($offset.' days')->setTime(11,0);
                $date=$when->format('Y-m-d');$a=PortalStore::utc($when);$b=PortalStore::utc($when->modify('+1 hour'));
                $cfg=OpenConsultation::validated($s,['enabled'=>'1','first'=>$date,'last'=>$date,'start'=>'11:00','end'=>'12:00','repeat'=>'once','format'=>'onsite','place'=>'Demo · Raum 1','host'=>(string)$advisors[$t],'link'=>'','exceptions'=>'']);
                $s->run('INSERT INTO open_session_plans(organization_id,type_id,page_id,advisor_id,status,config_json) VALUES(?,?,?,?,?,?)',[$org,$types[$t],$pages[$t],$advisors[$t],$offset<0?'planned':'draft',json_encode($cfg,JSON_THROW_ON_ERROR)]);
                $plan=$s->id();
                $s->run('INSERT INTO open_session_topics(plan_id,topic_id) VALUES(?,?)',[$plan,$topics[$topicSequence[$i%4]]]);
                $s->run('INSERT INTO open_session_occurrences(plan_id,local_date,starts_at,ends_at) VALUES(?,?,?,?)',[$plan,$date,$a,$b]);
                $occ=$s->id();
                if($i<6)$s->run('INSERT INTO question_occurrences(question_id,occurrence_id) VALUES(?,?)',[$questions[$i],$occ]);
                if($offset>=0)continue;
                $s->run('INSERT INTO open_session_reports(occurrence_id,report_key,received_at,meeting_start,meeting_end) VALUES(?,?,?,?,?)',[$occ,hash('sha256',$prefix.'-report-'.$i),$b,$a,$b]);
                foreach(range(0,1+$i%3) as $n){
                    $j=($i+$n)%6;$join=PortalStore::utc($when->modify('+'.$n.' minutes'));$leave=PortalStore::utc($when->modify('+55 minutes'));$seconds=(55-$n)*60;
                    $s->run('INSERT INTO open_session_attendees(occurrence_id,record_key,participant_key,display_name,email,seconds_attended,first_join_at,last_leave_at,intervals_json) VALUES(?,?,?,?,?,?,?,?,?)',[$occ,hash('sha256',$prefix.'-'.$i.'-'.$n),hash('sha256',$emails[$j]),'Demo · '.$names[$j],$emails[$j],$seconds,$join,$leave,json_encode([['join'=>$join,'leave'=>$leave,'seconds'=>$seconds]],JSON_THROW_ON_ERROR)]);
                }
            }
            $s->setting(self::REPORT_KEY,json_encode(self::fingerprints($prefix),JSON_THROW_ON_ERROR));
            $s->setting(self::TOPIC_KEY,'1');
            $s->setting(self::KEY,(string)$advisors[0]);$this->addMailHistory();$this->groupExample(true);$this->addDesign();$this->demoTopicDefaults(true);$s->audit('acceptance.data_created','organization',$org);
        });
    }
}
