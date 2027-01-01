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
                    if(!$s->one('SELECT id FROM open_session_plans WHERE page_id=? LIMIT 1',[$existing['id']])){
                        $open=$base['landing']['open_settings'];$open['host']=(string)$users[$t['advisor']];
                        if($t['id']===1){$dates=array_column(array_values(array_filter($f['sessions'],fn($e)=>$e['typeId']===1)),'date');$open['first']=min($dates);$open['last']=max($dates);}
                        if($t['id']!==1){
                            $dates=array_column(array_values(array_filter($f['sessions'],fn($e)=>$e['typeId']===$t['id'])),'date');
                            $open['first']=min($dates);$open['last']=max($dates);$open['repeat']='once';$open['start']=$t['start'];$open['end']=$t['end'];
                        }
                        (new OpenSessionPlans($s))->legacy($id,(int)$existing['id'],OpenConsultation::validated($s,$open),false);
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

/** Separate optional data set for the staging portal. No external delivery jobs. */
final class PortalExamples {
    private const KEY='portal_examples_v1';
    public function __construct(private PortalStore $s){}
    public static function available():bool {
        return strtolower($_SERVER['HTTP_HOST']??'')==='sprechstunde.decke-wand-boden.de'
            || (PHP_SAPI==='cli-server'&&getenv('SM_TEST_HTTP')==='1'&&in_array($_SERVER['REMOTE_ADDR']??'',['127.0.0.1','::1'],true));
    }
    private function guard():void {
        $this->s->requireRole('administrator');
        if(!self::available()||!empty($this->s->user['mfa_setup_required']))throw new PortalDenied('Nur in der Testinstallation verfügbar.');
    }
    public function present():bool {
        return (bool)$this->s->one('SELECT setting_key FROM organization_settings WHERE organization_id=? AND setting_key=?',[$this->s->org,self::KEY]);
    }
    public function page():string {
        $this->guard();
        if($this->present()){
            $links='';
            foreach(['contacts'=>'Kontakte','questions'=>'Fragen','reports&year=all'=>'Auswertungen','reports&year=all&report_tab=participants'=>'Teilnehmer','sessions'=>'Sprechstunden','calendar'=>'Kalender','bookings'=>'Beratungstermine','reminders'=>'Erinnerungen','mail'=>'E-Mail-Vorlagen'] as $path=>$title)
                $links.='<a class="button" href="?page='.V::e($path).'">'.$title.'</a>';
            return V::panel('Demodaten vorhanden','<p>Die Beispiele sind bereits in der Testdatenbank gespeichert. Für den gesamten Verlauf in den Auswertungen „Alle Jahre“ auswählen.</p><div class="actions">'.$links.'</div>');
        }
        return V::panel('Demodaten für die Testinstallation',
            '<p>Ergänzt zwei Beispielberater, sechs Kontakte mit Fragen, vier Themen, zwei Landingpage-Entwürfe, Arbeitszeiten, Abwesenheiten, Beratungstermine und Sprechstunden mit Teilnahmehistorie.</p>'
            .'<p>Die Datensätze bleiben in dieser Datenbank und zählen in Statistiken mit. Es werden keine E-Mails verschickt, keine Microsoft-Konten verbunden und keine Landingpages veröffentlicht. Vorher die Testdatenbank sichern. Die Wiederherstellung der Sicherung entfernt die Beispiele und spätere Änderungen.</p>'
            .V::form('portal_examples_seed','<label><input type="checkbox" name="confirm" value="1" required> Ich möchte die Beispiele dauerhaft ergänzen und alle acht Module in dieser Testinstallation aktivieren.</label>','Demodaten anlegen'));
    }
    public function apply():void {
        $this->guard();$s=$this->s;
        $s->transaction(function()use($s){
            if($this->present())return;
            $org=$s->org;$tz=new \DateTimeZone($s->organization()['timezone']);
            $today=new \DateTimeImmutable('today',$tz);
            $base=$today->modify('next monday');
            $prefix=bin2hex(random_bytes(5));
            foreach(PortalStore::MODULES as $code)
                $s->run('INSERT INTO organization_modules(organization_id,module_code,enabled) VALUES(?,?,1) ON DUPLICATE KEY UPDATE enabled=1',[$org,$code]);
            $advisors=$topics=$types=$pages=$contacts=$emails=[];
            foreach(['Lea Sommer','Niklas Winter'] as $i=>$name){
                $email='demo-'.$prefix.'-berater'.$i.'@example.invalid';
                $advisor=$advisors[]=Users::create($s->db,$org,$email,bin2hex(random_bytes(28)),'advisor');
                $s->run('INSERT INTO advisor_profiles(user_id,public_name,public_email,bio,published) VALUES(?,?,?,?,0)',[$advisor,'Demo · '.$name,$email,'Fiktives Beraterprofil für die Testinstallation']);
                foreach(range(1,5) as $day)$s->run('INSERT INTO working_hours(organization_id,advisor_id,weekday,start_time,end_time) VALUES(?,?,?,?,?)',[$org,$advisor,$day,'08:00:00','17:00:00']);
                $away=$base->modify('+'.(4+$i*7).' days');
                $s->run("INSERT INTO calendar_blocks(organization_id,advisor_id,starts_at,ends_at,kind,label) VALUES(?,?,?,?,'absence',?)",[$org,$advisor,PortalStore::utc($away),PortalStore::utc($away->modify('+1 day')),'Demo · Fortbildung']);
            }
            $s->run("INSERT INTO calendar_periods(organization_id,starts_at,ends_at,kind,label,region,closed) VALUES(?,?,?,'school',?,?,0)",[$org,PortalStore::utc($base),PortalStore::utc($base->modify('+5 days')),'Demo · Schulferien','Beispielregion']);
            foreach(['KI im Büro','Datenschutz','Passwörter','Phishing'] as $title){
                $s->run('INSERT INTO consultation_topics(organization_id,name) VALUES(?,?)',[$org,'Demo · '.$title]);$topics[]=$s->id();
            }
            foreach(['Offene KI-Sprechstunde','IT-Sicherheit'] as $i=>$title){
                $title='Demo · '.$title;
                $type=$types[]=ConsultationTypes::create($s->db,$org,$title,60);
                foreach(array_slice($topics,2*$i,2) as $topic)$s->run('INSERT INTO type_topics(type_id,topic_id) VALUES(?,?)',[$type,$topic]);
                $pages[]=$s->saveLandingLocked($type,['title'=>$title,'lead'=>'Ihre Fragen im direkten Gespräch','intro'=>'Gemeinsam besprechen wir Beispiele aus dem Arbeitsalltag.','sections'=>['appointment','advisors','questions']],false,0);
                ThemeDesigner::insertLocked($s,['format'=>ThemeDesign::FORMAT,'name'=>$title.' – Design','design'=>ThemeDesign::DEFAULT]);
            }
            $names=['Mira Feld','Jan König','Emma Bauer','Paul Berg','Lina Wagner','Alex Sommer'];
            $subjects=['Wie erstelle ich ein Protokoll mit KI?','Woran erkenne ich Phishing?','Welche Daten darf ich eingeben?','Wie sichere ich mein Konto?','Wie fasse ich Dokumente zusammen?','Wie melde ich verdächtige Links?'];
            foreach($names as $i=>$name){
                $t=$i%2;$email=$emails[]='demo-'.$prefix.'-'.$i.'@example.invalid';
                $contact=$contacts[]=Contacts::createOrFind($s->db,$org,$email,'Demo · '.$name,'Demo · '.($t?'West':'Nord').' GmbH');
                $question=Questions::create($s->db,$org,$contact,$types[$t],'Demo · '.$subjects[$i],$subjects[$i].' Bitte zeigen Sie ein praktisches Beispiel.');
                $s->run('UPDATE questions SET status=? WHERE id=?',[['open','in_progress','closed'][$i%3],$question]);
                $s->run('INSERT INTO question_assignments(question_id,advisor_id) VALUES(?,?)',[$question,$advisors[$t]]);
                $s->audit('question.created','question',$question);
                $s->run("INSERT INTO reminder_subscriptions(contact_id,type_id,status,token_hash) VALUES(?,?,'pending',?)",[$contact,$types[$t],hash('sha256',random_bytes(32))]);
                $date=$base->modify((7*($i-3)+2).' days')->setTime(14,0);
                $s->run("INSERT INTO consultation_slots(organization_id,type_id,advisor_id,starts_at,ends_at,status) VALUES(?,?,?,?,?,'booked')",[$org,$types[$t],$advisors[$t],PortalStore::utc($date),PortalStore::utc($date->modify('+1 hour'))]);
                $slot=$s->id();$s->run('INSERT INTO bookings(slot_id,contact_id) VALUES(?,?)',[$slot,$contact]);$booking=$s->id();
                $s->run('INSERT INTO booking_details(booking_id,topic_id,topic_name,reminder_minutes,advisor_reminder) VALUES(?,?,?,30,0)',[$booking,$topics[2*$t],$t?'Demo · Passwörter':'Demo · KI im Büro']);
                DeliveryQueue::identity($s,$booking);$s->audit('booking.created','booking',$booking);
            }
            foreach([-63,-56,-49,-42,-35,-28,-21,-14,0,7,14,21] as $i=>$offset){
                $t=$i%2;$when=$base->modify($offset.' days')->setTime(11,0);
                $date=$when->format('Y-m-d');$a=PortalStore::utc($when);$b=PortalStore::utc($when->modify('+1 hour'));
                $cfg=OpenConsultation::validated($s,['enabled'=>'1','first'=>$date,'last'=>$date,'start'=>'11:00','end'=>'12:00','repeat'=>'once','format'=>'onsite','place'=>'Demo · Raum 1','host'=>(string)$advisors[$t],'link'=>'','exceptions'=>'']);
                $s->run('INSERT INTO open_session_plans(organization_id,type_id,page_id,advisor_id,status,config_json) VALUES(?,?,?,?,?,?)',[$org,$types[$t],$pages[$t],$advisors[$t],$offset<0?'planned':'draft',json_encode($cfg,JSON_THROW_ON_ERROR)]);
                $plan=$s->id();
                $s->run('INSERT INTO open_session_topics(plan_id,topic_id) VALUES(?,?)',[$plan,$topics[2*$t+intdiv($i,2)%2]]);
                $s->run('INSERT INTO open_session_occurrences(plan_id,local_date,starts_at,ends_at) VALUES(?,?,?,?)',[$plan,$date,$a,$b]);
                $occ=$s->id();
                if($offset>=0)continue;
                $s->run('INSERT INTO open_session_reports(occurrence_id,report_key,received_at,meeting_start,meeting_end) VALUES(?,?,?,?,?)',[$occ,hash('sha256',$prefix.'-report-'.$i),$b,$a,$b]);
                foreach(range(0,1+$i%3) as $n){
                    $j=($i+$n)%6;$join=PortalStore::utc($when->modify('+'.$n.' minutes'));$leave=PortalStore::utc($when->modify('+55 minutes'));$seconds=(55-$n)*60;
                    $s->run('INSERT INTO open_session_attendees(occurrence_id,record_key,participant_key,display_name,email,seconds_attended,first_join_at,last_leave_at,intervals_json) VALUES(?,?,?,?,?,?,?,?,?)',[$occ,hash('sha256',$prefix.'-'.$i.'-'.$n),hash('sha256',$emails[$j]),'Demo · '.$names[$j],$emails[$j],$seconds,$join,$leave,json_encode([['join'=>$join,'leave'=>$leave,'seconds'=>$seconds]],JSON_THROW_ON_ERROR)]);
                }
            }
            $s->setting(self::KEY,gmdate('c'));$s->audit('acceptance.data_created','organization',$org);
        });
    }
}
