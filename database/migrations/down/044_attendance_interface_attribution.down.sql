-- Manual rollback companion for Migration 044 (MySQL 8.4 compatible)

ALTER TABLE employee_attendance
    ADD UNIQUE KEY uk_ea_emp_date (employee_id, attendance_date),
    DROP INDEX uk_ea_emp_bu_date,
    DROP COLUMN attributed_role,
    DROP COLUMN submitted_interface;

ALTER TABLE employee_attendance_request
    ADD UNIQUE KEY uk_ear_emp_date (employee_id, attendance_date),
    DROP INDEX uk_ear_emp_bu_date,
    DROP COLUMN attributed_role,
    DROP COLUMN submitted_interface;
