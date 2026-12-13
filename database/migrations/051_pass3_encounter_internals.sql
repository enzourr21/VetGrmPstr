-- Migration 051: Pass 3 Encounter Internals
-- Forward-only, idempotent MySQL 8.4 migration.
-- Reversible companion: database/migrations/down/051_pass3_encounter_internals.down.sql
--
-- Changes:
--   1. Adds `service.requires_veterinarian` (TINYINT(1) NOT NULL DEFAULT 1) and backfills
--      routine/nurse-eligible medical procedures (e.g., Vaccination, Microchip) to 0.
--   2. Adds `medical_record.finalization_type` (ENUM('VETERINARIAN','NURSE_PROCEDURE') NULL)
--      and backfills existing finalized records to 'VETERINARIAN'.
--   3. Creates append-only child table `medical_record_addenda` and migrates any legacy
--      `medical_record_revision` POST_FINALIZATION_ADDENDUM rows without data loss.

SET time_zone = '+00:00';

-- ============================================================================
-- 1. service.requires_veterinarian
-- ============================================================================

SET @col_svc_reqvet_051 = (
    SELECT COUNT(*)
    FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'service'
      AND COLUMN_NAME = 'requires_veterinarian'
);
SET @sql_svc_reqvet_051 = IF(
    @col_svc_reqvet_051 = 0,
    'ALTER TABLE service ADD COLUMN requires_veterinarian TINYINT(1) NOT NULL DEFAULT 1 AFTER service_category',
    'DO 0'
);
PREPARE s_svc_reqvet_051 FROM @sql_svc_reqvet_051;
EXECUTE s_svc_reqvet_051;
DEALLOCATE PREPARE s_svc_reqvet_051;

-- Backfill newly added column: grooming services and non-doctor routine medical procedures -> 0
SET @sql_svc_backfill_051 = IF(
    @col_svc_reqvet_051 = 0,
    "UPDATE service SET requires_veterinarian = 0 WHERE service_category = 'grooming' OR (service_category = 'medical' AND service_name NOT LIKE '%Exam%' AND service_name NOT LIKE '%Dental%' AND service_name NOT LIKE '%Panel%' AND service_name NOT LIKE '%Surgery%' AND service_name NOT LIKE '%Consult%' AND service_name NOT LIKE '%Diagnostic%' AND service_name NOT LIKE '%X-Ray%' AND service_name NOT LIKE '%Ultrasound%')",
    'DO 0'
);
PREPARE s_svc_backfill_051 FROM @sql_svc_backfill_051;
EXECUTE s_svc_backfill_051;
DEALLOCATE PREPARE s_svc_backfill_051;

-- ============================================================================
-- 2. medical_record.finalization_type
-- ============================================================================

SET @col_mr_fintype_051 = (
    SELECT COUNT(*)
    FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'medical_record'
      AND COLUMN_NAME = 'finalization_type'
);
SET @sql_mr_fintype_051 = IF(
    @col_mr_fintype_051 = 0,
    "ALTER TABLE medical_record ADD COLUMN finalization_type ENUM('VETERINARIAN','NURSE_PROCEDURE') NULL DEFAULT NULL AFTER finalized_by_user_id",
    'DO 0'
);
PREPARE s_mr_fintype_051 FROM @sql_mr_fintype_051;
EXECUTE s_mr_fintype_051;
DEALLOCATE PREPARE s_mr_fintype_051;

UPDATE medical_record
SET finalization_type = 'VETERINARIAN'
WHERE record_status IN ('FINALIZED', 'REVISED')
  AND finalization_type IS NULL;

-- ============================================================================
-- 3. Append-Only Child Table: medical_record_addenda
-- ============================================================================

CREATE TABLE IF NOT EXISTS medical_record_addenda (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    medical_record_id INT UNSIGNED NOT NULL,
    business_unit_id INT UNSIGNED NOT NULL DEFAULT 2,
    employee_id INT UNSIGNED NULL DEFAULT NULL,
    user_account_id INT UNSIGNED NULL DEFAULT NULL,
    author_role VARCHAR(40) NOT NULL,
    note_body TEXT NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_mra_record_created (medical_record_id, created_at, id),
    KEY idx_mra_employee (employee_id),
    CONSTRAINT chk_mra_vet_unit CHECK (business_unit_id = 2),
    CONSTRAINT fk_mra_record_unit FOREIGN KEY (medical_record_id, business_unit_id)
        REFERENCES medical_record (medical_record_id, business_unit_id) ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT fk_mra_employee FOREIGN KEY (employee_id)
        REFERENCES employee (employee_id) ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT fk_mra_user FOREIGN KEY (user_account_id)
        REFERENCES user_account (user_account_id) ON DELETE RESTRICT ON UPDATE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci
  COMMENT='Append-only post-finalization clinical addenda ledger (UTC timestamps; no updates or deletes).';

-- Migrate any legacy POST_FINALIZATION_ADDENDUM rows from medical_record_revision (idempotent)
INSERT INTO medical_record_addenda (
    medical_record_id,
    business_unit_id,
    employee_id,
    user_account_id,
    author_role,
    note_body,
    created_at
)
SELECT
    r.medical_record_id,
    r.business_unit_id,
    r.actor_employee_id,
    r.actor_user_id,
    'Veterinarian' AS author_role,
    COALESCE(
        NULLIF(TRIM(JSON_UNQUOTE(JSON_EXTRACT(r.snapshot_json, '$.event_details.addendum_notes'))), ''),
        NULLIF(TRIM(r.revision_reason), ''),
        'Post-finalization addendum'
    ) AS note_body,
    r.created_at
FROM medical_record_revision r
WHERE r.event_type = 'POST_FINALIZATION_ADDENDUM'
  AND r.business_unit_id = 2
  AND NOT EXISTS (
      SELECT 1
      FROM medical_record_addenda mra
      WHERE mra.medical_record_id = r.medical_record_id
        AND mra.created_at = r.created_at
  )
ORDER BY r.revision_number ASC;
