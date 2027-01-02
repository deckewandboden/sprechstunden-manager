CREATE TABLE IF NOT EXISTS personal_meeting_rooms (
 organization_id BIGINT UNSIGNED NOT NULL,
 user_id BIGINT UNSIGNED NOT NULL,
 provider VARCHAR(24) NOT NULL,
 sealed_link TEXT NOT NULL,
 revision CHAR(32) NOT NULL,
 is_default TINYINT UNSIGNED NOT NULL DEFAULT 0,
 PRIMARY KEY (organization_id,user_id,provider),
 FOREIGN KEY (organization_id) REFERENCES organizations(id) ON DELETE CASCADE,
 FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE IF NOT EXISTS meeting_provider_policy (
 organization_id BIGINT UNSIGNED PRIMARY KEY,
 allowed_json TEXT NOT NULL,
 revision CHAR(32) NOT NULL,
 FOREIGN KEY (organization_id) REFERENCES organizations(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE IF NOT EXISTS personal_calendar_view (
 organization_id BIGINT UNSIGNED NOT NULL,
 user_id BIGINT UNSIGNED NOT NULL,
 include_outlook TINYINT UNSIGNED NOT NULL DEFAULT 0,
 PRIMARY KEY (organization_id,user_id),
 FOREIGN KEY (organization_id) REFERENCES organizations(id) ON DELETE CASCADE,
 FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
