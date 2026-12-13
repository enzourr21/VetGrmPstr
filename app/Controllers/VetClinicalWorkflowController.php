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

        // When Super Admin switches into a specific Unit-2 clinical interface, reflect that role's UI scope
        if ($isSuper) {
            $activeIface = (string)Session::get('active_workspace_interface', '');
            if ($activeIface === 'vetclinic-vet-assistant') {
                $isVet = false;
                $isNurse = false;
                $isRecep = false;
                $isBm = false;
                $isAssistant = true;
            } elseif ($activeIface === 'vetclinic-vet-nurse') {
                $isVet = false;
                $isRecep = false;
                $isBm = false;
                $isNurse = true;
                $isAssistant = false;
            }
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
        $redirectUrl = "/vet/clinical/consultations/{$recordId}";
        $msg = !empty($res['already_started'])
            ? "Reopened walk-in intake for #{$id}. Attending clinician is still unassigned."
            : "Walk-in intake started for #{$id}. The case remains on the Walk-in Queue until a Veterinarian or Vet Nurse claims it.";

        $this->respondSuccess($msg, $redirectUrl, [
            'appointment_id' => $id,
            'medical_record_id' => $recordId,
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
        $redirectUrl = "/vet/clinical/consultations/{$recordId}";
        $extraCount = count($res['medical_record_ids'] ?? []) - 1;
        $msg = $extraCount > 0
            ? "Walk-in #{$id} claimed as Attending Clinician (+{$extraCount} additional pet consultation(s) initialized)."
            : "Walk-in #{$id} claimed as Attending Clinician.";

        $this->respondSuccess($msg, $redirectUrl, [
            'appointment_id' => $id,
            'medical_record_id' => $recordId,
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
        $staff = $this->requireUnit2Staff();
        if (!$staff['is_recep'] && !$staff['is_nurse'] && !$staff['is_vet']) {
            $this->forbidden('Receptionist, Veterinary Nurse, or Veterinarian access is required for clinical check-in.');
        }

        $appointmentId = isset($_GET['appointment_id']) ? (int)$_GET['appointment_id'] : 0;
        $petId = isset($_GET['pet_id']) ? (int)$_GET['pet_id'] : 0;
        $settings = VetClinicalSettingsService::getSettings($this->db);

        $appointment = null;
        $appointmentPets = [];

        if ($appointmentId > 0) {
            $aStmt = $this->db->prepare(
                "SELECT a.*, ast.status_name,
                        CONCAT(c.first_name, ' ', c.last_name) AS owner_name, c.phone AS owner_phone
                 FROM appointment a
                 JOIN appointment_status ast ON ast.appointment_status_id = a.appointment_status_id
                 JOIN customer c ON c.customer_id = a.customer_id
                 WHERE a.appointment_id = ? AND a.business_unit_id = ? AND a.appointment_type = 'medical'
                 LIMIT 1"
            );
            $aStmt->execute([$appointmentId, self::UNIT_ID]);
            $appointment = $aStmt->fetch() ?: null;

            if ($appointment) {
                $apStmt = $this->db->prepare(
                    "SELECT ap.appointment_pet_id, p.pet_id, p.pet_name, p.species, p.breed, p.sex
                     FROM appointment_pet ap
                     JOIN pet p ON p.pet_id = ap.pet_id
                     WHERE ap.appointment_id = ?
                     ORDER BY ap.appointment_pet_id ASC"
                );
                $apStmt->execute([$appointmentId]);
                foreach ($apStmt->fetchAll() as $petRow) {
                    $pid = (int)$petRow['pet_id'];
                    $petRow['open_consultations'] = $this->loadOpenConsultationsForPet($pid);
                    $petRow['linked_consultations'] = $this->loadAppointmentConsultationsForPet($appointmentId, $pid);
                    $petRow['chief_complaint'] = $this->extractAppointmentChiefComplaint($appointment, $pid);
                    $appointmentPets[] = $petRow;
                }
            }
        } elseif ($petId > 0) {
            $pStmt = $this->db->prepare(
                "SELECT p.pet_id, p.pet_name, p.species, p.breed, p.sex,
                        CONCAT(c.first_name, ' ', c.last_name) AS owner_name
                 FROM pet p
                 JOIN customer c ON c.customer_id = p.customer_id
                 WHERE p.pet_id = ? AND p.pet_status <> 'inactive'
                 LIMIT 1"
            );
            $pStmt->execute([$petId]);
            $petRow = $pStmt->fetch();
            if ($petRow) {
                $petRow['appointment_pet_id'] = null;
                $petRow['open_consultations'] = $this->loadOpenConsultationsForPet($petId);
                $petRow['linked_consultations'] = [];
                $appointmentPets[] = $petRow;
            }
        }

        // Recent Unit-2 medical appointments for quick check-in selection
        $recentAppts = $this->db->query(
            "SELECT a.appointment_id, a.preferred_date, a.preferred_time, ast.status_name,
                    CONCAT(c.first_name, ' ', c.last_name) AS owner_name,
                    (SELECT COUNT(*) FROM appointment_pet ap WHERE ap.appointment_id = a.appointment_id) AS pet_count
             FROM appointment a
             JOIN appointment_status ast ON ast.appointment_status_id = a.appointment_status_id
             JOIN customer c ON c.customer_id = a.customer_id
             WHERE a.business_unit_id = 2 AND a.appointment_type = 'medical'
               AND ast.status_name NOT IN ('Cancelled', 'Rejected')
             ORDER BY a.preferred_date DESC, a.appointment_id DESC
             LIMIT 25"
        )->fetchAll();

        $this->render('vetclinic_clinical/check_in', [
            'title' => 'Clinical Check-In & Revisit Linking — Veterinary Clinic',
            'staff' => $staff,
            'settings' => $settings,
            'appointment' => $appointment,
            'appointmentPets' => $appointmentPets,
            'recentAppts' => $recentAppts,
        ]);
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

        $fallbackUrl = '/vet/clinical/check-in' . (!empty($_POST['appointment_id']) ? '?appointment_id=' . (int)$_POST['appointment_id'] : '');
        $payload = $_POST;
        if (empty($payload['attending_employee_id']) && (!empty($staff['is_vet']) || !empty($staff['is_nurse'])) && !empty($staff['employee_id'])) {
            $payload['attending_employee_id'] = (int)$staff['employee_id'];
        }
        $res = VetClinicalWorkflowService::startConsultation($this->db, $payload, $staff['uid'], $staff['employee_id']);
        if (!$res['ok']) {
            $this->respondError(
                $this->firstErrorMessage($res, 'Could not start consultation.'),
                $fallbackUrl,
                (int)($res['code'] ?? 422),
                $res['errors'] ?? []
            );
        }

        $recordId = (int)$res['medical_record_id'];
        $encounterId = !empty($res['encounter_id']) ? (int)$res['encounter_id'] : null;

        // Keep clinical_encounter.presenting_complaint blank by default so the clinician records
        // the actual clinical complaint in Section 01 rather than copying the booking note.
        $apptId = isset($_POST['appointment_id']) ? (int)$_POST['appointment_id'] : 0;
        $petId = isset($_POST['pet_id']) ? (int)$_POST['pet_id'] : 0;
        if ($apptId > 0 && $petId > 0) {
            $aStmt = $this->db->prepare("SELECT notes FROM appointment WHERE appointment_id = ? AND business_unit_id = ? AND appointment_type = 'medical' LIMIT 1");
            $aStmt->execute([$apptId, self::UNIT_ID]);
            $apptRow = $aStmt->fetch();
            if ($apptRow) {
                $complaint = $this->extractAppointmentChiefComplaint($apptRow, $petId);
                if ($complaint !== '') {
                    $this->db->prepare("UPDATE medical_record SET chief_complaint = ? WHERE medical_record_id = ? AND chief_complaint IS NULL")
                        ->execute([$complaint, $recordId]);
                }
            }
        }

        $this->respondSuccess(
            'Started consultation ' . ($res['record_number'] ?? "#{$recordId}") . '.',
            "/vet/clinical/consultations/{$recordId}",
            [
                'medical_record_id' => $recordId,
                'record_number' => $res['record_number'] ?? null,
                'encounter_id' => $encounterId,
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
        $staff = $this->requireUnit2Staff();
        CSRF::check();

        $recordId = $id;
        $redirectUrl = "/vet/clinical/consultations/{$recordId}";
        $res = VetClinicalWorkflowService::addEncounterToConsultation($this->db, $recordId, $_POST, $staff['uid'], $staff['employee_id']);
        if (!$res['ok']) {
            $this->respondError(
                $this->firstErrorMessage($res, 'Could not add encounter.'),
                $redirectUrl,
                (int)($res['code'] ?? 422),
                $res['errors'] ?? []
            );
        }

        $encId = (int)$res['encounter_id'];
        $this->respondSuccess(
            'Added new visit tab (' . ($res['encounter_type'] ?? 'REVISIT') . ').',
            "{$redirectUrl}?encounter_id={$encId}",
            [
                'encounter_id' => $encId,
                'encounter_type' => $res['encounter_type'] ?? null,
            ],
            201
        );
    }

    public function deleteEncounter(int $id, int $encId): void
    {
        $staff = $this->requireUnit2Staff();
        CSRF::check();

        $recordId = $id;
        $redirectUrl = "/vet/clinical/consultations/{$recordId}";
        $res = VetClinicalWorkflowService::deleteEncounter($this->db, $recordId, $encId, $staff['uid'], $staff['employee_id']);
        if (!$res['ok']) {
            $this->respondError(
                $this->firstErrorMessage($res, 'Could not remove visit tab.'),
                $redirectUrl,
                (int)($res['code'] ?? 422),
                $res['errors'] ?? []
            );
        }

        $this->respondSuccess('Removed follow-up visit tab.', $redirectUrl);
    }

    // =========================================================================
    // D. 6-Section Staff Consultation Workspace
    // =========================================================================

    public function showConsultation(int $id): void
    {
        $staff = $this->requireUnit2Staff();
        $recordId = $id;

        $detail = VetClinicalWorkflowService::getConsultationDetail($this->db, $recordId, false);
        if (!$detail) {
            $this->notFound();
        }

        // Strict Vet Assistant access guard:
        // Assistants may ONLY view open encounters (IN_PROGRESS / AWAITING_TEST_RESULTS) that
        // either already have an assigned attending clinician OR are an active walk-in intake
        // (IN_PROGRESS with attending_employee_id IS NULL). Finalized/historical charts -> 403.
        $isAssistantOnly = !empty($staff['is_assistant'])
            && empty($staff['is_vet'])
            && empty($staff['is_nurse'])
            && empty($staff['is_recep'])
            && empty($staff['is_bm']);
        if ($isAssistantOnly) {
            $rec = $detail['record'];
            $recStatus = (string)($rec['record_status'] ?? '');
            $isOpen = in_array($recStatus, VetClinicalWorkflowService::OPEN_RECORD_STATUSES, true);
            $hasAttending = !empty($rec['attending_employee_id']);
            $isWalkInIntake = ((int)($rec['is_walk_in'] ?? 0) === 1) && $recStatus === 'IN_PROGRESS' && !$hasAttending;

            if (!$isOpen || (!$hasAttending && !$isWalkInIntake)) {
                $this->forbidden('Vet Assistants cannot view finalized, closed, or unstarted medical records.');
            }
        }

        // Determine active encounter tab (defaults to newest encounter)
        $encounters = $detail['encounters'];
        $requestedEncId = isset($_GET['encounter_id']) ? (int)$_GET['encounter_id'] : 0;
        $activeEncounter = null;
        if ($encounters !== []) {
            foreach ($encounters as $e) {
                if ((int)$e['encounter_id'] === $requestedEncId) {
                    $activeEncounter = $e;
                    break;
                }
            }
            if ($activeEncounter === null) {
                $activeEncounter = $encounters[count($encounters) - 1];
            }
        }

        $nurseFinalizationEligibility = null;
        if (!empty($staff['is_nurse']) && empty($staff['is_vet'])) {
            $nurseFinalizationEligibility = VetClinicalWorkflowService::canNurseFinalizeEncounter(
                $this->db,
                $recordId,
                $staff['uid'],
                $staff['employee_id'],
                !empty($staff['is_super'])
            );
        }

        $this->render('vetclinic_clinical/consultation', [
            'title' => 'Consultation ' . $detail['record']['record_number'] . ' - Veterinary Clinic',
            'staff' => $staff,
            'detail' => $detail,
            'activeEncounter' => $activeEncounter,
            'nurseFinalizationEligibility' => $nurseFinalizationEligibility,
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
        $redirectUrl = $recordId > 0 ? "/vet/clinical/consultations/{$recordId}?encounter_id={$encounterId}#section-01" : '/vet/clinical/pending-followup';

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
        $redirectUrl = $recordId > 0 ? "/vet/clinical/consultations/{$recordId}?encounter_id={$encounterId}#section-02" : '/vet/clinical/pending-followup';

        if (empty($staff['is_vet'])) {
            $this->respondError('Only Veterinarians can record Section 02 examination findings.', $redirectUrl, 403);
        }

        if ($recordId > 0) {
            $gate = $this->getRecordGateState($recordId);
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
        $redirectUrl = "/vet/clinical/consultations/{$recordId}#section-03";
        if (empty($staff['is_vet'])) {
            $this->respondError('Only Veterinarians can record Section 03 clinical assessments.', $redirectUrl, 403);
        }
        $gate = $this->getRecordGateState($recordId);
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
        $redirectUrl = "/vet/clinical/consultations/{$recordId}#section-04";
        if (empty($staff['is_vet']) && empty($staff['is_nurse']) && empty($staff['is_assistant'])) {
            $this->respondError('You do not have permission to log Section 04 in-clinic treatments.', $redirectUrl, 403);
        }
        $gate = $this->getRecordGateState($recordId);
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
        $redirectUrl = "/vet/clinical/consultations/{$recordId}#section-05";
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
        $redirectUrl = "/vet/clinical/consultations/{$recordId}#section-05";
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
        $redirectUrl = "/vet/clinical/consultations/{$recordId}#section-06";
        if (empty($staff['is_vet'])) {
            $this->respondError('Only Veterinarians can save Section 06 discharge instructions.', $redirectUrl, 403);
        }
        $gate = $this->getRecordGateState($recordId);
        if ($gate !== null && !$gate['is_legacy'] && !$gate['sec03_done']) {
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
        $redirectUrl = "/vet/clinical/consultations/{$recordId}#section-06";
        if (empty($staff['is_vet'])) {
            $this->respondError('Only Veterinarians can issue Section 06 prescriptions.', $redirectUrl, 403);
        }
        $gate = $this->getRecordGateState($recordId);
        if ($gate !== null && !$gate['is_legacy'] && !$gate['sec03_done']) {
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
        if ($gate !== null && !$gate['is_legacy'] && !$gate['sec03_done']) {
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
        if ($gate !== null && !$gate['is_legacy'] && !$gate['sec03_done']) {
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
        $redirectUrl = "/vet/clinical/consultations/{$recordId}";
        if (empty($staff['is_vet'])) {
            $this->respondError('Only Veterinarians can place a consultation on Hold for Lab Results.', $redirectUrl, 403);
        }
        $res = VetClinicalWorkflowService::holdForLabResults($this->db, $recordId, $staff['uid'], $staff['employee_id']);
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

    public function finalizeConsultation(int $id): void
    {
        $staff = $this->requireUnit2Staff();
        CSRF::check();

        $recordId = $id;
        $redirectUrl = "/vet/clinical/consultations/{$recordId}";
        if (empty($staff['is_vet']) && empty($staff['is_nurse'])) {
            $this->respondError('Only Veterinarians and eligible Vet Nurses can finalize a consultation.', $redirectUrl, 403);
        }
        $forceNurseMode = empty($staff['is_vet']) && !empty($staff['is_nurse']);
        $res = VetClinicalWorkflowService::finalizeConsultation(
            $this->db,
            $recordId,
            $_POST,
            $staff['uid'],
            $staff['employee_id'],
            $forceNurseMode
        );
        if (!$res['ok']) {
            $this->respondError(
                $this->firstErrorMessage($res, 'Could not finalize consultation.'),
                $redirectUrl,
                (int)($res['code'] ?? 422),
                $res['errors'] ?? []
            );
        }

        $finType = (string)($res['finalization_type'] ?? VetClinicalWorkflowService::FINALIZATION_TYPE_VETERINARIAN);
        $msg = $finType === VetClinicalWorkflowService::FINALIZATION_TYPE_NURSE_PROCEDURE
            ? 'Encounter finalized as Completed · Nurse Procedure.'
            : 'Consultation finalized and permanently signed.';
        $this->respondSuccess($msg, $redirectUrl, [
            'revision_number' => $res['revision_number'] ?? null,
            'finalization_type' => $finType,
        ]);
    }

    public function addPostFinalizationAddendum(int $id): void
    {
        $staff = $this->requireUnit2Staff();
        CSRF::check();

        $recordId = $id;
        $redirectUrl = "/vet/clinical/consultations/{$recordId}#addenda";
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
        $redirectUrl = trim((string)($_POST['redirect_to'] ?? ''));
        if ($redirectUrl === '' || !str_starts_with($redirectUrl, '/') || str_starts_with($redirectUrl, '//')) {
            $redirectUrl = "/vet/clinical/consultations/{$recordId}";
        }
        if (empty($staff['is_vet'])) {
            $this->respondError('Only Veterinarians can close a consultation as incomplete.', $redirectUrl, 403);
        }

        $reason = (string)($_POST['closed_incomplete_reason'] ?? '');
        $res = VetClinicalWorkflowService::closeIncomplete($this->db, $recordId, $reason, $staff['uid'], $staff['employee_id']);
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
        $redirectUrl = "/vet/clinical/consultations/{$recordId}";
        if (empty($staff['is_vet'])) {
            $this->respondError('Only Veterinarians can reopen a closed-incomplete consultation.', $redirectUrl, 403);
        }
        $reason = (string)($_POST['reason'] ?? '');
        $targetStatus = (string)($_POST['target_status'] ?? 'AWAITING_TEST_RESULTS');

        $res = VetClinicalWorkflowService::reopenClosedIncomplete($this->db, $recordId, $reason, $staff['uid'], $staff['employee_id'], $targetStatus);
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

    /**
     * Returns sequential section completion flags for a Unit-2 consultation, or null if the record does not exist.
     *
     * @return array{is_legacy:bool, sec01_done:bool, sec02_done:bool, sec03_done:bool}|null
     */
    private function getRecordGateState(int $recordId): ?array
    {
        $recStmt = $this->db->prepare(
            "SELECT medical_record_id FROM medical_record WHERE medical_record_id = ? AND business_unit_id = ? LIMIT 1"
        );
        $recStmt->execute([$recordId, self::UNIT_ID]);
        if ($recStmt->fetchColumn() === false) {
            return null;
        }

        $encStmt = $this->db->prepare(
            "SELECT intake_status, examined_at, vet_exam_findings
             FROM clinical_encounter
             WHERE medical_record_id = ? AND business_unit_id = ?"
        );
        $encStmt->execute([$recordId, self::UNIT_ID]);
        $encounters = $encStmt->fetchAll();

        $isLegacy = ($encounters === []);
        $sec01Done = false;
        $sec02Done = false;
        foreach ($encounters as $e) {
            if (strtoupper((string)($e['intake_status'] ?? '')) === 'COMPLETED') {
                $sec01Done = true;
            }
            if (!empty($e['examined_at']) || trim((string)($e['vet_exam_findings'] ?? '')) !== '') {
                $sec02Done = true;
            }
        }

        $revStmt = $this->db->prepare(
            "SELECT 1
             FROM medical_record_revision
             WHERE medical_record_id = ? AND business_unit_id = ? AND event_type = 'ASSESSMENT_TAB'
             LIMIT 1"
        );
        $revStmt->execute([$recordId, self::UNIT_ID]);
        $sec03Done = $revStmt->fetchColumn() !== false;

        return [
            'is_legacy' => $isLegacy,
            'sec01_done' => $sec01Done,
            'sec02_done' => $sec02Done,
            'sec03_done' => $sec03Done,
        ];
    }
}
