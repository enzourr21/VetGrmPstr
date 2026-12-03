-- Down Migration 036: Ownership-Safe, Fail-Closed Rollback of Grooming Services Stage 1 Foundation
--
-- Fail-Closed Data-Preservation & Ownership Safeguards:
--   1. Step 0 guards execute BEFORE any DML or DDL so a blocked rollback leaves the database unchanged.
--   2. Refuses rollback if appointment_grooming_participant or performed_service_progress_log has rows,
--      if performed_service has 'in_progress' rows when Migration 036 owns the ENUM extension, or if
--      post-migration unbacked SALON_WORKER grants exist outside mig_036_ownership_manifest.
--   3. Consults mig_036_ownership_manifest before deleting any role, permission, role_permission link,
--      SALON_WORKER grant, table, index, or ENUM value so pre-existing objects (created_by_mig_036 = 0)
--      are ALWAYS preserved.
--   4. Restores exact pre-036 account_role and pending employee_invitation_role rows from
--      mig_036_grooming_account_role_backup and mig_036_grooming_invitation_role_backup verbatim
--      (user_account_id, role_id, business_unit_id, original_created_at / invitation_id, role_id)
--      without guessing from employee.position.
--
-- Safe Manual Rollback Procedure if Stage 2+ Has Populated Records:
--   1. Export/archive appointment_grooming_participant, performed_service_progress_log, and any
--      post-036 SALON_WORKER account_role / employee_invitation_role rows not present in
--      mig_036_ownership_manifest.
--   2. Reconcile any performed_service rows with performed_status = 'in_progress' back to
--      'pending', 'completed', or 'cancelled' (if Migration 036 added 'in_progress').
--   3. Empty the archived Stage 1 child tables and remove unbacked post-036 SALON_WORKER grants.
--   4. If a previous rollback attempt aborted on a Step 0 guard, verify and drop the migration-created
--      _p_mig_036_down_guard procedure before retrying.
--   5. Execute this rollback script and remove 036 from schema_migrations.

-- 0. Preflight fail-closed checks BEFORE any writes or DDL
-- 0.0 Detect pre-existing _p_mig_036_down_guard and abort BEFORE any DDL/DML without dropping or modifying it
SET @pre_down_proc_036 = (
    SELECT COUNT(*)
    FROM information_schema.ROUTINES
    WHERE ROUTINE_SCHEMA = DATABASE()
      AND ROUTINE_NAME = '_p_mig_036_down_guard'
      AND ROUTINE_TYPE = 'PROCEDURE'
);
SET @sql_guard_proc_036 = IF(
    @pre_down_proc_036 > 0,
    'SELECT 1 FROM err_mig_036_down_preexisting_p_mig_036_down_guard_detected',
    'DO 0'
);
PREPARE s_guard_proc_036 FROM @sql_guard_proc_036;
EXECUTE s_guard_proc_036;
DEALLOCATE PREPARE s_guard_proc_036;

CREATE PROCEDURE _p_mig_036_down_guard(IN p_msg VARCHAR(128))
SIGNAL SQLSTATE '45000'
    SET MESSAGE_TEXT = p_msg;

-- 0A. Verify ownership manifest exists, has expected schema, and is explicitly owned by Migration 036
SET @manifest_exists_036 = (
    SELECT COUNT(*)
    FROM information_schema.TABLES
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'mig_036_ownership_manifest'
);
SET @manifest_cols_ok_036 = (
    SELECT COUNT(*)
    FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'mig_036_ownership_manifest'
      AND COLUMN_NAME IN ('object_type', 'object_key', 'created_by_mig_036')
);
SET @ar_bkp_exists_036 = (
    SELECT COUNT(*)
    FROM information_schema.TABLES
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'mig_036_grooming_account_role_backup'
);
SET @eir_bkp_exists_036 = (
    SELECT COUNT(*)
    FROM information_schema.TABLES
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'mig_036_grooming_invitation_role_backup'
);
SET @agp_exists_036 = (
    SELECT COUNT(*)
    FROM information_schema.TABLES
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'appointment_grooming_participant'
);
SET @pspl_exists_036 = (
    SELECT COUNT(*)
    FROM information_schema.TABLES
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'performed_service_progress_log'
);

SET @sql_guard_manifest_missing_036 = IF(
    @manifest_exists_036 = 0,
    "CALL _p_mig_036_down_guard('Abort 036 down: mig_036_ownership_manifest missing; cannot safely verify ownership.')",
    'DO 0'
);
PREPARE s_guard_manifest_missing_036 FROM @sql_guard_manifest_missing_036;
EXECUTE s_guard_manifest_missing_036;
DEALLOCATE PREPARE s_guard_manifest_missing_036;

SET @sql_guard_manifest_schema_036 = IF(
    @manifest_cols_ok_036 < 3,
    "CALL _p_mig_036_down_guard('Abort 036 down: unrelated mig_036_ownership_manifest schema detected; refusing to touch or drop.')",
    'DO 0'
);
PREPARE s_guard_manifest_schema_036 FROM @sql_guard_manifest_schema_036;
EXECUTE s_guard_manifest_schema_036;
DEALLOCATE PREPARE s_guard_manifest_schema_036;

SET @own_manifest_036 = 0;
SET @sql_own_manifest_036 = IF(
    @manifest_exists_036 > 0 AND @manifest_cols_ok_036 = 3,
    "SELECT COALESCE(MAX(created_by_mig_036), 0) INTO @own_manifest_036 FROM mig_036_ownership_manifest WHERE object_type = 'table' AND object_key = 'mig_036_ownership_manifest'",
    'DO 0'
);
PREPARE s_own_manifest_036 FROM @sql_own_manifest_036;
EXECUTE s_own_manifest_036;
DEALLOCATE PREPARE s_own_manifest_036;

SET @sql_guard_manifest_owner_036 = IF(
    @own_manifest_036 <> 1,
    "CALL _p_mig_036_down_guard('Abort 036 down: mig_036_ownership_manifest is not owned by Migration 036.')",
    'DO 0'
);
PREPARE s_guard_manifest_owner_036 FROM @sql_guard_manifest_owner_036;
EXECUTE s_guard_manifest_owner_036;
DEALLOCATE PREPARE s_guard_manifest_owner_036;

SET @own_ar_bkp_036 = 0;
SET @sql_own_ar_bkp_036 = "SELECT COALESCE(MAX(created_by_mig_036), 0) INTO @own_ar_bkp_036 FROM mig_036_ownership_manifest WHERE object_type = 'table' AND object_key = 'mig_036_grooming_account_role_backup'";
PREPARE s_own_ar_bkp_036 FROM @sql_own_ar_bkp_036;
EXECUTE s_own_ar_bkp_036;
DEALLOCATE PREPARE s_own_ar_bkp_036;

SET @sql_guard_ar_bkp_036 = IF(
    @ar_bkp_exists_036 > 0 AND @own_ar_bkp_036 <> 1,
    "CALL _p_mig_036_down_guard('Abort 036 down: mig_036_grooming_account_role_backup is not owned by Migration 036.')",
    'DO 0'
);
PREPARE s_guard_ar_bkp_036 FROM @sql_guard_ar_bkp_036;
EXECUTE s_guard_ar_bkp_036;
DEALLOCATE PREPARE s_guard_ar_bkp_036;

SET @own_eir_bkp_036 = 0;
SET @sql_own_eir_bkp_036 = "SELECT COALESCE(MAX(created_by_mig_036), 0) INTO @own_eir_bkp_036 FROM mig_036_ownership_manifest WHERE object_type = 'table' AND object_key = 'mig_036_grooming_invitation_role_backup'";
PREPARE s_own_eir_bkp_036 FROM @sql_own_eir_bkp_036;
EXECUTE s_own_eir_bkp_036;
DEALLOCATE PREPARE s_own_eir_bkp_036;

SET @sql_guard_eir_bkp_036 = IF(
    @eir_bkp_exists_036 > 0 AND @own_eir_bkp_036 <> 1,
    "CALL _p_mig_036_down_guard('Abort 036 down: mig_036_grooming_invitation_role_backup is not owned by Migration 036.')",
    'DO 0'
);
PREPARE s_guard_eir_bkp_036 FROM @sql_guard_eir_bkp_036;
EXECUTE s_guard_eir_bkp_036;
DEALLOCATE PREPARE s_guard_eir_bkp_036;

-- 0B. Block rollback if appointment_grooming_participant contains any records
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

-- 0C. Block rollback if performed_service_progress_log contains any records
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

-- 0D. Block rollback if Migration 036 owns in_progress ENUM extension and rows currently use in_progress
SET @own_enum_036 = 0;
SET @sql_own_enum_036 = IF(
    @manifest_exists_036 > 0,
    "SELECT COALESCE(MAX(created_by_mig_036), 0) INTO @own_enum_036 FROM mig_036_ownership_manifest WHERE object_type = 'enum_value' AND object_key = 'performed_service.performed_status.in_progress'",
    'DO 0'
);
PREPARE s_own_enum_036 FROM @sql_own_enum_036;
EXECUTE s_own_enum_036;
DEALLOCATE PREPARE s_own_enum_036;

SET @ps_in_prog_cnt_036 = (
    SELECT COUNT(*)
    FROM performed_service
    WHERE performed_status = 'in_progress'
);
SET @sql_guard_ps_036 = IF(
    @own_enum_036 = 1 AND @ps_in_prog_cnt_036 > 0,
    "CALL _p_mig_036_down_guard('Abort 036 down: performed_service has in_progress rows; reconcile before rollback.')",
    'DO 0'
);
PREPARE s_guard_ps_036 FROM @sql_guard_ps_036;
EXECUTE s_guard_ps_036;
DEALLOCATE PREPARE s_guard_ps_036;

-- 0E. Block rollback if any SALON_WORKER account_role grant is untracked in ownership manifest (post-036 grant)
SET @untracked_sw_ar_036 = (
    SELECT COUNT(*)
    FROM account_role ar
    JOIN role r ON r.role_id = ar.role_id
    WHERE r.role_name = 'SALON_WORKER'
);
SET @sql_cnt_untracked_ar_036 = IF(
    @manifest_exists_036 > 0,
    "SELECT COUNT(*) INTO @untracked_sw_ar_036 FROM account_role ar JOIN role r ON r.role_id = ar.role_id LEFT JOIN mig_036_ownership_manifest m ON m.object_type = 'account_role_sw' AND m.object_key = (CONCAT(ar.user_account_id, ':', ar.business_unit_id) COLLATE utf8mb4_0900_ai_ci) WHERE r.role_name = 'SALON_WORKER' AND m.object_key IS NULL",
    'DO 0'
);
PREPARE s_cnt_untracked_ar_036 FROM @sql_cnt_untracked_ar_036;
EXECUTE s_cnt_untracked_ar_036;
DEALLOCATE PREPARE s_cnt_untracked_ar_036;

SET @sql_guard_ar_036 = IF(
    @untracked_sw_ar_036 > 0,
    "CALL _p_mig_036_down_guard('Abort 036 down: unbacked post-migration SALON_WORKER account_role grants exist.')",
    'DO 0'
);
PREPARE s_guard_ar_036 FROM @sql_guard_ar_036;
EXECUTE s_guard_ar_036;
DEALLOCATE PREPARE s_guard_ar_036;

-- 0F. Block rollback if any SALON_WORKER invitation_role grant is untracked in ownership manifest
SET @untracked_sw_eir_036 = (
    SELECT COUNT(*)
    FROM employee_invitation_role eir
    JOIN role r ON r.role_id = eir.role_id
    WHERE r.role_name = 'SALON_WORKER'
);
SET @sql_cnt_untracked_eir_036 = IF(
    @manifest_exists_036 > 0,
    "SELECT COUNT(*) INTO @untracked_sw_eir_036 FROM employee_invitation_role eir JOIN role r ON r.role_id = eir.role_id LEFT JOIN mig_036_ownership_manifest m ON m.object_type = 'invitation_role_sw' AND m.object_key = (CAST(eir.invitation_id AS CHAR) COLLATE utf8mb4_0900_ai_ci) WHERE r.role_name = 'SALON_WORKER' AND m.object_key IS NULL",
    'DO 0'
);
PREPARE s_cnt_untracked_eir_036 FROM @sql_cnt_untracked_eir_036;
EXECUTE s_cnt_untracked_eir_036;
DEALLOCATE PREPARE s_cnt_untracked_eir_036;

SET @sql_guard_eir_036 = IF(
    @untracked_sw_eir_036 > 0,
    "CALL _p_mig_036_down_guard('Abort 036 down: unbacked post-migration SALON_WORKER invitation_role grants exist.')",
    'DO 0'
);
PREPARE s_guard_eir_036 FROM @sql_guard_eir_036;
EXECUTE s_guard_eir_036;
DEALLOCATE PREPARE s_guard_eir_036;

-- All rollback guards passed: drop the helper procedure created by this execution
DROP PROCEDURE _p_mig_036_down_guard;

-- 1. Restore exact original account_role and pending employee_invitation_role grants from 036-owned backups
SET @sql_restore_ar_036 = IF(
    @ar_bkp_exists_036 > 0 AND @own_ar_bkp_036 = 1,
    'INSERT IGNORE INTO account_role (user_account_id, role_id, business_unit_id, created_at) SELECT b.user_account_id, b.role_id, b.business_unit_id, b.original_created_at FROM mig_036_grooming_account_role_backup b',
    'DO 0'
);
PREPARE s_restore_ar_036 FROM @sql_restore_ar_036;
EXECUTE s_restore_ar_036;
DEALLOCATE PREPARE s_restore_ar_036;

SET @sql_restore_eir_036 = IF(
    @eir_bkp_exists_036 > 0 AND @own_eir_bkp_036 = 1,
    'INSERT IGNORE INTO employee_invitation_role (invitation_id, role_id) SELECT b.invitation_id, b.role_id FROM mig_036_grooming_invitation_role_backup b JOIN employee_invitation ei ON ei.invitation_id = b.invitation_id',
    'DO 0'
);
PREPARE s_restore_eir_036 FROM @sql_restore_eir_036;
EXECUTE s_restore_eir_036;
DEALLOCATE PREPARE s_restore_eir_036;

-- 2. Remove ONLY SALON_WORKER grants, role_permission rows, role, and permission created by Migration 036
SET @sql_del_ar_sw_036 = IF(
    @manifest_exists_036 > 0,
    "DELETE ar FROM account_role ar JOIN role r ON r.role_id = ar.role_id JOIN mig_036_ownership_manifest m ON m.object_type = 'account_role_sw' AND m.object_key = (CONCAT(ar.user_account_id, ':', ar.business_unit_id) COLLATE utf8mb4_0900_ai_ci) AND m.created_by_mig_036 = 1 WHERE r.role_name = 'SALON_WORKER'",
    'DO 0'
);
PREPARE s_del_ar_sw_036 FROM @sql_del_ar_sw_036;
EXECUTE s_del_ar_sw_036;
DEALLOCATE PREPARE s_del_ar_sw_036;

SET @sql_del_eir_sw_036 = IF(
    @manifest_exists_036 > 0,
    "DELETE eir FROM employee_invitation_role eir JOIN role r ON r.role_id = eir.role_id JOIN mig_036_ownership_manifest m ON m.object_type = 'invitation_role_sw' AND m.object_key = (CAST(eir.invitation_id AS CHAR) COLLATE utf8mb4_0900_ai_ci) AND m.created_by_mig_036 = 1 WHERE r.role_name = 'SALON_WORKER'",
    'DO 0'
);
PREPARE s_del_eir_sw_036 FROM @sql_del_eir_sw_036;
EXECUTE s_del_eir_sw_036;
DEALLOCATE PREPARE s_del_eir_sw_036;

SET @sql_del_rp_036 = IF(
    @manifest_exists_036 > 0,
    "DELETE rp FROM role_permission rp JOIN role r ON r.role_id = rp.role_id JOIN permission p ON p.permission_id = rp.permission_id JOIN mig_036_ownership_manifest m ON m.object_type = 'role_permission' AND m.object_key = (CONCAT(r.role_name, ':', p.permission_code) COLLATE utf8mb4_0900_ai_ci) AND m.created_by_mig_036 = 1",
    'DO 0'
);
PREPARE s_del_rp_036 FROM @sql_del_rp_036;
EXECUTE s_del_rp_036;
DEALLOCATE PREPARE s_del_rp_036;

SET @own_role_036 = 0;
SET @sql_own_role_036 = IF(
    @manifest_exists_036 > 0,
    "SELECT COALESCE(MAX(created_by_mig_036), 0) INTO @own_role_036 FROM mig_036_ownership_manifest WHERE object_type = 'role' AND object_key = 'SALON_WORKER'",
    'DO 0'
);
PREPARE s_own_role_036 FROM @sql_own_role_036;
EXECUTE s_own_role_036;
DEALLOCATE PREPARE s_own_role_036;

SET @sql_del_role_036 = IF(
    @own_role_036 = 1,
    "DELETE r FROM role r WHERE r.role_name = 'SALON_WORKER' AND NOT EXISTS (SELECT 1 FROM account_role ar WHERE ar.role_id = r.role_id) AND NOT EXISTS (SELECT 1 FROM employee_invitation_role eir WHERE eir.role_id = r.role_id) AND NOT EXISTS (SELECT 1 FROM role_permission rp WHERE rp.role_id = r.role_id)",
    'DO 0'
);
PREPARE s_del_role_036 FROM @sql_del_role_036;
EXECUTE s_del_role_036;
DEALLOCATE PREPARE s_del_role_036;

SET @own_perm_036 = 0;
SET @sql_own_perm_036 = IF(
    @manifest_exists_036 > 0,
    "SELECT COALESCE(MAX(created_by_mig_036), 0) INTO @own_perm_036 FROM mig_036_ownership_manifest WHERE object_type = 'permission' AND object_key = 'grooming.progress.update'",
    'DO 0'
);
PREPARE s_own_perm_036 FROM @sql_own_perm_036;
EXECUTE s_own_perm_036;
DEALLOCATE PREPARE s_own_perm_036;

SET @sql_del_perm_036 = IF(
    @own_perm_036 = 1,
    "DELETE p FROM permission p WHERE p.permission_code = 'grooming.progress.update' AND NOT EXISTS (SELECT 1 FROM role_permission rp WHERE rp.permission_id = p.permission_id)",
    'DO 0'
);
PREPARE s_del_perm_036 FROM @sql_del_perm_036;
EXECUTE s_del_perm_036;
DEALLOCATE PREPARE s_del_perm_036;

-- 3. Drop ONLY Stage 1 tables created by Migration 036, then backup tables
SET @own_pspl_036 = 0;
SET @sql_own_pspl_036 = IF(
    @manifest_exists_036 > 0,
    "SELECT COALESCE(MAX(created_by_mig_036), 0) INTO @own_pspl_036 FROM mig_036_ownership_manifest WHERE object_type = 'table' AND object_key = 'performed_service_progress_log'",
    'DO 0'
);
PREPARE s_own_pspl_036 FROM @sql_own_pspl_036;
EXECUTE s_own_pspl_036;
DEALLOCATE PREPARE s_own_pspl_036;

SET @sql_drop_pspl_036 = IF(@own_pspl_036 = 1, 'DROP TABLE IF EXISTS performed_service_progress_log', 'DO 0');
PREPARE s_drop_pspl_036 FROM @sql_drop_pspl_036;
EXECUTE s_drop_pspl_036;
DEALLOCATE PREPARE s_drop_pspl_036;

SET @own_agp_036 = 0;
SET @sql_own_agp_036 = IF(
    @manifest_exists_036 > 0,
    "SELECT COALESCE(MAX(created_by_mig_036), 0) INTO @own_agp_036 FROM mig_036_ownership_manifest WHERE object_type = 'table' AND object_key = 'appointment_grooming_participant'",
    'DO 0'
);
PREPARE s_own_agp_036 FROM @sql_own_agp_036;
EXECUTE s_own_agp_036;
DEALLOCATE PREPARE s_own_agp_036;

SET @sql_drop_agp_036 = IF(@own_agp_036 = 1, 'DROP TABLE IF EXISTS appointment_grooming_participant', 'DO 0');
PREPARE s_drop_agp_036 FROM @sql_drop_agp_036;
EXECUTE s_drop_agp_036;
DEALLOCATE PREPARE s_drop_agp_036;

SET @sql_drop_eir_bkp_036 = IF(@own_eir_bkp_036 = 1, 'DROP TABLE IF EXISTS mig_036_grooming_invitation_role_backup', 'DO 0');
PREPARE s_drop_eir_bkp_036 FROM @sql_drop_eir_bkp_036;
EXECUTE s_drop_eir_bkp_036;
DEALLOCATE PREPARE s_drop_eir_bkp_036;

SET @sql_drop_ar_bkp_036 = IF(@own_ar_bkp_036 = 1, 'DROP TABLE IF EXISTS mig_036_grooming_account_role_backup', 'DO 0');
PREPARE s_drop_ar_bkp_036 FROM @sql_drop_ar_bkp_036;
EXECUTE s_drop_ar_bkp_036;
DEALLOCATE PREPARE s_drop_ar_bkp_036;

-- 4. Drop ONLY composite unique indexes created by Migration 036
SET @own_idx_ps_036 = 0;
SET @sql_own_idx_ps_036 = IF(
    @manifest_exists_036 > 0,
    "SELECT COALESCE(MAX(created_by_mig_036), 0) INTO @own_idx_ps_036 FROM mig_036_ownership_manifest WHERE object_type = 'index' AND object_key = 'performed_service.uq_ps_id_appt_pet'",
    'DO 0'
);
PREPARE s_own_idx_ps_036 FROM @sql_own_idx_ps_036;
EXECUTE s_own_idx_ps_036;
DEALLOCATE PREPARE s_own_idx_ps_036;

SET @has_idx_ps_036 = (
    SELECT COUNT(*) FROM information_schema.STATISTICS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'performed_service' AND INDEX_NAME = 'uq_ps_id_appt_pet'
);
SET @sql_drop_idx_ps_036 = IF(
    @own_idx_ps_036 = 1 AND @has_idx_ps_036 > 0,
    'ALTER TABLE performed_service DROP INDEX uq_ps_id_appt_pet',
    'DO 0'
);
PREPARE s_drop_idx_ps_036 FROM @sql_drop_idx_ps_036;
EXECUTE s_drop_idx_ps_036;
DEALLOCATE PREPARE s_drop_idx_ps_036;

SET @own_idx_ap_036 = 0;
SET @sql_own_idx_ap_036 = IF(
    @manifest_exists_036 > 0,
    "SELECT COALESCE(MAX(created_by_mig_036), 0) INTO @own_idx_ap_036 FROM mig_036_ownership_manifest WHERE object_type = 'index' AND object_key = 'appointment_pet.uq_appt_pet_id_appt'",
    'DO 0'
);
PREPARE s_own_idx_ap_036 FROM @sql_own_idx_ap_036;
EXECUTE s_own_idx_ap_036;
DEALLOCATE PREPARE s_own_idx_ap_036;

SET @has_idx_ap_036 = (
    SELECT COUNT(*) FROM information_schema.STATISTICS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'appointment_pet' AND INDEX_NAME = 'uq_appt_pet_id_appt'
);
SET @sql_drop_idx_ap_036 = IF(
    @own_idx_ap_036 = 1 AND @has_idx_ap_036 > 0,
    'ALTER TABLE appointment_pet DROP INDEX uq_appt_pet_id_appt',
    'DO 0'
);
PREPARE s_drop_idx_ap_036 FROM @sql_drop_idx_ap_036;
EXECUTE s_drop_idx_ap_036;
DEALLOCATE PREPARE s_drop_idx_ap_036;

SET @own_idx_appt_036 = 0;
SET @sql_own_idx_appt_036 = IF(
    @manifest_exists_036 > 0,
    "SELECT COALESCE(MAX(created_by_mig_036), 0) INTO @own_idx_appt_036 FROM mig_036_ownership_manifest WHERE object_type = 'index' AND object_key = 'appointment.uq_appt_id_unit'",
    'DO 0'
);
PREPARE s_own_idx_appt_036 FROM @sql_own_idx_appt_036;
EXECUTE s_own_idx_appt_036;
DEALLOCATE PREPARE s_own_idx_appt_036;

SET @has_idx_appt_036 = (
    SELECT COUNT(*) FROM information_schema.STATISTICS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'appointment' AND INDEX_NAME = 'uq_appt_id_unit'
);
SET @sql_drop_idx_appt_036 = IF(
    @own_idx_appt_036 = 1 AND @has_idx_appt_036 > 0,
    'ALTER TABLE appointment DROP INDEX uq_appt_id_unit',
    'DO 0'
);
PREPARE s_drop_idx_appt_036 FROM @sql_drop_idx_appt_036;
EXECUTE s_drop_idx_appt_036;
DEALLOCATE PREPARE s_drop_idx_appt_036;

-- 5. Narrow performed_service.performed_status ENUM back ONLY if Migration 036 added 'in_progress'
SET @has_in_prog_down_036 = (
    SELECT COUNT(*)
    FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'performed_service'
      AND COLUMN_NAME = 'performed_status'
      AND COLUMN_TYPE LIKE '%''in_progress''%'
);
SET @sql_ps_enum_down_036 = IF(
    @own_enum_036 = 1 AND @has_in_prog_down_036 > 0,
    "ALTER TABLE performed_service MODIFY COLUMN performed_status ENUM('pending','completed','cancelled') NOT NULL DEFAULT 'pending'",
    'DO 0'
);
PREPARE s_ps_enum_down_036 FROM @sql_ps_enum_down_036;
EXECUTE s_ps_enum_down_036;
DEALLOCATE PREPARE s_ps_enum_down_036;

-- 6. Drop ownership manifest ONLY if owned by Migration 036
SET @sql_drop_manifest_036 = IF(@own_manifest_036 = 1, 'DROP TABLE IF EXISTS mig_036_ownership_manifest', 'DO 0');
PREPARE s_drop_manifest_036 FROM @sql_drop_manifest_036;
EXECUTE s_drop_manifest_036;
DEALLOCATE PREPARE s_drop_manifest_036;
