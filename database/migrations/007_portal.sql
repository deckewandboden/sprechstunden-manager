CREATE TABLE IF NOT EXISTS user_security (
 user_id BIGINT UNSIGNED PRIMARY KEY,
 session_version INT UNSIGNED NOT NULL DEFAULT 1,
 FOREIGN KEY (user_id) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE IF NOT EXISTS login_limits (
 bucket CHAR(64) PRIMARY KEY,
 window_start BIGINT UNSIGNED NOT NULL,
 attempts INT UNSIGNED NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE IF NOT EXISTS advisor_profiles (
 user_id BIGINT UNSIGNED PRIMARY KEY,
 public_name VARCHAR(190) NOT NULL,
 public_email VARCHAR(254) NOT NULL DEFAULT '',
 public_phone VARCHAR(80) NOT NULL DEFAULT '',
 bio TEXT NOT NULL,
 published BOOLEAN NOT NULL DEFAULT FALSE,
 FOREIGN KEY (user_id) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE IF NOT EXISTS working_hours (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
 organization_id BIGINT UNSIGNED NOT NULL,
 advisor_id BIGINT UNSIGNED NOT NULL,
 weekday TINYINT UNSIGNED NOT NULL,
 start_time TIME NOT NULL,
 end_time TIME NOT NULL,
 UNIQUE KEY uq_hours(advisor_id,weekday,start_time,end_time),
 FOREIGN KEY (organization_id) REFERENCES organizations(id),
 FOREIGN KEY (advisor_id) REFERENCES users(id),
 CHECK (weekday BETWEEN 1 AND 7),
 CHECK (end_time > start_time)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE IF NOT EXISTS calendar_blocks (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
 organization_id BIGINT UNSIGNED NOT NULL,
 advisor_id BIGINT UNSIGNED NULL,
 starts_at DATETIME NOT NULL,
 ends_at DATETIME NOT NULL,
 kind VARCHAR(20) NOT NULL,
 label VARCHAR(190) NOT NULL,
 INDEX ix_blocks (organization_id,advisor_id,starts_at,ends_at),
 FOREIGN KEY (organization_id) REFERENCES organizations(id),
 FOREIGN KEY (advisor_id) REFERENCES users(id),
 CHECK (ends_at > starts_at),
 CHECK (kind IN ('absence','holiday','break','external'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE IF NOT EXISTS consultation_topics (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
 organization_id BIGINT UNSIGNED NOT NULL,
 name VARCHAR(190) NOT NULL,
 active BOOLEAN NOT NULL DEFAULT TRUE,
 FOREIGN KEY (organization_id) REFERENCES organizations(id),
 UNIQUE KEY uq_topic (organization_id,name)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE IF NOT EXISTS type_topics (
 type_id BIGINT UNSIGNED NOT NULL,
 topic_id BIGINT UNSIGNED NOT NULL,
 PRIMARY KEY (type_id,topic_id),
 FOREIGN KEY (type_id) REFERENCES consultation_types(id),
 FOREIGN KEY (topic_id) REFERENCES consultation_topics(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE IF NOT EXISTS landing_pages (
 type_id BIGINT UNSIGNED PRIMARY KEY,
 draft_json TEXT NOT NULL,
 published_json TEXT NULL,
 published_at DATETIME NULL,
 FOREIGN KEY (type_id) REFERENCES consultation_types(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE IF NOT EXISTS session_series (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
 organization_id BIGINT UNSIGNED NOT NULL,
 type_id BIGINT UNSIGNED NOT NULL,
 advisor_id BIGINT UNSIGNED NOT NULL,
 start_date DATE NOT NULL,
 end_date DATE NOT NULL,
 local_time TIME NOT NULL,
 interval_weeks SMALLINT UNSIGNED NOT NULL,
 FOREIGN KEY (organization_id) REFERENCES organizations(id),
 FOREIGN KEY (type_id) REFERENCES consultation_types(id),
 FOREIGN KEY (advisor_id) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE IF NOT EXISTS series_slots (
 series_id BIGINT UNSIGNED NOT NULL,
 slot_id BIGINT UNSIGNED NOT NULL UNIQUE,
 PRIMARY KEY (series_id,slot_id),
 FOREIGN KEY (series_id) REFERENCES session_series(id),
 FOREIGN KEY (slot_id) REFERENCES consultation_slots(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE IF NOT EXISTS question_assignments (
 question_id BIGINT UNSIGNED PRIMARY KEY,
 advisor_id BIGINT UNSIGNED NOT NULL,
 FOREIGN KEY (question_id) REFERENCES questions(id),
 FOREIGN KEY (advisor_id) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE IF NOT EXISTS reminder_subscriptions (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
 contact_id BIGINT UNSIGNED NOT NULL,
 type_id BIGINT UNSIGNED NOT NULL,
 status VARCHAR(16) NOT NULL DEFAULT 'pending',
 consent_at DATETIME NULL,
 token_hash CHAR(64) NOT NULL,
 UNIQUE KEY uq_subscription(contact_id,type_id),
 UNIQUE KEY uq_token(token_hash),
 FOREIGN KEY (contact_id) REFERENCES contacts(id),
 FOREIGN KEY (type_id) REFERENCES consultation_types(id),
 CHECK (status IN ('pending','active','paused','revoked'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE IF NOT EXISTS delivery_jobs (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
 organization_id BIGINT UNSIGNED NOT NULL,
 booking_id BIGINT UNSIGNED NOT NULL,
 kind VARCHAR(32) NOT NULL,
 due_at DATETIME NOT NULL,
 state VARCHAR(20) NOT NULL DEFAULT 'pending',
 processed_at DATETIME NULL,
 UNIQUE KEY uq_delivery (booking_id,kind),
 FOREIGN KEY (booking_id) REFERENCES bookings(id),
 FOREIGN KEY (organization_id) REFERENCES organizations(id),
 CHECK (state IN ('pending','test_processed','cancelled'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
