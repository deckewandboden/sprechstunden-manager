<?php
declare(strict_types=1);
require dirname(__DIR__).'/app/Config.php';
use SprechstundenManager\Config;
$dir = sys_get_temp_dir().'/sm-'.bin2hex(random_bytes(16));
if (!mkdir($dir,0700)) throw new RuntimeException('Cannot create test directory');
$path = $dir.'/config.json';
try {
    $config = ['database'=>['dsn'=>'mysql:host=localhost;dbname=test','username'=>'test','password'=>'test-only']];
    Config::create($path,$config);
    if (Config::load($path) !== $config) throw new RuntimeException('Config roundtrip failed');
    $blocked = false;
    try { Config::create($path,$config); } catch (RuntimeException $e) { $blocked = true; }
    if (!$blocked) throw new RuntimeException('Overwrite accepted');
    echo "Config test PASS\n";
} finally {
    if (is_file($path)) unlink($path);
    rmdir($dir);
}
