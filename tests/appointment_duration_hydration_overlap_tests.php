<?php
declare(strict_types=1);

/**
 * PawCariño — Appointment Duration, Hydration & Overlap Regression Tests (DB-Free)
 *
 * Verifies:
 *  1. Two pets requesting the same 60-minute service compute 120 minutes across:
 *     - AppointmentScheduleValidator::loadActiveServiceOccurrences()
 *     - AppointmentScheduleValidator::calculateAppointmentDuration()
 *     - AppointmentScheduleValidator::calculateServiceDuration([5, 5])
 *     - GroomingWorkflowService::calculateAppointmentDurationMinutes()
 *     - VetClinicReceptionistController::hydrateAppointmentDetails()
 *     - GroomingReceptionistController::hydrateAppointmentDetails()
 *     - VeterinarianClinicalService::hydrateAppointment()
 *     - ManagerController::hydrateVetAppointmentDetails()
 *     - ManagerController::hydrateGroomingAppointmentDetails()
 *  2. One pet with two requested services and corresponding performed records returns
 *     exactly two service occurrences with accurate pricing and duration (no Cartesian inflation).
 *  3. Correlated requested/performed pairs (both linked by requested_pet_service_id and
 *     unlinked same-(appointment_pet_id, service_id) fallback) are never double-counted.
 *  4. Unseeded requested services remain represented alongside performed services.
 *  5. Standalone performed_service records (requested_pet_service_id IS NULL) are preserved.
 *  6. Cancelled performed services (and their covered requested rows) and declined requested
 *     services do not contribute to active duration or active price.
 *  7. Quantity > 1 on performed_service does not multiply appointment duration.
 *  8. Scheduled Grooming appointments promoted to Pending (appointment_begin IS NOT NULL)
 *     still block overlapping bookings, while unconfirmed Pending requests (appointment_begin IS NULL)
 *     do not block slots.
 */

define('APP_ROOT', dirname(__DIR__));

require_once APP_ROOT . '/app/Core/Core.php';
require_once APP_ROOT . '/app/Models/Audit.php';
require_once APP_ROOT . '/app/Models/AppointmentScheduleValidator.php';
require_once APP_ROOT . '/app/Services/GroomingWorkflowService.php';
require_once APP_ROOT . '/app/Services/VeterinarianClinicalService.php';
require_once APP_ROOT . '/app/Controllers/VetClinicReceptionistController.php';
require_once APP_ROOT . '/app/Controllers/GroomingReceptionistController.php';
require_once APP_ROOT . '/app/Controllers/ManagerController.php';

if (!class_exists('App\\Models\\Units', false)) {
    eval('namespace App\\Models; final class Units { public const PET_STORE = "Pet Store"; public const VET_CLINIC = "Veterinary Clinic"; public const GROOMING = "Grooming Services"; public static function petStoreId(): int { return 1; } public static function vetClinicId(): int { return 2; } public static function groomingId(): int { return 3; } }');
}

use App\Controllers\GroomingReceptionistController;
use App\Controllers\ManagerController;
use App\Controllers\VetClinicReceptionistController;
use App\Models\AppointmentScheduleValidator;
use App\Services\GroomingWorkflowService;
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

final class DurationHydrationFakeStmt extends PDOStatement
{
    private DurationHydrationFakePdo $pdo;
    private string $sql;
    /** @var array<int, array<string, mixed>> */
    private array $rows = [];
    private int $idx = 0;

    public function __construct(DurationHydrationFakePdo $pdo, string $sql)
    {
        $this->pdo = $pdo;
        $this->sql = $sql;
    }

    public function execute(?array $params = null): bool
    {
        $this->rows = $this->pdo->handle($this->sql, $params ?? []);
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
}

final class DurationHydrationFakePdo extends PDO
{
    public int $maxOverlapMinutes = 15;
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
    public array $services = [];
    /** @var array<int, array<string, mixed>> */
    public array $pets = [];
    /** @var array<int, array<string, mixed>> */
    public array $employees = [];
    /** @var array<int, array<string, mixed>> */
    public array $appointments = [];
    /** @var array<int, array<string, mixed>> */
    public array $appointmentPets = [];
    /** @var array<int, array<string, mixed>> */
    public array $requestedServices = [];
    /** @var array<int, array<string, mixed>> */
    public array $performedServices = [];
    /** @var array<int, array<string, mixed>> */
    public array $groomingParticipants = [];
    /** @var array<int, array<string, mixed>> */
    public array $medicalRecords = [];

    public function __construct()
    {
        // Strictly DB-free
    }

    public function inTransaction(): bool { return false; }

    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        return new DurationHydrationFakeStmt($this, $query);
    }

    public function query(string $query, ?int $fetchMode = null, mixed ...$fetchModeArgs): PDOStatement|false
    {
        $stmt = new DurationHydrationFakeStmt($this, $query);
        $stmt->execute([]);
        return $stmt;
    }

    /**
     * @param array<int, mixed> $params
     * @return array<int, array<string, mixed>>
     */
    public function handle(string $sql, array $params): array
    {
        $norm = preg_replace('/\s+/', ' ', trim($sql)) ?? trim($sql);

        // 1. business_settings timezone & max_appointment_overlap_minutes lookup
        if (str_contains($norm, 'SELECT timezone FROM business_settings')) {
            return [['timezone' => 'Asia/Manila']];
        }
        if (str_contains($norm, 'FROM business_settings WHERE business_unit_id = ?')) {
            return [['max_appointment_overlap_minutes' => $this->maxOverlapMinutes]];
        }
        // 1b. operating_hours lookup (all 7 days open 08:00-19:00 for overlap test fixtures)
        if (str_contains($norm, 'FROM operating_hours WHERE business_unit_id = ? AND day_of_week = ?')) {
            $dow = (int)$params[1];
            return [[
                'is_open' => 1,
                'open_time' => '08:00:00',
                'close_time' => '19:00:00',
                'day_name' => AppointmentScheduleValidator::DAY_NAMES[$dow] ?? 'Monday',
            ]];
        }

        // 2. Service duration lookup by IN (...)
        if (str_contains($norm, 'SELECT service_id, estimated_duration_minutes FROM service WHERE service_id IN')) {
            $out = [];
            foreach ($params as $sid) {
                $id = (int)$sid;
                if (isset($this->services[$id])) {
                    $out[] = [
                        'service_id' => $id,
                        'estimated_duration_minutes' => $this->services[$id]['estimated_duration_minutes'],
                    ];
                }
            }
            return $out;
        }

        // 3. performed_service occurrences query
        if (str_contains($norm, 'FROM performed_service ps JOIN appointment_pet ap')) {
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
            return $out;
        }

        // 4. requested_pet_service occurrences query
        if (str_contains($norm, 'FROM requested_pet_service rps JOIN appointment_pet ap')) {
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
            return $out;
        }

        // 5. Appointment pets lookup for hydrators
        if (str_contains($norm, 'FROM appointment_pet ap JOIN pet p')) {
            $aid = (int)$params[0];
            $out = [];
            foreach ($this->appointmentPets as $ap) {
                if ((int)$ap['appointment_id'] !== $aid) {
                    continue;
                }
                $pet = $this->pets[(int)$ap['pet_id']];
                $out[] = array_merge($pet, ['appointment_pet_id' => (int)$ap['appointment_pet_id']]);
            }
            return $out;
        }

        // 6. Grooming participants lookup
        if (str_contains($norm, 'FROM appointment_grooming_participant agp')) {
            $aid = (int)$params[0];
            $out = [];
            foreach ($this->groomingParticipants as $gp) {
                if ((int)$gp['appointment_id'] === $aid) {
                    $out[] = $gp;
                }
            }
            return $out;
        }

        // 7. Linked medical record lookup
        if (str_contains($norm, 'FROM medical_record')) {
            $aid = (int)$params[0];
            return isset($this->medicalRecords[$aid]) ? [$this->medicalRecords[$aid]] : [];
        }

        // 8. AppointmentScheduleValidator active schedule query
        if (str_contains($norm, 'FROM appointment a JOIN appointment_status st') && str_contains($norm, 'a.preferred_date = ?')) {
            $unitId = (int)$params[0];
            $date = (string)$params[1];
            $excludeId = (int)$params[2];
            $out = [];
            foreach ($this->appointments as $a) {
                $stName = $this->statuses[(int)$a['appointment_status_id']] ?? '';
                $isActiveSlot = in_array($stName, ['Confirmed', 'In Progress', 'Completed'], true)
                    || ($stName === 'Pending' && !empty($a['appointment_begin']));
                if (
                    (int)$a['business_unit_id'] === $unitId
                    && (string)$a['preferred_date'] === $date
                    && $isActiveSlot
                    && (int)$a['appointment_id'] !== $excludeId
                ) {
                    $a['status_name'] = $stName;
                    $out[] = $a;
                }
            }
            return $out;
        }

        return [];
    }
}

/**
 * Helper to invoke a private hydrator method on a controller with a fake PDO injected.
 */
function invokeControllerHydrator(string $controllerClass, string $methodName, PDO $pdo, array $apptRow): array
{
    $refClass = new ReflectionClass($controllerClass);
    $instance = $refClass->newInstanceWithoutConstructor();
    $dbProp = $refClass->getProperty('db');
    $dbProp->setAccessible(true);
    $dbProp->setValue($instance, $pdo);

    $method = $refClass->getMethod($methodName);
    $method->setAccessible(true);
    return $method->invoke($instance, $apptRow);
}

$pdo = new DurationHydrationFakePdo();
$pdo->services = [
    10 => ['service_id' => 10, 'service_name' => 'Full Groom', 'base_price' => 800.00, 'estimated_duration_minutes' => 60],
    11 => ['service_id' => 11, 'service_name' => 'Nail Trim', 'base_price' => 200.00, 'estimated_duration_minutes' => 20],
    20 => ['service_id' => 20, 'service_name' => 'Wellness Exam', 'base_price' => 500.00, 'estimated_duration_minutes' => 60],
    21 => ['service_id' => 21, 'service_name' => 'Rabies Vaccine', 'base_price' => 350.00, 'estimated_duration_minutes' => 30],
    22 => ['service_id' => 22, 'service_name' => 'Ear Cleaning', 'base_price' => 250.00, 'estimated_duration_minutes' => 25],
];
$pdo->pets = [
    1 => ['pet_id' => 1, 'pet_name' => 'Mochi', 'species' => 'dog', 'breed' => 'Shih Tzu', 'sex' => 'female', 'date_of_birth' => '2022-01-01', 'weight_kg' => 5.0, 'image_url' => null],
    2 => ['pet_id' => 2, 'pet_name' => 'Biscuit', 'species' => 'dog', 'breed' => 'Poodle', 'sex' => 'male', 'date_of_birth' => '2021-05-01', 'weight_kg' => 6.2, 'image_url' => null],
];
$pdo->employees = [
    1 => ['employee_id' => 1, 'first_name' => 'Elena', 'last_name' => 'Vance', 'position' => 'Lead Veterinarian'],
];

// =========================================================================
// 1. Two pets requesting the same 60-minute service => 120 minutes everywhere
// =========================================================================
$pdo->appointmentPets[101] = ['appointment_pet_id' => 101, 'appointment_id' => 1001, 'pet_id' => 1];
$pdo->appointmentPets[102] = ['appointment_pet_id' => 102, 'appointment_id' => 1001, 'pet_id' => 2];
$pdo->requestedServices[1001] = ['requested_pet_service_id' => 1001, 'appointment_pet_id' => 101, 'service_id' => 10, 'requested_price' => 800.00, 'request_status' => 'approved'];
$pdo->requestedServices[1002] = ['requested_pet_service_id' => 1002, 'appointment_pet_id' => 102, 'service_id' => 10, 'requested_price' => 800.00, 'request_status' => 'approved'];
$pdo->performedServices[2001] = ['performed_service_id' => 2001, 'requested_pet_service_id' => 1001, 'appointment_pet_id' => 101, 'service_id' => 10, 'performed_price' => 800.00, 'quantity' => 1, 'performed_status' => 'pending', 'performer_employee_id' => null];
$pdo->performedServices[2002] = ['performed_service_id' => 2002, 'requested_pet_service_id' => 1002, 'appointment_pet_id' => 102, 'service_id' => 10, 'performed_price' => 800.00, 'quantity' => 1, 'performed_status' => 'pending', 'performer_employee_id' => null];

assertSame(120, AppointmentScheduleValidator::calculateServiceDuration($pdo, [10, 10]), 'calculateServiceDuration preserves duplicate service IDs across pets (2 x 60m = 120m)');
assertSame(120, AppointmentScheduleValidator::calculateAppointmentDuration($pdo, 1001, 60), 'calculateAppointmentDuration sums 2 pets x 60m = 120m');
assertSame(120, GroomingWorkflowService::calculateAppointmentDurationMinutes($pdo, 1001), 'GroomingWorkflowService::calculateAppointmentDurationMinutes returns 120m for 2 pets');

$groomRow = [
    'appointment_id' => 1001,
    'business_unit_id' => 3,
    'preferred_date' => '2026-12-10',
    'preferred_time' => '09:00:00',
    'appointment_begin' => '2026-12-10 09:00:00',
    'appointment_end' => null,
    'status_name' => 'Confirmed',
    'first_name' => 'Jane',
    'last_name' => 'Doe',
    'customer_id' => 1,
    'phone' => '09171234567',
    'notes' => '',
];
$grHydrated = invokeControllerHydrator(GroomingReceptionistController::class, 'hydrateAppointmentDetails', $pdo, $groomRow);
assertSame(120, $grHydrated['duration_minutes'], 'GroomingReceptionistController hydrator computes 120m for 2 pets with same 60m service');
assertSame('9:00 AM - 11:00 AM', $grHydrated['time_coverage'], 'GroomingReceptionistController hydrator time_coverage reflects 120m');

$mgrGroomHydrated = invokeControllerHydrator(ManagerController::class, 'hydrateGroomingAppointmentDetails', $pdo, $groomRow);
assertSame(120, $mgrGroomHydrated['duration_minutes'], 'ManagerController Grooming hydrator computes 120m for 2 pets with same 60m service');
assertSame('9:00 AM - 11:00 AM', $mgrGroomHydrated['time_coverage'], 'ManagerController Grooming hydrator time_coverage reflects 120m');

// =========================================================================
// 2. One pet with 2 requested + 2 performed Vet services => 2 occurrences, no Cartesian inflation
// =========================================================================
$pdo->appointmentPets[201] = ['appointment_pet_id' => 201, 'appointment_id' => 2001, 'pet_id' => 1];
$pdo->requestedServices[2001] = ['requested_pet_service_id' => 2001, 'appointment_pet_id' => 201, 'service_id' => 20, 'requested_price' => 500.00, 'request_status' => 'approved'];
$pdo->requestedServices[2002] = ['requested_pet_service_id' => 2002, 'appointment_pet_id' => 201, 'service_id' => 21, 'requested_price' => 350.00, 'request_status' => 'approved'];
$pdo->performedServices[3001] = ['performed_service_id' => 3001, 'requested_pet_service_id' => 2001, 'appointment_pet_id' => 201, 'service_id' => 20, 'performed_price' => 500.00, 'quantity' => 3, 'performed_status' => 'pending', 'performer_employee_id' => 1];
$pdo->performedServices[3002] = ['performed_service_id' => 3002, 'requested_pet_service_id' => 2002, 'appointment_pet_id' => 201, 'service_id' => 21, 'performed_price' => 350.00, 'quantity' => 1, 'performed_status' => 'pending', 'performer_employee_id' => 1];

$vetRow = [
    'appointment_id' => 2001,
    'business_unit_id' => 2,
    'preferred_date' => '2026-12-10',
    'preferred_time' => '10:00:00',
    'appointment_begin' => '2026-12-10 10:00:00',
    'appointment_end' => null,
    'status_name' => 'Confirmed',
    'first_name' => 'Jane',
    'last_name' => 'Doe',
    'customer_id' => 1,
    'phone' => '09171234567',
    'notes' => '',
];

$vetRecHydrated = invokeControllerHydrator(VetClinicReceptionistController::class, 'hydrateAppointmentDetails', $pdo, $vetRow);
assertSame(90, $vetRecHydrated['duration_minutes'], 'VetClinicReceptionistController hydrator computes 60+30=90m (quantity=3 does not multiply duration)');
assertSame(850.0, (float)$vetRecHydrated['total_service_cost'], 'VetClinicReceptionistController hydrator total_service_cost is 850.00 (no Cartesian 2x2 inflation)');

$vetClinMethod = new ReflectionMethod(VeterinarianClinicalService::class, 'hydrateAppointment');
$vetClinMethod->setAccessible(true);
$vetClinHydrated = $vetClinMethod->invoke(null, $pdo, $vetRow);
assertSame(2, count($vetClinHydrated['services']), 'VeterinarianClinicalService::hydrateAppointment returns exactly 2 service occurrences (no Cartesian product)');
assertSame(90, $vetClinHydrated['duration_minutes'], 'VeterinarianClinicalService::hydrateAppointment computes 90m');

$mgrVetHydrated = invokeControllerHydrator(ManagerController::class, 'hydrateVetAppointmentDetails', $pdo, $vetRow);
assertSame(90, $mgrVetHydrated['duration_minutes'], 'ManagerController Vet hydrator computes 90m');

// =========================================================================
// 3. Mixed appointment: correlated + unlinked fallback + unseeded requested + standalone performed + cancelled + declined
// =========================================================================
$pdo->appointmentPets[301] = ['appointment_pet_id' => 301, 'appointment_id' => 3001, 'pet_id' => 1];
$pdo->appointmentPets[302] = ['appointment_pet_id' => 302, 'appointment_id' => 3001, 'pet_id' => 2];

// Pet 1: Wellness Exam (60m) requested + performed with NULL requested_pet_service_id (legacy unlinked) => counted ONCE (60m)
$pdo->requestedServices[3001] = ['requested_pet_service_id' => 3001, 'appointment_pet_id' => 301, 'service_id' => 20, 'requested_price' => 500.00, 'request_status' => 'approved'];
$pdo->performedServices[4001] = ['performed_service_id' => 4001, 'requested_pet_service_id' => null, 'appointment_pet_id' => 301, 'service_id' => 20, 'performed_price' => 500.00, 'quantity' => 1, 'performed_status' => 'pending', 'performer_employee_id' => 1];

// Pet 1: Rabies Vaccine (30m) requested WITHOUT performed record => represented (+30m)
$pdo->requestedServices[3002] = ['requested_pet_service_id' => 3002, 'appointment_pet_id' => 301, 'service_id' => 21, 'requested_price' => 350.00, 'request_status' => 'pending'];

// Pet 1: Ear Cleaning (25m) declined requested => excluded (+0m)
$pdo->requestedServices[3003] = ['requested_pet_service_id' => 3003, 'appointment_pet_id' => 301, 'service_id' => 22, 'requested_price' => 250.00, 'request_status' => 'declined'];

// Pet 2: Wellness Exam (60m) requested + CANCELLED performed => suppressed, excluded (+0m)
$pdo->requestedServices[3004] = ['requested_pet_service_id' => 3004, 'appointment_pet_id' => 302, 'service_id' => 20, 'requested_price' => 500.00, 'request_status' => 'approved'];
$pdo->performedServices[4002] = ['performed_service_id' => 4002, 'requested_pet_service_id' => 3004, 'appointment_pet_id' => 302, 'service_id' => 20, 'performed_price' => 500.00, 'quantity' => 1, 'performed_status' => 'cancelled', 'performer_employee_id' => 1];

// Pet 2: Ear Cleaning (25m) standalone performed (no requested record) => preserved (+25m)
$pdo->performedServices[4003] = ['performed_service_id' => 4003, 'requested_pet_service_id' => null, 'appointment_pet_id' => 302, 'service_id' => 22, 'performed_price' => 250.00, 'quantity' => 1, 'performed_status' => 'pending', 'performer_employee_id' => 1];

$mixedOcc = AppointmentScheduleValidator::loadActiveServiceOccurrences($pdo, 3001, true);
assertSame(3, count($mixedOcc), 'Mixed appointment yields exactly 3 active occurrences (unlinked performed + unseeded requested + standalone performed)');
assertSame(115, AppointmentScheduleValidator::sumOccurrenceDurationMinutes($mixedOcc, 30), 'Mixed appointment duration is 60 + 30 + 25 = 115m (cancelled & declined excluded)');

// =========================================================================
// 4. Overlap validation: scheduled Grooming Pending blocks; unconfirmed Pending does not
// =========================================================================
// Scheduled Grooming appointment promoted to Pending (appointment_begin NOT NULL, 09:00-11:00)
$pdo->appointments[4001] = [
    'appointment_id' => 4001,
    'business_unit_id' => 3,
    'appointment_status_id' => 1, // Pending
    'preferred_date' => '2026-12-10',
    'preferred_time' => '09:00:00',
    'appointment_begin' => '2026-12-10 09:00:00',
    'appointment_end' => '2026-12-10 11:00:00',
];
// Unconfirmed Pending request (appointment_begin IS NULL, 13:00)
$pdo->appointments[4002] = [
    'appointment_id' => 4002,
    'business_unit_id' => 3,
    'appointment_status_id' => 1, // Pending
    'preferred_date' => '2026-12-10',
    'preferred_time' => '13:00:00',
    'appointment_begin' => null,
    'appointment_end' => null,
];

$sameStartScheduled = AppointmentScheduleValidator::validateAppointment($pdo, 3, '2026-12-10', '09:00:00', 60, 0, 15, false);
assertSame(false, $sameStartScheduled['valid'], 'Scheduled Grooming Pending appointment blocks same-start booking');
assertSame('same_start', $sameStartScheduled['rule'], 'Same-start rule triggered against scheduled Grooming Pending');

$overlapScheduled = AppointmentScheduleValidator::validateAppointment($pdo, 3, '2026-12-10', '10:00:00', 60, 0, 15, false);
assertSame(false, $overlapScheduled['valid'], 'Scheduled Grooming Pending appointment blocks overlapping booking (60m overlap > 15m max)');
assertSame('max_overlap', $overlapScheduled['rule'], 'Max-overlap rule triggered against scheduled Grooming Pending');

$againstUnconfirmed = AppointmentScheduleValidator::validateAppointment($pdo, 3, '2026-12-10', '13:00:00', 60, 0, 15, false);
assertSame(true, $againstUnconfirmed['valid'], 'Unconfirmed Pending request (appointment_begin IS NULL) does NOT block slot');

echo "Duration/Hydration/Overlap Tests: {$passed} passed, {$failed} failed\n";
exit($failed === 0 ? 0 : 1);
