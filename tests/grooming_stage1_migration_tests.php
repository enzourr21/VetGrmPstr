<?php
declare(strict_types=1);

/**
 * PawCariño — Grooming Services Stage 1 Database & Migration Foundation Test Suite
 *
 * Targets only an explicitly allowlisted disposable test database (never vetgrpet_db).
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

$upProcOkay = true;
foreach ($upStmts as $s) {
    if (preg_match('/^\s*CREATE\s+PROCEDURE\b/i', $s) === 1 && !str_contains($s, 'SIGNAL SQLSTATE')) {
        $upProcOkay = false;
    }
}
$downProcOkay = true;
foreach ($downStmts as $s) {
    if (preg_match('/^\s*CREATE\s+PROCEDURE\b/i', $s) === 1 && !str_contains($s, 'SIGNAL SQLSTATE')) {
        $downProcOkay = false;
    }
}

check(
    'Migration 036 up/down parse cleanly with migrate.php splitter',
    count($upStmts) >= 15 && count($downStmts) >= 15 && $upProcOkay && $downProcOkay
);

// Check precondition: ensure we can run from a clean pre-036 state on vetgrpet_test
$mig036Recorded = (int)$pdo->query("SELECT COUNT(*) FROM schema_migrations WHERE filename = " . $pdo->quote($migName))->fetchColumn();
$hasAgpPre = (int)$pdo->query("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'appointment_grooming_participant'")->fetchColumn();
if ($hasAgpPre > 0) {
    // Only auto-revert during test setup if the Stage 1 child tables are still empty (fresh/test state)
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

$createEmp = static function (string $email, int $unitId, string $position, array $roles) use ($pdo, $pwHash, $roleIds, &$cleanup): array {
    $pdo->prepare("INSERT INTO user_account (email, password_hash, account_status, is_super_admin) VALUES (?, ?, 'active', 0)")
        ->execute([$email, $pwHash]);
    $uid = (int)$pdo->lastInsertId();
    $cleanup['users'][] = $uid;

    $pdo->prepare("INSERT INTO employee (user_account_id, business_unit_id, first_name, last_name, position, employee_status) VALUES (?, ?, 'Stage1', 'Tester', ?, 'active')")
        ->execute([$uid, $unitId, $position]);
    $eid = (int)$pdo->lastInsertId();
    $cleanup['employees'][] = $eid;

    $insAr = $pdo->prepare("INSERT INTO account_role (user_account_id, role_id, business_unit_id) VALUES (?, ?, ?)");
    foreach ($roles as $rName) {
        $insAr->execute([$uid, $roleIds[$rName], $unitId]);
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
    [$batherUid, $batherEmpId] = $createEmp("s1_bather_{$sfx}@test.invalid", 3, 'Bather', ['BATHER_WORKSPACE']);
    [$stylistUid, $stylistEmpId] = $createEmp("s1_stylist_{$sfx}@test.invalid", 3, 'Stylist', ['STYLIST_WORKSPACE']);
    [$masterUid, $masterEmpId] = $createEmp("s1_master_{$sfx}@test.invalid", 3, 'Master Stylist', ['BATHER_WORKSPACE', 'STYLIST_WORKSPACE', 'RECEPTIONIST']);
    [$receptUid, $receptEmpId] = $createEmp("s1_recept_{$sfx}@test.invalid", 3, 'Receptionist', ['RECEPTIONIST']);
    [$vetUid, $vetEmpId] = $createEmp("s1_vet_{$sfx}@test.invalid", 2, 'Veterinarian (DVM)', ['VETERINARIAN_WORKSPACE']);
    [$delivUid, $delivEmpId] = $createEmp("s1_deliv_{$sfx}@test.invalid", 1, 'Delivery Personnel', ['DELIVERY_PERSONNEL']);

    // Pending & historical invitations
    $invPendingBatherId = $createInv("s1_inv_bather_{$sfx}@test.invalid", 3, 'Bather', 'pending', null, null, ['BATHER_WORKSPACE']);
    $invPendingMasterId = $createInv("s1_inv_master_{$sfx}@test.invalid", 3, 'Master Stylist', 'pending', null, null, ['BATHER_WORKSPACE', 'STYLIST_WORKSPACE', 'RECEPTIONIST']);
    $invRevokedStylistId = $createInv("s1_inv_revoked_{$sfx}@test.invalid", 3, 'Stylist', 'revoked', null, null, ['STYLIST_WORKSPACE']);
    $invPendingVetId = $createInv("s1_inv_vet_{$sfx}@test.invalid", 2, 'Veterinarian (DVM)', 'pending', null, null, ['VETERINARIAN_WORKSPACE']);

    // Customer + Pet + Grooming & Vet appointments + historical performer_employee_id rows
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
    // Part C: Execute Migration 036 forward + test idempotency
    // ============================================================================
    $execSqlFile($pdo, $upFile);
    $execSqlFile($pdo, $upFile); // Re-run must be idempotent without duplicates or errors
    $pdo->prepare("INSERT IGNORE INTO schema_migrations (filename) VALUES (?)")->execute([$migName]);

    // 1. Role & permissions created cleanly
    $swPerms = $pdo->query(
        "SELECT p.permission_code FROM role r JOIN role_permission rp ON rp.role_id = r.role_id JOIN permission p ON p.permission_id = rp.permission_id
         WHERE r.role_name = 'SALON_WORKER' ORDER BY p.permission_code"
    )->fetchAll(PDO::FETCH_COLUMN);
    check('SALON_WORKER created with appointment.view and grooming.progress.update', $swPerms === ['appointment.view', 'grooming.progress.update']);

    // 2. Existing Grooming worker assignments & Master Stylist single SALON_WORKER grant
    check('Bather migrated from BATHER_WORKSPACE to SALON_WORKER', $getUserRoles($pdo, $batherUid, 3) === ['SALON_WORKER']);
    check('Stylist migrated from STYLIST_WORKSPACE to SALON_WORKER', $getUserRoles($pdo, $stylistUid, 3) === ['SALON_WORKER']);
    check('Master Stylist holds one SALON_WORKER role plus preserved RECEPTIONIST role', $getUserRoles($pdo, $masterUid, 3) === ['RECEPTIONIST', 'SALON_WORKER']);
    if ($owenUid > 0) {
        check('Existing seed employee Owen Bennett holds one SALON_WORKER + RECEPTIONIST role', $getUserRoles($pdo, $owenUid, 3) === ['RECEPTIONIST', 'SALON_WORKER']);
    }

    // 3. Pending invitation-role assignments migrated; historical revoked untouched
    check('Pending Bather invitation migrated to SALON_WORKER', $getInvRoles($pdo, $invPendingBatherId) === ['SALON_WORKER']);
    check('Pending Master Stylist invitation deduplicated to one SALON_WORKER + RECEPTIONIST', $getInvRoles($pdo, $invPendingMasterId) === ['RECEPTIONIST', 'SALON_WORKER']);
    check('Historical revoked invitation preserves original STYLIST_WORKSPACE', $getInvRoles($pdo, $invRevokedStylistId) === ['STYLIST_WORKSPACE']);
    check('Pending Veterinary invitation remains untouched', $getInvRoles($pdo, $invPendingVetId) === ['VETERINARIAN_WORKSPACE']);

    // 4. Unrelated roles & permissions unchanged
    $receptPerms = $pdo->query(
        "SELECT p.permission_code FROM role r JOIN role_permission rp ON rp.role_id = r.role_id JOIN permission p ON p.permission_id = rp.permission_id
         WHERE r.role_name = 'RECEPTIONIST' ORDER BY p.permission_code"
    )->fetchAll(PDO::FETCH_COLUMN);
    check(
        'Unrelated employee roles and RECEPTIONIST permissions remain unchanged',
        $getUserRoles($pdo, $receptUid, 3) === ['RECEPTIONIST']
        && $getUserRoles($pdo, $vetUid, 2) === ['VETERINARIAN_WORKSPACE']
        && $getUserRoles($pdo, $delivUid, 1) === ['DELIVERY_PERSONNEL']
        && $receptPerms === ['appointment.process', 'appointment.view']
    );

    // 5. Historical performer_employee_id values preserved
    $groomPerfAfter = (int)$pdo->query("SELECT performer_employee_id FROM performed_service WHERE performed_service_id = {$groomPsId}")->fetchColumn();
    $vetPerfAfter = (int)$pdo->query("SELECT performer_employee_id FROM performed_service WHERE performed_service_id = {$vetPsId}")->fetchColumn();
    check('Historical Grooming and Vet performer_employee_id values preserved', $groomPerfAfter === $stylistEmpId && $vetPerfAfter === $vetEmpId);

    // 6. performed_status accepts in_progress + existing lowercase values
    $pdo->prepare("UPDATE performed_service SET performed_status = 'in_progress' WHERE performed_service_id = ?")->execute([$groomPsId]);
    $statusInProg = (string)$pdo->query("SELECT performed_status FROM performed_service WHERE performed_service_id = {$groomPsId}")->fetchColumn();
    $pdo->prepare("UPDATE performed_service SET performed_status = 'completed' WHERE performed_service_id = ?")->execute([$groomPsId]);
    $pdo->prepare("UPDATE performed_service SET performed_status = 'cancelled' WHERE performed_service_id = ?")->execute([$groomPsId]);
    $pdo->prepare("UPDATE performed_service SET performed_status = 'pending' WHERE performed_service_id = ?")->execute([$groomPsId]);
    check('performed_service.performed_status accepts in_progress and preserves pending/completed/cancelled', $statusInProg === 'in_progress');

    // 7. Participation uniqueness + cross-unit DB-level rejection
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

    // 8. Progress log constraints (FKs + correction reason CHECK)
    $emptyCorrErr = $expectSqlError(static function () use ($pdo, $groomPsId, $groomApptId, $receptUid, $receptEmpId, $nowUtc): void {
        $pdo->prepare(
            "INSERT INTO performed_service_progress_log
             (performed_service_id, appointment_id, business_unit_id, previous_status, new_status, actor_user_id, actor_employee_id, actor_position_snapshot, is_correction, correction_reason, created_at)
             VALUES (?, ?, 3, 'completed', 'in_progress', ?, ?, 'Receptionist', 1, '   ', ?)"
        )->execute([$groomPsId, $groomApptId, $receptUid, $receptEmpId, $nowUtc]);
    });
    $crossUnitLogErr = $expectSqlError(static function () use ($pdo, $groomPsId, $groomApptId, $vetUid, $vetEmpId, $nowUtc): void {
        $pdo->prepare(
            "INSERT INTO performed_service_progress_log
             (performed_service_id, appointment_id, business_unit_id, previous_status, new_status, actor_user_id, actor_employee_id, actor_position_snapshot, is_correction, created_at)
             VALUES (?, ?, 3, 'pending', 'in_progress', ?, ?, 'Veterinarian (DVM)', 0, ?)"
        )->execute([$groomPsId, $groomApptId, $vetUid, $vetEmpId, $nowUtc]);
    });
    $pdo->prepare(
        "INSERT INTO performed_service_progress_log
         (performed_service_id, appointment_id, business_unit_id, previous_status, new_status, actor_user_id, actor_employee_id, actor_position_snapshot, is_correction, correction_reason, notes, created_at)
         VALUES (?, ?, 3, 'pending', 'in_progress', ?, ?, 'Bather', 0, NULL, 'Started warm bath', ?)"
    )->execute([$groomPsId, $groomApptId, $batherUid, $batherEmpId, $nowUtc]);
    $psplId = (int)$pdo->lastInsertId();
    $cleanup['progress_logs'][] = $psplId;
    check(
        'Progress log enforces correction reason CHECK, rejects cross-unit actor, and persists worker log',
        $emptyCorrErr !== null && $crossUnitLogErr !== null && $psplId > 0
    );

    // ============================================================================
    // Part D: Fail-closed rollback guards & lossless role restoration
    // ============================================================================
    // Guard 1: blocked when appointment_grooming_participant has rows
    $downBlockedAgp = $expectSqlError(static function () use ($pdo, $downFile, $execSqlFile): void {
        $execSqlFile($pdo, $downFile);
    });
    $pdo->prepare("DELETE FROM appointment_grooming_participant WHERE participant_id = ?")->execute([$agpId]);
    $cleanup['participants'] = [];

    // Guard 2: blocked when performed_service_progress_log has rows
    $downBlockedPspl = $expectSqlError(static function () use ($pdo, $downFile, $execSqlFile): void {
        $execSqlFile($pdo, $downFile);
    });
    $pdo->prepare("DELETE FROM performed_service_progress_log WHERE progress_log_id = ?")->execute([$psplId]);
    $cleanup['progress_logs'] = [];

    // Guard 3: blocked when performed_service has in_progress row
    $pdo->prepare("UPDATE performed_service SET performed_status = 'in_progress' WHERE performed_service_id = ?")->execute([$groomPsId]);
    $downBlockedInProg = $expectSqlError(static function () use ($pdo, $downFile, $execSqlFile): void {
        $execSqlFile($pdo, $downFile);
    });
    $pdo->prepare("UPDATE performed_service SET performed_status = 'pending' WHERE performed_service_id = ?")->execute([$groomPsId]);

    // Guard 4 & 5: blocked when unbacked SALON_WORKER account_role or invitation_role exists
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

    check(
        'Rollback aborts fail-closed without deleting participation, progress logs, in_progress state, or unbacked SALON_WORKER grants',
        $downBlockedAgp !== null && str_contains($downBlockedAgp, 'appointment_grooming_participant')
        && $downBlockedPspl !== null && str_contains($downBlockedPspl, 'performed_service_progress_log')
        && $downBlockedInProg !== null && str_contains($downBlockedInProg, 'in_progress')
        && $downBlockedUnbackedAr !== null && str_contains($downBlockedUnbackedAr, 'account_role')
        && $downBlockedUnbackedEir !== null && str_contains($downBlockedUnbackedEir, 'invitation_role')
    );

    // Execute clean rollback and assert exact restoration of pre-036 roles
    $execSqlFile($pdo, $downFile);
    $pdo->prepare("DELETE FROM schema_migrations WHERE filename = ?")->execute([$migName]);

    $swRoleLeft = (int)$pdo->query("SELECT COUNT(*) FROM role WHERE role_name = 'SALON_WORKER'")->fetchColumn();
    $permLeft = (int)$pdo->query("SELECT COUNT(*) FROM permission WHERE permission_code = 'grooming.progress.update'")->fetchColumn();
    $tablesLeft = (int)$pdo->query(
        "SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE()
         AND TABLE_NAME IN ('appointment_grooming_participant','performed_service_progress_log','mig_036_grooming_account_role_backup','mig_036_grooming_invitation_role_backup')"
    )->fetchColumn();

    check(
        'Rollback restores exact pre-036 employee & invitation roles and drops Stage 1 schema objects',
        $swRoleLeft === 0
        && $permLeft === 0
        && $tablesLeft === 0
        && $getUserRoles($pdo, $batherUid, 3) === ['BATHER_WORKSPACE']
        && $getUserRoles($pdo, $stylistUid, 3) === ['STYLIST_WORKSPACE']
        && $getUserRoles($pdo, $masterUid, 3) === ['BATHER_WORKSPACE', 'RECEPTIONIST', 'STYLIST_WORKSPACE']
        && ($owenUid === 0 || $getUserRoles($pdo, $owenUid, 3) === $owenPreRoles)
        && $getInvRoles($pdo, $invPendingBatherId) === ['BATHER_WORKSPACE']
        && $getInvRoles($pdo, $invPendingMasterId) === ['BATHER_WORKSPACE', 'RECEPTIONIST', 'STYLIST_WORKSPACE']
        && $getInvRoles($pdo, $invRevokedStylistId) === ['STYLIST_WORKSPACE']
    );
} finally {
    // Cleanup synthetic fixtures while database is cleanly at pre-036 or post-036 state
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
        $pdo->exec("DELETE FROM account_role WHERE user_account_id IN ({$uList})");
    }
    if ($cleanup['employees']) {
        $pdo->exec('DELETE FROM employee WHERE employee_id IN (' . implode(',', $cleanup['employees']) . ')');
    }
    if ($cleanup['users']) {
        $pdo->exec('DELETE FROM user_account WHERE user_account_id IN (' . implode(',', $cleanup['users']) . ')');
    }
}

echo "\nResults: {$passed} passed, {$failed} failed.\n";
exit($failed > 0 ? 1 : 0);
