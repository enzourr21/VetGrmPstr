<?php
declare(strict_types=1);

namespace App\Services;

use App\Models\AppointmentScheduleValidator;
use App\Models\Audit;
use App\Services\EmployeeInvitationService;
use PDO;
use RuntimeException;

/**
 * Veterinary Clinic clinical workflow service.
 *
 * Shared identically by Lead Vet and Associate Vet (authorized veterinarians in Unit 2).
 * Enforces:
 * - Strict business_unit_id = 2 isolation.
 * - Medical-record lifecycle (IN_PROGRESS -> AWAITING_TEST_RESULTS / FINALIZED -> REVISED).
 * - Immutable finalized-record snapshots & revision history (never silently overwrites finalized data).
 * - Zero automatic treatment-to-billing linkage.
 * - Transactional writes paired with Audit::record().
 */
final class VeterinarianClinicalService
{
    public const UNIT_ID = 2;

    /**
     * Doctor-level Veterinary Clinic positions qualified for all medical services.
     */
    public const DOCTOR_POSITIONS = [
        'Lead Veterinarian',
        'Lead Vet',
        'Associate Veterinarian',
        'Associate Vet',
    ];

    /**
     * Nursing/assistant Veterinary Clinic positions qualified for routine non-doctor services.
     */
    public const SUPPORT_CLINICAL_POSITIONS = [
        'Veterinary Nurse',
        'Vet Nurse',
        'Veterinary Assistant',
        'Vet Assistant',
        'Assistant Nurse',
    ];

    /**
     * All eligible Veterinary Clinic clinical positions in rank order.
     * Strictly excludes Receptionist, Business Manager, Inventory Manager, and System Administrator.
     */
    public const CLINICAL_POSITIONS = [
        'Lead Veterinarian',
        'Lead Vet',
        'Associate Veterinarian',
        'Associate Vet',
        'Veterinary Nurse',
        'Vet Nurse',
        'Veterinary Assistant',
        'Vet Assistant',
        'Assistant Nurse',
    ];

    /**
     * Service-name indicators requiring a licensed Doctor of Veterinary Medicine (Lead/Associate Vet).
     */
    public const DOCTOR_REQUIRED_SERVICE_KEYWORDS = [
        'Exam',
        'Dental',
        'Panel',
        'Surgery',
        'Consult',
        'Diagnostic',
        'X-Ray',
        'Ultrasound',
    ];

    public const RECORD_STATUSES = [
        'IN_PROGRESS',
        'AWAITING_TEST_RESULTS',
        'FINALIZED',
        'REVISED',
    ];

    public const DIAGNOSTIC_CATEGORIES = [
        'BLOOD_WORK' => 'Blood Work',
        'URINALYSIS' => 'Urinalysis',
        'IMAGING' => 'Imaging',
        'CYTOLOGY' => 'Cytology',
        'PARASITOLOGY' => 'Parasitology',
        'MICROBIOLOGY' => 'Microbiology',
        'CARDIOLOGY' => 'Cardiology',
        'OTHER' => 'Other',
    ];

    public const DIAGNOSTIC_STATUSES = [
        'PENDING',
        'IN_PROGRESS',
        'COMPLETED',
        'CANCELLED',
    ];

    public const TREATMENT_TYPES = [
        'PROCEDURE' => 'Procedure',
        'MEDICATION_ADMINISTERED' => 'Medication Administered',
        'VACCINATION' => 'Vaccination',
        'FLUID_THERAPY' => 'Fluid Therapy',
        'WOUND_CARE' => 'Wound Care',
        'DENTAL' => 'Dental',
        'SURGICAL' => 'Surgical',
        'OTHER' => 'Other',
    ];

    public const TREATMENT_STATUSES = [
        'PLANNED',
        'IN_PROGRESS',
        'ADMINISTERED',
        'DISCONTINUED',
    ];

    public const RX_STATUSES = [
        'ACTIVE',
        'COMPLETED',
        'DISCONTINUED',
    ];

    public const HYDRATION_OPTIONS = [
        'Adequate (Euhydrated)',
        'Mild dehydration (~5%)',
        'Moderate dehydration (6–8%)',
        'Severe dehydration (>10%)',
    ];

    public const CRT_OPTIONS = [
        '< 2 seconds (Normal)',
        '2–3 seconds (Borderline)',
        '> 3 seconds (Prolonged)',
    ];

    public const MUCOUS_MEMBRANE_OPTIONS = [
        'Pink & moist',
        'Pale',
        'Tacky / Dry',
        'Injected / Hyperemic',
        'Icteric (Yellow)',
        'Cyanotic',
    ];

    public const RX_ROUTES = [
        'Oral (PO)',
        'Topical',
        'Ophthalmic (Eye)',
        'Otic (Ear)',
        'Subcutaneous (SC)',
        'Intramuscular (IM)',
        'Intravenous (IV)',
        'Inhaled',
        'Other',
    ];

    /**
     * Canonical SQL predicate defining a Veterinary Clinic patient.
     *
     * A pet belongs to Veterinary Clinic clinical access ONLY if it has:
     *  1. At least one Veterinary Clinic medical appointment (business_unit_id = 2,
     *     appointment_type = 'medical') linked via appointment_pet with matching owner, OR
     *  2. At least one existing Veterinary Clinic medical record (business_unit_id = 2)
     *     with matching owner.
     *
     * Grooming appointments (Unit 3) and Pet Store orders/sales (Unit 1) never qualify.
     */
    public static function vetClinicPatientExistsSql(string $petAlias = 'p'): string
    {
        return "(
            EXISTS (
                SELECT 1
                FROM appointment_pet ap_vc
                JOIN appointment a_vc ON a_vc.appointment_id = ap_vc.appointment_id
                WHERE ap_vc.pet_id = {$petAlias}.pet_id
                  AND a_vc.customer_id = {$petAlias}.customer_id
                  AND a_vc.business_unit_id = 2
                  AND a_vc.appointment_type = 'medical'
            )
            OR EXISTS (
                SELECT 1
                FROM medical_record mr_vc
                WHERE mr_vc.pet_id = {$petAlias}.pet_id
                  AND mr_vc.customer_id = {$petAlias}.customer_id
                  AND mr_vc.business_unit_id = 2
            )
        )";
    }

    /**
     * Check whether a Vet Assistant has a recorded participant involvement on an appointment.
     */
    public static function isAssistantInvolvedInAppointment(PDO $db, int $appointmentId, ?int $employeeId): bool
    {
        if ($appointmentId <= 0 || $employeeId === null || $employeeId <= 0) {
            return false;
        }
        $stmt = $db->prepare(
            "SELECT 1
             FROM clinical_encounter ce
             JOIN consultation_participants cp
               ON cp.encounter_id = ce.encounter_id
              AND cp.business_unit_id = ce.business_unit_id
             WHERE ce.appointment_id = ?
               AND ce.business_unit_id = ?
               AND cp.employee_id = ?
             LIMIT 1"
        );
        $stmt->execute([$appointmentId, self::UNIT_ID, $employeeId]);
        return (bool)$stmt->fetchColumn();
    }

    /**
     * Check whether a Vet Assistant has a recorded participant involvement on a specific clinical encounter.
     */
    public static function isAssistantInvolvedInEncounter(PDO $db, int $encounterId, ?int $employeeId): bool
    {
        if ($encounterId <= 0 || $employeeId === null || $employeeId <= 0) {
            return false;
        }
        $stmt = $db->prepare(
            "SELECT 1
             FROM consultation_participants cp
             WHERE cp.encounter_id = ?
               AND cp.business_unit_id = ?
               AND cp.employee_id = ?
             LIMIT 1"
        );
        $stmt->execute([$encounterId, self::UNIT_ID, $employeeId]);
        return (bool)$stmt->fetchColumn();
    }

    /**
     * Check whether a Vet Assistant has a recorded participant involvement in at least one
     * appointment/encounter for a given patient (pet_id).
     */
    public static function isAssistantInvolvedInPatient(PDO $db, int $petId, ?int $employeeId): bool
    {
        if ($petId <= 0 || $employeeId === null || $employeeId <= 0) {
            return false;
        }
        $stmt = $db->prepare(
            "SELECT 1
             FROM clinical_encounter ce
             JOIN consultation_participants cp
               ON cp.encounter_id = ce.encounter_id
              AND cp.business_unit_id = ce.business_unit_id
             WHERE ce.pet_id = ?
               AND ce.business_unit_id = ?
               AND cp.employee_id = ?
             LIMIT 1"
        );
        $stmt->execute([$petId, self::UNIT_ID, $employeeId]);
        return (bool)$stmt->fetchColumn();
    }

    /**
     * Verify whether a pet is an established Veterinary Clinic patient.
     */
    public static function isVeterinaryClinicPatient(PDO $db, int $petId): bool
    {
        if ($petId <= 0) {
            return false;
        }
        $stmt = $db->prepare(
            "SELECT 1
             FROM pet p
             WHERE p.pet_id = ?
               AND p.pet_status <> 'inactive'
               AND " . self::vetClinicPatientExistsSql('p') . "
             LIMIT 1"
        );
        $stmt->execute([$petId]);
        return (bool)$stmt->fetchColumn();
    }

    /**
     * Server-side & service-level authorization guard for clinical write operations.
     *
     * Ensures direct service calls cannot bypass:
     * - Active user_account status
     * - Resolved employee invitation acceptance
     * - Active Veterinary Clinic (business_unit_id = 2) employee record matching actorUserId
     * - Authorized veterinarian role (VETERINARIAN_WORKSPACE or VETERINARIAN) +
     *   clinical.records.manage permission scoped to business_unit_id = 2
     *
     * Lead Vet and Associate Vet receive 100% identical authority (no job-title branching).
     * Vet Nurse, Vet Assistant, Receptionist, Business Manager, System Admin, cross-unit staff,
     * and read-only Super Administrator oversight sessions without a Unit 2 veterinarian role
     * are all strictly rejected (HTTP 403).
     *
     * @return array{ok:bool, code:int, error:?string}
     */
    public static function assertAuthorizedVeterinarianActor(PDO $db, int $actorUserId, ?int $vetEmpId): array
    {
        if ($actorUserId <= 0) {
            return [
                'ok' => false,
                'code' => 403,
                'error' => 'Active Veterinary Clinic veterinarian authorization is required to perform clinical actions.',
            ];
        }

        $saStmt = $db->prepare(
            "SELECT 1 FROM user_account WHERE user_account_id = ? AND account_status = 'active' AND is_super_admin = 1 LIMIT 1"
        );
        $saStmt->execute([$actorUserId]);
        if ($saStmt->fetchColumn() !== false) {
            return ['ok' => true, 'code' => 200, 'error' => null];
        }

        if ($vetEmpId === null || $vetEmpId <= 0) {
            return [
                'ok' => false,
                'code' => 403,
                'error' => 'Active Veterinary Clinic veterinarian authorization is required to perform clinical actions.',
            ];
        }

        if (EmployeeInvitationService::isAccountBlockedByUnacceptedInvitation($db, $actorUserId)) {
            return [
                'ok' => false,
                'code' => 403,
                'error' => 'Employee invitation activation must be completed before performing clinical actions.',
            ];
        }

        $stmt = $db->prepare(
            "SELECT 1
             FROM user_account ua
             JOIN employee e
               ON e.user_account_id = ua.user_account_id
              AND e.employee_id = ?
              AND e.business_unit_id = ?
              AND e.employee_status = 'active'
             JOIN account_role ar
               ON ar.user_account_id = ua.user_account_id
              AND ar.business_unit_id = ?
             JOIN role r
               ON r.role_id = ar.role_id
              AND r.role_name IN ('VETERINARIAN_WORKSPACE', 'VETERINARIAN')
             JOIN role_permission rp
               ON rp.role_id = r.role_id
             JOIN permission p
               ON p.permission_id = rp.permission_id
              AND p.permission_code = 'clinical.records.manage'
             WHERE ua.user_account_id = ?
               AND ua.account_status = 'active'
             LIMIT 1"
        );
        $stmt->execute([$vetEmpId, self::UNIT_ID, self::UNIT_ID, $actorUserId]);
        if (!$stmt->fetchColumn()) {
            return [
                'ok' => false,
                'code' => 403,
                'error' => 'Veterinarian clinical authorization in the Veterinary Clinic is required for this action.',
            ];
        }

        return ['ok' => true, 'code' => 200, 'error' => null];
    }

    /**
     * Format a human-readable age from a pet's date_of_birth.
     */
    public static function formatAge(?string $dob): string
    {
        if ($dob === null || trim($dob) === '') {
            return 'Age unknown';
        }
        try {
            $birth = new \DateTimeImmutable($dob);
            $now = new \DateTimeImmutable('today');
            if ($birth > $now) {
                return 'Age unknown';
            }
            $diff = $birth->diff($now);
            if ($diff->y >= 1) {
                return $diff->y . ' yr' . ($diff->y === 1 ? '' : 's')
                    . ($diff->m > 0 ? ', ' . $diff->m . ' mo' : '');
            }
            if ($diff->m >= 1) {
                return $diff->m . ' mo' . ($diff->m === 1 ? '' : 's');
            }
            $weeks = max(1, (int)floor($diff->d / 7));
            return $weeks . ' wk' . ($weeks === 1 ? '' : 's');
        } catch (\Throwable) {
            return 'Age unknown';
        }
    }

    /**
     * Label helper for record status.
     */
    public static function statusLabel(string $status, ?string $finalizationType = null): string
    {
        if (in_array($status, ['FINALIZED', 'REVISED'], true) && $finalizationType === VetClinicalWorkflowService::FINALIZATION_TYPE_NURSE_PROCEDURE) {
            return 'Completed · Nurse Procedure';
        }
        return match ($status) {
            'IN_PROGRESS' => 'In Progress',
            'AWAITING_TEST_RESULTS' => 'Awaiting Test Results',
            'FINALIZED' => 'Finalized',
            'REVISED' => 'Revised',
            'PENDING' => 'Pending',
            'COMPLETED' => 'Completed',
            'CANCELLED' => 'Cancelled',
            'ACTIVE' => 'Active',
            'DISCONTINUED' => 'Discontinued',
            'PLANNED' => 'Planned',
            'ADMINISTERED' => 'Administered',
            default => ucwords(strtolower(str_replace('_', ' ', $status))),
        };
    }

    // =========================================================================
    // 1. OVERVIEW DASHBOARD
    // =========================================================================

    public static function getOverviewData(PDO $db, ?int $vetEmpId, bool $isSuper, bool $isAssistantScoped = false): array
    {
        $today = date('Y-m-d');

        // 1. Today's assigned appointments (strictly involvement-scoped for Vet Assistants)
        $todayAppointments = [];
        if (!$isAssistantScoped || ($vetEmpId !== null && $vetEmpId > 0)) {
            $apptSql = "SELECT a.appointment_id, a.preferred_date, a.preferred_time,
                               a.appointment_begin, a.appointment_end, a.notes,
                               st.status_name,
                               c.customer_id, CONCAT(c.first_name, ' ', c.last_name) AS customer_name,
                               c.phone AS customer_phone
                        FROM appointment a
                        JOIN appointment_status st ON st.appointment_status_id = a.appointment_status_id
                        JOIN customer c ON c.customer_id = a.customer_id
                        WHERE a.business_unit_id = ?
                          AND a.appointment_type = 'medical'
                          AND a.preferred_date = ?
                          AND st.status_name NOT IN ('Cancelled', 'Rejected', 'No-Show')";
            $apptParams = [self::UNIT_ID, $today];
            if ($isAssistantScoped) {
                $apptSql .= " AND EXISTS (
                                SELECT 1
                                FROM clinical_encounter ce_va
                                JOIN consultation_participants cp_va
                                  ON cp_va.encounter_id = ce_va.encounter_id
                                 AND cp_va.business_unit_id = ce_va.business_unit_id
                                WHERE ce_va.appointment_id = a.appointment_id
                                  AND ce_va.business_unit_id = 2
                                  AND cp_va.employee_id = ?
                              )";
                $apptParams[] = $vetEmpId;
            } else {
                $apptSql .= " AND NOT (a.is_walk_in = 1 AND a.walk_in_claimed_at IS NULL)";
                if (!$isSuper && $vetEmpId !== null) {
                    $apptSql .= " AND (
                                    st.status_name IN ('Confirmed', 'Checked-In', 'In Progress')
                                    OR EXISTS (
                                        SELECT 1 FROM appointment_pet ap
                                        JOIN performed_service ps ON ps.appointment_pet_id = ap.appointment_pet_id
                                        WHERE ap.appointment_id = a.appointment_id
                                          AND ps.performer_employee_id = ?
                                          AND ps.performed_status <> 'cancelled'
                                    )
                                  )";
                    $apptParams[] = $vetEmpId;
                }
            }
            $apptSql .= " ORDER BY CASE
                                    WHEN st.status_name = 'In Progress' THEN 0
                                    WHEN st.status_name = 'Checked-In' THEN 1
                                    WHEN st.status_name = 'Confirmed' THEN 2
                                    WHEN st.status_name = 'Pending' THEN 3
                                    WHEN st.status_name = 'Completed' THEN 4
                                    WHEN st.status_name = 'Expired' THEN 5
                                    WHEN st.status_name = 'No-Show' THEN 6
                                    ELSE 7
                                  END,
                                  COALESCE(TIME(a.appointment_begin), a.preferred_time, '09:00:00') ASC,
                                  a.appointment_id ASC";
            $apptStmt = $db->prepare($apptSql);
            $apptStmt->execute($apptParams);
            foreach ($apptStmt->fetchAll() as $row) {
                $todayAppointments[] = self::hydrateAppointment($db, $row);
            }
        }

        // 2. In-progress & awaiting-results medical records
        $recStmt = $db->prepare(
            "SELECT mr.medical_record_id, mr.record_number, mr.consultation_date, mr.record_status,
                    mr.chief_complaint, mr.updated_at, mr.attending_employee_id, mr.pet_id,
                    mr.appointment_id, COALESCE(appt.is_walk_in, 0) AS is_walk_in,
                    appt.walk_in_claimed_at,
                    p.pet_name, p.species, p.breed,
                    CONCAT(c.first_name, ' ', c.last_name) AS owner_name,
                    COALESCE(
                        NULLIF(TRIM(CONCAT(e.first_name, ' ', e.last_name)), ''),
                        IF(appt.walk_in_claimed_at IS NOT NULL, (
                            SELECT COALESCE(NULLIF(TRIM(CONCAT(e2.first_name, ' ', e2.last_name)), ''), ua2.email)
                            FROM user_account ua2
                            LEFT JOIN employee e2 ON e2.user_account_id = ua2.user_account_id
                            WHERE ua2.user_account_id = COALESCE(mr.updated_by_user_id, mr.created_by_user_id)
                              AND ua2.is_super_admin = 1
                            ORDER BY e2.employee_id ASC
                            LIMIT 1
                        ), NULL)
                    ) AS attending_name,
                    (SELECT COUNT(*) FROM medical_diagnostic_test mdt
                     WHERE mdt.medical_record_id = mr.medical_record_id
                       AND mdt.status IN ('PENDING', 'IN_PROGRESS')) AS pending_tests_count
             FROM medical_record mr
             JOIN pet p ON p.pet_id = mr.pet_id
             JOIN customer c ON c.customer_id = mr.customer_id
             LEFT JOIN appointment appt ON appt.appointment_id = mr.appointment_id AND appt.business_unit_id = mr.business_unit_id
             LEFT JOIN employee e ON e.employee_id = mr.attending_employee_id
             WHERE mr.business_unit_id = ?
               AND mr.record_status IN ('IN_PROGRESS', 'AWAITING_TEST_RESULTS')
             ORDER BY (mr.attending_employee_id IS NULL AND appt.walk_in_claimed_at IS NULL) DESC, (mr.attending_employee_id = ?) DESC, mr.updated_at DESC
             LIMIT 10"
        );
        $recStmt->execute([self::UNIT_ID, $vetEmpId ?? 0]);
        $inProgressRecords = $recStmt->fetchAll();

        // 3. Pending diagnostic results
        $diagStmt = $db->prepare(
            "SELECT mdt.diagnostic_test_id, mdt.medical_record_id, mdt.test_name, mdt.test_category,
                    mdt.status, mdt.ordered_at, mdt.is_abnormal, mdt.pet_id,
                    mr.record_number, p.pet_name, p.species,
                    CONCAT(c.first_name, ' ', c.last_name) AS owner_name
             FROM medical_diagnostic_test mdt
             JOIN medical_record mr ON mr.medical_record_id = mdt.medical_record_id
             JOIN pet p ON p.pet_id = mdt.pet_id
             JOIN customer c ON c.customer_id = mr.customer_id
             WHERE mdt.business_unit_id = ?
               AND mdt.status IN ('PENDING', 'IN_PROGRESS')
             ORDER BY mdt.ordered_at ASC
             LIMIT 8"
        );
        $diagStmt->execute([self::UNIT_ID]);
        $pendingDiagnostics = $diagStmt->fetchAll();

        // 4. Patients requiring attention
        $attentionPatients = [];
        $seenAttentionKeys = [];

        // 4a. Abnormal completed diagnostics not yet reviewed
        $abnStmt = $db->prepare(
            "SELECT mdt.diagnostic_test_id, mdt.medical_record_id, mdt.test_name, mdt.result_recorded_at,
                    mr.record_number, p.pet_id, p.pet_name, p.species,
                    CONCAT(c.first_name, ' ', c.last_name) AS owner_name
             FROM medical_diagnostic_test mdt
             JOIN medical_record mr ON mr.medical_record_id = mdt.medical_record_id
             JOIN pet p ON p.pet_id = mdt.pet_id
             JOIN customer c ON c.customer_id = mr.customer_id
             WHERE mdt.business_unit_id = ?
               AND mdt.status = 'COMPLETED'
               AND mdt.is_abnormal = 1
               AND mdt.reviewed_at IS NULL
             ORDER BY mdt.result_recorded_at DESC
             LIMIT 6"
        );
        $abnStmt->execute([self::UNIT_ID]);
        foreach ($abnStmt->fetchAll() as $ab) {
            $k = 'abn_' . $ab['diagnostic_test_id'];
            $seenAttentionKeys[$k] = true;
            $attentionPatients[] = [
                'priority' => 'high',
                'reason' => 'Abnormal result unreviewed: ' . $ab['test_name'],
                'pet_id' => (int)$ab['pet_id'],
                'pet_name' => $ab['pet_name'],
                'species' => $ab['species'],
                'owner_name' => $ab['owner_name'],
                'record_id' => (int)$ab['medical_record_id'],
                'record_number' => $ab['record_number'],
                'url' => '/vetclinic/vet/diagnostics?status=COMPLETED&abnormal=1',
                'action_label' => 'Review result',
            ];
        }

        // 4b. Charts in AWAITING_TEST_RESULTS where all ordered diagnostics are now COMPLETED
        $readyStmt = $db->prepare(
            "SELECT mr.medical_record_id, mr.record_number, mr.pet_id, p.pet_name, p.species,
                    CONCAT(c.first_name, ' ', c.last_name) AS owner_name
             FROM medical_record mr
             JOIN pet p ON p.pet_id = mr.pet_id
             JOIN customer c ON c.customer_id = mr.customer_id
             WHERE mr.business_unit_id = ?
               AND mr.record_status = 'AWAITING_TEST_RESULTS'
               AND EXISTS (
                   SELECT 1 FROM medical_diagnostic_test t1
                   WHERE t1.medical_record_id = mr.medical_record_id AND t1.status = 'COMPLETED'
               )
               AND NOT EXISTS (
                   SELECT 1 FROM medical_diagnostic_test t2
                   WHERE t2.medical_record_id = mr.medical_record_id AND t2.status IN ('PENDING', 'IN_PROGRESS')
               )
             ORDER BY mr.updated_at ASC
             LIMIT 6"
        );
        $readyStmt->execute([self::UNIT_ID]);
        foreach ($readyStmt->fetchAll() as $rd) {
            $attentionPatients[] = [
                'priority' => 'medium',
                'reason' => 'All diagnostics completed — ready to review & finalize',
                'pet_id' => (int)$rd['pet_id'],
                'pet_name' => $rd['pet_name'],
                'species' => $rd['species'],
                'owner_name' => $rd['owner_name'],
                'record_id' => (int)$rd['medical_record_id'],
                'record_number' => $rd['record_number'],
                'url' => '/vet/clinical/consultations/' . (int)$rd['medical_record_id'],
                'action_label' => 'Open chart',
            ];
        }

        // 4c. Today's In Progress consultations needing clinical charting
        foreach ($todayAppointments as $ta) {
            if (($ta['status_name'] ?? '') === 'In Progress') {
                $firstPet = $ta['pets'][0] ?? null;
                $recId = (int)($ta['medical_record_id'] ?? 0);
                $attentionPatients[] = [
                    'priority' => 'medium',
                    'reason' => $recId > 0 ? 'Consultation in progress — chart open' : 'Consultation in progress — no chart started yet',
                    'pet_id' => $firstPet ? (int)$firstPet['pet_id'] : 0,
                    'pet_name' => $ta['pet_summary'],
                    'species' => $firstPet ? (string)($firstPet['species'] ?? '') : '',
                    'owner_name' => $ta['customer_name'],
                    'record_id' => $recId,
                    'record_number' => (string)($ta['record_number'] ?? ''),
                    'url' => $recId > 0
                        ? '/vet/clinical/consultations/' . $recId
                        : '/vetclinic/vet/appointments/' . (int)$ta['appointment_id'],
                    'action_label' => $recId > 0 ? 'Continue chart' : 'Open consultation',
                ];
            }
        }

        // 5. Recent clinical activity from audit_log (strictly Unit 2 clinical actions)
        $actStmt = $db->prepare(
            "SELECT al.log_id, al.action_code, al.target_type, al.target_id, al.summary, al.created_at,
                    COALESCE(CONCAT(e.first_name, ' ', e.last_name), ua.email, 'Veterinarian') AS actor_name
             FROM audit_log al
             LEFT JOIN user_account ua ON ua.user_account_id = al.actor_user_id
             LEFT JOIN employee e ON e.user_account_id = ua.user_account_id
             WHERE al.business_unit_id = ?
               AND al.action_code LIKE 'vetclinic.clinical.%'
             ORDER BY al.created_at DESC, al.log_id DESC
             LIMIT 10"
        );
        $actStmt->execute([self::UNIT_ID]);
        $recentActivity = [];
        foreach ($actStmt->fetchAll() as $actRow) {
            $tType = (string)($actRow['target_type'] ?? '');
            $tId = (int)($actRow['target_id'] ?? 0);
            $actRow['target_url'] = match (true) {
                $tType === 'medical_record' && $tId > 0 => '/vet/clinical/consultations/' . $tId,
                $tType === 'appointment' && $tId > 0 => '/vetclinic/vet/appointments/' . $tId,
                $tType === 'medical_diagnostic_test' => '/vetclinic/vet/diagnostics',
                $tType === 'medical_prescription' => '/vetclinic/vet/prescriptions',
                default => null,
            };
            $recentActivity[] = $actRow;
        }

        // 6. Summary counts
        $awaitingCheckInCount = 0;
        $activeOrCheckedInCount = 0;
        foreach ($todayAppointments as $taRow) {
            $taSt = (string)($taRow['status_name'] ?? '');
            if (in_array($taSt, ['Confirmed', 'Pending'], true)) {
                $awaitingCheckInCount++;
            } elseif (in_array($taSt, ['Checked-In', 'In Progress'], true)) {
                $activeOrCheckedInCount++;
            }
        }
        $counts = [
            'today_appointments' => count($todayAppointments),
            'awaiting_check_in' => $awaitingCheckInCount,
            'active_or_checked_in' => $activeOrCheckedInCount,
            'in_progress_records' => (int)$db->query("SELECT COUNT(*) FROM medical_record WHERE business_unit_id = 2 AND record_status = 'IN_PROGRESS'")->fetchColumn(),
            'awaiting_results_records' => (int)$db->query("SELECT COUNT(*) FROM medical_record WHERE business_unit_id = 2 AND record_status = 'AWAITING_TEST_RESULTS'")->fetchColumn(),
            'pending_diagnostics' => (int)$db->query("SELECT COUNT(*) FROM medical_diagnostic_test WHERE business_unit_id = 2 AND status IN ('PENDING', 'IN_PROGRESS')")->fetchColumn(),
            'active_prescriptions' => (int)$db->query("SELECT COUNT(*) FROM medical_prescription WHERE business_unit_id = 2 AND rx_status = 'ACTIVE'")->fetchColumn(),
            'attention_count' => count($attentionPatients),
        ];

        return [
            'today_appointments' => $todayAppointments,
            'attention_patients' => array_slice($attentionPatients, 0, 8),
            'in_progress_records' => $inProgressRecords,
            'pending_diagnostics' => $pendingDiagnostics,
            'recent_activity' => $recentActivity,
            'counts' => $counts,
        ];
    }

    // =========================================================================
    // 2. APPOINTMENTS (ASSIGNED TO VETERINARIAN)
    // =========================================================================

    public static function listAppointments(PDO $db, ?int $vetEmpId, bool $isSuper, array $filters = [], bool $isAssistantScoped = false, ?int $assistantUserId = null): array
    {
        $viewMode = (!$isAssistantScoped && ($filters['view'] ?? 'list') === 'calendar') ? 'calendar' : 'list';
        $statusFilter = trim((string)($filters['status'] ?? ''));
        $search = trim((string)($filters['q'] ?? ''));
        $dateRange = trim((string)($filters['range'] ?? 'upcoming'));

        // Build 7-day calendar window matching Pet Salon & Vet Receptionist weekly calendars (Mon–Sun)
        $today = new \DateTimeImmutable('today');
        $dow = (int)$today->format('N'); // 1=Mon .. 7=Sun
        $todayWeekStartObj = $today->modify('-' . ($dow - 1) . ' days');

        $weekStartParam = trim((string)($filters['start'] ?? ''));
        $monthParam = trim((string)($filters['month'] ?? ''));
        $startDt = $todayWeekStartObj;
        if ($weekStartParam !== '' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $weekStartParam)) {
            try {
                $parsed = new \DateTimeImmutable($weekStartParam);
                if ($parsed->format('Y-m-d') === $weekStartParam) {
                    $startDt = $parsed;
                }
            } catch (\Throwable $e) {
                $startDt = $todayWeekStartObj;
            }
        } elseif ($monthParam !== '' && preg_match('/^\d{4}-\d{2}$/', $monthParam)) {
            $firstOfMonthStr = $monthParam . '-01';
            try {
                $parsed = new \DateTimeImmutable($firstOfMonthStr);
                if ($parsed->format('Y-m-d') === $firstOfMonthStr) {
                    $startDt = $parsed;
                }
            } catch (\Throwable $e) {
                $startDt = $todayWeekStartObj;
            }
        }
        $endDt = $startDt->modify('+6 days');
        $todayIso = $today->format('Y-m-d');
        $weekDays = [];
        $dateIndexMap = [];
        for ($i = 0; $i < 7; $i++) {
            $d = $startDt->modify("+$i days");
            $iso = $d->format('Y-m-d');
            $dateIndexMap[$iso] = $i;
            $weekDays[] = [
                'date' => $iso,
                'dow' => $d->format('D'),
                'day_short' => $d->format('D'),
                'day_label' => $d->format('M j'),
                'day_num' => $d->format('j'),
                'month_short' => $d->format('M'),
                'is_today' => $iso === $todayIso,
            ];
        }

        $sql = "SELECT a.appointment_id, a.business_unit_id, a.preferred_date, a.preferred_time,
                       a.appointment_begin, a.appointment_end, a.notes, a.created_at,
                       a.is_walk_in, a.walk_in_arrived_at, a.walk_in_claimed_at,
                       st.status_name,
                       c.customer_id, CONCAT(c.first_name, ' ', c.last_name) AS customer_name,
                       c.phone AS customer_phone, ua.email AS customer_email,
                       si.invoice_status
                FROM appointment a
                JOIN appointment_status st ON st.appointment_status_id = a.appointment_status_id
                JOIN customer c ON c.customer_id = a.customer_id
                LEFT JOIN user_account ua ON ua.user_account_id = c.user_account_id
                LEFT JOIN service_invoice si ON si.appointment_id = a.appointment_id
                WHERE a.business_unit_id = ?
                  AND a.appointment_type = 'medical'";
        $params = [self::UNIT_ID];

        if ($isAssistantScoped) {
            if ($vetEmpId === null || $vetEmpId <= 0) {
                $sql .= " AND 1 = 0";
            } elseif ($assistantUserId !== null && $assistantUserId > 0) {
                // Only show appointments where this Vet Assistant actually entered the Appointment ID
                // (or started walk-in intake), recorded via added_by_user_id = their own user_account_id.
                $sql .= " AND EXISTS (
                            SELECT 1
                            FROM clinical_encounter ce_va
                            JOIN consultation_participants cp_va
                              ON cp_va.encounter_id = ce_va.encounter_id
                             AND cp_va.business_unit_id = ce_va.business_unit_id
                            WHERE ce_va.appointment_id = a.appointment_id
                              AND ce_va.business_unit_id = 2
                              AND cp_va.employee_id = ?
                              AND cp_va.added_by_user_id = ?
                          )";
                $params[] = $vetEmpId;
                $params[] = $assistantUserId;
            } else {
                $sql .= " AND EXISTS (
                            SELECT 1
                            FROM clinical_encounter ce_va
                            JOIN consultation_participants cp_va
                              ON cp_va.encounter_id = ce_va.encounter_id
                             AND cp_va.business_unit_id = ce_va.business_unit_id
                            WHERE ce_va.appointment_id = a.appointment_id
                              AND ce_va.business_unit_id = 2
                              AND cp_va.employee_id = ?
                          )";
                $params[] = $vetEmpId;
            }
        } else {
            $sql .= " AND NOT (a.is_walk_in = 1 AND a.walk_in_claimed_at IS NULL)";
            if (!$isSuper && $vetEmpId !== null) {
                $sql .= " AND (
                            st.status_name IN ('Confirmed', 'Checked-In', 'In Progress')
                            OR EXISTS (
                                SELECT 1 FROM appointment_pet ap
                                JOIN performed_service ps ON ps.appointment_pet_id = ap.appointment_pet_id
                                WHERE ap.appointment_id = a.appointment_id
                                  AND ps.performer_employee_id = ?
                                  AND ps.performed_status <> 'cancelled'
                            )
                          )";
                $params[] = $vetEmpId;
            }
        }

        if ($viewMode === 'calendar') {
            $sql .= " AND a.preferred_date BETWEEN ? AND ?";
            $params[] = $startDt->format('Y-m-d');
            $params[] = $endDt->format('Y-m-d');
        } else {
            if ($dateRange === 'today') {
                $sql .= " AND a.preferred_date = CURDATE()";
            } elseif ($dateRange === 'upcoming') {
                $sql .= " AND a.preferred_date >= CURDATE() AND st.status_name NOT IN ('Cancelled', 'Rejected', 'Expired', 'No-Show')";
            } elseif ($dateRange === 'past') {
                $sql .= " AND a.preferred_date < CURDATE()";
            }
        }

        if ($statusFilter !== '') {
            $sql .= " AND st.status_name = ?";
            $params[] = $statusFilter;
        }

        if ($search !== '') {
            $like = '%' . $search . '%';
            $sql .= " AND (
                        CONCAT(c.first_name, ' ', c.last_name) LIKE ?
                        OR a.notes LIKE ?
                        OR CAST(a.appointment_id AS CHAR) LIKE ?
                        OR EXISTS (
                            SELECT 1 FROM appointment_pet ap2
                            JOIN pet p2 ON p2.pet_id = ap2.pet_id
                            WHERE ap2.appointment_id = a.appointment_id AND p2.pet_name LIKE ?
                        )
                      )";
            array_push($params, $like, $like, $like, $like);
        }

        $sql .= $dateRange === 'past'
            ? " ORDER BY a.preferred_date DESC, COALESCE(TIME(a.appointment_begin), a.preferred_time, '09:00:00') DESC"
            : " ORDER BY CASE
                    WHEN st.status_name = 'In Progress' THEN 0
                    WHEN st.status_name = 'Checked-In' THEN 1
                    WHEN st.status_name = 'Confirmed' THEN 2
                    WHEN st.status_name = 'Pending' THEN 3
                    WHEN st.status_name = 'Completed' THEN 4
                    WHEN st.status_name = 'Expired' THEN 5
                    WHEN st.status_name = 'No-Show' THEN 6
                    ELSE 7
                END, a.preferred_date ASC, COALESCE(TIME(a.appointment_begin), a.preferred_time, '09:00:00') ASC, a.appointment_id ASC";

        $stmt = $db->prepare($sql);
        $stmt->execute($params);
        $rows = [];
        $byDate = [];
        foreach ($weekDays as $wd) {
            $byDate[$wd['date']] = [];
        }
        $gridStartHour = 8;
        $gridEndHour = 20;
        foreach ($stmt->fetchAll() as $raw) {
            $hydrated = self::hydrateAppointment($db, $raw);

            // Compute start/end minutes, time coverage, and Pet Salon-matching status color class
            $rawTime = !empty($raw['appointment_begin'])
                ? date('H:i:s', strtotime((string)$raw['appointment_begin']))
                : (string)($raw['preferred_time'] ?: '09:00:00');
            $parts = explode(':', $rawTime);
            $startMinutes = ((int)($parts[0] ?? 9) * 60) + (int)($parts[1] ?? 0);
            $durMins = max(15, (int)($hydrated['duration_minutes'] ?? 30));
            $endMinutes = min(24 * 60, $startMinutes + $durMins);
            $startFmt = date('g:i A', mktime((int)floor($startMinutes / 60), $startMinutes % 60, 0));
            $endFmt = date('g:i A', mktime((int)floor($endMinutes / 60), $endMinutes % 60, 0));

            $stName = (string)($hydrated['status_name'] ?? 'Pending');
            $colorClass = match ($stName) {
                'Confirmed' => 'cal-status-green',
                'Checked-In' => 'cal-status-teal',
                'In Progress', 'Awaiting Customer Response' => 'cal-status-yellow',
                'Rejected', 'Cancelled', 'Expired', 'No-Show' => 'cal-status-red',
                default => 'cal-status-transparent',
            };
            $badgeClass = match ($stName) {
                'Confirmed', 'Completed' => 'ok',
                'Checked-In' => 'info',
                'In Progress', 'Awaiting Customer Response', 'Pending' => 'warn',
                'Rejected', 'Cancelled', 'Expired', 'No-Show' => 'err',
                default => '',
            };

            $hydrated['start_minutes'] = $startMinutes;
            $hydrated['end_minutes'] = $endMinutes;
            $hydrated['time_coverage'] = "{$startFmt} - {$endFmt}";
            $hydrated['color_class'] = $colorClass;
            $hydrated['badge_class'] = $badgeClass;
            $hydrated['day_index'] = $dateIndexMap[(string)$hydrated['preferred_date']] ?? 0;

            $rows[] = $hydrated;
            $dKey = (string)$hydrated['preferred_date'];
            if (isset($byDate[$dKey])) {
                $apptStartHour = (int)floor($startMinutes / 60);
                $apptEndHour = (int)ceil($endMinutes / 60);
                if ($apptStartHour < $gridStartHour) {
                    $gridStartHour = max(0, $apptStartHour);
                }
                if ($apptEndHour > $gridEndHour) {
                    $gridEndHour = min(24, $apptEndHour);
                }
                $byDate[$dKey][] = $hydrated;
            }
        }

        $gridHeightPx = ($gridEndHour - $gridStartHour) * 60;
        foreach ($byDate as $dKey => &$dayList) {
            usort($dayList, static function (array $a, array $b): int {
                if ($a['start_minutes'] !== $b['start_minutes']) {
                    return $a['start_minutes'] <=> $b['start_minutes'];
                }
                return (int)$a['appointment_id'] <=> (int)$b['appointment_id'];
            });
            // Greedy overlap column assignment per overlapping cluster
            $clusters = [];
            $currentCluster = [];
            $clusterEnd = -1;
            foreach ($dayList as $item) {
                $item['top_px'] = max(0, $item['start_minutes'] - ($gridStartHour * 60));
                $item['height_px'] = max(38, $item['end_minutes'] - $item['start_minutes']);
                if ($currentCluster === [] || $item['start_minutes'] < $clusterEnd) {
                    $currentCluster[] = $item;
                    $clusterEnd = max($clusterEnd, $item['end_minutes']);
                } else {
                    $clusters[] = $currentCluster;
                    $currentCluster = [$item];
                    $clusterEnd = $item['end_minutes'];
                }
            }
            if ($currentCluster !== []) {
                $clusters[] = $currentCluster;
            }
            $laidOut = [];
            foreach ($clusters as $cluster) {
                $colEnds = [];
                $assigned = [];
                foreach ($cluster as $item) {
                    $placedCol = null;
                    foreach ($colEnds as $cIdx => $cEnd) {
                        if ($item['start_minutes'] >= $cEnd) {
                            $placedCol = $cIdx;
                            $colEnds[$cIdx] = $item['end_minutes'];
                            break;
                        }
                    }
                    if ($placedCol === null) {
                        $placedCol = count($colEnds);
                        $colEnds[] = $item['end_minutes'];
                    }
                    $item['overlap_col_index'] = $placedCol;
                    $assigned[] = $item;
                }
                $totalCols = max(1, count($colEnds));
                foreach ($assigned as $item) {
                    $item['overlap_total_cols'] = $totalCols;
                    $laidOut[] = $item;
                }
            }
            $dayList = $laidOut;
        }
        unset($dayList);

        $startDateStr = $startDt->format('Y-m-d');
        $endDateStr = $endDt->format('Y-m-d');
        if ($startDt->format('Y') !== $endDt->format('Y')) {
            $rangeLabel = $startDt->format('M j, Y') . ' – ' . $endDt->format('M j, Y');
        } elseif ($startDt->format('m') !== $endDt->format('m')) {
            $rangeLabel = $startDt->format('M j') . ' – ' . $endDt->format('M j, Y');
        } else {
            $rangeLabel = $startDt->format('M j') . ' – ' . $endDt->format('j, Y');
        }

        return [
            'view_mode' => $viewMode,
            'appointments' => $rows,
            'week_days' => $weekDays,
            'by_date' => $byDate,
            'week_start' => $startDateStr,
            'prev_week' => $startDt->modify('-7 days')->format('Y-m-d'),
            'next_week' => $startDt->modify('+7 days')->format('Y-m-d'),
            'today_week' => $todayWeekStartObj->format('Y-m-d'),
            'is_current_week' => ($todayIso >= $startDateStr && $todayIso <= $endDateStr),
            'month_picker_value' => $startDt->format('Y-m'),
            'range_label' => $rangeLabel,
            'grid_start_hour' => $gridStartHour,
            'grid_end_hour' => $gridEndHour,
            'grid_height_px' => $gridHeightPx,
        ];
    }

    /**
     * Fetch single appointment detail with strict unit & assignment check.
     * Returns ['ok' => bool, 'code' => int, 'appointment' => ?array, 'error' => ?string]
     */
    public static function getAppointmentDetail(PDO $db, int $appointmentId, ?int $vetEmpId, bool $isSuper, bool $isAssistantScoped = false): array
    {
        $stmt = $db->prepare(
            "SELECT a.appointment_id, a.business_unit_id, a.preferred_date, a.preferred_time,
                    a.appointment_begin, a.appointment_end, a.notes, a.created_at,
                    a.is_walk_in, a.walk_in_arrived_at, a.walk_in_claimed_at,
                    st.status_name,
                    c.customer_id, CONCAT(c.first_name, ' ', c.last_name) AS customer_name,
                    c.phone AS customer_phone, ua.email AS customer_email,
                    si.invoice_id, si.invoice_status, si.total_amount AS invoice_total
             FROM appointment a
             JOIN appointment_status st ON st.appointment_status_id = a.appointment_status_id
             JOIN customer c ON c.customer_id = a.customer_id
             LEFT JOIN user_account ua ON ua.user_account_id = c.user_account_id
             LEFT JOIN service_invoice si ON si.appointment_id = a.appointment_id
             WHERE a.appointment_id = ? AND a.business_unit_id = ? AND a.appointment_type = 'medical'
             LIMIT 1"
        );
        $stmt->execute([$appointmentId, self::UNIT_ID]);
        $row = $stmt->fetch();
        if (!$row) {
            return ['ok' => false, 'code' => 404, 'appointment' => null, 'error' => 'Appointment not found.'];
        }

        if ($isAssistantScoped) {
            if (!self::isAssistantInvolvedInAppointment($db, $appointmentId, $vetEmpId)) {
                return ['ok' => false, 'code' => 403, 'appointment' => null, 'error' => 'You do not have access to this appointment. Enter its Appointment ID in Open Active Chart to join an active consultation.'];
            }
        } elseif (!$isSuper && $vetEmpId !== null && !in_array((string)$row['status_name'], ['Confirmed', 'Checked-In', 'In Progress'], true)) {
            $chk = $db->prepare(
                "SELECT 1 FROM appointment_pet ap
                 JOIN performed_service ps ON ps.appointment_pet_id = ap.appointment_pet_id
                 WHERE ap.appointment_id = ?
                   AND ps.performer_employee_id = ?
                   AND ps.performed_status <> 'cancelled'
                 LIMIT 1"
            );
            $chk->execute([$appointmentId, $vetEmpId]);
            if (!$chk->fetchColumn()) {
                return ['ok' => false, 'code' => 403, 'appointment' => null, 'error' => 'You are not assigned to this veterinary appointment.'];
            }
        }

        $hydrated = self::hydrateAppointment($db, $row);

        // Fetch Visits associated with this appointment
        $mrStmt = $db->prepare(
            "SELECT ce.encounter_id, ce.encounter_id AS visit_id, ce.visit_number,
                    mr.medical_record_id, mr.record_number, ce.pet_id,
                    ce.visit_status AS record_status, ce.attending_employee_id,
                    DATE(ce.encounter_started_at) AS consultation_date, ce.chief_complaint, ce.updated_at,
                    p.pet_name,
                    CONCAT(att.first_name, ' ', att.last_name) AS attending_name
             FROM clinical_encounter ce
             JOIN medical_record mr
               ON mr.medical_record_id = ce.medical_record_id
              AND mr.business_unit_id = ce.business_unit_id
             JOIN pet p ON p.pet_id = ce.pet_id
             LEFT JOIN employee att ON att.employee_id = ce.attending_employee_id
             WHERE ce.appointment_id = ? AND ce.business_unit_id = ?
             ORDER BY ce.encounter_id DESC"
        );
        $mrStmt->execute([$appointmentId, self::UNIT_ID]);
        $hydrated['medical_records'] = $mrStmt->fetchAll();

        // Map pet_id -> existing record for quick button
        $recordsByPet = [];
        foreach ($hydrated['medical_records'] as $mr) {
            $pid = (int)$mr['pet_id'];
            if (!isset($recordsByPet[$pid])) {
                $recordsByPet[$pid] = $mr;
            }
        }
        $hydrated['records_by_pet'] = $recordsByPet;

        return ['ok' => true, 'code' => 200, 'appointment' => $hydrated, 'error' => null];
    }

    /**
     * Transition a Confirmed Unit-2 medical appointment to Checked-In.
     * Allowed for checked-in Receptionist 2, BM2/Super Admin, and checked-in Clinicians
     * (Veterinarians, Vet Nurses, Vet Assistants).
     * Strictly rejects No-Show and any non-Confirmed status with 422.
     *
     * @return array{ok:bool, code:int, error:?string}
     */
    public static function checkInAppointment(
        PDO $db,
        int $appointmentId,
        int $actorUserId,
        ?int $actorEmployeeId
    ): array {
        $statusIdStmt = $db->prepare("SELECT appointment_status_id FROM appointment_status WHERE status_name = 'Checked-In' LIMIT 1");
        $statusIdStmt->execute();
        $checkedInStatusId = (int)$statusIdStmt->fetchColumn();
        if ($checkedInStatusId <= 0) {
            return ['ok' => false, 'code' => 500, 'error' => 'Appointment status "Checked-In" is not configured.'];
        }

        $db->beginTransaction();
        try {
            $lockStmt = $db->prepare(
                "SELECT a.appointment_id, a.business_unit_id, a.appointment_type, a.is_walk_in, st.status_name
                 FROM appointment a
                 JOIN appointment_status st ON st.appointment_status_id = a.appointment_status_id
                 WHERE a.appointment_id = ? AND a.business_unit_id = ? AND a.appointment_type = 'medical'
                 FOR UPDATE"
            );
            $lockStmt->execute([$appointmentId, self::UNIT_ID]);
            $row = $lockStmt->fetch();
            if (!$row) {
                $db->rollBack();
                return ['ok' => false, 'code' => 404, 'error' => 'Veterinary Clinic appointment not found.'];
            }

            $currentStatus = (string)$row['status_name'];
            if ($currentStatus === 'No-Show') {
                $db->rollBack();
                return ['ok' => false, 'code' => 422, 'error' => 'No-Show appointments cannot be checked in.'];
            }
            if ($currentStatus === 'Checked-In') {
                $db->rollBack();
                return ['ok' => false, 'code' => 422, 'error' => 'Appointment is already marked as Checked-In.'];
            }
            if ($currentStatus !== 'Confirmed') {
                $db->rollBack();
                return ['ok' => false, 'code' => 422, 'error' => "Only Confirmed appointments can be checked in (current status: {$currentStatus})."];
            }

            $db->prepare(
                "UPDATE appointment
                 SET appointment_status_id = ?,
                     checked_in_at = UTC_TIMESTAMP(),
                     checked_in_by_user_id = ?,
                     checked_in_by_employee_id = ?,
                     updated_at = NOW()
                 WHERE appointment_id = ? AND business_unit_id = ? AND appointment_type = 'medical'"
            )->execute([
                $checkedInStatusId,
                $actorUserId > 0 ? $actorUserId : null,
                ($actorEmployeeId !== null && $actorEmployeeId > 0) ? $actorEmployeeId : null,
                $appointmentId,
                self::UNIT_ID,
            ]);

            Audit::record(
                $db,
                'vetclinic.appointment.checked_in',
                "Checked in appointment #{$appointmentId} (Confirmed -> Checked-In).",
                self::UNIT_ID,
                $actorUserId,
                $actorEmployeeId,
                'Confirmed',
                'Checked-In',
                'appointment',
                $appointmentId
            );

            $db->commit();
            return ['ok' => true, 'code' => 200, 'error' => null];
        } catch (\Throwable $e) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            return ['ok' => false, 'code' => 500, 'error' => 'Unable to check in appointment: ' . $e->getMessage()];
        }
    }

    /**
     * Transition a Confirmed scheduled (non-walk-in) Unit-2 medical appointment to No-Show.
     * Walk-in appointments are strictly immune and always rejected with 422.
     *
     * @return array{ok:bool, code:int, error:?string}
     */
    public static function markNoShow(
        PDO $db,
        int $appointmentId,
        int $actorUserId,
        ?int $actorEmployeeId,
        string $reason = ''
    ): array {
        $statusIdStmt = $db->prepare("SELECT appointment_status_id FROM appointment_status WHERE status_name = 'No-Show' LIMIT 1");
        $statusIdStmt->execute();
        $noShowStatusId = (int)$statusIdStmt->fetchColumn();
        if ($noShowStatusId <= 0) {
            return ['ok' => false, 'code' => 500, 'error' => 'Appointment status "No-Show" is not configured.'];
        }

        $cleanReason = self::nullableTrim($reason, 255);

        $db->beginTransaction();
        try {
            $lockStmt = $db->prepare(
                "SELECT a.appointment_id, a.business_unit_id, a.appointment_type,
                        a.customer_id, a.is_walk_in, a.notes, st.status_name
                 FROM appointment a
                 JOIN appointment_status st ON st.appointment_status_id = a.appointment_status_id
                 WHERE a.appointment_id = ? AND a.business_unit_id = ? AND a.appointment_type = 'medical'
                 FOR UPDATE"
            );
            $lockStmt->execute([$appointmentId, self::UNIT_ID]);
            $row = $lockStmt->fetch();
            if (!$row) {
                $db->rollBack();
                return ['ok' => false, 'code' => 404, 'error' => 'Veterinary Clinic appointment not found.'];
            }

            if ((int)$row['is_walk_in'] === 1) {
                $db->rollBack();
                return ['ok' => false, 'code' => 422, 'error' => 'Walk-in appointments cannot be marked as No-Show.'];
            }

            $currentStatus = (string)$row['status_name'];
            if ($currentStatus !== 'Confirmed') {
                $db->rollBack();
                return ['ok' => false, 'code' => 422, 'error' => "Only Confirmed scheduled appointments can be marked as No-Show (current status: {$currentStatus})."];
            }

            $db->prepare(
                "UPDATE appointment
                 SET appointment_status_id = ?,
                     no_show_at = UTC_TIMESTAMP(),
                     no_show_by_employee_id = ?,
                     no_show_reason = ?,
                     updated_at = NOW()
                 WHERE appointment_id = ? AND business_unit_id = ? AND appointment_type = 'medical'"
            )->execute([
                $noShowStatusId,
                ($actorEmployeeId !== null && $actorEmployeeId > 0) ? $actorEmployeeId : null,
                $cleanReason,
                $appointmentId,
                self::UNIT_ID,
            ]);

            $db->prepare(
                "UPDATE performed_service ps
                 JOIN appointment_pet ap ON ap.appointment_pet_id = ps.appointment_pet_id
                 SET ps.performed_status = 'cancelled', ps.updated_at = NOW()
                 WHERE ap.appointment_id = ? AND ps.performed_status = 'pending'"
            )->execute([$appointmentId]);

            $noteSuffix = $cleanReason !== null ? " Note: {$cleanReason}" : '';
            Audit::record(
                $db,
                'vetclinic.appointment.no_show',
                "Marked scheduled appointment #{$appointmentId} as No-Show.{$noteSuffix}",
                self::UNIT_ID,
                $actorUserId,
                $actorEmployeeId,
                'Confirmed',
                'No-Show',
                'appointment',
                $appointmentId
            );

            $notesData = json_decode((string)($row['notes'] ?? ''), true);
            $isGuest = is_array($notesData) && ($notesData['customer_type'] ?? '') === 'guest';
            if (!$isGuest && !empty($row['customer_id'])) {
                CustomerNotificationService::notifyAppointmentNoShow(
                    $db,
                    (int)$row['customer_id'],
                    $appointmentId,
                    self::UNIT_ID,
                    $cleanReason ?? ''
                );
            }

            $db->commit();
            return ['ok' => true, 'code' => 200, 'error' => null];
        } catch (\Throwable $e) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            return ['ok' => false, 'code' => 500, 'error' => 'Unable to mark appointment as No-Show: ' . $e->getMessage()];
        }
    }

    /**
     * Veterinarian-authorized consultation progression ONLY:
     * Checked-In -> In Progress, In Progress -> Completed.
     * Strictly rejects Confirmed -> In Progress and No-Show -> In Progress with 422.
     * Preserves Receptionist-only scheduling/approval and Billing separation.
     */
    public static function updateConsultationStatus(
        PDO $db,
        int $appointmentId,
        string $targetStatus,
        int $actorUserId,
        ?int $vetEmpId,
        bool $isSuper = false
    ): array {
        if ($targetStatus === 'In Progress') {
            // Both Veterinarians and Veterinary Nurses may transition Checked-In -> In Progress;
            // Vet Assistants and other roles are strictly blocked (403).
            $auth = VetClinicalAuthService::assertAttendingClinician(
                $db,
                $actorUserId,
                $vetEmpId,
                'start a scheduled clinical consultation'
            );
        } else {
            $auth = self::assertAuthorizedVeterinarianActor($db, $actorUserId, $vetEmpId);
        }
        if (!$auth['ok']) {
            return $auth;
        }

        $allowedTransitions = [
            'Checked-In' => ['In Progress'],
            'In Progress' => ['Completed'],
        ];

        // Even if actor happens to be a Super Admin who is ALSO an active Unit 2 vet,
        // consultation mutation strictly enforces assignment to that veterinarian.
        $detail = self::getAppointmentDetail($db, $appointmentId, $vetEmpId, false);
        if (!$detail['ok']) {
            return $detail;
        }
        $appt = $detail['appointment'];
        $currentStatus = (string)$appt['status_name'];

        if ($targetStatus === 'In Progress' && $currentStatus === 'Confirmed') {
            return [
                'ok' => false,
                'code' => 422,
                'error' => 'Appointment must be marked as Checked-In before starting a consultation.',
            ];
        }
        if ($currentStatus === 'No-Show') {
            return [
                'ok' => false,
                'code' => 422,
                'error' => 'No-Show appointments cannot be checked in or started as a consultation.',
            ];
        }
        if (!in_array($targetStatus, $allowedTransitions[$currentStatus] ?? [], true)) {
            return [
                'ok' => false,
                'code' => 422,
                'error' => "Appointment #$appointmentId cannot transition from $currentStatus to $targetStatus from the Veterinarian Workspace.",
            ];
        }

        $statusIdStmt = $db->prepare('SELECT appointment_status_id FROM appointment_status WHERE status_name = ? LIMIT 1');
        $statusIdStmt->execute([$targetStatus]);
        $targetStatusId = (int)$statusIdStmt->fetchColumn();
        if ($targetStatusId <= 0) {
            return ['ok' => false, 'code' => 500, 'error' => 'Target appointment status is not configured.'];
        }

        $db->beginTransaction();
        try {
            // Lock appointment row to prevent two Vets from starting the same Confirmed appointment simultaneously
            $lockStmt = $db->prepare(
                "SELECT st.status_name
                 FROM appointment a
                 JOIN appointment_status st ON st.appointment_status_id = a.appointment_status_id
                 WHERE a.appointment_id = ? AND a.business_unit_id = ? AND a.appointment_type = 'medical'
                 FOR UPDATE"
            );
            $lockStmt->execute([$appointmentId, self::UNIT_ID]);
            $lockedStatus = (string)$lockStmt->fetchColumn();
            if ($lockedStatus !== $currentStatus) {
                $db->rollBack();
                return [
                    'ok' => false,
                    'code' => 409,
                    'error' => "Appointment #$appointmentId status has already changed to {$lockedStatus}.",
                ];
            }

            if ($targetStatus === 'In Progress') {
                $db->prepare(
                    "UPDATE appointment
                     SET appointment_status_id = ?,
                         appointment_begin = COALESCE(appointment_begin, NOW()),
                         started_at = COALESCE(started_at, UTC_TIMESTAMP()),
                         updated_at = NOW()
                     WHERE appointment_id = ? AND business_unit_id = ? AND appointment_type = 'medical'"
                )->execute([$targetStatusId, $appointmentId, self::UNIT_ID]);

                // Assign the starting Veterinarian to all active pending performed_service rows on this appointment
                if ($vetEmpId !== null && $vetEmpId > 0) {
                    self::seedAndAssignVetPerformedServices($db, $appointmentId, $vetEmpId);
                }
            } else {
                $db->prepare(
                    "UPDATE appointment
                     SET appointment_status_id = ?, appointment_end = NOW(), updated_at = NOW()
                     WHERE appointment_id = ? AND business_unit_id = ? AND appointment_type = 'medical'"
                )->execute([$targetStatusId, $appointmentId, self::UNIT_ID]);

                // Mark assigned performed_service rows as completed (does NOT generate invoices or trigger payment)
                $db->prepare(
                    "UPDATE performed_service ps
                     JOIN appointment_pet ap ON ap.appointment_pet_id = ps.appointment_pet_id
                     JOIN appointment a ON a.appointment_id = ap.appointment_id
                     SET ps.performed_status = 'completed', ps.updated_at = NOW()
                     WHERE ap.appointment_id = ?
                       AND a.business_unit_id = ?
                       AND ps.performer_employee_id = ?
                       AND ps.performed_status = 'pending'"
                )->execute([$appointmentId, self::UNIT_ID, $vetEmpId]);
            }

            Audit::record(
                $db,
                'vetclinic.clinical.consultation_status',
                "Updated consultation #$appointmentId status from $currentStatus to $targetStatus.",
                self::UNIT_ID,
                $actorUserId,
                $vetEmpId,
                $currentStatus,
                $targetStatus,
                'appointment',
                $appointmentId
            );
            $db->commit();
            return ['ok' => true, 'code' => 200, 'error' => null];
        } catch (\Throwable $e) {
            $db->rollBack();
            return ['ok' => false, 'code' => 500, 'error' => 'Unable to update consultation status: ' . $e->getMessage()];
        }
    }

    private static function hydrateAppointment(PDO $db, array $row): array
    {
        $apptId = (int)$row['appointment_id'];
        $notesRaw = (string)($row['notes'] ?? '');
        $notesJson = json_decode($notesRaw, true);
        $isGuest = is_array($notesJson) && !empty($notesJson['walk_in']) && ($notesJson['customer_type'] ?? '') === 'guest';

        if ($isGuest) {
            $row['customer_name'] = trim((string)($notesJson['customer_name'] ?? 'Walk-in Guest'));
            $row['customer_phone'] = trim((string)($notesJson['customer_phone'] ?? ''));
            $row['clinical_notes_clean'] = trim((string)($notesJson['reason'] ?? ($notesJson['notes'] ?? '')));
        } else {
            $row['clinical_notes_clean'] = is_array($notesJson)
                ? trim((string)($notesJson['reason'] ?? ($notesJson['notes'] ?? '')))
                : $notesRaw;
        }

        // Pets
        $petStmt = $db->prepare(
            "SELECT p.pet_id, p.pet_name, p.species, p.breed, p.sex, p.date_of_birth, p.weight_kg, p.image_url, ap.appointment_pet_id
             FROM appointment_pet ap
             JOIN pet p ON p.pet_id = ap.pet_id
             WHERE ap.appointment_id = ?
             ORDER BY ap.appointment_pet_id ASC"
        );
        $petStmt->execute([$apptId]);
        $pets = $petStmt->fetchAll();
        $row['pets'] = $pets;
        $petNames = array_map(static fn(array $p): string => (string)$p['pet_name'], $pets);
        $row['pet_summary'] = $petNames !== [] ? implode(', ', $petNames) : 'Unassigned Patient';

        // Services & assigned clinicians (correlated per-pet occurrences, no Cartesian join)
        $services = \App\Models\AppointmentScheduleValidator::loadActiveServiceOccurrences($db, $apptId, true);
        $serviceNames = [];
        $clinicians = [];
        $seenSvc = [];
        foreach ($services as $sv) {
            $sid = (int)$sv['service_id'];
            if (!isset($seenSvc[$sid])) {
                $seenSvc[$sid] = true;
                $serviceNames[] = (string)$sv['service_name'];
            }
            if (!empty($sv['performer_name'])) {
                $cLabel = trim((string)$sv['performer_name']);
                if (!in_array($cLabel, $clinicians, true)) {
                    $clinicians[] = $cLabel;
                }
            }
        }
        $row['services'] = $services;
        $row['services_summary'] = $serviceNames !== [] ? implode(', ', $serviceNames) : 'Clinical Consultation';
        $row['assigned_clinicians'] = $clinicians;
        $row['duration_minutes'] = \App\Models\AppointmentScheduleValidator::sumOccurrenceDurationMinutes($services, 30);

        // Linked Visit summary (latest Visit for this appointment)
        $mrStmt = $db->prepare(
            "SELECT ce.encounter_id AS visit_id, ce.visit_number,
                    mr.medical_record_id, mr.record_number, ce.visit_status AS record_status,
                    ce.finalization_type, ce.attending_employee_id,
                    CONCAT(att.first_name, ' ', att.last_name) AS attending_name
             FROM clinical_encounter ce
             JOIN medical_record mr
               ON mr.medical_record_id = ce.medical_record_id
              AND mr.business_unit_id = ce.business_unit_id
             LEFT JOIN employee att ON att.employee_id = ce.attending_employee_id
             WHERE ce.appointment_id = ? AND ce.business_unit_id = ?
             ORDER BY ce.encounter_id DESC LIMIT 1"
        );
        $mrStmt->execute([$apptId, self::UNIT_ID]);
        $mr = $mrStmt->fetch();
        $row['medical_record_id'] = $mr ? (int)$mr['medical_record_id'] : null;
        $row['visit_id'] = $mr ? (int)$mr['visit_id'] : null;
        $row['visit_number'] = $mr ? (int)$mr['visit_number'] : null;
        $row['record_number'] = $mr ? (string)$mr['record_number'] : null;
        $row['record_status'] = $mr ? (string)$mr['record_status'] : null;
        $row['finalization_type'] = $mr ? ($mr['finalization_type'] ?? null) : null;
        $row['attending_employee_id'] = ($mr && !empty($mr['attending_employee_id'])) ? (int)$mr['attending_employee_id'] : null;
        $row['attending_name'] = ($mr && !empty($mr['attending_name'])) ? trim((string)$mr['attending_name']) : null;

        // Time formatting (strictly Asia/Manila; never display raw UTC appointment_begin as local time)
        $clinicTz = 'Asia/Manila';
        $isWalkIn = !empty($row['is_walk_in']);
        if ($isWalkIn && (!empty($row['walk_in_claimed_at']) || !empty($row['walk_in_arrived_at']))) {
            $utcRef = (string)(!empty($row['walk_in_claimed_at']) ? $row['walk_in_claimed_at'] : $row['walk_in_arrived_at']);
            $row['formatted_date'] = VetClinicalSettingsService::formatForClinic($utcRef, $clinicTz, 'M j, Y');
            $row['formatted_time'] = VetClinicalSettingsService::formatForClinic($utcRef, $clinicTz, 'g:i A');
        } else {
            $prefDateStr = (string)($row['preferred_date'] ?? '');
            $prefTimeStr = trim((string)($row['preferred_time'] ?? ''));
            if ($prefTimeStr === '' && !empty($row['appointment_begin'])) {
                $prefTimeStr = date('H:i:s', strtotime((string)$row['appointment_begin']));
            }
            if ($prefTimeStr === '') {
                $prefTimeStr = '09:00:00';
            }
            $row['formatted_date'] = $prefDateStr !== '' ? date('M j, Y', strtotime($prefDateStr)) : '—';
            $row['formatted_time'] = date('g:i A', strtotime($prefTimeStr));
        }

        return $row;
    }

    /**
     * List currently checked-in active Unit-2 clinical staff (Veterinarians, Vet Nurses, Vet Assistants)
     * excluding $excludeEmployeeId, for the optional "Add Employees Involved" modal step.
     *
     * @return array<int, array{employee_id:int, full_name:string, position:string, role_label:string, role_tier:string}>
     */
    public static function listCheckedInClinicalStaff(PDO $db, ?int $excludeEmployeeId = null): array
    {
        EmployeeAttendanceService::reconcileExpiredShifts($db);
        $todayManila = (new \DateTimeImmutable('now', new \DateTimeZone('Asia/Manila')))->format('Y-m-d');

        $clinicalRoles = array_values(array_unique(array_merge(
            VetClinicalAuthService::ROLES_VETERINARIAN,
            VetClinicalAuthService::ROLES_NURSE,
            VetClinicalAuthService::ROLES_ASSISTANT
        )));
        $ph = implode(',', array_fill(0, count($clinicalRoles), '?'));

        $sql = "SELECT DISTINCT e.employee_id, e.first_name, e.last_name, e.position,
                       GROUP_CONCAT(DISTINCT r.role_name) AS role_names
                FROM employee_attendance ea
                JOIN employee e
                  ON e.employee_id = ea.employee_id
                 AND e.business_unit_id = ?
                 AND e.employee_status = 'active'
                JOIN user_account ua
                  ON ua.user_account_id = e.user_account_id
                 AND ua.account_status = 'active'
                JOIN account_role ar
                  ON ar.user_account_id = ua.user_account_id
                 AND ar.business_unit_id = ?
                JOIN role r
                  ON r.role_id = ar.role_id
                 AND r.role_name IN ({$ph})
                WHERE ea.business_unit_id = ?
                  AND ea.attendance_date = ?
                  AND ea.check_out_time IS NULL
                  AND (? IS NULL OR e.employee_id <> ?)
                GROUP BY e.employee_id, e.first_name, e.last_name, e.position
                ORDER BY e.first_name ASC, e.last_name ASC";

        $params = array_merge(
            [self::UNIT_ID, self::UNIT_ID],
            $clinicalRoles,
            [self::UNIT_ID, $todayManila, $excludeEmployeeId, $excludeEmployeeId]
        );
        $stmt = $db->prepare($sql);
        $stmt->execute($params);

        $result = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $roles = array_filter(explode(',', (string)($row['role_names'] ?? '')));
            if (count(array_intersect($roles, VetClinicalAuthService::ROLES_VETERINARIAN)) > 0) {
                $tier = 'vet';
                $roleLabel = 'Veterinarian';
            } elseif (count(array_intersect($roles, VetClinicalAuthService::ROLES_NURSE)) > 0) {
                $tier = 'nurse';
                $roleLabel = 'Vet Nurse';
            } else {
                $tier = 'assistant';
                $roleLabel = 'Vet Assistant';
            }
            $empIdInt = (int)$row['employee_id'];
            $result[] = [
                'employee_id' => $empIdInt,
                'employee_code' => 'EMP-' . str_pad((string)$empIdInt, 4, '0', STR_PAD_LEFT),
                'full_name' => trim((string)$row['first_name'] . ' ' . (string)$row['last_name']),
                'position' => (string)$row['position'],
                'role_label' => $roleLabel,
                'role_tier' => $tier,
            ];
        }
        return $result;
    }

    /**
     * Save optional supporting clinical staff to consultation_participants without altering attending_employee_id.
     *
     * @param int[] $employeeIds
     */
    public static function saveConsultationParticipants(
        PDO $db,
        int $medicalRecordId,
        array $employeeIds,
        int $addedByUserId,
        ?int $encounterId = null
    ): int {
        $cleanIds = array_values(array_unique(array_filter(array_map('intval', $employeeIds), static fn(int $id): bool => $id > 0)));
        if ($cleanIds === [] || $medicalRecordId <= 0) {
            return 0;
        }

        // Verify all IDs are active, currently checked-in Unit-2 clinical employees
        EmployeeAttendanceService::reconcileExpiredShifts($db);
        $todayManila = (new \DateTimeImmutable('now', new \DateTimeZone('Asia/Manila')))->format('Y-m-d');
        $clinicalRoles = array_values(array_unique(array_merge(
            VetClinicalAuthService::ROLES_VETERINARIAN,
            VetClinicalAuthService::ROLES_NURSE,
            VetClinicalAuthService::ROLES_ASSISTANT
        )));
        $phIds = implode(',', array_fill(0, count($cleanIds), '?'));
        $phRoles = implode(',', array_fill(0, count($clinicalRoles), '?'));
        $validStmt = $db->prepare(
            "SELECT DISTINCT e.employee_id
             FROM employee_attendance ea
             JOIN employee e
               ON e.employee_id = ea.employee_id
              AND e.business_unit_id = ?
              AND e.employee_status = 'active'
             JOIN user_account ua
               ON ua.user_account_id = e.user_account_id
              AND ua.account_status = 'active'
             JOIN account_role ar
               ON ar.user_account_id = ua.user_account_id
              AND ar.business_unit_id = ?
             JOIN role r
               ON r.role_id = ar.role_id
              AND r.role_name IN ({$phRoles})
             WHERE ea.business_unit_id = ?
               AND ea.attendance_date = ?
               AND ea.check_out_time IS NULL
               AND e.employee_id IN ({$phIds})"
        );
        $validStmt->execute(array_merge(
            [self::UNIT_ID, self::UNIT_ID],
            $clinicalRoles,
            [self::UNIT_ID, $todayManila],
            $cleanIds
        ));
        $validIds = array_map('intval', $validStmt->fetchAll(PDO::FETCH_COLUMN));
        if ($validIds === []) {
            return 0;
        }

        if ($encounterId === null || $encounterId <= 0) {
            $eStmt = $db->prepare(
                "SELECT encounter_id FROM clinical_encounter WHERE medical_record_id = ? AND business_unit_id = ? ORDER BY visit_number DESC, encounter_id DESC LIMIT 1"
            );
            $eStmt->execute([$medicalRecordId, self::UNIT_ID]);
            $encounterId = (int)$eStmt->fetchColumn() ?: null;
        }

        $ins = $db->prepare(
            "INSERT IGNORE INTO consultation_participants (medical_record_id, encounter_id, business_unit_id, employee_id, added_by_user_id, created_at)
             VALUES (?, ?, ?, ?, ?, UTC_TIMESTAMP())"
        );
        $saved = 0;
        foreach ($validIds as $empId) {
            $ins->execute([$medicalRecordId, $encounterId, self::UNIT_ID, $empId, $addedByUserId > 0 ? $addedByUserId : null]);
            $saved += $ins->rowCount();
        }
        return $saved;
    }

    /**
     * List open consultations for a pet with human-readable status labels and Asia/Manila timestamps.
     */
    public static function listOpenConsultationsForPet(PDO $db, int $petId): array
    {
        if ($petId <= 0) {
            return [];
        }
        $stmt = $db->prepare(
            "SELECT mr.medical_record_id, mr.record_number, ce.encounter_id AS visit_id, ce.visit_number,
                    ce.visit_status AS record_status,
                    COALESCE(ce.initial_assessment_completed_at, ce.encounter_started_at) AS started_at_utc,
                    CONCAT(att.first_name, ' ', att.last_name) AS attending_name
             FROM clinical_encounter ce
             JOIN medical_record mr
               ON mr.medical_record_id = ce.medical_record_id
              AND mr.business_unit_id = ce.business_unit_id
             LEFT JOIN employee att ON att.employee_id = ce.attending_employee_id
             WHERE ce.pet_id = ?
               AND ce.business_unit_id = ?
               AND ce.visit_status IN ('IN_PROGRESS', 'AWAITING_TEST_RESULTS')
             ORDER BY ce.encounter_started_at DESC, ce.encounter_id DESC"
        );
        $stmt->execute([$petId, self::UNIT_ID]);
        $out = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $rawSt = (string)$r['record_status'];
            $mrId = (int)$r['medical_record_id'];
            $vId = (int)$r['visit_id'];
            $out[] = [
                'medical_record_id' => $mrId,
                'visit_id' => $vId,
                'visit_number' => (int)$r['visit_number'],
                'record_number' => (string)$r['record_number'],
                'status_label' => self::statusLabel($rawSt),
                'status_slug' => $rawSt === 'AWAITING_TEST_RESULTS' ? 'awaiting' : 'in-progress',
                'started_at_manila' => VetClinicalSettingsService::formatForClinic((string)$r['started_at_utc'], 'Asia/Manila', 'M j, Y · g:i A'),
                'attending_name' => !empty($r['attending_name']) ? trim((string)$r['attending_name']) : null,
                'url' => "/vet/clinical/consultations/{$mrId}?visit_id={$vId}",
            ];
        }
        return $out;
    }

    // =========================================================================
    // 2B. CLINICIAN QUALIFICATION, AVAILABILITY & ASSIGNMENT (UNIT 2)
    // =========================================================================

    public static function isClinicalPosition(string $position): bool
    {
        return in_array(trim($position), self::CLINICAL_POSITIONS, true);
    }

    public static function isDoctorPosition(string $position): bool
    {
        return in_array(trim($position), self::DOCTOR_POSITIONS, true);
    }

    public static function serviceRequiresDoctor(string $serviceName): bool
    {
        foreach (self::DOCTOR_REQUIRED_SERVICE_KEYWORDS as $kw) {
            if (stripos($serviceName, $kw) !== false) {
                return true;
            }
        }
        return false;
    }

    /**
     * Authoritative service-to-position qualification rule shared across automatic allocation,
     * Manager reassignment, and Manager confirmation.
     *
     * - Doctor positions (Lead/Associate Veterinarian) are qualified for all Veterinary medical services.
     * - Support clinical positions (Veterinary Nurse / Assistant) are qualified only when no active
     *   service on the appointment requires a doctor.
     * - Non-clinical positions (Receptionist, Manager, Inventory, SysAdmin) are never qualified.
     *
     * @param array<int, string> $serviceNames
     */
    public static function isPositionQualifiedForServiceNames(string $position, array $serviceNames): bool
    {
        if (!self::isClinicalPosition($position)) {
            return false;
        }
        if (self::isDoctorPosition($position)) {
            return true;
        }
        foreach ($serviceNames as $name) {
            if (self::serviceRequiresDoctor((string)$name)) {
                return false;
            }
        }
        return true;
    }

    /**
     * Load active (non-cancelled, non-declined) service names for an appointment.
     *
     * @return array<int, string>
     */
    public static function loadAppointmentServiceNamesForQualification(PDO $db, int $appointmentId): array
    {
        $occurrences = AppointmentScheduleValidator::loadActiveServiceOccurrences($db, $appointmentId, false);
        $names = [];
        foreach ($occurrences as $occ) {
            $n = trim((string)($occ['service_name'] ?? ''));
            if ($n !== '' && !in_array($n, $names, true)) {
                $names[] = $n;
            }
        }
        return $names;
    }

    /**
     * Load service names for a list of service IDs (used prior to appointment creation, e.g. walk-ins).
     *
     * @param array<int, int|string> $serviceIds
     * @return array<int, string>
     */
    public static function loadServiceNamesByIds(PDO $db, array $serviceIds): array
    {
        $cleanIds = array_values(array_unique(array_filter(array_map('intval', $serviceIds), static fn(int $id): bool => $id > 0)));
        if ($cleanIds === []) {
            return [];
        }
        $ph = implode(',', array_fill(0, count($cleanIds), '?'));
        $stmt = $db->prepare("SELECT service_name FROM service WHERE service_id IN ({$ph})");
        $stmt->execute($cleanIds);
        return array_values(array_filter(array_map('strval', $stmt->fetchAll(PDO::FETCH_COLUMN))));
    }

    /**
     * Validate that an employee ID belongs to an active Veterinary Clinic clinical employee
     * with an active, non-super-admin user account.
     *
     * @return array<string, mixed>|null
     */
    public static function validateActiveVetClinician(PDO $db, int $employeeId, int $unitId = self::UNIT_ID): ?array
    {
        if ($employeeId <= 0 || $unitId !== self::UNIT_ID) {
            return null;
        }

        $stmt = $db->prepare(
            "SELECT e.employee_id, e.first_name, e.last_name, e.position, e.employee_status,
                    ua.account_status, ua.is_super_admin
             FROM employee e
             JOIN user_account ua ON ua.user_account_id = e.user_account_id
             WHERE e.employee_id = ?
               AND e.business_unit_id = ?
             LIMIT 1"
        );
        $stmt->execute([$employeeId, $unitId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$row) {
            return null;
        }
        if (
            (string)($row['employee_status'] ?? '') !== 'active'
            || (string)($row['account_status'] ?? '') !== 'active'
            || !empty($row['is_super_admin'])
            || !self::isClinicalPosition((string)($row['position'] ?? ''))
        ) {
            return null;
        }

        return $row;
    }

    /**
     * Check whether a clinician already has an overlapping Confirmed or In Progress Veterinary Clinic
     * appointment on the given date/interval. Uses AppointmentScheduleValidator::calculateAppointmentDuration()
     * whenever an existing appointment has appointment_end IS NULL, and excludes cancelled performed_service rows.
     *
     * @return array{appointment_id: int, preferred_date: string, time_coverage: string}|null
     */
    public static function findClinicianConflict(
        PDO $db,
        int $unitId,
        int $employeeId,
        string $date,
        string $startTime,
        int $durationMinutes,
        int $excludeApptId = 0
    ): ?array {
        $cleanTime = preg_match('/^\d{1,2}:\d{2}$/', $startTime) ? ($startTime . ':00') : $startTime;
        $newStart = strtotime("{$date} {$cleanTime}");
        if ($newStart === false) {
            return null;
        }
        $newEnd = $newStart + (max(15, $durationMinutes) * 60);

        $conflictStmt = $db->prepare(
            "SELECT DISTINCT a.appointment_id, a.preferred_date, a.preferred_time, a.appointment_begin, a.appointment_end
             FROM performed_service ps
             JOIN appointment_pet ap ON ap.appointment_pet_id = ps.appointment_pet_id
             JOIN appointment a ON a.appointment_id = ap.appointment_id
             JOIN appointment_status st ON st.appointment_status_id = a.appointment_status_id
             WHERE a.business_unit_id = ?
               AND ps.performer_employee_id = ?
               AND ps.performed_status <> 'cancelled'
               AND a.preferred_date = ?
               AND a.appointment_id <> ?
               AND st.status_name IN ('Confirmed', 'Checked-In', 'In Progress')"
        );
        $conflictStmt->execute([$unitId, $employeeId, $date, $excludeApptId]);
        $existing = $conflictStmt->fetchAll(PDO::FETCH_ASSOC);

        foreach ($existing as $ex) {
            $eStart = !empty($ex['appointment_begin'])
                ? strtotime((string)$ex['appointment_begin'])
                : strtotime((string)$ex['preferred_date'] . ' ' . ((string)($ex['preferred_time'] ?: '09:00:00')));
            if ($eStart === false) {
                continue;
            }

            if (!empty($ex['appointment_end'])) {
                $eEnd = strtotime((string)$ex['appointment_end']);
            } else {
                $eDur = AppointmentScheduleValidator::calculateAppointmentDuration($db, (int)$ex['appointment_id'], 30);
                $eEnd = $eStart + ($eDur * 60);
            }

            if ($newStart < $eEnd && $eStart < $newEnd) {
                return [
                    'appointment_id' => (int)$ex['appointment_id'],
                    'preferred_date' => (string)$ex['preferred_date'],
                    'time_coverage' => date('g:i A', $eStart) . ' - ' . date('g:i A', $eEnd),
                ];
            }
        }

        return null;
    }

    /**
     * Select the highest-priority active, qualified, and conflict-free Veterinary Clinic clinician
     * for the requested services and time interval.
     *
     * Returns null when no qualified clinician is available (never falls back to a conflicted or
     * unqualified employee). Call inside a transaction after acquiring the business_settings lock.
     *
     * @param array<int, string> $serviceNames
     */
    public static function findAvailableQualifiedClinician(
        PDO $db,
        int $unitId,
        array $serviceNames,
        string $date,
        string $startTime,
        int $durationMinutes,
        int $excludeApptId = 0
    ): ?int {
        if ($unitId !== self::UNIT_ID) {
            return null;
        }

        $placeholders = implode(', ', array_fill(0, count(self::CLINICAL_POSITIONS), '?'));
        $cliniciansStmt = $db->prepare(
            "SELECT e.employee_id, e.first_name, e.last_name, e.position
             FROM employee e
             JOIN user_account ua ON ua.user_account_id = e.user_account_id
             WHERE e.business_unit_id = ?
               AND e.employee_status = 'active'
               AND ua.account_status = 'active'
               AND ua.is_super_admin = 0
               AND e.position IN ({$placeholders})
             ORDER BY FIELD(e.position, {$placeholders}), e.employee_id ASC"
        );
        $cliniciansStmt->execute(array_merge([$unitId], self::CLINICAL_POSITIONS, self::CLINICAL_POSITIONS));
        $candidates = $cliniciansStmt->fetchAll(PDO::FETCH_ASSOC);

        foreach ($candidates as $cand) {
            $pos = (string)($cand['position'] ?? '');
            if (!self::isPositionQualifiedForServiceNames($pos, $serviceNames)) {
                continue;
            }
            $empId = (int)$cand['employee_id'];
            if (self::findClinicianConflict($db, $unitId, $empId, $date, $startTime, $durationMinutes, $excludeApptId) === null) {
                return $empId;
            }
        }

        return null;
    }

    /**
     * Idempotently seed missing non-declined requested_pet_service rows into performed_service
     * (leaving existing performed_service rows intact) and assign (or clear when $employeeId is null)
     * performer_employee_id only on active (non-completed, non-cancelled) performed_service rows.
     */
    public static function seedAndAssignVetPerformedServices(PDO $db, int $appointmentId, ?int $employeeId): void
    {
        $seedStmt = $db->prepare(
            "INSERT INTO performed_service (
                 requested_pet_service_id, appointment_pet_id, service_id,
                 performed_price, quantity, performed_status, performer_employee_id
             )
             SELECT rps.requested_pet_service_id, rps.appointment_pet_id, rps.service_id,
                    rps.requested_price, 1, 'pending', ?
             FROM requested_pet_service rps
             JOIN appointment_pet ap ON ap.appointment_pet_id = rps.appointment_pet_id
             WHERE ap.appointment_id = ?
               AND rps.request_status <> 'declined'
               AND NOT EXISTS (
                   SELECT 1
                   FROM performed_service ps
                   WHERE ps.appointment_pet_id = rps.appointment_pet_id
                     AND (
                         ps.requested_pet_service_id = rps.requested_pet_service_id
                         OR (ps.requested_pet_service_id IS NULL AND ps.service_id = rps.service_id)
                     )
               )"
        );
        $seedStmt->execute([$employeeId, $appointmentId]);

        $updStmt = $db->prepare(
            "UPDATE performed_service ps
             JOIN appointment_pet ap ON ap.appointment_pet_id = ps.appointment_pet_id
             SET ps.performer_employee_id = ?, ps.updated_at = NOW()
             WHERE ap.appointment_id = ?
               AND ps.performed_status NOT IN ('completed', 'cancelled')"
        );
        $updStmt->execute([$employeeId, $appointmentId]);
    }

    // =========================================================================
    // 3. PATIENTS (VETERINARY CLINIC DIRECTORY & PROFILE)
    // =========================================================================

    public static function listPatients(PDO $db, string $scope = 'clinic', string $q = '', string $species = '', ?int $assistantEmployeeId = null): array
    {
        // Strictly scoped to Veterinary Clinic patients only:
        // 'clinic' (default): all established Veterinary Clinic patients (historical & active)
        // 'active_care': subset with an open medical record or upcoming Veterinary Clinic visit
        // When $assistantEmployeeId is provided (Vet Assistant), strictly scope to patients tied to
        // appointments/encounters this assistant was involved in via consultation_participants.
        $scope = $scope === 'active_care' ? 'active_care' : 'clinic';
        $q = trim($q);
        $species = trim($species);
        $vetPatientPredicate = self::vetClinicPatientExistsSql('p');
        $isAssistantScoped = ($assistantEmployeeId !== null);

        if ($isAssistantScoped && $assistantEmployeeId <= 0) {
            return [
                'patients' => [],
                'clinic_count' => 0,
                'active_care_count' => 0,
                'species_list' => [],
            ];
        }

        $assistantExistsSql = "EXISTS (
            SELECT 1
            FROM clinical_encounter ce_va
            JOIN consultation_participants cp_va
              ON cp_va.encounter_id = ce_va.encounter_id
             AND cp_va.business_unit_id = ce_va.business_unit_id
            WHERE ce_va.pet_id = p.pet_id
              AND ce_va.business_unit_id = 2
              AND cp_va.employee_id = ?
        )";

        $sql = "SELECT p.pet_id, p.pet_name, p.species, p.breed, p.sex, p.date_of_birth,
                       p.weight_kg, p.color_markings, p.image_url, p.notes, p.pet_status,
                       c.customer_id, CONCAT(c.first_name, ' ', c.last_name) AS owner_name,
                       c.phone AS owner_phone, ua.email AS owner_email,
                       (SELECT COUNT(*) FROM medical_record mr WHERE mr.pet_id = p.pet_id AND mr.customer_id = p.customer_id AND mr.business_unit_id = 2) AS record_count,
                       (SELECT MAX(mr.consultation_date) FROM medical_record mr WHERE mr.pet_id = p.pet_id AND mr.customer_id = p.customer_id AND mr.business_unit_id = 2) AS last_record_date,
                       (SELECT COUNT(*) FROM medical_diagnostic_test mdt WHERE mdt.pet_id = p.pet_id AND mdt.business_unit_id = 2 AND mdt.status IN ('PENDING','IN_PROGRESS')) AS pending_diagnostics,
                       (SELECT COUNT(*) FROM medical_prescription mp WHERE mp.pet_id = p.pet_id AND mp.customer_id = p.customer_id AND mp.business_unit_id = 2 AND mp.rx_status = 'ACTIVE') AS active_prescriptions,
                       (SELECT COUNT(DISTINCT a.appointment_id)
                        FROM appointment_pet ap
                        JOIN appointment a ON a.appointment_id = ap.appointment_id
                        WHERE ap.pet_id = p.pet_id
                          AND a.customer_id = p.customer_id
                          AND a.business_unit_id = 2
                          AND a.appointment_type = 'medical') AS vet_visit_count
                FROM pet p
                JOIN customer c ON c.customer_id = p.customer_id
                LEFT JOIN user_account ua ON ua.user_account_id = c.user_account_id
                WHERE p.pet_status <> 'inactive'
                  AND {$vetPatientPredicate}";
        $params = [];
        if ($isAssistantScoped) {
            $sql .= " AND {$assistantExistsSql}";
            $params[] = $assistantEmployeeId;
        }

        if ($scope === 'active_care') {
            $sql .= " AND (
                        EXISTS (
                            SELECT 1 FROM medical_record mr_act
                            WHERE mr_act.pet_id = p.pet_id
                              AND mr_act.customer_id = p.customer_id
                              AND mr_act.business_unit_id = 2
                              AND mr_act.record_status IN ('IN_PROGRESS', 'AWAITING_TEST_RESULTS')
                        )
                        OR EXISTS (
                            SELECT 1 FROM appointment_pet ap_act
                            JOIN appointment a_act ON a_act.appointment_id = ap_act.appointment_id
                            JOIN appointment_status st_act ON st_act.appointment_status_id = a_act.appointment_status_id
                            WHERE ap_act.pet_id = p.pet_id
                              AND a_act.customer_id = p.customer_id
                              AND a_act.business_unit_id = 2
                              AND a_act.appointment_type = 'medical'
                              AND a_act.preferred_date >= CURDATE()
                              AND st_act.status_name NOT IN ('Cancelled', 'Rejected', 'Completed', 'No-Show')
                        )
                      )";
        }

        if ($q !== '') {
            $like = '%' . $q . '%';
            $sql .= " AND (
                        p.pet_name LIKE ?
                        OR p.breed LIKE ?
                        OR p.species LIKE ?
                        OR CONCAT(c.first_name, ' ', c.last_name) LIKE ?
                        OR c.phone LIKE ?
                      )";
            array_push($params, $like, $like, $like, $like, $like);
        }

        if ($species !== '') {
            $sql .= " AND p.species = ?";
            $params[] = $species;
        }

        $sql .= " ORDER BY (last_record_date IS NULL) ASC, last_record_date DESC, p.pet_name ASC LIMIT 120";
        $stmt = $db->prepare($sql);
        $stmt->execute($params);
        $patients = $stmt->fetchAll();

        // Counts & species strictly scoped to Veterinary Clinic patients (and assistant involvement when scoped)
        $clinicCountSql = "SELECT COUNT(*) FROM pet p
             WHERE p.pet_status <> 'inactive'
               AND {$vetPatientPredicate}" . ($isAssistantScoped ? " AND {$assistantExistsSql}" : '');
        $clinicCountStmt = $db->prepare($clinicCountSql);
        $clinicCountStmt->execute($isAssistantScoped ? [$assistantEmployeeId] : []);
        $clinicCount = (int)$clinicCountStmt->fetchColumn();

        $activeCareSql = "SELECT COUNT(*) FROM pet p
             WHERE p.pet_status <> 'inactive'
               AND {$vetPatientPredicate}" . ($isAssistantScoped ? " AND {$assistantExistsSql}" : '') . "
               AND (
                 EXISTS (
                   SELECT 1 FROM medical_record mr_act
                   WHERE mr_act.pet_id = p.pet_id
                     AND mr_act.customer_id = p.customer_id
                     AND mr_act.business_unit_id = 2
                     AND mr_act.record_status IN ('IN_PROGRESS', 'AWAITING_TEST_RESULTS')
                 )
                 OR EXISTS (
                   SELECT 1 FROM appointment_pet ap_act
                   JOIN appointment a_act ON a_act.appointment_id = ap_act.appointment_id
                   JOIN appointment_status st_act ON st_act.appointment_status_id = a_act.appointment_status_id
                   WHERE ap_act.pet_id = p.pet_id
                     AND a_act.customer_id = p.customer_id
                     AND a_act.business_unit_id = 2
                     AND a_act.appointment_type = 'medical'
                     AND a_act.preferred_date >= CURDATE()
                     AND st_act.status_name NOT IN ('Cancelled', 'Rejected', 'Completed', 'No-Show')
                 )
               )";
        $activeCareStmt = $db->prepare($activeCareSql);
        $activeCareStmt->execute($isAssistantScoped ? [$assistantEmployeeId] : []);
        $activeCareCount = (int)$activeCareStmt->fetchColumn();

        $speciesSql = "SELECT DISTINCT p.species
             FROM pet p
             WHERE p.pet_status <> 'inactive'
               AND p.species <> ''
               AND {$vetPatientPredicate}" . ($isAssistantScoped ? " AND {$assistantExistsSql}" : '') . "
             ORDER BY p.species ASC";
        $speciesStmt = $db->prepare($speciesSql);
        $speciesStmt->execute($isAssistantScoped ? [$assistantEmployeeId] : []);
        $speciesList = $speciesStmt->fetchAll(PDO::FETCH_COLUMN);

        return [
            'patients' => $patients,
            'clinic_count' => $clinicCount,
            'active_care_count' => $activeCareCount,
            'species_list' => $speciesList,
        ];
    }

    public static function getPatientProfile(PDO $db, int $petId): ?array
    {
        if (!self::isVeterinaryClinicPatient($db, $petId)) {
            return null;
        }

        $stmt = $db->prepare(
            "SELECT p.*, c.customer_id, CONCAT(c.first_name, ' ', c.last_name) AS owner_name,
                    c.phone AS owner_phone, ua.email AS owner_email
             FROM pet p
             JOIN customer c ON c.customer_id = p.customer_id
             LEFT JOIN user_account ua ON ua.user_account_id = c.user_account_id
             WHERE p.pet_id = ? AND p.pet_status <> 'inactive' LIMIT 1"
        );
        $stmt->execute([$petId]);
        $pet = $stmt->fetch();
        if (!$pet) {
            return null;
        }
        $ownerCustomerId = (int)$pet['customer_id'];

        // Medical records (strictly Unit 2 & matching owner)
        $mrStmt = $db->prepare(
            "SELECT mr.*, CONCAT(e.first_name, ' ', e.last_name) AS attending_name, e.position AS attending_position,
                    (SELECT COUNT(*) FROM medical_diagnostic_test t WHERE t.medical_record_id = mr.medical_record_id AND t.business_unit_id = mr.business_unit_id) AS diagnostic_count,
                    (SELECT COUNT(*) FROM medical_prescription rx WHERE rx.medical_record_id = mr.medical_record_id AND rx.business_unit_id = mr.business_unit_id) AS prescription_count
             FROM medical_record mr
             LEFT JOIN employee e ON e.employee_id = mr.attending_employee_id
             WHERE mr.pet_id = ? AND mr.customer_id = ? AND mr.business_unit_id = ?
             ORDER BY mr.consultation_date DESC, mr.medical_record_id DESC"
        );
        $mrStmt->execute([$petId, $ownerCustomerId, self::UNIT_ID]);
        $records = $mrStmt->fetchAll();

        // Previous Veterinary Clinic consultations (strictly Unit 2 medical appointments & matching owner)
        $apptStmt = $db->prepare(
            "SELECT a.appointment_id, a.preferred_date, a.preferred_time, a.appointment_begin, a.notes, st.status_name,
                    (SELECT GROUP_CONCAT(DISTINCT s.service_name SEPARATOR ', ')
                     FROM appointment_pet ap2
                     LEFT JOIN performed_service ps ON ps.appointment_pet_id = ap2.appointment_pet_id
                     LEFT JOIN requested_pet_service rps ON rps.appointment_pet_id = ap2.appointment_pet_id
                     JOIN service s ON s.service_id = COALESCE(ps.service_id, rps.service_id)
                     WHERE ap2.appointment_id = a.appointment_id) AS services_summary
             FROM appointment_pet ap
             JOIN appointment a ON a.appointment_id = ap.appointment_id
             JOIN appointment_status st ON st.appointment_status_id = a.appointment_status_id
             WHERE ap.pet_id = ?
               AND a.customer_id = ?
               AND a.business_unit_id = ?
               AND a.appointment_type = 'medical'
             ORDER BY a.preferred_date DESC, a.appointment_id DESC
             LIMIT 30"
        );
        $apptStmt->execute([$petId, $ownerCustomerId, self::UNIT_ID]);
        $appointments = $apptStmt->fetchAll();

        // Diagnostics for this pet (Unit 2 & matching parent record owner)
        $diagStmt = $db->prepare(
            "SELECT mdt.*, mr.record_number
             FROM medical_diagnostic_test mdt
             JOIN medical_record mr
               ON mr.medical_record_id = mdt.medical_record_id
              AND mr.business_unit_id = mdt.business_unit_id
              AND mr.pet_id = mdt.pet_id
             WHERE mdt.pet_id = ? AND mr.customer_id = ? AND mdt.business_unit_id = ?
             ORDER BY mdt.ordered_at DESC
             LIMIT 30"
        );
        $diagStmt->execute([$petId, $ownerCustomerId, self::UNIT_ID]);
        $diagnostics = $diagStmt->fetchAll();

        // Prescriptions for this pet (Unit 2 & matching owner)
        $rxStmt = $db->prepare(
            "SELECT mp.*, mr.record_number,
                    CONCAT(e.first_name, ' ', e.last_name) AS prescriber_name
             FROM medical_prescription mp
             JOIN medical_record mr
               ON mr.medical_record_id = mp.medical_record_id
              AND mr.business_unit_id = mp.business_unit_id
              AND mr.pet_id = mp.pet_id
             LEFT JOIN employee e ON e.employee_id = mp.prescribed_by_employee_id
             WHERE mp.pet_id = ? AND mp.customer_id = ? AND mp.business_unit_id = ?
             ORDER BY mp.issued_at DESC
             LIMIT 30"
        );
        $rxStmt->execute([$petId, $ownerCustomerId, self::UNIT_ID]);
        $prescriptions = $rxStmt->fetchAll();

        // Latest vitals snapshot from most recent chart with measurements
        $latestVitals = null;
        foreach ($records as $r) {
            if ($r['weight_kg'] !== null || $r['temperature_c'] !== null || $r['heart_rate_bpm'] !== null) {
                $latestVitals = $r;
                break;
            }
        }

        return [
            'pet' => $pet,
            'age_label' => self::formatAge($pet['date_of_birth'] ?? null),
            'medical_records' => $records,
            'appointments' => $appointments,
            'diagnostics' => $diagnostics,
            'prescriptions' => $prescriptions,
            'latest_vitals' => $latestVitals,
        ];
    }

    public static function searchPatients(PDO $db, string $q = '', int $limit = 25, ?int $assistantEmployeeId = null): array
    {
        if ($assistantEmployeeId !== null && $assistantEmployeeId <= 0) {
            return [];
        }
        $q = trim($q);
        $vetPatientPredicate = self::vetClinicPatientExistsSql('p');
        $sql = "SELECT p.pet_id, p.pet_name, p.species, p.breed, p.weight_kg,
                       c.customer_id, CONCAT(c.first_name, ' ', c.last_name) AS owner_name, c.phone AS owner_phone
                FROM pet p
                JOIN customer c ON c.customer_id = p.customer_id
                WHERE p.pet_status = 'active'
                  AND {$vetPatientPredicate}";
        $params = [];
        if ($assistantEmployeeId !== null) {
            $sql .= " AND EXISTS (
                        SELECT 1
                        FROM clinical_encounter ce_va
                        JOIN consultation_participants cp_va
                          ON cp_va.encounter_id = ce_va.encounter_id
                         AND cp_va.business_unit_id = ce_va.business_unit_id
                        WHERE ce_va.pet_id = p.pet_id
                          AND ce_va.business_unit_id = 2
                          AND cp_va.employee_id = ?
                      )";
            $params[] = $assistantEmployeeId;
        }
        if ($q !== '') {
            $like = '%' . $q . '%';
            $sql .= " AND (p.pet_name LIKE ? OR p.species LIKE ? OR p.breed LIKE ? OR CONCAT(c.first_name, ' ', c.last_name) LIKE ?)";
            array_push($params, $like, $like, $like, $like);
        }
        $sql .= " ORDER BY p.pet_name ASC LIMIT " . max(1, min(50, $limit));
        $stmt = $db->prepare($sql);
        $stmt->execute($params);
        return $stmt->fetchAll();
    }

    // =========================================================================
    // 4. MEDICAL RECORDS LIFECYCLE & IMMUTABLE REVISIONS
    // =========================================================================

    public static function listMedicalRecords(PDO $db, array $filters = [], ?int $vetEmpId = null): array
    {
        $status = trim((string)($filters['status'] ?? ''));
        if (!in_array($status, self::RECORD_STATUSES, true)) {
            $status = '';
        }
        $q = trim((string)($filters['q'] ?? ''));
        $petId = (int)($filters['pet_id'] ?? 0);
        $dateFrom = trim((string)($filters['date_from'] ?? ''));
        $dateTo = trim((string)($filters['date_to'] ?? ''));
        $mineOnly = !empty($filters['mine']) && $vetEmpId !== null;

        $latestVisitJoin = "LEFT JOIN clinical_encounter ce_latest
            ON ce_latest.encounter_id = (
                SELECT ce_sub.encounter_id
                FROM clinical_encounter ce_sub
                WHERE ce_sub.medical_record_id = mr.medical_record_id
                  AND ce_sub.business_unit_id = mr.business_unit_id
                ORDER BY ce_sub.visit_number DESC, ce_sub.encounter_id DESC
                LIMIT 1
            )";

        // Global Unit 2 status counts (derived from latest Visit status, falling back to legacy mr.record_status)
        $counts = [
            'total' => 0,
            'IN_PROGRESS' => 0,
            'AWAITING_TEST_RESULTS' => 0,
            'FINALIZED' => 0,
            'REVISED' => 0,
        ];
        $cntStmt = $db->query(
            "SELECT COALESCE(ce_latest.visit_status, mr.record_status) AS eff_status, COUNT(*) AS cnt
             FROM medical_record mr
             {$latestVisitJoin}
             WHERE mr.business_unit_id = 2
             GROUP BY COALESCE(ce_latest.visit_status, mr.record_status)"
        );
        foreach ($cntStmt->fetchAll() as $cRow) {
            $st = (string)$cRow['eff_status'];
            $n = (int)$cRow['cnt'];
            if (isset($counts[$st])) {
                $counts[$st] = $n;
            }
            $counts['total'] += $n;
        }

        $sql = "SELECT mr.medical_record_id, mr.record_number,
                       COALESCE(ce_latest.appointment_id, mr.appointment_id) AS appointment_id,
                       mr.pet_id,
                       COALESCE(DATE(ce_latest.encounter_started_at), mr.consultation_date) AS consultation_date,
                       COALESCE(ce_latest.visit_status, mr.record_status) AS record_status,
                       COALESCE(ce_latest.finalization_type, mr.finalization_type) AS finalization_type,
                       COALESCE(NULLIF(TRIM(ce_latest.chief_complaint), ''), NULLIF(TRIM(ce_latest.presenting_complaint), ''), mr.chief_complaint) AS chief_complaint,
                       COALESCE(NULLIF(TRIM(ce_latest.soap_assessment), ''), mr.soap_assessment) AS soap_assessment,
                       mr.revision_count,
                       COALESCE(ce_latest.finalized_at, mr.finalized_at) AS finalized_at,
                       mr.last_revised_at,
                       COALESCE(ce_latest.updated_at, mr.updated_at) AS updated_at,
                       COALESCE(ce_latest.attending_employee_id, ce_latest.finalized_by_employee_id, mr.attending_employee_id) AS attending_employee_id,
                       p.pet_name, p.species, p.breed,
                       CONCAT(c.first_name, ' ', c.last_name) AS owner_name,
                       COALESCE(
                           NULLIF(TRIM(CONCAT(e_ce.first_name, ' ', e_ce.last_name)), ''),
                           NULLIF(TRIM(CONCAT(e_fin.first_name, ' ', e_fin.last_name)), ''),
                           NULLIF(TRIM(CONCAT(e.first_name, ' ', e.last_name)), '')
                       ) AS attending_name,
                       (SELECT COUNT(*) FROM medical_diagnostic_test t WHERE t.medical_record_id = mr.medical_record_id AND t.status IN ('PENDING','IN_PROGRESS')) AS pending_diagnostics,
                       (SELECT COUNT(*) FROM medical_prescription rx WHERE rx.medical_record_id = mr.medical_record_id) AS rx_count
                FROM medical_record mr
                {$latestVisitJoin}
                JOIN pet p ON p.pet_id = mr.pet_id
                JOIN customer c ON c.customer_id = mr.customer_id
                LEFT JOIN employee e ON e.employee_id = mr.attending_employee_id
                LEFT JOIN employee e_ce ON e_ce.employee_id = ce_latest.attending_employee_id
                LEFT JOIN employee e_fin ON e_fin.employee_id = ce_latest.finalized_by_employee_id
                WHERE mr.business_unit_id = ?";
        $params = [self::UNIT_ID];

        if ($status !== '') {
            $sql .= " AND COALESCE(ce_latest.visit_status, mr.record_status) = ?";
            $params[] = $status;
        }
        if ($petId > 0) {
            $sql .= " AND mr.pet_id = ?";
            $params[] = $petId;
        }
        if ($mineOnly) {
            $sql .= " AND COALESCE(ce_latest.attending_employee_id, ce_latest.finalized_by_employee_id, mr.attending_employee_id) = ?";
            $params[] = $vetEmpId;
        }
        if ($dateFrom !== '' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateFrom)) {
            $sql .= " AND COALESCE(DATE(ce_latest.encounter_started_at), mr.consultation_date) >= ?";
            $params[] = $dateFrom;
        }
        if ($dateTo !== '' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateTo)) {
            $sql .= " AND COALESCE(DATE(ce_latest.encounter_started_at), mr.consultation_date) <= ?";
            $params[] = $dateTo;
        }
        if ($q !== '') {
            $like = '%' . $q . '%';
            $sql .= " AND (
                        mr.record_number LIKE ?
                        OR p.pet_name LIKE ?
                        OR CONCAT(c.first_name, ' ', c.last_name) LIKE ?
                        OR COALESCE(ce_latest.chief_complaint, mr.chief_complaint, '') LIKE ?
                        OR COALESCE(mr.soap_assessment, '') LIKE ?
                      )";
            array_push($params, $like, $like, $like, $like, $like);
        }

        $sql .= " ORDER BY CASE COALESCE(ce_latest.visit_status, mr.record_status)
                    WHEN 'IN_PROGRESS' THEN 0
                    WHEN 'AWAITING_TEST_RESULTS' THEN 1
                    WHEN 'REVISED' THEN 2
                    ELSE 3
                  END ASC, COALESCE(DATE(ce_latest.encounter_started_at), mr.consultation_date) DESC, mr.medical_record_id DESC
                  LIMIT 150";
        $stmt = $db->prepare($sql);
        $stmt->execute($params);

        return [
            'records' => $stmt->fetchAll(),
            'counts' => $counts,
        ];
    }

    public static function getMedicalRecordDetail(PDO $db, int $recordId): ?array
    {
        $stmt = $db->prepare(
            "SELECT mr.*,
                    p.pet_name, p.species, p.breed, p.sex, p.date_of_birth, p.weight_kg AS pet_baseline_weight,
                    p.color_markings, p.image_url AS pet_image_url, p.notes AS pet_notes,
                    c.customer_id, CONCAT(c.first_name, ' ', c.last_name) AS owner_name,
                    c.phone AS owner_phone, ua_c.email AS owner_email,
                    CONCAT(att.first_name, ' ', att.last_name) AS attending_name, att.position AS attending_position,
                    CONCAT(fin.first_name, ' ', fin.last_name) AS finalized_by_name, fin.position AS finalized_by_position,
                    CONCAT(rev.first_name, ' ', rev.last_name) AS revised_by_name, rev.position AS revised_by_position,
                    a.preferred_date AS appt_date, a.preferred_time AS appt_time, ast.status_name AS appt_status
             FROM medical_record mr
             JOIN pet p ON p.pet_id = mr.pet_id
             JOIN customer c ON c.customer_id = mr.customer_id
             LEFT JOIN user_account ua_c ON ua_c.user_account_id = c.user_account_id
             LEFT JOIN employee att ON att.employee_id = mr.attending_employee_id
             LEFT JOIN employee fin ON fin.employee_id = mr.finalized_by_employee_id
             LEFT JOIN employee rev ON rev.employee_id = mr.last_revised_by_employee_id
             LEFT JOIN appointment a ON a.appointment_id = mr.appointment_id
             LEFT JOIN appointment_status ast ON ast.appointment_status_id = a.appointment_status_id
             WHERE mr.medical_record_id = ? AND mr.business_unit_id = ?
             LIMIT 1"
        );
        $stmt->execute([$recordId, self::UNIT_ID]);
        $record = $stmt->fetch();
        if (!$record) {
            return null;
        }

        $record['pet_age'] = self::formatAge($record['date_of_birth'] ?? null);

        // Diagnostics
        $dStmt = $db->prepare(
            "SELECT mdt.*,
                    CONCAT(ord.first_name, ' ', ord.last_name) AS ordered_by_name,
                    CONCAT(rec.first_name, ' ', rec.last_name) AS recorded_by_name,
                    CONCAT(rvw.first_name, ' ', rvw.last_name) AS reviewed_by_name
             FROM medical_diagnostic_test mdt
             LEFT JOIN employee ord ON ord.employee_id = mdt.ordered_by_employee_id
             LEFT JOIN employee rec ON rec.employee_id = mdt.result_recorded_by_employee_id
             LEFT JOIN employee rvw ON rvw.employee_id = mdt.reviewed_by_employee_id
             WHERE mdt.medical_record_id = ? AND mdt.business_unit_id = ?
             ORDER BY mdt.ordered_at DESC, mdt.diagnostic_test_id DESC"
        );
        $dStmt->execute([$recordId, self::UNIT_ID]);
        $diagnostics = $dStmt->fetchAll();

        // Treatments (strictly clinical — no billing linkage)
        $tStmt = $db->prepare(
            "SELECT mt.*, CONCAT(e.first_name, ' ', e.last_name) AS administered_by_name
             FROM medical_treatment mt
             LEFT JOIN employee e ON e.employee_id = mt.administered_by_employee_id
             WHERE mt.medical_record_id = ? AND mt.business_unit_id = ?
             ORDER BY mt.created_at DESC, mt.treatment_id DESC"
        );
        $tStmt->execute([$recordId, self::UNIT_ID]);
        $treatments = $tStmt->fetchAll();

        // Prescriptions
        $rxStmt = $db->prepare(
            "SELECT mp.*, CONCAT(e.first_name, ' ', e.last_name) AS prescriber_name, e.position AS prescriber_position
             FROM medical_prescription mp
             LEFT JOIN employee e ON e.employee_id = mp.prescribed_by_employee_id
             WHERE mp.medical_record_id = ? AND mp.business_unit_id = ?
             ORDER BY mp.issued_at DESC, mp.prescription_id DESC"
        );
        $rxStmt->execute([$recordId, self::UNIT_ID]);
        $prescriptions = $rxStmt->fetchAll();

        // Immutable Revision History (newest first; Revision #0 is always the original finalized record)
        $revStmt = $db->prepare(
            "SELECT r.*,
                    COALESCE(CONCAT(e.first_name, ' ', e.last_name), ua.email, 'Veterinarian') AS actor_name,
                    e.position AS actor_position
             FROM medical_record_revision r
             LEFT JOIN employee e ON e.employee_id = r.actor_employee_id
             LEFT JOIN user_account ua ON ua.user_account_id = r.actor_user_id
             WHERE r.medical_record_id = ?
             ORDER BY r.revision_number DESC"
        );
        $revStmt->execute([$recordId]);
        $revisions = [];
        foreach ($revStmt->fetchAll() as $rev) {
            $rev['snapshot'] = json_decode((string)$rev['snapshot_json'], true) ?: [];
            $rev['changed_fields'] = !empty($rev['changed_fields_json'])
                ? (json_decode((string)$rev['changed_fields_json'], true) ?: [])
                : [];
            $revisions[] = $rev;
        }

        return [
            'record' => $record,
            'diagnostics' => $diagnostics,
            'treatments' => $treatments,
            'prescriptions' => $prescriptions,
            'revisions' => $revisions,
        ];
    }

    /**
     * Validate and normalize clinical measurement & SOAP input fields.
     *
     * @return array{ok:bool, errors:array<string,string>, data:array<string,mixed>}
     */
    public static function parseClinicalInput(array $input): array
    {
        $errors = [];
        $data = [];

        // Numeric measurements (optional on draft, bounded when supplied)
        $weightRaw = trim((string)($input['weight_kg'] ?? ''));
        if ($weightRaw === '') {
            $data['weight_kg'] = null;
        } elseif (!is_numeric($weightRaw) || (float)$weightRaw < 0.05 || (float)$weightRaw > 250.0) {
            $errors['weight_kg'] = 'Weight must be between 0.05 and 250 kg.';
        } else {
            $data['weight_kg'] = number_format((float)$weightRaw, 2, '.', '');
        }

        $tempRaw = trim((string)($input['temperature_c'] ?? ''));
        if ($tempRaw === '') {
            $data['temperature_c'] = null;
        } elseif (!is_numeric($tempRaw) || (float)$tempRaw < 32.0 || (float)$tempRaw > 44.0) {
            $errors['temperature_c'] = 'Temperature must be between 32.0 and 44.0 °C.';
        } else {
            $data['temperature_c'] = number_format((float)$tempRaw, 1, '.', '');
        }

        $hrRaw = trim((string)($input['heart_rate_bpm'] ?? ''));
        if ($hrRaw === '') {
            $data['heart_rate_bpm'] = null;
        } elseif (!ctype_digit($hrRaw) || (int)$hrRaw < 20 || (int)$hrRaw > 350) {
            $errors['heart_rate_bpm'] = 'Heart rate must be a whole number between 20 and 350 bpm.';
        } else {
            $data['heart_rate_bpm'] = (int)$hrRaw;
        }

        $rrRaw = trim((string)($input['respiratory_rate_rpm'] ?? ''));
        if ($rrRaw === '') {
            $data['respiratory_rate_rpm'] = null;
        } elseif (!ctype_digit($rrRaw) || (int)$rrRaw < 4 || (int)$rrRaw > 180) {
            $errors['respiratory_rate_rpm'] = 'Respiratory rate must be a whole number between 4 and 180 rpm.';
        } else {
            $data['respiratory_rate_rpm'] = (int)$rrRaw;
        }

        $bcsRaw = trim((string)($input['body_condition_score'] ?? ''));
        if ($bcsRaw === '') {
            $data['body_condition_score'] = null;
        } elseif (!ctype_digit($bcsRaw) || (int)$bcsRaw < 1 || (int)$bcsRaw > 9) {
            $errors['body_condition_score'] = 'Body condition score must be between 1 and 9.';
        } else {
            $data['body_condition_score'] = (int)$bcsRaw;
        }

        $data['hydration_status'] = self::nullableTrim($input['hydration_status'] ?? '', 80);
        $data['crt_seconds'] = self::nullableTrim($input['crt_seconds'] ?? '', 40);
        $data['mucous_membranes'] = self::nullableTrim($input['mucous_membranes'] ?? '', 80);
        $data['physical_notes'] = self::nullableTrim($input['physical_notes'] ?? '', 4000);

        $data['chief_complaint'] = self::nullableTrim($input['chief_complaint'] ?? '', 255);
        $data['soap_subjective'] = self::nullableTrim($input['soap_subjective'] ?? '', 8000);
        $data['soap_objective'] = self::nullableTrim($input['soap_objective'] ?? '', 8000);
        $data['soap_assessment'] = self::nullableTrim($input['soap_assessment'] ?? '', 8000);
        $data['soap_plan'] = self::nullableTrim($input['soap_plan'] ?? '', 8000);

        return ['ok' => $errors === [], 'errors' => $errors, 'data' => $data];
    }

    public static function createMedicalRecord(PDO $db, array $input, int $actorUserId, ?int $vetEmpId): array
    {
        $auth = self::assertAuthorizedVeterinarianActor($db, $actorUserId, $vetEmpId);
        if (!$auth['ok']) {
            return ['ok' => false, 'code' => 403, 'errors' => ['general' => (string)$auth['error']]];
        }

        // Reject explicit cross-unit creation attempts even on direct service calls
        if (isset($input['business_unit_id']) && (int)$input['business_unit_id'] !== self::UNIT_ID) {
            return ['ok' => false, 'code' => 422, 'errors' => ['business_unit_id' => 'Medical records can only be created for the Veterinary Clinic.']];
        }

        $petId = (int)($input['pet_id'] ?? 0);
        $appointmentId = (int)($input['appointment_id'] ?? 0);
        $consultationDate = trim((string)($input['consultation_date'] ?? date('Y-m-d')));
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $consultationDate)) {
            $consultationDate = date('Y-m-d');
        }

        if ($petId <= 0) {
            return ['ok' => false, 'code' => 422, 'errors' => ['pet_id' => 'Please select a Veterinary Clinic patient.']];
        }

        $petStmt = $db->prepare("SELECT pet_id, customer_id, pet_name, weight_kg FROM pet WHERE pet_id = ? AND pet_status <> 'inactive' LIMIT 1");
        $petStmt->execute([$petId]);
        $pet = $petStmt->fetch();
        if (!$pet) {
            return ['ok' => false, 'code' => 422, 'errors' => ['pet_id' => 'Selected patient was not found or is inactive.']];
        }
        $petCustomerId = (int)$pet['customer_id'];

        $appointmentPetId = null;
        $validAppointmentId = null;
        if ($appointmentId > 0) {
            $aStmt = $db->prepare(
                "SELECT appointment_id, customer_id, preferred_date
                 FROM appointment
                 WHERE appointment_id = ? AND business_unit_id = ? AND appointment_type = 'medical'
                 LIMIT 1"
            );
            $aStmt->execute([$appointmentId, self::UNIT_ID]);
            $appt = $aStmt->fetch();
            if (!$appt) {
                return ['ok' => false, 'code' => 422, 'errors' => ['appointment_id' => 'Linked Veterinary Clinic medical appointment was not found.']];
            }
            if ((int)$appt['customer_id'] !== $petCustomerId) {
                return ['ok' => false, 'code' => 422, 'errors' => ['appointment_id' => 'Selected pet does not belong to the linked appointment customer.']];
            }

            $validAppointmentId = (int)$appt['appointment_id'];
            $apStmt = $db->prepare('SELECT appointment_pet_id FROM appointment_pet WHERE appointment_id = ? AND pet_id = ? LIMIT 1');
            $apStmt->execute([$validAppointmentId, $petId]);
            $apId = (int)$apStmt->fetchColumn();
            if ($apId <= 0) {
                return ['ok' => false, 'code' => 422, 'errors' => ['appointment_id' => 'Selected pet is not registered on the linked Veterinary Clinic appointment.']];
            }
            $appointmentPetId = $apId;

            // Enforce veterinarian assignment when clinicians are assigned to this appointment
            $assignedCheck = $db->prepare(
                "SELECT COUNT(*) AS total_assigned,
                        SUM(CASE WHEN ps.performer_employee_id = ? THEN 1 ELSE 0 END) AS mine_assigned
                 FROM appointment_pet ap
                 JOIN performed_service ps ON ps.appointment_pet_id = ap.appointment_pet_id
                 WHERE ap.appointment_id = ? AND ps.performer_employee_id IS NOT NULL"
            );
            $assignedCheck->execute([$vetEmpId, $validAppointmentId]);
            $ac = $assignedCheck->fetch();
            if ((int)($ac['total_assigned'] ?? 0) > 0 && (int)($ac['mine_assigned'] ?? 0) === 0) {
                return ['ok' => false, 'code' => 403, 'errors' => ['appointment_id' => 'You are not assigned to this Veterinary Clinic appointment.']];
            }
        } elseif (!self::isVeterinaryClinicPatient($db, $petId)) {
            return [
                'ok' => false,
                'code' => 403,
                'errors' => ['pet_id' => 'Selected pet is not an established Veterinary Clinic patient. Start from a Veterinary Clinic medical appointment or existing clinic patient.'],
            ];
        }

        $parsed = self::parseClinicalInput($input);
        if (!$parsed['ok']) {
            return ['ok' => false, 'errors' => $parsed['errors']];
        }
        $d = $parsed['data'];
        if ($d['weight_kg'] === null && $pet['weight_kg'] !== null && (float)$pet['weight_kg'] > 0) {
            $d['weight_kg'] = number_format((float)$pet['weight_kg'], 2, '.', '');
        }

        $initialStatus = (($input['record_status'] ?? 'IN_PROGRESS') === 'AWAITING_TEST_RESULTS')
            ? 'AWAITING_TEST_RESULTS'
            : 'IN_PROGRESS';

        $db->beginTransaction();
        try {
            $tmpNum = 'MR-TMP-' . bin2hex(random_bytes(5));
            $nowUtc = gmdate('Y-m-d H:i:s');
            $ins = $db->prepare(
                "INSERT INTO medical_record (
                    record_number, business_unit_id, appointment_id, appointment_pet_id,
                    pet_id, customer_id, attending_employee_id, consultation_date, encounter_started_at, record_status,
                    weight_kg, temperature_c, heart_rate_bpm, respiratory_rate_rpm,
                    hydration_status, crt_seconds, mucous_membranes, body_condition_score, physical_notes,
                    chief_complaint, soap_subjective, soap_objective, soap_assessment, soap_plan,
                    created_by_user_id, updated_by_user_id
                ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)"
            );
            $ins->execute([
                $tmpNum, self::UNIT_ID, $validAppointmentId, $appointmentPetId,
                (int)$pet['pet_id'], (int)$pet['customer_id'], $vetEmpId, $consultationDate, $nowUtc, $initialStatus,
                $d['weight_kg'], $d['temperature_c'], $d['heart_rate_bpm'], $d['respiratory_rate_rpm'],
                $d['hydration_status'], $d['crt_seconds'], $d['mucous_membranes'], $d['body_condition_score'], $d['physical_notes'],
                $d['chief_complaint'], $d['soap_subjective'], $d['soap_objective'], $d['soap_assessment'], $d['soap_plan'],
                $actorUserId, $actorUserId,
            ]);
            $newId = (int)$db->lastInsertId();
            $recordNumber = 'MR-' . str_pad((string)$newId, 5, '0', STR_PAD_LEFT);
            $db->prepare('UPDATE medical_record SET record_number = ? WHERE medical_record_id = ?')
                ->execute([$recordNumber, $newId]);

            Audit::record(
                $db,
                'vetclinic.clinical.record_created',
                "Created medical record $recordNumber for patient {$pet['pet_name']}.",
                self::UNIT_ID,
                $actorUserId,
                $vetEmpId,
                null,
                $initialStatus,
                'medical_record',
                $newId
            );
            $db->commit();
            return ['ok' => true, 'medical_record_id' => $newId, 'record_number' => $recordNumber];
        } catch (\Throwable $e) {
            $db->rollBack();
            return ['ok' => false, 'errors' => ['general' => 'Failed to create medical record: ' . $e->getMessage()]];
        }
    }

    /**
     * Save edits to an active (IN_PROGRESS or AWAITING_TEST_RESULTS) medical record.
     * Strictly refuses direct overwrites on FINALIZED or REVISED records.
     */
    public static function saveDraft(PDO $db, int $recordId, array $input, int $actorUserId, ?int $vetEmpId): array
    {
        $auth = self::assertAuthorizedVeterinarianActor($db, $actorUserId, $vetEmpId);
        if (!$auth['ok']) {
            return ['ok' => false, 'code' => 403, 'errors' => ['general' => (string)$auth['error']]];
        }

        $parsed = self::parseClinicalInput($input);
        if (!$parsed['ok']) {
            return ['ok' => false, 'code' => 422, 'errors' => $parsed['errors']];
        }
        $d = $parsed['data'];
        $targetStatus = (($input['record_status'] ?? '') === 'AWAITING_TEST_RESULTS')
            ? 'AWAITING_TEST_RESULTS'
            : 'IN_PROGRESS';

        $db->beginTransaction();
        try {
            $lock = $db->prepare('SELECT * FROM medical_record WHERE medical_record_id = ? AND business_unit_id = ? FOR UPDATE');
            $lock->execute([$recordId, self::UNIT_ID]);
            $row = $lock->fetch();
            if (!$row) {
                $db->rollBack();
                return ['ok' => false, 'code' => 404, 'errors' => ['general' => 'Medical record not found.']];
            }
            if (in_array((string)$row['record_status'], ['FINALIZED', 'REVISED'], true)) {
                $db->rollBack();
                return [
                    'ok' => false,
                    'code' => 409,
                    'errors' => ['general' => 'Finalized medical records cannot be overwritten directly. Submit an authorized revision with a documented reason.'],
                ];
            }

            $up = $db->prepare(
                "UPDATE medical_record
                 SET record_status = ?,
                     attending_employee_id = COALESCE(attending_employee_id, ?),
                     weight_kg = ?, temperature_c = ?, heart_rate_bpm = ?, respiratory_rate_rpm = ?,
                     hydration_status = ?, crt_seconds = ?, mucous_membranes = ?, body_condition_score = ?, physical_notes = ?,
                     chief_complaint = ?, soap_subjective = ?, soap_objective = ?, soap_assessment = ?, soap_plan = ?,
                     updated_by_user_id = ?, updated_at = NOW()
                 WHERE medical_record_id = ? AND business_unit_id = ?"
            );
            $up->execute([
                $targetStatus,
                $vetEmpId,
                $d['weight_kg'], $d['temperature_c'], $d['heart_rate_bpm'], $d['respiratory_rate_rpm'],
                $d['hydration_status'], $d['crt_seconds'], $d['mucous_membranes'], $d['body_condition_score'], $d['physical_notes'],
                $d['chief_complaint'], $d['soap_subjective'], $d['soap_objective'], $d['soap_assessment'], $d['soap_plan'],
                $actorUserId,
                $recordId, self::UNIT_ID,
            ]);

            Audit::record(
                $db,
                'vetclinic.clinical.record_saved',
                "Saved clinical chart {$row['record_number']} ({$targetStatus}).",
                self::UNIT_ID,
                $actorUserId,
                $vetEmpId,
                (string)$row['record_status'],
                $targetStatus,
                'medical_record',
                $recordId
            );
            $db->commit();
            return ['ok' => true, 'code' => 200, 'status' => $targetStatus];
        } catch (\Throwable $e) {
            $db->rollBack();
            return ['ok' => false, 'code' => 500, 'errors' => ['general' => 'Failed to save medical record: ' . $e->getMessage()]];
        }
    }

    /**
     * Finalize an active medical record and persist Revision #0 (immutable original snapshot).
     */
    public static function finalizeRecord(PDO $db, int $recordId, array $input, int $actorUserId, ?int $vetEmpId): array
    {
        $auth = self::assertAuthorizedVeterinarianActor($db, $actorUserId, $vetEmpId);
        if (!$auth['ok']) {
            return ['ok' => false, 'code' => 403, 'errors' => ['general' => (string)$auth['error']]];
        }

        $parsed = self::parseClinicalInput($input);
        if (!$parsed['ok']) {
            return ['ok' => false, 'code' => 422, 'errors' => $parsed['errors']];
        }
        $d = $parsed['data'];

        // Clinical completeness requirements for finalization
        $errors = [];
        if ($d['chief_complaint'] === null && $d['soap_subjective'] === null) {
            $errors['soap_subjective'] = 'Enter a chief complaint or subjective clinical history before finalizing.';
        }
        if ($d['soap_assessment'] === null) {
            $errors['soap_assessment'] = 'Clinical Assessment (A) is required to finalize a medical record.';
        }
        if ($d['soap_plan'] === null) {
            $errors['soap_plan'] = 'Clinical Plan (P) is required to finalize a medical record.';
        }
        if ($errors !== []) {
            return ['ok' => false, 'code' => 422, 'errors' => $errors];
        }

        $db->beginTransaction();
        try {
            $lock = $db->prepare('SELECT * FROM medical_record WHERE medical_record_id = ? AND business_unit_id = ? FOR UPDATE');
            $lock->execute([$recordId, self::UNIT_ID]);
            $row = $lock->fetch();
            if (!$row) {
                $db->rollBack();
                return ['ok' => false, 'code' => 404, 'errors' => ['general' => 'Medical record not found.']];
            }
            if (in_array((string)$row['record_status'], ['FINALIZED', 'REVISED'], true)) {
                $db->rollBack();
                return ['ok' => false, 'code' => 409, 'errors' => ['general' => 'This medical record is already finalized.']];
            }

            $oldStatus = (string)$row['record_status'];
            $db->prepare(
                "UPDATE medical_record
                 SET record_status = 'FINALIZED',
                     attending_employee_id = COALESCE(attending_employee_id, ?),
                     weight_kg = ?, temperature_c = ?, heart_rate_bpm = ?, respiratory_rate_rpm = ?,
                     hydration_status = ?, crt_seconds = ?, mucous_membranes = ?, body_condition_score = ?, physical_notes = ?,
                     chief_complaint = ?, soap_subjective = ?, soap_objective = ?, soap_assessment = ?, soap_plan = ?,
                     finalized_at = NOW(),
                     finalized_by_employee_id = ?,
                     finalized_by_user_id = ?,
                     updated_by_user_id = ?,
                     updated_at = NOW()
                 WHERE medical_record_id = ? AND business_unit_id = ?"
            )->execute([
                $vetEmpId,
                $d['weight_kg'], $d['temperature_c'], $d['heart_rate_bpm'], $d['respiratory_rate_rpm'],
                $d['hydration_status'], $d['crt_seconds'], $d['mucous_membranes'], $d['body_condition_score'], $d['physical_notes'],
                $d['chief_complaint'], $d['soap_subjective'], $d['soap_objective'], $d['soap_assessment'], $d['soap_plan'],
                $vetEmpId, $actorUserId, $actorUserId,
                $recordId, self::UNIT_ID,
            ]);

            // Capture immutable Revision #0 snapshot preserving the original finalized record verbatim
            $snapshot = self::buildClinicalSnapshot($db, $recordId);
            $db->prepare(
                "INSERT INTO medical_record_revision (
                    medical_record_id, business_unit_id, revision_number, event_type, revision_reason,
                    snapshot_json, changed_fields_json, actor_employee_id, actor_user_id
                ) VALUES (?, ?, 0, 'FINALIZED', ?, ?, NULL, ?, ?)"
            )->execute([
                $recordId,
                self::UNIT_ID,
                'Original clinical record finalized and signed by attending veterinarian.',
                json_encode($snapshot, JSON_UNESCAPED_UNICODE),
                $vetEmpId,
                $actorUserId,
            ]);

            Audit::record(
                $db,
                'vetclinic.clinical.record_finalized',
                "Finalized medical record {$row['record_number']}.",
                self::UNIT_ID,
                $actorUserId,
                $vetEmpId,
                $oldStatus,
                'FINALIZED',
                'medical_record',
                $recordId
            );
            $db->commit();
            return ['ok' => true, 'code' => 200];
        } catch (\Throwable $e) {
            $db->rollBack();
            return ['ok' => false, 'code' => 500, 'errors' => ['general' => 'Failed to finalize record: ' . $e->getMessage()]];
        }
    }

    /**
     * Authorized revision of a FINALIZED or REVISED medical record.
     * NEVER silently overwrites finalized clinical information:
     * - Requires an explicit clinical revision_reason.
     * - Preserves Revision #0 (original finalized snapshot) and all prior revisions.
     * - Computes a structured field-by-field diff and stores a new immutable revision snapshot.
     */
    public static function reviseFinalizedRecord(
        PDO $db,
        int $recordId,
        array $input,
        string $revisionReason,
        int $actorUserId,
        ?int $vetEmpId
    ): array {
        $auth = self::assertAuthorizedVeterinarianActor($db, $actorUserId, $vetEmpId);
        if (!$auth['ok']) {
            return ['ok' => false, 'code' => 403, 'errors' => ['general' => (string)$auth['error']]];
        }

        $revisionReason = trim($revisionReason);
        $parsed = self::parseClinicalInput($input);
        $errors = $parsed['errors'];

        if (mb_strlen($revisionReason) < 8) {
            $errors['revision_reason'] = 'Provide a clear clinical reason for revising this finalized record (at least 8 characters).';
        }
        $d = $parsed['data'];
        if ($d['soap_assessment'] === null) {
            $errors['soap_assessment'] = 'Clinical Assessment (A) cannot be cleared in a revision.';
        }
        if ($d['soap_plan'] === null) {
            $errors['soap_plan'] = 'Clinical Plan (P) cannot be cleared in a revision.';
        }
        if ($errors !== []) {
            return ['ok' => false, 'code' => 422, 'errors' => $errors];
        }

        $db->beginTransaction();
        try {
            $lock = $db->prepare('SELECT * FROM medical_record WHERE medical_record_id = ? AND business_unit_id = ? FOR UPDATE');
            $lock->execute([$recordId, self::UNIT_ID]);
            $row = $lock->fetch();
            if (!$row) {
                $db->rollBack();
                return ['ok' => false, 'code' => 404, 'errors' => ['general' => 'Medical record not found.']];
            }
            if (!in_array((string)$row['record_status'], ['FINALIZED', 'REVISED'], true)) {
                $db->rollBack();
                return ['ok' => false, 'code' => 409, 'errors' => ['general' => 'Only finalized records require the revision workflow. Save active charts normally.']];
            }

            // Compute field-level diff before mutating current clinical fields
            $trackedFields = [
                'weight_kg' => 'Weight (kg)',
                'temperature_c' => 'Temperature (°C)',
                'heart_rate_bpm' => 'Heart Rate (bpm)',
                'respiratory_rate_rpm' => 'Respiratory Rate (rpm)',
                'hydration_status' => 'Hydration',
                'crt_seconds' => 'CRT',
                'mucous_membranes' => 'Mucous Membranes',
                'body_condition_score' => 'Body Condition Score',
                'physical_notes' => 'Physical Exam Notes',
                'chief_complaint' => 'Chief Complaint',
                'soap_subjective' => 'Subjective (S)',
                'soap_objective' => 'Objective (O)',
                'soap_assessment' => 'Assessment (A)',
                'soap_plan' => 'Plan (P)',
            ];
            $changedFields = [];
            foreach ($trackedFields as $col => $label) {
                $before = $row[$col] !== null ? (string)$row[$col] : '';
                $after = $d[$col] !== null ? (string)$d[$col] : '';
                if ($before !== $after) {
                    $changedFields[$col] = [
                        'label' => $label,
                        'before' => $before === '' ? null : $before,
                        'after' => $after === '' ? null : $after,
                    ];
                }
            }

            if ($changedFields === []) {
                $db->rollBack();
                return ['ok' => false, 'code' => 422, 'errors' => ['general' => 'No clinical fields were changed. Modify at least one field to record a revision.']];
            }

            // Guarantee Revision #0 (original finalized snapshot) exists before applying any revision
            $hasRev0 = (int)$db->query("SELECT COUNT(*) FROM medical_record_revision WHERE medical_record_id = $recordId AND revision_number = 0")->fetchColumn();
            if ($hasRev0 === 0) {
                $origSnap = self::buildClinicalSnapshot($db, $recordId);
                $db->prepare(
                    "INSERT INTO medical_record_revision (
                        medical_record_id, business_unit_id, revision_number, event_type, revision_reason,
                        snapshot_json, changed_fields_json, actor_employee_id, actor_user_id
                    ) VALUES (?, ?, 0, 'FINALIZED', ?, ?, NULL, ?, ?)"
                )->execute([
                    $recordId,
                    self::UNIT_ID,
                    'Preserved original finalized snapshot.',
                    json_encode($origSnap, JSON_UNESCAPED_UNICODE),
                    $row['finalized_by_employee_id'] ? (int)$row['finalized_by_employee_id'] : $vetEmpId,
                    $row['finalized_by_user_id'] ? (int)$row['finalized_by_user_id'] : $actorUserId,
                ]);
            }

            $nextRevNum = (int)$row['revision_count'] + 1;
            $oldStatus = (string)$row['record_status'];

            $db->prepare(
                "UPDATE medical_record
                 SET record_status = 'REVISED',
                     revision_count = ?,
                     weight_kg = ?, temperature_c = ?, heart_rate_bpm = ?, respiratory_rate_rpm = ?,
                     hydration_status = ?, crt_seconds = ?, mucous_membranes = ?, body_condition_score = ?, physical_notes = ?,
                     chief_complaint = ?, soap_subjective = ?, soap_objective = ?, soap_assessment = ?, soap_plan = ?,
                     last_revised_at = NOW(),
                     last_revised_by_employee_id = ?,
                     last_revised_by_user_id = ?,
                     updated_by_user_id = ?,
                     updated_at = NOW()
                 WHERE medical_record_id = ? AND business_unit_id = ?"
            )->execute([
                $nextRevNum,
                $d['weight_kg'], $d['temperature_c'], $d['heart_rate_bpm'], $d['respiratory_rate_rpm'],
                $d['hydration_status'], $d['crt_seconds'], $d['mucous_membranes'], $d['body_condition_score'], $d['physical_notes'],
                $d['chief_complaint'], $d['soap_subjective'], $d['soap_objective'], $d['soap_assessment'], $d['soap_plan'],
                $vetEmpId, $actorUserId, $actorUserId,
                $recordId, self::UNIT_ID,
            ]);

            $revisedSnap = self::buildClinicalSnapshot($db, $recordId);
            $db->prepare(
                "INSERT INTO medical_record_revision (
                    medical_record_id, business_unit_id, revision_number, event_type, revision_reason,
                    snapshot_json, changed_fields_json, actor_employee_id, actor_user_id
                ) VALUES (?, ?, ?, 'REVISED', ?, ?, ?, ?, ?)"
            )->execute([
                $recordId,
                self::UNIT_ID,
                $nextRevNum,
                mb_substr($revisionReason, 0, 500),
                json_encode($revisedSnap, JSON_UNESCAPED_UNICODE),
                json_encode($changedFields, JSON_UNESCAPED_UNICODE),
                $vetEmpId,
                $actorUserId,
            ]);

            Audit::record(
                $db,
                'vetclinic.clinical.record_revised',
                "Revised finalized medical record {$row['record_number']} (Rev #$nextRevNum): " . mb_substr($revisionReason, 0, 200),
                self::UNIT_ID,
                $actorUserId,
                $vetEmpId,
                $oldStatus,
                'REVISED (#' . $nextRevNum . ')',
                'medical_record',
                $recordId
            );
            $db->commit();
            return ['ok' => true, 'code' => 200, 'revision_number' => $nextRevNum];
        } catch (\Throwable $e) {
            $db->rollBack();
            return ['ok' => false, 'code' => 500, 'errors' => ['general' => 'Failed to record revision: ' . $e->getMessage()]];
        }
    }

    private static function buildClinicalSnapshot(PDO $db, int $recordId): array
    {
        $rStmt = $db->prepare('SELECT * FROM medical_record WHERE medical_record_id = ? LIMIT 1');
        $rStmt->execute([$recordId]);
        $r = $rStmt->fetch() ?: [];

        $dStmt = $db->prepare('SELECT diagnostic_test_id, test_name, test_category, status, result_summary, reference_range, clinical_interpretation, is_abnormal FROM medical_diagnostic_test WHERE medical_record_id = ? ORDER BY diagnostic_test_id ASC');
        $dStmt->execute([$recordId]);

        $tStmt = $db->prepare('SELECT treatment_id, treatment_type, treatment_name, dosage_or_details, route, status, clinical_notes FROM medical_treatment WHERE medical_record_id = ? ORDER BY treatment_id ASC');
        $tStmt->execute([$recordId]);

        $pStmt = $db->prepare('SELECT prescription_id, prescription_number, medication_name, strength, dosage, route, frequency, duration, quantity, refills_allowed, instructions, rx_status FROM medical_prescription WHERE medical_record_id = ? ORDER BY prescription_id ASC');
        $pStmt->execute([$recordId]);

        return [
            'captured_at' => gmdate('Y-m-d H:i:s') . ' UTC',
            'record_number' => $r['record_number'] ?? null,
            'consultation_date' => $r['consultation_date'] ?? null,
            'record_status' => $r['record_status'] ?? null,
            'physical_measurements' => [
                'weight_kg' => $r['weight_kg'] ?? null,
                'temperature_c' => $r['temperature_c'] ?? null,
                'heart_rate_bpm' => $r['heart_rate_bpm'] ?? null,
                'respiratory_rate_rpm' => $r['respiratory_rate_rpm'] ?? null,
                'hydration_status' => $r['hydration_status'] ?? null,
                'crt_seconds' => $r['crt_seconds'] ?? null,
                'mucous_membranes' => $r['mucous_membranes'] ?? null,
                'body_condition_score' => $r['body_condition_score'] ?? null,
                'physical_notes' => $r['physical_notes'] ?? null,
            ],
            'soap' => [
                'chief_complaint' => $r['chief_complaint'] ?? null,
                'subjective' => $r['soap_subjective'] ?? null,
                'objective' => $r['soap_objective'] ?? null,
                'assessment' => $r['soap_assessment'] ?? null,
                'plan' => $r['soap_plan'] ?? null,
            ],
            'diagnostics' => $dStmt->fetchAll(),
            'treatments' => $tStmt->fetchAll(),
            'prescriptions' => $pStmt->fetchAll(),
        ];
    }

    // =========================================================================
    // 5. DIAGNOSTIC TESTS & RESULTS
    // =========================================================================

    public static function listDiagnostics(PDO $db, array $filters = []): array
    {
        $status = trim((string)($filters['status'] ?? ''));
        $category = trim((string)($filters['category'] ?? ''));
        $abnormalOnly = !empty($filters['abnormal']);
        $q = trim((string)($filters['q'] ?? ''));

        $counts = [
            'total' => 0,
            'pending_all' => 0,
            'PENDING' => 0,
            'IN_PROGRESS' => 0,
            'COMPLETED' => 0,
            'CANCELLED' => 0,
            'abnormal_unreviewed' => 0,
        ];
        $cntStmt = $db->query(
            "SELECT status, COUNT(*) AS cnt,
                    SUM(CASE WHEN status = 'COMPLETED' AND is_abnormal = 1 AND reviewed_at IS NULL THEN 1 ELSE 0 END) AS abn_unrev
             FROM medical_diagnostic_test
             WHERE business_unit_id = 2
             GROUP BY status"
        );
        foreach ($cntStmt->fetchAll() as $cr) {
            $st = (string)$cr['status'];
            $n = (int)$cr['cnt'];
            if (isset($counts[$st])) {
                $counts[$st] = $n;
            }
            $counts['total'] += $n;
            $counts['abnormal_unreviewed'] += (int)$cr['abn_unrev'];
        }
        $counts['pending_all'] = $counts['PENDING'] + $counts['IN_PROGRESS'];

        $sql = "SELECT mdt.*, mr.record_number, mr.record_status, mr.consultation_date,
                       p.pet_name, p.species, p.breed,
                       CONCAT(c.first_name, ' ', c.last_name) AS owner_name,
                       CONCAT(ord.first_name, ' ', ord.last_name) AS ordered_by_name,
                       CONCAT(rec.first_name, ' ', rec.last_name) AS recorded_by_name,
                       CONCAT(rvw.first_name, ' ', rvw.last_name) AS reviewed_by_name
                FROM medical_diagnostic_test mdt
                JOIN medical_record mr ON mr.medical_record_id = mdt.medical_record_id
                JOIN pet p ON p.pet_id = mdt.pet_id
                JOIN customer c ON c.customer_id = mr.customer_id
                LEFT JOIN employee ord ON ord.employee_id = mdt.ordered_by_employee_id
                LEFT JOIN employee rec ON rec.employee_id = mdt.result_recorded_by_employee_id
                LEFT JOIN employee rvw ON rvw.employee_id = mdt.reviewed_by_employee_id
                WHERE mdt.business_unit_id = ?";
        $params = [self::UNIT_ID];

        if ($status === 'PENDING_ALL') {
            $sql .= " AND mdt.status IN ('PENDING', 'IN_PROGRESS')";
        } elseif (in_array($status, self::DIAGNOSTIC_STATUSES, true)) {
            $sql .= " AND mdt.status = ?";
            $params[] = $status;
        }
        if (isset(self::DIAGNOSTIC_CATEGORIES[$category])) {
            $sql .= " AND mdt.test_category = ?";
            $params[] = $category;
        }
        if ($abnormalOnly) {
            $sql .= " AND mdt.is_abnormal = 1";
        }
        if ($q !== '') {
            $like = '%' . $q . '%';
            $sql .= " AND (mdt.test_name LIKE ? OR mr.record_number LIKE ? OR p.pet_name LIKE ? OR CONCAT(c.first_name, ' ', c.last_name) LIKE ?)";
            array_push($params, $like, $like, $like, $like);
        }

        $sql .= " ORDER BY CASE mdt.status WHEN 'PENDING' THEN 0 WHEN 'IN_PROGRESS' THEN 1 WHEN 'COMPLETED' THEN 2 ELSE 3 END ASC,
                           mdt.is_abnormal DESC, mdt.ordered_at DESC
                  LIMIT 150";
        $stmt = $db->prepare($sql);
        $stmt->execute($params);

        return [
            'diagnostics' => $stmt->fetchAll(),
            'counts' => $counts,
        ];
    }

    public static function orderDiagnosticTest(PDO $db, int $recordId, array $input, int $actorUserId, ?int $vetEmpId): array
    {
        $auth = self::assertAuthorizedVeterinarianActor($db, $actorUserId, $vetEmpId);
        if (!$auth['ok']) {
            return $auth;
        }

        $testName = trim((string)($input['test_name'] ?? ''));
        $category = trim((string)($input['test_category'] ?? 'BLOOD_WORK'));
        $markAwaiting = !empty($input['mark_awaiting']);
        $referenceRange = self::nullableTrim($input['reference_range'] ?? '', 255);

        if ($testName === '' || mb_strlen($testName) > 200) {
            return ['ok' => false, 'code' => 422, 'error' => 'Provide a diagnostic test name (up to 200 characters).'];
        }
        if (!isset(self::DIAGNOSTIC_CATEGORIES[$category])) {
            $category = 'OTHER';
        }

        $db->beginTransaction();
        try {
            $lock = $db->prepare('SELECT medical_record_id, record_number, pet_id, record_status FROM medical_record WHERE medical_record_id = ? AND business_unit_id = ? FOR UPDATE');
            $lock->execute([$recordId, self::UNIT_ID]);
            $rec = $lock->fetch();
            if (!$rec) {
                $db->rollBack();
                return ['ok' => false, 'code' => 404, 'error' => 'Medical record not found.'];
            }
            if (in_array((string)$rec['record_status'], ['FINALIZED', 'REVISED'], true)) {
                $db->rollBack();
                return ['ok' => false, 'code' => 409, 'error' => 'Cannot order new diagnostics directly onto a finalized record. Open a follow-up medical record instead.'];
            }

            $db->prepare(
                "INSERT INTO medical_diagnostic_test (
                    medical_record_id, business_unit_id, pet_id, test_name, test_category,
                    status, ordered_by_employee_id, reference_range
                ) VALUES (?, ?, ?, ?, ?, 'PENDING', ?, ?)"
            )->execute([
                $recordId, self::UNIT_ID, (int)$rec['pet_id'], $testName, $category,
                $vetEmpId, $referenceRange,
            ]);
            $testId = (int)$db->lastInsertId();

            if ($markAwaiting && (string)$rec['record_status'] === 'IN_PROGRESS') {
                $db->prepare("UPDATE medical_record SET record_status = 'AWAITING_TEST_RESULTS', updated_by_user_id = ?, updated_at = NOW() WHERE medical_record_id = ?")
                    ->execute([$actorUserId, $recordId]);
            }

            Audit::record(
                $db,
                'vetclinic.clinical.diagnostic_ordered',
                "Ordered diagnostic test '$testName' on chart {$rec['record_number']}.",
                self::UNIT_ID,
                $actorUserId,
                $vetEmpId,
                null,
                'PENDING',
                'medical_diagnostic_test',
                $testId
            );
            $db->commit();
            return ['ok' => true, 'code' => 200, 'diagnostic_test_id' => $testId];
        } catch (\Throwable $e) {
            $db->rollBack();
            return ['ok' => false, 'code' => 500, 'error' => 'Failed to order diagnostic test: ' . $e->getMessage()];
        }
    }

    public static function recordDiagnosticResult(PDO $db, int $testId, array $input, int $actorUserId, ?int $vetEmpId): array
    {
        $auth = self::assertAuthorizedVeterinarianActor($db, $actorUserId, $vetEmpId);
        if (!$auth['ok']) {
            return $auth;
        }

        $status = trim((string)($input['status'] ?? 'COMPLETED'));
        if (!in_array($status, self::DIAGNOSTIC_STATUSES, true)) {
            return ['ok' => false, 'code' => 422, 'error' => 'Invalid diagnostic status.'];
        }
        $resultSummary = self::nullableTrim($input['result_summary'] ?? '', 4000);
        $referenceRange = self::nullableTrim($input['reference_range'] ?? '', 255);
        $interpretation = self::nullableTrim($input['clinical_interpretation'] ?? '', 4000);
        $isAbnormal = !empty($input['is_abnormal']) ? 1 : 0;
        $markReviewed = !isset($input['mark_reviewed']) || !empty($input['mark_reviewed']);

        if ($status === 'COMPLETED' && $resultSummary === null) {
            return ['ok' => false, 'code' => 422, 'error' => 'Result summary is required when marking a diagnostic test as Completed.'];
        }

        $db->beginTransaction();
        try {
            $lock = $db->prepare(
                "SELECT mdt.*, mr.record_number
                 FROM medical_diagnostic_test mdt
                 JOIN medical_record mr ON mr.medical_record_id = mdt.medical_record_id
                 WHERE mdt.diagnostic_test_id = ? AND mdt.business_unit_id = ?
                 FOR UPDATE"
            );
            $lock->execute([$testId, self::UNIT_ID]);
            $row = $lock->fetch();
            if (!$row) {
                $db->rollBack();
                return ['ok' => false, 'code' => 404, 'error' => 'Diagnostic test not found.'];
            }

            $oldStatus = (string)$row['status'];
            $recordedBy = $status === 'COMPLETED' ? ($row['result_recorded_by_employee_id'] ?: $vetEmpId) : $row['result_recorded_by_employee_id'];
            $recordedAt = $status === 'COMPLETED' ? ($row['result_recorded_at'] ?: date('Y-m-d H:i:s')) : $row['result_recorded_at'];
            $reviewedBy = ($status === 'COMPLETED' && $markReviewed) ? $vetEmpId : $row['reviewed_by_employee_id'];
            $reviewedAt = ($status === 'COMPLETED' && $markReviewed) ? date('Y-m-d H:i:s') : $row['reviewed_at'];

            $db->prepare(
                "UPDATE medical_diagnostic_test
                 SET status = ?, result_summary = ?, reference_range = ?, clinical_interpretation = ?,
                     is_abnormal = ?, result_recorded_by_employee_id = ?, result_recorded_at = ?,
                     reviewed_by_employee_id = ?, reviewed_at = ?, updated_at = NOW()
                 WHERE diagnostic_test_id = ? AND business_unit_id = ?"
            )->execute([
                $status, $resultSummary, $referenceRange, $interpretation,
                $isAbnormal, $recordedBy, $recordedAt,
                $reviewedBy, $reviewedAt,
                $testId, self::UNIT_ID,
            ]);

            Audit::record(
                $db,
                'vetclinic.clinical.diagnostic_updated',
                "Updated diagnostic '{$row['test_name']}' ({$row['record_number']}) to $status" . ($isAbnormal ? ' [ABNORMAL]' : '') . '.',
                self::UNIT_ID,
                $actorUserId,
                $vetEmpId,
                $oldStatus,
                $status,
                'medical_diagnostic_test',
                $testId
            );
            $db->commit();
            return ['ok' => true, 'code' => 200, 'medical_record_id' => (int)$row['medical_record_id']];
        } catch (\Throwable $e) {
            $db->rollBack();
            return ['ok' => false, 'code' => 500, 'error' => 'Failed to save diagnostic result: ' . $e->getMessage()];
        }
    }

    // =========================================================================
    // 6. CLINICAL TREATMENTS & MEDICATION (NO AUTOMATIC BILLING LINKAGE)
    // =========================================================================

    public static function addTreatment(PDO $db, int $recordId, array $input, int $actorUserId, ?int $vetEmpId): array
    {
        $auth = self::assertAuthorizedVeterinarianActor($db, $actorUserId, $vetEmpId);
        if (!$auth['ok']) {
            return $auth;
        }

        $name = trim((string)($input['treatment_name'] ?? ''));
        $type = trim((string)($input['treatment_type'] ?? 'PROCEDURE'));
        $status = trim((string)($input['status'] ?? 'ADMINISTERED'));
        $dosage = self::nullableTrim($input['dosage_or_details'] ?? '', 255);
        $route = self::nullableTrim($input['route'] ?? '', 80);
        $notes = self::nullableTrim($input['clinical_notes'] ?? '', 2000);

        if ($name === '' || mb_strlen($name) > 200) {
            return ['ok' => false, 'code' => 422, 'error' => 'Provide a treatment or medication name.'];
        }
        if (!isset(self::TREATMENT_TYPES[$type])) {
            $type = 'OTHER';
        }
        if (!in_array($status, self::TREATMENT_STATUSES, true)) {
            $status = 'ADMINISTERED';
        }

        $db->beginTransaction();
        try {
            $lock = $db->prepare('SELECT medical_record_id, record_number, pet_id, record_status FROM medical_record WHERE medical_record_id = ? AND business_unit_id = ? FOR UPDATE');
            $lock->execute([$recordId, self::UNIT_ID]);
            $rec = $lock->fetch();
            if (!$rec) {
                $db->rollBack();
                return ['ok' => false, 'code' => 404, 'error' => 'Medical record not found.'];
            }
            if (in_array((string)$rec['record_status'], ['FINALIZED', 'REVISED'], true)) {
                $db->rollBack();
                return ['ok' => false, 'code' => 409, 'error' => 'Cannot add treatments directly onto a finalized record without opening a new clinical consultation.'];
            }

            $adminAt = $status === 'ADMINISTERED' ? date('Y-m-d H:i:s') : null;
            $db->prepare(
                "INSERT INTO medical_treatment (
                    medical_record_id, business_unit_id, pet_id, treatment_type, treatment_name,
                    dosage_or_details, route, status, administered_by_employee_id, administered_at, clinical_notes
                ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)"
            )->execute([
                $recordId, self::UNIT_ID, (int)$rec['pet_id'], $type, $name,
                $dosage, $route, $status, $vetEmpId, $adminAt, $notes,
            ]);
            $tid = (int)$db->lastInsertId();

            // Strictly NO invoice / billing / performed_service mutations here!
            Audit::record(
                $db,
                'vetclinic.clinical.treatment_recorded',
                "Recorded clinical treatment '$name' ($status) on chart {$rec['record_number']}.",
                self::UNIT_ID,
                $actorUserId,
                $vetEmpId,
                null,
                $status,
                'medical_treatment',
                $tid
            );
            $db->commit();
            return ['ok' => true, 'code' => 200, 'treatment_id' => $tid];
        } catch (\Throwable $e) {
            $db->rollBack();
            return ['ok' => false, 'code' => 500, 'error' => 'Failed to record treatment: ' . $e->getMessage()];
        }
    }

    // =========================================================================
    // 7. VETERINARIAN-ISSUED PRESCRIPTIONS
    // =========================================================================

    public static function listPrescriptions(PDO $db, array $filters = []): array
    {
        $status = trim((string)($filters['status'] ?? ''));
        if (!in_array($status, self::RX_STATUSES, true)) {
            $status = '';
        }
        $q = trim((string)($filters['q'] ?? ''));
        $petId = (int)($filters['pet_id'] ?? 0);

        $counts = ['total' => 0, 'ACTIVE' => 0, 'COMPLETED' => 0, 'DISCONTINUED' => 0];
        $cntStmt = $db->query('SELECT rx_status, COUNT(*) AS cnt FROM medical_prescription WHERE business_unit_id = 2 GROUP BY rx_status');
        foreach ($cntStmt->fetchAll() as $cr) {
            $st = (string)$cr['rx_status'];
            $n = (int)$cr['cnt'];
            if (isset($counts[$st])) {
                $counts[$st] = $n;
            }
            $counts['total'] += $n;
        }

        $sql = "SELECT mp.*, mr.record_number, mr.record_status,
                       p.pet_name, p.species, p.breed,
                       CONCAT(c.first_name, ' ', c.last_name) AS owner_name, c.phone AS owner_phone,
                       CONCAT(e.first_name, ' ', e.last_name) AS prescriber_name, e.position AS prescriber_position
                FROM medical_prescription mp
                JOIN medical_record mr ON mr.medical_record_id = mp.medical_record_id
                JOIN pet p ON p.pet_id = mp.pet_id
                JOIN customer c ON c.customer_id = mp.customer_id
                LEFT JOIN employee e ON e.employee_id = mp.prescribed_by_employee_id
                WHERE mp.business_unit_id = ?";
        $params = [self::UNIT_ID];

        if ($status !== '') {
            $sql .= " AND mp.rx_status = ?";
            $params[] = $status;
        }
        if ($petId > 0) {
            $sql .= " AND mp.pet_id = ?";
            $params[] = $petId;
        }
        if ($q !== '') {
            $like = '%' . $q . '%';
            $sql .= " AND (mp.prescription_number LIKE ? OR mp.medication_name LIKE ? OR p.pet_name LIKE ? OR CONCAT(c.first_name, ' ', c.last_name) LIKE ? OR mr.record_number LIKE ?)";
            array_push($params, $like, $like, $like, $like, $like);
        }

        $sql .= " ORDER BY CASE mp.rx_status WHEN 'ACTIVE' THEN 0 WHEN 'COMPLETED' THEN 1 ELSE 2 END ASC, mp.issued_at DESC, mp.prescription_id DESC LIMIT 150";
        $stmt = $db->prepare($sql);
        $stmt->execute($params);

        return [
            'prescriptions' => $stmt->fetchAll(),
            'counts' => $counts,
        ];
    }

    public static function issuePrescription(PDO $db, int $recordId, array $input, int $actorUserId, ?int $vetEmpId): array
    {
        $auth = self::assertAuthorizedVeterinarianActor($db, $actorUserId, $vetEmpId);
        if (!$auth['ok']) {
            return ['ok' => false, 'code' => 403, 'errors' => ['general' => (string)$auth['error']]];
        }

        $medication = trim((string)($input['medication_name'] ?? ''));
        $strength = self::nullableTrim($input['strength'] ?? '', 80);
        $dosage = trim((string)($input['dosage'] ?? ''));
        $route = trim((string)($input['route'] ?? 'Oral (PO)'));
        $frequency = trim((string)($input['frequency'] ?? ''));
        $duration = trim((string)($input['duration'] ?? ''));
        $quantity = self::nullableTrim($input['quantity'] ?? '', 80);
        $refills = max(0, min(12, (int)($input['refills_allowed'] ?? 0)));
        $instructions = trim((string)($input['instructions'] ?? ''));

        $errors = [];
        if ($medication === '' || mb_strlen($medication) > 200) {
            $errors['medication_name'] = 'Medication name is required.';
        }
        if ($dosage === '' || mb_strlen($dosage) > 120) {
            $errors['dosage'] = 'Dosage is required (e.g. 1 tablet or 2.5 mL).';
        }
        if ($frequency === '' || mb_strlen($frequency) > 120) {
            $errors['frequency'] = 'Frequency is required (e.g. Every 12 hours).';
        }
        if ($duration === '' || mb_strlen($duration) > 120) {
            $errors['duration'] = 'Duration is required (e.g. 7 days).';
        }
        if ($instructions === '') {
            $errors['instructions'] = 'Dispensing and owner administration instructions are required.';
        }
        if ($errors !== []) {
            return ['ok' => false, 'code' => 422, 'errors' => $errors];
        }
        if ($route === '' || mb_strlen($route) > 60) {
            $route = 'Oral (PO)';
        }

        $db->beginTransaction();
        try {
            $lock = $db->prepare('SELECT medical_record_id, record_number, pet_id, customer_id, record_status FROM medical_record WHERE medical_record_id = ? AND business_unit_id = ? FOR UPDATE');
            $lock->execute([$recordId, self::UNIT_ID]);
            $rec = $lock->fetch();
            if (!$rec) {
                $db->rollBack();
                return ['ok' => false, 'code' => 404, 'errors' => ['general' => 'Medical record not found.']];
            }
            if (in_array((string)$rec['record_status'], ['FINALIZED', 'REVISED'], true)) {
                $db->rollBack();
                return ['ok' => false, 'code' => 409, 'errors' => ['general' => 'Cannot issue a new prescription onto a finalized medical record. Create a new clinical chart or follow-up consultation for this patient.']];
            }

            $tmpRx = 'RX-TMP-' . bin2hex(random_bytes(5));
            $db->prepare(
                "INSERT INTO medical_prescription (
                    prescription_number, medical_record_id, business_unit_id, pet_id, customer_id,
                    prescribed_by_employee_id, prescribed_by_user_id,
                    medication_name, strength, dosage, route, frequency, duration, quantity,
                    refills_allowed, instructions, rx_status
                ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'ACTIVE')"
            )->execute([
                $tmpRx, $recordId, self::UNIT_ID, (int)$rec['pet_id'], (int)$rec['customer_id'],
                $vetEmpId, $actorUserId,
                $medication, $strength, $dosage, $route, $frequency, $duration, $quantity,
                $refills, $instructions,
            ]);
            $rxId = (int)$db->lastInsertId();
            $rxNum = 'RX-' . str_pad((string)$rxId, 5, '0', STR_PAD_LEFT);
            $db->prepare('UPDATE medical_prescription SET prescription_number = ? WHERE prescription_id = ?')
                ->execute([$rxNum, $rxId]);

            Audit::record(
                $db,
                'vetclinic.clinical.prescription_issued',
                "Issued prescription $rxNum ($medication, $dosage, $frequency for $duration) on chart {$rec['record_number']}.",
                self::UNIT_ID,
                $actorUserId,
                $vetEmpId,
                null,
                'ACTIVE',
                'medical_prescription',
                $rxId
            );
            $db->commit();
            return ['ok' => true, 'code' => 200, 'prescription_id' => $rxId, 'prescription_number' => $rxNum];
        } catch (\Throwable $e) {
            $db->rollBack();
            return ['ok' => false, 'code' => 500, 'errors' => ['general' => 'Failed to issue prescription: ' . $e->getMessage()]];
        }
    }

    /**
     * Preserve prescription history: only ACTIVE -> COMPLETED or ACTIVE -> DISCONTINUED allowed.
     * Never deletes or reactivates closed prescriptions.
     */
    public static function updatePrescriptionStatus(
        PDO $db,
        int $rxId,
        string $targetStatus,
        string $reason,
        int $actorUserId,
        ?int $vetEmpId
    ): array {
        $auth = self::assertAuthorizedVeterinarianActor($db, $actorUserId, $vetEmpId);
        if (!$auth['ok']) {
            return $auth;
        }

        if (!in_array($targetStatus, ['COMPLETED', 'DISCONTINUED'], true)) {
            return ['ok' => false, 'code' => 422, 'error' => 'Prescriptions can only be marked Completed or Discontinued.'];
        }
        $reason = trim($reason);
        if ($targetStatus === 'DISCONTINUED' && mb_strlen($reason) < 5) {
            return ['ok' => false, 'code' => 422, 'error' => 'Provide a brief clinical reason when discontinuing a prescription.'];
        }

        $db->beginTransaction();
        try {
            $lock = $db->prepare('SELECT * FROM medical_prescription WHERE prescription_id = ? AND business_unit_id = ? FOR UPDATE');
            $lock->execute([$rxId, self::UNIT_ID]);
            $rx = $lock->fetch();
            if (!$rx) {
                $db->rollBack();
                return ['ok' => false, 'code' => 404, 'error' => 'Prescription not found.'];
            }
            if ((string)$rx['rx_status'] !== 'ACTIVE') {
                $db->rollBack();
                return ['ok' => false, 'code' => 409, 'error' => 'Only active prescriptions can be updated. Historical prescriptions are immutable.'];
            }

            $db->prepare(
                'UPDATE medical_prescription SET rx_status = ?, status_reason = ?, updated_at = NOW() WHERE prescription_id = ? AND business_unit_id = ?'
            )->execute([$targetStatus, $reason !== '' ? mb_substr($reason, 0, 255) : null, $rxId, self::UNIT_ID]);

            Audit::record(
                $db,
                'vetclinic.clinical.prescription_status',
                "Marked prescription {$rx['prescription_number']} ({$rx['medication_name']}) as $targetStatus" . ($reason !== '' ? ": $reason" : '.'),
                self::UNIT_ID,
                $actorUserId,
                $vetEmpId,
                'ACTIVE',
                $targetStatus,
                'medical_prescription',
                $rxId
            );
            $db->commit();
            return ['ok' => true, 'code' => 200, 'medical_record_id' => (int)$rx['medical_record_id']];
        } catch (\Throwable $e) {
            $db->rollBack();
            return ['ok' => false, 'code' => 500, 'error' => 'Failed to update prescription status: ' . $e->getMessage()];
        }
    }

    /**
     * Fetch active (open) medical records for searchable comboboxes on Diagnostics / Prescriptions pages.
     */
    public static function listActiveRecordsForSelection(PDO $db, int $limit = 60): array
    {
        $stmt = $db->prepare(
            "SELECT mr.medical_record_id, mr.record_number, mr.consultation_date, mr.record_status,
                    p.pet_id, p.pet_name, p.species,
                    CONCAT(c.first_name, ' ', c.last_name) AS owner_name
             FROM medical_record mr
             JOIN pet p ON p.pet_id = mr.pet_id
             JOIN customer c ON c.customer_id = mr.customer_id
             WHERE mr.business_unit_id = 2
               AND mr.record_status IN ('IN_PROGRESS', 'AWAITING_TEST_RESULTS')
             ORDER BY mr.updated_at DESC
             LIMIT " . max(1, min(100, $limit))
        );
        $stmt->execute();
        return $stmt->fetchAll();
    }

    private static function nullableTrim(mixed $v, int $maxLen): ?string
    {
        if (!is_string($v)) {
            return null;
        }
        $t = trim($v);
        if ($t === '') {
            return null;
        }
        return mb_substr($t, 0, $maxLen);
    }
}
