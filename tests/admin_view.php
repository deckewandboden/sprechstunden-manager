<?php
declare(strict_types=1);
require dirname(__DIR__).'/app/AdminView.php';
use SprechstundenManager\AdminView as V;
function ck(bool $ok):void{if(!$ok)throw new RuntimeException('View check failed');}
ck(V::e('<script>')==='&lt;script&gt;');
ck(str_contains(V::login('token'),'name="csrf" value="token"'));
ck(str_contains(V::login('token','<error>'),'&lt;error&gt;'));
ck(str_contains(V::table(['name'=>'Name'],[]),'Keine Einträge'));
ck(str_contains(V::table(['name'=>'Name'],[['name'=>'<img>']]),'&lt;img&gt;'));
ck(str_contains(V::page('Test','Content',['users'=>'Benutzer']),'?page=users'));
ck(str_contains(V::page('Test','Content'),'lang="de"'));
echo "Admin view checks PASS\n";
