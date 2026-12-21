CREATE TABLE IF NOT EXISTS landing_page_records (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
 type_id BIGINT UNSIGNED NOT NULL,
 published_type_id BIGINT UNSIGNED NULL,
 draft_json TEXT NOT NULL,
 published_json TEXT NULL,
 published_at DATETIME NULL,
 FOREIGN KEY(type_id) REFERENCES consultation_types(id),
 FOREIGN KEY(published_type_id) REFERENCES consultation_types(id),
 INDEX ix_lpr_type(type_id), INDEX ix_lpr_published(published_type_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 AUTO_INCREMENT=1000000000;
INSERT IGNORE INTO landing_page_records(id,type_id,published_type_id,draft_json,published_json,published_at)
SELECT type_id,type_id,IF(published_json IS NULL,NULL,type_id),draft_json,published_json,published_at FROM landing_pages;
CREATE TABLE IF NOT EXISTS landing_page_versions (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
 page_id BIGINT UNSIGNED NOT NULL,
 type_id BIGINT UNSIGNED NOT NULL,
 organization_id BIGINT UNSIGNED NOT NULL,
 actor_id BIGINT UNSIGNED NOT NULL,
 published_json TEXT NOT NULL,
 published_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 FOREIGN KEY(type_id) REFERENCES consultation_types(id),
 FOREIGN KEY(organization_id) REFERENCES organizations(id),
 FOREIGN KEY(actor_id) REFERENCES users(id),
 INDEX ix_lpv_page(page_id,id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
INSERT IGNORE INTO landing_page_versions(id,page_id,type_id,organization_id,actor_id,published_json,published_at)
SELECT id,type_id,type_id,organization_id,actor_id,published_json,published_at FROM landing_versions;
