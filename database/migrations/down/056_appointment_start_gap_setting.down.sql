-- Rollback Migration 056: Remove min_appointment_start_gap_minutes from business_settings

SET time_zone = '+00:00';

SET @col_056 = (
    SELECT COUNT(*)
    FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'business_settings'
      AND COLUMN_NAME = 'min_appointment_start_gap_minutes'
);
SET @sql_056 = IF(
    @col_056 > 0,
    'ALTER TABLE business_settings DROP COLUMN min_appointment_start_gap_minutes',
    'DO 0'
);
PREPARE s_056 FROM @sql_056; EXECUTE s_056; DEALLOCATE PREPARE s_056;
