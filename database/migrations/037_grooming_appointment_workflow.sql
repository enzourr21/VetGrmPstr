-- Migration 037: Grooming Services Appointment-Level Lifecycle, Timezone & Structured Cancellation
-- Forward-only schema additions (preserves all historical performed_service,
-- performed_service_progress_log, and appointment_grooming_participant data intact).
-- Reversible companion: database/migrations/down/037_grooming_appointment_workflow.down.sql

-- 1. Add configured business-unit timezone to business_settings (defaults to Asia/Manila)
SET @col_bs_tz_037 = (
    SELECT COUNT(*)
    FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'business_settings'
      AND COLUMN_NAME = 'timezone'
);
SET @sql_bs_tz_037 = IF(
    @col_bs_tz_037 = 0,
    "ALTER TABLE business_settings ADD COLUMN timezone VARCHAR(64) NOT NULL DEFAULT 'Asia/Manila'",
    'DO 0'
);
PREPARE s_bs_tz_037 FROM @sql_bs_tz_037;
EXECUTE s_bs_tz_037;
DEALLOCATE PREPARE s_bs_tz_037;

-- 2. Add appointment lifecycle & cancellation audit columns to appointment (all UTC DATETIME)
SET @col_appt_confirmed_at_037 = (
    SELECT COUNT(*)
    FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'appointment'
      AND COLUMN_NAME = 'confirmed_at'
);
SET @sql_appt_confirmed_at_037 = IF(
    @col_appt_confirmed_at_037 = 0,
    'ALTER TABLE appointment ADD COLUMN confirmed_at DATETIME NULL DEFAULT NULL AFTER appointment_end',
    'DO 0'
);
PREPARE s_appt_confirmed_at_037 FROM @sql_appt_confirmed_at_037;
EXECUTE s_appt_confirmed_at_037;
DEALLOCATE PREPARE s_appt_confirmed_at_037;

SET @col_appt_started_at_037 = (
    SELECT COUNT(*)
    FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'appointment'
      AND COLUMN_NAME = 'started_at'
);
SET @sql_appt_started_at_037 = IF(
    @col_appt_started_at_037 = 0,
    'ALTER TABLE appointment ADD COLUMN started_at DATETIME NULL DEFAULT NULL AFTER confirmed_at',
    'DO 0'
);
PREPARE s_appt_started_at_037 FROM @sql_appt_started_at_037;
EXECUTE s_appt_started_at_037;
DEALLOCATE PREPARE s_appt_started_at_037;

SET @col_appt_started_emp_037 = (
    SELECT COUNT(*)
    FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'appointment'
      AND COLUMN_NAME = 'started_by_employee_id'
);
SET @sql_appt_started_emp_037 = IF(
    @col_appt_started_emp_037 = 0,
    'ALTER TABLE appointment ADD COLUMN started_by_employee_id INT UNSIGNED NULL DEFAULT NULL AFTER started_at',
    'DO 0'
);
PREPARE s_appt_started_emp_037 FROM @sql_appt_started_emp_037;
EXECUTE s_appt_started_emp_037;
DEALLOCATE PREPARE s_appt_started_emp_037;

SET @col_appt_completed_at_037 = (
    SELECT COUNT(*)
    FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'appointment'
      AND COLUMN_NAME = 'completed_at'
);
SET @sql_appt_completed_at_037 = IF(
    @col_appt_completed_at_037 = 0,
    'ALTER TABLE appointment ADD COLUMN completed_at DATETIME NULL DEFAULT NULL AFTER started_by_employee_id',
    'DO 0'
);
PREPARE s_appt_completed_at_037 FROM @sql_appt_completed_at_037;
EXECUTE s_appt_completed_at_037;
DEALLOCATE PREPARE s_appt_completed_at_037;

SET @col_appt_completed_emp_037 = (
    SELECT COUNT(*)
    FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'appointment'
      AND COLUMN_NAME = 'completed_by_employee_id'
);
SET @sql_appt_completed_emp_037 = IF(
    @col_appt_completed_emp_037 = 0,
    'ALTER TABLE appointment ADD COLUMN completed_by_employee_id INT UNSIGNED NULL DEFAULT NULL AFTER completed_at',
    'DO 0'
);
PREPARE s_appt_completed_emp_037 FROM @sql_appt_completed_emp_037;
EXECUTE s_appt_completed_emp_037;
DEALLOCATE PREPARE s_appt_completed_emp_037;

SET @col_appt_cancel_reason_037 = (
    SELECT COUNT(*)
    FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'appointment'
      AND COLUMN_NAME = 'cancellation_reason'
);
SET @sql_appt_cancel_reason_037 = IF(
    @col_appt_cancel_reason_037 = 0,
    'ALTER TABLE appointment ADD COLUMN cancellation_reason VARCHAR(100) NULL DEFAULT NULL AFTER completed_by_employee_id',
    'DO 0'
);
PREPARE s_appt_cancel_reason_037 FROM @sql_appt_cancel_reason_037;
EXECUTE s_appt_cancel_reason_037;
DEALLOCATE PREPARE s_appt_cancel_reason_037;

SET @col_appt_cancel_user_037 = (
    SELECT COUNT(*)
    FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'appointment'
      AND COLUMN_NAME = 'cancelled_by_user_id'
);
SET @sql_appt_cancel_user_037 = IF(
    @col_appt_cancel_user_037 = 0,
    'ALTER TABLE appointment ADD COLUMN cancelled_by_user_id INT UNSIGNED NULL DEFAULT NULL AFTER cancellation_reason',
    'DO 0'
);
PREPARE s_appt_cancel_user_037 FROM @sql_appt_cancel_user_037;
EXECUTE s_appt_cancel_user_037;
DEALLOCATE PREPARE s_appt_cancel_user_037;

SET @col_appt_cancel_emp_037 = (
    SELECT COUNT(*)
    FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'appointment'
      AND COLUMN_NAME = 'cancelled_by_employee_id'
);
SET @sql_appt_cancel_emp_037 = IF(
    @col_appt_cancel_emp_037 = 0,
    'ALTER TABLE appointment ADD COLUMN cancelled_by_employee_id INT UNSIGNED NULL DEFAULT NULL AFTER cancelled_by_user_id',
    'DO 0'
);
PREPARE s_appt_cancel_emp_037 FROM @sql_appt_cancel_emp_037;
EXECUTE s_appt_cancel_emp_037;
DEALLOCATE PREPARE s_appt_cancel_emp_037;

SET @col_appt_cancelled_at_037 = (
    SELECT COUNT(*)
    FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'appointment'
      AND COLUMN_NAME = 'cancelled_at'
);
SET @sql_appt_cancelled_at_037 = IF(
    @col_appt_cancelled_at_037 = 0,
    'ALTER TABLE appointment ADD COLUMN cancelled_at DATETIME NULL DEFAULT NULL AFTER cancelled_by_employee_id',
    'DO 0'
);
PREPARE s_appt_cancelled_at_037 FROM @sql_appt_cancelled_at_037;
EXECUTE s_appt_cancelled_at_037;
DEALLOCATE PREPARE s_appt_cancelled_at_037;

-- 3. Foreign keys and supporting indexes
SET @fk_appt_started_emp_037 = (
    SELECT COUNT(*)
    FROM information_schema.TABLE_CONSTRAINTS
    WHERE CONSTRAINT_SCHEMA = DATABASE()
      AND TABLE_NAME = 'appointment'
      AND CONSTRAINT_NAME = 'fk_appt_started_by_emp'
);
SET @sql_fk_started_emp_037 = IF(
    @fk_appt_started_emp_037 = 0,
    'ALTER TABLE appointment ADD CONSTRAINT fk_appt_started_by_emp FOREIGN KEY (started_by_employee_id) REFERENCES employee (employee_id) ON DELETE SET NULL ON UPDATE RESTRICT',
    'DO 0'
);
PREPARE s_fk_started_emp_037 FROM @sql_fk_started_emp_037;
EXECUTE s_fk_started_emp_037;
DEALLOCATE PREPARE s_fk_started_emp_037;

SET @fk_appt_completed_emp_037 = (
    SELECT COUNT(*)
    FROM information_schema.TABLE_CONSTRAINTS
    WHERE CONSTRAINT_SCHEMA = DATABASE()
      AND TABLE_NAME = 'appointment'
      AND CONSTRAINT_NAME = 'fk_appt_completed_by_emp'
);
SET @sql_fk_completed_emp_037 = IF(
    @fk_appt_completed_emp_037 = 0,
    'ALTER TABLE appointment ADD CONSTRAINT fk_appt_completed_by_emp FOREIGN KEY (completed_by_employee_id) REFERENCES employee (employee_id) ON DELETE SET NULL ON UPDATE RESTRICT',
    'DO 0'
);
PREPARE s_fk_completed_emp_037 FROM @sql_fk_completed_emp_037;
EXECUTE s_fk_completed_emp_037;
DEALLOCATE PREPARE s_fk_completed_emp_037;

SET @fk_appt_cancel_user_037 = (
    SELECT COUNT(*)
    FROM information_schema.TABLE_CONSTRAINTS
    WHERE CONSTRAINT_SCHEMA = DATABASE()
      AND TABLE_NAME = 'appointment'
      AND CONSTRAINT_NAME = 'fk_appt_cancelled_by_user'
);
SET @sql_fk_cancel_user_037 = IF(
    @fk_appt_cancel_user_037 = 0,
    'ALTER TABLE appointment ADD CONSTRAINT fk_appt_cancelled_by_user FOREIGN KEY (cancelled_by_user_id) REFERENCES user_account (user_account_id) ON DELETE SET NULL ON UPDATE RESTRICT',
    'DO 0'
);
PREPARE s_fk_cancel_user_037 FROM @sql_fk_cancel_user_037;
EXECUTE s_fk_cancel_user_037;
DEALLOCATE PREPARE s_fk_cancel_user_037;

SET @fk_appt_cancel_emp_037 = (
    SELECT COUNT(*)
    FROM information_schema.TABLE_CONSTRAINTS
    WHERE CONSTRAINT_SCHEMA = DATABASE()
      AND TABLE_NAME = 'appointment'
      AND CONSTRAINT_NAME = 'fk_appt_cancelled_by_emp'
);
SET @sql_fk_cancel_emp_037 = IF(
    @fk_appt_cancel_emp_037 = 0,
    'ALTER TABLE appointment ADD CONSTRAINT fk_appt_cancelled_by_emp FOREIGN KEY (cancelled_by_employee_id) REFERENCES employee (employee_id) ON DELETE SET NULL ON UPDATE RESTRICT',
    'DO 0'
);
PREPARE s_fk_cancel_emp_037 FROM @sql_fk_cancel_emp_037;
EXECUTE s_fk_cancel_emp_037;
DEALLOCATE PREPARE s_fk_cancel_emp_037;

SET @idx_appt_unit_st_dt_037 = (
    SELECT COUNT(*)
    FROM information_schema.STATISTICS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'appointment'
      AND INDEX_NAME = 'idx_appt_unit_status_date'
);
SET @sql_idx_appt_unit_st_dt_037 = IF(
    @idx_appt_unit_st_dt_037 = 0,
    'ALTER TABLE appointment ADD INDEX idx_appt_unit_status_date (business_unit_id, appointment_status_id, preferred_date)',
    'DO 0'
);
PREPARE s_idx_appt_unit_st_dt_037 FROM @sql_idx_appt_unit_st_dt_037;
EXECUTE s_idx_appt_unit_st_dt_037;
DEALLOCATE PREPARE s_idx_appt_unit_st_dt_037;

SET @idx_appt_unit_comp_037 = (
    SELECT COUNT(*)
    FROM information_schema.STATISTICS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'appointment'
      AND INDEX_NAME = 'idx_appt_unit_completed'
);
SET @sql_idx_appt_unit_comp_037 = IF(
    @idx_appt_unit_comp_037 = 0,
    'ALTER TABLE appointment ADD INDEX idx_appt_unit_completed (business_unit_id, completed_at)',
    'DO 0'
);
PREPARE s_idx_appt_unit_comp_037 FROM @sql_idx_appt_unit_comp_037;
EXECUTE s_idx_appt_unit_comp_037;
DEALLOCATE PREPARE s_idx_appt_unit_comp_037;

-- 4. Non-destructive backfill for existing confirmed/in-progress/completed Grooming appointments
UPDATE appointment a
JOIN appointment_status st ON st.appointment_status_id = a.appointment_status_id
SET a.confirmed_at = COALESCE(a.confirmed_at, a.appointment_begin, a.updated_at, a.created_at)
WHERE a.business_unit_id = 3
  AND a.confirmed_at IS NULL
  AND (
      st.status_name IN ('Confirmed', 'In Progress', 'Completed')
      OR a.appointment_begin IS NOT NULL
  );

UPDATE appointment a
JOIN appointment_status st ON st.appointment_status_id = a.appointment_status_id
SET a.completed_at = COALESCE(a.completed_at, a.appointment_end, a.updated_at)
WHERE a.business_unit_id = 3
  AND st.status_name = 'Completed'
  AND a.completed_at IS NULL;
