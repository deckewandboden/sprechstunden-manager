CREATE TABLE IF NOT EXISTS privacy_policies (
 organization_id BIGINT UNSIGNED PRIMARY KEY,
 rules_json TEXT NOT NULL,
 automatic TINYINT(1) NOT NULL DEFAULT 0,
 revision BIGINT UNSIGNED NOT NULL DEFAULT 1,
 FOREIGN KEY(organization_id) REFERENCES organizations(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE IF NOT EXISTS privacy_holds (
 organization_id BIGINT UNSIGNED NOT NULL,
 entity_kind ENUM('contact','attendance') NOT NULL,
 entity_id BIGINT UNSIGNED NOT NULL,
 reason VARCHAR(190) NOT NULL,
 created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 PRIMARY KEY(organization_id,entity_kind,entity_id),
 FOREIGN KEY(organization_id) REFERENCES organizations(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE IF NOT EXISTS privacy_history_contacts (
 organization_id BIGINT UNSIGNED PRIMARY KEY,
 contact_id BIGINT UNSIGNED NOT NULL UNIQUE,
 FOREIGN KEY(organization_id) REFERENCES organizations(id),
 FOREIGN KEY(contact_id) REFERENCES contacts(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE IF NOT EXISTS privacy_attendance_locked (
 organization_id BIGINT UNSIGNED NOT NULL,
 occurrence_id BIGINT UNSIGNED NOT NULL,
 fully_redacted TINYINT(1) NOT NULL DEFAULT 0,
 PRIMARY KEY(organization_id,occurrence_id),
 FOREIGN KEY(organization_id) REFERENCES organizations(id),
 FOREIGN KEY(occurrence_id) REFERENCES open_session_occurrences(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE IF NOT EXISTS privacy_runs (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
 organization_id BIGINT UNSIGNED NOT NULL,
 actor_id BIGINT UNSIGNED NULL,
 created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 contact_count INT UNSIGNED NOT NULL,
 attendance_count INT UNSIGNED NOT NULL,
 message_count INT UNSIGNED NOT NULL,
 pending_count INT UNSIGNED NOT NULL,
 FOREIGN KEY(organization_id) REFERENCES organizations(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
