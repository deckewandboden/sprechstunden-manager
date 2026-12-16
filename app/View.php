<?php
declare(strict_types=1);
namespace SM;
use PDO;

function field(string $name,string $label,mixed $value='',string $type='text',bool $required=true,string $attrs=''): string {
    return '<label class="form-field"><span>'.e($label).'</span><input class="portal-input" name="'.e($name).'" type="'.e($type).'" value="'.e($value).'" '.($required?'required ':'').$attrs.'></label>';
}
function area(string $name,string $label,string $v='',bool $required=false): string {return '<label class="form-field sm-full"><span>'.e($label).'</span><textarea class="portal-input" name="'.e($name).'" rows="4" '.($required?'required':'').'>'.e($v).'</textarea></label>';}
function selectField(string $name,string $label,array $options,mixed $v=''): string {
    $out='<label class="form-field"><span>'.e($label).'</span><select class="portal-input" name="'.e($name).'">';
    foreach($options as $key=>$lbl)$out.='<option value="'.e($key).'"'.((string)$key===(string)$v?' selected':'').'>'.e($lbl).'</option>';return $out.'</select></label>';
}
function tick(string $name,string $label,bool $on=false): string {return '<label class="sm-check"><input type="checkbox" name="'.e($name).'" value="1"'.($on?' checked':'').'><span>'.e($label).'</span></label>';}
function hidden(string $k,mixed $v): string {return '<input type="hidden" name="'.e($k).'" value="'.e($v).'">';}
function btn(string $title='Speichern',string $class='sm-save',string $attrs=''): string {return '<button type="submit" class="primary-button '.e($class).'" '.$attrs.'>'.e($title).'</button>';}
function linkBtn(string $label,string $route,array $p=[],string $class='secondary-button'): string {return '<a class="'.e($class).'" href="'.e(url($route,$p)).'">'.e($label).'</a>';}
function formStart(string $route,string $act,array $params=[],bool $upload=false): string {
    return '<form method="post" action="'.e(url($route,$params)).'" class="portal-form sm-form"'.($upload?' enctype="multipart/form-data"':'').'>'.csrfInput().hidden('action',$act);
}
function formEnd(string $label='Speichern',?string $cancel=null): string {return '<div class="form-actions sm-actions">'.btn($label).($cancel?linkBtn('Abbrechen',$cancel,[],'secondary-button sm-cancel'):'').'</div></form>';}
function actionForm(string $route,string $act,int $id,string $label,bool $danger=false,array $extra=[]): string {
    $prompt=match($act){'confirm-booking'=>'Outlook-Einladung an den Kontakt verbindlich freigeben?','graph-disconnect'=>'Microsoft-Verbindung wirklich trennen? Offene externe Termine bleiben bestehen.','graph-abandon'=>'Nicht ausgeführten Microsoft-Auftrag verwerfen?',default=>'Wirklich löschen bzw. absagen?'};
    $s='<form class="sm-inline" method="post" action="'.e(url($route)).'"'.($danger?' data-confirm="'.e($prompt).'"':'').'>'.csrfInput().hidden('action',$act).hidden('id',$id);foreach($extra as $k=>$v)$s.=hidden($k,$v);
    return $s.btn($label,$act==='confirm-booking'?'sm-save':($danger?'sm-delete':'sm-secondary')).'</form>';
}
function panel(string $title,string $body,string $actions=''): string {return '<section class="panel sm-panel"><div class="panel-header"><h2>'.e($title).'</h2>'.$actions.'</div><div class="sm-pad">'.$body.'</div></section>';}
function title(string $title,string $desc='',string $actions=''): string {return '<div class="page-heading sm-heading"><div><h1>'.e($title).'</h1>'.($desc!==''?'<p>'.e($desc).'</p>':'').'</div>'.$actions.'</div>';}
function pill(string $label,string $style=''): string {return '<span class="sm-pill '.e($style).'">'.e($label).'</span>';}
function table(array $heads,array $data,string $key=''): string {
    $out='<div class="sm-tablebox" data-table><div class="sm-filter"><input class="portal-input" type="search" data-filter aria-label="Tabelle durchsuchen" placeholder="Tabelle durchsuchen …"><select class="portal-input" data-column aria-label="Spaltenfilter"><option value="">Alle Spalten</option>';
    foreach($heads as $i=>$h)if($h!=='Aktionen')$out.='<option value="'.$i.'">'.e($h).'</option>';
    $out.='</select><button type="button" class="secondary-button" data-clear>Zurücksetzen</button><span data-count>'.count($data).' Einträge</span></div><div class="sm-table-scroll"><table class="table" id="'.e($key).'"><thead><tr>';
    foreach($heads as $i=>$h)$out.='<th scope="col"'.($h!=='Aktionen'?' aria-sort="none"':'').'>'.($h==='Aktionen'?e($h):'<button type="button" data-sort="'.$i.'">'.e($h).' <span aria-hidden="true">↕</span></button>').'</th>';
    $out.='</tr></thead><tbody>';
    foreach($data as $row){$out.='<tr>';foreach($row as $cell){$pair=is_array($cell);$out.='<td'.($pair?' data-sort-value="'.e($cell[1]).'"':'').'>'.($pair?$cell[0]:e($cell)).'</td>';}$out.='</tr>';}
    return $out.'</tbody></table><p class="sm-empty"'.($data?' hidden':'').'>Keine Einträge vorhanden.</p></div></div>';
}
function raw(string $html,string $sort=''): array {return [$html,$sort];}
function roleName(string $r): string {return ['admin'=>'Administrator','advisor'=>'Berater','reader'=>'Leser'][$r]??$r;}
function themeName(string $r): string {return ['system'=>'System','light'=>'Hell','dark'=>'Dunkel'][$r]??$r;}
function headHtml(string $title,string $mode='light',string $accent='#0054a6'): void {
    echo '<!doctype html><html lang="de" data-theme-mode="'.e($mode).'" data-color-mode="unternehmen" data-density="standard"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><meta name="color-scheme" content="light dark"><meta id="portal-theme-color" name="theme-color" content="#F5F8FC"><title>'.e($title).' | SprechstundenManager</title>';
    $assets=require __DIR__.'/assets.php';foreach($assets as $asset)echo '<link rel="stylesheet" href="assets/'.e($asset).'">';
    echo '<link rel="stylesheet" href="assets/company-theme.css"><link rel="stylesheet" href="assets/sm.css"><script defer src="assets/sm.js"></script></head>';
}
function loginShell(string $heading,string $form,array $s=[],string $message=''): void {
    headHtml($heading);echo '<body class="login-body"><div class="login-shell"><section class="login-brand"><div class="login-logo">'.brand($s,true).'</div><div class="login-copy"><h1>Sprechstunden<br>einfach organisieren.</h1><p>Termine, Beratung und Kontakte zentral verwalten.</p></div></section><section class="login-panel"><div class="login-card sm-login"><h2>'.e($heading).'</h2>'.($message?'<p class="sm-message" role="alert">'.e($message).'</p>':'').$form.'</div></section></div></body></html>';
}
function brand(array $s,bool $dark=false): string {
    if(!empty($s['logo'])||($dark&&!empty($s['logo_dark'])))return '<img class="sm-brand-logo" src="'.e(url('logo',['variant'=>$dark?'dark':'light'])).'" alt="'.e($s['organization']??'SprechstundenManager').'">';
    return '<strong class="sm-brand-text">'.e($s['organization']??'SprechstundenManager').'</strong>';
}
function navLink(string $r,string $name,string $current,string $symbol=''): string {return '<a class="nav-item'.($r===$current?' active':'').'"'.($r===$current?' aria-current="page"':'').' href="'.e(url($r)).'"><span class="nav-icon" aria-hidden="true">'.e($symbol).'</span><span>'.e($name).'</span></a>';}
function shell(PDO $p,array $u,string $route,string $content): void {
    $s=settings($p);headHtml($s['organization'],$u['theme']);
    echo '<body><div class="app-shell sm-shell"><aside class="sidebar"><a class="brand brand-link" href="'.e(url('dashboard')).'">'.brand($s,true).'</a><nav class="navigation" aria-label="Hauptnavigation">'.navLink('dashboard','Dashboard',$route,'⌂');
    $links=['sessions'=>['sessions','Sprechstunden','▦'],'bookings'=>['bookings','Beratungstermine','□'],'calendar'=>['calendar','Kalender','▤'],'questions'=>['questions','Fragen','≡'],'contacts'=>['contacts','Kontakte','◎']];
    foreach($links as $r=>$l)if(moduleOn($p,$l[0]))echo navLink($r,$l[1],$route,$l[2]);if(admin($u)&&moduleOn($p,'reminders'))echo navLink('reminders','Erinnerungen',$route,'✉');
    if(admin($u)){
        $sub=['organization'=>'Unternehmensdaten','users'=>'Benutzer & Rollen','modules'=>'Module','types'=>'Sprechstundentypen','topics'=>'Beratungsthemen','landing-config'=>'Landingpages','worktime'=>'Arbeitszeiten','absences'=>'Abwesenheiten','closed'=>'Feiertage & Sperrtage','audit'=>'Änderungsprotokoll','integrations'=>'Integrationen & Konnektoren','system'=>'Systemstatus'];$deps=['types'=>'sessions','topics'=>'bookings','landing-config'=>'landing','worktime'=>'calendar','absences'=>'calendar','closed'=>'calendar'];
        echo '<div class="nav-divider"></div><details class="sm-nav-details"'.(isset($sub[$route])?' open':'').'><summary>Organisation &amp; Stammdaten</summary><div class="sm-subnav">';foreach($sub as $r=>$n)if(!isset($deps[$r])||moduleOn($p,$deps[$r]))echo navLink($r,$n,$route);echo '</div></details>';
    }elseif(moduleOn($p,'calendar')){echo navLink('worktime','Meine Arbeitszeiten',$route,'◷').navLink('absences','Meine Abwesenheiten',$route,'▧');}
    echo navLink('profile','Meine Einstellungen',$route,'⚙').'</nav><div class="sidebar-footer"><span>SprechstundenManager</span><small>'.e(VERSION).'</small></div></aside><div class="main-column"><header class="topbar"><button type="button" class="secondary-button sm-mobile-menu" data-menu aria-expanded="false">Menü</button>';
    if(moduleOn($p,'contacts'))echo '<form class="global-search" method="get" action="index.php"><input type="hidden" name="r" value="contacts"><input class="portal-input" name="q" type="search" aria-label="Kontakte suchen" placeholder="Kontakt, Firma oder E-Mail suchen …"><button class="primary-button" type="submit">Suchen</button></form>';
    echo '<div class="sm-account">'.(!empty($u['profile_image'])?'<img class="sm-avatar" src="'.e(url('profile-image',['id'=>$u['id']])).'" alt="">':'<span class="avatar">'.e(mb_substr($u['name'],0,2)).'</span>').'<a href="'.e(url('profile')).'"><strong>'.e($u['name']).'</strong><small>'.e(roleName($u['role'])).'</small></a><form method="post" action="'.e(url('logout')).'" class="sm-inline">'.csrfInput().btn('Abmelden','sm-secondary').'</form></div></header><main class="content sm-content">';
    if($m=takeFlash())echo '<p class="sm-message" role="status">'.e($m).'</p>';
    echo $content.'</main></div></div></body></html>';
}
function installView(array $errors=[],string $message=''): void {
    $s='<p>Erstinstallation. Datenbank und erstes Administratorkonto festlegen.</p>';
    if($errors)$s.='<ul class="sm-errors">'.implode('',array_map(fn($x)=>'<li>'.e($x).'</li>',$errors)).'</ul>';
    else $s.=formStart('install','install').field('setup_key','Einmaliger Installationsschlüssel','','password',true,'autocomplete="off"').field('host','Datenbankserver','localhost').field('port','Port',3306,'number').field('database','Datenbank').field('db_user','Datenbankbenutzer').field('db_password','Datenbankpasswort','','password',false,'autocomplete="off"').field('organization','Organisation').field('admin_name','Name des Administrators').field('admin_email','Anmelde-E-Mail','','email').field('password','Passwort (mind. 12 Zeichen)','','password',true,'autocomplete="new-password"').field('confirm','Passwort wiederholen','','password',true,'autocomplete="new-password"').formEnd('Installation starten');
    loginShell('Ersteinrichtung',$s,[],$message);
}
