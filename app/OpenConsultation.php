<?php
declare(strict_types=1);
namespace SprechstundenManager;
/** Editorial schedule for a public, unbooked event. No external writes or attendee registration.
 * Stored with the draft/published page; the Teams URL is emitted only in the participation window. */
final class OpenConsultation {
    public static function host(PortalStore $s,int $id,bool $published=true):?array {
        return $s->one("SELECT u.id, p.public_name,p.public_email,p.public_phone,p.bio,p.published FROM users u LEFT JOIN advisor_profiles p ON p.user_id=u.id WHERE u.organization_id=? AND u.id=? AND u.active=1 AND EXISTS(SELECT 1 FROM user_roles ur JOIN roles r ON r.id=ur.role_id WHERE ur.user_id=u.id AND r.code IN ('administrator','advisor'))".($published?' AND p.published=1':''),[$s->org,$id]);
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
    public static function validated(PortalStore $s,array $f):?array {
        if(($f['enabled']??'')!=='1')return null;
        $host=PortalStore::positive($f['host']??'');if(!self::host($s,$host,false))throw new \InvalidArgumentException('Gastgeber nicht verfügbar.');
        foreach(['first','last','start','end','repeat','format','place','link','exceptions'] as $k)if(!is_string($f[$k]??null))throw new \InvalidArgumentException('Ungültige Sprechstundenangabe.');
        $first=self::date($f['first']);$last=self::date($f['last']);$start=$f['start'];$end=$f['end'];
        $days=(strtotime($last.' UTC')-strtotime($first.' UTC'))/86400;
        if($days<0||$days>183||!in_array($f['repeat'],['once','weekly'],true)||($f['repeat']==='once'&&$first!==$last))throw new \InvalidArgumentException('Einzeltermin: gleiches Datum; Terminserie: maximal sechs Monate.');
        foreach([$start,$end] as $t)if(!preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d$/D',$t))throw new \InvalidArgumentException('Ungültige Uhrzeit.');
        if($start>=$end)throw new \InvalidArgumentException('Ende muss nach Beginn liegen.');
        $format=$f['format'];if(!in_array($format,['online','onsite','hybrid'],true))throw new \InvalidArgumentException('Ungültiges Format.');
        $place=PortalStore::text($f['place'],300,$format!=='online');$link=self::url(trim($f['link']));
        if($format==='onsite')$link='';
        if(strlen($f['exceptions'])>2048)throw new \InvalidArgumentException('Zu viele Ausnahmen.');
        $exceptions=[];foreach(preg_split('/[\s,;]+/',trim($f['exceptions']),-1,PREG_SPLIT_NO_EMPTY) as $x){$x=self::date($x);if($x<$first||$x>$last)throw new \InvalidArgumentException('Ausnahme außerhalb der Serie.');$exceptions[]=$x;}
        $exceptions=array_values(array_unique($exceptions));if(count($exceptions)>40)throw new \InvalidArgumentException('Maximal 40 Ausnahmen.');
        $zone=$s->organization()['timezone'];for($d=new \DateTimeImmutable($first,new \DateTimeZone('UTC'));$d->format('Y-m-d')<=$last;$d=$d->modify('+7 days')){
            $date=$d->format('Y-m-d');if(in_array($date,$exceptions,true))continue;
            $a=CalendarRules::local($date,$start,$zone);$b=CalendarRules::local($date,$end,$zone);if($a>=$b)throw new \InvalidArgumentException('Ungültiges Zeitfenster.');
        }
        return compact('host','first','last','start','end','format','place','link','exceptions')+['repeat'=>$f['repeat']];
    }
    /** Raw reservations are independent of publication and current host availability.
     * Date comparisons are local; overlap comparisons use absolute instants. */
    public static function occurrences(array $cfg,string $zone):array {
        $items=[];
        for($d=new \DateTimeImmutable(self::date($cfg['first']),new \DateTimeZone('UTC'));$d->format('Y-m-d')<=self::date($cfg['last']);$d=$d->modify('+7 days')){
            $date=$d->format('Y-m-d');if(in_array($date,$cfg['exceptions']??[],true))continue;
            $items[]=[CalendarRules::local($date,$cfg['start'],$zone),CalendarRules::local($date,$cfg['end'],$zone)];
            if(($cfg['repeat']??'weekly')==='once')break;
        }
        return $items;
    }
    public static function reserved(PortalStore $s,?int $advisor,\DateTimeImmutable $start,\DateTimeImmutable $end,int $excludePage=0):bool {
        $zone=$s->organization()['timezone'];
        foreach($s->rows('SELECT id,draft_json,published_json FROM landing_page_records WHERE organization_id=? AND id<>?',[$s->org,$excludePage]) as $row){
            foreach(['draft_json','published_json'] as $source){
                if(empty($row[$source]))continue;
                $content=json_decode($row[$source],true,16,JSON_THROW_ON_ERROR);$cfg=$content['open']??null;
                if(!$cfg||($advisor!==null&&(int)$cfg['host']!==$advisor))continue;
                foreach(self::occurrences($cfg,$zone) as [$a,$b])if($start<$b&&$end>$a)return true;
            }
        }
        return false;
    }
    /** Called under PortalStore's organization lock before save/publish/restore.
     * No partial series write; cancelled slots do not reserve time. */
    public static function assertUnoccupied(PortalStore $s,array $cfg,int $pageId):void {
        if(!$s->db->inTransaction())throw new \LogicException('Organisationstransaktion erforderlich.');
        $zone=$s->organization()['timezone'];$advisor=(int)$cfg['host'];$now=new \DateTimeImmutable('now',new \DateTimeZone('UTC'));
        foreach(self::occurrences($cfg,$zone) as [$a,$b]){
            if($b<=$now)continue;
            if(self::reserved($s,$advisor,$a,$b,$pageId))throw new \InvalidArgumentException('Berater bereits für eine andere Sprechstunde eingeplant: '.$a->format('d.m.Y H:i'));
            if($s->one('SELECT id FROM calendar_blocks WHERE organization_id=? AND (advisor_id IS NULL OR advisor_id=?) AND starts_at<? AND ends_at>? LIMIT 1',[$s->org,$advisor,PortalStore::utc($b),PortalStore::utc($a)]))throw new \InvalidArgumentException('Sprechstunde kollidiert mit einer Sperrzeit: '.$a->format('d.m.Y H:i'));
            if($s->one("SELECT sl.id FROM consultation_slots sl LEFT JOIN slot_buffers bf ON bf.slot_id=sl.id WHERE sl.organization_id=? AND sl.advisor_id=? AND sl.status<>'cancelled' AND sl.starts_at<? AND DATE_ADD(sl.ends_at,INTERVAL COALESCE(bf.minutes,0) MINUTE)>? LIMIT 1",[$s->org,$advisor,PortalStore::utc($b),PortalStore::utc($a)]))throw new \InvalidArgumentException('Berater hat bereits ein reserviertes Beratungszeitfenster: '.$a->format('d.m.Y H:i'));
        }
    }
    /** Returns the next non-excluded event, including an event already in progress. */
    public static function next(array $cfg,string $zone,?\DateTimeImmutable $now=null):?array {
        $now=$now??new \DateTimeImmutable('now',new \DateTimeZone('UTC'));
        for($d=new \DateTimeImmutable($cfg['first'],new \DateTimeZone('UTC'));$d->format('Y-m-d')<=$cfg['last'];$d=$d->modify('+7 days')){
            $date=$d->format('Y-m-d');
            if(in_array($date,$cfg['exceptions'],true))continue;
            try{$a=CalendarRules::local($date,$cfg['start'],$zone);$b=CalendarRules::local($date,$cfg['end'],$zone);}catch(\InvalidArgumentException){continue;}
            if($b<=$now)continue;
            return ['start'=>$a,'end'=>$b,'join'=>$a<=$now&&$now<$b&&$cfg['format']!=='onsite'&&$cfg['link']!==''];
        }
        return null;
    }
    public static function fields(PortalStore $s,array $d):string {
        $o=$d['open']??[];$v=static fn($k,$default='')=>(string)($o[$k]??$default);$opts=self::hosts($s);
        return '<fieldset id="open-session-fields" class="form-wide open-session-fields"><legend>Offene Sprechstunde · ohne Terminbuchung</legend><label class="check"><input type="checkbox" name="open_enabled" value="1"'.($o?' checked':'').'> Offene Veranstaltung aktivieren</label><p class="muted">Die Teilnahme ist ohne Anmeldung möglich. Teams-Link manuell hinterlegen; er erscheint öffentlich nur während des Termins. Bei Vor-Ort-Terminen den Veranstaltungsort angeben. Die Serie ist unabhängig von Einzelterminbuchungen.</p><div class="theme-field-grid">'.PortalView::select('open_host','Gastgeber',$opts,$v('host',(string)$s->actor())).PortalView::select('open_repeat','Wiederholung',['weekly'=>'Wöchentlich','once'=>'Einmalig'],$v('repeat','weekly')).PortalView::field('open_first','Erster Termin',$v('first'),'date',false).PortalView::field('open_last','Letzter Termin (einschließlich)',$v('last'),'date',false).PortalView::field('open_start','Beginn',$v('start','11:00'),'time',false).PortalView::field('open_end','Ende',$v('end','12:00'),'time',false).PortalView::select('open_format','Format',['online'=>'Online','onsite'=>'Vor Ort','hybrid'=>'Hybrid'],$v('format','online')).PortalView::field('open_place','Veranstaltungsort',$v('place'),'text',false).'</div>'.PortalView::field('open_link','Teams-Besprechungslink (optional)',$v('link'),'url',false).'<label>Ausfalltage (JJJJ-MM-TT, ein Datum pro Zeile)<textarea name="open_exceptions" rows="3">'.PortalView::e(implode("\n",$o['exceptions']??[])).'</textarea></label></fieldset>';
    }
    public static function event(PortalStore $s,array $d,bool $preview=false):?array {
        $o=$d['open']??null;
        return $o&&self::host($s,(int)$o['host'],!$preview)?self::next($o,$s->organization()['timezone']):null;
    }
    public static function panel(PortalStore $s,array $d,bool $preview=false,int $type=0):string {
        $o=$d['open']??null;$event=self::event($s,$d,$preview);
        $label=($d['join_label']??'')?:'Zur Sprechstunde';$calendarLabel=PortalView::e(($d['calendar_label']??'')?:'Termin speichern');
        $h='<div class="appt landing-appointment"><div class="appt-main"><div class="calendar-icon" aria-hidden="true"><span>'.($event?$event['start']->format('d'):'–').'</span></div><div><p class="appt-label">Nächste Sprechstunde</p>';
        if(!$event)return $h.'<div class="appt-date">Der nächste Termin wird bekannt gegeben.</div></div></div></div><div class="actions"><button type="button" disabled class="btn btn-primary">'.PortalView::e($label).' →</button><button type="button" disabled class="btn btn-secondary">'.$calendarLabel.'</button></div><p class="availability">Die Teilnahme wird zur Sprechstunde freigeschaltet.</p>';
        $format=['online'=>'Online · Microsoft Teams','onsite'=>'Vor Ort','hybrid'=>'Hybrid · Microsoft Teams'][$o['format']];
        $days=['Montag','Dienstag','Mittwoch','Donnerstag','Freitag','Samstag','Sonntag'];$months=['Januar','Februar','März','April','Mai','Juni','Juli','August','September','Oktober','November','Dezember'];$a=$event['start'];$b=$event['end'];
        $h.='<div class="appt-date">'.PortalView::e($days[(int)$a->format('N')-1].', '.$a->format('j').'. '.$months[(int)$a->format('n')-1].' '.$a->format('Y')).'</div><div class="appt-time">'.PortalView::e($a->format('H:i').'–'.$b->format('H:i').' Uhr · '.$format.' ('.$a->format('T').')').'</div>';
        if($o['place']!==''&&$o['format']!=='online')$h.='<div class="appt-time">'.PortalView::e($o['place']).'</div>';
        $h.='</div></div><div class="count" data-start="'.$a->getTimestamp().'" data-end="'.$b->getTimestamp().'" data-live="'.($a->getTimestamp()<=time()?'1':'0').'"'.($preview?' data-preview="1"':'').'><div class="count-label">Noch</div><div class="count-value">–</div><div class="count-detail">bis zum Start</div></div></div><div class="actions">';
        if($event['join']&&!$preview)$h.='<a class="btn btn-primary" href="'.PortalView::e(self::url($o['link'])).'" target="_blank" rel="noopener noreferrer">'.PortalView::e($label).' <span class="action-arrow" aria-hidden="true">→</span></a>';
        elseif($o['format']!=='onsite')$h.='<button type="button" disabled class="btn btn-primary">'.PortalView::e($label).' <span class="action-arrow" aria-hidden="true">→</span></button>';
        if(!$preview)$h.='<a class="btn btn-secondary" href="?open_calendar='.$type.'">'.$calendarLabel.'</a>';else $h.='<button type="button" disabled class="btn btn-secondary">'.$calendarLabel.'</button>';
        return $h.'</div><p class="availability">'.($o['format']==='onsite'?'Teilnahme vor Ort ohne vorherige Buchung.':($event['join']&&!$preview?'Die Sprechstunde läuft.':'Die Teilnahme wird zur Sprechstunde freigeschaltet.')).'</p>';
    }
}
