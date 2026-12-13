<?php
declare(strict_types=1);

/**
 * PawCariño — Pass 2 Verification Suite:
 * Clinical Workspaces, Walk-in Intake & Clinician Ownership.
 *
 * Targets ONLY an explicitly allowlisted disposable test database (`vetgrpet_test`,
 * `vetgrpet_test_phase2_mysql`, or `vetgrpet_test_regression`).
 */

require_once dirname(__DIR__) . '/app/bootstrap.php';
restore_exception_handler();

use App\Controllers\AuthController;
use App\Core\Database;
use App\Services\VetClinicalAuthService;
use App\Services\VetClinicalWorkflowService;
use App\Services\VeterinarianClinicalService;
use App\Services\VetWalkInQueueService;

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

// Helper to create a Unit-2 employee with a specific role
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

    return ['uid' => $uid, 'emp_id' => $empId, 'email' => $email];
};

$vet1 = $createStaff($pdo, 'DocOne', 'Pass2', 'Lead Veterinarian', 'VETERINARIAN_WORKSPACE');
$vet2 = $createStaff($pdo, 'DocTwo', 'Pass2', 'Associate Veterinarian', 'VETERINARIAN_WORKSPACE');
$nurse = $createStaff($pdo, 'NurseOne', 'Pass2', 'Veterinary Nurse', 'VETERINARY_NURSE_WORKSPACE');
$assistant = $createStaff($pdo, 'AssistOne', 'Pass2', 'Assistant Nurse', 'VETERINARY_TECHNICIAN_WORKSPACE');

// Create test customer & pet
$custEmail = "owner.pass2.{$suffix}@vettest.local";
$pdo->prepare(
    "INSERT INTO user_account (email, username, password_hash, account_status, is_super_admin, email_verified_at)
     VALUES (?, ?, ?, 'active', 0, NOW())"
)->execute([$custEmail, "owner_p2_{$suffix}", password_hash('OwnerPass123!', PASSWORD_DEFAULT)]);
$custUid = (int)$pdo->lastInsertId();
$pdo->prepare(
    "INSERT INTO customer (user_account_id, first_name, last_name, phone, customer_status)
     VALUES (?, 'Maria', 'Clara', '09170001111', 'active')"
)->execute([$custUid]);
$custId = (int)$pdo->lastInsertId();
$pdo->prepare(
    "INSERT INTO pet (customer_id, pet_name, species, breed, sex, pet_status)
     VALUES (?, 'Bantay', 'Dog', 'Aspin', 'male', 'active')"
)->execute([$custId]);
$petId = (int)$pdo->lastInsertId();

$confirmedStatusId = (int)$pdo->query("SELECT appointment_status_id FROM appointment_status WHERE status_name = 'Confirmed' LIMIT 1")->fetchColumn();
$pendingStatusId = (int)$pdo->query("SELECT appointment_status_id FROM appointment_status WHERE status_name = 'Pending' LIMIT 1")->fetchColumn();
$branchId = (int)$pdo->query("SELECT branch_id FROM branch WHERE business_unit_id = 2 ORDER BY branch_id ASC LIMIT 1")->fetchColumn();

// ---------------------------------------------------------------------------
// 1. Landing Resolution & Role Tier Helpers
// ---------------------------------------------------------------------------
check('Veterinarian lands on /vetclinic/vet/overview', AuthController::resolveEmployeeLandingFor($pdo, $vet1['uid'], false) === '/vetclinic/vet/overview');
check('Vet Nurse lands on /vetclinic/vet/overview', AuthController::resolveEmployeeLandingFor($pdo, $nurse['uid'], false) === '/vetclinic/vet/overview');
check('Vet Assistant lands on /vetclinic/vet/overview', AuthController::resolveEmployeeLandingFor($pdo, $assistant['uid'], false) === '/vetclinic/vet/overview');

check('resolveClinicianRoleType(vet1) === vet', VetClinicalAuthService::resolveClinicianRoleType($pdo, $vet1['emp_id']) === 'vet');
check('resolveClinicianRoleType(nurse) === nurse', VetClinicalAuthService::resolveClinicianRoleType($pdo, $nurse['emp_id']) === 'nurse');
check('resolveClinicianRoleType(assistant) === assistant', VetClinicalAuthService::resolveClinicianRoleType($pdo, $assistant['emp_id']) === 'assistant');
check('isAttendingEligibleEmployee: Vet=true, Nurse=true, Assistant=false',
    VetClinicalAuthService::isAttendingEligibleEmployee($pdo, $vet1['emp_id']) === true
    && VetClinicalAuthService::isAttendingEligibleEmployee($pdo, $nurse['emp_id']) === true
    && VetClinicalAuthService::isAttendingEligibleEmployee($pdo, $assistant['emp_id']) === false
);

// ---------------------------------------------------------------------------
// 2. Walk-in Start Intake (Vet Assistant) vs Claim Attending Clinician
// ---------------------------------------------------------------------------
$pdo->prepare(
    "INSERT INTO appointment (business_unit_id, branch_id, customer_id, appointment_type, is_walk_in, walk_in_arrived_at, preferred_date, preferred_time, appointment_status_id, notes)
     VALUES (2, ?, ?, 'medical', 1, UTC_TIMESTAMP(), CURDATE(), '10:00:00', ?, ?)"
)->execute([$branchId, $custId, $pendingStatusId, json_encode(['chief_complaint' => 'Limping on right paw'])]);
$walkInApptId = (int)$pdo->lastInsertId();
$pdo->prepare("INSERT INTO appointment_pet (appointment_id, pet_id) VALUES (?, ?)")->execute([$walkInApptId, $petId]);

// Assistant CANNOT claim attending clinician
$badClaim = VetWalkInQueueService::claimWalkIn($pdo, $walkInApptId, $assistant['uid'], $assistant['emp_id']);
check('Vet Assistant blocked from claimWalkIn (403)', !$badClaim['ok'] && (int)$badClaim['code'] === 403);

// Assistant CAN Start Intake -> IN_PROGRESS with attending_employee_id = NULL
$intakeStart = VetWalkInQueueService::startWalkInIntake($pdo, $walkInApptId, $assistant['uid'], $assistant['emp_id']);
check('Vet Assistant Start Intake succeeds', $intakeStart['ok'] && !empty($intakeStart['medical_record_id']));
$mrId = (int)($intakeStart['medical_record_id'] ?? 0);

$mrRow = $pdo->query("SELECT record_status, attending_employee_id FROM medical_record WHERE medical_record_id = {$mrId}")->fetch();
check('Walk-in intake record is IN_PROGRESS with attending_employee_id = NULL',
    $mrRow && $mrRow['record_status'] === 'IN_PROGRESS' && $mrRow['attending_employee_id'] === null
);

// Remains visible on Walk-in Queue with "Intake Started · Needs Clinician"
$queue = VetWalkInQueueService::listWaitingQueue($pdo);
$foundInQueue = null;
foreach ($queue as $qItem) {
    if ((int)$qItem['appointment_id'] === $walkInApptId) {
        $foundInQueue = $qItem;
        break;
    }
}
check('Started walk-in remains visible on Walk-in Queue with Intake Started badge',
    $foundInQueue !== null
    && !empty($foundInQueue['intake_started'])
    && $foundInQueue['queue_status_label'] === 'Intake Started · Needs Clinician'
);

// Assistant writes Section 01 intake
$encId = (int)$pdo->query("SELECT encounter_id FROM clinical_encounter WHERE medical_record_id = {$mrId} LIMIT 1")->fetchColumn();
$sec01Res = VetClinicalWorkflowService::saveEncounterIntake($pdo, $encId, [
    'presenting_complaint' => 'Limping since morning',
    'weight_kg' => '12.5',
    'temperature_c' => '38.6',
    'heart_rate_bpm' => '95',
    'respiratory_rate_rpm' => '24',
    'intake_status' => 'COMPLETED',
], $assistant['uid'], $assistant['emp_id']);
check('Vet Assistant can save Section 01 intake', $sec01Res['ok']);

// Assistant blocked from Sections 02, 03, 05, 06, and Finalize
$a02 = VetClinicalWorkflowService::saveEncounterVetExam($pdo, $encId, ['vet_exam_findings' => 'Test'], $assistant['uid'], $assistant['emp_id']);
$a03 = VetClinicalWorkflowService::recordAssessmentTab($pdo, $mrId, ['assessment_stage' => 'PRELIMINARY', 'diagnosis_or_assessment' => 'Test'], $assistant['uid'], $assistant['emp_id']);
$a05 = VetClinicalWorkflowService::orderDiagnosticTest($pdo, $mrId, ['test_name' => 'CBC', 'test_category' => 'BLOOD_WORK'], $assistant['uid'], $assistant['emp_id']);
$a06 = VetClinicalWorkflowService::saveDischargeInstructions($pdo, $mrId, ['home_care_instructions' => 'Rest'], $assistant['uid'], $assistant['emp_id']);
$aFin = VetClinicalWorkflowService::finalizeConsultation($pdo, $mrId, [], $assistant['uid'], $assistant['emp_id']);
check('Vet Assistant blocked from Sections 02/03/05/06 & Finalize (all 403)',
    !$a02['ok'] && (int)$a02['code'] === 403
    && !$a03['ok'] && (int)$a03['code'] === 403
    && !$a05['ok'] && (int)$a05['code'] === 403
    && !$a06['ok'] && (int)$a06['code'] === 403
    && !$aFin['ok'] && (int)$aFin['code'] === 403
);

// Vet Nurse claims the Intake Started walk-in
$nurseClaim = VetWalkInQueueService::claimWalkIn($pdo, $walkInApptId, $nurse['uid'], $nurse['emp_id']);
check('Vet Nurse claims Intake Started walk-in',
    $nurseClaim['ok'] && (int)$nurseClaim['medical_record_id'] === $mrId
);
$mrAfterClaim = $pdo->query("SELECT attending_employee_id FROM medical_record WHERE medical_record_id = {$mrId}")->fetch();
$encAfterClaim = $pdo->query("SELECT presenting_complaint, intake_recorded_by_employee_id FROM clinical_encounter WHERE encounter_id = {$encId}")->fetch();
check('Claim sets attending_employee_id to Nurse and preserves Assistant Section 01 intake',
    (int)$mrAfterClaim['attending_employee_id'] === $nurse['emp_id']
    && $encAfterClaim['presenting_complaint'] === 'Limping since morning'
    && (int)$encAfterClaim['intake_recorded_by_employee_id'] === $assistant['emp_id']
);

// Walk-in removed from unassigned queue
$queueAfterClaim = VetWalkInQueueService::listWaitingQueue($pdo);
$stillInQueue = false;
foreach ($queueAfterClaim as $qItem) {
    if ((int)$qItem['appointment_id'] === $walkInApptId) {
        $stillInQueue = true;
    }
}
check('Claimed walk-in removed from unassigned Walk-in Queue', !$stillInQueue);

// Double-claim prevented (409)
$doubleClaim = VetWalkInQueueService::claimWalkIn($pdo, $walkInApptId, $vet1['uid'], $vet1['emp_id']);
check('Concurrent/duplicate claimWalkIn rejected with 409', !$doubleClaim['ok'] && (int)$doubleClaim['code'] === 409);

// ---------------------------------------------------------------------------
// 3. Join Consultation & Automatic Attending Promotion
// ---------------------------------------------------------------------------
// Vet 1 joins Nurse's consultation and saves Section 02 -> promotes attending_employee_id to Vet 1
$vet1Exam = VetClinicalWorkflowService::saveEncounterVetExam($pdo, $encId, [
    'vet_exam_findings' => 'Mild soft tissue swelling on right forelimb.',
], $vet1['uid'], $vet1['emp_id']);
check('Veterinarian 1 saves Section 02 on Nurse consultation', $vet1Exam['ok']);

$mrAfterPromo = $pdo->query("SELECT attending_employee_id FROM medical_record WHERE medical_record_id = {$mrId}")->fetch();
$encAfterPromo = $pdo->query("SELECT intake_recorded_by_employee_id, examined_by_employee_id FROM clinical_encounter WHERE encounter_id = {$encId}")->fetch();
check('Automatic Attending Promotion updates attending_employee_id to Vet 1 while preserving prior attribution',
    (int)$mrAfterPromo['attending_employee_id'] === $vet1['emp_id']
    && (int)$encAfterPromo['intake_recorded_by_employee_id'] === $assistant['emp_id']
    && (int)$encAfterPromo['examined_by_employee_id'] === $vet1['emp_id']
);

// Vet 2 joins Vet 1's consultation and saves Section 03 -> stamps Vet 2, keeps Vet 1 as attending
$vet2Assess = VetClinicalWorkflowService::recordAssessmentTab($pdo, $mrId, [
    'assessment_stage' => 'PRELIMINARY',
    'diagnosis_or_assessment' => 'Suspected sprain',
    'care_plan' => 'Rest and anti-inflammatory',
], $vet2['uid'], $vet2['emp_id']);
check('Veterinarian 2 joins Vet 1 consultation and saves Section 03', $vet2Assess['ok']);
$mrAfterVet2 = $pdo->query("SELECT attending_employee_id FROM medical_record WHERE medical_record_id = {$mrId}")->fetch();
$revActor = (int)$pdo->query("SELECT actor_employee_id FROM medical_record_revision WHERE medical_record_id = {$mrId} ORDER BY revision_id DESC LIMIT 1")->fetchColumn();
check('Vet 2 collaborative save stamps Vet 2 on revision while Vet 1 remains attending_employee_id',
    (int)$mrAfterVet2['attending_employee_id'] === $vet1['emp_id']
    && $revActor === $vet2['emp_id']
);

// Nurse joining Vet 1's consultation: can write Section 04, cannot finalize, does not alter attending
$nurseTx = VetClinicalWorkflowService::addTreatment($pdo, $mrId, [
    'encounter_id' => $encId,
    'treatment_type' => 'PROCEDURE',
    'treatment_name' => 'Cold compress application',
], $nurse['uid'], $nurse['emp_id']);
$nurseFin = VetClinicalWorkflowService::finalizeConsultation($pdo, $mrId, [], $nurse['uid'], $nurse['emp_id']);
$mrAfterNurse = $pdo->query("SELECT attending_employee_id FROM medical_record WHERE medical_record_id = {$mrId}")->fetch();
check('Vet Nurse joining Vet consultation can write Section 04, cannot finalize, keeps Vet attending',
    $nurseTx['ok']
    && !$nurseFin['ok'] && (int)$nurseFin['code'] === 403
    && (int)$mrAfterNurse['attending_employee_id'] === $vet1['emp_id']
);

// ---------------------------------------------------------------------------
// 4. Scheduled Appointment Transition Guards (Confirmed -> In Progress)
// ---------------------------------------------------------------------------
$pdo->prepare(
    "INSERT INTO appointment (business_unit_id, branch_id, customer_id, appointment_type, is_walk_in, preferred_date, preferred_time, appointment_status_id)
     VALUES (2, ?, ?, 'medical', 0, CURDATE(), '14:00:00', ?)"
)->execute([$branchId, $custId, $confirmedStatusId]);
$schedApptId = (int)$pdo->lastInsertId();
$pdo->prepare("INSERT INTO appointment_pet (appointment_id, pet_id) VALUES (?, ?)")->execute([$schedApptId, $petId]);

$assistStartSched = VeterinarianClinicalService::updateConsultationStatus($pdo, $schedApptId, 'In Progress', $assistant['uid'], $assistant['emp_id'], false);
check('Vet Assistant blocked from transitioning scheduled Confirmed -> In Progress (403)',
    !$assistStartSched['ok'] && (int)$assistStartSched['code'] === 403
);

$nurseStartSched = VeterinarianClinicalService::updateConsultationStatus($pdo, $schedApptId, 'In Progress', $nurse['uid'], $nurse['emp_id'], false);
check('Vet Nurse can transition scheduled Confirmed -> In Progress', $nurseStartSched['ok']);

// ---------------------------------------------------------------------------
// 5. Navigation Template Verification
// ---------------------------------------------------------------------------
$layoutSrc = (string)file_get_contents(dirname(__DIR__) . '/app/Views/layout.php');
check('layout.php removes Prescriptions from Veterinarian top nav', !str_contains($layoutSrc, 'href="/vetclinic/vet/prescriptions"'));
check('layout.php removes Pending Follow-Up from Veterinarian top nav', !str_contains($layoutSrc, 'href="/vet/clinical/pending-followup"'));
check('layout.php adds Employees to Veterinarian top nav', str_contains($layoutSrc, 'href="/vetclinic/vet/employees"'));

echo "\nSummary: {$passed} passed, {$failed} failed.\n";
exit($failed > 0 ? 1 : 0);
