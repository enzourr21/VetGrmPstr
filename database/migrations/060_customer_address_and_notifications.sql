-- Migration 060: Customer Structured Zamboanga City Address & Order Cancellation Notifications
-- Forward-only, idempotent MySQL 8.4 migration.
-- Reversible companion: database/migrations/down/060_customer_address_and_notifications.down.sql

SET time_zone = '+00:00';

-- ============================================================================
-- 1. Structured Zamboanga City Address columns on customer
-- ============================================================================
SET @col_060 = (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'customer' AND COLUMN_NAME = 'address_barangay_id');
SET @sql_060 = IF(@col_060 = 0, 'ALTER TABLE customer ADD COLUMN address_barangay_id INT UNSIGNED NULL DEFAULT NULL AFTER postal_code', 'DO 0');
PREPARE s_060 FROM @sql_060; EXECUTE s_060; DEALLOCATE PREPARE s_060;

SET @col_060 = (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'customer' AND COLUMN_NAME = 'address_barangay_name');
SET @sql_060 = IF(@col_060 = 0, 'ALTER TABLE customer ADD COLUMN address_barangay_name VARCHAR(100) NULL DEFAULT NULL AFTER address_barangay_id', 'DO 0');
PREPARE s_060 FROM @sql_060; EXECUTE s_060; DEALLOCATE PREPARE s_060;

SET @col_060 = (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'customer' AND COLUMN_NAME = 'address_street');
SET @sql_060 = IF(@col_060 = 0, 'ALTER TABLE customer ADD COLUMN address_street VARCHAR(255) NULL DEFAULT NULL AFTER address_barangay_name', 'DO 0');
PREPARE s_060 FROM @sql_060; EXECUTE s_060; DEALLOCATE PREPARE s_060;

SET @col_060 = (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'customer' AND COLUMN_NAME = 'address_unit');
SET @sql_060 = IF(@col_060 = 0, 'ALTER TABLE customer ADD COLUMN address_unit VARCHAR(120) NULL DEFAULT NULL AFTER address_street', 'DO 0');
PREPARE s_060 FROM @sql_060; EXECUTE s_060; DEALLOCATE PREPARE s_060;

SET @idx_060 = (SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'customer' AND INDEX_NAME = 'idx_customer_address_barangay');
SET @sql_060 = IF(@idx_060 = 0, 'ALTER TABLE customer ADD INDEX idx_customer_address_barangay (address_barangay_id)', 'DO 0');
PREPARE s_060 FROM @sql_060; EXECUTE s_060; DEALLOCATE PREPARE s_060;

SET @fk_060 = (SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'customer' AND CONSTRAINT_NAME = 'fk_customer_address_barangay');
SET @sql_060 = IF(@fk_060 = 0, 'ALTER TABLE customer ADD CONSTRAINT fk_customer_address_barangay FOREIGN KEY (address_barangay_id) REFERENCES zamboanga_barangay (barangay_id) ON DELETE SET NULL ON UPDATE RESTRICT', 'DO 0');
PREPARE s_060 FROM @sql_060; EXECUTE s_060; DEALLOCATE PREPARE s_060;

-- ============================================================================
-- 2. customer_notification table
-- ============================================================================
CREATE TABLE IF NOT EXISTS customer_notification (
    notification_id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    customer_id INT UNSIGNED NOT NULL,
    order_id INT UNSIGNED NULL DEFAULT NULL,
    business_unit_id INT UNSIGNED NULL DEFAULT NULL,
    type VARCHAR(50) NOT NULL,
    title VARCHAR(150) NOT NULL,
    message TEXT NOT NULL,
    is_read TINYINT(1) NOT NULL DEFAULT 0,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_cn_customer_read_created (customer_id, is_read, created_at),
    INDEX idx_cn_order (order_id),
    CONSTRAINT chk_cn_is_read_bool CHECK (is_read IN (0, 1)),
    CONSTRAINT fk_cn_customer FOREIGN KEY (customer_id) REFERENCES customer (customer_id) ON DELETE CASCADE ON UPDATE RESTRICT,
    CONSTRAINT fk_cn_order FOREIGN KEY (order_id) REFERENCES customer_order (order_id) ON DELETE SET NULL ON UPDATE RESTRICT,
    CONSTRAINT fk_cn_unit FOREIGN KEY (business_unit_id) REFERENCES business_unit (business_unit_id) ON DELETE SET NULL ON UPDATE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
