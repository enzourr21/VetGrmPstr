-- Migration 052: Pass 4 Booking Overlap Enforcement & 20-Minute Proposal Negotiation
-- Forward-only, idempotent MySQL 8.4 migration.
-- Reversible companion: database/migrations/down/052_pass4_booking_proposal_negotiation.down.sql
--
-- Changes:
--   1. Adds 'Expired' status to `appointment_status` lookup table (idempotent).
--   2. Adds nullable proposal & negotiation columns on `appointment`:
--        - proposed_start_at (DATETIME NULL, business-unit local schedule datetime)
--        - proposed_end_at (DATETIME NULL, business-unit local schedule datetime)
--        - proposal_expires_at (DATETIME NULL, stored strictly in UTC)
--        - counter_proposal_count (TINYINT UNSIGNED NOT NULL DEFAULT 0)
--        - expiration_reason (VARCHAR(255) NULL DEFAULT NULL)
--   3. Adds composite index `idx_appt_proposal_expires` on `(appointment_status_id, proposal_expires_at)`
--      for fast zero-cron lazy expiration queries.

SET time_zone = '+00:00';

-- 1. Ensure 'Expired' exists in appointment_status
INSERT IGNORE INTO appointment_status (status_name) VALUES ('Expired');

-- 2a. appointment.proposed_start_at
SET @col_052_prop_start = (
    SELECT COUNT(*)
    FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'appointment'
      AND COLUMN_NAME = 'proposed_start_at'
);
SET @sql_052_prop_start = IF(
    @col_052_prop_start = 0,
    'ALTER TABLE appointment ADD COLUMN proposed_start_at DATETIME NULL DEFAULT NULL AFTER appointment_end',
    'DO 0'
);
PREPARE s_052_prop_start FROM @sql_052_prop_start;
EXECUTE s_052_prop_start;
DEALLOCATE PREPARE s_052_prop_start;

-- 2b. appointment.proposed_end_at
SET @col_052_prop_end = (
    SELECT COUNT(*)
    FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'appointment'
      AND COLUMN_NAME = 'proposed_end_at'
);
SET @sql_052_prop_end = IF(
    @col_052_prop_end = 0,
    'ALTER TABLE appointment ADD COLUMN proposed_end_at DATETIME NULL DEFAULT NULL AFTER proposed_start_at',
    'DO 0'
);
PREPARE s_052_prop_end FROM @sql_052_prop_end;
EXECUTE s_052_prop_end;
DEALLOCATE PREPARE s_052_prop_end;

-- 2c. appointment.proposal_expires_at (UTC)
SET @col_052_prop_exp = (
    SELECT COUNT(*)
    FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'appointment'
      AND COLUMN_NAME = 'proposal_expires_at'
);
SET @sql_052_prop_exp = IF(
    @col_052_prop_exp = 0,
    'ALTER TABLE appointment ADD COLUMN proposal_expires_at DATETIME NULL DEFAULT NULL COMMENT "UTC timestamp when staff proposal soft-hold expires (20 min)" AFTER proposed_end_at',
    'DO 0'
);
PREPARE s_052_prop_exp FROM @sql_052_prop_exp;
EXECUTE s_052_prop_exp;
DEALLOCATE PREPARE s_052_prop_exp;

-- 2d. appointment.counter_proposal_count
SET @col_052_counter_cnt = (
    SELECT COUNT(*)
    FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'appointment'
      AND COLUMN_NAME = 'counter_proposal_count'
);
SET @sql_052_counter_cnt = IF(
    @col_052_counter_cnt = 0,
    'ALTER TABLE appointment ADD COLUMN counter_proposal_count TINYINT UNSIGNED NOT NULL DEFAULT 0 AFTER proposal_expires_at',
    'DO 0'
);
PREPARE s_052_counter_cnt FROM @sql_052_counter_cnt;
EXECUTE s_052_counter_cnt;
DEALLOCATE PREPARE s_052_counter_cnt;

-- 2e. appointment.expiration_reason
SET @col_052_exp_reason = (
    SELECT COUNT(*)
    FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'appointment'
      AND COLUMN_NAME = 'expiration_reason'
);
SET @sql_052_exp_reason = IF(
    @col_052_exp_reason = 0,
    'ALTER TABLE appointment ADD COLUMN expiration_reason VARCHAR(255) NULL DEFAULT NULL AFTER counter_proposal_count',
    'DO 0'
);
PREPARE s_052_exp_reason FROM @sql_052_exp_reason;
EXECUTE s_052_exp_reason;
DEALLOCATE PREPARE s_052_exp_reason;

-- 3. Index for zero-cron lazy proposal expiration
SET @idx_052_prop_exp = (
    SELECT COUNT(*)
    FROM information_schema.STATISTICS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'appointment'
      AND INDEX_NAME = 'idx_appt_proposal_expires'
);
SET @sql_052_idx = IF(
    @idx_052_prop_exp = 0,
    'CREATE INDEX idx_appt_proposal_expires ON appointment (appointment_status_id, proposal_expires_at)',
    'DO 0'
);
PREPARE s_052_idx FROM @sql_052_idx;
EXECUTE s_052_idx;
DEALLOCATE PREPARE s_052_idx;
