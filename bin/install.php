<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require dirname(__DIR__) . '/app/bootstrap.php';
require dirname(__DIR__) . '/app/Installer.php';
try {
    if (SprechstundenManager\requirements() !== []) throw new RuntimeException('Runtime requirements missing');
    $config = json_decode(stream_get_contents(STDIN), true, 512, JSON_THROW_ON_ERROR);
    $db = SprechstundenManager\database($config['database']);
    SprechstundenManager\Installer::initialize($db,$config['organization'],$config['email'],$config['password']);
    fwrite(STDOUT,"Database initialization completed. Application remains disabled.\n");
} catch (Throwable $e) {
    fwrite(STDERR,"Installation failed. Verify configuration and database state.\n");
    exit(1);
}
