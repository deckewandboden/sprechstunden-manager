<?php
declare(strict_types=1);
namespace SprechstundenManager;
final class PortalView {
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
        return $h.$fields.'<div class="actions"><button class="'.($danger?'danger':'save').'"'.($danger?' data-confirm="Wirklich löschen bzw. stornieren?"':'').'>'.self::e($button).'</button></div></form>';
    }
    public static function panel(string $title,string $body):string{return '<section class="panel"><h2>'.self::e($title).'</h2>'.$body.'</section>';}
    public static function table(array $headers,array $rows):string {
        $h='<div class="table-tools"><label>Suche <input type="search" class="table-search" placeholder="Tabelle filtern"></label></div><div class="table-scroll"><table><thead><tr>';
        foreach($headers as $v)$h.='<th scope="col"><button type="button" class="sort">'.self::e($v).' <span>↕</span></button></th>';
        $h.='</tr></thead><tbody>';
        foreach($rows as $row){$h.='<tr>';foreach($row as $v)$h.='<td>'.$v.'</td>';$h.='</tr>';}
        return $h.'</tbody></table>'.(!$rows?'<p class="empty">Keine Einträge vorhanden.</p>':'').'</div>';
    }
    public static function badge(string $s):string{return '<span class="badge">'.self::e(['open'=>'Offen','booked'=>'Gebucht','cancelled'=>'Storniert','in_progress'=>'In Bearbeitung','closed'=>'Abgeschlossen','pending'=>'Ausstehend','test_processed'=>'Test verarbeitet','draft'=>'Entwurf','prepared'=>'Entwurf erzeugt','retry'=>'Wiederholung geplant','failed'=>'Fehlgeschlagen','active'=>'Aktiv','paused'=>'Pausiert','revoked'=>'Widerrufen'][$s]??$s).'</span>';}
    public static function shell(string $title,string $body,?PortalStore $s=null,array $nav=[],string $active='',string $message='',bool $error=false):string {
        $brand=$s?->organization()['name']??'SprechstundenManager';$settings=$s?Organization::settings($s->db,$s->org):[];
        $name=$settings['brand_name']??$brand;$logo=$s&&PortalImages::exists($s,'organization_logo',$s->org)?'<img class="brand-logo" alt="'.self::e($name).'" src="?image=organization_logo&amp;owner='.$s->org.'">':'';$theme=$settings['theme']??'system';$density=$settings['density']??'comfortable';
        if(!in_array($theme,['light','dark','system'],true))$theme='system';if(!in_array($density,['comfortable','compact'],true))$density='comfortable';
        $css='';foreach(['primary_color'=>'--primary','secondary_color'=>'--sidebar'] as $k=>$v)if(preg_match('/^#[a-f0-9]{6}$/iD',$settings[$k]??''))$css.=$v.':'.$settings[$k].';';
        $h='<!doctype html><html lang="de" data-theme="'.self::e($theme).'" data-density="'.self::e($density).'"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>'.self::e($title.' – '.$name).'</title><link rel="stylesheet" href="assets/portal.css"><script defer src="assets/portal.js"></script></head><body>';
        if($css)$h.='<div hidden id="brand-colors" data-colors="'.self::e($css).'"></div>';
        if($nav){
            $h.='<div class="layout"><aside class="sidebar" id="sidebar"><a class="brand" href="?page=dashboard">'.($logo?:self::e($name)).'<small>SprechstundenManager</small></a><nav aria-label="Hauptnavigation">';
            foreach($nav as $group=>$items){$h.='<details open><summary>'.self::e($group).'</summary>';foreach($items as $key=>$label)$h.='<a class="nav-item'.($key===$active?' active':'').'"'.($key===$active?' aria-current="page"':'').' href="?page='.self::e($key).'">'.self::e($label).'</a>';$h.='</details>';}
            $h.='</nav></aside><div class="workspace"><header class="topbar"><button type="button" id="nav-toggle" aria-controls="sidebar" aria-expanded="false">☰ Menü</button><strong>'.self::e($title).'</strong><details class="user-menu"><summary>'.self::e($s?->user['email']??'').'</summary><a href="?page=account">Mein Konto</a>'.self::form('logout','','Abmelden').'</details></header><main id="main"><h1>'.self::e($title).'</h1>';
        }else $h.='<header class="public-header"><a class="brand" href="./">'.($logo?:self::e($name)).'</a></header><main class="public"><h1>'.self::e($title).'</h1>';
        if($message!=='')$h.='<div role="'.($error?'alert':'status').'" class="notice'.($error?' error':'').'">'.self::e($message).'</div>';
        $h.=$body.'</main><footer> SprechstundenManager · R08 · Staging / kein externer Versand</footer>';
        if($nav)$h.='</div></div>';
        return $h.'</body></html>';
    }
}
