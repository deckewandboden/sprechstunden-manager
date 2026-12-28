-- Add the occurrence revision idempotently in Migrator, preserving existing UIDs and all existing appointments.
SET @sm_occurrence_calendar_sequence_migration = 1;
