CREATE TABLE IF NOT EXISTS consultation_types (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
 organization_id BIGINT UNSIGNED NOT NULL,
 name VARCHAR(190) NOT NULL,
 duration_minutes SMALLINT UNSIGNED NOT NULL,
 active BOOLEAN NOT NULL DEFAULT TRUE,
 UNIQUE KEY uq_type_org (organization_id,id),
 FOREIGN KEY (organization_id) REFERENCES organizations(id),
 CHECK (duration_minutes BETWEEN 5 AND 480)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE IF NOT EXISTS consultation_slots (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
 organization_id BIGINT UNSIGNED NOT NULL,
 type_id BIGINT UNSIGNED NOT NULL,
 advisor_id BIGINT UNSIGNED NOT NULL,
 starts_at DATETIME NOT NULL,
 ends_at DATETIME NOT NULL,
 status VARCHAR(16) NOT NULL DEFAULT 'open',
 INDEX ix_advisor_time (advisor_id,starts_at,ends_at),
 FOREIGN KEY (organization_id,type_id) REFERENCES consultation_types(organization_id,id),
 FOREIGN KEY (advisor_id) REFERENCES users(id),
 CHECK (ends_at > starts_at),
 CHECK (status IN ('open','booked','cancelled'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
