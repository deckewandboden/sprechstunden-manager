<?php
declare(strict_types=1);
namespace SprechstundenManager;
/** Open sessions are operational data; landingpage design and publishing never modify them. */
final class OpenSessionPlans {
    public function __construct(private PortalStore $s){}
    public static function config(array $r):array{return json_decode($r['config_json'],true,16,JSON_THROW_ON_ERROR);}
    private static function write(\PDO $db,int $org,int $type,int $page,array $cfg,string $status,?string $legacy,?int $id,string $zone,bool $migrating=false):int{
        if(!$db->inTransaction())throw new \LogicException('Organisationstransaktion erforderlich.');
        $json=json_encode($cfg,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE);
        if($id){$db->prepare('UPDATE open_session_plans SET type_id=?,page_id=?,advisor_id=?,status=?,legacy_kind=?,config_json=? WHERE id=? AND organization_id=?')->execute([$type,$page,$cfg['host'],$status,$legacy,$json,$id,$org]);}
        else{$db->prepare('INSERT INTO open_session_plans(organization_id,type_id,page_id,advisor_id,status,legacy_kind,config_json) VALUES(?,?,?,?,?,?,?)')->execute([$org,$type,$page,$cfg['host'],$status,$legacy,$json]);$id=(int)$db->lastInsertId();}
        // Migration 020 imports legacy plans before the calendar sequence column exists.
        $revision=$migrating?'':'calendar_sequence=calendar_sequence+IF(starts_at<>VALUES(starts_at) OR ends_at<>VALUES(ends_at),1,0),';
        $dates=[];
        foreach(OpenConsultation::occurrences($cfg,$zone) as [$a,$b]){
            $date=$a->format('Y-m-d');$dates[]=$date;
            $db->prepare('INSERT INTO open_session_occurrences(plan_id,local_date,starts_at,ends_at) VALUES(?,?,?,?) ON DUPLICATE KEY UPDATE '.$revision.'starts_at=VALUES(starts_at),ends_at=VALUES(ends_at)')->execute([$id,$date,PortalStore::utc($a),PortalStore::utc($b)]);
        }
        if(!$dates)throw new \InvalidArgumentException('Die Planung enthält keinen Termin.');
        $db->prepare('DELETE FROM open_session_occurrences WHERE plan_id=? AND local_date NOT IN ('.implode(',',array_fill(0,count($dates),'?')).')')->execute([$id,...$dates]);
        return $id;
    }
    public static function migrateLegacy(\PDO $db):void{
        require_once __DIR__.'/PortalStore.php';
        $db->beginTransaction();
        try{
            foreach($db->query('SELECT l.*,o.timezone FROM landing_page_records l JOIN organizations o ON o.id=l.organization_id')->fetchAll() as $r){
                $published=null;
                foreach(['published','draft'] as $kind){
                    $key=$kind.'_json';if($r[$key]===null)continue;
                    $doc=json_decode($r[$key],true,16,JSON_THROW_ON_ERROR);$cfg=$doc['open']??null;if(!$cfg)continue;
                    $type=(int)$r[$kind==='published'?'published_type_id':'type_id'];$verify=$db->prepare('SELECT t.id FROM consultation_types t JOIN users u ON u.organization_id=t.organization_id WHERE t.id=? AND t.organization_id=? AND u.id=?');$verify->execute([$type,$r['organization_id'],$cfg['host']??0]);if(!$type||!$verify->fetchColumn())throw new \RuntimeException('Alte Sprechstunde ohne Sprechstundentyp: '.$r['id']);
                    if($kind==='published')$published=[$type,$cfg];
                    if($kind==='published'||$published!==[$type,$cfg]){
                        $q=$db->prepare('SELECT id FROM open_session_plans WHERE page_id=? AND legacy_kind=?');$q->execute([$r['id'],$kind]);$id=$q->fetchColumn();
                        self::write($db,(int)$r['organization_id'],$type,(int)$r['id'],$cfg,$kind==='published'?'planned':'draft',$kind,$id?(int)$id:null,$r['timezone'],true);
                    }
                    unset($doc['open']);$db->prepare('UPDATE landing_page_records SET '.$key.'=? WHERE id=?')->execute([json_encode($doc,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE),$r['id']]);
                }
            }
            $db->commit();
        }catch(\Throwable $e){$db->rollBack();throw $e;}
    }
    /** Explicit legacy demo-data importer only. Never called by the new landingpage editor. */
    public function legacy(int $type,int $page,?array $cfg,bool $publish):void{
        $s=$this->s;$kind=$publish?'published':'draft';
        $old=$s->one('SELECT id FROM open_session_plans WHERE organization_id=? AND page_id=? AND legacy_kind=?',[$s->org,$page,$kind]);
        // Legacy imports replace and sometimes drop whole occurrences. Apply
        // the same dependency rules as the interactive series editor before
        // changing either the published plan or its superseded draft.
        if($old)$this->assertNoRegistrations((int)$old['id']);
        if($publish){
            $priorDraft=$s->one("SELECT id FROM open_session_plans WHERE organization_id=? AND page_id=? AND legacy_kind='draft'",[$s->org,$page]);
            if($priorDraft)$this->assertNoRegistrations((int)$priorDraft['id']);
        }
        if($cfg){
            if(!$type)throw new \InvalidArgumentException('Sprechstundentyp fehlt.');
            OpenConsultation::assertUnoccupied($s,$cfg,0,$page);
            if($publish&&!OpenConsultation::host($s,(int)$cfg['host']))throw new \InvalidArgumentException('Bitte das öffentliche Profil des Gastgebers zuerst veröffentlichen.');
            self::write($s->db,$s->org,$type,$page,$cfg,$publish?'planned':'draft',$kind,$old?(int)$old['id']:null,$s->organization()['timezone']);
        }elseif($old)$s->run('DELETE FROM open_session_plans WHERE id=?',[$old['id']]);
        if($publish)$s->run("DELETE FROM open_session_plans WHERE organization_id=? AND page_id=? AND legacy_kind='draft'",[$s->org,$page]);
    }
    public function find(int $id):array{
        $s=$this->s;
        $r=$s->one('SELECT * FROM open_session_plans WHERE organization_id=? AND id=?',[$s->org,$id]);
        if(!$r||(!$s->role('administrator')&&(int)$r['advisor_id']!==$s->actor()))throw new PortalDenied('Sprechstunde nicht verfügbar.');
        return $r;
    }
    /** Read-only, tenant-scoped local preflight. Use the actual reservation,
     * closure, buffer, landingpage and working-hours guards; Graph and the
     * final transactional save remain authoritative. No private event names. */
    public function previewConflicts(int $id,int $type,int $page,int $host,string $first,string $last,string $repeat,string $start,string $end,int $occurrence=0):array{
        $s=$this->s;$s->requireRole('administrator');$s->requireModule('consultations');
        if($id)$this->find($id);
        if($occurrence&&(!$id||$repeat!=='once'||!$s->one('SELECT id FROM open_session_occurrences WHERE id=? AND plan_id=? AND cancelled=0',[$occurrence,$id])))
            throw new \InvalidArgumentException('Einzeltermin gehört nicht zur ausgewählten Planung.');
        // A single edit must keep the other occurrences of its series occupied.
        $excludePlan=$occurrence?0:$id;
        $s->type($type,true);$s->landingRecord($page);
        if(!OpenConsultation::host($s,$host,false))throw new \InvalidArgumentException('Gastgeber nicht verfügbar.');
        foreach([$start,$end] as $t)if(!preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d$/D',$t))throw new \InvalidArgumentException('Ungültige Uhrzeit.');
        if($start>=$end)throw new \InvalidArgumentException('Ende muss nach Beginn liegen.');
        $dates=OpenConsultation::seriesDates($first,$last,$repeat);
        $zone=$s->organization()['timezone'];$hours=$s->enabled('calendar')&&$s->hasWorkingHours($host);$out=[];$now=time();
        foreach($dates as $date){
            try{$a=CalendarRules::local($date,$start,$zone);$b=CalendarRules::local($date,$end,$zone);}
            catch(\InvalidArgumentException){$out[$date]='Ungültige Ortszeit';continue;}
            if($a>=$b||$a->getTimestamp()<=$now){$out[$date]='Termin liegt nicht in der Zukunft';continue;}
            $reason=OpenConsultation::localConflict($s,$host,$a,$b,$excludePlan,0,$occurrence);
            if($reason!==null){$out[$date]=match($reason){
                'Berater bereits für eine andere Sprechstunde eingeplant'=>'Berater belegt · Sprechstunde',
                'Sprechstunde kollidiert mit einer Sperrzeit'=>'Sperrzeit / Abwesenheit',
                'Berater hat bereits ein reserviertes Beratungszeitfenster'=>'Berater belegt · Beratungstermin',
                default=>'Terminkonflikt'
            };continue;}
            try{$this->assertPageFree($page,$a,$b,$excludePlan,$occurrence);}
            catch(\InvalidArgumentException){$out[$date]='Landingpage belegt';continue;}
            $out[$date]=$hours&&!$s->withinWorkingHours($host,$a,$b)?'Außerhalb der Arbeitszeiten':null;
        }
        return $out;
    }
    /** Snapshot of the editable schedule, excluding asynchronous delivery and sync status. */
    public function revision(array $plan):string {
        $id=(int)$plan['id'];
        $topics=$this->s->rows('SELECT topic_id FROM open_session_topics WHERE plan_id=? ORDER BY topic_id',[$id]);
        $occurrences=$this->s->rows('SELECT id,local_date,starts_at,ends_at,cancelled,individually_edited,calendar_sequence FROM open_session_occurrences WHERE plan_id=? ORDER BY id',[$id]);
        return hash('sha256',json_encode([$id,$plan['type_id'],$plan['page_id'],$plan['advisor_id'],$plan['status'],$plan['config_json'],$topics,$occurrences],JSON_THROW_ON_ERROR));
    }
    private function verifyRevision(array $plan,?string $expected):void {
        if($expected!==null&&!hash_equals($this->revision($plan),$expected))
            throw new \InvalidArgumentException('Die Sprechstunde wurde inzwischen geändert. Bitte schließen Sie den Dialog und öffnen Sie die aktuelle Planung erneut.');
    }
    /** Existing archived topics can be retained or explicitly removed, never newly assigned. */
    public function topicChoices(int $plan):array {
        if($plan)$this->find($plan);
        return $this->s->rows('SELECT t.id,t.name,t.active FROM consultation_topics t
            WHERE t.organization_id=? AND (t.active=1 OR EXISTS (
                SELECT 1 FROM open_session_topics x JOIN open_session_plans p ON p.id=x.plan_id
                WHERE x.topic_id=t.id AND x.plan_id=? AND p.organization_id=t.organization_id
            )) ORDER BY t.name,t.id',[$this->s->org,$plan]);
    }
    private function validatedTopicIds(int $plan,array $topics):array {
        if(!$topics)return [];
        $allowed=array_column($this->topicChoices($plan),null,'id');
        $ids=[];
        foreach($topics as $topic){
            $id=PortalStore::positive($topic);
            if(!isset($allowed[$id]))throw new \InvalidArgumentException('Beratungsthema nicht verfügbar.');
            $ids[$id]=$id;
        }
        return $ids;
    }
    public function save(int $id,int $type,int $page,array $fields,string $status,array $topics=[],?string $expected=null):int{
        $s=$this->s;$s->requireRole('administrator');$s->requireModule('consultations');
        if(!in_array($status,['draft','planned'],true))throw new \InvalidArgumentException('Ungültiger Planungsstatus.');
        return $s->transaction(function()use($id,$type,$page,$fields,$status,$s,$topics,$expected){
            if($id){$old=$this->find($id);$this->verifyRevision($old,$expected);$this->assertNoRegistrations($id);if(!empty(self::config($old)['locked'])||$s->one('SELECT id FROM open_session_occurrences WHERE plan_id=? AND (starts_at<=UTC_TIMESTAMP() OR individually_edited=1) LIMIT 1',[$id]))throw new \InvalidArgumentException('Begonnene oder einzeln bearbeitete Serien bleiben für die Historie erhalten. Bitte zukünftige Termine absagen und neu planen.');}
            $s->type($type,true);$l=$s->landingRecord($page);
            $cfg=OpenConsultation::validated($s,['enabled'=>'1']+$fields);
            OpenConsultation::assertUnoccupied($s,$cfg,$id);
            $intervals=OpenConsultation::occurrences($cfg,$s->organization()['timezone']);
            $host=(int)$cfg['host'];
            $checkHours=$s->enabled('calendar')&&$s->hasWorkingHours($host);
            foreach($intervals as [$a,$b]){
                $this->assertPageFree($page,$a,$b,$id);
                if($a->getTimestamp()<=time())throw new \InvalidArgumentException('Neue Sprechstunden müssen in der Zukunft liegen.');
                if($checkHours&&!$s->withinWorkingHours($host,$a,$b))throw new \InvalidArgumentException('Sprechstunde liegt außerhalb der Arbeitszeiten: '.$a->format('d.m.Y H:i'));
            }
            $this->assertGraphIntervals($host,$intervals,$id);
            $ids=$this->validatedTopicIds($id,$topics);
            $id=self::write($s->db,$s->org,$type,$page,$cfg,$status,null,$id?:null,$s->organization()['timezone']);
            $s->run('DELETE FROM open_session_topics WHERE plan_id=?',[$id]);
            foreach($ids as $topic)$s->run('INSERT INTO open_session_topics(plan_id,topic_id) VALUES(?,?)',[$id,$topic]);
            $s->audit('open_session.saved','open_session',$id);return $id;
        });
    }
    /** Project both guards with the occurrence list, without a query per row. */
    public const DEPENDENCIES="EXISTS(SELECT 1 FROM question_occurrences q WHERE q.occurrence_id=o.id) AS linked_questions,
        EXISTS(SELECT 1 FROM group_registrations g WHERE g.occurrence_id=o.id) AS linked_registrations";
    public static function changeBlock(array $row):string {
        if(!empty($row['linked_questions']))return 'Dem Termin sind Fragen zugeordnet. Bitte die Fragen zuerst neu zuordnen oder den Termin absagen, damit die Historie erhalten bleibt.';
        return !empty($row['linked_registrations'])?'Anmeldungen vorhanden. Termin absagen statt ändern oder löschen, damit Teilnahmehistorie und Benachrichtigungen erhalten bleiben.':'';
    }
    public function planBlock(int $plan,int $oid=0,bool $questionsOnly=false):string {
        $row=$this->s->one('SELECT MAX(linked_questions) linked_questions,MAX(linked_registrations) linked_registrations FROM (SELECT '.self::DEPENDENCIES.'
            FROM open_session_occurrences o JOIN open_session_plans p ON p.id=o.plan_id WHERE p.organization_id=? AND o.plan_id=? AND (?=0 OR o.id=?)) dependencies',[$this->s->org,$plan,$oid,$oid]);
        if($questionsOnly)unset($row['linked_registrations']);
        return self::changeBlock($row);
    }
    private function assertNoRegistrations(int $plan,int $oid=0):void {
        if(($reason=$this->planBlock($plan,$oid))!=='')throw new \InvalidArgumentException($reason);
    }
    private function ownedEventIds(int $advisor,int $plan,int $occurrence):array {
        $s=$this->s;
        $key=$s->graph->calendarIdentity($advisor);$ids=[];
        if($key&&($plan||$occurrence)){
            $rows=$s->rows("SELECT g.event_id FROM open_session_graph_events g JOIN open_session_occurrences o ON o.id=g.occurrence_id JOIN open_session_plans p ON p.id=o.plan_id WHERE g.organization_id=? AND p.organization_id=? AND g.advisor_id=? AND g.mapping_key=? AND g.state='synced' AND g.event_id IS NOT NULL AND o.starts_at>UTC_TIMESTAMP() AND ".($occurrence?'o.id=?':'p.id=?'),[$s->org,$s->org,$advisor,$key,$occurrence?:$plan]);
            $ids=array_column($rows,'event_id');
        }
        return $ids;
    }
    /** Save uses fresh provider data under the organization lock. Only use
     * schedule windows when there are no existing events to exclude by ID. */
    private function assertGraphIntervals(int $advisor,array $intervals,int $plan):void {
        $s=$this->s;$graph=$s->graph;
        if(!$intervals||!$s->enabled('integrations')||!$graph||!$graph->mapped($advisor))return;
        $ids=$this->ownedEventIds($advisor,$plan,0);
        $count=count($intervals);
        for($i=0;$i<$count;){
            $begin=$intervals[$i][0];$last=$i;
            if(!$ids){
                while($last+1<$count&&$intervals[$last+1][1]->getTimestamp()-$begin->getTimestamp()<=28*86400)++$last;
                try{$graph->warm($advisor,$begin,$intervals[$last][1]);}
                catch(\Throwable $error){
                    throw new \InvalidArgumentException('Outlook-Zeitfenster nicht prüfbar: '.$begin->format('d.m.Y H:i').' – '.$intervals[$last][1]->format('d.m.Y H:i'),0,$error);
                }
            }
            for(;$i<=$last;++$i){
                [$start,$end]=$intervals[$i];
                if(!$graph->freeExcept($advisor,$start,$end,$ids))throw new \InvalidArgumentException('Outlook-Zeitfenster belegt oder nicht prüfbar: '.$start->format('d.m.Y H:i'));
            }
        }
    }
    private function graphFree(int $advisor,\DateTimeImmutable $a,\DateTimeImmutable $b,int $plan=0,int $occurrence=0):bool {
        $s=$this->s;if(!$s->enabled('integrations')||!$s->graph)return true;
        $ids=$this->ownedEventIds($advisor,$plan,$occurrence);
        return $s->graph->freeExcept($advisor,$a,$b,$ids);
    }
    private function assertPageFree(int $page,\DateTimeImmutable $a,\DateTimeImmutable $b,int $excludePlan=0,int $excludeOccurrence=0):void{
        $s=$this->s;
        if($s->one("SELECT o.id FROM open_session_occurrences o JOIN open_session_plans p ON p.id=o.plan_id WHERE p.organization_id=? AND p.page_id=? AND p.status<>'cancelled' AND o.cancelled=0 AND o.starts_at<? AND o.ends_at>? AND p.id<>? AND o.id<>? LIMIT 1",[$s->org,$page,PortalStore::utc($b),PortalStore::utc($a),$excludePlan,$excludeOccurrence]))throw new \InvalidArgumentException('Landingpage ist bereits für eine andere Sprechstunde eingeplant: '.$a->format('d.m.Y H:i'));
    }
    public function move(int $id,int $occurrence,string $date,string $start,string $end,?string $expected=null):void{
        $s=$this->s;$s->requireRole('administrator');$s->requireModule('consultations');
        $s->transaction(function()use($s,$id,$occurrence,$date,$start,$end,$expected){
            $r=$this->find($id);$this->verifyRevision($r,$expected);$this->assertNoRegistrations($id,$occurrence);$cfg=self::config($r);
            $current=$s->one('SELECT starts_at,ends_at FROM open_session_occurrences WHERE id=? AND plan_id=? AND cancelled=0 AND starts_at>UTC_TIMESTAMP()',[$occurrence,$id])??throw new \InvalidArgumentException('Nur zukünftige, nicht abgesagte Einzeltermine können verschoben werden.');
            $cfg=OpenConsultation::validated($s,['enabled'=>'1','host'=>(string)$r['advisor_id'],'first'=>$date,'last'=>$date,'start'=>$start,'end'=>$end,'repeat'=>'once','format'=>$cfg['format'],'place'=>$cfg['place'],'link'=>$cfg['link'],'meeting_mode'=>$cfg['meeting_mode']??'manual','exceptions'=>'']);
            [$a,$b]=OpenConsultation::occurrences($cfg,$s->organization()['timezone'])[0];
            if(PortalStore::utc($a)===$current['starts_at']&&PortalStore::utc($b)===$current['ends_at'])throw new \InvalidArgumentException('Termin unverändert.');
            if($a->getTimestamp()<=time())throw new \InvalidArgumentException('Neuer Termin muss in der Zukunft liegen.');
            if($s->one('SELECT id FROM open_session_occurrences WHERE plan_id=? AND local_date=? AND id<>?',[$id,$date,$occurrence]))throw new \InvalidArgumentException('Ein weiterer Einzeltermin dieser Serie liegt bereits an diesem Tag.');
            OpenConsultation::assertUnoccupied($s,$cfg,0,0,$occurrence);$this->assertPageFree((int)$r['page_id'],$a,$b,0,$occurrence);
            if($s->enabled('calendar')&&$s->hasWorkingHours((int)$r['advisor_id'])&&!$s->withinWorkingHours((int)$r['advisor_id'],$a,$b))throw new \InvalidArgumentException('Termin liegt außerhalb der Arbeitszeiten.');
            if(!$this->graphFree((int)$r['advisor_id'],$a,$b,$id,$occurrence))throw new \InvalidArgumentException('Outlook-Zeitfenster belegt oder nicht prüfbar.');
            $s->run('UPDATE open_session_occurrences SET local_date=?,starts_at=?,ends_at=?,individually_edited=1,calendar_sequence=calendar_sequence+1 WHERE id=?',[$date,PortalStore::utc($a),PortalStore::utc($b),$occurrence]);
            $s->audit('open_session.occurrence_moved','open_session_occurrence',$occurrence);
        });
    }
    /** Change one future occurrence without regenerating the remainder of its series.
     * Its stable ID follows it into a one-time plan; archived occurrences never change. */
    public function editOccurrence(int $id,int $occurrence,int $type,int $page,array $fields,string $status,array $topics,?string $expected=null):int {
        $s=$this->s;$s->requireRole('administrator');$s->requireModule('consultations');
        if(!in_array($status,['draft','planned'],true))throw new \InvalidArgumentException('Ungültiger Planungsstatus.');
        return $s->transaction(function()use($s,$id,$occurrence,$type,$page,$fields,$status,$topics,$expected){
            $prior=$this->find($id);$this->verifyRevision($prior,$expected);$this->assertNoRegistrations($id,$occurrence);
            if(!$s->one('SELECT id FROM open_session_occurrences WHERE id=? AND plan_id=? AND cancelled=0 AND starts_at>UTC_TIMESTAMP()',[$occurrence,$id]))throw new \InvalidArgumentException('Nur zukünftige, nicht abgesagte Einzeltermine können bearbeitet werden.');
            $s->type($type,true);$l=$s->landingRecord($page);
            $cfg=OpenConsultation::validated($s,['enabled'=>'1','repeat'=>'once','last'=>$fields['first']??'','exceptions'=>'']+$fields);
            [$a,$b]=OpenConsultation::occurrences($cfg,$s->organization()['timezone'])[0];
            if($a->getTimestamp()<=time())throw new \InvalidArgumentException('Neuer Termin muss in der Zukunft liegen.');
            OpenConsultation::assertUnoccupied($s,$cfg,0,0,$occurrence);$this->assertPageFree($page,$a,$b,0,$occurrence);
            if($s->enabled('calendar')&&$s->hasWorkingHours((int)$cfg['host'])&&!$s->withinWorkingHours((int)$cfg['host'],$a,$b))throw new \InvalidArgumentException('Termin liegt außerhalb der Arbeitszeiten.');
            // A draft is not proof of current Outlook availability. Recheck on
            // activation and when switching to automatic meeting creation.
            $old=$s->one('SELECT starts_at,ends_at FROM open_session_occurrences WHERE id=?',[$occurrence]);
            $activating=$status==='planned'&&$prior['status']!=='planned';
            $automatic=($cfg['meeting_mode']??'manual')==='graph'&&(self::config($prior)['meeting_mode']??'manual')!=='graph';
            $rescheduled=(int)$prior['advisor_id']!==(int)$cfg['host']||$old['starts_at']!==PortalStore::utc($a)||$old['ends_at']!==PortalStore::utc($b);
            if(($activating||$automatic||$rescheduled)&&!$this->graphFree((int)$cfg['host'],$a,$b,$id,$occurrence))throw new \InvalidArgumentException('Outlook-Zeitfenster belegt oder nicht prüfbar.');
            $ids=$this->validatedTopicIds($id,$topics);
            $json=json_encode($cfg,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE);
            if($s->one('SELECT id FROM open_session_occurrences WHERE plan_id=? AND id<>? LIMIT 1',[$id,$occurrence])){
                $s->run('INSERT INTO open_session_plans(organization_id,type_id,page_id,advisor_id,status,config_json) VALUES(?,?,?,?,?,?)',[$s->org,$type,$page,$cfg['host'],$status,$json]);$new=$s->id();
                $series=self::config($prior);$series['locked']=true;
                $s->run('UPDATE open_session_plans SET config_json=? WHERE id=?',[json_encode($series,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE),$id]);
            }else{
                $new=$id;$s->run('UPDATE open_session_plans SET type_id=?,page_id=?,advisor_id=?,status=?,legacy_kind=NULL,config_json=? WHERE id=? AND organization_id=?',[$type,$page,$cfg['host'],$status,$json,$id,$s->org]);
            }
            $s->run('UPDATE open_session_occurrences SET plan_id=?,local_date=?,starts_at=?,ends_at=?,individually_edited=1,calendar_sequence=calendar_sequence+1 WHERE id=?',[$new,$cfg['first'],PortalStore::utc($a),PortalStore::utc($b),$occurrence]);
            if($new!==$id)$this->closeCancelledSeries($id);
            $s->run('DELETE FROM open_session_topics WHERE plan_id=?',[$new]);foreach($ids as $topic)$s->run('INSERT INTO open_session_topics(plan_id,topic_id) VALUES(?,?)',[$new,$topic]);
            $s->audit('open_session.occurrence_edited','open_session_occurrence',$occurrence);return $new;
        });
    }
    /** Claim exactly the selected reservations before cancelling seats or queuing messages.
     * A start boundary crossed since selection invalidates the whole transaction. */
    private function cancelFuture(int $plan,array $ids):void{
        if(!$ids)return;
        $s=$this->s;
        $marks=implode(',',array_fill(0,count($ids),'?'));
        $changed=$s->run("UPDATE open_session_occurrences SET cancelled=1,individually_edited=1 WHERE plan_id=? AND id IN ($marks) AND starts_at>UTC_TIMESTAMP() AND cancelled=0",[$plan,...$ids]);
        if($changed!==count($ids))throw new \InvalidArgumentException('Nur einen zukünftigen, nicht abgesagten Termin auswählen.');
        $registrations=new GroupRegistration($s);
        foreach($ids as $oid)$registrations->cancelEvent((int)$oid);
    }
    private function closeCancelledSeries(int $id):void{
        // Keep a series with past or remaining live occurrences intact for reporting.
        $s=$this->s;
        $s->run("UPDATE open_session_plans SET status='cancelled' WHERE organization_id=? AND id=? AND NOT EXISTS (SELECT 1 FROM open_session_occurrences WHERE plan_id=? AND cancelled=0)",[$s->org,$id,$id]);
    }
    /** Also usable with rows from the dashboard join, without a query per action. */
    public static function occurrenceRevision(array $plan,array $event):string {
        return hash('sha256',json_encode([(int)$plan['id'],(int)$plan['type_id'],(int)$plan['page_id'],
            (int)$plan['advisor_id'],$plan['status'],$plan['config_json'],(int)($event['occurrence_id']??$event['id']),
            $event['local_date'],$event['starts_at'],$event['ends_at'],(int)$event['cancelled'],(int)$event['calendar_sequence']],JSON_THROW_ON_ERROR));
    }
    public function remove(int $id,string $action,int $occurrence=0,?string $expected=null):void{
        $s=$this->s;$s->requireRole('administrator');$s->requireModule('consultations');
        $s->transaction(function()use($s,$id,$action,$occurrence,$expected){
            $r=$this->find($id);
            if($expected!==null&&in_array($action,['cancel_occurrence','delete_occurrence'],true)){
                $event=$s->one('SELECT id,local_date,starts_at,ends_at,cancelled,calendar_sequence FROM open_session_occurrences WHERE plan_id=? AND id=?',[$id,$occurrence]);
                if(!$event||!hash_equals(self::occurrenceRevision($r,$event),$expected))
                    throw new \InvalidArgumentException('Dieser Einzeltermin wurde inzwischen geändert. Bitte prüfen Sie den aktuellen Termin erneut.');
            }else $this->verifyRevision($r,$expected);
            if($action==='delete'){
                $this->assertNoRegistrations($id);
                if($s->one('SELECT id FROM open_session_occurrences WHERE plan_id=? AND starts_at<=UTC_TIMESTAMP() LIMIT 1',[$id]))throw new \InvalidArgumentException('Vergangene Termine müssen für die Historie erhalten bleiben.');
                $s->run('DELETE FROM open_session_plans WHERE id=?',[$id]);
            }elseif($action==='cancel'){
                $ids=array_column($s->rows('SELECT id FROM open_session_occurrences WHERE plan_id=? AND starts_at>UTC_TIMESTAMP() AND cancelled=0 ORDER BY id FOR UPDATE',[$id]),'id');
                $this->cancelFuture($id,$ids);
            }elseif($action==='delete_occurrence'){
                $this->assertNoRegistrations($id,$occurrence);
                if(!$s->one('SELECT id FROM open_session_occurrences WHERE plan_id=? AND id=? AND starts_at>UTC_TIMESTAMP()',[$id,$occurrence]))throw new \InvalidArgumentException('Nur einen zukünftigen Einzeltermin löschen.');
                $s->run('DELETE FROM open_session_occurrences WHERE id=?',[$occurrence]);
                if(!$s->one('SELECT id FROM open_session_occurrences WHERE plan_id=? LIMIT 1',[$id]))$s->run('DELETE FROM open_session_plans WHERE id=?',[$id]);
                else{$cfg=self::config($r);$cfg['locked']=true;$s->run('UPDATE open_session_plans SET config_json=? WHERE id=?',[json_encode($cfg,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE),$id]);}
            }elseif($action==='cancel_occurrence'){
                $this->cancelFuture($id,[$occurrence]);
            }else throw new \InvalidArgumentException('Unbekannte Aktion.');
            if($action!=='delete')$this->closeCancelledSeries($id);
            $s->audit('open_session.'.$action,'open_session',$id);
        });
    }
    public function attach(array $d,int $page,int $type,bool $preview=false,int $occurrence=0):array{
        unset($d['open']);$s=$this->s;
        if($occurrence){
            if(!$preview)throw new PortalDenied('Nur für die Terminvorschau.');
            $s->requireRole('administrator');
            $r=$s->one("SELECT p.*,o.id occurrence_id,o.local_date,o.starts_at,o.ends_at,o.cancelled,o.calendar_sequence,t.name type_name FROM open_session_plans p JOIN open_session_occurrences o ON o.plan_id=p.id JOIN consultation_types t ON t.id=p.type_id AND t.organization_id=p.organization_id WHERE p.organization_id=? AND p.page_id=? AND o.id=?",[$s->org,$page,$occurrence]);
            if(!$r)throw new \InvalidArgumentException('Dieser Termin gehört nicht zur ausgewählten Landingpage.');
            $host=OpenConsultation::host($s,(int)$r['advisor_id'],false);
            $hostLabel=($host['public_name']??'')?:($host?'Beratungsteam':'Gastgeber nicht verfügbar');
            $zone=new \DateTimeZone($s->organization()['timezone']);
            $start=PortalStore::fromUtc($r['starts_at'])->setTimezone($zone);
            $end=PortalStore::fromUtc($r['ends_at'])->setTimezone($zone);
            $cfg=self::config($r);
            $state=$r['cancelled']||$r['status']==='cancelled'?'Abgesagt':($end->getTimestamp()<=time()?'Beendet':(!$host?'Gastgeber inaktiv':''));
            $d['open']=array_replace($cfg,['first'=>$r['local_date'],'last'=>$r['local_date'],'start'=>$start->format('H:i'),'end'=>$end->format('H:i'),
                'host'=>(int)$r['advisor_id'],'type_id'=>(int)$r['type_id'],'occurrence_id'=>$occurrence,'calendar_sequence'=>(int)$r['calendar_sequence'],
                'exceptions'=>[],'series_repeat'=>$cfg['repeat']??'once','repeat'=>'once','link'=>'','preview_has_link'=>!empty($cfg['link']),'preview_provider'=>PersonalConnections::provider($cfg['link']??''),'preview_state'=>$state,
                'preview_label'=>$r['type_name'].' · '.$hostLabel.' · '.$start->format('d.m.Y H:i').' – '.$end->format('H:i').' Uhr'.($state?' · '.$state:'')]);
            return $d;
        }
        $rows=$s->rows("SELECT p.*,o.id occurrence_id,o.local_date,o.starts_at,o.ends_at,o.calendar_sequence FROM open_session_plans p JOIN open_session_occurrences o ON o.plan_id=p.id WHERE p.organization_id=? AND p.page_id=? AND p.status ".($preview?"IN ('draft','planned')":"='planned'")." AND o.cancelled=0 AND o.ends_at>UTC_TIMESTAMP() ORDER BY o.starts_at,p.id",[$s->org,$page]);
        foreach($rows as $r){$cfg=self::config($r);if(!OpenConsultation::host($s,(int)$r['advisor_id'],!$preview)||OpenConsultation::occurrenceConflict($s,$r)!==null)continue;$zone=new \DateTimeZone($s->organization()['timezone']);$cfg['first']=$cfg['last']=$r['local_date'];$cfg['start']=PortalStore::fromUtc($r['starts_at'])->setTimezone($zone)->format('H:i');$cfg['end']=PortalStore::fromUtc($r['ends_at'])->setTimezone($zone)->format('H:i');if(!$s->one('SELECT id FROM consultation_types WHERE id=? AND organization_id=? AND active=1',[$r['type_id'],$s->org]))continue;$cfg['exceptions']=[];$cfg['series_repeat']=$cfg['repeat']??'once';$cfg['repeat']='once';$cfg['type_id']=(int)$r['type_id'];$cfg['occurrence_id']=(int)$r['occurrence_id'];$cfg['calendar_sequence']=(int)$r['calendar_sequence'];$cfg['link']=OpenSessionGraphSync::link($s,(int)$r['occurrence_id'],$cfg);$d['open']=$cfg;break;}
        return $d;
    }
}
