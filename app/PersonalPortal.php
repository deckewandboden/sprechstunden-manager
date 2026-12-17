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
        $data=self::validate($f);$s->transaction(function()use($s,$data){$s->setting('personal_'.$s->actor(),json_encode($data,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE));$s->audit('account.preferences','user',$s->actor());});
    }
    public static function apply(array $design,array $prefs):array {
        if($prefs['mode']!=='organization')$design['theme']=$prefs['mode'];
        if($prefs['density']!=='organization')$design['density']=$prefs['density'];
        return ThemeDesign::validated($design);
    }
    private static function cards(string $name,string $label,array $values,string $selected):string {
        $h='<fieldset class="personal-choices"><legend>'.V::e($label).'</legend><div class="personal-choice-grid">';
        foreach($values as $k=>$v)$h.='<label class="personal-choice" data-mode-card="'.V::e($k).'"><input type="radio" name="'.$name.'" value="'.$k.'"'.($k===$selected?' checked':'').'><span>'.V::e($v).'</span></label>';
        return $h.'</div></fieldset>';
    }
    public static function render(PortalStore $s):string {
        $p=self::get($s);
        $fields=V::field('name','Name (intern)',$p['name'],'text',false).'<label>Login-E-Mail<input type="email" value="'.V::e($s->user['email']).'" readonly></label>';
        $fields.=self::cards('mode','Modus',['organization'=>'Unternehmensvorgabe','light'=>'Hell','dark'=>'Dunkel','system'=>'System'],$p['mode']);
        $fields.=self::cards('colors','Farbdarstellung',['organization'=>'Unternehmen','monochrome'=>'Monochrom','contrast'=>'Hoher Kontrast'],$p['colors']);
        $fields.=self::cards('density','Dichte',['organization'=>'Unternehmensvorgabe','comfortable'=>'Standard','compact'=>'Kompakt'],$p['density']);
        $fields.='<label class="check"><input type="checkbox" name="motion" value="1"'.($p['motion']==='1'?' checked':'').'> Bewegung reduzieren</label>';
        return V::panel('Mein Profil und persönliches Erscheinungsbild','<p>Persönliche Darstellung – unabhängig von Organisation und Landingpage. Änderungen werden sofort als Vorschau angezeigt, aber erst beim Speichern übernommen.</p>'.V::form('personal_preferences',$fields,'Persönliche Einstellungen speichern'));
    }
}
