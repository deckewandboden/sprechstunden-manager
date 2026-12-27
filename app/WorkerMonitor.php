<?php
declare(strict_types=1);
namespace SprechstundenManager;
require_once __DIR__.'/PortalStore.php';
require_once __DIR__.'/PortalView.php';
require_once __DIR__.'/PortalTablePage.php';
use SprechstundenManager\PortalView as V;
/** Operational telemetry, independent of delivery attempt state; never describes render counts as sends. */
final class WorkerMonitor {
    public function __construct(private PortalStore $s){}
    public function run(string $source,?callable $fixture=null):int {
        $s=$this->s;
        if(!in_array($source,['cron','manual'],true))throw new \InvalidArgumentException('Ungültiger Lauf.');
        if($source==='manual'){$s->requireRole('administrator');$s->requireModule('reminders');if($s->smtpDispatchConfigured())throw new PortalDenied('Testverarbeitung bei aktiviertem SMTP-Versand gesperrt.');}
        if($source==='cron'&&(PHP_SAPI!=='cli'||$s->user!==null))throw new PortalDenied('Cron nur im Betreiberprozess.');
        $s->run('INSERT INTO worker_runs(organization_id,actor_id,source) VALUES(?,?,?)',[$s->org,$s->actor()?:null,$source]);$id=$s->id();
        try{
            $enabled=$s->enabled('reminders');$n=0;
            if($enabled)$n=$fixture===null?$s->processJobs():$fixture();
            if(!is_int($n)||$n<0||$n>100)throw new \RuntimeException('Unexpected worker result');
            $s->run('UPDATE worker_runs SET status=?,prepared_count=?,finished_at=UTC_TIMESTAMP() WHERE id=? AND organization_id=?',[$enabled?'completed':'disabled',$n,$id,$s->org]);
            if($source==='cron'){
                $s->run('DELETE FROM login_limits WHERE window_start<?',[time()-86400]);
                $s->run('DELETE FROM worker_runs WHERE organization_id=? AND started_at<DATE_SUB(UTC_TIMESTAMP(),INTERVAL 90 DAY) AND id<>?',[$s->org,$id]);
            }
            return $n;
        }catch(\Throwable $e){
            $s->run("UPDATE worker_runs SET status='failed',finished_at=UTC_TIMESTAMP(),error_code='worker_failed' WHERE id=? AND organization_id=?",[$id,$s->org]);
            throw new \RuntimeException('Verarbeitung nicht abgeschlossen',0,$e);
        }
    }
    // A recent operational snapshot; the UI queries the entire retained history separately.
    public function data():array {
        $s=$this->s;$s->requireRole('administrator');$s->requireModule('reminders');
        $rows=$s->rows('SELECT source,status,started_at,finished_at,prepared_count,error_code FROM worker_runs WHERE organization_id=? ORDER BY id DESC LIMIT 50',[$s->org]);
        $cron=$s->one("SELECT status,started_at,finished_at,prepared_count FROM worker_runs WHERE organization_id=? AND source='cron' ORDER BY id DESC LIMIT 1",[$s->org]);
        $success=$s->one("SELECT finished_at FROM worker_runs WHERE organization_id=? AND source='cron' AND status='completed' ORDER BY id DESC LIMIT 1",[$s->org]);
        $counts=$s->one("SELECT COUNT(*) all_jobs,COALESCE(SUM(j.state='pending' AND d.job_id IS NULL AND a.result IS NULL AND j.due_at<=UTC_TIMESTAMP()),0) due_now,COALESCE(SUM(j.state='pending' AND d.job_id IS NULL AND a.result='retry'),0) retrying,COALESCE(SUM(j.state='pending' AND d.job_id IS NULL AND a.result='failed'),0) failed,COALESCE(SUM(j.state='test_processed'),0) prepared,COALESCE(SUM(j.state='cancelled'),0) cancelled,COALESCE(SUM(d.state='sent'),0) sent,COALESCE(SUM(d.state='unknown'),0) unknown,COALESCE(SUM(d.state='failed'),0) dispatch_failed FROM delivery_jobs j LEFT JOIN delivery_attempts a ON a.job_id=j.id LEFT JOIN delivery_transmissions d ON d.job_id=j.id AND d.generation=j.generation WHERE j.organization_id=?",[$s->org]);
        return ['runs'=>$rows,'last_cron'=>$cron,'last_completed'=>$success,'queue'=>array_map('intval',$counts)];
    }
    public static function cronIssue(?array $cron,int $now):?string {
        if(!$cron)return 'Noch kein Cron-Aufruf beobachtet. Cron-Einrichtung prüfen.';
        if($cron['status']==='failed')return 'Der letzte Cron-Lauf ist fehlgeschlagen. Cron-Prozess prüfen.';
        if($cron['status']==='running')return PortalStore::fromUtc($cron['started_at'])->getTimestamp()<$now-900?'Ein Lauf ist seit mehr als 15 Minuten nicht abgeschlossen. Cron-Prozess prüfen.':null;
        $finished=$cron['finished_at']??$cron['started_at'];
        if(PortalStore::fromUtc($finished)->getTimestamp()<$now-900)return 'Seit mehr als 15 Minuten kein abgeschlossener Cron-Aufruf. Cron-Prozess prüfen.';
        if($cron['status']==='disabled')return 'Beim letzten Cron-Aufruf war das Modul deaktiviert.';
        return null;
    }
    public function render(array $filters=[]):string {
        $d=$this->data();$s=$this->s;$c=$d['last_cron'];$q=$d['queue'];
        $labels=['running'=>'Läuft','completed'=>'Lauf abgeschlossen','disabled'=>'Modul deaktiviert','failed'=>'Fehlgeschlagen'];
        $issue=self::cronIssue($c,time());
        $h='<p><strong>Letzter Cron-Aufruf:</strong> '.($c?V::e($s->display($c['started_at']).' · '.$labels[$c['status']]):'Noch nicht beobachtet').'</p><p><strong>Letzter abgeschlossener Cron-Lauf:</strong> '.($d['last_completed']?V::e($s->display($d['last_completed']['finished_at'])):'Noch nicht beobachtet').'</p>';
        if($issue!==null)$h.='<p class="notice error" role="status">'.V::e($issue).'</p>';
        $h.='<div class="grid">';foreach(['due_now'=>'Neue fällige Jobs','retrying'=>'Wiederholung geplant','failed'=>'Fehlgeschlagen','prepared'=>'Entwürfe erzeugt','cancelled'=>'Storniert','sent'=>'SMTP angenommen','unknown'=>'Versandstatus unklar','dispatch_failed'=>'SMTP fehlgeschlagen'] as $key=>$label)$h.=V::panel($label,'<div class="metric">'.V::e($q[$key]).'</div>');$h.='</div>';
        $p=new PortalTablePage($s);$zone=CalendarRules::timezone($s->organization()['timezone']);
        $bounds=$s->one('SELECT MIN(started_at) first_at,MAX(GREATEST(started_at,COALESCE(finished_at,started_at))) last_at FROM worker_runs WHERE organization_id=?',[$s->org]);
        $start=$p->localTimestamp('x.started_at',$bounds['first_at'],$bounds['last_at'],$zone);
        $end=$p->localTimestamp('x.finished_at',$bounds['first_at'],$bounds['last_at'],$zone);
        return $p->panel('reminders','worker-runs','Betriebsmonitor (manuelle Testläufe: kein Versand)',['Quelle','Beginn (lokal)','Ende (lokal)','Status','Entwürfe','Fehlercode'],
            'SELECT id,source,status,started_at,finished_at,prepared_count,error_code FROM worker_runs WHERE organization_id=?',
            [$p->labels('x.source',['cron'=>'Cron','manual'=>'Manuell']),'x.started_at','x.finished_at',$p->labels('x.status',$labels),'x.prepared_count','x.error_code'],
            $filters,fn($r)=>[V::e($r['source']==='cron'?'Cron':'Manuell'),V::e($s->display($r['started_at'])),V::e($r['finished_at']?$s->display($r['finished_at']):'–'),V::e($labels[$r['status']]),V::e($r['prepared_count']),V::e($r['error_code'])],
            [0,3],'x.started_at',dateTimezone:$zone,searchColumns:[1=>"DATE_FORMAT($start,'%d.%m.%Y %H:%i')",2=>"DATE_FORMAT($end,'%d.%m.%Y %H:%i')"],routeParams:['monitor'=>'1'],beforeTable:$h);
    }
}
