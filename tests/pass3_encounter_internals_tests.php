<?php
declare(strict_types=1);

/**
 * PawCariño — Pass 3 Verification Suite:
 * Encounter Internals (Section 04 Early Unlock, Vet-Only Finalization,
 * Section 05 Write Locks, Consultation Actions Rail & Append-Only Addenda).
 *
 * Targets ONLY an explicitly allowlisted disposable test database (`vetgrpet_test`,
 * `vetgrpet_test_phase2_mysql`, or `vetgrpet_test_regression`).
 */

require_once dirname(__DIR__) . '/app/bootstrap.php';
restore_exception_handler();

use App\Core\Database;
use App\Services\EmployeeAttendanceService;
use App\Services\VetClinicalAuthService;
use App\Services\VetClinicalWorkflowService;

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

$suffix = bin2hex(random_bytes(4));

// Ensure Unit 2 is within operating hours today during test execution (restored on shutdown)
$todayName = (new DateTimeImmutable('now', new DateTimeZone('Asia/Manila')))->format('l');
$origOhStmt = $pdo->prepare("SELECT day_of_week, is_open, open_time, close_time FROM operating_hours WHERE business_unit_id = 2 AND day_name = ? LIMIT 1");
$origOhStmt->execute([$todayName]);
$origOh = $origOhStmt->fetch(PDO::FETCH_ASSOC) ?: null;
if ($origOh !== null) {
    $todayDow = (int)$origOh['day_of_week'];
    $pdo->prepare("UPDATE operating_hours SET is_open = 1, open_time = '00:00:00', close_time = '23:59:00' WHERE business_unit_id = 2 AND day_of_week = ?")
        ->execute([$todayDow]);
    register_shutdown_function(static function () use ($pdo, $todayDow, $origOh): void {
        try {
            $pdo->prepare("UPDATE operating_hours SET is_open = ?, open_time = ?, close_time = ? WHERE business_unit_id = 2 AND day_of_week = ?")
                ->execute([(int)$origOh['is_open'], $origOh['open_time'], $origOh['close_time'], $todayDow]);
        } catch (Throwable $e) {
        }
    });
}

// Ensure medical_record_addenda table exists
$hasAddendaTable = $pdo->query("SHOW TABLES LIKE 'medical_record_addenda'")->fetchColumn() !== false;
check('Schema: medical_record_addenda table exists', $hasAddendaTable);
if (!$hasAddendaTable) {
    fwrite(STDERR, "Migration 051 must be applied on {$dbName} before running Pass 3 tests.\n");
    exit(1);
}

$createStaff = static function (PDO $db, string $first, string $last, string $position, string $roleName) use ($suffix): array {
    $email = strtolower($first . '.' . $last . '.' . $suffix) . '@vettest.local';
    $uname = strtolower($first . '_' . $last . '_' . $suffix);
    $hash = password_hash('TestPass12345!', PASSWORD_DEFAULT);
    $db->prepare(
        "INSERT INTO user_account (email, username, password_hash, account_status, is_super_admin, email_verified_at)
         VALUES (?, ?, ?, 'active', 0, NOW())"
    )->execute([$email, $uname, $hash]);
    $uid = (int)$db->lastInsertId();

    $db->prepare(
        "INSERT INTO employee (user_account_id, business_unit_id, first_name, last_name, position, employee_status)
         VALUES (?, 2, ?, ?, ?, 'active')"
    )->execute([$uid, $first, $last, $position]);
    $empId = (int)$db->lastInsertId();

    $roleId = (int)$db->query("SELECT role_id FROM role WHERE role_name = " . $db->quote($roleName) . " LIMIT 1")->fetchColumn();
    if ($roleId <= 0) {
        throw new RuntimeException("Role {$roleName} not found.");
    }
    $db->prepare(
        "INSERT INTO account_role (user_account_id, role_id, business_unit_id) VALUES (?, ?, 2)"
    )->execute([$uid, $roleId]);

    return ['uid' => $uid, 'emp_id' => $empId, 'email' => $email, 'full_name' => "{$first} {$last}"];
};

$checkInStaff = static function (PDO $db, int $empId, int $uid): void {
    $attDate = (new DateTimeImmutable('now', new DateTimeZone('Asia/Manila')))->format('Y-m-d');
    $db->prepare(
        "INSERT INTO employee_attendance (
            employee_id, business_unit_id, attendance_date, attendance_status,
            source, request_id, checked_in_at, approved_by_user_id, approved_by_employee_id
         ) VALUES (?, 2, ?, 'free', 'manager_self_confirm', NULL, UTC_TIMESTAMP(), ?, ?)
         ON DUPLICATE KEY UPDATE attendance_status = 'free', check_out_time = NULL"
    )->execute([$empId, $attDate, $uid, $empId]);
};

$vet = $createStaff($pdo, 'Elena', 'Reyes', 'Veterinarian', 'VETERINARIAN_WORKSPACE');
$vetUnchecked = $createStaff($pdo, 'Marco', 'Cruz', 'Associate Veterinarian', 'VETERINARIAN_WORKSPACE');
$nurse = $createStaff($pdo, 'Clara', 'Santos', 'Veterinary Nurse', 'VETERINARY_NURSE_WORKSPACE');
$assistant = $createStaff($pdo, 'Lito', 'Gomez', 'Veterinary Assistant', 'VETERINARY_TECHNICIAN_WORKSPACE');
$recep = $createStaff($pdo, 'Nina', 'Lopez', 'Receptionist', 'RECEPTIONIST');
$bm = $createStaff($pdo, 'Ramon', 'Diaz', 'Business Manager', 'BUSINESS_MANAGER');

// Check in vet, nurse, assistant, recep, bm (leave vetUnchecked NOT checked in to verify Pass 1 gate)
$checkInStaff($pdo, $vet['emp_id'], $vet['uid']);
$checkInStaff($pdo, $nurse['emp_id'], $nurse['uid']);
$checkInStaff($pdo, $assistant['emp_id'], $assistant['uid']);
$checkInStaff($pdo, $recep['emp_id'], $recep['uid']);
$checkInStaff($pdo, $bm['emp_id'], $bm['uid']);

// Create test customer & pet
$custEmail = "owner.pass3.{$suffix}@vettest.local";
$pdo->prepare(
    "INSERT INTO user_account (email, username, password_hash, account_status, is_super_admin, email_verified_at)
     VALUES (?, ?, ?, 'active', 0, NOW())"
)->execute([$custEmail, "owner_p3_{$suffix}", password_hash('TestPass12345!', PASSWORD_DEFAULT)]);
$custUid = (int)$pdo->lastInsertId();
$pdo->prepare(
    "INSERT INTO customer (user_account_id, first_name, last_name, phone, customer_status)
     VALUES (?, 'Pass3', 'Owner', '09170001122', 'active')"
)->execute([$custUid]);
$custId = (int)$pdo->lastInsertId();
$pdo->prepare(
    "INSERT INTO pet (customer_id, pet_name, species, breed, sex, pet_status)
     VALUES (?, 'Bantay', 'Dog', 'Aspin', 'male', 'active')"
)->execute([$custId]);
$petId = (int)$pdo->lastInsertId();

// =========================================================================
// 1. Section 04 Early Unlock & Strict Role Write Locks
// =========================================================================
$start1 = VetClinicalWorkflowService::startConsultation($pdo, [
    'pet_id' => $petId,
    'attending_employee_id' => $vet['emp_id'],
], $vet['uid'], $vet['emp_id']);
check('Start Consultation #1 succeeds', $start1['ok']);
$mr1 = (int)$start1['medical_record_id'];
$enc1 = (int)$start1['encounter_id'];

// Before Section 01 is completed, Section 04 must be locked (422)
$txBeforeSec01 = VetClinicalWorkflowService::addTreatment($pdo, $mr1, [
    'encounter_id' => $enc1,
    'treatment_type' => 'PROCEDURE',
    'treatment_name' => 'Saline Flush',
    'batch_lot_number' => 'LOT-EARLY-01',
], $assistant['uid'], $assistant['emp_id']);
check('Section 04 blocked (422) before Section 01 is completed', !$txBeforeSec01['ok'] && (int)$txBeforeSec01['code'] === 422);

// Complete Section 01 (as Vet Assistant)
$sec01 = VetClinicalWorkflowService::saveEncounterIntake($pdo, $enc1, [
    'presenting_complaint' => 'Routine checkup and mild ear scratch',
    'weight_kg' => '11.4',
    'temperature_c' => '38.4',
    'heart_rate_bpm' => '98',
    'respiratory_rate_rpm' => '22',
    'intake_status' => 'COMPLETED',
], $assistant['uid'], $assistant['emp_id']);
check('Vet Assistant completes Section 01 intake', $sec01['ok']);

// Immediately after Section 01 (Sections 02 and 03 NOT filled), Section 04 unlocks for Assistant, Nurse, Vet!
$txAssistant = VetClinicalWorkflowService::addTreatment($pdo, $mr1, [
    'encounter_id' => $enc1,
    'treatment_type' => 'PROCEDURE',
    'treatment_name' => 'Ear Cleaning',
    'batch_lot_number' => 'LOT-ASST-01',
], $assistant['uid'], $assistant['emp_id']);
$txNurse = VetClinicalWorkflowService::addTreatment($pdo, $mr1, [
    'encounter_id' => $enc1,
    'treatment_type' => 'MEDICATION',
    'treatment_name' => 'Vitamin B Complex',
    'batch_lot_number' => 'LOT-NRS-01',
], $nurse['uid'], $nurse['emp_id']);
check('Section 04 unlocks immediately after Section 01 without Sections 02/03 (Assistant & Nurse write succeeds)', $txAssistant['ok'] && $txNurse['ok']);

// Strict Role Write Locks — Vet Assistant 403 matrix
$asstSec02 = VetClinicalWorkflowService::saveEncounterVetExam($pdo, $enc1, ['vet_exam_findings' => 'Nope'], $assistant['uid'], $assistant['emp_id']);
$asstSec03 = VetClinicalWorkflowService::recordAssessmentTab($pdo, $mr1, ['assessment_stage' => 'PRELIMINARY', 'diagnosis_or_assessment' => 'Nope'], $assistant['uid'], $assistant['emp_id']);
$asstOrder = VetClinicalWorkflowService::orderDiagnosticTest($pdo, $mr1, ['test_name' => 'CBC', 'test_category' => 'HEMATOLOGY'], $assistant['uid'], $assistant['emp_id']);
$asstSec06 = VetClinicalWorkflowService::saveDischargeInstructions($pdo, $mr1, ['home_care_instructions' => 'Nope'], $assistant['uid'], $assistant['emp_id']);
$asstFin = VetClinicalWorkflowService::finalizeConsultation($pdo, $mr1, [], $assistant['uid'], $assistant['emp_id']);
$asstClose = VetClinicalWorkflowService::closeIncomplete($pdo, $mr1, 'Nope', $assistant['uid'], $assistant['emp_id']);
check('Vet Assistant receives 403 on Sec 02/03/05-order/06/Finalize/CloseIncomplete',
    (int)$asstSec02['code'] === 403
    && (int)$asstSec03['code'] === 403
    && (int)$asstOrder['code'] === 403
    && (int)$asstSec06['code'] === 403
    && (int)$asstFin['code'] === 403
    && (int)$asstClose['code'] === 403
);

// Strict Role Write Locks — Vet Nurse 403 matrix (cannot write 02/03/06, cannot order/cancel 05, cannot hold/finalize/close)
$nurseSec02 = VetClinicalWorkflowService::saveEncounterVetExam($pdo, $enc1, ['vet_exam_findings' => 'Nope'], $nurse['uid'], $nurse['emp_id']);
$nurseSec03 = VetClinicalWorkflowService::recordAssessmentTab($pdo, $mr1, ['assessment_stage' => 'PRELIMINARY', 'diagnosis_or_assessment' => 'Nope'], $nurse['uid'], $nurse['emp_id']);
$nurseOrder = VetClinicalWorkflowService::orderDiagnosticTest($pdo, $mr1, ['test_name' => 'CBC', 'test_category' => 'HEMATOLOGY'], $nurse['uid'], $nurse['emp_id']);
$nurseSec06 = VetClinicalWorkflowService::saveDischargeInstructions($pdo, $mr1, ['home_care_instructions' => 'Nope'], $nurse['uid'], $nurse['emp_id']);
$nurseHold = VetClinicalWorkflowService::holdForLabResults($pdo, $mr1, $nurse['uid'], $nurse['emp_id']);
$nurseFin = VetClinicalWorkflowService::finalizeConsultation($pdo, $mr1, [], $nurse['uid'], $nurse['emp_id']);
$nurseClose = VetClinicalWorkflowService::closeIncomplete($pdo, $mr1, 'Nope', $nurse['uid'], $nurse['emp_id']);
check('Vet Nurse receives 403 on Sec 02/03/05-order/06/Hold/Finalize/CloseIncomplete',
    (int)$nurseSec02['code'] === 403
    && (int)$nurseSec03['code'] === 403
    && (int)$nurseOrder['code'] === 403
    && (int)$nurseSec06['code'] === 403
    && (int)$nurseHold['code'] === 403
    && (int)$nurseFin['code'] === 403
    && (int)$nurseClose['code'] === 403
);

// Receptionist & Business Manager blocked from Finalize & Close Incomplete (403)
$recepFin = VetClinicalWorkflowService::finalizeConsultation($pdo, $mr1, [], $recep['uid'], $recep['emp_id']);
$bmFin = VetClinicalWorkflowService::finalizeConsultation($pdo, $mr1, [], $bm['uid'], $bm['emp_id']);
$recepClose = VetClinicalWorkflowService::closeIncomplete($pdo, $mr1, 'No', $recep['uid'], $recep['emp_id']);
$bmClose = VetClinicalWorkflowService::closeIncomplete($pdo, $mr1, 'No', $bm['uid'], $bm['emp_id']);
check('Receptionist & Business Manager blocked (403) from Finalize & Close Incomplete',
    (int)$recepFin['code'] === 403 && (int)$bmFin['code'] === 403
    && (int)$recepClose['code'] === 403 && (int)$bmClose['code'] === 403
);

// =========================================================================
// 2. Section 05 Granular Split + Hold for Lab Results Conditional Gate
// =========================================================================
// Hold for Lab Results blocked (422) when 0 tests are awaiting results
$holdNoTests = VetClinicalWorkflowService::holdForLabResults($pdo, $mr1, $vet['uid'], $vet['emp_id']);
check('Hold for Lab Results blocked (422) when zero tests awaiting results', !$holdNoTests['ok'] && (int)$holdNoTests['code'] === 422);

// Vet orders a diagnostic test in Section 05
$order1 = VetClinicalWorkflowService::orderDiagnosticTest($pdo, $mr1, [
    'encounter_id' => $enc1,
    'test_name' => 'Complete Blood Count (CBC)',
    'test_category' => 'HEMATOLOGY',
    'testing_location' => 'IN_HOUSE',
], $vet['uid'], $vet['emp_id']);
check('Veterinarian orders Section 05 diagnostic test', $order1['ok']);
$diag1Id = (int)$order1['diagnostic_test_id'];

// Nurse CANNOT cancel the ordered test (403)
$nurseCancel = VetClinicalWorkflowService::cancelDiagnosticTest($pdo, $diag1Id, $nurse['uid'], $nurse['emp_id']);
check('Vet Nurse blocked (403) from cancelling Section 05 diagnostic test', !$nurseCancel['ok'] && (int)$nurseCancel['code'] === 403);

// Assistant CANNOT upload lab report (403)
$tmpPdf = sys_get_temp_dir() . DIRECTORY_SEPARATOR . "pass3_test_{$suffix}.pdf";
file_put_contents($tmpPdf, "%PDF-1.4\n1 0 obj<<>>endobj\ntrailer<<>>\n%%EOF\n");
$fakeUpload = [
    'name' => 'cbc_result.pdf',
    'type' => 'application/pdf',
    'tmp_name' => $tmpPdf,
    'error' => UPLOAD_ERR_OK,
    'size' => filesize($tmpPdf),
];
$asstUpload = VetClinicalWorkflowService::uploadDiagnosticReport($pdo, $mr1, [$diag1Id], $fakeUpload, [], $assistant['uid'], $assistant['emp_id']);
check('Vet Assistant blocked (403) from uploading Section 05 lab report', !$asstUpload['ok'] && (int)$asstUpload['code'] === 403);

// =========================================================================
// 3. Universal Finalization Prerequisites & Vet-Only Finalization
// =========================================================================
// Vet completes Section 02 & Preliminary Section 03
$vetExam1 = VetClinicalWorkflowService::saveEncounterVetExam($pdo, $enc1, [
    'vet_exam_findings' => 'Mild otitis externa on left ear; otherwise bright and alert.',
], $vet['uid'], $vet['emp_id']);
check('Veterinarian saves Section 02 examination', $vetExam1['ok']);

$vetPrelim = VetClinicalWorkflowService::recordAssessmentTab($pdo, $mr1, [
    'encounter_id' => $enc1,
    'assessment_stage' => 'PRELIMINARY',
    'diagnosis_or_assessment' => 'Suspected mild otitis externa',
    'care_plan' => 'Pending CBC before starting ear drops',
], $vet['uid'], $vet['emp_id']);
check('Veterinarian records Preliminary Section 03 assessment', $vetPrelim['ok']);

// Readiness must be FALSE: Section 03 is Preliminary AND 1 test awaiting results
$rPrelim = VetClinicalWorkflowService::getFinalizationReadiness($pdo, $mr1, $vet['uid'], $vet['emp_id']);
check('Readiness blocked while Section 03 is Preliminary and 1 test awaiting results',
    !$rPrelim['can_finalize']
    && !$rPrelim['prerequisites_met']
    && !$rPrelim['checks']['sec03_confirmed']
    && (int)$rPrelim['checks']['pending_tests_count'] === 1
    && count($rPrelim['blockers']) >= 2
);

$finBlockedPrelim = VetClinicalWorkflowService::finalizeConsultation($pdo, $mr1, [], $vet['uid'], $vet['emp_id']);
check('finalizeConsultation rejects (422) when Preliminary & pending lab test', !$finBlockedPrelim['ok'] && (int)$finBlockedPrelim['code'] === 422);

// Hold for Lab Results now SUCCEEDS because 1 test is awaiting results
$holdOk = VetClinicalWorkflowService::holdForLabResults($pdo, $mr1, $vet['uid'], $vet['emp_id']);
check('Hold for Lab Results succeeds when >= 1 test is awaiting results', $holdOk['ok']);

// Vet confirms Section 03 (still blocked because 1 test is awaiting results!)
$vetConfirm = VetClinicalWorkflowService::recordAssessmentTab($pdo, $mr1, [
    'encounter_id' => $enc1,
    'assessment_stage' => 'CONFIRMED',
    'diagnosis_or_assessment' => 'Confirmed mild otitis externa',
    'care_plan' => 'Topical ear therapy and recheck in 7 days',
], $vet['uid'], $vet['emp_id']);
check('Veterinarian confirms Section 03 diagnosis & care plan', $vetConfirm['ok']);

$rStillPendingLab = VetClinicalWorkflowService::getFinalizationReadiness($pdo, $mr1, $vet['uid'], $vet['emp_id']);
check('Readiness still blocked when Section 03 Confirmed but 1 test still awaiting results',
    !$rStillPendingLab['can_finalize']
    && $rStillPendingLab['checks']['sec03_confirmed']
    && (int)$rStillPendingLab['checks']['pending_tests_count'] === 1
);

// Cancel the pending diagnostic test (Vet only) -> now 0 tests awaiting results!
$vetCancelDiag = VetClinicalWorkflowService::cancelDiagnosticTest($pdo, $diag1Id, $vet['uid'], $vet['emp_id']);
check('Veterinarian cancels pending Section 05 test', $vetCancelDiag['ok']);

// Unchecked-in Veterinarian still blocked (403) per Pass 1 Operational Gate
$finUnchecked = VetClinicalWorkflowService::finalizeConsultation($pdo, $mr1, [], $vetUnchecked['uid'], $vetUnchecked['emp_id']);
check('Unchecked-in Veterinarian blocked (403) from finalizing (Pass 1 gate)', !$finUnchecked['ok'] && (int)$finUnchecked['code'] === 403);

// Checked-in Veterinarian readiness is now TRUE (even with Section 06 completely blank!)
$rReady = VetClinicalWorkflowService::getFinalizationReadiness($pdo, $mr1, $vet['uid'], $vet['emp_id']);
check('Readiness passes (can_finalize=true, blockers=[]) once 01, 02, Confirmed 03 done and 0 pending tests',
    $rReady['can_finalize'] && $rReady['prerequisites_met'] && $rReady['blockers'] === [],
    json_encode($rReady)
);

// Verify addenda rejected BEFORE finalization
$addBeforeFin = VetClinicalWorkflowService::addPostFinalizationAddendum($pdo, $mr1, ['note_body' => 'Too early'], $vet['uid'], $vet['emp_id']);
check('Addendum rejected (422) on open/unfinalized record', !$addBeforeFin['ok'] && (int)$addBeforeFin['code'] === 422);

// Finalize consultation #1!
$finOk = VetClinicalWorkflowService::finalizeConsultation($pdo, $mr1, [], $vet['uid'], $vet['emp_id']);
check('Veterinarian finalizes Consultation #1 with Section 06 left blank', $finOk['ok']);

// =========================================================================
// 4. Minimal Chart Finalization (ONLY 01, 02, Confirmed 03 — 04, 05, 06 ALL blank)
// =========================================================================
$start2 = VetClinicalWorkflowService::startConsultation($pdo, [
    'pet_id' => $petId,
    'attending_employee_id' => $vet['emp_id'],
], $vet['uid'], $vet['emp_id']);
$mr2 = (int)$start2['medical_record_id'];
$enc2 = (int)$start2['encounter_id'];
VetClinicalWorkflowService::saveEncounterIntake($pdo, $enc2, [
    'presenting_complaint' => 'Wellness check',
    'weight_kg' => '11.5',
    'temperature_c' => '38.3',
    'heart_rate_bpm' => '95',
    'respiratory_rate_rpm' => '20',
    'intake_status' => 'COMPLETED',
], $vet['uid'], $vet['emp_id']);
VetClinicalWorkflowService::saveEncounterVetExam($pdo, $enc2, ['vet_exam_findings' => 'Healthy adult dog'], $vet['uid'], $vet['emp_id']);
VetClinicalWorkflowService::recordAssessmentTab($pdo, $mr2, [
    'encounter_id' => $enc2,
    'assessment_stage' => 'CONFIRMED',
    'diagnosis_or_assessment' => 'Clinically healthy',
    'care_plan' => 'Annual wellness follow-up',
], $vet['uid'], $vet['emp_id']);
$finMinimal = VetClinicalWorkflowService::finalizeConsultation($pdo, $mr2, [], $vet['uid'], $vet['emp_id']);
check('Veterinarian can finalize chart with ONLY Sections 01, 02, Confirmed 03 (04, 05, 06 blank)', $finMinimal['ok']);

// =========================================================================
// 5. Post-Finalization Immutability & Append-Only Addenda Ledger
// =========================================================================
$mutIntake = VetClinicalWorkflowService::saveEncounterIntake($pdo, $enc1, ['presenting_complaint' => 'Tamper', 'intake_status' => 'COMPLETED'], $vet['uid'], $vet['emp_id']);
$mutExam = VetClinicalWorkflowService::saveEncounterVetExam($pdo, $enc1, ['vet_exam_findings' => 'Tamper'], $vet['uid'], $vet['emp_id']);
$mutAssess = VetClinicalWorkflowService::recordAssessmentTab($pdo, $mr1, ['assessment_stage' => 'CONFIRMED', 'diagnosis_or_assessment' => 'Tamper'], $vet['uid'], $vet['emp_id']);
$mutTx = VetClinicalWorkflowService::addTreatment($pdo, $mr1, ['treatment_name' => 'Tamper', 'batch_lot_number' => 'LOT-X'], $vet['uid'], $vet['emp_id']);
$mutDiag = VetClinicalWorkflowService::orderDiagnosticTest($pdo, $mr1, ['test_name' => 'Tamper'], $vet['uid'], $vet['emp_id']);
$mutDisch = VetClinicalWorkflowService::saveDischargeInstructions($pdo, $mr1, ['home_care_instructions' => 'Tamper'], $vet['uid'], $vet['emp_id']);
$mutRx = VetClinicalWorkflowService::issuePrescription($pdo, $mr1, [
    'medication_name' => 'TamperMed', 'dosage' => '1 tab', 'frequency' => 'BID', 'duration' => '5d', 'instructions' => 'None',
], $vet['uid'], $vet['emp_id']);
check('Post-finalization immutability blocks all Sections 01-06 edits even for Veterinarian',
    !$mutIntake['ok'] && !$mutExam['ok'] && !$mutAssess['ok'] && !$mutTx['ok']
    && !$mutDiag['ok'] && !$mutDisch['ok'] && !$mutRx['ok']
);

// Addenda permissions: Vet & Nurse succeed; Assistant, Receptionist, BM get 403
$addTs1 = gmdate('Y-m-d H:i:s', time() + 60);
$addTs2 = gmdate('Y-m-d H:i:s', time() + 120);
$addVet = VetClinicalWorkflowService::addPostFinalizationAddendum($pdo, $mr1, [
    'note_body' => "Owner called to report improved appetite.\nContinuing home monitoring.",
    'recorded_at' => $addTs1,
], $vet['uid'], $vet['emp_id']);
$addNurse = VetClinicalWorkflowService::addPostFinalizationAddendum($pdo, $mr1, [
    'note_body' => 'Follow-up phone check completed; ear redness reduced.',
    'recorded_at' => $addTs2,
], $nurse['uid'], $nurse['emp_id']);
$addAsst = VetClinicalWorkflowService::addPostFinalizationAddendum($pdo, $mr1, ['note_body' => 'Blocked'], $assistant['uid'], $assistant['emp_id']);
$addRecep = VetClinicalWorkflowService::addPostFinalizationAddendum($pdo, $mr1, ['note_body' => 'Blocked'], $recep['uid'], $recep['emp_id']);
$addBm = VetClinicalWorkflowService::addPostFinalizationAddendum($pdo, $mr1, ['note_body' => 'Blocked'], $bm['uid'], $bm['emp_id']);

check('Both Veterinarian and Vet Nurse can append immutable addenda to FINALIZED record',
    $addVet['ok'] && ($addVet['author_role'] ?? '') === 'Veterinarian'
    && $addNurse['ok'] && ($addNurse['author_role'] ?? '') === 'Vet Nurse'
);
check('Vet Assistant, Receptionist, and Business Manager blocked (403) from appending addenda',
    (int)$addAsst['code'] === 403 && (int)$addRecep['code'] === 403 && (int)$addBm['code'] === 403
);

// Verify getConsultationDetail attribution & chronological addenda ordering
$detail1 = VetClinicalWorkflowService::getConsultationDetail($pdo, $mr1, false);
$sec03ActorName = (string)($detail1['assessment_tabs'][0]['actor_name'] ?? '');
$sec03ActorRole = (string)($detail1['assessment_tabs'][0]['actor_role'] ?? '');
check('Section 03 displays clinician full name (not email) and role badge',
    $sec03ActorName === $vet['full_name'] && !str_contains($sec03ActorName, '@') && $sec03ActorRole === 'Veterinarian'
);

$addendaList = $detail1['addenda'] ?? [];
check('Addenda ledger sorted oldest-to-newest with sequence numbers, role pills, full names, and Asia/Manila timestamps',
    count($addendaList) === 2
    && (int)$addendaList[0]['sequence_number'] === 1
    && (string)$addendaList[0]['author_role'] === 'Veterinarian'
    && (string)$addendaList[0]['author_name'] === $vet['full_name']
    && str_contains((string)$addendaList[0]['created_at_manila'], 'Dec 13, 2026')
    && (int)$addendaList[1]['sequence_number'] === 2
    && (string)$addendaList[1]['author_role'] === 'Vet Nurse'
    && (string)$addendaList[1]['author_name'] === $nurse['full_name']
);

// =========================================================================
// 6. UI Template Static Assertions (Consultation & Draft Discharge Summary)
// =========================================================================
$consultView = (string)file_get_contents(dirname(__DIR__) . '/app/Views/vetclinic_clinical/consultation.php');
$dischargeView = (string)file_get_contents(dirname(__DIR__) . '/app/Views/customer_clinical/discharge_summary.php');

check('UI: Confirm Final Diagnosis & Care Plan lives in Section 03 and removed from Section 06',
    str_contains($consultView, 'data-vc-sec03-quick-confirm')
    && !str_contains($consultView, 'data-vc-sec06-quick-confirm')
    && !str_contains($consultView, 'data-vc-sec06-confirmed-summary')
);
check('UI: Nurse-Only Procedure Finalization completely removed from consultation.php',
    !str_contains($consultView, 'Finalize Nurse Procedure')
    && !str_contains($consultView, 'nurseFinalizationEligibility')
);
check('UI: Step 4 synced to $finalizationPrereqsMet and highlights is-ready',
    str_contains($consultView, "elseif (\$finalizationPrereqsMet)") && str_contains($consultView, "\$progStep4 = 'ready'")
);
check('UI: Close as Incomplete demoted to bottom link with mandatory reason modal',
    str_contains($consultView, 'data-vc-close-incomplete-open')
    && str_contains($consultView, 'data-vc-close-incomplete-modal')
    && str_contains($consultView, 'Close as Incomplete...')
);
check('UI: Preview Draft Summary label & DRAFT watermark on discharge summary',
    str_contains($consultView, 'Preview Draft Summary')
    && str_contains($dischargeView, 'draft-watermark')
    && str_contains($dischargeView, 'DRAFT PREVIEW')
);
check('UI: + New Visit Tab locked while visit is open',
    str_contains($consultView, 'vc-tab-add is-locked')
);

@unlink($tmpPdf);

echo "\nSummary: {$passed} passed, {$failed} failed.\n";
exit($failed > 0 ? 1 : 0);
