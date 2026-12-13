-- Rollback for Migration 050: Attendance Check-Out Controls

SET @fk_ea_coby_050_down = (
    SELECT COUNT(*)
    FROM information_schema.TABLE_CONSTRAINTS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'employee_attendance'
      AND CONSTRAINT_NAME = 'fk_ea_checked_out_by'
      AND CONSTRAINT_TYPE = 'FOREIGN KEY'
);
SET @sql_fk_ea_coby_050_down = IF(
    @fk_ea_coby_050_down > 0,
    'ALTER TABLE employee_attendance DROP FOREIGN KEY fk_ea_checked_out_by',
    'DO 0'
);
PREPARE s_fk_ea_coby_050_down FROM @sql_fk_ea_coby_050_down;
EXECUTE s_fk_ea_coby_050_down;
DEALLOCATE PREPARE s_fk_ea_coby_050_down;

SET @idx_ea_open_050_down = (
    SELECT COUNT(*)
    FROM information_schema.STATISTICS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'employee_attendance'
      AND INDEX_NAME = 'idx_ea_open_shifts'
);
SET @sql_ea_open_050_down = IF(
    @idx_ea_open_050_down > 0,
    'ALTER TABLE employee_attendance DROP INDEX idx_ea_open_shifts',
    'DO 0'
);
PREPARE s_ea_open_050_down FROM @sql_ea_open_050_down;
EXECUTE s_ea_open_050_down;
DEALLOCATE PREPARE s_ea_open_050_down;

SET @col_ea_coreason_050_down = (
    SELECT COUNT(*)
    FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'employee_attendance'
      AND COLUMN_NAME = 'check_out_reason'
);
SET @sql_ea_coreason_050_down = IF(
    @col_ea_coreason_050_down > 0,
    'ALTER TABLE employee_attendance DROP COLUMN check_out_reason',
    'DO 0'
);
PREPARE s_ea_coreason_050_down FROM @sql_ea_coreason_050_down;
EXECUTE s_ea_coreason_050_down;
DEALLOCATE PREPARE s_ea_coreason_050_down;

SET @col_ea_coby_050_down = (
    SELECT COUNT(*)
    FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'employee_attendance'
      AND COLUMN_NAME = 'checked_out_by'
);
SET @sql_ea_coby_050_down = IF(
    @col_ea_coby_050_down > 0,
    'ALTER TABLE employee_attendance DROP COLUMN checked_out_by',
    'DO 0'
);
PREPARE s_ea_coby_050_down FROM @sql_ea_coby_050_down;
EXECUTE s_ea_coby_050_down;
DEALLOCATE PREPARE s_ea_coby_050_down;

SET @col_ea_cotype_050_down = (
    SELECT COUNT(*)
    FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'employee_attendance'
      AND COLUMN_NAME = 'check_out_type'
);
SET @sql_ea_cotype_050_down = IF(
    @col_ea_cotype_050_down > 0,
    'ALTER TABLE employee_attendance DROP COLUMN check_out_type',
    'DO 0'
);
PREPARE s_ea_cotype_050_down FROM @sql_ea_cotype_050_down;
EXECUTE s_ea_cotype_050_down;
DEALLOCATE PREPARE s_ea_cotype_050_down;

SET @col_ea_cot_050_down = (
    SELECT COUNT(*)
    FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'employee_attendance'
      AND COLUMN_NAME = 'check_out_time'
);
SET @sql_ea_cot_050_down = IF(
    @col_ea_cot_050_down > 0,
    'ALTER TABLE employee_attendance DROP COLUMN check_out_time',
    'DO 0'
);
PREPARE s_ea_cot_050_down FROM @sql_ea_cot_050_down;
EXECUTE s_ea_cot_050_down;
DEALLOCATE PREPARE s_ea_cot_050_down;
