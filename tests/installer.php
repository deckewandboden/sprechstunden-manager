<?php
declare(strict_types=1);
require dirname(__DIR__) . '/app/bootstrap.php';
require dirname(__DIR__) . '/app/Installer.php';
use SprechstundenManager\Installer;
function check(bool $condition, string $message): void {
    if (!$condition) throw new RuntimeException($message);
}
$db = SprechstundenManager\database([
    'dsn' => getenv('TEST_DSN'),
    'username' => getenv('TEST_DB_USER'),
    'password' => getenv('TEST_DB_PASSWORD'),
]);
check($db->query('SELECT DATABASE()')->fetchColumn() === 'sm_test', 'Unexpected test database');
check((int)$db->query('SELECT COUNT(*) FROM organizations')->fetchColumn() === 0, 'Test database not empty');
try {
    Installer::initialize($db,'Test organization','invalid','short');
    throw new LogicException('Invalid input accepted');
} catch (InvalidArgumentException $expected) {}
$password = 'CI-only-password-123!';
Installer::initialize($db,'Test organization','admin@example.invalid',$password);
$user = $db->query('SELECT * FROM users')->fetch();
check($user !== false && password_verify($password,$user['password_hash']), 'Password hash verification failed');
check($user['email'] === 'admin@example.invalid', 'Unexpected email');
check((int)$db->query("SELECT COUNT(*) FROM user_roles ur JOIN roles r ON r.id=ur.role_id WHERE r.code='administrator'")->fetchColumn() === 1, 'Missing administrator role');
check((int)$db->query("SELECT COUNT(*) FROM audit_events WHERE event_code='installation.created'")->fetchColumn() === 1, 'Missing audit event');
$blocked = false;
try {
    Installer::initialize($db,'Second organization','second@example.invalid',$password);
} catch (RuntimeException $expected) {
    $blocked = $expected->getMessage() === 'Installation already initialized';
}
check($blocked, 'Repeated installation not blocked');
check((int)$db->query('SELECT COUNT(*) FROM organizations')->fetchColumn() === 1, 'Duplicate organization');
check((int)$db->query('SELECT COUNT(*) FROM users')->fetchColumn() === 1, 'Duplicate user');
echo "Installer smoke test PASS\n";
