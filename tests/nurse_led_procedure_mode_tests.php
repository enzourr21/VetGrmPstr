<?php
declare(strict_types=1);

/**
 * PawCariño — In-Chart Runtime Routing (`Nurse-Led Procedure Mode`) Verification Suite.
 *
 * Targets ONLY an explicitly allowlisted disposable test database (`vetgrpet_test`,
 * `vetgrpet_test_phase2_mysql`, or `vetgrpet_test_regression`).
 */

require_once dirname(__DIR__) . '/app/bootstrap.php';
restore_exception_handler();

use App\Core\Database;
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

// =========================================================================
// 1. Schema Verification
// =========================================================================
$cols = $pdo->query(
    "SELECT COLUMN_NAME FROM information_schema.COLUMNS
     WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'clinical_encounter'
       AND COLUMN_NAME IN ('care_track', 'finalized_by_employee_id', 'finalized_by_role', 'finalized_at')"
)->fetchAll(PDO::FETCH_COLUMN);
check(
    'Schema: clinical_encounter has care_track, finalized_by_employee_id, finalized_by_role, finalized_at',
    count($cols) === 4,
    'found=' . implode(',', $cols)
);

// Helper factories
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
    $db->prepare("INSERT INTO account_role (user_account_id, role_id, business_unit_id) VALUES (?, ?, 2)")
        ->execute([$uid, $roleId]);

    return ['uid' => $uid, 'emp_id' => $empId, 'full_name' => "{$first} {$last}"];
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

$createPatient = static function (PDO $db, string $petLabel) use ($suffix): array {
    $email = "owner.{$petLabel}.{$suffix}@vettest.local";
    $uname = "owner_{$petLabel}_{$suffix}";
    $hash = password_hash('TestPass12345!', PASSWORD_DEFAULT);
    $db->prepare(
        "INSERT INTO user_account (email, username, password_hash, account_status, is_super_admin, email_verified_at)
         VALUES (?, ?, ?, 'active', 0, NOW())"
    )->execute([$email, $uname, $hash]);
    $custUid = (int)$db->lastInsertId();

    $db->prepare("INSERT INTO customer (user_account_id, first_name, last_name, phone, customer_status) VALUES (?, 'Owner', ?, '09171234567', 'active')")
        ->execute([$custUid, ucfirst($petLabel)]);
    $custId = (int)$db->lastInsertId();

    $db->prepare("INSERT INTO pet (customer_id, pet_name, species, breed, sex) VALUES (?, ?, 'Dog', 'Aspin', 'female')")
        ->execute([$custId, 'Pet-' . $petLabel]);
    $petId = (int)$db->lastInsertId();

    return ['customer_id' => $custId, 'pet_id' => $petId];
};

$vet = $createStaff($pdo, 'DrElena', 'Santos', 'Veterinarian', 'VETERINARIAN_WORKSPACE');
$nurse = $createStaff($pdo, 'Maria', 'Cruz', 'Veterinary Nurse', 'VETERINARY_NURSE_WORKSPACE');
$uncheckedNurse = $createStaff($pdo, 'Liza', 'Reyes', 'Veterinary Nurse', 'VETERINARY_NURSE_WORKSPACE');
$assistant = $createStaff($pdo, 'Paolo', 'Diaz', 'Veterinary Assistant', 'VETERINARY_TECHNICIAN_WORKSPACE');
$recep = $createStaff($pdo, 'Ana', 'Lim', 'Receptionist', 'RECEPTIONIST');
$bm = $createStaff($pdo, 'Carlos', 'Tan', 'Business Manager', 'BUSINESS_MANAGER');

$checkInStaff($pdo, $vet['emp_id'], $vet['uid']);
$checkInStaff($pdo, $nurse['emp_id'], $nurse['uid']);
$checkInStaff($pdo, $assistant['emp_id'], $assistant['uid']);
$checkInStaff($pdo, $recep['emp_id'], $recep['uid']);
$checkInStaff($pdo, $bm['emp_id'], $bm['uid']);

$p1 = $createPatient($pdo, 'nurseflow');

// =========================================================================
// 2. Default care_track = STANDARD_CONSULTATION & Pre-Sec01 Gate
// =========================================================================
$start1 = VetClinicalWorkflowService::startConsultation($pdo, [
    'pet_id' => $p1['pet_id'],
    'customer_id' => $p1['customer_id'],
    'attending_employee_id' => $nurse['emp_id'],
    'chief_complaint' => 'Annual rabies booster vaccine',
], $nurse['uid'], $nurse['emp_id']);
check('Start Visit #1 succeeds', !empty($start1['ok']), json_encode($start1));
$mr1 = (int)$start1['medical_record_id'];
$enc1 = (int)$start1['encounter_id'];

$detail1 = VetClinicalWorkflowService::getConsultationDetail($pdo, $mr1, false, $enc1);
check(
    'Newly started visit defaults to STANDARD_CONSULTATION',
    ($detail1['record']['care_track'] ?? '') === VetClinicalWorkflowService::CARE_TRACK_STANDARD
);

$swBeforeSec01 = VetClinicalWorkflowService::switchCareTrack(
    $pdo,
    $mr1,
    VetClinicalWorkflowService::CARE_TRACK_NURSE_LED,
    $nurse['uid'],
    $nurse['emp_id'],
    $enc1
);
check(
    'Switching to NURSE_LED_PROCEDURE blocked (422) before Section 01 is saved',
    empty($swBeforeSec01['ok']) && (int)($swBeforeSec01['code'] ?? 0) === 422,
    json_encode($swBeforeSec01)
);

// Complete Section 01
$s01 = VetClinicalWorkflowService::saveEncounterIntake($pdo, $enc1, [
    'intake_status' => 'COMPLETED',
    'presenting_complaint' => 'Rabies booster vaccination',
    'weight_kg' => '8.2',
    'temperature_c' => '38.4',
    'heart_rate_bpm' => '100',
    'respiratory_rate_rpm' => '22',
], $nurse['uid'], $nurse['emp_id']);
check('Section 01 completed by Vet Nurse', !empty($s01['ok']), json_encode($s01));

// =========================================================================
// 3. Role & Check-In Gate on Track Switching
// =========================================================================
$swAsst = VetClinicalWorkflowService::switchCareTrack($pdo, $mr1, VetClinicalWorkflowService::CARE_TRACK_NURSE_LED, $assistant['uid'], $assistant['emp_id'], $enc1);
$swRecep = VetClinicalWorkflowService::switchCareTrack($pdo, $mr1, VetClinicalWorkflowService::CARE_TRACK_NURSE_LED, $recep['uid'], $recep['emp_id'], $enc1);
$swBm = VetClinicalWorkflowService::switchCareTrack($pdo, $mr1, VetClinicalWorkflowService::CARE_TRACK_NURSE_LED, $bm['uid'], $bm['emp_id'], $enc1);
$swUnchecked = VetClinicalWorkflowService::switchCareTrack($pdo, $mr1, VetClinicalWorkflowService::CARE_TRACK_NURSE_LED, $uncheckedNurse['uid'], $uncheckedNurse['emp_id'], $enc1);
check(
    'Vet Assistant, Receptionist, BM, and unchecked-in Nurse blocked (403) from switching care_track',
    (int)$swAsst['code'] === 403 && (int)$swRecep['code'] === 403 && (int)$swBm['code'] === 403 && (int)$swUnchecked['code'] === 403
);

// Checked-in Nurse switches to NURSE_LED_PROCEDURE
$swNurse = VetClinicalWorkflowService::switchCareTrack($pdo, $mr1, VetClinicalWorkflowService::CARE_TRACK_NURSE_LED, $nurse['uid'], $nurse['emp_id'], $enc1);
check(
    'Checked-in Vet Nurse switches Visit #1 to NURSE_LED_PROCEDURE',
    !empty($swNurse['ok']) && ($swNurse['care_track'] ?? '') === VetClinicalWorkflowService::CARE_TRACK_NURSE_LED,
    json_encode($swNurse)
);

// Sections 02 & 03 writes blocked while in NURSE_LED_PROCEDURE
$sec02Blocked = VetClinicalWorkflowService::saveEncounterVetExam($pdo, $enc1, [
    'vet_exam_findings' => 'Should be blocked while skipped',
], $vet['uid'], $vet['emp_id']);
$sec03Blocked = VetClinicalWorkflowService::recordAssessmentTab($pdo, $mr1, [
    'encounter_id' => $enc1,
    'assessment_stage' => 'CONFIRMED',
    'diagnosis_or_assessment' => 'Should be blocked',
], $vet['uid'], $vet['emp_id']);
check(
    'Sections 02 & 03 writes blocked (409) while in NURSE_LED_PROCEDURE mode',
    (int)($sec02Blocked['code'] ?? 0) === 409 && (int)($sec03Blocked['code'] ?? 0) === 409
);

// =========================================================================
// 4. Dual-Track Finalization Readiness (Section 04 Prerequisite)
// =========================================================================
$readyEmpty = VetClinicalWorkflowService::getFinalizationReadiness($pdo, $mr1, $nurse['uid'], $nurse['emp_id'], true, $enc1);
check(
    'NURSE_LED_PROCEDURE readiness disabled until >= 1 procedure is logged in Section 04',
    empty($readyEmpty['can_finalize'])
    && empty($readyEmpty['prerequisites_met'])
    && str_contains(implode(' ', $readyEmpty['clinical_blockers'] ?? []), 'Section 04'),
    json_encode($readyEmpty)
);

$finEmpty = VetClinicalWorkflowService::finalizeConsultation($pdo, $mr1, ['visit_id' => $enc1], $nurse['uid'], $nurse['emp_id']);
check('finalizeConsultation rejects (422) when Section 04 is empty', empty($finEmpty['ok']) && (int)$finEmpty['code'] === 422);

// Log 1 vaccine in Section 04
$tx = VetClinicalWorkflowService::addTreatment($pdo, $mr1, [
    'encounter_id' => $enc1,
    'treatment_type' => 'VACCINE',
    'treatment_name' => 'Rabies Booster 1mL',
    'dosage_or_details' => '1 mL',
    'route' => 'Subcutaneous (SC)',
    'batch_lot_number' => 'RAB-2026-09',
], $nurse['uid'], $nurse['emp_id']);
check('Vet Nurse logs procedure in Section 04', !empty($tx['ok']), json_encode($tx));

$readyNurse = VetClinicalWorkflowService::getFinalizationReadiness($pdo, $mr1, $nurse['uid'], $nurse['emp_id'], true, $enc1);
$readyAsst = VetClinicalWorkflowService::getFinalizationReadiness($pdo, $mr1, $assistant['uid'], $assistant['emp_id'], true, $enc1);
$readyUnchecked = VetClinicalWorkflowService::getFinalizationReadiness($pdo, $mr1, $uncheckedNurse['uid'], $uncheckedNurse['emp_id'], true, $enc1);
check(
    'Readiness passes for checked-in Vet Nurse once Section 01 + Section 04 done',
    !empty($readyNurse['can_finalize']) && !empty($readyNurse['prerequisites_met']) && ($readyNurse['blockers'] ?? []) === [],
    json_encode($readyNurse)
);
check(
    'Vet Assistant and unchecked-in Nurse remain blocked (403) from Nurse-Led finalization',
    empty($readyAsst['can_finalize']) && (int)$readyAsst['code'] === 403
    && empty($readyUnchecked['can_finalize']) && (int)$readyUnchecked['code'] === 403
);

// Close as Incomplete remains strictly Veterinarian-only even in Nurse-Led mode
$closeAsNurse = VetClinicalWorkflowService::closeIncomplete($pdo, $mr1, 'Owner left early', $nurse['uid'], $nurse['emp_id'], null, $enc1);
check('Close as Incomplete remains Veterinarian-only (403 for Vet Nurse)', (int)$closeAsNurse['code'] === 403);

// =========================================================================
// 5. Escalate to Veterinarian -> Re-opens Sec 02/03 & Restores Vet-Only Finalize
// =========================================================================
$escAsst = VetClinicalWorkflowService::switchCareTrack($pdo, $mr1, VetClinicalWorkflowService::CARE_TRACK_STANDARD, $assistant['uid'], $assistant['emp_id'], $enc1);
check('Vet Assistant blocked (403) from Escalate to Veterinarian', (int)$escAsst['code'] === 403);

$escNurse = VetClinicalWorkflowService::switchCareTrack($pdo, $mr1, VetClinicalWorkflowService::CARE_TRACK_STANDARD, $nurse['uid'], $nurse['emp_id'], $enc1);
check(
    'Escalate to Veterinarian reverts visit to STANDARD_CONSULTATION',
    !empty($escNurse['ok']) && ($escNurse['care_track'] ?? '') === VetClinicalWorkflowService::CARE_TRACK_STANDARD
);

$finNurseStd = VetClinicalWorkflowService::finalizeConsultation($pdo, $mr1, ['visit_id' => $enc1], $nurse['uid'], $nurse['emp_id']);
check('After escalation to STANDARD_CONSULTATION, Vet Nurse is blocked (403) from finalizing', (int)$finNurseStd['code'] === 403);

// Switch back to NURSE_LED_PROCEDURE (still no Sec 02/03/05/06 entries!) and finalize as Vet Nurse
$swBack = VetClinicalWorkflowService::switchCareTrack($pdo, $mr1, VetClinicalWorkflowService::CARE_TRACK_NURSE_LED, $nurse['uid'], $nurse['emp_id'], $enc1);
check('Can switch back to NURSE_LED_PROCEDURE when no Sec 02/03/05/06 entries were saved', !empty($swBack['ok']));

$finAsst = VetClinicalWorkflowService::finalizeConsultation($pdo, $mr1, ['visit_id' => $enc1], $assistant['uid'], $assistant['emp_id']);
check('Vet Assistant blocked (403) from finalizeConsultation in NURSE_LED_PROCEDURE mode', (int)$finAsst['code'] === 403);

$finNurse = VetClinicalWorkflowService::finalizeConsultation($pdo, $mr1, ['visit_id' => $enc1], $nurse['uid'], $nurse['emp_id']);
check(
    'Checked-in Vet Nurse finalizes Nurse-Led Procedure visit successfully',
    !empty($finNurse['ok'])
    && ($finNurse['finalized_by_role'] ?? '') === 'Vet Nurse'
    && ($finNurse['finalization_type'] ?? '') === VetClinicalWorkflowService::FINALIZATION_TYPE_NURSE_PROCEDURE,
    json_encode($finNurse)
);

// =========================================================================
// 6. Post-Finalization Immutability, Attribution, Addenda & Lifetime MR Continuity
// =========================================================================
$detailFin = VetClinicalWorkflowService::getConsultationDetail($pdo, $mr1, false, $enc1);
check(
    'Finalized Nurse-Led visit stores FINALIZED status, finalized_by_name, finalized_by_role=Vet Nurse, finalized_at',
    ($detailFin['record']['visit_status'] ?? '') === 'FINALIZED'
    && ($detailFin['record']['finalized_by_name'] ?? '') === $nurse['full_name']
    && ($detailFin['record']['finalized_by_role'] ?? '') === 'Vet Nurse'
    && !empty($detailFin['record']['finalized_at'])
);

$swAfterFin = VetClinicalWorkflowService::switchCareTrack($pdo, $mr1, VetClinicalWorkflowService::CARE_TRACK_STANDARD, $vet['uid'], $vet['emp_id'], $enc1);
$txAfterFin = VetClinicalWorkflowService::addTreatment($pdo, $mr1, [
    'encounter_id' => $enc1,
    'treatment_type' => 'PROCEDURE',
    'treatment_name' => 'Late edit',
], $nurse['uid'], $nurse['emp_id']);
$examAfterFin = VetClinicalWorkflowService::saveEncounterVetExam($pdo, $enc1, ['vet_exam_findings' => 'Late exam'], $vet['uid'], $vet['emp_id']);
check(
    'Finalized Nurse-Led visit locks Sections 01-06 and permanently disables care_track switching',
    empty($swAfterFin['ok']) && empty($txAfterFin['ok']) && empty($examAfterFin['ok'])
);

$addNurse = VetClinicalWorkflowService::addPostFinalizationAddendum($pdo, $mr1, ['visit_id' => $enc1, 'note_body' => 'Owner informed of mild injection-site soreness.'], $nurse['uid'], $nurse['emp_id']);
$addVet = VetClinicalWorkflowService::addPostFinalizationAddendum($pdo, $mr1, ['visit_id' => $enc1, 'note_body' => 'Reviewed vaccine lot log.'], $vet['uid'], $vet['emp_id']);
$addAsst = VetClinicalWorkflowService::addPostFinalizationAddendum($pdo, $mr1, ['visit_id' => $enc1, 'note_body' => 'Blocked'], $assistant['uid'], $assistant['emp_id']);
check(
    'Append-only Addenda enabled for both Vet Nurse and Veterinarian (403 for Vet Assistant)',
    !empty($addNurse['ok']) && !empty($addVet['ok']) && (int)$addAsst['code'] === 403
);

$openAfterFin = VetClinicalWorkflowService::getActiveOpenVisitForPatient($pdo, $p1['pet_id']);
check(
    'Single-Open-Visit invariant satisfied immediately after Nurse finalization (patient unblocked for future bookings)',
    $openAfterFin === null
);

// =========================================================================
// 7. 409 Conflict Guardrails when Section 02 / 03 / 05 / 06 Already Exist
// =========================================================================
// Visit #2 on same lifetime MR (proves lifetime MR continuity!)
$start2 = VetClinicalWorkflowService::startConsultation($pdo, [
    'pet_id' => $p1['pet_id'],
    'customer_id' => $p1['customer_id'],
    'attending_employee_id' => $vet['emp_id'],
    'chief_complaint' => 'Follow-up ear check',
], $vet['uid'], $vet['emp_id']);
check('Visit #2 opens cleanly under the same lifetime MR after Nurse finalization', !empty($start2['ok']) && (int)$start2['medical_record_id'] === $mr1);
$enc2 = (int)$start2['encounter_id'];
VetClinicalWorkflowService::saveEncounterIntake($pdo, $enc2, [
    'intake_status' => 'COMPLETED',
    'presenting_complaint' => 'Ear scratching',
    'weight_kg' => '8.3',
    'temperature_c' => '38.5',
    'heart_rate_bpm' => '98',
    'respiratory_rate_rpm' => '20',
], $nurse['uid'], $nurse['emp_id']);
VetClinicalWorkflowService::saveEncounterVetExam($pdo, $enc2, ['vet_exam_findings' => 'Mild otitis externa'], $vet['uid'], $vet['emp_id']);
$swConflictSec02 = VetClinicalWorkflowService::switchCareTrack($pdo, $mr1, VetClinicalWorkflowService::CARE_TRACK_NURSE_LED, $vet['uid'], $vet['emp_id'], $enc2);
check('409 Conflict when Section 02 exam already exists', (int)($swConflictSec02['code'] ?? 0) === 409, json_encode($swConflictSec02));

// Separate patient for Section 05 lab order 409 check
$p2 = $createPatient($pdo, 'labconflict');
$start3 = VetClinicalWorkflowService::startConsultation($pdo, [
    'pet_id' => $p2['pet_id'],
    'customer_id' => $p2['customer_id'],
    'attending_employee_id' => $vet['emp_id'],
    'chief_complaint' => 'CBC check',
], $vet['uid'], $vet['emp_id']);
$mr3 = (int)$start3['medical_record_id'];
$enc3 = (int)$start3['encounter_id'];
VetClinicalWorkflowService::saveEncounterIntake($pdo, $enc3, [
    'intake_status' => 'COMPLETED',
    'presenting_complaint' => 'Routine CBC',
    'weight_kg' => '6.0',
    'temperature_c' => '38.2',
    'heart_rate_bpm' => '95',
    'respiratory_rate_rpm' => '22',
], $nurse['uid'], $nurse['emp_id']);
VetClinicalWorkflowService::orderDiagnosticTest($pdo, $mr3, [
    'encounter_id' => $enc3,
    'test_name' => 'Complete Blood Count (CBC)',
    'test_category' => 'BLOOD_TEST',
    'testing_location' => 'IN_HOUSE',
], $vet['uid'], $vet['emp_id']);
$swConflictSec05 = VetClinicalWorkflowService::switchCareTrack($pdo, $mr3, VetClinicalWorkflowService::CARE_TRACK_NURSE_LED, $nurse['uid'], $nurse['emp_id'], $enc3);
check('409 Conflict when Section 05 diagnostic test is already ordered', (int)($swConflictSec05['code'] ?? 0) === 409, json_encode($swConflictSec05));

// =========================================================================
// 8. UI & Print Summary View Assertions
// =========================================================================
$consultView = file_get_contents(dirname(__DIR__) . '/app/Views/vetclinic_clinical/consultation.php') ?: '';
$summaryView = file_get_contents(dirname(__DIR__) . '/app/Views/customer_clinical/discharge_summary.php') ?: '';

check('UI: consultation.php renders Nurse-Led Procedure toggle switch in Consultation Actions rail',
    str_contains($consultView, 'data-vc-care-track-toggle')
    && str_contains($consultView, 'role="switch"')
    && str_contains($consultView, 'Nurse-Led Procedure')
);
check('UI: consultation.php renders Skipped · Nurse-Led Procedure badge & Skipped (Nurse-Led) stepper',
    str_contains($consultView, 'Skipped · Nurse-Led Procedure')
    && str_contains($consultView, 'Skipped (Nurse-Led)')
);
check('UI: consultation.php renders Finalize Record / Finalize Visit button & Finalized by header attribution',
    str_contains($consultView, 'Finalize Record')
    && str_contains($consultView, 'Finalize Visit')
    && str_contains($consultView, 'vc-btn-muted-disabled')
    && str_contains($consultView, 'Finalized by')
);
check('UI: discharge_summary.php renders Finalized by [Name] · [Role] attribution',
    str_contains($summaryView, 'Finalized by:')
    && str_contains($summaryView, '$finalizedByRole')
);

echo "\nSummary: {$passed} passed, {$failed} failed.\n";
exit($failed > 0 ? 1 : 0);
