-- Migration 038: Pet Store Failed-Delivery Attempt Lifecycle, Voiding & Soft UI Removal
-- Forward-only, idempotent MySQL 8.4 migration (preserves all existing orders, payments,
-- reservations, and audit records).
-- Reversible companion: database/migrations/down/038_failed_delivery_attempt_lifecycle.down.sql
--
-- Deliberate scope boundary:
--   When a 4th delivery attempt fails, customer_order.order_status transitions to 'void'.
--   Existing inventory.in_transit / inventory.committed quantities and 'in_transit'
--   inventory_reservation rows are intentionally left untouched so return inspection and
--   inventory reconciliation can be designed separately. Prepaid payment records are
--   likewise preserved without automatic refund.

-- 1. Extend customer_order.order_status ENUM to include 'void'
SET @has_void_enum_038 = (
    SELECT COUNT(*)
    FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'customer_order'
      AND COLUMN_NAME = 'order_status'
      AND COLUMN_TYPE LIKE "%'void'%"
);
SET @sql_void_enum_038 = IF(
    @has_void_enum_038 = 0,
    "ALTER TABLE customer_order MODIFY COLUMN order_status ENUM('pending','confirmed','processing','ready_for_pickup','out_for_delivery','completed','cancelled','delivery_failed','void') NOT NULL DEFAULT 'pending'",
    'DO 0'
);
PREPARE s_void_enum_038 FROM @sql_void_enum_038;
EXECUTE s_void_enum_038;
DEALLOCATE PREPARE s_void_enum_038;

-- 2. Add void & soft interface-removal metadata columns to customer_order (UTC DATETIME)
SET @col_co_voided_at_038 = (
    SELECT COUNT(*)
    FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'customer_order'
      AND COLUMN_NAME = 'voided_at'
);
SET @sql_co_voided_at_038 = IF(
    @col_co_voided_at_038 = 0,
    'ALTER TABLE customer_order ADD COLUMN voided_at DATETIME NULL DEFAULT NULL AFTER rescheduled_date',
    'DO 0'
);
PREPARE s_co_voided_at_038 FROM @sql_co_voided_at_038;
EXECUTE s_co_voided_at_038;
DEALLOCATE PREPARE s_co_voided_at_038;

SET @col_co_voided_user_038 = (
    SELECT COUNT(*)
    FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'customer_order'
      AND COLUMN_NAME = 'voided_by_user_id'
);
SET @sql_co_voided_user_038 = IF(
    @col_co_voided_user_038 = 0,
    'ALTER TABLE customer_order ADD COLUMN voided_by_user_id INT UNSIGNED NULL DEFAULT NULL AFTER voided_at',
    'DO 0'
);
PREPARE s_co_voided_user_038 FROM @sql_co_voided_user_038;
EXECUTE s_co_voided_user_038;
DEALLOCATE PREPARE s_co_voided_user_038;

SET @col_co_voided_emp_038 = (
    SELECT COUNT(*)
    FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'customer_order'
      AND COLUMN_NAME = 'voided_by_employee_id'
);
SET @sql_co_voided_emp_038 = IF(
    @col_co_voided_emp_038 = 0,
    'ALTER TABLE customer_order ADD COLUMN voided_by_employee_id INT UNSIGNED NULL DEFAULT NULL AFTER voided_by_user_id',
    'DO 0'
);
PREPARE s_co_voided_emp_038 FROM @sql_co_voided_emp_038;
EXECUTE s_co_voided_emp_038;
DEALLOCATE PREPARE s_co_voided_emp_038;

SET @col_co_vrem_at_038 = (
    SELECT COUNT(*)
    FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'customer_order'
      AND COLUMN_NAME = 'void_removed_at'
);
SET @sql_co_vrem_at_038 = IF(
    @col_co_vrem_at_038 = 0,
    'ALTER TABLE customer_order ADD COLUMN void_removed_at DATETIME NULL DEFAULT NULL AFTER voided_by_employee_id',
    'DO 0'
);
PREPARE s_co_vrem_at_038 FROM @sql_co_vrem_at_038;
EXECUTE s_co_vrem_at_038;
DEALLOCATE PREPARE s_co_vrem_at_038;

SET @col_co_vrem_user_038 = (
    SELECT COUNT(*)
    FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'customer_order'
      AND COLUMN_NAME = 'void_removed_by_user_id'
);
SET @sql_co_vrem_user_038 = IF(
    @col_co_vrem_user_038 = 0,
    'ALTER TABLE customer_order ADD COLUMN void_removed_by_user_id INT UNSIGNED NULL DEFAULT NULL AFTER void_removed_at',
    'DO 0'
);
PREPARE s_co_vrem_user_038 FROM @sql_co_vrem_user_038;
EXECUTE s_co_vrem_user_038;
DEALLOCATE PREPARE s_co_vrem_user_038;

SET @col_co_vrem_emp_038 = (
    SELECT COUNT(*)
    FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'customer_order'
      AND COLUMN_NAME = 'void_removed_by_employee_id'
);
SET @sql_co_vrem_emp_038 = IF(
    @col_co_vrem_emp_038 = 0,
    'ALTER TABLE customer_order ADD COLUMN void_removed_by_employee_id INT UNSIGNED NULL DEFAULT NULL AFTER void_removed_by_user_id',
    'DO 0'
);
PREPARE s_co_vrem_emp_038 FROM @sql_co_vrem_emp_038;
EXECUTE s_co_vrem_emp_038;
DEALLOCATE PREPARE s_co_vrem_emp_038;

-- 3. Ensure composite unique key (order_id, business_unit_id) exists for unit-safe FK (added in 024)
SET @idx_uk_order_bu_038 = (
    SELECT COUNT(*)
    FROM information_schema.STATISTICS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'customer_order'
      AND INDEX_NAME = 'uk_order_id_bu'
);
SET @sql_uk_order_bu_038 = IF(
    @idx_uk_order_bu_038 = 0,
    'ALTER TABLE customer_order ADD UNIQUE KEY uk_order_id_bu (order_id, business_unit_id)',
    'DO 0'
);
PREPARE s_uk_order_bu_038 FROM @sql_uk_order_bu_038;
EXECUTE s_uk_order_bu_038;
DEALLOCATE PREPARE s_uk_order_bu_038;

-- 4. Index for void suppression and unremoved voided-order listings
SET @idx_co_void_vis_038 = (
    SELECT COUNT(*)
    FROM information_schema.STATISTICS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'customer_order'
      AND INDEX_NAME = 'idx_order_bu_status_void_removed'
);
SET @sql_co_void_vis_038 = IF(
    @idx_co_void_vis_038 = 0,
    'ALTER TABLE customer_order ADD INDEX idx_order_bu_status_void_removed (business_unit_id, order_status, void_removed_at)',
    'DO 0'
);
PREPARE s_co_void_vis_038 FROM @sql_co_void_vis_038;
EXECUTE s_co_void_vis_038;
DEALLOCATE PREPARE s_co_void_vis_038;

-- 5. Foreign keys for void / soft-removal actor columns (ON DELETE RESTRICT preserves audit trail)
SET @fk_co_vuser_038 = (
    SELECT COUNT(*)
    FROM information_schema.TABLE_CONSTRAINTS
    WHERE CONSTRAINT_SCHEMA = DATABASE()
      AND TABLE_NAME = 'customer_order'
      AND CONSTRAINT_NAME = 'fk_order_voided_by_user'
);
SET @sql_fk_co_vuser_038 = IF(
    @fk_co_vuser_038 = 0,
    'ALTER TABLE customer_order ADD CONSTRAINT fk_order_voided_by_user FOREIGN KEY (voided_by_user_id) REFERENCES user_account (user_account_id) ON DELETE RESTRICT',
    'DO 0'
);
PREPARE s_fk_co_vuser_038 FROM @sql_fk_co_vuser_038;
EXECUTE s_fk_co_vuser_038;
DEALLOCATE PREPARE s_fk_co_vuser_038;

SET @fk_co_vemp_038 = (
    SELECT COUNT(*)
    FROM information_schema.TABLE_CONSTRAINTS
    WHERE CONSTRAINT_SCHEMA = DATABASE()
      AND TABLE_NAME = 'customer_order'
      AND CONSTRAINT_NAME = 'fk_order_voided_by_emp'
);
SET @sql_fk_co_vemp_038 = IF(
    @fk_co_vemp_038 = 0,
    'ALTER TABLE customer_order ADD CONSTRAINT fk_order_voided_by_emp FOREIGN KEY (voided_by_employee_id) REFERENCES employee (employee_id) ON DELETE RESTRICT',
    'DO 0'
);
PREPARE s_fk_co_vemp_038 FROM @sql_fk_co_vemp_038;
EXECUTE s_fk_co_vemp_038;
DEALLOCATE PREPARE s_fk_co_vemp_038;

SET @fk_co_ruser_038 = (
    SELECT COUNT(*)
    FROM information_schema.TABLE_CONSTRAINTS
    WHERE CONSTRAINT_SCHEMA = DATABASE()
      AND TABLE_NAME = 'customer_order'
      AND CONSTRAINT_NAME = 'fk_order_void_removed_by_user'
);
SET @sql_fk_co_ruser_038 = IF(
    @fk_co_ruser_038 = 0,
    'ALTER TABLE customer_order ADD CONSTRAINT fk_order_void_removed_by_user FOREIGN KEY (void_removed_by_user_id) REFERENCES user_account (user_account_id) ON DELETE RESTRICT',
    'DO 0'
);
PREPARE s_fk_co_ruser_038 FROM @sql_fk_co_ruser_038;
EXECUTE s_fk_co_ruser_038;
DEALLOCATE PREPARE s_fk_co_ruser_038;

SET @fk_co_remp_038 = (
    SELECT COUNT(*)
    FROM information_schema.TABLE_CONSTRAINTS
    WHERE CONSTRAINT_SCHEMA = DATABASE()
      AND TABLE_NAME = 'customer_order'
      AND CONSTRAINT_NAME = 'fk_order_void_removed_by_emp'
);
SET @sql_fk_co_remp_038 = IF(
    @fk_co_remp_038 = 0,
    'ALTER TABLE customer_order ADD CONSTRAINT fk_order_void_removed_by_emp FOREIGN KEY (void_removed_by_employee_id) REFERENCES employee (employee_id) ON DELETE RESTRICT',
    'DO 0'
);
PREPARE s_fk_co_remp_038 FROM @sql_fk_co_remp_038;
EXECUTE s_fk_co_remp_038;
DEALLOCATE PREPARE s_fk_co_remp_038;

-- 6. CHECK constraints guaranteeing void & soft-removal metadata consistency
SET @chk_co_vts_038 = (
    SELECT COUNT(*)
    FROM information_schema.TABLE_CONSTRAINTS
    WHERE CONSTRAINT_SCHEMA = DATABASE()
      AND TABLE_NAME = 'customer_order'
      AND CONSTRAINT_NAME = 'chk_order_voided_requires_void'
      AND CONSTRAINT_TYPE = 'CHECK'
);
SET @sql_chk_co_vts_038 = IF(
    @chk_co_vts_038 = 0,
    "ALTER TABLE customer_order ADD CONSTRAINT chk_order_voided_requires_void CHECK (voided_at IS NULL OR order_status = 'void')",
    'DO 0'
);
PREPARE s_chk_co_vts_038 FROM @sql_chk_co_vts_038;
EXECUTE s_chk_co_vts_038;
DEALLOCATE PREPARE s_chk_co_vts_038;

SET @chk_co_vrem_038 = (
    SELECT COUNT(*)
    FROM information_schema.TABLE_CONSTRAINTS
    WHERE CONSTRAINT_SCHEMA = DATABASE()
      AND TABLE_NAME = 'customer_order'
      AND CONSTRAINT_NAME = 'chk_order_void_removed_requires_void'
      AND CONSTRAINT_TYPE = 'CHECK'
);
SET @sql_chk_co_vrem_038 = IF(
    @chk_co_vrem_038 = 0,
    "ALTER TABLE customer_order ADD CONSTRAINT chk_order_void_removed_requires_void CHECK (void_removed_at IS NULL OR order_status = 'void')",
    'DO 0'
);
PREPARE s_chk_co_vrem_038 FROM @sql_chk_co_vrem_038;
EXECUTE s_chk_co_vrem_038;
DEALLOCATE PREPARE s_chk_co_vrem_038;

SET @chk_co_vrem_pair_038 = (
    SELECT COUNT(*)
    FROM information_schema.TABLE_CONSTRAINTS
    WHERE CONSTRAINT_SCHEMA = DATABASE()
      AND TABLE_NAME = 'customer_order'
      AND CONSTRAINT_NAME = 'chk_order_void_removed_actor_pair'
      AND CONSTRAINT_TYPE = 'CHECK'
);
SET @sql_chk_co_vrem_pair_038 = IF(
    @chk_co_vrem_pair_038 = 0,
    'ALTER TABLE customer_order ADD CONSTRAINT chk_order_void_removed_actor_pair CHECK ((void_removed_at IS NULL AND void_removed_by_user_id IS NULL AND void_removed_by_employee_id IS NULL) OR (void_removed_at IS NOT NULL AND void_removed_by_user_id IS NOT NULL))',
    'DO 0'
);
PREPARE s_chk_co_vrem_pair_038 FROM @sql_chk_co_vrem_pair_038;
EXECUTE s_chk_co_vrem_pair_038;
DEALLOCATE PREPARE s_chk_co_vrem_pair_038;

-- 7. Create persistent delivery_attempt history table (1 original + up to 3 retries = max 4 attempts)
CREATE TABLE IF NOT EXISTS delivery_attempt (
    attempt_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    order_id INT UNSIGNED NOT NULL,
    business_unit_id INT UNSIGNED NOT NULL,
    attempt_number TINYINT UNSIGNED NOT NULL,
    courier_employee_id INT UNSIGNED NOT NULL,
    dispatched_by_user_id INT UNSIGNED NOT NULL,
    dispatched_at DATETIME NOT NULL,
    outcome ENUM('in_progress', 'completed', 'failed') NOT NULL DEFAULT 'in_progress',
    active_order_id INT UNSIGNED GENERATED ALWAYS AS (IF(outcome = 'in_progress', order_id, NULL)) VIRTUAL,
    failure_reason VARCHAR(255) NULL DEFAULT NULL,
    failed_at DATETIME NULL DEFAULT NULL,
    completed_at DATETIME NULL DEFAULT NULL,
    confirmed_items_match TINYINT(1) NOT NULL DEFAULT 0,
    confirmed_quantities_match TINYINT(1) NOT NULL DEFAULT 0,
    confirmed_no_damage TINYINT(1) NOT NULL DEFAULT 0,
    confirmed_by_employee_id INT UNSIGNED NULL DEFAULT NULL,
    confirmed_at DATETIME NULL DEFAULT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (attempt_id),
    UNIQUE KEY uk_da_order_attempt_num (order_id, attempt_number),
    UNIQUE KEY uk_da_active_order (active_order_id),
    INDEX idx_da_order_outcome (order_id, outcome),
    INDEX idx_da_bu_order (business_unit_id, order_id, attempt_number),
    INDEX idx_da_courier_dispatched (courier_employee_id, dispatched_at),
    CONSTRAINT chk_da_attempt_number_range CHECK (attempt_number BETWEEN 1 AND 4),
    CONSTRAINT chk_da_confirm_booleans CHECK (
        confirmed_items_match IN (0, 1)
        AND confirmed_quantities_match IN (0, 1)
        AND confirmed_no_damage IN (0, 1)
    ),
    CONSTRAINT chk_da_retry_confirmations CHECK (
        attempt_number = 1
        OR (
            confirmed_items_match = 1
            AND confirmed_quantities_match = 1
            AND confirmed_no_damage = 1
            AND confirmed_by_employee_id IS NOT NULL
            AND confirmed_by_employee_id = courier_employee_id
            AND confirmed_at IS NOT NULL
        )
    ),
    CONSTRAINT chk_da_outcome_timestamps CHECK (
        (outcome = 'in_progress' AND failed_at IS NULL AND completed_at IS NULL AND failure_reason IS NULL)
        OR (outcome = 'completed' AND completed_at IS NOT NULL AND failed_at IS NULL AND failure_reason IS NULL)
        OR (outcome = 'failed' AND failed_at IS NOT NULL AND completed_at IS NULL AND failure_reason IS NOT NULL AND CHAR_LENGTH(TRIM(failure_reason)) > 0)
    ),
    CONSTRAINT fk_da_order_bu FOREIGN KEY (order_id, business_unit_id)
        REFERENCES customer_order (order_id, business_unit_id) ON DELETE RESTRICT,
    CONSTRAINT fk_da_bu FOREIGN KEY (business_unit_id)
        REFERENCES business_unit (business_unit_id) ON DELETE RESTRICT,
    CONSTRAINT fk_da_courier_emp FOREIGN KEY (courier_employee_id)
        REFERENCES employee (employee_id) ON DELETE RESTRICT,
    CONSTRAINT fk_da_dispatched_user FOREIGN KEY (dispatched_by_user_id)
        REFERENCES user_account (user_account_id) ON DELETE RESTRICT,
    CONSTRAINT fk_da_confirmed_emp FOREIGN KEY (confirmed_by_employee_id)
        REFERENCES employee (employee_id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

-- 8. Idempotent backfill of Attempt #1 for pre-existing in-flight/failed delivery orders
--    so orders already out_for_delivery or delivery_failed at upgrade time remain operable.
INSERT INTO delivery_attempt (
    order_id,
    business_unit_id,
    attempt_number,
    courier_employee_id,
    dispatched_by_user_id,
    dispatched_at,
    outcome,
    failure_reason,
    failed_at,
    completed_at,
    confirmed_items_match,
    confirmed_quantities_match,
    confirmed_no_damage,
    confirmed_by_employee_id,
    confirmed_at
)
SELECT
    co.order_id,
    co.business_unit_id,
    1 AS attempt_number,
    co.delivery_employee_id,
    e.user_account_id,
    COALESCE(co.updated_at, co.order_date) AS dispatched_at,
    'in_progress' AS outcome,
    NULL AS failure_reason,
    NULL AS failed_at,
    NULL AS completed_at,
    0,
    0,
    0,
    NULL,
    NULL
FROM customer_order co
JOIN employee e ON e.employee_id = co.delivery_employee_id
WHERE co.fulfillment_method = 'delivery'
  AND co.order_status = 'out_for_delivery'
  AND co.delivery_employee_id IS NOT NULL
  AND NOT EXISTS (
      SELECT 1 FROM delivery_attempt da WHERE da.order_id = co.order_id
  );

INSERT INTO delivery_attempt (
    order_id,
    business_unit_id,
    attempt_number,
    courier_employee_id,
    dispatched_by_user_id,
    dispatched_at,
    outcome,
    failure_reason,
    failed_at,
    completed_at,
    confirmed_items_match,
    confirmed_quantities_match,
    confirmed_no_damage,
    confirmed_by_employee_id,
    confirmed_at
)
SELECT
    co.order_id,
    co.business_unit_id,
    1 AS attempt_number,
    co.delivery_employee_id,
    e.user_account_id,
    COALESCE(co.delivery_failed_at, co.updated_at, co.order_date) AS dispatched_at,
    'failed' AS outcome,
    COALESCE(NULLIF(TRIM(co.delivery_failure_reason), ''), 'Delivery failure recorded prior to attempt tracking') AS failure_reason,
    COALESCE(co.delivery_failed_at, co.updated_at, co.order_date) AS failed_at,
    NULL AS completed_at,
    0,
    0,
    0,
    NULL,
    NULL
FROM customer_order co
JOIN employee e ON e.employee_id = co.delivery_employee_id
WHERE co.fulfillment_method = 'delivery'
  AND co.order_status = 'delivery_failed'
  AND co.delivery_employee_id IS NOT NULL
  AND NOT EXISTS (
      SELECT 1 FROM delivery_attempt da WHERE da.order_id = co.order_id
  );
