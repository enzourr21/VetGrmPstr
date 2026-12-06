-- Rollback for Migration 043: Retire Obsolete Inventory Manager Role and Interface
--
-- SECURITY NOTE:
--   This rollback intentionally does NOT automatically re-insert removed INVENTORY_MANAGER
--   rows into account_role, and intentionally does NOT reactivate revoked invitations or
--   deactivated Inventory Manager positions. Automatically restoring retired role assignments
--   during a rollback could silently re-grant obsolete access.
--
--   The provenance table `legacy_inventory_manager_role_migration_audit` is preserved by default
--   so operators can explicitly inspect previously archived assignments:
--     SELECT * FROM legacy_inventory_manager_role_migration_audit ORDER BY archive_id;
--   Only drop `legacy_inventory_manager_role_migration_audit` manually after completing any audit review.

UPDATE role
SET description = 'Pet Store stock oversight: tracks inventory levels, receiving, and stock accuracy'
WHERE role_name = 'INVENTORY_MANAGER';

DELETE FROM schema_migrations
WHERE filename = '043_retire_inventory_manager_role.sql';
