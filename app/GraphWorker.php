<?php
declare(strict_types=1);
namespace SM;
use PDO;
use Throwable;
function graphWorker(PDO $p,int $limit=10): int {
    $guard=fopen(STORAGE.'/.graph-worker.lock','c');if($guard===false||!flock($guard,LOCK_EX|LOCK_NB))return 0;
    $processed=0;
    try{
        // A previous process may have sent a remote request before dying. Never auto-replay.
        schedulingTx($p,function()use($p){
            foreach(rows($p,"SELECT id,booking_id FROM sm_graph_jobs WHERE status='running'") as $j){
                run($p,"UPDATE sm_graph_jobs SET status='uncertain',result_code='interrupted',finished_at=UTC_TIMESTAMP() WHERE id=?",[$j['id']]);run($p,"UPDATE sm_bookings SET sync_status='error' WHERE id=?",[$j['booking_id']]);audit($p,null,'booking',(int)$j['booking_id'],'graph_uncertain');
            }
        });
        if(graphMode($p)!=='write'||!moduleOn($p,'bookings'))return 0;
        for($i=0;$i<$limit;$i++){
            $job=schedulingTx($p,function()use($p){
                if(graphMode($p)!=='write'||!moduleOn($p,'bookings'))return null;
                $j=one($p,"SELECT * FROM sm_graph_jobs WHERE status='queued' ORDER BY id LIMIT 1 FOR UPDATE");
                if($j)run($p,"UPDATE sm_graph_jobs SET status='running',attempts=attempts+1,started_at=UTC_TIMESTAMP() WHERE id=?",[$j['id']]);return $j;
            });
            if(!$job)break;$attempted=false;$code='preflight';$event=null;$join='';
            try{
                schedulingTx($p,function()use($p,$job,&$attempted,&$event,&$join,&$code){
                    if(graphMode($p)!=='write'||!moduleOn($p,'bookings'))throw new GraphFailure('disabled');
                    $b=one($p,'SELECT b.*,t.title topic,c.email,c.first_name,c.last_name FROM sm_bookings b JOIN sm_topics t ON t.id=b.topic_id JOIN sm_contacts c ON c.id=b.contact_id WHERE b.id=?',[$job['booking_id']]);
                    if(!$b||$b['sync_status']!=='pending')throw new GraphFailure('booking_changed');
                    $who=(int)$b['advisor_id'];$token=graphToken($p,$who,true);
                    if($job['kind']==='create'){
                        if($b['status']!=='requested'||$b['starts_at']<=gmdate('Y-m-d H:i:s')||!slotAvailable($p,$who,$b['starts_at'],$b['ends_at'],0,(int)$b['id']))throw new GraphFailure('local_conflict');
                        if(graphOverlaps(graphEvents($token,$b['starts_at'],$b['ends_at'],false),$b['starts_at'],$b['ends_at']))throw new GraphFailure('outlook_conflict');
                        $payload=graphEventPayload($b,$job);
                        $attempted=true;$r=graphApi($token,'POST','https://graph.microsoft.com/v1.0/me/events',$payload);
                        $event=$r['id']??null;if(!is_string($event)||$event===''||strlen($event)>1024)throw new GraphFailure('event_id_missing');
                        $join=graphJoin($r['onlineMeeting']['joinUrl']??null);$code=$join!==''?'created':'created_no_teams_link';
                        run($p,"UPDATE sm_bookings SET status='confirmed',sync_status='synced',event_ref=?,join_url=? WHERE id=?",[strlen($event)<=255?$event:null,$join,$b['id']]);
                    }else{
                        if($b['status']!=='confirmed')throw new GraphFailure('booking_changed');$event=graphJobEvent($p,(int)$b['id']);if(!$event)throw new GraphFailure('event_id_missing');
                        $url='https://graph.microsoft.com/v1.0/me/events/'.rawurlencode($event).'/cancel';
                        if(!graphEndpoint($url,'graph'))throw new GraphFailure('endpoint_rejected');
                        $attempted=true;graphApi($token,'POST',$url,['comment'=>'Der Beratungstermin wurde abgesagt.']);$code='cancelled';
                        run($p,"UPDATE sm_bookings SET status='cancelled',sync_status='synced',join_url='' WHERE id=?",[$b['id']]);
                    }
                    run($p,"UPDATE sm_graph_jobs SET status='done',result_code=?,event_id=?,finished_at=UTC_TIMESTAMP() WHERE id=?",[$code,$event,$job['id']]);audit($p,null,'booking',(int)$b['id'],'graph_'.$code);
                });
            }catch(Throwable $e){
                // Even a timeout or unknown response after sending may have created an event.
                // Treat it as uncertain; no duplicate invitation, no local deletion.
                $code=$e instanceof GraphFailure?$e->reason:'internal';$status=$attempted?'uncertain':'failed';
                schedulingTx($p,function()use($p,$job,$status,$code,$event){
                    run($p,'UPDATE sm_graph_jobs SET status=?,result_code=?,event_id=?,finished_at=UTC_TIMESTAMP() WHERE id=?',[$status,$code,is_string($event)&&strlen($event)<=1024?$event:null,$job['id']]);
                    run($p,"UPDATE sm_bookings SET sync_status='error' WHERE id=?",[$job['booking_id']]);audit($p,null,'booking',(int)$job['booking_id'],'graph_'.$status,['reason'=>$code]);
                });
            }
            $processed++;
        }
    }finally{flock($guard,LOCK_UN);fclose($guard);}
    return $processed;
}
