-- Migration 063: Delivery Personnel Application Live License Capture & Personal Details Columns
-- Forward-only, idempotent MySQL 8.4 migration.
-- Reversible companion: database/migrations/down/063_rider_application_live_license_fields.down.sql

SET time_zone = '+00:00';

-- 1. Add first_name
SET @col_ra_first_name_063 = (
    SELECT COUNT(*)
    FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'rider_application'
      AND COLUMN_NAME = 'first_name'
);
SET @sql_ra_first_name_063 = IF(
    @col_ra_first_name_063 = 0,
    'ALTER TABLE rider_application ADD COLUMN first_name VARCHAR(100) NULL DEFAULT NULL AFTER user_id',
    'DO 0'
);
PREPARE s_ra_first_name_063 FROM @sql_ra_first_name_063;
EXECUTE s_ra_first_name_063;
DEALLOCATE PREPARE s_ra_first_name_063;

-- 2. Add middle_name
SET @col_ra_middle_name_063 = (
    SELECT COUNT(*)
    FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'rider_application'
      AND COLUMN_NAME = 'middle_name'
);
SET @sql_ra_middle_name_063 = IF(
    @col_ra_middle_name_063 = 0,
    'ALTER TABLE rider_application ADD COLUMN middle_name VARCHAR(100) NULL DEFAULT NULL AFTER first_name',
    'DO 0'
);
PREPARE s_ra_middle_name_063 FROM @sql_ra_middle_name_063;
EXECUTE s_ra_middle_name_063;
DEALLOCATE PREPARE s_ra_middle_name_063;

-- 3. Add last_name
SET @col_ra_last_name_063 = (
    SELECT COUNT(*)
    FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'rider_application'
      AND COLUMN_NAME = 'last_name'
);
SET @sql_ra_last_name_063 = IF(
    @col_ra_last_name_063 = 0,
    'ALTER TABLE rider_application ADD COLUMN last_name VARCHAR(100) NULL DEFAULT NULL AFTER middle_name',
    'DO 0'
);
PREPARE s_ra_last_name_063 FROM @sql_ra_last_name_063;
EXECUTE s_ra_last_name_063;
DEALLOCATE PREPARE s_ra_last_name_063;

-- 4. Add phone_number
SET @col_ra_phone_number_063 = (
    SELECT COUNT(*)
    FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'rider_application'
      AND COLUMN_NAME = 'phone_number'
);
SET @sql_ra_phone_number_063 = IF(
    @col_ra_phone_number_063 = 0,
    'ALTER TABLE rider_application ADD COLUMN phone_number VARCHAR(30) NULL DEFAULT NULL AFTER last_name',
    'DO 0'
);
PREPARE s_ra_phone_number_063 FROM @sql_ra_phone_number_063;
EXECUTE s_ra_phone_number_063;
DEALLOCATE PREPARE s_ra_phone_number_063;

-- 5. Add license_image_path
SET @col_ra_license_img_063 = (
    SELECT COUNT(*)
    FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'rider_application'
      AND COLUMN_NAME = 'license_image_path'
);
SET @sql_ra_license_img_063 = IF(
    @col_ra_license_img_063 = 0,
    'ALTER TABLE rider_application ADD COLUMN license_image_path VARCHAR(255) NULL DEFAULT NULL AFTER plate_number',
    'DO 0'
);
PREPARE s_ra_license_img_063 FROM @sql_ra_license_img_063;
EXECUTE s_ra_license_img_063;
DEALLOCATE PREPARE s_ra_license_img_063;

-- 6. Make legacy license_number and vehicle_type nullable for live-camera applications
ALTER TABLE rider_application
    MODIFY COLUMN license_number VARCHAR(60) NULL DEFAULT NULL,
    MODIFY COLUMN vehicle_type VARCHAR(60) NULL DEFAULT NULL;
