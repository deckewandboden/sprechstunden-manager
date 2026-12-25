CREATE TABLE IF NOT EXISTS consultation_type_defaults (
 type_id BIGINT UNSIGNED PRIMARY KEY,
 description TEXT NOT NULL,
 weekday TINYINT UNSIGNED NULL,
 start_time TIME NULL,
 end_time TIME NULL,
 advisor_id BIGINT UNSIGNED NULL,
 CONSTRAINT consultation_type_defaults_type FOREIGN KEY(type_id) REFERENCES consultation_types(id) ON DELETE CASCADE,
 CONSTRAINT consultation_type_defaults_advisor FOREIGN KEY(advisor_id) REFERENCES users(id) ON DELETE SET NULL,
 CHECK (weekday IS NULL OR weekday <= 6),
 CHECK ((start_time IS NULL AND end_time IS NULL) OR (start_time IS NOT NULL AND end_time IS NOT NULL AND start_time < end_time))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
