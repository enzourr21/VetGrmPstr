-- Migration 031: Per-unit online payment toggles & temporary online payment sessions
-- Phase 1 foundation for independent simulated GCash and Maya configuration per business unit:
--   - Adds gcash_enabled and maya_enabled (both DEFAULT 0) with boolean CHECK constraints to business_settings.
--   - Ensures all three active business units have a business_settings row without overwriting existing Unit 1 settings.
--   - Creates online_payment_session table for Phase 2/3 temporary simulated/extensible payment sessions.

-- 1. business_settings: add gcash_enabled TINYINT(1) NOT NULL DEFAULT 0
SET @col_bs_gcash_en = (
    SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'business_settings'
      AND COLUMN_NAME = 'gcash_enabled'
);
SET @sql_col_bs_gcash_en = IF(
    @col_bs_gcash_en = 0,
    'ALTER TABLE business_settings ADD COLUMN gcash_enabled TINYINT(1) NOT NULL DEFAULT 0 AFTER gcash_verified',
    'DO 0'
);
PREPARE stmt_col_bs_gcash_en FROM @sql_col_bs_gcash_en;
EXECUTE stmt_col_bs_gcash_en;
DEALLOCATE PREPARE stmt_col_bs_gcash_en;

SET @chk_bs_gcash_en = (
    SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS
    WHERE CONSTRAINT_SCHEMA = DATABASE()
      AND TABLE_NAME = 'business_settings'
      AND CONSTRAINT_NAME = 'chk_biz_settings_gcash_enabled_bool'
      AND CONSTRAINT_TYPE = 'CHECK'
);
SET @sql_chk_bs_gcash_en = IF(
    @chk_bs_gcash_en = 0,
    'ALTER TABLE business_settings ADD CONSTRAINT chk_biz_settings_gcash_enabled_bool CHECK (gcash_enabled IN (0, 1))',
    'DO 0'
);
PREPARE stmt_chk_bs_gcash_en FROM @sql_chk_bs_gcash_en;
EXECUTE stmt_chk_bs_gcash_en;
DEALLOCATE PREPARE stmt_chk_bs_gcash_en;

-- 2. business_settings: add maya_enabled TINYINT(1) NOT NULL DEFAULT 0
SET @col_bs_maya_en = (
    SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'business_settings'
      AND COLUMN_NAME = 'maya_enabled'
);
SET @sql_col_bs_maya_en = IF(
    @col_bs_maya_en = 0,
    'ALTER TABLE business_settings ADD COLUMN maya_enabled TINYINT(1) NOT NULL DEFAULT 0 AFTER maya_verified',
    'DO 0'
);
PREPARE stmt_col_bs_maya_en FROM @sql_col_bs_maya_en;
EXECUTE stmt_col_bs_maya_en;
DEALLOCATE PREPARE stmt_col_bs_maya_en;

SET @chk_bs_maya_en = (
    SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS
    WHERE CONSTRAINT_SCHEMA = DATABASE()
      AND TABLE_NAME = 'business_settings'
      AND CONSTRAINT_NAME = 'chk_biz_settings_maya_enabled_bool'
      AND CONSTRAINT_TYPE = 'CHECK'
);
SET @sql_chk_bs_maya_en = IF(
    @chk_bs_maya_en = 0,
    'ALTER TABLE business_settings ADD CONSTRAINT chk_biz_settings_maya_enabled_bool CHECK (maya_enabled IN (0, 1))',
    'DO 0'
);
PREPARE stmt_chk_bs_maya_en FROM @sql_chk_bs_maya_en;
EXECUTE stmt_chk_bs_maya_en;
DEALLOCATE PREPARE stmt_chk_bs_maya_en;

-- 3. Ensure all three business units have settings rows without overwriting existing Unit 1 settings.
--    Online payments default to OFF (0) for all units; COD defaults to OFF (0) for service units.
INSERT IGNORE INTO business_settings (
    business_unit_id,
    business_name,
    business_email,
    contact_number,
    cod_enabled,
    gcash_enabled,
    maya_enabled
)
SELECT
    bu.business_unit_id,
    CONCAT('VETGRPET ', bu.business_unit_name),
    CONCAT(LOWER(REPLACE(bu.business_unit_name, ' ', '')), '@vetgrpet.local'),
    '09175550100',
    CASE WHEN bu.business_unit_name = 'Pet Store' THEN 1 ELSE 0 END,
    0,
    0
FROM business_unit bu
WHERE bu.business_unit_name IN ('Pet Store', 'Veterinary Clinic', 'Grooming Services');

-- 4. Create temporary online payment session table (used in Phase 2/3 for Pet Store orders & confirmed appointments)
CREATE TABLE IF NOT EXISTS online_payment_session (
    session_id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    session_token CHAR(64) NOT NULL,
    target_type ENUM('order_attempt', 'appointment') NOT NULL,
    attempt_id BIGINT UNSIGNED NULL,
    appointment_id INT UNSIGNED NULL,
    business_unit_id INT UNSIGNED NOT NULL,
    customer_id INT UNSIGNED NOT NULL,
    payment_method VARCHAR(30) NOT NULL,
    provider_name VARCHAR(50) NOT NULL,
    provider_session_id VARCHAR(191) NOT NULL,
    provider_payment_id VARCHAR(191) NULL,
    amount DECIMAL(12,2) NOT NULL,
    currency CHAR(3) NOT NULL DEFAULT 'PHP',
    session_status ENUM('pending', 'completed', 'expired', 'cancelled', 'failed') NOT NULL DEFAULT 'pending',
    active_target_guard VARCHAR(64) GENERATED ALWAYS AS (
        IF(session_status = 'pending', CONCAT(target_type, ':', COALESCE(attempt_id, appointment_id)), NULL)
    ) VIRTUAL,
    page_loaded_at DATETIME NULL,
    expires_at DATETIME NOT NULL,
    consumed_at DATETIME NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uk_ops_session_token (session_token),
    UNIQUE KEY uk_ops_provider_session (provider_session_id),
    UNIQUE KEY uk_ops_provider_payment (provider_payment_id),
    UNIQUE KEY uk_ops_active_target (active_target_guard),
    KEY idx_ops_customer_status (customer_id, session_status),
    KEY idx_ops_status_expires (session_status, expires_at),
    KEY idx_ops_unit_target (business_unit_id, target_type, session_status),
    CONSTRAINT fk_ops_attempt FOREIGN KEY (attempt_id) REFERENCES checkout_attempt(attempt_id),
    CONSTRAINT fk_ops_appointment FOREIGN KEY (appointment_id) REFERENCES appointment(appointment_id),
    CONSTRAINT fk_ops_business_unit FOREIGN KEY (business_unit_id) REFERENCES business_unit(business_unit_id),
    CONSTRAINT fk_ops_customer FOREIGN KEY (customer_id) REFERENCES customer(customer_id),
    CONSTRAINT chk_ops_single_target CHECK (
        (target_type = 'order_attempt' AND attempt_id IS NOT NULL AND appointment_id IS NULL)
        OR (target_type = 'appointment' AND appointment_id IS NOT NULL AND attempt_id IS NULL)
    ),
    CONSTRAINT chk_ops_amount_positive CHECK (amount > 0),
    CONSTRAINT chk_ops_expiry_window CHECK (expires_at > created_at),
    CONSTRAINT chk_ops_consumed_state CHECK (consumed_at IS NULL OR session_status = 'completed')
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
