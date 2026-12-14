-- Reversible down migration for 060_customer_address_and_notifications.sql

DROP TABLE IF EXISTS customer_notification;

SET @fk_060 = (SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'customer' AND CONSTRAINT_NAME = 'fk_customer_address_barangay');
SET @sql_060 = IF(@fk_060 > 0, 'ALTER TABLE customer DROP FOREIGN KEY fk_customer_address_barangay', 'DO 0');
PREPARE s_060 FROM @sql_060; EXECUTE s_060; DEALLOCATE PREPARE s_060;

SET @idx_060 = (SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'customer' AND INDEX_NAME = 'idx_customer_address_barangay');
SET @sql_060 = IF(@idx_060 > 0, 'ALTER TABLE customer DROP INDEX idx_customer_address_barangay', 'DO 0');
PREPARE s_060 FROM @sql_060; EXECUTE s_060; DEALLOCATE PREPARE s_060;

SET @col_060 = (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'customer' AND COLUMN_NAME = 'address_unit');
SET @sql_060 = IF(@col_060 > 0, 'ALTER TABLE customer DROP COLUMN address_unit', 'DO 0');
PREPARE s_060 FROM @sql_060; EXECUTE s_060; DEALLOCATE PREPARE s_060;

SET @col_060 = (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'customer' AND COLUMN_NAME = 'address_street');
SET @sql_060 = IF(@col_060 > 0, 'ALTER TABLE customer DROP COLUMN address_street', 'DO 0');
PREPARE s_060 FROM @sql_060; EXECUTE s_060; DEALLOCATE PREPARE s_060;

SET @col_060 = (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'customer' AND COLUMN_NAME = 'address_barangay_name');
SET @sql_060 = IF(@col_060 > 0, 'ALTER TABLE customer DROP COLUMN address_barangay_name', 'DO 0');
PREPARE s_060 FROM @sql_060; EXECUTE s_060; DEALLOCATE PREPARE s_060;

SET @col_060 = (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'customer' AND COLUMN_NAME = 'address_barangay_id');
SET @sql_060 = IF(@col_060 > 0, 'ALTER TABLE customer DROP COLUMN address_barangay_id', 'DO 0');
PREPARE s_060 FROM @sql_060; EXECUTE s_060; DEALLOCATE PREPARE s_060;
