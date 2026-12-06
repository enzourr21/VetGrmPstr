-- Manual rollback companion for Migration 040 (MySQL 8.4 compatible)
--
-- IMPORTANT — Intentionally Irreversible Data Correction:
--   Migration 040 sets `delivery_attempt.dispatched_at = NULL` on legacy failed Attempt #1 rows
--   whose `dispatched_at` was fabricated by Migration 038's backfill.
--
--   Rolling back Migration 040 MUST NOT copy `failed_at` back into `dispatched_at` or invent
--   replacement timestamps, as doing so would silently restore false historical dispatch data.
--   Therefore this rollback script performs no destructive or fabricating data writes and leaves
--   Migration 039's schema constraints (`dispatched_at NULL`, `chk_da_retry_dispatched_at`) intact.
--
--   If an operator needs to inspect the pre-040 values for auditing, restore from the pre-migration
--   database backup/snapshot taken before applying Migration 040.

DO 0;
