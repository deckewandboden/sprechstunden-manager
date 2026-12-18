<?php
declare(strict_types=1);
namespace SprechstundenManager;
use SprechstundenManager\PortalView as V;
/** Real open consultation schedules, distinct from bookable appointments. */
final class SessionWorkspace {
    public function __construct(private PortalStore $s){}
    public function events(bool $mine=false):array {
        $s=$this->s;$s->requireModule('consultations');$s->requireRole('administrator','advisor');
        $zone=$s->organization()['timezone'];$out=[];
        foreach($s->rows('SELECT t.id,t.name,l.draft_json,l.published_json FROM consultation_types t JOIN landing_pages l ON l.type_id=t.id WHERE t.organization_id=? AND t.active=1',[$s->org]) as $r){
            $d=json_decode($r['draft_json'],true,16,JSON_THROW_ON_ERROR);$o=$d['open']??null;if(!$o)continue;
            if(($mine||!$s->role('administrator'))&&(int)$o['host']!==$s->actor())continue;
            $host=OpenConsultation::host($s,(int)$o['host'],false);if(!$host)continue;
            $published=$r['published_json']?json_decode($r['published_json'],true,16,JSON_THROW_ON_ERROR):[];
            for($day=new \DateTimeImmutable($o['first'],new \DateTimeZone('UTC'));$day->format('Y-m-d')<=$o['last'];$day=$day->modify('+7 days')){
                $date=$day->format('Y-m-d');if(in_array($date,$o['exceptions'],true))continue;
                $out[]=['id'=>(int)$r['id'],'name'=>$r['name'],'date'=>$date,'start'=>$o['start'],'end'=>$o['end'],'host'=>$host['public_name']?:'Beratungsteam','published'=>isset($published['open'])&&$published['open']===$o];
            }
        }
        usort($out,fn($a,$b)=>[$a['date'],$a['start'],$a['name']]<=>[$b['date'],$b['start'],$b['name']]);return $out;
    }
    public function render(bool $mine=false,string $month=''):string {
        $zone=new \DateTimeZone($this->s->organization()['timezone']);
        if($month==='')$month=(new \DateTimeImmutable('today',$zone))->format('Y-m');
        if(!preg_match('/^\d{4}-(0[1-9]|1[0-2])$/D',$month)||$month<'2000-01'||$month>'2100-12')throw new \InvalidArgumentException('Ungültiger Kalendermonat.');
        $first=new \DateTimeImmutable($month.'-01',$zone);$page=$mine?'my_sessions':'sessions';$events=$this->events($mine);
        $inMonth=array_values(array_filter($events,fn($e)=>str_starts_with($e['date'],$month)));
        $link=fn($d)=>'?page='.$page.'&amp;month='.$d->format('Y-m');
        $nav='<div class="session-month-nav"><a class="button" href="'.$link($first->modify('-1 month')).'">‹</a><strong>'.V::e($first->format('m / Y')).'</strong><a class="button" href="'.$link($first->modify('+1 month')).'">›</a><a class="button" href="?page='.$page.'">Heute</a><form method="get" class="month-picker"><input type="hidden" name="page" value="'.$page.'"><label>Monat <input type="month" name="month" value="'.V::e($month).'"></label><button>Öffnen</button></form></div>';
        $grid='<div class="session-month-grid">';foreach(['Mo','Di','Mi','Do','Fr','Sa','So'] as $day)$grid.='<div class="month-day-name">'.$day.'</div>';
        $cursor=$first->modify('monday this week');$end=$first->modify('last day of this month')->modify('sunday this week');
        for(;$cursor<=$end;$cursor=$cursor->modify('+1 day')){
            $date=$cursor->format('Y-m-d');$grid.='<div class="month-day'.($cursor->format('Y-m')!==$month?' out-month':'').'"><strong>'.$cursor->format('j').'</strong>';
            foreach($inMonth as $e)if($e['date']===$date)$grid.='<div class="month-event"><span>'.V::e($e['start'].'–'.$e['end']).'</span><strong>'.V::e($e['name']).'</strong><small>'.V::e($e['host']).'</small></div>';
            $grid.='</div>';
        }$grid.='</div>';
        $rows=array_map(fn($e)=>[V::e($e['date']),V::e($e['start'].' – '.$e['end']),V::e($e['name']),V::e($e['host']),V::badge($e['published']?'Veröffentlicht':'Entwurf'),$this->s->role('administrator')?'<div class="inline-actions"><a class="button" href="?page=landing&amp;edit='.$e['id'].'">Bearbeiten</a><a class="button" href="?preview='.$e['id'].'">Vorschau</a></div>':'–'],$inMonth);
        return V::panel('Monatskalender',$nav.'<div class="month-scroll">'.$grid.'</div>').V::panel('Sprechstunden im Monat',V::table(['Datum','Uhrzeit','Angebot','Gastgeber','Status','Aktionen'],$rows));
    }
}
