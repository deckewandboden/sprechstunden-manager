CREATE TABLE IF NOT EXISTS booking_details (
 booking_id BIGINT UNSIGNED PRIMARY KEY,
 topic_id BIGINT UNSIGNED NULL,
 topic_name VARCHAR(190) NULL,
 reminder_minutes SMALLINT UNSIGNED NULL,
 advisor_reminder BOOLEAN NOT NULL DEFAULT TRUE,
 FOREIGN KEY(booking_id) REFERENCES bookings(id),
 FOREIGN KEY(topic_id) REFERENCES consultation_topics(id),
 CHECK (reminder_minutes IS NULL OR reminder_minutes <= 10080)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
