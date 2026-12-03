-- Rollback Migration 035: Safely drop composite integrity FKs, CHECK constraints,
-- and supporting unique indexes in strict child-to-parent order, restoring Migration 034 FKs
-- without deleting or rewriting any clinical data.

-- 1. medical_prescription
SET @fk = (SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'medical_prescription' AND CONSTRAINT_NAME = 'fk_mp_record_unit_pet_cust');
SET @sql = IF(@fk > 0, 'ALTER TABLE medical_prescription DROP FOREIGN KEY fk_mp_record_unit_pet_cust', 'DO 0');
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

SET @fk = (SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'medical_prescription' AND CONSTRAINT_NAME = 'fk_mp_prescriber_emp_unit');
SET @sql = IF(@fk > 0, 'ALTER TABLE medical_prescription DROP FOREIGN KEY fk_mp_prescriber_emp_unit', 'DO 0');
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

SET @chk = (SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'medical_prescription' AND CONSTRAINT_NAME = 'chk_mp_vet_unit');
SET @sql = IF(@chk > 0, 'ALTER TABLE medical_prescription DROP CHECK chk_mp_vet_unit', 'DO 0');
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

SET @fk = (SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'medical_prescription' AND CONSTRAINT_NAME = 'fk_mp_record');
SET @sql = IF(@fk = 0, 'ALTER TABLE medical_prescription ADD CONSTRAINT fk_mp_record FOREIGN KEY (medical_record_id) REFERENCES medical_record (medical_record_id) ON DELETE CASCADE', 'DO 0');
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

SET @fk = (SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'medical_prescription' AND CONSTRAINT_NAME = 'fk_mp_prescriber_emp');
SET @sql = IF(@fk = 0, 'ALTER TABLE medical_prescription ADD CONSTRAINT fk_mp_prescriber_emp FOREIGN KEY (prescribed_by_employee_id) REFERENCES employee (employee_id) ON DELETE SET NULL', 'DO 0');
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

-- 2. medical_treatment
SET @fk = (SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'medical_treatment' AND CONSTRAINT_NAME = 'fk_mt_record_unit_pet');
SET @sql = IF(@fk > 0, 'ALTER TABLE medical_treatment DROP FOREIGN KEY fk_mt_record_unit_pet', 'DO 0');
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

SET @fk = (SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'medical_treatment' AND CONSTRAINT_NAME = 'fk_mt_admin_emp_unit');
SET @sql = IF(@fk > 0, 'ALTER TABLE medical_treatment DROP FOREIGN KEY fk_mt_admin_emp_unit', 'DO 0');
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

SET @chk = (SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'medical_treatment' AND CONSTRAINT_NAME = 'chk_mt_vet_unit');
SET @sql = IF(@chk > 0, 'ALTER TABLE medical_treatment DROP CHECK chk_mt_vet_unit', 'DO 0');
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

SET @fk = (SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'medical_treatment' AND CONSTRAINT_NAME = 'fk_mt_record');
SET @sql = IF(@fk = 0, 'ALTER TABLE medical_treatment ADD CONSTRAINT fk_mt_record FOREIGN KEY (medical_record_id) REFERENCES medical_record (medical_record_id) ON DELETE CASCADE', 'DO 0');
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

SET @fk = (SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'medical_treatment' AND CONSTRAINT_NAME = 'fk_mt_admin_emp');
SET @sql = IF(@fk = 0, 'ALTER TABLE medical_treatment ADD CONSTRAINT fk_mt_admin_emp FOREIGN KEY (administered_by_employee_id) REFERENCES employee (employee_id) ON DELETE SET NULL', 'DO 0');
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

-- 3. medical_diagnostic_test
SET @fk = (SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'medical_diagnostic_test' AND CONSTRAINT_NAME = 'fk_mdt_record_unit_pet');
SET @sql = IF(@fk > 0, 'ALTER TABLE medical_diagnostic_test DROP FOREIGN KEY fk_mdt_record_unit_pet', 'DO 0');
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

SET @fk = (SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'medical_diagnostic_test' AND CONSTRAINT_NAME = 'fk_mdt_ordered_emp_unit');
SET @sql = IF(@fk > 0, 'ALTER TABLE medical_diagnostic_test DROP FOREIGN KEY fk_mdt_ordered_emp_unit', 'DO 0');
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

SET @fk = (SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'medical_diagnostic_test' AND CONSTRAINT_NAME = 'fk_mdt_recorded_emp_unit');
SET @sql = IF(@fk > 0, 'ALTER TABLE medical_diagnostic_test DROP FOREIGN KEY fk_mdt_recorded_emp_unit', 'DO 0');
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

SET @fk = (SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'medical_diagnostic_test' AND CONSTRAINT_NAME = 'fk_mdt_reviewed_emp_unit');
SET @sql = IF(@fk > 0, 'ALTER TABLE medical_diagnostic_test DROP FOREIGN KEY fk_mdt_reviewed_emp_unit', 'DO 0');
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

SET @chk = (SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'medical_diagnostic_test' AND CONSTRAINT_NAME = 'chk_mdt_vet_unit');
SET @sql = IF(@chk > 0, 'ALTER TABLE medical_diagnostic_test DROP CHECK chk_mdt_vet_unit', 'DO 0');
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

SET @fk = (SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'medical_diagnostic_test' AND CONSTRAINT_NAME = 'fk_mdt_record');
SET @sql = IF(@fk = 0, 'ALTER TABLE medical_diagnostic_test ADD CONSTRAINT fk_mdt_record FOREIGN KEY (medical_record_id) REFERENCES medical_record (medical_record_id) ON DELETE CASCADE', 'DO 0');
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

SET @fk = (SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'medical_diagnostic_test' AND CONSTRAINT_NAME = 'fk_mdt_ordered_emp');
SET @sql = IF(@fk = 0, 'ALTER TABLE medical_diagnostic_test ADD CONSTRAINT fk_mdt_ordered_emp FOREIGN KEY (ordered_by_employee_id) REFERENCES employee (employee_id) ON DELETE SET NULL', 'DO 0');
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

SET @fk = (SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'medical_diagnostic_test' AND CONSTRAINT_NAME = 'fk_mdt_recorded_emp');
SET @sql = IF(@fk = 0, 'ALTER TABLE medical_diagnostic_test ADD CONSTRAINT fk_mdt_recorded_emp FOREIGN KEY (result_recorded_by_employee_id) REFERENCES employee (employee_id) ON DELETE SET NULL', 'DO 0');
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

SET @fk = (SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'medical_diagnostic_test' AND CONSTRAINT_NAME = 'fk_mdt_reviewed_emp');
SET @sql = IF(@fk = 0, 'ALTER TABLE medical_diagnostic_test ADD CONSTRAINT fk_mdt_reviewed_emp FOREIGN KEY (reviewed_by_employee_id) REFERENCES employee (employee_id) ON DELETE SET NULL', 'DO 0');
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

-- 4. medical_record_revision
SET @fk = (SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'medical_record_revision' AND CONSTRAINT_NAME = 'fk_mrr_record_unit');
SET @sql = IF(@fk > 0, 'ALTER TABLE medical_record_revision DROP FOREIGN KEY fk_mrr_record_unit', 'DO 0');
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

SET @fk = (SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'medical_record_revision' AND CONSTRAINT_NAME = 'fk_mrr_actor_emp_unit');
SET @sql = IF(@fk > 0, 'ALTER TABLE medical_record_revision DROP FOREIGN KEY fk_mrr_actor_emp_unit', 'DO 0');
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

SET @chk = (SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'medical_record_revision' AND CONSTRAINT_NAME = 'chk_mrr_vet_unit');
SET @sql = IF(@chk > 0, 'ALTER TABLE medical_record_revision DROP CHECK chk_mrr_vet_unit', 'DO 0');
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

SET @col_mrr = (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'medical_record_revision' AND COLUMN_NAME = 'business_unit_id');
SET @sql = IF(@col_mrr > 0, 'ALTER TABLE medical_record_revision DROP COLUMN business_unit_id', 'DO 0');
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

SET @fk = (SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'medical_record_revision' AND CONSTRAINT_NAME = 'fk_mrr_record');
SET @sql = IF(@fk = 0, 'ALTER TABLE medical_record_revision ADD CONSTRAINT fk_mrr_record FOREIGN KEY (medical_record_id) REFERENCES medical_record (medical_record_id) ON DELETE CASCADE', 'DO 0');
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

SET @fk = (SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'medical_record_revision' AND CONSTRAINT_NAME = 'fk_mrr_actor_emp');
SET @sql = IF(@fk = 0, 'ALTER TABLE medical_record_revision ADD CONSTRAINT fk_mrr_actor_emp FOREIGN KEY (actor_employee_id) REFERENCES employee (employee_id) ON DELETE SET NULL', 'DO 0');
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

-- 5. medical_record
SET @fk = (SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'medical_record' AND CONSTRAINT_NAME = 'fk_mr_pet_owner');
SET @sql = IF(@fk > 0, 'ALTER TABLE medical_record DROP FOREIGN KEY fk_mr_pet_owner', 'DO 0');
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

SET @fk = (SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'medical_record' AND CONSTRAINT_NAME = 'fk_mr_appt_unit_owner');
SET @sql = IF(@fk > 0, 'ALTER TABLE medical_record DROP FOREIGN KEY fk_mr_appt_unit_owner', 'DO 0');
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

SET @fk = (SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'medical_record' AND CONSTRAINT_NAME = 'fk_mr_appt_pet_match');
SET @sql = IF(@fk > 0, 'ALTER TABLE medical_record DROP FOREIGN KEY fk_mr_appt_pet_match', 'DO 0');
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

SET @fk = (SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'medical_record' AND CONSTRAINT_NAME = 'fk_mr_attending_emp_unit');
SET @sql = IF(@fk > 0, 'ALTER TABLE medical_record DROP FOREIGN KEY fk_mr_attending_emp_unit', 'DO 0');
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

SET @fk = (SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'medical_record' AND CONSTRAINT_NAME = 'fk_mr_finalized_emp_unit');
SET @sql = IF(@fk > 0, 'ALTER TABLE medical_record DROP FOREIGN KEY fk_mr_finalized_emp_unit', 'DO 0');
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

SET @fk = (SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'medical_record' AND CONSTRAINT_NAME = 'fk_mr_revised_emp_unit');
SET @sql = IF(@fk > 0, 'ALTER TABLE medical_record DROP FOREIGN KEY fk_mr_revised_emp_unit', 'DO 0');
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

SET @chk = (SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'medical_record' AND CONSTRAINT_NAME = 'chk_mr_appt_pair');
SET @sql = IF(@chk > 0, 'ALTER TABLE medical_record DROP CHECK chk_mr_appt_pair', 'DO 0');
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

SET @chk = (SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'medical_record' AND CONSTRAINT_NAME = 'chk_mr_vet_unit');
SET @sql = IF(@chk > 0, 'ALTER TABLE medical_record DROP CHECK chk_mr_vet_unit', 'DO 0');
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

SET @idx = (SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'medical_record' AND INDEX_NAME = 'uq_mr_id_unit_pet_cust');
SET @sql = IF(@idx > 0, 'ALTER TABLE medical_record DROP INDEX uq_mr_id_unit_pet_cust', 'DO 0');
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

SET @idx = (SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'medical_record' AND INDEX_NAME = 'uq_mr_id_unit_pet');
SET @sql = IF(@idx > 0, 'ALTER TABLE medical_record DROP INDEX uq_mr_id_unit_pet', 'DO 0');
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

SET @idx = (SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'medical_record' AND INDEX_NAME = 'uq_mr_id_unit');
SET @sql = IF(@idx > 0, 'ALTER TABLE medical_record DROP INDEX uq_mr_id_unit', 'DO 0');
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

SET @fk = (SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'medical_record' AND CONSTRAINT_NAME = 'fk_mr_appointment');
SET @sql = IF(@fk = 0, 'ALTER TABLE medical_record ADD CONSTRAINT fk_mr_appointment FOREIGN KEY (appointment_id) REFERENCES appointment (appointment_id) ON DELETE SET NULL', 'DO 0');
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

SET @fk = (SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'medical_record' AND CONSTRAINT_NAME = 'fk_mr_appointment_pet');
SET @sql = IF(@fk = 0, 'ALTER TABLE medical_record ADD CONSTRAINT fk_mr_appointment_pet FOREIGN KEY (appointment_pet_id) REFERENCES appointment_pet (appointment_pet_id) ON DELETE SET NULL', 'DO 0');
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

SET @fk = (SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'medical_record' AND CONSTRAINT_NAME = 'fk_mr_attending_emp');
SET @sql = IF(@fk = 0, 'ALTER TABLE medical_record ADD CONSTRAINT fk_mr_attending_emp FOREIGN KEY (attending_employee_id) REFERENCES employee (employee_id) ON DELETE SET NULL', 'DO 0');
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

SET @fk = (SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'medical_record' AND CONSTRAINT_NAME = 'fk_mr_finalized_emp');
SET @sql = IF(@fk = 0, 'ALTER TABLE medical_record ADD CONSTRAINT fk_mr_finalized_emp FOREIGN KEY (finalized_by_employee_id) REFERENCES employee (employee_id) ON DELETE SET NULL', 'DO 0');
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

SET @fk = (SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'medical_record' AND CONSTRAINT_NAME = 'fk_mr_revised_emp');
SET @sql = IF(@fk = 0, 'ALTER TABLE medical_record ADD CONSTRAINT fk_mr_revised_emp FOREIGN KEY (last_revised_by_employee_id) REFERENCES employee (employee_id) ON DELETE SET NULL', 'DO 0');
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

-- 6. Supporting unique keys on parent tables
SET @idx = (SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'employee' AND INDEX_NAME = 'uq_employee_id_unit');
SET @sql = IF(@idx > 0, 'ALTER TABLE employee DROP INDEX uq_employee_id_unit', 'DO 0');
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

SET @idx = (SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'appointment_pet' AND INDEX_NAME = 'uq_appt_pet_id_appt_pet');
SET @sql = IF(@idx > 0, 'ALTER TABLE appointment_pet DROP INDEX uq_appt_pet_id_appt_pet', 'DO 0');
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

SET @idx = (SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'appointment' AND INDEX_NAME = 'uq_appt_id_unit_customer');
SET @sql = IF(@idx > 0, 'ALTER TABLE appointment DROP INDEX uq_appt_id_unit_customer', 'DO 0');
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

SET @idx = (SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'pet' AND INDEX_NAME = 'uq_pet_id_customer');
SET @sql = IF(@idx > 0, 'ALTER TABLE pet DROP INDEX uq_pet_id_customer', 'DO 0');
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;
