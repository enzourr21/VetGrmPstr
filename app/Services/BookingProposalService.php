<?php
declare(strict_types=1);

namespace App\Services;

use App\Models\AppointmentScheduleValidator;
use App\Models\Audit;
use App\Models\Units;
use DateTimeImmutable;
use DateTimeZone;
use PDO;
use Throwable;

/**
 * Pass 4: Centralized Booking Proposal & 20-Minute Soft-Hold Negotiation Service.
 *
 * Applies uniformly to both Veterinary Clinic (Unit 2) and Grooming Services (Unit 3):
 * - Zero-cron lazy expiration (`reconcileExpiredProposals`)
 * - Staff alternative time proposal with 15-minute overlap enforcement & 20-minute UTC soft-hold
 * - Customer Accept Proposed Time (re-validates expiry + 15-minute overlap inside transaction)
 * - Customer Counter-Proposal strictly capped at 1 (`counter_proposal_count < 1`), releasing soft-hold
 * - Customer Cancel Booking, releasing soft-hold
 */
final class BookingProposalService
{
    public const PROPOSAL_TTL_MINUTES = 20;
    public const MAX_CUSTOMER_COUNTER_PROPOSALS = 1;

    /**
     * Zero-cron lazy expiration of overdue proposals.
     */
    public static function reconcileExpiredProposals(PDO $db): int
    {
        return AppointmentScheduleValidator::reconcileExpiredProposals($db);
    }

    /**
     * Format a UTC DATETIME string into Asia/Manila for customer/staff display.
     */
    public static function formatDeadlineManila(?string $expiresAtUtc, string $format = 'g:i A'): ?string
    {
        if ($expiresAtUtc === null || trim($expiresAtUtc) === '') {
            return null;
        }
        try {
            $dt = new DateTimeImmutable(trim($expiresAtUtc), new DateTimeZone('UTC'));
            return $dt->setTimezone(new DateTimeZone('Asia/Manila'))->format($format);
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * Format a UTC DATETIME string as ISO-8601 UTC (`2026-12-13T10:20:00Z`) for client countdown sync.
     */
    public static function formatIsoUtc(?string $expiresAtUtc): ?string
    {
        if ($expiresAtUtc === null || trim($expiresAtUtc) === '') {
            return null;
        }
        try {
            $dt = new DateTimeImmutable(trim($expiresAtUtc), new DateTimeZone('UTC'));
            return $dt->format('Y-m-d\TH:i:s\Z');
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * Staff proposes an alternative date/time for a Pending or Awaiting Customer Response booking.
     * Runs the 15-minute overlap check, stores proposed_start_at / proposed_end_at,
     * sets status = 'Awaiting Customer Response', and sets proposal_expires_at = UTC + 20 minutes.
     *
     * @return array{ok:bool, code:int, error?:string, proposed_start_at?:string, proposed_end_at?:string, proposal_expires_at?:string}
     */
    public static function proposeAlternativeTime(
        PDO $db,
        int $appointmentId,
        int $businessUnitId,
        string $proposedDate,
        string $proposedTime,
        string $proposalNote,
        int $actorUserId,
        ?int $actorEmployeeId = null
    ): array {
        self::reconcileExpiredProposals($db);

        $proposedDate = trim($proposedDate);
        $proposedTime = trim($proposedTime);
        $proposalNote = trim($proposalNote);

        if ($proposedDate === '' || $proposedTime === '') {
            return ['ok' => false, 'code' => 422, 'error' => 'Both proposed date and time are required.'];
        }

        $awaitingStatusId = (int)$db->query(
            "SELECT appointment_status_id FROM appointment_status WHERE status_name = 'Awaiting Customer Response' LIMIT 1"
        )->fetchColumn();
        if ($awaitingStatusId <= 0) {
            return ['ok' => false, 'code' => 500, 'error' => 'Appointment status configuration is missing Awaiting Customer Response.'];
        }

        $db->beginTransaction();
        try {
            $stmt = $db->prepare(
                "SELECT a.*, st.status_name
                 FROM appointment a
                 JOIN appointment_status st ON st.appointment_status_id = a.appointment_status_id
                 WHERE a.appointment_id = ? AND a.business_unit_id = ?
                 LIMIT 1
                 FOR UPDATE"
            );
            $stmt->execute([$appointmentId, $businessUnitId]);
            $appt = $stmt->fetch(PDO::FETCH_ASSOC);

            if (!$appt) {
                $db->rollBack();
                return ['ok' => false, 'code' => 404, 'error' => 'Appointment request not found.'];
            }
            if (!in_array((string)$appt['status_name'], ['Pending', 'Awaiting Customer Response'], true)) {
                $db->rollBack();
                return ['ok' => false, 'code' => 422, 'error' => 'Appointment request is not eligible for an alternative time proposal.'];
            }

            $defaultDuration = ($businessUnitId === Units::groomingId()) ? 45 : 30;
            $durationMinutes = AppointmentScheduleValidator::calculateAppointmentDuration($db, $appointmentId, $defaultDuration);

            // Enforce 15-minute overlap rule & operating hours under lock
            $valResult = AppointmentScheduleValidator::checkSlotOverlap(
                $db,
                $businessUnitId,
                $proposedDate,
                $proposedTime,
                $durationMinutes,
                $appointmentId,
                null,
                true
            );
            if (!$valResult['valid']) {
                $db->rollBack();
                return ['ok' => false, 'code' => 422, 'error' => (string)$valResult['error']];
            }

            /** @var DateTimeImmutable $startDt */
            $startDt = $valResult['start_dt'];
            /** @var DateTimeImmutable $endDt */
            $endDt = $valResult['end_dt'];
            $proposedStartAt = $startDt->format('Y-m-d H:i:s');
            $proposedEndAt = $endDt->format('Y-m-d H:i:s');

            $existingNotes = (string)($appt['notes'] ?? '');
            $manilaNow = (new DateTimeImmutable('now', new DateTimeZone('Asia/Manila')))->format('M j, Y g:i A');
            $noteAppend = "[Proposed by Receptionist: {$manilaNow} -> New Date: {$proposedDate}, New Time: " . $startDt->format('H:i') . ". Note: " . ($proposalNote !== '' ? $proposalNote : 'Alternative schedule suggested') . ']';
            $updatedNotes = $existingNotes !== '' ? $existingNotes . "\n" . $noteAppend : $noteAppend;

            $up = $db->prepare(
                "UPDATE appointment
                 SET appointment_status_id = ?,
                     preferred_date = ?,
                     preferred_time = ?,
                     proposed_start_at = ?,
                     proposed_end_at = ?,
                     proposal_expires_at = DATE_ADD(UTC_TIMESTAMP(), INTERVAL " . self::PROPOSAL_TTL_MINUTES . " MINUTE),
                     expiration_reason = NULL,
                     notes = ?,
                     updated_at = NOW()
                 WHERE appointment_id = ? AND business_unit_id = ?"
            );
            $up->execute([
                $awaitingStatusId,
                $startDt->format('Y-m-d'),
                $startDt->format('H:i:s'),
                $proposedStartAt,
                $proposedEndAt,
                $updatedNotes,
                $appointmentId,
                $businessUnitId,
            ]);

            $expStmt = $db->prepare("SELECT proposal_expires_at FROM appointment WHERE appointment_id = ? LIMIT 1");
            $expStmt->execute([$appointmentId]);
            $expiresAtUtc = (string)$expStmt->fetchColumn();

            $eventKey = $businessUnitId === Units::vetClinicId()
                ? 'vetclinic.appointment.propose'
                : 'grooming.appointment.propose';
            Audit::record(
                $db,
                $eventKey,
                "Proposed alternative schedule for appointment #{$appointmentId}: {$proposedDate} at " . $startDt->format('g:i A') . " (20-min hold until {$expiresAtUtc} UTC).",
                $businessUnitId,
                $actorUserId,
                $actorEmployeeId,
                (string)$appt['status_name'],
                'Awaiting Customer Response',
                'appointment',
                $appointmentId
            );

            $db->commit();
            return [
                'ok' => true,
                'code' => 200,
                'proposed_start_at' => $proposedStartAt,
                'proposed_end_at' => $proposedEndAt,
                'proposal_expires_at' => $expiresAtUtc,
                'deadline_manila' => self::formatDeadlineManila($expiresAtUtc, 'g:i A'),
            ];
        } catch (Throwable $e) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            return ['ok' => false, 'code' => 500, 'error' => 'Failed to save proposed schedule: ' . $e->getMessage()];
        }
    }

    /**
     * Customer accepts an active staff-proposed alternative time within the 20-minute window.
     * Re-verifies expiry and 15-minute overlap rule under row lock before confirming.
     *
     * @return array{ok:bool, code:int, error?:string, preferred_date?:string, preferred_time?:string}
     */
    public static function customerAcceptProposal(
        PDO $db,
        int $appointmentId,
        int $customerUserId,
        int $customerId
    ): array {
        self::reconcileExpiredProposals($db);

        $confirmedId = (int)$db->query(
            "SELECT appointment_status_id FROM appointment_status WHERE status_name = 'Confirmed' LIMIT 1"
        )->fetchColumn();
        $expiredId = (int)$db->query(
            "SELECT appointment_status_id FROM appointment_status WHERE status_name = 'Expired' LIMIT 1"
        )->fetchColumn();

        $db->beginTransaction();
        try {
            $stmt = $db->prepare(
                "SELECT a.*, st.status_name,
                        (a.proposal_expires_at IS NOT NULL AND a.proposal_expires_at < UTC_TIMESTAMP()) AS is_proposal_expired
                 FROM appointment a
                 JOIN appointment_status st ON st.appointment_status_id = a.appointment_status_id
                 WHERE a.appointment_id = ?
                 LIMIT 1
                 FOR UPDATE"
            );
            $stmt->execute([$appointmentId]);
            $appt = $stmt->fetch(PDO::FETCH_ASSOC);

            if (!$appt || (int)$appt['customer_id'] !== $customerId) {
                $db->rollBack();
                return ['ok' => false, 'code' => 404, 'error' => 'Appointment request not found.'];
            }

            $statusName = (string)$appt['status_name'];
            if ($statusName === 'Expired' || ($statusName === 'Awaiting Customer Response' && !empty($appt['is_proposal_expired']))) {
                if ($statusName === 'Awaiting Customer Response' && $expiredId > 0) {
                    $db->prepare(
                        "UPDATE appointment
                         SET appointment_status_id = ?,
                             expiration_reason = COALESCE(expiration_reason, 'No customer response within 20 minutes'),
                             updated_at = NOW()
                         WHERE appointment_id = ?"
                    )->execute([$expiredId, $appointmentId]);
                    $db->commit();
                } else {
                    $db->rollBack();
                }
                return [
                    'ok' => false,
                    'code' => 422,
                    'error' => 'This proposed time has expired (no response within 20 minutes). Please submit a new booking request.',
                ];
            }

            if ($statusName !== 'Awaiting Customer Response') {
                $db->rollBack();
                return ['ok' => false, 'code' => 422, 'error' => 'This appointment does not have an active proposed schedule awaiting confirmation.'];
            }

            $unitId = (int)$appt['business_unit_id'];
            if (!empty($appt['proposed_start_at'])) {
                $targetDate = substr((string)$appt['proposed_start_at'], 0, 10);
                $targetTime = substr((string)$appt['proposed_start_at'], 11, 8);
            } else {
                $targetDate = (string)$appt['preferred_date'];
                $targetTime = (string)($appt['preferred_time'] ?: '09:00:00');
            }

            $defaultDuration = ($unitId === Units::groomingId()) ? 45 : 30;
            $durationMinutes = AppointmentScheduleValidator::calculateAppointmentDuration($db, $appointmentId, $defaultDuration);

            // Final safeguard: re-verify 15-minute overlap rule excluding this booking itself
            $valResult = AppointmentScheduleValidator::checkSlotOverlap(
                $db,
                $unitId,
                $targetDate,
                $targetTime,
                $durationMinutes,
                $appointmentId,
                null,
                true
            );
            if (!$valResult['valid']) {
                $db->rollBack();
                return [
                    'ok' => false,
                    'code' => 422,
                    'error' => 'That proposed time is no longer available—please request a new time or wait for an updated slot.',
                ];
            }

            /** @var DateTimeImmutable $startDt */
            $startDt = $valResult['start_dt'];
            /** @var DateTimeImmutable $endDt */
            $endDt = $valResult['end_dt'];
            $beginDtStr = $startDt->format('Y-m-d H:i:s');
            $endDtStr = $endDt->format('Y-m-d H:i:s');

            $db->prepare(
                "UPDATE appointment
                 SET appointment_status_id = ?,
                     preferred_date = ?,
                     preferred_time = ?,
                     appointment_begin = ?,
                     appointment_end = ?,
                     proposed_start_at = NULL,
                     proposed_end_at = NULL,
                     proposal_expires_at = NULL,
                     expiration_reason = NULL,
                     updated_at = NOW()
                 WHERE appointment_id = ?"
            )->execute([
                $confirmedId,
                $startDt->format('Y-m-d'),
                $startDt->format('H:i:s'),
                $beginDtStr,
                $endDtStr,
                $appointmentId,
            ]);

            if ($unitId === Units::vetClinicId()) {
                $serviceNames = VeterinarianClinicalService::loadAppointmentServiceNamesForQualification($db, $appointmentId);
                $assignedEmpId = VeterinarianClinicalService::findAvailableQualifiedClinician(
                    $db,
                    $unitId,
                    $serviceNames,
                    $startDt->format('Y-m-d'),
                    $startDt->format('H:i:s'),
                    $durationMinutes,
                    $appointmentId
                );
                VeterinarianClinicalService::seedAndAssignVetPerformedServices($db, $appointmentId, $assignedEmpId);
            } else {
                // Seed missing performed_service rows for Grooming
                $seedStmt = $db->prepare(
                    "INSERT INTO performed_service (
                        appointment_pet_id, requested_pet_service_id, service_id, performed_price, performed_status
                     )
                     SELECT rps.appointment_pet_id, rps.requested_pet_service_id, rps.service_id, rps.requested_price, 'scheduled'
                     FROM requested_pet_service rps
                     JOIN appointment_pet ap ON ap.appointment_pet_id = rps.appointment_pet_id
                     WHERE ap.appointment_id = ?
                       AND rps.request_status <> 'declined'
                       AND NOT EXISTS (
                           SELECT 1 FROM performed_service ps
                           WHERE ps.appointment_pet_id = rps.appointment_pet_id
                             AND ps.service_id = rps.service_id
                             AND ps.performed_status <> 'cancelled'
                       )"
                );
                $seedStmt->execute([$appointmentId]);
            }

            Audit::record(
                $db,
                'appointment.proposal.accepted',
                "Customer accepted proposed schedule for appointment #{$appointmentId} ({$startDt->format('Y-m-d')} {$startDt->format('g:i A')}).",
                $unitId,
                $customerUserId,
                null,
                'Awaiting Customer Response',
                'Confirmed',
                'appointment',
                $appointmentId
            );

            $db->commit();
            return [
                'ok' => true,
                'code' => 200,
                'preferred_date' => $startDt->format('Y-m-d'),
                'preferred_time' => $startDt->format('H:i:s'),
            ];
        } catch (Throwable $e) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            return ['ok' => false, 'code' => 500, 'error' => 'Failed to confirm proposed schedule: ' . $e->getMessage()];
        }
    }

    /**
     * Customer proposes another time (strictly capped at 1 counter-proposal).
     * Releases the staff soft-hold, increments counter_proposal_count, and returns status to Pending (Processing).
     *
     * @return array{ok:bool, code:int, error?:string, preferred_date?:string, preferred_time?:string, counter_proposal_count?:int}
     */
    public static function customerCounterPropose(
        PDO $db,
        int $appointmentId,
        int $customerUserId,
        int $customerId,
        string $proposedDate,
        string $proposedTime,
        string $proposalNote = ''
    ): array {
        self::reconcileExpiredProposals($db);

        $proposedDate = trim($proposedDate);
        $proposedTime = trim($proposedTime);
        $proposalNote = trim($proposalNote);

        if ($proposedDate === '' || $proposedTime === '') {
            return ['ok' => false, 'code' => 422, 'error' => 'Both preferred date and time are required.'];
        }
        $normTime = AppointmentScheduleValidator::normalizeTimeString($proposedTime);
        if ($normTime === null) {
            return ['ok' => false, 'code' => 422, 'error' => 'Please enter a valid time.'];
        }

        $pendingId = (int)$db->query(
            "SELECT appointment_status_id FROM appointment_status WHERE status_name = 'Pending' LIMIT 1"
        )->fetchColumn();

        $db->beginTransaction();
        try {
            $stmt = $db->prepare(
                "SELECT a.*, st.status_name
                 FROM appointment a
                 JOIN appointment_status st ON st.appointment_status_id = a.appointment_status_id
                 WHERE a.appointment_id = ?
                 LIMIT 1
                 FOR UPDATE"
            );
            $stmt->execute([$appointmentId]);
            $appt = $stmt->fetch(PDO::FETCH_ASSOC);

            if (!$appt || (int)$appt['customer_id'] !== $customerId) {
                $db->rollBack();
                return ['ok' => false, 'code' => 404, 'error' => 'Appointment request not found.'];
            }

            $statusName = (string)$appt['status_name'];
            if ($statusName === 'Expired') {
                $db->rollBack();
                return ['ok' => false, 'code' => 422, 'error' => 'This proposal has already expired. Please submit a new booking request.'];
            }
            if ($statusName !== 'Awaiting Customer Response') {
                $db->rollBack();
                return ['ok' => false, 'code' => 422, 'error' => 'You can only counter-propose while awaiting your response to a staff proposal.'];
            }

            $currentCount = (int)($appt['counter_proposal_count'] ?? 0);
            if ($currentCount >= self::MAX_CUSTOMER_COUNTER_PROPOSALS) {
                $db->rollBack();
                return [
                    'ok' => false,
                    'code' => 403,
                    'error' => 'You have already used your 1 allowed counter-proposal. Please accept the proposed time or cancel this booking.',
                ];
            }

            $unitId = (int)$appt['business_unit_id'];
            $tzRes = AppointmentScheduleValidator::resolveUnitTimezoneStrict($db, $unitId);
            if (!$tzRes['valid'] || !$tzRes['timezone'] instanceof DateTimeZone) {
                $db->rollBack();
                return ['ok' => false, 'code' => 422, 'error' => (string)$tzRes['error']];
            }
            $todayInTz = (new DateTimeImmutable('now', new DateTimeZone('UTC')))->setTimezone($tzRes['timezone'])->format('Y-m-d');
            if ($proposedDate < $todayInTz) {
                $db->rollBack();
                return ['ok' => false, 'code' => 422, 'error' => 'Choose a date today or later.'];
            }

            // Validate operating hours only (customers are exempt from 15-minute overlap rejection)
            $defaultDuration = ($unitId === Units::groomingId()) ? 45 : 30;
            $durationMinutes = AppointmentScheduleValidator::calculateAppointmentDuration($db, $appointmentId, $defaultDuration);
            $ohCheck = AppointmentScheduleValidator::validateOperatingHours($db, $unitId, $proposedDate, $normTime, $durationMinutes);
            if (!$ohCheck['valid']) {
                $db->rollBack();
                return ['ok' => false, 'code' => 422, 'error' => (string)$ohCheck['error']];
            }

            $existingNotes = (string)($appt['notes'] ?? '');
            $manilaNow = (new DateTimeImmutable('now', new DateTimeZone('Asia/Manila')))->format('M j, Y g:i A');
            $noteAppend = "[Proposed by Customer: {$manilaNow} -> New Date: {$proposedDate}, New Time: " . substr($normTime, 0, 5) . ". Note: " . ($proposalNote !== '' ? $proposalNote : 'Customer suggested a different schedule') . ']';
            $updatedNotes = $existingNotes !== '' ? $existingNotes . "\n" . $noteAppend : $noteAppend;

            $newCount = $currentCount + 1;
            $db->prepare(
                "UPDATE appointment
                 SET appointment_status_id = ?,
                     preferred_date = ?,
                     preferred_time = ?,
                     proposed_start_at = NULL,
                     proposed_end_at = NULL,
                     proposal_expires_at = NULL,
                     counter_proposal_count = ?,
                     expiration_reason = NULL,
                     notes = ?,
                     updated_at = NOW()
                 WHERE appointment_id = ?"
            )->execute([$pendingId, $proposedDate, $normTime, $newCount, $updatedNotes, $appointmentId]);

            Audit::record(
                $db,
                'appointment.proposal.customer_counter',
                "Customer counter-proposed schedule for appointment #{$appointmentId} ({$proposedDate} " . substr($normTime, 0, 5) . ", counter_proposal_count={$newCount}).",
                $unitId,
                $customerUserId,
                null,
                'Awaiting Customer Response',
                'Pending',
                'appointment',
                $appointmentId
            );

            $db->commit();
            return [
                'ok' => true,
                'code' => 200,
                'preferred_date' => $proposedDate,
                'preferred_time' => $normTime,
                'counter_proposal_count' => $newCount,
            ];
        } catch (Throwable $e) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            return ['ok' => false, 'code' => 500, 'error' => 'Failed to submit counter-proposal: ' . $e->getMessage()];
        }
    }

    /**
     * Customer cancels their Pending or Awaiting Customer Response booking, releasing any soft-hold.
     *
     * @return array{ok:bool, code:int, error?:string}
     */
    public static function customerCancelAppointment(
        PDO $db,
        int $appointmentId,
        int $customerUserId,
        int $customerId,
        string $reason = ''
    ): array {
        self::reconcileExpiredProposals($db);

        $cancelledId = (int)$db->query(
            "SELECT appointment_status_id FROM appointment_status WHERE status_name = 'Cancelled' LIMIT 1"
        )->fetchColumn();

        $cleanReason = trim($reason);
        if ($cleanReason === '') {
            $cleanReason = 'Cancelled by customer';
        }
        $cleanReason = mb_substr($cleanReason, 0, 100);

        $db->beginTransaction();
        try {
            $stmt = $db->prepare(
                "SELECT a.*, st.status_name
                 FROM appointment a
                 JOIN appointment_status st ON st.appointment_status_id = a.appointment_status_id
                 WHERE a.appointment_id = ?
                 LIMIT 1
                 FOR UPDATE"
            );
            $stmt->execute([$appointmentId]);
            $appt = $stmt->fetch(PDO::FETCH_ASSOC);

            if (!$appt || (int)$appt['customer_id'] !== $customerId) {
                $db->rollBack();
                return ['ok' => false, 'code' => 404, 'error' => 'Appointment request not found.'];
            }

            $statusName = (string)$appt['status_name'];
            if (!in_array($statusName, ['Pending', 'Awaiting Customer Response'], true)) {
                $db->rollBack();
                return ['ok' => false, 'code' => 422, 'error' => "Appointments in {$statusName} status cannot be cancelled here."];
            }

            $db->prepare(
                "UPDATE appointment
                 SET appointment_status_id = ?,
                     proposed_start_at = NULL,
                     proposed_end_at = NULL,
                     proposal_expires_at = NULL,
                     cancellation_reason = ?,
                     cancelled_by_user_id = ?,
                     updated_at = NOW()
                 WHERE appointment_id = ?"
            )->execute([$cancelledId, $cleanReason, $customerUserId, $appointmentId]);

            Audit::record(
                $db,
                'appointment.customer.cancelled',
                "Customer cancelled appointment #{$appointmentId} ({$cleanReason}).",
                (int)$appt['business_unit_id'],
                $customerUserId,
                null,
                $statusName,
                'Cancelled',
                'appointment',
                $appointmentId
            );

            $db->commit();
            return ['ok' => true, 'code' => 200];
        } catch (Throwable $e) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            return ['ok' => false, 'code' => 500, 'error' => 'Failed to cancel appointment: ' . $e->getMessage()];
        }
    }
}
