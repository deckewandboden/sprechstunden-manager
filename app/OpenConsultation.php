<?php
declare(strict_types=1);
namespace SprechstundenManager;
require_once __DIR__.'/PersonalConnections.php';
/** Editorial schedule for a public, unbooked event. No external writes or attendee registration.
 * Stored independently of landingpages; the Teams URL is emitted only in the participation window. */
final class OpenConsultation {
    public static function host(PortalStore $s,int $id,bool $published=true):?array {
        return $s->one("SELECT u.id, p.public_name,p.public_email,p.public_phone,p.bio,p.published,p.public_company,p.public_website,p.public_contact_visible FROM users u LEFT JOIN advisor_profiles p ON p.user_id=u.id WHERE u.organization_id=? AND u.id=? AND u.active=1 AND EXISTS(SELECT 1 FROM user_roles ur JOIN roles r ON r.id=ur.role_id WHERE ur.user_id=u.id AND r.code IN ('administrator','advisor'))".($published?' AND p.published=1':''),[$s->org,$id]);
    }
    public static function hosts(PortalStore $s):array {
        $rows=$s->rows("SELECT u.id, COALESCE(p.public_name,u.email) name FROM users u LEFT JOIN advisor_profiles p ON p.user_id=u.id WHERE u.organization_id=? AND u.active=1 AND EXISTS(SELECT 1 FROM user_roles ur JOIN roles r ON r.id=ur.role_id WHERE ur.user_id=u.id AND r.code IN ('administrator','advisor')) ORDER BY name",[$s->org]);
        return PortalView::options($rows);
    }
    public static function date(string $value):string {
        if(!preg_match('/^\d{4}-\d{2}-\d{2}$/D',$value))throw new \InvalidArgumentException('Ungültiges Sprechstundendatum.');
        $d=\DateTimeImmutable::createFromFormat('!Y-m-d',$value,new \DateTimeZone('UTC'));
        if(!$d||$d->format('Y-m-d')!==$value||(int)$d->format('Y')<2000||(int)$d->format('Y')>2100)throw new \InvalidArgumentException('Ungültiges Sprechstundendatum.');
        return $value;
    }
    public static function url(string $url):string {
        if($url==='')return '';
        $url=PortalStore::legalUrl($url);$host=strtolower((string)parse_url($url,PHP_URL_HOST));
        if(!in_array($host,['teams.microsoft.com','teams.live.com','teams.cloud.microsoft'],true)||parse_url($url,PHP_URL_PORT)!==null||!str_starts_with((string)parse_url($url,PHP_URL_PATH),'/'))throw new \InvalidArgumentException('Bitte einen gültigen Microsoft-Teams-Besprechungslink eingeben.');
        return $url;
    }
    /** Calendar dates, preserving the original day of month (clamped for short months). */
    public static function seriesDates(string $first,string $last,string $repeat):array {
        $first=self::date($first);$last=self::date($last);
        $a=new \DateTimeImmutable($first,new \DateTimeZone('UTC'));$b=new \DateTimeImmutable($last,new \DateTimeZone('UTC'));
        if($b<$a||$a->diff($b)->days>730||!in_array($repeat,['once','weekly','biweekly','monthly'],true)||($repeat==='once'&&$first!==$last))throw new \InvalidArgumentException('Einzeltermin: gleiches Datum; Terminserie: maximal 730 Tage.');
        $dates=[];$day=(int)$a->format('j');
        for($d=$a;$d<=$b;){
            $dates[]=$d->format('Y-m-d');if($repeat==='once')break;
            if($repeat==='monthly'){$m=$d->modify('first day of next month');$d=$m->setDate((int)$m->format('Y'),(int)$m->format('n'),min($day,(int)$m->format('t')));}
            else $d=$d->modify($repeat==='weekly'?'+7 days':'+14 days');
        }
        return $dates;
    }
    public static function validated(PortalStore $s,array $f):?array {
        if(($f['enabled']??'')!=='1')return null;
        $host=PortalStore::positive($f['host']??'');if(!self::host($s,$host,false))throw new \InvalidArgumentException('Gastgeber nicht verfügbar.');
        foreach(['first','last','start','end','repeat','format','place','link','exceptions'] as $k)if(!is_string($f[$k]??null))throw new \InvalidArgumentException('Ungültige Sprechstundenangabe.');
        $first=self::date($f['first']);$last=self::date($f['last']);$start=$f['start'];$end=$f['end'];
        $dates=self::seriesDates($first,$last,$f['repeat']);
        foreach([$start,$end] as $t)if(!preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d$/D',$t))throw new \InvalidArgumentException('Ungültige Uhrzeit.');
        if($start>=$end)throw new \InvalidArgumentException('Ende muss nach Beginn liegen.');
        $format=$f['format'];if(!in_array($format,['online','onsite','hybrid'],true))throw new \InvalidArgumentException('Ungültiges Format.');
        // Inactive fields must not leak a stale venue or join URL into the plan.
        $place=$format==='online'?'':PortalStore::text($f['place'],300,true);$link=$format==='onsite'?'':PersonalConnections::join(trim($f['link']));
        $mode=$f['meeting_mode']??'manual';if($mode==='')$mode='manual';
        if(is_string($mode)&&str_starts_with($mode,'room:')){
            if($format==='onsite')throw new \InvalidArgumentException('Bitte einen Online- oder Hybridtermin wählen.');
            $link=(new PersonalConnections($s))->resolve($host,$mode);$mode='existing';
        }
        // Existing URLs keep the historical storage format for workers and exports.
        if($mode==='existing'){
            if($format==='onsite'||$link==='')throw new \InvalidArgumentException('Bitte einen vorhandenen Meeting-Link eingeben.');
            $mode='manual';
        }
        if(!in_array($mode,['manual','graph'],true))throw new \InvalidArgumentException('Ungültige Microsoft-Verbindungsart.');
        if($mode==='graph'){if(!$s->enabled('integrations')||!$s->graph||$s->graph->configurationError()||!$s->graph->mapped($host))throw new \InvalidArgumentException('Zuerst Microsoft Graph für diesen Berater einrichten.');if($link!=='')throw new \InvalidArgumentException('Automatische Anlage oder eigener Teams-Link: bitte nur eine Option wählen.');}
        if(strlen($f['exceptions'])>2048)throw new \InvalidArgumentException('Zu viele Ausnahmen.');
        $exceptions=[];foreach(preg_split('/[\s,;]+/',trim($f['exceptions']),-1,PREG_SPLIT_NO_EMPTY) as $x){$x=self::date($x);if(!in_array($x,$dates,true))throw new \InvalidArgumentException('Ausnahme außerhalb der Serie.');$exceptions[]=$x;}
        $exceptions=array_values(array_unique($exceptions));if(count($exceptions)>=count($dates))throw new \InvalidArgumentException('Mindestens einen Termin auswählen.');
        $zone=$s->organization()['timezone'];foreach($dates as $date){
            if(in_array($date,$exceptions,true))continue;
            $a=CalendarRules::local($date,$start,$zone);$b=CalendarRules::local($date,$end,$zone);if($a>=$b)throw new \InvalidArgumentException('Ungültiges Zeitfenster.');
        }
        $raw=$f['capacity']??'0';if($raw==='')$raw='0';$capacity=filter_var($raw,FILTER_VALIDATE_INT,['options'=>['min_range'=>0,'max_range'=>500]]);if($capacity===false)throw new \InvalidArgumentException('Teilnehmerlimit: 0 (offen) oder 1–500 Plätze.');
        if($capacity>0&&!$s->enabled('contacts'))throw new \InvalidArgumentException('Für Gruppenanmeldungen muss das Modul Kontakte aktiv sein.');
        return compact('host','first','last','start','end','format','place','link','exceptions')+['repeat'=>$f['repeat'],'meeting_mode'=>$mode]+($capacity?['capacity'=>$capacity]:[]);
    }
    /** Raw reservations are independent of publication and current host availability.
     * Date comparisons are local; overlap comparisons use absolute instants. */
    public static function occurrences(array $cfg,string $zone):array {
        $items=[];
        foreach(self::seriesDates($cfg['first'],$cfg['last'],$cfg['repeat']??'weekly') as $date){
            if(in_array($date,$cfg['exceptions']??[],true))continue;
            $items[]=[CalendarRules::local($date,$cfg['start'],$zone),CalendarRules::local($date,$cfg['end'],$zone)];
            if(($cfg['repeat']??'weekly')==='once')break;
        }
        return $items;
    }
    public static function reserved(PortalStore $s,?int $advisor,\DateTimeImmutable $start,\DateTimeImmutable $end,int $excludePlan=0,int $legacyPage=0,int $excludeOccurrence=0):bool {
        $sql="SELECT o.id FROM open_session_occurrences o JOIN open_session_plans p ON p.id=o.plan_id WHERE p.organization_id=? AND p.status<>'cancelled' AND o.cancelled=0 AND o.starts_at<? AND o.ends_at>? AND p.id<>? AND o.id<>?";
        $args=[$s->org,PortalStore::utc($end),PortalStore::utc($start),$excludePlan,$excludeOccurrence];
        if($advisor!==null){$sql.=' AND p.advisor_id=?';$args[]=$advisor;}
        if($legacyPage){$sql.=' AND NOT (p.page_id=? AND p.legacy_kind IS NOT NULL)';$args[]=$legacyPage;}
        return (bool)$s->one($sql.' LIMIT 1',$args);
    }
    /** The same local reservation rules apply to migrated and newly planned records. */
    public static function localConflict(PortalStore $s,int $advisor,\DateTimeImmutable $a,\DateTimeImmutable $b,int $excludePlan=0,int $legacyPage=0,int $excludeOccurrence=0,int $excludeSlot=0):?string{
        if(self::reserved($s,$advisor,$a,$b,$excludePlan,$legacyPage,$excludeOccurrence))return 'Berater bereits für eine andere Sprechstunde eingeplant';
        if($s->blockConflict($advisor,$a,$b))return 'Sprechstunde kollidiert mit einer Sperrzeit';
        if((new BookingPolicy($s))->slotOverlap($advisor,$a,$b,$excludeSlot))return 'Berater hat bereits ein reserviertes Beratungszeitfenster';
        return null;
    }
    /** Nonmutating readiness check for an existing occurrence, including imported records.
     * Legacy published/draft alternatives for the same landingpage are not independent bookings.
     * No Graph network request, rescheduling, cancellation or historical mutation is performed here. */
    public static function occurrenceConflict(PortalStore $s,array $r):?string{
        if(!empty($r['cancelled'])||$r['status']==='cancelled')return null;
        $a=PortalStore::fromUtc($r['starts_at']);$b=PortalStore::fromUtc($r['ends_at']);
        if($b->getTimestamp()<=time())return null;
        if($a>=$b)return 'Ungültiges Zeitfenster';
        $advisor=(int)$r['advisor_id'];$oid=(int)$r['occurrence_id'];$page=(int)$r['page_id'];
        $legacyPage=!empty($r['legacy_kind'])?$page:0;
        $reason=self::localConflict($s,$advisor,$a,$b,0,$legacyPage,$oid);
        if($reason!==null)return $reason;
        $sql="SELECT o.id FROM open_session_occurrences o JOIN open_session_plans p ON p.id=o.plan_id WHERE p.organization_id=? AND p.page_id=? AND p.status<>'cancelled' AND o.cancelled=0 AND o.id<>? AND o.starts_at<? AND o.ends_at>?";
        if($legacyPage)$sql.=' AND p.legacy_kind IS NULL';
        if($s->one($sql.' LIMIT 1',[$s->org,$page,$oid,PortalStore::utc($b),PortalStore::utc($a)]))return 'Landingpage ist bereits für eine andere Sprechstunde eingeplant';
        if($s->enabled('calendar')&&$s->hasWorkingHours($advisor)&&!$s->withinWorkingHours($advisor,$a,$b))return 'Sprechstunde liegt außerhalb der Arbeitszeiten';
        return null;
    }
    /** Called under PortalStore's organization lock before save/publish/restore.
     * No partial series write; cancelled slots do not reserve time. */
    public static function assertUnoccupied(PortalStore $s,array $cfg,int $planId,int $legacyPage=0,int $excludeOccurrence=0):void {
        if(!$s->db->inTransaction())throw new \LogicException('Organisationstransaktion erforderlich.');
        $zone=$s->organization()['timezone'];$advisor=(int)$cfg['host'];$now=new \DateTimeImmutable('now',new \DateTimeZone('UTC'));
        foreach(self::occurrences($cfg,$zone) as [$a,$b]){
            if($b<=$now)continue;
            $reason=self::localConflict($s,$advisor,$a,$b,$planId,$legacyPage,$excludeOccurrence);
            if($reason!==null)throw new \InvalidArgumentException($reason.': '.$a->format('d.m.Y H:i'));
        }
    }
    /** Returns the next non-excluded event, including an event already in progress. */
    public static function next(array $cfg,string $zone,?\DateTimeImmutable $now=null):?array {
        $now=$now??new \DateTimeImmutable('now',new \DateTimeZone('UTC'));
        foreach(self::seriesDates($cfg['first'],$cfg['last'],$cfg['repeat']??'weekly') as $date){
            if(in_array($date,$cfg['exceptions'],true))continue;
            try{$a=CalendarRules::local($date,$cfg['start'],$zone);$b=CalendarRules::local($date,$cfg['end'],$zone);}catch(\InvalidArgumentException){continue;}
            if($b<=$now)continue;
            return ['start'=>$a,'end'=>$b,'join'=>$a<=$now&&$now<$b&&$cfg['format']!=='onsite'&&$cfg['link']!==''];
        }
        return null;
    }
    public static function fields(PortalStore $s,array $d,bool $planning=false):string {
        $o=$d['open']??[];$v=static fn($k,$default='')=>(string)($o[$k]??$default);$opts=self::hosts($s);
        return '<fieldset id="open-session-fields" class="form-wide open-session-fields"><legend>Offene Sprechstunde · ohne Terminbuchung</legend><input type="hidden" name="open_enabled" value="1"><p class="muted">Die Teilnahme ist ohne Anmeldung möglich. Teams-Link manuell hinterlegen; er erscheint öffentlich nur während des Termins. Bei Vor-Ort-Terminen den Veranstaltungsort angeben. Die Serie ist unabhängig von Einzelterminbuchungen.</p><div class="theme-field-grid">'.PortalView::select('open_host','Gastgeber',$opts,$v('host',(string)$s->actor())).PortalView::select('open_repeat','Wiederholung',['weekly'=>'Wöchentlich','once'=>'Einmalig'],$v('repeat','once')).PortalView::field('open_first','Erster Termin',$v('first'),'date').PortalView::field('open_last','Letzter Termin (einschließlich)',$v('last'),'date').PortalView::field('open_start','Beginn',$v('start','11:00'),'time').PortalView::field('open_end','Ende',$v('end','12:00'),'time').PortalView::select('open_format','Format',['online'=>'Online','onsite'=>'Vor Ort','hybrid'=>'Hybrid'],$v('format','online')).PortalView::field('open_place','Veranstaltungsort',$v('place'),'text',false).'</div>'.PortalView::field('open_link','Teams-Besprechungslink (optional)',$v('link'),'url',false).'<label>Ausfalltage (JJJJ-MM-TT, ein Datum pro Zeile)<textarea name="open_exceptions" rows="3">'.PortalView::e(implode("\n",$o['exceptions']??[])).'</textarea></label></fieldset>';
    }
    public static function event(PortalStore $s,array $d,bool $preview=false):?array {
        $o=$d['open']??null;
        if($preview&&isset($o['preview_state']))return ['start'=>CalendarRules::local($o['first'],$o['start'],$s->organization()['timezone']),'end'=>CalendarRules::local($o['last'],$o['end'],$s->organization()['timezone']),'join'=>false];
        return $o&&self::host($s,(int)$o['host'],!$preview)?self::next($o,$s->organization()['timezone']):null;
    }
    /** Identify the displayed occurrence even if the landing page is reused. */
    public static function calendarStamp(array $d,array $event):string {
        return hash('sha256',implode(':',[(int)($d['open']['occurrence_id']??0),$event['start']->getTimestamp(),$event['end']->getTimestamp()]));
    }
    public static function panel(PortalStore $s,array $d,bool $preview=false,int $type=0):string {
        $o=$d['open']??null;$event=self::event($s,$d,$preview);
        $label=($d['join_label']??'')?:'Zur Sprechstunde';$calendarLabel=PortalView::e(($d['calendar_label']??'')?:'Termin speichern');
        $h='<div class="appt landing-appointment"><div class="appt-main"><div class="calendar-icon" aria-hidden="true"><span>'.($event?$event['start']->format('d'):'–').'</span></div><div><p class="appt-label">'.($preview&&isset($o['preview_state'])?'Ausgewählter Termin':'Nächster Termin').'</p>';
        if(!$event)return $h.'<div class="appt-date">Der nächste Termin wird bekannt gegeben.</div></div></div></div><div class="actions"><button type="button" disabled class="btn btn-primary">'.PortalView::e($label).' →</button><button type="button" disabled class="btn btn-secondary">'.$calendarLabel.'</button></div><p class="availability">Die Teilnahme wird zur Sprechstunde freigeschaltet.</p>';
        $provider=PersonalConnections::label($o);$format=['online'=>$provider,'onsite'=>'Vor Ort','hybrid'=>$provider==='Online'?'Hybrid':'Hybrid · '.$provider][$o['format']];
        $days=['Montag','Dienstag','Mittwoch','Donnerstag','Freitag','Samstag','Sonntag'];$months=['Januar','Februar','März','April','Mai','Juni','Juli','August','September','Oktober','November','Dezember'];$a=$event['start'];$b=$event['end'];
        $h.='<div class="appt-date">'.PortalView::e($days[(int)$a->format('N')-1].', '.$a->format('j').'. '.$months[(int)$a->format('n')-1].' '.$a->format('Y')).'</div><div class="appt-time">'.PortalView::e($a->format('H:i').'–'.$b->format('H:i').' Uhr · '.$format.' ('.$a->format('T').')').'</div>';
        if($o['place']!==''&&$o['format']!=='online')$h.='<div class="appt-time">'.PortalView::e($o['place']).'</div>';
        $remaining=max(0,$a->getTimestamp()-time());$days=intdiv($remaining,86400);$hours=intdiv($remaining%86400,3600);$mins=intdiv($remaining%3600,60);
        $count=$remaining===0?'Live':($days?$days.' T '.sprintf('%02d:%02d',$hours,$mins):sprintf('%02d:%02d:%02d',$hours,$mins,$remaining%60));
        if($preview&&!empty($o['preview_state'])){
            $reason=match($o['preview_state']){
                'Abgesagt'=>'Dieser Termin wurde abgesagt.',
                'Beendet'=>'Diese Sprechstunde ist beendet.',
                default=>'Für diesen Termin ist kein aktiver Gastgeber verfügbar.'
            };
            return $h.'</div></div><div class="count"><div class="count-value">'.PortalView::e($o['preview_state']).'</div></div></div><p class="availability">'.$reason.'</p>';
        }
        else $h.='</div></div><div class="count" data-start="'.$a->getTimestamp().'" data-end="'.$b->getTimestamp().'" data-live="'.($a->getTimestamp()<=time()?'1':'0').'"'.($preview?' data-preview="1"':'').'><div class="count-label">'.($remaining===0?'Jetzt':'Noch').'</div><div class="count-value'.($remaining===0?' live':'').'">'.PortalView::e($count).'</div><div class="count-detail">'.($remaining===0?'Sprechstunde läuft':'bis zum Start').'</div></div></div><div class="actions">';
        $calendarUrl='?open_calendar='.$type.'&amp;appointment_stamp='.self::calendarStamp($d,$event);
        if(GroupRegistration::capacity($o)>0){
            if(!$preview&&$remaining===0)return $h.'<button type="button" class="btn btn-primary" disabled>Anmeldung geschlossen</button></div><p class="availability">Für die Teilnahme nutzen Sie bitte den Link aus Ihrer Anmeldebestätigung.</p>';
            $h.=$preview?'<button type="button" disabled class="btn btn-primary">Anmelden</button>':'<a class="btn btn-primary" href="#group-register">Anmeldung / Warteliste</a>';$h.=$preview?'<button type="button" disabled class="btn btn-secondary preview-appearance">'.$calendarLabel.'</button>':'<a class="btn btn-secondary" href="'.$calendarUrl.'">'.$calendarLabel.'</a>';return $h.'</div><p class="availability">Teilnahme nur mit bestätigter Anmeldung.</p>';}
        if($event['join']&&!$preview)$h.='<a class="btn btn-primary" href="'.PortalView::e(PersonalConnections::join($o['link'])).'" target="_blank" rel="noopener noreferrer">'.'<span class="action-label">'.PortalView::e($label).' <span class="action-arrow" aria-hidden="true">→</span></span></a>';
        elseif($o['format']!=='onsite')$h.='<button type="button" disabled class="btn btn-primary">'.'<span class="action-label">'.PortalView::e($label).' <span class="action-arrow" aria-hidden="true">→</span></span></button>';
        if(!$preview)$h.='<a class="btn btn-secondary" href="'.$calendarUrl.'">'.$calendarLabel.'</a>';else $h.='<button type="button" disabled class="btn btn-secondary preview-appearance">'.$calendarLabel.'</button>';
        return $h.'</div><p class="availability">'.($o['format']==='onsite'?'Teilnahme vor Ort ohne vorherige Buchung.':($event['join']&&!$preview?'Die Sprechstunde läuft.':'Die Teilnahme wird zur Sprechstunde freigeschaltet.')).'</p>';
    }
}
