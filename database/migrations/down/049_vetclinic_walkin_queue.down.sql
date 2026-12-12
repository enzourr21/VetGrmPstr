-- Rollback for Migration 049: Veterinary Clinic (Unit 2) Walk-In Queue & Claim Workflow

SET @idx_appt_walkin_queue_049_d = (
    SELECT COUNT(*)
    FROM information_schema.STATISTICS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'appointment'
      AND INDEX_NAME = 'idx_appt_walkin_queue'
);
SET @sql_idx_appt_walkin_queue_049_d = IF(
    @idx_appt_walkin_queue_049_d > 0,
    'ALTER TABLE appointment DROP INDEX idx_appt_walkin_queue',
    'DO 0'
);
PREPARE s_idx_appt_walkin_queue_049_d FROM @sql_idx_appt_walkin_queue_049_d;
EXECUTE s_idx_appt_walkin_queue_049_d;
DEALLOCATE PREPARE s_idx_appt_walkin_queue_049_d;

SET @col_appt_walkin_claimer_049_d = (
    SELECT COUNT(*)
    FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'appointment'
      AND COLUMN_NAME = 'walk_in_claimed_by_employee_id'
);
SET @sql_appt_walkin_claimer_049_d = IF(
    @col_appt_walkin_claimer_049_d > 0,
    'ALTER TABLE appointment DROP COLUMN walk_in_claimed_by_employee_id',
    'DO 0'
);
PREPARE s_appt_walkin_claimer_049_d FROM @sql_appt_walkin_claimer_049_d;
EXECUTE s_appt_walkin_claimer_049_d;
DEALLOCATE PREPARE s_appt_walkin_claimer_049_d;

SET @col_appt_walkin_claimed_049_d = (
    SELECT COUNT(*)
    FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'appointment'
      AND COLUMN_NAME = 'walk_in_claimed_at'
);
SET @sql_appt_walkin_claimed_049_d = IF(
    @col_appt_walkin_claimed_049_d > 0,
    'ALTER TABLE appointment DROP COLUMN walk_in_claimed_at',
    'DO 0'
);
PREPARE s_appt_walkin_claimed_049_d FROM @sql_appt_walkin_claimed_049_d;
EXECUTE s_appt_walkin_claimed_049_d;
DEALLOCATE PREPARE s_appt_walkin_claimed_049_d;

SET @col_appt_walkin_arrived_049_d = (
    SELECT COUNT(*)
    FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'appointment'
      AND COLUMN_NAME = 'walk_in_arrived_at'
);
SET @sql_appt_walkin_arrived_049_d = IF(
    @col_appt_walkin_arrived_049_d > 0,
    'ALTER TABLE appointment DROP COLUMN walk_in_arrived_at',
    'DO 0'
);
PREPARE s_appt_walkin_arrived_049_d FROM @sql_appt_walkin_arrived_049_d;
EXECUTE s_appt_walkin_arrived_049_d;
DEALLOCATE PREPARE s_appt_walkin_arrived_049_d;

SET @col_appt_is_walkin_049_d = (
    SELECT COUNT(*)
    FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'appointment'
      AND COLUMN_NAME = 'is_walk_in'
);
SET @sql_appt_is_walkin_049_d = IF(
    @col_appt_is_walkin_049_d > 0,
    'ALTER TABLE appointment DROP COLUMN is_walk_in',
    'DO 0'
);
PREPARE s_appt_is_walkin_049_d FROM @sql_appt_is_walkin_049_d;
EXECUTE s_appt_is_walkin_049_d;
DEALLOCATE PREPARE s_appt_is_walkin_049_d;
