<?php
declare(strict_types=1);
namespace SprechstundenManager;
require_once __DIR__.'/ThemeDesign.php';
require_once __DIR__.'/ThemeFonts.php';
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
        $h='<div class="table-tools"><label>Suche <input type="search" class="table-search" placeholder="Tabelle filtern"></label></div><div class="table-scroll"><table><thead><tr>';
        $classes=[];
        foreach($headers as $v){$action=in_array($v,['Aktion','Aktionen'],true);$status=$v==='Status'||$v==='Mehrfaktor';$class=$action?'action-cell':($status?'status-cell':'data-cell');$classes[]=$class;$h.='<th scope="col" class="'.$class.'"><button type="button" class="sort">'.self::e($v).' <span aria-hidden="true">↕</span></button></th>';}
        $h.='</tr></thead><tbody>';
        foreach($rows as $row){$h.='<tr>';foreach($row as $i=>$v){$class=$classes[$i]??'data-cell';$content=$v;
            if($class==='action-cell'&&str_contains($v,'<form')){
                // Keep all actual controls server-rendered, accessible without scripting; long rows remain compact until opened.
                $content='<details class="row-actions"><summary>'.(str_contains($v,'>Löschen</button>')?'Bearbeiten / Löschen':'Bearbeiten / Aktionen').'</summary><div class="row-action-body">'.$v.'</div></details>';
            }
            $h.='<td class="'.$class.'" data-label="'.self::e($headers[$i]??'').'"><div class="cell-content">'.$content.'</div></td>';
        }$h.='</tr>';}
        return $h.'</tbody></table>'.(!$rows?'<p class="empty">Keine Einträge vorhanden.</p>':'').'</div>';
    }
    public static function badge(string $s):string{return '<span class="badge">'.self::e(['open'=>'Offen','booked'=>'Gebucht','cancelled'=>'Storniert','in_progress'=>'In Bearbeitung','closed'=>'Abgeschlossen','pending'=>'Ausstehend','test_processed'=>'Test verarbeitet','draft'=>'Entwurf','prepared'=>'Entwurf erzeugt','retry'=>'Wiederholung geplant','failed'=>'Fehlgeschlagen','active'=>'Aktiv','paused'=>'Pausiert','revoked'=>'Widerrufen'][$s]??$s).'</span>';}
    public static function shell(string $title,string $body,?PortalStore $s=null,array $nav=[],string $active='',string $message='',bool $error=false,?array $design=null,array $legal=[],string $publicHome='./',string $hero=''):string {
        $brand=$s?->organization()['name']??'SprechstundenManager';$settings=$s?Organization::settings($s->db,$s->org):[];
        $name=$settings['brand_name']??$brand;
        $logo=$s&&PortalImages::exists($s,'organization_logo',$s->org)?'<img class="brand-logo" alt="'.self::e($name).'" src="?image=organization_logo&amp;owner='.$s->org.'">':'';
        $d=$design===null?ThemeDesign::fromSettings($settings):ThemeDesign::validated($design);
        $nonce=self::$styleNonce!==''?' nonce="'.self::e(self::$styleNonce).'"':'';
        $h='<!doctype html><html lang="de" data-theme="'.self::e($d['theme']).'" data-density="'.self::e($d['density']).'" data-header-layout="'.self::e($d['header_layout']).'" data-footer-layout="'.self::e($d['footer_layout']).'"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>'.self::e($title.' – '.$name).'</title><link rel="stylesheet" href="assets/portal.css"><style'.$nonce.'>'.ThemeDesign::css($d).ThemeFonts::css($s).'</style><script defer src="assets/portal.js"></script></head><body'.($hero!==''?' class="landing-page"':'').'>';
        if($nav){
            $h.='<div class="layout"><aside class="sidebar" id="sidebar"><a class="brand" href="?page=dashboard">'.($logo?:self::e($name)).'<small>SprechstundenManager</small></a><nav aria-label="Hauptnavigation">';
            foreach($nav as $group=>$items){$h.='<details open><summary>'.self::e($group).'</summary>';foreach($items as $key=>$label)$h.='<a class="nav-item'.($key===$active?' active':'').'"'.($key===$active?' aria-current="page"':'').' href="?page='.self::e($key).'">'.self::e($label).'</a>';$h.='</details>';}
            $h.='</nav></aside><div class="workspace"><header class="topbar"><button type="button" id="nav-toggle" aria-controls="sidebar" aria-expanded="false">☰ Menü</button><strong>'.self::e($title).'</strong><details class="user-menu"><summary>'.self::e($s?->user['email']??'').'</summary><a href="?page=account">Mein Konto</a>'.self::form('logout','','Abmelden').'</details></header><main id="main"><h1>'.self::e($title).'</h1>';
        }else {
            $publicBrand=match($d['logo_mode']){'text'=>self::e($name),'logo'=>$logo?:self::e($name),default=>$logo.'<span>'.self::e($name).'</span>'};
            $h.='<header class="public-header"><div class="public-header-inner"><a class="brand" href="'.self::e($publicHome).'">'.$publicBrand.'</a>'.($d['header_text']!==''?'<span class="header-text">'.self::e($d['header_text']).'</span>':'').'</div></header>'.$hero.'<main class="public">'.($hero===''?'<h1>'.self::e($title).'</h1>':'');
        }
        if($message!=='')$h.='<div role="'.($error?'alert':'status').'" class="notice'.($error?' error':'').'">'.self::e($message).'</div>';
        $h.=$body.'</main>';
        $links='';
        if($legal)$links='<nav class="public-legal" aria-label="Rechtliche Hinweise"><a href="'.self::e($legal['privacy']).'">Datenschutz</a><a href="'.self::e($legal['imprint']).'">Impressum</a></nav>';
        $h.=$nav?'<footer>SprechstundenManager · R08 · Staging / kein externer Versand</footer>':'<footer class="public-footer"><div class="public-footer-inner">'.($d['footer_text']!==''?'<span>'.self::e($d['footer_text']).'</span>':'').$links.'<small>SprechstundenManager · R08 · Staging / kein externer Versand</small></div></footer>';
        if($nav)$h.='</div></div>';
        return $h.'</body></html>';
    }
}
