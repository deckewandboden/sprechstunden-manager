<?php
declare(strict_types=1);
namespace SprechstundenManager;
/** Open sessions are operational data; landingpage design and publishing never modify them. */
final class OpenSessionPlans {
    public function __construct(private PortalStore $s){}
    public static function config(array $r):array{return json_decode($r['config_json'],true,16,JSON_THROW_ON_ERROR);}
    private static function write(\PDO $db,int $org,int $type,int $page,array $cfg,string $status,?string $legacy,?int $id,string $zone):int{
        if(!$db->inTransaction())throw new \LogicException('Organisationstransaktion erforderlich.');
        $json=json_encode($cfg,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE);
        if($id){$db->prepare('UPDATE open_session_plans SET type_id=?,page_id=?,advisor_id=?,status=?,legacy_kind=?,config_json=? WHERE id=? AND organization_id=?')->execute([$type,$page,$cfg['host'],$status,$legacy,$json,$id,$org]);}
        else{$db->prepare('INSERT INTO open_session_plans(organization_id,type_id,page_id,advisor_id,status,legacy_kind,config_json) VALUES(?,?,?,?,?,?,?)')->execute([$org,$type,$page,$cfg['host'],$status,$legacy,$json]);$id=(int)$db->lastInsertId();}
        $dates=[];
        foreach(OpenConsultation::occurrences($cfg,$zone) as [$a,$b]){
            $date=$a->format('Y-m-d');$dates[]=$date;
            $db->prepare('INSERT INTO open_session_occurrences(plan_id,local_date,starts_at,ends_at) VALUES(?,?,?,?) ON DUPLICATE KEY UPDATE starts_at=VALUES(starts_at),ends_at=VALUES(ends_at)')->execute([$id,$date,PortalStore::utc($a),PortalStore::utc($b)]);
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
                        self::write($db,(int)$r['organization_id'],$type,(int)$r['id'],$cfg,$kind==='published'?'planned':'draft',$kind,$id?(int)$id:null,$r['timezone']);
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
    public function save(int $id,int $type,int $page,array $fields,string $status):int{
        $s=$this->s;$s->requireRole('administrator');$s->requireModule('consultations');
        if(!in_array($status,['draft','planned'],true))throw new \InvalidArgumentException('Ungültiger Planungsstatus.');
        return $s->transaction(function()use($id,$type,$page,$fields,$status,$s){
            if($id){$old=$this->find($id);if($s->one('SELECT id FROM open_session_occurrences WHERE plan_id=? AND starts_at<=UTC_TIMESTAMP() LIMIT 1',[$id]))throw new \InvalidArgumentException('Begonnene Serien bleiben für die Historie erhalten. Bitte zukünftige Termine absagen und neu planen.');}
            $s->type($type,true);$l=$s->landingRecord($page);
            if($l['type_id']!==null&&(int)$l['type_id']!==$type)throw new \InvalidArgumentException('Die Landingpage ist einem anderen Sprechstundentyp zugeordnet.');
            if($l['published_type_id']!==null&&(int)$l['published_type_id']!==$type)throw new \InvalidArgumentException('Veröffentlichte Landingpage hat einen anderen Sprechstundentyp.');
            $cfg=OpenConsultation::validated($s,['enabled'=>'1']+$fields);
            OpenConsultation::assertUnoccupied($s,$cfg,$id);
            foreach(OpenConsultation::occurrences($cfg,$s->organization()['timezone']) as [$a,$b]){if($a->getTimestamp()<=time())throw new \InvalidArgumentException('Neue Sprechstunden müssen in der Zukunft liegen.');if($s->enabled('calendar')&&$s->one('SELECT id FROM working_hours WHERE organization_id=? AND advisor_id=? LIMIT 1',[$s->org,$cfg['host']])&&!$s->withinWorkingHours((int)$cfg['host'],$a,$b))throw new \InvalidArgumentException('Sprechstunde liegt außerhalb der Arbeitszeiten: '.$a->format('d.m.Y H:i'));if($s->enabled('integrations')&&$s->graph&&!$s->graph->free((int)$cfg['host'],$a,$b))throw new \InvalidArgumentException('Outlook-Zeitfenster belegt oder nicht prüfbar: '.$a->format('d.m.Y H:i'));}
            if(!$l['type_id'])$s->run('UPDATE landing_page_records SET type_id=? WHERE organization_id=? AND id=?',[$type,$s->org,$page]);
            $id=self::write($s->db,$s->org,$type,$page,$cfg,$status,null,$id?:null,$s->organization()['timezone']);
            $s->audit('open_session.saved','open_session',$id);return $id;
        });
    }
    public function remove(int $id,string $action,int $occurrence=0):void{
        $s=$this->s;$s->requireRole('administrator');$s->requireModule('consultations');
        $s->transaction(function()use($s,$id,$action,$occurrence){
            $this->find($id);
            if($action==='delete'){
                if($s->one('SELECT id FROM open_session_occurrences WHERE plan_id=? AND starts_at<=UTC_TIMESTAMP() LIMIT 1',[$id]))throw new \InvalidArgumentException('Vergangene Termine müssen für die Historie erhalten bleiben.');
                $s->run('DELETE FROM open_session_plans WHERE id=?',[$id]);
            }elseif($action==='cancel'){
                $s->run('UPDATE open_session_occurrences SET cancelled=1 WHERE plan_id=? AND starts_at>UTC_TIMESTAMP()',[$id]);
                if(!$s->one('SELECT id FROM open_session_occurrences WHERE plan_id=? AND cancelled=0 LIMIT 1',[$id]))$s->run("UPDATE open_session_plans SET status='cancelled' WHERE id=?",[$id]);
            }elseif($action==='cancel_occurrence'){
                if(!$s->one('SELECT id FROM open_session_occurrences WHERE plan_id=? AND id=? AND starts_at>UTC_TIMESTAMP() AND cancelled=0',[$id,$occurrence]))throw new \InvalidArgumentException('Nur einen zukünftigen, nicht abgesagten Termin auswählen.');
                $s->run('UPDATE open_session_occurrences SET cancelled=1 WHERE id=?',[$occurrence]);
            }else throw new \InvalidArgumentException('Unbekannte Aktion.');
            $s->audit('open_session.'.$action,'open_session',$id);
        });
    }
    public function attach(array $d,int $page,int $type,bool $preview=false):array{
        unset($d['open']);$s=$this->s;
        $rows=$s->rows("SELECT p.*,o.local_date FROM open_session_plans p JOIN open_session_occurrences o ON o.plan_id=p.id WHERE p.organization_id=? AND p.page_id=? AND p.type_id=? AND p.status ".($preview?"IN ('draft','planned')":"='planned'")." AND o.cancelled=0 AND o.ends_at>UTC_TIMESTAMP() ORDER BY o.starts_at,p.id",[$s->org,$page,$type]);
        foreach($rows as $r){$cfg=self::config($r);if(!OpenConsultation::host($s,(int)$r['advisor_id'],!$preview))continue;$cfg['first']=$cfg['last']=$r['local_date'];$cfg['exceptions']=[];$cfg['repeat']='once';$d['open']=$cfg;break;}
        return $d;
    }
}
