<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\Controller;
use App\Core\CSRF;
use App\Core\Pagination;
use App\Core\Session;
use App\Models\Audit;
use App\Models\AppointmentScheduleValidator;
use App\Models\Units;
use App\Services\VetClinicBillingService;
use App\Services\VetClinicalSettingsService;
use App\Services\VetClinicDailySummaryService;
use App\Services\VetWalkInQueueService;
use PDO;

final class VetClinicReceptionistController extends Controller
{
    private const UNIT_ID = 2; // Veterinary Clinic

    /**
     * Helper to read query parameters.
     */
    private function get(string $key, string $default = ''): string
    {
        $v = $_GET[$key] ?? $default;
        return is_string($v) ? trim($v) : (string)$default;
    }

    /**
     * Helper to flash messages to session.
     */
    private function flash(string $type, string $message): void
    {
        Session::flash($type, $message);
    }

    /**
     * Helper to output JSON response.
     */
    private function json(array $data, int $status = 200): never
    {
        http_response_code($status);
        header('Content-Type: application/json; charset=UTF-8');
        echo json_encode($data);
        exit;
    }

    /**
     * Strict Authorization Guard:
     * - Must be email-authenticated employee session.
     * - Super Administrator is authorized.
     * - Or user must hold RECEPTIONIST role for Veterinary Clinic (business_unit_id = 2).
     */
    private function checkVetReceptionist(): array
    {
        $userId = Session::get('user_id');
        if (!$userId) {
            $this->redirect('/login');
        }

        $baseContext = Session::get('base_context', Session::get('employee_id') ? 'employee' : 'customer');
        $activeContext = Session::get('active_context', $baseContext);
        $authMethod = Session::get('auth_method', 'email');

        if ($baseContext !== 'employee' || $activeContext === 'customer' || $authMethod === 'username') {
            $this->forbidden('An email-authenticated Veterinary Clinic Receptionist session is required.');
        }

        $uid = (int)$userId;
        $this->requireInvitationAcceptedForSession(
            $uid,
            'Your employee account must complete invitation activation before accessing receptionist workspaces.'
        );
        $isSuper = $this->isSuperAdmin();

        $empStmt = $this->db->prepare(
            "SELECT employee_id, first_name, last_name, position, business_unit_id, employee_status
             FROM employee WHERE user_account_id = ? AND business_unit_id = ? AND employee_status = 'active'
             LIMIT 1"
        );
        $empStmt->execute([$uid, self::UNIT_ID]);
        $emp = $empStmt->fetch();
        $empId = $emp ? (int)$emp['employee_id'] : null;

        if (!$isSuper) {
            $roleStmt = $this->db->prepare(
                "SELECT 1 FROM account_role ar
                 JOIN role r ON r.role_id = ar.role_id
                 WHERE ar.user_account_id = ? AND ar.business_unit_id = ? AND r.role_name = 'RECEPTIONIST'
                 LIMIT 1"
            );
            $roleStmt->execute([$uid, self::UNIT_ID]);
            if (!$roleStmt->fetchColumn()) {
                $this->forbidden('Veterinary Clinic Receptionist authorization is required.');
            }
        }

        return [$uid, $empId, self::UNIT_ID, $isSuper];
    }

    /**
     * 1. OVERVIEW PAGE:
     * - A. Current / Upcoming Appointment card (top, full width, 1 appointment only for TODAY)
     * - B. Services card (50% width, paginated medical services)
     * - C. Daily Summary card (50% width, matching height: Walk-Ins / Reservations / Completed + Total Customers / Total Pets / Clinic Item Sales)
     * - D. Employees Present (duty priority: Lead/Assoc Vet > Vet Nurse > Vet Assistant > Receptionist)
     */
    public function overview(): void
    {
        [$uid, $empId, $unitId] = $this->checkVetReceptionist();

        // A. Current / Upcoming Appointment for today
        $currentAppointment = $this->fetchCurrentOrUpcomingAppointment();

        // B. Veterinary Clinic Medical Services with pagination (4 per page)
        $svcPage = max(1, (int)($this->get('service_page') ?: 1));
        $svcPerPage = 4;
        $svcOffset = ($svcPage - 1) * $svcPerPage;

        $countStmt = $this->db->query("SELECT COUNT(*) FROM service WHERE service_category = 'medical' AND service_status = 'active'");
        $totalServices = (int)$countStmt->fetchColumn();
        $totalSvcPages = max(1, (int)ceil($totalServices / $svcPerPage));

        $svcStmt = $this->db->prepare(
            "SELECT service_id, service_name, base_price, estimated_duration_minutes, description
             FROM service
             WHERE service_category = 'medical' AND service_status = 'active'
             ORDER BY service_id ASC
             LIMIT ? OFFSET ?"
        );
        $svcStmt->bindValue(1, $svcPerPage, PDO::PARAM_INT);
        $svcStmt->bindValue(2, $svcOffset, PDO::PARAM_INT);
        $svcStmt->execute();
        $services = $svcStmt->fetchAll();

        // C. Daily Summary metrics (Asia/Manila day bounds + all-time customer/pet counts + paid Unit-2 clinic item sales)
        $dailySummary = VetClinicDailySummaryService::getMetrics($this->db, $unitId);

        // D. Employees Present (Veterinary Clinic employees)
        $employeesPresent = $this->fetchEmployeesPresent($unitId);

        $this->render('vetclinic_receptionist/overview', [
            'title' => 'Overview · Veterinary Clinic Receptionist',
            'currentAppointment' => $currentAppointment,
            'services' => $services,
            'servicePage' => $svcPage,
            'totalServicePages' => $totalSvcPages,
            'totalServices' => $totalServices,
            'dailySummary' => $dailySummary,
            'employeesPresent' => $employeesPresent,
        ]);
    }

    /**
     * 2. APPOINTMENTS PAGE:
     * - Tab 1: Appointment Requests (Pending / Awaiting Customer Response)
     * - Tab 2: Appointments Calendar (+ Walk-in Appointment button)
     */
    public function appointments(): void
    {
        [$uid, , $unitId, $isSuper] = $this->checkVetReceptionist();
        $viewData = $this->buildSharedAppointmentsViewData(
            $unitId,
            '/vetclinic/receptionist/appointments',
            false,
            !empty($isSuper),
            'Appointments · Veterinary Clinic Receptionist'
        );
        $this->render('vetclinic_receptionist/appointments', $viewData);
    }

    /**
     * Shared Unit-2 Appointments workspace loader used identically by both
     * Receptionist 2 (/vetclinic/receptionist/appointments) and BM2 (/manager/appointments).
     *
     * @return array<string, mixed>
     */
    public function buildSharedAppointmentsViewData(
        int $unitId,
        string $appointmentsBaseUrl = '/vetclinic/receptionist/appointments',
        bool $isBmViewer = false,
        bool $isSuper = false,
        string $title = 'Appointments · Veterinary Clinic Receptionist'
    ): array {
        \App\Services\BookingProposalService::reconcileExpiredProposals($this->db);

        $rawTab = $this->get('tab');
        $activeTab = in_array($rawTab, ['requests', 'walkins', 'calendar'], true) ? $rawTab : 'requests';

        // 1. Appointment Requests: online incoming requests (scheduled bookings only)
        $reqStmt = $this->db->prepare(
            "SELECT a.appointment_id, a.preferred_date, a.preferred_time, a.appointment_begin, a.appointment_end,
                    a.notes, a.created_at, st.status_name,
                    c.customer_id, c.first_name AS cust_first, c.last_name AS cust_last, c.phone AS cust_phone,
                    ua.email AS cust_email
             FROM appointment a
             JOIN appointment_status st ON st.appointment_status_id = a.appointment_status_id
             JOIN customer c ON c.customer_id = a.customer_id
             LEFT JOIN user_account ua ON ua.user_account_id = c.user_account_id
             WHERE a.business_unit_id = ?
               AND a.is_walk_in = 0
               AND st.status_name IN ('Pending', 'Awaiting Customer Response')
             ORDER BY a.preferred_date ASC, COALESCE(a.preferred_time, '09:00:00') ASC, a.appointment_id ASC"
        );
        $reqStmt->execute([$unitId]);
        $rawRequests = $reqStmt->fetchAll();

        $requests = [];
        foreach ($rawRequests as $row) {
            $requests[] = $this->hydrateAppointmentDetails($row);
        }

        // 1b. Walk-in Queue: unclaimed Unit-2 walk-ins ordered by arrival time ascending
        $walkInQueue = VetWalkInQueueService::listWaitingQueue($this->db);

        // 2. Appointments Calendar: 7-day chronological week context & overlap layout matching BM
        // Excludes unclaimed walk-ins (is_walk_in = 1 AND walk_in_claimed_at IS NULL)
        $weekParam = $this->get('week');
        $weekOffset = ($weekParam !== '' && is_numeric($weekParam)) ? (int)$weekParam : null;
        $calCtx = $this->buildCalendarWeekContext($this->get('start'), $this->get('month'), $weekOffset);

        $calStmt = $this->db->prepare(
            "SELECT a.appointment_id, a.business_unit_id, a.preferred_date, a.preferred_time,
                    a.appointment_begin, a.appointment_end, a.notes,
                    a.is_walk_in, a.walk_in_arrived_at, a.walk_in_claimed_at,
                    st.status_name,
                    c.customer_id, c.first_name, c.last_name, c.phone
             FROM appointment a
             JOIN appointment_status st ON st.appointment_status_id = a.appointment_status_id
             JOIN customer c ON c.customer_id = a.customer_id
             WHERE a.business_unit_id = ?
               AND a.preferred_date BETWEEN ? AND ?
               AND NOT (a.is_walk_in = 1 AND a.walk_in_claimed_at IS NULL)
             ORDER BY a.preferred_date ASC, COALESCE(TIME(a.appointment_begin), a.preferred_time, '09:00:00') ASC, a.appointment_id ASC"
        );
        $calStmt->execute([$unitId, $calCtx['startDateStr'], $calCtx['endDateStr']]);
        $rawCalAppts = $calStmt->fetchAll();

        $hydratedCalAppts = [];
        foreach ($rawCalAppts as $ra) {
            $hydratedCalAppts[] = $this->hydrateAppointmentDetails($ra);
        }

        [
            $gridStartHour,
            $gridEndHour,
            $gridHeightPx,
            $appointmentsByDate,
            $allVisibleAppointments,
        ] = $this->layoutAppointmentsForWeek($hydratedCalAppts, $calCtx['weekDays'], $calCtx['dateIndexMap']);

        // Fetch active Veterinary Clinic medical services for walk-in modal
        $svcListStmt = $this->db->query(
            "SELECT service_id, service_name, base_price, estimated_duration_minutes, description
             FROM service
             WHERE service_category = 'medical' AND service_status = 'active'
             ORDER BY service_id ASC"
        );
        $medicalServices = $svcListStmt->fetchAll();

        // Fetch Veterinary Clinic clinicians for display (attendance-backed Off Duty / Busy / Free)
        \App\Services\EmployeeAttendanceService::reconcileExpiredShifts($this->db);
        $todayManilaClin = \App\Models\EmployeeDirectory::todayManilaDate();
        $attJoinClin = \App\Models\EmployeeDirectory::attendanceJoinSql('e', 'ea_today');
        $wsExprClin = \App\Models\EmployeeDirectory::workStatusSql('e', 'ua', 'ea_today');

        $cliniciansStmt = $this->db->prepare(
            "SELECT e.employee_id, e.first_name, e.last_name, e.position,
                    {$wsExprClin} AS work_status
             FROM employee e
             JOIN user_account ua ON ua.user_account_id = e.user_account_id
             {$attJoinClin}
             WHERE e.business_unit_id = ? AND e.employee_status = 'active'
               AND e.position IN ('Lead Veterinarian', 'Lead Vet', 'Associate Veterinarian', 'Associate Vet', 'Veterinary Nurse', 'Vet Nurse', 'Veterinary Assistant', 'Vet Assistant', 'Receptionist')
             ORDER BY e.first_name ASC"
        );
        $cliniciansStmt->execute([$todayManilaClin, $unitId]);
        $clinicians = $cliniciansStmt->fetchAll();

        $selectedApptId = isset($_GET['select']) && ctype_digit((string)$_GET['select'])
            ? (int)$_GET['select']
            : null;

        $calendarData = [
            'weekDays' => $calCtx['weekDays'],
            'appointmentsByDate' => $appointmentsByDate,
            'weekStartFormatted' => $calCtx['weekDays'][0]['month_short'] . ' ' . $calCtx['weekDays'][0]['day_num'],
            'weekEndFormatted' => $calCtx['weekDays'][6]['month_short'] . ' ' . $calCtx['weekDays'][6]['day_num'],
        ];

        return [
            'title' => $title,
            'appointmentsBaseUrl' => $appointmentsBaseUrl,
            'isBmViewer' => $isBmViewer,
            'isSuper' => $isSuper,
            'unitId' => $unitId,
            'activeTab' => $activeTab,
            'requests' => $requests,
            'walkInQueue' => $walkInQueue,
            'weekDays' => $calCtx['weekDays'],
            'startDateStr' => $calCtx['startDateStr'],
            'endDateStr' => $calCtx['endDateStr'],
            'prevWeekStart' => $calCtx['prevWeekStart'],
            'nextWeekStart' => $calCtx['nextWeekStart'],
            'todayWeekStart' => $calCtx['todayWeekStart'],
            'isCurrentWeek' => $calCtx['isCurrentWeek'],
            'monthPickerValue' => $calCtx['monthPickerValue'],
            'rangeHeading' => $calCtx['rangeHeading'],
            'gridStartHour' => $gridStartHour,
            'gridEndHour' => $gridEndHour,
            'gridHeightPx' => $gridHeightPx,
            'appointmentsByDate' => $appointmentsByDate,
            'allVisibleAppointments' => $allVisibleAppointments,
            'selectedApptId' => $selectedApptId,
            'calendarData' => $calendarData,
            'medicalServices' => $medicalServices,
            'clinicians' => $clinicians,
            'weekOffset' => $weekOffset ?? 0,
            'maxOverlapMinutes' => AppointmentScheduleValidator::getMaxOverlapMinutes($this->db, $unitId),
        ];
    }

    /**
     * Accept Appointment Request:
     * - Validates schedule availability via server-side validator.
     * - Automatic employee allocation (Lead Vet / Vet Nurse according to medical services).
     * - Sets appointment status to 'Confirmed'.
     * - Seeds performed_service rows.
     */
    public function acceptRequest(int $id): void
    {
        [$uid, $empId, $unitId] = $this->checkVetReceptionist();
        CSRF::check();
        $this->requireAttendanceForBusinessAction((int)$empId, (int)$unitId);
        \App\Services\BookingProposalService::reconcileExpiredProposals($this->db);

        $stmt = $this->db->prepare(
            "SELECT a.*, st.status_name
             FROM appointment a
             JOIN appointment_status st ON st.appointment_status_id = a.appointment_status_id
             WHERE a.appointment_id = ? AND a.business_unit_id = ?"
        );
        $stmt->execute([$id, $unitId]);
        $appt = $stmt->fetch();

        if (!$appt || !in_array($appt['status_name'], ['Pending', 'Awaiting Customer Response'], true)) {
            $this->flash('error', 'Appointment request is not eligible for acceptance.');
            $this->redirect('/vetclinic/receptionist/appointments?tab=requests');
        }

        $hydrated = $this->hydrateAppointmentDetails($appt);
        $targetDate = $appt['preferred_date'];
        $assignedTime = trim((string)$this->post('scheduled_time'));
        $isAnytime = empty($appt['preferred_time']);
        $targetTime = ($isAnytime && $assignedTime !== '')
            ? $assignedTime
            : ($appt['preferred_time'] ?: '09:00:00');
        $durationMinutes = (int)($hydrated['duration_minutes'] ?: 30);

        $confirmedId = (int)$this->db->query("SELECT appointment_status_id FROM appointment_status WHERE status_name = 'Confirmed'")->fetchColumn();

        $this->db->beginTransaction();
        try {
            // Concurrency-safe overlap validation with business unit lock (FOR UPDATE)
            $valResult = AppointmentScheduleValidator::validateAppointment(
                $this->db,
                $unitId,
                $targetDate,
                $targetTime,
                $durationMinutes,
                $id,
                null,
                true
            );

            if (!$valResult['valid']) {
                $this->db->rollBack();
                $this->flash('error', "Cannot accept appointment #$id: " . $valResult['error']);
                $this->redirect('/vetclinic/receptionist/appointments?tab=requests');
                return;
            }

            $beginDt = $valResult['start_dt']->format('Y-m-d H:i:s');
            $endDt = $valResult['end_dt']->format('Y-m-d H:i:s');

            // Select highest-priority available qualified clinician inside the locked transaction (returns null => Unassigned)
            $serviceNames = \App\Services\VeterinarianClinicalService::loadAppointmentServiceNamesForQualification($this->db, $id);
            $assignedEmpId = \App\Services\VeterinarianClinicalService::findAvailableQualifiedClinician(
                $this->db,
                $unitId,
                $serviceNames,
                $targetDate,
                $targetTime,
                $durationMinutes,
                $id
            );

            $up = $this->db->prepare(
                "UPDATE appointment
                 SET appointment_status_id = ?, preferred_time = ?, appointment_begin = ?, appointment_end = ?,
                     proposed_start_at = NULL, proposed_end_at = NULL, proposal_expires_at = NULL,
                     expiration_reason = NULL, updated_at = NOW()
                 WHERE appointment_id = ?"
            );
            $up->execute([$confirmedId, $valResult['start_dt']->format('H:i:s'), $beginDt, $endDt, $id]);

            // Idempotently seed missing non-declined performed_service rows and assign active rows (NULL when Unassigned)
            \App\Services\VeterinarianClinicalService::seedAndAssignVetPerformedServices($this->db, $id, $assignedEmpId);

            Audit::log('vetclinic.appointment.accept', "Accepted Veterinary Clinic appointment request #$id for $targetDate $targetTime.", $unitId, 'appointment', $id, $uid);
            $this->db->commit();
            $assignNote = $assignedEmpId === null ? ' (currently Unassigned — no qualified clinician was available).' : '.';
            $this->flash('success', "Appointment request #$id accepted and confirmed for $targetDate at " . date('g:i A', strtotime($targetTime)) . $assignNote);
        } catch (\Throwable $e) {
            $this->db->rollBack();
            $this->flash('error', 'Failed to accept appointment request: ' . $e->getMessage());
        }

        $this->redirect('/vetclinic/receptionist/appointments?tab=requests');
    }

    /**
     * Propose Alternative Start Time:
     * - Flow: PENDING → Alternative Time Proposed → Awaiting Customer Response
     * - Preserves customer's original requested date and time.
     * - Stores proposed alternative date and time in notes metadata.
     * - Does NOT reserve the proposed time merely because it was proposed.
     * - Status becomes 'Awaiting Customer Response'.
     */
    public function proposeSchedule(int $id): void
    {
        [$uid, $empId, $unitId] = $this->checkVetReceptionist();
        CSRF::check();
        $this->requireAttendanceForBusinessAction((int)$empId, (int)$unitId);

        $newDate = trim((string)$this->post('proposed_date'));
        $newTime = trim((string)$this->post('proposed_time'));
        $proposalNote = trim((string)$this->post('proposal_note'));

        $res = \App\Services\BookingProposalService::proposeAlternativeTime(
            $this->db,
            $id,
            (int)$unitId,
            $newDate,
            $newTime,
            $proposalNote,
            (int)$uid,
            $empId > 0 ? (int)$empId : null
        );

        if (!$res['ok']) {
            $this->flash('error', 'Cannot propose this time: ' . (string)($res['error'] ?? 'Unable to propose schedule.'));
            $this->redirect('/vetclinic/receptionist/appointments?tab=requests');
            return;
        }

        $deadlineStr = !empty($res['deadline_manila']) ? " (20-min soft-hold until {$res['deadline_manila']})" : '';
        $this->flash('success', "Proposed alternative schedule for request #{$id} sent{$deadlineStr}. Awaiting customer response.");
        $this->redirect('/vetclinic/receptionist/appointments?tab=requests');
    }

    /**
     * Reject/Decline Appointment Request:
     */
    public function rejectRequest(int $id): void
    {
        [$uid, $empId, $unitId] = $this->checkVetReceptionist();
        CSRF::check();
        $this->requireAttendanceForBusinessAction((int)$empId, (int)$unitId);

        $stmt = $this->db->prepare(
            "SELECT a.*, st.status_name
             FROM appointment a
             JOIN appointment_status st ON st.appointment_status_id = a.appointment_status_id
             WHERE a.appointment_id = ? AND a.business_unit_id = ?"
        );
        $stmt->execute([$id, $unitId]);
        $appt = $stmt->fetch();

        if (!$appt || !in_array($appt['status_name'], ['Pending', 'Awaiting Customer Response'], true)) {
            $this->flash('error', 'Appointment request is not eligible for rejection.');
            $this->redirect('/vetclinic/receptionist/appointments?tab=requests');
        }

        $reason = trim((string)$this->post('reason'));
        $rejectedStatusId = (int)$this->db->query("SELECT appointment_status_id FROM appointment_status WHERE status_name = 'Rejected'")->fetchColumn();

        $existingNotes = (string)($appt['notes'] ?? '');
        $noteAppend = "[Declined by Receptionist: " . date('M j, Y g:i A') . ". Reason: " . ($reason ?: 'Clinical scheduling unavailability') . "]";
        $updatedNotes = $existingNotes !== '' ? $existingNotes . "\n" . $noteAppend : $noteAppend;

        $this->db->prepare(
            "UPDATE appointment
             SET appointment_status_id = ?, notes = ?, updated_at = NOW()
             WHERE appointment_id = ?"
        )->execute([$rejectedStatusId, $updatedNotes, $id]);

        \App\Services\CustomerNotificationService::notifyAppointmentRejected(
            $this->db,
            (int)($appt['customer_id'] ?? 0),
            $id,
            (int)$unitId,
            $reason !== '' ? $reason : 'Clinical scheduling unavailability'
        );

        Audit::log('vetclinic.appointment.reject', "Declined Veterinary Clinic appointment request #$id: $reason.", $unitId, 'appointment', $id, $uid);
        $this->flash('info', "Appointment request #$id has been declined.");
        $this->redirect('/vetclinic/receptionist/appointments?tab=requests');
    }

    /**
     * Search Registered Customers via AJAX:
     * Returns list of customers matching suggestion format:
     * `Customer Name #CustomerID`
     */
    public function searchCustomers(): void
    {
        $this->checkVetReceptionist();

        $q = trim((string)$this->get('q'));
        if ($q === '') {
            $this->json(['ok' => true, 'customers' => []]);
        }

        $stmt = $this->db->prepare(
            "SELECT c.customer_id, c.first_name, c.last_name, c.phone, ua.email
             FROM customer c
             LEFT JOIN user_account ua ON ua.user_account_id = c.user_account_id
             WHERE c.customer_status = 'active'
               AND (c.first_name LIKE ? OR c.last_name LIKE ? OR CONCAT(c.first_name, ' ', c.last_name) LIKE ? OR ua.email LIKE ? OR c.phone LIKE ? OR c.customer_id = ?)
             ORDER BY c.first_name ASC, c.last_name ASC
             LIMIT 10"
        );
        $like = '%' . $q . '%';
        $exactId = ctype_digit($q) ? (int)$q : 0;
        $stmt->execute([$like, $like, $like, $like, $like, $exactId]);
        $rows = $stmt->fetchAll();

        $customers = [];
        foreach ($rows as $r) {
            $name = trim($r['first_name'] . ' ' . $r['last_name']);
            $id = (int)$r['customer_id'];
            $customers[] = [
                'id' => $id,
                'name' => $name,
                'label' => "$name #$id", // Strict format: `Customer Name #CustomerID`
                'phone' => (string)($r['phone'] ?? ''),
                'email' => (string)($r['email'] ?? ''),
            ];
        }

        $this->json(['ok' => true, 'customers' => $customers]);
    }

    /**
     * Load Registered Customer's Pets via AJAX:
     */
    public function customerPets(int $id): void
    {
        $this->checkVetReceptionist();

        $stmt = $this->db->prepare(
            "SELECT pet_id, pet_name, species, breed, sex, weight_kg
             FROM pet
             WHERE customer_id = ? AND pet_status = 'active'
             ORDER BY pet_name ASC"
        );
        $stmt->execute([$id]);
        $pets = $stmt->fetchAll();

        $openByPet = \App\Services\VetClinicalWorkflowService::getActiveOpenVisitsByPetIds(
            $this->db,
            array_map(static fn(array $p): int => (int)$p['pet_id'], $pets)
        );
        foreach ($pets as &$p) {
            $pid = (int)$p['pet_id'];
            $open = $openByPet[$pid] ?? null;
            $p['has_open_visit'] = $open !== null;
            $p['open_visit_status'] = $open !== null
                ? ((string)$open['visit_status'] === 'AWAITING_TEST_RESULTS' ? 'Awaiting Lab Results' : 'In Progress')
                : null;
            $p['open_visit_record'] = $open !== null ? ((string)$open['record_number'] . ' · Visit ' . (int)$open['visit_number']) : null;
            $p['open_visit_note'] = $open !== null ? \App\Services\VetClinicalWorkflowService::OPEN_VISIT_BOOKING_CONFLICT_MSG : null;
        }
        unset($p);

        $this->json(['ok' => true, 'pets' => $pets]);
    }

    /**
     * Create Walk-in Appointment (3-Step Modal Submission):
     * - Step 1: Customer Information (Guest vs Registered)
     * - Step 2: Pet Information (Guest temporary info, Registered pets, or New/Unregistered pet for registered customer)
     * - Step 3: Reason for Visit / Chief Complaint & Confirm
     * - Automatically stamps server-side UTC arrival time (`walk_in_arrived_at`) and places the visit
     *   in the unclaimed Walk-in Queue (off the scheduled calendar) until a Nurse or Vet claims it.
     */
    public function createWalkIn(): void
    {
        [$uid, $empId, $unitId] = $this->checkVetReceptionist();
        CSRF::check();
        $this->requireAttendanceForBusinessAction((int)$empId, (int)$unitId);

        $custType = $this->post('customer_type') === 'registered' ? 'registered' : 'guest';
        $guestName = trim((string)$this->post('guest_name'));
        $guestPhone = trim((string)$this->post('guest_phone'));
        $registeredCustId = (int)$this->post('customer_id');
        $walkInNotes = trim((string)$this->post('walkin_notes'));

        // Step 1 Validation
        if ($custType === 'guest') {
            if ($guestName === '') {
                $this->flash('error', 'Guest owner name is required.');
                $this->redirect('/vetclinic/receptionist/appointments?tab=walkins');
            }
            $targetCustomerId = $this->getOrCreateGuestPlaceholderCustomer();
            $customerDisplayName = $guestName;
        } else {
            if ($registeredCustId <= 0) {
                $this->flash('error', 'Please select a registered customer from search suggestions.');
                $this->redirect('/vetclinic/receptionist/appointments?tab=walkins');
            }
            $cCheck = $this->db->prepare("SELECT customer_id, first_name, last_name, phone FROM customer WHERE customer_id = ? AND customer_status = 'active'");
            $cCheck->execute([$registeredCustId]);
            $cRow = $cCheck->fetch();
            if (!$cRow) {
                $this->flash('error', 'Selected registered customer was not found.');
                $this->redirect('/vetclinic/receptionist/appointments?tab=walkins');
            }
            $targetCustomerId = $registeredCustId;
            $customerDisplayName = trim($cRow['first_name'] . ' ' . $cRow['last_name']);
        }

        // Step 2 & 3 Validation: Pets and Reason for Visit / Chief Complaint
        $rawPets = $_POST['pets'] ?? [];
        if (!is_array($rawPets) || empty($rawPets)) {
            $this->flash('error', 'At least one pet and a reason for visit / chief complaint are required.');
            $this->redirect('/vetclinic/receptionist/appointments?tab=walkins');
        }

        $allowedSpecies = ['Dog', 'Cat', 'Bird', 'Other'];
        $processedPets = [];
        $complaintSummaryParts = [];
        $petOrderNum = 0;

        foreach ($rawPets as $pData) {
            if (!is_array($pData)) {
                continue;
            }
            $petOrderNum++;
            $pName = trim((string)($pData['name'] ?? ''));
            $pSpecies = trim((string)($pData['species'] ?? 'Dog'));
            if (!in_array($pSpecies, $allowedSpecies, true)) {
                $pSpecies = 'Dog';
            }
            $pBreed = trim((string)($pData['breed'] ?? ''));
            $rawPetId = trim((string)($pData['pet_id'] ?? ''));
            $existingPetId = ($rawPetId !== '' && ctype_digit($rawPetId)) ? (int)$rawPetId : 0;
            $chiefComplaint = trim((string)($pData['chief_complaint'] ?? ''));

            if (mb_strlen($pName) > 100) {
                $pName = mb_substr($pName, 0, 100);
            }
            if (mb_strlen($pBreed) > 100) {
                $pBreed = mb_substr($pBreed, 0, 100);
            }

            $isNewUnregisteredPet = false;
            if ($custType === 'registered') {
                if ($existingPetId > 0) {
                    $petCheck = $this->db->prepare("SELECT pet_id, pet_name, species, breed FROM pet WHERE pet_id = ? AND customer_id = ? AND pet_status = 'active'");
                    $petCheck->execute([$existingPetId, $targetCustomerId]);
                    $pRow = $petCheck->fetch();
                    if (!$pRow) {
                        $this->flash('error', "Pet entry #$petOrderNum does not belong to the selected registered customer.");
                        $this->redirect('/vetclinic/receptionist/appointments?tab=walkins');
                    }
                    $finalPetId = $existingPetId;
                    $pName = (string)$pRow['pet_name'];
                    $pSpecies = (string)$pRow['species'];
                    $pBreed = (string)($pRow['breed'] ?? '');
                } else {
                    // Registered customer has no pets on file or pet is unregistered: allow receptionist to input pet info
                    if ($pName === '') {
                        $this->flash('error', "Please select a registered pet or provide the unregistered pet's name for pet #$petOrderNum.");
                        $this->redirect('/vetclinic/receptionist/appointments?tab=walkins');
                    }
                    $finalPetId = 0; // Created inside transaction under $targetCustomerId
                    $isNewUnregisteredPet = true;
                }
            } else {
                if ($pName === '') {
                    $this->flash('error', "Please provide a name for guest pet #$petOrderNum.");
                    $this->redirect('/vetclinic/receptionist/appointments?tab=walkins');
                }
                $finalPetId = 0; // Created/resolved inside transaction under guest placeholder customer
                $isNewUnregisteredPet = true;
            }

            if ($chiefComplaint === '') {
                $this->flash('error', "Please enter the reason for visit / chief complaint for pet: $pName.");
                $this->redirect('/vetclinic/receptionist/appointments?tab=walkins');
            }
            if (mb_strlen($chiefComplaint) > 500) {
                $this->flash('error', "Reason for visit / chief complaint for $pName must be 500 characters or fewer.");
                $this->redirect('/vetclinic/receptionist/appointments?tab=walkins');
            }

            $complaintSummaryParts[] = count($rawPets) > 1 ? ($pName . ': ' . $chiefComplaint) : $chiefComplaint;
            $processedPets[] = [
                'pet_id' => $finalPetId,
                'is_new_pet' => $isNewUnregisteredPet,
                'name' => $pName,
                'species' => $pSpecies,
                'breed' => $pBreed,
                'chief_complaint' => $chiefComplaint,
            ];
        }

        if (empty($processedPets)) {
            $this->flash('error', 'At least one pet and a reason for visit / chief complaint are required.');
            $this->redirect('/vetclinic/receptionist/appointments?tab=walkins');
        }

        // Ignore any client-supplied date/time: auto-stamp server-side UTC arrival time
        $settings = VetClinicalSettingsService::getSettings($this->db);
        $clinicTz = (string)$settings['timezone'];
        $arrivedAtUtc = VetClinicalSettingsService::utcNow();
        $arrivalLocalDate = VetClinicalSettingsService::clinicDateFromUtc($arrivedAtUtc, $clinicTz);
        $arrivalLocalFormatted = VetClinicalSettingsService::formatForClinic($arrivedAtUtc, $clinicTz, 'g:i A');

        $checkedInStatusId = (int)$this->db->query("SELECT appointment_status_id FROM appointment_status WHERE status_name = 'Checked-In' LIMIT 1")->fetchColumn();
        if ($checkedInStatusId <= 0) {
            $this->flash('error', 'Appointment status "Checked-In" is not configured.');
            $this->redirect('/vetclinic/receptionist/appointments?tab=walkins');
        }
        $chiefComplaintCombined = implode(' | ', $complaintSummaryParts);
        $branchId = Units::mainBranchId($unitId);

        $this->db->beginTransaction();
        try {
            // Resolve or create any new/unregistered pets atomically inside the transaction
            foreach ($processedPets as &$p) {
                if (!empty($p['is_new_pet']) || (int)$p['pet_id'] <= 0) {
                    if ($custType === 'registered') {
                        $p['pet_id'] = $this->getOrCreateRegisteredCustomerPet(
                            $targetCustomerId,
                            (string)$p['name'],
                            (string)$p['species'],
                            (string)$p['breed']
                        );
                    } else {
                        $p['pet_id'] = $this->getOrCreateGuestPlaceholderPet(
                            $targetCustomerId,
                            (string)$p['name'],
                            (string)$p['species'],
                            (string)$p['breed']
                        );
                    }
                }
            }
            unset($p);

            // Strict Single-Open-Visit Invariant: block walk-in creation if any pet has an open Unit-2 Visit
            foreach ($processedPets as $pCheck) {
                $openVisit = \App\Services\VetClinicalWorkflowService::getActiveOpenVisitForPatient($this->db, (int)$pCheck['pet_id'], true);
                if ($openVisit !== null) {
                    $this->db->rollBack();
                    $conflictMsg = \App\Services\VetClinicalWorkflowService::OPEN_VISIT_BOOKING_CONFLICT_MSG;
                    if ($this->isAsyncJsonRequest() || str_contains(strtolower((string)($_SERVER['HTTP_ACCEPT'] ?? '')), 'application/json')) {
                        $this->respondJsonPayload([
                            'ok' => false,
                            'code' => 409,
                            'error' => $conflictMsg,
                            'open_visit' => $openVisit,
                        ], 409);
                    }
                    http_response_code(409);
                    $this->render('errors/error', [
                        'title' => '409 Conflict — Active Visit Open',
                        'code' => 409,
                        'message' => $conflictMsg,
                    ]);
                    return;
                }
            }

            // Store walk-in details & chief complaint in structured notes payload
            $notesPayload = [
                'walk_in' => true,
                'customer_type' => $custType,
                'customer_name' => $customerDisplayName,
                'customer_phone' => $custType === 'guest' ? $guestPhone : '',
                'booked_by_employee_id' => $empId,
                'booked_by_role' => 'RECEPTIONIST',
                'chief_complaint' => $chiefComplaintCombined,
                'reason_for_visit' => $chiefComplaintCombined,
                'receptionist_notes' => $walkInNotes,
                'pet_complaints' => array_map(static function (array $p): array {
                    return [
                        'pet_id' => (int)$p['pet_id'],
                        'name' => (string)$p['name'],
                        'chief_complaint' => (string)$p['chief_complaint'],
                    ];
                }, $processedPets),
                'guest_pets' => $custType === 'guest' ? $processedPets : [],
            ];
            $notesEncoded = json_encode($notesPayload, JSON_UNESCAPED_SLASHES);

            // Insert into appointment table as an auto-Checked-In unclaimed walk-in (off the scheduled calendar)
            $insAppt = $this->db->prepare(
                "INSERT INTO appointment (
                    business_unit_id, branch_id, customer_id, appointment_status_id, appointment_type,
                    is_walk_in, walk_in_arrived_at, walk_in_claimed_at, walk_in_claimed_by_employee_id,
                    checked_in_at, checked_in_by_user_id, checked_in_by_employee_id,
                    preferred_date, preferred_time, appointment_begin, appointment_end, notes, created_at, updated_at
                 ) VALUES (?, ?, ?, ?, 'medical', 1, ?, NULL, NULL, ?, ?, ?, ?, NULL, NULL, NULL, ?, NOW(), NOW())"
            );
            $insAppt->execute([
                $unitId,
                $branchId,
                $targetCustomerId,
                $checkedInStatusId,
                $arrivedAtUtc,
                $arrivedAtUtc,
                $uid > 0 ? $uid : null,
                ($empId !== null && $empId > 0) ? $empId : null,
                $arrivalLocalDate,
                $notesEncoded,
            ]);
            $newApptId = (int)$this->db->lastInsertId();

            // Link pets (clinician & consultation start are assigned when a Nurse or Vet claims the walk-in)
            $insAp = $this->db->prepare("INSERT INTO appointment_pet (appointment_id, pet_id) VALUES (?, ?)");
            foreach ($processedPets as $p) {
                $insAp->execute([$newApptId, (int)$p['pet_id']]);
            }

            Audit::record(
                $this->db,
                'vetclinic.appointment.walkin',
                "Checked in walk-in medical appointment #$newApptId for $customerDisplayName into Walk-in Queue (arrived UTC: $arrivedAtUtc).",
                $unitId,
                $uid,
                $empId,
                null,
                'Checked-In',
                'appointment',
                $newApptId
            );
            $this->db->commit();
            $this->flash('success', "Walk-in #$newApptId checked in at {$arrivalLocalFormatted} and added to the Walk-in Queue.");
        } catch (\Throwable $e) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            $this->flash('error', 'Failed to register walk-in: ' . $e->getMessage());
        }

        $this->redirect('/vetclinic/receptionist/appointments?tab=walkins');
    }

    /**
     * Cancel a still-waiting walk-in from the Receptionist Walk-in Queue.
     * Walk-in appointments can NEVER be marked as No-Show (strict 422 rejection).
     */
    public function cancelWalkIn(int $id): void
    {
        [$uid, $empId, $unitId] = $this->checkVetReceptionist();
        CSRF::check();
        $this->requireAttendanceForBusinessAction((int)$empId, (int)$unitId);

        $rawStatus = trim((string)$this->post('status', 'Cancelled'));
        $reason = trim((string)$this->post('reason'));

        $res = VetWalkInQueueService::cancelWaitingWalkIn($this->db, $id, $uid, $empId, $rawStatus, $reason);
        if (!$res['ok']) {
            $code = (int)($res['code'] ?? 422);
            $errMsg = (string)($res['error'] ?? 'Could not update waiting walk-in.');
            if ($this->isAsyncJsonRequest() || str_contains(strtolower((string)($_SERVER['HTTP_ACCEPT'] ?? '')), 'application/json')) {
                $this->json(['ok' => false, 'code' => $code, 'error' => $errMsg], $code);
            }
            if ($code === 422) {
                http_response_code(422);
                $this->render('errors/error', [
                    'title' => '422 Unprocessable Entity',
                    'code' => 422,
                    'message' => $errMsg,
                ]);
                return;
            }
            $this->flash('error', $errMsg);
        } else {
            $this->flash('info', "Walk-in #$id has been marked as Cancelled.");
        }

        $this->redirect('/vetclinic/receptionist/appointments?tab=walkins');
    }

    /**
     * Mark a Confirmed scheduled Veterinary Clinic appointment as Checked-In.
     */
    public function checkInAppointment(int $id): void
    {
        [$uid, $empId, $unitId] = $this->checkVetReceptionist();
        CSRF::check();
        $this->requireAttendanceForBusinessAction((int)$empId, (int)$unitId);

        $res = \App\Services\VeterinarianClinicalService::checkInAppointment($this->db, $id, $uid, $empId);
        $wantsJson = $this->isAsyncJsonRequest() || str_contains(strtolower((string)($_SERVER['HTTP_ACCEPT'] ?? '')), 'application/json');

        if (!$res['ok']) {
            $code = (int)($res['code'] ?? 422);
            $errMsg = (string)($res['error'] ?? 'Could not check in appointment.');
            if ($wantsJson) {
                $this->json(['ok' => false, 'code' => $code, 'error' => $errMsg], $code);
            }
            if ($code === 422) {
                http_response_code(422);
                $this->render('errors/error', [
                    'title' => '422 Unprocessable Entity',
                    'code' => 422,
                    'message' => $errMsg,
                ]);
                return;
            }
            $this->flash('error', $errMsg);
        } else {
            if ($wantsJson) {
                $this->json(['ok' => true, 'status' => 'Checked-In', 'appointment_id' => $id]);
            }
            $this->flash('success', "Appointment #$id marked as Checked-In.");
        }

        $returnTo = trim((string)$this->post('return_to'));
        if ($returnTo !== '' && str_starts_with($returnTo, '/vetclinic/receptionist')) {
            $this->redirect($returnTo);
        }
        $this->redirect('/vetclinic/receptionist/appointments?tab=calendar&select=' . $id);
    }

    /**
     * Mark a Confirmed scheduled (non-walk-in) Veterinary Clinic appointment as No-Show.
     * Walk-in appointments are strictly rejected with 422.
     */
    public function markNoShow(int $id): void
    {
        [$uid, $empId, $unitId] = $this->checkVetReceptionist();
        CSRF::check();
        $this->requireAttendanceForBusinessAction((int)$empId, (int)$unitId);

        $reason = trim((string)$this->post('no_show_reason', $this->post('reason', '')));
        $res = \App\Services\VeterinarianClinicalService::markNoShow($this->db, $id, $uid, $empId, $reason);
        $wantsJson = $this->isAsyncJsonRequest() || str_contains(strtolower((string)($_SERVER['HTTP_ACCEPT'] ?? '')), 'application/json');

        if (!$res['ok']) {
            $code = (int)($res['code'] ?? 422);
            $errMsg = (string)($res['error'] ?? 'Could not mark appointment as No-Show.');
            if ($wantsJson) {
                $this->json(['ok' => false, 'code' => $code, 'error' => $errMsg], $code);
            }
            if ($code === 422) {
                http_response_code(422);
                $this->render('errors/error', [
                    'title' => '422 Unprocessable Entity',
                    'code' => 422,
                    'message' => $errMsg,
                ]);
                return;
            }
            $this->flash('error', $errMsg);
        } else {
            if ($wantsJson) {
                $this->json(['ok' => true, 'status' => 'No-Show', 'appointment_id' => $id]);
            }
            $this->flash('info', "Appointment #$id marked as No-Show.");
        }

        $returnTo = trim((string)$this->post('return_to'));
        if ($returnTo !== '' && str_starts_with($returnTo, '/vetclinic/receptionist')) {
            $this->redirect($returnTo);
        }
        $this->redirect('/vetclinic/receptionist/appointments?tab=calendar');
    }

    /**
     * 3. BILLING PAGE:
     * - Upcoming / Ongoing Appointments card (including Completed awaiting payment).
     * - Recently Completed & Settled Appointments card (with View Receipt).
     * - Two-Column Consultation Reference + Hybrid Invoice Builder modal.
     */
    public function billing(): void
    {
        [$uid, , $unitId] = $this->checkVetReceptionist();

        // 1. Ongoing / In-Progress Appointments (and Completed awaiting payment)
        $ongoingStmt = $this->db->prepare(
            "SELECT a.appointment_id, a.preferred_date, a.preferred_time, a.appointment_begin, a.appointment_end,
                    a.notes, st.status_name,
                    c.customer_id, c.first_name, c.last_name, c.phone,
                    si.invoice_id, si.invoice_status, si.total_amount AS invoice_total,
                    si.services_subtotal, si.medications_subtotal
             FROM appointment a
             JOIN appointment_status st ON st.appointment_status_id = a.appointment_status_id
             JOIN customer c ON c.customer_id = a.customer_id
             LEFT JOIN service_invoice si ON si.appointment_id = a.appointment_id
             WHERE a.business_unit_id = ?
               AND (
                   st.status_name = 'In Progress'
                   OR (st.status_name = 'Completed' AND (si.invoice_status IS NULL OR si.invoice_status != 'paid'))
                   OR (st.status_name = 'Confirmed' AND a.preferred_date = CURDATE())
               )
             ORDER BY a.preferred_date DESC, a.appointment_id DESC"
        );
        $ongoingStmt->execute([$unitId]);
        $rawOngoing = $ongoingStmt->fetchAll();

        $ongoingAppointments = [];
        foreach ($rawOngoing as $row) {
            $hydrated = $this->hydrateAppointmentDetails($row);
            $hydrated['invoice_total'] = round((float)($row['invoice_total'] ?? 0), 2);
            $ongoingAppointments[] = $hydrated;
        }

        // 2. Recently Completed & Settled Appointments (includes waived ₱0.00 settled invoices)
        $completedStmt = $this->db->prepare(
            "SELECT a.appointment_id, a.preferred_date, a.preferred_time, a.appointment_begin, a.appointment_end,
                    a.notes, st.status_name,
                    c.customer_id, c.first_name, c.last_name, c.phone,
                    si.invoice_id, si.invoice_status, si.total_amount AS invoice_total,
                    si.services_subtotal, si.medications_subtotal,
                    si.is_waived, si.waiver_reason, si.invoice_date,
                    CONCAT(eb.first_name, ' ', eb.last_name) AS billed_by_name,
                    p.payment_method, p.amount AS paid_amount, p.payment_date
             FROM appointment a
             JOIN appointment_status st ON st.appointment_status_id = a.appointment_status_id
             JOIN customer c ON c.customer_id = a.customer_id
             JOIN service_invoice si ON si.appointment_id = a.appointment_id
             LEFT JOIN employee eb ON eb.employee_id = si.billed_by_employee_id
             LEFT JOIN payment p ON p.invoice_id = si.invoice_id
                                AND p.payment_type = 'payment'
                                AND p.payment_status = 'completed'
             WHERE a.business_unit_id = ?
               AND si.invoice_status = 'paid'
             ORDER BY COALESCE(p.payment_date, si.invoice_date, si.updated_at, a.updated_at) DESC
             LIMIT 15"
        );
        $completedStmt->execute([$unitId]);
        $rawCompleted = $completedStmt->fetchAll();

        $recentlyCompleted = [];
        foreach ($rawCompleted as $row) {
            $hydrated = $this->hydrateAppointmentDetails($row);
            $hydrated['total_amount'] = round((float)($row['invoice_total'] ?? 0), 2);
            $hydrated['services_subtotal'] = round((float)($row['services_subtotal'] ?? 0), 2);
            $hydrated['medications_subtotal'] = round((float)($row['medications_subtotal'] ?? 0), 2);
            $hydrated['is_waived'] = (int)($row['is_waived'] ?? 0) === 1;
            $hydrated['waiver_reason'] = (string)($row['waiver_reason'] ?? '');
            $hydrated['billed_by_name'] = trim((string)($row['billed_by_name'] ?? ''));
            $recentlyCompleted[] = $hydrated;
        }

        $medicalServices = VetClinicBillingService::listActiveMedicalServices($this->db);

        $this->render('vetclinic_receptionist/billing', [
            'title' => 'Billing · Veterinary Clinic Receptionist',
            'ongoingAppointments' => $ongoingAppointments,
            'recentlyCompleted' => $recentlyCompleted,
            'medicalServices' => $medicalServices,
        ]);
    }

    /**
     * Search Unpaid Unit-2 Appointments for Billing via AJAX.
     */
    public function searchBillingAppointments(): void
    {
        $this->checkVetReceptionist();

        $type = $this->get('type') === 'walkin' ? 'walkin' : 'reserved';
        $q = trim((string)$this->get('q'));

        $sql = "SELECT a.appointment_id, a.preferred_date, a.preferred_time, a.appointment_begin, a.appointment_end,
                       a.notes, a.is_walk_in, st.status_name, c.customer_id, c.first_name, c.last_name, c.phone,
                       si.invoice_id, si.invoice_status, si.total_amount AS invoice_total
                FROM appointment a
                JOIN appointment_status st ON st.appointment_status_id = a.appointment_status_id
                JOIN customer c ON c.customer_id = a.customer_id
                LEFT JOIN service_invoice si ON si.appointment_id = a.appointment_id
                WHERE a.business_unit_id = ?
                  AND st.status_name NOT IN ('Cancelled', 'Rejected', 'No-Show', 'Expired')
                  AND (si.invoice_status IS NULL OR si.invoice_status != 'paid')";

        $params = [self::UNIT_ID];

        if ($type === 'walkin') {
            $sql .= " AND a.is_walk_in = 1";
            if ($q !== '') {
                $sql .= " AND (a.notes LIKE ? OR c.first_name LIKE ? OR c.last_name LIKE ? OR a.appointment_id = ?)";
                $like = '%' . $q . '%';
                $params[] = $like;
                $params[] = $like;
                $params[] = $like;
                $params[] = ctype_digit($q) ? (int)$q : 0;
            }
        } else {
            $sql .= " AND a.is_walk_in = 0";
            if ($q !== '') {
                if (preg_match('/#(\d+)/', $q, $m)) {
                    $sql .= " AND (c.customer_id = ? OR a.appointment_id = ?)";
                    $params[] = (int)$m[1];
                    $params[] = (int)$m[1];
                } elseif (ctype_digit($q)) {
                    $sql .= " AND (a.appointment_id = ? OR c.customer_id = ?)";
                    $params[] = (int)$q;
                    $params[] = (int)$q;
                } else {
                    $sql .= " AND (c.first_name LIKE ? OR c.last_name LIKE ? OR CONCAT(c.first_name, ' ', c.last_name) LIKE ?)";
                    $like = '%' . $q . '%';
                    $params[] = $like;
                    $params[] = $like;
                    $params[] = $like;
                }
            }
        }

        $sql .= " ORDER BY a.preferred_date DESC, a.appointment_id DESC LIMIT 20";

        $stmt = $this->db->prepare($sql);
        $stmt->execute($params);
        $rows = $stmt->fetchAll();

        $results = [];
        foreach ($rows as $r) {
            $hydrated = $this->hydrateAppointmentDetails($r);
            $hydrated['total_amount'] = round((float)($r['invoice_total'] ?? 0), 2);
            $results[] = $hydrated;
        }

        $this->json(['ok' => true, 'appointments' => $results]);
    }

    /**
     * Get Appointment Billing Builder Data (Consultation Reference + Draft/Paid Invoice + Medical Services Catalog).
     */
    public function billingAppointmentDetails(int $id): void
    {
        $this->checkVetReceptionist();

        $stmt = $this->db->prepare(
            "SELECT a.appointment_id, a.preferred_date, a.preferred_time, a.appointment_begin, a.appointment_end,
                    a.notes, st.status_name, c.customer_id, c.first_name, c.last_name, c.phone,
                    si.invoice_id, si.invoice_status
             FROM appointment a
             JOIN appointment_status st ON st.appointment_status_id = a.appointment_status_id
             JOIN customer c ON c.customer_id = a.customer_id
             LEFT JOIN service_invoice si ON si.appointment_id = a.appointment_id
             WHERE a.appointment_id = ? AND a.business_unit_id = ?"
        );
        $stmt->execute([$id, self::UNIT_ID]);
        $row = $stmt->fetch();

        if (!$row) {
            $this->json(['ok' => false, 'error' => 'Appointment not found in Veterinary Clinic.'], 404);
        }

        $hydrated = $this->hydrateAppointmentDetails($row);
        $consultationRef = VetClinicBillingService::loadConsultationReference($this->db, $id);
        $invoice = VetClinicBillingService::loadInvoiceState($this->db, $id);
        $medicalServices = VetClinicBillingService::listActiveMedicalServices($this->db);

        $isPaid = !empty($invoice['is_paid']);
        $receipt = $isPaid ? VetClinicBillingService::loadReceipt($this->db, $id) : null;

        $this->json([
            'ok' => true,
            'already_paid' => $isPaid,
            'appointment' => $hydrated,
            'consultation_reference' => $consultationRef,
            'invoice' => $invoice,
            'medical_services' => $medicalServices,
            'receipt' => $receipt,
        ]);
    }

    /**
     * Save Draft Line Items for a Unit-2 Hybrid Invoice (AJAX JSON POST).
     * Rejects PAID invoices with 409 Conflict.
     */
    public function saveBillingDraft(int $id): void
    {
        [$uid, $empId, $unitId] = $this->checkVetReceptionist();
        CSRF::check();
        $this->requireAttendanceForBusinessAction((int)$empId, (int)$unitId);

        $payload = $this->parseBillingRequestPayload();
        $rawItems = is_array($payload['items'] ?? null) ? $payload['items'] : [];

        $res = VetClinicBillingService::saveDraft($this->db, $id, $rawItems, $uid, $empId);
        $this->json($res, (int)($res['code'] ?? ($res['ok'] ? 200 : 422)));
    }

    /**
     * View / Print Separated Receipt for a Unit-2 Settled Invoice.
     */
    public function billingReceipt(int $id): void
    {
        $this->checkVetReceptionist();

        $receipt = VetClinicBillingService::loadReceipt($this->db, $id);
        if ($receipt === null) {
            $this->json(['ok' => false, 'error' => 'Receipt not found for this Veterinary Clinic appointment.'], 404);
        }

        $this->json(['ok' => true, 'receipt' => $receipt]);
    }

    /**
     * Settle Hybrid Unit-2 Invoice & Mark Paid:
     * - Enforces checked-in Receptionist gate & CSRF.
     * - Server-locks SERVICE prices from Medical Services Catalog (ignores client prices).
     * - Validates MEDICATION manual prices and recomputes all subtotals & Grand Total.
     * - Enforces Zero-Total Waiver guardrail (waiver checkbox + non-empty reason required for ₱0.00).
     * - Rejects already PAID invoices with 409 Conflict.
     */
    public function settleBilling(): void
    {
        [$uid, $empId, $unitId] = $this->checkVetReceptionist();
        CSRF::check();
        $this->requireAttendanceForBusinessAction((int)$empId, (int)$unitId);

        $payload = $this->parseBillingRequestPayload();
        $apptId = (int)($payload['appointment_id'] ?? 0);

        $expectsJson = $this->isAsyncJsonRequest()
            || str_contains(strtolower((string)($_SERVER['HTTP_ACCEPT'] ?? '')), 'application/json')
            || str_contains(strtolower((string)($_SERVER['CONTENT_TYPE'] ?? '')), 'application/json');

        if ($apptId <= 0) {
            if ($expectsJson) {
                $this->json(['ok' => false, 'code' => 422, 'error' => 'A valid appointment_id is required.'], 422);
            }
            $this->flash('error', 'A valid appointment is required to settle billing.');
            $this->redirect('/vetclinic/receptionist/billing');
        }

        $res = VetClinicBillingService::settleInvoice($this->db, $apptId, $payload, $uid, $empId);

        if ($expectsJson) {
            $this->json($res, (int)($res['code'] ?? ($res['ok'] ? 200 : 422)));
        }

        if (!$res['ok']) {
            $code = (int)($res['code'] ?? 422);
            if ($code === 409) {
                http_response_code(409);
                $this->render('errors/error', [
                    'title' => '409 Conflict — Invoice Already Paid',
                    'code' => 409,
                    'message' => (string)($res['error'] ?? 'Invoice is already paid and locked.'),
                ]);
                return;
            }
            $this->flash('error', (string)($res['error'] ?? 'Failed to settle billing.'));
            $this->redirect('/vetclinic/receptionist/billing');
        }

        $inv = $res['invoice'] ?? [];
        if (!empty($inv['is_waived'])) {
            $this->flash('success', "Invoice for appointment #{$apptId} settled as WAIVED (₱0.00).");
        } else {
            $this->flash('success', 'Payment of ₱' . number_format((float)($inv['total_amount'] ?? 0), 2) . " for appointment #{$apptId} settled successfully.");
        }
        $this->redirect('/vetclinic/receptionist/billing');
    }

    /**
     * Parse JSON or form-encoded payload for billing endpoints.
     *
     * @return array<string, mixed>
     */
    private function parseBillingRequestPayload(): array
    {
        $contentType = strtolower((string)($_SERVER['CONTENT_TYPE'] ?? ''));
        if (str_contains($contentType, 'application/json')) {
            $raw = file_get_contents('php://input');
            $decoded = is_string($raw) ? json_decode($raw, true) : null;
            if (is_array($decoded)) {
                return $decoded;
            }
        }

        $data = $_POST;
        if (isset($data['items']) && is_string($data['items'])) {
            $decodedItems = json_decode($data['items'], true);
            if (is_array($decodedItems)) {
                $data['items'] = $decodedItems;
            }
        }
        return $data;
    }

    /**
     * 4. RECORDS PAGE:
     * - Only PENDING_PAYMENT and COMPLETED appointments.
     * - Filters: All, Pending Payment, Completed.
     * - Table view with Detail Modal.
     * - STRICT SERVER-SIDE RESTRICTION: No clinical data (diagnosis, SOAP notes, exam findings, prescriptions) exposed!
     */
    public function records(): void
    {
        [$uid, , $unitId] = $this->checkVetReceptionist();

        $filter = strtolower(trim((string)$this->get('status', 'all')));
        $search = trim((string)$this->get('q', ''));

        $sql = "SELECT a.appointment_id, a.preferred_date, a.preferred_time, a.appointment_begin, a.appointment_end,
                       a.created_at, a.notes, st.status_name,
                       c.customer_id, c.first_name, c.last_name, c.phone,
                       si.invoice_id, si.invoice_status, si.total_amount AS invoice_total,
                       p.payment_method, p.amount AS paid_amount
                FROM appointment a
                JOIN appointment_status st ON st.appointment_status_id = a.appointment_status_id
                JOIN customer c ON c.customer_id = a.customer_id
                LEFT JOIN service_invoice si ON si.appointment_id = a.appointment_id
                LEFT JOIN payment p ON p.invoice_id = si.invoice_id
                WHERE a.business_unit_id = ?
                  AND st.status_name IN ('Completed', 'In Progress')";

        $params = [$unitId];

        if ($filter === 'pending_payment' || $filter === 'pending payment') {
            $sql .= " AND (si.invoice_status IS NULL OR si.invoice_status != 'paid')";
        } elseif ($filter === 'completed') {
            $sql .= " AND st.status_name = 'Completed' AND si.invoice_status = 'paid'";
        }

        if ($search !== '') {
            $sql .= " AND (a.appointment_id = ? OR c.first_name LIKE ? OR c.last_name LIKE ? OR CONCAT(c.first_name, ' ', c.last_name) LIKE ? OR a.notes LIKE ?)";
            $numSearch = ctype_digit($search) ? (int)$search : 0;
            $likeSearch = '%' . $search . '%';
            $params[] = $numSearch;
            $params[] = $likeSearch;
            $params[] = $likeSearch;
            $params[] = $likeSearch;
            $params[] = $likeSearch;
        }

        $sql .= " ORDER BY a.preferred_date DESC, a.appointment_id DESC LIMIT 50";

        $stmt = $this->db->prepare($sql);
        $stmt->execute($params);
        $rawRecords = $stmt->fetchAll();

        $records = [];
        foreach ($rawRecords as $row) {
            $hydrated = $this->hydrateAppointmentDetails($row);
            $breakdown = $this->calculateBillingBreakdown((int)$row['appointment_id']);
            $hydrated['total_amount'] = $breakdown['total'];
            $records[] = $hydrated;
        }

        $this->render('vetclinic_receptionist/records', [
            'title' => 'Records · Veterinary Clinic Receptionist',
            'records' => $records,
            'currentFilter' => $filter,
            'searchQuery' => $search,
        ]);
    }

    /**
     * Record Administrative Details via AJAX:
     * Exposes strictly administrative and billing data. Enforces server-side clinical restriction.
     */
    public function recordDetails(int $id): void
    {
        $this->checkVetReceptionist();

        $stmt = $this->db->prepare(
            "SELECT a.appointment_id, a.preferred_date, a.preferred_time, a.appointment_begin, a.appointment_end,
                    a.created_at, a.notes, st.status_name,
                    c.customer_id, c.first_name, c.last_name, c.phone, ua.email,
                    si.invoice_id, si.invoice_status, si.total_amount AS invoice_total,
                    p.payment_method, p.amount AS paid_amount, p.payment_date
             FROM appointment a
             JOIN appointment_status st ON st.appointment_status_id = a.appointment_status_id
             JOIN customer c ON c.customer_id = a.customer_id
             LEFT JOIN user_account ua ON ua.user_account_id = c.user_account_id
             LEFT JOIN service_invoice si ON si.appointment_id = a.appointment_id
             LEFT JOIN payment p ON p.invoice_id = si.invoice_id
             WHERE a.appointment_id = ? AND a.business_unit_id = ?"
        );
        $stmt->execute([$id, self::UNIT_ID]);
        $row = $stmt->fetch();

        if (!$row) {
            $this->json(['ok' => false, 'error' => 'Record not found.'], 404);
        }

        $hydrated = $this->hydrateAppointmentDetails($row);
        $breakdown = $this->calculateBillingBreakdown($id);
        $hydrated['billing_breakdown'] = $breakdown;
        $hydrated['total_amount'] = $breakdown['total'];

        // Extract metadata for booked_by and billed_by
        $notesRaw = (string)($row['notes'] ?? '');
        $bookedBy = 'System / Online Booking';
        $billedBy = '—';
        $paymentReceived = (float)($row['paid_amount'] ?? 0);
        $change = 0.0;
        $paymentMethod = (string)($row['payment_method'] ?? '—');

        if (preg_match('/\{"walk_in":true.*?"booked_by_employee_id":(\d+)/', $notesRaw, $bm)) {
            $bEmpId = (int)$bm[1];
            $bEmpStmt = $this->db->prepare("SELECT CONCAT(first_name, ' ', last_name, ' (', position, ')') FROM employee WHERE employee_id = ?");
            $bEmpStmt->execute([$bEmpId]);
            $bName = $bEmpStmt->fetchColumn();
            if ($bName) {
                $bookedBy = $bName;
            }
        }

        if (preg_match('/"billed_by_employee_id":(\d+)/', $notesRaw, $bbm)) {
            $bldEmpId = (int)$bbm[1];
            $bldEmpStmt = $this->db->prepare("SELECT CONCAT(first_name, ' ', last_name, ' (', position, ')') FROM employee WHERE employee_id = ?");
            $bldEmpStmt->execute([$bldEmpId]);
            $bldName = $bldEmpStmt->fetchColumn();
            if ($bldName) {
                $billedBy = $bldName;
            }
        }

        if (preg_match('/"payment_received":([\d.]+)/', $notesRaw, $prm)) {
            $paymentReceived = (float)$prm[1];
        }
        if (preg_match('/"change":([\d.]+)/', $notesRaw, $chm)) {
            $change = (float)$chm[1];
        }
        if (preg_match('/"payment_method":"([^"]+)"/', $notesRaw, $pmm)) {
            $paymentMethod = $pmm[1];
        }

        $hydrated['admin_meta'] = [
            'booked_by' => $bookedBy,
            'billed_by' => $billedBy,
            'booking_date' => date('M j, Y g:i A', strtotime($row['created_at'])),
            'completion_date' => !empty($row['appointment_end']) ? date('M j, Y g:i A', strtotime($row['appointment_end'])) : (!empty($row['payment_date']) ? date('M j, Y g:i A', strtotime($row['payment_date'])) : '—'),
            'payment_method' => strtoupper($paymentMethod),
            'payment_received' => $paymentReceived,
            'change' => $change,
        ];

        $this->json(['ok' => true, 'record' => $hydrated]);
    }

    /**
     * 5. EMPLOYEES PAGE:
     * - Read-only personnel directory for Veterinary Clinic.
     * - Name/email search and work-presence filter.
     */
    public function employees(): void
    {
        [$uid, , $unitId] = $this->checkVetReceptionist();
        $partialTarget = $this->requestedAsyncRegion(['vetclinic-receptionist-employees-results']);

        \App\Services\EmployeeAttendanceService::reconcileExpiredShifts($this->db);
        $todayManila = \App\Models\EmployeeDirectory::todayManilaDate();
        $attJoin = \App\Models\EmployeeDirectory::attendanceJoinSql('e', 'ea_today');
        $workStatusExpr = \App\Models\EmployeeDirectory::workStatusSql('e', 'ua', 'ea_today');

        $q = trim((string)$this->get('q'));
        $wsFilter = \App\Models\EmployeeDirectory::normalizeStatusFilter((string)$this->get('work_status'));
        $requestedPage = Pagination::parsePage($_GET['page'] ?? 1);
        $perPage = 7;

        $fromWhereSql = "FROM employee e
                JOIN user_account ua ON ua.user_account_id = e.user_account_id
                {$attJoin}
                WHERE e.business_unit_id = ?
                  AND ua.is_super_admin = 0";

        $params = [$todayManila, $unitId];

        if ($q !== '') {
            $fromWhereSql .= " AND (e.first_name LIKE ? OR e.last_name LIKE ? OR CONCAT(e.first_name, ' ', e.last_name) LIKE ? OR ua.email LIKE ?)";
            $like = '%' . $q . '%';
            $params[] = $like;
            $params[] = $like;
            $params[] = $like;
            $params[] = $like;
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
            'title' => 'Employees · Veterinary Clinic Receptionist',
            'unitName' => 'Veterinary Clinic',
            'employees' => $employees,
            'totalEmployees' => $totalEmployees,
            'pagination' => $pagination,
            'paginationBasePath' => '/vetclinic/receptionist/employees',
            'paginationQuery' => [
                'q' => $q,
                'work_status' => $wsFilter,
            ],
            'paginationAriaLabel' => 'Veterinary Clinic employees pagination',
            'searchQuery' => $q,
            'workStatusFilter' => $wsFilter,
        ];

        if ($partialTarget === 'vetclinic-receptionist-employees-results') {
            $this->renderPartialView('vetclinic-receptionist-employees-results', 'vetclinic_receptionist/_employees_results', $viewData);
        }

        $this->render('vetclinic_receptionist/employees', $viewData);
    }

    // =========================================================================
    // INTERNAL HELPER METHODS
    // =========================================================================

    /**
     * Fetch Single Current or Upcoming Appointment for TODAY:
     * - 1. Check for most recently started In Progress appointment today.
     * - 2. Otherwise, check for next upcoming Confirmed/Pending appointment scheduled for today.
     * - Only considers today's appointments.
     */
    public function fetchCurrentOrUpcomingAppointment(): ?array
    {
        $row = \App\Services\VetClinicAppointmentQueryService::getCurrentOrUpcomingAppointment($this->db, self::UNIT_ID);
        if (!$row) {
            return null;
        }
        return $this->hydrateAppointmentDetails($row);
    }

    /**
     * Fetch Employees Present for Veterinary Clinic:
     * - Order: On Duty first, then priority Lead/Assoc Vet > Vet Nurse > Vet Assistant > Receptionist
     */
    private function fetchEmployeesPresent(int $unitId): array
    {
        \App\Services\EmployeeAttendanceService::reconcileExpiredShifts($this->db);
        $todayManila = \App\Models\EmployeeDirectory::todayManilaDate();
        $attJoin = \App\Models\EmployeeDirectory::attendanceJoinSql('e', 'ea_today');
        $workStatusExpr = \App\Models\EmployeeDirectory::workStatusSql('e', 'ua', 'ea_today');

        $empStmt = $this->db->prepare(
            "SELECT e.employee_id, e.first_name, e.last_name, e.position, e.phone,
                    {$workStatusExpr} AS work_status,
                    (SELECT COUNT(DISTINCT ap.appointment_id)
                     FROM performed_service ps
                     JOIN appointment_pet ap ON ap.appointment_pet_id = ps.appointment_pet_id
                     JOIN appointment a ON a.appointment_id = ap.appointment_id
                     WHERE ps.performer_employee_id = e.employee_id
                       AND a.preferred_date = CURDATE()
                       AND a.appointment_status_id NOT IN (4, 5)) AS active_assignments
             FROM employee e
             JOIN user_account ua ON ua.user_account_id = e.user_account_id
             {$attJoin}
             WHERE e.business_unit_id = ? AND e.employee_status = 'active'
               AND ua.is_super_admin = 0
             ORDER BY CASE WHEN ({$workStatusExpr}) IN ('Busy', 'Free') THEN 1 ELSE 2 END,
                      FIELD(e.position, 'Lead Veterinarian', 'Lead Vet', 'Associate Veterinarian', 'Associate Vet', 'Veterinary Nurse', 'Vet Nurse', 'Veterinary Assistant', 'Vet Assistant', 'Receptionist', 'Veterinary Receptionist'),
                      e.employee_id ASC"
        );
        $empStmt->execute([$todayManila, $unitId]);
        return $empStmt->fetchAll();
    }

    /**
     * Hydrate appointment details with guest vs registered data, pets, services, and billing status:
     */
    private function hydrateAppointmentDetails(array $appt): array
    {
        $apptId = (int)$appt['appointment_id'];

        // Parse structured notes if present
        $notesRaw = (string)($appt['notes'] ?? '');
        $notesData = json_decode($notesRaw, true);
        $isGuest = is_array($notesData) && !empty($notesData['walk_in']) && ($notesData['customer_type'] ?? '') === 'guest';

        if ($isGuest) {
            $customerName = trim((string)($notesData['customer_name'] ?? 'Walk-in Guest'));
            $customerPhone = trim((string)($notesData['customer_phone'] ?? ''));
            $customerIdDisplay = null; // Strictly NULL for guest
        } else {
            $customerName = trim(($appt['first_name'] ?? '') . ' ' . ($appt['last_name'] ?? ''));
            if ($customerName === '' && !empty($appt['cust_first'])) {
                $customerName = trim($appt['cust_first'] . ' ' . ($appt['cust_last'] ?? ''));
            }
            if ($customerName === '') {
                $customerName = 'Registered Customer';
            }
            $customerPhone = (string)($appt['phone'] ?? ($appt['cust_phone'] ?? ''));
            $customerIdDisplay = !empty($appt['customer_id']) ? (int)$appt['customer_id'] : null;
        }

        // Query Pets
        $petStmt = $this->db->prepare(
            "SELECT p.pet_id, p.pet_name, p.species, p.breed, p.sex, p.weight_kg
             FROM appointment_pet ap
             JOIN pet p ON p.pet_id = ap.pet_id
             WHERE ap.appointment_id = ?
             ORDER BY ap.appointment_pet_id ASC"
        );
        $petStmt->execute([$apptId]);
        $pets = $petStmt->fetchAll();

        $petNames = [];
        $petDetails = [];
        if ($isGuest && !empty($notesData['guest_pets']) && is_array($notesData['guest_pets'])) {
            foreach ($notesData['guest_pets'] as $gp) {
                $pName = trim((string)($gp['name'] ?? 'Pet'));
                $pSpec = trim((string)($gp['species'] ?? 'Dog'));
                $pBreed = trim((string)($gp['breed'] ?? ''));
                $petNames[] = $pName;
                $petDetails[] = [
                    'pet_id' => 0,
                    'name' => $pName,
                    'species' => $pSpec,
                    'breed' => $pBreed,
                    'display' => $pName . ' (' . ($pBreed !== '' ? $pBreed : $pSpec) . ')',
                ];
            }
        } else {
            foreach ($pets as $pt) {
                $pName = (string)$pt['pet_name'];
                $pBreed = trim((string)($pt['breed'] ?? ''));
                $pSpec = (string)($pt['species'] ?? 'Pet');
                $petNames[] = $pName;
                $petDetails[] = [
                    'pet_id' => (int)$pt['pet_id'],
                    'name' => $pName,
                    'species' => $pSpec,
                    'breed' => $pBreed,
                    'display' => $pName . ' (' . ($pBreed !== '' ? $pBreed : $pSpec) . ')',
                ];
            }
        }

        // Load correlated active pet-service occurrences (no Cartesian joins, no cross-pet duration deduplication)
        $serviceOccurrences = AppointmentScheduleValidator::loadActiveServiceOccurrences($this->db, $apptId, true);

        $serviceNames = [];
        $serviceIds = [];
        $totalPrice = 0.0;
        $assignedEmployees = [];
        $primaryPerformerId = null;

        foreach ($serviceOccurrences as $sr) {
            $sid = (int)$sr['service_id'];
            $sName = (string)$sr['service_name'];
            if ($sName !== '' && !in_array($sName, $serviceNames, true)) {
                $serviceNames[] = $sName;
            }
            if (!in_array($sid, $serviceIds, true)) {
                $serviceIds[] = $sid;
            }
            $totalPrice += (float)$sr['price'];

            if (!empty($sr['performer_name'])) {
                $assignedEmployees[$sr['performer_name']] = $sr['performer_name'] . ' (' . ($sr['performer_position'] ?: 'Staff') . ')';
            }
            if ($primaryPerformerId === null && !empty($sr['performer_employee_id'])) {
                $primaryPerformerId = (int)$sr['performer_employee_id'];
            }
        }

        $totalDuration = AppointmentScheduleValidator::sumOccurrenceDurationMinutes($serviceOccurrences, 30);

        // Time coverage calculation
        $prefDate = (string)($appt['preferred_date'] ?? date('Y-m-d'));
        $prefTime = (string)($appt['preferred_time'] ?? '09:00:00');
        if (!empty($appt['appointment_begin'])) {
            $startTs = strtotime((string)$appt['appointment_begin']);
        } else {
            $startTs = strtotime("$prefDate $prefTime");
        }

        if (!empty($appt['appointment_end'])) {
            $endTs = strtotime((string)$appt['appointment_end']);
        } else {
            $endTs = $startTs + ($totalDuration * 60);
        }

        $timeCoverage = date('g:i A', $startTs) . ' - ' . date('g:i A', $endTs);
        $startMinutes = (int)date('H', $startTs) * 60 + (int)date('i', $startTs);
        $endMinutes = (int)date('H', $endTs) * 60 + (int)date('i', $endTs);

        // Status mapping and badge determination
        $rawStatus = (string)($appt['status_name'] ?? 'Pending');
        $invoiceStatus = (string)($appt['invoice_status'] ?? '');

        $statusBadge = 'neutral';
        $displayStatus = $rawStatus;

        if ($rawStatus === 'Confirmed') {
            $statusBadge = 'ok';
        } elseif ($rawStatus === 'Checked-In') {
            $statusBadge = 'info';
        } elseif ($rawStatus === 'In Progress') {
            $statusBadge = 'info';
        } elseif ($rawStatus === 'Completed') {
            if ($invoiceStatus === 'paid') {
                $statusBadge = 'primary';
                $displayStatus = 'Completed';
            } else {
                $statusBadge = 'warn';
                $displayStatus = 'Pending Payment';
            }
        } elseif ($rawStatus === 'Pending') {
            $statusBadge = 'warn';
        } elseif ($rawStatus === 'Awaiting Customer Response') {
            $statusBadge = 'purple';
        } elseif (in_array($rawStatus, ['Rejected', 'Cancelled', 'No-Show'], true)) {
            $statusBadge = 'err';
        }

        // Check if eligible for PENDING_PAYMENT
        $isPendingPayment = false;
        if (($rawStatus === 'Completed' && $invoiceStatus !== 'paid') || ($rawStatus === 'In Progress' && $invoiceStatus !== 'paid')) {
            $displayStatus = 'Pending Payment';
            $statusBadge = 'warn';
            $isPendingPayment = true;
        }

        // Status color mapping for calendar blocks (matching Business Manager)
        if ($rawStatus === 'Confirmed') {
            $colorClass = 'cal-status-green';
            $statusColorName = 'green';
            $badgeClass = 'ok';
        } elseif ($rawStatus === 'Checked-In') {
            $colorClass = 'cal-status-teal';
            $statusColorName = 'teal';
            $badgeClass = 'info';
        } elseif (in_array($rawStatus, ['Cancelled', 'Rejected', 'No-Show'], true)) {
            $colorClass = 'cal-status-red';
            $statusColorName = 'red';
            $badgeClass = 'err';
        } elseif (in_array($rawStatus, ['In Progress', 'Pending', 'Awaiting Customer Response'], true) || $isPendingPayment) {
            $colorClass = 'cal-status-yellow';
            $statusColorName = 'yellow';
            $badgeClass = 'warn';
        } else {
            // Completed -> Transparent
            $colorClass = 'cal-status-transparent';
            $statusColorName = 'transparent';
            $badgeClass = $rawStatus === 'Completed' ? 'ok' : '';
        }

        $chiefComplaint = '';
        $petComplaints = [];
        $displayNotes = $notesRaw;
        $parsedJsonObj = is_array($notesData) ? $notesData : null;
        if ($parsedJsonObj === null && str_starts_with($notesRaw, '{')) {
            $firstLine = trim((string)(preg_split('/\R/', $notesRaw)[0] ?? ''));
            $tryFirst = json_decode($firstLine, true);
            if (is_array($tryFirst)) {
                $parsedJsonObj = $tryFirst;
            }
        }
        if (is_array($parsedJsonObj)) {
            $chiefComplaint = trim((string)($parsedJsonObj['reason_for_visit'] ?? ($parsedJsonObj['chief_complaint'] ?? '')));
            if (!empty($parsedJsonObj['pet_complaints']) && is_array($parsedJsonObj['pet_complaints'])) {
                foreach ($parsedJsonObj['pet_complaints'] as $pc) {
                    if (!is_array($pc)) continue;
                    $cText = trim((string)($pc['chief_complaint'] ?? ''));
                    if ($cText !== '') {
                        $petComplaints[] = [
                            'pet_id' => (int)($pc['pet_id'] ?? 0),
                            'pet_name' => trim((string)($pc['pet_name'] ?? '')),
                            'chief_complaint' => $cText,
                        ];
                    }
                }
            }
            $custNote = trim((string)($parsedJsonObj['customer_notes'] ?? ''));
            $recepNote = trim((string)($parsedJsonObj['receptionist_notes'] ?? ''));
            $displayNotes = $custNote !== '' ? $custNote : $recepNote;
        }

        $appt['is_guest'] = $isGuest;
        $appt['customer_name'] = $customerName;
        $appt['customer_display_name'] = $customerName;
        $appt['customer_id_display'] = $customerIdDisplay;
        $appt['customer_phone'] = $customerPhone;
        $appt['chief_complaint'] = $chiefComplaint;
        $appt['pet_complaints'] = $petComplaints;
        $appt['display_notes'] = $displayNotes;
        $appt['pets'] = $petDetails;
        $appt['pets_summary'] = $petNames ? implode(', ', $petNames) : 'No pet recorded';
        $appt['pet_summary'] = $appt['pets_summary'];
        $appt['service_list'] = $serviceNames;
        $appt['service_ids'] = $serviceIds;
        $appt['services_summary'] = $serviceNames ? implode(', ', $serviceNames) : 'General Medical Examination';
        $appt['duration_minutes'] = $totalDuration;
        $appt['time_coverage'] = $timeCoverage;
        $appt['start_time_formatted'] = date('g:i A', $startTs);
        $appt['end_time_formatted'] = date('g:i A', $endTs);
        $appt['start_minutes'] = $startMinutes;
        $appt['end_minutes'] = $endMinutes;
        $appt['display_status'] = $displayStatus;
        $appt['status_badge_class'] = $statusBadge;
        $appt['color_class'] = $colorClass;
        $appt['status_color_name'] = $statusColorName;
        $appt['badge_class'] = $badgeClass;
        $isUnconfirmedRequest = in_array($rawStatus, ['Pending', 'Awaiting Customer Response'], true);
        $appt['assigned_employee'] = $assignedEmployees
            ? implode(', ', $assignedEmployees)
            : ($isUnconfirmedRequest ? 'Automatic Allocation' : 'Unassigned');
        $appt['assigned_employee_display'] = $appt['assigned_employee'];
        $appt['performer_employee_id'] = $primaryPerformerId;
        $appt['total_service_cost'] = $totalPrice;
        $appt['is_pending_payment'] = $isPendingPayment;
        $appt['formatted_date'] = date('M j, Y', strtotime((string)$appt['preferred_date']));

        return $appt;
    }

    /**
     * Calculate Itemized Billing Breakdown for Veterinary Clinic:
     * - Prefers persisted hybrid `invoice_item` rows when an invoice exists.
     * - Falls back to legacy `performed_service` / `requested_pet_service` rows if no invoice exists yet.
     */
    private function calculateBillingBreakdown(int $appointmentId): array
    {
        $invState = VetClinicBillingService::loadInvoiceState($this->db, $appointmentId);
        if ($invState['invoice_id'] !== null && (!empty($invState['items']) || !empty($invState['is_paid']))) {
            $items = [];
            foreach ($invState['items'] as $it) {
                $items[] = [
                    'item_type' => $it['item_type'],
                    'service_id' => $it['service_id'],
                    'service_name' => $it['description'],
                    'unit_price' => $it['unit_price'],
                    'quantity' => $it['quantity'],
                    'subtotal' => $it['line_total'],
                ];
            }
            return [
                'items' => $items,
                'services_subtotal' => $invState['services_subtotal'],
                'medications_subtotal' => $invState['medications_subtotal'],
                'total' => $invState['total_amount'],
                'is_waived' => $invState['is_waived'],
                'waiver_reason' => $invState['waiver_reason'],
            ];
        }

        $stmt = $this->db->prepare(
            "SELECT s.service_id, s.service_name, s.base_price,
                    COUNT(DISTINCT ap.appointment_pet_id) AS pet_count
             FROM appointment_pet ap
             LEFT JOIN performed_service ps ON ps.appointment_pet_id = ap.appointment_pet_id
             LEFT JOIN requested_pet_service rps ON rps.appointment_pet_id = ap.appointment_pet_id
             JOIN service s ON s.service_id = COALESCE(ps.service_id, rps.service_id)
             WHERE ap.appointment_id = ?
             GROUP BY s.service_id, s.service_name, s.base_price
             ORDER BY s.base_price DESC"
        );
        $stmt->execute([$appointmentId]);
        $rows = $stmt->fetchAll();

        $items = [];
        $total = 0.0;

        foreach ($rows as $r) {
            $unitPrice = (float)$r['base_price'];
            $qty = max(1, (int)$r['pet_count']);
            $subtotal = $unitPrice * $qty;
            $total += $subtotal;

            $items[] = [
                'item_type' => VetClinicBillingService::ITEM_TYPE_SERVICE,
                'service_id' => (int)$r['service_id'],
                'service_name' => $r['service_name'],
                'unit_price' => $unitPrice,
                'quantity' => $qty,
                'subtotal' => $subtotal,
            ];
        }

        return [
            'items' => $items,
            'services_subtotal' => round($total, 2),
            'medications_subtotal' => 0.0,
            'total' => round($total, 2),
            'is_waived' => false,
            'waiver_reason' => '',
        ];
    }

    /**
     * Automatic Clinician Qualification & Availability Check for Veterinary Clinic:
     * - Respects clinical roles and positions:
     *   * Lead Vet / Associate Vet (Doctor of Veterinary Medicine): qualified for all medical services.
     *   * Veterinary Nurse: qualified for nurse-level visits (vaccinations, microchipping, routine panel assistance).
     *   * Strictly excludes Business Manager, Inventory Manager, System Administrator, and Receptionist.
     */
    private function findQualifiedClinicianForServices(int $unitId, array $serviceIds, string $date, string $time, int $durationMinutes, int $excludeApptId = 0): ?int
    {
        $serviceNames = \App\Services\VeterinarianClinicalService::loadServiceNamesByIds($this->db, $serviceIds);
        return \App\Services\VeterinarianClinicalService::findAvailableQualifiedClinician(
            $this->db,
            $unitId,
            $serviceNames,
            $date,
            $time,
            $durationMinutes,
            $excludeApptId
        );
    }

    /**
     * Build 7-day chronological week context matching Grooming Receptionist & Business Manager calendars
     * (Monday–Sunday current week default, consistent range heading & month picker).
     */
    private function buildCalendarWeekContext(?string $startParam, ?string $monthParam, ?int $weekOffset): array
    {
        $today = new \DateTimeImmutable('today');
        // Current week start (Monday of current week)
        $dow = (int)$today->format('N'); // 1 (Mon) .. 7 (Sun)
        $todayWeekStartObj = $today->modify('-' . ($dow - 1) . ' days');

        $startParam = trim((string)$startParam);
        $monthParam = trim((string)$monthParam);

        $startDate = $todayWeekStartObj;
        if ($startParam !== '' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $startParam)) {
            try {
                $parsed = new \DateTimeImmutable($startParam);
                if ($parsed->format('Y-m-d') === $startParam) {
                    $startDate = $parsed;
                }
            } catch (\Throwable $e) {
                $startDate = $todayWeekStartObj;
            }
        } elseif ($monthParam !== '' && preg_match('/^\d{4}-\d{2}$/', $monthParam)) {
            $firstOfMonthStr = $monthParam . '-01';
            try {
                $parsed = new \DateTimeImmutable($firstOfMonthStr);
                if ($parsed->format('Y-m-d') === $firstOfMonthStr) {
                    $startDate = $parsed;
                }
            } catch (\Throwable $e) {
                $startDate = $todayWeekStartObj;
            }
        } elseif ($weekOffset !== null && $weekOffset !== 0) {
            $startDate = $todayWeekStartObj->modify(($weekOffset > 0 ? "+$weekOffset" : "$weekOffset") . ' week');
        }

        $weekDays = [];
        $dateIndexMap = [];
        for ($i = 0; $i < 7; $i++) {
            $d = $startDate->modify("+{$i} days");
            $dStr = $d->format('Y-m-d');
            $dateIndexMap[$dStr] = $i;
            $weekDays[] = [
                'date' => $dStr,
                'day_short' => $d->format('D'),
                'day_label' => $d->format('M j'),
                'day_name' => $d->format('D'),
                'day_num' => (int)$d->format('j'),
                'month_short' => $d->format('M'),
                'is_today' => ($dStr === $today->format('Y-m-d')),
                'is_past' => ($dStr < $today->format('Y-m-d')),
            ];
        }

        $endDate = $startDate->modify('+6 days');
        $startDateStr = $startDate->format('Y-m-d');
        $endDateStr = $endDate->format('Y-m-d');

        $prevWeekStart = $startDate->modify('-7 days')->format('Y-m-d');
        $nextWeekStart = $startDate->modify('+7 days')->format('Y-m-d');
        $todayWeekStart = $todayWeekStartObj->format('Y-m-d');
        $isCurrentWeek = ($today->format('Y-m-d') >= $startDateStr && $today->format('Y-m-d') <= $endDateStr);
        $monthPickerValue = $startDate->format('Y-m');

        if ($startDate->format('Y') !== $endDate->format('Y')) {
            $rangeHeading = $startDate->format('M j, Y') . ' – ' . $endDate->format('M j, Y');
        } elseif ($startDate->format('m') !== $endDate->format('m')) {
            $rangeHeading = $startDate->format('M j') . ' – ' . $endDate->format('M j, Y');
        } else {
            $rangeHeading = $startDate->format('M j') . ' – ' . $endDate->format('j, Y');
        }

        return [
            'startDate' => $startDate,
            'endDate' => $endDate,
            'startDateStr' => $startDateStr,
            'endDateStr' => $endDateStr,
            'prevWeekStart' => $prevWeekStart,
            'nextWeekStart' => $nextWeekStart,
            'todayWeekStart' => $todayWeekStart,
            'isCurrentWeek' => $isCurrentWeek,
            'monthPickerValue' => $monthPickerValue,
            'rangeHeading' => $rangeHeading,
            'weekDays' => $weekDays,
            'dateIndexMap' => $dateIndexMap,
        ];
    }

    /**
     * Compute pixel coordinates and overlapping columns for 7-day schedule grid (Matching BM & Grooming Receptionist):
     */
    private function layoutAppointmentsForWeek(array $hydratedAppts, array $weekDays, array $dateIndexMap): array
    {
        $gridStartHour = 8;
        $gridEndHour = 20;

        foreach ($hydratedAppts as $h) {
            $apptStartHour = (int)floor($h['start_minutes'] / 60);
            $apptEndHour = (int)ceil($h['end_minutes'] / 60);
            if ($apptStartHour < $gridStartHour) {
                $gridStartHour = max(0, $apptStartHour);
            }
            if ($apptEndHour > $gridEndHour) {
                $gridEndHour = min(24, $apptEndHour);
            }
        }

        $gridHeightPx = ($gridEndHour - $gridStartHour) * 60;

        $appointmentsByDate = [];
        foreach ($weekDays as $wd) {
            $appointmentsByDate[$wd['date']] = [];
        }

        foreach ($hydratedAppts as $ha) {
            $dKey = (string)$ha['preferred_date'];
            if (!isset($appointmentsByDate[$dKey])) {
                continue;
            }
            $ha['day_index'] = $dateIndexMap[$dKey] ?? 0;
            $ha['top_px'] = max(0, $ha['start_minutes'] - ($gridStartHour * 60));
            $ha['height_px'] = max(38, $ha['end_minutes'] - $ha['start_minutes']);
            $appointmentsByDate[$dKey][] = $ha;
        }

        $allVisibleAppointments = [];
        foreach ($appointmentsByDate as $dKey => &$dayList) {
            $dayList = $this->layoutDayOverlappingAppointments($dayList);
            foreach ($dayList as $item) {
                $allVisibleAppointments[] = $item;
            }
        }
        unset($dayList);

        return [
            $gridStartHour,
            $gridEndHour,
            $gridHeightPx,
            $appointmentsByDate,
            $allVisibleAppointments,
        ];
    }

    /**
     * Compute side-by-side column indices for overlapping appointments on the same day.
     */
    private function layoutDayOverlappingAppointments(array $dayAppts): array
    {
        if (empty($dayAppts)) {
            return [];
        }

        usort($dayAppts, static function (array $a, array $b): int {
            if ($a['start_minutes'] !== $b['start_minutes']) {
                return $a['start_minutes'] <=> $b['start_minutes'];
            }
            if ($a['end_minutes'] !== $b['end_minutes']) {
                return $b['end_minutes'] <=> $a['end_minutes'];
            }
            return $a['appointment_id'] <=> $b['appointment_id'];
        });

        $clusters = [];
        $currentCluster = [];
        $clusterMaxEnd = -1;

        foreach ($dayAppts as $appt) {
            if (empty($currentCluster) || $appt['start_minutes'] < $clusterMaxEnd) {
                $currentCluster[] = $appt;
                $clusterMaxEnd = max($clusterMaxEnd, (int)$appt['end_minutes']);
            } else {
                $clusters[] = $currentCluster;
                $currentCluster = [$appt];
                $clusterMaxEnd = (int)$appt['end_minutes'];
            }
        }
        if (!empty($currentCluster)) {
            $clusters[] = $currentCluster;
        }

        $result = [];
        foreach ($clusters as $cluster) {
            $colEndTimes = [];
            foreach ($cluster as &$ev) {
                $placedCol = null;
                foreach ($colEndTimes as $cIdx => $cEnd) {
                    if ($ev['start_minutes'] >= $cEnd) {
                        $placedCol = $cIdx;
                        $colEndTimes[$cIdx] = (int)$ev['end_minutes'];
                        break;
                    }
                }
                if ($placedCol === null) {
                    $placedCol = count($colEndTimes);
                    $colEndTimes[$placedCol] = (int)$ev['end_minutes'];
                }
                $ev['overlap_col_index'] = $placedCol;
            }
            unset($ev);

            $totalCols = max(1, count($colEndTimes));
            foreach ($cluster as $ev) {
                $ev['overlap_total_cols'] = $totalCols;
                $result[] = $ev;
            }
        }

        return $result;
    }

    /**
     * Internal System Guest Placeholder Customer:
     * Satisfies foreign key constraints for guest walk-ins without creating new accounts.
     */
    private function getOrCreateGuestPlaceholderCustomer(): int
    {
        $stmt = $this->db->query("SELECT customer_id FROM customer WHERE first_name = 'Walk-in' AND last_name = 'Guest' LIMIT 1");
        $id = $stmt->fetchColumn();
        if ($id) {
            return (int)$id;
        }

        $uaStmt = $this->db->query("SELECT user_account_id FROM user_account WHERE email = 'guest.walkin@vetgrpet.local' LIMIT 1");
        $uaId = $uaStmt->fetchColumn();
        if (!$uaId) {
            $this->db->prepare("INSERT INTO user_account (email, username, password_hash, account_status) VALUES ('guest.walkin@vetgrpet.local', 'guest_walkin', 'SYSTEM_GUEST_NO_LOGIN', 'inactive')")->execute();
            $uaId = (int)$this->db->lastInsertId();
        }

        $this->db->prepare("INSERT INTO customer (user_account_id, first_name, last_name, customer_status) VALUES (?, 'Walk-in', 'Guest', 'active')")->execute([(int)$uaId]);
        return (int)$this->db->lastInsertId();
    }

    /**
     * Find or create an active pet under a registered customer (for unregistered pets added at reception).
     */
    private function getOrCreateRegisteredCustomerPet(int $customerId, string $petName, string $species, string $breed = ''): int
    {
        $pStmt = $this->db->prepare(
            "SELECT pet_id FROM pet
             WHERE customer_id = ? AND LOWER(pet_name) = LOWER(?) AND LOWER(species) = LOWER(?) AND pet_status = 'active'
             LIMIT 1"
        );
        $pStmt->execute([$customerId, $petName, $species]);
        $id = $pStmt->fetchColumn();
        if ($id) {
            return (int)$id;
        }

        $ins = $this->db->prepare(
            "INSERT INTO pet (customer_id, pet_name, species, breed, pet_status)
             VALUES (?, ?, ?, ?, 'active')"
        );
        $ins->execute([$customerId, $petName, $species, $breed !== '' ? $breed : null]);
        return (int)$this->db->lastInsertId();
    }

    /**
     * Internal System Guest Placeholder Pet:
     */
    private function getOrCreateGuestPlaceholderPet(int $guestCustId, string $petName, string $species, string $breed = ''): int
    {
        $pStmt = $this->db->prepare("SELECT pet_id FROM pet WHERE customer_id = ? AND pet_name = ? AND species = ? LIMIT 1");
        $pStmt->execute([$guestCustId, $petName, $species]);
        $id = $pStmt->fetchColumn();
        if ($id) {
            return (int)$id;
        }

        $this->db->prepare("INSERT INTO pet (customer_id, pet_name, species, breed, pet_status) VALUES (?, ?, ?, ?, 'active')")
            ->execute([$guestCustId, $petName, $species, $breed !== '' ? $breed : null]);
        return (int)$this->db->lastInsertId();
    }
}
