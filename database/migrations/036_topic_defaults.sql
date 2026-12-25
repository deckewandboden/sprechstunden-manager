CREATE TABLE IF NOT EXISTS topic_defaults (
 topic_id BIGINT UNSIGNED PRIMARY KEY,
 advisor_id BIGINT UNSIGNED NULL,
 reminder_minutes SMALLINT UNSIGNED NULL,
 CONSTRAINT topic_defaults_topic FOREIGN KEY(topic_id) REFERENCES consultation_topics(id) ON DELETE CASCADE,
 CONSTRAINT topic_defaults_advisor FOREIGN KEY(advisor_id) REFERENCES users(id) ON DELETE SET NULL,
 CHECK (reminder_minutes IS NULL OR reminder_minutes <= 10080)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
