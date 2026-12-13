-- Rollback for Migration 051: Pass 3 Encounter Internals

DROP TABLE IF EXISTS medical_record_addenda;

SET @col_mr_fintype_051_down = (
    SELECT COUNT(*)
    FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'medical_record'
      AND COLUMN_NAME = 'finalization_type'
);
SET @sql_mr_fintype_051_down = IF(
    @col_mr_fintype_051_down > 0,
    'ALTER TABLE medical_record DROP COLUMN finalization_type',
    'DO 0'
);
PREPARE s_mr_fintype_051_down FROM @sql_mr_fintype_051_down;
EXECUTE s_mr_fintype_051_down;
DEALLOCATE PREPARE s_mr_fintype_051_down;

SET @col_svc_reqvet_051_down = (
    SELECT COUNT(*)
    FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'service'
      AND COLUMN_NAME = 'requires_veterinarian'
);
SET @sql_svc_reqvet_051_down = IF(
    @col_svc_reqvet_051_down > 0,
    'ALTER TABLE service DROP COLUMN requires_veterinarian',
    'DO 0'
);
PREPARE s_svc_reqvet_051_down FROM @sql_svc_reqvet_051_down;
EXECUTE s_svc_reqvet_051_down;
DEALLOCATE PREPARE s_svc_reqvet_051_down;
