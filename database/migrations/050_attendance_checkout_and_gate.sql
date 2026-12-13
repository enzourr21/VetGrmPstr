-- Migration 050: Attendance Check-Out Controls (MANUAL_EARLY & Lazy AUTO)
-- Forward-only, idempotent MySQL 8.4 migration.
-- Reversible companion: database/migrations/down/050_attendance_checkout_and_gate.down.sql
--
-- Adds check-out tracking columns to `employee_attendance`:
--   - `check_out_time`   : UTC DATETIME when the shift ended (NULL while shift is open)
--   - `check_out_type`   : 'MANUAL_EARLY' (Business Manager early check-out) or 'AUTO' (lazy closing_time + 30 min)
--   - `checked_out_by`   : acting Business Manager's `employee_id` (NULL for 'AUTO')
--   - `check_out_reason` : optional reason text for manual early check-out

-- 1. Add check_out_time
SET @col_ea_cot_050 = (
    SELECT COUNT(*)
    FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'employee_attendance'
      AND COLUMN_NAME = 'check_out_time'
);
SET @sql_ea_cot_050 = IF(
    @col_ea_cot_050 = 0,
    'ALTER TABLE employee_attendance ADD COLUMN check_out_time DATETIME NULL DEFAULT NULL AFTER checked_in_at',
    'DO 0'
);
PREPARE s_ea_cot_050 FROM @sql_ea_cot_050;
EXECUTE s_ea_cot_050;
DEALLOCATE PREPARE s_ea_cot_050;

-- 2. Add check_out_type
SET @col_ea_cotype_050 = (
    SELECT COUNT(*)
    FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'employee_attendance'
      AND COLUMN_NAME = 'check_out_type'
);
SET @sql_ea_cotype_050 = IF(
    @col_ea_cotype_050 = 0,
    "ALTER TABLE employee_attendance ADD COLUMN check_out_type ENUM('MANUAL_EARLY', 'AUTO') NULL DEFAULT NULL AFTER check_out_time",
    'DO 0'
);
PREPARE s_ea_cotype_050 FROM @sql_ea_cotype_050;
EXECUTE s_ea_cotype_050;
DEALLOCATE PREPARE s_ea_cotype_050;

-- 3. Add checked_out_by
SET @col_ea_coby_050 = (
    SELECT COUNT(*)
    FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'employee_attendance'
      AND COLUMN_NAME = 'checked_out_by'
);
SET @sql_ea_coby_050 = IF(
    @col_ea_coby_050 = 0,
    'ALTER TABLE employee_attendance ADD COLUMN checked_out_by INT UNSIGNED NULL DEFAULT NULL AFTER check_out_type',
    'DO 0'
);
PREPARE s_ea_coby_050 FROM @sql_ea_coby_050;
EXECUTE s_ea_coby_050;
DEALLOCATE PREPARE s_ea_coby_050;

-- 4. Add check_out_reason
SET @col_ea_coreason_050 = (
    SELECT COUNT(*)
    FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'employee_attendance'
      AND COLUMN_NAME = 'check_out_reason'
);
SET @sql_ea_coreason_050 = IF(
    @col_ea_coreason_050 = 0,
    'ALTER TABLE employee_attendance ADD COLUMN check_out_reason VARCHAR(255) NULL DEFAULT NULL AFTER checked_out_by',
    'DO 0'
);
PREPARE s_ea_coreason_050 FROM @sql_ea_coreason_050;
EXECUTE s_ea_coreason_050;
DEALLOCATE PREPARE s_ea_coreason_050;

-- 5. Add index for open-shift lazy reconciliation
SET @idx_ea_open_050 = (
    SELECT COUNT(*)
    FROM information_schema.STATISTICS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'employee_attendance'
      AND INDEX_NAME = 'idx_ea_open_shifts'
);
SET @sql_ea_open_050 = IF(
    @idx_ea_open_050 = 0,
    'ALTER TABLE employee_attendance ADD INDEX idx_ea_open_shifts (check_out_time, attendance_date, business_unit_id)',
    'DO 0'
);
PREPARE s_ea_open_050 FROM @sql_ea_open_050;
EXECUTE s_ea_open_050;
DEALLOCATE PREPARE s_ea_open_050;

-- 6. Add foreign key for checked_out_by -> employee(employee_id)
SET @fk_ea_coby_050 = (
    SELECT COUNT(*)
    FROM information_schema.TABLE_CONSTRAINTS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'employee_attendance'
      AND CONSTRAINT_NAME = 'fk_ea_checked_out_by'
      AND CONSTRAINT_TYPE = 'FOREIGN KEY'
);
SET @sql_fk_ea_coby_050 = IF(
    @fk_ea_coby_050 = 0,
    'ALTER TABLE employee_attendance ADD CONSTRAINT fk_ea_checked_out_by FOREIGN KEY (checked_out_by) REFERENCES employee (employee_id) ON DELETE RESTRICT',
    'DO 0'
);
PREPARE s_fk_ea_coby_050 FROM @sql_fk_ea_coby_050;
EXECUTE s_fk_ea_coby_050;
DEALLOCATE PREPARE s_fk_ea_coby_050;
