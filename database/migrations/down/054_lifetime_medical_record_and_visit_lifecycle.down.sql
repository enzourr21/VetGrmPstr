-- Rollback Migration 054: Remove UNIQUE(pet_id) and Visit-level lifecycle columns
-- Note: Consolidated duplicate medical_record shells cannot be automatically split back.

SET time_zone = '+00:00';

SET @uq_054 = (SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'medical_record' AND INDEX_NAME = 'uq_mr_pet_id');
SET @sql_054 = IF(@uq_054 > 0, 'ALTER TABLE medical_record DROP INDEX uq_mr_pet_id', 'DO 0');
PREPARE s_054 FROM @sql_054; EXECUTE s_054; DEALLOCATE PREPARE s_054;

SET @fk_054 = (SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'consultation_participants' AND CONSTRAINT_NAME = 'fk_cp_encounter_record_unit');
SET @sql_054 = IF(@fk_054 > 0, 'ALTER TABLE consultation_participants DROP FOREIGN KEY fk_cp_encounter_record_unit', 'DO 0');
PREPARE s_054 FROM @sql_054; EXECUTE s_054; DEALLOCATE PREPARE s_054;

SET @fk_054 = (SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'medical_record_addenda' AND CONSTRAINT_NAME = 'fk_mra_encounter_record_unit');
SET @sql_054 = IF(@fk_054 > 0, 'ALTER TABLE medical_record_addenda DROP FOREIGN KEY fk_mra_encounter_record_unit', 'DO 0');
PREPARE s_054 FROM @sql_054; EXECUTE s_054; DEALLOCATE PREPARE s_054;

SET @fk_054 = (SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'medical_prescription' AND CONSTRAINT_NAME = 'fk_mp_encounter_record_unit');
SET @sql_054 = IF(@fk_054 > 0, 'ALTER TABLE medical_prescription DROP FOREIGN KEY fk_mp_encounter_record_unit', 'DO 0');
PREPARE s_054 FROM @sql_054; EXECUTE s_054; DEALLOCATE PREPARE s_054;
