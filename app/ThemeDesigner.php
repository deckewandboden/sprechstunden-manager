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
    private function pageRecord(int $id):array{
        $this->s->requireModule('consultations');
        return $this->s->landingRecord($id);
    }
    private function draft(int $id):array{
        return json_decode($this->pageRecord($id)['draft_json'],true,16,JSON_THROW_ON_ERROR);
    }
    private static function revision(?array $record,array $global):string {
        return hash('sha256',json_encode([$record?PortalStore::landingRevision($record):null,$global],JSON_THROW_ON_ERROR));
    }
    private static function templateRevision(array $row):string {
        return hash('sha256',json_encode([(int)$row['id'],$row['name'],$row['design_json']],JSON_THROW_ON_ERROR));
    }
    private static function checkRevision(string $current,?string $expected):void {
        if($expected!==null&&!hash_equals($current,$expected))
            throw new \InvalidArgumentException('Das Design oder die zugehörigen Daten wurden inzwischen geändert. Bitte öffnen Sie den aktuellen Stand erneut.');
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
    public function save(int $type,array $design,?string $expected=null):void {
        $this->guard();$s=$this->s;$d=ThemeDesign::validated($design);
        $s->transaction(function()use($s,$type,$d,$expected){
            self::checkRevision(self::revision($type?$this->pageRecord($type):null,self::global($s)),$expected);
            if($type){
                $draft=$this->draft($type);$draft['design']=$d;
                $s->run('UPDATE landing_page_records SET draft_json=? WHERE id=?',[json_encode($draft,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE),$type]);
                $s->audit('theme.landing_draft_saved','type',$type);
            }else{
                self::persistGlobal($s,$d);$s->audit('theme.organization_saved','organization',$s->org);
            }
        });
    }
    public function inherit(int $type,?string $expected=null):void {
        $this->guard();$s=$this->s;if(!$type)throw new \InvalidArgumentException('Landingpage fehlt.');
        $s->transaction(function()use($s,$type,$expected){
            self::checkRevision(self::revision($this->pageRecord($type),self::global($s)),$expected);
            $draft=$this->draft($type);unset($draft['design']);$s->run('UPDATE landing_page_records SET draft_json=? WHERE id=?',[json_encode($draft,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE),$type]);$s->audit('theme.landing_inherit_draft','type',$type);});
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
    public function saveTemplate(string $name,array $design,int $replace=0,?string $expected=null):int {
        $this->guard();$s=$this->s;$t=ThemeDesign::template(['format'=>ThemeDesign::FORMAT,'name'=>$name,'design'=>$design]);
        return $s->transaction(function()use($s,$t,$replace,$expected){
            if(!$replace)return self::insertLocked($s,$t);
            self::checkRevision(self::templateRevision($this->template($replace)),$expected);
            if($s->one('SELECT id FROM theme_templates WHERE organization_id=? AND name=? AND id<>?',[$s->org,$t['name'],$replace]))throw new \InvalidArgumentException('Eine Designvorlage mit diesem Namen existiert bereits.');
            $s->run('UPDATE theme_templates SET name=?,design_json=?,updated_at=UTC_TIMESTAMP() WHERE organization_id=? AND id=?',[$t['name'],ThemeDesign::json($t['design']),$s->org,$replace]);
            $s->audit('theme.template_updated','theme_template',$replace);return $replace;
        });
    }
    public function import(string $json):int {
        $this->guard();$t=ThemeDesign::decode($json);return $this->s->transaction(fn()=>self::insertLocked($this->s,$t));
    }
    public function delete(int $id,?string $expected=null):void {
        $this->guard();$s=$this->s;$s->transaction(function()use($s,$id,$expected){self::checkRevision(self::templateRevision($this->template($id)),$expected);$s->run('DELETE FROM theme_templates WHERE organization_id=? AND id=?',[$s->org,$id]);$s->audit('theme.template_deleted','theme_template',$id);});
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
        if($action==='theme_inherit')$this->inherit($type,$get('design_revision'));
        elseif($action==='theme_template_delete'){$this->delete(PortalStore::positive($get('template_id')),$get('template_revision'));return $get('template_origin')==='organization'?'?page=theme&theme_type=0#design-template-list':'?page=theme';}
        elseif($action==='theme_save'){
            $design=self::formDesign($fields);
            // Landingpage operations never reset the internal portal palette/typography.
            $portalKeys=array_flip(['portal_font_family','portal_font_size','portal_heading_size',...($type?[]:['theme','density'])])+PortalPalette::DEFAULT;
            $design=array_replace($design,array_intersect_key(self::global($this->s),$portalKeys));
            $operation=$get('theme_operation');
            if($operation==='template_new'||$operation==='template_update'){
                $id=$this->saveTemplate($get('template_name'),$design,$operation==='template_update'?PortalStore::positive($get('template_id')):0,$get('template_revision'));
                return '?page=theme&theme_type='.$type.'&theme_template='.$id;
            }
            if($operation!==''&&$operation!=='save')throw new \InvalidArgumentException('Ungültige Designaktion.');
            $this->save($type,$design,$get('design_revision'));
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
    private function templateList(bool $inEditor=false):string {
        $create=$inEditor?'#design-template-name':'?page=theme&amp;theme_type=0';
        return V::panel('Designvorlagen',V::table(['Vorlage','Geändert (UTC)','Aktionen'],array_map(fn($r)=>[V::e($r['name']),V::e($r['updated_at']),'<a class="button" href="?page=theme&amp;theme_type=0&amp;theme_template='.$r['id'].'">Bearbeiten</a><a class="button" href="?export=theme&amp;theme_template='.$r['id'].'">Exportieren</a>'.V::form('theme_template_delete','','Löschen',['theme_type'=>0,'template_origin'=>$inEditor?'organization':'overview','template_id'=>$r['id'],'template_revision'=>self::templateRevision($r)],true)],$this->templates())),'<a class="button" href="'.$create.'">+ Vorlage anlegen</a>');
    }
    public function render(array $filters):string {
        $this->guard();$s=$this->s;$type=self::selection($filters,'theme_type');$template=self::selection($filters,'theme_template');
        if(!array_key_exists('theme_type',$filters)){
            if(!$s->enabled('consultations'))return V::panel('Landingpages','<p>Das Modul Sprechstunden ist deaktiviert.</p><a class="button" href="?page=modules">Module verwalten</a>').V::panel('Standarddesign',V::table(['Design','Aktionen'],[['Organisationsdesign','<a class="button" href="?page=theme&amp;theme_type=0">Bearbeiten</a>']])).$this->templateList();
            $rows=[];foreach($s->rows('SELECT l.*,t.name type_name FROM landing_page_records l LEFT JOIN consultation_types t ON t.id=l.type_id AND t.organization_id=l.organization_id WHERE l.organization_id=? ORDER BY l.id',[$s->org]) as $r){
                $d=json_decode($r['draft_json'],true,16,JSON_THROW_ON_ERROR);$id=(int)$r['id'];$live=!empty($r['published_json']);
                $actionFields=['id'=>$id,'from'=>'theme','landing_revision'=>PortalStore::landingRevision($r)];
                $rows[]=[V::e(LandingReference::internalName($d)),V::e($d['title']),V::e($r['type_name']??'Nicht zugeordnet'),V::badge($live?($r['draft_json']!==$r['published_json']||(int)$r['type_id']!==(int)$r['published_type_id']?'Änderungen offen':'Veröffentlicht'):'Entwurf'),'<a class="button" href="?page=theme&amp;theme_type='.$id.'">Bearbeiten</a><a class="button" href="?page=landing&amp;edit='.$id.'&amp;from=theme">Zuordnen</a><a class="button" href="?preview='.$id.'" target="_blank" rel="noopener">Vorschau</a>'.($live?V::form('landing_unpublish','','Zurückziehen',$actionFields,true):V::form('landing_publish','','Veröffentlichen',$actionFields)).($live&&($r['draft_json']!==$r['published_json']||(int)$r['type_id']!==(int)$r['published_type_id'])?V::form('landing_publish','','Änderungen veröffentlichen',$actionFields):'').V::form('landing_delete','','Löschen',$actionFields,true)];
            }
            return V::panel('Landingpages',V::table(['Landingpage','Überschrift','Sprechstundentyp','Status','Aktionen'],$rows)).V::panel('Standarddesign',V::table(['Design','Aktionen'],[['Organisationsdesign','<a class="button" href="?page=theme&amp;theme_type=0">Bearbeiten</a>']])).$this->templateList();
        }
        $record=$type?$this->pageRecord($type):null;
        $global=self::global($s);$revision=self::revision($record,$global);
        $draft=$record?json_decode($record['draft_json'],true,16,JSON_THROW_ON_ERROR):null;
        $d=$draft?self::effective($draft,$global):$global;$selected=null;
        if($template){$selected=$this->template($template);$d=ThemeDesign::validated(json_decode($selected['design_json'],true,16,JSON_THROW_ON_ERROR));}
        $types=$s->enabled('consultations')?$s->rows('SELECT l.id,COALESCE(t.name,\'Nicht zugeordnet\') name,l.draft_json FROM landing_page_records l LEFT JOIN consultation_types t ON t.id=l.type_id AND t.organization_id=l.organization_id WHERE l.organization_id=? ORDER BY t.name,l.id',[$s->org]):[];
        $target=[0=>'Organisation (Standard)'];foreach($types as $row){$doc=json_decode($row['draft_json'],true,16,JSON_THROW_ON_ERROR);$name=LandingReference::internalName($doc)?:$row['name'];$target[$row['id']]=$name.($name===$row['name']?'':' · '.$row['name']);}
        $state=$type?($draft&&isset($draft['design'])?'Eigenständiges Design im Entwurf.':'Entwurf verwendet das Organisationsdesign.'):'Standard für alle Landingpages ohne eigenes Design.';
        $templates=$this->templates();$options=[0=>'Gespeicherten Stand laden']+V::options($templates);
        $templatePanel=V::panel('Designvorlage laden','<form method="get" class="inline-select-action"><input type="hidden" name="page" value="theme"><input type="hidden" name="theme_type" value="'.$type.'">'.V::select('theme_template','Vorlage zur Bearbeitung laden',$options,$template).'<button>Laden</button></form>'.($selected?'<p class="notice">Vorlage „'.V::e($selected['name']).'“ geladen. Erst Speichern übernimmt das Design.</p>':''));
        $fields='<div class="dn-element-list">';
        $elementGroups=['Seitenhintergrund & Grundgestaltung'=>['primary_color','secondary_color','button_color','font_family','font_size','public_width','corner_radius','button_radius','light_background','light_panel','light_text','dark_background','dark_panel','dark_text',...($type?['theme']:[])],'Header – Fläche'=>['header_surface','header_color','header_layout','header_height','header_text'],'Logo'=>['header_brand_align','logo_width','logo_ink','logo_x','logo_y','logo_mode'],'Kontaktdaten im Header'=>['header_contact_align','header_contact_size','header_contact_ink','header_contact_width','header_contact_x','header_contact_y','header_contact_gap'],'Hauptbereich – Hintergrund & Anordnung'=>['hero_background','hero_gradient_direction','hero_color','hero_end_color','hero_pattern','hero_pattern_color','hero_pattern_scale','hero_hotspot_palette','hero_content_vertical','hero_copy_x','hero_copy_y','hero_min_height','hero_padding'],'Avatar – Bild, Hintergrund & Position'=>['avatar_position','avatar_vertical','avatar_mobile','avatar_column_width','avatar_scale','avatar_offset_x','avatar_offset_y','avatar_mobile_x','avatar_mobile_y','portrait_background','portrait_gradient_direction','portrait_color','portrait_end_color','portrait_pattern','portrait_pattern_color','portrait_pattern_scale','portrait_hotspot_palette'],'Namensschild'=>['nameplate_position','nameplate_vertical','nameplate_area','nameplate_style','nameplate_bg','nameplate_ink','nameplate_size','nameplate_sub_size','nameplate_padding','nameplate_radius','nameplate_offset_x','nameplate_offset_y','nameplate_mobile_x','nameplate_mobile_y'],'Termin-Hinweis / Text über der Überschrift'=>['hero_eyebrow_align','eyebrow_size','eyebrow_ink','eyebrow_width','eyebrow_x','eyebrow_y'],'Überschrift'=>['hero_heading_align','heading_size','heading_mobile_size','heading_ink','heading_width','heading_x','heading_y'],'Unterüberschrift'=>['hero_lead_align','lead_size','lead_ink','lead_width','lead_x','lead_y'],'Einführungstext'=>['hero_intro_align','intro_size','intro_ink','intro_width','intro_x','intro_y'],'Zusatz / Leitsatz'=>['hero_claim_align','claim_size','claim_ink','claim_width','claim_x','claim_y'],'Terminbox'=>['hero_appointment_align','hero_appointment_position','appointment_style','appointment_bg','appointment_ink','appointment_border','appointment_radius','appointment_padding','appointment_date_size','appointment_width','appointment_x','appointment_y'],'Countdown'=>['countdown_ink','countdown_size','countdown_caption_size','countdown_visibility'],'Aktionsleiste – Anordnung'=>['hero_actions_align','actions_gap','hero_buttons_x','hero_buttons_y','hero_button_style','hero_button_radius','hero_button_height','hero_button_size'],'Button – Zur Sprechstunde'=>['join_align','join_style','join_bg','join_ink','join_hover','join_size','join_radius','join_height','join_width','join_x','join_y'],'Button – Termin speichern'=>['calendar_align','calendar_style','calendar_bg','calendar_ink','calendar_hover','calendar_size','calendar_radius','calendar_height','calendar_width','calendar_x','calendar_y'],'Teilnahme-Hinweis'=>['availability_align','availability_size','availability_ink','availability_width','availability_x','availability_y'],'Fragebereich – Fläche & Anordnung'=>['question_layout','question_section_style','question_bg','question_ink','question_padding','question_gap','question_copy_x','question_copy_y'],'Fragebereich – Überschrift'=>['question_heading_align','question_title_size','question_heading_ink','question_heading_x','question_heading_y'],'Fragebereich – Einleitung'=>['question_text_align','question_text_size','question_text_ink','question_text_x','question_text_y'],'Nachrichtenfeld'=>['message_align','question_field_style','question_field_bg','question_field_ink','question_field_border','question_field_focus','question_field_radius','question_field_height','question_field_size','message_width','question_form_x','question_form_y'],'Nachrichtenfeld – Beschriftung'=>['message_label_align','message_label_size','message_label_ink','message_label_width','message_label_x','message_label_y'],'Datenschutzhinweis'=>['privacy_align','privacy_size','privacy_ink','privacy_width','privacy_x','privacy_y'],'Button – Frage versenden'=>['question_button_align','question_button_style','question_button_bg','question_button_ink','question_button_hover','question_button_radius','question_button_size','question_button_height','question_button_width','question_button_x','question_button_y'],'Kontakt-Dialog'=>['dialog_style','dialog_bg','dialog_ink','dialog_radius','dialog_width','dialog_button_bg','dialog_button_ink','dialog_cancel_bg','dialog_cancel_ink'],'Footer – Fläche'=>['footer_surface','footer_color','footer_layout','footer_height'],'Footer – Firmenanschrift & Zusatztext'=>['footer_text_align','footer_text_size','footer_text_ink','footer_text_width','footer_text_x','footer_text_y','footer_text'],'Footer – Links'=>['footer_links_align','footer_links_size','footer_links_ink','footer_links_width','footer_links_x','footer_links_y','footer_links_gap']];
        $labels=['primary_color'=>'Primärfarbe','secondary_color'=>'Sekundärfarbe','button_color'=>'Standard-Buttonfarbe','font_family'=>'Schriftfamilie','font_size'=>'Grundschrift (px)','public_width'=>'Inhaltsbreite (px)','corner_radius'=>'Standard-Kartenradius (px)','button_radius'=>'Standard-Buttonradius (px)','light_background'=>'Heller Seitenhintergrund','light_panel'=>'Helle Karten','light_text'=>'Heller Modus · Text','dark_background'=>'Dunkler Seitenhintergrund','dark_panel'=>'Dunkle Karten','dark_text'=>'Dunkler Modus · Text','header_surface'=>'Hintergrundtyp','header_color'=>'Hintergrundfarbe','header_layout'=>'Anordnung','header_height'=>'Mindesthöhe (px)','header_text'=>'Zusatztext','header_brand_align'=>'Horizontale Position','logo_width'=>'Breite (px)','logo_ink'=>'Logofarbe','logo_tint'=>'Logoanzeige','logo_x'=>'Feinposition horizontal (px)','logo_y'=>'Feinposition vertikal (px)','header_contact_align'=>'Horizontale Position','header_contact_size'=>'Schriftgröße (px)','header_contact_ink'=>'Textfarbe','header_contact_width'=>'Max. Breite (%)','header_contact_x'=>'Feinposition horizontal (px)','header_contact_y'=>'Feinposition vertikal (px)','header_contact_gap'=>'Abstand zwischen Kontaktdaten (px)','hero_background'=>'Hintergrunddesign','hero_gradient_direction'=>'Verlaufsrichtung','hero_color'=>'Erste Farbe','hero_end_color'=>'Zweite Farbe','hero_pattern'=>'Muster','hero_pattern_color'=>'Musterfarbe','hero_pattern_scale'=>'Mustergröße (%)','hero_hotspot_palette'=>'Muster- und Hintergrundfarben','hero_content_vertical'=>'Inhalt vertikal','hero_copy_x'=>'Gesamter Textbereich horizontal (px)','hero_copy_y'=>'Gesamter Textbereich vertikal (px)','hero_min_height'=>'Mindesthöhe (px)','hero_padding'=>'Innenabstand oben/unten (px)','avatar_position'=>'Horizontale Position','avatar_vertical'=>'Vertikale Position','avatar_mobile'=>'Position auf Mobilgeräten','avatar_column_width'=>'Breite der Avatarfläche (%)','avatar_scale'=>'Bildgröße (%)','avatar_offset_x'=>'Feinposition horizontal (px)','avatar_offset_y'=>'Feinposition vertikal (px)','avatar_mobile_x'=>'Mobil horizontal (px)','avatar_mobile_y'=>'Mobil vertikal (px)','portrait_background'=>'Hintergrunddesign','portrait_gradient_direction'=>'Verlaufsrichtung','portrait_color'=>'Erste Farbe','portrait_end_color'=>'Zweite Farbe','portrait_pattern'=>'Muster','portrait_pattern_color'=>'Musterfarbe','portrait_pattern_scale'=>'Mustergröße (%)','portrait_hotspot_palette'=>'Muster- und Hintergrundfarben','nameplate_position'=>'Horizontale Position','nameplate_vertical'=>'Vertikale Position','nameplate_area'=>'Bezug','nameplate_style'=>'Gestaltung','nameplate_bg'=>'Hintergrundfarbe','nameplate_ink'=>'Schriftfarbe','nameplate_size'=>'Name (px)','nameplate_sub_size'=>'Funktion (px)','nameplate_padding'=>'Innenabstand (px)','nameplate_radius'=>'Eckenradius (px)','nameplate_offset_x'=>'Feinposition horizontal (px)','nameplate_offset_y'=>'Feinposition vertikal (px)','nameplate_mobile_x'=>'Mobil horizontal (px)','nameplate_mobile_y'=>'Mobil vertikal (px)','hero_eyebrow_align'=>'Horizontale Position','eyebrow_size'=>'Schriftgröße (px)','eyebrow_ink'=>'Textfarbe','eyebrow_width'=>'Max. Breite (%)','eyebrow_x'=>'Feinposition horizontal (px)','eyebrow_y'=>'Feinposition vertikal (px)','hero_heading_align'=>'Horizontale Position','heading_size'=>'Schriftgröße Desktop (px)','heading_mobile_size'=>'Schriftgröße Mobil (px)','heading_ink'=>'Textfarbe','heading_width'=>'Max. Breite (%)','heading_x'=>'Feinposition horizontal (px)','heading_y'=>'Feinposition vertikal (px)','hero_lead_align'=>'Horizontale Position','lead_size'=>'Schriftgröße (px)','lead_ink'=>'Textfarbe','lead_width'=>'Max. Breite (%)','lead_x'=>'Feinposition horizontal (px)','lead_y'=>'Feinposition vertikal (px)','hero_intro_align'=>'Horizontale Position','intro_size'=>'Schriftgröße (px)','intro_ink'=>'Textfarbe','intro_width'=>'Max. Breite (%)','intro_x'=>'Feinposition horizontal (px)','intro_y'=>'Feinposition vertikal (px)','hero_claim_align'=>'Horizontale Position','claim_size'=>'Schriftgröße (px)','claim_ink'=>'Textfarbe','claim_width'=>'Max. Breite (%)','claim_x'=>'Feinposition horizontal (px)','claim_y'=>'Feinposition vertikal (px)','hero_appointment_align'=>'Horizontale Position','hero_appointment_position'=>'Reihenfolge','appointment_style'=>'Gestaltung','appointment_bg'=>'Hintergrundfarbe','appointment_ink'=>'Schriftfarbe','appointment_border'=>'Rahmenfarbe','appointment_radius'=>'Eckenradius (px)','appointment_padding'=>'Innenabstand (px)','appointment_date_size'=>'Datum (px)','appointment_width'=>'Breite (%)','appointment_x'=>'Feinposition horizontal (px)','appointment_y'=>'Feinposition vertikal (px)','countdown_ink'=>'Textfarbe','countdown_size'=>'Zifferngröße (px)','countdown_caption_size'=>'Beschriftung (px)','countdown_visibility'=>'Anzeige','hero_actions_align'=>'Horizontale Position','actions_gap'=>'Abstand (px)','hero_buttons_x'=>'Feinposition horizontal (px)','hero_buttons_y'=>'Feinposition vertikal (px)','join_align'=>'Horizontale Position','join_style'=>'Gestaltung','join_bg'=>'Hintergrundfarbe','join_ink'=>'Schriftfarbe','join_hover'=>'Hoverfarbe','join_size'=>'Schriftgröße (px)','join_radius'=>'Eckenradius (px)','join_height'=>'Mindesthöhe (px)','join_width'=>'Breite (%)','join_x'=>'Feinposition horizontal (px)','join_y'=>'Feinposition vertikal (px)','calendar_align'=>'Horizontale Position','calendar_style'=>'Gestaltung','calendar_bg'=>'Hintergrundfarbe','calendar_ink'=>'Schriftfarbe','calendar_hover'=>'Hoverfarbe','calendar_size'=>'Schriftgröße (px)','calendar_radius'=>'Eckenradius (px)','calendar_height'=>'Mindesthöhe (px)','calendar_width'=>'Breite (%)','calendar_x'=>'Feinposition horizontal (px)','calendar_y'=>'Feinposition vertikal (px)','availability_align'=>'Horizontale Position','availability_size'=>'Schriftgröße (px)','availability_ink'=>'Textfarbe','availability_width'=>'Max. Breite (%)','availability_x'=>'Feinposition horizontal (px)','availability_y'=>'Feinposition vertikal (px)','question_layout'=>'Position des Formulars','question_section_style'=>'Gestaltung','question_bg'=>'Hintergrundfarbe','question_ink'=>'Standardtextfarbe','question_padding'=>'Innenabstand (px)','question_gap'=>'Abstand Text / Formular (px)','question_copy_x'=>'Textbereich horizontal (px)','question_copy_y'=>'Textbereich vertikal (px)','question_heading_align'=>'Horizontale Position','question_title_size'=>'Schriftgröße (px)','question_heading_ink'=>'Textfarbe','question_heading_x'=>'Feinposition horizontal (px)','question_heading_y'=>'Feinposition vertikal (px)','question_text_align'=>'Horizontale Position','question_text_size'=>'Schriftgröße (px)','question_text_ink'=>'Textfarbe','question_text_x'=>'Feinposition horizontal (px)','question_text_y'=>'Feinposition vertikal (px)','message_align'=>'Horizontale Position','question_field_style'=>'Gestaltung','question_field_bg'=>'Hintergrundfarbe','question_field_ink'=>'Schriftfarbe','question_field_border'=>'Rahmenfarbe','question_field_focus'=>'Fokusfarbe','question_field_radius'=>'Eckenradius (px)','question_field_height'=>'Höhe (px)','question_field_size'=>'Schriftgröße (px)','message_width'=>'Breite (%)','question_form_x'=>'Feinposition horizontal (px)','question_form_y'=>'Feinposition vertikal (px)','message_label_align'=>'Horizontale Position','message_label_size'=>'Schriftgröße (px)','message_label_ink'=>'Textfarbe','message_label_width'=>'Max. Breite (%)','message_label_x'=>'Feinposition horizontal (px)','message_label_y'=>'Feinposition vertikal (px)','privacy_align'=>'Horizontale Position','privacy_size'=>'Schriftgröße (px)','privacy_ink'=>'Textfarbe','privacy_width'=>'Max. Breite (%)','privacy_x'=>'Feinposition horizontal (px)','privacy_y'=>'Feinposition vertikal (px)','question_button_align'=>'Horizontale Position','question_button_style'=>'Gestaltung','question_button_bg'=>'Hintergrundfarbe','question_button_ink'=>'Schriftfarbe','question_button_hover'=>'Hoverfarbe','question_button_radius'=>'Eckenradius (px)','question_button_size'=>'Schriftgröße (px)','question_button_height'=>'Mindesthöhe (px)','question_button_width'=>'Breite (%)','question_button_x'=>'Feinposition horizontal (px)','question_button_y'=>'Feinposition vertikal (px)','dialog_style'=>'Gestaltung','dialog_bg'=>'Hintergrundfarbe','dialog_ink'=>'Textfarbe','dialog_radius'=>'Eckenradius (px)','dialog_width'=>'Breite (px)','dialog_button_bg'=>'Senden · Hintergrund','dialog_button_ink'=>'Senden · Schriftfarbe','dialog_cancel_bg'=>'Abbrechen · Hintergrund','dialog_cancel_ink'=>'Abbrechen · Schriftfarbe','footer_surface'=>'Hintergrundtyp','footer_color'=>'Hintergrundfarbe','footer_layout'=>'Anordnung','footer_height'=>'Mindesthöhe (px)','footer_text_align'=>'Horizontale Position','footer_text_size'=>'Schriftgröße (px)','footer_text_ink'=>'Textfarbe','footer_text_width'=>'Max. Breite (%)','footer_text_x'=>'Feinposition horizontal (px)','footer_text_y'=>'Feinposition vertikal (px)','footer_text'=>'Eigener Footertext','footer_links_align'=>'Horizontale Position','footer_links_size'=>'Schriftgröße (px)','footer_links_ink'=>'Textfarbe','footer_links_width'=>'Max. Breite (%)','footer_links_x'=>'Feinposition horizontal (px)','footer_links_y'=>'Feinposition vertikal (px)','footer_links_gap'=>'Abstand zwischen Links (px)','theme'=>'Darstellung','density'=>'Dichte (Portal)','logo_mode'=>'Logo / Name','hero_button_style'=>'Gemeinsame Gestaltung','hero_button_radius'=>'Gemeinsamer Radius (px)','hero_button_height'=>'Gemeinsame Höhe (px)','hero_button_size'=>'Gemeinsame Schriftgröße (px)'];
        $sections=['Seitenhintergrund & Grundgestaltung'=>'Seite','Header – Fläche'=>'Header','Hauptbereich – Hintergrund & Anordnung'=>'Hauptbereich','Fragebereich – Fläche & Anordnung'=>'Fragen & Nachrichten','Footer – Fläche'=>'Footer'];
        $sectionStarted=false;
        foreach($elementGroups as $group=>$keys){
            if(isset($sections[$group])){
                if($sectionStarted)$fields.='</section>';
                $fields.='<section class="theme-element-section dn-element-section"><h3>'.V::e($sections[$group]).'</h3>';
                $sectionStarted=true;
            }
            $fields.='<details class="theme-fields element-settings dn-element-accordion"><summary><span>'.V::e($group).'</span><span class="theme-chevron dn-element-chevron" aria-hidden="true">⌄</span></summary><div class="theme-field-grid dn-element-fields">';
            foreach($keys as $k)$fields.=self::field($d,$k,$labels[$k]);
            $fields.='<div class="theme-actions element-reset-actions"><button type="button" class="secondary-button" data-element-reset>Element auf Original zurücksetzen</button></div></div></details>';
        }
        if($sectionStarted)$fields.='</section>';
        $fields.='</div>';
        foreach(array_intersect_key(self::global($s),array_flip(['portal_font_family','portal_font_size','portal_heading_size','density',...($type?[]:['theme'])])+PortalPalette::DEFAULT) as $key=>$value){
            $fields.='<input type="hidden" name="'.V::e($key).'" value="'.V::e($value).'">';
        }
        // The organization preview uses the neutral sample, never another page's private draft.
        $previewId=$type;
        $preview='<aside class="theme-preview-panel" aria-label="Live-Vorschau · Landingpage"><div class="theme-preview-switch"><label>Gerät<select id="theme-preview-width"><option value="desktop">Desktop · 1366 px</option><option value="tablet">Tablet · 768 px</option><option value="mobile">Mobil · 390 px</option><option value="small">Mobil · 320 px</option></select></label><label>Darstellung<select id="theme-preview-mode"><option value="light">Hell</option><option value="dark">Dunkel</option></select></label><button class="secondary-button" type="button" id="theme-preview-dialog" disabled aria-describedby="designer-contact-status">Kontakt-Dialog</button><button class="secondary-button" type="button" id="theme-preview-header">Zum Header</button><button class="secondary-button" type="button" id="theme-preview-footer">Zum Footer</button></div><p class="muted" role="status" id="designer-contact-status" hidden></p><div id="theme-preview" class="theme-preview frame-preview"><iframe id="theme-preview-frame" src="?design_preview='.$previewId.'" title="Tatsächliche Landingpage-Vorschau" sandbox="allow-same-origin"></iframe></div><p class="muted" id="theme-contrast-note" role="status" hidden></p><p class="muted" id="layout-override-note" hidden>Für diese Vorschau gelten persönliche Layout-Überschreibungen des Gastgebers; diese Felder werden nicht durch die Angebotsvorschau verändert.</p></aside>';
        $form='<form method="post" id="theme-editor" data-initial="'.V::e(json_encode(ThemeDesign::DEFAULT,JSON_THROW_ON_ERROR)).'" class="theme-editor" data-landing-style="' .V::e(json_encode(LandingStyle::metadata(),JSON_THROW_ON_ERROR)).'"><input type="hidden" name="csrf" value="'.V::e(Security::csrf()).'"><input type="hidden" name="action" value="theme_save"><input type="hidden" name="design_revision" value="'.$revision.'"><input type="hidden" name="template_revision" value="'.($selected?self::templateRevision($selected):'').'"><input type="hidden" name="theme_type" value="'.$type.'"><input type="hidden" name="template_id" value="'.$template.'">'.$fields.'<div class="theme-actions unified-theme-actions"><button class="save" name="theme_operation" value="save"'.($type?' title="Änderungen im Entwurf speichern"':'').'>'.($type?'Design speichern':'Organisationsdesign speichern').'</button><a class="button secondary-button cancel" href="?page=theme&amp;theme_type='.$type.'">Abbrechen</a></div></form>';
        $h=V::landingTabs($type,'design',true);
        $toolbar='<div class="theme-designer-bar">'.($type?V::form('theme_inherit','','Organisationsdesign übernehmen',['theme_type'=>$type,'design_revision'=>$revision],false,'Individuelle Designwerte des Entwurfs durch das Organisationsdesign ersetzen? Der veröffentlichte Stand bleibt unverändert.','secondary-button'):'').'<button class="secondary-button" type="button" data-r02-design>Original R02 laden</button></div>';
        $h.=V::panel('Gestaltung & Live-Vorschau',$toolbar.'<div class="theme-studio dn-theme-layout">'.$form.$preview.'</div>');
        $h.=V::panel($target[$type]??'Designbereich','<div class="designer-context"><div class="record-context"><p>'.V::e($state).' '.($type?'Änderungen werden erst mit der Landingpage veröffentlicht.':'Speichern aktualisiert das Landingpage-Standarddesign sofort.').'</p><div class="record-context-actions">'.($type?'<a class="button secondary-button" href="?page=landing_preview&amp;id='.$type.'&amp;variant=draft" target="_blank" rel="noopener">Gespeicherten Entwurf ansehen</a><a class="button secondary-button" href="?page=landing&amp;edit='.$type.'">Zur Veröffentlichung</a>':'').'</div></div><a class="button secondary-button" href="#design-template-loader">Designvorlagen</a></div>');
        $saveTemplate=V::panel('Als Designvorlage speichern','<div class="inline-select-action"><label>Vorlagenname<input id="design-template-name" type="text" name="template_name" form="theme-editor" value="'.V::e($selected['name']??'').'"></label><button form="theme-editor" name="theme_operation" value="template_new">Neue Vorlage speichern</button>'.($selected?'<button form="theme-editor" name="theme_operation" value="template_update" data-confirm="Vorlage wirklich überschreiben?">Vorlage aktualisieren</button>':'').'</div>');
        $h.='<div id="design-template-loader">'.$templatePanel.$saveTemplate.'</div>';
        if(!$type)$h.='<div id="design-template-list">'.$this->templateList(true).'</div>';
        $h.=(new ThemeFonts($s))->render($type);
        $h.=V::panel('Design importieren / exportieren','<p><a class="button" href="?export=theme&amp;theme_type='.$type.'">Gespeichertes Design als JSON exportieren</a></p><form method="post" class="inline-select-action" enctype="multipart/form-data"><input type="hidden" name="csrf" value="'.V::e(Security::csrf()).'"><input type="hidden" name="action" value="theme_template_import"><input type="hidden" name="theme_type" value="'.$type.'"><label>Vorlagendatei (JSON, max. 64 KB)<input type="file" name="theme_file" accept=".json,application/json" required></label><button>Vorlage importieren</button></form>');
        return $h;
    }
}
