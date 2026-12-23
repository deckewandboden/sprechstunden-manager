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
INSERT INTO open_session_attendance_state(occurrence_id,revision,attempts,state,next_attempt_at,last_attempt_at,error_code)
SELECT o.id,1,0,'deleted',NULL,MAX(a.created_at),NULL
FROM audit_events a JOIN open_session_occurrences o ON o.id=a.entity_id
LEFT JOIN open_session_reports r ON r.occurrence_id=o.id
WHERE a.event_code='open_session.attendance_deleted' AND a.entity_type='open_session_occurrence' AND r.occurrence_id IS NULL
GROUP BY o.id
ON DUPLICATE KEY UPDATE occurrence_id=VALUES(occurrence_id);
