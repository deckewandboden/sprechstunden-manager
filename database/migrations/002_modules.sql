CREATE TABLE IF NOT EXISTS organization_modules (
 organization_id BIGINT UNSIGNED NOT NULL,
 module_code VARCHAR(64) NOT NULL,
 enabled BOOLEAN NOT NULL DEFAULT FALSE,
 PRIMARY KEY (organization_id,module_code),
 FOREIGN KEY (organization_id) REFERENCES organizations(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE IF NOT EXISTS organization_settings (
 organization_id BIGINT UNSIGNED NOT NULL,
 setting_key VARCHAR(64) NOT NULL,
 setting_value TEXT NOT NULL,
 PRIMARY KEY (organization_id,setting_key),
 FOREIGN KEY (organization_id) REFERENCES organizations(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
