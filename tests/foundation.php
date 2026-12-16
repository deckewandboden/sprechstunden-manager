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
require dirname(__DIR__) . '/app/Migrator.php';
SprechstundenManager\Migrator::apply($db);
SprechstundenManager\Migrator::apply($db);
if ((int)$db->query('SELECT COUNT(*) FROM schema_migrations')->fetchColumn() !== 6) {
    throw new RuntimeException('Unexpected migration count');
}
foreach (['organizations','users','roles','user_roles','audit_events','organization_modules','organization_settings','consultation_types','consultation_slots','contacts','bookings','questions','booking_cancellations'] as $table) {
    $db->query('SELECT * FROM ' . $table . ' LIMIT 0');
}
echo "Foundation schema smoke test PASS\n";
