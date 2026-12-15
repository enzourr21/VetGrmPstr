<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\Database;
use App\Models\AppointmentScheduleValidator;
use App\Models\Audit;
use DateTimeImmutable;
use DateTimeZone;
use PDO;
use PDOException;
use RuntimeException;
use Throwable;

/**
 * Employee Attendance Foundation Service.
 *
 * Manages:
 * - Separated attendance check-in request lifecycle (`employee_attendance_request`)
 *   and daily approved attendance status (`employee_attendance`).
 * - Three canonical daily statuses:
 *     * `not_checked_in`    -> "Not Checked-in" (no approved attendance row for today)
 *     * `free`              -> "Free" (attendance approved, not occupied by a task)
 *     * `occupied_on_duty`  -> "Occupied / On-Duty" (reserved for future operational integration)
 * - Fail-closed business-unit timezone and operating-hours enforcement using existing
 *   `business_settings.timezone` and `operating_hours` tables (never PHP server date or UTC date).
 * - Transactional row-locked submission, manager approval/rejection (same-unit BUSINESS_MANAGER
 *   or DB-verified active global System Administrator; strictly blocks self-approval), and dedicated
 *   Business Manager self-confirmation for their own unit.
 */
final class EmployeeAttendanceService
{
    public const STATUS_NOT_CHECKED_IN = 'not_checked_in';
    public const STATUS_FREE = 'free';
    public const STATUS_OCCUPIED_ON_DUTY = 'occupied_on_duty';
    public const STATUS_CHECKED_OUT = 'checked_out';

    public const CHECKOUT_TYPE_MANUAL_EARLY = 'MANUAL_EARLY';
    public const CHECKOUT_TYPE_AUTO = 'AUTO';
    public const AUTO_CHECKOUT_GRACE_MINUTES = 30;
    public const DEFAULT_TIMEZONE = 'Asia/Manila';

    public const REQ_PENDING = 'pending';
    public const REQ_APPROVED = 'approved';
    public const REQ_REJECTED = 'rejected';

    public const SOURCE_MANAGER_APPROVED = 'manager_approved';
    public const SOURCE_MANAGER_SELF_CONFIRM = 'manager_self_confirm';

    public const ERR_NOT_FOUND = 404;
    public const ERR_FORBIDDEN = 403;
    public const ERR_CONFLICT = 409;
    public const ERR_UNPROCESSABLE = 422;

    /**
     * Canonical operational interfaces that can be attributed on attendance requests/records
     * when a System Administrator submits attendance while operating an interface.
     *
     * @var array<string, array{business_unit_id:int, role_label:string}>
     */
    public const OPERATIONAL_INTERFACES = [
        'petstore-receptionist' => [
            'business_unit_id' => 1,
            'role_label' => 'Receptionist',
        ],
        'vetclinic-receptionist' => [
            'business_unit_id' => 2,
            'role_label' => 'Receptionist',
        ],
        'vetclinic-lead-vet' => [
            'business_unit_id' => 2,
            'role_label' => 'Lead Vet',
        ],
        'vetclinic-associate-vet' => [
            'business_unit_id' => 2,
            'role_label' => 'Associate Vet',
        ],
        'vetclinic-vet-nurse' => [
            'business_unit_id' => 2,
            'role_label' => 'Vet Nurse',
        ],
        'vetclinic-vet-assistant' => [
            'business_unit_id' => 2,
            'role_label' => 'Vet Assistant',
        ],
        'grooming-receptionist' => [
            'business_unit_id' => 3,
            'role_label' => 'Receptionist',
        ],
        'grooming-salon-worker' => [
            'business_unit_id' => 3,
            'role_label' => 'Salon Worker',
        ],
    ];

    /**
     * Resolve a canonical operational interface key to its business unit and attributed role label.
     *
     * @return array{interface_key:string, business_unit_id:int, role_label:string}|null
     */
    public static function resolveOperationalInterface(?string $interfaceKey): ?array
    {
        $clean = strtolower(trim((string)$interfaceKey));
        if ($clean === '' || !isset(self::OPERATIONAL_INTERFACES[$clean])) {
            return null;
        }
        $meta = self::OPERATIONAL_INTERFACES[$clean];
        return [
            'interface_key' => $clean,
            'business_unit_id' => (int)$meta['business_unit_id'],
            'role_label' => (string)$meta['role_label'],
        ];
    }

    private PDO $db;

    public function __construct(?PDO $db = null)
    {
        $this->db = $db ?? Database::pdo();
    }

    public static function statusLabel(string $status): string
    {
        return match ($status) {
            self::STATUS_FREE => 'Free',
            self::STATUS_OCCUPIED_ON_DUTY => 'Occupied / On-Duty',
            self::STATUS_CHECKED_OUT => 'Checked Out',
            default => 'Not Checked-in',
        };
    }

    /**
     * Zero-cron lazy auto check-out reconciliation.
     *
     * Finds all open shifts (`check_out_time IS NULL`), looks up each shift date's
     * configured business closing time in the unit's timezone (default `Asia/Manila`),
     * computes `cutoff = closing_time + 30 minutes` (or end-of-day cutoff when closed
     * or unconfigured), and closes expired shifts with:
     *   - `check_out_time` = exact `cutoff` (stored in UTC, matching `checked_in_at`)
     *   - `check_out_type` = `'AUTO'`
     *   - `checked_out_by` = `NULL`
     *
     * Idempotent and safe to invoke lazily on gate checks and Attendance page loads.
     */
    public static function reconcileExpiredShifts(PDO $pdo, ?DateTimeImmutable $now = null): int
    {
        $utcTz = new DateTimeZone('UTC');
        $nowUtc = $now !== null ? $now->setTimezone($utcTz) : new DateTimeImmutable('now', $utcTz);

        try {
            $openStmt = $pdo->query(
                'SELECT attendance_id, employee_id, business_unit_id, attendance_date, checked_in_at
                 FROM employee_attendance
                 WHERE check_out_time IS NULL'
            );
            $openRows = $openStmt ? ($openStmt->fetchAll(PDO::FETCH_ASSOC) ?: []) : [];
        } catch (Throwable) {
            // Gracefully no-op if migration 050 has not been applied yet.
            return 0;
        }

        if ($openRows === []) {
            return 0;
        }

        $unitTzCache = [];
        $unitHoursCache = [];
        $ohStmt = $pdo->prepare(
            'SELECT is_open, close_time
             FROM operating_hours
             WHERE business_unit_id = ? AND day_of_week = ?
             LIMIT 1'
        );
        $updStmt = $pdo->prepare(
            "UPDATE employee_attendance
             SET check_out_time = ?,
                 check_out_type = 'AUTO',
                 checked_out_by = NULL,
                 updated_at = NOW()
             WHERE attendance_id = ?
               AND check_out_time IS NULL"
        );

        $closedCount = 0;
        foreach ($openRows as $row) {
            $attendanceId = (int)($row['attendance_id'] ?? 0);
            $unitId = (int)($row['business_unit_id'] ?? 0);
            $attendanceDate = trim((string)($row['attendance_date'] ?? ''));
            if ($attendanceId <= 0 || $unitId <= 0 || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $attendanceDate)) {
                continue;
            }

            if (!array_key_exists($unitId, $unitTzCache)) {
                $tzRes = AppointmentScheduleValidator::resolveUnitTimezoneStrict($pdo, $unitId);
                $unitTzCache[$unitId] = ($tzRes['valid'] && $tzRes['timezone'] instanceof DateTimeZone)
                    ? $tzRes['timezone']
                    : new DateTimeZone(self::DEFAULT_TIMEZONE);
            }
            $tz = $unitTzCache[$unitId];

            $shiftDateDt = DateTimeImmutable::createFromFormat('!Y-m-d', $attendanceDate, $tz);
            if (!$shiftDateDt instanceof DateTimeImmutable) {
                continue;
            }
            $dayOfWeek = (int)$shiftDateDt->format('N');
            $ohKey = "{$unitId}:{$dayOfWeek}";
            if (!array_key_exists($ohKey, $unitHoursCache)) {
                try {
                    $ohStmt->execute([$unitId, $dayOfWeek]);
                    $unitHoursCache[$ohKey] = $ohStmt->fetch(PDO::FETCH_ASSOC) ?: null;
                } catch (Throwable) {
                    $unitHoursCache[$ohKey] = null;
                }
            }
            $oh = $unitHoursCache[$ohKey];

            $cutoffLocal = null;
            if (is_array($oh) && !empty($oh['is_open'])) {
                $closeTime = AppointmentScheduleValidator::normalizeTimeString(
                    isset($oh['close_time']) ? (string)$oh['close_time'] : null
                );
                if ($closeTime !== null) {
                    $closeDt = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', "{$attendanceDate} {$closeTime}", $tz);
                    if ($closeDt instanceof DateTimeImmutable) {
                        $cutoffLocal = $closeDt->modify('+' . self::AUTO_CHECKOUT_GRACE_MINUTES . ' minutes');
                    }
                }
            }

            // Fallback cleanly to end-of-day cutoff if day is marked closed or has no closing time.
            if (!$cutoffLocal instanceof DateTimeImmutable) {
                $cutoffLocal = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', "{$attendanceDate} 23:59:59", $tz);
            }
            if (!$cutoffLocal instanceof DateTimeImmutable) {
                continue;
            }

            $cutoffUtc = $cutoffLocal->setTimezone($utcTz);
            if ($nowUtc >= $cutoffUtc) {
                $updStmt->execute([$cutoffUtc->format('Y-m-d H:i:s'), $attendanceId]);
                if ($updStmt->rowCount() === 1) {
                    $closedCount++;
                }
            }
        }

        return $closedCount;
    }

    /**
     * Business Manager early check-out (`MANUAL_EARLY`) for a currently checked-in employee.
     *
     * Authorization: Strictly an active `BUSINESS_MANAGER` scoped to `$businessUnitId`.
     * Immediately closes the open shift (`check_out_time IS NULL`), blocking the employee
     * from operational actions for the rest of the shift.
     *
     * @return array{
     *   attendance_id:int,
     *   employee_id:int,
     *   business_unit_id:int,
     *   attendance_date:string,
     *   check_out_time:string,
     *   check_out_type:string,
     *   checked_out_by:int,
     *   check_out_reason:?string
     * }
     */
    public function earlyCheckOutEmployee(
        int $attendanceId,
        int $businessUnitId,
        int $actorUserId,
        ?string $reason = null,
        ?DateTimeImmutable $now = null
    ): array {
        $cleanReason = self::normalizeOptionalNote($reason, 'Early check-out reason');
        $this->assertTopLevelTransaction('Business Manager early check-out');

        // Reconcile expired shifts lazily before attempting manual early check-out.
        self::reconcileExpiredShifts($this->db, $now);

        $utcTz = new DateTimeZone('UTC');
        $utcInstant = $now !== null ? $now->setTimezone($utcTz) : new DateTimeImmutable('now', $utcTz);
        $utcNow = $utcInstant->format('Y-m-d H:i:s');

        $this->db->exec('SET TRANSACTION ISOLATION LEVEL READ COMMITTED');
        $this->db->beginTransaction();
        try {
            // Require an active same-unit BUSINESS_MANAGER or DB-verified active global System Administrator.
            $managerEmpId = $this->assertAuthorizedAttendanceDeciderInTransaction($actorUserId, $businessUnitId);

            $attStmt = $this->db->prepare(
                'SELECT attendance_id, employee_id, business_unit_id, attendance_date, attendance_status, check_out_time
                 FROM employee_attendance
                 WHERE attendance_id = ?
                 FOR UPDATE'
            );
            $attStmt->execute([$attendanceId]);
            $att = $attStmt->fetch(PDO::FETCH_ASSOC);

            if (!$att) {
                throw new RuntimeException("Attendance record #{$attendanceId} was not found.", self::ERR_NOT_FOUND);
            }
            if ((int)$att['business_unit_id'] !== $businessUnitId) {
                throw new RuntimeException(
                    'Access denied: you can only early check-out employees belonging to your assigned business unit.',
                    self::ERR_FORBIDDEN
                );
            }
            if ($att['check_out_time'] !== null) {
                throw new RuntimeException(
                    'This employee shift has already been checked out.',
                    self::ERR_CONFLICT
                );
            }

            $targetEmpId = (int)$att['employee_id'];
            $attDate = (string)$att['attendance_date'];

            $upd = $this->db->prepare(
                "UPDATE employee_attendance
                 SET check_out_time = ?,
                     check_out_type = 'MANUAL_EARLY',
                     checked_out_by = ?,
                     check_out_reason = ?,
                     updated_at = NOW()
                 WHERE attendance_id = ?
                   AND business_unit_id = ?
                   AND check_out_time IS NULL"
            );
            $upd->execute([$utcNow, $managerEmpId, $cleanReason, $attendanceId, $businessUnitId]);
            if ($upd->rowCount() !== 1) {
                throw new RuntimeException('This employee shift was already checked out concurrently.', self::ERR_CONFLICT);
            }

            $actorLabel = $managerEmpId !== null ? "employee #{$managerEmpId}" : "user #{$actorUserId}";
            Audit::record(
                $this->db,
                'attendance.manual_early_checkout',
                "Authorized manager ({$actorLabel}) performed manual early check-out for employee #{$targetEmpId} (attendance #{$attendanceId}, {$attDate})."
                . ($cleanReason !== null ? " Reason: {$cleanReason}" : ''),
                $businessUnitId,
                $actorUserId,
                $targetEmpId,
                "attendance:{$attendanceId}; status:{$att['attendance_status']}; check_out_time:NULL",
                "attendance:{$attendanceId}; check_out_type:MANUAL_EARLY; check_out_time:{$utcNow}; checked_out_by:" . ($managerEmpId !== null ? (string)$managerEmpId : 'NULL'),
                'employee_attendance',
                $attendanceId <= 4294967295 ? $attendanceId : null
            );

            $this->db->commit();

            return [
                'attendance_id' => $attendanceId,
                'employee_id' => $targetEmpId,
                'business_unit_id' => $businessUnitId,
                'attendance_date' => $attDate,
                'check_out_time' => $utcNow,
                'check_out_type' => self::CHECKOUT_TYPE_MANUAL_EARLY,
                'checked_out_by' => $managerEmpId,
                'check_out_reason' => $cleanReason,
            ];
        } catch (Throwable $e) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $e;
        }
    }

    /**
     * Undo a recorded check-out for an employee's current-day shift, restoring their active
     * checked-in status (`check_out_time = NULL`) and immediately re-enabling operational actions.
     *
     * Authorization: Active same-unit BUSINESS_MANAGER or active global System Administrator.
     *
     * @return array{
     *   attendance_id:int,
     *   employee_id:int,
     *   business_unit_id:int,
     *   attendance_date:string,
     *   attendance_status:string
     * }
     */
    public function undoCheckOut(
        int $attendanceId,
        int $businessUnitId,
        int $actorUserId,
        ?DateTimeImmutable $now = null
    ): array {
        $this->assertTopLevelTransaction('Undo check-out');

        $this->db->exec('SET TRANSACTION ISOLATION LEVEL READ COMMITTED');
        $this->db->beginTransaction();
        try {
            $deciderEmpId = $this->assertAuthorizedAttendanceDeciderInTransaction($actorUserId, $businessUnitId);

            $attStmt = $this->db->prepare(
                'SELECT attendance_id, employee_id, business_unit_id, attendance_date, attendance_status,
                        check_out_time, check_out_type, checked_out_by, check_out_reason
                 FROM employee_attendance
                 WHERE attendance_id = ?
                 FOR UPDATE'
            );
            $attStmt->execute([$attendanceId]);
            $att = $attStmt->fetch(PDO::FETCH_ASSOC);

            if (!$att) {
                throw new RuntimeException("Attendance record #{$attendanceId} was not found.", self::ERR_NOT_FOUND);
            }
            if ((int)$att['business_unit_id'] !== $businessUnitId) {
                throw new RuntimeException(
                    'Access denied: you can only undo check-outs for employees belonging to your assigned business unit.',
                    self::ERR_FORBIDDEN
                );
            }
            if ($att['check_out_time'] === null) {
                throw new RuntimeException(
                    'This employee shift is not currently checked out.',
                    self::ERR_CONFLICT
                );
            }

            $tzRes = AppointmentScheduleValidator::resolveUnitTimezoneStrict($this->db, $businessUnitId);
            $tz = ($tzRes['valid'] && $tzRes['timezone'] instanceof DateTimeZone)
                ? $tzRes['timezone']
                : new DateTimeZone(self::DEFAULT_TIMEZONE);
            $utcTz = new DateTimeZone('UTC');
            $nowUtc = $now !== null ? $now->setTimezone($utcTz) : new DateTimeImmutable('now', $utcTz);
            $todayBusinessDate = $nowUtc->setTimezone($tz)->format('Y-m-d');
            $attDate = (string)$att['attendance_date'];

            if ($attDate !== $todayBusinessDate) {
                throw new RuntimeException(
                    "Check-out for {$attDate} can only be undone on the same business day ({$todayBusinessDate}).",
                    self::ERR_CONFLICT
                );
            }

            $upd = $this->db->prepare(
                "UPDATE employee_attendance
                 SET check_out_time = NULL,
                     check_out_type = NULL,
                     checked_out_by = NULL,
                     check_out_reason = NULL,
                     updated_at = NOW()
                 WHERE attendance_id = ?
                   AND business_unit_id = ?
                   AND check_out_time IS NOT NULL"
            );
            $upd->execute([$attendanceId, $businessUnitId]);
            if ($upd->rowCount() !== 1) {
                throw new RuntimeException('This check-out was already undone concurrently.', self::ERR_CONFLICT);
            }

            $targetEmpId = (int)$att['employee_id'];
            $actorLabel = $deciderEmpId !== null ? "employee #{$deciderEmpId}" : "user #{$actorUserId}";
            Audit::record(
                $this->db,
                'attendance.checkout_undone',
                "Authorized manager ({$actorLabel}) undid check-out for employee #{$targetEmpId} (attendance #{$attendanceId}, {$attDate}); active shift restored.",
                $businessUnitId,
                $actorUserId,
                $targetEmpId,
                "attendance:{$attendanceId}; check_out_type:{$att['check_out_type']}; check_out_time:{$att['check_out_time']}",
                "attendance:{$attendanceId}; status:{$att['attendance_status']}; check_out_time:NULL",
                'employee_attendance',
                $attendanceId <= 4294967295 ? $attendanceId : null
            );

            $this->db->commit();

            return [
                'attendance_id' => $attendanceId,
                'employee_id' => $targetEmpId,
                'business_unit_id' => $businessUnitId,
                'attendance_date' => $attDate,
                'attendance_status' => (string)$att['attendance_status'],
            ];
        } catch (Throwable $e) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $e;
        }
    }

    /**
     * Check whether `$userId` holds an active BUSINESS_MANAGER role in any active business unit
     * (used to exempt Business Managers from the Checked-In Operational Gate).
     */
    public function userHasAnyActiveBusinessManagerRole(int $userId): bool
    {
        if ($userId <= 0) {
            return false;
        }
        $stmt = $this->db->prepare(
            "SELECT 1
             FROM user_account ua
             JOIN employee e ON e.user_account_id = ua.user_account_id
                              AND e.employee_status = 'active'
             JOIN account_role ar ON ar.user_account_id = ua.user_account_id
             JOIN role r ON r.role_id = ar.role_id
                         AND r.role_name = 'BUSINESS_MANAGER'
             JOIN business_unit bu ON bu.business_unit_id = ar.business_unit_id
                                   AND bu.business_unit_status = 'active'
             WHERE ua.user_account_id = ?
               AND ua.account_status = 'active'
             LIMIT 1"
        );
        $stmt->execute([$userId]);
        return $stmt->fetchColumn() !== false;
    }

    /**
     * Resolve the business unit's current local date/time and validate that the unit is open
     * right now within its configured operating hours in its configured IANA timezone.
     *
     * Fails closed whenever timezone or operating-hours configuration is missing, incomplete,
     * invalid, marked closed, or outside open/close bounds.
     *
     * @return array{
     *   valid:bool,
     *   business_date:?string,
     *   timezone_name:?string,
     *   local_now:?string,
     *   utc_now:string,
     *   day_name:?string,
     *   is_open:bool,
     *   open_time:?string,
     *   close_time:?string,
     *   error:?string,
     *   rule:?string
     * }
     */
    public static function resolveBusinessUnitWindow(
        PDO $db,
        int $businessUnitId,
        ?DateTimeImmutable $now = null
    ): array {
        $utcTz = new DateTimeZone('UTC');
        $utcInstant = $now !== null ? $now->setTimezone($utcTz) : new DateTimeImmutable('now', $utcTz);
        $utcNowStr = $utcInstant->format('Y-m-d H:i:s');

        $tzRes = AppointmentScheduleValidator::resolveUnitTimezoneStrict($db, $businessUnitId);
        if (!$tzRes['valid'] || !$tzRes['timezone'] instanceof DateTimeZone) {
            return [
                'valid' => false,
                'business_date' => null,
                'timezone_name' => $tzRes['timezone_name'],
                'local_now' => null,
                'utc_now' => $utcNowStr,
                'day_name' => null,
                'is_open' => false,
                'open_time' => null,
                'close_time' => null,
                'error' => (string)($tzRes['error'] ?? 'Business unit timezone is not configured.'),
                'rule' => 'timezone',
            ];
        }

        $tz = $tzRes['timezone'];
        $tzName = (string)$tzRes['timezone_name'];
        $localNow = $utcInstant->setTimezone($tz);
        $businessDate = $localNow->format('Y-m-d');
        $localNowStr = $localNow->format('Y-m-d H:i:s');
        $dayOfWeek = (int)$localNow->format('N'); // 1 = Monday .. 7 = Sunday
        $dayName = AppointmentScheduleValidator::DAY_NAMES[$dayOfWeek] ?? $localNow->format('l');

        try {
            $ohStmt = $db->prepare(
                'SELECT is_open, open_time, close_time, day_name
                 FROM operating_hours
                 WHERE business_unit_id = ? AND day_of_week = ?
                 LIMIT 1'
            );
            $ohStmt->execute([$businessUnitId, $dayOfWeek]);
            $oh = $ohStmt->fetch(PDO::FETCH_ASSOC);
        } catch (Throwable) {
            return [
                'valid' => false,
                'business_date' => $businessDate,
                'timezone_name' => $tzName,
                'local_now' => $localNowStr,
                'utc_now' => $utcNowStr,
                'day_name' => $dayName,
                'is_open' => false,
                'open_time' => null,
                'close_time' => null,
                'error' => "Unable to load operating hours for {$dayName}. Attendance actions are blocked until operating hours are configured.",
                'rule' => 'operating_hours_config',
            ];
        }

        if (!$oh) {
            return [
                'valid' => false,
                'business_date' => $businessDate,
                'timezone_name' => $tzName,
                'local_now' => $localNowStr,
                'utc_now' => $utcNowStr,
                'day_name' => $dayName,
                'is_open' => false,
                'open_time' => null,
                'close_time' => null,
                'error' => "Operating hours are not configured for {$dayName}. Attendance actions are blocked until a Business Manager configures weekly operating hours.",
                'rule' => 'operating_hours_config',
            ];
        }

        if (empty($oh['is_open'])) {
            return [
                'valid' => false,
                'business_date' => $businessDate,
                'timezone_name' => $tzName,
                'local_now' => $localNowStr,
                'utc_now' => $utcNowStr,
                'day_name' => $dayName,
                'is_open' => false,
                'open_time' => null,
                'close_time' => null,
                'error' => "This business unit is closed on {$dayName}s. Attendance check-in and approvals are not permitted on closed days.",
                'rule' => 'closed_day',
            ];
        }

        $openTime = AppointmentScheduleValidator::normalizeTimeString(isset($oh['open_time']) ? (string)$oh['open_time'] : null);
        $closeTime = AppointmentScheduleValidator::normalizeTimeString(isset($oh['close_time']) ? (string)$oh['close_time'] : null);
        if ($openTime === null || $closeTime === null) {
            return [
                'valid' => false,
                'business_date' => $businessDate,
                'timezone_name' => $tzName,
                'local_now' => $localNowStr,
                'utc_now' => $utcNowStr,
                'day_name' => $dayName,
                'is_open' => false,
                'open_time' => $openTime,
                'close_time' => $closeTime,
                'error' => "Operating hours for {$dayName} are incomplete or invalid. Please contact a Business Manager.",
                'rule' => 'operating_hours_config',
            ];
        }

        $openDt = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', "{$businessDate} {$openTime}", $tz);
        $closeDt = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', "{$businessDate} {$closeTime}", $tz);
        if (!$openDt || !$closeDt || $closeDt <= $openDt) {
            return [
                'valid' => false,
                'business_date' => $businessDate,
                'timezone_name' => $tzName,
                'local_now' => $localNowStr,
                'utc_now' => $utcNowStr,
                'day_name' => $dayName,
                'is_open' => false,
                'open_time' => $openTime,
                'close_time' => $closeTime,
                'error' => "Operating hours for {$dayName} have an invalid open/close range. Please contact a Business Manager.",
                'rule' => 'operating_hours_config',
            ];
        }

        if ($localNow < $openDt || $localNow > $closeDt) {
            $openLabel = $openDt->format('g:i A');
            $closeLabel = $closeDt->format('g:i A');
            return [
                'valid' => false,
                'business_date' => $businessDate,
                'timezone_name' => $tzName,
                'local_now' => $localNowStr,
                'utc_now' => $utcNowStr,
                'day_name' => $dayName,
                'is_open' => true,
                'open_time' => $openTime,
                'close_time' => $closeTime,
                'error' => "Attendance actions are only permitted during {$dayName} operating hours ({$openLabel} – {$closeLabel}, {$tzName}).",
                'rule' => 'outside_operating_hours',
            ];
        }

        return [
            'valid' => true,
            'business_date' => $businessDate,
            'timezone_name' => $tzName,
            'local_now' => $localNowStr,
            'utc_now' => $utcNowStr,
            'day_name' => $dayName,
            'is_open' => true,
            'open_time' => $openTime,
            'close_time' => $closeTime,
            'error' => null,
            'rule' => null,
        ];
    }

    /**
     * Submit an employee's attendance check-in request for the current business day.
     *
     * - Fails closed on missing/invalid timezone or operating hours, closed days, or outside operating hours.
     * - Does NOT create an `employee_attendance` row (employee remains `Not Checked-in` while pending).
     * - Prevents duplicate pending requests and blocks same-day re-submission after approval or rejection.
     *
     * @return array{
     *   request_id:int,
     *   employee_id:int,
     *   business_unit_id:int,
     *   attendance_date:string,
     *   request_status:string,
     *   requested_at:string,
     *   attendance_status:string
     * }
     */
    public function submitCheckInRequest(
        int $employeeId,
        int $actorUserId,
        int $businessUnitId,
        ?string $requestNote = null,
        ?DateTimeImmutable $now = null,
        ?string $submittedInterface = null
    ): array {
        $cleanNote = self::normalizeOptionalNote($requestNote, 'Check-in request note');
        $resolvedInterface = null;
        if ($submittedInterface !== null) {
            $resolvedInterface = self::resolveOperationalInterface($submittedInterface);
            if ($resolvedInterface === null || $resolvedInterface['business_unit_id'] !== $businessUnitId) {
                throw new RuntimeException(
                    'A valid operational interface for this business unit is required to submit attendance.',
                    self::ERR_UNPROCESSABLE
                );
            }
        }
        $interfaceKey = $resolvedInterface !== null ? $resolvedInterface['interface_key'] : null;
        $attributedRole = $resolvedInterface !== null ? $resolvedInterface['role_label'] : null;

        $this->assertTopLevelTransaction('Attendance check-in request submission');

        $this->db->exec('SET TRANSACTION ISOLATION LEVEL READ COMMITTED');
        $this->db->beginTransaction();
        try {
            $isSysAdminOperational = $interfaceKey !== null
                && $this->isActiveSystemAdminAccountInTransaction($actorUserId);

            if ($isSysAdminOperational) {
                $this->assertEligibleSystemAdminRequesterInTransaction($employeeId, $actorUserId, $businessUnitId);
            } else {
                $this->assertEligibleEmployeeRequesterInTransaction($employeeId, $actorUserId, $businessUnitId);
            }

            $window = self::resolveBusinessUnitWindow($this->db, $businessUnitId, $now);
            if (!$window['valid'] || $window['business_date'] === null) {
                throw new RuntimeException((string)$window['error'], self::ERR_UNPROCESSABLE);
            }
            $businessDate = $window['business_date'];
            $utcNow = $window['utc_now'];

            // Lock employee row to serialize concurrent submissions for the same employee/day.
            if ($isSysAdminOperational) {
                $lockEmp = $this->db->prepare(
                    'SELECT employee_id FROM employee WHERE employee_id = ? FOR UPDATE'
                );
                $lockEmp->execute([$employeeId]);
            } else {
                $lockEmp = $this->db->prepare(
                    'SELECT employee_id FROM employee WHERE employee_id = ? AND business_unit_id = ? FOR UPDATE'
                );
                $lockEmp->execute([$employeeId, $businessUnitId]);
            }
            if ($lockEmp->fetchColumn() === false) {
                throw new RuntimeException('Active employee record not found for this business unit.', self::ERR_FORBIDDEN);
            }

            // Reject if already checked in for this business date (scoped to unit for cross-unit System Admin sessions).
            if ($isSysAdminOperational) {
                $attChk = $this->db->prepare(
                    'SELECT attendance_id, attendance_status FROM employee_attendance WHERE employee_id = ? AND business_unit_id = ? AND attendance_date = ? FOR UPDATE'
                );
                $attChk->execute([$employeeId, $businessUnitId, $businessDate]);
            } else {
                $attChk = $this->db->prepare(
                    'SELECT attendance_id, attendance_status FROM employee_attendance WHERE employee_id = ? AND attendance_date = ? FOR UPDATE'
                );
                $attChk->execute([$employeeId, $businessDate]);
            }
            if ($attChk->fetch(PDO::FETCH_ASSOC)) {
                throw new RuntimeException(
                    "Your attendance for {$businessDate} is already confirmed.",
                    self::ERR_CONFLICT
                );
            }

            // Reject duplicate pending requests and block same-day re-submission after rejection/approval.
            if ($isSysAdminOperational) {
                $reqChk = $this->db->prepare(
                    'SELECT request_id, request_status FROM employee_attendance_request WHERE employee_id = ? AND business_unit_id = ? AND attendance_date = ? FOR UPDATE'
                );
                $reqChk->execute([$employeeId, $businessUnitId, $businessDate]);
            } else {
                $reqChk = $this->db->prepare(
                    'SELECT request_id, request_status FROM employee_attendance_request WHERE employee_id = ? AND attendance_date = ? FOR UPDATE'
                );
                $reqChk->execute([$employeeId, $businessDate]);
            }
            $existingReq = $reqChk->fetch(PDO::FETCH_ASSOC);
            if ($existingReq) {
                $st = (string)$existingReq['request_status'];
                if ($st === self::REQ_PENDING) {
                    throw new RuntimeException(
                        "You already have a pending check-in request for {$businessDate}.",
                        self::ERR_CONFLICT
                    );
                }
                if ($st === self::REQ_REJECTED) {
                    throw new RuntimeException(
                        "Your check-in request for {$businessDate} was rejected; re-submission is not permitted for the remainder of the business day.",
                        self::ERR_CONFLICT
                    );
                }
                throw new RuntimeException(
                    "Your attendance request for {$businessDate} has already been approved.",
                    self::ERR_CONFLICT
                );
            }

            if ($interfaceKey !== null && $attributedRole !== null) {
                $ins = $this->db->prepare(
                    "INSERT INTO employee_attendance_request (
                        employee_id, business_unit_id, attendance_date, request_status,
                        requested_by_user_id, requested_at, request_note,
                        submitted_interface, attributed_role
                     ) VALUES (?, ?, ?, 'pending', ?, ?, ?, ?, ?)"
                );
                $insParams = [$employeeId, $businessUnitId, $businessDate, $actorUserId, $utcNow, $cleanNote, $interfaceKey, $attributedRole];
            } else {
                $ins = $this->db->prepare(
                    "INSERT INTO employee_attendance_request (
                        employee_id, business_unit_id, attendance_date, request_status,
                        requested_by_user_id, requested_at, request_note
                     ) VALUES (?, ?, ?, 'pending', ?, ?, ?)"
                );
                $insParams = [$employeeId, $businessUnitId, $businessDate, $actorUserId, $utcNow, $cleanNote];
            }
            try {
                $ins->execute($insParams);
            } catch (PDOException $e) {
                if (self::isDuplicateKeyException($e)) {
                    throw new RuntimeException(
                        "A check-in request for {$businessDate} already exists.",
                        self::ERR_CONFLICT,
                        $e
                    );
                }
                throw $e;
            }
            $requestId = (int)$this->db->lastInsertId();

            $actorSummary = $attributedRole !== null
                ? "{$attributedRole} (employee #{$employeeId})"
                : "Employee #{$employeeId}";
            $newAuditVal = "request:{$requestId}; status:pending; date:{$businessDate}"
                . ($interfaceKey !== null ? "; interface:{$interfaceKey}; attributed_role:{$attributedRole}" : '');

            Audit::record(
                $this->db,
                'attendance.request_submitted',
                "{$actorSummary} submitted attendance check-in request #{$requestId} for {$businessDate} (status remains Not Checked-in pending manager approval).",
                $businessUnitId,
                $actorUserId,
                $employeeId,
                'attendance:not_checked_in',
                $newAuditVal,
                'employee_attendance_request',
                $requestId <= 4294967295 ? $requestId : null
            );

            $this->db->commit();

            return [
                'request_id' => $requestId,
                'employee_id' => $employeeId,
                'business_unit_id' => $businessUnitId,
                'attendance_date' => $businessDate,
                'request_status' => self::REQ_PENDING,
                'requested_at' => $utcNow,
                'attendance_status' => self::STATUS_NOT_CHECKED_IN,
                'submitted_interface' => $interfaceKey,
                'attributed_role' => $attributedRole,
            ];
        } catch (Throwable $e) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $e;
        }
    }

    /**
     * Approve a pending employee attendance check-in request and create the daily `Free` attendance record.
     *
     * @return array<string,mixed>
     */
    public function approveRequest(
        int $requestId,
        int $businessUnitId,
        int $actorUserId,
        ?string $decisionNote = null,
        ?DateTimeImmutable $now = null
    ): array {
        return $this->decideCheckInRequest(
            $requestId,
            $businessUnitId,
            $actorUserId,
            self::REQ_APPROVED,
            $decisionNote,
            $now
        );
    }

    /**
     * Reject a pending employee attendance check-in request without creating daily attendance.
     *
     * @return array<string,mixed>
     */
    public function rejectRequest(
        int $requestId,
        int $businessUnitId,
        int $actorUserId,
        ?string $decisionNote = null,
        ?DateTimeImmutable $now = null
    ): array {
        return $this->decideCheckInRequest(
            $requestId,
            $businessUnitId,
            $actorUserId,
            self::REQ_REJECTED,
            $decisionNote,
            $now
        );
    }

    /**
     * Atomically approve or reject a pending check-in request.
     *
     * Enforces:
     * - Same-unit active BUSINESS_MANAGER or DB-verified active global System Administrator.
     * - No self-approval or self-rejection through the ordinary approval workflow.
     * - Same business day as the request (in unit timezone) and within configured operating hours.
     * - Target employee remains active in the same unit with an active account.
     * - Exclusive row locking and conditional status-guarded UPDATE to prevent concurrent decisions.
     *
     * @return array{
     *   request_id:int,
     *   employee_id:int,
     *   business_unit_id:int,
     *   attendance_date:string,
     *   request_status:string,
     *   decided_at:string,
     *   attendance_id:?int,
     *   attendance_status:string
     * }
     */
    public function decideCheckInRequest(
        int $requestId,
        int $businessUnitId,
        int $actorUserId,
        string $decision,
        ?string $decisionNote = null,
        ?DateTimeImmutable $now = null
    ): array {
        if (!in_array($decision, [self::REQ_APPROVED, self::REQ_REJECTED], true)) {
            throw new RuntimeException('Invalid attendance decision.', self::ERR_UNPROCESSABLE);
        }
        $cleanNote = self::normalizeOptionalNote($decisionNote, 'Decision note');
        $this->assertTopLevelTransaction('Attendance request decision');

        $this->db->exec('SET TRANSACTION ISOLATION LEVEL READ COMMITTED');
        $this->db->beginTransaction();
        try {
            // 1. Verify actor is active same-unit BUSINESS_MANAGER or DB-verified active global System Administrator.
            $deciderEmpId = $this->assertAuthorizedAttendanceDeciderInTransaction($actorUserId, $businessUnitId);

            // 2. Lock request row exclusively and verify business-unit ownership.
            $reqStmt = $this->db->prepare(
                'SELECT request_id, employee_id, business_unit_id, attendance_date, request_status, requested_by_user_id, requested_at
                 FROM employee_attendance_request
                 WHERE request_id = ?
                 FOR UPDATE'
            );
            $reqStmt->execute([$requestId]);
            $req = $reqStmt->fetch(PDO::FETCH_ASSOC);

            if (!$req) {
                throw new RuntimeException("Attendance request #{$requestId} was not found.", self::ERR_NOT_FOUND);
            }
            if ((int)$req['business_unit_id'] !== $businessUnitId) {
                throw new RuntimeException(
                    'Access denied: you cannot decide attendance requests belonging to another business unit.',
                    self::ERR_FORBIDDEN
                );
            }

            $targetEmpId = (int)$req['employee_id'];
            $requestedByUid = (int)$req['requested_by_user_id'];
            $actorIsSystemAdmin = $this->isActiveSystemAdminAccountInTransaction($actorUserId);

            // 3. Strictly block self-approval/self-rejection for everyone except active System Administrators.
            if (
                !$actorIsSystemAdmin
                && ($requestedByUid === $actorUserId || ($deciderEmpId !== null && $deciderEmpId === $targetEmpId))
            ) {
                throw new RuntimeException(
                    'You cannot approve or reject your own attendance request through the employee approval endpoint.',
                    self::ERR_FORBIDDEN
                );
            }

            // 4. Verify target employee & account remain active and belong to this business unit
            //    (global System Administrators may have submitted from an operational interface in another active unit).
            $empStmt = $this->db->prepare(
                "SELECT e.employee_id, e.business_unit_id, e.employee_status, ua.account_status
                 FROM employee e
                 JOIN user_account ua ON ua.user_account_id = e.user_account_id
                 WHERE e.employee_id = ?
                 FOR UPDATE"
            );
            $empStmt->execute([$targetEmpId]);
            $targetEmp = $empStmt->fetch(PDO::FETCH_ASSOC);
            $targetUnitMatches = $targetEmp && (int)$targetEmp['business_unit_id'] === $businessUnitId;
            $targetIsActiveSysAdmin = false;
            if (
                $targetEmp
                && !$targetUnitMatches
                && (string)$targetEmp['employee_status'] === 'active'
                && (string)$targetEmp['account_status'] === 'active'
            ) {
                $targetIsActiveSysAdmin = $this->isActiveSystemAdminAccountInTransaction($requestedByUid);
            }
            if (
                !$targetEmp
                || (!$targetUnitMatches && !$targetIsActiveSysAdmin)
                || (string)$targetEmp['employee_status'] !== 'active'
                || (string)$targetEmp['account_status'] !== 'active'
            ) {
                throw new RuntimeException(
                    'This employee is inactive, disabled, or no longer belongs to this business unit.',
                    self::ERR_CONFLICT
                );
            }

            [$reqSubmittedInterface, $reqAttributedRole] = $this->fetchRequestInterfaceAttribution($requestId);

            // 5. Enforce business-unit timezone, open day, and operating-hours window (fail closed).
            $window = self::resolveBusinessUnitWindow($this->db, $businessUnitId, $now);
            if (!$window['valid'] || $window['business_date'] === null) {
                throw new RuntimeException((string)$window['error'], self::ERR_UNPROCESSABLE);
            }
            $todayBusinessDate = $window['business_date'];
            $utcNow = $window['utc_now'];
            $reqDate = (string)$req['attendance_date'];

            // 6. Enforce same-business-day decision rule.
            if ($reqDate !== $todayBusinessDate) {
                throw new RuntimeException(
                    "Attendance request #{$requestId} is for {$reqDate} and can no longer be decided on {$todayBusinessDate}. Decisions must occur on the same business day.",
                    self::ERR_CONFLICT
                );
            }

            // 7. Reject already-decided requests.
            $currentReqStatus = (string)$req['request_status'];
            if ($currentReqStatus !== self::REQ_PENDING) {
                throw new RuntimeException(
                    "Attendance request #{$requestId} has already been {$currentReqStatus}.",
                    self::ERR_CONFLICT
                );
            }

            // 8. Conditional status-guarded UPDATE on the request.
            $updReq = $this->db->prepare(
                "UPDATE employee_attendance_request
                 SET request_status = ?,
                     decided_by_user_id = ?,
                     decided_by_employee_id = ?,
                     decided_at = ?,
                     decision_note = ?,
                     updated_at = NOW()
                 WHERE request_id = ?
                   AND business_unit_id = ?
                   AND request_status = 'pending'"
            );
            $updReq->execute([
                $decision,
                $actorUserId,
                $deciderEmpId,
                $utcNow,
                $cleanNote,
                $requestId,
                $businessUnitId,
            ]);
            if ($updReq->rowCount() !== 1) {
                throw new RuntimeException(
                    "Attendance request #{$requestId} was already decided concurrently.",
                    self::ERR_CONFLICT
                );
            }

            $attendanceId = null;
            $resultingStatus = self::STATUS_NOT_CHECKED_IN;

            if ($decision === self::REQ_APPROVED) {
                // Guard against duplicate daily attendance record.
                if ($reqSubmittedInterface !== null) {
                    $attChk = $this->db->prepare(
                        'SELECT attendance_id FROM employee_attendance WHERE employee_id = ? AND business_unit_id = ? AND attendance_date = ? FOR UPDATE'
                    );
                    $attChk->execute([$targetEmpId, $businessUnitId, $reqDate]);
                } else {
                    $attChk = $this->db->prepare(
                        'SELECT attendance_id FROM employee_attendance WHERE employee_id = ? AND attendance_date = ? FOR UPDATE'
                    );
                    $attChk->execute([$targetEmpId, $reqDate]);
                }
                if ($attChk->fetchColumn() !== false) {
                    throw new RuntimeException(
                        "Employee #{$targetEmpId} already has an approved attendance record for {$reqDate}.",
                        self::ERR_CONFLICT
                    );
                }

                if ($reqSubmittedInterface !== null && $reqAttributedRole !== null) {
                    $insAtt = $this->db->prepare(
                        "INSERT INTO employee_attendance (
                            employee_id, business_unit_id, attendance_date, attendance_status,
                            source, request_id, submitted_interface, attributed_role,
                            checked_in_at, approved_by_user_id, approved_by_employee_id
                         ) VALUES (?, ?, ?, 'free', 'manager_approved', ?, ?, ?, ?, ?, ?)"
                    );
                    $insAttParams = [
                        $targetEmpId,
                        $businessUnitId,
                        $reqDate,
                        $requestId,
                        $reqSubmittedInterface,
                        $reqAttributedRole,
                        $utcNow,
                        $actorUserId,
                        $deciderEmpId,
                    ];
                } else {
                    $insAtt = $this->db->prepare(
                        "INSERT INTO employee_attendance (
                            employee_id, business_unit_id, attendance_date, attendance_status,
                            source, request_id, checked_in_at, approved_by_user_id, approved_by_employee_id
                         ) VALUES (?, ?, ?, 'free', 'manager_approved', ?, ?, ?, ?)"
                    );
                    $insAttParams = [
                        $targetEmpId,
                        $businessUnitId,
                        $reqDate,
                        $requestId,
                        $utcNow,
                        $actorUserId,
                        $deciderEmpId,
                    ];
                }
                try {
                    $insAtt->execute($insAttParams);
                } catch (PDOException $e) {
                    if (self::isDuplicateKeyException($e)) {
                        throw new RuntimeException(
                            "Attendance for Employee #{$targetEmpId} on {$reqDate} was already recorded concurrently.",
                            self::ERR_CONFLICT,
                            $e
                        );
                    }
                    throw $e;
                }
                $attendanceId = (int)$this->db->lastInsertId();
                $resultingStatus = self::STATUS_FREE;

                $attrNote = $reqAttributedRole !== null ? " ({$reqAttributedRole})" : '';
                $attrVal = $reqSubmittedInterface !== null ? "; interface:{$reqSubmittedInterface}; attributed_role:{$reqAttributedRole}" : '';
                Audit::record(
                    $this->db,
                    'attendance.request_approved',
                    "Approved attendance check-in request #{$requestId} for employee #{$targetEmpId}{$attrNote} on {$reqDate}; daily status set to Free.",
                    $businessUnitId,
                    $actorUserId,
                    $targetEmpId,
                    "request:{$requestId}; status:pending",
                    "request:{$requestId}; status:approved; attendance:free{$attrVal}",
                    'employee_attendance_request',
                    $requestId <= 4294967295 ? $requestId : null
                );
            } else {
                $attrNote = $reqAttributedRole !== null ? " ({$reqAttributedRole})" : '';
                $attrVal = $reqSubmittedInterface !== null ? "; interface:{$reqSubmittedInterface}; attributed_role:{$reqAttributedRole}" : '';
                Audit::record(
                    $this->db,
                    'attendance.request_rejected',
                    "Rejected attendance check-in request #{$requestId} for employee #{$targetEmpId}{$attrNote} on {$reqDate}; status remains Not Checked-in."
                    . ($cleanNote !== null ? " Note: {$cleanNote}" : ''),
                    $businessUnitId,
                    $actorUserId,
                    $targetEmpId,
                    "request:{$requestId}; status:pending",
                    "request:{$requestId}; status:rejected; attendance:not_checked_in{$attrVal}",
                    'employee_attendance_request',
                    $requestId <= 4294967295 ? $requestId : null
                );
            }

            $this->db->commit();

            return [
                'request_id' => $requestId,
                'employee_id' => $targetEmpId,
                'business_unit_id' => $businessUnitId,
                'attendance_date' => $reqDate,
                'request_status' => $decision,
                'decided_at' => $utcNow,
                'attendance_id' => $attendanceId,
                'attendance_status' => $resultingStatus,
            ];
        } catch (Throwable $e) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $e;
        }
    }

    /**
     * Dedicated Business Manager self-confirmation for their own daily attendance.
     *
     * Applies exclusively to an active BUSINESS_MANAGER belonging to `$businessUnitId`.
     * Does NOT permit confirming attendance for another business unit, does NOT bypass
     * operating hours / closed days, and does NOT bypass a same-day request decision.
     *
     * @return array{
     *   attendance_id:int,
     *   employee_id:int,
     *   business_unit_id:int,
     *   attendance_date:string,
     *   attendance_status:string,
     *   source:string,
     *   checked_in_at:string
     * }
     */
    public function confirmManagerOwnAttendance(
        int $businessUnitId,
        int $actorUserId,
        ?DateTimeImmutable $now = null
    ): array {
        $this->assertTopLevelTransaction('Business Manager self-attendance confirmation');

        $this->db->exec('SET TRANSACTION ISOLATION LEVEL READ COMMITTED');
        $this->db->beginTransaction();
        try {
            $managerEmpId = $this->assertActiveUnitBusinessManagerForSelfConfirmInTransaction($actorUserId, $businessUnitId);

            $window = self::resolveBusinessUnitWindow($this->db, $businessUnitId, $now);
            if (!$window['valid'] || $window['business_date'] === null) {
                throw new RuntimeException((string)$window['error'], self::ERR_UNPROCESSABLE);
            }
            $businessDate = $window['business_date'];
            $utcNow = $window['utc_now'];

            // Lock manager employee row to serialize concurrent self-confirmations.
            $lockEmp = $this->db->prepare('SELECT employee_id FROM employee WHERE employee_id = ? FOR UPDATE');
            $lockEmp->execute([$managerEmpId]);
            if ($lockEmp->fetchColumn() === false) {
                throw new RuntimeException('Active Business Manager employee record not found.', self::ERR_FORBIDDEN);
            }

            // Reject if already checked in today.
            $attChk = $this->db->prepare(
                'SELECT attendance_id FROM employee_attendance WHERE employee_id = ? AND attendance_date = ? FOR UPDATE'
            );
            $attChk->execute([$managerEmpId, $businessDate]);
            if ($attChk->fetchColumn() !== false) {
                throw new RuntimeException(
                    "Your attendance for {$businessDate} is already confirmed.",
                    self::ERR_CONFLICT
                );
            }

            // Reject if a request already exists for today (cannot bypass a pending or rejected request).
            $reqChk = $this->db->prepare(
                'SELECT request_id, request_status FROM employee_attendance_request WHERE employee_id = ? AND attendance_date = ? FOR UPDATE'
            );
            $reqChk->execute([$managerEmpId, $businessDate]);
            $existingReq = $reqChk->fetch(PDO::FETCH_ASSOC);
            if ($existingReq) {
                throw new RuntimeException(
                    "A check-in request already exists for {$businessDate} ({$existingReq['request_status']}); self-confirmation cannot override an existing request.",
                    self::ERR_CONFLICT
                );
            }

            $ins = $this->db->prepare(
                "INSERT INTO employee_attendance (
                    employee_id, business_unit_id, attendance_date, attendance_status,
                    source, request_id, checked_in_at, approved_by_user_id, approved_by_employee_id
                 ) VALUES (?, ?, ?, 'free', 'manager_self_confirm', NULL, ?, ?, ?)"
            );
            try {
                $ins->execute([$managerEmpId, $businessUnitId, $businessDate, $utcNow, $actorUserId, $managerEmpId]);
            } catch (PDOException $e) {
                if (self::isDuplicateKeyException($e)) {
                    throw new RuntimeException(
                        "Your attendance for {$businessDate} was already confirmed concurrently.",
                        self::ERR_CONFLICT,
                        $e
                    );
                }
                throw $e;
            }
            $attendanceId = (int)$this->db->lastInsertId();

            Audit::record(
                $this->db,
                'attendance.manager_self_confirmed',
                "Business Manager employee #{$managerEmpId} self-confirmed attendance for {$businessDate}; daily status set to Free.",
                $businessUnitId,
                $actorUserId,
                $managerEmpId,
                'attendance:not_checked_in',
                "attendance:{$attendanceId}; status:free; source:manager_self_confirm",
                'employee_attendance',
                $attendanceId <= 4294967295 ? $attendanceId : null
            );

            $this->db->commit();

            return [
                'attendance_id' => $attendanceId,
                'employee_id' => $managerEmpId,
                'business_unit_id' => $businessUnitId,
                'attendance_date' => $businessDate,
                'attendance_status' => self::STATUS_FREE,
                'source' => self::SOURCE_MANAGER_SELF_CONFIRM,
                'checked_in_at' => $utcNow,
            ];
        } catch (Throwable $e) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $e;
        }
    }

    /**
     * Check whether `$userId` holds an active BUSINESS_MANAGER role and active employee assignment
     * strictly for `$businessUnitId` (used to gate Business Manager self-confirmation UI).
     */
    public function userHasActiveBusinessManagerAssignment(int $userId, int $businessUnitId): bool
    {
        if ($userId <= 0 || $businessUnitId <= 0) {
            return false;
        }
        $stmt = $this->db->prepare(
            "SELECT e.employee_id
             FROM user_account ua
             JOIN employee e ON e.user_account_id = ua.user_account_id
                              AND e.employee_status = 'active'
             JOIN account_role ar ON ar.user_account_id = ua.user_account_id
                                  AND ar.business_unit_id = ?
             JOIN role r ON r.role_id = ar.role_id
                         AND r.role_name = 'BUSINESS_MANAGER'
             JOIN business_unit bu ON bu.business_unit_id = ar.business_unit_id
                                   AND bu.business_unit_status = 'active'
             WHERE ua.user_account_id = ?
               AND ua.account_status = 'active'
               AND (e.business_unit_id IS NULL OR e.business_unit_id = ?)
             LIMIT 1"
        );
        $stmt->execute([$businessUnitId, $userId, $businessUnitId]);
        return $stmt->fetchColumn() !== false;
    }

    /**
     * Load an employee's current attendance status, today's request, operating-hours window,
     * and recent request/attendance history.
     *
     * @return array<string,mixed>
     */
    public function getEmployeeAttendanceSnapshot(
        int $employeeId,
        int $businessUnitId,
        ?DateTimeImmutable $now = null
    ): array {
        self::reconcileExpiredShifts($this->db, $now);

        $window = self::resolveBusinessUnitWindow($this->db, $businessUnitId, $now);
        $businessDate = $window['business_date'];

        $todayAttendance = null;
        $todayRequest = null;
        if ($businessDate !== null) {
            $attStmt = $this->db->prepare(
                "SELECT ea.*,
                        COALESCE(CONCAT(ae.first_name, ' ', ae.last_name), aua.email) AS approved_by_name,
                        ae.employee_status AS approved_by_status,
                        CONCAT(coe.first_name, ' ', coe.last_name) AS checked_out_by_name,
                        coe.employee_status AS checked_out_by_status
                 FROM employee_attendance ea
                 LEFT JOIN employee ae ON ae.employee_id = ea.approved_by_employee_id
                 LEFT JOIN user_account aua ON aua.user_account_id = ea.approved_by_user_id
                 LEFT JOIN employee coe ON coe.employee_id = ea.checked_out_by
                 WHERE ea.employee_id = ? AND ea.business_unit_id = ? AND ea.attendance_date = ?
                 LIMIT 1"
            );
            $attStmt->execute([$employeeId, $businessUnitId, $businessDate]);
            $todayAttendance = $attStmt->fetch(PDO::FETCH_ASSOC) ?: null;

            $reqStmt = $this->db->prepare(
                "SELECT ear.*,
                        COALESCE(CONCAT(de.first_name, ' ', de.last_name), dua.email) AS decided_by_name,
                        de.employee_status AS decided_by_status
                 FROM employee_attendance_request ear
                 LEFT JOIN employee de ON de.employee_id = ear.decided_by_employee_id
                 LEFT JOIN user_account dua ON dua.user_account_id = ear.decided_by_user_id
                 WHERE ear.employee_id = ? AND ear.business_unit_id = ? AND ear.attendance_date = ?
                 LIMIT 1"
            );
            $reqStmt->execute([$employeeId, $businessUnitId, $businessDate]);
            $todayRequest = $reqStmt->fetch(PDO::FETCH_ASSOC) ?: null;
        }

        $histReqStmt = $this->db->prepare(
            "SELECT ear.*,
                    COALESCE(CONCAT(de.first_name, ' ', de.last_name), dua.email) AS decided_by_name,
                    de.employee_status AS decided_by_status
             FROM employee_attendance_request ear
             LEFT JOIN employee de ON de.employee_id = ear.decided_by_employee_id
             LEFT JOIN user_account dua ON dua.user_account_id = ear.decided_by_user_id
             WHERE ear.employee_id = ? AND ear.business_unit_id = ?
             ORDER BY ear.attendance_date DESC, ear.request_id DESC
             LIMIT 14"
        );
        $histReqStmt->execute([$employeeId, $businessUnitId]);
        $recentRequests = $histReqStmt->fetchAll(PDO::FETCH_ASSOC) ?: [];

        $histAttStmt = $this->db->prepare(
            "SELECT ea.*,
                    COALESCE(CONCAT(ae.first_name, ' ', ae.last_name), aua.email) AS approved_by_name,
                    ae.employee_status AS approved_by_status,
                    CONCAT(coe.first_name, ' ', coe.last_name) AS checked_out_by_name,
                    coe.employee_status AS checked_out_by_status
             FROM employee_attendance ea
             LEFT JOIN employee ae ON ae.employee_id = ea.approved_by_employee_id
             LEFT JOIN user_account aua ON aua.user_account_id = ea.approved_by_user_id
             LEFT JOIN employee coe ON coe.employee_id = ea.checked_out_by
             WHERE ea.employee_id = ? AND ea.business_unit_id = ?
             ORDER BY ea.attendance_date DESC, ea.attendance_id DESC
             LIMIT 14"
        );
        $histAttStmt->execute([$employeeId, $businessUnitId]);
        $recentAttendances = $histAttStmt->fetchAll(PDO::FETCH_ASSOC) ?: [];

        if ($todayAttendance !== null) {
            $currentStatus = !empty($todayAttendance['check_out_time'])
                ? self::STATUS_CHECKED_OUT
                : (string)$todayAttendance['attendance_status'];
        } else {
            $currentStatus = self::STATUS_NOT_CHECKED_IN;
        }

        $canSubmitToday = $window['valid']
            && $todayAttendance === null
            && $todayRequest === null;

        return [
            'window' => $window,
            'business_date' => $businessDate,
            'current_status' => $currentStatus,
            'current_status_label' => self::statusLabel($currentStatus),
            'today_attendance' => $todayAttendance,
            'today_request' => $todayRequest,
            'can_submit_today' => $canSubmitToday,
            'recent_requests' => $recentRequests,
            'recent_attendances' => $recentAttendances,
        ];
    }

    /**
     * Load all approved attendance dates (YYYY-MM-DD, newest first) for an employee
     * within a business unit. Queries `employee_attendance` exclusively so pending
     * and rejected requests are never counted as attendance.
     *
     * @return list<string>
     */
    public function getApprovedAttendanceDates(int $employeeId, int $businessUnitId): array
    {
        if ($employeeId <= 0 || $businessUnitId <= 0) {
            return [];
        }

        $stmt = $this->db->prepare(
            "SELECT attendance_date
             FROM employee_attendance
             WHERE employee_id = ?
               AND business_unit_id = ?
               AND attendance_status IN ('free', 'occupied_on_duty')
             ORDER BY attendance_date DESC"
        );
        $stmt->execute([$employeeId, $businessUnitId]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];

        $dates = [];
        foreach ($rows as $row) {
            $d = trim((string)($row['attendance_date'] ?? ''));
            if ($d !== '') {
                $dates[] = $d;
            }
        }

        return $dates;
    }

    /**
     * SQL predicate fragment excluding cross-unit Delivery Personnel accounts (who do not use
     * branch shift attendance) and any legacy attendance rows attributed to Delivery Personnel.
     */
    private static function excludeDeliveryPersonnelSql(string $empAlias = 'e', ?string $attrAlias = null): string
    {
        $sql = " AND NOT (
                     (
                         LOWER(TRIM(COALESCE({$empAlias}.position, ''))) = 'delivery personnel'
                         OR EXISTS (
                             SELECT 1
                             FROM account_role ar_dp
                             JOIN role r_dp ON r_dp.role_id = ar_dp.role_id
                             WHERE ar_dp.user_account_id = {$empAlias}.user_account_id
                               AND r_dp.role_name = 'DELIVERY_PERSONNEL'
                         )
                     )
                     AND NOT EXISTS (
                         SELECT 1
                         FROM account_role ar_br
                         JOIN role r_br ON r_br.role_id = ar_br.role_id
                         WHERE ar_br.user_account_id = {$empAlias}.user_account_id
                           AND r_br.role_name IN (
                               'BUSINESS_MANAGER', 'RECEPTIONIST',
                               'VETERINARIAN_WORKSPACE', 'VETERINARIAN',
                               'VETERINARY_NURSE_WORKSPACE', 'NURSE',
                               'VETERINARY_TECHNICIAN_WORKSPACE', 'TECHNICIAN',
                               'SALON_WORKER'
                           )
                     )
                 )";
        if ($attrAlias !== null) {
            $sql .= " AND COALESCE({$attrAlias}.submitted_interface, '') <> 'delivery-personnel'
                      AND LOWER(TRIM(COALESCE({$attrAlias}.attributed_role, ''))) <> 'delivery personnel'";
        }
        return $sql;
    }

    /**
     * Load a business unit's attendance overview for the Business Manager / System Administrator page.
     *
     * @return array<string,mixed>
     */
    public function getUnitAttendanceOverview(
        int $businessUnitId,
        ?DateTimeImmutable $now = null
    ): array {
        self::reconcileExpiredShifts($this->db, $now);

        $window = self::resolveBusinessUnitWindow($this->db, $businessUnitId, $now);
        $businessDate = $window['business_date'];
        $excludeDpReq = self::excludeDeliveryPersonnelSql('e', 'ear');
        $excludeDpRoster = self::excludeDeliveryPersonnelSql('e', 'ea');

        $pendingStmt = $this->db->prepare(
            "SELECT ear.*,
                    e.first_name, e.last_name, e.position, e.employee_status,
                    ua.email AS employee_email
             FROM employee_attendance_request ear
             JOIN employee e ON e.employee_id = ear.employee_id
             JOIN user_account ua ON ua.user_account_id = e.user_account_id
             WHERE ear.business_unit_id = ?
               AND ear.request_status = 'pending'
               {$excludeDpReq}
             ORDER BY ear.attendance_date DESC, ear.requested_at ASC, ear.request_id ASC"
        );
        $pendingStmt->execute([$businessUnitId]);
        $allPending = $pendingStmt->fetchAll(PDO::FETCH_ASSOC) ?: [];

        $pendingToday = [];
        $stalePending = [];
        foreach ($allPending as $p) {
            $p['display_position'] = !empty($p['attributed_role'])
                ? (string)$p['attributed_role']
                : (string)($p['position'] ?? '');
            if ($businessDate !== null && (string)$p['attendance_date'] === $businessDate) {
                $pendingToday[] = $p;
            } else {
                $stalePending[] = $p;
            }
        }

        $recentDecidedStmt = $this->db->prepare(
            "SELECT ear.*,
                    e.first_name, e.last_name, e.position, e.employee_status,
                    ua.email AS employee_email,
                    COALESCE(CONCAT(de.first_name, ' ', de.last_name), dua.email) AS decided_by_name,
                    de.employee_status AS decided_by_status
             FROM employee_attendance_request ear
             JOIN employee e ON e.employee_id = ear.employee_id
             JOIN user_account ua ON ua.user_account_id = e.user_account_id
             LEFT JOIN employee de ON de.employee_id = ear.decided_by_employee_id
             LEFT JOIN user_account dua ON dua.user_account_id = ear.decided_by_user_id
             WHERE ear.business_unit_id = ?
               AND ear.request_status IN ('approved', 'rejected')
               {$excludeDpReq}
             ORDER BY ear.decided_at DESC, ear.request_id DESC
             LIMIT 25"
        );
        $recentDecidedStmt->execute([$businessUnitId]);
        $recentDecided = $recentDecidedStmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
        foreach ($recentDecided as &$decRow) {
            $decRow['display_position'] = !empty($decRow['attributed_role'])
                ? (string)$decRow['attributed_role']
                : (string)($decRow['position'] ?? '');
        }
        unset($decRow);

        // Active employees belonging to this business unit (matching the Employee Roster)
        // plus any employee who has an approved attendance record today in this unit,
        // excluding cross-unit Delivery Personnel accounts.
        $rosterStmt = $this->db->prepare(
            "SELECT e.employee_id, e.user_account_id, e.first_name, e.last_name, e.position,
                    ua.email AS employee_email,
                    ea.attendance_id, ea.attendance_status, ea.source, ea.checked_in_at,
                    ea.attributed_role,
                    ea.check_out_time, ea.check_out_type, ea.checked_out_by, ea.check_out_reason,
                    CONCAT(coe.first_name, ' ', coe.last_name) AS checked_out_by_name,
                    ear.request_id AS today_request_id, ear.request_status AS today_request_status
             FROM employee e
             JOIN user_account ua ON ua.user_account_id = e.user_account_id
             LEFT JOIN employee_attendance ea
                    ON ea.employee_id = e.employee_id
                   AND ea.business_unit_id = ?
                   AND ea.attendance_date = ?
             LEFT JOIN employee coe ON coe.employee_id = ea.checked_out_by
             LEFT JOIN employee_attendance_request ear
                    ON ear.employee_id = e.employee_id
                   AND ear.business_unit_id = ?
                   AND ear.attendance_date = ?
             WHERE (
                     (
                       e.business_unit_id = ?
                       AND e.employee_status = 'active'
                       AND ua.account_status = 'active'
                     )
                     OR ea.attendance_id IS NOT NULL
                   )
               {$excludeDpRoster}
             ORDER BY (ea.attendance_id IS NOT NULL AND ea.check_out_time IS NULL) DESC,
                      e.last_name ASC, e.first_name ASC"
        );
        $rosterDateParam = $businessDate ?? '1970-01-01';
        $rosterStmt->execute([$businessUnitId, $rosterDateParam, $businessUnitId, $rosterDateParam, $businessUnitId]);
        $roster = $rosterStmt->fetchAll(PDO::FETCH_ASSOC) ?: [];

        foreach ($roster as &$r) {
            if ($businessDate !== null && !empty($r['attendance_status'])) {
                $st = !empty($r['check_out_time'])
                    ? self::STATUS_CHECKED_OUT
                    : (string)$r['attendance_status'];
            } else {
                $st = self::STATUS_NOT_CHECKED_IN;
            }
            $r['effective_status'] = $st;
            $r['effective_status_label'] = self::statusLabel($st);
            $r['display_position'] = !empty($r['attributed_role'])
                ? (string)$r['attributed_role']
                : (string)($r['position'] ?? '');
        }
        unset($r);

        return [
            'window' => $window,
            'business_date' => $businessDate,
            'pending_today' => $pendingToday,
            'stale_pending' => $stalePending,
            'recent_decided' => $recentDecided,
            'roster' => $roster,
        ];
    }

    private function assertEligibleEmployeeRequesterInTransaction(
        int $employeeId,
        int $actorUserId,
        int $businessUnitId
    ): void {
        if ($employeeId <= 0 || $actorUserId <= 0 || $businessUnitId <= 0) {
            throw new RuntimeException('An active employee profile belonging to this business unit is required.', self::ERR_FORBIDDEN);
        }

        $stmt = $this->db->prepare(
            "SELECT e.employee_id
             FROM user_account ua
             JOIN employee e ON e.user_account_id = ua.user_account_id
                              AND e.employee_id = ?
                              AND e.business_unit_id = ?
                              AND e.employee_status = 'active'
             JOIN business_unit bu ON bu.business_unit_id = e.business_unit_id
                                   AND bu.business_unit_status = 'active'
             WHERE ua.user_account_id = ?
               AND ua.account_status = 'active'
             LIMIT 1"
        );
        $stmt->execute([$employeeId, $businessUnitId, $actorUserId]);
        if ($stmt->fetchColumn() === false) {
            throw new RuntimeException(
                'Attendance check-in requires an active account and active employee assignment in this business unit.',
                self::ERR_FORBIDDEN
            );
        }

        // Cross-unit Delivery Personnel accounts without a branch-bound shift role do not submit attendance.
        $dpCheck = $this->db->prepare(
            "SELECT 1
             FROM employee e
             WHERE e.employee_id = ?
               AND NOT (1 = 1 " . self::excludeDeliveryPersonnelSql('e', null) . ")
             LIMIT 1"
        );
        $dpCheck->execute([$employeeId]);
        if ($dpCheck->fetchColumn() !== false) {
            throw new RuntimeException(
                'Delivery Personnel do not participate in branch shift attendance.',
                self::ERR_FORBIDDEN
            );
        }
    }

    private function isActiveSystemAdminAccountInTransaction(int $actorUserId): bool
    {
        if ($actorUserId <= 0) {
            return false;
        }
        try {
            $stmt = $this->db->prepare(
                "SELECT 1
                 FROM user_account
                 WHERE user_account_id = ?
                   AND account_status = 'active'
                   AND is_super_admin = 1
                 LIMIT 1"
            );
            $stmt->execute([$actorUserId]);
            return $stmt->fetchColumn() !== false;
        } catch (Throwable) {
            return false;
        }
    }

    private function assertEligibleSystemAdminRequesterInTransaction(
        int $employeeId,
        int $actorUserId,
        int $businessUnitId
    ): void {
        if ($employeeId <= 0 || $actorUserId <= 0 || $businessUnitId <= 0) {
            throw new RuntimeException('An active employee profile and active business unit are required.', self::ERR_FORBIDDEN);
        }

        $stmt = $this->db->prepare(
            "SELECT e.employee_id
             FROM user_account ua
             JOIN employee e ON e.user_account_id = ua.user_account_id
                              AND e.employee_id = ?
                              AND e.employee_status = 'active'
             JOIN business_unit bu ON bu.business_unit_id = ?
                                   AND bu.business_unit_status = 'active'
             WHERE ua.user_account_id = ?
               AND ua.account_status = 'active'
               AND ua.is_super_admin = 1
             LIMIT 1"
        );
        $stmt->execute([$employeeId, $businessUnitId, $actorUserId]);
        if ($stmt->fetchColumn() === false) {
            throw new RuntimeException(
                'An active System Administrator account with an active employee profile and active target business unit is required.',
                self::ERR_FORBIDDEN
            );
        }
    }

    /**
     * @return array{0:?string, 1:?string}
     */
    private function fetchRequestInterfaceAttribution(int $requestId): array
    {
        try {
            $stmt = $this->db->prepare(
                'SELECT submitted_interface, attributed_role FROM employee_attendance_request WHERE request_id = ? LIMIT 1'
            );
            $stmt->execute([$requestId]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!is_array($row)) {
                return [null, null];
            }
            $iface = isset($row['submitted_interface']) && trim((string)$row['submitted_interface']) !== ''
                ? trim((string)$row['submitted_interface'])
                : null;
            $role = isset($row['attributed_role']) && trim((string)$row['attributed_role']) !== ''
                ? trim((string)$row['attributed_role'])
                : null;
            return [$iface, $role];
        } catch (Throwable) {
            return [null, null];
        }
    }

    /**
     * Verify actor is an active same-unit BUSINESS_MANAGER or DB-verified active global System Administrator.
     *
     * @return ?int Deciding employee_id if available (may be null for a global System Administrator without an employee row).
     */
    private function assertAuthorizedAttendanceDeciderInTransaction(
        int $actorUserId,
        int $businessUnitId
    ): ?int {
        if ($actorUserId <= 0 || $businessUnitId <= 0) {
            throw new RuntimeException(
                'Only an authorized Business Manager for this business unit or a System Administrator may decide attendance requests.',
                self::ERR_FORBIDDEN
            );
        }

        $bmStmt = $this->db->prepare(
            "SELECT e.employee_id
             FROM user_account ua
             JOIN employee e ON e.user_account_id = ua.user_account_id
                              AND e.employee_status = 'active'
             JOIN account_role ar ON ar.user_account_id = ua.user_account_id
                                  AND ar.business_unit_id = ?
             JOIN role r ON r.role_id = ar.role_id
                         AND r.role_name = 'BUSINESS_MANAGER'
             JOIN business_unit bu ON bu.business_unit_id = ar.business_unit_id
                                   AND bu.business_unit_status = 'active'
             WHERE ua.user_account_id = ?
               AND ua.account_status = 'active'
               AND (e.business_unit_id IS NULL OR e.business_unit_id = ?)
             LIMIT 1"
        );
        $bmStmt->execute([$businessUnitId, $actorUserId, $businessUnitId]);
        $bmEmpId = $bmStmt->fetchColumn();
        if ($bmEmpId !== false && (int)$bmEmpId > 0) {
            return (int)$bmEmpId;
        }

        $supStmt = $this->db->prepare(
            "SELECT e.employee_id
             FROM user_account ua
             JOIN business_unit bu ON bu.business_unit_id = ? AND bu.business_unit_status = 'active'
             LEFT JOIN employee e ON e.user_account_id = ua.user_account_id AND e.employee_status = 'active'
             WHERE ua.user_account_id = ?
               AND ua.account_status = 'active'
               AND ua.is_super_admin = 1
             LIMIT 1"
        );
        $supStmt->execute([$businessUnitId, $actorUserId]);
        $supRow = $supStmt->fetch(PDO::FETCH_ASSOC);
        if ($supRow !== false) {
            return ($supRow['employee_id'] !== null && (int)$supRow['employee_id'] > 0)
                ? (int)$supRow['employee_id']
                : null;
        }

        throw new RuntimeException(
            'Only an authorized Business Manager for this business unit or a System Administrator may decide attendance requests.',
            self::ERR_FORBIDDEN
        );
    }

    /**
     * Strictly verify an active BUSINESS_MANAGER employee belonging to `$businessUnitId`
     * for the dedicated Business Manager self-confirmation action.
     */
    private function assertActiveUnitBusinessManagerForSelfConfirmInTransaction(
        int $actorUserId,
        int $businessUnitId
    ): int {
        if ($actorUserId <= 0 || $businessUnitId <= 0) {
            throw new RuntimeException(
                'Self-confirmation is available exclusively to an active Business Manager for their own business unit.',
                self::ERR_FORBIDDEN
            );
        }

        $stmt = $this->db->prepare(
            "SELECT e.employee_id
             FROM user_account ua
             JOIN employee e ON e.user_account_id = ua.user_account_id
                              AND e.employee_status = 'active'
             JOIN account_role ar ON ar.user_account_id = ua.user_account_id
                                  AND ar.business_unit_id = ?
             JOIN role r ON r.role_id = ar.role_id
                         AND r.role_name = 'BUSINESS_MANAGER'
             JOIN business_unit bu ON bu.business_unit_id = ar.business_unit_id
                                   AND bu.business_unit_status = 'active'
             WHERE ua.user_account_id = ?
               AND ua.account_status = 'active'
               AND (e.business_unit_id IS NULL OR e.business_unit_id = ?)
             LIMIT 1"
        );
        $stmt->execute([$businessUnitId, $actorUserId, $businessUnitId]);
        $empId = $stmt->fetchColumn();
        if ($empId !== false && (int)$empId > 0) {
            return (int)$empId;
        }

        throw new RuntimeException(
            'Self-confirmation is available exclusively to an active Business Manager for their own business unit.',
            self::ERR_FORBIDDEN
        );
    }

    /**
     * Check whether an employee has an approved daily attendance record for today
     * in their business unit's configured IANA timezone.
     *
     * @return array{checked_in:bool, status:string, business_date:?string, error:?string}
     */
    public function hasApprovedAttendanceToday(int $employeeId, int $businessUnitId, ?DateTimeImmutable $now = null): array
    {
        if ($employeeId <= 0 || $businessUnitId <= 0) {
            return [
                'checked_in' => false,
                'status' => self::STATUS_NOT_CHECKED_IN,
                'business_date' => null,
                'error' => 'An active employee profile is required to verify daily attendance.',
            ];
        }

        // Lazy zero-cron reconciliation of expired open shifts before evaluating gate.
        self::reconcileExpiredShifts($this->db, $now);

        $tzRes = AppointmentScheduleValidator::resolveUnitTimezoneStrict($this->db, $businessUnitId);
        if (!$tzRes['valid'] || !$tzRes['timezone'] instanceof DateTimeZone) {
            return [
                'checked_in' => false,
                'status' => self::STATUS_NOT_CHECKED_IN,
                'business_date' => null,
                'error' => (string)($tzRes['error'] ?? 'Business unit timezone is not configured.'),
            ];
        }

        $utcTz = new DateTimeZone('UTC');
        $utcInstant = $now !== null ? $now->setTimezone($utcTz) : new DateTimeImmutable('now', $utcTz);
        $businessDate = $utcInstant->setTimezone($tzRes['timezone'])->format('Y-m-d');

        $stmt = $this->db->prepare(
            'SELECT attendance_status, check_out_time, check_out_type
             FROM employee_attendance
             WHERE employee_id = ?
               AND business_unit_id = ?
               AND attendance_date = ?
             LIMIT 1'
        );
        $stmt->execute([$employeeId, $businessUnitId, $businessDate]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        if (is_array($row)) {
            $status = (string)($row['attendance_status'] ?? '');
            $checkOutTime = $row['check_out_time'] ?? null;
            if ($checkOutTime !== null && trim((string)$checkOutTime) !== '') {
                $coType = (string)($row['check_out_type'] ?? '');
                $msg = $coType === self::CHECKOUT_TYPE_MANUAL_EARLY
                    ? 'You have been checked out early by your Business Manager. Operational actions are blocked for the remainder of this shift.'
                    : 'Your shift has ended (auto checked-out after closing hours). Operational actions are blocked until your next check-in.';
                return [
                    'checked_in' => false,
                    'status' => self::STATUS_CHECKED_OUT,
                    'business_date' => $businessDate,
                    'error' => $msg,
                ];
            }

            if (in_array($status, [self::STATUS_FREE, self::STATUS_OCCUPIED_ON_DUTY], true)) {
                return [
                    'checked_in' => true,
                    'status' => $status,
                    'business_date' => $businessDate,
                    'error' => null,
                ];
            }
        }

        return [
            'checked_in' => false,
            'status' => self::STATUS_NOT_CHECKED_IN,
            'business_date' => $businessDate,
            'error' => 'Daily attendance approval is required before performing business actions. Please submit your check-in request on the Attendance page and wait for Business Manager approval.',
        ];
    }

    private static function normalizeOptionalNote(?string $raw, string $label): ?string
    {
        if ($raw === null) {
            return null;
        }
        $clean = trim($raw);
        if ($clean === '') {
            return null;
        }
        if (mb_strlen($clean) > 255) {
            throw new RuntimeException("{$label} cannot exceed 255 characters.", self::ERR_UNPROCESSABLE);
        }
        return $clean;
    }

    private function assertTopLevelTransaction(string $operation): void
    {
        if ($this->db->inTransaction()) {
            throw new RuntimeException("{$operation} must start its own top-level transaction.", self::ERR_CONFLICT);
        }
    }

    private static function isDuplicateKeyException(PDOException $e): bool
    {
        $sqlState = (string)($e->errorInfo[0] ?? $e->getCode());
        $driverCode = (int)($e->errorInfo[1] ?? 0);
        return $sqlState === '23000' && ($driverCode === 1062 || $driverCode === 0);
    }
}
