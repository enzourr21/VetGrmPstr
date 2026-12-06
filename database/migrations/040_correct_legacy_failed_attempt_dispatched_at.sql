-- Migration 040: Correct Fabricated Legacy Attempt #1 dispatched_at Backfilled by Migration 038
--
-- Background:
--   Migration 038 backfilled pre-existing `delivery_failed` orders into `delivery_attempt`
--   (Attempt #1, outcome = 'failed') using `COALESCE(co.delivery_failed_at, co.updated_at, co.order_date)`
--   for both `dispatched_at` and `failed_at`. Migration 039 made `dispatched_at` nullable for
--   legacy attempts and enforced `chk_da_retry_dispatched_at` for retries (#2-#4), without
--   modifying existing rows.
--
-- Conservative provenance-based correction strategy:
--   Only Attempt #1 rows with `outcome = 'failed'` and `dispatched_at = failed_at` are candidates.
--   To avoid corrupting a genuine post-038 same-second dispatch/failure:
--     1. Any order with a post-038 `audit_log` entry for Attempt #1 (`delivery.dispatched` ending
--        in `; attempt:1` or `delivery.failed` containing `; attempt:1;`) is EXCLUDED.
--     2. At least one positive Migration-038 backfill provenance signal is REQUIRED:
--        - Exact Migration-038 fallback reason sentinel
--          ('Delivery failure recorded prior to attempt tracking'), OR
--        - Row was inserted on or before `schema_migrations.applied_at` for Migration 038
--          (when `schema_migrations` exists and records Migration 038), OR
--        - `da.created_at > da.failed_at` (backfilled after the historical failure occurred,
--          which cannot happen for an application-dispatched attempt created before failure), OR
--        - Pre-038 `audit_log` `delivery.failed` entry exists for the order without `; attempt:1;`.
--   Any ambiguous row lacking positive backfill provenance is conservatively left untouched.
--   All other historical fields (`failed_at`, `failure_reason`, `attempt_number`,
--   `courier_employee_id`, `dispatched_by_user_id`, `outcome`, `updated_at`) are preserved intact.
--
-- Rollback note:
--   See database/migrations/down/040_correct_legacy_failed_attempt_dispatched_at.down.sql.
--   Nulling fabricated dispatch timestamps is intentionally irreversible so rollback never
--   re-fabricates false timestamps.

-- 1. Precondition safety (idempotent no-ops when Migration 039 has already been applied)
SET @col_da_disp_notnull_040 = (
    SELECT COUNT(*)
    FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'delivery_attempt'
      AND COLUMN_NAME = 'dispatched_at'
      AND IS_NULLABLE = 'NO'
);
SET @sql_da_disp_null_040 = IF(
    @col_da_disp_notnull_040 > 0,
    'ALTER TABLE delivery_attempt MODIFY COLUMN dispatched_at DATETIME NULL DEFAULT NULL',
    'DO 0'
);
PREPARE s_da_disp_null_040 FROM @sql_da_disp_null_040;
EXECUTE s_da_disp_null_040;
DEALLOCATE PREPARE s_da_disp_null_040;

SET @chk_da_retry_disp_040 = (
    SELECT COUNT(*)
    FROM information_schema.TABLE_CONSTRAINTS
    WHERE CONSTRAINT_SCHEMA = DATABASE()
      AND TABLE_NAME = 'delivery_attempt'
      AND CONSTRAINT_NAME = 'chk_da_retry_dispatched_at'
      AND CONSTRAINT_TYPE = 'CHECK'
);
SET @sql_chk_da_retry_disp_040 = IF(
    @chk_da_retry_disp_040 = 0,
    'ALTER TABLE delivery_attempt ADD CONSTRAINT chk_da_retry_dispatched_at CHECK (attempt_number = 1 OR dispatched_at IS NOT NULL)',
    'DO 0'
);
PREPARE s_chk_da_retry_disp_040 FROM @sql_chk_da_retry_disp_040;
EXECUTE s_chk_da_retry_disp_040;
DEALLOCATE PREPARE s_chk_da_retry_disp_040;

-- 2. Safely resolve Migration 038 applied_at if schema_migrations table exists
SET @has_sm_040 = (
    SELECT COUNT(*)
    FROM information_schema.TABLES
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'schema_migrations'
);
SET @mig038_applied_at_040 = NULL;
SET @sql_sm_040 = IF(
    @has_sm_040 > 0,
    "SELECT MAX(applied_at) INTO @mig038_applied_at_040 FROM schema_migrations WHERE filename = '038_failed_delivery_attempt_lifecycle.sql'",
    'DO 0'
);
PREPARE s_sm_040 FROM @sql_sm_040;
EXECUTE s_sm_040;
DEALLOCATE PREPARE s_sm_040;

-- 3. Null out demonstrably fabricated Migration-038 backfilled dispatched_at on legacy failed Attempt #1 rows
UPDATE delivery_attempt da
SET da.dispatched_at = NULL,
    da.updated_at = da.updated_at
WHERE da.attempt_number = 1
  AND da.outcome = 'failed'
  AND da.dispatched_at IS NOT NULL
  AND da.failed_at IS NOT NULL
  AND da.dispatched_at = da.failed_at
  AND NOT EXISTS (
      SELECT 1
      FROM audit_log al
      WHERE al.target_type = 'customer_order'
        AND al.target_id = da.order_id
        AND (
            (al.action_code = 'delivery.dispatched' AND al.new_value LIKE '%; attempt:1')
            OR (al.action_code = 'delivery.failed' AND al.new_value LIKE '%; attempt:1;%')
        )
  )
  AND (
      da.failure_reason = 'Delivery failure recorded prior to attempt tracking'
      OR (@mig038_applied_at_040 IS NOT NULL AND da.created_at <= @mig038_applied_at_040)
      OR da.created_at > da.failed_at
      OR EXISTS (
          SELECT 1
          FROM audit_log al_leg
          WHERE al_leg.target_type = 'customer_order'
            AND al_leg.target_id = da.order_id
            AND al_leg.action_code = 'delivery.failed'
            AND (al_leg.new_value IS NULL OR al_leg.new_value NOT LIKE '%; attempt:1;%')
      )
  );
