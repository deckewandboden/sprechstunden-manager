<?php
declare(strict_types=1);
namespace SprechstundenManager;
require_once __DIR__.'/PasswordRecovery.php';
use SprechstundenManager\PortalView as V;
final class AccountSecurityView {
    public static function second(string $label='Authenticator- oder Wiederherstellungscode'):string{return '<label>'.V::e($label).'<input name="second" type="text" autocomplete="one-time-code" pattern=".{1,17}" data-code-limit="17" required></label>';}
    public static function password(string $name='password',string $label='Ihr aktuelles Passwort'):string {
        return '<label>'.V::e($label).'<input name="'.V::e($name).'" type="password" autocomplete="current-password" required></label>';
    }
    public static function newPassword(string $name,string $label):string {
        return '<label>'.V::e($label).'<input name="'.V::e($name).'" type="password" autocomplete="new-password" required></label>';
    }
    public static function enrollment(PortalStore $s):?array {
        $p=$_SESSION['mfa_enroll']??null;
        if(!is_array($p))return null;
        if($p['id']!==$s->actor()||$p['version']!==PortalAuth::version($s->db,$s->actor())||$p['expires']<=time()||AccountSecurity::enabled($s->db,$s->actor())){
            unset($_SESSION['mfa_enroll']);return null;
        }
        return $p;
    }
    public static function account(PortalStore $s,array $profileRetry=[],array $identityRetry=[]):string {
        $id=$s->actor();$enabled=AccountSecurity::enabled($s->db,$id);
        $password=V::panel('Kontosicherheit',V::form('password',self::password('old','Aktuelles Passwort').self::newPassword('new','Neues Passwort (14–72 Byte)').self::newPassword('confirm','Passwort bestätigen').'<p class="r52-field-error" data-password-error role="alert" hidden></p>'.($enabled?self::second('Einmalcode / Wiederherstellung'):''),'Passwort ändern'),anchor:'account-password');
        $h='';
        if($enabled){
            $remaining=AccountSecurity::remaining($s->db,$id);
            $h.=V::panel('Mehrfaktor-Anmeldung','<p>'.V::badge('Aktiv').' · '.(int)$remaining.' Wiederherstellungscodes verfügbar.</p><p>Für Änderungen benötigen Sie Ihr Passwort und einen neuen Authenticator- oder unbenutzten Wiederherstellungscode. Danach müssen Sie sich neu anmelden.</p>');
            $h.=V::panel('Wiederherstellungscodes ersetzen',V::form('mfa_regenerate',self::password().self::second(),'Neue Codes erzeugen'));
            if(empty($s->user['mfa_required_policy']))$h.=V::panel('Mehrfaktor-Anmeldung deaktivieren',V::form('mfa_disable',self::password().self::second(),'Deaktivieren',[],true));
        }elseif($p=self::enrollment($s)){
            $h.=V::panel('Authenticator einrichten','<p>Fügen Sie in Ihrer Authenticator-App ein zeitbasiertes Konto (TOTP, 6 Stellen, 30 Sekunden, SHA-1) mit diesem manuellen Schlüssel hinzu. Er ist fünf Minuten gültig. Geben Sie anschließend den erzeugten Code ein.</p><p class="secret-value"><code>'.V::e($p['secret']).'</code></p>'.V::form('mfa_enable',self::password().'<label>Authenticator-Code<input name="second" type="text" inputmode="numeric" autocomplete="one-time-code" pattern=".{1,6}" data-code-limit="6" required></label>','Aktivieren').V::form('mfa_cancel','','Abbrechen',[],false,'','secondary-button'));
        }else $h.=V::panel('Mehrfaktor-Anmeldung',(!empty($s->user['mfa_setup_required'])?'<p class="notice error">Für Administratoren ist die Einrichtung verpflichtend. Bis dahin bleibt der übrige Arbeitsbereich gesperrt.</p>':'').'<p>Zusätzlicher Schutz mit einer Authenticator-App. Wir empfehlen die Aktivierung insbesondere für Administratoren.</p>'.V::form('mfa_begin',self::password(),'Einrichten'));
        if(empty($s->user['mfa_setup_required'])){
            $hasPublicProfile=$s->role('administrator','advisor');
            $identity=V::panel('Mein Profil','<div class="master-profile-grid">'.PortalImages::form($s,'internal_avatar',$id,'Profilbild','account').'<div class="master-profile-identity">'.PersonalPortal::identity($s,$identityRetry).'</div></div>'
                .($hasPublicProfile?'<div class="account-public-fields" id="account-public-fields">'.PortalController::profileFields($s,$id,'account',$profileRetry).'</div>':''),'<a class="button secondary-button" href="?page=account">‹ Meine Einstellungen</a>','Die E-Mail-Adresse dient zur Anmeldung.');
            $profile='';
            if($hasPublicProfile){
                $profile=V::panel('Landingpage-Darstellung','<div class="master-profile-grid">'.PortalImages::form($s,'public_avatar',$id,'Landingpage-Avatar','account').'<div class="master-profile-identity" id="profile-design">'.LandingLayout::forms($s,$id,'account').'</div></div>','','Öffentliches Bild und persönliche Gestaltung der Landingpages.');
            }
            $work=$s->role('administrator','advisor')&&$s->enabled('calendar')?'<section class="panel dn-profile-work"><div class="dn-profile-work-row"><div><h2>Mein Arbeitsprofil</h2><p>Eigene Arbeitszeiten, Abwesenheiten und Vertretungen verwalten.</p></div><div class="enterprise-list-heading-actions dn-profile-work-actions"><a class="button secondary-button" href="?page=my_hours">Meine Arbeitszeiten</a><a class="button secondary-button" href="?page=my_absences">Meine Abwesenheiten &amp; Vertretung</a></div></div></section>':'';
            $h=$identity.$password.$work.PersonalPortal::render($s).$h.$profile;
        }else $h=$password.$h;
        return $h;
    }
    public static function challenge(?PortalStore $s,string $message=''):string {
        return V::auth('Zweitfaktor bestätigen',V::authForm('mfa_login',self::second(),'Anmelden').V::authForm('logout','','Abbrechen'),$s,$message,'Geben Sie Ihren Authenticator- oder einen unbenutzten Wiederherstellungscode ein.');
    }
    public static function recover(?PortalStore $s,string $message=''):string {
        $email=$s&&(new MessageOutbox($s))->configured()?V::authForm('password_request','<label>E-Mail<input type="email" name="email" autocomplete="email" required></label>','Link anfordern').'<hr>':'';
        return V::auth('Passwort wiederherstellen',$email.V::authForm('password_recover','<label>Wiederherstellungscode<input name="reset_token" type="password" autocomplete="off" pattern=".{1,64}" data-code-limit="64" required></label>'.self::newPassword('new','Neues Passwort (14–72 Byte)').self::newPassword('confirm','Passwort bestätigen').'<p class="r52-field-error" data-password-error role="alert" hidden></p>','Passwort setzen').'<p><a href="./">Zur Anmeldung</a></p>',$s,$message,'Fordern Sie einen Wiederherstellungscode an oder wenden Sie sich an Ihre Administration. Er ist 30 Minuten gültig.');
    }
    public static function issuePage(PortalStore $s,int $id):string {
        $s->requireRole('administrator');
        if($id===$s->actor())throw new \InvalidArgumentException('Eigenes Konto kann hier nicht zurückgesetzt werden.');
        $target=$s->one('SELECT id,email FROM users WHERE organization_id=? AND id=? AND active=1',[$s->org,$id])??throw new \InvalidArgumentException('Aktives Konto nicht gefunden.');
        $h='<p><strong>'.V::e($target['email']).'</strong></p><p>Prüfen Sie die Identität des Kontoinhabers außerhalb des Portals. Geben Sie den einmalig angezeigten Code ausschließlich über einen sicheren, vereinbarten Kanal weiter. Es wird keine E-Mail versendet.</p>';
        $h.=V::form('user_reset_issue',self::password().(AccountSecurity::enabled($s->db,$s->actor())?self::second():''),'Einmalcode erzeugen',['id'=>$id]);
        return V::shell('Passwort-Wiederherstellung',V::panel('Code ausstellen',$h).'<p><a href="?page=users">Zurück</a></p>',$s,(new PortalController($s))->nav(),'users');
    }
    public static function issued(PortalStore $s,string $token):string {
        return V::shell('Wiederherstellungscode',V::panel('Einmalig angezeigter Code','<p class="secret-value"><code id="reset-code">'.V::e($token).'</code></p><p>Gültig für 30 Minuten. Nur an den verifizierten Kontoinhaber weitergeben. Der Code wird nicht erneut angezeigt. Die Anmeldung mit Authenticator bleibt unverändert.</p><p><a href="?recover=1">Wiederherstellungsseite</a> · <a href="?page=users">Zur Benutzerverwaltung</a></p>'),$s,(new PortalController($s))->nav(),'users');
    }
    public static function recoveryCodes(array $codes,?PortalStore $s=null):string {
        $h='<p>Speichern Sie die folgenden Codes jetzt offline an einem geschützten Ort. Jeder Code funktioniert genau einmal. Sie werden nicht erneut angezeigt. Ihre bisherigen Sitzungen wurden beendet.</p><ul class="recovery-codes">';
        foreach($codes as $code)$h.='<li><code>'.V::e($code).'</code></li>';
        return V::auth('Wiederherstellungscodes',$h.'</ul><p><a class="button" href="./">Erneut anmelden</a></p>',$s);
    }
}
