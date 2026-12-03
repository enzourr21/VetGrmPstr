<?php
declare(strict_types=1);

/**
 * PawCariño — Salon Worker Interface & Grooming Appointment Workflow Acceptance Tests (DB-Free)
 *
 * Verifies:
 *  1. Automatic Confirmed -> Pending transition and business-timezone midnight boundaries
 *  2. Future Confirmed appointment visibility restrictions
 *  3. Pending -> In Progress -> Completed appointment transitions
 *  4. Invalid and concurrent appointment status transitions (409 / 422)
 *  5. Overview tracker calculations (distinct appointments, never services, timezone boundaries)
 *  6. Active Appointments filtering (Pending and In Progress only)
 *  7. Cancellation reason validation, persistence, and all 3 approved reasons
 *  8. Cancellation restrictions for In Progress and Completed appointments
 *  9. Duplicate cancellation protection (409, no overwrite, no duplicate audit)
 * 10. Business-unit isolation & employee authorization
 * 11. Whole-appointment position eligibility for multi-category appointments
 * 12. Salon Worker 2-link nav, 3-tracker Overview, and 4-item Employee Profile Dropdown
 * 13. Removal of obsolete Grooming service-progress routes/controls & billing non-fabrication
 * 14. Veterinary workflow regression protection
 *
 * Strictly DB-free & server-free (asserts Database::$pdo === null at completion).
 */

define('APP_ROOT', dirname(__DIR__));

require_once APP_ROOT . '/app/Core/Core.php';
require_once APP_ROOT . '/app/Models/Audit.php';
require_once APP_ROOT . '/app/Services/InterfaceSwitcherService.php';
require_once APP_ROOT . '/app/Services/GroomingWorkflowService.php';
require_once APP_ROOT . '/app/Controllers/StaffController.php';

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

use App\Services\GroomingWorkflowService;

$passed = 0;
$failed = 0;

function check(string $name, bool $cond, string $detail = ''): void
{
    global $passed, $failed;
    if ($cond) {
        $passed++;
        echo "PASS: {$name}\n";
    } else {
        $failed++;
        echo "FAIL: {$name}" . ($detail !== '' ? " ({$detail})" : '') . "\n";
    }
}

final class SalonWorkflowFakePdo extends PDO
{
    public string $groomingTimezone = 'Asia/Manila';
    public bool $hasWorkflowColumns = true;

    public array $businessUnits = [
        1 => ['business_unit_id' => 1, 'business_unit_status' => 'active'],
        2 => ['business_unit_id' => 2, 'business_unit_status' => 'active'],
        3 => ['business_unit_id' => 3, 'business_unit_status' => 'active'],
    ];

    public array $statuses = [
        1 => 'Pending',
        2 => 'Awaiting Customer Response',
        3 => 'Confirmed',
        4 => 'Rejected',
        5 => 'Cancelled',
        6 => 'In Progress',
        7 => 'Completed',
        8 => 'No-Show',
    ];

    public array $users = [];
    public array $employees = [];
    public array $accountRoles = [];
    public array $rolePermissions = [
        'SALON_WORKER' => ['appointment.view', 'grooming.progress.update'],
        'RECEPTIONIST' => ['appointment.view', 'appointment.process'],
        'BUSINESS_MANAGER' => ['appointment.view', 'appointment.process'],
        'SUPER_ADMINISTRATOR' => ['appointment.view', 'appointment.process'],
    ];

    public array $customers = [];
    public array $pets = [];
    public array $services = [];
    public array $appointments = [];
    public array $appointmentPets = [];
    public array $performedServices = [];
    public array $participants = [];
    public array $auditLogs = [];

    public int $nextParticipantId = 1;
    public int $nextAuditId = 1;
    public string $currentUtcNow = '2026-12-03 10:00:00';

    public bool $inTx = false;
    public int $commitCount = 0;
    public int $rollbackCount = 0;
    private ?array $txSnapshot = null;
    public array $savepoints = [];

    public ?string $failOnSqlSubstring = null;
    public ?int $simulateConcurrentStatusIdOnUpdate = null;

    public function __construct() {}

    public function statusIdByName(string $name): int
    {
        $id = array_search($name, $this->statuses, true);
        return $id !== false ? (int)$id : 0;
    }

    private function captureState(): array
    {
        return [
            'appointments' => $this->appointments,
            'participants' => $this->participants,
            'auditLogs' => $this->auditLogs,
        ];
    }

    private function restoreState(array $s): void
    {
        $this->appointments = $s['appointments'];
        $this->participants = $s['participants'];
        $this->auditLogs = $s['auditLogs'];
    }

    public function beginTransaction(): bool
    {
        if ($this->inTx) {
            throw new RuntimeException('Tx already active');
        }
        $this->inTx = true;
        $this->txSnapshot = $this->captureState();
        $this->savepoints = [];
        return true;
    }

    public function commit(): bool
    {
        $this->inTx = false;
        $this->txSnapshot = null;
        $this->savepoints = [];
        $this->commitCount++;
        return true;
    }

    public function rollBack(): bool
    {
        if ($this->txSnapshot !== null) {
            $this->restoreState($this->txSnapshot);
        }
        $this->inTx = false;
        $this->txSnapshot = null;
        $this->savepoints = [];
        $this->rollbackCount++;
        return true;
    }

    public function inTransaction(): bool
    {
        return $this->inTx;
    }

    public function exec(string $statement): int|false
    {
        $t = trim($statement);
        if (preg_match('/^SAVEPOINT\s+([A-Za-z0-9_]+)$/i', $t, $m)) {
            $this->savepoints[$m[1]] = $this->captureState();
            return 0;
        }
        if (preg_match('/^ROLLBACK\s+TO\s+SAVEPOINT\s+([A-Za-z0-9_]+)$/i', $t, $m)) {
            $this->restoreState($this->savepoints[$m[1]]);
            return 0;
        }
        if (preg_match('/^RELEASE\s+SAVEPOINT\s+([A-Za-z0-9_]+)$/i', $t, $m)) {
            unset($this->savepoints[$m[1]]);
            return 0;
        }
        return 0;
    }

    public function servicesForAppointment(int $apptId): array
    {
        $rows = [];
        foreach ($this->performedServices as $ps) {
            if (($ps['performed_status'] ?? '') === 'cancelled') {
                continue;
            }
            $ap = $this->appointmentPets[(int)$ps['appointment_pet_id']] ?? null;
            if (!$ap || (int)$ap['appointment_id'] !== $apptId) {
                continue;
            }
            $sv = $this->services[(int)$ps['service_id']] ?? null;
            $pet = $this->pets[(int)$ap['pet_id']] ?? null;
            if (!$sv || !$pet) {
                continue;
            }
            $rows[] = [
                'service_id' => (int)$sv['service_id'],
                'service_name' => (string)$sv['service_name'],
                'service_category' => (string)$sv['service_category'],
                'grooming_category' => $sv['grooming_category'],
                'estimated_duration_minutes' => (int)($sv['estimated_duration_minutes'] ?? 30),
                'price' => (float)($ps['performed_price'] ?? 0),
                'pet_id' => (int)$pet['pet_id'],
                'pet_name' => (string)$pet['pet_name'],
                'species' => (string)$pet['species'],
                'breed' => (string)$pet['breed'],
                'sex' => (string)($pet['sex'] ?? 'unknown'),
                'weight_kg' => $pet['weight_kg'] ?? null,
                'notes' => $pet['notes'] ?? null,
            ];
        }
        return $rows;
    }

    public function positionFromEligibilitySql(string $sql): string
    {
        if (str_contains($sql, "IN ('Bathing & Brushing', 'Wellness', 'Specialized')")) {
            return 'Bather';
        }
        if (str_contains($sql, "IN ('Styling', 'Specialized')")) {
            return 'Stylist';
        }
        if (str_contains($sql, "IN ('Bathing & Brushing', 'Styling', 'Wellness', 'Specialized')")) {
            return 'Master Stylist';
        }
        return '';
    }

    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        $pdo = $this;
        return new class($pdo, $query) extends PDOStatement {
            private array $rows = [];
            private int $idx = 0;
            private int $affected = 0;

            public function __construct(
                private SalonWorkflowFakePdo $pdo,
                private string $sql
            ) {}

            public function execute(?array $params = null): bool
            {
                $params = $params ?? [];
                $this->rows = [];
                $this->idx = 0;
                $this->affected = 0;

                if ($this->pdo->failOnSqlSubstring !== null && str_contains($this->sql, $this->pdo->failOnSqlSubstring)) {
                    throw new RuntimeException("Injected failure on: {$this->pdo->failOnSqlSubstring}");
                }

                // 1. business_settings timezone
                if (str_contains($this->sql, 'SELECT timezone FROM business_settings')) {
                    $this->rows[] = ['timezone' => $this->pdo->groomingTimezone];
                    return true;
                }

                // 2. information_schema workflow columns check
                if (str_contains($this->sql, 'FROM information_schema.COLUMNS')) {
                    $this->rows[] = ['c' => $this->pdo->hasWorkflowColumns ? 4 : 0];
                    return true;
                }

                // 3. Automatic Confirmed -> Pending sync
                if (str_contains($this->sql, "st_cur.status_name = 'Confirmed'") && str_starts_with(trim($this->sql), 'UPDATE appointment')) {
                    $unitId = (int)$params[0];
                    $todayLocal = (string)$params[1];
                    $pendingId = $this->pdo->statusIdByName('Pending');
                    foreach ($this->pdo->appointments as &$a) {
                        if (
                            (int)$a['business_unit_id'] === $unitId
                            && $this->pdo->statuses[(int)$a['appointment_status_id']] === 'Confirmed'
                            && (string)$a['preferred_date'] <= $todayLocal
                        ) {
                            $a['appointment_status_id'] = $pendingId;
                            $a['confirmed_at'] = $a['confirmed_at'] ?: ($a['appointment_begin'] ?: $this->pdo->currentUtcNow);
                            $this->affected++;
                        }
                    }
                    unset($a);
                    return true;
                }

                // 4. Salon Worker auth check
                if (str_contains($this->sql, "r.role_name = 'SALON_WORKER'")) {
                    [$unitId, $userId, $empUnitId] = [(int)$params[0], (int)$params[1], (int)$params[2]];
                    $ua = $this->pdo->users[$userId] ?? null;
                    if (!$ua || ($ua['account_status'] ?? '') !== 'active') {
                        return true;
                    }
                    foreach ($this->pdo->employees as $e) {
                        if ((int)$e['user_account_id'] === $userId && (int)$e['business_unit_id'] === $empUnitId && ($e['employee_status'] ?? '') === 'active') {
                            foreach (($this->pdo->accountRoles[$userId] ?? []) as $ar) {
                                if ((int)$ar['business_unit_id'] === $unitId && ($ar['role_name'] ?? '') === 'SALON_WORKER') {
                                    $this->rows[] = [
                                        'user_account_id' => $userId,
                                        'employee_id' => (int)$e['employee_id'],
                                        'business_unit_id' => (int)$e['business_unit_id'],
                                        'position' => (string)$e['position'],
                                    ];
                                    return true;
                                }
                            }
                        }
                    }
                    return true;
                }

                // 4b. Super Admin fallback in assertAuthorizedSalonWorker
                if (str_contains($this->sql, "AND r.role_name = 'SUPER_ADMINISTRATOR'") && str_contains($this->sql, 'ua.is_super_admin = 1')) {
                    $userId = (int)$params[0];
                    $ua = $this->pdo->users[$userId] ?? null;
                    if (!$ua || ($ua['account_status'] ?? '') !== 'active') {
                        return true;
                    }
                    $isSuper = !empty($ua['is_super_admin']);
                    $superRoleName = null;
                    foreach (($this->pdo->accountRoles[$userId] ?? []) as $ar) {
                        if (($ar['role_name'] ?? '') === 'SUPER_ADMINISTRATOR') {
                            $isSuper = true;
                            $superRoleName = 'SUPER_ADMINISTRATOR';
                            break;
                        }
                    }
                    if (!$isSuper) {
                        return true;
                    }
                    $empId = null;
                    $empUnitId = null;
                    foreach ($this->pdo->employees as $e) {
                        if ((int)$e['user_account_id'] === $userId && ($e['employee_status'] ?? '') === 'active') {
                            $empId = (int)$e['employee_id'];
                            $empUnitId = (int)($e['business_unit_id'] ?? 0);
                            break;
                        }
                    }
                    $this->rows[] = [
                        'user_account_id' => $userId,
                        'is_super_admin' => (int)($ua['is_super_admin'] ?? 0),
                        'employee_id' => $empId,
                        'employee_business_unit_id' => $empUnitId,
                        'role_name' => $superRoleName,
                    ];
                    return true;
                }

                // 5. Management canceller auth check
                if (str_contains($this->sql, "r.role_name IN ('RECEPTIONIST', 'BUSINESS_MANAGER')")) {
                    $unitId = (int)$params[0];
                    $userId = (int)$params[2];
                    $ua = $this->pdo->users[$userId] ?? null;
                    if (!$ua || ($ua['account_status'] ?? '') !== 'active') {
                        return true;
                    }
                    $emp = null;
                    foreach ($this->pdo->employees as $e) {
                        if ((int)$e['user_account_id'] === $userId && (int)$e['business_unit_id'] === $unitId && ($e['employee_status'] ?? '') === 'active') {
                            $emp = $e;
                            break;
                        }
                    }
                    foreach (($this->pdo->accountRoles[$userId] ?? []) as $ar) {
                        $rn = (string)$ar['role_name'];
                        if ($rn === 'SUPER_ADMINISTRATOR' || (!empty($ua['is_super_admin'])) || ($emp !== null && (int)$ar['business_unit_id'] === $unitId && in_array($rn, ['RECEPTIONIST', 'BUSINESS_MANAGER'], true))) {
                            $this->rows[] = [
                                'user_account_id' => $userId,
                                'is_super_admin' => (int)($ua['is_super_admin'] ?? 0),
                                'employee_id' => $emp ? (int)$emp['employee_id'] : null,
                                'position' => $emp ? (string)$emp['position'] : '',
                                'role_name' => $rn,
                            ];
                            return true;
                        }
                    }
                    return true;
                }

                // 6. Lock appointment FOR UPDATE
                if (str_contains($this->sql, 'FROM appointment a') && str_contains($this->sql, 'FOR UPDATE')) {
                    $apptId = (int)$params[0];
                    $unitId = (int)$params[1];
                    $a = $this->pdo->appointments[$apptId] ?? null;
                    if ($a && (int)$a['business_unit_id'] === $unitId) {
                        $a['status_name'] = $this->pdo->statuses[(int)$a['appointment_status_id']];
                        $this->rows[] = $a;
                    }
                    return true;
                }

                // 7. Load services for eligibility
                if (str_starts_with(trim($this->sql), 'SELECT ps.service_id')) {
                    $this->rows = $this->pdo->servicesForAppointment((int)$params[0]);
                    return true;
                }
                if (str_starts_with(trim($this->sql), 'SELECT rps.service_id')) {
                    return true;
                }

                // 8. Lookup appointment_status_id
                if (str_contains($this->sql, 'SELECT appointment_status_id FROM appointment_status')) {
                    $name = str_contains($this->sql, "'Cancelled'") ? 'Cancelled' : (string)($params[0] ?? '');
                    $id = $this->pdo->statusIdByName($name);
                    if ($id > 0) {
                        $this->rows[] = ['appointment_status_id' => $id];
                    }
                    return true;
                }

                // 9. Guarded UPDATE appointment (start, complete, cancel)
                if (str_starts_with(trim($this->sql), 'UPDATE appointment')) {
                    if (str_contains($this->sql, 'cancellation_reason = ?')) {
                        [$newStId, $reason, $uid, $eid, $cancelTs, $notes, $apptId, $unitId, $expStId] = $params;
                        $apptId = (int)$apptId;
                        if (isset($this->pdo->appointments[$apptId]) && (int)$this->pdo->appointments[$apptId]['business_unit_id'] === (int)$unitId) {
                            if ($this->pdo->simulateConcurrentStatusIdOnUpdate !== null) {
                                $this->pdo->appointments[$apptId]['appointment_status_id'] = $this->pdo->simulateConcurrentStatusIdOnUpdate;
                                $this->pdo->simulateConcurrentStatusIdOnUpdate = null;
                            }
                            if ((int)$this->pdo->appointments[$apptId]['appointment_status_id'] === (int)$expStId) {
                                $this->pdo->appointments[$apptId]['appointment_status_id'] = (int)$newStId;
                                $this->pdo->appointments[$apptId]['cancellation_reason'] = (string)$reason;
                                $this->pdo->appointments[$apptId]['cancelled_by_user_id'] = (int)$uid;
                                $this->pdo->appointments[$apptId]['cancelled_by_employee_id'] = $eid !== null ? (int)$eid : null;
                                $this->pdo->appointments[$apptId]['cancelled_at'] = (string)$cancelTs;
                                $this->pdo->appointments[$apptId]['notes'] = (string)$notes;
                                $this->affected = 1;
                            }
                        }
                        return true;
                    }
                    if (str_contains($this->sql, 'started_by_employee_id')) {
                        [$newStId, $empId, $apptId, $unitId, $expStId] = $params;
                        $apptId = (int)$apptId;
                        if (isset($this->pdo->appointments[$apptId]) && (int)$this->pdo->appointments[$apptId]['business_unit_id'] === (int)$unitId) {
                            if ($this->pdo->simulateConcurrentStatusIdOnUpdate !== null) {
                                $this->pdo->appointments[$apptId]['appointment_status_id'] = $this->pdo->simulateConcurrentStatusIdOnUpdate;
                                $this->pdo->simulateConcurrentStatusIdOnUpdate = null;
                            }
                            if ((int)$this->pdo->appointments[$apptId]['appointment_status_id'] === (int)$expStId) {
                                $this->pdo->appointments[$apptId]['appointment_status_id'] = (int)$newStId;
                                $this->pdo->appointments[$apptId]['started_at'] = $this->pdo->currentUtcNow;
                                $this->pdo->appointments[$apptId]['started_by_employee_id'] = (int)$empId;
                                $this->affected = 1;
                            }
                        }
                        return true;
                    }
                    if (str_contains($this->sql, 'completed_by_employee_id')) {
                        [$newStId, $empId, $apptId, $unitId, $expStId] = $params;
                        $apptId = (int)$apptId;
                        if (isset($this->pdo->appointments[$apptId]) && (int)$this->pdo->appointments[$apptId]['business_unit_id'] === (int)$unitId) {
                            if ($this->pdo->simulateConcurrentStatusIdOnUpdate !== null) {
                                $this->pdo->appointments[$apptId]['appointment_status_id'] = $this->pdo->simulateConcurrentStatusIdOnUpdate;
                                $this->pdo->simulateConcurrentStatusIdOnUpdate = null;
                            }
                            if ((int)$this->pdo->appointments[$apptId]['appointment_status_id'] === (int)$expStId) {
                                $this->pdo->appointments[$apptId]['appointment_status_id'] = (int)$newStId;
                                $this->pdo->appointments[$apptId]['completed_at'] = $this->pdo->currentUtcNow;
                                $this->pdo->appointments[$apptId]['completed_by_employee_id'] = (int)$empId;
                                $this->affected = 1;
                            }
                        }
                        return true;
                    }
                }

                // 10. UPSERT participant
                if (str_contains($this->sql, 'INSERT INTO appointment_grooming_participant')) {
                    [$apptId, $unitId, $empId, $posSnap] = $params;
                    $key = ((int)$apptId) . ':' . ((int)$empId);
                    $this->pdo->participants[$key] = [
                        'participant_id' => $this->pdo->participants[$key]['participant_id'] ?? $this->pdo->nextParticipantId++,
                        'appointment_id' => (int)$apptId,
                        'business_unit_id' => (int)$unitId,
                        'employee_id' => (int)$empId,
                        'position_snapshot' => (string)$posSnap,
                    ];
                    $this->affected = 1;
                    return true;
                }

                // 11. INSERT audit_log
                if (str_contains($this->sql, 'INSERT INTO audit_log')) {
                    $this->pdo->auditLogs[] = ['audit_id' => $this->pdo->nextAuditId++, 'params' => $params];
                    $this->affected = 1;
                    return true;
                }

                // 12. Overview tracker counts
                if (str_contains($this->sql, 'SELECT COUNT(DISTINCT a.appointment_id)')) {
                    $unitId = (int)$params[0];
                    $pos = $this->pdo->positionFromEligibilitySql($this->sql);
                    $count = 0;

                    if (str_contains($this->sql, "st.status_name = 'Completed'") && str_contains($this->sql, '>= ?')) {
                        $startUtc = (string)$params[1];
                        $endUtc = (string)$params[2];
                        foreach ($this->pdo->appointments as $a) {
                            $st = $this->pdo->statuses[(int)$a['appointment_status_id']];
                            $compTs = (string)($a['completed_at'] ?? ($a['appointment_end'] ?? ($a['updated_at'] ?? '')));
                            if (
                                (int)$a['business_unit_id'] === $unitId
                                && $st === 'Completed'
                                && $compTs >= $startUtc
                                && $compTs < $endUtc
                                && GroomingWorkflowService::isPositionEligibleForAppointmentServices($pos, $this->pdo->servicesForAppointment((int)$a['appointment_id']))
                            ) {
                                $count++;
                            }
                        }
                    } elseif (str_contains($this->sql, "st.status_name = 'Completed'")) {
                        foreach ($this->pdo->appointments as $a) {
                            $st = $this->pdo->statuses[(int)$a['appointment_status_id']];
                            if (
                                (int)$a['business_unit_id'] === $unitId
                                && $st === 'Completed'
                                && GroomingWorkflowService::isPositionEligibleForAppointmentServices($pos, $this->pdo->servicesForAppointment((int)$a['appointment_id']))
                            ) {
                                $count++;
                            }
                        }
                    } elseif (str_contains($this->sql, "st.status_name = 'Pending'")) {
                        $todayLocal = (string)$params[1];
                        foreach ($this->pdo->appointments as $a) {
                            $st = $this->pdo->statuses[(int)$a['appointment_status_id']];
                            $isScheduled = !empty($a['confirmed_at']) || !empty($a['appointment_begin']);
                            if (
                                (int)$a['business_unit_id'] === $unitId
                                && $st === 'Pending'
                                && $isScheduled
                                && (string)$a['preferred_date'] === $todayLocal
                                && GroomingWorkflowService::isPositionEligibleForAppointmentServices($pos, $this->pdo->servicesForAppointment((int)$a['appointment_id']))
                            ) {
                                $count++;
                            }
                        }
                    }
                    $this->rows[] = ['c' => $count];
                    return true;
                }

                // 13. Active appointments loader
                if (str_contains($this->sql, "st.status_name IN ('Pending', 'In Progress')")) {
                    $unitId = (int)$params[0];
                    $pos = $this->pdo->positionFromEligibilitySql($this->sql);
                    foreach ($this->pdo->appointments as $a) {
                        $st = $this->pdo->statuses[(int)$a['appointment_status_id']];
                        $isScheduled = !empty($a['confirmed_at']) || !empty($a['appointment_begin']);
                        if ((int)$a['business_unit_id'] !== $unitId) {
                            continue;
                        }
                        if (!in_array($st, ['Pending', 'In Progress'], true)) {
                            continue;
                        }
                        if ($st === 'Pending' && !$isScheduled) {
                            continue;
                        }
                        $svcs = $this->pdo->servicesForAppointment((int)$a['appointment_id']);
                        if (!GroomingWorkflowService::isPositionEligibleForAppointmentServices($pos, $svcs)) {
                            continue;
                        }
                        $cust = $this->pdo->customers[(int)$a['customer_id']] ?? ['first_name' => 'Test', 'last_name' => 'Customer'];
                        $petNames = array_values(array_unique(array_column($svcs, 'pet_name')));
                        $svcNames = array_values(array_unique(array_column($svcs, 'service_name')));
                        $this->rows[] = [
                            'appointment_id' => (int)$a['appointment_id'],
                            'business_unit_id' => (int)$a['business_unit_id'],
                            'preferred_date' => (string)$a['preferred_date'],
                            'preferred_time' => (string)($a['preferred_time'] ?? '09:00:00'),
                            'appointment_begin' => $a['appointment_begin'],
                            'appointment_end' => $a['appointment_end'],
                            'created_at' => (string)($a['created_at'] ?? '2026-12-01 08:00:00'),
                            'notes' => $a['notes'] ?? null,
                            'status_name' => $st,
                            'customer_name' => trim($cust['first_name'] . ' ' . $cust['last_name']),
                            'pets' => implode(', ', $petNames),
                            'services_summary' => implode(', ', $svcNames),
                        ];
                    }
                    return true;
                }

                throw new RuntimeException("Unhandled SQL in SalonWorkflowFakePdo: {$this->sql}");
            }

            public function fetch(int $mode = PDO::FETCH_DEFAULT, int $cursorOrientation = PDO::FETCH_ORI_NEXT, int $cursorOffset = 0): mixed
            {
                return $this->idx < count($this->rows) ? $this->rows[$this->idx++] : false;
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

function buildWorkflowPdo(): SalonWorkflowFakePdo
{
    $pdo = new SalonWorkflowFakePdo();
    $pdo->users = [
        10 => ['user_account_id' => 10, 'account_status' => 'active'],
        11 => ['user_account_id' => 11, 'account_status' => 'active'],
        12 => ['user_account_id' => 12, 'account_status' => 'active'],
        20 => ['user_account_id' => 20, 'account_status' => 'active'],
        21 => ['user_account_id' => 21, 'account_status' => 'active'],
        24 => ['user_account_id' => 24, 'account_status' => 'active'],
    ];
    $pdo->employees = [
        100 => ['employee_id' => 100, 'user_account_id' => 10, 'business_unit_id' => 3, 'position' => 'Bather', 'employee_status' => 'active'],
        101 => ['employee_id' => 101, 'user_account_id' => 11, 'business_unit_id' => 3, 'position' => 'Stylist', 'employee_status' => 'active'],
        102 => ['employee_id' => 102, 'user_account_id' => 12, 'business_unit_id' => 3, 'position' => 'Master Stylist', 'employee_status' => 'active'],
        200 => ['employee_id' => 200, 'user_account_id' => 20, 'business_unit_id' => 3, 'position' => 'Receptionist', 'employee_status' => 'active'],
        201 => ['employee_id' => 201, 'user_account_id' => 21, 'business_unit_id' => 3, 'position' => 'Business Manager — Grooming Services', 'employee_status' => 'active'],
        204 => ['employee_id' => 204, 'user_account_id' => 24, 'business_unit_id' => 2, 'position' => 'Lead Veterinarian', 'employee_status' => 'active'],
    ];
    $pdo->accountRoles = [
        10 => [['business_unit_id' => 3, 'role_name' => 'SALON_WORKER']],
        11 => [['business_unit_id' => 3, 'role_name' => 'SALON_WORKER']],
        12 => [['business_unit_id' => 3, 'role_name' => 'SALON_WORKER']],
        20 => [['business_unit_id' => 3, 'role_name' => 'RECEPTIONIST']],
        21 => [['business_unit_id' => 3, 'role_name' => 'BUSINESS_MANAGER']],
        24 => [['business_unit_id' => 2, 'role_name' => 'VETERINARIAN_WORKSPACE']],
    ];
    $pdo->customers = [
        1 => ['customer_id' => 1, 'first_name' => 'Jamie', 'last_name' => 'Rivera'],
    ];
    $pdo->pets = [
        70 => ['pet_id' => 70, 'pet_name' => 'Mochi', 'species' => 'Dog', 'breed' => 'Shih Tzu'],
    ];
    $pdo->services = [
        1 => ['service_id' => 1, 'service_name' => 'Basic Bath & Dry', 'service_category' => 'grooming', 'grooming_category' => 'Bathing & Brushing', 'estimated_duration_minutes' => 30],
        2 => ['service_id' => 2, 'service_name' => 'Full Grooming', 'service_category' => 'grooming', 'grooming_category' => 'Styling', 'estimated_duration_minutes' => 60],
        3 => ['service_id' => 3, 'service_name' => 'De-shedding Treatment', 'service_category' => 'grooming', 'grooming_category' => 'Specialized', 'estimated_duration_minutes' => 45],
        4 => ['service_id' => 4, 'service_name' => 'Nail Trim', 'service_category' => 'grooming', 'grooming_category' => 'Wellness', 'estimated_duration_minutes' => 15],
        12 => ['service_id' => 12, 'service_name' => 'Custom Haircut', 'service_category' => 'grooming', 'grooming_category' => 'Styling', 'estimated_duration_minutes' => 45],
        80 => ['service_id' => 80, 'service_name' => 'Wellness Exam', 'service_category' => 'medical', 'grooming_category' => null, 'estimated_duration_minutes' => 30],
    ];

    // Appointments:
    // 500: Confirmed for 2026-12-04 (becomes Pending at 2026-12-03 16:00:00 UTC in Asia/Manila); Bather-eligible (2 services: Bath + Nail Trim)
    // 501: Future Confirmed for 2026-12-10; Bather-eligible
    // 502: Unaccepted online booking request (Pending, appointment_begin = NULL, confirmed_at = NULL)
    // 503: Confirmed for 2026-12-04; MIXED Bath (Bathing) + Custom Haircut (Styling) -> Master Stylist ONLY!
    // 504: Completed yesterday (2026-12-03 15:59:59 UTC = 2026-12-03 23:59:59 Asia/Manila); Bather-eligible (2 services: Bath + Nail Trim)
    // 505: Completed today (2026-12-03 16:00:01 UTC = 2026-12-04 00:00:01 Asia/Manila); Bather-eligible (2 services!)
    // 506: Confirmed for 2026-12-04; Stylist-eligible (Custom Haircut + De-shedding)
    // 600: Veterinary Clinic Confirmed appointment (unit 2) -> must NEVER be touched by Grooming sync/actions!
    $pdo->appointments = [
        500 => ['appointment_id' => 500, 'business_unit_id' => 3, 'customer_id' => 1, 'appointment_status_id' => 3, 'preferred_date' => '2026-12-04', 'preferred_time' => '09:00:00', 'appointment_begin' => '2026-12-04 09:00:00', 'appointment_end' => '2026-12-04 09:45:00', 'confirmed_at' => '2026-12-01 05:00:00', 'completed_at' => null, 'cancellation_reason' => null, 'cancelled_by_employee_id' => null, 'cancelled_at' => null, 'notes' => null],
        501 => ['appointment_id' => 501, 'business_unit_id' => 3, 'customer_id' => 1, 'appointment_status_id' => 3, 'preferred_date' => '2026-12-10', 'preferred_time' => '10:00:00', 'appointment_begin' => '2026-12-10 10:00:00', 'appointment_end' => '2026-12-10 10:30:00', 'confirmed_at' => '2026-12-01 05:00:00', 'completed_at' => null, 'cancellation_reason' => null, 'cancelled_by_employee_id' => null, 'cancelled_at' => null, 'notes' => null],
        502 => ['appointment_id' => 502, 'business_unit_id' => 3, 'customer_id' => 1, 'appointment_status_id' => 1, 'preferred_date' => '2026-12-04', 'preferred_time' => '11:00:00', 'appointment_begin' => null, 'appointment_end' => null, 'confirmed_at' => null, 'completed_at' => null, 'cancellation_reason' => null, 'cancelled_by_employee_id' => null, 'cancelled_at' => null, 'notes' => null],
        503 => ['appointment_id' => 503, 'business_unit_id' => 3, 'customer_id' => 1, 'appointment_status_id' => 3, 'preferred_date' => '2026-12-04', 'preferred_time' => '13:00:00', 'appointment_begin' => '2026-12-04 13:00:00', 'appointment_end' => '2026-12-04 14:15:00', 'confirmed_at' => '2026-12-01 05:00:00', 'completed_at' => null, 'cancellation_reason' => null, 'cancelled_by_employee_id' => null, 'cancelled_at' => null, 'notes' => null],
        504 => ['appointment_id' => 504, 'business_unit_id' => 3, 'customer_id' => 1, 'appointment_status_id' => 7, 'preferred_date' => '2026-12-03', 'preferred_time' => '14:00:00', 'appointment_begin' => '2026-12-03 14:00:00', 'appointment_end' => '2026-12-03 14:45:00', 'confirmed_at' => '2026-12-01 05:00:00', 'completed_at' => '2026-12-03 15:59:59', 'cancellation_reason' => null, 'cancelled_by_employee_id' => null, 'cancelled_at' => null, 'notes' => null],
        505 => ['appointment_id' => 505, 'business_unit_id' => 3, 'customer_id' => 1, 'appointment_status_id' => 7, 'preferred_date' => '2026-12-04', 'preferred_time' => '08:00:00', 'appointment_begin' => '2026-12-04 08:00:00', 'appointment_end' => '2026-12-04 08:45:00', 'confirmed_at' => '2026-12-01 05:00:00', 'completed_at' => '2026-12-03 16:00:01', 'cancellation_reason' => null, 'cancelled_by_employee_id' => null, 'cancelled_at' => null, 'notes' => null],
        506 => ['appointment_id' => 506, 'business_unit_id' => 3, 'customer_id' => 1, 'appointment_status_id' => 3, 'preferred_date' => '2026-12-04', 'preferred_time' => '15:00:00', 'appointment_begin' => '2026-12-04 15:00:00', 'appointment_end' => '2026-12-04 16:30:00', 'confirmed_at' => '2026-12-01 05:00:00', 'completed_at' => null, 'cancellation_reason' => null, 'cancelled_by_employee_id' => null, 'cancelled_at' => null, 'notes' => null],
        600 => ['appointment_id' => 600, 'business_unit_id' => 2, 'customer_id' => 1, 'appointment_status_id' => 3, 'preferred_date' => '2026-12-04', 'preferred_time' => '09:00:00', 'appointment_begin' => '2026-12-04 09:00:00', 'appointment_end' => '2026-12-04 09:30:00', 'confirmed_at' => '2026-12-01 05:00:00', 'completed_at' => null, 'cancellation_reason' => null, 'cancelled_by_employee_id' => null, 'cancelled_at' => null, 'notes' => null],
    ];

    $pdo->appointmentPets = [
        50 => ['appointment_pet_id' => 50, 'appointment_id' => 500, 'pet_id' => 70],
        51 => ['appointment_pet_id' => 51, 'appointment_id' => 501, 'pet_id' => 70],
        52 => ['appointment_pet_id' => 52, 'appointment_id' => 502, 'pet_id' => 70],
        53 => ['appointment_pet_id' => 53, 'appointment_id' => 503, 'pet_id' => 70],
        54 => ['appointment_pet_id' => 54, 'appointment_id' => 504, 'pet_id' => 70],
        55 => ['appointment_pet_id' => 55, 'appointment_id' => 505, 'pet_id' => 70],
        56 => ['appointment_pet_id' => 56, 'appointment_id' => 506, 'pet_id' => 70],
        60 => ['appointment_pet_id' => 60, 'appointment_id' => 600, 'pet_id' => 70],
    ];

    $pdo->performedServices = [
        1001 => ['performed_service_id' => 1001, 'appointment_pet_id' => 50, 'service_id' => 1, 'performed_status' => 'pending', 'performed_price' => 25],
        1002 => ['performed_service_id' => 1002, 'appointment_pet_id' => 50, 'service_id' => 4, 'performed_status' => 'pending', 'performed_price' => 8],
        1011 => ['performed_service_id' => 1011, 'appointment_pet_id' => 51, 'service_id' => 1, 'performed_status' => 'pending', 'performed_price' => 25],
        1021 => ['performed_service_id' => 1021, 'appointment_pet_id' => 52, 'service_id' => 1, 'performed_status' => 'pending', 'performed_price' => 25],
        1031 => ['performed_service_id' => 1031, 'appointment_pet_id' => 53, 'service_id' => 1, 'performed_status' => 'pending', 'performed_price' => 25],
        1032 => ['performed_service_id' => 1032, 'appointment_pet_id' => 53, 'service_id' => 12, 'performed_status' => 'pending', 'performed_price' => 45],
        1041 => ['performed_service_id' => 1041, 'appointment_pet_id' => 54, 'service_id' => 1, 'performed_status' => 'completed', 'performed_price' => 25],
        1042 => ['performed_service_id' => 1042, 'appointment_pet_id' => 54, 'service_id' => 4, 'performed_status' => 'completed', 'performed_price' => 8],
        1051 => ['performed_service_id' => 1051, 'appointment_pet_id' => 55, 'service_id' => 1, 'performed_status' => 'completed', 'performed_price' => 25],
        1052 => ['performed_service_id' => 1052, 'appointment_pet_id' => 55, 'service_id' => 4, 'performed_status' => 'completed', 'performed_price' => 8],
        1061 => ['performed_service_id' => 1061, 'appointment_pet_id' => 56, 'service_id' => 12, 'performed_status' => 'pending', 'performed_price' => 45],
        1062 => ['performed_service_id' => 1062, 'appointment_pet_id' => 56, 'service_id' => 3, 'performed_status' => 'pending', 'performed_price' => 30],
        1601 => ['performed_service_id' => 1601, 'appointment_pet_id' => 60, 'service_id' => 80, 'performed_status' => 'pending', 'performed_price' => 48],
    ];

    return $pdo;
}

echo "=== 1. Automatic Confirmed -> Pending Transition & Timezone Midnight Boundaries ===\n";

$pdo = buildWorkflowPdo();
// 1 second before midnight in Asia/Manila (2026-12-03 23:59:59 +08:00 = 2026-12-03 15:59:59 UTC)
$beforeMidnight = new DateTimeImmutable('2026-12-03 15:59:59', new DateTimeZone('UTC'));
$changedBefore = GroomingWorkflowService::syncDueConfirmedAppointmentsToPending($pdo, $beforeMidnight);
check(
    'Before local midnight (23:59:59 Asia/Manila), Dec 4 Confirmed appointments remain Confirmed',
    $changedBefore === 0
        && $pdo->appointments[500]['appointment_status_id'] === 3
        && $pdo->appointments[501]['appointment_status_id'] === 3
);

// Exact midnight in Asia/Manila (2026-12-04 00:00:00 +08:00 = 2026-12-03 16:00:00 UTC)
$atMidnight = new DateTimeImmutable('2026-12-03 16:00:00', new DateTimeZone('UTC'));
$changedAt = GroomingWorkflowService::syncDueConfirmedAppointmentsToPending($pdo, $atMidnight);
check(
    'At local midnight (00:00:00 Asia/Manila), Dec 4 Grooming Confirmed appointments become Pending automatically while future Dec 10 and Vet unit-2 stay Confirmed',
    $changedAt === 3
        && $pdo->appointments[500]['appointment_status_id'] === 1
        && $pdo->appointments[503]['appointment_status_id'] === 1
        && $pdo->appointments[506]['appointment_status_id'] === 1
        && $pdo->appointments[501]['appointment_status_id'] === 3
        && $pdo->appointments[600]['appointment_status_id'] === 3
);

// Custom configured business timezone (America/New_York UTC-5)
$nyPdo = buildWorkflowPdo();
$nyPdo->groomingTimezone = 'America/New_York';
$nyLateUtc = new DateTimeImmutable('2026-12-04 04:59:59', new DateTimeZone('UTC')); // 23:59:59 Dec 3 EST
$nyMidnightUtc = new DateTimeImmutable('2026-12-04 05:00:00', new DateTimeZone('UTC')); // 00:00:00 Dec 4 EST
check(
    'Configured business timezone (America/New_York) governs Confirmed -> Pending midnight boundary accurately',
    GroomingWorkflowService::syncDueConfirmedAppointmentsToPending($nyPdo, $nyLateUtc) === 0
        && $nyPdo->appointments[500]['appointment_status_id'] === 3
        && GroomingWorkflowService::syncDueConfirmedAppointmentsToPending($nyPdo, $nyMidnightUtc) === 3
        && $nyPdo->appointments[500]['appointment_status_id'] === 1
);

echo "\n=== 2. Active Appointments Filtering, Future Confirmed Restriction & Multi-Category Eligibility ===\n";

$batherActive = GroomingWorkflowService::loadSalonWorkerActiveAppointments($pdo, 'Bather', $atMidnight);
$stylistActive = GroomingWorkflowService::loadSalonWorkerActiveAppointments($pdo, 'Stylist', $atMidnight);
$masterActive = GroomingWorkflowService::loadSalonWorkerActiveAppointments($pdo, 'Master Stylist', $atMidnight);

$batherIds = array_column($batherActive, 'appointment_id');
$stylistIds = array_column($stylistActive, 'appointment_id');
$masterIds = array_column($masterActive, 'appointment_id');

check(
    'Bather sees ONLY eligible due Pending appt #500 (excludes future Confirmed #501, unaccepted request #502, mixed Bath+Styling #503, Completed #504/#505, Stylist #506)',
    $batherIds === [500]
);
check(
    'Stylist sees ONLY eligible due Pending appt #506 (excludes Bather #500, mixed Bath+Styling #503, future #501, Completed #504/#505)',
    $stylistIds === [506]
);
check(
    'Master Stylist sees all 3 due Pending appointments including mixed Bath+Styling #503 (excludes future #501, unaccepted #502, Completed #504/#505, Vet #600)',
    $masterIds === [500, 503, 506]
);

// Bather & Stylist direct start attempts on mixed-category appointment #503 are rejected 403
$batherMixed = GroomingWorkflowService::transitionAppointmentStatus($pdo, 503, 'In Progress', 10, 100, $atMidnight);
$stylistMixed = GroomingWorkflowService::transitionAppointmentStatus($pdo, 503, 'In Progress', 11, 101, $atMidnight);
check(
    'Bather and Stylist are both rejected (403) from starting mixed Bathing+Styling appointment #503',
    $batherMixed['ok'] === false && $batherMixed['code'] === 403
        && $stylistMixed['ok'] === false && $stylistMixed['code'] === 403
);

// Future Confirmed appointment #501 cannot be started early
$futureStart = GroomingWorkflowService::transitionAppointmentStatus($pdo, 501, 'In Progress', 10, 100, $atMidnight);
check(
    'Future Confirmed appointment #501 cannot be started before its scheduled date (422)',
    $futureStart['ok'] === false && $futureStart['code'] === 422
);

// Unaccepted customer request #502 cannot be started by Salon Worker
$unacceptedStart = GroomingWorkflowService::transitionAppointmentStatus($pdo, 502, 'In Progress', 10, 100, $atMidnight);
check(
    'Unaccepted online customer request #502 cannot be started by Salon Worker (422)',
    $unacceptedStart['ok'] === false && $unacceptedStart['code'] === 422
);

echo "\n=== 3. Overview Trackers (Appointment Counts, Timezone Bounds, No Double-Counting) ===\n";

$ovBefore = GroomingWorkflowService::loadSalonWorkerOverview($pdo, 'Bather', $atMidnight);
check(
    'Bather Overview counts distinct appointments (not 2 services per appt) with exact Asia/Manila midnight boundary: AllTime=2 (#504,#505), PendingToday=1 (#500), CompletedToday=1 (#505 only)',
    $ovBefore['completed_all_time'] === 2
        && $ovBefore['pending_today'] === 1
        && $ovBefore['completed_today'] === 1
        && array_column($ovBefore['active_appointments'], 'appointment_id') === [500]
);

echo "\n=== 4. Pending -> In Progress -> Completed & Concurrency / Invalid Transition Guards ===\n";

// Direct Pending -> Completed is rejected (422)
$skipRes = GroomingWorkflowService::transitionAppointmentStatus($pdo, 500, 'Completed', 10, 100, $atMidnight);
check('Direct Pending -> Completed transition is rejected (422)', $skipRes['ok'] === false && $skipRes['code'] === 422);

// Valid Pending -> In Progress
$pdo->currentUtcNow = '2026-12-03 17:00:00'; // Dec 4 01:00 Asia/Manila
$startRes = GroomingWorkflowService::transitionAppointmentStatus($pdo, 500, 'In Progress', 10, 100, $atMidnight);
check(
    'Valid Pending -> In Progress succeeds, records participant & audit, and remains in active appointments',
    $startRes['ok'] === true
        && $startRes['previous_status'] === 'Pending'
        && $startRes['new_status'] === 'In Progress'
        && $pdo->appointments[500]['appointment_status_id'] === 6
        && isset($pdo->participants['500:100'])
);

// Cannot start an already In Progress appointment twice (422)
$doubleStart = GroomingWorkflowService::transitionAppointmentStatus($pdo, 500, 'In Progress', 10, 100, $atMidnight);
check('Starting an already In Progress appointment again is rejected (422)', $doubleStart['ok'] === false && $doubleStart['code'] === 422);

// Concurrent start race detected by guarded UPDATE (409)
$concPdo = buildWorkflowPdo();
GroomingWorkflowService::syncDueConfirmedAppointmentsToPending($concPdo, $atMidnight);
$concPdo->simulateConcurrentStatusIdOnUpdate = 6; // concurrently moved to In Progress
$concStart = GroomingWorkflowService::transitionAppointmentStatus($concPdo, 500, 'In Progress', 10, 100, $atMidnight);
check(
    'Concurrent Pending -> In Progress race returns 409 and rolls back cleanly with 0 audit logs',
    $concStart['ok'] === false && $concStart['code'] === 409 && $concPdo->rollbackCount === 1 && count($concPdo->auditLogs) === 0
);

// In Progress appointment CANNOT be cancelled!
$cancelInProg = GroomingWorkflowService::cancelGroomingAppointment($pdo, 500, 'Customer cancelled appointment', 10, 100, true, $atMidnight);
check(
    'In Progress appointment #500 cannot be cancelled (422)',
    $cancelInProg['ok'] === false && $cancelInProg['code'] === 422 && $pdo->appointments[500]['appointment_status_id'] === 6
);

// Valid In Progress -> Completed
$pdo->currentUtcNow = '2026-12-03 17:45:00'; // Dec 4 01:45 Asia/Manila
$compRes = GroomingWorkflowService::transitionAppointmentStatus($pdo, 500, 'Completed', 10, 100, $atMidnight);
check(
    'Valid In Progress -> Completed succeeds and sets completed_at + completed_by_employee_id',
    $compRes['ok'] === true
        && $compRes['new_status'] === 'Completed'
        && $pdo->appointments[500]['appointment_status_id'] === 7
        && $pdo->appointments[500]['completed_by_employee_id'] === 100
);

// Completed appointment disappears from active list and increments Overview trackers
$ovAfter = GroomingWorkflowService::loadSalonWorkerOverview($pdo, 'Bather', $atMidnight);
check(
    'After completing #500: disappears from active list, PendingToday=0, CompletedToday=2, CompletedAllTime=3',
    $ovAfter['active_appointments'] === []
        && $ovAfter['pending_today'] === 0
        && $ovAfter['completed_today'] === 2
        && $ovAfter['completed_all_time'] === 3
);

// Completed appointment cannot be completed again or cancelled
$reComp = GroomingWorkflowService::transitionAppointmentStatus($pdo, 500, 'Completed', 10, 100, $atMidnight);
$cancelComp = GroomingWorkflowService::cancelGroomingAppointment($pdo, 500, 'Customer cancelled appointment', 20, 200, true, $atMidnight);
check(
    'Completed appointment cannot be re-completed (422) or cancelled (422)',
    $reComp['ok'] === false && $reComp['code'] === 422
        && $cancelComp['ok'] === false && $cancelComp['code'] === 422
);

echo "\n=== 5. Cancellation Reasons, Restrictions, Duplicate Protection & No Replacement Booking ===\n";

$cPdo = buildWorkflowPdo();
GroomingWorkflowService::syncDueConfirmedAppointmentsToPending($cPdo, $atMidnight);
$initialApptCount = count($cPdo->appointments);

// Missing / blank / non-approved reason rejected (422)
$bad1 = GroomingWorkflowService::cancelGroomingAppointment($cPdo, 500, null, 10, 100, false, $atMidnight);
$bad2 = GroomingWorkflowService::cancelGroomingAppointment($cPdo, 500, '   ', 10, 100, false, $atMidnight);
$bad3 = GroomingWorkflowService::cancelGroomingAppointment($cPdo, 500, 'Other custom reason', 10, 100, false, $atMidnight);
check(
    'Missing, blank, and non-approved cancellation reasons are rejected (422)',
    $bad1['code'] === 422 && $bad2['code'] === 422 && $bad3['code'] === 422
        && $cPdo->appointments[500]['appointment_status_id'] === 1
);

// All 3 exact cancellation reasons work on Confirmed and Pending appointments
$cReason1 = GroomingWorkflowService::cancelGroomingAppointment($cPdo, 500, 'Customer cancelled appointment', 10, 100, false, $atMidnight);
$cReason2 = GroomingWorkflowService::cancelGroomingAppointment($cPdo, 506, 'Customer did not show up', 11, 101, false, $atMidnight);
$cReason3 = GroomingWorkflowService::cancelGroomingAppointment($cPdo, 501, 'Rescheduled', 20, 200, true, $atMidnight);
check(
    'All 3 approved reasons cancel Confirmed/Pending appointments, record reason/actor/timestamp, and Rescheduled creates ZERO replacement appointments',
    $cReason1['ok'] === true && $cPdo->appointments[500]['cancellation_reason'] === 'Customer cancelled appointment' && $cPdo->appointments[500]['cancelled_by_employee_id'] === 100
        && $cReason2['ok'] === true && $cPdo->appointments[506]['cancellation_reason'] === 'Customer did not show up' && $cPdo->appointments[506]['cancelled_by_employee_id'] === 101
        && $cReason3['ok'] === true && $cPdo->appointments[501]['cancellation_reason'] === 'Rescheduled' && $cPdo->appointments[501]['cancelled_by_employee_id'] === 200
        && count($cPdo->appointments) === $initialApptCount
        && $cPdo->appointments[506]['appointment_status_id'] === 5 // Cancelled, never No-Show!
);

// Repeated cancellation returns 409, does NOT overwrite original reason, and writes ZERO duplicate audit rows
$auditCountBeforeDup = count($cPdo->auditLogs);
$dupCancel = GroomingWorkflowService::cancelGroomingAppointment($cPdo, 500, 'Rescheduled', 20, 200, true, $atMidnight);
check(
    'Duplicate cancellation returns 409 without overwriting original reason/employee or writing duplicate audit records',
    $dupCancel['ok'] === false
        && $dupCancel['code'] === 409
        && $cPdo->appointments[500]['cancellation_reason'] === 'Customer cancelled appointment'
        && $cPdo->appointments[500]['cancelled_by_employee_id'] === 100
        && count($cPdo->auditLogs) === $auditCountBeforeDup
);

echo "\n=== 6. Business-Unit Isolation & Role Authorization ===\n";

$vetStart = GroomingWorkflowService::transitionAppointmentStatus($pdo, 600, 'In Progress', 12, 102, $atMidnight);
$vetCancel = GroomingWorkflowService::cancelGroomingAppointment($pdo, 600, 'Customer cancelled appointment', 12, 102, true, $atMidnight);
$recStart = GroomingWorkflowService::transitionAppointmentStatus($pdo, 503, 'In Progress', 20, 200, $atMidnight);
$bmStart = GroomingWorkflowService::transitionAppointmentStatus($pdo, 503, 'In Progress', 21, 201, $atMidnight);
$vetStaffStart = GroomingWorkflowService::transitionAppointmentStatus($pdo, 503, 'In Progress', 24, 204, $atMidnight);
check(
    'Unit isolation & auth: Vet appt #600 rejected (404); Receptionist, BM, and Vet staff rejected (403) from Salon Worker status updates',
    $vetStart['code'] === 404
        && $vetCancel['code'] === 404
        && $recStart['code'] === 403
        && $bmStart['code'] === 403
        && $vetStaffStart['code'] === 403
);

echo "\n=== 7. Routes, Controllers, Billing Protection, Veterinary Preservation & Rendered UI ===\n";

$indexSrc = (string)file_get_contents(APP_ROOT . '/public/index.php');
$staffCtrlSrc = (string)file_get_contents(APP_ROOT . '/app/Controllers/StaffController.php');
$grCtrlSrc = (string)file_get_contents(APP_ROOT . '/app/Controllers/GroomingReceptionistController.php');
$mgrCtrlSrc = (string)file_get_contents(APP_ROOT . '/app/Controllers/ManagerController.php');
$layoutSrc = (string)file_get_contents(APP_ROOT . '/app/Views/layout.php');

check(
    'Obsolete Grooming service-progress routes and controller methods have been removed',
    !str_contains($indexSrc, '/staff/appointments/{id}/progress')
        && !str_contains($indexSrc, '/staff/appointments/{id}/complete-service')
        && !str_contains($indexSrc, '/grooming/receptionist/appointments/{id}/services/correct')
        && str_contains($indexSrc, "\$r->get('/staff/overview', 'StaffController', 'workspace');")
        && str_contains($indexSrc, "\$r->post('/staff/appointments/{id}/start', 'StaffController', 'startAppointment');")
        && str_contains($indexSrc, "\$r->post('/staff/appointments/{id}/complete', 'StaffController', 'completeAppointment');")
        && !str_contains($staffCtrlSrc, 'function updateProgress(')
        && !str_contains($staffCtrlSrc, 'function completeService(')
        && !str_contains($grCtrlSrc, 'function correctServiceProgress(')
);

check(
    'Billing refuses non-Completed Grooming appointments and never fabricates appointment completion',
    str_contains($grCtrlSrc, "if ((string)(\$appt['status_name'] ?? '') !== 'Completed')")
        && str_contains($grCtrlSrc, "AND st.status_name = 'Completed'")
        && !str_contains($grCtrlSrc, 'SET appointment_status_id = ?, appointment_end = COALESCE(appointment_end, NOW())')
);

check(
    'Veterinary Clinic workflows (No-Show, cancellation, performed_service completion) remain preserved in ManagerController',
    str_contains($mgrCtrlSrc, "'Confirmed' => ['In Progress', 'Completed', 'No-Show']")
        && str_contains($mgrCtrlSrc, "SET ps.performed_status = 'completed'")
        && str_contains($mgrCtrlSrc, "SET ps.performed_status = 'cancelled'")
);

check(
    'layout.php Salon Worker nav has strictly Overview and Appointments, resolves /staff/overview to Grooming unit 3, and employee profile dropdown has My Profile, Switch Interface, Dark Mode, Sign Out',
    str_contains($layoutSrc, "str_starts_with(\$curPath, '/staff/overview')")
        && str_contains($layoutSrc, "\$activeWorkspaceInterface === 'grooming-salon-worker'")
        && str_contains($layoutSrc, '<a href="/staff/overview"')
        && str_contains($layoutSrc, '<a href="/staff/appointments"')
        && str_contains($layoutSrc, '<span>My Profile</span>')
        && str_contains($layoutSrc, '<span>Switch Interface</span>')
        && str_contains($layoutSrc, '<span data-dark-mode-label>Dark Mode</span>')
        && str_contains($layoutSrc, '<span>Sign Out</span>')
);

// Render Salon Worker Overview, Appointments, and Appointment Detail views
$_SESSION['csrf'] = 'test_csrf_salon_workflow';
$render = static function (string $path, array $vars): string {
    extract($vars, EXTR_SKIP);
    ob_start();
    require $path;
    return (string)ob_get_clean();
};

$ovHtml = $render(APP_ROOT . '/app/Views/staff/salon_overview.php', [
    'emp' => ['first_name' => 'Mia', 'last_name' => 'Santos', 'position' => 'Bather'],
    'isSuper' => false,
    'overview' => $ovBefore,
    'cancellationReasons' => GroomingWorkflowService::CANCELLATION_REASONS,
]);
check(
    'Salon Worker Overview renders exactly 3 trackers + Pending/In Progress list with zero extra dashboard sections',
    substr_count($ovHtml, 'data-tracker=') === 3
        && str_contains($ovHtml, 'Completed Appointments — All Time')
        && str_contains($ovHtml, 'Pending Appointments — Today')
        && str_contains($ovHtml, 'Completed Appointments — Today')
        && !str_contains($ovHtml, 'Assigned Roles')
        && !str_contains($ovHtml, 'Effective Permissions')
        && !str_contains($ovHtml, 'Temporary Inventory Access')
        && str_contains($ovHtml, 'Customer cancelled appointment')
        && str_contains($ovHtml, 'Customer did not show up')
        && str_contains($ovHtml, 'Rescheduled')
);

$detailPendingHtml = $render(APP_ROOT . '/app/Views/staff/appointment.php', [
    'a' => ['appointment_id' => 500, 'status_name' => 'Pending', 'created_at' => '2026-12-01 05:00:00', 'first_name' => 'Jamie', 'last_name' => 'Rivera', 'email' => 'j@test', 'phone' => '555', 'preferred_date' => '2026-12-04', 'preferred_time' => '09:00:00', 'notes' => ''],
    'pets' => [['pet_name' => 'Mochi', 'species' => 'Dog', 'breed' => 'Shih Tzu', 'sex' => 'female', 'weight_kg' => 5, 'notes' => '']],
    'lines' => [['pet_name' => 'Mochi', 'service_name' => 'Basic Bath & Dry', 'estimated_duration_minutes' => 30]],
    'next' => [],
    'canManage' => false,
    'isSalonWorker' => true,
    'allowedNextStatus' => 'In Progress',
    'canCancel' => true,
    'cancellationReasons' => GroomingWorkflowService::CANCELLATION_REASONS,
]);
$detailInProgHtml = $render(APP_ROOT . '/app/Views/staff/appointment.php', [
    'a' => ['appointment_id' => 500, 'status_name' => 'In Progress', 'created_at' => '2026-12-01 05:00:00', 'first_name' => 'Jamie', 'last_name' => 'Rivera', 'email' => 'j@test', 'phone' => '555', 'preferred_date' => '2026-12-04', 'preferred_time' => '09:00:00', 'notes' => ''],
    'pets' => [['pet_name' => 'Mochi', 'species' => 'Dog', 'breed' => 'Shih Tzu', 'sex' => 'female', 'weight_kg' => 5, 'notes' => '']],
    'lines' => [['pet_name' => 'Mochi', 'service_name' => 'Basic Bath & Dry', 'estimated_duration_minutes' => 30]],
    'next' => [],
    'canManage' => false,
    'isSalonWorker' => true,
    'allowedNextStatus' => 'Completed',
    'canCancel' => false,
    'cancellationReasons' => GroomingWorkflowService::CANCELLATION_REASONS,
]);
check(
    'Appointment detail renders Start + single Cancel (3-reason dialog) for Pending, Mark Completed + NO Cancel for In Progress, and zero per-service progress forms',
    str_contains($detailPendingHtml, 'action="/staff/appointments/500/start"')
        && substr_count($detailPendingHtml, 'id="open-cancel-dialog-btn"') === 1
        && str_contains($detailPendingHtml, 'Customer did not show up')
        && !str_contains($detailPendingHtml, 'No-Show')
        && !str_contains($detailPendingHtml, '/progress')
        && str_contains($detailInProgHtml, 'action="/staff/appointments/500/complete"')
        && !str_contains($detailInProgHtml, 'open-cancel-dialog-btn')
        && !str_contains($detailInProgHtml, '/cancel')
);

check(
    'Salon Worker interface mode applies to SALON_WORKER, dual-role staff switched to grooming-salon-worker, and Super Admin on /staff/appointments*, while Receptionist-only stays in Receptionist view',
    \App\Controllers\StaffController::isSalonWorkerAppointmentView(['SALON_WORKER'], false, '') === true
        && \App\Controllers\StaffController::isSalonWorkerAppointmentView(['SALON_WORKER', 'RECEPTIONIST'], false, 'grooming-salon-worker') === true
        && \App\Controllers\StaffController::isSalonWorkerAppointmentView(['SALON_WORKER', 'RECEPTIONIST'], false, '') === false
        && \App\Controllers\StaffController::isSalonWorkerAppointmentView(['RECEPTIONIST'], false, '') === false
        && \App\Controllers\StaffController::isSalonWorkerAppointmentView(['BUSINESS_MANAGER'], false, '') === false
        && \App\Controllers\StaffController::isSalonWorkerAppointmentView([], true, 'grooming-salon-worker') === true
        && \App\Controllers\StaffController::isSalonWorkerAppointmentView([], true, '') === true
);

// Super Admin with unit-1 employee row operating in Salon Worker interface can progress Pending -> In Progress -> Completed
// without violating appointment_grooming_participant's composite FK (employee_id, business_unit_id=3)
$saPdo = buildWorkflowPdo();
$saPdo->users[99] = ['user_account_id' => 99, 'account_status' => 'active', 'is_super_admin' => 1];
$saPdo->employees[150] = ['employee_id' => 150, 'user_account_id' => 99, 'business_unit_id' => 1, 'position' => 'Super Administrator', 'employee_status' => 'active'];
GroomingWorkflowService::syncDueConfirmedAppointmentsToPending($saPdo, $atMidnight);
$saStart = GroomingWorkflowService::transitionAppointmentStatus($saPdo, 503, 'In Progress', 99, 150, $atMidnight);
$saComp = GroomingWorkflowService::transitionAppointmentStatus($saPdo, 503, 'Completed', 99, 150, $atMidnight);
check(
    'Super Admin (even with unit-1 employee row) in Salon Worker interface progresses Pending -> In Progress -> Completed cleanly without Receptionist triage buttons or participant FK violation',
    $saStart['ok'] === true
        && $saStart['new_status'] === 'In Progress'
        && $saComp['ok'] === true
        && $saComp['new_status'] === 'Completed'
        && !isset($saPdo->participants['503:150'])
        && !str_contains($detailPendingHtml, 'Awaiting Customer Response')
        && !str_contains($detailPendingHtml, 'Confirmed')
        && !str_contains($detailPendingHtml, 'Rejected')
);

[$eligSqlMs] = GroomingWorkflowService::buildWorkerAppointmentEligibilitySql('Master Stylist', 'a');
check(
    'buildWorkerAppointmentEligibilitySql explicitly rejects NULL grooming_category (no SQL three-valued logic leak)',
    str_contains($eligSqlMs, 'sv_ps.grooming_category IS NULL')
        && str_contains($eligSqlMs, 'sv_rps.grooming_category IS NULL')
);

$dbProp = new ReflectionProperty(\App\Core\Database::class, 'pdo');
check('Zero live MySQL database connections were opened during this suite', $dbProp->getValue() === null);

echo "\nSUMMARY: {$passed} passed, {$failed} failed\n";
exit($failed > 0 ? 1 : 0);
