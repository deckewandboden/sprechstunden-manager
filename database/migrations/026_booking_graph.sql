CREATE TABLE IF NOT EXISTS booking_graph_events (
 booking_id BIGINT UNSIGNED PRIMARY KEY,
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
 INDEX ix_booking_graph_org(organization_id,state)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
