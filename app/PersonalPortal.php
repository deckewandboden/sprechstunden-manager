<?php
declare(strict_types=1);
namespace SprechstundenManager;
use SprechstundenManager\PortalView as V;
/** Separate personal settings, scoped to the authenticated user and never exported. */
final class PersonalPortal {
    const DEFAULT=['name'=>'','mode'=>'organization','colors'=>'organization','density'=>'organization','motion'=>'0'];
    public static function get(PortalStore $s):array {
        return self::forUser($s,$s->actor());
    }
    public static function forUser(PortalStore $s,int $id):array {
        if(!$id)return self::DEFAULT;
        if($id!==$s->actor())$s->requireRole('administrator');
        if(!$s->one('SELECT id FROM users WHERE organization_id=? AND id=?',[$s->org,$id]))throw new PortalDenied('Benutzer nicht verfügbar.');
        $r=$s->one('SELECT setting_value FROM organization_settings WHERE organization_id=? AND setting_key=?',[$s->org,'personal_'.$id]);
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
    private static function appearanceRevision(array $p,array $company):string {
        return hash('sha256',json_encode([
            $p['mode'],$p['colors'],$p['density'],$p['motion'],
            $p['mode']==='organization'?$company['theme']:null,
            $p['density']==='organization'?$company['density']:null
        ],JSON_THROW_ON_ERROR));
    }
    public static function save(PortalStore $s,array $f):void {
        if(!$s->actor()||!empty($s->user['mfa_setup_required']))throw new PortalDenied('Nur eigene Einstellungen.');
        $s->transaction(function()use($s,$f){
            if(($f['appearance_only']??'')==='1'){
                $current=self::get($s);
                $company=ThemeDesign::fromSettings(Organization::settings($s->db,$s->org));
                if(($f['appearance_revision']??'')!==self::appearanceRevision($current,$company))
                    throw new \InvalidArgumentException('Die Darstellung wurde zwischenzeitlich geändert. Bitte laden Sie die Einstellungen neu.');
                $f['name']=$current['name'];
                if($current['mode']==='organization'&&($f['mode']??null)===$company['theme'])$f['mode']='organization';
                if($current['density']==='organization'&&($f['density']??null)===$company['density'])$f['density']='organization';
            }
            self::persistLocked($s,$f);
        });
    }
    private static function persistLocked(PortalStore $s,array $fields):void {
        $data=self::validate($fields);
        $s->setting('personal_'.$s->actor(),json_encode($data,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE));
        $s->audit('account.preferences','user',$s->actor());
    }
    public static function apply(array $design,array $prefs):array {
        if($prefs['mode']!=='organization')$design['theme']=$prefs['mode'];
        if($prefs['density']!=='organization')$design['density']=$prefs['density'];
        return ThemeDesign::validated($design);
    }
    public static function identityRevision(PortalStore $s,int $id,string $name,string $email):string {
        return hash('sha256',serialize([$s->org,$id,$name,$email]));
    }
    private static function checkIdentity(PortalStore $s,int $id,string $revision):void {
        $user=$s->one('SELECT email FROM users WHERE organization_id=? AND id=? FOR UPDATE',[$s->org,$id])??throw new PortalDenied('Benutzer nicht verfügbar.');
        if(!hash_equals(self::identityRevision($s,$id,self::displayName($s,$id),$user['email']),$revision))
            throw new \InvalidArgumentException('Die Kontodaten wurden zwischenzeitlich geändert. Bitte die aktuellen Angaben prüfen.');
    }
    public static function saveName(PortalStore $s,string $name,?string $revision=null):void {
        if(!$s->actor()||!empty($s->user['mfa_setup_required']))throw new PortalDenied('Nur eigene Einstellungen.');
        $s->transaction(function()use($s,$name,$revision){
            if($revision!==null)self::checkIdentity($s,$s->actor(),$revision);
            $p=self::get($s);
            $p['name']=$name;
            self::persistLocked($s,$p);
        });
    }
    public static function displayName(PortalStore $s,int $id):string {
        return self::forUser($s,$id)['name']?:($s->one('SELECT public_name FROM advisor_profiles WHERE user_id=?',[$id])['public_name']??'');
    }
    public static function saveIdentity(PortalStore $s,int $id,string $name,string $email,?string $revision=null):void {
        $s->requireRole('administrator');$name=ContactInput::name($name);$email=ContactInput::email($email);
        $s->transaction(function()use($s,$id,$name,$email,$revision){
            if($revision!==null)self::checkIdentity($s,$id,$revision);
            $u=$s->one('SELECT email FROM users WHERE organization_id=? AND id=?',[$s->org,$id])??throw new PortalDenied('Benutzer nicht verfügbar.');
            $prefs=self::forUser($s,$id);$prefs['name']=$name;
            if($s->one('SELECT id FROM users WHERE organization_id=? AND email=? AND id<>?',[$s->org,$email,$id]))throw new \InvalidArgumentException('Diese Login-E-Mail ist bereits vorhanden.');
            $s->setting('personal_'.$id,json_encode($prefs,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE));
            if($u['email']!==$email){$s->run('UPDATE users SET email=? WHERE organization_id=? AND id=?',[$email,$s->org,$id]);$s->run('DELETE FROM password_reset_tokens WHERE user_id=?',[$id]);PortalAuth::invalidate($s->db,$id);}
            $s->audit('user.identity','user',$id);
        });
    }
    public static function identity(PortalStore $s,array $retry=[]):string {
        $name=self::displayName($s,$s->actor());
        $email=$s->user['email'];
        $revision=self::identityRevision($s,$s->actor(),$name,$email);
        if(is_string($retry['identity_revision']??null)&&hash_equals($revision,$retry['identity_revision'])){
            if(is_string($retry['name']??null))$name=$retry['name'];
            if($s->role('administrator')&&is_string($retry['login_email']??null))$email=$retry['login_email'];
        }
        return V::form('personal_name',V::field('name','Name',$name).($s->role('administrator')?V::field('login_email','E-Mail-Adresse',$email,'email'):'<label>E-Mail-Adresse<input type="email" value="'.V::e($s->user['email']).'" readonly></label>'),'Profil speichern',['identity_revision'=>$revision]);
    }
    // Markup from the approved R08.61 settings component. The labels and
    // miniature previews describe the real, persisted personal preferences.
    private static function choicePreview(string $name,string $key):string {
        if($name==='mode'){
            $variant=['light'=>'hell','dark'=>'dunkel','system'=>'system'][$key];
            return '<span class="dn-theme-mini dn-mini-'.$variant.'" aria-hidden="true"><i></i><b><i></i><i></i></b></span>';
        }
        $variant=['organization'=>'unternehmen','monochrome'=>'monochrom','contrast'=>'kontrast','comfortable'=>'standard','compact'=>'kompakt'][$key];
        return '<span class="dn-option-symbol dn-option-'.$variant.'" aria-hidden="true"><i></i><i></i><i></i></span>';
    }
    private static function cards(string $name,string $label,array $values,string $selected,string $help=''):string {
        $helpId='personal-help-'.$name;
        $h='<fieldset class="personal-choices"'.($help!==''?' aria-describedby="'.$helpId.'" title="'.V::e($help).'"':'').'><legend>'.V::e($label).'</legend><div class="personal-choice-grid count-'.count($values).'">';
        foreach($values as $k=>$v)$h.='<label class="personal-choice"><input type="radio" name="'.$name.'" value="'.$k.'"'.($k===$selected?' checked':'').'>'.self::choicePreview($name,$k).'<span class="personal-choice-title"><strong>'.V::e($v).'</strong></span></label>';
        return $h.'</div>'.($help!==''?'<p id="'.$helpId.'" class="personal-help personal-help-accessible">'.V::e($help).'</p>':'').'</fieldset>';
    }
    public static function render(PortalStore $s):string {
        $p=self::get($s);$company=ThemeDesign::fromSettings(Organization::settings($s->db,$s->org));
        $fields=self::cards('mode','Modus',['light'=>'Hell','dark'=>'Dunkel','system'=>'System'],$p['mode']==='organization'?$company['theme']:$p['mode']);
        $fields.=self::cards('colors','Farbdarstellung',['organization'=>'Unternehmen','monochrome'=>'Monochrom','contrast'=>'Hoher Kontrast'],$p['colors'],'Unternehmensfarben verwenden das zentrale Branding. Monochrom und hoher Kontrast gelten nur für Sie.');
        $fields.=self::cards('density','Dichte',['comfortable'=>'Standard','compact'=>'Kompakt'],$p['density']==='organization'?$company['density']:$p['density'],'Kompakt reduziert Tabellen- und Formabstände, ohne Funktionen auszublenden.');
        $fields.='<label class="personal-motion"><input type="checkbox" name="motion" value="1"'.($p['motion']==='1'?' checked':'').'><span><strong>Bewegung reduzieren</strong><small>Reduziert Übergänge und Animationen.</small></span></label>';
        return '<section class="panel personal-settings-card" id="account-display"><div class="panel-header"><h2>Darstellung</h2></div><form method="post" class="personal-settings-form"><input type="hidden" name="csrf" value="'.V::e(Security::csrf()).'"><input type="hidden" name="action" value="personal_preferences"><input type="hidden" name="appearance_only" value="1"><input type="hidden" name="appearance_revision" value="'.self::appearanceRevision($p,$company).'"><fieldset class="personal-display"><legend>Persönliches Erscheinungsbild</legend>'.$fields.'</fieldset><div class="personal-save"><button class="save">Persönliche Einstellungen speichern</button></div></form></section>';
    }
}
