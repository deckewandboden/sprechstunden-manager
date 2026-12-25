ALTER TABLE consultation_topics ADD COLUMN IF NOT EXISTS duration_minutes SMALLINT UNSIGNED NULL CHECK (duration_minutes IS NULL OR duration_minutes BETWEEN 5 AND 480);
