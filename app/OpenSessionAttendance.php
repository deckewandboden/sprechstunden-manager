<?php
declare(strict_types=1);
namespace SprechstundenManager;
/** Read-only Graph import, permanent local archive and retry state. */
final class StaleAttendanceReport extends \InvalidArgumentException {}
final class OpenSessionAttendance {
    public function __construct(private PortalStore $s){}
    public static function clean(array $report,?array &$missingNames=null):array {
        $out=[];$missingNames=[];
        foreach($report['records'] as $r){
            if(!is_string($r['id']??null)||$r['id']===''||!is_int($r['totalAttendanceInSeconds']??null)||$r['totalAttendanceInSeconds']<0||$r['totalAttendanceInSeconds']>604800)throw new \InvalidArgumentException('Microsoft-Anwesenheitsdatensatz unvollständig.');
            $role=$r['role']??'';if(!is_string($role))throw new \InvalidArgumentException('Ungültige Microsoft-Teilnehmerrolle.');
            $email=$r['emailAddress']??'';if(!is_string($email))throw new \InvalidArgumentException('Ungültige Microsoft-Teilnehmeradresse.');
            $email=strtolower(trim($email));if(strlen($email)>254||!filter_var($email,FILTER_VALIDATE_EMAIL))$email='';
            if(strcasecmp($role,'Organizer')===0||($email!==''&&$email===$report['mailbox']))continue;
            $name=$r['identity']['displayName']??'';if(!is_string($name))$name='';
            $name=mb_substr(trim($name),0,190);
            $key=hash('sha256',$r['id']);
            if($name===''){
                $missingNames[$key]=true;
                $name=$email?:'Nicht identifizierter Gast';
            }
            $intervals=$r['attendanceIntervals']??[];if(!is_array($intervals)||!array_is_list($intervals)||count($intervals)>10000)throw new \InvalidArgumentException('Ungültige Microsoft-Anwesenheitsintervalle.');
            $first=null;$last=null;$cleanIntervals=[];
            foreach($intervals as $interval){
                if(!is_array($interval))throw new \InvalidArgumentException('Ungültiges Microsoft-Anwesenheitsintervall.');
                $join=$interval['joinDateTime']??null;$leave=$interval['leaveDateTime']??null;$duration=$interval['durationInSeconds']??null;
                if(($join!==null&&!is_string($join))||($leave!==null&&!is_string($leave))||!is_int($duration)||$duration<0||$duration>604800)throw new \InvalidArgumentException('Ungültiges Microsoft-Anwesenheitsintervall.');
                $a=$join!==null?PortalStore::utc(GraphAvailability::attendanceTime($join)):null;$b=$leave!==null?PortalStore::utc(GraphAvailability::attendanceTime($leave)):null;
                if($a!==null&&$b!==null&&$b<$a)throw new \InvalidArgumentException('Ungültiges Microsoft-Anwesenheitsintervall.');
                if($a!==null&&($first===null||$a<$first))$first=$a;if($b!==null&&($last===null||$b>$last))$last=$b;
                $cleanIntervals[]=['join'=>$a,'leave'=>$b,'seconds'=>$duration];
            }
            $value=['key'=>$key,'participant'=>$email!==''?hash('sha256',$email):null,'name'=>$name,'email'=>$email?:null,'seconds'=>$r['totalAttendanceInSeconds'],'first'=>$first,'last'=>$last,'intervals'=>self::orderedIntervals($cleanIntervals)];
            if(isset($out[$key])&&$out[$key]!==$value)throw new \InvalidArgumentException('Microsoft liefert widersprüchliche Teilnehmerdaten.');
            $out[$key]=$value;
        }
        return array_values($out);
    }
    /** One consistent definition for reporting, session details and planned automatic meetings. */
    public static function expected(array $cfg):bool{
        return ($cfg['format']??'')!=='onsite'&&(($cfg['meeting_mode']??'manual')==='graph'||PersonalConnections::provider($cfg['link']??'')==='teams');
    }
    /** Keep raw Graph rows unchanged. Display a single participation per identified
     * account and meeting. For multiple connection records, union known time intervals
     * rather than discarding shorter connections or double-counting simultaneous ones.
     * With incomplete interval evidence, the result is a conservative lower bound. */
    public static function summaries(array $rows):array{
        $groups=[];
        foreach($rows as $row){
            $key=$row['participant_key']??('anon:'.$row['record_key']);
            $groups[$key][]=$row;
        }
        $out=[];
        foreach($groups as $g){
            usort($g,fn($a,$b)=>(int)$b['seconds_attended']<=>(int)$a['seconds_attended']?:strcmp($a['record_key'],$b['record_key']));
            $r=$g[0];$r['seconds_attended']=(int)$r['seconds_attended'];$r['duration_lower_bound']=false;
            // A single Teams record can also contain concurrent connections.
            $spans=[];$incomplete=false;$fallback=0;
            foreach($g as $a){
                foreach(['first_join_at','last_leave_at'] as $k){
                    if($a[$k]!==null&&($r[$k]===null||($k==='first_join_at'?$a[$k]<$r[$k]:$a[$k]>$r[$k])))$r[$k]=$a[$k];
                }
                $intervals=json_decode($a['intervals_json']??'null',true);
                $reported=(int)$a['seconds_attended'];
                $valid=is_array($intervals)&&array_is_list($intervals);
                $local=[];$sum=0;
                foreach($valid?$intervals:[] as $i){
                    if(!is_array($i)||!is_string($i['join']??null)||!is_string($i['leave']??null)){$valid=false;continue;}
                    $start=strtotime($i['join'].' UTC');$end=strtotime($i['leave'].' UTC');
                    if($start===false||$end===false||$end<$start){$valid=false;continue;}
                    $local[]=[$start,$end];$sum+=$end-$start;
                }
                $duration=self::coveredSeconds($local);
                if(!$valid||($reported!==$sum&&$reported!==$duration)){
                    // A missing connection may overlap the known ones even
                    // inside a single Teams record. Preserve a lone raw total
                    // when it is the only evidence available.
                    if(count($g)===1){
                        if($local){
                            $r['seconds_attended']=min($reported,$duration);
                            $r['duration_lower_bound']=true;
                        }
                        break;
                    }
                    $incomplete=true;
                    // Contradictory intervals cannot contribute more time than
                    // this record reports. Keep the smaller total as a floor
                    // but do not assume where within those spans it belongs.
                    if($duration>$reported){
                        $fallback=max($fallback,$reported);
                        continue;
                    }
                    // If one record contains simultaneous connections plus
                    // unplaced time, its raw total can count the overlap twice.
                    if(!$local)$fallback=max($fallback,$reported);
                }
                foreach($local as $span)$spans[]=$span;
                if(count($g)===1)$r['seconds_attended']=$duration;
            }
            if(count($g)>1){
                $r['seconds_attended']=max($fallback,self::coveredSeconds($spans));
                $r['duration_lower_bound']=$incomplete;
            }
            $out[]=$r;
        }
        return $out;
    }
    private static function coveredSeconds(array $spans):int{
        usort($spans,fn($a,$b)=>$a[0]<=>$b[0]?:$a[1]<=>$b[1]);
        $seconds=0;$end=null;
        foreach($spans as [$a,$b]){
            $seconds+=max(0,$b-max($a,$end??$a));
            $end=max($b,$end??$b);
        }
        return $seconds;
    }
    /** Retention placeholders have no source interval payload, unlike anonymous Teams guests. */
    public static function redacted(array $row):bool {
        return $row['participant_key']===null&&$row['email']===null&&$row['display_name']==='Anonymisierte Teilnahme'
            &&(int)$row['seconds_attended']===0&&$row['first_join_at']===null&&$row['last_leave_at']===null&&$row['intervals_json']===null;
    }
    public static function redactionNote(int $count):string{
        return $count>0?'<p class="muted">Anonymisierte Teilnahmen: '.$count.'. In der Gesamtzahl enthalten. Namen und Anwesenheitszeiten wurden entfernt. In personenbezogenen CSV-Exporten fehlen diese Teilnahmen.</p>':'';
    }
    public static function minutes(int $seconds,bool $lowerBound=false):string{
        return ($lowerBound?'≥ ':'').(string)($lowerBound?intdiv($seconds,6)/10:round($seconds/60,1));
    }
    private function target(int $id):array{
        $s=$this->s;
        return $s->one("SELECT o.*,p.advisor_id,p.organization_id,p.status,p.config_json FROM open_session_occurrences o JOIN open_session_plans p ON p.id=o.plan_id WHERE p.organization_id=? AND o.id=? AND o.cancelled=0 AND p.status='planned' AND o.ends_at<=UTC_TIMESTAMP()",[$s->org,$id])??throw new \InvalidArgumentException('Nur abgeschlossene, nicht abgesagte Sprechstunden können abgefragt werden.');
    }
    /** Replacing a stored report deletes its previous attendee rows just like explicit
     * deletion. Both actions must respect the same occurrence and participant holds. */
    public function reportHoldReason(int $id):?string{
        $s=$this->s;$this->target($id);
        if(PrivacyRetention::held($s,'attendance',$id))return 'Dieser Anwesenheitsbericht unterliegt einer Löschsperre.';
        if($s->one("SELECT a.record_key FROM open_session_attendees a JOIN contacts c ON c.organization_id=? AND c.email=a.email JOIN privacy_holds h ON h.organization_id=c.organization_id AND h.entity_kind='contact' AND h.entity_id=c.id WHERE a.occurrence_id=? LIMIT 1",[$s->org,$id]))return 'Teilnehmer unterliegt einer Löschsperre.';
        return null;
    }
    private function assertReportMutable(int $id):void{
        if(($reason=$this->reportHoldReason($id))!==null)throw new \InvalidArgumentException($reason);
    }
    private function reimportLocked(int $id):bool{
        return $this->s->one('SELECT occurrence_id FROM privacy_attendance_locked WHERE organization_id=? AND occurrence_id=?',[$this->s->org,$id])!==null;
    }
    private const REIMPORT_PROTECTION='Dieser Bericht wurde datenschutzbedingt bereinigt und darf nicht erneut importiert werden.';
    /** The detail view and write path share the same persisted protection state. */
    private function organizerChanged(int $id,array $r):bool{
        if((OpenSessionPlans::config($r)['meeting_mode']??'manual')!=='graph')return false;
        $event=$this->s->one('SELECT advisor_id,mapping_key FROM open_session_graph_events WHERE organization_id=? AND occurrence_id=?',[$this->s->org,$id]);
        return $event!==null&&((int)$event['advisor_id']!==(int)$r['advisor_id']||
            $event['mapping_key']!==$this->s->graph?->calendarIdentity((int)$r['advisor_id']));
    }
    private const DIFFERENT_ORGANIZER='Die ursprüngliche Microsoft-365-Zuordnung stimmt nicht mehr. Vor dem Abruf das Organisator-Postfach und die App-Zuordnung prüfen.';
    public function refreshBlockedReason(int $id):?string{
        $target=$this->target($id);
        if($this->reimportLocked($id))return self::REIMPORT_PROTECTION;
        if($this->organizerChanged($id,$target))return self::DIFFERENT_ORGANIZER;
        return $this->imported($id)?$this->reportHoldReason($id):null;
    }
    /** Snapshot of the local report, including same-second attendee corrections. */
    public function deletionRevision(int $id):string {
        $s=$this->s;
        $event=$this->target($id);
        $report=$s->one('SELECT * FROM open_session_reports WHERE occurrence_id=?',[$id]);
        if(!$report)throw new StaleAttendanceReport('Der Anwesenheitsbericht ist nicht mehr verfügbar.');
        $hash=hash_init('sha256');
        hash_update($hash,serialize([$s->org,$id,$event['plan_id'],$report]));
        foreach($s->rows('SELECT * FROM open_session_attendees WHERE occurrence_id=? ORDER BY record_key',[$id]) as $row)
            hash_update($hash,serialize($row));
        return hash_final($hash);
    }
    public function delete(int $id,?string $revision=null,?int $plan=null):void{
        $s=$this->s;$s->requireRole('administrator');$s->requireModule('reports');$s->requireModule('consultations');
        $s->transaction(function()use($id,$s,$revision,$plan){
            $event=$this->target($id);$this->assertReportMutable($id);
            if(($plan!==null&&$plan!==(int)$event['plan_id'])||($revision!==null&&!hash_equals($this->deletionRevision($id),$revision)))
                throw new StaleAttendanceReport('Der Anwesenheitsbericht wurde inzwischen geändert. Bitte vor dem Löschen erneut prüfen.');
            if(!$s->one('SELECT occurrence_id FROM open_session_reports WHERE occurrence_id=?',[$id]))throw new \InvalidArgumentException('Kein gespeicherter Anwesenheitsbericht vorhanden.');
            $s->run('DELETE FROM open_session_reports WHERE occurrence_id=?',[$id]);
            $this->mark($id,'deleted');
            $s->audit('open_session.attendance_deleted','open_session_occurrence',$id);
        });
    }
    private function setting(string $key):string {
        return (string)($this->s->one('SELECT setting_value FROM organization_settings WHERE organization_id=? AND setting_key=?',[$this->s->org,$key])['setting_value']??'');
    }
    public function enabled():bool{return preg_match('/^[0-9a-f]{32}$/D',$this->setting('attendance_archive'))===1;}
    private function available():bool{return $this->s->enabled('consultations')&&$this->s->enabled('reports')&&$this->s->enabled('integrations');}
    public function configure(bool $on):void{
        $s=$this->s;$s->requireRole('administrator');$s->requireModule('reports');
        $s->transaction(function()use($on,$s){
            if($on&&(!$this->available()||!$s->graph||$s->graph->configurationError()||!$s->graph->mappingCount()))throw new \InvalidArgumentException('Zuerst Sprechstunden, Auswertungen und Microsoft-Graph-Zugang einrichten.');
            $s->setting('attendance_archive',$on?bin2hex(random_bytes(16)):'0');
            $s->audit($on?'attendance.archive_enabled':'attendance.archive_disabled','organization',$s->org);
        });
    }
    private function state(int $id):array{
        return $this->s->one('SELECT revision,attempts,state,next_attempt_at FROM open_session_attendance_state WHERE occurrence_id=?',[$id])??['revision'=>0,'attempts'=>0,'state'=>'','next_attempt_at'=>null];
    }
    private function mark(int $id,string $state,int $attempts=0,?string $next=null,?string $error=null):void{
        $this->s->run('INSERT INTO open_session_attendance_state(occurrence_id,revision,attempts,state,next_attempt_at,last_attempt_at,error_code) VALUES(?,1,?,?,?,UTC_TIMESTAMP(),?) ON DUPLICATE KEY UPDATE revision=revision+1,attempts=VALUES(attempts),state=VALUES(state),next_attempt_at=VALUES(next_attempt_at),last_attempt_at=VALUES(last_attempt_at),error_code=VALUES(error_code)',[$id,$attempts,$state,$next,$error]);
    }
    private function imported(int $id):bool{return $this->s->one('SELECT occurrence_id FROM open_session_reports WHERE occurrence_id=?',[$id])!==null;}
    private function automaticGuard():void{
        if(PHP_SAPI!=='cli'||$this->s->user!==null)throw new PortalDenied('Nur der interne Archivierungsdienst.');
    }
    /** Take a snapshot before network I/O; check revision, mapping, module and opt-in again before any write. */
    private function prepare(int $id,bool $auto):?array{
        $s=$this->s;
        if(!$this->available()||($auto&&!$this->enabled()))throw new PortalDenied('Archivierung nicht verfügbar.');
        $r=$this->target($id);if($this->reimportLocked($id)){if($auto)return null;throw new \InvalidArgumentException(self::REIMPORT_PROTECTION);}
        if($this->organizerChanged($id,$r))throw new \InvalidArgumentException(self::DIFFERENT_ORGANIZER);
        $cfg=OpenSessionPlans::config($r);$cfg['link']=OpenSessionGraphSync::link($s,$id,$cfg);$state=$this->state($id);
        if($auto&&($state['state']==='deleted'||$this->imported($id)||($state['next_attempt_at']!==null&&$state['next_attempt_at']>gmdate('Y-m-d H:i:s'))))return null;
        // A first import only adds evidence, even for an already held occurrence.
        // Refresh of an existing report would overwrite evidence. prepare() is
        // evaluated again under the organization lock immediately before commit.
        if(!$auto&&$this->imported($id))$this->assertReportMutable($id);
        if(!self::expected($cfg)||$cfg['link']==='')throw new \InvalidArgumentException('Kein Teams-Link für diesen Termin vorhanden.');
        $mapping=$s->graph?->attendanceIdentity((int)$r['advisor_id']);
        if($mapping===null)throw new \InvalidArgumentException('Microsoft Graph oder Entra-Objekt-ID für diesen Gastgeber fehlt.');
        return [$r,$cfg,$state,$mapping,$auto?$this->setting('attendance_archive'):''];
    }
    private function unchanged(int $id,array $snapshot,bool $auto):bool{
        try{return $this->prepare($id,$auto)===$snapshot;}catch(PortalDenied|\InvalidArgumentException){return false;}
    }
    public function fetch(int $id):int{
        $this->s->requireRole('administrator');
        return $this->retrieve($id,false)??0;
    }
    /** Validate the displayed action under the same lock as the preflight snapshot. */
    public function fetchFromForm(int $id,int $plan,string $revision,string $intent):int {
        $this->s->requireRole('administrator');
        return $this->retrieve($id,false,[$plan,$revision,$intent])??0;
    }
    private function retrieve(int $id,bool $auto,?array $displayed=null):?int{
        $s=$this->s;
        $snapshot=$s->transaction(function()use($id,$auto,$displayed){
            $current=$this->prepare($id,$auto);
            if($displayed!==null){
                [$event,,$state]=$current;
                $expected=[(int)$event['plan_id'],(string)$state['revision'],$state['state']==='deleted'?'restore':'fetch'];
                if($displayed!==$expected)throw new StaleAttendanceReport('Der Archivstatus hat sich geändert. Bitte den Bericht prüfen und den Abruf erneut auswählen.');
            }
            return $current;
        });
        if($snapshot===null)return null;
        [$r,$cfg,$state]=$snapshot;
        try{
            $report=$s->graph->attendance((int)$r['advisor_id'],$cfg['link'],PortalStore::fromUtc($r['starts_at']),PortalStore::fromUtc($r['ends_at']));
            $rows=self::clean($report,$missingNames);
        }catch(GraphConnectionError $e){if(!$auto)throw new \InvalidArgumentException($e->getMessage());$this->retry($id,$snapshot,'graph_unavailable');return null;}
        catch(\InvalidArgumentException $e){if(!$auto)throw $e;$this->retry($id,$snapshot,'invalid_data');return null;}
        try{return $s->transaction(function()use($id,$s,$r,$cfg,$report,$rows,$missingNames,$snapshot,$auto){
            if(!$this->unchanged($id,$snapshot,$auto))throw new \InvalidArgumentException('Termin oder Archivierungsstatus wurde zwischenzeitlich geändert. Bitte erneut abrufen.');
            $a=PortalStore::utc($report['start']);$b=PortalStore::utc($report['end']);
            // Occurrences have whole-second boundaries. Round only the exclusive
            // comparison end up, never the archived meeting timestamps.
            $exclusiveEnd=$report['end']->format('u')==='000000'?$b:PortalStore::utc($report['end']->modify('+1 second'));
            foreach($s->rows("SELECT o.id occurrence_id,p.config_json FROM open_session_occurrences o JOIN open_session_plans p ON p.id=o.plan_id WHERE p.organization_id=? AND p.advisor_id=? AND p.status='planned' AND o.cancelled=0 AND o.id<>? AND o.starts_at<? AND o.ends_at>?",[$s->org,$r['advisor_id'],$id,$exclusiveEnd,$a]) as $other)
                if(OpenSessionGraphSync::link($s,(int)$other['occurrence_id'],OpenSessionPlans::config($other))===$cfg['link'])throw new \InvalidArgumentException('Der Bericht überlappt mehrere Termine desselben Teams-Links. Keine automatische Zuordnung.');
            // Keep the last complete snapshot when a refresh loses attendance records.
            $priorRows=$s->rows('SELECT record_key,participant_key,display_name,email,seconds_attended,first_join_at,last_leave_at,intervals_json FROM open_session_attendees WHERE occurrence_id=?',[$id]);
            $priorKeys=array_column($priorRows,'record_key');
            $previous=count($priorKeys);
            if(count($rows)<$previous)throw new \InvalidArgumentException('Der neue Bericht enthält weniger Teilnehmerdaten. Der bisherige Bericht bleibt erhalten.');
            // A larger response may still be incomplete if new records mask missing old ones.
            if($previous&&array_diff($priorKeys,array_column($rows,'key')))
                throw new \InvalidArgumentException('Im neuen Teams-Bericht fehlen bisherige Teilnahmedatensätze. Der gespeicherte Bericht bleibt erhalten.');
            $incoming=array_column($rows,null,'key');
            foreach($priorRows as $prior){
                // A stable attendance-record ID alone cannot establish that the
                // refreshed row still belongs to the same identified person.
                $candidate=$incoming[$prior['record_key']];
                if($prior['participant_key']!==null&&$candidate['participant']!==$prior['participant_key'])
                    throw new \InvalidArgumentException('Die Zuordnung eines Teams-Teilnehmers fehlt oder hat sich geändert. Der bisherige Bericht bleibt erhalten. Bitte den Originalbericht prüfen.');
                // A missing Graph display name is normalized to the mailbox or
                // guest label for a first import. A partial refresh must not
                // replace an existing name or restart the retention clock.
                $previousName=$prior['display_name'];
                if(isset($missingNames[$prior['record_key']])&&is_string($previousName)&&$previousName!==''&&
                    $previousName!==($prior['email']??'Nicht identifizierter Gast')&&
                    $previousName!=='Nicht identifizierter Gast')
                    throw new \InvalidArgumentException('Im neuen Teams-Bericht fehlt ein bisher gespeicherter Anzeigename. Der bisherige Bericht bleibt erhalten.');
                $old=json_decode($prior['intervals_json']??'[]',true,16);
                if(!is_array($old)||!array_is_list($old))throw new \InvalidArgumentException('Gespeicherte Anwesenheitszeiten konnten nicht geprüft werden.');
                $new=$incoming[$prior['record_key']]['intervals'];
                // The same record ID may arrive without some or all of its visit details.
                if(($prior['first_join_at']!==null&&$incoming[$prior['record_key']]['first']===null)||
                    ($prior['last_leave_at']!==null&&$incoming[$prior['record_key']]['last']===null)||
                    count($new)<count($old)||self::distinctTimedVisits($new)<self::distinctTimedVisits($old)||
                    self::timeCoverage($new,'join')<self::timeCoverage($old,'join')||
                    self::timeCoverage($new,'leave')<self::timeCoverage($old,'leave')||
                    self::timeCoverage($new,'both')<self::timeCoverage($old,'both'))
                    throw new \InvalidArgumentException('Im neuen Teams-Bericht fehlen Anwesenheitszeiten. Der gespeicherte Bericht bleibt erhalten.');
            }
            if(count($rows)===$previous&&$this->identicalReport($id,$report['key'],$a,$b,$incoming,$priorRows)){
                // Advance the concurrency token even when there is no report write.
                $this->mark($id,'imported');
                $s->audit('open_session.attendance_checked','open_session_occurrence',$id);
                return count($rows);
            }
            $this->storeReport($id,$report['key'],$a,$b);
            $s->run('DELETE FROM open_session_attendees WHERE occurrence_id=?',[$id]);
            foreach($rows as $p)$s->run('INSERT INTO open_session_attendees(occurrence_id,record_key,participant_key,display_name,email,seconds_attended,first_join_at,last_leave_at,intervals_json) VALUES(?,?,?,?,?,?,?,?,?)',[$id,$p['key'],$p['participant'],$p['name'],$p['email'],$p['seconds'],$p['first'],$p['last'],json_encode($p['intervals'],JSON_THROW_ON_ERROR)]);
            $this->mark($id,'imported');
            $s->audit('open_session.attendance_imported','open_session_occurrence',$id);return count($rows);
        });}catch(\InvalidArgumentException $e){if(!$auto)throw $e;$this->retry($id,$snapshot,'assignment_conflict');return null;}
    }
    /** Graph may reorder intervals on subsequent reads. Preserve multiplicity
     * and compare UTC timestamps and durations, including historical JSON. */
    private static function orderedIntervals(array $intervals):array {
        foreach($intervals as &$interval)if(is_array($interval))ksort($interval,SORT_STRING);
        unset($interval);
        usort($intervals,static fn($a,$b)=>[$a['join']??null,$a['leave']??null,$a['seconds']??null]<=>[$b['join']??null,$b['leave']??null,$b['seconds']??null]);
        return $intervals;
    }
    /** Repeated copies of one visit must not hide the loss of another.
     * Ignore the reported duration here: a revised total is still the same
     * visit when both timestamps coincide. Keep the provider rows intact. */
    private static function distinctTimedVisits(array $visits):int {
        $seen=[];
        foreach($visits as $visit){
            if(!isset($visit['join'],$visit['leave']))continue;
            if(!is_string($visit['join'])||!is_string($visit['leave']))
                throw new \InvalidArgumentException('Gespeicherte Anwesenheitszeiten konnten nicht geprüft werden.');
            $seen[$visit['join']][$visit['leave']]=true;
        }
        $count=0;
        foreach($seen as $ends)$count+=count($ends);
        return $count;
    }
    private static function timeCoverage(array $visits,string $field):int {
        $count=0;
        foreach($visits as $visit){
            if($field==='both'?isset($visit['join'],$visit['leave']):isset($visit[$field]))++$count;
        }
        return $count;
    }
    /** A repeated check of the same data is not a new receipt for retention.
     * Match by provider record key, independent of page and participant order. */
    private function identicalReport(int $id,string $key,string $start,string $end,array $byKey,array $priorRows):bool {
        $old=$this->s->one('SELECT report_key,meeting_start,meeting_end FROM open_session_reports WHERE occurrence_id=?',[$id]);
        if(!$old||$old['report_key']!==$key||$old['meeting_start']!==$start||$old['meeting_end']!==$end)return false;
        foreach($priorRows as $prior){
            $p=$byKey[$prior['record_key']]??null;
            if(!$p||$prior['participant_key']!==$p['participant']||$prior['display_name']!==$p['name']||
               $prior['email']!==$p['email']||(int)$prior['seconds_attended']!==$p['seconds']||
               $prior['first_join_at']!==$p['first']||$prior['last_leave_at']!==$p['last']||
               !is_array($stored=json_decode((string)$prior['intervals_json'],true,16))||!array_is_list($stored)||
               self::orderedIntervals($stored)!==$p['intervals'])return false;
            unset($byKey[$prior['record_key']]);
        }
        return !$byKey;
    }
    /** The organization lock does not serialize two organizations using the same
     * Microsoft tenant. A competing insert must never update the winning report. */
    private function storeReport(int $id,string $key,string $start,string $end):void {
        $s=$this->s;
        $conflict='Der Bericht ist einem anderen Termin zugeordnet oder hat sich geändert. Keine automatische Überschreibung.';
        $existing=$s->one('SELECT report_key FROM open_session_reports WHERE occurrence_id=?',[$id]);
        if($existing){
            if($existing['report_key']!==$key)throw new \InvalidArgumentException($conflict);
            $s->run('UPDATE open_session_reports SET received_at=UTC_TIMESTAMP(),meeting_start=?,meeting_end=? WHERE occurrence_id=? AND report_key=?',[$start,$end,$id,$key]);
            return;
        }
        try{
            $s->run('INSERT INTO open_session_reports(occurrence_id,report_key,received_at,meeting_start,meeting_end) VALUES(?,?,UTC_TIMESTAMP(),?,?)',[$id,$key,$start,$end]);
        }catch(\PDOException $e){
            if((int)($e->errorInfo[1]??0)!==1062)throw $e;
            throw new \InvalidArgumentException($conflict,0,$e);
        }
    }
    private function retry(int $id,array $snapshot,string $code):void{
        $this->s->transaction(function()use($id,$snapshot,$code){
            if(!$this->unchanged($id,$snapshot,true))return;
            $attempts=min(1000000,(int)$snapshot[2]['attempts']+1);
            $minutes=[10,30,60,360,1440][min(4,$attempts-1)];
            $this->mark($id,'retry',$attempts,gmdate('Y-m-d H:i:s',time()+60*$minutes),$code);
        });
    }
    /** Ended meetings with a currently usable join URL, not already stored or privacy-locked.
     * Keep the monitor and worker on the same definition; Graph mode uses the actual synced
     * per-occurrence URL and organizer, never a stale manually entered URL. */
    private const MISSING_REPORTS=" FROM open_session_occurrences o JOIN open_session_plans p ON p.id=o.plan_id LEFT JOIN open_session_reports r ON r.occurrence_id=o.id LEFT JOIN open_session_attendance_state a ON a.occurrence_id=o.id WHERE p.organization_id=? AND p.status='planned' AND o.cancelled=0 AND o.ends_at<=UTC_TIMESTAMP()-INTERVAL 30 MINUTE AND r.occurrence_id IS NULL AND (a.state IS NULL OR a.state<>'deleted') AND NOT EXISTS(SELECT 1 FROM privacy_attendance_locked l WHERE l.organization_id=p.organization_id AND l.occurrence_id=o.id) AND JSON_UNQUOTE(JSON_EXTRACT(p.config_json,'$.format'))<>'onsite' AND ((COALESCE(JSON_UNQUOTE(JSON_EXTRACT(p.config_json,'$.meeting_mode')),'manual')<>'graph' AND LOWER(SUBSTRING_INDEX(SUBSTRING_INDEX(JSON_UNQUOTE(JSON_EXTRACT(p.config_json,'$.link')),'/',3),'/',-1)) IN ('teams.microsoft.com','teams.live.com','teams.cloud.microsoft')) OR (JSON_UNQUOTE(JSON_EXTRACT(p.config_json,'$.meeting_mode'))='graph' AND EXISTS(SELECT 1 FROM open_session_graph_events g WHERE g.occurrence_id=o.id AND g.organization_id=p.organization_id AND g.advisor_id=p.advisor_id AND g.state='synced' AND g.join_url<>'')))";
    /** Filter before the batch limit so obsolete connections cannot starve valid meetings. */
    private function organizerFilter():array {
        $s=$this->s;$parts=[];$args=[];
        foreach($s->rows('SELECT DISTINCT advisor_id FROM open_session_plans WHERE organization_id=?',[$s->org]) as $row){
            $advisor=(int)$row['advisor_id'];
            if($s->graph?->attendanceIdentity($advisor)===null)continue;
            $parts[]="(p.advisor_id=? AND (COALESCE(JSON_UNQUOTE(JSON_EXTRACT(p.config_json,'$.meeting_mode')),'manual')<>'graph' OR EXISTS(SELECT 1 FROM open_session_graph_events ge WHERE ge.organization_id=p.organization_id AND ge.occurrence_id=o.id AND ge.advisor_id=p.advisor_id AND ge.mapping_key=?)))";
            $args[]=$advisor;$args[]=$s->graph->calendarIdentity($advisor);
        }
        return [$parts?'('.implode(' OR ',$parts).')':'0',$args];
    }
    /** Give each mapped host one turn before filling spare slots in due order.
     * Each query reads at most ten candidates, also on older shared-host databases. */
    private function dueBatch(string $eligible,array $bindings):array {
        $limit=10;
        $query='SELECT o.id,p.advisor_id'.self::MISSING_REPORTS." AND (a.state IS NULL OR (a.state='retry' AND a.next_attempt_at<=UTC_TIMESTAMP())) AND ".$eligible;
        $priority=" ORDER BY (o.ends_at>=UTC_TIMESTAMP()-INTERVAL 7 DAY) DESC,COALESCE(a.next_attempt_at,o.ends_at),o.id LIMIT ".$limit;
        $first=[];$ordered=[];
        do{
            $exclude=$first?' AND p.advisor_id NOT IN ('.implode(',',array_fill(0,count($first),'?')).')':'';
            $rows=$this->s->rows($query.$exclude.$priority,[$this->s->org,...$bindings,...array_keys($first)]);
            foreach($rows as $row){
                $first[(int)$row['advisor_id']]??=$row;
                $ordered[(int)$row['id']]=$row;
                if(count($first)===$limit)break;
            }
            // organizerFilter binds two values per mapped advisor.
        }while(count($rows)===$limit&&count($first)<$limit&&count($first)*2<count($bindings));
        $batch=[];
        foreach($first as $row)$batch[(int)$row['id']]=$row;
        return array_slice($batch+$ordered,0,$limit);
    }
    /** Bounded CLI work, independent of reminder module. Only missing, due, mapped meetings. */
    public function run():array{
        $this->automaticGuard();$s=$this->s;$result=['imported'=>0,'pending'=>0];
        $lock='sm_attendance_'.$s->org;
        if((int)$s->one('SELECT GET_LOCK(?,0) AS acquired',[$lock])['acquired']!==1)return $result;
        try{
            if(!$this->enabled()||!$this->available())return $result;
            [$eligible,$advisors]=$this->organizerFilter();
            if($advisors){
                $deadline=microtime(true)+45;
                foreach($this->dueBatch($eligible,$advisors) as $r){
                    if(microtime(true)>$deadline)break;
                    try{$n=$this->retrieve((int)$r['id'],true);$result[$n===null?'pending':'imported']++;}
                    catch(PortalDenied|\InvalidArgumentException){$result['pending']++;}
                }
            }
            $s->transaction(function()use($s,$advisors,$result){if($this->enabled()&&$this->available()){
                $s->setting('attendance_archive_last_run',gmdate('Y-m-d H:i:s'));
                // A quiet batch may still leave reports in backoff or beyond the batch limit.
                $waiting=$result['pending']>0||($advisors&&$s->one('SELECT o.id'.self::MISSING_REPORTS.' LIMIT 1',[$s->org]));
                $s->setting('attendance_archive_last_result',$advisors?($waiting?'pending':'ok'):'unmapped');
            }});
            return $result;
        }finally{$s->one('SELECT RELEASE_LOCK(?) AS released',[$lock]);}
    }
    public function status():array{
        $this->s->requireRole('administrator');$this->s->requireModule('reports');
        $s=$this->s;
        [$eligible,$args]=$this->organizerFilter();
        $counts=$s->one("SELECT COUNT(*) AS waiting,SUM(a.state='retry') AS retry,SUM(NOT ".$eligible.") AS unmapped".self::MISSING_REPORTS,[...$args,$s->org]);
        return ['enabled'=>$this->enabled(),'available'=>$this->available(),'last'=>$this->setting('attendance_archive_last_run'),'result'=>$this->setting('attendance_archive_last_result'),'waiting'=>(int)$counts['waiting'],'retry'=>(int)$counts['retry'],'unmapped'=>(int)$counts['unmapped']];
    }
}

