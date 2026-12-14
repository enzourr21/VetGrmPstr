-- Migration 059: Multi-Unit 3-Tier COD Remittance Stage Tracking (DP -> Receptionist -> BM)
-- Forward-only, idempotent MySQL 8.4 migration.
-- Reversible companion: database/migrations/down/059_multi_unit_3tier_cod_remittance.down.sql

SET time_zone = '+00:00';

-- ============================================================================
-- 1. Extend customer_order with DP-gated 3-tier COD remittance columns
-- ============================================================================
SET @col_059 = (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'customer_order' AND COLUMN_NAME = 'cod_remittance_stage');
SET @sql_059 = IF(@col_059 = 0, "ALTER TABLE customer_order ADD COLUMN cod_remittance_stage ENUM('AWAITING_RECEPTIONIST', 'AWAITING_BM', 'RECEIVED_BY_BM') NULL DEFAULT NULL AFTER order_completed_at", 'DO 0');
PREPARE s_059 FROM @sql_059; EXECUTE s_059; DEALLOCATE PREPARE s_059;

SET @col_059 = (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'customer_order' AND COLUMN_NAME = 'cod_collected_at');
SET @sql_059 = IF(@col_059 = 0, 'ALTER TABLE customer_order ADD COLUMN cod_collected_at DATETIME NULL DEFAULT NULL AFTER cod_remittance_stage', 'DO 0');
PREPARE s_059 FROM @sql_059; EXECUTE s_059; DEALLOCATE PREPARE s_059;

SET @col_059 = (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'customer_order' AND COLUMN_NAME = 'receptionist_confirmed_by_employee_id');
SET @sql_059 = IF(@col_059 = 0, 'ALTER TABLE customer_order ADD COLUMN receptionist_confirmed_by_employee_id INT UNSIGNED NULL DEFAULT NULL AFTER cod_collected_at', 'DO 0');
PREPARE s_059 FROM @sql_059; EXECUTE s_059; DEALLOCATE PREPARE s_059;

SET @col_059 = (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'customer_order' AND COLUMN_NAME = 'receptionist_confirmed_at');
SET @sql_059 = IF(@col_059 = 0, 'ALTER TABLE customer_order ADD COLUMN receptionist_confirmed_at DATETIME NULL DEFAULT NULL AFTER receptionist_confirmed_by_employee_id', 'DO 0');
PREPARE s_059 FROM @sql_059; EXECUTE s_059; DEALLOCATE PREPARE s_059;

SET @col_059 = (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'customer_order' AND COLUMN_NAME = 'bm_confirmed_by_employee_id');
SET @sql_059 = IF(@col_059 = 0, 'ALTER TABLE customer_order ADD COLUMN bm_confirmed_by_employee_id INT UNSIGNED NULL DEFAULT NULL AFTER receptionist_confirmed_at', 'DO 0');
PREPARE s_059 FROM @sql_059; EXECUTE s_059; DEALLOCATE PREPARE s_059;

SET @col_059 = (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'customer_order' AND COLUMN_NAME = 'bm_confirmed_at');
SET @sql_059 = IF(@col_059 = 0, 'ALTER TABLE customer_order ADD COLUMN bm_confirmed_at DATETIME NULL DEFAULT NULL AFTER bm_confirmed_by_employee_id', 'DO 0');
PREPARE s_059 FROM @sql_059; EXECUTE s_059; DEALLOCATE PREPARE s_059;

-- Indexes & Foreign Keys
SET @idx_059 = (SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'customer_order' AND INDEX_NAME = 'idx_co_unit_remit_stage');
SET @sql_059 = IF(@idx_059 = 0, 'ALTER TABLE customer_order ADD INDEX idx_co_unit_remit_stage (business_unit_id, cod_remittance_stage, cod_collected_at)', 'DO 0');
PREPARE s_059 FROM @sql_059; EXECUTE s_059; DEALLOCATE PREPARE s_059;

SET @idx_059 = (SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'customer_order' AND INDEX_NAME = 'idx_co_dp_remit_stage');
SET @sql_059 = IF(@idx_059 = 0, 'ALTER TABLE customer_order ADD INDEX idx_co_dp_remit_stage (delivery_employee_id, cod_remittance_stage, cod_collected_at)', 'DO 0');
PREPARE s_059 FROM @sql_059; EXECUTE s_059; DEALLOCATE PREPARE s_059;

SET @fk_059 = (SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'customer_order' AND CONSTRAINT_NAME = 'fk_co_recep_confirmed_emp');
SET @sql_059 = IF(@fk_059 = 0, 'ALTER TABLE customer_order ADD CONSTRAINT fk_co_recep_confirmed_emp FOREIGN KEY (receptionist_confirmed_by_employee_id) REFERENCES employee (employee_id) ON DELETE SET NULL ON UPDATE RESTRICT', 'DO 0');
PREPARE s_059 FROM @sql_059; EXECUTE s_059; DEALLOCATE PREPARE s_059;

SET @fk_059 = (SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'customer_order' AND CONSTRAINT_NAME = 'fk_co_bm_confirmed_emp');
SET @sql_059 = IF(@fk_059 = 0, 'ALTER TABLE customer_order ADD CONSTRAINT fk_co_bm_confirmed_emp FOREIGN KEY (bm_confirmed_by_employee_id) REFERENCES employee (employee_id) ON DELETE SET NULL ON UPDATE RESTRICT', 'DO 0');
PREPARE s_059 FROM @sql_059; EXECUTE s_059; DEALLOCATE PREPARE s_059;

-- ============================================================================
-- 2. Idempotent backfill for existing completed courier COD delivery orders
-- ============================================================================
UPDATE customer_order co
JOIN payment p
  ON p.order_id = co.order_id
 AND p.payment_type = 'payment'
 AND p.payment_status = 'completed'
 AND LOWER(TRIM(p.payment_method)) IN ('cod', 'cash')
LEFT JOIN courier_cod_remittance_allocation alloc
  ON alloc.active_payment_id = p.payment_id
LEFT JOIN courier_cod_remittance rmt
  ON rmt.remittance_id = alloc.remittance_id
LEFT JOIN courier_cod_remittance_receipt_event ev_rec
  ON ev_rec.allocation_id = alloc.allocation_id
 AND ev_rec.acknowledgment_role = 'receptionist'
LEFT JOIN courier_cod_remittance_receipt_event ev_bm
  ON ev_bm.allocation_id = alloc.allocation_id
 AND ev_bm.acknowledgment_role = 'business_manager'
SET
    co.cod_collected_at = COALESCE(co.cod_collected_at, p.collected_at, co.order_completed_at, p.payment_date, co.updated_at),
    co.receptionist_confirmed_by_employee_id = COALESCE(co.receptionist_confirmed_by_employee_id, ev_rec.acknowledged_by_employee_id),
    co.receptionist_confirmed_at = COALESCE(co.receptionist_confirmed_at, ev_rec.acknowledged_at),
    co.bm_confirmed_by_employee_id = COALESCE(co.bm_confirmed_by_employee_id, ev_bm.acknowledged_by_employee_id, rmt.verified_by_employee_id),
    co.bm_confirmed_at = COALESCE(co.bm_confirmed_at, ev_bm.acknowledged_at, rmt.verified_at),
    co.cod_remittance_stage = CASE
        WHEN ev_bm.receipt_event_id IS NOT NULL OR rmt.remittance_status = 'verified' THEN 'RECEIVED_BY_BM'
        WHEN ev_rec.receipt_event_id IS NOT NULL THEN 'AWAITING_BM'
        ELSE 'AWAITING_RECEPTIONIST'
    END
WHERE co.fulfillment_method = 'delivery'
  AND co.order_status = 'completed'
  AND co.cod_remittance_stage IS NULL
  AND NOT EXISTS (
      SELECT 1 FROM payment pr
      WHERE pr.order_id = co.order_id
        AND ((pr.payment_type = 'refund' AND pr.payment_status = 'completed') OR pr.payment_status = 'refunded')
  );
