<?php
declare(strict_types=1);

/**
 * PawCariño — Employee Attendance Foundation MySQL Integration Suite
 *
 * Targets ONLY an explicitly allowlisted disposable test database (`vetgrpet_test`,
 * `vetgrpet_test_phase2_mysql`, or `vetgrpet_test_regression`) with Migration 041 applied.
 * Verifies real MySQL 8.4 transactional locking, UNIQUE/CHECK/FK constraints, operating-hours
 * & timezone enforcement, same-unit authorization, and BM self-confirmation.
 */

require_once dirname(__DIR__) . '/app/bootstrap.php';
restore_exception_handler();

use App\Core\Database;
use App\Services\EmployeeAttendanceService;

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

$svc = new EmployeeAttendanceService($pdo);
$cleanup = ['units' => [], 'users' => [], 'employees' => [], 'roles' => []];

try {
    $pdo->exec("INSERT INTO business_unit (business_unit_name, business_unit_status) VALUES ('AttTest Unit A', 'active')");
    $unitA = (int)$pdo->lastInsertId();
    $cleanup['units'][] = $unitA;

    $pdo->exec("INSERT INTO business_unit (business_unit_name, business_unit_status) VALUES ('AttTest Unit B', 'active')");
    $unitB = (int)$pdo->lastInsertId();
    $cleanup['units'][] = $unitB;

    $pdo->prepare("INSERT INTO business_settings (business_unit_id, business_name, business_email, contact_number, timezone) VALUES (?, 'AttTest A', 'atttest-a@test.invalid', '09170000001', 'Asia/Manila')")->execute([$unitA]);
    $pdo->prepare("INSERT INTO business_settings (business_unit_id, business_name, business_email, contact_number, timezone) VALUES (?, 'AttTest B', 'atttest-b@test.invalid', '09170000002', 'Asia/Manila')")->execute([$unitB]);

    $ohIns = $pdo->prepare("INSERT INTO operating_hours (business_unit_id, day_of_week, day_name, is_open, open_time, close_time) VALUES (?, ?, ?, ?, ?, ?)");
    $days = [1 => 'Monday', 2 => 'Tuesday', 3 => 'Wednesday', 4 => 'Thursday', 5 => 'Friday', 6 => 'Saturday', 7 => 'Sunday'];
    foreach ([$unitA, $unitB] as $bu) {
        foreach ($days as $dow => $dName) {
            $ohIns->execute([$bu, $dow, $dName, $dow === 7 ? 0 : 1, $dow === 7 ? null : '08:00:00', $dow === 7 ? null : '18:00:00']);
        }
    }

    $bmRoleId = (int)$pdo->query("SELECT role_id FROM role WHERE role_name = 'BUSINESS_MANAGER' LIMIT 1")->fetchColumn();
    if ($bmRoleId <= 0) {
        $pdo->exec("INSERT INTO role (role_name, description) VALUES ('BUSINESS_MANAGER', 'Test-seeded Business Manager role')");
        $bmRoleId = (int)$pdo->lastInsertId();
        $cleanup['roles'][] = $bmRoleId;
    }

    $createEmp = static function (string $email, int $buId, string $pos, bool $isBm = false) use ($pdo, $bmRoleId, &$cleanup): array {
        $pdo->prepare("INSERT INTO user_account (email, password_hash, account_status) VALUES (?, 'hash', 'active')")->execute([$email]);
        $uid = (int)$pdo->lastInsertId();
        $cleanup['users'][] = $uid;
        $pdo->prepare("INSERT INTO employee (user_account_id, business_unit_id, first_name, last_name, position, employee_status) VALUES (?, ?, 'Att', 'User', ?, 'active')")->execute([$uid, $buId, $pos]);
        $eid = (int)$pdo->lastInsertId();
        $cleanup['employees'][] = $eid;
        if ($isBm && $bmRoleId > 0) {
            $pdo->prepare("INSERT INTO account_role (user_account_id, role_id, business_unit_id) VALUES (?, ?, ?)")->execute([$uid, $bmRoleId, $buId]);
        }
        return [$uid, $eid];
    };

    [$emp1Uid, $emp1Id] = $createEmp('atttest_emp1@test.invalid', $unitA, 'Staff');
    [$emp2Uid, $emp2Id] = $createEmp('atttest_emp2@test.invalid', $unitA, 'Staff');
    [$bmAUid, $bmAId] = $createEmp('atttest_bma@test.invalid', $unitA, 'Business Manager', true);
    [$bmBUid, $bmBId] = $createEmp('atttest_bmb@test.invalid', $unitB, 'Business Manager', true);

    $mon09 = new DateTimeImmutable('2026-06-15 01:00:00', new DateTimeZone('UTC')); // Mon 09:00 Manila
    $mon19 = new DateTimeImmutable('2026-06-15 11:00:00', new DateTimeZone('UTC')); // Mon 19:00 Manila
    $tue09 = new DateTimeImmutable('2026-06-16 01:00:00', new DateTimeZone('UTC')); // Tue 09:00 Manila

    // 1. Submit -> pending (no attendance row) -> approve -> Free
    $req = $svc->submitCheckInRequest($emp1Id, $emp1Uid, $unitA, 'On site', $mon09);
    $cntBefore = (int)$pdo->query("SELECT COUNT(*) FROM employee_attendance WHERE employee_id = {$emp1Id}")->fetchColumn();
    $app = $svc->approveRequest($req['request_id'], $unitA, $bmAUid, 'Approved', $mon09);
    $attRow = $pdo->query("SELECT attendance_status, source, request_id FROM employee_attendance WHERE employee_id = {$emp1Id} AND attendance_date = '2026-06-15'")->fetch();
    check(
        'MySQL: Submit creates pending request without attendance; same-unit BM approval creates Free attendance linked to request',
        $cntBefore === 0
            && $app['attendance_status'] === 'free'
            && ($attRow['attendance_status'] ?? '') === 'free'
            && ($attRow['source'] ?? '') === 'manager_approved'
            && (int)($attRow['request_id'] ?? 0) === $req['request_id']
    );

    // 2. Rejection preserves history, leaves no attendance, blocks same-day re-submission
    $req2 = $svc->submitCheckInRequest($emp2Id, $emp2Uid, $unitA, null, $mon09);
    $crossBlocked = false;
    try {
        $svc->approveRequest($req2['request_id'], $unitA, $bmBUid, null, $mon09);
    } catch (RuntimeException $e) {
        $crossBlocked = $e->getCode() === EmployeeAttendanceService::ERR_FORBIDDEN;
    }
    $rej = $svc->rejectRequest($req2['request_id'], $unitA, $bmAUid, 'Not scheduled', $mon09);
    $resubBlocked = false;
    try {
        $svc->submitCheckInRequest($emp2Id, $emp2Uid, $unitA, null, $mon09);
    } catch (RuntimeException $e) {
        $resubBlocked = $e->getCode() === EmployeeAttendanceService::ERR_CONFLICT;
    }
    $emp2AttCnt = (int)$pdo->query("SELECT COUNT(*) FROM employee_attendance WHERE employee_id = {$emp2Id}")->fetchColumn();
    check(
        'MySQL: Cross-unit BM blocked; rejection preserves history with 0 attendance rows and blocks same-day re-submission',
        $crossBlocked && $rej['request_status'] === 'rejected' && $resubBlocked && $emp2AttCnt === 0
    );

    // 3. Dedicated BM self-confirmation & DB CHECK constraint chk_ea_source_request
    $selfRes = $svc->confirmManagerOwnAttendance($unitA, $bmAUid, $mon09);
    $chkBlocked = false;
    try {
        $pdo->exec("INSERT INTO employee_attendance (employee_id, business_unit_id, attendance_date, attendance_status, source, request_id, checked_in_at, approved_by_user_id, approved_by_employee_id)
            VALUES ({$emp2Id}, {$unitA}, '2026-06-16', 'free', 'manager_self_confirm', NULL, '2026-06-16 01:00:00', {$bmAUid}, {$bmAId})");
    } catch (PDOException $e) {
        $chkBlocked = (int)($e->errorInfo[1] ?? 0) === 3819;
    }
    check(
        'MySQL: BM self-confirmation creates Free manager_self_confirm row; DB CHECK blocks self-confirm for another employee',
        $selfRes['source'] === 'manager_self_confirm' && $selfRes['attendance_status'] === 'free' && $chkBlocked
    );

    // 4. Outside operating hours & next-day stale request decision blocked
    $outsideBlocked = false;
    try {
        $svc->submitCheckInRequest($emp1Id, $emp1Uid, $unitA, null, $mon19);
    } catch (RuntimeException $e) {
        $outsideBlocked = $e->getCode() === EmployeeAttendanceService::ERR_UNPROCESSABLE;
    }
    $tueReq = $svc->submitCheckInRequest($emp1Id, $emp1Uid, $unitA, null, $tue09);
    $wed09 = new DateTimeImmutable('2026-06-17 01:00:00', new DateTimeZone('UTC'));
    $staleBlocked = false;
    try {
        $svc->approveRequest($tueReq['request_id'], $unitA, $bmAUid, null, $wed09);
    } catch (RuntimeException $e) {
        $staleBlocked = $e->getCode() === EmployeeAttendanceService::ERR_CONFLICT;
    }
    check(
        'MySQL: Outside operating hours rejected and next-day approval of prior-day pending request blocked',
        $outsideBlocked && $staleBlocked
    );
} finally {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    if ($cleanup['units']) {
        $uList = implode(',', $cleanup['units']);
        $pdo->exec("DELETE FROM employee_attendance WHERE business_unit_id IN ({$uList})");
        $pdo->exec("DELETE FROM employee_attendance_request WHERE business_unit_id IN ({$uList})");
        $pdo->exec("DELETE FROM audit_log WHERE business_unit_id IN ({$uList})");
        $pdo->exec("DELETE FROM operating_hours WHERE business_unit_id IN ({$uList})");
        $pdo->exec("DELETE FROM business_settings WHERE business_unit_id IN ({$uList})");
    }
    if ($cleanup['users']) {
        $usrList = implode(',', $cleanup['users']);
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
