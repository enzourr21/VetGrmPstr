-- Rollback for Migration 057: Unit-2 Hybrid Receptionist Billing

SET time_zone = '+00:00';

-- 1. service_invoice rollback
SET @fk_057 = (
    SELECT COUNT(*)
    FROM information_schema.TABLE_CONSTRAINTS
    WHERE CONSTRAINT_SCHEMA = DATABASE()
      AND TABLE_NAME = 'service_invoice'
      AND CONSTRAINT_NAME = 'fk_si_billed_by_employee'
);
SET @sql_057 = IF(@fk_057 > 0, 'ALTER TABLE service_invoice DROP FOREIGN KEY fk_si_billed_by_employee', 'DO 0');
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
SET @sql_057 = IF(@idx_057 > 0, 'ALTER TABLE service_invoice DROP INDEX idx_si_billed_by', 'DO 0');
PREPARE s_057 FROM @sql_057;
EXECUTE s_057;
DEALLOCATE PREPARE s_057;

SET @col_057 = (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'service_invoice' AND COLUMN_NAME = 'medications_subtotal');
SET @sql_057 = IF(@col_057 > 0, 'ALTER TABLE service_invoice DROP COLUMN medications_subtotal', 'DO 0');
PREPARE s_057 FROM @sql_057; EXECUTE s_057; DEALLOCATE PREPARE s_057;

SET @col_057 = (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'service_invoice' AND COLUMN_NAME = 'services_subtotal');
SET @sql_057 = IF(@col_057 > 0, 'ALTER TABLE service_invoice DROP COLUMN services_subtotal', 'DO 0');
PREPARE s_057 FROM @sql_057; EXECUTE s_057; DEALLOCATE PREPARE s_057;

SET @col_057 = (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'service_invoice' AND COLUMN_NAME = 'waiver_reason');
SET @sql_057 = IF(@col_057 > 0, 'ALTER TABLE service_invoice DROP COLUMN waiver_reason', 'DO 0');
PREPARE s_057 FROM @sql_057; EXECUTE s_057; DEALLOCATE PREPARE s_057;

SET @col_057 = (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'service_invoice' AND COLUMN_NAME = 'is_waived');
SET @sql_057 = IF(@col_057 > 0, 'ALTER TABLE service_invoice DROP COLUMN is_waived', 'DO 0');
PREPARE s_057 FROM @sql_057; EXECUTE s_057; DEALLOCATE PREPARE s_057;

SET @col_057 = (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'service_invoice' AND COLUMN_NAME = 'billed_by_employee_id');
SET @sql_057 = IF(@col_057 > 0, 'ALTER TABLE service_invoice DROP COLUMN billed_by_employee_id', 'DO 0');
PREPARE s_057 FROM @sql_057; EXECUTE s_057; DEALLOCATE PREPARE s_057;

-- 2. invoice_item rollback
SET @idx_057 = (SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'invoice_item' AND INDEX_NAME = 'idx_ii_invoice_type');
SET @sql_057 = IF(@idx_057 > 0, 'ALTER TABLE invoice_item DROP INDEX idx_ii_invoice_type', 'DO 0');
PREPARE s_057 FROM @sql_057; EXECUTE s_057; DEALLOCATE PREPARE s_057;

SET @fk_057 = (SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'invoice_item' AND CONSTRAINT_NAME = 'fk_ii_service_id');
SET @sql_057 = IF(@fk_057 > 0, 'ALTER TABLE invoice_item DROP FOREIGN KEY fk_ii_service_id', 'DO 0');
PREPARE s_057 FROM @sql_057; EXECUTE s_057; DEALLOCATE PREPARE s_057;

SET @idx_057 = (SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'invoice_item' AND INDEX_NAME = 'idx_ii_service_id');
SET @sql_057 = IF(@idx_057 > 0, 'ALTER TABLE invoice_item DROP INDEX idx_ii_service_id', 'DO 0');
PREPARE s_057 FROM @sql_057; EXECUTE s_057; DEALLOCATE PREPARE s_057;

SET @col_057 = (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'invoice_item' AND COLUMN_NAME = 'line_total');
SET @sql_057 = IF(@col_057 > 0, 'ALTER TABLE invoice_item DROP COLUMN line_total', 'DO 0');
PREPARE s_057 FROM @sql_057; EXECUTE s_057; DEALLOCATE PREPARE s_057;

SET @col_057 = (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'invoice_item' AND COLUMN_NAME = 'description');
SET @sql_057 = IF(@col_057 > 0, 'ALTER TABLE invoice_item DROP COLUMN description', 'DO 0');
PREPARE s_057 FROM @sql_057; EXECUTE s_057; DEALLOCATE PREPARE s_057;

SET @col_057 = (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'invoice_item' AND COLUMN_NAME = 'service_id');
SET @sql_057 = IF(@col_057 > 0, 'ALTER TABLE invoice_item DROP COLUMN service_id', 'DO 0');
PREPARE s_057 FROM @sql_057; EXECUTE s_057; DEALLOCATE PREPARE s_057;

SET @col_057 = (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'invoice_item' AND COLUMN_NAME = 'item_type');
SET @sql_057 = IF(@col_057 > 0, 'ALTER TABLE invoice_item DROP COLUMN item_type', 'DO 0');
PREPARE s_057 FROM @sql_057; EXECUTE s_057; DEALLOCATE PREPARE s_057;
