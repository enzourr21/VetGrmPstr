-- Migration 045: COD Remittance Independent Receipt Acknowledgments (Archive-and-Drop)
-- Reversible: see database/migrations/down/045_cod_remittance_receipt_acknowledgments.down.sql
--
-- Scope (schema & historical-data preservation only):
--   1. Non-destructive preflight checks before any DDL executes.
--   2. Create immutable `courier_cod_remittance_legacy_lifecycle` archive table and copy ONLY
--      non-default legacy handover/verification rows from `courier_cod_remittance_allocation`
--      (and allocations in legacy completed/verified/discrepancy batches) WITHOUT fabricating
--      any receipt events. Historically verified records are marked `is_historically_closed = 1`.
--   3. Add supporting composite unique key `uk_cod_alloc_id_remit_bu` on
--      `courier_cod_remittance_allocation` and create append-only
--      `courier_cod_remittance_receipt_event` with `UNIQUE (allocation_id, acknowledgment_role)`,
--      NOT NULL employee/user/timestamp columns, and composite FK integrity.
--   4. Drop obsolete Migration 025 allocation lifecycle CHECKs, FKs, indexes, and 7 columns
--      (`handover_status`, `completed_by_employee_id`, `completed_at`, `verification_status`,
--      `verified_by_employee_id`, `verified_at`, `verification_mode`) from
--      `courier_cod_remittance_allocation` while preserving `allocation_status`,
--      `active_payment_id`, `uk_cod_alloc_active_payment`, and Migration 023/024 objects.
--   5. Extend `courier_cod_remittance.remittance_status` ENUM with `'received'` and update
--      `chk_cod_remit_header_verified_tuple` so `'received'` keeps legacy verified header
--      columns NULL while preserving historical `'completed'`/`'verified'` batches intact.
--   6. Archive each existing `business_settings.auto_verify_cod_remittance` value (`0` or `1`)
--      per `business_unit_id` into `courier_cod_remittance_legacy_auto_verify_setting` (without
--      inventing rows for business units lacking a `business_settings` row), verify archival, and
--      then drop retired `business_settings.auto_verify_cod_remittance` and its CHECK constraint.

-- 0. Preflight checks BEFORE any DDL changes
DROP PROCEDURE IF EXISTS _p_mig_045_preflight;
CREATE PROCEDURE _p_mig_045_preflight(IN p_msg VARCHAR(128))
SIGNAL SQLSTATE '45000'
    SET MESSAGE_TEXT = p_msg;

-- 0.1 Prerequisite tables & PK compatibility
SET @prereq_045_tables = (
    SELECT COUNT(*)
    FROM information_schema.TABLES
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME IN (
          'business_settings',
          'business_unit',
          'employee',
          'user_account',
          'courier_cod_remittance',
          'courier_cod_remittance_allocation'
      )
);
SET @prereq_045_emp_pk = (
    SELECT COUNT(*)
    FROM information_schema.COLUMNS c
    JOIN information_schema.KEY_COLUMN_USAGE kcu
      ON kcu.TABLE_SCHEMA = c.TABLE_SCHEMA
     AND kcu.TABLE_NAME = c.TABLE_NAME
     AND kcu.COLUMN_NAME = c.COLUMN_NAME
     AND kcu.CONSTRAINT_NAME = 'PRIMARY'
    WHERE c.TABLE_SCHEMA = DATABASE()
      AND c.TABLE_NAME = 'employee'
      AND c.COLUMN_NAME = 'employee_id'
      AND LOWER(c.DATA_TYPE) = 'int'
      AND LOWER(c.COLUMN_TYPE) LIKE '%unsigned%'
);
SET @prereq_045_user_pk = (
    SELECT COUNT(*)
    FROM information_schema.COLUMNS c
    JOIN information_schema.KEY_COLUMN_USAGE kcu
      ON kcu.TABLE_SCHEMA = c.TABLE_SCHEMA
     AND kcu.TABLE_NAME = c.TABLE_NAME
     AND kcu.COLUMN_NAME = c.COLUMN_NAME
     AND kcu.CONSTRAINT_NAME = 'PRIMARY'
    WHERE c.TABLE_SCHEMA = DATABASE()
      AND c.TABLE_NAME = 'user_account'
      AND c.COLUMN_NAME = 'user_account_id'
      AND LOWER(c.DATA_TYPE) = 'int'
      AND LOWER(c.COLUMN_TYPE) LIKE '%unsigned%'
);
SET @sql_045_prereq_abort = IF(
    @prereq_045_tables < 6 OR @prereq_045_emp_pk = 0 OR @prereq_045_user_pk = 0,
    "CALL _p_mig_045_preflight('Mig 045 preflight failed: prerequisite tables or employee/user_account PKs missing.')",
    'DO 0'
);
PREPARE stmt_045_prereq_abort FROM @sql_045_prereq_abort;
EXECUTE stmt_045_prereq_abort;
DEALLOCATE PREPARE stmt_045_prereq_abort;

-- 0.2 Detect legacy lifecycle columns on courier_cod_remittance_allocation (0 = already dropped, 7 = pre-045, 1..6 = partial)
--     and retired business_settings.auto_verify_cod_remittance column BEFORE any DDL executes
SET @c045_hs = (
    SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'courier_cod_remittance_allocation' AND COLUMN_NAME = 'handover_status'
);
SET @c045_cbe = (
    SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'courier_cod_remittance_allocation' AND COLUMN_NAME = 'completed_by_employee_id'
);
SET @c045_ca = (
    SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'courier_cod_remittance_allocation' AND COLUMN_NAME = 'completed_at'
);
SET @c045_vs = (
    SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'courier_cod_remittance_allocation' AND COLUMN_NAME = 'verification_status'
);
SET @c045_vbe = (
    SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'courier_cod_remittance_allocation' AND COLUMN_NAME = 'verified_by_employee_id'
);
SET @c045_va = (
    SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'courier_cod_remittance_allocation' AND COLUMN_NAME = 'verified_at'
);
SET @c045_vm = (
    SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'courier_cod_remittance_allocation' AND COLUMN_NAME = 'verification_mode'
);
SET @c045_legacy_col_cnt = (@c045_hs + @c045_cbe + @c045_ca + @c045_vs + @c045_vbe + @c045_va + @c045_vm);

SET @has_045_archive_tbl = (
    SELECT COUNT(*) FROM information_schema.TABLES
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'courier_cod_remittance_legacy_lifecycle'
);
SET @has_045_manifest_tbl = (
    SELECT COUNT(*) FROM information_schema.TABLES
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'courier_cod_remittance_legacy_lifecycle_manifest'
);

-- Fail closed whenever any legacy lifecycle column is already missing (0 or 1..6) without the archive table
SET @sql_045_missing_archive_abort = IF(
    @c045_legacy_col_cnt < 7 AND @has_045_archive_tbl = 0,
    "CALL _p_mig_045_preflight('Mig 045 preflight failed: legacy allocation columns absent/partial without legacy lifecycle archive.')",
    'DO 0'
);
PREPARE stmt_045_missing_archive_abort FROM @sql_045_missing_archive_abort;
EXECUTE stmt_045_missing_archive_abort;
DEALLOCATE PREPARE stmt_045_missing_archive_abort;

-- Fail closed whenever any legacy lifecycle column is already missing (0 or 1..6) without the archival manifest
SET @sql_045_missing_manifest_abort = IF(
    @c045_legacy_col_cnt < 7 AND @has_045_manifest_tbl = 0,
    "CALL _p_mig_045_preflight('Mig 045 preflight failed: legacy lifecycle manifest missing while legacy columns are absent/partial.')",
    'DO 0'
);
PREPARE stmt_045_missing_manifest_abort FROM @sql_045_missing_manifest_abort;
EXECUTE stmt_045_missing_manifest_abort;
DEALLOCATE PREPARE stmt_045_missing_manifest_abort;

-- Validate manifest table structure before querying it whenever it already exists
SET @m045_manifest_cols_ok = (
    SELECT COUNT(*)
    FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'courier_cod_remittance_legacy_lifecycle_manifest'
      AND COLUMN_NAME IN ('allocation_id', 'remittance_id', 'business_unit_id', 'expected_historically_closed')
);
SET @sql_045_bad_manifest_struct_abort = IF(
    @has_045_manifest_tbl = 1 AND @m045_manifest_cols_ok < 4,
    "CALL _p_mig_045_preflight('Mig 045 preflight failed: legacy lifecycle manifest table schema is invalid.')",
    'DO 0'
);
PREPARE stmt_045_bad_manifest_struct_abort FROM @sql_045_bad_manifest_struct_abort;
EXECUTE stmt_045_bad_manifest_struct_abort;
DEALLOCATE PREPARE stmt_045_bad_manifest_struct_abort;

-- Fail closed on partial column states (1..6) that cannot come from an interrupted Step 3 drop sequence
-- Step 3 drops strictly in reverse order: verification_mode -> verified_at -> verified_by_employee_id ->
-- verification_status -> completed_at -> completed_by_employee_id -> handover_status.
SET @c045_partial_monotonic = IF(
    @c045_hs >= @c045_cbe
    AND @c045_cbe >= @c045_ca
    AND @c045_ca >= @c045_vs
    AND @c045_vs >= @c045_vbe
    AND @c045_vbe >= @c045_va
    AND @c045_va >= @c045_vm,
    1,
    0
);
SET @sql_045_nonmono_abort = IF(
    @c045_legacy_col_cnt BETWEEN 1 AND 6 AND @c045_partial_monotonic = 0,
    "CALL _p_mig_045_preflight('Mig 045 preflight failed: non-monotonic partial legacy allocation columns detected.')",
    'DO 0'
);
PREPARE stmt_045_nonmono_abort FROM @sql_045_nonmono_abort;
EXECUTE stmt_045_nonmono_abort;
DEALLOCATE PREPARE stmt_045_nonmono_abort;

-- When legacy columns are absent or partially dropped (< 7) and the archive table exists,
-- verify archive completeness against batch headers and every remaining legacy column before proceeding.
SET @bad_045_arch_batch = 0;
SET @sql_045_chk_arch_batch = IF(
    @c045_legacy_col_cnt < 7 AND @has_045_archive_tbl = 1,
    "SELECT COUNT(*) INTO @bad_045_arch_batch
     FROM courier_cod_remittance_allocation a
     JOIN courier_cod_remittance r ON r.remittance_id = a.remittance_id
     LEFT JOIN courier_cod_remittance_legacy_lifecycle l ON l.allocation_id = a.allocation_id
     WHERE r.remittance_status IN ('completed', 'verified', 'discrepancy')
       AND (
           l.allocation_id IS NULL
           OR (r.remittance_status = 'verified' AND l.is_historically_closed <> 1)
       )",
    'DO 0'
);
PREPARE stmt_045_chk_arch_batch FROM @sql_045_chk_arch_batch;
EXECUTE stmt_045_chk_arch_batch;
DEALLOCATE PREPARE stmt_045_chk_arch_batch;

SET @bad_045_arch_hs = 0;
SET @sql_045_chk_arch_hs = IF(
    @c045_legacy_col_cnt BETWEEN 1 AND 6 AND @has_045_archive_tbl = 1 AND @c045_hs > 0,
    "SELECT COUNT(*) INTO @bad_045_arch_hs
     FROM courier_cod_remittance_allocation a
     LEFT JOIN courier_cod_remittance_legacy_lifecycle l ON l.allocation_id = a.allocation_id
     WHERE (a.handover_status <> 'submitted' AND l.allocation_id IS NULL)
        OR (l.allocation_id IS NOT NULL AND l.legacy_handover_status <> a.handover_status)",
    'DO 0'
);
PREPARE stmt_045_chk_arch_hs FROM @sql_045_chk_arch_hs;
EXECUTE stmt_045_chk_arch_hs;
DEALLOCATE PREPARE stmt_045_chk_arch_hs;

SET @bad_045_arch_cbe = 0;
SET @sql_045_chk_arch_cbe = IF(
    @c045_legacy_col_cnt BETWEEN 1 AND 6 AND @has_045_archive_tbl = 1 AND @c045_cbe > 0,
    'SELECT COUNT(*) INTO @bad_045_arch_cbe
     FROM courier_cod_remittance_allocation a
     LEFT JOIN courier_cod_remittance_legacy_lifecycle l ON l.allocation_id = a.allocation_id
     WHERE (a.completed_by_employee_id IS NOT NULL AND l.allocation_id IS NULL)
        OR (l.allocation_id IS NOT NULL AND NOT (l.legacy_completed_by_employee_id <=> a.completed_by_employee_id))',
    'DO 0'
);
PREPARE stmt_045_chk_arch_cbe FROM @sql_045_chk_arch_cbe;
EXECUTE stmt_045_chk_arch_cbe;
DEALLOCATE PREPARE stmt_045_chk_arch_cbe;

SET @bad_045_arch_ca = 0;
SET @sql_045_chk_arch_ca = IF(
    @c045_legacy_col_cnt BETWEEN 1 AND 6 AND @has_045_archive_tbl = 1 AND @c045_ca > 0,
    'SELECT COUNT(*) INTO @bad_045_arch_ca
     FROM courier_cod_remittance_allocation a
     LEFT JOIN courier_cod_remittance_legacy_lifecycle l ON l.allocation_id = a.allocation_id
     WHERE (a.completed_at IS NOT NULL AND l.allocation_id IS NULL)
        OR (l.allocation_id IS NOT NULL AND NOT (l.legacy_completed_at <=> a.completed_at))',
    'DO 0'
);
PREPARE stmt_045_chk_arch_ca FROM @sql_045_chk_arch_ca;
EXECUTE stmt_045_chk_arch_ca;
DEALLOCATE PREPARE stmt_045_chk_arch_ca;

SET @bad_045_arch_vs = 0;
SET @sql_045_chk_arch_vs = IF(
    @c045_legacy_col_cnt BETWEEN 1 AND 6 AND @has_045_archive_tbl = 1 AND @c045_vs > 0,
    "SELECT COUNT(*) INTO @bad_045_arch_vs
     FROM courier_cod_remittance_allocation a
     LEFT JOIN courier_cod_remittance_legacy_lifecycle l ON l.allocation_id = a.allocation_id
     WHERE (a.verification_status <> 'pending' AND l.allocation_id IS NULL)
        OR (l.allocation_id IS NOT NULL AND (
            l.legacy_verification_status <> a.verification_status
            OR (a.verification_status = 'verified' AND l.is_historically_closed <> 1)
        ))",
    'DO 0'
);
PREPARE stmt_045_chk_arch_vs FROM @sql_045_chk_arch_vs;
EXECUTE stmt_045_chk_arch_vs;
DEALLOCATE PREPARE stmt_045_chk_arch_vs;

SET @bad_045_arch_vbe = 0;
SET @sql_045_chk_arch_vbe = IF(
    @c045_legacy_col_cnt BETWEEN 1 AND 6 AND @has_045_archive_tbl = 1 AND @c045_vbe > 0,
    'SELECT COUNT(*) INTO @bad_045_arch_vbe
     FROM courier_cod_remittance_allocation a
     LEFT JOIN courier_cod_remittance_legacy_lifecycle l ON l.allocation_id = a.allocation_id
     WHERE (a.verified_by_employee_id IS NOT NULL AND l.allocation_id IS NULL)
        OR (l.allocation_id IS NOT NULL AND NOT (l.legacy_verified_by_employee_id <=> a.verified_by_employee_id))',
    'DO 0'
);
PREPARE stmt_045_chk_arch_vbe FROM @sql_045_chk_arch_vbe;
EXECUTE stmt_045_chk_arch_vbe;
DEALLOCATE PREPARE stmt_045_chk_arch_vbe;

SET @bad_045_arch_va = 0;
SET @sql_045_chk_arch_va = IF(
    @c045_legacy_col_cnt BETWEEN 1 AND 6 AND @has_045_archive_tbl = 1 AND @c045_va > 0,
    'SELECT COUNT(*) INTO @bad_045_arch_va
     FROM courier_cod_remittance_allocation a
     LEFT JOIN courier_cod_remittance_legacy_lifecycle l ON l.allocation_id = a.allocation_id
     WHERE (a.verified_at IS NOT NULL AND l.allocation_id IS NULL)
        OR (l.allocation_id IS NOT NULL AND NOT (l.legacy_verified_at <=> a.verified_at))',
    'DO 0'
);
PREPARE stmt_045_chk_arch_va FROM @sql_045_chk_arch_va;
EXECUTE stmt_045_chk_arch_va;
DEALLOCATE PREPARE stmt_045_chk_arch_va;

SET @bad_045_arch_vm = 0;
SET @sql_045_chk_arch_vm = IF(
    @c045_legacy_col_cnt BETWEEN 1 AND 6 AND @has_045_archive_tbl = 1 AND @c045_vm > 0,
    'SELECT COUNT(*) INTO @bad_045_arch_vm
     FROM courier_cod_remittance_allocation a
     LEFT JOIN courier_cod_remittance_legacy_lifecycle l ON l.allocation_id = a.allocation_id
     WHERE (a.verification_mode IS NOT NULL AND l.allocation_id IS NULL)
        OR (l.allocation_id IS NOT NULL AND NOT (l.legacy_verification_mode <=> a.verification_mode))',
    'DO 0'
);
PREPARE stmt_045_chk_arch_vm FROM @sql_045_chk_arch_vm;
EXECUTE stmt_045_chk_arch_vm;
DEALLOCATE PREPARE stmt_045_chk_arch_vm;

-- Verify 1-to-1 bidirectional completeness between archival manifest and legacy lifecycle archive
-- whenever both tables already exist (both when @c045_legacy_col_cnt = 7 AND during < 7 recovery;
-- catches mismatched or extra rows before any DDL or INSERT IGNORE runs)
SET @bad_045_arch_manifest = 0;
SET @sql_045_chk_arch_manifest = IF(
    @has_045_archive_tbl = 1 AND @has_045_manifest_tbl = 1,
    'SELECT (
        SELECT COUNT(*)
        FROM courier_cod_remittance_legacy_lifecycle_manifest m
        LEFT JOIN courier_cod_remittance_legacy_lifecycle l ON l.allocation_id = m.allocation_id
        WHERE l.allocation_id IS NULL
           OR l.remittance_id <> m.remittance_id
           OR l.business_unit_id <> m.business_unit_id
           OR l.is_historically_closed <> m.expected_historically_closed
     ) + (
        SELECT COUNT(*)
        FROM courier_cod_remittance_legacy_lifecycle l
        LEFT JOIN courier_cod_remittance_legacy_lifecycle_manifest m ON m.allocation_id = l.allocation_id
        WHERE m.allocation_id IS NULL
     ) INTO @bad_045_arch_manifest',
    'DO 0'
);
PREPARE stmt_045_chk_arch_manifest FROM @sql_045_chk_arch_manifest;
EXECUTE stmt_045_chk_arch_manifest;
DEALLOCATE PREPARE stmt_045_chk_arch_manifest;

SET @bad_045_partial_arch_total = (
    @bad_045_arch_batch + @bad_045_arch_manifest + @bad_045_arch_hs + @bad_045_arch_cbe + @bad_045_arch_ca
    + @bad_045_arch_vs + @bad_045_arch_vbe + @bad_045_arch_va + @bad_045_arch_vm
);
SET @sql_045_partial_arch_abort = IF(
    @bad_045_partial_arch_total > 0,
    "CALL _p_mig_045_preflight('Mig 045 preflight failed: legacy lifecycle archive is incomplete or inconsistent with live rows.')",
    'DO 0'
);
PREPARE stmt_045_partial_arch_abort FROM @sql_045_partial_arch_abort;
EXECUTE stmt_045_partial_arch_abort;
DEALLOCATE PREPARE stmt_045_partial_arch_abort;

-- Fail closed if business_settings.auto_verify_cod_remittance is already missing without a valid,
-- complete, structurally sound courier_cod_remittance_legacy_auto_verify_setting archive table
SET @col_045_bs_av = (
    SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'business_settings'
      AND COLUMN_NAME = 'auto_verify_cod_remittance'
);
SET @has_045_av_archive_tbl = (
    SELECT COUNT(*) FROM information_schema.TABLES
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'courier_cod_remittance_legacy_auto_verify_setting'
);
SET @sql_045_missing_av_arch_abort = IF(
    @col_045_bs_av = 0 AND @has_045_av_archive_tbl = 0,
    "CALL _p_mig_045_preflight('Mig 045 preflight failed: auto_verify_cod_remittance missing without archive table.')",
    'DO 0'
);
PREPARE stmt_045_missing_av_arch_abort FROM @sql_045_missing_av_arch_abort;
EXECUTE stmt_045_missing_av_arch_abort;
DEALLOCATE PREPARE stmt_045_missing_av_arch_abort;

-- Validate structural assumptions of existing archive table before querying it
SET @av_arch_045_pk_ok = (
    SELECT COUNT(*)
    FROM information_schema.COLUMNS c
    JOIN information_schema.KEY_COLUMN_USAGE kcu
      ON kcu.TABLE_SCHEMA = c.TABLE_SCHEMA
     AND kcu.TABLE_NAME = c.TABLE_NAME
     AND kcu.COLUMN_NAME = c.COLUMN_NAME
     AND kcu.CONSTRAINT_NAME = 'PRIMARY'
    WHERE c.TABLE_SCHEMA = DATABASE()
      AND c.TABLE_NAME = 'courier_cod_remittance_legacy_auto_verify_setting'
      AND c.COLUMN_NAME = 'business_unit_id'
      AND LOWER(c.DATA_TYPE) = 'int'
      AND LOWER(c.COLUMN_TYPE) LIKE '%unsigned%'
      AND c.IS_NULLABLE = 'NO'
);
SET @av_arch_045_val_col_ok = (
    SELECT COUNT(*)
    FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'courier_cod_remittance_legacy_auto_verify_setting'
      AND COLUMN_NAME = 'auto_verify_cod_remittance'
      AND LOWER(DATA_TYPE) = 'tinyint'
      AND IS_NULLABLE = 'NO'
);
SET @av_arch_045_chk_ok = (
    SELECT COUNT(*)
    FROM information_schema.TABLE_CONSTRAINTS
    WHERE CONSTRAINT_SCHEMA = DATABASE()
      AND TABLE_NAME = 'courier_cod_remittance_legacy_auto_verify_setting'
      AND CONSTRAINT_NAME = 'chk_cod_legacy_av_bool'
      AND CONSTRAINT_TYPE = 'CHECK'
);
SET @av_arch_045_fk_ok = (
    SELECT COUNT(*)
    FROM information_schema.TABLE_CONSTRAINTS
    WHERE CONSTRAINT_SCHEMA = DATABASE()
      AND TABLE_NAME = 'courier_cod_remittance_legacy_auto_verify_setting'
      AND CONSTRAINT_NAME = 'fk_cod_legacy_av_bu'
      AND CONSTRAINT_TYPE = 'FOREIGN KEY'
);
SET @sql_045_av_struct_abort = IF(
    @col_045_bs_av = 0 AND @has_045_av_archive_tbl = 1
    AND (@av_arch_045_pk_ok = 0 OR @av_arch_045_val_col_ok = 0 OR @av_arch_045_chk_ok = 0 OR @av_arch_045_fk_ok = 0),
    "CALL _p_mig_045_preflight('Mig 045 preflight failed: auto_verify_cod_remittance archive table schema/constraints invalid.')",
    'DO 0'
);
PREPARE stmt_045_av_struct_abort FROM @sql_045_av_struct_abort;
EXECUTE stmt_045_av_struct_abort;
DEALLOCATE PREPARE stmt_045_av_struct_abort;

-- Validate completeness (every existing business_settings row archived) and value/FK integrity (0/1 only, valid business_unit)
SET @bad_045_av_arch_missing = 0;
SET @sql_045_chk_av_arch = IF(
    @col_045_bs_av = 0 AND @has_045_av_archive_tbl = 1,
    'SELECT COUNT(*) INTO @bad_045_av_arch_missing
     FROM business_settings bs
     LEFT JOIN courier_cod_remittance_legacy_auto_verify_setting av
       ON av.business_unit_id = bs.business_unit_id
     WHERE av.business_unit_id IS NULL',
    'DO 0'
);
PREPARE stmt_045_chk_av_arch FROM @sql_045_chk_av_arch;
EXECUTE stmt_045_chk_av_arch;
DEALLOCATE PREPARE stmt_045_chk_av_arch;

SET @bad_045_av_arch_values = 0;
SET @sql_045_chk_av_vals = IF(
    @col_045_bs_av = 0 AND @has_045_av_archive_tbl = 1,
    'SELECT COUNT(*) INTO @bad_045_av_arch_values
     FROM courier_cod_remittance_legacy_auto_verify_setting av
     LEFT JOIN business_unit bu ON bu.business_unit_id = av.business_unit_id
     WHERE bu.business_unit_id IS NULL
        OR av.auto_verify_cod_remittance IS NULL
        OR av.auto_verify_cod_remittance NOT IN (0, 1)',
    'DO 0'
);
PREPARE stmt_045_chk_av_vals FROM @sql_045_chk_av_vals;
EXECUTE stmt_045_chk_av_vals;
DEALLOCATE PREPARE stmt_045_chk_av_vals;

SET @sql_045_incomp_av_arch_abort = IF(
    @bad_045_av_arch_missing > 0,
    "CALL _p_mig_045_preflight('Mig 045 preflight failed: auto_verify_cod_remittance archive is incomplete for existing business_settings rows.')",
    'DO 0'
);
PREPARE stmt_045_incomp_av_arch_abort FROM @sql_045_incomp_av_arch_abort;
EXECUTE stmt_045_incomp_av_arch_abort;
DEALLOCATE PREPARE stmt_045_incomp_av_arch_abort;

SET @sql_045_bad_av_vals_abort = IF(
    @bad_045_av_arch_values > 0,
    "CALL _p_mig_045_preflight('Mig 045 preflight failed: auto_verify_cod_remittance archive contains invalid 0/1 or orphaned unit rows.')",
    'DO 0'
);
PREPARE stmt_045_bad_av_vals_abort FROM @sql_045_bad_av_vals_abort;
EXECUTE stmt_045_bad_av_vals_abort;
DEALLOCATE PREPARE stmt_045_bad_av_vals_abort;

-- 0.3 If all 7 legacy columns exist, ensure all legacy employee references are valid before archiving
SET @bad_045_legacy_emp_cnt = 0;
SET @sql_045_chk_legacy_emp = IF(
    @c045_legacy_col_cnt = 7,
    "SELECT COUNT(*) INTO @bad_045_legacy_emp_cnt
     FROM courier_cod_remittance_allocation a
     LEFT JOIN employee ec ON ec.employee_id = a.completed_by_employee_id
     LEFT JOIN employee ev ON ev.employee_id = a.verified_by_employee_id
     WHERE (a.completed_by_employee_id IS NOT NULL AND ec.employee_id IS NULL)
        OR (a.verified_by_employee_id IS NOT NULL AND ev.employee_id IS NULL)",
    'DO 0'
);
PREPARE stmt_045_chk_legacy_emp FROM @sql_045_chk_legacy_emp;
EXECUTE stmt_045_chk_legacy_emp;
DEALLOCATE PREPARE stmt_045_chk_legacy_emp;

SET @sql_045_emp_abort = IF(
    @bad_045_legacy_emp_cnt > 0,
    "CALL _p_mig_045_preflight('Mig 045 preflight failed: orphaned legacy completed/verified employee reference.')",
    'DO 0'
);
PREPARE stmt_045_emp_abort FROM @sql_045_emp_abort;
EXECUTE stmt_045_emp_abort;
DEALLOCATE PREPARE stmt_045_emp_abort;

-- 1. Create immutable legacy lifecycle archive table and preserve non-default legacy rows
CREATE TABLE IF NOT EXISTS courier_cod_remittance_legacy_lifecycle (
    allocation_id BIGINT UNSIGNED PRIMARY KEY,
    remittance_id BIGINT UNSIGNED NOT NULL,
    business_unit_id INT UNSIGNED NOT NULL,
    legacy_batch_status ENUM('submitted','completed','verified','discrepancy','cancelled') NOT NULL,
    legacy_handover_status ENUM('submitted','completed') NOT NULL,
    legacy_completed_by_employee_id INT UNSIGNED NULL DEFAULT NULL,
    legacy_completed_at DATETIME NULL DEFAULT NULL,
    legacy_verification_status ENUM('pending','verified') NOT NULL,
    legacy_verified_by_employee_id INT UNSIGNED NULL DEFAULT NULL,
    legacy_verified_at DATETIME NULL DEFAULT NULL,
    legacy_verification_mode ENUM('manual','auto_setting','manager_collection') NULL DEFAULT NULL,
    is_historically_closed TINYINT(1) NOT NULL DEFAULT 0,
    archived_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_cod_legacy_remit (remittance_id, is_historically_closed),
    INDEX idx_cod_legacy_bu (business_unit_id),
    INDEX idx_cod_legacy_completed_emp (legacy_completed_by_employee_id),
    INDEX idx_cod_legacy_verified_emp (legacy_verified_by_employee_id),
    CONSTRAINT chk_cod_legacy_closed_bool CHECK (is_historically_closed IN (0, 1)),
    CONSTRAINT fk_cod_legacy_alloc FOREIGN KEY (allocation_id) REFERENCES courier_cod_remittance_allocation (allocation_id) ON DELETE RESTRICT,
    CONSTRAINT fk_cod_legacy_remit FOREIGN KEY (remittance_id) REFERENCES courier_cod_remittance (remittance_id) ON DELETE RESTRICT,
    CONSTRAINT fk_cod_legacy_bu FOREIGN KEY (business_unit_id) REFERENCES business_unit (business_unit_id) ON DELETE RESTRICT,
    CONSTRAINT fk_cod_legacy_completed_emp FOREIGN KEY (legacy_completed_by_employee_id) REFERENCES employee (employee_id) ON DELETE RESTRICT,
    CONSTRAINT fk_cod_legacy_verified_emp FOREIGN KEY (legacy_verified_by_employee_id) REFERENCES employee (employee_id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

-- Create independently verifiable archival manifest recording every allocation archived by Migration 045
-- (allows both UP recovery and DOWN rollback to detect missing rows even under 'submitted' batches)
CREATE TABLE IF NOT EXISTS courier_cod_remittance_legacy_lifecycle_manifest (
    allocation_id BIGINT UNSIGNED PRIMARY KEY,
    remittance_id BIGINT UNSIGNED NOT NULL,
    business_unit_id INT UNSIGNED NOT NULL,
    expected_historically_closed TINYINT(1) NOT NULL DEFAULT 0,
    recorded_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_cod_legacy_manifest_remit (remittance_id),
    CONSTRAINT chk_cod_legacy_manifest_closed_bool CHECK (expected_historically_closed IN (0, 1)),
    CONSTRAINT fk_cod_legacy_manifest_alloc FOREIGN KEY (allocation_id) REFERENCES courier_cod_remittance_allocation (allocation_id) ON DELETE RESTRICT,
    CONSTRAINT fk_cod_legacy_manifest_remit FOREIGN KEY (remittance_id) REFERENCES courier_cod_remittance (remittance_id) ON DELETE RESTRICT,
    CONSTRAINT fk_cod_legacy_manifest_bu FOREIGN KEY (business_unit_id) REFERENCES business_unit (business_unit_id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

-- Copy ONLY non-default legacy rows (untouched submitted/pending allocations stay open for new receipt events)
SET @sql_045_archive_rows = IF(
    @c045_legacy_col_cnt = 7,
    "INSERT IGNORE INTO courier_cod_remittance_legacy_lifecycle
     (allocation_id, remittance_id, business_unit_id, legacy_batch_status,
      legacy_handover_status, legacy_completed_by_employee_id, legacy_completed_at,
      legacy_verification_status, legacy_verified_by_employee_id, legacy_verified_at,
      legacy_verification_mode, is_historically_closed)
     SELECT a.allocation_id,
            a.remittance_id,
            a.business_unit_id,
            CASE r.remittance_status
                WHEN 'received' THEN 'submitted'
                ELSE r.remittance_status
            END AS legacy_batch_status,
            a.handover_status,
            a.completed_by_employee_id,
            a.completed_at,
            a.verification_status,
            a.verified_by_employee_id,
            a.verified_at,
            a.verification_mode,
            IF(a.verification_status = 'verified' OR r.remittance_status = 'verified', 1, 0) AS is_historically_closed
     FROM courier_cod_remittance_allocation a
     JOIN courier_cod_remittance r ON r.remittance_id = a.remittance_id
     WHERE a.handover_status <> 'submitted'
        OR a.verification_status <> 'pending'
        OR a.completed_by_employee_id IS NOT NULL
        OR a.completed_at IS NOT NULL
        OR a.verified_by_employee_id IS NOT NULL
        OR a.verified_at IS NOT NULL
        OR a.verification_mode IS NOT NULL
        OR r.remittance_status IN ('completed', 'verified', 'discrepancy')",
    'DO 0'
);
PREPARE stmt_045_archive_rows FROM @sql_045_archive_rows;
EXECUTE stmt_045_archive_rows;
DEALLOCATE PREPARE stmt_045_archive_rows;

-- Populate manifest with the exact set of non-default allocations archived above
SET @sql_045_manifest_rows = IF(
    @c045_legacy_col_cnt = 7,
    "INSERT IGNORE INTO courier_cod_remittance_legacy_lifecycle_manifest
     (allocation_id, remittance_id, business_unit_id, expected_historically_closed)
     SELECT a.allocation_id,
            a.remittance_id,
            a.business_unit_id,
            IF(a.verification_status = 'verified' OR r.remittance_status = 'verified', 1, 0) AS expected_historically_closed
     FROM courier_cod_remittance_allocation a
     JOIN courier_cod_remittance r ON r.remittance_id = a.remittance_id
     WHERE a.handover_status <> 'submitted'
        OR a.verification_status <> 'pending'
        OR a.completed_by_employee_id IS NOT NULL
        OR a.completed_at IS NOT NULL
        OR a.verified_by_employee_id IS NOT NULL
        OR a.verified_at IS NOT NULL
        OR a.verification_mode IS NOT NULL
        OR r.remittance_status IN ('completed', 'verified', 'discrepancy')",
    'DO 0'
);
PREPARE stmt_045_manifest_rows FROM @sql_045_manifest_rows;
EXECUTE stmt_045_manifest_rows;
DEALLOCATE PREPARE stmt_045_manifest_rows;

-- Verify every non-default legacy allocation row is safely archived with matching values before any column drop
SET @unarchived_045_cnt = 0;
SET @sql_045_verify_archive = IF(
    @c045_legacy_col_cnt = 7,
    "SELECT COUNT(*) INTO @unarchived_045_cnt
     FROM courier_cod_remittance_allocation a
     JOIN courier_cod_remittance r ON r.remittance_id = a.remittance_id
     LEFT JOIN courier_cod_remittance_legacy_lifecycle l ON l.allocation_id = a.allocation_id
     LEFT JOIN courier_cod_remittance_legacy_lifecycle_manifest m ON m.allocation_id = a.allocation_id
     WHERE (
         a.handover_status <> 'submitted'
         OR a.verification_status <> 'pending'
         OR a.completed_by_employee_id IS NOT NULL
         OR a.completed_at IS NOT NULL
         OR a.verified_by_employee_id IS NOT NULL
         OR a.verified_at IS NOT NULL
         OR a.verification_mode IS NOT NULL
         OR r.remittance_status IN ('completed', 'verified', 'discrepancy')
     )
       AND (
           l.allocation_id IS NULL
           OR m.allocation_id IS NULL
           OR l.remittance_id <> m.remittance_id
           OR l.business_unit_id <> m.business_unit_id
           OR l.legacy_handover_status <> a.handover_status
           OR NOT (l.legacy_completed_by_employee_id <=> a.completed_by_employee_id)
           OR NOT (l.legacy_completed_at <=> a.completed_at)
           OR l.legacy_verification_status <> a.verification_status
           OR NOT (l.legacy_verified_by_employee_id <=> a.verified_by_employee_id)
           OR NOT (l.legacy_verified_at <=> a.verified_at)
           OR NOT (l.legacy_verification_mode <=> a.verification_mode)
           OR l.is_historically_closed <> IF(a.verification_status = 'verified' OR r.remittance_status = 'verified', 1, 0)
           OR m.expected_historically_closed <> l.is_historically_closed
       )",
    'DO 0'
);
PREPARE stmt_045_verify_archive FROM @sql_045_verify_archive;
EXECUTE stmt_045_verify_archive;
DEALLOCATE PREPARE stmt_045_verify_archive;

SET @sql_045_archive_abort = IF(
    @unarchived_045_cnt > 0,
    "CALL _p_mig_045_preflight('Mig 045 abort: unarchived non-default legacy lifecycle rows detected before column drop.')",
    'DO 0'
);
PREPARE stmt_045_archive_abort FROM @sql_045_archive_abort;
EXECUTE stmt_045_archive_abort;
DEALLOCATE PREPARE stmt_045_archive_abort;

-- Verify 1-to-1 bidirectional manifest/archive consistency when @c045_legacy_col_cnt = 7 before dropping any legacy columns
-- (rejects mismatched or extra rows in either table even if only one table pre-existed before Step 1)
SET @bad_045_pre_drop_manifest = 0;
SET @sql_045_pre_drop_manifest = IF(
    @c045_legacy_col_cnt = 7,
    'SELECT (
        SELECT COUNT(*)
        FROM courier_cod_remittance_legacy_lifecycle_manifest m
        LEFT JOIN courier_cod_remittance_legacy_lifecycle l ON l.allocation_id = m.allocation_id
        WHERE l.allocation_id IS NULL
           OR l.remittance_id <> m.remittance_id
           OR l.business_unit_id <> m.business_unit_id
           OR l.is_historically_closed <> m.expected_historically_closed
     ) + (
        SELECT COUNT(*)
        FROM courier_cod_remittance_legacy_lifecycle l
        LEFT JOIN courier_cod_remittance_legacy_lifecycle_manifest m ON m.allocation_id = l.allocation_id
        WHERE m.allocation_id IS NULL
     ) INTO @bad_045_pre_drop_manifest',
    'DO 0'
);
PREPARE stmt_045_pre_drop_manifest FROM @sql_045_pre_drop_manifest;
EXECUTE stmt_045_pre_drop_manifest;
DEALLOCATE PREPARE stmt_045_pre_drop_manifest;

SET @sql_045_pre_drop_manifest_abort = IF(
    @bad_045_pre_drop_manifest > 0,
    "CALL _p_mig_045_preflight('Mig 045 abort: legacy lifecycle archive and manifest have mismatched or extra rows before column drop.')",
    'DO 0'
);
PREPARE stmt_045_pre_drop_manifest_abort FROM @sql_045_pre_drop_manifest_abort;
EXECUTE stmt_045_pre_drop_manifest_abort;
DEALLOCATE PREPARE stmt_045_pre_drop_manifest_abort;

-- 2. Add supporting composite unique key on courier_cod_remittance_allocation and create
--    append-only courier_cod_remittance_receipt_event (zero fabricated rows)
SET @uk_alloc_irb = (
    SELECT COUNT(*) FROM information_schema.STATISTICS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'courier_cod_remittance_allocation'
      AND INDEX_NAME = 'uk_cod_alloc_id_remit_bu'
);
SET @sql_uk_alloc_irb = IF(
    @uk_alloc_irb = 0,
    'ALTER TABLE courier_cod_remittance_allocation ADD UNIQUE KEY uk_cod_alloc_id_remit_bu (allocation_id, remittance_id, business_unit_id)',
    'DO 0'
);
PREPARE stmt_uk_alloc_irb FROM @sql_uk_alloc_irb;
EXECUTE stmt_uk_alloc_irb;
DEALLOCATE PREPARE stmt_uk_alloc_irb;

CREATE TABLE IF NOT EXISTS courier_cod_remittance_receipt_event (
    receipt_event_id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    allocation_id BIGINT UNSIGNED NOT NULL,
    remittance_id BIGINT UNSIGNED NOT NULL,
    business_unit_id INT UNSIGNED NOT NULL,
    acknowledgment_role ENUM('receptionist','business_manager') NOT NULL,
    acknowledged_by_employee_id INT UNSIGNED NOT NULL,
    acknowledged_by_user_account_id INT UNSIGNED NOT NULL,
    acknowledged_at DATETIME NOT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uk_cod_receipt_alloc_role (allocation_id, acknowledgment_role),
    INDEX idx_cod_receipt_remit_role (remittance_id, acknowledgment_role),
    INDEX idx_cod_receipt_bu_time (business_unit_id, acknowledged_at),
    INDEX idx_cod_receipt_emp (acknowledged_by_employee_id),
    INDEX idx_cod_receipt_user (acknowledged_by_user_account_id),
    CONSTRAINT fk_cod_receipt_alloc_remit_bu
        FOREIGN KEY (allocation_id, remittance_id, business_unit_id)
        REFERENCES courier_cod_remittance_allocation (allocation_id, remittance_id, business_unit_id)
        ON DELETE RESTRICT,
    CONSTRAINT fk_cod_receipt_emp
        FOREIGN KEY (acknowledged_by_employee_id)
        REFERENCES employee (employee_id)
        ON DELETE RESTRICT,
    CONSTRAINT fk_cod_receipt_user
        FOREIGN KEY (acknowledged_by_user_account_id)
        REFERENCES user_account (user_account_id)
        ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

-- 3. Drop obsolete Migration 025 lifecycle CHECK constraints, FKs, indexes, and 7 columns
--    from courier_cod_remittance_allocation (preserving allocation_status, active_payment_id,
--    uk_cod_alloc_active_payment, and all Migration 023/024 objects)
SET @chk_045_vma = (
    SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS
    WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'courier_cod_remittance_allocation'
      AND CONSTRAINT_NAME = 'chk_cod_alloc_verification_mode_actor' AND CONSTRAINT_TYPE = 'CHECK'
);
SET @sql_drop_045_vma = IF(@chk_045_vma > 0, 'ALTER TABLE courier_cod_remittance_allocation DROP CHECK chk_cod_alloc_verification_mode_actor', 'DO 0');
PREPARE stmt_drop_045_vma FROM @sql_drop_045_vma;
EXECUTE stmt_drop_045_vma;
DEALLOCATE PREPARE stmt_drop_045_vma;

SET @chk_045_vt = (
    SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS
    WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'courier_cod_remittance_allocation'
      AND CONSTRAINT_NAME = 'chk_cod_alloc_verification_tuple' AND CONSTRAINT_TYPE = 'CHECK'
);
SET @sql_drop_045_vt = IF(@chk_045_vt > 0, 'ALTER TABLE courier_cod_remittance_allocation DROP CHECK chk_cod_alloc_verification_tuple', 'DO 0');
PREPARE stmt_drop_045_vt FROM @sql_drop_045_vt;
EXECUTE stmt_drop_045_vt;
DEALLOCATE PREPARE stmt_drop_045_vt;

SET @chk_045_ht = (
    SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS
    WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'courier_cod_remittance_allocation'
      AND CONSTRAINT_NAME = 'chk_cod_alloc_handover_tuple' AND CONSTRAINT_TYPE = 'CHECK'
);
SET @sql_drop_045_ht = IF(@chk_045_ht > 0, 'ALTER TABLE courier_cod_remittance_allocation DROP CHECK chk_cod_alloc_handover_tuple', 'DO 0');
PREPARE stmt_drop_045_ht FROM @sql_drop_045_ht;
EXECUTE stmt_drop_045_ht;
DEALLOCATE PREPARE stmt_drop_045_ht;

SET @fk_045_vbe = (
    SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS
    WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'courier_cod_remittance_allocation'
      AND CONSTRAINT_NAME = 'fk_cod_alloc_verified_emp' AND CONSTRAINT_TYPE = 'FOREIGN KEY'
);
SET @sql_drop_fk_045_vbe = IF(@fk_045_vbe > 0, 'ALTER TABLE courier_cod_remittance_allocation DROP FOREIGN KEY fk_cod_alloc_verified_emp', 'DO 0');
PREPARE stmt_drop_fk_045_vbe FROM @sql_drop_fk_045_vbe;
EXECUTE stmt_drop_fk_045_vbe;
DEALLOCATE PREPARE stmt_drop_fk_045_vbe;

SET @fk_045_cbe = (
    SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS
    WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'courier_cod_remittance_allocation'
      AND CONSTRAINT_NAME = 'fk_cod_alloc_completed_emp' AND CONSTRAINT_TYPE = 'FOREIGN KEY'
);
SET @sql_drop_fk_045_cbe = IF(@fk_045_cbe > 0, 'ALTER TABLE courier_cod_remittance_allocation DROP FOREIGN KEY fk_cod_alloc_completed_emp', 'DO 0');
PREPARE stmt_drop_fk_045_cbe FROM @sql_drop_fk_045_cbe;
EXECUTE stmt_drop_fk_045_cbe;
DEALLOCATE PREPARE stmt_drop_fk_045_cbe;

SET @idx_045_vbe = (
    SELECT COUNT(*) FROM information_schema.STATISTICS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'courier_cod_remittance_allocation'
      AND INDEX_NAME = 'idx_cod_alloc_verified_emp'
);
SET @sql_drop_idx_045_vbe = IF(@idx_045_vbe > 0, 'ALTER TABLE courier_cod_remittance_allocation DROP INDEX idx_cod_alloc_verified_emp', 'DO 0');
PREPARE stmt_drop_idx_045_vbe FROM @sql_drop_idx_045_vbe;
EXECUTE stmt_drop_idx_045_vbe;
DEALLOCATE PREPARE stmt_drop_idx_045_vbe;

SET @idx_045_cbe = (
    SELECT COUNT(*) FROM information_schema.STATISTICS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'courier_cod_remittance_allocation'
      AND INDEX_NAME = 'idx_cod_alloc_completed_emp'
);
SET @sql_drop_idx_045_cbe = IF(@idx_045_cbe > 0, 'ALTER TABLE courier_cod_remittance_allocation DROP INDEX idx_cod_alloc_completed_emp', 'DO 0');
PREPARE stmt_drop_idx_045_cbe FROM @sql_drop_idx_045_cbe;
EXECUTE stmt_drop_idx_045_cbe;
DEALLOCATE PREPARE stmt_drop_idx_045_cbe;

SET @idx_045_lc = (
    SELECT COUNT(*) FROM information_schema.STATISTICS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'courier_cod_remittance_allocation'
      AND INDEX_NAME = 'idx_cod_alloc_remit_lifecycle'
);
SET @sql_drop_idx_045_lc = IF(@idx_045_lc > 0, 'ALTER TABLE courier_cod_remittance_allocation DROP INDEX idx_cod_alloc_remit_lifecycle', 'DO 0');
PREPARE stmt_drop_idx_045_lc FROM @sql_drop_idx_045_lc;
EXECUTE stmt_drop_idx_045_lc;
DEALLOCATE PREPARE stmt_drop_idx_045_lc;

SET @sql_drop_col_045_vm = IF(@c045_vm > 0, 'ALTER TABLE courier_cod_remittance_allocation DROP COLUMN verification_mode', 'DO 0');
PREPARE stmt_drop_col_045_vm FROM @sql_drop_col_045_vm;
EXECUTE stmt_drop_col_045_vm;
DEALLOCATE PREPARE stmt_drop_col_045_vm;

SET @sql_drop_col_045_va = IF(@c045_va > 0, 'ALTER TABLE courier_cod_remittance_allocation DROP COLUMN verified_at', 'DO 0');
PREPARE stmt_drop_col_045_va FROM @sql_drop_col_045_va;
EXECUTE stmt_drop_col_045_va;
DEALLOCATE PREPARE stmt_drop_col_045_va;

SET @sql_drop_col_045_vbe = IF(@c045_vbe > 0, 'ALTER TABLE courier_cod_remittance_allocation DROP COLUMN verified_by_employee_id', 'DO 0');
PREPARE stmt_drop_col_045_vbe FROM @sql_drop_col_045_vbe;
EXECUTE stmt_drop_col_045_vbe;
DEALLOCATE PREPARE stmt_drop_col_045_vbe;

SET @sql_drop_col_045_vs = IF(@c045_vs > 0, 'ALTER TABLE courier_cod_remittance_allocation DROP COLUMN verification_status', 'DO 0');
PREPARE stmt_drop_col_045_vs FROM @sql_drop_col_045_vs;
EXECUTE stmt_drop_col_045_vs;
DEALLOCATE PREPARE stmt_drop_col_045_vs;

SET @sql_drop_col_045_ca = IF(@c045_ca > 0, 'ALTER TABLE courier_cod_remittance_allocation DROP COLUMN completed_at', 'DO 0');
PREPARE stmt_drop_col_045_ca FROM @sql_drop_col_045_ca;
EXECUTE stmt_drop_col_045_ca;
DEALLOCATE PREPARE stmt_drop_col_045_ca;

SET @sql_drop_col_045_cbe = IF(@c045_cbe > 0, 'ALTER TABLE courier_cod_remittance_allocation DROP COLUMN completed_by_employee_id', 'DO 0');
PREPARE stmt_drop_col_045_cbe FROM @sql_drop_col_045_cbe;
EXECUTE stmt_drop_col_045_cbe;
DEALLOCATE PREPARE stmt_drop_col_045_cbe;

SET @sql_drop_col_045_hs = IF(@c045_hs > 0, 'ALTER TABLE courier_cod_remittance_allocation DROP COLUMN handover_status', 'DO 0');
PREPARE stmt_drop_col_045_hs FROM @sql_drop_col_045_hs;
EXECUTE stmt_drop_col_045_hs;
DEALLOCATE PREPARE stmt_drop_col_045_hs;

-- 4. Update courier_cod_remittance.remittance_status ENUM to include 'received'
--    and update header verification tuple CHECK constraint while preserving historical rows
SET @chk_045_hdr_tuple = (
    SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS
    WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'courier_cod_remittance'
      AND CONSTRAINT_NAME = 'chk_cod_remit_header_verified_tuple' AND CONSTRAINT_TYPE = 'CHECK'
);
SET @sql_drop_045_hdr_tuple = IF(@chk_045_hdr_tuple > 0, 'ALTER TABLE courier_cod_remittance DROP CHECK chk_cod_remit_header_verified_tuple', 'DO 0');
PREPARE stmt_drop_045_hdr_tuple FROM @sql_drop_045_hdr_tuple;
EXECUTE stmt_drop_045_hdr_tuple;
DEALLOCATE PREPARE stmt_drop_045_hdr_tuple;

SET @has_045_received_enum = (
    SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'courier_cod_remittance'
      AND COLUMN_NAME = 'remittance_status'
      AND COLUMN_TYPE LIKE "%'received'%"
);
SET @sql_mod_045_remit_status = IF(
    @has_045_received_enum = 0,
    "ALTER TABLE courier_cod_remittance MODIFY COLUMN remittance_status ENUM('submitted','received','completed','verified','discrepancy','cancelled') NOT NULL DEFAULT 'submitted'",
    'DO 0'
);
PREPARE stmt_mod_045_remit_status FROM @sql_mod_045_remit_status;
EXECUTE stmt_mod_045_remit_status;
DEALLOCATE PREPARE stmt_mod_045_remit_status;

ALTER TABLE courier_cod_remittance
    ADD CONSTRAINT chk_cod_remit_header_verified_tuple
    CHECK (
        (remittance_status IN ('submitted','received','completed')
            AND verified_total IS NULL
            AND verified_by_employee_id IS NULL
            AND verified_at IS NULL)
        OR (remittance_status = 'verified'
            AND verified_total IS NOT NULL
            AND verified_total = expected_total
            AND verified_at IS NOT NULL)
        OR remittance_status IN ('discrepancy','cancelled')
    );

-- 5. Archive existing business_settings.auto_verify_cod_remittance values per business_unit_id,
--    verify archival completeness, then remove retired toggle & CHECK constraint
CREATE TABLE IF NOT EXISTS courier_cod_remittance_legacy_auto_verify_setting (
    business_unit_id INT UNSIGNED PRIMARY KEY,
    auto_verify_cod_remittance TINYINT(1) NOT NULL,
    archived_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT chk_cod_legacy_av_bool CHECK (auto_verify_cod_remittance IN (0, 1)),
    CONSTRAINT fk_cod_legacy_av_bu FOREIGN KEY (business_unit_id) REFERENCES business_unit (business_unit_id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

SET @col_045_bs_av = (
    SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'business_settings'
      AND COLUMN_NAME = 'auto_verify_cod_remittance'
);

-- Archive only existing business_settings rows (never invent rows for units without business_settings)
SET @sql_045_archive_av = IF(
    @col_045_bs_av > 0,
    'INSERT IGNORE INTO courier_cod_remittance_legacy_auto_verify_setting
     (business_unit_id, auto_verify_cod_remittance)
     SELECT bs.business_unit_id, bs.auto_verify_cod_remittance
     FROM business_settings bs',
    'DO 0'
);
PREPARE stmt_045_archive_av FROM @sql_045_archive_av;
EXECUTE stmt_045_archive_av;
DEALLOCATE PREPARE stmt_045_archive_av;

-- Verify every existing business_settings row was archived with its exact 0/1 value before dropping the column
SET @unarchived_045_av_cnt = 0;
SET @sql_045_verify_av = IF(
    @col_045_bs_av > 0,
    'SELECT COUNT(*) INTO @unarchived_045_av_cnt
     FROM business_settings bs
     LEFT JOIN courier_cod_remittance_legacy_auto_verify_setting av
       ON av.business_unit_id = bs.business_unit_id
     WHERE av.business_unit_id IS NULL
        OR av.auto_verify_cod_remittance IS NULL
        OR av.auto_verify_cod_remittance NOT IN (0, 1)
        OR av.auto_verify_cod_remittance <> bs.auto_verify_cod_remittance',
    'DO 0'
);
PREPARE stmt_045_verify_av FROM @sql_045_verify_av;
EXECUTE stmt_045_verify_av;
DEALLOCATE PREPARE stmt_045_verify_av;

SET @sql_045_av_abort = IF(
    @unarchived_045_av_cnt > 0,
    "CALL _p_mig_045_preflight('Mig 045 abort: business_settings.auto_verify_cod_remittance archive mismatch before column drop.')",
    'DO 0'
);
PREPARE stmt_045_av_abort FROM @sql_045_av_abort;
EXECUTE stmt_045_av_abort;
DEALLOCATE PREPARE stmt_045_av_abort;
DROP PROCEDURE IF EXISTS _p_mig_045_preflight;

SET @chk_045_bs_av = (
    SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS
    WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'business_settings'
      AND CONSTRAINT_NAME = 'chk_biz_settings_auto_verify_bool' AND CONSTRAINT_TYPE = 'CHECK'
);
SET @sql_drop_045_bs_chk = IF(@chk_045_bs_av > 0, 'ALTER TABLE business_settings DROP CHECK chk_biz_settings_auto_verify_bool', 'DO 0');
PREPARE stmt_drop_045_bs_chk FROM @sql_drop_045_bs_chk;
EXECUTE stmt_drop_045_bs_chk;
DEALLOCATE PREPARE stmt_drop_045_bs_chk;

SET @sql_drop_045_bs_col = IF(@col_045_bs_av > 0, 'ALTER TABLE business_settings DROP COLUMN auto_verify_cod_remittance', 'DO 0');
PREPARE stmt_drop_045_bs_col FROM @sql_drop_045_bs_col;
EXECUTE stmt_drop_045_bs_col;
DEALLOCATE PREPARE stmt_drop_045_bs_col;
