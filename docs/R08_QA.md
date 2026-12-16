# R08.04 QA

CI checks PHP syntax including CLI, core schema reapplication, invalid installer input, initial administrator, password hash, role, audit event and repeated installation rejection. Tests run only on the isolated CI database sm_test. Concurrent requests, rollback fault injection, migrations with version tracking, browser installer, private configuration, full regression and hosting acceptance remain open. No production release.
