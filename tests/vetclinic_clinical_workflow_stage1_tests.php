<?php
declare(strict_types=1);

/**
 * Veterinary Clinic Clinical Workflow — Stage 1 Automated Service Tests
 *
 * Runs against an isolated disposable MySQL database (`vetgrpet_test_rollback`)
 * initialized cleanly through Migrations 001-048, using a temporary private storage
 * directory, and cleans up both DB tables and temp files afterward.
 */

require_once dirname(__DIR__) . '/app/bootstrap.php';
restore_exception_handler();

use App\Services\DiagnosticReportStorageService;
use App\Services\VetClinicalAuthService;
use App\Services\VetClinicalSettingsService;
use App\Services\VetClinicalWorkflowService;

$env = parse_ini_file(dirname(__DIR__) . '/.env', false, INI_SCANNER_RAW);
if ($env === false) {
    fwrite(STDERR, "Failed to parse .env\n");
    exit(1);
}

$host = $env['DB_HOST'] ?? '127.0.0.1';
$port = $env['DB_PORT'] ?? '3310';
$user = $env['DB_USERNAME'] ?? 'root';
$pass = $env['DB_PASSWORD'] ?? '';
$testDb = 'vetgrpet_test_rollback';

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

$tmpRoot = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'pawcarino_stage1_test_' . bin2hex(random_bytes(4));
$tmpStorageDir = $tmpRoot . DIRECTORY_SEPARATOR . 'reports';
$tmpUploadDir = $tmpRoot . DIRECTORY_SEPARATOR . 'uploads';
@mkdir($tmpStorageDir, 0770, true);
@mkdir($tmpUploadDir, 0770, true);
$storage = new DiagnosticReportStorageService($tmpStorageDir);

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

function wipeDb(PDO $pdo): void {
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

function makeFakePdf(string $dir, string $name, string $body = 'Lab Report Data'): array {
    $path = $dir . DIRECTORY_SEPARATOR . uniqid('up_', true) . '_' . $name;
    file_put_contents($path, "%PDF-1.4\n% {$body}\n%%EOF\n");
    return [
        'tmp_name' => $path,
        'name' => $name,
        'size' => filesize($path),
        'error' => UPLOAD_ERR_OK,
    ];
}

try {
    echo "=== 0. Initialize disposable DB ({$testDb}) through Migrations 001-048 ===\n";
    wipeDb($pdo);
    $pdo->exec("CREATE TABLE schema_migrations (filename VARCHAR(255) NOT NULL PRIMARY KEY, applied_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    $files = glob(dirname(__DIR__) . '/database/migrations/[0-9][0-9][0-9]_*.sql');
    sort($files);
    foreach ($files as $file) {
        $name = basename($file);
        runSqlFile($pdo, $file);
        $pdo->prepare("INSERT INTO schema_migrations (filename) VALUES (?)")->execute([$name]);
        if ($name === '001_initial_schema.sql') {
            $pdo->exec("INSERT IGNORE INTO business_unit (business_unit_id, business_unit_name) VALUES (1,'Pet Store'),(2,'Veterinary Clinic'),(3,'Grooming Services')");
            $pdo->exec("INSERT IGNORE INTO branch (business_unit_id, branch_name, city, phone) SELECT business_unit_id, CONCAT(business_unit_name,' - Main'), 'Manila', '09170000000' FROM business_unit");
            $pdo->exec("INSERT IGNORE INTO appointment_status (status_name, description, sort_order) VALUES ('Pending','Pending',1),('Confirmed','Confirmed',2),('In Progress','In Progress',3),('Completed','Completed',4),('Cancelled','Cancelled',5)");
            runSqlFile($pdo, dirname(__DIR__) . '/database/seeders/roles.sql');
            runSqlFile($pdo, dirname(__DIR__) . '/database/seeders/permissions.sql');
        }
    }
    assertTrue(count($files) >= 48, "Applied " . count($files) . " migrations (001-048)");

    // Seed Unit-2 business_settings + actors + customers + pets
    $pdo->exec("INSERT IGNORE INTO business_settings (business_unit_id, business_name, business_email, contact_number, cod_enabled, timezone)
                VALUES (2, 'PawCarino Veterinary Clinic', 'vet@pawcarino.local', '09175550200', 0, 'Asia/Manila')");

    $createStaff = function (string $email, int $unitId, string $first, string $last, string $pos, string $roleName) use ($pdo): array {
        $pdo->prepare("INSERT INTO user_account (email, password_hash, account_status, email_verified_at) VALUES (?, 'hash', 'active', UTC_TIMESTAMP())")->execute([$email]);
        $uid = (int)$pdo->lastInsertId();
        $pdo->prepare("INSERT INTO employee (user_account_id, business_unit_id, first_name, last_name, position, employee_status) VALUES (?, ?, ?, ?, ?, 'active')")->execute([$uid, $unitId, $first, $last, $pos]);
        $eid = (int)$pdo->lastInsertId();
        $rid = (int)$pdo->query("SELECT role_id FROM role WHERE role_name = " . $pdo->quote($roleName) . " LIMIT 1")->fetchColumn();
        $pdo->prepare("INSERT INTO account_role (user_account_id, role_id, business_unit_id) VALUES (?, ?, ?)")->execute([$uid, $rid, $unitId]);
        return ['user_id' => $uid, 'emp_id' => $eid];
    };

    $bm = $createStaff('bm.vet@test.local', 2, 'Clara', 'Manager', 'Business Manager — Veterinary Clinic', 'BUSINESS_MANAGER');
    $recep = $createStaff('recep.vet@test.local', 2, 'Rosa', 'Front', 'Receptionist', 'RECEPTIONIST');
    $nurse = $createStaff('nurse.vet@test.local', 2, 'Marco', 'Nurse', 'Veterinary Nurse', 'VETERINARY_NURSE_WORKSPACE');
    $vet1 = $createStaff('vet1@test.local', 2, 'Elena', 'Reyes', 'Lead Veterinarian', 'VETERINARIAN_WORKSPACE');
    $vet2 = $createStaff('vet2@test.local', 2, 'Diego', 'Santos', 'Associate Veterinarian', 'VETERINARIAN_WORKSPACE');
    $psStaff = $createStaff('ps.cashier@test.local', 1, 'Ana', 'Cruz', 'Cashier', 'RECEPTIONIST');

    $pdo->exec("INSERT INTO user_account (email, password_hash, account_status, email_verified_at) VALUES ('cust1@test.local','hash','active',UTC_TIMESTAMP()),('cust2@test.local','hash','active',UTC_TIMESTAMP())");
    $cust1Uid = (int)$pdo->query("SELECT user_account_id FROM user_account WHERE email='cust1@test.local'")->fetchColumn();
    $cust2Uid = (int)$pdo->query("SELECT user_account_id FROM user_account WHERE email='cust2@test.local'")->fetchColumn();

    $pdo->prepare("INSERT INTO customer (user_account_id, first_name, last_name, phone) VALUES (?, 'Juan', 'Dela Cruz', '09171112222')")->execute([$cust1Uid]);
    $cust1Id = (int)$pdo->lastInsertId();
    $pdo->prepare("INSERT INTO customer (user_account_id, first_name, last_name, phone) VALUES (?, 'Maria', 'Clara', '09173334444')")->execute([$cust2Uid]);
    $cust2Id = (int)$pdo->lastInsertId();

    $pdo->prepare("INSERT INTO pet (customer_id, pet_name, species, breed, sex) VALUES (?, 'Bantay', 'Dog', 'Aspin', 'male')")->execute([$cust1Id]);
    $petAId = (int)$pdo->lastInsertId();
    $pdo->prepare("INSERT INTO pet (customer_id, pet_name, species, breed, sex) VALUES (?, 'Muning', 'Cat', 'Puspin', 'female')")->execute([$cust1Id]);
    $petBId = (int)$pdo->lastInsertId();

    $vetBranchId = (int)$pdo->query("SELECT branch_id FROM branch WHERE business_unit_id = 2 LIMIT 1")->fetchColumn();
    $completedStatusId = (int)$pdo->query("SELECT appointment_status_id FROM appointment_status WHERE status_name = 'Completed' LIMIT 1")->fetchColumn();

    // Multi-pet medical appointment (already Completed to prove independence!)
    $pdo->prepare("INSERT INTO appointment (customer_id, business_unit_id, branch_id, appointment_type, preferred_date, appointment_status_id)
                   VALUES (?, 2, ?, 'medical', '2026-11-12', ?)")->execute([$cust1Id, $vetBranchId, $completedStatusId]);
    $appt1Id = (int)$pdo->lastInsertId();
    $pdo->prepare("INSERT INTO appointment_pet (appointment_id, pet_id) VALUES (?, ?)")->execute([$appt1Id, $petAId]);
    $pdo->prepare("INSERT INTO appointment_pet (appointment_id, pet_id) VALUES (?, ?)")->execute([$appt1Id, $petBId]);

    // Unpaid (issued) service_invoice on appt1 to prove billing independence
    $pdo->prepare("INSERT INTO service_invoice (appointment_id, total_amount, invoice_status)
                   VALUES (?, 1500.00, 'issued')")->execute([$appt1Id]);

    echo "\n=== 1. Clinic Settings RBAC (Business Manager only) ===\n";
    $rDeny = VetClinicalSettingsService::updateClinicalSettings($pdo, ['vet_lab_receiving_email' => 'labs@clinic.ph', 'vet_lost_to_followup_days' => 10], $vet1['user_id'], $vet1['emp_id']);
    assertTrue(!$rDeny['ok'] && $rDeny['code'] === 403, "Veterinarian blocked from updating clinic settings (403)");
    $rOk = VetClinicalSettingsService::updateClinicalSettings($pdo, ['vet_lab_receiving_email' => 'labs@pawcarino.ph', 'vet_lost_to_followup_days' => 14], $bm['user_id'], $bm['emp_id']);
    assertTrue($rOk['ok'] && $rOk['settings']['vet_lab_receiving_email'] === 'labs@pawcarino.ph', "Business Manager updated vet_lab_receiving_email and vet_lost_to_followup_days");

    echo "\n=== 2. Multi-pet appointment, separate concurrent issues, chronological floor & per-vital omission ===\n";
    // Start Consultation A for Pet A on Nov 12 02:15 UTC (10:15 AM Asia/Manila)
    $cA = VetClinicalWorkflowService::startConsultation($pdo, [
        'pet_id' => $petAId,
        'appointment_id' => $appt1Id,
        'encounter_started_at' => '2026-11-12 02:15:00',
        'attending_employee_id' => $vet1['emp_id'],
    ], $recep['user_id'], $recep['emp_id']);
    assertTrue($cA['ok'] && $cA['medical_record_id'] > 0 && $cA['encounter_id'] > 0, "Receptionist started Consultation A for Pet A on multi-pet appointment");
    $mrAId = (int)$cA['medical_record_id'];
    $encA1 = (int)$cA['encounter_id'];

    // Start Consultation B for Pet B on the SAME multi-pet appointment
    $cB = VetClinicalWorkflowService::startConsultation($pdo, [
        'pet_id' => $petBId,
        'appointment_id' => $appt1Id,
        'encounter_started_at' => '2026-11-12 02:20:00',
        'attending_employee_id' => $vet1['emp_id'],
    ], $recep['user_id'], $recep['emp_id']);
    assertTrue($cB['ok'] && (int)$cB['medical_record_id'] !== $mrAId, "Started independent Consultation B for Pet B on same multi-pet appointment");
    $mrBId = (int)$cB['medical_record_id'];

    // Unrelated second consultation for Pet A while Consultation A is still open
    $cA2 = VetClinicalWorkflowService::startConsultation($pdo, [
        'pet_id' => $petAId,
        'encounter_started_at' => '2026-11-12 03:00:00',
    ], $nurse['user_id'], $nurse['emp_id']);
    assertTrue($cA2['ok'] && (int)$cA2['medical_record_id'] !== $mrAId, "Unrelated concurrent consultation allowed while prior consultation is open");

    // Chronological floor rejection (backdated encounter)
    $rBack = VetClinicalWorkflowService::addEncounterToConsultation($pdo, $mrAId, [
        'encounter_started_at' => '2026-11-12 02:14:59',
    ], $recep['user_id'], $recep['emp_id']);
    assertTrue(!$rBack['ok'] && $rBack['code'] === 422, "Backdated encounter timestamp rejected against chronological floor");

    // Per-vital omission validation: COMPLETED with blank heart_rate and no reason -> 422
    $rOmitFail = VetClinicalWorkflowService::saveEncounterIntake($pdo, $encA1, [
        'intake_status' => 'COMPLETED',
        'weight_kg' => '12.50',
        'temperature_c' => '38.6',
        'respiratory_rate_rpm' => '24',
        'intake_completed_at' => '2026-11-12 02:25:00',
    ], $nurse['user_id'], $nurse['emp_id']);
    assertTrue(!$rOmitFail['ok'] && isset($rOmitFail['errors']['heart_rate_omitted_reason']), "COMPLETED intake rejects blank vital without corresponding *_omitted_reason");

    // DRAFT allows blank vitals without reasons
    $rDraftOk = VetClinicalWorkflowService::saveEncounterIntake($pdo, $encA1, [
        'intake_status' => 'DRAFT',
        'presenting_complaint' => 'Coughing for 2 days',
    ], $nurse['user_id'], $nurse['emp_id']);
    assertTrue($rDraftOk['ok'], "DRAFT intake permits blank vitals without omitted reasons");

    // COMPLETED with explicit heart_rate_omitted_reason succeeds & sets initial_assessment_completed_at
    $rCompOk = VetClinicalWorkflowService::saveEncounterIntake($pdo, $encA1, [
        'intake_status' => 'COMPLETED',
        'presenting_complaint' => 'Coughing for 2 days',
        'weight_kg' => '12.50',
        'temperature_c' => '38.6',
        'heart_rate_omitted_reason' => 'Patient anxious during auscultation',
        'respiratory_rate_rpm' => '24',
        'intake_completed_at' => '2026-11-12 02:25:00',
    ], $nurse['user_id'], $nurse['emp_id']);
    assertTrue($rCompOk['ok'], "COMPLETED intake succeeds when blank vital has omitted reason");

    $mrARow = $pdo->query("SELECT initial_assessment_completed_at, weight_kg FROM medical_record WHERE medical_record_id = {$mrAId}")->fetch();
    assertTrue($mrARow['initial_assessment_completed_at'] === '2026-11-12 02:25:00', "First COMPLETED intake sets medical_record.initial_assessment_completed_at");
    assertTrue($mrARow['weight_kg'] === null, "New encounter vitals are NEVER mirrored into legacy medical_record columns");

    // Vet exam & Section 03 PRELIMINARY + declined diagnostics (creates 0 diagnostic tests)
    $rExamNurse = VetClinicalWorkflowService::saveEncounterVetExam($pdo, $encA1, ['vet_exam_findings' => 'Should fail'], $nurse['user_id'], $nurse['emp_id']);
    assertTrue(!$rExamNurse['ok'] && $rExamNurse['code'] === 403, "Nurse blocked from writing Section 02 Vet Exam (403)");
    $rExamVet = VetClinicalWorkflowService::saveEncounterVetExam($pdo, $encA1, [
        'vet_exam_findings' => 'Mild tracheal sensitivity',
        'examined_at' => '2026-11-12 02:35:00',
    ], $vet1['user_id'], $vet1['emp_id']);
    assertTrue($rExamVet['ok'], "Veterinarian saved Section 02 exam findings");

    $rAss1 = VetClinicalWorkflowService::recordAssessmentTab($pdo, $mrAId, [
        'encounter_id' => $encA1,
        'assessment_stage' => 'PRELIMINARY',
        'diagnosis_or_assessment' => 'Suspected infectious tracheobronchitis',
        'care_plan' => 'Order CBC and Chem panel',
        'declined_diagnostics_notes' => 'Owner declined thoracic radiograph due to budget',
        'recorded_at' => '2026-11-12 02:40:00',
    ], $vet1['user_id'], $vet1['emp_id']);
    assertTrue($rAss1['ok'], "Recorded Section 03 PRELIMINARY assessment + declined_diagnostics_notes");
    $diagCountBeforeOrder = (int)$pdo->query("SELECT COUNT(*) FROM medical_diagnostic_test WHERE medical_record_id = {$mrAId}")->fetchColumn();
    assertTrue($diagCountBeforeOrder === 0, "Declined diagnostics did not create rows in medical_diagnostic_test");

    // Section 04 treatment: verify ZERO billing / performed_service rows created
    $psBefore = (int)$pdo->query("SELECT COUNT(*) FROM performed_service")->fetchColumn();
    $rTrt = VetClinicalWorkflowService::addTreatment($pdo, $mrAId, [
        'encounter_id' => $encA1,
        'treatment_type' => 'MEDICATION_ADMINISTERED',
        'treatment_name' => 'Maropitant SC',
        'batch_lot_number' => 'LOT-2026-A1',
        'owner_consent_logged' => 1,
        'administered_at' => '2026-11-12 02:45:00',
    ], $nurse['user_id'], $nurse['emp_id']);
    assertTrue($rTrt['ok'], "Nurse logged Section 04 treatment linked to encounter");
    $trt1Id = (int)$rTrt['treatment_id'];
    $psAfter = (int)$pdo->query("SELECT COUNT(*) FROM performed_service")->fetchColumn();
    assertTrue($psBefore === $psAfter, "medical_treatment created zero performed_service / billing rows");

    echo "\n=== 3. Hold for Lab Results, Same-Day Return & Revisit Tabs ===\n";
    $rHold = VetClinicalWorkflowService::holdForLabResults($pdo, $mrAId, $vet1['user_id'], $vet1['emp_id'], '2026-11-12 02:50:00');
    assertTrue($rHold['ok'] && $rHold['locked_encounters'] === 1 && $rHold['locked_treatments'] === 1, "Hold for Lab Results locked encounter & treatment atomically");

    // Locked encounter and locked treatment cannot be edited
    $rEditLockedEnc = VetClinicalWorkflowService::saveEncounterIntake($pdo, $encA1, ['intake_status' => 'DRAFT', 'presenting_complaint' => 'Tamper'], $nurse['user_id'], $nurse['emp_id']);
    assertTrue(!$rEditLockedEnc['ok'] && $rEditLockedEnc['code'] === 422, "Locked clinical_encounter rejects edits");
    $rEditLockedTrt = VetClinicalWorkflowService::updateTreatment($pdo, $trt1Id, ['clinical_notes' => 'Tamper'], $nurse['user_id'], $nurse['emp_id']);
    assertTrue(!$rEditLockedTrt['ok'] && $rEditLockedTrt['code'] === 422, "Locked medical_treatment rejects edits");

    // Same-day return: Nov 12 08:30 UTC (4:30 PM Asia/Manila) -> SAME_DAY_RETURN
    $rSameDay = VetClinicalWorkflowService::addEncounterToConsultation($pdo, $mrAId, [
        'encounter_started_at' => '2026-11-12 08:30:00',
    ], $recep['user_id'], $recep['emp_id']);
    assertTrue($rSameDay['ok'] && $rSameDay['encounter_type'] === 'SAME_DAY_RETURN', "Same clinic-date return classified as SAME_DAY_RETURN");

    // Multi-day revisit: Nov 15 03:00 UTC (11:00 AM Asia/Manila) -> REVISIT
    $rRevisit = VetClinicalWorkflowService::addEncounterToConsultation($pdo, $mrAId, [
        'encounter_started_at' => '2026-11-15 03:00:00',
    ], $recep['user_id'], $recep['emp_id']);
    assertTrue($rRevisit['ok'] && $rRevisit['encounter_type'] === 'REVISIT', "Later calendar-date visit classified as REVISIT");

    echo "\n=== 4. Section 05 Referrals, Combined Uploads, Superseding & Customer Visibility ===\n";
    $t1 = VetClinicalWorkflowService::orderDiagnosticTest($pdo, $mrAId, [
        'encounter_id' => $encA1,
        'test_name' => 'CBC',
        'test_category' => 'BLOOD_WORK',
        'referral_reference_code' => 'REF-2026-100',
        'testing_location' => 'EXTERNAL_REFERRAL',
        'suggested_facility_name' => 'Metro Vet Lab',
        'suggested_facility_address' => '100 Katipunan Ave',
        'prep_instructions' => 'Fast 8 hours',
        'ordered_at' => '2026-11-12 02:48:00',
    ], $vet1['user_id'], $vet1['emp_id']);
    assertTrue($t1['ok'], "Ordered external referral test #1 (CBC)");
    $test1Id = (int)$t1['diagnostic_test_id'];

    // Referral group mismatch must be rejected
    $tMismatch = VetClinicalWorkflowService::orderDiagnosticTest($pdo, $mrAId, [
        'test_name' => 'Blood Chemistry',
        'referral_reference_code' => 'REF-2026-100',
        'testing_location' => 'EXTERNAL_REFERRAL',
        'suggested_facility_name' => 'Different Lab Name',
        'suggested_facility_address' => '100 Katipunan Ave',
        'prep_instructions' => 'Fast 8 hours',
        'ordered_at' => '2026-11-12 02:49:00',
    ], $vet1['user_id'], $vet1['emp_id']);
    assertTrue(!$tMismatch['ok'] && $tMismatch['code'] === 422, "Referral grouping rejects inconsistent facility/prep on shared referral_reference_code");

    // Consistent grouped test succeeds
    $t2 = VetClinicalWorkflowService::orderDiagnosticTest($pdo, $mrAId, [
        'test_name' => 'Blood Chemistry',
        'referral_reference_code' => 'REF-2026-100',
        'testing_location' => 'EXTERNAL_REFERRAL',
        'suggested_facility_name' => 'Metro Vet Lab',
        'suggested_facility_address' => '100 Katipunan Ave',
        'prep_instructions' => 'Fast 8 hours',
        'ordered_at' => '2026-11-12 02:49:00',
    ], $vet1['user_id'], $vet1['emp_id']);
    assertTrue($t2['ok'], "Ordered consistent grouped referral test #2 (Blood Chemistry)");
    $test2Id = (int)$t2['diagnostic_test_id'];

    // Spoofed file extension (text content with .pdf extension) rejected by DiagnosticReportStorageService
    $spoofPath = $tmpUploadDir . DIRECTORY_SEPARATOR . 'evil.pdf';
    file_put_contents($spoofPath, "<html>not a real pdf</html>");
    $rSpoof = VetClinicalWorkflowService::uploadDiagnosticReport($pdo, $mrAId, [$test1Id], [
        'tmp_name' => $spoofPath, 'name' => 'evil.pdf', 'size' => filesize($spoofPath), 'error' => UPLOAD_ERR_OK,
    ], ['uploaded_at' => '2026-11-13 01:00:00'], $nurse['user_id'], $nurse['emp_id'], $storage);
    assertTrue(!$rSpoof['ok'] && $rSpoof['code'] === 422, "Storage service rejected spoofed non-PDF file");

    // Combined report upload (v1) linked to BOTH test1 and test2
    $rUp1 = VetClinicalWorkflowService::uploadDiagnosticReport(
        $pdo, $mrAId, [$test1Id, $test2Id], makeFakePdf($tmpUploadDir, 'combined_v1.pdf', 'V1'),
        ['report_series_key' => 'cbc-chem', 'external_facility_name' => 'Metro Vet Lab', 'uploaded_at' => '2026-11-13 01:00:00'],
        $nurse['user_id'], $nurse['emp_id'], $storage
    );
    assertTrue($rUp1['ok'] && $rUp1['version_number'] === 1, "Nurse uploaded combined report v1 linked to 2 tests");
    $fileV1Id = (int)$rUp1['report_file_id'];
    $v1RelPath = (string)$pdo->query("SELECT file_path FROM diagnostic_report_file WHERE report_file_id = {$fileV1Id}")->fetchColumn();

    // Both tests moved to RESULTS_SUBMITTED; Customer CANNOT download yet
    $custDeny = VetClinicalAuthService::authorizeDiagnosticReportAccess($pdo, $fileV1Id, ['type' => 'customer', 'user_id' => $cust1Uid, 'customer_id' => $cust1Id]);
    assertTrue(!$custDeny['ok'] && $custDeny['code'] === 403, "Customer blocked from downloading report before Vet COMPLETED interpretation");

    // Supersede v1 with v2
    $rSup = VetClinicalWorkflowService::supersedeDiagnosticReport(
        $pdo, $fileV1Id, [$test1Id, $test2Id], makeFakePdf($tmpUploadDir, 'combined_v2.pdf', 'V2 corrected'),
        'Lab issued corrected platelet count',
        ['uploaded_at' => '2026-11-13 04:00:00'],
        $nurse['user_id'], $nurse['emp_id'], $storage
    );
    assertTrue($rSup['ok'] && $rSup['version_number'] === 2, "Superseded report v1 with v2 transactionally");
    $fileV2Id = (int)$rSup['report_file_id'];

    $activeCnt = (int)$pdo->query("SELECT COUNT(*) FROM diagnostic_report_file WHERE medical_record_id = {$mrAId} AND report_series_key = 'cbc-chem' AND is_active = 1")->fetchColumn();
    $v1Links = (int)$pdo->query("SELECT COUNT(*) FROM diagnostic_test_report_file WHERE report_file_id = {$fileV1Id}")->fetchColumn();
    assertTrue($activeCnt === 1 && $v1Links === 2 && $storage->resolveSafePath($v1RelPath) !== null, "Single active version enforced; old file on disk and historical links preserved");

    // Covering Vet #2 interprets test1 remotely (even though appt1 is Completed and invoice is unpaid!)
    $rInterp1 = VetClinicalWorkflowService::interpretDiagnosticTest($pdo, $test1Id, [
        'result_summary' => 'WBC mildly elevated',
        'clinical_interpretation' => 'Consistent with mild viral URI',
        'is_abnormal' => 1,
        'reviewed_at' => '2026-11-13 05:00:00',
    ], $vet2['user_id'], $vet2['emp_id']);
    assertTrue($rInterp1['ok'], "Covering Vet #2 interpreted test1 remotely despite completed appointment & unpaid invoice");

    // Customer can now download active v2 (since test1 is COMPLETED), but NOT superseded v1, and NOT cust2!
    $custAllowV2 = VetClinicalAuthService::authorizeDiagnosticReportAccess($pdo, $fileV2Id, ['type' => 'customer', 'user_id' => $cust1Uid, 'customer_id' => $cust1Id]);
    $custDenyV1 = VetClinicalAuthService::authorizeDiagnosticReportAccess($pdo, $fileV1Id, ['type' => 'customer', 'user_id' => $cust1Uid, 'customer_id' => $cust1Id]);
    $cust2Deny = VetClinicalAuthService::authorizeDiagnosticReportAccess($pdo, $fileV2Id, ['type' => 'customer', 'user_id' => $cust2Uid, 'customer_id' => $cust2Id]);
    assertTrue($custAllowV2['ok'] && !$custDenyV1['ok'] && !$cust2Deny['ok'], "Customer report download gating verified (owner active COMPLETED allowed; superseded & other customer denied)");

    // Verify Chrome tabs + customer view gating in getConsultationDetail
    $custView = VetClinicalWorkflowService::getConsultationDetail($pdo, $mrAId, true);
    assertTrue($custView !== null && !$custView['is_legacy_034'], "Consultation detail loaded in modern encounter mode");
    assertTrue($custView['encounters'][0]['tab_label'] === 'Nov 12 · 10:15 AM' && $custView['encounters'][1]['tab_label'] === 'Nov 12 · 4:30 PM' && $custView['encounters'][2]['tab_label'] === 'Nov 15', "Chrome-style date tab labels formatted with clinic-timezone session times for same-day revisits");
    assertTrue(count($custView['diagnostics'][0]['report_files']) === 1 && count($custView['diagnostics'][1]['report_files']) === 0, "Customer view shows files only on COMPLETED test1 and hides files on un-interpreted test2");

    echo "\n=== 5. Section 06 Discharge, Digital Rx, Independent Collection & Finalize + Addendum ===\n";
    $rDis = VetClinicalWorkflowService::saveDischargeInstructions($pdo, $mrAId, [
        'home_care_instructions' => 'Keep indoors and hydrated',
        'warning_signs' => 'Labored breathing',
        'follow_up_instructions' => 'Recheck in 7 days',
        'recommended_follow_up_date' => '2026-11-22',
        'revisit_required' => 1,
        'discharge_issued_at' => '2026-11-15 03:30:00',
    ], $vet2['user_id'], $vet2['emp_id']);
    assertTrue($rDis['ok'], "Saved Section 06 consultation-level discharge instructions");

    $rRx = VetClinicalWorkflowService::issuePrescription($pdo, $mrAId, [
        'medication_name' => 'Doxycycline',
        'dosage' => '100mg',
        'frequency' => 'BID',
        'duration' => '10 days',
        'is_clinic_pickup_only' => 1,
        'instructions' => 'Give with food',
        'issued_at' => '2026-11-15 03:35:00',
    ], $vet2['user_id'], $vet2['emp_id']);
    assertTrue($rRx['ok'], "Issued clinic-pickup-only digital prescription");
    $rxId = (int)$rRx['prescription_id'];

    $rFin = VetClinicalWorkflowService::finalizeConsultation($pdo, $mrAId, [
        'assessment_stage' => 'CONFIRMED',
        'finalized_at' => '2026-11-15 03:40:00',
        'revision_reason' => 'Confirmed diagnosis and finalized care plan',
    ], $vet2['user_id'], $vet2['emp_id']);
    assertTrue($rFin['ok'], "Finalized Consultation A independently of unpaid invoice & Pet B's open status");

    // Post-finalization addendum without unlocking signed entries
    $rAdd = VetClinicalWorkflowService::addPostFinalizationAddendum($pdo, $mrAId, [
        'reason' => 'Late Blood Chemistry note',
        'addendum_notes' => 'Chemistry values within normal limits',
        'recorded_at' => '2026-11-16 01:00:00',
    ], $vet1['user_id'], $vet1['emp_id']);
    assertTrue($rAdd['ok'], "Appended POST_FINALIZATION_ADDENDUM to FINALIZED consultation");
    $hasAddendum = (int)$pdo->query("SELECT has_post_finalization_addendum FROM medical_record WHERE medical_record_id = {$mrAId}")->fetchColumn();
    assertTrue($hasAddendum === 1, "medical_record.has_post_finalization_addendum flagged = 1");

    // Receptionist updates prescription collection_status AFTER finalization (and independent of pharmacy sales)
    $rCol = VetClinicalWorkflowService::updatePrescriptionCollectionStatus($pdo, $rxId, 'COLLECTED', $recep['user_id'], $recep['emp_id'], '2026-11-16 02:00:00');
    assertTrue($rCol['ok'], "Receptionist marked prescription COLLECTED independently of finalization and pharmacy sales");

    // Cross-unit Pet Store staff rejected
    $rCrossUnit = VetClinicalWorkflowService::updatePrescriptionCollectionStatus($pdo, $rxId, 'PENDING_CLINIC_PICKUP', $psStaff['user_id'], $psStaff['emp_id']);
    assertTrue(!$rCrossUnit['ok'] && $rCrossUnit['code'] === 403, "Unit-1 Pet Store staff rejected from Unit-2 clinical action (403)");

    echo "\n=== 6. Pending Follow-Up Queue, CLOSED_INCOMPLETE & Vet-only Reopen (Consultation B) ===\n";
    VetClinicalWorkflowService::holdForLabResults($pdo, $mrBId, $vet1['user_id'], $vet1['emp_id'], '2026-11-12 03:00:00');
    $queue = VetClinicalWorkflowService::listPendingFollowUpQueue($pdo, '2026-11-27 00:00:00');
    $queueIds = array_map(fn(array $r): int => (int)$r['medical_record_id'], $queue['records']);
    assertTrue(in_array($mrBId, $queueIds, true), "Consultation B surfaced in Pending Follow-Up queue after 14-day threshold");

    $rCloseNoReason = VetClinicalWorkflowService::closeIncomplete($pdo, $mrBId, '   ', $vet1['user_id'], $vet1['emp_id'], '2026-11-27 01:00:00');
    assertTrue(!$rCloseNoReason['ok'] && $rCloseNoReason['code'] === 422, "CLOSED_INCOMPLETE rejects empty reason");

    $rCloseOk = VetClinicalWorkflowService::closeIncomplete($pdo, $mrBId, 'Lost to follow-up after 3 outreach attempts', $vet1['user_id'], $vet1['emp_id'], '2026-11-27 01:00:00');
    assertTrue($rCloseOk['ok'], "Closed Consultation B as CLOSED_INCOMPLETE");

    $rReopenNurse = VetClinicalWorkflowService::reopenClosedIncomplete($pdo, $mrBId, 'Owner called back', $nurse['user_id'], $nurse['emp_id']);
    assertTrue(!$rReopenNurse['ok'] && $rReopenNurse['code'] === 403, "Nurse blocked from reopening CLOSED_INCOMPLETE (Vet-only)");

    $rReopenVet = VetClinicalWorkflowService::reopenClosedIncomplete($pdo, $mrBId, 'Owner returned with lab results', $vet1['user_id'], $vet1['emp_id']);
    assertTrue($rReopenVet['ok'], "Veterinarian reopened CLOSED_INCOMPLETE with mandatory reason");

    echo "\n=== 7. Legacy 034 Compatibility Read Path ===\n";
    $pdo->prepare("INSERT INTO medical_record (
        record_number, business_unit_id, pet_id, customer_id, attending_employee_id,
        consultation_date, encounter_started_at, record_status,
        weight_kg, temperature_c, chief_complaint, soap_assessment, created_by_user_id
    ) VALUES ('MR-LEG-001', 2, ?, ?, ?, '2026-10-01', '2026-10-01 01:00:00', 'FINALIZED',
              9.80, 38.5, 'Legacy ear scratch', 'Legacy otitis externa', ?)")
        ->execute([$petAId, $cust1Id, $vet1['emp_id'], $vet1['user_id']]);
    $legacyId = (int)$pdo->lastInsertId();

    $legacyView = VetClinicalWorkflowService::getConsultationDetail($pdo, $legacyId, false);
    $legacyEncCount = (int)$pdo->query("SELECT COUNT(*) FROM clinical_encounter WHERE medical_record_id = {$legacyId}")->fetchColumn();
    assertTrue(
        $legacyView !== null
        && $legacyView['is_legacy_034'] === true
        && $legacyEncCount === 0
        && $legacyView['latest_visit_summary']['source'] === 'legacy_034'
        && (float)$legacyView['latest_visit_summary']['weight_kg'] === 9.80
        && $legacyView['record']['header_display_at'] === '2026-10-01 01:00:00',
        "Legacy 034 record reads cleanly without creating or mirroring into clinical_encounter"
    );

    echo "\nALL STAGE 1 SERVICE TESTS PASSED ({$passed} assertions)!\n";
} finally {
    echo "Cleaning up disposable DB and temp storage...\n";
    wipeDb($pdo);
    rrmdir($tmpRoot);
}
