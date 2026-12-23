ALTER TABLE delivery_jobs ADD COLUMN IF NOT EXISTS generation INT UNSIGNED NOT NULL DEFAULT 1;
CREATE TABLE IF NOT EXISTS delivery_transmissions (
 job_id BIGINT UNSIGNED NOT NULL,
 generation INT UNSIGNED NOT NULL,
 state VARCHAR(20) NOT NULL,
 attempts SMALLINT UNSIGNED NOT NULL DEFAULT 1,
 next_attempt_at DATETIME NULL,
 updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 error_code VARCHAR(40) NULL,
 PRIMARY KEY(job_id,generation),
 FOREIGN KEY(job_id) REFERENCES delivery_jobs(id),
 CHECK(state IN ('sending','sent','retry','failed','unknown','superseded'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE IF NOT EXISTS open_session_graph_events (
 occurrence_id BIGINT UNSIGNED PRIMARY KEY,
 organization_id BIGINT UNSIGNED NOT NULL,
 advisor_id BIGINT UNSIGNED NOT NULL,
 mapping_key CHAR(64) NOT NULL,
 transaction_id CHAR(36) NOT NULL,
 event_id VARCHAR(1024) NULL,
 join_url VARCHAR(2048) NULL,
 payload_hash CHAR(64) NULL,
 state VARCHAR(20) NOT NULL,
 attempts SMALLINT UNSIGNED NOT NULL DEFAULT 0,
 next_attempt_at DATETIME NULL,
 updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 error_code VARCHAR(40) NULL,
 FOREIGN KEY(organization_id) REFERENCES organizations(id),
 CHECK(state IN ('creating','synced','updating','deleting','deleted','retry','unknown','failed')),
 INDEX ix_graph_events_org(organization_id,state)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
ALTER TABLE landing_page_versions MODIFY type_id BIGINT UNSIGNED NULL;
