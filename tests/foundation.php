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
if ((int)$db->query('SELECT COUNT(*) FROM schema_migrations')->fetchColumn() !== 43) {
    throw new RuntimeException('Unexpected migration count');
}
foreach (['organizations','users','roles','user_roles','audit_events','organization_modules','organization_settings','consultation_types','consultation_slots','contacts','bookings','questions','booking_cancellations','user_security','login_limits','advisor_profiles','working_hours','calendar_blocks','calendar_periods','consultation_topics','type_topics','landing_pages','session_series','series_slots','question_assignments','reminder_subscriptions','delivery_jobs','portal_images','portal_image_files','subscription_tokens','slot_revisions','booking_calendar_identity','delivery_attempts','landing_versions','landing_page_records','landing_page_versions','question_topics','question_occurrences','question_notes','question_answers','contact_archives','type_booking_policies','slot_buffers','user_mfa','user_recovery_codes','password_reset_tokens','worker_runs','theme_templates','organization_fonts','delivery_transmissions','open_session_graph_events','message_outbox','subscription_mail_tokens','booking_graph_events','group_registrations','booking_requests','booking_access','booking_self_changes','booking_details'] as $table) {
    $db->query('SELECT * FROM ' . $table . ' LIMIT 0');
}
$db->query('SELECT company FROM contacts LIMIT 0');
echo "Foundation schema smoke test PASS\n";
