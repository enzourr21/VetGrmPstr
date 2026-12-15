<?php
declare(strict_types=1);

/**
 * PawCariño QA Verification Suite:
 * Vet Assistant Strict RBAC, Attending Clinician Handoff & Overview UI Polish.
 *
 * Targets ONLY an allowlisted disposable test database (`vetgrpet_test`,
 * `vetgrpet_test_phase2_mysql`, or `vetgrpet_test_regression`).
 */

require_once __DIR__ . '/../app/bootstrap.php';

use App\Core\Database;
use App\Services\VetClinicalWorkflowService;
use App\Services\VeterinarianClinicalService;
use App\Services\VetWalkInQueueService;

$pdo = Database::pdo();
$dbName = (string)$pdo->query('SELECT DATABASE()')->fetchColumn();
$allowedTestDatabases = ['vetgrpet_test', 'vetgrpet_test_phase2_mysql', 'vetgrpet_test_regression'];
if ($dbName === '' || !in_array($dbName, $allowedTestDatabases, true)) {
    fwrite(STDERR, "REFUSING TO RUN against non-test database '{$dbName}'.\n");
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
        echo "FAIL: {$label}" . ($detail !== '' ? " ({$detail})" : '') . "\n";
    }
}

$suffix = bin2hex(random_bytes(4));
$branchId = (int)$pdo->query("SELECT branch_id FROM branch WHERE business_unit_id = 2 LIMIT 1")->fetchColumn();
$confirmedStatusId = (int)$pdo->query("SELECT appointment_status_id FROM appointment_status WHERE status_name = 'Confirmed' LIMIT 1")->fetchColumn();
$checkedInStatusId = (int)$pdo->query("SELECT appointment_status_id FROM appointment_status WHERE status_name = 'Checked-In' LIMIT 1")->fetchColumn();
$inProgressStatusId = (int)$pdo->query("SELECT appointment_status_id FROM appointment_status WHERE status_name = 'In Progress' LIMIT 1")->fetchColumn();
$completedStatusId = (int)$pdo->query("SELECT appointment_status_id FROM appointment_status WHERE status_name = 'Completed' LIMIT 1")->fetchColumn();
$expiredStatusId = (int)$pdo->query("SELECT appointment_status_id FROM appointment_status WHERE status_name = 'Expired' LIMIT 1")->fetchColumn();

$createStaff = static function (PDO $db, string $first, string $last, string $position, string $roleName) use ($suffix): array {
    $email = strtolower($first . '.' . $last . '.' . $suffix) . '@vetqa.local';
    $hash = password_hash('TestPass12345!', PASSWORD_DEFAULT);
    $db->prepare("INSERT INTO user_account (email, password_hash, account_status, is_super_admin) VALUES (?, ?, 'active', 0)")
        ->execute([$email, $hash]);
    $uid = (int)$db->lastInsertId();
    $db->prepare(
        "INSERT INTO employee (user_account_id, business_unit_id, first_name, last_name, position, phone, employee_status)
         VALUES (?, 2, ?, ?, ?, '09170000001', 'active')"
    )->execute([$uid, $first, $last, $position]);
    $empId = (int)$db->lastInsertId();
    $roleId = (int)$db->query("SELECT role_id FROM role WHERE role_name = " . $db->quote($roleName) . " LIMIT 1")->fetchColumn();
    $db->prepare("INSERT IGNORE INTO account_role (user_account_id, role_id, business_unit_id) VALUES (?, ?, 2)")
        ->execute([$uid, $roleId]);
    return ['uid' => $uid, 'emp_id' => $empId, 'email' => $email];
};

$vet1 = $createStaff($pdo, 'LeadVet', 'QA', 'Lead Veterinarian', 'VETERINARIAN_WORKSPACE');
$vet2 = $createStaff($pdo, 'AssocVet', 'QA', 'Associate Veterinarian', 'VETERINARIAN_WORKSPACE');
$nurse = $createStaff($pdo, 'Nurse', 'QA', 'Veterinary Nurse', 'VETERINARY_NURSE_WORKSPACE');
$assistant1 = $createStaff($pdo, 'AssistOne', 'QA', 'Veterinary Assistant', 'VETERINARY_TECHNICIAN_WORKSPACE');
$assistant2 = $createStaff($pdo, 'AssistTwo', 'QA', 'Veterinary Assistant', 'VETERINARY_TECHNICIAN_WORKSPACE');

// Create test customer & 3 pets (Pet A = joined via ID, Pet B = walk-in started by assistant1, Pet C = unrelated)
$custEmail = "owner.qa.{$suffix}@vetqa.local";
$pdo->prepare("INSERT INTO user_account (email, password_hash, account_status, is_super_admin) VALUES (?, ?, 'active', 0)")
    ->execute([$custEmail, password_hash('TestPass12345!', PASSWORD_DEFAULT)]);
$custUid = (int)$pdo->lastInsertId();
$pdo->prepare("INSERT INTO customer (user_account_id, first_name, last_name, phone) VALUES (?, 'Owner', 'QA', '09171111111')")
    ->execute([$custUid]);
$custId = (int)$pdo->lastInsertId();

$createPet = static function (PDO $db, int $custId, string $name) use ($suffix): int {
    $db->prepare("INSERT INTO pet (customer_id, pet_name, species, breed, sex, pet_status) VALUES (?, ?, 'Dog', 'Aspin', 'male', 'active')")
        ->execute([$custId, "{$name}_{$suffix}"]);
    return (int)$db->lastInsertId();
};
$petA = $createPet($pdo, $custId, 'PetA');
$petB = $createPet($pdo, $custId, 'PetB');
$petC = $createPet($pdo, $custId, 'PetC');

// Create 3 Unit-2 appointments today:
// Appt A: Checked-In -> Vet1 starts consultation (for Pet A)
// Appt B: Walk-in Checked-In -> Assistant1 starts intake (for Pet B)
// Appt C: Checked-In -> Vet1 starts consultation (for Pet C, UNRELATED to Assistant1)
$createAppt = static function (PDO $db, int $branchId, int $custId, int $petId, int $statusId, bool $isWalkIn, string $time) : int {
    $db->prepare(
        "INSERT INTO appointment (business_unit_id, branch_id, customer_id, appointment_type, is_walk_in, walk_in_arrived_at, preferred_date, preferred_time, appointment_status_id)
         VALUES (2, ?, ?, 'medical', ?, ?, CURDATE(), ?, ?)"
    )->execute([$branchId, $custId, $isWalkIn ? 1 : 0, $isWalkIn ? gmdate('Y-m-d H:i:s', time() - 300) : null, $time, $statusId]);
    $aid = (int)$db->lastInsertId();
    $db->prepare("INSERT INTO appointment_pet (appointment_id, pet_id) VALUES (?, ?)")->execute([$aid, $petId]);
    return $aid;
};

$apptA = $createAppt($pdo, $branchId, $custId, $petA, $checkedInStatusId, false, '09:00:00');
$apptB = $createAppt($pdo, $branchId, $custId, $petB, $checkedInStatusId, true, '10:00:00');
$apptC = $createAppt($pdo, $branchId, $custId, $petC, $checkedInStatusId, false, '11:00:00');

// Vet1 starts Appt A and Appt C
$startA = VetClinicalWorkflowService::startConsultation($pdo, [
    'appointment_id' => $apptA,
    'pet_id' => $petA,
    'attending_employee_id' => $vet1['emp_id'],
], $vet1['uid'], $vet1['emp_id']);
check('Vet 1 starts Appt A consultation', !empty($startA['ok']));
$mrA = (int)$startA['medical_record_id'];
$encA = (int)$startA['encounter_id'];

$startC = VetClinicalWorkflowService::startConsultation($pdo, [
    'appointment_id' => $apptC,
    'pet_id' => $petC,
    'attending_employee_id' => $vet1['emp_id'],
], $vet1['uid'], $vet1['emp_id']);
check('Vet 1 starts Appt C consultation', !empty($startC['ok']));

// ---------------------------------------------------------------------------
// 1. Strict Vet Assistant Appointments & Patients Scoping BEFORE joining any
// ---------------------------------------------------------------------------
$vaListBefore = VeterinarianClinicalService::listAppointments($pdo, $assistant1['emp_id'], false, ['range' => 'all', 'view' => 'calendar'], true);
check('Assistant listAppointments returns 0 rows before joining any appointment', count($vaListBefore['appointments']) === 0);
check('Assistant listAppointments ignores ?view=calendar and forces list mode', $vaListBefore['view_mode'] === 'list');

$vetCalView = VeterinarianClinicalService::listAppointments($pdo, $vet1['emp_id'], false, ['view' => 'calendar'], false);
check('Veterinarian listAppointments preserves calendar mode', $vetCalView['view_mode'] === 'calendar');

$vaOvBefore = VeterinarianClinicalService::getOverviewData($pdo, $assistant1['emp_id'], false, true);
check('Assistant Overview Today Consultations returns 0 rows before joining any', count($vaOvBefore['today_appointments']) === 0);

$vaDetailDenied = VeterinarianClinicalService::getAppointmentDetail($pdo, $apptA, $assistant1['emp_id'], false, true);
check('Assistant getAppointmentDetail returns 403 for unjoined appointment', !$vaDetailDenied['ok'] && (int)$vaDetailDenied['code'] === 403);

$vaPatientsBefore = VeterinarianClinicalService::listPatients($pdo, 'clinic', '', '', $assistant1['emp_id']);
check('Assistant listPatients returns 0 patients before joining any appointment', count($vaPatientsBefore['patients']) === 0 && $vaPatientsBefore['clinic_count'] === 0);
check('Assistant isAssistantInvolvedInPatient is false for unrelated Pet C', !VeterinarianClinicalService::isAssistantInvolvedInPatient($pdo, $petC, $assistant1['emp_id']));

// ---------------------------------------------------------------------------
// 2. Persist Appointment ID entry (Open Active Chart) & Walk-In Intake
// ---------------------------------------------------------------------------
// Simulate Open Active Chart persisting Assistant1 on Appt A
$recPart = VetClinicalWorkflowService::recordEncounterParticipant($pdo, $mrA, $encA, $assistant1['emp_id'], $assistant1['uid']);
check('Persisting Assistant 1 involvement on Appt A succeeds', $recPart === true);
// Idempotent second call
$recPartDup = VetClinicalWorkflowService::recordEncounterParticipant($pdo, $mrA, $encA, $assistant1['emp_id'], $assistant1['uid']);
check('Duplicate involvement insert is idempotent (INSERT IGNORE)', $recPartDup === false);

// Assistant 1 starts walk-in intake on Appt B
$wiStart = VetWalkInQueueService::startWalkInIntake($pdo, $apptB, $assistant1['uid'], $assistant1['emp_id']);
check('Assistant 1 starts walk-in intake on Appt B', !empty($wiStart['ok']));
$mrB = (int)$wiStart['medical_record_id'];
$encB = (int)$wiStart['visit_id'];

$encBRow = $pdo->query("SELECT attending_employee_id FROM clinical_encounter WHERE encounter_id = {$encB}")->fetch();
$mrBRow = $pdo->query("SELECT attending_employee_id FROM medical_record WHERE medical_record_id = {$mrB}")->fetch();
check('Walk-in started by Vet Assistant leaves attending_employee_id NULL', $encBRow['attending_employee_id'] === null && $mrBRow['attending_employee_id'] === null);
check('Walk-in started by Vet Assistant records assistant in consultation_participants', VeterinarianClinicalService::isAssistantInvolvedInEncounter($pdo, $encB, $assistant1['emp_id']));

// Check scoped appointments list now contains ONLY Appt A and Appt B (never Appt C)
$vaListAfter = VeterinarianClinicalService::listAppointments($pdo, $assistant1['emp_id'], false, ['range' => 'all'], true);
$vaApptIds = array_map(static fn(array $r): int => (int)$r['appointment_id'], $vaListAfter['appointments']);
sort($vaApptIds);
$expectedApptIds = [$apptA, $apptB];
sort($expectedApptIds);
check('Assistant listAppointments returns ONLY joined Appt A & started walk-in Appt B (never Appt C)', $vaApptIds === $expectedApptIds, 'got=' . implode(',', $vaApptIds));

$vaDetailAllowed = VeterinarianClinicalService::getAppointmentDetail($pdo, $apptA, $assistant1['emp_id'], false, true);
check('Assistant getAppointmentDetail returns 200 for joined Appt A', $vaDetailAllowed['ok'] && (int)$vaDetailAllowed['code'] === 200);

$vaDetailStillDenied = VeterinarianClinicalService::getAppointmentDetail($pdo, $apptC, $assistant1['emp_id'], false, true);
check('Assistant getAppointmentDetail still returns 403 for unrelated Appt C', !$vaDetailStillDenied['ok'] && (int)$vaDetailStillDenied['code'] === 403);

// Check scoped patients list now contains ONLY Pet A and Pet B (never Pet C)
$vaPatientsAfter = VeterinarianClinicalService::listPatients($pdo, 'clinic', '', '', $assistant1['emp_id']);
$vaPetIds = array_map(static fn(array $r): int => (int)$r['pet_id'], $vaPatientsAfter['patients']);
sort($vaPetIds);
$expectedPetIds = [$petA, $petB];
sort($expectedPetIds);
check('Assistant listPatients returns ONLY Pet A & Pet B (never Pet C)', $vaPetIds === $expectedPetIds, 'got=' . implode(',', $vaPetIds));
check('Assistant isAssistantInvolvedInPatient is true for Pet A & Pet B, false for Pet C',
    VeterinarianClinicalService::isAssistantInvolvedInPatient($pdo, $petA, $assistant1['emp_id'])
    && VeterinarianClinicalService::isAssistantInvolvedInPatient($pdo, $petB, $assistant1['emp_id'])
    && !VeterinarianClinicalService::isAssistantInvolvedInPatient($pdo, $petC, $assistant1['emp_id'])
);

// Veterinarian still sees all 3 pets
$vetPatients = VeterinarianClinicalService::listPatients($pdo, 'clinic', $suffix, '', null);
$vetPetIds = array_map(static fn(array $r): int => (int)$r['pet_id'], $vetPatients['patients']);
check('Veterinarian listPatients still sees all clinic pets including Pet C',
    in_array($petA, $vetPetIds, true) && in_array($petB, $vetPetIds, true) && in_array($petC, $vetPetIds, true)
);

// ---------------------------------------------------------------------------
// 3. Attending Clinician Auto-Assignment Rule
// ---------------------------------------------------------------------------
// Another Vet Assistant joining unassigned Appt B must NOT become attending clinician
$va2Assign = VetClinicalWorkflowService::autoAssignAttendingIfUnassigned($pdo, $mrB, $encB, $assistant2['uid'], $assistant2['emp_id']);
$encBAfterVA2 = $pdo->query("SELECT attending_employee_id FROM clinical_encounter WHERE encounter_id = {$encB}")->fetchColumn();
check('Vet Assistant joining unassigned consultation does NOT trigger attending assignment', $va2Assign === false && $encBAfterVA2 === null);

// Vet Nurse next joins unassigned Appt B -> automatically becomes attending clinician
$nurseAssign = VetClinicalWorkflowService::autoAssignAttendingIfUnassigned($pdo, $mrB, $encB, $nurse['uid'], $nurse['emp_id']);
$encBAfterNurse = (int)$pdo->query("SELECT attending_employee_id FROM clinical_encounter WHERE encounter_id = {$encB}")->fetchColumn();
$apptBClaimedBy = (int)$pdo->query("SELECT walk_in_claimed_by_employee_id FROM appointment WHERE appointment_id = {$apptB}")->fetchColumn();
check('First joining Vet Nurse auto-assigned as attending clinician on unassigned consultation',
    $nurseAssign === true && $encBAfterNurse === $nurse['emp_id'] && $apptBClaimedBy === $nurse['emp_id']
);

// Third clinician (Associate Vet) joining afterward must NOT overwrite attending clinician automatically
$vet2Assign = VetClinicalWorkflowService::autoAssignAttendingIfUnassigned($pdo, $mrB, $encB, $vet2['uid'], $vet2['emp_id']);
$encBAfterVet2 = (int)$pdo->query("SELECT attending_employee_id FROM clinical_encounter WHERE encounter_id = {$encB}")->fetchColumn();
check('Subsequent clinician joining does NOT overwrite already-assigned attending clinician',
    $vet2Assign === false && $encBAfterVet2 === $nurse['emp_id']
);

// ---------------------------------------------------------------------------
// 4. Overview Sorting (Actionable above Finished) & UI Markup Checks
// ---------------------------------------------------------------------------
// Mark Appt A as Expired and verify Appt B (In Progress) sorts BEFORE Appt A (Expired) in Overview
if ($expiredStatusId > 0) {
    $pdo->prepare("UPDATE appointment SET appointment_status_id = ? WHERE appointment_id = ?")
        ->execute([$expiredStatusId, $apptA]);
    $vaOvSorted = VeterinarianClinicalService::getOverviewData($pdo, $assistant1['emp_id'], false, true);
    $sortedIds = array_map(static fn(array $r): int => (int)$r['appointment_id'], $vaOvSorted['today_appointments']);
    check('Overview sorts actionable (In Progress) above finished (Expired)',
        count($sortedIds) === 2 && $sortedIds[0] === $apptB && $sortedIds[1] === $apptA,
        'order=' . implode(',', $sortedIds)
    );
}

// Static view & CSS assertions
$overviewSrc = file_get_contents(__DIR__ . '/../app/Views/vetclinic_vet/overview.php');
$apptsSrc = file_get_contents(__DIR__ . '/../app/Views/vetclinic_vet/appointments.php');
$consultSrc = file_get_contents(__DIR__ . '/../app/Views/vetclinic_clinical/consultation.php');
$cssSrc = file_get_contents(__DIR__ . '/../public/assets/css/app.css');

check('overview.php uses 2-column vet-ov-band-assistant with Open Active Chart on right',
    str_contains($overviewSrc, 'vet-ov-band-assistant')
    && str_contains($overviewSrc, 'vet-ov-metrics-3')
    && str_contains($overviewSrc, "Today's Involved Consultations")
    && str_contains($overviewSrc, 'Awaiting Check-In')
    && str_contains($overviewSrc, 'Active / Checked-In')
);
check('appointments.php hides Week Calendar tab and grid from Vet Assistants',
    str_contains($apptsSrc, 'if (!$isAssistant):')
    && str_contains($apptsSrc, "\$viewMode === 'calendar' && !\$isAssistant")
);
check('consultation.php displays Awaiting Attending Clinician when attending_employee_id is NULL',
    str_contains($consultSrc, 'Awaiting Attending Clinician')
);
check('app.css styles .vet-status-appt-expired pill badge',
    str_contains($cssSrc, '.vet-status-appt-expired')
);

echo "\nSummary: {$passed} passed, {$failed} failed.\n";
exit($failed > 0 ? 1 : 0);
