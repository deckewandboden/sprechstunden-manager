<?php
declare(strict_types=1);
namespace SprechstundenManager;
use SprechstundenManager\PortalView as V;
/** Optional one-time acceptance data; never runs on a normal request or a fresh installation. */
final class AcceptanceSeed {
    const KEY='acceptance_seed_0846';
    public function __construct(private PortalStore $s,private string $folder){}
    public function done():bool{return (bool)$this->s->one('SELECT setting_key FROM organization_settings WHERE organization_id=? AND setting_key=?',[$this->s->org,self::KEY]);}
    public function guard():void {
        $this->s->requireRole('administrator');
        if(!empty($this->s->user['mfa_setup_required'])||!is_file($this->folder.'/fixture.json'))throw new PortalDenied('Abnahmedaten nicht verfügbar.');
    }
    public function page():string {
        $this->guard();
        return V::panel('Abnahmedaten bereitstellen',$this->done()?'<p>Die Abnahmedaten wurden bereits angelegt.</p><a class="button" href="?page=sessions&amp;month=2027-01">Sprechstunden öffnen</a>':'<p>Ergänzt fehlende Angebote, Fragen, Kontakte, Arbeitszeiten, Kalenderdaten und zwei Beispielkonten. Bestehende Landingpage-Texte, Bilder, Kontaktdaten und Zugangsdaten bleiben erhalten. Wenn bei einem Beispielangebot noch keine Terminserie hinterlegt ist, wird nur die fehlende Serie im Entwurf ergänzt. Das angemeldete Administratorkonto erhält zusätzlich die Beraterrolle. Neue Angebote bleiben Entwürfe. Kein Graph-Aufruf, E-Mail-Versand oder aktiver Erinnerungsauftrag.</p>'.V::form('acceptance_seed','<label class="check"><input type="checkbox" name="confirm" value="1" required> Ich habe ein Datenbank- und Dateibackup erstellt und möchte die Abnahmedaten einmalig anlegen.</label>','Abnahmedaten anlegen'));
    }
    public function apply():array {
        $this->guard();$s=$this->s;if($this->done())return ['already'=>true];
        $f=json_decode(file_get_contents($this->folder.'/fixture.json'),true,32,JSON_THROW_ON_ERROR);
        $base=json_decode(file_get_contents($this->folder.'/landing.json'),true,32,JSON_THROW_ON_ERROR);
        foreach($f['sessionTypes'] as $type)if(!array_filter($f['sessions'],fn($e)=>$e['typeId']===$type['id']))throw new \InvalidArgumentException('Für einen Beispiel-Sprechstundentyp fehlt der Termin im Datensatz.');
        $images=[];foreach(['organization_logo'=>'logo.webp','internal_avatar'=>'profile.webp','public_avatar'=>'avatar.png'] as $kind=>$name){
            $owner=$kind==='organization_logo'?$s->org:$s->actor();
            if(!PortalImages::exists($s,$kind,$owner))$images[$kind]=['owner'=>$owner,'png'=>PortalImages::normalize(file_get_contents($this->folder.'/'.$name),$kind==='internal_avatar'?768:2048)];
        }
        return PortalImages::transaction($s,function(array &$files)use($s,$f,$base,$images){
            if($this->done())return ['already'=>true];
            $users=[1=>$s->actor()];$types=[];$contacts=[];$topics=[];
            // Explicit staging setup: preserve role and existing credentials; add only advisor membership.
            $s->run("INSERT INTO roles(code) VALUES('advisor') ON DUPLICATE KEY UPDATE id=LAST_INSERT_ID(id)");
            $role=$s->one("SELECT id FROM roles WHERE code='advisor'")['id'];
            $s->run('INSERT IGNORE INTO user_roles(user_id,role_id) VALUES(?,?)',[$s->actor(),$role]);
            foreach($f['users'] as $u){
                if($u['id']!==1){
                    $found=$s->one('SELECT id FROM users WHERE organization_id=? AND email=?',[$s->org,$u['email']]);
                    $users[$u['id']]=$found?(int)$found['id']:Users::create($s->db,$s->org,$u['email'],bin2hex(random_bytes(24)),$u['id']===2?'advisor':'viewer');
                    if($u['id']===2&&!in_array('advisor',PortalAuth::roles($s->db,$users[2]),true))throw new \InvalidArgumentException('Das vorhandene Beispielkonto ist kein aktiver Berater.');
                }
                $id=$users[$u['id']];
                if(!isset(Organization::settings($s->db,$s->org)['personal_'.$id]))$s->setting('personal_'.$id,json_encode(array_replace(PersonalPortal::DEFAULT,['name'=>$u['name']]),JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE));
                if($u['id']!==3)$s->run('INSERT IGNORE INTO advisor_profiles(user_id,public_name,public_email,public_phone,bio,published) VALUES(?,?,?,?,?,0)',[$id,$u['name'],$u['id']===1?$base['profile']['email']:'',$u['id']===1?$base['profile']['phone']:'','']);
            }
            foreach(['consultations','appointments','contacts','questions','calendar','reminders','reports'] as $module)$s->run('INSERT INTO organization_modules(organization_id,module_code,enabled) VALUES(?,?,1) ON DUPLICATE KEY UPDATE enabled=1',[$s->org,$module]);
            foreach($images as $kind=>$image)if(!PortalImages::exists($s,$kind,$image['owner']))PortalImages::saveLocked($s,$kind,$image['owner'],$image['png'],$files);
            $design=ThemeDesign::validated(array_replace(ThemeDesign::DEFAULT,$base['design']));
            foreach($f['sessionTypes'] as $t){
                $old=$s->one('SELECT id FROM consultation_types WHERE organization_id=? AND name=?',[$s->org,$t['name']]);
                $id=$old?(int)$old['id']:ConsultationTypes::create($s->db,$s->org,$t['name'],60);$types[$t['id']]=$id;
                $existing=$s->one('SELECT id,draft_json FROM landing_page_records WHERE type_id=? AND organization_id=? ORDER BY id LIMIT 1',[$id,$s->org]);
                if(!$existing){
                    $l=$base['landing'];$l['title']=$t['name'];$l['open_settings']['host']=(string)$users[$t['advisor']];
                    if($t['id']===1){$dates=array_column(array_values(array_filter($f['sessions'],fn($e)=>$e['typeId']===1)),'date');$l['open_settings']['first']=min($dates);$l['open_settings']['last']=max($dates);}
                    if($t['id']!==1){
                        $l['lead']=$t['description'];$l['intro']=$t['description'];$l['question_label']='Was möchten Sie wissen?';$l['join_label']='Zur Sprechstunde';
                        $dates=array_column(array_values(array_filter($f['sessions'],fn($e)=>$e['typeId']===$t['id'])),'date');
                        $l['open_settings']['first']=min($dates);$l['open_settings']['last']=max($dates);$l['open_settings']['repeat']='once';
                        $l['open_settings']['start']=$t['start'];$l['open_settings']['end']=$t['end'];
                    }
                    $pageId=$s->saveLandingLocked($id,$l,false,0);
                    $r=$s->one('SELECT draft_json FROM landing_page_records WHERE id=?',[$pageId]);$draft=json_decode($r['draft_json'],true,16,JSON_THROW_ON_ERROR);$draft['design']=$design;
                    $s->run('UPDATE landing_page_records SET draft_json=? WHERE id=?',[json_encode($draft,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE),$pageId]);
                }
                // Fill an absent draft schedule only; never change content or the published snapshot.
                $existing=$s->one('SELECT id,draft_json FROM landing_page_records WHERE type_id=? AND organization_id=? ORDER BY id LIMIT 1',[$id,$s->org]);
                if($existing){
                    $draft=json_decode($existing['draft_json'],true,16,JSON_THROW_ON_ERROR);
                    if(empty($draft['open'])){
                        $open=$base['landing']['open_settings'];$open['host']=(string)$users[$t['advisor']];
                        if($t['id']===1){$dates=array_column(array_values(array_filter($f['sessions'],fn($e)=>$e['typeId']===1)),'date');$open['first']=min($dates);$open['last']=max($dates);}
                        if($t['id']!==1){
                            $dates=array_column(array_values(array_filter($f['sessions'],fn($e)=>$e['typeId']===$t['id'])),'date');
                            $open['first']=min($dates);$open['last']=max($dates);$open['repeat']='once';$open['start']=$t['start'];$open['end']=$t['end'];
                        }
                        $draft['open']=OpenConsultation::validated($s,$open);
                        OpenConsultation::assertUnoccupied($s,$draft['open'],(int)$existing['id']);
                        $s->run('UPDATE landing_page_records SET draft_json=? WHERE id=?',[json_encode($draft,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE),(int)$existing['id']]);
                    }
                }
                $template=$t['name'].' – Design';
                if(!$s->one('SELECT id FROM theme_templates WHERE organization_id=? AND name=?',[$s->org,$template]))ThemeDesigner::insertLocked($s,['format'=>ThemeDesign::FORMAT,'name'=>$template,'design'=>$design]);
            }
            foreach($f['topics'] as $t){
                $s->run('INSERT IGNORE INTO consultation_topics(organization_id,name) VALUES(?,?)',[$s->org,$t['name']]);$tid=(int)$s->one('SELECT id FROM consultation_topics WHERE organization_id=? AND name=?',[$s->org,$t['name']])['id'];
                $s->run('INSERT IGNORE INTO type_topics(type_id,topic_id) VALUES(?,?)',[$types[1],$tid]);$topics[]=$tid;
            }
            foreach($f['contacts'] as $c)$contacts[$c['id']]=Contacts::createOrFind($s->db,$s->org,$c['email'],$c['first'].' '.$c['last']);
            foreach($f['questions'] as $q){
                if($s->one('SELECT id FROM questions WHERE organization_id=? AND contact_id=? AND type_id=? AND body=?',[$s->org,$contacts[$q['contact']],$types[$q['typeId']],$q['text']]))continue;
                $id=Questions::create($s->db,$s->org,$contacts[$q['contact']],$types[$q['typeId']],$q['text'],$q['text']);
                $status=['Offen'=>'open','Erledigt'=>'closed','In Bearbeitung'=>'in_progress'][$q['status']];
                $s->run('UPDATE questions SET status=? WHERE id=?',[$status,$id]);
                $s->run('INSERT INTO question_assignments(question_id,advisor_id) VALUES(?,?)',[$id,$users[$q['owner']]]);$s->audit('question.created','question',$id);
            }
            foreach($f['hours'] as $h){
                $id=$users[$h['advisor']];
                if($s->one('SELECT id FROM working_hours WHERE organization_id=? AND advisor_id=? LIMIT 1',[$s->org,$id]))continue;
                foreach($h['days'] as $day)$s->run('INSERT INTO working_hours(organization_id,advisor_id,weekday,start_time,end_time) VALUES(?,?,?,?,?)',[$s->org,$id,$day,$h['start'],$h['end']]);
            }
            $zone=$s->organization()['timezone'];$tz=new \DateTimeZone($zone);
            $block=function(?int $owner,\DateTimeImmutable $a,\DateTimeImmutable $b,string $kind,string $label)use($s){
                $from=PortalStore::utc($a);$to=PortalStore::utc($b);
                if(!$s->one('SELECT id FROM calendar_blocks WHERE organization_id=? AND advisor_id <=> ? AND starts_at=? AND ends_at=? AND kind=?',[$s->org,$owner,$from,$to,$kind])&&!$s->one("SELECT id FROM consultation_slots WHERE organization_id=? AND (? IS NULL OR advisor_id=?) AND status<>'cancelled' AND starts_at<? AND ends_at>? LIMIT 1",[$s->org,$owner,$owner,$to,$from]))
                    $s->run('INSERT INTO calendar_blocks(organization_id,advisor_id,starts_at,ends_at,kind,label) VALUES(?,?,?,?,?,?)',[$s->org,$owner,$from,$to,$kind,$label]);
            };
            foreach($f['absences'] as $a)$block($users[$a['advisor']],new \DateTimeImmutable($a['start'],$tz),(new \DateTimeImmutable($a['end'],$tz))->modify('+1 day'),'absence',$a['kind'].' · Vertretung: Alex Beispiel');
            foreach($f['holidays'] as $date)$block(null,new \DateTimeImmutable($date,$tz),(new \DateTimeImmutable($date,$tz))->modify('+1 day'),'holiday',$f['holidayInfo'][$date]??'Feiertag');
            foreach($f['outlook'] as $o)if($o['busy']){
                $a=CalendarRules::local($o['date'],$o['time'],$zone);
                $block($users[$o['advisor']],$a,$a->modify('+'.$o['duration'].' minutes'),'external',$o['private']?'Reserviert':$o['title']);
            }
            // Demo booking is deliberately inserted without delivery jobs or a real Outlook event.
            foreach($f['bookings'] as $b){
                $a=CalendarRules::local($b['date'],$b['time'],$zone);$end=$a->modify('+'.$b['duration'].' minutes');$start=PortalStore::utc($a);$finish=PortalStore::utc($end);$owner=$users[$b['advisor']];
                if($s->one("SELECT id FROM consultation_slots WHERE organization_id=? AND advisor_id=? AND status<>'cancelled' AND starts_at<? AND ends_at>? LIMIT 1",[$s->org,$owner,$finish,$start])||$s->one('SELECT id FROM calendar_blocks WHERE organization_id=? AND (advisor_id=? OR advisor_id IS NULL) AND starts_at<? AND ends_at>? LIMIT 1',[$s->org,$owner,$finish,$start]))continue;
                $s->run("INSERT INTO consultation_slots(organization_id,type_id,advisor_id,starts_at,ends_at,status) VALUES(?,?,?,?,?,'booked')",[$s->org,$types[1],$owner,$start,$finish]);$slot=$s->id();
                $s->run('INSERT INTO bookings(slot_id,contact_id) VALUES(?,?)',[$slot,$contacts[$b['contact']]]);$booking=$s->id();DeliveryQueue::identity($s,$booking);$s->audit('booking.created','booking',$booking);
            }
            foreach($f['reminders'] as $r){
                // No fabricated consent: pending, no scheduled delivery.
                $s->run("INSERT IGNORE INTO reminder_subscriptions(contact_id,type_id,status,token_hash) VALUES(?,?,'pending',?)",[$contacts[$r['contact']],$types[$r['typeId']],hash('sha256',random_bytes(32))]);
            }
            $s->setting(self::KEY,gmdate('c'));$s->audit('acceptance.data_created','organization',$s->org);
            return ['offers'=>count($types),'contacts'=>count($contacts),'questions'=>count($f['questions'])];
        });
    }
}
