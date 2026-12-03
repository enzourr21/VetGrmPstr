<?php
declare(strict_types=1);

/**
 * PawCariño — Grooming Services Stage 1 Database & Migration Foundation Test Suite
 *
 * Targets only an explicitly allowlisted disposable test database (never vetgrpet_db).
 * Verifies:
 *  - migrate.php splitter compatibility & idempotent re-execution
 *  - One position, one RBAC role (Bather/Stylist/Master Stylist -> SALON_WORKER only,
 *    including Owen Bennett & pending invitations; genuine Receptionists preserved)
 *  - Original role restoration without unused original_account_role_id column
 *  - Ownership-safe rollback (never drops pre-existing role/permission/role_permission/grant/index)
 *  - DB-enforced performed_service_progress_log service-to-appointment & unit FK chain
 *  - Append-only structure (no updated_at, no triggers, corrections insert new rows)
 *  - Historical performer_employee_id preservation, in_progress ENUM, participation uniqueness,
 *    cross-unit rejection, and fail-closed rollback guards
 *
 * Usage: tools\php83\php.exe tests\grooming_stage1_migration_tests.php
 */

require_once dirname(__DIR__) . '/app/bootstrap.php';
restore_exception_handler();
restore_error_handler();

use App\Core\Database;

$pdo = Database::pdo();
$dbName = (string)$pdo->query('SELECT DATABASE()')->fetchColumn();
$allowedTestDatabases = ['vetgrpet_test', 'vetgrpet_test_phase2_mysql', 'vetgrpet_test_regression'];
if ($dbName === '' || !in_array($dbName, $allowedTestDatabases, true)) {
    fwrite(STDERR, "Refusing to run against non-allowlisted database: {$dbName}\n");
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

$splitMigrationSql = static function (string $sql): array {
    $cleaned = preg_replace('/^\s*--.*$/m', '', $sql) ?? '';
    return array_values(array_filter(
        array_map('trim', explode(";\n", str_replace("\r\n", "\n", $cleaned) . "\n")),
        static fn(string $s): bool => $s !== ''
    ));
};

$execSqlFile = static function (PDO $pdo, string $path) use ($splitMigrationSql): int {
    $raw = file_get_contents($path);
    if ($raw === false) {
        throw new RuntimeException("Unable to read SQL file: {$path}");
    }
    $stmts = $splitMigrationSql($raw);
    foreach ($stmts as $stmt) {
        $pdo->exec($stmt);
    }
    return count($stmts);
};

$expectSqlError = static function (callable $fn): ?string {
    try {
        $fn();
        return null;
    } catch (PDOException $e) {
        return $e->getMessage();
    }
};

$upFile = dirname(__DIR__) . '/database/migrations/036_grooming_salon_worker_and_progress_foundation.sql';
$downFile = dirname(__DIR__) . '/database/migrations/down/036_grooming_salon_worker_and_progress_foundation.down.sql';
$migName = '036_grooming_salon_worker_and_progress_foundation.sql';

// ============================================================================
// Part A: Static migration structure & migrate.php statement-splitter checks
// ============================================================================
$upRaw = file_get_contents($upFile) ?: '';
$downRaw = file_get_contents($downFile) ?: '';
$upStmts = $splitMigrationSql($upRaw);
$downStmts = $splitMigrationSql($downRaw);

$upSafeAborts = true;
foreach ($upStmts as $s) {
    if (preg_match('/^\s*(CREATE|DROP)\s+PROCEDURE\b/i', $s) === 1 || preg_match('/\bSELECT\s+1\s+FROM\s+err_/i', $s) === 1) {
        $upSafeAborts = false;
    }
}
$downSafeAborts = true;
foreach ($downStmts as $s) {
    if (preg_match('/^\s*(CREATE|DROP)\s+PROCEDURE\b/i', $s) === 1 || preg_match('/\bSELECT\s+1\s+FROM\s+err_/i', $s) === 1) {
        $downSafeAborts = false;
    }
}

check(
    'Migration 036 up/down parse cleanly with migrate.php splitter, zero PROCEDURE DDL, and zero err_* sentinel lookups',
    count($upStmts) >= 20 && count($downStmts) >= 20 && $upSafeAborts && $downSafeAborts
);

// Ensure clean pre-036 state before fixture seeding
$hasAgpPre = (int)$pdo->query("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'appointment_grooming_participant'")->fetchColumn();
if ($hasAgpPre > 0) {
    $agpCnt = (int)$pdo->query("SELECT COUNT(*) FROM appointment_grooming_participant")->fetchColumn();
    $psplCnt = (int)$pdo->query("SELECT COUNT(*) FROM performed_service_progress_log")->fetchColumn();
    if ($agpCnt > 0 || $psplCnt > 0) {
        fwrite(STDERR, "Aborting test: {$dbName} already contains live data in Stage 1 tables.\n");
        exit(1);
    }
    $execSqlFile($pdo, $downFile);
    $pdo->prepare("DELETE FROM schema_migrations WHERE filename = ?")->execute([$migName]);
}

$sfx = bin2hex(random_bytes(4));
$pwHash = password_hash('Stage1Test123!', PASSWORD_BCRYPT);
$cleanup = [
    'progress_logs' => [],
    'participants' => [],
    'performed_services' => [],
    'requested_services' => [],
    'appointment_pets' => [],
    'appointments' => [],
    'pets' => [],
    'customers' => [],
    'invitations' => [],
    'employees' => [],
    'users' => [],
    'preexisting_cleanup' => false,
];

$roleIds = [];
foreach ($pdo->query("SELECT role_name, role_id FROM role")->fetchAll(PDO::FETCH_ASSOC) as $rr) {
    $roleIds[(string)$rr['role_name']] = (int)$rr['role_id'];
}
$confirmedStatusId = (int)$pdo->query("SELECT appointment_status_id FROM appointment_status WHERE status_name = 'Confirmed' LIMIT 1")->fetchColumn();
$groomBranchId = (int)$pdo->query("SELECT branch_id FROM branch WHERE business_unit_id = 3 LIMIT 1")->fetchColumn();
$vetBranchId = (int)$pdo->query("SELECT branch_id FROM branch WHERE business_unit_id = 2 LIMIT 1")->fetchColumn();
$groomSvcId = (int)$pdo->query("SELECT service_id FROM service WHERE service_category = 'grooming' LIMIT 1")->fetchColumn();
$vetSvcId = (int)$pdo->query("SELECT service_id FROM service WHERE service_category = 'medical' LIMIT 1")->fetchColumn();

$createEmp = static function (string $email, int $unitId, string $position, array $roles, ?string $createdAt = null, string $empStatus = 'active') use ($pdo, $pwHash, $roleIds, &$cleanup): array {
    $pdo->prepare("INSERT INTO user_account (email, password_hash, account_status, is_super_admin) VALUES (?, ?, 'active', 0)")
        ->execute([$email, $pwHash]);
    $uid = (int)$pdo->lastInsertId();
    $cleanup['users'][] = $uid;

    $pdo->prepare("INSERT INTO employee (user_account_id, business_unit_id, first_name, last_name, position, employee_status) VALUES (?, ?, 'Stage1', 'Tester', ?, ?)")
        ->execute([$uid, $unitId, $position, $empStatus]);
    $eid = (int)$pdo->lastInsertId();
    $cleanup['employees'][] = $eid;

    $insAr = $createdAt !== null
        ? $pdo->prepare("INSERT INTO account_role (user_account_id, role_id, business_unit_id, created_at) VALUES (?, ?, ?, ?)")
        : $pdo->prepare("INSERT INTO account_role (user_account_id, role_id, business_unit_id) VALUES (?, ?, ?)");
    foreach ($roles as $rName) {
        if ($createdAt !== null) {
            $insAr->execute([$uid, $roleIds[$rName], $unitId, $createdAt]);
        } else {
            $insAr->execute([$uid, $roleIds[$rName], $unitId]);
        }
    }
    return [$uid, $eid];
};

$createInv = static function (string $email, int $unitId, string $posName, string $status, ?int $uid, ?int $eid, array $roles) use ($pdo, $roleIds, &$cleanup): int {
    $tokenHash = hash('sha256', $email . '-' . bin2hex(random_bytes(8)));
    $now = gmdate('Y-m-d H:i:s');
    $exp = gmdate('Y-m-d H:i:s', time() + 172800);
    $acc = $status === 'accepted' ? $now : null;
    $rev = $status === 'revoked' ? $now : null;
    $pdo->prepare(
        "INSERT INTO employee_invitation (
            user_account_id, employee_id, business_unit_id, invited_email,
            first_name, last_name, position_name, token_hash, status,
            expires_at, accepted_at, revoked_at, revoke_reason,
            email_submission_status, created_at, updated_at
        ) VALUES (?, ?, ?, ?, 'Inv', 'Tester', ?, ?, ?, ?, ?, ?, ?, 'pending', ?, ?)"
    )->execute([
        $uid,
        $eid,
        $unitId,
        $email,
        $posName,
        $tokenHash,
        $status,
        $exp,
        $acc,
        $rev,
        $status === 'revoked' ? 'test_revoked' : null,
        $now,
        $now,
    ]);
    $invId = (int)$pdo->lastInsertId();
    $cleanup['invitations'][] = $invId;

    $insIr = $pdo->prepare("INSERT INTO employee_invitation_role (invitation_id, role_id) VALUES (?, ?)");
    foreach ($roles as $rName) {
        $insIr->execute([$invId, $roleIds[$rName]]);
    }
    return $invId;
};

$getUserRoles = static function (PDO $pdo, int $uid, int $unitId): array {
    $s = $pdo->prepare(
        "SELECT r.role_name FROM account_role ar JOIN role r ON r.role_id = ar.role_id
         WHERE ar.user_account_id = ? AND ar.business_unit_id = ? ORDER BY r.role_name ASC"
    );
    $s->execute([$uid, $unitId]);
    return $s->fetchAll(PDO::FETCH_COLUMN);
};

$getInvRoles = static function (PDO $pdo, int $invId): array {
    $s = $pdo->prepare(
        "SELECT r.role_name FROM employee_invitation_role eir JOIN role r ON r.role_id = eir.role_id
         WHERE eir.invitation_id = ? ORDER BY r.role_name ASC"
    );
    $s->execute([$invId]);
    return $s->fetchAll(PDO::FETCH_COLUMN);
};

try {
    // ============================================================================
    // Part B: Seed pre-036 fixtures across Grooming, Vet Clinic & Pet Store
    // ============================================================================
    $origCreatedAt = '2026-01-15 08:30:00';
    [$batherUid, $batherEmpId] = $createEmp("s1_bather_{$sfx}@test.invalid", 3, 'Bather', ['BATHER_WORKSPACE'], $origCreatedAt);
    [$stylistUid, $stylistEmpId] = $createEmp("s1_stylist_{$sfx}@test.invalid", 3, 'Stylist', ['STYLIST_WORKSPACE'], $origCreatedAt);
    [$masterUid, $masterEmpId] = $createEmp("s1_master_{$sfx}@test.invalid", 3, 'Master Stylist', ['BATHER_WORKSPACE', 'STYLIST_WORKSPACE', 'RECEPTIONIST'], $origCreatedAt);
    [$inactiveWithRolesUid, $inactiveWithRolesEmpId] = $createEmp("s1_inact_stylist_{$sfx}@test.invalid", 3, 'Stylist', ['STYLIST_WORKSPACE', 'RECEPTIONIST'], $origCreatedAt, 'inactive');
    [$inactiveNoRolesUid, $inactiveNoRolesEmpId] = $createEmp("s1_inact_bather_{$sfx}@test.invalid", 3, 'Bather', [], null, 'inactive');
    [$inactiveReceptUid, $inactiveReceptEmpId] = $createEmp("s1_inact_recept_{$sfx}@test.invalid", 3, 'Receptionist', ['RECEPTIONIST'], $origCreatedAt, 'inactive');
    [$receptUid, $receptEmpId] = $createEmp("s1_recept_{$sfx}@test.invalid", 3, 'Receptionist', ['RECEPTIONIST'], $origCreatedAt);
    [$vetUid, $vetEmpId] = $createEmp("s1_vet_{$sfx}@test.invalid", 2, 'Veterinarian (DVM)', ['VETERINARIAN_WORKSPACE']);
    [$delivUid, $delivEmpId] = $createEmp("s1_deliv_{$sfx}@test.invalid", 1, 'Delivery Personnel', ['DELIVERY_PERSONNEL']);

    // Pending & historical invitations
    $invPendingBatherId = $createInv("s1_inv_bather_{$sfx}@test.invalid", 3, 'Bather', 'pending', null, null, ['BATHER_WORKSPACE']);
    $invPendingMasterId = $createInv("s1_inv_master_{$sfx}@test.invalid", 3, 'Master Stylist', 'pending', null, null, ['BATHER_WORKSPACE', 'STYLIST_WORKSPACE', 'RECEPTIONIST']);
    $invPendingReceptId = $createInv("s1_inv_recept_{$sfx}@test.invalid", 3, 'Receptionist', 'pending', null, null, ['RECEPTIONIST']);
    $invRevokedStylistId = $createInv("s1_inv_revoked_{$sfx}@test.invalid", 3, 'Stylist', 'revoked', null, null, ['STYLIST_WORKSPACE']);
    $invPendingVetId = $createInv("s1_inv_vet_{$sfx}@test.invalid", 2, 'Veterinarian (DVM)', 'pending', null, null, ['VETERINARIAN_WORKSPACE']);

    // Customer + Pet + two Grooming appointments & one Vet appointment + historical performer_employee_id rows
    $pdo->prepare("INSERT INTO user_account (email, password_hash, account_status) VALUES (?, ?, 'active')")
        ->execute(["s1_cust_{$sfx}@test.invalid", $pwHash]);
    $custUid = (int)$pdo->lastInsertId();
    $cleanup['users'][] = $custUid;
    $pdo->prepare("INSERT INTO customer (user_account_id, first_name, last_name) VALUES (?, 'Stage1', 'Customer')")
        ->execute([$custUid]);
    $custId = (int)$pdo->lastInsertId();
    $cleanup['customers'][] = $custId;
    $pdo->prepare("INSERT INTO pet (customer_id, pet_name, species) VALUES (?, 'Mochi', 'Dog')")
        ->execute([$custId]);
    $petId = (int)$pdo->lastInsertId();
    $cleanup['pets'][] = $petId;

    // Grooming Appointment #1
    $pdo->prepare(
        "INSERT INTO appointment (business_unit_id, branch_id, customer_id, appointment_status_id, appointment_type, preferred_date, preferred_time)
         VALUES (3, ?, ?, ?, 'grooming', '2026-12-05', '10:00:00')"
    )->execute([$groomBranchId, $custId, $confirmedStatusId]);
    $groomApptId = (int)$pdo->lastInsertId();
    $cleanup['appointments'][] = $groomApptId;

    $pdo->prepare("INSERT INTO appointment_pet (appointment_id, pet_id) VALUES (?, ?)")->execute([$groomApptId, $petId]);
    $groomApId = (int)$pdo->lastInsertId();
    $cleanup['appointment_pets'][] = $groomApId;

    $pdo->prepare("INSERT INTO requested_pet_service (appointment_pet_id, service_id, requested_price, request_status) VALUES (?, ?, 25.00, 'approved')")
        ->execute([$groomApId, $groomSvcId]);
    $groomRpsId = (int)$pdo->lastInsertId();
    $cleanup['requested_services'][] = $groomRpsId;

    $pdo->prepare("INSERT INTO performed_service (requested_pet_service_id, appointment_pet_id, service_id, performed_price, quantity, performed_status, performer_employee_id) VALUES (?, ?, ?, 25.00, 1, 'pending', ?)")
        ->execute([$groomRpsId, $groomApId, $groomSvcId, $stylistEmpId]);
    $groomPsId = (int)$pdo->lastInsertId();
    $cleanup['performed_services'][] = $groomPsId;

    // Grooming Appointment #2 (for proving progress log cannot attach performed_service #1 to appointment #2)
    $pdo->prepare(
        "INSERT INTO appointment (business_unit_id, branch_id, customer_id, appointment_status_id, appointment_type, preferred_date, preferred_time)
         VALUES (3, ?, ?, ?, 'grooming', '2026-12-05', '14:00:00')"
    )->execute([$groomBranchId, $custId, $confirmedStatusId]);
    $groomAppt2Id = (int)$pdo->lastInsertId();
    $cleanup['appointments'][] = $groomAppt2Id;

    $pdo->prepare("INSERT INTO appointment_pet (appointment_id, pet_id) VALUES (?, ?)")->execute([$groomAppt2Id, $petId]);
    $groomAp2Id = (int)$pdo->lastInsertId();
    $cleanup['appointment_pets'][] = $groomAp2Id;

    // Vet appointment & performed_service
    $pdo->prepare(
        "INSERT INTO appointment (business_unit_id, branch_id, customer_id, appointment_status_id, appointment_type, preferred_date, preferred_time)
         VALUES (2, ?, ?, ?, 'medical', '2026-12-05', '11:00:00')"
    )->execute([$vetBranchId, $custId, $confirmedStatusId]);
    $vetApptId = (int)$pdo->lastInsertId();
    $cleanup['appointments'][] = $vetApptId;

    $pdo->prepare("INSERT INTO appointment_pet (appointment_id, pet_id) VALUES (?, ?)")->execute([$vetApptId, $petId]);
    $vetApId = (int)$pdo->lastInsertId();
    $cleanup['appointment_pets'][] = $vetApId;

    $pdo->prepare("INSERT INTO requested_pet_service (appointment_pet_id, service_id, requested_price, request_status) VALUES (?, ?, 48.00, 'approved')")
        ->execute([$vetApId, $vetSvcId]);
    $vetRpsId = (int)$pdo->lastInsertId();
    $cleanup['requested_services'][] = $vetRpsId;

    $pdo->prepare("INSERT INTO performed_service (requested_pet_service_id, appointment_pet_id, service_id, performed_price, quantity, performed_status, performer_employee_id) VALUES (?, ?, ?, 48.00, 1, 'pending', ?)")
        ->execute([$vetRpsId, $vetApId, $vetSvcId, $vetEmpId]);
    $vetPsId = (int)$pdo->lastInsertId();
    $cleanup['performed_services'][] = $vetPsId;

    // Capture Owen Bennett pre-036 roles in unit 3 if present
    $owenUid = (int)$pdo->query("SELECT user_account_id FROM employee WHERE business_unit_id = 3 AND first_name = 'Owen' AND last_name = 'Bennett' LIMIT 1")->fetchColumn();
    $owenPreRoles = $owenUid > 0 ? $getUserRoles($pdo, $owenUid, 3) : [];

    // ============================================================================
    // Part C0: Pre-existing _p_mig_036_preflight collision rejected & preserved
    // ============================================================================
    $pdo->exec("CREATE PROCEDURE _p_mig_036_preflight() SELECT 'preexisting-up-sentinel' AS sentinel");
    $upProcCollisionErr = $expectSqlError(static function () use ($pdo, $upFile, $execSqlFile): void {
        $execSqlFile($pdo, $upFile);
    });
    $upProcRow = $pdo->query("CALL _p_mig_036_preflight()")->fetch(PDO::FETCH_ASSOC);
    $pdo->exec("DROP PROCEDURE _p_mig_036_preflight");
    $manifestAfterUpColl = (int)$pdo->query(
        "SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'mig_036_ownership_manifest'"
    )->fetchColumn();
    check(
        'Forward migration detects pre-existing _p_mig_036_preflight, aborts before DDL/DML, and preserves original procedure',
        $upProcCollisionErr !== null
        && str_contains($upProcCollisionErr, 'ABORT_MIG_036:')
        && str_contains($upProcCollisionErr, '_p_mig_036_preflight')
        && ($upProcRow['sentinel'] ?? '') === 'preexisting-up-sentinel'
        && $manifestAfterUpColl === 0
    );

    // ============================================================================
    // Part C: Execute Migration 036 forward + verify cleanup & duplicate re-run guard
    // ============================================================================
    $execSqlFile($pdo, $upFile);
    $pdo->prepare("INSERT IGNORE INTO schema_migrations (filename) VALUES (?)")->execute([$migName]);

    $upHelperAfterSuccess = (int)$pdo->query(
        "SELECT COUNT(*) FROM information_schema.ROUTINES WHERE ROUTINE_SCHEMA = DATABASE() AND ROUTINE_NAME = '_p_mig_036_preflight' AND ROUTINE_TYPE = 'PROCEDURE'"
    )->fetchColumn();
    check('Successful forward migration cleans up its own _p_mig_036_preflight procedure', $upHelperAfterSuccess === 0);

    $rawRerunErr = $expectSqlError(static function () use ($pdo, $upFile, $execSqlFile): void {
        $execSqlFile($pdo, $upFile);
    });
    $upHelperAfterAbort = (int)$pdo->query(
        "SELECT COUNT(*) FROM information_schema.ROUTINES WHERE ROUTINE_SCHEMA = DATABASE() AND ROUTINE_NAME = '_p_mig_036_preflight' AND ROUTINE_TYPE = 'PROCEDURE'"
    )->fetchColumn();
    check(
        'Raw re-execution of 036 fails preflight cleanly without creating any stale _p_mig_036_preflight procedure',
        $rawRerunErr !== null && str_contains($rawRerunErr, 'mig_036_ownership_manifest') && $upHelperAfterAbort === 0
    );

    // 1. Role & permissions created cleanly
    $swPerms = $pdo->query(
        "SELECT p.permission_code FROM role r JOIN role_permission rp ON rp.role_id = r.role_id JOIN permission p ON p.permission_id = rp.permission_id
         WHERE r.role_name = 'SALON_WORKER' ORDER BY p.permission_code"
    )->fetchAll(PDO::FETCH_COLUMN);
    check('SALON_WORKER created with appointment.view and grooming.progress.update', $swPerms === ['appointment.view', 'grooming.progress.update']);

    // 2. One position, one RBAC role (Master Stylist & Owen Bennett lose RECEPTIONIST; genuine Receptionist kept)
    check('Bather migrated exclusively to SALON_WORKER', $getUserRoles($pdo, $batherUid, 3) === ['SALON_WORKER']);
    check('Stylist migrated exclusively to SALON_WORKER', $getUserRoles($pdo, $stylistUid, 3) === ['SALON_WORKER']);
    check('Master Stylist holds strictly one SALON_WORKER role (retained RECEPTIONIST removed)', $getUserRoles($pdo, $masterUid, 3) === ['SALON_WORKER']);
    check(
        'Inactive Grooming workers (with and without prior roles) map exclusively to SALON_WORKER while staying inactive; inactive Receptionist preserved',
        $getUserRoles($pdo, $inactiveWithRolesUid, 3) === ['SALON_WORKER']
        && $getUserRoles($pdo, $inactiveNoRolesUid, 3) === ['SALON_WORKER']
        && $getUserRoles($pdo, $inactiveReceptUid, 3) === ['RECEPTIONIST']
        && (string)$pdo->query("SELECT employee_status FROM employee WHERE employee_id = {$inactiveWithRolesEmpId}")->fetchColumn() === 'inactive'
        && (string)$pdo->query("SELECT employee_status FROM employee WHERE employee_id = {$inactiveNoRolesEmpId}")->fetchColumn() === 'inactive'
    );
    if ($owenUid > 0) {
        check('Existing seed Master Stylist Owen Bennett holds strictly one SALON_WORKER role', $getUserRoles($pdo, $owenUid, 3) === ['SALON_WORKER']);
    }

    // 3. Pending invitations follow same one-position-one-role rule; genuine Receptionist & historical untouched
    check('Pending Bather invitation migrated exclusively to SALON_WORKER', $getInvRoles($pdo, $invPendingBatherId) === ['SALON_WORKER']);
    check('Pending Master Stylist invitation holds strictly one SALON_WORKER role (RECEPTIONIST removed)', $getInvRoles($pdo, $invPendingMasterId) === ['SALON_WORKER']);
    check('Pending genuine Grooming Receptionist invitation preserves RECEPTIONIST', $getInvRoles($pdo, $invPendingReceptId) === ['RECEPTIONIST']);
    check('Historical revoked invitation preserves original STYLIST_WORKSPACE', $getInvRoles($pdo, $invRevokedStylistId) === ['STYLIST_WORKSPACE']);
    check('Pending Veterinary invitation remains untouched', $getInvRoles($pdo, $invPendingVetId) === ['VETERINARIAN_WORKSPACE']);

    // 4. Unrelated roles & permissions unchanged
    $receptPerms = $pdo->query(
        "SELECT p.permission_code FROM role r JOIN role_permission rp ON rp.role_id = r.role_id JOIN permission p ON p.permission_id = rp.permission_id
         WHERE r.role_name = 'RECEPTIONIST' ORDER BY p.permission_code"
    )->fetchAll(PDO::FETCH_COLUMN);
    check(
        'Genuine Grooming Receptionist, Vet/Pet Store roles, and RECEPTIONIST permissions remain unchanged',
        $getUserRoles($pdo, $receptUid, 3) === ['RECEPTIONIST']
        && $getUserRoles($pdo, $vetUid, 2) === ['VETERINARIAN_WORKSPACE']
        && $getUserRoles($pdo, $delivUid, 1) === ['DELIVERY_PERSONNEL']
        && $receptPerms === ['appointment.process', 'appointment.view']
    );

    // 5. Backup schema does not keep unused original_account_role_id column
    $hasOrigArIdCol = (int)$pdo->query(
        "SELECT COUNT(*) FROM information_schema.COLUMNS
         WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'mig_036_grooming_account_role_backup' AND COLUMN_NAME = 'original_account_role_id'"
    )->fetchColumn();
    check('Backup table omits unused original_account_role_id surrogate column', $hasOrigArIdCol === 0);

    // 6. Historical performer_employee_id values preserved
    $groomPerfAfter = (int)$pdo->query("SELECT performer_employee_id FROM performed_service WHERE performed_service_id = {$groomPsId}")->fetchColumn();
    $vetPerfAfter = (int)$pdo->query("SELECT performer_employee_id FROM performed_service WHERE performed_service_id = {$vetPsId}")->fetchColumn();
    check('Historical Grooming and Vet performer_employee_id values preserved', $groomPerfAfter === $stylistEmpId && $vetPerfAfter === $vetEmpId);

    // 7. performed_status accepts in_progress + existing lowercase values
    $pdo->prepare("UPDATE performed_service SET performed_status = 'in_progress' WHERE performed_service_id = ?")->execute([$groomPsId]);
    $statusInProg = (string)$pdo->query("SELECT performed_status FROM performed_service WHERE performed_service_id = {$groomPsId}")->fetchColumn();
    $pdo->prepare("UPDATE performed_service SET performed_status = 'completed' WHERE performed_service_id = ?")->execute([$groomPsId]);
    $pdo->prepare("UPDATE performed_service SET performed_status = 'cancelled' WHERE performed_service_id = ?")->execute([$groomPsId]);
    $pdo->prepare("UPDATE performed_service SET performed_status = 'pending' WHERE performed_service_id = ?")->execute([$groomPsId]);
    check('performed_service.performed_status accepts in_progress and preserves pending/completed/cancelled', $statusInProg === 'in_progress');

    // 8. Participation uniqueness + cross-unit DB-level rejection
    $nowUtc = gmdate('Y-m-d H:i:s');
    $pdo->prepare(
        "INSERT INTO appointment_grooming_participant (appointment_id, business_unit_id, employee_id, position_snapshot, first_participated_at, last_participated_at)
         VALUES (?, 3, ?, 'Bather', ?, ?)"
    )->execute([$groomApptId, $batherEmpId, $nowUtc, $nowUtc]);
    $agpId = (int)$pdo->lastInsertId();
    $cleanup['participants'][] = $agpId;

    $dupPartErr = $expectSqlError(static function () use ($pdo, $groomApptId, $batherEmpId, $nowUtc): void {
        $pdo->prepare(
            "INSERT INTO appointment_grooming_participant (appointment_id, business_unit_id, employee_id, position_snapshot, first_participated_at, last_participated_at)
             VALUES (?, 3, ?, 'Bather', ?, ?)"
        )->execute([$groomApptId, $batherEmpId, $nowUtc, $nowUtc]);
    });
    check('Duplicate appointment_grooming_participant (appointment_id, employee_id) rejected', $dupPartErr !== null);

    $crossUnitEmpErr = $expectSqlError(static function () use ($pdo, $groomApptId, $vetEmpId, $nowUtc): void {
        $pdo->prepare(
            "INSERT INTO appointment_grooming_participant (appointment_id, business_unit_id, employee_id, position_snapshot, first_participated_at, last_participated_at)
             VALUES (?, 3, ?, 'Veterinarian (DVM)', ?, ?)"
        )->execute([$groomApptId, $vetEmpId, $nowUtc, $nowUtc]);
    });
    $crossUnitApptErr = $expectSqlError(static function () use ($pdo, $vetApptId, $batherEmpId, $nowUtc): void {
        $pdo->prepare(
            "INSERT INTO appointment_grooming_participant (appointment_id, business_unit_id, employee_id, position_snapshot, first_participated_at, last_participated_at)
             VALUES (?, 3, ?, 'Bather', ?, ?)"
        )->execute([$vetApptId, $batherEmpId, $nowUtc, $nowUtc]);
    });
    $nonGroomUnitErr = $expectSqlError(static function () use ($pdo, $vetApptId, $vetEmpId, $nowUtc): void {
        $pdo->prepare(
            "INSERT INTO appointment_grooming_participant (appointment_id, business_unit_id, employee_id, position_snapshot, first_participated_at, last_participated_at)
             VALUES (?, 2, ?, 'Veterinarian (DVM)', ?, ?)"
        )->execute([$vetApptId, $vetEmpId, $nowUtc, $nowUtc]);
    });
    check(
        'Cross-unit participant rows rejected by composite FKs and Grooming unit CHECK constraint',
        $crossUnitEmpErr !== null && $crossUnitApptErr !== null && $nonGroomUnitErr !== null
    );

    // 9. Progress log DB-enforced service-to-appointment FK chain, append-only design & constraints
    $wrongApptSameApErr = $expectSqlError(static function () use ($pdo, $groomPsId, $groomApId, $groomAppt2Id, $batherUid, $batherEmpId, $nowUtc): void {
        // Real performed_service #1 + its appointment_pet #1 paired with WRONG Grooming appointment #2
        $pdo->prepare(
            "INSERT INTO performed_service_progress_log
             (performed_service_id, appointment_pet_id, appointment_id, business_unit_id, previous_status, new_status, actor_user_id, actor_employee_id, actor_position_snapshot, is_correction, created_at)
             VALUES (?, ?, ?, 3, 'pending', 'in_progress', ?, ?, 'Bather', 0, ?)"
        )->execute([$groomPsId, $groomApId, $groomAppt2Id, $batherUid, $batherEmpId, $nowUtc]);
    });
    $wrongApSameAppt2Err = $expectSqlError(static function () use ($pdo, $groomPsId, $groomAp2Id, $groomAppt2Id, $batherUid, $batherEmpId, $nowUtc): void {
        // Real performed_service #1 paired with Grooming appointment #2's appointment_pet #2
        $pdo->prepare(
            "INSERT INTO performed_service_progress_log
             (performed_service_id, appointment_pet_id, appointment_id, business_unit_id, previous_status, new_status, actor_user_id, actor_employee_id, actor_position_snapshot, is_correction, created_at)
             VALUES (?, ?, ?, 3, 'pending', 'in_progress', ?, ?, 'Bather', 0, ?)"
        )->execute([$groomPsId, $groomAp2Id, $groomAppt2Id, $batherUid, $batherEmpId, $nowUtc]);
    });
    $vetPsOnGroomApptErr = $expectSqlError(static function () use ($pdo, $vetPsId, $vetApId, $groomApptId, $batherUid, $batherEmpId, $nowUtc): void {
        $pdo->prepare(
            "INSERT INTO performed_service_progress_log
             (performed_service_id, appointment_pet_id, appointment_id, business_unit_id, previous_status, new_status, actor_user_id, actor_employee_id, actor_position_snapshot, is_correction, created_at)
             VALUES (?, ?, ?, 3, 'pending', 'in_progress', ?, ?, 'Bather', 0, ?)"
        )->execute([$vetPsId, $vetApId, $groomApptId, $batherUid, $batherEmpId, $nowUtc]);
    });
    check(
        'DB FKs reject associating a performed_service with the wrong appointment or appointment_pet',
        $wrongApptSameApErr !== null && $wrongApSameAppt2Err !== null && $vetPsOnGroomApptErr !== null
    );

    $emptyCorrErr = $expectSqlError(static function () use ($pdo, $groomPsId, $groomApId, $groomApptId, $receptUid, $receptEmpId, $nowUtc): void {
        $pdo->prepare(
            "INSERT INTO performed_service_progress_log
             (performed_service_id, appointment_pet_id, appointment_id, business_unit_id, previous_status, new_status, actor_user_id, actor_employee_id, actor_position_snapshot, is_correction, correction_reason, created_at)
             VALUES (?, ?, ?, 3, 'completed', 'in_progress', ?, ?, 'Receptionist', 1, '   ', ?)"
        )->execute([$groomPsId, $groomApId, $groomApptId, $receptUid, $receptEmpId, $nowUtc]);
    });
    $crossUnitLogErr = $expectSqlError(static function () use ($pdo, $groomPsId, $groomApId, $groomApptId, $vetUid, $vetEmpId, $nowUtc): void {
        $pdo->prepare(
            "INSERT INTO performed_service_progress_log
             (performed_service_id, appointment_pet_id, appointment_id, business_unit_id, previous_status, new_status, actor_user_id, actor_employee_id, actor_position_snapshot, is_correction, created_at)
             VALUES (?, ?, ?, 3, 'pending', 'in_progress', ?, ?, 'Veterinarian (DVM)', 0, ?)"
        )->execute([$groomPsId, $groomApId, $groomApptId, $vetUid, $vetEmpId, $nowUtc]);
    });
    // Valid worker transition + append-only Receptionist correction (creates 2nd row)
    $pdo->prepare(
        "INSERT INTO performed_service_progress_log
         (performed_service_id, appointment_pet_id, appointment_id, business_unit_id, previous_status, new_status, actor_user_id, actor_employee_id, actor_position_snapshot, is_correction, correction_reason, notes, created_at)
         VALUES (?, ?, ?, 3, 'pending', 'in_progress', ?, ?, 'Bather', 0, NULL, 'Started warm bath', ?)"
    )->execute([$groomPsId, $groomApId, $groomApptId, $batherUid, $batherEmpId, $nowUtc]);
    $psplId1 = (int)$pdo->lastInsertId();
    $cleanup['progress_logs'][] = $psplId1;

    $pdo->prepare(
        "INSERT INTO performed_service_progress_log
         (performed_service_id, appointment_pet_id, appointment_id, business_unit_id, previous_status, new_status, actor_user_id, actor_employee_id, actor_position_snapshot, is_correction, correction_reason, notes, created_at)
         VALUES (?, ?, ?, 3, 'completed', 'in_progress', ?, ?, 'Receptionist', 1, 'Reopened after owner requested ear trim check', NULL, ?)"
    )->execute([$groomPsId, $groomApId, $groomApptId, $receptUid, $receptEmpId, $nowUtc]);
    $psplId2 = (int)$pdo->lastInsertId();
    $cleanup['progress_logs'][] = $psplId2;

    $hasUpdatedAtCol = (int)$pdo->query(
        "SELECT COUNT(*) FROM information_schema.COLUMNS
         WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'performed_service_progress_log' AND COLUMN_NAME = 'updated_at'"
    )->fetchColumn();
    $triggerCnt = (int)$pdo->query(
        "SELECT COUNT(*) FROM information_schema.TRIGGERS
         WHERE TRIGGER_SCHEMA = DATABASE() AND EVENT_OBJECT_TABLE IN ('performed_service_progress_log', 'appointment_grooming_participant')"
    )->fetchColumn();

    check(
        'Progress log enforces correction CHECK, rejects cross-unit actor, supports append-only rows without updated_at or triggers',
        $emptyCorrErr !== null && $crossUnitLogErr !== null && $psplId1 > 0 && $psplId2 > $psplId1 && $hasUpdatedAtCol === 0 && $triggerCnt === 0
    );

    // ============================================================================
    // Part D: Fail-closed rollback guards, zero stale helpers, procedure collision & restoration
    // ============================================================================
    // Each guard abort must leave ZERO stale _p_mig_036_down_guard behind so subsequent retries
    // work immediately after resolving each blocker without any manual DROP PROCEDURE.
    // Guard 1 + err_* sentinel-table collision: even if err_036_down_appointment_grooming_participant_has_rows
    // already exists as a real table, rollback MUST still reliably abort and leave both tables untouched.
    $pdo->exec("CREATE TABLE err_036_down_appointment_grooming_participant_has_rows (id INT PRIMARY KEY) ENGINE=InnoDB");
    $pdo->exec("INSERT INTO err_036_down_appointment_grooming_participant_has_rows VALUES (202)");
    $downBlockedAgp = $expectSqlError(static function () use ($pdo, $downFile, $execSqlFile): void {
        $execSqlFile($pdo, $downFile);
    });
    $downSentinelVal = (int)$pdo->query("SELECT id FROM err_036_down_appointment_grooming_participant_has_rows WHERE id = 202")->fetchColumn();
    $agpStillIntact = (int)$pdo->query("SELECT COUNT(*) FROM appointment_grooming_participant WHERE participant_id = {$agpId}")->fetchColumn();
    $pdo->exec("DROP TABLE err_036_down_appointment_grooming_participant_has_rows");
    check(
        'Rollback guard reliably aborts despite pre-existing err_* sentinel table and leaves sentinel + live rows untouched',
        $downBlockedAgp !== null
        && str_contains($downBlockedAgp, 'ABORT_MIG_036_DOWN:')
        && str_contains($downBlockedAgp, 'appointment_grooming_participant')
        && $downSentinelVal === 202
        && $agpStillIntact === 1
    );
    $pdo->prepare("DELETE FROM appointment_grooming_participant WHERE participant_id = ?")->execute([$agpId]);
    $cleanup['participants'] = [];

    $downBlockedPspl = $expectSqlError(static function () use ($pdo, $downFile, $execSqlFile): void {
        $execSqlFile($pdo, $downFile);
    });
    $pdo->exec('DELETE FROM performed_service_progress_log WHERE progress_log_id IN (' . implode(',', $cleanup['progress_logs']) . ')');
    $cleanup['progress_logs'] = [];

    $pdo->prepare("UPDATE performed_service SET performed_status = 'in_progress' WHERE performed_service_id = ?")->execute([$groomPsId]);
    $downBlockedInProg = $expectSqlError(static function () use ($pdo, $downFile, $execSqlFile): void {
        $execSqlFile($pdo, $downFile);
    });
    $pdo->prepare("UPDATE performed_service SET performed_status = 'pending' WHERE performed_service_id = ?")->execute([$groomPsId]);

    $swRoleId = (int)$pdo->query("SELECT role_id FROM role WHERE role_name = 'SALON_WORKER'")->fetchColumn();
    $pdo->prepare("INSERT INTO account_role (user_account_id, role_id, business_unit_id) VALUES (?, ?, 3)")
        ->execute([$receptUid, $swRoleId]);
    $downBlockedUnbackedAr = $expectSqlError(static function () use ($pdo, $downFile, $execSqlFile): void {
        $execSqlFile($pdo, $downFile);
    });
    $pdo->prepare("DELETE FROM account_role WHERE user_account_id = ? AND role_id = ? AND business_unit_id = 3")
        ->execute([$receptUid, $swRoleId]);

    $pdo->prepare("INSERT INTO employee_invitation_role (invitation_id, role_id) VALUES (?, ?)")
        ->execute([$invPendingVetId, $swRoleId]);
    $downBlockedUnbackedEir = $expectSqlError(static function () use ($pdo, $downFile, $execSqlFile): void {
        $execSqlFile($pdo, $downFile);
    });
    $pdo->prepare("DELETE FROM employee_invitation_role WHERE invitation_id = ? AND role_id = ?")
        ->execute([$invPendingVetId, $swRoleId]);

    $downHelperAfterAborts = (int)$pdo->query(
        "SELECT COUNT(*) FROM information_schema.ROUTINES WHERE ROUTINE_SCHEMA = DATABASE() AND ROUTINE_NAME = '_p_mig_036_down_guard' AND ROUTINE_TYPE = 'PROCEDURE'"
    )->fetchColumn();

    check(
        'Rollback aborts fail-closed across all 5 guards with zero stale helper procedures left behind',
        $downBlockedAgp !== null && str_contains($downBlockedAgp, 'appointment_grooming_participant')
        && $downBlockedPspl !== null && str_contains($downBlockedPspl, 'performed_service_progress_log')
        && $downBlockedInProg !== null && str_contains($downBlockedInProg, 'in_progress')
        && $downBlockedUnbackedAr !== null && str_contains($downBlockedUnbackedAr, 'account_role')
        && $downBlockedUnbackedEir !== null && str_contains($downBlockedUnbackedEir, 'invitation_role')
        && $downHelperAfterAborts === 0
    );

    // Pre-existing _p_mig_036_down_guard collision rejected & preserved before any rollback DDL/DML
    $pdo->exec("CREATE PROCEDURE _p_mig_036_down_guard() SELECT 'preexisting-down-sentinel' AS sentinel");
    $downProcCollisionErr = $expectSqlError(static function () use ($pdo, $downFile, $execSqlFile): void {
        $execSqlFile($pdo, $downFile);
    });
    $downProcRow = $pdo->query("CALL _p_mig_036_down_guard()")->fetch(PDO::FETCH_ASSOC);
    $pdo->exec("DROP PROCEDURE _p_mig_036_down_guard");
    $manifestAfterDownColl = (int)$pdo->query(
        "SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'mig_036_ownership_manifest'"
    )->fetchColumn();
    check(
        'Down migration detects pre-existing _p_mig_036_down_guard, aborts before DDL/DML, and preserves original procedure',
        $downProcCollisionErr !== null
        && str_contains($downProcCollisionErr, 'ABORT_MIG_036_DOWN:')
        && str_contains($downProcCollisionErr, '_p_mig_036_down_guard')
        && ($downProcRow['sentinel'] ?? '') === 'preexisting-down-sentinel'
        && $manifestAfterDownColl === 1
    );

    // Clean rollback & exact restoration check (including restored created_at timestamps and helper cleanup)
    $execSqlFile($pdo, $downFile);
    $pdo->prepare("DELETE FROM schema_migrations WHERE filename = ?")->execute([$migName]);

    $downHelperAfterSuccess = (int)$pdo->query(
        "SELECT COUNT(*) FROM information_schema.ROUTINES WHERE ROUTINE_SCHEMA = DATABASE() AND ROUTINE_NAME = '_p_mig_036_down_guard' AND ROUTINE_TYPE = 'PROCEDURE'"
    )->fetchColumn();
    check('Successful down migration cleans up its own _p_mig_036_down_guard procedure', $downHelperAfterSuccess === 0);

    $swRoleLeft = (int)$pdo->query("SELECT COUNT(*) FROM role WHERE role_name = 'SALON_WORKER'")->fetchColumn();
    $permLeft = (int)$pdo->query("SELECT COUNT(*) FROM permission WHERE permission_code = 'grooming.progress.update'")->fetchColumn();
    $tablesLeft = (int)$pdo->query(
        "SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE()
         AND TABLE_NAME IN ('appointment_grooming_participant','performed_service_progress_log','mig_036_grooming_account_role_backup','mig_036_grooming_invitation_role_backup','mig_036_ownership_manifest')"
    )->fetchColumn();
    $indexesLeft = (int)$pdo->query(
        "SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE()
         AND ((TABLE_NAME = 'appointment' AND INDEX_NAME = 'uq_appt_id_unit')
           OR (TABLE_NAME = 'appointment_pet' AND INDEX_NAME = 'uq_appt_pet_id_appt')
           OR (TABLE_NAME = 'performed_service' AND INDEX_NAME = 'uq_ps_id_appt_pet'))"
    )->fetchColumn();
    $restoredCreatedAt = (string)$pdo->query(
        "SELECT ar.created_at FROM account_role ar JOIN role r ON r.role_id = ar.role_id
         WHERE ar.user_account_id = {$masterUid} AND ar.business_unit_id = 3 AND r.role_name = 'RECEPTIONIST'"
    )->fetchColumn();

    check(
        'Rollback restores exact pre-036 employee/invitation roles & timestamps and drops 036-owned objects',
        $swRoleLeft === 0
        && $permLeft === 0
        && $tablesLeft === 0
        && $indexesLeft === 0
        && $restoredCreatedAt === $origCreatedAt
        && $getUserRoles($pdo, $batherUid, 3) === ['BATHER_WORKSPACE']
        && $getUserRoles($pdo, $stylistUid, 3) === ['STYLIST_WORKSPACE']
        && $getUserRoles($pdo, $masterUid, 3) === ['BATHER_WORKSPACE', 'RECEPTIONIST', 'STYLIST_WORKSPACE']
        && $getUserRoles($pdo, $inactiveWithRolesUid, 3) === ['RECEPTIONIST', 'STYLIST_WORKSPACE']
        && $getUserRoles($pdo, $inactiveNoRolesUid, 3) === []
        && $getUserRoles($pdo, $inactiveReceptUid, 3) === ['RECEPTIONIST']
        && ($owenUid === 0 || $getUserRoles($pdo, $owenUid, 3) === $owenPreRoles)
        && $getInvRoles($pdo, $invPendingBatherId) === ['BATHER_WORKSPACE']
        && $getInvRoles($pdo, $invPendingMasterId) === ['BATHER_WORKSPACE', 'RECEPTIONIST', 'STYLIST_WORKSPACE']
        && $getInvRoles($pdo, $invPendingReceptId) === ['RECEPTIONIST']
        && $getInvRoles($pdo, $invRevokedStylistId) === ['STYLIST_WORKSPACE']
    );

    // ============================================================================
    // Part E: Pre-existing manifest & backup tables rejected safely and preserved
    // ============================================================================
    // E1. Unrelated pre-existing mig_036_ownership_manifest (arbitrary schema + row) + err_* sentinel table collision
    $pdo->exec("CREATE TABLE mig_036_ownership_manifest (custom_id INT PRIMARY KEY, note VARCHAR(50) NOT NULL) ENGINE=InnoDB");
    $pdo->exec("INSERT INTO mig_036_ownership_manifest VALUES (42, 'keep-me')");
    $pdo->exec("CREATE TABLE err_mig_036_preexisting_mig_036_ownership_manifest (id INT PRIMARY KEY) ENGINE=InnoDB");
    $pdo->exec("INSERT INTO err_mig_036_preexisting_mig_036_ownership_manifest VALUES (101)");
    $upBlockedManifest = $expectSqlError(static function () use ($pdo, $upFile, $execSqlFile): void {
        $execSqlFile($pdo, $upFile);
    });
    $downBlockedManifest = $expectSqlError(static function () use ($pdo, $downFile, $execSqlFile): void {
        $execSqlFile($pdo, $downFile);
    });
    $manifestKept = (string)$pdo->query("SELECT note FROM mig_036_ownership_manifest WHERE custom_id = 42")->fetchColumn();
    $upSentinelVal = (int)$pdo->query("SELECT id FROM err_mig_036_preexisting_mig_036_ownership_manifest WHERE id = 101")->fetchColumn();
    $swAfterBlockedUp = (int)$pdo->query("SELECT COUNT(*) FROM role WHERE role_name = 'SALON_WORKER'")->fetchColumn();
    $pdo->exec("DROP TABLE err_mig_036_preexisting_mig_036_ownership_manifest");
    $pdo->exec("DROP TABLE mig_036_ownership_manifest");
    check(
        'Forward preflight reliably aborts despite pre-existing err_* sentinel table and leaves sentinel + manifest untouched',
        $upBlockedManifest !== null
        && str_contains($upBlockedManifest, 'ABORT_MIG_036:')
        && str_contains($upBlockedManifest, 'mig_036_ownership_manifest')
        && $upSentinelVal === 101
        && $manifestKept === 'keep-me'
        && $swAfterBlockedUp === 0
    );

    // E2. Pre-existing mig_036_ownership_manifest with matching columns but non-036 ownership (0)
    $pdo->exec("CREATE TABLE mig_036_ownership_manifest (object_type VARCHAR(40) NOT NULL, object_key VARCHAR(128) NOT NULL, created_by_mig_036 TINYINT(1) NOT NULL, PRIMARY KEY (object_type, object_key)) ENGINE=InnoDB");
    $pdo->exec("INSERT INTO mig_036_ownership_manifest VALUES ('table', 'mig_036_ownership_manifest', 0)");
    $upBlockedManifest0 = $expectSqlError(static function () use ($pdo, $upFile, $execSqlFile): void {
        $execSqlFile($pdo, $upFile);
    });
    $downBlockedManifest0 = $expectSqlError(static function () use ($pdo, $downFile, $execSqlFile): void {
        $execSqlFile($pdo, $downFile);
    });
    $manifest0Kept = (int)$pdo->query("SELECT COUNT(*) FROM mig_036_ownership_manifest WHERE object_key = 'mig_036_ownership_manifest' AND created_by_mig_036 = 0")->fetchColumn();
    $pdo->exec("DROP TABLE mig_036_ownership_manifest");

    check(
        'Pre-existing ownership manifests (unrelated or non-036-owned) are rejected by up/down and preserved intact',
        $upBlockedManifest !== null && str_contains($upBlockedManifest, 'mig_036_ownership_manifest')
        && $downBlockedManifest !== null && $manifestKept === 'keep-me'
        && $upBlockedManifest0 !== null && str_contains($upBlockedManifest0, 'mig_036_ownership_manifest')
        && $downBlockedManifest0 !== null && $manifest0Kept === 1
    );

    // E3. Pre-existing mig_036_grooming_account_role_backup rejected and preserved
    $pdo->exec("CREATE TABLE mig_036_grooming_account_role_backup (sentinel INT PRIMARY KEY) ENGINE=InnoDB");
    $pdo->exec("INSERT INTO mig_036_grooming_account_role_backup VALUES (7)");
    $upBlockedArBkp = $expectSqlError(static function () use ($pdo, $upFile, $execSqlFile): void {
        $execSqlFile($pdo, $upFile);
    });
    $downBlockedArBkp = $expectSqlError(static function () use ($pdo, $downFile, $execSqlFile): void {
        $execSqlFile($pdo, $downFile);
    });
    $arBkpKept = (int)$pdo->query("SELECT sentinel FROM mig_036_grooming_account_role_backup WHERE sentinel = 7")->fetchColumn();
    $pdo->exec("DROP TABLE mig_036_grooming_account_role_backup");

    // E4. Pre-existing mig_036_grooming_invitation_role_backup rejected and preserved
    $pdo->exec("CREATE TABLE mig_036_grooming_invitation_role_backup (sentinel INT PRIMARY KEY) ENGINE=InnoDB");
    $pdo->exec("INSERT INTO mig_036_grooming_invitation_role_backup VALUES (9)");
    $upBlockedEirBkp = $expectSqlError(static function () use ($pdo, $upFile, $execSqlFile): void {
        $execSqlFile($pdo, $upFile);
    });
    $downBlockedEirBkp = $expectSqlError(static function () use ($pdo, $downFile, $execSqlFile): void {
        $execSqlFile($pdo, $downFile);
    });
    $eirBkpKept = (int)$pdo->query("SELECT sentinel FROM mig_036_grooming_invitation_role_backup WHERE sentinel = 9")->fetchColumn();
    $pdo->exec("DROP TABLE mig_036_grooming_invitation_role_backup");

    check(
        'Pre-existing backup tables are rejected by up/down and preserved intact',
        $upBlockedArBkp !== null && str_contains($upBlockedArBkp, 'mig_036_grooming_account_role_backup')
        && $downBlockedArBkp !== null && $arBkpKept === 7
        && $upBlockedEirBkp !== null && str_contains($upBlockedEirBkp, 'mig_036_grooming_invitation_role_backup')
        && $downBlockedEirBkp !== null && $eirBkpKept === 9
    );

    // ============================================================================
    // Part F: Ownership-safe rollback preserves pre-existing role/permission/grant/index/ENUM
    // ============================================================================
    $cleanup['preexisting_cleanup'] = true;
    $pdo->exec("INSERT INTO permission (permission_code, description) VALUES ('grooming.progress.update', 'Pre-existing custom permission')");
    $pdo->exec("INSERT INTO role (role_name, description) VALUES ('SALON_WORKER', 'Pre-existing custom role')");
    $pdo->exec(
        "INSERT INTO role_permission (role_id, permission_id)
         SELECT r.role_id, p.permission_id FROM role r JOIN permission p ON p.permission_code = 'appointment.view'
         WHERE r.role_name = 'SALON_WORKER'"
    );
    $preSwRoleId = (int)$pdo->query("SELECT role_id FROM role WHERE role_name = 'SALON_WORKER'")->fetchColumn();
    $pdo->prepare("INSERT INTO account_role (user_account_id, role_id, business_unit_id) VALUES (?, ?, 3)")
        ->execute([$receptUid, $preSwRoleId]);
    $pdo->exec("ALTER TABLE appointment ADD UNIQUE KEY uq_appt_id_unit (appointment_id, business_unit_id)");
    $pdo->exec("ALTER TABLE performed_service MODIFY COLUMN performed_status ENUM('pending','in_progress','completed','cancelled') NOT NULL DEFAULT 'pending'");

    // Run 036 forward over pre-existing objects, then roll back 036
    $execSqlFile($pdo, $upFile);
    $execSqlFile($pdo, $downFile);

    $preRoleKept = (int)$pdo->query("SELECT COUNT(*) FROM role WHERE role_name = 'SALON_WORKER'")->fetchColumn();
    $prePermKept = (int)$pdo->query("SELECT COUNT(*) FROM permission WHERE permission_code = 'grooming.progress.update'")->fetchColumn();
    $preRpApptViewKept = (int)$pdo->query(
        "SELECT COUNT(*) FROM role r JOIN role_permission rp ON rp.role_id = r.role_id JOIN permission p ON p.permission_id = rp.permission_id
         WHERE r.role_name = 'SALON_WORKER' AND p.permission_code = 'appointment.view'"
    )->fetchColumn();
    $migRpProgressRemoved = (int)$pdo->query(
        "SELECT COUNT(*) FROM role r JOIN role_permission rp ON rp.role_id = r.role_id JOIN permission p ON p.permission_id = rp.permission_id
         WHERE r.role_name IN ('SALON_WORKER', 'SUPER_ADMINISTRATOR') AND p.permission_code = 'grooming.progress.update'"
    )->fetchColumn();
    $preGrantKept = in_array('SALON_WORKER', $getUserRoles($pdo, $receptUid, 3), true);
    $preIdxApptKept = (int)$pdo->query(
        "SELECT COUNT(*) FROM information_schema.STATISTICS
         WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'appointment' AND INDEX_NAME = 'uq_appt_id_unit'"
    )->fetchColumn();
    $preEnumInProgKept = (int)$pdo->query(
        "SELECT COUNT(*) FROM information_schema.COLUMNS
         WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'performed_service' AND COLUMN_NAME = 'performed_status' AND COLUMN_TYPE LIKE '%''in_progress''%'"
    )->fetchColumn();
    $migIdxRemoved = (int)$pdo->query(
        "SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE()
         AND ((TABLE_NAME = 'appointment_pet' AND INDEX_NAME = 'uq_appt_pet_id_appt')
           OR (TABLE_NAME = 'performed_service' AND INDEX_NAME = 'uq_ps_id_appt_pet'))"
    )->fetchColumn();

    check(
        'Rollback preserves pre-existing role, permission, role_permission, grant, index, and ENUM value while dropping only 036-owned objects',
        $preRoleKept === 1
        && $prePermKept === 1
        && $preRpApptViewKept === 1
        && $migRpProgressRemoved === 0
        && $preGrantKept === true
        && $preIdxApptKept > 0
        && $preEnumInProgKept === 1
        && $migIdxRemoved === 0
    );
} finally {
    if ($cleanup['progress_logs']) {
        $pdo->exec('DELETE FROM performed_service_progress_log WHERE progress_log_id IN (' . implode(',', $cleanup['progress_logs']) . ')');
    }
    if ($cleanup['participants']) {
        $pdo->exec('DELETE FROM appointment_grooming_participant WHERE participant_id IN (' . implode(',', $cleanup['participants']) . ')');
    }
    if ($cleanup['performed_services']) {
        $pdo->exec('DELETE FROM performed_service WHERE performed_service_id IN (' . implode(',', $cleanup['performed_services']) . ')');
    }
    if ($cleanup['requested_services']) {
        $pdo->exec('DELETE FROM requested_pet_service WHERE requested_pet_service_id IN (' . implode(',', $cleanup['requested_services']) . ')');
    }
    if ($cleanup['appointment_pets']) {
        $pdo->exec('DELETE FROM appointment_pet WHERE appointment_pet_id IN (' . implode(',', $cleanup['appointment_pets']) . ')');
    }
    if ($cleanup['appointments']) {
        $pdo->exec('DELETE FROM appointment WHERE appointment_id IN (' . implode(',', $cleanup['appointments']) . ')');
    }
    if ($cleanup['pets']) {
        $pdo->exec('DELETE FROM pet WHERE pet_id IN (' . implode(',', $cleanup['pets']) . ')');
    }
    if ($cleanup['customers']) {
        $pdo->exec('DELETE FROM customer WHERE customer_id IN (' . implode(',', $cleanup['customers']) . ')');
    }
    if ($cleanup['invitations']) {
        $pdo->exec('DELETE FROM employee_invitation WHERE invitation_id IN (' . implode(',', $cleanup['invitations']) . ')');
    }
    if ($cleanup['users']) {
        $uList = implode(',', $cleanup['users']);
        $hasBkpAr = (int)$pdo->query("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'mig_036_grooming_account_role_backup'")->fetchColumn();
        if ($hasBkpAr > 0) {
            $pdo->exec("DELETE FROM mig_036_grooming_account_role_backup WHERE user_account_id IN ({$uList})");
        }
        $pdo->exec("DELETE FROM account_role WHERE user_account_id IN ({$uList})");
    }
    if ($cleanup['employees']) {
        $pdo->exec('DELETE FROM employee WHERE employee_id IN (' . implode(',', $cleanup['employees']) . ')');
    }
    if ($cleanup['users']) {
        $pdo->exec('DELETE FROM user_account WHERE user_account_id IN (' . implode(',', $cleanup['users']) . ')');
    }
    if ($cleanup['preexisting_cleanup']) {
        $pdo->exec("DELETE rp FROM role_permission rp JOIN role r ON r.role_id = rp.role_id WHERE r.role_name = 'SALON_WORKER'");
        $pdo->exec("DELETE FROM role WHERE role_name = 'SALON_WORKER'");
        $pdo->exec("DELETE FROM permission WHERE permission_code = 'grooming.progress.update'");
        $hasPreIdx = (int)$pdo->query(
            "SELECT COUNT(*) FROM information_schema.STATISTICS
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'appointment' AND INDEX_NAME = 'uq_appt_id_unit'"
        )->fetchColumn();
        if ($hasPreIdx > 0) {
            $pdo->exec("ALTER TABLE appointment DROP INDEX uq_appt_id_unit");
        }
        $pdo->exec("ALTER TABLE performed_service MODIFY COLUMN performed_status ENUM('pending','completed','cancelled') NOT NULL DEFAULT 'pending'");
    }
}

echo "\nResults: {$passed} passed, {$failed} failed.\n";
exit($failed > 0 ? 1 : 0);
