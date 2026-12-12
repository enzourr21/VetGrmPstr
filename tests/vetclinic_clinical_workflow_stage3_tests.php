<?php
declare(strict_types=1);

/**
 * Veterinary Clinic Clinical Workflow — Stage 3 Automated Customer View,
 * Gated Report Download & Digital Rx/Discharge Export Tests.
 *
 * Uses fail-closed wipeDb() guard and isolated PAWCARINO_CLINICAL_REPORT_DIR temp storage.
 */

$rootDir = dirname(__DIR__);
require_once $rootDir . '/app/bootstrap.php';
restore_exception_handler();

use App\Services\VetClinicalWorkflowService;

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
function assertTrue(bool $cond, string $msg): void {
    global $passed;
    if (!$cond) {
        throw new RuntimeException("ASSERTION FAILED: {$msg}");
    }
    $passed++;
    echo "  [PASS] {$msg}\n";
}

function runSqlFile(PDO $pdo, string $filePath): void {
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

function wipeDb(PDO $pdo, string $expectedDb, string $prodDb): void {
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

function rrmdir(string $dir): void {
    if (!is_dir($dir)) return;
    $items = scandir($dir);
    if ($items === false) return;
    foreach ($items as $item) {
        if ($item === '.' || $item === '..') continue;
        $p = $dir . DIRECTORY_SEPARATOR . $item;
        is_dir($p) ? rrmdir($p) : @unlink($p);
    }
    @rmdir($dir);
}

final class Stage3HttpClient
{
    private string $baseUrl;
    private string $cookieFile;
    public string $csrfToken = '';

    public function __construct(string $baseUrl, string $cookieFile)
    {
        $this->baseUrl = rtrim($baseUrl, '/');
        $this->cookieFile = $cookieFile;
    }

    public function request(string $method, string $path, array $fields = [], array $headers = [], ?array $fileUpload = null): array
    {
        $ch = curl_init($this->baseUrl . $path);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_HEADER, true);
        curl_setopt($ch, CURLOPT_FOLLOWLOCATION, false);
        curl_setopt($ch, CURLOPT_COOKIEJAR, $this->cookieFile);
        curl_setopt($ch, CURLOPT_COOKIEFILE, $this->cookieFile);
        curl_setopt($ch, CURLOPT_TIMEOUT, 15);

        $hdrList = [];
        foreach ($headers as $k => $v) {
            $hdrList[] = "{$k}: {$v}";
        }
        if ($method === 'POST') {
            curl_setopt($ch, CURLOPT_POST, true);
            if ($fileUpload !== null) {
                $postFields = [];
                foreach ($fields as $k => $v) {
                    if (is_array($v)) {
                        foreach ($v as $idx => $item) {
                            $postFields["{$k}[{$idx}]"] = (string)$item;
                        }
                    } else {
                        $postFields[$k] = (string)$v;
                    }
                }
                $postFields[$fileUpload['field']] = new CURLFile($fileUpload['path'], $fileUpload['mime'], $fileUpload['name']);
                curl_setopt($ch, CURLOPT_POSTFIELDS, $postFields);
            } else {
                curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query($fields));
            }
        }
        if ($hdrList !== []) {
            curl_setopt($ch, CURLOPT_HTTPHEADER, $hdrList);
        }

        $raw = curl_exec($ch);
        if ($raw === false) {
            $err = curl_error($ch);
            curl_close($ch);
            throw new RuntimeException("cURL error on {$method} {$path}: {$err}");
        }
        $status = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $headerSize = (int)curl_getinfo($ch, CURLINFO_HEADER_SIZE);
        curl_close($ch);

        $rawHeaders = substr($raw, 0, $headerSize);
        $body = substr($raw, $headerSize);

        $parsedHeaders = [];
        foreach (explode("\r\n", $rawHeaders) as $line) {
            if (str_contains($line, ':')) {
                [$hk, $hv] = explode(':', $line, 2);
                $parsedHeaders[strtolower(trim($hk))] = trim($hv);
            }
        }
        if (preg_match('/name="csrf_token"\s+value="([^"]+)"/', $body, $m)) {
            $this->csrfToken = $m[1];
        }
        $json = null;
        if (isset($parsedHeaders['content-type']) && str_contains(strtolower($parsedHeaders['content-type']), 'application/json')) {
            $decoded = json_decode($body, true);
            if (is_array($decoded)) $json = $decoded;
        }
        return ['status' => $status, 'headers' => $parsedHeaders, 'body' => $body, 'json' => $json];
    }

    public function login(string $email, string $password): void
    {
        $this->request('GET', '/login');
        $res = $this->request('POST', '/login', [
            'csrf_token' => $this->csrfToken,
            'email' => $email,
            'password' => $password,
        ]);
        if ($res['status'] !== 302) {
            throw new RuntimeException("Login failed for {$email} (HTTP {$res['status']})");
        }
        $this->request('GET', '/profile');
    }
}

$tmpDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'pawcarino_stage3_test_' . bin2hex(random_bytes(4));
$tmpReportDir = $tmpDir . DIRECTORY_SEPARATOR . 'clinical_reports';
@mkdir($tmpReportDir, 0770, true);
$serverProc = null;

try {
    echo "=== 0. Initialize disposable DB ({$testDb}) through Migrations 001-048 ===\n";
    wipeDb($pdo, $testDb, $prodDb);
    $pdo->exec("CREATE TABLE schema_migrations (filename VARCHAR(255) NOT NULL PRIMARY KEY, applied_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    $files = glob($rootDir . '/database/migrations/[0-9][0-9][0-9]_*.sql');
    sort($files);
    foreach ($files as $file) {
        $name = basename($file);
        runSqlFile($pdo, $file);
        $pdo->prepare("INSERT INTO schema_migrations (filename) VALUES (?)")->execute([$name]);
        if ($name === '001_initial_schema.sql') {
            $pdo->exec("INSERT IGNORE INTO business_unit (business_unit_id, business_unit_name) VALUES (1,'Pet Store'),(2,'Veterinary Clinic'),(3,'Grooming Services')");
            $pdo->exec("INSERT IGNORE INTO branch (business_unit_id, branch_name, city, phone) SELECT business_unit_id, CONCAT(business_unit_name,' - Main'), 'Manila', '09170000000' FROM business_unit");
            $pdo->exec("INSERT IGNORE INTO appointment_status (status_name, description, sort_order) VALUES ('Pending','Pending',1),('Confirmed','Confirmed',2),('In Progress','In Progress',3),('Completed','Completed',4),('Cancelled','Cancelled',5)");
            runSqlFile($pdo, $rootDir . '/database/seeders/roles.sql');
            runSqlFile($pdo, $rootDir . '/database/seeders/permissions.sql');
        }
    }
    $pdo->exec("INSERT INTO business_settings (business_unit_id, business_name, business_email, contact_number, cod_enabled, timezone, vet_lab_receiving_email, vet_lost_to_followup_days)
                VALUES (2, 'PawCarino Veterinary Clinic', 'vet@pawcarino.local', '09175550200', 0, 'Asia/Manila', 'labs@pawcarinovet.ph', 14)
                ON DUPLICATE KEY UPDATE
                  business_name = VALUES(business_name),
                  vet_lab_receiving_email = VALUES(vet_lab_receiving_email),
                  vet_lost_to_followup_days = VALUES(vet_lost_to_followup_days)");
    assertTrue(count($files) >= 48, "Applied " . count($files) . " migrations (001-048)");

    $pw = 'Stage3Test!2026';
    $hash = password_hash($pw, PASSWORD_DEFAULT);

    // Seed Vet, Nurse, Unit-1 Pet Store Staff, Customer A, Customer B
    $seedStaff = function (string $email, int $unitId, string $first, string $last, string $pos, string $roleName) use ($pdo, $hash): array {
        $pdo->prepare("INSERT INTO user_account (email, password_hash, account_status, email_verified_at) VALUES (?, ?, 'active', UTC_TIMESTAMP())")->execute([$email, $hash]);
        $uid = (int)$pdo->lastInsertId();
        $pdo->prepare("INSERT INTO employee (user_account_id, business_unit_id, first_name, last_name, position, employee_status) VALUES (?, ?, ?, ?, ?, 'active')")->execute([$uid, $unitId, $first, $last, $pos]);
        $eid = (int)$pdo->lastInsertId();
        $rid = (int)$pdo->query("SELECT role_id FROM role WHERE role_name = " . $pdo->quote($roleName) . " LIMIT 1")->fetchColumn();
        $pdo->prepare("INSERT INTO account_role (user_account_id, role_id, business_unit_id) VALUES (?, ?, ?)")->execute([$uid, $rid, $unitId]);
        return ['email' => $email, 'user_id' => $uid, 'emp_id' => $eid];
    };

    $vet = $seedStaff('s3.vet@test.local', 2, 'Elena', 'Reyes', 'Lead Veterinarian', 'VETERINARIAN_WORKSPACE');
    $nurse = $seedStaff('s3.nurse@test.local', 2, 'Marco', 'Nurse', 'Veterinary Nurse', 'VETERINARY_NURSE_WORKSPACE');
    $psStaff = $seedStaff('s3.ps@test.local', 1, 'Ana', 'Cruz', 'Cashier', 'RECEPTIONIST');

    $pdo->prepare("INSERT INTO user_account (email, password_hash, account_status, email_verified_at) VALUES ('s3.custA@test.local', ?, 'active', UTC_TIMESTAMP()), ('s3.custB@test.local', ?, 'active', UTC_TIMESTAMP())")->execute([$hash, $hash]);
    $custAUid = (int)$pdo->query("SELECT user_account_id FROM user_account WHERE email='s3.custA@test.local'")->fetchColumn();
    $custBUid = (int)$pdo->query("SELECT user_account_id FROM user_account WHERE email='s3.custB@test.local'")->fetchColumn();

    $pdo->prepare("INSERT INTO customer (user_account_id, first_name, last_name, phone) VALUES (?, 'Juan', 'Dela Cruz', '09171112222')")->execute([$custAUid]);
    $custAId = (int)$pdo->lastInsertId();
    $pdo->prepare("INSERT INTO customer (user_account_id, first_name, last_name, phone) VALUES (?, 'Maria', 'Clara', '09173334444')")->execute([$custBUid]);
    $custBId = (int)$pdo->lastInsertId();

    $pdo->prepare("INSERT INTO pet (customer_id, pet_name, species, breed, sex) VALUES (?, 'Bantay', 'Dog', 'Aspin', 'male')")->execute([$custAId]);
    $petAId = (int)$pdo->lastInsertId();

    // Unpaid appointment + invoice to verify billing independence for Customer A
    $vetBranchId = (int)$pdo->query("SELECT branch_id FROM branch WHERE business_unit_id = 2 LIMIT 1")->fetchColumn();
    $compStatusId = (int)$pdo->query("SELECT appointment_status_id FROM appointment_status WHERE status_name = 'Completed' LIMIT 1")->fetchColumn();
    $pdo->prepare("INSERT INTO appointment (customer_id, business_unit_id, branch_id, appointment_type, preferred_date, appointment_status_id)
                   VALUES (?, 2, ?, 'medical', '2026-12-01', ?)")->execute([$custAId, $vetBranchId, $compStatusId]);
    $apptId = (int)$pdo->lastInsertId();
    $pdo->prepare("INSERT INTO appointment_pet (appointment_id, pet_id) VALUES (?, ?)")->execute([$apptId, $petAId]);
    $pdo->prepare("INSERT INTO service_invoice (appointment_id, total_amount, invoice_status) VALUES (?, 2500.00, 'issued')")->execute([$apptId]);

    // Legacy 034 record for Customer A
    $pdo->prepare("INSERT INTO medical_record (
        record_number, business_unit_id, pet_id, customer_id, attending_employee_id,
        consultation_date, encounter_started_at, record_status,
        weight_kg, temperature_c, chief_complaint, soap_assessment, created_by_user_id
    ) VALUES ('MR-S3-LEG', 2, ?, ?, ?, '2026-10-01', '2026-10-01 01:00:00', 'FINALIZED',
              11.00, 38.5, 'Legacy itching', 'Mild flea allergy', ?)")
        ->execute([$petAId, $custAId, $vet['emp_id'], $vet['user_id']]);
    $legacyId = (int)$pdo->lastInsertId();

    echo "\n=== 1. Stage 2 Carry-In Regression: PHP upload error (UPLOAD_ERR_INI_SIZE) on addendum ===\n";
    $revBefore = (int)$pdo->query("SELECT COUNT(*) FROM medical_record_revision WHERE medical_record_id = {$legacyId}")->fetchColumn();
    $rErrUpload = VetClinicalWorkflowService::addPostFinalizationAddendum(
        $pdo,
        $legacyId,
        ['reason' => 'Attempt with oversized file', 'test_ids' => [1]],
        $vet['user_id'],
        $vet['emp_id'],
        ['tmp_name' => '', 'name' => 'huge.pdf', 'size' => 0, 'error' => UPLOAD_ERR_INI_SIZE]
    );
    $revAfter = (int)$pdo->query("SELECT COUNT(*) FROM medical_record_revision WHERE medical_record_id = {$legacyId}")->fetchColumn();
    assertTrue(
        !$rErrUpload['ok'] && $rErrUpload['code'] === 422 && $revBefore === $revAfter,
        "UPLOAD_ERR_INI_SIZE (empty tmp_name) returns 422 and does NOT silently create an addendum"
    );

    // Start temporary PHP server
    $httpPort = 18090;
    $baseUrl = "http://127.0.0.1:{$httpPort}";
    $cmd = [PHP_BINARY, '-S', "127.0.0.1:{$httpPort}", '-t', $rootDir . '/public'];
    $procEnv = array_merge($_ENV, getenv(), [
        'PAWCARINO_TEST_DB' => $testDb,
        'PAWCARINO_CLINICAL_REPORT_DIR' => $tmpReportDir,
        'MAIL_DRIVER' => 'null',
        'APP_ENV' => 'local',
    ]);
    $spec = [0 => ['pipe', 'r'], 1 => ['file', $tmpDir . '/s_out.log', 'a'], 2 => ['file', $tmpDir . '/s_err.log', 'a']];
    $serverProc = proc_open($cmd, $spec, $pipes, $rootDir, $procEnv);
    $ready = false;
    for ($i = 0; $i < 40; $i++) {
        $fp = @fsockopen('127.0.0.1', $httpPort, $errno, $errstr, 0.25);
        if ($fp !== false) { fclose($fp); $ready = true; break; }
        usleep(100000);
    }
    assertTrue($ready, "Temporary PHP test server started on {$baseUrl}");

    $vetClient = new Stage3HttpClient($baseUrl, $tmpDir . '/c_vet.txt');
    $nurseClient = new Stage3HttpClient($baseUrl, $tmpDir . '/c_nurse.txt');
    $psClient = new Stage3HttpClient($baseUrl, $tmpDir . '/c_ps.txt');
    $custAClient = new Stage3HttpClient($baseUrl, $tmpDir . '/c_custA.txt');
    $custBClient = new Stage3HttpClient($baseUrl, $tmpDir . '/c_custB.txt');
    $anonClient = new Stage3HttpClient($baseUrl, $tmpDir . '/c_anon.txt');

    $vetClient->login($vet['email'], $pw);
    $nurseClient->login($nurse['email'], $pw);
    $psClient->login($psStaff['email'], $pw);
    $custAClient->login('s3.custA@test.local', $pw);
    $custBClient->login('s3.custB@test.local', $pw);
    $jsonHdr = ['Accept' => 'application/json'];

    // Create Consultation C (Draft/unissued) + 2 encounters (same-day return) + external referral test + v1 & v2 reports
    $rStart = $vetClient->request('POST', '/vet/clinical/consultations/start', [
        'csrf_token' => $vetClient->csrfToken,
        'pet_id' => $petAId,
        'appointment_id' => $apptId,
        'attending_employee_id' => $vet['emp_id'],
        'encounter_started_at' => '2026-12-01 02:15:00',
    ], $jsonHdr);
    $mrId = (int)$rStart['json']['medical_record_id'];
    $enc1Id = (int)$rStart['json']['encounter_id'];

    // Complete intake on enc1 and add a DRAFT same-day return enc2 (DRAFT should be hidden from customer!)
    $nurseClient->request('POST', "/vet/clinical/encounters/{$enc1Id}/intake", [
        'csrf_token' => $nurseClient->csrfToken,
        'intake_status' => 'COMPLETED',
        'presenting_complaint' => 'Coughing',
        'weight_kg' => '12.50',
        'temperature_c' => '38.7',
        'heart_rate_bpm' => '95',
        'respiratory_rate_rpm' => '24',
        'intake_completed_at' => '2026-12-01 02:20:00',
    ], $jsonHdr);

    $rEnc2 = $nurseClient->request('POST', "/vet/clinical/consultations/{$mrId}/encounters", [
        'csrf_token' => $nurseClient->csrfToken,
        'encounter_started_at' => '2026-12-01 08:30:00',
    ], $jsonHdr);
    $enc2Id = (int)$rEnc2['json']['encounter_id'];

    // Save DRAFT intake text + non-empty Vet Exam on enc2 to test DRAFT masking in customer view
    $nurseClient->request('POST', "/vet/clinical/encounters/{$enc2Id}/intake", [
        'csrf_token' => $nurseClient->csrfToken,
        'intake_status' => 'DRAFT',
        'presenting_complaint' => 'DRAFT_ONLY_SECRET_INTAKE_TEXT',
        'weight_kg' => '12.90',
    ], $jsonHdr);
    $vetClient->request('POST', "/vet/clinical/encounters/{$enc2Id}/exam", [
        'csrf_token' => $vetClient->csrfToken,
        'vet_exam_findings' => 'Visible afternoon vet exam findings',
        'examined_at' => '2026-12-01 08:45:00',
    ], $jsonHdr);

    // Order external referral test
    $rOrd = $vetClient->request('POST', "/vet/clinical/consultations/{$mrId}/diagnostics", [
        'csrf_token' => $vetClient->csrfToken,
        'encounter_id' => $enc1Id,
        'test_name' => 'CBC Panel',
        'test_category' => 'BLOOD_WORK',
        'testing_location' => 'EXTERNAL_REFERRAL',
        'referral_reference_code' => 'REF-S3-99',
        'suggested_facility_name' => 'Metro Vet Diagnostics',
        'suggested_facility_address' => '123 Katipunan',
        'prep_instructions' => 'Fast 8 hours',
        'ordered_at' => '2026-12-01 02:30:00',
    ], $jsonHdr);
    $testId = (int)$rOrd['json']['diagnostic_test_id'];

    // Upload v1 and supersede with v2 (test is now RESULTS_SUBMITTED, NOT yet COMPLETED)
    $pdf1 = $tmpDir . '/s3_v1.pdf';
    $pdf2 = $tmpDir . '/s3_v2.pdf';
    file_put_contents($pdf1, "%PDF-1.4\n% S3 Report V1\n%%EOF\n");
    file_put_contents($pdf2, "%PDF-1.4\n% S3 Report V2\n%%EOF\n");

    $rUp1 = $nurseClient->request('POST', "/vet/clinical/consultations/{$mrId}/reports/upload", [
        'csrf_token' => $nurseClient->csrfToken,
        'test_ids' => [$testId],
        'report_series_key' => 's3-cbc',
        'uploaded_at' => '2026-12-01 05:00:00',
    ], $jsonHdr, ['field' => 'report_file', 'path' => $pdf1, 'mime' => 'application/pdf', 'name' => 's3_v1.pdf']);
    $fileV1Id = (int)$rUp1['json']['report_file_id'];

    $rSup = $nurseClient->request('POST', "/vet/clinical/reports/{$fileV1Id}/supersede", [
        'csrf_token' => $nurseClient->csrfToken,
        'test_ids' => [$testId],
        'superseded_reason' => 'Internal staff correction note',
        'uploaded_at' => '2026-12-01 06:00:00',
    ], $jsonHdr, ['field' => 'report_file', 'path' => $pdf2, 'mime' => 'application/pdf', 'name' => 's3_v2.pdf']);
    $fileV2Id = (int)$rSup['json']['report_file_id'];

    echo "\n=== 2. Customer Consultation View, Empty-Section Omission, DRAFT Masking & Isolation ===\n";
    $rHistA = $custAClient->request('GET', "/pets/{$petAId}/consultations");
    $rViewA = $custAClient->request('GET', "/customer/consultations/{$mrId}?encounter_id={$enc1Id}");
    $rViewAEnc2 = $custAClient->request('GET', "/customer/consultations/{$mrId}?encounter_id={$enc2Id}");
    assertTrue($rHistA['status'] === 200 && str_contains($rHistA['body'], 'Bantay'), "Customer A loads pet consultation history (200)");
    assertTrue(
        $rViewA['status'] === 200
        && str_contains($rViewA['body'], 'id="section-01"')
        && str_contains($rViewA['body'], 'id="section-05"')
        && !str_contains($rViewA['body'], 'id="section-04"') // empty treatments omitted!
        && !str_contains($rViewA['body'], 'id="section-06"') // empty discharge/Rx omitted!
        && !str_contains($rViewA['body'], '+ New Visit Tab') // no + tab button!
        && !str_contains($rViewA['body'], 'Internal staff correction note'), // superseded_reason hidden!
        "Customer A consultation view omits empty sections, hides + tab button, and hides staff-only superseded_reason"
    );
    assertTrue(
        $rViewAEnc2['status'] === 200
        && str_contains($rViewAEnc2['body'], 'Visible afternoon vet exam findings')
        && !str_contains($rViewAEnc2['body'], 'DRAFT_ONLY_SECRET_INTAKE_TEXT')
        && !str_contains($rViewAEnc2['body'], 'id="section-01"'),
        "DRAFT intake with non-empty Vet Exam displays Section 02 exam findings while completely omitting DRAFT intake text"
    );

    // Non-owner Customer B receives normalized 404 (matching non-existent IDs to prevent enumeration)
    $rHistB = $custBClient->request('GET', "/pets/{$petAId}/consultations");
    $rHistMissing = $custBClient->request('GET', '/pets/999999/consultations');
    $rViewB = $custBClient->request('GET', "/customer/consultations/{$mrId}");
    $rViewMissing = $custBClient->request('GET', '/customer/consultations/999999');
    $rDlB = $custBClient->request('GET', "/vet/clinical/reports/{$fileV2Id}/download");
    $rDlMissing = $custBClient->request('GET', '/vet/clinical/reports/999999/download');
    $rAnonView = $anonClient->request('GET', "/customer/consultations/{$mrId}");
    $rAnonDl = $anonClient->request('GET', "/vet/clinical/reports/{$fileV2Id}/download");
    assertTrue(
        $rHistB['status'] === 404 && $rHistMissing['status'] === 404
        && $rViewB['status'] === 404 && $rViewMissing['status'] === 404
        && $rDlB['status'] === 404 && $rDlMissing['status'] === 404,
        "Customer B receives normalized 404 matching non-existent IDs on pet history, consultation view, and report download"
    );
    assertTrue($rAnonView['status'] === 302 && $rAnonDl['status'] === 403, "Unauthenticated visitor redirected (302) on consultation view and blocked (403) on report download");

    // Pre-048 legacy record renders cleanly for Customer A
    $rLegA = $custAClient->request('GET', "/customer/consultations/{$legacyId}");
    assertTrue($rLegA['status'] === 200 && str_contains($rLegA['body'], 'Legacy itching') && str_contains($rLegA['body'], 'Mild flea allergy'), "Pre-048 legacy record renders cleanly for Customer A");

    echo "\n=== 3. Section 05 Customer Gating (Referral Slip Always Visible; Files/Interp Gated on COMPLETED) ===\n";
    assertTrue(
        str_contains($rViewA['body'], 'REF-S3-99')
        && str_contains($rViewA['body'], 'Metro Vet Diagnostics')
        && str_contains($rViewA['body'], 'labs@pawcarinovet.ph')
        && !str_contains($rViewA['body'], "/vet/clinical/reports/{$fileV2Id}/download"),
        "While RESULTS_SUBMITTED, Digital Referral Slip is visible to Customer A while report download link is hidden"
    );
    $rDlBefore = $custAClient->request('GET', "/vet/clinical/reports/{$fileV2Id}/download");
    assertTrue($rDlBefore['status'] === 403, "Customer A gets 403 downloading report before Vet COMPLETED interpretation");

    // Vet interprets test -> COMPLETED
    $vetClient->request('POST', "/vet/clinical/diagnostics/{$testId}/interpret", [
        'csrf_token' => $vetClient->csrfToken,
        'clinical_interpretation' => 'Mildly elevated WBC, benign viral response',
        'reviewed_at' => '2026-12-01 07:00:00',
    ], $jsonHdr);

    $rViewAfterInterp = $custAClient->request('GET', "/customer/consultations/{$mrId}");
    $rDlV2After = $custAClient->request('GET', "/vet/clinical/reports/{$fileV2Id}/download");
    $rDlV1After = $custAClient->request('GET', "/vet/clinical/reports/{$fileV1Id}/download");
    assertTrue(
        str_contains($rViewAfterInterp['body'], 'Mildly elevated WBC, benign viral response')
        && str_contains($rViewAfterInterp['body'], "/vet/clinical/reports/{$fileV2Id}/download")
        && !str_contains($rViewAfterInterp['body'], "/vet/clinical/reports/{$fileV1Id}/download"),
        "After COMPLETED, Customer A sees clinical_interpretation and active v2 download link (never superseded v1)"
    );
    assertTrue(
        $rDlV2After['status'] === 200
        && str_contains($rDlV2After['headers']['content-type'] ?? '', 'application/pdf')
        && ($rDlV2After['headers']['x-content-type-options'] ?? '') === 'nosniff'
        && str_contains($rDlV2After['headers']['cache-control'] ?? '', 'no-store')
        && str_contains($rDlV2After['body'], 'S3 Report V2'),
        "Customer A downloads active v2 PDF (200) with safe headers"
    );
    assertTrue($rDlV1After['status'] === 403, "Customer A still gets 403 on superseded v1 PDF even after COMPLETED");

    echo "\n=== 4. Digital Rx & Discharge Instructions Export ===\n";
    // Draft/unissued consultation blocked (403) for Customer A on both discharge-summary and digital-rx/download
    $rDisDraft = $custAClient->request('GET', "/customer/consultations/{$mrId}/discharge-summary");
    $rPdfDraft = $custAClient->request('GET', "/customer/consultations/{$mrId}/digital-rx/download");
    assertTrue(
        $rDisDraft['status'] === 403 && $rPdfDraft['status'] === 403,
        "Unissued/draft consultation blocked (403) on customer discharge-summary and digital-rx/download"
    );

    // Open consultation with ONLY a DISCONTINUED or COMPLETED prescription (no discharge instructions) must still be denied (403)
    $rStoppedRx = $vetClient->request('POST', "/vet/clinical/consultations/{$mrId}/prescriptions", [
        'csrf_token' => $vetClient->csrfToken,
        'medication_name' => 'StoppedMed',
        'dosage' => '50mg',
        'frequency' => 'SID',
        'duration' => '3 days',
        'instructions' => 'Do not administer',
        'issued_at' => '2026-12-01 07:05:00',
    ], $jsonHdr);
    $stoppedRxId = (int)$rStoppedRx['json']['prescription_id'];
    $pdo->prepare("UPDATE medical_prescription SET rx_status = 'DISCONTINUED' WHERE prescription_id = ?")->execute([$stoppedRxId]);
    $rDisOnlyDisc = $custAClient->request('GET', "/customer/consultations/{$mrId}/discharge-summary");
    $pdo->prepare("UPDATE medical_prescription SET rx_status = 'COMPLETED' WHERE prescription_id = ?")->execute([$stoppedRxId]);
    $rDisOnlyComp = $custAClient->request('GET', "/customer/consultations/{$mrId}/discharge-summary");
    $pdo->prepare("UPDATE medical_prescription SET rx_status = 'DISCONTINUED' WHERE prescription_id = ?")->execute([$stoppedRxId]);
    assertTrue(
        $rDisOnlyDisc['status'] === 403 && $rDisOnlyComp['status'] === 403,
        "Open consultation with only DISCONTINUED or COMPLETED prescription (no discharge) is denied (403) on discharge-summary"
    );
    $rViewOnlyDisc = $custAClient->request('GET', "/customer/consultations/{$mrId}");
    assertTrue(
        $rViewOnlyDisc['status'] === 200
        && !str_contains($rViewOnlyDisc['body'], 'id="section-06"')
        && !str_contains($rViewOnlyDisc['body'], 'StoppedMed'),
        "Section 06 is completely omitted on consultation view when no discharge instructions and only DISCONTINUED Rx exist"
    );

    // Vet records Clinical Assessment, saves discharge, issues clinic-pickup-only ACTIVE Rx, and finalizes (despite unpaid invoice!)
    $vetClient->request('POST', "/vet/clinical/consultations/{$mrId}/assessment", [
        'csrf_token' => $vetClient->csrfToken,
        'encounter_id' => $enc1Id,
        'assessment_stage' => 'CONFIRMED',
        'diagnosis_or_assessment' => 'Mild upper respiratory infection',
        'care_plan' => 'Supportive home care and 7-day oral doxycycline',
        'recorded_at' => '2026-12-01 07:08:00',
    ], $jsonHdr);
    $vetClient->request('POST', "/vet/clinical/consultations/{$mrId}/discharge", [
        'csrf_token' => $vetClient->csrfToken,
        'home_care_instructions' => 'Rest indoors for 5 days',
        'warning_signs' => 'Seek immediate care if labored breathing occurs',
        'follow_up_instructions' => 'Recheck in 1 week',
        'recommended_follow_up_date' => '2026-12-08',
        'revisit_required' => '1',
        'discharge_issued_at' => '2026-12-01 07:10:00',
    ], $jsonHdr);
    $vetClient->request('POST', "/vet/clinical/consultations/{$mrId}/prescriptions", [
        'csrf_token' => $vetClient->csrfToken,
        'medication_name' => 'Doxycycline',
        'strength' => '100mg',
        'dosage' => '1 tablet',
        'frequency' => 'BID',
        'duration' => '7 days',
        'is_clinic_pickup_only' => '1',
        'instructions' => 'Administer with meals',
        'issued_at' => '2026-12-01 07:15:00',
    ], $jsonHdr);
    $vetClient->request('POST', "/vet/clinical/consultations/{$mrId}/finalize", [
        'csrf_token' => $vetClient->csrfToken,
        'finalized_at' => '2026-12-01 07:20:00',
    ], $jsonHdr);

    $rDisA = $custAClient->request('GET', "/customer/consultations/{$mrId}/discharge-summary");
    $rDisB = $custBClient->request('GET', "/customer/consultations/{$mrId}/discharge-summary");
    $rDisMissing = $custBClient->request('GET', '/customer/consultations/999999/discharge-summary');
    $rDisVet = $vetClient->request('GET', "/vet/clinical/consultations/{$mrId}/discharge-summary");
    assertTrue(
        $rDisA['status'] === 200
        && ($rDisA['headers']['x-content-type-options'] ?? '') === 'nosniff'
        && str_contains($rDisA['headers']['cache-control'] ?? '', 'no-store')
        && str_contains($rDisA['body'], 'PawCarino Veterinary Clinic')
        && str_contains($rDisA['body'], 'Elena Reyes')
        && str_contains($rDisA['body'], 'Doxycycline')
        && !str_contains($rDisA['body'], 'StoppedMed')
        && str_contains($rDisA['body'], 'Clinic Pickup Only')
        && str_contains($rDisA['body'], 'Rest indoors for 5 days'),
        "Customer A loads Digital Rx & Discharge sheet (200) with ACTIVE Rx, Clinic Pickup Only badge, and DISCONTINUED Rx omitted"
    );
    $rViewAFinal = $custAClient->request('GET', "/customer/consultations/{$mrId}");
    preg_match_all('/class="vc-acc-trigger"[^>]*aria-expanded="(true|false)"/s', $rViewAFinal['body'], $accMatches);
    $accStates = $accMatches[1] ?? [];
    $allAccordionsCollapsed = count($accStates) >= 3 && !in_array('true', $accStates, true);
    assertTrue(
        $rViewAFinal['status'] === 200
        && str_contains($rViewAFinal['body'], 'Clinical Assessment')
        && str_contains($rViewAFinal['body'], 'Mild upper respiratory infection')
        && !str_contains($rViewAFinal['body'], 'Consultation Summary')
        && str_contains($rViewAFinal['body'], 'Medical Documents')
        && $allAccordionsCollapsed
        && str_contains($rViewAFinal['body'], 'id="vc-open-digital-rx-btn"')
        && str_contains($rViewAFinal['body'], 'id="vc-digital-rx-modal"')
        && str_contains($rViewAFinal['body'], "/customer/consultations/{$mrId}/digital-rx/download")
        && !str_contains($rViewAFinal['body'], 'window.print')
        && !str_contains($rViewAFinal['body'], 'Print / Save')
        && str_contains($rViewAFinal['body'], 'Doxycycline')
        && !str_contains($rViewAFinal['body'], 'StoppedMed'),
        "Customer A consultation view renders Clinical Assessment, collapsed Medical Documents accordions, Digital Rx modal (no Print button), ACTIVE Rx, and omits DISCONTINUED Rx"
    );

    // Digital Rx PDF download endpoint (mock PDF stream with strict auth, 404 normalization, and headers)
    $rPdfA = $custAClient->request('GET', "/customer/consultations/{$mrId}/digital-rx/download");
    $rPdfB = $custBClient->request('GET', "/customer/consultations/{$mrId}/digital-rx/download");
    $rPdfMissing = $custBClient->request('GET', '/customer/consultations/999999/digital-rx/download');
    $rPdfAnon = $anonClient->request('GET', "/customer/consultations/{$mrId}/digital-rx/download");
    assertTrue(
        $rPdfA['status'] === 200
        && str_contains(strtolower($rPdfA['headers']['content-type'] ?? ''), 'application/pdf')
        && str_contains(strtolower($rPdfA['headers']['content-disposition'] ?? ''), 'attachment')
        && ($rPdfA['headers']['x-content-type-options'] ?? '') === 'nosniff'
        && str_contains(strtolower($rPdfA['headers']['cache-control'] ?? ''), 'no-store')
        && str_starts_with($rPdfA['body'], '%PDF-'),
        "Customer A downloads Digital Rx PDF (200, application/pdf, attachment, nosniff, no-store, %PDF- payload) even with unpaid invoice"
    );
    assertTrue(
        $rPdfB['status'] === 404 && $rPdfMissing['status'] === 404,
        "Customer B receives normalized 404 matching non-existent ID on digital-rx/download"
    );
    assertTrue(
        $rPdfAnon['status'] === 302,
        "Unauthenticated visitor is redirected (302) on digital-rx/download"
    );
    assertTrue(
        $rDisB['status'] === 404 && $rDisMissing['status'] === 404,
        "Customer B receives normalized 404 matching non-existent ID on Customer A's discharge-summary"
    );
    assertTrue($rDisVet['status'] === 200 && str_contains($rDisVet['body'], 'Doxycycline'), "Unit-2 Vet can also open printable discharge-summary for handoff (200)");

    echo "\n=== 5. Auth-Before-Lookup & Customer/Staff Discharge Route Boundaries ===\n";
    $rPsProbe = $psClient->request('GET', '/vet/clinical/consultations/999999/discharge-summary');
    assertTrue($rPsProbe['status'] === 403, "Unit-1 Pet Store staff receives 403 (not 404) on non-existent /vet/clinical/consultations/999999/discharge-summary");

    $rCustOnStaffRoute = $custAClient->request('GET', "/vet/clinical/consultations/{$mrId}/discharge-summary");
    assertTrue($rCustOnStaffRoute['status'] === 403, "Customer A receives 403 on staff route /vet/clinical/consultations/{id}/discharge-summary");

    echo "\nALL STAGE 3 CUSTOMER VIEW, GATED DOWNLOAD & DIGITAL RX/DISCHARGE TESTS PASSED ({$passed} assertions)!\n";
} finally {
    echo "Cleaning up test server, disposable DB, and isolated temp report storage...\n";
    if (is_resource($serverProc)) {
        proc_terminate($serverProc);
        proc_close($serverProc);
    }
    wipeDb($pdo, $testDb, $prodDb);
    rrmdir($tmpDir);
}
