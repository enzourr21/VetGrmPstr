<?php
declare(strict_types=1);

/**
 * Focused In-Process Regression Tests for Grooming Stage 2, Checkpoint 3:
 * Core GroomingWorkflowService & Salon Worker Service Progress Workflow.
 *
 * Strictly database-free and server-free: uses an in-memory transactional PDO test double
 * with snapshot rollback, row-lock tracking, concurrent-update simulation, and failure injection.
 */

if (!defined('APP_ROOT')) {
    define('APP_ROOT', dirname(__DIR__));
}

require_once APP_ROOT . '/app/Core/Core.php';
require_once APP_ROOT . '/app/Models/Units.php';
require_once APP_ROOT . '/app/Models/Audit.php';
require_once APP_ROOT . '/app/Services/GroomingWorkflowService.php';
require_once APP_ROOT . '/app/Controllers/StaffController.php';

use App\Services\GroomingWorkflowService;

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

final class Checkpoint3WorkflowFakePdo extends PDO
{
    public array $businessUnits = [
        1 => ['business_unit_id' => 1, 'business_unit_status' => 'active'],
        2 => ['business_unit_id' => 2, 'business_unit_status' => 'active'],
        3 => ['business_unit_id' => 3, 'business_unit_status' => 'active'],
    ];

    /** @var array<int, array<string, mixed>> */
    public array $users = [];
    /** @var array<int, array<string, mixed>> */
    public array $employees = [];
    /** @var array<int, array{user_account_id:int, business_unit_id:int, role_name:string, permissions:array<int,string>}> */
    public array $accountRoles = [];
    /** @var array<int, array<string, mixed>> */
    public array $appointments = [];
    /** @var array<int, array<string, mixed>> */
    public array $appointmentPets = [];
    /** @var array<int, array<string, mixed>> */
    public array $services = [];
    /** @var array<int, array<string, mixed>> */
    public array $performedServices = [];
    /** @var array<string, array<string, mixed>> keyed by "{appointment_id}:{employee_id}" */
    public array $participants = [];
    /** @var array<int, array<string, mixed>> */
    public array $progressLogs = [];
    /** @var array<int, array<string, mixed>> */
    public array $auditLogs = [];

    public array $forUpdateLocks = [];
    public array $executedSql = [];

    public int $nextParticipantId = 1;
    public int $nextLogId = 1;
    public int $nextAuditId = 1;
    public int $clockTick = 0;

    public bool $inTx = false;
    public int $beginCount = 0;
    public int $commitCount = 0;
    public int $rollbackCount = 0;
    private ?array $txSnapshot = null;
    /** @var array<string, array<string, mixed>> active savepoints in creation order */
    public array $savepoints = [];
    /** @var array<int, string> executed savepoint statements */
    public array $savepointLog = [];

    /** Failure injection hooks */
    public ?string $failOnSqlSubstring = null;
    /** Secondary failure injection hook for exec() (allows testing cleanup failures after an earlier SQL failure) */
    public ?string $failExecOnSqlSubstring = null;
    /** Simulate concurrent mutation right before UPDATE performed_service */
    public ?string $simulateConcurrentStatusOnUpdate = null;

    public function __construct() {}

    private function captureState(): array
    {
        return [
            'performedServices' => $this->performedServices,
            'participants' => $this->participants,
            'progressLogs' => $this->progressLogs,
            'auditLogs' => $this->auditLogs,
            'nextParticipantId' => $this->nextParticipantId,
            'nextLogId' => $this->nextLogId,
            'nextAuditId' => $this->nextAuditId,
        ];
    }

    private function restoreState(array $snap): void
    {
        $this->performedServices = $snap['performedServices'];
        $this->participants = $snap['participants'];
        $this->progressLogs = $snap['progressLogs'];
        $this->auditLogs = $snap['auditLogs'];
        $this->nextParticipantId = $snap['nextParticipantId'];
        $this->nextLogId = $snap['nextLogId'];
        $this->nextAuditId = $snap['nextAuditId'];
    }

    public function beginTransaction(): bool
    {
        if ($this->inTx) {
            throw new RuntimeException('Transaction already active');
        }
        $this->inTx = true;
        $this->beginCount++;
        $this->txSnapshot = $this->captureState();
        $this->savepoints = [];
        return true;
    }

    public function commit(): bool
    {
        if (!$this->inTx) {
            throw new RuntimeException('No active transaction to commit');
        }
        $this->inTx = false;
        $this->txSnapshot = null;
        $this->savepoints = [];
        $this->commitCount++;
        return true;
    }

    public function rollBack(): bool
    {
        if (!$this->inTx) {
            throw new RuntimeException('No active transaction to roll back');
        }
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
        $trimmed = trim($statement);
        $this->executedSql[] = $trimmed;

        if ($this->failOnSqlSubstring !== null && str_contains($trimmed, $this->failOnSqlSubstring)) {
            throw new RuntimeException("Injected exec failure on: {$this->failOnSqlSubstring}");
        }
        if ($this->failExecOnSqlSubstring !== null && str_contains($trimmed, $this->failExecOnSqlSubstring)) {
            throw new RuntimeException("Injected exec failure on: {$this->failExecOnSqlSubstring}");
        }

        if (preg_match('/^SAVEPOINT\s+([A-Za-z0-9_]+)$/i', $trimmed, $m)) {
            if (!$this->inTx) {
                throw new RuntimeException('SAVEPOINT requires an active transaction');
            }
            $name = $m[1];
            $this->savepoints[$name] = $this->captureState();
            $this->savepointLog[] = $trimmed;
            return 0;
        }

        if (preg_match('/^ROLLBACK\s+TO\s+SAVEPOINT\s+([A-Za-z0-9_]+)$/i', $trimmed, $m)) {
            $name = $m[1];
            if (!$this->inTx || !array_key_exists($name, $this->savepoints)) {
                throw new RuntimeException("SAVEPOINT {$name} does not exist");
            }
            $this->restoreState($this->savepoints[$name]);
            // Drop any savepoints created after $name (MySQL InnoDB semantics)
            $kept = [];
            foreach ($this->savepoints as $spName => $spSnap) {
                $kept[$spName] = $spSnap;
                if ($spName === $name) {
                    break;
                }
            }
            $this->savepoints = $kept;
            $this->savepointLog[] = $trimmed;
            return 0;
        }

        if (preg_match('/^RELEASE\s+SAVEPOINT\s+([A-Za-z0-9_]+)$/i', $trimmed, $m)) {
            $name = $m[1];
            if (!$this->inTx || !array_key_exists($name, $this->savepoints)) {
                throw new RuntimeException("SAVEPOINT {$name} does not exist");
            }
            // MySQL InnoDB removes only the named savepoint; later savepoints remain available
            unset($this->savepoints[$name]);
            $this->savepointLog[] = $trimmed;
            return 0;
        }

        throw new RuntimeException("Unsupported exec SQL in fake PDO: {$trimmed}");
    }

    public function nextUtcTimestamp(): string
    {
        $this->clockTick++;
        return gmdate('Y-m-d H:i:s', 1796290000 + $this->clockTick);
    }

    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        $pdo = $this;
        return new class($pdo, $query) extends PDOStatement {
            private array $rows = [];
            private int $idx = 0;
            private int $affected = 0;

            public function __construct(
                private Checkpoint3WorkflowFakePdo $pdo,
                private string $sql
            ) {}

            public function execute(?array $params = null): bool
            {
                $params = $params ?? [];
                $this->rows = [];
                $this->idx = 0;
                $this->affected = 0;
                $this->pdo->executedSql[] = $this->sql;

                if ($this->pdo->failOnSqlSubstring !== null && stripos($this->sql, $this->pdo->failOnSqlSubstring) !== false) {
                    throw new RuntimeException("Simulated DB failure on: {$this->pdo->failOnSqlSubstring}");
                }

                // 1. Actor authorization query (assertAuthorizedSalonWorker)
                if (stripos($this->sql, "r.role_name = 'SALON_WORKER'") !== false && stripos($this->sql, "p.permission_code = 'grooming.progress.update'") !== false) {
                    $roleUnitId = (int)$params[0];
                    $userId = (int)$params[1];
                    $empUnitId = (int)$params[2];

                    $user = $this->pdo->users[$userId] ?? null;
                    if (!$user || ($user['account_status'] ?? '') !== 'active') {
                        return true;
                    }
                    $matchedEmp = null;
                    foreach ($this->pdo->employees as $emp) {
                        if (
                            (int)$emp['user_account_id'] === $userId
                            && (int)$emp['business_unit_id'] === $empUnitId
                            && ($emp['employee_status'] ?? '') === 'active'
                        ) {
                            $matchedEmp = $emp;
                            break;
                        }
                    }
                    if (!$matchedEmp) {
                        return true;
                    }
                    $bu = $this->pdo->businessUnits[$empUnitId] ?? null;
                    if (!$bu || ($bu['business_unit_status'] ?? '') !== 'active') {
                        return true;
                    }
                    foreach ($this->pdo->accountRoles as $ar) {
                        if (
                            (int)$ar['user_account_id'] === $userId
                            && (int)$ar['business_unit_id'] === $roleUnitId
                            && $ar['role_name'] === 'SALON_WORKER'
                            && in_array('grooming.progress.update', $ar['permissions'], true)
                        ) {
                            $this->rows[] = [
                                'user_account_id' => $userId,
                                'employee_id' => (int)$matchedEmp['employee_id'],
                                'business_unit_id' => (int)$matchedEmp['business_unit_id'],
                                'position' => (string)$matchedEmp['position'],
                            ];
                            break;
                        }
                    }
                    return true;
                }

                // 2. Lock appointment row FOR UPDATE
                if (stripos($this->sql, 'FROM appointment a') !== false && stripos($this->sql, 'FOR UPDATE') !== false) {
                    $apptId = (int)$params[0];
                    $unitId = (int)$params[1];
                    $this->pdo->forUpdateLocks[] = "appointment:{$apptId}:unit={$unitId}";
                    $appt = $this->pdo->appointments[$apptId] ?? null;
                    if ($appt && (int)$appt['business_unit_id'] === $unitId) {
                        $this->rows[] = [
                            'appointment_id' => $apptId,
                            'business_unit_id' => $unitId,
                            'status_name' => (string)$appt['status_name'],
                        ];
                    }
                    return true;
                }

                // 3. Lock performed_service row FOR UPDATE scoped to appointment_id
                if (stripos($this->sql, 'FROM performed_service ps') !== false && stripos($this->sql, 'FOR UPDATE') !== false) {
                    $psId = (int)$params[0];
                    $apptId = (int)$params[1];
                    $this->pdo->forUpdateLocks[] = "performed_service:{$psId}:appt={$apptId}";
                    $ps = $this->pdo->performedServices[$psId] ?? null;
                    if ($ps) {
                        $ap = $this->pdo->appointmentPets[(int)$ps['appointment_pet_id']] ?? null;
                        $svc = $this->pdo->services[(int)$ps['service_id']] ?? null;
                        if ($ap && (int)$ap['appointment_id'] === $apptId && $svc) {
                            $this->rows[] = [
                                'performed_service_id' => $psId,
                                'appointment_pet_id' => (int)$ps['appointment_pet_id'],
                                'service_id' => (int)$ps['service_id'],
                                'performed_status' => (string)$ps['performed_status'],
                                'appointment_id' => $apptId,
                                'service_name' => (string)$svc['service_name'],
                                'service_category' => (string)$svc['service_category'],
                                'grooming_category' => $svc['grooming_category'],
                            ];
                        }
                    }
                    return true;
                }

                // 4. Guarded UPDATE performed_service
                if (stripos($this->sql, 'UPDATE performed_service') !== false) {
                    $newStatus = (string)$params[0];
                    $notes = $params[1];
                    $psId = (int)$params[2];
                    $expectedPrev = (string)$params[3];

                    if (isset($this->pdo->performedServices[$psId])) {
                        if ($this->pdo->simulateConcurrentStatusOnUpdate !== null) {
                            $this->pdo->performedServices[$psId]['performed_status'] = $this->pdo->simulateConcurrentStatusOnUpdate;
                            $this->pdo->simulateConcurrentStatusOnUpdate = null;
                        }
                        if ((string)$this->pdo->performedServices[$psId]['performed_status'] === $expectedPrev) {
                            $this->pdo->performedServices[$psId]['performed_status'] = $newStatus;
                            if ($notes !== null) {
                                $this->pdo->performedServices[$psId]['notes'] = (string)$notes;
                            }
                            $this->affected = 1;
                        }
                    }
                    return true;
                }

                // 5. Upsert appointment_grooming_participant (deduplicated on appointment_id + employee_id)
                if (stripos($this->sql, 'INSERT INTO appointment_grooming_participant') !== false) {
                    $apptId = (int)$params[0];
                    $unitId = (int)$params[1];
                    $empId = (int)$params[2];
                    $posSnap = (string)$params[3];
                    $now = $this->pdo->nextUtcTimestamp();
                    $key = "{$apptId}:{$empId}";

                    if ($unitId !== 3) {
                        throw new RuntimeException('CHECK constraint chk_agp_grooming_unit failed');
                    }

                    if (!isset($this->pdo->participants[$key])) {
                        $this->pdo->participants[$key] = [
                            'participant_id' => $this->pdo->nextParticipantId++,
                            'appointment_id' => $apptId,
                            'business_unit_id' => $unitId,
                            'employee_id' => $empId,
                            'position_snapshot' => $posSnap,
                            'first_participated_at' => $now,
                            'last_participated_at' => $now,
                        ];
                    } else {
                        if ($now >= $this->pdo->participants[$key]['last_participated_at']) {
                            $this->pdo->participants[$key]['last_participated_at'] = $now;
                        }
                    }
                    $this->affected = 1;
                    return true;
                }

                // 6. Append performed_service_progress_log
                if (stripos($this->sql, 'INSERT INTO performed_service_progress_log') !== false) {
                    $this->pdo->progressLogs[] = [
                        'progress_log_id' => $this->pdo->nextLogId++,
                        'performed_service_id' => (int)$params[0],
                        'appointment_pet_id' => (int)$params[1],
                        'appointment_id' => (int)$params[2],
                        'business_unit_id' => (int)$params[3],
                        'previous_status' => (string)$params[4],
                        'new_status' => (string)$params[5],
                        'actor_user_id' => (int)$params[6],
                        'actor_employee_id' => $params[7] !== null ? (int)$params[7] : null,
                        'actor_position_snapshot' => $params[8],
                        'is_correction' => 0,
                        'correction_reason' => null,
                        'notes' => $params[9],
                        'created_at' => $this->pdo->nextUtcTimestamp(),
                    ];
                    $this->affected = 1;
                    return true;
                }

                // 7. Insert audit_log (Audit::record)
                if (stripos($this->sql, 'INSERT INTO audit_log') !== false) {
                    $this->pdo->auditLogs[] = [
                        'audit_id' => $this->pdo->nextAuditId++,
                        'actor_user_id' => $params[0],
                        'business_unit_id' => (int)$params[1],
                        'action_code' => (string)$params[2],
                        'target_type' => $params[3],
                        'target_id' => $params[4],
                        'affected_employee_id' => $params[5],
                        'summary' => (string)$params[6],
                        'old_value' => $params[7],
                        'new_value' => $params[8],
                    ];
                    $this->affected = 1;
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

            public function rowCount(): int
            {
                return $this->affected;
            }
        };
    }
}

function buildSeededPdo(): Checkpoint3WorkflowFakePdo
{
    $pdo = new Checkpoint3WorkflowFakePdo();

    // Users & Employees
    $staff = [
        // [uid, eid, unit, pos, role, perms, uaStatus, empStatus]
        [10, 100, 3, 'Bather', 'SALON_WORKER', ['appointment.view', 'grooming.progress.update'], 'active', 'active'],
        [11, 101, 3, 'Stylist', 'SALON_WORKER', ['appointment.view', 'grooming.progress.update'], 'active', 'active'],
        [12, 102, 3, 'Master Stylist', 'SALON_WORKER', ['appointment.view', 'grooming.progress.update'], 'active', 'active'],
        [13, 103, 3, 'Bather', 'SALON_WORKER', ['appointment.view', 'grooming.progress.update'], 'active', 'active'], // 2nd bather for multi-worker collaboration
        [20, 200, 3, 'Receptionist', 'RECEPTIONIST', ['appointment.view', 'appointment.process'], 'active', 'active'],
        [21, 201, 3, 'Business Manager — Grooming Services', 'BUSINESS_MANAGER', ['appointment.view', 'manager.operations.view'], 'active', 'active'],
        [22, 202, 3, 'System Administrator', 'SYSTEM_ADMINISTRATOR', ['appointment.view'], 'active', 'active'],
        [23, 203, 1, 'Super Administrator', 'SUPER_ADMINISTRATOR', ['appointment.view', 'grooming.progress.update'], 'active', 'active'],
        [24, 204, 2, 'Associate Veterinarian', 'VETERINARIAN_WORKSPACE', ['appointment.view', 'clinical.records.manage'], 'active', 'active'],
        [25, 205, 1, 'Delivery Personnel', 'DELIVERY_PERSONNEL', ['delivery.view', 'delivery.update'], 'active', 'active'],
        [26, 206, 3, 'Stylist', 'STYLIST_WORKSPACE', ['appointment.view'], 'active', 'active'], // Retired role
        [27, 207, 3, 'Bather', 'BATHER_WORKSPACE', ['appointment.view'], 'active', 'active'], // Retired role
        [28, 208, 3, 'Bather', 'SALON_WORKER', ['appointment.view', 'grooming.progress.update'], 'active', 'inactive'], // Inactive employee
        [29, 209, 3, 'Receptionist', 'SALON_WORKER', ['appointment.view', 'grooming.progress.update'], 'active', 'active'], // Unrecognized worker position
    ];

    foreach ($staff as [$uid, $eid, $uId, $pos, $role, $perms, $uaSt, $empSt]) {
        $pdo->users[$uid] = ['user_account_id' => $uid, 'account_status' => $uaSt];
        $pdo->employees[$eid] = [
            'employee_id' => $eid,
            'user_account_id' => $uid,
            'business_unit_id' => $uId,
            'position' => $pos,
            'employee_status' => $empSt,
        ];
        $pdo->accountRoles[] = [
            'user_account_id' => $uid,
            'business_unit_id' => $uId,
            'role_name' => $role,
            'permissions' => $perms,
        ];
    }

    // Services catalog
    $pdo->services = [
        1 => ['service_id' => 1, 'service_name' => 'Basic Bath & Dry', 'service_category' => 'grooming', 'grooming_category' => 'Bathing & Brushing'],
        2 => ['service_id' => 2, 'service_name' => 'Deluxe Spa Package', 'service_category' => 'grooming', 'grooming_category' => 'Styling'], // Renamed ID 2
        3 => ['service_id' => 3, 'service_name' => 'Nail Trim', 'service_category' => 'grooming', 'grooming_category' => 'Specialized'],
        4 => ['service_id' => 4, 'service_name' => 'Teeth Brushing', 'service_category' => 'grooming', 'grooming_category' => 'Wellness'],
        5 => ['service_id' => 5, 'service_name' => 'De-shedding Treatment', 'service_category' => 'grooming', 'grooming_category' => 'Specialized'],
        12 => ['service_id' => 12, 'service_name' => 'Full Grooming Custom Scissor Cut', 'service_category' => 'grooming', 'grooming_category' => 'Styling'], // Non-ID-2 service with "Full Grooming" text
        80 => ['service_id' => 80, 'service_name' => 'Wellness Exam', 'service_category' => 'medical', 'grooming_category' => null],
        98 => ['service_id' => 98, 'service_name' => 'Bad Cat Service', 'service_category' => 'grooming', 'grooming_category' => 'UnknownCat'],
        99 => ['service_id' => 99, 'service_name' => 'Null Cat Service', 'service_category' => 'grooming', 'grooming_category' => null],
    ];

    // Appointments
    $pdo->appointments = [
        500 => ['appointment_id' => 500, 'business_unit_id' => 3, 'status_name' => 'Confirmed'],
        501 => ['appointment_id' => 501, 'business_unit_id' => 3, 'status_name' => 'In Progress'],
        502 => ['appointment_id' => 502, 'business_unit_id' => 3, 'status_name' => 'Pending'],
        503 => ['appointment_id' => 503, 'business_unit_id' => 3, 'status_name' => 'Completed'],
        504 => ['appointment_id' => 504, 'business_unit_id' => 3, 'status_name' => 'Cancelled'],
        600 => ['appointment_id' => 600, 'business_unit_id' => 2, 'status_name' => 'Confirmed'], // Vet Clinic appointment
    ];

    $pdo->appointmentPets = [
        50 => ['appointment_pet_id' => 50, 'appointment_id' => 500, 'pet_id' => 1],
        51 => ['appointment_pet_id' => 51, 'appointment_id' => 501, 'pet_id' => 2],
        52 => ['appointment_pet_id' => 52, 'appointment_id' => 502, 'pet_id' => 1],
        53 => ['appointment_pet_id' => 53, 'appointment_id' => 503, 'pet_id' => 1],
        54 => ['appointment_pet_id' => 54, 'appointment_id' => 504, 'pet_id' => 1],
        60 => ['appointment_pet_id' => 60, 'appointment_id' => 600, 'pet_id' => 9],
    ];

    $pdo->performedServices = [
        // Appt 500 (Confirmed)
        1001 => ['performed_service_id' => 1001, 'appointment_pet_id' => 50, 'service_id' => 1, 'performed_status' => 'pending', 'performer_employee_id' => null, 'notes' => null],
        1002 => ['performed_service_id' => 1002, 'appointment_pet_id' => 50, 'service_id' => 2, 'performed_status' => 'pending', 'performer_employee_id' => null, 'notes' => null],
        1003 => ['performed_service_id' => 1003, 'appointment_pet_id' => 50, 'service_id' => 3, 'performed_status' => 'pending', 'performer_employee_id' => null, 'notes' => null],
        1004 => ['performed_service_id' => 1004, 'appointment_pet_id' => 50, 'service_id' => 4, 'performed_status' => 'pending', 'performer_employee_id' => null, 'notes' => null],
        1005 => ['performed_service_id' => 1005, 'appointment_pet_id' => 50, 'service_id' => 12, 'performed_status' => 'pending', 'performer_employee_id' => null, 'notes' => null],
        1006 => ['performed_service_id' => 1006, 'appointment_pet_id' => 50, 'service_id' => 98, 'performed_status' => 'pending', 'performer_employee_id' => null, 'notes' => null],
        1007 => ['performed_service_id' => 1007, 'appointment_pet_id' => 50, 'service_id' => 99, 'performed_status' => 'pending', 'performer_employee_id' => null, 'notes' => null],
        // Appt 501 (In Progress) with completed & cancelled rows
        1011 => ['performed_service_id' => 1011, 'appointment_pet_id' => 51, 'service_id' => 1, 'performed_status' => 'completed', 'performer_employee_id' => null, 'notes' => null],
        1012 => ['performed_service_id' => 1012, 'appointment_pet_id' => 51, 'service_id' => 1, 'performed_status' => 'cancelled', 'performer_employee_id' => null, 'notes' => null],
        1013 => ['performed_service_id' => 1013, 'appointment_pet_id' => 51, 'service_id' => 5, 'performed_status' => 'pending', 'performer_employee_id' => null, 'notes' => null],
        // Non-operational appointments (502 Pending, 503 Completed, 504 Cancelled)
        1021 => ['performed_service_id' => 1021, 'appointment_pet_id' => 52, 'service_id' => 1, 'performed_status' => 'pending', 'performer_employee_id' => null, 'notes' => null],
        1031 => ['performed_service_id' => 1031, 'appointment_pet_id' => 53, 'service_id' => 1, 'performed_status' => 'pending', 'performer_employee_id' => null, 'notes' => null],
        1041 => ['performed_service_id' => 1041, 'appointment_pet_id' => 54, 'service_id' => 1, 'performed_status' => 'pending', 'performer_employee_id' => null, 'notes' => null],
        // Vet appointment 600
        1061 => ['performed_service_id' => 1061, 'appointment_pet_id' => 60, 'service_id' => 80, 'performed_status' => 'pending', 'performer_employee_id' => 204, 'notes' => null],
    ];

    return $pdo;
}

echo "=== 1. Approved Eligibility Matrix & Stable Full Grooming ID ===\n";

$matrixCases = [
    // [position, serviceId, category, expected]
    ['Bather', 1, 'Bathing & Brushing', true],
    ['Bather', 12, 'Styling', false],
    ['Bather', 4, 'Wellness', true],
    ['Bather', 3, 'Specialized', true],
    ['Bather', 2, 'Styling', false],
    ['Bather', 2, null, false],
    ['Bather', 99, null, false],
    ['Bather', 98, 'UnknownCat', false],

    ['Stylist', 1, 'Bathing & Brushing', false],
    ['Stylist', 12, 'Styling', true],
    ['Stylist', 4, 'Wellness', false],
    ['Stylist', 3, 'Specialized', true],
    ['Stylist', 2, 'Styling', false],
    ['Stylist', 2, null, false],
    ['Stylist', 99, null, false],
    ['Stylist', 98, 'UnknownCat', false],

    ['Master Stylist', 1, 'Bathing & Brushing', true],
    ['Master Stylist', 12, 'Styling', true],
    ['Master Stylist', 4, 'Wellness', true],
    ['Master Stylist', 3, 'Specialized', true],
    ['Master Stylist', 2, 'Styling', true],
    ['Master Stylist', 2, null, false],
    ['Master Stylist', 2, 'UnknownCat', false],
    ['Master Stylist', 99, null, false],
    ['Master Stylist', 98, 'UnknownCat', false],

    ['Receptionist', 1, 'Bathing & Brushing', false],
    ['Unknown Position', 3, 'Specialized', false],
];

$allMatrixOk = true;
foreach ($matrixCases as [$pos, $sid, $cat, $exp]) {
    $actual = GroomingWorkflowService::isPositionEligibleForService($pos, $sid, $cat);
    if ($actual !== $exp) {
        $allMatrixOk = false;
        check("Matrix case ({$pos}, id={$sid}, cat=" . ($cat ?? 'NULL') . ")", false, "expected " . ($exp ? 'true' : 'false'));
    }
}
check('All 27 approved eligibility matrix cases (including ID 2, renamed ID 2, NULL/unknown, unknown positions) pass identically', $allMatrixOk);

echo "\n=== 2. Valid Transitions, Participation Deduplication, Multi-Worker & Progress History ===\n";

$pdo = buildSeededPdo();

// 2a. Bather (uid=10, eid=100) transitions Bath (1001) pending -> in_progress
$r1 = GroomingWorkflowService::updateWorkerServiceProgress($pdo, 500, 1001, 'in_progress', 10, 100, 'Warm oatmeal bath started');
check(
    'Valid pending -> in_progress succeeds with exact response metadata',
    $r1['ok'] === true
        && $r1['code'] === 200
        && $r1['previous_status'] === 'pending'
        && $r1['new_status'] === 'in_progress'
        && $r1['actor_employee_id'] === 100
        && $r1['actor_position_snapshot'] === 'Bather'
        && $pdo->performedServices[1001]['performed_status'] === 'in_progress'
        && $pdo->performedServices[1001]['performer_employee_id'] === null
        && $pdo->appointments[500]['status_name'] === 'Confirmed'
);
check(
    'First valid update creates exactly 1 appointment_grooming_participant record with position_snapshot',
    count($pdo->participants) === 1
        && isset($pdo->participants['500:100'])
        && $pdo->participants['500:100']['business_unit_id'] === 3
        && $pdo->participants['500:100']['position_snapshot'] === 'Bather'
);
$firstTs100 = $pdo->participants['500:100']['first_participated_at'];
check(
    'First valid update creates exactly 1 append-only progress log (is_correction=0, correction_reason=NULL) and 1 audit record',
    count($pdo->progressLogs) === 1
        && $pdo->progressLogs[0]['performed_service_id'] === 1001
        && $pdo->progressLogs[0]['appointment_pet_id'] === 50
        && $pdo->progressLogs[0]['appointment_id'] === 500
        && $pdo->progressLogs[0]['business_unit_id'] === 3
        && $pdo->progressLogs[0]['previous_status'] === 'pending'
        && $pdo->progressLogs[0]['new_status'] === 'in_progress'
        && $pdo->progressLogs[0]['actor_user_id'] === 10
        && $pdo->progressLogs[0]['actor_employee_id'] === 100
        && $pdo->progressLogs[0]['actor_position_snapshot'] === 'Bather'
        && $pdo->progressLogs[0]['is_correction'] === 0
        && $pdo->progressLogs[0]['correction_reason'] === null
        && $pdo->progressLogs[0]['notes'] === 'Warm oatmeal bath started'
        && count($pdo->auditLogs) === 1
        && $pdo->auditLogs[0]['action_code'] === 'grooming.service.progress'
);
check(
    'FOR UPDATE locks were acquired on both appointment and performed_service',
    in_array('appointment:500:unit=3', $pdo->forUpdateLocks, true)
        && in_array('performed_service:1001:appt=500', $pdo->forUpdateLocks, true)
);

// 2b. Same Bather (uid=10, eid=100) starts Wellness (1004) pending -> in_progress (must NOT duplicate participation!)
$r2 = GroomingWorkflowService::updateWorkerServiceProgress($pdo, 500, 1004, 'in_progress', 10, 100, null);
check(
    'Subsequent valid update by same worker does NOT duplicate participation and refreshes last_participated_at',
    $r2['ok'] === true
        && count($pdo->participants) === 1
        && $pdo->participants['500:100']['first_participated_at'] === $firstTs100
        && $pdo->participants['500:100']['last_participated_at'] > $firstTs100
        && count($pdo->progressLogs) === 2
);

// 2c. Second eligible worker (Bather #2 uid=13, eid=103) completes Bath (1001) in_progress -> completed (multi-worker collaboration!)
$r3 = GroomingWorkflowService::updateWorkerServiceProgress($pdo, 500, 1001, 'completed', 13, 103, 'Blow dry finished');
check(
    'Valid in_progress -> completed by second eligible worker succeeds, records distinct participant, and leaves appointment Confirmed',
    $r3['ok'] === true
        && $pdo->performedServices[1001]['performed_status'] === 'completed'
        && $pdo->performedServices[1001]['performer_employee_id'] === null
        && $pdo->appointments[500]['status_name'] === 'Confirmed'
        && count($pdo->participants) === 2
        && isset($pdo->participants['500:100'])
        && isset($pdo->participants['500:103'])
        && count($pdo->progressLogs) === 3
        && $pdo->progressLogs[2]['previous_status'] === 'in_progress'
        && $pdo->progressLogs[2]['new_status'] === 'completed'
        && $pdo->progressLogs[2]['actor_employee_id'] === 103
);

// 2d. Stylist (uid=11, eid=101) updates custom Styling service named 'Full Grooming Custom Scissor Cut' (service_id=12, ps=1005) -> ALLOWED!
$rStylistCustom = GroomingWorkflowService::updateWorkerServiceProgress($pdo, 500, 1005, 'in_progress', 11, 101);
check(
    'Stylist progresses non-ID-2 Styling service whose name contains "Full Grooming" (proving no name-substring exception)',
    $rStylistCustom['ok'] === true
        && $pdo->performedServices[1005]['performed_status'] === 'in_progress'
        && isset($pdo->participants['500:101'])
        && $pdo->participants['500:101']['position_snapshot'] === 'Stylist'
);

// 2e. Master Stylist (uid=12, eid=102) progresses renamed Full Grooming ID 2 (ps=1002) pending -> in_progress -> completed
$rMsStart = GroomingWorkflowService::updateWorkerServiceProgress($pdo, 500, 1002, 'in_progress', 12, 102);
$rMsDone = GroomingWorkflowService::updateWorkerServiceProgress($pdo, 500, 1002, 'completed', 12, 102);
check(
    'Master Stylist progresses renamed Full Grooming ID 2 through pending -> in_progress -> completed without duplicating participation',
    $rMsStart['ok'] === true
        && $rMsDone['ok'] === true
        && $pdo->performedServices[1002]['performed_status'] === 'completed'
        && count($pdo->participants) === 4 // 100, 103, 101, 102
        && $pdo->participants['500:102']['position_snapshot'] === 'Master Stylist'
);

echo "\n=== 3. Invalid Transitions, Ineligible Services & Manipulated IDs (Zero Participation / Log Leakage) ===\n";

$negPdo = buildSeededPdo();

// 3a. Direct pending -> completed rejected
$badSkip = GroomingWorkflowService::updateWorkerServiceProgress($negPdo, 500, 1001, 'completed', 10, 100);
check('Direct pending -> completed is rejected (422)', $badSkip['ok'] === false && $badSkip['code'] === 422 && $negPdo->performedServices[1001]['performed_status'] === 'pending');

// 3b. Reopening completed & cancelled rejected
$badReopenCompleted1 = GroomingWorkflowService::updateWorkerServiceProgress($negPdo, 501, 1011, 'in_progress', 10, 100);
$badReopenCompleted2 = GroomingWorkflowService::updateWorkerServiceProgress($negPdo, 501, 1011, 'pending', 10, 100);
$badReopenCancelled = GroomingWorkflowService::updateWorkerServiceProgress($negPdo, 501, 1012, 'in_progress', 10, 100);
check(
    'Completed and cancelled services cannot be reopened or modified by workers (422)',
    $badReopenCompleted1['ok'] === false && $badReopenCompleted1['code'] === 422
        && $badReopenCompleted2['ok'] === false && $badReopenCompleted2['code'] === 422
        && $badReopenCancelled['ok'] === false && $badReopenCancelled['code'] === 422
        && $negPdo->performedServices[1011]['performed_status'] === 'completed'
        && $negPdo->performedServices[1012]['performed_status'] === 'cancelled'
);

// 3c. Invalid status values
$badStatus = GroomingWorkflowService::updateWorkerServiceProgress($negPdo, 500, 1001, 'bogus', 10, 100);
check('Invalid target status is rejected (422)', $badStatus['ok'] === false && $badStatus['code'] === 422);

// 3d. Ineligible services (403)
check('Bather rejected (403) on custom Styling (1005)', GroomingWorkflowService::updateWorkerServiceProgress($negPdo, 500, 1005, 'in_progress', 10, 100)['code'] === 403);
check('Bather rejected (403) on renamed Full Grooming ID 2 (1002)', GroomingWorkflowService::updateWorkerServiceProgress($negPdo, 500, 1002, 'in_progress', 10, 100)['code'] === 403);
check('Stylist rejected (403) on Bathing & Brushing (1001)', GroomingWorkflowService::updateWorkerServiceProgress($negPdo, 500, 1001, 'in_progress', 11, 101)['code'] === 403);
check('Stylist rejected (403) on Wellness (1004)', GroomingWorkflowService::updateWorkerServiceProgress($negPdo, 500, 1004, 'in_progress', 11, 101)['code'] === 403);
check('Stylist rejected (403) on renamed Full Grooming ID 2 (1002)', GroomingWorkflowService::updateWorkerServiceProgress($negPdo, 500, 1002, 'in_progress', 11, 101)['code'] === 403);
check('Master Stylist rejected (403) on unknown category (1006) and NULL category (1007)',
    GroomingWorkflowService::updateWorkerServiceProgress($negPdo, 500, 1006, 'in_progress', 12, 102)['code'] === 403
        && GroomingWorkflowService::updateWorkerServiceProgress($negPdo, 500, 1007, 'in_progress', 12, 102)['code'] === 403
);

// ID 2 with NULL category rejected even for Master Stylist
$negPdo->services[2]['grooming_category'] = null;
check('Master Stylist rejected (403) when Full Grooming ID 2 has NULL grooming_category',
    GroomingWorkflowService::updateWorkerServiceProgress($negPdo, 500, 1002, 'in_progress', 12, 102)['code'] === 403
);
$negPdo->services[2]['grooming_category'] = 'Styling';

// 3e. Manipulated IDs & disallowed appointment statuses
check('Manipulated performed_service_id from another appointment (1013 on appt 500) rejected (404)',
    GroomingWorkflowService::updateWorkerServiceProgress($negPdo, 500, 1013, 'in_progress', 12, 102)['code'] === 404
);
check('Veterinary Clinic appointment (600, unit 2) rejected (404)',
    GroomingWorkflowService::updateWorkerServiceProgress($negPdo, 600, 1061, 'in_progress', 12, 102)['code'] === 404
);
check('Pending (502), Completed (503), and Cancelled (504) appointments rejected (422)',
    GroomingWorkflowService::updateWorkerServiceProgress($negPdo, 502, 1021, 'in_progress', 10, 100)['code'] === 422
        && GroomingWorkflowService::updateWorkerServiceProgress($negPdo, 503, 1031, 'in_progress', 10, 100)['code'] === 422
        && GroomingWorkflowService::updateWorkerServiceProgress($negPdo, 504, 1041, 'in_progress', 10, 100)['code'] === 422
);

// 3f. Unauthorized actors & cross-unit staff (403)
foreach ([
    'Grooming Receptionist' => [20, 200],
    'Grooming Business Manager' => [21, 201],
    'Grooming System Administrator' => [22, 202],
    'Super Admin without unit-3 SALON_WORKER assignment' => [23, 203],
    'Veterinary Clinic staff' => [24, 204],
    'Pet Store staff' => [25, 205],
    'Retired STYLIST_WORKSPACE only' => [26, 206],
    'Retired BATHER_WORKSPACE only' => [27, 207],
    'Inactive Grooming employee' => [28, 208],
    'SALON_WORKER with non-worker position' => [29, 209],
    'Mismatched user_id / employee_id pair' => [10, 101],
] as $label => [$u, $e]) {
    $res = GroomingWorkflowService::updateWorkerServiceProgress($negPdo, 500, 1001, 'in_progress', $u, $e);
    check("{$label} rejected (403) from worker progress updates", $res['ok'] === false && $res['code'] === 403);
}

check(
    'Zero participation, zero progress logs, and zero audit logs created across ALL rejected/invalid calls',
    count($negPdo->participants) === 0
        && count($negPdo->progressLogs) === 0
        && count($negPdo->auditLogs) === 0
);

echo "\n=== 4. Transaction Atomicity (Rollback on Failure) & Concurrent Update Protection ===\n";

// 4a. Rollback on failure during participation insert, progress-log insert, and audit_log insert
foreach ([
    'appointment_grooming_participant' => 'participation insert failure',
    'performed_service_progress_log' => 'progress-log insert failure',
    'audit_log' => 'audit_log insert failure',
] as $failTarget => $desc) {
    $rbPdo = buildSeededPdo();
    $rbPdo->failOnSqlSubstring = $failTarget;
    $rbRes = GroomingWorkflowService::updateWorkerServiceProgress($rbPdo, 500, 1001, 'in_progress', 10, 100, 'Will roll back');
    check(
        "Transaction rolls back completely on {$desc} (status remains pending, 0 participants, 0 logs, 0 audits)",
        $rbRes['ok'] === false
            && $rbRes['code'] === 500
            && !$rbPdo->inTransaction()
            && $rbPdo->rollbackCount === 1
            && $rbPdo->performedServices[1001]['performed_status'] === 'pending'
            && count($rbPdo->participants) === 0
            && count($rbPdo->progressLogs) === 0
            && count($rbPdo->auditLogs) === 0
    );
}

// 4b. Concurrent update protection (row already changed before guarded UPDATE executes -> 409 + rollback)
$concPdo = buildSeededPdo();
$concPdo->simulateConcurrentStatusOnUpdate = 'in_progress';
$concRes = GroomingWorkflowService::updateWorkerServiceProgress($concPdo, 500, 1001, 'in_progress', 10, 100);
check(
    'Concurrent status change detected by guarded UPDATE returns 409, rolls back, and writes zero participation/log/audit rows',
    $concRes['ok'] === false
        && $concRes['code'] === 409
        && !$concPdo->inTransaction()
        && $concPdo->rollbackCount === 1
        && count($concPdo->participants) === 0
        && count($concPdo->progressLogs) === 0
        && count($concPdo->auditLogs) === 0
);

// 4c. Standalone transaction ownership (no outer transaction)
$soloPdo = buildSeededPdo();
$soloRes = GroomingWorkflowService::updateWorkerServiceProgress($soloPdo, 500, 1001, 'in_progress', 10, 100, 'Standalone tx');
check(
    'Standalone call (no outer tx) starts, owns, and commits its own transaction without savepoints',
    $soloRes['ok'] === true
        && $soloRes['code'] === 200
        && $soloPdo->beginCount === 1
        && $soloPdo->commitCount === 1
        && $soloPdo->rollbackCount === 0
        && !$soloPdo->inTransaction()
        && count($soloPdo->savepointLog) === 0
        && $soloPdo->performedServices[1001]['performed_status'] === 'in_progress'
);

// 4d. Nested successful calls inside caller-owned transaction use unique savepoints and release them without committing caller tx
$nestOkPdo = buildSeededPdo();
$nestOkPdo->beginTransaction();
$nestOkPdo->performedServices[1005]['notes'] = 'Outer caller pre-existing write';
$n1 = GroomingWorkflowService::updateWorkerServiceProgress($nestOkPdo, 500, 1001, 'in_progress', 10, 100, 'Nested start');
$n2 = GroomingWorkflowService::updateWorkerServiceProgress($nestOkPdo, 500, 1001, 'completed', 10, 100, 'Nested finish');
$spCreated = array_values(array_filter($nestOkPdo->savepointLog, static fn(string $s): bool => str_starts_with($s, 'SAVEPOINT ')));
$spReleased = array_values(array_filter($nestOkPdo->savepointLog, static fn(string $s): bool => str_starts_with($s, 'RELEASE SAVEPOINT ')));
check(
    'Nested successful calls create unique savepoints, release each on success, and never commit/roll back caller outer tx',
    $n1['ok'] === true
        && $n2['ok'] === true
        && $nestOkPdo->inTransaction() === true
        && $nestOkPdo->beginCount === 1
        && $nestOkPdo->commitCount === 0
        && $nestOkPdo->rollbackCount === 0
        && count($nestOkPdo->savepoints) === 0
        && count($spCreated) === 2
        && count($spReleased) === 2
        && $spCreated[0] !== $spCreated[1]
        && $nestOkPdo->performedServices[1001]['performed_status'] === 'completed'
        && $nestOkPdo->performedServices[1005]['notes'] === 'Outer caller pre-existing write'
);
// Caller rolling back its own outer transaction reverts both outer write and nested service writes
$nestOkPdo->rollBack();
check(
    'Caller rolling back its outer transaction reverts uncommitted nested service writes cleanly',
    !$nestOkPdo->inTransaction()
        && $nestOkPdo->rollbackCount === 1
        && $nestOkPdo->performedServices[1001]['performed_status'] === 'pending'
        && $nestOkPdo->performedServices[1005]['notes'] === null
        && count($nestOkPdo->participants) === 0
        && count($nestOkPdo->progressLogs) === 0
        && count($nestOkPdo->auditLogs) === 0
);

// 4e. Failure after performed_service update inside caller's active transaction rolls back ONLY to savepoint
foreach ([
    'appointment_grooming_participant' => 'participation insert failure',
    'performed_service_progress_log' => 'progress-log insert failure',
    'audit_log' => 'audit_log insert failure',
] as $failTarget => $desc) {
    $nestFailPdo = buildSeededPdo();
    $nestFailPdo->beginTransaction();
    $nestFailPdo->performedServices[1005]['notes'] = 'Caller outer-tx write preserved';
    $nestFailPdo->failOnSqlSubstring = $failTarget;

    $nfRes = GroomingWorkflowService::updateWorkerServiceProgress($nestFailPdo, 500, 1001, 'in_progress', 10, 100, 'Will revert to savepoint');
    $spCreate = $nestFailPdo->savepointLog[0] ?? '';
    $spRollback = $nestFailPdo->savepointLog[1] ?? '';
    $spRelease = $nestFailPdo->savepointLog[2] ?? '';
    $spName = str_starts_with($spCreate, 'SAVEPOINT ') ? substr($spCreate, strlen('SAVEPOINT ')) : '';

    check(
        "Nested {$desc} rolls back to & releases savepoint, reverts service writes, preserves caller outer write, and keeps outer tx active",
        $nfRes['ok'] === false
            && $nfRes['code'] === 500
            && str_contains((string)$nfRes['error'], 'Changes were rolled back.')
            && $nestFailPdo->inTransaction() === true
            && $nestFailPdo->commitCount === 0
            && $nestFailPdo->rollbackCount === 0
            && count($nestFailPdo->savepoints) === 0
            && $spName !== ''
            && $spRollback === "ROLLBACK TO SAVEPOINT {$spName}"
            && $spRelease === "RELEASE SAVEPOINT {$spName}"
            && $nestFailPdo->performedServices[1001]['performed_status'] === 'pending'
            && $nestFailPdo->performedServices[1001]['notes'] === null
            && $nestFailPdo->performedServices[1005]['notes'] === 'Caller outer-tx write preserved'
            && count($nestFailPdo->participants) === 0
            && count($nestFailPdo->progressLogs) === 0
            && count($nestFailPdo->auditLogs) === 0
    );
}

// 4f. Validation & conflict rejections inside caller's active transaction roll back & release savepoint without touching outer tx
foreach ([
    ['label' => '422 invalid transition (pending -> completed)', 'svc' => 1001, 'target' => 'completed', 'uid' => 10, 'eid' => 100, 'conc' => null, 'code' => 422],
    ['label' => '403 ineligible service (Bather -> Styling)', 'svc' => 1002, 'target' => 'in_progress', 'uid' => 10, 'eid' => 100, 'conc' => null, 'code' => 403],
    ['label' => '409 concurrent update conflict', 'svc' => 1001, 'target' => 'in_progress', 'uid' => 10, 'eid' => 100, 'conc' => 'in_progress', 'code' => 409],
] as $case) {
    $nvPdo = buildSeededPdo();
    $nvPdo->beginTransaction();
    $nvPdo->performedServices[1005]['notes'] = 'Outer tx intact';
    $nvPdo->simulateConcurrentStatusOnUpdate = $case['conc'];

    $nvRes = GroomingWorkflowService::updateWorkerServiceProgress($nvPdo, 500, $case['svc'], $case['target'], $case['uid'], $case['eid']);
    check(
        "Nested {$case['label']} rolls back & releases savepoint while keeping outer tx active",
        $nvRes['ok'] === false
            && $nvRes['code'] === $case['code']
            && $nvPdo->inTransaction() === true
            && $nvPdo->commitCount === 0
            && $nvPdo->rollbackCount === 0
            && count($nvPdo->savepoints) === 0
            && count($nvPdo->savepointLog) === 3
            && $nvPdo->performedServices[1005]['notes'] === 'Outer tx intact'
            && count($nvPdo->participants) === 0
            && count($nvPdo->progressLogs) === 0
            && count($nvPdo->auditLogs) === 0
    );
}

// 4g. Savepoint creation failure handled safely without modifying state or outer tx
$spCreateFailPdo = buildSeededPdo();
$spCreateFailPdo->beginTransaction();
$spCreateFailPdo->performedServices[1005]['notes'] = 'Outer tx untouched on SP create fail';
$spCreateFailPdo->failExecOnSqlSubstring = 'SAVEPOINT';
$spCreateRes = GroomingWorkflowService::updateWorkerServiceProgress($spCreateFailPdo, 500, 1001, 'in_progress', 10, 100);
check(
    'Savepoint creation failure returns 500 safely without attempting writes or altering caller outer tx',
    $spCreateRes['ok'] === false
        && $spCreateRes['code'] === 500
        && str_contains((string)$spCreateRes['error'], 'No changes were attempted.')
        && $spCreateFailPdo->inTransaction() === true
        && $spCreateFailPdo->commitCount === 0
        && $spCreateFailPdo->rollbackCount === 0
        && $spCreateFailPdo->performedServices[1001]['performed_status'] === 'pending'
        && $spCreateFailPdo->performedServices[1005]['notes'] === 'Outer tx untouched on SP create fail'
);

// 4h. Savepoint cleanup failure during exception rollback reports cleanup failure honestly and never rolls back caller outer tx
$spRbFailPdo = buildSeededPdo();
$spRbFailPdo->beginTransaction();
$spRbFailPdo->failOnSqlSubstring = 'performed_service_progress_log';
$spRbFailPdo->failExecOnSqlSubstring = 'ROLLBACK TO SAVEPOINT';
$spRbFailRes = GroomingWorkflowService::updateWorkerServiceProgress($spRbFailPdo, 500, 1001, 'in_progress', 10, 100);
check(
    'Savepoint ROLLBACK cleanup failure returns 500 reporting cleanup failure without touching caller outer tx',
    $spRbFailRes['ok'] === false
        && $spRbFailRes['code'] === 500
        && str_contains((string)$spRbFailRes['error'], 'cleanup failed')
        && !str_contains((string)$spRbFailRes['error'], 'Changes were rolled back.')
        && $spRbFailPdo->inTransaction() === true
        && $spRbFailPdo->commitCount === 0
        && $spRbFailPdo->rollbackCount === 0
);

// 4i. Savepoint RELEASE cleanup failure during validation abort reports 500 cleanup failure without touching caller outer tx
$spRelAbortPdo = buildSeededPdo();
$spRelAbortPdo->beginTransaction();
$spRelAbortPdo->failExecOnSqlSubstring = 'RELEASE SAVEPOINT';
$spRelAbortRes = GroomingWorkflowService::updateWorkerServiceProgress($spRelAbortPdo, 500, 1001, 'completed', 10, 100);
check(
    'Savepoint RELEASE failure during validation abort surfaces 500 cleanup failure without touching caller outer tx',
    $spRelAbortRes['ok'] === false
        && $spRelAbortRes['code'] === 500
        && str_contains((string)$spRelAbortRes['error'], 'cleanup failed')
        && $spRelAbortPdo->inTransaction() === true
        && $spRelAbortPdo->commitCount === 0
        && $spRelAbortPdo->rollbackCount === 0
);

// 4j. Savepoint RELEASE failure during commit rolls back service writes via catch handler and reports cleanup failure honestly
$spRelCommitPdo = buildSeededPdo();
$spRelCommitPdo->beginTransaction();
$spRelCommitPdo->performedServices[1005]['notes'] = 'Outer tx preserved on release fail';
$spRelCommitPdo->failExecOnSqlSubstring = 'RELEASE SAVEPOINT';
$spRelCommitRes = GroomingWorkflowService::updateWorkerServiceProgress($spRelCommitPdo, 500, 1001, 'in_progress', 10, 100);
check(
    'Savepoint RELEASE failure on commit rolls back service writes to savepoint, reports 500 cleanup failure, and leaves outer tx active',
    $spRelCommitRes['ok'] === false
        && $spRelCommitRes['code'] === 500
        && str_contains((string)$spRelCommitRes['error'], 'cleanup failed')
        && $spRelCommitPdo->inTransaction() === true
        && $spRelCommitPdo->commitCount === 0
        && $spRelCommitPdo->rollbackCount === 0
        && $spRelCommitPdo->performedServices[1001]['performed_status'] === 'pending'
        && $spRelCommitPdo->performedServices[1005]['notes'] === 'Outer tx preserved on release fail'
        && count($spRelCommitPdo->participants) === 0
        && count($spRelCommitPdo->progressLogs) === 0
        && count($spRelCommitPdo->auditLogs) === 0
);

// 4k. MySQL InnoDB RELEASE SAVEPOINT semantics: releasing an earlier savepoint keeps later savepoints usable
$spSemPdo = buildSeededPdo();
$spSemPdo->beginTransaction();
$spSemPdo->performedServices[1005]['notes'] = 'Before sp_first';
$spSemPdo->exec('SAVEPOINT sp_first');
$spSemPdo->performedServices[1005]['notes'] = 'Between sp_first and sp_second';
$spSemPdo->exec('SAVEPOINT sp_second');
$spSemPdo->performedServices[1005]['notes'] = 'After sp_second';
$spSemPdo->exec('RELEASE SAVEPOINT sp_first');
$spSecondStillExistsAfterFirstRelease = !array_key_exists('sp_first', $spSemPdo->savepoints)
    && array_key_exists('sp_second', $spSemPdo->savepoints);
$outerTxUnchangedAfterRelease = $spSemPdo->inTransaction() === true
    && $spSemPdo->commitCount === 0
    && $spSemPdo->rollbackCount === 0;
$spSemPdo->exec('ROLLBACK TO SAVEPOINT sp_second');
$noteAfterRollbackToSecond = $spSemPdo->performedServices[1005]['notes'];
$spSemPdo->exec('RELEASE SAVEPOINT sp_second');
check(
    'RELEASE SAVEPOINT removes only the named savepoint, keeping later savepoints available for rollback and release while outer tx stays active',
    $spSecondStillExistsAfterFirstRelease
        && $outerTxUnchangedAfterRelease
        && $noteAfterRollbackToSecond === 'Between sp_first and sp_second'
        && count($spSemPdo->savepoints) === 0
        && $spSemPdo->inTransaction() === true
        && $spSemPdo->commitCount === 0
        && $spSemPdo->rollbackCount === 0
);

echo "\n=== 5. Route, Controller & Legacy Completion Endpoint Integration ===\n";

$indexSrc = (string)file_get_contents(APP_ROOT . '/public/index.php');
$staffSrc = (string)file_get_contents(APP_ROOT . '/app/Controllers/StaffController.php');
$apptViewSrc = (string)file_get_contents(APP_ROOT . '/app/Views/staff/appointment.php');

$extractMethod = static function (string $src, string $methodName): string {
    $pattern = '/(?:public|private|protected)\s+(?:static\s+)?function\s+' . preg_quote($methodName, '/') . '\([^)]*\)[^{]*\{(.*?)\n    \}/s';
    return preg_match($pattern, $src, $m) ? $m[1] : '';
};

$updateProgressBody = $extractMethod($staffSrc, 'updateProgress');
$completeServiceBody = $extractMethod($staffSrc, 'completeService');

check(
    'Existing POST /staff/appointments/{id}/progress route maps to StaffController::updateProgress',
    str_contains($indexSrc, "\$r->post('/staff/appointments/{id}/progress', 'StaffController', 'updateProgress');")
);
check(
    'StaffController::updateProgress() enforces grooming.progress.update + CSRF and delegates exclusively to GroomingWorkflowService',
    str_contains($updateProgressBody, "requireStaff('grooming.progress.update', \$unit)")
        && str_contains($updateProgressBody, 'CSRF::check()')
        && str_contains($updateProgressBody, 'GroomingWorkflowService::updateWorkerServiceProgress(')
        && !str_contains($updateProgressBody, 'UPDATE performed_service')
);
check(
    'Legacy /staff/appointments/{id}/complete-service remains explicitly blocked (403) with zero DB mutations',
    str_contains($completeServiceBody, '$this->forbidden(')
        && !str_contains($completeServiceBody, 'UPDATE performed_service')
        && !str_contains($completeServiceBody, 'GroomingWorkflowService')
);
check(
    'StaffController eligibility helpers delegate to GroomingWorkflowService (single source of truth)',
    str_contains($staffSrc, 'return GroomingWorkflowService::isPositionEligibleForService($position, $serviceId, $groomingCategory);')
        && str_contains($staffSrc, 'return GroomingWorkflowService::buildWorkerServiceEligibilitySql($position, $serviceAlias);')
);
check(
    'staff/appointment.php posts worker progress strictly to /staff/appointments/{id}/progress with CSRF and does not render /complete-service',
    str_contains($apptViewSrc, '/staff/appointments/<?= (int)$a[\'appointment_id\'] ?>/progress')
        && str_contains($apptViewSrc, 'CSRF::field()')
        && !str_contains($apptViewSrc, 'complete-service')
);

echo "\nSUMMARY: {$passed} passed, {$failed} failed\n";
exit($failed > 0 ? 1 : 0);
