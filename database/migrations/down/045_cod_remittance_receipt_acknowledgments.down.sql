-- Down Migration 045: Revert COD Remittance Receipt Acknowledgments
-- Refuses rollback if any new-workflow receipt events or 'received' batches exist so no
-- receipt accountability data can be silently lost. When safe, restores Migration 025
-- columns/constraints/setting, restores archived `business_settings.auto_verify_cod_remittance`
-- values per `business_unit_id` (without inventing rows for units that had none), and restores
-- any archived legacy lifecycle rows back onto `courier_cod_remittance_allocation`.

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

-- 1. Restore business_settings.auto_verify_cod_remittance, CHECK constraint, and archived values
SET @d045_col_bs_av = (
    SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'business_settings' AND COLUMN_NAME = 'auto_verify_cod_remittance'
);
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

-- Verify every matching business_settings row matches its archived value before allowing archive drop
SET @bad_down_045_av_restore = 0;
SET @sql_d045_verify_av_restore = IF(
    @has_down_045_av_archive_tbl > 0,
    'SELECT COUNT(*) INTO @bad_down_045_av_restore
     FROM business_settings bs
     JOIN courier_cod_remittance_legacy_auto_verify_setting av
       ON av.business_unit_id = bs.business_unit_id
     WHERE bs.auto_verify_cod_remittance <> av.auto_verify_cod_remittance',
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

DROP TABLE IF EXISTS courier_cod_remittance_legacy_lifecycle;
DROP TABLE IF EXISTS courier_cod_remittance_legacy_auto_verify_setting;
