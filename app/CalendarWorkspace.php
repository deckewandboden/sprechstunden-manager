<?php
declare(strict_types=1);
namespace SprechstundenManager;
require_once __DIR__.'/PortalStore.php';
require_once __DIR__.'/PortalView.php';
require_once __DIR__.'/SessionWorkspace.php';
use SprechstundenManager\PortalView as V;
final class CalendarWorkspace {
    public function __construct(private PortalStore $s){}
    public function week(string $date='',int $advisor=0):array {
        $s=$this->s;$s->requireModule('calendar');$s->requireRole('administrator','advisor');
        $zone=CalendarRules::timezone($s->organization()['timezone']);
        if($date==='')$day=new \DateTimeImmutable('today',$zone);
        else {
            if(!preg_match('/^\d{4}-\d{2}-\d{2}$/D',$date))throw new \InvalidArgumentException('Ungültiges Kalenderdatum.');
            $day=\DateTimeImmutable::createFromFormat('!Y-m-d',$date,$zone);
            if(!$day||$day->format('Y-m-d')!==$date)throw new \InvalidArgumentException('Ungültiges Kalenderdatum.');
        }
        if((int)$day->format('Y')<2000||(int)$day->format('Y')>2100)throw new \InvalidArgumentException('Kalenderjahr außerhalb des Bereichs.');
        $monday=$day->modify('monday this week');
        return $this->range($monday,$monday->modify('+7 days'),$advisor,1500);
    }
    public function month(string $month='',int $advisor=0):array {
        $zone=CalendarRules::timezone($this->s->organization()['timezone']);
        if($month==='' )$month=(new \DateTimeImmutable('today',$zone))->format('Y-m');
        if(!preg_match('/^\d{4}-\d{2}$/D',$month)||!($day=\DateTimeImmutable::createFromFormat('!Y-m',$month,$zone))||$day->format('Y-m')!==$month||(int)$day->format('Y')<2000||(int)$day->format('Y')>2100)throw new \InvalidArgumentException('Ungültiger Kalendermonat.');
        $first=$day->modify('monday this week');
        return $this->range($first,$first->modify('+42 days'),$advisor,9000)+['month'=>$day];
    }
    private function range(\DateTimeImmutable $monday,\DateTimeImmutable $end,int $advisor,int $limit):array {
        $s=$this->s;$s->requireModule('calendar');$s->requireRole('administrator','advisor');
        if(!$s->role('administrator')){
            if($advisor&&$advisor!==$s->actor())throw new PortalDenied('Nur eigener Kalender.');
            $advisor=$s->actor();
        }
        if($advisor&&!OpenConsultation::host($s,$advisor,false))throw new \InvalidArgumentException('Gastgeber nicht verfügbar.');
        $args=[$s->org,PortalStore::utc($end),PortalStore::utc($monday)];$scope=$advisor?' AND sl.advisor_id=?':'';if($advisor)$args[]=$advisor;
        $slots=$s->rows("SELECT sl.id,sl.advisor_id,sl.starts_at,sl.ends_at,".PortalStore::slotStatusSql('sl')." AS status,COALESCE(bf.minutes,0) buffer,COALESCE(bd.topic_name,t.name) type_name,COALESCE(p.public_name,u.email) advisor FROM consultation_slots sl LEFT JOIN slot_buffers bf ON bf.slot_id=sl.id LEFT JOIN bookings b ON b.slot_id=sl.id LEFT JOIN booking_details bd ON bd.booking_id=b.id JOIN consultation_types t ON t.id=sl.type_id AND t.organization_id=sl.organization_id JOIN users u ON u.id=sl.advisor_id AND u.organization_id=sl.organization_id LEFT JOIN advisor_profiles p ON p.user_id=u.id WHERE sl.organization_id=? AND sl.starts_at<? AND sl.ends_at>?".$scope.' ORDER BY sl.starts_at,sl.id LIMIT '.($limit+1),$args);
        $scope=$advisor?' AND (b.advisor_id=? OR b.advisor_id IS NULL)':'';
        $blocks=$s->rows("SELECT b.id,b.advisor_id,b.starts_at,b.ends_at,b.kind,b.label,COALESCE(p.public_name,u.email,'Alle') advisor,'block' record_source FROM calendar_blocks b LEFT JOIN users u ON u.id=b.advisor_id LEFT JOIN advisor_profiles p ON p.user_id=u.id WHERE b.organization_id=? AND b.starts_at<? AND b.ends_at>?".$scope.' ORDER BY b.starts_at,b.id LIMIT '.($limit+1),$args);
        $policy=$s->calendarPolicy();
        foreach($blocks as &$block)$block['blocking']=$block['kind']!=='holiday'||$policy['holiday'];unset($block);
        $periods=$s->rows("SELECT id,NULL advisor_id,starts_at,ends_at,kind,label,'Alle' advisor,closed blocking,'period' record_source FROM calendar_periods WHERE organization_id=? AND starts_at<? AND ends_at>?".($policy['school']?'':" AND kind<>'school'").' ORDER BY starts_at,id LIMIT '.($limit+1),array_slice($args,0,3));
        $blocks=array_merge($blocks,$periods);
        usort($blocks,static fn($a,$b)=>strcmp($a['starts_at'],$b['starts_at']));
        $hours=[];
        foreach(OpenConsultation::hosts($s) as $id=>$name){if($advisor&&(int)$id!==$advisor)continue;foreach($s->effectiveWorkingHours((int)$id) as $row)$hours[]=$row+['advisor_id'=>(int)$id,'advisor'=>$name];}
        $sessions=(new SessionWorkspace($s))->events(false,$monday->format('Y-m-d'),$end->format('Y-m-d'),$advisor);
        $days=[];
        for($d=$monday;$d<$end;$d=$d->modify('+1 day')){
            $a=PortalStore::utc($d);$b=PortalStore::utc($d->modify('+1 day'));
            $inside=static fn($r)=>$r['starts_at']<$b&&$r['ends_at']>$a;
            $days[]=['date'=>$d,'sessions'=>array_values(array_filter($sessions,fn($r)=>$r['date']===$d->format('Y-m-d')&&(!$advisor||$r['host_id']===$advisor))),'slots'=>array_values(array_filter(array_slice($slots,0,$limit),$inside)),'blocks'=>array_values(array_filter(array_slice($blocks,0,$limit),$inside)),'hours'=>array_values(array_filter($hours,fn($r)=>(int)$r['weekday']===(int)$d->format('N')))];
        }
        return ['monday'=>$monday,'end'=>$end,'advisor'=>$advisor,'days'=>$days,'truncated'=>count($slots)>$limit||count($blocks)>$limit];
    }
    /** Edit only records the current actor is allowed to administer.
     * Outlook busy intervals are not records and never receive an edit link. */
    private function blockElement(array $record,string $content,\DateTimeImmutable $date,string $calendarUrl):string {
        $s=$this->s;$link='';
        if($s->enabled('calendar')){
            if($s->role('administrator')){
                if($record['record_source']==='period')$link='?page=organization_calendar&year='.$date->format('Y').'&edit=period-'.(int)$record['id'];
                elseif($record['kind']==='holiday')$link='?page=organization_calendar&year='.$date->format('Y').'&edit='.(int)$record['id'];
                else $link=$calendarUrl.'&block_edit='.(int)$record['id'];
            }elseif($s->role('advisor')&&$record['record_source']==='block'&&$record['kind']!=='holiday'&&(int)$record['advisor_id']===$s->actor()){
                $link=$calendarUrl.'&block_edit='.(int)$record['id'];
            }
        }
        $attrs=' class="calendar-event '.($record['blocking']?'status-block':'status-hint').'"'.(!$record['blocking']?' title="Planungshinweis"':'');
        return $link!==''?'<a'.$attrs.' href="'.V::e($link).'">'.$content.'</a>':'<div'.$attrs.'>'.$content.'</div>';
    }
    /** Earliest non-cancelled item, scoped by the advisor resolved in range().
     * Never enumerate the full session history or fetch Graph links to choose a date. */
    private function nextActivityDate(int $advisor,\DateTimeZone $zone):?string {
        $s=$this->s;
        $args=[$s->org,...($advisor?[$advisor]:[])];
        $session=$s->one("SELECT o.starts_at FROM open_session_occurrences o
            JOIN open_session_plans p ON p.id=o.plan_id
            JOIN consultation_types t ON t.id=p.type_id AND t.organization_id=p.organization_id AND t.active=1
            JOIN users u ON u.id=p.advisor_id AND u.organization_id=p.organization_id AND u.active=1
            WHERE p.organization_id=? AND p.status<>'cancelled' AND o.cancelled=0 AND o.ends_at>UTC_TIMESTAMP()
            AND EXISTS(SELECT 1 FROM user_roles ur JOIN roles r ON r.id=ur.role_id WHERE ur.user_id=u.id AND r.code IN ('administrator','advisor'))".
            ($advisor?' AND p.advisor_id=?':'').' ORDER BY o.starts_at LIMIT 1',$args);
        $slot=$s->one("SELECT starts_at FROM consultation_slots WHERE organization_id=? AND status<>'cancelled' AND ends_at>UTC_TIMESTAMP()".
            ($advisor?' AND advisor_id=?':'').' ORDER BY starts_at LIMIT 1',$args);
        $starts=array_filter([$session['starts_at']??null,$slot['starts_at']??null]);
        return $starts?PortalStore::fromUtc(min($starts))->setTimezone($zone)->format('Y-m-d'):null;
    }
    private function calendarOptions():array {
        $s=$this->s;
        $me=$s->actor();
        $hosts=$s->role('administrator')?OpenConsultation::hosts($s):V::options($s->rows(
            "SELECT u.id,COALESCE(p.public_name,u.email) name FROM users u LEFT JOIN advisor_profiles p ON p.user_id=u.id WHERE u.organization_id=? AND u.id=? AND u.active=1",[$s->org,$me]
        ));
        if(isset($hosts[$me]))$hosts[$me].=' (mein Kalender)';
        return $s->role('administrator')?[0=>'Alle Berater']+$hosts:$hosts;
    }

    private static function bufferLabel(array $slot,\DateTimeZone $zone):string {
        $minutes=(int)$slot['buffer'];
        if($minutes<=0||$slot['status']==='cancelled')return '';
        $end=PortalStore::fromUtc($slot['ends_at']);
        $until=BookingPolicy::bufferedEnd($end,$minutes)->setTimezone($zone);
        $sameDay=$until->format('Y-m-d')===$end->setTimezone($zone)->format('Y-m-d');
        return ' · +'.$minutes.' Min. Puffer bis '.$until->format($sameDay?'H:i':'d.m. H:i').' Uhr';
    }

    private static function outlookWarning(string $info):string {
        return '<p class="notice error" role="alert">'.V::e($info).'. Es werden nur lokale Einträge angezeigt. Leere Zeiten sind nicht als frei bestätigt.</p>';
    }
    private function availability(array $w,bool $outlook):array {
        $s=$this->s;$selected=$w['advisor'];
        $info='Outlook · keine Live-Abfrage';$loaded=false;
        $external=[];
        if($outlook){
            if(!$selected||!$s->enabled('integrations')||!$s->graph||$s->graph->configurationError()||!$s->graph->mapped($selected))$info='Outlook · kein prüfbarer Zugang für den ausgewählten Berater';
            else {
                try{
                    // The grid spans six weeks; Graph allows at most 31 days per request.
                    $split=$w['monday']->modify('+21 days');
                    $busy=$s->graph->busyIntervals($selected,$w['monday'],min($split,$w['end']));
                    if($split<$w['end'])$busy=array_merge($busy,$s->graph->busyIntervals($selected,$split,$w['end']));
                    // Meetings crossing the split can be present in both responses.
                    foreach($busy as [$a,$b])$external[$a->getTimestamp().':'.$b->getTimestamp()]=[$a,$b];
                    $info='Outlook · Belegung abgerufen';$loaded=true;
                }catch(\Throwable){$external=[];$info='Outlook · Belegung konnte nicht abgerufen werden';}
            }
        }
        return [$info,$external,$outlook&&!$loaded];
    }
    private static function dayTime(string $utc,\DateTimeImmutable $day):string {
        return max($day,PortalStore::fromUtc($utc))->setTimezone($day->getTimezone())->format('H:i');
    }
    private static function sortedEvents(array $entries,array $external,\DateTimeImmutable $day):string {
        foreach(self::externalEntries($external,$day) as $entry)$entries[]=$entry;
        usort($entries,static fn($a,$b)=>strcmp($a['time'],$b['time']));
        return implode('',array_column($entries,'html'));
    }
    /** Never expose appointment subjects, participants or mailbox details. */
    private static function externalEntries(array $external,\DateTimeImmutable $d):array {
        $next=$d->modify('+1 day');$rows=[];
        foreach($external as [$a,$b])if($a<$next&&$b>$d){
            $start=max($a,$d)->setTimezone($d->getTimezone())->format('H:i');
            $end=$b>=$next?'24:00':$b->setTimezone($d->getTimezone())->format('H:i');
            $rows[]=['time'=>$start,'html'=>'<div class="calendar-event status-outlook"><strong class="calendar-entry-time">'.V::e($start.'–'.$end).'</strong> Belegt (Outlook)</div>'];
        }
        return $rows;
    }
    public function render(string $date='',int $advisor=0,bool $outlook=false):string {
        $s=$this->s;$w=$this->week($date,$advisor);
        if($date===''){
            $hasEvents=false;foreach($w['days'] as $day)if($day['sessions']||$day['slots']||$day['blocks']){$hasEvents=true;break;}
            if(!$hasEvents){
                $date=$this->nextActivityDate($w['advisor'],$w['monday']->getTimezone())??'';
                if($date!=='')$w=$this->week($date,$advisor);
            }
        }
        $m=$w['monday'];$selected=$w['advisor'];$dayNames=['Mo','Di','Mi','Do','Fr','Sa','So'];
        $options=$this->calendarOptions();
        $outlook=$outlook&&$selected>0;
        [$info,$external,$unavailable]=$this->availability($w,$outlook);
        $flag=$outlook?'&amp;outlook=1':'';
        $url=static fn(\DateTimeImmutable $d)=>'?page=calendar&amp;week='.$d->format('Y-m-d').'&amp;advisor_filter='.$selected.$flag;
        // Keep the requested day when a week crosses a month or year boundary.
        $focus=$date!==''?new \DateTimeImmutable($date,$m->getTimezone()):$m;
        $first=new \DateTimeImmutable('2000-01-01',$m->getTimezone());
        $last=new \DateTimeImmutable('2100-12-31',$m->getTimezone());
        $prev=$m>$first?'<a class="button" href="'.$url(max($first,$m->modify('-7 days'))).'">← Vorwoche</a>':'';
        $next=$w['end']<=$last?'<a class="button" href="'.$url($w['end']).'">Folgewoche →</a>':'';
        $h='<div class="calendar-toolbar"><a class="button" href="?page=calendar&amp;month='.$focus->format('Y-m').'&amp;advisor_filter='.$selected.$flag.'&amp;focus_day='.$focus->format('Y-m-d').'">Monatskalender</a>'.$prev.'<a class="button secondary-button" href="?page=calendar&amp;week='.(new \DateTimeImmutable('today',$m->getTimezone()))->format('Y-m-d').'&amp;advisor_filter='.$selected.$flag.'">Heute</a>'.$next.'<strong>KW '.V::e($m->format('W / o')).' · '.V::e($m->format('d.m.').'–'.$w['end']->modify('-1 day')->format('d.m.Y')).'</strong></div>';
        $h.='<form method="get" class="form calendar-week-filter"><input type="hidden" name="page" value="calendar">'.($outlook?'<input type="hidden" name="keep_outlook_for" value="'.$selected.'">':'').'<label>Datum in der Woche<input name="week" type="date" value="'.$focus->format('Y-m-d').'" min="2000-01-01" max="2100-12-31" required></label>'.V::select('advisor_filter','Kalender von',$options,$selected).'<button>Zeigen</button></form>';
        if($outlook)$h.='<div class="inline-actions"><a class="button secondary-button" href="'.str_replace('&amp;outlook=1','',$url($focus)).'">Outlook ausblenden</a></div>';
        elseif($selected&&$s->enabled('integrations')&&$s->graph&&!$s->graph->configurationError()&&$s->graph->mapped($selected))$h.='<div class="inline-actions"><a class="button secondary-button" href="'.$url($focus).'&amp;outlook=1">Outlook-Belegung laden</a></div>';
        if($w['truncated'])$h.='<p class="notice error">Zu viele Einträge. Bitte einen einzelnen Berater auswählen.</p>';
        if($unavailable)$h.=self::outlookWarning($info);
        $h.='<p class="muted">Lokale Zeitzone: '.V::e($s->organization()['timezone']).' · Arbeitszeit, lokale Termine und Sperren.'.($unavailable?'':' '.V::e($info)).'</p><div class="calendar-week">';
        foreach($w['days'] as $i=>$day){
            $d=$day['date'];$h.='<section class="calendar-day'.($d->format('Y-m-d')===(new \DateTimeImmutable('today',$d->getTimezone()))->format('Y-m-d')?' today':'').'"><h3>'.V::e($dayNames[$i].' '.$d->format('d.m.')).'</h3>';
            foreach($day['hours'] as $r)$h.='<div class="calendar-hours">'.V::e(substr($r['start_time'],0,5).'–'.substr($r['end_time'],0,5).' '.$r['advisor']).'</div>';
            $entries=[];
            foreach($day['sessions'] as $e)$entries[]=['time'=>$e['start'],'html'=>'<a class="calendar-event status-session" href="'.SessionWorkspace::link($e,$s).'&amp;from_calendar='.$focus->format('Y-m-d').'&amp;advisor_filter='.$selected.$flag.'"><strong>'.V::e($e['start'].'–'.$e['end'].' Uhr').'</strong><div>'.V::e($e['name']).'</div><small>'.V::e($e['host']).'</small>'.V::badge($e['display_status']).'</a>'];
            foreach($day['slots'] as $r)$entries[]=['time'=>self::dayTime($r['starts_at'],$d),'html'=>($s->enabled('appointments')?'<a href="?page=calendar&amp;week='.$focus->format('Y-m-d').'&amp;advisor_filter='.$selected.$flag.'&amp;slot_edit='.(int)$r['id'].'" class="calendar-event status-'.V::e($r['status']).'">':'<div class="calendar-event status-block">').'<strong>'.V::e($s->display($r['starts_at']).'–'.substr($s->display($r['ends_at']),11).' Uhr').'</strong><div>'.V::e($r['type_name']).'</div><small>'.V::e($r['advisor']).self::bufferLabel($r,$m->getTimezone()).'</small>'.V::badge($r['status']).($s->enabled('appointments')?'</a>':'</div>')];
            foreach($day['blocks'] as $r)$entries[]=['time'=>self::dayTime($r['starts_at'],$d),'html'=>$this->blockElement($r,'<strong>'.V::e($r['kind']==='external'?'Belegt (manuell)':$r['label']).'</strong>'.(!$r['blocking']?'<small>Planungshinweis</small>':'').'<small>'.V::e($s->display($r['starts_at']).' – '.$s->display($r['ends_at'])).'</small><small>'.V::e($r['advisor']).'</small>',$d,str_replace('&amp;','&',$url($focus)))];
            $events=self::sortedEvents($entries,$external,$d);
            $h.=$events;
            if($events==='')$h.='<p class="muted">'.($unavailable?'Keine lokalen Einträge · Outlook ungeprüft':'Keine Termine oder Sperren').'</p>';
            $h.='</section>';
        }
        return V::panel('Wochenkalender',$h.'</div>');
    }
    public function renderMonth(string $month='',int $advisor=0,bool $outlook=false,?string &$resolvedMonth=null,string $focusDay=''):string {
        $s=$this->s;$w=$this->month($month,$advisor);$m=$w['month'];$selected=$w['advisor'];
        $today=new \DateTimeImmutable('today',$m->getTimezone());$todayStr=$today->format('Y-m-d');
        if($month===''){
            // Default to the next scheduled month when the current one has no upcoming appointments.
            // Explicit month navigation always stays on the requested month, even if it is empty.
            $end=$m->modify('first day of next month')->format('Y-m-d');
            $nextDate=$this->nextActivityDate($selected,$m->getTimezone());
            if($nextDate!==null&&$nextDate>=$end){$w=$this->month(substr($nextDate,0,7),$advisor);$m=$w['month'];}
        }
        $resolvedMonth=$m->format('Y-m');
        // Use the already filtered calendar. An adjacent month's spillover,
        // a cancellation or a past event must not displace the next appointment.
        $weekFocus=$today->format('Y-m')===$resolvedMonth?$today:$m;
        $now=gmdate('Y-m-d H:i:s');
        foreach($w['days'] as $day){
            $date=$day['date'];
            if($date<$today||$date->format('Y-m')!==$resolvedMonth)continue;
            foreach($day['sessions'] as $session){
                if(!$session['ended']&&in_array($session['status'],['Entwurf','Geplant'],true)){
                    $weekFocus=$date;break 2;
                }
            }
            foreach($day['slots'] as $slot){
                if($slot['status']!=='cancelled'&&$slot['ends_at']>$now){
                    $weekFocus=$date;break 2;
                }
            }
        }
        // Explicit week navigation takes precedence over the next appointment.
        // A stale day must never move a changed month back to the previous one.
        $focusDay=SessionWorkspace::focusDay($resolvedMonth,$focusDay);
        $focusQuery=$focusDay!==''?'&amp;focus_day='.$focusDay:'';
        if($focusDay!=='')$weekFocus=new \DateTimeImmutable($focusDay,$m->getTimezone());
        $monthNames=['Januar','Februar','März','April','Mai','Juni','Juli','August','September','Oktober','November','Dezember'];
        $name=$monthNames[(int)$m->format('n')-1].' '.$m->format('Y');
        $options=$this->calendarOptions();
        $url=static fn(\DateTimeImmutable $d)=>'?page=calendar&amp;month='.$d->format('Y-m').'&amp;advisor_filter='.$selected;
        $monthLink=static fn(\DateTimeImmutable $day)=>$url($day).($outlook&&$selected?'&amp;outlook=1':'');
        $keepOutlook=$outlook&&$selected?'<input type="hidden" name="keep_outlook_for" value="'.$selected.'">':'';
        $actions=($m->format('Y-m')>'2000-01'?'<a class="button" aria-label="Vorheriger Monat" href="'.$monthLink($m->modify('-1 month')).'">‹</a>':'').'<a class="button" href="'.$monthLink($today).'&amp;focus_day='.$todayStr.'">Heute</a>'.($m->format('Y-m')<'2100-12'?'<a class="button" aria-label="Nächster Monat" href="'.$monthLink($m->modify('+1 month')).'">›</a>':'');
        [$info,$external,$unavailable]=$this->availability($w,$outlook);
        // Explicit day survives a filter submit. focusDay() discards it
        // when the requested month changes or the date is invalid.
        $keepDay=$focusDay!==''?'<input type="hidden" name="focus_day" value="'.V::e($focusDay).'">':'';
        $h='<div class="unified-month-toolbar"><div><h3>'.V::e($name).'</h3>'.($unavailable?'':'<span class="muted">'.V::e($info).'</span>').'</div><form method="get" class="unified-month-filter"><input type="hidden" name="page" value="calendar">'.$keepOutlook.$keepDay.V::calendarMonth($m->format('Y-m')).V::select('advisor_filter','Kalender von',$options,$selected).'<button>Zeigen</button></form></div>';
        if($unavailable)$h.=self::outlookWarning($info);
        $h.='<div class="unified-month-controls"><div class="unified-month-legend"><span class="legend-outlook">Outlook</span><span class="legend-session">Sprechstunde</span><span class="legend-booking">Beratungstermin</span><span class="legend-block">Abwesenheit / Sperrtag</span></div><div class="inline-actions">';
        if($s->enabled('calendar')){
            $h.='<a class="button secondary-button" href="?page=calendar&amp;week='.$weekFocus->format('Y-m-d').'&amp;advisor_filter='. $selected.($outlook&&$selected?'&amp;outlook=1':'').'">Wochenansicht</a>';
            $personal=!$s->role('administrator')||(int)$selected===$s->actor();
            $h.='<a class="button secondary-button" href="?page='.($personal?'my_hours':'hours').'">Arbeitszeiten</a><a class="button secondary-button" href="?page='.($personal?'my_absences':'absences').'">Abwesenheiten</a>';
        }
        if($outlook)$h.='<a class="button secondary-button" href="'.$url($m).$focusQuery.'">Outlook ausblenden</a>';
        elseif($selected&&$s->enabled('integrations')&&$s->graph&&!$s->graph->configurationError()&&$s->graph->mapped($selected))$h.='<a class="button" href="'.$url($m).$focusQuery.'&amp;outlook=1">Outlook-Belegung laden</a>';
        $h.='</div></div>';
        if($w['truncated'])$h.='<p class="notice error">Zu viele Einträge. Bitte einen einzelnen Berater auswählen.</p>';
        $h.='<div class="unified-month-scroll"><div class="unified-month-grid">';
        foreach(['Mo','Di','Mi','Do','Fr','Sa','So'] as $label)$h.='<strong class="unified-month-weekday">'.$label.'</strong>';
        $localTime=static fn(string $utc)=>PortalStore::fromUtc($utc)->setTimezone($m->getTimezone())->format('H:i');
        foreach($w['days'] as $day){
            $d=$day['date'];$date=$d->format('Y-m-d');$next=$d->modify('+1 day');
            $h.='<section class="unified-month-cell'.($d->format('Y-m')!==$m->format('Y-m')?' other-month':'').($date===$todayStr?' today':'').'" aria-label="'.V::e($d->format('d.m.Y')).'"><strong class="unified-month-day">'.$d->format('j').'</strong>';
            $entries=[];
            // Use the compact inline calendar entry from R08.61. Keep the full
            // time, host, subject and status visible without stacking label rows.
            foreach($day['sessions'] as $e)$entries[]=['time'=>$e['start'],'html'=>'<a class="calendar-event status-session" href="'.SessionWorkspace::link($e,$s).'&amp;from_calendar='.$m->format('Y-m').'&amp;advisor_filter='.$selected.$focusQuery.($outlook?'&amp;outlook=1':'').'"><strong class="calendar-entry-time">'.V::e($e['start'].'–'.$e['end']).'</strong> '.V::e($e['host'].' · '.$e['name']).' <span class="calendar-entry-status">· '.V::e($e['display_status']).'</span></a>'];
            foreach($day['slots'] as $r){
                $start=$localTime($r['starts_at']);$end=$localTime($r['ends_at']);
                $link=$s->enabled('appointments');
                $entries[]=['time'=>self::dayTime($r['starts_at'],$d),'html'=>($link?'<a class="calendar-event status-'.V::e($r['status']).'" href="'.$url($m).$focusQuery.($outlook?'&amp;outlook=1':'').'&amp;slot_edit='.(int)$r['id'].'">':'<div class="calendar-event status-block">').'<strong class="calendar-entry-time">'.V::e($start.'–'.$end).'</strong> '.V::e($r['advisor'].' · '.$r['type_name']).self::bufferLabel($r,$m->getTimezone()).' <span class="calendar-entry-status" data-status="'.V::e($r['status']).'">· '.V::e(V::statusLabel($r['status'])).'</span>'.($link?'</a>':'</div>')];
            }
            foreach($day['blocks'] as $r){
                $label=($r['advisor_id']!==null?$r['advisor'].' · ':'').($r['kind']==='external'?'Belegt (manuell)':$r['label']);
                $entries[]=['time'=>self::dayTime($r['starts_at'],$d),'html'=>$this->blockElement($r,V::e($label).(!$r['blocking']?' · Hinweis':''),$d,str_replace('&amp;','&',$url($m).$focusQuery).($outlook?'&outlook=1':''))];
            }
            $h.=self::sortedEvents($entries,$external,$d);
            $h.='</section>';
        }
        return V::panel('Monatskalender','<div class="month-body">'.$h.'</div></div></div>',$actions);
    }
    public function export(int $slot):string {
        $s=$this->s;$s->requireModule('appointments');$s->requireRole('administrator','advisor');
        return $s->transaction(function()use($s,$slot){
            $r=$s->one('SELECT sl.*,b.id booking_id,COALESCE(bd.topic_name,t.name) name,(SELECT COUNT(*) FROM slot_revisions h WHERE h.slot_id=sl.id) revision FROM consultation_slots sl JOIN bookings b ON b.slot_id=sl.id LEFT JOIN booking_details bd ON bd.booking_id=b.id JOIN consultation_types t ON t.id=sl.type_id WHERE sl.organization_id=? AND sl.id=?',[$s->org,$slot])??throw new \InvalidArgumentException('Buchung nicht verfügbar.');
            // Ownership even for inactive advisors or historical slots; admins retain access.
            if(!$s->role('administrator')&&(int)$r['advisor_id']!==$s->actor())throw new PortalDenied('Nur eigene Termine.');
            return CalendarInvitation::ics(DeliveryQueue::identity($s,(int)$r['booking_id']),(int)$r['revision'],$r['name'],PortalStore::fromUtc($r['starts_at']),PortalStore::fromUtc($r['ends_at']),$r['status']==='cancelled');
        });
    }
}
