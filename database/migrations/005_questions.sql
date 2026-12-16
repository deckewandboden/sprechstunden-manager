CREATE TABLE IF NOT EXISTS questions (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
 organization_id BIGINT UNSIGNED NOT NULL,
 contact_id BIGINT UNSIGNED NOT NULL,
 type_id BIGINT UNSIGNED NOT NULL,
 subject VARCHAR(190) NOT NULL,
 body TEXT NOT NULL,
 status VARCHAR(16) NOT NULL DEFAULT 'open',
 created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
 FOREIGN KEY (organization_id) REFERENCES organizations(id),
 FOREIGN KEY (contact_id) REFERENCES contacts(id),
 FOREIGN KEY (organization_id,type_id) REFERENCES consultation_types(organization_id,id),
 CHECK (status IN ('open','in_progress','closed'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
