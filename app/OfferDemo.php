<?php
declare(strict_types=1);
namespace SprechstundenManager;
use SprechstundenManager\PortalView as V;
/** Import explicit organization-owned sample data, never implicit installation defaults. */
final class OfferDemo {
    const FORMAT='sprechstunden-manager/offer-demo/v1', MAX_BYTES=64*1024;
    public static function form(PortalStore $s):string {
        return V::panel('Vollständiges Angebot importieren','<form method="post" enctype="multipart/form-data" class="form"><input type="hidden" name="csrf" value="'.V::e(Security::csrf()).'"><input type="hidden" name="action" value="offer_demo_import"><label>Demodatensatz (JSON aus dem Update)<input type="file" name="demo_file" accept=".json,application/json" required></label>'.V::select('host','Vorhandenes Benutzerkonto / Gastgeber',OpenConsultation::hosts($s),$s->actor()).V::field('teams_link','Echter Teams-Besprechungslink (optional)','','url',false).'<label>Organisationslogo (Bilddatei)<input type="file" name="demo_logo" accept="image/png,image/jpeg,image/webp"></label><label>Internes Profilbild (Bilddatei)<input type="file" name="demo_profile" accept="image/png,image/jpeg,image/webp"></label><label>Öffentlicher Avatar (Bilddatei)<input type="file" name="demo_avatar" accept="image/png,image/jpeg,image/webp"></label><label class="check"><input type="checkbox" name="branding" value="1" checked> Markenname und alle drei separaten Bilddateien übernehmen (vorhandene ersetzen)</label><label class="check"><input type="checkbox" name="publish" value="1"> Öffentliche Landingpage und Gastgeberprofil sofort veröffentlichen</label><p class="muted">Legt Angebot, Designvorlage, Entwurf und öffentliches Gastgeberprofil als normale Datenbankeinträge an. Ein vorhandenes öffentliches Profil wird aktualisiert. Kein Passwort, kein Graph-Aufruf, kein Versand. Ohne Teams-Link bleibt die Teilnahme deaktiviert.</p><div class="actions"><button class="save" data-confirm="Demodatensatz und Gastgeberprofil wirklich anlegen?">Demodatensatz anlegen</button></div></form>');
    }
    public static function import(PortalStore $s,string $raw,int $host,string $link,bool $branding,bool $publish,array $imageFiles=[]):int {
        $s->requireRole('administrator');$s->requireModule('consultations');PortalController::profilePermit($s,$host);
        if(strlen($raw)>self::MAX_BYTES)throw new \InvalidArgumentException('Demo-Datei zu groß.');
        $doc=json_decode($raw,true,24,JSON_THROW_ON_ERROR);
        if(!is_array($doc)||($doc['format']??null)!==self::FORMAT||array_diff(array_keys($doc),['format','name','duration','brand','profile','landing','design']))throw new \InvalidArgumentException('Ungültiger Demodatensatz.');
        foreach(['name','brand'] as $k)if(!is_string($doc[$k]??null))throw new \InvalidArgumentException('Ungültiger Demo-Name.');
        $name=ContactInput::name($doc['name']);$brand=ContactInput::name($doc['brand']);$duration=$doc['duration']??null;
        if(!is_int($duration))throw new \InvalidArgumentException('Ungültige Dauer.');
        if(!is_array($doc['design']??null))throw new \InvalidArgumentException('Design fehlt.');$design=ThemeDesign::validated(array_replace(ThemeDesign::DEFAULT,$doc['design']));$profile=$doc['profile']??null;$landing=$doc['landing']??null;
        if(!is_array($profile)||!is_array($landing)||array_diff(array_keys($profile),['name','email','phone','bio']))throw new \InvalidArgumentException('Ungültige Profildaten.');
        foreach(['name','email','phone','bio'] as $k)if(!is_string($profile[$k]??null))throw new \InvalidArgumentException('Ungültige Profildaten.');
        $profile=['name'=>ContactInput::name($profile['name']),'email'=>$profile['email']!==''?ContactInput::email($profile['email']):'','phone'=>PortalStore::text($profile['phone'],80,false),'bio'=>PortalStore::text($profile['bio'],5000,false)];
        $images=[];
        if($branding)foreach(['organization_logo','internal_avatar','public_avatar'] as $kind){
            $bytes=$imageFiles[$kind]??null;
            if(!is_string($bytes)||$bytes==='')throw new \InvalidArgumentException('Separate Bilddatei fehlt oder ist ungültig: '.$kind);
            $owner=$kind==='organization_logo'?$s->org:$host;PortalImages::permitted($s,$kind,$owner);
            $images[$kind]=['owner'=>$owner,'png'=>PortalImages::normalize($bytes,$kind==='internal_avatar'?768:2048)];
        }
        $open=$landing['open_settings']??null;
        if(!is_array($open))throw new \InvalidArgumentException('Offene Sprechstunde fehlt.');
        $open['host']=(string)$host;$open['link']=OpenConsultation::url($link);
        $zone=new \DateTimeZone($s->organization()['timezone']);
        if(!is_string($open['first']??null)||!is_string($open['last']??null))throw new \InvalidArgumentException('Terminserie fehlt.');
        $first=OpenConsultation::date($open['first']);$last=OpenConsultation::date($open['last']);
        if($last<(new \DateTimeImmutable('today',$zone))->format('Y-m-d')){
            $a=new \DateTimeImmutable('next monday',$zone);$open['first']=$a->format('Y-m-d');$open['last']=$a->modify('+12 weeks')->format('Y-m-d');
        }
        $landing['open_settings']=$open;
        return PortalImages::transaction($s,function(array &$files)use($s,$host,$name,$brand,$duration,$profile,$landing,$design,$images,$branding,$publish){
            PortalController::profilePermit($s,$host);
            if($s->one('SELECT id FROM consultation_types WHERE organization_id=? AND name=?',[$s->org,$name]))throw new \InvalidArgumentException('Dieses Angebot existiert bereits. Bitte vorhandenes Angebot duplizieren oder umbenennen.');
            $templateName=$name.' – Design';
            if($s->one('SELECT id FROM theme_templates WHERE organization_id=? AND name=?',[$s->org,$templateName]))throw new \InvalidArgumentException('Gleichnamige Designvorlage vorhanden. Bitte zuerst umbenennen oder löschen.');
            // Existing account stays intact: no credential or role write.
            $old=$s->one('SELECT published FROM advisor_profiles WHERE user_id=?',[$host]);
            $s->run('INSERT INTO advisor_profiles(user_id,public_name,public_email,public_phone,bio,published) VALUES(?,?,?,?,?,?) ON DUPLICATE KEY UPDATE public_name=VALUES(public_name),public_email=VALUES(public_email),public_phone=VALUES(public_phone),bio=VALUES(bio),published=VALUES(published)',[$host,$profile['name'],$profile['email'],$profile['phone'],$profile['bio'],(int)($publish||!empty($old['published']))]);
            $s->audit('profile.updated','user',$host);
            $pref=$s->one('SELECT setting_value FROM organization_settings WHERE organization_id=? AND setting_key=?',[$s->org,'personal_'.$host]);
            $prefs=$pref?PersonalPortal::validate(json_decode($pref['setting_value'],true,16,JSON_THROW_ON_ERROR)):PersonalPortal::DEFAULT;
            if($prefs['name']===''){$prefs['name']=$profile['name'];$s->setting('personal_'.$host,json_encode($prefs,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE));$s->audit('account.preferences','user',$host);}

            if($branding){Organization::saveBranding($s->db,$s->org,['brand_name'=>$brand]);foreach($images as $kind=>$image)PortalImages::saveLocked($s,$kind,$image['owner'],$image['png'],$files);}
            $id=ConsultationTypes::create($s->db,$s->org,$name,$duration);$s->audit('type.created','type',$id);
            $pageId=$s->saveLandingLocked($id,$landing,false,0);
            $row=$s->one('SELECT draft_json FROM landing_page_records WHERE id=?',[$pageId]);$draft=json_decode($row['draft_json'],true,16,JSON_THROW_ON_ERROR);$draft['design']=$design;
            $s->run('UPDATE landing_page_records SET draft_json=? WHERE id=?',[json_encode($draft,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE),$pageId]);
            ThemeDesigner::insertLocked($s,['format'=>ThemeDesign::FORMAT,'name'=>$templateName,'design'=>$design]);
            if($publish)$s->saveLandingLocked($id,$landing,true,$pageId);
            $s->audit('offer.demo_imported','type',$id);return $id;
        });
    }
    public static function duplicate(PortalStore $s,int $id,string $name):int{
        $s->requireRole('administrator');$name=ContactInput::name($name);
        return $s->transaction(function()use($s,$id,$name){
            $r=$s->type($id);if($s->one('SELECT id FROM consultation_types WHERE organization_id=? AND name=?',[$s->org,$name]))throw new \InvalidArgumentException('Name existiert bereits.');
            $new=ConsultationTypes::create($s->db,$s->org,$name,(int)$r['duration_minutes']);$s->audit('type.created','type',$new);
            $pages=$s->rows('SELECT draft_json FROM landing_page_records WHERE type_id=? ORDER BY id',[$id]);
            foreach($pages as $n=>$l){
                $d=json_decode($l['draft_json'],true,16,JSON_THROW_ON_ERROR);
                $d['title']=count($pages)===1?$name:mb_substr($d['title'].' – Kopie',0,190,'UTF-8');
                unset($d['open']); // A duplicate is content only, never another calendar reservation.
                $s->run('INSERT INTO landing_page_records(organization_id,type_id,draft_json) VALUES(?,?,?)',[$s->org,$new,json_encode($d,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE)]);
            }
            $s->run('INSERT INTO consultation_type_defaults(type_id,description,weekday,start_time,end_time,advisor_id) SELECT ?,description,weekday,start_time,end_time,advisor_id FROM consultation_type_defaults WHERE type_id=?',[$new,$id]);
            $s->run('INSERT INTO type_topics(type_id,topic_id) SELECT ?,topic_id FROM type_topics WHERE type_id=?',[$new,$id]);
            $s->run('INSERT INTO type_booking_policies(type_id,lead_hours,horizon_days,buffer_minutes,reminder_hours) SELECT ?,lead_hours,horizon_days,buffer_minutes,reminder_hours FROM type_booking_policies WHERE type_id=?',[$new,$id]);
            $announcement=$s->one('SELECT setting_value FROM organization_settings WHERE organization_id=? AND setting_key=?',[$s->org,'announcement_type_'.$id]);
            if($announcement)$s->setting('announcement_type_'.$new,$announcement['setting_value']);
            $s->audit('offer.duplicated','type',$new);return $new;
        });
    }
    public static function delete(PortalStore $s,int $id):void{
        $s->requireRole('administrator');
        $s->transaction(function()use($s,$id){
            $s->type($id);
            foreach(['consultation_slots','questions','session_series','reminder_subscriptions','open_session_plans'] as $table)if($s->one('SELECT type_id FROM '.$table.' WHERE type_id=? LIMIT 1',[$id]))throw new \InvalidArgumentException('Dieses Angebot hat Vorgänge. Bitte archivieren statt löschen.');
            if($s->one('SELECT id FROM landing_page_records WHERE type_id=? OR published_type_id=? LIMIT 1',[$id,$id])||$s->one('SELECT id FROM landing_page_versions WHERE type_id=? LIMIT 1',[$id]))throw new \InvalidArgumentException('Landingpages zuerst entfernen; veröffentlichte Historie bleibt erhalten. Bitte archivieren.');
            foreach(['landing_versions','landing_pages','type_topics','type_booking_policies'] as $table)$s->run('DELETE FROM '.$table.' WHERE type_id=?',[$id]);
            // Per-page overrides belong to independent page IDs, not type IDs.
            // Landing deletion removes them; deleting a type must not touch those keys.
            $s->run('DELETE FROM organization_settings WHERE organization_id=? AND setting_key=?',[$s->org,'announcement_type_'.$id]);
            $s->run('DELETE FROM consultation_types WHERE organization_id=? AND id=?',[$s->org,$id]);$s->audit('offer.deleted','type',$id);
        });
    }
}
