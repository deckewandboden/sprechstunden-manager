<?php
declare(strict_types=1);
namespace SprechstundenManager;
use SprechstundenManager\PortalView as V;
/** Safe opt-in layout tokens. Original means R02; inherit means use the preceding scope. */
final class LandingLayout {
    const HORIZONTAL=['original'=>'Original R02','left'=>'Links','center'=>'Mitte','right'=>'Rechts'];
    const OPTIONAL=self::HORIZONTAL+['off'=>'Aus'];
    const VERTICAL=['original'=>'Original R02','top'=>'Oben','center'=>'Mittellinie','bottom'=>'Unten'];
    const OPTIONS=[
        'avatar_position'=>self::OPTIONAL,'avatar_vertical'=>self::VERTICAL,
        'avatar_mobile'=>['original'=>'Original R02','top'=>'Über dem Inhalt','bottom'=>'Unter dem Inhalt'],
        'nameplate_position'=>self::OPTIONAL,'nameplate_vertical'=>self::VERTICAL,'nameplate_area'=>['portrait'=>'Avatarbereich','hero'=>'Gesamter Hauptbereich'],
        'hero_content_vertical'=>self::VERTICAL,'hero_heading_align'=>self::HORIZONTAL,
        'hero_eyebrow_align'=>self::OPTIONAL,'hero_lead_align'=>self::OPTIONAL,
        'hero_intro_align'=>self::OPTIONAL,'hero_claim_align'=>self::OPTIONAL,
        'hero_appointment_align'=>self::HORIZONTAL,'hero_actions_align'=>self::HORIZONTAL,
        'hero_appointment_position'=>['original'=>'Original R02','top'=>'Über dem Einführungstext','bottom'=>'Unter dem Einführungstext'],
        'question_layout'=>['original'=>'Original R02','form-left'=>'Formular links','form-right'=>'Formular rechts','form-top'=>'Formular oben','form-bottom'=>'Formular unten'],
        'question_heading_align'=>self::HORIZONTAL,
        'header_brand_align'=>self::HORIZONTAL,'header_contact_align'=>self::OPTIONAL,
        'footer_text_align'=>self::HORIZONTAL,'footer_links_align'=>self::HORIZONTAL
    ];
    const DEFAULT=[
        'avatar_position'=>'original','avatar_vertical'=>'original','avatar_mobile'=>'original','nameplate_position'=>'original','nameplate_vertical'=>'original','nameplate_area'=>'portrait',
        'hero_content_vertical'=>'original','hero_heading_align'=>'original','hero_eyebrow_align'=>'original','hero_lead_align'=>'original','hero_intro_align'=>'original','hero_claim_align'=>'original',
        'hero_appointment_align'=>'original','hero_actions_align'=>'original','hero_appointment_position'=>'original','question_layout'=>'original','question_heading_align'=>'original',
        'header_brand_align'=>'original','header_contact_align'=>'original','footer_text_align'=>'original','footer_links_align'=>'original'
    ];
    const LABELS=[
        'avatar_position'=>'Avatar – horizontal','avatar_vertical'=>'Avatar – vertikal','avatar_mobile'=>'Avatar – mobil',
        'nameplate_position'=>'Namensschild – horizontal','nameplate_vertical'=>'Namensschild – vertikal','nameplate_area'=>'Bezug','hero_content_vertical'=>'Hauptinhalt – vertikal',
        'hero_heading_align'=>'Überschrift','hero_eyebrow_align'=>'Termin-Hinweis','hero_lead_align'=>'Unterüberschrift','hero_intro_align'=>'Einführung','hero_claim_align'=>'Zusatz / Claim',
        'hero_appointment_align'=>'Terminbox','hero_actions_align'=>'Aktionsschaltflächen','hero_appointment_position'=>'Terminblock – Reihenfolge','question_layout'=>'Fragebereich – Anordnung','question_heading_align'=>'Fragebereich – Text',
        'header_brand_align'=>'Header – Logo / Name','header_contact_align'=>'Header – Kontakt','footer_text_align'=>'Footer – Anschrift / Text','footer_links_align'=>'Footer – Rechtslinks'
    ];
    // Never let a person's display preferences hide the actual offer, actions, or required legal links.
    const PERSONAL_KEYS=['avatar_position','avatar_vertical','avatar_mobile','nameplate_position','nameplate_vertical','nameplate_area','hero_content_vertical','hero_heading_align','hero_eyebrow_align','hero_lead_align','hero_intro_align','hero_claim_align','hero_appointment_align','hero_actions_align','hero_appointment_position','question_layout','question_heading_align','header_brand_align','header_contact_align','footer_text_align','footer_links_align'];
    public static function clean(array $values):array {
        $out=[];
        foreach($values as $k=>$v){
            if($k==='public_role_label'){
                if(!is_string($v))throw new \InvalidArgumentException('Ungültige Funktionsbezeichnung.');
                $v=PortalStore::text($v,100,false);
                if(preg_match('/[\x00-\x1f\x7f]/u',$v))throw new \InvalidArgumentException('Ungültige Funktionsbezeichnung.');
                if($v!=='')$out[$k]=$v;
                continue;
            }
            if(isset(LandingStyle::DEFAULT[$k])&&!isset(LandingStyle::EXTENDED[$k])){if($v===''||$v==='inherit')continue;$out[$k]=LandingStyle::clean($k,$v);continue;}
            if(!in_array($k,self::PERSONAL_KEYS,true)||!is_string($v)||($v!=='inherit'&&!isset(self::OPTIONS[$k][$v])))throw new \InvalidArgumentException('Ungültige persönliche Layoutauswahl.');
            if($v!=='inherit')$out[$k]=$v;
        }return $out;
    }
    public static function merge(array $design,array ...$scopes):array {
        $label='';$keys=[];
        foreach($scopes as $scope)foreach(self::clean($scope) as $k=>$v){
            if($k==='public_role_label')$label=$v;
            else{$design[$k]=$v;$keys[$k]=true;}
        }
        return ['design'=>$design,'label'=>$label,'keys'=>array_keys($keys)];
    }
    private static function key(int $id,int $type):string{return 'public_layout_'.$id.($type?'_'.$type:'');}
    public static function preferences(PortalStore $s,int $id,int $type=0):array {
        $r=$s->one('SELECT setting_value FROM organization_settings WHERE organization_id=? AND setting_key=?',[$s->org,self::key($id,$type)]);
        if(!$r)return [];
        $v=json_decode($r['setting_value'],true,16,JSON_THROW_ON_ERROR);
        return self::clean($v);
    }
    public static function resolve(PortalStore $s,array $design,int $id,int $type):array {
        return $id?self::merge($design,self::preferences($s,$id),$type?self::preferences($s,$id,$type):[]):self::merge($design);
    }
    /** Owner receives only offers they host or have an assigned appointment for. */
    public static function offers(PortalStore $s,int $id):array {
        if(!$s->enabled('consultations'))return [];
        $out=[];
        foreach($s->rows('SELECT l.id,t.id type_id,t.name,l.draft_json,l.published_json FROM consultation_types t JOIN landing_page_records l ON l.type_id=t.id WHERE t.organization_id=? AND t.active=1 ORDER BY t.name',[$s->org]) as $r){
            $offer=(int)$r['id'];$assigned=(bool)$s->one("SELECT id FROM open_session_plans WHERE organization_id=? AND page_id=? AND advisor_id=? AND status<>'cancelled' LIMIT 1",[$s->org,$offer,$id]);
            if($assigned||$s->one("SELECT id FROM consultation_slots WHERE organization_id=? AND type_id=? AND advisor_id=? AND status<>'cancelled' LIMIT 1",[$s->org,$r['type_id'],$id]))$out[$offer]=(json_decode($r['draft_json'],true)['title']??$r['name']);
        }return $out;
    }
    public static function save(PortalStore $s,int $id,int $type,array $f):void {
        PortalController::profilePermit($s,$id);
        $s->transaction(function()use($s,$id,$type,$f){
            if($type&&!isset(self::offers($s,$id)[$type]))throw new PortalDenied('Angebot ist diesem Profil nicht zugeordnet.');
            $mode=$f['layout_mode']??'';
            if(!in_array($mode,['default','individual'],true))throw new \InvalidArgumentException('Ungültiger Layoutmodus.');
            $values=[];
            if($mode==='individual'){
                foreach([...self::PERSONAL_KEYS,...array_keys(array_diff_key(LandingStyle::DEFAULT,LandingStyle::EXTENDED))] as $k)$values[$k]=$f[$k]??'inherit';
                $values['public_role_label']=$f['public_role_label']??'';
                $values=self::clean($values);
            }
            $s->setting(self::key($id,$type),json_encode((object)$values,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE));
            $s->audit('profile.layout_updated','user',$id);
        });
    }
    public static function forms(PortalStore $s,int $id,string $return):string {
        $h='<details class="theme-fields personal-layout-panel"><summary>Öffentliche Landingpage – persönliche Bausteine</summary><p>Standard übernimmt das Angebotsdesign. Individuell: nur gewählte Felder überschreiben. Angebote können eigene persönliche Ausnahmen erhalten. Bei veröffentlichtem Profil sofort wirksam.</p>';
        foreach([0=>'Alle zugeordneten Angebote']+self::offers($s,$id) as $type=>$name){
            $values=self::preferences($s,$id,(int)$type);
            $fields='<fieldset class="theme-fields form-wide"><legend>Allgemein</legend><div class="theme-field-grid">'.V::select('layout_mode','Designmodus',['default'=>'Standard übernehmen','individual'=>'Individuell'],$values?'individual':'default')
                .V::field('public_role_label','Öffentliche Funktion (z. B. Trainer, Coach, Berater)',$values['public_role_label']??'','text',false).'</div></fieldset>';
            $groups=['Avatar und Namensschild'=>array_slice(self::PERSONAL_KEYS,0,6),'Hauptinhalt und Texte'=>array_slice(self::PERSONAL_KEYS,6,6),'Termin und Fragebereich'=>array_slice(self::PERSONAL_KEYS,12,5),'Header und Footer'=>array_slice(self::PERSONAL_KEYS,17)];
            foreach($groups as $title=>$part){$fields.='<fieldset class="theme-fields form-wide"><legend>'.V::e($title).'</legend><div class="theme-field-grid">';foreach($part as $k)$fields.=V::select($k,self::LABELS[$k],['inherit'=>'Standard übernehmen']+self::OPTIONS[$k],$values[$k]??'inherit');$fields.='</div></fieldset>';}
            foreach(LandingStyle::GROUPS as $group=>$keys){$fields.='<details class="theme-fields form-wide"><summary>'.V::e($group).'</summary><div class="theme-field-grid">';foreach($keys as $k=>$label)$fields.=LandingStyle::field($k,$label,$values[$k]??'inherit',true);$fields.='</div></details>';}
            $h.='<details class="theme-fields" id="profile-layout-'.(int)$type.'"><summary>'.V::e($name).'</summary>'.V::form($return==='account'?'public_layout_self':'public_layout_admin',$fields,'Speichern',['id'=>$id,'offer'=>$type]).'</details>';
        }
        return $h.'</details>';
    }
}
