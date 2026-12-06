-- Migration 039: Allow NULL dispatched_at on Legacy Delivery Attempts (Forward Correction)
--
-- Why a forward migration (039) instead of editing Migration 038:
--   Migration 038 may already have been applied in development environments. Editing an
--   already-applied migration breaks migration immutability and cannot be relied upon to rerun.
--   This forward migration safely updates `delivery_attempt.dispatched_at` to NULLABLE so
--   legacy/historical Attempt #1 records with unknown dispatch times never have to fabricate
--   `dispatched_at` from `delivery_failed_at`, while enforcing via CHECK constraint that all
--   retry attempts (Attempt #2-#4) — and all newly created attempts via application validation —
--   always carry a valid non-null UTC `dispatched_at`.
--
-- Data preservation policy:
--   Existing `delivery_attempt` rows are intentionally NOT rewritten here because an automated
--   UPDATE cannot reliably distinguish a genuine same-second dispatch/failure from a legacy
--   038-backfilled row. Existing `failed_at`, `failure_reason`, `outcome`, `attempt_number`,
--   and `courier_employee_id` values remain completely untouched.
--
-- Reversible companion: database/migrations/down/039_delivery_attempt_nullable_legacy_dispatched_at.down.sql

-- 1. Make delivery_attempt.dispatched_at nullable for legacy attempts with unknown dispatch time
SET @col_da_disp_notnull_039 = (
    SELECT COUNT(*)
    FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'delivery_attempt'
      AND COLUMN_NAME = 'dispatched_at'
      AND IS_NULLABLE = 'NO'
);
SET @sql_da_disp_null_039 = IF(
    @col_da_disp_notnull_039 > 0,
    'ALTER TABLE delivery_attempt MODIFY COLUMN dispatched_at DATETIME NULL DEFAULT NULL',
    'DO 0'
);
PREPARE s_da_disp_null_039 FROM @sql_da_disp_null_039;
EXECUTE s_da_disp_null_039;
DEALLOCATE PREPARE s_da_disp_null_039;

-- 2. Enforce at the schema level that retry attempts (#2-#4) always carry a non-null dispatched_at
--    (Attempt #1 may have dispatched_at = NULL strictly for legacy/historical records; all newly
--     created Attempt #1 rows require a valid UTC dispatched_at via DeliveryAttemptService validation).
SET @chk_da_retry_disp_039 = (
    SELECT COUNT(*)
    FROM information_schema.TABLE_CONSTRAINTS
    WHERE CONSTRAINT_SCHEMA = DATABASE()
      AND TABLE_NAME = 'delivery_attempt'
      AND CONSTRAINT_NAME = 'chk_da_retry_dispatched_at'
      AND CONSTRAINT_TYPE = 'CHECK'
);
SET @sql_chk_da_retry_disp_039 = IF(
    @chk_da_retry_disp_039 = 0,
    'ALTER TABLE delivery_attempt ADD CONSTRAINT chk_da_retry_dispatched_at CHECK (attempt_number = 1 OR dispatched_at IS NOT NULL)',
    'DO 0'
);
PREPARE s_chk_da_retry_disp_039 FROM @sql_chk_da_retry_disp_039;
EXECUTE s_chk_da_retry_disp_039;
DEALLOCATE PREPARE s_chk_da_retry_disp_039;
