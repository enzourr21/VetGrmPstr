-- Migration 056: Configurable Minimum Appointment Start-Time Gap
-- Forward-only, idempotent MySQL 8.4 migration.
-- Reversible companion: database/migrations/down/056_appointment_start_gap_setting.down.sql
--
-- Adds `business_settings.min_appointment_start_gap_minutes` (INT UNSIGNED NOT NULL DEFAULT 15)
-- so Business Managers (Veterinary Clinic & Grooming Services) can configure the minimum
-- required separation between two appointments' starting times (e.g., 15 min -> 30 min).

SET time_zone = '+00:00';

SET @col_056 = (
    SELECT COUNT(*)
    FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'business_settings'
      AND COLUMN_NAME = 'min_appointment_start_gap_minutes'
);
SET @sql_056 = IF(
    @col_056 = 0,
    'ALTER TABLE business_settings ADD COLUMN min_appointment_start_gap_minutes INT UNSIGNED NOT NULL DEFAULT 15 AFTER max_appointment_overlap_minutes',
    'DO 0'
);
PREPARE s_056 FROM @sql_056; EXECUTE s_056; DEALLOCATE PREPARE s_056;
