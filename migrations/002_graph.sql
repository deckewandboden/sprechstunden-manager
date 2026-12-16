CREATE TABLE IF NOT EXISTS sm_graph_config (
  id TINYINT UNSIGNED PRIMARY KEY,
  mode ENUM('off','read','write') NOT NULL DEFAULT 'off',
  tenant VARCHAR(64) NOT NULL DEFAULT '',
  client_id VARCHAR(64) NOT NULL DEFAULT '',
  secret_box TEXT NULL,
  redirect_uri VARCHAR(512) NOT NULL DEFAULT '',
  changed_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
INSERT IGNORE INTO sm_graph_config(id,mode) VALUES(1,'off');
CREATE TABLE IF NOT EXISTS sm_graph_accounts (
  user_id BIGINT UNSIGNED PRIMARY KEY,
  expected_upn VARCHAR(254) NOT NULL UNIQUE,
  subject_id VARCHAR(128) NULL UNIQUE,
  token_box MEDIUMTEXT NULL,
  scope VARCHAR(512) NOT NULL DEFAULT '',
  expires_at BIGINT UNSIGNED NOT NULL DEFAULT 0,
  revision BIGINT UNSIGNED NOT NULL DEFAULT 0,
  checked_at DATETIME NULL,
  FOREIGN KEY(user_id) REFERENCES sm_users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE IF NOT EXISTS sm_graph_jobs (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  booking_id BIGINT UNSIGNED NOT NULL,
  kind ENUM('create','cancel') NOT NULL,
  status ENUM('queued','running','done','failed','uncertain','abandoned') NOT NULL DEFAULT 'queued',
  txid CHAR(36) NOT NULL UNIQUE,
  event_id VARCHAR(1024) NULL,
  result_code VARCHAR(64) NOT NULL DEFAULT '',
  attempts INT UNSIGNED NOT NULL DEFAULT 0,
  started_at DATETIME NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  finished_at DATETIME NULL,
  UNIQUE KEY uq_graph_job(booking_id,kind),
  KEY ix_graph_job(status,id),
  FOREIGN KEY(booking_id) REFERENCES sm_bookings(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
