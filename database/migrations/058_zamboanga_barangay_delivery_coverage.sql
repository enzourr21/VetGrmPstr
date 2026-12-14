-- Migration 058: Zamboanga City 35-Barangay Centroid Delivery Coverage & Maxim Tiered Tariff
-- Forward-only, idempotent MySQL 8.4 migration.
-- Reversible companion: database/migrations/down/058_zamboanga_barangay_delivery_coverage.down.sql

SET time_zone = '+00:00';

-- ============================================================================
-- 1. zamboanga_barangay lookup table
-- ============================================================================
CREATE TABLE IF NOT EXISTS zamboanga_barangay (
    barangay_id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    barangay_name VARCHAR(100) NOT NULL,
    district ENUM('District I', 'District II') NOT NULL,
    latitude DECIMAL(9,6) NOT NULL,
    longitude DECIMAL(9,6) NOT NULL,
    is_active TINYINT(1) NOT NULL DEFAULT 1,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uk_zamboanga_barangay_name (barangay_name),
    INDEX idx_zamboanga_barangay_district_active (district, is_active, barangay_name),
    CONSTRAINT chk_zb_is_active_bool CHECK (is_active IN (0, 1))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

-- Optional per-business-unit barangay enable/disable override (defaults all 35 active when absent)
CREATE TABLE IF NOT EXISTS business_unit_delivery_barangay (
    business_unit_id INT UNSIGNED NOT NULL,
    barangay_id INT UNSIGNED NOT NULL,
    is_active TINYINT(1) NOT NULL DEFAULT 1,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (business_unit_id, barangay_id),
    INDEX idx_budb_barangay (barangay_id),
    CONSTRAINT chk_budb_is_active_bool CHECK (is_active IN (0, 1)),
    CONSTRAINT fk_budb_unit FOREIGN KEY (business_unit_id) REFERENCES business_unit (business_unit_id) ON DELETE CASCADE ON UPDATE RESTRICT,
    CONSTRAINT fk_budb_barangay FOREIGN KEY (barangay_id) REFERENCES zamboanga_barangay (barangay_id) ON DELETE CASCADE ON UPDATE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

-- ============================================================================
-- 2. Idempotent seed of all 35 Zamboanga City Barangays (21 District I + 14 District II)
-- ============================================================================
INSERT INTO zamboanga_barangay (barangay_name, district, latitude, longitude, is_active) VALUES
-- District I (21 entries)
('Ayala', 'District I', 6.960100, 121.949500, 1),
('Cabatangan', 'District I', 6.950700, 122.055100, 1),
('Calarian', 'District I', 6.924300, 122.029600, 1),
('Campo Islam', 'District I', 6.914900, 122.044700, 1),
('Canelar', 'District I', 6.916600, 122.069600, 1),
('Labuan', 'District I', 7.096500, 121.903200, 1),
('Limpapa', 'District I', 7.142600, 121.902900, 1),
('Maasin', 'District I', 6.949000, 121.982400, 1),
('Malagutay', 'District I', 6.939000, 122.016300, 1),
('Pasonanca', 'District I', 6.948700, 122.072500, 1),
('Recodo', 'District I', 6.954100, 121.962500, 1),
('San Jose Cawa-Cawa', 'District I', 6.910300, 122.065200, 1),
('San Jose Gusu', 'District I', 6.920200, 122.050700, 1),
('San Roque', 'District I', 6.934900, 122.044300, 1),
('Sinunuc', 'District I', 6.933700, 122.002100, 1),
('Sta. Barbara', 'District I', 6.903300, 122.082100, 1),
('Sta. Maria', 'District I', 6.931300, 122.074100, 1),
('Sto. Niño', 'District I', 6.909100, 122.069900, 1),
('Suterville (San Jose Gusu)', 'District I', 6.918500, 122.046500, 1),
('Talisayan', 'District I', 6.988500, 121.929600, 1),
('Tumaga', 'District I', 6.935700, 122.078800, 1),
-- District II (14 entries)
('Boalan', 'District II', 6.951800, 122.119000, 1),
('Bolong', 'District II', 7.098000, 122.238600, 1),
('Cabaluay', 'District II', 6.995700, 122.177500, 1),
('Culianan', 'District II', 6.971400, 122.145300, 1),
('Divisoria', 'District II', 6.946400, 122.102700, 1),
('Guiwan', 'District II', 6.928900, 122.092300, 1),
('Lunzuran', 'District II', 6.959900, 122.090500, 1),
('Mampang', 'District II', 6.915800, 122.135800, 1),
('Mercedes', 'District II', 6.957600, 122.144400, 1),
('Pasobolong', 'District II', 6.972800, 122.129200, 1),
('Putik', 'District II', 6.941400, 122.095800, 1),
('Talon-Talon', 'District II', 6.910400, 122.114900, 1),
('Tetuan', 'District II', 6.918000, 122.090100, 1),
('Zambowood', 'District II', 6.941600, 122.133400, 1)
ON DUPLICATE KEY UPDATE
    district = VALUES(district),
    latitude = VALUES(latitude),
    longitude = VALUES(longitude);

-- ============================================================================
-- 3. Extend business_settings with origin barangay & Maxim tiered tariff settings
-- ============================================================================
SET @col_058 = (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'business_settings' AND COLUMN_NAME = 'origin_barangay_id');
SET @sql_058 = IF(@col_058 = 0, 'ALTER TABLE business_settings ADD COLUMN origin_barangay_id INT UNSIGNED NULL DEFAULT NULL AFTER delivery_fee', 'DO 0');
PREPARE s_058 FROM @sql_058; EXECUTE s_058; DEALLOCATE PREPARE s_058;

SET @col_058 = (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'business_settings' AND COLUMN_NAME = 'road_detour_factor');
SET @sql_058 = IF(@col_058 = 0, 'ALTER TABLE business_settings ADD COLUMN road_detour_factor DECIMAL(4,2) NOT NULL DEFAULT 1.25 AFTER origin_barangay_id', 'DO 0');
PREPARE s_058 FROM @sql_058; EXECUTE s_058; DEALLOCATE PREPARE s_058;

SET @col_058 = (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'business_settings' AND COLUMN_NAME = 'same_barangay_delivery_fee');
SET @sql_058 = IF(@col_058 = 0, 'ALTER TABLE business_settings ADD COLUMN same_barangay_delivery_fee DECIMAL(10,2) NOT NULL DEFAULT 25.00 AFTER road_detour_factor', 'DO 0');
PREPARE s_058 FROM @sql_058; EXECUTE s_058; DEALLOCATE PREPARE s_058;

SET @col_058 = (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'business_settings' AND COLUMN_NAME = 'delivery_base_fee');
SET @sql_058 = IF(@col_058 = 0, 'ALTER TABLE business_settings ADD COLUMN delivery_base_fee DECIMAL(10,2) NOT NULL DEFAULT 10.00 AFTER same_barangay_delivery_fee', 'DO 0');
PREPARE s_058 FROM @sql_058; EXECUTE s_058; DEALLOCATE PREPARE s_058;

SET @col_058 = (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'business_settings' AND COLUMN_NAME = 'delivery_base_distance_km');
SET @sql_058 = IF(@col_058 = 0, 'ALTER TABLE business_settings ADD COLUMN delivery_base_distance_km DECIMAL(6,2) NOT NULL DEFAULT 0.13 AFTER delivery_base_fee', 'DO 0');
PREPARE s_058 FROM @sql_058; EXECUTE s_058; DEALLOCATE PREPARE s_058;

SET @col_058 = (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'business_settings' AND COLUMN_NAME = 'delivery_rate_tier1_per_km');
SET @sql_058 = IF(@col_058 = 0, 'ALTER TABLE business_settings ADD COLUMN delivery_rate_tier1_per_km DECIMAL(10,2) NOT NULL DEFAULT 30.00 AFTER delivery_base_distance_km', 'DO 0');
PREPARE s_058 FROM @sql_058; EXECUTE s_058; DEALLOCATE PREPARE s_058;

SET @col_058 = (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'business_settings' AND COLUMN_NAME = 'delivery_rate_tier2_per_km');
SET @sql_058 = IF(@col_058 = 0, 'ALTER TABLE business_settings ADD COLUMN delivery_rate_tier2_per_km DECIMAL(10,2) NOT NULL DEFAULT 9.00 AFTER delivery_rate_tier1_per_km', 'DO 0');
PREPARE s_058 FROM @sql_058; EXECUTE s_058; DEALLOCATE PREPARE s_058;

SET @col_058 = (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'business_settings' AND COLUMN_NAME = 'delivery_rate_tier3_per_km');
SET @sql_058 = IF(@col_058 = 0, 'ALTER TABLE business_settings ADD COLUMN delivery_rate_tier3_per_km DECIMAL(10,2) NOT NULL DEFAULT 14.00 AFTER delivery_rate_tier2_per_km', 'DO 0');
PREPARE s_058 FROM @sql_058; EXECUTE s_058; DEALLOCATE PREPARE s_058;

SET @fk_058 = (SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'business_settings' AND CONSTRAINT_NAME = 'fk_bs_origin_barangay');
SET @sql_058 = IF(@fk_058 = 0, 'ALTER TABLE business_settings ADD CONSTRAINT fk_bs_origin_barangay FOREIGN KEY (origin_barangay_id) REFERENCES zamboanga_barangay (barangay_id) ON DELETE SET NULL ON UPDATE RESTRICT', 'DO 0');
PREPARE s_058 FROM @sql_058; EXECUTE s_058; DEALLOCATE PREPARE s_058;

-- Backfill origin_barangay_id to Tetuan where NULL so delivery works immediately for all units
SET @tetuan_id_058 = (SELECT barangay_id FROM zamboanga_barangay WHERE barangay_name = 'Tetuan' LIMIT 1);
UPDATE business_settings
SET origin_barangay_id = @tetuan_id_058
WHERE origin_barangay_id IS NULL
  AND @tetuan_id_058 IS NOT NULL;

-- ============================================================================
-- 4. Extend customer_order & checkout_attempt with barangay & estimated distance
-- ============================================================================
SET @col_058 = (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'customer_order' AND COLUMN_NAME = 'delivery_barangay_id');
SET @sql_058 = IF(@col_058 = 0, 'ALTER TABLE customer_order ADD COLUMN delivery_barangay_id INT UNSIGNED NULL DEFAULT NULL AFTER delivery_postal_code', 'DO 0');
PREPARE s_058 FROM @sql_058; EXECUTE s_058; DEALLOCATE PREPARE s_058;

SET @col_058 = (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'customer_order' AND COLUMN_NAME = 'delivery_barangay_name');
SET @sql_058 = IF(@col_058 = 0, 'ALTER TABLE customer_order ADD COLUMN delivery_barangay_name VARCHAR(100) NULL DEFAULT NULL AFTER delivery_barangay_id', 'DO 0');
PREPARE s_058 FROM @sql_058; EXECUTE s_058; DEALLOCATE PREPARE s_058;

SET @col_058 = (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'customer_order' AND COLUMN_NAME = 'estimated_delivery_km');
SET @sql_058 = IF(@col_058 = 0, 'ALTER TABLE customer_order ADD COLUMN estimated_delivery_km DECIMAL(6,2) NULL DEFAULT NULL AFTER delivery_barangay_name', 'DO 0');
PREPARE s_058 FROM @sql_058; EXECUTE s_058; DEALLOCATE PREPARE s_058;

SET @idx_058 = (SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'customer_order' AND INDEX_NAME = 'idx_co_delivery_barangay');
SET @sql_058 = IF(@idx_058 = 0, 'ALTER TABLE customer_order ADD INDEX idx_co_delivery_barangay (delivery_barangay_id)', 'DO 0');
PREPARE s_058 FROM @sql_058; EXECUTE s_058; DEALLOCATE PREPARE s_058;

SET @fk_058 = (SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'customer_order' AND CONSTRAINT_NAME = 'fk_co_delivery_barangay');
SET @sql_058 = IF(@fk_058 = 0, 'ALTER TABLE customer_order ADD CONSTRAINT fk_co_delivery_barangay FOREIGN KEY (delivery_barangay_id) REFERENCES zamboanga_barangay (barangay_id) ON DELETE SET NULL ON UPDATE RESTRICT', 'DO 0');
PREPARE s_058 FROM @sql_058; EXECUTE s_058; DEALLOCATE PREPARE s_058;

SET @col_058 = (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'checkout_attempt' AND COLUMN_NAME = 'delivery_barangay_id');
SET @sql_058 = IF(@col_058 = 0, 'ALTER TABLE checkout_attempt ADD COLUMN delivery_barangay_id INT UNSIGNED NULL DEFAULT NULL AFTER delivery_postal_code', 'DO 0');
PREPARE s_058 FROM @sql_058; EXECUTE s_058; DEALLOCATE PREPARE s_058;

SET @col_058 = (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'checkout_attempt' AND COLUMN_NAME = 'delivery_barangay_name');
SET @sql_058 = IF(@col_058 = 0, 'ALTER TABLE checkout_attempt ADD COLUMN delivery_barangay_name VARCHAR(100) NULL DEFAULT NULL AFTER delivery_barangay_id', 'DO 0');
PREPARE s_058 FROM @sql_058; EXECUTE s_058; DEALLOCATE PREPARE s_058;

SET @col_058 = (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'checkout_attempt' AND COLUMN_NAME = 'estimated_delivery_km');
SET @sql_058 = IF(@col_058 = 0, 'ALTER TABLE checkout_attempt ADD COLUMN estimated_delivery_km DECIMAL(6,2) NULL DEFAULT NULL AFTER delivery_barangay_name', 'DO 0');
PREPARE s_058 FROM @sql_058; EXECUTE s_058; DEALLOCATE PREPARE s_058;
