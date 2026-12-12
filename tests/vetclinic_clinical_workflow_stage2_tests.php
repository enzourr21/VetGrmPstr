<?php
declare(strict_types=1);

/**
 * Veterinary Clinic Clinical Workflow — Stage 2 Automated HTTP, RBAC, CSRF & File Download Tests
 *
 * Boots a temporary local PHP server against the allowlisted disposable database
 * (`PAWCARINO_TEST_DB=vetgrpet_test_regression`, initialized cleanly through Migrations 001-048),
 * executes real authenticated HTTP flows across all Unit-2 roles, and cleans up DB + files afterward.
 */

$rootDir = dirname(__DIR__);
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

function countFilesRecursive(string $dir): int {
    if (!is_dir($dir)) return 0;
    $count = 0;
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS));
    foreach ($it as $f) {
        if ($f->isFile()) $count++;
    }
    return $count;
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

final class TestHttpClient
{
    private string $baseUrl;
    private string $cookieFile;
    public string $csrfToken = '';

    public function __construct(string $baseUrl, string $cookieFile)
    {
        $this->baseUrl = rtrim($baseUrl, '/');
        $this->cookieFile = $cookieFile;
    }

    /** @return array{status:int, headers:array<string,string>, body:string, json:?array} */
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
            if (is_array($decoded)) {
                $json = $decoded;
            }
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
        // Refresh CSRF token from an authenticated page
        $this->request('GET', '/profile');
        if ($this->csrfToken === '') {
            $this->request('GET', '/vet/clinical/check-in');
        }
    }
}

$tmpDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'pawcarino_stage2_test_' . bin2hex(random_bytes(4));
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
    $pdo->exec("INSERT IGNORE INTO business_settings (business_unit_id, business_name, business_email, contact_number, cod_enabled, timezone)
                VALUES (2, 'PawCarino Veterinary Clinic', 'vet@pawcarino.local', '09175550200', 0, 'Asia/Manila')");
    assertTrue(count($files) >= 48, "Applied " . count($files) . " migrations (001-048)");

    // Seed users with real bcrypt password
    $pw = 'Stage2Test!2026';
    $hash = password_hash($pw, PASSWORD_DEFAULT);

    $seedStaff = function (string $email, int $unitId, string $first, string $last, string $pos, string $roleName) use ($pdo, $hash): array {
        $pdo->prepare("INSERT INTO user_account (email, password_hash, account_status, email_verified_at) VALUES (?, ?, 'active', UTC_TIMESTAMP())")->execute([$email, $hash]);
        $uid = (int)$pdo->lastInsertId();
        $pdo->prepare("INSERT INTO employee (user_account_id, business_unit_id, first_name, last_name, position, employee_status) VALUES (?, ?, ?, ?, ?, 'active')")->execute([$uid, $unitId, $first, $last, $pos]);
        $eid = (int)$pdo->lastInsertId();
        $rid = (int)$pdo->query("SELECT role_id FROM role WHERE role_name = " . $pdo->quote($roleName) . " LIMIT 1")->fetchColumn();
        $pdo->prepare("INSERT INTO account_role (user_account_id, role_id, business_unit_id) VALUES (?, ?, ?)")->execute([$uid, $rid, $unitId]);
        return ['email' => $email, 'user_id' => $uid, 'emp_id' => $eid];
    };

    $bm = $seedStaff('s2.bm@test.local', 2, 'Clara', 'Manager', 'Business Manager — Veterinary Clinic', 'BUSINESS_MANAGER');
    $recep = $seedStaff('s2.recep@test.local', 2, 'Rosa', 'Front', 'Receptionist', 'RECEPTIONIST');
    $nurse = $seedStaff('s2.nurse@test.local', 2, 'Marco', 'Nurse', 'Veterinary Nurse', 'VETERINARY_NURSE_WORKSPACE');
    $vet = $seedStaff('s2.vet@test.local', 2, 'Elena', 'Reyes', 'Lead Veterinarian', 'VETERINARIAN_WORKSPACE');
    $psStaff = $seedStaff('s2.ps@test.local', 1, 'Ana', 'Cruz', 'Cashier', 'RECEPTIONIST');

    // Customer + 2 pets + multi-pet appointment + legacy 034 record
    $pdo->prepare("INSERT INTO user_account (email, password_hash, account_status, email_verified_at) VALUES ('s2.cust@test.local', ?, 'active', UTC_TIMESTAMP())")->execute([$hash]);
    $custUid = (int)$pdo->lastInsertId();
    $pdo->prepare("INSERT INTO customer (user_account_id, first_name, last_name, phone) VALUES (?, 'Juan', 'Dela Cruz', '09171112222')")->execute([$custUid]);
    $custId = (int)$pdo->lastInsertId();

    $pdo->prepare("INSERT INTO pet (customer_id, pet_name, species, breed, sex) VALUES (?, 'Bantay', 'Dog', 'Aspin', 'male')")->execute([$custId]);
    $petAId = (int)$pdo->lastInsertId();
    $pdo->prepare("INSERT INTO pet (customer_id, pet_name, species, breed, sex) VALUES (?, 'Muning', 'Cat', 'Puspin', 'female')")->execute([$custId]);
    $petBId = (int)$pdo->lastInsertId();

    $vetBranchId = (int)$pdo->query("SELECT branch_id FROM branch WHERE business_unit_id = 2 LIMIT 1")->fetchColumn();
    $completedStatusId = (int)$pdo->query("SELECT appointment_status_id FROM appointment_status WHERE status_name = 'Completed' LIMIT 1")->fetchColumn();
    $pdo->prepare("INSERT INTO appointment (customer_id, business_unit_id, branch_id, appointment_type, preferred_date, appointment_status_id)
                   VALUES (?, 2, ?, 'medical', '2026-12-01', ?)")->execute([$custId, $vetBranchId, $completedStatusId]);
    $apptId = (int)$pdo->lastInsertId();
    $pdo->prepare("INSERT INTO appointment_pet (appointment_id, pet_id) VALUES (?, ?), (?, ?)")->execute([$apptId, $petAId, $apptId, $petBId]);

    // Pre-048 legacy record (0 clinical_encounter rows)
    $pdo->prepare("INSERT INTO medical_record (
        record_number, business_unit_id, pet_id, customer_id, attending_employee_id,
        consultation_date, encounter_started_at, record_status,
        weight_kg, temperature_c, chief_complaint, soap_assessment, created_by_user_id
    ) VALUES ('MR-LEG-034', 2, ?, ?, ?, '2026-10-01', '2026-10-01 01:00:00', 'FINALIZED',
              10.20, 38.5, 'Legacy skin rash', 'Allergic dermatitis', ?)")
        ->execute([$petAId, $custId, $vet['emp_id'], $vet['user_id']]);
    $legacyId = (int)$pdo->lastInsertId();

    // Start temporary PHP built-in server pointed at vetgrpet_test_regression
    $httpPort = 18089;
    $baseUrl = "http://127.0.0.1:{$httpPort}";
    $phpBin = PHP_BINARY;
    $cmd = [$phpBin, '-S', "127.0.0.1:{$httpPort}", '-t', $rootDir . '/public'];
    $procEnv = array_merge($_ENV, getenv(), [
        'PAWCARINO_TEST_DB' => $testDb,
        'PAWCARINO_CLINICAL_REPORT_DIR' => $tmpReportDir,
        'MAIL_DRIVER' => 'null',
        'APP_ENV' => 'local',
    ]);
    $spec = [0 => ['pipe', 'r'], 1 => ['file', $tmpDir . '/server_out.log', 'a'], 2 => ['file', $tmpDir . '/server_err.log', 'a']];
    $serverProc = proc_open($cmd, $spec, $pipes, $rootDir, $procEnv);
    if (!is_resource($serverProc)) {
        throw new RuntimeException('Failed to start temporary PHP test server.');
    }

    // Wait for server socket
    $ready = false;
    for ($i = 0; $i < 40; $i++) {
        $fp = @fsockopen('127.0.0.1', $httpPort, $errno, $errstr, 0.25);
        if ($fp !== false) {
            fclose($fp);
            $ready = true;
            break;
        }
        usleep(100000);
    }
    assertTrue($ready, "Temporary PHP test server started on {$baseUrl}");

    $bmClient = new TestHttpClient($baseUrl, $tmpDir . '/c_bm.txt');
    $recepClient = new TestHttpClient($baseUrl, $tmpDir . '/c_recep.txt');
    $nurseClient = new TestHttpClient($baseUrl, $tmpDir . '/c_nurse.txt');
    $vetClient = new TestHttpClient($baseUrl, $tmpDir . '/c_vet.txt');
    $psClient = new TestHttpClient($baseUrl, $tmpDir . '/c_ps.txt');
    $anonClient = new TestHttpClient($baseUrl, $tmpDir . '/c_anon.txt');

    $bmClient->login($bm['email'], $pw);
    $recepClient->login($recep['email'], $pw);
    $nurseClient->login($nurse['email'], $pw);
    $vetClient->login($vet['email'], $pw);
    $psClient->login($psStaff['email'], $pw);

    $jsonHdr = ['Accept' => 'application/json'];

    echo "\n=== 1. RBAC & CSRF Enforcement ===\n";
    // Missing/invalid CSRF token rejected (419)
    $rCsrf = $bmClient->request('POST', '/vet/clinical/settings', [
        'csrf_token' => 'invalid-token',
        'vet_lab_receiving_email' => 'labs@pawcarino.ph',
        'vet_lost_to_followup_days' => '14',
    ], $jsonHdr);
    assertTrue($rCsrf['status'] === 419, "Invalid CSRF token rejected with HTTP 419");

    // Receptionist blocked from clinic settings (403)
    $rRecepSet = $recepClient->request('GET', '/vet/clinical/settings');
    assertTrue($rRecepSet['status'] === 403, "Receptionist blocked from GET /vet/clinical/settings (403)");
    $rRecepSetPost = $recepClient->request('POST', '/vet/clinical/settings', [
        'csrf_token' => $recepClient->csrfToken,
        'vet_lab_receiving_email' => 'nope@test.local',
        'vet_lost_to_followup_days' => '14',
    ], $jsonHdr);
    assertTrue($rRecepSetPost['status'] === 403, "Receptionist blocked from POST /vet/clinical/settings (403)");

    // Unit-1 Pet Store staff blocked from Unit-2 clinical routes (403)
    $rPsQueue = $psClient->request('GET', '/vet/clinical/pending-followup');
    assertTrue($rPsQueue['status'] === 403, "Unit-1 Pet Store staff blocked from /vet/clinical/pending-followup (403)");
    $rPsLegacy = $psClient->request('GET', "/vet/clinical/consultations/{$legacyId}");
    assertTrue($rPsLegacy['status'] === 403, "Unit-1 Pet Store staff blocked from /vet/clinical/consultations/{id} (403)");

    echo "\n=== 2. Business Manager Settings Update ===\n";
    $rBmGet = $bmClient->request('GET', '/vet/clinical/settings');
    assertTrue($rBmGet['status'] === 200 && str_contains($rBmGet['body'], 'vet_lab_receiving_email'), "Business Manager loads /vet/clinical/settings (200)");
    $rBmPost = $bmClient->request('POST', '/vet/clinical/settings', [
        'csrf_token' => $bmClient->csrfToken,
        'vet_lab_receiving_email' => 'labs@pawcarinovet.ph',
        'vet_lost_to_followup_days' => '14',
    ], $jsonHdr);
    assertTrue($rBmPost['status'] === 200 && !empty($rBmPost['json']['ok']), "Business Manager updated vet_lab_receiving_email & vet_lost_to_followup_days");

    echo "\n=== 3. Receptionist Check-In, Multi-Pet Start & Revisit Linking ===\n";
    $rChk = $recepClient->request('GET', "/vet/clinical/check-in?appointment_id={$apptId}");
    assertTrue($rChk['status'] === 200 && str_contains($rChk['body'], 'Bantay') && str_contains($rChk['body'], 'Muning'), "Check-in page displays both pets on multi-pet appointment");

    $rStartA = $recepClient->request('POST', '/vet/clinical/consultations/start', [
        'csrf_token' => $recepClient->csrfToken,
        'pet_id' => $petAId,
        'appointment_id' => $apptId,
        'encounter_started_at' => '2026-12-01 02:00:00',
    ], $jsonHdr);
    assertTrue($rStartA['status'] === 201 && !empty($rStartA['json']['medical_record_id']), "Receptionist started Consultation A for Pet A");
    $mrAId = (int)$rStartA['json']['medical_record_id'];
    $encA1 = (int)$rStartA['json']['encounter_id'];

    $rStartB = $recepClient->request('POST', '/vet/clinical/consultations/start', [
        'csrf_token' => $recepClient->csrfToken,
        'pet_id' => $petBId,
        'appointment_id' => $apptId,
        'encounter_started_at' => '2026-11-10 02:00:00',
    ], $jsonHdr);
    assertTrue($rStartB['status'] === 201 && !empty($rStartB['json']['medical_record_id']), "Receptionist started independent Consultation B for Pet B");
    $mrBId = (int)$rStartB['json']['medical_record_id'];

    echo "\n=== 4. Nurse Intake (Per-Vital Omission), Vet Exam, Hold, Combined Report & Supersede ===\n";
    // Nurse intake with blank weight & no reason -> 422
    $rIntakeFail = $nurseClient->request('POST', "/vet/clinical/encounters/{$encA1}/intake", [
        'csrf_token' => $nurseClient->csrfToken,
        'intake_status' => 'COMPLETED',
        'temperature_c' => '38.6',
        'heart_rate_bpm' => '96',
        'respiratory_rate_rpm' => '22',
        'intake_completed_at' => '2026-12-01 02:10:00',
    ], $jsonHdr);
    assertTrue($rIntakeFail['status'] === 422 && isset($rIntakeFail['json']['errors']['weight_omitted_reason']), "Nurse COMPLETED intake rejected (422) when weight_kg blank without weight_omitted_reason");

    // Nurse intake succeeds with omitted reason
    $rIntakeOk = $nurseClient->request('POST', "/vet/clinical/encounters/{$encA1}/intake", [
        'csrf_token' => $nurseClient->csrfToken,
        'intake_status' => 'COMPLETED',
        'presenting_complaint' => 'Persistent cough',
        'weight_omitted_reason' => 'Scale recalibrating',
        'temperature_c' => '38.6',
        'heart_rate_bpm' => '96',
        'respiratory_rate_rpm' => '22',
        'intake_completed_at' => '2026-12-01 02:10:00',
    ], $jsonHdr);
    assertTrue($rIntakeOk['status'] === 200 && !empty($rIntakeOk['json']['ok']), "Nurse COMPLETED intake succeeded with weight_omitted_reason");

    // Nurse blocked from Vet Exam (403)
    $rNurseExam = $nurseClient->request('POST', "/vet/clinical/encounters/{$encA1}/exam", [
        'csrf_token' => $nurseClient->csrfToken,
        'vet_exam_findings' => 'Should be forbidden',
    ], $jsonHdr);
    assertTrue($rNurseExam['status'] === 403, "Nurse blocked from POST /vet/clinical/encounters/{id}/exam (403)");

    // Vet saves exam, orders 2 grouped referral tests, holds for lab results
    $rVetExam = $vetClient->request('POST', "/vet/clinical/encounters/{$encA1}/exam", [
        'csrf_token' => $vetClient->csrfToken,
        'vet_exam_findings' => 'Mild tracheal reflex',
        'examined_at' => '2026-12-01 02:20:00',
    ], $jsonHdr);
    assertTrue($rVetExam['status'] === 200, "Vet saved Section 02 exam findings");

    $rOrder1 = $vetClient->request('POST', "/vet/clinical/consultations/{$mrAId}/diagnostics", [
        'csrf_token' => $vetClient->csrfToken,
        'encounter_id' => $encA1,
        'test_name' => 'CBC',
        'test_category' => 'BLOOD_WORK',
        'testing_location' => 'EXTERNAL_REFERRAL',
        'referral_reference_code' => 'REF-S2-01',
        'suggested_facility_name' => 'Metro Lab',
        'suggested_facility_address' => 'QC',
        'prep_instructions' => 'Fast 8h',
        'ordered_at' => '2026-12-01 02:25:00',
    ], $jsonHdr);
    $rOrder2 = $vetClient->request('POST', "/vet/clinical/consultations/{$mrAId}/diagnostics", [
        'csrf_token' => $vetClient->csrfToken,
        'encounter_id' => $encA1,
        'test_name' => 'Chem Panel',
        'test_category' => 'BLOOD_WORK',
        'testing_location' => 'EXTERNAL_REFERRAL',
        'referral_reference_code' => 'REF-S2-01',
        'suggested_facility_name' => 'Metro Lab',
        'suggested_facility_address' => 'QC',
        'prep_instructions' => 'Fast 8h',
        'ordered_at' => '2026-12-01 02:26:00',
    ], $jsonHdr);
    assertTrue($rOrder1['status'] === 201 && $rOrder2['status'] === 201, "Vet ordered 2 grouped referral tests");
    $t1Id = (int)$rOrder1['json']['diagnostic_test_id'];
    $t2Id = (int)$rOrder2['json']['diagnostic_test_id'];

    $rHold = $vetClient->request('POST', "/vet/clinical/consultations/{$mrAId}/hold", [
        'csrf_token' => $vetClient->csrfToken,
    ], $jsonHdr);
    assertTrue($rHold['status'] === 200 && (int)$rHold['json']['locked_encounters'] === 1, "Vet held Consultation A for lab results and locked encounter");

    // Receptionist links a revisit tab
    $rRevEnc = $recepClient->request('POST', "/vet/clinical/consultations/{$mrAId}/encounters", [
        'csrf_token' => $recepClient->csrfToken,
        'encounter_started_at' => '2026-12-03 02:00:00',
    ], $jsonHdr);
    assertTrue($rRevEnc['status'] === 201 && $rRevEnc['json']['encounter_type'] === 'REVISIT', "Receptionist linked REVISIT tab under open Consultation A");

    // Nurse uploads combined PDF report v1, then supersedes with v2
    $pdf1 = $tmpDir . '/lab_v1.pdf';
    $pdf2 = $tmpDir . '/lab_v2.pdf';
    file_put_contents($pdf1, "%PDF-1.4\n% V1 Combined Lab\n%%EOF\n");
    file_put_contents($pdf2, "%PDF-1.4\n% V2 Corrected Lab\n%%EOF\n");

    $rUp1 = $nurseClient->request('POST', "/vet/clinical/consultations/{$mrAId}/reports/upload", [
        'csrf_token' => $nurseClient->csrfToken,
        'test_ids' => [$t1Id, $t2Id],
        'report_series_key' => 's2-cbc-chem',
        'external_facility_name' => 'Metro Lab',
        'uploaded_at' => '2026-12-02 01:00:00',
    ], $jsonHdr, ['field' => 'report_file', 'path' => $pdf1, 'mime' => 'application/pdf', 'name' => 'lab_v1.pdf']);
    assertTrue($rUp1['status'] === 201 && !empty($rUp1['json']['report_file_id']), "Nurse uploaded combined report v1 via HTTP multipart");
    $fileV1Id = (int)$rUp1['json']['report_file_id'];

    $rSup = $nurseClient->request('POST', "/vet/clinical/reports/{$fileV1Id}/supersede", [
        'csrf_token' => $nurseClient->csrfToken,
        'test_ids' => [$t1Id, $t2Id],
        'superseded_reason' => 'Corrected platelet count',
        'uploaded_at' => '2026-12-02 03:00:00',
    ], $jsonHdr, ['field' => 'report_file', 'path' => $pdf2, 'mime' => 'application/pdf', 'name' => 'lab_v2.pdf']);
    assertTrue($rSup['status'] === 201 && (int)$rSup['json']['version_number'] === 2, "Nurse superseded report v1 with v2 via HTTP multipart");
    $fileV2Id = (int)$rSup['json']['report_file_id'];

    echo "\n=== 5. Authorized File Download Endpoint ===\n";
    $dlV2 = $vetClient->request('GET', "/vet/clinical/reports/{$fileV2Id}/download");
    $dlV1 = $nurseClient->request('GET', "/vet/clinical/reports/{$fileV1Id}/download");
    $dlAnon = $anonClient->request('GET', "/vet/clinical/reports/{$fileV2Id}/download");
    $dlPs = $psClient->request('GET', "/vet/clinical/reports/{$fileV2Id}/download");
    assertTrue(
        $dlV2['status'] === 200
        && str_contains($dlV2['headers']['content-type'] ?? '', 'application/pdf')
        && ($dlV2['headers']['x-content-type-options'] ?? '') === 'nosniff'
        && str_contains($dlV2['body'], 'V2 Corrected Lab'),
        "Vet downloaded active report v2 with safe headers"
    );
    assertTrue($dlV1['status'] === 200 && str_contains($dlV1['body'], 'V1 Combined Lab'), "Nurse downloaded historical superseded report v1");
    assertTrue($dlAnon['status'] === 403 && $dlPs['status'] === 403, "Unauthenticated & Unit-1 Pet Store staff blocked from downloading reports (403)");

    echo "\n=== 6. Staggered Interpretation, Inline Confirm, Discharge, Rx Collection, Finalize & Addendum ===\n";
    $rInt1 = $vetClient->request('POST', "/vet/clinical/diagnostics/{$t1Id}/interpret", [
        'csrf_token' => $vetClient->csrfToken,
        'clinical_interpretation' => 'CBC mild leukocytosis',
        'reviewed_at' => '2026-12-03 02:10:00',
    ], $jsonHdr);
    assertTrue($rInt1['status'] === 200, "Vet interpreted test #1 (COMPLETED)");

    $rConf = $vetClient->request('POST', "/vet/clinical/consultations/{$mrAId}/assessment", [
        'csrf_token' => $vetClient->csrfToken,
        'assessment_stage' => 'CONFIRMED',
        'diagnosis_or_assessment' => 'Confirmed viral tracheobronchitis',
        'care_plan' => 'Home rest + doxycycline',
        'recorded_at' => '2026-12-03 02:15:00',
    ], $jsonHdr);
    assertTrue($rConf['status'] === 201, "Inline Confirm Final Diagnosis & Care Plan appended CONFIRMED to Section 03");

    $rDis = $vetClient->request('POST', "/vet/clinical/consultations/{$mrAId}/discharge", [
        'csrf_token' => $vetClient->csrfToken,
        'home_care_instructions' => 'Rest 7 days',
        'warning_signs' => 'Labored breathing',
        'discharge_issued_at' => '2026-12-03 02:20:00',
    ], $jsonHdr);
    $rRx = $vetClient->request('POST', "/vet/clinical/consultations/{$mrAId}/prescriptions", [
        'csrf_token' => $vetClient->csrfToken,
        'medication_name' => 'Doxycycline',
        'dosage' => '100mg',
        'frequency' => 'BID',
        'duration' => '7 days',
        'is_clinic_pickup_only' => '1',
        'instructions' => 'Give with food',
        'issued_at' => '2026-12-03 02:21:00',
    ], $jsonHdr);
    assertTrue($rDis['status'] === 200 && $rRx['status'] === 201, "Vet issued Section 06 discharge instructions & clinic-pickup prescription");
    $rxId = (int)$rRx['json']['prescription_id'];

    // Nurse blocked from Finalize (403)
    $rNurseFin = $nurseClient->request('POST', "/vet/clinical/consultations/{$mrAId}/finalize", [
        'csrf_token' => $nurseClient->csrfToken,
    ], $jsonHdr);
    assertTrue($rNurseFin['status'] === 403, "Nurse blocked from finalizing consultation (403)");

    // Vet finalizes & appends addendum
    $rFin = $vetClient->request('POST', "/vet/clinical/consultations/{$mrAId}/finalize", [
        'csrf_token' => $vetClient->csrfToken,
        'finalized_at' => '2026-12-03 02:25:00',
    ], $jsonHdr);
    $rAdd = $vetClient->request('POST', "/vet/clinical/consultations/{$mrAId}/addendum", [
        'csrf_token' => $vetClient->csrfToken,
        'reason' => 'Late chemistry summary',
        'addendum_notes' => 'Normal hepatic & renal markers',
        'recorded_at' => '2026-12-04 01:00:00',
    ], $jsonHdr);
    assertTrue($rFin['status'] === 200 && $rAdd['status'] === 201, "Vet finalized Consultation A and appended post-finalization addendum");

    // Receptionist updates independent collection_status AFTER finalization
    $rCol = $recepClient->request('POST', "/vet/clinical/prescriptions/{$rxId}/collection", [
        'csrf_token' => $recepClient->csrfToken,
        'collection_status' => 'COLLECTED',
    ], $jsonHdr);
    assertTrue($rCol['status'] === 200, "Receptionist updated prescription collection_status to COLLECTED independently");

    // Render consultation view and check Finalized · Addendum Added + Referral Slip + labs@pawcarinovet.ph
    $rViewA = $vetClient->request('GET', "/vet/clinical/consultations/{$mrAId}");
    assertTrue(
        $rViewA['status'] === 200
        && str_contains($rViewA['body'], 'Finalized · Addendum Added')
        && str_contains($rViewA['body'], 'labs@pawcarinovet.ph')
        && str_contains($rViewA['body'], 'REF-S2-01'),
        "6-section consultation view renders header badge, referral slip with clinic lab email, and addenda"
    );

    echo "\n=== 7. Pending Follow-Up Queue, CLOSED_INCOMPLETE & Vet-only Reopen ===\n";
    $vetClient->request('POST', "/vet/clinical/consultations/{$mrBId}/hold", ['csrf_token' => $vetClient->csrfToken], $jsonHdr);
    $rQueue = $vetClient->request('GET', '/vet/clinical/pending-followup');
    assertTrue($rQueue['status'] === 200 && str_contains($rQueue['body'], 'Muning'), "Pending Follow-Up queue renders overdue Consultation B");

    $rClose = $vetClient->request('POST', "/vet/clinical/consultations/{$mrBId}/close-incomplete", [
        'csrf_token' => $vetClient->csrfToken,
        'closed_incomplete_reason' => 'Owner unreachable for 14+ days',
    ], $jsonHdr);
    $rNurseReopen = $nurseClient->request('POST', "/vet/clinical/consultations/{$mrBId}/reopen", [
        'csrf_token' => $nurseClient->csrfToken,
        'reason' => 'Nurse should not reopen',
    ], $jsonHdr);
    $rVetReopen = $vetClient->request('POST', "/vet/clinical/consultations/{$mrBId}/reopen", [
        'csrf_token' => $vetClient->csrfToken,
        'reason' => 'Owner returned with external lab results',
    ], $jsonHdr);
    assertTrue($rClose['status'] === 200 && $rNurseReopen['status'] === 403 && $rVetReopen['status'] === 200, "CLOSED_INCOMPLETE and Vet-only Reopen verified over HTTP");

    echo "\n=== 8. Legacy 034 Read Rendering ===\n";
    $rLegacy = $vetClient->request('GET', "/vet/clinical/consultations/{$legacyId}");
    assertTrue(
        $rLegacy['status'] === 200
        && str_contains($rLegacy['body'], 'Legacy Pre-048 Consultation Record')
        && str_contains($rLegacy['body'], 'Legacy skin rash'),
        "Pre-048 legacy medical_record renders cleanly with read-only legacy notice"
    );

    echo "\n=== 9. Receptionist Read-Only Policy (Allowed Reads & All 15 Forbidden Clinical Writes) ===\n";
    $rRecReadNew = $recepClient->request('GET', "/vet/clinical/consultations/{$mrAId}");
    $rRecReadLeg = $recepClient->request('GET', "/vet/clinical/consultations/{$legacyId}");
    $rRecDl = $recepClient->request('GET', "/vet/clinical/reports/{$fileV2Id}/download");
    assertTrue($rRecReadNew['status'] === 200 && $rRecReadLeg['status'] === 200, "Receptionist can read both modern and legacy consultation views (200)");
    assertTrue($rRecDl['status'] === 403, "Receptionist blocked from diagnostic report download per VetClinicalAuthService policy (403)");

    $recepForbiddenWrites = [
        ['intake', "/vet/clinical/encounters/{$encA1}/intake", ['intake_status' => 'DRAFT']],
        ['exam', "/vet/clinical/encounters/{$encA1}/exam", ['vet_exam_findings' => 'Denied']],
        ['assessment', "/vet/clinical/consultations/{$mrAId}/assessment", ['assessment_stage' => 'PRELIMINARY', 'diagnosis_or_assessment' => 'Denied']],
        ['treatments', "/vet/clinical/consultations/{$mrAId}/treatments", ['treatment_name' => 'Denied']],
        ['diagnostics', "/vet/clinical/consultations/{$mrAId}/diagnostics", ['test_name' => 'Denied']],
        ['reports/upload', "/vet/clinical/consultations/{$mrAId}/reports/upload", ['test_ids' => [$t1Id]]],
        ['reports/supersede', "/vet/clinical/reports/{$fileV2Id}/supersede", ['superseded_reason' => 'Denied']],
        ['diagnostics/interpret', "/vet/clinical/diagnostics/{$t1Id}/interpret", ['clinical_interpretation' => 'Denied']],
        ['discharge', "/vet/clinical/consultations/{$mrAId}/discharge", ['home_care_instructions' => 'Denied']],
        ['prescriptions', "/vet/clinical/consultations/{$mrAId}/prescriptions", ['medication_name' => 'Denied', 'dosage' => '1', 'frequency' => 'SID', 'duration' => '1d', 'instructions' => 'No']],
        ['hold', "/vet/clinical/consultations/{$mrAId}/hold", []],
        ['finalize', "/vet/clinical/consultations/{$mrAId}/finalize", []],
        ['addendum', "/vet/clinical/consultations/{$mrAId}/addendum", ['reason' => 'Denied']],
        ['close-incomplete', "/vet/clinical/consultations/{$mrBId}/close-incomplete", ['closed_incomplete_reason' => 'Denied']],
        ['reopen', "/vet/clinical/consultations/{$mrBId}/reopen", ['reason' => 'Denied']],
    ];
    foreach ($recepForbiddenWrites as [$label, $path, $payload]) {
        $payload['csrf_token'] = $recepClient->csrfToken;
        $resp = $recepClient->request('POST', $path, $payload, $jsonHdr);
        assertTrue($resp['status'] === 403, "Receptionist blocked (403) on POST {$label}");
    }

    echo "\n=== 10. Post-Finalization Addendum + Late Lab Upload Atomicity ===\n";
    $pdfLate = $tmpDir . '/late_lab.pdf';
    file_put_contents($pdfLate, "%PDF-1.4\n% Late Lab Addendum\n%%EOF\n");

    $dbFilesBefore = (int)$pdo->query("SELECT COUNT(*) FROM diagnostic_report_file")->fetchColumn();
    $diskFilesBefore = countFilesRecursive($tmpReportDir);

    // 10a. Vet Nurse POST /addendum with valid PDF -> 403, zero DB rows & zero files written
    $rNurseAddFile = $nurseClient->request('POST', "/vet/clinical/consultations/{$mrAId}/addendum", [
        'csrf_token' => $nurseClient->csrfToken,
        'reason' => 'Nurse should be blocked before upload',
        'test_ids' => [$t2Id],
    ], $jsonHdr, ['field' => 'report_file', 'path' => $pdfLate, 'mime' => 'application/pdf', 'name' => 'late_lab.pdf']);
    assertTrue(
        $rNurseAddFile['status'] === 403
        && (int)$pdo->query("SELECT COUNT(*) FROM diagnostic_report_file")->fetchColumn() === $dbFilesBefore
        && countFilesRecursive($tmpReportDir) === $diskFilesBefore,
        "Vet Nurse POST /addendum with PDF returns 403 and creates zero DB rows or files on disk"
    );

    // 10b. Vet POST /addendum with valid PDF and empty reason -> 422, zero DB rows & zero files written
    $rVetAddEmpty = $vetClient->request('POST', "/vet/clinical/consultations/{$mrAId}/addendum", [
        'csrf_token' => $vetClient->csrfToken,
        'reason' => '   ',
        'test_ids' => [$t2Id],
    ], $jsonHdr, ['field' => 'report_file', 'path' => $pdfLate, 'mime' => 'application/pdf', 'name' => 'late_lab.pdf']);
    assertTrue(
        $rVetAddEmpty['status'] === 422
        && (int)$pdo->query("SELECT COUNT(*) FROM diagnostic_report_file")->fetchColumn() === $dbFilesBefore
        && countFilesRecursive($tmpReportDir) === $diskFilesBefore,
        "Vet POST /addendum with PDF and empty reason returns 422 and creates zero DB rows or files on disk"
    );

    // 10c. Vet POST /addendum with valid PDF and valid reason -> 201, persists BOTH report and addendum atomically
    $rVetAddOk = $vetClient->request('POST', "/vet/clinical/consultations/{$mrAId}/addendum", [
        'csrf_token' => $vetClient->csrfToken,
        'reason' => 'Late external chemistry report received',
        'addendum_notes' => 'Uploaded late chemistry PDF and verified values',
        'test_ids' => [$t2Id],
        'recorded_at' => '2026-12-04 02:00:00',
    ], $jsonHdr, ['field' => 'report_file', 'path' => $pdfLate, 'mime' => 'application/pdf', 'name' => 'late_lab.pdf']);
    assertTrue(
        $rVetAddOk['status'] === 201
        && !empty($rVetAddOk['json']['report_file_id'])
        && !empty($rVetAddOk['json']['revision_number'])
        && (int)$pdo->query("SELECT COUNT(*) FROM diagnostic_report_file")->fetchColumn() === $dbFilesBefore + 1
        && countFilesRecursive($tmpReportDir) === $diskFilesBefore + 1,
        "Vet POST /addendum with PDF and valid reason returns 201 and atomically persists report + addendum"
    );

    echo "\n=== 11. Protocol-Relative Redirect Rejection ===\n";
    $rRedirSet = $bmClient->request('POST', '/vet/clinical/settings', [
        'csrf_token' => $bmClient->csrfToken,
        'vet_lab_receiving_email' => 'labs@pawcarinovet.ph',
        'vet_lost_to_followup_days' => '14',
        'redirect_to' => '//evil.example/phish',
    ]);
    assertTrue(
        $rRedirSet['status'] === 302 && ($rRedirSet['headers']['location'] ?? '') === '/vet/clinical/settings',
        "Protocol-relative redirect_to=//evil.example rejected on /vet/clinical/settings (fell back to safe internal route)"
    );

    $rRedirClose = $vetClient->request('POST', "/vet/clinical/consultations/{$mrBId}/close-incomplete", [
        'csrf_token' => $vetClient->csrfToken,
        'closed_incomplete_reason' => 'Testing redirect safety',
        'redirect_to' => '//evil.example/phish',
    ]);
    assertTrue(
        $rRedirClose['status'] === 302 && ($rRedirClose['headers']['location'] ?? '') === "/vet/clinical/consultations/{$mrBId}",
        "Protocol-relative redirect_to=//evil.example rejected on /close-incomplete (fell back to safe internal route)"
    );

    echo "\n=== 12. Retired Legacy SOAP Routes, Chief Complaint Carry-Over & Legacy Read Path ===\n";
    // 12a. Unit-2 Vet GET /vetclinic/vet/medical-records/new redirects 302 to /vet/clinical/check-in preserving appointment_id & pet_id
    $rLegNewVet = $vetClient->request('GET', "/vetclinic/vet/medical-records/new?appointment_id={$apptId}&pet_id={$petAId}");
    assertTrue(
        $rLegNewVet['status'] === 302
        && ($rLegNewVet['headers']['location'] ?? '') === "/vet/clinical/check-in?appointment_id={$apptId}&pet_id={$petAId}",
        "Retired GET /vetclinic/vet/medical-records/new redirects Unit-2 Vet (302) to /vet/clinical/check-in preserving query params"
    );

    // 12b. Unit-1 staff & Receptionist still get 403 on retired GET route (auth enforced before redirect)
    $rLegNewU1 = $psClient->request('GET', "/vetclinic/vet/medical-records/new?appointment_id={$apptId}");
    assertTrue($rLegNewU1['status'] === 403, "Unit-1 Pet Store staff receives 403 on retired GET /vetclinic/vet/medical-records/new (got {$rLegNewU1['status']})");

    $rLegNewRecep = $recepClient->request('GET', "/vetclinic/vet/medical-records/new?appointment_id={$apptId}");
    assertTrue($rLegNewRecep['status'] === 403, "Receptionist receives 403 on retired GET /vetclinic/vet/medical-records/new (got {$rLegNewRecep['status']})");

    // 12c. Retired GET /vetclinic/vet/medical-records/{id} redirects 302 to /vet/clinical/consultations/{id}
    $rLegDetailVet = $vetClient->request('GET', "/vetclinic/vet/medical-records/{$mrAId}");
    assertTrue(
        $rLegDetailVet['status'] === 302
        && ($rLegDetailVet['headers']['location'] ?? '') === "/vet/clinical/consultations/{$mrAId}",
        "Retired GET /vetclinic/vet/medical-records/{id} redirects Unit-2 Vet (302) to /vet/clinical/consultations/{id}"
    );

    // 12d. Retired POST /vetclinic/vet/medical-records returns 410 Gone and inserts zero rows
    $mrCountBefore = (int)$pdo->query("SELECT COUNT(*) FROM medical_record")->fetchColumn();
    $rLegPost = $vetClient->request('POST', '/vetclinic/vet/medical-records', [
        'csrf_token' => $vetClient->csrfToken,
        'pet_id' => $petAId,
        'chief_complaint' => 'Should be rejected by retired SOAP route',
    ], $jsonHdr);
    $mrCountAfter = (int)$pdo->query("SELECT COUNT(*) FROM medical_record")->fetchColumn();
    assertTrue(
        $rLegPost['status'] === 410 && $mrCountAfter === $mrCountBefore,
        "Retired POST /vetclinic/vet/medical-records returns 410 Gone and creates zero rows (got HTTP {$rLegPost['status']})"
    );

    // 12e. Starting a consultation from an appointment keeps Section 01 presenting_complaint blank by default
    $ccNotes = json_encode([
        'walk_in' => false,
        'chief_complaint' => 'Persistent coughing for 3 days',
        'pet_complaints' => [['pet_id' => $petAId, 'name' => 'PetA', 'chief_complaint' => 'Persistent coughing for 3 days']],
    ], JSON_UNESCAPED_SLASHES);
    $pdo->prepare("UPDATE appointment SET notes = ? WHERE appointment_id = ?")->execute([$ccNotes, $apptId]);
    $rStartCarry = $vetClient->request('POST', '/vet/clinical/consultations/start', [
        'csrf_token' => $vetClient->csrfToken,
        'pet_id' => $petAId,
        'appointment_id' => $apptId,
    ], $jsonHdr);
    $carryMrId = (int)($rStartCarry['json']['medical_record_id'] ?? 0);
    $carryEncId = (int)($rStartCarry['json']['encounter_id'] ?? 0);
    $carryMrCc = (string)$pdo->query("SELECT COALESCE(chief_complaint, '') FROM medical_record WHERE medical_record_id = {$carryMrId}")->fetchColumn();
    $carryEncCc = (string)$pdo->query("SELECT COALESCE(presenting_complaint, '') FROM clinical_encounter WHERE encounter_id = {$carryEncId}")->fetchColumn();
    assertTrue(
        $rStartCarry['status'] === 201
        && $carryMrCc === 'Persistent coughing for 3 days'
        && $carryEncCc === '',
        "Starting consultation keeps Section 01 presenting_complaint blank by default (chief_complaint preserved on medical_record)"
    );

    // 12f. Pre-048 legacy record (no clinical_encounter rows) still opens cleanly at /vet/clinical/consultations/{id}
    $pdo->prepare(
        "INSERT INTO medical_record (
            record_number, business_unit_id, pet_id, customer_id, attending_employee_id,
            consultation_date, encounter_started_at, chief_complaint, soap_assessment, record_status,
            created_by_user_id, updated_by_user_id
         ) VALUES ('MR-LEG-001', 2, ?, ?, ?, '2026-10-01', '2026-10-01 02:00:00', 'Legacy ear infection', 'Otitis externa', 'FINALIZED', ?, ?)"
    )->execute([$petAId, $custId, $vet['emp_id'], $vet['user_id'], $vet['user_id']]);
    $legacyMrId = (int)$pdo->lastInsertId();
    $rLegRead = $vetClient->request('GET', "/vet/clinical/consultations/{$legacyMrId}");
    assertTrue(
        $rLegRead['status'] === 200 && str_contains($rLegRead['body'], 'MR-LEG-001') && str_contains($rLegRead['body'], 'Legacy ear infection'),
        "Pre-048 legacy medical record opens cleanly (200) at /vet/clinical/consultations/{$legacyMrId}"
    );

    // 12g. /vet/clinical/check-in and /vet/clinical/consultations/{id} render Vet Clinic staff navbar (never Customer Products/Cart or floating vc-subnav)
    $rCheckInNav = $vetClient->request('GET', "/vet/clinical/check-in?appointment_id={$apptId}");
    assertTrue(
        $rCheckInNav['status'] === 200
        && str_contains($rCheckInNav['body'], '/vetclinic/vet/appointments')
        && str_contains($rCheckInNav['body'], '/vet/clinical/pending-followup')
        && !str_contains($rCheckInNav['body'], 'href="/products"')
        && !str_contains($rCheckInNav['body'], 'href="/cart"')
        && !str_contains($rCheckInNav['body'], 'class="vc-subnav"')
        && str_contains($rCheckInNav['body'], 'Change appointment'),
        "/vet/clinical/check-in renders Vet Clinic staff navbar, omits Customer Products/Cart & vc-subnav, and collapses appointment picker"
    );

    $rConsultNav = $vetClient->request('GET', "/vet/clinical/consultations/{$mrAId}");
    assertTrue(
        $rConsultNav['status'] === 200
        && str_contains($rConsultNav['body'], '/vetclinic/vet/medical-records')
        && !str_contains($rConsultNav['body'], 'href="/products"')
        && !str_contains($rConsultNav['body'], 'href="/cart"')
        && !str_contains($rConsultNav['body'], 'class="vc-subnav"'),
        "/vet/clinical/consultations/{id} renders Vet Clinic staff navbar and omits Customer Products/Cart & vc-subnav"
    );

    // =========================================================================
    // 13. Staff Consultation UX Overhaul: Sequential Gating, Batch Diagnostics & Cleanup
    // =========================================================================
    echo "Testing Section 01 cleanup, collapsible gated sections, and Section 05 batch diagnostics...\n";

    // 13a. Consultation HTML on fresh record ($carryMrId) omits Save Draft / Mark Skipped / prep_instructions,
    //      renders collapsible accordions with locked Section 02-04/06 hints, and leaves presenting_complaint blank.
    $rFreshHtml = $vetClient->request('GET', "/vet/clinical/consultations/{$carryMrId}");
    assertTrue(
        $rFreshHtml['status'] === 200
        && !str_contains($rFreshHtml['body'], 'Save Draft')
        && !str_contains($rFreshHtml['body'], 'Mark Skipped')
        && !str_contains($rFreshHtml['body'], 'name="prep_instructions"')
        && !str_contains($rFreshHtml['body'], 'Preparation Instructions')
        && str_contains($rFreshHtml['body'], 'Complete Initial Assessment')
        && str_contains($rFreshHtml['body'], 'disabled aria-disabled="true"')
        && str_contains($rFreshHtml['body'], 'vc-emr-layout')
        && str_contains($rFreshHtml['body'], 'vc-progress-strip')
        && str_contains($rFreshHtml['body'], 'data-vc-diag-builder')
        && str_contains($rFreshHtml['body'], '<textarea id="presenting_complaint" name="presenting_complaint" rows="3" class="vc-no-resize"></textarea>'),
        "Fresh consultation HTML renders 2-column EMR layout & progress strip, omits Save Draft/Mark Skipped/prep_instructions, disables locked sections, and keeps presenting_complaint blank"
    );

    // 13b. Sequential write-gating rejects Section 02 before Section 01, Section 03 before Section 02, and Section 04/06 before Section 03
    $rGate02 = $vetClient->request('POST', "/vet/clinical/encounters/{$carryEncId}/exam", [
        'csrf_token' => $vetClient->csrfToken,
        'vet_exam_findings' => 'Premature exam before Section 01.',
    ], $jsonHdr);
    assertTrue($rGate02['status'] === 422, "Section 02 Vet Exam rejected (422) before Section 01 intake is completed (got {$rGate02['status']})");

    $rGate03 = $vetClient->request('POST', "/vet/clinical/consultations/{$carryMrId}/assessment", [
        'csrf_token' => $vetClient->csrfToken,
        'assessment_stage' => 'PRELIMINARY',
        'diagnosis_or_assessment' => 'Premature assessment',
    ], $jsonHdr);
    assertTrue($rGate03['status'] === 422, "Section 03 Assessment rejected (422) before Section 02 exam is completed (got {$rGate03['status']})");

    $rGate04 = $nurseClient->request('POST', "/vet/clinical/consultations/{$carryMrId}/treatments", [
        'csrf_token' => $nurseClient->csrfToken,
        'treatment_type' => 'MEDICATION',
        'treatment_name' => 'Premature Fluid Therapy',
    ], $jsonHdr);
    assertTrue($rGate04['status'] === 422, "Section 04 Treatment rejected (422) before Section 03 assessment is completed (got {$rGate04['status']})");

    $rGate06Dis = $vetClient->request('POST', "/vet/clinical/consultations/{$carryMrId}/discharge", [
        'csrf_token' => $vetClient->csrfToken,
        'home_care_instructions' => 'Premature discharge instructions',
    ], $jsonHdr);
    assertTrue($rGate06Dis['status'] === 422, "Section 06 Discharge rejected (422) before Section 03 assessment is completed (got {$rGate06Dis['status']})");

    $rGate06Rx = $vetClient->request('POST', "/vet/clinical/consultations/{$carryMrId}/prescriptions", [
        'csrf_token' => $vetClient->csrfToken,
        'medication_name' => 'Premature Rx',
        'dosage' => '1 tab',
        'frequency' => 'BID',
        'duration' => '5 days',
        'instructions' => 'Give with food',
    ], $jsonHdr);
    assertTrue($rGate06Rx['status'] === 422, "Section 06 Prescription rejected (422) before Section 03 assessment is completed (got {$rGate06Rx['status']})");

    // 13c. Section 05 is EXEMPT from sequential locking and supports batch multi-test ordering in one POST
    $rBatchDiag = $vetClient->request('POST', "/vet/clinical/consultations/{$carryMrId}/diagnostics", [
        'csrf_token' => $vetClient->csrfToken,
        'encounter_id' => $carryEncId,
        'tests' => [
            [
                'test_name' => 'Batch In-House CBC',
                'test_category' => 'BLOOD_WORK',
                'testing_location' => 'IN_HOUSE',
            ],
            [
                'test_name' => 'Batch External Chemistry Panel',
                'test_category' => 'BLOOD_WORK',
                'testing_location' => 'EXTERNAL_REFERRAL',
                'referral_reference_code' => 'REF-BATCH-01',
                'suggested_facility_name' => 'Metro Vet Diagnostics',
                'suggested_facility_address' => '123 Makati Ave',
            ],
        ],
    ], $jsonHdr);
    $batchDiagIds = $rBatchDiag['json']['diagnostic_test_ids'] ?? [];
    $batchDbCnt = (int)$pdo->query("SELECT COUNT(*) FROM medical_diagnostic_test WHERE medical_record_id = {$carryMrId}")->fetchColumn();
    assertTrue(
        $rBatchDiag['status'] === 201 && count($batchDiagIds) === 2 && $batchDbCnt === 2,
        "Section 05 exempt from sequential lock and batch-orders 2 tests atomically (HTTP {$rBatchDiag['status']}, count={$batchDbCnt})"
    );

    // 13d. Completing Section 01 -> Section 02 -> Section 03 progressively unlocks Section 04 and Section 06
    $rUnlock01 = $nurseClient->request('POST', "/vet/clinical/encounters/{$carryEncId}/intake", [
        'csrf_token' => $nurseClient->csrfToken,
        'intake_status' => 'COMPLETED',
        'presenting_complaint' => 'Dry cough for 3 days',
        'weight_kg' => '8.2',
        'temperature_c' => '38.6',
        'heart_rate_bpm' => '104',
        'respiratory_rate_rpm' => '26',
    ], $jsonHdr);
    assertTrue($rUnlock01['status'] === 200, "Section 01 intake completed on fresh consultation (HTTP {$rUnlock01['status']})");

    $rUnlock02 = $vetClient->request('POST', "/vet/clinical/encounters/{$carryEncId}/exam", [
        'csrf_token' => $vetClient->csrfToken,
        'vet_exam_findings' => 'Mild tracheal sensitivity; clear lung auscultation.',
    ], $jsonHdr);
    assertTrue($rUnlock02['status'] === 200, "Section 02 Vet Exam succeeds after Section 01 is completed (HTTP {$rUnlock02['status']})");

    $rUnlock03 = $vetClient->request('POST', "/vet/clinical/consultations/{$carryMrId}/assessment", [
        'csrf_token' => $vetClient->csrfToken,
        'assessment_stage' => 'PRELIMINARY',
        'diagnosis_or_assessment' => 'Mild infectious tracheobronchitis',
        'care_plan' => 'Supportive care and cough suppressant.',
    ], $jsonHdr);
    assertTrue($rUnlock03['status'] === 201, "Section 03 Assessment succeeds after Section 02 is completed (HTTP {$rUnlock03['status']})");

    $rUnlock04 = $nurseClient->request('POST', "/vet/clinical/consultations/{$carryMrId}/treatments", [
        'csrf_token' => $nurseClient->csrfToken,
        'treatment_type' => 'MEDICATION',
        'treatment_name' => 'Nebulization Session',
    ], $jsonHdr);
    assertTrue($rUnlock04['status'] === 201, "Section 04 Treatment succeeds after Section 03 is completed (HTTP {$rUnlock04['status']})");

    $rUnlock06 = $vetClient->request('POST', "/vet/clinical/consultations/{$carryMrId}/discharge", [
        'csrf_token' => $vetClient->csrfToken,
        'home_care_instructions' => 'Rest indoors and avoid collar pulling.',
    ], $jsonHdr);
    assertTrue($rUnlock06['status'] === 200, "Section 06 Discharge succeeds after Section 03 is completed (HTTP {$rUnlock06['status']})");

    // =========================================================================
    // 14. Section 04 Multi-Treatment Batch Logging & Section 06 Conditional Quick-Confirm
    // =========================================================================
    echo "Testing Section 04 batch treatment logging & Section 06 conditional Final Diagnosis quick-confirm...\n";

    // 14a. Nurse batch-logs 2 treatments atomically in one POST
    $rBatchTrt = $nurseClient->request('POST', "/vet/clinical/consultations/{$carryMrId}/treatments", [
        'csrf_token' => $nurseClient->csrfToken,
        'encounter_id' => $carryEncId,
        'treatments' => [
            [
                'treatment_type' => 'MEDICATION',
                'treatment_name' => 'Batch SubQ Fluid Therapy',
                'dosage_or_details' => '150 mL LRS',
                'route' => 'SC',
                'owner_consent_logged' => '1',
            ],
            [
                'treatment_type' => 'INJECTION',
                'treatment_name' => 'Batch Maropitant Injection',
                'dosage_or_details' => '0.8 mL',
                'route' => 'SC',
                'batch_lot_number' => 'LOT-2026-88',
            ],
        ],
    ], $jsonHdr);
    $batchTrtIds = $rBatchTrt['json']['treatment_ids'] ?? [];
    assertTrue(
        $rBatchTrt['status'] === 201 && count($batchTrtIds) === 2,
        "Nurse batch-logged 2 Section 04 treatments in one POST (HTTP {$rBatchTrt['status']}, count=" . count($batchTrtIds) . ")"
    );

    // 14b. Nurse can subsequently append another treatment to the same open encounter
    $rAppendTrt = $nurseClient->request('POST', "/vet/clinical/consultations/{$carryMrId}/treatments", [
        'csrf_token' => $nurseClient->csrfToken,
        'encounter_id' => $carryEncId,
        'treatments' => [
            [
                'treatment_type' => 'PROCEDURE',
                'treatment_name' => 'Follow-up Ear Flush',
                'dosage_or_details' => 'Saline rinse',
            ],
        ],
    ], $jsonHdr);
    $trtCountCarry = (int)$pdo->query("SELECT COUNT(*) FROM medical_treatment WHERE medical_record_id = {$carryMrId}")->fetchColumn();
    assertTrue(
        $rAppendTrt['status'] === 201 && $trtCountCarry === 4,
        "Nurse appended additional treatment to open encounter (total treatments={$trtCountCarry})"
    );

    // 14c. Batch atomicity: missing treatment_name on row #2 rejects whole batch (422) and inserts zero rows
    $rBadBatchTrt = $nurseClient->request('POST', "/vet/clinical/consultations/{$carryMrId}/treatments", [
        'csrf_token' => $nurseClient->csrfToken,
        'encounter_id' => $carryEncId,
        'treatments' => [
            ['treatment_type' => 'MEDICATION', 'treatment_name' => 'Should Roll Back'],
            ['treatment_type' => 'MEDICATION', 'treatment_name' => '   '],
        ],
    ], $jsonHdr);
    $trtCountAfterBad = (int)$pdo->query("SELECT COUNT(*) FROM medical_treatment WHERE medical_record_id = {$carryMrId}")->fetchColumn();
    assertTrue(
        $rBadBatchTrt['status'] === 422 && $trtCountAfterBad === 4,
        "Invalid Section 04 batch (blank row #2) rejected with 422 and inserts zero rows"
    );

    // 14d. Receptionist and Unit-1 Pet Store staff still get 403 on Section 04 batch POST
    $rRecepBatchTrt = $recepClient->request('POST', "/vet/clinical/consultations/{$carryMrId}/treatments", [
        'csrf_token' => $recepClient->csrfToken,
        'treatments' => [['treatment_type' => 'MEDICATION', 'treatment_name' => 'Forbidden Recep']],
    ], $jsonHdr);
    $rU1BatchTrt = $psClient->request('POST', "/vet/clinical/consultations/{$carryMrId}/treatments", [
        'csrf_token' => $psClient->csrfToken,
        'treatments' => [['treatment_type' => 'MEDICATION', 'treatment_name' => 'Forbidden Unit1']],
    ], $jsonHdr);
    assertTrue(
        $rRecepBatchTrt['status'] === 403 && $rU1BatchTrt['status'] === 403,
        "Receptionist and Unit-1 staff blocked (403) from Section 04 batch logging"
    );

    // 14e. Section 06 renders quick-confirm when Section 03 is PRELIMINARY, and Section 05 does NOT render it
    $rBeforeConfirm = $vetClient->request('GET', "/vet/clinical/consultations/{$carryMrId}");
    $sec05Start = strpos($rBeforeConfirm['body'], 'id="section-05"');
    $sec06Start = strpos($rBeforeConfirm['body'], 'id="section-06"');
    $sec05Html = ($sec05Start !== false && $sec06Start !== false) ? substr($rBeforeConfirm['body'], $sec05Start, $sec06Start - $sec05Start) : '';
    $sec06Html = ($sec06Start !== false) ? substr($rBeforeConfirm['body'], $sec06Start) : '';
    assertTrue(
        $rBeforeConfirm['status'] === 200
        && !str_contains($sec05Html, 'Confirm Final Diagnosis')
        && str_contains($sec06Html, 'data-vc-sec06-quick-confirm')
        && str_contains($sec06Html, 'Confirm Final Diagnosis &amp; Care Plan')
        && !str_contains($sec06Html, 'data-vc-sec06-confirmed-summary'),
        "Section 05 omits Confirm Final Diagnosis while Section 06 renders quick-confirm form for PRELIMINARY assessment"
    );

    // 14f. Submitting CONFIRMED assessment appends to Section 03 and switches Section 06 to read-only confirmed summary
    $rSec06Confirm = $vetClient->request('POST', "/vet/clinical/consultations/{$carryMrId}/assessment", [
        'csrf_token' => $vetClient->csrfToken,
        'encounter_id' => $carryEncId,
        'assessment_stage' => 'CONFIRMED',
        'diagnosis_or_assessment' => 'Confirmed canine infectious tracheobronchitis',
        'care_plan' => 'Continue cough suppressant for 5 days and rest indoors.',
    ], $jsonHdr);
    assertTrue($rSec06Confirm['status'] === 201, "Section 06 quick-confirm appends CONFIRMED entry to Section 03 (HTTP {$rSec06Confirm['status']})");

    $rAfterConfirm = $vetClient->request('GET', "/vet/clinical/consultations/{$carryMrId}");
    $sec06AfterStart = strpos($rAfterConfirm['body'], 'id="section-06"');
    $sec06AfterHtml = ($sec06AfterStart !== false) ? substr($rAfterConfirm['body'], $sec06AfterStart) : '';
    assertTrue(
        $rAfterConfirm['status'] === 200
        && str_contains($sec06AfterHtml, 'data-vc-sec06-confirmed-summary')
        && str_contains($sec06AfterHtml, 'Confirmed canine infectious tracheobronchitis')
        && !str_contains($sec06AfterHtml, 'data-vc-sec06-quick-confirm'),
        "After confirmation, Section 06 renders compact read-only Confirmed Diagnosis summary instead of editable quick-confirm form"
    );

    // =========================================================================
    // 15. Section 06 Prescriptions Modal CRUD & Discharge Guidance Cleanup
    // =========================================================================
    echo "Testing Section 06 multi-medication CRUD, finalization lock, RBAC & discharge cleanup...\n";

    // 15a. Section 06 HTML renders + Add Medication & modal, omits Strength / Follow-Up Instructions / Revisit required, keeps Recommended Follow-Up Date & required Special Instructions
    assertTrue(
        str_contains($rAfterConfirm['body'], '+ Add Medication')
        && str_contains($rAfterConfirm['body'], 'id="vc-rx-modal"')
        && str_contains($rAfterConfirm['body'], 'Special Instructions *')
        && str_contains($rAfterConfirm['body'], 'name="recommended_follow_up_date"')
        && !str_contains($rAfterConfirm['body'], 'name="strength"')
        && !str_contains($rAfterConfirm['body'], 'name="follow_up_instructions"')
        && !str_contains($rAfterConfirm['body'], 'name="revisit_required"'),
        "Section 06 HTML renders + Add Medication modal, omits Strength/Follow-Up Instructions/Revisit required, and keeps Recommended Follow-Up Date"
    );

    // 15b. Vet adds 2 medications to the same open consultation
    $rAddRx1 = $vetClient->request('POST', "/vet/clinical/consultations/{$carryMrId}/prescriptions", [
        'csrf_token' => $vetClient->csrfToken,
        'medication_name' => 'Amoxicillin-Clavulanate',
        'quantity' => '14 tablets',
        'route' => 'Oral (PO)',
        'dosage' => '1 tablet',
        'frequency' => 'BID',
        'duration' => '7 days',
        'instructions' => 'Give with meals.',
        'is_clinic_pickup_only' => '1',
    ], $jsonHdr);
    $rAddRx2 = $vetClient->request('POST', "/vet/clinical/consultations/{$carryMrId}/prescriptions", [
        'csrf_token' => $vetClient->csrfToken,
        'medication_name' => 'Tobramycin Eye Drops',
        'quantity' => '1 bottle',
        'route' => 'Ophthalmic',
        'dosage' => '1 drop',
        'frequency' => 'TID',
        'duration' => '5 days',
        'instructions' => 'Apply to affected eye.',
    ], $jsonHdr);
    $cRx1Id = (int)($rAddRx1['json']['prescription_id'] ?? 0);
    $cRx2Id = (int)($rAddRx2['json']['prescription_id'] ?? 0);
    assertTrue(
        $rAddRx1['status'] === 201 && $rAddRx2['status'] === 201 && $cRx1Id > 0 && $cRx2Id > 0,
        "Vet added 2 medications to open consultation (rx1={$cRx1Id}, rx2={$cRx2Id})"
    );

    // 15c. Vet edits medication #1 (dosage, quantity, instructions)
    $rEditRx1 = $vetClient->request('POST', "/vet/clinical/consultations/{$carryMrId}/prescriptions/{$cRx1Id}/update", [
        'csrf_token' => $vetClient->csrfToken,
        'medication_name' => 'Amoxicillin-Clavulanate',
        'quantity' => '20 tablets',
        'route' => 'Oral (PO)',
        'dosage' => '1.5 tablets',
        'frequency' => 'BID',
        'duration' => '10 days',
        'instructions' => 'Give with food and complete full 10-day course.',
        'is_clinic_pickup_only' => '1',
    ], $jsonHdr);
    $rx1Row = $pdo->query("SELECT quantity, dosage, duration, instructions FROM medical_prescription WHERE prescription_id = {$cRx1Id}")->fetch();
    assertTrue(
        $rEditRx1['status'] === 200
        && $rx1Row['quantity'] === '20 tablets'
        && $rx1Row['dosage'] === '1.5 tablets'
        && str_contains((string)$rx1Row['instructions'], '10-day course'),
        "Vet updated medication #1 quantity, dosage, and special instructions (HTTP {$rEditRx1['status']})"
    );

    // 15d. Receptionist, Vet Nurse, and Unit-1 Pet Store staff receive 403 on edit & delete
    $rNurseEditRx = $nurseClient->request('POST', "/vet/clinical/consultations/{$carryMrId}/prescriptions/{$cRx1Id}/update", [
        'csrf_token' => $nurseClient->csrfToken,
        'medication_name' => 'Hacked',
        'dosage' => '1', 'frequency' => 'OD', 'duration' => '1d', 'instructions' => 'No',
    ], $jsonHdr);
    $rRecepDelRx = $recepClient->request('POST', "/vet/clinical/consultations/{$carryMrId}/prescriptions/{$cRx2Id}/delete", [
        'csrf_token' => $recepClient->csrfToken,
    ], $jsonHdr);
    $rU1DelRx = $psClient->request('POST', "/vet/clinical/consultations/{$carryMrId}/prescriptions/{$cRx2Id}/delete", [
        'csrf_token' => $psClient->csrfToken,
    ], $jsonHdr);
    assertTrue(
        $rNurseEditRx['status'] === 403 && $rRecepDelRx['status'] === 403 && $rU1DelRx['status'] === 403,
        "Nurse, Receptionist, and Unit-1 staff blocked (403) from editing/deleting prescriptions"
    );

    // 15e. Vet deletes medication #2 while open
    $rDelRx2 = $vetClient->request('POST', "/vet/clinical/consultations/{$carryMrId}/prescriptions/{$cRx2Id}/delete", [
        'csrf_token' => $vetClient->csrfToken,
    ], $jsonHdr);
    $rx2Exists = (int)$pdo->query("SELECT COUNT(*) FROM medical_prescription WHERE prescription_id = {$cRx2Id}")->fetchColumn();
    assertTrue(
        $rDelRx2['status'] === 200 && $rx2Exists === 0,
        "Vet deleted medication #2 while consultation is open (HTTP {$rDelRx2['status']}, exists={$rx2Exists})"
    );

    // 15f. Finalizing consultation locks adding, editing, and deleting medications (409)
    $rFinCarry = $vetClient->request('POST', "/vet/clinical/consultations/{$carryMrId}/finalize", [
        'csrf_token' => $vetClient->csrfToken,
    ], $jsonHdr);
    assertTrue($rFinCarry['status'] === 200, "Finalized consultation to verify prescription finalization lock");

    $rPostFinAdd = $vetClient->request('POST', "/vet/clinical/consultations/{$carryMrId}/prescriptions", [
        'csrf_token' => $vetClient->csrfToken,
        'medication_name' => 'Late Med',
        'quantity' => '5', 'route' => 'Oral (PO)', 'dosage' => '1', 'frequency' => 'OD', 'duration' => '5d', 'instructions' => 'Late',
    ], $jsonHdr);
    $rPostFinEdit = $vetClient->request('POST', "/vet/clinical/consultations/{$carryMrId}/prescriptions/{$cRx1Id}/update", [
        'csrf_token' => $vetClient->csrfToken,
        'medication_name' => 'Late Edit',
        'quantity' => '5', 'route' => 'Oral (PO)', 'dosage' => '1', 'frequency' => 'OD', 'duration' => '5d', 'instructions' => 'Late',
    ], $jsonHdr);
    $rPostFinDel = $vetClient->request('POST', "/vet/clinical/consultations/{$carryMrId}/prescriptions/{$cRx1Id}/delete", [
        'csrf_token' => $vetClient->csrfToken,
    ], $jsonHdr);
    assertTrue(
        $rPostFinAdd['status'] === 409 && $rPostFinEdit['status'] === 409 && $rPostFinDel['status'] === 409,
        "Adding, editing, and deleting prescriptions rejected (409) after finalization"
    );

    echo "\nALL STAGE 2 HTTP, RBAC, CSRF, ATOMICITY & FILE DOWNLOAD TESTS PASSED ({$passed} assertions)!\n";
} finally {
    echo "Cleaning up test server, disposable DB, and isolated temp report storage...\n";
    if (is_resource($serverProc)) {
        proc_terminate($serverProc);
        proc_close($serverProc);
    }
    wipeDb($pdo, $testDb, $prodDb);
    rrmdir($tmpDir);
}
