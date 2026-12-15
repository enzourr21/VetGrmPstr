-- Companion down migration for 063_rider_application_live_license_fields.sql
SET time_zone = '+00:00';

ALTER TABLE rider_application
    DROP COLUMN IF EXISTS license_image_path,
    DROP COLUMN IF EXISTS phone_number,
    DROP COLUMN IF EXISTS last_name,
    DROP COLUMN IF EXISTS middle_name,
    DROP COLUMN IF EXISTS first_name;
