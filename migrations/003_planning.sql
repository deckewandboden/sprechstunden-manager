CREATE TABLE IF NOT EXISTS sm_org_worktime (
 weekday TINYINT UNSIGNED PRIMARY KEY,
 starts TIME NOT NULL,
 ends TIME NOT NULL,
 pause_start TIME NULL,
 pause_end TIME NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE IF NOT EXISTS sm_worktime_modes (
 user_id BIGINT UNSIGNED PRIMARY KEY,
 mode ENUM('organization','individual') NOT NULL,
 FOREIGN KEY(user_id) REFERENCES sm_users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
INSERT IGNORE INTO sm_worktime_modes(user_id,mode) SELECT DISTINCT user_id,'individual' FROM sm_worktime;
CREATE TABLE IF NOT EXISTS sm_calendar_periods (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
 region VARCHAR(8) NOT NULL DEFAULT '',
 kind ENUM('holiday','school','closure') NOT NULL,
 starts DATE NOT NULL,
 ends DATE NOT NULL,
 title VARCHAR(180) NOT NULL,
 source VARCHAR(512) NOT NULL DEFAULT '',
 KEY ix_period_range(starts,ends),
 UNIQUE KEY uq_period(region,kind,starts,ends,title)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE IF NOT EXISTS sm_series (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
 type_id BIGINT UNSIGNED NOT NULL,
 advisor_id BIGINT UNSIGNED NOT NULL,
 first_day DATE NOT NULL,
 last_day DATE NOT NULL,
 every_weeks TINYINT UNSIGNED NOT NULL,
 starts TIME NOT NULL,
 ends TIME NOT NULL,
 created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 FOREIGN KEY(type_id) REFERENCES sm_types(id) ON DELETE RESTRICT,
 FOREIGN KEY(advisor_id) REFERENCES sm_users(id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE IF NOT EXISTS sm_series_days (
 series_id BIGINT UNSIGNED NOT NULL,
 day DATE NOT NULL,
 session_id BIGINT UNSIGNED NULL UNIQUE,
 result ENUM('scheduled','blocked') NOT NULL,
 note VARCHAR(180) NOT NULL DEFAULT '',
 PRIMARY KEY(series_id,day),
 FOREIGN KEY(series_id) REFERENCES sm_series(id) ON DELETE CASCADE,
 FOREIGN KEY(session_id) REFERENCES sm_sessions(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
