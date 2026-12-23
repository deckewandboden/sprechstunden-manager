CREATE TABLE IF NOT EXISTS message_outbox (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
 organization_id BIGINT UNSIGNED NOT NULL,
 kind VARCHAR(32) NOT NULL,
 entity_id BIGINT UNSIGNED NOT NULL,
 dedupe CHAR(64) NOT NULL,
 recipient VARCHAR(254) NOT NULL,
 subject VARCHAR(250) NOT NULL,
 sealed_body MEDIUMBLOB NULL,
 guard_hash CHAR(64) NOT NULL,
 occurrence_id BIGINT UNSIGNED NULL,
 occurrence_start DATETIME NULL,
 state VARCHAR(20) NOT NULL DEFAULT 'queued',
 error_code VARCHAR(40) NULL,
 created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 FOREIGN KEY(organization_id) REFERENCES organizations(id),
 UNIQUE KEY uq_message_dedupe(organization_id,dedupe),
 INDEX ix_message_queue(organization_id,state,id),
 CHECK(state IN ('queued','sending','sent','failed','unknown','superseded'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE IF NOT EXISTS subscription_mail_tokens (
 subscription_id BIGINT UNSIGNED PRIMARY KEY,
 sealed_token BLOB NOT NULL,
 FOREIGN KEY(subscription_id) REFERENCES reminder_subscriptions(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
