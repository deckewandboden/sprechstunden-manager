<?php
declare(strict_types=1);
namespace SprechstundenManager;
final class AdminView {
 public static function e(string $s):string{return htmlspecialchars($s,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');}
 public static function page(string $title,string $content,array $nav=[],string $brand='SprechstundenManager'):string {
  $links='';foreach($nav as $key=>$label){$links.='<a href="?page='.rawurlencode($key).'">'.self::e($label).'</a>';}
  return '<!doctype html><html lang="de"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>'.self::e($title).'</title><link rel="stylesheet" href="assets/admin.css"></head><body><header>'.self::e($brand).'</header><div class="layout"><nav aria-label="Hauptnavigation">'.$links.'</nav><main><h1>'.self::e($title).'</h1>'.$content.'</main></div></body></html>';
 }
 public static function table(array $columns,array $rows):string {
  $html='<div class="table-wrap"><table><thead><tr>';
  foreach($columns as $label)$html.='<th scope="col">'.self::e($label).'</th>';
  $html.='</tr></thead><tbody>';
  foreach($rows as $row){$html.='<tr>';foreach($columns as $key=>$label)$html.='<td>'.self::e((string)($row[$key]??'')).'</td>';$html.='</tr>';}
  if(!$rows)$html.='<tr><td colspan="'.count($columns).'">Keine Einträge vorhanden.</td></tr>';
  return $html.'</tbody></table></div>';
 }
 public static function login(string $csrf,string $error=''):string {
  return self::page('Anmeldung',($error!==''?'<p role="alert">'.self::e($error).'</p>':'').'<form method="post"><input type="hidden" name="csrf" value="'.self::e($csrf).'"><label>E-Mail<input type="email" name="email" required autocomplete="username"></label><label>Passwort<input type="password" name="password" required autocomplete="current-password"></label><button type="submit">Anmelden</button></form>');
 }
}
