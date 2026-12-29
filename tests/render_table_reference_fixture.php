<?php
declare(strict_types=1);
// Render the actual reusable production component with the same deterministic
// rows that the original HTML component will receive in the browser test.
require dirname(__DIR__).'/app/PortalView.php';
require dirname(__DIR__).'/app/Security.php';
use SprechstundenManager\PortalView as V;
if(getenv('CI')!=='true'||getenv('SM_TEST_ISOLATED')!=='1')throw new RuntimeException('CI only');
$topics=['Thema','Dauer','Status','Aktionen'];
$rows=[
 ['KI im Unternehmen','30 Min.','Aktiv'],
 ['Automatisierung','45 Min.','Inaktiv'],
 ['Datenschutz und sicherer KI-Einsatz','60 Min.','Aktiv'],
];
$cases=[];
foreach([
 'records'=>[$topics,$rows,['Bearbeiten','Löschen']],
 'empty'=>[$topics,[],['Bearbeiten','Löschen']],
 'wide'=>[['Sprechstundentyp','Wochentag','Uhrzeit','Berater','Termine','Landingpages','Status','Aktionen'],[
    ['Offene KI-Sprechstunde','Montag','11:00 – 12:00 Uhr','Markus Wacker','13','2','Aktiv'],
    ['Datenschutz und sichere Automatisierung','Donnerstag','14:00 – 15:30 Uhr','Alex Beispiel','4','1','Inaktiv']
 ],['Bearbeiten','Duplizieren','Deaktivieren','Löschen']],
 'dated'=>[['Datum','Uhrzeit','Sprechstundentyp','Berater','Status','Aktionen'],[
    ['11.01.2027','11:00 – 12:00 Uhr','Offene KI-Sprechstunde','Markus Wacker','Geplant'],
    ['18.01.2027','11:00 – 12:00 Uhr','Datenschutz','Alex Beispiel','Entwurf']
 ],['Bearbeiten','Vorschau','Löschen']]
] as $name=>[$headers,$data,$actions]){
 $rendered=[];
 foreach($data as $index=>$r){
  $cells=[];foreach($r as $i=>$value)$cells[]=($headers[$i]==='Status'?V::badge($value):V::e($value));
  $buttons='';foreach($actions as $label)$buttons.=match($label){
    'Löschen'=>V::form('topic_delete','','Löschen',['id'=>$index+1],true),
    'Deaktivieren'=>V::form('type_active','','Deaktivieren',['id'=>$index+1,'active'=>0],true),
    default=>'<a class="button" href="?page=topics&amp;edit='.($index+1).'">'.V::e($label).'</a>'
  };
  $rendered[]=[...$cells,$buttons];
 }
 $cases[$name]=['headers'=>$headers,'data'=>$data,'actions'=>$actions,'html'=>V::panel('Beratungsthemen',V::table($headers,$rendered))];
}
file_put_contents('/tmp/sm-r0874-table-components.json',json_encode($cases,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE));

$cancelled=V::table(['Konkreter Termin'],[['25.01.2027, 11:00 (Abgesagt)']]);
if(!str_contains($cancelled,'<span class="dn-time-token">25.01.2027, 11:00</span> (Abgesagt)'))throw new RuntimeException('Cancelled question date split');
$span=V::table(['Von','Bis'],[['25.01.2027','29.01.2027']]);
if(substr_count($span,'dn-date-only')!==2)throw new RuntimeException('Absence endpoints not classified');
file_put_contents('/tmp/sm-temporal-cells.html',V::panel('Zeitangaben','<div class="temporal-fixture">'.$span.$cancelled.'</div>'));
