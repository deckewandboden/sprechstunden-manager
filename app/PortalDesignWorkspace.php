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
    public function render(string $selected=''):string {
        $this->s->requireRole('administrator');$profiles=$this->profiles();$d=$selected!==''&&isset($profiles[$selected])?$profiles[$selected]:$this->values();
        $h='<form method="get" class="configuration-file-row form"><input type="hidden" name="page" value="portal_design">'.V::select('profile','Gespeichertes Farbprofil',[''=>'Aktives Unternehmensdesign']+array_combine(array_keys($profiles),array_keys($profiles)),$selected).'<button>Laden</button></form>';
        $h.='<form method="post" class="portal-profile-form"><input type="hidden" name="csrf" value="'.V::e(Security::csrf()).'"><input type="hidden" name="action" value="portal_design_save"><div class="theme-field-grid">';
        $h.=V::select('portal_font_family','Schriftfamilie',array_combine(array_keys(ThemeDesign::FONTS),array_keys(ThemeDesign::FONTS)),$d['portal_font_family']);
        foreach(['portal_font_size'=>'Grundschrift (px)','portal_heading_size'=>'Seitenüberschrift (px)'] as $k=>$label){[$lo,$hi]=ThemeDesign::NUMBER_RANGES[$k];$h.='<label>'.V::e($label).'<input type="number" step="1" name="'.$k.'" min="'.$lo.'" max="'.$hi.'" required value="'.V::e($d[$k]).'"></label>';}
        $h.=V::select('theme','Standardmodus',['system'=>'System','light'=>'Hell','dark'=>'Dunkel'],$d['theme']).V::select('density','Dichte',['comfortable'=>'Standard','compact'=>'Kompakt'],$d['density']).V::select('portal_palette','Farbprofil',['legacy'=>'Basisfarben','custom'=>'Individuell'],$d['portal_palette']).'</div>';
        $h.='<div class="theme-actions">';foreach(PortalPalette::PROFILES as $p)$h.='<button type="button" class="palette-preset" data-profile-preset="'.V::e(json_encode($p['values'],JSON_THROW_ON_ERROR)).'">'.V::e($p['label']).'</button>';$h.='</div>';
        foreach(['light'=>'Helle Oberfläche','dark'=>'Dunkle Oberfläche'] as $mode=>$label){
            $h.='<h3>'.V::e($label).'</h3><div class="theme-field-grid palette-fields">';
            foreach(PortalPalette::LABELS as $key=>$name){$k='portal_'.$mode.'_'.$key;$h.='<label class="color-field">'.V::e($name).'<input type="color" name="'.$k.'" value="'.V::e($d[$k]).'"><output class="color-value">'.V::e($d[$k]).'</output></label>';}$h.='</div>';
        }
        $h.='<div class="theme-field-grid">'.V::field('profile_name','Profilname',$selected,'text',false).'</div><div class="theme-actions unified-theme-actions"><button name="operation" value="profile">Als Profil speichern / duplizieren</button>'.($selected!==''&&isset($profiles[$selected])?'<button name="operation" value="delete" class="danger" data-confirm="Wirklich löschen?" formnovalidate>Löschen</button>':'').'<button name="operation" class="save" value="save">Unternehmensdesign speichern</button><a class="button danger" href="?page=portal_design">Abbrechen</a></div><input type="hidden" name="selected_profile" value="'.V::e($selected).'"></form>';
        return V::panel('Unternehmensdesign und Farbprofile',$h);
    }
    public function save(array $f):void {
        $s=$this->s;$s->requireRole('administrator');
        $s->transaction(function()use($s,$f){
            $op=$f['operation']??'';
            if(!in_array($op,['save','profile','delete'],true))throw new \InvalidArgumentException('Ungültige Aktion.');
            $profiles=$this->profiles();
            if($op==='delete'){$name=$f['selected_profile']??'';if(!is_string($name)||!isset($profiles[$name]))throw new \InvalidArgumentException('Profil nicht gefunden.');unset($profiles[$name]);}
            else {
                $global=ThemeDesigner::global($s);$allowed=array_flip(self::SETTINGS)+PortalPalette::DEFAULT;
                $fields=array_intersect_key($f,$allowed);
                if(array_diff_key($allowed,$fields))throw new \InvalidArgumentException('Profil unvollständig.');
                $d=ThemeDesign::validated(array_replace($global,$fields));
                if($op==='save'){ThemeDesigner::persistGlobal($s,$d);$s->audit('theme.organization_saved','organization',$s->org);return;}
                $name=PortalStore::text(is_string($f['profile_name']??null)?$f['profile_name']:'',80);
                if(!isset($profiles[$name])&&count($profiles)>=20)throw new \InvalidArgumentException('Maximal 20 Farbprofile.');
                $profiles[$name]=array_intersect_key($d,$allowed);
            }
            $s->setting(self::KEY,json_encode($profiles,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE));$s->audit('theme.portal_profile_'.$op,'organization',$s->org);
        });
    }
}
