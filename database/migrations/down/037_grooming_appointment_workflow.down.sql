-- Manual rollback companion for Migration 037 (MySQL 8.4 compatible)
-- Removes only columns, FKs, and indexes added by Migration 037; preserves all appointments and historical data.

SET @fk_cancel_emp_037 = (
    SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS
    WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'appointment' AND CONSTRAINT_NAME = 'fk_appt_cancelled_by_emp'
);
SET @sql_drop_fk1_037 = IF(@fk_cancel_emp_037 > 0, 'ALTER TABLE appointment DROP FOREIGN KEY fk_appt_cancelled_by_emp', 'DO 0');
PREPARE s_drop_fk1_037 FROM @sql_drop_fk1_037; EXECUTE s_drop_fk1_037; DEALLOCATE PREPARE s_drop_fk1_037;

SET @fk_cancel_user_037 = (
    SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS
    WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'appointment' AND CONSTRAINT_NAME = 'fk_appt_cancelled_by_user'
);
SET @sql_drop_fk2_037 = IF(@fk_cancel_user_037 > 0, 'ALTER TABLE appointment DROP FOREIGN KEY fk_appt_cancelled_by_user', 'DO 0');
PREPARE s_drop_fk2_037 FROM @sql_drop_fk2_037; EXECUTE s_drop_fk2_037; DEALLOCATE PREPARE s_drop_fk2_037;

SET @fk_comp_emp_037 = (
    SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS
    WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'appointment' AND CONSTRAINT_NAME = 'fk_appt_completed_by_emp'
);
SET @sql_drop_fk3_037 = IF(@fk_comp_emp_037 > 0, 'ALTER TABLE appointment DROP FOREIGN KEY fk_appt_completed_by_emp', 'DO 0');
PREPARE s_drop_fk3_037 FROM @sql_drop_fk3_037; EXECUTE s_drop_fk3_037; DEALLOCATE PREPARE s_drop_fk3_037;

SET @fk_start_emp_037 = (
    SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS
    WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'appointment' AND CONSTRAINT_NAME = 'fk_appt_started_by_emp'
);
SET @sql_drop_fk4_037 = IF(@fk_start_emp_037 > 0, 'ALTER TABLE appointment DROP FOREIGN KEY fk_appt_started_by_emp', 'DO 0');
PREPARE s_drop_fk4_037 FROM @sql_drop_fk4_037; EXECUTE s_drop_fk4_037; DEALLOCATE PREPARE s_drop_fk4_037;

SET @idx1_037 = (
    SELECT COUNT(*) FROM information_schema.STATISTICS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'appointment' AND INDEX_NAME = 'idx_appt_unit_completed'
);
SET @sql_drop_idx1_037 = IF(@idx1_037 > 0, 'ALTER TABLE appointment DROP INDEX idx_appt_unit_completed', 'DO 0');
PREPARE s_drop_idx1_037 FROM @sql_drop_idx1_037; EXECUTE s_drop_idx1_037; DEALLOCATE PREPARE s_drop_idx1_037;

SET @idx2_037 = (
    SELECT COUNT(*) FROM information_schema.STATISTICS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'appointment' AND INDEX_NAME = 'idx_appt_unit_status_date'
);
SET @sql_drop_idx2_037 = IF(@idx2_037 > 0, 'ALTER TABLE appointment DROP INDEX idx_appt_unit_status_date', 'DO 0');
PREPARE s_drop_idx2_037 FROM @sql_drop_idx2_037; EXECUTE s_drop_idx2_037; DEALLOCATE PREPARE s_drop_idx2_037;

SET @col_d1 = (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'appointment' AND COLUMN_NAME = 'cancelled_at');
SET @sql_d1 = IF(@col_d1 > 0, 'ALTER TABLE appointment DROP COLUMN cancelled_at', 'DO 0');
PREPARE s_d1 FROM @sql_d1; EXECUTE s_d1; DEALLOCATE PREPARE s_d1;

SET @col_d2 = (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'appointment' AND COLUMN_NAME = 'cancelled_by_employee_id');
SET @sql_d2 = IF(@col_d2 > 0, 'ALTER TABLE appointment DROP COLUMN cancelled_by_employee_id', 'DO 0');
PREPARE s_d2 FROM @sql_d2; EXECUTE s_d2; DEALLOCATE PREPARE s_d2;

SET @col_d3 = (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'appointment' AND COLUMN_NAME = 'cancelled_by_user_id');
SET @sql_d3 = IF(@col_d3 > 0, 'ALTER TABLE appointment DROP COLUMN cancelled_by_user_id', 'DO 0');
PREPARE s_d3 FROM @sql_d3; EXECUTE s_d3; DEALLOCATE PREPARE s_d3;

SET @col_d4 = (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'appointment' AND COLUMN_NAME = 'cancellation_reason');
SET @sql_d4 = IF(@col_d4 > 0, 'ALTER TABLE appointment DROP COLUMN cancellation_reason', 'DO 0');
PREPARE s_d4 FROM @sql_d4; EXECUTE s_d4; DEALLOCATE PREPARE s_d4;

SET @col_d5 = (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'appointment' AND COLUMN_NAME = 'completed_by_employee_id');
SET @sql_d5 = IF(@col_d5 > 0, 'ALTER TABLE appointment DROP COLUMN completed_by_employee_id', 'DO 0');
PREPARE s_d5 FROM @sql_d5; EXECUTE s_d5; DEALLOCATE PREPARE s_d5;

SET @col_d6 = (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'appointment' AND COLUMN_NAME = 'completed_at');
SET @sql_d6 = IF(@col_d6 > 0, 'ALTER TABLE appointment DROP COLUMN completed_at', 'DO 0');
PREPARE s_d6 FROM @sql_d6; EXECUTE s_d6; DEALLOCATE PREPARE s_d6;

SET @col_d7 = (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'appointment' AND COLUMN_NAME = 'started_by_employee_id');
SET @sql_d7 = IF(@col_d7 > 0, 'ALTER TABLE appointment DROP COLUMN started_by_employee_id', 'DO 0');
PREPARE s_d7 FROM @sql_d7; EXECUTE s_d7; DEALLOCATE PREPARE s_d7;

SET @col_d8 = (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'appointment' AND COLUMN_NAME = 'started_at');
SET @sql_d8 = IF(@col_d8 > 0, 'ALTER TABLE appointment DROP COLUMN started_at', 'DO 0');
PREPARE s_d8 FROM @sql_d8; EXECUTE s_d8; DEALLOCATE PREPARE s_d8;

SET @col_d9 = (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'appointment' AND COLUMN_NAME = 'confirmed_at');
SET @sql_d9 = IF(@col_d9 > 0, 'ALTER TABLE appointment DROP COLUMN confirmed_at', 'DO 0');
PREPARE s_d9 FROM @sql_d9; EXECUTE s_d9; DEALLOCATE PREPARE s_d9;

SET @col_d10 = (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'business_settings' AND COLUMN_NAME = 'timezone');
SET @sql_d10 = IF(@col_d10 > 0, 'ALTER TABLE business_settings DROP COLUMN timezone', 'DO 0');
PREPARE s_d10 FROM @sql_d10; EXECUTE s_d10; DEALLOCATE PREPARE s_d10;
