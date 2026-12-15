-- Migration 062: Veterinary Clinic (Unit 2) Checked-In / No-Show Status Gate & Audit Columns
-- Idempotent, additive migration.
-- Reversible companion: database/migrations/down/062_vetclinic_checkin_noshow_gate.down.sql

-- 1. Ensure 'Checked-In' and 'No-Show' exist as first-class statuses in appointment_status
INSERT IGNORE INTO appointment_status (status_name, description, sort_order) VALUES
 ('Checked-In', 'Patient arrived and checked in at clinic', 3),
 ('No-Show', 'Customer did not attend', 8);

-- 2. checked_in_at (UTC DATETIME stamped when patient is checked in or walk-in arrives)
SET @col_appt_checked_in_at_062 = (
    SELECT COUNT(*)
    FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'appointment'
      AND COLUMN_NAME = 'checked_in_at'
);
SET @sql_appt_checked_in_at_062 = IF(
    @col_appt_checked_in_at_062 = 0,
    'ALTER TABLE appointment ADD COLUMN checked_in_at DATETIME NULL DEFAULT NULL AFTER confirmed_at',
    'DO 0'
);
PREPARE s_appt_checked_in_at_062 FROM @sql_appt_checked_in_at_062;
EXECUTE s_appt_checked_in_at_062;
DEALLOCATE PREPARE s_appt_checked_in_at_062;

-- 3. checked_in_by_user_id
SET @col_appt_checked_in_user_062 = (
    SELECT COUNT(*)
    FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'appointment'
      AND COLUMN_NAME = 'checked_in_by_user_id'
);
SET @sql_appt_checked_in_user_062 = IF(
    @col_appt_checked_in_user_062 = 0,
    'ALTER TABLE appointment ADD COLUMN checked_in_by_user_id INT UNSIGNED NULL DEFAULT NULL AFTER checked_in_at',
    'DO 0'
);
PREPARE s_appt_checked_in_user_062 FROM @sql_appt_checked_in_user_062;
EXECUTE s_appt_checked_in_user_062;
DEALLOCATE PREPARE s_appt_checked_in_user_062;

-- 4. checked_in_by_employee_id
SET @col_appt_checked_in_emp_062 = (
    SELECT COUNT(*)
    FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'appointment'
      AND COLUMN_NAME = 'checked_in_by_employee_id'
);
SET @sql_appt_checked_in_emp_062 = IF(
    @col_appt_checked_in_emp_062 = 0,
    'ALTER TABLE appointment ADD COLUMN checked_in_by_employee_id INT UNSIGNED NULL DEFAULT NULL AFTER checked_in_by_user_id',
    'DO 0'
);
PREPARE s_appt_checked_in_emp_062 FROM @sql_appt_checked_in_emp_062;
EXECUTE s_appt_checked_in_emp_062;
DEALLOCATE PREPARE s_appt_checked_in_emp_062;

-- 5. no_show_at (UTC DATETIME stamped when scheduled appointment is marked No-Show)
SET @col_appt_no_show_at_062 = (
    SELECT COUNT(*)
    FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'appointment'
      AND COLUMN_NAME = 'no_show_at'
);
SET @sql_appt_no_show_at_062 = IF(
    @col_appt_no_show_at_062 = 0,
    'ALTER TABLE appointment ADD COLUMN no_show_at DATETIME NULL DEFAULT NULL AFTER cancelled_at',
    'DO 0'
);
PREPARE s_appt_no_show_at_062 FROM @sql_appt_no_show_at_062;
EXECUTE s_appt_no_show_at_062;
DEALLOCATE PREPARE s_appt_no_show_at_062;

-- 6. no_show_by_employee_id
SET @col_appt_no_show_emp_062 = (
    SELECT COUNT(*)
    FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'appointment'
      AND COLUMN_NAME = 'no_show_by_employee_id'
);
SET @sql_appt_no_show_emp_062 = IF(
    @col_appt_no_show_emp_062 = 0,
    'ALTER TABLE appointment ADD COLUMN no_show_by_employee_id INT UNSIGNED NULL DEFAULT NULL AFTER no_show_at',
    'DO 0'
);
PREPARE s_appt_no_show_emp_062 FROM @sql_appt_no_show_emp_062;
EXECUTE s_appt_no_show_emp_062;
DEALLOCATE PREPARE s_appt_no_show_emp_062;

-- 7. no_show_reason
SET @col_appt_no_show_reason_062 = (
    SELECT COUNT(*)
    FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'appointment'
      AND COLUMN_NAME = 'no_show_reason'
);
SET @sql_appt_no_show_reason_062 = IF(
    @col_appt_no_show_reason_062 = 0,
    'ALTER TABLE appointment ADD COLUMN no_show_reason VARCHAR(255) NULL DEFAULT NULL AFTER no_show_by_employee_id',
    'DO 0'
);
PREPARE s_appt_no_show_reason_062 FROM @sql_appt_no_show_reason_062;
EXECUTE s_appt_no_show_reason_062;
DEALLOCATE PREPARE s_appt_no_show_reason_062;

-- 8. Foreign keys (idempotent)
SET @fk_appt_checked_in_user_062 = (
    SELECT COUNT(*)
    FROM information_schema.TABLE_CONSTRAINTS
    WHERE CONSTRAINT_SCHEMA = DATABASE()
      AND TABLE_NAME = 'appointment'
      AND CONSTRAINT_NAME = 'fk_appt_checked_in_by_user'
);
SET @sql_fk_appt_checked_in_user_062 = IF(
    @fk_appt_checked_in_user_062 = 0,
    'ALTER TABLE appointment ADD CONSTRAINT fk_appt_checked_in_by_user FOREIGN KEY (checked_in_by_user_id) REFERENCES user_account (user_account_id) ON DELETE SET NULL ON UPDATE RESTRICT',
    'DO 0'
);
PREPARE s_fk_appt_checked_in_user_062 FROM @sql_fk_appt_checked_in_user_062;
EXECUTE s_fk_appt_checked_in_user_062;
DEALLOCATE PREPARE s_fk_appt_checked_in_user_062;

SET @fk_appt_checked_in_emp_062 = (
    SELECT COUNT(*)
    FROM information_schema.TABLE_CONSTRAINTS
    WHERE CONSTRAINT_SCHEMA = DATABASE()
      AND TABLE_NAME = 'appointment'
      AND CONSTRAINT_NAME = 'fk_appt_checked_in_by_emp'
);
SET @sql_fk_appt_checked_in_emp_062 = IF(
    @fk_appt_checked_in_emp_062 = 0,
    'ALTER TABLE appointment ADD CONSTRAINT fk_appt_checked_in_by_emp FOREIGN KEY (checked_in_by_employee_id) REFERENCES employee (employee_id) ON DELETE SET NULL ON UPDATE RESTRICT',
    'DO 0'
);
PREPARE s_fk_appt_checked_in_emp_062 FROM @sql_fk_appt_checked_in_emp_062;
EXECUTE s_fk_appt_checked_in_emp_062;
DEALLOCATE PREPARE s_fk_appt_checked_in_emp_062;

SET @fk_appt_no_show_emp_062 = (
    SELECT COUNT(*)
    FROM information_schema.TABLE_CONSTRAINTS
    WHERE CONSTRAINT_SCHEMA = DATABASE()
      AND TABLE_NAME = 'appointment'
      AND CONSTRAINT_NAME = 'fk_appt_no_show_by_emp'
);
SET @sql_fk_appt_no_show_emp_062 = IF(
    @fk_appt_no_show_emp_062 = 0,
    'ALTER TABLE appointment ADD CONSTRAINT fk_appt_no_show_by_emp FOREIGN KEY (no_show_by_employee_id) REFERENCES employee (employee_id) ON DELETE SET NULL ON UPDATE RESTRICT',
    'DO 0'
);
PREPARE s_fk_appt_no_show_emp_062 FROM @sql_fk_appt_no_show_emp_062;
EXECUTE s_fk_appt_no_show_emp_062;
DEALLOCATE PREPARE s_fk_appt_no_show_emp_062;

-- 9. Backfill any currently waiting (unclaimed) Unit-2 walk-ins from Confirmed -> Checked-In
UPDATE appointment a
JOIN appointment_status st_cur ON st_cur.appointment_status_id = a.appointment_status_id
JOIN appointment_status st_chk ON st_chk.status_name = 'Checked-In'
SET a.appointment_status_id = st_chk.appointment_status_id,
    a.checked_in_at = COALESCE(a.checked_in_at, a.walk_in_arrived_at, a.created_at)
WHERE a.business_unit_id = 2
  AND a.appointment_type = 'medical'
  AND a.is_walk_in = 1
  AND a.walk_in_claimed_at IS NULL
  AND st_cur.status_name = 'Confirmed';
