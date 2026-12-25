ALTER TABLE group_registrations ADD COLUMN IF NOT EXISTS active_email VARCHAR(254) GENERATED ALWAYS AS (CASE WHEN status IN ('pending','confirmed','waiting') THEN email ELSE NULL END) PERSISTENT;
ALTER TABLE group_registrations ADD UNIQUE INDEX IF NOT EXISTS uq_group_active_email(occurrence_id,active_email);
ALTER TABLE group_registrations ADD INDEX IF NOT EXISTS ix_group_email_history(occurrence_id,email);
ALTER TABLE group_registrations DROP INDEX IF EXISTS uq_group_email;
