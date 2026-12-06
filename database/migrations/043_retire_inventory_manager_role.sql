-- Migration 043: Retire Obsolete Inventory Manager Role and Interface
--
-- Safety invariants:
--   1. Never silently promotes former Inventory Managers to BUSINESS_MANAGER or any other role.
--   2. Archives every removed INVENTORY_MANAGER account_role row into
--      legacy_inventory_manager_role_migration_audit before removal so operators can review
--      affected employee accounts and manually assign an approved role if needed.
--   3. Removes ONLY obsolete INVENTORY_MANAGER rows from account_role; user_account, employee,
--      and all unrelated role assignments are completely preserved.
--   4. Revokes only pending invitations that reference INVENTORY_MANAGER.
--   5. Deactivates 'Inventory Manager' business_position rows without deleting historical records.
--   6. Preserves all shared Pet Store & cross-unit business tables (product, inventory_stock,
--      purchase_order, purchase_order_request, customer_order, delivery_attempt, temp access keys)
--      and keeps the retired role row in `role` for referential integrity.

CREATE TABLE IF NOT EXISTS legacy_inventory_manager_role_migration_audit (
    archive_id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    user_account_id INT UNSIGNED NOT NULL,
    email VARCHAR(255) NOT NULL,
    legacy_business_unit_id INT UNSIGNED NOT NULL,
    had_other_unit_roles TINYINT(1) NOT NULL DEFAULT 0,
    migration_action VARCHAR(64) NOT NULL,
    archived_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uk_legacy_im_role_archive (user_account_id, legacy_business_unit_id),
    KEY idx_legacy_im_role_action (migration_action),
    CONSTRAINT fk_legacy_im_audit_user FOREIGN KEY (user_account_id) REFERENCES user_account(user_account_id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

INSERT IGNORE INTO legacy_inventory_manager_role_migration_audit (
    user_account_id,
    email,
    legacy_business_unit_id,
    had_other_unit_roles,
    migration_action
)
SELECT
    ar.user_account_id,
    ua.email,
    ar.business_unit_id,
    CASE
        WHEN EXISTS (
            SELECT 1
            FROM account_role ar_other
            JOIN role r_other ON r_other.role_id = ar_other.role_id
            WHERE ar_other.user_account_id = ar.user_account_id
              AND r_other.role_name <> 'INVENTORY_MANAGER'
        ) THEN 1
        ELSE 0
    END AS had_other_unit_roles,
    'removed_obsolete_inventory_manager_requires_manual_review' AS migration_action
FROM account_role ar
JOIN role r ON r.role_id = ar.role_id
JOIN user_account ua ON ua.user_account_id = ar.user_account_id
WHERE r.role_name = 'INVENTORY_MANAGER';

DELETE ar
FROM account_role AS ar
JOIN role AS r ON r.role_id = ar.role_id
WHERE r.role_name = 'INVENTORY_MANAGER';

UPDATE employee_invitation AS ei
SET status = 'revoked',
    revoked_at = COALESCE(revoked_at, UTC_TIMESTAMP()),
    revoke_reason = 'obsolete_inventory_manager_role_retired',
    updated_at = UTC_TIMESTAMP()
WHERE status = 'pending'
  AND EXISTS (
      SELECT 1
      FROM employee_invitation_role eir
      JOIN role r ON r.role_id = eir.role_id
      WHERE eir.invitation_id = ei.invitation_id
        AND r.role_name = 'INVENTORY_MANAGER'
  );

UPDATE business_position
SET position_status = 'inactive'
WHERE position_name = 'Inventory Manager'
  AND position_status = 'active';

UPDATE role
SET description = 'Retired obsolete role removed from approved business structure'
WHERE role_name = 'INVENTORY_MANAGER';

INSERT INTO audit_log (actor_user_id, business_unit_id, action_code, target_type, target_id, summary, ip_address)
VALUES (
    NULL,
    NULL,
    'rbac.inventory_manager_retired',
    'migration',
    43,
    'Retired obsolete INVENTORY_MANAGER role, archived legacy account_role assignments for manual review without silent promotion, revoked pending INVENTORY_MANAGER invitations, and deactivated Inventory Manager business positions while preserving all shared inventory, order, and purchase order request workflows.',
    'MIGRATION'
);
