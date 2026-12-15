<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\Controller;
use App\Core\CSRF;
use App\Core\Session;
use App\Models\Audit;
use App\Models\InventoryAccessKey;
use App\Models\Units;
use App\Services\EmployeeInvitationService;
use App\Services\GroomingWorkflowService;

final class StaffController extends Controller
{
    /** Receptionist appointment transitions (No-Show retired; use Cancel with 'Customer did not show up'). */
    public const TRANSITIONS = [
        'Pending' => ['Awaiting Customer Response', 'Confirmed', 'Rejected'],
        'Awaiting Customer Response' => ['Confirmed', 'Rejected', 'Cancelled'],
        'Confirmed' => ['Cancelled'],
    ];

    /** Stable catalog identifier for Full Grooming (Bath + Haircut): Master Stylist only. */
    public const FULL_GROOMING_SERVICE_ID = GroomingWorkflowService::FULL_GROOMING_SERVICE_ID;

    /** Appointment statuses discoverable and viewable by Salon Workers (Pending and In Progress only). */
    public const WORKER_VISIBLE_APPOINTMENT_STATUSES = GroomingWorkflowService::WORKER_ACTIVE_APPOINTMENT_STATUSES;

    public function loginForm(): void
    {
        $this->render('staff/login', ['title' => 'Staff sign in']);
    }

    public function login(): void
    {
        CSRF::check();
        $raw = $this->post('email') !== '' ? $this->post('email') : ($this->post('username') !== '' ? $this->post('username') : $this->post('identifier'));
        $identifier = strtolower($raw);
        $password = is_string($_POST['password'] ?? null) ? $_POST['password'] : '';
        $isEmail = str_contains($identifier, '@');

        if ($isEmail) {
            $s = $this->db->prepare('SELECT ua.user_account_id, ua.email, ua.username, ua.password_hash, ua.account_status, ua.is_super_admin,
                    (SELECT customer_id FROM customer c WHERE c.user_account_id=ua.user_account_id AND c.customer_status="active") AS customer_id,
                    (SELECT employee_id FROM employee e WHERE e.user_account_id=ua.user_account_id AND e.employee_status="active") AS employee_id
                FROM user_account ua WHERE ua.email=?');
        } else {
            $s = $this->db->prepare('SELECT ua.user_account_id, ua.email, ua.username, ua.password_hash, ua.account_status, ua.is_super_admin,
                    (SELECT customer_id FROM customer c WHERE c.user_account_id=ua.user_account_id AND c.customer_status="active") AS customer_id,
                    (SELECT employee_id FROM employee e WHERE e.user_account_id=ua.user_account_id AND e.employee_status="active") AS employee_id
                FROM user_account ua WHERE ua.username=?');
        }
        $s->execute([$identifier]);
        $a = $s->fetch();
        static $dummy = null;
        $dummy ??= password_hash('not-a-real-password', PASSWORD_DEFAULT);
        $ok = password_verify($password, $a['password_hash'] ?? $dummy);

        // Block accounts with unresolved, never-accepted employee invitation history (source of truth: employee_invitation).
        $blockedByInvitation = $a
            && EmployeeInvitationService::isAccountBlockedByUnacceptedInvitation($this->db, (int)$a['user_account_id']);

        // Priority 3.3 & 3.4: If an employee or System Administrator signs in using their username,
        // the resulting session must be customer-only (never exposing employee/admin privileges).
        if ($a && $ok && $a['account_status'] === 'active' && !$blockedByInvitation && !$isEmail) {
            $uid = (int)$a['user_account_id'];
            $cid = AuthController::ensureCustomerProfile(
                $this->db,
                $uid,
                $a['customer_id'] !== null ? (int)$a['customer_id'] : null
            );
            Session::login([
                'user_id' => $uid,
                'email' => (string)$a['email'],
                'username' => $a['username'] ?? null,
                'customer_id' => $cid,
                'employee_id' => null,
                'auth_method' => 'username',
                'base_context' => 'customer',
                'active_context' => 'customer',
                'is_super_admin' => false,
            ]);
            Audit::log('auth.login.customer_via_username', 'Username sign-in established customer-only session.', null, 'user_account', $uid, $uid);
            $this->redirect('/');
        }

        if (!$a || !$ok || $a['account_status'] !== 'active' || $blockedByInvitation || ($a['employee_id'] === null && !(bool)$a['is_super_admin'])) {
            http_response_code(401);
            Session::flash('error', 'Incorrect email or password, or this account has no staff access.');
            $this->render('staff/login', ['title' => 'Staff sign in']);
            return;
        }

        $uid = (int)$a['user_account_id'];
        $isSuper = (bool)$a['is_super_admin'];
        $landing = AuthController::resolveEmployeeLandingFor($this->db, $uid, $isSuper);

        Session::login([
            'user_id' => $uid,
            'email' => (string)$a['email'],
            'username' => $a['username'] ?? null,
            'customer_id' => $a['customer_id'] !== null ? (int)$a['customer_id'] : null,
            'employee_id' => $a['employee_id'] !== null ? (int)$a['employee_id'] : null,
            'auth_method' => 'email',
            'base_context' => 'employee',
            'active_context' => 'employee',
            'is_super_admin' => $isSuper,
        ]);
        Audit::log('auth.login.staff', "Staff email sign-in ($landing).", null, 'user_account', $uid, $uid);
        $this->redirect($landing);
    }

    public function workspace(): void
    {
        $uid = Session::get('user_id');
        if (!$uid) {
            $this->redirect('/staff/login');
        }
        $baseContext = Session::get('base_context', Session::get('employee_id') ? 'employee' : 'customer');
        $activeContext = Session::get('active_context', $baseContext);
        $authMethod = Session::get('auth_method', 'email');
        if ($baseContext !== 'employee' || $activeContext === 'customer' || $authMethod === 'username') {
            $this->forbidden('Customer sessions cannot access the employee workspace.');
        }

        $this->requireInvitationAcceptedForSession(
            (int)$uid,
            'Your employee account must complete invitation activation before accessing the employee workspace.'
        );

        $isSuper = $this->isSuperAdmin();
        $empStmt = $this->db->prepare(
            "SELECT e.employee_id, e.first_name, e.last_name, e.position, e.phone, e.employee_status,
                    ua.email, ua.username, bu.business_unit_id, bu.business_unit_name
             FROM user_account ua
             LEFT JOIN employee e ON e.user_account_id = ua.user_account_id
             LEFT JOIN business_unit bu ON bu.business_unit_id = e.business_unit_id
             WHERE ua.user_account_id = ? AND ua.account_status = 'active'"
        );
        $empStmt->execute([(int)$uid]);
        $emp = $empStmt->fetch();
        if (!$emp || (!$isSuper && ($emp['employee_id'] === null || $emp['employee_status'] !== 'active'))) {
            $this->forbidden();
        }

        $rolesStmt = $this->db->prepare(
            "SELECT r.role_name, r.description, bu.business_unit_id, bu.business_unit_name
             FROM account_role ar
             JOIN role r ON r.role_id = ar.role_id
             JOIN business_unit bu ON bu.business_unit_id = ar.business_unit_id
             WHERE ar.user_account_id = ?
             ORDER BY bu.business_unit_id, r.role_name"
        );
        $rolesStmt->execute([(int)$uid]);
        $roles = $rolesStmt->fetchAll();

        $permsStmt = $this->db->prepare(
            "SELECT DISTINCT p.permission_code, p.description, bu.business_unit_name
             FROM account_role ar
             JOIN role_permission rp ON rp.role_id = ar.role_id
             JOIN permission p ON p.permission_id = rp.permission_id
             JOIN business_unit bu ON bu.business_unit_id = ar.business_unit_id
             WHERE ar.user_account_id = ?
             ORDER BY bu.business_unit_name, p.permission_code"
        );
        $permsStmt->execute([(int)$uid]);
        $permissions = $permsStmt->fetchAll();

        $empUnitId = (int)($emp['business_unit_id'] ?? 0);
        $roleNames = array_column($roles, 'role_name');

        // Salon Worker Overview (Grooming unit SALON_WORKER or Super Admin viewing grooming-salon-worker)
        $isGroomingSalonWorker = false;
        foreach ($roles as $rRow) {
            if ((int)$rRow['business_unit_id'] === Units::groomingId() && (string)$rRow['role_name'] === 'SALON_WORKER') {
                $isGroomingSalonWorker = true;
                break;
            }
        }
        $requestedUnitId = isset($_GET['unit_id']) && ctype_digit((string)$_GET['unit_id']) ? (int)$_GET['unit_id'] : null;
        $activeIface = (string)Session::get('active_workspace_interface', '');
        $isSalonWorkerSurface = (!$isSuper && $isGroomingSalonWorker && $empUnitId === Units::groomingId())
            || ($isSuper && ($activeIface === 'grooming-salon-worker' || $requestedUnitId === Units::groomingId()));

        if ($isSalonWorkerSurface) {
            $workerPosition = $isSuper ? 'Master Stylist' : trim((string)($emp['position'] ?? ''));
            $overview = GroomingWorkflowService::loadSalonWorkerOverview($this->db, $workerPosition);
            $this->render('staff/salon_overview', [
                'title' => 'Overview · Salon Worker',
                'unitId' => Units::groomingId(),
                'emp' => $emp,
                'isSuper' => $isSuper,
                'overview' => $overview,
                'cancellationReasons' => GroomingWorkflowService::CANCELLATION_REASONS,
            ]);
            return;
        }

        $invKeyAvailable = class_exists(InventoryAccessKey::class);
        $hasPermanentInventoryAccess = $isSuper
            || in_array('BUSINESS_MANAGER', $roleNames, true);
        $supportsTempInventoryKey = $invKeyAvailable
            && !$hasPermanentInventoryAccess
            && $empUnitId > 0
            && InventoryAccessKey::isUnitSupported($empUnitId);

        $activeTempInventoryGrant = null;
        if ($supportsTempInventoryKey) {
            $tempMap = Session::get('temp_inventory_access', []);
            $grant = is_array($tempMap) ? ($tempMap[$empUnitId] ?? null) : null;
            if (is_array($grant) && (int)($grant['employee_id'] ?? 0) === (int)$emp['employee_id']) {
                $activeTempInventoryGrant = InventoryAccessKey::validateSessionGrant(
                    $this->db,
                    (int)($grant['key_id'] ?? 0),
                    $empUnitId
                );
                if ($activeTempInventoryGrant === null) {
                    unset($tempMap[$empUnitId]);
                    Session::set('temp_inventory_access', $tempMap);
                }
            }
        }

        $this->render('staff/workspace', [
            'title' => 'Employee Workspace',
            'emp' => $emp,
            'roles' => $roles,
            'permissions' => $permissions,
            'isSuper' => $isSuper,
            'hasPermanentInventoryAccess' => $hasPermanentInventoryAccess && ($invKeyAvailable ? InventoryAccessKey::isUnitSupported($empUnitId) : $empUnitId > 0),
            'supportsTempInventoryKey' => $supportsTempInventoryKey,
            'activeTempInventoryGrant' => $activeTempInventoryGrant,
        ]);
    }

    public function redeemInventoryKey(): void
    {
        $uid = Session::get('user_id');
        if (!$uid) {
            $this->redirect('/staff/login');
        }
        $baseContext = Session::get('base_context', Session::get('employee_id') ? 'employee' : 'customer');
        $activeContext = Session::get('active_context', $baseContext);
        $authMethod = Session::get('auth_method', 'email');
        if ($baseContext !== 'employee' || $activeContext === 'customer' || $authMethod === 'username') {
            $this->forbidden('An email-authenticated employee session is required.');
        }

        $this->requireInvitationAcceptedForSession(
            (int)$uid,
            'Your employee account must complete invitation activation before accessing inventory.'
        );

        CSRF::check();

        $empStmt = $this->db->prepare(
            "SELECT e.employee_id, bu.business_unit_id, bu.business_unit_name
             FROM user_account ua
             JOIN employee e ON e.user_account_id = ua.user_account_id AND e.employee_status = 'active'
             JOIN business_unit bu ON bu.business_unit_id = e.business_unit_id AND bu.business_unit_status = 'active'
             WHERE ua.user_account_id = ? AND ua.account_status = 'active'
             LIMIT 1"
        );
        $empStmt->execute([(int)$uid]);
        $emp = $empStmt->fetch();
        if (!$emp) {
            $this->forbidden('Active employee assignment is required.');
        }

        $empUnitId = (int)$emp['business_unit_id'];
        $empId = (int)$emp['employee_id'];

        $queryUnitId = isset($_GET['unit_id']) && ctype_digit((string)$_GET['unit_id']) ? (int)$_GET['unit_id'] : null;
        $postUnitId = isset($_POST['business_unit_id']) && ctype_digit((string)$_POST['business_unit_id']) ? (int)$_POST['business_unit_id'] : null;
        foreach ([$queryUnitId, $postUnitId] as $chkUnit) {
            if ($chkUnit !== null && $chkUnit !== $empUnitId) {
                $this->forbidden('Access denied: you cannot redeem an Inventory Access Key for another business unit.');
            }
        }

        $keyInput = $this->post('inventory_key');
        if (!class_exists(InventoryAccessKey::class)) {
            Session::flash('error', 'Temporary inventory access keys are not enabled.');
            $this->redirect('/staff/workspace');
        }
        $verification = InventoryAccessKey::verifyKeyForUnit($this->db, $keyInput, $empUnitId);

        if (empty($verification['ok'])) {
            $reason = (string)($verification['reason'] ?? 'invalid');
            $msg = (string)($verification['message'] ?? 'Invalid or expired Inventory Access Key.');

            if ($reason === 'cross_unit') {
                Audit::log(
                    'inventory.temp_access_denied_cross_unit',
                    "Rejected cross-business-unit Inventory Access Key attempt by employee #{$empId}",
                    $empUnitId,
                    'employee',
                    $empId,
                    (int)$uid
                );
                $this->forbidden($msg);
            }

            if ($reason === 'unsupported_unit') {
                $this->forbidden($msg);
            }

            if ($reason === 'revoked') {
                Audit::log(
                    'inventory.temp_access_denied_revoked',
                    "Rejected attempt to redeem revoked Inventory Access Key by employee #{$empId}",
                    $empUnitId,
                    'employee',
                    $empId,
                    (int)$uid
                );
            }

            Session::flash('error', $msg);
            $this->redirect('/staff/workspace');
        }

        $verifiedKey = $verification['key'];
        $tempMap = Session::get('temp_inventory_access', []);
        if (!is_array($tempMap)) {
            $tempMap = [];
        }
        $tempMap[$empUnitId] = [
            'key_id' => (int)$verifiedKey['key_id'],
            'employee_id' => $empId,
            'unit_id' => $empUnitId,
        ];
        Session::set('temp_inventory_access', $tempMap);

        Audit::log(
            'inventory.temp_access_granted',
            "Granted temporary inventory access to employee #{$empId} via key #{$verifiedKey['key_id']}",
            $empUnitId,
            'inventory_access_key',
            (int)$verifiedKey['key_id'],
            (int)$uid
        );

        Session::flash('success', "Temporary Inventory Access unlocked for {$emp['business_unit_name']}.");
        $this->redirect('/manager/inventory');
    }

    public function exitInventoryAccess(): void
    {
        $uid = Session::get('user_id');
        if (!$uid) {
            $this->redirect('/staff/login');
        }
        $this->requireInvitationAcceptedForSession(
            (int)$uid,
            'Your employee account must complete invitation activation before accessing staff workspaces.'
        );
        CSRF::check();
        Session::forget('temp_inventory_access');
        Session::flash('info', 'Temporary inventory access ended.');
        $this->redirect('/staff/workspace');
    }

    private function getStaffRoles(int $userId, int $unitId): array
    {
        $stmt = $this->db->prepare(
            "SELECT r.role_name
             FROM account_role ar
             JOIN role r ON r.role_id = ar.role_id
             WHERE ar.user_account_id = ? AND ar.business_unit_id = ?"
        );
        $stmt->execute([$userId, $unitId]);
        return $stmt->fetchAll(\PDO::FETCH_COLUMN);
    }

    /**
     * Determine whether the given Grooming Services unit roles grant operational
     * access to Grooming appointment routes (/staff/appointments and detail).
     */
    public static function hasGroomingOperationalAccess(array $roles, bool $isSuperAdmin = false): bool
    {
        return $isSuperAdmin
            || in_array('RECEPTIONIST', $roles, true)
            || in_array('BUSINESS_MANAGER', $roles, true)
            || in_array('SALON_WORKER', $roles, true);
    }

    /**
     * Idempotently seed missing Grooming performed_service rows for a confirmed appointment
     * with performer_employee_id = NULL and performed_status = 'pending'.
     * Never duplicates existing rows and never modifies historical performer_employee_id values.
     */
    public static function seedMissingGroomingPerformedServices(\PDO $db, int $appointmentId): int
    {
        $stmt = $db->prepare(
            "INSERT INTO performed_service (
                 requested_pet_service_id, appointment_pet_id, service_id,
                 performed_price, quantity, performed_status, performer_employee_id
             )
             SELECT rps.requested_pet_service_id, rps.appointment_pet_id, rps.service_id,
                    rps.requested_price, 1, 'pending', NULL
             FROM requested_pet_service rps
             JOIN appointment_pet ap ON ap.appointment_pet_id = rps.appointment_pet_id
             WHERE ap.appointment_id = ?
               AND rps.request_status <> 'declined'
               AND NOT EXISTS (
                   SELECT 1
                   FROM performed_service existing_ps
                   WHERE existing_ps.appointment_pet_id = rps.appointment_pet_id
                     AND (
                         existing_ps.requested_pet_service_id = rps.requested_pet_service_id
                         OR (existing_ps.requested_pet_service_id IS NULL AND existing_ps.service_id = rps.service_id)
                     )
               )"
        );
        $stmt->execute([$appointmentId]);
        return $stmt->rowCount();
    }

    /**
     * Cancel only pending and in_progress Grooming performed_service rows for a cancelled appointment,
     * leaving completed (and already cancelled) services untouched, and append one progress-log row
     * per service whose status actually changes. Never writes to appointment_grooming_participant.
     *
     * Must be invoked inside an active transaction while the appointment is locked.
     */
    public static function cancelGroomingPerformedServices(
        \PDO $db,
        int $appointmentId,
        int $actorUserId,
        string $reason,
        ?string $fallbackPosition = null
    ): int {
        $unitId = Units::groomingId();

        $empStmt = $db->prepare(
            "SELECT employee_id, position
             FROM employee
             WHERE user_account_id = ? AND business_unit_id = ?
             LIMIT 1"
        );
        $empStmt->execute([$actorUserId, $unitId]);
        $empRow = $empStmt->fetch();

        $actorEmployeeId = $empRow && !empty($empRow['employee_id']) ? (int)$empRow['employee_id'] : null;
        $actorPosition = $empRow && trim((string)($empRow['position'] ?? '')) !== ''
            ? trim((string)$empRow['position'])
            : $fallbackPosition;

        $lockStmt = $db->prepare(
            "SELECT ps.performed_service_id, ps.appointment_pet_id, ps.performed_status
             FROM performed_service ps
             JOIN appointment_pet ap ON ap.appointment_pet_id = ps.appointment_pet_id
             WHERE ap.appointment_id = ?
               AND ps.performed_status IN ('pending', 'in_progress')
             ORDER BY ps.performed_service_id ASC
             FOR UPDATE"
        );
        $lockStmt->execute([$appointmentId]);
        $eligibleRows = $lockStmt->fetchAll();

        if (!$eligibleRows) {
            return 0;
        }

        $updStmt = $db->prepare(
            "UPDATE performed_service
             SET performed_status = 'cancelled', updated_at = NOW()
             WHERE performed_service_id = ?
               AND performed_status IN ('pending', 'in_progress')"
        );
        $logStmt = $db->prepare(
            "INSERT INTO performed_service_progress_log (
                 performed_service_id, appointment_pet_id, appointment_id, business_unit_id,
                 previous_status, new_status,
                 actor_user_id, actor_employee_id, actor_position_snapshot,
                 is_correction, correction_reason, notes
             ) VALUES (?, ?, ?, ?, ?, 'cancelled', ?, ?, ?, 0, NULL, ?)"
        );

        $trimmedReason = trim($reason);
        $noteText = $trimmedReason !== '' ? "Appointment cancelled: {$trimmedReason}" : 'Appointment cancelled';
        $changed = 0;

        foreach ($eligibleRows as $row) {
            $psId = (int)$row['performed_service_id'];
            $apId = (int)$row['appointment_pet_id'];
            $prevStatus = (string)$row['performed_status'];

            $updStmt->execute([$psId]);
            if ($updStmt->rowCount() > 0) {
                $logStmt->execute([
                    $psId,
                    $apId,
                    $appointmentId,
                    $unitId,
                    $prevStatus,
                    $actorUserId,
                    $actorEmployeeId,
                    $actorPosition,
                    $noteText,
                ]);
                $changed++;
            }
        }

        return $changed;
    }

    /**
     * Authoritative position-to-service eligibility check for Grooming Salon Workers.
     * Delegates to GroomingWorkflowService as single source of truth.
     */
    public static function isPositionEligibleForGroomingService(
        string $position,
        int $serviceId,
        ?string $groomingCategory
    ): bool {
        return GroomingWorkflowService::isPositionEligibleForService($position, $serviceId, $groomingCategory);
    }

    /**
     * Build a parameterized SQL predicate matching GroomingWorkflowService::isPositionEligibleForService().
     *
     * @return array{0: string, 1: array<int, mixed>}
     */
    public static function buildWorkerServiceEligibilitySql(string $position, string $serviceAlias = 'sv'): array
    {
        return GroomingWorkflowService::buildWorkerServiceEligibilitySql($position, $serviceAlias);
    }

    /**
     * Build the read-only Grooming appointments list query.
     * Receptionist, Business Manager, and Super Admin see all Grooming appointments;
     * SALON_WORKER discovers ONLY scheduled Pending and In Progress appointments where EVERY
     * non-cancelled Grooming service is eligible for the worker's position (never future Confirmed,
     * never unaccepted booking requests, never Completed, never Cancelled).
     *
     * @return array{0: string, 1: array<int, mixed>}
     */
    public static function buildAppointmentsListQuery(int $unit, bool $isAllAccess, string $workerPosition, string $filter): array
    {
        $sql = 'SELECT a.appointment_id, a.preferred_date, a.preferred_time, a.appointment_begin, a.created_at, st.status_name,
                    CONCAT(c.first_name, " ", c.last_name) AS customer_name,
                    (SELECT GROUP_CONCAT(DISTINCT p.pet_name SEPARATOR ", ") FROM appointment_pet ap JOIN pet p ON p.pet_id=ap.pet_id WHERE ap.appointment_id=a.appointment_id) AS pets
                FROM appointment a
                JOIN appointment_status st ON st.appointment_status_id=a.appointment_status_id
                JOIN customer c ON c.customer_id=a.customer_id
                WHERE a.business_unit_id=?';
        $args = [$unit];

        if (!$isAllAccess) {
            [$eligSql, $eligParams] = GroomingWorkflowService::buildWorkerAppointmentEligibilitySql($workerPosition, 'a');
            $sql .= " AND st.status_name IN ('Pending', 'In Progress')"
                . " AND (st.status_name = 'In Progress' OR a.appointment_begin IS NOT NULL)"
                . ' AND ' . $eligSql;
            foreach ($eligParams as $p) {
                $args[] = $p;
            }
        }

        if ($filter !== '') {
            $sql .= ' AND st.status_name=?';
            $args[] = $filter;
        }
        $sql .= ' ORDER BY (st.status_name="In Progress") DESC, (st.status_name="Pending") DESC, a.preferred_date ASC, a.created_at DESC';

        return [$sql, $args];
    }

    /**
     * Read-only lookup of a Grooming employee's job position.
     */
    public static function getEmployeePosition(\PDO $db, int $employeeId, int $unitId): string
    {
        $stmt = $db->prepare(
            'SELECT position FROM employee WHERE employee_id = ? AND business_unit_id = ? LIMIT 1'
        );
        $stmt->execute([$employeeId, $unitId]);
        return trim((string)($stmt->fetchColumn() ?: ''));
    }

    /**
     * Read-only loader returning only the non-cancelled Grooming performed services
     * on an appointment that the given Salon Worker position is eligible to perform.
     * Ineligible services are excluded server-side. Never writes participation records.
     *
     * @return array<int, array<string, mixed>>
     */
    public static function loadEligiblePerformedServiceLines(\PDO $db, int $appointmentId, string $workerPosition): array
    {
        $stmt = $db->prepare(
            "SELECT ps.performed_service_id, ps.service_id, ps.performed_status,
                    p.pet_id, p.pet_name, p.species, p.breed, p.sex, p.weight_kg, p.notes,
                    sv.service_name, sv.grooming_category, sv.estimated_duration_minutes,
                    ps.performed_price AS requested_price
             FROM appointment_pet ap
             JOIN pet p ON p.pet_id = ap.pet_id
             JOIN performed_service ps ON ps.appointment_pet_id = ap.appointment_pet_id
             JOIN service sv ON sv.service_id = ps.service_id
             WHERE ap.appointment_id = ?
               AND sv.service_category = 'grooming'
               AND ps.performed_status <> 'cancelled'
             ORDER BY p.pet_name, sv.service_name, ps.performed_service_id"
        );
        $stmt->execute([$appointmentId]);
        $rows = $stmt->fetchAll();

        return array_values(array_filter(
            $rows,
            static fn(array $row): bool => self::isPositionEligibleForGroomingService(
                $workerPosition,
                (int)$row['service_id'],
                isset($row['grooming_category']) && $row['grooming_category'] !== '' ? (string)$row['grooming_category'] : null
            )
        ));
    }

    /**
     * Evaluate direct appointment-detail authorization and visible service lines for a Salon Worker.
     * Enforces active status (Pending/In Progress only) and strict whole-appointment eligibility.
     * Strictly read-only; never creates or modifies participation records.
     *
     * @return array{allowed: bool, reason?: string, lines: array<int, array<string, mixed>>, pets: array<int, array<string, mixed>>}
     */
    public static function resolveWorkerAppointmentDetailView(
        \PDO $db,
        int $appointmentId,
        string $appointmentStatus,
        string $workerPosition,
        bool $isScheduled = true
    ): array {
        if (!in_array($appointmentStatus, self::WORKER_VISIBLE_APPOINTMENT_STATUSES, true)) {
            return [
                'allowed' => false,
                'reason' => 'Access denied: only active Pending and In Progress appointments are accessible to Salon Workers.',
                'lines' => [],
                'pets' => [],
            ];
        }

        if ($appointmentStatus === 'Pending' && !$isScheduled) {
            return [
                'allowed' => false,
                'reason' => 'Access denied: unconfirmed customer booking requests are not accessible to Salon Workers.',
                'lines' => [],
                'pets' => [],
            ];
        }

        $services = GroomingWorkflowService::loadAppointmentServicesForEligibility($db, $appointmentId);
        if (!GroomingWorkflowService::isPositionEligibleForAppointmentServices($workerPosition, $services)) {
            return [
                'allowed' => false,
                'reason' => 'Access denied: this appointment contains services outside your position eligibility.',
                'lines' => [],
                'pets' => [],
            ];
        }

        $petsById = [];
        foreach ($services as $row) {
            $pid = (int)($row['pet_id'] ?? 0);
            if (!isset($petsById[$pid])) {
                $petsById[$pid] = [
                    'pet_id' => $pid,
                    'pet_name' => $row['pet_name'] ?? '',
                    'species' => $row['species'] ?? '',
                    'breed' => $row['breed'] ?? '',
                    'sex' => $row['sex'] ?? '',
                    'weight_kg' => $row['weight_kg'] ?? null,
                    'notes' => $row['notes'] ?? null,
                ];
            }
        }

        return [
            'allowed' => true,
            'lines' => $services,
            'pets' => array_values($petsById),
        ];
    }

    /**
     * Determine whether the current /staff/appointments* request is in Salon Worker mode.
     * - Regular SALON_WORKER accounts (and dual-role staff who explicitly switched to grooming-salon-worker)
     *   always get the Salon Worker interface.
     * - Super Admin always gets the Salon Worker interface on /staff/appointments* (Receptionist actions live at
     *   /grooming/receptionist/* and Business Manager views live at /manager/*).
     *
     * @param array<int, string> $roles
     */
    public static function isSalonWorkerAppointmentView(array $roles, bool $isSuperAdmin, string $activeWorkspaceInterface): bool
    {
        if ($isSuperAdmin) {
            return true;
        }
        if ($activeWorkspaceInterface === 'grooming-salon-worker' && in_array('SALON_WORKER', $roles, true)) {
            return true;
        }
        $hasReceptionistOrManager = in_array('RECEPTIONIST', $roles, true)
            || in_array('BUSINESS_MANAGER', $roles, true);
        return !$hasReceptionistOrManager && in_array('SALON_WORKER', $roles, true);
    }

    public function appointments(): void
    {
        $unit = Units::groomingId();
        $eid = $this->requireStaff('appointment.view', $unit);
        $uid = (int)Session::get('user_id');
        $roles = $this->getStaffRoles($uid, $unit);
        // System Administrator, Inventory Manager, and retired legacy workspace roles have no operational appointment access
        if (!self::hasGroomingOperationalAccess($roles, $this->isSuperAdmin())) {
            $this->forbidden('Operational appointment access is not granted to this role.');
        }
        $isSuper = $this->isSuperAdmin();

        GroomingWorkflowService::syncDueConfirmedAppointmentsToPending($this->db);

        $activeIface = (string)Session::get('active_workspace_interface', '');
        $isSalonWorker = self::isSalonWorkerAppointmentView($roles, $isSuper, $activeIface);

        if ($isSalonWorker) {
            $workerPosition = $isSuper ? 'Master Stylist' : self::getEmployeePosition($this->db, $eid, $unit);
            $rows = GroomingWorkflowService::loadSalonWorkerActiveAppointments($this->db, $workerPosition);
            $filter = $this->get('status');
            if ($filter !== '' && in_array($filter, GroomingWorkflowService::WORKER_ACTIVE_APPOINTMENT_STATUSES, true)) {
                $rows = array_values(array_filter($rows, static fn(array $r): bool => (string)$r['status_name'] === $filter));
            } else {
                $filter = '';
            }
            $this->render('staff/appointments', [
                'title' => 'Appointments · Salon Worker',
                'unitId' => $unit,
                'rows' => $rows,
                'statuses' => GroomingWorkflowService::WORKER_ACTIVE_APPOINTMENT_STATUSES,
                'filter' => $filter,
                'isSalonWorker' => true,
                'cancellationReasons' => GroomingWorkflowService::CANCELLATION_REASONS,
            ]);
            return;
        }

        $filter = $this->get('status');
        [$sql, $args] = self::buildAppointmentsListQuery($unit, true, '', $filter);
        $q = $this->db->prepare($sql);
        $q->execute($args);
        $statuses = $this->db->query('SELECT status_name FROM appointment_status ORDER BY sort_order')->fetchAll(\PDO::FETCH_COLUMN);
        $this->render('staff/appointments', [
            'title' => 'Grooming appointment requests',
            'unitId' => $unit,
            'rows' => $q->fetchAll(),
            'statuses' => $statuses,
            'filter' => $filter,
            'isSalonWorker' => false,
            'cancellationReasons' => GroomingWorkflowService::CANCELLATION_REASONS,
        ]);
    }

    public function appointment(int $id): void
    {
        $unit = Units::groomingId();
        $eid = $this->requireStaff('appointment.view', $unit);
        $uid = (int)Session::get('user_id');
        $roles = $this->getStaffRoles($uid, $unit);
        if (!self::hasGroomingOperationalAccess($roles, $this->isSuperAdmin())) {
            $this->forbidden('Operational appointment access is not granted to this role.');
        }
        $isSuper = $this->isSuperAdmin();

        GroomingWorkflowService::syncDueConfirmedAppointmentsToPending($this->db);

        $activeIface = (string)Session::get('active_workspace_interface', '');
        $isSalonWorker = self::isSalonWorkerAppointmentView($roles, $isSuper, $activeIface);
        $isReceptionist = !$isSalonWorker && in_array('RECEPTIONIST', $roles, true);
        $isAllAccess = $isSuper
            || in_array('RECEPTIONIST', $roles, true)
            || in_array('BUSINESS_MANAGER', $roles, true);

        $s = $this->db->prepare('SELECT a.*, st.status_name, c.first_name, c.last_name, c.phone, ua.email
            FROM appointment a JOIN appointment_status st ON st.appointment_status_id=a.appointment_status_id
            JOIN customer c ON c.customer_id=a.customer_id JOIN user_account ua ON ua.user_account_id=c.user_account_id
            WHERE a.appointment_id=? AND a.business_unit_id=?');
        $s->execute([$id, $unit]);
        $a = $s->fetch() ?: $this->notFound();

        if ($isAllAccess) {
            try {
                $petsStmt = $this->db->prepare('SELECT p.pet_id, p.pet_name, p.species, p.breed, p.sex, p.date_of_birth, p.weight_kg, p.color_markings, p.image_url, p.notes FROM appointment_pet ap JOIN pet p ON p.pet_id=ap.pet_id WHERE ap.appointment_id=? ORDER BY p.pet_name');
                $petsStmt->execute([$id]);
                $pets = $petsStmt->fetchAll();
            } catch (\Throwable) {
                $petsStmt = $this->db->prepare('SELECT p.pet_id, p.pet_name, p.species, p.breed, p.sex, p.weight_kg, p.notes FROM appointment_pet ap JOIN pet p ON p.pet_id=ap.pet_id WHERE ap.appointment_id=? ORDER BY p.pet_name');
                $petsStmt->execute([$id]);
                $pets = $petsStmt->fetchAll();
            }
            $lines = AppointmentController::lines($this->db, $id);
        } else {
            $workerPosition = self::getEmployeePosition($this->db, $eid, $unit);
            $isScheduled = !empty($a['appointment_begin']) || !empty($a['confirmed_at']);
            $detail = self::resolveWorkerAppointmentDetailView($this->db, $id, (string)$a['status_name'], $workerPosition, $isScheduled);
            if (!$detail['allowed']) {
                $this->forbidden((string)($detail['reason'] ?? 'Access denied.'));
            }
            $pets = $detail['pets'];
            $lines = $detail['lines'];
            if ($pets !== []) {
                try {
                    $extraStmt = $this->db->prepare('SELECT p.pet_id, p.date_of_birth, p.color_markings, p.image_url FROM appointment_pet ap JOIN pet p ON p.pet_id=ap.pet_id WHERE ap.appointment_id=?');
                    $extraStmt->execute([$id]);
                    $extraById = [];
                    foreach ($extraStmt->fetchAll() as $er) {
                        $extraById[(int)$er['pet_id']] = $er;
                    }
                    foreach ($pets as &$pRow) {
                        $pidKey = (int)($pRow['pet_id'] ?? 0);
                        if ($pidKey > 0 && isset($extraById[$pidKey])) {
                            $pRow['date_of_birth'] = $extraById[$pidKey]['date_of_birth'] ?? null;
                            $pRow['color_markings'] = $extraById[$pidKey]['color_markings'] ?? null;
                            $pRow['image_url'] = $extraById[$pidKey]['image_url'] ?? null;
                        }
                    }
                    unset($pRow);
                } catch (\Throwable) {
                    // Optional pet metadata columns unavailable in minimal schemas
                }
            }
        }

        $statusName = (string)$a['status_name'];
        $isScheduled = !empty($a['appointment_begin']) || !empty($a['confirmed_at']);
        $allowedNextStatus = ($isSalonWorker && ($statusName === 'In Progress' || $isScheduled))
            ? GroomingWorkflowService::allowedNextAppointmentStatus($statusName)
            : null;
        $canCancel = GroomingWorkflowService::isCancellableStatus($statusName)
            && ($isReceptionist || ($isSalonWorker && $isScheduled) || (!$isSalonWorker && $isAllAccess));

        $viewData = [
            'title' => 'Appointment #' . $id,
            'unitId' => $unit,
            'a' => $a,
            'pets' => $pets,
            'lines' => $lines,
            'next' => $isReceptionist ? (self::TRANSITIONS[$statusName] ?? []) : [],
            'canManage' => $isReceptionist,
            'isSalonWorker' => $isSalonWorker,
            'allowedNextStatus' => $allowedNextStatus,
            'canCancel' => $canCancel,
            'cancellationReasons' => GroomingWorkflowService::CANCELLATION_REASONS,
        ];

        if (isset($_GET['modal']) && (string)$_GET['modal'] === '1') {
            $viewData['isModalPartial'] = true;
            $rawReturnTo = trim((string)($_GET['return_to'] ?? ''));
            $viewData['returnToPath'] = in_array($rawReturnTo, ['/staff/appointments', '/staff/overview'], true) ? $rawReturnTo : '';
            header('Content-Type: text/html; charset=UTF-8');
            extract($viewData, EXTR_SKIP);
            require dirname(__DIR__) . '/Views/staff/_appointment_detail_parts.php';
            return;
        }

        $this->render('staff/appointment', $viewData);
    }

    private function resolveAllowedReturnTo(string $fallback): string
    {
        $raw = trim((string)($_POST['return_to'] ?? ''));
        return in_array($raw, ['/staff/appointments', '/staff/overview'], true) ? $raw : $fallback;
    }

    public function startAppointment(int $id): void
    {
        $unit = Units::groomingId();
        $eid = $this->requireStaff('appointment.view', $unit);
        CSRF::check();
        $uid = (int)Session::get('user_id');

        $result = GroomingWorkflowService::transitionAppointmentStatus(
            $this->db,
            $id,
            'In Progress',
            $uid,
            $eid
        );

        if (!$result['ok']) {
            $code = (int)($result['code'] ?? 422);
            $msg = (string)($result['error'] ?? 'Unable to start appointment.');
            if ($code === 403) {
                $this->forbidden($msg);
            }
            if ($code === 404) {
                $this->notFound();
            }
            Session::flash('error', $msg);
            $this->redirect("/staff/appointments/$id");
        }

        Session::flash('success', "Appointment #{$id} is now In Progress.");
        $this->redirect($this->resolveAllowedReturnTo("/staff/appointments/$id"));
    }

    public function completeAppointment(int $id): void
    {
        $unit = Units::groomingId();
        $eid = $this->requireStaff('appointment.view', $unit);
        CSRF::check();
        $uid = (int)Session::get('user_id');

        $result = GroomingWorkflowService::transitionAppointmentStatus(
            $this->db,
            $id,
            'Completed',
            $uid,
            $eid
        );

        if (!$result['ok']) {
            $code = (int)($result['code'] ?? 422);
            $msg = (string)($result['error'] ?? 'Unable to complete appointment.');
            if ($code === 403) {
                $this->forbidden($msg);
            }
            if ($code === 404) {
                $this->notFound();
            }
            Session::flash('error', $msg);
            $this->redirect("/staff/appointments/$id");
        }

        Session::flash('success', "Appointment #{$id} marked as Completed.");
        $this->redirect($this->resolveAllowedReturnTo('/staff/appointments'));
    }

    public function setStatus(int $id): void
    {
        $unit = Units::groomingId();
        $eid = $this->requireStaff('appointment.process', $unit);
        CSRF::check();
        $uid = (int)Session::get('user_id');
        $roles = $this->getStaffRoles($uid, $unit);

        // Only Receptionist and Business Manager can change request status here
        $canProcess = $this->isSuperAdmin()
            || in_array('RECEPTIONIST', $roles, true)
            || in_array('BUSINESS_MANAGER', $roles, true);
        if (!$canProcess) {
            $this->forbidden('Only Receptionist and Business Manager can change appointment status.');
        }

        $target = $this->post('status');
        if ($target === 'No-Show') {
            Session::flash('error', 'No-Show is not a separate Grooming appointment status. Cancel the appointment with reason "Customer did not show up".');
            $this->redirect("/staff/appointments/$id");
        }

        if ($target === 'Cancelled') {
            $reason = trim((string)($this->post('cancellation_reason') ?: $this->post('reason')));
            $res = GroomingWorkflowService::cancelGroomingAppointment($this->db, $id, $reason, $uid, $eid, true);
            if (!$res['ok']) {
                $code = (int)($res['code'] ?? 422);
                $msg = (string)($res['error'] ?? 'Unable to cancel appointment.');
                if ($code === 403) {
                    $this->forbidden($msg);
                }
                if ($code === 404) {
                    $this->notFound();
                }
                Session::flash('error', $msg);
                $this->redirect("/staff/appointments/$id");
            }
            Session::flash('success', "Appointment #{$id} has been cancelled.");
            $this->redirect("/staff/appointments/$id");
        }

        $s = $this->db->prepare('SELECT a.customer_id, a.appointment_status_id, a.preferred_date, a.preferred_time, st.status_name FROM appointment a JOIN appointment_status st ON st.appointment_status_id=a.appointment_status_id WHERE a.appointment_id=? AND a.business_unit_id=?');
        $s->execute([$id, $unit]);
        $cur = $s->fetch() ?: $this->notFound();
        if (!in_array($target, self::TRANSITIONS[$cur['status_name']] ?? [], true)) {
            Session::flash('error', "Cannot change a request from {$cur['status_name']} to that status.");
            $this->redirect("/staff/appointments/$id");
        }

        $t = $this->db->prepare('SELECT appointment_status_id FROM appointment_status WHERE status_name=?');
        $t->execute([$target]);
        $tid = (int)$t->fetchColumn();
        $hasCols = GroomingWorkflowService::hasAppointmentWorkflowColumns($this->db);

        $this->db->beginTransaction();
        try {
            $lockStmt = $this->db->prepare('SELECT appointment_id FROM appointment WHERE appointment_id=? AND business_unit_id=? FOR UPDATE');
            $lockStmt->execute([$id, $unit]);

            if ($target === 'Confirmed') {
                $dateStr = (string)$cur['preferred_date'];
                $timeStr = (string)($cur['preferred_time'] ?: '09:00:00');
                $durationMinutes = \App\Models\AppointmentScheduleValidator::calculateAppointmentDuration($this->db, $id, 60);
                $valResult = \App\Models\AppointmentScheduleValidator::validateAppointment(
                    $this->db,
                    $unit,
                    $dateStr,
                    $timeStr,
                    $durationMinutes,
                    $id,
                    null,
                    true
                );
                if (!$valResult['valid']) {
                    $this->db->rollBack();
                    Session::flash('error', "Cannot confirm appointment #{$id}: " . (string)$valResult['error']);
                    $this->redirect("/staff/appointments/$id");
                }
                $beginDt = $valResult['start_dt']->format('Y-m-d H:i:s');
                $endDt = $valResult['end_dt']->format('Y-m-d H:i:s');
                if ($hasCols) {
                    $u = $this->db->prepare('UPDATE appointment SET appointment_status_id=?, appointment_begin=COALESCE(appointment_begin, ?), appointment_end=COALESCE(appointment_end, ?), confirmed_at=COALESCE(confirmed_at, UTC_TIMESTAMP()) WHERE appointment_id=? AND business_unit_id=? AND appointment_status_id=?');
                } else {
                    $u = $this->db->prepare('UPDATE appointment SET appointment_status_id=?, appointment_begin=COALESCE(appointment_begin, ?), appointment_end=COALESCE(appointment_end, ?) WHERE appointment_id=? AND business_unit_id=? AND appointment_status_id=?');
                }
                $u->execute([$tid, $beginDt, $endDt, $id, $unit, $cur['appointment_status_id']]);
            } else {
                $u = $this->db->prepare('UPDATE appointment SET appointment_status_id=? WHERE appointment_id=? AND business_unit_id=? AND appointment_status_id=?');
                $u->execute([$tid, $id, $unit, $cur['appointment_status_id']]);
            }

            if ($u->rowCount()) {
                if ($target === 'Confirmed') {
                    self::seedMissingGroomingPerformedServices($this->db, $id);
                } elseif ($target === 'Rejected') {
                    \App\Services\CustomerNotificationService::notifyAppointmentRejected(
                        $this->db,
                        (int)($cur['customer_id'] ?? 0),
                        $id,
                        (int)$unit,
                        trim((string)($_POST['reason'] ?? ''))
                    );
                }

                Audit::record(
                    $this->db,
                    'appointment.status_changed',
                    "Grooming appointment #$id status changed from {$cur['status_name']} to $target.",
                    $unit,
                    $uid,
                    null,
                    $cur['status_name'],
                    $target,
                    'appointment',
                    $id
                );
            }
            $this->db->commit();
        } catch (\Throwable $e) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $e;
        }

        if ($target === 'Confirmed') {
            GroomingWorkflowService::syncDueConfirmedAppointmentsToPending($this->db);
        }

        Session::flash($u->rowCount() ? 'success' : 'error', $u->rowCount() ? "Status changed to $target." : 'The request was changed by someone else. Please review it again.');
        $this->redirect("/staff/appointments/$id");
    }

    public function cancelAppointment(int $id): void
    {
        $unit = Units::groomingId();
        $eid = $this->requireStaff('appointment.view', $unit);
        CSRF::check();
        $uid = (int)Session::get('user_id');
        $roles = $this->getStaffRoles($uid, $unit);

        if (!self::hasGroomingOperationalAccess($roles, $this->isSuperAdmin())) {
            $this->forbidden('Only authorized Grooming staff can cancel Grooming appointments.');
        }

        $reason = trim((string)($this->post('cancellation_reason') ?: $this->post('reason')));
        $result = GroomingWorkflowService::cancelGroomingAppointment(
            $this->db,
            $id,
            $reason,
            $uid,
            $eid,
            true
        );

        $isSalonWorker = self::isSalonWorkerAppointmentView(
            $roles,
            $this->isSuperAdmin(),
            (string)Session::get('active_workspace_interface', '')
        );

        if (!$result['ok']) {
            $code = (int)($result['code'] ?? 422);
            $msg = (string)($result['error'] ?? 'Unable to cancel appointment.');
            if ($code === 403) {
                $this->forbidden($msg);
            }
            if ($code === 404) {
                $this->notFound();
            }
            Session::flash('error', $msg);
            $this->redirect($isSalonWorker ? '/staff/appointments' : "/staff/appointments/$id");
        }

        Session::flash('success', "Appointment #{$id} has been cancelled.");
        $this->redirect($isSalonWorker ? '/staff/appointments' : "/staff/appointments/$id");
    }

    public function reassignAppointment(int $id): void
    {
        $unit = Units::groomingId();
        $this->requireStaff('appointment.process', $unit);
        CSRF::check();
        $uid = (int)Session::get('user_id');
        $roles = $this->getStaffRoles($uid, $unit);

        $canProcess = $this->isSuperAdmin()
            || in_array('RECEPTIONIST', $roles, true)
            || in_array('BUSINESS_MANAGER', $roles, true);
        if (!$canProcess) {
            $this->forbidden('Only Receptionist and Business Manager can manage Grooming appointments.');
        }

        http_response_code(422);
        Session::flash('error', 'Grooming appointments no longer use per-employee assignment or reassignment.');
        $this->redirect("/staff/appointments/$id");
    }

    private function get(string $k): string
    {
        $v = $_GET[$k] ?? '';
        return is_string($v) ? trim($v) : '';
    }
}
