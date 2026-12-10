-- Down Migration 045: Revert COD Remittance Receipt Acknowledgments
-- Refuses rollback if any new-workflow receipt events or 'received' batches exist so no
-- receipt accountability data can be silently lost. When safe, restores Migration 025
-- columns/constraints/setting, restores archived `business_settings.auto_verify_cod_remittance`
-- values per `business_unit_id` (without inventing rows for units that had none), and restores
-- any archived legacy lifecycle rows back onto `courier_cod_remittance_allocation`.
--
-- Policy for post-archive `business_settings` rows:
--   Once Migration 045 UP drops `auto_verify_cod_remittance`, an unarchived `business_settings`
--   row cannot be distinguished reliably from a pre-045 row whose archive entry was lost.
--   Therefore this down migration fails closed for ALL unarchived `business_settings` rows
--   rather than silently retaining DEFAULT 0. If a legitimate `business_settings` row was
--   created after Migration 045 UP, an operator must explicitly record its intended 0/1 value
--   in `courier_cod_remittance_legacy_auto_verify_setting` (or remove that post-045 row)
--   before re-running rollback.

-- 0. Preflight checks BEFORE any destructive DDL
DROP PROCEDURE IF EXISTS _p_down_045_preflight;
CREATE PROCEDURE _p_down_045_preflight(IN p_msg VARCHAR(128))
SIGNAL SQLSTATE '45000'
    SET MESSAGE_TEXT = p_msg;

SET @cnt_down_045_events = 0;
SET @has_down_045_events_tbl = (
    SELECT COUNT(*) FROM information_schema.TABLES
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'courier_cod_remittance_receipt_event'
);
SET @sql_chk_down_045_events = IF(
    @has_down_045_events_tbl > 0,
    'SELECT COUNT(*) INTO @cnt_down_045_events FROM courier_cod_remittance_receipt_event',
    'DO 0'
);
PREPARE stmt_chk_down_045_events FROM @sql_chk_down_045_events;
EXECUTE stmt_chk_down_045_events;
DEALLOCATE PREPARE stmt_chk_down_045_events;

SET @cnt_down_045_received_hdr = (
    SELECT COUNT(*)
    FROM courier_cod_remittance
    WHERE remittance_status = 'received'
);

SET @msg_down_045 = LEFT(
    CONCAT(
        'Rollback 045 aborted: receipt_events=', @cnt_down_045_events,
        ', received_batches=', @cnt_down_045_received_hdr,
        '. Refusing to drop recorded receipt history.'
    ),
    128
);
SET @sql_abort_down_045 = IF(
    (@cnt_down_045_events + @cnt_down_045_received_hdr) > 0,
    'CALL _p_down_045_preflight(@msg_down_045)',
    'DO 0'
);
PREPARE stmt_abort_down_045 FROM @sql_abort_down_045;
EXECUTE stmt_abort_down_045;
DEALLOCATE PREPARE stmt_abort_down_045;

-- 0.1 Verify auto_verify_cod_remittance archive existence, structure, completeness, and 0/1 value
--     integrity BEFORE any DDL. Fails closed for any unarchived business_settings row (including
--     post-archive rows) so DEFAULT 0 is never silently retained for an unestablished value.
SET @d045_col_bs_av = (
    SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'business_settings' AND COLUMN_NAME = 'auto_verify_cod_remittance'
);
SET @has_down_045_av_archive_tbl = (
    SELECT COUNT(*) FROM information_schema.TABLES
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'courier_cod_remittance_legacy_auto_verify_setting'
);
SET @cnt_down_045_bs_rows = (
    SELECT COUNT(*) FROM business_settings
);
SET @sql_abort_down_045_av_tbl = IF(
    @d045_col_bs_av = 0 AND @cnt_down_045_bs_rows > 0 AND @has_down_045_av_archive_tbl = 0,
    "CALL _p_down_045_preflight('Rollback 045 aborted: auto_verify_cod_remittance archive table missing; refusing to default existing settings to 0.')",
    'DO 0'
);
PREPARE stmt_abort_down_045_av_tbl FROM @sql_abort_down_045_av_tbl;
EXECUTE stmt_abort_down_045_av_tbl;
DEALLOCATE PREPARE stmt_abort_down_045_av_tbl;

-- Validate structural assumptions of existing archive table before querying it
SET @d045_av_arch_pk_ok = (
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
SET @d045_av_arch_val_col_ok = (
    SELECT COUNT(*)
    FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'courier_cod_remittance_legacy_auto_verify_setting'
      AND COLUMN_NAME = 'auto_verify_cod_remittance'
      AND LOWER(DATA_TYPE) = 'tinyint'
      AND IS_NULLABLE = 'NO'
);
SET @sql_abort_down_045_av_struct = IF(
    @has_down_045_av_archive_tbl > 0 AND (@d045_av_arch_pk_ok = 0 OR @d045_av_arch_val_col_ok = 0),
    "CALL _p_down_045_preflight('Rollback 045 aborted: auto_verify_cod_remittance archive table schema is invalid.')",
    'DO 0'
);
PREPARE stmt_abort_down_045_av_struct FROM @sql_abort_down_045_av_struct;
EXECUTE stmt_abort_down_045_av_struct;
DEALLOCATE PREPARE stmt_abort_down_045_av_struct;

-- Check completeness (every existing business_settings row must have an archived value;
-- legitimate post-archive rows must be explicitly seeded into the archive before rollback)
SET @cnt_down_045_av_missing = 0;
SET @sql_chk_down_045_av_missing = IF(
    @has_down_045_av_archive_tbl > 0,
    'SELECT COUNT(*) INTO @cnt_down_045_av_missing
     FROM business_settings bs
     LEFT JOIN courier_cod_remittance_legacy_auto_verify_setting av
       ON av.business_unit_id = bs.business_unit_id
     WHERE av.business_unit_id IS NULL',
    'DO 0'
);
PREPARE stmt_chk_down_045_av_missing FROM @sql_chk_down_045_av_missing;
EXECUTE stmt_chk_down_045_av_missing;
DEALLOCATE PREPARE stmt_chk_down_045_av_missing;

SET @sql_abort_down_045_av_incomp = IF(
    @cnt_down_045_av_missing > 0,
    "CALL _p_down_045_preflight('Rollback 045 aborted: auto_verify_cod_remittance archive is incomplete for existing business_settings rows.')",
    'DO 0'
);
PREPARE stmt_abort_down_045_av_incomp FROM @sql_abort_down_045_av_incomp;
EXECUTE stmt_abort_down_045_av_incomp;
DEALLOCATE PREPARE stmt_abort_down_045_av_incomp;

-- Validate archived 0/1 value integrity before any DDL
SET @cnt_down_045_av_bad_vals = 0;
SET @sql_chk_down_045_av_vals = IF(
    @has_down_045_av_archive_tbl > 0,
    'SELECT COUNT(*) INTO @cnt_down_045_av_bad_vals
     FROM courier_cod_remittance_legacy_auto_verify_setting av
     WHERE av.auto_verify_cod_remittance IS NULL
        OR av.auto_verify_cod_remittance NOT IN (0, 1)',
    'DO 0'
);
PREPARE stmt_chk_down_045_av_vals FROM @sql_chk_down_045_av_vals;
EXECUTE stmt_chk_down_045_av_vals;
DEALLOCATE PREPARE stmt_chk_down_045_av_vals;

SET @sql_abort_down_045_av_vals = IF(
    @cnt_down_045_av_bad_vals > 0,
    "CALL _p_down_045_preflight('Rollback 045 aborted: auto_verify_cod_remittance archive contains invalid 0/1 values.')",
    'DO 0'
);
PREPARE stmt_abort_down_045_av_vals FROM @sql_abort_down_045_av_vals;
EXECUTE stmt_abort_down_045_av_vals;
DEALLOCATE PREPARE stmt_abort_down_045_av_vals;

-- 0.2 Verify legacy lifecycle archive existence, structure, completeness, per-allocation validity,
--     and legacy_batch_status consistency with current remittance headers BEFORE any DDL.
SET @d045_legacy_col_cnt = (
    SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'courier_cod_remittance_allocation'
      AND COLUMN_NAME IN (
          'handover_status', 'completed_by_employee_id', 'completed_at',
          'verification_status', 'verified_by_employee_id', 'verified_at', 'verification_mode'
      )
);
SET @has_down_045_archive_tbl = (
    SELECT COUNT(*) FROM information_schema.TABLES
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'courier_cod_remittance_legacy_lifecycle'
);
SET @has_down_045_manifest_tbl = (
    SELECT COUNT(*) FROM information_schema.TABLES
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'courier_cod_remittance_legacy_lifecycle_manifest'
);
SET @cnt_down_045_all_allocs = (
    SELECT COUNT(*) FROM courier_cod_remittance_allocation
);
SET @sql_abort_down_045_leg_tbl = IF(
    @d045_legacy_col_cnt < 7 AND @cnt_down_045_all_allocs > 0 AND @has_down_045_archive_tbl = 0,
    "CALL _p_down_045_preflight('Rollback 045 aborted: legacy lifecycle archive table missing for existing allocations.')",
    'DO 0'
);
PREPARE stmt_abort_down_045_leg_tbl FROM @sql_abort_down_045_leg_tbl;
EXECUTE stmt_abort_down_045_leg_tbl;
DEALLOCATE PREPARE stmt_abort_down_045_leg_tbl;

-- Reject missing archival manifest when legacy columns are absent/partial and allocations exist
-- (required to independently verify completeness, including non-default allocations under 'submitted' batches)
SET @sql_abort_down_045_man_tbl = IF(
    @d045_legacy_col_cnt < 7 AND @cnt_down_045_all_allocs > 0 AND @has_down_045_manifest_tbl = 0,
    "CALL _p_down_045_preflight('Rollback 045 aborted: legacy lifecycle manifest table missing for existing allocations.')",
    'DO 0'
);
PREPARE stmt_abort_down_045_man_tbl FROM @sql_abort_down_045_man_tbl;
EXECUTE stmt_abort_down_045_man_tbl;
DEALLOCATE PREPARE stmt_abort_down_045_man_tbl;

-- Validate required archive and manifest columns exist before querying them
SET @d045_leg_arch_cols_ok = (
    SELECT COUNT(*)
    FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'courier_cod_remittance_legacy_lifecycle'
      AND COLUMN_NAME IN (
          'allocation_id', 'remittance_id', 'business_unit_id', 'legacy_batch_status',
          'legacy_handover_status', 'legacy_completed_by_employee_id', 'legacy_completed_at',
          'legacy_verification_status', 'legacy_verified_by_employee_id', 'legacy_verified_at',
          'legacy_verification_mode', 'is_historically_closed'
      )
);
SET @sql_abort_down_045_leg_struct = IF(
    @has_down_045_archive_tbl > 0 AND @d045_leg_arch_cols_ok < 12,
    "CALL _p_down_045_preflight('Rollback 045 aborted: legacy lifecycle archive table schema is invalid.')",
    'DO 0'
);
PREPARE stmt_abort_down_045_leg_struct FROM @sql_abort_down_045_leg_struct;
EXECUTE stmt_abort_down_045_leg_struct;
DEALLOCATE PREPARE stmt_abort_down_045_leg_struct;

SET @d045_man_cols_ok = (
    SELECT COUNT(*)
    FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'courier_cod_remittance_legacy_lifecycle_manifest'
      AND COLUMN_NAME IN ('allocation_id', 'remittance_id', 'business_unit_id', 'expected_historically_closed')
);
SET @sql_abort_down_045_man_struct = IF(
    @has_down_045_manifest_tbl > 0 AND @d045_man_cols_ok < 4,
    "CALL _p_down_045_preflight('Rollback 045 aborted: legacy lifecycle manifest table schema is invalid.')",
    'DO 0'
);
PREPARE stmt_abort_down_045_man_struct FROM @sql_abort_down_045_man_struct;
EXECUTE stmt_abort_down_045_man_struct;
DEALLOCATE PREPARE stmt_abort_down_045_man_struct;

-- Every allocation belonging to a completed/verified/discrepancy batch must have an archive row
SET @cnt_down_045_legacy_missing = 0;
SET @sql_chk_down_045_leg_missing = IF(
    @has_down_045_archive_tbl > 0,
    "SELECT COUNT(*) INTO @cnt_down_045_legacy_missing
     FROM courier_cod_remittance_allocation a
     JOIN courier_cod_remittance r ON r.remittance_id = a.remittance_id
     LEFT JOIN courier_cod_remittance_legacy_lifecycle l ON l.allocation_id = a.allocation_id
     WHERE r.remittance_status IN ('completed', 'verified', 'discrepancy')
       AND l.allocation_id IS NULL",
    'DO 0'
);
PREPARE stmt_chk_down_045_leg_missing FROM @sql_chk_down_045_leg_missing;
EXECUTE stmt_chk_down_045_leg_missing;
DEALLOCATE PREPARE stmt_chk_down_045_leg_missing;

SET @sql_abort_down_045_leg_incomp = IF(
    @cnt_down_045_legacy_missing > 0,
    "CALL _p_down_045_preflight('Rollback 045 aborted: legacy lifecycle archive is incomplete for existing completed/verified/discrepancy batches.')",
    'DO 0'
);
PREPARE stmt_abort_down_045_leg_incomp FROM @sql_abort_down_045_leg_incomp;
EXECUTE stmt_abort_down_045_leg_incomp;
DEALLOCATE PREPARE stmt_abort_down_045_leg_incomp;

-- Independently verify 1-to-1 bidirectional completeness between archival manifest and legacy lifecycle archive
-- (catches missing archived rows even for non-default allocations under 'submitted' batches)
SET @cnt_down_045_man_mismatch = 0;
SET @sql_chk_down_045_man_mismatch = IF(
    @has_down_045_archive_tbl > 0 AND @has_down_045_manifest_tbl > 0,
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
     ) INTO @cnt_down_045_man_mismatch',
    'DO 0'
);
PREPARE stmt_chk_down_045_man_mismatch FROM @sql_chk_down_045_man_mismatch;
EXECUTE stmt_chk_down_045_man_mismatch;
DEALLOCATE PREPARE stmt_chk_down_045_man_mismatch;

SET @sql_abort_down_045_man_mismatch = IF(
    @cnt_down_045_man_mismatch > 0,
    "CALL _p_down_045_preflight('Rollback 045 aborted: legacy lifecycle archive is incomplete or inconsistent with archival manifest.')",
    'DO 0'
);
PREPARE stmt_abort_down_045_man_mismatch FROM @sql_abort_down_045_man_mismatch;
EXECUTE stmt_abort_down_045_man_mismatch;
DEALLOCATE PREPARE stmt_abort_down_045_man_mismatch;

-- Check consistency between archived legacy_batch_status and current remittance headers
SET @cnt_down_045_legacy_hdr_mismatch = 0;
SET @sql_chk_down_045_leg_hdr = IF(
    @has_down_045_archive_tbl > 0,
    'SELECT COUNT(*) INTO @cnt_down_045_legacy_hdr_mismatch
     FROM courier_cod_remittance_legacy_lifecycle l
     LEFT JOIN courier_cod_remittance r ON r.remittance_id = l.remittance_id
     WHERE r.remittance_id IS NULL
        OR l.legacy_batch_status <> r.remittance_status',
    'DO 0'
);
PREPARE stmt_chk_down_045_leg_hdr FROM @sql_chk_down_045_leg_hdr;
EXECUTE stmt_chk_down_045_leg_hdr;
DEALLOCATE PREPARE stmt_chk_down_045_leg_hdr;

SET @sql_abort_down_045_leg_hdr = IF(
    @cnt_down_045_legacy_hdr_mismatch > 0,
    "CALL _p_down_045_preflight('Rollback 045 aborted: archived legacy_batch_status is inconsistent with current remittance header.')",
    'DO 0'
);
PREPARE stmt_abort_down_045_leg_hdr FROM @sql_abort_down_045_leg_hdr;
EXECUTE stmt_abort_down_045_leg_hdr;
DEALLOCATE PREPARE stmt_abort_down_045_leg_hdr;

-- Validate every archived allocation row (parent/unit match, employee FKs, and Migration 025 CHECK tuples)
SET @cnt_down_045_legacy_invalid_rows = 0;
SET @sql_chk_down_045_leg_rows = IF(
    @has_down_045_archive_tbl > 0,
    "SELECT COUNT(*) INTO @cnt_down_045_legacy_invalid_rows
     FROM courier_cod_remittance_legacy_lifecycle l
     LEFT JOIN courier_cod_remittance_allocation a ON a.allocation_id = l.allocation_id
     LEFT JOIN employee ec ON ec.employee_id = l.legacy_completed_by_employee_id
     LEFT JOIN employee ev ON ev.employee_id = l.legacy_verified_by_employee_id
     WHERE a.allocation_id IS NULL
        OR l.remittance_id <> a.remittance_id
        OR l.business_unit_id <> a.business_unit_id
        OR (l.legacy_completed_by_employee_id IS NOT NULL AND ec.employee_id IS NULL)
        OR (l.legacy_verified_by_employee_id IS NOT NULL AND ev.employee_id IS NULL)
        OR NOT (
            (l.legacy_handover_status = 'submitted'
                AND l.legacy_completed_by_employee_id IS NULL
                AND l.legacy_completed_at IS NULL
                AND l.legacy_verification_status = 'pending'
                AND l.legacy_verified_by_employee_id IS NULL
                AND l.legacy_verified_at IS NULL
                AND l.legacy_verification_mode IS NULL)
            OR (l.legacy_handover_status = 'completed'
                AND l.legacy_completed_by_employee_id IS NOT NULL
                AND l.legacy_completed_at IS NOT NULL)
        )
        OR NOT (
            (l.legacy_verification_status = 'pending'
                AND l.legacy_verified_by_employee_id IS NULL
                AND l.legacy_verified_at IS NULL
                AND l.legacy_verification_mode IS NULL)
            OR (l.legacy_verification_status = 'verified'
                AND l.legacy_handover_status = 'completed'
                AND l.legacy_verified_at IS NOT NULL
                AND l.legacy_verification_mode IS NOT NULL)
        )
        OR NOT (
            l.legacy_verification_mode IS NULL
            OR (l.legacy_verification_mode = 'auto_setting' AND l.legacy_verified_by_employee_id IS NULL)
            OR (l.legacy_verification_mode = 'manual' AND l.legacy_verified_by_employee_id IS NOT NULL)
            OR (l.legacy_verification_mode = 'manager_collection'
                AND l.legacy_verified_by_employee_id IS NOT NULL
                AND l.legacy_verified_by_employee_id = l.legacy_completed_by_employee_id)
        )",
    'DO 0'
);
PREPARE stmt_chk_down_045_leg_rows FROM @sql_chk_down_045_leg_rows;
EXECUTE stmt_chk_down_045_leg_rows;
DEALLOCATE PREPARE stmt_chk_down_045_leg_rows;

SET @sql_abort_down_045_leg_rows = IF(
    @cnt_down_045_legacy_invalid_rows > 0,
    "CALL _p_down_045_preflight('Rollback 045 aborted: legacy lifecycle archive contains invalid tuple or orphaned references.')",
    'DO 0'
);
PREPARE stmt_abort_down_045_leg_rows FROM @sql_abort_down_045_leg_rows;
EXECUTE stmt_abort_down_045_leg_rows;
DEALLOCATE PREPARE stmt_abort_down_045_leg_rows;

-- 1. Restore business_settings.auto_verify_cod_remittance, CHECK constraint, and archived values
SET @sql_d045_add_bs_av = IF(
    @d045_col_bs_av = 0,
    'ALTER TABLE business_settings ADD COLUMN auto_verify_cod_remittance TINYINT(1) NOT NULL DEFAULT 0 AFTER delivery_fee',
    'DO 0'
);
PREPARE stmt_d045_add_bs_av FROM @sql_d045_add_bs_av;
EXECUTE stmt_d045_add_bs_av;
DEALLOCATE PREPARE stmt_d045_add_bs_av;

SET @d045_chk_bs_av = (
    SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS
    WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'business_settings'
      AND CONSTRAINT_NAME = 'chk_biz_settings_auto_verify_bool' AND CONSTRAINT_TYPE = 'CHECK'
);
SET @sql_d045_add_bs_chk = IF(
    @d045_chk_bs_av = 0,
    'ALTER TABLE business_settings ADD CONSTRAINT chk_biz_settings_auto_verify_bool CHECK (auto_verify_cod_remittance IN (0, 1))',
    'DO 0'
);
PREPARE stmt_d045_add_bs_chk FROM @sql_d045_add_bs_chk;
EXECUTE stmt_d045_add_bs_chk;
DEALLOCATE PREPARE stmt_d045_add_bs_chk;

-- Restore archived 0/1 values for matching business units only (never invent settings rows for units without one)
SET @has_down_045_av_archive_tbl = (
    SELECT COUNT(*) FROM information_schema.TABLES
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'courier_cod_remittance_legacy_auto_verify_setting'
);
SET @sql_d045_restore_av = IF(
    @has_down_045_av_archive_tbl > 0,
    'UPDATE business_settings bs
     JOIN courier_cod_remittance_legacy_auto_verify_setting av
       ON av.business_unit_id = bs.business_unit_id
     SET bs.auto_verify_cod_remittance = av.auto_verify_cod_remittance',
    'DO 0'
);
PREPARE stmt_d045_restore_av FROM @sql_d045_restore_av;
EXECUTE stmt_d045_restore_av;
DEALLOCATE PREPARE stmt_d045_restore_av;

-- Verify every existing business_settings row has an archived entry matching its restored 0/1 value before allowing archive drop
SET @bad_down_045_av_restore = 0;
SET @sql_d045_verify_av_restore = IF(
    @has_down_045_av_archive_tbl > 0,
    'SELECT COUNT(*) INTO @bad_down_045_av_restore
     FROM business_settings bs
     LEFT JOIN courier_cod_remittance_legacy_auto_verify_setting av
       ON av.business_unit_id = bs.business_unit_id
     WHERE av.business_unit_id IS NULL
        OR av.auto_verify_cod_remittance IS NULL
        OR av.auto_verify_cod_remittance NOT IN (0, 1)
        OR bs.auto_verify_cod_remittance IS NULL
        OR bs.auto_verify_cod_remittance <> av.auto_verify_cod_remittance',
    'DO 0'
);
PREPARE stmt_d045_verify_av_restore FROM @sql_d045_verify_av_restore;
EXECUTE stmt_d045_verify_av_restore;
DEALLOCATE PREPARE stmt_d045_verify_av_restore;

SET @sql_d045_abort_av_restore = IF(
    @bad_down_045_av_restore > 0,
    "CALL _p_down_045_preflight('Rollback 045 aborted: failed to restore archived auto_verify_cod_remittance values.')",
    'DO 0'
);
PREPARE stmt_d045_abort_av_restore FROM @sql_d045_abort_av_restore;
EXECUTE stmt_d045_abort_av_restore;
DEALLOCATE PREPARE stmt_d045_abort_av_restore;

-- 2. Restore Migration 025 lifecycle columns on courier_cod_remittance_allocation
SET @d045_hs = (
    SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'courier_cod_remittance_allocation' AND COLUMN_NAME = 'handover_status'
);
SET @sql_d045_hs = IF(
    @d045_hs = 0,
    "ALTER TABLE courier_cod_remittance_allocation ADD COLUMN handover_status ENUM('submitted','completed') NOT NULL DEFAULT 'submitted' AFTER allocation_status",
    'DO 0'
);
PREPARE stmt_d045_hs FROM @sql_d045_hs;
EXECUTE stmt_d045_hs;
DEALLOCATE PREPARE stmt_d045_hs;

SET @d045_cbe = (
    SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'courier_cod_remittance_allocation' AND COLUMN_NAME = 'completed_by_employee_id'
);
SET @sql_d045_cbe = IF(
    @d045_cbe = 0,
    'ALTER TABLE courier_cod_remittance_allocation ADD COLUMN completed_by_employee_id INT UNSIGNED NULL DEFAULT NULL AFTER handover_status',
    'DO 0'
);
PREPARE stmt_d045_cbe FROM @sql_d045_cbe;
EXECUTE stmt_d045_cbe;
DEALLOCATE PREPARE stmt_d045_cbe;

SET @d045_ca = (
    SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'courier_cod_remittance_allocation' AND COLUMN_NAME = 'completed_at'
);
SET @sql_d045_ca = IF(
    @d045_ca = 0,
    'ALTER TABLE courier_cod_remittance_allocation ADD COLUMN completed_at DATETIME NULL DEFAULT NULL AFTER completed_by_employee_id',
    'DO 0'
);
PREPARE stmt_d045_ca FROM @sql_d045_ca;
EXECUTE stmt_d045_ca;
DEALLOCATE PREPARE stmt_d045_ca;

SET @d045_vs = (
    SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'courier_cod_remittance_allocation' AND COLUMN_NAME = 'verification_status'
);
SET @sql_d045_vs = IF(
    @d045_vs = 0,
    "ALTER TABLE courier_cod_remittance_allocation ADD COLUMN verification_status ENUM('pending','verified') NOT NULL DEFAULT 'pending' AFTER completed_at",
    'DO 0'
);
PREPARE stmt_d045_vs FROM @sql_d045_vs;
EXECUTE stmt_d045_vs;
DEALLOCATE PREPARE stmt_d045_vs;

SET @d045_vbe = (
    SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'courier_cod_remittance_allocation' AND COLUMN_NAME = 'verified_by_employee_id'
);
SET @sql_d045_vbe = IF(
    @d045_vbe = 0,
    'ALTER TABLE courier_cod_remittance_allocation ADD COLUMN verified_by_employee_id INT UNSIGNED NULL DEFAULT NULL AFTER verification_status',
    'DO 0'
);
PREPARE stmt_d045_vbe FROM @sql_d045_vbe;
EXECUTE stmt_d045_vbe;
DEALLOCATE PREPARE stmt_d045_vbe;

SET @d045_va = (
    SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'courier_cod_remittance_allocation' AND COLUMN_NAME = 'verified_at'
);
SET @sql_d045_va = IF(
    @d045_va = 0,
    'ALTER TABLE courier_cod_remittance_allocation ADD COLUMN verified_at DATETIME NULL DEFAULT NULL AFTER verified_by_employee_id',
    'DO 0'
);
PREPARE stmt_d045_va FROM @sql_d045_va;
EXECUTE stmt_d045_va;
DEALLOCATE PREPARE stmt_d045_va;

SET @d045_vm = (
    SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'courier_cod_remittance_allocation' AND COLUMN_NAME = 'verification_mode'
);
SET @sql_d045_vm = IF(
    @d045_vm = 0,
    "ALTER TABLE courier_cod_remittance_allocation ADD COLUMN verification_mode ENUM('manual','auto_setting','manager_collection') NULL DEFAULT NULL AFTER verified_at",
    'DO 0'
);
PREPARE stmt_d045_vm FROM @sql_d045_vm;
EXECUTE stmt_d045_vm;
DEALLOCATE PREPARE stmt_d045_vm;

-- 3. Restore archived legacy lifecycle rows back onto courier_cod_remittance_allocation
SET @has_down_045_archive_tbl = (
    SELECT COUNT(*) FROM information_schema.TABLES
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'courier_cod_remittance_legacy_lifecycle'
);
SET @sql_d045_restore_legacy = IF(
    @has_down_045_archive_tbl > 0,
    'UPDATE courier_cod_remittance_allocation a
     JOIN courier_cod_remittance_legacy_lifecycle l ON l.allocation_id = a.allocation_id
     SET a.handover_status = l.legacy_handover_status,
         a.completed_by_employee_id = l.legacy_completed_by_employee_id,
         a.completed_at = l.legacy_completed_at,
         a.verification_status = l.legacy_verification_status,
         a.verified_by_employee_id = l.legacy_verified_by_employee_id,
         a.verified_at = l.legacy_verified_at,
         a.verification_mode = l.legacy_verification_mode',
    'DO 0'
);
PREPARE stmt_d045_restore_legacy FROM @sql_d045_restore_legacy;
EXECUTE stmt_d045_restore_legacy;
DEALLOCATE PREPARE stmt_d045_restore_legacy;

-- Verify every archived legacy lifecycle row matches its restored allocation columns before dropping archive
SET @bad_down_045_legacy_restore = 0;
SET @sql_d045_verify_legacy_restore = IF(
    @has_down_045_archive_tbl > 0,
    'SELECT COUNT(*) INTO @bad_down_045_legacy_restore
     FROM courier_cod_remittance_legacy_lifecycle l
     LEFT JOIN courier_cod_remittance_allocation a ON a.allocation_id = l.allocation_id
     WHERE a.allocation_id IS NULL
        OR a.handover_status <> l.legacy_handover_status
        OR NOT (a.completed_by_employee_id <=> l.legacy_completed_by_employee_id)
        OR NOT (a.completed_at <=> l.legacy_completed_at)
        OR a.verification_status <> l.legacy_verification_status
        OR NOT (a.verified_by_employee_id <=> l.legacy_verified_by_employee_id)
        OR NOT (a.verified_at <=> l.legacy_verified_at)
        OR NOT (a.verification_mode <=> l.legacy_verification_mode)',
    'DO 0'
);
PREPARE stmt_d045_verify_legacy_restore FROM @sql_d045_verify_legacy_restore;
EXECUTE stmt_d045_verify_legacy_restore;
DEALLOCATE PREPARE stmt_d045_verify_legacy_restore;

SET @sql_d045_abort_legacy_restore = IF(
    @bad_down_045_legacy_restore > 0,
    "CALL _p_down_045_preflight('Rollback 045 aborted: failed to restore archived legacy lifecycle rows.')",
    'DO 0'
);
PREPARE stmt_d045_abort_legacy_restore FROM @sql_d045_abort_legacy_restore;
EXECUTE stmt_d045_abort_legacy_restore;
DEALLOCATE PREPARE stmt_d045_abort_legacy_restore;
DROP PROCEDURE IF EXISTS _p_down_045_preflight;

-- 4. Restore Migration 025 indexes, foreign keys, and CHECK constraints on courier_cod_remittance_allocation
SET @d045_idx_lc = (
    SELECT COUNT(*) FROM information_schema.STATISTICS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'courier_cod_remittance_allocation' AND INDEX_NAME = 'idx_cod_alloc_remit_lifecycle'
);
SET @sql_d045_idx_lc = IF(@d045_idx_lc = 0, 'ALTER TABLE courier_cod_remittance_allocation ADD INDEX idx_cod_alloc_remit_lifecycle (remittance_id, allocation_status, handover_status, verification_status)', 'DO 0');
PREPARE stmt_d045_idx_lc FROM @sql_d045_idx_lc;
EXECUTE stmt_d045_idx_lc;
DEALLOCATE PREPARE stmt_d045_idx_lc;

SET @d045_idx_cbe = (
    SELECT COUNT(*) FROM information_schema.STATISTICS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'courier_cod_remittance_allocation' AND INDEX_NAME = 'idx_cod_alloc_completed_emp'
);
SET @sql_d045_idx_cbe = IF(@d045_idx_cbe = 0, 'ALTER TABLE courier_cod_remittance_allocation ADD INDEX idx_cod_alloc_completed_emp (completed_by_employee_id)', 'DO 0');
PREPARE stmt_d045_idx_cbe FROM @sql_d045_idx_cbe;
EXECUTE stmt_d045_idx_cbe;
DEALLOCATE PREPARE stmt_d045_idx_cbe;

SET @d045_idx_vbe = (
    SELECT COUNT(*) FROM information_schema.STATISTICS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'courier_cod_remittance_allocation' AND INDEX_NAME = 'idx_cod_alloc_verified_emp'
);
SET @sql_d045_idx_vbe = IF(@d045_idx_vbe = 0, 'ALTER TABLE courier_cod_remittance_allocation ADD INDEX idx_cod_alloc_verified_emp (verified_by_employee_id)', 'DO 0');
PREPARE stmt_d045_idx_vbe FROM @sql_d045_idx_vbe;
EXECUTE stmt_d045_idx_vbe;
DEALLOCATE PREPARE stmt_d045_idx_vbe;

SET @d045_fk_cbe = (
    SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS
    WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'courier_cod_remittance_allocation' AND CONSTRAINT_NAME = 'fk_cod_alloc_completed_emp' AND CONSTRAINT_TYPE = 'FOREIGN KEY'
);
SET @sql_d045_fk_cbe = IF(@d045_fk_cbe = 0, 'ALTER TABLE courier_cod_remittance_allocation ADD CONSTRAINT fk_cod_alloc_completed_emp FOREIGN KEY (completed_by_employee_id) REFERENCES employee(employee_id)', 'DO 0');
PREPARE stmt_d045_fk_cbe FROM @sql_d045_fk_cbe;
EXECUTE stmt_d045_fk_cbe;
DEALLOCATE PREPARE stmt_d045_fk_cbe;

SET @d045_fk_vbe = (
    SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS
    WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'courier_cod_remittance_allocation' AND CONSTRAINT_NAME = 'fk_cod_alloc_verified_emp' AND CONSTRAINT_TYPE = 'FOREIGN KEY'
);
SET @sql_d045_fk_vbe = IF(@d045_fk_vbe = 0, 'ALTER TABLE courier_cod_remittance_allocation ADD CONSTRAINT fk_cod_alloc_verified_emp FOREIGN KEY (verified_by_employee_id) REFERENCES employee(employee_id)', 'DO 0');
PREPARE stmt_d045_fk_vbe FROM @sql_d045_fk_vbe;
EXECUTE stmt_d045_fk_vbe;
DEALLOCATE PREPARE stmt_d045_fk_vbe;

SET @d045_chk_ht = (
    SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS
    WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'courier_cod_remittance_allocation' AND CONSTRAINT_NAME = 'chk_cod_alloc_handover_tuple' AND CONSTRAINT_TYPE = 'CHECK'
);
SET @sql_d045_chk_ht = IF(@d045_chk_ht = 0, "ALTER TABLE courier_cod_remittance_allocation ADD CONSTRAINT chk_cod_alloc_handover_tuple CHECK ((handover_status = 'submitted' AND completed_by_employee_id IS NULL AND completed_at IS NULL AND verification_status = 'pending' AND verified_by_employee_id IS NULL AND verified_at IS NULL AND verification_mode IS NULL) OR (handover_status = 'completed' AND completed_by_employee_id IS NOT NULL AND completed_at IS NOT NULL))", 'DO 0');
PREPARE stmt_d045_chk_ht FROM @sql_d045_chk_ht;
EXECUTE stmt_d045_chk_ht;
DEALLOCATE PREPARE stmt_d045_chk_ht;

SET @d045_chk_vt = (
    SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS
    WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'courier_cod_remittance_allocation' AND CONSTRAINT_NAME = 'chk_cod_alloc_verification_tuple' AND CONSTRAINT_TYPE = 'CHECK'
);
SET @sql_d045_chk_vt = IF(@d045_chk_vt = 0, "ALTER TABLE courier_cod_remittance_allocation ADD CONSTRAINT chk_cod_alloc_verification_tuple CHECK ((verification_status = 'pending' AND verified_by_employee_id IS NULL AND verified_at IS NULL AND verification_mode IS NULL) OR (verification_status = 'verified' AND handover_status = 'completed' AND verified_at IS NOT NULL AND verification_mode IS NOT NULL))", 'DO 0');
PREPARE stmt_d045_chk_vt FROM @sql_d045_chk_vt;
EXECUTE stmt_d045_chk_vt;
DEALLOCATE PREPARE stmt_d045_chk_vt;

SET @d045_chk_vma = (
    SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS
    WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'courier_cod_remittance_allocation' AND CONSTRAINT_NAME = 'chk_cod_alloc_verification_mode_actor' AND CONSTRAINT_TYPE = 'CHECK'
);
SET @sql_d045_chk_vma = IF(@d045_chk_vma = 0, "ALTER TABLE courier_cod_remittance_allocation ADD CONSTRAINT chk_cod_alloc_verification_mode_actor CHECK (verification_mode IS NULL OR (verification_mode = 'auto_setting' AND verified_by_employee_id IS NULL) OR (verification_mode = 'manual' AND verified_by_employee_id IS NOT NULL) OR (verification_mode = 'manager_collection' AND verified_by_employee_id IS NOT NULL AND verified_by_employee_id = completed_by_employee_id))", 'DO 0');
PREPARE stmt_d045_chk_vma FROM @sql_d045_chk_vma;
EXECUTE stmt_d045_chk_vma;
DEALLOCATE PREPARE stmt_d045_chk_vma;

-- 5. Restore courier_cod_remittance header CHECK constraint and ENUM
SET @d045_chk_hdr = (
    SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS
    WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'courier_cod_remittance' AND CONSTRAINT_NAME = 'chk_cod_remit_header_verified_tuple' AND CONSTRAINT_TYPE = 'CHECK'
);
SET @sql_d045_drop_hdr = IF(@d045_chk_hdr > 0, 'ALTER TABLE courier_cod_remittance DROP CHECK chk_cod_remit_header_verified_tuple', 'DO 0');
PREPARE stmt_d045_drop_hdr FROM @sql_d045_drop_hdr;
EXECUTE stmt_d045_drop_hdr;
DEALLOCATE PREPARE stmt_d045_drop_hdr;

SET @d045_has_received_enum = (
    SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'courier_cod_remittance'
      AND COLUMN_NAME = 'remittance_status'
      AND COLUMN_TYPE LIKE "%'received'%"
);
SET @sql_d045_restore_enum = IF(
    @d045_has_received_enum > 0,
    "ALTER TABLE courier_cod_remittance MODIFY COLUMN remittance_status ENUM('submitted','completed','verified','discrepancy','cancelled') NOT NULL DEFAULT 'submitted'",
    'DO 0'
);
PREPARE stmt_d045_restore_enum FROM @sql_d045_restore_enum;
EXECUTE stmt_d045_restore_enum;
DEALLOCATE PREPARE stmt_d045_restore_enum;

ALTER TABLE courier_cod_remittance
    ADD CONSTRAINT chk_cod_remit_header_verified_tuple
    CHECK (
        (remittance_status IN ('submitted','completed')
            AND verified_total IS NULL
            AND verified_by_employee_id IS NULL
            AND verified_at IS NULL)
        OR (remittance_status = 'verified'
            AND verified_total IS NOT NULL
            AND verified_total = expected_total
            AND verified_at IS NOT NULL)
        OR remittance_status IN ('discrepancy','cancelled')
    );

-- 6. Drop receipt-event table, composite allocation unique key, and temporary archive tables
--    (executed only after both auto_verify and legacy lifecycle restorations succeeded)
DROP TABLE IF EXISTS courier_cod_remittance_receipt_event;

SET @d045_uk_alloc_irb = (
    SELECT COUNT(*) FROM information_schema.STATISTICS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'courier_cod_remittance_allocation' AND INDEX_NAME = 'uk_cod_alloc_id_remit_bu'
);
SET @sql_d045_drop_uk_irb = IF(@d045_uk_alloc_irb > 0, 'ALTER TABLE courier_cod_remittance_allocation DROP INDEX uk_cod_alloc_id_remit_bu', 'DO 0');
PREPARE stmt_d045_drop_uk_irb FROM @sql_d045_drop_uk_irb;
EXECUTE stmt_d045_drop_uk_irb;
DEALLOCATE PREPARE stmt_d045_drop_uk_irb;

DROP TABLE IF EXISTS courier_cod_remittance_legacy_lifecycle_manifest;
DROP TABLE IF EXISTS courier_cod_remittance_legacy_lifecycle;
DROP TABLE IF EXISTS courier_cod_remittance_legacy_auto_verify_setting;
