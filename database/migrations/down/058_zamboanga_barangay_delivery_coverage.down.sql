-- Rollback Migration 058: Zamboanga City 35-Barangay Centroid Delivery Coverage
SET FOREIGN_KEY_CHECKS = 0;

ALTER TABLE checkout_attempt
    DROP COLUMN IF EXISTS estimated_delivery_km,
    DROP COLUMN IF EXISTS delivery_barangay_name,
    DROP COLUMN IF EXISTS delivery_barangay_id;

ALTER TABLE customer_order
    DROP FOREIGN KEY IF EXISTS fk_co_delivery_barangay,
    DROP INDEX IF EXISTS idx_co_delivery_barangay,
    DROP COLUMN IF EXISTS estimated_delivery_km,
    DROP COLUMN IF EXISTS delivery_barangay_name,
    DROP COLUMN IF EXISTS delivery_barangay_id;

ALTER TABLE business_settings
    DROP FOREIGN KEY IF EXISTS fk_bs_origin_barangay,
    DROP COLUMN IF EXISTS delivery_rate_tier3_per_km,
    DROP COLUMN IF EXISTS delivery_rate_tier2_per_km,
    DROP COLUMN IF EXISTS delivery_rate_tier1_per_km,
    DROP COLUMN IF EXISTS delivery_base_distance_km,
    DROP COLUMN IF EXISTS delivery_base_fee,
    DROP COLUMN IF EXISTS same_barangay_delivery_fee,
    DROP COLUMN IF EXISTS road_detour_factor,
    DROP COLUMN IF EXISTS origin_barangay_id;

DROP TABLE IF EXISTS business_unit_delivery_barangay;
DROP TABLE IF EXISTS zamboanga_barangay;

SET FOREIGN_KEY_CHECKS = 1;
