-- Migration 033: Add optional photo URL column to pet table

SET @col_pet_img = (
    SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'pet' AND COLUMN_NAME = 'image_url'
);
SET @sql_pet_img = IF(@col_pet_img = 0,
    'ALTER TABLE pet ADD COLUMN image_url VARCHAR(255) NULL DEFAULT NULL AFTER color_markings',
    'SELECT 1'
);
PREPARE stmt FROM @sql_pet_img;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;
