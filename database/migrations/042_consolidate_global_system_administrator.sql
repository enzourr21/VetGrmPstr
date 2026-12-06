-- Migration 042: Consolidate Super Administrator into Global System Administrator
--
-- Safety invariants:
--   1. Never silently promotes any account to global System Administrator (user_account.is_super_admin = 1).
--   2. Archives every removed legacy SUPER_ADMINISTRATOR and SYSTEM_ADMINISTRATOR account_role row into
--      legacy_admin_role_migration_audit before removal so operators can review accounts that previously
--      held unit-scoped SYSTEM_ADMINISTRATOR roles.
--   3. Removes ONLY obsolete SUPER_ADMINISTRATOR and SYSTEM_ADMINISTRATOR rows from account_role;
--      legitimate Business Manager and operational employee role assignments are completely preserved,
--      even on accounts that also hold global System Administrator authority.
--   4. Preserves existing role rows and user_account.is_super_admin column until all downstream
--      audit/schema dependencies are retired.

CREATE TABLE IF NOT EXISTS legacy_admin_role_migration_audit (
    archive_id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    user_account_id INT UNSIGNED NOT NULL,
    email VARCHAR(255) NOT NULL,
    was_global_system_admin TINYINT(1) NOT NULL DEFAULT 0,
    legacy_role_name VARCHAR(60) NOT NULL,
    legacy_business_unit_id INT UNSIGNED NOT NULL,
    had_other_unit_roles TINYINT(1) NOT NULL DEFAULT 0,
    migration_action VARCHAR(64) NOT NULL,
    archived_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uk_legacy_admin_role_archive (user_account_id, legacy_role_name, legacy_business_unit_id),
    KEY idx_legacy_admin_role_action (migration_action),
    CONSTRAINT fk_legacy_admin_audit_user FOREIGN KEY (user_account_id) REFERENCES user_account(user_account_id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

INSERT IGNORE INTO legacy_admin_role_migration_audit (
    user_account_id,
    email,
    was_global_system_admin,
    legacy_role_name,
    legacy_business_unit_id,
    had_other_unit_roles,
    migration_action
)
SELECT
    ar.user_account_id,
    ua.email,
    ua.is_super_admin,
    r.role_name,
    ar.business_unit_id,
    CASE
        WHEN EXISTS (
            SELECT 1
            FROM account_role ar_other
            JOIN role r_other ON r_other.role_id = ar_other.role_id
            WHERE ar_other.user_account_id = ar.user_account_id
              AND r_other.role_name NOT IN ('SUPER_ADMINISTRATOR', 'SYSTEM_ADMINISTRATOR')
        ) THEN 1
        ELSE 0
    END AS had_other_unit_roles,
    CASE
        WHEN ua.is_super_admin = 1 THEN 'removed_redundant_on_global_admin'
        ELSE 'removed_unit_scoped_requires_manual_review'
    END AS migration_action
FROM account_role ar
JOIN role r ON r.role_id = ar.role_id
JOIN user_account ua ON ua.user_account_id = ar.user_account_id
WHERE r.role_name IN ('SUPER_ADMINISTRATOR', 'SYSTEM_ADMINISTRATOR');

DELETE ar
FROM account_role AS ar
JOIN role AS r ON r.role_id = ar.role_id
WHERE r.role_name IN ('SUPER_ADMINISTRATOR', 'SYSTEM_ADMINISTRATOR');

UPDATE employee_invitation AS ei
SET status = 'revoked',
    revoked_at = COALESCE(revoked_at, UTC_TIMESTAMP()),
    revoke_reason = 'obsolete_unit_admin_role_retired',
    updated_at = UTC_TIMESTAMP()
WHERE status = 'pending'
  AND EXISTS (
      SELECT 1
      FROM employee_invitation_role eir
      JOIN role r ON r.role_id = eir.role_id
      WHERE eir.invitation_id = ei.invitation_id
        AND r.role_name IN ('SUPER_ADMINISTRATOR', 'SYSTEM_ADMINISTRATOR')
  );

UPDATE business_position
SET position_status = 'inactive'
WHERE position_name IN (
    'System Administrator',
    'Pet Store System Administrator',
    'Veterinary Clinic System Administrator',
    'Grooming Services System Administrator'
)
  AND position_status = 'active';

UPDATE employee AS e
JOIN user_account AS ua ON ua.user_account_id = e.user_account_id
SET e.position = 'System Administrator',
    e.business_unit_id = CASE
        WHEN EXISTS (
            SELECT 1
            FROM account_role ar_op
            WHERE ar_op.user_account_id = ua.user_account_id
        ) THEN e.business_unit_id
        ELSE NULL
    END
WHERE ua.is_super_admin = 1
  AND e.position = 'Super Administrator';

UPDATE role
SET description = 'Retired legacy role superseded by global System Administrator designation (user_account.is_super_admin = 1)'
WHERE role_name IN ('SUPER_ADMINISTRATOR', 'SYSTEM_ADMINISTRATOR');

INSERT INTO audit_log (actor_user_id, business_unit_id, action_code, target_type, target_id, summary, ip_address)
VALUES (
    NULL,
    NULL,
    'rbac.system_admin_consolidated',
    'migration',
    42,
    'Consolidated Super Administrator into global System Administrator (user_account.is_super_admin = 1), archived legacy admin account_role rows for manual review without silent promotion, and retired unit-scoped SYSTEM_ADMINISTRATOR assignments.',
    'MIGRATION'
);
