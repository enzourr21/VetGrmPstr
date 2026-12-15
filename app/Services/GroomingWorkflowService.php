<?php
declare(strict_types=1);

namespace App\Services;

use App\Controllers\StaffController;
use App\Models\AppointmentScheduleValidator;
use App\Models\Audit;
use DateTimeImmutable;
use DateTimeZone;
use PDO;
use RuntimeException;
use Throwable;

/**
 * Core Grooming Services appointment-level workflow service (Unit 3).
 *
 * Uses overall appointment status as the single source of operational progress:
 *   Confirmed -> Pending (automatic when scheduled date becomes today in Grooming unit timezone)
 *   Pending   -> In Progress -> Completed (Salon Worker forward-only transitions)
 *   Confirmed | Pending -> Cancelled (mandatory reason from fixed set; never In Progress or Completed)
 *
 * Separate per-service Grooming progress tracking and Receptionist per-service corrections
 * have been removed; historical performed_service_progress_log and appointment_grooming_participant
 * records remain preserved in the database.
 */
final class GroomingWorkflowService
{
    public const UNIT_ID = 3;

    /** Stable catalog identifier for Full Grooming (Bath + Haircut): Master Stylist only. */
    public const FULL_GROOMING_SERVICE_ID = 2;

    /** Default IANA timezone when business_settings.timezone is unset or unavailable. */
    public const DEFAULT_TIMEZONE = 'Asia/Manila';

    /** Authoritative Salon Worker positions under the shared SALON_WORKER role. */
    public const WORKER_POSITIONS = [
        'Bather',
        'Stylist',
        'Master Stylist',
    ];

    /** Approved Grooming service categories; NULL and unknown categories are denied by default. */
    public const RECOGNIZED_CATEGORIES = [
        'Bathing & Brushing',
        'Styling',
        'Wellness',
        'Specialized',
    ];

    /** Grooming operational appointment lifecycle statuses. */
    public const LIFECYCLE_STATUSES = [
        'Confirmed',
        'Pending',
        'In Progress',
        'Completed',
        'Cancelled',
    ];

    /** Active appointment statuses visible to Salon Workers (future Confirmed and Completed excluded). */
    public const WORKER_ACTIVE_APPOINTMENT_STATUSES = [
        'Pending',
        'In Progress',
    ];

    /** Alias retained for compatibility with callers referencing visible worker statuses. */
    public const WORKER_VISIBLE_APPOINTMENT_STATUSES = self::WORKER_ACTIVE_APPOINTMENT_STATUSES;

    /** Strictly forward appointment transitions allowed for Salon Workers. */
    public const WORKER_APPOINTMENT_TRANSITIONS = [
        'Pending' => 'In Progress',
        'In Progress' => 'Completed',
    ];

    /** Appointment statuses eligible for cancellation (In Progress and Completed cannot be cancelled). */
    public const CANCELLABLE_APPOINTMENT_STATUSES = [
        'Confirmed',
        'Pending',
    ];

    /** Authoritative required cancellation reasons (no separate No-Show status or replacement booking). */
    public const CANCELLATION_REASONS = [
        'Customer cancelled appointment',
        'Customer did not show up',
        'Rescheduled',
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
     * Resolve the configured IANA timezone for the Grooming Services business unit.
     * Falls back safely to DEFAULT_TIMEZONE (Asia/Manila) if unset, invalid, or pre-migration.
     */
    public static function resolveUnitTimezone(PDO $db, int $unitId = self::UNIT_ID): DateTimeZone
    {
        try {
            $stmt = $db->prepare(
                'SELECT timezone FROM business_settings WHERE business_unit_id = ? LIMIT 1'
            );
            $stmt->execute([$unitId]);
            $tzName = trim((string)($stmt->fetchColumn() ?: ''));
            if ($tzName !== '') {
                return new DateTimeZone($tzName);
            }
        } catch (Throwable) {
            // Column may not exist prior to Migration 037 or test double may omit business_settings.
        }

        return new DateTimeZone(self::DEFAULT_TIMEZONE);
    }

    /**
     * Return today's calendar date (Y-m-d) in the given business timezone.
     */
    public static function todayInTimezone(DateTimeZone $tz, ?DateTimeImmutable $now = null): string
    {
        $instant = $now ?? new DateTimeImmutable('now', new DateTimeZone('UTC'));
        return $instant->setTimezone($tz)->format('Y-m-d');
    }

    /**
     * Compute half-open UTC datetime bounds [start_utc, end_utc) for a local calendar date
     * in the given business timezone, handling midnight boundaries accurately.
     *
     * @return array{start_utc: string, end_utc: string}
     */
    public static function utcBoundsForLocalDate(string $localDateYmd, DateTimeZone $tz): array
    {
        $utc = new DateTimeZone('UTC');
        $startLocal = new DateTimeImmutable($localDateYmd . ' 00:00:00', $tz);
        $endLocal = $startLocal->modify('+1 day');

        return [
            'start_utc' => $startLocal->setTimezone($utc)->format('Y-m-d H:i:s'),
            'end_utc' => $endLocal->setTimezone($utc)->format('Y-m-d H:i:s'),
        ];
    }

    /**
     * Detect whether Migration 037 workflow columns exist on the appointment table.
     */
    public static function hasAppointmentWorkflowColumns(PDO $db): bool
    {
        try {
            $stmt = $db->prepare(
                "SELECT COUNT(*)
                 FROM information_schema.COLUMNS
                 WHERE TABLE_SCHEMA = DATABASE()
                   AND TABLE_NAME = 'appointment'
                   AND COLUMN_NAME IN ('confirmed_at', 'completed_at', 'cancellation_reason', 'cancelled_at')"
            );
            $stmt->execute();
            return (int)$stmt->fetchColumn() === 4;
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * Automatically transition due Grooming Confirmed appointments to Pending when their
     * scheduled date (preferred_date) is today or earlier in the Grooming unit's configured timezone.
     * Future Confirmed appointments (preferred_date > today) remain Confirmed.
     *
     * Idempotent and strictly scoped to Grooming Services (business_unit_id = 3).
     * Never affects Veterinary Clinic or Pet Store appointments.
     */
    public static function syncDueConfirmedAppointmentsToPending(PDO $db, ?DateTimeImmutable $now = null): int
    {
        $tzRes = AppointmentScheduleValidator::resolveUnitTimezoneStrict($db, self::UNIT_ID);
        if (!$tzRes['valid'] || !$tzRes['timezone'] instanceof DateTimeZone) {
            return 0;
        }
        $tz = $tzRes['timezone'];
        $todayLocal = self::todayInTimezone($tz, $now);
        $hasCols = self::hasAppointmentWorkflowColumns($db);

        if ($hasCols) {
            $stmt = $db->prepare(
                "UPDATE appointment a
                 JOIN appointment_status st_cur ON st_cur.appointment_status_id = a.appointment_status_id
                 JOIN appointment_status st_pend ON st_pend.status_name = 'Pending'
                 SET a.appointment_status_id = st_pend.appointment_status_id,
                     a.confirmed_at = COALESCE(a.confirmed_at, a.appointment_begin, a.updated_at, a.created_at),
                     a.updated_at = UTC_TIMESTAMP()
                 WHERE a.business_unit_id = ?
                   AND st_cur.status_name = 'Confirmed'
                   AND a.preferred_date <= ?"
            );
        } else {
            $stmt = $db->prepare(
                "UPDATE appointment a
                 JOIN appointment_status st_cur ON st_cur.appointment_status_id = a.appointment_status_id
                 JOIN appointment_status st_pend ON st_pend.status_name = 'Pending'
                 SET a.appointment_status_id = st_pend.appointment_status_id,
                     a.appointment_begin = COALESCE(a.appointment_begin, CONCAT(a.preferred_date, ' ', COALESCE(a.preferred_time, '09:00:00'))),
                     a.updated_at = UTC_TIMESTAMP()
                 WHERE a.business_unit_id = ?
                   AND st_cur.status_name = 'Confirmed'
                   AND a.preferred_date <= ?"
            );
        }

        $stmt->execute([self::UNIT_ID, $todayLocal]);
        return $stmt->rowCount();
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
     * Whole-appointment fail-closed eligibility check:
     * With per-service progress removed, a Salon Worker may only work on and complete an
     * appointment if it has at least one non-cancelled Grooming service AND EVERY non-cancelled
     * service on that appointment is eligible for the worker's position.
     *
     * Prevents workers from silently completing appointments containing services outside their
     * position's eligibility (e.g., mixed Bathing + Styling requires Master Stylist).
     *
     * @param array<int, array<string, mixed>> $services
     */
    public static function isPositionEligibleForAppointmentServices(string $position, array $services): bool
    {
        if ($services === []) {
            return false;
        }
        foreach ($services as $svc) {
            if ((string)($svc['service_category'] ?? '') !== 'grooming') {
                return false;
            }
            $serviceId = (int)($svc['service_id'] ?? 0);
            $catRaw = $svc['grooming_category'] ?? null;
            $cat = ($catRaw !== null && trim((string)$catRaw) !== '') ? trim((string)$catRaw) : null;
            if (!self::isPositionEligibleForService($position, $serviceId, $cat)) {
                return false;
            }
        }
        return true;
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
     * Build a parameterized SQL predicate enforcing strict whole-appointment eligibility:
     * - Appointment has at least one non-cancelled Grooming service (performed_service or non-declined requested_pet_service).
     * - Appointment has ZERO non-cancelled services outside the worker's position eligibility.
     *
     * @return array{0: string, 1: array<int, mixed>}
     */
    public static function buildWorkerAppointmentEligibilitySql(string $position, string $apptAlias = 'a'): array
    {
        $pos = trim($position);
        if (!in_array($pos, self::WORKER_POSITIONS, true)) {
            return ['1 = 0', []];
        }

        [$eligPsSql, $eligPsParams] = self::buildWorkerServiceEligibilitySql($pos, 'sv_ps');
        [$eligRpsSql, $eligRpsParams] = self::buildWorkerServiceEligibilitySql($pos, 'sv_rps');

        $sql = "(
            (
                EXISTS (
                    SELECT 1
                    FROM appointment_pet ap_has_ps
                    JOIN performed_service ps_has ON ps_has.appointment_pet_id = ap_has_ps.appointment_pet_id
                    WHERE ap_has_ps.appointment_id = {$apptAlias}.appointment_id
                      AND ps_has.performed_status <> 'cancelled'
                )
                AND NOT EXISTS (
                    SELECT 1
                    FROM appointment_pet ap_chk_ps
                    JOIN performed_service ps_chk ON ps_chk.appointment_pet_id = ap_chk_ps.appointment_pet_id
                    JOIN service sv_ps ON sv_ps.service_id = ps_chk.service_id
                    WHERE ap_chk_ps.appointment_id = {$apptAlias}.appointment_id
                      AND ps_chk.performed_status <> 'cancelled'
                      AND (sv_ps.service_category <> 'grooming' OR sv_ps.grooming_category IS NULL OR NOT {$eligPsSql})
                )
            )
            OR (
                NOT EXISTS (
                    SELECT 1
                    FROM appointment_pet ap_no_ps
                    JOIN performed_service ps_any ON ps_any.appointment_pet_id = ap_no_ps.appointment_pet_id
                    WHERE ap_no_ps.appointment_id = {$apptAlias}.appointment_id
                      AND ps_any.performed_status <> 'cancelled'
                )
                AND EXISTS (
                    SELECT 1
                    FROM appointment_pet ap_has_rps
                    JOIN requested_pet_service rps_has ON rps_has.appointment_pet_id = ap_has_rps.appointment_pet_id
                    WHERE ap_has_rps.appointment_id = {$apptAlias}.appointment_id
                      AND rps_has.request_status <> 'declined'
                )
                AND NOT EXISTS (
                    SELECT 1
                    FROM appointment_pet ap_chk_rps
                    JOIN requested_pet_service rps_chk ON rps_chk.appointment_pet_id = ap_chk_rps.appointment_pet_id
                    JOIN service sv_rps ON sv_rps.service_id = rps_chk.service_id
                    WHERE ap_chk_rps.appointment_id = {$apptAlias}.appointment_id
                      AND rps_chk.request_status <> 'declined'
                      AND (sv_rps.service_category <> 'grooming' OR sv_rps.grooming_category IS NULL OR NOT {$eligRpsSql})
                )
            )
        )";

        return [$sql, array_merge($eligPsParams, $eligRpsParams)];
    }

    /**
     * Return the sole allowed next appointment status for a Salon Worker, or null if none.
     */
    public static function allowedNextAppointmentStatus(string $currentStatus): ?string
    {
        return self::WORKER_APPOINTMENT_TRANSITIONS[$currentStatus] ?? null;
    }

    /**
     * Check whether a Salon Worker appointment transition is strictly valid (Pending -> In Progress -> Completed).
     */
    public static function isValidWorkerAppointmentTransition(string $currentStatus, string $targetStatus): bool
    {
        $next = self::allowedNextAppointmentStatus($currentStatus);
        return $next !== null && $next === $targetStatus;
    }

    /**
     * Check whether a cancellation reason matches one of the three exact approved options.
     */
    public static function isValidCancellationReason(?string $reason): bool
    {
        if ($reason === null) {
            return false;
        }
        return in_array(trim($reason), self::CANCELLATION_REASONS, true);
    }

    /**
     * Check whether an appointment status can be cancelled (Confirmed and Pending only).
     */
    public static function isCancellableStatus(string $statusName): bool
    {
        return in_array($statusName, self::CANCELLABLE_APPOINTMENT_STATUSES, true);
    }

    /**
     * Verify that the actor is an active Grooming Services Salon Worker holding:
     * - active user_account
     * - active employee in business_unit_id = 3 (Grooming Services) with active business_unit
     * - SALON_WORKER role in unit 3
     * - recognized Salon Worker position (Bather, Stylist, or Master Stylist)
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

        $unitId = self::UNIT_ID;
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
                               AND p.permission_code IN ('grooming.progress.update', 'appointment.view')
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
            // Global System Administrator operating in the Salon Worker interface may also progress Grooming appointments
            $saStmt = $db->prepare(
                "SELECT ua.user_account_id, ua.is_super_admin, e.employee_id, e.business_unit_id AS employee_business_unit_id
                 FROM user_account ua
                 LEFT JOIN employee e ON e.user_account_id = ua.user_account_id
                                      AND e.employee_status = 'active'
                 WHERE ua.user_account_id = ?
                   AND ua.account_status = 'active'
                   AND ua.is_super_admin = 1
                 LIMIT 1"
            );
            $saStmt->execute([$userId]);
            $saRow = $saStmt->fetch(PDO::FETCH_ASSOC);
            if ($saRow) {
                $saEmpId = !empty($saRow['employee_id']) ? (int)$saRow['employee_id'] : null;
                $saEmpUnitId = !empty($saRow['employee_business_unit_id']) ? (int)$saRow['employee_business_unit_id'] : null;
                if ($employeeId !== null && $employeeId > 0 && $saEmpId !== null && $saEmpId !== $employeeId) {
                    return [
                        'ok' => false,
                        'code' => 403,
                        'error' => 'Employee identity mismatch for Grooming Salon Worker action.',
                    ];
                }
                return [
                    'ok' => true,
                    'code' => 200,
                    'user_id' => $userId,
                    'employee_id' => $saEmpId,
                    'employee_unit_id' => $saEmpUnitId,
                    'position' => 'Master Stylist',
                    'is_super_admin' => true,
                ];
            }

            return [
                'ok' => false,
                'code' => 403,
                'error' => 'Only active Grooming Services Salon Workers can perform this appointment action.',
            ];
        }

        $resolvedEmpId = (int)$row['employee_id'];
        if ($employeeId !== null && $employeeId > 0 && $resolvedEmpId !== $employeeId) {
            return [
                'ok' => false,
                'code' => 403,
                'error' => 'Employee identity mismatch for Grooming Salon Worker action.',
            ];
        }

        $position = trim((string)($row['position'] ?? ''));
        if (!in_array($position, self::WORKER_POSITIONS, true)) {
            return [
                'ok' => false,
                'code' => 403,
                'error' => 'Your employee position is not authorized to perform Grooming appointment actions.',
            ];
        }

        return [
            'ok' => true,
            'code' => 200,
            'user_id' => $userId,
            'employee_id' => $resolvedEmpId,
            'employee_unit_id' => self::UNIT_ID,
            'position' => $position,
        ];
    }

    /**
     * Authorize an actor for Grooming appointment cancellation (strictly within unit 3).
     *
     * @return array{ok: bool, code: int, error?: string, user_id?: int, employee_id?: ?int, position?: string, role_scope?: string}
     */
    private static function assertAuthorizedGroomingCanceller(
        PDO $db,
        int $userId,
        ?int $employeeId,
        bool $allowReceptionistOrManager
    ): array {
        if ($userId <= 0) {
            return [
                'ok' => false,
                'code' => 403,
                'error' => 'An authenticated Grooming Services employee session is required.',
            ];
        }

        $workerAuth = self::assertAuthorizedSalonWorker($db, $userId, $employeeId);
        if ($workerAuth['ok'] && (empty($workerAuth['is_super_admin']) || !$allowReceptionistOrManager)) {
            $resolvedEmp = isset($workerAuth['employee_id']) && $workerAuth['employee_id'] !== null && (int)$workerAuth['employee_id'] > 0
                ? (int)$workerAuth['employee_id']
                : null;
            return [
                'ok' => true,
                'code' => 200,
                'user_id' => $userId,
                'employee_id' => $resolvedEmp,
                'position' => !empty($workerAuth['is_super_admin']) ? 'System Administrator' : (string)$workerAuth['position'],
                'role_scope' => 'SALON_WORKER',
            ];
        }

        if (!$allowReceptionistOrManager) {
            return $workerAuth;
        }

        $stmt = $db->prepare(
            "SELECT ua.user_account_id, ua.is_super_admin,
                    e.employee_id, e.position, r.role_name
             FROM user_account ua
             LEFT JOIN employee e ON e.user_account_id = ua.user_account_id
                                  AND e.business_unit_id = ?
                                  AND e.employee_status = 'active'
             LEFT JOIN account_role ar ON ar.user_account_id = ua.user_account_id
                                       AND ar.business_unit_id = ?
             LEFT JOIN role r ON r.role_id = ar.role_id
             WHERE ua.user_account_id = ?
               AND ua.account_status = 'active'
               AND (
                   ua.is_super_admin = 1
                   OR (e.employee_id IS NOT NULL AND r.role_name IN ('RECEPTIONIST', 'BUSINESS_MANAGER'))
               )
             LIMIT 1"
        );
        $stmt->execute([self::UNIT_ID, self::UNIT_ID, $userId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$row) {
            return [
                'ok' => false,
                'code' => 403,
                'error' => 'You are not authorized to cancel Grooming Services appointments.',
            ];
        }

        $resolvedEmpId = !empty($row['employee_id']) ? (int)$row['employee_id'] : null;
        if ($employeeId !== null && $employeeId > 0 && $resolvedEmpId !== null && $resolvedEmpId !== $employeeId) {
            return [
                'ok' => false,
                'code' => 403,
                'error' => 'Employee identity mismatch for Grooming appointment cancellation.',
            ];
        }

        $isSuper = !empty($row['is_super_admin']);
        $pos = trim((string)($row['position'] ?? ''));
        if ($pos === '') {
            $pos = $isSuper ? 'System Administrator' : ((string)($row['role_name'] ?? '') === 'BUSINESS_MANAGER' ? 'Business Manager' : 'Receptionist');
        }

        return [
            'ok' => true,
            'code' => 200,
            'user_id' => $userId,
            'employee_id' => $resolvedEmpId,
            'position' => $pos,
            'role_scope' => 'MANAGEMENT',
        ];
    }

    /**
     * Load all non-cancelled services attached to an appointment (performed_service primary,
     * non-declined requested_pet_service fallback) for whole-appointment eligibility verification.
     *
     * @return array<int, array<string, mixed>>
     */
    public static function loadAppointmentServicesForEligibility(PDO $db, int $appointmentId): array
    {
        $psStmt = $db->prepare(
            "SELECT ps.service_id, sv.service_name, sv.service_category, sv.grooming_category,
                    sv.estimated_duration_minutes, ps.performed_price AS price,
                    p.pet_id, p.pet_name, p.species, p.breed, p.sex, p.weight_kg, p.notes
             FROM appointment_pet ap
             JOIN pet p ON p.pet_id = ap.pet_id
             JOIN performed_service ps ON ps.appointment_pet_id = ap.appointment_pet_id
             JOIN service sv ON sv.service_id = ps.service_id
             WHERE ap.appointment_id = ?
               AND ps.performed_status <> 'cancelled'
             ORDER BY p.pet_name, sv.service_name, ps.performed_service_id"
        );
        $psStmt->execute([$appointmentId]);
        $rows = $psStmt->fetchAll(PDO::FETCH_ASSOC);
        if ($rows !== []) {
            return $rows;
        }

        $rpsStmt = $db->prepare(
            "SELECT rps.service_id, sv.service_name, sv.service_category, sv.grooming_category,
                    sv.estimated_duration_minutes, rps.requested_price AS price,
                    p.pet_id, p.pet_name, p.species, p.breed, p.sex, p.weight_kg, p.notes
             FROM appointment_pet ap
             JOIN pet p ON p.pet_id = ap.pet_id
             JOIN requested_pet_service rps ON rps.appointment_pet_id = ap.appointment_pet_id
             JOIN service sv ON sv.service_id = rps.service_id
             WHERE ap.appointment_id = ?
               AND rps.request_status <> 'declined'
             ORDER BY p.pet_name, sv.service_name, rps.requested_pet_service_id"
        );
        $rpsStmt->execute([$appointmentId]);
        return $rpsStmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * Check whether an appointment row represents an accepted/scheduled operational appointment
     * (distinguishing due-today Pending from an unaccepted customer booking request).
     */
    private static function isScheduledOperationalAppointment(array $appt): bool
    {
        return !empty($appt['appointment_begin']) || !empty($appt['confirmed_at']);
    }

    /**
     * Transition a Grooming appointment's overall status atomically for an authorized Salon Worker:
     *   Pending -> In Progress
     *   In Progress -> Completed
     *
     * Enforces:
     * - Unit 3 isolation and Salon Worker RBAC + whole-appointment position eligibility.
     * - Automatic Confirmed -> Pending promotion if scheduled date is today or earlier in unit timezone.
     * - Rejects future Confirmed appointments and unaccepted customer requests.
     * - Row-level FOR UPDATE lock + optimistic status guard (409 on concurrent start/complete).
     * - Atomic transaction / nested savepoint boundary + Audit::record().
     *
     * @return array{
     *   ok: bool,
     *   code: int,
     *   error?: string,
     *   appointment_id?: int,
     *   previous_status?: string,
     *   new_status?: string,
     *   actor_employee_id?: int,
     *   actor_position_snapshot?: string
     * }
     */
    public static function transitionAppointmentStatus(
        PDO $db,
        int $appointmentId,
        string $targetStatus,
        int $actorUserId,
        ?int $actorEmployeeId = null,
        ?DateTimeImmutable $now = null
    ): array {
        if ($appointmentId <= 0) {
            return [
                'ok' => false,
                'code' => 422,
                'error' => 'A valid Grooming appointment is required.',
            ];
        }

        $normalizedTarget = trim($targetStatus);
        if (!in_array($normalizedTarget, ['In Progress', 'Completed'], true)) {
            return [
                'ok' => false,
                'code' => 422,
                'error' => "Invalid target appointment status '{$normalizedTarget}'. Salon Workers may transition appointments only to 'In Progress' or 'Completed'.",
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

        $empId = (isset($auth['employee_id']) && $auth['employee_id'] !== null && (int)$auth['employee_id'] > 0)
            ? (int)$auth['employee_id']
            : null;
        $empUnitId = isset($auth['employee_unit_id']) && $auth['employee_unit_id'] !== null
            ? (int)$auth['employee_unit_id']
            : null;
        $positionSnapshot = (string)$auth['position'];
        $actorLabel = !empty($auth['is_super_admin']) ? 'System Administrator' : $positionSnapshot;
        $tzRes = AppointmentScheduleValidator::resolveUnitTimezoneStrict($db, self::UNIT_ID);
        if (!$tzRes['valid'] || !$tzRes['timezone'] instanceof DateTimeZone) {
            return ['ok' => false, 'code' => 422, 'error' => (string)$tzRes['error']];
        }
        $tz = $tzRes['timezone'];
        $todayLocal = self::todayInTimezone($tz, $now);
        $hasCols = self::hasAppointmentWorkflowColumns($db);

        try {
            $boundary = self::beginAtomicBoundary($db);
        } catch (Throwable) {
            return [
                'ok' => false,
                'code' => 500,
                'error' => 'Unable to establish a transaction boundary for appointment status update. No changes were attempted.',
            ];
        }

        $abortWith = static function (int $code, string $message) use ($db, $boundary): array {
            $cleaned = self::rollbackAtomicBoundary($db, $boundary);
            if (!$cleaned) {
                return [
                    'ok' => false,
                    'code' => 500,
                    'error' => 'Appointment update was rejected and transaction cleanup failed; caller must verify or roll back the active transaction.',
                ];
            }
            return [
                'ok' => false,
                'code' => $code,
                'error' => $message,
            ];
        };

        try {
            $selectCols = $hasCols
                ? 'a.appointment_id, a.business_unit_id, a.appointment_status_id, a.preferred_date, a.appointment_begin, a.confirmed_at, st.status_name'
                : 'a.appointment_id, a.business_unit_id, a.appointment_status_id, a.preferred_date, a.appointment_begin, NULL AS confirmed_at, st.status_name';

            $apptStmt = $db->prepare(
                "SELECT {$selectCols}
                 FROM appointment a
                 JOIN appointment_status st ON st.appointment_status_id = a.appointment_status_id
                 WHERE a.appointment_id = ?
                   AND a.business_unit_id = ?
                 FOR UPDATE"
            );
            $apptStmt->execute([$appointmentId, self::UNIT_ID]);
            $appt = $apptStmt->fetch(PDO::FETCH_ASSOC);

            if (!$appt) {
                return $abortWith(404, 'Grooming appointment not found.');
            }

            $currentStatusId = (int)$appt['appointment_status_id'];
            $currentStatus = (string)$appt['status_name'];
            $scheduledDate = (string)($appt['preferred_date'] ?? '');

            // Evaluate automatic Confirmed -> Pending boundary on scheduled date
            $effectiveStatus = $currentStatus;
            if ($currentStatus === 'Confirmed') {
                if ($scheduledDate !== '' && $scheduledDate <= $todayLocal) {
                    $effectiveStatus = 'Pending';
                } else {
                    return $abortWith(
                        422,
                        'Future Confirmed appointments cannot be started before their scheduled date.'
                    );
                }
            }

            if ($effectiveStatus === 'Pending' && !self::isScheduledOperationalAppointment($appt)) {
                return $abortWith(
                    422,
                    'Unconfirmed customer booking requests cannot be started by Salon Workers.'
                );
            }

            // Enforce whole-appointment position eligibility (all services must be eligible)
            $services = self::loadAppointmentServicesForEligibility($db, $appointmentId);
            if (!self::isPositionEligibleForAppointmentServices($positionSnapshot, $services)) {
                return $abortWith(
                    403,
                    "Your position ({$positionSnapshot}) is not eligible to complete all services on this Grooming appointment."
                );
            }

            if (!self::isValidWorkerAppointmentTransition($effectiveStatus, $normalizedTarget)) {
                return $abortWith(
                    422,
                    "Invalid appointment transition from '{$effectiveStatus}' to '{$normalizedTarget}'."
                );
            }

            $targetIdStmt = $db->prepare('SELECT appointment_status_id FROM appointment_status WHERE status_name = ? LIMIT 1');
            $targetIdStmt->execute([$normalizedTarget]);
            $targetStatusId = (int)($targetIdStmt->fetchColumn() ?: 0);
            if ($targetStatusId <= 0) {
                return $abortWith(500, "Appointment status '{$normalizedTarget}' is not configured.");
            }

            if ($normalizedTarget === 'In Progress') {
                if ($hasCols) {
                    $updStmt = $db->prepare(
                        'UPDATE appointment
                         SET appointment_status_id = ?,
                             confirmed_at = COALESCE(confirmed_at, appointment_begin, updated_at, created_at),
                             started_at = COALESCE(started_at, UTC_TIMESTAMP()),
                             started_by_employee_id = COALESCE(started_by_employee_id, ?),
                             updated_at = UTC_TIMESTAMP()
                         WHERE appointment_id = ?
                           AND business_unit_id = ?
                           AND appointment_status_id = ?'
                    );
                    $updStmt->execute([$targetStatusId, $empId, $appointmentId, self::UNIT_ID, $currentStatusId]);
                } else {
                    $updStmt = $db->prepare(
                        'UPDATE appointment
                         SET appointment_status_id = ?,
                             updated_at = UTC_TIMESTAMP()
                         WHERE appointment_id = ?
                           AND business_unit_id = ?
                           AND appointment_status_id = ?'
                    );
                    $updStmt->execute([$targetStatusId, $appointmentId, self::UNIT_ID, $currentStatusId]);
                }
            } else {
                if ($hasCols) {
                    $updStmt = $db->prepare(
                        'UPDATE appointment
                         SET appointment_status_id = ?,
                             completed_at = COALESCE(completed_at, UTC_TIMESTAMP()),
                             completed_by_employee_id = COALESCE(completed_by_employee_id, ?),
                             appointment_end = COALESCE(appointment_end, UTC_TIMESTAMP()),
                             updated_at = UTC_TIMESTAMP()
                         WHERE appointment_id = ?
                           AND business_unit_id = ?
                           AND appointment_status_id = ?'
                    );
                    $updStmt->execute([$targetStatusId, $empId, $appointmentId, self::UNIT_ID, $currentStatusId]);
                } else {
                    $updStmt = $db->prepare(
                        'UPDATE appointment
                         SET appointment_status_id = ?,
                             appointment_end = COALESCE(appointment_end, UTC_TIMESTAMP()),
                             updated_at = UTC_TIMESTAMP()
                         WHERE appointment_id = ?
                           AND business_unit_id = ?
                           AND appointment_status_id = ?'
                    );
                    $updStmt->execute([$targetStatusId, $appointmentId, self::UNIT_ID, $currentStatusId]);
                }
            }

            if ($updStmt->rowCount() !== 1) {
                return $abortWith(
                    409,
                    'This appointment was already updated by a concurrent request. Please refresh and try again.'
                );
            }

            // Record appointment-level Grooming Salon Worker participation when actor has a unit-3 employee record
            // (appointment_grooming_participant enforces composite FK (employee_id, business_unit_id=3))
            if ($empId !== null && $empUnitId === self::UNIT_ID) {
                $partStmt = $db->prepare(
                    'INSERT INTO appointment_grooming_participant (
                         appointment_id, business_unit_id, employee_id,
                         position_snapshot, first_participated_at, last_participated_at
                     ) VALUES (?, ?, ?, ?, UTC_TIMESTAMP(), UTC_TIMESTAMP())
                     ON DUPLICATE KEY UPDATE
                         last_participated_at = GREATEST(last_participated_at, VALUES(last_participated_at)),
                         updated_at = CURRENT_TIMESTAMP'
                );
                $partStmt->execute([$appointmentId, self::UNIT_ID, $empId, $positionSnapshot]);
            }

            $actionCode = $normalizedTarget === 'In Progress'
                ? 'grooming.appointment.start'
                : 'grooming.appointment.complete';
            $actorSuffix = $empId !== null ? " (employee #{$empId})" : " (user #{$actorUserId})";
            Audit::record(
                $db,
                $actionCode,
                "Grooming appointment #{$appointmentId} status changed from {$effectiveStatus} to {$normalizedTarget} by {$actorLabel}{$actorSuffix}.",
                self::UNIT_ID,
                $actorUserId,
                $empId,
                $effectiveStatus,
                $normalizedTarget,
                'appointment',
                $appointmentId
            );

            self::commitAtomicBoundary($db, $boundary);

            return [
                'ok' => true,
                'code' => 200,
                'appointment_id' => $appointmentId,
                'previous_status' => $effectiveStatus,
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
                    ? 'Unable to update appointment status due to a system error. Changes were rolled back.'
                    : 'Unable to update appointment status and automatic rollback cleanup failed; caller must verify or roll back the active transaction.',
            ];
        }
    }

    /**
     * Cancel a Grooming appointment atomically with one of the three mandatory reasons:
     *   - Customer cancelled appointment
     *   - Customer did not show up
     *   - Rescheduled
     *
     * Rules enforced server-side:
     * - Only Confirmed and Pending appointments may be cancelled.
     * - In Progress and Completed appointments cannot be cancelled (422).
     * - Repeated cancellation attempts return 409 without creating duplicate records or overwriting
     *   the original reason, actor, or timestamp.
     * - Rescheduled does NOT create a replacement appointment.
     * - No separate No-Show status is used.
     *
     * @return array{
     *   ok: bool,
     *   code: int,
     *   error?: string,
     *   appointment_id?: int,
     *   previous_status?: string,
     *   new_status?: string,
     *   cancellation_reason?: string,
     *   actor_employee_id?: ?int,
     *   actor_position_snapshot?: string
     * }
     */
    public static function cancelGroomingAppointment(
        PDO $db,
        int $appointmentId,
        ?string $reason,
        int $actorUserId,
        ?int $actorEmployeeId = null,
        bool $allowReceptionistOrManager = false,
        ?DateTimeImmutable $now = null
    ): array {
        if ($appointmentId <= 0) {
            return [
                'ok' => false,
                'code' => 422,
                'error' => 'A valid Grooming appointment is required.',
            ];
        }

        $cleanReason = trim((string)($reason ?? ''));
        if (!self::isValidCancellationReason($cleanReason)) {
            return [
                'ok' => false,
                'code' => 422,
                'error' => 'Select a valid cancellation reason: Customer cancelled appointment, Customer did not show up, or Rescheduled.',
            ];
        }

        $auth = self::assertAuthorizedGroomingCanceller($db, $actorUserId, $actorEmployeeId, $allowReceptionistOrManager);
        if (!$auth['ok']) {
            return [
                'ok' => false,
                'code' => (int)$auth['code'],
                'error' => (string)$auth['error'],
            ];
        }

        $empId = $auth['employee_id'] !== null ? (int)$auth['employee_id'] : null;
        $positionSnapshot = (string)$auth['position'];
        $roleScope = (string)$auth['role_scope'];
        $hasCols = self::hasAppointmentWorkflowColumns($db);

        try {
            $boundary = self::beginAtomicBoundary($db);
        } catch (Throwable) {
            return [
                'ok' => false,
                'code' => 500,
                'error' => 'Unable to establish a transaction boundary for appointment cancellation. No changes were attempted.',
            ];
        }

        $abortWith = static function (int $code, string $message) use ($db, $boundary): array {
            $cleaned = self::rollbackAtomicBoundary($db, $boundary);
            if (!$cleaned) {
                return [
                    'ok' => false,
                    'code' => 500,
                    'error' => 'Cancellation was rejected and transaction cleanup failed; caller must verify or roll back the active transaction.',
                ];
            }
            return [
                'ok' => false,
                'code' => $code,
                'error' => $message,
            ];
        };

        try {
            $selectCols = $hasCols
                ? 'a.appointment_id, a.business_unit_id, a.appointment_status_id, a.preferred_date, a.appointment_begin, a.confirmed_at, a.notes, a.cancellation_reason, st.status_name'
                : 'a.appointment_id, a.business_unit_id, a.appointment_status_id, a.preferred_date, a.appointment_begin, NULL AS confirmed_at, a.notes, NULL AS cancellation_reason, st.status_name';

            $apptStmt = $db->prepare(
                "SELECT {$selectCols}
                 FROM appointment a
                 JOIN appointment_status st ON st.appointment_status_id = a.appointment_status_id
                 WHERE a.appointment_id = ?
                   AND a.business_unit_id = ?
                 FOR UPDATE"
            );
            $apptStmt->execute([$appointmentId, self::UNIT_ID]);
            $appt = $apptStmt->fetch(PDO::FETCH_ASSOC);

            if (!$appt) {
                return $abortWith(404, 'Grooming appointment not found.');
            }

            $currentStatusId = (int)$appt['appointment_status_id'];
            $currentStatus = (string)$appt['status_name'];

            if ($currentStatus === 'Cancelled') {
                return $abortWith(409, 'This appointment has already been cancelled.');
            }

            if (!self::isCancellableStatus($currentStatus)) {
                return $abortWith(
                    422,
                    "Appointments in '{$currentStatus}' status cannot be cancelled. Only Confirmed and Pending appointments can be cancelled."
                );
            }

            if ($roleScope === 'SALON_WORKER') {
                if (!self::isScheduledOperationalAppointment($appt)) {
                    return $abortWith(
                        422,
                        'Unconfirmed customer booking requests cannot be cancelled by Salon Workers.'
                    );
                }
                $services = self::loadAppointmentServicesForEligibility($db, $appointmentId);
                if (!self::isPositionEligibleForAppointmentServices($positionSnapshot, $services)) {
                    return $abortWith(
                        403,
                        "Your position ({$positionSnapshot}) is not eligible to manage or cancel this Grooming appointment."
                    );
                }
            }

            $cancelledIdStmt = $db->prepare("SELECT appointment_status_id FROM appointment_status WHERE status_name = 'Cancelled' LIMIT 1");
            $cancelledIdStmt->execute();
            $cancelledStatusId = (int)($cancelledIdStmt->fetchColumn() ?: 0);
            if ($cancelledStatusId <= 0) {
                return $abortWith(500, "Appointment status 'Cancelled' is not configured.");
            }

            $cancelTsUtc = ($now ?? new DateTimeImmutable('now', new DateTimeZone('UTC')))->format('Y-m-d H:i:s');
            $existingNotes = trim((string)($appt['notes'] ?? ''));
            $cancelTag = "[Cancelled by {$positionSnapshot} at {$cancelTsUtc} UTC — Reason: {$cleanReason}]";
            $updatedNotes = $existingNotes !== '' ? ($existingNotes . "\n" . $cancelTag) : $cancelTag;

            if ($hasCols) {
                $updStmt = $db->prepare(
                    'UPDATE appointment
                     SET appointment_status_id = ?,
                         cancellation_reason = ?,
                         cancelled_by_user_id = ?,
                         cancelled_by_employee_id = ?,
                         cancelled_at = ?,
                         notes = ?,
                         updated_at = UTC_TIMESTAMP()
                     WHERE appointment_id = ?
                       AND business_unit_id = ?
                       AND appointment_status_id = ?'
                );
                $updStmt->execute([
                    $cancelledStatusId,
                    $cleanReason,
                    $actorUserId,
                    $empId,
                    $cancelTsUtc,
                    $updatedNotes,
                    $appointmentId,
                    self::UNIT_ID,
                    $currentStatusId,
                ]);
            } else {
                $updStmt = $db->prepare(
                    'UPDATE appointment
                     SET appointment_status_id = ?,
                         notes = ?,
                         updated_at = UTC_TIMESTAMP()
                     WHERE appointment_id = ?
                       AND business_unit_id = ?
                       AND appointment_status_id = ?'
                );
                $updStmt->execute([
                    $cancelledStatusId,
                    $updatedNotes,
                    $appointmentId,
                    self::UNIT_ID,
                    $currentStatusId,
                ]);
            }

            if ($updStmt->rowCount() !== 1) {
                return $abortWith(
                    409,
                    'This appointment was already modified by a concurrent request. Please refresh and try again.'
                );
            }

            // Atomically cancel unfinished performed_service rows (pending / in_progress) and log each actual transition
            $psLockStmt = $db->prepare(
                "SELECT ps.performed_service_id, ps.appointment_pet_id, ps.performed_status
                 FROM performed_service ps
                 JOIN appointment_pet ap ON ap.appointment_pet_id = ps.appointment_pet_id
                 WHERE ap.appointment_id = ?
                   AND ps.performed_status IN ('pending', 'in_progress')
                 ORDER BY ps.performed_service_id ASC
                 FOR UPDATE"
            );
            $psLockStmt->execute([$appointmentId]);
            $eligibleServices = $psLockStmt->fetchAll(PDO::FETCH_ASSOC);

            if ($eligibleServices !== []) {
                $psUpdStmt = $db->prepare(
                    "UPDATE performed_service
                     SET performed_status = 'cancelled', updated_at = UTC_TIMESTAMP()
                     WHERE performed_service_id = ?
                       AND performed_status = ?"
                );
                $psLogStmt = $db->prepare(
                    "INSERT INTO performed_service_progress_log (
                         performed_service_id, appointment_pet_id, appointment_id, business_unit_id,
                         previous_status, new_status,
                         actor_user_id, actor_employee_id, actor_position_snapshot,
                         is_correction, correction_reason, notes
                     ) VALUES (?, ?, ?, ?, ?, 'cancelled', ?, ?, ?, 0, NULL, ?)"
                );
                $psLogNote = "Appointment cancelled: {$cleanReason}";

                foreach ($eligibleServices as $psRow) {
                    $psId = (int)$psRow['performed_service_id'];
                    $apId = (int)$psRow['appointment_pet_id'];
                    $prevPsStatus = (string)$psRow['performed_status'];

                    $psUpdStmt->execute([$psId, $prevPsStatus]);
                    if ($psUpdStmt->rowCount() !== 1) {
                        return $abortWith(
                            409,
                            'A service on this appointment was modified by a concurrent request. Please refresh and try again.'
                        );
                    }

                    $psLogStmt->execute([
                        $psId,
                        $apId,
                        $appointmentId,
                        self::UNIT_ID,
                        $prevPsStatus,
                        $actorUserId,
                        $empId,
                        $positionSnapshot,
                        $psLogNote,
                    ]);
                }
            }

            Audit::record(
                $db,
                'grooming.appointment.cancelled',
                "Grooming appointment #{$appointmentId} cancelled from {$currentStatus} by {$positionSnapshot}" . ($empId !== null ? " (employee #{$empId})" : '') . ". Reason: {$cleanReason}",
                self::UNIT_ID,
                $actorUserId,
                $empId,
                $currentStatus,
                'Cancelled',
                'appointment',
                $appointmentId
            );

            self::commitAtomicBoundary($db, $boundary);

            return [
                'ok' => true,
                'code' => 200,
                'appointment_id' => $appointmentId,
                'previous_status' => $currentStatus,
                'new_status' => 'Cancelled',
                'cancellation_reason' => $cleanReason,
                'cancelled_at' => $cancelTsUtc,
                'actor_employee_id' => $empId,
                'actor_position_snapshot' => $positionSnapshot,
            ];
        } catch (Throwable) {
            $cleaned = self::rollbackAtomicBoundary($db, $boundary);
            return [
                'ok' => false,
                'code' => 500,
                'error' => $cleaned
                    ? 'Unable to cancel appointment due to a system error. Changes were rolled back.'
                    : 'Unable to cancel appointment and automatic rollback cleanup failed; caller must verify or roll back the active transaction.',
            ];
        }
    }

    /**
     * Load active (Pending and In Progress only) Grooming appointments eligible for a Salon Worker.
     * Automatically transitions due Confirmed appointments to Pending first.
     * Excludes future Confirmed, unaccepted online requests, Completed, and Cancelled appointments.
     *
     * @return array<int, array<string, mixed>>
     */
    public static function loadSalonWorkerActiveAppointments(
        PDO $db,
        string $workerPosition,
        ?DateTimeImmutable $now = null
    ): array {
        self::syncDueConfirmedAppointmentsToPending($db, $now);

        [$eligSql, $eligParams] = self::buildWorkerAppointmentEligibilitySql($workerPosition, 'a');
        $hasCols = self::hasAppointmentWorkflowColumns($db);
        $scheduledCond = $hasCols
            ? '(a.confirmed_at IS NOT NULL OR a.appointment_begin IS NOT NULL)'
            : 'a.appointment_begin IS NOT NULL';

        $sql = "SELECT a.appointment_id, a.business_unit_id, a.preferred_date, a.preferred_time,
                       a.appointment_begin, a.appointment_end, a.created_at, a.notes,
                       st.status_name,
                       CONCAT(c.first_name, ' ', c.last_name) AS customer_name,
                       (SELECT GROUP_CONCAT(DISTINCT p.pet_name ORDER BY p.pet_name SEPARATOR ', ')
                        FROM appointment_pet ap
                        JOIN pet p ON p.pet_id = ap.pet_id
                        WHERE ap.appointment_id = a.appointment_id) AS pets,
                       (SELECT GROUP_CONCAT(DISTINCT sv.service_name ORDER BY sv.service_name SEPARATOR ', ')
                        FROM appointment_pet ap2
                        LEFT JOIN performed_service ps2 ON ps2.appointment_pet_id = ap2.appointment_pet_id AND ps2.performed_status <> 'cancelled'
                        LEFT JOIN requested_pet_service rps2 ON rps2.appointment_pet_id = ap2.appointment_pet_id AND rps2.request_status <> 'declined'
                        JOIN service sv ON sv.service_id = COALESCE(ps2.service_id, rps2.service_id)
                        WHERE ap2.appointment_id = a.appointment_id) AS services_summary
                FROM appointment a
                JOIN appointment_status st ON st.appointment_status_id = a.appointment_status_id
                JOIN customer c ON c.customer_id = a.customer_id
                WHERE a.business_unit_id = ?
                  AND st.status_name IN ('Pending', 'In Progress')
                  AND (st.status_name = 'In Progress' OR {$scheduledCond})
                  AND {$eligSql}
                ORDER BY (st.status_name = 'In Progress') DESC, a.preferred_date ASC, COALESCE(a.preferred_time, '09:00:00') ASC, a.appointment_id ASC";

        $stmt = $db->prepare($sql);
        $stmt->execute(array_merge([self::UNIT_ID], $eligParams));
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * Load the Salon Worker Overview data:
     * - Exactly 3 appointment-level trackers (distinct appointment counts, never performed services):
     *   1. completed_all_time
     *   2. pending_today
     *   3. completed_today
     * - Active appointments (Pending and In Progress only) eligible for the worker's position.
     *
     * @return array{
     *   completed_all_time: int,
     *   pending_today: int,
     *   completed_today: int,
     *   active_appointments: array<int, array<string, mixed>>,
     *   timezone: string,
     *   today_local: string
     * }
     */
    public static function loadSalonWorkerOverview(
        PDO $db,
        string $workerPosition,
        ?DateTimeImmutable $now = null
    ): array {
        self::syncDueConfirmedAppointmentsToPending($db, $now);

        $tz = self::resolveUnitTimezone($db, self::UNIT_ID);
        $todayLocal = self::todayInTimezone($tz, $now);
        $bounds = self::utcBoundsForLocalDate($todayLocal, $tz);
        $hasCols = self::hasAppointmentWorkflowColumns($db);

        [$eligSql, $eligParams] = self::buildWorkerAppointmentEligibilitySql($workerPosition, 'a');
        $scheduledCond = $hasCols
            ? '(a.confirmed_at IS NOT NULL OR a.appointment_begin IS NOT NULL)'
            : 'a.appointment_begin IS NOT NULL';
        $completedExpr = $hasCols
            ? 'COALESCE(a.completed_at, a.appointment_end, a.updated_at)'
            : 'COALESCE(a.appointment_end, a.updated_at)';

        // 1. Completed Appointments — All Time (distinct appointments)
        $allTimeStmt = $db->prepare(
            "SELECT COUNT(DISTINCT a.appointment_id)
             FROM appointment a
             JOIN appointment_status st ON st.appointment_status_id = a.appointment_status_id
             WHERE a.business_unit_id = ?
               AND st.status_name = 'Completed'
               AND {$eligSql}"
        );
        $allTimeStmt->execute(array_merge([self::UNIT_ID], $eligParams));
        $completedAllTime = (int)$allTimeStmt->fetchColumn();

        // 2. Pending Appointments — Today (distinct scheduled Pending appointments for today in unit timezone)
        $pendTodayStmt = $db->prepare(
            "SELECT COUNT(DISTINCT a.appointment_id)
             FROM appointment a
             JOIN appointment_status st ON st.appointment_status_id = a.appointment_status_id
             WHERE a.business_unit_id = ?
               AND st.status_name = 'Pending'
               AND {$scheduledCond}
               AND a.preferred_date = ?
               AND {$eligSql}"
        );
        $pendTodayStmt->execute(array_merge([self::UNIT_ID, $todayLocal], $eligParams));
        $pendingToday = (int)$pendTodayStmt->fetchColumn();

        // 3. Completed Appointments — Today (distinct appointments completed within local midnight-to-midnight UTC bounds)
        $compTodayStmt = $db->prepare(
            "SELECT COUNT(DISTINCT a.appointment_id)
             FROM appointment a
             JOIN appointment_status st ON st.appointment_status_id = a.appointment_status_id
             WHERE a.business_unit_id = ?
               AND st.status_name = 'Completed'
               AND {$completedExpr} >= ?
               AND {$completedExpr} < ?
               AND {$eligSql}"
        );
        $compTodayStmt->execute(array_merge([self::UNIT_ID, $bounds['start_utc'], $bounds['end_utc']], $eligParams));
        $completedToday = (int)$compTodayStmt->fetchColumn();

        $activeAppointments = self::loadSalonWorkerActiveAppointments($db, $workerPosition, $now);

        return [
            'completed_all_time' => $completedAllTime,
            'pending_today' => $pendingToday,
            'completed_today' => $completedToday,
            'active_appointments' => $activeAppointments,
            'timezone' => $tz->getName(),
            'today_local' => $todayLocal,
        ];
    }

    /**
     * Parse appointment.notes for customer-facing display without exposing internal proposal/decline
     * bracket markers or billing JSON blobs, while preserving the underlying DB column untouched.
     *
     * @return array{
     *   customer_notes: string,
     *   proposal: ?array{proposed_at: string, proposed_date: string, proposed_time: string, explanation: string},
     *   customer_counter_proposal: ?array{proposed_at: string, proposed_date: string, proposed_time: string, note: string},
     *   decline: ?array{declined_at: string, reason: string}
     * }
     */
    public static function parseCustomerAppointmentNotes(?string $rawNotes): array
    {
        $text = trim((string)($rawNotes ?? ''));
        if ($text === '') {
            return [
                'customer_notes' => '',
                'receptionist_notes' => '',
                'display_notes' => '',
                'proposal' => null,
                'customer_counter_proposal' => null,
                'decline' => null,
                'pet_complaints' => [],
                'reason_for_visit' => '',
                'preferred_payment_method' => '',
            ];
        }

        $proposal = null;
        $counterProposal = null;
        $decline = null;
        $cleanLines = [];
        $petComplaints = [];
        $reasonForVisit = '';
        $preferredPaymentMethod = '';
        $receptionistNotes = '';

        // If the entire string is pure JSON, decode it directly
        if (str_starts_with($text, '{')) {
            $decodedWhole = json_decode($text, true);
            if (is_array($decodedWhole)) {
                $reasonForVisit = trim((string)($decodedWhole['reason_for_visit'] ?? ($decodedWhole['chief_complaint'] ?? '')));
                $preferredPaymentMethod = strtolower(trim((string)($decodedWhole['preferred_payment_method'] ?? '')));
                $receptionistNotes = trim((string)($decodedWhole['receptionist_notes'] ?? ''));
                if (!empty($decodedWhole['pet_complaints']) && is_array($decodedWhole['pet_complaints'])) {
                    $petComplaints = $decodedWhole['pet_complaints'];
                }
                $text = trim((string)($decodedWhole['customer_notes'] ?? ($decodedWhole['raw'] ?? '')));
            }
        }

        if ($text !== '') {
        $lines = preg_split('/\R/', $text) ?: [];
        foreach ($lines as $line) {
            $trimmed = trim($line);
            if ($trimmed === '') {
                continue;
            }

            // If a line is structured JSON (e.g., medical/grooming booking payload before appended proposal markers), parse & never leak raw JSON
            if (str_starts_with($trimmed, '{')) {
                $decodedLine = json_decode($trimmed, true);
                if (is_array($decodedLine)) {
                    if ($reasonForVisit === '') {
                        $reasonForVisit = trim((string)($decodedLine['reason_for_visit'] ?? ($decodedLine['chief_complaint'] ?? '')));
                    }
                    if ($preferredPaymentMethod === '') {
                        $preferredPaymentMethod = strtolower(trim((string)($decodedLine['preferred_payment_method'] ?? '')));
                    }
                    if ($receptionistNotes === '') {
                        $receptionistNotes = trim((string)($decodedLine['receptionist_notes'] ?? ''));
                    }
                    if ($petComplaints === [] && !empty($decodedLine['pet_complaints']) && is_array($decodedLine['pet_complaints'])) {
                        $petComplaints = $decodedLine['pet_complaints'];
                    }
                    $cn = trim((string)($decodedLine['customer_notes'] ?? ($decodedLine['raw'] ?? '')));
                    if ($cn !== '') {
                        $cleanLines[] = $cn;
                    }
                    continue;
                }
            }

            // Grooming Receptionist proposal marker:
            // [Proposed by Receptionist: <when> -> New Date: <date>, New Time: <time>. Note: <explanation>]
            if (preg_match('/^\[Proposed by Receptionist:\s*(.*?)\s*->\s*New Date:\s*([^,\]]+),\s*New Time:\s*([^\.\]]+)\.\s*Note:\s*(.*?)\]$/i', $trimmed, $m)) {
                $proposal = [
                    'proposed_at' => trim($m[1]),
                    'proposed_date' => trim($m[2]),
                    'proposed_time' => trim($m[3]),
                    'explanation' => trim($m[4]),
                ];
                continue;
            }

            // Customer counter-proposal marker:
            // [Counter-Proposed by Customer: <when> -> New Date: <date>, New Time: <time>. Note: <note>]
            if (preg_match('/^\[Counter-Proposed by Customer:\s*(.*?)\s*->\s*New Date:\s*([^,\]]+),\s*New Time:\s*([^\.\]]+)\.\s*Note:\s*(.*?)\]$/i', $trimmed, $m)) {
                $counterProposal = [
                    'proposed_at' => trim($m[1]),
                    'proposed_date' => trim($m[2]),
                    'proposed_time' => trim($m[3]),
                    'note' => trim($m[4]),
                ];
                continue;
            }

            // Veterinary Clinic proposal marker (strip internal syntax safely if viewed on shared show page)
            if (preg_match('/^\[Proposed Alternative Schedule by Receptionist:\s*(.*?)\s*->\s*Proposed Date:\s*([^,\]]+),\s*Proposed Time:\s*([^\.\]]+)\.\s*Note:\s*(.*?)\]$/i', $trimmed, $m)) {
                $proposal = [
                    'proposed_at' => trim($m[1]),
                    'proposed_date' => trim($m[2]),
                    'proposed_time' => trim($m[3]),
                    'explanation' => trim($m[4]),
                ];
                continue;
            }

            // Receptionist decline marker:
            // [Declined by Receptionist: <when>. Reason: <reason>]
            if (preg_match('/^\[Declined by Receptionist:\s*(.*?)\.\s*Reason:\s*(.*?)\]$/i', $trimmed, $m)) {
                $decline = [
                    'declined_at' => trim($m[1]),
                    'reason' => trim($m[2]),
                ];
                continue;
            }

            $cleanLines[] = $trimmed;
        }
        }

        $customerNotes = implode("\n", $cleanLines);
        $displayNotes = $customerNotes !== '' ? $customerNotes : $receptionistNotes;

        return [
            'customer_notes' => $customerNotes,
            'receptionist_notes' => $receptionistNotes,
            'display_notes' => $displayNotes,
            'proposal' => $proposal,
            'customer_counter_proposal' => $counterProposal,
            'decline' => $decline,
            'pet_complaints' => $petComplaints,
            'reason_for_visit' => $reasonForVisit,
            'preferred_payment_method' => $preferredPaymentMethod,
        ];
    }

    /**
     * Compute actual service duration (in minutes) for a Grooming appointment using its
     * correlated active pet-service occurrences (performed services plus any unseeded requested services).
     */
    public static function calculateAppointmentDurationMinutes(PDO $db, int $appointmentId): int
    {
        return AppointmentScheduleValidator::calculateAppointmentDuration($db, $appointmentId, 60);
    }

    /**
     * Shared atomic Grooming appointment confirmation workflow used by both:
     * - Customer accepting a Receptionist-proposed schedule ($actorRole = 'customer')
     * - Receptionist accepting a Pending / Awaiting Customer Response request ($actorRole = 'receptionist')
     *
     * Enforces:
     * - Unit 3 isolation and (for customers) strict customer_id ownership.
     * - Status eligibility:
     *     * customer: ONLY 'Awaiting Customer Response' with appointment_begin IS NULL (never Pending/Confirmed/Cancelled).
     *     * receptionist: 'Pending' or 'Awaiting Customer Response' with appointment_begin IS NULL.
     * - Schedule revalidation via AppointmentScheduleValidator::validateAppointment() with FOR UPDATE lock.
     * - Actual service duration calculation for appointment_begin and appointment_end.
     * - Optimistic guarded status UPDATE (prevents double confirmation under concurrent requests).
     * - Idempotent performed_service seeding via StaffController::seedMissingGroomingPerformedServices().
     * - Atomic Audit::record() inside the transaction boundary.
     *
     * @return array{
     *   ok: bool,
     *   code: int,
     *   error?: string,
     *   appointment_id?: int,
     *   preferred_date?: string,
     *   preferred_time?: string,
     *   appointment_begin?: string,
     *   appointment_end?: string,
     *   duration_minutes?: int
     * }
     */
    public static function confirmGroomingAppointment(
        PDO $db,
        int $appointmentId,
        int $actorUserId,
        string $actorRole = 'receptionist',
        ?int $customerId = null,
        ?DateTimeImmutable $now = null,
        ?string $assignedTime = null
    ): array {
        if ($appointmentId <= 0) {
            return ['ok' => false, 'code' => 404, 'error' => 'Appointment not found.'];
        }
        $role = strtolower(trim($actorRole));
        if (!in_array($role, ['customer', 'receptionist'], true)) {
            return ['ok' => false, 'code' => 403, 'error' => 'Unsupported confirmation actor.'];
        }
        if ($role === 'customer' && ($customerId === null || $customerId <= 0)) {
            return ['ok' => false, 'code' => 403, 'error' => 'Authenticated customer account is required.'];
        }

        $tzRes = AppointmentScheduleValidator::resolveUnitTimezoneStrict($db, self::UNIT_ID);
        if (!$tzRes['valid'] || !$tzRes['timezone'] instanceof DateTimeZone) {
            return ['ok' => false, 'code' => 422, 'error' => (string)$tzRes['error']];
        }
        $tz = $tzRes['timezone'];
        $todayLocal = self::todayInTimezone($tz, $now);
        $hasCols = self::hasAppointmentWorkflowColumns($db);

        try {
            $boundary = self::beginAtomicBoundary($db);
        } catch (Throwable) {
            return [
                'ok' => false,
                'code' => 500,
                'error' => 'Unable to establish a transaction boundary to confirm this appointment. Please try again.',
            ];
        }

        $abortWith = static function (int $code, string $message) use ($db, $boundary): array {
            $cleaned = self::rollbackAtomicBoundary($db, $boundary);
            if (!$cleaned) {
                return [
                    'ok' => false,
                    'code' => 500,
                    'error' => 'Confirmation was rejected and transaction cleanup failed; please refresh and verify.',
                ];
            }
            return ['ok' => false, 'code' => $code, 'error' => $message];
        };

        try {
            // Lock appointment row first to read authoritative ownership, status, and proposed schedule
            $apptStmt = $db->prepare(
                "SELECT a.*, st.status_name
                 FROM appointment a
                 JOIN appointment_status st ON st.appointment_status_id = a.appointment_status_id
                 WHERE a.appointment_id = ?
                   AND a.business_unit_id = ?
                 FOR UPDATE"
            );
            $apptStmt->execute([$appointmentId, self::UNIT_ID]);
            $appt = $apptStmt->fetch(PDO::FETCH_ASSOC);

            if (!$appt) {
                return $abortWith(404, 'Grooming appointment not found.');
            }

            if ($role === 'customer' && (int)$appt['customer_id'] !== $customerId) {
                return $abortWith(403, 'You are not authorized to accept a schedule proposal for this appointment.');
            }

            $currentStatus = (string)($appt['status_name'] ?? '');
            $currentStatusId = (int)$appt['appointment_status_id'];
            $alreadyScheduled = !empty($appt['appointment_begin']);

            if ($role === 'customer') {
                if ($currentStatus === 'Confirmed' || $alreadyScheduled) {
                    return $abortWith(409, 'This proposed schedule has already been accepted and confirmed.');
                }
                if ($currentStatus !== 'Awaiting Customer Response') {
                    return $abortWith(422, 'Only appointments awaiting your response to a proposed schedule can be accepted here.');
                }
            } else {
                if ($alreadyScheduled || !in_array($currentStatus, ['Pending', 'Awaiting Customer Response'], true)) {
                    return $abortWith(409, 'Appointment request is not eligible for acceptance.');
                }
            }

            $targetDate = trim((string)($appt['preferred_date'] ?? ''));
            $rawTime = trim((string)($appt['preferred_time'] ?? ''));
            $needsPreferredTimeWrite = false;
            if ($role === 'customer') {
                $dObj = DateTimeImmutable::createFromFormat('!Y-m-d', $targetDate, $tz);
                if (!$dObj || $dObj->format('Y-m-d') !== $targetDate) {
                    return $abortWith(422, 'The proposed appointment date is invalid. Please contact the receptionist.');
                }
                if ($targetDate < $todayLocal) {
                    return $abortWith(422, 'This proposed schedule date has already passed. Please contact the receptionist for a new time.');
                }
                if ($rawTime === '' || !preg_match('/^([01]\d|2[0-3]):[0-5]\d(:[0-5]\d)?$/', $rawTime)) {
                    return $abortWith(422, 'The proposed appointment time is missing or invalid. Please contact the receptionist.');
                }
                $targetTime = strlen($rawTime) === 5 ? $rawTime . ':00' : $rawTime;
            } else {
                $effectiveTime = $rawTime !== '' ? $rawTime : trim((string)($assignedTime ?? ''));
                if ($effectiveTime === '' || !preg_match('/^([01]\d|2[0-3]):[0-5]\d(:[0-5]\d)?$/', $effectiveTime)) {
                    return $abortWith(
                        422,
                        'Please set a valid start time before accepting this appointment request.'
                    );
                }
                $targetTime = strlen($effectiveTime) === 5 ? $effectiveTime . ':00' : $effectiveTime;
                $needsPreferredTimeWrite = ($rawTime === '');
            }

            $durationMinutes = self::calculateAppointmentDurationMinutes($db, $appointmentId);

            // Revalidate schedule availability atomically with business_settings FOR UPDATE lock
            $valResult = AppointmentScheduleValidator::validateAppointment(
                $db,
                self::UNIT_ID,
                $targetDate,
                $targetTime,
                $durationMinutes,
                $appointmentId,
                null,
                true
            );
            if (!$valResult['valid']) {
                return $abortWith(
                    409,
                    $role === 'customer'
                        ? ('This proposed schedule is no longer available: ' . (string)$valResult['error'])
                        : ("Cannot accept appointment #{$appointmentId}: " . (string)$valResult['error'])
                );
            }

            $confirmedStatusId = (int)$db->query(
                "SELECT appointment_status_id FROM appointment_status WHERE status_name = 'Confirmed' LIMIT 1"
            )->fetchColumn();
            if ($confirmedStatusId <= 0) {
                return $abortWith(500, 'Confirmed appointment status is not configured.');
            }

            $beginDt = $valResult['start_dt']->format('Y-m-d H:i:s');
            $endDt = $valResult['end_dt']->format('Y-m-d H:i:s');

            if ($needsPreferredTimeWrite) {
                if ($hasCols) {
                    $upStmt = $db->prepare(
                        "UPDATE appointment
                         SET appointment_status_id = ?,
                             preferred_time = ?,
                             appointment_begin = ?,
                             appointment_end = ?,
                             confirmed_at = COALESCE(confirmed_at, UTC_TIMESTAMP()),
                             updated_at = NOW()
                         WHERE appointment_id = ?
                           AND business_unit_id = ?
                           AND appointment_status_id = ?
                           AND appointment_begin IS NULL"
                    );
                } else {
                    $upStmt = $db->prepare(
                        "UPDATE appointment
                         SET appointment_status_id = ?,
                             preferred_time = ?,
                             appointment_begin = ?,
                             appointment_end = ?,
                             updated_at = NOW()
                         WHERE appointment_id = ?
                           AND business_unit_id = ?
                           AND appointment_status_id = ?
                           AND appointment_begin IS NULL"
                    );
                }
                $upStmt->execute([
                    $confirmedStatusId,
                    $targetTime,
                    $beginDt,
                    $endDt,
                    $appointmentId,
                    self::UNIT_ID,
                    $currentStatusId,
                ]);
            } else {
                if ($hasCols) {
                    $upStmt = $db->prepare(
                        "UPDATE appointment
                         SET appointment_status_id = ?,
                             appointment_begin = ?,
                             appointment_end = ?,
                             confirmed_at = COALESCE(confirmed_at, UTC_TIMESTAMP()),
                             updated_at = NOW()
                         WHERE appointment_id = ?
                           AND business_unit_id = ?
                           AND appointment_status_id = ?
                           AND appointment_begin IS NULL"
                    );
                } else {
                    $upStmt = $db->prepare(
                        "UPDATE appointment
                         SET appointment_status_id = ?,
                             appointment_begin = ?,
                             appointment_end = ?,
                             updated_at = NOW()
                         WHERE appointment_id = ?
                           AND business_unit_id = ?
                           AND appointment_status_id = ?
                           AND appointment_begin IS NULL"
                    );
                }
                $upStmt->execute([
                    $confirmedStatusId,
                    $beginDt,
                    $endDt,
                    $appointmentId,
                    self::UNIT_ID,
                    $currentStatusId,
                ]);
            }

            if ($upStmt->rowCount() !== 1) {
                return $abortWith(409, 'This appointment was already confirmed or updated by another request. Please refresh.');
            }

            // Idempotently seed missing performed_service records with performer_employee_id = NULL
            StaffController::seedMissingGroomingPerformedServices($db, $appointmentId);

            $actionCode = $role === 'customer'
                ? 'grooming.appointment.proposal_accepted'
                : 'grooming.appointment.accept';
            $summary = $role === 'customer'
                ? "Customer accepted proposed Grooming schedule for appointment #{$appointmentId} ({$targetDate} {$targetTime}, {$durationMinutes} min)."
                : "Accepted Grooming appointment request #{$appointmentId} for {$targetDate} {$targetTime} ({$durationMinutes} min).";

            Audit::record(
                $db,
                $actionCode,
                $summary,
                self::UNIT_ID,
                $actorUserId > 0 ? $actorUserId : null,
                null,
                $currentStatus,
                'Confirmed',
                'appointment',
                $appointmentId
            );

            self::commitAtomicBoundary($db, $boundary);
        } catch (Throwable) {
            $cleaned = self::rollbackAtomicBoundary($db, $boundary);
            return [
                'ok' => false,
                'code' => 500,
                'error' => $cleaned
                    ? 'Unable to confirm this appointment due to a system error. Changes were rolled back.'
                    : 'Unable to confirm this appointment and automatic rollback cleanup failed.',
            ];
        }

        // Promote to operational Pending if confirmed date is today in unit timezone
        self::syncDueConfirmedAppointmentsToPending($db, $now);

        return [
            'ok' => true,
            'code' => 200,
            'appointment_id' => $appointmentId,
            'preferred_date' => $targetDate,
            'preferred_time' => $targetTime,
            'appointment_begin' => $beginDt,
            'appointment_end' => $endDt,
            'duration_minutes' => $durationMinutes,
        ];
    }

    /**
     * Customer counter-proposal for a Grooming appointment currently in 'Awaiting Customer Response'.
     *
     * Enforces:
     * - Unit 3 isolation and strict customer_id ownership.
     * - Status MUST be 'Awaiting Customer Response' with appointment_begin IS NULL.
     * - Proposed date is today or future in unit timezone; valid 24h time; operating hours (if configured);
     *   and AppointmentScheduleValidator::validateAppointment() availability check under FOR UPDATE lock.
     * - Transitions status back to 'Pending' (still unscheduled — hidden from Salon Workers, visible in
     *   Receptionist's Appointment Requests inbox for review), updates preferred_date/preferred_time,
     *   preserves existing notes with a structured customer counter-proposal marker, and records Audit::record().
     *
     * @return array{
     *   ok: bool,
     *   code: int,
     *   error?: string,
     *   appointment_id?: int,
     *   preferred_date?: string,
     *   preferred_time?: string,
     *   duration_minutes?: int
     * }
     */
    public static function customerProposeGroomingSchedule(
        PDO $db,
        int $appointmentId,
        int $actorUserId,
        int $customerId,
        string $proposedDate,
        string $proposedTime,
        string $proposalNote = '',
        ?DateTimeImmutable $now = null
    ): array {
        if ($appointmentId <= 0) {
            return ['ok' => false, 'code' => 404, 'error' => 'Appointment not found.'];
        }
        if ($customerId <= 0) {
            return ['ok' => false, 'code' => 403, 'error' => 'Authenticated customer account is required.'];
        }

        $tzRes = AppointmentScheduleValidator::resolveUnitTimezoneStrict($db, self::UNIT_ID);
        if (!$tzRes['valid'] || !$tzRes['timezone'] instanceof DateTimeZone) {
            return ['ok' => false, 'code' => 422, 'error' => (string)$tzRes['error']];
        }
        $tz = $tzRes['timezone'];
        $todayLocal = self::todayInTimezone($tz, $now);

        $cleanDate = trim($proposedDate);
        $dObj = DateTimeImmutable::createFromFormat('!Y-m-d', $cleanDate, $tz);
        if (!$dObj || $dObj->format('Y-m-d') !== $cleanDate) {
            return ['ok' => false, 'code' => 422, 'error' => 'Enter a valid proposed date (YYYY-MM-DD).'];
        }
        if ($cleanDate < $todayLocal) {
            return ['ok' => false, 'code' => 422, 'error' => 'Choose today or a future date for your proposed schedule.'];
        }

        $rawTime = trim($proposedTime);
        if ($rawTime === '' || !preg_match('/^([01]\d|2[0-3]):[0-5]\d(:[0-5]\d)?$/', $rawTime)) {
            return ['ok' => false, 'code' => 422, 'error' => 'Enter a valid proposed time.'];
        }
        $cleanTime = strlen($rawTime) === 5 ? $rawTime . ':00' : $rawTime;

        $cleanNote = trim($proposalNote);
        if (mb_strlen($cleanNote) > 300) {
            return ['ok' => false, 'code' => 422, 'error' => 'Your message must be 300 characters or fewer.'];
        }

        try {
            $boundary = self::beginAtomicBoundary($db);
        } catch (Throwable) {
            return [
                'ok' => false,
                'code' => 500,
                'error' => 'Unable to establish a transaction boundary for your schedule proposal. Please try again.',
            ];
        }

        $abortWith = static function (int $code, string $message) use ($db, $boundary): array {
            $cleaned = self::rollbackAtomicBoundary($db, $boundary);
            if (!$cleaned) {
                return [
                    'ok' => false,
                    'code' => 500,
                    'error' => 'Schedule proposal could not be saved and transaction cleanup failed; please refresh.',
                ];
            }
            return ['ok' => false, 'code' => $code, 'error' => $message];
        };

        try {
            $apptStmt = $db->prepare(
                "SELECT a.*, st.status_name
                 FROM appointment a
                 JOIN appointment_status st ON st.appointment_status_id = a.appointment_status_id
                 WHERE a.appointment_id = ?
                   AND a.business_unit_id = ?
                 FOR UPDATE"
            );
            $apptStmt->execute([$appointmentId, self::UNIT_ID]);
            $appt = $apptStmt->fetch(PDO::FETCH_ASSOC);

            if (!$appt) {
                return $abortWith(404, 'Grooming appointment not found.');
            }
            if ((int)$appt['customer_id'] !== $customerId) {
                return $abortWith(403, 'You are not authorized to propose a schedule for this appointment.');
            }

            $currentStatus = (string)($appt['status_name'] ?? '');
            $currentStatusId = (int)$appt['appointment_status_id'];
            if ($currentStatus === 'Confirmed' || !empty($appt['appointment_begin'])) {
                return $abortWith(409, 'This appointment has already been confirmed and cannot be counter-proposed here.');
            }
            if ($currentStatus !== 'Awaiting Customer Response') {
                return $abortWith(422, 'You can only propose a different time when the appointment is awaiting your response.');
            }

            $durationMinutes = self::calculateAppointmentDurationMinutes($db, $appointmentId);

            // Validate availability of the customer's proposed schedule under business_settings lock
            $valResult = AppointmentScheduleValidator::validateAppointment(
                $db,
                self::UNIT_ID,
                $cleanDate,
                $cleanTime,
                $durationMinutes,
                $appointmentId,
                null,
                true
            );
            if (!$valResult['valid']) {
                return $abortWith(409, 'That time is not available: ' . (string)$valResult['error']);
            }

            $pendingStatusId = (int)$db->query(
                "SELECT appointment_status_id FROM appointment_status WHERE status_name = 'Pending' LIMIT 1"
            )->fetchColumn();
            if ($pendingStatusId <= 0) {
                return $abortWith(500, 'Pending appointment status is not configured.');
            }

            $existingNotes = trim((string)($appt['notes'] ?? ''));
            $nowLocal = ($now ?? new DateTimeImmutable('now', new DateTimeZone('UTC')))->setTimezone($tz);
            $shortTime = substr($cleanTime, 0, 5);
            $marker = '[Counter-Proposed by Customer: ' . $nowLocal->format('M j, Y g:i A')
                . " -> New Date: {$cleanDate}, New Time: {$shortTime}. Note: "
                . ($cleanNote !== '' ? $cleanNote : 'Customer suggested a different schedule') . ']';
            $updatedNotes = $existingNotes !== '' ? ($existingNotes . "\n" . $marker) : $marker;

            $upStmt = $db->prepare(
                "UPDATE appointment
                 SET appointment_status_id = ?,
                     preferred_date = ?,
                     preferred_time = ?,
                     notes = ?,
                     updated_at = NOW()
                 WHERE appointment_id = ?
                   AND business_unit_id = ?
                   AND appointment_status_id = ?
                   AND appointment_begin IS NULL"
            );
            $upStmt->execute([
                $pendingStatusId,
                $cleanDate,
                $cleanTime,
                $updatedNotes,
                $appointmentId,
                self::UNIT_ID,
                $currentStatusId,
            ]);

            if ($upStmt->rowCount() !== 1) {
                return $abortWith(409, 'This appointment was already updated by another request. Please refresh.');
            }

            Audit::record(
                $db,
                'grooming.appointment.customer_counter_proposed',
                "Customer counter-proposed Grooming schedule for appointment #{$appointmentId}: {$cleanDate} {$shortTime} ({$durationMinutes} min).",
                self::UNIT_ID,
                $actorUserId > 0 ? $actorUserId : null,
                null,
                $currentStatus,
                'Pending',
                'appointment',
                $appointmentId
            );

            self::commitAtomicBoundary($db, $boundary);

            return [
                'ok' => true,
                'code' => 200,
                'appointment_id' => $appointmentId,
                'preferred_date' => $cleanDate,
                'preferred_time' => $cleanTime,
                'duration_minutes' => $durationMinutes,
            ];
        } catch (Throwable) {
            $cleaned = self::rollbackAtomicBoundary($db, $boundary);
            return [
                'ok' => false,
                'code' => 500,
                'error' => $cleaned
                    ? 'Unable to send your proposed schedule due to a system error. Changes were rolled back.'
                    : 'Unable to send your proposed schedule and automatic rollback cleanup failed.',
            ];
        }
    }
}
