CREATE TABLE IF NOT EXISTS calendar_periods (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
 organization_id BIGINT UNSIGNED NOT NULL,
 starts_at DATETIME NOT NULL,
 ends_at DATETIME NOT NULL,
 kind VARCHAR(20) NOT NULL,
 label VARCHAR(190) NOT NULL,
 region VARCHAR(190) NOT NULL DEFAULT '',
 closed BOOLEAN NOT NULL DEFAULT FALSE,
 INDEX ix_periods (organization_id,starts_at,ends_at),
 FOREIGN KEY (organization_id) REFERENCES organizations(id),
 CHECK (ends_at > starts_at),
 CHECK (kind IN ('school','special','company')),
 CHECK (closed IN (0,1) AND (kind <> 'school' OR closed=0))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
