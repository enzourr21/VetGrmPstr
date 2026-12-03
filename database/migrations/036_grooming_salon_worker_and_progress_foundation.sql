-- Migration 036: Grooming Services Stage 1 Database Foundation
-- Unified SALON_WORKER role, Grooming progress permission, appointment-level employee participation,
-- and per-service progress history tracking.
-- Reversible: see database/migrations/down/036_grooming_salon_worker_and_progress_foundation.down.sql
--
-- Design & Safety Notes:
--   1. Parses cleanly with database/migrate.php statement splitter (statements terminate at ";\n",
--      single-statement helper procedure has no internal semicolons).
--   2. Preserves all existing records, unrelated roles/permissions, historical accepted/revoked/expired
--      employee_invitation_role rows, and historical/Veterinary performed_service.performer_employee_id values.
--   3. Snapshots every replaced Grooming STYLIST_WORKSPACE / BATHER_WORKSPACE account_role and pending
--      employee_invitation_role row in mig_036_*_backup tables so rollback restores exact original grants
--      without guessing from employee positions.
--   4. Master Stylists who hold both STYLIST_WORKSPACE and BATHER_WORKSPACE receive exactly one SALON_WORKER row.
--   5. Enforces MySQL 8.4 DB-layer business-unit isolation via composite foreign keys against
--      appointment(appointment_id, business_unit_id) and employee(employee_id, business_unit_id).
--   6. All DATETIME columns in the new tables store UTC timestamps (config/database.php sets
--      time_zone = '+00:00'; application writes should pass UTC_TIMESTAMP() / gmdate).

-- 0. Preflight checks BEFORE any DDL or DML changes
DROP PROCEDURE IF EXISTS _p_mig_036_preflight;
CREATE PROCEDURE _p_mig_036_preflight(IN p_msg VARCHAR(128))
SIGNAL SQLSTATE '45000'
    SET MESSAGE_TEXT = p_msg;

SET @prereq_036_tables = (
    SELECT COUNT(*)
    FROM information_schema.TABLES
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME IN (
          'business_unit',
          'role',
          'permission',
          'role_permission',
          'account_role',
          'employee',
          'user_account',
          'employee_invitation',
          'employee_invitation_role',
          'appointment',
          'performed_service'
      )
);
SET @sql_pf_tables_036 = IF(
    @prereq_036_tables < 11,
    "CALL _p_mig_036_preflight('Mig 036 preflight failed: required tables missing.')",
    'DO 0'
);
PREPARE s_pf_tables_036 FROM @sql_pf_tables_036;
EXECUTE s_pf_tables_036;
DEALLOCATE PREPARE s_pf_tables_036;

SET @grooming_unit_id_036 = (
    SELECT business_unit_id
    FROM business_unit
    WHERE business_unit_name = 'Grooming Services'
    LIMIT 1
);
SET @sql_pf_unit_036 = IF(
    @grooming_unit_id_036 IS NULL OR @grooming_unit_id_036 <> 3,
    "CALL _p_mig_036_preflight('Mig 036 preflight failed: Grooming Services unit must exist with ID 3.')",
    'DO 0'
);
PREPARE s_pf_unit_036 FROM @sql_pf_unit_036;
EXECUTE s_pf_unit_036;
DEALLOCATE PREPARE s_pf_unit_036;

SET @has_emp_uq_036 = (
    SELECT COUNT(*)
    FROM information_schema.STATISTICS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'employee'
      AND INDEX_NAME = 'uq_employee_id_unit'
);
SET @sql_pf_emp_uq_036 = IF(
    @has_emp_uq_036 = 0,
    "CALL _p_mig_036_preflight('Mig 036 preflight failed: employee.uq_employee_id_unit missing (apply Mig 035 first).')",
    'DO 0'
);
PREPARE s_pf_emp_uq_036 FROM @sql_pf_emp_uq_036;
EXECUTE s_pf_emp_uq_036;
DEALLOCATE PREPARE s_pf_emp_uq_036;

SET @bad_ps_status_036 = (
    SELECT COUNT(*)
    FROM performed_service
    WHERE performed_status IS NULL
       OR performed_status NOT IN ('pending', 'in_progress', 'completed', 'cancelled')
);
SET @sql_pf_ps_036 = IF(
    @bad_ps_status_036 > 0,
    "CALL _p_mig_036_preflight('Mig 036 preflight failed: invalid performed_service.performed_status rows exist.')",
    'DO 0'
);
PREPARE s_pf_ps_036 FROM @sql_pf_ps_036;
EXECUTE s_pf_ps_036;
DEALLOCATE PREPARE s_pf_ps_036;

-- 1. Create dedicated Grooming progress permission and unified SALON_WORKER role
INSERT IGNORE INTO permission (permission_code, description) VALUES
    ('grooming.progress.update', 'Update individual Grooming Services service progress statuses and notes');

INSERT IGNORE INTO role (role_name, description) VALUES
    ('SALON_WORKER', 'Salon Worker — shared Grooming Services workspace role with position-based service eligibility');

INSERT IGNORE INTO role_permission (role_id, permission_id)
SELECT r.role_id, p.permission_id
FROM role r
JOIN permission p ON p.permission_code IN ('appointment.view', 'grooming.progress.update')
WHERE r.role_name = 'SALON_WORKER';

INSERT IGNORE INTO role_permission (role_id, permission_id)
SELECT r.role_id, p.permission_id
FROM role r
JOIN permission p ON p.permission_code = 'grooming.progress.update'
WHERE r.role_name = 'SUPER_ADMINISTRATOR';

-- 2. Snapshot and migrate Grooming Services account_role assignments to SALON_WORKER
--    Preserves exact original assignments for lossless rollback and leaves unrelated roles/units intact.
CREATE TABLE IF NOT EXISTS mig_036_grooming_account_role_backup (
    backup_id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    original_account_role_id INT UNSIGNED NOT NULL,
    user_account_id INT UNSIGNED NOT NULL,
    role_id INT UNSIGNED NOT NULL,
    role_name VARCHAR(100) NOT NULL,
    business_unit_id INT UNSIGNED NOT NULL,
    original_created_at TIMESTAMP NOT NULL,
    migrated_at DATETIME NOT NULL,
    PRIMARY KEY (backup_id),
    UNIQUE KEY uq_mig036_ar_orig (user_account_id, role_id, business_unit_id),
    KEY idx_mig036_ar_unit_user (business_unit_id, user_account_id),
    CONSTRAINT fk_mig036_ar_user FOREIGN KEY (user_account_id)
        REFERENCES user_account (user_account_id) ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT fk_mig036_ar_role FOREIGN KEY (role_id)
        REFERENCES role (role_id) ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT fk_mig036_ar_unit FOREIGN KEY (business_unit_id)
        REFERENCES business_unit (business_unit_id) ON DELETE RESTRICT ON UPDATE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

INSERT IGNORE INTO mig_036_grooming_account_role_backup (
    original_account_role_id,
    user_account_id,
    role_id,
    role_name,
    business_unit_id,
    original_created_at,
    migrated_at
)
SELECT
    ar.account_role_id,
    ar.user_account_id,
    ar.role_id,
    r.role_name,
    ar.business_unit_id,
    ar.created_at,
    UTC_TIMESTAMP()
FROM account_role ar
JOIN business_unit bu ON bu.business_unit_id = ar.business_unit_id AND bu.business_unit_name = 'Grooming Services'
JOIN role r ON r.role_id = ar.role_id
WHERE r.role_name IN ('STYLIST_WORKSPACE', 'BATHER_WORKSPACE');

INSERT IGNORE INTO account_role (user_account_id, role_id, business_unit_id)
SELECT DISTINCT
    b.user_account_id,
    sw.role_id,
    b.business_unit_id
FROM mig_036_grooming_account_role_backup b
JOIN business_unit bu ON bu.business_unit_id = b.business_unit_id AND bu.business_unit_name = 'Grooming Services'
JOIN role sw ON sw.role_name = 'SALON_WORKER';

DELETE ar
FROM account_role ar
JOIN business_unit bu ON bu.business_unit_id = ar.business_unit_id AND bu.business_unit_name = 'Grooming Services'
JOIN role r ON r.role_id = ar.role_id
JOIN mig_036_grooming_account_role_backup b
  ON b.user_account_id = ar.user_account_id
 AND b.role_id = ar.role_id
 AND b.business_unit_id = ar.business_unit_id
WHERE r.role_name IN ('STYLIST_WORKSPACE', 'BATHER_WORKSPACE');

-- 3. Snapshot and migrate pending Grooming employee_invitation_role assignments to SALON_WORKER
--    Historical accepted/revoked/expired invitation-role records remain untouched.
CREATE TABLE IF NOT EXISTS mig_036_grooming_invitation_role_backup (
    backup_id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    invitation_id BIGINT UNSIGNED NOT NULL,
    business_unit_id INT UNSIGNED NOT NULL,
    role_id INT UNSIGNED NOT NULL,
    role_name VARCHAR(100) NOT NULL,
    migrated_at DATETIME NOT NULL,
    PRIMARY KEY (backup_id),
    UNIQUE KEY uq_mig036_eir_orig (invitation_id, role_id),
    KEY idx_mig036_eir_unit_inv (business_unit_id, invitation_id),
    CONSTRAINT fk_mig036_eir_inv FOREIGN KEY (invitation_id)
        REFERENCES employee_invitation (invitation_id) ON DELETE CASCADE ON UPDATE RESTRICT,
    CONSTRAINT fk_mig036_eir_role FOREIGN KEY (role_id)
        REFERENCES role (role_id) ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT fk_mig036_eir_unit FOREIGN KEY (business_unit_id)
        REFERENCES business_unit (business_unit_id) ON DELETE RESTRICT ON UPDATE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

INSERT IGNORE INTO mig_036_grooming_invitation_role_backup (
    invitation_id,
    business_unit_id,
    role_id,
    role_name,
    migrated_at
)
SELECT
    eir.invitation_id,
    ei.business_unit_id,
    eir.role_id,
    r.role_name,
    UTC_TIMESTAMP()
FROM employee_invitation_role eir
JOIN employee_invitation ei ON ei.invitation_id = eir.invitation_id
JOIN business_unit bu ON bu.business_unit_id = ei.business_unit_id AND bu.business_unit_name = 'Grooming Services'
JOIN role r ON r.role_id = eir.role_id
WHERE ei.status = 'pending'
  AND r.role_name IN ('STYLIST_WORKSPACE', 'BATHER_WORKSPACE');

INSERT IGNORE INTO employee_invitation_role (invitation_id, role_id)
SELECT DISTINCT
    b.invitation_id,
    sw.role_id
FROM mig_036_grooming_invitation_role_backup b
JOIN employee_invitation ei ON ei.invitation_id = b.invitation_id
JOIN business_unit bu ON bu.business_unit_id = b.business_unit_id AND bu.business_unit_name = 'Grooming Services'
JOIN role sw ON sw.role_name = 'SALON_WORKER'
WHERE ei.status = 'pending';

DELETE eir
FROM employee_invitation_role eir
JOIN mig_036_grooming_invitation_role_backup b
  ON b.invitation_id = eir.invitation_id
 AND b.role_id = eir.role_id
JOIN employee_invitation ei ON ei.invitation_id = eir.invitation_id
JOIN business_unit bu ON bu.business_unit_id = ei.business_unit_id AND bu.business_unit_name = 'Grooming Services'
WHERE ei.status = 'pending';

-- 4. Add lowercase 'in_progress' to performed_service.performed_status (keep performer_employee_id intact)
SET @has_in_prog_036 = (
    SELECT COUNT(*)
    FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'performed_service'
      AND COLUMN_NAME = 'performed_status'
      AND COLUMN_TYPE LIKE '%''in_progress''%'
);
SET @sql_ps_enum_036 = IF(
    @has_in_prog_036 = 0,
    "ALTER TABLE performed_service MODIFY COLUMN performed_status ENUM('pending','in_progress','completed','cancelled') NOT NULL DEFAULT 'pending'",
    'DO 0'
);
PREPARE s_ps_enum_036 FROM @sql_ps_enum_036;
EXECUTE s_ps_enum_036;
DEALLOCATE PREPARE s_ps_enum_036;

-- 5. Ensure composite unique key (appointment_id, business_unit_id) exists on appointment
SET @has_appt_uq_036 = (
    SELECT COUNT(*)
    FROM information_schema.STATISTICS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'appointment'
      AND INDEX_NAME = 'uq_appt_id_unit'
);
SET @sql_appt_uq_036 = IF(
    @has_appt_uq_036 = 0,
    'ALTER TABLE appointment ADD UNIQUE KEY uq_appt_id_unit (appointment_id, business_unit_id)',
    'DO 0'
);
PREPARE s_appt_uq_036 FROM @sql_appt_uq_036;
EXECUTE s_appt_uq_036;
DEALLOCATE PREPARE s_appt_uq_036;

-- 6. Create appointment_grooming_participant (appointment-level participation tracking)
CREATE TABLE IF NOT EXISTS appointment_grooming_participant (
    participant_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    appointment_id INT UNSIGNED NOT NULL,
    business_unit_id INT UNSIGNED NOT NULL DEFAULT 3,
    employee_id INT UNSIGNED NOT NULL,
    position_snapshot VARCHAR(100) NOT NULL,
    first_participated_at DATETIME NOT NULL,
    last_participated_at DATETIME NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (participant_id),
    UNIQUE KEY uq_agp_appt_employee (appointment_id, employee_id),
    KEY idx_agp_unit_appt (business_unit_id, appointment_id),
    KEY idx_agp_unit_employee_last (business_unit_id, employee_id, last_participated_at),
    CONSTRAINT chk_agp_grooming_unit CHECK (business_unit_id = 3),
    CONSTRAINT chk_agp_timestamps CHECK (last_participated_at >= first_participated_at),
    CONSTRAINT fk_agp_business_unit FOREIGN KEY (business_unit_id)
        REFERENCES business_unit (business_unit_id) ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT fk_agp_appt_unit FOREIGN KEY (appointment_id, business_unit_id)
        REFERENCES appointment (appointment_id, business_unit_id) ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT fk_agp_emp_unit FOREIGN KEY (employee_id, business_unit_id)
        REFERENCES employee (employee_id, business_unit_id) ON DELETE RESTRICT ON UPDATE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

-- 7. Create performed_service_progress_log (immutable per-service transition & correction audit trail)
CREATE TABLE IF NOT EXISTS performed_service_progress_log (
    progress_log_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    performed_service_id INT UNSIGNED NOT NULL,
    appointment_id INT UNSIGNED NOT NULL,
    business_unit_id INT UNSIGNED NOT NULL DEFAULT 3,
    previous_status ENUM('pending','in_progress','completed','cancelled') NULL DEFAULT NULL,
    new_status ENUM('pending','in_progress','completed','cancelled') NOT NULL,
    actor_user_id INT UNSIGNED NOT NULL,
    actor_employee_id INT UNSIGNED NULL DEFAULT NULL,
    actor_position_snapshot VARCHAR(100) NULL DEFAULT NULL,
    is_correction TINYINT(1) NOT NULL DEFAULT 0,
    correction_reason VARCHAR(500) NULL DEFAULT NULL,
    notes TEXT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (progress_log_id),
    KEY idx_pspl_ps_created (performed_service_id, created_at, progress_log_id),
    KEY idx_pspl_appt_unit_created (appointment_id, business_unit_id, created_at),
    KEY idx_pspl_unit_emp_created (business_unit_id, actor_employee_id, created_at),
    KEY idx_pspl_actor_user (actor_user_id),
    CONSTRAINT chk_pspl_correction_reason CHECK (
        (is_correction = 0)
        OR (is_correction = 1 AND correction_reason IS NOT NULL AND CHAR_LENGTH(TRIM(correction_reason)) > 0)
    ),
    CONSTRAINT fk_pspl_performed_service FOREIGN KEY (performed_service_id)
        REFERENCES performed_service (performed_service_id) ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT fk_pspl_business_unit FOREIGN KEY (business_unit_id)
        REFERENCES business_unit (business_unit_id) ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT fk_pspl_appt_unit FOREIGN KEY (appointment_id, business_unit_id)
        REFERENCES appointment (appointment_id, business_unit_id) ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT fk_pspl_actor_user FOREIGN KEY (actor_user_id)
        REFERENCES user_account (user_account_id) ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT fk_pspl_actor_emp_unit FOREIGN KEY (actor_employee_id, business_unit_id)
        REFERENCES employee (employee_id, business_unit_id) ON DELETE RESTRICT ON UPDATE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

DROP PROCEDURE IF EXISTS _p_mig_036_preflight;
