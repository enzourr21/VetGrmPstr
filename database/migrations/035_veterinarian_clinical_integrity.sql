-- Migration 035: Enforce database-level business-unit, ownership, appointment-pet,
-- parent-record, and clinician-unit integrity for Veterinary Clinic clinical tables.
-- Forward-only corrective migration on top of Migration 034 (never modifies 034 in place).
-- Reversible via database/migrations/down/035_veterinarian_clinical_integrity.down.sql.

-- ============================================================================
-- 1. Supporting composite unique keys on existing parent tables (non-destructive)
-- ============================================================================

SET @idx_pet = (
    SELECT COUNT(*) FROM information_schema.STATISTICS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'pet' AND INDEX_NAME = 'uq_pet_id_customer'
);
SET @sql = IF(@idx_pet = 0,
    'ALTER TABLE pet ADD UNIQUE KEY uq_pet_id_customer (pet_id, customer_id)',
    'DO 0'
);
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

SET @idx_appt = (
    SELECT COUNT(*) FROM information_schema.STATISTICS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'appointment' AND INDEX_NAME = 'uq_appt_id_unit_customer'
);
SET @sql = IF(@idx_appt = 0,
    'ALTER TABLE appointment ADD UNIQUE KEY uq_appt_id_unit_customer (appointment_id, business_unit_id, customer_id)',
    'DO 0'
);
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

SET @idx_ap = (
    SELECT COUNT(*) FROM information_schema.STATISTICS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'appointment_pet' AND INDEX_NAME = 'uq_appt_pet_id_appt_pet'
);
SET @sql = IF(@idx_ap = 0,
    'ALTER TABLE appointment_pet ADD UNIQUE KEY uq_appt_pet_id_appt_pet (appointment_pet_id, appointment_id, pet_id)',
    'DO 0'
);
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

SET @idx_emp = (
    SELECT COUNT(*) FROM information_schema.STATISTICS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'employee' AND INDEX_NAME = 'uq_employee_id_unit'
);
SET @sql = IF(@idx_emp = 0,
    'ALTER TABLE employee ADD UNIQUE KEY uq_employee_id_unit (employee_id, business_unit_id)',
    'DO 0'
);
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

-- ============================================================================
-- 2. medical_record composite unique keys, CHECK constraints, and composite FKs
-- ============================================================================

SET @idx_mr1 = (
    SELECT COUNT(*) FROM information_schema.STATISTICS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'medical_record' AND INDEX_NAME = 'uq_mr_id_unit'
);
SET @sql = IF(@idx_mr1 = 0,
    'ALTER TABLE medical_record ADD UNIQUE KEY uq_mr_id_unit (medical_record_id, business_unit_id)',
    'DO 0'
);
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

SET @idx_mr2 = (
    SELECT COUNT(*) FROM information_schema.STATISTICS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'medical_record' AND INDEX_NAME = 'uq_mr_id_unit_pet'
);
SET @sql = IF(@idx_mr2 = 0,
    'ALTER TABLE medical_record ADD UNIQUE KEY uq_mr_id_unit_pet (medical_record_id, business_unit_id, pet_id)',
    'DO 0'
);
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

SET @idx_mr3 = (
    SELECT COUNT(*) FROM information_schema.STATISTICS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'medical_record' AND INDEX_NAME = 'uq_mr_id_unit_pet_cust'
);
SET @sql = IF(@idx_mr3 = 0,
    'ALTER TABLE medical_record ADD UNIQUE KEY uq_mr_id_unit_pet_cust (medical_record_id, business_unit_id, pet_id, customer_id)',
    'DO 0'
);
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

-- Drop weaker single-column SET NULL FKs on medical_record before adding composite RESTRICT FKs
SET @fk = (SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'medical_record' AND CONSTRAINT_NAME = 'fk_mr_appointment');
SET @sql = IF(@fk > 0, 'ALTER TABLE medical_record DROP FOREIGN KEY fk_mr_appointment', 'DO 0');
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

SET @fk = (SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'medical_record' AND CONSTRAINT_NAME = 'fk_mr_appointment_pet');
SET @sql = IF(@fk > 0, 'ALTER TABLE medical_record DROP FOREIGN KEY fk_mr_appointment_pet', 'DO 0');
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

SET @fk = (SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'medical_record' AND CONSTRAINT_NAME = 'fk_mr_attending_emp');
SET @sql = IF(@fk > 0, 'ALTER TABLE medical_record DROP FOREIGN KEY fk_mr_attending_emp', 'DO 0');
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

SET @fk = (SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'medical_record' AND CONSTRAINT_NAME = 'fk_mr_finalized_emp');
SET @sql = IF(@fk > 0, 'ALTER TABLE medical_record DROP FOREIGN KEY fk_mr_finalized_emp', 'DO 0');
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

SET @fk = (SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'medical_record' AND CONSTRAINT_NAME = 'fk_mr_revised_emp');
SET @sql = IF(@fk > 0, 'ALTER TABLE medical_record DROP FOREIGN KEY fk_mr_revised_emp', 'DO 0');
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

-- CHECK constraints on medical_record
SET @chk = (SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'medical_record' AND CONSTRAINT_NAME = 'chk_mr_vet_unit');
SET @sql = IF(@chk = 0, 'ALTER TABLE medical_record ADD CONSTRAINT chk_mr_vet_unit CHECK (business_unit_id = 2)', 'DO 0');
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

SET @chk = (SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'medical_record' AND CONSTRAINT_NAME = 'chk_mr_appt_pair');
SET @sql = IF(@chk = 0, 'ALTER TABLE medical_record ADD CONSTRAINT chk_mr_appt_pair CHECK ((appointment_id IS NULL AND appointment_pet_id IS NULL) OR (appointment_id IS NOT NULL AND appointment_pet_id IS NOT NULL))', 'DO 0');
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

-- Composite FKs on medical_record
SET @fk = (SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'medical_record' AND CONSTRAINT_NAME = 'fk_mr_pet_owner');
SET @sql = IF(@fk = 0, 'ALTER TABLE medical_record ADD CONSTRAINT fk_mr_pet_owner FOREIGN KEY (pet_id, customer_id) REFERENCES pet (pet_id, customer_id) ON DELETE RESTRICT ON UPDATE RESTRICT', 'DO 0');
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

SET @fk = (SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'medical_record' AND CONSTRAINT_NAME = 'fk_mr_appt_unit_owner');
SET @sql = IF(@fk = 0, 'ALTER TABLE medical_record ADD CONSTRAINT fk_mr_appt_unit_owner FOREIGN KEY (appointment_id, business_unit_id, customer_id) REFERENCES appointment (appointment_id, business_unit_id, customer_id) ON DELETE RESTRICT ON UPDATE RESTRICT', 'DO 0');
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

SET @fk = (SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'medical_record' AND CONSTRAINT_NAME = 'fk_mr_appt_pet_match');
SET @sql = IF(@fk = 0, 'ALTER TABLE medical_record ADD CONSTRAINT fk_mr_appt_pet_match FOREIGN KEY (appointment_pet_id, appointment_id, pet_id) REFERENCES appointment_pet (appointment_pet_id, appointment_id, pet_id) ON DELETE RESTRICT ON UPDATE RESTRICT', 'DO 0');
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

SET @fk = (SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'medical_record' AND CONSTRAINT_NAME = 'fk_mr_attending_emp_unit');
SET @sql = IF(@fk = 0, 'ALTER TABLE medical_record ADD CONSTRAINT fk_mr_attending_emp_unit FOREIGN KEY (attending_employee_id, business_unit_id) REFERENCES employee (employee_id, business_unit_id) ON DELETE RESTRICT ON UPDATE RESTRICT', 'DO 0');
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

SET @fk = (SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'medical_record' AND CONSTRAINT_NAME = 'fk_mr_finalized_emp_unit');
SET @sql = IF(@fk = 0, 'ALTER TABLE medical_record ADD CONSTRAINT fk_mr_finalized_emp_unit FOREIGN KEY (finalized_by_employee_id, business_unit_id) REFERENCES employee (employee_id, business_unit_id) ON DELETE RESTRICT ON UPDATE RESTRICT', 'DO 0');
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

SET @fk = (SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'medical_record' AND CONSTRAINT_NAME = 'fk_mr_revised_emp_unit');
SET @sql = IF(@fk = 0, 'ALTER TABLE medical_record ADD CONSTRAINT fk_mr_revised_emp_unit FOREIGN KEY (last_revised_by_employee_id, business_unit_id) REFERENCES employee (employee_id, business_unit_id) ON DELETE RESTRICT ON UPDATE RESTRICT', 'DO 0');
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

-- ============================================================================
-- 3. medical_record_revision unit-scoped parent & clinician FKs
-- ============================================================================

SET @col_mrr = (
    SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'medical_record_revision' AND COLUMN_NAME = 'business_unit_id'
);
SET @sql = IF(@col_mrr = 0,
    'ALTER TABLE medical_record_revision ADD COLUMN business_unit_id INT UNSIGNED NOT NULL DEFAULT 2 AFTER medical_record_id',
    'DO 0'
);
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

SET @fk = (SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'medical_record_revision' AND CONSTRAINT_NAME = 'fk_mrr_record');
SET @sql = IF(@fk > 0, 'ALTER TABLE medical_record_revision DROP FOREIGN KEY fk_mrr_record', 'DO 0');
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

SET @fk = (SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'medical_record_revision' AND CONSTRAINT_NAME = 'fk_mrr_actor_emp');
SET @sql = IF(@fk > 0, 'ALTER TABLE medical_record_revision DROP FOREIGN KEY fk_mrr_actor_emp', 'DO 0');
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

SET @chk = (SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'medical_record_revision' AND CONSTRAINT_NAME = 'chk_mrr_vet_unit');
SET @sql = IF(@chk = 0, 'ALTER TABLE medical_record_revision ADD CONSTRAINT chk_mrr_vet_unit CHECK (business_unit_id = 2)', 'DO 0');
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

SET @fk = (SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'medical_record_revision' AND CONSTRAINT_NAME = 'fk_mrr_record_unit');
SET @sql = IF(@fk = 0, 'ALTER TABLE medical_record_revision ADD CONSTRAINT fk_mrr_record_unit FOREIGN KEY (medical_record_id, business_unit_id) REFERENCES medical_record (medical_record_id, business_unit_id) ON DELETE CASCADE ON UPDATE RESTRICT', 'DO 0');
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

SET @fk = (SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'medical_record_revision' AND CONSTRAINT_NAME = 'fk_mrr_actor_emp_unit');
SET @sql = IF(@fk = 0, 'ALTER TABLE medical_record_revision ADD CONSTRAINT fk_mrr_actor_emp_unit FOREIGN KEY (actor_employee_id, business_unit_id) REFERENCES employee (employee_id, business_unit_id) ON DELETE RESTRICT ON UPDATE RESTRICT', 'DO 0');
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

-- ============================================================================
-- 4. medical_diagnostic_test composite parent-record, unit, pet, and employee FKs
-- ============================================================================

SET @fk = (SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'medical_diagnostic_test' AND CONSTRAINT_NAME = 'fk_mdt_record');
SET @sql = IF(@fk > 0, 'ALTER TABLE medical_diagnostic_test DROP FOREIGN KEY fk_mdt_record', 'DO 0');
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

SET @fk = (SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'medical_diagnostic_test' AND CONSTRAINT_NAME = 'fk_mdt_ordered_emp');
SET @sql = IF(@fk > 0, 'ALTER TABLE medical_diagnostic_test DROP FOREIGN KEY fk_mdt_ordered_emp', 'DO 0');
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

SET @fk = (SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'medical_diagnostic_test' AND CONSTRAINT_NAME = 'fk_mdt_recorded_emp');
SET @sql = IF(@fk > 0, 'ALTER TABLE medical_diagnostic_test DROP FOREIGN KEY fk_mdt_recorded_emp', 'DO 0');
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

SET @fk = (SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'medical_diagnostic_test' AND CONSTRAINT_NAME = 'fk_mdt_reviewed_emp');
SET @sql = IF(@fk > 0, 'ALTER TABLE medical_diagnostic_test DROP FOREIGN KEY fk_mdt_reviewed_emp', 'DO 0');
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

SET @chk = (SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'medical_diagnostic_test' AND CONSTRAINT_NAME = 'chk_mdt_vet_unit');
SET @sql = IF(@chk = 0, 'ALTER TABLE medical_diagnostic_test ADD CONSTRAINT chk_mdt_vet_unit CHECK (business_unit_id = 2)', 'DO 0');
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

SET @fk = (SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'medical_diagnostic_test' AND CONSTRAINT_NAME = 'fk_mdt_record_unit_pet');
SET @sql = IF(@fk = 0, 'ALTER TABLE medical_diagnostic_test ADD CONSTRAINT fk_mdt_record_unit_pet FOREIGN KEY (medical_record_id, business_unit_id, pet_id) REFERENCES medical_record (medical_record_id, business_unit_id, pet_id) ON DELETE CASCADE ON UPDATE RESTRICT', 'DO 0');
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

SET @fk = (SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'medical_diagnostic_test' AND CONSTRAINT_NAME = 'fk_mdt_ordered_emp_unit');
SET @sql = IF(@fk = 0, 'ALTER TABLE medical_diagnostic_test ADD CONSTRAINT fk_mdt_ordered_emp_unit FOREIGN KEY (ordered_by_employee_id, business_unit_id) REFERENCES employee (employee_id, business_unit_id) ON DELETE RESTRICT ON UPDATE RESTRICT', 'DO 0');
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

SET @fk = (SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'medical_diagnostic_test' AND CONSTRAINT_NAME = 'fk_mdt_recorded_emp_unit');
SET @sql = IF(@fk = 0, 'ALTER TABLE medical_diagnostic_test ADD CONSTRAINT fk_mdt_recorded_emp_unit FOREIGN KEY (result_recorded_by_employee_id, business_unit_id) REFERENCES employee (employee_id, business_unit_id) ON DELETE RESTRICT ON UPDATE RESTRICT', 'DO 0');
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

SET @fk = (SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'medical_diagnostic_test' AND CONSTRAINT_NAME = 'fk_mdt_reviewed_emp_unit');
SET @sql = IF(@fk = 0, 'ALTER TABLE medical_diagnostic_test ADD CONSTRAINT fk_mdt_reviewed_emp_unit FOREIGN KEY (reviewed_by_employee_id, business_unit_id) REFERENCES employee (employee_id, business_unit_id) ON DELETE RESTRICT ON UPDATE RESTRICT', 'DO 0');
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

-- ============================================================================
-- 5. medical_treatment composite parent-record, unit, pet, and employee FKs
-- ============================================================================

SET @fk = (SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'medical_treatment' AND CONSTRAINT_NAME = 'fk_mt_record');
SET @sql = IF(@fk > 0, 'ALTER TABLE medical_treatment DROP FOREIGN KEY fk_mt_record', 'DO 0');
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

SET @fk = (SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'medical_treatment' AND CONSTRAINT_NAME = 'fk_mt_admin_emp');
SET @sql = IF(@fk > 0, 'ALTER TABLE medical_treatment DROP FOREIGN KEY fk_mt_admin_emp', 'DO 0');
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

SET @chk = (SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'medical_treatment' AND CONSTRAINT_NAME = 'chk_mt_vet_unit');
SET @sql = IF(@chk = 0, 'ALTER TABLE medical_treatment ADD CONSTRAINT chk_mt_vet_unit CHECK (business_unit_id = 2)', 'DO 0');
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

SET @fk = (SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'medical_treatment' AND CONSTRAINT_NAME = 'fk_mt_record_unit_pet');
SET @sql = IF(@fk = 0, 'ALTER TABLE medical_treatment ADD CONSTRAINT fk_mt_record_unit_pet FOREIGN KEY (medical_record_id, business_unit_id, pet_id) REFERENCES medical_record (medical_record_id, business_unit_id, pet_id) ON DELETE CASCADE ON UPDATE RESTRICT', 'DO 0');
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

SET @fk = (SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'medical_treatment' AND CONSTRAINT_NAME = 'fk_mt_admin_emp_unit');
SET @sql = IF(@fk = 0, 'ALTER TABLE medical_treatment ADD CONSTRAINT fk_mt_admin_emp_unit FOREIGN KEY (administered_by_employee_id, business_unit_id) REFERENCES employee (employee_id, business_unit_id) ON DELETE RESTRICT ON UPDATE RESTRICT', 'DO 0');
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

-- ============================================================================
-- 6. medical_prescription composite parent-record, unit, pet, owner, and employee FKs
-- ============================================================================

SET @fk = (SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'medical_prescription' AND CONSTRAINT_NAME = 'fk_mp_record');
SET @sql = IF(@fk > 0, 'ALTER TABLE medical_prescription DROP FOREIGN KEY fk_mp_record', 'DO 0');
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

SET @fk = (SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'medical_prescription' AND CONSTRAINT_NAME = 'fk_mp_prescriber_emp');
SET @sql = IF(@fk > 0, 'ALTER TABLE medical_prescription DROP FOREIGN KEY fk_mp_prescriber_emp', 'DO 0');
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

SET @chk = (SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'medical_prescription' AND CONSTRAINT_NAME = 'chk_mp_vet_unit');
SET @sql = IF(@chk = 0, 'ALTER TABLE medical_prescription ADD CONSTRAINT chk_mp_vet_unit CHECK (business_unit_id = 2)', 'DO 0');
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

SET @fk = (SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'medical_prescription' AND CONSTRAINT_NAME = 'fk_mp_record_unit_pet_cust');
SET @sql = IF(@fk = 0, 'ALTER TABLE medical_prescription ADD CONSTRAINT fk_mp_record_unit_pet_cust FOREIGN KEY (medical_record_id, business_unit_id, pet_id, customer_id) REFERENCES medical_record (medical_record_id, business_unit_id, pet_id, customer_id) ON DELETE CASCADE ON UPDATE RESTRICT', 'DO 0');
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

SET @fk = (SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'medical_prescription' AND CONSTRAINT_NAME = 'fk_mp_prescriber_emp_unit');
SET @sql = IF(@fk = 0, 'ALTER TABLE medical_prescription ADD CONSTRAINT fk_mp_prescriber_emp_unit FOREIGN KEY (prescribed_by_employee_id, business_unit_id) REFERENCES employee (employee_id, business_unit_id) ON DELETE RESTRICT ON UPDATE RESTRICT', 'DO 0');
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;
