<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\Controller;
use App\Core\CSRF;
use App\Core\Pagination;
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
        $activeIface = (string)Session::get('active_workspace_interface', '');
        if ($isSuper) {
            if ($activeIface === 'vetclinic-vet-assistant') {
                $roleTier = 'assistant';
            } elseif ($activeIface === 'vetclinic-vet-nurse') {
                $roleTier = 'nurse';
            } else {
                $roleTier = 'vet';
            }
        } elseif ($activeIface === 'vetclinic-vet-assistant' && $hasAssistantRole) {
            $roleTier = 'assistant';
        } elseif ($activeIface === 'vetclinic-vet-nurse' && $hasNurseRole) {
            $roleTier = 'nurse';
        } elseif (($activeIface === 'vetclinic-lead-vet' || $activeIface === 'vetclinic-associate-vet') && $hasVetRole) {
            $roleTier = 'vet';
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
        $isAssistant = !empty($ctx['is_assistant']);
        $isSuperEffective = !empty($ctx['is_super']) && !$isAssistant;
        $data = VeterinarianClinicalService::getOverviewData($this->db, $ctx['employee_id'], $isSuperEffective, $isAssistant);
        $walkInQueue = VetWalkInQueueService::listWaitingQueue($this->db);
        $openConsultationPetIds = $isAssistant
            ? []
            : $this->loadOpenConsultationPetIds($data['today_appointments'] ?? []);

        if ($isAssistant) {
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
        $isAssistant = !empty($ctx['is_assistant']);
        $isSuperEffective = !empty($ctx['is_super']) && !$isAssistant;
        $rawView = $this->get('view', 'list');
        // Vet Assistants cannot access the Week Calendar (even via ?view=calendar or ?view=week)
        $allowedViews = $isAssistant ? ['list', 'walkins'] : ['list', 'calendar', 'walkins'];
        $viewMode = in_array($rawView, $allowedViews, true) ? $rawView : 'list';
        $filters = [
            'view' => $viewMode,
            'status' => $this->get('status'),
            'range' => $this->get('range', $isAssistant ? 'all' : 'upcoming'),
            'q' => $this->get('q'),
            'start' => $this->get('start'),
            'month' => $this->get('month'),
        ];

        $assistantUserId = $isAssistant ? (int)$ctx['uid'] : null;
        $data = VeterinarianClinicalService::listAppointments($this->db, $ctx['employee_id'], $isSuperEffective, $filters, $isAssistant, $assistantUserId);
        $data['view_mode'] = $viewMode;
        $walkInQueue = VetWalkInQueueService::listWaitingQueue($this->db);
        $openConsultationPetIds = $isAssistant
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

    public function appointmentModalData(int $id): void
    {
        $ctx = $this->requireUnit2ClinicalWorkspace(['vet', 'nurse', 'assistant']);
        $isAssistant = !empty($ctx['is_assistant']) && empty($ctx['is_vet']) && empty($ctx['is_nurse']);
        $isSuperEffective = !empty($ctx['is_super']) && !$isAssistant;
        $isVet = !empty($ctx['is_vet']);
        $isNurse = !empty($ctx['is_nurse']);
        $myEmpId = (int)($ctx['employee_id'] ?? 0);

        $res = VeterinarianClinicalService::getAppointmentDetail(
            $this->db,
            $id,
            $ctx['employee_id'],
            $isSuperEffective,
            $isAssistant
        );
        if (!$res['ok']) {
            $code = (int)($res['code'] ?? 404);
            $this->respondJsonPayload(['ok' => false, 'error' => (string)($res['error'] ?? 'Appointment not found.')], $code);
        }

        $a = $res['appointment'];
        $st = (string)$a['status_name'];
        $stSlug = strtolower(str_replace(' ', '-', $st));
        $canStartStatus = in_array($st, ['Checked-In', 'In Progress'], true);
        $isWalkIn = !empty($a['is_walk_in']);
        $isUnassignedWalkIn = ($isWalkIn && empty($a['walk_in_claimed_at']));
        $recordsByPet = $a['records_by_pet'] ?? [];

        $patientsOut = [];
        foreach (($a['pets'] ?? []) as $p) {
            $pid = (int)$p['pet_id'];
            $existingMr = $isAssistant ? null : ($recordsByPet[$pid] ?? null);
            $existingOut = null;
            if ($existingMr) {
                $mrAttId = (int)($existingMr['attending_employee_id'] ?? 0);
                $isColleague = ($mrAttId > 0 && $myEmpId > 0 && $mrAttId !== $myEmpId);
                $existingVisitId = (int)($existingMr['visit_id'] ?? $existingMr['encounter_id'] ?? 0);
                $existingOut = [
                    'medical_record_id' => (int)$existingMr['medical_record_id'],
                    'visit_id' => $existingVisitId,
                    'visit_number' => (int)($existingMr['visit_number'] ?? 1),
                    'record_number' => (string)$existingMr['record_number'],
                    'status_label' => VeterinarianClinicalService::statusLabel((string)$existingMr['record_status'], $existingMr['finalization_type'] ?? null),
                    'is_colleague' => $isColleague,
                    'url' => '/vet/clinical/consultations/' . (int)$existingMr['medical_record_id'] . ($existingVisitId > 0 ? '?visit_id=' . $existingVisitId : ''),
                ];
            }

            $activeOpenVisit = \App\Services\VetClinicalWorkflowService::getActiveOpenVisitForPatient($this->db, $pid);
            $hasBlockingOpenVisit = ($activeOpenVisit !== null && (int)($activeOpenVisit['appointment_id'] ?? 0) !== $id);

            // Role-appropriate primary action (strict Pass 2 + Single-Open-Visit invariant)
            $action = null;
            if ($isAssistant) {
                if (!empty($recordsByPet[$pid]['medical_record_id']) && in_array((string)($recordsByPet[$pid]['record_status'] ?? ''), ['IN_PROGRESS', 'AWAITING_TEST_RESULTS'], true)) {
                    $vId = (int)($recordsByPet[$pid]['visit_id'] ?? $recordsByPet[$pid]['encounter_id'] ?? 0);
                    $action = [
                        'type' => 'link',
                        'label' => 'Open Active Chart',
                        'url' => '/vet/clinical/consultations/' . (int)$recordsByPet[$pid]['medical_record_id'] . ($vId > 0 ? '?visit_id=' . $vId : ''),
                    ];
                } elseif ($isUnassignedWalkIn && $st === 'In Progress') {
                    if ($hasBlockingOpenVisit) {
                        $action = [
                            'type' => 'blocked_open_visit',
                            'label' => 'Active Visit Open',
                            'message' => 'This patient already has an open clinical visit. Close or finalize the active visit before starting a new intake.',
                            'open_visit' => null,
                        ];
                    } else {
                        $action = [
                            'type' => 'post',
                            'label' => 'Start Intake',
                            'url' => '/vet/clinical/walk-ins/' . $id . '/start-intake',
                        ];
                    }
                }
            } else {
                if ($isUnassignedWalkIn) {
                    if ($hasBlockingOpenVisit) {
                        $ovStatus = (string)$activeOpenVisit['visit_status'] === 'AWAITING_TEST_RESULTS' ? 'Awaiting Lab Results' : 'In Progress';
                        $action = [
                            'type' => 'blocked_open_visit',
                            'label' => 'Open Active Visit',
                            'message' => "Cannot start a new visit while {$activeOpenVisit['record_number']} · Visit {$activeOpenVisit['visit_number']} ({$ovStatus}) is still open. Open the active visit to finalize it — or use Close as Incomplete for an unrelated emergency.",
                            'open_visit' => $activeOpenVisit,
                        ];
                    } else {
                        $action = [
                            'type' => 'claim_walkin_modal_step2',
                            'label' => 'Claim Attending Clinician',
                            'url' => '/vet/clinical/walk-ins/' . $id . '/claim',
                        ];
                    }
                } elseif ($existingOut !== null) {
                    $action = [
                        'type' => 'link',
                        'label' => ($canStartStatus && $existingOut['is_colleague']) ? 'Join' : ('Open ' . $existingOut['record_number'] . ' · Visit ' . $existingOut['visit_number']),
                        'url' => $existingOut['url'],
                    ];
                } elseif ($canStartStatus && empty($ctx['is_oversight'])) {
                    if ($hasBlockingOpenVisit) {
                        $ovStatus = (string)$activeOpenVisit['visit_status'] === 'AWAITING_TEST_RESULTS' ? 'Awaiting Lab Results' : 'In Progress';
                        $action = [
                            'type' => 'blocked_open_visit',
                            'label' => 'Open Active Visit',
                            'message' => "Cannot start a new visit while {$activeOpenVisit['record_number']} · Visit {$activeOpenVisit['visit_number']} ({$ovStatus}) is still open. Open the active visit to finalize it — or use Close as Incomplete for an unrelated emergency.",
                            'open_visit' => $activeOpenVisit,
                        ];
                    } else {
                        $action = [
                            'type' => 'start_modal_step2',
                            'label' => 'Start',
                            'pet_id' => $pid,
                        ];
                    }
                } elseif ($st === 'Confirmed' && empty($ctx['is_oversight'])) {
                    $action = [
                        'type' => 'needs_check_in',
                        'label' => 'Check in patient before starting consultation',
                    ];
                }
            }

            $patientsOut[] = [
                'pet_id' => $pid,
                'pet_name' => (string)$p['pet_name'],
                'species' => (string)($p['species'] ?? ''),
                'breed' => (string)($p['breed'] ?? ''),
                'sex' => ucfirst((string)($p['sex'] ?? 'unknown')),
                'age' => VeterinarianClinicalService::formatAge($p['date_of_birth'] ?? null),
                'weight_kg' => $p['weight_kg'] !== null ? number_format((float)$p['weight_kg'], 2) . ' kg' : null,
                'profile_url' => '/vetclinic/vet/patients/' . $pid,
                'existing_record' => $existingOut,
                'active_open_visit' => $isAssistant ? null : $activeOpenVisit,
                'action' => $action,
            ];
        }

        $servicesOut = [];
        foreach (($a['services'] ?? []) as $sv) {
            $servicesOut[] = [
                'service_name' => (string)$sv['service_name'],
                'performer_name' => (string)($sv['performer_name'] ?: 'Clinic Team'),
                'duration_minutes' => (int)($sv['estimated_duration_minutes'] ?: 30),
                'status_label' => ucfirst((string)($sv['performed_status'] ?? 'Pending')),
            ];
        }

        $checkedInStaff = $isAssistant
            ? []
            : VeterinarianClinicalService::listCheckedInClinicalStaff($this->db, $myEmpId > 0 ? $myEmpId : null);

        $this->respondJsonPayload([
            'ok' => true,
            'appointment' => [
                'appointment_id' => $id,
                'status_name' => $st,
                'status_slug' => $stSlug,
                'formatted_date' => (string)$a['formatted_date'],
                'formatted_time' => (string)$a['formatted_time'],
                'duration_minutes' => (int)($a['duration_minutes'] ?? 30),
                'is_walk_in' => $isWalkIn,
                'is_unassigned_walk_in' => $isUnassignedWalkIn,
                'owner' => [
                    'name' => (string)$a['customer_name'],
                    'phone' => (string)($a['customer_phone'] ?: 'Not on file'),
                    'email' => (string)($a['customer_email'] ?: 'Not on file'),
                    'billing_status' => !empty($a['invoice_status']) ? ucfirst((string)$a['invoice_status']) : 'Managed by Reception',
                ],
                'services' => $servicesOut,
                'clinical_notes_clean' => (string)($a['clinical_notes_clean'] ?? ''),
                'fallback_url' => '/vetclinic/vet/appointments/' . $id,
            ],
            'patients' => $patientsOut,
            'checked_in_staff' => $checkedInStaff,
            'permissions' => [
                'is_vet' => $isVet,
                'is_nurse' => $isNurse,
                'is_assistant' => $isAssistant,
                'can_check_in' => ($st === 'Confirmed' && empty($ctx['is_oversight'])),
                'check_in_url' => '/vetclinic/vet/appointments/' . $id . '/check-in',
                'can_start_scheduled' => ($isVet || $isNurse) && $canStartStatus && empty($ctx['is_oversight']),
                'can_claim_walkin' => ($isVet || $isNurse) && $isUnassignedWalkIn && empty($ctx['is_oversight']),
            ],
        ]);
    }

    public function startConsultationFromModal(int $id): void
    {
        $ctx = $this->requireUnit2ClinicalWorkspace(['vet', 'nurse']);
        CSRF::check();

        $wantsJson = $this->isAsyncJsonRequest() || str_contains(strtolower((string)($_SERVER['HTTP_ACCEPT'] ?? '')), 'application/json');
        $respondErr = function (string $msg, int $code = 422) use ($wantsJson, $id): never {
            if ($wantsJson) {
                $this->respondJsonPayload(['ok' => false, 'code' => $code, 'error' => $msg], $code);
            }
            if ($code === 403) {
                $this->forbidden($msg);
            }
            if ($code === 422) {
                http_response_code(422);
                $this->render('errors/error', [
                    'title' => '422 Unprocessable Entity',
                    'code' => 422,
                    'message' => $msg,
                ]);
                exit;
            }
            Session::flash('error', $msg);
            $this->redirect("/vetclinic/vet/appointments/{$id}");
        };

        // Pass 1 Checked-In Operational Gate
        if (empty($ctx['is_super']) && !empty($ctx['employee_id'])) {
            $attCheck = (new \App\Services\EmployeeAttendanceService($this->db))->hasApprovedAttendanceToday(
                (int)$ctx['employee_id'],
                VeterinarianClinicalService::UNIT_ID
            );
            if (empty($attCheck['checked_in'])) {
                $respondErr((string)($attCheck['error'] ?? 'Daily attendance check-in is required before starting a consultation.'), 403);
            }
        }

        $apptStmt = $this->db->prepare(
            "SELECT a.appointment_id, st.status_name
             FROM appointment a
             JOIN appointment_status st ON st.appointment_status_id = a.appointment_status_id
             WHERE a.appointment_id = ? AND a.business_unit_id = 2 AND a.appointment_type = 'medical'
             LIMIT 1"
        );
        $apptStmt->execute([$id]);
        $apptRow = $apptStmt->fetch();
        if (!$apptRow) {
            $respondErr('Appointment not found.', 404);
        }
        $curStatus = (string)$apptRow['status_name'];
        if ($curStatus === 'Confirmed') {
            $respondErr('Appointment must be marked as Checked-In before starting a consultation.', 422);
        }
        if ($curStatus === 'No-Show') {
            $respondErr('No-Show appointments cannot be started as a consultation.', 422);
        }
        if (!in_array($curStatus, ['Checked-In', 'In Progress'], true)) {
            $respondErr('Only Checked-In or In Progress appointments can start a consultation.', 422);
        }

        $petId = (int)$this->post('pet_id', '0');
        $rawParticipants = $_POST['participant_employee_ids'] ?? [];
        $participantIds = is_array($rawParticipants) ? array_map('intval', $rawParticipants) : [];

        if ($petId <= 0) {
            $respondErr('Please select a patient.', 422);
        }

        // Strict Single-Open-Visit Invariant safety net BEFORE transitioning appointment status
        $activeOpenVisit = \App\Services\VetClinicalWorkflowService::getActiveOpenVisitForPatient($this->db, $petId);
        if ($activeOpenVisit !== null) {
            $ovStatus = (string)$activeOpenVisit['visit_status'] === 'AWAITING_TEST_RESULTS' ? 'Awaiting Lab Results' : 'In Progress';
            $ovLabel = (string)$activeOpenVisit['record_number'] . ' · Visit ' . (int)$activeOpenVisit['visit_number'];
            $conflictMsg = "Cannot start a new visit: this patient already has an open visit ({$ovLabel} — {$ovStatus}). Open the active visit to finalize it, or use Close as Incomplete for an unrelated emergency.";
            if ($wantsJson) {
                $this->respondJsonPayload([
                    'ok' => false,
                    'code' => 409,
                    'error' => $conflictMsg,
                    'open_visit' => $activeOpenVisit,
                ], 409);
            }
            http_response_code(409);
            Session::flash('error', $conflictMsg);
            $this->redirect("/vetclinic/vet/appointments/{$id}");
        }

        // Transition Checked-In -> In Progress if needed
        if ((string)$apptRow['status_name'] === 'Checked-In') {
            $trRes = VeterinarianClinicalService::updateConsultationStatus(
                $this->db,
                $id,
                'In Progress',
                $ctx['uid'],
                $ctx['employee_id'],
                !empty($ctx['is_super'])
            );
            if (!$trRes['ok']) {
                $respondErr((string)($trRes['error'] ?? 'Could not transition appointment to In Progress.'), (int)($trRes['code'] ?? 422));
            }
        }

        $payload = [
            'appointment_id' => $id,
            'pet_id' => $petId,
        ];
        if (!empty($ctx['employee_id'])) {
            $payload['attending_employee_id'] = (int)$ctx['employee_id'];
        }
        $startRes = \App\Services\VetClinicalWorkflowService::startConsultation(
            $this->db,
            $payload,
            $ctx['uid'],
            $ctx['employee_id']
        );
        if (!$startRes['ok']) {
            $err = is_array($startRes['errors'] ?? null) ? (string)reset($startRes['errors']) : 'Could not start consultation.';
            $code = (int)($startRes['code'] ?? 422);
            if ($wantsJson && $code === 409) {
                $this->respondJsonPayload([
                    'ok' => false,
                    'code' => 409,
                    'error' => $err,
                    'open_visit' => $startRes['open_visit'] ?? null,
                ], 409);
            }
            $respondErr($err, $code);
        }
        $mrId = (int)$startRes['medical_record_id'];
        $visitId = (int)($startRes['encounter_id'] ?? $startRes['visit_id'] ?? 0);
        $redirectUrl = "/vet/clinical/consultations/{$mrId}" . ($visitId > 0 ? "?visit_id={$visitId}" : '');

        if ($participantIds !== []) {
            VeterinarianClinicalService::saveConsultationParticipants($this->db, $mrId, $participantIds, $ctx['uid'], $visitId > 0 ? $visitId : null);
        }

        if ($wantsJson) {
            $this->respondJsonPayload([
                'ok' => true,
                'medical_record_id' => $mrId,
                'visit_id' => $visitId,
                'redirect_url' => $redirectUrl,
            ]);
        }

        Session::flash('success', 'Consultation ready.');
        $this->redirect($redirectUrl);
    }

    public function appointmentDetail(int $id): void
    {
        $ctx = $this->requireUnit2ClinicalWorkspace(['vet', 'nurse', 'assistant']);
        $isAssistant = !empty($ctx['is_assistant']);
        $isSuperEffective = !empty($ctx['is_super']) && !$isAssistant;
        $res = VeterinarianClinicalService::getAppointmentDetail($this->db, $id, $ctx['employee_id'], $isSuperEffective, $isAssistant);
        if (!$res['ok']) {
            if ($res['code'] === 403) {
                $this->forbidden((string)$res['error']);
            }
            $this->notFound();
        }
        $appt = $res['appointment'];
        if ($isAssistant) {
            $appt['medical_records'] = [];
            $appt['records_by_pet'] = [];
        }
        $openConsultationPetIds = $isAssistant
            ? []
            : $this->loadOpenConsultationPetIds([$appt]);

        $this->render('vetclinic_vet/appointment_detail', [
            'title' => "Appointment #$id · " . $ctx['workspace_label'],
            'vet' => $ctx,
            'appointment' => $appt,
            'openConsultationPetIds' => $openConsultationPetIds,
        ]);
    }

    /**
     * Clinician (Veterinarian, Vet Nurse, Vet Assistant) Check-In action:
     * Transitions a Confirmed scheduled appointment to Checked-In.
     * Enforces Pass 1 Attendance Checked-In gate + CSRF.
     */
    public function checkInAppointment(int $id): void
    {
        $ctx = $this->requireUnit2ClinicalWorkspace(['vet', 'nurse', 'assistant']);
        CSRF::check();

        $wantsJson = $this->isAsyncJsonRequest() || str_contains(strtolower((string)($_SERVER['HTTP_ACCEPT'] ?? '')), 'application/json');

        // Pass 1 Checked-In Operational Gate
        if (empty($ctx['is_super']) && !empty($ctx['employee_id'])) {
            $attCheck = (new \App\Services\EmployeeAttendanceService($this->db))->hasApprovedAttendanceToday(
                (int)$ctx['employee_id'],
                VeterinarianClinicalService::UNIT_ID
            );
            if (empty($attCheck['checked_in'])) {
                $msg = (string)($attCheck['error'] ?? 'Daily attendance check-in is required before checking in a patient.');
                if ($wantsJson) {
                    $this->respondJsonPayload(['ok' => false, 'code' => 403, 'error' => $msg], 403);
                }
                $this->forbidden($msg);
            }
        }

        $res = VeterinarianClinicalService::checkInAppointment(
            $this->db,
            $id,
            $ctx['uid'],
            $ctx['employee_id']
        );

        if (!$res['ok']) {
            $code = (int)($res['code'] ?? 422);
            $msg = (string)($res['error'] ?? 'Could not check in appointment.');
            if ($wantsJson) {
                $this->respondJsonPayload(['ok' => false, 'code' => $code, 'error' => $msg], $code);
            }
            if ($code === 422) {
                http_response_code(422);
                $this->render('errors/error', [
                    'title' => '422 Unprocessable Entity',
                    'code' => 422,
                    'message' => $msg,
                ]);
                return;
            }
            Session::flash('error', $msg);
        } else {
            if ($wantsJson) {
                $this->respondJsonPayload(['ok' => true, 'status' => 'Checked-In', 'appointment_id' => $id]);
            }
            Session::flash('success', "Appointment #$id marked as Checked-In. Ready to start consultation.");
        }

        $back = $this->post('return_to');
        if ($back !== '' && str_starts_with($back, '/vetclinic/vet')) {
            $this->redirect($back);
        }
        $this->redirect('/vetclinic/vet/appointments/' . $id);
    }

    public function updateAppointmentStatus(int $id): void
    {
        $ctx = $this->requireUnit2ClinicalWorkspace(['vet', 'nurse']);
        CSRF::check();

        $wantsJson = $this->isAsyncJsonRequest() || str_contains(strtolower((string)($_SERVER['HTTP_ACCEPT'] ?? '')), 'application/json');
        $targetStatus = $this->post('status');
        if (!empty($ctx['is_nurse']) && empty($ctx['is_vet']) && !in_array($targetStatus, ['In Progress', 'Completed'], true)) {
            $this->forbidden('Veterinary Nurses can only transition Checked-In appointments to In Progress or Completed (when Nurse Procedure finalized).');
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
            $code = (int)($res['code'] ?? 422);
            $msg = (string)($res['error'] ?? 'Could not update consultation status.');
            if ($wantsJson) {
                $this->respondJsonPayload(['ok' => false, 'code' => $code, 'error' => $msg], $code);
            }
            if ($code === 403) {
                $this->forbidden($msg);
            }
            if ($code === 422) {
                http_response_code(422);
                $this->render('errors/error', [
                    'title' => '422 Unprocessable Entity',
                    'code' => 422,
                    'message' => $msg,
                ]);
                return;
            }
            Session::flash('error', $msg);
        } else {
            if ($wantsJson) {
                $this->respondJsonPayload(['ok' => true, 'status' => $targetStatus, 'appointment_id' => $id]);
            }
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
            "SELECT ce.encounter_id AS visit_id, ce.medical_record_id, mr.record_number,
                    ce.visit_status AS record_status, ce.attending_employee_id
             FROM clinical_encounter ce
             JOIN medical_record mr
               ON mr.medical_record_id = ce.medical_record_id
              AND mr.business_unit_id = ce.business_unit_id
             WHERE ce.appointment_id = ? AND ce.business_unit_id = ?
             ORDER BY (ce.visit_status IN ('IN_PROGRESS', 'AWAITING_TEST_RESULTS')) DESC, ce.encounter_id DESC"
        );
        $mrStmt->execute([$apptId, self::UNIT_ID]);
        $records = $mrStmt->fetchAll();

        $isAssistant = !empty($ctx['is_assistant']);
        $curStatus = (string)($appt['status_name'] ?? '');

        if ($records === []) {
            if ($isAssistant && in_array($curStatus, ['Checked-In', 'In Progress'], true)) {
                // Pass 1 Checked-In Operational Gate for non-SuperAdmin assistants starting a consultation
                if (empty($ctx['is_super']) && !empty($ctx['employee_id'])) {
                    $attCheck = (new \App\Services\EmployeeAttendanceService($this->db))->hasApprovedAttendanceToday(
                        (int)$ctx['employee_id'],
                        VeterinarianClinicalService::UNIT_ID
                    );
                    if (empty($attCheck['checked_in'])) {
                        Session::flash('error', (string)($attCheck['error'] ?? 'Daily attendance check-in is required before starting a consultation.'));
                        $this->redirect($returnTo);
                    }
                }

                $petStmt = $this->db->prepare(
                    "SELECT ap.pet_id
                     FROM appointment_pet ap
                     JOIN pet p ON p.pet_id = ap.pet_id AND p.pet_status <> 'inactive'
                     WHERE ap.appointment_id = ?
                     ORDER BY ap.appointment_pet_id ASC"
                );
                $petStmt->execute([$apptId]);
                $petIds = array_map('intval', $petStmt->fetchAll(\PDO::FETCH_COLUMN));
                if ($petIds === []) {
                    Session::flash('error', "Appointment #{$apptId} has no linked patient to start a consultation.");
                    $this->redirect($returnTo);
                }

                if ($curStatus === 'Checked-In') {
                    $trRes = VeterinarianClinicalService::updateConsultationStatus(
                        $this->db,
                        $apptId,
                        'In Progress',
                        $ctx['uid'],
                        $ctx['employee_id'],
                        !empty($ctx['is_super'])
                    );
                    if (!$trRes['ok']) {
                        Session::flash('error', (string)($trRes['error'] ?? "Could not transition Appointment #{$apptId} to In Progress."));
                        $this->redirect($returnTo);
                    }
                }

                $firstMrId = 0;
                $firstVisitId = 0;
                $firstErr = null;
                foreach ($petIds as $pid) {
                    $startRes = \App\Services\VetClinicalWorkflowService::startConsultation(
                        $this->db,
                        [
                            'appointment_id' => $apptId,
                            'pet_id' => $pid,
                            'attending_employee_id' => null,
                            'allow_assistant_start' => true,
                        ],
                        $ctx['uid'],
                        $ctx['employee_id']
                    );
                    if ($startRes['ok'] && !empty($startRes['medical_record_id'])) {
                        if ($firstMrId === 0) {
                            $firstMrId = (int)$startRes['medical_record_id'];
                            $firstVisitId = (int)($startRes['encounter_id'] ?? $startRes['visit_id'] ?? 0);
                        }
                    } elseif ($firstErr === null) {
                        $firstErr = is_array($startRes['errors'] ?? null) ? (string)reset($startRes['errors']) : 'Could not start consultation.';
                    }
                }

                if ($firstMrId > 0) {
                    $this->redirect('/vet/clinical/consultations/' . $firstMrId . ($firstVisitId > 0 ? '?visit_id=' . $firstVisitId : ''));
                }
                Session::flash('error', $firstErr ?? "Could not start consultation for Appointment #{$apptId}.");
                $this->redirect($returnTo);
            }

            Session::flash('error', "Appointment #{$apptId} does not have an active visit yet. Check in the patient or wait for a clinician to start it.");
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
        if ($isAssistant) {
            if (!$hasAttending && (string)$openRecord['record_status'] !== 'IN_PROGRESS') {
                Session::flash('error', "Appointment #{$apptId} is not in an active in-progress state.");
                $this->redirect($returnTo);
            }
            // Persist Vet Assistant involvement on all open encounters of this appointment (records assistant as added_by_user_id)
            if (!empty($ctx['employee_id'])) {
                foreach ($records as $recRow) {
                    if (in_array((string)$recRow['record_status'], ['IN_PROGRESS', 'AWAITING_TEST_RESULTS'], true)) {
                        \App\Services\VetClinicalWorkflowService::recordEncounterParticipant(
                            $this->db,
                            (int)$recRow['medical_record_id'],
                            (int)$recRow['visit_id'],
                            (int)$ctx['employee_id'],
                            $ctx['uid']
                        );
                    }
                }
            }
        }

        $this->redirect('/vet/clinical/consultations/' . (int)$openRecord['medical_record_id'] . '?visit_id=' . (int)$openRecord['visit_id']);
    }

    // =========================================================================
    // 3. PATIENTS
    // =========================================================================

    public function patients(): void
    {
        $ctx = $this->requireUnit2ClinicalWorkspace(['vet', 'nurse', 'assistant']);
        $isAssistant = !empty($ctx['is_assistant']);
        $scope = $this->get('scope', 'clinic') === 'active_care' ? 'active_care' : 'clinic';
        $q = $this->get('q');
        $species = $this->get('species');

        $assistantEmpScope = $isAssistant ? (int)($ctx['employee_id'] ?? 0) : null;
        $data = VeterinarianClinicalService::listPatients($this->db, $scope, $q, $species, $assistantEmpScope);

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
        $ctx = $this->requireUnit2ClinicalWorkspace(['vet', 'nurse', 'assistant']);
        $q = $this->get('q');
        $assistantEmpScope = !empty($ctx['is_assistant']) ? (int)($ctx['employee_id'] ?? 0) : null;
        $rows = VeterinarianClinicalService::searchPatients($this->db, $q, 25, $assistantEmpScope);
        $this->json(['ok' => true, 'patients' => $rows]);
    }

    public function patientDetail(int $id): void
    {
        $ctx = $this->requireUnit2ClinicalWorkspace(['vet', 'nurse', 'assistant']);
        $isAssistant = !empty($ctx['is_assistant']);

        // Strict Vet Assistant Patient Detail Guard: must have recorded involvement in at least one appointment for this patient
        if ($isAssistant && !VeterinarianClinicalService::isAssistantInvolvedInPatient($this->db, $id, $ctx['employee_id'])) {
            $this->forbidden('You do not have access to this patient. You can only view patients from appointments you have joined.');
        }

        $profile = VeterinarianClinicalService::getPatientProfile($this->db, $id);
        if (!$profile) {
            $this->notFound();
        }

        // Vet Assistants receive demographics-only patient profiles (zero historical charts/labs/Rx)
        if ($isAssistant) {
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
        $partialTarget = $this->requestedAsyncRegion(['vet-medical-records-results']);
        $filters = [
            'status' => $this->get('status'),
            'q' => $this->get('q'),
            'pet_id' => $this->get('pet_id'),
        ];
        $data = VeterinarianClinicalService::listMedicalRecords($this->db, $filters, $ctx['employee_id']);

        $viewData = [
            'title' => 'Medical Records · ' . $ctx['workspace_label'],
            'vet' => $ctx,
            'filters' => $filters,
            'records' => $data['records'],
            'counts' => $data['counts'],
        ];

        if ($partialTarget === 'vet-medical-records-results') {
            $this->renderPartialView('vet-medical-records-results', 'vetclinic_vet/_medical_records_results', $viewData);
        }

        $this->render('vetclinic_vet/medical_records', $viewData);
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

        $target = $appointmentId > 0
            ? '/vetclinic/vet/appointments/' . $appointmentId
            : '/vetclinic/vet/appointments';
        $this->redirect($target);
    }

    private function respondRetiredSoapEndpoint(): never
    {
        $msg = 'The legacy SOAP medical record form has been retired. Please start or open consultations from the Appointments workspace (/vetclinic/vet/appointments).';
        $accept = strtolower((string)($_SERVER['HTTP_ACCEPT'] ?? ''));
        if ($this->isAsyncJsonRequest() || str_contains($accept, 'application/json')) {
            $this->respondJsonPayload([
                'ok' => false,
                'code' => 410,
                'error' => $msg,
                'redirect_url' => '/vetclinic/vet/appointments',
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
        $partialTarget = $this->requestedAsyncRegion(['vet-diagnostics-results']);
        $filters = [
            'status' => $this->get('status', 'PENDING_ALL'),
            'category' => $this->get('category'),
            'abnormal' => false,
            'q' => $this->get('q'),
        ];

        $data = VeterinarianClinicalService::listDiagnostics($this->db, $filters);

        $viewData = [
            'title' => 'Diagnostic Results · ' . $ctx['workspace_label'],
            'vet' => $ctx,
            'filters' => $filters,
            'diagnostics' => $data['diagnostics'],
            'counts' => $data['counts'],
        ];

        if ($partialTarget === 'vet-diagnostics-results') {
            $this->renderPartialView('vet-diagnostics-results', 'vetclinic_vet/_diagnostics_results', $viewData);
        }

        $viewData['activeRecords'] = VeterinarianClinicalService::listActiveRecordsForSelection($this->db, 60);
        $this->render('vetclinic_vet/diagnostics', $viewData);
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
        $partialTarget = $this->requestedAsyncRegion(['vet-employees-results']);

        \App\Services\EmployeeAttendanceService::reconcileExpiredShifts($this->db);
        $todayManila = \App\Models\EmployeeDirectory::todayManilaDate();
        $attJoin = \App\Models\EmployeeDirectory::attendanceJoinSql('e', 'ea_today');
        $workStatusExpr = \App\Models\EmployeeDirectory::workStatusSql('e', 'ua', 'ea_today');

        $q = $this->get('q');
        $wsFilter = \App\Models\EmployeeDirectory::normalizeStatusFilter($this->get('work_status'));
        $requestedPage = Pagination::parsePage($_GET['page'] ?? 1);
        $perPage = 7;

        $fromWhereSql = "FROM employee e
                JOIN user_account ua ON ua.user_account_id = e.user_account_id
                {$attJoin}
                WHERE e.business_unit_id = ?
                  AND ua.is_super_admin = 0";

        $params = [$todayManila, self::UNIT_ID];

        if ($q !== '') {
            $fromWhereSql .= " AND (e.first_name LIKE ? OR e.last_name LIKE ? OR CONCAT(e.first_name, ' ', e.last_name) LIKE ? OR ua.email LIKE ?)";
            $like = '%' . $q . '%';
            array_push($params, $like, $like, $like, $like);
        }

        if ($wsFilter !== '') {
            $fromWhereSql .= " AND ({$workStatusExpr}) = ?";
            $params[] = $wsFilter;
        }

        $cntStmt = $this->db->prepare("SELECT COUNT(*) {$fromWhereSql}");
        $cntStmt->execute($params);
        $totalEmployees = (int)$cntStmt->fetchColumn();
        $pagination = Pagination::resolve($totalEmployees, $requestedPage, $perPage);

        $sql = "SELECT e.employee_id, e.first_name, e.last_name, e.position, e.phone, e.employee_status,
                       ua.email, ua.account_status,
                       {$workStatusExpr} AS work_status,
                       (SELECT COUNT(DISTINCT ap.appointment_id)
                        FROM performed_service ps
                        JOIN appointment_pet ap ON ap.appointment_pet_id = ps.appointment_pet_id
                        JOIN appointment a ON a.appointment_id = ap.appointment_id
                        WHERE ps.performer_employee_id = e.employee_id
                          AND a.preferred_date = CURDATE()
                          AND a.appointment_status_id NOT IN (4, 5)) AS today_assignments
                {$fromWhereSql}
                ORDER BY CASE WHEN ({$workStatusExpr}) IN ('Busy', 'Free') THEN 1 ELSE 2 END, e.employee_id ASC
                LIMIT " . (int)$pagination['per_page'] . ' OFFSET ' . (int)$pagination['offset'];

        $stmt = $this->db->prepare($sql);
        $stmt->execute($params);
        $employees = $stmt->fetchAll();

        $viewData = [
            'title' => 'Employees · ' . $ctx['workspace_label'],
            'vet' => $ctx,
            'unitName' => 'Veterinary Clinic',
            'employees' => $employees,
            'totalEmployees' => $totalEmployees,
            'pagination' => $pagination,
            'paginationBasePath' => '/vetclinic/vet/employees',
            'paginationQuery' => [
                'q' => $q,
                'work_status' => $wsFilter,
            ],
            'paginationAriaLabel' => 'Veterinary Clinic employees pagination',
            'searchQuery' => $q,
            'workStatusFilter' => $wsFilter,
        ];

        if ($partialTarget === 'vet-employees-results') {
            $this->renderPartialView('vet-employees-results', 'vetclinic_vet/_employees_results', $viewData);
        }

        $this->render('vetclinic_vet/employees', $viewData);
    }
}
