<?php
declare(strict_types=1);

namespace App\Services;

use App\Models\Audit;
use DateTimeImmutable;
use DateTimeZone;
use PDO;
use Throwable;

/**
 * Veterinary Clinic (Unit 2) 6-section clinical workflow service built on Migration 048.
 *
 * Enforces:
 * - Strict business_unit_id = 2 isolation and UTC timestamp storage.
 * - Four-way operational independence (Clinical Consultation, Physical Appointment,
 *   Billing/Invoice Payment, and Medication Collection remain strictly decoupled).
 * - Chronological floor: every encounter and Section 01-06 timestamp >= medical_record.encounter_started_at.
 * - Per-vital omission reason validation on COMPLETED Section 01 intakes.
 * - Referral grouping consistency, combined/staggered report uploads, and versioned superseding.
 * - Legacy 034 read compatibility without copying/mirroring legacy vitals/SOAP into encounters.
 * - Application-level append-only & locking paired with Audit::record() inside transactions.
 */
final class VetClinicalWorkflowService
{
    public const UNIT_ID = 2;

    public const OPEN_RECORD_STATUSES = ['IN_PROGRESS', 'AWAITING_TEST_RESULTS'];
    public const SIGNED_RECORD_STATUSES = ['FINALIZED', 'REVISED'];
    public const FINALIZATION_TYPE_VETERINARIAN = 'VETERINARIAN';
    public const FINALIZATION_TYPE_NURSE_PROCEDURE = 'NURSE_PROCEDURE';
    public const ASSESSMENT_STAGES = ['PRELIMINARY', 'INTERIM', 'CONFIRMED'];
    public const INTAKE_STATUSES = ['DRAFT', 'COMPLETED', 'SKIPPED'];
    public const TESTING_LOCATIONS = ['IN_HOUSE', 'EXTERNAL_REFERRAL'];
    public const COLLECTION_STATUSES = ['EXTERNAL_OR_UNFULFILLED', 'PENDING_CLINIC_PICKUP', 'COLLECTED'];

    /** @var array<string, string> Core vital column => corresponding omitted reason column */
    public const CORE_VITAL_OMISSION_MAP = [
        'weight_kg' => 'weight_omitted_reason',
        'temperature_c' => 'temperature_omitted_reason',
        'heart_rate_bpm' => 'heart_rate_omitted_reason',
        'respiratory_rate_rpm' => 'respiratory_rate_omitted_reason',
    ];

    // =========================================================================
    // Helpers: UTC Validation, Chronological Floor, Revision Sequencing
    // =========================================================================

    public static function normalizeUtcTimestamp(?string $raw, ?string $fallbackUtc = null): ?string
    {
        if ($raw === null || trim($raw) === '') {
            return $fallbackUtc;
        }
        $clean = str_replace('T', ' ', trim($raw));
        if (preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}$/', $clean)) {
            $clean .= ':00';
        }
        $dt = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $clean, new DateTimeZone('UTC'));
        if ($dt === false || $dt->format('Y-m-d H:i:s') !== $clean) {
            return null;
        }
        return $clean;
    }

    public static function isOnOrAfterFloor(string $candidateUtc, string $floorUtc): bool
    {
        return strcmp($candidateUtc, $floorUtc) >= 0;
    }

    private static function nextRevisionNumber(PDO $db, int $recordId): int
    {
        $stmt = $db->prepare(
            "SELECT COALESCE(MAX(revision_number), 0) + 1
             FROM medical_record_revision
             WHERE medical_record_id = ? AND business_unit_id = ?
             FOR UPDATE"
        );
        $stmt->execute([$recordId, self::UNIT_ID]);
        return (int)$stmt->fetchColumn();
    }

    private static function loadRecordForUpdate(PDO $db, int $recordId): ?array
    {
        $stmt = $db->prepare(
            "SELECT * FROM medical_record
             WHERE medical_record_id = ? AND business_unit_id = ?
             LIMIT 1
             FOR UPDATE"
        );
        $stmt->execute([$recordId, self::UNIT_ID]);
        $row = $stmt->fetch();
        return $row ?: null;
    }

    /**
     * Automatic Attending Promotion (Pass 2, Section 3.2):
     * When a Veterinarian joins a Vet Nurse's consultation and saves an entry in
     * Section 02, 03, 05, or 06, promote `medical_record.attending_employee_id` to
     * that Veterinarian while preserving the Vet Nurse's author attribution on all
     * earlier entries. When joining another Veterinarian's consultation, the original
     * Veterinarian remains `attending_employee_id`.
     */
    private static function maybePromoteAttendingVeterinarian(
        PDO $db,
        int $recordId,
        int $actorUserId,
        ?int $actorEmployeeId,
        string $sectionLabel
    ): bool {
        if ($recordId <= 0 || $actorEmployeeId === null || $actorEmployeeId <= 0) {
            return false;
        }
        if (VetClinicalAuthService::resolveClinicianRoleType($db, $actorEmployeeId) !== 'vet') {
            return false;
        }

        $stmt = $db->prepare(
            "SELECT attending_employee_id, record_number
             FROM medical_record
             WHERE medical_record_id = ? AND business_unit_id = ?
             LIMIT 1
             FOR UPDATE"
        );
        $stmt->execute([$recordId, self::UNIT_ID]);
        $mr = $stmt->fetch();
        if (!$mr) {
            return false;
        }

        $currentAttendingId = !empty($mr['attending_employee_id']) ? (int)$mr['attending_employee_id'] : null;
        if ($currentAttendingId === null || $currentAttendingId === $actorEmployeeId) {
            return false;
        }

        if (VetClinicalAuthService::resolveClinicianRoleType($db, $currentAttendingId) !== 'nurse') {
            return false;
        }

        $db->prepare(
            "UPDATE medical_record
             SET attending_employee_id = ?, updated_by_user_id = ?, updated_at = NOW()
             WHERE medical_record_id = ? AND business_unit_id = ? AND attending_employee_id = ?"
        )->execute([$actorEmployeeId, $actorUserId, $recordId, self::UNIT_ID, $currentAttendingId]);

        Audit::record(
            $db,
            'vetclinic.consultation.attending_promoted',
            "Promoted attending clinician on {$mr['record_number']} from Vet Nurse (#{$currentAttendingId}) to Veterinarian (#{$actorEmployeeId}) upon saving {$sectionLabel}.",
            self::UNIT_ID,
            $actorUserId,
            $actorEmployeeId,
            (string)$currentAttendingId,
            (string)$actorEmployeeId,
            'medical_record',
            $recordId
        );

        return true;
    }

    private static function buildSnapshot(PDO $db, int $recordId, array $extra = []): string
    {
        $recStmt = $db->prepare("SELECT * FROM medical_record WHERE medical_record_id = ? AND business_unit_id = ? LIMIT 1");
        $recStmt->execute([$recordId, self::UNIT_ID]);
        $record = $recStmt->fetch() ?: [];

        $encStmt = $db->prepare(
            "SELECT encounter_id, encounter_type, encounter_started_at, intake_status, is_locked,
                    presenting_complaint, weight_kg, temperature_c, heart_rate_bpm, respiratory_rate_rpm,
                    vet_exam_findings, examined_by_employee_id, examined_at
             FROM clinical_encounter
             WHERE medical_record_id = ? AND business_unit_id = ?
             ORDER BY encounter_started_at ASC, encounter_id ASC"
        );
        $encStmt->execute([$recordId, self::UNIT_ID]);
        $encounters = $encStmt->fetchAll();

        $payload = [
            'record_number' => $record['record_number'] ?? null,
            'record_status' => $record['record_status'] ?? null,
            'assessment_stage' => $record['assessment_stage'] ?? null,
            'encounter_started_at' => $record['encounter_started_at'] ?? null,
            'initial_assessment_completed_at' => $record['initial_assessment_completed_at'] ?? null,
            'declined_diagnostics_notes' => $record['declined_diagnostics_notes'] ?? null,
            'home_care_instructions' => $record['home_care_instructions'] ?? null,
            'warning_signs' => $record['warning_signs'] ?? null,
            'follow_up_instructions' => $record['follow_up_instructions'] ?? null,
            'recommended_follow_up_date' => $record['recommended_follow_up_date'] ?? null,
            'revisit_required' => isset($record['revisit_required']) ? (int)$record['revisit_required'] : 0,
            'encounters' => $encounters,
        ];
        if ($extra !== []) {
            $payload['event_details'] = $extra;
        }
        return json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '{}';
    }

    /**
     * Validate optional appointment + appointment_pet ownership for a given pet and customer in Unit 2.
     *
     * @return array{ok:bool, error:?string, appointment_id:?int, appointment_pet_id:?int}
     */
    private static function validateAppointmentPetLink(
        PDO $db,
        ?int $appointmentId,
        int $petId,
        int $customerId
    ): array {
        if ($appointmentId === null || $appointmentId <= 0) {
            return ['ok' => true, 'error' => null, 'appointment_id' => null, 'appointment_pet_id' => null];
        }

        $aStmt = $db->prepare(
            "SELECT appointment_id, customer_id
             FROM appointment
             WHERE appointment_id = ? AND business_unit_id = ? AND appointment_type = 'medical'
             LIMIT 1"
        );
        $aStmt->execute([$appointmentId, self::UNIT_ID]);
        $appt = $aStmt->fetch();
        if (!$appt) {
            return ['ok' => false, 'error' => 'Linked Veterinary Clinic medical appointment was not found.', 'appointment_id' => null, 'appointment_pet_id' => null];
        }
        if ((int)$appt['customer_id'] !== $customerId) {
            return ['ok' => false, 'error' => 'Selected pet does not belong to the linked appointment customer.', 'appointment_id' => null, 'appointment_pet_id' => null];
        }

        $apStmt = $db->prepare(
            "SELECT appointment_pet_id FROM appointment_pet WHERE appointment_id = ? AND pet_id = ? LIMIT 1"
        );
        $apStmt->execute([$appointmentId, $petId]);
        $apId = (int)$apStmt->fetchColumn();
        if ($apId <= 0) {
            return ['ok' => false, 'error' => 'Selected pet is not registered on the linked Veterinary Clinic appointment.', 'appointment_id' => null, 'appointment_pet_id' => null];
        }

        return ['ok' => true, 'error' => null, 'appointment_id' => $appointmentId, 'appointment_pet_id' => $apId];
    }

    // =========================================================================
    // A. Consultation Lifecycle & Physical Encounters
    // =========================================================================

    /**
     * Start a new consultation (medical_record) and optional initial clinical_encounter.
     * Allowed for Receptionist, Vet Nurse, and Veterinarian (Unit 2).
     * Never auto-closes unrelated open consultations for the same pet.
     *
     * @return array{ok:bool, code:int, errors?:array<string,string>, medical_record_id?:int, record_number?:string, encounter_id?:?int}
     */
    public static function startConsultation(
        PDO $db,
        array $input,
        int $actorUserId,
        ?int $actorEmployeeId
    ): array {
        $allowAssistantWalkIn = !empty($input['allow_assistant_walkin_intake']);
        $allowedStartRoles = array_merge(VetClinicalAuthService::ROLES_CHECKIN_OR_LINK, VetClinicalAuthService::ROLES_VETERINARIAN);
        if ($allowAssistantWalkIn) {
            $allowedStartRoles = array_merge($allowedStartRoles, VetClinicalAuthService::ROLES_ASSISTANT);
        }
        $auth = VetClinicalAuthService::assertUnit2Role(
            $db,
            $actorUserId,
            $actorEmployeeId,
            $allowedStartRoles,
            'start a new consultation'
        );
        if (!$auth['ok']) {
            return ['ok' => false, 'code' => 403, 'errors' => ['general' => (string)$auth['error']]];
        }

        if (isset($input['business_unit_id']) && (int)$input['business_unit_id'] !== self::UNIT_ID) {
            return ['ok' => false, 'code' => 422, 'errors' => ['business_unit_id' => 'Consultations are strictly scoped to the Veterinary Clinic.']];
        }

        $petId = (int)($input['pet_id'] ?? 0);
        if ($petId <= 0) {
            return ['ok' => false, 'code' => 422, 'errors' => ['pet_id' => 'Please select a patient.']];
        }

        $petStmt = $db->prepare("SELECT pet_id, customer_id, pet_name FROM pet WHERE pet_id = ? AND pet_status <> 'inactive' LIMIT 1");
        $petStmt->execute([$petId]);
        $pet = $petStmt->fetch();
        if (!$pet) {
            return ['ok' => false, 'code' => 422, 'errors' => ['pet_id' => 'Selected patient was not found or is inactive.']];
        }
        $customerId = (int)$pet['customer_id'];

        $apptId = isset($input['appointment_id']) && (int)$input['appointment_id'] > 0 ? (int)$input['appointment_id'] : null;
        $apptCheck = self::validateAppointmentPetLink($db, $apptId, $petId, $customerId);
        if (!$apptCheck['ok']) {
            return ['ok' => false, 'code' => 422, 'errors' => ['appointment_id' => (string)$apptCheck['error']]];
        }

        $nowUtc = VetClinicalSettingsService::utcNow();
        $startedAtUtc = self::normalizeUtcTimestamp(
            isset($input['encounter_started_at']) ? (string)$input['encounter_started_at'] : null,
            $nowUtc
        );
        if ($startedAtUtc === null) {
            return ['ok' => false, 'code' => 422, 'errors' => ['encounter_started_at' => 'Invalid UTC timestamp for encounter_started_at.']];
        }

        $settings = VetClinicalSettingsService::getSettings($db);
        $consultationDate = trim((string)($input['consultation_date'] ?? ''));
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $consultationDate)) {
            $consultationDate = VetClinicalSettingsService::clinicDateFromUtc($startedAtUtc, $settings['timezone']);
        }

        $attendingEmpId = isset($input['attending_employee_id']) && (int)$input['attending_employee_id'] > 0
            ? (int)$input['attending_employee_id']
            : null;
        if ($attendingEmpId !== null) {
            if (!VetClinicalAuthService::isAttendingEligibleEmployee($db, $attendingEmpId)) {
                return ['ok' => false, 'code' => 422, 'errors' => ['attending_employee_id' => 'Only active Veterinary Clinic Veterinarians and Veterinary Nurses may hold attending clinician ownership.']];
            }
        }

        $createInitialEncounter = !array_key_exists('create_initial_encounter', $input) || (bool)$input['create_initial_encounter'];

        $db->beginTransaction();
        try {
            $tmpNum = 'MR-TMP-' . bin2hex(random_bytes(5));
            $ins = $db->prepare(
                "INSERT INTO medical_record (
                    record_number, business_unit_id, appointment_id, appointment_pet_id,
                    pet_id, customer_id, attending_employee_id, consultation_date,
                    encounter_started_at, record_status, assessment_stage,
                    created_by_user_id, updated_by_user_id
                ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, 'IN_PROGRESS', 'PRELIMINARY', ?, ?)"
            );
            $ins->execute([
                $tmpNum,
                self::UNIT_ID,
                $apptCheck['appointment_id'],
                $apptCheck['appointment_pet_id'],
                $petId,
                $customerId,
                $attendingEmpId,
                $consultationDate,
                $startedAtUtc,
                $actorUserId,
                $actorUserId,
            ]);
            $recordId = (int)$db->lastInsertId();
            $recordNumber = 'MR-' . str_pad((string)$recordId, 5, '0', STR_PAD_LEFT);
            $db->prepare("UPDATE medical_record SET record_number = ? WHERE medical_record_id = ?")->execute([$recordNumber, $recordId]);

            $encounterId = null;
            if ($createInitialEncounter) {
                $encIns = $db->prepare(
                    "INSERT INTO clinical_encounter (
                        medical_record_id, business_unit_id, pet_id, customer_id,
                        appointment_id, appointment_pet_id, encounter_type,
                        encounter_started_at, intake_status, created_at, updated_at
                    ) VALUES (?, ?, ?, ?, ?, ?, 'INITIAL', ?, 'DRAFT', ?, ?)"
                );
                $encIns->execute([
                    $recordId,
                    self::UNIT_ID,
                    $petId,
                    $customerId,
                    $apptCheck['appointment_id'],
                    $apptCheck['appointment_pet_id'],
                    $startedAtUtc,
                    $nowUtc,
                    $nowUtc,
                ]);
                $encounterId = (int)$db->lastInsertId();
            }

            Audit::record(
                $db,
                'vetclinic.consultation.started',
                "Started consultation {$recordNumber} for patient {$pet['pet_name']}.",
                self::UNIT_ID,
                $actorUserId,
                $auth['employee_id'],
                null,
                'IN_PROGRESS',
                'medical_record',
                $recordId
            );

            $db->commit();
            return [
                'ok' => true,
                'code' => 201,
                'medical_record_id' => $recordId,
                'record_number' => $recordNumber,
                'encounter_id' => $encounterId,
            ];
        } catch (Throwable $e) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            return ['ok' => false, 'code' => 500, 'errors' => ['general' => 'Failed to start consultation: ' . $e->getMessage()]];
        }
    }

    /**
     * Add a new physical encounter (SAME_DAY_RETURN or REVISIT, or INITIAL if none yet)
     * under an existing open medical_record without modifying any locked prior encounters.
     *
     * @return array{ok:bool, code:int, errors?:array<string,string>, encounter_id?:int, encounter_type?:string}
     */
    public static function addEncounterToConsultation(
        PDO $db,
        int $recordId,
        array $input,
        int $actorUserId,
        ?int $actorEmployeeId
    ): array {
        $auth = VetClinicalAuthService::assertUnit2Role(
            $db,
            $actorUserId,
            $actorEmployeeId,
            array_merge(VetClinicalAuthService::ROLES_CHECKIN_OR_LINK, VetClinicalAuthService::ROLES_VETERINARIAN),
            'add a visit encounter to an open consultation'
        );
        if (!$auth['ok']) {
            return ['ok' => false, 'code' => 403, 'errors' => ['general' => (string)$auth['error']]];
        }

        $nowUtc = VetClinicalSettingsService::utcNow();
        $startedAtUtc = self::normalizeUtcTimestamp(
            isset($input['encounter_started_at']) ? (string)$input['encounter_started_at'] : null,
            $nowUtc
        );
        if ($startedAtUtc === null) {
            return ['ok' => false, 'code' => 422, 'errors' => ['encounter_started_at' => 'Invalid UTC timestamp for encounter_started_at.']];
        }

        $settings = VetClinicalSettingsService::getSettings($db);

        $db->beginTransaction();
        try {
            $record = self::loadRecordForUpdate($db, $recordId);
            if (!$record) {
                $db->rollBack();
                return ['ok' => false, 'code' => 404, 'errors' => ['general' => 'Medical record not found.']];
            }

            if (!in_array((string)$record['record_status'], self::OPEN_RECORD_STATUSES, true)) {
                $db->rollBack();
                return ['ok' => false, 'code' => 422, 'errors' => ['general' => 'New encounters can only be added while the consultation is open (IN_PROGRESS or AWAITING_TEST_RESULTS).']];
            }

            $floorUtc = (string)$record['encounter_started_at'];
            if (!self::isOnOrAfterFloor($startedAtUtc, $floorUtc)) {
                $db->rollBack();
                return ['ok' => false, 'code' => 422, 'errors' => ['encounter_started_at' => 'Encounter timestamp cannot predate the consultation start time.']];
            }

            $apptId = isset($input['appointment_id']) && (int)$input['appointment_id'] > 0 ? (int)$input['appointment_id'] : null;
            $apptCheck = self::validateAppointmentPetLink($db, $apptId, (int)$record['pet_id'], (int)$record['customer_id']);
            if (!$apptCheck['ok']) {
                $db->rollBack();
                return ['ok' => false, 'code' => 422, 'errors' => ['appointment_id' => (string)$apptCheck['error']]];
            }

            // Determine encounter_type based on clinic-timezone calendar date of prior encounters
            $priorStmt = $db->prepare(
                "SELECT encounter_started_at FROM clinical_encounter
                 WHERE medical_record_id = ? AND business_unit_id = ?
                 ORDER BY encounter_started_at ASC, encounter_id ASC"
            );
            $priorStmt->execute([$recordId, self::UNIT_ID]);
            $priorDates = $priorStmt->fetchAll(PDO::FETCH_COLUMN);

            if ($priorDates === []) {
                $encounterType = 'INITIAL';
            } else {
                $newClinicDate = VetClinicalSettingsService::clinicDateFromUtc($startedAtUtc, $settings['timezone']);
                $sameDay = false;
                foreach ($priorDates as $pTs) {
                    if (VetClinicalSettingsService::clinicDateFromUtc((string)$pTs, $settings['timezone']) === $newClinicDate) {
                        $sameDay = true;
                        break;
                    }
                }
                $encounterType = $sameDay ? 'SAME_DAY_RETURN' : 'REVISIT';
            }

            $ins = $db->prepare(
                "INSERT INTO clinical_encounter (
                    medical_record_id, business_unit_id, pet_id, customer_id,
                    appointment_id, appointment_pet_id, encounter_type,
                    encounter_started_at, intake_status, created_at, updated_at
                ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, 'DRAFT', ?, ?)"
            );
            $ins->execute([
                $recordId,
                self::UNIT_ID,
                (int)$record['pet_id'],
                (int)$record['customer_id'],
                $apptCheck['appointment_id'],
                $apptCheck['appointment_pet_id'],
                $encounterType,
                $startedAtUtc,
                $nowUtc,
                $nowUtc,
            ]);
            $encounterId = (int)$db->lastInsertId();

            Audit::record(
                $db,
                'vetclinic.encounter.created',
                "Added {$encounterType} encounter #{$encounterId} to {$record['record_number']}.",
                self::UNIT_ID,
                $actorUserId,
                $auth['employee_id'],
                null,
                $encounterType,
                'clinical_encounter',
                $encounterId
            );

            $db->commit();
            return [
                'ok' => true,
                'code' => 201,
                'encounter_id' => $encounterId,
                'encounter_type' => $encounterType,
            ];
        } catch (Throwable $e) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            return ['ok' => false, 'code' => 500, 'errors' => ['general' => 'Failed to add encounter: ' . $e->getMessage()]];
        }
    }

    /**
     * Remove an unlocked, non-initial follow-up clinical_encounter tab (Veterinarian or Veterinary Nurse only).
     * Rejects deleting the initial visit, locked visits, finalized/closed consultations, or visits with linked clinical data.
     *
     * @return array{ok:bool, code:int, errors?:array<string,string>}
     */
    public static function deleteEncounter(
        PDO $db,
        int $recordId,
        int $encounterId,
        int $actorUserId,
        ?int $actorEmployeeId
    ): array {
        $auth = VetClinicalAuthService::assertUnit2Role(
            $db,
            $actorUserId,
            $actorEmployeeId,
            array_merge(VetClinicalAuthService::ROLES_VETERINARIAN, VetClinicalAuthService::ROLES_NURSE),
            'remove a follow-up visit tab'
        );
        if (!$auth['ok']) {
            return ['ok' => false, 'code' => 403, 'errors' => ['general' => (string)$auth['error']]];
        }

        $db->beginTransaction();
        try {
            $record = self::loadRecordForUpdate($db, $recordId);
            if (!$record) {
                $db->rollBack();
                return ['ok' => false, 'code' => 404, 'errors' => ['general' => 'Medical record not found.']];
            }
            if (in_array((string)$record['record_status'], self::SIGNED_RECORD_STATUSES, true)) {
                $db->rollBack();
                return ['ok' => false, 'code' => 409, 'errors' => ['general' => 'Visit tabs cannot be removed after the consultation is finalized.']];
            }
            if (!in_array((string)$record['record_status'], self::OPEN_RECORD_STATUSES, true)) {
                $db->rollBack();
                return ['ok' => false, 'code' => 422, 'errors' => ['general' => 'Visit tabs can only be removed on open consultations.']];
            }

            $eStmt = $db->prepare(
                "SELECT encounter_id, encounter_type, is_locked
                 FROM clinical_encounter
                 WHERE medical_record_id = ? AND business_unit_id = ?
                 ORDER BY encounter_started_at ASC, encounter_id ASC
                 FOR UPDATE"
            );
            $eStmt->execute([$recordId, self::UNIT_ID]);
            $allEncs = $eStmt->fetchAll();

            if (count($allEncs) <= 1) {
                $db->rollBack();
                return ['ok' => false, 'code' => 422, 'errors' => ['general' => 'Cannot remove the initial consultation visit tab.']];
            }

            $firstEncId = (int)$allEncs[0]['encounter_id'];
            $target = null;
            foreach ($allEncs as $row) {
                if ((int)$row['encounter_id'] === $encounterId) {
                    $target = $row;
                    break;
                }
            }
            if (!$target) {
                $db->rollBack();
                return ['ok' => false, 'code' => 404, 'errors' => ['general' => 'Visit tab not found for this consultation.']];
            }
            if ($encounterId === $firstEncId) {
                $db->rollBack();
                return ['ok' => false, 'code' => 422, 'errors' => ['general' => 'Cannot remove the initial consultation visit tab.']];
            }
            if ((int)$target['is_locked'] === 1) {
                $db->rollBack();
                return ['ok' => false, 'code' => 422, 'errors' => ['general' => 'Locked visit tabs cannot be removed.']];
            }

            // Ensure no child clinical records reference this encounter (FK ON DELETE RESTRICT)
            $checks = [
                ['medical_record_revision', 'assessments or revisions'],
                ['medical_treatment', 'in-clinic treatments'],
                ['medical_diagnostic_test', 'diagnostic tests'],
            ];
            foreach ($checks as [$tbl, $label]) {
                $cStmt = $db->prepare("SELECT 1 FROM {$tbl} WHERE encounter_id = ? AND medical_record_id = ? AND business_unit_id = ? LIMIT 1");
                $cStmt->execute([$encounterId, $recordId, self::UNIT_ID]);
                if ($cStmt->fetchColumn() !== false) {
                    $db->rollBack();
                    return ['ok' => false, 'code' => 422, 'errors' => ['general' => "Cannot remove this visit tab because {$label} are already linked to it."]];
                }
            }

            $db->prepare(
                "DELETE FROM clinical_encounter
                 WHERE encounter_id = ? AND medical_record_id = ? AND business_unit_id = ?"
            )->execute([$encounterId, $recordId, self::UNIT_ID]);

            Audit::record(
                $db,
                'vetclinic.encounter.deleted',
                "Removed follow-up visit tab (#{$encounterId}, {$target['encounter_type']}) from {$record['record_number']}.",
                self::UNIT_ID,
                $actorUserId,
                $auth['employee_id'],
                (string)$target['encounter_type'],
                'DELETED',
                'clinical_encounter',
                $encounterId
            );

            $db->commit();
            return ['ok' => true, 'code' => 200];
        } catch (Throwable $e) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            return ['ok' => false, 'code' => 500, 'errors' => ['general' => 'Failed to remove visit tab: ' . $e->getMessage()]];
        }
    }

    /**
     * Hold consultation for lab results: sets record_status = 'AWAITING_TEST_RESULTS',
     * locks all open clinical_encounter rows and open medical_treatment rows atomically.
     *
     * @return array{ok:bool, code:int, errors?:array<string,string>, locked_encounters?:int, locked_treatments?:int}
     */
    public static function holdForLabResults(
        PDO $db,
        int $recordId,
        int $actorUserId,
        ?int $actorEmployeeId,
        ?string $holdTimestampUtc = null
    ): array {
        $auth = VetClinicalAuthService::assertVeterinarian($db, $actorUserId, $actorEmployeeId, 'hold a consultation for lab results');
        if (!$auth['ok']) {
            return ['ok' => false, 'code' => 403, 'errors' => ['general' => (string)$auth['error']]];
        }

        $nowUtc = self::normalizeUtcTimestamp($holdTimestampUtc, VetClinicalSettingsService::utcNow());
        if ($nowUtc === null) {
            return ['ok' => false, 'code' => 422, 'errors' => ['timestamp' => 'Invalid UTC timestamp.']];
        }

        $db->beginTransaction();
        try {
            $record = self::loadRecordForUpdate($db, $recordId);
            if (!$record) {
                $db->rollBack();
                return ['ok' => false, 'code' => 404, 'errors' => ['general' => 'Medical record not found.']];
            }
            if (!in_array((string)$record['record_status'], self::OPEN_RECORD_STATUSES, true)) {
                $db->rollBack();
                return ['ok' => false, 'code' => 422, 'errors' => ['general' => 'Only open consultations can be placed on Hold for Lab Results.']];
            }
            if (!self::isOnOrAfterFloor($nowUtc, (string)$record['encounter_started_at'])) {
                $db->rollBack();
                return ['ok' => false, 'code' => 422, 'errors' => ['timestamp' => 'Hold timestamp cannot predate consultation start time.']];
            }
            if (self::countAwaitingDiagnosticTests($db, $recordId) <= 0) {
                $db->rollBack();
                return ['ok' => false, 'code' => 422, 'errors' => ['general' => 'Order a diagnostic test in Section 05 before placing this consultation on Hold for Lab Results.']];
            }

            $oldStatus = (string)$record['record_status'];
            $db->prepare(
                "UPDATE medical_record
                 SET record_status = 'AWAITING_TEST_RESULTS', updated_by_user_id = ?
                 WHERE medical_record_id = ? AND business_unit_id = ?"
            )->execute([$actorUserId, $recordId, self::UNIT_ID]);

            $lockEnc = $db->prepare(
                "UPDATE clinical_encounter
                 SET is_locked = 1, locked_at = ?, locked_by_employee_id = ?, updated_at = ?
                 WHERE medical_record_id = ? AND business_unit_id = ? AND is_locked = 0"
            );
            $lockEnc->execute([$nowUtc, $auth['employee_id'], $nowUtc, $recordId, self::UNIT_ID]);
            $lockedEncounters = $lockEnc->rowCount();

            $lockTrt = $db->prepare(
                "UPDATE medical_treatment
                 SET is_locked = 1
                 WHERE medical_record_id = ? AND business_unit_id = ? AND is_locked = 0"
            );
            $lockTrt->execute([$recordId, self::UNIT_ID]);
            $lockedTreatments = $lockTrt->rowCount();

            Audit::record(
                $db,
                'vetclinic.consultation.held_for_labs',
                "Placed {$record['record_number']} on Hold for Lab Results (locked {$lockedEncounters} encounter(s), {$lockedTreatments} treatment(s)).",
                self::UNIT_ID,
                $actorUserId,
                $auth['employee_id'],
                $oldStatus,
                'AWAITING_TEST_RESULTS',
                'medical_record',
                $recordId
            );

            $db->commit();
            return [
                'ok' => true,
                'code' => 200,
                'locked_encounters' => $lockedEncounters,
                'locked_treatments' => $lockedTreatments,
            ];
        } catch (Throwable $e) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            return ['ok' => false, 'code' => 500, 'errors' => ['general' => 'Failed to hold consultation for lab results: ' . $e->getMessage()]];
        }
    }

    /**
     * Count non-cancelled Section 05 diagnostic tests still awaiting a result upload.
     */
    public static function countAwaitingDiagnosticTests(PDO $db, int $recordId): int
    {
        $stmt = $db->prepare(
            "SELECT COUNT(*)
             FROM medical_diagnostic_test mdt
             WHERE mdt.medical_record_id = ?
               AND mdt.business_unit_id = ?
               AND mdt.status NOT IN ('CANCELLED', 'RESULTS_SUBMITTED', 'COMPLETED')
               AND NOT EXISTS (
                   SELECT 1
                   FROM diagnostic_test_report_file dtrf
                   JOIN diagnostic_report_file drf
                     ON drf.report_file_id = dtrf.report_file_id
                    AND drf.is_active = 1
                   WHERE dtrf.diagnostic_test_id = mdt.diagnostic_test_id
                     AND dtrf.medical_record_id = mdt.medical_record_id
                     AND dtrf.business_unit_id = mdt.business_unit_id
               )"
        );
        $stmt->execute([$recordId, self::UNIT_ID]);
        return (int)$stmt->fetchColumn();
    }

    /**
     * Returns true when a consultation is either a legacy 034 record (zero clinical_encounter rows)
     * or has at least one clinical_encounter with Section 01 intake_status = 'COMPLETED'.
     */
    private static function isSection01Completed(PDO $db, int $recordId): bool
    {
        $stmt = $db->prepare(
            "SELECT intake_status
             FROM clinical_encounter
             WHERE medical_record_id = ? AND business_unit_id = ?"
        );
        $stmt->execute([$recordId, self::UNIT_ID]);
        $statuses = $stmt->fetchAll(PDO::FETCH_COLUMN);
        if ($statuses === []) {
            return true; // legacy 034 record
        }
        foreach ($statuses as $st) {
            if (strtoupper((string)$st) === 'COMPLETED') {
                return true;
            }
        }
        return false;
    }

    /**
     * Centralized server-side finalization readiness evaluator (strictly Veterinarian-only).
     *
     * Universal Finalization Prerequisites:
     *   1. Acting user is an active Unit-2 Veterinarian (and checked in per Pass 1).
     *   2. Encounter is open (IN_PROGRESS or AWAITING_TEST_RESULTS) with an assigned attending clinician.
     *   3. Section 01 (Initial Assessment) is completed.
     *   4. Section 02 (Veterinary Examination) is completed.
     *   5. Section 03 (Clinical Assessment & Care Plan) is completed AND Confirmed (not Preliminary/Interim).
     *   6. Section 05 Pending Guard: zero ordered diagnostic tests remain in Awaiting Results status.
     *
     * Optional sections (04, 05 with zero tests, 06) never block finalization.
     *
     * @return array{
     *   can_finalize:bool,
     *   prerequisites_met:bool,
     *   code:int,
     *   blockers:string[],
     *   clinical_blockers:string[],
     *   checks:array<string,mixed>
     * }
     */
    public static function getFinalizationReadiness(
        PDO $db,
        int $recordId,
        ?int $actorUserId = null,
        ?int $actorEmployeeId = null,
        bool $checkAttendance = true
    ): array {
        $blockers = [];
        $clinicalBlockers = [];
        $code = 200;

        $isVet = false;
        $checkedIn = true;
        $isSuperAdmin = false;

        if ($actorUserId !== null) {
            $vetAuth = VetClinicalAuthService::assertVeterinarian(
                $db,
                $actorUserId,
                $actorEmployeeId,
                'finalize a medical record'
            );
            $isVet = (bool)$vetAuth['ok'];
            $isSuperAdmin = !empty($vetAuth['is_super_admin']);
            if (!$isVet) {
                $code = 403;
                $blockers[] = 'Only Veterinarians can finalize a medical record.';
            } elseif ($checkAttendance && !$isSuperAdmin && !empty($vetAuth['employee_id'])) {
                $attCheck = (new EmployeeAttendanceService($db))->hasApprovedAttendanceToday(
                    (int)$vetAuth['employee_id'],
                    self::UNIT_ID
                );
                if (empty($attCheck['checked_in'])) {
                    $checkedIn = false;
                    $code = 403;
                    $blockers[] = (string)($attCheck['error'] ?? 'Daily attendance check-in is required before finalizing.');
                }
            }
        }

        $recStmt = $db->prepare(
            "SELECT mr.medical_record_id, mr.record_status, mr.assessment_stage, mr.attending_employee_id,
                    appt.walk_in_claimed_at
             FROM medical_record mr
             LEFT JOIN appointment appt
               ON appt.appointment_id = mr.appointment_id
              AND appt.business_unit_id = mr.business_unit_id
             WHERE mr.medical_record_id = ? AND mr.business_unit_id = ?
             LIMIT 1"
        );
        $recStmt->execute([$recordId, self::UNIT_ID]);
        $record = $recStmt->fetch();
        if (!$record) {
            return [
                'can_finalize' => false,
                'prerequisites_met' => false,
                'code' => 404,
                'blockers' => ['Medical record not found.'],
                'clinical_blockers' => ['Medical record not found.'],
                'checks' => [
                    'is_vet' => $isVet,
                    'checked_in' => $checkedIn,
                    'is_open' => false,
                    'has_attending' => false,
                    'sec01_done' => false,
                    'sec02_done' => false,
                    'sec03_done' => false,
                    'sec03_confirmed' => false,
                    'pending_tests_count' => 0,
                    'has_no_pending_tests' => true,
                ],
            ];
        }

        $recStatus = (string)($record['record_status'] ?? '');
        $isOpen = in_array($recStatus, self::OPEN_RECORD_STATUSES, true);
        if (!$isOpen) {
            $clinicalBlockers[] = 'Only open encounters can be finalized.';
        }

        $hasAttending = !empty($record['attending_employee_id']) || !empty($record['walk_in_claimed_at']);
        if (!$hasAttending) {
            $clinicalBlockers[] = 'Claim this encounter as Attending Clinician before finalizing.';
        }

        $encStmt = $db->prepare(
            "SELECT intake_status, examined_at, vet_exam_findings
             FROM clinical_encounter
             WHERE medical_record_id = ? AND business_unit_id = ?"
        );
        $encStmt->execute([$recordId, self::UNIT_ID]);
        $encounters = $encStmt->fetchAll();

        $isLegacy034 = ($encounters === []);
        $sec01Done = $isLegacy034;
        $sec02Done = $isLegacy034;
        if (!$isLegacy034) {
            foreach ($encounters as $enc) {
                if (strtoupper((string)($enc['intake_status'] ?? '')) === 'COMPLETED') {
                    $sec01Done = true;
                }
                if (!empty($enc['examined_at']) || trim((string)($enc['vet_exam_findings'] ?? '')) !== '') {
                    $sec02Done = true;
                }
            }
        }
        if (!$sec01Done) {
            $clinicalBlockers[] = 'Complete Section 01 (Initial Assessment).';
        }
        if (!$sec02Done) {
            $clinicalBlockers[] = 'Complete Section 02 (Veterinary Examination).';
        }

        $revStmt = $db->prepare(
            "SELECT assessment_stage
             FROM medical_record_revision
             WHERE medical_record_id = ? AND business_unit_id = ? AND event_type = 'ASSESSMENT_TAB'
             ORDER BY revision_number ASC"
        );
        $revStmt->execute([$recordId, self::UNIT_ID]);
        $assessmentStages = $revStmt->fetchAll(PDO::FETCH_COLUMN);

        $sec03Done = $isLegacy034 || ($assessmentStages !== []);
        $hasConfirmedTab = false;
        foreach ($assessmentStages as $st) {
            if (strtoupper((string)$st) === 'CONFIRMED') {
                $hasConfirmedTab = true;
                break;
            }
        }
        $recordStageConfirmed = strtoupper((string)($record['assessment_stage'] ?? '')) === 'CONFIRMED';
        $sec03Confirmed = $isLegacy034 ? $recordStageConfirmed : ($hasConfirmedTab && $recordStageConfirmed);

        if (!$sec03Done) {
            $clinicalBlockers[] = 'Complete Section 03 (Clinical Assessment & Care Plan).';
        } elseif (!$sec03Confirmed) {
            $clinicalBlockers[] = 'Confirm Final Diagnosis & Care Plan in Section 03.';
        }

        $pendingTestsCount = self::countAwaitingDiagnosticTests($db, $recordId);
        $hasNoPendingTests = ($pendingTestsCount === 0);
        if (!$hasNoPendingTests) {
            $clinicalBlockers[] = $pendingTestsCount === 1
                ? '1 lab test still awaiting results in Section 05.'
                : "{$pendingTestsCount} lab tests still awaiting results in Section 05.";
        }

        $allBlockers = array_values(array_merge($blockers, $clinicalBlockers));
        $prerequisitesMet = ($clinicalBlockers === []);
        $canFinalize = ($actorUserId === null)
            ? $prerequisitesMet
            : ($isVet && $checkedIn && $prerequisitesMet);

        if (!$canFinalize && $code === 200) {
            $code = 422;
        }

        return [
            'can_finalize' => $canFinalize,
            'prerequisites_met' => $prerequisitesMet,
            'code' => $code,
            'blockers' => $allBlockers,
            'clinical_blockers' => $clinicalBlockers,
            'checks' => [
                'is_vet' => $isVet,
                'checked_in' => $checkedIn,
                'is_open' => $isOpen,
                'has_attending' => $hasAttending,
                'sec01_done' => $sec01Done,
                'sec02_done' => $sec02Done,
                'sec03_done' => $sec03Done,
                'sec03_confirmed' => $sec03Confirmed,
                'pending_tests_count' => $pendingTestsCount,
                'has_no_pending_tests' => $hasNoPendingTests,
            ],
        ];
    }

    /**
     * Permanently finalize a consultation (FINALIZED), locking all child encounters and treatments
     * and inserting a FINALIZED snapshot into medical_record_revision.
     * Strictly Veterinarian-only. Blocks Vet Nurses, Vet Assistants, Receptionists, and Business Managers with 403.
     *
     * @return array{ok:bool, code:int, errors?:array<string,string>, blockers?:string[], revision_number?:int, finalization_type?:string}
     */
    public static function finalizeConsultation(
        PDO $db,
        int $recordId,
        array $input,
        int $actorUserId,
        ?int $actorEmployeeId
    ): array {
        $auth = VetClinicalAuthService::assertVeterinarian($db, $actorUserId, $actorEmployeeId, 'finalize a consultation');
        if (!$auth['ok']) {
            return ['ok' => false, 'code' => 403, 'errors' => ['general' => (string)$auth['error']]];
        }

        if (empty($auth['is_super_admin']) && !empty($auth['employee_id'])) {
            $attCheck = (new EmployeeAttendanceService($db))->hasApprovedAttendanceToday((int)$auth['employee_id'], self::UNIT_ID);
            if (empty($attCheck['checked_in'])) {
                return [
                    'ok' => false,
                    'code' => 403,
                    'errors' => ['general' => (string)($attCheck['error'] ?? 'Daily attendance check-in is required before finalizing.')],
                ];
            }
        }

        $nowUtc = self::normalizeUtcTimestamp(
            isset($input['finalized_at']) ? (string)$input['finalized_at'] : null,
            VetClinicalSettingsService::utcNow()
        );
        if ($nowUtc === null) {
            return ['ok' => false, 'code' => 422, 'errors' => ['finalized_at' => 'Invalid UTC timestamp for finalization.']];
        }

        $finalizationType = self::FINALIZATION_TYPE_VETERINARIAN;
        $defaultReason = 'Consultation finalized by Veterinarian';
        $reason = trim((string)($input['revision_reason'] ?? $defaultReason));
        if ($reason === '') {
            $reason = $defaultReason;
        }
        $encounterId = isset($input['encounter_id']) && (int)$input['encounter_id'] > 0 ? (int)$input['encounter_id'] : null;

        $db->beginTransaction();
        try {
            $record = self::loadRecordForUpdate($db, $recordId);
            if (!$record) {
                $db->rollBack();
                return ['ok' => false, 'code' => 404, 'errors' => ['general' => 'Medical record not found.']];
            }
            if (!in_array((string)$record['record_status'], self::OPEN_RECORD_STATUSES, true)) {
                $db->rollBack();
                return ['ok' => false, 'code' => 422, 'errors' => ['general' => 'Only open consultations can be finalized.']];
            }
            if (!self::isOnOrAfterFloor($nowUtc, (string)$record['encounter_started_at'])) {
                $db->rollBack();
                return ['ok' => false, 'code' => 422, 'errors' => ['finalized_at' => 'Finalization timestamp cannot predate consultation start time.']];
            }

            // Re-evaluate all universal finalization prerequisites under row lock
            $readiness = self::getFinalizationReadiness($db, $recordId, $actorUserId, $actorEmployeeId, empty($auth['is_super_admin']));
            if (!$readiness['can_finalize']) {
                $db->rollBack();
                $firstBlocker = $readiness['blockers'][0] ?? 'Finalization prerequisites are not yet met.';
                return [
                    'ok' => false,
                    'code' => (int)$readiness['code'],
                    'errors' => ['general' => $firstBlocker],
                    'blockers' => $readiness['blockers'],
                ];
            }

            $oldStatus = (string)$record['record_status'];
            $assessmentStage = 'CONFIRMED';

            $db->prepare(
                "UPDATE medical_record
                 SET record_status = 'FINALIZED',
                     assessment_stage = ?,
                     finalized_at = ?,
                     finalized_by_employee_id = ?,
                     finalized_by_user_id = ?,
                     finalization_type = ?,
                     updated_by_user_id = ?
                 WHERE medical_record_id = ? AND business_unit_id = ?"
            )->execute([$assessmentStage, $nowUtc, $auth['employee_id'], $actorUserId, $finalizationType, $actorUserId, $recordId, self::UNIT_ID]);

            $db->prepare(
                "UPDATE clinical_encounter
                 SET is_locked = 1, locked_at = COALESCE(locked_at, ?), locked_by_employee_id = COALESCE(locked_by_employee_id, ?), updated_at = ?
                 WHERE medical_record_id = ? AND business_unit_id = ? AND is_locked = 0"
            )->execute([$nowUtc, $auth['employee_id'], $nowUtc, $recordId, self::UNIT_ID]);

            $db->prepare(
                "UPDATE medical_treatment
                 SET is_locked = 1
                 WHERE medical_record_id = ? AND business_unit_id = ? AND is_locked = 0"
            )->execute([$recordId, self::UNIT_ID]);

            $revNum = self::nextRevisionNumber($db, $recordId);
            $snapshot = self::buildSnapshot($db, $recordId, [
                'finalization_notes' => $reason,
                'finalization_type' => $finalizationType,
            ]);
            $db->prepare(
                "INSERT INTO medical_record_revision (
                    medical_record_id, business_unit_id, encounter_id, revision_number,
                    event_type, assessment_stage, revision_reason, snapshot_json,
                    actor_employee_id, actor_user_id
                ) VALUES (?, ?, ?, ?, 'FINALIZED', ?, ?, ?, ?, ?)"
            )->execute([
                $recordId,
                self::UNIT_ID,
                $encounterId,
                $revNum,
                $assessmentStage,
                mb_substr($reason, 0, 500),
                $snapshot,
                $auth['employee_id'],
                $actorUserId,
            ]);

            Audit::record(
                $db,
                'vetclinic.consultation.finalized',
                "Finalized consultation {$record['record_number']} ({$finalizationType}, revision #{$revNum}).",
                self::UNIT_ID,
                $actorUserId,
                $auth['employee_id'],
                $oldStatus,
                'FINALIZED',
                'medical_record',
                $recordId
            );

            $db->commit();
            return [
                'ok' => true,
                'code' => 200,
                'revision_number' => $revNum,
                'finalization_type' => $finalizationType,
            ];
        } catch (Throwable $e) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            return ['ok' => false, 'code' => 500, 'errors' => ['general' => 'Failed to finalize consultation: ' . $e->getMessage()]];
        }
    }

    /**
     * Append an immutable post-finalization addendum to `medical_record_addenda`.
     * Allowed for both Veterinarians and Vet Nurses on ANY FINALIZED (or REVISED) medical record.
     * Blocked for Vet Assistants, Receptionists, and Business Managers (403).
     * Strictly append-only: no edit or delete operations exist.
     *
     * @return array{ok:bool, code:int, errors?:array<string,string>, addendum_id?:int, author_role?:string}
     */
    public static function addPostFinalizationAddendum(
        PDO $db,
        int $recordId,
        array $input,
        int $actorUserId,
        ?int $actorEmployeeId,
        ?array $filePayload = null,
        ?DiagnosticReportStorageService $storage = null,
        bool $forceNurseRole = false
    ): array {
        $auth = VetClinicalAuthService::assertAddendumWriter($db, $actorUserId, $actorEmployeeId);
        if (!$auth['ok']) {
            return ['ok' => false, 'code' => 403, 'errors' => ['general' => (string)$auth['error']]];
        }

        if (empty($auth['is_super_admin']) && !empty($auth['employee_id'])) {
            $attCheck = (new EmployeeAttendanceService($db))->hasApprovedAttendanceToday((int)$auth['employee_id'], self::UNIT_ID);
            if (empty($attCheck['checked_in'])) {
                return [
                    'ok' => false,
                    'code' => 403,
                    'errors' => ['general' => (string)($attCheck['error'] ?? 'Daily attendance check-in is required before adding an addendum.')],
                ];
            }
        }

        $noteBody = trim((string)($input['note_body'] ?? $input['addendum_notes'] ?? $input['reason'] ?? ''));
        if ($noteBody === '') {
            return ['ok' => false, 'code' => 422, 'errors' => ['note_body' => 'Clinical addendum text is required.']];
        }

        $nowUtc = self::normalizeUtcTimestamp(
            isset($input['recorded_at']) ? (string)$input['recorded_at'] : null,
            VetClinicalSettingsService::utcNow()
        );
        if ($nowUtc === null) {
            return ['ok' => false, 'code' => 422, 'errors' => ['recorded_at' => 'Invalid UTC timestamp.']];
        }

        // Snapshot author role at time of writing ('Veterinarian' vs 'Vet Nurse')
        $authorRole = 'Vet Nurse';
        if (!$forceNurseRole) {
            $vetCheck = VetClinicalAuthService::assertVeterinarian($db, $actorUserId, $actorEmployeeId, 'append a post-finalization addendum');
            if ($vetCheck['ok']) {
                $authorRole = 'Veterinarian';
            }
        }

        $db->beginTransaction();
        try {
            $record = self::loadRecordForUpdate($db, $recordId);
            if (!$record) {
                $db->rollBack();
                return ['ok' => false, 'code' => 404, 'errors' => ['general' => 'Medical record not found.']];
            }
            if (!in_array((string)$record['record_status'], self::SIGNED_RECORD_STATUSES, true)) {
                $db->rollBack();
                return ['ok' => false, 'code' => 422, 'errors' => ['general' => 'Post-finalization addenda can only be attached to FINALIZED medical records.']];
            }
            if (!self::isOnOrAfterFloor($nowUtc, (string)$record['encounter_started_at'])) {
                $db->rollBack();
                return ['ok' => false, 'code' => 422, 'errors' => ['recorded_at' => 'Addendum timestamp cannot predate consultation start time.']];
            }

            $db->prepare(
                "INSERT INTO medical_record_addenda (
                    medical_record_id, business_unit_id, employee_id, user_account_id,
                    author_role, note_body, created_at
                ) VALUES (?, ?, ?, ?, ?, ?, ?)"
            )->execute([
                $recordId,
                self::UNIT_ID,
                $auth['employee_id'],
                $actorUserId,
                $authorRole,
                $noteBody,
                $nowUtc,
            ]);
            $addendumId = (int)$db->lastInsertId();

            $db->prepare(
                "UPDATE medical_record
                 SET has_post_finalization_addendum = 1,
                     updated_by_user_id = ?
                 WHERE medical_record_id = ? AND business_unit_id = ?"
            )->execute([$actorUserId, $recordId, self::UNIT_ID]);

            Audit::record(
                $db,
                'vetclinic.consultation.post_finalization_addendum',
                "Appended immutable addendum #{$addendumId} ({$authorRole}) to {$record['record_number']}.",
                self::UNIT_ID,
                $actorUserId,
                $auth['employee_id'],
                '0',
                '1',
                'medical_record_addenda',
                $addendumId
            );

            $db->commit();
            return [
                'ok' => true,
                'code' => 201,
                'addendum_id' => $addendumId,
                'author_role' => $authorRole,
            ];
        } catch (Throwable $e) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            return ['ok' => false, 'code' => 500, 'errors' => ['general' => 'Failed to append addendum: ' . $e->getMessage()]];
        }
    }

    /**
     * Surface AWAITING_TEST_RESULTS consultations older than business_settings.vet_lost_to_followup_days.
     *
     * @return array{threshold_days:int, cutoff_utc:string, records:array<int,array>}
     */
    public static function listPendingFollowUpQueue(PDO $db, ?string $asOfUtc = null): array
    {
        $settings = VetClinicalSettingsService::getSettings($db);
        $days = $settings['vet_lost_to_followup_days'];
        $nowUtc = self::normalizeUtcTimestamp($asOfUtc, VetClinicalSettingsService::utcNow()) ?? VetClinicalSettingsService::utcNow();
        $cutoffUtc = (new DateTimeImmutable($nowUtc, new DateTimeZone('UTC')))
            ->modify("-{$days} days")
            ->format('Y-m-d H:i:s');

        $stmt = $db->prepare(
            "SELECT mr.medical_record_id, mr.record_number, mr.pet_id, mr.customer_id,
                    mr.record_status, mr.assessment_stage, mr.encounter_started_at,
                    mr.initial_assessment_completed_at,
                    COALESCE(mr.initial_assessment_completed_at, mr.encounter_started_at) AS header_display_at,
                    p.pet_name, p.species,
                    CONCAT(c.first_name, ' ', c.last_name) AS owner_name, c.phone AS owner_phone,
                    CONCAT(att.first_name, ' ', att.last_name) AS attending_name,
                    (SELECT COUNT(*) FROM medical_diagnostic_test mdt
                      WHERE mdt.medical_record_id = mr.medical_record_id
                        AND mdt.business_unit_id = mr.business_unit_id
                        AND mdt.status IN ('PENDING','IN_PROGRESS','RESULTS_SUBMITTED')) AS pending_test_count
             FROM medical_record mr
             JOIN pet p ON p.pet_id = mr.pet_id
             JOIN customer c ON c.customer_id = mr.customer_id
             LEFT JOIN employee att ON att.employee_id = mr.attending_employee_id
             WHERE mr.business_unit_id = ?
               AND mr.record_status = 'AWAITING_TEST_RESULTS'
               AND mr.encounter_started_at <= ?
             ORDER BY mr.encounter_started_at ASC, mr.medical_record_id ASC"
        );
        $stmt->execute([self::UNIT_ID, $cutoffUtc]);
        $rows = $stmt->fetchAll();

        return [
            'threshold_days' => $days,
            'cutoff_utc' => $cutoffUtc,
            'records' => $rows,
        ];
    }

    /**
     * Close an open consultation as CLOSED_INCOMPLETE (e.g., lost to follow-up).
     * Veterinarian-only; requires non-empty reason; locks record and appends CLOSED_INCOMPLETE revision.
     *
     * @return array{ok:bool, code:int, errors?:array<string,string>, revision_number?:int}
     */
    public static function closeIncomplete(
        PDO $db,
        int $recordId,
        string $reason,
        int $actorUserId,
        ?int $actorEmployeeId,
        ?string $closedAtUtc = null
    ): array {
        $auth = VetClinicalAuthService::assertVeterinarian($db, $actorUserId, $actorEmployeeId, 'close a consultation as incomplete');
        if (!$auth['ok']) {
            return ['ok' => false, 'code' => 403, 'errors' => ['general' => (string)$auth['error']]];
        }

        $reason = trim($reason);
        if ($reason === '') {
            return ['ok' => false, 'code' => 422, 'errors' => ['closed_incomplete_reason' => 'A reason is required to close a consultation as incomplete.']];
        }

        $nowUtc = self::normalizeUtcTimestamp($closedAtUtc, VetClinicalSettingsService::utcNow());
        if ($nowUtc === null) {
            return ['ok' => false, 'code' => 422, 'errors' => ['closed_incomplete_at' => 'Invalid UTC timestamp.']];
        }

        $db->beginTransaction();
        try {
            $record = self::loadRecordForUpdate($db, $recordId);
            if (!$record) {
                $db->rollBack();
                return ['ok' => false, 'code' => 404, 'errors' => ['general' => 'Medical record not found.']];
            }
            if (!in_array((string)$record['record_status'], self::OPEN_RECORD_STATUSES, true)) {
                $db->rollBack();
                return ['ok' => false, 'code' => 422, 'errors' => ['general' => 'Only open consultations can be closed as incomplete.']];
            }
            if (!self::isOnOrAfterFloor($nowUtc, (string)$record['encounter_started_at'])) {
                $db->rollBack();
                return ['ok' => false, 'code' => 422, 'errors' => ['closed_incomplete_at' => 'Closure timestamp cannot predate consultation start time.']];
            }

            $oldStatus = (string)$record['record_status'];
            $db->prepare(
                "UPDATE medical_record
                 SET record_status = 'CLOSED_INCOMPLETE',
                     closed_incomplete_at = ?,
                     closed_incomplete_by_employee_id = ?,
                     closed_incomplete_by_user_id = ?,
                     closed_incomplete_reason = ?,
                     updated_by_user_id = ?
                 WHERE medical_record_id = ? AND business_unit_id = ?"
            )->execute([$nowUtc, $auth['employee_id'], $actorUserId, mb_substr($reason, 0, 500), $actorUserId, $recordId, self::UNIT_ID]);

            $db->prepare(
                "UPDATE clinical_encounter
                 SET is_locked = 1, locked_at = COALESCE(locked_at, ?), locked_by_employee_id = COALESCE(locked_by_employee_id, ?), updated_at = ?
                 WHERE medical_record_id = ? AND business_unit_id = ? AND is_locked = 0"
            )->execute([$nowUtc, $auth['employee_id'], $nowUtc, $recordId, self::UNIT_ID]);

            $db->prepare(
                "UPDATE medical_treatment
                 SET is_locked = 1
                 WHERE medical_record_id = ? AND business_unit_id = ? AND is_locked = 0"
            )->execute([$recordId, self::UNIT_ID]);

            $revNum = self::nextRevisionNumber($db, $recordId);
            $snapshot = self::buildSnapshot($db, $recordId, ['closed_incomplete_reason' => $reason]);
            $db->prepare(
                "INSERT INTO medical_record_revision (
                    medical_record_id, business_unit_id, revision_number,
                    event_type, assessment_stage, revision_reason, snapshot_json,
                    actor_employee_id, actor_user_id
                ) VALUES (?, ?, ?, 'CLOSED_INCOMPLETE', ?, ?, ?, ?, ?)"
            )->execute([
                $recordId,
                self::UNIT_ID,
                $revNum,
                (string)$record['assessment_stage'],
                mb_substr($reason, 0, 500),
                $snapshot,
                $auth['employee_id'],
                $actorUserId,
            ]);

            Audit::record(
                $db,
                'vetclinic.consultation.closed_incomplete',
                "Closed {$record['record_number']} as CLOSED_INCOMPLETE: {$reason}",
                self::UNIT_ID,
                $actorUserId,
                $auth['employee_id'],
                $oldStatus,
                'CLOSED_INCOMPLETE',
                'medical_record',
                $recordId
            );

            $db->commit();
            return ['ok' => true, 'code' => 200, 'revision_number' => $revNum];
        } catch (Throwable $e) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            return ['ok' => false, 'code' => 500, 'errors' => ['general' => 'Failed to close consultation as incomplete: ' . $e->getMessage()]];
        }
    }

    /**
     * Reopen a CLOSED_INCOMPLETE consultation (Veterinarian-only, mandatory reason).
     * Prior locked encounters remain locked; new work adds new encounter tabs.
     *
     * @return array{ok:bool, code:int, errors?:array<string,string>, revision_number?:int}
     */
    public static function reopenClosedIncomplete(
        PDO $db,
        int $recordId,
        string $reason,
        int $actorUserId,
        ?int $actorEmployeeId,
        string $targetStatus = 'AWAITING_TEST_RESULTS'
    ): array {
        $auth = VetClinicalAuthService::assertVeterinarian($db, $actorUserId, $actorEmployeeId, 'reopen a closed-incomplete consultation');
        if (!$auth['ok']) {
            return ['ok' => false, 'code' => 403, 'errors' => ['general' => (string)$auth['error']]];
        }

        $reason = trim($reason);
        if ($reason === '') {
            return ['ok' => false, 'code' => 422, 'errors' => ['reason' => 'A mandatory reason is required to reopen a CLOSED_INCOMPLETE consultation.']];
        }
        if (!in_array($targetStatus, self::OPEN_RECORD_STATUSES, true)) {
            $targetStatus = 'AWAITING_TEST_RESULTS';
        }

        $db->beginTransaction();
        try {
            $record = self::loadRecordForUpdate($db, $recordId);
            if (!$record) {
                $db->rollBack();
                return ['ok' => false, 'code' => 404, 'errors' => ['general' => 'Medical record not found.']];
            }
            if ((string)$record['record_status'] !== 'CLOSED_INCOMPLETE') {
                $db->rollBack();
                return ['ok' => false, 'code' => 422, 'errors' => ['general' => 'Only CLOSED_INCOMPLETE consultations can be reopened.']];
            }

            $db->prepare(
                "UPDATE medical_record
                 SET record_status = ?, updated_by_user_id = ?
                 WHERE medical_record_id = ? AND business_unit_id = ?"
            )->execute([$targetStatus, $actorUserId, $recordId, self::UNIT_ID]);

            $revNum = self::nextRevisionNumber($db, $recordId);
            $snapshot = self::buildSnapshot($db, $recordId, ['reopen_reason' => $reason, 'target_status' => $targetStatus]);
            $db->prepare(
                "INSERT INTO medical_record_revision (
                    medical_record_id, business_unit_id, revision_number,
                    event_type, assessment_stage, revision_reason, snapshot_json,
                    actor_employee_id, actor_user_id
                ) VALUES (?, ?, ?, 'REOPENED', ?, ?, ?, ?, ?)"
            )->execute([
                $recordId,
                self::UNIT_ID,
                $revNum,
                (string)$record['assessment_stage'],
                mb_substr($reason, 0, 500),
                $snapshot,
                $auth['employee_id'],
                $actorUserId,
            ]);

            Audit::record(
                $db,
                'vetclinic.consultation.reopened',
                "Reopened {$record['record_number']} from CLOSED_INCOMPLETE to {$targetStatus}: {$reason}",
                self::UNIT_ID,
                $actorUserId,
                $auth['employee_id'],
                'CLOSED_INCOMPLETE',
                $targetStatus,
                'medical_record',
                $recordId
            );

            $db->commit();
            return ['ok' => true, 'code' => 200, 'revision_number' => $revNum];
        } catch (Throwable $e) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            return ['ok' => false, 'code' => 500, 'errors' => ['general' => 'Failed to reopen consultation: ' . $e->getMessage()]];
        }
    }

    // =========================================================================
    // B. Sections 01-04: Intake, Vet Exam, Assessment Tabs, Treatments
    // =========================================================================

    /**
     * Save Section 01 (Nurse Intake) on an unlocked clinical_encounter.
     * Enforces per-vital omission reasons when intake_status = 'COMPLETED'.
     * Sets medical_record.initial_assessment_completed_at on the first COMPLETED intake.
     * Never copies/mirrors values into legacy medical_record vitals/SOAP columns.
     *
     * @return array{ok:bool, code:int, errors?:array<string,string>}
     */
    public static function saveEncounterIntake(
        PDO $db,
        int $encounterId,
        array $input,
        int $actorUserId,
        ?int $actorEmployeeId
    ): array {
        $auth = VetClinicalAuthService::assertIntakeWriter($db, $actorUserId, $actorEmployeeId);
        if (!$auth['ok']) {
            return ['ok' => false, 'code' => 403, 'errors' => ['general' => (string)$auth['error']]];
        }

        $intakeStatus = strtoupper(trim((string)($input['intake_status'] ?? 'DRAFT')));
        if (!in_array($intakeStatus, self::INTAKE_STATUSES, true)) {
            return ['ok' => false, 'code' => 422, 'errors' => ['intake_status' => 'Invalid intake status.']];
        }

        // Parse numeric vitals
        $errors = [];
        $weight = self::parseNullableDecimal($input['weight_kg'] ?? null, 0.01, 500.0, 2, 'Weight (kg)', $errors, 'weight_kg');
        $temp = self::parseNullableDecimal($input['temperature_c'] ?? null, 30.0, 45.0, 1, 'Temperature (°C)', $errors, 'temperature_c');
        $hr = self::parseNullableInt($input['heart_rate_bpm'] ?? null, 10, 400, 'Heart rate (bpm)', $errors, 'heart_rate_bpm');
        $rr = self::parseNullableInt($input['respiratory_rate_rpm'] ?? null, 4, 200, 'Respiratory rate (rpm)', $errors, 'respiratory_rate_rpm');
        $bcs = self::parseNullableInt($input['body_condition_score'] ?? null, 1, 9, 'Body condition score', $errors, 'body_condition_score');

        $omittedReasons = [
            'weight_omitted_reason' => self::cleanNullableString($input['weight_omitted_reason'] ?? null, 255),
            'temperature_omitted_reason' => self::cleanNullableString($input['temperature_omitted_reason'] ?? null, 255),
            'heart_rate_omitted_reason' => self::cleanNullableString($input['heart_rate_omitted_reason'] ?? null, 255),
            'respiratory_rate_omitted_reason' => self::cleanNullableString($input['respiratory_rate_omitted_reason'] ?? null, 255),
        ];

        // Per-vital omission validation on COMPLETED intake
        if ($intakeStatus === 'COMPLETED') {
            $vitals = [
                'weight_kg' => $weight,
                'temperature_c' => $temp,
                'heart_rate_bpm' => $hr,
                'respiratory_rate_rpm' => $rr,
            ];
            foreach (self::CORE_VITAL_OMISSION_MAP as $vitalCol => $reasonCol) {
                if ($vitals[$vitalCol] === null && $omittedReasons[$reasonCol] === null) {
                    $errors[$reasonCol] = 'Please provide a reason when leaving ' . str_replace('_', ' ', $vitalCol) . ' blank on a completed intake.';
                }
            }
        }

        if ($errors !== []) {
            return ['ok' => false, 'code' => 422, 'errors' => $errors];
        }

        $nowUtc = VetClinicalSettingsService::utcNow();
        $completedAtUtc = null;
        if ($intakeStatus === 'COMPLETED') {
            $completedAtUtc = self::normalizeUtcTimestamp(
                isset($input['intake_completed_at']) ? (string)$input['intake_completed_at'] : null,
                $nowUtc
            );
            if ($completedAtUtc === null) {
                return ['ok' => false, 'code' => 422, 'errors' => ['intake_completed_at' => 'Invalid UTC timestamp for intake completion.']];
            }
        }

        $db->beginTransaction();
        try {
            $encStmt = $db->prepare(
                "SELECT ce.*, mr.record_status, mr.encounter_started_at AS record_floor_utc,
                        mr.initial_assessment_completed_at, mr.record_number
                 FROM clinical_encounter ce
                 JOIN medical_record mr
                   ON mr.medical_record_id = ce.medical_record_id
                  AND mr.business_unit_id = ce.business_unit_id
                 WHERE ce.encounter_id = ? AND ce.business_unit_id = ?
                 LIMIT 1
                 FOR UPDATE"
            );
            $encStmt->execute([$encounterId, self::UNIT_ID]);
            $enc = $encStmt->fetch();
            if (!$enc) {
                $db->rollBack();
                return ['ok' => false, 'code' => 404, 'errors' => ['general' => 'Clinical encounter not found.']];
            }
            if ((int)$enc['is_locked'] === 1 || !in_array((string)$enc['record_status'], self::OPEN_RECORD_STATUSES, true)) {
                $db->rollBack();
                return ['ok' => false, 'code' => 422, 'errors' => ['general' => 'This encounter is locked and cannot be edited.']];
            }
            if (strtoupper((string)($enc['intake_status'] ?? '')) === 'COMPLETED') {
                $db->rollBack();
                return ['ok' => false, 'code' => 409, 'errors' => ['general' => 'Section 01 (Initial Assessment) is already completed and cannot be edited.']];
            }
            if ($completedAtUtc !== null && !self::isOnOrAfterFloor($completedAtUtc, (string)$enc['record_floor_utc'])) {
                $db->rollBack();
                return ['ok' => false, 'code' => 422, 'errors' => ['intake_completed_at' => 'Intake completion timestamp cannot predate consultation start time.']];
            }

            $upd = $db->prepare(
                "UPDATE clinical_encounter
                 SET presenting_complaint = ?,
                     symptom_onset = ?,
                     medical_history = ?,
                     current_medications = ?,
                     known_allergies = ?,
                     additional_details = ?,
                     weight_kg = ?,
                     temperature_c = ?,
                     heart_rate_bpm = ?,
                     respiratory_rate_rpm = ?,
                     hydration_status = ?,
                     crt_seconds = ?,
                     mucous_membranes = ?,
                     body_condition_score = ?,
                     weight_omitted_reason = ?,
                     temperature_omitted_reason = ?,
                     heart_rate_omitted_reason = ?,
                     respiratory_rate_omitted_reason = ?,
                     nursing_observations = ?,
                     intake_status = ?,
                     intake_recorded_by_employee_id = ?,
                     intake_completed_at = ?,
                     updated_at = ?
                 WHERE encounter_id = ? AND business_unit_id = ?"
            );
            $upd->execute([
                self::cleanNullableString($input['presenting_complaint'] ?? null, 5000),
                self::cleanNullableString($input['symptom_onset'] ?? null, 255),
                self::cleanNullableString($input['medical_history'] ?? null, 5000),
                self::cleanNullableString($input['current_medications'] ?? null, 5000),
                self::cleanNullableString($input['known_allergies'] ?? null, 5000),
                self::cleanNullableString($input['additional_details'] ?? null, 5000),
                $weight,
                $temp,
                $hr,
                $rr,
                self::cleanNullableString($input['hydration_status'] ?? null, 80),
                self::cleanNullableString($input['crt_seconds'] ?? null, 40),
                self::cleanNullableString($input['mucous_membranes'] ?? null, 80),
                $bcs,
                $omittedReasons['weight_omitted_reason'],
                $omittedReasons['temperature_omitted_reason'],
                $omittedReasons['heart_rate_omitted_reason'],
                $omittedReasons['respiratory_rate_omitted_reason'],
                self::cleanNullableString($input['nursing_observations'] ?? null, 5000),
                $intakeStatus,
                $auth['employee_id'],
                $completedAtUtc,
                $nowUtc,
                $encounterId,
                self::UNIT_ID,
            ]);

            // Set medical_record.initial_assessment_completed_at on the first COMPLETED intake
            if ($intakeStatus === 'COMPLETED' && empty($enc['initial_assessment_completed_at'])) {
                $db->prepare(
                    "UPDATE medical_record
                     SET initial_assessment_completed_at = ?, updated_by_user_id = ?
                     WHERE medical_record_id = ? AND business_unit_id = ? AND initial_assessment_completed_at IS NULL"
                )->execute([$completedAtUtc, $actorUserId, (int)$enc['medical_record_id'], self::UNIT_ID]);
            }

            Audit::record(
                $db,
                'vetclinic.encounter.intake_saved',
                "Saved Section 01 intake ({$intakeStatus}) on encounter #{$encounterId} ({$enc['record_number']}).",
                self::UNIT_ID,
                $actorUserId,
                $auth['employee_id'],
                (string)$enc['intake_status'],
                $intakeStatus,
                'clinical_encounter',
                $encounterId
            );

            $db->commit();
            return ['ok' => true, 'code' => 200];
        } catch (Throwable $e) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            return ['ok' => false, 'code' => 500, 'errors' => ['general' => 'Failed to save intake: ' . $e->getMessage()]];
        }
    }

    /**
     * Save Section 02 (Veterinarian Exam) on an unlocked clinical_encounter.
     *
     * @return array{ok:bool, code:int, errors?:array<string,string>}
     */
    public static function saveEncounterVetExam(
        PDO $db,
        int $encounterId,
        array $input,
        int $actorUserId,
        ?int $actorEmployeeId
    ): array {
        $auth = VetClinicalAuthService::assertVeterinarian($db, $actorUserId, $actorEmployeeId, 'record Section 02 veterinarian exam findings');
        if (!$auth['ok']) {
            return ['ok' => false, 'code' => 403, 'errors' => ['general' => (string)$auth['error']]];
        }

        $findings = self::cleanNullableString($input['vet_exam_findings'] ?? null, 10000);
        if ($findings === null) {
            return ['ok' => false, 'code' => 422, 'errors' => ['vet_exam_findings' => 'Examination findings cannot be empty.']];
        }

        $nowUtc = VetClinicalSettingsService::utcNow();
        $examinedAtUtc = self::normalizeUtcTimestamp(
            isset($input['examined_at']) ? (string)$input['examined_at'] : null,
            $nowUtc
        );
        if ($examinedAtUtc === null) {
            return ['ok' => false, 'code' => 422, 'errors' => ['examined_at' => 'Invalid UTC timestamp for examination.']];
        }

        $db->beginTransaction();
        try {
            $encStmt = $db->prepare(
                "SELECT ce.*, mr.record_status, mr.encounter_started_at AS record_floor_utc, mr.record_number
                 FROM clinical_encounter ce
                 JOIN medical_record mr
                   ON mr.medical_record_id = ce.medical_record_id
                  AND mr.business_unit_id = ce.business_unit_id
                 WHERE ce.encounter_id = ? AND ce.business_unit_id = ?
                 LIMIT 1
                 FOR UPDATE"
            );
            $encStmt->execute([$encounterId, self::UNIT_ID]);
            $enc = $encStmt->fetch();
            if (!$enc) {
                $db->rollBack();
                return ['ok' => false, 'code' => 404, 'errors' => ['general' => 'Clinical encounter not found.']];
            }
            if ((int)$enc['is_locked'] === 1 || !in_array((string)$enc['record_status'], self::OPEN_RECORD_STATUSES, true)) {
                $db->rollBack();
                return ['ok' => false, 'code' => 422, 'errors' => ['general' => 'This encounter is locked and cannot be edited.']];
            }
            if (!empty($enc['examined_at']) || trim((string)($enc['vet_exam_findings'] ?? '')) !== '') {
                $db->rollBack();
                return ['ok' => false, 'code' => 409, 'errors' => ['general' => 'Section 02 (Veterinary Examination) is already completed and cannot be edited.']];
            }
            if (!self::isOnOrAfterFloor($examinedAtUtc, (string)$enc['record_floor_utc'])) {
                $db->rollBack();
                return ['ok' => false, 'code' => 422, 'errors' => ['examined_at' => 'Examination timestamp cannot predate consultation start time.']];
            }

            $db->prepare(
                "UPDATE clinical_encounter
                 SET vet_exam_findings = ?,
                     examined_by_employee_id = ?,
                     examined_at = ?,
                     updated_at = ?
                 WHERE encounter_id = ? AND business_unit_id = ?"
            )->execute([$findings, $auth['employee_id'], $examinedAtUtc, $nowUtc, $encounterId, self::UNIT_ID]);

            self::maybePromoteAttendingVeterinarian(
                $db,
                (int)$enc['medical_record_id'],
                $actorUserId,
                $auth['employee_id'],
                'Section 02 (Veterinary Examination)'
            );

            Audit::record(
                $db,
                'vetclinic.encounter.exam_saved',
                "Recorded Section 02 Vet Exam on encounter #{$encounterId} ({$enc['record_number']}).",
                self::UNIT_ID,
                $actorUserId,
                $auth['employee_id'],
                null,
                'EXAMINED',
                'clinical_encounter',
                $encounterId
            );

            $db->commit();
            return ['ok' => true, 'code' => 200];
        } catch (Throwable $e) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            return ['ok' => false, 'code' => 500, 'errors' => ['general' => 'Failed to save vet exam: ' . $e->getMessage()]];
        }
    }

    /**
     * Record a Section 03 Assessment Tab (PRELIMINARY -> INTERIM -> CONFIRMED)
     * and optional declined_diagnostics_notes (never creating medical_diagnostic_test rows).
     *
     * @return array{ok:bool, code:int, errors?:array<string,string>, revision_number?:int}
     */
    public static function recordAssessmentTab(
        PDO $db,
        int $recordId,
        array $input,
        int $actorUserId,
        ?int $actorEmployeeId
    ): array {
        $auth = VetClinicalAuthService::assertVeterinarian($db, $actorUserId, $actorEmployeeId, 'record Section 03 clinical assessment');
        if (!$auth['ok']) {
            return ['ok' => false, 'code' => 403, 'errors' => ['general' => (string)$auth['error']]];
        }

        $stage = strtoupper(trim((string)($input['assessment_stage'] ?? 'PRELIMINARY')));
        if (!in_array($stage, self::ASSESSMENT_STAGES, true)) {
            return ['ok' => false, 'code' => 422, 'errors' => ['assessment_stage' => 'Invalid assessment stage.']];
        }

        $diagnosisText = self::cleanNullableString($input['diagnosis_or_assessment'] ?? $input['assessment_notes'] ?? null, 10000);
        $carePlanText = self::cleanNullableString($input['care_plan'] ?? $input['plan_notes'] ?? null, 10000);
        $declinedNotes = array_key_exists('declined_diagnostics_notes', $input)
            ? self::cleanNullableString($input['declined_diagnostics_notes'], 5000)
            : null;
        $hasDeclinedKey = array_key_exists('declined_diagnostics_notes', $input);

        if ($diagnosisText === null && $carePlanText === null && !$hasDeclinedKey) {
            return ['ok' => false, 'code' => 422, 'errors' => ['diagnosis_or_assessment' => 'Please enter clinical assessment or care plan details.']];
        }

        $encounterId = isset($input['encounter_id']) && (int)$input['encounter_id'] > 0 ? (int)$input['encounter_id'] : null;
        $nowUtc = self::normalizeUtcTimestamp(
            isset($input['recorded_at']) ? (string)$input['recorded_at'] : null,
            VetClinicalSettingsService::utcNow()
        );
        if ($nowUtc === null) {
            return ['ok' => false, 'code' => 422, 'errors' => ['recorded_at' => 'Invalid UTC timestamp.']];
        }

        $db->beginTransaction();
        try {
            $record = self::loadRecordForUpdate($db, $recordId);
            if (!$record) {
                $db->rollBack();
                return ['ok' => false, 'code' => 404, 'errors' => ['general' => 'Medical record not found.']];
            }
            if (!in_array((string)$record['record_status'], self::OPEN_RECORD_STATUSES, true)) {
                $db->rollBack();
                return ['ok' => false, 'code' => 422, 'errors' => ['general' => 'Assessment tabs can only be appended while the consultation is open.']];
            }
            if (strtoupper((string)($record['assessment_stage'] ?? '')) === 'CONFIRMED') {
                $db->rollBack();
                return ['ok' => false, 'code' => 409, 'errors' => ['general' => 'Section 03 (Clinical Assessment & Care Plan) is already confirmed and cannot be edited.']];
            }
            if (!self::isOnOrAfterFloor($nowUtc, (string)$record['encounter_started_at'])) {
                $db->rollBack();
                return ['ok' => false, 'code' => 422, 'errors' => ['recorded_at' => 'Assessment timestamp cannot predate consultation start time.']];
            }

            if ($encounterId !== null) {
                $eStmt = $db->prepare("SELECT 1 FROM clinical_encounter WHERE encounter_id = ? AND medical_record_id = ? AND business_unit_id = ? LIMIT 1");
                $eStmt->execute([$encounterId, $recordId, self::UNIT_ID]);
                if ($eStmt->fetchColumn() === false) {
                    $db->rollBack();
                    return ['ok' => false, 'code' => 422, 'errors' => ['encounter_id' => 'Linked encounter does not belong to this consultation.']];
                }
            }

            $oldStage = (string)$record['assessment_stage'];
            if ($hasDeclinedKey) {
                $db->prepare(
                    "UPDATE medical_record
                     SET assessment_stage = ?, declined_diagnostics_notes = ?, updated_by_user_id = ?
                     WHERE medical_record_id = ? AND business_unit_id = ?"
                )->execute([$stage, $declinedNotes, $actorUserId, $recordId, self::UNIT_ID]);
            } else {
                $db->prepare(
                    "UPDATE medical_record
                     SET assessment_stage = ?, updated_by_user_id = ?
                     WHERE medical_record_id = ? AND business_unit_id = ?"
                )->execute([$stage, $actorUserId, $recordId, self::UNIT_ID]);
            }

            $revNum = self::nextRevisionNumber($db, $recordId);
            $reason = trim((string)($input['revision_reason'] ?? "Section 03 {$stage} assessment recorded"));
            $snapshot = self::buildSnapshot($db, $recordId, [
                'diagnosis_or_assessment' => $diagnosisText,
                'care_plan' => $carePlanText,
                'declined_diagnostics_notes' => $hasDeclinedKey ? $declinedNotes : ($record['declined_diagnostics_notes'] ?? null),
                'recorded_at_utc' => $nowUtc,
            ]);

            $db->prepare(
                "INSERT INTO medical_record_revision (
                    medical_record_id, business_unit_id, encounter_id, revision_number,
                    event_type, assessment_stage, revision_reason, snapshot_json,
                    actor_employee_id, actor_user_id
                ) VALUES (?, ?, ?, ?, 'ASSESSMENT_TAB', ?, ?, ?, ?, ?)"
            )->execute([
                $recordId,
                self::UNIT_ID,
                $encounterId,
                $revNum,
                $stage,
                mb_substr($reason, 0, 500),
                $snapshot,
                $auth['employee_id'],
                $actorUserId,
            ]);

            self::maybePromoteAttendingVeterinarian(
                $db,
                $recordId,
                $actorUserId,
                $auth['employee_id'],
                'Section 03 (Clinical Assessment)'
            );

            Audit::record(
                $db,
                'vetclinic.assessment.recorded',
                "Recorded {$stage} assessment tab #{$revNum} on {$record['record_number']}.",
                self::UNIT_ID,
                $actorUserId,
                $auth['employee_id'],
                $oldStage,
                $stage,
                'medical_record',
                $recordId
            );

            $db->commit();
            return ['ok' => true, 'code' => 201, 'revision_number' => $revNum];
        } catch (Throwable $e) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            return ['ok' => false, 'code' => 500, 'errors' => ['general' => 'Failed to record assessment tab: ' . $e->getMessage()]];
        }
    }

    /**
     * Append a Section 04 treatment linked to an encounter (strictly decoupled from billing/performed_service).
     *
     * @return array{ok:bool, code:int, errors?:array<string,string>, treatment_id?:int}
     */
    public static function addTreatment(
        PDO $db,
        int $recordId,
        array $input,
        int $actorUserId,
        ?int $actorEmployeeId
    ): array {
        $auth = VetClinicalAuthService::assertTreatmentWriter($db, $actorUserId, $actorEmployeeId);
        if (!$auth['ok']) {
            return ['ok' => false, 'code' => 403, 'errors' => ['general' => (string)$auth['error']]];
        }

        $name = self::cleanNullableString($input['treatment_name'] ?? null, 200);
        if ($name === null) {
            return ['ok' => false, 'code' => 422, 'errors' => ['treatment_name' => 'Treatment name is required.']];
        }
        $batchLot = self::cleanNullableString($input['batch_lot_number'] ?? null, 80);
        if ($batchLot === null) {
            return ['ok' => false, 'code' => 422, 'errors' => ['batch_lot_number' => 'Batch / lot number is required.']];
        }
        $batchLot = strtoupper($batchLot);

        $type = strtoupper(trim((string)($input['treatment_type'] ?? 'PROCEDURE')));
        if (!isset(VeterinarianClinicalService::TREATMENT_TYPES[$type])) {
            $type = 'OTHER';
        }
        $status = strtoupper(trim((string)($input['status'] ?? 'ADMINISTERED')));
        if (!in_array($status, VeterinarianClinicalService::TREATMENT_STATUSES, true)) {
            $status = 'ADMINISTERED';
        }

        $nowUtc = VetClinicalSettingsService::utcNow();
        $adminAtUtc = self::normalizeUtcTimestamp(
            isset($input['administered_at']) ? (string)$input['administered_at'] : null,
            $status === 'ADMINISTERED' ? $nowUtc : null
        );
        if (isset($input['administered_at']) && trim((string)$input['administered_at']) !== '' && $adminAtUtc === null) {
            return ['ok' => false, 'code' => 422, 'errors' => ['administered_at' => 'Invalid UTC timestamp for administered_at.']];
        }

        $encounterId = isset($input['encounter_id']) && (int)$input['encounter_id'] > 0 ? (int)$input['encounter_id'] : null;
        $ownerConsent = 1;

        $db->beginTransaction();
        try {
            $record = self::loadRecordForUpdate($db, $recordId);
            if (!$record) {
                $db->rollBack();
                return ['ok' => false, 'code' => 404, 'errors' => ['general' => 'Medical record not found.']];
            }
            if (!in_array((string)$record['record_status'], self::OPEN_RECORD_STATUSES, true)) {
                $db->rollBack();
                return ['ok' => false, 'code' => 422, 'errors' => ['general' => 'Treatments cannot be added to a finalized or closed consultation.']];
            }
            if (!self::isSection01Completed($db, $recordId)) {
                $db->rollBack();
                return ['ok' => false, 'code' => 422, 'errors' => ['section_gate' => 'Complete Section 01 (Initial Assessment) before logging Section 04 in-clinic treatments.']];
            }
            if ($adminAtUtc !== null && !self::isOnOrAfterFloor($adminAtUtc, (string)$record['encounter_started_at'])) {
                $db->rollBack();
                return ['ok' => false, 'code' => 422, 'errors' => ['administered_at' => 'Treatment timestamp cannot predate consultation start time.']];
            }

            if ($encounterId !== null) {
                $eStmt = $db->prepare("SELECT is_locked FROM clinical_encounter WHERE encounter_id = ? AND medical_record_id = ? AND business_unit_id = ? LIMIT 1");
                $eStmt->execute([$encounterId, $recordId, self::UNIT_ID]);
                $encRow = $eStmt->fetch();
                if (!$encRow) {
                    $db->rollBack();
                    return ['ok' => false, 'code' => 422, 'errors' => ['encounter_id' => 'Linked encounter does not belong to this consultation.']];
                }
                if ((int)$encRow['is_locked'] === 1) {
                    $db->rollBack();
                    return ['ok' => false, 'code' => 422, 'errors' => ['encounter_id' => 'Cannot attach a new treatment to a locked encounter.']];
                }
            }

            $ins = $db->prepare(
                "INSERT INTO medical_treatment (
                    medical_record_id, encounter_id, business_unit_id, pet_id,
                    treatment_type, treatment_name, dosage_or_details, route,
                    batch_lot_number, status, administered_by_employee_id, administered_at,
                    clinical_notes, owner_consent_logged, is_locked
                ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 0)"
            );
            $ins->execute([
                $recordId,
                $encounterId,
                self::UNIT_ID,
                (int)$record['pet_id'],
                $type,
                $name,
                self::cleanNullableString($input['dosage_or_details'] ?? null, 255),
                self::cleanNullableString($input['route'] ?? null, 80),
                $batchLot,
                $status,
                $auth['employee_id'],
                $adminAtUtc,
                self::cleanNullableString($input['clinical_notes'] ?? null, 5000),
                $ownerConsent,
            ]);
            $treatmentId = (int)$db->lastInsertId();

            Audit::record(
                $db,
                'vetclinic.treatment.added',
                "Logged treatment '{$name}' on {$record['record_number']}.",
                self::UNIT_ID,
                $actorUserId,
                $auth['employee_id'],
                null,
                $status,
                'medical_treatment',
                $treatmentId
            );

            $db->commit();
            return ['ok' => true, 'code' => 201, 'treatment_id' => $treatmentId];
        } catch (Throwable $e) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            return ['ok' => false, 'code' => 500, 'errors' => ['general' => 'Failed to log treatment: ' . $e->getMessage()]];
        }
    }

    /**
     * Log multiple in-clinic treatments atomically in a single transaction.
     *
     * @param array<int, array<string, mixed>> $treatmentsInput
     * @return array{ok:bool, code:int, errors?:array<string,string>, treatment_ids?:int[], treatment_id?:int|null}
     */
    public static function addTreatmentsBatch(
        PDO $db,
        int $recordId,
        array $treatmentsInput,
        int $actorUserId,
        ?int $actorEmployeeId,
        ?int $defaultEncounterId = null
    ): array {
        $auth = VetClinicalAuthService::assertTreatmentWriter($db, $actorUserId, $actorEmployeeId);
        if (!$auth['ok']) {
            return ['ok' => false, 'code' => 403, 'errors' => ['general' => (string)$auth['error']]];
        }

        if ($treatmentsInput === []) {
            return ['ok' => false, 'code' => 422, 'errors' => ['treatments' => 'Add at least one treatment or medication to log.']];
        }

        $nowUtc = VetClinicalSettingsService::utcNow();
        $normalized = [];
        $idx = 0;
        foreach ($treatmentsInput as $row) {
            if (!is_array($row)) {
                continue;
            }
            $idx++;
            $name = self::cleanNullableString($row['treatment_name'] ?? null, 200);
            if ($name === null) {
                return ['ok' => false, 'code' => 422, 'errors' => ['treatment_name' => "Treatment / medication name is required for treatment #{$idx}."]];
            }
            $batchLot = self::cleanNullableString($row['batch_lot_number'] ?? null, 80);
            if ($batchLot === null) {
                return ['ok' => false, 'code' => 422, 'errors' => ['batch_lot_number' => "Batch / lot number is required for treatment #{$idx}."]];
            }
            $batchLot = strtoupper($batchLot);

            $type = strtoupper(trim((string)($row['treatment_type'] ?? 'PROCEDURE')));
            if (!isset(VeterinarianClinicalService::TREATMENT_TYPES[$type])) {
                $type = 'OTHER';
            }

            $status = strtoupper(trim((string)($row['status'] ?? 'ADMINISTERED')));
            if (!in_array($status, VeterinarianClinicalService::TREATMENT_STATUSES, true)) {
                $status = 'ADMINISTERED';
            }

            $adminAtUtc = self::normalizeUtcTimestamp(
                isset($row['administered_at']) ? (string)$row['administered_at'] : null,
                $status === 'ADMINISTERED' ? $nowUtc : null
            );
            if (isset($row['administered_at']) && trim((string)$row['administered_at']) !== '' && $adminAtUtc === null) {
                return ['ok' => false, 'code' => 422, 'errors' => ['administered_at' => "Invalid UTC timestamp for treatment #{$idx}."]];
            }

            $encounterId = isset($row['encounter_id']) && (int)$row['encounter_id'] > 0
                ? (int)$row['encounter_id']
                : ($defaultEncounterId !== null && $defaultEncounterId > 0 ? $defaultEncounterId : null);

            $normalized[] = [
                'encounter_id' => $encounterId,
                'treatment_type' => $type,
                'treatment_name' => $name,
                'dosage_or_details' => self::cleanNullableString($row['dosage_or_details'] ?? null, 255),
                'route' => self::cleanNullableString($row['route'] ?? null, 80),
                'batch_lot_number' => $batchLot,
                'status' => $status,
                'administered_at' => $adminAtUtc,
                'clinical_notes' => self::cleanNullableString($row['clinical_notes'] ?? null, 5000),
                'owner_consent_logged' => 1,
            ];
        }

        if ($normalized === []) {
            return ['ok' => false, 'code' => 422, 'errors' => ['treatments' => 'Add at least one treatment or medication to log.']];
        }

        $db->beginTransaction();
        try {
            $record = self::loadRecordForUpdate($db, $recordId);
            if (!$record) {
                $db->rollBack();
                return ['ok' => false, 'code' => 404, 'errors' => ['general' => 'Medical record not found.']];
            }
            if (!in_array((string)$record['record_status'], self::OPEN_RECORD_STATUSES, true)) {
                $db->rollBack();
                return ['ok' => false, 'code' => 422, 'errors' => ['general' => 'Treatments cannot be added to a finalized or closed consultation.']];
            }
            if (!self::isSection01Completed($db, $recordId)) {
                $db->rollBack();
                return ['ok' => false, 'code' => 422, 'errors' => ['section_gate' => 'Complete Section 01 (Initial Assessment) before logging Section 04 in-clinic treatments.']];
            }

            $eStmt = $db->prepare("SELECT is_locked FROM clinical_encounter WHERE encounter_id = ? AND medical_record_id = ? AND business_unit_id = ? LIMIT 1");
            $ins = $db->prepare(
                "INSERT INTO medical_treatment (
                    medical_record_id, encounter_id, business_unit_id, pet_id,
                    treatment_type, treatment_name, dosage_or_details, route,
                    batch_lot_number, status, administered_by_employee_id, administered_at,
                    clinical_notes, owner_consent_logged, is_locked
                ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 0)"
            );

            $checkedEncounters = [];
            $createdIds = [];

            foreach ($normalized as $item) {
                if ($item['administered_at'] !== null && !self::isOnOrAfterFloor($item['administered_at'], (string)$record['encounter_started_at'])) {
                    $db->rollBack();
                    return ['ok' => false, 'code' => 422, 'errors' => ['administered_at' => 'Treatment timestamp cannot predate consultation start time.']];
                }

                $encId = $item['encounter_id'];
                if ($encId !== null && !isset($checkedEncounters[$encId])) {
                    $eStmt->execute([$encId, $recordId, self::UNIT_ID]);
                    $encRow = $eStmt->fetch();
                    if (!$encRow) {
                        $db->rollBack();
                        return ['ok' => false, 'code' => 422, 'errors' => ['encounter_id' => 'Linked encounter does not belong to this consultation.']];
                    }
                    if ((int)$encRow['is_locked'] === 1) {
                        $db->rollBack();
                        return ['ok' => false, 'code' => 422, 'errors' => ['encounter_id' => 'Cannot attach a new treatment to a locked encounter.']];
                    }
                    $checkedEncounters[$encId] = true;
                }

                $ins->execute([
                    $recordId,
                    $encId,
                    self::UNIT_ID,
                    (int)$record['pet_id'],
                    $item['treatment_type'],
                    $item['treatment_name'],
                    $item['dosage_or_details'],
                    $item['route'],
                    $item['batch_lot_number'],
                    $item['status'],
                    $auth['employee_id'],
                    $item['administered_at'],
                    $item['clinical_notes'],
                    $item['owner_consent_logged'],
                ]);
                $tid = (int)$db->lastInsertId();
                $createdIds[] = $tid;

                Audit::record(
                    $db,
                    'vetclinic.treatment.added',
                    "Logged treatment '{$item['treatment_name']}' on {$record['record_number']}.",
                    self::UNIT_ID,
                    $actorUserId,
                    $auth['employee_id'],
                    null,
                    $item['status'],
                    'medical_treatment',
                    $tid
                );
            }

            $db->commit();
            return [
                'ok' => true,
                'code' => 201,
                'treatment_ids' => $createdIds,
                'treatment_id' => $createdIds[0] ?? null,
            ];
        } catch (Throwable $e) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            return ['ok' => false, 'code' => 500, 'errors' => ['general' => 'Failed to log treatments: ' . $e->getMessage()]];
        }
    }

    /**
     * Guard against editing or deleting a locked medical_treatment row.
     *
     * @return array{ok:bool, code:int, errors?:array<string,string>}
     */
    public static function updateTreatment(
        PDO $db,
        int $treatmentId,
        array $input,
        int $actorUserId,
        ?int $actorEmployeeId
    ): array {
        $auth = VetClinicalAuthService::assertTreatmentWriter($db, $actorUserId, $actorEmployeeId);
        if (!$auth['ok']) {
            return ['ok' => false, 'code' => 403, 'errors' => ['general' => (string)$auth['error']]];
        }

        $db->beginTransaction();
        try {
            $stmt = $db->prepare(
                "SELECT mt.*, mr.record_status
                 FROM medical_treatment mt
                 JOIN medical_record mr
                   ON mr.medical_record_id = mt.medical_record_id
                  AND mr.business_unit_id = mt.business_unit_id
                 WHERE mt.treatment_id = ? AND mt.business_unit_id = ?
                 LIMIT 1
                 FOR UPDATE"
            );
            $stmt->execute([$treatmentId, self::UNIT_ID]);
            $row = $stmt->fetch();
            if (!$row) {
                $db->rollBack();
                return ['ok' => false, 'code' => 404, 'errors' => ['general' => 'Treatment record not found.']];
            }
            if ((int)$row['is_locked'] === 1 || !in_array((string)$row['record_status'], self::OPEN_RECORD_STATUSES, true)) {
                $db->rollBack();
                return ['ok' => false, 'code' => 422, 'errors' => ['general' => 'Locked treatment entries cannot be modified or deleted.']];
            }

            $notes = array_key_exists('clinical_notes', $input)
                ? self::cleanNullableString($input['clinical_notes'], 5000)
                : $row['clinical_notes'];
            $status = strtoupper(trim((string)($input['status'] ?? $row['status'])));
            if (!in_array($status, VeterinarianClinicalService::TREATMENT_STATUSES, true)) {
                $status = (string)$row['status'];
            }

            $db->prepare(
                "UPDATE medical_treatment SET status = ?, clinical_notes = ? WHERE treatment_id = ? AND business_unit_id = ?"
            )->execute([$status, $notes, $treatmentId, self::UNIT_ID]);

            Audit::record(
                $db,
                'vetclinic.treatment.updated',
                "Updated unlocked treatment #{$treatmentId}.",
                self::UNIT_ID,
                $actorUserId,
                $auth['employee_id'],
                (string)$row['status'],
                $status,
                'medical_treatment',
                $treatmentId
            );

            $db->commit();
            return ['ok' => true, 'code' => 200];
        } catch (Throwable $e) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            return ['ok' => false, 'code' => 500, 'errors' => ['general' => 'Failed to update treatment: ' . $e->getMessage()]];
        }
    }

    // =========================================================================
    // C. Section 05 — Diagnostics, Referral Grouping, Uploads & Superseding
    // =========================================================================

    /**
     * Order a diagnostic test (in-house or external referral).
     * Enforces referral grouping consistency when referral_reference_code is shared within a consultation.
     *
     * @return array{ok:bool, code:int, errors?:array<string,string>, diagnostic_test_id?:int}
     */
    public static function orderDiagnosticTest(
        PDO $db,
        int $recordId,
        array $input,
        int $actorUserId,
        ?int $actorEmployeeId
    ): array {
        $auth = VetClinicalAuthService::assertVeterinarian($db, $actorUserId, $actorEmployeeId, 'order diagnostic tests');
        if (!$auth['ok']) {
            return ['ok' => false, 'code' => 403, 'errors' => ['general' => (string)$auth['error']]];
        }

        $testName = self::cleanNullableString($input['test_name'] ?? null, 200);
        if ($testName === null) {
            return ['ok' => false, 'code' => 422, 'errors' => ['test_name' => 'Diagnostic test name is required.']];
        }

        $category = strtoupper(trim((string)($input['test_category'] ?? 'BLOOD_WORK')));
        if (!isset(VeterinarianClinicalService::DIAGNOSTIC_CATEGORIES[$category])) {
            $category = 'OTHER';
        }

        $location = strtoupper(trim((string)($input['testing_location'] ?? 'IN_HOUSE')));
        if (!in_array($location, self::TESTING_LOCATIONS, true)) {
            return ['ok' => false, 'code' => 422, 'errors' => ['testing_location' => 'Invalid testing location.']];
        }

        $referralCode = self::cleanNullableString($input['referral_reference_code'] ?? null, 40);
        $facilityName = self::cleanNullableString($input['facility_and_address'] ?? $input['suggested_facility_name'] ?? null, 200);
        $facilityAddr = self::cleanNullableString($input['suggested_facility_address'] ?? null, 300);
        if ($location === 'EXTERNAL_REFERRAL' && $facilityName === null) {
            return ['ok' => false, 'code' => 422, 'errors' => ['facility_and_address' => 'Facility & Address is required for external referral tests.']];
        }
        $prep = self::cleanNullableString($input['prep_instructions'] ?? null, 5000);
        $encounterId = isset($input['encounter_id']) && (int)$input['encounter_id'] > 0 ? (int)$input['encounter_id'] : null;

        $orderedAtUtc = self::normalizeUtcTimestamp(
            isset($input['ordered_at']) ? (string)$input['ordered_at'] : null,
            VetClinicalSettingsService::utcNow()
        );
        if ($orderedAtUtc === null) {
            return ['ok' => false, 'code' => 422, 'errors' => ['ordered_at' => 'Invalid UTC timestamp for ordered_at.']];
        }

        $db->beginTransaction();
        try {
            $record = self::loadRecordForUpdate($db, $recordId);
            if (!$record) {
                $db->rollBack();
                return ['ok' => false, 'code' => 404, 'errors' => ['general' => 'Medical record not found.']];
            }
            if (!in_array((string)$record['record_status'], self::OPEN_RECORD_STATUSES, true)) {
                $db->rollBack();
                return ['ok' => false, 'code' => 422, 'errors' => ['general' => 'Diagnostic tests can only be ordered on open consultations.']];
            }
            if (!self::isOnOrAfterFloor($orderedAtUtc, (string)$record['encounter_started_at'])) {
                $db->rollBack();
                return ['ok' => false, 'code' => 422, 'errors' => ['ordered_at' => 'Diagnostic order timestamp cannot predate consultation start time.']];
            }

            if ($encounterId !== null) {
                $eStmt = $db->prepare("SELECT 1 FROM clinical_encounter WHERE encounter_id = ? AND medical_record_id = ? AND business_unit_id = ? LIMIT 1");
                $eStmt->execute([$encounterId, $recordId, self::UNIT_ID]);
                if ($eStmt->fetchColumn() === false) {
                    $db->rollBack();
                    return ['ok' => false, 'code' => 422, 'errors' => ['encounter_id' => 'Linked encounter does not belong to this consultation.']];
                }
            }

            // Referral grouping consistency check within the same medical_record_id
            if ($referralCode !== null) {
                $grpStmt = $db->prepare(
                    "SELECT testing_location, suggested_facility_name, suggested_facility_address, prep_instructions
                     FROM medical_diagnostic_test
                     WHERE medical_record_id = ? AND business_unit_id = ? AND referral_reference_code = ?
                     LIMIT 1"
                );
                $grpStmt->execute([$recordId, self::UNIT_ID, $referralCode]);
                $existing = $grpStmt->fetch();
                if ($existing) {
                    $mismatch = (string)$existing['testing_location'] !== $location
                        || ($existing['suggested_facility_name'] ?? null) !== $facilityName
                        || ($existing['suggested_facility_address'] ?? null) !== $facilityAddr
                        || ($existing['prep_instructions'] ?? null) !== $prep;
                    if ($mismatch) {
                        $db->rollBack();
                        return [
                            'ok' => false,
                            'code' => 422,
                            'errors' => ['referral_reference_code' => "Referral group '{$referralCode}' must have identical testing location, facility name, facility address, and prep instructions across all grouped tests."],
                        ];
                    }
                }
            }

            $ins = $db->prepare(
                "INSERT INTO medical_diagnostic_test (
                    medical_record_id, encounter_id, business_unit_id, pet_id,
                    test_name, test_category, referral_reference_code, testing_location,
                    suggested_facility_name, suggested_facility_address, prep_instructions,
                    status, ordered_by_employee_id, ordered_at
                ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'PENDING', ?, ?)"
            );
            $ins->execute([
                $recordId,
                $encounterId,
                self::UNIT_ID,
                (int)$record['pet_id'],
                $testName,
                $category,
                $referralCode,
                $location,
                $facilityName,
                $facilityAddr,
                $prep,
                $auth['employee_id'],
                $orderedAtUtc,
            ]);
            $testId = (int)$db->lastInsertId();

            self::maybePromoteAttendingVeterinarian(
                $db,
                $recordId,
                $actorUserId,
                $auth['employee_id'],
                'Section 05 (Diagnostic Order)'
            );

            Audit::record(
                $db,
                'vetclinic.diagnostic.ordered',
                "Ordered diagnostic test '{$testName}' ({$location}) on {$record['record_number']}.",
                self::UNIT_ID,
                $actorUserId,
                $auth['employee_id'],
                null,
                'PENDING',
                'medical_diagnostic_test',
                $testId
            );

            $db->commit();
            return ['ok' => true, 'code' => 201, 'diagnostic_test_id' => $testId];
        } catch (Throwable $e) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            return ['ok' => false, 'code' => 500, 'errors' => ['general' => 'Failed to order diagnostic test: ' . $e->getMessage()]];
        }
    }

    /**
     * Order multiple diagnostic tests atomically in a single transaction.
     *
     * @param array<int, array<string, mixed>> $testsInput
     * @return array{ok:bool, code:int, errors?:array<string,string>, diagnostic_test_ids?:int[], diagnostic_test_id?:int|null}
     */
    public static function orderDiagnosticTestsBatch(
        PDO $db,
        int $recordId,
        array $testsInput,
        int $actorUserId,
        ?int $actorEmployeeId,
        ?int $defaultEncounterId = null,
        ?string $defaultOrderedAt = null
    ): array {
        $auth = VetClinicalAuthService::assertVeterinarian($db, $actorUserId, $actorEmployeeId, 'order diagnostic tests');
        if (!$auth['ok']) {
            return ['ok' => false, 'code' => 403, 'errors' => ['general' => (string)$auth['error']]];
        }

        if ($testsInput === []) {
            return ['ok' => false, 'code' => 422, 'errors' => ['tests' => 'Add at least one diagnostic test to order.']];
        }

        $normalized = [];
        $idx = 0;
        foreach ($testsInput as $row) {
            if (!is_array($row)) {
                continue;
            }
            $idx++;
            $testName = self::cleanNullableString($row['test_name'] ?? null, 200);
            if ($testName === null) {
                return ['ok' => false, 'code' => 422, 'errors' => ['test_name' => "Diagnostic test name is required for test #{$idx}."]];
            }

            $category = strtoupper(trim((string)($row['test_category'] ?? 'BLOOD_WORK')));
            if (!isset(VeterinarianClinicalService::DIAGNOSTIC_CATEGORIES[$category])) {
                $category = 'OTHER';
            }

            $location = strtoupper(trim((string)($row['testing_location'] ?? 'IN_HOUSE')));
            if (!in_array($location, self::TESTING_LOCATIONS, true)) {
                return ['ok' => false, 'code' => 422, 'errors' => ['testing_location' => "Invalid testing location for test #{$idx}."]];
            }

            $referralCode = $location === 'EXTERNAL_REFERRAL'
                ? self::cleanNullableString($row['referral_reference_code'] ?? null, 40)
                : null;
            $facilityName = $location === 'EXTERNAL_REFERRAL'
                ? self::cleanNullableString($row['facility_and_address'] ?? $row['suggested_facility_name'] ?? null, 200)
                : null;
            $facilityAddr = $location === 'EXTERNAL_REFERRAL'
                ? self::cleanNullableString($row['suggested_facility_address'] ?? null, 300)
                : null;
            if ($location === 'EXTERNAL_REFERRAL' && $facilityName === null) {
                return ['ok' => false, 'code' => 422, 'errors' => ['facility_and_address' => "Facility & Address is required for external referral test #{$idx}."]];
            }
            $prep = self::cleanNullableString($row['prep_instructions'] ?? null, 5000);

            $encounterId = isset($row['encounter_id']) && (int)$row['encounter_id'] > 0
                ? (int)$row['encounter_id']
                : ($defaultEncounterId !== null && $defaultEncounterId > 0 ? $defaultEncounterId : null);

            $orderedAtUtc = self::normalizeUtcTimestamp(
                isset($row['ordered_at']) ? (string)$row['ordered_at'] : $defaultOrderedAt,
                VetClinicalSettingsService::utcNow()
            );
            if ($orderedAtUtc === null) {
                return ['ok' => false, 'code' => 422, 'errors' => ['ordered_at' => "Invalid UTC timestamp for test #{$idx}."]];
            }

            $normalized[] = [
                'test_name' => $testName,
                'test_category' => $category,
                'testing_location' => $location,
                'referral_reference_code' => $referralCode,
                'suggested_facility_name' => $facilityName,
                'suggested_facility_address' => $facilityAddr,
                'prep_instructions' => $prep,
                'encounter_id' => $encounterId,
                'ordered_at' => $orderedAtUtc,
            ];
        }

        if ($normalized === []) {
            return ['ok' => false, 'code' => 422, 'errors' => ['tests' => 'Add at least one diagnostic test to order.']];
        }

        $db->beginTransaction();
        try {
            $record = self::loadRecordForUpdate($db, $recordId);
            if (!$record) {
                $db->rollBack();
                return ['ok' => false, 'code' => 404, 'errors' => ['general' => 'Medical record not found.']];
            }
            if (!in_array((string)$record['record_status'], self::OPEN_RECORD_STATUSES, true)) {
                $db->rollBack();
                return ['ok' => false, 'code' => 422, 'errors' => ['general' => 'Diagnostic tests can only be ordered on open consultations.']];
            }

            $eStmt = $db->prepare("SELECT 1 FROM clinical_encounter WHERE encounter_id = ? AND medical_record_id = ? AND business_unit_id = ? LIMIT 1");
            $grpStmt = $db->prepare(
                "SELECT testing_location, suggested_facility_name, suggested_facility_address, prep_instructions
                 FROM medical_diagnostic_test
                 WHERE medical_record_id = ? AND business_unit_id = ? AND referral_reference_code = ?
                 LIMIT 1"
            );
            $ins = $db->prepare(
                "INSERT INTO medical_diagnostic_test (
                    medical_record_id, encounter_id, business_unit_id, pet_id,
                    test_name, test_category, referral_reference_code, testing_location,
                    suggested_facility_name, suggested_facility_address, prep_instructions,
                    status, ordered_by_employee_id, ordered_at
                ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'PENDING', ?, ?)"
            );

            $seenReferralGroups = [];
            $createdIds = [];

            foreach ($normalized as $item) {
                if (!self::isOnOrAfterFloor($item['ordered_at'], (string)$record['encounter_started_at'])) {
                    $db->rollBack();
                    return ['ok' => false, 'code' => 422, 'errors' => ['ordered_at' => 'Diagnostic order timestamp cannot predate consultation start time.']];
                }

                if ($item['encounter_id'] !== null) {
                    $eStmt->execute([$item['encounter_id'], $recordId, self::UNIT_ID]);
                    if ($eStmt->fetchColumn() === false) {
                        $db->rollBack();
                        return ['ok' => false, 'code' => 422, 'errors' => ['encounter_id' => 'Linked encounter does not belong to this consultation.']];
                    }
                }

                $refCode = $item['referral_reference_code'];
                if ($refCode !== null) {
                    if (!isset($seenReferralGroups[$refCode])) {
                        $grpStmt->execute([$recordId, self::UNIT_ID, $refCode]);
                        $existing = $grpStmt->fetch();
                        if ($existing) {
                            $seenReferralGroups[$refCode] = [
                                'testing_location' => (string)$existing['testing_location'],
                                'suggested_facility_name' => $existing['suggested_facility_name'] ?? null,
                                'suggested_facility_address' => $existing['suggested_facility_address'] ?? null,
                                'prep_instructions' => $existing['prep_instructions'] ?? null,
                            ];
                        } else {
                            $seenReferralGroups[$refCode] = [
                                'testing_location' => $item['testing_location'],
                                'suggested_facility_name' => $item['suggested_facility_name'],
                                'suggested_facility_address' => $item['suggested_facility_address'],
                                'prep_instructions' => $item['prep_instructions'],
                            ];
                        }
                    }

                    $ref = $seenReferralGroups[$refCode];
                    $mismatch = $ref['testing_location'] !== $item['testing_location']
                        || $ref['suggested_facility_name'] !== $item['suggested_facility_name']
                        || $ref['suggested_facility_address'] !== $item['suggested_facility_address']
                        || $ref['prep_instructions'] !== $item['prep_instructions'];
                    if ($mismatch) {
                        $db->rollBack();
                        return [
                            'ok' => false,
                            'code' => 422,
                            'errors' => ['referral_reference_code' => "Referral group '{$refCode}' must have identical testing location, facility name, facility address, and prep instructions across all grouped tests."],
                        ];
                    }
                }

                $ins->execute([
                    $recordId,
                    $item['encounter_id'],
                    self::UNIT_ID,
                    (int)$record['pet_id'],
                    $item['test_name'],
                    $item['test_category'],
                    $refCode,
                    $item['testing_location'],
                    $item['suggested_facility_name'],
                    $item['suggested_facility_address'],
                    $item['prep_instructions'],
                    $auth['employee_id'],
                    $item['ordered_at'],
                ]);
                $testId = (int)$db->lastInsertId();
                $createdIds[] = $testId;

                Audit::record(
                    $db,
                    'vetclinic.diagnostic.ordered',
                    "Ordered diagnostic test '{$item['test_name']}' ({$item['testing_location']}) on {$record['record_number']}.",
                    self::UNIT_ID,
                    $actorUserId,
                    $auth['employee_id'],
                    null,
                    'PENDING',
                    'medical_diagnostic_test',
                    $testId
                );
            }

            self::maybePromoteAttendingVeterinarian(
                $db,
                $recordId,
                $actorUserId,
                $auth['employee_id'],
                'Section 05 (Diagnostic Orders)'
            );

            $db->commit();
            return [
                'ok' => true,
                'code' => 201,
                'diagnostic_test_ids' => $createdIds,
                'diagnostic_test_id' => $createdIds[0] ?? null,
            ];
        } catch (Throwable $e) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            return ['ok' => false, 'code' => 500, 'errors' => ['general' => 'Failed to order diagnostic tests: ' . $e->getMessage()]];
        }
    }

    /**
     * Upload a diagnostic report file (version 1 of a new series) and link it to one or more
     * medical_diagnostic_test rows in the same consultation. Moves linked PENDING/IN_PROGRESS
     * tests to RESULTS_SUBMITTED.
     *
     * @param int[] $testIds
     * @return array{ok:bool, code:int, errors?:array<string,string>, report_file_id?:int, report_series_key?:string}
     */
    public static function uploadDiagnosticReport(
        PDO $db,
        int $recordId,
        array $testIds,
        array $filePayload,
        array $meta,
        int $actorUserId,
        ?int $actorEmployeeId,
        ?DiagnosticReportStorageService $storage = null
    ): array {
        $auth = VetClinicalAuthService::assertReportUploader($db, $actorUserId, $actorEmployeeId);
        if (!$auth['ok']) {
            return ['ok' => false, 'code' => 403, 'errors' => ['general' => (string)$auth['error']]];
        }

        $cleanTestIds = array_values(array_unique(array_filter(array_map('intval', $testIds), fn(int $id): bool => $id > 0)));
        if ($cleanTestIds === []) {
            return ['ok' => false, 'code' => 422, 'errors' => ['test_ids' => 'Select at least one diagnostic test to link with this report file.']];
        }

        $nowUtc = self::normalizeUtcTimestamp(
            isset($meta['uploaded_at']) ? (string)$meta['uploaded_at'] : null,
            VetClinicalSettingsService::utcNow()
        );
        if ($nowUtc === null) {
            return ['ok' => false, 'code' => 422, 'errors' => ['uploaded_at' => 'Invalid UTC timestamp for upload.']];
        }

        $seriesKey = self::cleanNullableString($meta['report_series_key'] ?? null, 64) ?? ('series_' . bin2hex(random_bytes(8)));
        $reportedDate = trim((string)($meta['result_reported_date'] ?? ''));
        if ($reportedDate !== '' && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $reportedDate)) {
            return ['ok' => false, 'code' => 422, 'errors' => ['result_reported_date' => 'Result reported date must be YYYY-MM-DD.']];
        }
        $reportedDate = $reportedDate !== '' ? $reportedDate : null;
        $extFacility = self::cleanNullableString($meta['external_facility_name'] ?? null, 200);

        $storage ??= new DiagnosticReportStorageService();

        $db->beginTransaction();
        try {
            $record = self::loadRecordForUpdate($db, $recordId);
            if (!$record) {
                $db->rollBack();
                return ['ok' => false, 'code' => 404, 'errors' => ['general' => 'Medical record not found.']];
            }
            if (in_array((string)$record['record_status'], self::SIGNED_RECORD_STATUSES, true)) {
                $db->rollBack();
                return ['ok' => false, 'code' => 409, 'errors' => ['general' => 'Diagnostic reports cannot be uploaded after the consultation is finalized.']];
            }
            if ((string)$record['record_status'] === 'CLOSED_INCOMPLETE') {
                $db->rollBack();
                return ['ok' => false, 'code' => 422, 'errors' => ['general' => 'Reopen the CLOSED_INCOMPLETE consultation before uploading diagnostic reports.']];
            }
            if (!self::isOnOrAfterFloor($nowUtc, (string)$record['encounter_started_at'])) {
                $db->rollBack();
                return ['ok' => false, 'code' => 422, 'errors' => ['uploaded_at' => 'Upload timestamp cannot predate consultation start time.']];
            }

            // Verify all target tests belong to this exact medical_record_id and Unit 2
            $ph = implode(', ', array_fill(0, count($cleanTestIds), '?'));
            $tStmt = $db->prepare(
                "SELECT diagnostic_test_id, status, testing_location
                 FROM medical_diagnostic_test
                 WHERE medical_record_id = ? AND business_unit_id = ? AND diagnostic_test_id IN ({$ph})
                 FOR UPDATE"
            );
            $tStmt->execute(array_merge([$recordId, self::UNIT_ID], $cleanTestIds));
            $foundTests = $tStmt->fetchAll();
            if (count($foundTests) !== count($cleanTestIds)) {
                $db->rollBack();
                return ['ok' => false, 'code' => 422, 'errors' => ['test_ids' => 'All linked diagnostic tests must belong to this consultation.']];
            }

            // Smart default: if Lab / Facility Name left blank and all linked tests are IN_HOUSE, default to 'In-House'
            if ($extFacility === null) {
                $allInHouse = true;
                foreach ($foundTests as $ft) {
                    if (strtoupper((string)($ft['testing_location'] ?? 'IN_HOUSE')) !== 'IN_HOUSE') {
                        $allInHouse = false;
                        break;
                    }
                }
                if ($allInHouse) {
                    $extFacility = 'In-House';
                }
            }

            $stored = $storage->store($recordId, $filePayload);
            if (!$stored['ok']) {
                $db->rollBack();
                return ['ok' => false, 'code' => 422, 'errors' => ['file' => (string)$stored['error']]];
            }

            $ins = $db->prepare(
                "INSERT INTO diagnostic_report_file (
                    medical_record_id, business_unit_id, pet_id, report_series_key,
                    version_number, is_active, file_path, original_filename, mime_type,
                    file_size_bytes, external_facility_name, result_reported_date,
                    uploaded_by_employee_id, uploaded_by_user_id, uploaded_at
                ) VALUES (?, ?, ?, ?, 1, 1, ?, ?, ?, ?, ?, ?, ?, ?, ?)"
            );
            $ins->execute([
                $recordId,
                self::UNIT_ID,
                (int)$record['pet_id'],
                $seriesKey,
                $stored['file_path'],
                $stored['original_filename'],
                $stored['mime_type'],
                $stored['file_size_bytes'],
                $extFacility,
                $reportedDate,
                $auth['employee_id'],
                $actorUserId,
                $nowUtc,
            ]);
            $reportFileId = (int)$db->lastInsertId();

            $linkIns = $db->prepare(
                "INSERT INTO diagnostic_test_report_file (diagnostic_test_id, report_file_id, medical_record_id, business_unit_id, linked_at)
                 VALUES (?, ?, ?, ?, ?)"
            );
            $statusUpd = $db->prepare(
                "UPDATE medical_diagnostic_test
                 SET status = 'RESULTS_SUBMITTED',
                     result_recorded_by_employee_id = COALESCE(result_recorded_by_employee_id, ?),
                     result_recorded_at = COALESCE(result_recorded_at, ?)
                 WHERE diagnostic_test_id = ? AND medical_record_id = ? AND business_unit_id = ?
                   AND status IN ('PENDING','IN_PROGRESS')"
            );

            foreach ($cleanTestIds as $tid) {
                $linkIns->execute([$tid, $reportFileId, $recordId, self::UNIT_ID, $nowUtc]);
                $statusUpd->execute([$auth['employee_id'], $nowUtc, $tid, $recordId, self::UNIT_ID]);
            }

            self::maybePromoteAttendingVeterinarian(
                $db,
                $recordId,
                $actorUserId,
                $auth['employee_id'],
                'Section 05 (Diagnostic Report Upload)'
            );

            Audit::record(
                $db,
                'vetclinic.diagnostic.report_uploaded',
                "Uploaded report '{$stored['original_filename']}' (series {$seriesKey} v1) linked to " . count($cleanTestIds) . " test(s) on {$record['record_number']}.",
                self::UNIT_ID,
                $actorUserId,
                $auth['employee_id'],
                null,
                'RESULTS_SUBMITTED',
                'diagnostic_report_file',
                $reportFileId
            );

            $db->commit();
            return [
                'ok' => true,
                'code' => 201,
                'report_file_id' => $reportFileId,
                'report_series_key' => $seriesKey,
                'version_number' => 1,
            ];
        } catch (Throwable $e) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            return ['ok' => false, 'code' => 500, 'errors' => ['general' => 'Failed to upload diagnostic report: ' . $e->getMessage()]];
        }
    }

    /**
     * Supersede an active diagnostic_report_file with a new version in the same report_series_key.
     * Preserves the old file on disk and all historical diagnostic_test_report_file links intact.
     * Enforces exactly one active version per (medical_record_id, report_series_key) transactionally.
     *
     * @param int[] $targetTestIds
     * @return array{ok:bool, code:int, errors?:array<string,string>, report_file_id?:int, version_number?:int}
     */
    public static function supersedeDiagnosticReport(
        PDO $db,
        int $existingReportFileId,
        array $targetTestIds,
        array $filePayload,
        string $supersededReason,
        array $meta,
        int $actorUserId,
        ?int $actorEmployeeId,
        ?DiagnosticReportStorageService $storage = null
    ): array {
        $auth = VetClinicalAuthService::assertReportUploader($db, $actorUserId, $actorEmployeeId);
        if (!$auth['ok']) {
            return ['ok' => false, 'code' => 403, 'errors' => ['general' => (string)$auth['error']]];
        }

        $supersededReason = trim($supersededReason);
        if ($supersededReason === '') {
            return ['ok' => false, 'code' => 422, 'errors' => ['superseded_reason' => 'A reason is required when replacing a diagnostic report file.']];
        }

        $nowUtc = self::normalizeUtcTimestamp(
            isset($meta['uploaded_at']) ? (string)$meta['uploaded_at'] : null,
            VetClinicalSettingsService::utcNow()
        );
        if ($nowUtc === null) {
            return ['ok' => false, 'code' => 422, 'errors' => ['uploaded_at' => 'Invalid UTC timestamp.']];
        }

        $reportedDate = trim((string)($meta['result_reported_date'] ?? ''));
        if ($reportedDate !== '' && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $reportedDate)) {
            return ['ok' => false, 'code' => 422, 'errors' => ['result_reported_date' => 'Result reported date must be YYYY-MM-DD.']];
        }
        $reportedDate = $reportedDate !== '' ? $reportedDate : null;
        $extFacility = self::cleanNullableString($meta['external_facility_name'] ?? null, 200);

        $storage ??= new DiagnosticReportStorageService();

        $db->beginTransaction();
        try {
            $oldStmt = $db->prepare(
                "SELECT drf.*, mr.record_status, mr.encounter_started_at AS record_floor_utc, mr.record_number
                 FROM diagnostic_report_file drf
                 JOIN medical_record mr
                   ON mr.medical_record_id = drf.medical_record_id
                  AND mr.business_unit_id = drf.business_unit_id
                 WHERE drf.report_file_id = ? AND drf.business_unit_id = ?
                 LIMIT 1
                 FOR UPDATE"
            );
            $oldStmt->execute([$existingReportFileId, self::UNIT_ID]);
            $oldFile = $oldStmt->fetch();
            if (!$oldFile) {
                $db->rollBack();
                return ['ok' => false, 'code' => 404, 'errors' => ['general' => 'Existing diagnostic report file not found.']];
            }
            if ((int)$oldFile['is_active'] !== 1) {
                $db->rollBack();
                return ['ok' => false, 'code' => 422, 'errors' => ['general' => 'Only the currently active report version can be superseded.']];
            }
            if (in_array((string)$oldFile['record_status'], self::SIGNED_RECORD_STATUSES, true)) {
                $db->rollBack();
                return ['ok' => false, 'code' => 409, 'errors' => ['general' => 'Diagnostic reports cannot be superseded after the consultation is finalized.']];
            }
            if ((string)$oldFile['record_status'] === 'CLOSED_INCOMPLETE') {
                $db->rollBack();
                return ['ok' => false, 'code' => 422, 'errors' => ['general' => 'Reopen the CLOSED_INCOMPLETE consultation before superseding diagnostic reports.']];
            }
            if (!self::isOnOrAfterFloor($nowUtc, (string)$oldFile['record_floor_utc'])) {
                $db->rollBack();
                return ['ok' => false, 'code' => 422, 'errors' => ['uploaded_at' => 'Replacement timestamp cannot predate consultation start time.']];
            }

            $recordId = (int)$oldFile['medical_record_id'];
            $seriesKey = (string)$oldFile['report_series_key'];

            // Lock entire series for this medical_record_id to guarantee MAX(version_number)+1 and single active row
            $seriesStmt = $db->prepare(
                "SELECT report_file_id, version_number, is_active
                 FROM diagnostic_report_file
                 WHERE medical_record_id = ? AND business_unit_id = ? AND report_series_key = ?
                 FOR UPDATE"
            );
            $seriesStmt->execute([$recordId, self::UNIT_ID, $seriesKey]);
            $seriesRows = $seriesStmt->fetchAll();
            $maxVer = 0;
            foreach ($seriesRows as $sr) {
                $maxVer = max($maxVer, (int)$sr['version_number']);
            }
            $nextVer = $maxVer + 1;

            // Default to the old file's linked tests if caller omitted targetTestIds
            $cleanTestIds = array_values(array_unique(array_filter(array_map('intval', $targetTestIds), fn(int $id): bool => $id > 0)));
            if ($cleanTestIds === []) {
                $lStmt = $db->prepare(
                    "SELECT diagnostic_test_id FROM diagnostic_test_report_file
                     WHERE report_file_id = ? AND medical_record_id = ? AND business_unit_id = ?"
                );
                $lStmt->execute([$existingReportFileId, $recordId, self::UNIT_ID]);
                $cleanTestIds = array_map('intval', $lStmt->fetchAll(PDO::FETCH_COLUMN));
            }
            if ($cleanTestIds === []) {
                $db->rollBack();
                return ['ok' => false, 'code' => 422, 'errors' => ['test_ids' => 'At least one diagnostic test must be linked to the replacement report.']];
            }

            $ph = implode(', ', array_fill(0, count($cleanTestIds), '?'));
            $tStmt = $db->prepare(
                "SELECT diagnostic_test_id FROM medical_diagnostic_test
                 WHERE medical_record_id = ? AND business_unit_id = ? AND diagnostic_test_id IN ({$ph})"
            );
            $tStmt->execute(array_merge([$recordId, self::UNIT_ID], $cleanTestIds));
            if (count($tStmt->fetchAll()) !== count($cleanTestIds)) {
                $db->rollBack();
                return ['ok' => false, 'code' => 422, 'errors' => ['test_ids' => 'All linked diagnostic tests must belong to this consultation.']];
            }

            $stored = $storage->store($recordId, $filePayload);
            if (!$stored['ok']) {
                $db->rollBack();
                return ['ok' => false, 'code' => 422, 'errors' => ['file' => (string)$stored['error']]];
            }

            // 1. Insert new active version
            $ins = $db->prepare(
                "INSERT INTO diagnostic_report_file (
                    medical_record_id, business_unit_id, pet_id, report_series_key,
                    version_number, is_active, file_path, original_filename, mime_type,
                    file_size_bytes, external_facility_name, result_reported_date,
                    uploaded_by_employee_id, uploaded_by_user_id, uploaded_at
                ) VALUES (?, ?, ?, ?, ?, 1, ?, ?, ?, ?, ?, ?, ?, ?, ?)"
            );
            $ins->execute([
                $recordId,
                self::UNIT_ID,
                (int)$oldFile['pet_id'],
                $seriesKey,
                $nextVer,
                $stored['file_path'],
                $stored['original_filename'],
                $stored['mime_type'],
                $stored['file_size_bytes'],
                $extFacility ?? $oldFile['external_facility_name'],
                $reportedDate ?? $oldFile['result_reported_date'],
                $auth['employee_id'],
                $actorUserId,
                $nowUtc,
            ]);
            $newFileId = (int)$db->lastInsertId();

            // 2. Mark prior active row(s) in this series inactive & point superseded_by_file_id to new version
            $db->prepare(
                "UPDATE diagnostic_report_file
                 SET is_active = 0,
                     superseded_by_file_id = ?,
                     superseded_reason = ?
                 WHERE medical_record_id = ? AND business_unit_id = ? AND report_series_key = ?
                   AND report_file_id <> ? AND is_active = 1"
            )->execute([$newFileId, mb_substr($supersededReason, 0, 500), $recordId, self::UNIT_ID, $seriesKey, $newFileId]);

            // 3. Preserve historical diagnostic_test_report_file rows intact; link new version to target tests
            $linkIns = $db->prepare(
                "INSERT INTO diagnostic_test_report_file (diagnostic_test_id, report_file_id, medical_record_id, business_unit_id, linked_at)
                 VALUES (?, ?, ?, ?, ?)"
            );
            foreach ($cleanTestIds as $tid) {
                $linkIns->execute([$tid, $newFileId, $recordId, self::UNIT_ID, $nowUtc]);
            }

            self::maybePromoteAttendingVeterinarian(
                $db,
                $recordId,
                $actorUserId,
                $auth['employee_id'],
                'Section 05 (Diagnostic Report Supersede)'
            );

            Audit::record(
                $db,
                'vetclinic.diagnostic.report_superseded',
                "Superseded report #{$existingReportFileId} with #{$newFileId} (series {$seriesKey} v{$nextVer}) on {$oldFile['record_number']}: {$supersededReason}",
                self::UNIT_ID,
                $actorUserId,
                $auth['employee_id'],
                (string)$existingReportFileId,
                (string)$newFileId,
                'diagnostic_report_file',
                $newFileId
            );

            $db->commit();
            return [
                'ok' => true,
                'code' => 201,
                'report_file_id' => $newFileId,
                'report_series_key' => $seriesKey,
                'version_number' => $nextVer,
            ];
        } catch (Throwable $e) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            return ['ok' => false, 'code' => 500, 'errors' => ['general' => 'Failed to supersede diagnostic report: ' . $e->getMessage()]];
        }
    }

    /**
     * Veterinarian interprets a diagnostic test independently (sets status = 'COMPLETED').
     * Works remotely regardless of appointment status or unpaid invoice balance.
     *
     * @return array{ok:bool, code:int, errors?:array<string,string>}
     */
    public static function interpretDiagnosticTest(
        PDO $db,
        int $testId,
        array $input,
        int $actorUserId,
        ?int $actorEmployeeId
    ): array {
        $auth = VetClinicalAuthService::assertVeterinarian($db, $actorUserId, $actorEmployeeId, 'interpret diagnostic test results');
        if (!$auth['ok']) {
            return ['ok' => false, 'code' => 403, 'errors' => ['general' => (string)$auth['error']]];
        }

        $interpretation = self::cleanNullableString($input['clinical_interpretation'] ?? null, 10000);
        if ($interpretation === null) {
            return ['ok' => false, 'code' => 422, 'errors' => ['clinical_interpretation' => 'Clinical interpretation is required to complete a diagnostic test.']];
        }

        $nowUtc = self::normalizeUtcTimestamp(
            isset($input['reviewed_at']) ? (string)$input['reviewed_at'] : null,
            VetClinicalSettingsService::utcNow()
        );
        if ($nowUtc === null) {
            return ['ok' => false, 'code' => 422, 'errors' => ['reviewed_at' => 'Invalid UTC timestamp.']];
        }

        $db->beginTransaction();
        try {
            $stmt = $db->prepare(
                "SELECT mdt.*, mr.record_status, mr.encounter_started_at AS record_floor_utc, mr.record_number
                 FROM medical_diagnostic_test mdt
                 JOIN medical_record mr
                   ON mr.medical_record_id = mdt.medical_record_id
                  AND mr.business_unit_id = mdt.business_unit_id
                 WHERE mdt.diagnostic_test_id = ? AND mdt.business_unit_id = ?
                 LIMIT 1
                 FOR UPDATE"
            );
            $stmt->execute([$testId, self::UNIT_ID]);
            $test = $stmt->fetch();
            if (!$test) {
                $db->rollBack();
                return ['ok' => false, 'code' => 404, 'errors' => ['general' => 'Diagnostic test not found.']];
            }
            if ((string)$test['status'] === 'CANCELLED') {
                $db->rollBack();
                return ['ok' => false, 'code' => 422, 'errors' => ['general' => 'Cancelled diagnostic tests cannot be interpreted.']];
            }
            if (in_array((string)$test['record_status'], self::SIGNED_RECORD_STATUSES, true)) {
                $db->rollBack();
                return ['ok' => false, 'code' => 409, 'errors' => ['general' => 'Diagnostic interpretations cannot be modified after the consultation is finalized.']];
            }
            if ((string)$test['record_status'] === 'CLOSED_INCOMPLETE') {
                $db->rollBack();
                return ['ok' => false, 'code' => 422, 'errors' => ['general' => 'Reopen the CLOSED_INCOMPLETE consultation before interpreting diagnostic results.']];
            }
            if (!self::isOnOrAfterFloor($nowUtc, (string)$test['record_floor_utc'])) {
                $db->rollBack();
                return ['ok' => false, 'code' => 422, 'errors' => ['reviewed_at' => 'Interpretation timestamp cannot predate consultation start time.']];
            }

            $resultSummary = array_key_exists('result_summary', $input)
                ? self::cleanNullableString($input['result_summary'], 5000)
                : $test['result_summary'];
            $refRange = array_key_exists('reference_range', $input)
                ? self::cleanNullableString($input['reference_range'], 255)
                : $test['reference_range'];
            $isAbnormal = array_key_exists('is_abnormal', $input)
                ? (!empty($input['is_abnormal']) ? 1 : 0)
                : (int)$test['is_abnormal'];

            $db->prepare(
                "UPDATE medical_diagnostic_test
                 SET status = 'COMPLETED',
                     result_summary = ?,
                     reference_range = ?,
                     clinical_interpretation = ?,
                     is_abnormal = ?,
                     result_recorded_by_employee_id = COALESCE(result_recorded_by_employee_id, ?),
                     result_recorded_at = COALESCE(result_recorded_at, ?),
                     reviewed_by_employee_id = ?,
                     reviewed_at = ?
                 WHERE diagnostic_test_id = ? AND business_unit_id = ?"
            )->execute([
                $resultSummary,
                $refRange,
                $interpretation,
                $isAbnormal,
                $auth['employee_id'],
                $nowUtc,
                $auth['employee_id'],
                $nowUtc,
                $testId,
                self::UNIT_ID,
            ]);

            self::maybePromoteAttendingVeterinarian(
                $db,
                (int)$test['medical_record_id'],
                $actorUserId,
                $auth['employee_id'],
                'Section 05 (Diagnostic Interpretation)'
            );

            Audit::record(
                $db,
                'vetclinic.diagnostic.interpreted',
                "Veterinarian interpreted diagnostic test '{$test['test_name']}' (#{$testId}) on {$test['record_number']}.",
                self::UNIT_ID,
                $actorUserId,
                $auth['employee_id'],
                (string)$test['status'],
                'COMPLETED',
                'medical_diagnostic_test',
                $testId
            );

            $db->commit();
            return ['ok' => true, 'code' => 200];
        } catch (Throwable $e) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            return ['ok' => false, 'code' => 500, 'errors' => ['general' => 'Failed to interpret diagnostic test: ' . $e->getMessage()]];
        }
    }

    /**
     * Cancel an ordered diagnostic test (Veterinarian-only).
     * Allowed strictly while the consultation is open and zero report files are attached.
     *
     * @return array{ok:bool, code:int, errors?:array<string,string>}
     */
    public static function cancelDiagnosticTest(
        PDO $db,
        int $testId,
        int $actorUserId,
        ?int $actorEmployeeId
    ): array {
        $auth = VetClinicalAuthService::assertVeterinarian($db, $actorUserId, $actorEmployeeId, 'cancel an ordered diagnostic test');
        if (!$auth['ok']) {
            return ['ok' => false, 'code' => 403, 'errors' => ['general' => (string)$auth['error']]];
        }

        $db->beginTransaction();
        try {
            $stmt = $db->prepare(
                "SELECT mdt.*, mr.record_status, mr.record_number
                 FROM medical_diagnostic_test mdt
                 JOIN medical_record mr
                   ON mr.medical_record_id = mdt.medical_record_id
                  AND mr.business_unit_id = mdt.business_unit_id
                 WHERE mdt.diagnostic_test_id = ? AND mdt.business_unit_id = ?
                 LIMIT 1
                 FOR UPDATE"
            );
            $stmt->execute([$testId, self::UNIT_ID]);
            $test = $stmt->fetch();
            if (!$test) {
                $db->rollBack();
                return ['ok' => false, 'code' => 404, 'errors' => ['general' => 'Diagnostic test not found.']];
            }
            if (!in_array((string)$test['record_status'], self::OPEN_RECORD_STATUSES, true)) {
                $db->rollBack();
                return ['ok' => false, 'code' => 409, 'errors' => ['general' => 'Diagnostic orders cannot be cancelled after the consultation is finalized or closed.']];
            }
            if ((string)$test['status'] === 'CANCELLED') {
                $db->rollBack();
                return ['ok' => false, 'code' => 422, 'errors' => ['general' => 'This diagnostic test order is already cancelled.']];
            }

            $linkStmt = $db->prepare(
                "SELECT COUNT(*) FROM diagnostic_test_report_file
                 WHERE diagnostic_test_id = ? AND medical_record_id = ? AND business_unit_id = ?"
            );
            $linkStmt->execute([$testId, (int)$test['medical_record_id'], self::UNIT_ID]);
            if ((int)$linkStmt->fetchColumn() > 0) {
                $db->rollBack();
                return ['ok' => false, 'code' => 422, 'errors' => ['general' => 'Cannot cancel a diagnostic test that already has an uploaded report file.']];
            }

            $oldStatus = (string)$test['status'];
            $db->prepare(
                "UPDATE medical_diagnostic_test
                 SET status = 'CANCELLED'
                 WHERE diagnostic_test_id = ? AND business_unit_id = ?"
            )->execute([$testId, self::UNIT_ID]);

            Audit::record(
                $db,
                'vetclinic.diagnostic.cancelled',
                "Cancelled diagnostic test order '{$test['test_name']}' (#{$testId}) on {$test['record_number']}.",
                self::UNIT_ID,
                $actorUserId,
                $auth['employee_id'],
                $oldStatus,
                'CANCELLED',
                'medical_diagnostic_test',
                $testId
            );

            $db->commit();
            return ['ok' => true, 'code' => 200];
        } catch (Throwable $e) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            return ['ok' => false, 'code' => 500, 'errors' => ['general' => 'Failed to cancel diagnostic test: ' . $e->getMessage()]];
        }
    }

    /**
     * Toggle the optional lightweight `is_abnormal` flag on a diagnostic test with an uploaded report.
     * Strictly Veterinarian-only and non-blocking.
     *
     * @return array{ok:bool, code:int, is_abnormal?:int, errors?:array<string,string>}
     */
    public static function toggleDiagnosticAbnormal(
        PDO $db,
        int $testId,
        ?int $explicitFlag,
        int $actorUserId,
        ?int $actorEmployeeId
    ): array {
        $auth = VetClinicalAuthService::assertVeterinarian($db, $actorUserId, $actorEmployeeId, 'flag a diagnostic test as abnormal');
        if (!$auth['ok']) {
            return ['ok' => false, 'code' => 403, 'errors' => ['general' => (string)$auth['error']]];
        }

        $db->beginTransaction();
        try {
            $stmt = $db->prepare(
                "SELECT mdt.*, mr.record_status, mr.record_number
                 FROM medical_diagnostic_test mdt
                 JOIN medical_record mr
                   ON mr.medical_record_id = mdt.medical_record_id
                  AND mr.business_unit_id = mdt.business_unit_id
                 WHERE mdt.diagnostic_test_id = ? AND mdt.business_unit_id = ?
                 LIMIT 1
                 FOR UPDATE"
            );
            $stmt->execute([$testId, self::UNIT_ID]);
            $test = $stmt->fetch();
            if (!$test) {
                $db->rollBack();
                return ['ok' => false, 'code' => 404, 'errors' => ['general' => 'Diagnostic test not found.']];
            }
            if (!in_array((string)$test['record_status'], self::OPEN_RECORD_STATUSES, true)) {
                $db->rollBack();
                return ['ok' => false, 'code' => 409, 'errors' => ['general' => 'Diagnostic flags cannot be changed after the consultation is finalized or closed.']];
            }
            if ((string)$test['status'] === 'CANCELLED') {
                $db->rollBack();
                return ['ok' => false, 'code' => 422, 'errors' => ['general' => 'Cancelled diagnostic tests cannot be flagged.']];
            }

            $linkStmt = $db->prepare(
                "SELECT COUNT(*) FROM diagnostic_test_report_file
                 WHERE diagnostic_test_id = ? AND medical_record_id = ? AND business_unit_id = ?"
            );
            $linkStmt->execute([$testId, (int)$test['medical_record_id'], self::UNIT_ID]);
            if ((int)$linkStmt->fetchColumn() === 0) {
                $db->rollBack();
                return ['ok' => false, 'code' => 422, 'errors' => ['general' => 'Upload a diagnostic report before flagging abnormal results.']];
            }

            $oldFlag = (int)($test['is_abnormal'] ?? 0);
            $newFlag = $explicitFlag !== null ? ($explicitFlag ? 1 : 0) : ($oldFlag === 1 ? 0 : 1);

            $db->prepare(
                "UPDATE medical_diagnostic_test
                 SET is_abnormal = ?
                 WHERE diagnostic_test_id = ? AND business_unit_id = ?"
            )->execute([$newFlag, $testId, self::UNIT_ID]);

            Audit::record(
                $db,
                'vetclinic.diagnostic.abnormal_toggled',
                ($newFlag === 1 ? 'Flagged' : 'Cleared abnormal flag on') . " diagnostic test '{$test['test_name']}' (#{$testId}) on {$test['record_number']}.",
                self::UNIT_ID,
                $actorUserId,
                $auth['employee_id'],
                (string)$oldFlag,
                (string)$newFlag,
                'medical_diagnostic_test',
                $testId
            );

            $db->commit();
            return ['ok' => true, 'code' => 200, 'is_abnormal' => $newFlag];
        } catch (Throwable $e) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            return ['ok' => false, 'code' => 500, 'errors' => ['general' => 'Failed to update abnormal flag: ' . $e->getMessage()]];
        }
    }

    // =========================================================================
    // D. Section 06 — Discharge Instructions, Prescriptions & Collection
    // =========================================================================

    /**
     * Save consultation-level discharge instructions on medical_record (Veterinarian only).
     * Independent of appointment status and invoice payment.
     *
     * @return array{ok:bool, code:int, errors?:array<string,string>}
     */
    public static function saveDischargeInstructions(
        PDO $db,
        int $recordId,
        array $input,
        int $actorUserId,
        ?int $actorEmployeeId
    ): array {
        $auth = VetClinicalAuthService::assertVeterinarian($db, $actorUserId, $actorEmployeeId, 'issue discharge instructions');
        if (!$auth['ok']) {
            return ['ok' => false, 'code' => 403, 'errors' => ['general' => (string)$auth['error']]];
        }

        $followUpDate = trim((string)($input['recommended_follow_up_date'] ?? ''));
        if ($followUpDate !== '' && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $followUpDate)) {
            return ['ok' => false, 'code' => 422, 'errors' => ['recommended_follow_up_date' => 'Recommended follow-up date must be YYYY-MM-DD.']];
        }
        $followUpDate = $followUpDate !== '' ? $followUpDate : null;

        $issuedAtUtc = self::normalizeUtcTimestamp(
            isset($input['discharge_issued_at']) ? (string)$input['discharge_issued_at'] : null,
            VetClinicalSettingsService::utcNow()
        );
        if ($issuedAtUtc === null) {
            return ['ok' => false, 'code' => 422, 'errors' => ['discharge_issued_at' => 'Invalid UTC timestamp.']];
        }

        $db->beginTransaction();
        try {
            $record = self::loadRecordForUpdate($db, $recordId);
            if (!$record) {
                $db->rollBack();
                return ['ok' => false, 'code' => 404, 'errors' => ['general' => 'Medical record not found.']];
            }
            if (!in_array((string)$record['record_status'], self::OPEN_RECORD_STATUSES, true)) {
                $db->rollBack();
                return ['ok' => false, 'code' => 422, 'errors' => ['general' => 'Discharge instructions cannot be modified after the consultation is finalized or closed.']];
            }
            if (!empty($record['discharge_issued_at'])) {
                $db->rollBack();
                return ['ok' => false, 'code' => 409, 'errors' => ['general' => 'Section 06 (Discharge Instructions) is already completed and cannot be edited.']];
            }
            if (!self::isOnOrAfterFloor($issuedAtUtc, (string)$record['encounter_started_at'])) {
                $db->rollBack();
                return ['ok' => false, 'code' => 422, 'errors' => ['discharge_issued_at' => 'Discharge timestamp cannot predate consultation start time.']];
            }

            $db->prepare(
                "UPDATE medical_record
                 SET home_care_instructions = ?,
                     warning_signs = ?,
                     follow_up_instructions = ?,
                     recommended_follow_up_date = ?,
                     revisit_required = ?,
                     discharge_issued_by_employee_id = ?,
                     discharge_issued_at = ?,
                     updated_by_user_id = ?
                 WHERE medical_record_id = ? AND business_unit_id = ?"
            )->execute([
                self::cleanNullableString($input['home_care_instructions'] ?? null, 10000),
                self::cleanNullableString($input['warning_signs'] ?? null, 10000),
                self::cleanNullableString($input['follow_up_instructions'] ?? null, 10000),
                $followUpDate,
                !empty($input['revisit_required']) ? 1 : 0,
                $auth['employee_id'],
                $issuedAtUtc,
                $actorUserId,
                $recordId,
                self::UNIT_ID,
            ]);

            self::maybePromoteAttendingVeterinarian(
                $db,
                $recordId,
                $actorUserId,
                $auth['employee_id'],
                'Section 06 (Discharge Instructions)'
            );

            Audit::record(
                $db,
                'vetclinic.discharge.saved',
                "Issued Section 06 discharge instructions for {$record['record_number']}.",
                self::UNIT_ID,
                $actorUserId,
                $auth['employee_id'],
                null,
                $issuedAtUtc,
                'medical_record',
                $recordId
            );

            $db->commit();
            return ['ok' => true, 'code' => 200];
        } catch (Throwable $e) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            return ['ok' => false, 'code' => 500, 'errors' => ['general' => 'Failed to save discharge instructions: ' . $e->getMessage()]];
        }
    }

    /**
     * Issue a digital prescription (Veterinarian only; strictly decoupled from pharmacy sales/inventory).
     *
     * @return array{ok:bool, code:int, errors?:array<string,string>, prescription_id?:int, prescription_number?:string}
     */
    public static function issuePrescription(
        PDO $db,
        int $recordId,
        array $input,
        int $actorUserId,
        ?int $actorEmployeeId
    ): array {
        $auth = VetClinicalAuthService::assertVeterinarian($db, $actorUserId, $actorEmployeeId, 'issue digital prescriptions');
        if (!$auth['ok']) {
            return ['ok' => false, 'code' => 403, 'errors' => ['general' => (string)$auth['error']]];
        }

        $medName = self::cleanNullableString($input['medication_name'] ?? null, 200);
        $dosage = self::cleanNullableString($input['dosage'] ?? null, 120);
        $frequency = self::cleanNullableString($input['frequency'] ?? null, 120);
        $duration = self::cleanNullableString($input['duration'] ?? null, 120);
        $instructions = self::cleanNullableString($input['instructions'] ?? null, 5000);

        $errors = [];
        if ($medName === null) $errors['medication_name'] = 'Medication name is required.';
        if ($dosage === null) $errors['dosage'] = 'Dosage is required.';
        if ($frequency === null) $errors['frequency'] = 'Frequency is required.';
        if ($duration === null) $errors['duration'] = 'Duration is required.';
        if ($instructions === null) $errors['instructions'] = 'Administration instructions are required.';
        if ($errors !== []) {
            return ['ok' => false, 'code' => 422, 'errors' => $errors];
        }

        $isPickupOnly = !empty($input['is_clinic_pickup_only']) ? 1 : 0;
        $collectionStatus = strtoupper(trim((string)($input['collection_status'] ?? ($isPickupOnly ? 'PENDING_CLINIC_PICKUP' : 'EXTERNAL_OR_UNFULFILLED'))));
        if (!in_array($collectionStatus, self::COLLECTION_STATUSES, true)) {
            $collectionStatus = $isPickupOnly ? 'PENDING_CLINIC_PICKUP' : 'EXTERNAL_OR_UNFULFILLED';
        }
        $issuedAtUtc = self::normalizeUtcTimestamp(
            isset($input['issued_at']) ? (string)$input['issued_at'] : null,
            VetClinicalSettingsService::utcNow()
        );
        if ($issuedAtUtc === null) {
            return ['ok' => false, 'code' => 422, 'errors' => ['issued_at' => 'Invalid UTC timestamp.']];
        }

        $db->beginTransaction();
        try {
            $record = self::loadRecordForUpdate($db, $recordId);
            if (!$record) {
                $db->rollBack();
                return ['ok' => false, 'code' => 404, 'errors' => ['general' => 'Medical record not found.']];
            }
            if ((string)$record['record_status'] === 'CLOSED_INCOMPLETE') {
                $db->rollBack();
                return ['ok' => false, 'code' => 422, 'errors' => ['general' => 'Cannot issue prescriptions on a CLOSED_INCOMPLETE consultation.']];
            }
            if (in_array((string)$record['record_status'], self::SIGNED_RECORD_STATUSES, true)) {
                $db->rollBack();
                return ['ok' => false, 'code' => 409, 'errors' => ['general' => 'Prescriptions cannot be added after the consultation is finalized.']];
            }
            if (!self::isOnOrAfterFloor($issuedAtUtc, (string)$record['encounter_started_at'])) {
                $db->rollBack();
                return ['ok' => false, 'code' => 422, 'errors' => ['issued_at' => 'Prescription timestamp cannot predate consultation start time.']];
            }

            $tmpRx = 'RX-TMP-' . bin2hex(random_bytes(5));
            $refills = max(0, min(12, (int)($input['refills_allowed'] ?? 0)));
            $route = self::cleanNullableString($input['route'] ?? null, 60) ?? 'Oral (PO)';

            $ins = $db->prepare(
                "INSERT INTO medical_prescription (
                    prescription_number, medical_record_id, business_unit_id, pet_id, customer_id,
                    prescribed_by_employee_id, prescribed_by_user_id, medication_name, strength,
                    dosage, route, frequency, duration, quantity, refills_allowed,
                    is_clinic_pickup_only, instructions, rx_status, collection_status, issued_at
                ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'ACTIVE', ?, ?)"
            );
            $ins->execute([
                $tmpRx,
                $recordId,
                self::UNIT_ID,
                (int)$record['pet_id'],
                (int)$record['customer_id'],
                $auth['employee_id'],
                $actorUserId,
                $medName,
                self::cleanNullableString($input['strength'] ?? null, 80),
                $dosage,
                $route,
                $frequency,
                $duration,
                self::cleanNullableString($input['quantity'] ?? null, 80),
                $refills,
                $isPickupOnly,
                $instructions,
                $collectionStatus,
                $issuedAtUtc,
            ]);
            $rxId = (int)$db->lastInsertId();
            $rxNum = 'RX-' . str_pad((string)$rxId, 5, '0', STR_PAD_LEFT);
            $db->prepare("UPDATE medical_prescription SET prescription_number = ? WHERE prescription_id = ?")->execute([$rxNum, $rxId]);

            self::maybePromoteAttendingVeterinarian(
                $db,
                $recordId,
                $actorUserId,
                $auth['employee_id'],
                'Section 06 (Prescription Issued)'
            );

            Audit::record(
                $db,
                'vetclinic.prescription.issued',
                "Issued prescription {$rxNum} ({$medName}) on {$record['record_number']}.",
                self::UNIT_ID,
                $actorUserId,
                $auth['employee_id'],
                null,
                $collectionStatus,
                'medical_prescription',
                $rxId
            );

            $db->commit();
            return ['ok' => true, 'code' => 201, 'prescription_id' => $rxId, 'prescription_number' => $rxNum];
        } catch (Throwable $e) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            return ['ok' => false, 'code' => 500, 'errors' => ['general' => 'Failed to issue prescription: ' . $e->getMessage()]];
        }
    }

    /**
     * Update an existing digital prescription while the consultation is open (Veterinarian only).
     *
     * @return array{ok:bool, code:int, errors?:array<string,string>}
     */
    public static function updatePrescription(
        PDO $db,
        int $recordId,
        int $prescriptionId,
        array $input,
        int $actorUserId,
        ?int $actorEmployeeId
    ): array {
        $auth = VetClinicalAuthService::assertVeterinarian($db, $actorUserId, $actorEmployeeId, 'update digital prescriptions');
        if (!$auth['ok']) {
            return ['ok' => false, 'code' => 403, 'errors' => ['general' => (string)$auth['error']]];
        }

        $medName = self::cleanNullableString($input['medication_name'] ?? null, 200);
        $dosage = self::cleanNullableString($input['dosage'] ?? null, 120);
        $frequency = self::cleanNullableString($input['frequency'] ?? null, 120);
        $duration = self::cleanNullableString($input['duration'] ?? null, 120);
        $instructions = self::cleanNullableString($input['instructions'] ?? null, 5000);

        $errors = [];
        if ($medName === null) $errors['medication_name'] = 'Medication name is required.';
        if ($dosage === null) $errors['dosage'] = 'Dosage is required.';
        if ($frequency === null) $errors['frequency'] = 'Frequency is required.';
        if ($duration === null) $errors['duration'] = 'Duration is required.';
        if ($instructions === null) $errors['instructions'] = 'Special instructions are required.';
        if ($errors !== []) {
            return ['ok' => false, 'code' => 422, 'errors' => $errors];
        }

        $isPickupOnly = !empty($input['is_clinic_pickup_only']) ? 1 : 0;
        $route = self::cleanNullableString($input['route'] ?? null, 60) ?? 'Oral (PO)';
        $quantity = self::cleanNullableString($input['quantity'] ?? null, 80);

        $db->beginTransaction();
        try {
            $record = self::loadRecordForUpdate($db, $recordId);
            if (!$record) {
                $db->rollBack();
                return ['ok' => false, 'code' => 404, 'errors' => ['general' => 'Medical record not found.']];
            }
            if (in_array((string)$record['record_status'], self::SIGNED_RECORD_STATUSES, true)) {
                $db->rollBack();
                return ['ok' => false, 'code' => 409, 'errors' => ['general' => 'Prescriptions cannot be modified after the consultation is finalized.']];
            }
            if ((string)$record['record_status'] === 'CLOSED_INCOMPLETE') {
                $db->rollBack();
                return ['ok' => false, 'code' => 422, 'errors' => ['general' => 'Cannot modify prescriptions on a CLOSED_INCOMPLETE consultation.']];
            }

            $rxStmt = $db->prepare(
                "SELECT prescription_id, prescription_number, collection_status
                 FROM medical_prescription
                 WHERE prescription_id = ? AND medical_record_id = ? AND business_unit_id = ?
                 LIMIT 1
                 FOR UPDATE"
            );
            $rxStmt->execute([$prescriptionId, $recordId, self::UNIT_ID]);
            $existing = $rxStmt->fetch();
            if (!$existing) {
                $db->rollBack();
                return ['ok' => false, 'code' => 404, 'errors' => ['general' => 'Prescription not found for this consultation.']];
            }

            $nextCollection = (string)$existing['collection_status'];
            if ($nextCollection !== 'COLLECTED') {
                $nextCollection = $isPickupOnly ? 'PENDING_CLINIC_PICKUP' : 'EXTERNAL_OR_UNFULFILLED';
            }

            $db->prepare(
                "UPDATE medical_prescription
                 SET medication_name = ?,
                     dosage = ?,
                     route = ?,
                     frequency = ?,
                     duration = ?,
                     quantity = ?,
                     is_clinic_pickup_only = ?,
                     instructions = ?,
                     collection_status = ?
                 WHERE prescription_id = ? AND medical_record_id = ? AND business_unit_id = ?"
            )->execute([
                $medName,
                $dosage,
                $route,
                $frequency,
                $duration,
                $quantity,
                $isPickupOnly,
                $instructions,
                $nextCollection,
                $prescriptionId,
                $recordId,
                self::UNIT_ID,
            ]);

            self::maybePromoteAttendingVeterinarian(
                $db,
                $recordId,
                $actorUserId,
                $auth['employee_id'],
                'Section 06 (Prescription Updated)'
            );

            Audit::record(
                $db,
                'vetclinic.prescription.updated',
                "Updated prescription {$existing['prescription_number']} ({$medName}) on {$record['record_number']}.",
                self::UNIT_ID,
                $actorUserId,
                $auth['employee_id'],
                null,
                $nextCollection,
                'medical_prescription',
                $prescriptionId
            );

            $db->commit();
            return ['ok' => true, 'code' => 200];
        } catch (Throwable $e) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            return ['ok' => false, 'code' => 500, 'errors' => ['general' => 'Failed to update prescription: ' . $e->getMessage()]];
        }
    }

    /**
     * Delete an existing digital prescription while the consultation is open (Veterinarian only).
     *
     * @return array{ok:bool, code:int, errors?:array<string,string>}
     */
    public static function deletePrescription(
        PDO $db,
        int $recordId,
        int $prescriptionId,
        int $actorUserId,
        ?int $actorEmployeeId
    ): array {
        $auth = VetClinicalAuthService::assertVeterinarian($db, $actorUserId, $actorEmployeeId, 'delete digital prescriptions');
        if (!$auth['ok']) {
            return ['ok' => false, 'code' => 403, 'errors' => ['general' => (string)$auth['error']]];
        }

        $db->beginTransaction();
        try {
            $record = self::loadRecordForUpdate($db, $recordId);
            if (!$record) {
                $db->rollBack();
                return ['ok' => false, 'code' => 404, 'errors' => ['general' => 'Medical record not found.']];
            }
            if (in_array((string)$record['record_status'], self::SIGNED_RECORD_STATUSES, true)) {
                $db->rollBack();
                return ['ok' => false, 'code' => 409, 'errors' => ['general' => 'Prescriptions cannot be deleted after the consultation is finalized.']];
            }
            if ((string)$record['record_status'] === 'CLOSED_INCOMPLETE') {
                $db->rollBack();
                return ['ok' => false, 'code' => 422, 'errors' => ['general' => 'Cannot delete prescriptions on a CLOSED_INCOMPLETE consultation.']];
            }

            $rxStmt = $db->prepare(
                "SELECT prescription_id, prescription_number, medication_name
                 FROM medical_prescription
                 WHERE prescription_id = ? AND medical_record_id = ? AND business_unit_id = ?
                 LIMIT 1
                 FOR UPDATE"
            );
            $rxStmt->execute([$prescriptionId, $recordId, self::UNIT_ID]);
            $existing = $rxStmt->fetch();
            if (!$existing) {
                $db->rollBack();
                return ['ok' => false, 'code' => 404, 'errors' => ['general' => 'Prescription not found for this consultation.']];
            }

            $db->prepare(
                "DELETE FROM medical_prescription
                 WHERE prescription_id = ? AND medical_record_id = ? AND business_unit_id = ?"
            )->execute([$prescriptionId, $recordId, self::UNIT_ID]);

            Audit::record(
                $db,
                'vetclinic.prescription.deleted',
                "Deleted prescription {$existing['prescription_number']} ({$existing['medication_name']}) from {$record['record_number']}.",
                self::UNIT_ID,
                $actorUserId,
                $auth['employee_id'],
                (string)$existing['prescription_number'],
                'DELETED',
                'medical_prescription',
                $prescriptionId
            );

            $db->commit();
            return ['ok' => true, 'code' => 200];
        } catch (Throwable $e) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            return ['ok' => false, 'code' => 500, 'errors' => ['general' => 'Failed to delete prescription: ' . $e->getMessage()]];
        }
    }

    /**
     * Update medical_prescription.collection_status (Receptionist, Nurse, or Vet).
     * Strictly independent of pharmacy retail sales, inventory deduction, invoice payment,
     * and medical_record finalization.
     *
     * @return array{ok:bool, code:int, errors?:array<string,string>}
     */
    public static function updatePrescriptionCollectionStatus(
        PDO $db,
        int $prescriptionId,
        string $newStatus,
        int $actorUserId,
        ?int $actorEmployeeId,
        ?string $collectedAtUtc = null
    ): array {
        $auth = VetClinicalAuthService::assertCollectionUpdater($db, $actorUserId, $actorEmployeeId);
        if (!$auth['ok']) {
            return ['ok' => false, 'code' => 403, 'errors' => ['general' => (string)$auth['error']]];
        }

        $newStatus = strtoupper(trim($newStatus));
        if (!in_array($newStatus, self::COLLECTION_STATUSES, true)) {
            return ['ok' => false, 'code' => 422, 'errors' => ['collection_status' => 'Invalid collection status.']];
        }

        $nowUtc = self::normalizeUtcTimestamp($collectedAtUtc, VetClinicalSettingsService::utcNow());
        if ($nowUtc === null) {
            return ['ok' => false, 'code' => 422, 'errors' => ['collected_at' => 'Invalid UTC timestamp.']];
        }

        $db->beginTransaction();
        try {
            $stmt = $db->prepare(
                "SELECT mp.*, mr.encounter_started_at AS record_floor_utc
                 FROM medical_prescription mp
                 JOIN medical_record mr
                   ON mr.medical_record_id = mp.medical_record_id
                  AND mr.business_unit_id = mp.business_unit_id
                 WHERE mp.prescription_id = ? AND mp.business_unit_id = ?
                 LIMIT 1
                 FOR UPDATE"
            );
            $stmt->execute([$prescriptionId, self::UNIT_ID]);
            $rx = $stmt->fetch();
            if (!$rx) {
                $db->rollBack();
                return ['ok' => false, 'code' => 404, 'errors' => ['general' => 'Prescription not found.']];
            }
            if ($newStatus === 'COLLECTED' && !self::isOnOrAfterFloor($nowUtc, (string)$rx['record_floor_utc'])) {
                $db->rollBack();
                return ['ok' => false, 'code' => 422, 'errors' => ['collected_at' => 'Collection timestamp cannot predate consultation start time.']];
            }

            $oldStatus = (string)$rx['collection_status'];
            $setCollectedAt = $newStatus === 'COLLECTED' ? $nowUtc : null;
            $setCollectedEmp = $newStatus === 'COLLECTED' ? $auth['employee_id'] : null;

            $db->prepare(
                "UPDATE medical_prescription
                 SET collection_status = ?,
                     collected_at = ?,
                     collected_by_employee_id = ?
                 WHERE prescription_id = ? AND business_unit_id = ?"
            )->execute([$newStatus, $setCollectedAt, $setCollectedEmp, $prescriptionId, self::UNIT_ID]);

            Audit::record(
                $db,
                'vetclinic.prescription.collection_updated',
                "Updated prescription {$rx['prescription_number']} collection_status from {$oldStatus} to {$newStatus}.",
                self::UNIT_ID,
                $actorUserId,
                $auth['employee_id'],
                $oldStatus,
                $newStatus,
                'medical_prescription',
                $prescriptionId
            );

            $db->commit();
            return ['ok' => true, 'code' => 200];
        } catch (Throwable $e) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            return ['ok' => false, 'code' => 500, 'errors' => ['general' => 'Failed to update prescription collection status: ' . $e->getMessage()]];
        }
    }

    // =========================================================================
    // E. Read Path: 6-Section Consultation Detail, Chrome Date Tabs & Legacy 034
    // =========================================================================

    /**
     * Load the complete 6-section consultation view with Chrome-style date tabs,
     * dynamic latest-visit summary, legacy 034 read compatibility, and optional customer gating.
     */
    public static function getConsultationDetail(PDO $db, int $recordId, bool $forCustomer = false): ?array
    {
        $settings = VetClinicalSettingsService::getSettings($db);
        $tz = $settings['timezone'];

        $stmt = $db->prepare(
            "SELECT mr.*,
                    COALESCE(mr.initial_assessment_completed_at, mr.encounter_started_at) AS header_display_at,
                    COALESCE(appt.is_walk_in, 0) AS is_walk_in,
                    appt.walk_in_claimed_at,
                    appt.walk_in_claimed_by_employee_id,
                    p.pet_name, p.species, p.breed, p.sex, p.date_of_birth,
                    c.customer_id, CONCAT(c.first_name, ' ', c.last_name) AS owner_name,
                    c.phone AS owner_phone, ua_c.email AS owner_email,
                    CONCAT(att.first_name, ' ', att.last_name) AS attending_name, att.position AS attending_position,
                    CONCAT(fin.first_name, ' ', fin.last_name) AS finalized_by_name,
                    CONCAT(dis.first_name, ' ', dis.last_name) AS discharge_issued_by_name,
                    CONCAT(clo.first_name, ' ', clo.last_name) AS closed_incomplete_by_name,
                    (SELECT COALESCE(NULLIF(TRIM(CONCAT(e_sa.first_name, ' ', e_sa.last_name)), ''), ua_sa.email)
                     FROM user_account ua_sa
                     LEFT JOIN employee e_sa ON e_sa.user_account_id = ua_sa.user_account_id
                     WHERE ua_sa.user_account_id = COALESCE(mr.updated_by_user_id, mr.created_by_user_id)
                       AND ua_sa.is_super_admin = 1
                     ORDER BY e_sa.employee_id ASC
                     LIMIT 1) AS super_admin_claimer_name
             FROM medical_record mr
             JOIN pet p ON p.pet_id = mr.pet_id
             JOIN customer c ON c.customer_id = mr.customer_id
             LEFT JOIN appointment appt ON appt.appointment_id = mr.appointment_id AND appt.business_unit_id = mr.business_unit_id
             LEFT JOIN user_account ua_c ON ua_c.user_account_id = c.user_account_id
             LEFT JOIN employee att ON att.employee_id = mr.attending_employee_id
             LEFT JOIN employee fin ON fin.employee_id = mr.finalized_by_employee_id
             LEFT JOIN employee dis ON dis.employee_id = mr.discharge_issued_by_employee_id
             LEFT JOIN employee clo ON clo.employee_id = mr.closed_incomplete_by_employee_id
             WHERE mr.medical_record_id = ? AND mr.business_unit_id = ?
             LIMIT 1"
        );
        $stmt->execute([$recordId, self::UNIT_ID]);
        $record = $stmt->fetch();
        if (!$record) {
            return null;
        }

        $record['header_display_formatted'] = VetClinicalSettingsService::formatForClinic((string)$record['header_display_at'], $tz);
        $record['attending_role_type'] = !empty($record['attending_employee_id'])
            ? VetClinicalAuthService::resolveClinicianRoleType($db, (int)$record['attending_employee_id'])
            : 'none';
        if (empty($record['attending_name']) && !empty($record['walk_in_claimed_at']) && !empty($record['super_admin_claimer_name'])) {
            $record['attending_name'] = (string)$record['super_admin_claimer_name'];
            $record['attending_role_type'] = 'vet';
        }

        // Encounters (chronological ASC for date tabs)
        $encStmt = $db->prepare(
            "SELECT ce.*,
                    CONCAT(ie.first_name, ' ', ie.last_name) AS intake_recorded_by_name,
                    CONCAT(ee.first_name, ' ', ee.last_name) AS examined_by_name,
                    CONCAT(le.first_name, ' ', le.last_name) AS locked_by_name
             FROM clinical_encounter ce
             LEFT JOIN employee ie ON ie.employee_id = ce.intake_recorded_by_employee_id
             LEFT JOIN employee ee ON ee.employee_id = ce.examined_by_employee_id
             LEFT JOIN employee le ON le.employee_id = ce.locked_by_employee_id
             WHERE ce.medical_record_id = ? AND ce.business_unit_id = ?
             ORDER BY ce.encounter_started_at ASC, ce.encounter_id ASC"
        );
        $encStmt->execute([$recordId, self::UNIT_ID]);
        $encounters = $encStmt->fetchAll();

        $isLegacy034 = count($encounters) === 0;

        // Build Chrome-style date tab labels in clinic timezone
        $dateCounts = [];
        foreach ($encounters as $e) {
            $d = VetClinicalSettingsService::clinicDateFromUtc((string)$e['encounter_started_at'], $tz);
            $dateCounts[$d] = ($dateCounts[$d] ?? 0) + 1;
        }
        foreach ($encounters as &$e) {
            $clinicDate = VetClinicalSettingsService::clinicDateFromUtc((string)$e['encounter_started_at'], $tz);
            $e['clinic_date'] = $clinicDate;
            $e['tab_label'] = ($dateCounts[$clinicDate] ?? 1) > 1
                ? VetClinicalSettingsService::formatForClinic((string)$e['encounter_started_at'], $tz, 'M j · g:i A')
                : VetClinicalSettingsService::formatForClinic((string)$e['encounter_started_at'], $tz, 'M j');
        }
        unset($e);

        // Dynamic latest visit summary (never mirrors into legacy columns)
        if ($isLegacy034) {
            $latestVisitSummary = [
                'source' => 'legacy_034',
                'visited_at_utc' => $record['header_display_at'],
                'weight_kg' => $record['weight_kg'],
                'temperature_c' => $record['temperature_c'],
                'heart_rate_bpm' => $record['heart_rate_bpm'],
                'respiratory_rate_rpm' => $record['respiratory_rate_rpm'],
                'presenting_complaint' => $record['chief_complaint'],
                'soap_assessment' => $record['soap_assessment'],
            ];
        } else {
            $latest = $encounters[count($encounters) - 1];
            $latestVisitSummary = [
                'source' => 'clinical_encounter',
                'encounter_id' => (int)$latest['encounter_id'],
                'encounter_type' => $latest['encounter_type'],
                'visited_at_utc' => $latest['encounter_started_at'],
                'weight_kg' => $latest['weight_kg'],
                'temperature_c' => $latest['temperature_c'],
                'heart_rate_bpm' => $latest['heart_rate_bpm'],
                'respiratory_rate_rpm' => $latest['respiratory_rate_rpm'],
                'presenting_complaint' => $latest['presenting_complaint'],
            ];
        }

        // Revisions (Section 03 assessment tabs + lifecycle/addendum history)
        $revStmt = $db->prepare(
            "SELECT r.*,
                    COALESCE(
                        NULLIF(TRIM(CONCAT(e.first_name, ' ', e.last_name)), ''),
                        (SELECT NULLIF(TRIM(CONCAT(eu.first_name, ' ', eu.last_name)), '')
                         FROM employee eu
                         WHERE eu.user_account_id = r.actor_user_id
                         ORDER BY (eu.business_unit_id = 2) DESC, eu.employee_id ASC
                         LIMIT 1),
                        'Veterinarian'
                    ) AS actor_name
             FROM medical_record_revision r
             LEFT JOIN employee e ON e.employee_id = r.actor_employee_id
             WHERE r.medical_record_id = ? AND r.business_unit_id = ?
             ORDER BY r.revision_number ASC"
        );
        $revStmt->execute([$recordId, self::UNIT_ID]);
        $revisions = [];
        $assessmentTabs = [];
        $revRoleCache = [];
        foreach ($revStmt->fetchAll() as $r) {
            $r['snapshot'] = json_decode((string)$r['snapshot_json'], true) ?: [];
            $revEmpId = !empty($r['actor_employee_id']) ? (int)$r['actor_employee_id'] : 0;
            if ($revEmpId > 0) {
                if (!isset($revRoleCache[$revEmpId])) {
                    $tier = VetClinicalAuthService::resolveClinicianRoleType($db, $revEmpId);
                    $revRoleCache[$revEmpId] = $tier === 'nurse' ? 'Vet Nurse' : 'Veterinarian';
                }
                $r['actor_role'] = $revRoleCache[$revEmpId];
            } else {
                $r['actor_role'] = 'Veterinarian';
            }
            $revisions[] = $r;
            if ((string)$r['event_type'] === 'ASSESSMENT_TAB') {
                $assessmentTabs[] = $r;
            }
        }

        // Append-only Post-Finalization Addenda ledger (chronological oldest -> newest)
        $addStmt = $db->prepare(
            "SELECT mra.id, mra.medical_record_id, mra.employee_id, mra.user_account_id,
                    mra.author_role, mra.note_body, mra.created_at,
                    COALESCE(
                        NULLIF(TRIM(CONCAT(e.first_name, ' ', e.last_name)), ''),
                        (SELECT NULLIF(TRIM(CONCAT(eu.first_name, ' ', eu.last_name)), '')
                         FROM employee eu
                         WHERE eu.user_account_id = mra.user_account_id
                         ORDER BY (eu.business_unit_id = 2) DESC, eu.employee_id ASC
                         LIMIT 1),
                        mra.author_role
                    ) AS author_name
             FROM medical_record_addenda mra
             LEFT JOIN employee e ON e.employee_id = mra.employee_id
             WHERE mra.medical_record_id = ? AND mra.business_unit_id = ?
             ORDER BY mra.created_at ASC, mra.id ASC"
        );
        $addStmt->execute([$recordId, self::UNIT_ID]);
        $addenda = [];
        $seq = 0;
        foreach ($addStmt->fetchAll() as $aRow) {
            $seq++;
            $aRow['sequence_number'] = $seq;
            $aRow['created_at_manila'] = VetClinicalSettingsService::formatForClinic(
                (string)$aRow['created_at'],
                'Asia/Manila',
                'M j, Y · g:i A'
            );
            $addenda[] = $aRow;
        }

        // Treatments
        $tStmt = $db->prepare(
            "SELECT mt.*, CONCAT(e.first_name, ' ', e.last_name) AS administered_by_name
             FROM medical_treatment mt
             LEFT JOIN employee e ON e.employee_id = mt.administered_by_employee_id
             WHERE mt.medical_record_id = ? AND mt.business_unit_id = ?
             ORDER BY mt.created_at ASC, mt.treatment_id ASC"
        );
        $tStmt->execute([$recordId, self::UNIT_ID]);
        $treatments = $tStmt->fetchAll();

        // Diagnostics + linked report files
        $dStmt = $db->prepare(
            "SELECT mdt.*,
                    CONCAT(ord.first_name, ' ', ord.last_name) AS ordered_by_name,
                    CONCAT(rvw.first_name, ' ', rvw.last_name) AS reviewed_by_name
             FROM medical_diagnostic_test mdt
             LEFT JOIN employee ord ON ord.employee_id = mdt.ordered_by_employee_id
             LEFT JOIN employee rvw ON rvw.employee_id = mdt.reviewed_by_employee_id
             WHERE mdt.medical_record_id = ? AND mdt.business_unit_id = ?
             ORDER BY mdt.ordered_at ASC, mdt.diagnostic_test_id ASC"
        );
        $dStmt->execute([$recordId, self::UNIT_ID]);
        $diagnostics = $dStmt->fetchAll();

        $fStmt = $db->prepare(
            "SELECT dtrf.diagnostic_test_id, drf.*,
                    COALESCE(NULLIF(TRIM(CONCAT(u.first_name, ' ', u.last_name)), ''), ua_u.email, 'Clinical Staff') AS uploaded_by_name
             FROM diagnostic_test_report_file dtrf
             JOIN diagnostic_report_file drf
               ON drf.report_file_id = dtrf.report_file_id
              AND drf.medical_record_id = dtrf.medical_record_id
              AND drf.business_unit_id = dtrf.business_unit_id
             LEFT JOIN employee u ON u.employee_id = drf.uploaded_by_employee_id
             LEFT JOIN user_account ua_u ON ua_u.user_account_id = drf.uploaded_by_user_id
             WHERE dtrf.medical_record_id = ? AND dtrf.business_unit_id = ?
             ORDER BY drf.version_number DESC, drf.report_file_id DESC"
        );
        $fStmt->execute([$recordId, self::UNIT_ID]);
        $filesByTest = [];
        $uploaderRoleCache = [];
        foreach ($fStmt->fetchAll() as $fr) {
            $uEmpId = !empty($fr['uploaded_by_employee_id']) ? (int)$fr['uploaded_by_employee_id'] : 0;
            if ($uEmpId > 0) {
                if (!isset($uploaderRoleCache[$uEmpId])) {
                    $tier = VetClinicalAuthService::resolveClinicianRoleType($db, $uEmpId);
                    $uploaderRoleCache[$uEmpId] = $tier === 'nurse' ? 'Vet Nurse' : 'Veterinarian';
                }
                $fr['uploaded_by_role'] = $uploaderRoleCache[$uEmpId];
            } else {
                $fr['uploaded_by_role'] = 'Veterinarian';
            }
            $fr['uploaded_at_manila'] = VetClinicalSettingsService::formatForClinic(
                (string)($fr['uploaded_at'] ?? ''),
                'Asia/Manila',
                'M j, Y · g:i A'
            );
            $tid = (int)$fr['diagnostic_test_id'];
            $filesByTest[$tid][] = $fr;
        }

        foreach ($diagnostics as &$diag) {
            $tid = (int)$diag['diagnostic_test_id'];
            $linked = $filesByTest[$tid] ?? [];
            if ($forCustomer) {
                // Customer visibility rule: always show referral slip; gate files & interpretation on COMPLETED
                if ((string)$diag['status'] !== 'COMPLETED') {
                    $diag['clinical_interpretation'] = null;
                    $diag['result_summary'] = null;
                    $diag['reference_range'] = null;
                    $diag['report_files'] = [];
                } else {
                    $diag['report_files'] = array_values(array_filter($linked, fn(array $f): bool => (int)$f['is_active'] === 1));
                }
            } else {
                $diag['report_files'] = $linked;
            }
        }
        unset($diag);

        // Prescriptions
        $rxStmt = $db->prepare(
            "SELECT mp.*,
                    CONCAT(pe.first_name, ' ', pe.last_name) AS prescriber_name,
                    CONCAT(ce.first_name, ' ', ce.last_name) AS collected_by_name
             FROM medical_prescription mp
             LEFT JOIN employee pe ON pe.employee_id = mp.prescribed_by_employee_id
             LEFT JOIN employee ce ON ce.employee_id = mp.collected_by_employee_id
             WHERE mp.medical_record_id = ? AND mp.business_unit_id = ?
             ORDER BY mp.issued_at ASC, mp.prescription_id ASC"
        );
        $rxStmt->execute([$recordId, self::UNIT_ID]);
        $prescriptions = $rxStmt->fetchAll();

        return [
            'record' => $record,
            'settings' => $settings,
            'is_legacy_034' => $isLegacy034,
            'latest_visit_summary' => $latestVisitSummary,
            'encounters' => $encounters,
            'assessment_tabs' => $assessmentTabs,
            'addenda' => $addenda,
            'revisions' => $revisions,
            'treatments' => $treatments,
            'diagnostics' => $diagnostics,
            'prescriptions' => $prescriptions,
        ];
    }

    // =========================================================================
    // Input Parsing Utilities
    // =========================================================================

    private static function cleanNullableString(mixed $val, int $maxLen): ?string
    {
        if ($val === null) {
            return null;
        }
        $s = trim((string)$val);
        if ($s === '') {
            return null;
        }
        return mb_substr($s, 0, $maxLen);
    }

    private static function parseNullableDecimal(
        mixed $val,
        float $min,
        float $max,
        int $scale,
        string $label,
        array &$errors,
        string $key
    ): ?string {
        if ($val === null || trim((string)$val) === '') {
            return null;
        }
        if (!is_numeric($val)) {
            $errors[$key] = "{$label} must be a valid number.";
            return null;
        }
        $f = (float)$val;
        if ($f < $min || $f > $max) {
            $errors[$key] = "{$label} must be between {$min} and {$max}.";
            return null;
        }
        return number_format($f, $scale, '.', '');
    }

    private static function parseNullableInt(
        mixed $val,
        int $min,
        int $max,
        string $label,
        array &$errors,
        string $key
    ): ?int {
        if ($val === null || trim((string)$val) === '') {
            return null;
        }
        if (!is_numeric($val) || (int)$val != $val) {
            $errors[$key] = "{$label} must be a whole number.";
            return null;
        }
        $i = (int)$val;
        if ($i < $min || $i > $max) {
            $errors[$key] = "{$label} must be between {$min} and {$max}.";
            return null;
        }
        return $i;
    }
}
