-- Manual rollback companion for Migration 038 (MySQL 8.4 compatible)
-- Drops delivery_attempt and removes void/soft-removal columns, constraints, and index
-- added to customer_order. Preserves all customer_order rows; only shrinks order_status
-- ENUM back when zero rows carry order_status = 'void'.

DROP TABLE IF EXISTS delivery_attempt;

SET @chk1_038 = (
    SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS
    WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'customer_order' AND CONSTRAINT_NAME = 'chk_order_void_removed_actor_pair' AND CONSTRAINT_TYPE = 'CHECK'
);
SET @sql_dchk1_038 = IF(@chk1_038 > 0, 'ALTER TABLE customer_order DROP CHECK chk_order_void_removed_actor_pair', 'DO 0');
PREPARE s_dchk1_038 FROM @sql_dchk1_038; EXECUTE s_dchk1_038; DEALLOCATE PREPARE s_dchk1_038;

SET @chk2_038 = (
    SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS
    WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'customer_order' AND CONSTRAINT_NAME = 'chk_order_void_removed_requires_void' AND CONSTRAINT_TYPE = 'CHECK'
);
SET @sql_dchk2_038 = IF(@chk2_038 > 0, 'ALTER TABLE customer_order DROP CHECK chk_order_void_removed_requires_void', 'DO 0');
PREPARE s_dchk2_038 FROM @sql_dchk2_038; EXECUTE s_dchk2_038; DEALLOCATE PREPARE s_dchk2_038;

SET @chk3_038 = (
    SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS
    WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'customer_order' AND CONSTRAINT_NAME = 'chk_order_voided_requires_void' AND CONSTRAINT_TYPE = 'CHECK'
);
SET @sql_dchk3_038 = IF(@chk3_038 > 0, 'ALTER TABLE customer_order DROP CHECK chk_order_voided_requires_void', 'DO 0');
PREPARE s_dchk3_038 FROM @sql_dchk3_038; EXECUTE s_dchk3_038; DEALLOCATE PREPARE s_dchk3_038;

SET @fk1_038 = (
    SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS
    WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'customer_order' AND CONSTRAINT_NAME = 'fk_order_void_removed_by_emp'
);
SET @sql_dfk1_038 = IF(@fk1_038 > 0, 'ALTER TABLE customer_order DROP FOREIGN KEY fk_order_void_removed_by_emp', 'DO 0');
PREPARE s_dfk1_038 FROM @sql_dfk1_038; EXECUTE s_dfk1_038; DEALLOCATE PREPARE s_dfk1_038;

SET @fk2_038 = (
    SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS
    WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'customer_order' AND CONSTRAINT_NAME = 'fk_order_void_removed_by_user'
);
SET @sql_dfk2_038 = IF(@fk2_038 > 0, 'ALTER TABLE customer_order DROP FOREIGN KEY fk_order_void_removed_by_user', 'DO 0');
PREPARE s_dfk2_038 FROM @sql_dfk2_038; EXECUTE s_dfk2_038; DEALLOCATE PREPARE s_dfk2_038;

SET @fk3_038 = (
    SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS
    WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'customer_order' AND CONSTRAINT_NAME = 'fk_order_voided_by_emp'
);
SET @sql_dfk3_038 = IF(@fk3_038 > 0, 'ALTER TABLE customer_order DROP FOREIGN KEY fk_order_voided_by_emp', 'DO 0');
PREPARE s_dfk3_038 FROM @sql_dfk3_038; EXECUTE s_dfk3_038; DEALLOCATE PREPARE s_dfk3_038;

SET @fk4_038 = (
    SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS
    WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'customer_order' AND CONSTRAINT_NAME = 'fk_order_voided_by_user'
);
SET @sql_dfk4_038 = IF(@fk4_038 > 0, 'ALTER TABLE customer_order DROP FOREIGN KEY fk_order_voided_by_user', 'DO 0');
PREPARE s_dfk4_038 FROM @sql_dfk4_038; EXECUTE s_dfk4_038; DEALLOCATE PREPARE s_dfk4_038;

SET @idx_038 = (
    SELECT COUNT(*) FROM information_schema.STATISTICS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'customer_order' AND INDEX_NAME = 'idx_order_bu_status_void_removed'
);
SET @sql_didx_038 = IF(@idx_038 > 0, 'ALTER TABLE customer_order DROP INDEX idx_order_bu_status_void_removed', 'DO 0');
PREPARE s_didx_038 FROM @sql_didx_038; EXECUTE s_didx_038; DEALLOCATE PREPARE s_didx_038;

SET @c1_038 = (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'customer_order' AND COLUMN_NAME = 'void_removed_by_employee_id');
SET @sql_dc1_038 = IF(@c1_038 > 0, 'ALTER TABLE customer_order DROP COLUMN void_removed_by_employee_id', 'DO 0');
PREPARE s_dc1_038 FROM @sql_dc1_038; EXECUTE s_dc1_038; DEALLOCATE PREPARE s_dc1_038;

SET @c2_038 = (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'customer_order' AND COLUMN_NAME = 'void_removed_by_user_id');
SET @sql_dc2_038 = IF(@c2_038 > 0, 'ALTER TABLE customer_order DROP COLUMN void_removed_by_user_id', 'DO 0');
PREPARE s_dc2_038 FROM @sql_dc2_038; EXECUTE s_dc2_038; DEALLOCATE PREPARE s_dc2_038;

SET @c3_038 = (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'customer_order' AND COLUMN_NAME = 'void_removed_at');
SET @sql_dc3_038 = IF(@c3_038 > 0, 'ALTER TABLE customer_order DROP COLUMN void_removed_at', 'DO 0');
PREPARE s_dc3_038 FROM @sql_dc3_038; EXECUTE s_dc3_038; DEALLOCATE PREPARE s_dc3_038;

SET @c4_038 = (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'customer_order' AND COLUMN_NAME = 'voided_by_employee_id');
SET @sql_dc4_038 = IF(@c4_038 > 0, 'ALTER TABLE customer_order DROP COLUMN voided_by_employee_id', 'DO 0');
PREPARE s_dc4_038 FROM @sql_dc4_038; EXECUTE s_dc4_038; DEALLOCATE PREPARE s_dc4_038;

SET @c5_038 = (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'customer_order' AND COLUMN_NAME = 'voided_by_user_id');
SET @sql_dc5_038 = IF(@c5_038 > 0, 'ALTER TABLE customer_order DROP COLUMN voided_by_user_id', 'DO 0');
PREPARE s_dc5_038 FROM @sql_dc5_038; EXECUTE s_dc5_038; DEALLOCATE PREPARE s_dc5_038;

SET @c6_038 = (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'customer_order' AND COLUMN_NAME = 'voided_at');
SET @sql_dc6_038 = IF(@c6_038 > 0, 'ALTER TABLE customer_order DROP COLUMN voided_at', 'DO 0');
PREPARE s_dc6_038 FROM @sql_dc6_038; EXECUTE s_dc6_038; DEALLOCATE PREPARE s_dc6_038;

SET @void_rows_038 = (SELECT COUNT(*) FROM customer_order WHERE order_status = 'void');
SET @sql_revert_enum_038 = IF(
    @void_rows_038 = 0,
    "ALTER TABLE customer_order MODIFY COLUMN order_status ENUM('pending','confirmed','processing','ready_for_pickup','out_for_delivery','completed','cancelled','delivery_failed') NOT NULL DEFAULT 'pending'",
    'DO 0'
);
PREPARE s_revert_enum_038 FROM @sql_revert_enum_038;
EXECUTE s_revert_enum_038;
DEALLOCATE PREPARE s_revert_enum_038;
