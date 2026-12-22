<?php
declare(strict_types=1);
namespace SprechstundenManager;
/** Explicit read-only Graph import; no fabricated attendance, no raw provider response retained. */
final class OpenSessionAttendance {
    public function __construct(private PortalStore $s){}
    public static function clean(array $report):array {
        $out=[];
        foreach($report['records'] as $r){
            if(!is_string($r['id']??null)||$r['id']===''||!is_int($r['totalAttendanceInSeconds']??null)||$r['totalAttendanceInSeconds']<0||$r['totalAttendanceInSeconds']>604800)throw new \InvalidArgumentException('Microsoft-Anwesenheitsdatensatz unvollständig.');
            $role=$r['role']??'';if(!is_string($role))throw new \InvalidArgumentException('Ungültige Microsoft-Teilnehmerrolle.');
            $email=$r['emailAddress']??'';if(!is_string($email))throw new \InvalidArgumentException('Ungültige Microsoft-Teilnehmeradresse.');
            $email=strtolower(trim($email));if(strlen($email)>254||!filter_var($email,FILTER_VALIDATE_EMAIL))$email='';
            if(strcasecmp($role,'Organizer')===0||($email!==''&&$email===$report['mailbox']))continue;
            $name=$r['identity']['displayName']??'';if(!is_string($name))$name='';
            $name=mb_substr(trim($name),0,190);if($name==='')$name=$email?:'Nicht identifizierter Gast';
            $key=hash('sha256',$r['id']);
            $value=['key'=>$key,'participant'=>$email!==''?hash('sha256',$email):null,'name'=>$name,'email'=>$email?:null,'seconds'=>$r['totalAttendanceInSeconds']];
            if(isset($out[$key])&&$out[$key]!==$value)throw new \InvalidArgumentException('Microsoft liefert widersprüchliche Teilnehmerdaten.');
            $out[$key]=$value;
        }
        return array_values($out);
    }
    private function target(int $id):array{
        $s=$this->s;
        return $s->one("SELECT o.*,p.advisor_id,p.organization_id,p.status,p.config_json FROM open_session_occurrences o JOIN open_session_plans p ON p.id=o.plan_id WHERE p.organization_id=? AND o.id=? AND o.cancelled=0 AND p.status='planned' AND o.ends_at<=UTC_TIMESTAMP()",[$s->org,$id])??throw new \InvalidArgumentException('Nur abgeschlossene, nicht abgesagte Sprechstunden können abgefragt werden.');
    }
    public function delete(int $id):void{
        $s=$this->s;$s->requireRole('administrator');$s->requireModule('reports');$s->requireModule('consultations');
        $s->transaction(function()use($id,$s){
            $this->target($id);
            if(!$s->one('SELECT occurrence_id FROM open_session_reports WHERE occurrence_id=?',[$id]))throw new \InvalidArgumentException('Kein gespeicherter Anwesenheitsbericht vorhanden.');
            $s->run('DELETE FROM open_session_reports WHERE occurrence_id=?',[$id]);
            $s->audit('open_session.attendance_deleted','open_session_occurrence',$id);
        });
    }
    public function fetch(int $id):int{
        $s=$this->s;$s->requireRole('administrator');$s->requireModule('consultations');$s->requireModule('reports');$s->requireModule('integrations');
        if(!$s->graph)throw new \InvalidArgumentException('Microsoft Graph ist nicht eingerichtet.');
        $r=$this->target($id);$cfg=OpenSessionPlans::config($r);
        if($cfg['format']==='onsite'||$cfg['link']==='')throw new \InvalidArgumentException('Kein Teams-Link für diesen Termin vorhanden.');
        try{$report=$s->graph->attendance((int)$r['advisor_id'],$cfg['link'],PortalStore::fromUtc($r['starts_at']),PortalStore::fromUtc($r['ends_at']));}catch(GraphConnectionError $e){throw new \InvalidArgumentException($e->getMessage());}
        $rows=self::clean($report);
        return $s->transaction(function()use($id,$s,$r,$cfg,$report,$rows){
            $s->requireModule('integrations');$s->requireModule('reports');$s->requireModule('consultations');
            if($this->target($id)!==$r)throw new \InvalidArgumentException('Termin wurde zwischenzeitlich geändert. Bitte erneut abrufen.');
            $a=PortalStore::utc($report['start']);$b=PortalStore::utc($report['end']);
            foreach($s->rows("SELECT p.config_json FROM open_session_occurrences o JOIN open_session_plans p ON p.id=o.plan_id WHERE p.organization_id=? AND p.advisor_id=? AND p.status='planned' AND o.cancelled=0 AND o.id<>? AND o.starts_at<? AND o.ends_at>?",[$s->org,$r['advisor_id'],$id,$b,$a]) as $other)
                if(OpenSessionPlans::config($other)['link']===$cfg['link'])throw new \InvalidArgumentException('Der Bericht überlappt mehrere Termine desselben Teams-Links. Keine automatische Zuordnung.');
            $existing=$s->one('SELECT occurrence_id,report_key FROM open_session_reports WHERE occurrence_id=? OR report_key=?',[$id,$report['key']]);
            if($existing&&((int)$existing['occurrence_id']!==$id||$existing['report_key']!==$report['key']))throw new \InvalidArgumentException('Der Bericht ist einem anderen Termin zugeordnet oder hat sich geändert. Keine automatische Überschreibung.');
            $s->run('INSERT INTO open_session_reports(occurrence_id,report_key,received_at,meeting_start,meeting_end) VALUES(?,?,UTC_TIMESTAMP(),?,?) ON DUPLICATE KEY UPDATE received_at=VALUES(received_at),meeting_start=VALUES(meeting_start),meeting_end=VALUES(meeting_end)',[$id,$report['key'],$a,$b]);
            $s->run('DELETE FROM open_session_attendees WHERE occurrence_id=?',[$id]);
            foreach($rows as $p)$s->run('INSERT INTO open_session_attendees(occurrence_id,record_key,participant_key,display_name,email,seconds_attended) VALUES(?,?,?,?,?,?)',[$id,$p['key'],$p['participant'],$p['name'],$p['email'],$p['seconds']]);
            $s->audit('open_session.attendance_imported','open_session_occurrence',$id);return count($rows);
        });
    }
}
