<?php
declare(strict_types=1);
namespace SprechstundenManager;
require_once __DIR__.'/ThemeDesign.php';
require_once __DIR__.'/ThemeFonts.php';
require_once __DIR__.'/PersonalPortal.php';
final class PortalView {
    private static string $styleNonce='';
    public static function styleNonce(string $nonce):void{self::$styleNonce=$nonce;}
    public static function e(mixed $v):string{return htmlspecialchars((string)$v,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');}
    public static function field(string $name,string $label,string $value='',string $type='text',bool $required=true):string {
        return '<label>'.self::e($label).'<input name="'.self::e($name).'" type="'.self::e($type).'" value="'.self::e($value).'"'.($required?' required':'').'></label>';
    }
    public static function area(string $name,string $label,string $value=''):string{return '<label>'.self::e($label).'<textarea name="'.self::e($name).'" rows="4" required>'.self::e($value).'</textarea></label>';}
    public static function select(string $name,string $label,array $options,string|int $selected=''):string{
        $h='<label>'.self::e($label).'<select name="'.self::e($name).'" required>';
        foreach($options as $id=>$v)$h.='<option value="'.self::e($id).'"'.((string)$id===(string)$selected?' selected':'').'>'.self::e($v).'</option>';
        return $h.'</select></label>';
    }
    public static function options(array $rows,string $label='name'):array{return array_column($rows,$label,'id');}
    public static function form(string $action,string $fields,string $button='Speichern',array $hidden=[],bool $danger=false):string {
        $h='<form method="post" class="form"><input type="hidden" name="csrf" value="'.self::e(Security::csrf()).'"><input type="hidden" name="action" value="'.self::e($action).'">';
        foreach($hidden as $k=>$v)$h.='<input type="hidden" name="'.self::e($k).'" value="'.self::e($v).'">';
        return $h.$fields.'<div class="actions"><button class="'.($danger?'danger':'save').'"'.($danger?' data-confirm="'.self::e($button==='Löschen'?'Wirklich löschen?':$button.' – wirklich ausführen?').'"':'').'>'.self::e($button).'</button>'.($fields!==''&&!$danger?'<button type="reset" class="cancel">Abbrechen</button>':'').'</div></form>';
    }
    public static function panel(string $title,string $body):string{return '<section class="panel"><h2>'.self::e($title).'</h2>'.$body.'</section>';}
    public static function table(array $headers,array $rows):string {
        $opts='<option value="">Weitere Spaltenfilter</option>';foreach($headers as $index=>$label)if($label!=='Aktionen')$opts.='<option value="'.$index.'">'.self::e($label).'</option>';
        $h='<div class="table-tools"><div class="table-filter-row"><label>Suche <input type="search" class="table-search" placeholder="Tabelle filtern"></label><button type="button" class="table-apply">Filtern</button><button type="button" class="table-reset">Zurücksetzen</button></div><div class="table-filter-row table-filter-advanced"><div class="table-filter-fields"><label>Spalte <select class="table-column">'.$opts.'</select></label><label>Enthält <input class="table-column-value" placeholder="Suchbegriff"></label></div><button type="button" class="table-apply">Anwenden</button><span class="table-counter">'.count($rows).' von '.count($rows).'</span></div></div><div class="table-scroll"><table><thead><tr>';
        $classes=[];
        foreach($headers as $v){$index=count($classes);$action=$v==='Aktionen'||($v==='Aktion'&&array_filter($rows,fn($row)=>str_contains((string)($row[$index]??''),'<form')||str_contains((string)($row[$index]??''),'<a ')));$status=$v==='Status'||$v==='Mehrfaktor';$class=$action?'action-cell':($status?'status-cell':'data-cell');$classes[]=$class;$h.='<th scope="col" class="'.$class.'"><button type="button" class="sort">'.self::e($v).' <span aria-hidden="true">↕</span></button></th>';}
        $h.='</tr></thead><tbody>';
        foreach($rows as $row){$h.='<tr>';foreach($row as $i=>$v){$class=$classes[$i]??'data-cell';$content=$v;
            if($class==='action-cell'&&str_contains($v,'<form')){
                // Keep all actual controls server-rendered, accessible without scripting; long rows remain compact until opened.
                $content='<details class="row-actions"><summary>'.(str_contains($v,'>Löschen</button>')?'Bearbeiten / Löschen':'Bearbeiten / Aktionen').'</summary><div class="row-action-body">'.$v.'</div></details>';
            }
            $h.='<td class="'.$class.'" data-label="'.self::e($headers[$i]??'').'"><div class="cell-content">'.$content.'</div></td>';
        }$h.='</tr>';}
        return $h.'</tbody></table>'.(!$rows?'<p class="empty table-empty">Keine Einträge vorhanden.</p>':'').'</div>';
    }
    public static function badge(string $s):string{return '<span class="badge">'.self::e(['open'=>'Offen','booked'=>'Gebucht','cancelled'=>'Storniert','in_progress'=>'In Bearbeitung','closed'=>'Abgeschlossen','pending'=>'Ausstehend','test_processed'=>'Test verarbeitet','draft'=>'Entwurf','prepared'=>'Entwurf erzeugt','retry'=>'Wiederholung geplant','failed'=>'Fehlgeschlagen','active'=>'Aktiv','paused'=>'Pausiert','revoked'=>'Widerrufen'][$s]??$s).'</span>';}
    public static function shell(string $title,string $body,?PortalStore $s=null,array $nav=[],string $active='',string $message='',bool $error=false,?array $design=null,array $legal=[],string $publicHome='./',string $hero='',array|string $publicContact='',bool $frame=false):string {
        $brand=$s?->organization()['name']??'SprechstundenManager';$settings=$s?Organization::settings($s->db,$s->org):[];
        $name=$settings['brand_name']??$brand;
        $logo=$s&&PortalImages::exists($s,'organization_logo',$s->org)?'<img class="brand-logo" alt="'.self::e($name).'" src="?image=organization_logo&amp;owner='.$s->org.'">':'';
        $d=$design===null?ThemeDesign::fromSettings($settings):ThemeDesign::validated($design);
        $personal=$nav&&$s&&$s->actor()&&empty($s->user['mfa_setup_required'])?PersonalPortal::get($s):PersonalPortal::DEFAULT;
        if($nav)$d=PersonalPortal::apply($d,$personal);
        $nonce=self::$styleNonce!==''?' nonce="'.self::e(self::$styleNonce).'"':'';
        $mask=$hero!==''&&$logo!==''&&is_array($publicContact)&&($publicContact['logo_tint']??'')==='primary';
        if($mask)$logo='<span class="brand-logo brand-mask" role="img" aria-label="'.self::e($name).'"></span>';
        $maskCss=$mask?'.brand-mask{mask:url("?image=organization_logo&owner='.$s->org.'") center/contain no-repeat;-webkit-mask:url("?image=organization_logo&owner='.$s->org.'") center/contain no-repeat;}':'';

        $backgroundAttrs='';foreach(['hero_background','hero_pattern','portrait_background','portrait_pattern','hero_gradient_direction','portrait_gradient_direction','hero_hotspot_palette','portrait_hotspot_palette',...array_keys(LandingLayout::DEFAULT),...LandingStyle::MODES] as $key)$backgroundAttrs.=' data-'.str_replace('_','-',$key).'="'.self::e($d[$key]).'"';
        if($hero!=='')$backgroundAttrs.=' data-landing-style-values="'.self::e(json_encode(array_intersect_key($d,LandingStyle::DEFAULT),JSON_THROW_ON_ERROR)).'"';
        if(is_array($publicContact)&&!empty($publicContact['layout_keys']))$backgroundAttrs.=' data-user-layout-keys="'.self::e(implode(',',$publicContact['layout_keys'])).'"';
        $h='<!doctype html><html lang="de"'.$backgroundAttrs.($nav?' data-portal-palette="'.self::e($d['portal_palette']).'" data-personal-colors="'.self::e($personal['colors']).'" data-company-theme="'.self::e($design===null?ThemeDesign::fromSettings($settings)['theme']:$design['theme']).'" data-company-density="'.self::e(ThemeDesign::fromSettings($settings)['density']).'"':'').' data-theme="'.self::e($d['theme']).'" data-density="'.self::e($d['density']).'" data-header-layout="'.self::e($d['header_layout']).'" data-footer-layout="'.self::e($d['footer_layout']).'" data-reduced-motion="'.self::e($personal['motion']).'" data-r02-palette="'.($d['primary_color']==='#014ba4'&&$d['secondary_color']==='#041b4a'?'original':'custom').'"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>'.self::e($title.' – '.$name).'</title><link rel="stylesheet" href="assets/portal.css?v=0846">'.($hero!==''?'<link rel="stylesheet" href="assets/landing-r02.css?v=0846">':'').'<style'.$nonce.'>'.ThemeDesign::css($d).($nav?PortalPalette::css($d):'').ThemeFonts::css($s).$maskCss.'</style>'.($frame?'':'<script defer src="assets/portal.js?v=0846"></script>').'</head><body'.($hero!==''?' class="landing-page"':'').'>';
        if($nav){
            $h.='<div class="layout"><aside class="sidebar" id="sidebar"><a class="brand" href="?page=dashboard">'.($logo?:self::e($name)).'<small>SprechstundenManager</small></a><nav aria-label="Hauptnavigation">';
            foreach($nav as $group=>$items){$h.='<details open><summary>'.self::e($group).'</summary>';foreach($items as $key=>$label)$h.='<a class="nav-item'.($key===$active?' active':'').'"'.($key===$active?' aria-current="page"':'').' href="?page='.self::e($key).'">'.self::e($label).'</a>';$h.='</details>';}
            $email=$s?->user['email']??'';
            $profile=$s&&$s->actor()?$s->one('SELECT public_name FROM advisor_profiles WHERE user_id=?',[$s->actor()]):null;
            $display=$personal['name']!==''?$personal['name']:($profile['public_name']??$email);
            $parts=preg_split('/[\s.@_\-]+/u',$display,-1,PREG_SPLIT_NO_EMPTY);$initials=mb_strtoupper(mb_substr($parts[0]??'?',0,1).mb_substr($parts[1]??'',0,1));
            $role=$s?->user['roles'][0]??'';$roleLabel=['administrator'=>'Administrator','advisor'=>'Berater','editor'=>'Redaktion','viewer'=>'Leser'][$role]??'';
            $userPhoto=$s&&$s->actor()&&empty($s->user['mfa_setup_required'])&&PortalImages::exists($s,'internal_avatar',$s->actor())?'<img class="account-avatar" alt="" src="?image=internal_avatar&amp;owner='.$s->actor().'">':'<span class="avatar account-avatar" aria-hidden="true">'.self::e($initials).'</span>';
            $search=$s&&empty($s->user['mfa_setup_required'])&&$s->role('administrator')&&$s->enabled('contacts')?'<form class="global-search" method="get" role="search"><input type="hidden" name="page" value="contacts"><input type="search" name="q" maxlength="190" required placeholder="Kontakt oder E-Mail suchen …" aria-label="Kontakte durchsuchen"><button type="submit">Suchen</button></form>':'<strong class="topbar-page">'.self::e($title).'</strong>';
            $h.='</nav><div class="sidebar-footer"><span>'.self::e($name).'</span><small>SprechstundenManager</small></div></aside><div class="workspace"><header class="topbar"><button type="button" id="nav-toggle" aria-controls="sidebar" aria-expanded="false">☰ Menü</button>'.$search.'<details class="user-menu"><summary class="user-menu-trigger">'.$userPhoto.'<span class="user-data"><strong>'.self::e($display).'</strong><span>'.self::e($roleLabel).'</span></span><span class="user-menu-chevron" aria-hidden="true">⌄</span></summary><div class="user-menu-dropdown"><div class="user-menu-heading"><strong>'.self::e($display).'</strong><span>Persönlicher Bereich</span></div><a href="?page=account">Meine Einstellungen</a>'.($s&&$s->role('administrator','advisor')&&$s->enabled('consultations')?'<a href="?page=my_sessions">Meine Sprechstunden</a>':'').($s&&$s->role('administrator','advisor')&&$s->enabled('appointments')?'<a href="?page=bookings">Meine Beratungstermine</a>':'').self::form('logout','','Abmelden').'</div></details></header><main id="main"><h1>'.self::e($title).'</h1>';
        }else {
            $publicBrand=($logo&&$d['logo_mode']==='text'?str_replace(['<img ','<span '],['<img hidden ','<span hidden '],$logo):$logo).'<span class="public-brand-name"'.($logo&&$d['logo_mode']==='logo'?' hidden':'').'>'.self::e($name).'</span>';
            if($hero!==''&&is_array($publicContact)){
                $contact='<span class="header-text">'.self::e($d['header_text']).'</span>';
                if(!empty($publicContact['phone']))$contact.='<a href="tel:'.self::e(preg_replace('/[^+0-9]/','',$publicContact['phone'])).'">'.self::e($publicContact['phone']).'</a>';
                if(!empty($publicContact['email']))$contact.='<a href="mailto:'.self::e($publicContact['email']).'">'.self::e($publicContact['email']).'</a>';
                if(!empty($publicContact['site']))$contact.='<a class="website" href="'.self::e($publicContact['site']).'">'.self::e(parse_url($publicContact['site'],PHP_URL_HOST)).' ↗</a>';
                $h.='<header class="header public-header"><div class="wrap header-inner public-header-inner"><a class="brand" href="'.self::e($publicHome).'">'.$publicBrand.'</a><div class="header-contact">'.$contact.'</div></div></header>'.$hero.'<main class="public">';
            }else $h.='<header class="public-header"><div class="public-header-inner"><a class="brand" href="'.self::e($publicHome).'">'.$publicBrand.'</a><div class="public-contact"><span class="header-text">'.self::e($d['header_text']).'</span>'.($publicContact!==''?'<span>'.self::e($publicContact).'</span>':'').'</div></div></header>'.$hero.'<main class="public">'.($hero===''?'<h1>'.self::e($title).'</h1>':'');
        }
        if($message!=='')$h.='<div role="'.($error?'alert':'status').'" class="notice'.($error?' error':'').'">'.self::e($message).'</div>';
        $h.=$body.'</main>';
        $links='';
        if($legal)$links='<nav class="public-legal" aria-label="Rechtliche Hinweise">'.($legal['imprint']!==''?'<a href="'.self::e($legal['imprint']).'">Impressum</a>':'<span>Impressum</span>').($legal['privacy']!==''?'<a href="'.self::e($legal['privacy']).'">Datenschutz</a>':'<span>Datenschutz</span>').'</nav>';
        if($hero!==''&&is_array($publicContact)){
            $address=$publicContact['address']??'';$ft=$d['footer_text']!==''?$d['footer_text']:($address?:$name);
            $h.='<footer class="footer public-footer"><div class="wrap footer-inner public-footer-inner"><span class="footer-text" data-default="'.self::e($address?:$name).'">'.self::e($ft).'</span>'.$links.'</div></footer>';
        }else $h.=$nav?'<footer>SprechstundenManager · R08.46</footer>':'<footer class="public-footer"><div class="public-footer-inner">'.'<span class="footer-text" data-default="'.self::e($name).'">'.self::e($d['footer_text']!==''?$d['footer_text']:($hero!==''?$name:'')).'</span>'.$links.'<small>SprechstundenManager · R08.46</small></div></footer>';
        if($nav)$h.='</div></div>';
        return $h.'</body></html>';
    }
}
