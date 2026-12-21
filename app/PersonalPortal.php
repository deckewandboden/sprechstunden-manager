<?php
declare(strict_types=1);
namespace SprechstundenManager;
use SprechstundenManager\PortalView as V;
/** Separate personal settings, scoped to the authenticated user and never exported. */
final class PersonalPortal {
    const DEFAULT=['name'=>'','mode'=>'organization','colors'=>'organization','density'=>'organization','motion'=>'0'];
    public static function get(PortalStore $s):array {
        if(!$s->actor())return self::DEFAULT;
        $r=$s->one('SELECT setting_value FROM organization_settings WHERE organization_id=? AND setting_key=?',[$s->org,'personal_'.$s->actor()]);
        if(!$r)return self::DEFAULT;
        $v=json_decode($r['setting_value'],true,16,JSON_THROW_ON_ERROR);
        return self::validate($v);
    }
    public static function validate(array $v):array {
        $out=[];
        foreach(self::DEFAULT as $k=>$default){
            if(!is_string($v[$k]??null))throw new \InvalidArgumentException('Ungültige persönliche Einstellung.');
            $value=$v[$k];$out[$k]=match($k){
                'name'=>$value===''?'':ContactInput::name($value),
                'mode'=>self::choice($value,['organization','light','dark','system']),
                'colors'=>self::choice($value,['organization','monochrome','contrast']),
                'density'=>self::choice($value,['organization','comfortable','compact']),
                'motion'=>self::choice($value,['0','1'])
            };
        }return $out;
    }
    private static function choice(string $value,array $allowed):string {
        if(!in_array($value,$allowed,true))throw new \InvalidArgumentException('Ungültige persönliche Auswahl.');return $value;
    }
    public static function save(PortalStore $s,array $f):void {
        if(!$s->actor()||!empty($s->user['mfa_setup_required']))throw new PortalDenied('Nur eigene Einstellungen.');
        if(($f['appearance_only']??'')==='1'){
            $current=self::get($s);$company=ThemeDesign::fromSettings(Organization::settings($s->db,$s->org));
            $f['name']=$current['name'];
            if($current['mode']==='organization'&&$f['mode']===$company['theme'])$f['mode']='organization';
            if($current['density']==='organization'&&$f['density']===$company['density'])$f['density']='organization';
        }
        $data=self::validate($f);$s->transaction(function()use($s,$data){$s->setting('personal_'.$s->actor(),json_encode($data,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE));$s->audit('account.preferences','user',$s->actor());});
    }
    public static function apply(array $design,array $prefs):array {
        if($prefs['mode']!=='organization')$design['theme']=$prefs['mode'];
        if($prefs['density']!=='organization')$design['density']=$prefs['density'];
        return ThemeDesign::validated($design);
    }
    public static function saveName(PortalStore $s,string $name):void {
        $p=self::get($s);$p['name']=$name;self::save($s,$p);
    }
    public static function identity(PortalStore $s):string {
        $p=self::get($s);
        return V::panel('Mein Profil',V::form('personal_name',V::field('name','Name (intern)',$p['name'],'text',false).'<label>Login-E-Mail<input type="email" value="'.V::e($s->user['email']).'" readonly></label>'));
    }
    private static function cards(string $name,string $label,array $values,string $selected,string $help=''):string {
        $h='<fieldset class="personal-choices"><legend>'.V::e($label).'</legend><div class="personal-choice-grid count-'.count($values).'">';
        foreach($values as $k=>$v)$h.='<label class="personal-choice"><input type="radio" name="'.$name.'" value="'.$k.'"'.($k===$selected?' checked':'').'><span>'.V::e($v).'</span></label>';
        return $h.'</div>'.($help!==''?'<p class="personal-help">'.V::e($help).'</p>':'').'</fieldset>';
    }
    public static function render(PortalStore $s):string {
        $p=self::get($s);$company=ThemeDesign::fromSettings(Organization::settings($s->db,$s->org));
        $fields=self::cards('mode','Modus',['system'=>'System','light'=>'Hell','dark'=>'Dunkel'],$p['mode']==='organization'?$company['theme']:$p['mode']);
        $fields.=self::cards('colors','Farbdarstellung',['organization'=>'Unternehmen','monochrome'=>'Schwarz-Weiß','contrast'=>'Hoher Kontrast'],$p['colors'],'Unternehmensfarben verwenden das zentrale Branding. Schwarz-Weiß und hoher Kontrast gelten nur für Sie.');
        $fields.=self::cards('density','Dichte',['comfortable'=>'Standard','compact'=>'Kompakt'],$p['density']==='organization'?$company['density']:$p['density'],'Kompakt reduziert Tabellen- und Formabstände, ohne Funktionen auszublenden.');
        $fields.='<label class="personal-motion"><input type="checkbox" name="motion" value="1"'.($p['motion']==='1'?' checked':'').'><span><strong>Bewegung reduziert</strong><small>Reduziert Übergänge und Animationen für eine ruhigere Oberfläche.</small></span></label>';
        return '<section class="panel personal-settings-card"><form method="post" class="personal-settings-form"><input type="hidden" name="csrf" value="'.V::e(Security::csrf()).'"><input type="hidden" name="action" value="personal_preferences"><input type="hidden" name="appearance_only" value="1"><fieldset class="personal-display"><legend>Darstellung</legend>'.$fields.'</fieldset><div class="personal-save"><button class="save">Persönliche Einstellungen speichern</button></div></form></section>';
    }
}
