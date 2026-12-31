<?php
declare(strict_types=1);
namespace SprechstundenManager;
require_once __DIR__.'/GraphCalendarWriter.php';
/** Durable per-occurrence Outlook identity; the public link is only returned after confirmed creation.
 * Separate approval, no network on page views. Uncertain writes are not silently repeated. */
final class BookingGraphSync {
    public function __construct(private PortalStore $s,private GraphCalendarWriter $writer){}
    private static function booking(PortalStore $s,int $id):?array {
        return $s->one("SELECT b.id,sl.status,sl.advisor_id,sl.starts_at,sl.ends_at,COALESCE(bd.topic_name,t.name) name,c.email FROM bookings b JOIN consultation_slots sl ON sl.id=b.slot_id JOIN consultation_types t ON t.id=sl.type_id AND t.organization_id=sl.organization_id LEFT JOIN booking_details bd ON bd.booking_id=b.id JOIN contacts c ON c.id=b.contact_id AND c.organization_id=sl.organization_id WHERE sl.organization_id=? AND b.id=?",[$s->org,$id]);
    }
    /** Mark the local data dirty without losing the owned Outlook event or a pending recovery state. */
    public static function moved(PortalStore $s,int $booking):void {
        if(!$s->db->inTransaction())throw new \LogicException('Terminänderung erfordert eine Transaktion.');
        $s->run("UPDATE booking_graph_events SET payload_hash=NULL WHERE organization_id=? AND booking_id=? AND state IN ('synced','updating','deleting')",[$s->org,$booking]);
    }
    public static function link(PortalStore $s,int $id):string {
        $r=self::booking($s,$id);if(!$r||$r['status']!=='booked')return '';
        $g=$s->one("SELECT * FROM booking_graph_events WHERE organization_id=? AND booking_id=? AND state='synced'",[$s->org,$id]);
        if(!$g||!is_string($g['payload_hash'])||(int)$g['advisor_id']!==(int)$r['advisor_id'])return '';
        if(!self::currentMapping($s,(int)$r['advisor_id'],$g['mapping_key']))return '';
        $body=GraphCalendarWriter::bookingPayload($r['name'],$r['starts_at'],$r['ends_at'],$r['email']);
        return hash_equals($g['payload_hash'],hash('sha256',json_encode($body,JSON_THROW_ON_ERROR)))?(string)$g['join_url']:'';
    }
    /** A link belongs to the organizer mailbox that actually created the event.
     * Workers can have a private configuration path without a prebuilt read adapter. */
    public static function organizerDirectory(PortalStore $s):?GraphAvailability {
        if(!$s->enabled('integrations'))return null;
        return $s->graph??GraphAvailability::forPortal($s->privateConfig()??[]);
    }
    public static function currentMapping(PortalStore $s,int $advisor,?string $key):bool {
        return $key!==null&&self::organizerDirectory($s)?->calendarIdentity($advisor)===$key;
    }
    public static function configuredFor(PortalStore $s,int $advisor,string $email):bool {
        $cfg=$s->privateConfig();if(!GraphCalendarWriter::bookingEnabled($cfg)||!$s->enabled('integrations')||!$s->enabled('appointments'))return false;
        try{return (new GraphCalendarWriter($cfg))->bookingAllowed($advisor,$email);}catch(\Throwable){return false;}
    }
    /** Snapshot of write eligibility for server-side list filtering, without any outbound request or credentials. */
    public static function listApprovals(PortalStore $s):array {
        $none=['advisors'=>[],'recipient'=>null];
        try{
            $cfg=$s->privateConfig();
            if(!GraphCalendarWriter::bookingEnabled($cfg)||!$s->enabled('integrations')||!$s->enabled('appointments'))return $none;
            $writer=new GraphCalendarWriter($cfg);
            $staging=($cfg['mode']??'')==='staging';
            $recipient=$staging?($cfg['graph_write']['booking_test_recipient']??null):null;
            if($staging&&!is_string($recipient))return $none;
            $ids=[];
            foreach($cfg['graph_write']['advisor_ids']??[] as $id)if($writer->bookingAllowed($id,$recipient??''))$ids[]=$id;
            return ['advisors'=>array_values(array_unique($ids)),'recipient'=>$recipient];
        }catch(\Throwable){return $none;}
    }
    private function desired(int $id):?array {
        $s=$this->s;$r=self::booking($s,$id);
        if(!$r||$r['status']!=='booked'||$r['starts_at']<=gmdate('Y-m-d H:i:s')||!$this->writer->bookingAllowed((int)$r['advisor_id'],$r['email']))return null;
        $body=GraphCalendarWriter::bookingPayload($r['name'],$r['starts_at'],$r['ends_at'],$r['email']);
        return ['advisor'=>(int)$r['advisor_id'],'body'=>$body,'hash'=>hash('sha256',json_encode($body,JSON_THROW_ON_ERROR)),'mapping'=>$this->writer->identity((int)$r['advisor_id'])];
    }
    private function row(int $id):?array{return $this->s->one('SELECT * FROM booking_graph_events WHERE organization_id=? AND booking_id=?',[$this->s->org,$id]);}
    private function setState(int $id,string $state,?string $code=null):void{$this->s->run('UPDATE booking_graph_events SET state=?,error_code=?,updated_at=UTC_TIMESTAMP() WHERE organization_id=? AND booking_id=?',[$state,$code,$this->s->org,$id]);}
    public function run(int $limit=20):array {
        $s=$this->s;if(PHP_SAPI!=='cli'||$s->user!==null)throw new PortalDenied('Nur interner Graph-Dienst.');
        if($limit<1||$limit>100)throw new \InvalidArgumentException('Ungültige Batchgröße.');
        if(!$s->enabled('integrations')||!$s->enabled('appointments'))return ['synced'=>0,'deleted'=>0,'failed'=>0];
        $expired=$s->transaction(function()use($s){return $s->run("UPDATE booking_graph_events SET state='unknown',error_code='write_unconfirmed',updated_at=UTC_TIMESTAMP() WHERE organization_id=? AND state IN ('creating','updating','deleting') AND updated_at<DATE_SUB(UTC_TIMESTAMP(),INTERVAL 10 MINUTE)",[$s->org]);});
        // Include cancelled/deleted future entries; leave completed meeting identities for attendance history.
        $ids=$s->rows("SELECT b.id FROM bookings b JOIN consultation_slots sl ON sl.id=b.slot_id LEFT JOIN booking_graph_events g ON g.booking_id=b.id WHERE sl.organization_id=? AND (sl.ends_at>UTC_TIMESTAMP() OR (g.booking_id IS NOT NULL AND sl.status='cancelled')) AND (sl.status='booked' OR g.booking_id IS NOT NULL) ORDER BY sl.starts_at,b.id",[$s->org]);
        $counts=['synced'=>0,'deleted'=>0,'failed'=>$expired];$processed=0;
        foreach($ids as $item){if($processed>=$limit)break;$id=(int)$item['id'];
            $claim=$s->transaction(function()use($s,$id){
                $s->requireModule('integrations');$s->requireModule('appointments');if(!$this->writer->stillApproved($s->privateConfig()))throw new GraphConnectionError('Graph-Konfiguration geändert.');$d=$this->desired($id);$row=$this->row($id);
                if($row&&in_array($row['state'],['creating','updating','deleting','unknown','failed'],true))return null;
                if(!$d&&(!$row||$row['state']==='deleted'))return null;
                // A future transfer to an unconnected advisor still has to retire
                // the invitation in the old, explicitly authorized mailbox.
                // Never delete on mere loss of approval or when a meeting begins.
                $current=self::booking($s,$id);
                if(!$d&&$current&&$current['status']!=='cancelled'&&
                    ($current['status']!=='booked'||$current['starts_at']<=gmdate('Y-m-d H:i:s')||
                     (int)$current['advisor_id']===(int)$row['advisor_id']))return null;
                if($d&&$row&&$row['state']==='synced'&&$row['payload_hash']===$d['hash']&&$row['mapping_key']===$d['mapping']&&(int)$row['advisor_id']===$d['advisor'])return null;
                if($row&&$row['state']==='synced'){
                    if(!$current||!$this->writer->bookingAllowed((int)$row['advisor_id'],$current['email'])){$this->setState($id,'failed','recipient_not_approved');return ['rejected'];}
                    if($row['mapping_key']!==$this->writer->identity((int)$row['advisor_id'])){$this->setState($id,'failed','mapping_changed');return ['rejected'];}
                    // If organizer or online/offline mode changes, remove the old object before creating its successor.
                    $replace=$d&&((int)$row['advisor_id']!==$d['advisor']||$row['mapping_key']!==$d['mapping']||((''!==($row['join_url']??''))!==$d['body']['isOnlineMeeting']));
                    $operation=(!$d||$replace)?'deleting':'updating';$this->setState($id,$operation);return [$operation,$d,$row,$current];
                }
                if(!$d||$d['mapping']===null)return null;
                $hex=bin2hex(random_bytes(16));$tx=substr($hex,0,8).'-'.substr($hex,8,4).'-'.substr($hex,12,4).'-'.substr($hex,16,4).'-'.substr($hex,20,12);
                $s->run("INSERT INTO booking_graph_events(booking_id,organization_id,advisor_id,mapping_key,transaction_id,state,attempts) VALUES(?,?,?,?,?,'creating',1) ON DUPLICATE KEY UPDATE advisor_id=VALUES(advisor_id),mapping_key=VALUES(mapping_key),transaction_id=VALUES(transaction_id),event_id=NULL,join_url=NULL,payload_hash=NULL,state='creating',attempts=attempts+1,error_code=NULL,updated_at=UTC_TIMESTAMP()",[$id,$s->org,$d['advisor'],$d['mapping'],$tx]);
                return ['creating',$d,$this->row($id),$current];
            });
            if(!$claim)continue;$processed++;
            if($claim[0]==='rejected'){$counts['failed']++;continue;}
            [$operation,$desired,$row,$snapshot]=$claim;
            $out=$s->transaction(function()use($s,$id,$operation,$desired,$row,$snapshot){
                // Recheck the exact claim and the destination while holding the
                // organization lock. Two distinct destinations can both yield null.
                $owned=$this->row($id);
                if(!$owned||$owned['state']!==$operation||$owned['transaction_id']!==$row['transaction_id']||
                    $owned['event_id']!==$row['event_id']||$owned['mapping_key']!==$row['mapping_key']||
                    (int)$owned['advisor_id']!==(int)$row['advisor_id'])return null;
                if($operation==='deleting'&&($snapshot!==self::booking($s,$id)||
                    ($snapshot['status']==='booked'&&$snapshot['starts_at']<=gmdate('Y-m-d H:i:s')))){
                    $this->setState($id,'synced');return null;
                }
                if(!$s->enabled('integrations')||!$s->enabled('appointments')||!$this->writer->stillApproved($s->privateConfig())||$this->desired($id)!==$desired){$this->setState($id,$operation==='creating'?'deleted':'synced');return null;}
                try{
                    if($operation==='deleting'){$this->writer->delete((int)$row['advisor_id'],$row['event_id']);$this->setState($id,'deleted');$s->audit('booking.graph_removed','booking',$id);return 'deleted';}
                    $result=$operation==='creating'?$this->writer->create($desired['advisor'],$desired['body'],$row['transaction_id']):$this->writer->update($desired['advisor'],$row['event_id'],$desired['body']);
                    if($operation==='updating'&&$result['id']!==$row['event_id'])throw new GraphConnectionError('Microsoft-Termin-ID geändert.');
                    $s->run("UPDATE booking_graph_events SET state='synced',event_id=?,join_url=?,payload_hash=?,error_code=NULL,updated_at=UTC_TIMESTAMP() WHERE organization_id=? AND booking_id=?",[$result['id'],$result['join'],$desired['hash'],$s->org,$id]);$s->audit('booking.graph_synced','booking',$id);return 'synced';
                }catch(\Throwable){$this->setState($id,'unknown','write_unconfirmed');return 'failed';}
            });if($out!==null)$counts[$out]++;
        }
        return $counts;
    }
}
