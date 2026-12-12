-- Migration 048: Veterinary Clinic Clinical Workflow Schema Extension
-- Extends existing clinical tables (medical_record, medical_record_revision,
-- medical_diagnostic_test, medical_treatment, medical_prescription, business_settings)
-- and adds 3 new tables (clinical_encounter, diagnostic_report_file, diagnostic_test_report_file).
-- Reversible companion: database/migrations/down/048_veterinary_clinical_workflow.down.sql
--
-- Guardrails:
--   - Parses cleanly with database/migrate.php (";\n" statement delimiter, no triggers/procedures).
--   - Session timezone forced to UTC ('+00:00'); all new DATETIME columns store UTC timestamps.
--   - Strict Veterinary Clinic unit-2 isolation (business_unit_id = 2 CHECK + composite FKs).
--   - Upgrades Migration 035 child-table FKs from ON DELETE CASCADE to ON DELETE RESTRICT.
--   - Preserves all legacy vitals/SOAP columns on medical_record unchanged (deprecated, never dropped/overwritten).
--   - Four-way operational independence: Clinical Finalization, Appointment Completion,
--     Invoice Payment, and Medication Collection remain strictly decoupled.

SET time_zone = '+00:00';

-- ============================================================================
-- 0. Preflight checks BEFORE any DDL or DML changes
-- ============================================================================

SET @prereq_048_tables = (
    SELECT COUNT(*)
    FROM information_schema.TABLES
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME IN (
          'business_unit',
          'business_settings',
          'user_account',
          'employee',
          'customer',
          'pet',
          'appointment',
          'appointment_pet',
          'medical_record',
          'medical_record_revision',
          'medical_diagnostic_test',
          'medical_treatment',
          'medical_prescription'
      )
);
SET @sql_pf_tables_048 = IF(
    @prereq_048_tables < 13,
    'ABORT_MIG_048: required prerequisite tables missing (apply Migrations 001-035 first)',
    'DO 0'
);
PREPARE s_pf_tables_048 FROM @sql_pf_tables_048;
EXECUTE s_pf_tables_048;
DEALLOCATE PREPARE s_pf_tables_048;

SET @vet_unit_id_048 = (
    SELECT business_unit_id
    FROM business_unit
    WHERE business_unit_id = 2
    LIMIT 1
);
SET @sql_pf_unit_048 = IF(
    @vet_unit_id_048 IS NULL,
    'ABORT_MIG_048: Veterinary Clinic business unit (ID 2) missing',
    'DO 0'
);
PREPARE s_pf_unit_048 FROM @sql_pf_unit_048;
EXECUTE s_pf_unit_048;
DEALLOCATE PREPARE s_pf_unit_048;

SET @prereq_048_uqs = (
    SELECT COUNT(DISTINCT CONCAT(TABLE_NAME, '.', INDEX_NAME))
    FROM information_schema.STATISTICS
    WHERE TABLE_SCHEMA = DATABASE()
      AND (
          (TABLE_NAME = 'employee' AND INDEX_NAME = 'uq_employee_id_unit')
          OR (TABLE_NAME = 'appointment' AND INDEX_NAME = 'uq_appt_id_unit_customer')
          OR (TABLE_NAME = 'appointment_pet' AND INDEX_NAME = 'uq_appt_pet_id_appt_pet')
          OR (TABLE_NAME = 'medical_record' AND INDEX_NAME = 'uq_mr_id_unit')
          OR (TABLE_NAME = 'medical_record' AND INDEX_NAME = 'uq_mr_id_unit_pet')
          OR (TABLE_NAME = 'medical_record' AND INDEX_NAME = 'uq_mr_id_unit_pet_cust')
      )
);
SET @sql_pf_uqs_048 = IF(
    @prereq_048_uqs < 6,
    'ABORT_MIG_048: Migration 035 composite unique keys missing (apply Migration 035 first)',
    'DO 0'
);
PREPARE s_pf_uqs_048 FROM @sql_pf_uqs_048;
EXECUTE s_pf_uqs_048;
DEALLOCATE PREPARE s_pf_uqs_048;

-- ============================================================================
-- A. Extend medical_record
--    Legacy vitals and SOAP columns from Migration 034 are preserved unchanged
--    (deprecated for new encounter-based records; retained for legacy compatibility).
-- ============================================================================

-- A.1 Chronological floor & header anchor
SET @col_048 = (
    SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'medical_record' AND COLUMN_NAME = 'encounter_started_at'
);
SET @sql_048 = IF(
    @col_048 = 0,
    'ALTER TABLE medical_record ADD COLUMN encounter_started_at DATETIME NULL DEFAULT NULL AFTER consultation_date',
    'DO 0'
);
PREPARE stmt_048 FROM @sql_048;
EXECUTE stmt_048;
DEALLOCATE PREPARE stmt_048;

UPDATE medical_record
SET encounter_started_at = COALESCE(created_at, TIMESTAMP(consultation_date))
WHERE encounter_started_at IS NULL;

SET @null_started_048 = (
    SELECT COUNT(*) FROM medical_record WHERE encounter_started_at IS NULL
);
SET @sql_048 = IF(
    @null_started_048 > 0,
    'ABORT_MIG_048: medical_record.encounter_started_at contains NULL rows after backfill',
    'DO 0'
);
PREPARE stmt_048 FROM @sql_048;
EXECUTE stmt_048;
DEALLOCATE PREPARE stmt_048;

SET @is_nullable_048 = (
    SELECT IS_NULLABLE FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'medical_record' AND COLUMN_NAME = 'encounter_started_at'
    LIMIT 1
);
SET @sql_048 = IF(
    @is_nullable_048 = 'YES',
    'ALTER TABLE medical_record MODIFY COLUMN encounter_started_at DATETIME NOT NULL',
    'DO 0'
);
PREPARE stmt_048 FROM @sql_048;
EXECUTE stmt_048;
DEALLOCATE PREPARE stmt_048;

SET @col_048 = (
    SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'medical_record' AND COLUMN_NAME = 'initial_assessment_completed_at'
);
SET @sql_048 = IF(
    @col_048 = 0,
    'ALTER TABLE medical_record ADD COLUMN initial_assessment_completed_at DATETIME NULL DEFAULT NULL AFTER encounter_started_at',
    'DO 0'
);
PREPARE stmt_048 FROM @sql_048;
EXECUTE stmt_048;
DEALLOCATE PREPARE stmt_048;

-- A.2 Distinct terminal states & Section 03 status / refused diagnostics
SET @has_closed_enum_048 = (
    SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'medical_record'
      AND COLUMN_NAME = 'record_status'
      AND COLUMN_TYPE LIKE '%''CLOSED_INCOMPLETE''%'
);
SET @sql_048 = IF(
    @has_closed_enum_048 = 0,
    "ALTER TABLE medical_record MODIFY COLUMN record_status ENUM('IN_PROGRESS','AWAITING_TEST_RESULTS','FINALIZED','REVISED','CLOSED_INCOMPLETE') NOT NULL DEFAULT 'IN_PROGRESS'",
    'DO 0'
);
PREPARE stmt_048 FROM @sql_048;
EXECUTE stmt_048;
DEALLOCATE PREPARE stmt_048;

SET @col_048 = (
    SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'medical_record' AND COLUMN_NAME = 'assessment_stage'
);
SET @sql_048 = IF(
    @col_048 = 0,
    "ALTER TABLE medical_record ADD COLUMN assessment_stage ENUM('PRELIMINARY','INTERIM','CONFIRMED') NOT NULL DEFAULT 'PRELIMINARY' AFTER record_status",
    'DO 0'
);
PREPARE stmt_048 FROM @sql_048;
EXECUTE stmt_048;
DEALLOCATE PREPARE stmt_048;

SET @col_048 = (
    SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'medical_record' AND COLUMN_NAME = 'declined_diagnostics_notes'
);
SET @sql_048 = IF(
    @col_048 = 0,
    'ALTER TABLE medical_record ADD COLUMN declined_diagnostics_notes TEXT NULL AFTER soap_plan',
    'DO 0'
);
PREPARE stmt_048 FROM @sql_048;
EXECUTE stmt_048;
DEALLOCATE PREPARE stmt_048;

SET @col_048 = (
    SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'medical_record' AND COLUMN_NAME = 'has_post_finalization_addendum'
);
SET @sql_048 = IF(
    @col_048 = 0,
    'ALTER TABLE medical_record ADD COLUMN has_post_finalization_addendum TINYINT(1) NOT NULL DEFAULT 0 AFTER revision_count',
    'DO 0'
);
PREPARE stmt_048 FROM @sql_048;
EXECUTE stmt_048;
DEALLOCATE PREPARE stmt_048;

SET @col_048 = (
    SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'medical_record' AND COLUMN_NAME = 'closed_incomplete_at'
);
SET @sql_048 = IF(
    @col_048 = 0,
    'ALTER TABLE medical_record ADD COLUMN closed_incomplete_at DATETIME NULL DEFAULT NULL AFTER last_revised_by_user_id',
    'DO 0'
);
PREPARE stmt_048 FROM @sql_048;
EXECUTE stmt_048;
DEALLOCATE PREPARE stmt_048;

SET @col_048 = (
    SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'medical_record' AND COLUMN_NAME = 'closed_incomplete_by_employee_id'
);
SET @sql_048 = IF(
    @col_048 = 0,
    'ALTER TABLE medical_record ADD COLUMN closed_incomplete_by_employee_id INT UNSIGNED NULL DEFAULT NULL AFTER closed_incomplete_at',
    'DO 0'
);
PREPARE stmt_048 FROM @sql_048;
EXECUTE stmt_048;
DEALLOCATE PREPARE stmt_048;

SET @col_048 = (
    SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'medical_record' AND COLUMN_NAME = 'closed_incomplete_by_user_id'
);
SET @sql_048 = IF(
    @col_048 = 0,
    'ALTER TABLE medical_record ADD COLUMN closed_incomplete_by_user_id INT UNSIGNED NULL DEFAULT NULL AFTER closed_incomplete_by_employee_id',
    'DO 0'
);
PREPARE stmt_048 FROM @sql_048;
EXECUTE stmt_048;
DEALLOCATE PREPARE stmt_048;

SET @col_048 = (
    SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'medical_record' AND COLUMN_NAME = 'closed_incomplete_reason'
);
SET @sql_048 = IF(
    @col_048 = 0,
    'ALTER TABLE medical_record ADD COLUMN closed_incomplete_reason VARCHAR(500) NULL DEFAULT NULL AFTER closed_incomplete_by_user_id',
    'DO 0'
);
PREPARE stmt_048 FROM @sql_048;
EXECUTE stmt_048;
DEALLOCATE PREPARE stmt_048;

-- A.3 Section 06 consultation-level discharge instructions
SET @col_048 = (
    SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'medical_record' AND COLUMN_NAME = 'home_care_instructions'
);
SET @sql_048 = IF(
    @col_048 = 0,
    'ALTER TABLE medical_record ADD COLUMN home_care_instructions TEXT NULL AFTER closed_incomplete_reason',
    'DO 0'
);
PREPARE stmt_048 FROM @sql_048;
EXECUTE stmt_048;
DEALLOCATE PREPARE stmt_048;

SET @col_048 = (
    SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'medical_record' AND COLUMN_NAME = 'warning_signs'
);
SET @sql_048 = IF(
    @col_048 = 0,
    'ALTER TABLE medical_record ADD COLUMN warning_signs TEXT NULL AFTER home_care_instructions',
    'DO 0'
);
PREPARE stmt_048 FROM @sql_048;
EXECUTE stmt_048;
DEALLOCATE PREPARE stmt_048;

SET @col_048 = (
    SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'medical_record' AND COLUMN_NAME = 'follow_up_instructions'
);
SET @sql_048 = IF(
    @col_048 = 0,
    'ALTER TABLE medical_record ADD COLUMN follow_up_instructions TEXT NULL AFTER warning_signs',
    'DO 0'
);
PREPARE stmt_048 FROM @sql_048;
EXECUTE stmt_048;
DEALLOCATE PREPARE stmt_048;

SET @col_048 = (
    SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'medical_record' AND COLUMN_NAME = 'recommended_follow_up_date'
);
SET @sql_048 = IF(
    @col_048 = 0,
    'ALTER TABLE medical_record ADD COLUMN recommended_follow_up_date DATE NULL DEFAULT NULL AFTER follow_up_instructions',
    'DO 0'
);
PREPARE stmt_048 FROM @sql_048;
EXECUTE stmt_048;
DEALLOCATE PREPARE stmt_048;

SET @col_048 = (
    SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'medical_record' AND COLUMN_NAME = 'revisit_required'
);
SET @sql_048 = IF(
    @col_048 = 0,
    'ALTER TABLE medical_record ADD COLUMN revisit_required TINYINT(1) NOT NULL DEFAULT 0 AFTER recommended_follow_up_date',
    'DO 0'
);
PREPARE stmt_048 FROM @sql_048;
EXECUTE stmt_048;
DEALLOCATE PREPARE stmt_048;

SET @col_048 = (
    SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'medical_record' AND COLUMN_NAME = 'discharge_issued_by_employee_id'
);
SET @sql_048 = IF(
    @col_048 = 0,
    'ALTER TABLE medical_record ADD COLUMN discharge_issued_by_employee_id INT UNSIGNED NULL DEFAULT NULL AFTER revisit_required',
    'DO 0'
);
PREPARE stmt_048 FROM @sql_048;
EXECUTE stmt_048;
DEALLOCATE PREPARE stmt_048;

SET @col_048 = (
    SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'medical_record' AND COLUMN_NAME = 'discharge_issued_at'
);
SET @sql_048 = IF(
    @col_048 = 0,
    'ALTER TABLE medical_record ADD COLUMN discharge_issued_at DATETIME NULL DEFAULT NULL AFTER discharge_issued_by_employee_id',
    'DO 0'
);
PREPARE stmt_048 FROM @sql_048;
EXECUTE stmt_048;
DEALLOCATE PREPARE stmt_048;

-- A.4 medical_record FKs and supporting index
SET @fk_048 = (
    SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS
    WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'medical_record' AND CONSTRAINT_NAME = 'fk_mr_closed_emp_unit'
);
SET @sql_048 = IF(
    @fk_048 = 0,
    'ALTER TABLE medical_record ADD CONSTRAINT fk_mr_closed_emp_unit FOREIGN KEY (closed_incomplete_by_employee_id, business_unit_id) REFERENCES employee (employee_id, business_unit_id) ON DELETE RESTRICT ON UPDATE RESTRICT',
    'DO 0'
);
PREPARE stmt_048 FROM @sql_048;
EXECUTE stmt_048;
DEALLOCATE PREPARE stmt_048;

SET @fk_048 = (
    SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS
    WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'medical_record' AND CONSTRAINT_NAME = 'fk_mr_closed_user'
);
SET @sql_048 = IF(
    @fk_048 = 0,
    'ALTER TABLE medical_record ADD CONSTRAINT fk_mr_closed_user FOREIGN KEY (closed_incomplete_by_user_id) REFERENCES user_account (user_account_id) ON DELETE RESTRICT ON UPDATE RESTRICT',
    'DO 0'
);
PREPARE stmt_048 FROM @sql_048;
EXECUTE stmt_048;
DEALLOCATE PREPARE stmt_048;

SET @fk_048 = (
    SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS
    WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'medical_record' AND CONSTRAINT_NAME = 'fk_mr_discharge_emp_unit'
);
SET @sql_048 = IF(
    @fk_048 = 0,
    'ALTER TABLE medical_record ADD CONSTRAINT fk_mr_discharge_emp_unit FOREIGN KEY (discharge_issued_by_employee_id, business_unit_id) REFERENCES employee (employee_id, business_unit_id) ON DELETE RESTRICT ON UPDATE RESTRICT',
    'DO 0'
);
PREPARE stmt_048 FROM @sql_048;
EXECUTE stmt_048;
DEALLOCATE PREPARE stmt_048;

SET @idx_048 = (
    SELECT COUNT(*) FROM information_schema.STATISTICS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'medical_record' AND INDEX_NAME = 'idx_mr_unit_status_started'
);
SET @sql_048 = IF(
    @idx_048 = 0,
    'ALTER TABLE medical_record ADD INDEX idx_mr_unit_status_started (business_unit_id, record_status, encounter_started_at)',
    'DO 0'
);
PREPARE stmt_048 FROM @sql_048;
EXECUTE stmt_048;
DEALLOCATE PREPARE stmt_048;

-- ============================================================================
-- B. New Table: clinical_encounter (Sections 01 & 02 Append-Only Date Tabs)
-- ============================================================================

CREATE TABLE IF NOT EXISTS clinical_encounter (
    encounter_id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    medical_record_id INT UNSIGNED NOT NULL,
    business_unit_id INT UNSIGNED NOT NULL DEFAULT 2,
    pet_id INT UNSIGNED NOT NULL,
    customer_id INT UNSIGNED NOT NULL,
    appointment_id INT UNSIGNED NULL DEFAULT NULL,
    appointment_pet_id INT UNSIGNED NULL DEFAULT NULL,
    encounter_type ENUM('INITIAL','SAME_DAY_RETURN','REVISIT') NOT NULL DEFAULT 'INITIAL',
    encounter_started_at DATETIME NOT NULL,
    is_locked TINYINT(1) NOT NULL DEFAULT 0,
    locked_at DATETIME NULL DEFAULT NULL,
    locked_by_employee_id INT UNSIGNED NULL DEFAULT NULL,

    -- Section 01: Nurse Intake
    presenting_complaint TEXT NULL,
    symptom_onset VARCHAR(255) NULL DEFAULT NULL,
    medical_history TEXT NULL,
    current_medications TEXT NULL,
    known_allergies TEXT NULL,
    additional_details TEXT NULL,
    weight_kg DECIMAL(6,2) NULL DEFAULT NULL,
    temperature_c DECIMAL(4,1) NULL DEFAULT NULL,
    heart_rate_bpm SMALLINT UNSIGNED NULL DEFAULT NULL,
    respiratory_rate_rpm SMALLINT UNSIGNED NULL DEFAULT NULL,
    hydration_status VARCHAR(80) NULL DEFAULT NULL,
    crt_seconds VARCHAR(40) NULL DEFAULT NULL,
    mucous_membranes VARCHAR(80) NULL DEFAULT NULL,
    body_condition_score TINYINT UNSIGNED NULL DEFAULT NULL,
    weight_omitted_reason VARCHAR(255) NULL DEFAULT NULL,
    temperature_omitted_reason VARCHAR(255) NULL DEFAULT NULL,
    heart_rate_omitted_reason VARCHAR(255) NULL DEFAULT NULL,
    respiratory_rate_omitted_reason VARCHAR(255) NULL DEFAULT NULL,
    nursing_observations TEXT NULL,
    intake_status ENUM('DRAFT','COMPLETED','SKIPPED') NOT NULL DEFAULT 'DRAFT',
    intake_recorded_by_employee_id INT UNSIGNED NULL DEFAULT NULL,
    intake_completed_at DATETIME NULL DEFAULT NULL,

    -- Section 02: Vet Exam
    vet_exam_findings TEXT NULL,
    examined_by_employee_id INT UNSIGNED NULL DEFAULT NULL,
    examined_at DATETIME NULL DEFAULT NULL,

    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,

    PRIMARY KEY (encounter_id),
    UNIQUE KEY uq_ce_id_record_unit (encounter_id, medical_record_id, business_unit_id),
    KEY idx_ce_record_started (medical_record_id, encounter_started_at, encounter_id),
    KEY idx_ce_pet_started (pet_id, encounter_started_at),
    KEY idx_ce_appt (appointment_id, appointment_pet_id),
    CONSTRAINT chk_ce_vet_unit CHECK (business_unit_id = 2),
    CONSTRAINT chk_ce_appt_pair CHECK (
        (appointment_id IS NULL AND appointment_pet_id IS NULL)
        OR (appointment_id IS NOT NULL AND appointment_pet_id IS NOT NULL)
    ),
    CONSTRAINT fk_ce_business_unit FOREIGN KEY (business_unit_id)
        REFERENCES business_unit (business_unit_id) ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT fk_ce_record_unit_pet_cust FOREIGN KEY (medical_record_id, business_unit_id, pet_id, customer_id)
        REFERENCES medical_record (medical_record_id, business_unit_id, pet_id, customer_id) ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT fk_ce_appt_unit_owner FOREIGN KEY (appointment_id, business_unit_id, customer_id)
        REFERENCES appointment (appointment_id, business_unit_id, customer_id) ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT fk_ce_appt_pet_match FOREIGN KEY (appointment_pet_id, appointment_id, pet_id)
        REFERENCES appointment_pet (appointment_pet_id, appointment_id, pet_id) ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT fk_ce_locked_emp_unit FOREIGN KEY (locked_by_employee_id, business_unit_id)
        REFERENCES employee (employee_id, business_unit_id) ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT fk_ce_intake_emp_unit FOREIGN KEY (intake_recorded_by_employee_id, business_unit_id)
        REFERENCES employee (employee_id, business_unit_id) ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT fk_ce_examined_emp_unit FOREIGN KEY (examined_by_employee_id, business_unit_id)
        REFERENCES employee (employee_id, business_unit_id) ON DELETE RESTRICT ON UPDATE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci
  COMMENT='Append-only physical visit/session tabs under a Veterinary Clinic medical_record; locking enforced at application layer.';

-- ============================================================================
-- C. Extend medical_record_revision (Section 03 Tabs & Post-Finalization Addenda)
-- ============================================================================

SET @has_mrr_enum_048 = (
    SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'medical_record_revision'
      AND COLUMN_NAME = 'event_type'
      AND COLUMN_TYPE LIKE '%''POST_FINALIZATION_ADDENDUM''%'
);
SET @sql_048 = IF(
    @has_mrr_enum_048 = 0,
    "ALTER TABLE medical_record_revision MODIFY COLUMN event_type ENUM('ASSESSMENT_TAB','FINALIZED','REVISED','POST_FINALIZATION_ADDENDUM','CLOSED_INCOMPLETE','REOPENED') NOT NULL",
    'DO 0'
);
PREPARE stmt_048 FROM @sql_048;
EXECUTE stmt_048;
DEALLOCATE PREPARE stmt_048;

SET @col_048 = (
    SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'medical_record_revision' AND COLUMN_NAME = 'encounter_id'
);
SET @sql_048 = IF(
    @col_048 = 0,
    'ALTER TABLE medical_record_revision ADD COLUMN encounter_id INT UNSIGNED NULL DEFAULT NULL AFTER business_unit_id',
    'DO 0'
);
PREPARE stmt_048 FROM @sql_048;
EXECUTE stmt_048;
DEALLOCATE PREPARE stmt_048;

SET @col_048 = (
    SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'medical_record_revision' AND COLUMN_NAME = 'assessment_stage'
);
SET @sql_048 = IF(
    @col_048 = 0,
    "ALTER TABLE medical_record_revision ADD COLUMN assessment_stage ENUM('PRELIMINARY','INTERIM','CONFIRMED') NULL DEFAULT NULL AFTER event_type",
    'DO 0'
);
PREPARE stmt_048 FROM @sql_048;
EXECUTE stmt_048;
DEALLOCATE PREPARE stmt_048;

SET @idx_048 = (
    SELECT COUNT(*) FROM information_schema.STATISTICS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'medical_record_revision' AND INDEX_NAME = 'idx_mrr_encounter_record_unit'
);
SET @sql_048 = IF(
    @idx_048 = 0,
    'ALTER TABLE medical_record_revision ADD INDEX idx_mrr_encounter_record_unit (encounter_id, medical_record_id, business_unit_id)',
    'DO 0'
);
PREPARE stmt_048 FROM @sql_048;
EXECUTE stmt_048;
DEALLOCATE PREPARE stmt_048;

SET @fk_048 = (
    SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS
    WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'medical_record_revision' AND CONSTRAINT_NAME = 'fk_mrr_encounter_record_unit'
);
SET @sql_048 = IF(
    @fk_048 = 0,
    'ALTER TABLE medical_record_revision ADD CONSTRAINT fk_mrr_encounter_record_unit FOREIGN KEY (encounter_id, medical_record_id, business_unit_id) REFERENCES clinical_encounter (encounter_id, medical_record_id, business_unit_id) ON DELETE RESTRICT ON UPDATE RESTRICT',
    'DO 0'
);
PREPARE stmt_048 FROM @sql_048;
EXECUTE stmt_048;
DEALLOCATE PREPARE stmt_048;

-- Upgrade Migration 035 fk_mrr_record_unit from ON DELETE CASCADE to ON DELETE RESTRICT
SET @rc_mrr_048 = (
    SELECT COUNT(*) FROM information_schema.REFERENTIAL_CONSTRAINTS
    WHERE CONSTRAINT_SCHEMA = DATABASE()
      AND TABLE_NAME = 'medical_record_revision'
      AND CONSTRAINT_NAME = 'fk_mrr_record_unit'
      AND DELETE_RULE = 'CASCADE'
);
SET @sql_048 = IF(
    @rc_mrr_048 > 0,
    'ALTER TABLE medical_record_revision DROP FOREIGN KEY fk_mrr_record_unit',
    'DO 0'
);
PREPARE stmt_048 FROM @sql_048;
EXECUTE stmt_048;
DEALLOCATE PREPARE stmt_048;

SET @fk_048 = (
    SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS
    WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'medical_record_revision' AND CONSTRAINT_NAME = 'fk_mrr_record_unit'
);
SET @sql_048 = IF(
    @fk_048 = 0,
    'ALTER TABLE medical_record_revision ADD CONSTRAINT fk_mrr_record_unit FOREIGN KEY (medical_record_id, business_unit_id) REFERENCES medical_record (medical_record_id, business_unit_id) ON DELETE RESTRICT ON UPDATE RESTRICT',
    'DO 0'
);
PREPARE stmt_048 FROM @sql_048;
EXECUTE stmt_048;
DEALLOCATE PREPARE stmt_048;

-- ============================================================================
-- D. Extend medical_treatment (Section 04 Multi-Visit Log; decoupled from billing)
-- ============================================================================

SET @col_048 = (
    SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'medical_treatment' AND COLUMN_NAME = 'encounter_id'
);
SET @sql_048 = IF(
    @col_048 = 0,
    'ALTER TABLE medical_treatment ADD COLUMN encounter_id INT UNSIGNED NULL DEFAULT NULL AFTER medical_record_id',
    'DO 0'
);
PREPARE stmt_048 FROM @sql_048;
EXECUTE stmt_048;
DEALLOCATE PREPARE stmt_048;

SET @col_048 = (
    SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'medical_treatment' AND COLUMN_NAME = 'batch_lot_number'
);
SET @sql_048 = IF(
    @col_048 = 0,
    'ALTER TABLE medical_treatment ADD COLUMN batch_lot_number VARCHAR(80) NULL DEFAULT NULL AFTER route',
    'DO 0'
);
PREPARE stmt_048 FROM @sql_048;
EXECUTE stmt_048;
DEALLOCATE PREPARE stmt_048;

SET @col_048 = (
    SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'medical_treatment' AND COLUMN_NAME = 'owner_consent_logged'
);
SET @sql_048 = IF(
    @col_048 = 0,
    'ALTER TABLE medical_treatment ADD COLUMN owner_consent_logged TINYINT(1) NOT NULL DEFAULT 0 AFTER clinical_notes',
    'DO 0'
);
PREPARE stmt_048 FROM @sql_048;
EXECUTE stmt_048;
DEALLOCATE PREPARE stmt_048;

SET @col_048 = (
    SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'medical_treatment' AND COLUMN_NAME = 'is_locked'
);
SET @sql_048 = IF(
    @col_048 = 0,
    'ALTER TABLE medical_treatment ADD COLUMN is_locked TINYINT(1) NOT NULL DEFAULT 0 AFTER owner_consent_logged',
    'DO 0'
);
PREPARE stmt_048 FROM @sql_048;
EXECUTE stmt_048;
DEALLOCATE PREPARE stmt_048;

SET @idx_048 = (
    SELECT COUNT(*) FROM information_schema.STATISTICS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'medical_treatment' AND INDEX_NAME = 'idx_mt_encounter_record_unit'
);
SET @sql_048 = IF(
    @idx_048 = 0,
    'ALTER TABLE medical_treatment ADD INDEX idx_mt_encounter_record_unit (encounter_id, medical_record_id, business_unit_id)',
    'DO 0'
);
PREPARE stmt_048 FROM @sql_048;
EXECUTE stmt_048;
DEALLOCATE PREPARE stmt_048;

SET @fk_048 = (
    SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS
    WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'medical_treatment' AND CONSTRAINT_NAME = 'fk_mt_encounter_record_unit'
);
SET @sql_048 = IF(
    @fk_048 = 0,
    'ALTER TABLE medical_treatment ADD CONSTRAINT fk_mt_encounter_record_unit FOREIGN KEY (encounter_id, medical_record_id, business_unit_id) REFERENCES clinical_encounter (encounter_id, medical_record_id, business_unit_id) ON DELETE RESTRICT ON UPDATE RESTRICT',
    'DO 0'
);
PREPARE stmt_048 FROM @sql_048;
EXECUTE stmt_048;
DEALLOCATE PREPARE stmt_048;

-- Upgrade Migration 035 fk_mt_record_unit_pet from ON DELETE CASCADE to ON DELETE RESTRICT
SET @rc_mt_048 = (
    SELECT COUNT(*) FROM information_schema.REFERENTIAL_CONSTRAINTS
    WHERE CONSTRAINT_SCHEMA = DATABASE()
      AND TABLE_NAME = 'medical_treatment'
      AND CONSTRAINT_NAME = 'fk_mt_record_unit_pet'
      AND DELETE_RULE = 'CASCADE'
);
SET @sql_048 = IF(
    @rc_mt_048 > 0,
    'ALTER TABLE medical_treatment DROP FOREIGN KEY fk_mt_record_unit_pet',
    'DO 0'
);
PREPARE stmt_048 FROM @sql_048;
EXECUTE stmt_048;
DEALLOCATE PREPARE stmt_048;

SET @fk_048 = (
    SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS
    WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'medical_treatment' AND CONSTRAINT_NAME = 'fk_mt_record_unit_pet'
);
SET @sql_048 = IF(
    @fk_048 = 0,
    'ALTER TABLE medical_treatment ADD CONSTRAINT fk_mt_record_unit_pet FOREIGN KEY (medical_record_id, business_unit_id, pet_id) REFERENCES medical_record (medical_record_id, business_unit_id, pet_id) ON DELETE RESTRICT ON UPDATE RESTRICT',
    'DO 0'
);
PREPARE stmt_048 FROM @sql_048;
EXECUTE stmt_048;
DEALLOCATE PREPARE stmt_048;

-- ============================================================================
-- E. Extend medical_diagnostic_test + 2 New Tables (Section 05 Referrals & Reports)
-- ============================================================================

SET @col_048 = (
    SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'medical_diagnostic_test' AND COLUMN_NAME = 'encounter_id'
);
SET @sql_048 = IF(
    @col_048 = 0,
    'ALTER TABLE medical_diagnostic_test ADD COLUMN encounter_id INT UNSIGNED NULL DEFAULT NULL AFTER medical_record_id',
    'DO 0'
);
PREPARE stmt_048 FROM @sql_048;
EXECUTE stmt_048;
DEALLOCATE PREPARE stmt_048;

SET @col_048 = (
    SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'medical_diagnostic_test' AND COLUMN_NAME = 'referral_reference_code'
);
SET @sql_048 = IF(
    @col_048 = 0,
    'ALTER TABLE medical_diagnostic_test ADD COLUMN referral_reference_code VARCHAR(40) NULL DEFAULT NULL AFTER test_category',
    'DO 0'
);
PREPARE stmt_048 FROM @sql_048;
EXECUTE stmt_048;
DEALLOCATE PREPARE stmt_048;

SET @col_048 = (
    SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'medical_diagnostic_test' AND COLUMN_NAME = 'testing_location'
);
SET @sql_048 = IF(
    @col_048 = 0,
    "ALTER TABLE medical_diagnostic_test ADD COLUMN testing_location ENUM('IN_HOUSE','EXTERNAL_REFERRAL') NOT NULL DEFAULT 'IN_HOUSE' AFTER referral_reference_code",
    'DO 0'
);
PREPARE stmt_048 FROM @sql_048;
EXECUTE stmt_048;
DEALLOCATE PREPARE stmt_048;

SET @col_048 = (
    SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'medical_diagnostic_test' AND COLUMN_NAME = 'suggested_facility_name'
);
SET @sql_048 = IF(
    @col_048 = 0,
    'ALTER TABLE medical_diagnostic_test ADD COLUMN suggested_facility_name VARCHAR(200) NULL DEFAULT NULL AFTER testing_location',
    'DO 0'
);
PREPARE stmt_048 FROM @sql_048;
EXECUTE stmt_048;
DEALLOCATE PREPARE stmt_048;

SET @col_048 = (
    SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'medical_diagnostic_test' AND COLUMN_NAME = 'suggested_facility_address'
);
SET @sql_048 = IF(
    @col_048 = 0,
    'ALTER TABLE medical_diagnostic_test ADD COLUMN suggested_facility_address VARCHAR(300) NULL DEFAULT NULL AFTER suggested_facility_name',
    'DO 0'
);
PREPARE stmt_048 FROM @sql_048;
EXECUTE stmt_048;
DEALLOCATE PREPARE stmt_048;

SET @col_048 = (
    SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'medical_diagnostic_test' AND COLUMN_NAME = 'prep_instructions'
);
SET @sql_048 = IF(
    @col_048 = 0,
    'ALTER TABLE medical_diagnostic_test ADD COLUMN prep_instructions TEXT NULL AFTER suggested_facility_address',
    'DO 0'
);
PREPARE stmt_048 FROM @sql_048;
EXECUTE stmt_048;
DEALLOCATE PREPARE stmt_048;

SET @has_mdt_enum_048 = (
    SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'medical_diagnostic_test'
      AND COLUMN_NAME = 'status'
      AND COLUMN_TYPE LIKE '%''RESULTS_SUBMITTED''%'
);
SET @sql_048 = IF(
    @has_mdt_enum_048 = 0,
    "ALTER TABLE medical_diagnostic_test MODIFY COLUMN status ENUM('PENDING','IN_PROGRESS','RESULTS_SUBMITTED','COMPLETED','CANCELLED') NOT NULL DEFAULT 'PENDING'",
    'DO 0'
);
PREPARE stmt_048 FROM @sql_048;
EXECUTE stmt_048;
DEALLOCATE PREPARE stmt_048;

SET @idx_048 = (
    SELECT COUNT(*) FROM information_schema.STATISTICS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'medical_diagnostic_test' AND INDEX_NAME = 'uq_mdt_id_record_unit'
);
SET @sql_048 = IF(
    @idx_048 = 0,
    'ALTER TABLE medical_diagnostic_test ADD UNIQUE KEY uq_mdt_id_record_unit (diagnostic_test_id, medical_record_id, business_unit_id)',
    'DO 0'
);
PREPARE stmt_048 FROM @sql_048;
EXECUTE stmt_048;
DEALLOCATE PREPARE stmt_048;

SET @idx_048 = (
    SELECT COUNT(*) FROM information_schema.STATISTICS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'medical_diagnostic_test' AND INDEX_NAME = 'idx_mdt_encounter_record_unit'
);
SET @sql_048 = IF(
    @idx_048 = 0,
    'ALTER TABLE medical_diagnostic_test ADD INDEX idx_mdt_encounter_record_unit (encounter_id, medical_record_id, business_unit_id)',
    'DO 0'
);
PREPARE stmt_048 FROM @sql_048;
EXECUTE stmt_048;
DEALLOCATE PREPARE stmt_048;

SET @fk_048 = (
    SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS
    WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'medical_diagnostic_test' AND CONSTRAINT_NAME = 'fk_mdt_encounter_record_unit'
);
SET @sql_048 = IF(
    @fk_048 = 0,
    'ALTER TABLE medical_diagnostic_test ADD CONSTRAINT fk_mdt_encounter_record_unit FOREIGN KEY (encounter_id, medical_record_id, business_unit_id) REFERENCES clinical_encounter (encounter_id, medical_record_id, business_unit_id) ON DELETE RESTRICT ON UPDATE RESTRICT',
    'DO 0'
);
PREPARE stmt_048 FROM @sql_048;
EXECUTE stmt_048;
DEALLOCATE PREPARE stmt_048;

-- Upgrade Migration 035 fk_mdt_record_unit_pet from ON DELETE CASCADE to ON DELETE RESTRICT
SET @rc_mdt_048 = (
    SELECT COUNT(*) FROM information_schema.REFERENTIAL_CONSTRAINTS
    WHERE CONSTRAINT_SCHEMA = DATABASE()
      AND TABLE_NAME = 'medical_diagnostic_test'
      AND CONSTRAINT_NAME = 'fk_mdt_record_unit_pet'
      AND DELETE_RULE = 'CASCADE'
);
SET @sql_048 = IF(
    @rc_mdt_048 > 0,
    'ALTER TABLE medical_diagnostic_test DROP FOREIGN KEY fk_mdt_record_unit_pet',
    'DO 0'
);
PREPARE stmt_048 FROM @sql_048;
EXECUTE stmt_048;
DEALLOCATE PREPARE stmt_048;

SET @fk_048 = (
    SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS
    WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'medical_diagnostic_test' AND CONSTRAINT_NAME = 'fk_mdt_record_unit_pet'
);
SET @sql_048 = IF(
    @fk_048 = 0,
    'ALTER TABLE medical_diagnostic_test ADD CONSTRAINT fk_mdt_record_unit_pet FOREIGN KEY (medical_record_id, business_unit_id, pet_id) REFERENCES medical_record (medical_record_id, business_unit_id, pet_id) ON DELETE RESTRICT ON UPDATE RESTRICT',
    'DO 0'
);
PREPARE stmt_048 FROM @sql_048;
EXECUTE stmt_048;
DEALLOCATE PREPARE stmt_048;

-- New Table: diagnostic_report_file (Versioned Diagnostic Reports)
CREATE TABLE IF NOT EXISTS diagnostic_report_file (
    report_file_id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    medical_record_id INT UNSIGNED NOT NULL,
    business_unit_id INT UNSIGNED NOT NULL DEFAULT 2,
    pet_id INT UNSIGNED NOT NULL,
    report_series_key VARCHAR(64) NOT NULL,
    version_number INT UNSIGNED NOT NULL,
    is_active TINYINT(1) NOT NULL DEFAULT 1,
    superseded_by_file_id INT UNSIGNED NULL DEFAULT NULL,
    superseded_reason VARCHAR(500) NULL DEFAULT NULL,
    file_path VARCHAR(500) NOT NULL,
    original_filename VARCHAR(255) NOT NULL,
    mime_type VARCHAR(120) NOT NULL,
    file_size_bytes BIGINT UNSIGNED NOT NULL,
    external_facility_name VARCHAR(200) NULL DEFAULT NULL,
    result_reported_date DATE NULL DEFAULT NULL,
    uploaded_by_employee_id INT UNSIGNED NULL DEFAULT NULL,
    uploaded_by_user_id INT UNSIGNED NOT NULL,
    uploaded_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,

    PRIMARY KEY (report_file_id),
    UNIQUE KEY uq_drf_record_series_ver (medical_record_id, report_series_key, version_number),
    UNIQUE KEY uq_drf_id_record_unit (report_file_id, medical_record_id, business_unit_id),
    UNIQUE KEY uq_drf_id_record_unit_series (report_file_id, medical_record_id, business_unit_id, report_series_key),
    KEY idx_drf_record_active (medical_record_id, is_active, uploaded_at),
    KEY idx_drf_superseded_by (superseded_by_file_id, medical_record_id, business_unit_id, report_series_key),
    CONSTRAINT chk_drf_vet_unit CHECK (business_unit_id = 2),
    CONSTRAINT chk_drf_version_pos CHECK (version_number >= 1),
    CONSTRAINT fk_drf_business_unit FOREIGN KEY (business_unit_id)
        REFERENCES business_unit (business_unit_id) ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT fk_drf_record_unit_pet FOREIGN KEY (medical_record_id, business_unit_id, pet_id)
        REFERENCES medical_record (medical_record_id, business_unit_id, pet_id) ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT fk_drf_superseded_by FOREIGN KEY (superseded_by_file_id, medical_record_id, business_unit_id, report_series_key)
        REFERENCES diagnostic_report_file (report_file_id, medical_record_id, business_unit_id, report_series_key) ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT fk_drf_uploaded_emp_unit FOREIGN KEY (uploaded_by_employee_id, business_unit_id)
        REFERENCES employee (employee_id, business_unit_id) ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT fk_drf_uploaded_user FOREIGN KEY (uploaded_by_user_id)
        REFERENCES user_account (user_account_id) ON DELETE RESTRICT ON UPDATE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci
  COMMENT='Versioned diagnostic report files; superseding preserves prior files and associations; single active version per series enforced transactionally by application.';

-- New Table: diagnostic_test_report_file (Many-to-Many Junction with Same-Record Integrity)
CREATE TABLE IF NOT EXISTS diagnostic_test_report_file (
    diagnostic_test_id INT UNSIGNED NOT NULL,
    report_file_id INT UNSIGNED NOT NULL,
    medical_record_id INT UNSIGNED NOT NULL,
    business_unit_id INT UNSIGNED NOT NULL DEFAULT 2,
    linked_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,

    PRIMARY KEY (diagnostic_test_id, report_file_id),
    KEY idx_dtrf_report_record_unit (report_file_id, medical_record_id, business_unit_id),
    KEY idx_dtrf_record_unit (medical_record_id, business_unit_id),
    CONSTRAINT chk_dtrf_vet_unit CHECK (business_unit_id = 2),
    CONSTRAINT fk_dtrf_test_record_unit FOREIGN KEY (diagnostic_test_id, medical_record_id, business_unit_id)
        REFERENCES medical_diagnostic_test (diagnostic_test_id, medical_record_id, business_unit_id) ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT fk_dtrf_report_record_unit FOREIGN KEY (report_file_id, medical_record_id, business_unit_id)
        REFERENCES diagnostic_report_file (report_file_id, medical_record_id, business_unit_id) ON DELETE RESTRICT ON UPDATE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci
  COMMENT='Links diagnostic tests to versioned report files within the exact same medical_record_id and business_unit_id = 2.';

-- ============================================================================
-- F. Extend medical_prescription (Section 06 Collection Lifecycle; decoupled from pharmacy sales)
-- ============================================================================

SET @col_048 = (
    SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'medical_prescription' AND COLUMN_NAME = 'is_clinic_pickup_only'
);
SET @sql_048 = IF(
    @col_048 = 0,
    'ALTER TABLE medical_prescription ADD COLUMN is_clinic_pickup_only TINYINT(1) NOT NULL DEFAULT 0 AFTER refills_allowed',
    'DO 0'
);
PREPARE stmt_048 FROM @sql_048;
EXECUTE stmt_048;
DEALLOCATE PREPARE stmt_048;

SET @col_048 = (
    SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'medical_prescription' AND COLUMN_NAME = 'collection_status'
);
SET @sql_048 = IF(
    @col_048 = 0,
    "ALTER TABLE medical_prescription ADD COLUMN collection_status ENUM('EXTERNAL_OR_UNFULFILLED','PENDING_CLINIC_PICKUP','COLLECTED') NOT NULL DEFAULT 'EXTERNAL_OR_UNFULFILLED' AFTER rx_status",
    'DO 0'
);
PREPARE stmt_048 FROM @sql_048;
EXECUTE stmt_048;
DEALLOCATE PREPARE stmt_048;

SET @col_048 = (
    SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'medical_prescription' AND COLUMN_NAME = 'collected_at'
);
SET @sql_048 = IF(
    @col_048 = 0,
    'ALTER TABLE medical_prescription ADD COLUMN collected_at DATETIME NULL DEFAULT NULL AFTER collection_status',
    'DO 0'
);
PREPARE stmt_048 FROM @sql_048;
EXECUTE stmt_048;
DEALLOCATE PREPARE stmt_048;

SET @col_048 = (
    SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'medical_prescription' AND COLUMN_NAME = 'collected_by_employee_id'
);
SET @sql_048 = IF(
    @col_048 = 0,
    'ALTER TABLE medical_prescription ADD COLUMN collected_by_employee_id INT UNSIGNED NULL DEFAULT NULL AFTER collected_at',
    'DO 0'
);
PREPARE stmt_048 FROM @sql_048;
EXECUTE stmt_048;
DEALLOCATE PREPARE stmt_048;

SET @fk_048 = (
    SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS
    WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'medical_prescription' AND CONSTRAINT_NAME = 'fk_mp_collected_emp_unit'
);
SET @sql_048 = IF(
    @fk_048 = 0,
    'ALTER TABLE medical_prescription ADD CONSTRAINT fk_mp_collected_emp_unit FOREIGN KEY (collected_by_employee_id, business_unit_id) REFERENCES employee (employee_id, business_unit_id) ON DELETE RESTRICT ON UPDATE RESTRICT',
    'DO 0'
);
PREPARE stmt_048 FROM @sql_048;
EXECUTE stmt_048;
DEALLOCATE PREPARE stmt_048;

-- Upgrade Migration 035 fk_mp_record_unit_pet_cust from ON DELETE CASCADE to ON DELETE RESTRICT
SET @rc_mp_048 = (
    SELECT COUNT(*) FROM information_schema.REFERENTIAL_CONSTRAINTS
    WHERE CONSTRAINT_SCHEMA = DATABASE()
      AND TABLE_NAME = 'medical_prescription'
      AND CONSTRAINT_NAME = 'fk_mp_record_unit_pet_cust'
      AND DELETE_RULE = 'CASCADE'
);
SET @sql_048 = IF(
    @rc_mp_048 > 0,
    'ALTER TABLE medical_prescription DROP FOREIGN KEY fk_mp_record_unit_pet_cust',
    'DO 0'
);
PREPARE stmt_048 FROM @sql_048;
EXECUTE stmt_048;
DEALLOCATE PREPARE stmt_048;

SET @fk_048 = (
    SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS
    WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'medical_prescription' AND CONSTRAINT_NAME = 'fk_mp_record_unit_pet_cust'
);
SET @sql_048 = IF(
    @fk_048 = 0,
    'ALTER TABLE medical_prescription ADD CONSTRAINT fk_mp_record_unit_pet_cust FOREIGN KEY (medical_record_id, business_unit_id, pet_id, customer_id) REFERENCES medical_record (medical_record_id, business_unit_id, pet_id, customer_id) ON DELETE RESTRICT ON UPDATE RESTRICT',
    'DO 0'
);
PREPARE stmt_048 FROM @sql_048;
EXECUTE stmt_048;
DEALLOCATE PREPARE stmt_048;

-- ============================================================================
-- G. Extend business_settings (keyed by business_unit_id)
-- ============================================================================

SET @col_048 = (
    SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'business_settings' AND COLUMN_NAME = 'vet_lab_receiving_email'
);
SET @sql_048 = IF(
    @col_048 = 0,
    'ALTER TABLE business_settings ADD COLUMN vet_lab_receiving_email VARCHAR(255) NULL DEFAULT NULL AFTER business_email',
    'DO 0'
);
PREPARE stmt_048 FROM @sql_048;
EXECUTE stmt_048;
DEALLOCATE PREPARE stmt_048;

SET @col_048 = (
    SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'business_settings' AND COLUMN_NAME = 'vet_lost_to_followup_days'
);
SET @sql_048 = IF(
    @col_048 = 0,
    'ALTER TABLE business_settings ADD COLUMN vet_lost_to_followup_days SMALLINT UNSIGNED NOT NULL DEFAULT 14 AFTER vet_lab_receiving_email',
    'DO 0'
);
PREPARE stmt_048 FROM @sql_048;
EXECUTE stmt_048;
DEALLOCATE PREPARE stmt_048;

SET @chk_048 = (
    SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS
    WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'business_settings' AND CONSTRAINT_NAME = 'chk_bs_vet_ltfu_days'
);
SET @sql_048 = IF(
    @chk_048 = 0,
    'ALTER TABLE business_settings ADD CONSTRAINT chk_bs_vet_ltfu_days CHECK (vet_lost_to_followup_days >= 1)',
    'DO 0'
);
PREPARE stmt_048 FROM @sql_048;
EXECUTE stmt_048;
DEALLOCATE PREPARE stmt_048;
