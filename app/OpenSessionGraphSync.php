<?php
declare(strict_types=1);
namespace SprechstundenManager;
require_once __DIR__.'/GraphCalendarWriter.php';
/** Durable per-occurrence Outlook identity; the public link is only returned after confirmed creation.
 * Separate approval, no network on page views. Uncertain writes are not silently repeated. */
final class OpenSessionGraphSync {
    public function __construct(private PortalStore $s,private GraphCalendarWriter $writer){}
    public static function link(PortalStore $s,int $occurrence,array $config):string {
        if(($config['meeting_mode']??'manual')!=='graph')return (string)($config['link']??'');
        return (string)(self::confirmedEvent($s,$occurrence)['join_url']??'');
    }
    public static function isCurrent(PortalStore $s,int $occurrence):bool {
        return self::confirmedEvent($s,$occurrence)!==null;
    }
    private static function confirmedEvent(PortalStore $s,int $occurrence):?array {
        $r=$s->one("SELECT g.join_url,g.mapping_key,g.payload_hash,g.advisor_id graph_advisor,p.advisor_id,p.config_json,o.starts_at,o.ends_at,t.name FROM open_session_graph_events g JOIN open_session_occurrences o ON o.id=g.occurrence_id JOIN open_session_plans p ON p.id=o.plan_id JOIN consultation_types t ON t.id=p.type_id WHERE p.organization_id=g.organization_id AND g.organization_id=? AND g.occurrence_id=? AND g.state='synced' AND p.status='planned' AND o.cancelled=0",[$s->org,$occurrence]);
        if(!$r||(int)$r['graph_advisor']!==(int)$r['advisor_id'])return null;
        $config=OpenSessionPlans::config($r);
        if(($config['meeting_mode']??'manual')!=='graph')return null;
        if($r['ends_at']<=gmdate('Y-m-d H:i:s'))return $r;
        if(!is_string($r['payload_hash']))return null;
        // A confirmed URL belongs to the organizer mailbox used for creation.
        // Never publish it after remapping while the next worker is pending.
        if(!$s->enabled('integrations')||$s->graph?->calendarIdentity((int)$r['advisor_id'])!==$r['mapping_key'])return null;
        $body=GraphCalendarWriter::payload($r['name'],$r['starts_at'],$r['ends_at'],$config['place'],$config['format']!=='onsite');
        return hash_equals($r['payload_hash'],hash('sha256',json_encode($body,JSON_THROW_ON_ERROR)))?$r:null;
    }
    private function desired(int $occurrence):?array {
        $s=$this->s;$r=$s->one("SELECT o.id,o.starts_at,o.ends_at,p.advisor_id,p.config_json,t.name FROM open_session_occurrences o JOIN open_session_plans p ON p.id=o.plan_id JOIN consultation_types t ON t.id=p.type_id JOIN users u ON u.id=p.advisor_id WHERE p.organization_id=? AND o.id=? AND p.status='planned' AND o.cancelled=0 AND o.ends_at>UTC_TIMESTAMP() AND t.active=1 AND u.active=1",[$s->org,$occurrence]);
        if(!$r)return null;$cfg=OpenSessionPlans::config($r);if(($cfg['meeting_mode']??'manual')!=='graph')return null;
        $body=GraphCalendarWriter::payload($r['name'],$r['starts_at'],$r['ends_at'],$cfg['place'],$cfg['format']!=='onsite');
        return ['advisor'=>(int)$r['advisor_id'],'body'=>$body,'hash'=>hash('sha256',json_encode($body,JSON_THROW_ON_ERROR)),'mapping'=>$this->writer->identity((int)$r['advisor_id'])];
    }
    private function row(int $id):?array{return $this->s->one('SELECT * FROM open_session_graph_events WHERE organization_id=? AND occurrence_id=?',[$this->s->org,$id]);}
    private function setState(int $id,string $state,?string $code=null):void{$this->s->run('UPDATE open_session_graph_events SET state=?,error_code=?,updated_at=UTC_TIMESTAMP() WHERE organization_id=? AND occurrence_id=?',[$state,$code,$this->s->org,$id]);}
    public function run(int $limit=20):array {
        $s=$this->s;if(PHP_SAPI!=='cli'||$s->user!==null)throw new PortalDenied('Nur interner Graph-Dienst.');
        if($limit<1||$limit>100)throw new \InvalidArgumentException('Ungültige Batchgröße.');
        if(!$s->enabled('integrations')||!$s->enabled('consultations'))return ['synced'=>0,'deleted'=>0,'failed'=>0];
        $expired=$s->transaction(function()use($s){return $s->run("UPDATE open_session_graph_events SET state='unknown',error_code='write_unconfirmed',updated_at=UTC_TIMESTAMP() WHERE organization_id=? AND state IN ('creating','updating','deleting') AND updated_at<DATE_SUB(UTC_TIMESTAMP(),INTERVAL 10 MINUTE)",[$s->org]);});
        // Include cancelled/deleted future entries; leave completed meeting identities for attendance history.
        $ids=$s->rows("SELECT o.id FROM open_session_occurrences o JOIN open_session_plans p ON p.id=o.plan_id LEFT JOIN open_session_graph_events g ON g.occurrence_id=o.id WHERE p.organization_id=? AND (o.ends_at>UTC_TIMESTAMP() OR (g.occurrence_id IS NOT NULL AND (o.cancelled=1 OR p.status<>'planned'))) AND (g.occurrence_id IS NOT NULL OR p.config_json LIKE '%\"meeting_mode\":\"graph\"%') UNION SELECT g.occurrence_id FROM open_session_graph_events g LEFT JOIN open_session_occurrences o ON o.id=g.occurrence_id WHERE g.organization_id=? AND o.id IS NULL AND g.state<>'deleted' ORDER BY id",[$s->org,$s->org]);
        $counts=['synced'=>0,'deleted'=>0,'failed'=>$expired];$processed=0;
        foreach($ids as $item){if($processed>=$limit)break;$id=(int)$item['id'];
            $claim=$s->transaction(function()use($s,$id){
                $s->requireModule('integrations');$s->requireModule('consultations');if(!$this->writer->stillApproved($s->privateConfig()))throw new GraphConnectionError('Graph-Konfiguration geändert.');$d=$this->desired($id);$row=$this->row($id);
                if($row&&in_array($row['state'],['creating','updating','deleting','unknown','failed'],true))return null;
                if(!$d&&(!$row||$row['state']==='deleted'))return null;
                // The worker may have selected this occurrence while it was still running.
                // Reaching the scheduled end is not a cancellation.
                if(!$d&&$s->one("SELECT o.id FROM open_session_occurrences o JOIN open_session_plans p ON p.id=o.plan_id WHERE p.organization_id=? AND o.id=? AND p.status='planned' AND o.cancelled=0 AND o.ends_at<=UTC_TIMESTAMP()",[$s->org,$id]))return null;
                if($d&&$row&&$row['state']==='synced'&&$row['payload_hash']===$d['hash']&&$row['mapping_key']===$d['mapping']&&(int)$row['advisor_id']===$d['advisor'])return null;
                if($row&&$row['state']==='synced'){
                    if($row['mapping_key']!==$this->writer->identity((int)$row['advisor_id'])){$this->setState($id,'failed','mapping_changed');return ['mapping_failed'];}
                    // If organizer or online/offline mode changes, remove the old object before creating its successor.
                    $replace=$d&&((int)$row['advisor_id']!==$d['advisor']||$row['mapping_key']!==$d['mapping']||((''!==($row['join_url']??''))!==$d['body']['isOnlineMeeting']));
                    $operation=(!$d||$replace)?'deleting':'updating';$this->setState($id,$operation);return [$operation,$d,$row];
                }
                if(!$d||$d['mapping']===null)return null;
                $hex=bin2hex(random_bytes(16));$tx=substr($hex,0,8).'-'.substr($hex,8,4).'-'.substr($hex,12,4).'-'.substr($hex,16,4).'-'.substr($hex,20,12);
                $s->run("INSERT INTO open_session_graph_events(occurrence_id,organization_id,advisor_id,mapping_key,transaction_id,state,attempts) VALUES(?,?,?,?,?,'creating',1) ON DUPLICATE KEY UPDATE advisor_id=VALUES(advisor_id),mapping_key=VALUES(mapping_key),transaction_id=VALUES(transaction_id),event_id=NULL,join_url=NULL,payload_hash=NULL,state='creating',attempts=attempts+1,error_code=NULL,updated_at=UTC_TIMESTAMP()",[$id,$s->org,$d['advisor'],$d['mapping'],$tx]);
                return ['creating',$d,$this->row($id)];
            });
            if(!$claim)continue;$processed++;
            if($claim[0]==='mapping_failed'){$counts['failed']++;continue;}
            [$operation,$desired,$row]=$claim;
            $out=$s->transaction(function()use($s,$id,$operation,$desired,$row){
                if(!$s->enabled('integrations')||!$s->enabled('consultations')||!$this->writer->stillApproved($s->privateConfig())||$this->desired($id)!==$desired){$this->setState($id,$operation==='creating'?'deleted':'synced');return null;}
                try{
                    if($operation==='deleting'){$this->writer->delete((int)$row['advisor_id'],$row['event_id']);$this->setState($id,'deleted');return 'deleted';}
                    $result=$operation==='creating'?$this->writer->create($desired['advisor'],$desired['body'],$row['transaction_id']):$this->writer->update($desired['advisor'],$row['event_id'],$desired['body']);
                    if($operation==='updating'&&$result['id']!==$row['event_id'])throw new GraphConnectionError('Microsoft-Termin-ID geändert.');
                    $s->run("UPDATE open_session_graph_events SET state='synced',event_id=?,join_url=?,payload_hash=?,error_code=NULL,updated_at=UTC_TIMESTAMP() WHERE organization_id=? AND occurrence_id=?",[$result['id'],$result['join'],$desired['hash'],$s->org,$id]);$s->audit('open_session.graph_synced','open_session_occurrence',$id);return 'synced';
                }catch(\Throwable){$this->setState($id,'unknown','write_unconfirmed');return 'failed';}
            });if($out!==null)$counts[$out]++;
        }
        return $counts;
    }
}
