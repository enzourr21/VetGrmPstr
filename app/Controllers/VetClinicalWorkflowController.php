<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\Controller;
use App\Core\CSRF;
use App\Core\Session;
use App\Services\DiagnosticReportStorageService;
use App\Services\VetClinicalAuthService;
use App\Services\VetClinicalSettingsService;
use App\Services\VetClinicalWorkflowService;
use App\Services\VeterinarianClinicalService;
use App\Services\VetWalkInQueueService;

/**
 * Veterinary Clinic (Unit 2) Stage 2 Staff Clinical Workflow Controller.
 *
 * Thin HTTP adapter delegating all business validation, locking, chronological floor
 * checks, RBAC matrix checks, and Audit::record() calls to Stage 1 services:
 * - VetClinicalWorkflowService
 * - VetClinicalAuthService
 * - VetClinicalSettingsService
 * - DiagnosticReportStorageService
 */
final class VetClinicalWorkflowController extends Controller
{
    private const UNIT_ID = VetClinicalWorkflowService::UNIT_ID;

    private function wantsJson(): bool
    {
        if ($this->isAsyncJsonRequest()) {
            return true;
        }
        $accept = strtolower((string)($_SERVER['HTTP_ACCEPT'] ?? ''));
        return str_contains($accept, 'application/json');
    }

    private function respondError(string $message, string $redirectUrl, int $status = 422, array $errors = []): never
    {
        if ($this->wantsJson()) {
            $this->respondJsonPayload([
                'ok' => false,
                'code' => $status,
                'error' => $message,
                'errors' => $errors,
            ], $status);
        }
        if ($status === 403) {
            $this->forbidden($message);
        }
        if ($status === 404) {
            $this->notFound();
        }
        Session::flash('error', $message);
        $this->redirect($redirectUrl);
    }

    private function respondSuccess(string $message, string $redirectUrl, array $extra = [], int $status = 200): never
    {
        if ($this->wantsJson()) {
            $this->respondJsonPayload(array_merge([
                'ok' => true,
                'message' => $message,
            ], $extra), $status);
        }
        Session::flash('success', $message);
        $this->redirect($redirectUrl);
    }

    private function firstErrorMessage(array $result, string $fallback = 'Action could not be completed.'): string
    {
        $errors = $result['errors'] ?? [];
        if (is_array($errors) && $errors !== []) {
            $first = reset($errors);
            if (is_string($first) && trim($first) !== '') {
                return $first;
            }
        }
        return $fallback;
    }

    /**
     * Resolve and authenticate an active Unit-2 staff session (or Super Administrator).
     * Non-Unit-2 staff, customers, username-authenticated sessions, and unaccepted invitations are rejected (403).
     *
     * @return array{
     *   uid:int,
     *   employee_id:?int,
     *   staff_name:string,
     *   position:string,
     *   roles:string[],
     *   is_super:bool,
     *   is_bm:bool,
     *   is_recep:bool,
     *   is_nurse:bool,
     *   is_vet:bool
     * }
     */
    private function requireUnit2Staff(): array
    {
        $userId = Session::get('user_id');
        if (!$userId) {
            if ($this->wantsJson()) {
                $this->respondJsonPayload(['ok' => false, 'code' => 401, 'error' => 'Authentication required.'], 401);
            }
            Session::set('return_to', $_SERVER['REQUEST_URI'] ?? '/vet/clinical/pending-followup');
            $this->redirect('/login');
        }

        $baseContext = Session::get('base_context', Session::get('employee_id') ? 'employee' : 'customer');
        $activeContext = Session::get('active_context', $baseContext);
        $authMethod = Session::get('auth_method', 'email');
        if ($baseContext !== 'employee' || $activeContext === 'customer' || $authMethod === 'username') {
            $this->forbidden('An email-authenticated Veterinary Clinic staff session is required.');
        }

        $uid = (int)$userId;
        $this->requireInvitationAcceptedForSession(
            $uid,
            'Your employee account must complete invitation activation before accessing Veterinary Clinic workflows.'
        );

        $acctStmt = $this->db->prepare("SELECT account_status, email FROM user_account WHERE user_account_id = ? LIMIT 1");
        $acctStmt->execute([$uid]);
        $acct = $acctStmt->fetch();
        if (!$acct || (string)$acct['account_status'] !== 'active') {
            $this->forbidden('Your account is not active.');
        }

        $isSuper = $this->isSuperAdmin();

        $empStmt = $this->db->prepare(
            "SELECT employee_id, first_name, last_name, position
             FROM employee
             WHERE user_account_id = ? AND business_unit_id = ? AND employee_status = 'active'
             LIMIT 1"
        );
        $empStmt->execute([$uid, self::UNIT_ID]);
        $emp = $empStmt->fetch();
        $empId = $emp ? (int)$emp['employee_id'] : null;

        $roles = [];
        if ($emp) {
            $rStmt = $this->db->prepare(
                "SELECT r.role_name
                 FROM account_role ar
                 JOIN role r ON r.role_id = ar.role_id
                 WHERE ar.user_account_id = ? AND ar.business_unit_id = ?"
            );
            $rStmt->execute([$uid, self::UNIT_ID]);
            $roles = $rStmt->fetchAll(\PDO::FETCH_COLUMN);
        }

        $isBm = $isSuper || in_array('BUSINESS_MANAGER', $roles, true);
        $isRecep = $isSuper || in_array('RECEPTIONIST', $roles, true);
        $isNurse = $isSuper || count(array_intersect($roles, VetClinicalAuthService::ROLES_NURSE)) > 0;
        $isVet = $isSuper || count(array_intersect($roles, VetClinicalAuthService::ROLES_VETERINARIAN)) > 0;
        $isAssistant = $isSuper || count(array_intersect($roles, VetClinicalAuthService::ROLES_ASSISTANT)) > 0;

        // When Super Admin or multi-role staff switches into a specific Unit-2 clinical interface, reflect that role's UI scope
        $activeIface = (string)Session::get('active_workspace_interface', '');
        if ($activeIface === 'vetclinic-vet-assistant' && ($isSuper || $isAssistant)) {
            $isVet = false;
            $isNurse = false;
            $isRecep = false;
            $isBm = false;
            $isAssistant = true;
        } elseif ($activeIface === 'vetclinic-vet-nurse' && ($isSuper || $isNurse)) {
            $isVet = false;
            $isRecep = false;
            $isBm = false;
            $isNurse = true;
            $isAssistant = false;
        }

        if (!$isSuper && !$isBm && !$isRecep && !$isNurse && !$isVet && !$isAssistant) {
            $this->forbidden('Veterinary Clinic staff authorization is required to access this workspace.');
        }

        $staffName = $emp
            ? trim((string)$emp['first_name'] . ' ' . (string)$emp['last_name'])
            : (string)($acct['email'] ?? 'Administrator');
        $position = $emp ? (string)$emp['position'] : 'System Administrator';

        return [
            'uid' => $uid,
            'employee_id' => $empId,
            'staff_name' => $staffName,
            'position' => $position,
            'roles' => $roles,
            'is_super' => $isSuper,
            'is_bm' => $isBm,
            'is_recep' => $isRecep,
            'is_nurse' => $isNurse,
            'is_vet' => $isVet,
            'is_assistant' => $isAssistant,
        ];
    }

    // =========================================================================
    // A. Clinic Clinical Settings (Business Manager Only)
    // =========================================================================

    public function settings(): void
    {
        $staff = $this->requireUnit2Staff();
        $auth = VetClinicalAuthService::assertBusinessManager($this->db, $staff['uid'], $staff['employee_id']);
        if (!$auth['ok']) {
            $this->forbidden((string)$auth['error']);
        }

        $settings = VetClinicalSettingsService::getSettings($this->db);
        $this->render('vetclinic_clinical/settings', [
            'title' => 'Veterinary Clinic — Clinical Settings',
            'staff' => $staff,
            'settings' => $settings,
        ]);
    }

    public function updateSettings(): void
    {
        $staff = $this->requireUnit2Staff();
        CSRF::check();

        $redirectUrl = trim((string)($_POST['redirect_to'] ?? ''));
        if ($redirectUrl === '' || !str_starts_with($redirectUrl, '/') || str_starts_with($redirectUrl, '//')) {
            $redirectUrl = '/vet/clinical/settings';
        }

        $res = VetClinicalSettingsService::updateClinicalSettings(
            $this->db,
            $_POST,
            $staff['uid'],
            $staff['employee_id']
        );
        if (!$res['ok']) {
            $this->respondError(
                $this->firstErrorMessage($res, 'Could not update clinical settings.'),
                $redirectUrl,
                (int)($res['code'] ?? 422),
                $res['errors'] ?? []
            );
        }

        $this->respondSuccess('Veterinary Clinic clinical settings updated.', $redirectUrl, [
            'settings' => $res['settings'] ?? null,
        ]);
    }

    // =========================================================================
    // B. Pending Follow-Up Queue (Receptionist, Vet Nurse, Veterinarian)
    // =========================================================================

    public function pendingFollowUp(): void
    {
        $staff = $this->requireUnit2Staff();
        if (!$staff['is_recep'] && !$staff['is_nurse'] && !$staff['is_vet']) {
            $this->forbidden('Receptionist, Veterinary Nurse, or Veterinarian access is required for the Pending Follow-Up queue.');
        }

        $queue = VetClinicalWorkflowService::listPendingFollowUpQueue($this->db);
        $settings = VetClinicalSettingsService::getSettings($this->db);

        $this->render('vetclinic_clinical/pending_followup', [
            'title' => 'Pending Follow-Up Queue — Veterinary Clinic',
            'staff' => $staff,
            'queue' => $queue,
            'settings' => $settings,
        ]);
    }

    // =========================================================================
    // B2. Unit-2 Walk-in Queue & Claim Flow (Nurse / Vet Take-Over)
    // =========================================================================

    public function walkInQueue(): void
    {
        $staff = $this->requireUnit2Staff();
        if (!$staff['is_recep'] && !$staff['is_nurse'] && !$staff['is_vet'] && !$staff['is_assistant']) {
            $this->forbidden('Veterinary Clinic clinical or reception access is required for the Walk-in Queue.');
        }

        $queue = VetWalkInQueueService::listWaitingQueue($this->db);
        $settings = VetClinicalSettingsService::getSettings($this->db);

        $this->render('vetclinic_clinical/walk_in_queue', [
            'title' => 'Walk-in Queue — Veterinary Clinic',
            'staff' => $staff,
            'queue' => $queue,
            'settings' => $settings,
        ]);
    }

    public function startWalkInIntake(int $id): void
    {
        $staff = $this->requireUnit2Staff();
        CSRF::check();

        if (empty($staff['is_assistant']) && empty($staff['is_super'])) {
            $this->respondError(
                'Start Intake is for Veterinary Assistants. Veterinarians and Vet Nurses should use Claim Attending Clinician.',
                '/vetclinic/vet/appointments?view=walkins',
                403
            );
        }

        $res = VetWalkInQueueService::startWalkInIntake(
            $this->db,
            $id,
            $staff['uid'],
            $staff['employee_id']
        );

        $fallbackUrl = '/vetclinic/vet/appointments?view=walkins';
        if (!$res['ok']) {
            $this->respondError(
                (string)($res['error'] ?? 'Could not start walk-in intake.'),
                $fallbackUrl,
                (int)($res['code'] ?? 422)
            );
        }

        $recordId = (int)$res['medical_record_id'];
        $visitId = !empty($res['visit_id']) ? (int)$res['visit_id'] : 0;
        $redirectUrl = "/vet/clinical/consultations/{$recordId}" . ($visitId > 0 ? "?visit_id={$visitId}" : '');
        $msg = !empty($res['already_started'])
            ? "Reopened walk-in intake for #{$id}. Attending clinician is still unassigned."
            : "Walk-in intake started for #{$id}. The case remains on the Walk-in Queue until a Veterinarian or Vet Nurse claims it.";

        $this->respondSuccess($msg, $redirectUrl, [
            'appointment_id' => $id,
            'medical_record_id' => $recordId,
            'visit_id' => $visitId > 0 ? $visitId : null,
            'redirect_url' => $redirectUrl,
        ]);
    }

    public function claimWalkIn(int $id): void
    {
        $staff = $this->requireUnit2Staff();
        CSRF::check();

        if (!$staff['is_nurse'] && !$staff['is_vet']) {
            $this->respondError(
                'Only active Veterinary Nurses and Veterinarians can claim attending clinician ownership for walk-in patients.',
                '/vetclinic/vet/appointments?view=walkins',
                403
            );
        }

        $res = VetWalkInQueueService::claimWalkIn(
            $this->db,
            $id,
            $staff['uid'],
            $staff['employee_id']
        );

        $fallbackUrl = '/vetclinic/vet/appointments?view=walkins';

        if (!$res['ok']) {
            $this->respondError(
                (string)($res['error'] ?? 'Could not claim walk-in patient.'),
                $fallbackUrl,
                (int)($res['code'] ?? 422)
            );
        }

        $recordId = (int)$res['medical_record_id'];
        $visitId = !empty($res['visit_id']) ? (int)$res['visit_id'] : (!empty($res['encounter_ids'][0]) ? (int)$res['encounter_ids'][0] : 0);

        $rawParticipants = $_POST['participant_employee_ids'] ?? [];
        $participantIds = is_array($rawParticipants) ? array_map('intval', $rawParticipants) : [];
        if ($participantIds !== []) {
            $claimedMrIds = array_values(array_map('intval', (array)($res['medical_record_ids'] ?? [$recordId])));
            $claimedEncIds = array_values(array_map('intval', (array)($res['encounter_ids'] ?? ($visitId > 0 ? [$visitId] : []))));
            foreach ($claimedMrIds as $idx => $cmrId) {
                if ($cmrId <= 0) {
                    continue;
                }
                $cEncId = isset($claimedEncIds[$idx]) && $claimedEncIds[$idx] > 0 ? $claimedEncIds[$idx] : null;
                VeterinarianClinicalService::saveConsultationParticipants(
                    $this->db,
                    $cmrId,
                    $participantIds,
                    (int)$staff['uid'],
                    $cEncId
                );
            }
        }

        $redirectUrl = "/vet/clinical/consultations/{$recordId}" . ($visitId > 0 ? "?visit_id={$visitId}" : '');
        $extraCount = count($res['medical_record_ids'] ?? []) - 1;
        $msg = $extraCount > 0
            ? "Walk-in #{$id} claimed as Attending Clinician (+{$extraCount} additional pet consultation(s) initialized)."
            : "Walk-in #{$id} claimed as Attending Clinician.";

        $this->respondSuccess($msg, $redirectUrl, [
            'appointment_id' => $id,
            'medical_record_id' => $recordId,
            'visit_id' => $visitId > 0 ? $visitId : null,
            'medical_record_ids' => $res['medical_record_ids'] ?? [$recordId],
            'claimed_at_utc' => $res['claimed_at_utc'] ?? null,
            'redirect_url' => $redirectUrl,
        ]);
    }

    // =========================================================================
    // C. Check-In & Revisit Linking (Receptionist, Vet Nurse, Veterinarian)
    // =========================================================================

    public function checkIn(): void
    {
        $this->requireUnit2Staff();
        // Retired standalone revisit-linking check-in page; redirect to Appointments workspace
        $this->redirect('/vetclinic/vet/appointments');
    }

    private function loadOpenConsultationsForPet(int $petId): array
    {
        $stmt = $this->db->prepare(
            "SELECT mr.medical_record_id, mr.record_number, mr.record_status, mr.assessment_stage,
                    mr.encounter_started_at, mr.initial_assessment_completed_at,
                    COALESCE(mr.initial_assessment_completed_at, mr.encounter_started_at) AS header_display_at,
                    (SELECT COUNT(*) FROM clinical_encounter ce WHERE ce.medical_record_id = mr.medical_record_id) AS encounter_count
             FROM medical_record mr
             WHERE mr.pet_id = ? AND mr.business_unit_id = ?
               AND mr.record_status IN ('IN_PROGRESS', 'AWAITING_TEST_RESULTS')
             ORDER BY mr.encounter_started_at DESC, mr.medical_record_id DESC"
        );
        $stmt->execute([$petId, self::UNIT_ID]);
        return $stmt->fetchAll();
    }

    private function loadAppointmentConsultationsForPet(int $appointmentId, int $petId): array
    {
        $stmt = $this->db->prepare(
            "SELECT DISTINCT mr.medical_record_id, mr.record_number, mr.record_status, mr.assessment_stage,
                    mr.has_post_finalization_addendum
             FROM medical_record mr
             LEFT JOIN clinical_encounter ce
               ON ce.medical_record_id = mr.medical_record_id
              AND ce.business_unit_id = mr.business_unit_id
             WHERE mr.pet_id = ? AND mr.business_unit_id = ?
               AND (mr.appointment_id = ? OR ce.appointment_id = ?)
             ORDER BY mr.medical_record_id DESC"
        );
        $stmt->execute([$petId, self::UNIT_ID, $appointmentId, $appointmentId]);
        return $stmt->fetchAll();
    }

    public function startConsultation(): void
    {
        $staff = $this->requireUnit2Staff();
        CSRF::check();

        $fallbackUrl = !empty($_POST['appointment_id'])
            ? '/vetclinic/vet/appointments/' . (int)$_POST['appointment_id']
            : '/vetclinic/vet/appointments';
        $payload = $_POST;
        if (empty($payload['attending_employee_id']) && (!empty($staff['is_vet']) || !empty($staff['is_nurse'])) && !empty($staff['employee_id'])) {
            $payload['attending_employee_id'] = (int)$staff['employee_id'];
        }
        $res = VetClinicalWorkflowService::startConsultation($this->db, $payload, $staff['uid'], $staff['employee_id']);
        if (!$res['ok']) {
            $errCode = (int)($res['code'] ?? 422);
            $errMsg = $this->firstErrorMessage($res, 'Could not start consultation.');
            if ($errCode === 422 && !$this->wantsJson()) {
                http_response_code(422);
                $this->render('errors/error', [
                    'title' => '422 Unprocessable Entity',
                    'code' => 422,
                    'message' => $errMsg,
                ]);
                return;
            }
            $this->respondError(
                $errMsg,
                $fallbackUrl,
                $errCode,
                $res['errors'] ?? []
            );
        }

        $recordId = (int)$res['medical_record_id'];
        $encounterId = !empty($res['encounter_id']) ? (int)$res['encounter_id'] : null;

        $rawParticipants = $_POST['participant_employee_ids'] ?? [];
        $participantIds = is_array($rawParticipants) ? array_map('intval', $rawParticipants) : [];
        if ($participantIds !== []) {
            VeterinarianClinicalService::saveConsultationParticipants(
                $this->db,
                $recordId,
                $participantIds,
                (int)$staff['uid'],
                $encounterId
            );
        }

        // Keep clinical_encounter.presenting_complaint blank by default so the clinician records
        // the actual clinical complaint in Section 01 rather than copying the booking note.
        $apptId = isset($_POST['appointment_id']) ? (int)$_POST['appointment_id'] : 0;
        $petId = isset($_POST['pet_id']) ? (int)$_POST['pet_id'] : 0;
        if ($apptId > 0 && $petId > 0 && $encounterId !== null) {
            $aStmt = $this->db->prepare("SELECT notes FROM appointment WHERE appointment_id = ? AND business_unit_id = ? AND appointment_type = 'medical' LIMIT 1");
            $aStmt->execute([$apptId, self::UNIT_ID]);
            $apptRow = $aStmt->fetch();
            if ($apptRow) {
                $complaint = $this->extractAppointmentChiefComplaint($apptRow, $petId);
                if ($complaint !== '') {
                    $this->db->prepare("UPDATE clinical_encounter SET chief_complaint = ? WHERE encounter_id = ? AND chief_complaint IS NULL")
                        ->execute([$complaint, $encounterId]);
                }
            }
        }

        $visitUrl = "/vet/clinical/consultations/{$recordId}" . ($encounterId ? "?visit_id={$encounterId}" : '');
        $this->respondSuccess(
            'Started consultation ' . ($res['record_number'] ?? "#{$recordId}") . '.',
            $visitUrl,
            [
                'medical_record_id' => $recordId,
                'record_number' => $res['record_number'] ?? null,
                'encounter_id' => $encounterId,
                'visit_id' => $encounterId,
            ],
            201
        );
    }

    /**
     * Extract a pet's recorded chief complaint / reason for visit from an appointment's notes payload.
     */
    private function extractAppointmentChiefComplaint(array $appointmentRow, int $petId): string
    {
        $rawNotes = trim((string)($appointmentRow['notes'] ?? ''));
        if ($rawNotes === '') {
            return '';
        }

        $decoded = json_decode($rawNotes, true);
        if (is_array($decoded)) {
            if (!empty($decoded['pet_complaints']) && is_array($decoded['pet_complaints'])) {
                foreach ($decoded['pet_complaints'] as $pc) {
                    if ((int)($pc['pet_id'] ?? 0) === $petId) {
                        $txt = trim((string)($pc['chief_complaint'] ?? ''));
                        if ($txt !== '') {
                            return mb_substr($txt, 0, 500);
                        }
                    }
                }
            }
            if (!empty($decoded['guest_pets']) && is_array($decoded['guest_pets'])) {
                foreach ($decoded['guest_pets'] as $gp) {
                    if ((int)($gp['pet_id'] ?? 0) === $petId) {
                        $txt = trim((string)($gp['chief_complaint'] ?? ''));
                        if ($txt !== '') {
                            return mb_substr($txt, 0, 500);
                        }
                    }
                }
            }
            $fallback = trim((string)($decoded['chief_complaint'] ?? ($decoded['reason_for_visit'] ?? '')));
            return $fallback !== '' ? mb_substr($fallback, 0, 500) : '';
        }

        if (str_starts_with($rawNotes, '[')) {
            return '';
        }
        return mb_substr($rawNotes, 0, 500);
    }

    public function addEncounter(int $id): void
    {
        $this->requireUnit2Staff();
        CSRF::check();
        $this->respondError(
            'Manual visit creation is disabled. Visits are created only when starting a Veterinary appointment or walk-in.',
            "/vet/clinical/consultations/{$id}",
            410
        );
    }

    public function deleteEncounter(int $id, int $encId): void
    {
        $this->requireUnit2Staff();
        CSRF::check();
        $this->respondError(
            'Manual visit deletion is disabled.',
            "/vet/clinical/consultations/{$id}",
            410
        );
    }

    // =========================================================================
    // D. 6-Section Staff Consultation Workspace
    // =========================================================================

    public function showConsultation(int $id): void
    {
        $staff = $this->requireUnit2Staff();
        $recordId = $id;

        $requestedVisitId = isset($_GET['visit_id']) ? (int)$_GET['visit_id'] : (isset($_GET['encounter_id']) ? (int)$_GET['encounter_id'] : 0);

        $detail = VetClinicalWorkflowService::getConsultationDetail(
            $this->db,
            $recordId,
            false,
            $requestedVisitId > 0 ? $requestedVisitId : null
        );
        if (!$detail) {
            $this->notFound();
        }

        $activeEncounter = $detail['active_visit'] ?? null;
        $activeEncId = $activeEncounter !== null ? (int)$activeEncounter['encounter_id'] : 0;

        // Strict Single-Visit Isolation for Vet Assistants (Section 4C):
        // Assistants may ONLY view an active IN_PROGRESS Visit (either with an attending clinician
        // or an active walk-in intake). Requesting any FINALIZED, CLOSED_INCOMPLETE, or unrelated
        // visit_id — even within the same lifetime MR — MUST return 403 Forbidden.
        $isAssistantOnly = !empty($staff['is_assistant'])
            && empty($staff['is_vet'])
            && empty($staff['is_nurse'])
            && empty($staff['is_recep'])
            && empty($staff['is_bm']);
        if ($isAssistantOnly) {
            if ($requestedVisitId > 0 && $activeEncId !== $requestedVisitId) {
                $this->forbidden('Vet Assistants cannot access historical, finalized, or unrelated visits.');
            }
            $rec = $detail['record'];
            $visitStatus = (string)($rec['visit_status'] ?? $rec['record_status'] ?? '');
            $isActiveVisit = in_array($visitStatus, VetClinicalWorkflowService::OPEN_RECORD_STATUSES, true);
            $hasAttending = !empty($rec['attending_employee_id']);
            $isUnassignedActive = ($visitStatus === 'IN_PROGRESS' && !$hasAttending);

            if (!$isActiveVisit || (!$hasAttending && !$isUnassignedActive)) {
                $this->forbidden('Vet Assistants cannot view finalized, closed, or historical visits.');
            }
            // Strict involvement check: Vet Assistant must have joined this visit via Appointment ID or started intake
            if ($activeEncId <= 0 || !VeterinarianClinicalService::isAssistantInvolvedInEncounter($this->db, $activeEncId, $staff['employee_id'])) {
                $this->forbidden('You must join this appointment via Appointment ID in Open Active Chart before viewing its chart.');
            }
            // Strip all historical visits so Assistants only ever see this single active Visit
            $detail['encounters'] = $activeEncounter !== null ? [$activeEncounter] : [];
        }

        // Auto-assign first joining Vet Nurse or Veterinarian as attending clinician if currently unassigned (NULL)
        $isClinician = !empty($staff['is_vet']) || !empty($staff['is_nurse']);
        if (
            $isClinician
            && !$isAssistantOnly
            && !empty($staff['employee_id'])
            && $activeEncounter !== null
            && $activeEncId > 0
            && empty($activeEncounter['attending_employee_id'])
            && in_array((string)($activeEncounter['visit_status'] ?? ''), VetClinicalWorkflowService::OPEN_RECORD_STATUSES, true)
        ) {
            if (VetClinicalWorkflowService::autoAssignAttendingIfUnassigned($this->db, $recordId, $activeEncId, $staff['uid'], (int)$staff['employee_id'])) {
                $reloaded = VetClinicalWorkflowService::getConsultationDetail($this->db, $recordId, false, $activeEncId);
                if ($reloaded !== null) {
                    $detail = $reloaded;
                    $activeEncounter = $detail['active_visit'] ?? $activeEncounter;
                }
            }
        }
        $finalizationReadiness = VetClinicalWorkflowService::getFinalizationReadiness(
            $this->db,
            $recordId,
            $isClinician ? $staff['uid'] : null,
            $isClinician ? $staff['employee_id'] : null,
            empty($staff['is_super']),
            $activeEncId > 0 ? $activeEncId : null
        );
        $awaitingLabTestsCount = VetClinicalWorkflowService::countAwaitingDiagnosticTests(
            $this->db,
            $recordId,
            $activeEncId > 0 ? $activeEncId : null
        );
        $careTrackBlockingSections = ($activeEncounter !== null)
            ? VetClinicalWorkflowService::getCareTrackSwitchBlockingSections($this->db, $activeEncounter)
            : [];

        $this->render('vetclinic_clinical/consultation', [
            'title' => 'Consultation ' . $detail['record']['record_number'] . ($activeEncounter ? (' · Visit ' . (int)$activeEncounter['visit_number']) : '') . ' - Veterinary Clinic',
            'staff' => $staff,
            'detail' => $detail,
            'activeEncounter' => $activeEncounter,
            'finalizationReadiness' => $finalizationReadiness,
            'awaitingLabTestsCount' => $awaitingLabTestsCount,
            'careTrackBlockingSections' => $careTrackBlockingSections,
            'hydrationOptions' => VeterinarianClinicalService::HYDRATION_OPTIONS,
            'crtOptions' => VeterinarianClinicalService::CRT_OPTIONS,
            'mmOptions' => VeterinarianClinicalService::MUCOUS_MEMBRANE_OPTIONS,
            'treatmentTypes' => VeterinarianClinicalService::TREATMENT_TYPES,
            'diagnosticCategories' => VeterinarianClinicalService::DIAGNOSTIC_CATEGORIES,
            'rxRoutes' => VeterinarianClinicalService::RX_ROUTES,
        ]);
    }

    public function saveIntake(int $id): void
    {
        $staff = $this->requireUnit2Staff();
        CSRF::check();

        $encounterId = $id;
        $recordId = $this->resolveRecordIdForEncounter($encounterId);
        $redirectUrl = $recordId > 0 ? "/vet/clinical/consultations/{$recordId}?visit_id={$encounterId}#section-01" : '/vet/clinical/pending-followup';

        $res = VetClinicalWorkflowService::saveEncounterIntake($this->db, $encounterId, $_POST, $staff['uid'], $staff['employee_id']);
        if (!$res['ok']) {
            $this->respondError(
                $this->firstErrorMessage($res, 'Could not save Section 01 intake.'),
                $redirectUrl,
                (int)($res['code'] ?? 422),
                $res['errors'] ?? []
            );
        }

        $statusLabel = strtoupper(trim((string)($_POST['intake_status'] ?? 'DRAFT')));
        $this->respondSuccess("Section 01 intake saved ({$statusLabel}).", $redirectUrl);
    }

    public function saveVetExam(int $id): void
    {
        $staff = $this->requireUnit2Staff();
        CSRF::check();

        $encounterId = $id;
        $recordId = $this->resolveRecordIdForEncounter($encounterId);
        $redirectUrl = $recordId > 0 ? "/vet/clinical/consultations/{$recordId}?visit_id={$encounterId}#section-02" : '/vet/clinical/pending-followup';

        if (empty($staff['is_vet'])) {
            $this->respondError('Only Veterinarians can record Section 02 examination findings.', $redirectUrl, 403);
        }

        if ($recordId > 0) {
            $gate = $this->getRecordGateState($recordId, $encounterId);
            if ($gate !== null && !$gate['is_legacy'] && !$gate['sec01_done']) {
                $this->respondError(
                    'Complete Section 01 (Initial Assessment) before recording Section 02 examination findings.',
                    $redirectUrl,
                    422,
                    ['section_gate' => 'Section 02 is locked until Section 01 is completed.']
                );
            }
        }

        $res = VetClinicalWorkflowService::saveEncounterVetExam($this->db, $encounterId, $_POST, $staff['uid'], $staff['employee_id']);
        if (!$res['ok']) {
            $this->respondError(
                $this->firstErrorMessage($res, 'Could not save Section 02 examination findings.'),
                $redirectUrl,
                (int)($res['code'] ?? 422),
                $res['errors'] ?? []
            );
        }

        $this->respondSuccess('Section 02 examination findings saved.', $redirectUrl);
    }

    public function recordAssessment(int $id): void
    {
        $staff = $this->requireUnit2Staff();
        CSRF::check();

        $recordId = $id;
        $visitId = $this->postedVisitId();
        $redirectUrl = "/vet/clinical/consultations/{$recordId}" . ($visitId ? "?visit_id={$visitId}" : '') . "#section-03";
        if (empty($staff['is_vet'])) {
            $this->respondError('Only Veterinarians can record Section 03 clinical assessments.', $redirectUrl, 403);
        }
        $gate = $this->getRecordGateState($recordId, $visitId);
        if ($gate !== null && !$gate['is_legacy'] && !$gate['sec02_done']) {
            $this->respondError(
                'Complete Section 02 (Veterinary Examination) before recording Section 03 clinical assessment.',
                $redirectUrl,
                422,
                ['section_gate' => 'Section 03 is locked until Section 02 is completed.']
            );
        }
        $res = VetClinicalWorkflowService::recordAssessmentTab($this->db, $recordId, $_POST, $staff['uid'], $staff['employee_id']);
        if (!$res['ok']) {
            $this->respondError(
                $this->firstErrorMessage($res, 'Could not save Section 03 assessment.'),
                $redirectUrl,
                (int)($res['code'] ?? 422),
                $res['errors'] ?? []
            );
        }

        $this->respondSuccess('Section 03 clinical assessment recorded.', $redirectUrl, [
            'revision_number' => $res['revision_number'] ?? null,
        ], 201);
    }

    public function addTreatment(int $id): void
    {
        $staff = $this->requireUnit2Staff();
        CSRF::check();

        $recordId = $id;
        $visitId = $this->postedVisitId();
        $redirectUrl = "/vet/clinical/consultations/{$recordId}" . ($visitId ? "?visit_id={$visitId}" : '') . "#section-04";
        if (empty($staff['is_vet']) && empty($staff['is_nurse']) && empty($staff['is_assistant'])) {
            $this->respondError('You do not have permission to log Section 04 in-clinic treatments.', $redirectUrl, 403);
        }
        $gate = $this->getRecordGateState($recordId, $visitId);
        if ($gate !== null && !$gate['is_legacy'] && !$gate['sec01_done']) {
            $this->respondError(
                'Complete Section 01 (Initial Assessment) before logging Section 04 in-clinic treatments.',
                $redirectUrl,
                422,
                ['section_gate' => 'Section 04 is locked until Section 01 is completed.']
            );
        }

        if (isset($_POST['treatments']) && is_array($_POST['treatments'])) {
            $defaultEncId = isset($_POST['encounter_id']) && (int)$_POST['encounter_id'] > 0 ? (int)$_POST['encounter_id'] : null;
            $res = VetClinicalWorkflowService::addTreatmentsBatch(
                $this->db,
                $recordId,
                $_POST['treatments'],
                $staff['uid'],
                $staff['employee_id'],
                $defaultEncId
            );
            if (!$res['ok']) {
                $this->respondError(
                    $this->firstErrorMessage($res, 'Could not log treatments.'),
                    $redirectUrl,
                    (int)($res['code'] ?? 422),
                    $res['errors'] ?? []
                );
            }
            $ids = $res['treatment_ids'] ?? [];
            $count = count($ids);
            $this->respondSuccess(
                $count === 1 ? 'Treatment logged to Section 04.' : "{$count} treatments logged to Section 04.",
                $redirectUrl,
                [
                    'treatment_id' => $res['treatment_id'] ?? null,
                    'treatment_ids' => $ids,
                ],
                201
            );
        }

        $res = VetClinicalWorkflowService::addTreatment($this->db, $recordId, $_POST, $staff['uid'], $staff['employee_id']);
        if (!$res['ok']) {
            $this->respondError(
                $this->firstErrorMessage($res, 'Could not log treatment.'),
                $redirectUrl,
                (int)($res['code'] ?? 422),
                $res['errors'] ?? []
            );
        }

        $this->respondSuccess('Treatment logged to Section 04.', $redirectUrl, [
            'treatment_id' => $res['treatment_id'] ?? null,
        ], 201);
    }

    public function orderDiagnostic(int $id): void
    {
        $staff = $this->requireUnit2Staff();
        CSRF::check();

        $recordId = $id;
        $visitId = $this->postedVisitId();
        $redirectUrl = "/vet/clinical/consultations/{$recordId}" . ($visitId ? "?visit_id={$visitId}" : '') . "#section-05";
        if (empty($staff['is_vet'])) {
            $this->respondError('Only Veterinarians can order diagnostic or laboratory tests.', $redirectUrl, 403);
        }
        if (isset($_POST['tests']) && is_array($_POST['tests'])) {
            $defaultEncId = isset($_POST['encounter_id']) && (int)$_POST['encounter_id'] > 0 ? (int)$_POST['encounter_id'] : null;
            $defaultOrderedAt = isset($_POST['ordered_at']) ? (string)$_POST['ordered_at'] : null;
            $orderLocation = strtoupper(trim((string)($_POST['testing_location'] ?? '')));
            $orderFacility = trim((string)($_POST['facility_and_address'] ?? ''));
            $testsPayload = $_POST['tests'];
            foreach ($testsPayload as &$tRow) {
                if (!is_array($tRow)) {
                    continue;
                }
                if (empty($tRow['testing_location']) && $orderLocation !== '') {
                    $tRow['testing_location'] = $orderLocation;
                }
                if (empty($tRow['facility_and_address']) && empty($tRow['suggested_facility_name']) && $orderFacility !== '') {
                    $tRow['facility_and_address'] = $orderFacility;
                }
            }
            unset($tRow);
            $res = VetClinicalWorkflowService::orderDiagnosticTestsBatch(
                $this->db,
                $recordId,
                $testsPayload,
                $staff['uid'],
                $staff['employee_id'],
                $defaultEncId,
                $defaultOrderedAt
            );
            if (!$res['ok']) {
                $this->respondError(
                    $this->firstErrorMessage($res, 'Could not order diagnostic tests.'),
                    $redirectUrl,
                    (int)($res['code'] ?? 422),
                    $res['errors'] ?? []
                );
            }
            $ids = $res['diagnostic_test_ids'] ?? [];
            $count = count($ids);
            $this->respondSuccess(
                $count === 1 ? 'Diagnostic test ordered.' : "{$count} diagnostic tests ordered.",
                $redirectUrl,
                [
                    'diagnostic_test_id' => $res['diagnostic_test_id'] ?? null,
                    'diagnostic_test_ids' => $ids,
                ],
                201
            );
        }

        $res = VetClinicalWorkflowService::orderDiagnosticTest($this->db, $recordId, $_POST, $staff['uid'], $staff['employee_id']);
        if (!$res['ok']) {
            $this->respondError(
                $this->firstErrorMessage($res, 'Could not order diagnostic test.'),
                $redirectUrl,
                (int)($res['code'] ?? 422),
                $res['errors'] ?? []
            );
        }

        $this->respondSuccess('Diagnostic test ordered.', $redirectUrl, [
            'diagnostic_test_id' => $res['diagnostic_test_id'] ?? null,
        ], 201);
    }

    public function uploadReport(int $id): void
    {
        $staff = $this->requireUnit2Staff();
        CSRF::check();

        $recordId = $id;
        $visitId = $this->postedVisitId();
        $redirectUrl = "/vet/clinical/consultations/{$recordId}" . ($visitId ? "?visit_id={$visitId}" : '') . "#section-05";
        if (empty($staff['is_vet']) && empty($staff['is_nurse'])) {
            $this->respondError('Only Veterinarians and Vet Nurses can upload diagnostic report files.', $redirectUrl, 403);
        }
        $testIds = isset($_POST['test_ids']) && is_array($_POST['test_ids']) ? $_POST['test_ids'] : [];
        $filePayload = $_FILES['report_file'] ?? [];

        $res = VetClinicalWorkflowService::uploadDiagnosticReport(
            $this->db,
            $recordId,
            $testIds,
            is_array($filePayload) ? $filePayload : [],
            $_POST,
            $staff['uid'],
            $staff['employee_id']
        );
        if (!$res['ok']) {
            $this->respondError(
                $this->firstErrorMessage($res, 'Could not upload diagnostic report.'),
                $redirectUrl,
                (int)($res['code'] ?? 422),
                $res['errors'] ?? []
            );
        }

        $this->respondSuccess('Diagnostic report uploaded and linked.', $redirectUrl, [
            'report_file_id' => $res['report_file_id'] ?? null,
            'report_series_key' => $res['report_series_key'] ?? null,
            'version_number' => $res['version_number'] ?? 1,
        ], 201);
    }

    public function supersedeReport(int $id): void
    {
        $staff = $this->requireUnit2Staff();
        CSRF::check();

        $reportFileId = $id;
        $recordId = $this->resolveRecordIdForReport($reportFileId);
        $redirectUrl = $recordId > 0 ? "/vet/clinical/consultations/{$recordId}#section-05" : '/vet/clinical/pending-followup';
        if (empty($staff['is_vet']) && empty($staff['is_nurse'])) {
            $this->respondError('Only Veterinarians and Vet Nurses can supersede diagnostic report files.', $redirectUrl, 403);
        }

        $testIds = isset($_POST['test_ids']) && is_array($_POST['test_ids']) ? $_POST['test_ids'] : [];
        $reason = (string)($_POST['superseded_reason'] ?? '');
        $filePayload = $_FILES['report_file'] ?? [];

        $res = VetClinicalWorkflowService::supersedeDiagnosticReport(
            $this->db,
            $reportFileId,
            $testIds,
            is_array($filePayload) ? $filePayload : [],
            $reason,
            $_POST,
            $staff['uid'],
            $staff['employee_id']
        );
        if (!$res['ok']) {
            $this->respondError(
                $this->firstErrorMessage($res, 'Could not supersede diagnostic report.'),
                $redirectUrl,
                (int)($res['code'] ?? 422),
                $res['errors'] ?? []
            );
        }

        $this->respondSuccess('Replacement report version uploaded (v' . ($res['version_number'] ?? '') . ').', $redirectUrl, [
            'report_file_id' => $res['report_file_id'] ?? null,
            'version_number' => $res['version_number'] ?? null,
        ], 201);
    }

    public function interpretDiagnostic(int $id): void
    {
        $staff = $this->requireUnit2Staff();
        CSRF::check();

        $testId = $id;
        $recordId = $this->resolveRecordIdForDiagnostic($testId);
        $redirectUrl = $recordId > 0 ? "/vet/clinical/consultations/{$recordId}#section-05" : '/vet/clinical/pending-followup';
        if (empty($staff['is_vet'])) {
            $this->respondError('Only Veterinarians can interpret diagnostic test results.', $redirectUrl, 403);
        }

        $res = VetClinicalWorkflowService::interpretDiagnosticTest($this->db, $testId, $_POST, $staff['uid'], $staff['employee_id']);
        if (!$res['ok']) {
            $this->respondError(
                $this->firstErrorMessage($res, 'Could not save clinical interpretation.'),
                $redirectUrl,
                (int)($res['code'] ?? 422),
                $res['errors'] ?? []
            );
        }

        $this->respondSuccess('Diagnostic test marked COMPLETED with clinical interpretation.', $redirectUrl);
    }

    public function cancelDiagnostic(int $id): void
    {
        $staff = $this->requireUnit2Staff();
        CSRF::check();

        $testId = $id;
        $recordId = $this->resolveRecordIdForDiagnostic($testId);
        $redirectUrl = $recordId > 0 ? "/vet/clinical/consultations/{$recordId}#section-05" : '/vet/clinical/pending-followup';
        if (empty($staff['is_vet'])) {
            $this->respondError('Only Veterinarians can cancel ordered diagnostic tests.', $redirectUrl, 403);
        }

        $res = VetClinicalWorkflowService::cancelDiagnosticTest($this->db, $testId, $staff['uid'], $staff['employee_id']);
        if (!$res['ok']) {
            $this->respondError(
                $this->firstErrorMessage($res, 'Could not cancel diagnostic test order.'),
                $redirectUrl,
                (int)($res['code'] ?? 422),
                $res['errors'] ?? []
            );
        }

        $this->respondSuccess('Diagnostic test order cancelled.', $redirectUrl);
    }

    public function toggleDiagnosticAbnormal(int $id): void
    {
        $staff = $this->requireUnit2Staff();
        CSRF::check();

        $testId = $id;
        $recordId = $this->resolveRecordIdForDiagnostic($testId);
        $redirectUrl = $recordId > 0 ? "/vet/clinical/consultations/{$recordId}#section-05" : '/vet/clinical/pending-followup';
        if (empty($staff['is_vet'])) {
            $this->respondError('Only Veterinarians can flag abnormal diagnostic results.', $redirectUrl, 403);
        }

        $explicit = array_key_exists('is_abnormal', $_POST) ? (int)$_POST['is_abnormal'] : null;
        $res = VetClinicalWorkflowService::toggleDiagnosticAbnormal($this->db, $testId, $explicit, $staff['uid'], $staff['employee_id']);
        if (!$res['ok']) {
            $this->respondError(
                $this->firstErrorMessage($res, 'Could not update abnormal flag.'),
                $redirectUrl,
                (int)($res['code'] ?? 422),
                $res['errors'] ?? []
            );
        }

        $msg = !empty($res['is_abnormal']) ? 'Diagnostic result flagged as Abnormal.' : 'Abnormal flag cleared.';
        $this->respondSuccess($msg, $redirectUrl, ['is_abnormal' => (int)($res['is_abnormal'] ?? 0)]);
    }

    public function saveDischarge(int $id): void
    {
        $staff = $this->requireUnit2Staff();
        CSRF::check();

        $recordId = $id;
        $visitId = $this->postedVisitId();
        $redirectUrl = "/vet/clinical/consultations/{$recordId}" . ($visitId ? "?visit_id={$visitId}" : '') . "#section-06";
        if (empty($staff['is_vet'])) {
            $this->respondError('Only Veterinarians can save Section 06 discharge instructions.', $redirectUrl, 403);
        }
        $gate = $this->getRecordGateState($recordId, $visitId);
        $sec06UnlockedByTrack = $gate !== null
            && ($gate['sec03_done'] || ($gate['care_track'] === VetClinicalWorkflowService::CARE_TRACK_NURSE_LED && $gate['sec01_done']));
        if ($gate !== null && !$gate['is_legacy'] && !$sec06UnlockedByTrack) {
            $this->respondError(
                'Complete Section 03 (Clinical Assessment & Care Plan) before saving Section 06 discharge instructions.',
                $redirectUrl,
                422,
                ['section_gate' => 'Section 06 is locked until Section 03 is completed.']
            );
        }
        $res = VetClinicalWorkflowService::saveDischargeInstructions($this->db, $recordId, $_POST, $staff['uid'], $staff['employee_id']);
        if (!$res['ok']) {
            $this->respondError(
                $this->firstErrorMessage($res, 'Could not save discharge instructions.'),
                $redirectUrl,
                (int)($res['code'] ?? 422),
                $res['errors'] ?? []
            );
        }

        $this->respondSuccess('Discharge instructions saved.', $redirectUrl);
    }

    public function issuePrescription(int $id): void
    {
        $staff = $this->requireUnit2Staff();
        CSRF::check();

        $recordId = $id;
        $visitId = $this->postedVisitId();
        $redirectUrl = "/vet/clinical/consultations/{$recordId}" . ($visitId ? "?visit_id={$visitId}" : '') . "#section-06";
        if (empty($staff['is_vet'])) {
            $this->respondError('Only Veterinarians can issue Section 06 prescriptions.', $redirectUrl, 403);
        }
        $gate = $this->getRecordGateState($recordId, $visitId);
        $sec06UnlockedByTrack = $gate !== null
            && ($gate['sec03_done'] || ($gate['care_track'] === VetClinicalWorkflowService::CARE_TRACK_NURSE_LED && $gate['sec01_done']));
        if ($gate !== null && !$gate['is_legacy'] && !$sec06UnlockedByTrack) {
            $this->respondError(
                'Complete Section 03 (Clinical Assessment & Care Plan) before issuing Section 06 prescriptions.',
                $redirectUrl,
                422,
                ['section_gate' => 'Section 06 is locked until Section 03 is completed.']
            );
        }
        $res = VetClinicalWorkflowService::issuePrescription($this->db, $recordId, $_POST, $staff['uid'], $staff['employee_id']);
        if (!$res['ok']) {
            $this->respondError(
                $this->firstErrorMessage($res, 'Could not issue prescription.'),
                $redirectUrl,
                (int)($res['code'] ?? 422),
                $res['errors'] ?? []
            );
        }

        $this->respondSuccess('Issued prescription ' . ($res['prescription_number'] ?? '') . '.', $redirectUrl, [
            'prescription_id' => $res['prescription_id'] ?? null,
            'prescription_number' => $res['prescription_number'] ?? null,
        ], 201);
    }

    public function updatePrescription(int $id, int $rxId): void
    {
        $staff = $this->requireUnit2Staff();
        CSRF::check();

        $recordId = $id;
        $redirectUrl = "/vet/clinical/consultations/{$recordId}#section-06";
        if (empty($staff['is_vet'])) {
            $this->respondError('Only Veterinarians can edit Section 06 prescriptions.', $redirectUrl, 403);
        }
        $gate = $this->getRecordGateState($recordId);
        $sec06UnlockedByTrack = $gate !== null
            && ($gate['sec03_done'] || ($gate['care_track'] === VetClinicalWorkflowService::CARE_TRACK_NURSE_LED && $gate['sec01_done']));
        if ($gate !== null && !$gate['is_legacy'] && !$sec06UnlockedByTrack) {
            $this->respondError(
                'Complete Section 03 (Clinical Assessment & Care Plan) before editing Section 06 prescriptions.',
                $redirectUrl,
                422,
                ['section_gate' => 'Section 06 is locked until Section 03 is completed.']
            );
        }
        $res = VetClinicalWorkflowService::updatePrescription($this->db, $recordId, $rxId, $_POST, $staff['uid'], $staff['employee_id']);
        if (!$res['ok']) {
            $this->respondError(
                $this->firstErrorMessage($res, 'Could not update prescription.'),
                $redirectUrl,
                (int)($res['code'] ?? 422),
                $res['errors'] ?? []
            );
        }

        $this->respondSuccess('Medication updated.', $redirectUrl);
    }

    public function deletePrescription(int $id, int $rxId): void
    {
        $staff = $this->requireUnit2Staff();
        CSRF::check();

        $recordId = $id;
        $redirectUrl = "/vet/clinical/consultations/{$recordId}#section-06";
        if (empty($staff['is_vet'])) {
            $this->respondError('Only Veterinarians can delete Section 06 prescriptions.', $redirectUrl, 403);
        }
        $gate = $this->getRecordGateState($recordId);
        $sec06UnlockedByTrack = $gate !== null
            && ($gate['sec03_done'] || ($gate['care_track'] === VetClinicalWorkflowService::CARE_TRACK_NURSE_LED && $gate['sec01_done']));
        if ($gate !== null && !$gate['is_legacy'] && !$sec06UnlockedByTrack) {
            $this->respondError(
                'Complete Section 03 (Clinical Assessment & Care Plan) before deleting Section 06 prescriptions.',
                $redirectUrl,
                422,
                ['section_gate' => 'Section 06 is locked until Section 03 is completed.']
            );
        }
        $res = VetClinicalWorkflowService::deletePrescription($this->db, $recordId, $rxId, $staff['uid'], $staff['employee_id']);
        if (!$res['ok']) {
            $this->respondError(
                $this->firstErrorMessage($res, 'Could not delete prescription.'),
                $redirectUrl,
                (int)($res['code'] ?? 422),
                $res['errors'] ?? []
            );
        }

        $this->respondSuccess('Medication deleted.', $redirectUrl);
    }

    public function updatePrescriptionCollection(int $id): void
    {
        $staff = $this->requireUnit2Staff();
        CSRF::check();

        $rxId = $id;
        $recordId = $this->resolveRecordIdForPrescription($rxId);
        $redirectUrl = $recordId > 0 ? "/vet/clinical/consultations/{$recordId}#section-06" : '/vet/clinical/pending-followup';

        $newStatus = (string)($_POST['collection_status'] ?? '');
        $res = VetClinicalWorkflowService::updatePrescriptionCollectionStatus(
            $this->db,
            $rxId,
            $newStatus,
            $staff['uid'],
            $staff['employee_id']
        );
        if (!$res['ok']) {
            $this->respondError(
                $this->firstErrorMessage($res, 'Could not update medication collection status.'),
                $redirectUrl,
                (int)($res['code'] ?? 422),
                $res['errors'] ?? []
            );
        }

        $this->respondSuccess('Medication collection status updated.', $redirectUrl);
    }

    public function holdForLabResults(int $id): void
    {
        $staff = $this->requireUnit2Staff();
        CSRF::check();

        $recordId = $id;
        $visitId = $this->postedVisitId();
        $redirectUrl = "/vet/clinical/consultations/{$recordId}" . ($visitId ? "?visit_id={$visitId}" : '');
        if (empty($staff['is_vet'])) {
            $this->respondError('Only Veterinarians can place a visit on Hold for Lab Results.', $redirectUrl, 403);
        }
        $res = VetClinicalWorkflowService::holdForLabResults($this->db, $recordId, $staff['uid'], $staff['employee_id'], null, $visitId);
        if (!$res['ok']) {
            $this->respondError(
                $this->firstErrorMessage($res, 'Could not place consultation on hold.'),
                $redirectUrl,
                (int)($res['code'] ?? 422),
                $res['errors'] ?? []
            );
        }

        $this->respondSuccess('Consultation placed on Hold for Lab Results; open encounters and treatments are now locked.', $redirectUrl, [
            'locked_encounters' => $res['locked_encounters'] ?? 0,
            'locked_treatments' => $res['locked_treatments'] ?? 0,
        ]);
    }

    public function switchCareTrack(int $id): void
    {
        $staff = $this->requireUnit2Staff();
        CSRF::check();

        $recordId = $id;
        $visitId = $this->postedVisitId();
        $redirectUrl = "/vet/clinical/consultations/{$recordId}" . ($visitId ? "?visit_id={$visitId}" : '');

        if (empty($staff['is_vet']) && empty($staff['is_nurse'])) {
            $this->respondError('Only Veterinarians and Vet Nurses can switch the visit care track.', $redirectUrl, 403);
        }

        $targetTrack = (string)($_POST['care_track'] ?? '');
        $res = VetClinicalWorkflowService::switchCareTrack(
            $this->db,
            $recordId,
            $targetTrack,
            $staff['uid'],
            $staff['employee_id'],
            $visitId
        );
        if (!$res['ok']) {
            $this->respondError(
                $this->firstErrorMessage($res, 'Could not switch visit care track.'),
                $redirectUrl,
                (int)($res['code'] ?? 422),
                $res['errors'] ?? []
            );
        }

        $newTrack = (string)($res['care_track'] ?? VetClinicalWorkflowService::CARE_TRACK_STANDARD);
        $msg = $newTrack === VetClinicalWorkflowService::CARE_TRACK_NURSE_LED
            ? 'Switched to Nurse-Led Procedure Mode. Sections 02 & 03 are skipped; log the procedure in Section 04 to finalize.'
            : 'Escalated visit back to Standard Consultation. Sections 02 & 03 are re-enabled and Veterinarian finalization is required.';

        $this->respondSuccess($msg, $redirectUrl, [
            'care_track' => $newTrack,
            'visit_id' => $res['visit_id'] ?? $visitId,
        ]);
    }

    public function finalizeConsultation(int $id): void
    {
        $staff = $this->requireUnit2Staff();
        CSRF::check();

        $recordId = $id;
        $visitId = $this->postedVisitId();
        $redirectUrl = "/vet/clinical/consultations/{$recordId}" . ($visitId ? "?visit_id={$visitId}" : '');
        if (empty($staff['is_vet']) && empty($staff['is_nurse'])) {
            $this->respondError('Only Veterinarians and Vet Nurses can finalize a visit.', $redirectUrl, 403);
        }
        $res = VetClinicalWorkflowService::finalizeConsultation(
            $this->db,
            $recordId,
            $_POST,
            $staff['uid'],
            $staff['employee_id']
        );
        if (!$res['ok']) {
            $blockers = is_array($res['blockers'] ?? null) ? array_values(array_filter($res['blockers'], 'is_string')) : [];
            $errMsg = $blockers !== []
                ? 'Cannot finalize record: ' . implode(' ', $blockers)
                : $this->firstErrorMessage($res, 'Could not finalize consultation.');
            $this->respondError(
                $errMsg,
                $redirectUrl,
                (int)($res['code'] ?? 422),
                $res['errors'] ?? []
            );
        }

        $isNurseFinalized = (($res['care_track'] ?? '') === VetClinicalWorkflowService::CARE_TRACK_NURSE_LED);
        $successMsg = $isNurseFinalized
            ? 'Nurse-Led Procedure visit finalized and permanently signed.'
            : 'Consultation finalized and permanently signed.';

        $this->respondSuccess($successMsg, $redirectUrl, [
            'revision_number' => $res['revision_number'] ?? null,
            'finalization_type' => $res['finalization_type'] ?? VetClinicalWorkflowService::FINALIZATION_TYPE_VETERINARIAN,
            'finalized_by_role' => $res['finalized_by_role'] ?? null,
            'care_track' => $res['care_track'] ?? VetClinicalWorkflowService::CARE_TRACK_STANDARD,
        ]);
    }

    public function addPostFinalizationAddendum(int $id): void
    {
        $staff = $this->requireUnit2Staff();
        CSRF::check();

        $recordId = $id;
        $visitId = $this->postedVisitId();
        $redirectUrl = "/vet/clinical/consultations/{$recordId}" . ($visitId ? "?visit_id={$visitId}" : '') . "#addenda";
        if (empty($staff['is_vet']) && empty($staff['is_nurse'])) {
            $this->respondError('Only Veterinarians and Vet Nurses can append post-finalization addenda.', $redirectUrl, 403);
        }
        $forceNurseRole = empty($staff['is_vet']) && !empty($staff['is_nurse']);

        $res = VetClinicalWorkflowService::addPostFinalizationAddendum(
            $this->db,
            $recordId,
            $_POST,
            $staff['uid'],
            $staff['employee_id'],
            null,
            null,
            $forceNurseRole
        );
        if (!$res['ok']) {
            $this->respondError(
                $this->firstErrorMessage($res, 'Could not append post-finalization addendum.'),
                $redirectUrl,
                (int)($res['code'] ?? 422),
                $res['errors'] ?? []
            );
        }

        $this->respondSuccess('Post-finalization addendum appended.', $redirectUrl, [
            'addendum_id' => $res['addendum_id'] ?? null,
            'author_role' => $res['author_role'] ?? null,
        ], 201);
    }

    public function closeIncomplete(int $id): void
    {
        $staff = $this->requireUnit2Staff();
        CSRF::check();

        $recordId = $id;
        $visitId = $this->postedVisitId();
        $redirectUrl = trim((string)($_POST['redirect_to'] ?? ''));
        if ($redirectUrl === '' || !str_starts_with($redirectUrl, '/') || str_starts_with($redirectUrl, '//')) {
            $redirectUrl = "/vet/clinical/consultations/{$recordId}" . ($visitId ? "?visit_id={$visitId}" : '');
        }
        if (empty($staff['is_vet'])) {
            $this->respondError('Only Veterinarians can close a visit as incomplete.', $redirectUrl, 403);
        }

        $reason = (string)($_POST['closed_incomplete_reason'] ?? '');
        $res = VetClinicalWorkflowService::closeIncomplete($this->db, $recordId, $reason, $staff['uid'], $staff['employee_id'], null, $visitId);
        if (!$res['ok']) {
            $this->respondError(
                $this->firstErrorMessage($res, 'Could not close consultation as incomplete.'),
                $redirectUrl,
                (int)($res['code'] ?? 422),
                $res['errors'] ?? []
            );
        }

        $this->respondSuccess('Consultation closed as Incomplete.', $redirectUrl, [
            'revision_number' => $res['revision_number'] ?? null,
        ]);
    }

    public function reopenClosedIncomplete(int $id): void
    {
        $staff = $this->requireUnit2Staff();
        CSRF::check();

        $recordId = $id;
        $visitId = $this->postedVisitId();
        $redirectUrl = "/vet/clinical/consultations/{$recordId}" . ($visitId ? "?visit_id={$visitId}" : '');
        if (empty($staff['is_vet'])) {
            $this->respondError('Only Veterinarians can reopen a closed-incomplete visit.', $redirectUrl, 403);
        }
        $reason = (string)($_POST['reason'] ?? '');
        $targetStatus = (string)($_POST['target_status'] ?? 'AWAITING_TEST_RESULTS');

        $res = VetClinicalWorkflowService::reopenClosedIncomplete($this->db, $recordId, $reason, $staff['uid'], $staff['employee_id'], $targetStatus, $visitId);
        if (!$res['ok']) {
            $this->respondError(
                $this->firstErrorMessage($res, 'Could not reopen consultation.'),
                $redirectUrl,
                (int)($res['code'] ?? 422),
                $res['errors'] ?? []
            );
        }

        $this->respondSuccess('Consultation reopened.', $redirectUrl, [
            'revision_number' => $res['revision_number'] ?? null,
        ]);
    }

    // =========================================================================
    // E. Authorized Report File Download (Staff + Stage 3 Customer Ready)
    // =========================================================================

    public function downloadReport(int $id): void
    {
        $reportFileId = $id;
        $userId = Session::get('user_id');
        if (!$userId) {
            $this->forbidden('Authentication is required to download diagnostic reports.');
        }

        $uid = (int)$userId;
        $acctStmt = $this->db->prepare("SELECT account_status FROM user_account WHERE user_account_id = ? LIMIT 1");
        $acctStmt->execute([$uid]);
        if ((string)$acctStmt->fetchColumn() !== 'active') {
            $this->forbidden('Your account is not active.');
        }

        $baseContext = Session::get('base_context', Session::get('employee_id') ? 'employee' : 'customer');
        $activeContext = Session::get('active_context', $baseContext);
        $authMethod = Session::get('auth_method', 'email');

        if ($baseContext === 'employee' && $activeContext !== 'customer' && $authMethod !== 'username') {
            $this->requireInvitationAcceptedForSession(
                $uid,
                'Your employee account must complete invitation activation before downloading clinical reports.'
            );
            $empStmt = $this->db->prepare(
                "SELECT employee_id FROM employee WHERE user_account_id = ? AND business_unit_id = ? AND employee_status = 'active' LIMIT 1"
            );
            $empStmt->execute([$uid, self::UNIT_ID]);
            $empId = $empStmt->fetchColumn();
            $viewer = [
                'type' => 'staff',
                'user_id' => $uid,
                'employee_id' => $empId !== false ? (int)$empId : null,
            ];
        } else {
            $cStmt = $this->db->prepare("SELECT customer_id FROM customer WHERE user_account_id = ? AND customer_status = 'active' LIMIT 1");
            $cStmt->execute([$uid]);
            $custId = $cStmt->fetchColumn();
            $viewer = [
                'type' => 'customer',
                'user_id' => $uid,
                'customer_id' => $custId !== false ? (int)$custId : null,
            ];
        }

        $auth = VetClinicalAuthService::authorizeDiagnosticReportAccess($this->db, $reportFileId, $viewer);
        if (!$auth['ok']) {
            if ((int)$auth['code'] === 404) {
                $this->notFound();
            }
            $this->forbidden((string)$auth['error']);
        }

        $file = $auth['file'];
        $storage = new DiagnosticReportStorageService();
        $absPath = $storage->resolveSafePath((string)$file['file_path']);
        if ($absPath === null) {
            $this->notFound();
        }

        $disposition = (($_GET['download'] ?? '') === '1') ? 'attachment' : 'inline';
        $safeFilename = preg_replace('/[^A-Za-z0-9._-]/', '_', (string)$file['original_filename']);
        if (!is_string($safeFilename) || $safeFilename === '') {
            $safeFilename = 'diagnostic_report_' . $reportFileId;
        }

        if (!headers_sent()) {
            http_response_code(200);
            header('Content-Type: ' . (string)$file['mime_type']);
            header('Content-Length: ' . (string)filesize($absPath));
            header('Content-Disposition: ' . $disposition . '; filename="' . $safeFilename . '"');
            header('X-Content-Type-Options: nosniff');
            header('Cache-Control: private, no-store');
        }
        readfile($absPath);
        exit;
    }

    // =========================================================================
    // Lookup Helpers
    // =========================================================================

    private function resolveRecordIdForEncounter(int $encounterId): int
    {
        $s = $this->db->prepare("SELECT medical_record_id FROM clinical_encounter WHERE encounter_id = ? AND business_unit_id = ? LIMIT 1");
        $s->execute([$encounterId, self::UNIT_ID]);
        return (int)$s->fetchColumn();
    }

    private function resolveRecordIdForDiagnostic(int $testId): int
    {
        $s = $this->db->prepare("SELECT medical_record_id FROM medical_diagnostic_test WHERE diagnostic_test_id = ? AND business_unit_id = ? LIMIT 1");
        $s->execute([$testId, self::UNIT_ID]);
        return (int)$s->fetchColumn();
    }

    private function resolveRecordIdForReport(int $reportFileId): int
    {
        $s = $this->db->prepare("SELECT medical_record_id FROM diagnostic_report_file WHERE report_file_id = ? AND business_unit_id = ? LIMIT 1");
        $s->execute([$reportFileId, self::UNIT_ID]);
        return (int)$s->fetchColumn();
    }

    private function resolveRecordIdForPrescription(int $rxId): int
    {
        $s = $this->db->prepare("SELECT medical_record_id FROM medical_prescription WHERE prescription_id = ? AND business_unit_id = ? LIMIT 1");
        $s->execute([$rxId, self::UNIT_ID]);
        return (int)$s->fetchColumn();
    }

    /**
     * Returns true if the encounter's Section 01 intake is COMPLETED, false if not, or null if not found.
     */
    private function isEncounterIntakeCompleted(int $encounterId): ?bool
    {
        $s = $this->db->prepare("SELECT intake_status FROM clinical_encounter WHERE encounter_id = ? AND business_unit_id = ? LIMIT 1");
        $s->execute([$encounterId, self::UNIT_ID]);
        $status = $s->fetchColumn();
        if ($status === false) {
            return null;
        }
        return strtoupper((string)$status) === 'COMPLETED';
    }

    private function postedVisitId(): ?int
    {
        if (isset($_POST['visit_id']) && (int)$_POST['visit_id'] > 0) {
            return (int)$_POST['visit_id'];
        }
        if (isset($_POST['encounter_id']) && (int)$_POST['encounter_id'] > 0) {
            return (int)$_POST['encounter_id'];
        }
        return null;
    }

    /**
     * Returns sequential section completion flags strictly for the target Visit inside a lifetime MR.
     *
     * @return array{is_legacy:bool, sec01_done:bool, sec02_done:bool, sec03_done:bool}|null
     */
    private function getRecordGateState(int $recordId, ?int $visitId = null): ?array
    {
        if ($visitId !== null && $visitId > 0) {
            $encStmt = $this->db->prepare(
                "SELECT encounter_id, care_track, intake_status, examined_at, vet_exam_findings
                 FROM clinical_encounter
                 WHERE encounter_id = ? AND medical_record_id = ? AND business_unit_id = ?
                 LIMIT 1"
            );
            $encStmt->execute([$visitId, $recordId, self::UNIT_ID]);
        } else {
            $encStmt = $this->db->prepare(
                "SELECT encounter_id, care_track, intake_status, examined_at, vet_exam_findings
                 FROM clinical_encounter
                 WHERE medical_record_id = ? AND business_unit_id = ?
                 ORDER BY visit_number DESC, encounter_id DESC
                 LIMIT 1"
            );
            $encStmt->execute([$recordId, self::UNIT_ID]);
        }
        $enc = $encStmt->fetch();
        if (!$enc) {
            return null;
        }
        $resolvedEncId = (int)$enc['encounter_id'];
        $careTrack = strtoupper((string)($enc['care_track'] ?? VetClinicalWorkflowService::CARE_TRACK_STANDARD));
        $sec01Done = strtoupper((string)($enc['intake_status'] ?? '')) === 'COMPLETED';
        $sec02Done = !empty($enc['examined_at']) || trim((string)($enc['vet_exam_findings'] ?? '')) !== '';

        $revStmt = $this->db->prepare(
            "SELECT 1
             FROM medical_record_revision
             WHERE encounter_id = ? AND medical_record_id = ? AND business_unit_id = ? AND event_type = 'ASSESSMENT_TAB'
             LIMIT 1"
        );
        $revStmt->execute([$resolvedEncId, $recordId, self::UNIT_ID]);
        $sec03Done = $revStmt->fetchColumn() !== false;

        return [
            'is_legacy' => false,
            'care_track' => $careTrack,
            'sec01_done' => $sec01Done,
            'sec02_done' => $sec02Done,
            'sec03_done' => $sec03Done,
        ];
    }
}
