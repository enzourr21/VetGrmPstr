<?php
declare(strict_types=1);

/**
 * PawCariño — Veterinary Clinician Assignment, Availability & Visibility Regression Tests (DB-Free)
 *
 * Verifies:
 *  1. Active employee/account, Unit 2 isolation, non-super-admin, and clinical-position validation
 *  2. Consistent service-to-position qualification across auto-allocation & manager paths
 *     (including Comprehensive Wellness Exam vs. Core Vaccination Visit for Veterinary Nurse)
 *  3. No fallback to conflicted or unqualified clinicians (returns null => Unassigned)
 *  4. Accurate overlap detection when appointment_end IS NULL and actual duration > 30 minutes,
 *     plus appointment self-exclusion ($excludeApptId)
 *  5. Cancelled performed_service rows do not create availability conflicts
 *  6. Idempotent seeding of partially seeded appointments
 *  7. Declined requested services are excluded from seeding
 *  8. Completed and cancelled performed_service rows remain unchanged during reassignment
 *  9. Unassigned confirmation (employeeId = null) still seeds eligible performed_service rows
 * 10. Cancelled assignment rows do not grant clinician visibility in listAppointments() / getAppointmentDetail()
 * 11. VetClinicReceptionistController::hydrateAppointmentDetails() displays Unassigned for unassigned
 *     Confirmed/In Progress appointments and Automatic Allocation only for unconfirmed requests
 */

define('APP_ROOT', dirname(__DIR__));

require_once APP_ROOT . '/app/Core/Core.php';
require_once APP_ROOT . '/app/Models/Audit.php';
require_once APP_ROOT . '/app/Models/AppointmentScheduleValidator.php';
require_once APP_ROOT . '/app/Services/VeterinarianClinicalService.php';
require_once APP_ROOT . '/app/Controllers/VetClinicReceptionistController.php';

if (!class_exists('App\\Models\\Units', false)) {
    eval('namespace App\\Models; final class Units { public const PET_STORE = "Pet Store"; public const VET_CLINIC = "Veterinary Clinic"; public const GROOMING = "Grooming Services"; public static function petStoreId(): int { return 1; } public static function vetClinicId(): int { return 2; } public static function groomingId(): int { return 3; } }');
}

use App\Controllers\VetClinicReceptionistController;
use App\Services\VeterinarianClinicalService;

$passed = 0;
$failed = 0;

function assertTrue(bool $cond, string $label): void
{
    global $passed, $failed;
    if ($cond) {
        $passed++;
    } else {
        $failed++;
        echo "FAIL: {$label}\n";
    }
}

function assertSame(mixed $expected, mixed $actual, string $label): void
{
    if ($expected === $actual) {
        assertTrue(true, $label);
        return;
    }
    assertTrue(false, $label . ' (expected ' . var_export($expected, true) . ', got ' . var_export($actual, true) . ')');
}

final class VetAssignFakeStmt extends PDOStatement
{
    private VetAssignFakePdo $pdo;
    private string $sql;
    /** @var array<int, array<string, mixed>> */
    private array $rows = [];
    private int $idx = 0;
    private int $affected = 0;

    public function __construct(VetAssignFakePdo $pdo, string $sql)
    {
        $this->pdo = $pdo;
        $this->sql = $sql;
    }

    public function execute(?array $params = null): bool
    {
        $res = $this->pdo->handle($this->sql, $params ?? []);
        $this->rows = $res['rows'] ?? [];
        $this->affected = $res['affected'] ?? count($this->rows);
        $this->idx = 0;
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
        $slice = array_slice($this->rows, $this->idx);
        $this->idx = count($this->rows);
        if ($mode === PDO::FETCH_COLUMN) {
            return array_map(static fn(array $r) => array_values($r)[0] ?? null, $slice);
        }
        return $slice;
    }

    public function fetchColumn(int $column = 0): mixed
    {
        $r = $this->fetch();
        if ($r === false) {
            return false;
        }
        $vals = array_values($r);
        return $vals[$column] ?? false;
    }

    public function rowCount(): int
    {
        return $this->affected;
    }
}

final class VetAssignFakePdo extends PDO
{
    /** @var array<int, string> */
    public array $statuses = [
        1 => 'Pending',
        2 => 'Awaiting Customer Response',
        3 => 'Confirmed',
        4 => 'In Progress',
        5 => 'Completed',
        6 => 'Cancelled',
        7 => 'Rejected',
    ];
    /** @var array<int, array<string, mixed>> */
    public array $employees = [];
    /** @var array<int, array<string, mixed>> */
    public array $services = [];
    /** @var array<int, array<string, mixed>> */
    public array $pets = [];
    /** @var array<int, array<string, mixed>> */
    public array $appointments = [];
    /** @var array<int, array<string, mixed>> */
    public array $appointmentPets = [];
    /** @var array<int, array<string, mixed>> */
    public array $requestedServices = [];
    /** @var array<int, array<string, mixed>> */
    public array $performedServices = [];
    public int $nextPsId = 9000;

    public function __construct() {}

    public function inTransaction(): bool { return false; }

    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        return new VetAssignFakeStmt($this, $query);
    }

    public function query(string $query, ?int $fetchMode = null, mixed ...$fetchModeArgs): PDOStatement|false
    {
        $s = new VetAssignFakeStmt($this, $query);
        $s->execute([]);
        return $s;
    }

    /**
     * @param array<int, mixed> $params
     * @return array{rows?: array<int, array<string, mixed>>, affected?: int}
     */
    public function handle(string $sql, array $params): array
    {
        $norm = preg_replace('/\s+/', ' ', trim($sql)) ?? trim($sql);

        // 1. validateActiveVetClinician single employee lookup
        if (str_contains($norm, 'FROM employee e JOIN user_account ua') && str_contains($norm, 'WHERE e.employee_id = ?')) {
            $empId = (int)$params[0];
            $unitId = (int)$params[1];
            $emp = $this->employees[$empId] ?? null;
            if ($emp && (int)$emp['business_unit_id'] === $unitId) {
                return ['rows' => [$emp]];
            }
            return ['rows' => []];
        }

        // 2. findAvailableQualifiedClinician candidate list (rank-ordered)
        if (str_contains($norm, 'FROM employee e JOIN user_account ua') && str_contains($norm, 'ORDER BY FIELD(e.position')) {
            $unitId = (int)$params[0];
            $rankOrder = array_flip(VeterinarianClinicalService::CLINICAL_POSITIONS);
            $out = [];
            foreach ($this->employees as $emp) {
                if (
                    (int)$emp['business_unit_id'] === $unitId
                    && ($emp['employee_status'] ?? 'active') === 'active'
                    && ($emp['account_status'] ?? 'active') === 'active'
                    && empty($emp['is_super_admin'])
                    && isset($rankOrder[(string)$emp['position']])
                ) {
                    $out[] = $emp;
                }
            }
            usort($out, static fn(array $a, array $b): int => [
                $rankOrder[(string)$a['position']] ?? 99,
                (int)$a['employee_id'],
            ] <=> [
                $rankOrder[(string)$b['position']] ?? 99,
                (int)$b['employee_id'],
            ]);
            return ['rows' => $out];
        }

        // 3. findClinicianConflict query
        if (str_contains($norm, 'SELECT DISTINCT a.appointment_id') && str_contains($norm, 'ps.performer_employee_id = ?')) {
            $unitId = (int)$params[0];
            $empId = (int)$params[1];
            $date = (string)$params[2];
            $excludeId = (int)$params[3];
            $seen = [];
            $out = [];
            foreach ($this->performedServices as $ps) {
                if ((int)($ps['performer_employee_id'] ?? 0) !== $empId) {
                    continue;
                }
                if ((string)($ps['performed_status'] ?? '') === 'cancelled') {
                    continue;
                }
                $ap = $this->appointmentPets[(int)$ps['appointment_pet_id']] ?? null;
                if (!$ap) {
                    continue;
                }
                $aid = (int)$ap['appointment_id'];
                if ($aid === $excludeId || isset($seen[$aid])) {
                    continue;
                }
                $a = $this->appointments[$aid] ?? null;
                if (!$a || (int)$a['business_unit_id'] !== $unitId || (string)$a['preferred_date'] !== $date) {
                    continue;
                }
                $stName = $this->statuses[(int)$a['appointment_status_id']] ?? '';
                if (!in_array($stName, ['Confirmed', 'In Progress'], true)) {
                    continue;
                }
                $seen[$aid] = true;
                $out[] = $a;
            }
            return ['rows' => $out];
        }

        // 4. loadActiveServiceOccurrences -> performed_service
        if (str_starts_with($norm, 'SELECT ') && str_contains($norm, 'FROM performed_service ps JOIN appointment_pet ap')) {
            $aid = (int)$params[0];
            $out = [];
            foreach ($this->performedServices as $ps) {
                $ap = $this->appointmentPets[(int)$ps['appointment_pet_id']] ?? null;
                if (!$ap || (int)$ap['appointment_id'] !== $aid) {
                    continue;
                }
                $sid = (int)$ps['service_id'];
                $sv = $this->services[$sid];
                $empId = $ps['performer_employee_id'] ?? null;
                $emp = $empId !== null ? ($this->employees[(int)$empId] ?? null) : null;
                $out[] = [
                    'performed_service_id' => (int)$ps['performed_service_id'],
                    'requested_pet_service_id' => $ps['requested_pet_service_id'] ?? null,
                    'appointment_pet_id' => (int)$ps['appointment_pet_id'],
                    'service_id' => $sid,
                    'performed_price' => (float)$ps['performed_price'],
                    'performed_status' => (string)$ps['performed_status'],
                    'performer_employee_id' => $empId,
                    'service_name' => (string)$sv['service_name'],
                    'base_price' => (float)$sv['base_price'],
                    'estimated_duration_minutes' => (int)$sv['estimated_duration_minutes'],
                    'performer_name' => $emp ? ($emp['first_name'] . ' ' . $emp['last_name']) : null,
                    'performer_position' => $emp['position'] ?? null,
                ];
            }
            return ['rows' => $out];
        }

        // 5. loadActiveServiceOccurrences -> requested_pet_service
        if (str_starts_with($norm, 'SELECT ') && str_contains($norm, 'FROM requested_pet_service rps JOIN appointment_pet ap')) {
            $aid = (int)$params[0];
            $out = [];
            foreach ($this->requestedServices as $rps) {
                $ap = $this->appointmentPets[(int)$rps['appointment_pet_id']] ?? null;
                if (!$ap || (int)$ap['appointment_id'] !== $aid) {
                    continue;
                }
                if (($rps['request_status'] ?? 'pending') === 'declined') {
                    continue;
                }
                $sid = (int)$rps['service_id'];
                $sv = $this->services[$sid];
                $out[] = [
                    'requested_pet_service_id' => (int)$rps['requested_pet_service_id'],
                    'appointment_pet_id' => (int)$rps['appointment_pet_id'],
                    'service_id' => $sid,
                    'requested_price' => (float)$rps['requested_price'],
                    'request_status' => (string)($rps['request_status'] ?? 'pending'),
                    'service_name' => (string)$sv['service_name'],
                    'base_price' => (float)$sv['base_price'],
                    'estimated_duration_minutes' => (int)$sv['estimated_duration_minutes'],
                ];
            }
            return ['rows' => $out];
        }

        // 6. seedAndAssignVetPerformedServices INSERT ... SELECT ... NOT EXISTS
        if (str_starts_with($norm, 'INSERT INTO performed_service') && str_contains($norm, 'NOT EXISTS')) {
            $empId = $params[0] !== null ? (int)$params[0] : null;
            $aid = (int)$params[1];
            $inserted = 0;
            foreach ($this->requestedServices as $rps) {
                $ap = $this->appointmentPets[(int)$rps['appointment_pet_id']] ?? null;
                if (!$ap || (int)$ap['appointment_id'] !== $aid) {
                    continue;
                }
                if (($rps['request_status'] ?? 'pending') === 'declined') {
                    continue;
                }
                $exists = false;
                foreach ($this->performedServices as $ps) {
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
                    $newId = $this->nextPsId++;
                    $this->performedServices[$newId] = [
                        'performed_service_id' => $newId,
                        'requested_pet_service_id' => (int)$rps['requested_pet_service_id'],
                        'appointment_pet_id' => (int)$rps['appointment_pet_id'],
                        'service_id' => (int)$rps['service_id'],
                        'performed_price' => (float)$rps['requested_price'],
                        'quantity' => 1,
                        'performed_status' => 'pending',
                        'performer_employee_id' => $empId,
                    ];
                    $inserted++;
                }
            }
            return ['affected' => $inserted];
        }

        // 7. seedAndAssignVetPerformedServices UPDATE active rows only (supports int or null to clear)
        if (str_starts_with($norm, 'UPDATE performed_service ps') && str_contains($norm, "NOT IN ('completed', 'cancelled')")) {
            $empId = $params[0] !== null ? (int)$params[0] : null;
            $aid = (int)$params[1];
            $updated = 0;
            foreach ($this->performedServices as &$ps) {
                $ap = $this->appointmentPets[(int)$ps['appointment_pet_id']] ?? null;
                if (!$ap || (int)$ap['appointment_id'] !== $aid) {
                    continue;
                }
                if (in_array((string)$ps['performed_status'], ['completed', 'cancelled'], true)) {
                    continue;
                }
                $ps['performer_employee_id'] = $empId;
                $updated++;
            }
            unset($ps);
            return ['affected' => $updated];
        }

        // 8. VeterinarianClinicalService::getAppointmentDetail() main query
        if (str_contains($norm, 'WHERE a.appointment_id = ? AND a.business_unit_id = ? AND a.appointment_type = \'medical\'')) {
            $aid = (int)$params[0];
            $unitId = (int)$params[1];
            $a = $this->appointments[$aid] ?? null;
            if ($a && (int)$a['business_unit_id'] === $unitId) {
                $a['status_name'] = $this->statuses[(int)$a['appointment_status_id']] ?? 'Confirmed';
                $a['customer_name'] = 'Jane Doe';
                $a['customer_phone'] = '09171234567';
                $a['customer_email'] = 'jane@example.com';
                $a['invoice_id'] = null;
                $a['invoice_status'] = null;
                $a['invoice_total'] = null;
                return ['rows' => [$a]];
            }
            return ['rows' => []];
        }

        // 9. VeterinarianClinicalService::getAppointmentDetail() assignment check
        if (str_starts_with($norm, 'SELECT 1 FROM appointment_pet ap JOIN performed_service ps') && str_contains($norm, 'ps.performer_employee_id = ?')) {
            $aid = (int)$params[0];
            $empId = (int)$params[1];
            $excludeCancelled = str_contains($norm, "ps.performed_status <> 'cancelled'");
            foreach ($this->performedServices as $ps) {
                $ap = $this->appointmentPets[(int)$ps['appointment_pet_id']] ?? null;
                if (!$ap || (int)$ap['appointment_id'] !== $aid) {
                    continue;
                }
                if ((int)($ps['performer_employee_id'] ?? 0) !== $empId) {
                    continue;
                }
                if ($excludeCancelled && (string)($ps['performed_status'] ?? '') === 'cancelled') {
                    continue;
                }
                return ['rows' => [['1' => 1]]];
            }
            return ['rows' => []];
        }

        // 10. VeterinarianClinicalService::getOverviewData() & listAppointments()
        if (str_contains($norm, "WHERE a.business_unit_id = ? AND a.appointment_type = 'medical'")) {
            $unitId = (int)$params[0];
            $isOverviewToday = str_contains($norm, 'AND a.preferred_date = ?');
            $targetDate = $isOverviewToday ? (string)$params[1] : null;
            $vetEmpId = $isOverviewToday
                ? (isset($params[2]) ? (int)$params[2] : null)
                : (isset($params[1]) ? (int)$params[1] : null);
            $excludeCancelled = str_contains($norm, "ps.performed_status <> 'cancelled'");
            $out = [];
            foreach ($this->appointments as $a) {
                if ((int)$a['business_unit_id'] !== $unitId) {
                    continue;
                }
                if ($targetDate !== null && (string)$a['preferred_date'] !== $targetDate) {
                    continue;
                }
                $stName = $this->statuses[(int)$a['appointment_status_id']] ?? 'Confirmed';
                if ($isOverviewToday && in_array($stName, ['Cancelled', 'Rejected'], true)) {
                    continue;
                }
                if ($vetEmpId !== null) {
                    $assigned = false;
                    foreach ($this->performedServices as $ps) {
                        $ap = $this->appointmentPets[(int)$ps['appointment_pet_id']] ?? null;
                        if (!$ap || (int)$ap['appointment_id'] !== (int)$a['appointment_id']) {
                            continue;
                        }
                        if ((int)($ps['performer_employee_id'] ?? 0) !== $vetEmpId) {
                            continue;
                        }
                        if ($excludeCancelled && (string)($ps['performed_status'] ?? '') === 'cancelled') {
                            continue;
                        }
                        $assigned = true;
                        break;
                    }
                    if (!$assigned) {
                        continue;
                    }
                }
                $a['status_name'] = $stName;
                $a['customer_name'] = 'Jane Doe';
                $a['customer_phone'] = '09171234567';
                $a['customer_email'] = 'jane@example.com';
                $a['invoice_status'] = null;
                $out[] = $a;
            }
            return ['rows' => $out];
        }

        // 11. Appointment pets lookup
        if (str_contains($norm, 'FROM appointment_pet ap JOIN pet p')) {
            $aid = (int)$params[0];
            $out = [];
            foreach ($this->appointmentPets as $ap) {
                if ((int)$ap['appointment_id'] === $aid) {
                    $pet = $this->pets[(int)$ap['pet_id']];
                    $out[] = array_merge($pet, ['appointment_pet_id' => (int)$ap['appointment_pet_id']]);
                }
            }
            return ['rows' => $out];
        }

        return ['rows' => []];
    }
}

$pdo = new VetAssignFakePdo();
$pdo->employees = [
    1 => ['employee_id' => 1, 'business_unit_id' => 2, 'first_name' => 'Dr. Elena', 'last_name' => 'Vance', 'position' => 'Lead Veterinarian', 'employee_status' => 'active', 'account_status' => 'active', 'is_super_admin' => 0],
    2 => ['employee_id' => 2, 'business_unit_id' => 2, 'first_name' => 'Dr. Mark', 'last_name' => 'Reyes', 'position' => 'Associate Veterinarian', 'employee_status' => 'active', 'account_status' => 'active', 'is_super_admin' => 0],
    5 => ['employee_id' => 5, 'business_unit_id' => 2, 'first_name' => 'Hannah', 'last_name' => 'Kim', 'position' => 'Veterinary Nurse', 'employee_status' => 'active', 'account_status' => 'active', 'is_super_admin' => 0],
    6 => ['employee_id' => 6, 'business_unit_id' => 2, 'first_name' => 'Sam', 'last_name' => 'Cruz', 'position' => 'Receptionist', 'employee_status' => 'active', 'account_status' => 'active', 'is_super_admin' => 0],
    7 => ['employee_id' => 7, 'business_unit_id' => 2, 'first_name' => 'Claire', 'last_name' => 'Dubois', 'position' => 'Business Manager', 'employee_status' => 'active', 'account_status' => 'active', 'is_super_admin' => 0],
    8 => ['employee_id' => 8, 'business_unit_id' => 2, 'first_name' => 'Inactive', 'last_name' => 'Vet', 'position' => 'Associate Veterinarian', 'employee_status' => 'inactive', 'account_status' => 'active', 'is_super_admin' => 0],
    9 => ['employee_id' => 9, 'business_unit_id' => 2, 'first_name' => 'Suspended', 'last_name' => 'Vet', 'position' => 'Associate Veterinarian', 'employee_status' => 'active', 'account_status' => 'suspended', 'is_super_admin' => 0],
    10 => ['employee_id' => 10, 'business_unit_id' => 3, 'first_name' => 'Grooming', 'last_name' => 'Worker', 'position' => 'Lead Veterinarian', 'employee_status' => 'active', 'account_status' => 'active', 'is_super_admin' => 0],
    11 => ['employee_id' => 11, 'business_unit_id' => 2, 'first_name' => 'Super', 'last_name' => 'Admin', 'position' => 'Lead Veterinarian', 'employee_status' => 'active', 'account_status' => 'active', 'is_super_admin' => 1],
];
$pdo->services = [
    8 => ['service_id' => 8, 'service_name' => 'Comprehensive Wellness Exam', 'base_price' => 48.00, 'estimated_duration_minutes' => 30],
    9 => ['service_id' => 9, 'service_name' => 'Core Vaccination Visit', 'base_price' => 38.00, 'estimated_duration_minutes' => 20],
    10 => ['service_id' => 10, 'service_name' => 'Veterinary Dental Assessment & Scaling', 'base_price' => 140.00, 'estimated_duration_minutes' => 60],
    11 => ['service_id' => 11, 'service_name' => 'Microchip Identification Implant', 'base_price' => 32.00, 'estimated_duration_minutes' => 15],
];
$pdo->pets = [
    1 => ['pet_id' => 1, 'pet_name' => 'Max', 'species' => 'Dog', 'breed' => 'Beagle', 'sex' => 'male', 'date_of_birth' => '2022-01-01', 'weight_kg' => 10.0, 'image_url' => null],
    2 => ['pet_id' => 2, 'pet_name' => 'Bella', 'species' => 'Dog', 'breed' => 'Corgi', 'sex' => 'female', 'date_of_birth' => '2021-02-01', 'weight_kg' => 9.0, 'image_url' => null],
];

// =========================================================================
// 1. Active employee/account, Unit 2, non-super-admin & clinical position validation
// =========================================================================
assertTrue(VeterinarianClinicalService::validateActiveVetClinician($pdo, 1, 2) !== null, 'Active Lead Veterinarian in Unit 2 is valid');
assertTrue(VeterinarianClinicalService::validateActiveVetClinician($pdo, 5, 2) !== null, 'Active Veterinary Nurse in Unit 2 is valid');
assertSame(null, VeterinarianClinicalService::validateActiveVetClinician($pdo, 6, 2), 'Receptionist is rejected as Vet clinician');
assertSame(null, VeterinarianClinicalService::validateActiveVetClinician($pdo, 7, 2), 'Business Manager is rejected as Vet clinician');
assertSame(null, VeterinarianClinicalService::validateActiveVetClinician($pdo, 8, 2), 'Inactive employee is rejected');
assertSame(null, VeterinarianClinicalService::validateActiveVetClinician($pdo, 9, 2), 'Suspended user_account is rejected');
assertSame(null, VeterinarianClinicalService::validateActiveVetClinician($pdo, 10, 2), 'Cross-unit (Unit 3) employee is rejected');
assertSame(null, VeterinarianClinicalService::validateActiveVetClinician($pdo, 11, 2), 'Super Administrator is rejected');
assertSame(null, VeterinarianClinicalService::validateActiveVetClinician($pdo, 1, 3), 'Wrong unit ID (3) is rejected');

// =========================================================================
// 2. Consistent service qualification policy (Wellness Exam vs Vaccination for Nurse)
// =========================================================================
assertTrue(VeterinarianClinicalService::isPositionQualifiedForServiceNames('Lead Veterinarian', ['Comprehensive Wellness Exam', 'Veterinary Dental Assessment & Scaling']), 'Lead Vet qualified for Exam & Dental');
assertTrue(VeterinarianClinicalService::isPositionQualifiedForServiceNames('Veterinary Nurse', ['Core Vaccination Visit', 'Microchip Identification Implant']), 'Vet Nurse qualified for Vaccination & Microchip');
assertSame(false, VeterinarianClinicalService::isPositionQualifiedForServiceNames('Veterinary Nurse', ['Comprehensive Wellness Exam']), 'Vet Nurse NOT qualified for Comprehensive Wellness Exam');
assertSame(false, VeterinarianClinicalService::isPositionQualifiedForServiceNames('Veterinary Nurse', ['Core Vaccination Visit', 'Comprehensive Wellness Exam']), 'Vet Nurse NOT qualified when appointment includes doctor-required service');
assertSame(false, VeterinarianClinicalService::isPositionQualifiedForServiceNames('Receptionist', ['Core Vaccination Visit']), 'Receptionist NOT qualified for any medical service');

// =========================================================================
// 3 & 4 & 5. Availability, >30m NULL appointment_end duration, self-exclusion, cancelled rows & no conflicted fallback
// =========================================================================
// Appt 100: Confirmed 09:00 with appointment_end = NULL, 2 pets x Dental (60m) = 120m (09:00-11:00) assigned to Lead Vet (#1)
$pdo->appointments[100] = ['appointment_id' => 100, 'business_unit_id' => 2, 'appointment_status_id' => 3, 'preferred_date' => '2026-12-10', 'preferred_time' => '09:00:00', 'appointment_begin' => '2026-12-10 09:00:00', 'appointment_end' => null, 'notes' => ''];
$pdo->appointmentPets[1001] = ['appointment_pet_id' => 1001, 'appointment_id' => 100, 'pet_id' => 1];
$pdo->appointmentPets[1002] = ['appointment_pet_id' => 1002, 'appointment_id' => 100, 'pet_id' => 2];
$pdo->performedServices[5001] = ['performed_service_id' => 5001, 'requested_pet_service_id' => null, 'appointment_pet_id' => 1001, 'service_id' => 10, 'performed_price' => 140.00, 'performed_status' => 'pending', 'performer_employee_id' => 1];
$pdo->performedServices[5002] = ['performed_service_id' => 5002, 'requested_pet_service_id' => null, 'appointment_pet_id' => 1002, 'service_id' => 10, 'performed_price' => 140.00, 'performed_status' => 'pending', 'performer_employee_id' => 1];

// At 10:00 (60m after 09:00 start), Lead Vet #1 MUST conflict because actual duration is 120m (not 30m!)
$conflict1 = VeterinarianClinicalService::findClinicianConflict($pdo, 2, 1, '2026-12-10', '10:00:00', 30, 0);
assertTrue($conflict1 !== null && $conflict1['appointment_id'] === 100, 'NULL appointment_end uses actual 120m duration and detects 10:00 overlap for Lead Vet #1');
assertSame(null, VeterinarianClinicalService::findClinicianConflict($pdo, 2, 1, '2026-12-10', '10:00:00', 30, 100), 'Self-exclusion ($excludeApptId=100) avoids false self-conflict');

// Appt 101: Confirmed 10:00-11:00 assigned to Associate Vet (#2), but ONLY via a CANCELLED performed_service -> NO conflict!
$pdo->appointments[101] = ['appointment_id' => 101, 'business_unit_id' => 2, 'appointment_status_id' => 3, 'preferred_date' => '2026-12-10', 'preferred_time' => '10:00:00', 'appointment_begin' => '2026-12-10 10:00:00', 'appointment_end' => '2026-12-10 11:00:00', 'notes' => ''];
$pdo->appointmentPets[1011] = ['appointment_pet_id' => 1011, 'appointment_id' => 101, 'pet_id' => 1];
$pdo->performedServices[5003] = ['performed_service_id' => 5003, 'requested_pet_service_id' => null, 'appointment_pet_id' => 1011, 'service_id' => 8, 'performed_price' => 48.00, 'performed_status' => 'cancelled', 'performer_employee_id' => 2];

assertSame(null, VeterinarianClinicalService::findClinicianConflict($pdo, 2, 2, '2026-12-10', '10:00:00', 30, 0), 'Cancelled performed_service row does NOT create availability conflict for Associate Vet #2');

// Auto-allocation for Wellness Exam at 10:00: Lead Vet #1 is busy, Associate Vet #2 is free -> picks #2
assertSame(2, VeterinarianClinicalService::findAvailableQualifiedClinician($pdo, 2, ['Comprehensive Wellness Exam'], '2026-12-10', '10:00:00', 30, 0), 'Auto-allocation skips conflicted Lead Vet #1 and selects free Associate Vet #2');

// Now book Associate Vet #2 at 10:00-11:00 actively (In Progress) -> ALL doctors busy, Nurse #5 is free!
$pdo->appointments[102] = ['appointment_id' => 102, 'business_unit_id' => 2, 'appointment_status_id' => 4, 'preferred_date' => '2026-12-10', 'preferred_time' => '10:00:00', 'appointment_begin' => '2026-12-10 10:00:00', 'appointment_end' => '2026-12-10 11:00:00', 'notes' => ''];
$pdo->appointmentPets[1021] = ['appointment_pet_id' => 1021, 'appointment_id' => 102, 'pet_id' => 1];
$pdo->performedServices[5004] = ['performed_service_id' => 5004, 'requested_pet_service_id' => null, 'appointment_pet_id' => 1021, 'service_id' => 8, 'performed_price' => 48.00, 'performed_status' => 'pending', 'performer_employee_id' => 2];

// Doctor-required service when both doctors are busy => MUST return null (never conflicted doctor, never unqualified Nurse #5)
assertSame(null, VeterinarianClinicalService::findAvailableQualifiedClinician($pdo, 2, ['Comprehensive Wellness Exam'], '2026-12-10', '10:00:00', 30, 0), 'Returns null (Unassigned) when all doctors are conflicted on Exam (never falls back to conflicted doctor or Nurse)');

// Nurse-eligible service when both doctors are busy, Nurse #5 is free => picks Nurse #5
assertSame(5, VeterinarianClinicalService::findAvailableQualifiedClinician($pdo, 2, ['Core Vaccination Visit'], '2026-12-10', '10:00:00', 20, 0), 'Selects free Veterinary Nurse #5 for Core Vaccination Visit when doctors are busy');

// Book Nurse #5 too => ALL qualified clinicians busy => returns null (Unassigned)
$pdo->appointments[103] = ['appointment_id' => 103, 'business_unit_id' => 2, 'appointment_status_id' => 3, 'preferred_date' => '2026-12-10', 'preferred_time' => '10:00:00', 'appointment_begin' => '2026-12-10 10:00:00', 'appointment_end' => '2026-12-10 10:30:00', 'notes' => ''];
$pdo->appointmentPets[1031] = ['appointment_pet_id' => 1031, 'appointment_id' => 103, 'pet_id' => 1];
$pdo->performedServices[5005] = ['performed_service_id' => 5005, 'requested_pet_service_id' => null, 'appointment_pet_id' => 1031, 'service_id' => 9, 'performed_price' => 38.00, 'performed_status' => 'pending', 'performer_employee_id' => 5];

assertSame(null, VeterinarianClinicalService::findAvailableQualifiedClinician($pdo, 2, ['Core Vaccination Visit'], '2026-12-10', '10:00:00', 20, 0), 'Returns null (Unassigned) when ALL qualified clinicians are conflicted');

// =========================================================================
// 6, 7, 8. Partial seeding, declined exclusion & preserving completed/cancelled rows on reassignment
// =========================================================================
$pdo->appointments[200] = ['appointment_id' => 200, 'business_unit_id' => 2, 'appointment_status_id' => 3, 'preferred_date' => '2026-12-11', 'preferred_time' => '09:00:00', 'appointment_begin' => '2026-12-11 09:00:00', 'appointment_end' => '2026-12-11 10:00:00', 'notes' => ''];
$pdo->appointmentPets[2001] = ['appointment_pet_id' => 2001, 'appointment_id' => 200, 'pet_id' => 1];
// 3 requested services: #8 approved (already seeded as pending), #9 approved (missing!), #11 declined (must NOT seed)
$pdo->requestedServices[701] = ['requested_pet_service_id' => 701, 'appointment_pet_id' => 2001, 'service_id' => 8, 'requested_price' => 48.00, 'request_status' => 'approved'];
$pdo->requestedServices[702] = ['requested_pet_service_id' => 702, 'appointment_pet_id' => 2001, 'service_id' => 9, 'requested_price' => 38.00, 'request_status' => 'approved'];
$pdo->requestedServices[703] = ['requested_pet_service_id' => 703, 'appointment_pet_id' => 2001, 'service_id' => 11, 'requested_price' => 32.00, 'request_status' => 'declined'];

// Pre-existing performed rows: pending (6001 for rps 701), completed (6002), cancelled (6003)
$pdo->performedServices[6001] = ['performed_service_id' => 6001, 'requested_pet_service_id' => 701, 'appointment_pet_id' => 2001, 'service_id' => 8, 'performed_price' => 48.00, 'performed_status' => 'pending', 'performer_employee_id' => 1];
$pdo->performedServices[6002] = ['performed_service_id' => 6002, 'requested_pet_service_id' => null, 'appointment_pet_id' => 2001, 'service_id' => 10, 'performed_price' => 140.00, 'performed_status' => 'completed', 'performer_employee_id' => 1];
$pdo->performedServices[6003] = ['performed_service_id' => 6003, 'requested_pet_service_id' => null, 'appointment_pet_id' => 2001, 'service_id' => 11, 'performed_price' => 32.00, 'performed_status' => 'cancelled', 'performer_employee_id' => 1];

VeterinarianClinicalService::seedAndAssignVetPerformedServices($pdo, 200, 2);

$appt200Rows = array_values(array_filter($pdo->performedServices, static fn(array $r): bool => (int)$r['appointment_pet_id'] === 2001));
assertSame(4, count($appt200Rows), 'Partially seeded appt #200 inserts ONLY the 1 missing non-declined service (#702), skipping existing #701 and declined #703');
assertSame(2, $pdo->performedServices[6001]['performer_employee_id'], 'Active pending row (6001) reassigned to Associate Vet #2');
assertSame(1, $pdo->performedServices[6002]['performer_employee_id'], 'Completed row (6002) performer preserved untouched as #1');
assertSame(1, $pdo->performedServices[6003]['performer_employee_id'], 'Cancelled row (6003) performer preserved untouched as #1');
$seeded702 = array_values(array_filter($appt200Rows, static fn(array $r): bool => (int)($r['requested_pet_service_id'] ?? 0) === 702));
assertSame(1, count($seeded702), 'Missing requested service #702 seeded exactly once');
assertSame(2, $seeded702[0]['performer_employee_id'], 'Newly seeded row #702 assigned to Associate Vet #2');

// =========================================================================
// 9. Unassigned confirmation (employeeId = null) still seeds eligible rows with NULL performer
// =========================================================================
$pdo->appointments[201] = ['appointment_id' => 201, 'business_unit_id' => 2, 'appointment_status_id' => 3, 'preferred_date' => '2026-12-12', 'preferred_time' => '09:00:00', 'appointment_begin' => '2026-12-12 09:00:00', 'appointment_end' => '2026-12-12 09:30:00', 'notes' => ''];
$pdo->appointmentPets[2011] = ['appointment_pet_id' => 2011, 'appointment_id' => 201, 'pet_id' => 1];
$pdo->requestedServices[711] = ['requested_pet_service_id' => 711, 'appointment_pet_id' => 2011, 'service_id' => 8, 'requested_price' => 48.00, 'request_status' => 'approved'];
$pdo->requestedServices[712] = ['requested_pet_service_id' => 712, 'appointment_pet_id' => 2011, 'service_id' => 9, 'requested_price' => 38.00, 'request_status' => 'declined'];

VeterinarianClinicalService::seedAndAssignVetPerformedServices($pdo, 201, null);
$appt201Rows = array_values(array_filter($pdo->performedServices, static fn(array $r): bool => (int)$r['appointment_pet_id'] === 2011));
assertSame(1, count($appt201Rows), 'Unassigned confirmation seeds eligible approved service (#711) and skips declined (#712)');
assertSame(null, $appt201Rows[0]['performer_employee_id'], 'Unassigned confirmation seeds performed_service with performer_employee_id = NULL');

// 9b. Explicit Leave Unassigned clears previously assigned active rows across multiple pets while preserving completed/cancelled & other appointments
$pdo->appointments[202] = ['appointment_id' => 202, 'business_unit_id' => 2, 'appointment_status_id' => 3, 'preferred_date' => '2026-12-13', 'preferred_time' => '09:00:00', 'appointment_begin' => '2026-12-13 09:00:00', 'appointment_end' => '2026-12-13 10:00:00', 'notes' => ''];
$pdo->appointmentPets[2021] = ['appointment_pet_id' => 2021, 'appointment_id' => 202, 'pet_id' => 1];
$pdo->appointmentPets[2022] = ['appointment_pet_id' => 2022, 'appointment_id' => 202, 'pet_id' => 2];
$pdo->requestedServices[721] = ['requested_pet_service_id' => 721, 'appointment_pet_id' => 2021, 'service_id' => 8, 'requested_price' => 48.00, 'request_status' => 'approved'];
$pdo->requestedServices[722] = ['requested_pet_service_id' => 722, 'appointment_pet_id' => 2022, 'service_id' => 9, 'requested_price' => 38.00, 'request_status' => 'approved']; // unseeded!
$pdo->performedServices[6101] = ['performed_service_id' => 6101, 'requested_pet_service_id' => 721, 'appointment_pet_id' => 2021, 'service_id' => 8, 'performed_price' => 48.00, 'performed_status' => 'pending', 'performer_employee_id' => 1];
$pdo->performedServices[6102] = ['performed_service_id' => 6102, 'requested_pet_service_id' => null, 'appointment_pet_id' => 2022, 'service_id' => 11, 'performed_price' => 32.00, 'performed_status' => 'in_progress', 'performer_employee_id' => 1];
$pdo->performedServices[6103] = ['performed_service_id' => 6103, 'requested_pet_service_id' => null, 'appointment_pet_id' => 2021, 'service_id' => 10, 'performed_price' => 140.00, 'performed_status' => 'completed', 'performer_employee_id' => 1];
$pdo->performedServices[6104] = ['performed_service_id' => 6104, 'requested_pet_service_id' => null, 'appointment_pet_id' => 2022, 'service_id' => 8, 'performed_price' => 48.00, 'performed_status' => 'cancelled', 'performer_employee_id' => 1];

// Separate appointment #203 assigned to Lead Vet #1 must NOT be affected
$pdo->appointments[203] = ['appointment_id' => 203, 'business_unit_id' => 2, 'appointment_status_id' => 3, 'preferred_date' => '2026-12-13', 'preferred_time' => '11:00:00', 'appointment_begin' => '2026-12-13 11:00:00', 'appointment_end' => '2026-12-13 11:30:00', 'notes' => ''];
$pdo->appointmentPets[2031] = ['appointment_pet_id' => 2031, 'appointment_id' => 203, 'pet_id' => 1];
$pdo->performedServices[6105] = ['performed_service_id' => 6105, 'requested_pet_service_id' => null, 'appointment_pet_id' => 2031, 'service_id' => 8, 'performed_price' => 48.00, 'performed_status' => 'pending', 'performer_employee_id' => 1];

VeterinarianClinicalService::seedAndAssignVetPerformedServices($pdo, 202, null);

assertSame(null, $pdo->performedServices[6101]['performer_employee_id'], 'Explicit Unassigned clears pre-existing pending row (6101) to NULL');
assertSame(null, $pdo->performedServices[6102]['performer_employee_id'], 'Explicit Unassigned clears pre-existing in_progress row (6102) to NULL');
assertSame(1, $pdo->performedServices[6103]['performer_employee_id'], 'Explicit Unassigned preserves completed row (6103) historical assignment');
assertSame(1, $pdo->performedServices[6104]['performer_employee_id'], 'Explicit Unassigned preserves cancelled row (6104) historical assignment');
assertSame(1, $pdo->performedServices[6105]['performer_employee_id'], 'Explicit Unassigned on appt #202 does not alter unrelated appt #203');
$seeded722 = array_values(array_filter($pdo->performedServices, static fn(array $r): bool => (int)($r['requested_pet_service_id'] ?? 0) === 722));
assertSame(1, count($seeded722), 'Explicit Unassigned still seeds missing approved requested service (#722)');
assertSame(null, $seeded722[0]['performer_employee_id'], 'Newly seeded missing row (#722) has performer_employee_id = NULL');

// =========================================================================
// 10. Cancelled assignment rows do NOT grant clinician visibility (detail, list & overview dashboard)
// =========================================================================
// Appt 101 only has a cancelled row for Associate Vet #2
$detailCancelledOnly = VeterinarianClinicalService::getAppointmentDetail($pdo, 101, 2, false);
assertSame(false, $detailCancelledOnly['ok'], 'getAppointmentDetail denies clinician whose only assignment row is cancelled');
assertSame(403, $detailCancelledOnly['code'], 'getAppointmentDetail returns 403 for cancelled-only assignment');

$listForVet2 = VeterinarianClinicalService::listAppointments($pdo, 2, false, ['view' => 'list', 'range' => 'all']);
$vet2ApptIds = array_column($listForVet2['appointments'], 'appointment_id');
assertSame(false, in_array(101, $vet2ApptIds, true), 'listAppointments excludes appt #101 where Vet #2 only has a cancelled row');
assertTrue(in_array(102, $vet2ApptIds, true), 'listAppointments includes appt #102 where Vet #2 has an active row');

// 10b. getOverviewData() dashboard visibility for today's appointments
$todayStr = date('Y-m-d');
// Appt #301: active assignment to Vet #2 -> visible
$pdo->appointments[301] = ['appointment_id' => 301, 'business_unit_id' => 2, 'appointment_status_id' => 3, 'preferred_date' => $todayStr, 'preferred_time' => '09:00:00', 'appointment_begin' => "{$todayStr} 09:00:00", 'appointment_end' => "{$todayStr} 09:30:00", 'notes' => ''];
$pdo->appointmentPets[3011] = ['appointment_pet_id' => 3011, 'appointment_id' => 301, 'pet_id' => 1];
$pdo->performedServices[6201] = ['performed_service_id' => 6201, 'requested_pet_service_id' => null, 'appointment_pet_id' => 3011, 'service_id' => 8, 'performed_price' => 48.00, 'performed_status' => 'pending', 'performer_employee_id' => 2];

// Appt #302: ONLY cancelled assignment row to Vet #2 -> NOT visible
$pdo->appointments[302] = ['appointment_id' => 302, 'business_unit_id' => 2, 'appointment_status_id' => 3, 'preferred_date' => $todayStr, 'preferred_time' => '10:00:00', 'appointment_begin' => "{$todayStr} 10:00:00", 'appointment_end' => "{$todayStr} 10:30:00", 'notes' => ''];
$pdo->appointmentPets[3021] = ['appointment_pet_id' => 3021, 'appointment_id' => 302, 'pet_id' => 1];
$pdo->performedServices[6202] = ['performed_service_id' => 6202, 'requested_pet_service_id' => null, 'appointment_pet_id' => 3021, 'service_id' => 8, 'performed_price' => 48.00, 'performed_status' => 'cancelled', 'performer_employee_id' => 2];

// Appt #303: BOTH cancelled and active assignment rows to Vet #2 -> visible
$pdo->appointments[303] = ['appointment_id' => 303, 'business_unit_id' => 2, 'appointment_status_id' => 4, 'preferred_date' => $todayStr, 'preferred_time' => '11:00:00', 'appointment_begin' => "{$todayStr} 11:00:00", 'appointment_end' => "{$todayStr} 11:30:00", 'notes' => ''];
$pdo->appointmentPets[3031] = ['appointment_pet_id' => 3031, 'appointment_id' => 303, 'pet_id' => 1];
$pdo->performedServices[6203] = ['performed_service_id' => 6203, 'requested_pet_service_id' => null, 'appointment_pet_id' => 3031, 'service_id' => 8, 'performed_price' => 48.00, 'performed_status' => 'cancelled', 'performer_employee_id' => 2];
$pdo->performedServices[6204] = ['performed_service_id' => 6204, 'requested_pet_service_id' => null, 'appointment_pet_id' => 3031, 'service_id' => 9, 'performed_price' => 38.00, 'performed_status' => 'pending', 'performer_employee_id' => 2];

$overviewVet2 = VeterinarianClinicalService::getOverviewData($pdo, 2, false);
$overviewApptIds = array_column($overviewVet2['today_appointments'], 'appointment_id');
assertTrue(in_array(301, $overviewApptIds, true), 'getOverviewData includes appt #301 with active assignment for Vet #2');
assertSame(false, in_array(302, $overviewApptIds, true), 'getOverviewData excludes appt #302 where Vet #2 only has cancelled assignment row');
assertTrue(in_array(303, $overviewApptIds, true), 'getOverviewData includes appt #303 when Vet #2 has both cancelled and active assignment rows');

// =========================================================================
// 11. Receptionist hydration displays Unassigned vs Automatic Allocation accurately
// =========================================================================
$refCtrl = new ReflectionClass(VetClinicReceptionistController::class);
$ctrlInstance = $refCtrl->newInstanceWithoutConstructor();
$dbProp = $refCtrl->getProperty('db');
$dbProp->setAccessible(true);
$dbProp->setValue($ctrlInstance, $pdo);
$hydrateMethod = $refCtrl->getMethod('hydrateAppointmentDetails');
$hydrateMethod->setAccessible(true);

$unassignedConfirmedRow = [
    'appointment_id' => 201,
    'preferred_date' => '2026-12-12',
    'preferred_time' => '09:00:00',
    'appointment_begin' => '2026-12-12 09:00:00',
    'appointment_end' => '2026-12-12 09:30:00',
    'status_name' => 'Confirmed',
    'first_name' => 'Jane',
    'last_name' => 'Doe',
    'customer_id' => 1,
    'phone' => '09171234567',
    'notes' => '',
];
$hydratedUnassigned = $hydrateMethod->invoke($ctrlInstance, $unassignedConfirmedRow);
assertSame('Unassigned', $hydratedUnassigned['assigned_employee'], 'Unassigned Confirmed appointment displays Unassigned (not Automatic Allocation)');
assertSame('Unassigned', $hydratedUnassigned['assigned_employee_display'], 'assigned_employee_display matches Unassigned');

$unconfirmedPendingRow = array_merge($unassignedConfirmedRow, [
    'status_name' => 'Pending',
    'appointment_begin' => null,
    'appointment_end' => null,
]);
$hydratedPending = $hydrateMethod->invoke($ctrlInstance, $unconfirmedPendingRow);
assertSame('Automatic Allocation', $hydratedPending['assigned_employee'], 'Unconfirmed Pending request retains Automatic Allocation label');

echo "Vet Clinic Clinician Assignment Tests: {$passed} passed, {$failed} failed\n";
exit($failed === 0 ? 0 : 1);
