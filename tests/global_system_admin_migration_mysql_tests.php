<?php
declare(strict_types=1);

/**
 * PawCariño — Migration 042 & Global System Administrator MySQL 8.4 Integration Suite
 *
 * Targets ONLY an explicitly allowlisted disposable test database (`vetgrpet_test_phase2_mysql`
 * or `vetgrpet_test_regression`). Never touches `vetgrpet_db` or `vetgrpet_test`.
 *
 * Verifies:
 *  - Safe archival of legacy SUPER_ADMINISTRATOR and SYSTEM_ADMINISTRATOR account_role rows
 *  - ZERO silent promotion of legacy unit-scoped SYSTEM_ADMINISTRATOR holders to is_super_admin = 1
 *  - Complete preservation of legitimate employee roles (including on hybrid global admins & multi-unit BMs)
 *  - Safe revocation of pending invitations containing retired admin roles while keeping legitimate invitations pending
 *  - Deactivation of obsolete unit-level 'System Administrator' business_position rows
 *  - Live MySQL 8.4 attendance & invitation authorization for global System Admin (no employee row),
 *    former unit-scoped SYSTEM_ADMINISTRATOR (403), and multi-unit Business Manager
 *  - Safe non-restoring rollback (down/042) followed by idempotent re-apply via database/migrate.php
 */

require_once dirname(__DIR__) . '/app/bootstrap.php';
restore_exception_handler();

use App\Core\Database;
use App\Services\EmployeeAttendanceService;
use App\Services\EmployeeInvitationService;
use App\Services\ExistingCustomerEmployeeAssignmentService;
use App\Services\InterfaceSwitcherService;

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

$migUp = dirname(__DIR__) . '/database/migrations/042_consolidate_global_system_administrator.sql';
$migDown = dirname(__DIR__) . '/database/migrations/down/042_consolidate_global_system_administrator.down.sql';

$cleanup = ['units' => [], 'users' => [], 'employees' => [], 'roles' => [], 'invitations' => [], 'positions' => []];

try {
    // Ensure clean pre-042 state in schema_migrations for this test run
    $pdo->exec("DELETE FROM schema_migrations WHERE filename = '042_consolidate_global_system_administrator.sql'");

    // Seed synthetic business units
    $pdo->exec("INSERT INTO business_unit (business_unit_name, business_unit_status) VALUES ('Mig042 Unit A', 'active')");
    $unitA = (int)$pdo->lastInsertId();
    $cleanup['units'][] = $unitA;

    $pdo->exec("INSERT INTO business_unit (business_unit_name, business_unit_status) VALUES ('Mig042 Unit B', 'active')");
    $unitB = (int)$pdo->lastInsertId();
    $cleanup['units'][] = $unitB;

    $pdo->exec("INSERT INTO business_unit (business_unit_name, business_unit_status) VALUES ('Mig042 Unit C', 'active')");
    $unitC = (int)$pdo->lastInsertId();
    $cleanup['units'][] = $unitC;

    $pdo->prepare("INSERT INTO business_settings (business_unit_id, business_name, business_email, contact_number, timezone) VALUES (?, 'Mig042 A', 'm042a@test.invalid', '09170004201', 'Asia/Manila')")->execute([$unitA]);
    $pdo->prepare("INSERT INTO business_settings (business_unit_id, business_name, business_email, contact_number, timezone) VALUES (?, 'Mig042 B', 'm042b@test.invalid', '09170004202', 'Asia/Manila')")->execute([$unitB]);
    $pdo->prepare("INSERT INTO business_settings (business_unit_id, business_name, business_email, contact_number, timezone) VALUES (?, 'Mig042 C', 'm042c@test.invalid', '09170004203', 'Asia/Manila')")->execute([$unitC]);

    $ohIns = $pdo->prepare("INSERT INTO operating_hours (business_unit_id, day_of_week, day_name, is_open, open_time, close_time) VALUES (?, ?, ?, ?, ?, ?)");
    foreach ([$unitA, $unitB, $unitC] as $bu) {
        foreach ([1 => 'Monday', 2 => 'Tuesday', 3 => 'Wednesday', 4 => 'Thursday', 5 => 'Friday', 6 => 'Saturday', 7 => 'Sunday'] as $dow => $dName) {
            $ohIns->execute([$bu, $dow, $dName, $dow === 7 ? 0 : 1, $dow === 7 ? null : '08:00:00', $dow === 7 ? null : '18:00:00']);
        }
    }

    // Ensure required roles exist
    $ensureRole = static function (string $name) use ($pdo, &$cleanup): int {
        $stmt = $pdo->prepare("SELECT role_id FROM role WHERE role_name = ? LIMIT 1");
        $stmt->execute([$name]);
        $rid = (int)$stmt->fetchColumn();
        if ($rid > 0) {
            return $rid;
        }
        $pdo->prepare("INSERT INTO role (role_name, description) VALUES (?, 'Test seeded')")->execute([$name]);
        $rid = (int)$pdo->lastInsertId();
        $cleanup['roles'][] = $rid;
        return $rid;
    };

    $superRoleId = $ensureRole('SUPER_ADMINISTRATOR');
    $sysRoleId = $ensureRole('SYSTEM_ADMINISTRATOR');
    $bmRoleId = $ensureRole('BUSINESS_MANAGER');
    $recRoleId = $ensureRole('RECEPTIONIST');

    // Positions
    $pdo->prepare("INSERT INTO business_position (business_unit_id, position_name, position_status) VALUES (?, 'System Administrator', 'active')")->execute([$unitA]);
    $posSysId = (int)$pdo->lastInsertId();
    $cleanup['positions'][] = $posSysId;

    $pdo->prepare("INSERT INTO business_position (business_unit_id, position_name, position_status) VALUES (?, 'Receptionist', 'active')")->execute([$unitA]);
    $posRecId = (int)$pdo->lastInsertId();
    $cleanup['positions'][] = $posRecId;

    $makeUser = static function (string $email, int $isSuper = 0) use ($pdo, &$cleanup): int {
        $pdo->prepare("INSERT INTO user_account (email, password_hash, account_status, is_super_admin, email_verified_at) VALUES (?, 'hash', 'active', ?, UTC_TIMESTAMP())")->execute([$email, $isSuper]);
        $uid = (int)$pdo->lastInsertId();
        $cleanup['users'][] = $uid;
        return $uid;
    };
    $makeEmp = static function (int $uid, int $buId, string $first, string $last, string $pos) use ($pdo, &$cleanup): int {
        $pdo->prepare("INSERT INTO employee (user_account_id, business_unit_id, first_name, last_name, position, employee_status) VALUES (?, ?, ?, ?, ?, 'active')")->execute([$uid, $buId, $first, $last, $pos]);
        $eid = (int)$pdo->lastInsertId();
        $cleanup['employees'][] = $eid;
        return $eid;
    };
    $addRole = static function (int $uid, int $rid, int $buId) use ($pdo): void {
        $pdo->prepare("INSERT IGNORE INTO account_role (user_account_id, role_id, business_unit_id) VALUES (?, ?, ?)")->execute([$uid, $rid, $buId]);
    };

    // Account A: Global System Admin (is_super_admin=1) + legacy SUPER_ADMINISTRATOR + legitimate BUSINESS_MANAGER@unitA + position 'Super Administrator'
    $uidA = $makeUser('m042_hybrid_global@test.invalid', 1);
    $empA = $makeEmp($uidA, $unitA, 'Hybrid', 'Global', 'Super Administrator');
    $addRole($uidA, $superRoleId, $unitA);
    $addRole($uidA, $bmRoleId, $unitA);

    // Account B: Legacy unit-scoped SYSTEM_ADMINISTRATOR ONLY (is_super_admin=0)
    $uidB = $makeUser('m042_legacy_sysonly@test.invalid', 0);
    $empB = $makeEmp($uidB, $unitA, 'Legacy', 'SysOnly', 'System Administrator');
    $addRole($uidB, $sysRoleId, $unitA);

    // Account C: Legacy SYSTEM_ADMINISTRATOR@unitB + legitimate RECEPTIONIST@unitB (is_super_admin=0)
    $uidC = $makeUser('m042_dual_legacy@test.invalid', 0);
    $empC = $makeEmp($uidC, $unitB, 'Dual', 'Legacy', 'Receptionist');
    $addRole($uidC, $sysRoleId, $unitB);
    $addRole($uidC, $recRoleId, $unitB);

    // Account D: Multi-unit Business Manager (Unit A + Unit B)
    $uidD = $makeUser('m042_multi_bm@test.invalid', 0);
    $empD = $makeEmp($uidD, $unitA, 'Multi', 'Manager', 'Business Manager');
    $addRole($uidD, $bmRoleId, $unitA);
    $addRole($uidD, $bmRoleId, $unitB);

    // Account E: Global System Admin WITHOUT employee record and WITHOUT account_role rows
    $uidE = $makeUser('m042_pure_global@test.invalid', 1);

    // Account F: Regular employee in Unit C (for attendance cross-unit test)
    $uidF = $makeUser('m042_emp_c@test.invalid', 0);
    $empF = $makeEmp($uidF, $unitC, 'UnitC', 'Staff', 'Staff');

    // Pending invitations: one with SYSTEM_ADMINISTRATOR (must be revoked), one with RECEPTIONIST (must remain pending)
    $tokSys = hash('sha256', 'mig042-sys-inv-' . bin2hex(random_bytes(8)));
    $tokRec = hash('sha256', 'mig042-rec-inv-' . bin2hex(random_bytes(8)));
    $pdo->prepare(
        "INSERT INTO employee_invitation (business_unit_id, invited_email, first_name, last_name, position_id, position_name, token_hash, status, expires_at, created_by_user_id, created_at, updated_at)
         VALUES (?, 'm042_inv_sys@test.invalid', 'Inv', 'Sys', ?, 'System Administrator', ?, 'pending', '2030-01-01 00:00:00', ?, UTC_TIMESTAMP(), UTC_TIMESTAMP())"
    )->execute([$unitA, $posSysId, $tokSys, $uidA]);
    $invSysId = (int)$pdo->lastInsertId();
    $cleanup['invitations'][] = $invSysId;
    $pdo->prepare("INSERT INTO employee_invitation_role (invitation_id, role_id) VALUES (?, ?)")->execute([$invSysId, $sysRoleId]);

    $pdo->prepare(
        "INSERT INTO employee_invitation (business_unit_id, invited_email, first_name, last_name, position_id, position_name, token_hash, status, expires_at, created_by_user_id, created_at, updated_at)
         VALUES (?, 'm042_inv_rec@test.invalid', 'Inv', 'Rec', ?, 'Receptionist', ?, 'pending', '2030-01-01 00:00:00', ?, UTC_TIMESTAMP(), UTC_TIMESTAMP())"
    )->execute([$unitA, $posRecId, $tokRec, $uidA]);
    $invRecId = (int)$pdo->lastInsertId();
    $cleanup['invitations'][] = $invRecId;
    $pdo->prepare("INSERT INTO employee_invitation_role (invitation_id, role_id) VALUES (?, ?)")->execute([$invRecId, $recRoleId]);

    // Execute Migration 042 via official database/migrate.php runner
    $migOut1 = shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(dirname(__DIR__) . '/database/migrate.php') . ' 2>&1');
    $migOut2 = shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(dirname(__DIR__) . '/database/migrate.php') . ' 2>&1');
    check(
        'Migration 042 applies cleanly via migrate.php and is idempotent on second run',
        str_contains((string)$migOut1, 'APPLY 042_consolidate_global_system_administrator.sql')
            && str_contains((string)$migOut2, 'SKIP  042_consolidate_global_system_administrator.sql'),
        trim((string)$migOut1) . ' || ' . trim((string)$migOut2)
    );

    // Check 2: Zero silent promotions
    $flagB = (int)$pdo->query("SELECT is_super_admin FROM user_account WHERE user_account_id = {$uidB}")->fetchColumn();
    $flagC = (int)$pdo->query("SELECT is_super_admin FROM user_account WHERE user_account_id = {$uidC}")->fetchColumn();
    $flagA = (int)$pdo->query("SELECT is_super_admin FROM user_account WHERE user_account_id = {$uidA}")->fetchColumn();
    $flagE = (int)$pdo->query("SELECT is_super_admin FROM user_account WHERE user_account_id = {$uidE}")->fetchColumn();
    check(
        'Zero silent promotions: legacy unit SYSTEM_ADMINISTRATOR holders B & C remain is_super_admin = 0; global admins A & E remain 1',
        $flagB === 0 && $flagC === 0 && $flagA === 1 && $flagE === 1
    );

    // Check 3: Provenance archived accurately
    $archRows = $pdo->query(
        "SELECT user_account_id, was_global_system_admin, legacy_role_name, had_other_unit_roles, migration_action
         FROM legacy_admin_role_migration_audit
         WHERE user_account_id IN ({$uidA}, {$uidB}, {$uidC})
         ORDER BY user_account_id"
    )->fetchAll(PDO::FETCH_ASSOC);
    $archByUid = [];
    foreach ($archRows as $ar) {
        $archByUid[(int)$ar['user_account_id']] = $ar;
    }
    check(
        'Archive table records provenance for A (redundant on global), B (unit-only manual review), and C (dual-role manual review)',
        isset($archByUid[$uidA], $archByUid[$uidB], $archByUid[$uidC])
            && $archByUid[$uidA]['migration_action'] === 'removed_redundant_on_global_admin'
            && (int)$archByUid[$uidA]['had_other_unit_roles'] === 1
            && $archByUid[$uidB]['migration_action'] === 'removed_unit_scoped_requires_manual_review'
            && (int)$archByUid[$uidB]['had_other_unit_roles'] === 0
            && $archByUid[$uidC]['migration_action'] === 'removed_unit_scoped_requires_manual_review'
            && (int)$archByUid[$uidC]['had_other_unit_roles'] === 1
    );

    // Check 4: Obsolete admin roles removed while legitimate roles are 100% preserved
    $remainingObs = (int)$pdo->query(
        "SELECT COUNT(*) FROM account_role ar JOIN role r ON r.role_id = ar.role_id
         WHERE r.role_name IN ('SUPER_ADMINISTRATOR', 'SYSTEM_ADMINISTRATOR')"
    )->fetchColumn();
    $rolesA = $pdo->query("SELECT r.role_name FROM account_role ar JOIN role r ON r.role_id = ar.role_id WHERE ar.user_account_id = {$uidA}")->fetchAll(PDO::FETCH_COLUMN);
    $rolesB = $pdo->query("SELECT r.role_name FROM account_role ar JOIN role r ON r.role_id = ar.role_id WHERE ar.user_account_id = {$uidB}")->fetchAll(PDO::FETCH_COLUMN);
    $rolesC = $pdo->query("SELECT r.role_name FROM account_role ar JOIN role r ON r.role_id = ar.role_id WHERE ar.user_account_id = {$uidC}")->fetchAll(PDO::FETCH_COLUMN);
    $rolesDCount = (int)$pdo->query("SELECT COUNT(*) FROM account_role WHERE user_account_id = {$uidD}")->fetchColumn();
    check(
        'Obsolete admin roles removed from account_role; legitimate BM/Receptionist roles on A, C, and multi-unit BM D preserved intact',
        $remainingObs === 0
            && $rolesA === ['BUSINESS_MANAGER']
            && $rolesB === []
            && $rolesC === ['RECEPTIONIST']
            && $rolesDCount === 2
    );

    // Check 5: Pending invitation handling + business_position deactivation + global admin position rename + role rows retained
    $invSysRow = $pdo->query("SELECT status, revoke_reason FROM employee_invitation WHERE invitation_id = {$invSysId}")->fetch(PDO::FETCH_ASSOC);
    $invRecRow = $pdo->query("SELECT status FROM employee_invitation WHERE invitation_id = {$invRecId}")->fetch(PDO::FETCH_ASSOC);
    $posSysStatus = (string)$pdo->query("SELECT position_status FROM business_position WHERE position_id = {$posSysId}")->fetchColumn();
    $empAPos = (string)$pdo->query("SELECT position FROM employee WHERE employee_id = {$empA}")->fetchColumn();
    $roleRowsKept = (int)$pdo->query("SELECT COUNT(*) FROM role WHERE role_name IN ('SUPER_ADMINISTRATOR', 'SYSTEM_ADMINISTRATOR')")->fetchColumn();
    check(
        'Pending admin invite revoked, legitimate invite kept pending, System Admin position deactivated, global admin position renamed, role rows preserved',
        ($invSysRow['status'] ?? '') === 'revoked'
            && ($invSysRow['revoke_reason'] ?? '') === 'obsolete_unit_admin_role_retired'
            && ($invRecRow['status'] ?? '') === 'pending'
            && $posSysStatus === 'inactive'
            && $empAPos === 'System Administrator'
            && $roleRowsKept === 2
    );

    // Check 6: Live MySQL 8.4 runtime authorization verification (attendance + invitations + assignment + switcher)
    $attSvc = new EmployeeAttendanceService($pdo);
    $mon09 = new DateTimeImmutable('2026-06-15 01:00:00', new DateTimeZone('UTC')); // Mon 09:00 Manila

    $reqC = $attSvc->submitCheckInRequest($empF, $uidF, $unitC, 'Unit C arrival', $mon09);
    // Former unit-scoped SYSTEM_ADMINISTRATOR (B) denied on attendance & invitations & customer lookup
    $bAttDenied = false;
    try {
        $attSvc->approveRequest($reqC['request_id'], $unitC, $uidB, null, $mon09);
    } catch (RuntimeException $e) {
        $bAttDenied = $e->getCode() === EmployeeAttendanceService::ERR_FORBIDDEN;
    }
    $invSvc = new EmployeeInvitationService($pdo, fn() => ['submitted' => true, 'driver' => 'null', 'error' => null, 'status_code' => 200]);
    $assignSvc = new ExistingCustomerEmployeeAssignmentService($pdo);
    $bInvDenied = ($invSvc->createInvitationForUnit($uidB, $unitA, ['full_name' => 'No Auth', 'email' => 'noauth@test.invalid', 'business_unit_id' => $unitA, 'position' => 'Receptionist', 'roles' => ['RECEPTIONIST']])['status'] ?? 0) === 403;
    $bLookupDenied = ($assignSvc->searchEligibleCustomers($uidB, $unitA, 'test')['status'] ?? 0) === 403;

    // Pure Global System Admin E (NO employee row, NO account_role) approves Unit C request, rejected on BM self-confirm!
    $eApproved = $attSvc->approveRequest($reqC['request_id'], $unitC, $uidE, 'Approved by Global System Admin', $mon09);
    $reqCRow = $pdo->query("SELECT decided_by_user_id, decided_by_employee_id FROM employee_attendance_request WHERE request_id = " . (int)$reqC['request_id'])->fetch(PDO::FETCH_ASSOC);
    $eSelfConfirmBlocked = false;
    try {
        $attSvc->confirmManagerOwnAttendance($unitC, $uidE, $mon09);
    } catch (RuntimeException $e) {
        $eSelfConfirmBlocked = $e->getCode() === EmployeeAttendanceService::ERR_FORBIDDEN;
    }

    // Multi-unit BM D self-confirms in Unit A and is blocked in Unit C
    $dSelfOk = $attSvc->confirmManagerOwnAttendance($unitA, $uidD, $mon09);
    $dUnitCBlocked = false;
    try {
        $attSvc->confirmManagerOwnAttendance($unitC, $uidD, $mon09);
    } catch (RuntimeException $e) {
        $dUnitCBlocked = $e->getCode() === EmployeeAttendanceService::ERR_FORBIDDEN;
    }

    check(
        'Live MySQL 8.4 runtime: Pure global System Admin E approves Unit C without employee row (blocked on BM self-confirm); legacy B gets 403; multi-unit BM D scoped to assigned units',
        $bAttDenied && $bInvDenied && $bLookupDenied
            && $eApproved['attendance_status'] === 'free'
            && (int)($reqCRow['decided_by_user_id'] ?? 0) === $uidE
            && is_array($reqCRow) && array_key_exists('decided_by_employee_id', $reqCRow) && $reqCRow['decided_by_employee_id'] === null
            && $eSelfConfirmBlocked
            && $dSelfOk['attendance_status'] === 'free'
            && $dUnitCBlocked
            && InterfaceSwitcherService::isGlobalSystemAdminAccount($pdo, $uidE) === true
            && InterfaceSwitcherService::isGlobalSystemAdminAccount($pdo, $uidB) === false
    );

    // Check 7: Rollback safety — down/042 must NOT silently restore removed account_role grants
    $runSqlFile($pdo, $migDown);
    $restoredAfterDown = (int)$pdo->query(
        "SELECT COUNT(*) FROM account_role ar JOIN role r ON r.role_id = ar.role_id
         WHERE r.role_name IN ('SUPER_ADMINISTRATOR', 'SYSTEM_ADMINISTRATOR')"
    )->fetchColumn();
    $archiveKeptAfterDown = (int)$pdo->query(
        "SELECT COUNT(*) FROM legacy_admin_role_migration_audit WHERE user_account_id IN ({$uidA}, {$uidB}, {$uidC})"
    )->fetchColumn();
    $reapplyOut = shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(dirname(__DIR__) . '/database/migrate.php') . ' 2>&1');
    check(
        'Rollback down/042 never silently restores obsolete admin account_role grants, preserves audit provenance, and allows clean re-apply',
        $restoredAfterDown === 0
            && $archiveKeptAfterDown === 3
            && str_contains((string)$reapplyOut, 'APPLY 042_consolidate_global_system_administrator.sql')
    );
} finally {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    if ($cleanup['invitations']) {
        $iList = implode(',', $cleanup['invitations']);
        $pdo->exec("DELETE FROM employee_invitation_role WHERE invitation_id IN ({$iList})");
        $pdo->exec("DELETE FROM employee_invitation WHERE invitation_id IN ({$iList})");
    }
    if ($cleanup['units']) {
        $uList = implode(',', $cleanup['units']);
        $pdo->exec("DELETE FROM employee_attendance WHERE business_unit_id IN ({$uList})");
        $pdo->exec("DELETE FROM employee_attendance_request WHERE business_unit_id IN ({$uList})");
        $pdo->exec("DELETE FROM audit_log WHERE business_unit_id IN ({$uList})");
        $pdo->exec("DELETE FROM operating_hours WHERE business_unit_id IN ({$uList})");
        $pdo->exec("DELETE FROM business_settings WHERE business_unit_id IN ({$uList})");
    }
    if ($cleanup['positions']) {
        $pdo->exec('DELETE FROM business_position WHERE position_id IN (' . implode(',', $cleanup['positions']) . ')');
    }
    if ($cleanup['users']) {
        $usrList = implode(',', $cleanup['users']);
        try {
            $pdo->exec("DELETE FROM legacy_admin_role_migration_audit WHERE user_account_id IN ({$usrList})");
        } catch (Throwable $ignore) {
        }
        $pdo->exec("DELETE FROM account_role WHERE user_account_id IN ({$usrList})");
    }
    if ($cleanup['employees']) {
        $pdo->exec('DELETE FROM employee WHERE employee_id IN (' . implode(',', $cleanup['employees']) . ')');
    }
    if ($cleanup['users']) {
        $pdo->exec('DELETE FROM user_account WHERE user_account_id IN (' . implode(',', $cleanup['users']) . ')');
    }
    if ($cleanup['units']) {
        $pdo->exec('DELETE FROM business_unit WHERE business_unit_id IN (' . implode(',', $cleanup['units']) . ')');
    }
    if ($cleanup['roles']) {
        $pdo->exec('DELETE FROM role WHERE role_id IN (' . implode(',', $cleanup['roles']) . ')');
    }
}

echo "\nResults: {$passed} passed, {$failed} failed\n";
exit($failed > 0 ? 1 : 0);
