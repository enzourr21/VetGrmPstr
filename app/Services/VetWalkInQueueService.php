<?php
declare(strict_types=1);

namespace App\Services;

use App\Models\Audit;
use DateTimeImmutable;
use DateTimeZone;
use PDO;
use Throwable;

/**
 * Veterinary Clinic (Unit 2) Walk-In Queue & Claim Workflow Service.
 *
 * Manages:
 * - Listing and counting unclaimed Unit-2 walk-in arrivals ordered by arrival time ascending.
 * - Concurrency-safe Nurse/Vet walk-in claim (`SELECT ... FOR UPDATE`), separating
 *   UTC arrival time (`walk_in_arrived_at`) from UTC consultation start time (`walk_in_claimed_at` / `started_at`),
 *   transitioning appointment status to `In Progress`, and initializing linked `medical_record` +
 *   `clinical_encounter` via `VetClinicalWorkflowService::startConsultation()`.
 * - Receptionist cancel / mark no-show for still-waiting walk-ins.
 */
final class VetWalkInQueueService
{
    public const UNIT_ID = 2;

    /**
     * Format elapsed wait duration between two UTC timestamps.
     *
     * @return array{minutes:int, label:string}
     */
    public static function computeWaitDuration(string $arrivedAtUtc, ?string $nowUtc = null): array
    {
        $nowStr = $nowUtc ?? VetClinicalSettingsService::utcNow();
        try {
            $utc = new DateTimeZone('UTC');
            $start = new DateTimeImmutable($arrivedAtUtc, $utc);
            $end = new DateTimeImmutable($nowStr, $utc);
            $diffSec = max(0, $end->getTimestamp() - $start->getTimestamp());
            $mins = (int)floor($diffSec / 60);
        } catch (Throwable) {
            $mins = 0;
        }

        if ($mins < 1) {
            return ['minutes' => 0, 'label' => 'Just arrived'];
        }
        if ($mins < 60) {
            return ['minutes' => $mins, 'label' => 'Waiting ' . $mins . ($mins === 1 ? ' min' : ' mins')];
        }
        $hrs = (int)floor($mins / 60);
        $rem = $mins % 60;
        $label = 'Waiting ' . $hrs . ($hrs === 1 ? ' hr' : ' hrs');
        if ($rem > 0) {
            $label .= ' ' . $rem . ($rem === 1 ? ' min' : ' mins');
        }
        return ['minutes' => $mins, 'label' => $label];
    }

    /**
     * Count currently waiting (unclaimed) Unit-2 walk-ins.
     */
    public static function countWaitingQueue(PDO $db): int
    {
        $stmt = $db->prepare(
            "SELECT COUNT(*)
             FROM appointment a
             JOIN appointment_status st ON st.appointment_status_id = a.appointment_status_id
             WHERE a.business_unit_id = ?
               AND a.appointment_type = 'medical'
               AND a.is_walk_in = 1
               AND a.walk_in_claimed_at IS NULL
               AND st.status_name NOT IN ('Cancelled', 'Rejected', 'No-Show', 'Completed')"
        );
        $stmt->execute([self::UNIT_ID]);
        return (int)$stmt->fetchColumn();
    }

    /**
     * List all unclaimed Unit-2 walk-in appointments ordered by arrival time ascending
     * (longest waiting first). All timestamps formatted in clinic timezone at presentation.
     *
     * @return array<int, array<string, mixed>>
     */
    public static function listWaitingQueue(PDO $db, ?string $tzOverride = null, ?string $nowUtcOverride = null): array
    {
        $settings = VetClinicalSettingsService::getSettings($db);
        $tz = $tzOverride ?: (string)$settings['timezone'];
        $nowUtc = $nowUtcOverride ?? VetClinicalSettingsService::utcNow();

        $stmt = $db->prepare(
            "SELECT a.appointment_id, a.business_unit_id, a.customer_id,
                    a.preferred_date, a.walk_in_arrived_at, a.created_at, a.notes,
                    st.status_name,
                    c.first_name, c.last_name, c.phone AS cust_phone
             FROM appointment a
             JOIN appointment_status st ON st.appointment_status_id = a.appointment_status_id
             JOIN customer c ON c.customer_id = a.customer_id
             WHERE a.business_unit_id = ?
               AND a.appointment_type = 'medical'
               AND a.is_walk_in = 1
               AND a.walk_in_claimed_at IS NULL
               AND st.status_name NOT IN ('Cancelled', 'Rejected', 'No-Show', 'Completed')
             ORDER BY COALESCE(a.walk_in_arrived_at, a.created_at) ASC, a.appointment_id ASC"
        );
        $stmt->execute([self::UNIT_ID]);
        $rows = $stmt->fetchAll();

        $petStmt = $db->prepare(
            "SELECT ap.appointment_pet_id, p.pet_id, p.pet_name, p.species, p.breed
             FROM appointment_pet ap
             JOIN pet p ON p.pet_id = ap.pet_id
             WHERE ap.appointment_id = ?
             ORDER BY ap.appointment_pet_id ASC"
        );
        $intakeMrStmt = $db->prepare(
            "SELECT ce.encounter_id, ce.medical_record_id, mr.record_number, ce.visit_status AS record_status, ce.attending_employee_id
             FROM clinical_encounter ce
             JOIN medical_record mr
               ON mr.medical_record_id = ce.medical_record_id
              AND mr.business_unit_id = ce.business_unit_id
             WHERE ce.appointment_id = ? AND ce.business_unit_id = ?
               AND ce.visit_status IN ('IN_PROGRESS', 'AWAITING_TEST_RESULTS')
             ORDER BY ce.encounter_id ASC
             LIMIT 1"
        );

        $queue = [];
        foreach ($rows as $r) {
            $apptId = (int)$r['appointment_id'];
            $notesRaw = (string)($r['notes'] ?? '');
            $notesData = json_decode($notesRaw, true);
            $isGuest = is_array($notesData) && ($notesData['customer_type'] ?? '') === 'guest';

            if ($isGuest) {
                $ownerName = trim((string)($notesData['customer_name'] ?? 'Walk-in Guest'));
                $ownerPhone = trim((string)($notesData['customer_phone'] ?? ''));
                $customerIdDisplay = null;
            } else {
                $ownerName = trim((string)($r['first_name'] ?? '') . ' ' . (string)($r['last_name'] ?? ''));
                if ($ownerName === '') {
                    $ownerName = 'Registered Customer';
                }
                $ownerPhone = trim((string)($r['cust_phone'] ?? ''));
                $customerIdDisplay = (int)$r['customer_id'];
            }

            $chiefComplaint = '';
            $receptionistNotes = '';
            $petComplaintsById = [];
            if (is_array($notesData)) {
                $chiefComplaint = trim((string)($notesData['chief_complaint'] ?? ($notesData['reason_for_visit'] ?? '')));
                $receptionistNotes = trim((string)($notesData['receptionist_notes'] ?? ''));
                if (!empty($notesData['pet_complaints']) && is_array($notesData['pet_complaints'])) {
                    foreach ($notesData['pet_complaints'] as $pc) {
                        $pid = (int)($pc['pet_id'] ?? 0);
                        if ($pid > 0) {
                            $petComplaintsById[$pid] = trim((string)($pc['chief_complaint'] ?? ''));
                        }
                    }
                }
            } elseif ($notesRaw !== '') {
                $chiefComplaint = trim($notesRaw);
            }

            $petStmt->execute([$apptId]);
            $dbPets = $petStmt->fetchAll();

            $pets = [];
            $petSummaries = [];
            if ($isGuest && is_array($notesData) && !empty($notesData['guest_pets']) && is_array($notesData['guest_pets'])) {
                foreach ($notesData['guest_pets'] as $gp) {
                    $pId = (int)($gp['pet_id'] ?? 0);
                    $pName = trim((string)($gp['name'] ?? 'Pet'));
                    $pSpecies = trim((string)($gp['species'] ?? 'Dog'));
                    $pBreed = trim((string)($gp['breed'] ?? ''));
                    $meta = $pBreed !== '' ? ($pSpecies . ' · ' . $pBreed) : $pSpecies;
                    $pets[] = [
                        'pet_id' => $pId,
                        'name' => $pName,
                        'species' => $pSpecies,
                        'breed' => $pBreed,
                        'display' => $pName . ' (' . $meta . ')',
                        'chief_complaint' => trim((string)($gp['chief_complaint'] ?? ($petComplaintsById[$pId] ?? ''))),
                    ];
                    $petSummaries[] = $pName . ' (' . $meta . ')';
                }
            } else {
                foreach ($dbPets as $pt) {
                    $pId = (int)$pt['pet_id'];
                    $pName = trim((string)$pt['pet_name']);
                    $pSpecies = trim((string)($pt['species'] ?? 'Pet'));
                    $pBreed = trim((string)($pt['breed'] ?? ''));
                    $meta = $pBreed !== '' ? ($pSpecies . ' · ' . $pBreed) : $pSpecies;
                    $pets[] = [
                        'pet_id' => $pId,
                        'name' => $pName,
                        'species' => $pSpecies,
                        'breed' => $pBreed,
                        'display' => $pName . ' (' . $meta . ')',
                        'chief_complaint' => $petComplaintsById[$pId] ?? '',
                    ];
                    $petSummaries[] = $pName . ' (' . $meta . ')';
                }
            }

            $arrivedAtUtc = (string)($r['walk_in_arrived_at'] ?: $r['created_at']);
            $wait = self::computeWaitDuration($arrivedAtUtc, $nowUtc);

            $intakeMrStmt->execute([$apptId, self::UNIT_ID]);
            $intakeMr = $intakeMrStmt->fetch() ?: null;
            $intakeStarted = ((string)$r['status_name'] === 'In Progress') || ($intakeMr !== null && empty($intakeMr['attending_employee_id']));
            $intakeRecordId = $intakeMr ? (int)$intakeMr['medical_record_id'] : null;
            $intakeVisitId = $intakeMr ? (int)$intakeMr['encounter_id'] : null;

            $queue[] = [
                'appointment_id' => $apptId,
                'status_name' => (string)$r['status_name'],
                'intake_started' => $intakeStarted,
                'medical_record_id' => $intakeRecordId,
                'visit_id' => $intakeVisitId,
                'record_number' => $intakeMr ? (string)$intakeMr['record_number'] : null,
                'queue_status_label' => $intakeStarted ? 'Intake Started · Needs Clinician' : 'Waiting for Clinician',
                'is_guest' => $isGuest,
                'owner_name' => $ownerName,
                'owner_phone' => $ownerPhone,
                'customer_id_display' => $customerIdDisplay,
                'pets' => $pets,
                'pets_summary' => $petSummaries !== [] ? implode(', ', $petSummaries) : 'Patient',
                'chief_complaint' => $chiefComplaint,
                'receptionist_notes' => $receptionistNotes,
                'walk_in_arrived_at_utc' => $arrivedAtUtc,
                'arrived_at_formatted' => VetClinicalSettingsService::formatForClinic($arrivedAtUtc, $tz, 'M j, Y · g:i A'),
                'arrived_time_short' => VetClinicalSettingsService::formatForClinic($arrivedAtUtc, $tz, 'g:i A'),
                'timezone' => $tz,
                'wait_minutes' => $wait['minutes'],
                'wait_label' => $wait['label'],
            ];
        }

        return $queue;
    }

    /**
     * Vet Assistant action: Start Intake on a waiting Unit-2 walk-in.
     *
     * Transitions the walk-in appointment to `In Progress` and initializes an active
     * `medical_record` + `clinical_encounter` with `attending_employee_id = NULL` and
     * `walk_in_claimed_at = NULL`, so the walk-in remains visible on the Walk-in Queue
     * with an `Intake Started · Needs Clinician` badge until a Veterinarian or Vet Nurse
     * claims clinical ownership.
     *
     * @return array{
     *   ok:bool,
     *   code:int,
     *   error?:string,
     *   appointment_id?:int,
     *   medical_record_id?:int,
     *   medical_record_ids?:int[],
     *   already_started?:bool
     * }
     */
    public static function startWalkInIntake(
        PDO $db,
        int $appointmentId,
        int $actorUserId,
        ?int $actorEmployeeId,
        ?string $startedAtUtcOverride = null
    ): array {
        $auth = VetClinicalAuthService::assertWalkInIntakeStarter($db, $actorUserId, $actorEmployeeId);
        if (!$auth['ok']) {
            return ['ok' => false, 'code' => 403, 'error' => (string)$auth['error']];
        }

        $verifiedEmpId = $auth['employee_id'];
        $startedAtUtc = $startedAtUtcOverride !== null && trim($startedAtUtcOverride) !== ''
            ? VetClinicalWorkflowService::normalizeUtcTimestamp($startedAtUtcOverride)
            : VetClinicalSettingsService::utcNow();
        if ($startedAtUtc === null) {
            return ['ok' => false, 'code' => 422, 'error' => 'Invalid intake start timestamp.'];
        }

        $settings = VetClinicalSettingsService::getSettings($db);
        $tzName = (string)$settings['timezone'];
        $tzObj = new DateTimeZone($tzName);
        $utcObj = new DateTimeZone('UTC');

        $startedUtcDt = new DateTimeImmutable($startedAtUtc, $utcObj);
        $startedLocalDt = $startedUtcDt->setTimezone($tzObj);

        $inProgressStatusId = (int)$db->query(
            "SELECT appointment_status_id FROM appointment_status WHERE status_name = 'In Progress' LIMIT 1"
        )->fetchColumn();
        if ($inProgressStatusId <= 0) {
            return ['ok' => false, 'code' => 500, 'error' => 'Appointment status "In Progress" is not configured.'];
        }

        $petsToStart = [];
        $petComplaintsById = [];
        $fallbackComplaint = '';

        $db->beginTransaction();
        try {
            $lockStmt = $db->prepare(
                "SELECT a.appointment_id, a.business_unit_id, a.appointment_type,
                        a.is_walk_in, a.walk_in_arrived_at, a.walk_in_claimed_at,
                        a.notes, a.created_at, st.status_name
                 FROM appointment a
                 JOIN appointment_status st ON st.appointment_status_id = a.appointment_status_id
                 WHERE a.appointment_id = ?
                 FOR UPDATE"
            );
            $lockStmt->execute([$appointmentId]);
            $appt = $lockStmt->fetch();

            if (!$appt || (int)$appt['business_unit_id'] !== self::UNIT_ID || (string)$appt['appointment_type'] !== 'medical') {
                $db->rollBack();
                return ['ok' => false, 'code' => 404, 'error' => 'Walk-in appointment was not found in the Veterinary Clinic.'];
            }
            if ((int)$appt['is_walk_in'] !== 1) {
                $db->rollBack();
                return ['ok' => false, 'code' => 422, 'error' => 'Start Intake is only available for walk-in appointments.'];
            }

            $statusName = (string)$appt['status_name'];
            if (!empty($appt['walk_in_claimed_at']) || in_array($statusName, ['Completed', 'Cancelled', 'Rejected', 'No-Show'], true)) {
                $db->rollBack();
                return [
                    'ok' => false,
                    'code' => 409,
                    'error' => 'This walk-in patient has already been claimed by a clinician or is closed.',
                ];
            }

            // Check for existing Visit rows on this walk-in appointment
            $mrLockStmt = $db->prepare(
                "SELECT encounter_id, medical_record_id, attending_employee_id, visit_status AS record_status
                 FROM clinical_encounter
                 WHERE appointment_id = ? AND business_unit_id = ?
                 ORDER BY encounter_id ASC
                 FOR UPDATE"
            );
            $mrLockStmt->execute([$appointmentId, self::UNIT_ID]);
            $existingMrs = $mrLockStmt->fetchAll();

            if ($existingMrs !== []) {
                $existingOpenUnassigned = [];
                $existingOpenVisitIds = [];
                foreach ($existingMrs as $emr) {
                    if (!empty($emr['attending_employee_id'])) {
                        $db->rollBack();
                        return [
                            'ok' => false,
                            'code' => 409,
                            'error' => 'This walk-in patient already has an assigned attending clinician.',
                        ];
                    }
                    if ((string)$emr['record_status'] === 'IN_PROGRESS') {
                        $existingOpenUnassigned[] = (int)$emr['medical_record_id'];
                        $existingOpenVisitIds[] = (int)$emr['encounter_id'];
                    }
                }
                if ($existingOpenUnassigned !== []) {
                    if ($verifiedEmpId !== null && $verifiedEmpId > 0) {
                        foreach ($existingOpenUnassigned as $idx => $eMrId) {
                            $eVisitId = $existingOpenVisitIds[$idx] ?? 0;
                            if ($eVisitId > 0) {
                                VetClinicalWorkflowService::recordEncounterParticipant($db, $eMrId, $eVisitId, $verifiedEmpId, $actorUserId);
                            }
                        }
                    }
                    $db->commit();
                    return [
                        'ok' => true,
                        'code' => 200,
                        'appointment_id' => $appointmentId,
                        'medical_record_id' => $existingOpenUnassigned[0],
                        'visit_id' => $existingOpenVisitIds[0],
                        'medical_record_ids' => $existingOpenUnassigned,
                        'already_started' => true,
                    ];
                }
            }

            $arrivedAtUtc = (string)($appt['walk_in_arrived_at'] ?: $appt['created_at']);
            $arrivedDt = new DateTimeImmutable($arrivedAtUtc, $utcObj);
            if ($startedUtcDt < $arrivedDt) {
                $startedUtcDt = $arrivedDt;
                $startedAtUtc = $startedUtcDt->format('Y-m-d H:i:s');
                $startedLocalDt = $startedUtcDt->setTimezone($tzObj);
            }

            $apStmt = $db->prepare(
                "SELECT ap.appointment_pet_id, ap.pet_id
                 FROM appointment_pet ap
                 WHERE ap.appointment_id = ?
                 ORDER BY ap.appointment_pet_id ASC"
            );
            $apStmt->execute([$appointmentId]);
            $petsToStart = $apStmt->fetchAll();
            if ($petsToStart === []) {
                $db->rollBack();
                return ['ok' => false, 'code' => 422, 'error' => 'Walk-in appointment has no patient linked.'];
            }

            // Single-Open-Visit safety net: block starting intake if any patient already has an open Visit
            foreach ($petsToStart as $ptCheck) {
                $openVisit = VetClinicalWorkflowService::getActiveOpenVisitForPatient($db, (int)$ptCheck['pet_id'], true);
                if ($openVisit !== null) {
                    $db->rollBack();
                    $statusLabel = (string)$openVisit['visit_status'] === 'AWAITING_TEST_RESULTS' ? 'Awaiting Lab Results' : 'In Progress';
                    return [
                        'ok' => false,
                        'code' => 409,
                        'error' => "Cannot start intake: {$openVisit['pet_name']} already has an open visit ({$openVisit['record_number']} · Visit {$openVisit['visit_number']} — {$statusLabel}). Close or finalize that visit first.",
                        'open_visit' => $openVisit,
                    ];
                }
            }

            $notesData = json_decode((string)($appt['notes'] ?? ''), true);
            if (is_array($notesData)) {
                $fallbackComplaint = trim((string)($notesData['chief_complaint'] ?? ($notesData['reason_for_visit'] ?? '')));
                if (!empty($notesData['pet_complaints']) && is_array($notesData['pet_complaints'])) {
                    foreach ($notesData['pet_complaints'] as $pc) {
                        $pid = (int)($pc['pet_id'] ?? 0);
                        if ($pid > 0) {
                            $petComplaintsById[$pid] = trim((string)($pc['chief_complaint'] ?? ''));
                        }
                    }
                }
            }

            $petCount = count($petsToStart);
            $durationMins = max(30, $petCount * 30);
            $localDate = $startedLocalDt->format('Y-m-d');
            $localTime = $startedLocalDt->format('H:i:s');
            $beginLocal = $startedLocalDt->format('Y-m-d H:i:s');
            $endLocal = $startedLocalDt->modify("+{$durationMins} minutes")->format('Y-m-d H:i:s');

            // Transition to In Progress while leaving walk_in_claimed_at and walk_in_claimed_by_employee_id NULL
            $db->prepare(
                "UPDATE appointment
                 SET appointment_status_id = ?,
                     preferred_date = ?,
                     preferred_time = ?,
                     appointment_begin = COALESCE(appointment_begin, ?),
                     appointment_end = COALESCE(appointment_end, ?),
                     started_at = COALESCE(started_at, ?),
                     updated_at = NOW()
                 WHERE appointment_id = ? AND walk_in_claimed_at IS NULL"
            )->execute([
                $inProgressStatusId,
                $localDate,
                $localTime,
                $beginLocal,
                $endLocal,
                $startedAtUtc,
                $appointmentId,
            ]);

            Audit::record(
                $db,
                'vetclinic.walkin.intake_started',
                "Started walk-in intake for appointment #{$appointmentId} (attending clinician remains unassigned).",
                self::UNIT_ID,
                $actorUserId,
                $verifiedEmpId,
                $statusName,
                'In Progress',
                'appointment',
                $appointmentId
            );

            $db->commit();
        } catch (Throwable $e) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            return ['ok' => false, 'code' => 500, 'error' => 'Failed to start walk-in intake: ' . $e->getMessage()];
        }

        $createdRecordIds = [];
        $createdVisitIds = [];
        $consultationDate = VetClinicalSettingsService::clinicDateFromUtc($startedAtUtc, $tzName);

        foreach ($petsToStart as $ptRow) {
            $pid = (int)$ptRow['pet_id'];
            $startRes = VetClinicalWorkflowService::startConsultation(
                $db,
                [
                    'pet_id' => $pid,
                    'appointment_id' => $appointmentId,
                    'encounter_started_at' => $startedAtUtc,
                    'consultation_date' => $consultationDate,
                    'attending_employee_id' => null,
                    'allow_assistant_walkin_intake' => true,
                ],
                $actorUserId,
                $actorEmployeeId
            );
            if ($startRes['ok'] && !empty($startRes['medical_record_id'])) {
                $recId = (int)$startRes['medical_record_id'];
                $visitId = !empty($startRes['encounter_id']) ? (int)$startRes['encounter_id'] : null;
                $createdRecordIds[] = $recId;
                if ($visitId !== null) {
                    $createdVisitIds[] = $visitId;
                }

                $complaint = $petComplaintsById[$pid] ?? $fallbackComplaint;
                if ($complaint !== '' && $visitId !== null) {
                    $db->prepare("UPDATE clinical_encounter SET chief_complaint = ? WHERE encounter_id = ? AND chief_complaint IS NULL")
                        ->execute([$complaint, $visitId]);
                }
            } elseif (!empty($startRes['code']) && (int)$startRes['code'] === 409) {
                $errMsg = is_array($startRes['errors'] ?? null) ? (string)reset($startRes['errors']) : VetClinicalWorkflowService::OPEN_VISIT_BOOKING_CONFLICT_MSG;
                return [
                    'ok' => false,
                    'code' => 409,
                    'error' => $errMsg,
                    'open_visit' => $startRes['open_visit'] ?? null,
                ];
            }
        }

        if ($createdRecordIds === []) {
            return ['ok' => false, 'code' => 500, 'error' => 'Walk-in intake was started, but visit initialization failed.'];
        }

        return [
            'ok' => true,
            'code' => 200,
            'appointment_id' => $appointmentId,
            'medical_record_id' => $createdRecordIds[0],
            'visit_id' => $createdVisitIds[0] ?? null,
            'medical_record_ids' => $createdRecordIds,
            'already_started' => false,
        ];
    }

    /**
     * Claim Attending Clinician ownership for an unassigned Unit-2 walk-in appointment
     * (either untouched WAITING or already IN_PROGRESS via Assistant Start Intake).
     *
     * Restricted strictly to active Unit-2 Veterinarians (`VETERINARIAN_WORKSPACE` / `VETERINARIAN`),
     * Veterinary Nurses (`VETERINARY_NURSE_WORKSPACE` / `NURSE`), or Super Administrator.
     * Uses `SELECT ... FOR UPDATE` + atomic `WHERE attending_employee_id IS NULL` update inside
     * a DB transaction to prevent concurrent double-claims.
     *
     * @return array{
     *   ok:bool,
     *   code:int,
     *   error?:string,
     *   appointment_id?:int,
     *   walk_in_arrived_at?:string,
     *   claimed_at_utc?:string,
     *   medical_record_id?:int,
     *   medical_record_ids?:int[],
     *   encounter_ids?:int[]
     * }
     */
    public static function claimWalkIn(
        PDO $db,
        int $appointmentId,
        int $actorUserId,
        ?int $actorEmployeeId,
        ?string $claimedAtUtcOverride = null
    ): array {
        $auth = VetClinicalAuthService::assertAttendingClinician(
            $db,
            $actorUserId,
            $actorEmployeeId,
            'claim attending clinician ownership for a walk-in patient'
        );
        if (!$auth['ok']) {
            return ['ok' => false, 'code' => 403, 'error' => (string)$auth['error']];
        }

        $verifiedEmpId = $auth['employee_id'];
        // Both Veterinarians and Vet Nurses hold attending_employee_id upon claiming.
        $attendingEmpId = ($verifiedEmpId !== null && $verifiedEmpId > 0 && VetClinicalAuthService::isAttendingEligibleEmployee($db, $verifiedEmpId))
            ? $verifiedEmpId
            : null;
        if ($attendingEmpId === null && empty($auth['is_super_admin'])) {
            return ['ok' => false, 'code' => 403, 'error' => 'Only active Veterinary Clinic Veterinarians and Veterinary Nurses can hold attending clinician ownership.'];
        }

        $claimedAtUtc = $claimedAtUtcOverride !== null && trim($claimedAtUtcOverride) !== ''
            ? VetClinicalWorkflowService::normalizeUtcTimestamp($claimedAtUtcOverride)
            : VetClinicalSettingsService::utcNow();
        if ($claimedAtUtc === null) {
            return ['ok' => false, 'code' => 422, 'error' => 'Invalid consultation start timestamp.'];
        }

        $settings = VetClinicalSettingsService::getSettings($db);
        $tzName = (string)$settings['timezone'];
        $tzObj = new DateTimeZone($tzName);
        $utcObj = new DateTimeZone('UTC');

        $claimedUtcDt = new DateTimeImmutable($claimedAtUtc, $utcObj);
        $claimedLocalDt = $claimedUtcDt->setTimezone($tzObj);

        $inProgressStatusId = (int)$db->query(
            "SELECT appointment_status_id FROM appointment_status WHERE status_name = 'In Progress' LIMIT 1"
        )->fetchColumn();
        if ($inProgressStatusId <= 0) {
            return ['ok' => false, 'code' => 500, 'error' => 'Appointment status "In Progress" is not configured.'];
        }

        $petsToStart = [];
        $petComplaintsById = [];
        $fallbackComplaint = '';
        $arrivedAtUtc = '';
        $existingClaimedRecordIds = [];
        $existingClaimedEncounterIds = [];

        $db->beginTransaction();
        try {
            $lockStmt = $db->prepare(
                "SELECT a.appointment_id, a.business_unit_id, a.appointment_type,
                        a.is_walk_in, a.walk_in_arrived_at, a.walk_in_claimed_at,
                        a.notes, a.created_at, st.status_name
                 FROM appointment a
                 JOIN appointment_status st ON st.appointment_status_id = a.appointment_status_id
                 WHERE a.appointment_id = ?
                 FOR UPDATE"
            );
            $lockStmt->execute([$appointmentId]);
            $appt = $lockStmt->fetch();

            if (!$appt || (int)$appt['business_unit_id'] !== self::UNIT_ID || (string)$appt['appointment_type'] !== 'medical') {
                $db->rollBack();
                return ['ok' => false, 'code' => 404, 'error' => 'Walk-in appointment was not found in the Veterinary Clinic.'];
            }

            if ((int)$appt['is_walk_in'] !== 1) {
                $db->rollBack();
                return ['ok' => false, 'code' => 422, 'error' => 'Only walk-in appointments can be claimed from the Walk-in Queue.'];
            }

            $statusName = (string)$appt['status_name'];
            if (!empty($appt['walk_in_claimed_at']) || in_array($statusName, ['Completed', 'Cancelled', 'Rejected', 'No-Show'], true)) {
                $db->rollBack();
                return [
                    'ok' => false,
                    'code' => 409,
                    'error' => 'This walk-in patient has already been claimed or is no longer waiting in the queue.',
                ];
            }

            // Lock any existing Visit rows (e.g., created by Vet Assistant Start Intake)
            $mrLockStmt = $db->prepare(
                "SELECT encounter_id, medical_record_id, attending_employee_id, visit_status AS record_status
                 FROM clinical_encounter
                 WHERE appointment_id = ? AND business_unit_id = ?
                 ORDER BY encounter_id ASC
                 FOR UPDATE"
            );
            $mrLockStmt->execute([$appointmentId, self::UNIT_ID]);
            $existingMrs = $mrLockStmt->fetchAll();

            foreach ($existingMrs as $emr) {
                if (!empty($emr['attending_employee_id'])) {
                    $db->rollBack();
                    return [
                        'ok' => false,
                        'code' => 409,
                        'error' => 'This walk-in patient has already been claimed by another clinician.',
                    ];
                }
            }

            $arrivedAtUtc = (string)($appt['walk_in_arrived_at'] ?: $appt['created_at']);

            // Ensure claimed_at is never earlier than arrival_at (chronological integrity)
            $arrivedDt = new DateTimeImmutable($arrivedAtUtc, $utcObj);
            if ($claimedUtcDt < $arrivedDt) {
                $claimedUtcDt = $arrivedDt;
                $claimedAtUtc = $claimedUtcDt->format('Y-m-d H:i:s');
                $claimedLocalDt = $claimedUtcDt->setTimezone($tzObj);
            }

            $apStmt = $db->prepare(
                "SELECT ap.appointment_pet_id, ap.pet_id
                 FROM appointment_pet ap
                 WHERE ap.appointment_id = ?
                 ORDER BY ap.appointment_pet_id ASC"
            );
            $apStmt->execute([$appointmentId]);
            $petsToStart = $apStmt->fetchAll();

            if ($petsToStart === []) {
                $db->rollBack();
                return ['ok' => false, 'code' => 422, 'error' => 'Walk-in appointment has no patient linked.'];
            }

            // Single-Open-Visit safety net: if no Visit exists yet for THIS walk-in, ensure no OTHER Visit is open
            if ($existingMrs === []) {
                foreach ($petsToStart as $ptCheck) {
                    $openVisit = VetClinicalWorkflowService::getActiveOpenVisitForPatient($db, (int)$ptCheck['pet_id'], true);
                    if ($openVisit !== null) {
                        $db->rollBack();
                        $statusLabel = (string)$openVisit['visit_status'] === 'AWAITING_TEST_RESULTS' ? 'Awaiting Lab Results' : 'In Progress';
                        return [
                            'ok' => false,
                            'code' => 409,
                            'error' => "Cannot claim walk-in: {$openVisit['pet_name']} already has an open visit ({$openVisit['record_number']} · Visit {$openVisit['visit_number']} — {$statusLabel}). Open that visit to finalize or Close as Incomplete before starting a new visit.",
                            'open_visit' => $openVisit,
                        ];
                    }
                }
            }

            $notesData = json_decode((string)($appt['notes'] ?? ''), true);
            if (is_array($notesData)) {
                $fallbackComplaint = trim((string)($notesData['chief_complaint'] ?? ($notesData['reason_for_visit'] ?? '')));
                if (!empty($notesData['pet_complaints']) && is_array($notesData['pet_complaints'])) {
                    foreach ($notesData['pet_complaints'] as $pc) {
                        $pid = (int)($pc['pet_id'] ?? 0);
                        if ($pid > 0) {
                            $petComplaintsById[$pid] = trim((string)($pc['chief_complaint'] ?? ''));
                        }
                    }
                }
            }

            $petCount = count($petsToStart);
            $durationMins = max(30, $petCount * 30);
            $localDate = $claimedLocalDt->format('Y-m-d');
            $localTime = $claimedLocalDt->format('H:i:s');
            $beginLocal = $claimedLocalDt->format('Y-m-d H:i:s');
            $endLocal = $claimedLocalDt->modify("+{$durationMins} minutes")->format('Y-m-d H:i:s');

            $upd = $db->prepare(
                "UPDATE appointment
                 SET appointment_status_id = ?,
                     preferred_date = ?,
                     preferred_time = ?,
                     appointment_begin = COALESCE(appointment_begin, ?),
                     appointment_end = COALESCE(appointment_end, ?),
                     started_at = COALESCE(started_at, ?),
                     walk_in_claimed_at = ?,
                     walk_in_claimed_by_employee_id = ?,
                     updated_at = NOW()
                 WHERE appointment_id = ? AND walk_in_claimed_at IS NULL"
            );
            $upd->execute([
                $inProgressStatusId,
                $localDate,
                $localTime,
                $beginLocal,
                $endLocal,
                $claimedAtUtc,
                $claimedAtUtc,
                $verifiedEmpId,
                $appointmentId,
            ]);
            if ($upd->rowCount() !== 1) {
                $db->rollBack();
                return [
                    'ok' => false,
                    'code' => 409,
                    'error' => 'This walk-in patient was just claimed by another clinician.',
                ];
            }

            // If Vet Assistant already started intake, atomically assign attending_employee_id on the Visit
            // while preserving all existing Section 01/04 entries intact.
            if ($existingMrs !== []) {
                $mrClaimUpd = $db->prepare(
                    "UPDATE clinical_encounter
                     SET attending_employee_id = ?,
                         updated_by_user_id = ?,
                         updated_at = NOW()
                     WHERE appointment_id = ?
                       AND business_unit_id = ?
                       AND attending_employee_id IS NULL"
                );
                $mrClaimUpd->execute([
                    $attendingEmpId,
                    $actorUserId,
                    $appointmentId,
                    self::UNIT_ID,
                ]);
                if ($attendingEmpId !== null && $mrClaimUpd->rowCount() < 1) {
                    $db->rollBack();
                    return [
                        'ok' => false,
                        'code' => 409,
                        'error' => 'This walk-in patient has already been claimed by another clinician.',
                    ];
                }
                foreach ($existingMrs as $emr) {
                    $existingClaimedRecordIds[] = (int)$emr['medical_record_id'];
                    $existingClaimedEncounterIds[] = (int)$emr['encounter_id'];
                }
            }

            // Ensure performed_service rows exist and reflect the claiming clinician for active schedule visibility
            $existingPsStmt = $db->prepare(
                "SELECT COUNT(*)
                 FROM performed_service ps
                 JOIN appointment_pet ap ON ap.appointment_pet_id = ps.appointment_pet_id
                 WHERE ap.appointment_id = ? AND ps.performed_status <> 'cancelled'"
            );
            $existingPsStmt->execute([$appointmentId]);
            if ((int)$existingPsStmt->fetchColumn() > 0) {
                if ($verifiedEmpId !== null && $verifiedEmpId > 0) {
                    $db->prepare(
                        "UPDATE performed_service ps
                         JOIN appointment_pet ap ON ap.appointment_pet_id = ps.appointment_pet_id
                         SET ps.performer_employee_id = ?, ps.updated_at = NOW()
                         WHERE ap.appointment_id = ? AND ps.performed_status = 'pending'"
                    )->execute([$verifiedEmpId, $appointmentId]);
                }
            } else {
                $defaultConsultStmt = $db->query(
                    "SELECT service_id, base_price
                     FROM service
                     WHERE service_category = 'medical' AND service_status = 'active'
                     ORDER BY (
                         LOWER(service_name) LIKE '%consult%'
                         OR LOWER(service_name) LIKE '%check%'
                         OR LOWER(service_name) LIKE '%exam%'
                     ) DESC, service_id ASC
                     LIMIT 1"
                );
                $defaultSvc = $defaultConsultStmt->fetch() ?: null;
                if ($defaultSvc) {
                    $insPs = $db->prepare(
                        "INSERT INTO performed_service (
                            requested_pet_service_id, appointment_pet_id, service_id,
                            performed_price, quantity, performed_status, performer_employee_id, notes
                         ) VALUES (NULL, ?, ?, ?, 1, 'pending', ?, ?)"
                    );
                    foreach ($petsToStart as $ptRow) {
                        $pid = (int)$ptRow['pet_id'];
                        $cText = $petComplaintsById[$pid] ?? $fallbackComplaint;
                        $insPs->execute([
                            (int)$ptRow['appointment_pet_id'],
                            (int)$defaultSvc['service_id'],
                            (float)$defaultSvc['base_price'],
                            $verifiedEmpId,
                            $cText !== '' ? ('Chief complaint: ' . $cText) : null,
                        ]);
                    }
                }
            }

            Audit::record(
                $db,
                'vetclinic.walkin.claimed',
                "Claimed walk-in appointment #{$appointmentId} and transitioned to In Progress.",
                self::UNIT_ID,
                $actorUserId,
                $verifiedEmpId,
                $statusName,
                'In Progress',
                'appointment',
                $appointmentId
            );

            $db->commit();
        } catch (Throwable $e) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            return ['ok' => false, 'code' => 500, 'error' => 'Failed to claim walk-in: ' . $e->getMessage()];
        }

        // If Visit(s) already existed from Assistant Start Intake, return them intact!
        if ($existingClaimedRecordIds !== []) {
            return [
                'ok' => true,
                'code' => 200,
                'appointment_id' => $appointmentId,
                'walk_in_arrived_at' => $arrivedAtUtc,
                'claimed_at_utc' => $claimedAtUtc,
                'medical_record_id' => $existingClaimedRecordIds[0],
                'visit_id' => $existingClaimedEncounterIds[0] ?? null,
                'medical_record_ids' => $existingClaimedRecordIds,
                'encounter_ids' => $existingClaimedEncounterIds,
            ];
        }

        // Delegate medical_record & initial clinical_encounter creation to VetClinicalWorkflowService
        $createdRecordIds = [];
        $createdEncounterIds = [];
        $consultationDate = VetClinicalSettingsService::clinicDateFromUtc($claimedAtUtc, $tzName);

        foreach ($petsToStart as $ptRow) {
            $pid = (int)$ptRow['pet_id'];
            $startRes = VetClinicalWorkflowService::startConsultation(
                $db,
                [
                    'pet_id' => $pid,
                    'appointment_id' => $appointmentId,
                    'encounter_started_at' => $claimedAtUtc,
                    'consultation_date' => $consultationDate,
                    'attending_employee_id' => $attendingEmpId,
                ],
                $actorUserId,
                $actorEmployeeId
            );
            if ($startRes['ok'] && !empty($startRes['medical_record_id'])) {
                $recId = (int)$startRes['medical_record_id'];
                $encId = !empty($startRes['encounter_id']) ? (int)$startRes['encounter_id'] : null;
                $createdRecordIds[] = $recId;
                if ($encId !== null) {
                    $createdEncounterIds[] = $encId;
                }

                // Record chief complaint on the Visit while keeping Section 01 presenting_complaint blank by default
                $complaint = $petComplaintsById[$pid] ?? $fallbackComplaint;
                if ($complaint !== '' && $encId !== null) {
                    $db->prepare("UPDATE clinical_encounter SET chief_complaint = ? WHERE encounter_id = ? AND chief_complaint IS NULL")
                        ->execute([$complaint, $encId]);
                }
            }
        }

        if ($createdRecordIds === []) {
            return ['ok' => false, 'code' => 500, 'error' => 'Walk-in was claimed, but consultation initialization failed.'];
        }

        return [
            'ok' => true,
            'code' => 200,
            'appointment_id' => $appointmentId,
            'walk_in_arrived_at' => $arrivedAtUtc,
            'claimed_at_utc' => $claimedAtUtc,
            'medical_record_id' => $createdRecordIds[0],
            'visit_id' => $createdEncounterIds[0] ?? null,
            'medical_record_ids' => $createdRecordIds,
            'encounter_ids' => $createdEncounterIds,
        ];
    }

    /**
     * Receptionist-scoped action to cancel a still-waiting walk-in.
     * Walk-in appointments can NEVER be marked as No-Show (422).
     *
     * @return array{ok:bool, code:int, error?:string}
     */
    public static function cancelWaitingWalkIn(
        PDO $db,
        int $appointmentId,
        int $actorUserId,
        ?int $actorEmployeeId,
        string $targetStatus = 'Cancelled',
        string $reason = ''
    ): array {
        $auth = VetClinicalAuthService::assertUnit2Role(
            $db,
            $actorUserId,
            $actorEmployeeId,
            VetClinicalAuthService::ROLES_RECEPTIONIST,
            'cancel a waiting walk-in'
        );
        if (!$auth['ok']) {
            return ['ok' => false, 'code' => 403, 'error' => (string)$auth['error']];
        }

        if (strcasecmp(trim($targetStatus), 'No-Show') === 0) {
            return [
                'ok' => false,
                'code' => 422,
                'error' => 'Walk-in appointments cannot be marked as No-Show.',
            ];
        }

        $targetStatus = 'Cancelled';
        $statusStmt = $db->prepare("SELECT appointment_status_id FROM appointment_status WHERE status_name = ? LIMIT 1");
        $statusStmt->execute([$targetStatus]);
        $targetStatusId = (int)$statusStmt->fetchColumn();
        if ($targetStatusId <= 0) {
            return ['ok' => false, 'code' => 500, 'error' => "Appointment status '{$targetStatus}' is not configured."];
        }

        $db->beginTransaction();
        try {
            $lockStmt = $db->prepare(
                "SELECT a.appointment_id, a.business_unit_id, a.appointment_type,
                        a.is_walk_in, a.walk_in_claimed_at, st.status_name
                 FROM appointment a
                 JOIN appointment_status st ON st.appointment_status_id = a.appointment_status_id
                 WHERE a.appointment_id = ?
                 FOR UPDATE"
            );
            $lockStmt->execute([$appointmentId]);
            $appt = $lockStmt->fetch();

            if (!$appt || (int)$appt['business_unit_id'] !== self::UNIT_ID || (string)$appt['appointment_type'] !== 'medical' || (int)$appt['is_walk_in'] !== 1) {
                $db->rollBack();
                return ['ok' => false, 'code' => 404, 'error' => 'Waiting walk-in appointment was not found.'];
            }

            if (!empty($appt['walk_in_claimed_at']) || in_array((string)$appt['status_name'], ['In Progress', 'Completed', 'Cancelled', 'Rejected', 'No-Show'], true)) {
                $db->rollBack();
                return ['ok' => false, 'code' => 409, 'error' => 'This walk-in has already been claimed or closed.'];
            }

            $db->prepare("UPDATE appointment SET appointment_status_id = ?, updated_at = NOW() WHERE appointment_id = ?")
                ->execute([$targetStatusId, $appointmentId]);

            $db->prepare(
                "UPDATE performed_service ps
                 JOIN appointment_pet ap ON ap.appointment_pet_id = ps.appointment_pet_id
                 SET ps.performed_status = 'cancelled', ps.updated_at = NOW()
                 WHERE ap.appointment_id = ? AND ps.performed_status = 'pending'"
            )->execute([$appointmentId]);

            $note = trim($reason) !== '' ? " Reason: {$reason}" : '';
            Audit::record(
                $db,
                'vetclinic.walkin.' . strtolower(str_replace('-', '_', $targetStatus)),
                "Marked waiting walk-in #{$appointmentId} as {$targetStatus}.{$note}",
                self::UNIT_ID,
                $actorUserId,
                $auth['employee_id'],
                (string)$appt['status_name'],
                $targetStatus,
                'appointment',
                $appointmentId
            );

            $db->commit();
            return ['ok' => true, 'code' => 200];
        } catch (Throwable $e) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            return ['ok' => false, 'code' => 500, 'error' => 'Failed to update waiting walk-in: ' . $e->getMessage()];
        }
    }
}
