ALTER TABLE landing_page_records ADD COLUMN IF NOT EXISTS organization_id BIGINT UNSIGNED NULL;
UPDATE landing_page_records l JOIN consultation_types t ON t.id=l.type_id SET l.organization_id=t.organization_id WHERE l.organization_id IS NULL;
ALTER TABLE landing_page_records MODIFY organization_id BIGINT UNSIGNED NOT NULL, MODIFY type_id BIGINT UNSIGNED NULL;
CREATE INDEX IF NOT EXISTS ix_lpr_org_type ON landing_page_records(organization_id,type_id);
