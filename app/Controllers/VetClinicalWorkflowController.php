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
        $this->flash('error', $message);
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
        $this->flash('success', $message);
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

        if (!$isSuper && !$isBm && !$isRecep && !$isNurse && !$isVet) {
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
        if ($redirectUrl === '' || !str_starts_with($redirectUrl, '/')) {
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
        $res = VetClinicalWorkflowService::startConsultation($this->db, $_POST, $staff['uid'], $staff['employee_id']);
        if (!$res['ok']) {
            $this->respondError(
                $this->firstErrorMessage($res, 'Could not start consultation.'),
                $fallbackUrl,
                (int)($res['code'] ?? 422),
                $res['errors'] ?? []
            );
        }

        $recordId = (int)$res['medical_record_id'];
        $this->respondSuccess(
            'Started consultation ' . ($res['record_number'] ?? "#{$recordId}") . '.',
            "/vet/clinical/consultations/{$recordId}",
            [
                'medical_record_id' => $recordId,
                'record_number' => $res['record_number'] ?? null,
                'encounter_id' => $res['encounter_id'] ?? null,
            ],
            201
        );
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

        $this->render('vetclinic_clinical/consultation', [
            'title' => 'Consultation ' . $detail['record']['record_number'] . ' — Veterinary Clinic',
            'staff' => $staff,
            'detail' => $detail,
            'activeEncounter' => $activeEncounter,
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

    public function saveDischarge(int $id): void
    {
        $staff = $this->requireUnit2Staff();
        CSRF::check();

        $recordId = $id;
        $redirectUrl = "/vet/clinical/consultations/{$recordId}#section-06";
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
        $res = VetClinicalWorkflowService::finalizeConsultation($this->db, $recordId, $_POST, $staff['uid'], $staff['employee_id']);
        if (!$res['ok']) {
            $this->respondError(
                $this->firstErrorMessage($res, 'Could not finalize consultation.'),
                $redirectUrl,
                (int)($res['code'] ?? 422),
                $res['errors'] ?? []
            );
        }

        $this->respondSuccess('Consultation finalized and permanently signed.', $redirectUrl, [
            'revision_number' => $res['revision_number'] ?? null,
        ]);
    }

    public function addPostFinalizationAddendum(int $id): void
    {
        $staff = $this->requireUnit2Staff();
        CSRF::check();

        $recordId = $id;
        $redirectUrl = "/vet/clinical/consultations/{$recordId}";
        $input = $_POST;

        // Optional late lab file upload attached alongside the addendum
        if (!empty($_FILES['report_file']['tmp_name']) && !empty($_POST['test_ids']) && is_array($_POST['test_ids'])) {
            $up = VetClinicalWorkflowService::uploadDiagnosticReport(
                $this->db,
                $recordId,
                $_POST['test_ids'],
                $_FILES['report_file'],
                $_POST,
                $staff['uid'],
                $staff['employee_id']
            );
            if (!$up['ok']) {
                $this->respondError(
                    $this->firstErrorMessage($up, 'Could not upload late diagnostic report for addendum.'),
                    $redirectUrl,
                    (int)($up['code'] ?? 422),
                    $up['errors'] ?? []
                );
            }
            $input['report_file_id'] = $up['report_file_id'] ?? null;
        }

        $res = VetClinicalWorkflowService::addPostFinalizationAddendum($this->db, $recordId, $input, $staff['uid'], $staff['employee_id']);
        if (!$res['ok']) {
            $this->respondError(
                $this->firstErrorMessage($res, 'Could not append post-finalization addendum.'),
                $redirectUrl,
                (int)($res['code'] ?? 422),
                $res['errors'] ?? []
            );
        }

        $this->respondSuccess('Post-finalization addendum recorded.', $redirectUrl, [
            'revision_number' => $res['revision_number'] ?? null,
        ], 201);
    }

    public function closeIncomplete(int $id): void
    {
        $staff = $this->requireUnit2Staff();
        CSRF::check();

        $recordId = $id;
        $redirectUrl = trim((string)($_POST['redirect_to'] ?? ''));
        if ($redirectUrl === '' || !str_starts_with($redirectUrl, '/')) {
            $redirectUrl = "/vet/clinical/consultations/{$recordId}";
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
        $baseContext = Session::get('base_context', Session::get('employee_id') ? 'employee' : 'customer');
        $activeContext = Session::get('active_context', $baseContext);
        $authMethod = Session::get('auth_method', 'email');

        if ($baseContext === 'employee' && $activeContext !== 'customer' && $authMethod !== 'username') {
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
}
