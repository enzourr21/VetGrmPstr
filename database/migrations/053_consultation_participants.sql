-- Migration 053: Consultation Participants (Employees Involved)
-- Forward-only, idempotent MySQL 8.4 migration.
-- Reversible companion: database/migrations/down/053_consultation_participants.down.sql

SET time_zone = '+00:00';

CREATE TABLE IF NOT EXISTS consultation_participants (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    medical_record_id INT UNSIGNED NOT NULL,
    business_unit_id INT UNSIGNED NOT NULL DEFAULT 2,
    employee_id INT UNSIGNED NOT NULL,
    added_by_user_id INT UNSIGNED NULL DEFAULT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uk_cp_record_emp (medical_record_id, employee_id),
    KEY idx_cp_employee (employee_id),
    CONSTRAINT chk_cp_vet_unit CHECK (business_unit_id = 2),
    CONSTRAINT fk_cp_record_unit FOREIGN KEY (medical_record_id, business_unit_id)
        REFERENCES medical_record (medical_record_id, business_unit_id) ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT fk_cp_employee FOREIGN KEY (employee_id)
        REFERENCES employee (employee_id) ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT fk_cp_added_by FOREIGN KEY (added_by_user_id)
        REFERENCES user_account (user_account_id) ON DELETE RESTRICT ON UPDATE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci
  COMMENT='Optional supporting clinical staff involved in a Unit-2 medical consultation (never overwrites attending_employee_id).';
