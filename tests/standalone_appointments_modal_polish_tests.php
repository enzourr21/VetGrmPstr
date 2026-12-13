<?php
declare(strict_types=1);

/**
 * PawCariño — Standalone Polish Verification Suite:
 * Appointments Inspect & Start Consultation 2-Step Modal Flow.
 *
 * Targets ONLY an explicitly allowlisted disposable test database (`vetgrpet_test`,
 * `vetgrpet_test_phase2_mysql`, or `vetgrpet_test_regression`).
 */

require_once dirname(__DIR__) . '/app/bootstrap.php';
restore_exception_handler();

use App\Core\Database;
use App\Services\VetClinicalWorkflowService;
use App\Services\VeterinarianClinicalService;

$pdo = Database::pdo();
$dbName = (string)$pdo->query('SELECT DATABASE()')->fetchColumn();
$allowed = ['vetgrpet_test', 'vetgrpet_test_phase2_mysql', 'vetgrpet_test_regression'];
if ($dbName === '' || !in_array($dbName, $allowed, true)) {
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

// Ensure Unit 2 is open today during test run (restored on shutdown)
$todayName = (new DateTimeImmutable('now', new DateTimeZone('Asia/Manila')))->format('l');
$origOh = $pdo->query("SELECT day_of_week, is_open, open_time, close_time FROM operating_hours WHERE business_unit_id = 2 AND day_name = " . $pdo->quote($todayName) . " LIMIT 1")->fetch(PDO::FETCH_ASSOC);
if ($origOh) {
    $pdo->prepare("UPDATE operating_hours SET is_open = 1, open_time = '00:00:00', close_time = '23:59:00' WHERE business_unit_id = 2 AND day_of_week = ?")->execute([(int)$origOh['day_of_week']]);
    register_shutdown_function(static function () use ($pdo, $origOh): void {
        try {
            $pdo->prepare("UPDATE operating_hours SET is_open = ?, open_time = ?, close_time = ? WHERE business_unit_id = 2 AND day_of_week = ?")
                ->execute([(int)$origOh['is_open'], $origOh['open_time'], $origOh['close_time'], (int)$origOh['day_of_week']]);
        } catch (Throwable $e) {
        }
    });
}

// 1. Schema check
check('Schema: consultation_participants table exists', $pdo->query("SHOW TABLES LIKE 'consultation_participants'")->fetchColumn() !== false);

// Helper to create Unit-2 clinical staff
$createStaff = static function (PDO $db, string $first, string $last, string $pos, string $roleName) use ($suffix): array {
    $db->prepare("INSERT INTO user_account (email, username, password_hash, account_status, is_super_admin, email_verified_at) VALUES (?, ?, ?, 'active', 0, NOW())")
        ->execute([strtolower("{$first}.{$last}.{$suffix}@modaltest.local"), strtolower("{$first}_{$last}_{$suffix}"), password_hash('TestPass12345!', PASSWORD_DEFAULT)]);
    $uid = (int)$db->lastInsertId();
    $db->prepare("INSERT INTO employee (user_account_id, business_unit_id, first_name, last_name, position, employee_status) VALUES (?, 2, ?, ?, ?, 'active')")
        ->execute([$uid, $first, $last, $pos]);
    $empId = (int)$db->lastInsertId();
    $roleId = (int)$db->query("SELECT role_id FROM role WHERE role_name = " . $db->quote($roleName) . " LIMIT 1")->fetchColumn();
    $db->prepare("INSERT INTO account_role (user_account_id, role_id, business_unit_id) VALUES (?, ?, 2)")->execute([$uid, $roleId]);
    return ['uid' => $uid, 'emp_id' => $empId];
};

$checkIn = static function (PDO $db, int $empId, int $uid): void {
    $attDate = (new DateTimeImmutable('now', new DateTimeZone('Asia/Manila')))->format('Y-m-d');
    $db->prepare(
        "INSERT INTO employee_attendance (employee_id, business_unit_id, attendance_date, attendance_status, source, request_id, checked_in_at, approved_by_user_id, approved_by_employee_id)
         VALUES (?, 2, ?, 'free', 'manager_self_confirm', NULL, UTC_TIMESTAMP(), ?, ?)
         ON DUPLICATE KEY UPDATE attendance_status = 'free', check_out_time = NULL"
    )->execute([$empId, $attDate, $uid, $empId]);
};

$vet = $createStaff($pdo, 'VetModal', 'Lead', 'Lead Veterinarian', 'VETERINARIAN_WORKSPACE');
$nurseIn = $createStaff($pdo, 'NurseIn', 'Duty', 'Veterinary Nurse', 'VETERINARY_NURSE_WORKSPACE');
$asstOut = $createStaff($pdo, 'AsstOut', 'OffDuty', 'Veterinary Assistant', 'VETERINARY_TECHNICIAN_WORKSPACE');

$checkIn($pdo, $vet['emp_id'], $vet['uid']);
$checkIn($pdo, $nurseIn['emp_id'], $nurseIn['uid']);
// Leave $asstOut NOT checked in

// 2. listCheckedInClinicalStaff returns only checked-in clinical staff, excluding acting user
$checkedInList = VeterinarianClinicalService::listCheckedInClinicalStaff($pdo, $vet['emp_id']);
$checkedInIds = array_column($checkedInList, 'employee_id');
check('listCheckedInClinicalStaff includes checked-in Nurse, excludes acting Vet and unchecked-in Assistant',
    in_array($nurseIn['emp_id'], $checkedInIds, true)
    && !in_array($vet['emp_id'], $checkedInIds, true)
    && !in_array($asstOut['emp_id'], $checkedInIds, true)
);

// 3. Create customer, pet, scheduled appointment (2:00 PM Manila) & walk-in (06:13 UTC = 2:13 PM Manila)
$pdo->prepare("INSERT INTO user_account (email, username, password_hash, account_status, is_super_admin, email_verified_at) VALUES (?, ?, ?, 'active', 0, NOW())")
    ->execute(["owner.modal.{$suffix}@test.local", "owner_m_{$suffix}", password_hash('TestPass12345!', PASSWORD_DEFAULT)]);
$custUid = (int)$pdo->lastInsertId();
$pdo->prepare("INSERT INTO customer (user_account_id, first_name, last_name, phone, customer_status) VALUES (?, 'Modal', 'Owner', '09175551234', 'active')")->execute([$custUid]);
$custId = (int)$pdo->lastInsertId();
$pdo->prepare("INSERT INTO pet (customer_id, pet_name, species, breed, sex, pet_status) VALUES (?, 'Luna', 'Cat', 'Persian', 'female', 'active')")->execute([$custId]);
$petId = (int)$pdo->lastInsertId();

$branchId = (int)$pdo->query("SELECT branch_id FROM branch WHERE business_unit_id = 2 ORDER BY branch_id ASC LIMIT 1")->fetchColumn();
$confirmedId = (int)$pdo->query("SELECT appointment_status_id FROM appointment_status WHERE status_name = 'Confirmed' LIMIT 1")->fetchColumn();

// Scheduled appointment with preferred_time 14:00:00 (2:00 PM Manila)
$pdo->prepare("INSERT INTO appointment (business_unit_id, branch_id, customer_id, appointment_status_id, appointment_type, is_walk_in, preferred_date, preferred_time, appointment_begin) VALUES (2, ?, ?, ?, 'medical', 0, '2026-12-20', '14:00:00', '2026-12-20 06:00:00')")
    ->execute([$branchId, $custId, $confirmedId]);
$schedApptId = (int)$pdo->lastInsertId();
$pdo->prepare("INSERT INTO appointment_pet (appointment_id, pet_id) VALUES (?, ?)")->execute([$schedApptId, $petId]);

$schedDetail = VeterinarianClinicalService::getAppointmentDetail($pdo, $schedApptId, $vet['emp_id'], true);
check('Timezone fix: Scheduled 14:00 appointment displays as 2:00 PM (not 6:00 AM UTC)',
    $schedDetail['ok'] && (string)$schedDetail['appointment']['formatted_time'] === '2:00 PM',
    (string)($schedDetail['appointment']['formatted_time'] ?? '')
);

// Walk-in appointment with walk_in_claimed_at = 2026-12-13 06:13:00 UTC -> must display 2:13 PM Asia/Manila
$pdo->prepare("INSERT INTO appointment (business_unit_id, branch_id, customer_id, appointment_status_id, appointment_type, is_walk_in, walk_in_arrived_at, walk_in_claimed_at, preferred_date, preferred_time) VALUES (2, ?, ?, ?, 'medical', 1, '2026-12-13 06:10:00', '2026-12-13 06:13:00', '2026-12-13', '06:13:00')")
    ->execute([$branchId, $custId, $confirmedId]);
$walkInApptId = (int)$pdo->lastInsertId();
$pdo->prepare("INSERT INTO appointment_pet (appointment_id, pet_id) VALUES (?, ?)")->execute([$walkInApptId, $petId]);

$walkInDetail = VeterinarianClinicalService::getAppointmentDetail($pdo, $walkInApptId, $vet['emp_id'], true);
check('Timezone fix: Walk-in claimed at 06:13 UTC displays as 2:13 PM Asia/Manila',
    $walkInDetail['ok'] && (string)$walkInDetail['appointment']['formatted_time'] === '2:13 PM',
    (string)($walkInDetail['appointment']['formatted_time'] ?? '')
);

// 4. Start consultation + save optional participants without altering attending_employee_id
$startRes = VetClinicalWorkflowService::startConsultation($pdo, [
    'appointment_id' => $schedApptId,
    'pet_id' => $petId,
    'attending_employee_id' => $vet['emp_id'],
], $vet['uid'], $vet['emp_id']);
check('Start consultation succeeds', $startRes['ok']);
$mrId = (int)$startRes['medical_record_id'];

$savedCount = VeterinarianClinicalService::saveConsultationParticipants($pdo, $mrId, [$nurseIn['emp_id']], $vet['uid']);
$attAfter = (int)$pdo->query("SELECT attending_employee_id FROM medical_record WHERE medical_record_id = {$mrId}")->fetchColumn();
check('saveConsultationParticipants persists selected team member without altering attending_employee_id',
    $savedCount === 1 && $attAfter === $vet['emp_id']
);

// 5. listOpenConsultationsForPet formats human-readable status (never raw IN_PROGRESS)
$openConsults = VeterinarianClinicalService::listOpenConsultationsForPet($pdo, $petId);
check('Open consultations return formatted "In Progress" label (never raw IN_PROGRESS) and Asia/Manila time',
    count($openConsults) >= 1
    && (string)$openConsults[0]['status_label'] === 'In Progress'
    && !str_contains((string)$openConsults[0]['status_label'], 'IN_PROGRESS')
    && trim((string)$openConsults[0]['started_at_manila']) !== ''
);

// 6. UI Static Assertions
$apptsView = (string)file_get_contents(dirname(__DIR__) . '/app/Views/vetclinic_vet/appointments.php');
check('UI: In-place Appointment Details & Start Consultation 2-step modal present',
    str_contains($apptsView, 'id="vet-appt-inspect-modal"')
    && str_contains($apptsView, 'id="vet-appt-modal-step1"')
    && str_contains($apptsView, 'id="vet-appt-modal-step2"')
    && str_contains($apptsView, 'Add Employees Involved')
    && str_contains($apptsView, 'Confirm &amp; Open Chart')
    && str_contains($apptsView, 'No other clinical staff are currently checked in.')
);
check('UI: Standalone /vet/clinical/check-in retired from Appointments table & calendar popover',
    !str_contains($apptsView, '/vet/clinical/check-in')
);

echo "\nSummary: {$passed} passed, {$failed} failed.\n";
exit($failed > 0 ? 1 : 0);
