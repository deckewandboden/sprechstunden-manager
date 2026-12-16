<?php
declare(strict_types=1);
namespace SM;
use PDO;
use DateTimeImmutable;

// Existing explicit weekly schedules survive migration. New accounts inherit the organization.
function worktimeMode(PDO $p,int $who): string {
    return scalar($p,'SELECT mode FROM sm_worktime_modes WHERE user_id=?',[$who])?:'organization';
}
function effectiveWorktime(PDO $p,int $who,int $day): ?array {
    if(worktimeMode($p,$who)==='individual')return one($p,'SELECT * FROM sm_worktime WHERE user_id=? AND weekday=?',[$who,$day]);
    return one($p,'SELECT * FROM sm_org_worktime WHERE weekday=?',[$day]);
}
function initIndividual(PDO $p,int $who): void {
    // Only copy on first switch. Deliberately keep saved individual profiles when switching back.
    if(!one($p,'SELECT user_id FROM sm_worktime_modes WHERE user_id=?',[$who])){
        run($p,'INSERT INTO sm_worktime(user_id,weekday,starts,ends,pause_start,pause_end) SELECT ?,weekday,starts,ends,pause_start,pause_end FROM sm_org_worktime',[$who]);
    }
    run($p,"INSERT INTO sm_worktime_modes(user_id,mode) VALUES(?,'individual') ON DUPLICATE KEY UPDATE mode='individual'",[$who]);
}
function saveWorktimeMode(PDO $p,array $u,array $a): void {
    needModule($p,'calendar');needWrite($u);$who=integer($a,'user_id');own($u,$who);$mode=choice($a,'mode',['organization','individual']);
    schedulingTx($p,function()use($p,$u,$who,$mode){
        counselor($p,$who);
        if($mode==='individual')initIndividual($p,$who);
        else run($p,"INSERT INTO sm_worktime_modes(user_id,mode) VALUES(?,'organization') ON DUPLICATE KEY UPDATE mode='organization'",[$who]);
        assertExistingSlots($p,$who);audit($p,$u,'worktime',$who,'mode_changed',['mode'=>$mode]);
    });
}
function worktimeValues(array $a): array {
    $day=integer($a,'weekday',1,7);$start=clock($a,'starts');$end=clock($a,'ends');
    $pa=text($a,'pause_start',5,false);$pb=text($a,'pause_end',5,false);
    if($end<=$start||(($pa==='')!==($pb==='')))throw new InputError('Arbeitszeiten oder Pause ungültig.');
    if($pa!==''){$pa=clock($a,'pause_start');$pb=clock($a,'pause_end');if($pa<$start||$pb>$end||$pb<=$pa)throw new InputError('Pause außerhalb der Arbeitszeit.');}
    return [$day,$start,$end,$pa?:null,$pb?:null];
}
function assertAllCalendars(PDO $p): void {
    foreach(rows($p,"SELECT id FROM sm_users WHERE enabled=1 AND role IN ('admin','advisor')") as $x)assertExistingSlots($p,(int)$x['id']);
}
function orgWorktime(PDO $p,array $u,array $a,bool $delete=false): void {
    needAdmin($u);needModule($p,'calendar');
    $v=$delete?[integer($a,'weekday',1,7)]:worktimeValues($a);
    schedulingTx($p,function()use($p,$u,$v,$delete){
        if($delete)run($p,'DELETE FROM sm_org_worktime WHERE weekday=?',$v);
        else run($p,'INSERT INTO sm_org_worktime(weekday,starts,ends,pause_start,pause_end) VALUES(?,?,?,?,?) ON DUPLICATE KEY UPDATE starts=VALUES(starts),ends=VALUES(ends),pause_start=VALUES(pause_start),pause_end=VALUES(pause_end)',$v);
        assertAllCalendars($p);audit($p,$u,'org_worktime',null,$delete?'deleted':'saved',['weekday'=>$v[0]]);
    });
}
function regions(): array {
    return [''=>'Keine regionale Berechnung','BW'=>'Baden-Württemberg','BY'=>'Bayern','BE'=>'Berlin','BB'=>'Brandenburg','HB'=>'Bremen','HH'=>'Hamburg','HE'=>'Hessen','MV'=>'Mecklenburg-Vorpommern','NI'=>'Niedersachsen','NW'=>'Nordrhein-Westfalen','RP'=>'Rheinland-Pfalz','SL'=>'Saarland','SN'=>'Sachsen','ST'=>'Sachsen-Anhalt','SH'=>'Schleswig-Holstein','TH'=>'Thüringen'];
}
function calendarRegion(PDO $p): string {return settings($p)['calendar_region']??'';}
function saveRegion(PDO $p,array $u,array $a): void {
    needAdmin($u);needModule($p,'calendar');$region=text($a,'region',8,false);if(!array_key_exists($region,regions()))throw new InputError('Bundesland ungültig.');
    schedulingTx($p,function()use($p,$u,$region){setSetting($p,'calendar_region',$region);assertAllCalendars($p);audit($p,$u,'calendar_region',null,'changed',['region'=>$region]);});
}
// Gregorian computus; no reliance on unix timestamp limitations or PHP calendar extension.
function easterSunday(int $year): DateTimeImmutable {
    $a=$year%19;$b=intdiv($year,100);$c=$year%100;$d=intdiv($b,4);$e=$b%4;$f=intdiv($b+8,25);
    $g=intdiv($b-$f+1,3);$h=(19*$a+$b-$d-$g+15)%30;$i=intdiv($c,4);$k=$c%4;
    $l=(32+2*$e+2*$i-$h-$k)%7;$m=intdiv($a+11*$h+22*$l,451);$n=$h+$l-7*$m+114;
    return new DateTimeImmutable(sprintf('%04d-%02d-%02d',$year,intdiv($n,31),$n%31+1),utc());
}
// State-wide recurring days only: local exceptions and one-off days are separate manual records.
function germanHolidays(int $year,string $region): array {
    if($year<2026||$year>2035||$region===''||!isset(regions()[$region]))throw new InputError('Bundesland und Jahr 2026–2035 auswählen.');
    $fixed=['01-01'=>'Neujahr','05-01'=>'Tag der Arbeit','10-03'=>'Tag der Deutschen Einheit','12-25'=>'1. Weihnachtsfeiertag','12-26'=>'2. Weihnachtsfeiertag'];
    if(in_array($region,['BW','BY','ST'],true))$fixed['01-06']='Heilige Drei Könige';
    if(in_array($region,['BE','MV'],true))$fixed['03-08']='Internationaler Frauentag';
    if($region==='SL')$fixed['08-15']='Mariä Himmelfahrt';
    if($region==='TH')$fixed['09-20']='Weltkindertag';
    if(in_array($region,['BB','HB','HH','MV','NI','SN','ST','SH','TH'],true))$fixed['10-31']='Reformationstag';
    if(in_array($region,['BW','BY','NW','RP','SL'],true))$fixed['11-01']='Allerheiligen';
    $out=[];foreach($fixed as $date=>$name)$out[$year.'-'.$date]=$name;
    $easter=easterSunday($year);$moving=[-2=>'Karfreitag',1=>'Ostermontag',39=>'Christi Himmelfahrt',50=>'Pfingstmontag'];
    if($region==='BB')$moving+=[0=>'Ostersonntag',49=>'Pfingstsonntag'];
    if(in_array($region,['BW','BY','HE','NW','RP','SL'],true))$moving[60]='Fronleichnam';
    foreach($moving as $offset=>$name)$out[$easter->modify(sprintf('%+d days',$offset))->format('Y-m-d')]=$name;
    if($region==='SN'){$d=new DateTimeImmutable($year.'-11-23',utc());$out[$d->modify('last Wednesday')->format('Y-m-d')]='Buß- und Bettag';}
    ksort($out);return $out;
}
function periodBlocks(PDO $p,string $day): bool {
    if(one($p,'SELECT day FROM sm_closed_days WHERE day=?',[$day]))return true;
    return (bool)one($p,"SELECT id FROM sm_calendar_periods WHERE kind<>'school' AND starts<=? AND ends>=? AND (region='' OR region=?) LIMIT 1",[$day,$day,calendarRegion($p)]);
}
function savePeriod(PDO $p,array $u,array $a): void {
    needAdmin($u);needModule($p,'calendar');$id=integer($a,'id',0);
    $kind=choice($a,'kind',['holiday','school','closure']);$region=text($a,'region',8,false);
    if(!array_key_exists($region,regions())||($kind==='school'&&$region===''))throw new InputError('Bundesland prüfen.');
    $start=dateValue($a,'starts');$end=dateValue($a,'ends');if($end<$start||$end>(new DateTimeImmutable($start,utc()))->modify('+366 days')->format('Y-m-d'))throw new InputError('Zeitraum ungültig (maximal 367 Tage).');
    $title=text($a,'title',180);$source=httpsUrl($a,'source',false);
    schedulingTx($p,function()use($p,$u,$id,$region,$kind,$start,$end,$title,$source){
        $args=[$region,$kind,$start,$end,$title,$source];
        if($id){if(!one($p,'SELECT id FROM sm_calendar_periods WHERE id=?',[$id]))throw new InputError('Kalendereintrag fehlt.');run($p,'UPDATE sm_calendar_periods SET region=?,kind=?,starts=?,ends=?,title=?,source=? WHERE id=?',[...$args,$id]);}
        else {run($p,'INSERT INTO sm_calendar_periods(region,kind,starts,ends,title,source) VALUES(?,?,?,?,?,?)',$args);$id=(int)$p->lastInsertId();}
        assertAllCalendars($p);audit($p,$u,'calendar_period',$id,'saved',['kind'=>$kind,'starts'=>$start,'ends'=>$end]);
    });
}
function deletePeriod(PDO $p,array $u,int $id): void {
    needAdmin($u);needModule($p,'calendar');schedulingTx($p,function()use($p,$u,$id){if(!run($p,'DELETE FROM sm_calendar_periods WHERE id=?',[$id])->rowCount())throw new InputError('Kalendereintrag fehlt.');audit($p,$u,'calendar_period',$id,'deleted');});
}
function importHolidays(PDO $p,array $u,array $a): void {
    needAdmin($u);needModule($p,'calendar');$year=integer($a,'year',2026,2035);$region=text($a,'region',8);$days=germanHolidays($year,$region);
    if(!checked($a,'confirm_import'))throw new InputError('Bitte Landesfeiertage vor Import bestätigen.');
    schedulingTx($p,function()use($p,$u,$year,$region,$days){
        foreach($days as $day=>$name)run($p,"INSERT INTO sm_calendar_periods(region,kind,starts,ends,title,source) VALUES(?,'holiday',?,?,?,?) ON DUPLICATE KEY UPDATE id=id",[$region,$day,$day,$name,'https://www.dgb.de/service/ratgeber/feiertage/']);
        assertAllCalendars($p);audit($p,$u,'holiday_import',null,'imported',['year'=>$year,'region'=>$region,'days'=>count($days)]);
    });
}
// Calendar payload is text, never executed, fetched remotely, or interpreted as recurrence.
// Strict all-day event subset: DTEND is exclusive per iCalendar. Malformed files fail atomically.
function schoolIcs(string $input): array {
    if(strlen($input)>200000||str_contains($input,"\0"))throw new InputError('ICS zu groß oder ungültig.');
    if(str_starts_with($input,"\xEF\xBB\xBF"))$input=substr($input,3);
    $input=preg_replace("/\r?\n[ \t]/",'',str_replace("\r\n","\n",trim($input)));$result=[];$event=null;
    if(!str_starts_with($input,"BEGIN:VCALENDAR\n")||!str_ends_with($input,'END:VCALENDAR'))throw new InputError('Ungültiger ICS-Kalender.');
    foreach(explode("\n",$input) as $line){
        if($line==='BEGIN:VEVENT'){if($event!==null)throw new InputError('Verschachtelter ICS-Termin.');$event=[];continue;}
        if($line==='END:VEVENT'){
            if($event===null||!isset($event['DTSTART'],$event['DTEND'],$event['SUMMARY']))throw new InputError('ICS benötigt ganztägige DTSTART/DTEND und SUMMARY.');
            $parse=static function(string $v): string {if(!preg_match('/^\d{8}$/D',$v))throw new InputError('Nur ganztägige Ferien (DATE), keine Uhrzeiten.');return dateValue(['date'=>substr($v,0,4).'-'.substr($v,4,2).'-'.substr($v,6,2)],'date');};
            $start=$parse($event['DTSTART']);$finish=$parse($event['DTEND']);$end=(new DateTimeImmutable($finish,utc()))->modify('-1 day')->format('Y-m-d');
            if($end<$start||$end>(new DateTimeImmutable($start,utc()))->modify('+180 days')->format('Y-m-d'))throw new InputError('Ferienzeitraum ungültig.');
            $name=text(['name'=>str_replace(['\\,','\\;','\\n','\\N'],[',',';',' ',' '],$event['SUMMARY'])],'name',180);
            $result[]=[$start,$end,$name];$event=null;if(count($result)>150)throw new InputError('Zu viele Ferienzeiträume.');continue;
        }
        if($event===null)continue;
        $pair=explode(':',$line,2);$key=strtoupper(explode(';',$pair[0],2)[0]);
        if(in_array($key,['RRULE','RDATE','EXDATE','RECURRENCE-ID'],true))throw new InputError('Wiederkehrende ICS-Termine nicht unterstützt.');
        if(in_array($key,['DTSTART','DTEND','SUMMARY'],true)){if(!isset($pair[1])||isset($event[$key]))throw new InputError('ICS-Feld ungültig.');$event[$key]=$pair[1];}
    }
    if($event!==null||!$result)throw new InputError('Keine vollständigen Ferienereignisse gefunden.');return $result;
}
function importSchool(PDO $p,array $u,array $a,array $files): void {
    needAdmin($u);needModule($p,'calendar');$region=text($a,'region',8);if($region===''||!isset(regions()[$region]))throw new InputError('Bitte Bundesland auswählen.');
    $f=$files['ics']??[];if(($f['error']??1)!==UPLOAD_ERR_OK||($f['size']??0)>200000||!is_uploaded_file($f['tmp_name']))throw new InputError('Bitte ICS-Datei bis 200 KB auswählen.');
    $days=schoolIcs((string)file_get_contents($f['tmp_name']));
    schedulingTx($p,function()use($p,$u,$region,$days){foreach($days as [$start,$end,$name])run($p,"INSERT INTO sm_calendar_periods(region,kind,starts,ends,title,source) VALUES(?,'school',?,?,?,?) ON DUPLICATE KEY UPDATE id=id",[$region,$start,$end,$name,'https://www.kmk.org/service/ferienregelung/ferienkalender.html']);audit($p,$u,'school_import',null,'imported',['region'=>$region,'periods'=>count($days)]);});
}
// Only explicit, unambiguous one-level replacement. Absent replacement is not followed recursively.
function effectiveAdvisor(PDO $p,int $primary,string $day): ?int {
    try{counselor($p,$primary);}catch(InputError){return null;}
    $a=rows($p,'SELECT replacement_id FROM sm_absences WHERE user_id=? AND starts<=? AND ends>=?',[$primary,$day,$day]);
    if(!$a)return $primary;if(count($a)!==1||!$a[0]['replacement_id'])return null;$who=(int)$a[0]['replacement_id'];
    if($who===$primary||one($p,'SELECT id FROM sm_absences WHERE user_id=? AND starts<=? AND ends>=?',[$who,$day,$day]))return null;
    try{counselor($p,$who);}catch(InputError){return null;}return $who;
}
function seriesDates(string $first,string $last,int $weeks): array {
    if($weeks<1||$weeks>4||$last<$first)throw new InputError('Serienzeitraum ungültig.');
    $d=new DateTimeImmutable($first,utc());$end=new DateTimeImmutable($last,utc());
    if($end>$d->modify('+366 days'))throw new InputError('Serienzeitraum höchstens ein Jahr.');
    $days=[];while($d<=$end){$days[]=$d->format('Y-m-d');$d=$d->modify('+'.$weeks.' weeks');}
    return $days;
}
function createSeries(PDO $p,array $u,array $a): int {
    needAdmin($u);needModule($p,'sessions');$type=integer($a,'type_id');$primary=integer($a,'advisor_id');
    $first=dateValue($a,'first_day');$last=dateValue($a,'last_day');$weeks=integer($a,'every_weeks',1,4);
    $start=clock($a,'start');$end=clock($a,'end');if($end<=$start)throw new InputError('Endzeit muss nach Beginn liegen.');
    $days=seriesDates($first,$last,$weeks);$location=text($a,'location',255,false);$skip=checked($a,'skip_blocked');
    return schedulingTx($p,function()use($p,$u,$type,$primary,$first,$last,$weeks,$start,$end,$days,$location,$skip){
        counselor($p,$primary);if(!one($p,'SELECT id FROM sm_types WHERE id=? AND enabled=1',[$type]))throw new InputError('Sprechstundentyp nicht aktiv.');
        $tz=zone($p);if(localDateTime($first,$start,$tz)<=new DateTimeImmutable('now',$tz))throw new InputError('Serie muss in der Zukunft beginnen.');
        if(one($p,'SELECT id FROM sm_series WHERE type_id=? AND advisor_id=? AND first_day=? AND last_day=? AND every_weeks=? AND starts=? AND ends=?',[$type,$primary,$first,$last,$weeks,$start,$end]))throw new InputError('Identische Serie existiert bereits.');
        $plan=[];$ranges=[];
        foreach($days as $day){
            $from=utcString(localDateTime($day,$start,$tz));$to=utcString(localDateTime($day,$end,$tz));$who=effectiveAdvisor($p,$primary,$day);
            $note=periodBlocks($p,$day)?'Sperrtag':(!$who?'Keine verfügbare Vertretung':(!slotAvailable($p,$who,$from,$to)?'Arbeitszeit, Pause oder Terminkollision':''));
            $plan[]=[$day,$from,$to,$who,$note];
            if($note===''){$ranges[$who]=isset($ranges[$who])?[min($ranges[$who][0],$from),max($ranges[$who][1],$to)]:[$from,$to];}
        }
        // A single busy-only calendar read per advisor; a failed Graph read aborts rather than silently skipping.
        if(graphMode($p)!=='off'&&count($ranges)>3)throw new InputError('Bei mehr als drei Beratern bitte Serie in kleinere Zeiträume aufteilen.');
        $busy=[];foreach($ranges as $who=>[$from,$to])$busy[$who]=graphAvailability($p,(int)$who,$from,$to);
        $valid=0;foreach($plan as &$item){[$day,$from,$to,$who,$note]=$item;if(!$note&&graphOverlaps($busy[$who],$from,$to))$item[4]='Outlook belegt';if($item[4]&&!$skip)throw new InputError('Serie nicht angelegt: '.$day.' · '.$item[4]);if(!$item[4])$valid++;}unset($item);
        if(!$valid)throw new InputError('Kein Serien-Termin verfügbar.');
        run($p,'INSERT INTO sm_series(type_id,advisor_id,first_day,last_day,every_weeks,starts,ends) VALUES(?,?,?,?,?,?,?)',[$type,$primary,$first,$last,$weeks,$start,$end]);$series=(int)$p->lastInsertId();
        foreach($plan as [$day,$from,$to,$who,$note]){
            $sid=null;if(!$note){run($p,'INSERT INTO sm_sessions(type_id,advisor_id,starts_at,ends_at,location) VALUES(?,?,?,?,?)',[$type,$who,$from,$to,$location]);$sid=(int)$p->lastInsertId();audit($p,$u,'session',$sid,'series_created',['series'=>$series,'advisor'=>$who,'day'=>$day]);}
            run($p,'INSERT INTO sm_series_days(series_id,day,session_id,result,note) VALUES(?,?,?,?,?)',[$series,$day,$sid,$note?'blocked':'scheduled',$note]);
        }
        audit($p,$u,'series',$series,'created',['scheduled'=>$valid,'blocked'=>count($plan)-$valid]);return $series;
    });
}
function removeSeries(PDO $p,array $u,int $id): void {
    needAdmin($u);needModule($p,'sessions');schedulingTx($p,function()use($p,$u,$id){
        if(!one($p,'SELECT id FROM sm_series WHERE id=?',[$id]))throw new InputError('Serie fehlt.');
        if(one($p,"SELECT s.id FROM sm_series_days d JOIN sm_sessions s ON s.id=d.session_id WHERE d.series_id=? AND s.status='scheduled' AND s.ends_at>UTC_TIMESTAMP()",[$id]))throw new InputError('Zuerst alle zukünftigen Serientermine einzeln absagen. Bestehende Termine bleiben erhalten.');
        run($p,'DELETE FROM sm_series WHERE id=?',[$id]);audit($p,$u,'series',$id,'deleted');
    });
}
// A local change never masquerades as a delivered invitation; synced/pending/uncertain are protected.
function rescheduleBooking(PDO $p,array $u,array $a): void {
    needModule($p,'bookings');needWrite($u);$id=integer($a,'id');$who=integer($a,'advisor_id');own($u,$who);
    $day=dateValue($a,'date');$time=clock($a,'time');
    schedulingTx($p,function()use($p,$u,$id,$who,$day,$time){
        $b=one($p,'SELECT * FROM sm_bookings WHERE id=?',[$id]);if(!$b)throw new InputError('Buchung fehlt.');own($u,(int)$b['advisor_id']);
        if($b['status']==='cancelled'||$b['starts_at']<=gmdate('Y-m-d H:i:s')||$b['sync_status']!=='local'||graphJobStatus($p,$id))throw new InputError('Nur bevorstehende lokale Termine ohne externen Vorgang sind umbuchbar.');
        $tz=zone($p);$d=localDateTime($day,$time,$tz);$duration=(new DateTimeImmutable($b['ends_at'],utc()))->getTimestamp()-(new DateTimeImmutable($b['starts_at'],utc()))->getTimestamp();
        $from=utcString($d);$to=gmdate('Y-m-d H:i:s',$d->getTimestamp()+$duration);
        if($d<=new DateTimeImmutable('+30 minutes',$tz)||$d>new DateTimeImmutable('+90 days',$tz)||!slotAvailable($p,$who,$from,$to,0,$id))throw new InputError('Neuer Termin nicht verfügbar.');
        graphAssertFree($p,$who,$from,$to);
        run($p,"UPDATE sm_bookings SET advisor_id=?,starts_at=?,ends_at=?,status='requested',join_url='' WHERE id=?",[$who,$from,$to,$id]);
        audit($p,$u,'booking',$id,'rescheduled',['old_advisor'=>(int)$b['advisor_id'],'new_advisor'=>$who,'old_start'=>$b['starts_at'],'new_start'=>$from]);
    });
}
// Explicit administrator approval, all-or-nothing. Nothing is sent to Microsoft or contacts.
function transferAbsenceLocal(PDO $p,array $u,int $who,string $start,string $end,int $rep): void {
    needAdmin($u);$tz=zone($p);$first=utcString(localDateTime($start,'00:00',$tz));$last=utcString(localDateTime((new DateTimeImmutable($end,utc()))->modify('+1 day')->format('Y-m-d'),'00:00',$tz));
    foreach(rows($p,"SELECT * FROM sm_sessions WHERE advisor_id=? AND status='scheduled' AND ends_at>UTC_TIMESTAMP() AND starts_at<? AND ends_at>? ORDER BY starts_at",[$who,$last,$first]) as $s){
        $day=(new DateTimeImmutable($s['starts_at'],utc()))->setTimezone($tz)->format('Y-m-d');
        if($s['starts_at']<=gmdate('Y-m-d H:i:s')||$s['join_url']||one($p,'SELECT id FROM sm_questions WHERE session_id=?',[$s['id']])||effectiveAdvisor($p,$who,$day)!==$rep||!slotAvailable($p,$rep,$s['starts_at'],$s['ends_at']))throw new InputError('Sprechstunde nicht automatisch übertragbar. Link, Fragen, Vertretung und Verfügbarkeit manuell klären.');
        graphAssertFree($p,$rep,$s['starts_at'],$s['ends_at']);
        run($p,'UPDATE sm_sessions SET advisor_id=? WHERE id=?',[$rep,$s['id']]);audit($p,$u,'session',(int)$s['id'],'transferred',['old_advisor'=>$who,'new_advisor'=>$rep]);
    }
    foreach(rows($p,"SELECT * FROM sm_bookings WHERE advisor_id=? AND status<>'cancelled' AND ends_at>UTC_TIMESTAMP() AND starts_at<? AND ends_at>? ORDER BY starts_at",[$who,$last,$first]) as $b){
        $day=(new DateTimeImmutable($b['starts_at'],utc()))->setTimezone($tz)->format('Y-m-d');
        if($b['starts_at']<=gmdate('Y-m-d H:i:s')||$b['sync_status']!=='local'||graphJobStatus($p,(int)$b['id'])||effectiveAdvisor($p,$who,$day)!==$rep||!slotAvailable($p,$rep,$b['starts_at'],$b['ends_at']))throw new InputError('Beratung nicht automatisch übertragbar. Externe Vorgänge und Verfügbarkeit manuell klären.');
        graphAssertFree($p,$rep,$b['starts_at'],$b['ends_at']);
        run($p,"UPDATE sm_bookings SET advisor_id=?,status='requested',join_url='' WHERE id=?",[$rep,$b['id']]);audit($p,$u,'booking',(int)$b['id'],'transferred',['old_advisor'=>$who,'new_advisor'=>$rep]);
    }
}
