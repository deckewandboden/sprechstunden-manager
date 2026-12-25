CREATE TABLE IF NOT EXISTS absence_details (
 block_id BIGINT UNSIGNED PRIMARY KEY,
 reason VARCHAR(16) NOT NULL,
 replacement_id BIGINT UNSIGNED NULL,
 CONSTRAINT absence_details_block FOREIGN KEY(block_id) REFERENCES calendar_blocks(id) ON DELETE CASCADE,
 CONSTRAINT absence_details_replacement FOREIGN KEY(replacement_id) REFERENCES users(id) ON DELETE SET NULL,
 CHECK (reason IN ('vacation','sickness','other'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
