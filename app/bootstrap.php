<?php
declare(strict_types=1);
namespace SprechstundenManager;
function requirements(): array {
    $missing = [];
    if (PHP_VERSION_ID < 80200) $missing[] = 'PHP 8.2+';
    foreach (['pdo_mysql','mbstring','openssl','session'] as $extension) {
        if (!extension_loaded($extension)) $missing[] = $extension;
    }
    return $missing;
}
function database(array $config): \PDO {
    $db = new \PDO($config['dsn'], $config['username'], $config['password'], [
        \PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION,
        \PDO::ATTR_EMULATE_PREPARES => false,
        \PDO::ATTR_DEFAULT_FETCH_MODE => \PDO::FETCH_ASSOC,
        \PDO::MYSQL_ATTR_LOCAL_INFILE => false,
    ]);
    $db->exec("SET time_zone = '+00:00'");
    return $db;
}
