<?php
declare(strict_types=1);
namespace SprechstundenManager;
require_once __DIR__.'/GraphCalendarWriter.php';
use SprechstundenManager\PortalView as V;
/** Operator-initiated read-only recovery of an uncertain external result.
 * An arbitrary event cannot be adopted: the immutable event ID and transactionId must match. */
final class GraphRecovery {
    public function __construct(private PortalStore $s,private ?GraphCalendarWriter $fixture=null){}
    private static function target(string $kind):array {
        return match($kind){'open'=>['open_session_graph_events','occurrence_id','consultations'],'booking'=>['booking_graph_events','booking_id','appointments'],default=>throw new \InvalidArgumentException('Ungültiger Synchronisationstyp.')};
    }
    public function render(array $filters=[]):string {
        $s=$this->s;$s->requireRole('administrator');
        $states="('unknown','failed','creating','updating','deleting')";
        $source="SELECT occurrence_id id,'open' kind,advisor_id,state,updated_at,error_code FROM open_session_graph_events WHERE organization_id=? AND state IN ".$states.
            " UNION ALL SELECT booking_id id,'booking' kind,advisor_id,state,updated_at,error_code FROM booking_graph_events WHERE organization_id=? AND state IN ".$states;
        $table=new PortalTablePage($s);$labels=['unknown'=>'Synchronisationsstatus unklar','failed'=>'Fehlgeschlagen','creating'=>'Wird erstellt','updating'=>'Wird aktualisiert','deleting'=>'Wird gelöscht'];
        $configured=$s->enabled('integrations')&&GraphCalendarWriter::enabled($s->privateConfig()??[]);
        return $table->panel('integrations','graph-recovery','Synchronisationsfälle',['Vorgang','Berater-ID','Status','Fehlercode','Zuletzt (UTC)','Aktionen'],$source,
            ["CONCAT(CASE x.kind WHEN 'open' THEN 'Sprechstunde' ELSE 'Beratungstermin' END,' #',x.id)",'x.advisor_id',$table->labels('x.state',$labels),'x.error_code','x.updated_at'],$filters,
            function($row)use($s,$labels,$configured){
                $kind=$row['kind'];$module=$kind==='open'?'consultations':'appointments';$action='';
                if(in_array($row['state'],['unknown','failed'],true)&&$configured&&$s->enabled($module))
                    $action='<a class="button" href="?page=integrations&amp;sync_kind='.$kind.'&amp;sync_id='.(int)$row['id'].'">Klären</a>';
                $status='<span class="badge" data-status="'.V::e($row['state']).'">'.V::e($labels[$row['state']]??$row['state']).'</span>';
                return [V::e(($kind==='open'?'Sprechstunde':'Beratungstermin').' #'.$row['id']),V::e($row['advisor_id']),$status,V::e($row['error_code']),V::e($row['updated_at']),$action];
            },[2],'x.updated_at','x.updated_at DESC,x.kind ASC,x.id DESC','x.kind ASC,x.id DESC',[$s->org],['administrator'],null,'','Unbestätigte Outlook-Operationen werden nicht automatisch wiederholt. Eine Klärung liest ausschließlich den Microsoft-Termin; sie ordnet keine fremden Termine zu.');
    }
    public function editor(string $kind,int $id):string {
        $s=$this->s;$s->requireRole('administrator');[$table,$key,$module]=self::target($kind);
        $r=$s->one("SELECT * FROM $table WHERE organization_id=? AND $key=?",[$s->org,$id])??throw new \InvalidArgumentException('Synchronisationsfall fehlt.');
        if(!in_array($r['state'],['unknown','failed'],true))throw new \InvalidArgumentException('Nur unbestätigte Synchronisationsfälle können geklärt werden.');
        $fields='<p>Die Microsoft-Termin-ID muss zum eigenen Transaktionsschlüssel <code>'.V::e($r['transaction_id']).'</code> gehören. Bei unbestätigter Neuanlage die unveränderliche Termin-ID aus Microsoft Graph ermitteln. Die Prüfung führt keine Microsoft-Schreiboperation aus. Eine bestätigte Zuordnung wird beim nächsten freigegebenen Hintergrundlauf mit dem aktuellen Datenstand abgeglichen.</p>'.($r['event_id']?'<label>Gespeicherte Microsoft-Termin-ID<input readonly value="'.V::e($r['event_id']).'"></label>':V::field('event_id','Microsoft-Termin-ID')).'<label class="check"><input type="checkbox" name="confirm" value="1" required> Ich bestätige die Klärung dieses Vorgangs.</label>';
        return V::panel('Synchronisationsfall klären',V::editorForm('integrations','graph_reconcile',$fields,'Microsoft-Termin prüfen',['kind'=>$kind,'id'=>$id]));
    }
    public function reconcile(string $kind,int $id,string $event,bool $confirmed):string {
        $s=$this->s;$s->requireRole('administrator');$s->requireModule('integrations');[$table,$key,$module]=self::target($kind);$s->requireModule($module);
        if(!$confirmed)throw new \InvalidArgumentException('Klärung ausdrücklich bestätigen.');
        if(!PortalAuth::rate($s->db,'graph-admin:'.$s->actor(),12,600))throw new PortalDenied('Zu viele Graph-Prüfungen.');
        return $s->transaction(function()use($s,$id,$event,$table,$key,$module){
            $s->requireModule('integrations');$s->requireModule($module);
            $r=$s->one("SELECT * FROM $table WHERE organization_id=? AND $key=?",[$s->org,$id])??throw new \InvalidArgumentException('Synchronisationsfall fehlt.');
            if(!in_array($r['state'],['unknown','failed'],true))throw new \InvalidArgumentException('Status hat sich geändert. Seite neu laden.');
            try{$writer=$this->fixture??new GraphCalendarWriter($s->privateConfig()??[]);}catch(GraphConnectionError){throw new \InvalidArgumentException('Graph-Freigabe oder Postfachzuordnung fehlt.');}
            if($writer->identity((int)$r['advisor_id'])!==$r['mapping_key'])throw new \InvalidArgumentException('Ursprüngliche Postfachzuordnung zuerst wiederherstellen.');
            $known=$r['event_id']!==null;
            $event=$known?$r['event_id']:$event;
            try{$result=$writer->inspectOwned((int)$r['advisor_id'],$event,$r['transaction_id'],$known);}
            catch(GraphConnectionError $e){throw new \InvalidArgumentException('Termin konnte nicht eindeutig verifiziert werden. Keine Zuordnung geändert.');}
            if(!$writer->stillApproved($s->privateConfig()))throw new \InvalidArgumentException('Graph-Freigabe geändert.');
            $s->run("UPDATE $table SET state=?,event_id=?,join_url=?,payload_hash=NULL,error_code=NULL,updated_at=UTC_TIMESTAMP() WHERE organization_id=? AND $key=?",[$result===null?'deleted':'synced',$result['id']??$r['event_id'],$result['join']??null,$s->org,$id]);
            $s->audit('graph.reconciled',$key,$id);
            return $result===null?'Microsoft meldet den gespeicherten Termin als nicht vorhanden.':'Eigener Microsoft-Termin bestätigt. Abgleich beim nächsten freigegebenen Hintergrundlauf.';
        });
    }
}
