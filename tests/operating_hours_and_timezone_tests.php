<?php
declare(strict_types=1);

/**
 * PawCariño — Operating Hours & Timezone Enforcement Regression Tests (DB-Free)
 *
 * Verifies:
 *  1. All 7 weekdays (Monday–Sunday), including explicitly configured closed days
 *  2. Opening-time boundary (at open => pass; before open => fail)
 *  3. Closing-time boundary (ending exactly at close => pass; starting at/after close => fail; extending past close => fail)
 *  4. Multi-pet / multi-service duration derived via shared calculateAppointmentDuration() / calculateServiceDuration()
 *  5. Both Grooming (Unit 3) and Veterinary Clinic (Unit 2) scheduling & strict business-unit isolation
 *  6. Fail-closed behavior on missing, incomplete, inverted, or unreadable operating_hours configuration
 *  7. Fail-closed behavior on missing, empty, or invalid business_settings.timezone configuration
 *  8. Timezone consistency (Asia/Manila midnight boundary, America/New_York DST spring-forward nonexistent wall time)
 *  9. Existing overlap validation (same_start & max_overlap) preserved alongside operating-hours validation
 * 10. End-to-end GroomingWorkflowService::confirmGroomingAppointment() and customerProposeGroomingSchedule() enforcement
 * 11. Coverage verification across all scheduling controllers and ManagerController::updateOperatingHours()
 */

define('APP_ROOT', dirname(__DIR__));

require_once APP_ROOT . '/app/Core/Core.php';
require_once APP_ROOT . '/app/Models/Audit.php';
require_once APP_ROOT . '/app/Models/AppointmentScheduleValidator.php';
require_once APP_ROOT . '/app/Services/GroomingWorkflowService.php';
require_once APP_ROOT . '/app/Controllers/StaffController.php';
require_once APP_ROOT . '/app/Controllers/ManagerController.php';

if (!class_exists('App\\Models\\Units', false)) {
    eval('namespace App\\Models; final class Units { public const PET_STORE = "Pet Store"; public const VET_CLINIC = "Veterinary Clinic"; public const GROOMING = "Grooming Services"; public static function petStoreId(): int { return 1; } public static function vetClinicId(): int { return 2; } public static function groomingId(): int { return 3; } }');
}

use App\Controllers\ManagerController;
use App\Models\AppointmentScheduleValidator;
use App\Services\GroomingWorkflowService;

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

final class OperatingHoursFakeStmt extends PDOStatement
{
    private OperatingHoursFakePdo $pdo;
    private string $sql;
    /** @var array<int, array<string, mixed>> */
    private array $rows = [];
    private int $idx = 0;
    private int $affected = 0;

    public function __construct(OperatingHoursFakePdo $pdo, string $sql)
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

final class OperatingHoursFakePdo extends PDO
{
    public bool $txActive = false;
    public int $maxOverlapMinutes = 15;
    public bool $throwOnOperatingHoursQuery = false;
    /** @var array<int, string|null> business_unit_id => timezone */
    public array $timezones = [
        2 => 'Asia/Manila',
        3 => 'Asia/Manila',
    ];
    /** @var array<int, array<int, array<string, mixed>>> [unitId][dayOfWeek 1..7] => row */
    public array $operatingHours = [];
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
    public array $appointments = [];
    /** @var array<int, array<string, mixed>> */
    public array $appointmentPets = [];
    /** @var array<int, array<string, mixed>> */
    public array $requestedServices = [];
    /** @var array<int, array<string, mixed>> */
    public array $performedServices = [];

    public function __construct() {}

    public function inTransaction(): bool { return $this->txActive; }
    public function beginTransaction(): bool { $this->txActive = true; return true; }
    public function commit(): bool { $this->txActive = false; return true; }
    public function rollBack(): bool { $this->txActive = false; return true; }
    public function exec(string $statement): int|false { return 0; }

    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        return new OperatingHoursFakeStmt($this, $query);
    }

    public function query(string $query, ?int $fetchMode = null, mixed ...$fetchModeArgs): PDOStatement|false
    {
        $s = new OperatingHoursFakeStmt($this, $query);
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

        // 1. business_settings timezone
        if (str_contains($norm, 'SELECT timezone FROM business_settings')) {
            $unitId = (int)$params[0];
            if (!array_key_exists($unitId, $this->timezones)) {
                return ['rows' => []];
            }
            return ['rows' => [['timezone' => $this->timezones[$unitId]]]];
        }

        // 2. business_settings max_appointment_overlap_minutes / FOR UPDATE
        if (str_contains($norm, 'FROM business_settings WHERE business_unit_id = ?')) {
            return ['rows' => [['setting_id' => (int)$params[0], 'max_appointment_overlap_minutes' => $this->maxOverlapMinutes]]];
        }

        // 3. operating_hours lookup
        if (str_contains($norm, 'FROM operating_hours WHERE business_unit_id = ? AND day_of_week = ?')) {
            if ($this->throwOnOperatingHoursQuery) {
                throw new PDOException('Simulated operating_hours table failure');
            }
            $unitId = (int)$params[0];
            $dow = (int)$params[1];
            $row = $this->operatingHours[$unitId][$dow] ?? null;
            return ['rows' => $row ? [$row] : []];
        }

        // 4. Workflow columns check
        if (str_contains($norm, 'FROM information_schema.COLUMNS')) {
            return ['rows' => [['cnt' => 4]]];
        }

        // 5. Lock appointment FOR UPDATE
        if (str_contains($norm, 'FROM appointment a JOIN appointment_status st') && str_contains($norm, 'FOR UPDATE')) {
            $aid = (int)$params[0];
            $uid = (int)$params[1];
            $a = $this->appointments[$aid] ?? null;
            if (!$a || (int)$a['business_unit_id'] !== $uid) {
                return ['rows' => []];
            }
            $a['status_name'] = $this->statuses[(int)$a['appointment_status_id']] ?? '';
            return ['rows' => [$a]];
        }

        // 6. Active schedule query for overlap validation
        if (str_contains($norm, 'FROM appointment a JOIN appointment_status st') && str_contains($norm, 'a.preferred_date = ?')) {
            $unitId = (int)$params[0];
            $date = (string)$params[1];
            $excludeId = (int)$params[2];
            $out = [];
            foreach ($this->appointments as $a) {
                $stName = $this->statuses[(int)$a['appointment_status_id']] ?? '';
                $active = in_array($stName, ['Confirmed', 'In Progress', 'Completed'], true)
                    || ($stName === 'Pending' && !empty($a['appointment_begin']));
                if ((int)$a['business_unit_id'] === $unitId && (string)$a['preferred_date'] === $date && $active && (int)$a['appointment_id'] !== $excludeId) {
                    $a['status_name'] = $stName;
                    $out[] = $a;
                }
            }
            return ['rows' => $out];
        }

        // 7. performed_service occurrences
        if (str_starts_with($norm, 'SELECT ') && str_contains($norm, 'FROM performed_service ps JOIN appointment_pet ap')) {
            $aid = (int)$params[0];
            $out = [];
            foreach ($this->performedServices as $ps) {
                $ap = $this->appointmentPets[(int)$ps['appointment_pet_id']] ?? null;
                if (!$ap || (int)$ap['appointment_id'] !== $aid) {
                    continue;
                }
                $sv = $this->services[(int)$ps['service_id']];
                $out[] = [
                    'performed_service_id' => (int)$ps['performed_service_id'],
                    'requested_pet_service_id' => $ps['requested_pet_service_id'] ?? null,
                    'appointment_pet_id' => (int)$ps['appointment_pet_id'],
                    'service_id' => (int)$ps['service_id'],
                    'performed_price' => (float)$ps['performed_price'],
                    'performed_status' => (string)$ps['performed_status'],
                    'performer_employee_id' => $ps['performer_employee_id'] ?? null,
                    'service_name' => (string)$sv['service_name'],
                    'base_price' => (float)$sv['base_price'],
                    'estimated_duration_minutes' => (int)$sv['estimated_duration_minutes'],
                ];
            }
            return ['rows' => $out];
        }

        // 8. requested_pet_service occurrences
        if (str_starts_with($norm, 'SELECT ') && str_contains($norm, 'FROM requested_pet_service rps JOIN appointment_pet ap')) {
            $aid = (int)$params[0];
            $out = [];
            foreach ($this->requestedServices as $rps) {
                $ap = $this->appointmentPets[(int)$rps['appointment_pet_id']] ?? null;
                if (!$ap || (int)$ap['appointment_id'] !== $aid || ($rps['request_status'] ?? 'pending') === 'declined') {
                    continue;
                }
                $sv = $this->services[(int)$rps['service_id']];
                $out[] = [
                    'requested_pet_service_id' => (int)$rps['requested_pet_service_id'],
                    'appointment_pet_id' => (int)$rps['appointment_pet_id'],
                    'service_id' => (int)$rps['service_id'],
                    'requested_price' => (float)$rps['requested_price'],
                    'request_status' => (string)($rps['request_status'] ?? 'pending'),
                    'service_name' => (string)$sv['service_name'],
                    'base_price' => (float)$sv['base_price'],
                    'estimated_duration_minutes' => (int)$sv['estimated_duration_minutes'],
                ];
            }
            return ['rows' => $out];
        }

        // 9. Status lookup
        if (str_contains($norm, "FROM appointment_status WHERE status_name = 'Confirmed'")) {
            return ['rows' => [['appointment_status_id' => 3]]];
        }
        if (str_contains($norm, "FROM appointment_status WHERE status_name = 'Pending'")) {
            return ['rows' => [['appointment_status_id' => 1]]];
        }

        // 10. Upsert operating_hours (ManagerController::persistOperatingHours)
        if (str_starts_with($norm, 'INSERT INTO operating_hours')) {
            [$unitId, $dow, $dayName, $isOpen, $openTime, $closeTime] = [
                (int)$params[0],
                (int)$params[1],
                (string)$params[2],
                (int)$params[3],
                $params[4],
                $params[5],
            ];
            $this->operatingHours[$unitId][$dow] = [
                'is_open' => $isOpen,
                'open_time' => $openTime,
                'close_time' => $closeTime,
                'day_name' => $dayName,
            ];
            return ['affected' => 1];
        }

        // 11. UPDATE appointment (proposal / confirm)
        if (str_starts_with($norm, 'UPDATE appointment SET ')) {
            return ['affected' => 1];
        }
        if (str_starts_with($norm, 'INSERT INTO audit_log') || str_starts_with($norm, 'INSERT INTO performed_service')) {
            return ['affected' => 1];
        }

        return ['rows' => []];
    }
}

$pdo = new OperatingHoursFakePdo();
// Configure 7-day schedules with different Unit 2 vs Unit 3 hours (proving business-unit isolation):
// Unit 3 (Grooming): Mon–Fri 08:00–19:00, Sat 09:00–18:00, Sun CLOSED
// Unit 2 (Vet Clinic): Mon–Sat 08:00–18:00, Sun 10:00–16:00 (OPEN on Sun!)
for ($d = 1; $d <= 5; $d++) {
    $pdo->operatingHours[3][$d] = ['is_open' => 1, 'open_time' => '08:00:00', 'close_time' => '19:00:00', 'day_name' => AppointmentScheduleValidator::DAY_NAMES[$d]];
    $pdo->operatingHours[2][$d] = ['is_open' => 1, 'open_time' => '08:00:00', 'close_time' => '18:00:00', 'day_name' => AppointmentScheduleValidator::DAY_NAMES[$d]];
}
$pdo->operatingHours[3][6] = ['is_open' => 1, 'open_time' => '09:00:00', 'close_time' => '18:00:00', 'day_name' => 'Saturday'];
$pdo->operatingHours[3][7] = ['is_open' => 0, 'open_time' => null, 'close_time' => null, 'day_name' => 'Sunday'];
$pdo->operatingHours[2][6] = ['is_open' => 1, 'open_time' => '08:00:00', 'close_time' => '18:00:00', 'day_name' => 'Saturday'];
$pdo->operatingHours[2][7] = ['is_open' => 1, 'open_time' => '10:00:00', 'close_time' => '16:00:00', 'day_name' => 'Sunday'];

// =========================================================================
// 1. All 7 weekdays (2026-12-07 Mon .. 2026-12-13 Sun) + BU isolation
// =========================================================================
$weekDates = [
    1 => '2026-12-07', // Mon
    2 => '2026-12-08', // Tue
    3 => '2026-12-09', // Wed
    4 => '2026-12-10', // Thu
    5 => '2026-12-11', // Fri
    6 => '2026-12-12', // Sat
    7 => '2026-12-13', // Sun
];
foreach ($weekDates as $dow => $ymd) {
    $resGroom = AppointmentScheduleValidator::validateOperatingHours($pdo, 3, $ymd, '10:00:00', 60);
    if ($dow === 7) {
        assertSame(false, $resGroom['valid'], "Grooming Sunday ({$ymd}) is closed");
        assertSame('closed_day', $resGroom['rule'], 'Closed Sunday returns rule=closed_day');
    } else {
        assertSame(true, $resGroom['valid'], "Grooming weekday #{$dow} ({$ymd}) 10:00-11:00 is valid");
    }
    $resVet = AppointmentScheduleValidator::validateOperatingHours($pdo, 2, $ymd, '10:00:00', 60);
    assertSame(true, $resVet['valid'], "Vet Clinic weekday #{$dow} ({$ymd}) 10:00-11:00 is valid (including Sunday BU isolation)");
}

// =========================================================================
// 2. Opening & closing boundary tests
// =========================================================================
$mon = '2026-12-07'; // Unit 3: 08:00–19:00
assertSame(true, AppointmentScheduleValidator::validateOperatingHours($pdo, 3, $mon, '08:00:00', 60)['valid'], 'Starting exactly at opening time (08:00) is valid');
$beforeOpen = AppointmentScheduleValidator::validateOperatingHours($pdo, 3, $mon, '07:59:00', 60);
assertSame(false, $beforeOpen['valid'], 'Starting before opening time (07:59) is rejected');
assertSame('before_open', $beforeOpen['rule'], 'Before opening returns rule=before_open');

assertSame(true, AppointmentScheduleValidator::validateOperatingHours($pdo, 3, $mon, '18:00:00', 60)['valid'], 'Ending exactly at closing time (18:00 + 60m = 19:00) is valid');
$extendsClose = AppointmentScheduleValidator::validateOperatingHours($pdo, 3, $mon, '18:01:00', 60);
assertSame(false, $extendsClose['valid'], 'Extending 1 minute beyond closing (18:01 + 60m = 19:01) is rejected');
assertSame('exceeds_close', $extendsClose['rule'], 'Extending past close returns rule=exceeds_close');

$atClose = AppointmentScheduleValidator::validateOperatingHours($pdo, 3, $mon, '19:00:00', 30);
assertSame(false, $atClose['valid'], 'Starting at closing time (19:00) is rejected');
assertSame('at_or_after_close', $atClose['rule'], 'Starting at close returns rule=at_or_after_close');

// =========================================================================
// 3. Multi-pet duration (2 pets x 60m = 120m) enforced against closing time
// =========================================================================
$pdo->services[10] = ['service_id' => 10, 'service_name' => 'Full Groom', 'base_price' => 800.00, 'estimated_duration_minutes' => 60];
$pdo->appointments[500] = [
    'appointment_id' => 500, 'business_unit_id' => 3, 'customer_id' => 1, 'appointment_status_id' => 2,
    'preferred_date' => $mon, 'preferred_time' => '17:30:00', 'appointment_begin' => null, 'appointment_end' => null, 'notes' => '',
];
$pdo->appointmentPets[5001] = ['appointment_pet_id' => 5001, 'appointment_id' => 500, 'pet_id' => 1];
$pdo->appointmentPets[5002] = ['appointment_pet_id' => 5002, 'appointment_id' => 500, 'pet_id' => 2];
$pdo->requestedServices[5001] = ['requested_pet_service_id' => 5001, 'appointment_pet_id' => 5001, 'service_id' => 10, 'requested_price' => 800.00, 'request_status' => 'pending'];
$pdo->requestedServices[5002] = ['requested_pet_service_id' => 5002, 'appointment_pet_id' => 5002, 'service_id' => 10, 'requested_price' => 800.00, 'request_status' => 'pending'];

$dur500 = AppointmentScheduleValidator::calculateAppointmentDuration($pdo, 500, 60);
assertSame(120, $dur500, 'Multi-pet appointment #500 computes 120m duration');
assertSame(true, AppointmentScheduleValidator::validateAppointment($pdo, 3, $mon, '17:00:00', $dur500, 500)['valid'], '17:00 + 120m = 19:00 fits exactly within 08:00-19:00');
assertSame('exceeds_close', AppointmentScheduleValidator::validateAppointment($pdo, 3, $mon, '17:30:00', $dur500, 500)['rule'], '17:30 + 120m = 19:30 exceeds 19:00 close');

// End-to-end GroomingWorkflowService::confirmGroomingAppointment() rejects 17:30 + 120m
$confirmOverrun = GroomingWorkflowService::confirmGroomingAppointment($pdo, 500, 10, 'customer', 1, new DateTimeImmutable('2026-12-06 00:00:00', new DateTimeZone('UTC')));
assertSame(false, $confirmOverrun['ok'], 'confirmGroomingAppointment rejects 17:30 + 120m exceeding closing time');

// End-to-end GroomingWorkflowService::customerProposeGroomingSchedule() rejects Sunday (closed) & 17:30 (overrun), accepts 17:00 (ends at 19:00)
$propClosed = GroomingWorkflowService::customerProposeGroomingSchedule($pdo, 500, 10, 1, '2026-12-13', '10:00', 'Sunday try', new DateTimeImmutable('2026-12-06 00:00:00', new DateTimeZone('UTC')));
assertSame(false, $propClosed['ok'], 'customerProposeGroomingSchedule rejects closed Sunday');

$propOverrun = GroomingWorkflowService::customerProposeGroomingSchedule($pdo, 500, 10, 1, $mon, '17:30', 'Too late', new DateTimeImmutable('2026-12-06 00:00:00', new DateTimeZone('UTC')));
assertSame(false, $propOverrun['ok'], 'customerProposeGroomingSchedule rejects 17:30 + 120m overrun');

$propExactClose = GroomingWorkflowService::customerProposeGroomingSchedule($pdo, 500, 10, 1, $mon, '17:00', 'Fits exactly', new DateTimeImmutable('2026-12-06 00:00:00', new DateTimeZone('UTC')));
assertSame(true, $propExactClose['ok'], 'customerProposeGroomingSchedule accepts 17:00 + 120m ending exactly at 19:00');

// =========================================================================
// 4. Missing, incomplete, inverted, and broken operating_hours FAIL CLOSED
// =========================================================================
unset($pdo->operatingHours[3][2]); // Tuesday missing
$missingOh = AppointmentScheduleValidator::validateOperatingHours($pdo, 3, '2026-12-08', '10:00:00', 60);
assertSame(false, $missingOh['valid'], 'Missing operating_hours row fails closed');
assertSame('operating_hours_config', $missingOh['rule'], 'Missing row returns rule=operating_hours_config');

$pdo->operatingHours[3][2] = ['is_open' => 1, 'open_time' => null, 'close_time' => '19:00:00', 'day_name' => 'Tuesday'];
assertSame('operating_hours_config', AppointmentScheduleValidator::validateOperatingHours($pdo, 3, '2026-12-08', '10:00:00', 60)['rule'], 'Incomplete operating_hours (NULL open_time) fails closed');

$pdo->operatingHours[3][2] = ['is_open' => 1, 'open_time' => '19:00:00', 'close_time' => '08:00:00', 'day_name' => 'Tuesday'];
assertSame('operating_hours_config', AppointmentScheduleValidator::validateOperatingHours($pdo, 3, '2026-12-08', '10:00:00', 60)['rule'], 'Inverted operating_hours (open >= close) fails closed');

$pdo->operatingHours[3][2] = ['is_open' => 1, 'open_time' => '08:00:00', 'close_time' => '19:00:00', 'day_name' => 'Tuesday'];
$pdo->throwOnOperatingHoursQuery = true;
assertSame('operating_hours_config', AppointmentScheduleValidator::validateOperatingHours($pdo, 3, '2026-12-08', '10:00:00', 60)['rule'], 'DB error loading operating_hours fails closed');
$pdo->throwOnOperatingHoursQuery = false;

// =========================================================================
// 5. Missing, empty, and invalid timezone FAIL CLOSED + DST nonexistent wall-time check
// =========================================================================
$pdo->timezones[3] = 'Mars/Olympus';
assertSame('timezone', AppointmentScheduleValidator::validateOperatingHours($pdo, 3, $mon, '10:00:00', 60)['rule'], 'Invalid IANA timezone fails closed');

$pdo->timezones[3] = '';
assertSame('timezone', AppointmentScheduleValidator::validateOperatingHours($pdo, 3, $mon, '10:00:00', 60)['rule'], 'Empty timezone fails closed');

unset($pdo->timezones[3]);
assertSame('timezone', AppointmentScheduleValidator::validateOperatingHours($pdo, 3, $mon, '10:00:00', 60)['rule'], 'Missing business_settings timezone row fails closed');

// America/New_York DST spring-forward: 2026-03-08 02:30:00 does not exist!
$pdo->timezones[2] = 'America/New_York';
$pdo->operatingHours[2][7] = ['is_open' => 1, 'open_time' => '01:00:00', 'close_time' => '16:00:00', 'day_name' => 'Sunday'];
$dstRes = AppointmentScheduleValidator::validateOperatingHours($pdo, 2, '2026-03-08', '02:30:00', 30);
assertSame(false, $dstRes['valid'], 'DST spring-forward nonexistent wall time (2026-03-08 02:30 America/New_York) is rejected');
assertSame('format', $dstRes['rule'], 'DST nonexistent wall time returns rule=format');

// Restore Asia/Manila
$pdo->timezones[2] = 'Asia/Manila';
$pdo->timezones[3] = 'Asia/Manila';

// =========================================================================
// 6. Overlap validation remains intact alongside operating-hours validation
// =========================================================================
$pdo->appointments[600] = [
    'appointment_id' => 600, 'business_unit_id' => 2, 'customer_id' => 1, 'appointment_status_id' => 3,
    'preferred_date' => $mon, 'preferred_time' => '10:00:00',
    'appointment_begin' => "{$mon} 10:00:00", 'appointment_end' => "{$mon} 11:00:00", 'notes' => '',
];
$sameStart = AppointmentScheduleValidator::validateAppointment($pdo, 2, $mon, '10:00:00', 30, 0);
assertSame('same_start', $sameStart['rule'], 'Existing same_start overlap rule remains intact');
$maxOverlap = AppointmentScheduleValidator::validateAppointment($pdo, 2, $mon, '10:30:00', 60, 0);
assertSame('max_overlap', $maxOverlap['rule'], 'Existing max_overlap rule remains intact');
$validAfter = AppointmentScheduleValidator::validateAppointment($pdo, 2, $mon, '11:00:00', 60, 0);
assertSame(true, $validAfter['valid'], 'Non-overlapping in-hours slot (11:00-12:00) passes');
assertTrue(
    ($validAfter['start_dt'] ?? null) instanceof DateTimeImmutable
        && ($validAfter['end_dt'] ?? null) instanceof DateTimeImmutable
        && $validAfter['start_dt']->getTimezone()->getName() === 'Asia/Manila'
        && $validAfter['start_dt']->format('Y-m-d H:i:s') === "{$mon} 11:00:00"
        && $validAfter['end_dt']->format('Y-m-d H:i:s') === "{$mon} 12:00:00",
    'validateAppointment() returns timezone-aware start_dt and end_dt in business timezone'
);

// =========================================================================
// 7. ManagerController::persistOperatingHours() behavioral validation & save
// =========================================================================
$validSevenDays = [];
for ($d = 1; $d <= 5; $d++) {
    $validSevenDays[$d] = ['day_of_week' => $d, 'is_open' => '1', 'open_time' => '08:30', 'close_time' => '18:30'];
}
$validSevenDays[6] = ['day_of_week' => 6, 'is_open' => '0', 'open_time' => '09:00', 'close_time' => '17:00']; // explicitly closed via '0'
$validSevenDays[7] = ['day_of_week' => 7, 'open_time' => '09:00', 'close_time' => '17:00']; // explicitly unchecked checkbox => closed

// 7a. Missing weekday entry (#7 omitted) must be rejected without silently closing or altering DB
$missingDayPayload = $validSevenDays;
unset($missingDayPayload[7]);
$pdo->operatingHours[2][7] = ['is_open' => 1, 'open_time' => '10:00:00', 'close_time' => '16:00:00', 'day_name' => 'Sunday'];
$resMissingDay = ManagerController::persistOperatingHours($pdo, 2, $missingDayPayload, 1);
assertSame(false, $resMissingDay['ok'], 'persistOperatingHours rejects incomplete submission missing Sunday (#7)');
assertSame(1, $pdo->operatingHours[2][7]['is_open'], 'Existing Sunday operating hours remain untouched when incomplete submission is rejected');

// 7b. Malformed weekday entry (scalar instead of array, unexpected key #8, invalid is_open)
$malformedScalar = $validSevenDays;
$malformedScalar[3] = 'not-an-array';
assertSame(false, ManagerController::persistOperatingHours($pdo, 2, $malformedScalar, 1)['ok'], 'persistOperatingHours rejects non-array weekday entry');

$unexpectedKey = $validSevenDays;
$unexpectedKey[8] = ['is_open' => '1', 'open_time' => '08:00', 'close_time' => '17:00'];
assertSame(false, ManagerController::persistOperatingHours($pdo, 2, $unexpectedKey, 1)['ok'], 'persistOperatingHours rejects unexpected weekday key #8');

$badToggle = $validSevenDays;
$badToggle[1]['is_open'] = 'maybe';
assertSame(false, ManagerController::persistOperatingHours($pdo, 2, $badToggle, 1)['ok'], 'persistOperatingHours rejects invalid is_open value');

// 7c. Invalid opening/closing times & close <= open
$badFormat = $validSevenDays;
$badFormat[2]['open_time'] = '25:00';
assertSame(false, ManagerController::persistOperatingHours($pdo, 2, $badFormat, 1)['ok'], 'persistOperatingHours rejects malformed time (25:00)');

$invertedRange = $validSevenDays;
$invertedRange[4]['open_time'] = '18:00';
$invertedRange[4]['close_time'] = '09:00';
assertSame(false, ManagerController::persistOperatingHours($pdo, 2, $invertedRange, 1)['ok'], 'persistOperatingHours rejects close_time < open_time');

$equalRange = $validSevenDays;
$equalRange[4]['open_time'] = '09:00';
$equalRange[4]['close_time'] = '09:00';
assertSame(false, ManagerController::persistOperatingHours($pdo, 2, $equalRange, 1)['ok'], 'persistOperatingHours rejects close_time == open_time');

// 7d. Valid 7-day submission saves all 7 days and clears open/close times on explicitly closed days
$resValidSave = ManagerController::persistOperatingHours($pdo, 2, $validSevenDays, 1);
assertSame(true, $resValidSave['ok'], 'persistOperatingHours accepts valid 7-day submission with explicitly closed Sat/Sun');
assertSame('08:30:00', $pdo->operatingHours[2][1]['open_time'], 'Monday open_time normalized to 08:30:00');
assertSame('18:30:00', $pdo->operatingHours[2][1]['close_time'], 'Monday close_time normalized to 18:30:00');
assertSame(0, $pdo->operatingHours[2][6]['is_open'], 'Explicitly closed Saturday saved with is_open=0');
assertSame(null, $pdo->operatingHours[2][6]['open_time'], 'Closed Saturday clears open_time to NULL');
assertSame(null, $pdo->operatingHours[2][6]['close_time'], 'Closed Saturday clears close_time to NULL');
assertSame(0, $pdo->operatingHours[2][7]['is_open'], 'Unchecked Sunday saved with is_open=0');
assertSame(null, $pdo->operatingHours[2][7]['open_time'], 'Closed Sunday clears open_time to NULL');
assertSame('closed_day', AppointmentScheduleValidator::validateOperatingHours($pdo, 2, '2026-12-13', '10:00:00', 30)['rule'], 'Saved closed Sunday is immediately enforced by validator');

// =========================================================================
// 8. Method-body-level wiring & timezone-safe timestamp verification
// =========================================================================
$extractMethod = static function (string $src, string $methodName): string {
    $pattern = '/(?:public|private|protected)\s+(?:static\s+)?function\s+' . preg_quote($methodName, '/') . '\([^)]*\)[^{]*\{(.*?)\n    \}/s';
    return preg_match($pattern, $src, $m) ? $m[1] : '';
};

$apptCtrlSrc = (string)file_get_contents(APP_ROOT . '/app/Controllers/AppointmentController.php');
$staffCtrlSrc = (string)file_get_contents(APP_ROOT . '/app/Controllers/StaffController.php');
$mgrCtrlSrc = (string)file_get_contents(APP_ROOT . '/app/Controllers/ManagerController.php');
$grRecSrc = (string)file_get_contents(APP_ROOT . '/app/Controllers/GroomingReceptionistController.php');
$vetRecSrc = (string)file_get_contents(APP_ROOT . '/app/Controllers/VetClinicReceptionistController.php');
$wfSrc = (string)file_get_contents(APP_ROOT . '/app/Services/GroomingWorkflowService.php');

$storeBody = $extractMethod($apptCtrlSrc, 'store');
assertTrue(
    str_contains($storeBody, 'AppointmentScheduleValidator::resolveUnitTimezoneStrict(')
        && str_contains($storeBody, 'AppointmentScheduleValidator::validateOperatingHours('),
    'AppointmentController::store() resolves unit timezone strictly and calls validateOperatingHours()'
);

$staffSetStatusBody = $extractMethod($staffCtrlSrc, 'setStatus');
assertTrue(
    str_contains($staffSetStatusBody, 'AppointmentScheduleValidator::validateAppointment(')
        && str_contains($staffSetStatusBody, "\$valResult['start_dt']->format('Y-m-d H:i:s')")
        && str_contains($staffSetStatusBody, "\$valResult['end_dt']->format('Y-m-d H:i:s')")
        && !str_contains($staffSetStatusBody, 'strtotime('),
    'StaffController::setStatus() validates via validateAppointment() and uses validated start_dt/end_dt without strtotime()'
);

$wfConfirmBody = $extractMethod($wfSrc, 'confirmGroomingAppointment');
assertTrue(
    str_contains($wfConfirmBody, 'AppointmentScheduleValidator::validateAppointment(')
        && str_contains($wfConfirmBody, "\$valResult['start_dt']->format('Y-m-d H:i:s')")
        && str_contains($wfConfirmBody, "\$valResult['end_dt']->format('Y-m-d H:i:s')")
        && !str_contains($wfConfirmBody, 'strtotime('),
    'GroomingWorkflowService::confirmGroomingAppointment() uses validated start_dt/end_dt without strtotime()'
);

$grProposeBody = $extractMethod($grRecSrc, 'proposeSchedule');
$grWalkInBody = $extractMethod($grRecSrc, 'createWalkIn');
assertTrue(str_contains($grProposeBody, 'AppointmentScheduleValidator::validateAppointment('), 'GroomingReceptionistController::proposeSchedule() calls validateAppointment()');
assertTrue(
    str_contains($grWalkInBody, 'AppointmentScheduleValidator::validateAppointment(')
        && str_contains($grWalkInBody, "\$valResult['start_dt']->format('Y-m-d H:i:s')")
        && str_contains($grWalkInBody, "\$valResult['end_dt']->format('Y-m-d H:i:s')")
        && !str_contains($grWalkInBody, 'FROM operating_hours'),
    'GroomingReceptionistController::createWalkIn() calls validateAppointment() and uses validated start_dt/end_dt'
);

$vetAcceptBody = $extractMethod($vetRecSrc, 'acceptRequest');
$vetProposeBody = $extractMethod($vetRecSrc, 'proposeSchedule');
$vetWalkInBody = $extractMethod($vetRecSrc, 'createWalkIn');
assertTrue(
    str_contains($vetAcceptBody, 'AppointmentScheduleValidator::validateAppointment(')
        && str_contains($vetAcceptBody, "\$valResult['start_dt']->format('Y-m-d H:i:s')")
        && str_contains($vetAcceptBody, "\$valResult['end_dt']->format('Y-m-d H:i:s')"),
    'VetClinicReceptionistController::acceptRequest() calls validateAppointment() and uses validated start_dt/end_dt'
);
assertTrue(str_contains($vetProposeBody, 'AppointmentScheduleValidator::validateAppointment('), 'VetClinicReceptionistController::proposeSchedule() calls validateAppointment()');
assertTrue(
    str_contains($vetWalkInBody, 'AppointmentScheduleValidator::validateAppointment(')
        && str_contains($vetWalkInBody, "\$valResult['start_dt']->format('Y-m-d H:i:s')")
        && str_contains($vetWalkInBody, "\$valResult['end_dt']->format('Y-m-d H:i:s')")
        && !str_contains($vetWalkInBody, 'FROM operating_hours'),
    'VetClinicReceptionistController::createWalkIn() calls validateAppointment() and uses validated start_dt/end_dt'
);

$mgrStatusBody = $extractMethod($mgrCtrlSrc, 'updateAppointmentStatus');
$mgrHoursBody = $extractMethod($mgrCtrlSrc, 'updateOperatingHours');
assertTrue(
    str_contains($mgrStatusBody, 'AppointmentScheduleValidator::validateAppointment(')
        && str_contains($mgrStatusBody, "\$valResult['start_dt']->format('Y-m-d H:i:s')")
        && str_contains($mgrStatusBody, "\$valResult['end_dt']->format('Y-m-d H:i:s')")
        && !str_contains($mgrStatusBody, 'strtotime('),
    'ManagerController::updateAppointmentStatus() calls validateAppointment() and uses validated start_dt/end_dt without strtotime()'
);
assertTrue(str_contains($mgrHoursBody, 'self::persistOperatingHours('), 'ManagerController::updateOperatingHours() delegates to strict persistOperatingHours()');

echo "Operating Hours & Timezone Tests: {$passed} passed, {$failed} failed\n";
exit($failed === 0 ? 0 : 1);
