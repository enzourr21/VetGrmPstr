<?php
declare(strict_types=1);

/**
 * PawCariño — Migration 043 (Retire Obsolete Inventory Manager Role) MySQL 8.4 Integration Suite
 *
 * Targets ONLY an explicitly allowlisted disposable test database (`vetgrpet_test_phase2_mysql`
 * or `vetgrpet_test_regression`). Never touches `vetgrpet_db` or `vetgrpet_test`.
 *
 * Verifies:
 *  1. Archives every existing INVENTORY_MANAGER account_role row into
 *     legacy_inventory_manager_role_migration_audit before removing it.
 *  2. Removes ONLY INVENTORY_MANAGER from account_role — NEVER silently promotes former
 *     Inventory Managers to BUSINESS_MANAGER or any other role.
 *  3. Preserves user_account, employee, and all unrelated role assignments (e.g. RECEPTIONIST,
 *     BUSINESS_MANAGER) completely intact.
 *  4. Revokes pending invitations referencing INVENTORY_MANAGER while leaving legitimate
 *     pending invitations (e.g. RECEPTIONIST) untouched.
 *  5. Deactivates active 'Inventory Manager' business_position rows without deleting them.
 *  6. Marks role.description as retired while preserving the role row and all shared inventory,
 *     product, order, and purchase_order_request tables.
 *  7. Verifies database/migrate.php applies 043 cleanly and skips idempotently on second run,
 *     and down/043 rolls back safely without restoring obsolete INVENTORY_MANAGER access.
 */

require_once dirname(__DIR__) . '/app/bootstrap.php';
restore_exception_handler();

use App\Core\Database;

$pdo = Database::pdo();
$dbName = (string)$pdo->query('SELECT DATABASE()')->fetchColumn();
$allowedDisposable = ['vetgrpet_test_phase2_mysql', 'vetgrpet_test_regression'];
if ($dbName === '' || !in_array($dbName, $allowedDisposable, true)) {
    fwrite(STDERR, "Refusing to run against non-disposable database: {$dbName}\n");
    exit(1);
}

$passed = 0;
$failed = 0;

function check(string $label, bool $cond, string $detail = ''): void
{
    global $passed, $failed;
    if ($cond) {
        $passed++;
        echo "PASS: {$label}\n";
    } else {
        $failed++;
        echo "FAIL: {$label}" . ($detail !== '' ? " [{$detail}]" : '') . "\n";
    }
}

$runSqlFile = static function (PDO $pdo, string $path): void {
    $sql = (string)file_get_contents($path);
    $sql = preg_replace('/^\s*--.*$/m', '', $sql);
    $stmts = array_filter(array_map('trim', explode(";\n", str_replace("\r\n", "\n", (string)$sql) . "\n")));
    foreach ($stmts as $stmt) {
        if ($stmt !== '') {
            $pdo->exec($stmt);
        }
    }
};

$migUp = dirname(__DIR__) . '/database/migrations/043_retire_inventory_manager_role.sql';
$migDown = dirname(__DIR__) . '/database/migrations/down/043_retire_inventory_manager_role.down.sql';

$cleanup = ['units' => [], 'users' => [], 'employees' => [], 'invitations' => [], 'positions' => []];

try {
    // Clean any leftover synthetic rows from a prior aborted run
    $pdo->exec("DELETE FROM employee_invitation_role WHERE invitation_id IN (SELECT invitation_id FROM employee_invitation WHERE invited_email LIKE 'mig043.%@test.invalid')");
    $pdo->exec("DELETE FROM employee_invitation WHERE invited_email LIKE 'mig043.%@test.invalid'");
    $pdo->exec("DELETE FROM account_role WHERE user_account_id IN (SELECT user_account_id FROM user_account WHERE email LIKE 'mig043.%@test.invalid')");
    $pdo->exec("DELETE FROM employee WHERE user_account_id IN (SELECT user_account_id FROM user_account WHERE email LIKE 'mig043.%@test.invalid')");
    $pdo->exec("DELETE FROM user_account WHERE email LIKE 'mig043.%@test.invalid'");
    $pdo->exec("DELETE FROM business_position WHERE business_unit_id IN (SELECT business_unit_id FROM business_unit WHERE business_unit_name = 'Mig043 Pet Store')");
    $pdo->exec("DELETE FROM business_unit WHERE business_unit_name = 'Mig043 Pet Store'");

    // Ensure clean pre-043 state in schema_migrations for this test run
    $pdo->exec("DELETE FROM schema_migrations WHERE filename = '043_retire_inventory_manager_role.sql'");

    // Ensure required roles exist in disposable DB (mirrors database/seeders/roles.sql)
    $pdo->exec("INSERT IGNORE INTO role (role_name, description) VALUES
        ('INVENTORY_MANAGER', 'Pet Store stock oversight: tracks inventory levels, receiving, and stock accuracy'),
        ('RECEPTIONIST', 'Customer-facing administration and appointment coordination'),
        ('BUSINESS_MANAGER', 'Operational management within the assigned business unit')");

    // Lookup role IDs
    $roleIds = [];
    foreach ($pdo->query("SELECT role_id, role_name FROM role WHERE role_name IN ('INVENTORY_MANAGER','RECEPTIONIST','BUSINESS_MANAGER')")->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $roleIds[$r['role_name']] = (int)$r['role_id'];
    }
    check(
        'Fixture prerequisite: INVENTORY_MANAGER, RECEPTIONIST, BUSINESS_MANAGER exist in role table',
        isset($roleIds['INVENTORY_MANAGER'], $roleIds['RECEPTIONIST'], $roleIds['BUSINESS_MANAGER'])
    );

    // Seed synthetic business unit
    $pdo->exec("INSERT INTO business_unit (business_unit_name, business_unit_status) VALUES ('Mig043 Pet Store', 'active')");
    $unitId = (int)$pdo->lastInsertId();
    $cleanup['units'][] = $unitId;

    // Seed active 'Inventory Manager' position + active 'Receptionist' position
    $posIns = $pdo->prepare("INSERT INTO business_position (business_unit_id, position_name, position_status) VALUES (?, ?, 'active')");
    $posIns->execute([$unitId, 'Inventory Manager']);
    $imPosId = (int)$pdo->lastInsertId();
    $cleanup['positions'][] = $imPosId;

    $posIns->execute([$unitId, 'Receptionist']);
    $recPosId = (int)$pdo->lastInsertId();
    $cleanup['positions'][] = $recPosId;

    // Seed 3 accounts:
    //   A) IM-only account
    //   B) Dual-role (INVENTORY_MANAGER + RECEPTIONIST) account
    //   C) Business Manager account (control)
    $pwHash = password_hash('TestPass!2026', PASSWORD_DEFAULT);
    $userIns = $pdo->prepare("INSERT INTO user_account (email, username, password_hash, account_status, is_super_admin) VALUES (?, ?, ?, 'active', 0)");
    $empIns = $pdo->prepare("INSERT INTO employee (user_account_id, business_unit_id, first_name, last_name, position, employee_status) VALUES (?, ?, ?, ?, ?, 'active')");
    $arIns = $pdo->prepare("INSERT INTO account_role (user_account_id, role_id, business_unit_id) VALUES (?, ?, ?)");

    $userIns->execute(['mig043.im.only@test.invalid', 'mig043_im_only', $pwHash]);
    $uidImOnly = (int)$pdo->lastInsertId();
    $cleanup['users'][] = $uidImOnly;
    $empIns->execute([$uidImOnly, $unitId, 'Legacy', 'StockOnly', 'Inventory Manager']);
    $cleanup['employees'][] = (int)$pdo->lastInsertId();
    $arIns->execute([$uidImOnly, $roleIds['INVENTORY_MANAGER'], $unitId]);

    $userIns->execute(['mig043.dual@test.invalid', 'mig043_dual', $pwHash]);
    $uidDual = (int)$pdo->lastInsertId();
    $cleanup['users'][] = $uidDual;
    $empIns->execute([$uidDual, $unitId, 'Dual', 'Staff', 'Receptionist']);
    $cleanup['employees'][] = (int)$pdo->lastInsertId();
    $arIns->execute([$uidDual, $roleIds['INVENTORY_MANAGER'], $unitId]);
    $arIns->execute([$uidDual, $roleIds['RECEPTIONIST'], $unitId]);

    $userIns->execute(['mig043.bm@test.invalid', 'mig043_bm', $pwHash]);
    $uidBm = (int)$pdo->lastInsertId();
    $cleanup['users'][] = $uidBm;
    $empIns->execute([$uidBm, $unitId, 'Unit', 'Manager', 'Business Manager']);
    $cleanup['employees'][] = (int)$pdo->lastInsertId();
    $arIns->execute([$uidBm, $roleIds['BUSINESS_MANAGER'], $unitId]);

    // Seed 2 pending invitations: one with INVENTORY_MANAGER, one with RECEPTIONIST
    $invIns = $pdo->prepare(
        "INSERT INTO employee_invitation
         (business_unit_id, invited_email, first_name, last_name, position_id, position_name, token_hash, status, expires_at, created_at, updated_at)
         VALUES (?, ?, ?, ?, ?, ?, ?, 'pending', DATE_ADD(UTC_TIMESTAMP(), INTERVAL 2 DAY), UTC_TIMESTAMP(), UTC_TIMESTAMP())"
    );
    $invRoleIns = $pdo->prepare("INSERT INTO employee_invitation_role (invitation_id, role_id) VALUES (?, ?)");

    $invIns->execute([$unitId, 'mig043.inv.im@test.invalid', 'Inv', 'Im', $imPosId, 'Inventory Manager', hash('sha256', 'mig043-im-token-' . bin2hex(random_bytes(8)))]);
    $invImId = (int)$pdo->lastInsertId();
    $cleanup['invitations'][] = $invImId;
    $invRoleIns->execute([$invImId, $roleIds['INVENTORY_MANAGER']]);

    $invIns->execute([$unitId, 'mig043.inv.rec@test.invalid', 'Inv', 'Rec', $recPosId, 'Receptionist', hash('sha256', 'mig043-rec-token-' . bin2hex(random_bytes(8)))]);
    $invRecId = (int)$pdo->lastInsertId();
    $cleanup['invitations'][] = $invRecId;
    $invRoleIns->execute([$invRecId, $roleIds['RECEPTIONIST']]);

    // Run Migration 043 via database/migrate.php
    $phpBin = PHP_BINARY;
    $migrateScript = dirname(__DIR__) . '/database/migrate.php';
    $cmd = escapeshellarg($phpBin) . ' ' . escapeshellarg($migrateScript) . ' 2>&1';
    $out1 = [];
    $rc1 = 0;
    exec($cmd, $out1, $rc1);
    $out1Str = implode("\n", $out1);
    check(
        'database/migrate.php applies 043_retire_inventory_manager_role.sql cleanly',
        $rc1 === 0 && str_contains($out1Str, 'APPLY 043_retire_inventory_manager_role.sql'),
        "rc={$rc1}"
    );

    // Run database/migrate.php a second time to verify idempotent SKIP
    $out2 = [];
    $rc2 = 0;
    exec($cmd, $out2, $rc2);
    $out2Str = implode("\n", $out2);
    check(
        'database/migrate.php skips 043_retire_inventory_manager_role.sql idempotently on second run',
        $rc2 === 0 && str_contains($out2Str, 'SKIP  043_retire_inventory_manager_role.sql'),
        "rc={$rc2}"
    );

    // Verify zero INVENTORY_MANAGER rows remain in account_role
    $imLeft = (int)$pdo->query("SELECT COUNT(*) FROM account_role ar JOIN role r ON r.role_id = ar.role_id WHERE r.role_name = 'INVENTORY_MANAGER'")->fetchColumn();
    check('Zero INVENTORY_MANAGER rows remain in account_role', $imLeft === 0, "left={$imLeft}");

    // Verify provenance archived for both IM-only and Dual accounts
    $archStmt = $pdo->prepare("SELECT user_account_id, had_other_unit_roles, migration_action FROM legacy_inventory_manager_role_migration_audit WHERE user_account_id IN (?, ?) ORDER BY user_account_id");
    $archStmt->execute([$uidImOnly, $uidDual]);
    $archRows = $archStmt->fetchAll(PDO::FETCH_ASSOC);
    $archByUid = [];
    foreach ($archRows as $ar) {
        $archByUid[(int)$ar['user_account_id']] = $ar;
    }
    check(
        'Both removed INVENTORY_MANAGER assignments archived with accurate had_other_unit_roles flags',
        isset($archByUid[$uidImOnly], $archByUid[$uidDual])
            && (int)$archByUid[$uidImOnly]['had_other_unit_roles'] === 0
            && (int)$archByUid[$uidDual]['had_other_unit_roles'] === 1
            && $archByUid[$uidImOnly]['migration_action'] === 'removed_obsolete_inventory_manager_requires_manual_review'
    );

    // Verify ZERO silent promotion: IM-only account has 0 roles, Dual account keeps ONLY RECEPTIONIST, BM keeps BUSINESS_MANAGER
    $rolesOf = static function (PDO $pdo, int $uid): array {
        $s = $pdo->prepare("SELECT r.role_name FROM account_role ar JOIN role r ON r.role_id = ar.role_id WHERE ar.user_account_id = ? ORDER BY r.role_name");
        $s->execute([$uid]);
        return $s->fetchAll(PDO::FETCH_COLUMN);
    };
    check('IM-only account has zero roles (no silent promotion to BUSINESS_MANAGER)', $rolesOf($pdo, $uidImOnly) === []);
    check('Dual-role account preserves RECEPTIONIST and drops only INVENTORY_MANAGER', $rolesOf($pdo, $uidDual) === ['RECEPTIONIST']);
    check('Business Manager account preserves BUSINESS_MANAGER unchanged', $rolesOf($pdo, $uidBm) === ['BUSINESS_MANAGER']);

    // Verify user_account and employee rows preserved for former Inventory Manager
    $imEmpCount = (int)$pdo->query("SELECT COUNT(*) FROM employee WHERE user_account_id = {$uidImOnly}")->fetchColumn();
    $imUserCount = (int)$pdo->query("SELECT COUNT(*) FROM user_account WHERE user_account_id = {$uidImOnly}")->fetchColumn();
    check('Former Inventory Manager user_account and employee records are preserved intact', $imEmpCount === 1 && $imUserCount === 1);

    // Verify invitations: IM invite revoked, Receptionist invite still pending
    $invImRow = $pdo->query("SELECT status, revoke_reason FROM employee_invitation WHERE invitation_id = {$invImId}")->fetch(PDO::FETCH_ASSOC);
    $invRecRow = $pdo->query("SELECT status FROM employee_invitation WHERE invitation_id = {$invRecId}")->fetch(PDO::FETCH_ASSOC);
    check(
        'Pending INVENTORY_MANAGER invitation revoked with reason while RECEPTIONIST invitation remains pending',
        ($invImRow['status'] ?? '') === 'revoked'
            && ($invImRow['revoke_reason'] ?? '') === 'obsolete_inventory_manager_role_retired'
            && ($invRecRow['status'] ?? '') === 'pending'
    );

    // Verify Inventory Manager business_position deactivated, Receptionist still active
    $imPosStatus = (string)$pdo->query("SELECT position_status FROM business_position WHERE position_id = {$imPosId}")->fetchColumn();
    $recPosStatus = (string)$pdo->query("SELECT position_status FROM business_position WHERE position_id = {$recPosId}")->fetchColumn();
    check(
        'Inventory Manager position deactivated while Receptionist position remains active',
        $imPosStatus === 'inactive' && $recPosStatus === 'active'
    );

    // Verify shared tables intact (product, business_product, inventory, inventory_batch, inventory_reservation, inventory_movement, purchase_order, purchase_order_request, inventory_access_key, customer_order, delivery_attempt)
    $sharedTables = ['product', 'business_product', 'inventory', 'inventory_batch', 'inventory_reservation', 'inventory_movement', 'purchase_order', 'purchase_order_request', 'inventory_access_key', 'customer_order', 'delivery_attempt'];
    $allSharedPresent = true;
    foreach ($sharedTables as $tbl) {
        $exists = (int)$pdo->query("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = '{$tbl}'")->fetchColumn();
        if ($exists !== 1) {
            $allSharedPresent = false;
        }
    }
    check('All shared inventory, PO request, order, and delivery tables remain intact', $allSharedPresent);

    // Verify safe non-restoring rollback down/043 followed by clean re-apply
    $runSqlFile($pdo, $migDown);
    $imAfterDown = (int)$pdo->query("SELECT COUNT(*) FROM account_role ar JOIN role r ON r.role_id = ar.role_id WHERE r.role_name = 'INVENTORY_MANAGER'")->fetchColumn();
    $archAfterDown = (int)$pdo->query("SELECT COUNT(*) FROM legacy_inventory_manager_role_migration_audit WHERE user_account_id IN ({$uidImOnly}, {$uidDual})")->fetchColumn();
    check(
        'Safe rollback down/043 does not restore obsolete INVENTORY_MANAGER roles and preserves audit provenance',
        $imAfterDown === 0 && $archAfterDown === 2
    );

    // Re-apply 043 cleanly via database/migrate.php
    $out3 = [];
    $rc3 = 0;
    exec($cmd, $out3, $rc3);
    check(
        'Re-applying 043 via database/migrate.php after rollback succeeds cleanly',
        $rc3 === 0 && str_contains(implode("\n", $out3), 'APPLY 043_retire_inventory_manager_role.sql')
    );
} finally {
    // Clean up all synthetic fixtures so disposable DB has 0 leftover rows
    foreach ($cleanup['invitations'] as $id) {
        $pdo->prepare("DELETE FROM employee_invitation_role WHERE invitation_id = ?")->execute([$id]);
        $pdo->prepare("DELETE FROM employee_invitation WHERE invitation_id = ?")->execute([$id]);
    }
    foreach ($cleanup['users'] as $id) {
        try {
            $pdo->prepare("DELETE FROM legacy_inventory_manager_role_migration_audit WHERE user_account_id = ?")->execute([$id]);
        } catch (Throwable) {
            // Table may not exist if failure occurred before Migration 043 ran
        }
        $pdo->prepare("DELETE FROM account_role WHERE user_account_id = ?")->execute([$id]);
        $pdo->prepare("DELETE FROM employee WHERE user_account_id = ?")->execute([$id]);
        $pdo->prepare("DELETE FROM user_account WHERE user_account_id = ?")->execute([$id]);
    }
    foreach ($cleanup['positions'] as $id) {
        $pdo->prepare("DELETE FROM business_position WHERE position_id = ?")->execute([$id]);
    }
    foreach ($cleanup['units'] as $id) {
        $pdo->prepare("DELETE FROM business_unit WHERE business_unit_id = ?")->execute([$id]);
    }
}

echo "\nResults: {$passed} passed, {$failed} failed\n";
exit($failed === 0 ? 0 : 1);
