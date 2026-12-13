-- Migration 054: One Lifetime Medical Record per Patient & Visit-Level Clinical Lifecycle
-- Forward-only, idempotent MySQL 8.4 migration.
-- Reversible companion: database/migrations/down/054_lifetime_medical_record_and_visit_lifecycle.down.sql
--
-- Changes:
--   1. Adds Visit-level clinical lifecycle columns to `clinical_encounter` (visit_number, visit_status,
--      attending_employee_id, assessment_stage, chief_complaint, SOAP/Section 03, Section 06 discharge,
--      finalization, addenda flag, and close-incomplete metadata).
--   2. Adds Visit-scoping `encounter_id` to `medical_prescription`, `medical_record_addenda`, and
--      `consultation_participants` (updating participants unique key to `(encounter_id, employee_id)`).
--   3. Ensures every existing `medical_record` has at least one `clinical_encounter` row (preserving
--      legacy 034 records without data loss) and backfills Visit-level lifecycle columns & child `encounter_id`s.
--   4. Consolidates any duplicate `medical_record` rows per `pet_id` into the patient's earliest MR,
--      re-parenting all child records cleanly before removing empty duplicate shells.
--   5. Assigns sequential `visit_number` (1..N) per `medical_record_id` ordered chronologically.
--   6. Adds `UNIQUE KEY uq_mr_pet_id (pet_id)` on `medical_record` enforcing 1:1 Patient-to-MR.

SET time_zone = '+00:00';

-- ============================================================================
-- 1. Extend clinical_encounter with Visit-level clinical lifecycle columns
-- ============================================================================

SET @is_first_run_054 = (
    SELECT IF(COUNT(*) = 0, 1, 0)
    FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'clinical_encounter'
      AND COLUMN_NAME = 'visit_status'
);

SET @col_054 = (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'clinical_encounter' AND COLUMN_NAME = 'visit_number');
SET @sql_054 = IF(@col_054 = 0, 'ALTER TABLE clinical_encounter ADD COLUMN visit_number INT UNSIGNED NOT NULL DEFAULT 1 AFTER encounter_type', 'DO 0');
PREPARE s_054 FROM @sql_054; EXECUTE s_054; DEALLOCATE PREPARE s_054;

SET @col_054 = (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'clinical_encounter' AND COLUMN_NAME = 'visit_status');
SET @sql_054 = IF(@col_054 = 0, "ALTER TABLE clinical_encounter ADD COLUMN visit_status ENUM('IN_PROGRESS','AWAITING_TEST_RESULTS','FINALIZED','CLOSED_INCOMPLETE') NOT NULL DEFAULT 'IN_PROGRESS' AFTER encounter_started_at", 'DO 0');
PREPARE s_054 FROM @sql_054; EXECUTE s_054; DEALLOCATE PREPARE s_054;

SET @col_054 = (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'clinical_encounter' AND COLUMN_NAME = 'attending_employee_id');
SET @sql_054 = IF(@col_054 = 0, 'ALTER TABLE clinical_encounter ADD COLUMN attending_employee_id INT UNSIGNED NULL DEFAULT NULL AFTER visit_status', 'DO 0');
PREPARE s_054 FROM @sql_054; EXECUTE s_054; DEALLOCATE PREPARE s_054;

SET @col_054 = (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'clinical_encounter' AND COLUMN_NAME = 'assessment_stage');
SET @sql_054 = IF(@col_054 = 0, "ALTER TABLE clinical_encounter ADD COLUMN assessment_stage ENUM('PRELIMINARY','INTERIM','CONFIRMED') NOT NULL DEFAULT 'PRELIMINARY' AFTER attending_employee_id", 'DO 0');
PREPARE s_054 FROM @sql_054; EXECUTE s_054; DEALLOCATE PREPARE s_054;

SET @col_054 = (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'clinical_encounter' AND COLUMN_NAME = 'chief_complaint');
SET @sql_054 = IF(@col_054 = 0, 'ALTER TABLE clinical_encounter ADD COLUMN chief_complaint VARCHAR(500) NULL DEFAULT NULL AFTER assessment_stage', 'DO 0');
PREPARE s_054 FROM @sql_054; EXECUTE s_054; DEALLOCATE PREPARE s_054;

SET @col_054 = (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'clinical_encounter' AND COLUMN_NAME = 'initial_assessment_completed_at');
SET @sql_054 = IF(@col_054 = 0, 'ALTER TABLE clinical_encounter ADD COLUMN initial_assessment_completed_at DATETIME NULL DEFAULT NULL AFTER chief_complaint', 'DO 0');
PREPARE s_054 FROM @sql_054; EXECUTE s_054; DEALLOCATE PREPARE s_054;

SET @col_054 = (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'clinical_encounter' AND COLUMN_NAME = 'soap_assessment');
SET @sql_054 = IF(@col_054 = 0, 'ALTER TABLE clinical_encounter ADD COLUMN soap_assessment TEXT NULL AFTER examined_at', 'DO 0');
PREPARE s_054 FROM @sql_054; EXECUTE s_054; DEALLOCATE PREPARE s_054;

SET @col_054 = (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'clinical_encounter' AND COLUMN_NAME = 'soap_plan');
SET @sql_054 = IF(@col_054 = 0, 'ALTER TABLE clinical_encounter ADD COLUMN soap_plan TEXT NULL AFTER soap_assessment', 'DO 0');
PREPARE s_054 FROM @sql_054; EXECUTE s_054; DEALLOCATE PREPARE s_054;

SET @col_054 = (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'clinical_encounter' AND COLUMN_NAME = 'declined_diagnostics_notes');
SET @sql_054 = IF(@col_054 = 0, 'ALTER TABLE clinical_encounter ADD COLUMN declined_diagnostics_notes TEXT NULL AFTER soap_plan', 'DO 0');
PREPARE s_054 FROM @sql_054; EXECUTE s_054; DEALLOCATE PREPARE s_054;

SET @col_054 = (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'clinical_encounter' AND COLUMN_NAME = 'home_care_instructions');
SET @sql_054 = IF(@col_054 = 0, 'ALTER TABLE clinical_encounter ADD COLUMN home_care_instructions TEXT NULL AFTER declined_diagnostics_notes', 'DO 0');
PREPARE s_054 FROM @sql_054; EXECUTE s_054; DEALLOCATE PREPARE s_054;

SET @col_054 = (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'clinical_encounter' AND COLUMN_NAME = 'warning_signs');
SET @sql_054 = IF(@col_054 = 0, 'ALTER TABLE clinical_encounter ADD COLUMN warning_signs TEXT NULL AFTER home_care_instructions', 'DO 0');
PREPARE s_054 FROM @sql_054; EXECUTE s_054; DEALLOCATE PREPARE s_054;

SET @col_054 = (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'clinical_encounter' AND COLUMN_NAME = 'follow_up_instructions');
SET @sql_054 = IF(@col_054 = 0, 'ALTER TABLE clinical_encounter ADD COLUMN follow_up_instructions TEXT NULL AFTER warning_signs', 'DO 0');
PREPARE s_054 FROM @sql_054; EXECUTE s_054; DEALLOCATE PREPARE s_054;

SET @col_054 = (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'clinical_encounter' AND COLUMN_NAME = 'recommended_follow_up_date');
SET @sql_054 = IF(@col_054 = 0, 'ALTER TABLE clinical_encounter ADD COLUMN recommended_follow_up_date DATE NULL DEFAULT NULL AFTER follow_up_instructions', 'DO 0');
PREPARE s_054 FROM @sql_054; EXECUTE s_054; DEALLOCATE PREPARE s_054;

SET @col_054 = (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'clinical_encounter' AND COLUMN_NAME = 'revisit_required');
SET @sql_054 = IF(@col_054 = 0, 'ALTER TABLE clinical_encounter ADD COLUMN revisit_required TINYINT(1) NOT NULL DEFAULT 0 AFTER recommended_follow_up_date', 'DO 0');
PREPARE s_054 FROM @sql_054; EXECUTE s_054; DEALLOCATE PREPARE s_054;

SET @col_054 = (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'clinical_encounter' AND COLUMN_NAME = 'discharge_issued_by_employee_id');
SET @sql_054 = IF(@col_054 = 0, 'ALTER TABLE clinical_encounter ADD COLUMN discharge_issued_by_employee_id INT UNSIGNED NULL DEFAULT NULL AFTER revisit_required', 'DO 0');
PREPARE s_054 FROM @sql_054; EXECUTE s_054; DEALLOCATE PREPARE s_054;

SET @col_054 = (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'clinical_encounter' AND COLUMN_NAME = 'discharge_issued_at');
SET @sql_054 = IF(@col_054 = 0, 'ALTER TABLE clinical_encounter ADD COLUMN discharge_issued_at DATETIME NULL DEFAULT NULL AFTER discharge_issued_by_employee_id', 'DO 0');
PREPARE s_054 FROM @sql_054; EXECUTE s_054; DEALLOCATE PREPARE s_054;

SET @col_054 = (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'clinical_encounter' AND COLUMN_NAME = 'finalized_at');
SET @sql_054 = IF(@col_054 = 0, 'ALTER TABLE clinical_encounter ADD COLUMN finalized_at DATETIME NULL DEFAULT NULL AFTER discharge_issued_at', 'DO 0');
PREPARE s_054 FROM @sql_054; EXECUTE s_054; DEALLOCATE PREPARE s_054;

SET @col_054 = (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'clinical_encounter' AND COLUMN_NAME = 'finalized_by_employee_id');
SET @sql_054 = IF(@col_054 = 0, 'ALTER TABLE clinical_encounter ADD COLUMN finalized_by_employee_id INT UNSIGNED NULL DEFAULT NULL AFTER finalized_at', 'DO 0');
PREPARE s_054 FROM @sql_054; EXECUTE s_054; DEALLOCATE PREPARE s_054;

SET @col_054 = (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'clinical_encounter' AND COLUMN_NAME = 'finalized_by_user_id');
SET @sql_054 = IF(@col_054 = 0, 'ALTER TABLE clinical_encounter ADD COLUMN finalized_by_user_id INT UNSIGNED NULL DEFAULT NULL AFTER finalized_by_employee_id', 'DO 0');
PREPARE s_054 FROM @sql_054; EXECUTE s_054; DEALLOCATE PREPARE s_054;

SET @col_054 = (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'clinical_encounter' AND COLUMN_NAME = 'finalization_type');
SET @sql_054 = IF(@col_054 = 0, "ALTER TABLE clinical_encounter ADD COLUMN finalization_type ENUM('VETERINARIAN','NURSE_PROCEDURE') NULL DEFAULT NULL AFTER finalized_by_user_id", 'DO 0');
PREPARE s_054 FROM @sql_054; EXECUTE s_054; DEALLOCATE PREPARE s_054;

SET @col_054 = (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'clinical_encounter' AND COLUMN_NAME = 'has_post_finalization_addendum');
SET @sql_054 = IF(@col_054 = 0, 'ALTER TABLE clinical_encounter ADD COLUMN has_post_finalization_addendum TINYINT(1) NOT NULL DEFAULT 0 AFTER finalization_type', 'DO 0');
PREPARE s_054 FROM @sql_054; EXECUTE s_054; DEALLOCATE PREPARE s_054;

SET @col_054 = (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'clinical_encounter' AND COLUMN_NAME = 'closed_incomplete_at');
SET @sql_054 = IF(@col_054 = 0, 'ALTER TABLE clinical_encounter ADD COLUMN closed_incomplete_at DATETIME NULL DEFAULT NULL AFTER has_post_finalization_addendum', 'DO 0');
PREPARE s_054 FROM @sql_054; EXECUTE s_054; DEALLOCATE PREPARE s_054;

SET @col_054 = (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'clinical_encounter' AND COLUMN_NAME = 'closed_incomplete_by_employee_id');
SET @sql_054 = IF(@col_054 = 0, 'ALTER TABLE clinical_encounter ADD COLUMN closed_incomplete_by_employee_id INT UNSIGNED NULL DEFAULT NULL AFTER closed_incomplete_at', 'DO 0');
PREPARE s_054 FROM @sql_054; EXECUTE s_054; DEALLOCATE PREPARE s_054;

SET @col_054 = (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'clinical_encounter' AND COLUMN_NAME = 'closed_incomplete_by_user_id');
SET @sql_054 = IF(@col_054 = 0, 'ALTER TABLE clinical_encounter ADD COLUMN closed_incomplete_by_user_id INT UNSIGNED NULL DEFAULT NULL AFTER closed_incomplete_by_employee_id', 'DO 0');
PREPARE s_054 FROM @sql_054; EXECUTE s_054; DEALLOCATE PREPARE s_054;

SET @col_054 = (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'clinical_encounter' AND COLUMN_NAME = 'closed_incomplete_reason');
SET @sql_054 = IF(@col_054 = 0, 'ALTER TABLE clinical_encounter ADD COLUMN closed_incomplete_reason VARCHAR(500) NULL DEFAULT NULL AFTER closed_incomplete_by_user_id', 'DO 0');
PREPARE s_054 FROM @sql_054; EXECUTE s_054; DEALLOCATE PREPARE s_054;

SET @col_054 = (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'clinical_encounter' AND COLUMN_NAME = 'created_by_user_id');
SET @sql_054 = IF(@col_054 = 0, 'ALTER TABLE clinical_encounter ADD COLUMN created_by_user_id INT UNSIGNED NULL DEFAULT NULL AFTER closed_incomplete_reason', 'DO 0');
PREPARE s_054 FROM @sql_054; EXECUTE s_054; DEALLOCATE PREPARE s_054;

SET @col_054 = (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'clinical_encounter' AND COLUMN_NAME = 'updated_by_user_id');
SET @sql_054 = IF(@col_054 = 0, 'ALTER TABLE clinical_encounter ADD COLUMN updated_by_user_id INT UNSIGNED NULL DEFAULT NULL AFTER created_by_user_id', 'DO 0');
PREPARE s_054 FROM @sql_054; EXECUTE s_054; DEALLOCATE PREPARE s_054;

-- Indexes & FKs on clinical_encounter
SET @idx_054 = (SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'clinical_encounter' AND INDEX_NAME = 'idx_ce_pet_status');
SET @sql_054 = IF(@idx_054 = 0, 'ALTER TABLE clinical_encounter ADD INDEX idx_ce_pet_status (pet_id, visit_status, encounter_started_at)', 'DO 0');
PREPARE s_054 FROM @sql_054; EXECUTE s_054; DEALLOCATE PREPARE s_054;

SET @idx_054 = (SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'clinical_encounter' AND INDEX_NAME = 'idx_ce_record_visit');
SET @sql_054 = IF(@idx_054 = 0, 'ALTER TABLE clinical_encounter ADD INDEX idx_ce_record_visit (medical_record_id, visit_number)', 'DO 0');
PREPARE s_054 FROM @sql_054; EXECUTE s_054; DEALLOCATE PREPARE s_054;

SET @idx_054 = (SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'clinical_encounter' AND INDEX_NAME = 'idx_ce_attending');
SET @sql_054 = IF(@idx_054 = 0, 'ALTER TABLE clinical_encounter ADD INDEX idx_ce_attending (attending_employee_id)', 'DO 0');
PREPARE s_054 FROM @sql_054; EXECUTE s_054; DEALLOCATE PREPARE s_054;

SET @fk_054 = (SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'clinical_encounter' AND CONSTRAINT_NAME = 'fk_ce_attending_emp_unit');
SET @sql_054 = IF(@fk_054 = 0, 'ALTER TABLE clinical_encounter ADD CONSTRAINT fk_ce_attending_emp_unit FOREIGN KEY (attending_employee_id, business_unit_id) REFERENCES employee (employee_id, business_unit_id) ON DELETE RESTRICT ON UPDATE RESTRICT', 'DO 0');
PREPARE s_054 FROM @sql_054; EXECUTE s_054; DEALLOCATE PREPARE s_054;

SET @fk_054 = (SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'clinical_encounter' AND CONSTRAINT_NAME = 'fk_ce_finalized_emp_unit');
SET @sql_054 = IF(@fk_054 = 0, 'ALTER TABLE clinical_encounter ADD CONSTRAINT fk_ce_finalized_emp_unit FOREIGN KEY (finalized_by_employee_id, business_unit_id) REFERENCES employee (employee_id, business_unit_id) ON DELETE RESTRICT ON UPDATE RESTRICT', 'DO 0');
PREPARE s_054 FROM @sql_054; EXECUTE s_054; DEALLOCATE PREPARE s_054;

SET @fk_054 = (SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'clinical_encounter' AND CONSTRAINT_NAME = 'fk_ce_discharge_emp_unit');
SET @sql_054 = IF(@fk_054 = 0, 'ALTER TABLE clinical_encounter ADD CONSTRAINT fk_ce_discharge_emp_unit FOREIGN KEY (discharge_issued_by_employee_id, business_unit_id) REFERENCES employee (employee_id, business_unit_id) ON DELETE RESTRICT ON UPDATE RESTRICT', 'DO 0');
PREPARE s_054 FROM @sql_054; EXECUTE s_054; DEALLOCATE PREPARE s_054;

SET @fk_054 = (SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'clinical_encounter' AND CONSTRAINT_NAME = 'fk_ce_closed_emp_unit');
SET @sql_054 = IF(@fk_054 = 0, 'ALTER TABLE clinical_encounter ADD CONSTRAINT fk_ce_closed_emp_unit FOREIGN KEY (closed_incomplete_by_employee_id, business_unit_id) REFERENCES employee (employee_id, business_unit_id) ON DELETE RESTRICT ON UPDATE RESTRICT', 'DO 0');
PREPARE s_054 FROM @sql_054; EXECUTE s_054; DEALLOCATE PREPARE s_054;

-- ============================================================================
-- 2. Add encounter_id to medical_prescription, medical_record_addenda, consultation_participants
-- ============================================================================

SET @col_054 = (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'medical_prescription' AND COLUMN_NAME = 'encounter_id');
SET @sql_054 = IF(@col_054 = 0, 'ALTER TABLE medical_prescription ADD COLUMN encounter_id INT UNSIGNED NULL DEFAULT NULL AFTER medical_record_id', 'DO 0');
PREPARE s_054 FROM @sql_054; EXECUTE s_054; DEALLOCATE PREPARE s_054;

SET @idx_054 = (SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'medical_prescription' AND INDEX_NAME = 'idx_mp_encounter_record_unit');
SET @sql_054 = IF(@idx_054 = 0, 'ALTER TABLE medical_prescription ADD INDEX idx_mp_encounter_record_unit (encounter_id, medical_record_id, business_unit_id)', 'DO 0');
PREPARE s_054 FROM @sql_054; EXECUTE s_054; DEALLOCATE PREPARE s_054;

SET @fk_054 = (SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'medical_prescription' AND CONSTRAINT_NAME = 'fk_mp_encounter_record_unit');
SET @sql_054 = IF(@fk_054 = 0, 'ALTER TABLE medical_prescription ADD CONSTRAINT fk_mp_encounter_record_unit FOREIGN KEY (encounter_id, medical_record_id, business_unit_id) REFERENCES clinical_encounter (encounter_id, medical_record_id, business_unit_id) ON DELETE RESTRICT ON UPDATE RESTRICT', 'DO 0');
PREPARE s_054 FROM @sql_054; EXECUTE s_054; DEALLOCATE PREPARE s_054;

SET @col_054 = (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'medical_record_addenda' AND COLUMN_NAME = 'encounter_id');
SET @sql_054 = IF(@col_054 = 0, 'ALTER TABLE medical_record_addenda ADD COLUMN encounter_id INT UNSIGNED NULL DEFAULT NULL AFTER medical_record_id', 'DO 0');
PREPARE s_054 FROM @sql_054; EXECUTE s_054; DEALLOCATE PREPARE s_054;

SET @idx_054 = (SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'medical_record_addenda' AND INDEX_NAME = 'idx_mra_encounter_record_unit');
SET @sql_054 = IF(@idx_054 = 0, 'ALTER TABLE medical_record_addenda ADD INDEX idx_mra_encounter_record_unit (encounter_id, medical_record_id, business_unit_id)', 'DO 0');
PREPARE s_054 FROM @sql_054; EXECUTE s_054; DEALLOCATE PREPARE s_054;

SET @fk_054 = (SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'medical_record_addenda' AND CONSTRAINT_NAME = 'fk_mra_encounter_record_unit');
SET @sql_054 = IF(@fk_054 = 0, 'ALTER TABLE medical_record_addenda ADD CONSTRAINT fk_mra_encounter_record_unit FOREIGN KEY (encounter_id, medical_record_id, business_unit_id) REFERENCES clinical_encounter (encounter_id, medical_record_id, business_unit_id) ON DELETE RESTRICT ON UPDATE RESTRICT', 'DO 0');
PREPARE s_054 FROM @sql_054; EXECUTE s_054; DEALLOCATE PREPARE s_054;

SET @col_054 = (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'consultation_participants' AND COLUMN_NAME = 'encounter_id');
SET @sql_054 = IF(@col_054 = 0, 'ALTER TABLE consultation_participants ADD COLUMN encounter_id INT UNSIGNED NULL DEFAULT NULL AFTER medical_record_id', 'DO 0');
PREPARE s_054 FROM @sql_054; EXECUTE s_054; DEALLOCATE PREPARE s_054;

SET @idx_054 = (SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'consultation_participants' AND INDEX_NAME = 'idx_cp_encounter_record_unit');
SET @sql_054 = IF(@idx_054 = 0, 'ALTER TABLE consultation_participants ADD INDEX idx_cp_encounter_record_unit (encounter_id, medical_record_id, business_unit_id)', 'DO 0');
PREPARE s_054 FROM @sql_054; EXECUTE s_054; DEALLOCATE PREPARE s_054;

SET @fk_054 = (SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'consultation_participants' AND CONSTRAINT_NAME = 'fk_cp_encounter_record_unit');
SET @sql_054 = IF(@fk_054 = 0, 'ALTER TABLE consultation_participants ADD CONSTRAINT fk_cp_encounter_record_unit FOREIGN KEY (encounter_id, medical_record_id, business_unit_id) REFERENCES clinical_encounter (encounter_id, medical_record_id, business_unit_id) ON DELETE RESTRICT ON UPDATE RESTRICT', 'DO 0');
PREPARE s_054 FROM @sql_054; EXECUTE s_054; DEALLOCATE PREPARE s_054;

-- ============================================================================
-- 3. Backfill clinical_encounter rows & lifecycle columns BEFORE consolidation
-- ============================================================================

-- 3a. Materialize a clinical_encounter row for any legacy 034 medical_record lacking one
INSERT INTO clinical_encounter (
    medical_record_id,
    business_unit_id,
    pet_id,
    customer_id,
    appointment_id,
    appointment_pet_id,
    encounter_type,
    visit_number,
    encounter_started_at,
    visit_status,
    attending_employee_id,
    assessment_stage,
    chief_complaint,
    initial_assessment_completed_at,
    is_locked,
    locked_at,
    locked_by_employee_id,
    presenting_complaint,
    weight_kg,
    temperature_c,
    heart_rate_bpm,
    respiratory_rate_rpm,
    hydration_status,
    crt_seconds,
    mucous_membranes,
    body_condition_score,
    intake_status,
    vet_exam_findings,
    examined_by_employee_id,
    examined_at,
    soap_assessment,
    soap_plan,
    declined_diagnostics_notes,
    home_care_instructions,
    warning_signs,
    follow_up_instructions,
    recommended_follow_up_date,
    revisit_required,
    discharge_issued_by_employee_id,
    discharge_issued_at,
    finalized_at,
    finalized_by_employee_id,
    finalized_by_user_id,
    finalization_type,
    has_post_finalization_addendum,
    closed_incomplete_at,
    closed_incomplete_by_employee_id,
    closed_incomplete_by_user_id,
    closed_incomplete_reason,
    created_by_user_id,
    updated_by_user_id,
    created_at,
    updated_at
)
SELECT
    mr.medical_record_id,
    mr.business_unit_id,
    mr.pet_id,
    mr.customer_id,
    mr.appointment_id,
    mr.appointment_pet_id,
    'INITIAL',
    1,
    mr.encounter_started_at,
    IF(mr.record_status = 'REVISED', 'FINALIZED', mr.record_status),
    mr.attending_employee_id,
    mr.assessment_stage,
    mr.chief_complaint,
    mr.initial_assessment_completed_at,
    IF(mr.record_status IN ('FINALIZED', 'REVISED', 'CLOSED_INCOMPLETE'), 1, 0),
    COALESCE(mr.finalized_at, mr.closed_incomplete_at),
    COALESCE(mr.finalized_by_employee_id, mr.closed_incomplete_by_employee_id),
    COALESCE(mr.soap_subjective, mr.chief_complaint),
    mr.weight_kg,
    mr.temperature_c,
    mr.heart_rate_bpm,
    mr.respiratory_rate_rpm,
    mr.hydration_status,
    mr.crt_seconds,
    mr.mucous_membranes,
    mr.body_condition_score,
    IF(mr.record_status IN ('FINALIZED', 'REVISED'), 'COMPLETED', 'DRAFT'),
    COALESCE(mr.soap_objective, mr.physical_notes),
    mr.attending_employee_id,
    COALESCE(mr.finalized_at, mr.encounter_started_at),
    mr.soap_assessment,
    mr.soap_plan,
    mr.declined_diagnostics_notes,
    mr.home_care_instructions,
    mr.warning_signs,
    mr.follow_up_instructions,
    mr.recommended_follow_up_date,
    mr.revisit_required,
    mr.discharge_issued_by_employee_id,
    mr.discharge_issued_at,
    mr.finalized_at,
    mr.finalized_by_employee_id,
    mr.finalized_by_user_id,
    mr.finalization_type,
    mr.has_post_finalization_addendum,
    mr.closed_incomplete_at,
    mr.closed_incomplete_by_employee_id,
    mr.closed_incomplete_by_user_id,
    mr.closed_incomplete_reason,
    mr.created_by_user_id,
    mr.updated_by_user_id,
    mr.created_at,
    mr.updated_at
FROM medical_record mr
WHERE mr.business_unit_id = 2
  AND NOT EXISTS (
      SELECT 1
      FROM clinical_encounter ce
      WHERE ce.medical_record_id = mr.medical_record_id
        AND ce.business_unit_id = mr.business_unit_id
  );

-- 3b. Copy parent medical_record lifecycle columns onto existing clinical_encounter rows (first run only)
SET @sql_backfill_ce_054 = IF(
    @is_first_run_054 = 1,
    "UPDATE clinical_encounter ce
     JOIN medical_record mr
       ON mr.medical_record_id = ce.medical_record_id
      AND mr.business_unit_id = ce.business_unit_id
     SET ce.visit_status = IF(mr.record_status = 'REVISED', 'FINALIZED', mr.record_status),
         ce.attending_employee_id = COALESCE(ce.attending_employee_id, mr.attending_employee_id),
         ce.assessment_stage = mr.assessment_stage,
         ce.chief_complaint = COALESCE(ce.chief_complaint, mr.chief_complaint),
         ce.initial_assessment_completed_at = COALESCE(ce.initial_assessment_completed_at, mr.initial_assessment_completed_at),
         ce.appointment_id = COALESCE(ce.appointment_id, mr.appointment_id),
         ce.appointment_pet_id = COALESCE(ce.appointment_pet_id, mr.appointment_pet_id),
         ce.soap_assessment = COALESCE(ce.soap_assessment, mr.soap_assessment),
         ce.soap_plan = COALESCE(ce.soap_plan, mr.soap_plan),
         ce.declined_diagnostics_notes = COALESCE(ce.declined_diagnostics_notes, mr.declined_diagnostics_notes),
         ce.home_care_instructions = COALESCE(ce.home_care_instructions, mr.home_care_instructions),
         ce.warning_signs = COALESCE(ce.warning_signs, mr.warning_signs),
         ce.follow_up_instructions = COALESCE(ce.follow_up_instructions, mr.follow_up_instructions),
         ce.recommended_follow_up_date = COALESCE(ce.recommended_follow_up_date, mr.recommended_follow_up_date),
         ce.revisit_required = IF(ce.revisit_required = 1, 1, mr.revisit_required),
         ce.discharge_issued_by_employee_id = COALESCE(ce.discharge_issued_by_employee_id, mr.discharge_issued_by_employee_id),
         ce.discharge_issued_at = COALESCE(ce.discharge_issued_at, mr.discharge_issued_at),
         ce.finalized_at = COALESCE(ce.finalized_at, mr.finalized_at),
         ce.finalized_by_employee_id = COALESCE(ce.finalized_by_employee_id, mr.finalized_by_employee_id),
         ce.finalized_by_user_id = COALESCE(ce.finalized_by_user_id, mr.finalized_by_user_id),
         ce.finalization_type = COALESCE(ce.finalization_type, mr.finalization_type),
         ce.has_post_finalization_addendum = IF(ce.has_post_finalization_addendum = 1, 1, mr.has_post_finalization_addendum),
         ce.closed_incomplete_at = COALESCE(ce.closed_incomplete_at, mr.closed_incomplete_at),
         ce.closed_incomplete_by_employee_id = COALESCE(ce.closed_incomplete_by_employee_id, mr.closed_incomplete_by_employee_id),
         ce.closed_incomplete_by_user_id = COALESCE(ce.closed_incomplete_by_user_id, mr.closed_incomplete_by_user_id),
         ce.closed_incomplete_reason = COALESCE(ce.closed_incomplete_reason, mr.closed_incomplete_reason),
         ce.created_by_user_id = COALESCE(ce.created_by_user_id, mr.created_by_user_id),
         ce.updated_by_user_id = COALESCE(ce.updated_by_user_id, mr.updated_by_user_id)
     WHERE ce.business_unit_id = 2",
    'DO 0'
);
PREPARE s_backfill_ce_054 FROM @sql_backfill_ce_054; EXECUTE s_backfill_ce_054; DEALLOCATE PREPARE s_backfill_ce_054;

-- 3c. Backfill NULL encounter_id on all child tables before re-parenting
UPDATE medical_record_revision mrr
JOIN (
    SELECT medical_record_id, MAX(encounter_id) AS enc_id
    FROM clinical_encounter
    WHERE business_unit_id = 2
    GROUP BY medical_record_id
) ce_map ON ce_map.medical_record_id = mrr.medical_record_id
SET mrr.encounter_id = ce_map.enc_id
WHERE mrr.encounter_id IS NULL
  AND mrr.business_unit_id = 2;

UPDATE medical_treatment mt
JOIN (
    SELECT medical_record_id, MAX(encounter_id) AS enc_id
    FROM clinical_encounter
    WHERE business_unit_id = 2
    GROUP BY medical_record_id
) ce_map ON ce_map.medical_record_id = mt.medical_record_id
SET mt.encounter_id = ce_map.enc_id
WHERE mt.encounter_id IS NULL
  AND mt.business_unit_id = 2;

UPDATE medical_diagnostic_test mdt
JOIN (
    SELECT medical_record_id, MAX(encounter_id) AS enc_id
    FROM clinical_encounter
    WHERE business_unit_id = 2
    GROUP BY medical_record_id
) ce_map ON ce_map.medical_record_id = mdt.medical_record_id
SET mdt.encounter_id = ce_map.enc_id
WHERE mdt.encounter_id IS NULL
  AND mdt.business_unit_id = 2;

UPDATE medical_prescription mp
JOIN (
    SELECT medical_record_id, MAX(encounter_id) AS enc_id
    FROM clinical_encounter
    WHERE business_unit_id = 2
    GROUP BY medical_record_id
) ce_map ON ce_map.medical_record_id = mp.medical_record_id
SET mp.encounter_id = ce_map.enc_id
WHERE mp.encounter_id IS NULL
  AND mp.business_unit_id = 2;

UPDATE medical_record_addenda mra
JOIN (
    SELECT medical_record_id, MAX(encounter_id) AS enc_id
    FROM clinical_encounter
    WHERE business_unit_id = 2
    GROUP BY medical_record_id
) ce_map ON ce_map.medical_record_id = mra.medical_record_id
SET mra.encounter_id = ce_map.enc_id
WHERE mra.encounter_id IS NULL
  AND mra.business_unit_id = 2;

UPDATE consultation_participants cp
JOIN (
    SELECT medical_record_id, MAX(encounter_id) AS enc_id
    FROM clinical_encounter
    WHERE business_unit_id = 2
    GROUP BY medical_record_id
) ce_map ON ce_map.medical_record_id = cp.medical_record_id
SET cp.encounter_id = ce_map.enc_id
WHERE cp.encounter_id IS NULL
  AND cp.business_unit_id = 2;

-- Switch consultation_participants unique key from (medical_record_id, employee_id) to (encounter_id, employee_id)
SET @idx_054 = (SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'consultation_participants' AND INDEX_NAME = 'uk_cp_enc_emp');
SET @sql_054 = IF(@idx_054 = 0, 'ALTER TABLE consultation_participants ADD UNIQUE KEY uk_cp_enc_emp (encounter_id, employee_id)', 'DO 0');
PREPARE s_054 FROM @sql_054; EXECUTE s_054; DEALLOCATE PREPARE s_054;

SET @idx_054 = (SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'consultation_participants' AND INDEX_NAME = 'uk_cp_record_emp');
SET @sql_054 = IF(@idx_054 > 0, 'ALTER TABLE consultation_participants DROP INDEX uk_cp_record_emp', 'DO 0');
PREPARE s_054 FROM @sql_054; EXECUTE s_054; DEALLOCATE PREPARE s_054;

-- ============================================================================
-- 4. Consolidate duplicate medical_record rows per pet_id into earliest MR
-- ============================================================================

DROP TEMPORARY TABLE IF EXISTS tmp_mr_consolidation_054;

CREATE TEMPORARY TABLE tmp_mr_consolidation_054 (
    dup_mr_id INT UNSIGNED NOT NULL PRIMARY KEY,
    canon_mr_id INT UNSIGNED NOT NULL
) ENGINE=InnoDB;

INSERT INTO tmp_mr_consolidation_054 (dup_mr_id, canon_mr_id)
SELECT mr.medical_record_id AS dup_mr_id,
       canon.canon_mr_id
FROM medical_record mr
JOIN (
    SELECT pet_id, MIN(medical_record_id) AS canon_mr_id
    FROM medical_record
    GROUP BY pet_id
    HAVING COUNT(*) > 1
) canon ON canon.pet_id = mr.pet_id
WHERE mr.medical_record_id <> canon.canon_mr_id;

-- Offset revision_number on rows being re-parented so (medical_record_id, revision_number) never collides
UPDATE medical_record_revision mrr
JOIN tmp_mr_consolidation_054 m ON m.dup_mr_id = mrr.medical_record_id
SET mrr.revision_number = mrr.revision_number + (m.dup_mr_id * 1000);

-- Prevent report_series_key collisions if two merged MRs share the same series key
UPDATE diagnostic_report_file drf
JOIN tmp_mr_consolidation_054 m ON m.dup_mr_id = drf.medical_record_id
SET drf.report_series_key = LEFT(CONCAT('mr', m.dup_mr_id, '-', drf.report_series_key), 64)
WHERE EXISTS (
    SELECT 1
    FROM (SELECT medical_record_id, report_series_key FROM diagnostic_report_file) existing_drf
    WHERE existing_drf.medical_record_id = m.canon_mr_id
      AND existing_drf.report_series_key = drf.report_series_key
);

SET FOREIGN_KEY_CHECKS = 0;

UPDATE clinical_encounter ce
JOIN tmp_mr_consolidation_054 m ON m.dup_mr_id = ce.medical_record_id
SET ce.medical_record_id = m.canon_mr_id;

UPDATE medical_record_revision mrr
JOIN tmp_mr_consolidation_054 m ON m.dup_mr_id = mrr.medical_record_id
SET mrr.medical_record_id = m.canon_mr_id;

UPDATE medical_record_addenda mra
JOIN tmp_mr_consolidation_054 m ON m.dup_mr_id = mra.medical_record_id
SET mra.medical_record_id = m.canon_mr_id;

UPDATE medical_treatment mt
JOIN tmp_mr_consolidation_054 m ON m.dup_mr_id = mt.medical_record_id
SET mt.medical_record_id = m.canon_mr_id;

UPDATE medical_diagnostic_test mdt
JOIN tmp_mr_consolidation_054 m ON m.dup_mr_id = mdt.medical_record_id
SET mdt.medical_record_id = m.canon_mr_id;

UPDATE diagnostic_report_file drf
JOIN tmp_mr_consolidation_054 m ON m.dup_mr_id = drf.medical_record_id
SET drf.medical_record_id = m.canon_mr_id;

UPDATE diagnostic_test_report_file dtrf
JOIN tmp_mr_consolidation_054 m ON m.dup_mr_id = dtrf.medical_record_id
SET dtrf.medical_record_id = m.canon_mr_id;

UPDATE medical_prescription mp
JOIN tmp_mr_consolidation_054 m ON m.dup_mr_id = mp.medical_record_id
SET mp.medical_record_id = m.canon_mr_id;

UPDATE consultation_participants cp
JOIN tmp_mr_consolidation_054 m ON m.dup_mr_id = cp.medical_record_id
SET cp.medical_record_id = m.canon_mr_id;

DELETE mr
FROM medical_record mr
JOIN tmp_mr_consolidation_054 m ON m.dup_mr_id = mr.medical_record_id;

SET FOREIGN_KEY_CHECKS = 1;

DROP TEMPORARY TABLE IF EXISTS tmp_mr_consolidation_054;

-- ============================================================================
-- 5. Assign sequential visit_number (1..N) per medical_record_id chronologically
-- ============================================================================

UPDATE clinical_encounter ce
JOIN (
    SELECT encounter_id,
           ROW_NUMBER() OVER (
               PARTITION BY medical_record_id
               ORDER BY encounter_started_at ASC, encounter_id ASC
           ) AS seq_num
    FROM clinical_encounter
) ranked ON ranked.encounter_id = ce.encounter_id
SET ce.visit_number = ranked.seq_num;

-- ============================================================================
-- 6. Enforce strictly 1:1 Patient-to-MR with UNIQUE(pet_id) on medical_record
-- ============================================================================

SET @uq_054 = (
    SELECT COUNT(*)
    FROM information_schema.STATISTICS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'medical_record'
      AND INDEX_NAME = 'uq_mr_pet_id'
);
SET @sql_054 = IF(
    @uq_054 = 0,
    'ALTER TABLE medical_record ADD UNIQUE KEY uq_mr_pet_id (pet_id)',
    'DO 0'
);
PREPARE s_054 FROM @sql_054; EXECUTE s_054; DEALLOCATE PREPARE s_054;
