-- Down migration for 062_vetclinic_checkin_noshow_gate.sql

SET @fk_no_show_emp_062 = (
    SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS
    WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'appointment' AND CONSTRAINT_NAME = 'fk_appt_no_show_by_emp'
);
SET @sql_d1 = IF(@fk_no_show_emp_062 > 0, 'ALTER TABLE appointment DROP FOREIGN KEY fk_appt_no_show_by_emp', 'DO 0');
PREPARE sd1 FROM @sql_d1; EXECUTE sd1; DEALLOCATE PREPARE sd1;

SET @fk_chk_emp_062 = (
    SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS
    WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'appointment' AND CONSTRAINT_NAME = 'fk_appt_checked_in_by_emp'
);
SET @sql_d2 = IF(@fk_chk_emp_062 > 0, 'ALTER TABLE appointment DROP FOREIGN KEY fk_appt_checked_in_by_emp', 'DO 0');
PREPARE sd2 FROM @sql_d2; EXECUTE sd2; DEALLOCATE PREPARE sd2;

SET @fk_chk_usr_062 = (
    SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS
    WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'appointment' AND CONSTRAINT_NAME = 'fk_appt_checked_in_by_user'
);
SET @sql_d3 = IF(@fk_chk_usr_062 > 0, 'ALTER TABLE appointment DROP FOREIGN KEY fk_appt_checked_in_by_user', 'DO 0');
PREPARE sd3 FROM @sql_d3; EXECUTE sd3; DEALLOCATE PREPARE sd3;

ALTER TABLE appointment
    DROP COLUMN IF EXISTS no_show_reason,
    DROP COLUMN IF EXISTS no_show_by_employee_id,
    DROP COLUMN IF EXISTS no_show_at,
    DROP COLUMN IF EXISTS checked_in_by_employee_id,
    DROP COLUMN IF EXISTS checked_in_by_user_id,
    DROP COLUMN IF EXISTS checked_in_at;
