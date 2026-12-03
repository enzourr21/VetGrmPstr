-- Down Migration 036: Revert Grooming Services Stage 1 Database Foundation
--
-- Fail-Closed Data-Preservation Safeguards:
--   This rollback REFUSES to silently delete participation records, progress-history logs,
--   active in_progress service states, or unbacked post-migration SALON_WORKER grants.
--   Step 0 guards execute BEFORE any DML or DDL so a blocked rollback leaves the database unchanged.
--
-- Schema & Data Dependency Notes:
--   1. appointment_grooming_participant and performed_service_progress_log reference
--      appointment(appointment_id, business_unit_id) via uq_appt_id_unit and
--      employee(employee_id, business_unit_id) via uq_employee_id_unit (from Migration 035).
--   2. performed_service_progress_log also references performed_service(performed_service_id) and
--      user_account(user_account_id).
--   3. mig_036_grooming_account_role_backup and mig_036_grooming_invitation_role_backup store
--      the exact STYLIST_WORKSPACE / BATHER_WORKSPACE grants replaced during Migration 036 so
--      rollback restores original role assignments verbatim instead of inferring from employee.position.
--
-- Safe Manual Rollback Procedure if Stage 2+ Has Populated Records:
--   1. Export/archive appointment_grooming_participant, performed_service_progress_log, and any
--      post-036 SALON_WORKER account_role / employee_invitation_role rows outside the backup tables.
--   2. Reconcile or archive any performed_service rows with performed_status = 'in_progress' back
--      to 'pending', 'completed', or 'cancelled' before narrowing the ENUM.
--   3. Truncate/empty the archived Stage 1 child tables (appointment_grooming_participant,
--      performed_service_progress_log) and remove unbacked SALON_WORKER grants only after archival.
--   4. Re-run this rollback script and remove 036 from schema_migrations.

-- 0. Preflight fail-closed checks BEFORE any writes or DDL
DROP PROCEDURE IF EXISTS _p_mig_036_down_guard;
CREATE PROCEDURE _p_mig_036_down_guard(IN p_msg VARCHAR(128))
SIGNAL SQLSTATE '45000'
    SET MESSAGE_TEXT = p_msg;

-- 0A. Block rollback if appointment_grooming_participant contains any records
SET @agp_exists_036 = (
    SELECT COUNT(*)
    FROM information_schema.TABLES
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'appointment_grooming_participant'
);
SET @agp_cnt_036 = 0;
SET @sql_cnt_agp_036 = IF(
    @agp_exists_036 > 0,
    'SELECT COUNT(*) INTO @agp_cnt_036 FROM appointment_grooming_participant',
    'DO 0'
);
PREPARE s_cnt_agp_036 FROM @sql_cnt_agp_036;
EXECUTE s_cnt_agp_036;
DEALLOCATE PREPARE s_cnt_agp_036;

SET @sql_guard_agp_036 = IF(
    @agp_cnt_036 > 0,
    "CALL _p_mig_036_down_guard('Abort 036 down: appointment_grooming_participant has rows; archive before rollback.')",
    'DO 0'
);
PREPARE s_guard_agp_036 FROM @sql_guard_agp_036;
EXECUTE s_guard_agp_036;
DEALLOCATE PREPARE s_guard_agp_036;

-- 0B. Block rollback if performed_service_progress_log contains any records
SET @pspl_exists_036 = (
    SELECT COUNT(*)
    FROM information_schema.TABLES
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'performed_service_progress_log'
);
SET @pspl_cnt_036 = 0;
SET @sql_cnt_pspl_036 = IF(
    @pspl_exists_036 > 0,
    'SELECT COUNT(*) INTO @pspl_cnt_036 FROM performed_service_progress_log',
    'DO 0'
);
PREPARE s_cnt_pspl_036 FROM @sql_cnt_pspl_036;
EXECUTE s_cnt_pspl_036;
DEALLOCATE PREPARE s_cnt_pspl_036;

SET @sql_guard_pspl_036 = IF(
    @pspl_cnt_036 > 0,
    "CALL _p_mig_036_down_guard('Abort 036 down: performed_service_progress_log has rows; archive before rollback.')",
    'DO 0'
);
PREPARE s_guard_pspl_036 FROM @sql_guard_pspl_036;
EXECUTE s_guard_pspl_036;
DEALLOCATE PREPARE s_guard_pspl_036;

-- 0C. Block rollback if any performed_service row uses in_progress
SET @ps_in_prog_cnt_036 = (
    SELECT COUNT(*)
    FROM performed_service
    WHERE performed_status = 'in_progress'
);
SET @sql_guard_ps_036 = IF(
    @ps_in_prog_cnt_036 > 0,
    "CALL _p_mig_036_down_guard('Abort 036 down: performed_service has in_progress rows; reconcile before rollback.')",
    'DO 0'
);
PREPARE s_guard_ps_036 FROM @sql_guard_ps_036;
EXECUTE s_guard_ps_036;
DEALLOCATE PREPARE s_guard_ps_036;

-- 0D. Block rollback if SALON_WORKER account_role rows exist without backup provenance
SET @ar_bkp_exists_036 = (
    SELECT COUNT(*)
    FROM information_schema.TABLES
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'mig_036_grooming_account_role_backup'
);
SET @unbacked_sw_ar_036 = (
    SELECT COUNT(*)
    FROM account_role ar
    JOIN role r ON r.role_id = ar.role_id
    WHERE r.role_name = 'SALON_WORKER'
);
SET @sql_cnt_unbacked_ar_036 = IF(
    @ar_bkp_exists_036 > 0,
    "SELECT COUNT(*) INTO @unbacked_sw_ar_036 FROM account_role ar JOIN role r ON r.role_id = ar.role_id LEFT JOIN mig_036_grooming_account_role_backup b ON b.user_account_id = ar.user_account_id AND b.business_unit_id = ar.business_unit_id WHERE r.role_name = 'SALON_WORKER' AND b.backup_id IS NULL",
    'DO 0'
);
PREPARE s_cnt_unbacked_ar_036 FROM @sql_cnt_unbacked_ar_036;
EXECUTE s_cnt_unbacked_ar_036;
DEALLOCATE PREPARE s_cnt_unbacked_ar_036;

SET @sql_guard_ar_036 = IF(
    @unbacked_sw_ar_036 > 0,
    "CALL _p_mig_036_down_guard('Abort 036 down: unbacked SALON_WORKER account_role assignments exist.')",
    'DO 0'
);
PREPARE s_guard_ar_036 FROM @sql_guard_ar_036;
EXECUTE s_guard_ar_036;
DEALLOCATE PREPARE s_guard_ar_036;

-- 0E. Block rollback if SALON_WORKER invitation_role rows exist without backup provenance
SET @eir_bkp_exists_036 = (
    SELECT COUNT(*)
    FROM information_schema.TABLES
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'mig_036_grooming_invitation_role_backup'
);
SET @unbacked_sw_eir_036 = (
    SELECT COUNT(*)
    FROM employee_invitation_role eir
    JOIN role r ON r.role_id = eir.role_id
    WHERE r.role_name = 'SALON_WORKER'
);
SET @sql_cnt_unbacked_eir_036 = IF(
    @eir_bkp_exists_036 > 0,
    "SELECT COUNT(*) INTO @unbacked_sw_eir_036 FROM employee_invitation_role eir JOIN role r ON r.role_id = eir.role_id LEFT JOIN mig_036_grooming_invitation_role_backup b ON b.invitation_id = eir.invitation_id WHERE r.role_name = 'SALON_WORKER' AND b.backup_id IS NULL",
    'DO 0'
);
PREPARE s_cnt_unbacked_eir_036 FROM @sql_cnt_unbacked_eir_036;
EXECUTE s_cnt_unbacked_eir_036;
DEALLOCATE PREPARE s_cnt_unbacked_eir_036;

SET @sql_guard_eir_036 = IF(
    @unbacked_sw_eir_036 > 0,
    "CALL _p_mig_036_down_guard('Abort 036 down: unbacked SALON_WORKER invitation_role assignments exist.')",
    'DO 0'
);
PREPARE s_guard_eir_036 FROM @sql_guard_eir_036;
EXECUTE s_guard_eir_036;
DEALLOCATE PREPARE s_guard_eir_036;

-- 1. Restore exact original account_role and pending employee_invitation_role grants from backup tables
SET @sql_restore_ar_036 = IF(
    @ar_bkp_exists_036 > 0,
    'INSERT IGNORE INTO account_role (user_account_id, role_id, business_unit_id, created_at) SELECT b.user_account_id, b.role_id, b.business_unit_id, b.original_created_at FROM mig_036_grooming_account_role_backup b',
    'DO 0'
);
PREPARE s_restore_ar_036 FROM @sql_restore_ar_036;
EXECUTE s_restore_ar_036;
DEALLOCATE PREPARE s_restore_ar_036;

SET @sql_restore_eir_036 = IF(
    @eir_bkp_exists_036 > 0,
    'INSERT IGNORE INTO employee_invitation_role (invitation_id, role_id) SELECT b.invitation_id, b.role_id FROM mig_036_grooming_invitation_role_backup b JOIN employee_invitation ei ON ei.invitation_id = b.invitation_id',
    'DO 0'
);
PREPARE s_restore_eir_036 FROM @sql_restore_eir_036;
EXECUTE s_restore_eir_036;
DEALLOCATE PREPARE s_restore_eir_036;

-- 2. Remove SALON_WORKER assignments, permissions, and role definition
DELETE ar
FROM account_role ar
JOIN role r ON r.role_id = ar.role_id
WHERE r.role_name = 'SALON_WORKER';

DELETE eir
FROM employee_invitation_role eir
JOIN role r ON r.role_id = eir.role_id
WHERE r.role_name = 'SALON_WORKER';

DELETE rp
FROM role_permission rp
JOIN role r ON r.role_id = rp.role_id
WHERE r.role_name = 'SALON_WORKER';

DELETE rp
FROM role_permission rp
JOIN permission p ON p.permission_id = rp.permission_id
WHERE p.permission_code = 'grooming.progress.update';

DELETE FROM role
WHERE role_name = 'SALON_WORKER';

DELETE FROM permission
WHERE permission_code = 'grooming.progress.update';

-- 3. Drop child participation/progress tables and backup tables in reverse dependency order
DROP TABLE IF EXISTS performed_service_progress_log;
DROP TABLE IF EXISTS appointment_grooming_participant;
DROP TABLE IF EXISTS mig_036_grooming_invitation_role_backup;
DROP TABLE IF EXISTS mig_036_grooming_account_role_backup;

-- 4. Drop composite unique index uq_appt_id_unit on appointment if present
SET @has_appt_uq_down_036 = (
    SELECT COUNT(*)
    FROM information_schema.STATISTICS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'appointment'
      AND INDEX_NAME = 'uq_appt_id_unit'
);
SET @sql_appt_uq_down_036 = IF(
    @has_appt_uq_down_036 > 0,
    'ALTER TABLE appointment DROP INDEX uq_appt_id_unit',
    'DO 0'
);
PREPARE s_appt_uq_down_036 FROM @sql_appt_uq_down_036;
EXECUTE s_appt_uq_down_036;
DEALLOCATE PREPARE s_appt_uq_down_036;

-- 5. Narrow performed_service.performed_status ENUM back to original values
SET @has_in_prog_down_036 = (
    SELECT COUNT(*)
    FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'performed_service'
      AND COLUMN_NAME = 'performed_status'
      AND COLUMN_TYPE LIKE '%''in_progress''%'
);
SET @sql_ps_enum_down_036 = IF(
    @has_in_prog_down_036 > 0,
    "ALTER TABLE performed_service MODIFY COLUMN performed_status ENUM('pending','completed','cancelled') NOT NULL DEFAULT 'pending'",
    'DO 0'
);
PREPARE s_ps_enum_down_036 FROM @sql_ps_enum_down_036;
EXECUTE s_ps_enum_down_036;
DEALLOCATE PREPARE s_ps_enum_down_036;

DROP PROCEDURE IF EXISTS _p_mig_036_down_guard;
