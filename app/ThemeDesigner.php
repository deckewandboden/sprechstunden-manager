<?php
declare(strict_types=1);
namespace SprechstundenManager;
require_once __DIR__.'/PortalStore.php';
require_once __DIR__.'/PortalView.php';
require_once __DIR__.'/ThemeDesign.php';
require_once __DIR__.'/ThemeFonts.php';
use SprechstundenManager\PortalView as V;
/** Global design is live; landing-specific design is part of the content draft/publication. Templates are copies. */
final class ThemeDesigner {
    const LIMIT=100;
    public function __construct(private PortalStore $s){}
    private function guard():void {
        $this->s->requireRole('administrator');
        if(!empty($this->s->user['mfa_setup_required']))throw new PortalDenied('Mehrfaktor-Anmeldung zuerst einrichten.');
    }
    public static function global(PortalStore $s):array{return ThemeDesign::fromSettings(Organization::settings($s->db,$s->org));}
    public static function effective(array $landing,array $global):array{return isset($landing['design'])?ThemeDesign::validated($landing['design']):$global;}
    private function draft(int $id):array{
        $s=$this->s;$s->requireModule('consultations');$s->type($id,true);
        $r=$s->one('SELECT draft_json FROM landing_pages WHERE type_id=?',[$id])??throw new \InvalidArgumentException('Zuerst einen Landingpage-Entwurf speichern.');
        return json_decode($r['draft_json'],true,16,JSON_THROW_ON_ERROR);
    }
    public function get(int $type=0):array {
        $this->guard();$global=self::global($this->s);
        return $type?self::effective($this->draft($type),$global):$global;
    }
    public static function persistGlobal(PortalStore $s,array $design):void {
        $s->requireRole('administrator');if(!$s->db->inTransaction())throw new \LogicException('Theme transaction required');
        $d=ThemeDesign::validated($design);
        Organization::saveBranding($s->db,$s->org,array_intersect_key($d,array_flip(ThemeDesign::BASE)));
        $s->setting('theme_design',json_encode(ThemeDesign::extended($d),JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE));
    }
    public function save(int $type,array $design):void {
        $this->guard();$s=$this->s;$d=ThemeDesign::validated($design);
        $s->transaction(function()use($s,$type,$d){
            if($type){
                $draft=$this->draft($type);$draft['design']=$d;
                $s->run('UPDATE landing_pages SET draft_json=? WHERE type_id=?',[json_encode($draft,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE),$type]);
                $s->audit('theme.landing_draft_saved','type',$type);
            }else{
                self::persistGlobal($s,$d);$s->audit('theme.organization_saved','organization',$s->org);
            }
        });
    }
    public function inherit(int $type):void {
        $this->guard();$s=$this->s;if(!$type)throw new \InvalidArgumentException('Landingpage fehlt.');
        $s->transaction(function()use($s,$type){$draft=$this->draft($type);unset($draft['design']);$s->run('UPDATE landing_pages SET draft_json=? WHERE type_id=?',[json_encode($draft,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE),$type]);$s->audit('theme.landing_inherit_draft','type',$type);});
    }
    public function templates():array {
        $this->guard();return $this->s->rows('SELECT id,name,updated_at,design_json FROM theme_templates WHERE organization_id=? ORDER BY name,id',[$this->s->org]);
    }
    public function template(int $id):array{
        $this->guard();return $this->s->one('SELECT id,name,design_json FROM theme_templates WHERE organization_id=? AND id=?',[$this->s->org,$id])??throw new \InvalidArgumentException('Designvorlage nicht gefunden.');
    }
    public static function insertLocked(PortalStore $s,array $doc):int {
        $s->requireRole('administrator');if(!$s->db->inTransaction())throw new \LogicException('Template transaction required');$t=ThemeDesign::template($doc);
        if((int)$s->one('SELECT COUNT(*) n FROM theme_templates WHERE organization_id=?',[$s->org])['n']>=self::LIMIT)throw new \InvalidArgumentException('Maximal 100 Designvorlagen.');
        if($s->one('SELECT id FROM theme_templates WHERE organization_id=? AND name=?',[$s->org,$t['name']]))throw new \InvalidArgumentException('Eine Designvorlage mit diesem Namen existiert bereits.');
        $s->run('INSERT INTO theme_templates(organization_id,name,design_json) VALUES(?,?,?)',[$s->org,$t['name'],ThemeDesign::json($t['design'])]);
        $id=$s->id();$s->audit('theme.template_created','theme_template',$id);return $id;
    }
    public function saveTemplate(string $name,array $design,int $replace=0):int {
        $this->guard();$s=$this->s;$t=ThemeDesign::template(['format'=>ThemeDesign::FORMAT,'name'=>$name,'design'=>$design]);
        return $s->transaction(function()use($s,$t,$replace){
            if(!$replace)return self::insertLocked($s,$t);
            $this->template($replace);
            if($s->one('SELECT id FROM theme_templates WHERE organization_id=? AND name=? AND id<>?',[$s->org,$t['name'],$replace]))throw new \InvalidArgumentException('Eine Designvorlage mit diesem Namen existiert bereits.');
            $s->run('UPDATE theme_templates SET name=?,design_json=?,updated_at=UTC_TIMESTAMP() WHERE organization_id=? AND id=?',[$t['name'],ThemeDesign::json($t['design']),$s->org,$replace]);
            $s->audit('theme.template_updated','theme_template',$replace);return $replace;
        });
    }
    public function import(string $json):int {
        $this->guard();$t=ThemeDesign::decode($json);return $this->s->transaction(fn()=>self::insertLocked($this->s,$t));
    }
    public function delete(int $id):void {
        $this->guard();$s=$this->s;$s->transaction(function()use($s,$id){$this->template($id);$s->run('DELETE FROM theme_templates WHERE organization_id=? AND id=?',[$s->org,$id]);$s->audit('theme.template_deleted','theme_template',$id);});
    }
    public function export(int $template=0,int $type=0):string {
        $this->guard();if($type&&$template)throw new \InvalidArgumentException('Nur ein Exportziel auswählen.');
        if($template){$t=$this->template($template);$name=$t['name'];$d=json_decode($t['design_json'],true,16,JSON_THROW_ON_ERROR);}
        else{$name=$type?'Landingpage-Design':'Organisationsdesign';$d=$this->get($type);}
        return json_encode(ThemeDesign::template(['format'=>ThemeDesign::FORMAT,'name'=>$name,'design'=>$d]),JSON_THROW_ON_ERROR|JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE);
    }
    public static function formDesign(array $f):array {
        $d=[];foreach(ThemeDesign::DEFAULT as $k=>$v)$d[$k]=$f[$k]??((isset(ThemeDesign::EXTRA[$k])||isset(PortalPalette::DEFAULT[$k])||isset(LandingLayout::DEFAULT[$k]))?$v:null);
        return ThemeDesign::validated($d);
    }
    private static function selection(array $f,string $key):int {
        $v=$f[$key]??'0';if($v==='0')return 0;return PortalStore::positive($v);
    }
    public function act(string $action,array $fields):string {
        $this->guard();$type=self::selection($fields,'theme_type');
        if($type)$this->draft($type);
        $get=static function(string $k)use($fields):string{$value=$fields[$k]??'';if(!is_string($value))throw new \InvalidArgumentException('Ungültige Eingabe.');return $value;};
        if($action==='theme_inherit')$this->inherit($type);
        elseif($action==='theme_template_delete')$this->delete(PortalStore::positive($get('template_id')));
        elseif($action==='theme_save'){
            $design=self::formDesign($fields);
            $operation=$get('theme_operation');
            if($operation==='template_new'||$operation==='template_update'){
                $id=$this->saveTemplate($get('template_name'),$design,$operation==='template_update'?PortalStore::positive($get('template_id')):0);
                return '?page=theme&theme_type='.$type.'&theme_template='.$id;
            }
            if($operation!==''&&$operation!=='save')throw new \InvalidArgumentException('Ungültige Designaktion.');
            $this->save($type,$design);
        }else throw new PortalDenied('Ungültige Designaktion.');
        return '?page=theme&theme_type='.$type;
    }
    private static function field(array $d,string $key,string $label):string {
        if(isset(LandingStyle::DEFAULT[$key]))return LandingStyle::field($key,$label,$d[$key]);
        if(in_array($key,ThemeDesign::SCALE_FIELDS,true))return '<label class="theme-pattern-scale" for="'.V::e($key).'">'.V::e($label).'<span class="pattern-size-slider"><input type="range" name="'.V::e($key).'" id="'.V::e($key).'" min="25" max="400" step="1" value="'.V::e($d[$key]).'"><output for="'.V::e($key).'">'.V::e($d[$key]).' %</output></span><small>25–400 %, 100 % = Originalgröße</small></label>';
        if(in_array($key,ThemeDesign::COLORS,true))return '<label class="color-field">'.V::e($label).'<input type="color" name="'.V::e($key).'" value="'.V::e($d[$key]).'"><output class="color-value">'.V::e($d[$key]).'</output></label>';
        if(isset(ThemeDesign::NUMBER_RANGES[$key])){[$min,$max]=ThemeDesign::NUMBER_RANGES[$key];return '<label>'.V::e($label).'<input type="number" step="1" min="'.$min.'" max="'.$max.'" name="'.V::e($key).'" value="'.V::e($d[$key]).'" required></label>';}
        if(isset(ThemeDesign::OPTIONS[$key]))return V::select($key,$label,ThemeDesign::OPTIONS[$key],$d[$key]);
        return V::field($key,$label,$d[$key],'text',false);
    }
    private static function group(array $d,string $title,array $fields):string {
        $h='<fieldset class="theme-fields"><legend>'.V::e($title).'</legend><div class="theme-field-grid">';
        foreach($fields as $key=>$label)$h.=self::field($d,$key,$label);
        return $h.'</div></fieldset>';
    }
    public function render(array $filters):string {
        $this->guard();$s=$this->s;$type=self::selection($filters,'theme_type');$template=self::selection($filters,'theme_template');
        $draft=$type?$this->draft($type):null;$d=$this->get($type);$selected=null;
        if($template){$selected=$this->template($template);$d=ThemeDesign::validated(json_decode($selected['design_json'],true,16,JSON_THROW_ON_ERROR));}
        $types=$s->enabled('consultations')?$s->rows('SELECT t.id,t.name FROM consultation_types t JOIN landing_pages l ON l.type_id=t.id WHERE t.organization_id=? AND t.active=1 ORDER BY t.name',[$s->org]):[];
        $target=[0=>'Organisation (Standard)']+V::options($types);
        $switch='<form method="get" class="form"><input type="hidden" name="page" value="theme">'.V::select('theme_type','Designbereich',$target,$type).'<button>Öffnen</button></form>';
        $state=$type?($draft&&isset($draft['design'])?'Eigenständiges Design im Entwurf.':'Entwurf verwendet das Organisationsdesign.'):'Standard für Portal und alle Landingpages ohne eigenes Design.';
        $h=V::panel('Designbereich',$switch.'<p>'.V::e($state).' '.($type?'Änderungen werden erst mit der Landingpage veröffentlicht.':'Speichern aktualisiert das Organisationsdesign sofort.').'</p>'.($type?'<div class="theme-links"><a class="button" href="?preview='.$type.'">Gespeicherten Entwurf ansehen</a><a class="button" href="?page=landing">Zur Veröffentlichung</a></div>'.(isset($draft['design'])?V::form('theme_inherit','','Organisationsdesign übernehmen',['theme_type'=>$type],true):''):''));
        $templates=$this->templates();$options=[0=>'Gespeicherten Stand laden']+V::options($templates);
        $h.=V::panel('Designvorlagen','<form method="get" class="form"><input type="hidden" name="page" value="theme"><input type="hidden" name="theme_type" value="'.$type.'">'.V::select('theme_template','Vorlage zur Bearbeitung laden',$options,$template).'<button>Laden</button></form><p class="muted">Laden ändert noch kein aktives Design. Vorlagen enthalten nur Designwerte und die eingegebenen Header-/Footertexte, keine Logos, Kontakte oder Zugangsdaten.</p>'.($selected?'<p class="notice">Vorlage „'.V::e($selected['name']).'“ geladen. Erst Speichern übernimmt das Design.</p>':''));
        $fields='<div class="theme-actions"><button type="button" data-r02-design>Originalfarben netstyle R02 laden</button></div>'.self::group($d,'Farben und Darstellung',['theme'=>'Darstellung','density'=>'Dichte (Portal)','primary_color'=>'Primärfarbe','secondary_color'=>'Sidebarfarbe','button_color'=>'Landingpage-Buttonfarbe'])
            .self::group($d,'Helles Design',['light_background'=>'Seitenhintergrund','light_panel'=>'Karten und Formulare','light_text'=>'Textfarbe'])
            .self::group($d,'Dunkles Design',['dark_background'=>'Seitenhintergrund','dark_panel'=>'Karten und Formulare','dark_text'=>'Textfarbe'])
            .self::group($d,'Landingpage – Typografie und Layout',['font_family'=>'Schriftfamilie','font_size'=>'Grundschrift (Landingpage)','heading_size'=>'Überschrift','corner_radius'=>'Kartenradius','button_radius'=>'Buttonradius','public_width'=>'Landingpage-Breite'])
            .self::group($d,'Header',['header_layout'=>'Ausrichtung','header_surface'=>'Hintergrundtyp','header_color'=>'Eigene Headerfarbe','logo_mode'=>'Logo / Name','header_text'=>'Zusatztext'])
            .self::group($d,'Footer',['footer_layout'=>'Ausrichtung','footer_surface'=>'Hintergrundtyp','footer_color'=>'Eigene Footerfarbe','footer_text'=>'Eigener Footertext'])
            .'<p class="muted">Hotspot Studio: Originalfarben oder eigene Farben (Erste Farbe und Musterfarbe). Verlaufsrichtung gilt für den frei einstellbaren Farbverlauf; Hotspot-Verläufe behalten die Original-Geometrie. Mustergröße ist für beide Bereiche separat einstellbar.</p>'.self::group($d,'Hintergründe & Muster – Hauptbereich',['hero_background'=>'Hintergrunddesign','hero_gradient_direction'=>'Verlaufsrichtung (Farbverlauf)','hero_color'=>'Erste Farbe','hero_end_color'=>'Zweite Farbe','hero_pattern'=>'Muster','hero_pattern_scale'=>'Mustergröße','hero_pattern_color'=>'Musterfarbe','hero_hotspot_palette'=>'Hotspot-Studio-Farben'])
            .self::group($d,'Hintergründe & Muster – Avatar',['portrait_background'=>'Hintergrunddesign','portrait_gradient_direction'=>'Verlaufsrichtung (Farbverlauf)','portrait_color'=>'Erste Farbe','portrait_end_color'=>'Zweite Farbe','portrait_pattern'=>'Muster','portrait_pattern_scale'=>'Mustergröße','portrait_pattern_color'=>'Musterfarbe','portrait_hotspot_palette'=>'Hotspot-Studio-Farben']);
        $elementGroups=[
            'Avatar'=>['avatar_position','avatar_vertical','avatar_mobile','avatar_offset_x','avatar_offset_y','avatar_mobile_x','avatar_mobile_y','avatar_scale'],
            'Namensschild'=>['nameplate_position','nameplate_vertical','nameplate_area','nameplate_style','nameplate_bg','nameplate_ink','nameplate_size','nameplate_sub_size','nameplate_padding','nameplate_radius','nameplate_offset_x','nameplate_offset_y','nameplate_mobile_x','nameplate_mobile_y'],
            'Hauptinhalt'=>['hero_content_vertical','hero_copy_x','hero_copy_y'],
            'Termin-Hinweis'=>['hero_eyebrow_align'],'Überschrift'=>['hero_heading_align'],'Unterüberschrift'=>['hero_lead_align'],'Einführung'=>['hero_intro_align'],'Zusatz / Claim'=>['hero_claim_align'],
            'Terminbox'=>['hero_appointment_align','hero_appointment_position','appointment_x','appointment_y'],
            'Aktionsschaltflächen'=>['hero_actions_align','hero_buttons_x','hero_buttons_y'],
            'Fragebereich'=>['question_layout','question_heading_align','question_copy_x','question_copy_y','question_form_x','question_form_y','question_button_x','question_button_y'],
            'Header – Position'=>['header_brand_align','header_contact_align'],'Footer – Position'=>['footer_text_align','footer_links_align']
        ];
        $labels=LandingLayout::LABELS;foreach(LandingStyle::GROUPS as $group=>$keys)$labels+=$keys;
        $used=[];
        foreach($elementGroups as $group=>$keys){
            $fields.='<details class="theme-fields element-settings"><summary>'.V::e($group).'</summary><div class="theme-field-grid">';
            foreach($keys as $k){$fields.=self::field($d,$k,$labels[$k]??$k);$used[$k]=true;}
            $fields.='</div></details>';
        }
        foreach(LandingStyle::GROUPS as $group=>$keys){$keys=array_diff_key($keys,$used);if(!$keys)continue;$fields.='<details class="theme-fields element-settings"><summary>'.V::e($group).'</summary><div class="theme-field-grid">';foreach($keys as $k=>$label)$fields.=self::field($d,$k,$label);$fields.='</div></details>';}
        $fields.=self::group($d,'Technikportal – Schrift unabhängig von der Landingpage',['portal_font_family'=>'Schriftfamilie','portal_font_size'=>'Grundschrift','portal_heading_size'=>'Seitenüberschrift']);
        $profileOptions=[];foreach(PortalPalette::PROFILES as $id=>$p)$profileOptions[$id]=$p['label'];
        $profileButtons='';foreach(PortalPalette::PROFILES as $id=>$p)$profileButtons.='<button type="button" class="palette-preset" data-portal-preset="'.V::e(json_encode($p['values'],JSON_THROW_ON_ERROR)).'">'.V::e($p['label']).'</button>';
        $fields.='<details class="theme-fields"'.($d['portal_palette']==='custom'?' open':'').'><summary>Technikportal: Unternehmensfarbprofile und 42 Farbfelder (nur internes Portal)</summary><div class="theme-field-grid">'.self::field($d,'portal_palette','Farbprofil aktivieren').'</div><div class="theme-actions">'.$profileButtons.'</div>';
        foreach(['light'=>'Hell','dark'=>'Dunkel'] as $mode=>$label){$keys=[];foreach(PortalPalette::LABELS as $key=>$name)$keys['portal_'.$mode.'_'.$key]=$name;$fields.=self::group($d,$label,$keys);}
        $fields.='</details>';
        $previewId=$type?:((int)($types[0]['id']??0));
        $preview='<aside class="theme-preview-panel"><h3>Live-Vorschau · Landingpage</h3><div class="theme-preview-switch"><label>Vorschau<select id="theme-preview-mode"><option value="light">Hell</option><option value="dark">Dunkel</option></select></label><label>Ansicht<select id="theme-preview-width"><option value="desktop">Desktop</option><option value="mobile">Mobil</option></select></label></div><button type="button" id="theme-preview-dialog">Kontakt-Dialog ein-/ausblenden</button><div id="theme-preview" class="theme-preview frame-preview"><iframe id="theme-preview-frame" src="?design_preview='.$previewId.'" title="Tatsächliche Landingpage-Vorschau" sandbox="allow-same-origin"></iframe></div><p class="muted" id="theme-contrast-note" role="status">Textfarben werden bei zu geringem Kontrast automatisch angepasst.</p><p class="muted" id="layout-override-note" hidden>Für diese Vorschau gelten persönliche Layout-Überschreibungen des Gastgebers; diese Felder werden nicht durch die Angebotsvorschau verändert.</p></aside>';
        $form='<form method="post" id="theme-editor" class="theme-editor" data-landing-style="' .V::e(json_encode(LandingStyle::metadata(),JSON_THROW_ON_ERROR)).'"><input type="hidden" name="csrf" value="'.V::e(Security::csrf()).'"><input type="hidden" name="action" value="theme_save"><input type="hidden" name="theme_type" value="'.$type.'"><input type="hidden" name="template_id" value="'.$template.'">'.$fields.'<fieldset class="theme-fields"><legend>Als Designvorlage speichern</legend>'.V::field('template_name','Vorlagenname',$selected['name']??'','text',false).'</fieldset><div class="theme-actions unified-theme-actions"><button name="theme_operation" value="template_new">Neue Vorlage speichern</button>'.($selected?'<button name="theme_operation" value="template_update" data-confirm="Vorlage wirklich überschreiben?">Vorlage aktualisieren</button>':'').'<button class="save" name="theme_operation" value="save">'.($type?'Designentwurf speichern':'Organisationsdesign speichern').'</button><a class="button danger" href="?page=theme&amp;theme_type='.$type.'">Abbrechen</a></div></form>';
        $h.=(new ThemeFonts($s))->render($type);
        $h.=V::panel('Theme-Designer','<div class="theme-studio">'.$form.$preview.'</div>');
        $h.=V::panel('Vorlagen verwalten','<p><a class="button" href="?export=theme&amp;theme_type='.$type.'">Gespeichertes Design als JSON exportieren</a></p><form method="post" class="form" enctype="multipart/form-data"><input type="hidden" name="csrf" value="'.V::e(Security::csrf()).'"><input type="hidden" name="action" value="theme_template_import"><input type="hidden" name="theme_type" value="'.$type.'"><label>Vorlagendatei (JSON, max. 64 KB)<input type="file" name="theme_file" accept=".json,application/json" required></label><button>Vorlage importieren</button></form>'.V::table(['Vorlage','Geändert (UTC)','Aktionen'],array_map(fn($r)=>[V::e($r['name']),V::e($r['updated_at']),'<div class="theme-links"><a href="?page=theme&amp;theme_type='.$type.'&amp;theme_template='.$r['id'].'">Laden</a><a href="?export=theme&amp;theme_template='.$r['id'].'">Exportieren</a></div>'.V::form('theme_template_delete','','Löschen',['theme_type'=>$type,'template_id'=>$r['id']],true)],$templates)));
        return $h;
    }
}
