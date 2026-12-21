<?php
declare(strict_types=1);
namespace SprechstundenManager;
use SprechstundenManager\PortalView as V;
/** Open consultation schedules, distinct from bookable appointments. */
final class SessionWorkspace {
    public function __construct(private PortalStore $s){}
    public static function displayDate(string $date):string{return (new \DateTimeImmutable($date))->format('d.m.Y');}
    public static function link(array $e,PortalStore $s):string {
        if($e['status']==='Archiviert'&&$s->role('administrator'))return '?page=types';
        return $s->role('administrator')?'?page=landing&amp;edit='.(int)$e['id'].'#open-session-fields':'?page=my_sessions&amp;month='.substr($e['date'],0,7).'#session-'.(int)$e['id'].'-'.$e['date'].'-'.$e['host_id'].'-'.str_replace(':','',$e['start']);
    }
    public static function table(array $events,PortalStore $s):string{
        $rows=array_map(fn($e)=>[V::e($e['name']),'<span id="session-'.(int)$e['id'].'-'.$e['date'].'-'.$e['host_id'].'-'.str_replace(':','',$e['start']).'">'.V::e(self::displayDate($e['date'])).'</span>',V::e($e['start'].' – '.$e['end'].' Uhr'),V::e($e['host']),V::badge($e['status']),$s->role('administrator')?'<div class="inline-actions"><a class="button" href="'.self::link($e,$s).'">Bearbeiten</a><a class="button" href="?preview='.(int)$e['id'].'" target="_blank" rel="noopener">Vorschau</a></div>':($e['published']?'<a class="button" href="?public='.(int)$e['id'].'" target="_blank" rel="noopener">Landingpage</a>':'–')],$events);
        return V::table(['Sprechstundentyp','Datum','Uhrzeit','Eingeplant','Status','Aktionen'],$rows);
    }
    public function events(bool $mine=false):array {
        $s=$this->s;$s->requireModule('consultations');$s->requireRole('administrator','advisor');
        $out=[];
        foreach($s->rows('SELECT l.id,l.type_id,t.name,t.active,l.draft_json,l.published_json,p.active published_active,p.name published_name FROM landing_page_records l LEFT JOIN consultation_types t ON l.type_id=t.id AND t.organization_id=l.organization_id LEFT JOIN consultation_types p ON p.id=l.published_type_id AND p.organization_id=l.organization_id WHERE l.organization_id=?',[$s->org]) as $r){
            foreach(['published_json','draft_json'] as $source){
                if(empty($r[$source])||($source==='draft_json'&&!$r['type_id']))continue;
                $d=json_decode($r[$source],true,16,JSON_THROW_ON_ERROR);$o=$d['open']??null;if(!$o)continue;
                $owner=(int)$o['host'];
                if(($mine||!$s->role('administrator'))&&$owner!==$s->actor())continue;
                $host=OpenConsultation::host($s,$owner,false);
                $first=OpenConsultation::date($o['first']);$last=OpenConsultation::date($o['last']);
                for($day=new \DateTimeImmutable($first,new \DateTimeZone('UTC'));$day->format('Y-m-d')<=$last;$day=$day->modify('+7 days')){
                    $date=$day->format('Y-m-d');if(in_array($date,$o['exceptions']??[],true))continue;
                    $key=$r['id'].'/'.$owner.'/'.$date.'/'.$o['start'].'/'.$o['end'];
                    if(isset($out[$key]))continue; // Published snapshot takes precedence over identical draft occurrence.
                    $active=$source==='published_json'?$r['published_active']:$r['active'];$published=$source==='published_json'&&(bool)$active&&$host&&!empty($host['published']);
                    $out[$key]=['id'=>(int)$r['id'],'name'=>$d['title']??$r['name'],'date'=>$date,'start'=>$o['start'],'end'=>$o['end'],'host_id'=>$owner,'host'=>($host?($host['public_name']?:'Beratungsteam'):'Gastgeber nicht verfügbar'),'published'=>$published,'status'=>!$active?'Archiviert':(!$host?'Gastgeber inaktiv':($published?'Veröffentlicht':($source==='published_json'?'Profil nicht veröffentlicht':'Entwurf')))];
                }
            }
        }
        $out=array_values($out);usort($out,fn($a,$b)=>[$a['date'],$a['start'],$a['name']]<=>[$b['date'],$b['start'],$b['name']]);return $out;
    }
    public function render(bool $mine=false,string $month='',string $route=''):string {
        $s=$this->s;$zone=new \DateTimeZone($s->organization()['timezone']);$events=$this->events($mine);
        $allMonths=$month==='';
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
        $nav='<div class="session-month-nav"><a class="button" href="'.$link($first->modify('-1 month')).'" aria-label="Vormonat">‹</a><strong>'.$months[(int)$first->format('n')-1].' '.$first->format('Y').'</strong><a class="button" href="'.$link($first->modify('+1 month')).'" aria-label="Folgemonat">›</a><a class="button" href="?page='.$page.'&amp;month='.substr($today,0,7).'">Heute</a><form method="get" class="month-picker"><input type="hidden" name="page" value="'.$page.'"><label>Monat <input type="month" name="month" value="'.V::e($month).'"></label><button>Öffnen</button></form>'.($s->role('administrator')?'<a class="button" href="?page=landing">Sprechstunden planen</a>':'').'</div>';
        $grid='<div class="session-month-grid">';foreach(['Mo','Di','Mi','Do','Fr','Sa','So'] as $day)$grid.='<div class="month-day-name">'.$day.'</div>';
        $cursor=$first->modify('monday this week');$end=$first->modify('last day of this month')->modify('sunday this week');
        for(;$cursor<=$end;$cursor=$cursor->modify('+1 day')){
            $date=$cursor->format('Y-m-d');$grid.='<div class="month-day'.($cursor->format('Y-m')!==$month?' out-month':'').($date===$today?' today':'').'"><strong>'.$cursor->format('j').'</strong>';
            foreach($inMonth as $e)if($e['date']===$date)$grid.='<a class="month-event" href="'.self::link($e,$s).'"><span>'.V::e($e['start'].'–'.$e['end']).'</span><strong>'.V::e($e['name']).'</strong><small>'.V::e($e['host']).' · '.V::e($e['status']).'</small></a>';
            $grid.='</div>';
        }$grid.='</div>';
        if(!$inMonth&&$events){$firstDate=$events[0]['date'];$lastDate=$events[count($events)-1]['date'];$nav.='<div class="panel-actions"><span>Keine Sprechstunden in diesem Monat.</span><a class="button" href="?page='.$page.'&amp;month='.substr($firstDate,0,7).'">Erster hinterlegter Termin</a><a class="button" href="?page='.$page.'&amp;month='.substr($lastDate,0,7).'">Letzter hinterlegter Termin</a></div>';}
        $calendar=V::panel('Monatskalender',$nav.'<div class="month-scroll">'.$grid.'</div>');$list=V::panel($allMonths?'Alle Sprechstunden':'Sprechstunden im Monat',self::table($allMonths?$events:$inMonth,$s),$s->role('administrator')?'<a class="button" href="?page=landing">Sprechstunden planen</a>':'');return $route==='calendar'?$calendar.$list:$list.$calendar;
    }
}
