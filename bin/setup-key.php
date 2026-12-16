<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli')exit(1);
$storage=__DIR__.'/../storage';
if(is_file($storage.'/config.json')||is_file($storage.'/config.pending.json')||is_file($storage.'/setup.key')){fwrite(STDERR,"Einrichtung oder Schlüssel existiert bereits.\n");exit(1);}
$key=bin2hex(random_bytes(32));
$f=fopen($storage.'/setup.key','x');if(!$f)exit(1);
chmod($storage.'/setup.key',0600);
fwrite($f,$key."\n");fclose($f);
echo "Installationsschlüssel (nur lokal speichern):\n$key\n";
