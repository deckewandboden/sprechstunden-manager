CREATE TABLE IF NOT EXISTS open_session_attendance_state (
 occurrence_id BIGINT UNSIGNED PRIMARY KEY,
 revision BIGINT UNSIGNED NOT NULL DEFAULT 0,
 attempts INT UNSIGNED NOT NULL DEFAULT 0,
 state ENUM('retry','imported','deleted') NOT NULL,
 next_attempt_at DATETIME NULL,
 last_attempt_at DATETIME NOT NULL,
 error_code VARCHAR(32) NULL,
 INDEX ix_archive_due(state,next_attempt_at),
 FOREIGN KEY(occurrence_id) REFERENCES open_session_occurrences(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
