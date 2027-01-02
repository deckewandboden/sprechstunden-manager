<?php
declare(strict_types=1);
namespace SprechstundenManager;
require_once __DIR__.'/CalendarInvitation.php';
require_once __DIR__.'/MailMessage.php';
require_once __DIR__.'/SmtpProbe.php';
require_once __DIR__.'/MailTemplates.php';
/** Render-only web queue; approved SMTP delivery is a separate CLI worker. */
final class DeliveryQueue {
    const KINDS=['confirmation','reminder','advisor_reminder','reschedule','cancellation'];
    public function __construct(private PortalStore $s){}
    public static function identity(PortalStore $s,int $booking):string {
        $row=$s->one('SELECT uid FROM booking_calendar_identity WHERE booking_id=?',[$booking]);
        if($row)return $row['uid'];
        $uid=bin2hex(random_bytes(32));
        $s->run('INSERT INTO booking_calendar_identity(booking_id,uid) VALUES(?,?)',[$booking,$uid]);return $uid;
    }
    /** Caller holds the transaction lock. Reset only the same booking/kind, never duplicate. */
    public static function enqueue(PortalStore $s,int $booking,string $kind,string $due):void {
        if(!in_array($kind,self::KINDS,true))throw new \InvalidArgumentException('Ungültiger Job.');
        $s->run("INSERT INTO delivery_jobs(organization_id,booking_id,kind,due_at) VALUES(?,?,?,?) ON DUPLICATE KEY UPDATE due_at=VALUES(due_at),state='pending',processed_at=NULL,generation=generation+1",[$s->org,$booking,$kind,$due]);
        $s->run('DELETE a FROM delivery_attempts a JOIN delivery_jobs j ON j.id=a.job_id WHERE j.organization_id=? AND j.booking_id=? AND j.kind=?',[$s->org,$booking,$kind]);
    }
    public static function scheduleReminders(PortalStore $s,int $booking,array $policy,int $start,?array $details,bool $explicitChange=false):void {
        $minutes=$details['reminder_minutes']??null;
        $due=$minutes===null?BookingPolicy::reminderDue($policy,$start,time()):((int)$minutes===0?null:gmdate('Y-m-d H:i:s',max(time(),$start-(int)$minutes*60)));
        // Editing the reminder during a module pause must invalidate the old
        // schedule. A new explicit choice may restore cancelled reminders, but
        // never introduce a recipient or repeat a processed job while paused.
        $paused=!$s->enabled('reminders');
        foreach(['reminder','advisor_reminder'] as $kind){
            if($paused){
                $existing=$s->one("SELECT state FROM delivery_jobs WHERE organization_id=? AND booking_id=? AND kind=?",[$s->org,$booking,$kind]);
                if(!$existing||($existing['state']!=='pending'&&(!$explicitChange||$existing['state']!=='cancelled')))continue;
            }
            if($due!==null&&($kind==='reminder'||!empty($details['advisor_reminder'])))self::enqueue($s,$booking,$kind,$due);
            else $s->run("UPDATE delivery_jobs SET state='cancelled' WHERE organization_id=? AND booking_id=? AND kind=? AND state='pending'",[$s->org,$booking,$kind]);
        }
    }
    public static function changed(PortalStore $s,int $booking,string $start,bool $explicitChange=false):void {
        $s->run("UPDATE delivery_jobs SET state='cancelled' WHERE organization_id=? AND booking_id=? AND kind='confirmation' AND state='pending'",[$s->org,$booking]);
        if(!$s->enabled('reminders')){
            $s->run("UPDATE delivery_jobs SET state='cancelled' WHERE organization_id=? AND booking_id=? AND kind='reschedule' AND state='pending'",[$s->org,$booking]);
        }else self::enqueue($s,$booking,'reschedule',gmdate('Y-m-d H:i:s'));
        $type=$s->one('SELECT sl.type_id,d.reminder_minutes,d.advisor_reminder FROM bookings b JOIN consultation_slots sl ON sl.id=b.slot_id LEFT JOIN booking_details d ON d.booking_id=b.id WHERE sl.organization_id=? AND b.id=?',[$s->org,$booking]);
        if(!$type)throw new \InvalidArgumentException('Buchung fehlt.');
        self::scheduleReminders($s,$booking,(new BookingPolicy($s))->get((int)$type['type_id']),PortalStore::fromUtc($start)->getTimestamp(),$type,$explicitChange);
    }
    public static function cancelled(PortalStore $s,int $booking):void {
        $s->run("UPDATE delivery_jobs SET state='cancelled' WHERE organization_id=? AND booking_id=? AND state='pending'",[$s->org,$booking]);
        if($s->enabled('reminders'))self::enqueue($s,$booking,'cancellation',gmdate('Y-m-d H:i:s'));
    }
    private function job(int $id):array {
        $s=$this->s;
        return $s->one('SELECT j.id,j.booking_id,j.kind,j.state,j.due_at,b.slot_id,s.advisor_id,s.starts_at,s.ends_at,s.status,COALESCE(bd.topic_name,t.name) type_name,c.email,c.display_name,u.email advisor_email,u.active advisor_active,COALESCE(p.public_name,\'Beratungsteam\') advisor_name,((SELECT COUNT(*) FROM slot_revisions h WHERE h.slot_id=s.id)+COALESCE((SELECT SUM(revision_offset) FROM booking_self_changes x WHERE x.booking_id=b.id),0)) revision FROM delivery_jobs j JOIN bookings b ON b.id=j.booking_id JOIN consultation_slots s ON s.id=b.slot_id AND s.organization_id=j.organization_id JOIN consultation_types t ON t.id=s.type_id AND t.organization_id=s.organization_id JOIN contacts c ON c.id=b.contact_id AND c.organization_id=s.organization_id JOIN users u ON u.id=s.advisor_id AND u.organization_id=s.organization_id LEFT JOIN booking_details bd ON bd.booking_id=b.id LEFT JOIN advisor_profiles p ON p.user_id=s.advisor_id AND p.published=1 WHERE j.organization_id=? AND j.id=?',[$s->org,$id])??throw new \InvalidArgumentException('Job nicht verfügbar.');
    }
    private function render(array $r):MailMessage {
        $s=$this->s;$kind=$r['kind'];if(!in_array($kind,self::KINDS,true))throw new \InvalidArgumentException('Jobart fehlt.');
        $uid=self::identity($s,(int)$r['booking_id']);
        $link=$kind==='cancellation'?'':BookingGraphSync::link($s,(int)$r['booking_id']);
        $graphCancellation=$kind==='cancellation'&&(bool)$s->one('SELECT booking_id FROM booking_graph_events WHERE organization_id=? AND booking_id=? AND event_id IS NOT NULL',[$s->org,$r['booking_id']]);
        return $this->renderMessage($r,$uid,$link,$graphCancellation);
    }
    /** The same message composition is used for actual jobs and synthetic template previews. */
    private function renderMessage(array $r,string $uid,string $link,bool $graphCancellation=false):MailMessage {
        $s=$this->s;$kind=$r['kind'];if(!in_array($kind,self::KINDS,true))throw new \InvalidArgumentException('Jobart fehlt.');
        $org=$s->organization();$tz=$org['timezone'];$when=$s->display($r['starts_at']).' – '.$s->display($r['ends_at']).' ('.$tz.')';
        $subject=match($kind){'confirmation'=>'Terminbestätigung','reminder','advisor_reminder'=>'Terminerinnerung','reschedule'=>'Terminänderung','cancellation'=>'Terminabsage'};
        $text=$subject."\n\nTermin: ".$r['type_name']."\nZeit: ".$when."\nBeratung: ".$r['advisor_name']."\nOrganisation: ".$org['name']."\n";
        // Never include private cancellation notes or private advisor email addresses.
        if($kind==='advisor_reminder'){
            if(!$r['advisor_active'])throw new \InvalidArgumentException('Berater nicht verfügbar.');
            $text.="Kontakt: ".$r['display_name']."\n";
            if($link!=='')$text.="Microsoft Teams: ".$link."\n";
            return (new MailTemplates($s))->apply($kind,new MailMessage($r['advisor_email'],$subject,$text));
        }
        if($graphCancellation)return (new MailTemplates($s))->apply($kind,new MailMessage($r['email'],$subject,$text));
        if($link!=='')return (new MailTemplates($s))->apply($kind,new MailMessage($r['email'],$subject,$text."\nMicrosoft Teams: ".$link."\n"));
        $ics=CalendarInvitation::ics($uid,(int)$r['revision'],$r['type_name'],PortalStore::fromUtc($r['starts_at']),PortalStore::fromUtc($r['ends_at']),$kind==='cancellation');
        return (new MailTemplates($s))->apply($kind,new MailMessage($r['email'],$subject,$text,$ics));
    }
    public function previewTemplate(string $kind,bool $teams=true):MailMessage {
        $this->s->requireRole('administrator');
        if(!in_array($kind,self::KINDS,true))throw new \InvalidArgumentException('Unerlaubte Vorschau.');
        $zone=new \DateTimeZone($this->s->organization()['timezone']);
        $start=new \DateTimeImmutable('2030-01-07 11:00',$zone);
        $fixture=['kind'=>$kind,'starts_at'=>PortalStore::utc($start),'ends_at'=>PortalStore::utc($start->modify('+30 minutes')),'type_name'=>'Beispiel-Beratungsthema','advisor_name'=>'Beispiel-Berater','advisor_active'=>true,'display_name'=>'Beispiel-Teilnehmer','email'=>'teilnehmer@example.invalid','advisor_email'=>'berater@example.invalid','revision'=>0];
        return $this->renderMessage($fixture,str_repeat('a',64),$teams&&$kind!=='cancellation'?'https://example.invalid/teams-beispiel/':'',$teams&&$kind==='cancellation');
    }
    public function preview(int $id):MailMessage {
        $s=$this->s;$s->requireRole('administrator');$s->requireModule('reminders');
        return $s->transaction(function()use($s,$id){$s->requireModule('reminders');return $this->render($this->job($id));});
    }
    /** A bounded batch with deterministic backoff; exceptions never expose message data. */
    public function process(int $limit=100,?callable $fixtureRenderer=null):int {
        $s=$this->s;$s->requireModule('reminders');
        if($s->user)$s->requireRole('administrator');
        if($limit<1||$limit>100)throw new \InvalidArgumentException('Ungültige Jobanzahl.');
        return $s->transaction(function()use($s,$limit,$fixtureRenderer){
            $s->requireModule('reminders');
            if($s->smtpDispatchConfigured())throw new PortalDenied('Testverarbeitung bei aktiviertem SMTP-Versand gesperrt.');
            $s->run("UPDATE delivery_jobs j JOIN bookings b ON b.id=j.booking_id JOIN consultation_slots sl ON sl.id=b.slot_id SET j.state='cancelled' WHERE j.organization_id=? AND j.state='pending' AND ((j.kind<>'cancellation' AND (sl.status<>'booked' OR sl.starts_at<=UTC_TIMESTAMP())) OR (j.kind='cancellation' AND sl.status<>'cancelled'))",[$s->org]);
            $jobs=$s->rows("SELECT j.id,COALESCE(a.attempts,0) attempts FROM delivery_jobs j LEFT JOIN delivery_attempts a ON a.job_id=j.id LEFT JOIN delivery_transmissions d ON d.job_id=j.id AND d.generation=j.generation WHERE d.job_id IS NULL AND j.organization_id=? AND j.state='pending' AND j.due_at<=UTC_TIMESTAMP() AND (a.result IS NULL OR (a.result='retry' AND a.next_attempt_at<=UTC_TIMESTAMP())) ORDER BY j.due_at,j.id LIMIT ".$limit,[$s->org]);
            $n=0;
            foreach($jobs as $job){
                $id=(int)$job['id'];$attempt=(int)$job['attempts']+1;
                try{
                    $message=$this->render($this->job($id));
                    // Fixture hook for CI only, not an SMTP channel; web/cron never passes a callback.
                    if($fixtureRenderer!==null)$fixtureRenderer($message);
                    $bytes=strlen($message->mime('stage@example.invalid',hash('sha256','test:'.$id)));
                    $s->run("INSERT INTO delivery_attempts(job_id,attempts,result,rendered_bytes) VALUES(?,?,'prepared',?) ON DUPLICATE KEY UPDATE attempts=VALUES(attempts),result='prepared',rendered_bytes=VALUES(rendered_bytes),error_code=NULL,next_attempt_at=NULL,updated_at=UTC_TIMESTAMP()",[$id,$attempt,$bytes]);
                    $s->run("UPDATE delivery_jobs SET state='test_processed',processed_at=UTC_TIMESTAMP() WHERE id=?",[$id]);$n++;
                }catch(\Throwable){
                    $result=$attempt>=3?'failed':'retry';$next=$result==='retry'?gmdate('Y-m-d H:i:s',time()+60*(2**($attempt-1))):null;
                    $s->run("INSERT INTO delivery_attempts(job_id,attempts,result,next_attempt_at,error_code) VALUES(?,?,?,?,'render_failed') ON DUPLICATE KEY UPDATE attempts=VALUES(attempts),result=VALUES(result),next_attempt_at=VALUES(next_attempt_at),error_code=VALUES(error_code),updated_at=UTC_TIMESTAMP()",[$id,$attempt,$result,$next]);
                    $s->audit('job.'.$result,'delivery_job',$id);
                }
            }
            if($n)$s->audit('jobs.test_prepared','organization',$s->org);return $n;
        });
    }
    /** Claim is durable before network I/O; after an ambiguous acceptance no automatic resend.
     * Only the operator's CLI may enable this path. Old test-processed jobs are never replayed. */
    public function dispatch(array $config,int $limit=20,?callable $connector=null):int {
        $s=$this->s;if(PHP_SAPI!=='cli'||$s->user!==null)throw new PortalDenied('Nur interner Versanddienst.');
        if($limit<1||$limit>100)throw new \InvalidArgumentException('Ungültige Jobanzahl.');
        if(!SmtpProbe::deliverySettings($config)||!$s->enabled('reminders'))return 0;
        $sent=0;
        for($i=0;$i<$limit;$i++){
            $job=$s->transaction(function()use($s){
                $s->requireModule('reminders');
                $s->run("UPDATE delivery_jobs j JOIN bookings b ON b.id=j.booking_id JOIN consultation_slots sl ON sl.id=b.slot_id SET j.state='cancelled' WHERE j.organization_id=? AND j.state='pending' AND ((j.kind<>'cancellation' AND (sl.status<>'booked' OR sl.starts_at<=UTC_TIMESTAMP())) OR (j.kind='cancellation' AND sl.status<>'cancelled'))",[$s->org]);
                // A crashed sender must be reconciled, not automatically retried.
                $s->run("UPDATE delivery_transmissions d JOIN delivery_jobs j ON j.id=d.job_id SET d.state='unknown',d.error_code='acceptance_unknown',d.updated_at=UTC_TIMESTAMP() WHERE j.organization_id=? AND d.state='sending' AND d.updated_at<DATE_SUB(UTC_TIMESTAMP(),INTERVAL 10 MINUTE)",[$s->org]);
                $r=$s->one("SELECT j.id,j.generation,COALESCE(d.attempts,0) attempts FROM delivery_jobs j LEFT JOIN delivery_transmissions d ON d.job_id=j.id AND d.generation=j.generation WHERE j.organization_id=? AND j.state='pending' AND j.due_at<=UTC_TIMESTAMP() AND (d.job_id IS NULL OR (d.state='retry' AND d.next_attempt_at<=UTC_TIMESTAMP())) ORDER BY j.due_at,j.id LIMIT 1",[$s->org]);
                if(!$r)return null;
                $s->run("INSERT INTO delivery_transmissions(job_id,generation,state,attempts) VALUES(?,?,'sending',1) ON DUPLICATE KEY UPDATE state='sending',attempts=attempts+1,next_attempt_at=NULL,error_code=NULL,updated_at=UTC_TIMESTAMP()",[$r['id'],$r['generation']]);return $r;
            });
            if(!$job)break;
            $id=(int)$job['id'];$gen=(int)$job['generation'];$attempt=(int)$job['attempts']+1;
            $ok=$s->transaction(function()use($s,$id,$gen,$attempt,$config,$connector){
                $mark=function(string $state,?string $code=null,?string $next=null)use($s,$id,$gen){$s->run('UPDATE delivery_transmissions SET state=?,error_code=?,next_attempt_at=?,updated_at=UTC_TIMESTAMP() WHERE job_id=? AND generation=?',[$state,$code,$next,$id,$gen]);};
                $current=$s->one('SELECT generation,state FROM delivery_jobs WHERE organization_id=? AND id=?',[$s->org,$id]);
                if(!$s->enabled('reminders')||!$current||(int)$current['generation']!==$gen||$current['state']!=='pending'){$mark('superseded');return false;}
                try{
                    $latest=$s->privateConfig();
                    if($latest!==null&&($latest['smtp_delivery']??null)!==($config['smtp_delivery']??null)){$mark('retry','configuration_changed',gmdate('Y-m-d H:i:s',time()+60));return false;}
                    if($latest!==null&&($latest['mode']??null)!==($config['mode']??null)){$mark('retry','configuration_changed',gmdate('Y-m-d H:i:s',time()+60));return false;}
                    $r=$this->job($id);if(($r['kind']==='cancellation'&&$r['status']!=='cancelled')||($r['kind']!=='cancellation'&&($r['status']!=='booked'||$r['starts_at']<=gmdate('Y-m-d H:i:s')))){$mark('superseded');return false;}
                    if($r['kind']!=='cancellation'&&BookingGraphSync::configuredFor($s,(int)$r['advisor_id'],$r['email'])&&BookingGraphSync::link($s,(int)$r['booking_id'])===''){$mark('retry','teams_link_pending',gmdate('Y-m-d H:i:s',time()+300));return false;}
                    (new PersonalMail($s,new MailOAuth(),$connector===null?null:\Closure::fromCallable($connector)))->deliver($config,$r['kind']==='advisor_reminder'?0:(int)$r['advisor_id'],$this->render($r),hash('sha256',self::identity($s,(int)$r['booking_id']).':'.$r['kind'].':'.$gen));
                    $mark('sent');$s->run('UPDATE delivery_jobs SET processed_at=UTC_TIMESTAMP() WHERE id=? AND generation=?',[$id,$gen]);$s->audit('job.smtp_accepted','delivery_job',$id);return true;
                }catch(SmtpFailure $e){
                    $code=$e->getMessage();$unknown=$code==='acceptance_unknown';$retry=!$unknown&&$attempt<3&&in_array($code,['connection_failed','response_unavailable','write_failed','command_rejected_421','command_rejected_450','command_rejected_451','command_rejected_452'],true);
                    $mark($unknown?'unknown':($retry?'retry':'failed'),preg_match('/^[a-z0-9_]{1,40}$/D',$code)?$code:'smtp_failed',$retry?gmdate('Y-m-d H:i:s',time()+60*(2**($attempt-1))):null);return false;
                }catch(\Throwable){$mark('unknown','dispatch_unverified');return false;}
            });if($ok)$sent++;
        }return $sent;
    }
    public function retry(int $id):void {
        $s=$this->s;$s->requireRole('administrator');$s->requireModule('reminders');
        $s->transaction(function()use($s,$id){
            $s->requireModule('reminders');$j=$this->job($id);if($j['state']!=='pending'||!$s->one("SELECT job_id FROM delivery_attempts WHERE job_id=? AND result='failed'",[$id]))throw new \InvalidArgumentException('Nur fehlgeschlagene Testjobs wiederholen.');
            $s->run("DELETE FROM delivery_attempts WHERE job_id=?",[$id]);$s->audit('job.retry_requested','delivery_job',$id);
        });
    }
}
