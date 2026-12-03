<?php
declare(strict_types=1);

/**
 * Focused In-Process Regression Tests for Grooming Stage 2, Checkpoint 2:
 *  - Grooming confirmation seeds missing performed_service rows with performer_employee_id = NULL & is idempotent
 *  - Grooming acceptance, walk-in creation, and reassignment paths do not assign employees
 *  - Grooming billing (settleBilling) and appointment completion (completeAppointment) do not mutate performed_status
 *  - Veterinary assignment, cancellation, and completion behavior remain intact
 *  - Salon Worker appointment visibility uses appointment_grooming_participant (not performer_employee_id) & read-only
 *  - Grooming cancellations cancel only pending & in_progress services, preserve completed services, log actual changes with actor attribution, and never create participation
 *  - Grooming workload / Occupied assignment assumptions removed while preserving manual work_status
 *
 * Strictly database-free and server-free: uses direct calls, an in-memory PDO double, and controller method verification.
 */

if (!defined('APP_ROOT')) {
    define('APP_ROOT', dirname(__DIR__));
}

require_once APP_ROOT . '/app/Core/Core.php';
require_once APP_ROOT . '/app/Models/Units.php';
require_once APP_ROOT . '/app/Models/Audit.php';
require_once APP_ROOT . '/app/Controllers/StaffController.php';

use App\Controllers\StaffController;

$passed = 0;
$failed = 0;

function check(string $label, bool $ok, string $detail = ''): void
{
    global $passed, $failed;
    if ($ok) {
        $passed++;
        echo "PASS: {$label}\n";
    } else {
        $failed++;
        echo "FAIL: {$label}" . ($detail !== '' ? " [{$detail}]" : '') . "\n";
    }
}

final class Checkpoint2FakePdo extends PDO
{
    public array $appointmentPets = [];
    public array $requestedServices = [];
    public array $performedServices = [];
    public array $employees = [];
    public array $participants = [];
    public array $progressLogs = [];
    public array $executedSql = [];
    public int $nextPsId = 500;
    public int $nextLogId = 900;

    public function __construct() {}

    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        $pdo = $this;
        return new class($pdo, $query) extends PDOStatement {
            private array $rows = [];
            private int $idx = 0;
            private int $affected = 0;

            public function __construct(
                private Checkpoint2FakePdo $pdo,
                private string $sql
            ) {}

            public function execute(?array $params = null): bool
            {
                $params = $params ?? [];
                $this->rows = [];
                $this->idx = 0;
                $this->affected = 0;
                $this->pdo->executedSql[] = $this->sql;

                // 1. Seed missing performed_service rows (INSERT ... SELECT ... NOT EXISTS)
                if (stripos($this->sql, 'INSERT INTO performed_service') !== false && stripos($this->sql, 'NOT EXISTS') !== false) {
                    $apptId = (int)$params[0];
                    $apIds = [];
                    foreach ($this->pdo->appointmentPets as $ap) {
                        if ((int)$ap['appointment_id'] === $apptId) {
                            $apIds[] = (int)$ap['appointment_pet_id'];
                        }
                    }
                    foreach ($this->pdo->requestedServices as $rps) {
                        if (!in_array((int)$rps['appointment_pet_id'], $apIds, true)) {
                            continue;
                        }
                        if (($rps['request_status'] ?? 'approved') === 'declined') {
                            continue;
                        }
                        $exists = false;
                        foreach ($this->pdo->performedServices as $ps) {
                            if ((int)$ps['appointment_pet_id'] !== (int)$rps['appointment_pet_id']) {
                                continue;
                            }
                            if (
                                (int)($ps['requested_pet_service_id'] ?? 0) === (int)$rps['requested_pet_service_id']
                                || ($ps['requested_pet_service_id'] === null && (int)$ps['service_id'] === (int)$rps['service_id'])
                            ) {
                                $exists = true;
                                break;
                            }
                        }
                        if (!$exists) {
                            $newId = $this->pdo->nextPsId++;
                            $this->pdo->performedServices[$newId] = [
                                'performed_service_id' => $newId,
                                'requested_pet_service_id' => (int)$rps['requested_pet_service_id'],
                                'appointment_pet_id' => (int)$rps['appointment_pet_id'],
                                'service_id' => (int)$rps['service_id'],
                                'performed_price' => (float)$rps['requested_price'],
                                'quantity' => 1,
                                'performed_status' => 'pending',
                                'performer_employee_id' => null,
                            ];
                            $this->affected++;
                        }
                    }
                    return true;
                }

                // 2. Employee lookup for cancellation actor attribution
                if (stripos($this->sql, 'SELECT employee_id, position') !== false && stripos($this->sql, 'FROM employee') !== false) {
                    $uid = (int)$params[0];
                    $unitId = (int)$params[1];
                    foreach ($this->pdo->employees as $emp) {
                        if ((int)$emp['user_account_id'] === $uid && (int)$emp['business_unit_id'] === $unitId) {
                            $this->rows[] = ['employee_id' => (int)$emp['employee_id'], 'position' => $emp['position']];
                            break;
                        }
                    }
                    return true;
                }

                // 3. Select pending/in_progress performed_service rows FOR UPDATE
                if (stripos($this->sql, 'FROM performed_service ps') !== false && stripos($this->sql, "IN ('pending', 'in_progress')") !== false && stripos($this->sql, 'FOR UPDATE') !== false) {
                    $apptId = (int)$params[0];
                    $apIds = [];
                    foreach ($this->pdo->appointmentPets as $ap) {
                        if ((int)$ap['appointment_id'] === $apptId) {
                            $apIds[] = (int)$ap['appointment_pet_id'];
                        }
                    }
                    foreach ($this->pdo->performedServices as $ps) {
                        if (
                            in_array((int)$ps['appointment_pet_id'], $apIds, true)
                            && in_array($ps['performed_status'], ['pending', 'in_progress'], true)
                        ) {
                            $this->rows[] = [
                                'performed_service_id' => (int)$ps['performed_service_id'],
                                'appointment_pet_id' => (int)$ps['appointment_pet_id'],
                                'performed_status' => (string)$ps['performed_status'],
                            ];
                        }
                    }
                    usort($this->rows, fn($a, $b) => $a['performed_service_id'] <=> $b['performed_service_id']);
                    return true;
                }

                // 4. Update single performed_service to cancelled
                if (stripos($this->sql, 'UPDATE performed_service') !== false && stripos($this->sql, "performed_status = 'cancelled'") !== false) {
                    $psId = (int)$params[0];
                    if (
                        isset($this->pdo->performedServices[$psId])
                        && in_array($this->pdo->performedServices[$psId]['performed_status'], ['pending', 'in_progress'], true)
                    ) {
                        $this->pdo->performedServices[$psId]['performed_status'] = 'cancelled';
                        $this->affected = 1;
                    }
                    return true;
                }

                // 5. Insert performed_service_progress_log
                if (stripos($this->sql, 'INSERT INTO performed_service_progress_log') !== false) {
                    $this->pdo->progressLogs[] = [
                        'progress_log_id' => $this->pdo->nextLogId++,
                        'performed_service_id' => (int)$params[0],
                        'appointment_pet_id' => (int)$params[1],
                        'appointment_id' => (int)$params[2],
                        'business_unit_id' => (int)$params[3],
                        'previous_status' => (string)$params[4],
                        'new_status' => 'cancelled',
                        'actor_user_id' => (int)$params[5],
                        'actor_employee_id' => $params[6] !== null ? (int)$params[6] : null,
                        'actor_position_snapshot' => $params[7],
                        'is_correction' => 0,
                        'correction_reason' => null,
                        'notes' => (string)$params[8],
                    ];
                    $this->affected = 1;
                    return true;
                }

                // 6. Read-only worker participation check
                if (stripos($this->sql, 'FROM appointment_grooming_participant') !== false) {
                    $apptId = (int)$params[0];
                    $unitId = (int)$params[1];
                    $empId = (int)$params[2];
                    foreach ($this->pdo->participants as $p) {
                        if (
                            (int)$p['appointment_id'] === $apptId
                            && (int)$p['business_unit_id'] === $unitId
                            && (int)$p['employee_id'] === $empId
                        ) {
                            $this->rows[] = ['1' => 1];
                            break;
                        }
                    }
                    return true;
                }

                return true;
            }

            public function fetch(int $mode = PDO::FETCH_DEFAULT, int $cursorOrientation = PDO::FETCH_ORI_NEXT, int $cursorOffset = 0): mixed
            {
                if (!isset($this->rows[$this->idx])) {
                    return false;
                }
                return $this->rows[$this->idx++];
            }

            public function fetchAll(int $mode = PDO::FETCH_DEFAULT, mixed ...$args): array
            {
                return $this->rows;
            }

            public function fetchColumn(int $column = 0): mixed
            {
                $row = $this->fetch();
                if (!is_array($row)) {
                    return false;
                }
                $vals = array_values($row);
                return $vals[$column] ?? false;
            }

            public function rowCount(): int
            {
                return $this->affected;
            }
        };
    }
}

$extractMethod = static function (string $src, string $methodName): string {
    $pattern = '/(?:public|private|protected)\s+(?:static\s+)?function\s+' . preg_quote($methodName, '/') . '\([^)]*\)[^{]*\{(.*?)\n    \}/s';
    return preg_match($pattern, $src, $m) ? $m[1] : '';
};

$groomRecSrc = (string)file_get_contents(APP_ROOT . '/app/Controllers/GroomingReceptionistController.php');
$staffSrc = (string)file_get_contents(APP_ROOT . '/app/Controllers/StaffController.php');
$mgrSrc = (string)file_get_contents(APP_ROOT . '/app/Controllers/ManagerController.php');

echo "=== 1. Grooming Confirmation Seeding (NULL Performer & Idempotency) ===\n";

$pdo = new Checkpoint2FakePdo();
$pdo->appointmentPets = [
    ['appointment_pet_id' => 10, 'appointment_id' => 42],
    ['appointment_pet_id' => 11, 'appointment_id' => 42],
];
$pdo->requestedServices = [
    ['requested_pet_service_id' => 101, 'appointment_pet_id' => 10, 'service_id' => 1, 'requested_price' => 25.00, 'request_status' => 'approved'],
    ['requested_pet_service_id' => 102, 'appointment_pet_id' => 10, 'service_id' => 3, 'requested_price' => 8.00, 'request_status' => 'approved'],
    ['requested_pet_service_id' => 103, 'appointment_pet_id' => 11, 'service_id' => 2, 'requested_price' => 55.00, 'request_status' => 'approved'],
    ['requested_pet_service_id' => 104, 'appointment_pet_id' => 11, 'service_id' => 4, 'requested_price' => 10.00, 'request_status' => 'declined'],
];
// Pre-existing historical row for requested_pet_service_id=101 with historical performer_employee_id=6
$pdo->performedServices[499] = [
    'performed_service_id' => 499,
    'requested_pet_service_id' => 101,
    'appointment_pet_id' => 10,
    'service_id' => 1,
    'performed_price' => 25.00,
    'quantity' => 1,
    'performed_status' => 'pending',
    'performer_employee_id' => 6,
];

$seeded1 = StaffController::seedMissingGroomingPerformedServices($pdo, 42);
check('First seeding inserts only the 2 missing non-declined rows (skips existing row and declined row)', $seeded1 === 2 && count($pdo->performedServices) === 3);

$newlySeededNull = true;
foreach ($pdo->performedServices as $psId => $ps) {
    if ($psId !== 499 && ($ps['performer_employee_id'] !== null || $ps['performed_status'] !== 'pending')) {
        $newlySeededNull = false;
    }
}
check('Newly seeded Grooming performed_service rows have performer_employee_id = NULL and performed_status = pending', $newlySeededNull);
check('Historical performed_service row performer_employee_id is preserved untouched', $pdo->performedServices[499]['performer_employee_id'] === 6);

$seeded2 = StaffController::seedMissingGroomingPerformedServices($pdo, 42);
check('Repeated seeding is idempotent (0 duplicates created on second call)', $seeded2 === 0 && count($pdo->performedServices) === 3);

echo "\n=== 2. Acceptance, Walk-in & Reassignment Paths Remove Grooming Assignment ===\n";

$acceptBody = $extractMethod($groomRecSrc, 'acceptRequest');
$walkInBody = $extractMethod($groomRecSrc, 'createWalkIn');
$staffSetStatusBody = $extractMethod($staffSrc, 'setStatus');
$staffReassignBody = $extractMethod($staffSrc, 'reassignAppointment');
$mgrReassignBody = $extractMethod($mgrSrc, 'reassignAppointment');

check(
    'GroomingReceptionistController::acceptRequest() removes auto-assignment and calls idempotent seedMissingGroomingPerformedServices()',
    $acceptBody !== ''
        && !str_contains($acceptBody, 'findQualifiedEmployeeForServices')
        && !str_contains($acceptBody, 'SET ps.performer_employee_id')
        && str_contains($acceptBody, 'StaffController::seedMissingGroomingPerformedServices($this->db, $id)')
);
check(
    'GroomingReceptionistController::createWalkIn() removes auto-assignment and inserts performer_employee_id = NULL',
    $walkInBody !== ''
        && !str_contains($walkInBody, 'findQualifiedEmployeeForServices')
        && str_contains($walkInBody, "VALUES (?, ?, ?, ?, 1, 'pending', NULL)")
);
check(
    'GroomingReceptionistController::findQualifiedEmployeeForServices() has been removed',
    !str_contains($groomRecSrc, 'findQualifiedEmployeeForServices')
);
check(
    'StaffController::setStatus() seeds missing performed_service rows when confirming Grooming appointments',
    $staffSetStatusBody !== ''
        && str_contains($staffSetStatusBody, "if (\$target === 'Confirmed')")
        && str_contains($staffSetStatusBody, 'self::seedMissingGroomingPerformedServices($this->db, $id)')
);
check(
    'StaffController::reassignAppointment() blocks Grooming reassignment without mutating performed_service',
    $staffReassignBody !== ''
        && !str_contains($staffReassignBody, 'UPDATE performed_service')
        && str_contains($staffReassignBody, 'no longer use per-employee assignment or reassignment')
);
check(
    'ManagerController::reassignAppointment() rejects Grooming reassignment while preserving Veterinary clinician reassignment',
    $mgrReassignBody !== ''
        && str_contains($mgrReassignBody, 'if (!$isVet)')
        && str_contains($mgrReassignBody, 'no longer use per-employee assignment or reassignment')
        && str_contains($mgrReassignBody, "Lead Veterinarian")
        && str_contains($mgrReassignBody, 'SET ps.performer_employee_id = ?')
);

echo "\n=== 3. Decoupled Billing & Appointment Completion (Vet Preserved) ===\n";

$settleBody = $extractMethod($groomRecSrc, 'settleBilling');
$completeBody = $extractMethod($mgrSrc, 'completeAppointment');

check(
    'GroomingReceptionistController::settleBilling() does NOT update performed_service.performed_status while keeping invoice/payment/appointment completion',
    $settleBody !== ''
        && !str_contains($settleBody, 'UPDATE performed_service')
        && !str_contains($settleBody, "performed_status = 'completed'")
        && str_contains($settleBody, 'INSERT INTO service_invoice')
        && str_contains($settleBody, 'INSERT INTO payment')
        && str_contains($settleBody, 'UPDATE appointment')
);
check(
    'ManagerController::completeAppointment() guards performed_service completion strictly to Veterinary Clinic (unit 2)',
    $completeBody !== ''
        && str_contains($completeBody, 'if ((int)$unitId === Units::vetClinicId())')
        && str_contains($completeBody, "SET ps.performed_status = 'completed'")
        && str_contains($completeBody, 'UPDATE appointment')
);

echo "\n=== 4. Participant-Based Salon Worker Visibility (Read-Only) ===\n";

[$allSql, $allArgs] = StaffController::buildAppointmentsListQuery(3, true, 6, '');
[$workerSql, $workerArgs] = StaffController::buildAppointmentsListQuery(3, false, 6, 'Confirmed');

check(
    'All-access list query (Receptionist/BM/Super Admin) retains unfiltered Grooming visibility',
    !str_contains($allSql, 'appointment_grooming_participant')
        && !str_contains($allSql, 'performer_employee_id')
        && $allArgs === [3]
);
check(
    'SALON_WORKER list query filters strictly via appointment_grooming_participant and never performer_employee_id',
    str_contains($workerSql, 'FROM appointment_grooming_participant agp')
        && str_contains($workerSql, 'agp.business_unit_id = a.business_unit_id')
        && str_contains($workerSql, 'agp.employee_id = ?')
        && !str_contains($workerSql, 'performer_employee_id')
        && $workerArgs === [3, 6, 'Confirmed']
);

$pdo->participants = [
    ['appointment_id' => 42, 'business_unit_id' => 3, 'employee_id' => 8],
];
$partCountBefore = count($pdo->participants);
$sqlCountBefore = count($pdo->executedSql);

check('Worker who participated in appointment #42 passes workerHasParticipation()', StaffController::workerHasParticipation($pdo, 42, 3, 8) === true);
check('Worker with historical performer_employee_id=6 but NO participation row is denied by workerHasParticipation()', StaffController::workerHasParticipation($pdo, 42, 3, 6) === false);
check('Cross-unit participation check returns false', StaffController::workerHasParticipation($pdo, 42, 2, 8) === false);

$newSqls = array_slice($pdo->executedSql, $sqlCountBefore);
$anyWriteOnView = false;
foreach ($newSqls as $q) {
    if (preg_match('/^\s*(INSERT|UPDATE|DELETE)\b/i', ltrim($q))) {
        $anyWriteOnView = true;
    }
}
check('Viewing/checking worker participation is strictly read-only and creates zero participation rows', !$anyWriteOnView && count($pdo->participants) === $partCountBefore);

echo "\n=== 5. Grooming Cancellation Consistency & Progress-Log Attribution ===\n";

$cancelPdo = new Checkpoint2FakePdo();
$cancelPdo->employees = [
    ['employee_id' => 12, 'user_account_id' => 70, 'business_unit_id' => 3, 'position' => 'Receptionist'],
    ['employee_id' => 15, 'user_account_id' => 75, 'business_unit_id' => 3, 'position' => 'Business Manager — Grooming Services'],
];
$cancelPdo->appointmentPets = [
    ['appointment_pet_id' => 20, 'appointment_id' => 88],
    ['appointment_pet_id' => 21, 'appointment_id' => 89],
];
$cancelPdo->performedServices = [
    601 => ['performed_service_id' => 601, 'requested_pet_service_id' => 1, 'appointment_pet_id' => 20, 'service_id' => 1, 'performed_price' => 25.00, 'quantity' => 1, 'performed_status' => 'pending', 'performer_employee_id' => null],
    602 => ['performed_service_id' => 602, 'requested_pet_service_id' => 2, 'appointment_pet_id' => 20, 'service_id' => 2, 'performed_price' => 55.00, 'quantity' => 1, 'performed_status' => 'in_progress', 'performer_employee_id' => null],
    603 => ['performed_service_id' => 603, 'requested_pet_service_id' => 3, 'appointment_pet_id' => 20, 'service_id' => 3, 'performed_price' => 8.00, 'quantity' => 1, 'performed_status' => 'completed', 'performer_employee_id' => null],
    604 => ['performed_service_id' => 604, 'requested_pet_service_id' => 4, 'appointment_pet_id' => 20, 'service_id' => 4, 'performed_price' => 10.00, 'quantity' => 1, 'performed_status' => 'cancelled', 'performer_employee_id' => null],
    // Second appointment cancelled by Business Manager
    605 => ['performed_service_id' => 605, 'requested_pet_service_id' => 5, 'appointment_pet_id' => 21, 'service_id' => 1, 'performed_price' => 25.00, 'quantity' => 1, 'performed_status' => 'in_progress', 'performer_employee_id' => null],
    606 => ['performed_service_id' => 606, 'requested_pet_service_id' => 6, 'appointment_pet_id' => 21, 'service_id' => 2, 'performed_price' => 55.00, 'quantity' => 1, 'performed_status' => 'completed', 'performer_employee_id' => null],
];

$changedRec = StaffController::cancelGroomingPerformedServices($cancelPdo, 88, 70, 'Owner rescheduled');
check('Receptionist cancellation updates ONLY pending & in_progress rows (2 changed)', $changedRec === 2);
check(
    'Pending (601) and in_progress (602) become cancelled; completed (603) and already-cancelled (604) stay unchanged',
    $cancelPdo->performedServices[601]['performed_status'] === 'cancelled'
        && $cancelPdo->performedServices[602]['performed_status'] === 'cancelled'
        && $cancelPdo->performedServices[603]['performed_status'] === 'completed'
        && $cancelPdo->performedServices[604]['performed_status'] === 'cancelled'
);
check(
    'Progress log records exact 2 actual transitions with Receptionist actor_user_id, actor_employee_id, and position snapshot',
    count($cancelPdo->progressLogs) === 2
        && $cancelPdo->progressLogs[0]['performed_service_id'] === 601
        && $cancelPdo->progressLogs[0]['previous_status'] === 'pending'
        && $cancelPdo->progressLogs[0]['new_status'] === 'cancelled'
        && $cancelPdo->progressLogs[0]['actor_user_id'] === 70
        && $cancelPdo->progressLogs[0]['actor_employee_id'] === 12
        && $cancelPdo->progressLogs[0]['actor_position_snapshot'] === 'Receptionist'
        && $cancelPdo->progressLogs[1]['performed_service_id'] === 602
        && $cancelPdo->progressLogs[1]['previous_status'] === 'in_progress'
        && $cancelPdo->progressLogs[1]['new_status'] === 'cancelled'
        && $cancelPdo->progressLogs[1]['is_correction'] === 0
        && $cancelPdo->progressLogs[1]['correction_reason'] === null
);

$changedBm = StaffController::cancelGroomingPerformedServices($cancelPdo, 89, 75, 'Salon maintenance');
check(
    'Business Manager cancellation cancels in_progress (605), preserves completed (606), and attributes Business Manager employee_id & position snapshot',
    $changedBm === 1
        && $cancelPdo->performedServices[605]['performed_status'] === 'cancelled'
        && $cancelPdo->performedServices[606]['performed_status'] === 'completed'
        && count($cancelPdo->progressLogs) === 3
        && $cancelPdo->progressLogs[2]['performed_service_id'] === 605
        && $cancelPdo->progressLogs[2]['actor_employee_id'] === 15
        && $cancelPdo->progressLogs[2]['actor_position_snapshot'] === 'Business Manager — Grooming Services'
);

// Super Admin without unit-3 employee record safely logs NULL actor_employee_id with fallback snapshot
$cancelPdo->performedServices[607] = [
    'performed_service_id' => 607, 'requested_pet_service_id' => 7, 'appointment_pet_id' => 21, 'service_id' => 5,
    'performed_price' => 30.00, 'quantity' => 1, 'performed_status' => 'pending', 'performer_employee_id' => null,
];
$changedSuper = StaffController::cancelGroomingPerformedServices($cancelPdo, 89, 1, 'Admin override', 'Super Administrator');
check(
    'Super Admin cancellation without unit-3 employee row logs actor_employee_id = NULL with Super Administrator snapshot',
    $changedSuper === 1
        && $cancelPdo->progressLogs[3]['actor_user_id'] === 1
        && $cancelPdo->progressLogs[3]['actor_employee_id'] === null
        && $cancelPdo->progressLogs[3]['actor_position_snapshot'] === 'Super Administrator'
);
check('Cancellation creates ZERO rows in appointment_grooming_participant', count($cancelPdo->participants) === 0);

$staffCancelBody = $extractMethod($staffSrc, 'cancelAppointment');
$mgrCancelBody = $extractMethod($mgrSrc, 'cancelAppointment');
check(
    'StaffController::cancelAppointment() and setStatus(Cancelled) both delegate to cancelGroomingPerformedServices()',
    str_contains($staffCancelBody, 'self::cancelGroomingPerformedServices(')
        && str_contains($staffSetStatusBody, 'self::cancelGroomingPerformedServices(')
);
check(
    'ManagerController::cancelAppointment() uses cancelGroomingPerformedServices() for Grooming while preserving Veterinary cancellation SQL',
    str_contains($mgrCancelBody, 'if ($isVet)')
        && str_contains($mgrCancelBody, "SET ps.performed_status = 'cancelled'")
        && str_contains($mgrCancelBody, 'StaffController::cancelGroomingPerformedServices(')
);

echo "\n=== 6. Assignment-Based Workload & Occupied Assumptions Removed ===\n";

$grOverviewBody = $extractMethod($groomRecSrc, 'overview');
$grEmployeesBody = $extractMethod($groomRecSrc, 'employees');
$grHydrateBody = $extractMethod($groomRecSrc, 'hydrateAppointmentDetails');
$mgrEmployeesPresentBody = $extractMethod($mgrSrc, 'fetchGroomingEmployeesPresent');
$mgrHydrateGroomBody = $extractMethod($mgrSrc, 'hydrateGroomingAppointmentDetails');
$mgrEmployeesBody = $extractMethod($mgrSrc, 'employees');

check(
    'GroomingReceptionistController overview/employees/hydrate no longer query performer_employee_id or active/today_assignments',
    !str_contains($grOverviewBody, 'ps.performer_employee_id')
        && !str_contains($grOverviewBody, 'active_assignments')
        && !str_contains($grEmployeesBody, 'ps.performer_employee_id')
        && !str_contains($grEmployeesBody, 'today_assignments')
        && !str_contains($grHydrateBody, 'ps.performer_employee_id')
        && str_contains($grHydrateBody, 'appointment_grooming_participant')
);
check(
    'ManagerController::fetchGroomingEmployeesPresent() removes Occupied/performer_employee_id and preserves manual work_status (On Duty, Free, Not Present)',
    !str_contains($mgrEmployeesPresentBody, 'performer_employee_id')
        && !str_contains($mgrEmployeesPresentBody, "'Occupied'")
        && str_contains($mgrEmployeesPresentBody, "'On Duty'")
        && str_contains($mgrEmployeesPresentBody, "'Free'")
        && str_contains($mgrEmployeesPresentBody, "'Not Present'")
);
check(
    'ManagerController::hydrateGroomingAppointmentDetails() reads appointment_grooming_participant instead of performer_employee_id',
    !str_contains($mgrHydrateGroomBody, 'ps.performer_employee_id')
        && str_contains($mgrHydrateGroomBody, 'appointment_grooming_participant')
);
check(
    'ManagerController::employees() skips performer_employee_id daily assignment count for Grooming while preserving Veterinary/Pet Store',
    str_contains($mgrEmployeesBody, '$isGroomingUnit = (int)$unitId === Units::groomingId()')
        && str_contains($mgrEmployeesBody, 'if (!$isGroomingUnit)')
);

$mgrApptView = (string)file_get_contents(APP_ROOT . '/app/Views/manager/appointments.php');
$mgrGroomOvView = (string)file_get_contents(APP_ROOT . '/app/Views/manager/grooming_overview.php');
check(
    'Manager Grooming views remove reassign form and Occupied badge assumptions',
    !str_contains($mgrApptView, '/reassign')
        && !str_contains($mgrGroomOvView, "'Occupied'")
);

echo "\nSUMMARY: {$passed} passed, {$failed} failed\n";
exit($failed > 0 ? 1 : 0);
