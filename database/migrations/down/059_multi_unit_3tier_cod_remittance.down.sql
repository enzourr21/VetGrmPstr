-- Rollback Migration 059: Multi-Unit 3-Tier COD Remittance Stage Tracking
SET FOREIGN_KEY_CHECKS = 0;

ALTER TABLE customer_order
    DROP FOREIGN KEY IF EXISTS fk_co_bm_confirmed_emp,
    DROP FOREIGN KEY IF EXISTS fk_co_recep_confirmed_emp,
    DROP INDEX IF EXISTS idx_co_dp_remit_stage,
    DROP INDEX IF EXISTS idx_co_unit_remit_stage,
    DROP COLUMN IF EXISTS bm_confirmed_at,
    DROP COLUMN IF EXISTS bm_confirmed_by_employee_id,
    DROP COLUMN IF EXISTS receptionist_confirmed_at,
    DROP COLUMN IF EXISTS receptionist_confirmed_by_employee_id,
    DROP COLUMN IF EXISTS cod_collected_at,
    DROP COLUMN IF EXISTS cod_remittance_stage;

SET FOREIGN_KEY_CHECKS = 1;
