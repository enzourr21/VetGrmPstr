-- Migration 041: Employee Attendance Foundation
-- Forward-only, idempotent MySQL 8.4 migration.
-- Reversible companion: database/migrations/down/041_employee_attendance_foundation.down.sql
--
-- Design boundaries:
--   - Separates the attendance check-in request lifecycle (`employee_attendance_request`)
--     from the employee's daily approved attendance status (`employee_attendance`).
--   - Daily attendance statuses:
--       * Absence of an `employee_attendance` row for `(employee_id, attendance_date)` = 'Not Checked-in'
--       * 'free'             = Approved attendance, not currently occupied by an assigned task
--       * 'occupied_on_duty' = Reserved for future operational task integration (not transitioned here)
--   - Enforces at most one check-in request per employee per business day (blocks duplicate
--     pending requests and same-day re-submission after rejection).
--   - Supports both manager approval of employee requests (`source = 'manager_approved'`)
--     and dedicated Business Manager self-confirmation (`source = 'manager_self_confirm'`).
--   - Leaves legacy `employee_work_status`, `employee.employee_status`, and login/account tables untouched.

-- 1. Attendance check-in request lifecycle table (history preserved; never physically deleted)
CREATE TABLE IF NOT EXISTS employee_attendance_request (
    request_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    employee_id INT UNSIGNED NOT NULL,
    business_unit_id INT UNSIGNED NOT NULL,
    attendance_date DATE NOT NULL,
    request_status ENUM('pending', 'approved', 'rejected') NOT NULL DEFAULT 'pending',
    requested_by_user_id INT UNSIGNED NOT NULL,
    requested_at DATETIME NOT NULL,
    request_note VARCHAR(255) NULL DEFAULT NULL,
    decided_by_user_id INT UNSIGNED NULL DEFAULT NULL,
    decided_by_employee_id INT UNSIGNED NULL DEFAULT NULL,
    decided_at DATETIME NULL DEFAULT NULL,
    decision_note VARCHAR(255) NULL DEFAULT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (request_id),
    UNIQUE KEY uk_ear_emp_date (employee_id, attendance_date),
    UNIQUE KEY uk_ear_id_bu_emp_date (request_id, business_unit_id, employee_id, attendance_date),
    INDEX idx_ear_bu_date_status (business_unit_id, attendance_date, request_status),
    INDEX idx_ear_emp_date (employee_id, attendance_date),
    CONSTRAINT chk_ear_decision_consistency CHECK (
        (request_status = 'pending' AND decided_by_user_id IS NULL AND decided_by_employee_id IS NULL AND decided_at IS NULL)
        OR (request_status IN ('approved', 'rejected') AND decided_by_user_id IS NOT NULL AND decided_at IS NOT NULL)
    ),
    CONSTRAINT fk_ear_employee FOREIGN KEY (employee_id)
        REFERENCES employee (employee_id) ON DELETE RESTRICT,
    CONSTRAINT fk_ear_bu FOREIGN KEY (business_unit_id)
        REFERENCES business_unit (business_unit_id) ON DELETE RESTRICT,
    CONSTRAINT fk_ear_req_user FOREIGN KEY (requested_by_user_id)
        REFERENCES user_account (user_account_id) ON DELETE RESTRICT,
    CONSTRAINT fk_ear_dec_user FOREIGN KEY (decided_by_user_id)
        REFERENCES user_account (user_account_id) ON DELETE RESTRICT,
    CONSTRAINT fk_ear_dec_emp FOREIGN KEY (decided_by_employee_id)
        REFERENCES employee (employee_id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

-- 2. Daily approved employee attendance status table (history preserved; never physically deleted)
CREATE TABLE IF NOT EXISTS employee_attendance (
    attendance_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    employee_id INT UNSIGNED NOT NULL,
    business_unit_id INT UNSIGNED NOT NULL,
    attendance_date DATE NOT NULL,
    attendance_status ENUM('free', 'occupied_on_duty') NOT NULL DEFAULT 'free',
    source ENUM('manager_approved', 'manager_self_confirm') NOT NULL DEFAULT 'manager_approved',
    request_id BIGINT UNSIGNED NULL DEFAULT NULL,
    checked_in_at DATETIME NOT NULL,
    approved_by_user_id INT UNSIGNED NOT NULL,
    approved_by_employee_id INT UNSIGNED NULL DEFAULT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (attendance_id),
    UNIQUE KEY uk_ea_emp_date (employee_id, attendance_date),
    UNIQUE KEY uk_ea_request (request_id),
    INDEX idx_ea_bu_date_status (business_unit_id, attendance_date, attendance_status),
    CONSTRAINT chk_ea_source_request CHECK (
        (source = 'manager_approved' AND request_id IS NOT NULL)
        OR (source = 'manager_self_confirm' AND request_id IS NULL AND approved_by_employee_id IS NOT NULL AND approved_by_employee_id = employee_id)
    ),
    CONSTRAINT fk_ea_employee FOREIGN KEY (employee_id)
        REFERENCES employee (employee_id) ON DELETE RESTRICT,
    CONSTRAINT fk_ea_bu FOREIGN KEY (business_unit_id)
        REFERENCES business_unit (business_unit_id) ON DELETE RESTRICT,
    CONSTRAINT fk_ea_req_scope FOREIGN KEY (request_id, business_unit_id, employee_id, attendance_date)
        REFERENCES employee_attendance_request (request_id, business_unit_id, employee_id, attendance_date) ON DELETE RESTRICT,
    CONSTRAINT fk_ea_app_user FOREIGN KEY (approved_by_user_id)
        REFERENCES user_account (user_account_id) ON DELETE RESTRICT,
    CONSTRAINT fk_ea_app_emp FOREIGN KEY (approved_by_employee_id)
        REFERENCES employee (employee_id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
