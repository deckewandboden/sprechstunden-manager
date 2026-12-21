<?php
declare(strict_types=1);
namespace SprechstundenManager;
use SprechstundenManager\PortalView as V;
/** Organization-wide portal typography and 42 palette tokens, separate from public landingpage. */
final class PortalDesignWorkspace {
    const KEY='portal_named_profiles';
    const SETTINGS=['portal_font_family','portal_font_size','portal_heading_size','theme','density'];
    public function __construct(private PortalStore $s){}
    private function values():array{return array_intersect_key(ThemeDesigner::global($this->s),array_flip(self::SETTINGS)+PortalPalette::DEFAULT);}
    private function profiles():array{
        $r=$this->s->one('SELECT setting_value FROM organization_settings WHERE organization_id=? AND setting_key=?',[$this->s->org,self::KEY]);
        return $r?json_decode($r['setting_value'],true,16,JSON_THROW_ON_ERROR):[];
    }
    public function render(string $selected='',bool $edit=false):string {
        $this->s->requireRole('administrator');$profiles=$this->profiles();$d=$selected!==''&&isset($profiles[$selected])?$profiles[$selected]:$this->values();
        if(!$edit&&$selected===''){
            $rows=[['Unternehmensdesign',V::badge('Aktiv'),'<a class="button" href="?page=portal_design&amp;edit=active">Bearbeiten</a>']];
            foreach($profiles as $name=>$values){$rows[]=[V::e($name),V::badge('Gespeichert'),'<a class="button" href="?page=portal_design&amp;edit=profile&amp;profile='.rawurlencode($name).'">Bearbeiten</a>'.V::form('portal_design_save','','Löschen',['operation'=>'delete','selected_profile'=>$name],true)];}
            return V::panel('Unternehmensdesign und Farbprofile',V::table(['Farbprofil','Status','Aktionen'],$rows));
        }
        $h='<form method="get" id="palette-load"><input type="hidden" name="page" value="portal_design"><input type="hidden" name="edit" value="profile"></form>';
        $select=str_replace(['<select ',' required>'], ['<select form="palette-load" ','>'],V::select('profile','Gespeichertes Farbprofil',[''=>'Aktives Unternehmensdesign']+array_combine(array_keys($profiles),array_keys($profiles)),$selected));
        $h.='<form method="post" class="portal-profile-form"><input type="hidden" name="csrf" value="'.V::e(Security::csrf()).'"><input type="hidden" name="action" value="portal_design_save"><div class="theme-field-grid">';
        $h.=V::select('portal_font_family','Schriftfamilie',ThemeDesign::OPTIONS['portal_font_family'],$d['portal_font_family']);
        foreach(['portal_font_size'=>'Grundschrift (px)','portal_heading_size'=>'Seitenüberschrift (px)'] as $k=>$label){[$lo,$hi]=ThemeDesign::NUMBER_RANGES[$k];$h.='<label>'.V::e($label).'<input type="number" step="1" name="'.$k.'" min="'.$lo.'" max="'.$hi.'" required value="'.V::e($d[$k]).'"></label>';}
        $h.=V::select('theme','Standardmodus',['system'=>'System','light'=>'Hell','dark'=>'Dunkel'],$d['theme']).V::select('density','Dichte',['comfortable'=>'Standard','compact'=>'Kompakt'],$d['density']).'</div><input type="hidden" name="portal_palette" value="'.V::e($d['portal_palette']).'">';
        $h.='<section class="branding-editor-block"><h3>Farbprofil &amp; Designsystem</h3><div class="branding-preset-grid">';
        foreach(PortalPalette::PROFILES as $id=>$p)$h.='<button type="button" class="branding-preset-card" aria-pressed="false" data-profile-preset="'.V::e(json_encode($p['values'],JSON_THROW_ON_ERROR)).'"><span class="branding-preset-swatches"><i></i><i></i><i></i></span><strong>'.V::e(str_replace('Netstyle','netstyle',$p['label'])).'</strong></button>';
        $h.='<button type="button" class="branding-preset-card" data-profile-custom aria-pressed="false"><span class="branding-preset-swatches"><i></i><i></i><i></i></span><strong>Individuell</strong></button></div>';
        $h.='<div class="branding-mode-toolbar" aria-label="Palette bearbeiten"><button type="button" data-palette-mode="light" aria-pressed="true">Hell</button><button type="button" data-palette-mode="dark" aria-pressed="false">Dunkel</button><button type="button" data-palette-advanced aria-expanded="false">Erweiterte Farben</button><button type="button" data-palette-contrast>Optimale Schriftfarben</button></div>';
        $quick=['primary','accent','nav_bg','nav_text','button_primary_bg','button_primary_text','heading','text'];
        foreach(['light'=>'Helle Oberfläche','dark'=>'Dunkle Oberfläche'] as $mode=>$label){
            $h.='<section class="branding-palette-panel" data-palette-pane="'.$mode.'"'.($mode==='dark'?' hidden':'').'><h4>'.V::e($label).'</h4>';
            foreach([true,false] as $base){
                $h.='<div class="branding-token-grid"'.($base?'':' data-advanced-color hidden').'>';
                foreach(PortalPalette::LABELS as $key=>$name){if(in_array($key,$quick,true)!==$base)continue;$k='portal_'.$mode.'_'.$key;$h.='<label class="color-field">'.V::e($name).'<input type="color" name="'.$k.'" value="'.V::e($d[$k]).'"><output class="color-value">'.V::e($d[$k]).'</output></label>';}
                $h.='</div>';
            }$h.='</section>';
        }
        $h.='<p class="r52-contrast-result" role="status"></p><section class="branding-live-preview branding-live-preview--r8"><div class="branding-preview-toolbar"><strong>Portal-Vorschau</strong><span><button type="button" data-preview-mode="light" aria-pressed="true">Hell</button><button type="button" data-preview-mode="dark" aria-pressed="false">Dunkel</button></span></div><div class="branding-preview-shell"><aside><strong>netstyle</strong><span class="active">Dashboard</span><span>Beraterprofile</span><span>Konfiguration</span></aside><div class="branding-preview-content"><h4>Überschrift</h4><p>Normaltext und <span class="preview-link">Linkfarbe</span></p><div class="preview-actions"><span class="preview-primary">Primäraktion</span><span class="preview-secondary">Sekundär</span></div><div class="preview-card">Kartenfläche</div><div class="preview-raised">Erhöhte Fläche</div></div></div></section></section>';
        $exists=$selected!==''&&isset($profiles[$selected]);
        $h.='<section class="branding-editor-block"><h3>Eigene Farbprofile</h3><div class="theme-field-grid">'.V::field('profile_name','Profilname',$selected,'text',false).'</div><div class="theme-actions"><button name="operation" value="profile">Als Profil speichern</button>'.($exists?'<button name="operation" value="duplicate">Duplizieren</button><button name="operation" value="rename">Umbenennen</button><button name="operation" value="delete" class="danger" data-confirm="Wirklich löschen?" formnovalidate>Löschen</button>':'').'</div><div class="branding-profile-transfer"><button type="button" data-profile-export>JSON exportieren</button><label class="profile-import-label">JSON-Datei<input type="file" accept=".json,application/json" data-profile-import></label></div><p data-profile-result role="status"></p></section><div class="theme-actions unified-theme-actions"><button name="operation" class="save" value="save">Unternehmensdesign speichern</button><a class="button" href="?page=portal_design">Abbrechen</a></div><input type="hidden" name="selected_profile" value="'.V::e($selected).'"></form>';
        return V::panel('Unternehmensdesign und Farbprofile',$h);
    }
    public function save(array $f):void {
        $s=$this->s;$s->requireRole('administrator');
        $s->transaction(function()use($s,$f){
            $op=$f['operation']??'';
            if(!in_array($op,['save','profile','delete','rename','duplicate'],true))throw new \InvalidArgumentException('Ungültige Aktion.');
            $profiles=$this->profiles();
            if($op==='delete'){$name=$f['selected_profile']??'';if(!is_string($name)||!isset($profiles[$name]))throw new \InvalidArgumentException('Profil nicht gefunden.');unset($profiles[$name]);}
            else {
                $global=ThemeDesigner::global($s);$allowed=array_flip(self::SETTINGS)+PortalPalette::DEFAULT;
                $fields=array_intersect_key($f,$allowed);
                if(array_diff_key($allowed,$fields))throw new \InvalidArgumentException('Profil unvollständig.');
                $d=ThemeDesign::validated(array_replace($global,$fields));
                if($op==='save'){ThemeDesigner::persistGlobal($s,$d);$s->audit('theme.organization_saved','organization',$s->org);return;}
                $name=PortalStore::text(is_string($f['profile_name']??null)?$f['profile_name']:'',80);
                if($op!=='rename'&&!isset($profiles[$name])&&count($profiles)>=20)throw new \InvalidArgumentException('Maximal 20 Farbprofile.');
                if(in_array($op,['rename','duplicate'],true)){
                    $old=$f['selected_profile']??'';
                    if(!is_string($old)||!isset($profiles[$old]))throw new \InvalidArgumentException('Profil nicht gefunden.');
                    if($name===$old||isset($profiles[$name]))throw new \InvalidArgumentException('Bitte einen neuen, eindeutigen Profilnamen eingeben.');
                    if($op==='rename'){$profiles[$name]=$profiles[$old];unset($profiles[$old]);}
                    else $profiles[$name]=array_intersect_key($d,$allowed);
                }else $profiles[$name]=array_intersect_key($d,$allowed);
            }
            $s->setting(self::KEY,json_encode($profiles,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE));$s->audit('theme.portal_profile_'.$op,'organization',$s->org);
        });
    }
}
