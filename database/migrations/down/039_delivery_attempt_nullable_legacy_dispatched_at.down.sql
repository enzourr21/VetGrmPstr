-- Manual rollback companion for Migration 039 (MySQL 8.4 compatible)
-- Drops chk_da_retry_dispatched_at and reverts delivery_attempt.dispatched_at to NOT NULL
-- ONLY if no legacy rows currently store dispatched_at IS NULL (never fabricates timestamps).

SET @chk_da_retry_disp_039 = (
    SELECT COUNT(*)
    FROM information_schema.TABLE_CONSTRAINTS
    WHERE CONSTRAINT_SCHEMA = DATABASE()
      AND TABLE_NAME = 'delivery_attempt'
      AND CONSTRAINT_NAME = 'chk_da_retry_dispatched_at'
      AND CONSTRAINT_TYPE = 'CHECK'
);
SET @sql_drop_chk_039 = IF(
    @chk_da_retry_disp_039 > 0,
    'ALTER TABLE delivery_attempt DROP CHECK chk_da_retry_dispatched_at',
    'DO 0'
);
PREPARE s_drop_chk_039 FROM @sql_drop_chk_039;
EXECUTE s_drop_chk_039;
DEALLOCATE PREPARE s_drop_chk_039;

SET @null_disp_rows_039 = (
    SELECT COUNT(*)
    FROM delivery_attempt
    WHERE dispatched_at IS NULL
);
SET @col_da_disp_null_039 = (
    SELECT COUNT(*)
    FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'delivery_attempt'
      AND COLUMN_NAME = 'dispatched_at'
      AND IS_NULLABLE = 'YES'
);
SET @sql_revert_disp_039 = IF(
    @col_da_disp_null_039 > 0 AND @null_disp_rows_039 = 0,
    'ALTER TABLE delivery_attempt MODIFY COLUMN dispatched_at DATETIME NOT NULL',
    'DO 0'
);
PREPARE s_revert_disp_039 FROM @sql_revert_disp_039;
EXECUTE s_revert_disp_039;
DEALLOCATE PREPARE s_revert_disp_039;
