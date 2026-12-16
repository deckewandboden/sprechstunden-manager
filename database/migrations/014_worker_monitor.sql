CREATE TABLE IF NOT EXISTS worker_runs (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
 organization_id BIGINT UNSIGNED NOT NULL,
 actor_id BIGINT UNSIGNED NULL,
 source VARCHAR(12) NOT NULL,
 status VARCHAR(16) NOT NULL DEFAULT 'running',
 started_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 finished_at DATETIME NULL,
 prepared_count INT UNSIGNED NOT NULL DEFAULT 0,
 error_code VARCHAR(32) NULL,
 FOREIGN KEY(organization_id) REFERENCES organizations(id),
 FOREIGN KEY(actor_id) REFERENCES users(id),
 INDEX ix_worker_run(organization_id,source,id),
 CHECK(source IN ('cron','manual')),
 CHECK(status IN ('running','completed','disabled','failed'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
