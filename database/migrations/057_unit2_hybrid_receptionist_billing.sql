-- Migration 057: Unit-2 Hybrid Receptionist Billing (Consultation-Referenced Invoice Builder)
-- Forward-only, idempotent MySQL 8.4 migration.
-- Reversible companion: database/migrations/down/057_unit2_hybrid_receptionist_billing.down.sql
--
-- Changes:
--   1. Extends `invoice_item` for hybrid snapshotted billing (`SERVICE` + `MEDICATION`):
--      - Makes `performed_service_id` nullable (preserving Unit-3 Grooming compatibility)
--      - Adds `item_type` ENUM('SERVICE', 'MEDICATION') NOT NULL DEFAULT 'SERVICE'
--      - Adds `service_id` INT UNSIGNED NULL (FK -> service.service_id)
--      - Adds `description` VARCHAR(255) NOT NULL DEFAULT ''
--      - Adds `line_total` DECIMAL(10,2) NOT NULL DEFAULT 0.00
--   2. Extends `service_invoice` with billing attribution, zero-total waivers, and split subtotals:
--      - `billed_by_employee_id` INT UNSIGNED NULL (FK -> employee.employee_id)
--      - `is_waived` TINYINT(1) NOT NULL DEFAULT 0
--      - `waiver_reason` VARCHAR(255) NULL DEFAULT NULL
--      - `services_subtotal` DECIMAL(10,2) NOT NULL DEFAULT 0.00
--      - `medications_subtotal` DECIMAL(10,2) NOT NULL DEFAULT 0.00
--   3. Backfills `line_total`, `service_id`, `description`, and `services_subtotal` on legacy rows.

SET time_zone = '+00:00';

-- ============================================================================
-- 1. invoice_item updates
-- ============================================================================

-- 1a. Allow performed_service_id to be NULL (Unit-2 hybrid rows do not require performed_service)
SET @ii_ps_nullable_057 = (
    SELECT IS_NULLABLE
    FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'invoice_item'
      AND COLUMN_NAME = 'performed_service_id'
    LIMIT 1
);
SET @sql_057 = IF(
    @ii_ps_nullable_057 = 'NO',
    'ALTER TABLE invoice_item MODIFY COLUMN performed_service_id INT UNSIGNED NULL DEFAULT NULL',
    'DO 0'
);
PREPARE s_057 FROM @sql_057;
EXECUTE s_057;
DEALLOCATE PREPARE s_057;

-- 1b. item_type
SET @col_057 = (
    SELECT COUNT(*)
    FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'invoice_item'
      AND COLUMN_NAME = 'item_type'
);
SET @sql_057 = IF(
    @col_057 = 0,
    "ALTER TABLE invoice_item ADD COLUMN item_type ENUM('SERVICE', 'MEDICATION') NOT NULL DEFAULT 'SERVICE' AFTER invoice_id",
    'DO 0'
);
PREPARE s_057 FROM @sql_057;
EXECUTE s_057;
DEALLOCATE PREPARE s_057;

-- 1c. service_id (nullable FK -> service.service_id)
SET @col_057 = (
    SELECT COUNT(*)
    FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'invoice_item'
      AND COLUMN_NAME = 'service_id'
);
SET @sql_057 = IF(
    @col_057 = 0,
    'ALTER TABLE invoice_item ADD COLUMN service_id INT UNSIGNED NULL DEFAULT NULL AFTER performed_service_id',
    'DO 0'
);
PREPARE s_057 FROM @sql_057;
EXECUTE s_057;
DEALLOCATE PREPARE s_057;

SET @idx_057 = (
    SELECT COUNT(*)
    FROM information_schema.STATISTICS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'invoice_item'
      AND INDEX_NAME = 'idx_ii_service_id'
);
SET @sql_057 = IF(
    @idx_057 = 0,
    'ALTER TABLE invoice_item ADD INDEX idx_ii_service_id (service_id)',
    'DO 0'
);
PREPARE s_057 FROM @sql_057;
EXECUTE s_057;
DEALLOCATE PREPARE s_057;

SET @fk_057 = (
    SELECT COUNT(*)
    FROM information_schema.TABLE_CONSTRAINTS
    WHERE CONSTRAINT_SCHEMA = DATABASE()
      AND TABLE_NAME = 'invoice_item'
      AND CONSTRAINT_NAME = 'fk_ii_service_id'
);
SET @sql_057 = IF(
    @fk_057 = 0,
    'ALTER TABLE invoice_item ADD CONSTRAINT fk_ii_service_id FOREIGN KEY (service_id) REFERENCES service (service_id) ON DELETE RESTRICT ON UPDATE RESTRICT',
    'DO 0'
);
PREPARE s_057 FROM @sql_057;
EXECUTE s_057;
DEALLOCATE PREPARE s_057;

-- 1d. description (default '' preserves Unit-3 Grooming INSERT compatibility)
SET @col_057 = (
    SELECT COUNT(*)
    FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'invoice_item'
      AND COLUMN_NAME = 'description'
);
SET @sql_057 = IF(
    @col_057 = 0,
    "ALTER TABLE invoice_item ADD COLUMN description VARCHAR(255) NOT NULL DEFAULT '' AFTER service_id",
    'DO 0'
);
PREPARE s_057 FROM @sql_057;
EXECUTE s_057;
DEALLOCATE PREPARE s_057;

-- 1e. line_total (server-computed quantity * unit_price; default 0.00 preserves Unit-3 INSERT compatibility)
SET @col_057 = (
    SELECT COUNT(*)
    FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'invoice_item'
      AND COLUMN_NAME = 'line_total'
);
SET @sql_057 = IF(
    @col_057 = 0,
    'ALTER TABLE invoice_item ADD COLUMN line_total DECIMAL(10,2) NOT NULL DEFAULT 0.00 AFTER quantity',
    'DO 0'
);
PREPARE s_057 FROM @sql_057;
EXECUTE s_057;
DEALLOCATE PREPARE s_057;

-- 1f. Composite index for Daily Summary and receipt grouping
SET @idx_057 = (
    SELECT COUNT(*)
    FROM information_schema.STATISTICS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'invoice_item'
      AND INDEX_NAME = 'idx_ii_invoice_type'
);
SET @sql_057 = IF(
    @idx_057 = 0,
    'ALTER TABLE invoice_item ADD INDEX idx_ii_invoice_type (invoice_id, item_type)',
    'DO 0'
);
PREPARE s_057 FROM @sql_057;
EXECUTE s_057;
DEALLOCATE PREPARE s_057;

-- ============================================================================
-- 2. service_invoice updates
-- ============================================================================

-- 2a. billed_by_employee_id (nullable FK -> employee.employee_id)
SET @col_057 = (
    SELECT COUNT(*)
    FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'service_invoice'
      AND COLUMN_NAME = 'billed_by_employee_id'
);
SET @sql_057 = IF(
    @col_057 = 0,
    'ALTER TABLE service_invoice ADD COLUMN billed_by_employee_id INT UNSIGNED NULL DEFAULT NULL AFTER invoice_status',
    'DO 0'
);
PREPARE s_057 FROM @sql_057;
EXECUTE s_057;
DEALLOCATE PREPARE s_057;

SET @idx_057 = (
    SELECT COUNT(*)
    FROM information_schema.STATISTICS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'service_invoice'
      AND INDEX_NAME = 'idx_si_billed_by'
);
SET @sql_057 = IF(
    @idx_057 = 0,
    'ALTER TABLE service_invoice ADD INDEX idx_si_billed_by (billed_by_employee_id)',
    'DO 0'
);
PREPARE s_057 FROM @sql_057;
EXECUTE s_057;
DEALLOCATE PREPARE s_057;

SET @fk_057 = (
    SELECT COUNT(*)
    FROM information_schema.TABLE_CONSTRAINTS
    WHERE CONSTRAINT_SCHEMA = DATABASE()
      AND TABLE_NAME = 'service_invoice'
      AND CONSTRAINT_NAME = 'fk_si_billed_by_employee'
);
SET @sql_057 = IF(
    @fk_057 = 0,
    'ALTER TABLE service_invoice ADD CONSTRAINT fk_si_billed_by_employee FOREIGN KEY (billed_by_employee_id) REFERENCES employee (employee_id) ON DELETE SET NULL ON UPDATE RESTRICT',
    'DO 0'
);
PREPARE s_057 FROM @sql_057;
EXECUTE s_057;
DEALLOCATE PREPARE s_057;

-- 2b. is_waived
SET @col_057 = (
    SELECT COUNT(*)
    FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'service_invoice'
      AND COLUMN_NAME = 'is_waived'
);
SET @sql_057 = IF(
    @col_057 = 0,
    'ALTER TABLE service_invoice ADD COLUMN is_waived TINYINT(1) NOT NULL DEFAULT 0 AFTER billed_by_employee_id',
    'DO 0'
);
PREPARE s_057 FROM @sql_057;
EXECUTE s_057;
DEALLOCATE PREPARE s_057;

-- 2c. waiver_reason
SET @col_057 = (
    SELECT COUNT(*)
    FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'service_invoice'
      AND COLUMN_NAME = 'waiver_reason'
);
SET @sql_057 = IF(
    @col_057 = 0,
    'ALTER TABLE service_invoice ADD COLUMN waiver_reason VARCHAR(255) NULL DEFAULT NULL AFTER is_waived',
    'DO 0'
);
PREPARE s_057 FROM @sql_057;
EXECUTE s_057;
DEALLOCATE PREPARE s_057;

-- 2d. services_subtotal
SET @col_057 = (
    SELECT COUNT(*)
    FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'service_invoice'
      AND COLUMN_NAME = 'services_subtotal'
);
SET @sql_057 = IF(
    @col_057 = 0,
    'ALTER TABLE service_invoice ADD COLUMN services_subtotal DECIMAL(10,2) NOT NULL DEFAULT 0.00 AFTER waiver_reason',
    'DO 0'
);
PREPARE s_057 FROM @sql_057;
EXECUTE s_057;
DEALLOCATE PREPARE s_057;

-- 2e. medications_subtotal
SET @col_057 = (
    SELECT COUNT(*)
    FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'service_invoice'
      AND COLUMN_NAME = 'medications_subtotal'
);
SET @sql_057 = IF(
    @col_057 = 0,
    'ALTER TABLE service_invoice ADD COLUMN medications_subtotal DECIMAL(10,2) NOT NULL DEFAULT 0.00 AFTER services_subtotal',
    'DO 0'
);
PREPARE s_057 FROM @sql_057;
EXECUTE s_057;
DEALLOCATE PREPARE s_057;

-- ============================================================================
-- 3. Idempotent backfill for existing legacy invoice_item & service_invoice rows
-- ============================================================================

UPDATE invoice_item ii
LEFT JOIN performed_service ps ON ps.performed_service_id = ii.performed_service_id
LEFT JOIN service s ON s.service_id = COALESCE(ii.service_id, ps.service_id)
SET
    ii.service_id = COALESCE(ii.service_id, ps.service_id),
    ii.description = IF(ii.description = '' AND s.service_name IS NOT NULL, LEFT(s.service_name, 255), ii.description),
    ii.line_total = ROUND(ii.quantity * ii.unit_price, 2)
WHERE ii.line_total = 0.00 AND (ii.unit_price > 0.00 OR ii.description = '');

UPDATE service_invoice si
SET si.services_subtotal = si.total_amount
WHERE si.services_subtotal = 0.00
  AND si.medications_subtotal = 0.00
  AND si.total_amount > 0.00;
