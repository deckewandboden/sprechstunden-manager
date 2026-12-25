<?php
declare(strict_types=1);
// Render the actual reusable production component with the same deterministic
// rows that the original HTML component will receive in the browser test.
require dirname(__DIR__).'/app/PortalView.php';
require dirname(__DIR__).'/app/Security.php';
use SprechstundenManager\PortalView as V;
if(getenv('CI')!=='true'||getenv('SM_TEST_ISOLATED')!=='1')throw new RuntimeException('CI only');
$headers=['Thema','Dauer','Status','Aktionen'];
$rows=[
 ['KI im Unternehmen','30 Min.','Aktiv'],
 ['Automatisierung','45 Min.','Inaktiv'],
 ['Datenschutz und sicherer KI-Einsatz','60 Min.','Aktiv'],
];
$cases=[];
foreach(['records'=>$rows,'empty'=>[]] as $name=>$data){
 $rendered=[];
 foreach($data as $index=>$r)$rendered[]=[V::e($r[0]),V::e($r[1]),V::badge($r[2]),'<a class="button" href="?page=topics&amp;edit='.($index+1).'">Bearbeiten</a>'.V::form('topic_delete','','Löschen',['id'=>$index+1],true)];
 $cases[$name]=['headers'=>$headers,'data'=>$data,'html'=>V::panel('Beratungsthemen',V::table($headers,$rendered))];
}
file_put_contents('/tmp/sm-r0874-table-components.json',json_encode($cases,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE));
