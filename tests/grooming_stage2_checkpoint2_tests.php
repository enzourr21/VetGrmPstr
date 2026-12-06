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
require_once APP_ROOT . '/app/Services/GroomingWorkflowService.php';
require_once APP_ROOT . '/app/Controllers/StaffController.php';

use App\Controllers\StaffController;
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

final class Checkpoint2FakePdo extends PDO
{
    public bool $txActive = false;
    public int $commits = 0;
    public int $rollbacks = 0;
    public bool $failOnProgressLogInsert = false;
    private ?array $txSnapshot = null;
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
    public array $users = [];
    public array $appointments = [];
    public array $pets = [];
    public array $services = [];
    public array $appointmentPets = [];
    public array $requestedServices = [];
    public array $performedServices = [];
    public array $employees = [];
    public array $participants = [];
    public array $progressLogs = [];
    public array $auditLogs = [];
    public array $executedSql = [];
    public int $nextPsId = 500;
    public int $nextLogId = 900;

    public function __construct() {}

    public function inTransaction(): bool { return $this->txActive; }
    public function beginTransaction(): bool
    {
        $this->txActive = true;
        $this->txSnapshot = [
            'appointments' => $this->appointments,
            'performedServices' => $this->performedServices,
            'progressLogs' => $this->progressLogs,
            'auditLogs' => $this->auditLogs,
            'participants' => $this->participants,
        ];
        return true;
    }
    public function commit(): bool
    {
        $this->txActive = false;
        $this->txSnapshot = null;
        $this->commits++;
        return true;
    }
    public function rollBack(): bool
    {
        $this->txActive = false;
        if ($this->txSnapshot !== null) {
            $this->appointments = $this->txSnapshot['appointments'];
            $this->performedServices = $this->txSnapshot['performedServices'];
            $this->progressLogs = $this->txSnapshot['progressLogs'];
            $this->auditLogs = $this->txSnapshot['auditLogs'];
            $this->participants = $this->txSnapshot['participants'];
            $this->txSnapshot = null;
        }
        $this->rollbacks++;
        return true;
    }
    public function exec(string $statement): int|false { return 0; }

    public function query(string $query, ?int $fetchMode = null, mixed ...$fetchModeArgs): PDOStatement|false
    {
        $stmt = $this->prepare($query);
        $stmt->execute([]);
        return $stmt;
    }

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
                    $expectedPrev = isset($params[1]) ? (string)$params[1] : null;
                    if (
                        isset($this->pdo->performedServices[$psId])
                        && in_array($this->pdo->performedServices[$psId]['performed_status'], ['pending', 'in_progress'], true)
                        && ($expectedPrev === null || $this->pdo->performedServices[$psId]['performed_status'] === $expectedPrev)
                    ) {
                        $this->pdo->performedServices[$psId]['performed_status'] = 'cancelled';
                        $this->affected = 1;
                    }
                    return true;
                }

                // 5. Insert performed_service_progress_log
                if (stripos($this->sql, 'INSERT INTO performed_service_progress_log') !== false) {
                    if ($this->pdo->failOnProgressLogInsert) {
                        throw new PDOException('Simulated performed_service_progress_log insert failure');
                    }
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

                // 6a. Whole-appointment service loader for GroomingWorkflowService::loadAppointmentServicesForEligibility() (performed_service)
                if (stripos($this->sql, 'SELECT ps.service_id, sv.service_name, sv.service_category') !== false) {
                    $apptId = (int)$params[0];
                    $apToPet = [];
                    foreach ($this->pdo->appointmentPets as $ap) {
                        if ((int)$ap['appointment_id'] === $apptId) {
                            $apToPet[(int)$ap['appointment_pet_id']] = (int)($ap['pet_id'] ?? 1);
                        }
                    }
                    foreach ($this->pdo->performedServices as $ps) {
                        $apId = (int)$ps['appointment_pet_id'];
                        if (!isset($apToPet[$apId])) {
                            continue;
                        }
                        if (($ps['performed_status'] ?? 'pending') === 'cancelled') {
                            continue;
                        }
                        $svcId = (int)$ps['service_id'];
                        $svc = $this->pdo->services[$svcId] ?? null;
                        if (!$svc) {
                            continue;
                        }
                        $petId = $apToPet[$apId];
                        $pet = $this->pdo->pets[$petId] ?? ['pet_id' => $petId, 'pet_name' => 'Pet #' . $petId, 'species' => 'Dog', 'breed' => 'Mixed', 'sex' => 'male', 'weight_kg' => 10, 'notes' => null];
                        $this->rows[] = [
                            'performed_service_id' => (int)$ps['performed_service_id'],
                            'service_id' => $svcId,
                            'service_name' => $svc['service_name'],
                            'service_category' => $svc['service_category'] ?? 'grooming',
                            'grooming_category' => $svc['grooming_category'] ?? null,
                            'estimated_duration_minutes' => (int)($svc['estimated_duration_minutes'] ?? 30),
                            'price' => (float)$ps['performed_price'],
                            'pet_id' => $petId,
                            'pet_name' => $pet['pet_name'],
                            'species' => $pet['species'],
                            'breed' => $pet['breed'],
                            'sex' => $pet['sex'],
                            'weight_kg' => $pet['weight_kg'],
                            'notes' => $pet['notes'],
                        ];
                    }
                    usort($this->rows, fn($a, $b) => [$a['pet_name'], $a['service_name'], $a['performed_service_id']] <=> [$b['pet_name'], $b['service_name'], $b['performed_service_id']]);
                    return true;
                }

                // 6b. Whole-appointment service loader fallback (requested_pet_service)
                if (stripos($this->sql, 'SELECT rps.service_id, sv.service_name, sv.service_category') !== false) {
                    $apptId = (int)$params[0];
                    $apToPet = [];
                    foreach ($this->pdo->appointmentPets as $ap) {
                        if ((int)$ap['appointment_id'] === $apptId) {
                            $apToPet[(int)$ap['appointment_pet_id']] = (int)($ap['pet_id'] ?? 1);
                        }
                    }
                    foreach ($this->pdo->requestedServices as $rps) {
                        $apId = (int)$rps['appointment_pet_id'];
                        if (!isset($apToPet[$apId])) {
                            continue;
                        }
                        if (($rps['request_status'] ?? 'pending') === 'declined') {
                            continue;
                        }
                        $svcId = (int)$rps['service_id'];
                        $svc = $this->pdo->services[$svcId] ?? null;
                        if (!$svc) {
                            continue;
                        }
                        $petId = $apToPet[$apId];
                        $pet = $this->pdo->pets[$petId] ?? ['pet_id' => $petId, 'pet_name' => 'Pet #' . $petId, 'species' => 'Dog', 'breed' => 'Mixed', 'sex' => 'male', 'weight_kg' => 10, 'notes' => null];
                        $this->rows[] = [
                            'requested_pet_service_id' => (int)($rps['requested_pet_service_id'] ?? 0),
                            'service_id' => $svcId,
                            'service_name' => $svc['service_name'],
                            'service_category' => $svc['service_category'] ?? 'grooming',
                            'grooming_category' => $svc['grooming_category'] ?? null,
                            'estimated_duration_minutes' => (int)($svc['estimated_duration_minutes'] ?? 30),
                            'price' => (float)($rps['requested_price'] ?? 0.0),
                            'pet_id' => $petId,
                            'pet_name' => $pet['pet_name'],
                            'species' => $pet['species'],
                            'breed' => $pet['breed'],
                            'sex' => $pet['sex'],
                            'weight_kg' => $pet['weight_kg'],
                            'notes' => $pet['notes'],
                        ];
                    }
                    usort($this->rows, fn($a, $b) => [$a['pet_name'], $a['service_name'], $a['requested_pet_service_id']] <=> [$b['pet_name'], $b['service_name'], $b['requested_pet_service_id']]);
                    return true;
                }

                // 6c. Read-only eligible performed_service loader for Salon Worker detail view
                if (stripos($this->sql, 'SELECT ps.performed_service_id, ps.service_id, ps.performed_status') !== false) {
                    $apptId = (int)$params[0];
                    $apToPet = [];
                    foreach ($this->pdo->appointmentPets as $ap) {
                        if ((int)$ap['appointment_id'] === $apptId) {
                            $apToPet[(int)$ap['appointment_pet_id']] = (int)($ap['pet_id'] ?? 1);
                        }
                    }
                    foreach ($this->pdo->performedServices as $ps) {
                        $apId = (int)$ps['appointment_pet_id'];
                        if (!isset($apToPet[$apId])) {
                            continue;
                        }
                        if (($ps['performed_status'] ?? 'pending') === 'cancelled') {
                            continue;
                        }
                        $svcId = (int)$ps['service_id'];
                        $svc = $this->pdo->services[$svcId] ?? null;
                        if (!$svc || ($svc['service_category'] ?? '') !== 'grooming') {
                            continue;
                        }
                        $petId = $apToPet[$apId];
                        $pet = $this->pdo->pets[$petId] ?? ['pet_id' => $petId, 'pet_name' => 'Pet #' . $petId, 'species' => 'Dog', 'breed' => 'Mixed', 'sex' => 'male', 'weight_kg' => 10, 'notes' => null];
                        $this->rows[] = [
                            'performed_service_id' => (int)$ps['performed_service_id'],
                            'service_id' => $svcId,
                            'performed_status' => (string)$ps['performed_status'],
                            'pet_id' => $petId,
                            'pet_name' => $pet['pet_name'],
                            'species' => $pet['species'],
                            'breed' => $pet['breed'],
                            'sex' => $pet['sex'],
                            'weight_kg' => $pet['weight_kg'],
                            'notes' => $pet['notes'],
                            'service_name' => $svc['service_name'],
                            'grooming_category' => $svc['grooming_category'],
                            'estimated_duration_minutes' => (int)($svc['estimated_duration_minutes'] ?? 30),
                            'requested_price' => (float)$ps['performed_price'],
                        ];
                    }
                    usort($this->rows, fn($a, $b) => [$a['pet_name'], $a['service_name'], $a['performed_service_id']] <=> [$b['pet_name'], $b['service_name'], $b['performed_service_id']]);
                    return true;
                }

                // 7. GroomingWorkflowService::hasAppointmentWorkflowColumns() check
                if (stripos($this->sql, 'FROM information_schema.COLUMNS') !== false && stripos($this->sql, 'confirmed_at') !== false) {
                    $this->rows[] = ['cnt' => 4];
                    return true;
                }

                // 8. assertAuthorizedSalonWorker() primary unit-3 SALON_WORKER lookup
                if (stripos($this->sql, 'FROM user_account ua') !== false && stripos($this->sql, 'e.business_unit_id = ?') !== false && stripos($this->sql, 'bu.business_unit_status') !== false) {
                    $unitId = (int)$params[0];
                    $uid = (int)$params[1];
                    $u = $this->pdo->users[$uid] ?? null;
                    if ($u && ($u['account_status'] ?? 'active') === 'active' && in_array('SALON_WORKER', $u['roles'] ?? [], true)) {
                        foreach ($this->pdo->employees as $emp) {
                            if ((int)$emp['user_account_id'] === $uid && (int)$emp['business_unit_id'] === $unitId && ($emp['employee_status'] ?? 'active') === 'active') {
                                $this->rows[] = [
                                    'user_account_id' => $uid,
                                    'employee_id' => (int)$emp['employee_id'],
                                    'position' => (string)$emp['position'],
                                    'role_name' => 'SALON_WORKER',
                                ];
                                break;
                            }
                        }
                    }
                    return true;
                }

                // 9. assertAuthorizedSalonWorker() Super Administrator fallback lookup
                if (stripos($this->sql, 'FROM user_account ua') !== false && stripos($this->sql, 'employee_business_unit_id') !== false) {
                    $uid = (int)$params[0];
                    $u = $this->pdo->users[$uid] ?? null;
                    if ($u && ($u['account_status'] ?? 'active') === 'active' && (!empty($u['is_super_admin']) || in_array('SUPER_ADMINISTRATOR', $u['roles'] ?? [], true))) {
                        $empMatch = null;
                        foreach ($this->pdo->employees as $emp) {
                            if ((int)$emp['user_account_id'] === $uid && ($emp['employee_status'] ?? 'active') === 'active') {
                                $empMatch = $emp;
                                break;
                            }
                        }
                        $this->rows[] = [
                            'user_account_id' => $uid,
                            'is_super_admin' => !empty($u['is_super_admin']) ? 1 : 0,
                            'employee_id' => $empMatch ? (int)$empMatch['employee_id'] : null,
                            'employee_business_unit_id' => $empMatch ? (int)$empMatch['business_unit_id'] : null,
                            'role_name' => in_array('SUPER_ADMINISTRATOR', $u['roles'] ?? [], true) ? 'SUPER_ADMINISTRATOR' : null,
                        ];
                    }
                    return true;
                }

                // 10. assertAuthorizedGroomingCanceller() Receptionist / Business Manager / Super Admin lookup
                if (stripos($this->sql, 'FROM user_account ua') !== false && stripos($this->sql, "IN ('RECEPTIONIST', 'BUSINESS_MANAGER')") !== false) {
                    $unitId = (int)$params[0];
                    $uid = (int)$params[2];
                    $u = $this->pdo->users[$uid] ?? null;
                    if ($u && ($u['account_status'] ?? 'active') === 'active') {
                        $empMatch = null;
                        foreach ($this->pdo->employees as $emp) {
                            if ((int)$emp['user_account_id'] === $uid && (int)$emp['business_unit_id'] === $unitId && ($emp['employee_status'] ?? 'active') === 'active') {
                                $empMatch = $emp;
                                break;
                            }
                        }
                        $roles = $u['roles'] ?? [];
                        $isSuper = !empty($u['is_super_admin']) || in_array('SUPER_ADMINISTRATOR', $roles, true);
                        $matchedRole = null;
                        if ($isSuper) {
                            $matchedRole = 'SUPER_ADMINISTRATOR';
                        } elseif ($empMatch !== null && in_array('BUSINESS_MANAGER', $roles, true)) {
                            $matchedRole = 'BUSINESS_MANAGER';
                        } elseif ($empMatch !== null && in_array('RECEPTIONIST', $roles, true)) {
                            $matchedRole = 'RECEPTIONIST';
                        }
                        if ($matchedRole !== null) {
                            $this->rows[] = [
                                'user_account_id' => $uid,
                                'is_super_admin' => !empty($u['is_super_admin']) ? 1 : 0,
                                'employee_id' => $empMatch ? (int)$empMatch['employee_id'] : null,
                                'position' => $empMatch ? (string)$empMatch['position'] : null,
                                'role_name' => $matchedRole,
                            ];
                        }
                    }
                    return true;
                }

                // 11. Lock appointment FOR UPDATE in cancelGroomingAppointment()
                if (stripos($this->sql, 'FROM appointment a') !== false && stripos($this->sql, 'JOIN appointment_status st') !== false && stripos($this->sql, 'FOR UPDATE') !== false) {
                    $aid = (int)$params[0];
                    $uid = (int)$params[1];
                    $a = $this->pdo->appointments[$aid] ?? null;
                    if ($a && (int)$a['business_unit_id'] === $uid) {
                        $a['status_name'] = $this->pdo->statuses[(int)$a['appointment_status_id']] ?? '';
                        $this->rows[] = $a;
                    }
                    return true;
                }

                // 12. Lookup Cancelled appointment_status_id
                if (stripos($this->sql, 'FROM appointment_status') !== false && stripos($this->sql, "'Cancelled'") !== false) {
                    $this->rows[] = ['appointment_status_id' => 6];
                    return true;
                }

                // 13. Optimistic UPDATE appointment to Cancelled
                if (stripos($this->sql, 'UPDATE appointment') !== false && stripos($this->sql, 'cancellation_reason = ?') !== false) {
                    $newStId = (int)$params[0];
                    $reason = (string)$params[1];
                    $actorUid = (int)$params[2];
                    $actorEmpId = $params[3] !== null ? (int)$params[3] : null;
                    $cancelAt = (string)$params[4];
                    $notes = (string)$params[5];
                    $aid = (int)$params[6];
                    $unitId = (int)$params[7];
                    $curStId = (int)$params[8];
                    $a = $this->pdo->appointments[$aid] ?? null;
                    if ($a && (int)$a['business_unit_id'] === $unitId && (int)$a['appointment_status_id'] === $curStId) {
                        $this->pdo->appointments[$aid]['appointment_status_id'] = $newStId;
                        $this->pdo->appointments[$aid]['cancellation_reason'] = $reason;
                        $this->pdo->appointments[$aid]['cancelled_by_user_id'] = $actorUid;
                        $this->pdo->appointments[$aid]['cancelled_by_employee_id'] = $actorEmpId;
                        $this->pdo->appointments[$aid]['cancelled_at'] = $cancelAt;
                        $this->pdo->appointments[$aid]['notes'] = $notes;
                        $this->affected = 1;
                    }
                    return true;
                }

                // 14. Insert audit_log
                if (stripos($this->sql, 'INSERT INTO audit_log') !== false) {
                    $this->pdo->auditLogs[] = $params;
                    $this->affected = 1;
                    return true;
                }

                // 15. Track any accidental appointment_grooming_participant write
                if (stripos($this->sql, 'INSERT INTO appointment_grooming_participant') !== false) {
                    $this->pdo->participants[] = $params;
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
$workflowSrc = (string)file_get_contents(APP_ROOT . '/app/Services/GroomingWorkflowService.php');
$routesSrc = (string)file_get_contents(APP_ROOT . '/public/index.php');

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

$confirmWorkflowBody = $extractMethod($workflowSrc, 'confirmGroomingAppointment');
check(
    'GroomingReceptionistController::acceptRequest() removes auto-assignment and delegates to GroomingWorkflowService::confirmGroomingAppointment() (which seeds missing performed_service rows)',
    $acceptBody !== ''
        && !str_contains($acceptBody, 'findQualifiedEmployeeForServices')
        && !str_contains($acceptBody, 'SET ps.performer_employee_id')
        && str_contains($acceptBody, 'GroomingWorkflowService::confirmGroomingAppointment(')
        && str_contains($confirmWorkflowBody, 'StaffController::seedMissingGroomingPerformedServices(')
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
        && str_contains($mgrReassignBody, 'VeterinarianClinicalService::validateActiveVetClinician(')
        && str_contains($mgrReassignBody, 'VeterinarianClinicalService::seedAndAssignVetPerformedServices(')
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

echo "\n=== 4. Eligibility-Based Salon Worker Discovery, Detail Access, Service Hiding & Retired Endpoints ===\n";

// 4a. Approved position-to-service eligibility matrix & stable Full Grooming ID (NO substring matching)
check(
    'Bather is eligible for Bathing & Brushing (1), Wellness (4), and Specialized (3, 5), and denied Styling (12), Full Grooming (2), NULL (99), and unknown category (98)',
    StaffController::isPositionEligibleForGroomingService('Bather', 1, 'Bathing & Brushing') === true
        && StaffController::isPositionEligibleForGroomingService('Bather', 4, 'Wellness') === true
        && StaffController::isPositionEligibleForGroomingService('Bather', 3, 'Specialized') === true
        && StaffController::isPositionEligibleForGroomingService('Bather', 5, 'Specialized') === true
        && StaffController::isPositionEligibleForGroomingService('Bather', 12, 'Styling') === false
        && StaffController::isPositionEligibleForGroomingService('Bather', 2, 'Styling') === false
        && StaffController::isPositionEligibleForGroomingService('Bather', 2, null) === false
        && StaffController::isPositionEligibleForGroomingService('Bather', 99, null) === false
        && StaffController::isPositionEligibleForGroomingService('Bather', 98, 'Unknown Category') === false
);
check(
    'Stylist is eligible for custom Styling (12) and Specialized (3, 5), and denied Full Grooming (service_id=2), Bathing & Brushing (1), Wellness (4), NULL (99), and unknown category (98)',
    StaffController::isPositionEligibleForGroomingService('Stylist', 12, 'Styling') === true
        && StaffController::isPositionEligibleForGroomingService('Stylist', 3, 'Specialized') === true
        && StaffController::isPositionEligibleForGroomingService('Stylist', 5, 'Specialized') === true
        && StaffController::isPositionEligibleForGroomingService('Stylist', 2, 'Styling') === false
        && StaffController::isPositionEligibleForGroomingService('Stylist', 2, null) === false
        && StaffController::isPositionEligibleForGroomingService('Stylist', 1, 'Bathing & Brushing') === false
        && StaffController::isPositionEligibleForGroomingService('Stylist', 4, 'Wellness') === false
        && StaffController::isPositionEligibleForGroomingService('Stylist', 99, null) === false
        && StaffController::isPositionEligibleForGroomingService('Stylist', 98, 'Unknown Category') === false
);
check(
    'Master Stylist is eligible for all 4 recognized categories and Full Grooming ID 2, and denied NULL or unknown category (including ID 2 with NULL/unknown category)',
    StaffController::isPositionEligibleForGroomingService('Master Stylist', 2, 'Styling') === true
        && StaffController::isPositionEligibleForGroomingService('Master Stylist', 1, 'Bathing & Brushing') === true
        && StaffController::isPositionEligibleForGroomingService('Master Stylist', 12, 'Styling') === true
        && StaffController::isPositionEligibleForGroomingService('Master Stylist', 4, 'Wellness') === true
        && StaffController::isPositionEligibleForGroomingService('Master Stylist', 3, 'Specialized') === true
        && StaffController::isPositionEligibleForGroomingService('Master Stylist', 5, 'Specialized') === true
        && StaffController::isPositionEligibleForGroomingService('Master Stylist', 2, null) === false
        && StaffController::isPositionEligibleForGroomingService('Master Stylist', 2, 'Unknown Category') === false
        && StaffController::isPositionEligibleForGroomingService('Master Stylist', 99, null) === false
        && StaffController::isPositionEligibleForGroomingService('Master Stylist', 98, 'Unknown Category') === false
);
check(
    'Unknown / non-worker positions are denied by default',
    StaffController::isPositionEligibleForGroomingService('Receptionist', 1, 'Bathing & Brushing') === false
        && StaffController::isPositionEligibleForGroomingService('Unknown Position', 3, 'Specialized') === false
        && StaffController::isPositionEligibleForGroomingService('', 4, 'Wellness') === false
);

// 4b. Discovery query (no appointment_grooming_participant gate, no performer_employee_id, no LIKE substring matching)
[$allSql, $allArgs] = StaffController::buildAppointmentsListQuery(3, true, '', '');
[$batherSql, $batherArgs] = StaffController::buildAppointmentsListQuery(3, false, 'Bather', '');
[$stylistSql, $stylistArgs] = StaffController::buildAppointmentsListQuery(3, false, 'Stylist', 'In Progress');
[$masterSql, $masterArgs] = StaffController::buildAppointmentsListQuery(3, false, 'Master Stylist', '');
[$unknownPosSql, $unknownPosArgs] = StaffController::buildAppointmentsListQuery(3, false, 'Unknown Position', '');

check(
    'All-access list query (Receptionist/BM/Super Admin) retains unfiltered Grooming visibility',
    !str_contains($allSql, 'appointment_grooming_participant')
        && !str_contains($allSql, 'performer_employee_id')
        && !str_contains($allSql, "IN ('Pending', 'In Progress')")
        && $allArgs === [3]
);
check(
    'Bather discovery query enforces scheduled Pending/In Progress whole-appointment eligibility for Bathing & Brushing, Wellness, and Specialized (excluding Full Grooming ID 2) with zero participation/performer/substring logic',
    str_contains($batherSql, "st.status_name IN ('Pending', 'In Progress')")
        && str_contains($batherSql, "(st.status_name = 'In Progress' OR a.appointment_begin IS NOT NULL)")
        && str_contains($batherSql, 'NOT EXISTS')
        && str_contains($batherSql, "sv_ps.service_id <> ? AND sv_ps.grooming_category IN ('Bathing & Brushing', 'Wellness', 'Specialized')")
        && str_contains($batherSql, "sv_rps.service_id <> ? AND sv_rps.grooming_category IN ('Bathing & Brushing', 'Wellness', 'Specialized')")
        && !str_contains($batherSql, 'appointment_grooming_participant')
        && !str_contains($batherSql, 'performer_employee_id')
        && !str_contains($batherSql, 'LIKE')
        && $batherArgs === [3, 2, 2]
);
check(
    'Stylist discovery query enforces scheduled Pending/In Progress whole-appointment eligibility for Styling and Specialized (excluding Full Grooming ID 2 and Wellness)',
    str_contains($stylistSql, "st.status_name IN ('Pending', 'In Progress')")
        && str_contains($stylistSql, "(st.status_name = 'In Progress' OR a.appointment_begin IS NOT NULL)")
        && str_contains($stylistSql, 'NOT EXISTS')
        && str_contains($stylistSql, "sv_ps.service_id <> ? AND sv_ps.grooming_category IN ('Styling', 'Specialized')")
        && str_contains($stylistSql, "sv_rps.service_id <> ? AND sv_rps.grooming_category IN ('Styling', 'Specialized')")
        && !str_contains($stylistSql, 'Wellness')
        && !str_contains($stylistSql, 'appointment_grooming_participant')
        && $stylistArgs === [3, 2, 2, 'In Progress']
);
check(
    'Master Stylist discovery query enforces scheduled Pending/In Progress whole-appointment eligibility requiring the 4 recognized categories (never bypassing NULL/unknown category for ID 2)',
    str_contains($masterSql, "st.status_name IN ('Pending', 'In Progress')")
        && str_contains($masterSql, "(st.status_name = 'In Progress' OR a.appointment_begin IS NOT NULL)")
        && str_contains($masterSql, 'NOT EXISTS')
        && str_contains($masterSql, "sv_ps.grooming_category IN ('Bathing & Brushing', 'Styling', 'Wellness', 'Specialized')")
        && str_contains($masterSql, "sv_rps.grooming_category IN ('Bathing & Brushing', 'Styling', 'Wellness', 'Specialized')")
        && !str_contains($masterSql, 'sv_ps.service_id = ?')
        && !str_contains($masterSql, 'appointment_grooming_participant')
        && $masterArgs === [3]
);
check(
    'Unknown position discovery query denies all appointments (1 = 0)',
    str_contains($unknownPosSql, '1 = 0') && $unknownPosArgs === [3]
);

// 4c. Direct detail authorization, ineligible service hiding, and strictly read-only viewing (zero participation created)
$viewPdo = new Checkpoint2FakePdo();
$viewPdo->pets = [
    1 => ['pet_id' => 1, 'pet_name' => 'Milo', 'species' => 'Dog', 'breed' => 'Poodle', 'sex' => 'male', 'weight_kg' => 6.5, 'notes' => null],
    2 => ['pet_id' => 2, 'pet_name' => 'Luna', 'species' => 'Cat', 'breed' => 'Persian', 'sex' => 'female', 'weight_kg' => 4.2, 'notes' => null],
];
$viewPdo->services = [
    1 => ['service_id' => 1, 'service_name' => 'Basic Bath & Dry', 'service_category' => 'grooming', 'grooming_category' => 'Bathing & Brushing', 'estimated_duration_minutes' => 45],
    2 => ['service_id' => 2, 'service_name' => 'Deluxe Spa Package', 'service_category' => 'grooming', 'grooming_category' => 'Styling', 'estimated_duration_minutes' => 90], // Renamed to prove ID-based (not name-substring) Full Grooming exception
    3 => ['service_id' => 3, 'service_name' => 'Nail Trim', 'service_category' => 'grooming', 'grooming_category' => 'Specialized', 'estimated_duration_minutes' => 15],
    4 => ['service_id' => 4, 'service_name' => 'Teeth Brushing', 'service_category' => 'grooming', 'grooming_category' => 'Wellness', 'estimated_duration_minutes' => 15],
    12 => ['service_id' => 12, 'service_name' => 'Full Grooming Custom Scissor Trim', 'service_category' => 'grooming', 'grooming_category' => 'Styling', 'estimated_duration_minutes' => 60], // Contains 'Full Grooming' text to prove NO substring exception
    98 => ['service_id' => 98, 'service_name' => 'Unrecognized Cat Service', 'service_category' => 'grooming', 'grooming_category' => 'Unknown Category', 'estimated_duration_minutes' => 20],
    99 => ['service_id' => 99, 'service_name' => 'Uncategorized Add-on', 'service_category' => 'grooming', 'grooming_category' => null, 'estimated_duration_minutes' => 20],
];
$viewPdo->appointmentPets = [
    // Appt 700: Mixed services (Bath 1, Full Grooming ID 2 renamed, Nail Trim 3 Specialized, Teeth Brushing 4 Wellness, Custom Styling 12 named 'Full Grooming...', Unknown Cat 98, NULL Cat 99, Cancelled Bath)
    ['appointment_pet_id' => 70, 'appointment_id' => 700, 'pet_id' => 1],
    ['appointment_pet_id' => 71, 'appointment_id' => 700, 'pet_id' => 2],
    // Appt 701: Only Full Grooming (ID 2) -> Master Stylist only
    ['appointment_pet_id' => 72, 'appointment_id' => 701, 'pet_id' => 1],
    // Appt 702: Only Wellness (ID 4) -> Bather & Master Stylist only (Stylist denied)
    ['appointment_pet_id' => 73, 'appointment_id' => 702, 'pet_id' => 2],
    // Appt 703: Only NULL & Unknown category services -> denied to ALL positions
    ['appointment_pet_id' => 74, 'appointment_id' => 703, 'pet_id' => 1],
    // Appt 704: Multi-service Bather-eligible (Bath 1, Specialized 3, Wellness 4) + cancelled Styling 12 -> Bather & Master Stylist allowed, Stylist denied
    ['appointment_pet_id' => 75, 'appointment_id' => 704, 'pet_id' => 1],
    ['appointment_pet_id' => 76, 'appointment_id' => 704, 'pet_id' => 2],
    // Appt 705: Multi-service Stylist-eligible (Specialized 3 + custom Styling 12 named 'Full Grooming...') -> Stylist & Master Stylist allowed, Bather denied
    ['appointment_pet_id' => 77, 'appointment_id' => 705, 'pet_id' => 1],
    ['appointment_pet_id' => 78, 'appointment_id' => 705, 'pet_id' => 2],
];
$viewPdo->performedServices = [
    7001 => ['performed_service_id' => 7001, 'appointment_pet_id' => 70, 'service_id' => 1, 'performed_price' => 25.00, 'performed_status' => 'pending', 'performer_employee_id' => null],
    7002 => ['performed_service_id' => 7002, 'appointment_pet_id' => 70, 'service_id' => 2, 'performed_price' => 55.00, 'performed_status' => 'pending', 'performer_employee_id' => null],
    7003 => ['performed_service_id' => 7003, 'appointment_pet_id' => 70, 'service_id' => 3, 'performed_price' => 8.00, 'performed_status' => 'in_progress', 'performer_employee_id' => null],
    7004 => ['performed_service_id' => 7004, 'appointment_pet_id' => 71, 'service_id' => 4, 'performed_price' => 10.00, 'performed_status' => 'pending', 'performer_employee_id' => null],
    7005 => ['performed_service_id' => 7005, 'appointment_pet_id' => 71, 'service_id' => 12, 'performed_price' => 45.00, 'performed_status' => 'pending', 'performer_employee_id' => null],
    7006 => ['performed_service_id' => 7006, 'appointment_pet_id' => 71, 'service_id' => 99, 'performed_price' => 15.00, 'performed_status' => 'pending', 'performer_employee_id' => null],
    7007 => ['performed_service_id' => 7007, 'appointment_pet_id' => 71, 'service_id' => 1, 'performed_price' => 25.00, 'performed_status' => 'cancelled', 'performer_employee_id' => null],
    7008 => ['performed_service_id' => 7008, 'appointment_pet_id' => 71, 'service_id' => 98, 'performed_price' => 15.00, 'performed_status' => 'pending', 'performer_employee_id' => null],
    // Appt 701: Full Grooming ID 2 only
    7011 => ['performed_service_id' => 7011, 'appointment_pet_id' => 72, 'service_id' => 2, 'performed_price' => 55.00, 'performed_status' => 'pending', 'performer_employee_id' => null],
    // Appt 702: Wellness ID 4 only
    7021 => ['performed_service_id' => 7021, 'appointment_pet_id' => 73, 'service_id' => 4, 'performed_price' => 10.00, 'performed_status' => 'pending', 'performer_employee_id' => null],
    // Appt 703: NULL & Unknown categories only
    7031 => ['performed_service_id' => 7031, 'appointment_pet_id' => 74, 'service_id' => 99, 'performed_price' => 15.00, 'performed_status' => 'pending', 'performer_employee_id' => null],
    7032 => ['performed_service_id' => 7032, 'appointment_pet_id' => 74, 'service_id' => 98, 'performed_price' => 15.00, 'performed_status' => 'pending', 'performer_employee_id' => null],
    // Appt 704: Bather-eligible multi-service + cancelled Styling 12
    7041 => ['performed_service_id' => 7041, 'appointment_pet_id' => 75, 'service_id' => 1, 'performed_price' => 25.00, 'performed_status' => 'pending', 'performer_employee_id' => null],
    7042 => ['performed_service_id' => 7042, 'appointment_pet_id' => 75, 'service_id' => 3, 'performed_price' => 8.00, 'performed_status' => 'in_progress', 'performer_employee_id' => null],
    7043 => ['performed_service_id' => 7043, 'appointment_pet_id' => 76, 'service_id' => 4, 'performed_price' => 10.00, 'performed_status' => 'pending', 'performer_employee_id' => null],
    7044 => ['performed_service_id' => 7044, 'appointment_pet_id' => 76, 'service_id' => 12, 'performed_price' => 45.00, 'performed_status' => 'cancelled', 'performer_employee_id' => null],
    // Appt 705: Stylist-eligible multi-service (Specialized 3 + custom Styling 12 named 'Full Grooming...')
    7051 => ['performed_service_id' => 7051, 'appointment_pet_id' => 77, 'service_id' => 3, 'performed_price' => 8.00, 'performed_status' => 'in_progress', 'performer_employee_id' => null],
    7052 => ['performed_service_id' => 7052, 'appointment_pet_id' => 78, 'service_id' => 12, 'performed_price' => 45.00, 'performed_status' => 'pending', 'performer_employee_id' => null],
];
// Zero prior participation rows!
$viewPdo->participants = [];
$sqlStart = count($viewPdo->executedSql);

// Appt 700 contains NULL (99) and Unknown (98) categories alongside mixed services -> whole-appointment eligibility DENIES all positions
$batherMixed700 = StaffController::resolveWorkerAppointmentDetailView($viewPdo, 700, 'Pending', 'Bather', true);
$stylistMixed700 = StaffController::resolveWorkerAppointmentDetailView($viewPdo, 700, 'In Progress', 'Stylist', true);
$masterMixed700 = StaffController::resolveWorkerAppointmentDetailView($viewPdo, 700, 'Pending', 'Master Stylist', true);
check(
    'Whole-appointment eligibility DENIES Bather, Stylist, and Master Stylist on mixed appt #700 containing NULL/unknown/ineligible categories',
    $batherMixed700['allowed'] === false
        && $batherMixed700['lines'] === []
        && $stylistMixed700['allowed'] === false
        && $stylistMixed700['lines'] === []
        && $masterMixed700['allowed'] === false
        && $masterMixed700['lines'] === []
);

// Appt 704: Bather-eligible multi-service (Bath 1, Specialized 3, Wellness 4) + cancelled Styling 12
$batherDetail = StaffController::resolveWorkerAppointmentDetailView($viewPdo, 704, 'Pending', 'Bather', true);
$batherSvcIds = array_column($batherDetail['lines'], 'service_id');
sort($batherSvcIds);
$stylistDenied704 = StaffController::resolveWorkerAppointmentDetailView($viewPdo, 704, 'Pending', 'Stylist', true);
$masterDetail704 = StaffController::resolveWorkerAppointmentDetailView($viewPdo, 704, 'In Progress', 'Master Stylist', true);
check(
    'Bather with ZERO prior participation accesses scheduled Pending appt #704 (Bath 1, Specialized 3, Wellness 4; cancelled Styling 12 excluded), Master Stylist allowed, Stylist denied',
    $batherDetail['allowed'] === true
        && $batherSvcIds === [1, 3, 4]
        && $masterDetail704['allowed'] === true
        && count($masterDetail704['lines']) === 3
        && $stylistDenied704['allowed'] === false
        && $stylistDenied704['lines'] === [],
    'Actual Bather service IDs: ' . implode(',', $batherSvcIds)
);

// Appt 705: Stylist-eligible multi-service (Specialized 3 + custom Styling 12 named 'Full Grooming...')
$stylistDetail = StaffController::resolveWorkerAppointmentDetailView($viewPdo, 705, 'In Progress', 'Stylist', true);
$stylistSvcIds = array_column($stylistDetail['lines'], 'service_id');
sort($stylistSvcIds);
$batherDenied705 = StaffController::resolveWorkerAppointmentDetailView($viewPdo, 705, 'In Progress', 'Bather', true);
$masterDetail705 = StaffController::resolveWorkerAppointmentDetailView($viewPdo, 705, 'In Progress', 'Master Stylist', true);
check(
    'Stylist with ZERO prior participation accesses In Progress appt #705 (Specialized 3 + custom Styling 12 named Full Grooming), Master Stylist allowed, Bather denied',
    $stylistDetail['allowed'] === true
        && $stylistSvcIds === [3, 12]
        && $masterDetail705['allowed'] === true
        && $batherDenied705['allowed'] === false
        && $batherDenied705['lines'] === [],
    'Actual Stylist service IDs: ' . implode(',', $stylistSvcIds)
);

// Appt 701: Full Grooming ID 2 only -> Master Stylist only
$batherDenied701 = StaffController::resolveWorkerAppointmentDetailView($viewPdo, 701, 'Pending', 'Bather', true);
$stylistDenied701 = StaffController::resolveWorkerAppointmentDetailView($viewPdo, 701, 'In Progress', 'Stylist', true);
$masterAllowed701 = StaffController::resolveWorkerAppointmentDetailView($viewPdo, 701, 'Pending', 'Master Stylist', true);
check(
    'Direct detail access DENIES Bather and Stylist on scheduled appt #701 (Full Grooming ID 2 only) while allowing Master Stylist',
    $batherDenied701['allowed'] === false
        && $batherDenied701['lines'] === []
        && $stylistDenied701['allowed'] === false
        && $stylistDenied701['lines'] === []
        && $masterAllowed701['allowed'] === true
        && count($masterAllowed701['lines']) === 1
);

// Appt 702: Wellness only -> Bather & Master Stylist allowed, Stylist denied
$batherAllowed702 = StaffController::resolveWorkerAppointmentDetailView($viewPdo, 702, 'Pending', 'Bather', true);
$stylistDenied702 = StaffController::resolveWorkerAppointmentDetailView($viewPdo, 702, 'Pending', 'Stylist', true);
$masterAllowed702 = StaffController::resolveWorkerAppointmentDetailView($viewPdo, 702, 'Pending', 'Master Stylist', true);
check(
    'Direct detail access DENIES Stylist on scheduled Wellness-only appt #702 while allowing Bather and Master Stylist',
    $batherAllowed702['allowed'] === true
        && $stylistDenied702['allowed'] === false
        && $stylistDenied702['lines'] === []
        && $masterAllowed702['allowed'] === true
);

// Appt 703: NULL & unknown categories only -> denied to ALL positions
check(
    'Direct detail access DENIES all positions (including Master Stylist) when appointment has only NULL/unknown category services',
    StaffController::resolveWorkerAppointmentDetailView($viewPdo, 703, 'Pending', 'Bather', true)['allowed'] === false
        && StaffController::resolveWorkerAppointmentDetailView($viewPdo, 703, 'Pending', 'Stylist', true)['allowed'] === false
        && StaffController::resolveWorkerAppointmentDetailView($viewPdo, 703, 'Pending', 'Master Stylist', true)['allowed'] === false
);

// Full Grooming ID 2 with NULL category must ALSO be denied even to Master Stylist
$viewPdo->services[2]['grooming_category'] = null;
check(
    'Direct detail access DENIES Master Stylist when Full Grooming ID 2 has NULL grooming_category',
    StaffController::resolveWorkerAppointmentDetailView($viewPdo, 701, 'Pending', 'Master Stylist', true)['allowed'] === false
);
$viewPdo->services[2]['grooming_category'] = 'Styling';

// Unaccepted customer booking request (Pending with isScheduled = false) must be denied
$unscheduledPending = StaffController::resolveWorkerAppointmentDetailView($viewPdo, 701, 'Pending', 'Master Stylist', false);
check(
    'Direct detail access DENIES Salon Worker for unaccepted Pending booking request (isScheduled = false)',
    $unscheduledPending['allowed'] === false && $unscheduledPending['lines'] === []
);

// Non-active statuses (including future Confirmed) denied for all Salon Workers
foreach (['Confirmed', 'Awaiting Customer Response', 'Completed', 'Cancelled', 'Rejected', 'No-Show'] as $blockedSt) {
    $resSt = StaffController::resolveWorkerAppointmentDetailView($viewPdo, 701, $blockedSt, 'Master Stylist', true);
    check(
        "Direct detail access DENIES Salon Worker for '{$blockedSt}' appointment status",
        $resSt['allowed'] === false && $resSt['lines'] === []
    );
}

$viewQueries = array_slice($viewPdo->executedSql, $sqlStart);
$anyWriteDuringView = false;
foreach ($viewQueries as $q) {
    if (preg_match('/^\s*(INSERT|UPDATE|DELETE)\b/i', ltrim($q))) {
        $anyWriteDuringView = true;
    }
}
check('Viewing/evaluating Salon Worker detail access is strictly read-only and creates ZERO participation rows', !$anyWriteDuringView && count($viewPdo->participants) === 0);

// 4d. Retired legacy per-service progress endpoints & stale comment cleanup
$staffApptBody = $extractMethod($staffSrc, 'appointment');

check(
    'StaffController::appointment() delegates non-all-access workers to resolveWorkerAppointmentDetailView() without participation gate',
    str_contains($staffApptBody, 'self::resolveWorkerAppointmentDetailView(')
        && !str_contains($staffApptBody, 'workerHasParticipation')
        && !str_contains($staffApptBody, 'performer_employee_id')
);
check(
    'Retired legacy per-service mutation endpoints updateProgress() and completeService() are removed from StaffController and public routes',
    !method_exists(StaffController::class, 'updateProgress')
        && !method_exists(StaffController::class, 'completeService')
        && !str_contains($routesSrc, "'updateProgress'")
        && !str_contains($routesSrc, "'completeService'")
);
check(
    'Stale Grooming auto-assignment comments have been cleaned from GroomingReceptionistController and ManagerController',
    !str_contains($groomRecSrc, 'auto-assigns qualified employee')
        && !str_contains($groomRecSrc, 'employee qualifications')
        && !str_contains($mgrSrc, 'Hydrate pet, service, assigned employee, and time coverage details for a Grooming appointment.')
);

echo "\n=== 5A. Service-Level Grooming Cancellation (GroomingWorkflowService::cancelGroomingAppointment) ===\n";

$svcCancelPdo = new Checkpoint2FakePdo();
$svcCancelPdo->users = [
    1  => ['user_account_id' => 1,  'is_super_admin' => 1, 'account_status' => 'active', 'roles' => ['SUPER_ADMINISTRATOR']],
    70 => ['user_account_id' => 70, 'is_super_admin' => 0, 'account_status' => 'active', 'roles' => ['RECEPTIONIST']],
    75 => ['user_account_id' => 75, 'is_super_admin' => 0, 'account_status' => 'active', 'roles' => ['BUSINESS_MANAGER']],
    80 => ['user_account_id' => 80, 'is_super_admin' => 0, 'account_status' => 'active', 'roles' => ['SALON_WORKER']],
    81 => ['user_account_id' => 81, 'is_super_admin' => 0, 'account_status' => 'active', 'roles' => ['SALON_WORKER']],
    99 => ['user_account_id' => 99, 'is_super_admin' => 0, 'account_status' => 'active', 'roles' => ['CUSTOMER']],
];
$svcCancelPdo->employees = [
    ['employee_id' => 12, 'user_account_id' => 70, 'business_unit_id' => 3, 'employee_status' => 'active', 'position' => 'Receptionist'],
    ['employee_id' => 15, 'user_account_id' => 75, 'business_unit_id' => 3, 'employee_status' => 'active', 'position' => 'Business Manager — Grooming Services'],
    ['employee_id' => 20, 'user_account_id' => 80, 'business_unit_id' => 3, 'employee_status' => 'active', 'position' => 'Bather'],
    ['employee_id' => 21, 'user_account_id' => 81, 'business_unit_id' => 3, 'employee_status' => 'active', 'position' => 'Master Stylist'],
];
$svcCancelPdo->services = [
    1 => ['service_id' => 1, 'service_name' => 'Basic Bath & Dry', 'service_category' => 'grooming', 'grooming_category' => 'Bathing & Brushing', 'estimated_duration_minutes' => 45],
    2 => ['service_id' => 2, 'service_name' => 'Full Grooming', 'service_category' => 'grooming', 'grooming_category' => 'Styling', 'estimated_duration_minutes' => 90],
    3 => ['service_id' => 3, 'service_name' => 'Nail Trim', 'service_category' => 'grooming', 'grooming_category' => 'Specialized', 'estimated_duration_minutes' => 15],
    4 => ['service_id' => 4, 'service_name' => 'Teeth Brushing', 'service_category' => 'grooming', 'grooming_category' => 'Wellness', 'estimated_duration_minutes' => 15],
];
$svcCancelPdo->pets = [
    1 => ['pet_id' => 1, 'pet_name' => 'Milo', 'species' => 'Dog', 'breed' => 'Poodle', 'sex' => 'male', 'weight_kg' => 6.5, 'notes' => null],
];
$svcCancelPdo->appointments = [
    // Appt 880: Confirmed Grooming appointment cancelled by Receptionist (user 70, emp 12)
    880 => ['appointment_id' => 880, 'business_unit_id' => 3, 'appointment_status_id' => 3, 'preferred_date' => '2026-12-10', 'appointment_begin' => '2026-12-10 09:00:00', 'confirmed_at' => '2026-12-06 01:00:00', 'notes' => '', 'cancellation_reason' => null],
    // Appt 881: Scheduled Pending Grooming appointment cancelled by Business Manager (user 75, emp 15)
    881 => ['appointment_id' => 881, 'business_unit_id' => 3, 'appointment_status_id' => 1, 'preferred_date' => '2026-12-06', 'appointment_begin' => '2026-12-06 10:00:00', 'confirmed_at' => '2026-12-05 01:00:00', 'notes' => '', 'cancellation_reason' => null],
    // Appt 882: Confirmed Grooming appointment cancelled by Super Admin without unit-3 employee record (user 1)
    882 => ['appointment_id' => 882, 'business_unit_id' => 3, 'appointment_status_id' => 3, 'preferred_date' => '2026-12-11', 'appointment_begin' => '2026-12-11 11:00:00', 'confirmed_at' => '2026-12-06 01:00:00', 'notes' => '', 'cancellation_reason' => null],
    // Appt 883: In Progress appointment -> cannot be cancelled (422)
    883 => ['appointment_id' => 883, 'business_unit_id' => 3, 'appointment_status_id' => 4, 'preferred_date' => '2026-12-06', 'appointment_begin' => '2026-12-06 09:00:00', 'confirmed_at' => '2026-12-05 01:00:00', 'notes' => '', 'cancellation_reason' => null],
    // Appt 884: Unaccepted Pending request (appointment_begin = NULL, confirmed_at = NULL) -> Salon Worker cannot cancel (422)
    884 => ['appointment_id' => 884, 'business_unit_id' => 3, 'appointment_status_id' => 1, 'preferred_date' => '2026-12-12', 'appointment_begin' => null, 'confirmed_at' => null, 'notes' => '', 'cancellation_reason' => null],
    // Appt 885: Scheduled Pending with Full Grooming ID 2 -> Bather (user 80) denied (403)
    885 => ['appointment_id' => 885, 'business_unit_id' => 3, 'appointment_status_id' => 1, 'preferred_date' => '2026-12-06', 'appointment_begin' => '2026-12-06 14:00:00', 'confirmed_at' => '2026-12-05 01:00:00', 'notes' => '', 'cancellation_reason' => null],
];
$svcCancelPdo->appointmentPets = [
    ['appointment_pet_id' => 8801, 'appointment_id' => 880, 'pet_id' => 1],
    ['appointment_pet_id' => 8811, 'appointment_id' => 881, 'pet_id' => 1],
    ['appointment_pet_id' => 8821, 'appointment_id' => 882, 'pet_id' => 1],
    ['appointment_pet_id' => 8851, 'appointment_id' => 885, 'pet_id' => 1],
];
$svcCancelPdo->performedServices = [
    // Appt 880: pending (8001), in_progress (8002), completed (8003), already cancelled (8004)
    8001 => ['performed_service_id' => 8001, 'requested_pet_service_id' => 1, 'appointment_pet_id' => 8801, 'service_id' => 1, 'performed_price' => 25.00, 'quantity' => 1, 'performed_status' => 'pending', 'performer_employee_id' => null],
    8002 => ['performed_service_id' => 8002, 'requested_pet_service_id' => 2, 'appointment_pet_id' => 8801, 'service_id' => 2, 'performed_price' => 55.00, 'quantity' => 1, 'performed_status' => 'in_progress', 'performer_employee_id' => null],
    8003 => ['performed_service_id' => 8003, 'requested_pet_service_id' => 3, 'appointment_pet_id' => 8801, 'service_id' => 3, 'performed_price' => 8.00, 'quantity' => 1, 'performed_status' => 'completed', 'performer_employee_id' => null],
    8004 => ['performed_service_id' => 8004, 'requested_pet_service_id' => 4, 'appointment_pet_id' => 8801, 'service_id' => 4, 'performed_price' => 10.00, 'quantity' => 1, 'performed_status' => 'cancelled', 'performer_employee_id' => null],
    // Appt 881: in_progress (8005) + completed (8006)
    8005 => ['performed_service_id' => 8005, 'requested_pet_service_id' => 5, 'appointment_pet_id' => 8811, 'service_id' => 1, 'performed_price' => 25.00, 'quantity' => 1, 'performed_status' => 'in_progress', 'performer_employee_id' => null],
    8006 => ['performed_service_id' => 8006, 'requested_pet_service_id' => 6, 'appointment_pet_id' => 8811, 'service_id' => 2, 'performed_price' => 55.00, 'quantity' => 1, 'performed_status' => 'completed', 'performer_employee_id' => null],
    // Appt 882: pending (8007)
    8007 => ['performed_service_id' => 8007, 'requested_pet_service_id' => 7, 'appointment_pet_id' => 8821, 'service_id' => 3, 'performed_price' => 8.00, 'quantity' => 1, 'performed_status' => 'pending', 'performer_employee_id' => null],
    // Appt 885: Full Grooming ID 2 (ineligible for Bather)
    8008 => ['performed_service_id' => 8008, 'requested_pet_service_id' => 8, 'appointment_pet_id' => 8851, 'service_id' => 2, 'performed_price' => 55.00, 'quantity' => 1, 'performed_status' => 'pending', 'performer_employee_id' => null],
];

// Authorization & status restriction checks on cancelGroomingAppointment()
$resUnauth = GroomingWorkflowService::cancelGroomingAppointment($svcCancelPdo, 880, 'Rescheduled', 99, null, true);
check('cancelGroomingAppointment() denies unauthorized user (403)', $resUnauth['ok'] === false && (int)$resUnauth['code'] === 403);

$resInProg = GroomingWorkflowService::cancelGroomingAppointment($svcCancelPdo, 883, 'Rescheduled', 70, 12, true);
check('cancelGroomingAppointment() rejects In Progress appointment (422)', $resInProg['ok'] === false && (int)$resInProg['code'] === 422);

$resUnschedWorker = GroomingWorkflowService::cancelGroomingAppointment($svcCancelPdo, 884, 'Rescheduled', 81, 21, false);
check('cancelGroomingAppointment() rejects Salon Worker cancelling unaccepted Pending booking request (422)', $resUnschedWorker['ok'] === false && (int)$resUnschedWorker['code'] === 422);

$resIneligWorker = GroomingWorkflowService::cancelGroomingAppointment($svcCancelPdo, 885, 'Rescheduled', 80, 20, false);
check('cancelGroomingAppointment() rejects ineligible Salon Worker (Bather on Full Grooming ID 2) (403)', $resIneligWorker['ok'] === false && (int)$resIneligWorker['code'] === 403);

// Receptionist cancels Confirmed appt #880 via actual service
$resRec = GroomingWorkflowService::cancelGroomingAppointment($svcCancelPdo, 880, 'Rescheduled', 70, 12, true);
check(
    'Service cancelGroomingAppointment() transitions appt #880 to Cancelled with Receptionist metadata',
    $resRec['ok'] === true
        && $svcCancelPdo->appointments[880]['appointment_status_id'] === 6
        && $svcCancelPdo->appointments[880]['cancellation_reason'] === 'Rescheduled'
        && $svcCancelPdo->appointments[880]['cancelled_by_user_id'] === 70
        && $svcCancelPdo->appointments[880]['cancelled_by_employee_id'] === 12
);
check(
    'Service cancelGroomingAppointment() cancels ONLY pending (8001) & in_progress (8002) performed_service rows while preserving completed (8003) & already-cancelled (8004)',
    $svcCancelPdo->performedServices[8001]['performed_status'] === 'cancelled'
        && $svcCancelPdo->performedServices[8002]['performed_status'] === 'cancelled'
        && $svcCancelPdo->performedServices[8003]['performed_status'] === 'completed'
        && $svcCancelPdo->performedServices[8004]['performed_status'] === 'cancelled',
    'Statuses: 8001=' . $svcCancelPdo->performedServices[8001]['performed_status']
        . ', 8002=' . $svcCancelPdo->performedServices[8002]['performed_status']
        . ', 8003=' . $svcCancelPdo->performedServices[8003]['performed_status']
        . ', 8004=' . $svcCancelPdo->performedServices[8004]['performed_status']
);
check(
    'Service cancelGroomingAppointment() logs exact 2 actual performed_service transitions with Receptionist actor_user_id, actor_employee_id, and position snapshot',
    count($svcCancelPdo->progressLogs) === 2
        && ($svcCancelPdo->progressLogs[0]['performed_service_id'] ?? null) === 8001
        && ($svcCancelPdo->progressLogs[0]['previous_status'] ?? null) === 'pending'
        && ($svcCancelPdo->progressLogs[0]['new_status'] ?? null) === 'cancelled'
        && ($svcCancelPdo->progressLogs[0]['actor_user_id'] ?? null) === 70
        && ($svcCancelPdo->progressLogs[0]['actor_employee_id'] ?? null) === 12
        && ($svcCancelPdo->progressLogs[0]['actor_position_snapshot'] ?? null) === 'Receptionist'
        && ($svcCancelPdo->progressLogs[1]['performed_service_id'] ?? null) === 8002
        && ($svcCancelPdo->progressLogs[1]['previous_status'] ?? null) === 'in_progress'
        && ($svcCancelPdo->progressLogs[1]['new_status'] ?? null) === 'cancelled',
    'Actual progressLogs count: ' . count($svcCancelPdo->progressLogs)
);

// Business Manager cancels scheduled Pending appt #881 via actual service
$resBm = GroomingWorkflowService::cancelGroomingAppointment($svcCancelPdo, 881, 'Customer cancelled appointment', 75, 15, true);
check(
    'Service cancelGroomingAppointment() by Business Manager cancels in_progress (8005), preserves completed (8006), and attributes Business Manager log',
    $resBm['ok'] === true
        && $svcCancelPdo->performedServices[8005]['performed_status'] === 'cancelled'
        && $svcCancelPdo->performedServices[8006]['performed_status'] === 'completed'
        && count($svcCancelPdo->progressLogs) === 3
        && ($svcCancelPdo->progressLogs[2]['performed_service_id'] ?? null) === 8005
        && ($svcCancelPdo->progressLogs[2]['actor_user_id'] ?? null) === 75
        && ($svcCancelPdo->progressLogs[2]['actor_employee_id'] ?? null) === 15
        && ($svcCancelPdo->progressLogs[2]['actor_position_snapshot'] ?? null) === 'Business Manager — Grooming Services',
    '8005=' . $svcCancelPdo->performedServices[8005]['performed_status'] . ', progressLogs=' . count($svcCancelPdo->progressLogs)
);

// Super Admin without unit-3 employee record cancels appt #882 via actual service
$resSuper = GroomingWorkflowService::cancelGroomingAppointment($svcCancelPdo, 882, 'Customer did not show up', 1, null, true);
check(
    'Service cancelGroomingAppointment() by System Administrator cancels pending (8007) and logs actor_employee_id = NULL with System Administrator snapshot',
    $resSuper['ok'] === true
        && $svcCancelPdo->performedServices[8007]['performed_status'] === 'cancelled'
        && count($svcCancelPdo->progressLogs) === 4
        && ($svcCancelPdo->progressLogs[3]['actor_user_id'] ?? null) === 1
        && array_key_exists('actor_employee_id', $svcCancelPdo->progressLogs[3])
        && $svcCancelPdo->progressLogs[3]['actor_employee_id'] === null
        && ($svcCancelPdo->progressLogs[3]['actor_position_snapshot'] ?? null) === 'System Administrator',
    '8007=' . $svcCancelPdo->performedServices[8007]['performed_status'] . ', progressLogs=' . count($svcCancelPdo->progressLogs)
);
check('Service cancelGroomingAppointment() creates ZERO rows in appointment_grooming_participant', count($svcCancelPdo->participants) === 0);

// Appointment with zero performed_service rows cancels cleanly
$svcCancelPdo->appointments[886] = ['appointment_id' => 886, 'business_unit_id' => 3, 'appointment_status_id' => 3, 'preferred_date' => '2026-12-13', 'appointment_begin' => '2026-12-13 09:00:00', 'confirmed_at' => '2026-12-06 01:00:00', 'notes' => '', 'cancellation_reason' => null];
$logsBeforeEmpty = count($svcCancelPdo->progressLogs);
$resEmptyPs = GroomingWorkflowService::cancelGroomingAppointment($svcCancelPdo, 886, 'Rescheduled', 70, 12, true);
check(
    'Service cancelGroomingAppointment() handles appointments with zero performed_service rows cleanly',
    $resEmptyPs['ok'] === true
        && $svcCancelPdo->appointments[886]['appointment_status_id'] === 6
        && count($svcCancelPdo->progressLogs) === $logsBeforeEmpty
);

// Rollback atomicity test: failure during performed_service_progress_log insert rolls back appointment & performed_service updates
$svcCancelPdo->appointments[887] = ['appointment_id' => 887, 'business_unit_id' => 3, 'appointment_status_id' => 3, 'preferred_date' => '2026-12-14', 'appointment_begin' => '2026-12-14 09:00:00', 'confirmed_at' => '2026-12-06 01:00:00', 'notes' => 'Original note', 'cancellation_reason' => null];
$svcCancelPdo->appointmentPets[] = ['appointment_pet_id' => 8871, 'appointment_id' => 887, 'pet_id' => 1];
$svcCancelPdo->performedServices[8009] = ['performed_service_id' => 8009, 'requested_pet_service_id' => 9, 'appointment_pet_id' => 8871, 'service_id' => 1, 'performed_price' => 25.00, 'quantity' => 1, 'performed_status' => 'pending', 'performer_employee_id' => null];
$rollbacksBefore = $svcCancelPdo->rollbacks;
$logsBeforeFail = count($svcCancelPdo->progressLogs);
$auditsBeforeFail = count($svcCancelPdo->auditLogs);
$svcCancelPdo->failOnProgressLogInsert = true;
$resRollback = GroomingWorkflowService::cancelGroomingAppointment($svcCancelPdo, 887, 'Rescheduled', 70, 12, true);
$svcCancelPdo->failOnProgressLogInsert = false;
check(
    'Progress-log insert failure rolls back appointment status, performed_service status, progress logs, and audit logs atomically',
    $resRollback['ok'] === false
        && (int)$resRollback['code'] === 500
        && $svcCancelPdo->rollbacks === $rollbacksBefore + 1
        && $svcCancelPdo->appointments[887]['appointment_status_id'] === 3
        && $svcCancelPdo->appointments[887]['notes'] === 'Original note'
        && $svcCancelPdo->performedServices[8009]['performed_status'] === 'pending'
        && count($svcCancelPdo->progressLogs) === $logsBeforeFail
        && count($svcCancelPdo->auditLogs) === $auditsBeforeFail
);

echo "\n=== 5B. Legacy Helper-Specific Tests (StaffController::cancelGroomingPerformedServices) ===\n";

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

echo "\n=== 5C. Controller Cancellation Delegation ===\n";

$grCancelBody = $extractMethod($groomRecSrc, 'cancelAppointment');
$staffCancelBody = $extractMethod($staffSrc, 'cancelAppointment');
$mgrCancelBody = $extractMethod($mgrSrc, 'cancelAppointment');
check(
    'GroomingReceptionistController::cancelAppointment() delegates to GroomingWorkflowService::cancelGroomingAppointment()',
    $grCancelBody !== ''
        && str_contains($grCancelBody, 'GroomingWorkflowService::cancelGroomingAppointment(')
);
check(
    'StaffController::cancelAppointment() and setStatus(Cancelled) both delegate to GroomingWorkflowService::cancelGroomingAppointment()',
    str_contains($staffCancelBody, 'GroomingWorkflowService::cancelGroomingAppointment(')
        && str_contains($staffSetStatusBody, 'GroomingWorkflowService::cancelGroomingAppointment(')
);
check(
    'ManagerController::cancelAppointment() delegates Grooming to GroomingWorkflowService::cancelGroomingAppointment() while preserving Veterinary cancellation SQL',
    str_contains($mgrCancelBody, 'if (!$isVet)')
        && str_contains($mgrCancelBody, 'GroomingWorkflowService::cancelGroomingAppointment(')
        && str_contains($mgrCancelBody, "SET ps.performed_status = 'cancelled'")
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
