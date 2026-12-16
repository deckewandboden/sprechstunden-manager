<?php
declare(strict_types=1);
require dirname(__DIR__) . '/app/bootstrap.php';
if (SprechstundenManager\requirements() !== []) {
    throw new RuntimeException('Missing runtime requirements');
}
$db = SprechstundenManager\database([
    'dsn' => getenv('TEST_DSN'),
    'username' => getenv('TEST_DB_USER'),
    'password' => getenv('TEST_DB_PASSWORD'),
]);
$sql = file_get_contents(dirname(__DIR__) . '/database/migrations/001_core.sql');
foreach (range(1,2) as $run) {
    foreach (explode(';', $sql) as $statement) {
        if (trim($statement) !== '') $db->exec($statement);
    }
}
foreach (['organizations','users','roles','user_roles','audit_events'] as $table) {
    $db->query('SELECT * FROM ' . $table . ' LIMIT 0');
}
echo "Foundation schema smoke test PASS\n";
