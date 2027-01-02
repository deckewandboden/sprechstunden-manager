<?php
declare(strict_types=1);
namespace SprechstundenManager;
use SprechstundenManager\PortalView as V;
/** Open consultation schedules, distinct from bookable appointments. */
final class SessionWorkspace {
    public function __construct(private PortalStore $s){}
    public static function displayDate(string $date):string{return (new \DateTimeImmutable($date))->format('d.m.Y');}
    public static function link(array $e,PortalStore $s):string {
        return '?page='.($s->role('administrator')?'sessions':'my_sessions').'&amp;edit='.(int)$e['id'].'&amp;occurrence='.(int)$e['occurrence_id'];
    }
    /** Administrative planning state is independent of the readiness of a Teams link. */
    public static function actions(array $e,PortalStore $s,bool $compact=false,bool $mine=false):string {
        if(!$s->role('administrator'))return '<a class="button" href="'.self::link($e,$s).'">Öffnen</a>';
        $record=$e['name'].' · '.self::displayDate($e['date']).' · '.$e['start'].' – '.$e['end'].' Uhr · '.$e['host'];
        $fields=['id'=>$e['id'],'occurrence'=>$e['occurrence_id'],'occurrence_revision'=>$e['occurrence_revision']];
        return '<div class="inline-actions"><a class="button" href="'.self::link($e,$s).($mine?'&amp;from_view=my_sessions':'').'">'.(!$e['future']||$e['status']==='Abgesagt'||!empty($e['change_block'])?'Öffnen':'Bearbeiten').'</a>'.
            ($compact?'':'<a class="button" href="?preview='.(int)$e['page_id'].'&amp;preview_occurrence='.(int)$e['occurrence_id'].'" target="_blank" rel="noopener">Vorschau</a>').
            ($e['future']&&$e['status']!=='Abgesagt'?V::form('session_cancel_occurrence','','Absagen',$fields,true,'Diesen Einzeltermin absagen? Weitere Termine der Serie bleiben bestehen.','button',$record):'').
            ($e['future']?V::form('session_occurrence_delete','','Löschen',$fields,true,confirmationRecord:$record,blockedReason:$e['change_block']??''):'').'</div>';
    }
    public static function table(array $events,PortalStore $s,bool $compact=false,bool $mine=false):string{
        $rows=[];
        foreach($events as $e){
            $common=[V::e($e['name']),'<span id="session-'.(int)$e['occurrence_id'].'">'.V::e(self::displayDate($e['date'])).'</span>',V::e($e['start'].' – '.$e['end'].' Uhr'),V::e($e['host'])];
            $rows[]=[...$common,...($compact?[V::e($e['host_available']?$e['host']:'–')]:[V::e($e['landing']),V::e($e['repeat'])]),V::badge($e['display_status']),self::actions($e,$s,$compact,$mine)];
        }
        return V::table($compact?['Sprechstundentyp','Datum','Uhrzeit','Eingeplant','Durchführung','Status','Aktionen']:['Sprechstundentyp','Datum','Uhrzeit','Berater','Landingpage','Wiederholung','Status','Aktionen'],$rows);
    }
    public function events(bool $mine=false,?string $from=null,?string $until=null,int $advisor=0):array {
        $s=$this->s;$s->requireModule('consultations');$s->requireRole('administrator','advisor');
        $out=[];$zone=new \DateTimeZone($s->organization()['timezone']);
        $sql="SELECT ".OpenSessionPlans::DEPENDENCIES.",p.*,o.id occurrence_id,o.local_date,o.starts_at,o.ends_at,o.cancelled,o.calendar_sequence,t.name,t.active,l.draft_json,l.published_json,l.published_type_id FROM open_session_plans p JOIN open_session_occurrences o ON o.plan_id=p.id JOIN consultation_types t ON t.id=p.type_id JOIN landing_page_records l ON l.id=p.page_id WHERE p.organization_id=?";
        $args=[$s->org];if($from!==null){$sql.=' AND o.local_date>=?';$args[]=$from;}if($until!==null){$sql.=' AND o.local_date<?';$args[]=$until;}if($mine||!$s->role('administrator')){$sql.=' AND p.advisor_id=?';$args[]=$s->actor();}
        elseif($advisor){$sql.=' AND p.advisor_id=?';$args[]=$advisor;}
        $hosts=[];$now=time();
        foreach($s->rows($sql.' ORDER BY o.starts_at,p.id',$args) as $r){
            $owner=(int)$r['advisor_id'];if(!array_key_exists($owner,$hosts))$hosts[$owner]=OpenConsultation::host($s,$owner,false);$host=$hosts[$owner];
            $published=$r['status']==='planned'&&!$r['cancelled']&&$r['active']&&$host&&!empty($host['published'])&&$r['published_json'];
            $a=PortalStore::fromUtc($r['starts_at'])->setTimezone($zone);$b=PortalStore::fromUtc($r['ends_at'])->setTimezone($zone);
            $status=$r['cancelled']||$r['status']==='cancelled'?'Abgesagt':(!$r['active']?'Archiviert':(!$host?'Gastgeber inaktiv':($r['status']==='draft'?'Entwurf':($b->getTimestamp()<=$now?'Abgelaufen':'Geplant'))));
            $cfg=OpenSessionPlans::config($r);$format=$cfg['format']??'online';
            $needsLink=$status==='Geplant'&&$format!=='onsite';
            $linkMissing=$needsLink&&OpenSessionGraphSync::link($s,(int)$r['occurrence_id'],$cfg)==='';
            $conflict=in_array($status,['Geplant','Entwurf'],true)?OpenConsultation::occurrenceConflict($s,$r):null;
            $ongoing=$status==='Geplant'&&$a->getTimestamp()<=$now;
            $displayStatus=$conflict!==null?'Terminkonflikt':($linkMissing?'Link fehlt':($ongoing?'Läuft gerade':$status));
            $landing=json_decode($r['draft_json'],true,16,JSON_THROW_ON_ERROR);
            $out[]=['occurrence_revision'=>OpenSessionPlans::occurrenceRevision($r,$r),'change_block'=>OpenSessionPlans::changeBlock($r),'landing'=>LandingReference::internalName($landing)?:'Landingpage','repeat'=>match($cfg['repeat']??'once'){'weekly'=>'Wöchentlich','biweekly'=>'14-tägig','monthly'=>'Monatlich',default=>'Einmalig'},'id'=>(int)$r['id'],'page_id'=>(int)$r['page_id'],'occurrence_id'=>(int)$r['occurrence_id'],'name'=>$r['name'],'date'=>$r['local_date'],'start'=>$a->format('H:i'),'end'=>$b->format('H:i'),'host_id'=>$owner,'host'=>$host?($host['public_name']?:'Beratungsteam'):'Gastgeber nicht verfügbar','published'=>(bool)$published&&$conflict===null,'future'=>$a->getTimestamp()>$now,'ongoing'=>$ongoing,'ended'=>$b->getTimestamp()<=$now,'status'=>$status,'display_status'=>$displayStatus,'host_available'=>(bool)$host&&$conflict===null,'conflict'=>$conflict,'format'=>$format,'place'=>$cfg['place']??'','link_missing'=>$linkMissing];
        }
        return $out;
    }
    /** Preserve multiselect functionality in the original compact topic field. */
    private function topicControl(int $plan,array $selected):string {
        $options=(new OpenSessionPlans($this->s))->topicChoices($plan);
        $checks='';$names=[];foreach($options as $t){if(!$t['active'])$t['name'].=' (archiviert)';$checked=in_array((int)$t['id'],$selected,true);if($checked)$names[]=$t['name'];$checks.='<label class="check"><input type="checkbox" name="topics[]" value="'.(int)$t['id'].'"'.($checked?' checked':'').'> <span>'.V::e($t['name']).'</span></label>';}
        $summary=count($names)>1?count($names).' Themen ausgewählt':($names[0]??'Kein Thema');
        return '<div class="plan-topics-control"><span class="plan-topics-label" id="plan-topics-label">Beratungsthemen (optional)</span><details class="plan-topic-picker"><summary aria-labelledby="plan-topics-label plan-topics-summary"><span id="plan-topics-summary">'.V::e($summary).'</span></summary><div class="plan-topic-list">'.($checks?:'<p>Keine aktiven Beratungsthemen.</p>').'</div></details></div>';
    }
    /** Readiness is only the current advisor mapping, not a claim of live Graph write permissions. */
    private function meetingControls(string $host,string $format,string $mode,string $link,bool $series=false,bool $newPlan=false):string {
        $onsite=$format==='onsite';
        if($mode==='manual'&&trim($link)!==''&&!$onsite)$mode='existing';
        $options=['manual'=>$onsite?'Keine automatische Anlage':'Meeting-Link später ergänzen',
            'graph'=>$onsite?'Outlook-Termin automatisch anlegen':'Neues Teams-Meeting je Termin',
            'existing'=>'Bestehender Meeting-Link'];
        $rooms=(new PersonalConnections($this->s))->options();
        $available=$onsite?[]:($rooms[$host]??[]);
        $data=V::e(json_encode($rooms,JSON_THROW_ON_ERROR));
        return str_replace('<select ','<select data-personal-rooms="'.$data.'" data-new-plan="'.(int)$newPlan.'" ',V::select('open_meeting_mode',$onsite?'Outlook-Termin erstellen':($available?'Meeting auswählen':'Teams-Link erstellen'),$options+$available,$mode))
            .$this->meetingHint($host,$format,$mode,$series)
            .V::field('open_link','Vorhandener Meeting-Link',$link,'url',false);
    }
    private function meetingHint(string $host,string $format,string $mode,bool $series=false):string {
        $s=$this->s;$module=$s->enabled('integrations');$configured=$module&&$s->graph&&!$s->graph->configurationError();
        $mapped=[];if($configured)foreach(array_keys(OpenConsultation::hosts($s)) as $id)if($s->graph->mapped((int)$id))$mapped[]=(string)$id;
        $onsite=$format==='onsite';
        if($mode==='manual'&&!$onsite)$hint=$series?'Noch kein Meeting-Link für diese Serie. Ohne Link ist keine Online-Teilnahme möglich.':'Noch kein Meeting-Link für diesen Termin. Ohne Link ist keine Online-Teilnahme möglich.';
        elseif($mode!=='graph')$hint=$onsite?'Keine automatische Outlook-Terminanlage.':($series?'Ein vorhandener Meeting-Link gilt für alle Termine der Serie. Ohne Link ist keine Online-Teilnahme möglich.':'Der Meeting-Link wird nur für diesen Termin gespeichert. Ohne Link ist keine Online-Teilnahme möglich.');
        elseif(!$module)$hint='Das Integrationsmodul ist nicht aktiv. Microsoft Graph kann noch nicht verwendet werden.';
        elseif($host==='')$hint='Bitte zuerst einen Berater auswählen.';
        elseif(!$configured||!in_array($host,$mapped,true))$hint='Zuerst Microsoft Graph für diesen Berater einrichten.';
        else $hint=$onsite?'Outlook-Termin je Termin. Anlage erst nach Freigabe und erfolgreicher Synchronisierung.':'Separates Teams-Meeting je Termin. Der Link wird nach Freigabe und erfolgreicher Synchronisierung bereitgestellt.';
        return '<p class="form-field-full plan-meeting-hint" data-graph-module="'.($module?'1':'0').'" data-graph-hosts="'.V::e(json_encode($mapped,JSON_THROW_ON_ERROR)).'" role="status">'.V::e($hint).'</p>';
    }
    /** Only rebuild known internal destinations. Never redirect to a submitted URL. */
    /** A newly assigned host may no longer be visible in the personal list. */
    public static function personalSaveReturn(array $filters,int $actor,int $host):?string {
        if(self::calendarReturn($filters)!=='?page=my_sessions')return null;
        return $actor===$host?'?page=my_sessions':'?page=sessions';
    }
    /** Only keep an explicit focus inside the displayed month. */
    public static function focusDay(string $month,mixed $value):string {
        if(!is_string($value)||!preg_match('/^(20\d\d|2100)-(\d\d)-(\d\d)$/D',$value,$parts)
            ||substr($value,0,7)!==$month||!checkdate((int)$parts[2],(int)$parts[3],(int)$parts[1]))return '';
        return $value;
    }
    public static function calendarReturn(array $filters):?string {
        if(!isset($filters['from_calendar'])&&($filters['from_view']??'')==='my_sessions')return '?page=my_sessions';
        $period=$filters['from_calendar']??null;
        $advisor=$filters['advisor_filter']??'0';
        if(!is_string($period)||!is_string($advisor)||!preg_match('/^\d{1,10}$/D',$advisor)
            ||!preg_match('/^(20\d\d|2100)-(\d\d)(?:-(\d\d))?$/D',$period,$m)
            ||!checkdate((int)$m[2],(int)($m[3]??1),(int)$m[1]))return null;
        $weekly=isset($m[3]);
        $view=$filters['from_view']??'calendar';
        if(!$weekly&&in_array($view,['sessions','my_sessions'],true))return '?page='.$view.'&month='.$period;
        $focus=self::focusDay($period,$filters['focus_day']??null);
        return '?page=calendar&'.($weekly?'week':'month').'='.$period.'&advisor_filter='.$advisor
            .(($filters['outlook']??'')==='1'?'&outlook=1':'').($focus!==''?'&focus_day='.$focus:'');
    }
    /** Keep the originating calendar or report on a POST that reopens the occurrence. */
    public static function occurrenceOrigin(array $filters):string {
        $calendar=self::calendarReturn($filters);
        if($calendar===null)return Reporting::originSuffix($filters);
        if($calendar==='?page=my_sessions')return '&from_view=my_sessions';
        $origin=['from_calendar'=>$filters['from_calendar']];
        if(str_contains($calendar,'&focus_day='))$origin['focus_day']=$filters['focus_day'];
        if(str_starts_with($calendar,'?page=calendar&')){
            $origin['advisor_filter']=$filters['advisor_filter']??'0';
            if(($filters['outlook']??'')==='1')$origin['outlook']='1';
        }else $origin['from_view']=$filters['from_view'];
        return '&'.http_build_query($origin);
    }
    private function planningDialog(string $title,string $editor,string $back='?page=sessions',?string $background=null):string{
        return ($background??$this->render(false)).'<dialog class="r52-row-dialog session-plan-dialog" id="session-plan-dialog" aria-labelledby="plan-title"><header><h2 id="plan-title">'.V::e($title).'</h2><a class="button cancel" href="'.V::e($back).'" aria-label="Schließen">×</a></header><div class="session-plan-body"><div class="plan-errors"></div>'.$editor.'</div></dialog>';
    }
    public function page(bool $mine,array $filters):string {
        $s=$this->s;$edit=$filters['edit']??'';
        if($edit==='')return $this->render($mine,is_string($filters['month']??null)?$filters['month']:'');
        $id=$edit==='new'?0:PortalStore::positive($edit);
        if(!$id)$s->requireRole('administrator');
        $r=$id?(new OpenSessionPlans($s))->find($id):null;
        $cfg=$r?OpenSessionPlans::config($r):[];
        $types=V::options($s->rows('SELECT id,name FROM consultation_types WHERE organization_id=? AND active=1 ORDER BY name',[$s->org]));
        $pages=[];
        foreach($s->rows('SELECT id,draft_json,type_id FROM landing_page_records WHERE organization_id=? ORDER BY id',[$s->org]) as $p)$pages[$p['id']]=LandingReference::internalName(json_decode($p['draft_json'],true,16,JSON_THROW_ON_ERROR));
        $type=$r['type_id']??'';$page=$r['page_id']??'';$status=$r['status']??'planned';
        $posted=$filters['session_draft']??null;
        if(is_array($posted)){
            $type=is_string($posted['type']??null)?$posted['type']:'';
            $page=is_string($posted['landing_id']??null)?$posted['landing_id']:'';
            $status=is_string($posted['status']??null)?$posted['status']:'planned';
            foreach(['host','first','last','start','end','repeat','format','place','link','meeting_mode','capacity'] as $k)$cfg[$k]=is_string($posted['open_'.$k]??null)?$posted['open_'.$k]:'';
            $cfg['exceptions']=preg_split('/[\s,;]+/',is_string($posted['open_exceptions']??null)?$posted['open_exceptions']:'',-1,PREG_SPLIT_NO_EMPTY);
        }
        $calendar=self::calendarReturn($filters);
        $ownList=$calendar==='?page=my_sessions';
        if($ownList&&!$id&&!is_array($posted))$cfg['host']=$s->actor();
        $originSuffix=$ownList?'&amp;from_view=my_sessions':'';
        $listBack=$calendar??'?page=sessions';
        if($calendar!==null&&!$ownList){
            $origin=['from_calendar'=>$filters['from_calendar']];
            if(str_contains($calendar,'&focus_day='))$origin['focus_day']=$filters['focus_day'];
            if(str_starts_with($calendar,'?page=calendar&')){
                $origin['advisor_filter']=$filters['advisor_filter']??'0';
                if(($filters['outlook']??'')==='1')$origin['outlook']='1';
                if(!$id&&!is_array($posted)&&isset(OpenConsultation::hosts($s)[$origin['advisor_filter']]))$cfg['host']=$origin['advisor_filter'];
            }else $origin['from_view']=$filters['from_view'];
            $originSuffix=V::e('&'.http_build_query($origin));
        }
        if(!$s->role('administrator')){
            $events=$this->events(true);
            $rows=array_values(array_filter($events,fn($e)=>$e['id']===$id));
            $oid=empty($filters['occurrence'])?0:PortalStore::positive($filters['occurrence']);
            if(!$oid)return V::panel('Termine der Sprechstunde',self::table($rows,$s));
            $event=array_values(array_filter($rows,fn($e)=>$e['occurrence_id']===$oid))[0]??throw new \InvalidArgumentException('Einzeltermin nicht gefunden.');
            $back=$calendar??'?page=my_sessions';
            $format=match($event['format']){'onsite'=>'Vor Ort','hybrid'=>'Hybrid',default=>PersonalConnections::label($cfg)};
            $facts=['Termin'=>self::displayDate($event['date']).' · '.$event['start'].' – '.$event['end'].' Uhr',
                'Berater'=>$event['host'],'Landingpage'=>$event['landing'],'Wiederholung'=>$event['repeat'],'Veranstaltungsart'=>$format];
            if($event['format']!=='online')$facts['Veranstaltungsort']=$event['place'];
            $detail='<section class="dn-workflow" data-session-detail="'.$oid.'"><h3>'.V::e($event['name']).'</h3>'.V::badge($event['display_status']);
            foreach($facts as $label=>$value)$detail.='<p><strong>'.V::e($label).'</strong> '.V::e($value).'</p>';
            if($event['status']==='Geplant'&&$event['conflict']===null&&$event['format']!=='onsite'){
                $join=OpenSessionGraphSync::link($s,$oid,$cfg);
                if(str_starts_with($join,'https://')&&filter_var($join,FILTER_VALIDATE_URL))$detail.='<a class="button" rel="noopener noreferrer" target="_blank" href="'.V::e($join).'">Besprechung öffnen</a>';
            }
            $detail.='</section>';
            if(GroupRegistration::capacity($cfg)>0)$detail.=(new GroupRegistration($s))->adminTable($oid);
            $detail.='<div class="actions"><a class="button cancel" href="'.V::e($back).'">Schließen</a></div>';
            return $this->planningDialog('Sprechstunde ansehen',$detail,$back,V::panel('Meine Sprechstunden',self::table($events,$s)));
        }
        // Never refresh a stale edit token when redisplaying rejected input.
        $revision=is_array($posted)?(is_string($posted['plan_revision']??null)?$posted['plan_revision']:''):($r?(new OpenSessionPlans($s))->revision($r):'');
        if($id&&!empty($filters['occurrence'])){
            $oid=PortalStore::positive($filters['occurrence']);
            $o=$s->one('SELECT o.*,'.OpenSessionPlans::DEPENDENCIES.' FROM open_session_occurrences o WHERE o.id=? AND o.plan_id=?',[$oid,$id])??throw new \InvalidArgumentException('Einzeltermin nicht gefunden.');
            $zone=new \DateTimeZone($s->organization()['timezone']);$a=PortalStore::fromUtc($o['starts_at'])->setTimezone($zone);$b=PortalStore::fromUtc($o['ends_at'])->setTimezone($zone);
            $future=$a->getTimestamp()>time();$series='<a class="button" href="?page=sessions&amp;edit='.$id.$originSuffix.'">Serie bearbeiten</a>';
            $draft=$filters['session_draft']??[];
            $value=static fn($k,$default='')=>is_string($draft[$k]??null)?$draft[$k]:(string)$default;
            $selected=array_map('intval',array_column($s->rows('SELECT topic_id FROM open_session_topics WHERE plan_id=?',[$id]),'topic_id'));
            if($draft)$selected=is_array($draft['topics']??null)?array_map('intval',array_filter($draft['topics'],'is_string')):[];
            $fields='<fieldset class="plan-group"><legend>Zuordnung</legend><div class="theme-field-grid">'.V::select('type','Sprechstundentyp',[''=>'Bitte Sprechstundentyp auswählen']+$types,$value('type',$type)).V::select('landing_id','Landingpage',[''=>'Bitte Landingpage auswählen']+$pages,$value('landing_id',$page)).V::select('open_host','Berater / Gastgeber',[''=>'Bitte Berater auswählen']+OpenConsultation::hosts($s),$value('open_host',$cfg['host'])).$this->topicControl($id,$selected).'</div></fieldset>';
            $canCancel=$future&&!$o['cancelled']&&$r['status']!=='cancelled';
            $block=OpenSessionPlans::changeBlock($o);
            $editable=$canCancel&&$block==='';
            $stamp=$a->format('d.m.Y H:i').' – '.$b->format('H:i').' Uhr';
            $record=($types[$type]??'Sprechstunde').' · '.$stamp;
            $tools=$editable?'<div id="session-occurrence-fields" class="occurrence-tools"><span>Einzeltermin · '.V::e($stamp).'</span><div>'.$series.'<button type="submit" class="danger" form="cancel-this-occurrence" data-confirm="Nur diesen Einzeltermin absagen? Weitere Termine bleiben erhalten." data-confirm-record="'.V::e($record).'">Einzeltermin absagen</button></div></div>':'';
            $fields.='<fieldset class="plan-group"><legend>Termin</legend><div class="theme-field-grid">'.V::field('date','Datum',$value('date',$o['local_date']),'date').V::field('start','Beginn',$value('start',$a->format('H:i')),'time').V::field('end','Ende',$value('end',$b->format('H:i')),'time').$tools.'</div></fieldset>';
            $fields.='<fieldset class="plan-group"><legend>Veranstaltungsort &amp; Teilnahme</legend><div class="theme-field-grid">'.V::select('open_format','Veranstaltungsart',['online'=>'Online','onsite'=>'Vor Ort','hybrid'=>'Hybrid'],$value('open_format',$cfg['format'])).V::field('open_place','Veranstaltungsort',$value('open_place',$cfg['place']),'text',false).$this->meetingControls($value('open_host',$cfg['host']),$value('open_format',$cfg['format']),$value('open_meeting_mode',$cfg['meeting_mode']??'manual'),$value('open_link',$cfg['link']??'')).'<div class="plan-participation">'.V::field('open_capacity','Teilnehmerlimit (0 = offen)',$value('open_capacity',$cfg['capacity']??0),'number').V::select('status','Planungsstatus',['planned'=>'Geplant','draft'=>'Entwurf'],$value('status',$r['status'])) .'</div></div></fieldset>';
            $conflict=OpenConsultation::occurrenceConflict($s,array_replace($r,$o,['occurrence_id'=>$oid]));
            // The editor remains available to resolve conflicts without deleting the plan.
            if($conflict!==null)$fields='<p class="form-field-full notice error" role="alert">'.V::e($conflict).'. Bitte Termin oder Berater korrigieren. Die öffentliche Teilnahme ist bis dahin gesperrt.</p>'.$fields;
            $reportBack=isset($filters['from_report'])?(new Reporting($s))->occurrenceReturn($oid,$filters):null;
            $back=$calendar??$reportBack??'?page=sessions';
            $editor=$editable?V::dialogForm(substr($back,strlen('?page=')),'session_edit_occurrence',$fields,'Speichern',['id'=>$id,'occurrence'=>$oid,'plan_revision'=>$revision],'Einzeltermin speichern'):'';
            $summary='<p>'.V::e($types[$type]??'Sprechstunde').' · '.V::e($pages[$page]??'Landingpage').' · '.V::e($a->format('d.m.Y H:i').' – '.$b->format('H:i')).' Uhr</p>';
            if($editable)$summary.='<p>Änderungen betreffen nur diesen Einzeltermin, nicht die gesamte Serie.</p>';
            elseif($o['cancelled']||$r['status']==='cancelled')$summary.=V::badge('Abgesagt');
            elseif($canCancel)$summary.='<p>'.V::e($block).'</p>'.V::form('session_cancel_occurrence','','Einzeltermin absagen',['id'=>$id,'occurrence'=>$oid,'occurrence_revision'=>OpenSessionPlans::occurrenceRevision($r,$o)],true,confirmationRecord:$record);
            elseif($r['status']==='draft')$summary.=V::badge('Entwurf');
            elseif($b->getTimestamp()>time())$summary.=V::badge('Läuft gerade');
            else $summary.=V::badge('Abgelaufen');
            if(($cfg['meeting_mode']??'manual')==='graph'){
                $g=$s->one('SELECT state,join_url,error_code FROM open_session_graph_events WHERE organization_id=? AND occurrence_id=?',[$s->org,$oid]);
                $summary.='<p><strong>Microsoft Outlook / Teams:</strong> '.V::e(match($g['state']??''){ 'synced'=>OpenSessionGraphSync::isCurrent($s,$oid)?'Synchronisiert':($o['cancelled']||$r['status']!=='planned'?'Entfernung in Outlook ausstehend':'Aktualisierung ausstehend – Kalenderzuordnung und Synchronisierung prüfen.'),'unknown'=>'Schreibergebnis unklar – Microsoft-Kalender prüfen','failed'=>'Zuordnung prüfen','deleted'=>'Entfernt',default=>'Synchronisierung ausstehend; erfordert Freigabe und Cron.'}).'</p>';
            }
            if(!$future&&!$o['cancelled']&&$b->getTimestamp()<=time()&&$status==='planned'&&$s->enabled('reports')){
                $report=$s->one('SELECT received_at FROM open_session_reports WHERE occurrence_id=?',[$oid]);
                $archiveState=$s->one('SELECT state,revision,next_attempt_at FROM open_session_attendance_state WHERE occurrence_id=?',[$oid]);
                $teams=OpenSessionAttendance::expected($cfg)&&OpenSessionGraphSync::link($s,$oid,$cfg)!=='';
                $message=$report?'Anwesenheitsbericht lokal archiviert.':match(true){
                    ($archiveState['state']??'')==='deleted'=>'Bericht bewusst gelöscht. Kein automatischer Wiederimport.',
                    !OpenSessionAttendance::expected($cfg)=>'Kein Teams-Anwesenheitsbericht vorgesehen.',
                    !$teams=>'Meeting-Link ausstehend – noch kein Anwesenheitsbericht abrufbar.',
                    ($archiveState['state']??'')==='retry'=>'Bericht ausstehend. Nächster Abrufversuch: '.($archiveState['next_attempt_at']??'–').' UTC.',
                    default=>'Kein Anwesenheitsbericht vorhanden.'
                };
                $attendance=new OpenSessionAttendance($s);
                $holdReason=$report?$attendance->reportHoldReason($oid):null;
                $refreshReason=$attendance->refreshBlockedReason($oid);
                $summary.='<p>'.V::e($message).'</p>';
                if($holdReason!==null&&$holdReason!==$refreshReason)$summary.='<p class="muted">'.V::e($holdReason).'</p>';
                if($refreshReason!==null)$summary.='<p class="muted" id="attendance-refresh-protection">'.V::e($refreshReason).'</p>';
                $summary.='<div class="panel-actions">';
                if($report)$summary.=V::form('session_attendance_delete','','Anwesenheitsbericht löschen',['id'=>$id,'occurrence'=>$oid,'report_revision'=>$attendance->deletionRevision($oid)],true,'Anwesenheitsbericht und Teilnehmerdaten löschen? Ein automatischer Wiederimport bleibt gesperrt.',blockedReason:$holdReason??'');
                if($s->enabled('integrations')&&$s->graph?->attendanceIdentity((int)$r['advisor_id'])!==null&&$teams){
                    $restore=($archiveState['state']??'')==='deleted';
                    $label=$restore?'Bericht erneut importieren':'Microsoft-Anwesenheitsbericht abrufen';
                    $summary.=$refreshReason===null?V::form('session_attendance','',$label,['id'=>$id,'occurrence'=>$oid,'archive_revision'=>$archiveState['revision']??0,'archive_intent'=>$restore?'restore':'fetch'],false,$restore?'Den bewusst gelöschten Bericht einschließlich Teilnehmerdaten erneut von Microsoft Teams abrufen und lokal speichern?':''):'<div class="form"><div class="actions"><button type="button" class="save" disabled aria-describedby="attendance-refresh-protection">'.V::e($label).'</button></div></div>';
                }
                $summary.='<a class="button" href="'.V::e($reportBack??'?page=reports&report_tab=sessions&report_session='.$oid.'&year='.$a->format('Y')).'">Zur Auswertung</a></div>';
            }
            if($editable){
                // Keep cancellation independent from validation and unsaved editor values.
                $detail=$editor.'<form id="cancel-this-occurrence" hidden method="post"><input type="hidden" name="csrf" value="'.V::e(Security::csrf()).'"><input type="hidden" name="action" value="session_cancel_occurrence"><input type="hidden" name="id" value="'.$id.'"><input type="hidden" name="occurrence" value="'.$oid.'"><input type="hidden" name="occurrence_revision" value="'.OpenSessionPlans::occurrenceRevision($r,$o).'"></form>';
                if(($cfg['meeting_mode']??'manual')==='graph')$detail.=V::panel('Synchronisierung',$summary);
            }else{
                $detail=V::panel('Einzeltermin','<div id="session-occurrence-fields">'.$summary.'</div>',$series);
            }
            if(isset($report)&&$report){
                $seen=[];$attendees=[];$redacted=0;
                foreach(OpenSessionAttendance::summaries($s->rows('SELECT record_key,participant_key,display_name,email,seconds_attended,first_join_at,last_leave_at,intervals_json FROM open_session_attendees WHERE occurrence_id=? ORDER BY seconds_attended DESC,display_name,record_key',[$oid])) as $at){
                    if(OpenSessionAttendance::redacted($at)){$redacted++;continue;}
                    $key=$at['participant_key']??('anon:'.$at['record_key']);if(isset($seen[$key]))continue;$seen[$key]=true;
                    $fmt=fn($v)=>$v===null?'–':PortalStore::fromUtc($v)->setTimezone($zone)->format('d.m.Y H:i:s');
                    $attendees[]=[V::e($at['display_name']),V::e($at['email']??'Nicht identifizierbar'),V::e($fmt($at['first_join_at'])),V::e($fmt($at['last_leave_at'])),V::e(OpenSessionAttendance::minutes($at['seconds_attended'],$at['duration_lower_bound']))];
                }
                // The reporting filter uses the organization's current zone, not the original series date.
                $reportDay=$a->format('Y-m-d');
                $exportAvailable=Reporting::attendanceExportAvailable(['report'=>true,'count'=>count($attendees)+$redacted,'redacted'=>$redacted]);
                $detail.=V::panel('Teilnehmer dieser Sprechstunde',OpenSessionAttendance::redactionNote($redacted).V::table(['Name','E-Mail','Erster Beitritt','Letztes Verlassen','Anwesenheit (Min.)'],$attendees),$exportAvailable?'<a class="button" href="?export=report_attendance&amp;occurrence='.$oid.'&amp;from='.$reportDay.'&amp;until='.$reportDay.'">CSV exportieren</a>':'');
            }
            if(GroupRegistration::capacity($cfg)>0)$detail.=(new GroupRegistration($s))->adminTable($oid);
            return $this->planningDialog('Sprechstunde bearbeiten',$detail.($editable?'':'<div class="actions"><a class="button cancel" href="'.V::e($back).'">Zurück zur Übersicht</a></div>'),$back,$ownList?$this->render(true):null);
        }
        $past=$r&&$s->one('SELECT id FROM open_session_occurrences WHERE plan_id=? AND starts_at<=UTC_TIMESTAMP() LIMIT 1',[$id]);$individual=$r&&(!empty($cfg['locked'])||$s->one('SELECT id FROM open_session_occurrences WHERE plan_id=? AND individually_edited=1 LIMIT 1',[$id]));
        if(!$types||!$pages)return $this->planningDialog('Sprechstunde planen',V::panel('Stammdaten erforderlich','<p>Mindestens einen aktiven Sprechstundentyp und eine Landingpage anlegen.</p><div class="inline-actions"><a class="button" href="?page=types">Sprechstundentypen</a><a class="button" href="?page=landing">Landingpages</a></div>'),$listBack);
        $selected=$r?array_map('intval',array_column($s->rows('SELECT topic_id FROM open_session_topics WHERE plan_id=?',[$id]),'topic_id')):[];
        if(is_array($posted))$selected=is_array($posted['topics']??null)?array_map('intval',array_filter($posted['topics'],'is_string')):[];
        $v=static fn($k,$default='')=>(string)($cfg[$k]??$default);
        $localDay=new \DateTimeImmutable('today',new \DateTimeZone($s->organization()['timezone']));
        $today=$localDay->modify('+1 day')->format('Y-m-d');
        // Only a validated day from the calendar overrides a type's weekday.
        $pickedDay='';
        if(!$id&&!is_array($posted)&&str_starts_with($calendar??'','?page=calendar&')){
            $period=$filters['from_calendar'];
            $candidate=strlen($period)===10?$period:self::focusDay($period,$filters['focus_day']??null);
            if($candidate>=$localDay->format('Y-m-d')){
                $pickedDay=$candidate;
                $today=$candidate;
            }
        }
        $fields='<input type="hidden" name="open_enabled" value="1"><fieldset class="plan-group"><legend>Zuordnung</legend><div class="theme-field-grid">'.V::select('type','Sprechstundentyp',[''=>'Bitte Sprechstundentyp auswählen']+$types,$type).V::select('landing_id','Landingpage',[''=>'Bitte Landingpage auswählen']+$pages,$page).V::select('open_host','Berater / Gastgeber',[''=>'Bitte Berater auswählen']+OpenConsultation::hosts($s),$v('host')).$this->topicControl($id,$selected).'</div></fieldset>';
        $defaults=[];
        if(!$id&&!is_array($posted))foreach($types as $tid=>$name){$d=ConsultationTypes::defaults($s,(int)$tid);$defaults[$tid]=['weekday'=>$pickedDay!==''?null:$d['weekday'],'start'=>$d['start_time'],'end'=>$d['end_time'],'host'=>$cfg['host']??($d['advisor_id']&&OpenConsultation::host($s,$d['advisor_id'],false)?$d['advisor_id']:null)];}
        $defaultData=V::e(json_encode($defaults,JSON_THROW_ON_ERROR));
        $fields.='<fieldset class="plan-group"><legend>Termin &amp; Wiederholung</legend><div class="theme-field-grid">'.V::field('open_first','Datum / erster Termin',$v('first',$today),'date').V::select('open_repeat','Wiederholung',['once'=>'Einmalig','weekly'=>'Wöchentlich','biweekly'=>'Alle zwei Wochen','monthly'=>'Monatlich'],$v('repeat','once')).V::field('open_start','Beginn',$v('start','11:00'),'time').V::field('open_end','Ende',$v('end','12:00'),'time').V::field('open_last','Letzter Termin spätestens am',$v('last',$today),'date').'</div><input type="hidden" name="open_exceptions" value="'.V::e(implode("\n",$cfg['exceptions']??[])).'"><div class="session-plan-preview" data-type-defaults="'.$defaultData.'" data-first-date="'.V::e($today).'" aria-live="polite"></div></fieldset>';
        $fields.='<fieldset class="plan-group"><legend>Veranstaltungsort &amp; Teilnahme</legend><div class="theme-field-grid">'.V::select('open_format','Veranstaltungsart',['online'=>'Online','onsite'=>'Vor Ort','hybrid'=>'Hybrid'],$v('format','online')).V::field('open_place','Veranstaltungsort',$v('place'),'text',false).$this->meetingControls($v('host'),$v('format','online'),$v('meeting_mode','manual'),$v('link'),$v('repeat','once')!=='once',!$id&&!is_array($posted)).'<div class="plan-participation">'.V::field('open_capacity','Teilnehmerlimit (0 = offen)',$v('capacity','0'),'number').V::select('status','Planungsstatus',['planned'=>'Geplant','draft'=>'Entwurf'],$status) .'</div></div></fieldset>';
        $canCancel=$id&&$r['status']!=='cancelled'&&$s->one('SELECT id FROM open_session_occurrences WHERE plan_id=? AND starts_at>UTC_TIMESTAMP() AND cancelled=0 LIMIT 1',[$id]);
        $seriesBlock=$id?(new OpenSessionPlans($s))->planBlock($id):'';
        $editor=($past||$individual)?'<p>Begonnene oder einzeln bearbeitete Serien bleiben für Auswertungen erhalten.'.($canCancel?' Zukünftige Termine können unten abgesagt werden.':'').'</p>':V::dialogForm(substr($listBack,strlen('?page=')),'session_save',$fields,'Speichern',['id'=>$id,'plan_revision'=>$revision]);
        $h=$seriesBlock!==''?'<p>'.V::e($seriesBlock).'</p>':$editor;
        if($id){
            $rows=[];$zone=new \DateTimeZone($s->organization()['timezone']);
            $seriesName=$s->type((int)$r['type_id'],false)['name'];
            foreach($s->rows('SELECT o.id,o.local_date,o.starts_at,o.ends_at,o.cancelled,o.calendar_sequence,'.OpenSessionPlans::DEPENDENCIES.' FROM open_session_occurrences o WHERE o.plan_id=? ORDER BY starts_at',[$id]) as $o){
                $future=strtotime($o['starts_at'].' UTC')>time();$record=$seriesName.' · '.self::displayDate($o['local_date']).' · '.PortalStore::fromUtc($o['starts_at'])->setTimezone($zone)->format('H:i').' – '.PortalStore::fromUtc($o['ends_at'])->setTimezone($zone)->format('H:i').' Uhr';$rows[]=[V::e(self::displayDate($o['local_date'])),V::badge($o['cancelled']?'Abgesagt':($r['status']==='draft'?'Entwurf':($future?'Geplant':(strtotime($o['ends_at'].' UTC')>time()?'Läuft gerade':'Abgelaufen')))),'<a class="button" href="?page=sessions&amp;edit='.$id.'&amp;occurrence='.$o['id'].$originSuffix.'">Öffnen</a>'.($future&&!$o['cancelled']?V::form('session_cancel_occurrence','','Absagen',['id'=>$id,'occurrence'=>$o['id'],'occurrence_revision'=>OpenSessionPlans::occurrenceRevision($r,$o)],true,confirmationRecord:$record):'').($future?V::form('session_occurrence_delete','','Löschen',['id'=>$id,'occurrence'=>$o['id'],'occurrence_revision'=>OpenSessionPlans::occurrenceRevision($r,$o)],true,confirmationRecord:$record,blockedReason:OpenSessionPlans::changeBlock($o)):'')];
            }
            $h.=V::panel('Einzeltermine',V::table(['Datum','Status','Aktionen'],$rows),($canCancel?V::form('session_cancel','','Zukünftige Termine absagen',['id'=>$id,'plan_revision'=>$revision],true,confirmationRecord:$seriesName):'').(!$past?V::form('session_delete','','Löschen',['id'=>$id,'plan_revision'=>$revision],true,confirmationRecord:$seriesName,blockedReason:$seriesBlock):''));
        }
        return $this->planningDialog($id?'Sprechstunde bearbeiten':'Sprechstunde planen',$h,$listBack,$ownList?$this->render(true):null);
    }
    public function render(bool $mine=false,string $month='',string $route=''):string {
        $s=$this->s;$zone=new \DateTimeZone($s->organization()['timezone']);$events=$this->events($mine);
        $allMonths=$month==='';
        if($route!=='calendar'&&$allMonths)return V::panel($mine?'Meine Sprechstunden':'Sprechstunden',self::table($events,$s,false,$mine));
        $today=(new \DateTimeImmutable('today',$zone))->format('Y-m-d');
        if($month===''){
            $month=substr($today,0,7);
            $future=array_values(array_filter($events,fn($e)=>$e['date']>=$today));
            if(!array_filter($events,fn($e)=>str_starts_with($e['date'],$month))&&$future)$month=substr($future[0]['date'],0,7);
        }
        if(!preg_match('/^\d{4}-(0[1-9]|1[0-2])$/D',$month)||$month<'2000-01'||$month>'2100-12')throw new \InvalidArgumentException('Ungültiger Kalendermonat.');
        $first=new \DateTimeImmutable($month.'-01',$zone);$page=$route==='calendar'?'calendar':($mine?'my_sessions':'sessions');
        $inMonth=array_values(array_filter($events,fn($e)=>str_starts_with($e['date'],$month)));
        $link=fn($d)=>'?page='.$page.'&amp;month='.$d->format('Y-m');
        $months=['Januar','Februar','März','April','Mai','Juni','Juli','August','September','Oktober','November','Dezember'];
        $nav='<div class="session-month-nav">'.($month>'2000-01'?'<a class="button" href="'.$link($first->modify('-1 month')).'" aria-label="Vormonat">‹</a>':'').'<strong>'.$months[(int)$first->format('n')-1].' '.$first->format('Y').'</strong>'.($month<'2100-12'?'<a class="button" href="'.$link($first->modify('+1 month')).'" aria-label="Folgemonat">›</a>':'').'<a class="button" href="?page='.$page.'&amp;month='.substr($today,0,7).'">Heute</a><form method="get" class="month-picker"><input type="hidden" name="page" value="'.$page.'">'.V::calendarMonth($month).'<button>Öffnen</button></form>'.($s->role('administrator')?'<a class="button" href="?page=sessions&amp;edit=new&amp;from_calendar='.$month.'&amp;from_view='.$page.'">Sprechstunden planen</a>':'').'</div>';
        $grid='<div class="session-month-grid">';foreach(['Mo','Di','Mi','Do','Fr','Sa','So'] as $day)$grid.='<div class="month-day-name">'.$day.'</div>';
        $cursor=$first->modify('monday this week');$end=$first->modify('last day of this month')->modify('sunday this week');
        for(;$cursor<=$end;$cursor=$cursor->modify('+1 day')){
            $date=$cursor->format('Y-m-d');$grid.='<div class="month-day'.($cursor->format('Y-m')!==$month?' out-month':'').($date===$today?' today':'').'"><strong>'.$cursor->format('j').'</strong>';
            foreach($inMonth as $e)if($e['date']===$date)$grid.='<a class="month-event" href="'.self::link($e,$s).'&amp;from_calendar='.$month.'&amp;from_view='.$page.'"><span>'.V::e($e['start'].'–'.$e['end']).'</span><strong>'.V::e($e['name']).'</strong><small>'.V::e($e['host']).' · '.V::e($e['display_status']).'</small></a>';
            $grid.='</div>';
        }$grid.='</div>';
        if(!$inMonth&&$events){$firstDate=$events[0]['date'];$lastDate=$events[count($events)-1]['date'];$nav.='<div class="panel-actions"><span>Keine Sprechstunden in diesem Monat.</span><a class="button" href="?page='.$page.'&amp;month='.substr($firstDate,0,7).'">Erster hinterlegter Termin</a><a class="button" href="?page='.$page.'&amp;month='.substr($lastDate,0,7).'">Letzter hinterlegter Termin</a></div>';}
        return V::panel('Monatskalender',$nav.'<div class="month-scroll">'.$grid.'</div>','<a class="button" href="?page='.($mine?'my_sessions':'sessions').'">Listenansicht</a>');
    }
}
