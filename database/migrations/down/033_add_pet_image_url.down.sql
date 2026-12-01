-- Rollback Migration 033: Remove image_url column from pet table

SET @col_pet_img = (
    SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'pet' AND COLUMN_NAME = 'image_url'
);
SET @sql_pet_img = IF(@col_pet_img > 0, 'ALTER TABLE pet DROP COLUMN image_url', 'SELECT 1');
PREPARE stmt FROM @sql_pet_img;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;
