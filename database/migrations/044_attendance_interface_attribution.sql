-- Migration 044: Operational Interface Attribution for Attendance Requests & Records
-- Forward-only, idempotent MySQL 8.4 migration.
-- Reversible companion: database/migrations/down/044_attendance_interface_attribution.down.sql
--
-- Purpose:
--   1. Persist the operational interface (`submitted_interface`) and attributed role label
--      (`attributed_role`, e.g. 'Delivery Personnel', 'Receptionist') on attendance requests
--      and approved attendance records so System Administrators operating an interface submit
--      attendance attributed to that operational interface rather than 'System Administrator'.
--   2. Scope per-day uniqueness to `(employee_id, business_unit_id, attendance_date)` so a
--      System Administrator operating across different business units on the same day remains
--      strictly isolated per business unit while preserving at-most-one-request-per-unit-per-day.

-- 1. Add submitted_interface to employee_attendance_request
SET @col_ear_iface_044 = (
    SELECT COUNT(*)
    FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'employee_attendance_request'
      AND COLUMN_NAME = 'submitted_interface'
);
SET @sql_ear_iface_044 = IF(
    @col_ear_iface_044 = 0,
    'ALTER TABLE employee_attendance_request ADD COLUMN submitted_interface VARCHAR(64) NULL DEFAULT NULL AFTER request_note',
    'DO 0'
);
PREPARE s_ear_iface_044 FROM @sql_ear_iface_044;
EXECUTE s_ear_iface_044;
DEALLOCATE PREPARE s_ear_iface_044;

-- 2. Add attributed_role to employee_attendance_request
SET @col_ear_role_044 = (
    SELECT COUNT(*)
    FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'employee_attendance_request'
      AND COLUMN_NAME = 'attributed_role'
);
SET @sql_ear_role_044 = IF(
    @col_ear_role_044 = 0,
    'ALTER TABLE employee_attendance_request ADD COLUMN attributed_role VARCHAR(100) NULL DEFAULT NULL AFTER submitted_interface',
    'DO 0'
);
PREPARE s_ear_role_044 FROM @sql_ear_role_044;
EXECUTE s_ear_role_044;
DEALLOCATE PREPARE s_ear_role_044;

-- 3. Add submitted_interface to employee_attendance
SET @col_ea_iface_044 = (
    SELECT COUNT(*)
    FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'employee_attendance'
      AND COLUMN_NAME = 'submitted_interface'
);
SET @sql_ea_iface_044 = IF(
    @col_ea_iface_044 = 0,
    'ALTER TABLE employee_attendance ADD COLUMN submitted_interface VARCHAR(64) NULL DEFAULT NULL AFTER request_id',
    'DO 0'
);
PREPARE s_ea_iface_044 FROM @sql_ea_iface_044;
EXECUTE s_ea_iface_044;
DEALLOCATE PREPARE s_ea_iface_044;

-- 4. Add attributed_role to employee_attendance
SET @col_ea_role_044 = (
    SELECT COUNT(*)
    FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'employee_attendance'
      AND COLUMN_NAME = 'attributed_role'
);
SET @sql_ea_role_044 = IF(
    @col_ea_role_044 = 0,
    'ALTER TABLE employee_attendance ADD COLUMN attributed_role VARCHAR(100) NULL DEFAULT NULL AFTER submitted_interface',
    'DO 0'
);
PREPARE s_ea_role_044 FROM @sql_ea_role_044;
EXECUTE s_ea_role_044;
DEALLOCATE PREPARE s_ea_role_044;

-- 5. Add unit-scoped unique index on employee_attendance_request before dropping old index
SET @idx_ear_new_044 = (
    SELECT COUNT(*)
    FROM information_schema.STATISTICS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'employee_attendance_request'
      AND INDEX_NAME = 'uk_ear_emp_bu_date'
);
SET @sql_ear_new_044 = IF(
    @idx_ear_new_044 = 0,
    'ALTER TABLE employee_attendance_request ADD UNIQUE KEY uk_ear_emp_bu_date (employee_id, business_unit_id, attendance_date)',
    'DO 0'
);
PREPARE s_ear_new_044 FROM @sql_ear_new_044;
EXECUTE s_ear_new_044;
DEALLOCATE PREPARE s_ear_new_044;

SET @idx_ear_old_044 = (
    SELECT COUNT(*)
    FROM information_schema.STATISTICS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'employee_attendance_request'
      AND INDEX_NAME = 'uk_ear_emp_date'
);
SET @sql_ear_old_044 = IF(
    @idx_ear_old_044 > 0,
    'ALTER TABLE employee_attendance_request DROP INDEX uk_ear_emp_date',
    'DO 0'
);
PREPARE s_ear_old_044 FROM @sql_ear_old_044;
EXECUTE s_ear_old_044;
DEALLOCATE PREPARE s_ear_old_044;

-- 6. Add unit-scoped unique index on employee_attendance before dropping old index
SET @idx_ea_new_044 = (
    SELECT COUNT(*)
    FROM information_schema.STATISTICS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'employee_attendance'
      AND INDEX_NAME = 'uk_ea_emp_bu_date'
);
SET @sql_ea_new_044 = IF(
    @idx_ea_new_044 = 0,
    'ALTER TABLE employee_attendance ADD UNIQUE KEY uk_ea_emp_bu_date (employee_id, business_unit_id, attendance_date)',
    'DO 0'
);
PREPARE s_ea_new_044 FROM @sql_ea_new_044;
EXECUTE s_ea_new_044;
DEALLOCATE PREPARE s_ea_new_044;

SET @idx_ea_old_044 = (
    SELECT COUNT(*)
    FROM information_schema.STATISTICS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'employee_attendance'
      AND INDEX_NAME = 'uk_ea_emp_date'
);
SET @sql_ea_old_044 = IF(
    @idx_ea_old_044 > 0,
    'ALTER TABLE employee_attendance DROP INDEX uk_ea_emp_date',
    'DO 0'
);
PREPARE s_ea_old_044 FROM @sql_ea_old_044;
EXECUTE s_ea_old_044;
DEALLOCATE PREPARE s_ea_old_044;
