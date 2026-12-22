ALTER TABLE open_session_occurrences ADD COLUMN IF NOT EXISTS individually_edited TINYINT(1) NOT NULL DEFAULT 0;
CREATE TABLE IF NOT EXISTS open_session_topics (
 plan_id BIGINT UNSIGNED NOT NULL,
 topic_id BIGINT UNSIGNED NOT NULL,
 PRIMARY KEY(plan_id,topic_id),
 FOREIGN KEY(plan_id) REFERENCES open_session_plans(id) ON DELETE CASCADE,
 FOREIGN KEY(topic_id) REFERENCES consultation_topics(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE IF NOT EXISTS open_session_reports (
 occurrence_id BIGINT UNSIGNED PRIMARY KEY,
 report_key CHAR(64) NOT NULL UNIQUE,
 received_at DATETIME NOT NULL,
 meeting_start DATETIME NOT NULL,
 meeting_end DATETIME NOT NULL,
 FOREIGN KEY(occurrence_id) REFERENCES open_session_occurrences(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE IF NOT EXISTS open_session_attendees (
 occurrence_id BIGINT UNSIGNED NOT NULL,
 record_key CHAR(64) NOT NULL,
 participant_key CHAR(64) NULL,
 display_name VARCHAR(190) NOT NULL,
 email VARCHAR(254) NULL,
 seconds_attended INT UNSIGNED NOT NULL,
 PRIMARY KEY(occurrence_id,record_key),
 INDEX ix_open_participant(participant_key,occurrence_id),
 FOREIGN KEY(occurrence_id) REFERENCES open_session_reports(occurrence_id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
