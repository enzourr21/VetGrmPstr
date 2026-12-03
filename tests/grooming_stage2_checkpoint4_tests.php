<?php
declare(strict_types=1);

/**
 * Grooming Stage 2, Checkpoint 4 — DB-Free Regression Tests
 *
 * Covers:
 *  1. Authorized Receptionist corrections (completed -> in_progress, completed -> pending)
 *     and continued valid Salon Worker forward transitions after correction
 *  2. Missing, blank, control-char, and over-length correction reason validation
 *  3. Rejection of cancelled, pending, in_progress services, invalid targets, non-correctable
 *     appointments, cross-appointment IDs, and Veterinary/non-grooming items
 *  4. Role & direct-request authorization (Salon Workers, Business Managers, System Admins,
 *     Inventory Managers, cross-unit Receptionists, Super Admin without unit-3 RECEPTIONIST,
 *     inactive accounts, employee identity mismatches)
 *  5. Transaction atomicity, concurrent update protection (409), and nested savepoint isolation
 *  6. Read-only monitoring & strict business-unit isolation (loadAppointmentProgressMonitoring)
 *  7. Route, controller, and real rendered PHP view verification for Receptionist and Business Manager
 *
 * Strictly DB-free: uses an in-memory PDO test double; never connects to any MySQL database
 * and never starts an HTTP server.
 */

define('APP_ROOT', dirname(__DIR__));

require_once APP_ROOT . '/app/Core/Core.php';
require_once APP_ROOT . '/app/Models/Audit.php';
require_once APP_ROOT . '/app/Services/GroomingWorkflowService.php';

// Lightweight DB-free Units stub solely for rendering manager/_nav.php in isolation
if (!class_exists('App\\Models\\Units', false)) {
    eval('namespace App\\Models; final class Units { public static function petStoreId(): int { return 1; } public static function vetClinicId(): int { return 2; } public static function groomingId(): int { return 3; } }');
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

/**
 * In-memory PDO test double modeling GroomingWorkflowService queries, row locks,
 * owned transactions, MySQL InnoDB savepoints, and failure injection.
 */
final class Checkpoint4WorkflowFakePdo extends PDO
{
    /** @var array<int, array<string, mixed>> */
    public array $businessUnits = [];
    /** @var array<int, array<string, mixed>> */
    public array $users = [];
    /** @var array<int, array<string, mixed>> */
    public array $employees = [];
    /** @var array<int, array<int, array<string, mixed>>> keyed by user_account_id */
    public array $accountRoles = [];
    /** @var array<string, array<int, string>> role_name => [permission_code, ...] */
    public array $rolePermissions = [];

    /** @var array<int, array<string, mixed>> */
    public array $appointments = [];
    /** @var array<int, array<string, mixed>> */
    public array $pets = [];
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
    /** @var array<string, array<string, mixed>> */
    public array $savepoints = [];
    /** @var array<int, string> */
    public array $savepointLog = [];

    public ?string $failOnSqlSubstring = null;
    public ?string $failExecOnSqlSubstring = null;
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
            $this->savepoints[$m[1]] = $this->captureState();
            $this->savepointLog[] = $trimmed;
            return 0;
        }

        if (preg_match('/^ROLLBACK\s+TO\s+SAVEPOINT\s+([A-Za-z0-9_]+)$/i', $trimmed, $m)) {
            $name = $m[1];
            if (!$this->inTx || !array_key_exists($name, $this->savepoints)) {
                throw new RuntimeException("SAVEPOINT {$name} does not exist");
            }
            $this->restoreState($this->savepoints[$name]);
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
            unset($this->savepoints[$name]);
            $this->savepointLog[] = $trimmed;
            return 0;
        }

        throw new RuntimeException("Unsupported exec SQL: {$trimmed}");
    }

    public function nextUtcTimestamp(): string
    {
        $this->clockTick++;
        return gmdate('Y-m-d H:i:s', 1796300000 + $this->clockTick);
    }

    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        $pdo = $this;
        return new class($pdo, $query) extends PDOStatement {
            private array $rows = [];
            private int $idx = 0;
            private int $affected = 0;

            public function __construct(
                private Checkpoint4WorkflowFakePdo $pdo,
                private string $sql
            ) {}

            public function execute(?array $params = null): bool
            {
                $params = $params ?? [];
                $this->rows = [];
                $this->idx = 0;
                $this->affected = 0;
                $this->pdo->executedSql[] = $this->sql;

                if (
                    $this->pdo->failOnSqlSubstring !== null
                    && str_contains($this->sql, $this->pdo->failOnSqlSubstring)
                ) {
                    throw new RuntimeException("Injected SQL failure on: {$this->pdo->failOnSqlSubstring}");
                }

                // 1a. Super Administrator exclusion check inside assertAuthorizedGroomingReceptionist()
                if (
                    str_contains($this->sql, 'FROM user_account ua')
                    && str_contains($this->sql, "ua.is_super_admin = 1 OR r.role_name = 'SUPER_ADMINISTRATOR'")
                ) {
                    $userId = (int)$params[0];
                    $ua = $this->pdo->users[$userId] ?? null;
                    if ($ua) {
                        $isFlaggedSuper = !empty($ua['is_super_admin']);
                        $hasSuperRole = false;
                        foreach (($this->pdo->accountRoles[$userId] ?? []) as $ar) {
                            if (($ar['role_name'] ?? '') === 'SUPER_ADMINISTRATOR') {
                                $hasSuperRole = true;
                                break;
                            }
                        }
                        if ($isFlaggedSuper || $hasSuperRole) {
                            $this->rows[] = ['user_account_id' => $userId];
                        }
                    }
                    return true;
                }

                // 1b. Authorized actor lookup (SALON_WORKER or RECEPTIONIST)
                if (
                    str_contains($this->sql, 'FROM user_account ua')
                    && str_contains($this->sql, 'JOIN account_role ar')
                ) {
                    $requiredRole = str_contains($this->sql, "r.role_name = 'RECEPTIONIST'")
                        ? 'RECEPTIONIST'
                        : 'SALON_WORKER';
                    $requiredPerm = str_contains($this->sql, "p.permission_code = 'appointment.process'")
                        ? 'appointment.process'
                        : 'grooming.progress.update';

                    $unitId = (int)$params[0];
                    $userId = (int)$params[1];
                    $empUnitId = (int)$params[2];

                    $ua = $this->pdo->users[$userId] ?? null;
                    $bu = $this->pdo->businessUnits[$unitId] ?? null;
                    if (!$ua || ($ua['account_status'] ?? '') !== 'active') {
                        return true;
                    }
                    if (!$bu || ($bu['business_unit_status'] ?? '') !== 'active') {
                        return true;
                    }

                    $emp = null;
                    foreach ($this->pdo->employees as $e) {
                        if (
                            (int)$e['user_account_id'] === $userId
                            && (int)$e['business_unit_id'] === $empUnitId
                            && ($e['employee_status'] ?? '') === 'active'
                        ) {
                            $emp = $e;
                            break;
                        }
                    }
                    if (!$emp) {
                        return true;
                    }

                    $hasRolePerm = false;
                    foreach (($this->pdo->accountRoles[$userId] ?? []) as $ar) {
                        if ((int)$ar['business_unit_id'] === $unitId && ($ar['role_name'] ?? '') === $requiredRole) {
                            $perms = $this->pdo->rolePermissions[$requiredRole] ?? [];
                            if (in_array($requiredPerm, $perms, true)) {
                                $hasRolePerm = true;
                                break;
                            }
                        }
                    }
                    if ($hasRolePerm) {
                        $this->rows[] = [
                            'user_account_id' => $userId,
                            'employee_id' => (int)$emp['employee_id'],
                            'business_unit_id' => (int)$emp['business_unit_id'],
                            'position' => (string)$emp['position'],
                        ];
                    }
                    return true;
                }

                // 2. Lock appointment FOR UPDATE
                if (
                    str_contains($this->sql, 'FROM appointment a')
                    && str_contains($this->sql, 'FOR UPDATE')
                ) {
                    $apptId = (int)$params[0];
                    $unitId = (int)$params[1];
                    $this->pdo->forUpdateLocks[] = "appointment:{$apptId}:unit:{$unitId}";
                    $a = $this->pdo->appointments[$apptId] ?? null;
                    if ($a && (int)$a['business_unit_id'] === $unitId) {
                        $this->rows[] = $a;
                    }
                    return true;
                }

                // 3. Lock performed_service FOR UPDATE
                if (
                    str_contains($this->sql, 'FROM performed_service ps')
                    && str_contains($this->sql, 'FOR UPDATE')
                ) {
                    $psId = (int)$params[0];
                    $apptId = (int)$params[1];
                    $this->pdo->forUpdateLocks[] = "performed_service:{$psId}:appt:{$apptId}";
                    $ps = $this->pdo->performedServices[$psId] ?? null;
                    if ($ps) {
                        $ap = $this->pdo->appointmentPets[(int)$ps['appointment_pet_id']] ?? null;
                        $sv = $this->pdo->services[(int)$ps['service_id']] ?? null;
                        if ($ap && $sv && (int)$ap['appointment_id'] === $apptId) {
                            $this->rows[] = [
                                'performed_service_id' => (int)$ps['performed_service_id'],
                                'appointment_pet_id' => (int)$ps['appointment_pet_id'],
                                'service_id' => (int)$ps['service_id'],
                                'performed_status' => (string)$ps['performed_status'],
                                'appointment_id' => (int)$ap['appointment_id'],
                                'service_name' => (string)$sv['service_name'],
                                'service_category' => (string)$sv['service_category'],
                                'grooming_category' => $sv['grooming_category'],
                            ];
                        }
                    }
                    return true;
                }

                // 4. Guarded UPDATE performed_service (worker with notes OR receptionist correction without notes)
                if (str_starts_with(trim($this->sql), 'UPDATE performed_service')) {
                    if (str_contains($this->sql, 'COALESCE(?, notes)')) {
                        [$newStatus, $notes, $psId, $expectedPrev] = $params;
                    } else {
                        [$newStatus, $psId, $expectedPrev] = $params;
                        $notes = null;
                    }
                    $psId = (int)$psId;
                    if (isset($this->pdo->performedServices[$psId])) {
                        if ($this->pdo->simulateConcurrentStatusOnUpdate !== null) {
                            $this->pdo->performedServices[$psId]['performed_status'] = $this->pdo->simulateConcurrentStatusOnUpdate;
                            $this->pdo->simulateConcurrentStatusOnUpdate = null;
                        }
                        if ($this->pdo->performedServices[$psId]['performed_status'] === (string)$expectedPrev) {
                            $this->pdo->performedServices[$psId]['performed_status'] = (string)$newStatus;
                            if ($notes !== null) {
                                $this->pdo->performedServices[$psId]['notes'] = (string)$notes;
                            }
                            $this->pdo->performedServices[$psId]['updated_at'] = $this->pdo->nextUtcTimestamp();
                            $this->affected = 1;
                        }
                    }
                    return true;
                }

                // 5. UPSERT appointment_grooming_participant
                if (str_contains($this->sql, 'INSERT INTO appointment_grooming_participant')) {
                    [$apptId, $unitId, $empId, $posSnap] = $params;
                    $key = ((int)$apptId) . ':' . ((int)$empId);
                    $now = $this->pdo->nextUtcTimestamp();
                    if (!isset($this->pdo->participants[$key])) {
                        $this->pdo->participants[$key] = [
                            'participant_id' => $this->pdo->nextParticipantId++,
                            'appointment_id' => (int)$apptId,
                            'business_unit_id' => (int)$unitId,
                            'employee_id' => (int)$empId,
                            'position_snapshot' => (string)$posSnap,
                            'first_participated_at' => $now,
                            'last_participated_at' => $now,
                        ];
                    } else {
                        $this->pdo->participants[$key]['last_participated_at'] = $now;
                    }
                    $this->affected = 1;
                    return true;
                }

                // 6. INSERT performed_service_progress_log (worker is_correction=0 OR receptionist is_correction=1)
                if (str_contains($this->sql, 'INSERT INTO performed_service_progress_log')) {
                    $isCorrection = str_contains($this->sql, ', 1, ?, NULL, UTC_TIMESTAMP())');
                    if ($isCorrection) {
                        [$psId, $apId, $apptId, $unitId, $prev, $new, $uid, $eid, $pos, $reason] = $params;
                        $notes = null;
                    } else {
                        [$psId, $apId, $apptId, $unitId, $prev, $new, $uid, $eid, $pos, $notes] = $params;
                        $reason = null;
                    }
                    $this->pdo->progressLogs[] = [
                        'progress_log_id' => $this->pdo->nextLogId++,
                        'performed_service_id' => (int)$psId,
                        'appointment_pet_id' => (int)$apId,
                        'appointment_id' => (int)$apptId,
                        'business_unit_id' => (int)$unitId,
                        'previous_status' => $prev !== null ? (string)$prev : null,
                        'new_status' => (string)$new,
                        'actor_user_id' => (int)$uid,
                        'actor_employee_id' => $eid !== null ? (int)$eid : null,
                        'actor_position_snapshot' => (string)$pos,
                        'is_correction' => $isCorrection ? 1 : 0,
                        'correction_reason' => $reason !== null ? (string)$reason : null,
                        'notes' => $notes !== null ? (string)$notes : null,
                        'created_at' => $this->pdo->nextUtcTimestamp(),
                    ];
                    $this->affected = 1;
                    return true;
                }

                // 7. INSERT audit_log
                if (str_contains($this->sql, 'INSERT INTO audit_log')) {
                    $this->pdo->auditLogs[] = [
                        'audit_id' => $this->pdo->nextAuditId++,
                        'params' => $params,
                    ];
                    $this->affected = 1;
                    return true;
                }

                // 8. Monitoring query: performed_service list
                if (
                    str_contains($this->sql, 'FROM performed_service ps')
                    && str_contains($this->sql, 'JOIN appointment a ON a.appointment_id = ap.appointment_id')
                ) {
                    $apptId = (int)$params[0];
                    $unitId = (int)$params[1];
                    $appt = $this->pdo->appointments[$apptId] ?? null;
                    if (!$appt || (int)$appt['business_unit_id'] !== $unitId) {
                        return true;
                    }
                    foreach ($this->pdo->performedServices as $ps) {
                        $ap = $this->pdo->appointmentPets[(int)$ps['appointment_pet_id']] ?? null;
                        if (!$ap || (int)$ap['appointment_id'] !== $apptId) {
                            continue;
                        }
                        $sv = $this->pdo->services[(int)$ps['service_id']] ?? null;
                        $pet = $this->pdo->pets[(int)$ap['pet_id']] ?? null;
                        if (!$sv || ($sv['service_category'] ?? '') !== 'grooming' || !$pet) {
                            continue;
                        }
                        $this->rows[] = [
                            'performed_service_id' => (int)$ps['performed_service_id'],
                            'appointment_pet_id' => (int)$ps['appointment_pet_id'],
                            'service_id' => (int)$ps['service_id'],
                            'performed_status' => (string)$ps['performed_status'],
                            'notes' => $ps['notes'] ?? null,
                            'updated_at' => $ps['updated_at'] ?? '',
                            'pet_id' => (int)$pet['pet_id'],
                            'pet_name' => (string)$pet['pet_name'],
                            'species' => (string)$pet['species'],
                            'breed' => (string)$pet['breed'],
                            'service_name' => (string)$sv['service_name'],
                            'grooming_category' => $sv['grooming_category'],
                            'estimated_duration_minutes' => (int)($sv['estimated_duration_minutes'] ?? 30),
                        ];
                    }
                    return true;
                }

                // 9. Monitoring query: performed_service_progress_log
                if (str_contains($this->sql, 'FROM performed_service_progress_log pspl')) {
                    $apptId = (int)$params[0];
                    $unitId = (int)$params[1];
                    foreach ($this->pdo->progressLogs as $lg) {
                        if ((int)$lg['appointment_id'] !== $apptId || (int)$lg['business_unit_id'] !== $unitId) {
                            continue;
                        }
                        $ps = $this->pdo->performedServices[(int)$lg['performed_service_id']] ?? null;
                        $sv = $ps ? ($this->pdo->services[(int)$ps['service_id']] ?? null) : null;
                        $ap = $this->pdo->appointmentPets[(int)$lg['appointment_pet_id']] ?? null;
                        $pet = $ap ? ($this->pdo->pets[(int)$ap['pet_id']] ?? null) : null;
                        $ua = $this->pdo->users[(int)$lg['actor_user_id']] ?? null;
                        $emp = $lg['actor_employee_id'] !== null ? ($this->pdo->employees[(int)$lg['actor_employee_id']] ?? null) : null;
                        $this->rows[] = [
                            'progress_log_id' => (int)$lg['progress_log_id'],
                            'performed_service_id' => (int)$lg['performed_service_id'],
                            'appointment_pet_id' => (int)$lg['appointment_pet_id'],
                            'appointment_id' => (int)$lg['appointment_id'],
                            'business_unit_id' => (int)$lg['business_unit_id'],
                            'previous_status' => $lg['previous_status'],
                            'new_status' => (string)$lg['new_status'],
                            'actor_user_id' => (int)$lg['actor_user_id'],
                            'actor_employee_id' => $lg['actor_employee_id'],
                            'actor_position_snapshot' => $lg['actor_position_snapshot'],
                            'is_correction' => (int)$lg['is_correction'],
                            'correction_reason' => $lg['correction_reason'],
                            'notes' => $lg['notes'],
                            'created_at' => (string)$lg['created_at'],
                            'service_name' => (string)($sv['service_name'] ?? ''),
                            'pet_name' => (string)($pet['pet_name'] ?? ''),
                            'employee_name' => $emp ? trim(($emp['first_name'] ?? '') . ' ' . ($emp['last_name'] ?? '')) : '',
                            'actor_email' => (string)($ua['email'] ?? ''),
                        ];
                    }
                    return true;
                }

                // 10. Monitoring query: appointment_grooming_participant
                if (str_contains($this->sql, 'FROM appointment_grooming_participant agp')) {
                    $apptId = (int)$params[0];
                    $unitId = (int)$params[1];
                    foreach ($this->pdo->participants as $pr) {
                        if ((int)$pr['appointment_id'] !== $apptId || (int)$pr['business_unit_id'] !== $unitId) {
                            continue;
                        }
                        $emp = $this->pdo->employees[(int)$pr['employee_id']] ?? null;
                        $this->rows[] = [
                            'participant_id' => (int)$pr['participant_id'],
                            'employee_id' => (int)$pr['employee_id'],
                            'position_snapshot' => (string)$pr['position_snapshot'],
                            'first_participated_at' => (string)$pr['first_participated_at'],
                            'last_participated_at' => (string)$pr['last_participated_at'],
                            'participant_name' => $emp ? trim(($emp['first_name'] ?? '') . ' ' . ($emp['last_name'] ?? '')) : 'Staff',
                        ];
                    }
                    return true;
                }

                throw new RuntimeException("Unhandled SQL in Checkpoint4WorkflowFakePdo: {$this->sql}");
            }

            public function fetch(int $mode = PDO::FETCH_DEFAULT, int $cursorOrientation = PDO::FETCH_ORI_NEXT, int $cursorOffset = 0): mixed
            {
                if ($this->idx >= count($this->rows)) {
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

function buildCheckpoint4Pdo(): Checkpoint4WorkflowFakePdo
{
    $pdo = new Checkpoint4WorkflowFakePdo();
    $pdo->businessUnits = [
        1 => ['business_unit_id' => 1, 'business_unit_status' => 'active'],
        2 => ['business_unit_id' => 2, 'business_unit_status' => 'active'],
        3 => ['business_unit_id' => 3, 'business_unit_status' => 'active'],
    ];

    $pdo->rolePermissions = [
        'SALON_WORKER' => ['appointment.view', 'grooming.progress.update'],
        'RECEPTIONIST' => ['appointment.view', 'appointment.process'],
        'BUSINESS_MANAGER' => ['appointment.view', 'appointment.process'],
        'SYSTEM_ADMINISTRATOR' => [],
        'INVENTORY_MANAGER' => [],
        'SUPER_ADMINISTRATOR' => ['appointment.view', 'appointment.process', 'grooming.progress.update'],
    ];

    $pdo->users = [
        10 => ['user_account_id' => 10, 'account_status' => 'active', 'email' => 'bather@pawcarino.test'],
        11 => ['user_account_id' => 11, 'account_status' => 'active', 'email' => 'stylist@pawcarino.test'],
        12 => ['user_account_id' => 12, 'account_status' => 'active', 'email' => 'master@pawcarino.test'],
        20 => ['user_account_id' => 20, 'account_status' => 'active', 'email' => 'rec.grooming@pawcarino.test'],
        21 => ['user_account_id' => 21, 'account_status' => 'active', 'email' => 'bm.grooming@pawcarino.test'],
        22 => ['user_account_id' => 22, 'account_status' => 'active', 'email' => 'sysadmin@pawcarino.test'],
        23 => ['user_account_id' => 23, 'account_status' => 'active', 'email' => 'super@pawcarino.test', 'is_super_admin' => 1],
        24 => ['user_account_id' => 24, 'account_status' => 'active', 'email' => 'rec.vet@pawcarino.test'],
        25 => ['user_account_id' => 25, 'account_status' => 'active', 'email' => 'rec.petstore@pawcarino.test'],
        26 => ['user_account_id' => 26, 'account_status' => 'active', 'email' => 'invmgr@pawcarino.test'],
        27 => ['user_account_id' => 27, 'account_status' => 'active', 'email' => 'rec.inactive@pawcarino.test'],
        28 => ['user_account_id' => 28, 'account_status' => 'active', 'email' => 'misconfig.stylist@pawcarino.test'],
        29 => ['user_account_id' => 29, 'account_status' => 'active', 'email' => 'super.with.rec.role@pawcarino.test', 'is_super_admin' => 0],
        30 => ['user_account_id' => 30, 'account_status' => 'active', 'email' => 'super.flag.with.rec@pawcarino.test', 'is_super_admin' => 1],
    ];

    $pdo->employees = [
        100 => ['employee_id' => 100, 'user_account_id' => 10, 'business_unit_id' => 3, 'first_name' => 'Mia', 'last_name' => 'Santos', 'position' => 'Bather', 'employee_status' => 'active'],
        101 => ['employee_id' => 101, 'user_account_id' => 11, 'business_unit_id' => 3, 'first_name' => 'Leo', 'last_name' => 'Cruz', 'position' => 'Stylist', 'employee_status' => 'active'],
        102 => ['employee_id' => 102, 'user_account_id' => 12, 'business_unit_id' => 3, 'first_name' => 'Owen', 'last_name' => 'Bennett', 'position' => 'Master Stylist', 'employee_status' => 'active'],
        200 => ['employee_id' => 200, 'user_account_id' => 20, 'business_unit_id' => 3, 'first_name' => 'Clara', 'last_name' => 'Reyes', 'position' => 'Receptionist', 'employee_status' => 'active'],
        201 => ['employee_id' => 201, 'user_account_id' => 21, 'business_unit_id' => 3, 'first_name' => 'Elena', 'last_name' => 'Gomez', 'position' => 'Business Manager — Grooming Services', 'employee_status' => 'active'],
        202 => ['employee_id' => 202, 'user_account_id' => 22, 'business_unit_id' => 3, 'first_name' => 'Victor', 'last_name' => 'Tan', 'position' => 'System Administrator', 'employee_status' => 'active'],
        203 => ['employee_id' => 203, 'user_account_id' => 23, 'business_unit_id' => 1, 'first_name' => 'Super', 'last_name' => 'Admin', 'position' => 'Super Administrator', 'employee_status' => 'active'],
        204 => ['employee_id' => 204, 'user_account_id' => 24, 'business_unit_id' => 2, 'first_name' => 'Nina', 'last_name' => 'Vet', 'position' => 'Veterinary Receptionist', 'employee_status' => 'active'],
        205 => ['employee_id' => 205, 'user_account_id' => 25, 'business_unit_id' => 1, 'first_name' => 'Rico', 'last_name' => 'Store', 'position' => 'Receptionist', 'employee_status' => 'active'],
        206 => ['employee_id' => 206, 'user_account_id' => 26, 'business_unit_id' => 3, 'first_name' => 'Ivan', 'last_name' => 'Stock', 'position' => 'Inventory Manager', 'employee_status' => 'active'],
        207 => ['employee_id' => 207, 'user_account_id' => 27, 'business_unit_id' => 3, 'first_name' => 'Former', 'last_name' => 'Rec', 'position' => 'Receptionist', 'employee_status' => 'inactive'],
        208 => ['employee_id' => 208, 'user_account_id' => 28, 'business_unit_id' => 3, 'first_name' => 'Bad', 'last_name' => 'Config', 'position' => 'Stylist', 'employee_status' => 'active'],
        209 => ['employee_id' => 209, 'user_account_id' => 29, 'business_unit_id' => 3, 'first_name' => 'Dual', 'last_name' => 'SuperRole', 'position' => 'Receptionist', 'employee_status' => 'active'],
        210 => ['employee_id' => 210, 'user_account_id' => 30, 'business_unit_id' => 3, 'first_name' => 'Dual', 'last_name' => 'SuperFlag', 'position' => 'Receptionist', 'employee_status' => 'active'],
    ];

    $pdo->accountRoles = [
        10 => [['business_unit_id' => 3, 'role_name' => 'SALON_WORKER']],
        11 => [['business_unit_id' => 3, 'role_name' => 'SALON_WORKER']],
        12 => [['business_unit_id' => 3, 'role_name' => 'SALON_WORKER']],
        20 => [['business_unit_id' => 3, 'role_name' => 'RECEPTIONIST']],
        21 => [['business_unit_id' => 3, 'role_name' => 'BUSINESS_MANAGER']],
        22 => [['business_unit_id' => 3, 'role_name' => 'SYSTEM_ADMINISTRATOR']],
        23 => [['business_unit_id' => 1, 'role_name' => 'SUPER_ADMINISTRATOR']],
        24 => [['business_unit_id' => 2, 'role_name' => 'RECEPTIONIST']],
        25 => [['business_unit_id' => 1, 'role_name' => 'RECEPTIONIST']],
        26 => [['business_unit_id' => 3, 'role_name' => 'INVENTORY_MANAGER']],
        27 => [['business_unit_id' => 3, 'role_name' => 'RECEPTIONIST']],
        28 => [['business_unit_id' => 3, 'role_name' => 'RECEPTIONIST']],
        29 => [
            ['business_unit_id' => 1, 'role_name' => 'SUPER_ADMINISTRATOR'],
            ['business_unit_id' => 3, 'role_name' => 'RECEPTIONIST'],
        ],
        30 => [
            ['business_unit_id' => 3, 'role_name' => 'RECEPTIONIST'],
        ],
    ];

    $pdo->pets = [
        70 => ['pet_id' => 70, 'pet_name' => 'Mochi', 'species' => 'Dog', 'breed' => 'Shih Tzu'],
        71 => ['pet_id' => 71, 'pet_name' => 'Biscuit', 'species' => 'Dog', 'breed' => 'Poodle'],
    ];

    $pdo->appointments = [
        500 => ['appointment_id' => 500, 'business_unit_id' => 3, 'status_name' => 'In Progress'],
        501 => ['appointment_id' => 501, 'business_unit_id' => 3, 'status_name' => 'Confirmed'],
        502 => ['appointment_id' => 502, 'business_unit_id' => 3, 'status_name' => 'Cancelled'],
        503 => ['appointment_id' => 503, 'business_unit_id' => 3, 'status_name' => 'Rejected'],
        600 => ['appointment_id' => 600, 'business_unit_id' => 2, 'status_name' => 'Confirmed'],
    ];

    $pdo->appointmentPets = [
        50 => ['appointment_pet_id' => 50, 'appointment_id' => 500, 'pet_id' => 70],
        51 => ['appointment_pet_id' => 51, 'appointment_id' => 501, 'pet_id' => 71],
        52 => ['appointment_pet_id' => 52, 'appointment_id' => 502, 'pet_id' => 70],
        53 => ['appointment_pet_id' => 53, 'appointment_id' => 503, 'pet_id' => 70],
        60 => ['appointment_pet_id' => 60, 'appointment_id' => 600, 'pet_id' => 70],
    ];

    $pdo->services = [
        1 => ['service_id' => 1, 'service_name' => 'Bath & Blow Dry', 'service_category' => 'grooming', 'grooming_category' => 'Bathing & Brushing', 'estimated_duration_minutes' => 30],
        2 => ['service_id' => 2, 'service_name' => 'Full Grooming', 'service_category' => 'grooming', 'grooming_category' => 'Styling', 'estimated_duration_minutes' => 60],
        3 => ['service_id' => 3, 'service_name' => 'De-shedding Treatment', 'service_category' => 'grooming', 'grooming_category' => 'Specialized', 'estimated_duration_minutes' => 45],
        80 => ['service_id' => 80, 'service_name' => 'Rabies Vaccination', 'service_category' => 'medical', 'grooming_category' => null, 'estimated_duration_minutes' => 20],
    ];

    $pdo->performedServices = [
        1001 => ['performed_service_id' => 1001, 'appointment_pet_id' => 50, 'service_id' => 1, 'performed_status' => 'pending', 'performer_employee_id' => null, 'notes' => null, 'updated_at' => '2026-12-03 08:00:00'],
        1002 => ['performed_service_id' => 1002, 'appointment_pet_id' => 50, 'service_id' => 2, 'performed_status' => 'completed', 'performer_employee_id' => null, 'notes' => null, 'updated_at' => '2026-12-03 08:10:00'],
        1003 => ['performed_service_id' => 1003, 'appointment_pet_id' => 50, 'service_id' => 3, 'performed_status' => 'cancelled', 'performer_employee_id' => null, 'notes' => null, 'updated_at' => '2026-12-03 08:15:00'],
        1004 => ['performed_service_id' => 1004, 'appointment_pet_id' => 50, 'service_id' => 80, 'performed_status' => 'completed', 'performer_employee_id' => null, 'notes' => null, 'updated_at' => '2026-12-03 08:20:00'],
        1011 => ['performed_service_id' => 1011, 'appointment_pet_id' => 51, 'service_id' => 1, 'performed_status' => 'completed', 'performer_employee_id' => null, 'notes' => null, 'updated_at' => '2026-12-03 08:25:00'],
        1012 => ['performed_service_id' => 1012, 'appointment_pet_id' => 51, 'service_id' => 3, 'performed_status' => 'in_progress', 'performer_employee_id' => null, 'notes' => null, 'updated_at' => '2026-12-03 08:30:00'],
        1021 => ['performed_service_id' => 1021, 'appointment_pet_id' => 52, 'service_id' => 1, 'performed_status' => 'completed', 'performer_employee_id' => null, 'notes' => null, 'updated_at' => '2026-12-03 08:35:00'],
        1031 => ['performed_service_id' => 1031, 'appointment_pet_id' => 53, 'service_id' => 1, 'performed_status' => 'completed', 'performer_employee_id' => null, 'notes' => null, 'updated_at' => '2026-12-03 08:40:00'],
        1061 => ['performed_service_id' => 1061, 'appointment_pet_id' => 60, 'service_id' => 80, 'performed_status' => 'completed', 'performer_employee_id' => 204, 'notes' => null, 'updated_at' => '2026-12-03 08:45:00'],
    ];

    return $pdo;
}

echo "=== 1. Authorized Receptionist Corrections & Continued Worker Progression ===\n";

$pdo = buildCheckpoint4Pdo();
// First let Bather (uid=10, eid=100) complete service 1001 normally: pending -> in_progress -> completed
$w1 = GroomingWorkflowService::updateWorkerServiceProgress($pdo, 500, 1001, 'in_progress', 10, 100, 'Warm bath started');
$w2 = GroomingWorkflowService::updateWorkerServiceProgress($pdo, 500, 1001, 'completed', 10, 100, 'Blow dry finished');
check(
    'Baseline Salon Worker progression pending -> in_progress -> completed succeeds and records 1 participant + 2 worker logs',
    $w1['ok'] === true
        && $w2['ok'] === true
        && $pdo->performedServices[1001]['performed_status'] === 'completed'
        && count($pdo->participants) === 1
        && count($pdo->progressLogs) === 2
);

// 1a. Receptionist (uid=20, eid=200) corrects completed -> in_progress with mandatory reason
$c1 = GroomingWorkflowService::correctCompletedService(
    $pdo,
    500,
    1001,
    'in_progress',
    '  Coat still damp around ears; needs additional drying  ',
    20,
    200
);
check(
    'Authorized Receptionist correction completed -> in_progress succeeds with trimmed reason and exact metadata',
    $c1['ok'] === true
        && $c1['code'] === 200
        && $c1['previous_status'] === 'completed'
        && $c1['new_status'] === 'in_progress'
        && $c1['is_correction'] === true
        && $c1['correction_reason'] === 'Coat still damp around ears; needs additional drying'
        && $c1['actor_employee_id'] === 200
        && $c1['actor_position_snapshot'] === 'Receptionist'
        && $pdo->performedServices[1001]['performed_status'] === 'in_progress'
        && $pdo->performedServices[1001]['performer_employee_id'] === null
        && $pdo->appointments[500]['status_name'] === 'In Progress'
);
check(
    'Receptionist correction appends progress log (is_correction=1, actor & reason) and audit log WITHOUT adding participation',
    count($pdo->participants) === 1
        && !isset($pdo->participants['500:200'])
        && count($pdo->progressLogs) === 3
        && $pdo->progressLogs[2]['previous_status'] === 'completed'
        && $pdo->progressLogs[2]['new_status'] === 'in_progress'
        && $pdo->progressLogs[2]['actor_user_id'] === 20
        && $pdo->progressLogs[2]['actor_employee_id'] === 200
        && $pdo->progressLogs[2]['actor_position_snapshot'] === 'Receptionist'
        && $pdo->progressLogs[2]['is_correction'] === 1
        && $pdo->progressLogs[2]['correction_reason'] === 'Coat still damp around ears; needs additional drying'
        && count($pdo->auditLogs) === 3
        && $pdo->auditLogs[2]['params'][2] === 'grooming.service.progress_correction'
);
check(
    'Receptionist correction acquired FOR UPDATE locks on both appointment and performed_service',
    in_array('appointment:500:unit:3', $pdo->forUpdateLocks, true)
        && in_array('performed_service:1001:appt:500', $pdo->forUpdateLocks, true)
);

// 1b. Salon Worker (Master Stylist uid=12, eid=102) completes corrected service normally again
$w3 = GroomingWorkflowService::updateWorkerServiceProgress($pdo, 500, 1001, 'completed', 12, 102, 'Re-dried thoroughly');
check(
    'After correction to in_progress, eligible Salon Worker can complete service normally and is recorded as second distinct participant',
    $w3['ok'] === true
        && $pdo->performedServices[1001]['performed_status'] === 'completed'
        && count($pdo->participants) === 2
        && isset($pdo->participants['500:100'])
        && isset($pdo->participants['500:102'])
        && count($pdo->progressLogs) === 4
        && $pdo->progressLogs[3]['is_correction'] === 0
        && $pdo->progressLogs[3]['correction_reason'] === null
);

// 1c. Receptionist corrects completed -> pending (full restart)
$c2 = GroomingWorkflowService::correctCompletedService(
    $pdo,
    500,
    1002,
    'pending',
    'Marked completed on wrong pet profile',
    20,
    200
);
check(
    'Authorized Receptionist correction completed -> pending succeeds and records append-only correction log',
    $c2['ok'] === true
        && $c2['previous_status'] === 'completed'
        && $c2['new_status'] === 'pending'
        && $pdo->performedServices[1002]['performed_status'] === 'pending'
        && count($pdo->participants) === 2
        && $pdo->progressLogs[4]['is_correction'] === 1
        && $pdo->progressLogs[4]['correction_reason'] === 'Marked completed on wrong pet profile'
);
// Worker must still obey pending -> in_progress (cannot jump pending -> completed!)
$jumpAfterCorr = GroomingWorkflowService::updateWorkerServiceProgress($pdo, 500, 1002, 'completed', 12, 102);
check(
    'After correction to pending, Salon Worker still cannot skip in_progress (pending -> completed rejected 422)',
    $jumpAfterCorr['ok'] === false && $jumpAfterCorr['code'] === 422
);

// 1d. Exactly 500-char correction reason is accepted (boundary check)
$maxReason = str_repeat('R', 500);
$cMax = GroomingWorkflowService::correctCompletedService($pdo, 501, 1011, 'in_progress', $maxReason, 20, 200);
check(
    'Exactly 500-character correction reason is accepted',
    $cMax['ok'] === true && $cMax['correction_reason'] === $maxReason
);

echo "\n=== 2. Missing, Blank, and Invalid Correction Reasons ===\n";

$reasonPdo = buildCheckpoint4Pdo();
foreach ([
    'null (missing)' => null,
    'empty string' => '',
    'whitespace only' => "   \t\r\n  ",
    'NUL byte control char' => "Wrong\x00status",
    'bell control char' => "Bad\x07reason",
    'over 500 characters (501 chars)' => str_repeat('x', 501),
] as $label => $badReason) {
    $res = GroomingWorkflowService::correctCompletedService($reasonPdo, 500, 1002, 'in_progress', $badReason, 20, 200);
    check(
        "Correction with {$label} reason is rejected (422)",
        $res['ok'] === false && $res['code'] === 422
    );
}
check(
    'Zero mutations, progress logs, or audit logs written across all invalid reason attempts',
    $reasonPdo->performedServices[1002]['performed_status'] === 'completed'
        && count($reasonPdo->progressLogs) === 0
        && count($reasonPdo->auditLogs) === 0
);

echo "\n=== 3. Invalid Statuses, Cancelled Services, Appointments & Cross-Unit Items ===\n";

$invPdo = buildCheckpoint4Pdo();
$rCancel1 = GroomingWorkflowService::correctCompletedService($invPdo, 500, 1003, 'in_progress', 'Try reopen cancelled', 20, 200);
$rCancel2 = GroomingWorkflowService::correctCompletedService($invPdo, 500, 1003, 'pending', 'Try reopen cancelled to pending', 20, 200);
check(
    'Cancelled service cannot be reopened or corrected to in_progress or pending (422)',
    $rCancel1['ok'] === false && $rCancel1['code'] === 422
        && $rCancel2['ok'] === false && $rCancel2['code'] === 422
        && $invPdo->performedServices[1003]['performed_status'] === 'cancelled'
);

$rPending = GroomingWorkflowService::correctCompletedService($invPdo, 500, 1001, 'in_progress', 'Not completed yet', 20, 200);
$rInProg = GroomingWorkflowService::correctCompletedService($invPdo, 501, 1012, 'pending', 'Still in progress', 20, 200);
check(
    'Non-completed services (pending, in_progress) cannot be corrected by Receptionist (422)',
    $rPending['ok'] === false && $rPending['code'] === 422
        && $rInProg['ok'] === false && $rInProg['code'] === 422
);

$rBadTarget1 = GroomingWorkflowService::correctCompletedService($invPdo, 500, 1002, 'completed', 'Same status', 20, 200);
$rBadTarget2 = GroomingWorkflowService::correctCompletedService($invPdo, 500, 1002, 'cancelled', 'Cannot cancel via correction', 20, 200);
$rBadTarget3 = GroomingWorkflowService::correctCompletedService($invPdo, 500, 1002, 'done', 'Unknown status', 20, 200);
check(
    'Invalid target statuses (completed, cancelled, unknown) are rejected (422)',
    $rBadTarget1['ok'] === false && $rBadTarget1['code'] === 422
        && $rBadTarget2['ok'] === false && $rBadTarget2['code'] === 422
        && $rBadTarget3['ok'] === false && $rBadTarget3['code'] === 422
);

$rCancAppt = GroomingWorkflowService::correctCompletedService($invPdo, 502, 1021, 'in_progress', 'Cancelled appt', 20, 200);
$rRejAppt = GroomingWorkflowService::correctCompletedService($invPdo, 503, 1031, 'pending', 'Rejected appt', 20, 200);
check(
    'Cancelled and Rejected appointments reject service corrections (422)',
    $rCancAppt['ok'] === false && $rCancAppt['code'] === 422
        && $rRejAppt['ok'] === false && $rRejAppt['code'] === 422
);

$rMismatch = GroomingWorkflowService::correctCompletedService($invPdo, 500, 1011, 'in_progress', 'Wrong appointment', 20, 200);
$rVetAppt = GroomingWorkflowService::correctCompletedService($invPdo, 600, 1061, 'in_progress', 'Vet appointment', 20, 200);
$rNonGroomSvc = GroomingWorkflowService::correctCompletedService($invPdo, 500, 1004, 'in_progress', 'Medical item', 20, 200);
check(
    'Cross-appointment service (404), Veterinary appointment (404), and non-grooming service (403) are rejected',
    $rMismatch['ok'] === false && $rMismatch['code'] === 404
        && $rVetAppt['ok'] === false && $rVetAppt['code'] === 404
        && $rNonGroomSvc['ok'] === false && $rNonGroomSvc['code'] === 403
);
check(
    'Zero progress logs or audit logs created across all invalid correction attempts',
    count($invPdo->progressLogs) === 0 && count($invPdo->auditLogs) === 0
);

echo "\n=== 4. Authorization & Direct-Request Rejection (Workers, BM, Cross-Unit, Super Admin) ===\n";

$authPdo = buildCheckpoint4Pdo();
foreach ([
    'Salon Worker Bather' => [10, 100],
    'Salon Worker Stylist' => [11, 101],
    'Salon Worker Master Stylist' => [12, 102],
    'Grooming Business Manager' => [21, 201],
    'Grooming System Administrator' => [22, 202],
    'Grooming Inventory Manager' => [26, 206],
    'Super Admin without unit-3 RECEPTIONIST role' => [23, 203],
    'Super Admin (SUPER_ADMINISTRATOR role) WITH unit-3 RECEPTIONIST role & appointment.process' => [29, 209],
    'Super Admin (is_super_admin=1 flag) WITH unit-3 RECEPTIONIST role & appointment.process' => [30, 210],
    'Veterinary Clinic Receptionist (unit 2)' => [24, 204],
    'Pet Store Receptionist (unit 1)' => [25, 205],
    'Inactive Grooming Receptionist' => [27, 207],
    'Misconfigured Stylist holding RECEPTIONIST role' => [28, 208],
    'Mismatched Receptionist user_id / employee_id' => [20, 201],
] as $actorLabel => [$u, $e]) {
    $res = GroomingWorkflowService::correctCompletedService(
        $authPdo,
        500,
        1002,
        'in_progress',
        'Unauthorized correction attempt',
        $u,
        $e
    );
    check("{$actorLabel} rejected (403) from Receptionist corrections", $res['ok'] === false && $res['code'] === 403);
}
check(
    'Zero mutations, progress logs, or audit logs across all unauthorized correction attempts',
    $authPdo->performedServices[1002]['performed_status'] === 'completed'
        && count($authPdo->progressLogs) === 0
        && count($authPdo->auditLogs) === 0
);

// Also verify Business Manager is rejected from worker progress updates (direct request)
$bmWorkerRes = GroomingWorkflowService::updateWorkerServiceProgress($authPdo, 500, 1001, 'in_progress', 21, 201);
check(
    'Business Manager rejected (403) from direct Salon Worker progress update calls',
    $bmWorkerRes['ok'] === false && $bmWorkerRes['code'] === 403
);

echo "\n=== 5. Transaction Rollback, Concurrency Guard (409) & Nested Savepoint Isolation ===\n";

foreach ([
    'performed_service_progress_log' => 'progress-log insert failure',
    'audit_log' => 'audit_log insert failure',
] as $failSub => $desc) {
    $rbPdo = buildCheckpoint4Pdo();
    $rbPdo->failOnSqlSubstring = $failSub;
    $rbRes = GroomingWorkflowService::correctCompletedService($rbPdo, 500, 1002, 'in_progress', 'Rollback test', 20, 200);
    check(
        "Standalone correction rolls back completely on {$desc} (status remains completed, 0 logs, 0 audits)",
        $rbRes['ok'] === false
            && $rbRes['code'] === 500
            && str_contains((string)$rbRes['error'], 'Changes were rolled back.')
            && !$rbPdo->inTransaction()
            && $rbPdo->rollbackCount === 1
            && $rbPdo->performedServices[1002]['performed_status'] === 'completed'
            && count($rbPdo->progressLogs) === 0
            && count($rbPdo->auditLogs) === 0
    );
}

$concPdo = buildCheckpoint4Pdo();
$concPdo->simulateConcurrentStatusOnUpdate = 'in_progress';
$concRes = GroomingWorkflowService::correctCompletedService($concPdo, 500, 1002, 'pending', 'Concurrent test', 20, 200);
check(
    'Concurrent status change during correction returns 409, rolls back, and writes zero logs/audits',
    $concRes['ok'] === false
        && $concRes['code'] === 409
        && !$concPdo->inTransaction()
        && $concPdo->rollbackCount === 1
        && count($concPdo->progressLogs) === 0
        && count($concPdo->auditLogs) === 0
);

// Nested transaction savepoint rollback preserves caller's outer write and leaves outer tx active
$nestPdo = buildCheckpoint4Pdo();
$nestPdo->beginTransaction();
$nestPdo->performedServices[1001]['notes'] = 'Outer caller write preserved';
$nestPdo->failOnSqlSubstring = 'audit_log';
$nestRes = GroomingWorkflowService::correctCompletedService($nestPdo, 500, 1002, 'pending', 'Nested rollback test', 20, 200);
check(
    'Nested correction failure rolls back only to savepoint, preserves caller outer write, and keeps outer tx active',
    $nestRes['ok'] === false
        && $nestRes['code'] === 500
        && $nestPdo->inTransaction() === true
        && $nestPdo->commitCount === 0
        && $nestPdo->rollbackCount === 0
        && count($nestPdo->savepoints) === 0
        && $nestPdo->performedServices[1002]['performed_status'] === 'completed'
        && $nestPdo->performedServices[1001]['notes'] === 'Outer caller write preserved'
        && count($nestPdo->progressLogs) === 0
        && count($nestPdo->auditLogs) === 0
);

echo "\n=== 6. Read-Only Monitoring & Strict Business-Unit Isolation ===\n";

$mon = GroomingWorkflowService::loadAppointmentProgressMonitoring($pdo, 500, 3);
check(
    'loadAppointmentProgressMonitoring() returns performed services, combined worker+correction history, and Salon Worker participants only',
    count($mon['services']) === 3
        && $mon['summary']['total'] === 3
        && $mon['summary']['completed'] === 1
        && $mon['summary']['pending'] === 1
        && $mon['summary']['cancelled'] === 1
        && count($mon['progress_history']) === 5
        && $mon['progress_history'][0]['is_correction'] === false
        && $mon['progress_history'][0]['actor_name'] === 'Mia Santos'
        && $mon['progress_history'][2]['is_correction'] === true
        && $mon['progress_history'][2]['actor_name'] === 'Clara Reyes'
        && $mon['progress_history'][2]['actor_position_snapshot'] === 'Receptionist'
        && $mon['progress_history'][2]['correction_reason'] === 'Coat still damp around ears; needs additional drying'
        && count($mon['participants']) === 2
        && $mon['participants'][0]['participant_name'] === 'Mia Santos'
        && $mon['participants'][1]['participant_name'] === 'Owen Bennett'
);

$monUnit1 = GroomingWorkflowService::loadAppointmentProgressMonitoring($pdo, 500, 1);
$monUnit2 = GroomingWorkflowService::loadAppointmentProgressMonitoring($pdo, 500, 2);
$monVetAppt = GroomingWorkflowService::loadAppointmentProgressMonitoring($pdo, 600, 3);
check(
    'Business-unit isolation: non-Grooming unit requests (1, 2) and Veterinary appointment ID (600) return empty monitoring payloads',
    $monUnit1['services'] === [] && $monUnit1['progress_history'] === [] && $monUnit1['participants'] === []
        && $monUnit2['services'] === [] && $monUnit2['progress_history'] === [] && $monUnit2['participants'] === []
        && $monVetAppt['services'] === [] && $monVetAppt['progress_history'] === [] && $monVetAppt['participants'] === []
);

echo "\n=== 7. Routes, Controllers & Rendered UI Verification (Receptionist & Business Manager) ===\n";

$indexSrc = (string)file_get_contents(APP_ROOT . '/public/index.php');
$grCtrlSrc = (string)file_get_contents(APP_ROOT . '/app/Controllers/GroomingReceptionistController.php');
$mgrCtrlSrc = (string)file_get_contents(APP_ROOT . '/app/Controllers/ManagerController.php');
$staffCtrlSrc = (string)file_get_contents(APP_ROOT . '/app/Controllers/StaffController.php');

$extractMethod = static function (string $src, string $methodName): string {
    $pattern = '/(?:public|private|protected)\s+(?:static\s+)?function\s+' . preg_quote($methodName, '/') . '\([^)]*\)[^{]*\{(.*?)\n    \}/s';
    return preg_match($pattern, $src, $m) ? $m[1] : '';
};

$correctBody = $extractMethod($grCtrlSrc, 'correctServiceProgress');
$grApptsBody = $extractMethod($grCtrlSrc, 'appointments');

check(
    'POST /grooming/receptionist/appointments/{id}/services/correct route maps to GroomingReceptionistController::correctServiceProgress',
    str_contains($indexSrc, "\$r->post('/grooming/receptionist/appointments/{id}/services/correct', 'GroomingReceptionistController', 'correctServiceProgress');")
);
check(
    'GroomingReceptionistController::appointments() hides correction controls from Super Admin while keeping monitoring intact',
    str_contains($grApptsBody, '[$uid, $empId, $unitId, $isSuper] = $this->checkGroomingReceptionist();')
        && str_contains($grApptsBody, "'canCorrectServices' => !\$isSuper && GroomingWorkflowService::assertAuthorizedGroomingReceptionist(")
);
check(
    'GroomingReceptionistController::correctServiceProgress() enforces receptionist auth, rejects Super Admin, checks CSRF, delegates to GroomingWorkflowService, and renders 403 directly',
    str_contains($correctBody, '$this->checkGroomingReceptionist()')
        && str_contains($correctBody, 'if ($isSuper)')
        && str_contains($correctBody, 'CSRF::check()')
        && str_contains($correctBody, 'GroomingWorkflowService::correctCompletedService(')
        && str_contains($correctBody, '$this->forbidden($msg)')
        && !str_contains($correctBody, 'UPDATE performed_service')
);
check(
    'Business Manager has ZERO service-progress update or correction routes or controller mutations',
    !str_contains($indexSrc, '/manager/appointments/{id}/progress')
        && !str_contains($indexSrc, '/manager/appointments/{id}/services/correct')
        && !str_contains($mgrCtrlSrc, 'correctCompletedService(')
        && !str_contains($mgrCtrlSrc, 'updateWorkerServiceProgress(')
);
check(
    'StaffController::appointment() loads read-only progress monitoring and restricts canCorrectServices strictly to RECEPTIONIST',
    str_contains($staffCtrlSrc, 'GroomingWorkflowService::loadAppointmentProgressMonitoring(')
        && str_contains($staffCtrlSrc, "in_array('RECEPTIONIST', \$roles, true)")
        && str_contains($staffCtrlSrc, 'GroomingWorkflowService::assertAuthorizedGroomingReceptionist(')
);

// Render real PHP views in-memory to verify HTML output for Receptionist and Business Manager
$_SESSION['csrf'] = 'test_csrf_token_cp4';

$sampleAppt = [
    'appointment_id' => 500,
    'business_unit_id' => 3,
    'status_name' => 'In Progress',
    'badge_class' => 'warn',
    'color_class' => 'cal-status-yellow',
    'status_color_name' => 'yellow',
    'preferred_date' => '2026-12-03',
    'formatted_date' => 'Dec 3, 2026',
    'time_coverage' => '9:00 AM - 10:30 AM',
    'duration_minutes' => 90,
    'customer_name' => 'Jamie Rivera',
    'customer_display_name' => 'Jamie Rivera',
    'customer_phone' => '09171234567',
    'pet_summary' => 'Mochi (Shih Tzu)',
    'pets_summary' => 'Mochi (Shih Tzu)',
    'services_summary' => 'Bath & Blow Dry, Full Grooming, De-shedding Treatment',
    'assigned_employee' => 'Mia Santos (Bather), Owen Bennett (Master Stylist)',
    'notes' => '',
    'day_index' => 2,
    'top_px' => 60,
    'height_px' => 90,
    'overlap_col_index' => 0,
    'overlap_total_cols' => 1,
    'performed_services' => $mon['services'],
    'progress_history' => $mon['progress_history'],
    'participants' => $mon['participants'],
    'progress_summary' => $mon['summary'],
];

$renderView = static function (string $viewPath, array $vars): string {
    extract($vars, EXTR_SKIP);
    ob_start();
    require $viewPath;
    return (string)ob_get_clean();
};

$weekDaysFixture = [
    ['date' => '2026-12-03', 'day_short' => 'Thu', 'day_label' => 'Dec 3', 'day_num' => '3', 'month_short' => 'Dec', 'is_today' => true],
];

// 7a. Render Receptionist calendar view WITH authorized correction controls
$recHtmlAuth = $renderView(APP_ROOT . '/app/Views/grooming_receptionist/appointments.php', [
    'activeTab' => 'calendar',
    'requests' => [],
    'weekDays' => $weekDaysFixture,
    'startDateStr' => '2026-12-01',
    'rangeHeading' => 'Dec 1 – 7, 2026',
    'monthPickerValue' => '2026-12',
    'isCurrentWeek' => true,
    'prevWeekStart' => '2026-11-24',
    'nextWeekStart' => '2026-12-08',
    'todayWeekStart' => '2026-12-01',
    'gridStartHour' => 8,
    'gridEndHour' => 18,
    'gridHeightPx' => 600,
    'appointmentsByDate' => ['2026-12-03' => [$sampleAppt]],
    'allVisibleAppointments' => [$sampleAppt],
    'selectedApptId' => 500,
    'groomingServices' => [],
    'groomers' => [],
    'unitName' => 'Grooming Services',
    'canCorrectServices' => true,
]);
check(
    'Receptionist UI renders service statuses, progress history, actor attribution, correction reason, and exactly 1 correction form (only for completed service 1001)',
    str_contains($recHtmlAuth, 'Service Progress')
        && str_contains($recHtmlAuth, 'Progress History (5)')
        && str_contains($recHtmlAuth, 'Mia Santos')
        && str_contains($recHtmlAuth, 'Clara Reyes')
        && str_contains($recHtmlAuth, 'Coat still damp around ears; needs additional drying')
        && substr_count($recHtmlAuth, 'action="/grooming/receptionist/appointments/500/services/correct"') === 1
        && str_contains($recHtmlAuth, 'name="performed_service_id" value="1001"')
        && !str_contains($recHtmlAuth, 'name="performed_service_id" value="1002"')
        && !str_contains($recHtmlAuth, 'name="performed_service_id" value="1003"')
        && str_contains($recHtmlAuth, 'name="correction_reason"')
        && str_contains($recHtmlAuth, 'required')
        && str_contains($recHtmlAuth, 'test_csrf_token_cp4')
);

// 7b. Render Receptionist calendar view WITHOUT correction authorization (e.g. non-Receptionist viewer)
$recHtmlReadOnly = $renderView(APP_ROOT . '/app/Views/grooming_receptionist/appointments.php', [
    'activeTab' => 'calendar',
    'requests' => [],
    'weekDays' => $weekDaysFixture,
    'startDateStr' => '2026-12-01',
    'rangeHeading' => 'Dec 1 – 7, 2026',
    'monthPickerValue' => '2026-12',
    'isCurrentWeek' => true,
    'prevWeekStart' => '2026-11-24',
    'nextWeekStart' => '2026-12-08',
    'todayWeekStart' => '2026-12-01',
    'gridStartHour' => 8,
    'gridEndHour' => 18,
    'gridHeightPx' => 600,
    'appointmentsByDate' => ['2026-12-03' => [$sampleAppt]],
    'allVisibleAppointments' => [$sampleAppt],
    'selectedApptId' => 500,
    'groomingServices' => [],
    'groomers' => [],
    'unitName' => 'Grooming Services',
    'canCorrectServices' => false,
]);
check(
    'Receptionist UI hides all correction forms when canCorrectServices is false (e.g. Super Admin) while preserving full progress, participants, and history visibility',
    str_contains($recHtmlReadOnly, 'Service Progress')
        && str_contains($recHtmlReadOnly, 'Progress History (5)')
        && str_contains($recHtmlReadOnly, 'Mia Santos')
        && str_contains($recHtmlReadOnly, 'Clara Reyes')
        && str_contains($recHtmlReadOnly, 'Coat still damp around ears; needs additional drying')
        && !str_contains($recHtmlReadOnly, '/services/correct')
        && !str_contains($recHtmlReadOnly, 'name="correction_reason"')
);

// 7c. Render Business Manager calendar view (strictly read-only monitoring)
$mgrHtml = $renderView(APP_ROOT . '/app/Views/manager/appointments.php', [
    'activeTab' => 'appointments',
    'unitId' => 3,
    'unitName' => 'Grooming Services',
    'isSuper' => false,
    'allUnits' => [],
    'weekDays' => $weekDaysFixture,
    'startDateStr' => '2026-12-01',
    'endDateStr' => '2026-12-07',
    'prevWeekStart' => '2026-11-24',
    'nextWeekStart' => '2026-12-08',
    'todayWeekStart' => '2026-12-01',
    'isCurrentWeek' => true,
    'monthPickerValue' => '2026-12',
    'rangeHeading' => 'Dec 1 – 7, 2026',
    'gridStartHour' => 8,
    'gridEndHour' => 18,
    'gridHeightPx' => 600,
    'appointmentsByDate' => ['2026-12-03' => [$sampleAppt]],
    'allVisibleAppointments' => [$sampleAppt],
    'selectedApptId' => 500,
    'maxOverlapMinutes' => 15,
]);
check(
    'Business Manager UI renders read-only service progress, progress history, actor attribution, and Salon Worker participants with ZERO progress/correction actions',
    str_contains($mgrHtml, 'Service Progress (Read-Only)')
        && str_contains($mgrHtml, 'Progress History (5)')
        && str_contains($mgrHtml, 'Participating Salon Workers')
        && str_contains($mgrHtml, 'Mia Santos')
        && str_contains($mgrHtml, 'Owen Bennett')
        && str_contains($mgrHtml, 'Clara Reyes')
        && str_contains($mgrHtml, 'Coat still damp around ears; needs additional drying')
        && !str_contains($mgrHtml, '/services/correct')
        && !str_contains($mgrHtml, '/progress')
        && !str_contains($mgrHtml, 'correction_reason')
        && !str_contains($mgrHtml, '/reassign')
);

// 7d. Render Staff detail view for Receptionist vs Business Manager
$staffBaseVars = [
    'a' => [
        'appointment_id' => 500,
        'status_name' => 'In Progress',
        'created_at' => '2026-12-03 07:30:00',
        'first_name' => 'Jamie',
        'last_name' => 'Rivera',
        'email' => 'jamie@example.test',
        'phone' => '09171234567',
        'preferred_date' => '2026-12-03',
        'preferred_time' => '09:00:00',
        'notes' => '',
    ],
    'pets' => [['pet_name' => 'Mochi', 'species' => 'Dog', 'breed' => 'Shih Tzu', 'sex' => 'female', 'weight_kg' => 5, 'notes' => '']],
    'lines' => [['pet_name' => 'Mochi', 'service_name' => 'Bath & Blow Dry', 'estimated_duration_minutes' => 30, 'requested_price' => 450]],
    'next' => ['Completed', 'Cancelled'],
    'canManage' => true,
    'isSalonWorker' => false,
    'progressMonitoring' => $mon,
];
$staffRecHtml = $renderView(APP_ROOT . '/app/Views/staff/appointment.php', $staffBaseVars + ['canCorrectServices' => true]);
$staffBmHtml = $renderView(APP_ROOT . '/app/Views/staff/appointment.php', $staffBaseVars + ['canCorrectServices' => false]);
check(
    'Staff appointment detail view shows correction form ONLY to authorized Receptionist (never to Business Manager) while showing history to both',
    substr_count($staffRecHtml, 'action="/grooming/receptionist/appointments/500/services/correct"') === 1
        && str_contains($staffRecHtml, 'Coat still damp around ears; needs additional drying')
        && str_contains($staffBmHtml, 'Service Progress &amp; Salon Worker Participation')
        && str_contains($staffBmHtml, 'Coat still damp around ears; needs additional drying')
        && !str_contains($staffBmHtml, '/services/correct')
        && !str_contains($staffBmHtml, 'correction_reason')
        && !str_contains($staffBmHtml, '/staff/appointments/500/progress')
);

$dbProp = new ReflectionProperty(\App\Core\Database::class, 'pdo');
check(
    'Zero live MySQL database connections were opened during the entire Checkpoint 4 test suite',
    $dbProp->getValue() === null
);

echo "\nSUMMARY: {$passed} passed, {$failed} failed\n";
exit($failed > 0 ? 1 : 0);
