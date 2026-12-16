<?php
declare(strict_types=1);
namespace SM;
use PDO;
use DateTimeImmutable;
use DateTimeZone;
require_once __DIR__.'/Planning.php';

// All scheduling mutations take the same row lock before validating or writing.
// Conservative per-installation serialization avoids overlapping bookings.
function schedulingTx(PDO $p,callable $fn): mixed {
    return tx($p,function()use($p,$fn){
        // Insert once by installer; lock acquired before any schedule read.
        if(!one($p,"SELECT value FROM sm_settings WHERE name='calendar_lock' FOR UPDATE"))throw new \RuntimeException('Kalender-Sperre fehlt.');
        return $fn();
    });
}
function zone(PDO $p): DateTimeZone {return new DateTimeZone(settings($p)['timezone']??'Europe/Berlin');}
function utc(): DateTimeZone {return new DateTimeZone('UTC');}
function localDateTime(string $date,string $time,DateTimeZone $zone): DateTimeImmutable {
    $s=$date.' '.$time;$d=DateTimeImmutable::createFromFormat('!Y-m-d H:i',$s,$zone);
    if(!$d||$d->format('Y-m-d H:i')!==$s)throw new InputError('Uhrzeit existiert in dieser Zeitzone nicht.');
    // Local time during a backwards clock change may denote two instants.
    foreach([-7200,-3600,-1800,1800,3600,7200] as $delta){
        $other=(new DateTimeImmutable('@'.($d->getTimestamp()+$delta)))->setTimezone($zone);
        if($other->format('Y-m-d H:i')===$s)throw new InputError('Mehrdeutige Uhrzeit wegen Zeitumstellung.');
    }
    return $d;
}
function utcString(DateTimeImmutable $d): string {return $d->setTimezone(utc())->format('Y-m-d H:i:s');}
function localString(PDO $p,string $utc): string {return (new DateTimeImmutable($utc,utc()))->setTimezone(zone($p))->format('d.m.Y · H:i');}
function slotAvailable(PDO $p,int $advisor,string $start,string $end,int $skipSession=0,int $skipBooking=0): bool {
    if($end<=$start)return false;
    try{counselor($p,$advisor);}catch(InputError){return false;}
    $tz=zone($p);$a=(new DateTimeImmutable($start,utc()))->setTimezone($tz);$b=(new DateTimeImmutable($end,utc()))->setTimezone($tz);
    $day=$a->format('Y-m-d');if($day!==$b->format('Y-m-d'))return false;
    if(periodBlocks($p,$day))return false;
    if(one($p,'SELECT id FROM sm_absences WHERE user_id=? AND starts<=? AND ends>=?',[$advisor,$day,$day]))return false;
    $w=effectiveWorktime($p,$advisor,(int)$a->format('N'));
    if(!$w)return false;
    $at=$a->format('H:i:s');$bt=$b->format('H:i:s');
    if($at<$w['starts']||$bt>$w['ends'])return false;
    if($w['pause_start']!==null&&$at<$w['pause_end']&&$bt>$w['pause_start'])return false;
    if(one($p,"SELECT id FROM sm_sessions WHERE advisor_id=? AND status='scheduled' AND id<>? AND starts_at<? AND ends_at>?",[$advisor,$skipSession,$end,$start]))return false;
    if(one($p,"SELECT id FROM sm_bookings WHERE advisor_id=? AND status<>'cancelled' AND id<>? AND starts_at<? AND ends_at>?",[$advisor,$skipBooking,$end,$start]))return false;
    return true;
}
function slots(PDO $p,array $topic,string $day): array {
    $tz=zone($p);$now=new DateTimeImmutable('now',$tz);$today=$now->format('Y-m-d');$last=$now->modify('+90 days')->format('Y-m-d');
    if($day<$today||$day>$last)return [];
    $who=effectiveAdvisor($p,(int)$topic['advisor_id'],$day);if(!$who||periodBlocks($p,$day))return [];
    $start=localDateTime($day,'00:00',$tz);$w=effectiveWorktime($p,$who,(int)$start->format('N'));if(!$w)return [];
    $result=[];$d=localDateTime($day,substr($w['starts'],0,5),$tz);$stop=localDateTime($day,substr($w['ends'],0,5),$tz);
    $busy=graphAvailability($p,$who,utcString($d),utcString($stop));
    for($i=0;$d<$stop&&$i<96;$i++,$d=$d->modify('+15 minutes')){
        $end=$d->modify('+'.(int)$topic['duration'].' minutes');
        if($d<=$now->modify('+30 minutes')||$end>$stop)continue;
        if(!graphOverlaps($busy,utcString($d),utcString($end))&&slotAvailable($p,$who,utcString($d),utcString($end)))$result[]=$d->format('H:i');
    }return $result;
}
function advisorHasFuture(PDO $p,int $id): bool {
    return (int)scalar($p,"SELECT (SELECT COUNT(*) FROM sm_sessions WHERE advisor_id=? AND ends_at>UTC_TIMESTAMP() AND status='scheduled')+(SELECT COUNT(*) FROM sm_bookings WHERE advisor_id=? AND ends_at>UTC_TIMESTAMP() AND status<>'cancelled')",[$id,$id])>0;
}
function saveWorktime(PDO $p,array $u,array $a): void {
    needModule($p,'calendar');needWrite($u);$id=integer($a,'user_id');own($u,$id);counselor($p,$id);
    $weekday=integer($a,'weekday',1,7);$start=clock($a,'starts');$end=clock($a,'ends');
    $pa=text($a,'pause_start',5,false);$pb=text($a,'pause_end',5,false);
    if($end<=$start||(($pa==='')!==($pb==='')))throw new InputError('Arbeitszeiten oder Pause ungültig.');
    if($pa!==''){$pa=clock($a,'pause_start');$pb=clock($a,'pause_end');if($pa<$start||$pb>$end||$pb<=$pa)throw new InputError('Pause außerhalb der Arbeitszeit.');}
    schedulingTx($p,function()use($p,$u,$id,$weekday,$start,$end,$pa,$pb){
        initIndividual($p,$id);
        run($p,'INSERT INTO sm_worktime(user_id,weekday,starts,ends,pause_start,pause_end) VALUES(?,?,?,?,?,?) ON DUPLICATE KEY UPDATE starts=VALUES(starts),ends=VALUES(ends),pause_start=VALUES(pause_start),pause_end=VALUES(pause_end)',[$id,$weekday,$start,$end,$pa?:null,$pb?:null]);
        assertExistingSlots($p,$id);audit($p,$u,'worktime',$id,'updated',['weekday'=>$weekday,'start'=>$start,'end'=>$end]);
    });
}
function assertExistingSlots(PDO $p,int $id): void {
    foreach(rows($p,"SELECT id,starts_at,ends_at FROM sm_sessions WHERE advisor_id=? AND ends_at>UTC_TIMESTAMP() AND status='scheduled'",[$id]) as $s)
        if(!slotAvailable($p,$id,$s['starts_at'],$s['ends_at'],(int)$s['id']))throw new InputError('Bestehende Sprechstunde betroffen. Bitte zuerst umplanen oder absagen.');
    foreach(rows($p,"SELECT id,starts_at,ends_at FROM sm_bookings WHERE advisor_id=? AND ends_at>UTC_TIMESTAMP() AND status<>'cancelled'",[$id]) as $s)
        if(!slotAvailable($p,$id,$s['starts_at'],$s['ends_at'],0,(int)$s['id']))throw new InputError('Bestehende Beratung betroffen. Bitte zuerst umbuchen oder absagen.');
}
function deleteWorktime(PDO $p,array $u,array $a): void {
    needModule($p,'calendar');needWrite($u);$id=integer($a,'user_id');own($u,$id);$day=integer($a,'weekday',1,7);
    schedulingTx($p,function()use($p,$u,$id,$day){counselor($p,$id);initIndividual($p,$id);run($p,'DELETE FROM sm_worktime WHERE user_id=? AND weekday=?',[$id,$day]);assertExistingSlots($p,$id);audit($p,$u,'worktime',$id,'deleted',['weekday'=>$day]);});
}
function saveAbsence(PDO $p,array $u,array $a): void {
    needModule($p,'calendar');needWrite($u);$id=integer($a,'id',0);$who=integer($a,'user_id');own($u,$who);counselor($p,$who);
    $start=dateValue($a,'starts');$end=dateValue($a,'ends');if($end<$start)throw new InputError('Datumsbereich ungültig.');
    $reason=choice($a,'reason',['holiday','ill','other']);$rep=integer($a,'replacement_id',0);
    if($rep&&!admin($u))throw new Denied('Vertretungszuordnung nur durch Administrator.');
    if($rep&&$rep===$who)throw new InputError('Vertretung muss eine andere Person sein.');if($rep)counselor($p,$rep);
    schedulingTx($p,function()use($p,$u,$id,$who,$start,$end,$reason,$rep,$a){
        counselor($p,$who);if($rep)counselor($p,$rep);
        if(one($p,'SELECT id FROM sm_absences WHERE user_id=? AND id<>? AND starts<=? AND ends>=?',[$who,$id,$end,$start]))throw new InputError('Abwesenheiten dürfen sich nicht überschneiden.');
        if($id){$old=one($p,'SELECT * FROM sm_absences WHERE id=?',[$id]);if(!$old)throw new InputError('Abwesenheit fehlt.');own($u,(int)$old['user_id']);if($old['replacement_id']&&!admin($u))throw new Denied('Abwesenheit mit Vertretung nur durch Administrator ändern.');run($p,'UPDATE sm_absences SET user_id=?,starts=?,ends=?,reason=?,replacement_id=? WHERE id=?',[$who,$start,$end,$reason,$rep?:null,$id]);}
        else{run($p,'INSERT INTO sm_absences(user_id,starts,ends,reason,replacement_id) VALUES(?,?,?,?,?)',[$who,$start,$end,$reason,$rep?:null]);$id=(int)$p->lastInsertId();}
        if(checked($a,'transfer_local')){needAdmin($u);if(!$rep)throw new InputError('Vertretung auswählen.');transferAbsenceLocal($p,$u,$who,$start,$end,$rep);}
        assertExistingSlots($p,$who);audit($p,$u,'absence',$id,'saved',['advisor'=>$who,'starts'=>$start,'ends'=>$end,'replacement'=>$rep]);
    });
}
function deleteAbsence(PDO $p,array $u,int $id): void {needModule($p,'calendar');needWrite($u);schedulingTx($p,function()use($p,$u,$id){$old=one($p,'SELECT * FROM sm_absences WHERE id=?',[$id]);if(!$old)throw new InputError('Abwesenheit fehlt.');own($u,(int)$old['user_id']);run($p,'DELETE FROM sm_absences WHERE id=?',[$id]);audit($p,$u,'absence',$id,'deleted');});}
function saveClosedDay(PDO $p,array $u,array $a): void {
    needAdmin($u);needModule($p,'calendar');$day=dateValue($a,'day');$title=text($a,'title',180);
    schedulingTx($p,function()use($p,$u,$day,$title){run($p,'INSERT INTO sm_closed_days(day,title) VALUES(?,?) ON DUPLICATE KEY UPDATE title=VALUES(title)',[$day,$title]);foreach(rows($p,"SELECT id FROM sm_users WHERE enabled=1 AND role IN ('admin','advisor')") as $a)assertExistingSlots($p,(int)$a['id']);audit($p,$u,'closed_day',null,'saved',['day'=>$day]);});
}
function deleteClosedDay(PDO $p,array $u,array $a): void {needAdmin($u);needModule($p,'calendar');$day=dateValue($a,'day');schedulingTx($p,function()use($p,$u,$day){run($p,'DELETE FROM sm_closed_days WHERE day=?',[$day]);audit($p,$u,'closed_day',null,'deleted',['day'=>$day]);});}
function saveSession(PDO $p,array $u,array $a): int {
    needModule($p,'sessions');needWrite($u);$id=integer($a,'id',0);$type=integer($a,'type_id');$who=integer($a,'advisor_id');own($u,$who);
    $date=dateValue($a,'date');$tz=zone($p);$start=utcString(localDateTime($date,clock($a,'start'),$tz));$end=utcString(localDateTime($date,clock($a,'end'),$tz));
    if($end<=$start||$start<=gmdate('Y-m-d H:i:s'))throw new InputError('Bitte zukünftigen Zeitraum wählen.');
    $link=httpsUrl($a,'join_url',false,1000);$loc=text($a,'location',255,false);
    return schedulingTx($p,function()use($p,$u,$id,$type,$who,$start,$end,$link,$loc){
        if(!one($p,'SELECT id FROM sm_types WHERE id=? AND enabled=1',[$type]))throw new InputError('Sprechstundentyp nicht aktiv.');
        if($id){$old=one($p,'SELECT * FROM sm_sessions WHERE id=?',[$id]);if(!$old)throw new InputError('Termin fehlt.');own($u,(int)$old['advisor_id']);if($old['status']==='cancelled')throw new InputError('Abgesagten Termin neu anlegen.');}
        if(!slotAvailable($p,$who,$start,$end,$id))throw new InputError('Zeitraum nicht verfügbar. Arbeitszeiten, Pausen, Abwesenheiten und Termine prüfen.');
        if($id)run($p,'UPDATE sm_sessions SET type_id=?,advisor_id=?,starts_at=?,ends_at=?,join_url=?,location=? WHERE id=?',[$type,$who,$start,$end,$link,$loc,$id]);
        else{run($p,'INSERT INTO sm_sessions(type_id,advisor_id,starts_at,ends_at,join_url,location) VALUES(?,?,?,?,?,?)',[$type,$who,$start,$end,$link,$loc]);$id=(int)$p->lastInsertId();}
        audit($p,$u,'session',$id,'saved',['advisor'=>$who,'from'=>$start,'to'=>$end]);return $id;
    });
}
function changeSession(PDO $p,array $u,int $id,bool $delete): void {
    needModule($p,'sessions');needWrite($u);
    schedulingTx($p,function()use($p,$u,$id,$delete){
        $s=one($p,'SELECT * FROM sm_sessions WHERE id=?',[$id]);if(!$s)throw new InputError('Termin fehlt.');own($u,(int)$s['advisor_id']);
        if($delete){if($s['status']!=='cancelled'||one($p,'SELECT id FROM sm_questions WHERE session_id=?',[$id]))throw new InputError('Termin zuerst absagen. Verknüpfte Fragen müssen erhalten bleiben.');run($p,'DELETE FROM sm_sessions WHERE id=?',[$id]);}
        else run($p,"UPDATE sm_sessions SET status='cancelled',join_url='' WHERE id=?",[$id]);audit($p,$u,'session',$id,$delete?'deleted':'cancelled');
    });
}
function contactFrom(PDO $p,array $a): int {
    $first=text($a,'first_name',100);$last=text($a,'last_name',100);$company=text($a,'company',180,false);$mail=email($a,'email');
    // Do not allow arbitrary public submissions to overwrite existing contact details.
    run($p,'INSERT INTO sm_contacts(first_name,last_name,company,email) VALUES(?,?,?,?) ON DUPLICATE KEY UPDATE id=LAST_INSERT_ID(id)',[$first,$last,$company,$mail]);
    return (int)$p->lastInsertId();
}
function requestBooking(PDO $p,?array $actor,int $topicId,string $date,string $time,array $a,?int $publicType=null): int {
    needModule($p,'bookings');if($actor)needWrite($actor);
    return schedulingTx($p,function()use($p,$actor,$topicId,$date,$time,$a,$publicType){
        needModule($p,'bookings');
        $topic=one($p,'SELECT * FROM sm_topics WHERE id=? AND enabled=1',[$topicId]);if(!$topic)throw new InputError('Thema nicht verfügbar.');
        $primary=(int)$topic['advisor_id'];$who=effectiveAdvisor($p,$primary,$date);if(!$who)throw new InputError('Termin nicht mehr verfügbar.');if($actor)own($actor,$who);
        if(isset($a['expected_advisor'])&&integer($a,'expected_advisor')!==$who)throw new InputError('Beraterzuordnung hat sich geändert. Bitte Verfügbarkeit erneut prüfen.');
        if($publicType!==null){$pub=publishedPage($p,$publicType);if(!in_array('booking',$pub['modules'],true)||!in_array($topicId,$pub['topic_ids'],true))throw new Denied('Beratungsthema nicht freigegeben.');}
        $tz=zone($p);$d=localDateTime($date,$time,$tz);$end=$d->modify('+'.(int)$topic['duration'].' minutes');$start=utcString($d);$finish=utcString($end);
        if($d<=new DateTimeImmutable('+30 minutes',$tz)||$d>new DateTimeImmutable('+91 days',$tz)||!in_array($time,slots($p,$topic,$date),true)||!slotAvailable($p,$who,$start,$finish))throw new InputError('Termin nicht mehr verfügbar.');
        $contact=contactFrom($p,$a);
        run($p,"INSERT INTO sm_bookings(topic_id,contact_id,advisor_id,starts_at,ends_at,status) VALUES(?,?,?,?,?,'requested')",[$topicId,$contact,$who,$start,$finish]);$id=(int)$p->lastInsertId();audit($p,$actor,'booking',$id,'requested',['advisor'=>$who]);return $id;
    });
}
function cancelBooking(PDO $p,array $u,int $id,bool $delete=false): void {
    needModule($p,'bookings');needWrite($u);
    schedulingTx($p,function()use($p,$u,$id,$delete){
        $b=one($p,'SELECT * FROM sm_bookings WHERE id=?',[$id]);if(!$b)throw new InputError('Buchung fehlt.');own($u,(int)$b['advisor_id']);
        if(in_array($b['sync_status'],['pending','error'],true))throw new InputError('Zuerst externen Vorgang klären.');
        if($delete){
            if($b['status']!=='cancelled')throw new InputError('Bitte zuerst absagen.');
            run($p,'DELETE FROM sm_bookings WHERE id=?',[$id]);
        }elseif($b['sync_status']==='synced'){
            if($b['ends_at']<=gmdate('Y-m-d H:i:s'))throw new InputError('Vergangene Outlook-Termine nicht nachträglich absagen.');
            graphQueue($p,$u,$b,'cancel');return;
        }else run($p,"UPDATE sm_bookings SET status='cancelled',join_url='' WHERE id=?",[$id]);
        audit($p,$u,'booking',$id,$delete?'deleted':'cancelled');
    });
}
function confirmBooking(PDO $p,array $u,int $id): void {
    needModule($p,'bookings');needWrite($u);
    schedulingTx($p,function()use($p,$u,$id){
        $b=one($p,'SELECT * FROM sm_bookings WHERE id=?',[$id]);if(!$b)throw new InputError('Buchung fehlt.');own($u,(int)$b['advisor_id']);
        if($b['status']!=='requested'||$b['sync_status']!=='local'||$b['starts_at']<=gmdate('Y-m-d H:i:s')||!slotAvailable($p,(int)$b['advisor_id'],$b['starts_at'],$b['ends_at'],0,$id))throw new InputError('Termin nicht mehr verfügbar.');
        graphAssertFree($p,(int)$b['advisor_id'],$b['starts_at'],$b['ends_at']);
        if(graphMode($p)==='write'){graphQueue($p,$u,$b,'create');return;}
        run($p,"UPDATE sm_bookings SET status='confirmed' WHERE id=?",[$id]);audit($p,$u,'booking',$id,'confirmed_local');
    });
}
