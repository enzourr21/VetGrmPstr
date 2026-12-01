-- Migration 032: Customer Registered & Verified GCash / Maya Wallet Accounts
-- Adds customer-side GCash and Maya mobile registration + verification flags so
-- online wallet checkout can enforce verified accounts on both merchant and customer sides.

SET @col_gcash_mob = (
    SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'customer' AND COLUMN_NAME = 'gcash_mobile'
);
SET @sql_gcash_mob = IF(@col_gcash_mob = 0,
    'ALTER TABLE customer ADD COLUMN gcash_mobile VARCHAR(30) NULL DEFAULT NULL AFTER postal_code',
    'SELECT 1'
);
PREPARE stmt FROM @sql_gcash_mob;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

SET @col_gcash_ver = (
    SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'customer' AND COLUMN_NAME = 'gcash_verified'
);
SET @sql_gcash_ver = IF(@col_gcash_ver = 0,
    'ALTER TABLE customer ADD COLUMN gcash_verified TINYINT(1) NOT NULL DEFAULT 0 AFTER gcash_mobile',
    'SELECT 1'
);
PREPARE stmt FROM @sql_gcash_ver;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

SET @col_maya_mob = (
    SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'customer' AND COLUMN_NAME = 'maya_mobile'
);
SET @sql_maya_mob = IF(@col_maya_mob = 0,
    'ALTER TABLE customer ADD COLUMN maya_mobile VARCHAR(30) NULL DEFAULT NULL AFTER gcash_verified',
    'SELECT 1'
);
PREPARE stmt FROM @sql_maya_mob;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

SET @col_maya_ver = (
    SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'customer' AND COLUMN_NAME = 'maya_verified'
);
SET @sql_maya_ver = IF(@col_maya_ver = 0,
    'ALTER TABLE customer ADD COLUMN maya_verified TINYINT(1) NOT NULL DEFAULT 0 AFTER maya_mobile',
    'SELECT 1'
);
PREPARE stmt FROM @sql_maya_ver;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;
