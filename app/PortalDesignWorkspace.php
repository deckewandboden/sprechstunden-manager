<?php
declare(strict_types=1);
namespace SprechstundenManager;
use SprechstundenManager\PortalView as V;
/** Organization-wide portal typography and 42 palette tokens, separate from public landingpage. */
final class PortalDesignWorkspace {
    const KEY='portal_named_profiles';
    const INITIALIZED='portal_named_profiles_initialized';
    const SETTINGS=['portal_font_family','portal_font_size','portal_heading_size','theme','density'];
    public function __construct(private PortalStore $s){}
    private function values():array{return array_intersect_key(PortalPalette::effective(ThemeDesigner::global($this->s)),array_flip(self::SETTINGS)+PortalPalette::DEFAULT);}
    private function profiles():array{
        $r=$this->s->one('SELECT setting_value FROM organization_settings WHERE organization_id=? AND setting_key=?',[$this->s->org,self::KEY]);
        $profiles=$r?json_decode($r['setting_value'],true,16,JSON_THROW_ON_ERROR):[];
        // Seed editable copies once; never replace an existing saved name or the live company palette.
        if(!$this->s->one('SELECT setting_key FROM organization_settings WHERE organization_id=? AND setting_key=?',[$this->s->org,self::INITIALIZED])){
            foreach(PortalPalette::PROFILES as $p){$name=str_replace('Netstyle','netstyle',$p['label']);$profiles[$name]??=array_replace($this->values(),$p['values']);}
        }
        return $profiles;
    }
    private static function swatchLabel(string $name,array $values):string {
        $palette=PortalPalette::effective(array_replace(PortalPalette::DEFAULT,$values));
        $h='<span class="profile-list-name"><span>'.V::e($name).'</span><span class="profile-list-swatches" aria-label="Farbvorschau">';
        foreach(['nav_bg','primary','accent','surface_page'] as $key){
            $hex=$palette['portal_light_'.$key];
            $h.='<i data-swatch="'.V::e($hex).'" title="'.V::e(PortalPalette::LABELS[$key].' '.$hex).'"></i>';
        }
        return $h.'</span></span>';
    }
    private static function stamp(string $name,array $values):string {
        ksort($values);
        return hash('sha256',json_encode([$name,$values],JSON_THROW_ON_ERROR));
    }
    private static function verify(array $fields,string $key,string $stamp):void {
        if(($fields[$key]??null)!==$stamp)
            throw new \InvalidArgumentException('Der gespeicherte Stand hat sich geändert. Bitte öffnen Sie die Farbprofile erneut.');
    }
    public static function retry(array $fields):array {
        if(!in_array($fields['operation']??null,['profile','rename','duplicate','save'],true))return [];
        $name=$fields['selected_profile']??'';
        if(!is_string($name))return [];
        $keys=array_flip([...self::SETTINGS,'profile_name','profile_revision','active_revision'])+PortalPalette::DEFAULT;
        return ['edit'=>$name!==''?'profile':(isset($fields['active_revision'])?'active':'new'),
            'profile'=>$name,'palette_retry'=>array_filter(array_intersect_key($fields,$keys),'is_string')];
    }
    public function render(string $selected='',bool $edit=false,string $mode='',array $retry=[]):string {
        $this->s->requireRole('administrator');$profiles=$this->profiles();if($retry&&$selected!==''&&!isset($profiles[$selected]))return $this->render();
        if(($selected!==''&&!isset($profiles[$selected]))||($mode==='profile'&&$selected==='')){
            return '<div class="notice error" role="alert">Dieses Farbprofil ist nicht mehr verfügbar. Bitte wählen Sie ein Profil aus der Übersicht.</div>'.$this->render();
        }
        $active=$this->values();$activeStamp=self::stamp('',$active);
        $d=$selected!==''?$profiles[$selected]:$active;
        $profileName=$selected;
        if($retry){
            // Do not turn a rejected stale form into a fresh overwrite.
            if($selected!==''&&($retry['profile_revision']??null)!==self::stamp($selected,$d))return $this->render();
            if($mode!=='new'&&($retry['active_revision']??null)!==$activeStamp)return $this->render();
            $profileName=$retry['profile_name']??$selected;
        }
        if(!$edit&&$selected===''){
            $rows=[[self::swatchLabel('Unternehmensdesign',$active),V::badge('Aktiv'),'<a class="button" href="?page=portal_design&amp;edit=active">Bearbeiten</a>']];
            foreach($profiles as $name=>$values){$rows[]=[self::swatchLabel((string)$name,$values),V::badge('Gespeichert'),V::form('portal_design_save','','Löschen',['operation'=>'delete','selected_profile'=>$name,'profile_revision'=>self::stamp((string)$name,$values)],true,'Farbprofil „'.$name.'“ löschen? Das bereits aktive Unternehmensdesign bleibt unverändert.').V::form('portal_design_save','','Übernehmen',['operation'=>'activate','selected_profile'=>$name,'profile_revision'=>self::stamp((string)$name,$values),'active_revision'=>$activeStamp]).'<a class="button" href="?page=portal_design&amp;edit=profile&amp;profile='.rawurlencode((string)$name).'">Bearbeiten</a>'];}
            return V::panel('Unternehmensdesign und Farbprofile',V::table(['Farbprofil','Status','Aktionen'],$rows),'','Farbprofile sind gespeicherte Vorlagen. Übernehmen kopiert das gewählte Profil in das aktive Unternehmensdesign. Löschen entfernt ausschließlich die Vorlage.');
        }
        $h='';
        $h.='<form method="post" class="portal-profile-form"><input type="hidden" name="csrf" value="'.V::e(Security::csrf()).'"><input type="hidden" name="action" value="portal_design_save">';
        if($mode!=='new')$h.='<input type="hidden" name="active_revision" value="'.$activeStamp.'">';
        if($selected!=='')$h.='<input type="hidden" name="profile_revision" value="'.self::stamp($selected,$d).'">';
        // Keep the original revision in the form. Only restore editable values, never submitted metadata.
        foreach(array_intersect_key($retry,array_flip(self::SETTINGS)+PortalPalette::DEFAULT) as $key=>$value){
            if(!is_string($value))continue;
            if(isset(PortalPalette::DEFAULT[$key])&&!preg_match('/^#[a-fA-F0-9]{6}$/D',$value))continue;
            if(isset(ThemeDesign::OPTIONS[$key])&&!array_key_exists($value,ThemeDesign::OPTIONS[$key]))continue;
            if(isset(ThemeDesign::NUMBER_RANGES[$key])&&!preg_match('/^[0-9]{1,3}$/D',$value))continue;
            $d[$key]=$value;
        }
        $typography=V::select('portal_font_family','Schriftfamilie',ThemeDesign::OPTIONS['portal_font_family'],$d['portal_font_family']);
        foreach(['portal_font_size'=>'Grundschrift (px)','portal_heading_size'=>'Seitenüberschrift (px)'] as $k=>$label){[$lo,$hi]=ThemeDesign::NUMBER_RANGES[$k];$typography.='<label>'.V::e($label).'<input type="number" step="1" name="'.$k.'" min="'.$lo.'" max="'.$hi.'" required value="'.V::e($d[$k]).'"></label>';}
        $typography.=V::select('theme','Standardmodus',['system'=>'System','light'=>'Hell','dark'=>'Dunkel'],$d['theme']).V::select('density','Dichte',['comfortable'=>'Standard','compact'=>'Kompakt'],$d['density']).'</div><input type="hidden" name="portal_palette" value="'.V::e($d['portal_palette']).'">';
        $h.='<section class="branding-editor-block"><div class="portal-preset-group"><h3>Farbprofile aus dem netstyle Portal</h3><div class="branding-preset-grid dn-palettes">';
        foreach($profiles as $name=>$p)$h.='<button type="button" class="branding-preset-card dn-palette" aria-pressed="false" data-profile-name="'.V::e($name).'" data-profile-preset="'.V::e(json_encode(array_intersect_key($p,array_flip(self::SETTINGS)+PortalPalette::DEFAULT),JSON_THROW_ON_ERROR)).'"><span class="branding-preset-swatches dn-swatches"><i></i><i></i><i></i><i></i></span><strong>'.V::e($name).'</strong></button>';
        $h.='<button type="button" class="branding-preset-card dn-palette" data-profile-custom aria-pressed="false"><span class="branding-preset-swatches dn-swatches"><i></i><i></i><i></i><i></i></span><strong>Individuell</strong></button></div></div>';
        $h.='<h3>Typografie und Darstellung</h3><div class="theme-field-grid">'.$typography;
        $h.='<div class="branding-mode-toolbar" aria-label="Palette bearbeiten"><button type="button" data-palette-mode="light" aria-pressed="true">Hell</button><button type="button" data-palette-mode="dark" aria-pressed="false">Dunkel</button><button type="button" data-palette-advanced aria-expanded="false">Erweiterte Farben</button><button type="button" data-palette-contrast>Optimale Schriftfarben</button></div>';
        $quick=['primary','accent','nav_bg','nav_text','button_primary_bg','button_primary_text','heading','text'];
        foreach(['light'=>'Helle Oberfläche','dark'=>'Dunkle Oberfläche'] as $pane=>$label){
            $h.='<section class="branding-palette-panel" data-palette-pane="'.$pane.'"'.($pane==='dark'?' hidden':'').'><h4>'.V::e($label).'</h4>';
            foreach([true,false] as $base){
                $h.='<div class="branding-token-grid"'.($base?'':' data-advanced-color hidden').'>';
                foreach(PortalPalette::LABELS as $key=>$name){if(in_array($key,$quick,true)!==$base)continue;$k='portal_'.$pane.'_'.$key;$h.='<label class="color-field">'.V::e($name).'<input type="color" name="'.$k.'" value="'.V::e($d[$k]).'"><output class="color-value">'.V::e($d[$k]).'</output></label>';}
                $h.='</div>';
            }$h.='</section>';
        }
        $h.='<p class="r52-contrast-result" role="status"></p><section class="branding-live-preview branding-live-preview--r8"><div class="branding-preview-toolbar"><strong>Portal-Vorschau</strong><span><button type="button" data-preview-mode="light" aria-pressed="true">Hell</button><button type="button" data-preview-mode="dark" aria-pressed="false">Dunkel</button></span></div><div class="branding-preview-shell"><aside><strong>netstyle</strong><span class="active">Dashboard</span><span>Beraterprofile</span><span>Konfiguration</span></aside><div class="branding-preview-content"><h4>Überschrift</h4><p>Normaltext und <span class="preview-link">Linkfarbe</span></p><div class="preview-actions"><span class="preview-primary">Primäraktion</span><span class="preview-secondary">Sekundär</span></div><div class="preview-card">Kartenfläche</div><div class="preview-raised">Erhöhte Fläche</div></div></div></section></section>';
        $exists=$selected!==''&&isset($profiles[$selected]);
        $h.='<section class="branding-editor-block"><h3>Eigene Farbprofile</h3><div class="branding-profile-name-row">'.V::field('profile_name','Profilname',$profileName,'text',false).'<div class="theme-actions branding-profile-actions"><button class="secondary-button" name="operation" value="profile">Farbprofil speichern</button>'.($exists?'<button class="secondary-button" name="operation" value="duplicate">Duplizieren</button><button class="secondary-button" name="operation" value="rename">Umbenennen</button><button name="operation" value="delete" class="danger" data-confirm="Farbprofil „'.V::e($selected).'“ löschen? Das bereits aktive Unternehmensdesign bleibt unverändert." data-confirm-record="'.V::e($selected).'" formnovalidate>Löschen</button>':'').'</div></div><div class="branding-profile-transfer"><label class="profile-import-label">JSON-Datei<input type="file" accept=".json,application/json" data-profile-import></label><button class="secondary-button" type="submit" name="operation" value="export" data-profile-export formnovalidate>JSON exportieren</button></div><p data-profile-result role="status"></p></section><div class="theme-actions unified-theme-actions">'.($mode==='new'?'':'<button name="operation" class="save" value="save">'.($exists?'Als Unternehmensdesign übernehmen':'Unternehmensdesign speichern').'</button>').'<a class="button secondary-button" href="?page=portal_design">Abbrechen</a></div><input type="hidden" name="selected_profile" value="'.V::e($selected).'"></form>';
        return V::panel($selected!==''?'Farbprofil bearbeiten · '.$selected:($mode==='new'?'Farbprofil anlegen':'Unternehmensdesign bearbeiten'),$h);
    }
    /** Download the current editor values without changing the saved or active profile. */
    public function exportProfile(array $f):array {
        $this->s->requireRole('administrator');
        $allowed=array_flip(self::SETTINGS)+PortalPalette::DEFAULT;
        $fields=array_intersect_key($f,$allowed);
        if(array_diff_key($allowed,$fields))throw new \InvalidArgumentException('Profil unvollständig.');
        $validated=ThemeDesign::validated(array_replace(ThemeDesigner::global($this->s),$fields));
        return ['format'=>'sprechstunden-manager/portal-palette/v1','values'=>array_intersect_key($validated,$allowed)];
    }
    public function save(array $f):void {
        $s=$this->s;$s->requireRole('administrator');
        $s->transaction(function()use($s,$f){
            $op=$f['operation']??'';
            if(!in_array($op,['save','profile','delete','rename','duplicate','activate'],true))throw new \InvalidArgumentException('Ungültige Aktion.');
            $profiles=$this->profiles();
            $selected=$f['selected_profile']??'';
            if(!is_string($selected))throw new \InvalidArgumentException('Ungültiges Profil.');
            if($selected!==''){
                if(!isset($profiles[$selected]))throw new \InvalidArgumentException('Profil nicht gefunden.');
                self::verify($f,'profile_revision',self::stamp($selected,$profiles[$selected]));
            }
            if(in_array($op,['activate','save'],true))self::verify($f,'active_revision',self::stamp('',$this->values()));
            if(in_array($op,['activate','save'],true)&&!$s->one('SELECT setting_key FROM organization_settings WHERE organization_id=? AND setting_key=?',[$s->org,self::INITIALIZED])){$s->setting(self::KEY,json_encode($profiles,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE));$s->setting(self::INITIALIZED,'1');}
            if($op==='activate'){$name=$f['selected_profile']??'';if(!is_string($name)||!isset($profiles[$name]))throw new \InvalidArgumentException('Profil nicht gefunden.');ThemeDesigner::persistGlobal($s,ThemeDesign::validated(array_replace(ThemeDesigner::global($s),$profiles[$name])));$s->audit('theme.portal_profile_activated','organization',$s->org);return;}
            if($op==='delete'){$name=$f['selected_profile']??'';if(!is_string($name)||!isset($profiles[$name]))throw new \InvalidArgumentException('Profil nicht gefunden.');unset($profiles[$name]);}
            else {
                $global=ThemeDesigner::global($s);$allowed=array_flip(self::SETTINGS)+PortalPalette::DEFAULT;
                $fields=array_intersect_key($f,$allowed);
                if(array_diff_key($allowed,$fields))throw new \InvalidArgumentException('Profil unvollständig.');
                $d=ThemeDesign::validated(array_replace($global,$fields));
                if($op==='save'){ThemeDesigner::persistGlobal($s,$d);$s->audit('theme.organization_saved','organization',$s->org);return;}
                $name=PortalStore::text(is_string($f['profile_name']??null)?$f['profile_name']:'',80);
                if($op==='profile'){$old=$f['selected_profile']??'';if(!is_string($old)||($old!==''&&!isset($profiles[$old])))throw new \InvalidArgumentException('Profil nicht gefunden.');if($old!==$name&&isset($profiles[$name]))throw new \InvalidArgumentException('Dieser Profilname ist bereits vorhanden.');if($old!==''&&$old!==$name)unset($profiles[$old]);}
                if(in_array($op,['rename','duplicate'],true)){
                    $old=$f['selected_profile']??'';
                    if(!is_string($old)||!isset($profiles[$old]))throw new \InvalidArgumentException('Profil nicht gefunden.');
                    if($name===$old||isset($profiles[$name]))throw new \InvalidArgumentException('Bitte einen neuen, eindeutigen Profilnamen eingeben.');
                    if($op==='rename'){$profiles[$name]=$profiles[$old];unset($profiles[$old]);}
                    else $profiles[$name]=array_intersect_key($d,$allowed);
                }else $profiles[$name]=array_intersect_key($d,$allowed);
            }
            $s->setting(self::KEY,json_encode($profiles,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE));$s->setting(self::INITIALIZED,'1');$s->audit('theme.portal_profile_'.$op,'organization',$s->org);
        });
    }
}
