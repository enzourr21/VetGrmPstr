<?php
declare(strict_types=1);

namespace App\Models;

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
     * Authoritatively validate appointment timing and overlap constraints.
     *
     * @param PDO $db
     * @param int $businessUnitId Business unit (2 = Vet Clinic, 3 = Grooming Services)
     * @param string $date Date formatted as 'Y-m-d'
     * @param string $startTime Time formatted as 'H:i' or 'H:i:s'
     * @param int $durationMinutes Duration of the appointment in minutes
     * @param int $excludeAppointmentId Appointment ID to exclude from self-comparison
     * @param int|null $maxOverlapMinutes Override limit, or null to load saved setting
     * @param bool $forUpdate Set true inside database transaction to acquire exclusive lock
     * @return array [
     *     'valid' => bool,
     *     'error' => ?string,
     *     'rule' => ?string ('same_start' | 'max_overlap'),
     *     'conflict_id' => ?int,
     *     'overlap_minutes' => ?int,
     *     'max_allowed' => ?int,
     * ]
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
        // Concurrency Control: Serialize confirmation/booking within the business unit
        if ($forUpdate && $db->inTransaction()) {
            $lockStmt = $db->prepare("SELECT setting_id, max_appointment_overlap_minutes FROM business_settings WHERE business_unit_id = ? FOR UPDATE");
            $lockStmt->execute([$businessUnitId]);
            $lockedRow = $lockStmt->fetch(PDO::FETCH_ASSOC);
            if ($maxOverlapMinutes === null && $lockedRow && isset($lockedRow['max_appointment_overlap_minutes'])) {
                $maxOverlapMinutes = (int)$lockedRow['max_appointment_overlap_minutes'];
            }
        }

        if ($maxOverlapMinutes === null) {
            $maxOverlapMinutes = self::getMaxOverlapMinutes($db, $businessUnitId);
        }

        // Clean time format
        if (preg_match('/^\d{1,2}:\d{2}$/', $startTime)) {
            $startTime .= ':00';
        }

        $targetStartTs = strtotime("$date $startTime");
        if ($targetStartTs === false) {
            return [
                'valid' => false,
                'error' => 'Invalid appointment date or start time format.',
                'rule' => 'format',
                'conflict_id' => null,
            ];
        }

        $durationMinutes = max(15, $durationMinutes);
        $targetEndTs = $targetStartTs + ($durationMinutes * 60);

        // Query active appointments that occupy the schedule on that date.
        // Unconfirmed Pending requests (appointment_begin IS NULL) and Awaiting Customer Response do not reserve slots,
        // whereas scheduled Grooming appointments auto-promoted to Pending (appointment_begin IS NOT NULL) still do.
        $stmt = $db->prepare(
            "SELECT a.appointment_id, a.preferred_date, a.preferred_time, a.appointment_begin, a.appointment_end,
                    st.status_name
             FROM appointment a
             JOIN appointment_status st ON st.appointment_status_id = a.appointment_status_id
             WHERE a.business_unit_id = ?
               AND a.preferred_date = ?
               AND (
                   st.status_name IN ('Confirmed', 'In Progress', 'Completed')
                   OR (st.status_name = 'Pending' AND a.appointment_begin IS NOT NULL)
               )
               AND a.appointment_id <> ?
             ORDER BY COALESCE(TIME(a.appointment_begin), a.preferred_time) ASC, a.appointment_id ASC"
        );
        $stmt->execute([$businessUnitId, $date, $excludeAppointmentId]);
        $existingAppts = $stmt->fetchAll(PDO::FETCH_ASSOC);

        foreach ($existingAppts as $row) {
            $rawStart = !empty($row['appointment_begin']) ? $row['appointment_begin'] : ($row['preferred_date'] . ' ' . ($row['preferred_time'] ?: '09:00:00'));
            $existStartTs = strtotime((string)$rawStart);

            if (!empty($row['appointment_end'])) {
                $existEndTs = strtotime((string)$row['appointment_end']);
            } else {
                $dur = self::calculateAppointmentDuration($db, (int)$row['appointment_id'], 30);
                $existEndTs = $existStartTs + ($dur * 60);
            }

            // RULE A — Same start time is ALWAYS prohibited within the business unit
            if ($targetStartTs === $existStartTs) {
                $timeDisplay = date('g:i A', $existStartTs);
                return [
                    'valid' => false,
                    'error' => "An existing appointment (#{$row['appointment_id']}) is already scheduled at the exact same start time ({$timeDisplay}). Two appointments must never have identical start times within the same business unit.",
                    'rule' => 'same_start',
                    'conflict_id' => (int)$row['appointment_id'],
                    'conflict_start' => date('H:i:s', $existStartTs),
                    'conflict_end' => date('H:i:s', $existEndTs),
                    'max_allowed' => $maxOverlapMinutes,
                ];
            }

            // RULE B & C — Maximum overlap duration (bidirectional interval intersection)
            // Overlap Minutes = MAX(0, MIN(endA, endB) - MAX(startA, startB))
            $overlapSecs = max(0, min($targetEndTs, $existEndTs) - max($targetStartTs, $existStartTs));
            $overlapMins = (int)ceil($overlapSecs / 60);

            if ($overlapMins > 0 && $overlapMins > $maxOverlapMinutes) {
                $existStartDisplay = date('g:i A', $existStartTs);
                $existEndDisplay = date('g:i A', $existEndTs);
                return [
                    'valid' => false,
                    'error' => "The requested appointment overlaps with appointment #{$row['appointment_id']} ({$existStartDisplay} – {$existEndDisplay}) by {$overlapMins} minutes, which exceeds the allowed maximum overlap of {$maxOverlapMinutes} minutes.",
                    'rule' => 'max_overlap',
                    'conflict_id' => (int)$row['appointment_id'],
                    'overlap_minutes' => $overlapMins,
                    'max_allowed' => $maxOverlapMinutes,
                    'conflict_start' => date('H:i:s', $existStartTs),
                    'conflict_end' => date('H:i:s', $existEndTs),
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
        ];
    }
}

