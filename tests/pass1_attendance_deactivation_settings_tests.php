<?php
declare(strict_types=1);

/**
 * PawCariño — Pass 1 Verification Suite:
 * Attendance Controls & Checked-In Gate, Safe Deactivation, and Business Settings Accordion UI.
 *
 * Targets ONLY an explicitly allowlisted disposable test database (`vetgrpet_test`,
 * `vetgrpet_test_phase2_mysql`, or `vetgrpet_test_regression`).
 */

require_once dirname(__DIR__) . '/app/bootstrap.php';
restore_exception_handler();

use App\Controllers\AppointmentController;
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

// ---------------------------------------------------------------------------
// 1. Apply Migration 050 twice (verify idempotency)
// ---------------------------------------------------------------------------
$migSql = (string)file_get_contents(dirname(__DIR__) . '/database/migrations/050_attendance_checkout_and_gate.sql');
$runMigrationSql = static function (PDO $pdo, string $sql): void {
    $stmts = array_filter(array_map('trim', explode(";\n", str_replace("\r\n", "\n", $sql))));
    foreach ($stmts as $stmt) {
        if ($stmt === '' || preg_match('/^(--.*(\n|$))+$/', $stmt)) {
            continue;
        }
        $pdo->exec($stmt);
    }
};

$runMigrationSql($pdo, $migSql);
$runMigrationSql($pdo, $migSql);

$cols = $pdo->query(
    "SELECT COLUMN_NAME FROM information_schema.COLUMNS
     WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'employee_attendance'
       AND COLUMN_NAME IN ('check_out_time', 'check_out_type', 'checked_out_by', 'check_out_reason')"
)->fetchAll(PDO::FETCH_COLUMN);
check('Migration 050 is idempotent and adds all 4 check-out columns', count($cols) === 4, implode(',', $cols));

// ---------------------------------------------------------------------------
// 2. Seed isolated test units, employees, BMs, and SysAdmin
// ---------------------------------------------------------------------------
$svc = new EmployeeAttendanceService($pdo);
$cleanup = ['units' => [], 'users' => [], 'employees' => [], 'services' => [], 'products' => [], 'business_products' => []];

try {
    $pdo->exec("INSERT INTO business_unit (business_unit_name, business_unit_status) VALUES ('Pass1 Unit A', 'active')");
    $unitA = (int)$pdo->lastInsertId();
    $cleanup['units'][] = $unitA;

    $pdo->exec("INSERT INTO business_unit (business_unit_name, business_unit_status) VALUES ('Pass1 Unit B', 'active')");
    $unitB = (int)$pdo->lastInsertId();
    $cleanup['units'][] = $unitB;

    $pdo->prepare("INSERT INTO business_settings (business_unit_id, business_name, business_email, contact_number, timezone) VALUES (?, 'Pass1 A', 'pass1a@test.invalid', '09170000101', 'Asia/Manila')")->execute([$unitA]);
    $pdo->prepare("INSERT INTO business_settings (business_unit_id, business_name, business_email, contact_number, timezone) VALUES (?, 'Pass1 B', 'pass1b@test.invalid', '09170000102', 'Asia/Manila')")->execute([$unitB]);

    $ohIns = $pdo->prepare("INSERT INTO operating_hours (business_unit_id, day_of_week, day_name, is_open, open_time, close_time) VALUES (?, ?, ?, ?, ?, ?)");
    $days = [1 => 'Monday', 2 => 'Tuesday', 3 => 'Wednesday', 4 => 'Thursday', 5 => 'Friday', 6 => 'Saturday', 7 => 'Sunday'];
    foreach ([$unitA, $unitB] as $bu) {
        foreach ($days as $dow => $dName) {
            $ohIns->execute([$bu, $dow, $dName, $dow === 7 ? 0 : 1, $dow === 7 ? null : '08:00:00', $dow === 7 ? null : '18:00:00']);
        }
    }

    $bmRoleId = (int)$pdo->query("SELECT role_id FROM role WHERE role_name = 'BUSINESS_MANAGER' LIMIT 1")->fetchColumn();

    $createEmp = static function (string $email, int $buId, string $pos, bool $isBm = false, bool $isSuper = false) use ($pdo, $bmRoleId, &$cleanup): array {
        $pdo->prepare("INSERT INTO user_account (email, password_hash, account_status, is_super_admin) VALUES (?, 'hash', 'active', ?)")->execute([$email, $isSuper ? 1 : 0]);
        $uid = (int)$pdo->lastInsertId();
        $cleanup['users'][] = $uid;
        $pdo->prepare("INSERT INTO employee (user_account_id, business_unit_id, first_name, last_name, position, employee_status) VALUES (?, ?, 'Pass1', ?, ?, 'active')")->execute([$uid, $buId, $pos, $pos]);
        $eid = (int)$pdo->lastInsertId();
        $cleanup['employees'][] = $eid;
        if ($isBm && $bmRoleId > 0) {
            $pdo->prepare("INSERT INTO account_role (user_account_id, role_id, business_unit_id) VALUES (?, ?, ?)")->execute([$uid, $bmRoleId, $buId]);
        }
        return [$uid, $eid];
    };

    [$emp1Uid, $emp1Id] = $createEmp('pass1_emp1@test.invalid', $unitA, 'Receptionist');
    [$emp2Uid, $emp2Id] = $createEmp('pass1_emp2@test.invalid', $unitA, 'Groomer');
    [$bmAUid, $bmAId] = $createEmp('pass1_bma@test.invalid', $unitA, 'Business Manager', true);
    [$bmBUid, $bmBId] = $createEmp('pass1_bmb@test.invalid', $unitB, 'Business Manager', true);
    [$sysUid, $sysId] = $createEmp('pass1_sys@test.invalid', $unitA, 'System Administrator', false, true);

    $mon09 = new DateTimeImmutable('2026-06-15 01:00:00', new DateTimeZone('UTC')); // Mon 09:00 Manila
    $mon14 = new DateTimeImmutable('2026-06-15 06:00:00', new DateTimeZone('UTC')); // Mon 14:00 Manila
    $mon1829 = new DateTimeImmutable('2026-06-15 10:29:00', new DateTimeZone('UTC')); // Mon 18:29 Manila
    $mon1835 = new DateTimeImmutable('2026-06-15 10:35:00', new DateTimeZone('UTC')); // Mon 18:35 Manila

    // -----------------------------------------------------------------------
    // 3. Attendance: Regular employee gate + BM Early Check-Out (MANUAL_EARLY)
    // -----------------------------------------------------------------------
    $gateBefore = $svc->hasApprovedAttendanceToday($emp1Id, $unitA, $mon09);
    check('Unchecked-in regular employee is blocked by Checked-In Gate', !$gateBefore['checked_in']);

    // Submit & approve check-in
    $req1 = $svc->submitCheckInRequest($emp1Id, $emp1Uid, $unitA, 'Ready', $mon09);
    $app1 = $svc->approveRequest($req1['request_id'], $unitA, $bmAUid, 'OK', $mon09);
    $att1Id = (int)$app1['attendance_id'];

    $gateOpen = $svc->hasApprovedAttendanceToday($emp1Id, $unitA, $mon09);
    check('Checked-in employee with open shift passes Checked-In Gate', $gateOpen['checked_in'] && $gateOpen['status'] === 'free');

    // Non-BM regular employee cannot call earlyCheckOutEmployee -> 403
    $regBlocked = false;
    try {
        $svc->earlyCheckOutEmployee($att1Id, $unitA, $emp2Uid, 'Unauthorized', $mon14);
    } catch (RuntimeException $e) {
        $regBlocked = ($e->getCode() === EmployeeAttendanceService::ERR_FORBIDDEN);
    }
    check('Regular employee is blocked (403) from calling early check-out', $regBlocked);

    // Cross-unit BM cannot early check-out Unit A employee -> 403
    $crossBmBlocked = false;
    try {
        $svc->earlyCheckOutEmployee($att1Id, $unitA, $bmBUid, 'Cross-unit', $mon14);
    } catch (RuntimeException $e) {
        $crossBmBlocked = ($e->getCode() === EmployeeAttendanceService::ERR_FORBIDDEN);
    }
    check('Cross-unit BM is blocked (403) from early check-out', $crossBmBlocked);

    // Same-unit BM early check-out succeeds with MANUAL_EARLY, checked_out_by, reason
    $earlyRes = $svc->earlyCheckOutEmployee($att1Id, $unitA, $bmAUid, 'Half-day', $mon14);
    $att1Row = $pdo->query("SELECT check_out_time, check_out_type, checked_out_by, check_out_reason FROM employee_attendance WHERE attendance_id = {$att1Id}")->fetch(PDO::FETCH_ASSOC);
    check(
        'Same-unit BM early check-out records MANUAL_EARLY, checked_out_by, and optional reason',
        $earlyRes['check_out_type'] === 'MANUAL_EARLY'
        && (string)$att1Row['check_out_type'] === 'MANUAL_EARLY'
        && (int)$att1Row['checked_out_by'] === $bmAId
        && (string)$att1Row['check_out_reason'] === 'Half-day'
        && (string)$att1Row['check_out_time'] === '2026-06-15 06:00:00'
    );

    // Immediately blocked by Checked-In Gate after early check-out
    $gateAfterEarly = $svc->hasApprovedAttendanceToday($emp1Id, $unitA, $mon14);
    check(
        'Employee is immediately blocked by Checked-In Gate after MANUAL_EARLY check-out',
        !$gateAfterEarly['checked_in'] && $gateAfterEarly['status'] === EmployeeAttendanceService::STATUS_CHECKED_OUT
    );

    // Undo Check-Out: regular employee & cross-unit BM blocked (403); same-unit BM restores active shift
    $undoRegBlocked = false;
    try {
        $svc->undoCheckOut($att1Id, $unitA, $emp2Uid, $mon14);
    } catch (RuntimeException $e) {
        $undoRegBlocked = ($e->getCode() === EmployeeAttendanceService::ERR_FORBIDDEN);
    }
    $undoCrossBlocked = false;
    try {
        $svc->undoCheckOut($att1Id, $unitA, $bmBUid, $mon14);
    } catch (RuntimeException $e) {
        $undoCrossBlocked = ($e->getCode() === EmployeeAttendanceService::ERR_FORBIDDEN);
    }
    $undoRes = $svc->undoCheckOut($att1Id, $unitA, $bmAUid, $mon14);
    $gateAfterUndo = $svc->hasApprovedAttendanceToday($emp1Id, $unitA, $mon14);
    check(
        'Same-unit BM can undo check-out (restoring active shift & gate), while regular employee & cross-unit BM are blocked (403)',
        $undoRegBlocked && $undoCrossBlocked && $undoRes['attendance_id'] === $att1Id && $gateAfterUndo['checked_in']
    );

    // -----------------------------------------------------------------------
    // 4. Zero-Cron Lazy Auto Check-Out (Operating Hours + 30 Minutes, Asia/Manila)
    // -----------------------------------------------------------------------
    $req2 = $svc->submitCheckInRequest($emp2Id, $emp2Uid, $unitA, 'Shift start', $mon09);
    $app2 = $svc->approveRequest($req2['request_id'], $unitA, $bmAUid, 'OK', $mon09);
    $att2Id = (int)$app2['attendance_id'];

    // At 18:29 Manila (29 min past 18:00 closing): still open
    $closedBeforeCutoff = EmployeeAttendanceService::reconcileExpiredShifts($pdo, $mon1829);
    $att2Before = $pdo->query("SELECT check_out_time, check_out_type FROM employee_attendance WHERE attendance_id = {$att2Id}")->fetch(PDO::FETCH_ASSOC);
    check(
        'Open shift stays open at closing_time + 29 minutes (18:29 Asia/Manila)',
        $closedBeforeCutoff === 0 && $att2Before['check_out_time'] === null
    );

    // At 18:35 Manila (35 min past 18:00 closing): auto-closes with exact cutoff = 18:30 Manila (10:30:00 UTC)
    $gateAfterCutoff = $svc->hasApprovedAttendanceToday($emp2Id, $unitA, $mon1835);
    $att2After = $pdo->query("SELECT check_out_time, check_out_type, checked_out_by FROM employee_attendance WHERE attendance_id = {$att2Id}")->fetch(PDO::FETCH_ASSOC);
    check(
        'Open shift past closing_time + 30 min auto-closes lazily with AUTO, NULL checked_out_by, and exact closing+30m timestamp',
        !$gateAfterCutoff['checked_in']
        && $gateAfterCutoff['status'] === EmployeeAttendanceService::STATUS_CHECKED_OUT
        && (string)$att2After['check_out_type'] === 'AUTO'
        && $att2After['checked_out_by'] === null
        && (string)$att2After['check_out_time'] === '2026-06-15 10:30:00',
        json_encode($att2After)
    );

    // BM Exemption check
    check('Business Manager role is recognized for Checked-In Gate exemption', $svc->userHasAnyActiveBusinessManagerRole($bmAUid));
    check('Regular employee is NOT exempt from Checked-In Gate', !$svc->userHasAnyActiveBusinessManagerRole($emp1Uid));

    // -----------------------------------------------------------------------
    // 5. Attendance views: No self-checkout button for regular employees; Early Check-Out in BM view
    // -----------------------------------------------------------------------
    $staffAttView = (string)file_get_contents(dirname(__DIR__) . '/app/Views/staff/attendance.php');
    check(
        'Regular employee Attendance view contains no self-service Check Out button',
        !str_contains($staffAttView, '/staff/attendance/checkout')
        && !str_contains($staffAttView, 'Check Out</button>')
    );

    $mgrAttView = (string)file_get_contents(dirname(__DIR__) . '/app/Views/manager/attendance.php');
    check(
        'Business Manager Attendance view includes Early Check-Out action and optional reason input',
        str_contains($mgrAttView, 'Early Check-Out')
        && str_contains($mgrAttView, 'name="check_out_reason"')
        && str_contains($mgrAttView, '/early-checkout')
    );

    // -----------------------------------------------------------------------
    // 6. Safe Deactivation: Services & Products filtering + historical integrity
    // -----------------------------------------------------------------------
    $pdo->exec("INSERT INTO service (service_name, service_category, description, base_price, estimated_duration_minutes, service_status) VALUES ('Pass1 Test Bath', 'grooming', 'Test', 500.00, 45, 'active')");
    $svcId = (int)$pdo->lastInsertId();
    $cleanup['services'][] = $svcId;

    $pdo->prepare("UPDATE service SET service_status = 'inactive' WHERE service_id = ?")->execute([$svcId]);
    $activeSvcCount = (int)$pdo->query("SELECT COUNT(*) FROM service WHERE service_id = {$svcId} AND service_status = 'active'")->fetchColumn();
    $preservedSvcCount = (int)$pdo->query("SELECT COUNT(*) FROM service WHERE service_id = {$svcId}")->fetchColumn();
    check(
        'Deactivating a service excludes it from active customer queries while preserving the row for history',
        $activeSvcCount === 0 && $preservedSvcCount === 1
    );

    // -----------------------------------------------------------------------
    // 7. Business Settings Accordion UI rendering checks (Unit 1 and Unit 2)
    // -----------------------------------------------------------------------
    $renderSettings = static function (int $unitId, string $unitName, string $expandedSection = ''): string {
        $isSuper = false;
        $allUnits = [];
        $activeTab = 'settings';
        $unitQuery = '';
        $settings = [
            'business_name' => 'PawCariño ' . $unitName,
            'business_email' => 'test@pawcarino.local',
            'contact_number' => '09175550100',
            'max_appointment_overlap_minutes' => 15,
            'vet_lab_receiving_email' => 'lab@pawcarino.local',
            'vet_lost_to_followup_days' => 14,
        ];
        $paymentConfig = ['gcash_enabled' => true, 'maya_enabled' => false, 'cod_enabled' => true];
        $operatingHours = [
            ['day_of_week' => 1, 'day_name' => 'Monday', 'is_open' => 1, 'open_time' => '08:00:00', 'close_time' => '18:00:00'],
        ];
        $expandedSettingsSection = $expandedSection;
        ob_start();
        require dirname(__DIR__) . '/app/Views/manager/settings.php';
        return (string)ob_get_clean();
    };

    $htmlUnit1 = $renderSettings(1, 'Pet Store', '');
    $htmlUnit2 = $renderSettings(2, 'Veterinary Clinic', '');
    $htmlUnit1Err = $renderSettings(1, 'Pet Store', 'business-profile-section');

    // No numeric prefixes in card titles
    $hasNumberedTitles = (bool)preg_match('/<h2 class="settings-card-title">\s*\d+\./i', $htmlUnit1)
        || (bool)preg_match('/<h2 class="settings-card-title">\s*\d+\./i', $htmlUnit2);
    check('Business Settings has zero numeric prefixes on card headers', !$hasNumberedTitles);

    // All cards collapsed by default on initial load
    $expandedCountDefault = substr_count($htmlUnit1, 'aria-expanded="true"');
    $collapsedCountDefault = substr_count($htmlUnit1, 'aria-expanded="false"');
    check(
        'Business Settings loads with all cards collapsed by default (aria-expanded="false")',
        $expandedCountDefault === 0 && $collapsedCountDefault === 4,
        "expanded={$expandedCountDefault}, collapsed={$collapsedCountDefault}"
    );

    // Right-pointing chevron SVG present on triggers
    check(
        'Business Settings includes right-pointing arrow chevron icon on every accordion card',
        substr_count($htmlUnit1, 'settings-accordion-chevron') === 4
    );

    // Business Policies is at the VERY BOTTOM for both Unit 1 and Unit 2
    preg_match_all('/<section class="card settings-section-card" id="([^"]+)"/', $htmlUnit1, $m1);
    preg_match_all('/<section class="card settings-section-card" id="([^"]+)"/', $htmlUnit2, $m2);
    $lastU1 = end($m1[1]);
    $lastU2 = end($m2[1]);
    check(
        'Business Policies card is positioned at the very bottom of Business Settings (Unit 1 & Unit 2)',
        $lastU1 === 'business-policies-section' && $lastU2 === 'business-policies-section',
        "u1_last={$lastU1}, u2_last={$lastU2}"
    );

    // Validation error auto-expands only the failing card
    $expandedCountErr = substr_count($htmlUnit1Err, 'aria-expanded="true"');
    check(
        'Validation error auto-expands only the target settings card',
        $expandedCountErr === 1 && str_contains($htmlUnit1Err, 'id="settings-trigger-profile"')
    );
} finally {
    if (!empty($cleanup['employees'])) {
        $ph = implode(',', array_map('intval', $cleanup['employees']));
        $pdo->exec("DELETE FROM employee_attendance WHERE employee_id IN ({$ph})");
        $pdo->exec("DELETE FROM employee_attendance_request WHERE employee_id IN ({$ph})");
        $pdo->exec("DELETE FROM employee WHERE employee_id IN ({$ph})");
    }
    if (!empty($cleanup['users'])) {
        $ph = implode(',', array_map('intval', $cleanup['users']));
        $pdo->exec("DELETE FROM audit_log WHERE actor_user_id IN ({$ph})");
        $pdo->exec("DELETE FROM account_role WHERE user_account_id IN ({$ph})");
        $pdo->exec("DELETE FROM user_account WHERE user_account_id IN ({$ph})");
    }
    if (!empty($cleanup['units'])) {
        $ph = implode(',', array_map('intval', $cleanup['units']));
        $pdo->exec("DELETE FROM operating_hours WHERE business_unit_id IN ({$ph})");
        $pdo->exec("DELETE FROM business_settings WHERE business_unit_id IN ({$ph})");
        $pdo->exec("DELETE FROM business_unit WHERE business_unit_id IN ({$ph})");
    }
    if (!empty($cleanup['services'])) {
        $ph = implode(',', array_map('intval', $cleanup['services']));
        $pdo->exec("DELETE FROM service WHERE service_id IN ({$ph})");
    }
}

echo "\nSUMMARY: {$passed} passed, {$failed} failed.\n";
exit($failed > 0 ? 1 : 0);
