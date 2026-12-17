CREATE TABLE IF NOT EXISTS portal_image_files (
 organization_id BIGINT UNSIGNED NOT NULL,
 owner_id BIGINT UNSIGNED NOT NULL,
 kind VARCHAR(24) NOT NULL,
 mime VARCHAR(32) NOT NULL,
 file_path VARCHAR(255) NOT NULL,
 byte_count INT UNSIGNED NOT NULL,
 sha256 CHAR(64) NOT NULL,
 updated_at DATETIME NOT NULL,
 PRIMARY KEY (organization_id,owner_id,kind),
 UNIQUE KEY image_file_path (file_path),
 FOREIGN KEY (organization_id) REFERENCES organizations(id),
 CHECK (kind IN ('organization_logo','internal_avatar','public_avatar')),
 CHECK (mime IN ('image/png','image/jpeg','image/webp'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
