<?php
declare(strict_types=1);
namespace SprechstundenManager;
require_once __DIR__.'/AdminView.php';
require_once __DIR__.'/Security.php';
require_once __DIR__.'/Organization.php';
require_once __DIR__.'/Users.php';
require_once __DIR__.'/ConsultationTypes.php';
require_once __DIR__.'/BookingManagement.php';
final class AdminController {
 public static function pages():array{return ['dashboard'=>'Übersicht','organization'=>'Organisation','users'=>'Benutzer','types'=>'Sprechstundentypen','bookings'=>'Buchungen'];}
 public static function render(\PDO $db,array $user,string $page):string {
  $org=(int)$user['organization_id'];
  if(!Security::hasRole($db,(int)$user['id'],'administrator'))throw new \RuntimeException('Access denied');
  $nav=self::pages();
  if(!isset($nav[$page]))throw new \InvalidArgumentException('Unknown page');
  $profile=Organization::get($db,$org);
  if(!$profile)throw new \RuntimeException('Organization unavailable');
  $content=match($page){
   'dashboard'=>'<p>Willkommen, '.AdminView::e($user['email']).'.</p>',
   'organization'=>AdminView::table(['name'=>'Organisation','timezone'=>'Zeitzone'],[$profile]),
   'users'=>AdminView::table(['email'=>'E-Mail','active'=>'Aktiv'],Users::list($db,$org)),
   'types'=>AdminView::table(['name'=>'Bezeichnung','duration_minutes'=>'Dauer (Min.)','active'=>'Aktiv'],ConsultationTypes::list($db,$org)),
   'bookings'=>AdminView::table(['starts_at'=>'Beginn (UTC)','ends_at'=>'Ende (UTC)','display_name'=>'Kontakt','status'=>'Status'],BookingManagement::list($db,$org))
  };
  $content.='<form method="post"><input type="hidden" name="action" value="logout"><input type="hidden" name="csrf" value="'.AdminView::e(Security::csrf()).'"><button type="submit">Abmelden</button></form>';
  return AdminView::page($nav[$page],$content,$nav,$profile['name']);
 }
}
