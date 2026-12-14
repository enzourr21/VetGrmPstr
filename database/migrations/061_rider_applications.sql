-- Migration 061: Self-Service Rider Applications for Cross-Unit Delivery Personnel
-- Forward-only, idempotent MySQL 8.4 migration.
-- Reversible companion: database/migrations/down/061_rider_applications.down.sql

SET time_zone = '+00:00';

CREATE TABLE IF NOT EXISTS rider_application (
    application_id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    user_id INT UNSIGNED NOT NULL,
    license_number VARCHAR(60) NOT NULL,
    vehicle_type VARCHAR(60) NOT NULL,
    plate_number VARCHAR(30) NULL DEFAULT NULL,
    notes TEXT NULL,
    status ENUM('PENDING', 'APPROVED', 'REJECTED') NOT NULL DEFAULT 'PENDING',
    reviewed_by_user_id INT UNSIGNED NULL DEFAULT NULL,
    review_notes TEXT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    reviewed_at DATETIME NULL DEFAULT NULL,
    INDEX idx_rider_app_user_status (user_id, status, created_at),
    INDEX idx_rider_app_status_created (status, created_at),
    CONSTRAINT fk_rider_app_user FOREIGN KEY (user_id) REFERENCES user_account (user_account_id) ON DELETE CASCADE ON UPDATE RESTRICT,
    CONSTRAINT fk_rider_app_reviewer FOREIGN KEY (reviewed_by_user_id) REFERENCES user_account (user_account_id) ON DELETE SET NULL ON UPDATE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
