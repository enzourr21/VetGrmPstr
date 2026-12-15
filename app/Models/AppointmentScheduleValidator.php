<?php
declare(strict_types=1);

namespace App\Models;

use DateTimeImmutable;
use DateTimeZone;
use PDO;

/**
 * Authoritative Server-Side Appointment Scheduling & Overlap Validator.
 *
 * Enforces mandatory scheduling rules for Grooming Services and Veterinary Clinic:
 * - Rule A: Two appointments must NEVER start at the exact same time within the same business unit.
 * - Rule B: Actual interval overlap MAX(0, MIN(endA, endB) - MAX(startA, startB)) must not exceed
 *           the business unit's configured maximum allowed overlap.
 * - Rule C: Symmetrical check in both directions (whether new appointment starts before or after).
 * - Rule D: End times use actual service durations (individual, multiple, packages, add-ons).
 * - Concurrency: Locks the business_settings row (FOR UPDATE) inside transactions to prevent race conditions.
 */
class AppointmentScheduleValidator
{
    public const DEFAULT_MAX_OVERLAP_MINUTES = 15;
    public const DEFAULT_MIN_START_GAP_MINUTES = 15;

    /**
     * Canonical ISO-8601 day-of-week names (1 = Monday .. 7 = Sunday).
     */
    public const DAY_NAMES = [
        1 => 'Monday',
        2 => 'Tuesday',
        3 => 'Wednesday',
        4 => 'Thursday',
        5 => 'Friday',
        6 => 'Saturday',
        7 => 'Sunday',
    ];

    /**
     * Strictly resolve the configured IANA timezone for a business unit from business_settings.
     * Fails closed when missing, empty, or invalid — never silently falls back to PHP/MySQL server timezone.
     *
     * @return array{valid: bool, timezone: ?DateTimeZone, timezone_name: ?string, error: ?string, rule: ?string}
     */
    public static function resolveUnitTimezoneStrict(PDO $db, int $businessUnitId): array
    {
        try {
            $stmt = $db->prepare('SELECT timezone FROM business_settings WHERE business_unit_id = ? LIMIT 1');
            $stmt->execute([$businessUnitId]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
        } catch (\Throwable) {
            return [
                'valid' => false,
                'timezone' => null,
                'timezone_name' => null,
                'error' => 'Unable to load business timezone configuration. Scheduling is blocked until settings are configured.',
                'rule' => 'timezone',
            ];
        }

        if (!$row || !isset($row['timezone'])) {
            return [
                'valid' => false,
                'timezone' => null,
                'timezone_name' => null,
                'error' => 'Business timezone is not configured for this business unit. Please contact a Business Manager.',
                'rule' => 'timezone',
            ];
        }

        $tzName = trim((string)$row['timezone']);
        if ($tzName === '' || !in_array($tzName, DateTimeZone::listIdentifiers(), true)) {
            return [
                'valid' => false,
                'timezone' => null,
                'timezone_name' => $tzName !== '' ? $tzName : null,
                'error' => "Configured business timezone ('{$tzName}') is invalid. Please contact a Business Manager to update settings.",
                'rule' => 'timezone',
            ];
        }

        try {
            $tz = new DateTimeZone($tzName);
        } catch (\Throwable) {
            return [
                'valid' => false,
                'timezone' => null,
                'timezone_name' => $tzName,
                'error' => "Configured business timezone ('{$tzName}') is invalid. Please contact a Business Manager to update settings.",
                'rule' => 'timezone',
            ];
        }

        return [
            'valid' => true,
            'timezone' => $tz,
            'timezone_name' => $tzName,
            'error' => null,
            'rule' => null,
        ];
    }

    /**
     * Normalize a HH:MM or HH:MM:SS time string to HH:MM:SS, or return null if invalid.
     */
    public static function normalizeTimeString(?string $raw): ?string
    {
        if ($raw === null) {
            return null;
        }
        $clean = trim($raw);
        if (!preg_match('/^([01]\d|2[0-3]):([0-5]\d)(?::([0-5]\d))?$/', $clean, $m)) {
            return null;
        }
        return sprintf('%s:%s:%s', $m[1], $m[2], $m[3] ?? '00');
    }

    /**
     * Authoritatively validate that an appointment date, start time, and full duration fit
     * within the business unit's configured operating hours in the business unit's timezone.
     *
     * Fails closed on missing/invalid timezone, missing/incomplete/invalid operating hours,
     * closed days, start before opening, start at/after closing, or end extending beyond closing.
     * Ending exactly at closing time is permitted.
     *
     * @return array{
     *   valid: bool,
     *   error: ?string,
     *   rule: ?string,
     *   timezone: ?DateTimeZone,
     *   start_dt: ?DateTimeImmutable,
     *   end_dt: ?DateTimeImmutable,
     *   conflict_id: ?int
     * }
     */
    public static function validateOperatingHours(
        PDO $db,
        int $businessUnitId,
        string $date,
        ?string $startTime,
        int $durationMinutes
    ): array {
        $tzRes = self::resolveUnitTimezoneStrict($db, $businessUnitId);
        if (!$tzRes['valid'] || !$tzRes['timezone'] instanceof DateTimeZone) {
            return [
                'valid' => false,
                'error' => (string)$tzRes['error'],
                'rule' => 'timezone',
                'timezone' => null,
                'start_dt' => null,
                'end_dt' => null,
                'conflict_id' => null,
            ];
        }
        $tz = $tzRes['timezone'];

        $cleanDate = trim($date);
        $dateObj = DateTimeImmutable::createFromFormat('!Y-m-d', $cleanDate, $tz);
        if (!$dateObj || $dateObj->format('Y-m-d') !== $cleanDate) {
            return [
                'valid' => false,
                'error' => 'Invalid appointment date format.',
                'rule' => 'format',
                'timezone' => $tz,
                'start_dt' => null,
                'end_dt' => null,
                'conflict_id' => null,
            ];
        }

        $dayOfWeek = (int)$dateObj->format('N'); // 1 (Monday) .. 7 (Sunday)
        $dayName = self::DAY_NAMES[$dayOfWeek] ?? $dateObj->format('l');

        try {
            $ohStmt = $db->prepare(
                'SELECT is_open, open_time, close_time, day_name
                 FROM operating_hours
                 WHERE business_unit_id = ? AND day_of_week = ?
                 LIMIT 1'
            );
            $ohStmt->execute([$businessUnitId, $dayOfWeek]);
            $oh = $ohStmt->fetch(PDO::FETCH_ASSOC);
        } catch (\Throwable) {
            return [
                'valid' => false,
                'error' => "Unable to verify operating hours for {$dayName}. Scheduling is blocked until operating hours are configured.",
                'rule' => 'operating_hours_config',
                'timezone' => $tz,
                'start_dt' => null,
                'end_dt' => null,
                'conflict_id' => null,
            ];
        }

        if (!$oh) {
            return [
                'valid' => false,
                'error' => "Operating hours are not configured for {$dayName}. Please contact a Business Manager to configure weekly operating hours.",
                'rule' => 'operating_hours_config',
                'timezone' => $tz,
                'start_dt' => null,
                'end_dt' => null,
                'conflict_id' => null,
            ];
        }

        if (empty($oh['is_open'])) {
            return [
                'valid' => false,
                'error' => "This business unit is closed on {$dayName}s. Please choose another day.",
                'rule' => 'closed_day',
                'timezone' => $tz,
                'start_dt' => null,
                'end_dt' => null,
                'conflict_id' => null,
            ];
        }

        $openTime = self::normalizeTimeString(isset($oh['open_time']) ? (string)$oh['open_time'] : null);
        $closeTime = self::normalizeTimeString(isset($oh['close_time']) ? (string)$oh['close_time'] : null);
        if ($openTime === null || $closeTime === null) {
            return [
                'valid' => false,
                'error' => "Operating hours for {$dayName} are incomplete or invalid. Please contact a Business Manager.",
                'rule' => 'operating_hours_config',
                'timezone' => $tz,
                'start_dt' => null,
                'end_dt' => null,
                'conflict_id' => null,
            ];
        }

        $openDt = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', "{$cleanDate} {$openTime}", $tz);
        $closeDt = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', "{$cleanDate} {$closeTime}", $tz);
        if (!$openDt || !$closeDt || $closeDt <= $openDt) {
            return [
                'valid' => false,
                'error' => "Operating hours for {$dayName} have an invalid open/close range. Please contact a Business Manager.",
                'rule' => 'operating_hours_config',
                'timezone' => $tz,
                'start_dt' => null,
                'end_dt' => null,
                'conflict_id' => null,
            ];
        }

        // Allow date-only validation when caller has no preferred start time yet
        if ($startTime === null || trim($startTime) === '') {
            return [
                'valid' => true,
                'error' => null,
                'rule' => null,
                'timezone' => $tz,
                'start_dt' => null,
                'end_dt' => null,
                'conflict_id' => null,
            ];
        }

        $cleanStart = self::normalizeTimeString($startTime);
        if ($cleanStart === null) {
            return [
                'valid' => false,
                'error' => 'Invalid appointment start time format.',
                'rule' => 'format',
                'timezone' => $tz,
                'start_dt' => null,
                'end_dt' => null,
                'conflict_id' => null,
            ];
        }

        $startDt = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', "{$cleanDate} {$cleanStart}", $tz);
        if (!$startDt || $startDt->format('Y-m-d') !== $cleanDate || $startDt->format('H:i:s') !== $cleanStart) {
            return [
                'valid' => false,
                'error' => 'The selected appointment date and time is not valid in the business timezone.',
                'rule' => 'format',
                'timezone' => $tz,
                'start_dt' => null,
                'end_dt' => null,
                'conflict_id' => null,
            ];
        }

        $effectiveDuration = max(15, $durationMinutes);
        $endDt = $startDt->modify("+{$effectiveDuration} minutes");

        $openDisp = $openDt->format('g:i A');
        $closeDisp = $closeDt->format('g:i A');
        $startDisp = $startDt->format('g:i A');
        $endDisp = $endDt->format('g:i A');

        if ($startDt < $openDt) {
            return [
                'valid' => false,
                'error' => "Selected start time ({$startDisp}) is before {$dayName} operating hours ({$openDisp} – {$closeDisp}).",
                'rule' => 'before_open',
                'timezone' => $tz,
                'start_dt' => $startDt,
                'end_dt' => $endDt,
                'conflict_id' => null,
            ];
        }

        if ($startDt >= $closeDt) {
            return [
                'valid' => false,
                'error' => "Selected start time ({$startDisp}) is at or after {$dayName} closing time ({$openDisp} – {$closeDisp}).",
                'rule' => 'at_or_after_close',
                'timezone' => $tz,
                'start_dt' => $startDt,
                'end_dt' => $endDt,
                'conflict_id' => null,
            ];
        }

        if ($endDt > $closeDt) {
            return [
                'valid' => false,
                'error' => "The appointment ({$startDisp} – {$endDisp}, {$effectiveDuration} min) extends beyond {$dayName} closing time ({$closeDisp}). Please choose an earlier time.",
                'rule' => 'exceeds_close',
                'timezone' => $tz,
                'start_dt' => $startDt,
                'end_dt' => $endDt,
                'conflict_id' => null,
            ];
        }

        return [
            'valid' => true,
            'error' => null,
            'rule' => null,
            'timezone' => $tz,
            'start_dt' => $startDt,
            'end_dt' => $endDt,
            'conflict_id' => null,
        ];
    }

    /**
     * Retrieve the configured maximum appointment overlap for a business unit.
     */
    public static function getMaxOverlapMinutes(PDO $db, int $businessUnitId): int
    {
        try {
            $stmt = $db->prepare("SELECT max_appointment_overlap_minutes FROM business_settings WHERE business_unit_id = ? LIMIT 1");
            $stmt->execute([$businessUnitId]);
            $val = $stmt->fetchColumn();
            if ($val !== false && $val !== null && is_numeric($val) && (int)$val >= 0) {
                return (int)$val;
            }
        } catch (\Throwable $e) {
            // Fallback gracefully to default
        }
        return self::DEFAULT_MAX_OVERLAP_MINUTES;
    }

    /**
     * Update the maximum appointment overlap for a business unit.
     */
    public static function updateMaxOverlapMinutes(PDO $db, int $businessUnitId, int $minutes): void
    {
        if ($minutes < 0) {
            throw new \InvalidArgumentException('Maximum Appointment Overlap must be a non-negative whole number.');
        }

        $stmt = $db->prepare("UPDATE business_settings SET max_appointment_overlap_minutes = ?, updated_at = NOW() WHERE business_unit_id = ?");
        $stmt->execute([$minutes, $businessUnitId]);
    }

    /**
     * Retrieve the configured minimum start-time spacing (minutes) between appointments for a business unit.
     */
    public static function getMinStartGapMinutes(PDO $db, int $businessUnitId): int
    {
        try {
            $stmt = $db->prepare("SELECT min_appointment_start_gap_minutes FROM business_settings WHERE business_unit_id = ? LIMIT 1");
            $stmt->execute([$businessUnitId]);
            $val = $stmt->fetchColumn();
            if ($val !== false && $val !== null && is_numeric($val) && (int)$val >= 0) {
                return (int)$val;
            }
        } catch (\Throwable $e) {
            // Fallback gracefully to default
        }
        return self::DEFAULT_MIN_START_GAP_MINUTES;
    }

    /**
     * Update the minimum start-time spacing (minutes) between appointments for a business unit.
     */
    public static function updateMinStartGapMinutes(PDO $db, int $businessUnitId, int $minutes): void
    {
        if ($minutes < 0) {
            throw new \InvalidArgumentException('Minimum Start-Time Gap must be a non-negative whole number.');
        }

        $stmt = $db->prepare("UPDATE business_settings SET min_appointment_start_gap_minutes = ?, updated_at = NOW() WHERE business_unit_id = ?");
        $stmt->execute([$minutes, $businessUnitId]);
    }

    /**
     * Calculate estimated total duration for a list of service IDs.
     * Preserves repeated service IDs across multiple pets (each occurrence contributes its duration).
     */
    public static function calculateServiceDuration(PDO $db, array $serviceIds): int
    {
        $rawIds = array_values(array_filter(array_map('intval', $serviceIds), fn($id) => $id > 0));
        if (empty($rawIds)) {
            return 30;
        }

        $uniqueIds = array_values(array_unique($rawIds));
        $ph = implode(',', array_fill(0, count($uniqueIds), '?'));
        $stmt = $db->prepare("SELECT service_id, estimated_duration_minutes FROM service WHERE service_id IN ($ph)");
        $stmt->execute($uniqueIds);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $durById = [];
        foreach ($rows as $r) {
            $rawDur = (int)($r['estimated_duration_minutes'] ?? 0);
            $durById[(int)$r['service_id']] = $rawDur > 0 ? max(15, $rawDur) : 30;
        }

        $totalMinutes = 0;
        foreach ($rawIds as $sid) {
            if (isset($durById[$sid])) {
                $totalMinutes += $durById[$sid];
            }
        }

        return $totalMinutes > 0 ? max(15, $totalMinutes) : 30;
    }

    /**
     * Load active per-pet service occurrences for an appointment without Cartesian-product joins.
     *
     * Rules:
     * - Queries performed_service and requested_pet_service separately.
     * - Correlates performed_service rows to their originating requested_pet_service via
     *   requested_pet_service_id (and fallback (appointment_pet_id, service_id)) so the same
     *   pet-service occurrence is never counted twice.
     * - Preserves identical services across different pets (distinct appointment_pet_id).
     * - Preserves requested services that have no corresponding performed_service row.
     * - Preserves standalone performed_service rows (requested_pet_service_id IS NULL).
     * - Excludes cancelled performed_service rows (and suppresses their covered requested rows)
     *   and excludes declined requested_pet_service rows.
     * - Does not multiply duration by quantity.
     *
     * @return array<int, array<string, mixed>>
     */
    public static function loadActiveServiceOccurrences(
        PDO $db,
        int $appointmentId,
        bool $includePerformer = false
    ): array {
        $performerSelect = $includePerformer
            ? ", CONCAT(e.first_name, ' ', e.last_name) AS performer_name, e.position AS performer_position"
            : '';
        $performerJoin = $includePerformer
            ? ' LEFT JOIN employee e ON e.employee_id = ps.performer_employee_id'
            : '';

        $psStmt = $db->prepare(
            "SELECT ps.performed_service_id, ps.requested_pet_service_id, ps.appointment_pet_id,
                    ps.service_id, ps.performed_price, ps.performed_status, ps.performer_employee_id,
                    s.service_name, s.base_price, s.estimated_duration_minutes{$performerSelect}
             FROM performed_service ps
             JOIN appointment_pet ap ON ap.appointment_pet_id = ps.appointment_pet_id
             JOIN service s ON s.service_id = ps.service_id{$performerJoin}
             WHERE ap.appointment_id = ?
             ORDER BY ps.performed_service_id ASC"
        );
        $psStmt->execute([$appointmentId]);
        $performedRows = $psStmt->fetchAll(PDO::FETCH_ASSOC);

        $occurrences = [];
        $coveredRequestedIds = [];
        $coveredPetServicePairs = [];

        foreach ($performedRows as $ps) {
            $apId = (int)$ps['appointment_pet_id'];
            $sid = (int)$ps['service_id'];
            if (!empty($ps['requested_pet_service_id'])) {
                $coveredRequestedIds[(int)$ps['requested_pet_service_id']] = true;
            }
            $coveredPetServicePairs["{$apId}:{$sid}"] = true;

            if ((string)($ps['performed_status'] ?? '') === 'cancelled') {
                continue;
            }

            $rawDur = (int)($ps['estimated_duration_minutes'] ?? 0);
            $occurrences[] = [
                'source' => 'performed',
                'performed_service_id' => (int)$ps['performed_service_id'],
                'requested_pet_service_id' => !empty($ps['requested_pet_service_id']) ? (int)$ps['requested_pet_service_id'] : null,
                'appointment_pet_id' => $apId,
                'service_id' => $sid,
                'service_name' => (string)$ps['service_name'],
                'base_price' => (float)$ps['base_price'],
                'performed_price' => (float)$ps['performed_price'],
                'price' => (float)($ps['performed_price'] ?? $ps['base_price']),
                'estimated_duration_minutes' => $rawDur,
                'duration_minutes' => $rawDur > 0 ? max(15, $rawDur) : 30,
                'performed_status' => (string)$ps['performed_status'],
                'performer_employee_id' => !empty($ps['performer_employee_id']) ? (int)$ps['performer_employee_id'] : null,
                'performer_name' => $includePerformer ? ($ps['performer_name'] ?? null) : null,
                'performer_position' => $includePerformer ? ($ps['performer_position'] ?? null) : null,
            ];
        }

        $rpsStmt = $db->prepare(
            "SELECT rps.requested_pet_service_id, rps.appointment_pet_id,
                    rps.service_id, rps.requested_price, rps.request_status,
                    s.service_name, s.base_price, s.estimated_duration_minutes
             FROM requested_pet_service rps
             JOIN appointment_pet ap ON ap.appointment_pet_id = rps.appointment_pet_id
             JOIN service s ON s.service_id = rps.service_id
             WHERE ap.appointment_id = ?
               AND rps.request_status <> 'declined'
             ORDER BY rps.requested_pet_service_id ASC"
        );
        $rpsStmt->execute([$appointmentId]);
        $requestedRows = $rpsStmt->fetchAll(PDO::FETCH_ASSOC);

        foreach ($requestedRows as $rps) {
            $rpsId = (int)$rps['requested_pet_service_id'];
            $apId = (int)$rps['appointment_pet_id'];
            $sid = (int)$rps['service_id'];

            if (isset($coveredRequestedIds[$rpsId]) || isset($coveredPetServicePairs["{$apId}:{$sid}"])) {
                continue;
            }

            $rawDur = (int)($rps['estimated_duration_minutes'] ?? 0);
            $occurrences[] = [
                'source' => 'requested',
                'performed_service_id' => null,
                'requested_pet_service_id' => $rpsId,
                'appointment_pet_id' => $apId,
                'service_id' => $sid,
                'service_name' => (string)$rps['service_name'],
                'base_price' => (float)$rps['base_price'],
                'performed_price' => null,
                'price' => (float)($rps['requested_price'] ?? $rps['base_price']),
                'estimated_duration_minutes' => $rawDur,
                'duration_minutes' => $rawDur > 0 ? max(15, $rawDur) : 30,
                'performed_status' => null,
                'performer_employee_id' => null,
                'performer_name' => null,
                'performer_position' => null,
            ];
        }

        return $occurrences;
    }

    /**
     * Sum active service duration across a list of occurrences returned by loadActiveServiceOccurrences().
     */
    public static function sumOccurrenceDurationMinutes(array $occurrences, int $defaultMinutes = 30): int
    {
        if (empty($occurrences)) {
            return $defaultMinutes;
        }

        $total = 0;
        foreach ($occurrences as $occ) {
            $dur = (int)($occ['duration_minutes'] ?? 0);
            $total += $dur > 0 ? $dur : 30;
        }

        return $total > 0 ? max(15, $total) : $defaultMinutes;
    }

    /**
     * Calculate total active appointment duration in minutes from correlated pet-service occurrences.
     */
    public static function calculateAppointmentDuration(
        PDO $db,
        int $appointmentId,
        int $defaultMinutes = 30
    ): int {
        $occurrences = self::loadActiveServiceOccurrences($db, $appointmentId, false);
        return self::sumOccurrenceDurationMinutes($occurrences, $defaultMinutes);
    }

    /**
     * Zero-cron lazy expiration: mark all overdue Awaiting Customer Response proposals as Expired,
     * releasing their soft-held slots immediately. Safe to call on every schedule/booking read or write.
     */
    public static function reconcileExpiredProposals(PDO $db): int
    {
        try {
            $expiredIdStmt = $db->prepare("SELECT appointment_status_id FROM appointment_status WHERE status_name = 'Expired' LIMIT 1");
            $expiredIdStmt->execute();
            $expiredStatusId = $expiredIdStmt->fetchColumn();
            if ($expiredStatusId === false) {
                return 0;
            }

            $awaitingIdStmt = $db->prepare("SELECT appointment_status_id FROM appointment_status WHERE status_name = 'Awaiting Customer Response' LIMIT 1");
            $awaitingIdStmt->execute();
            $awaitingStatusId = $awaitingIdStmt->fetchColumn();
            if ($awaitingStatusId === false) {
                return 0;
            }

            $sel = $db->prepare(
                "SELECT appointment_id, customer_id, business_unit_id, notes, expiration_reason
                 FROM appointment
                 WHERE appointment_status_id = ?
                   AND proposal_expires_at IS NOT NULL
                   AND proposal_expires_at < UTC_TIMESTAMP()"
            );
            $sel->execute([(int)$awaitingStatusId]);
            $expiringRows = $sel->fetchAll(\PDO::FETCH_ASSOC) ?: [];

            if ($expiringRows === []) {
                return 0;
            }

            $up = $db->prepare(
                "UPDATE appointment
                 SET appointment_status_id = ?,
                     expiration_reason = COALESCE(expiration_reason, 'No customer response within 20 minutes'),
                     updated_at = NOW()
                 WHERE appointment_status_id = ?
                   AND proposal_expires_at IS NOT NULL
                   AND proposal_expires_at < UTC_TIMESTAMP()"
            );
            $up->execute([(int)$expiredStatusId, (int)$awaitingStatusId]);
            $affected = $up->rowCount();

            if ($affected > 0) {
                foreach ($expiringRows as $row) {
                    $notesData = json_decode((string)($row['notes'] ?? ''), true);
                    $isGuest = is_array($notesData) && ($notesData['customer_type'] ?? '') === 'guest';
                    if (!$isGuest && !empty($row['customer_id'])) {
                        \App\Services\CustomerNotificationService::notifyAppointmentExpired(
                            $db,
                            (int)$row['customer_id'],
                            (int)$row['appointment_id'],
                            (int)$row['business_unit_id'],
                            (string)($row['expiration_reason'] ?: 'No customer response within 20 minutes')
                        );
                    }
                }
            }

            return $affected;
        } catch (\Throwable $e) {
            return 0;
        }
    }

    /**
     * Alias for validateAppointment() implementing the Pass 4 15-minute overlap rule.
     */
    public static function checkSlotOverlap(
        PDO $db,
        int $businessUnitId,
        string $date,
        string $startTime,
        int $durationMinutes,
        int $excludeAppointmentId = 0,
        ?int $maxOverlapMinutes = null,
        bool $forUpdate = false
    ): array {
        return self::validateAppointment(
            $db,
            $businessUnitId,
            $date,
            $startTime,
            $durationMinutes,
            $excludeAppointmentId,
            $maxOverlapMinutes,
            $forUpdate
        );
    }

    /**
     * Authoritatively validate appointment timing and overlap constraints.
     *
     * Rules:
     * 1. Lazily expires overdue proposals before checking conflicts.
     * 2. Blocking pool includes active scheduled appointments (Confirmed, Checked-In, In Progress,
     *    scheduled Grooming Pending) AND unexpired soft-held proposals (Awaiting Customer Response
     *    with proposal_expires_at > UTC_TIMESTAMP()). Excludes Cancelled, Rejected, Expired,
     *    No-Show, Completed, and the appointment itself.
     * 3. Blocks nested/enclosing slots (X inside A or A inside X) and exact same start times.
     * 4. Allows boundary overlaps <= maxOverlapMinutes (default 15m); rejects > maxOverlapMinutes.
     */
    public static function validateAppointment(
        PDO $db,
        int $businessUnitId,
        string $date,
        string $startTime,
        int $durationMinutes,
        int $excludeAppointmentId = 0,
        ?int $maxOverlapMinutes = null,
        bool $forUpdate = false
    ): array {
        // 1. Lazily expire overdue proposals so stale soft-holds never cause false conflicts
        self::reconcileExpiredProposals($db);

        $minStartGapMinutes = null;

        // Concurrency Control: Serialize confirmation/booking within the business unit
        if ($forUpdate && $db->inTransaction()) {
            try {
                $lockStmt = $db->prepare("SELECT setting_id, max_appointment_overlap_minutes, min_appointment_start_gap_minutes FROM business_settings WHERE business_unit_id = ? FOR UPDATE");
                $lockStmt->execute([$businessUnitId]);
                $lockedRow = $lockStmt->fetch(PDO::FETCH_ASSOC);
            } catch (\Throwable $e) {
                $lockStmt = $db->prepare("SELECT setting_id, max_appointment_overlap_minutes FROM business_settings WHERE business_unit_id = ? FOR UPDATE");
                $lockStmt->execute([$businessUnitId]);
                $lockedRow = $lockStmt->fetch(PDO::FETCH_ASSOC);
            }
            if ($maxOverlapMinutes === null && $lockedRow && isset($lockedRow['max_appointment_overlap_minutes'])) {
                $maxOverlapMinutes = (int)$lockedRow['max_appointment_overlap_minutes'];
            }
            if ($lockedRow && isset($lockedRow['min_appointment_start_gap_minutes']) && is_numeric($lockedRow['min_appointment_start_gap_minutes'])) {
                $minStartGapMinutes = max(0, (int)$lockedRow['min_appointment_start_gap_minutes']);
            }
        }

        if ($maxOverlapMinutes === null) {
            $maxOverlapMinutes = self::getMaxOverlapMinutes($db, $businessUnitId);
        }
        if ($minStartGapMinutes === null) {
            $minStartGapMinutes = self::getMinStartGapMinutes($db, $businessUnitId);
        }

        // Enforce business-unit timezone and full-duration operating hours (fail-closed)
        $ohResult = self::validateOperatingHours($db, $businessUnitId, $date, $startTime, $durationMinutes);
        if (!$ohResult['valid']) {
            return $ohResult;
        }

        /** @var DateTimeZone $tz */
        $tz = $ohResult['timezone'];
        /** @var DateTimeImmutable $targetStartDt */
        $targetStartDt = $ohResult['start_dt'];
        /** @var DateTimeImmutable $targetEndDt */
        $targetEndDt = $ohResult['end_dt'];
        $targetStartTs = $targetStartDt->getTimestamp();
        $targetEndTs = $targetEndDt->getTimestamp();

        // Query active blocking appointments AND unexpired soft-held proposals on $date
        $stmt = $db->prepare(
            "SELECT a.appointment_id, a.preferred_date, a.preferred_time,
                    a.appointment_begin, a.appointment_end,
                    a.proposed_start_at, a.proposed_end_at, a.proposal_expires_at,
                    st.status_name
             FROM appointment a
             JOIN appointment_status st ON st.appointment_status_id = a.appointment_status_id
             WHERE a.business_unit_id = ?
               AND a.appointment_id <> ?
               AND (
                   (
                       (st.status_name IN ('Confirmed', 'Checked-In', 'In Progress')
                        OR (st.status_name = 'Pending' AND a.appointment_begin IS NOT NULL))
                       AND a.preferred_date = ?
                   )
                   OR (
                       st.status_name = 'Awaiting Customer Response'
                       AND a.proposal_expires_at IS NOT NULL
                       AND a.proposal_expires_at > UTC_TIMESTAMP()
                       AND a.proposed_start_at IS NOT NULL
                       AND DATE(a.proposed_start_at) = ?
                   )
               )
             ORDER BY COALESCE(a.appointment_begin, a.proposed_start_at, CONCAT(a.preferred_date, ' ', COALESCE(a.preferred_time, '09:00:00'))) ASC, a.appointment_id ASC"
        );
        $stmt->execute([$businessUnitId, $excludeAppointmentId, $date, $date]);
        $existingAppts = $stmt->fetchAll(PDO::FETCH_ASSOC);

        foreach ($existingAppts as $row) {
            $isSoftHold = ((string)$row['status_name'] === 'Awaiting Customer Response');
            if ($isSoftHold) {
                $rawStart = (string)$row['proposed_start_at'];
                $rawEnd = !empty($row['proposed_end_at']) ? (string)$row['proposed_end_at'] : null;
            } else {
                $rawStart = !empty($row['appointment_begin'])
                    ? (string)$row['appointment_begin']
                    : ((string)$row['preferred_date'] . ' ' . ((string)($row['preferred_time'] ?: '09:00:00')));
                $rawEnd = !empty($row['appointment_end']) ? (string)$row['appointment_end'] : null;
            }

            $existStartDt = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', substr($rawStart, 0, 19), $tz);
            if (!$existStartDt) {
                continue;
            }
            $existStartTs = $existStartDt->getTimestamp();

            if ($rawEnd !== null) {
                $existEndDt = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', substr($rawEnd, 0, 19), $tz);
                if (!$existEndDt) {
                    $dur = self::calculateAppointmentDuration($db, (int)$row['appointment_id'], 30);
                    $existEndDt = $existStartDt->modify("+{$dur} minutes");
                }
            } else {
                $dur = self::calculateAppointmentDuration($db, (int)$row['appointment_id'], 30);
                $existEndDt = $existStartDt->modify("+{$dur} minutes");
            }
            $existEndTs = $existEndDt->getTimestamp();

            $existStartDisplay = $existStartDt->format('g:i A');
            $existEndDisplay = $existEndDt->format('g:i A');
            $endByDisplay = $existStartDt->modify("+{$maxOverlapMinutes} minutes")->format('g:i A');
            $startAtDisplay = $existEndDt->modify("-{$maxOverlapMinutes} minutes")->format('g:i A');
            $holdTag = $isSoftHold ? ' (active 20-min proposal hold)' : '';
            $actionableMsg = "Conflicts with Appointment #{$row['appointment_id']} ({$existStartDisplay} – {$existEndDisplay}){$holdTag}. Schedule this slot to end by {$endByDisplay} or start at/after {$startAtDisplay}.";

            // RULE 1 — Block nested/enclosing slots (X inside A or A inside X) and identical start times
            $isNestedOrEnclosing = ($targetStartTs >= $existStartTs && $targetEndTs <= $existEndTs)
                || ($targetStartTs <= $existStartTs && $targetEndTs >= $existEndTs);

            if ($isNestedOrEnclosing || $targetStartTs === $existStartTs) {
                return [
                    'valid' => false,
                    'error' => $actionableMsg,
                    'rule' => $targetStartTs === $existStartTs ? 'same_start' : 'nested_or_enclosing',
                    'conflict_id' => (int)$row['appointment_id'],
                    'conflict_start' => $existStartDt->format('H:i:s'),
                    'conflict_end' => $existEndDt->format('H:i:s'),
                    'end_by' => $endByDisplay,
                    'start_at' => $startAtDisplay,
                    'max_allowed' => $maxOverlapMinutes,
                ];
            }

            // RULE 2 — Configurable Minimum Start-Time Spacing (symmetrical before/after start time)
            if ($minStartGapMinutes > 0) {
                $startGapSecs = abs($targetStartTs - $existStartTs);
                if ($startGapSecs < ($minStartGapMinutes * 60)) {
                    $beforeGapDisplay = $existStartDt->modify("-{$minStartGapMinutes} minutes")->format('g:i A');
                    $afterGapDisplay = $existStartDt->modify("+{$minStartGapMinutes} minutes")->format('g:i A');
                    return [
                        'valid' => false,
                        'error' => "Start time conflicts with Appointment #{$row['appointment_id']} ({$existStartDisplay} – {$existEndDisplay}){$holdTag}. Appointments must start at least {$minStartGapMinutes} minutes apart (schedule at/before {$beforeGapDisplay} or at/after {$afterGapDisplay}).",
                        'rule' => 'min_start_gap',
                        'conflict_id' => (int)$row['appointment_id'],
                        'min_start_gap' => $minStartGapMinutes,
                        'conflict_start' => $existStartDt->format('H:i:s'),
                        'conflict_end' => $existEndDt->format('H:i:s'),
                        'end_by' => $beforeGapDisplay,
                        'start_at' => $afterGapDisplay,
                        'max_allowed' => $maxOverlapMinutes,
                    ];
                }
            }

            // RULE 3 — Configurable Boundary Overlap Tolerance: overlap_minutes = min(A_end, X_end) - max(A_start, X_start)
            $overlapSecs = max(0, min($targetEndTs, $existEndTs) - max($targetStartTs, $existStartTs));
            $overlapMins = (int)ceil($overlapSecs / 60);

            if ($overlapMins > $maxOverlapMinutes) {
                return [
                    'valid' => false,
                    'error' => $actionableMsg,
                    'rule' => 'max_overlap',
                    'conflict_id' => (int)$row['appointment_id'],
                    'overlap_minutes' => $overlapMins,
                    'max_allowed' => $maxOverlapMinutes,
                    'conflict_start' => $existStartDt->format('H:i:s'),
                    'conflict_end' => $existEndDt->format('H:i:s'),
                    'end_by' => $endByDisplay,
                    'start_at' => $startAtDisplay,
                ];
            }
        }

        return [
            'valid' => true,
            'error' => null,
            'rule' => null,
            'conflict_id' => null,
            'overlap_minutes' => 0,
            'max_allowed' => $maxOverlapMinutes,
            'timezone' => $tz,
            'start_dt' => $targetStartDt,
            'end_dt' => $targetEndDt,
        ];
    }
}

