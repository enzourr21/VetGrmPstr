-- Migration 055: In-Chart Runtime Routing (Nurse-Led Procedure Mode)
-- Forward-only, idempotent MySQL 8.4 migration.
-- Reversible companion: database/migrations/down/055_nurse_led_procedure_mode.down.sql
--
-- Changes:
--   1. Adds `clinical_encounter.care_track` (VARCHAR(32) NOT NULL DEFAULT 'STANDARD_CONSULTATION')
--      supporting 'STANDARD_CONSULTATION' and 'NURSE_LED_PROCEDURE'.
--   2. Ensures finalization attribution columns exist on `clinical_encounter`:
--      - `finalized_by_employee_id` (INT UNSIGNED NULL, FK -> employee)
--      - `finalized_by_role` (VARCHAR(32) NULL — snapshot of 'Veterinarian' or 'Vet Nurse')
--      - `finalized_at` (DATETIME NULL, stored in UTC)
--   3. Backfills `finalized_by_role` on previously finalized visits where NULL.

SET time_zone = '+00:00';

-- 1. care_track
SET @col_055 = (
    SELECT COUNT(*)
    FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'clinical_encounter'
      AND COLUMN_NAME = 'care_track'
);
SET @sql_055 = IF(
    @col_055 = 0,
    "ALTER TABLE clinical_encounter ADD COLUMN care_track VARCHAR(32) NOT NULL DEFAULT 'STANDARD_CONSULTATION' AFTER visit_status",
    'DO 0'
);
PREPARE s_055 FROM @sql_055; EXECUTE s_055; DEALLOCATE PREPARE s_055;

-- 2. Ensure finalized_at exists
SET @col_055 = (
    SELECT COUNT(*)
    FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'clinical_encounter'
      AND COLUMN_NAME = 'finalized_at'
);
SET @sql_055 = IF(
    @col_055 = 0,
    'ALTER TABLE clinical_encounter ADD COLUMN finalized_at DATETIME NULL DEFAULT NULL AFTER discharge_issued_at',
    'DO 0'
);
PREPARE s_055 FROM @sql_055; EXECUTE s_055; DEALLOCATE PREPARE s_055;

-- 3. Ensure finalized_by_employee_id exists + FK
SET @col_055 = (
    SELECT COUNT(*)
    FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'clinical_encounter'
      AND COLUMN_NAME = 'finalized_by_employee_id'
);
SET @sql_055 = IF(
    @col_055 = 0,
    'ALTER TABLE clinical_encounter ADD COLUMN finalized_by_employee_id INT UNSIGNED NULL DEFAULT NULL AFTER finalized_at',
    'DO 0'
);
PREPARE s_055 FROM @sql_055; EXECUTE s_055; DEALLOCATE PREPARE s_055;

SET @fk_055 = (
    SELECT COUNT(*)
    FROM information_schema.TABLE_CONSTRAINTS
    WHERE CONSTRAINT_SCHEMA = DATABASE()
      AND TABLE_NAME = 'clinical_encounter'
      AND CONSTRAINT_NAME = 'fk_ce_finalized_emp_unit'
);
SET @sql_055 = IF(
    @fk_055 = 0,
    'ALTER TABLE clinical_encounter ADD CONSTRAINT fk_ce_finalized_emp_unit FOREIGN KEY (finalized_by_employee_id, business_unit_id) REFERENCES employee (employee_id, business_unit_id) ON DELETE RESTRICT ON UPDATE RESTRICT',
    'DO 0'
);
PREPARE s_055 FROM @sql_055; EXECUTE s_055; DEALLOCATE PREPARE s_055;

-- 4. finalized_by_role snapshot
SET @col_055 = (
    SELECT COUNT(*)
    FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'clinical_encounter'
      AND COLUMN_NAME = 'finalized_by_role'
);
SET @sql_055 = IF(
    @col_055 = 0,
    'ALTER TABLE clinical_encounter ADD COLUMN finalized_by_role VARCHAR(32) NULL DEFAULT NULL AFTER finalized_by_employee_id',
    'DO 0'
);
PREPARE s_055 FROM @sql_055; EXECUTE s_055; DEALLOCATE PREPARE s_055;

-- 5. Backfill finalized_by_role for existing finalized visits where NULL
UPDATE clinical_encounter
SET finalized_by_role = IF(finalization_type = 'NURSE_PROCEDURE', 'Vet Nurse', 'Veterinarian')
WHERE visit_status = 'FINALIZED'
  AND finalized_by_role IS NULL;
