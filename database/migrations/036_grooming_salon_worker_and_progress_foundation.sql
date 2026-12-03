-- Migration 036: Grooming Services Stage 1 Database Foundation
-- Unified SALON_WORKER role, Grooming progress permission, appointment-level employee participation,
-- and append-only per-service progress history tracking.
-- Reversible: see database/migrations/down/036_grooming_salon_worker_and_progress_foundation.down.sql
--
-- Design & Safety Notes:
--   1. Parses cleanly with database/migrate.php statement splitter (statements terminate at ";\n",
--      no stored procedures or compound blocks; preflight checks abort via schema-independent
--      parser-guaranteed PREPARE failures ('ABORT_MIG_036: ...') rather than sentinel table lookups
--      or helper procedures, so pre-existing err_* tables cannot bypass guards and aborted runs
--      leave zero stale helper artifacts behind).
--   2. One position, one RBAC role for Grooming Services (unit 3):
--      - All Bather, Stylist, and Master Stylist employees (regardless of active/inactive
--        employee_status; runtime access remains governed separately by employee_status and
--        account_status) map exclusively to SALON_WORKER, correcting Master Stylists who
--        previously also held RECEPTIONIST (such as Owen Bennett).
--      - Genuine Receptionists (position = 'Receptionist') and other unrelated Grooming/Vet/Pet Store
--        roles remain untouched.
--      - The same one-position-one-role rule applies to pending Grooming employee invitations;
--        historical accepted/revoked/expired invitation-role rows remain untouched.
--   3. Ownership tracking (mig_036_ownership_manifest) & internal table protection:
--      - Preflight rejects ANY pre-existing mig_036_ownership_manifest, backup table, or Stage 1
--        table so Migration 036 never adopts, overwrites, or deletes unrelated pre-existing tables.
--        (Normal re-runs of database/migrate.php skip 036 via schema_migrations; if an environmental
--        crash interrupts mid-migration, inspect/reconcile or run 036 down before re-applying.)
--      - Records whether each role, permission, role_permission link, index, ENUM extension,
--        SALON_WORKER grant, manifest, backup table, and Stage 1 table was created by Migration 036
--        (1) or pre-existed (0). Rollback removes ONLY objects owned by Migration 036.
--   4. Original role restoration (mig_036_grooming_account_role_backup / invitation backup):
--      - Preserves (user_account_id, role_id, business_unit_id, original_created_at) and
--        (invitation_id, role_id) so rollback restores exact pre-036 grants verbatim without guessing
--        from employee.position.
--      - The surrogate PK account_role.account_role_id is intentionally not stored because zero FKs
--        or persistence tables reference it; account_role is logically keyed by
--        uk_account_role (user_account_id, role_id, business_unit_id).
--   5. Database-enforced service-to-appointment integrity on performed_service_progress_log:
--      - Non-disruptive composite unique keys on performed_service(performed_service_id, appointment_pet_id),
--        appointment_pet(appointment_pet_id, appointment_id), and appointment(appointment_id, business_unit_id)
--        chain via composite FKs so a progress log cannot link a performed service to the wrong
--        appointment or business unit.
--   6. Append-only history at the application level:
--      - performed_service_progress_log has no updated_at column and no database triggers (per
--        PawCariño architecture guidelines). Every transition and every Receptionist correction
--        (is_correction = 1 with mandatory correction_reason) must INSERT a new row inside the same
--        transaction as the performed_service update and Audit::record(); never UPDATE/DELETE history.
--   7. Historical & Veterinary safety:
--      - Keeps performed_service.performer_employee_id nullable and preserves all existing values.
--      - All DATETIME columns in new tables store UTC timestamps (config/database.php sets
--        time_zone = '+00:00'; application writes should pass UTC_TIMESTAMP() / gmdate).

-- 0. Preflight checks BEFORE any DDL or DML changes
--    Uses schema-independent parser-guaranteed PREPARE aborts ('ABORT_MIG_036: ...') with zero
--    stored procedures and zero sentinel table lookups, so pre-existing err_* tables cannot
--    bypass any guard and failed preflights leave zero stale helper artifacts behind.
-- 0.0 Detect pre-existing _p_mig_036_preflight and abort BEFORE any DDL/DML without dropping or modifying it
SET @pre_proc_036 = (
    SELECT COUNT(*)
    FROM information_schema.ROUTINES
    WHERE ROUTINE_SCHEMA = DATABASE()
      AND ROUTINE_NAME = '_p_mig_036_preflight'
      AND ROUTINE_TYPE = 'PROCEDURE'
);
SET @sql_pf_proc_036 = IF(
    @pre_proc_036 > 0,
    'ABORT_MIG_036: pre-existing _p_mig_036_preflight procedure detected',
    'DO 0'
);
PREPARE s_pf_proc_036 FROM @sql_pf_proc_036;
EXECUTE s_pf_proc_036;
DEALLOCATE PREPARE s_pf_proc_036;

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
          'appointment_pet',
          'performed_service'
      )
);
SET @sql_pf_tables_036 = IF(
    @prereq_036_tables < 12,
    'ABORT_MIG_036: required prerequisite tables missing',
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
    'ABORT_MIG_036: Grooming Services business unit (ID 3) missing',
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
    'ABORT_MIG_036: employee.uq_employee_id_unit missing (apply Migration 035 first)',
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
    'ABORT_MIG_036: invalid performed_service.performed_status rows exist',
    'DO 0'
);
PREPARE s_pf_ps_036 FROM @sql_pf_ps_036;
EXECUTE s_pf_ps_036;
DEALLOCATE PREPARE s_pf_ps_036;

-- Reject ANY pre-existing manifest, backup, or Stage 1 tables BEFORE any DDL/DML
-- (prevents silently adopting, overwriting, or later dropping unrelated pre-existing tables)
SET @pre_manifest_036 = (
    SELECT COUNT(*)
    FROM information_schema.TABLES
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'mig_036_ownership_manifest'
);
SET @sql_pf_manifest_036 = IF(
    @pre_manifest_036 > 0,
    'ABORT_MIG_036: pre-existing mig_036_ownership_manifest detected',
    'DO 0'
);
PREPARE s_pf_manifest_036 FROM @sql_pf_manifest_036;
EXECUTE s_pf_manifest_036;
DEALLOCATE PREPARE s_pf_manifest_036;

SET @pre_ar_bkp_036 = (
    SELECT COUNT(*)
    FROM information_schema.TABLES
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'mig_036_grooming_account_role_backup'
);
SET @sql_pf_ar_bkp_036 = IF(
    @pre_ar_bkp_036 > 0,
    'ABORT_MIG_036: pre-existing mig_036_grooming_account_role_backup detected',
    'DO 0'
);
PREPARE s_pf_ar_bkp_036 FROM @sql_pf_ar_bkp_036;
EXECUTE s_pf_ar_bkp_036;
DEALLOCATE PREPARE s_pf_ar_bkp_036;

SET @pre_eir_bkp_036 = (
    SELECT COUNT(*)
    FROM information_schema.TABLES
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'mig_036_grooming_invitation_role_backup'
);
SET @sql_pf_eir_bkp_036 = IF(
    @pre_eir_bkp_036 > 0,
    'ABORT_MIG_036: pre-existing mig_036_grooming_invitation_role_backup detected',
    'DO 0'
);
PREPARE s_pf_eir_bkp_036 FROM @sql_pf_eir_bkp_036;
EXECUTE s_pf_eir_bkp_036;
DEALLOCATE PREPARE s_pf_eir_bkp_036;

SET @pre_stage1_tables_036 = (
    SELECT COUNT(*)
    FROM information_schema.TABLES
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME IN ('appointment_grooming_participant', 'performed_service_progress_log')
);
SET @sql_pf_conflict_036 = IF(
    @pre_stage1_tables_036 > 0,
    'ABORT_MIG_036: conflicting pre-existing Stage 1 table(s) detected',
    'DO 0'
);
PREPARE s_pf_conflict_036 FROM @sql_pf_conflict_036;
EXECUTE s_pf_conflict_036;
DEALLOCATE PREPARE s_pf_conflict_036;

-- 1. Create ownership manifest (strict CREATE TABLE) and record ownership of all Migration 036 objects
CREATE TABLE mig_036_ownership_manifest (
    object_type VARCHAR(40) NOT NULL,
    object_key VARCHAR(128) NOT NULL,
    created_by_mig_036 TINYINT(1) NOT NULL,
    recorded_at DATETIME NOT NULL,
    PRIMARY KEY (object_type, object_key)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

INSERT INTO mig_036_ownership_manifest (object_type, object_key, created_by_mig_036, recorded_at) VALUES
    ('table', 'mig_036_ownership_manifest', 1, UTC_TIMESTAMP()),
    ('table', 'mig_036_grooming_account_role_backup', 1, UTC_TIMESTAMP()),
    ('table', 'mig_036_grooming_invitation_role_backup', 1, UTC_TIMESTAMP()),
    ('table', 'appointment_grooming_participant', 1, UTC_TIMESTAMP()),
    ('table', 'performed_service_progress_log', 1, UTC_TIMESTAMP());

INSERT IGNORE INTO mig_036_ownership_manifest (object_type, object_key, created_by_mig_036, recorded_at)
SELECT 'permission', 'grooming.progress.update',
       IF(EXISTS(SELECT 1 FROM permission WHERE permission_code = 'grooming.progress.update'), 0, 1),
       UTC_TIMESTAMP();

INSERT IGNORE INTO mig_036_ownership_manifest (object_type, object_key, created_by_mig_036, recorded_at)
SELECT 'role', 'SALON_WORKER',
       IF(EXISTS(SELECT 1 FROM role WHERE role_name = 'SALON_WORKER'), 0, 1),
       UTC_TIMESTAMP();

INSERT IGNORE INTO mig_036_ownership_manifest (object_type, object_key, created_by_mig_036, recorded_at)
SELECT 'role_permission', 'SALON_WORKER:appointment.view',
       IF(EXISTS(
           SELECT 1 FROM role r
           JOIN role_permission rp ON rp.role_id = r.role_id
           JOIN permission p ON p.permission_id = rp.permission_id
           WHERE r.role_name = 'SALON_WORKER' AND p.permission_code = 'appointment.view'
       ), 0, 1),
       UTC_TIMESTAMP();

INSERT IGNORE INTO mig_036_ownership_manifest (object_type, object_key, created_by_mig_036, recorded_at)
SELECT 'role_permission', 'SALON_WORKER:grooming.progress.update',
       IF(EXISTS(
           SELECT 1 FROM role r
           JOIN role_permission rp ON rp.role_id = r.role_id
           JOIN permission p ON p.permission_id = rp.permission_id
           WHERE r.role_name = 'SALON_WORKER' AND p.permission_code = 'grooming.progress.update'
       ), 0, 1),
       UTC_TIMESTAMP();

INSERT IGNORE INTO mig_036_ownership_manifest (object_type, object_key, created_by_mig_036, recorded_at)
SELECT 'role_permission', 'SUPER_ADMINISTRATOR:grooming.progress.update',
       IF(EXISTS(
           SELECT 1 FROM role r
           JOIN role_permission rp ON rp.role_id = r.role_id
           JOIN permission p ON p.permission_id = rp.permission_id
           WHERE r.role_name = 'SUPER_ADMINISTRATOR' AND p.permission_code = 'grooming.progress.update'
       ), 0, 1),
       UTC_TIMESTAMP();

INSERT IGNORE INTO mig_036_ownership_manifest (object_type, object_key, created_by_mig_036, recorded_at)
SELECT 'enum_value', 'performed_service.performed_status.in_progress',
       IF(EXISTS(
           SELECT 1 FROM information_schema.COLUMNS
           WHERE TABLE_SCHEMA = DATABASE()
             AND TABLE_NAME = 'performed_service'
             AND COLUMN_NAME = 'performed_status'
             AND COLUMN_TYPE LIKE '%''in_progress''%'
       ), 0, 1),
       UTC_TIMESTAMP();

INSERT IGNORE INTO mig_036_ownership_manifest (object_type, object_key, created_by_mig_036, recorded_at)
SELECT 'index', 'appointment.uq_appt_id_unit',
       IF(EXISTS(
           SELECT 1 FROM information_schema.STATISTICS
           WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'appointment' AND INDEX_NAME = 'uq_appt_id_unit'
       ), 0, 1),
       UTC_TIMESTAMP();

INSERT IGNORE INTO mig_036_ownership_manifest (object_type, object_key, created_by_mig_036, recorded_at)
SELECT 'index', 'appointment_pet.uq_appt_pet_id_appt',
       IF(EXISTS(
           SELECT 1 FROM information_schema.STATISTICS
           WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'appointment_pet' AND INDEX_NAME = 'uq_appt_pet_id_appt'
       ), 0, 1),
       UTC_TIMESTAMP();

INSERT IGNORE INTO mig_036_ownership_manifest (object_type, object_key, created_by_mig_036, recorded_at)
SELECT 'index', 'performed_service.uq_ps_id_appt_pet',
       IF(EXISTS(
           SELECT 1 FROM information_schema.STATISTICS
           WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'performed_service' AND INDEX_NAME = 'uq_ps_id_appt_pet'
       ), 0, 1),
       UTC_TIMESTAMP();

-- Record any pre-existing SALON_WORKER account_role / invitation_role grants as non-036-owned (0)
INSERT IGNORE INTO mig_036_ownership_manifest (object_type, object_key, created_by_mig_036, recorded_at)
SELECT 'account_role_sw', CONCAT(ar.user_account_id, ':', ar.business_unit_id), 0, UTC_TIMESTAMP()
FROM account_role ar
JOIN role r ON r.role_id = ar.role_id
WHERE r.role_name = 'SALON_WORKER';

INSERT IGNORE INTO mig_036_ownership_manifest (object_type, object_key, created_by_mig_036, recorded_at)
SELECT 'invitation_role_sw', CAST(eir.invitation_id AS CHAR), 0, UTC_TIMESTAMP()
FROM employee_invitation_role eir
JOIN role r ON r.role_id = eir.role_id
WHERE r.role_name = 'SALON_WORKER';

-- 2. Create dedicated Grooming progress permission and unified SALON_WORKER role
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

-- 3. Snapshot and migrate Grooming Services account_role assignments (One Position, One RBAC Role)
--    Bather, Stylist, and Master Stylist map exclusively to SALON_WORKER (removing legacy workspace
--    roles and any retained RECEPTIONIST/extra Grooming roles such as on Master Stylist Owen Bennett).
--    Genuine Grooming Receptionists and all unrelated roles/units remain intact.
CREATE TABLE mig_036_grooming_account_role_backup (
    backup_id INT UNSIGNED NOT NULL AUTO_INCREMENT,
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
    user_account_id,
    role_id,
    role_name,
    business_unit_id,
    original_created_at,
    migrated_at
)
SELECT
    ar.user_account_id,
    ar.role_id,
    r.role_name,
    ar.business_unit_id,
    ar.created_at,
    UTC_TIMESTAMP()
FROM account_role ar
JOIN business_unit bu ON bu.business_unit_id = ar.business_unit_id AND bu.business_unit_name = 'Grooming Services'
JOIN role r ON r.role_id = ar.role_id
LEFT JOIN employee e ON e.user_account_id = ar.user_account_id AND e.business_unit_id = ar.business_unit_id
WHERE r.role_name NOT IN ('SALON_WORKER', 'SUPER_ADMINISTRATOR')
  AND (
      r.role_name IN ('STYLIST_WORKSPACE', 'BATHER_WORKSPACE')
      OR e.position IN ('Bather', 'Stylist', 'Master Stylist')
  );

-- Record ownership (1) for SALON_WORKER grants inserted by Migration 036 (INSERT IGNORE preserves pre-existing 0)
-- Applies to all Grooming Bather, Stylist, and Master Stylist employees regardless of employee_status
-- (runtime access remains enforced separately by employee_status and account_status).
INSERT IGNORE INTO mig_036_ownership_manifest (object_type, object_key, created_by_mig_036, recorded_at)
SELECT DISTINCT
    'account_role_sw',
    CONCAT(t.user_account_id, ':', t.business_unit_id),
    1,
    UTC_TIMESTAMP()
FROM (
    SELECT b.user_account_id, b.business_unit_id
    FROM mig_036_grooming_account_role_backup b
    JOIN business_unit bu ON bu.business_unit_id = b.business_unit_id AND bu.business_unit_name = 'Grooming Services'
    UNION
    SELECT e.user_account_id, e.business_unit_id
    FROM employee e
    JOIN business_unit bu ON bu.business_unit_id = e.business_unit_id AND bu.business_unit_name = 'Grooming Services'
    WHERE e.position IN ('Bather', 'Stylist', 'Master Stylist')
) t;

INSERT IGNORE INTO account_role (user_account_id, role_id, business_unit_id)
SELECT DISTINCT
    t.user_account_id,
    sw.role_id,
    t.business_unit_id
FROM (
    SELECT b.user_account_id, b.business_unit_id
    FROM mig_036_grooming_account_role_backup b
    JOIN business_unit bu ON bu.business_unit_id = b.business_unit_id AND bu.business_unit_name = 'Grooming Services'
    UNION
    SELECT e.user_account_id, e.business_unit_id
    FROM employee e
    JOIN business_unit bu ON bu.business_unit_id = e.business_unit_id AND bu.business_unit_name = 'Grooming Services'
    WHERE e.position IN ('Bather', 'Stylist', 'Master Stylist')
) t
JOIN role sw ON sw.role_name = 'SALON_WORKER';

DELETE ar
FROM account_role ar
JOIN business_unit bu ON bu.business_unit_id = ar.business_unit_id AND bu.business_unit_name = 'Grooming Services'
JOIN mig_036_grooming_account_role_backup b
  ON b.user_account_id = ar.user_account_id
 AND b.role_id = ar.role_id
 AND b.business_unit_id = ar.business_unit_id;

-- 4. Snapshot and migrate pending Grooming employee_invitation_role assignments (One Position, One RBAC Role)
--    Historical accepted/revoked/expired invitation-role records remain untouched.
CREATE TABLE mig_036_grooming_invitation_role_backup (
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
  AND r.role_name NOT IN ('SALON_WORKER', 'SUPER_ADMINISTRATOR')
  AND (
      r.role_name IN ('STYLIST_WORKSPACE', 'BATHER_WORKSPACE')
      OR ei.position_name IN ('Bather', 'Stylist', 'Master Stylist')
  );

INSERT IGNORE INTO mig_036_ownership_manifest (object_type, object_key, created_by_mig_036, recorded_at)
SELECT DISTINCT
    'invitation_role_sw',
    CAST(t.invitation_id AS CHAR),
    1,
    UTC_TIMESTAMP()
FROM (
    SELECT b.invitation_id
    FROM mig_036_grooming_invitation_role_backup b
    JOIN employee_invitation ei ON ei.invitation_id = b.invitation_id
    JOIN business_unit bu ON bu.business_unit_id = b.business_unit_id AND bu.business_unit_name = 'Grooming Services'
    WHERE ei.status = 'pending'
    UNION
    SELECT ei.invitation_id
    FROM employee_invitation ei
    JOIN business_unit bu ON bu.business_unit_id = ei.business_unit_id AND bu.business_unit_name = 'Grooming Services'
    WHERE ei.status = 'pending'
      AND ei.position_name IN ('Bather', 'Stylist', 'Master Stylist')
) t;

INSERT IGNORE INTO employee_invitation_role (invitation_id, role_id)
SELECT DISTINCT
    t.invitation_id,
    sw.role_id
FROM (
    SELECT b.invitation_id
    FROM mig_036_grooming_invitation_role_backup b
    JOIN employee_invitation ei ON ei.invitation_id = b.invitation_id
    JOIN business_unit bu ON bu.business_unit_id = b.business_unit_id AND bu.business_unit_name = 'Grooming Services'
    WHERE ei.status = 'pending'
    UNION
    SELECT ei.invitation_id
    FROM employee_invitation ei
    JOIN business_unit bu ON bu.business_unit_id = ei.business_unit_id AND bu.business_unit_name = 'Grooming Services'
    WHERE ei.status = 'pending'
      AND ei.position_name IN ('Bather', 'Stylist', 'Master Stylist')
) t
JOIN role sw ON sw.role_name = 'SALON_WORKER';

DELETE eir
FROM employee_invitation_role eir
JOIN mig_036_grooming_invitation_role_backup b
  ON b.invitation_id = eir.invitation_id
 AND b.role_id = eir.role_id
JOIN employee_invitation ei ON ei.invitation_id = eir.invitation_id
JOIN business_unit bu ON bu.business_unit_id = ei.business_unit_id AND bu.business_unit_name = 'Grooming Services'
WHERE ei.status = 'pending';

-- 5. Add lowercase 'in_progress' to performed_service.performed_status (keep performer_employee_id intact)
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

-- 6. Ensure composite unique keys exist for DB-level unit and service-to-appointment FK integrity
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

SET @has_ap_uq_036 = (
    SELECT COUNT(*)
    FROM information_schema.STATISTICS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'appointment_pet'
      AND INDEX_NAME = 'uq_appt_pet_id_appt'
);
SET @sql_ap_uq_036 = IF(
    @has_ap_uq_036 = 0,
    'ALTER TABLE appointment_pet ADD UNIQUE KEY uq_appt_pet_id_appt (appointment_pet_id, appointment_id)',
    'DO 0'
);
PREPARE s_ap_uq_036 FROM @sql_ap_uq_036;
EXECUTE s_ap_uq_036;
DEALLOCATE PREPARE s_ap_uq_036;

SET @has_ps_uq_036 = (
    SELECT COUNT(*)
    FROM information_schema.STATISTICS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'performed_service'
      AND INDEX_NAME = 'uq_ps_id_appt_pet'
);
SET @sql_ps_uq_036 = IF(
    @has_ps_uq_036 = 0,
    'ALTER TABLE performed_service ADD UNIQUE KEY uq_ps_id_appt_pet (performed_service_id, appointment_pet_id)',
    'DO 0'
);
PREPARE s_ps_uq_036 FROM @sql_ps_uq_036;
EXECUTE s_ps_uq_036;
DEALLOCATE PREPARE s_ps_uq_036;

-- 7. Create appointment_grooming_participant (appointment-level participation tracking)
CREATE TABLE appointment_grooming_participant (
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

-- 8. Create performed_service_progress_log (append-only at the application level; no triggers)
--    Composite FKs enforce performed_service -> appointment_pet -> appointment -> business_unit
--    so a log row cannot link a performed service to the wrong appointment or unit.
--    Corrections (is_correction = 1) must INSERT a new row with a non-empty correction_reason
--    rather than modifying or deleting prior rows.
CREATE TABLE performed_service_progress_log (
    progress_log_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    performed_service_id INT UNSIGNED NOT NULL,
    appointment_pet_id INT UNSIGNED NOT NULL,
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
    CONSTRAINT fk_pspl_ps_appt_pet FOREIGN KEY (performed_service_id, appointment_pet_id)
        REFERENCES performed_service (performed_service_id, appointment_pet_id) ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT fk_pspl_appt_pet_appt FOREIGN KEY (appointment_pet_id, appointment_id)
        REFERENCES appointment_pet (appointment_pet_id, appointment_id) ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT fk_pspl_business_unit FOREIGN KEY (business_unit_id)
        REFERENCES business_unit (business_unit_id) ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT fk_pspl_appt_unit FOREIGN KEY (appointment_id, business_unit_id)
        REFERENCES appointment (appointment_id, business_unit_id) ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT fk_pspl_actor_user FOREIGN KEY (actor_user_id)
        REFERENCES user_account (user_account_id) ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT fk_pspl_actor_emp_unit FOREIGN KEY (actor_employee_id, business_unit_id)
        REFERENCES employee (employee_id, business_unit_id) ON DELETE RESTRICT ON UPDATE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci
  COMMENT='Append-only at application layer; corrections insert new rows rather than editing prior transitions.';
