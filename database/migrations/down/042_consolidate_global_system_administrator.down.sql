-- Rollback for Migration 042: Consolidate Super Administrator into Global System Administrator
--
-- SECURITY NOTE:
--   This rollback intentionally does NOT automatically re-insert removed SUPER_ADMINISTRATOR or
--   SYSTEM_ADMINISTRATOR rows into account_role, and intentionally does NOT reactivate revoked
--   invitations. Automatically restoring legacy administrative role assignments during a rollback
--   could silently re-grant incorrect or unauthorized access.
--
--   The provenance table `legacy_admin_role_migration_audit` is preserved by default so operators
--   can explicitly inspect previously archived assignments:
--     SELECT * FROM legacy_admin_role_migration_audit ORDER BY archive_id;
--   Only drop `legacy_admin_role_migration_audit` manually after completing any audit review.

UPDATE role
SET description = 'Highest-level permanent account with unrestricted system-wide administrative access'
WHERE role_name = 'SUPER_ADMINISTRATOR';

UPDATE role
SET description = 'Manages accounts, roles, positions, and permissions within the assigned business unit'
WHERE role_name = 'SYSTEM_ADMINISTRATOR';

UPDATE employee AS e
JOIN user_account AS ua ON ua.user_account_id = e.user_account_id
SET e.position = 'Super Administrator'
WHERE ua.is_super_admin = 1
  AND e.position = 'System Administrator';

DELETE FROM schema_migrations
WHERE filename = '042_consolidate_global_system_administrator.sql';
