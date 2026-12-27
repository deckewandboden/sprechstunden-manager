-- Extend calendar period details without rewriting existing records.
-- The matching migration handler adds the optional notes column and extends the kind check safely.
SET @sm_calendar_period_details_migration = 1;
