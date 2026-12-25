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
        $monday=$day->modify('monday this week');$end=$monday->modify('+7 days');
        if(!$s->role('administrator')){
            if($advisor&&$advisor!==$s->actor())throw new PortalDenied('Nur eigener Kalender.');
            $advisor=$s->actor();
        }
        if($advisor&&!OpenConsultation::host($s,$advisor,false))throw new \InvalidArgumentException('Gastgeber nicht verfügbar.');
        $args=[$s->org,PortalStore::utc($end),PortalStore::utc($monday)];$scope=$advisor?' AND sl.advisor_id=?':'';if($advisor)$args[]=$advisor;
        $slots=$s->rows("SELECT sl.id,sl.advisor_id,sl.starts_at,sl.ends_at,sl.status,COALESCE(bf.minutes,0) buffer,COALESCE(bd.topic_name,t.name) type_name,COALESCE(p.public_name,u.email) advisor FROM consultation_slots sl LEFT JOIN slot_buffers bf ON bf.slot_id=sl.id LEFT JOIN bookings b ON b.slot_id=sl.id LEFT JOIN booking_details bd ON bd.booking_id=b.id JOIN consultation_types t ON t.id=sl.type_id AND t.organization_id=sl.organization_id JOIN users u ON u.id=sl.advisor_id AND u.organization_id=sl.organization_id LEFT JOIN advisor_profiles p ON p.user_id=u.id WHERE sl.organization_id=? AND sl.starts_at<? AND sl.ends_at>?".$scope.' ORDER BY sl.starts_at,sl.id LIMIT 1501',$args);
        $scope=$advisor?' AND (b.advisor_id=? OR b.advisor_id IS NULL)':'';
        $blocks=$s->rows("SELECT b.id,b.advisor_id,b.starts_at,b.ends_at,b.kind,b.label,COALESCE(p.public_name,u.email,'Alle') advisor FROM calendar_blocks b LEFT JOIN users u ON u.id=b.advisor_id LEFT JOIN advisor_profiles p ON p.user_id=u.id WHERE b.organization_id=? AND b.starts_at<? AND b.ends_at>?".$scope.' ORDER BY b.starts_at,b.id LIMIT 1501',$args);
        $hours=$s->rows('SELECT h.advisor_id,h.weekday,h.start_time,h.end_time,COALESCE(p.public_name,u.email) advisor FROM working_hours h JOIN users u ON u.id=h.advisor_id AND u.active=1 LEFT JOIN advisor_profiles p ON p.user_id=u.id WHERE h.organization_id=? AND EXISTS(SELECT 1 FROM user_roles ur JOIN roles r ON r.id=ur.role_id AND r.code=\'advisor\' WHERE ur.user_id=u.id)'.($advisor?' AND h.advisor_id=?':'').' ORDER BY h.weekday,h.start_time',[$s->org,...($advisor?[$advisor]:[])]);
        $sessions=(new SessionWorkspace($s))->events();
        $days=[];
        for($d=$monday;$d<$end;$d=$d->modify('+1 day')){
            $a=PortalStore::utc($d);$b=PortalStore::utc($d->modify('+1 day'));
            $inside=static fn($r)=>$r['starts_at']<$b&&$r['ends_at']>$a;
            $days[]=['date'=>$d,'sessions'=>array_values(array_filter($sessions,fn($r)=>$r['date']===$d->format('Y-m-d')&&(!$advisor||$r['host_id']===$advisor))),'slots'=>array_values(array_filter(array_slice($slots,0,1500),$inside)),'blocks'=>array_values(array_filter(array_slice($blocks,0,1500),$inside)),'hours'=>array_values(array_filter($hours,fn($r)=>(int)$r['weekday']===(int)$d->format('N')))];
        }
        return ['monday'=>$monday,'end'=>$end,'advisor'=>$advisor,'days'=>$days,'truncated'=>count($slots)>1500||count($blocks)>1500];
    }
    public function render(string $date='',int $advisor=0):string {
        $s=$this->s;$w=$this->week($date,$advisor);
        if($date===''){
            $hasEvents=false;foreach($w['days'] as $day)if($day['sessions']||$day['slots']||$day['blocks']){$hasEvents=true;break;}
            if(!$hasEvents){
                $today=(new \DateTimeImmutable('today',new \DateTimeZone($s->organization()['timezone'])))->format('Y-m-d');
                foreach((new SessionWorkspace($s))->events() as $candidate)if($candidate['date']>=$today&&(!in_array($candidate['status'],['Archiviert','Gastgeber inaktiv','Abgesagt'],true))&&(!$w['advisor']||$candidate['host_id']===$w['advisor'])){$w=$this->week($candidate['date'],$advisor);break;}
            }
        }
        $m=$w['monday'];$selected=$w['advisor'];$dayNames=['Mo','Di','Mi','Do','Fr','Sa','So'];
        $options=$s->role('administrator')?[0=>'Alle Gastgeber']+OpenConsultation::hosts($s):V::options(array_values(array_filter($s->advisors(),fn($r)=>(int)$r['id']===$s->actor())));
        $url=static fn(\DateTimeImmutable $d)=>'?page=calendar&amp;week='.$d->format('Y-m-d').'&amp;advisor_filter='.$selected;
        $h='<div class="calendar-toolbar"><a class="button" href="?page=sessions">Monatskalender</a><a class="button" href="'.$url($m->modify('-7 days')).'">← Vorwoche</a><a class="button" href="?page=calendar&amp;week='.(new \DateTimeImmutable('today',$m->getTimezone()))->format('Y-m-d').'&amp;advisor_filter='.$selected.'">Heute</a><a class="button" href="'.$url($m->modify('+7 days')).'">Folgewoche →</a><strong>KW '.V::e($m->format('W / o')).' · '.V::e($m->format('d.m.').'–'.$w['end']->modify('-1 day')->format('d.m.Y')).'</strong></div>';
        $h.='<form method="get" class="form calendar-week-filter"><input type="hidden" name="page" value="calendar">'.V::field('week','Datum in der Woche',$m->format('Y-m-d'),'date').V::select('advisor_filter','Berater',$options,$selected).'<button>Zeigen</button></form>';
        if($w['truncated'])$h.='<p class="notice error">Zu viele Einträge. Bitte einen einzelnen Berater auswählen.</p>';
        $h.='<p class="muted">Lokale Zeitzone: '.V::e($s->organization()['timezone']).' · Arbeitszeit, lokale Termine und Sperren. Externe Live-Verfügbarkeit wird bei der Buchung geprüft, nicht in dieser Wochenübersicht dargestellt.</p><div class="calendar-week">';
        foreach($w['days'] as $i=>$day){
            $d=$day['date'];$h.='<section class="calendar-day'.($d->format('Y-m-d')===(new \DateTimeImmutable('today',$d->getTimezone()))->format('Y-m-d')?' today':'').'"><h3>'.V::e($dayNames[$i].' '.$d->format('d.m.')).'</h3>';
            foreach($day['hours'] as $r)$h.='<div class="calendar-hours">'.V::e(substr($r['start_time'],0,5).'–'.substr($r['end_time'],0,5).' '.$r['advisor']).'</div>';
            foreach($day['sessions'] as $e)$h.='<a class="calendar-event status-session" href="'.SessionWorkspace::link($e,$s).'"><strong>'.V::e($e['start'].'–'.$e['end'].' Uhr').'</strong><div>'.V::e($e['name']).'</div><small>'.V::e($e['host']).'</small>'.V::badge($e['status']).'</a>';
            foreach($day['slots'] as $r)$h.=($s->enabled('appointments')?'<a href="?page=calendar&amp;week='.$m->format('Y-m-d').'&amp;advisor_filter='.$selected.'&amp;slot_edit='.(int)$r['id'].'" class="calendar-event status-'.V::e($r['status']).'">':'<div class="calendar-event status-block">').'<strong>'.V::e($s->display($r['starts_at'])).'</strong><div>'.V::e($r['type_name']).'</div><small>'.V::e($r['advisor']).((int)$r['buffer']?' · +'.(int)$r['buffer'].' Min. Puffer':'').'</small>'.V::badge($r['status']).($s->enabled('appointments')?'</a>':'</div>');
            foreach($day['blocks'] as $r)$h.='<div class="calendar-event status-block"><strong>'.V::e($r['kind']==='external'?'Belegt (manuell)':$r['label']).'</strong><small>'.V::e($s->display($r['starts_at']).' – '.$s->display($r['ends_at'])).'</small><small>'.V::e($r['advisor']).'</small></div>';
            if(!$day['slots']&&!$day['blocks']&&!$day['sessions'])$h.='<p class="muted">Keine Termine oder Sperren</p>';
            $h.='</section>';
        }
        return V::panel('Wochenkalender',$h.'</div>');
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
