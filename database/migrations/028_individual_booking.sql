CREATE TABLE IF NOT EXISTS booking_requests (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
 organization_id BIGINT UNSIGNED NOT NULL,
 page_id BIGINT UNSIGNED NOT NULL,
 type_id BIGINT UNSIGNED NOT NULL,
 slot_id BIGINT UNSIGNED NOT NULL,
 starts_at DATETIME NOT NULL,
 email VARCHAR(254) NOT NULL,
 display_name VARCHAR(190) NOT NULL,
 privacy_url VARCHAR(2000) NOT NULL,
 verify_hash CHAR(64) NOT NULL UNIQUE,
 verify_until DATETIME NOT NULL,
 created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 FOREIGN KEY(organization_id) REFERENCES organizations(id),
 FOREIGN KEY(slot_id) REFERENCES consultation_slots(id) ON DELETE CASCADE,
 INDEX ix_booking_hold(organization_id,slot_id,verify_until)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE IF NOT EXISTS booking_access (
 booking_id BIGINT UNSIGNED PRIMARY KEY,
 organization_id BIGINT UNSIGNED NOT NULL,
 page_id BIGINT UNSIGNED NOT NULL,
 email VARCHAR(254) NOT NULL,
 token_hash CHAR(64) NULL UNIQUE,
 privacy_url VARCHAR(2000) NOT NULL,
 created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 FOREIGN KEY(booking_id) REFERENCES bookings(id),
 FOREIGN KEY(organization_id) REFERENCES organizations(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE IF NOT EXISTS booking_self_changes (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
 booking_id BIGINT UNSIGNED NOT NULL,
 organization_id BIGINT UNSIGNED NOT NULL,
 old_slot_id BIGINT UNSIGNED NOT NULL,
 new_slot_id BIGINT UNSIGNED NOT NULL,
 old_starts_at DATETIME NOT NULL,
 new_starts_at DATETIME NOT NULL,
 revision_offset INT UNSIGNED NOT NULL,
 kind ENUM('rescheduled','cancelled') NOT NULL,
 created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 FOREIGN KEY(booking_id) REFERENCES bookings(id),
 FOREIGN KEY(organization_id) REFERENCES organizations(id),
 INDEX ix_booking_self_history(booking_id,id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
