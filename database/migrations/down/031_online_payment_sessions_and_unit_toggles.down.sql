-- Down migration for 031_online_payment_sessions_and_unit_toggles.sql
-- Fail-closed rollback:
--   Refuses to drop online_payment_session if any completed session rows exist.
--   Drops online_payment_session and the gcash_enabled/maya_enabled columns & CHECK constraints
--   while preserving existing business_settings rows.

DROP PROCEDURE IF EXISTS _p_mig_031_down_guard;
CREATE PROCEDURE _p_mig_031_down_guard(IN p_msg VARCHAR(128))
SIGNAL SQLSTATE '45000'
    SET MESSAGE_TEXT = p_msg;

SET @ops_table_exists_031 = (
    SELECT COUNT(*)
    FROM information_schema.TABLES
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'online_payment_session'
);
SET @ops_completed_cnt_031 = 0;
SET @sql_ops_cnt_031 = IF(
    @ops_table_exists_031 > 0,
    "SELECT COUNT(*) INTO @ops_completed_cnt_031 FROM online_payment_session WHERE session_status = 'completed'",
    'DO 0'
);
PREPARE s_ops_cnt_031 FROM @sql_ops_cnt_031;
EXECUTE s_ops_cnt_031;
DEALLOCATE PREPARE s_ops_cnt_031;

SET @sql_down_guard_031 = IF(
    @ops_completed_cnt_031 > 0,
    "CALL _p_mig_031_down_guard('Abort 031 down: completed online_payment_session rows exist; archive or reconcile before rollback.')",
    'DO 0'
);
PREPARE s_down_guard_031 FROM @sql_down_guard_031;
EXECUTE s_down_guard_031;
DEALLOCATE PREPARE s_down_guard_031;

DROP TABLE IF EXISTS online_payment_session;

SET @chk_bs_maya_031 = (
    SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS
    WHERE CONSTRAINT_SCHEMA = DATABASE()
      AND TABLE_NAME = 'business_settings'
      AND CONSTRAINT_NAME = 'chk_biz_settings_maya_enabled_bool'
      AND CONSTRAINT_TYPE = 'CHECK'
);
SET @sql_drop_chk_maya_031 = IF(
    @chk_bs_maya_031 > 0,
    'ALTER TABLE business_settings DROP CHECK chk_biz_settings_maya_enabled_bool',
    'DO 0'
);
PREPARE s_drop_chk_maya_031 FROM @sql_drop_chk_maya_031;
EXECUTE s_drop_chk_maya_031;
DEALLOCATE PREPARE s_drop_chk_maya_031;

SET @col_bs_maya_031 = (
    SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'business_settings'
      AND COLUMN_NAME = 'maya_enabled'
);
SET @sql_drop_col_maya_031 = IF(
    @col_bs_maya_031 > 0,
    'ALTER TABLE business_settings DROP COLUMN maya_enabled',
    'DO 0'
);
PREPARE s_drop_col_maya_031 FROM @sql_drop_col_maya_031;
EXECUTE s_drop_col_maya_031;
DEALLOCATE PREPARE s_drop_col_maya_031;

SET @chk_bs_gcash_031 = (
    SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS
    WHERE CONSTRAINT_SCHEMA = DATABASE()
      AND TABLE_NAME = 'business_settings'
      AND CONSTRAINT_NAME = 'chk_biz_settings_gcash_enabled_bool'
      AND CONSTRAINT_TYPE = 'CHECK'
);
SET @sql_drop_chk_gcash_031 = IF(
    @chk_bs_gcash_031 > 0,
    'ALTER TABLE business_settings DROP CHECK chk_biz_settings_gcash_enabled_bool',
    'DO 0'
);
PREPARE s_drop_chk_gcash_031 FROM @sql_drop_chk_gcash_031;
EXECUTE s_drop_chk_gcash_031;
DEALLOCATE PREPARE s_drop_chk_gcash_031;

SET @col_bs_gcash_031 = (
    SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'business_settings'
      AND COLUMN_NAME = 'gcash_enabled'
);
SET @sql_drop_col_gcash_031 = IF(
    @col_bs_gcash_031 > 0,
    'ALTER TABLE business_settings DROP COLUMN gcash_enabled',
    'DO 0'
);
PREPARE s_drop_col_gcash_031 FROM @sql_drop_col_gcash_031;
EXECUTE s_drop_col_gcash_031;
DEALLOCATE PREPARE s_drop_col_gcash_031;

DROP PROCEDURE IF EXISTS _p_mig_031_down_guard;
