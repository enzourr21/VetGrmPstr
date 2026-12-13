-- Rollback Migration 055: Remove care_track and finalized_by_role from clinical_encounter

SET time_zone = '+00:00';

SET @col_055 = (
    SELECT COUNT(*)
    FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'clinical_encounter'
      AND COLUMN_NAME = 'finalized_by_role'
);
SET @sql_055 = IF(
    @col_055 > 0,
    'ALTER TABLE clinical_encounter DROP COLUMN finalized_by_role',
    'DO 0'
);
PREPARE s_055 FROM @sql_055; EXECUTE s_055; DEALLOCATE PREPARE s_055;

SET @col_055 = (
    SELECT COUNT(*)
    FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'clinical_encounter'
      AND COLUMN_NAME = 'care_track'
);
SET @sql_055 = IF(
    @col_055 > 0,
    'ALTER TABLE clinical_encounter DROP COLUMN care_track',
    'DO 0'
);
PREPARE s_055 FROM @sql_055; EXECUTE s_055; DEALLOCATE PREPARE s_055;
