-- Rollback Migration 048: Fail-Closed Reversal of Veterinary Clinic Clinical Workflow Schema Extension
--
-- Data-Preservation & Safety Safeguards:
--   1. Step 0 preflight checks run BEFORE any DDL or DML so a blocked rollback leaves the DB untouched.
--   2. Uses schema-independent parser-guaranteed PREPARE aborts ('ABORT_MIG_048_DOWN: ...') with
--      zero stored procedures and zero sentinel tables.
--   3. Aborts if any post-migration rows exist in clinical_encounter, diagnostic_report_file, or
--      diagnostic_test_report_file, or if any existing clinical table uses 048 ENUM values or
--      populated 048 columns, unless an approved archival/reconciliation procedure is executed first.
--   4. Drops 048 objects in strict child-to-parent order and restores Migration 035 FKs without
--      deleting or modifying pre-existing 034/035 clinical data.

SET time_zone = '+00:00';

-- ============================================================================
-- 0. Fail-closed preflight checks BEFORE any DDL or DML
-- ============================================================================

-- 0A. Block rollback if diagnostic_test_report_file has rows
SET @tbl_dtrf_048 = (
    SELECT COUNT(*) FROM information_schema.TABLES
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'diagnostic_test_report_file'
);
SET @cnt_dtrf_048 = 0;
SET @sql_048 = IF(
    @tbl_dtrf_048 > 0,
    'SELECT COUNT(*) INTO @cnt_dtrf_048 FROM diagnostic_test_report_file',
    'DO 0'
);
PREPARE stmt_048 FROM @sql_048;
EXECUTE stmt_048;
DEALLOCATE PREPARE stmt_048;

SET @sql_048 = IF(
    @cnt_dtrf_048 > 0,
    'ABORT_MIG_048_DOWN: diagnostic_test_report_file has rows (archive before rollback)',
    'DO 0'
);
PREPARE stmt_048 FROM @sql_048;
EXECUTE stmt_048;
DEALLOCATE PREPARE stmt_048;

-- 0B. Block rollback if diagnostic_report_file has rows
SET @tbl_drf_048 = (
    SELECT COUNT(*) FROM information_schema.TABLES
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'diagnostic_report_file'
);
SET @cnt_drf_048 = 0;
SET @sql_048 = IF(
    @tbl_drf_048 > 0,
    'SELECT COUNT(*) INTO @cnt_drf_048 FROM diagnostic_report_file',
    'DO 0'
);
PREPARE stmt_048 FROM @sql_048;
EXECUTE stmt_048;
DEALLOCATE PREPARE stmt_048;

SET @sql_048 = IF(
    @cnt_drf_048 > 0,
    'ABORT_MIG_048_DOWN: diagnostic_report_file has rows (archive before rollback)',
    'DO 0'
);
PREPARE stmt_048 FROM @sql_048;
EXECUTE stmt_048;
DEALLOCATE PREPARE stmt_048;

-- 0C. Block rollback if clinical_encounter has rows
SET @tbl_ce_048 = (
    SELECT COUNT(*) FROM information_schema.TABLES
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'clinical_encounter'
);
SET @cnt_ce_048 = 0;
SET @sql_048 = IF(
    @tbl_ce_048 > 0,
    'SELECT COUNT(*) INTO @cnt_ce_048 FROM clinical_encounter',
    'DO 0'
);
PREPARE stmt_048 FROM @sql_048;
EXECUTE stmt_048;
DEALLOCATE PREPARE stmt_048;

SET @sql_048 = IF(
    @cnt_ce_048 > 0,
    'ABORT_MIG_048_DOWN: clinical_encounter has rows (archive before rollback)',
    'DO 0'
);
PREPARE stmt_048 FROM @sql_048;
EXECUTE stmt_048;
DEALLOCATE PREPARE stmt_048;

-- 0D. Fail closed on partial 048 schema on medical_record, then block if CLOSED_INCOMPLETE rows exist
SET @has_mr_closed_enum_048 = (
    SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'medical_record'
      AND COLUMN_NAME = 'record_status'
      AND COLUMN_TYPE LIKE '%''CLOSED_INCOMPLETE''%'
);
SET @mr_048_all_cols_cnt = (
    SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'medical_record'
      AND COLUMN_NAME IN (
          'encounter_started_at',
          'initial_assessment_completed_at',
          'assessment_stage',
          'declined_diagnostics_notes',
          'has_post_finalization_addendum',
          'closed_incomplete_at',
          'closed_incomplete_by_employee_id',
          'closed_incomplete_by_user_id',
          'closed_incomplete_reason',
          'home_care_instructions',
          'warning_signs',
          'follow_up_instructions',
          'recommended_follow_up_date',
          'revisit_required',
          'discharge_issued_by_employee_id',
          'discharge_issued_at'
      )
);
SET @mr_048_parts = @mr_048_all_cols_cnt + @has_mr_closed_enum_048;
SET @sql_048 = IF(
    @mr_048_parts > 0 AND @mr_048_parts < 17,
    'ABORT_MIG_048_DOWN: partial 048 schema detected on medical_record; inspect manually',
    'DO 0'
);
PREPARE stmt_048 FROM @sql_048;
EXECUTE stmt_048;
DEALLOCATE PREPARE stmt_048;

SET @cnt_mr_closed_048 = 0;
SET @sql_048 = IF(
    @has_mr_closed_enum_048 > 0,
    "SELECT COUNT(*) INTO @cnt_mr_closed_048 FROM medical_record WHERE record_status = 'CLOSED_INCOMPLETE'",
    'DO 0'
);
PREPARE stmt_048 FROM @sql_048;
EXECUTE stmt_048;
DEALLOCATE PREPARE stmt_048;

SET @sql_048 = IF(
    @cnt_mr_closed_048 > 0,
    'ABORT_MIG_048_DOWN: medical_record has CLOSED_INCOMPLETE rows',
    'DO 0'
);
PREPARE stmt_048 FROM @sql_048;
EXECUTE stmt_048;
DEALLOCATE PREPARE stmt_048;

-- 0E. Block rollback if medical_record has populated 048 clinical/discharge/closure data
--     or a custom encounter_started_at that diverges from the backfilled UTC floor
SET @cnt_mr_048_data = 0;
SET @sql_048 = IF(
    @mr_048_all_cols_cnt = 16,
    "SELECT COUNT(*) INTO @cnt_mr_048_data FROM medical_record WHERE initial_assessment_completed_at IS NOT NULL OR assessment_stage <> 'PRELIMINARY' OR declined_diagnostics_notes IS NOT NULL OR has_post_finalization_addendum <> 0 OR closed_incomplete_at IS NOT NULL OR closed_incomplete_by_employee_id IS NOT NULL OR closed_incomplete_by_user_id IS NOT NULL OR closed_incomplete_reason IS NOT NULL OR home_care_instructions IS NOT NULL OR warning_signs IS NOT NULL OR follow_up_instructions IS NOT NULL OR recommended_follow_up_date IS NOT NULL OR revisit_required <> 0 OR discharge_issued_by_employee_id IS NOT NULL OR discharge_issued_at IS NOT NULL OR encounter_started_at <> COALESCE(created_at, TIMESTAMP(consultation_date))",
    'DO 0'
);
PREPARE stmt_048 FROM @sql_048;
EXECUTE stmt_048;
DEALLOCATE PREPARE stmt_048;

SET @sql_048 = IF(
    @cnt_mr_048_data > 0,
    'ABORT_MIG_048_DOWN: medical_record has populated 048 clinical/discharge/closure data',
    'DO 0'
);
PREPARE stmt_048 FROM @sql_048;
EXECUTE stmt_048;
DEALLOCATE PREPARE stmt_048;

-- 0F. Fail closed on partial 048 schema on medical_record_revision, then block if 048 event_type/data exists
SET @mrr_048_cols_cnt = (
    SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'medical_record_revision'
      AND COLUMN_NAME IN ('encounter_id', 'assessment_stage')
);
SET @has_mrr_enum_down_048 = (
    SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'medical_record_revision'
      AND COLUMN_NAME = 'event_type'
      AND COLUMN_TYPE LIKE '%''POST_FINALIZATION_ADDENDUM''%'
);
SET @mrr_048_parts = @mrr_048_cols_cnt + @has_mrr_enum_down_048;
SET @sql_048 = IF(
    @mrr_048_parts > 0 AND @mrr_048_parts < 3,
    'ABORT_MIG_048_DOWN: partial 048 schema detected on medical_record_revision; inspect manually',
    'DO 0'
);
PREPARE stmt_048 FROM @sql_048;
EXECUTE stmt_048;
DEALLOCATE PREPARE stmt_048;

SET @cnt_mrr_048_data = 0;
SET @sql_048 = IF(
    @mrr_048_parts = 3,
    "SELECT COUNT(*) INTO @cnt_mrr_048_data FROM medical_record_revision WHERE event_type IN ('ASSESSMENT_TAB','POST_FINALIZATION_ADDENDUM','CLOSED_INCOMPLETE','REOPENED') OR encounter_id IS NOT NULL OR assessment_stage IS NOT NULL",
    'DO 0'
);
PREPARE stmt_048 FROM @sql_048;
EXECUTE stmt_048;
DEALLOCATE PREPARE stmt_048;

SET @sql_048 = IF(
    @cnt_mrr_048_data > 0,
    'ABORT_MIG_048_DOWN: medical_record_revision has 048 event_type or encounter/stage data',
    'DO 0'
);
PREPARE stmt_048 FROM @sql_048;
EXECUTE stmt_048;
DEALLOCATE PREPARE stmt_048;

-- 0G. Fail closed on partial 048 schema on medical_treatment, then block if populated 048 data exists
SET @mt_048_cols_cnt = (
    SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'medical_treatment'
      AND COLUMN_NAME IN ('encounter_id', 'batch_lot_number', 'owner_consent_logged', 'is_locked')
);
SET @sql_048 = IF(
    @mt_048_cols_cnt > 0 AND @mt_048_cols_cnt < 4,
    'ABORT_MIG_048_DOWN: partial 048 schema detected on medical_treatment; inspect manually',
    'DO 0'
);
PREPARE stmt_048 FROM @sql_048;
EXECUTE stmt_048;
DEALLOCATE PREPARE stmt_048;

SET @cnt_mt_048_data = 0;
SET @sql_048 = IF(
    @mt_048_cols_cnt = 4,
    'SELECT COUNT(*) INTO @cnt_mt_048_data FROM medical_treatment WHERE encounter_id IS NOT NULL OR batch_lot_number IS NOT NULL OR owner_consent_logged <> 0 OR is_locked <> 0',
    'DO 0'
);
PREPARE stmt_048 FROM @sql_048;
EXECUTE stmt_048;
DEALLOCATE PREPARE stmt_048;

SET @sql_048 = IF(
    @cnt_mt_048_data > 0,
    'ABORT_MIG_048_DOWN: medical_treatment has populated 048 data',
    'DO 0'
);
PREPARE stmt_048 FROM @sql_048;
EXECUTE stmt_048;
DEALLOCATE PREPARE stmt_048;

-- 0H. Fail closed on partial 048 schema on medical_diagnostic_test, then block if RESULTS_SUBMITTED or referral data exists
SET @mdt_048_cols_cnt = (
    SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'medical_diagnostic_test'
      AND COLUMN_NAME IN (
          'encounter_id',
          'referral_reference_code',
          'testing_location',
          'suggested_facility_name',
          'suggested_facility_address',
          'prep_instructions'
      )
);
SET @has_mdt_enum_down_048 = (
    SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'medical_diagnostic_test'
      AND COLUMN_NAME = 'status'
      AND COLUMN_TYPE LIKE '%''RESULTS_SUBMITTED''%'
);
SET @mdt_048_parts = @mdt_048_cols_cnt + @has_mdt_enum_down_048;
SET @sql_048 = IF(
    @mdt_048_parts > 0 AND @mdt_048_parts < 7,
    'ABORT_MIG_048_DOWN: partial 048 schema detected on medical_diagnostic_test; inspect manually',
    'DO 0'
);
PREPARE stmt_048 FROM @sql_048;
EXECUTE stmt_048;
DEALLOCATE PREPARE stmt_048;

SET @cnt_mdt_048_data = 0;
SET @sql_048 = IF(
    @mdt_048_parts = 7,
    "SELECT COUNT(*) INTO @cnt_mdt_048_data FROM medical_diagnostic_test WHERE status = 'RESULTS_SUBMITTED' OR encounter_id IS NOT NULL OR referral_reference_code IS NOT NULL OR testing_location <> 'IN_HOUSE' OR suggested_facility_name IS NOT NULL OR suggested_facility_address IS NOT NULL OR prep_instructions IS NOT NULL",
    'DO 0'
);
PREPARE stmt_048 FROM @sql_048;
EXECUTE stmt_048;
DEALLOCATE PREPARE stmt_048;

SET @sql_048 = IF(
    @cnt_mdt_048_data > 0,
    'ABORT_MIG_048_DOWN: medical_diagnostic_test has RESULTS_SUBMITTED or populated 048 referral data',
    'DO 0'
);
PREPARE stmt_048 FROM @sql_048;
EXECUTE stmt_048;
DEALLOCATE PREPARE stmt_048;

-- 0I. Fail closed on partial 048 schema on medical_prescription, then block if populated 048 collection data exists
SET @mp_048_cols_cnt = (
    SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'medical_prescription'
      AND COLUMN_NAME IN (
          'is_clinic_pickup_only',
          'collection_status',
          'collected_at',
          'collected_by_employee_id'
      )
);
SET @sql_048 = IF(
    @mp_048_cols_cnt > 0 AND @mp_048_cols_cnt < 4,
    'ABORT_MIG_048_DOWN: partial 048 schema detected on medical_prescription; inspect manually',
    'DO 0'
);
PREPARE stmt_048 FROM @sql_048;
EXECUTE stmt_048;
DEALLOCATE PREPARE stmt_048;

SET @cnt_mp_048_data = 0;
SET @sql_048 = IF(
    @mp_048_cols_cnt = 4,
    "SELECT COUNT(*) INTO @cnt_mp_048_data FROM medical_prescription WHERE is_clinic_pickup_only <> 0 OR collection_status <> 'EXTERNAL_OR_UNFULFILLED' OR collected_at IS NOT NULL OR collected_by_employee_id IS NOT NULL",
    'DO 0'
);
PREPARE stmt_048 FROM @sql_048;
EXECUTE stmt_048;
DEALLOCATE PREPARE stmt_048;

SET @sql_048 = IF(
    @cnt_mp_048_data > 0,
    'ABORT_MIG_048_DOWN: medical_prescription has populated 048 collection data',
    'DO 0'
);
PREPARE stmt_048 FROM @sql_048;
EXECUTE stmt_048;
DEALLOCATE PREPARE stmt_048;

-- 0J. Fail closed on partial 048 schema on business_settings, then block if custom 048 clinic settings exist
SET @bs_048_cols_cnt = (
    SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'business_settings'
      AND COLUMN_NAME IN ('vet_lab_receiving_email', 'vet_lost_to_followup_days')
);
SET @sql_048 = IF(
    @bs_048_cols_cnt > 0 AND @bs_048_cols_cnt < 2,
    'ABORT_MIG_048_DOWN: partial 048 schema detected on business_settings; inspect manually',
    'DO 0'
);
PREPARE stmt_048 FROM @sql_048;
EXECUTE stmt_048;
DEALLOCATE PREPARE stmt_048;

SET @cnt_bs_048_data = 0;
SET @sql_048 = IF(
    @bs_048_cols_cnt = 2,
    'SELECT COUNT(*) INTO @cnt_bs_048_data FROM business_settings WHERE vet_lab_receiving_email IS NOT NULL OR vet_lost_to_followup_days <> 14',
    'DO 0'
);
PREPARE stmt_048 FROM @sql_048;
EXECUTE stmt_048;
DEALLOCATE PREPARE stmt_048;

SET @sql_048 = IF(
    @cnt_bs_048_data > 0,
    'ABORT_MIG_048_DOWN: business_settings has populated 048 clinic settings',
    'DO 0'
);
PREPARE stmt_048 FROM @sql_048;
EXECUTE stmt_048;
DEALLOCATE PREPARE stmt_048;

-- ============================================================================
-- 1. Drop junction and versioned report tables (child-to-parent order)
-- ============================================================================

DROP TABLE IF EXISTS diagnostic_test_report_file;

DROP TABLE IF EXISTS diagnostic_report_file;

-- ============================================================================
-- 2. Revert medical_prescription
-- ============================================================================

SET @fk_048 = (
    SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS
    WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'medical_prescription' AND CONSTRAINT_NAME = 'fk_mp_collected_emp_unit'
);
SET @sql_048 = IF(@fk_048 > 0, 'ALTER TABLE medical_prescription DROP FOREIGN KEY fk_mp_collected_emp_unit', 'DO 0');
PREPARE stmt_048 FROM @sql_048;
EXECUTE stmt_048;
DEALLOCATE PREPARE stmt_048;

SET @idx_048 = (
    SELECT COUNT(*) FROM information_schema.STATISTICS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'medical_prescription' AND INDEX_NAME = 'fk_mp_collected_emp_unit'
);
SET @sql_048 = IF(@idx_048 > 0, 'ALTER TABLE medical_prescription DROP INDEX fk_mp_collected_emp_unit', 'DO 0');
PREPARE stmt_048 FROM @sql_048;
EXECUTE stmt_048;
DEALLOCATE PREPARE stmt_048;

SET @col_048 = (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'medical_prescription' AND COLUMN_NAME = 'collected_by_employee_id');
SET @sql_048 = IF(@col_048 > 0, 'ALTER TABLE medical_prescription DROP COLUMN collected_by_employee_id', 'DO 0');
PREPARE stmt_048 FROM @sql_048;
EXECUTE stmt_048;
DEALLOCATE PREPARE stmt_048;

SET @col_048 = (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'medical_prescription' AND COLUMN_NAME = 'collected_at');
SET @sql_048 = IF(@col_048 > 0, 'ALTER TABLE medical_prescription DROP COLUMN collected_at', 'DO 0');
PREPARE stmt_048 FROM @sql_048;
EXECUTE stmt_048;
DEALLOCATE PREPARE stmt_048;

SET @col_048 = (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'medical_prescription' AND COLUMN_NAME = 'collection_status');
SET @sql_048 = IF(@col_048 > 0, 'ALTER TABLE medical_prescription DROP COLUMN collection_status', 'DO 0');
PREPARE stmt_048 FROM @sql_048;
EXECUTE stmt_048;
DEALLOCATE PREPARE stmt_048;

SET @col_048 = (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'medical_prescription' AND COLUMN_NAME = 'is_clinic_pickup_only');
SET @sql_048 = IF(@col_048 > 0, 'ALTER TABLE medical_prescription DROP COLUMN is_clinic_pickup_only', 'DO 0');
PREPARE stmt_048 FROM @sql_048;
EXECUTE stmt_048;
DEALLOCATE PREPARE stmt_048;

-- Restore Migration 035 ON DELETE CASCADE on fk_mp_record_unit_pet_cust
SET @rc_mp_048 = (
    SELECT COUNT(*) FROM information_schema.REFERENTIAL_CONSTRAINTS
    WHERE CONSTRAINT_SCHEMA = DATABASE()
      AND TABLE_NAME = 'medical_prescription'
      AND CONSTRAINT_NAME = 'fk_mp_record_unit_pet_cust'
      AND DELETE_RULE = 'RESTRICT'
);
SET @sql_048 = IF(@rc_mp_048 > 0, 'ALTER TABLE medical_prescription DROP FOREIGN KEY fk_mp_record_unit_pet_cust', 'DO 0');
PREPARE stmt_048 FROM @sql_048;
EXECUTE stmt_048;
DEALLOCATE PREPARE stmt_048;

SET @fk_048 = (
    SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS
    WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'medical_prescription' AND CONSTRAINT_NAME = 'fk_mp_record_unit_pet_cust'
);
SET @sql_048 = IF(@fk_048 = 0, 'ALTER TABLE medical_prescription ADD CONSTRAINT fk_mp_record_unit_pet_cust FOREIGN KEY (medical_record_id, business_unit_id, pet_id, customer_id) REFERENCES medical_record (medical_record_id, business_unit_id, pet_id, customer_id) ON DELETE CASCADE ON UPDATE RESTRICT', 'DO 0');
PREPARE stmt_048 FROM @sql_048;
EXECUTE stmt_048;
DEALLOCATE PREPARE stmt_048;

-- ============================================================================
-- 3. Revert medical_diagnostic_test
-- ============================================================================

SET @fk_048 = (
    SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS
    WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'medical_diagnostic_test' AND CONSTRAINT_NAME = 'fk_mdt_encounter_record_unit'
);
SET @sql_048 = IF(@fk_048 > 0, 'ALTER TABLE medical_diagnostic_test DROP FOREIGN KEY fk_mdt_encounter_record_unit', 'DO 0');
PREPARE stmt_048 FROM @sql_048;
EXECUTE stmt_048;
DEALLOCATE PREPARE stmt_048;

SET @idx_048 = (
    SELECT COUNT(*) FROM information_schema.STATISTICS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'medical_diagnostic_test' AND INDEX_NAME = 'idx_mdt_encounter_record_unit'
);
SET @sql_048 = IF(@idx_048 > 0, 'ALTER TABLE medical_diagnostic_test DROP INDEX idx_mdt_encounter_record_unit', 'DO 0');
PREPARE stmt_048 FROM @sql_048;
EXECUTE stmt_048;
DEALLOCATE PREPARE stmt_048;

SET @idx_048 = (
    SELECT COUNT(*) FROM information_schema.STATISTICS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'medical_diagnostic_test' AND INDEX_NAME = 'uq_mdt_id_record_unit'
);
SET @sql_048 = IF(@idx_048 > 0, 'ALTER TABLE medical_diagnostic_test DROP INDEX uq_mdt_id_record_unit', 'DO 0');
PREPARE stmt_048 FROM @sql_048;
EXECUTE stmt_048;
DEALLOCATE PREPARE stmt_048;

SET @sql_048 = IF(
    @has_mdt_enum_down_048 > 0,
    "ALTER TABLE medical_diagnostic_test MODIFY COLUMN status ENUM('PENDING','IN_PROGRESS','COMPLETED','CANCELLED') NOT NULL DEFAULT 'PENDING'",
    'DO 0'
);
PREPARE stmt_048 FROM @sql_048;
EXECUTE stmt_048;
DEALLOCATE PREPARE stmt_048;

SET @col_048 = (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'medical_diagnostic_test' AND COLUMN_NAME = 'prep_instructions');
SET @sql_048 = IF(@col_048 > 0, 'ALTER TABLE medical_diagnostic_test DROP COLUMN prep_instructions', 'DO 0');
PREPARE stmt_048 FROM @sql_048;
EXECUTE stmt_048;
DEALLOCATE PREPARE stmt_048;

SET @col_048 = (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'medical_diagnostic_test' AND COLUMN_NAME = 'suggested_facility_address');
SET @sql_048 = IF(@col_048 > 0, 'ALTER TABLE medical_diagnostic_test DROP COLUMN suggested_facility_address', 'DO 0');
PREPARE stmt_048 FROM @sql_048;
EXECUTE stmt_048;
DEALLOCATE PREPARE stmt_048;

SET @col_048 = (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'medical_diagnostic_test' AND COLUMN_NAME = 'suggested_facility_name');
SET @sql_048 = IF(@col_048 > 0, 'ALTER TABLE medical_diagnostic_test DROP COLUMN suggested_facility_name', 'DO 0');
PREPARE stmt_048 FROM @sql_048;
EXECUTE stmt_048;
DEALLOCATE PREPARE stmt_048;

SET @col_048 = (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'medical_diagnostic_test' AND COLUMN_NAME = 'testing_location');
SET @sql_048 = IF(@col_048 > 0, 'ALTER TABLE medical_diagnostic_test DROP COLUMN testing_location', 'DO 0');
PREPARE stmt_048 FROM @sql_048;
EXECUTE stmt_048;
DEALLOCATE PREPARE stmt_048;

SET @col_048 = (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'medical_diagnostic_test' AND COLUMN_NAME = 'referral_reference_code');
SET @sql_048 = IF(@col_048 > 0, 'ALTER TABLE medical_diagnostic_test DROP COLUMN referral_reference_code', 'DO 0');
PREPARE stmt_048 FROM @sql_048;
EXECUTE stmt_048;
DEALLOCATE PREPARE stmt_048;

SET @col_048 = (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'medical_diagnostic_test' AND COLUMN_NAME = 'encounter_id');
SET @sql_048 = IF(@col_048 > 0, 'ALTER TABLE medical_diagnostic_test DROP COLUMN encounter_id', 'DO 0');
PREPARE stmt_048 FROM @sql_048;
EXECUTE stmt_048;
DEALLOCATE PREPARE stmt_048;

-- Restore Migration 035 ON DELETE CASCADE on fk_mdt_record_unit_pet
SET @rc_mdt_048 = (
    SELECT COUNT(*) FROM information_schema.REFERENTIAL_CONSTRAINTS
    WHERE CONSTRAINT_SCHEMA = DATABASE()
      AND TABLE_NAME = 'medical_diagnostic_test'
      AND CONSTRAINT_NAME = 'fk_mdt_record_unit_pet'
      AND DELETE_RULE = 'RESTRICT'
);
SET @sql_048 = IF(@rc_mdt_048 > 0, 'ALTER TABLE medical_diagnostic_test DROP FOREIGN KEY fk_mdt_record_unit_pet', 'DO 0');
PREPARE stmt_048 FROM @sql_048;
EXECUTE stmt_048;
DEALLOCATE PREPARE stmt_048;

SET @fk_048 = (
    SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS
    WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'medical_diagnostic_test' AND CONSTRAINT_NAME = 'fk_mdt_record_unit_pet'
);
SET @sql_048 = IF(@fk_048 = 0, 'ALTER TABLE medical_diagnostic_test ADD CONSTRAINT fk_mdt_record_unit_pet FOREIGN KEY (medical_record_id, business_unit_id, pet_id) REFERENCES medical_record (medical_record_id, business_unit_id, pet_id) ON DELETE CASCADE ON UPDATE RESTRICT', 'DO 0');
PREPARE stmt_048 FROM @sql_048;
EXECUTE stmt_048;
DEALLOCATE PREPARE stmt_048;

-- ============================================================================
-- 4. Revert medical_treatment
-- ============================================================================

SET @fk_048 = (
    SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS
    WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'medical_treatment' AND CONSTRAINT_NAME = 'fk_mt_encounter_record_unit'
);
SET @sql_048 = IF(@fk_048 > 0, 'ALTER TABLE medical_treatment DROP FOREIGN KEY fk_mt_encounter_record_unit', 'DO 0');
PREPARE stmt_048 FROM @sql_048;
EXECUTE stmt_048;
DEALLOCATE PREPARE stmt_048;

SET @idx_048 = (
    SELECT COUNT(*) FROM information_schema.STATISTICS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'medical_treatment' AND INDEX_NAME = 'idx_mt_encounter_record_unit'
);
SET @sql_048 = IF(@idx_048 > 0, 'ALTER TABLE medical_treatment DROP INDEX idx_mt_encounter_record_unit', 'DO 0');
PREPARE stmt_048 FROM @sql_048;
EXECUTE stmt_048;
DEALLOCATE PREPARE stmt_048;

SET @col_048 = (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'medical_treatment' AND COLUMN_NAME = 'is_locked');
SET @sql_048 = IF(@col_048 > 0, 'ALTER TABLE medical_treatment DROP COLUMN is_locked', 'DO 0');
PREPARE stmt_048 FROM @sql_048;
EXECUTE stmt_048;
DEALLOCATE PREPARE stmt_048;

SET @col_048 = (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'medical_treatment' AND COLUMN_NAME = 'owner_consent_logged');
SET @sql_048 = IF(@col_048 > 0, 'ALTER TABLE medical_treatment DROP COLUMN owner_consent_logged', 'DO 0');
PREPARE stmt_048 FROM @sql_048;
EXECUTE stmt_048;
DEALLOCATE PREPARE stmt_048;

SET @col_048 = (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'medical_treatment' AND COLUMN_NAME = 'batch_lot_number');
SET @sql_048 = IF(@col_048 > 0, 'ALTER TABLE medical_treatment DROP COLUMN batch_lot_number', 'DO 0');
PREPARE stmt_048 FROM @sql_048;
EXECUTE stmt_048;
DEALLOCATE PREPARE stmt_048;

SET @col_048 = (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'medical_treatment' AND COLUMN_NAME = 'encounter_id');
SET @sql_048 = IF(@col_048 > 0, 'ALTER TABLE medical_treatment DROP COLUMN encounter_id', 'DO 0');
PREPARE stmt_048 FROM @sql_048;
EXECUTE stmt_048;
DEALLOCATE PREPARE stmt_048;

-- Restore Migration 035 ON DELETE CASCADE on fk_mt_record_unit_pet
SET @rc_mt_048 = (
    SELECT COUNT(*) FROM information_schema.REFERENTIAL_CONSTRAINTS
    WHERE CONSTRAINT_SCHEMA = DATABASE()
      AND TABLE_NAME = 'medical_treatment'
      AND CONSTRAINT_NAME = 'fk_mt_record_unit_pet'
      AND DELETE_RULE = 'RESTRICT'
);
SET @sql_048 = IF(@rc_mt_048 > 0, 'ALTER TABLE medical_treatment DROP FOREIGN KEY fk_mt_record_unit_pet', 'DO 0');
PREPARE stmt_048 FROM @sql_048;
EXECUTE stmt_048;
DEALLOCATE PREPARE stmt_048;

SET @fk_048 = (
    SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS
    WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'medical_treatment' AND CONSTRAINT_NAME = 'fk_mt_record_unit_pet'
);
SET @sql_048 = IF(@fk_048 = 0, 'ALTER TABLE medical_treatment ADD CONSTRAINT fk_mt_record_unit_pet FOREIGN KEY (medical_record_id, business_unit_id, pet_id) REFERENCES medical_record (medical_record_id, business_unit_id, pet_id) ON DELETE CASCADE ON UPDATE RESTRICT', 'DO 0');
PREPARE stmt_048 FROM @sql_048;
EXECUTE stmt_048;
DEALLOCATE PREPARE stmt_048;

-- ============================================================================
-- 5. Revert medical_record_revision
-- ============================================================================

SET @fk_048 = (
    SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS
    WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'medical_record_revision' AND CONSTRAINT_NAME = 'fk_mrr_encounter_record_unit'
);
SET @sql_048 = IF(@fk_048 > 0, 'ALTER TABLE medical_record_revision DROP FOREIGN KEY fk_mrr_encounter_record_unit', 'DO 0');
PREPARE stmt_048 FROM @sql_048;
EXECUTE stmt_048;
DEALLOCATE PREPARE stmt_048;

SET @idx_048 = (
    SELECT COUNT(*) FROM information_schema.STATISTICS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'medical_record_revision' AND INDEX_NAME = 'idx_mrr_encounter_record_unit'
);
SET @sql_048 = IF(@idx_048 > 0, 'ALTER TABLE medical_record_revision DROP INDEX idx_mrr_encounter_record_unit', 'DO 0');
PREPARE stmt_048 FROM @sql_048;
EXECUTE stmt_048;
DEALLOCATE PREPARE stmt_048;

SET @sql_048 = IF(
    @has_mrr_enum_down_048 > 0,
    "ALTER TABLE medical_record_revision MODIFY COLUMN event_type ENUM('FINALIZED','REVISED') NOT NULL",
    'DO 0'
);
PREPARE stmt_048 FROM @sql_048;
EXECUTE stmt_048;
DEALLOCATE PREPARE stmt_048;

SET @col_048 = (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'medical_record_revision' AND COLUMN_NAME = 'assessment_stage');
SET @sql_048 = IF(@col_048 > 0, 'ALTER TABLE medical_record_revision DROP COLUMN assessment_stage', 'DO 0');
PREPARE stmt_048 FROM @sql_048;
EXECUTE stmt_048;
DEALLOCATE PREPARE stmt_048;

SET @col_048 = (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'medical_record_revision' AND COLUMN_NAME = 'encounter_id');
SET @sql_048 = IF(@col_048 > 0, 'ALTER TABLE medical_record_revision DROP COLUMN encounter_id', 'DO 0');
PREPARE stmt_048 FROM @sql_048;
EXECUTE stmt_048;
DEALLOCATE PREPARE stmt_048;

-- Restore Migration 035 ON DELETE CASCADE on fk_mrr_record_unit
SET @rc_mrr_048 = (
    SELECT COUNT(*) FROM information_schema.REFERENTIAL_CONSTRAINTS
    WHERE CONSTRAINT_SCHEMA = DATABASE()
      AND TABLE_NAME = 'medical_record_revision'
      AND CONSTRAINT_NAME = 'fk_mrr_record_unit'
      AND DELETE_RULE = 'RESTRICT'
);
SET @sql_048 = IF(@rc_mrr_048 > 0, 'ALTER TABLE medical_record_revision DROP FOREIGN KEY fk_mrr_record_unit', 'DO 0');
PREPARE stmt_048 FROM @sql_048;
EXECUTE stmt_048;
DEALLOCATE PREPARE stmt_048;

SET @fk_048 = (
    SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS
    WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'medical_record_revision' AND CONSTRAINT_NAME = 'fk_mrr_record_unit'
);
SET @sql_048 = IF(@fk_048 = 0, 'ALTER TABLE medical_record_revision ADD CONSTRAINT fk_mrr_record_unit FOREIGN KEY (medical_record_id, business_unit_id) REFERENCES medical_record (medical_record_id, business_unit_id) ON DELETE CASCADE ON UPDATE RESTRICT', 'DO 0');
PREPARE stmt_048 FROM @sql_048;
EXECUTE stmt_048;
DEALLOCATE PREPARE stmt_048;

-- ============================================================================
-- 6. Drop clinical_encounter
-- ============================================================================

DROP TABLE IF EXISTS clinical_encounter;

-- ============================================================================
-- 7. Revert medical_record
-- ============================================================================

SET @fk_048 = (
    SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS
    WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'medical_record' AND CONSTRAINT_NAME = 'fk_mr_discharge_emp_unit'
);
SET @sql_048 = IF(@fk_048 > 0, 'ALTER TABLE medical_record DROP FOREIGN KEY fk_mr_discharge_emp_unit', 'DO 0');
PREPARE stmt_048 FROM @sql_048;
EXECUTE stmt_048;
DEALLOCATE PREPARE stmt_048;

SET @idx_048 = (
    SELECT COUNT(*) FROM information_schema.STATISTICS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'medical_record' AND INDEX_NAME = 'fk_mr_discharge_emp_unit'
);
SET @sql_048 = IF(@idx_048 > 0, 'ALTER TABLE medical_record DROP INDEX fk_mr_discharge_emp_unit', 'DO 0');
PREPARE stmt_048 FROM @sql_048;
EXECUTE stmt_048;
DEALLOCATE PREPARE stmt_048;

SET @fk_048 = (
    SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS
    WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'medical_record' AND CONSTRAINT_NAME = 'fk_mr_closed_user'
);
SET @sql_048 = IF(@fk_048 > 0, 'ALTER TABLE medical_record DROP FOREIGN KEY fk_mr_closed_user', 'DO 0');
PREPARE stmt_048 FROM @sql_048;
EXECUTE stmt_048;
DEALLOCATE PREPARE stmt_048;

SET @idx_048 = (
    SELECT COUNT(*) FROM information_schema.STATISTICS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'medical_record' AND INDEX_NAME = 'fk_mr_closed_user'
);
SET @sql_048 = IF(@idx_048 > 0, 'ALTER TABLE medical_record DROP INDEX fk_mr_closed_user', 'DO 0');
PREPARE stmt_048 FROM @sql_048;
EXECUTE stmt_048;
DEALLOCATE PREPARE stmt_048;

SET @fk_048 = (
    SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS
    WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'medical_record' AND CONSTRAINT_NAME = 'fk_mr_closed_emp_unit'
);
SET @sql_048 = IF(@fk_048 > 0, 'ALTER TABLE medical_record DROP FOREIGN KEY fk_mr_closed_emp_unit', 'DO 0');
PREPARE stmt_048 FROM @sql_048;
EXECUTE stmt_048;
DEALLOCATE PREPARE stmt_048;

SET @idx_048 = (
    SELECT COUNT(*) FROM information_schema.STATISTICS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'medical_record' AND INDEX_NAME = 'fk_mr_closed_emp_unit'
);
SET @sql_048 = IF(@idx_048 > 0, 'ALTER TABLE medical_record DROP INDEX fk_mr_closed_emp_unit', 'DO 0');
PREPARE stmt_048 FROM @sql_048;
EXECUTE stmt_048;
DEALLOCATE PREPARE stmt_048;

SET @idx_048 = (
    SELECT COUNT(*) FROM information_schema.STATISTICS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'medical_record' AND INDEX_NAME = 'idx_mr_unit_status_started'
);
SET @sql_048 = IF(@idx_048 > 0, 'ALTER TABLE medical_record DROP INDEX idx_mr_unit_status_started', 'DO 0');
PREPARE stmt_048 FROM @sql_048;
EXECUTE stmt_048;
DEALLOCATE PREPARE stmt_048;

SET @sql_048 = IF(
    @has_mr_closed_enum_048 > 0,
    "ALTER TABLE medical_record MODIFY COLUMN record_status ENUM('IN_PROGRESS','AWAITING_TEST_RESULTS','FINALIZED','REVISED') NOT NULL DEFAULT 'IN_PROGRESS'",
    'DO 0'
);
PREPARE stmt_048 FROM @sql_048;
EXECUTE stmt_048;
DEALLOCATE PREPARE stmt_048;

SET @col_048 = (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'medical_record' AND COLUMN_NAME = 'discharge_issued_at');
SET @sql_048 = IF(@col_048 > 0, 'ALTER TABLE medical_record DROP COLUMN discharge_issued_at', 'DO 0');
PREPARE stmt_048 FROM @sql_048;
EXECUTE stmt_048;
DEALLOCATE PREPARE stmt_048;

SET @col_048 = (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'medical_record' AND COLUMN_NAME = 'discharge_issued_by_employee_id');
SET @sql_048 = IF(@col_048 > 0, 'ALTER TABLE medical_record DROP COLUMN discharge_issued_by_employee_id', 'DO 0');
PREPARE stmt_048 FROM @sql_048;
EXECUTE stmt_048;
DEALLOCATE PREPARE stmt_048;

SET @col_048 = (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'medical_record' AND COLUMN_NAME = 'revisit_required');
SET @sql_048 = IF(@col_048 > 0, 'ALTER TABLE medical_record DROP COLUMN revisit_required', 'DO 0');
PREPARE stmt_048 FROM @sql_048;
EXECUTE stmt_048;
DEALLOCATE PREPARE stmt_048;

SET @col_048 = (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'medical_record' AND COLUMN_NAME = 'recommended_follow_up_date');
SET @sql_048 = IF(@col_048 > 0, 'ALTER TABLE medical_record DROP COLUMN recommended_follow_up_date', 'DO 0');
PREPARE stmt_048 FROM @sql_048;
EXECUTE stmt_048;
DEALLOCATE PREPARE stmt_048;

SET @col_048 = (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'medical_record' AND COLUMN_NAME = 'follow_up_instructions');
SET @sql_048 = IF(@col_048 > 0, 'ALTER TABLE medical_record DROP COLUMN follow_up_instructions', 'DO 0');
PREPARE stmt_048 FROM @sql_048;
EXECUTE stmt_048;
DEALLOCATE PREPARE stmt_048;

SET @col_048 = (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'medical_record' AND COLUMN_NAME = 'warning_signs');
SET @sql_048 = IF(@col_048 > 0, 'ALTER TABLE medical_record DROP COLUMN warning_signs', 'DO 0');
PREPARE stmt_048 FROM @sql_048;
EXECUTE stmt_048;
DEALLOCATE PREPARE stmt_048;

SET @col_048 = (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'medical_record' AND COLUMN_NAME = 'home_care_instructions');
SET @sql_048 = IF(@col_048 > 0, 'ALTER TABLE medical_record DROP COLUMN home_care_instructions', 'DO 0');
PREPARE stmt_048 FROM @sql_048;
EXECUTE stmt_048;
DEALLOCATE PREPARE stmt_048;

SET @col_048 = (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'medical_record' AND COLUMN_NAME = 'closed_incomplete_reason');
SET @sql_048 = IF(@col_048 > 0, 'ALTER TABLE medical_record DROP COLUMN closed_incomplete_reason', 'DO 0');
PREPARE stmt_048 FROM @sql_048;
EXECUTE stmt_048;
DEALLOCATE PREPARE stmt_048;

SET @col_048 = (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'medical_record' AND COLUMN_NAME = 'closed_incomplete_by_user_id');
SET @sql_048 = IF(@col_048 > 0, 'ALTER TABLE medical_record DROP COLUMN closed_incomplete_by_user_id', 'DO 0');
PREPARE stmt_048 FROM @sql_048;
EXECUTE stmt_048;
DEALLOCATE PREPARE stmt_048;

SET @col_048 = (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'medical_record' AND COLUMN_NAME = 'closed_incomplete_by_employee_id');
SET @sql_048 = IF(@col_048 > 0, 'ALTER TABLE medical_record DROP COLUMN closed_incomplete_by_employee_id', 'DO 0');
PREPARE stmt_048 FROM @sql_048;
EXECUTE stmt_048;
DEALLOCATE PREPARE stmt_048;

SET @col_048 = (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'medical_record' AND COLUMN_NAME = 'closed_incomplete_at');
SET @sql_048 = IF(@col_048 > 0, 'ALTER TABLE medical_record DROP COLUMN closed_incomplete_at', 'DO 0');
PREPARE stmt_048 FROM @sql_048;
EXECUTE stmt_048;
DEALLOCATE PREPARE stmt_048;

SET @col_048 = (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'medical_record' AND COLUMN_NAME = 'has_post_finalization_addendum');
SET @sql_048 = IF(@col_048 > 0, 'ALTER TABLE medical_record DROP COLUMN has_post_finalization_addendum', 'DO 0');
PREPARE stmt_048 FROM @sql_048;
EXECUTE stmt_048;
DEALLOCATE PREPARE stmt_048;

SET @col_048 = (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'medical_record' AND COLUMN_NAME = 'declined_diagnostics_notes');
SET @sql_048 = IF(@col_048 > 0, 'ALTER TABLE medical_record DROP COLUMN declined_diagnostics_notes', 'DO 0');
PREPARE stmt_048 FROM @sql_048;
EXECUTE stmt_048;
DEALLOCATE PREPARE stmt_048;

SET @col_048 = (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'medical_record' AND COLUMN_NAME = 'assessment_stage');
SET @sql_048 = IF(@col_048 > 0, 'ALTER TABLE medical_record DROP COLUMN assessment_stage', 'DO 0');
PREPARE stmt_048 FROM @sql_048;
EXECUTE stmt_048;
DEALLOCATE PREPARE stmt_048;

SET @col_048 = (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'medical_record' AND COLUMN_NAME = 'initial_assessment_completed_at');
SET @sql_048 = IF(@col_048 > 0, 'ALTER TABLE medical_record DROP COLUMN initial_assessment_completed_at', 'DO 0');
PREPARE stmt_048 FROM @sql_048;
EXECUTE stmt_048;
DEALLOCATE PREPARE stmt_048;

SET @col_048 = (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'medical_record' AND COLUMN_NAME = 'encounter_started_at');
SET @sql_048 = IF(@col_048 > 0, 'ALTER TABLE medical_record DROP COLUMN encounter_started_at', 'DO 0');
PREPARE stmt_048 FROM @sql_048;
EXECUTE stmt_048;
DEALLOCATE PREPARE stmt_048;

-- ============================================================================
-- 8. Revert business_settings
-- ============================================================================

SET @chk_048 = (
    SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS
    WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'business_settings' AND CONSTRAINT_NAME = 'chk_bs_vet_ltfu_days'
);
SET @sql_048 = IF(@chk_048 > 0, 'ALTER TABLE business_settings DROP CHECK chk_bs_vet_ltfu_days', 'DO 0');
PREPARE stmt_048 FROM @sql_048;
EXECUTE stmt_048;
DEALLOCATE PREPARE stmt_048;

SET @col_048 = (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'business_settings' AND COLUMN_NAME = 'vet_lost_to_followup_days');
SET @sql_048 = IF(@col_048 > 0, 'ALTER TABLE business_settings DROP COLUMN vet_lost_to_followup_days', 'DO 0');
PREPARE stmt_048 FROM @sql_048;
EXECUTE stmt_048;
DEALLOCATE PREPARE stmt_048;

SET @col_048 = (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'business_settings' AND COLUMN_NAME = 'vet_lab_receiving_email');
SET @sql_048 = IF(@col_048 > 0, 'ALTER TABLE business_settings DROP COLUMN vet_lab_receiving_email', 'DO 0');
PREPARE stmt_048 FROM @sql_048;
EXECUTE stmt_048;
DEALLOCATE PREPARE stmt_048;
