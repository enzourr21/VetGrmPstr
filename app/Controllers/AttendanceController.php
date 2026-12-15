<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\Controller;
use App\Core\CSRF;
use App\Core\Session;
use App\Models\Units;
use App\Services\EmployeeAttendanceService;
use App\Services\InterfaceSwitcherService;
use RuntimeException;

final class AttendanceController extends Controller
{
    private const CALENDAR_ATTENDANCE_INTERFACES = [
        'petstore-receptionist',
        'vetclinic-receptionist',
        'vetclinic-lead-vet',
        'vetclinic-associate-vet',
        'vetclinic-vet-nurse',
        'vetclinic-vet-assistant',
        'grooming-receptionist',
        'grooming-salon-worker',
    ];

    /**
     * Determine whether the authenticated session is operating as Delivery Personnel
     * (who do not use branch shift attendance).
     */
    private function isDeliveryPersonnelSession(int $uid, ?string $explicitInterface = null): bool
    {
        $iface = strtolower(trim((string)($explicitInterface ?? Session::get('active_workspace_interface', ''))));
        if ($iface === 'delivery-personnel') {
            return true;
        }
        if ($this->isSuperAdmin()) {
            return false;
        }

        $switcherCtx = InterfaceSwitcherService::loadContext($this->db, $uid);
        if (!InterfaceSwitcherService::hasRoleAnywhere($switcherCtx, 'DELIVERY_PERSONNEL')) {
            return false;
        }

        // If the user also holds a branch-bound shift role, allow attendance when operating that branch role.
        $branchRoles = [
            'BUSINESS_MANAGER',
            'RECEPTIONIST',
            'VETERINARIAN_WORKSPACE',
            'VETERINARIAN',
            'VETERINARY_NURSE_WORKSPACE',
            'NURSE',
            'VETERINARY_TECHNICIAN_WORKSPACE',
            'TECHNICIAN',
            'SALON_WORKER',
        ];
        foreach ($branchRoles as $roleName) {
            if (InterfaceSwitcherService::hasRoleAnywhere($switcherCtx, $roleName)) {
                return false;
            }
        }

        return true;
    }

    private function flash(string $type, string $message): void
    {
        Session::flash($type, $message);
    }

    /**
     * Authorize an active email-authenticated employee with a business unit assignment.
     *
     * @return array{uid:int, employee_id:int, business_unit_id:int, business_unit_name:string, first_name:string, last_name:string, position:string, email:string}
     */
    private function requireActiveEmployeeForAttendance(): array
    {
        $uid = Session::get('user_id');
        if (!$uid) {
            $this->redirectUnauthenticated('/staff/login', true, '/staff/attendance');
        }

        $baseContext = Session::get('base_context', Session::get('employee_id') ? 'employee' : 'customer');
        $activeContext = Session::get('active_context', $baseContext);
        $authMethod = Session::get('auth_method', 'email');
        if ($baseContext !== 'employee' || $activeContext === 'customer' || $authMethod === 'username') {
            $this->forbidden('An email-authenticated employee session is required to access attendance.');
        }

        $this->requireInvitationAcceptedForSession(
            (int)$uid,
            'Your employee account must complete invitation activation before accessing attendance.'
        );

        $stmt = $this->db->prepare(
            "SELECT ua.user_account_id, ua.email,
                    e.employee_id, e.first_name, e.last_name, e.position, e.business_unit_id,
                    bu.business_unit_name
             FROM user_account ua
             JOIN employee e ON e.user_account_id = ua.user_account_id
                              AND e.employee_status = 'active'
                              AND e.business_unit_id IS NOT NULL
             JOIN business_unit bu ON bu.business_unit_id = e.business_unit_id
                                   AND bu.business_unit_status = 'active'
             WHERE ua.user_account_id = ?
               AND ua.account_status = 'active'
             LIMIT 1"
        );
        $stmt->execute([(int)$uid]);
        $row = $stmt->fetch();

        if (!$row) {
            $this->forbidden('An active employee profile assigned to an active business unit is required for attendance.');
        }

        return [
            'uid' => (int)$row['user_account_id'],
            'employee_id' => (int)$row['employee_id'],
            'business_unit_id' => (int)$row['business_unit_id'],
            'business_unit_name' => (string)$row['business_unit_name'],
            'first_name' => (string)$row['first_name'],
            'last_name' => (string)$row['last_name'],
            'position' => (string)$row['position'],
            'email' => (string)$row['email'],
        ];
    }

    /**
     * Resolve an active System Administrator's operational attendance context for the interface
     * they are currently operating (e.g. Delivery Personnel, Receptionist, Veterinarian, Salon Worker).
     * Never attributes attendance to 'System Administrator'.
     *
     * @return array{uid:int, employee_id:int, business_unit_id:int, business_unit_name:string, first_name:string, last_name:string, position:string, email:string, interface_key:string, attributed_role:string}|null
     */
    private function resolveSystemAdminOperationalContext(int $uid, ?string $preferredInterface = null): ?array
    {
        $baseContext = Session::get('base_context', Session::get('employee_id') ? 'employee' : 'customer');
        $activeContext = Session::get('active_context', $baseContext);
        $authMethod = Session::get('auth_method', 'email');
        if ($baseContext !== 'employee' || $activeContext === 'customer' || $authMethod === 'username') {
            $this->forbidden('An email-authenticated employee session is required to access attendance.');
        }

        $this->requireInvitationAcceptedForSession(
            $uid,
            'Your employee account must complete invitation activation before accessing attendance.'
        );

        $iface = EmployeeAttendanceService::resolveOperationalInterface($preferredInterface);
        if ($iface === null) {
            $iface = EmployeeAttendanceService::resolveOperationalInterface(
                (string)Session::get('active_workspace_interface', '')
            );
        }
        if ($iface === null) {
            return null;
        }

        $targetUnitId = $iface['business_unit_id'];
        $stmt = $this->db->prepare(
            "SELECT ua.user_account_id, ua.email,
                    e.employee_id, e.first_name, e.last_name,
                    bu.business_unit_id, bu.business_unit_name
             FROM user_account ua
             JOIN employee e ON e.user_account_id = ua.user_account_id
                              AND e.employee_status = 'active'
             JOIN business_unit bu ON bu.business_unit_id = ?
                                   AND bu.business_unit_status = 'active'
             WHERE ua.user_account_id = ?
               AND ua.account_status = 'active'
               AND ua.is_super_admin = 1
             ORDER BY (e.business_unit_id = ?) DESC, e.employee_id ASC
             LIMIT 1"
        );
        $stmt->execute([$targetUnitId, $uid, $targetUnitId]);
        $row = $stmt->fetch();
        if (!$row) {
            return null;
        }

        return [
            'uid' => (int)$row['user_account_id'],
            'employee_id' => (int)$row['employee_id'],
            'business_unit_id' => (int)$row['business_unit_id'],
            'business_unit_name' => (string)$row['business_unit_name'],
            'first_name' => (string)$row['first_name'],
            'last_name' => (string)$row['last_name'],
            'position' => $iface['role_label'],
            'email' => (string)$row['email'],
            'interface_key' => $iface['interface_key'],
            'attributed_role' => $iface['role_label'],
        ];
    }

    /**
     * Authorize a Business Manager (or global System Administrator) for attendance management.
     *
     * @return array{0:int, 1:int, 2:int, 3:string, 4:bool}
     */
    private function checkBusinessManagerForAttendance(?int $routeUnitId = null): array
    {
        return $this->requireBusinessManager($routeUnitId);
    }

    /**
     * Determine whether the current attendance page request uses the calendar-based attendance view
     * (Pet Store Receptionist, Grooming Receptionist/Salon Worker, and all Veterinary Clinic interfaces).
     */
    private function isReceptionistAttendanceContext(
        int $uid,
        int $businessUnitId,
        bool $isUnitBm,
        ?string $explicitInterface = null
    ): bool {
        $activeIface = strtolower(trim((string)($explicitInterface ?? Session::get('active_workspace_interface', ''))));
        if ($activeIface !== '') {
            return in_array($activeIface, self::CALENDAR_ATTENDANCE_INTERFACES, true);
        }

        if ($isUnitBm) {
            return false;
        }

        $switcherCtx = InterfaceSwitcherService::loadContext($this->db, $uid);
        return InterfaceSwitcherService::hasAnyRoleInUnit($switcherCtx, $businessUnitId, [
            'RECEPTIONIST',
            'VETERINARIAN_WORKSPACE',
            'VETERINARIAN',
            'VETERINARY_NURSE_WORKSPACE',
            'NURSE',
            'VETERINARY_TECHNICIAN_WORKSPACE',
            'TECHNICIAN',
            'SALON_WORKER',
        ]);
    }

    /**
     * Employee Attendance View: current daily status, check-in request form, and history.
     */
    public function myAttendance(): void
    {
        $uid = Session::get('user_id');
        if (!$uid) {
            $this->redirectUnauthenticated('/staff/login', true, '/staff/attendance');
        }

        $queryIface = isset($_GET['interface']) ? trim((string)$_GET['interface']) : null;
        if ($this->isDeliveryPersonnelSession((int)$uid, $queryIface !== '' ? $queryIface : null)) {
            $this->redirect('/delivery/orders');
        }

        if ($this->isSuperAdmin()) {
            $sysCtx = $this->resolveSystemAdminOperationalContext((int)$uid, $queryIface);
            if ($sysCtx === null) {
                $this->render('staff/attendance', [
                    'title' => 'My Attendance · System Administrator',
                    'emp' => [
                        'business_unit_name' => 'System Administration',
                    ],
                    'snapshot' => [],
                    'isUnitBusinessManager' => false,
                    'isSystemAdminExempt' => true,
                    'isSystemAdminOperational' => false,
                    'isReceptionistView' => false,
                    'approvedAttendanceDates' => [],
                ]);
                return;
            }

            Session::set('active_workspace_interface', $sysCtx['interface_key']);
            $service = new EmployeeAttendanceService($this->db);
            $snapshot = $service->getEmployeeAttendanceSnapshot($sysCtx['employee_id'], $sysCtx['business_unit_id']);
            $isReceptionistView = in_array($sysCtx['interface_key'], self::CALENDAR_ATTENDANCE_INTERFACES, true);
            $approvedAttendanceDates = $isReceptionistView
                ? $service->getApprovedAttendanceDates($sysCtx['employee_id'], $sysCtx['business_unit_id'])
                : [];

            $this->render('staff/attendance', [
                'title' => 'Attendance · ' . $sysCtx['attributed_role'] . ' · ' . $sysCtx['business_unit_name'],
                'emp' => $sysCtx,
                'snapshot' => $snapshot,
                'isUnitBusinessManager' => false,
                'isSystemAdminExempt' => false,
                'isSystemAdminOperational' => true,
                'submittedInterfaceKey' => $sysCtx['interface_key'],
                'attributedRoleLabel' => $sysCtx['attributed_role'],
                'isReceptionistView' => $isReceptionistView,
                'approvedAttendanceDates' => $approvedAttendanceDates,
            ]);
            return;
        }

        $emp = $this->requireActiveEmployeeForAttendance();
        $service = new EmployeeAttendanceService($this->db);
        $snapshot = $service->getEmployeeAttendanceSnapshot($emp['employee_id'], $emp['business_unit_id']);
        $isUnitBm = $service->userHasActiveBusinessManagerAssignment($emp['uid'], $emp['business_unit_id']);
        $isReceptionistView = $this->isReceptionistAttendanceContext($emp['uid'], $emp['business_unit_id'], $isUnitBm);
        $approvedAttendanceDates = $isReceptionistView
            ? $service->getApprovedAttendanceDates($emp['employee_id'], $emp['business_unit_id'])
            : [];

        $this->render('staff/attendance', [
            'title' => 'My Attendance · ' . $emp['business_unit_name'],
            'emp' => $emp,
            'snapshot' => $snapshot,
            'isUnitBusinessManager' => $isUnitBm,
            'isSystemAdminExempt' => false,
            'isSystemAdminOperational' => false,
            'isReceptionistView' => $isReceptionistView,
            'approvedAttendanceDates' => $approvedAttendanceDates,
        ]);
    }

    /**
     * Employee Check-In Request Submission (POST /staff/attendance/request).
     */
    public function submitRequest(): void
    {
        CSRF::check();
        $uid = Session::get('user_id');
        if (!$uid) {
            $this->redirectUnauthenticated('/staff/login', true, '/staff/attendance');
        }

        $postedInterface = trim((string)($_POST['submitted_interface'] ?? ''));
        if ($this->isDeliveryPersonnelSession((int)$uid, $postedInterface !== '' ? $postedInterface : null)) {
            $this->forbidden('Delivery Personnel do not submit branch shift attendance.');
        }

        $note = trim((string)($_POST['request_note'] ?? ''));

        if ($this->isSuperAdmin()) {
            $sysCtx = $this->resolveSystemAdminOperationalContext(
                (int)$uid,
                $postedInterface !== '' ? $postedInterface : null
            );
            if ($sysCtx === null) {
                $this->flash('error', 'Switch to a branch operational interface (such as Receptionist or Veterinarian) before submitting an attendance request.');
                $this->redirect('/staff/attendance');
            }
            Session::set('active_workspace_interface', $sysCtx['interface_key']);

            try {
                $service = new EmployeeAttendanceService($this->db);
                $res = $service->submitCheckInRequest(
                    $sysCtx['employee_id'],
                    $sysCtx['uid'],
                    $sysCtx['business_unit_id'],
                    $note !== '' ? $note : null,
                    null,
                    $sysCtx['interface_key']
                );
                $this->flash(
                    'success',
                    "Attendance check-in request submitted for {$res['attendance_date']} under {$sysCtx['attributed_role']}. Your status remains Not Checked-in until approved by the Business Manager."
                );
            } catch (RuntimeException $e) {
                if ($e->getCode() === EmployeeAttendanceService::ERR_FORBIDDEN) {
                    $this->forbidden($e->getMessage());
                }
                $this->flash('error', $e->getMessage());
            }

            $this->redirect('/staff/attendance');
        }

        $emp = $this->requireActiveEmployeeForAttendance();

        try {
            $service = new EmployeeAttendanceService($this->db);
            $res = $service->submitCheckInRequest(
                $emp['employee_id'],
                $emp['uid'],
                $emp['business_unit_id'],
                $note !== '' ? $note : null
            );
            $this->flash(
                'success',
                "Attendance check-in request submitted for {$res['attendance_date']}. Your status remains Not Checked-in until approved by your Business Manager."
            );
        } catch (RuntimeException $e) {
            if ($e->getCode() === EmployeeAttendanceService::ERR_FORBIDDEN) {
                $this->forbidden($e->getMessage());
            }
            $this->flash('error', $e->getMessage());
        }

        $this->redirect('/staff/attendance');
    }

    /**
     * Business Manager Attendance Management Page (GET /manager/attendance).
     */
    public function managerDashboard(?int $routeUnitId = null): void
    {
        [$uid, $employeeId, $unitId, $unitName, $isSuper] = $this->checkBusinessManagerForAttendance($routeUnitId);
        $service = new EmployeeAttendanceService($this->db);
        $overview = $service->getUnitAttendanceOverview($unitId);

        $canSelfConfirm = $service->userHasActiveBusinessManagerAssignment($uid, $unitId);
        $managerOwnSnapshot = ($canSelfConfirm && $employeeId > 0)
            ? $service->getEmployeeAttendanceSnapshot($employeeId, $unitId)
            : null;

        $this->render('manager/attendance', [
            'title' => "Attendance · {$unitName}",
            'activeTab' => 'attendance',
            'unitId' => $unitId,
            'unitName' => $unitName,
            'isSuper' => $isSuper,
            'allUnits' => $isSuper ? Units::all() : [],
            'actorUid' => $uid,
            'actorEmployeeId' => $employeeId,
            'overview' => $overview,
            'canSelfConfirm' => $canSelfConfirm,
            'managerOwnSnapshot' => $managerOwnSnapshot,
        ]);
    }

    public function approveRequest(int $id): void
    {
        $this->handleDecision($id, EmployeeAttendanceService::REQ_APPROVED, null);
    }

    public function approveRequestUnit(int $unitId, int $id): void
    {
        $this->handleDecision($id, EmployeeAttendanceService::REQ_APPROVED, $unitId);
    }

    public function rejectRequest(int $id): void
    {
        $this->handleDecision($id, EmployeeAttendanceService::REQ_REJECTED, null);
    }

    public function rejectRequestUnit(int $unitId, int $id): void
    {
        $this->handleDecision($id, EmployeeAttendanceService::REQ_REJECTED, $unitId);
    }

    private function handleDecision(int $requestId, string $decision, ?int $routeUnitId): void
    {
        CSRF::check();
        [$uid, , $unitId, , $isSuper] = $this->checkBusinessManagerForAttendance($routeUnitId);
        $note = trim((string)($_POST['decision_note'] ?? ''));

        $redirectUrl = '/manager/attendance' . ($isSuper ? ('?unit_id=' . (int)$unitId) : '');

        try {
            $service = new EmployeeAttendanceService($this->db);
            $res = $service->decideCheckInRequest(
                $requestId,
                $unitId,
                $uid,
                $decision,
                $note !== '' ? $note : null
            );
            if ($decision === EmployeeAttendanceService::REQ_APPROVED) {
                $this->flash(
                    'success',
                    "Approved attendance request #{$requestId} for {$res['attendance_date']}. Employee status is now Free."
                );
            } else {
                $this->flash(
                    'success',
                    "Rejected attendance request #{$requestId} for {$res['attendance_date']}. Employee status remains Not Checked-in."
                );
            }
        } catch (RuntimeException $e) {
            $code = $e->getCode();
            if ($code === EmployeeAttendanceService::ERR_NOT_FOUND) {
                $this->notFound();
            }
            if ($code === EmployeeAttendanceService::ERR_FORBIDDEN) {
                $this->forbidden($e->getMessage());
            }
            $this->flash('error', $e->getMessage());
        }

        $this->redirect($redirectUrl);
    }

    /**
     * Block any employee self-service check-out attempt on the server side (403 Forbidden).
     */
    public function blockSelfCheckOut(): void
    {
        $this->forbidden('Self-service check-out is not permitted. Only your Business Manager can perform an early check-out.');
    }

    /**
     * Business Manager Manual Early Check-Out (POST /manager/attendance/{id}/early-checkout).
     */
    public function earlyCheckOut(int $id): void
    {
        $this->handleEarlyCheckOut($id, null);
    }

    public function earlyCheckOutUnit(int $unitId, int $id): void
    {
        $this->handleEarlyCheckOut($id, $unitId);
    }

    private function handleEarlyCheckOut(int $attendanceId, ?int $routeUnitId): void
    {
        CSRF::check();
        [$uid, , $unitId, , $isSuper] = $this->checkBusinessManagerForAttendance($routeUnitId);
        $reason = trim((string)($_POST['check_out_reason'] ?? ''));

        $redirectUrl = '/manager/attendance' . ($isSuper ? ('?unit_id=' . (int)$unitId) : '');

        try {
            $service = new EmployeeAttendanceService($this->db);
            $res = $service->earlyCheckOutEmployee(
                $attendanceId,
                $unitId,
                $uid,
                $reason !== '' ? $reason : null
            );
            $this->flash(
                'success',
                "Early check-out recorded for attendance #{$attendanceId} ({$res['attendance_date']}). The employee's operational access is now blocked for the remainder of this shift."
            );
        } catch (RuntimeException $e) {
            $code = $e->getCode();
            if ($code === EmployeeAttendanceService::ERR_NOT_FOUND) {
                $this->notFound();
            }
            if ($code === EmployeeAttendanceService::ERR_FORBIDDEN) {
                $this->forbidden($e->getMessage());
            }
            $this->flash('error', $e->getMessage());
        }

        $this->redirect($redirectUrl);
    }

    /**
     * Business Manager Undo Check-Out (POST /manager/attendance/{id}/undo-checkout).
     */
    public function undoCheckOut(int $id): void
    {
        $this->handleUndoCheckOut($id, null);
    }

    public function undoCheckOutUnit(int $unitId, int $id): void
    {
        $this->handleUndoCheckOut($id, $unitId);
    }

    private function handleUndoCheckOut(int $attendanceId, ?int $routeUnitId): void
    {
        CSRF::check();
        [$uid, , $unitId, , $isSuper] = $this->checkBusinessManagerForAttendance($routeUnitId);

        $redirectUrl = '/manager/attendance' . ($isSuper ? ('?unit_id=' . (int)$unitId) : '');

        try {
            $service = new EmployeeAttendanceService($this->db);
            $res = $service->undoCheckOut($attendanceId, $unitId, $uid);
            $this->flash(
                'success',
                "Check-out undone for attendance #{$attendanceId} ({$res['attendance_date']}). The employee's active shift has been restored."
            );
        } catch (RuntimeException $e) {
            $code = $e->getCode();
            if ($code === EmployeeAttendanceService::ERR_NOT_FOUND) {
                $this->notFound();
            }
            if ($code === EmployeeAttendanceService::ERR_FORBIDDEN) {
                $this->forbidden($e->getMessage());
            }
            $this->flash('error', $e->getMessage());
        }

        $this->redirect($redirectUrl);
    }

    public function confirmOwnAttendance(): void
    {
        $this->handleSelfConfirm(null);
    }

    public function confirmOwnAttendanceUnit(int $unitId): void
    {
        $this->handleSelfConfirm($unitId);
    }

    private function handleSelfConfirm(?int $routeUnitId): void
    {
        CSRF::check();
        [$uid, , $unitId, , $isSuper] = $this->checkBusinessManagerForAttendance($routeUnitId);
        $redirectUrl = '/manager/attendance' . ($isSuper ? ('?unit_id=' . (int)$unitId) : '');

        try {
            $service = new EmployeeAttendanceService($this->db);
            $res = $service->confirmManagerOwnAttendance($unitId, $uid);
            $this->flash(
                'success',
                "Your attendance for {$res['attendance_date']} has been confirmed. Your daily status is now Free."
            );
        } catch (RuntimeException $e) {
            if ($e->getCode() === EmployeeAttendanceService::ERR_FORBIDDEN) {
                $this->forbidden($e->getMessage());
            }
            $this->flash('error', $e->getMessage());
        }

        $this->redirect($redirectUrl);
    }
}
