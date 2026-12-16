CREATE TABLE IF NOT EXISTS slot_revisions (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
 slot_id BIGINT UNSIGNED NOT NULL,
 organization_id BIGINT UNSIGNED NOT NULL,
 actor_id BIGINT UNSIGNED NOT NULL,
 old_advisor_id BIGINT UNSIGNED NOT NULL,
 new_advisor_id BIGINT UNSIGNED NOT NULL,
 old_starts_at DATETIME NOT NULL,
 old_ends_at DATETIME NOT NULL,
 new_starts_at DATETIME NOT NULL,
 new_ends_at DATETIME NOT NULL,
 change_kind VARCHAR(20) NOT NULL,
 created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 FOREIGN KEY (slot_id) REFERENCES consultation_slots(id),
 FOREIGN KEY (organization_id) REFERENCES organizations(id),
 FOREIGN KEY (actor_id) REFERENCES users(id),
 FOREIGN KEY (old_advisor_id) REFERENCES users(id),
 FOREIGN KEY (new_advisor_id) REFERENCES users(id),
 CHECK (change_kind IN ('rescheduled','transferred','cancelled')),
 INDEX ix_slot_history(slot_id,id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE IF NOT EXISTS booking_calendar_identity (
 booking_id BIGINT UNSIGNED PRIMARY KEY,
 uid CHAR(64) NOT NULL UNIQUE,
 FOREIGN KEY (booking_id) REFERENCES bookings(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE IF NOT EXISTS delivery_attempts (
 job_id BIGINT UNSIGNED PRIMARY KEY,
 attempts SMALLINT UNSIGNED NOT NULL DEFAULT 0,
 result VARCHAR(20) NOT NULL,
 next_attempt_at DATETIME NULL,
 error_code VARCHAR(40) NULL,
 rendered_bytes INT UNSIGNED NULL,
 updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 FOREIGN KEY (job_id) REFERENCES delivery_jobs(id),
 CHECK (result IN ('prepared','retry','failed'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
