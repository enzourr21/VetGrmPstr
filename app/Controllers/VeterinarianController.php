<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\Controller;
use App\Core\CSRF;
use App\Core\Session;
use App\Services\VeterinarianClinicalService;
use App\Services\VetWalkInQueueService;

/**
 * Veterinary Clinic Veterinarian Workspace Controller.
 *
 * Shared identically by Lead Vet and Associate Vet (and Super Administrator oversight).
 * Strictly enforces server-side RBAC:
 * - Email-authenticated active employee session (never customer/username).
 * - Invitation activation enforced.
 * - Must hold VETERINARIAN_WORKSPACE or VETERINARIAN role + clinical.records.manage permission
 *   scoped to business_unit_id = 2 (Veterinary Clinic), or be Super Administrator.
 * - Lead Vet and Associate Vet job titles receive 100% identical permissions and UI.
 * - Vet Nurse, Vet Assistant, Receptionist, other business units, and Customers are denied (403).
 */
final class VeterinarianController extends Controller
{
    private const UNIT_ID = VeterinarianClinicalService::UNIT_ID;

    private function get(string $key, string $default = ''): string
    {
        $v = $_GET[$key] ?? $default;
        return is_string($v) ? trim($v) : $default;
    }

    private function json(array $data, int $status = 200): never
    {
        http_response_code($status);
        header('Content-Type: application/json; charset=UTF-8');
        echo json_encode($data, JSON_UNESCAPED_UNICODE);
        exit;
    }

    /**
     * Strict server-side Unit-2 Clinical Workspace guard supporting Veterinarian,
     * Vet Nurse, and Vet Assistant workspaces with explicit per-route tier allowlists.
     *
     * @param string[] $allowedTiers Subset of ['vet', 'nurse', 'assistant']
     * @return array{
     *   uid:int,
     *   employee_id:?int,
     *   unit_id:int,
     *   is_super:bool,
     *   is_oversight:bool,
     *   can_write_clinical:bool,
     *   role_tier:string,
     *   is_vet:bool,
     *   is_nurse:bool,
     *   is_assistant:bool,
     *   workspace_label:string,
     *   vet_name:string,
     *   vet_title:string
     * }
     */
    private function requireUnit2ClinicalWorkspace(array $allowedTiers = ['vet', 'nurse', 'assistant']): array
    {
        $userId = Session::get('user_id');
        if (!$userId) {
            Session::set('return_to', $_SERVER['REQUEST_URI'] ?? '/vetclinic/vet/overview');
            $this->redirect('/login');
        }

        $baseContext = Session::get('base_context', Session::get('employee_id') ? 'employee' : 'customer');
        $activeContext = Session::get('active_context', $baseContext);
        $authMethod = Session::get('auth_method', 'email');
        if ($baseContext !== 'employee' || $activeContext === 'customer' || $authMethod === 'username') {
            $this->forbidden('An email-authenticated Veterinary Clinic employee session is required.');
        }

        $uid = (int)$userId;
        $this->requireInvitationAcceptedForSession(
            $uid,
            'Your employee account must complete invitation activation before accessing the Veterinary Clinic Workspace.'
        );

        $acctStmt = $this->db->prepare("SELECT account_status FROM user_account WHERE user_account_id = ? LIMIT 1");
        $acctStmt->execute([$uid]);
        if ((string)$acctStmt->fetchColumn() !== 'active') {
            $this->forbidden('Your account is not active.');
        }

        $isSuper = $this->isSuperAdmin();

        $empStmt = $this->db->prepare(
            "SELECT employee_id, first_name, last_name, position, business_unit_id, employee_status
             FROM employee
             WHERE user_account_id = ? AND business_unit_id = ? AND employee_status = 'active'
             LIMIT 1"
        );
        $empStmt->execute([$uid, self::UNIT_ID]);
        $emp = $empStmt->fetch();
        $empId = $emp ? (int)$emp['employee_id'] : null;

        $unitRoles = [];
        if ($emp) {
            $rStmt = $this->db->prepare(
                "SELECT r.role_name
                 FROM account_role ar
                 JOIN role r ON r.role_id = ar.role_id
                 WHERE ar.user_account_id = ? AND ar.business_unit_id = ?"
            );
            $rStmt->execute([$uid, self::UNIT_ID]);
            $unitRoles = $rStmt->fetchAll(\PDO::FETCH_COLUMN);
        }

        $hasVetRole = count(array_intersect($unitRoles, ['VETERINARIAN_WORKSPACE', 'VETERINARIAN'])) > 0;
        $hasNurseRole = count(array_intersect($unitRoles, ['VETERINARY_NURSE_WORKSPACE', 'NURSE'])) > 0;
        $hasAssistantRole = count(array_intersect($unitRoles, ['VETERINARY_TECHNICIAN_WORKSPACE', 'TECHNICIAN'])) > 0;

        $roleTier = '';
        if ($isSuper) {
            $activeIface = (string)Session::get('active_workspace_interface', '');
            if ($activeIface === 'vetclinic-vet-assistant') {
                $roleTier = 'assistant';
            } elseif ($activeIface === 'vetclinic-vet-nurse') {
                $roleTier = 'nurse';
            } else {
                $roleTier = 'vet';
            }
        } elseif ($hasVetRole) {
            $roleTier = 'vet';
        } elseif ($hasNurseRole) {
            $roleTier = 'nurse';
        } elseif ($hasAssistantRole) {
            $roleTier = 'assistant';
        }

        if ($roleTier === '' || !in_array($roleTier, $allowedTiers, true)) {
            $this->forbidden('You do not have permission in the Veterinary Clinic to access this page.');
        }

        $isOversight = false;
        if ($emp) {
            $vetName = trim((string)$emp['first_name'] . ' ' . (string)$emp['last_name']);
            $vetTitle = trim((string)$emp['position']);
        } else {
            $adminRowStmt = $this->db->prepare(
                "SELECT e.employee_id,
                        COALESCE(
                            NULLIF(TRIM(CONCAT(e.first_name, ' ', e.last_name)), ''),
                            ua.email,
                            'System Administrator'
                        ) AS display_name
                 FROM user_account ua
                 LEFT JOIN employee e ON e.user_account_id = ua.user_account_id AND e.employee_status = 'active'
                 WHERE ua.user_account_id = ?
                 ORDER BY (e.business_unit_id = ?) DESC, e.employee_id ASC
                 LIMIT 1"
            );
            $adminRowStmt->execute([$uid, self::UNIT_ID]);
            $adminRow = $adminRowStmt->fetch();
            $vetName = trim((string)($adminRow['display_name'] ?? 'System Administrator'));
            $vetTitle = match ($roleTier) {
                'nurse' => 'Vet Nurse (Admin View)',
                'assistant' => 'Vet Assistant (Admin View)',
                default => 'System Administrator',
            };
            $empId = !empty($adminRow['employee_id']) ? (int)$adminRow['employee_id'] : null;
        }

        $workspaceLabel = match ($roleTier) {
            'nurse' => 'Vet Nurse Workspace',
            'assistant' => 'Vet Assistant Workspace',
            default => 'Veterinarian Workspace',
        };

        return [
            'uid' => $uid,
            'employee_id' => $empId,
            'unit_id' => self::UNIT_ID,
            'is_super' => $isSuper,
            'is_oversight' => $isOversight,
            'can_write_clinical' => ($roleTier === 'vet'),
            'role_tier' => $roleTier,
            'is_vet' => ($roleTier === 'vet'),
            'is_nurse' => ($roleTier === 'nurse'),
            'is_assistant' => ($roleTier === 'assistant'),
            'workspace_label' => $workspaceLabel,
            'vet_name' => $vetName,
            'vet_title' => $vetTitle,
        ];
    }

    /**
     * Strict server-side Veterinarian-only guard.
     */
    private function requireVeterinarian(): array
    {
        return $this->requireUnit2ClinicalWorkspace(['vet']);
    }

    /**
     * Strict server-side guard for all clinical state-changing actions.
     * Rejects read-only Super Administrator oversight sessions (403) so oversight
     * can never accidentally perform veterinarian charting, signing, or prescribing.
     */
    private function requireVeterinarianClinicalWriter(): array
    {
        $ctx = $this->requireVeterinarian();
        if (empty($ctx['can_write_clinical']) || !empty($ctx['is_oversight'])) {
            $this->forbidden('Administrator oversight mode is read-only. Active Veterinary Clinic veterinarian authorization is required for clinical actions.');
        }
        return $ctx;
    }

    /**
     * Return a lookup map [pet_id => true] for pets that currently have an open Unit-2 consultation
     * (IN_PROGRESS or AWAITING_TEST_RESULTS) so UI can route to Check-In revisit linking vs 1-click start.
     *
     * @param array<int, array<string, mixed>> $appointments
     * @return array<int, bool>
     */
    private function loadOpenConsultationPetIds(array $appointments): array
    {
        $petIds = [];
        foreach ($appointments as $a) {
            foreach (($a['pets'] ?? []) as $p) {
                $pid = (int)($p['pet_id'] ?? 0);
                if ($pid > 0) {
                    $petIds[$pid] = $pid;
                }
            }
        }
        if ($petIds === []) {
            return [];
        }
        $ids = array_values($petIds);
        $ph = implode(',', array_fill(0, count($ids), '?'));
        $stmt = $this->db->prepare(
            "SELECT DISTINCT pet_id
             FROM medical_record
             WHERE business_unit_id = ?
               AND record_status IN ('IN_PROGRESS', 'AWAITING_TEST_RESULTS')
               AND pet_id IN ({$ph})"
        );
        $stmt->execute(array_merge([self::UNIT_ID], $ids));
        $open = [];
        foreach ($stmt->fetchAll(\PDO::FETCH_COLUMN) as $pid) {
            $open[(int)$pid] = true;
        }
        return $open;
    }

    // =========================================================================
    // 1. OVERVIEW
    // =========================================================================

    public function overview(): void
    {
        $ctx = $this->requireUnit2ClinicalWorkspace(['vet', 'nurse', 'assistant']);
        $data = VeterinarianClinicalService::getOverviewData($this->db, $ctx['employee_id'], !empty($ctx['is_super']) || !empty($ctx['is_assistant']));
        $walkInQueue = VetWalkInQueueService::listWaitingQueue($this->db);
        $openConsultationPetIds = !empty($ctx['is_assistant'])
            ? []
            : $this->loadOpenConsultationPetIds($data['today_appointments'] ?? []);

        if (!empty($ctx['is_assistant'])) {
            $data['in_progress_records'] = [];
            $data['pending_diagnostics'] = [];
            $data['attention_patients'] = [];
            $data['recent_activity'] = [];
        }

        $this->render('vetclinic_vet/overview', [
            'title' => 'Overview · ' . $ctx['workspace_label'],
            'vet' => $ctx,
            'overview' => $data,
            'walkInQueue' => $walkInQueue,
            'openConsultationPetIds' => $openConsultationPetIds,
        ]);
    }

    // =========================================================================
    // 2. APPOINTMENTS
    // =========================================================================

    public function appointments(): void
    {
        $ctx = $this->requireUnit2ClinicalWorkspace(['vet', 'nurse', 'assistant']);
        \App\Services\BookingProposalService::reconcileExpiredProposals($this->db);
        $rawView = $this->get('view', 'list');
        $viewMode = in_array($rawView, ['list', 'calendar', 'walkins'], true) ? $rawView : 'list';
        $filters = [
            'view' => $viewMode,
            'status' => $this->get('status'),
            'range' => $this->get('range', 'upcoming'),
            'q' => $this->get('q'),
            'start' => $this->get('start'),
            'month' => $this->get('month'),
        ];

        $data = VeterinarianClinicalService::listAppointments($this->db, $ctx['employee_id'], !empty($ctx['is_super']) || !empty($ctx['is_assistant']), $filters);
        $data['view_mode'] = $viewMode;
        $walkInQueue = VetWalkInQueueService::listWaitingQueue($this->db);
        $openConsultationPetIds = !empty($ctx['is_assistant'])
            ? []
            : $this->loadOpenConsultationPetIds($data['appointments'] ?? []);

        $this->render('vetclinic_vet/appointments', [
            'title' => 'Appointments · ' . $ctx['workspace_label'],
            'vet' => $ctx,
            'filters' => $filters,
            'schedule' => $data,
            'walkInQueue' => $walkInQueue,
            'openConsultationPetIds' => $openConsultationPetIds,
        ]);
    }

    public function appointmentDetail(int $id): void
    {
        $ctx = $this->requireUnit2ClinicalWorkspace(['vet', 'nurse', 'assistant']);
        $res = VeterinarianClinicalService::getAppointmentDetail($this->db, $id, $ctx['employee_id'], !empty($ctx['is_super']) || !empty($ctx['is_assistant']));
        if (!$res['ok']) {
            if ($res['code'] === 403) {
                $this->forbidden((string)$res['error']);
            }
            $this->notFound();
        }
        $appt = $res['appointment'];
        if (!empty($ctx['is_assistant'])) {
            $appt['medical_records'] = [];
            $appt['records_by_pet'] = [];
        }
        $openConsultationPetIds = !empty($ctx['is_assistant'])
            ? []
            : $this->loadOpenConsultationPetIds([$appt]);

        $this->render('vetclinic_vet/appointment_detail', [
            'title' => "Appointment #$id · " . $ctx['workspace_label'],
            'vet' => $ctx,
            'appointment' => $appt,
            'openConsultationPetIds' => $openConsultationPetIds,
        ]);
    }

    public function updateAppointmentStatus(int $id): void
    {
        $ctx = $this->requireUnit2ClinicalWorkspace(['vet', 'nurse']);
        CSRF::check();

        $targetStatus = $this->post('status');
        if (!empty($ctx['is_nurse']) && empty($ctx['is_vet']) && !in_array($targetStatus, ['In Progress', 'Completed'], true)) {
            $this->forbidden('Veterinary Nurses can only transition scheduled appointments to In Progress or Completed (when Nurse Procedure finalized).');
        }
        $res = VeterinarianClinicalService::updateConsultationStatus(
            $this->db,
            $id,
            $targetStatus,
            $ctx['uid'],
            $ctx['employee_id'],
            false
        );

        if (!$res['ok']) {
            if ($res['code'] === 403) {
                $this->forbidden((string)$res['error']);
            }
            Session::flash('error', (string)($res['error'] ?? 'Could not update consultation status.'));
        } else {
            Session::flash('success', "Consultation #$id marked as $targetStatus.");
        }

        $back = $this->post('return_to');
        if ($back !== '' && str_starts_with($back, '/vetclinic/vet')) {
            $this->redirect($back);
        }
        $this->redirect('/vetclinic/vet/appointments/' . $id);
    }

    /**
     * Open Active Chart by Appointment ID lookup (primary entry point for Vet Assistants
     * to assist on an active assigned consultation or reopen an active walk-in intake).
     */
    public function openActiveChart(): void
    {
        $ctx = $this->requireUnit2ClinicalWorkspace(['vet', 'nurse', 'assistant']);
        CSRF::check();

        $returnTo = $this->post('return_to');
        if ($returnTo === '' || !str_starts_with($returnTo, '/vetclinic/vet')) {
            $returnTo = '/vetclinic/vet/overview';
        }

        $rawId = preg_replace('/[^0-9]/', '', $this->post('appointment_id')) ?? '';
        $apptId = $rawId !== '' ? (int)$rawId : 0;
        if ($apptId <= 0) {
            Session::flash('error', 'Enter a valid numeric Appointment ID to open an active chart.');
            $this->redirect($returnTo);
        }

        $aStmt = $this->db->prepare(
            "SELECT a.appointment_id, a.is_walk_in, st.status_name
             FROM appointment a
             JOIN appointment_status st ON st.appointment_status_id = a.appointment_status_id
             WHERE a.appointment_id = ? AND a.business_unit_id = ? AND a.appointment_type = 'medical'
             LIMIT 1"
        );
        $aStmt->execute([$apptId, self::UNIT_ID]);
        $appt = $aStmt->fetch();
        if (!$appt) {
            Session::flash('error', "Appointment #{$apptId} was not found in the Veterinary Clinic.");
            $this->redirect($returnTo);
        }

        $isWalkIn = (int)($appt['is_walk_in'] ?? 0) === 1;

        $mrStmt = $this->db->prepare(
            "SELECT medical_record_id, record_number, record_status, attending_employee_id
             FROM medical_record
             WHERE appointment_id = ? AND business_unit_id = ?
             ORDER BY (record_status IN ('IN_PROGRESS', 'AWAITING_TEST_RESULTS')) DESC, medical_record_id DESC"
        );
        $mrStmt->execute([$apptId, self::UNIT_ID]);
        $records = $mrStmt->fetchAll();

        if ($records === []) {
            Session::flash('error', "Appointment #{$apptId} does not have an active consultation yet. An attending Veterinarian or Vet Nurse must start it first.");
            $this->redirect($returnTo);
        }

        $openRecord = null;
        foreach ($records as $r) {
            if (in_array((string)$r['record_status'], ['IN_PROGRESS', 'AWAITING_TEST_RESULTS'], true)) {
                $openRecord = $r;
                break;
            }
        }

        if ($openRecord === null) {
            Session::flash('error', "Appointment #{$apptId} is finalized or closed and cannot be opened via Active Chart Lookup.");
            $this->redirect($returnTo);
        }

        $hasAttending = !empty($openRecord['attending_employee_id']);
        if (!$isWalkIn && !$hasAttending) {
            Session::flash('error', "Scheduled Appointment #{$apptId} has no attending Veterinarian or Vet Nurse assigned yet.");
            $this->redirect($returnTo);
        }
        if ($isWalkIn && !$hasAttending && (string)$openRecord['record_status'] !== 'IN_PROGRESS') {
            Session::flash('error', "Walk-in Appointment #{$apptId} is not in an active intake state.");
            $this->redirect($returnTo);
        }

        $this->redirect('/vet/clinical/consultations/' . (int)$openRecord['medical_record_id']);
    }

    // =========================================================================
    // 3. PATIENTS
    // =========================================================================

    public function patients(): void
    {
        $ctx = $this->requireUnit2ClinicalWorkspace(['vet', 'nurse', 'assistant']);
        $scope = $this->get('scope', 'clinic') === 'active_care' ? 'active_care' : 'clinic';
        $q = $this->get('q');
        $species = $this->get('species');

        $data = VeterinarianClinicalService::listPatients($this->db, $scope, $q, $species);

        $this->render('vetclinic_vet/patients', [
            'title' => 'Patients · ' . $ctx['workspace_label'],
            'vet' => $ctx,
            'scope' => $scope,
            'q' => $q,
            'speciesFilter' => $species,
            'directory' => $data,
        ]);
    }

    public function searchPatients(): void
    {
        $this->requireUnit2ClinicalWorkspace(['vet', 'nurse', 'assistant']);
        $q = $this->get('q');
        $rows = VeterinarianClinicalService::searchPatients($this->db, $q, 25);
        $this->json(['ok' => true, 'patients' => $rows]);
    }

    public function patientDetail(int $id): void
    {
        $ctx = $this->requireUnit2ClinicalWorkspace(['vet', 'nurse', 'assistant']);
        $profile = VeterinarianClinicalService::getPatientProfile($this->db, $id);
        if (!$profile) {
            $this->notFound();
        }

        // Vet Assistants receive demographics-only patient profiles (zero historical charts/labs/Rx)
        if (!empty($ctx['is_assistant'])) {
            $profile['medical_records'] = [];
            $profile['appointments'] = [];
            $profile['diagnostics'] = [];
            $profile['prescriptions'] = [];
            $profile['latest_vitals'] = null;
        }

        $this->render('vetclinic_vet/patient_detail', [
            'title' => $profile['pet']['pet_name'] . ' · Patient Profile',
            'vet' => $ctx,
            'profile' => $profile,
        ]);
    }

    // =========================================================================
    // 4. MEDICAL RECORDS
    // =========================================================================

    public function medicalRecords(): void
    {
        $ctx = $this->requireUnit2ClinicalWorkspace(['vet', 'nurse']);
        $filters = [
            'status' => $this->get('status'),
            'q' => $this->get('q'),
            'pet_id' => $this->get('pet_id'),
            'date_from' => $this->get('date_from'),
            'date_to' => $this->get('date_to'),
            'mine' => $this->get('mine') === '1',
        ];
        $data = VeterinarianClinicalService::listMedicalRecords($this->db, $filters, $ctx['employee_id']);

        $this->render('vetclinic_vet/medical_records', [
            'title' => 'Medical Records · ' . $ctx['workspace_label'],
            'vet' => $ctx,
            'filters' => $filters,
            'records' => $data['records'],
            'counts' => $data['counts'],
        ]);
    }

    public function newMedicalRecord(): void
    {
        $this->requireUnit2ClinicalWorkspace(['vet', 'nurse']);

        $params = [];
        $appointmentId = (int)$this->get('appointment_id', '0');
        $petId = (int)$this->get('pet_id', '0');
        if ($appointmentId > 0) {
            $params['appointment_id'] = $appointmentId;
        }
        if ($petId > 0) {
            $params['pet_id'] = $petId;
        }

        $target = '/vet/clinical/check-in' . ($params !== [] ? '?' . http_build_query($params) : '');
        $this->redirect($target);
    }

    private function respondRetiredSoapEndpoint(): never
    {
        $msg = 'The legacy SOAP medical record form has been retired. Please use the 6-section clinical workflow at /vet/clinical/check-in.';
        $accept = strtolower((string)($_SERVER['HTTP_ACCEPT'] ?? ''));
        if ($this->isAsyncJsonRequest() || str_contains($accept, 'application/json')) {
            $this->respondJsonPayload([
                'ok' => false,
                'code' => 410,
                'error' => $msg,
                'redirect_url' => '/vet/clinical/check-in',
            ], 410);
        }
        http_response_code(410);
        $this->render('errors/error', [
            'title' => '410 Gone · Legacy Form Retired',
            'code' => 410,
            'message' => $msg,
        ]);
        exit;
    }

    public function createMedicalRecord(): void
    {
        $this->requireVeterinarianClinicalWriter();
        CSRF::check();
        $this->respondRetiredSoapEndpoint();
    }

    public function medicalRecordDetail(int $id): void
    {
        $this->requireUnit2ClinicalWorkspace(['vet', 'nurse']);
        $this->redirect('/vet/clinical/consultations/' . $id);
    }

    public function saveMedicalRecord(int $id): void
    {
        $this->requireVeterinarianClinicalWriter();
        CSRF::check();
        $this->respondRetiredSoapEndpoint();
    }

    public function finalizeMedicalRecord(int $id): void
    {
        $this->requireVeterinarianClinicalWriter();
        CSRF::check();
        $this->respondRetiredSoapEndpoint();
    }

    public function reviseMedicalRecord(int $id): void
    {
        $this->requireVeterinarianClinicalWriter();
        CSRF::check();
        $this->respondRetiredSoapEndpoint();
    }

    // =========================================================================
    // 5. DIAGNOSTICS & TREATMENTS
    // =========================================================================

    public function diagnostics(): void
    {
        $ctx = $this->requireUnit2ClinicalWorkspace(['vet', 'nurse']);
        $filters = [
            'status' => $this->get('status', 'PENDING_ALL'),
            'category' => $this->get('category'),
            'abnormal' => $this->get('abnormal') === '1',
            'q' => $this->get('q'),
        ];

        $data = VeterinarianClinicalService::listDiagnostics($this->db, $filters);
        $activeRecords = VeterinarianClinicalService::listActiveRecordsForSelection($this->db, 60);

        $this->render('vetclinic_vet/diagnostics', [
            'title' => 'Diagnostic Results · ' . $ctx['workspace_label'],
            'vet' => $ctx,
            'filters' => $filters,
            'diagnostics' => $data['diagnostics'],
            'counts' => $data['counts'],
            'activeRecords' => $activeRecords,
        ]);
    }

    public function orderDiagnostic(int $id): void
    {
        $ctx = $this->requireVeterinarianClinicalWriter();
        CSRF::check();

        $targetRecordId = $id > 0 ? $id : (int)$this->post('medical_record_id');
        $res = VeterinarianClinicalService::orderDiagnosticTest($this->db, $targetRecordId, $_POST, $ctx['uid'], $ctx['employee_id']);
        if (!$res['ok']) {
            if (($res['code'] ?? 422) === 403) {
                $this->forbidden((string)($res['error'] ?? 'Unauthorized clinical action.'));
            }
            Session::flash('error', (string)($res['error'] ?? 'Could not order diagnostic test.'));
        } else {
            Session::flash('success', 'Diagnostic test ordered and linked to the medical record.');
        }

        $returnTo = $this->post('return_to');
        if ($returnTo !== '' && str_starts_with($returnTo, '/vetclinic/vet')) {
            $this->redirect($returnTo);
        }
        $this->redirect('/vet/clinical/consultations/' . $targetRecordId);
    }

    public function saveDiagnosticResult(int $id): void
    {
        $ctx = $this->requireVeterinarianClinicalWriter();
        CSRF::check();

        $res = VeterinarianClinicalService::recordDiagnosticResult($this->db, $id, $_POST, $ctx['uid'], $ctx['employee_id']);
        if (!$res['ok']) {
            if (($res['code'] ?? 422) === 403) {
                $this->forbidden((string)($res['error'] ?? 'Unauthorized clinical action.'));
            }
            Session::flash('error', (string)($res['error'] ?? 'Could not save diagnostic result.'));
        } else {
            Session::flash('success', 'Diagnostic result saved and reviewed.');
        }

        $returnTo = $this->post('return_to');
        if ($returnTo !== '' && str_starts_with($returnTo, '/vetclinic/vet')) {
            $this->redirect($returnTo);
        }
        if (!empty($res['medical_record_id'])) {
            $this->redirect('/vet/clinical/consultations/' . (int)$res['medical_record_id']);
        }
        $this->redirect('/vetclinic/vet/diagnostics');
    }

    public function addTreatment(int $id): void
    {
        $ctx = $this->requireVeterinarianClinicalWriter();
        CSRF::check();

        $res = VeterinarianClinicalService::addTreatment($this->db, $id, $_POST, $ctx['uid'], $ctx['employee_id']);
        if (!$res['ok']) {
            if (($res['code'] ?? 422) === 403) {
                $this->forbidden((string)($res['error'] ?? 'Unauthorized clinical action.'));
            }
            Session::flash('error', (string)($res['error'] ?? 'Could not record treatment.'));
        } else {
            Session::flash('success', 'Clinical treatment recorded on the chart.');
        }

        $this->redirect('/vet/clinical/consultations/' . $id);
    }

    // =========================================================================
    // 6. PRESCRIPTIONS
    // =========================================================================

    public function prescriptions(): void
    {
        $ctx = $this->requireVeterinarian();
        $filters = [
            'status' => $this->get('status', 'ACTIVE'),
            'q' => $this->get('q'),
            'pet_id' => $this->get('pet_id'),
        ];
        $data = VeterinarianClinicalService::listPrescriptions($this->db, $filters);
        $activeRecords = VeterinarianClinicalService::listActiveRecordsForSelection($this->db, 60);

        $this->render('vetclinic_vet/prescriptions', [
            'title' => 'Prescriptions · Veterinarian Workspace',
            'vet' => $ctx,
            'filters' => $filters,
            'prescriptions' => $data['prescriptions'],
            'counts' => $data['counts'],
            'activeRecords' => $activeRecords,
        ]);
    }

    public function issuePrescription(int $id): void
    {
        $ctx = $this->requireVeterinarianClinicalWriter();
        CSRF::check();

        $targetRecordId = $id > 0 ? $id : (int)$this->post('medical_record_id');
        $res = VeterinarianClinicalService::issuePrescription($this->db, $targetRecordId, $_POST, $ctx['uid'], $ctx['employee_id']);
        if (!$res['ok']) {
            if (($res['code'] ?? 422) === 403) {
                $this->forbidden((string)(reset($res['errors']) ?: 'Unauthorized clinical action.'));
            }
            $firstErr = is_array($res['errors'] ?? null) ? (string)reset($res['errors']) : 'Could not issue prescription.';
            Session::flash('error', $firstErr);
        } else {
            Session::flash('success', "Prescription {$res['prescription_number']} issued.");
        }

        $returnTo = $this->post('return_to');
        if ($returnTo !== '' && str_starts_with($returnTo, '/vetclinic/vet')) {
            $this->redirect($returnTo);
        }
        $this->redirect('/vet/clinical/consultations/' . $targetRecordId);
    }

    public function updatePrescriptionStatus(int $id): void
    {
        $ctx = $this->requireVeterinarianClinicalWriter();
        CSRF::check();

        $status = $this->post('rx_status');
        $reason = $this->post('status_reason');
        $res = VeterinarianClinicalService::updatePrescriptionStatus($this->db, $id, $status, $reason, $ctx['uid'], $ctx['employee_id']);
        if (!$res['ok'] && ($res['code'] ?? 422) === 403) {
            $this->forbidden((string)($res['error'] ?? 'Unauthorized clinical action.'));
        }
        if (!$res['ok']) {
            Session::flash('error', (string)($res['error'] ?? 'Could not update prescription status.'));
        } else {
            $label = VeterinarianClinicalService::statusLabel($status);
            Session::flash('success', "Prescription marked as $label.");
        }

        $returnTo = $this->post('return_to');
        if ($returnTo !== '' && str_starts_with($returnTo, '/vetclinic/vet')) {
            $this->redirect($returnTo);
        }
        if (!empty($res['medical_record_id'])) {
            $this->redirect('/vet/clinical/consultations/' . (int)$res['medical_record_id']);
        }
        $this->redirect('/vetclinic/vet/prescriptions');
    }

    // =========================================================================
    // 7. EMPLOYEES DIRECTORY (VETERINARIAN WORKSPACE)
    // =========================================================================

    public function employees(): void
    {
        $ctx = $this->requireUnit2ClinicalWorkspace(['vet']);

        $q = $this->get('q');
        $wsFilter = $this->get('work_status');

        $sql = "SELECT e.employee_id, e.first_name, e.last_name, e.position, e.phone, e.employee_status,
                       ua.email, ua.account_status,
                       COALESCE(ews.work_status, 'Free') AS work_status,
                       (SELECT COUNT(DISTINCT ap.appointment_id)
                        FROM performed_service ps
                        JOIN appointment_pet ap ON ap.appointment_pet_id = ps.appointment_pet_id
                        JOIN appointment a ON a.appointment_id = ap.appointment_id
                        WHERE ps.performer_employee_id = e.employee_id
                          AND a.preferred_date = CURDATE()
                          AND a.appointment_status_id NOT IN (4, 5)) AS today_assignments
                FROM employee e
                JOIN user_account ua ON ua.user_account_id = e.user_account_id
                LEFT JOIN employee_work_status ews ON ews.employee_id = e.employee_id
                WHERE e.business_unit_id = ?
                  AND ua.is_super_admin = 0";

        $params = [self::UNIT_ID];

        if ($q !== '') {
            $sql .= " AND (e.first_name LIKE ? OR e.last_name LIKE ? OR CONCAT(e.first_name, ' ', e.last_name) LIKE ? OR ua.email LIKE ?)";
            $like = '%' . $q . '%';
            array_push($params, $like, $like, $like, $like);
        }

        if ($wsFilter !== '') {
            $sql .= " AND COALESCE(ews.work_status, 'Free') = ?";
            $params[] = $wsFilter;
        }

        $sql .= " ORDER BY CASE WHEN COALESCE(ews.work_status, 'Free') = 'On Duty' THEN 1 ELSE 2 END, e.employee_id ASC";

        $stmt = $this->db->prepare($sql);
        $stmt->execute($params);
        $employees = $stmt->fetchAll();

        $this->render('vetclinic_vet/employees', [
            'title' => 'Employees · ' . $ctx['workspace_label'],
            'vet' => $ctx,
            'unitName' => 'Veterinary Clinic',
            'employees' => $employees,
            'searchQuery' => $q,
            'workStatusFilter' => $wsFilter,
        ]);
    }
}
