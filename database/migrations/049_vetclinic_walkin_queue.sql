-- Migration 049: Veterinary Clinic (Unit 2) Walk-In Queue & Claim Workflow
-- Minimal, additive, idempotent columns on `appointment` to separate walk-in arrival
-- time (UTC) from consultation claim/start time (UTC) and keep unclaimed walk-ins
-- off the scheduled calendar.
-- Reversible companion: database/migrations/down/049_vetclinic_walkin_queue.down.sql

-- 1. is_walk_in flag (0 = scheduled/booked, 1 = walk-in)
SET @col_appt_is_walkin_049 = (
    SELECT COUNT(*)
    FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'appointment'
      AND COLUMN_NAME = 'is_walk_in'
);
SET @sql_appt_is_walkin_049 = IF(
    @col_appt_is_walkin_049 = 0,
    'ALTER TABLE appointment ADD COLUMN is_walk_in TINYINT(1) NOT NULL DEFAULT 0 AFTER appointment_type',
    'DO 0'
);
PREPARE s_appt_is_walkin_049 FROM @sql_appt_is_walkin_049;
EXECUTE s_appt_is_walkin_049;
DEALLOCATE PREPARE s_appt_is_walkin_049;

-- 2. walk_in_arrived_at (UTC DATETIME stamped automatically when receptionist registers walk-in)
SET @col_appt_walkin_arrived_049 = (
    SELECT COUNT(*)
    FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'appointment'
      AND COLUMN_NAME = 'walk_in_arrived_at'
);
SET @sql_appt_walkin_arrived_049 = IF(
    @col_appt_walkin_arrived_049 = 0,
    'ALTER TABLE appointment ADD COLUMN walk_in_arrived_at DATETIME NULL DEFAULT NULL AFTER is_walk_in',
    'DO 0'
);
PREPARE s_appt_walkin_arrived_049 FROM @sql_appt_walkin_arrived_049;
EXECUTE s_appt_walkin_arrived_049;
DEALLOCATE PREPARE s_appt_walkin_arrived_049;

-- 3. walk_in_claimed_at (UTC DATETIME stamped when Nurse or Vet takes over & starts consultation)
SET @col_appt_walkin_claimed_049 = (
    SELECT COUNT(*)
    FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'appointment'
      AND COLUMN_NAME = 'walk_in_claimed_at'
);
SET @sql_appt_walkin_claimed_049 = IF(
    @col_appt_walkin_claimed_049 = 0,
    'ALTER TABLE appointment ADD COLUMN walk_in_claimed_at DATETIME NULL DEFAULT NULL AFTER walk_in_arrived_at',
    'DO 0'
);
PREPARE s_appt_walkin_claimed_049 FROM @sql_appt_walkin_claimed_049;
EXECUTE s_appt_walkin_claimed_049;
DEALLOCATE PREPARE s_appt_walkin_claimed_049;

-- 4. walk_in_claimed_by_employee_id (claiming Nurse or Vet employee_id)
SET @col_appt_walkin_claimer_049 = (
    SELECT COUNT(*)
    FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'appointment'
      AND COLUMN_NAME = 'walk_in_claimed_by_employee_id'
);
SET @sql_appt_walkin_claimer_049 = IF(
    @col_appt_walkin_claimer_049 = 0,
    'ALTER TABLE appointment ADD COLUMN walk_in_claimed_by_employee_id INT UNSIGNED NULL DEFAULT NULL AFTER walk_in_claimed_at',
    'DO 0'
);
PREPARE s_appt_walkin_claimer_049 FROM @sql_appt_walkin_claimer_049;
EXECUTE s_appt_walkin_claimer_049;
DEALLOCATE PREPARE s_appt_walkin_claimer_049;

-- 5. Composite index for fast Walk-in Queue & Calendar exclusion queries
SET @idx_appt_walkin_queue_049 = (
    SELECT COUNT(*)
    FROM information_schema.STATISTICS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'appointment'
      AND INDEX_NAME = 'idx_appt_walkin_queue'
);
SET @sql_idx_appt_walkin_queue_049 = IF(
    @idx_appt_walkin_queue_049 = 0,
    'ALTER TABLE appointment ADD INDEX idx_appt_walkin_queue (business_unit_id, is_walk_in, walk_in_claimed_at, walk_in_arrived_at)',
    'DO 0'
);
PREPARE s_idx_appt_walkin_queue_049 FROM @sql_idx_appt_walkin_queue_049;
EXECUTE s_idx_appt_walkin_queue_049;
DEALLOCATE PREPARE s_idx_appt_walkin_queue_049;
