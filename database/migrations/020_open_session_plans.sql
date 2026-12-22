CREATE TABLE IF NOT EXISTS open_session_plans (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
 organization_id BIGINT UNSIGNED NOT NULL,
 type_id BIGINT UNSIGNED NOT NULL,
 page_id BIGINT UNSIGNED NOT NULL,
 advisor_id BIGINT UNSIGNED NOT NULL,
 status ENUM('draft','planned','cancelled') NOT NULL,
 legacy_kind ENUM('draft','published') NULL,
 config_json TEXT NOT NULL,
 FOREIGN KEY(organization_id) REFERENCES organizations(id),
 FOREIGN KEY(type_id) REFERENCES consultation_types(id),
 FOREIGN KEY(page_id) REFERENCES landing_page_records(id),
 FOREIGN KEY(advisor_id) REFERENCES users(id),
 UNIQUE KEY uq_open_legacy(page_id,legacy_kind),
 INDEX ix_open_org_advisor(organization_id,advisor_id,status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE IF NOT EXISTS open_session_occurrences (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
 plan_id BIGINT UNSIGNED NOT NULL,
 local_date DATE NOT NULL,
 starts_at DATETIME NOT NULL,
 ends_at DATETIME NOT NULL,
 cancelled TINYINT(1) NOT NULL DEFAULT 0,
 FOREIGN KEY(plan_id) REFERENCES open_session_plans(id) ON DELETE CASCADE,
 UNIQUE KEY uq_open_date(plan_id,local_date),
 INDEX ix_open_time(starts_at,ends_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
