<?php
declare(strict_types=1);

/**
 * PawCariño — Grooming Customer Schedule Proposal Acceptance, Billing UI & Branding Tests (DB-Free)
 *
 * Verifies:
 *  1. Customer acceptance of eligible Awaiting Customer Response Grooming proposal
 *  2. Ownership check (another customer rejected with 403)
 *  3. Status eligibility (Pending, Confirmed, Cancelled, Rejected cannot be accepted by customer)
 *  4. Schedule revalidation (same-start conflict, overlap conflict, invalid/past proposed schedule)
 *  5. Duplicate / repeated acceptance protection (409, zero duplicate seeding or audit logs)
 *  6. Exact duration calculation, appointment_begin/end, performed_service seeding, and audit logging
 *  7. Shared receptionist acceptance preserved via confirmGroomingAppointment(..., 'receptionist')
 *  8. Notes parser strips internal proposal/decline markers & JSON blobs while preserving explanation
 *  9. Rendered appointments/show.php (proposal card + CSRF form; hidden for Pending)
 * 10. Business branding defaults & custom business_settings preservation (UnitPaymentConfigService)
 * 11. Billing modal & printable receipt/invoice structural/print CSS checks
 * 12. Strictly DB-free (asserts Database::$pdo === null)
 */

define('APP_ROOT', dirname(__DIR__));

require_once APP_ROOT . '/app/Core/Core.php';
require_once APP_ROOT . '/app/Models/Audit.php';
require_once APP_ROOT . '/app/Models/AppointmentScheduleValidator.php';
require_once APP_ROOT . '/app/Services/Payment/UnitPaymentConfigService.php';
require_once APP_ROOT . '/app/Services/GroomingWorkflowService.php';
require_once APP_ROOT . '/app/Controllers/StaffController.php';
require_once APP_ROOT . '/app/Controllers/AppointmentController.php';

if (!class_exists('App\\Models\\Units', false)) {
    eval('namespace App\\Models; final class Units { public const PET_STORE = "Pet Store"; public const VET_CLINIC = "Veterinary Clinic"; public const GROOMING = "Grooming Services"; public static function petStoreId(): int { return 1; } public static function vetClinicId(): int { return 2; } public static function groomingId(): int { return 3; } }');
}

if (!function_exists('e')) {
    function e(mixed $v): string
    {
        return htmlspecialchars((string)($v ?? ''), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
if (!function_exists('money')) {
    function money(mixed $v): string
    {
        return '₱' . number_format((float)$v, 2);
    }
}

use App\Core\Database;
use App\Services\GroomingWorkflowService;
use App\Services\Payment\UnitPaymentConfigService;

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

final class ProposalFakeStmt extends PDOStatement
{
    private ProposalFakePdo $pdo;
    private string $sql;
    /** @var array<int, array<string, mixed>> */
    private array $rows = [];
    private int $idx = 0;
    private int $affected = 0;

    public function __construct(ProposalFakePdo $pdo, string $sql)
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

final class ProposalFakePdo extends PDO
{
    public bool $txActive = false;
    public int $commits = 0;
    public int $rollbacks = 0;
    public int $maxOverlapMinutes = 15;
    public string $timezone = 'Asia/Manila';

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
    public array $appointments = [];
    /** @var array<int, array<string, mixed>> */
    public array $appointmentPets = [];
    /** @var array<int, array<string, mixed>> */
    public array $requestedServices = [];
    /** @var array<int, array<string, mixed>> */
    public array $performedServices = [];
    /** @var array<int, array<string, mixed>> */
    public array $services = [];
    /** @var array<int, array<string, mixed>> */
    public array $auditLogs = [];

    public function __construct()
    {
        // Strictly DB-free
    }

    public function inTransaction(): bool { return $this->txActive; }
    public function beginTransaction(): bool { $this->txActive = true; return true; }
    public function commit(): bool { $this->txActive = false; $this->commits++; return true; }
    public function rollBack(): bool { $this->txActive = false; $this->rollbacks++; return true; }
    public function exec(string $statement): int|false { return 0; }

    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        return new ProposalFakeStmt($this, $query);
    }

    public function query(string $query, ?int $fetchMode = null, mixed ...$fetchModeArgs): PDOStatement|false
    {
        $s = new ProposalFakeStmt($this, $query);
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

        // 1. Timezone lookup
        if (str_contains($norm, 'SELECT timezone FROM business_settings')) {
            return ['rows' => [['timezone' => $this->timezone]]];
        }

        // 2. Workflow columns check
        if (str_contains($norm, 'FROM information_schema.COLUMNS') && str_contains($norm, 'confirmed_at')) {
            return ['rows' => [['cnt' => 4]]];
        }

        // 3. business_settings FOR UPDATE / max_appointment_overlap_minutes
        if (str_contains($norm, 'FROM business_settings WHERE business_unit_id = ?')) {
            return ['rows' => [[
                'setting_id' => 3,
                'max_appointment_overlap_minutes' => $this->maxOverlapMinutes,
            ]]];
        }

        // 4. Lock appointment FOR UPDATE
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

        // 5. Active service occurrences lookup via performed_service
        if (str_starts_with($norm, 'SELECT ') && str_contains($norm, 'FROM performed_service ps JOIN appointment_pet ap')) {
            $aid = (int)$params[0];
            $out = [];
            foreach ($this->performedServices as $idx => $ps) {
                $ap = $this->appointmentPets[(int)$ps['appointment_pet_id']] ?? null;
                if ($ap && (int)$ap['appointment_id'] === $aid) {
                    $sid = (int)$ps['service_id'];
                    $sv = $this->services[$sid] ?? ['service_name' => 'Grooming Service', 'base_price' => 0.0, 'estimated_duration_minutes' => 30];
                    $out[] = [
                        'performed_service_id' => (int)($ps['performed_service_id'] ?? ($idx + 1)),
                        'requested_pet_service_id' => $ps['requested_pet_service_id'] ?? null,
                        'appointment_pet_id' => (int)$ps['appointment_pet_id'],
                        'service_id' => $sid,
                        'performed_price' => (float)($ps['performed_price'] ?? ($sv['base_price'] ?? 0.0)),
                        'performed_status' => (string)($ps['performed_status'] ?? 'pending'),
                        'performer_employee_id' => $ps['performer_employee_id'] ?? null,
                        'service_name' => (string)($sv['service_name'] ?? 'Grooming Service'),
                        'base_price' => (float)($sv['base_price'] ?? 0.0),
                        'estimated_duration_minutes' => (int)($sv['estimated_duration_minutes'] ?? 30),
                    ];
                }
            }
            return ['rows' => $out];
        }

        // 6. Active service occurrences lookup via requested_pet_service
        if (str_starts_with($norm, 'SELECT ') && str_contains($norm, 'FROM requested_pet_service rps JOIN appointment_pet ap')) {
            $aid = (int)$params[0];
            $out = [];
            foreach ($this->requestedServices as $idx => $rps) {
                $ap = $this->appointmentPets[(int)$rps['appointment_pet_id']] ?? null;
                if ($ap && (int)$ap['appointment_id'] === $aid && ($rps['request_status'] ?? 'pending') !== 'declined') {
                    $sid = (int)$rps['service_id'];
                    $sv = $this->services[$sid] ?? ['service_name' => 'Grooming Service', 'base_price' => 0.0, 'estimated_duration_minutes' => 30];
                    $out[] = [
                        'requested_pet_service_id' => (int)($rps['requested_pet_service_id'] ?? ($idx + 1)),
                        'appointment_pet_id' => (int)$rps['appointment_pet_id'],
                        'service_id' => $sid,
                        'requested_price' => (float)($rps['requested_price'] ?? ($sv['base_price'] ?? 0.0)),
                        'request_status' => (string)($rps['request_status'] ?? 'pending'),
                        'service_name' => (string)($sv['service_name'] ?? 'Grooming Service'),
                        'base_price' => (float)($sv['base_price'] ?? 0.0),
                        'estimated_duration_minutes' => (int)($sv['estimated_duration_minutes'] ?? 30),
                    ];
                }
            }
            return ['rows' => $out];
        }

        // 7. AppointmentScheduleValidator existing schedule query
        if (str_contains($norm, "st.status_name IN ('Confirmed', 'In Progress', 'Completed')")) {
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
            return ['rows' => $out];
        }

        // 8. Status ID lookup for Confirmed or Pending
        if (str_contains($norm, "FROM appointment_status WHERE status_name = 'Confirmed'")) {
            return ['rows' => [['appointment_status_id' => 3]]];
        }
        if (str_contains($norm, "FROM appointment_status WHERE status_name = 'Pending'")) {
            return ['rows' => [['appointment_status_id' => 1]]];
        }

        // 8b. Operating hours check (7-day valid schedule for happy-path proposal fixtures)
        if (str_contains($norm, 'FROM operating_hours')) {
            $dow = isset($params[1]) ? (int)$params[1] : 1;
            return ['rows' => [[
                'is_open' => 1,
                'open_time' => '08:00:00',
                'close_time' => '19:00:00',
                'day_name' => \App\Models\AppointmentScheduleValidator::DAY_NAMES[$dow] ?? 'Monday',
            ]]];
        }

        // 9b. Optimistic UPDATE appointment for customer counter-proposal
        if (str_starts_with($norm, 'UPDATE appointment SET appointment_status_id = ?, preferred_date = ?, preferred_time = ?, notes = ?')) {
            [$pendId, $newDate, $newTime, $newNotes, $aid, $unitId, $curStId] = [
                (int)$params[0], (string)$params[1], (string)$params[2], (string)$params[3],
                (int)$params[4], (int)$params[5], (int)$params[6],
            ];
            $a = $this->appointments[$aid] ?? null;
            if (
                $a
                && (int)$a['business_unit_id'] === $unitId
                && (int)$a['appointment_status_id'] === $curStId
                && empty($a['appointment_begin'])
            ) {
                $this->appointments[$aid]['appointment_status_id'] = $pendId;
                $this->appointments[$aid]['preferred_date'] = $newDate;
                $this->appointments[$aid]['preferred_time'] = $newTime;
                $this->appointments[$aid]['notes'] = $newNotes;
                return ['affected' => 1];
            }
            return ['affected' => 0];
        }

        // 9. Optimistic UPDATE appointment to Confirmed (with or without setting preferred_time)
        if (str_starts_with($norm, 'UPDATE appointment SET appointment_status_id = ?, preferred_time = ?, appointment_begin = ?, appointment_end = ?')) {
            [$confId, $prefTime, $beginDt, $endDt, $aid, $unitId, $curStId] = [
                (int)$params[0], (string)$params[1], (string)$params[2], (string)$params[3],
                (int)$params[4], (int)$params[5], (int)$params[6],
            ];
            $a = $this->appointments[$aid] ?? null;
            if (
                $a
                && (int)$a['business_unit_id'] === $unitId
                && (int)$a['appointment_status_id'] === $curStId
                && empty($a['appointment_begin'])
            ) {
                $this->appointments[$aid]['appointment_status_id'] = $confId;
                $this->appointments[$aid]['preferred_time'] = $prefTime;
                $this->appointments[$aid]['appointment_begin'] = $beginDt;
                $this->appointments[$aid]['appointment_end'] = $endDt;
                $this->appointments[$aid]['confirmed_at'] = '2026-12-03 15:30:00';
                return ['affected' => 1];
            }
            return ['affected' => 0];
        }
        if (str_starts_with($norm, 'UPDATE appointment SET appointment_status_id = ?, appointment_begin = ?, appointment_end = ?')) {
            [$confId, $beginDt, $endDt, $aid, $unitId, $curStId] = [
                (int)$params[0], (string)$params[1], (string)$params[2],
                (int)$params[3], (int)$params[4], (int)$params[5],
            ];
            $a = $this->appointments[$aid] ?? null;
            if (
                $a
                && (int)$a['business_unit_id'] === $unitId
                && (int)$a['appointment_status_id'] === $curStId
                && empty($a['appointment_begin'])
            ) {
                $this->appointments[$aid]['appointment_status_id'] = $confId;
                $this->appointments[$aid]['appointment_begin'] = $beginDt;
                $this->appointments[$aid]['appointment_end'] = $endDt;
                $this->appointments[$aid]['confirmed_at'] = '2026-12-03 15:30:00';
                return ['affected' => 1];
            }
            return ['affected' => 0];
        }

        // 10. seedMissingGroomingPerformedServices
        if (str_contains($norm, 'INSERT INTO performed_service')) {
            $aid = (int)$params[0];
            $inserted = 0;
            foreach ($this->requestedServices as $rps) {
                $ap = $this->appointmentPets[(int)$rps['appointment_pet_id']] ?? null;
                if (!$ap || (int)$ap['appointment_id'] !== $aid || ($rps['request_status'] ?? 'pending') === 'declined') {
                    continue;
                }
                $exists = false;
                foreach ($this->performedServices as $ps) {
                    if ((int)$ps['appointment_pet_id'] === (int)$rps['appointment_pet_id'] && (int)$ps['service_id'] === (int)$rps['service_id']) {
                        $exists = true;
                        break;
                    }
                }
                if (!$exists) {
                    $newId = count($this->performedServices) + 1;
                    $this->performedServices[$newId] = [
                        'performed_service_id' => $newId,
                        'appointment_pet_id' => (int)$rps['appointment_pet_id'],
                        'service_id' => (int)$rps['service_id'],
                        'performer_employee_id' => null,
                        'performed_price' => (float)$rps['requested_price'],
                        'quantity' => 1,
                        'performed_status' => 'pending',
                    ];
                    $inserted++;
                }
            }
            return ['affected' => $inserted];
        }

        // 11. Audit::record
        if (str_starts_with(strtoupper($norm), 'INSERT INTO AUDIT_LOG')) {
            $this->auditLogs[] = [
                'actor_user_id' => $params[0],
                'business_unit_id' => $params[1],
                'action_code' => $params[2],
                'target_type' => $params[3],
                'target_id' => $params[4],
                'summary' => $params[6],
                'old_value' => $params[7],
                'new_value' => $params[8],
            ];
            return ['affected' => 1];
        }

        // 12. syncDueConfirmedAppointmentsToPending
        if (str_contains($norm, "JOIN appointment_status st_pend ON st_pend.status_name = 'Pending'")) {
            $unitId = (int)$params[0];
            $todayLocal = (string)$params[1];
            $changed = 0;
            foreach ($this->appointments as &$a) {
                if ((int)$a['business_unit_id'] === $unitId && (int)$a['appointment_status_id'] === 3 && (string)$a['preferred_date'] <= $todayLocal) {
                    $a['appointment_status_id'] = 1;
                    $changed++;
                }
            }
            unset($a);
            return ['affected' => $changed];
        }

        throw new RuntimeException('Unexpected SQL in ProposalFakePdo: ' . $norm);
    }
}

function makeProposalPdo(): ProposalFakePdo
{
    $db = new ProposalFakePdo();
    $db->services = [
        2 => ['service_id' => 2, 'service_name' => 'Full Grooming (Bath + Haircut)', 'estimated_duration_minutes' => 90],
        3 => ['service_id' => 3, 'service_name' => 'Nail Trim', 'estimated_duration_minutes' => 15],
    ];
    $db->appointments = [
        // Eligible Awaiting Customer Response proposal for customer 10 (future date 2026-12-06 at 14:00)
        10 => [
            'appointment_id' => 10,
            'business_unit_id' => 3,
            'customer_id' => 10,
            'appointment_status_id' => 2, // Awaiting Customer Response
            'preferred_date' => '2026-12-06',
            'preferred_time' => '14:00:00',
            'appointment_begin' => null,
            'appointment_end' => null,
            'confirmed_at' => null,
            'notes' => "Please be gentle.\n[Proposed by Receptionist: Dec 3, 2026 11:00 PM -> New Date: 2026-12-06, New Time: 14:00. Note: Morning slot is full; 2 PM is open with Master Stylist.]",
        ],
        // Ordinary Pending request for customer 10 (NOT eligible for customer acceptance)
        11 => [
            'appointment_id' => 11,
            'business_unit_id' => 3,
            'customer_id' => 10,
            'appointment_status_id' => 1, // Pending
            'preferred_date' => '2026-12-07',
            'preferred_time' => '10:00:00',
            'appointment_begin' => null,
            'appointment_end' => null,
            'confirmed_at' => null,
            'notes' => 'Normal pending request',
        ],
        // Cancelled appointment
        12 => [
            'appointment_id' => 12,
            'business_unit_id' => 3,
            'customer_id' => 10,
            'appointment_status_id' => 6, // Cancelled
            'preferred_date' => '2026-12-08',
            'preferred_time' => '11:00:00',
            'appointment_begin' => null,
            'appointment_end' => null,
            'confirmed_at' => null,
            'notes' => '',
        ],
        // Existing confirmed appointment on 2026-12-09 10:00–11:00 (for overlap conflict testing)
        13 => [
            'appointment_id' => 13,
            'business_unit_id' => 3,
            'customer_id' => 20,
            'appointment_status_id' => 3, // Confirmed
            'preferred_date' => '2026-12-09',
            'preferred_time' => '10:00:00',
            'appointment_begin' => '2026-12-09 10:00:00',
            'appointment_end' => '2026-12-09 11:00:00',
            'confirmed_at' => '2026-12-03 08:00:00',
            'notes' => '',
        ],
        // Proposal conflicting with appointment #13 (2026-12-09 10:30 overlaps 30 min > 15 min max)
        14 => [
            'appointment_id' => 14,
            'business_unit_id' => 3,
            'customer_id' => 10,
            'appointment_status_id' => 2, // Awaiting Customer Response
            'preferred_date' => '2026-12-09',
            'preferred_time' => '10:30:00',
            'appointment_begin' => null,
            'appointment_end' => null,
            'confirmed_at' => null,
            'notes' => '',
        ],
        // Proposal with past date
        15 => [
            'appointment_id' => 15,
            'business_unit_id' => 3,
            'customer_id' => 10,
            'appointment_status_id' => 2, // Awaiting Customer Response
            'preferred_date' => '2026-12-01',
            'preferred_time' => '10:00:00',
            'appointment_begin' => null,
            'appointment_end' => null,
            'confirmed_at' => null,
            'notes' => '',
        ],
    ];
    $db->appointmentPets = [
        100 => ['appointment_pet_id' => 100, 'appointment_id' => 10, 'pet_id' => 1],
        101 => ['appointment_pet_id' => 101, 'appointment_id' => 11, 'pet_id' => 1],
        104 => ['appointment_pet_id' => 104, 'appointment_id' => 14, 'pet_id' => 1],
        105 => ['appointment_pet_id' => 105, 'appointment_id' => 15, 'pet_id' => 1],
    ];
    $db->requestedServices = [
        1 => ['appointment_pet_id' => 100, 'service_id' => 2, 'requested_price' => 55.00, 'request_status' => 'pending'],
        2 => ['appointment_pet_id' => 100, 'service_id' => 3, 'requested_price' => 8.00, 'request_status' => 'pending'],
        3 => ['appointment_pet_id' => 101, 'service_id' => 2, 'requested_price' => 55.00, 'request_status' => 'pending'],
        4 => ['appointment_pet_id' => 104, 'service_id' => 2, 'requested_price' => 55.00, 'request_status' => 'pending'],
        5 => ['appointment_pet_id' => 105, 'service_id' => 2, 'requested_price' => 55.00, 'request_status' => 'pending'],
    ];
    return $db;
}

$now = new DateTimeImmutable('2026-12-03 15:00:00', new DateTimeZone('UTC'));

// =========================================================================
// 1. Customer Acceptance of Eligible Proposal
// =========================================================================
$db = makeProposalPdo();
$res = GroomingWorkflowService::confirmGroomingAppointment($db, 10, 501, 'customer', 10, $now);
assertSame(true, $res['ok'], 'Correct customer can accept eligible Awaiting Customer Response proposal');
assertSame(200, $res['code'], 'Accepted proposal returns 200');
assertSame(105, $res['duration_minutes'], 'Actual duration calculated from Full Grooming (90) + Nail Trim (15) = 105 min');
assertSame('2026-12-06 14:00:00', $res['appointment_begin'], 'Confirmed appointment_begin matches proposed date/time');
assertSame('2026-12-06 15:45:00', $res['appointment_end'], 'Confirmed appointment_end uses actual 105 min duration');
assertSame(3, $db->appointments[10]['appointment_status_id'], 'Appointment status updated to Confirmed (3)');
assertSame(2, count($db->performedServices), 'Performed services idempotently seeded (2 lines)');
assertSame(null, $db->performedServices[1]['performer_employee_id'], 'Seeded performed_service keeps performer_employee_id = NULL');
assertSame(1, count($db->auditLogs), 'Exactly 1 audit log written');
assertSame('grooming.appointment.proposal_accepted', $db->auditLogs[0]['action_code'], 'Audit action_code records customer proposal acceptance');
assertSame(1, $db->commits, 'Transaction committed once');

// Repeated submission must NOT confirm twice or duplicate audit/seeding
$dup = GroomingWorkflowService::confirmGroomingAppointment($db, 10, 501, 'customer', 10, $now);
assertSame(false, $dup['ok'], 'Repeated customer acceptance is rejected');
assertSame(409, $dup['code'], 'Repeated customer acceptance returns 409');
assertSame(2, count($db->performedServices), 'Repeated submission does not duplicate performed_service rows');
assertSame(1, count($db->auditLogs), 'Repeated submission does not duplicate audit log');

// =========================================================================
// 2. Ownership & Status Eligibility Guards
// =========================================================================
$db = makeProposalPdo();
$otherCust = GroomingWorkflowService::confirmGroomingAppointment($db, 10, 999, 'customer', 999, $now);
assertSame(false, $otherCust['ok'], 'Another customer cannot accept proposal');
assertSame(403, $otherCust['code'], 'Another customer receives 403');
assertSame(2, $db->appointments[10]['appointment_status_id'], 'Status unchanged after unauthorized attempt');
assertSame(0, count($db->auditLogs), 'Zero audit logs on unauthorized attempt');

$pendingAttempt = GroomingWorkflowService::confirmGroomingAppointment($db, 11, 501, 'customer', 10, $now);
assertSame(false, $pendingAttempt['ok'], 'Customer cannot accept ordinary Pending request');
assertSame(422, $pendingAttempt['code'], 'Pending request acceptance returns 422');
assertSame(1, $db->appointments[11]['appointment_status_id'], 'Pending request stays Pending');

$cancelAttempt = GroomingWorkflowService::confirmGroomingAppointment($db, 12, 501, 'customer', 10, $now);
assertSame(false, $cancelAttempt['ok'], 'Customer cannot accept Cancelled appointment');
assertSame(422, $cancelAttempt['code'], 'Cancelled appointment returns 422');

// =========================================================================
// 3. Schedule Availability & Past-Date Revalidation
// =========================================================================
$conflict = GroomingWorkflowService::confirmGroomingAppointment($db, 14, 501, 'customer', 10, $now);
assertSame(false, $conflict['ok'], 'Unavailable overlapping proposed schedule is rejected');
assertSame(409, $conflict['code'], 'Schedule conflict returns 409');
assertSame(2, $db->appointments[14]['appointment_status_id'], 'Conflicting proposal remains Awaiting Customer Response');
assertSame(0, count($db->performedServices), 'Zero performed_service rows seeded on conflict');

$past = GroomingWorkflowService::confirmGroomingAppointment($db, 15, 501, 'customer', 10, $now);
assertSame(false, $past['ok'], 'Past proposed schedule date is rejected');
assertSame(422, $past['code'], 'Past proposed schedule returns 422');

// =========================================================================
// 4. Receptionist Acceptance Preserved Through Shared Service
// =========================================================================
$recRes = GroomingWorkflowService::confirmGroomingAppointment($db, 11, 211, 'receptionist', null, $now);
assertSame(true, $recRes['ok'], 'Receptionist can still accept Pending request via shared confirmGroomingAppointment()');
assertSame('2026-12-07 10:00:00', $recRes['appointment_begin'], 'Receptionist acceptance computes appointment_begin');
assertSame('2026-12-07 11:30:00', $recRes['appointment_end'], 'Receptionist acceptance computes appointment_end (90 min)');
assertSame('grooming.appointment.accept', $db->auditLogs[0]['action_code'], 'Receptionist acceptance logs grooming.appointment.accept');

// Receptionist cannot directly accept a Pending request with unspecified preferred_time without setting a time
$dbNoTime = makeProposalPdo();
$dbNoTime->appointments[11]['preferred_time'] = null;
$noTimeRes = GroomingWorkflowService::confirmGroomingAppointment($dbNoTime, 11, 211, 'receptionist', null, $now);
assertSame(false, $noTimeRes['ok'], 'Receptionist direct acceptance is rejected when preferred_time is unspecified and no time is set');
assertSame(422, $noTimeRes['code'], 'Unspecified preferred_time without assignedTime returns 422');
assertSame(1, $dbNoTime->appointments[11]['appointment_status_id'], 'Unspecified preferred_time request stays Pending after rejected direct accept');
assertSame(null, $dbNoTime->appointments[11]['appointment_begin'], 'Unspecified preferred_time request keeps appointment_begin NULL');

// Receptionist sets start time while accepting a Pending request with unspecified preferred_time -> Confirmed directly
$setTimeRes = GroomingWorkflowService::confirmGroomingAppointment($dbNoTime, 11, 211, 'receptionist', null, $now, '14:30');
assertSame(true, $setTimeRes['ok'], 'Receptionist can accept unspecified-time request by setting a valid start time');
assertSame(200, $setTimeRes['code'], 'Receptionist set-time acceptance returns 200');
assertSame(3, $dbNoTime->appointments[11]['appointment_status_id'], 'Receptionist set-time acceptance directly confirms the appointment');
assertSame('14:30:00', $dbNoTime->appointments[11]['preferred_time'], 'Receptionist set-time acceptance persists preferred_time');
assertSame('2026-12-07 14:30:00', $setTimeRes['appointment_begin'], 'Receptionist set-time acceptance computes appointment_begin');
assertSame('2026-12-07 16:00:00', $setTimeRes['appointment_end'], 'Receptionist set-time acceptance computes appointment_end (90 min)');

$grApptViewSrc = file_get_contents(APP_ROOT . '/app/Views/grooming_receptionist/appointments.php') ?: '';
assertTrue(str_contains($grApptViewSrc, 'openAcceptSetTimeModal(') && str_contains($grApptViewSrc, 'name="scheduled_time"'), 'Grooming receptionist requests view opens set-time modal on Accept Schedule when preferred_time is unspecified');
assertTrue(str_contains($grApptViewSrc, 'disabled aria-disabled="true"'), 'Grooming receptionist requests view disables Propose Alternative Time when preferred_time is unspecified');

// =========================================================================
// 4b. Customer Counter-Proposal (Propose a Different Time)
// =========================================================================
$cpDb = makeProposalPdo();
$cpOk = GroomingWorkflowService::customerProposeGroomingSchedule(
    $cpDb,
    10,
    501,
    10,
    '2026-12-08',
    '15:30',
    'Afternoon works better after 3 PM',
    $now
);
assertSame(true, $cpOk['ok'], 'Eligible customer can counter-propose a different date/time');
assertSame(200, $cpOk['code'], 'Customer counter-proposal returns 200');
assertSame('2026-12-08', $cpDb->appointments[10]['preferred_date'], 'Counter-proposal updates preferred_date');
assertSame('15:30:00', $cpDb->appointments[10]['preferred_time'], 'Counter-proposal updates preferred_time');
assertSame(1, $cpDb->appointments[10]['appointment_status_id'], 'Counter-proposal moves status back to Pending for receptionist review');
assertSame(null, $cpDb->appointments[10]['appointment_begin'], 'Counter-proposal keeps appointment_begin NULL (hidden from Salon Workers)');
assertSame(1, count($cpDb->auditLogs), 'Counter-proposal writes 1 audit log');
assertSame('grooming.appointment.customer_counter_proposed', $cpDb->auditLogs[0]['action_code'], 'Audit action_code records customer counter-proposal');

// Repeated counter-proposal after returning to Pending is rejected
$cpRepeat = GroomingWorkflowService::customerProposeGroomingSchedule($cpDb, 10, 501, 10, '2026-12-08', '16:00', '', $now);
assertSame(false, $cpRepeat['ok'], 'Customer cannot counter-propose again while status is already Pending');
assertSame(422, $cpRepeat['code'], 'Counter-proposing a Pending request returns 422');

// Ownership, conflict, past date, and invalid time guards
$cpDb2 = makeProposalPdo();
$cpOther = GroomingWorkflowService::customerProposeGroomingSchedule($cpDb2, 10, 999, 999, '2026-12-08', '15:00', '', $now);
assertSame(false, $cpOther['ok'], 'Another customer cannot counter-propose');
assertSame(403, $cpOther['code'], 'Another customer counter-proposal returns 403');

$cpConflict = GroomingWorkflowService::customerProposeGroomingSchedule($cpDb2, 10, 501, 10, '2026-12-09', '10:30', '', $now);
assertSame(false, $cpConflict['ok'], 'Conflicting counter-proposed time is rejected');
assertSame(409, $cpConflict['code'], 'Conflicting counter-proposed time returns 409');

$cpPast = GroomingWorkflowService::customerProposeGroomingSchedule($cpDb2, 10, 501, 10, '2026-12-01', '10:00', '', $now);
assertSame(false, $cpPast['ok'], 'Past counter-proposed date is rejected');
assertSame(422, $cpPast['code'], 'Past counter-proposed date returns 422');

$cpParsed = GroomingWorkflowService::parseCustomerAppointmentNotes($cpDb->appointments[10]['notes']);
assertSame('Please be gentle.', $cpParsed['customer_notes'], 'Counter-proposal marker stripped from customer_notes');
assertTrue($cpParsed['customer_counter_proposal'] !== null, 'Counter-proposal metadata parsed cleanly');
assertSame('Afternoon works better after 3 PM', $cpParsed['customer_counter_proposal']['note'], 'Customer counter-proposal note extracted cleanly');

// =========================================================================
// 5. Customer Notes Parser & appointments/show.php Rendering
// =========================================================================
$parsed = GroomingWorkflowService::parseCustomerAppointmentNotes($db->appointments[10]['notes']);
assertSame('Please be gentle.', $parsed['customer_notes'], 'Customer notes preserved without internal proposal marker');
assertTrue($parsed['proposal'] !== null, 'Latest receptionist proposal parsed');
assertSame('Morning slot is full; 2 PM is open with Master Stylist.', $parsed['proposal']['explanation'], 'Receptionist proposal explanation extracted cleanly');

$parsedJson = GroomingWorkflowService::parseCustomerAppointmentNotes(json_encode([
    'raw' => "Sensitive ears.\n[Proposed by Receptionist: Dec 3, 2026 10:00 AM -> New Date: 2026-12-06, New Time: 14:00. Note: Rescheduled to afternoon]",
    'billing' => ['invoice_id' => 9, 'total_cost' => 63],
]));
assertSame('Sensitive ears.', $parsedJson['customer_notes'], 'JSON billing metadata never leaks into customer-facing notes');
assertSame('Rescheduled to afternoon', $parsedJson['proposal']['explanation'], 'Proposal extracted cleanly even after billing JSON wrapping');

$_SESSION = ['csrf' => 'proposal-test-csrf'];
$renderShow = static function (array $vars): string {
    extract($vars, EXTR_SKIP);
    ob_start();
    require APP_ROOT . '/app/Views/appointments/show.php';
    return (string)ob_get_clean();
};

$showProposalHtml = $renderShow([
    'a' => array_merge($db->appointments[10], ['status_name' => 'Awaiting Customer Response', 'created_at' => '2026-12-03 10:00:00']),
    'lines' => [
        ['pet_name' => 'Dawg', 'service_name' => 'Full Grooming (Bath + Haircut)', 'estimated_duration_minutes' => 90, 'requested_price' => 55],
        ['pet_name' => 'Dawg', 'service_name' => 'Nail Trim', 'estimated_duration_minutes' => 15, 'requested_price' => 8],
    ],
    'parsedNotes' => $parsed,
    'canAcceptProposal' => true,
    'totalDurationMinutes' => 105,
]);
assertTrue(str_contains($showProposalHtml, 'Proposed Alternative Schedule'), 'show.php renders Proposed Alternative Schedule card');
assertTrue(str_contains($showProposalHtml, 'Accept Proposed Schedule'), 'show.php renders Accept Proposed Schedule button');
assertTrue(str_contains($showProposalHtml, 'action="/appointments/10/accept-proposal"'), 'show.php posts to /appointments/{id}/accept-proposal');
assertTrue(str_contains($showProposalHtml, 'Propose a Different Time'), 'show.php renders Propose a Different Time toggle');
assertTrue(str_contains($showProposalHtml, 'action="/appointments/10/propose-schedule"'), 'show.php renders customer counter-proposal form');
assertTrue(str_contains($showProposalHtml, 'name="csrf_token"'), 'show.php proposal form includes CSRF token');
assertTrue(str_contains($showProposalHtml, 'Morning slot is full; 2 PM is open with Master Stylist.'), 'show.php displays receptionist explanation cleanly');
assertTrue(!str_contains($showProposalHtml, '[Proposed by Receptionist:'), 'show.php NEVER exposes internal proposal marker formatting');
assertTrue(!str_contains($showProposalHtml, '[Counter-Proposed by Customer:'), 'show.php NEVER exposes internal counter-proposal marker formatting');

$showPendingHtml = $renderShow([
    'a' => array_merge($db->appointments[11], ['status_name' => 'Pending', 'created_at' => '2026-12-03 10:00:00', 'appointment_begin' => null]),
    'lines' => [['pet_name' => 'Dawg', 'service_name' => 'Full Grooming (Bath + Haircut)', 'estimated_duration_minutes' => 90, 'requested_price' => 55]],
    'parsedNotes' => GroomingWorkflowService::parseCustomerAppointmentNotes($db->appointments[11]['notes']),
    'canAcceptProposal' => false,
    'totalDurationMinutes' => 90,
]);
assertTrue(!str_contains($showPendingHtml, 'Accept Proposed Schedule'), 'Pending request does NOT show Accept Proposed Schedule action');

// =========================================================================
// 6. Business Branding Resolution (UnitPaymentConfigService)
// =========================================================================
assertSame('PawCariño Grooming Services', UnitPaymentConfigService::defaultBusinessName('Grooming Services'), 'Default business name uses PawCariño branding');
assertSame('PawCariño Grooming Services', UnitPaymentConfigService::resolveBusinessDisplayName('VETGRPET Grooming Services', 'Grooming Services'), 'Untouched legacy VETGRPET default resolves to PawCariño Grooming Services');
assertSame('PawCariño Grooming Services', UnitPaymentConfigService::resolveBusinessDisplayName('', 'Grooming Services'), 'Blank business_name falls back to PawCariño Grooming Services');
assertSame('PawCariño Makati Grooming Salon', UnitPaymentConfigService::resolveBusinessDisplayName('PawCariño Makati Grooming Salon', 'Grooming Services'), 'Manager-customized business name in business_settings is preserved verbatim');

// =========================================================================
// 7. Billing Modal & Receipt Print/Responsive Checks
// =========================================================================
$billingViewSrc = file_get_contents(APP_ROOT . '/app/Views/grooming_receptionist/billing.php') ?: '';
assertTrue(str_contains($billingViewSrc, 'gr-bill-dialog') && str_contains($billingViewSrc, 'gr-bill-modal-body'), 'Billing modal uses dedicated scrollable shell');
assertTrue(str_contains($billingViewSrc, 'gr-bill-waive-btn') && str_contains($billingViewSrc, 'Charge ₱0 (Waive)'), 'Billing modal visually distinguishes Charge ₱0 waiver action');
assertTrue(str_contains($billingViewSrc, 'gr-bill-line-error'), 'Billing modal displays per-line validation errors close to adjustment inputs');
assertTrue(str_contains($billingViewSrc, 'fillExactPayment()'), 'Billing modal provides Exact payment quick-fill');

$receiptViewSrc = file_get_contents(APP_ROOT . '/app/Views/grooming_receptionist/receipt.php') ?: '';
assertTrue(str_contains($receiptViewSrc, '@media print') && str_contains($receiptViewSrc, '.topbar') && str_contains($receiptViewSrc, '.no-print'), 'Receipt print CSS excludes navigation and non-print UI chrome');
assertTrue(str_contains($receiptViewSrc, 'pawcarino-emblem.svg'), 'Receipt displays PawCariño emblem alongside business settings name');
assertTrue(!str_contains($receiptViewSrc, 'VETGRPET'), 'Receipt view contains no legacy VETGRPET branding');

// =========================================================================
// 8. Strictly DB-Free Assertion
// =========================================================================
$dbRef = new ReflectionClass(Database::class);
$pdoProp = $dbRef->getProperty('pdo');
$pdoProp->setAccessible(true);
assertSame(null, $pdoProp->getValue(), 'Database::$pdo remains strictly null (zero live DB connections)');

echo "\nGrooming Proposal Acceptance, Billing UI & Branding Tests: {$passed} passed, {$failed} failed.\n";
if ($failed > 0) {
    exit(1);
}
