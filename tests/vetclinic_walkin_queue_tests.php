<?php
declare(strict_types=1);

/**
 * Veterinary Clinic (Unit 2) Walk-In Queue & Claim Workflow — Automated Tests
 *
 * Runs against an isolated allowlisted disposable MySQL database (`vetgrpet_test_regression`),
 * initialized cleanly through Migrations 001-049, with fail-closed wipeDb() guard and
 * full teardown verification.
 */

$rootDir = dirname(__DIR__);
require_once $rootDir . '/app/bootstrap.php';
restore_exception_handler();

use App\Services\VetClinicalSettingsService;
use App\Services\VetWalkInQueueService;
use App\Services\VeterinarianClinicalService;

$env = parse_ini_file($rootDir . '/.env', false, INI_SCANNER_RAW);
if ($env === false) {
    fwrite(STDERR, "Failed to parse .env\n");
    exit(1);
}

$host = $env['DB_HOST'] ?? '127.0.0.1';
$port = $env['DB_PORT'] ?? '3310';
$user = $env['DB_USERNAME'] ?? 'root';
$pass = $env['DB_PASSWORD'] ?? '';
$prodDb = (string)($env['DB_DATABASE'] ?? 'vetgrpet_db');
$testDb = ($prodDb === 'vetgrpet_test_regression') ? 'vetgrpet_test_phase2_mysql' : 'vetgrpet_test_regression';

$pdo = new PDO(
    "mysql:host={$host};port={$port};dbname={$testDb};charset=utf8mb4",
    $user,
    $pass,
    [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
    ]
);
$pdo->exec("SET time_zone = '+00:00'");

$passed = 0;
function assertTrue(bool $cond, string $msg): void
{
    global $passed;
    if (!$cond) {
        throw new RuntimeException("ASSERTION FAILED: {$msg}");
    }
    $passed++;
    echo "  [PASS] {$msg}\n";
}

function runSqlFile(PDO $pdo, string $filePath): void
{
    $sql = file_get_contents($filePath);
    if ($sql === false) {
        throw new RuntimeException("Cannot read {$filePath}");
    }
    $sql = preg_replace('/^\s*--.*$/m', '', $sql);
    $statements = array_filter(array_map('trim', explode(";\n", str_replace("\r\n", "\n", $sql) . "\n")));
    foreach ($statements as $stmt) {
        if ($stmt !== '') {
            $pdo->exec($stmt);
        }
    }
}

function wipeDb(PDO $pdo, string $expectedDb, string $prodDb): void
{
    $activeDb = (string)$pdo->query('SELECT DATABASE()')->fetchColumn();
    if ($activeDb !== $expectedDb || $activeDb === $prodDb || $activeDb === 'vetgrpet_db' || $activeDb === '') {
        throw new RuntimeException(
            "REFUSING wipeDb(): active database '{$activeDb}' does not strictly match expected disposable DB '{$expectedDb}' (prod='{$prodDb}')."
        );
    }
    $pdo->exec('SET FOREIGN_KEY_CHECKS = 0');
    $tables = $pdo->query("SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_TYPE = 'BASE TABLE'")->fetchAll(PDO::FETCH_COLUMN);
    foreach ($tables as $t) {
        $pdo->exec("DROP TABLE IF EXISTS `{$t}`");
    }
    $views = $pdo->query("SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_TYPE = 'VIEW'")->fetchAll(PDO::FETCH_COLUMN);
    foreach ($views as $v) {
        $pdo->exec("DROP VIEW IF EXISTS `{$v}`");
    }
    $pdo->exec('SET FOREIGN_KEY_CHECKS = 1');
}

function httpReq(string $baseUrl, string $method, string $path, array &$cookies, array $post = [], array $headers = []): array
{
    $url = $baseUrl . $path;
    $cookieHeader = '';
    if ($cookies !== []) {
        $pairs = [];
        foreach ($cookies as $k => $v) {
            $pairs[] = "{$k}={$v}";
        }
        $cookieHeader = "Cookie: " . implode('; ', $pairs) . "\r\n";
    }
    $hdrLines = $cookieHeader;
    foreach ($headers as $hk => $hv) {
        $hdrLines .= "{$hk}: {$hv}\r\n";
    }
    $opts = [
        'http' => [
            'method' => $method,
            'ignore_errors' => true,
            'follow_location' => 0,
            'timeout' => 15,
        ],
    ];
    if ($method === 'POST') {
        $body = http_build_query($post);
        $hdrLines .= "Content-Type: application/x-www-form-urlencoded\r\n";
        $hdrLines .= "Content-Length: " . strlen($body) . "\r\n";
        $opts['http']['content'] = $body;
    }
    if ($hdrLines !== '') {
        $opts['http']['header'] = $hdrLines;
    }

    $ctx = stream_context_create($opts);
    $body = @file_get_contents($url, false, $ctx);
    $respHeaders = $http_response_header ?? [];
    $status = 0;
    $location = '';
    foreach ($respHeaders as $h) {
        if (preg_match('#^HTTP/\S+\s+(\d{3})#', $h, $m)) {
            $status = (int)$m[1];
        } elseif (stripos($h, 'Set-Cookie:') === 0) {
            $rawCookie = trim(substr($h, 11));
            $parts = explode(';', $rawCookie);
            $kv = explode('=', trim($parts[0]), 2);
            if (count($kv) === 2) {
                $cookies[$kv[0]] = $kv[1];
            }
        } elseif (stripos($h, 'Location:') === 0) {
            $location = trim(substr($h, 9));
        }
    }

    return [
        'status' => $status,
        'location' => $location,
        'body' => $body === false ? '' : $body,
    ];
}

function extractCsrf(string $html): string
{
    if (preg_match('/name="csrf_token"\s+value="([^"]+)"/i', $html, $m)) {
        return $m[1];
    }
    if (preg_match('/value="([^"]+)"\s+name="csrf_token"/i', $html, $m)) {
        return $m[1];
    }
    return '';
}

function loginEmail(string $baseUrl, string $email, string $password): array
{
    $cookies = [];
    $r1 = httpReq($baseUrl, 'GET', '/login', $cookies);
    $csrf = extractCsrf($r1['body']);
    $r2 = httpReq($baseUrl, 'POST', '/login', $cookies, [
        'csrf_token' => $csrf,
        'email' => $email,
        'password' => $password,
    ]);
    assertTrue($r2['status'] === 302, "Logged in {$email} (HTTP {$r2['status']})");
    return $cookies;
}

function createStaffUser(PDO $pdo, string $email, string $password, string $first, string $last, int $unitId, string $position, string $roleName): array
{
    $hash = password_hash($password, PASSWORD_DEFAULT);
    $pdo->prepare("INSERT INTO user_account (email, username, password_hash, account_status, email_verified_at) VALUES (?, ?, ?, 'active', NOW())")
        ->execute([$email, strstr($email, '@', true), $hash]);
    $uid = (int)$pdo->lastInsertId();

    $pdo->prepare("INSERT INTO employee (user_account_id, business_unit_id, first_name, last_name, position, employee_status) VALUES (?, ?, ?, ?, ?, 'active')")
        ->execute([$uid, $unitId, $first, $last, $position]);
    $empId = (int)$pdo->lastInsertId();

    $roleId = (int)$pdo->query("SELECT role_id FROM role WHERE role_name = " . $pdo->quote($roleName) . " LIMIT 1")->fetchColumn();
    if ($roleId <= 0) {
        $pdo->prepare("INSERT INTO role (role_name, description) VALUES (?, ?)")->execute([$roleName, $roleName]);
        $roleId = (int)$pdo->lastInsertId();
    }
    $pdo->prepare("INSERT INTO account_role (user_account_id, role_id, business_unit_id) VALUES (?, ?, ?)")
        ->execute([$uid, $roleId, $unitId]);

    return ['uid' => $uid, 'emp_id' => $empId, 'email' => $email];
}

$serverProc = null;
$serverPort = 18949;
$baseUrl = "http://127.0.0.1:{$serverPort}";

try {
    echo "=== Veterinary Clinic (Unit 2) Walk-In Queue & Claim Workflow Tests ===\n";
    echo "Disposable DB: {$testDb}\n\n";

    // 1. Clean wipe & migrate 001..049
    echo "[1] Applying Migrations 001-049 & verifying 049 rollback/re-apply...\n";
    wipeDb($pdo, $testDb, $prodDb);

    $migDir = $rootDir . '/database/migrations';
    $migFiles = glob($migDir . '/[0-9][0-9][0-9]_*.sql');
    sort($migFiles);
    foreach ($migFiles as $mf) {
        $name = basename($mf);
        runSqlFile($pdo, $mf);
        if ($name === '001_initial_schema.sql') {
            $pdo->exec("INSERT IGNORE INTO business_unit (business_unit_id, business_unit_name) VALUES (1,'Pet Store'),(2,'Veterinary Clinic'),(3,'Grooming Services')");
            $pdo->exec("INSERT IGNORE INTO branch (business_unit_id, branch_name, city, phone) SELECT business_unit_id, CONCAT(business_unit_name,' - Main'), 'Manila', '09170000000' FROM business_unit");
            $pdo->exec("INSERT IGNORE INTO appointment_status (status_name, description, sort_order) VALUES ('Pending','Pending',1),('Confirmed','Confirmed',2),('In Progress','In Progress',3),('Completed','Completed',4),('Cancelled','Cancelled',5),('No-Show','No-Show',6),('Rejected','Rejected',7),('Awaiting Customer Response','Awaiting Customer Response',8)");
            runSqlFile($pdo, $rootDir . '/database/seeders/roles.sql');
        }
    }

    $colCheck = $pdo->query("SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'appointment' AND COLUMN_NAME IN ('is_walk_in', 'walk_in_arrived_at', 'walk_in_claimed_at', 'walk_in_claimed_by_employee_id')")->fetchAll(PDO::FETCH_COLUMN);
    assertTrue(count($colCheck) === 4, 'Migration 049 added all 4 walk-in columns to appointment');

    // Test 049 down + up idempotency
    runSqlFile($pdo, $migDir . '/down/049_vetclinic_walkin_queue.down.sql');
    $colCheckDown = $pdo->query("SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'appointment' AND COLUMN_NAME IN ('is_walk_in', 'walk_in_arrived_at', 'walk_in_claimed_at', 'walk_in_claimed_by_employee_id')")->fetchAll(PDO::FETCH_COLUMN);
    assertTrue(count($colCheckDown) === 0, 'Migration 049 down script cleanly removes all 4 columns');
    runSqlFile($pdo, $migDir . '/049_vetclinic_walkin_queue.sql');
    runSqlFile($pdo, $migDir . '/049_vetclinic_walkin_queue.sql'); // idempotent re-run
    $colCheckUp = $pdo->query("SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'appointment' AND COLUMN_NAME IN ('is_walk_in', 'walk_in_arrived_at', 'walk_in_claimed_at', 'walk_in_claimed_by_employee_id')")->fetchAll(PDO::FETCH_COLUMN);
    assertTrue(count($colCheckUp) === 4, 'Migration 049 re-apply is cleanly idempotent');

    // Seed Unit-2 medical service & staff actors
    $pdo->exec("INSERT IGNORE INTO service (service_name, service_category, description, base_price, estimated_duration_minutes, service_status) VALUES ('General Consultation', 'medical', 'Initial clinical consultation', 500.00, 30, 'active')");
    $consultSvcId = (int)$pdo->query("SELECT service_id FROM service WHERE service_category = 'medical' AND service_status = 'active' LIMIT 1")->fetchColumn();

    $pw = 'TestPass123!';
    $recep = createStaffUser($pdo, 'recep.u2@test.local', $pw, 'Rina', 'Desk', 2, 'Receptionist', 'RECEPTIONIST');
    $nurse = createStaffUser($pdo, 'nurse.u2@test.local', $pw, 'Nora', 'Nurse', 2, 'Veterinary Nurse', 'VETERINARY_NURSE_WORKSPACE');
    $vet = createStaffUser($pdo, 'vet.u2@test.local', $pw, 'Victor', 'Vet', 2, 'Lead Veterinarian', 'VETERINARIAN_WORKSPACE');
    $petStoreStaff = createStaffUser($pdo, 'recep.u1@test.local', $pw, 'Pete', 'Store', 1, 'Receptionist', 'RECEPTIONIST');

    // Ensure Vet role has clinical.records.manage permission for VeterinarianController
    $vetRoleId = (int)$pdo->query("SELECT role_id FROM role WHERE role_name = 'VETERINARIAN_WORKSPACE' LIMIT 1")->fetchColumn();
    $permId = (int)$pdo->query("SELECT permission_id FROM permission WHERE permission_code = 'clinical.records.manage' LIMIT 1")->fetchColumn();
    if ($permId <= 0) {
        $pdo->exec("INSERT INTO permission (permission_code, description) VALUES ('clinical.records.manage', 'Manage clinical records')");
        $permId = (int)$pdo->lastInsertId();
    }
    $pdo->prepare("INSERT IGNORE INTO role_permission (role_id, permission_id) VALUES (?, ?)")->execute([$vetRoleId, $permId]);

    // Approve today's attendance for Unit-2 Receptionist so business actions succeed
    $clinicToday = VetClinicalSettingsService::clinicDateFromUtc(VetClinicalSettingsService::utcNow(), 'Asia/Manila');
    $pdo->prepare(
        "INSERT INTO employee_attendance (
            employee_id, business_unit_id, attendance_date, attendance_status, source,
            request_id, checked_in_at, approved_by_user_id, approved_by_employee_id
         ) VALUES (?, 2, ?, 'free', 'manager_self_confirm', NULL, UTC_TIMESTAMP(), ?, ?)"
    )->execute([$recep['emp_id'], $clinicToday, $recep['uid'], $recep['emp_id']]);

    // Create a registered customer WITH NO PETS
    $pdo->prepare("INSERT INTO user_account (email, username, password_hash, account_status, email_verified_at) VALUES ('nopet.cust@test.local', 'nopet_cust', ?, 'active', NOW())")
        ->execute([password_hash($pw, PASSWORD_DEFAULT)]);
    $custUid = (int)$pdo->lastInsertId();
    $pdo->prepare("INSERT INTO customer (user_account_id, first_name, last_name, phone, customer_status) VALUES (?, 'Clara', 'NoPets', '09170001111', 'active')")
        ->execute([$custUid]);
    $custId = (int)$pdo->lastInsertId();

    // Create a regular scheduled medical appointment for today (control for calendar visibility)
    $confirmedId = (int)$pdo->query("SELECT appointment_status_id FROM appointment_status WHERE status_name = 'Confirmed' LIMIT 1")->fetchColumn();
    $branchId = (int)$pdo->query("SELECT branch_id FROM branch WHERE business_unit_id = 2 LIMIT 1")->fetchColumn();
    $pdo->prepare("INSERT INTO pet (customer_id, pet_name, species, breed, pet_status) VALUES (?, 'ScheduledDog', 'Dog', 'Beagle', 'active')")->execute([$custId]);
    $schedPetId = (int)$pdo->lastInsertId();
    // Separate customer with 0 pets for the unregistered-pet test
    $pdo->prepare("INSERT INTO user_account (email, username, password_hash, account_status, email_verified_at) VALUES ('zero.pets@test.local', 'zero_pets', ?, 'active', NOW())")
        ->execute([password_hash($pw, PASSWORD_DEFAULT)]);
    $zeroCustUid = (int)$pdo->lastInsertId();
    $pdo->prepare("INSERT INTO customer (user_account_id, first_name, last_name, phone, customer_status) VALUES (?, 'Marco', 'ZeroPets', '09179998888', 'active')")
        ->execute([$zeroCustUid]);
    $zeroCustId = (int)$pdo->lastInsertId();

    $pdo->prepare(
        "INSERT INTO appointment (
            business_unit_id, branch_id, customer_id, appointment_status_id, appointment_type,
            is_walk_in, preferred_date, preferred_time, appointment_begin, appointment_end, notes
         ) VALUES (2, ?, ?, ?, 'medical', 0, ?, '10:00:00', ?, ?, 'Scheduled annual exam')"
    )->execute([$branchId, $custId, $confirmedId, $clinicToday, "{$clinicToday} 10:00:00", "{$clinicToday} 10:30:00"]);
    $scheduledApptId = (int)$pdo->lastInsertId();
    $pdo->prepare("INSERT INTO appointment_pet (appointment_id, pet_id) VALUES (?, ?)")->execute([$scheduledApptId, $schedPetId]);
    $schedApId = (int)$pdo->lastInsertId();
    $pdo->prepare("INSERT INTO performed_service (appointment_pet_id, service_id, performed_price, quantity, performed_status, performer_employee_id) VALUES (?, ?, 500.00, 1, 'pending', ?)")
        ->execute([$schedApId, $consultSvcId, $vet['emp_id']]);

    // Boot temporary PHP built-in server pointed at disposable DB
    $phpBin = PHP_BINARY;
    $cmd = sprintf('"%s" -S 127.0.0.1:%d -t "%s" "%s"', $phpBin, $serverPort, $rootDir . '/public', $rootDir . '/public/index.php');
    $procEnv = array_merge($_ENV, [
        'PAWCARINO_TEST_DB' => $testDb,
        'MAIL_DRIVER' => 'null',
        'SystemRoot' => getenv('SystemRoot') ?: 'C:\\Windows',
        'PATH' => getenv('PATH') ?: '',
    ]);
    $descriptors = [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
    $serverProc = proc_open($cmd, $descriptors, $pipes, $rootDir, $procEnv);
    assertTrue(is_resource($serverProc), 'Temporary PHP test server started');

    $ready = false;
    for ($i = 0; $i < 40; $i++) {
        $fp = @fsockopen('127.0.0.1', $serverPort, $errno, $errstr, 0.2);
        if ($fp) {
            fclose($fp);
            $ready = true;
            break;
        }
        usleep(100000);
    }
    assertTrue($ready, "PHP server listening on 127.0.0.1:{$serverPort}");

    // 2. Test 3-Step Walk-in Modal & Creation without date/time fields
    echo "\n[2] Testing 3-Step Walk-In Creation & Auto-Timestamp...\n";
    $recepCookies = loginEmail($baseUrl, $recep['email'], $pw);
    $recPage = httpReq($baseUrl, 'GET', '/vetclinic/receptionist/appointments?tab=walkins', $recepCookies);
    assertTrue($recPage['status'] === 200, 'Receptionist Walk-in Queue tab loads (HTTP 200)');
    assertTrue(!str_contains($recPage['body'], 'name="appointment_date"'), 'Walk-in modal has NO appointment_date input');
    assertTrue(!str_contains($recPage['body'], 'name="appointment_time"'), 'Walk-in modal has NO appointment_time input');
    assertTrue(str_contains($recPage['body'], '3. Reason &amp; Confirm'), 'Walk-in modal collapsed to 3 steps (3. Reason & Confirm)');
    assertTrue(!str_contains($recPage['body'], 'name="walkin_notes"'), 'Walk-in modal omits Additional Receptionist Notes field');
    assertTrue(!str_contains($recPage['body'], 'Queue Placement:'), 'Walk-in summary omits Queue Placement row');
    assertTrue(str_contains($recPage['body'], 'Arrival Time:'), 'Walk-in summary displays live Arrival Time row');

    $csrf = extractCsrf($recPage['body']);
    assertTrue($csrf !== '', 'Extracted CSRF token from Receptionist Appointments page');

    // Submit Walk-in #1 (Guest, no date/time fields)
    $w1Res = httpReq($baseUrl, 'POST', '/vetclinic/receptionist/appointments/walk-in', $recepCookies, [
        'csrf_token' => $csrf,
        'customer_type' => 'guest',
        'guest_name' => 'Elena Guest',
        'guest_phone' => '09171112222',
        'walkin_notes' => 'Very nervous dog',
        'pets' => [
            1 => [
                'name' => 'Bantay',
                'species' => 'Dog',
                'breed' => 'Aspin',
                'chief_complaint' => 'Limping on right front paw since morning',
            ],
        ],
    ]);
    assertTrue($w1Res['status'] === 302 && str_contains($w1Res['location'], 'tab=walkins'), 'Guest walk-in #1 created and redirected to Walk-in Queue');

    // Submit Walk-in #2 (Registered customer with 0 pets -> unregistered pet input)
    $w2Res = httpReq($baseUrl, 'POST', '/vetclinic/receptionist/appointments/walk-in', $recepCookies, [
        'csrf_token' => $csrf,
        'customer_type' => 'registered',
        'customer_id' => (string)$zeroCustId,
        'walkin_notes' => 'First clinic visit',
        'pets' => [
            1 => [
                'pet_id' => '',
                'name' => 'Muning',
                'species' => 'Cat',
                'breed' => 'Puspin',
                'chief_complaint' => 'Sneezing and watery eyes for 2 days',
            ],
        ],
    ]);
    assertTrue($w2Res['status'] === 302 && str_contains($w2Res['location'], 'tab=walkins'), 'Registered customer (0 pets) walk-in #2 created');

    $walkInRows = $pdo->query("SELECT appointment_id, is_walk_in, walk_in_arrived_at, walk_in_claimed_at, preferred_time, appointment_begin, appointment_end FROM appointment WHERE is_walk_in = 1 ORDER BY appointment_id ASC")->fetchAll();
    assertTrue(count($walkInRows) === 2, 'Two walk-in rows persisted with is_walk_in = 1');
    $walkIn1Id = (int)$walkInRows[0]['appointment_id'];
    $walkIn2Id = (int)$walkInRows[1]['appointment_id'];
    assertTrue(!empty($walkInRows[0]['walk_in_arrived_at']) && $walkInRows[0]['walk_in_claimed_at'] === null, 'Walk-in #1 has auto-stamped UTC walk_in_arrived_at and NULL walk_in_claimed_at');
    assertTrue($walkInRows[0]['preferred_time'] === null && $walkInRows[0]['appointment_begin'] === null, 'Unclaimed walk-in #1 has NULL preferred_time and NULL appointment_begin');

    // Verify registered customer's unregistered pet was created under their profile
    $newPetCount = (int)$pdo->query("SELECT COUNT(*) FROM pet WHERE customer_id = {$zeroCustId} AND pet_name = 'Muning'")->fetchColumn();
    assertTrue($newPetCount === 1, 'Unregistered pet "Muning" was created under registered customer profile');

    // Backdate Walk-in #1 arrival by 15 mins so arrival ordering & wait time separation are deterministic
    $earlierUtc = gmdate('Y-m-d H:i:s', time() - 900);
    $pdo->prepare("UPDATE appointment SET walk_in_arrived_at = ? WHERE appointment_id = ?")->execute([$earlierUtc, $walkIn1Id]);

    // 3. Calendar Exclusion Check
    echo "\n[3] Testing Calendar Exclusion for Unclaimed Walk-Ins...\n";
    $recCal = httpReq($baseUrl, 'GET', '/vetclinic/receptionist/appointments?tab=calendar', $recepCookies);
    assertTrue($recCal['status'] === 200, 'Receptionist Calendar tab loads (HTTP 200)');
    assertTrue(str_contains($recCal['body'], 'grooming-appt-block-' . $scheduledApptId), 'Scheduled medical appointment renders on Receptionist Calendar');
    assertTrue(!str_contains($recCal['body'], 'grooming-appt-block-' . $walkIn1Id), 'Unclaimed Walk-in #1 does NOT render on Receptionist Calendar');
    assertTrue(!str_contains($recCal['body'], 'grooming-appt-block-' . $walkIn2Id), 'Unclaimed Walk-in #2 does NOT render on Receptionist Calendar');

    $vetCalData = VeterinarianClinicalService::listAppointments($pdo, $vet['emp_id'], true, ['view' => 'calendar', 'start' => $clinicToday]);
    $vetCalIds = array_map(static fn(array $r): int => (int)$r['appointment_id'], $vetCalData['appointments']);
    assertTrue(in_array($scheduledApptId, $vetCalIds, true), 'Scheduled medical appointment appears in Vet Calendar feed');
    assertTrue(!in_array($walkIn1Id, $vetCalIds, true) && !in_array($walkIn2Id, $vetCalIds, true), 'Unclaimed walk-ins are excluded from Vet Calendar feed');

    // 4. Role Visibility & Auth Checks
    echo "\n[4] Testing Role Visibility & Claim Authorization...\n";
    $recQueue = httpReq($baseUrl, 'GET', '/vetclinic/receptionist/appointments?tab=walkins', $recepCookies);
    assertTrue(str_contains($recQueue['body'], 'Bantay') && str_contains($recQueue['body'], 'Muning'), 'Receptionist sees both waiting walk-ins in Walk-in Queue');
    assertTrue(strpos($recQueue['body'], 'Bantay') < strpos($recQueue['body'], 'Muning'), 'Walk-in Queue ordered by arrival time ascending (longest waiting first)');

    $nurseCookies = loginEmail($baseUrl, $nurse['email'], $pw);
    $nurseQueue = httpReq($baseUrl, 'GET', '/vet/clinical/walk-ins', $nurseCookies);
    assertTrue($nurseQueue['status'] === 200 && str_contains($nurseQueue['body'], 'Bantay') && str_contains($nurseQueue['body'], 'Take Over &amp; Start Consultation'), 'Veterinary Nurse sees waiting walk-ins with Take Over button');

    $vetCookies = loginEmail($baseUrl, $vet['email'], $pw);
    $vetQueue = httpReq($baseUrl, 'GET', '/vetclinic/vet/appointments?view=walkins', $vetCookies);
    assertTrue($vetQueue['status'] === 200 && str_contains($vetQueue['body'], 'Bantay') && str_contains($vetQueue['body'], 'Take Over &amp; Start Consultation'), 'Veterinarian sees waiting walk-ins in Appointments -> Walk-in Queue tab');

    // Receptionist attempting to claim -> 403
    $recepClaim = httpReq($baseUrl, 'POST', "/vet/clinical/walk-ins/{$walkIn1Id}/claim", $recepCookies, ['csrf_token' => $csrf], ['Accept' => 'application/json']);
    assertTrue($recepClaim['status'] === 403, "Receptionist blocked from claiming walk-in (HTTP {$recepClaim['status']})");

    // Unit-1 Pet Store staff attempting to claim -> 403
    $u1Cookies = loginEmail($baseUrl, $petStoreStaff['email'], $pw);
    $u1Page = httpReq($baseUrl, 'GET', '/petstore/receptionist/overview', $u1Cookies);
    $u1Csrf = extractCsrf($u1Page['body']);
    if ($u1Csrf === '') {
        $u1Page = httpReq($baseUrl, 'GET', '/staff/attendance', $u1Cookies);
        $u1Csrf = extractCsrf($u1Page['body']);
    }
    $u1Claim = httpReq($baseUrl, 'POST', "/vet/clinical/walk-ins/{$walkIn1Id}/claim", $u1Cookies, ['csrf_token' => $u1Csrf], ['Accept' => 'application/json']);
    assertTrue($u1Claim['status'] === 403, "Unit-1 Pet Store staff blocked from claiming walk-in (HTTP {$u1Claim['status']})");

    // 5. Nurse Claim + Vet Claim + Timestamp Separation + Duplicate Claim Rejection
    echo "\n[5] Testing Nurse/Vet Claim, Timestamp Separation & Duplicate Claim Rejection...\n";
    $nurseCsrf = extractCsrf($nurseQueue['body']);
    $nurseClaim = httpReq($baseUrl, 'POST', "/vet/clinical/walk-ins/{$walkIn1Id}/claim", $nurseCookies, ['csrf_token' => $nurseCsrf]);
    assertTrue($nurseClaim['status'] === 302 && preg_match('#^/vet/clinical/consultations/(\d+)$#', $nurseClaim['location'], $m1) === 1, "Nurse claim redirects directly to consultation ({$nurseClaim['location']})");
    $mr1Id = (int)$m1[1];

    $w1After = $pdo->query(
        "SELECT a.walk_in_arrived_at, a.walk_in_claimed_at, a.started_at, a.appointment_begin, a.walk_in_claimed_by_employee_id, st.status_name
         FROM appointment a
         JOIN appointment_status st ON st.appointment_status_id = a.appointment_status_id
         WHERE a.appointment_id = {$walkIn1Id}"
    )->fetch();
    assertTrue($w1After['status_name'] === 'In Progress', 'Walk-in #1 transitioned to In Progress on Nurse claim');
    assertTrue(!empty($w1After['walk_in_claimed_at']) && $w1After['walk_in_claimed_at'] !== $w1After['walk_in_arrived_at'], 'Walk-in #1 consultation start time is distinct from earlier arrival time');
    assertTrue((int)$w1After['walk_in_claimed_by_employee_id'] === $nurse['emp_id'], 'Walk-in #1 records claiming Nurse employee_id');
    assertTrue(!empty($w1After['appointment_begin']), 'Walk-in #1 stamped with actual appointment_begin on claim');

    $mr1 = $pdo->query("SELECT medical_record_id, attending_employee_id, chief_complaint, record_status FROM medical_record WHERE medical_record_id = {$mr1Id}")->fetch();
    $enc1 = $pdo->query("SELECT encounter_id, presenting_complaint FROM clinical_encounter WHERE medical_record_id = {$mr1Id}")->fetch();
    assertTrue($mr1 && $mr1['record_status'] === 'IN_PROGRESS' && $mr1['attending_employee_id'] === null, 'Nurse claim created IN_PROGRESS medical_record with unassigned attending vet');
    assertTrue($enc1 && trim((string)($enc1['presenting_complaint'] ?? '')) === '' && str_contains((string)$mr1['chief_complaint'], 'Limping on right front paw'), 'Initial clinical_encounter keeps presenting_complaint blank while medical_record preserves walk-in chief complaint');

    // Duplicate claim attempt by Vet on already-claimed Walk-in #1 -> 409 Conflict (no duplicate MR)
    $vetCsrf = extractCsrf($vetQueue['body']);
    $dupClaim = httpReq($baseUrl, 'POST', "/vet/clinical/walk-ins/{$walkIn1Id}/claim", $vetCookies, ['csrf_token' => $vetCsrf], ['Accept' => 'application/json']);
    assertTrue($dupClaim['status'] === 409, "Second claim attempt on Walk-in #1 rejected with HTTP 409 (got {$dupClaim['status']})");
    $mrCount1 = (int)$pdo->query("SELECT COUNT(*) FROM medical_record WHERE appointment_id = {$walkIn1Id}")->fetchColumn();
    assertTrue($mrCount1 === 1, 'No duplicate medical_record created on concurrent/second claim');

    // Vet claims Walk-in #2 -> attending_employee_id assigned to Vet, appears on Calendar at actual start time
    $vetClaim = httpReq($baseUrl, 'POST', "/vet/clinical/walk-ins/{$walkIn2Id}/claim", $vetCookies, ['csrf_token' => $vetCsrf]);
    assertTrue($vetClaim['status'] === 302 && preg_match('#^/vet/clinical/consultations/(\d+)$#', $vetClaim['location'], $m2) === 1, "Vet claim redirects directly to consultation ({$vetClaim['location']})");
    $mr2Id = (int)$m2[1];
    $mr2 = $pdo->query("SELECT attending_employee_id FROM medical_record WHERE medical_record_id = {$mr2Id}")->fetch();
    assertTrue((int)$mr2['attending_employee_id'] === $vet['emp_id'], 'Vet claim assigns claiming Vet as attending_employee_id');

    // Both walk-ins are now out of the waiting queue and visible on active calendar
    assertTrue(VetWalkInQueueService::countWaitingQueue($pdo) === 0, 'Waiting Walk-in Queue count is 0 after both walk-ins claimed');
    $recCalAfter = httpReq($baseUrl, 'GET', '/vetclinic/receptionist/appointments?tab=calendar', $recepCookies);
    assertTrue(str_contains($recCalAfter['body'], 'grooming-appt-block-' . $walkIn1Id), 'Claimed Walk-in #1 now renders on Receptionist Calendar at actual start time');
    assertTrue(str_contains($recCalAfter['body'], 'grooming-appt-block-' . $walkIn2Id), 'Claimed Walk-in #2 now renders on Receptionist Calendar at actual start time');

    echo "\nALL {$passed} ASSERTIONS PASSED!\n";
} finally {
    if (is_resource($serverProc)) {
        proc_terminate($serverProc);
        proc_close($serverProc);
    }
    wipeDb($pdo, $testDb, $prodDb);
    $remTables = (int)$pdo->query("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE()")->fetchColumn();
    echo "Teardown verified: {$remTables} tables remaining in {$testDb}.\n";
}
