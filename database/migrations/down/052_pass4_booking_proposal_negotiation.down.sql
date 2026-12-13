-- Rollback for Migration 052: Pass 4 Booking Overlap Enforcement & 20-Minute Proposal Negotiation
SET time_zone = '+00:00';

SET @idx_052_prop_exp = (
    SELECT COUNT(*)
    FROM information_schema.STATISTICS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'appointment'
      AND INDEX_NAME = 'idx_appt_proposal_expires'
);
SET @sql_052_drop_idx = IF(
    @idx_052_prop_exp > 0,
    'DROP INDEX idx_appt_proposal_expires ON appointment',
    'DO 0'
);
PREPARE s_052_drop_idx FROM @sql_052_drop_idx;
EXECUTE s_052_drop_idx;
DEALLOCATE PREPARE s_052_drop_idx;

ALTER TABLE appointment
    DROP COLUMN IF EXISTS expiration_reason,
    DROP COLUMN IF EXISTS counter_proposal_count,
    DROP COLUMN IF EXISTS proposal_expires_at,
    DROP COLUMN IF EXISTS proposed_end_at,
    DROP COLUMN IF EXISTS proposed_start_at;
