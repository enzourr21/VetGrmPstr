<?php
declare(strict_types=1);

namespace App\Services;

use App\Models\Audit;
use App\Models\Units;
use PDO;
use RuntimeException;
use Throwable;

/**
 * Core Grooming Services Salon Worker workflow service (Unit 3).
 *
 * Centralizes:
 * - Authoritative server-side position-to-service eligibility (stable Full Grooming ID = 2,
 *   exact grooming_category matching, deny-by-default for NULL/unknown categories and positions).
 * - Strict Salon Worker actor authorization (active Grooming employee + SALON_WORKER role +
 *   grooming.progress.update permission + recognized worker position).
 * - Transactional forward-only worker progress transitions (pending -> in_progress -> completed)
 *   with row-level FOR UPDATE locking and optimistic status guards.
 * - Appointment-level participation deduplication (inserted only on first valid worker update).
 * - Append-only performed_service_progress_log and transactional Audit::record() attribution.
 */
final class GroomingWorkflowService
{
    public const UNIT_ID = 3;

    /** Stable catalog identifier for Full Grooming (Bath + Haircut): Master Stylist only. */
    public const FULL_GROOMING_SERVICE_ID = 2;

    /** Recognized Salon Worker job positions eligible for Grooming service progress. */
    public const WORKER_POSITIONS = [
        'Bather',
        'Stylist',
        'Master Stylist',
    ];

    /** Recognized catalog grooming_category values. NULL or anything else is denied by default. */
    public const RECOGNIZED_CATEGORIES = [
        'Bathing & Brushing',
        'Styling',
        'Wellness',
        'Specialized',
    ];

    /** Appointment operational statuses accessible to Salon Workers. */
    public const WORKER_VISIBLE_APPOINTMENT_STATUSES = [
        'Confirmed',
        'In Progress',
    ];

    /** Strictly forward allowed worker transitions (pending -> in_progress -> completed). */
    public const WORKER_TRANSITIONS = [
        'pending' => 'in_progress',
        'in_progress' => 'completed',
    ];

    /** Monotonic process-local counter for unique nested savepoint identifiers. */
    private static int $savepointSeq = 0;

    /**
     * Establish an atomic boundary: owns a new transaction when none is active,
     * or creates a uniquely named savepoint inside the caller's existing transaction.
     *
     * @return array{owned: bool, savepoint: ?string}
     */
    private static function beginAtomicBoundary(PDO $db): array
    {
        if (!$db->inTransaction()) {
            if ($db->beginTransaction() === false) {
                throw new RuntimeException('Failed to start database transaction.');
            }
            return ['owned' => true, 'savepoint' => null];
        }

        self::$savepointSeq++;
        $savepoint = 'sp_gws_' . self::$savepointSeq . '_' . bin2hex(random_bytes(4));
        if ($db->exec("SAVEPOINT {$savepoint}") === false) {
            throw new RuntimeException("Failed to create savepoint {$savepoint}.");
        }
        return ['owned' => false, 'savepoint' => $savepoint];
    }

    /**
     * Finalize the service's atomic boundary without committing a caller-owned transaction.
     *
     * @param array{owned: bool, savepoint: ?string} $boundary
     */
    private static function commitAtomicBoundary(PDO $db, array $boundary): void
    {
        if ($boundary['owned']) {
            if ($db->commit() === false) {
                throw new RuntimeException('Failed to commit database transaction.');
            }
            return;
        }

        $sp = (string)$boundary['savepoint'];
        if ($db->exec("RELEASE SAVEPOINT {$sp}") === false) {
            throw new RuntimeException("Failed to release savepoint {$sp}.");
        }
    }

    /**
     * Roll back only the service's atomic boundary (owned transaction or savepoint),
     * never rolling back a caller-owned outer transaction.
     *
     * Returns true only when rollback and cleanup completed cleanly.
     *
     * @param array{owned: bool, savepoint: ?string} $boundary
     */
    private static function rollbackAtomicBoundary(PDO $db, array $boundary): bool
    {
        if ($boundary['owned']) {
            if (!$db->inTransaction()) {
                return false;
            }
            try {
                return $db->rollBack() !== false;
            } catch (Throwable) {
                return false;
            }
        }

        if (!$db->inTransaction()) {
            return false;
        }

        $sp = (string)$boundary['savepoint'];
        try {
            if ($db->exec("ROLLBACK TO SAVEPOINT {$sp}") === false) {
                return false;
            }
            if ($db->exec("RELEASE SAVEPOINT {$sp}") === false) {
                return false;
            }
            return true;
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * Authoritative position-to-service eligibility check for Grooming Salon Workers.
     *
     * Matrix:
     * - Bathing & Brushing: Bather, Master Stylist
     * - Styling: Stylist, Master Stylist
     * - Wellness: Bather, Master Stylist
     * - Specialized: Bather, Stylist, Master Stylist
     * - Full Grooming (stable service_id = 2): Master Stylist only
     * - NULL / unknown category or unknown position: denied for all (including ID 2)
     */
    public static function isPositionEligibleForService(
        string $position,
        int $serviceId,
        ?string $groomingCategory
    ): bool {
        $pos = trim($position);
        if (!in_array($pos, self::WORKER_POSITIONS, true)) {
            return false;
        }
        if (
            $groomingCategory === null
            || !in_array($groomingCategory, self::RECOGNIZED_CATEGORIES, true)
        ) {
            return false;
        }
        if ($serviceId === self::FULL_GROOMING_SERVICE_ID) {
            return $pos === 'Master Stylist';
        }

        return match ($pos) {
            'Bather' => in_array($groomingCategory, ['Bathing & Brushing', 'Wellness', 'Specialized'], true),
            'Stylist' => in_array($groomingCategory, ['Styling', 'Specialized'], true),
            'Master Stylist' => true,
            default => false,
        };
    }

    /**
     * Build a parameterized SQL predicate matching isPositionEligibleForService() identically.
     *
     * @return array{0: string, 1: array<int, mixed>}
     */
    public static function buildWorkerServiceEligibilitySql(string $position, string $serviceAlias = 'sv'): array
    {
        $pos = trim($position);
        $a = $serviceAlias;

        return match ($pos) {
            'Bather' => [
                "({$a}.service_id <> ? AND {$a}.grooming_category IN ('Bathing & Brushing', 'Wellness', 'Specialized'))",
                [self::FULL_GROOMING_SERVICE_ID],
            ],
            'Stylist' => [
                "({$a}.service_id <> ? AND {$a}.grooming_category IN ('Styling', 'Specialized'))",
                [self::FULL_GROOMING_SERVICE_ID],
            ],
            'Master Stylist' => [
                "({$a}.grooming_category IN ('Bathing & Brushing', 'Styling', 'Wellness', 'Specialized'))",
                [],
            ],
            default => ['1 = 0', []],
        };
    }

    /**
     * Return the sole allowed next worker status for a current performed_status, or null if none.
     */
    public static function allowedNextWorkerStatus(string $currentStatus): ?string
    {
        return self::WORKER_TRANSITIONS[$currentStatus] ?? null;
    }

    /**
     * Check whether a worker transition is strictly allowed (pending -> in_progress -> completed).
     */
    public static function isValidWorkerTransition(string $currentStatus, string $targetStatus): bool
    {
        $next = self::allowedNextWorkerStatus($currentStatus);
        return $next !== null && $next === $targetStatus;
    }

    /**
     * Verify that the actor is an active Grooming Services Salon Worker holding:
     * - active user_account
     * - active employee in business_unit_id = 3 (Grooming Services) with active business_unit
     * - SALON_WORKER role in unit 3 with grooming.progress.update permission
     * - recognized Salon Worker position (Bather, Stylist, or Master Stylist)
     *
     * Receptionists, Business Managers, Super Admins without a Grooming Salon Worker assignment,
     * retired legacy workspace roles, and cross-unit employees are strictly rejected (403).
     *
     * @return array{ok: bool, code: int, error?: string, user_id?: int, employee_id?: int, position?: string}
     */
    public static function assertAuthorizedSalonWorker(PDO $db, int $userId, ?int $employeeId = null): array
    {
        if ($userId <= 0) {
            return [
                'ok' => false,
                'code' => 403,
                'error' => 'An authenticated Grooming Salon Worker session is required.',
            ];
        }

        $unitId = Units::groomingId();
        $stmt = $db->prepare(
            "SELECT ua.user_account_id,
                    e.employee_id, e.business_unit_id, e.position
             FROM user_account ua
             JOIN employee e ON e.user_account_id = ua.user_account_id
             JOIN business_unit bu ON bu.business_unit_id = e.business_unit_id
             JOIN account_role ar ON ar.user_account_id = ua.user_account_id
                                  AND ar.business_unit_id = ?
             JOIN role r ON r.role_id = ar.role_id
                         AND r.role_name = 'SALON_WORKER'
             JOIN role_permission rp ON rp.role_id = r.role_id
             JOIN permission p ON p.permission_id = rp.permission_id
                               AND p.permission_code = 'grooming.progress.update'
             WHERE ua.user_account_id = ?
               AND ua.account_status = 'active'
               AND e.business_unit_id = ?
               AND e.employee_status = 'active'
               AND bu.business_unit_status = 'active'
             LIMIT 1"
        );
        $stmt->execute([$unitId, $userId, $unitId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$row) {
            return [
                'ok' => false,
                'code' => 403,
                'error' => 'Only active Grooming Services Salon Workers can update service progress.',
            ];
        }

        $resolvedEmpId = (int)$row['employee_id'];
        if ($employeeId !== null && $employeeId > 0 && $resolvedEmpId !== $employeeId) {
            return [
                'ok' => false,
                'code' => 403,
                'error' => 'Employee identity mismatch for Grooming Salon Worker progress update.',
            ];
        }

        $position = trim((string)($row['position'] ?? ''));
        if (!in_array($position, self::WORKER_POSITIONS, true)) {
            return [
                'ok' => false,
                'code' => 403,
                'error' => 'Your employee position is not authorized to perform Grooming service progress updates.',
            ];
        }

        return [
            'ok' => true,
            'code' => 200,
            'user_id' => $userId,
            'employee_id' => $resolvedEmpId,
            'position' => $position,
        ];
    }

    /**
     * Execute a single validated Salon Worker service-progress transition atomically:
     *  1. Validates target status and input IDs.
     *  2. Verifies Salon Worker authorization (unit 3, SALON_WORKER, grooming.progress.update, position).
     *  3. Locks appointment (unit 3) and target performed_service row with FOR UPDATE.
     *  4. Enforces Confirmed/In Progress appointment state, appointment ownership, Grooming category,
     *     position eligibility matrix, and strictly forward transition (pending -> in_progress -> completed).
     *  5. Updates performed_service.performed_status with optimistic current-status guard (never modifies
     *     performer_employee_id, appointment status, or billing records).
     *  6. Upserts appointment_grooming_participant (deduplicated by appointment_id + employee_id).
     *  7. Appends performed_service_progress_log (is_correction = 0, correction_reason = NULL).
     *  8. Writes transactional Audit::record().
     *
     * Any failure rolls back the entire transaction so no partial mutation, participation,
     * or progress-log row persists.
     *
     * @return array{
     *   ok: bool,
     *   code: int,
     *   error?: string,
     *   performed_service_id?: int,
     *   appointment_id?: int,
     *   previous_status?: string,
     *   new_status?: string,
     *   actor_employee_id?: int,
     *   actor_position_snapshot?: string
     * }
     */
    public static function updateWorkerServiceProgress(
        PDO $db,
        int $appointmentId,
        int $performedServiceId,
        string $targetStatus,
        int $actorUserId,
        ?int $actorEmployeeId = null,
        ?string $notes = null
    ): array {
        if ($appointmentId <= 0 || $performedServiceId <= 0) {
            return [
                'ok' => false,
                'code' => 422,
                'error' => 'A valid Grooming appointment and performed service are required.',
            ];
        }

        $normalizedTarget = trim($targetStatus);
        if (!in_array($normalizedTarget, ['in_progress', 'completed'], true)) {
            return [
                'ok' => false,
                'code' => 422,
                'error' => "Invalid target service status '{$normalizedTarget}'. Workers may transition services only to 'in_progress' or 'completed'.",
            ];
        }

        $auth = self::assertAuthorizedSalonWorker($db, $actorUserId, $actorEmployeeId);
        if (!$auth['ok']) {
            return [
                'ok' => false,
                'code' => (int)$auth['code'],
                'error' => (string)$auth['error'],
            ];
        }

        $empId = (int)$auth['employee_id'];
        $positionSnapshot = (string)$auth['position'];
        $unitId = Units::groomingId();

        $cleanNotes = $notes !== null ? trim($notes) : null;
        if ($cleanNotes === '') {
            $cleanNotes = null;
        } elseif ($cleanNotes !== null && mb_strlen($cleanNotes) > 2000) {
            $cleanNotes = mb_substr($cleanNotes, 0, 2000);
        }

        try {
            $boundary = self::beginAtomicBoundary($db);
        } catch (Throwable) {
            return [
                'ok' => false,
                'code' => 500,
                'error' => 'Unable to establish a transaction boundary for service progress. No changes were attempted.',
            ];
        }

        $abortWith = static function (int $code, string $message) use ($db, $boundary): array {
            $cleaned = self::rollbackAtomicBoundary($db, $boundary);
            if (!$cleaned) {
                return [
                    'ok' => false,
                    'code' => 500,
                    'error' => 'Service progress request was rejected and transaction cleanup failed; caller must verify or roll back the active transaction.',
                ];
            }
            return [
                'ok' => false,
                'code' => $code,
                'error' => $message,
            ];
        };

        try {
            // 1. Lock appointment row in Grooming Services (unit 3)
            $apptStmt = $db->prepare(
                "SELECT a.appointment_id, a.business_unit_id, st.status_name
                 FROM appointment a
                 JOIN appointment_status st ON st.appointment_status_id = a.appointment_status_id
                 WHERE a.appointment_id = ?
                   AND a.business_unit_id = ?
                 FOR UPDATE"
            );
            $apptStmt->execute([$appointmentId, $unitId]);
            $appt = $apptStmt->fetch(PDO::FETCH_ASSOC);

            if (!$appt) {
                return $abortWith(404, 'Grooming appointment not found.');
            }

            $apptStatus = (string)$appt['status_name'];
            if (!in_array($apptStatus, self::WORKER_VISIBLE_APPOINTMENT_STATUSES, true)) {
                return $abortWith(
                    422,
                    "Service progress can only be updated on Confirmed or In Progress appointments (current status: {$apptStatus})."
                );
            }

            // 2. Lock performed_service row strictly scoped to this appointment
            $psStmt = $db->prepare(
                "SELECT ps.performed_service_id, ps.appointment_pet_id, ps.service_id,
                        ps.performed_status,
                        ap.appointment_id,
                        sv.service_name, sv.service_category, sv.grooming_category
                 FROM performed_service ps
                 JOIN appointment_pet ap ON ap.appointment_pet_id = ps.appointment_pet_id
                 JOIN service sv ON sv.service_id = ps.service_id
                 WHERE ps.performed_service_id = ?
                   AND ap.appointment_id = ?
                 FOR UPDATE"
            );
            $psStmt->execute([$performedServiceId, $appointmentId]);
            $ps = $psStmt->fetch(PDO::FETCH_ASSOC);

            if (!$ps) {
                return $abortWith(404, 'The requested service does not belong to this Grooming appointment.');
            }

            if ((string)($ps['service_category'] ?? '') !== 'grooming') {
                return $abortWith(403, 'Only Grooming Services items may be updated through the Salon Worker workflow.');
            }

            $serviceId = (int)$ps['service_id'];
            $groomingCat = isset($ps['grooming_category']) && $ps['grooming_category'] !== ''
                ? (string)$ps['grooming_category']
                : null;

            // 3. Enforce authoritative position-to-service eligibility matrix
            if (!self::isPositionEligibleForService($positionSnapshot, $serviceId, $groomingCat)) {
                return $abortWith(
                    403,
                    "Your position ({$positionSnapshot}) is not eligible to perform or update this Grooming service."
                );
            }

            // 4. Enforce strictly forward worker transitions (pending -> in_progress -> completed)
            $prevStatus = (string)$ps['performed_status'];
            if ($prevStatus === 'completed' || $prevStatus === 'cancelled') {
                return $abortWith(
                    422,
                    "Salon Workers cannot reopen or modify services in '{$prevStatus}' status."
                );
            }

            if ($prevStatus === 'pending' && $normalizedTarget === 'completed') {
                return $abortWith(
                    422,
                    'Pending services must be started (in_progress) before they can be marked completed.'
                );
            }

            if (!self::isValidWorkerTransition($prevStatus, $normalizedTarget)) {
                return $abortWith(
                    422,
                    "Invalid worker transition from '{$prevStatus}' to '{$normalizedTarget}'."
                );
            }

            // 5. Update performed_service.performed_status (never modifies performer_employee_id)
            $updStmt = $db->prepare(
                "UPDATE performed_service
                 SET performed_status = ?,
                     notes = COALESCE(?, notes),
                     updated_at = NOW()
                 WHERE performed_service_id = ?
                   AND performed_status = ?"
            );
            $updStmt->execute([$normalizedTarget, $cleanNotes, $performedServiceId, $prevStatus]);

            if ($updStmt->rowCount() !== 1) {
                return $abortWith(
                    409,
                    'Service progress was already changed by a concurrent update. Please refresh and try again.'
                );
            }

            // 6. Record or refresh appointment-level worker participation (deduplicated per appointment + employee)
            $partStmt = $db->prepare(
                "INSERT INTO appointment_grooming_participant (
                     appointment_id, business_unit_id, employee_id,
                     position_snapshot, first_participated_at, last_participated_at
                 ) VALUES (?, ?, ?, ?, UTC_TIMESTAMP(), UTC_TIMESTAMP())
                 ON DUPLICATE KEY UPDATE
                     last_participated_at = GREATEST(last_participated_at, VALUES(last_participated_at)),
                     updated_at = CURRENT_TIMESTAMP"
            );
            $partStmt->execute([$appointmentId, $unitId, $empId, $positionSnapshot]);

            // 7. Append progress-history record (worker updates always set is_correction = 0, correction_reason = NULL)
            $logStmt = $db->prepare(
                "INSERT INTO performed_service_progress_log (
                     performed_service_id, appointment_pet_id, appointment_id, business_unit_id,
                     previous_status, new_status,
                     actor_user_id, actor_employee_id, actor_position_snapshot,
                     is_correction, correction_reason, notes, created_at
                 ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, 0, NULL, ?, UTC_TIMESTAMP())"
            );
            $logStmt->execute([
                $performedServiceId,
                (int)$ps['appointment_pet_id'],
                $appointmentId,
                $unitId,
                $prevStatus,
                $normalizedTarget,
                $actorUserId,
                $empId,
                $positionSnapshot,
                $cleanNotes,
            ]);

            // 8. Transactional audit trail
            $svcName = trim((string)($ps['service_name'] ?? ('Service #' . $serviceId)));
            Audit::record(
                $db,
                'grooming.service.progress',
                "Grooming service #{$performedServiceId} ({$svcName}) on appointment #{$appointmentId} updated from {$prevStatus} to {$normalizedTarget} by {$positionSnapshot} (employee #{$empId}).",
                $unitId,
                $actorUserId,
                $empId,
                $prevStatus,
                $normalizedTarget,
                'performed_service',
                $performedServiceId
            );

            self::commitAtomicBoundary($db, $boundary);

            return [
                'ok' => true,
                'code' => 200,
                'performed_service_id' => $performedServiceId,
                'appointment_id' => $appointmentId,
                'previous_status' => $prevStatus,
                'new_status' => $normalizedTarget,
                'actor_employee_id' => $empId,
                'actor_position_snapshot' => $positionSnapshot,
            ];
        } catch (Throwable) {
            $cleaned = self::rollbackAtomicBoundary($db, $boundary);
            return [
                'ok' => false,
                'code' => 500,
                'error' => $cleaned
                    ? 'Unable to save service progress due to a system error. Changes were rolled back.'
                    : 'Unable to save service progress and automatic rollback cleanup failed; caller must verify or roll back the active transaction.',
            ];
        }
    }
}
