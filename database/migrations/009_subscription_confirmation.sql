CREATE TABLE IF NOT EXISTS subscription_tokens (
 subscription_id BIGINT UNSIGNED PRIMARY KEY,
 purpose VARCHAR(16) NOT NULL,
 token_hash CHAR(64) NOT NULL UNIQUE,
 expires_at DATETIME NOT NULL,
 FOREIGN KEY (subscription_id) REFERENCES reminder_subscriptions(id),
 CHECK (purpose IN ('confirm','revoke'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
