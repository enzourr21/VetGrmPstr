<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\Controller;
use App\Core\CSRF;
use App\Core\Session;
use App\Services\VeterinarianClinicalService;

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
     * Strict server-side Veterinarian Workspace guard.
     *
     * @return array{uid:int, employee_id:?int, unit_id:int, is_super:bool, vet_name:string, vet_title:string}
     */
    private function requireVeterinarian(): array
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
            $this->forbidden('An email-authenticated Veterinarian employee session is required.');
        }

        $uid = (int)$userId;
        $this->requireInvitationAcceptedForSession(
            $uid,
            'Your employee account must complete invitation activation before accessing the Veterinarian Workspace.'
        );

        // Verify active account
        $acctStmt = $this->db->prepare("SELECT account_status FROM user_account WHERE user_account_id = ? LIMIT 1");
        $acctStmt->execute([$uid]);
        if ((string)$acctStmt->fetchColumn() !== 'active') {
            $this->forbidden('Your account is not active.');
        }

        $isSuper = $this->isSuperAdmin();

        // Fetch Veterinary Clinic active employee record (if any)
        $empStmt = $this->db->prepare(
            "SELECT employee_id, first_name, last_name, position, business_unit_id, employee_status
             FROM employee
             WHERE user_account_id = ? AND business_unit_id = ? AND employee_status = 'active'
             LIMIT 1"
        );
        $empStmt->execute([$uid, self::UNIT_ID]);
        $emp = $empStmt->fetch();
        $empId = $emp ? (int)$emp['employee_id'] : null;

        // Check actual Veterinary Clinic veterinarian clinical authority (independent of is_super_admin)
        $hasVetClinicalAuth = false;
        if ($emp) {
            // Enforce BOTH veterinarian role AND clinical.records.manage permission strictly in Unit 2.
            // Lead Vet and Associate Vet titles are treated 100% identically — never branching on position.
            // Vet Nurse (clinical.records.view only), Vet Assistant (appointment.view only), and Receptionist are denied.
            $authStmt = $this->db->prepare(
                "SELECT 1
                 FROM account_role ar
                 JOIN role r ON r.role_id = ar.role_id
                 JOIN role_permission rp ON rp.role_id = r.role_id
                 JOIN permission p ON p.permission_id = rp.permission_id
                 WHERE ar.user_account_id = ?
                   AND ar.business_unit_id = ?
                   AND r.role_name IN ('VETERINARIAN_WORKSPACE', 'VETERINARIAN')
                   AND p.permission_code = 'clinical.records.manage'
                 LIMIT 1"
            );
            $authStmt->execute([$uid, self::UNIT_ID]);
            $hasVetClinicalAuth = (bool)$authStmt->fetchColumn();
        }

        if (!$hasVetClinicalAuth && !$isSuper) {
            $this->forbidden('Veterinarian clinical authorization in the Veterinary Clinic is required to access this workspace.');
        }

        // System Administrators have full unrestricted clinical access across all workspaces.
        $isOversight = false;
        if ($hasVetClinicalAuth && $emp) {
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
            $vetTitle = 'System Administrator';
            $empId = !empty($adminRow['employee_id']) ? (int)$adminRow['employee_id'] : null;
        }

        return [
            'uid' => $uid,
            'employee_id' => $empId,
            'unit_id' => self::UNIT_ID,
            'is_super' => $isSuper,
            'is_oversight' => $isOversight,
            'can_write_clinical' => ($hasVetClinicalAuth || $isSuper),
            'vet_name' => $vetName,
            'vet_title' => $vetTitle,
        ];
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

    // =========================================================================
    // 1. OVERVIEW
    // =========================================================================

    public function overview(): void
    {
        $ctx = $this->requireVeterinarian();
        $data = VeterinarianClinicalService::getOverviewData($this->db, $ctx['employee_id'], !empty($ctx['is_oversight']));

        $this->render('vetclinic_vet/overview', [
            'title' => 'Overview · Veterinarian Workspace',
            'vet' => $ctx,
            'overview' => $data,
        ]);
    }

    // =========================================================================
    // 2. APPOINTMENTS
    // =========================================================================

    public function appointments(): void
    {
        $ctx = $this->requireVeterinarian();
        $filters = [
            'view' => $this->get('view', 'list'),
            'status' => $this->get('status'),
            'range' => $this->get('range', 'upcoming'),
            'q' => $this->get('q'),
            'start' => $this->get('start'),
        ];

        $data = VeterinarianClinicalService::listAppointments($this->db, $ctx['employee_id'], !empty($ctx['is_oversight']), $filters);

        $this->render('vetclinic_vet/appointments', [
            'title' => 'Appointments · Veterinarian Workspace',
            'vet' => $ctx,
            'filters' => $filters,
            'schedule' => $data,
        ]);
    }

    public function appointmentDetail(int $id): void
    {
        $ctx = $this->requireVeterinarian();
        $res = VeterinarianClinicalService::getAppointmentDetail($this->db, $id, $ctx['employee_id'], !empty($ctx['is_oversight']));
        if (!$res['ok']) {
            if ($res['code'] === 403) {
                $this->forbidden((string)$res['error']);
            }
            $this->notFound();
        }

        $this->render('vetclinic_vet/appointment_detail', [
            'title' => "Appointment #$id · Veterinarian Workspace",
            'vet' => $ctx,
            'appointment' => $res['appointment'],
        ]);
    }

    public function updateAppointmentStatus(int $id): void
    {
        $ctx = $this->requireVeterinarianClinicalWriter();
        CSRF::check();

        $targetStatus = $this->post('status');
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

    // =========================================================================
    // 3. PATIENTS
    // =========================================================================

    public function patients(): void
    {
        $ctx = $this->requireVeterinarian();
        $scope = $this->get('scope', 'clinic') === 'active_care' ? 'active_care' : 'clinic';
        $q = $this->get('q');
        $species = $this->get('species');

        $data = VeterinarianClinicalService::listPatients($this->db, $scope, $q, $species);

        $this->render('vetclinic_vet/patients', [
            'title' => 'Patients · Veterinarian Workspace',
            'vet' => $ctx,
            'scope' => $scope,
            'q' => $q,
            'speciesFilter' => $species,
            'directory' => $data,
        ]);
    }

    public function searchPatients(): void
    {
        $this->requireVeterinarian();
        $q = $this->get('q');
        $rows = VeterinarianClinicalService::searchPatients($this->db, $q, 25);
        $this->json(['ok' => true, 'patients' => $rows]);
    }

    public function patientDetail(int $id): void
    {
        $ctx = $this->requireVeterinarian();
        $profile = VeterinarianClinicalService::getPatientProfile($this->db, $id);
        if (!$profile) {
            $this->notFound();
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
        $ctx = $this->requireVeterinarian();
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
            'title' => 'Medical Records · Veterinarian Workspace',
            'vet' => $ctx,
            'filters' => $filters,
            'records' => $data['records'],
            'counts' => $data['counts'],
        ]);
    }

    public function newMedicalRecord(): void
    {
        $ctx = $this->requireVeterinarianClinicalWriter();
        $petId = (int)$this->get('pet_id', '0');
        $appointmentId = (int)$this->get('appointment_id', '0');

        $selectedPet = null;
        if ($petId > 0) {
            $profile = VeterinarianClinicalService::getPatientProfile($this->db, $petId);
            if (!$profile) {
                $this->notFound();
            }
            $selectedPet = $profile['pet'];
        }

        $linkedAppt = null;
        if ($appointmentId > 0) {
            $aRes = VeterinarianClinicalService::getAppointmentDetail($this->db, $appointmentId, $ctx['employee_id'], false);
            if (!$aRes['ok']) {
                if ($aRes['code'] === 403) {
                    $this->forbidden((string)$aRes['error']);
                }
                $this->notFound();
            }
            $linkedAppt = $aRes['appointment'];
            if (!$selectedPet && !empty($linkedAppt['pets'][0]['pet_id'])) {
                $pProf = VeterinarianClinicalService::getPatientProfile($this->db, (int)$linkedAppt['pets'][0]['pet_id']);
                $selectedPet = $pProf ? $pProf['pet'] : null;
            }
        }

        $patients = VeterinarianClinicalService::searchPatients($this->db, '', 50);

        $this->render('vetclinic_vet/medical_record_new', [
            'title' => 'New Medical Record · Veterinarian Workspace',
            'vet' => $ctx,
            'selectedPet' => $selectedPet,
            'linkedAppointment' => $linkedAppt,
            'patients' => $patients,
            'old' => [],
            'errors' => [],
        ]);
    }

    public function createMedicalRecord(): void
    {
        $ctx = $this->requireVeterinarianClinicalWriter();
        CSRF::check();

        $res = VeterinarianClinicalService::createMedicalRecord($this->db, $_POST, $ctx['uid'], $ctx['employee_id']);
        if (!$res['ok']) {
            if (($res['code'] ?? 422) === 403) {
                $firstErr = is_array($res['errors'] ?? null) ? (string)reset($res['errors']) : 'You are not authorized to create this medical record.';
                $this->forbidden($firstErr);
            }
            http_response_code(422);
            $petId = (int)($_POST['pet_id'] ?? 0);
            $selectedPet = null;
            if ($petId > 0) {
                $p = VeterinarianClinicalService::getPatientProfile($this->db, $petId);
                $selectedPet = $p ? $p['pet'] : null;
            }
            $linkedAppt = null;
            $apptId = (int)($_POST['appointment_id'] ?? 0);
            if ($apptId > 0) {
                $aRes = VeterinarianClinicalService::getAppointmentDetail($this->db, $apptId, $ctx['employee_id'], false);
                if ($aRes['ok']) {
                    $linkedAppt = $aRes['appointment'];
                }
            }
            $firstErr = reset($res['errors']) ?: 'Please check the clinical fields and try again.';
            Session::flash('error', (string)$firstErr);
            $this->render('vetclinic_vet/medical_record_new', [
                'title' => 'New Medical Record · Veterinarian Workspace',
                'vet' => $ctx,
                'selectedPet' => $selectedPet,
                'linkedAppointment' => $linkedAppt,
                'patients' => VeterinarianClinicalService::searchPatients($this->db, '', 50),
                'old' => $_POST,
                'errors' => $res['errors'],
            ]);
            return;
        }

        Session::flash('success', "Medical record {$res['record_number']} created.");
        $this->redirect('/vetclinic/vet/medical-records/' . (int)$res['medical_record_id']);
    }

    public function medicalRecordDetail(int $id): void
    {
        $ctx = $this->requireVeterinarian();
        $detail = VeterinarianClinicalService::getMedicalRecordDetail($this->db, $id);
        if (!$detail) {
            $this->notFound();
        }

        $formErrors = Session::get('_vet_form_errors', []);
        Session::forget('_vet_form_errors');
        $formOld = Session::get('_vet_form_old', []);
        Session::forget('_vet_form_old');
        $openRevision = !empty(Session::get('_vet_open_revision'));
        Session::forget('_vet_open_revision');

        $this->render('vetclinic_vet/medical_record_editor', [
            'title' => $detail['record']['record_number'] . ' · ' . $detail['record']['pet_name'],
            'vet' => $ctx,
            'detail' => $detail,
            'errors' => is_array($formErrors) ? $formErrors : [],
            'old' => is_array($formOld) ? $formOld : [],
            'openRevision' => $openRevision,
        ]);
    }

    public function saveMedicalRecord(int $id): void
    {
        $ctx = $this->requireVeterinarianClinicalWriter();
        CSRF::check();
        $this->redirectIfModernConsultation($id);

        $res = VeterinarianClinicalService::saveDraft($this->db, $id, $_POST, $ctx['uid'], $ctx['employee_id']);
        if (!$res['ok']) {
            if (($res['code'] ?? 422) === 403) {
                $this->forbidden((string)(reset($res['errors']) ?: 'Unauthorized clinical action.'));
            }
            Session::set('_vet_form_errors', $res['errors'] ?? []);
            Session::set('_vet_form_old', $_POST);
            $firstErr = is_array($res['errors'] ?? null) ? (string)reset($res['errors']) : 'Unable to save medical record.';
            Session::flash('error', $firstErr);
            $this->redirect('/vetclinic/vet/medical-records/' . $id);
        }

        $stLabel = VeterinarianClinicalService::statusLabel((string)$res['status']);
        Session::flash('success', "Clinical chart saved ($stLabel).");
        $this->redirect('/vetclinic/vet/medical-records/' . $id);
    }

    private function redirectIfModernConsultation(int $recordId): void
    {
        $s = $this->db->prepare("SELECT 1 FROM clinical_encounter WHERE medical_record_id = ? AND business_unit_id = ? LIMIT 1");
        $s->execute([$recordId, self::UNIT_ID]);
        if ($s->fetchColumn() !== false) {
            Session::flash('info', 'This consultation uses the 6-section clinical workflow.');
            $this->redirect('/vet/clinical/consultations/' . $recordId);
        }
    }

    public function finalizeMedicalRecord(int $id): void
    {
        $ctx = $this->requireVeterinarianClinicalWriter();
        CSRF::check();
        $this->redirectIfModernConsultation($id);

        $res = VeterinarianClinicalService::finalizeRecord($this->db, $id, $_POST, $ctx['uid'], $ctx['employee_id']);
        if (!$res['ok']) {
            if (($res['code'] ?? 422) === 403) {
                $this->forbidden((string)(reset($res['errors']) ?: 'Unauthorized clinical action.'));
            }
            Session::set('_vet_form_errors', $res['errors'] ?? []);
            Session::set('_vet_form_old', $_POST);
            $firstErr = is_array($res['errors'] ?? null) ? (string)reset($res['errors']) : 'Unable to finalize medical record.';
            Session::flash('error', $firstErr);
            $this->redirect('/vetclinic/vet/medical-records/' . $id);
        }

        Session::flash('success', 'Medical record finalized and signed. Original clinical snapshot preserved in revision history.');
        $this->redirect('/vetclinic/vet/medical-records/' . $id);
    }

    public function reviseMedicalRecord(int $id): void
    {
        $ctx = $this->requireVeterinarianClinicalWriter();
        CSRF::check();

        $reason = $this->post('revision_reason');
        $res = VeterinarianClinicalService::reviseFinalizedRecord($this->db, $id, $_POST, $reason, $ctx['uid'], $ctx['employee_id']);
        if (!$res['ok']) {
            if (($res['code'] ?? 422) === 403) {
                $this->forbidden((string)(reset($res['errors']) ?: 'Unauthorized clinical action.'));
            }
            Session::set('_vet_form_errors', $res['errors'] ?? []);
            Session::set('_vet_form_old', $_POST);
            Session::set('_vet_open_revision', true);
            $firstErr = is_array($res['errors'] ?? null) ? (string)reset($res['errors']) : 'Unable to record revision.';
            Session::flash('error', $firstErr);
            $this->redirect('/vetclinic/vet/medical-records/' . $id . '#revision-panel');
        }

        Session::flash('success', 'Authorized revision #' . (int)$res['revision_number'] . ' recorded. Original finalized snapshot preserved.');
        $this->redirect('/vetclinic/vet/medical-records/' . $id);
    }

    // =========================================================================
    // 5. DIAGNOSTICS & TREATMENTS
    // =========================================================================

    public function diagnostics(): void
    {
        $ctx = $this->requireVeterinarian();
        $filters = [
            'status' => $this->get('status', 'PENDING_ALL'),
            'category' => $this->get('category'),
            'abnormal' => $this->get('abnormal') === '1',
            'q' => $this->get('q'),
        ];

        $data = VeterinarianClinicalService::listDiagnostics($this->db, $filters);
        $activeRecords = VeterinarianClinicalService::listActiveRecordsForSelection($this->db, 60);

        $this->render('vetclinic_vet/diagnostics', [
            'title' => 'Diagnostic Results · Veterinarian Workspace',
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
        $this->redirect('/vetclinic/vet/medical-records/' . $targetRecordId . '#diagnostics-section');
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
            $this->redirect('/vetclinic/vet/medical-records/' . (int)$res['medical_record_id'] . '#diagnostics-section');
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

        $this->redirect('/vetclinic/vet/medical-records/' . $id . '#treatments-section');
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
        $this->redirect('/vetclinic/vet/medical-records/' . $targetRecordId . '#prescriptions-section');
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
            $this->redirect('/vetclinic/vet/medical-records/' . (int)$res['medical_record_id'] . '#prescriptions-section');
        }
        $this->redirect('/vetclinic/vet/prescriptions');
    }
}
