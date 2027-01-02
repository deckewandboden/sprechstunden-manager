<?php
declare(strict_types=1);
namespace SprechstundenManager;
require_once __DIR__.'/PortalStore.php';
require_once __DIR__.'/PortalView.php';
require_once __DIR__.'/OpenSessionAttendance.php';
use SprechstundenManager\PortalView as V;
/** Attendee details and personal CSV require administrator; viewer exports are aggregate only. */
final class Reporting {
    public function __construct(private PortalStore $s){}
    private ?array $exampleContext=null;
    private function examples():array {
        return $this->exampleContext??=class_exists(PortalExamples::class,false)?(new PortalExamples($this->s))->reportContext():[];
    }
    private function advisorLabel(int $id,string $label):string {
        return $label==='Berater #'.$id?($this->examples()['names'][$id]??$label):$label;
    }
    private static function attendanceSource(array $history):string {
        $demo=0;foreach($history as $entry)if(!empty($entry['demo']))$demo++;
        return !$demo?'Microsoft Teams':($demo===count($history)?'Demodaten':'Microsoft Teams und Demodaten');
    }
    public ?string $detailTitle=null;
    public ?string $detailDescription=null;
    public string $detailActions='';
    private function guard():void {$this->s->requireRole('administrator','viewer');$this->s->requireModule('reports');}
    private function date(string $value,\DateTimeZone $zone):\DateTimeImmutable {
        if(!preg_match('/^\d{4}-\d{2}-\d{2}$/D',$value))throw new \InvalidArgumentException('Ungültiger Auswertungszeitraum.');
        $d=\DateTimeImmutable::createFromFormat('!Y-m-d',$value,$zone);
        if(!$d||$d->format('Y-m-d')!==$value||(int)$d->format('Y')<2000||(int)$d->format('Y')>2100)throw new \InvalidArgumentException('Ungültiger Auswertungszeitraum.');
        return $d;
    }
    public function advisors():array {
        $s=$this->s;$this->guard();
        $historical='';
        if($s->enabled('consultations'))$historical.=" OR EXISTS(SELECT 1 FROM open_session_plans op WHERE op.organization_id=u.organization_id AND op.advisor_id=u.id)";
        if($s->enabled('appointments'))$historical.=" OR EXISTS(SELECT 1 FROM consultation_slots sl WHERE sl.organization_id=u.organization_id AND sl.advisor_id=u.id)";
        if($s->enabled('questions'))$historical.=" OR EXISTS(SELECT 1 FROM question_assignments a JOIN questions q ON q.id=a.question_id WHERE q.organization_id=u.organization_id AND a.advisor_id=u.id)";
        $options=$s->rows("SELECT u.id,COALESCE(NULLIF(p.public_name,''),CONCAT('Berater #',u.id)) name FROM users u LEFT JOIN advisor_profiles p ON p.user_id=u.id AND p.published=1 WHERE u.organization_id=? AND (EXISTS(SELECT 1 FROM user_roles ur JOIN roles r ON r.id=ur.role_id WHERE ur.user_id=u.id AND r.code='advisor')".$historical.") ORDER BY name,u.id",[$s->org]);
        foreach($options as $i=>$row)$options[$i]['name']=$this->advisorLabel((int)$row['id'],$row['name']);
        return $options;
    }
    public function filters(array $input):array {
        $this->guard();$s=$this->s;$zone=CalendarRules::timezone($s->organization()['timezone']);$today=new \DateTimeImmutable('today',$zone);
        $get=static function(string $k,string $default)use($input):string{$v=$input[$k]??$default;if(!is_string($v))throw new \InvalidArgumentException('Ungültiger Filter.');return $v;};
        $anchor=$get('from','')!==''?$get('from',''):$get('until','');
        $defaultYear=$anchor===''&&$s->role('administrator')&&($this->examples()['staging']??false)?'all':$today->format('Y');
        $year=$get('year',preg_match('/^\d{4}-\d{2}-\d{2}$/D',$anchor)?substr($anchor,0,4):$defaultYear);if($year!=='all'&&!preg_match('/^(20[0-9]{2}|2100)$/D',$year))throw new \InvalidArgumentException('Ungültiges Auswertungsjahr.');
        $fromDefault=$year==='all'?'2000-01-01':$year.'-01-01';$untilDefault=$year==='all'?'2100-12-31':$year.'-12-31';
        $from=$this->date($get('from','')===''?$fromDefault:$get('from',''),$zone);
        $until=$this->date($get('until','')===''?$untilDefault:$get('until',''),$zone);
        if($until<$from)throw new \InvalidArgumentException('Das Bis-Datum darf nicht vor dem Von-Datum liegen.');
        if($year!=='all'&&$from->diff($until)->days>365)throw new \InvalidArgumentException('Auswertung: höchstens 366 aufeinanderfolgende Kalendertage.');
        if($year!=='all'&&($from->format('Y')!==$year||$until->format('Y')!==$year)){
            if(isset($input['year']))throw new \InvalidArgumentException('Beide Daten müssen im gewählten Jahr liegen. Für mehrere Jahre bitte „Alle Jahre“ auswählen.');
            $year='all';
        }
        $id=static function(string $raw):int{return $raw==='0'?0:PortalStore::positive($raw);};
        $type=$id($get('type_filter','0'));$advisor=$id($get('advisor_filter','0'));
        $topic=$id($get('topic_filter','0'));if($topic&&!$s->one('SELECT id FROM consultation_topics WHERE organization_id=? AND id=?',[$s->org,$topic]))throw new \InvalidArgumentException('Beratungsthema nicht verfügbar.');
        if($type)$s->type($type);
        if($advisor&&!in_array($advisor,array_map('intval',array_column($this->advisors(),'id')),true))throw new \InvalidArgumentException('Beraterfilter nicht verfügbar.');
        return ['from'=>$from->format('Y-m-d'),'until'=>$until->format('Y-m-d'),'fromUtc'=>PortalStore::utc($from),'endUtc'=>PortalStore::utc($until->modify('+1 day')),'type'=>$type,'advisor'=>$advisor,'topic'=>$topic,'year'=>$year,'zone'=>$zone->getName()];
    }
    private static function totals():array{return ['slots'=>0,'booked'=>0,'unbooked'=>0,'cancelled'=>0,'bookings'=>0,'cancelled_bookings'=>0];}
    private static function percent(array $r):?int{$den=$r['booked']+$r['unbooked'];return $den?(int)round($r['booked']*100/$den):null;}
    private function appointmentData(array $f):array {
        $s=$this->s;$where='sl.organization_id=? AND sl.starts_at>=? AND sl.starts_at<?';$args=[$s->org,$f['fromUtc'],$f['endUtc']];
        if($f['type']){$where.=' AND sl.type_id=?';$args[]=$f['type'];}
        if($f['advisor']){$where.=' AND sl.advisor_id=?';$args[]=$f['advisor'];}
        if($f['topic']){$where.=' AND bd.topic_id=?';$args[]=$f['topic'];}
        $rows=$s->rows("SELECT sl.type_id,sl.advisor_id,t.name type_name,bd.topic_id,COALESCE(bd.topic_name,'Ohne Themenzuordnung') topic_name,COALESCE(NULLIF(p.public_name,''),CONCAT('Berater #',sl.advisor_id)) advisor_name,COUNT(sl.id) slots,SUM(sl.status='booked') booked,SUM(sl.status='open') unbooked,SUM(sl.status='cancelled') cancelled,COUNT(b.id) bookings,SUM(CASE WHEN sl.status='cancelled' AND b.id IS NOT NULL THEN 1 ELSE 0 END) cancelled_bookings FROM consultation_slots sl JOIN consultation_types t ON t.id=sl.type_id AND t.organization_id=sl.organization_id LEFT JOIN advisor_profiles p ON p.user_id=sl.advisor_id AND p.published=1 LEFT JOIN bookings b ON b.slot_id=sl.id LEFT JOIN booking_details bd ON bd.booking_id=b.id WHERE ".$where." GROUP BY sl.type_id,sl.advisor_id,t.name,advisor_name,bd.topic_id,bd.topic_name ORDER BY t.name,advisor_name",$args);
        $total=self::totals();$types=[];$advisors=[];$topics=[];
        foreach($rows as $r){
            $tid=(int)$r['type_id'];$aid=(int)$r['advisor_id'];$topicKey=($r['topic_id']??0).':'.$r['topic_name'];$topics[$topicKey]??=['name'=>$r['topic_name']]+self::totals();
            $types[$tid]??=['name'=>$r['type_name']]+self::totals();$advisors[$aid]??=['name'=>$this->advisorLabel($aid,$r['advisor_name'])]+self::totals();
            foreach(array_keys($total) as $k){$value=(int)$r[$k];$types[$tid][$k]+=$value;$advisors[$aid][$k]+=$value;$topics[$topicKey][$k]+=$value;$total[$k]+=$value;}
        }
        foreach($types as &$r)$r['occupancy']=self::percent($r);unset($r);
        foreach($advisors as &$r)$r['occupancy']=self::percent($r);unset($r);
        foreach($topics as &$r)$r['occupancy']=self::percent($r);unset($r);
        $total['occupancy']=self::percent($total);
        return ['total'=>$total,'types'=>array_values($types),'advisors'=>array_values($advisors),'topics'=>array_values($topics)];
    }
    private function questionData(array $f):array {
        $s=$this->s;$where='q.organization_id=? AND q.created_at>=? AND q.created_at<?';$args=[$s->org,$f['fromUtc'],$f['endUtc']];
        if($f['type']){$where.=' AND q.type_id=?';$args[]=$f['type'];}
        if($f['advisor']){$where.=' AND a.advisor_id=?';$args[]=$f['advisor'];}
        if($f['topic']){$where.=' AND qt.topic_id=?';$args[]=$f['topic'];}
        $rows=$s->rows("SELECT t.name type_name,COALESCE(ct.name,'Ohne Themenzuordnung') topic_name,COUNT(q.id) questions,SUM(q.status='open') open_count,SUM(q.status='in_progress') in_progress,SUM(q.status='closed') closed_count,SUM(a.advisor_id IS NULL) unassigned FROM questions q JOIN consultation_types t ON t.id=q.type_id AND t.organization_id=q.organization_id LEFT JOIN question_topics qt ON qt.question_id=q.id LEFT JOIN consultation_topics ct ON ct.id=qt.topic_id AND ct.organization_id=q.organization_id LEFT JOIN question_assignments a ON a.question_id=q.id WHERE ".$where." GROUP BY t.id,t.name,qt.topic_id,ct.name ORDER BY t.name,topic_name",$args);
        $total=['questions'=>0,'open_count'=>0,'in_progress'=>0,'closed_count'=>0,'unassigned'=>0];
        foreach($rows as &$r)foreach(array_keys($total) as $k){$r[$k]=(int)$r[$k];$total[$k]+=$r[$k];}
        unset($r);return ['total'=>$total,'topics'=>$rows];
    }
    private function sessionRows(array $rows):\Generator {
        $s=$this->s;
        $marks=static fn(array $ids):string=>implode(',',array_fill(0,count($ids),'?'));
        // Keep interval payloads bounded and preserve chronological order across batches.
        for($offset=0,$n=count($rows);$offset<$n;$offset+=25){
            $batch=array_slice($rows,$offset,25);
            $plans=array_values(array_unique(array_column($batch,'plan_id')));
            $groups=$reports=$byPlan=$registrations=$attendees=[];
            foreach($batch as $r){
                if(GroupRegistration::capacity(OpenSessionPlans::config($r))>0)$groups[]=$r['occurrence_id'];
                if($r['received_at']!==null)$reports[]=$r['occurrence_id'];
            }
            foreach($s->rows('SELECT ot.plan_id,t.id,t.name FROM open_session_topics ot JOIN consultation_topics t ON t.id=ot.topic_id WHERE t.organization_id=? AND ot.plan_id IN ('.$marks($plans).') ORDER BY ot.plan_id,t.name,t.id',[$s->org,...$plans]) as $v)$byPlan[$v['plan_id']][]=$v;
            if($groups){
                $extra=$s->role('administrator')?',contact_id,display_name,email,verified_at':'';
                foreach($s->rows('SELECT occurrence_id,status,attendance,verify_until'.$extra.' FROM group_registrations WHERE occurrence_id IN ('.$marks($groups).') ORDER BY occurrence_id,display_name,id',$groups) as $v)$registrations[$v['occurrence_id']][]=$v;
            }
            if($reports){
                foreach($s->rows('SELECT occurrence_id,record_key,participant_key,display_name,email,seconds_attended,first_join_at,last_leave_at,intervals_json FROM open_session_attendees WHERE occurrence_id IN ('.$marks($reports).') ORDER BY occurrence_id,seconds_attended DESC,display_name,record_key',$reports) as $v)$attendees[$v['occurrence_id']][]=$v;
            }
            foreach($batch as $r)yield [$r,$byPlan[$r['plan_id']]??[],$registrations[$r['occurrence_id']]??[],$attendees[$r['occurrence_id']]??[]];
        }
    }

    private function sessionData(array $f):array {
        $s=$this->s;$where='p.organization_id=? AND o.starts_at>=? AND o.starts_at<?';$args=[$s->org,$f['fromUtc'],$f['endUtc']];
        if($f['type']){$where.=' AND p.type_id=?';$args[]=$f['type'];}
        if($f['advisor']){$where.=' AND p.advisor_id=?';$args[]=$f['advisor'];}
        if($f['topic']){$where.=' AND EXISTS(SELECT 1 FROM open_session_topics ot WHERE ot.plan_id=p.id AND ot.topic_id=?)';$args[]=$f['topic'];}
        $rows=$s->rows("SELECT o.id occurrence_id,p.id plan_id,p.type_id,t.name type_name,p.advisor_id,COALESCE(NULLIF(ap.public_name,''),CONCAT('Berater #',p.advisor_id)) advisor_name,o.starts_at,o.ends_at,o.cancelled,p.status,p.config_json,p.page_id,CASE WHEN p.status='draft' THEN l.draft_json
                WHEN o.starts_at<=UTC_TIMESTAMP() THEN COALESCE((
                    SELECT v.published_json FROM landing_page_versions v
                    WHERE v.organization_id=p.organization_id AND v.page_id=p.page_id AND v.published_at<=o.starts_at
                    ORDER BY v.published_at DESC,v.id DESC LIMIT 1
                ),l.published_json)
                ELSE l.published_json END AS landing_report_json,r.received_at,r.report_key,ars.state AS archive_state FROM open_session_occurrences o JOIN open_session_plans p ON p.id=o.plan_id JOIN consultation_types t ON t.id=p.type_id AND t.organization_id=p.organization_id LEFT JOIN advisor_profiles ap ON ap.user_id=p.advisor_id AND ap.published=1 LEFT JOIN landing_page_records l ON l.id=p.page_id AND l.organization_id=p.organization_id LEFT JOIN open_session_reports r ON r.occurrence_id=o.id LEFT JOIN open_session_attendance_state ars ON ars.occurrence_id=o.id WHERE ".$where." ORDER BY o.starts_at,o.id",$args);
        $tot=['planned'=>0,'draft'=>0,'cancelled'=>0,'past'=>0,'reports'=>0,'missing'=>0,'deleted'=>0,'not_applicable'=>0,'participations'=>0,'identified'=>0,'topics'=>0,'repeat'=>0,'unknown'=>0,'redacted'=>0];$meetings=[];$topics=[];$persons=[];$known=[];$registrationMeetings=[];$registrationPeople=[];$registrationTotals=['sessions'=>0,'confirmed'=>0,'waiting'=>0,'pending'=>0,'cancelled'=>0,'event_cancelled'=>0,'expired'=>0,'past_confirmed'=>0,'present'=>0,'absent'=>0,'unknown'=>0];$groups=['month'=>[],'type'=>[],'topic'=>[],'advisor'=>[]];
        $now=time();$zone=new \DateTimeZone($f['zone']);
        foreach($this->sessionRows($rows) as [$r,$planTopics,$signups,$records]){
            $r['advisor_name']=$this->advisorLabel((int)$r['advisor_id'],$r['advisor_name']);
            $demoReport=isset($this->examples()['reports'][$r['report_key']??'']);
            $localStart=PortalStore::fromUtc($r['starts_at'])->setTimezone($zone);
            // Keep month, history and CSV in the same zone as the filters and visible timestamp.
            // The original local date identifies a series occurrence in the scheduling zone.
            $reportDay=$localStart->format('Y-m-d');
            $localEnd=PortalStore::fromUtc($r['ends_at'])->setTimezone($zone);
            $stamp=['starts_at'=>$r['starts_at'],'ends_at'=>$r['ends_at'],'scheduled'=>$localStart->format('d.m.Y H:i').' – '.$localEnd->format($localStart->format('Y-m-d')===$localEnd->format('Y-m-d')?'H:i':'d.m.Y H:i')];
            $id=(int)$r['occurrence_id'];$status=$r['cancelled']||$r['status']==='cancelled'?'Abgesagt':($r['status']==='draft'?'Entwurf':(strtotime($r['ends_at'].' UTC')<=$now?'Abgelaufen':(strtotime($r['starts_at'].' UTC')<=$now?'Läuft gerade':'Geplant')));
            $key=match($status){'Abgesagt'=>'cancelled','Entwurf'=>'draft','Abgelaufen'=>'past',default=>'planned'};$tot[$key]++;
            $labels=[];$topicGroups=[];
            foreach($planTopics as $topic){$labels[]=$topic['name'];$topicGroups[$topic['id']]=$topic['name'];if($status==='Abgelaufen')$topics[$topic['id']]=true;}
            $cfg=OpenSessionPlans::config($r);$capacity=GroupRegistration::capacity($cfg);
            if($capacity>0){
                $registered=['confirmed'=>0,'waiting'=>0,'pending'=>0,'cancelled'=>0,'event_cancelled'=>0,'expired'=>0,'present'=>0,'absent'=>0,'unknown'=>0];
                foreach($signups as $reg){
                    $state=$reg['status']==='pending'&&$reg['verify_until']<=gmdate('Y-m-d H:i:s')?'expired':$reg['status'];
                    $registered[$state]++;
                    if($status==='Abgelaufen'&&$state==='confirmed')$registered[$reg['attendance']]++;
                    if($s->role('administrator')&&$reg['verified_at']&&!str_ends_with($reg['email'],'@privacy.invalid'))$registrationPeople[]=[...$stamp,'date'=>$reportDay,'plan'=>(int)$r['plan_id'],'id'=>$id,'type'=>$r['type_name'],'name'=>$reg['display_name'],'email'=>$reg['email'],'status'=>GroupRegistration::label($state),'attendance'=>$reg['attendance'],'contact'=>(int)$reg['contact_id']];
                }
                $registrationMeetings[]=[...$stamp,'date'=>$reportDay,'plan'=>(int)$r['plan_id'],'id'=>$id,'type'=>$r['type_name'],'capacity'=>$capacity]+$registered;
                $registrationTotals['sessions']++;
                foreach(array_keys($registered) as $k)$registrationTotals[$k]+=$registered[$k];
                if($status==='Abgelaufen')$registrationTotals['past_confirmed']+=$registered['confirmed'];
            }
            $count=null;$keys=[];$identifiedKeys=[];$redacted=0;
            $deleted=$r['received_at']===null&&$r['archive_state']==='deleted';
            if($status==='Abgelaufen'){
                if($r['received_at']===null){
                    if($deleted)$tot['deleted']++;
                    elseif(OpenSessionAttendance::expected($cfg))$tot['missing']++;
                    else $tot['not_applicable']++;
                }
                else{
                    $tot['reports']++;$keys=[];
                    foreach(OpenSessionAttendance::summaries($records) as $at){
                        $pk=$at['participant_key'];$key=$pk??('anon:'.$at['record_key']);
                        if(isset($keys[$key]))continue;$keys[$key]=true;
                        if(OpenSessionAttendance::redacted($at)){$redacted++;$tot['redacted']++;continue;}
                        if($pk!==null){$known[$pk]=($known[$pk]??0)+1;$identifiedKeys[$pk]=true;}else $tot['unknown']++;
                        if($s->role('administrator')){
                            $identity=$pk??('anon:'.$id.':'.$at['record_key']);
                            $persons[$identity]??=['id'=>hash('sha256',$identity),'name'=>$at['display_name'],'email'=>$at['email'],'visits'=>0,'seconds'=>0,'duration_lower_bound'=>false,'events'=>[],'history'=>[]];
                            // Rows arrive chronologically. The directory uses the latest identity
                            // in this period, while each visit retains its own reported name.
                            $persons[$identity]['name']=$at['display_name'];
                            $persons[$identity]['email']=$at['email'];
                            $persons[$identity]['visits']++;$persons[$identity]['seconds']+=(int)$at['seconds_attended'];$persons[$identity]['duration_lower_bound']=$persons[$identity]['duration_lower_bound']||$at['duration_lower_bound'];$persons[$identity]['events'][]=$reportDay.' · '.$r['type_name'];$persons[$identity]['history'][]=[...$stamp,'demo'=>$demoReport,'name'=>$at['display_name'],'email'=>$at['email'],'date'=>$reportDay,'type'=>$r['type_name'],'advisor'=>$r['advisor_name'],'topics'=>implode(', ',$labels),'seconds'=>(int)$at['seconds_attended'],'duration_lower_bound'=>$at['duration_lower_bound'],'first'=>$at['first_join_at'],'last'=>$at['last_leave_at'],'plan'=>(int)$r['plan_id'],'id'=>$id];
                        }
                    }
                    $count=count($keys);$tot['participations']+=$count;
                }
            }
            if($status==='Abgelaufen'){
                foreach(['month'=>[substr($reportDay,0,7)=>substr($reportDay,0,7)],'type'=>[$r['type_id']=>$r['type_name']],'topic'=>$topicGroups?:[0=>'Ohne Themenzuordnung'],'advisor'=>[$r['advisor_id']=>$r['advisor_name']]] as $group=>$names)foreach($names as $key=>$name){
                    $groups[$group][$key]??=['name'=>$name,'sessions'=>0,'reports'=>0,'missing'=>0,'participations'=>0,'identified_keys'=>[]];
                    $groups[$group][$key]['sessions']++;if($count!==null){$groups[$group][$key]['reports']++;$groups[$group][$key]['participations']+=$count;$groups[$group][$key]['identified_keys']+=$identifiedKeys;}elseif(!$deleted&&OpenSessionAttendance::expected($cfg))$groups[$group][$key]['missing']++;
                }
            }
            // Prefer the last recorded publication at the start of this occurrence.
            // Older imports can lack versions. Only drafts may use unpublished content.
            $page=json_decode((string)($r['landing_report_json']??''),true);
            $pageName=is_array($page)&&is_string($page['title']??null)&&trim($page['title'])!==''?$page['title']:'Landingpage #'.(int)$r['page_id'];
            $reportStatus=$demoReport?'Demodaten':($deleted?'Gelöscht':($r['received_at']!==null?'Importiert':(in_array($status,['Abgesagt','Entwurf'],true)||!OpenSessionAttendance::expected($cfg)?'Nicht vorgesehen':($status==='Abgelaufen'?'Fehlt':'Ausstehend'))));
            $meetings[]=[...$stamp,'id'=>$id,'plan'=>(int)$r['plan_id'],'date'=>$reportDay,'type'=>$r['type_name'],'advisor'=>$r['advisor_name'],'topics'=>implode(', ',$labels),'page_name'=>$pageName,'report_status'=>$reportStatus,'redacted'=>$redacted,'status'=>$status,'count'=>$count,'report'=>$r['received_at']!==null];
        }
        foreach($groups as &$group)foreach($group as &$entry){$entry['identified']=count($entry['identified_keys']);unset($entry['identified_keys']);}unset($group,$entry);
        $tot['identified']=count($known);$tot['topics']=count($topics);$tot['repeat']=count(array_filter($known,fn($n)=>$n>1));ksort($groups['month']);
        $classified=$registrationTotals['present']+$registrationTotals['absent'];
        $registrationTotals['attendance_coverage']=$registrationTotals['past_confirmed']?(int)round($classified*100/$registrationTotals['past_confirmed']):null;
        $registrationTotals['no_show_rate']=$classified?(int)round($registrationTotals['absent']*100/$classified):null;
        // The approved participant directory prioritizes recurring guests.
        // Keep the chronological calculation above intact, then make the
        // latest visits visible first in the actual history and its CSV.
        $participants=array_values($persons);
        foreach($participants as &$person){$person['history']=array_reverse($person['history']);$person['events']=array_reverse($person['events']);}unset($person);
        $collator=class_exists(\Collator::class)?new \Collator('de_DE'):null;
        usort($participants,static function($a,$b)use($collator){
            $visits=$b['visits']<=>$a['visits'];if($visits!==0)return $visits;
            $name=$collator?$collator->compare($a['name'],$b['name']):strnatcasecmp($a['name'],$b['name']);
            return $name===false||$name===0?strcmp($a['id'],$b['id']):$name;
        });
        return ['total'=>$tot,'meetings'=>$meetings,'participants'=>$participants,'groups'=>$groups,'registration_meetings'=>$registrationMeetings,'registration_people'=>$registrationPeople,'registration_totals'=>$registrationTotals];
    }
    public function data(array $input):array {
        $f=$this->filters($input);$s=$this->s;
        // A consistent read snapshot without blocking the organization's appointment lock.
        $ownTransaction=!$s->db->inTransaction();if($ownTransaction)$s->db->beginTransaction();
        try{
            $result=['filters'=>$f,'sessions'=>$s->enabled('consultations')?$this->sessionData($f):null,'appointments'=>$s->enabled('appointments')?$this->appointmentData($f):null,'questions'=>$s->enabled('questions')?$this->questionData($f):null];if($ownTransaction)$s->db->commit();return $result;
        }catch(\Throwable $e){if($ownTransaction&&$s->db->inTransaction())$s->db->rollBack();throw $e;}
    }
    private static function metric(string $label,mixed $value):string{return V::panel($label,'<div class="metric">'.V::e($value).'</div>');}
    /** R08.61 source KPI component: no nested panel heading or divider. */
    private static function sessionMetric(string $label,mixed $value):string{return '<section class="panel r60-kpi"><span>'.V::e($label).'</span><strong>'.V::e($value).'</strong></section>';}
    private static function scheduledDate(array $row):string {
        $label=V::e($row['scheduled'].' Uhr');
        $instant=PortalStore::fromUtc($row['starts_at'])->format('Y-m-d\TH:i:s\Z');
        return '<time datetime="'.$instant.'" data-scheduled-start title="'.$label.'" aria-label="'.$label.'">'.V::e(substr($row['scheduled'],0,10)).'</time>';
    }
    private static function reportStatusLabel(string $state):string{return $state==='Fehlt'?'Bericht fehlt':$state;}
    private static function occupancy(?int $value):string{return $value===null?'–':'<meter min="0" max="100" value="'.$value.'" aria-label="Buchungsquote"></meter> '.$value.' %';}
    private static function bookingTable(array $rows):string {
        return V::table(['Name','Termine gesamt','Gebucht','Nicht gebucht','Storniert','Buchungen gesamt','Abgesagte Buchungen','Buchungsquote'],array_map(fn($r)=>[V::e($r['name']),V::e($r['slots']),V::e($r['booked']),V::e($r['unbooked']),V::e($r['cancelled']),V::e($r['bookings']),V::e($r['cancelled_bookings']),self::occupancy($r['occupancy'])],$rows));
    }
    private static function query(array $f):string{return http_build_query(['from'=>$f['from'],'until'=>$f['until'],'type_filter'=>$f['type'],'advisor_filter'=>$f['advisor'],'topic_filter'=>$f['topic'],'year'=>$f['year']],'','&',PHP_QUERY_RFC3986);}
    /** Only report filters may cross the boundary into a session dialog. */
    public static function origin(array $input):array {
        if(($input['from_report']??null)!=='1')return [];
        $origin=array_intersect_key($input,array_flip(['from_report','from','until','year','type_filter','topic_filter','advisor_filter']));
        if(in_array($input['report_list']??null,['overview','sessions','participants'],true))$origin['report_list']=$input['report_list'];
        if(!isset($origin['report_list'])&&is_string($input['via_person']??null)&&preg_match('/^[a-f0-9]{64}$/D',$input['via_person']))$origin['via_person']=$input['via_person'];
        if(!isset($origin['report_list'])&&is_string($input['via_contact']??null)&&preg_match('/^[1-9][0-9]{0,18}$/D',$input['via_contact']))$origin['via_contact']=$input['via_contact'];
        if(($input['via_overview']??null)==='1'&&!isset($origin['report_list']))$origin['via_overview']='1';
        return $origin;
    }
    public static function originSuffix(array $input):string {
        $origin=self::origin($input);
        return $origin?'&'.http_build_query($origin,'','&',PHP_QUERY_RFC3986):'';
    }
    public function occurrenceReturn(int $id,array $input):?string {
        if(!self::origin($input)||!$this->s->enabled('reports')||!$this->s->role('administrator'))return null;
        $origin=self::origin($input);
        $target=$origin['report_list']??('sessions&report_session='.$id.(isset($origin['via_person'])?'&via_person='.$origin['via_person']:''));
        $contact=$this->contactOrigin($id,$origin['via_contact']??null);
        if($contact!=='')$target.='&via_contact='.$contact;
        return '?page=reports&report_tab='.$target.(isset($origin['via_overview'])?'&via_overview=1':'').'&'.self::query($this->filters($input));
    }
    private function contactOrigin(int $id,mixed $viaContact):string {
        if(!is_string($viaContact)||!preg_match('/^[1-9][0-9]{0,18}$/D',$viaContact)||!$this->s->enabled('contacts'))return '';
        $contact=$this->s->one("SELECT c.id FROM contacts c JOIN open_session_attendees a ON a.email=c.email
            JOIN open_session_occurrences o ON o.id=a.occurrence_id JOIN open_session_plans p ON p.id=o.plan_id AND p.organization_id=c.organization_id
            WHERE c.id=? AND c.organization_id=? AND a.occurrence_id=? LIMIT 1",[$viaContact,$this->s->org,$id]);
        return $contact&&!PrivacyRetention::placeholder($this->s,(int)$contact['id'])?(string)$contact['id']:'';
    }
    private function personDetail(array $data,string $person,string $tabs,mixed $viaSession,bool $overview,mixed $viaContact,mixed $originalPerson):string {
        $this->s->requireRole('administrator');
        $x=$data['sessions']??throw new PortalDenied('Bericht nicht verfügbar.');$f=$data['filters'];
        $r=array_values(array_filter($x['participants'],fn($p)=>$p['id']===$person))[0]??throw new \InvalidArgumentException('Teilnehmer im gewählten Zeitraum nicht gefunden.');
        $q=V::e(self::query($f)).($overview?'&amp;via_overview=1':'');$back='<a class="button secondary-button" href="?page=reports&amp;report_tab='.($overview?'overview':'participants').'&amp;'.$q.'">‹ Zur Übersicht</a>';
        foreach($r['history'] as $visit)if((string)$visit['id']===$viaSession){
            $contact=$this->contactOrigin((int)$visit['id'],$viaContact);
            $returnPerson='';
            foreach($x['participants'] as $candidate){
                if($candidate['id']!==$originalPerson)continue;
                if(in_array($visit['id'],array_column($candidate['history'],'id'),true)){
                    $returnPerson='&amp;via_person='.V::e($candidate['id']);
                }
                break;
            }
            $back='<a class="button secondary-button" href="?page=reports&amp;report_tab=sessions&amp;report_session='.$visit['id'].$returnPerson.($contact!==''?'&amp;via_contact='.$contact:'').'&amp;'.$q.'">‹ Zur Sprechstunde</a>';
            break;
        }
        $csv='<a class="button secondary-button" href="?export=report_person&amp;report_person='.V::e($person).'&amp;'.$q.'">CSV exportieren</a>';
        $date=fn($v)=>$v?PortalStore::fromUtc($v)->setTimezone(new \DateTimeZone($f['zone']))->format('d.m.Y H:i'):'–';
        $this->detailTitle=$r['name'];$this->detailDescription=$r['email']??'Nicht identifizierbar';$this->detailActions=$back.$csv;
        $summary='<div class="report-detail-shell"><div class="report-detail-info"><div><small>Teilnahmen im gewählten Zeitraum</small><strong>'.V::e($r['visits']).'</strong></div><div><small>Gesamtanwesenheit</small><strong>'.V::e(OpenSessionAttendance::minutes($r['seconds'],$r['duration_lower_bound'])).' Min.</strong></div></div><p class="muted report-history-note">'.(self::attendanceSource($r['history'])==='Microsoft Teams'?'Microsoft Teams meldet die Anwesenheitszeiten.':'Dieser Verlauf enthält simulierte Teilnahmen.').' Nur Besuche mit gleicher E-Mail-Adresse werden terminübergreifend zusammengefasst. Bei Zeitlücken zeigt ≥ die nachweisbare Mindestdauer an.</p></div>';
        return $tabs.V::panel('Teilnehmerhistorie',$summary).V::panel('Besuchte Sprechstunden',V::table(['Datum','Sprechstundentyp','Berater','Beratungsthemen','Erster Beitritt','Letztes Verlassen','Anwesenheit (Min.)','Aktionen'],array_map(fn($e)=>[self::scheduledDate($e),V::e($e['type']),V::e($e['advisor']),V::e($e['topics']?:'–'),V::e($date($e['first'])),V::e($date($e['last'])),V::e(OpenSessionAttendance::minutes($e['seconds'],$e['duration_lower_bound'])),'<a class="button" href="?page=reports&amp;report_tab=sessions&amp;report_session='.$e['id'].'&amp;via_person='.V::e($person).'&amp;'.$q.'">Termin öffnen</a>'],$r['history'])));
    }
    public static function attendanceExportAvailable(array $meeting):bool {
        // A zero-person report is valid. Only suppress personal files emptied by erasure.
        return $meeting['report']&&($meeting['redacted']===0||$meeting['count']>$meeting['redacted']);
    }
    private function sessionDetail(array $data,int $id,string $tabs,mixed $viaPerson,bool $overview,mixed $viaContact):string {
        $this->s->requireRole('administrator');
        $x=$data['sessions']??throw new PortalDenied('Bericht nicht verfügbar.');$f=$data['filters'];
        $r=array_values(array_filter($x['meetings'],fn($m)=>$m['id']===$id))[0]??throw new PortalDenied('Sprechstunde im gewählten Zeitraum nicht verfügbar.');
        $q=V::e(self::query($f)).($overview?'&amp;via_overview=1':'');$back='<a class="button secondary-button" href="?page=reports&amp;report_tab='.($overview?'overview':'sessions').'&amp;'.$q.'">‹ Zur Übersicht</a>';
        $contact=$this->contactOrigin($id,$viaContact);
        $contactSuffix=$contact!==''?'&amp;via_contact='.$contact:'';
        if($contact!=='')$back='<a class="button secondary-button" href="?page=contacts&amp;contact='.$contact.'">‹ Zur Kontaktakte</a>';
        $csv=self::attendanceExportAvailable($r)?'<a class="button secondary-button" href="?export=report_attendance&amp;occurrence='.$id.'&amp;'.$q.'">CSV exportieren</a>':'';
        $date=fn($v)=>$v?PortalStore::fromUtc($v)->setTimezone(new \DateTimeZone($f['zone']))->format('d.m.Y H:i'):'–';
        $via='';
        $returnPerson='';
        // Only propagate a participant who is still visible in this meeting after retention.
        foreach($x['participants'] as $candidate){
            if($candidate['id']!==$viaPerson)continue;
            if(in_array($id,array_column($candidate['history'],'id'),true)){
                $returnPerson='&amp;original_person='.V::e($candidate['id']);
            }
            break;
        }
        $rows=[];foreach($x['participants'] as $p)foreach($p['history'] as $e)if($e['id']===$id){
            if($p['id']===$viaPerson){
                $via='&amp;via_person='.V::e($p['id']);
                $back='<a class="button secondary-button" href="?page=reports&amp;report_tab=participants&amp;report_person='.V::e($p['id']).'&amp;'.$q.'">‹ Zum Teilnehmerverlauf</a>';
            }
            $rows[]=[V::e($e['name']),V::e($e['email']??'Nicht identifizierbar'),V::e($date($e['first'])),V::e($date($e['last'])),V::e(OpenSessionAttendance::minutes($e['seconds'],$e['duration_lower_bound'])),'<a class="button" href="?page=reports&amp;report_tab=participants&amp;report_person='.V::e($p['id']).'&amp;via_session='.$id.$returnPerson.$contactSuffix.'&amp;'.$q.'">Verlauf öffnen</a>'];
        }
        $zone=new \DateTimeZone($f['zone']);$starts=PortalStore::fromUtc($r['starts_at'])->setTimezone($zone);$ends=PortalStore::fromUtc($r['ends_at'])->setTimezone($zone);
        $this->detailTitle=$r['type'];$this->detailDescription=$starts->format('d.m.Y · H:i').' – '.$ends->format($starts->format('Y-m-d')===$ends->format('Y-m-d')?'H:i':'d.m.Y H:i').' Uhr';$this->detailActions=$back.$csv;
        $open='<a class="button secondary-button" href="?page=sessions&amp;edit='.$r['plan'].'&amp;occurrence='.$id.'&amp;from_report=1'.$via.$contactSuffix.'&amp;'.$q.'">Termin öffnen</a>';
        $summary='<div class="report-detail-shell"><div class="report-detail-info report-session-metrics">';
        foreach(['Beratungsthema'=>$r['topics']?:'–','Berater / Gastgeber'=>$r['advisor'],'Landingpage'=>$r['page_name'],'Teilnehmer'=>$r['count']??'Nicht ermittelt'] as $label=>$value)$summary.='<div><small>'.V::e($label).'</small><strong>'.V::e($value).'</strong></div>';
        $summary.='<div><small>Berichtsstatus</small>'.V::badge(self::reportStatusLabel($r['report_status'])).'</div>';
        $open='<span class="report-session-status"><small>Terminstatus</small> <strong>'.V::e($r['status']).'</strong></span>'.$open;
        $note=match($r['report_status']){
            'Demodaten'=>'Simulation ohne Gastgeber',
            'Importiert'=>'Microsoft Teams ohne Gastgeber',
            'Gelöscht'=>'Anwesenheitsdaten gelöscht',
            'Nicht vorgesehen'=>'Kein Bericht vorgesehen',
            default=>'Anwesenheit noch unbekannt'
        };
        $h=$tabs.V::panel('Termin & Anwesenheitsbericht',$summary.'</div><p class="muted report-history-note">'.V::e($note).'</p></div>',$open);
        $h.=V::panel('Teilnehmer dieser Sprechstunde',($r['report']?OpenSessionAttendance::redactionNote($r['redacted']):match($r['report_status']){
            'Gelöscht'=>'<p>Der Anwesenheitsbericht wurde gelöscht. Kein automatischer Wiederimport.</p>',
            'Nicht vorgesehen'=>'<p>Für diesen Termin ist kein Teams-Anwesenheitsbericht vorgesehen.</p>',
            'Ausstehend'=>'<p>Der Anwesenheitsbericht steht noch aus.</p>',
            default=>'<p>Kein Microsoft-Anwesenheitsbericht vorhanden. Die Teilnehmerzahl ist unbekannt.</p>'
        }).V::table(['Name','E-Mail','Erster Beitritt','Letztes Verlassen','Anwesenheit (Min.)','Aktionen'],$rows));
        $groups=array_values(array_filter($x['registration_people'],fn($g)=>$g['id']===$id));
        if($groups)$h.=V::panel('Gruppenanmeldungen (getrennt vom Teams-Bericht)',V::table(['Name','E-Mail','Anmeldestatus','Anwesenheit'],array_map(fn($g)=>[V::e($g['name']),V::e($g['email']),V::e($g['status']),V::e(match($g['attendance']){'present'=>'Teilgenommen','absent'=>'Nicht erschienen',default=>'Nicht erfasst'})],$groups)));
        return $h;
    }
    public function render(array $input=[]):string {
        $d=$this->data($input);$s=$this->s;$f=$d['filters'];
        $tab=$input['report_tab']??'overview';$tabs=['overview'=>'Übersicht','sessions'=>'Sprechstunden','participants'=>'Teilnehmer'];if(!$s->role('administrator'))unset($tabs['participants']);if(!is_string($tab)||!isset($tabs[$tab]))throw new \InvalidArgumentException('Auswertung nicht verfügbar.');
        $h='<nav class="report-tabs" aria-label="Auswertungen">';foreach($tabs as $k=>$label)$h.='<a href="?page=reports&amp;report_tab='.$k.'&amp;'.V::e(self::query($f)).'"'.($tab===$k?' aria-current="page"':'').'>'.V::e($label).'</a>';$h.='</nav>';
        if(isset($input['report_person'],$input['report_session']))throw new \InvalidArgumentException('Nur eine Detailansicht auswählen.');
        if(isset($input['report_person'])){
            if(!is_string($input['report_person'])||$tab!=='participants')throw new \InvalidArgumentException('Ungültiger Teilnehmer.');
            return $this->personDetail($d,$input['report_person'],$h,$input['via_session']??null,($input['via_overview']??null)==='1',$input['via_contact']??null,$input['original_person']??null);
        }
        if(isset($input['report_session'])){
            if(!is_string($input['report_session'])||$tab!=='sessions')throw new \InvalidArgumentException('Ungültiger Termin.');
            return $this->sessionDetail($d,PortalStore::positive($input['report_session']),$h,$input['via_person']??null,($input['via_overview']??null)==='1',$input['via_contact']??null);
        }
        $this->detailTitle='Auswertungen';$this->detailDescription='Sprechstunden, Teilnahme und Themen im Zeitverlauf.';
        $exportKind=$tab==='participants'&&$d['sessions']!==null?'participants':($d['sessions']!==null?'sessions':($tab==='overview'&&$d['appointments']!==null?'appointments':($tab==='overview'&&$d['questions']!==null?'questions':null)));
        if($exportKind!==null)$this->detailActions='<a class="button secondary-button" href="?export=report_'.$exportKind.'&amp;'.V::e(self::query($f)).'">CSV exportieren</a>';
        $years=['all'=>'Alle Jahre'];for($y=2100;$y>=2000;$y--)$years[$y]=(string)$y;
        $topics=V::options($s->rows('SELECT id,name FROM consultation_topics WHERE organization_id=? ORDER BY name',[$s->org]));
        $h.=V::panel('Auswertungszeitraum','<form method="get" class="form report-filter"><input type="hidden" name="page" value="reports"><input type="hidden" name="report_tab" value="'.V::e($tab).'">'.V::select('year','Jahr',$years,$f['year']).V::select('type_filter','Sprechstundentyp',[0=>'Alle Typen']+V::options(ConsultationTypes::list($s->db,$s->org)),$f['type']).V::select('topic_filter','Beratungsthema',[0=>'Alle Themen']+$topics,$f['topic']).V::select('advisor_filter','Berater',[0=>'Alle Berater']+V::options($this->advisors()),$f['advisor']).V::field('from','Von',$f['year']==='all'&&$f['from']==='2000-01-01'?'':$f['from'],'date',false).V::field('until','Bis',$f['year']==='all'&&$f['until']==='2100-12-31'?'':$f['until'],'date',false).'<div class="report-filter-actions"><button>Filtern</button><a class="button cancel" href="?page=reports&amp;report_tab='.$tab.'">Zurücksetzen</a></div></form>');
        $scope='Lokale Zeitzone: '.V::e($f['zone']).' · Termine nach Beginn, Fragen nach Eingang; aktueller Status und Zuordnung.';
        $basis='<p class="muted">'.$scope.'</p>';
        $archivePanel='';$supplemental='';
        if($d['sessions']!==null){
            $tot=$d['sessions']['total'];
            $basis='<p class="muted">'.(in_array('Demodaten',array_column($d['sessions']['meetings'],'report_status'),true)?'Die Auswertung enthält simulierte Teilnahmen.':'Microsoft Teams').' · Ohne Organisator · '.V::e($f['zone']).'. Abgelaufen ist nicht gleich durchgeführt. Maßgeblich ist der Anwesenheitsbericht.</p>'
                .'<div>'.V::e($tot['reports']).' von '.V::e($tot['past']).' abgelaufenen Terminen mit Anwesenheitsbericht · Nicht eindeutig zugeordnete Teilnahmen: '.V::e($tot['unknown']).'. <details class="report-method"><summary>Wie werden Teilnahmen gezählt?</summary><p>Importierte Microsoft-Teams-Berichte ohne Organisator. Es erfolgt eine terminübergreifende Personenzuordnung nur über gemeldete E-Mail-Adressen. ≥ zeigt die Mindestdauer bei unvollständigen Intervallen an.</p><p>'. $scope .'</p></details></div>';
        }
        if(!empty($d['sessions']['total']['deleted']))$basis.='<p class="muted">Bewusst gelöschte Anwesenheitsberichte: '.V::e($d['sessions']['total']['deleted']).'. Kein automatischer Wiederimport.</p>';
        if(!empty($d['sessions']['total']['redacted']))$basis.=OpenSessionAttendance::redactionNote($d['sessions']['total']['redacted']);
        $h.=V::panel('Datenbasis','<div class="report-data-basis">'.$basis.'</div>');
        if($d['sessions']!==null){
            $x=$d['sessions'];$t=$x['total'];
            if($tab==='overview'&&$s->role('administrator')){
                $archive=(new OpenSessionAttendance($s))->status();
                $last=$archive['last'];$fresh=$last!==''&&strtotime($last.' UTC')>=time()-1800;
                $state=!$archive['enabled']?'Deaktiviert':(!$archive['available']?'Pausiert – Modul fehlt':(!$fresh?'Cron fehlt oder seit 30 Minuten nicht gelaufen':($archive['result']==='unmapped'?'Keine zugeordneten Gastgeber mit Entra-Objekt-ID':($archive['result']==='pending'?'Berichte stehen noch aus':'Cron aktiv'))));
                $button=$archive['enabled']?V::form('attendance_archive_disable','','Archivierung deaktivieren',[],true,'Automatischen Abruf stoppen? Bereits gespeicherte Berichte bleiben erhalten.'):($archive['available']?V::form('attendance_archive_enable','','Archivierung aktivieren',[],false):'');
                $archivePanel=V::panel('Automatische Teams-Archivierung','<p>'.V::e($state).' · Ausstehend: '.V::e($archive['waiting']).' (davon Wiederholungsversuche: '.V::e($archive['retry']).')</p>'.($archive['unmapped']?'<p class="notice">Für '.((int)$archive['unmapped']===1?'einen ausstehenden Bericht':V::e($archive['unmapped']).' ausstehende Berichte').' fehlt die ursprüngliche Microsoft-365-Zuordnung. Bitte Organisator-Postfach und App im Beraterprofil prüfen.</p>':'').'<p class="muted">Letzter Lauf: '.V::e($last!==''?$last.' UTC':'–').'. Ab 30 Minuten nach Terminende; lokale Berichte bleiben erhalten. Aktivierung erst nach Freigabe des Graph-Zugriffs und der Teilnehmerdatenverarbeitung.</p>',$button);
            }
            if($tab==='overview'){
            $h.='<div class="grid report-kpis">'.self::sessionMetric('Abgelaufene Sprechstunden',$t['past']).self::sessionMetric('Beratungsthemen',$t['topics']).self::sessionMetric('Teilnahmen',$t['participations']).self::sessionMetric('Identifizierte Teilnehmer',$t['identified']).self::sessionMetric('Wiederkehrende Teilnehmer',$t['repeat']).self::sessionMetric('Fehlende Berichte',$t['missing']).'</div>';
            $supplemental=V::panel('Berichtsabdeckung','<div class="report-detail-info"><div><small>Mit Anwesenheitsbericht</small><strong>'.V::e($t['reports']).'</strong></div><div><small>Kein Bericht vorgesehen</small><strong>'.V::e($t['not_applicable']).'</strong></div><div><small>Nicht identifizierte Teilnahmen</small><strong>'.V::e($t['unknown']).'</strong></div></div>');
            $months=$x['groups']['month'];$max=max([1,...array_values(array_column($months,'participations'))]);$bars='';
            $monthNames=[1=>'Januar','Februar','März','April','Mai','Juni','Juli','August','September','Oktober','November','Dezember'];
            foreach($months as $m){
                $key=$m['name'];$name=preg_match('/^(\\d{4})-(0[1-9]|1[0-2])$/D',$key,$parts)?$monthNames[(int)$parts[2]].' '.$parts[1]:$key;
                $bars.='<div class="report-month-bar"><span>'.V::e($name).'</span><meter min="0" max="'.$max.'" value="'.$m['participations'].'" aria-label="'.V::e($name.' Teilnahmen').'"></meter><strong>'.V::e($m['participations']).'</strong><span>'.V::e($m['sessions']).((int)$m['sessions']===1?' Termin':' Termine').'</span></div>';
            }
            $h.=V::panel('Teilnahmen nach Monat',$bars!==''?'<div class="report-bars">'.$bars.'</div>':'<p>Keine abgelaufenen Sprechstunden im gewählten Zeitraum.</p>');
            foreach(['type'=>'Auswertung nach Sprechstundentyp','topic'=>'Auswertung nach Beratungsthema','advisor'=>'Auswertung nach Berater'] as $group=>$label)$h.=V::panel($label,($group==='topic'?'<p class="muted">Bei mehreren Themen je Termin kann die Summe höher ausfallen.</p>':'').V::table(['Name','Abgelaufen','Mit Bericht','Bericht fehlt','Teilnahmen','Identifizierte Teilnehmer'],array_map(fn($r)=>array_map([V::class,'e'],array_values($r)),array_values($x['groups'][$group]))));
            }
            if($tab!=='participants')$h.=V::panel('Sprechstunden', V::table(['Datum','Sprechstundentyp','Berater','Beratungsthemen','Status','Teilnahmen','Berichtsstatus','Aktionen'],array_map(fn($r)=>[self::scheduledDate($r),V::e($r['type']),V::e($r['advisor']),V::e($r['topics']?:'–'),V::badge($r['status']),V::e($r['count']??'–'),V::badge(self::reportStatusLabel($r['report_status'])),$s->role('administrator')?'<a class="button" href="?page=reports&amp;report_tab=sessions&amp;report_session='.$r['id'].($tab==='overview'?'&amp;via_overview=1':'').'&amp;'.V::e(self::query($f)).'">Öffnen</a>':'–'],$x['meetings'])));
            $groupOrigin='&amp;from_report=1&amp;report_list='.$tab.'&amp;'.V::e(self::query($f));
            if($x['registration_meetings']&&$tab!=='participants'){
                $g=$x['registration_totals'];$percent=fn($v)=>$v===null?'–':$v.' %';
                $summary='<div class="report-detail-info">';
                foreach(['Bestätigte Anmeldungen (abgelaufen)'=>$g['past_confirmed'],'Teilgenommen'=>$g['present'],'Nicht erschienen'=>$g['absent'],'Erfassungsgrad'=>$percent($g['attendance_coverage']),'Nichterscheinensquote (erfasst)'=>$percent($g['no_show_rate'])] as $label=>$value)$summary.='<div><small>'.V::e($label).'</small><strong>'.V::e($value).'</strong></div>';
                $h.=V::panel('Gruppenanmeldungen und manuelle Anwesenheit','<p class="muted">Anmeldungen und manuell erfasste Anwesenheiten sind von Microsoft-Berichten getrennt. Die Nichterscheinensquote bezieht sich nur auf erfasste Anwesenheiten abgeschlossener Gruppen. Nicht erfasst ist nicht gleich nicht erschienen.</p>'.$summary.'</div>'.V::table(['Datum','Sprechstundentyp','Plätze','Bestätigt','Warteliste','Ausstehend','Abgesagt','Teilgenommen','Nicht erschienen','Nicht erfasst','Aktionen'],array_map(fn($r)=>[self::scheduledDate($r),V::e($r['type']),V::e($r['capacity']),V::e($r['confirmed']),V::e($r['waiting']),V::e($r['pending']),V::e($r['cancelled']+$r['event_cancelled']),V::e($r['present']),V::e($r['absent']),V::e($r['unknown']),$s->role('administrator')?'<a class="button" href="?page=sessions&amp;edit='.$r['plan'].'&amp;occurrence='.$r['id'].$groupOrigin.'">Öffnen</a>':'–'],$x['registration_meetings'])));
            }
            if($s->role('administrator')&&$tab==='participants'&&$x['registration_people']){
                $h.=V::panel('Gruppenteilnehmer',V::table(['Datum','Sprechstundentyp','Name','E-Mail','Anmeldestatus','Anwesenheit','Aktionen'],array_map(fn($r)=>[self::scheduledDate($r),V::e($r['type']),V::e($r['name']),V::e($r['email']),V::e($r['status']),V::e(match($r['attendance']){'present'=>'Teilgenommen','absent'=>'Nicht erschienen',default=>'Nicht erfasst'}),'<a class="button" href="?page=sessions&amp;edit='.$r['plan'].'&amp;occurrence='.$r['id'].$groupOrigin.'">Termin öffnen</a>'.($r['contact']&&$s->enabled('contacts')?'<a class="button" href="?page=contacts&amp;contact='.$r['contact'].'">Kontaktakte</a>':'')],$x['registration_people'])),'<a class="button" href="?export=report_groups&amp;'.V::e(self::query($f)).'">CSV exportieren</a>');
            }
            if($s->role('administrator')&&$tab!=='sessions'){
                $h.=V::panel('Teilnehmer',V::table(['Name','E-Mail','Teilnahmen','Gesamtdauer (Min.)','Zuordnung','Aktionen'],array_map(fn($r)=>[V::e($r['name']),V::e($r['email']??'Nicht identifizierbar'),V::e($r['visits']),V::e(OpenSessionAttendance::minutes($r['seconds'],$r['duration_lower_bound'])),V::badge($r['email']?'Identifiziert':'Nicht zuordenbar'),'<a class="button" href="?page=reports&amp;report_tab=participants&amp;report_person='.$r['id'].($tab==='overview'?'&amp;via_overview=1':'').'&amp;'.V::e(self::query($f)).'">Verlauf öffnen</a>'],$x['participants'])),$tab==='participants'?'':'<a class="button" href="?export=report_participants&amp;'.V::e(self::query($f)).'">CSV exportieren</a>');

            }
        }
        $h.=$supplemental.$archivePanel;
        if($tab!=='overview')return $h;
        if($d['appointments']!==null){
            $a=$d['appointments'];$t=$a['total'];
            $h.='<div class="grid">'.self::metric('Termine gesamt',$t['slots']).self::metric('Gebucht',$t['booked']).self::metric('Abgesagte Buchungen',$t['cancelled_bookings']).self::metric('Buchungsquote',$t['occupancy']===null?'–':$t['occupancy'].' %').'</div>';
            $h.=V::panel('Nach Sprechstundentyp',self::bookingTable($a['types'])).V::panel('Nach Berater',self::bookingTable($a['advisors'])).V::panel('Nach Beratungsthema',self::bookingTable($a['topics']).'<p><a class="button" href="?export=report_appointments&amp;'.V::e(self::query($f)).'">Terminbericht als CSV</a></p>');
        }
        if($d['questions']!==null){
            $q=$d['questions'];$t=$q['total'];
            $h.='<div class="grid">'.self::metric('Fragen gesamt',$t['questions']).self::metric('Offene Fragen',$t['open_count']).self::metric('In Bearbeitung',$t['in_progress']).self::metric('Abgeschlossen',$t['closed_count']).'</div>';
            $h.=V::panel('Fragen nach Beratungsthema',V::table(['Typ','Thema','Eingänge','Offen','In Bearbeitung','Abgeschlossen','Nicht zugewiesen'],array_map(fn($r)=>array_map([V::class,'e'],array_values($r)),$q['topics'])).'<p><a class="button" href="?export=report_questions&amp;'.V::e(self::query($f)).'">Fragenbericht als CSV</a></p>');
        }
        if($d['questions']===null&&$d['appointments']===null&&$d['sessions']===null)$h.=V::panel('Keine aktiven Vorgangsmodule','<p>Aktivieren Sie Termine oder Fragen, um diese Auswertungen zu nutzen.</p>');
        return $h;
    }
    public static function csvCell(mixed $v):string {
        $s=(string)$v;return preg_match('/^[\s]*[=+@-]|^[\t\r\n]/u',$s)?"'".$s:$s;
    }
    public function csv(string $kind,array $input):string {
        $d=$this->data($input);$f=$d['filters'];
        $personal=in_array($kind,['participants','person','attendance','groups'],true);
        if($personal){$this->s->requireRole('administrator');if($d['sessions']===null)throw new PortalDenied('Bericht nicht verfügbar.');}
        elseif(!in_array($kind,['appointments','questions','sessions'],true)||$d[$kind]===null)throw new PortalDenied('Bericht nicht verfügbar.');
        $stream=fopen('php://temp','w+');fwrite($stream,"\xEF\xBB\xBF");
        $write=static fn(array $r)=>fputcsv($stream,array_map([self::class,'csvCell'],$r),';','"','');
        if($kind==='groups'){
            $write(['Datum','Sprechstundentyp','Teilnehmer','E-Mail','Anmeldestatus','Anwesenheit','Quelle','Termin-ID','Beginn (UTC)','Ende (UTC)']);
            foreach($d['sessions']['registration_people'] as $r)$write([$r['date'],$r['type'],$r['name'],$r['email'],$r['status'],match($r['attendance']){'present'=>'Teilgenommen','absent'=>'Nicht erschienen',default=>'Nicht erfasst'},'Manuelle Erfassung',$r['id'],$r['starts_at'],$r['ends_at']]);
        }elseif($kind==='participants'){
            $write(['Teilnehmer','E-Mail','Teilnahmen','Sekunden','Dauerstatus','Zuordnung','Quelle']);
            foreach($d['sessions']['participants'] as $r)$write([$r['name'],$r['email']??'',$r['visits'],$r['seconds'],$r['duration_lower_bound']?'Mindestens':'Gemeldet',$r['email']?'Identifiziert':'Nicht zuordenbar',self::attendanceSource($r['history'])]);
        }elseif($kind==='person'){
            $person=$input['report_person']??'';if(!is_string($person))throw new \InvalidArgumentException('Ungültiger Teilnehmer.');
            $matches=array_values(array_filter($d['sessions']['participants'],fn($r)=>$r['id']===$person));
            if(!$matches)throw new \InvalidArgumentException('Teilnehmer im gewählten Zeitraum nicht gefunden.');
            $r=$matches[0];$write(['Datum','Sprechstundentyp','Berater','Beratungsthemen','Teilnehmer','E-Mail','Erster Beitritt (UTC)','Letztes Verlassen (UTC)','Sekunden','Dauerstatus','Quelle','Termin-ID','Beginn (UTC)','Ende (UTC)']);
            foreach($r['history'] as $e)$write([$e['date'],$e['type'],$e['advisor'],$e['topics'],$e['name'],$e['email']??'',$e['first']??'',$e['last']??'',$e['seconds'],$e['duration_lower_bound']?'Mindestens':'Gemeldet',self::attendanceSource([$e]),$e['id'],$e['starts_at'],$e['ends_at']]);
        }elseif($kind==='attendance'){
            $raw=$input['occurrence']??'';if(!is_string($raw))throw new \InvalidArgumentException('Ungültiger Termin.');$id=PortalStore::positive($raw);
            $matches=array_values(array_filter($d['sessions']['meetings'],fn($r)=>$r['id']===$id&&self::attendanceExportAvailable($r)));
            if(!$matches)throw new PortalDenied('Anwesenheitsbericht nicht verfügbar.');
            $meeting=$matches[0];$write(['Datum','Sprechstundentyp','Teilnehmer','E-Mail','Erster Beitritt (UTC)','Letztes Verlassen (UTC)','Sekunden','Dauerstatus','Quelle','Termin-ID','Beginn (UTC)','Ende (UTC)']);
            foreach($d['sessions']['participants'] as $r)foreach($r['history'] as $e)if($e['id']===$id)$write([$meeting['date'],$meeting['type'],$e['name'],$e['email']??'',$e['first']??'',$e['last']??'',$e['seconds'],$e['duration_lower_bound']?'Mindestens':'Gemeldet',self::attendanceSource([$e]),$meeting['id'],$meeting['starts_at'],$meeting['ends_at']]);
        }elseif($kind==='sessions'){
            $write(['Datum','Sprechstundentyp','Berater','Themen','Status','Teilnahmen','Berichtsstatus','Termin-ID','Beginn (UTC)','Ende (UTC)']);
            foreach($d['sessions']['meetings'] as $r)$write([$r['date'],$r['type'],$r['advisor'],$r['topics'],$r['status'],$r['count']??'',self::reportStatusLabel($r['report_status']),$r['id'],$r['starts_at'],$r['ends_at']]);
        }elseif($kind==='appointments'){
            $write(['Von','Bis','Zeitzone','Typ/Auswertung','Name','Termine gesamt','Gebucht','Nicht gebucht','Storniert','Buchungen gesamt','Abgesagte Buchungen','Buchungsquote (%)']);
            $a=$d['appointments'];
            foreach(['types'=>'Sprechstundentyp','advisors'=>'Berater','topics'=>'Beratungsthema'] as $key=>$label)foreach($a[$key] as $r)$write([$f['from'],$f['until'],$f['zone'],$label,...array_values($r)]);
        }else{
            $write(['Von','Bis','Zeitzone','Typ','Thema','Eingänge','Offen','In Bearbeitung','Abgeschlossen','Nicht zugewiesen']);
            foreach($d['questions']['topics'] as $r)$write([$f['from'],$f['until'],$f['zone'],...array_values($r)]);
        }
        if($personal)$this->s->audit('reports.exported','organization',$this->s->org);
        rewind($stream);$body=stream_get_contents($stream);fclose($stream);return $body;
    }
}
