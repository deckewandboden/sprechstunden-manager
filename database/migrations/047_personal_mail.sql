CREATE TABLE IF NOT EXISTS mail_provider_settings (
 organization_id BIGINT UNSIGNED NOT NULL,
 provider VARCHAR(16) NOT NULL,
 revision CHAR(32) NOT NULL,
 settings TEXT NOT NULL,
 PRIMARY KEY(organization_id,provider),
 FOREIGN KEY(organization_id) REFERENCES organizations(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE IF NOT EXISTS personal_mail_accounts (
 id CHAR(32) PRIMARY KEY,
 organization_id BIGINT UNSIGNED NOT NULL,
 user_id BIGINT UNSIGNED NOT NULL,
 provider VARCHAR(16) NOT NULL,
 label VARCHAR(100) NOT NULL,
 sender VARCHAR(254) NOT NULL,
 revision CHAR(32) NOT NULL,
 sealed TEXT NOT NULL,
 tested_at DATETIME NULL,
 is_default TINYINT UNSIGNED NOT NULL DEFAULT 0,
 last_error VARCHAR(64) NULL,
 INDEX ix_personal_mail(organization_id,user_id,is_default),
 FOREIGN KEY(organization_id) REFERENCES organizations(id) ON DELETE CASCADE,
 FOREIGN KEY(user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
