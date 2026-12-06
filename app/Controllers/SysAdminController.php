<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\Controller;
use App\Core\CSRF;
use App\Core\Session;
use App\Models\AdminAccountService;
use App\Models\Audit;
use App\Models\Units;
use App\Services\EmployeeInvitationService;
use App\Services\ExistingCustomerEmployeeAssignmentService;

final class SysAdminController extends Controller
{
    private function unitEmployees(int $unitId): array
    {
        return EmployeeInvitationService::listUnitEmployeesWithInvitationState($this->db, $unitId);
    }

    /**
     * Verify that the target employee belongs to $unitId and is not a Super Administrator.
     * Enforces backend business-unit isolation (403 Forbidden if cross-unit).
     */
    private function verifyEmployeeInUnit(int $employeeId, int $unitId): array
    {
        $stmt = $this->db->prepare(
            "SELECT e.employee_id, e.user_account_id, e.business_unit_id, e.first_name, e.last_name, e.position, e.employee_status,
                    ua.email, ua.account_status, ua.is_super_admin
             FROM employee e
             JOIN user_account ua ON ua.user_account_id = e.user_account_id
             WHERE e.employee_id = ?"
        );
        $stmt->execute([$employeeId]);
        $emp = $stmt->fetch();
        if (!$emp) {
            $this->notFound();
        }
        if ((bool)$emp['is_super_admin']) {
            $this->forbidden('Global System Administrator accounts cannot be modified through business-unit employee endpoints.');
        }

        $roleInUnit = $this->db->prepare(
            'SELECT 1 FROM account_role WHERE user_account_id = ? AND business_unit_id = ? LIMIT 1'
        );
        $roleInUnit->execute([(int)$emp['user_account_id'], $unitId]);
        $belongs = ((int)$emp['business_unit_id'] === $unitId) || (bool)$roleInUnit->fetchColumn();

        if (!$belongs) {
            $this->forbidden('Access denied: you cannot manage an employee belonging to another business unit.');
        }
        return $emp;
    }

    private function isPetOrVet(string $unitName): bool
    {
        return in_array($unitName, [Units::PET_STORE, Units::VET_CLINIC, Units::GROOMING], true);
    }

    private function isPetStore(string $unitName): bool
    {
        return $this->isPetOrVet($unitName);
    }

    private function suffix(bool $isSuper, int $unitId): string
    {
        return $isSuper ? '?unit_id=' . $unitId : '';
    }

    /** Shared view data for the employees page (and the Pet Store dashboard employee form). */
    private function employeesData(
        int $unitId,
        string $unitName,
        bool $isSuper,
        array $errors = [],
        array $old = [],
        array $assignErrors = [],
        array $assignOld = [],
        string $activeModalTab = 'invite'
    ): array {
        $all = $this->unitEmployees($unitId);
        $invitations = EmployeeInvitationService::listUnitInvitations($this->db, $unitId);
        return [
            'title' => "Employees · $unitName System Admin",
            'activeTab' => 'employees',
            'unitId' => $unitId,
            'unitName' => $unitName,
            'isSuper' => $isSuper,
            'isPetStore' => $this->isPetStore($unitName),
            'allUnits' => $isSuper ? Units::all() : [],
            'allEmployees' => $all,
            'employees' => $all,
            'unitInvitations' => $invitations,
            'positions' => AdminAccountService::positionsForUnit($unitId, true),
            'allPositions' => AdminAccountService::positionsForUnit($unitId, false),
            'assignableRoles' => AdminAccountService::assignableRolesForUnit($unitName),
            'errors' => $errors,
            'old' => $old,
            'assignErrors' => $assignErrors,
            'assignOld' => $assignOld,
            'activeModalTab' => $activeModalTab,
        ];
    }

    public function dashboard(?int $routeUnitId = null): void
    {
        [, , $unitId, $unitName, $isSuper] = $this->requireSystemAdmin($routeUnitId);
        $employees = $this->unitEmployees($unitId);
        $positions = AdminAccountService::positionsForUnit($unitId, false);
        $assignableRoles = AdminAccountService::assignableRolesForUnit($unitName);

        // Administrative Attention items (scoped strictly to current business unit)
        $attentionItems = [];

        // 1. Genuinely pending, unexpired employee invitations from employee_invitation
        $pendingInvites = EmployeeInvitationService::listPendingInvitationsForUnit($this->db, $unitId);
        $counts = EmployeeInvitationService::summarizeUnitEmployeeCounts($employees, $pendingInvites);
        $activeEmployees = $counts['active_employees'];
        $totalEmployees = $counts['total_employees'];
        $totalRoles = count($assignableRoles);
        $activePositionCount = count(array_filter($positions, fn($p) => $p['position_status'] === 'active'));
        $totalPositionCount = count($positions);
        $sysAdminCount = $counts['active_sysadmin_count'];

        foreach ($pendingInvites as $inv) {
            $attentionItems[] = [
                'type' => 'pending_invitation',
                'badge' => 'Pending Invitation',
                'badge_class' => 'warn',
                'title' => "Invitation pending for {$inv['first_name']} {$inv['last_name']}",
                'subtitle' => "{$inv['email']} · Intended position: {$inv['position']}",
                'time' => $inv['created_at'],
                'action_url' => '/sysadmin/employees' . $this->suffix($isSuper, $unitId),
                'action_label' => 'View in Employees',
            ];
        }

        // 2. Inactive employee profiles in this unit
        $inactiveAccounts = $this->db->prepare(
            "SELECT e.employee_id, e.first_name, e.last_name, e.position, ua.email, e.updated_at
             FROM employee e
             JOIN user_account ua ON ua.user_account_id = e.user_account_id
             WHERE e.business_unit_id = ? AND e.employee_status = 'inactive'
             ORDER BY e.updated_at DESC"
        );
        $inactiveAccounts->execute([$unitId]);
        foreach ($inactiveAccounts->fetchAll() as $inact) {
            $attentionItems[] = [
                'type' => 'inactive_account',
                'badge' => 'Inactive Employee',
                'badge_class' => 'neutral',
                'title' => "Inactive employee: {$inact['first_name']} {$inact['last_name']}",
                'subtitle' => "{$inact['email']} · Position: {$inact['position']}",
                'time' => $inact['updated_at'],
                'action_url' => '/sysadmin/employees' . $this->suffix($isSuper, $unitId),
                'action_label' => 'Review Account',
            ];
        }

        // Recent administrative activity (most recent relevant events from audit_log for this unit)
        $recentActivityData = Audit::activityForUnit($unitId, [], 1, 6);
        $recentActivity = $recentActivityData['rows'];

        $data = $this->employeesData($unitId, $unitName, $isSuper);
        $data['title'] = "$unitName System Administrator · Overview";
        $data['activeTab'] = 'dashboard';
        $data['positions'] = $this->isPetStore($unitName) ? $data['positions'] : $positions;
        $data['activePositionCount'] = $activePositionCount;
        $data['totalPositionCount'] = $totalPositionCount;
        $data['totalEmployees'] = $totalEmployees;
        $data['activeEmployees'] = $activeEmployees;
        $data['totalRoles'] = $totalRoles;
        $data['sysAdminCount'] = $sysAdminCount;
        $data['attentionItems'] = $attentionItems;
        $data['recentActivity'] = $recentActivity;
        $data['recentLogs'] = Audit::recent(10, $unitId);
        $this->render('sysadmin/dashboard', $data);
    }

    /** Render the unit employees page with consistent pagination and view state. */
    private function renderEmployeesPage(
        int $unitId,
        string $unitName,
        bool $isSuper,
        array $errors = [],
        array $old = [],
        array $assignErrors = [],
        array $assignOld = [],
        string $activeModalTab = 'invite'
    ): void {
        $data = $this->employeesData($unitId, $unitName, $isSuper, $errors, $old, $assignErrors, $assignOld, $activeModalTab);
        if ($this->isPetStore($unitName)) {
            $perPage = 6;
            $all = $data['allEmployees'];
            $totalEmployees = count($all);
            $totalPages = max(1, (int)ceil($totalEmployees / $perPage));
            $currentPage = max(1, (int)($_GET['page'] ?? 1));
            if ($currentPage > $totalPages) {
                $currentPage = $totalPages;
            }
            $offset = ($currentPage - 1) * $perPage;
            $data['currentPage'] = $currentPage;
            $data['totalPages'] = $totalPages;
            $data['perPage'] = $perPage;
            $data['totalEmployees'] = $totalEmployees;
            $data['employees'] = array_slice($all, $offset, $perPage);
        }
        $this->render('sysadmin/employees', $data);
    }

    public function employees(?int $routeUnitId = null): void
    {
        [, , $unitId, $unitName, $isSuper] = $this->requireSystemAdmin($routeUnitId);
        $this->renderEmployeesPage($unitId, $unitName, $isSuper);
    }

    public function storeEmployee(?int $routeUnitId = null): void
    {
        [$actorUid, , $unitId, $unitName, $isSuper] = $this->requireSystemAdmin($routeUnitId);
        CSRF::check();

        $rawRoles = $_POST['roles'] ?? ($_POST['role_ids'] ?? []);
        if (!is_array($rawRoles)) {
            $rawRoles = $rawRoles !== '' ? [$rawRoles] : [];
        }
        $position = $this->post('position');

        // Automatically assign initial role(s) for position if not already present
        if ($position !== '') {
            $initRoles = AdminAccountService::initialRolesForPosition($position, $unitName);
            foreach (array_reverse($initRoles) as $initRole) {
                if (!in_array($initRole, $rawRoles, true)) {
                    array_unshift($rawRoles, $initRole);
                }
            }
        }

        $input = [
            'full_name' => $this->post('full_name'),
            'first_name' => $this->post('first_name'),
            'last_name' => $this->post('last_name'),
            'email' => $this->post('email'),
            'username' => $this->post('username'),
            'business_unit_id' => $unitId,
            'position' => $position,
            'roles' => $rawRoles,
            'phone' => $this->post('phone'),
            'is_invitation' => true,
        ];

        $res = (new EmployeeInvitationService($this->db))->createInvitationForUnit($actorUid, $unitId, $input);
        if (!$res['ok']) {
            if (!empty($res['actor_unauthorized']) || ($res['status'] ?? 422) === 403) {
                $this->forbidden((string)($res['errors']['general'] ?? 'You are not authorized to create employee invitations for this business unit.'));
            }
            $errStatus = in_array((int)($res['status'] ?? 422), [409, 422], true) ? (int)$res['status'] : 422;
            http_response_code($errStatus);
            Session::flash('error', 'Could not create employee invitation. Please check the form errors.');
            $oldSafe = $input;
            unset($oldSafe['password']);
            $this->renderEmployeesPage($unitId, $unitName, $isSuper, $res['errors'] ?? [], $oldSafe);
            return;
        }

        if (!empty($res['email_submitted'])) {
            Session::flash('success', "Employee invitation created and email submitted for {$input['email']}.");
        } else {
            Session::flash('error', "Employee invitation was created for {$input['email']}, but the invitation email could not be submitted right now. You can retry sending it from Pending Invitations.");
        }
        $this->redirect('/sysadmin/employees' . $this->suffix($isSuper, $unitId));
    }

    /**
     * Authenticated, business-unit-authorized JSON lookup of eligible existing customer accounts
     * for direct employee assignment. Never exposes credentials or enumerates non-customer accounts.
     */
    public function searchEligibleCustomers(?int $routeUnitId = null): void
    {
        [$actorUid, , $unitId] = $this->requireSystemAdmin($routeUnitId);

        if (!headers_sent()) {
            header('Content-Type: application/json; charset=UTF-8');
            header('Cache-Control: no-store, no-cache, must-revalidate');
            header('Pragma: no-cache');
        }

        // Session-scoped sliding-window throttle: max 30 lookups per 60 seconds
        $nowTs = time();
        $recentTs = array_values(array_filter(
            (array)Session::get('_eligible_customer_lookup_ts', []),
            static fn($ts): bool => is_int($ts) && ($nowTs - $ts) < 60
        ));
        if (count($recentTs) >= 30) {
            http_response_code(429);
            echo json_encode([
                'ok' => false,
                'error' => 'Too many customer searches. Please wait a moment and try again.',
                'customers' => [],
            ], JSON_THROW_ON_ERROR);
            return;
        }
        $recentTs[] = $nowTs;
        Session::set('_eligible_customer_lookup_ts', $recentTs);

        $q = is_string($_GET['q'] ?? null) ? trim($_GET['q']) : '';
        $res = (new ExistingCustomerEmployeeAssignmentService($this->db))
            ->searchEligibleCustomers($actorUid, $unitId, $q, ExistingCustomerEmployeeAssignmentService::LOOKUP_DEFAULT_LIMIT);

        http_response_code((int)$res['status']);
        $payload = [
            'ok' => (bool)$res['ok'],
            'customers' => $res['customers'],
        ];
        if (isset($res['error'])) {
            $payload['error'] = (string)$res['error'];
        }
        echo json_encode($payload, JSON_THROW_ON_ERROR);
    }

    /**
     * Directly assign an existing eligible customer account as an employee within the authorized unit.
     * Does not create an invitation, send email, create a user_account, or modify credentials.
     */
    public function assignExistingCustomer(?int $routeUnitId = null): void
    {
        [$actorUid, , $unitId, $unitName, $isSuper] = $this->requireSystemAdmin($routeUnitId);
        CSRF::check();

        $rawRoles = $_POST['roles'] ?? ($_POST['role_ids'] ?? []);
        if (!is_array($rawRoles)) {
            $rawRoles = $rawRoles !== '' ? [$rawRoles] : [];
        }
        $position = $this->post('position');

        if ($position !== '') {
            $initRoles = AdminAccountService::initialRolesForPosition($position, $unitName);
            foreach (array_reverse($initRoles) as $initRole) {
                if (!in_array($initRole, $rawRoles, true)) {
                    array_unshift($rawRoles, $initRole);
                }
            }
        }

        $input = [
            'user_account_id' => $this->post('user_account_id'),
            'business_unit_id' => $unitId,
            'position' => $position,
            'roles' => $rawRoles,
        ];

        $res = (new ExistingCustomerEmployeeAssignmentService($this->db))
            ->assignExistingCustomerToUnit($actorUid, $unitId, $input);

        if (!$res['ok']) {
            if (!empty($res['actor_unauthorized']) || ($res['status'] ?? 422) === 403) {
                $this->forbidden((string)($res['errors']['general'] ?? $res['errors']['business_unit_id'] ?? 'You are not authorized to assign employees for this business unit.'));
            }
            $errStatus = in_array((int)($res['status'] ?? 422), [409, 422, 503], true) ? (int)$res['status'] : 422;
            http_response_code($errStatus);
            $firstErr = reset($res['errors']) ?: 'Could not assign existing customer account. Please check the form errors.';
            Session::flash('error', (string)$firstErr);
            $assignOld = [
                'user_account_id' => $this->post('user_account_id'),
                'selected_customer_name' => $this->post('selected_customer_name'),
                'selected_customer_email' => $this->post('selected_customer_email'),
                'position' => $position,
                'roles' => $rawRoles,
            ];
            $this->renderEmployeesPage($unitId, $unitName, $isSuper, [], [], $res['errors'] ?? [], $assignOld, 'assign');
            return;
        }

        $fullName = (string)($res['full_name'] ?? 'Customer');
        $email = (string)($res['email'] ?? '');
        Session::flash(
            'success',
            "Directly assigned {$fullName} ({$email}) as an employee in {$unitName}. Existing login credentials and customer history remain unchanged; they must sign in with their email address to access employee workspaces (username login remains customer-only)."
        );
        $this->redirect('/sysadmin/employees' . $this->suffix($isSuper, $unitId));
    }

    public function updateEmployeeRoles(int $id): void
    {
        $employeeId = $id;
        [$actorUid, , $unitId, $unitName, $isSuper] = $this->requireSystemAdmin();
        CSRF::check();

        $emp = $this->verifyEmployeeInUnit($employeeId, $unitId);
        $targetUid = (int)$emp['user_account_id'];

        $rawRoles = $_POST['roles'] ?? [];
        if (!is_array($rawRoles)) {
            $rawRoles = $rawRoles !== '' ? [$rawRoles] : [];
        }
        $rawRoles = array_values(array_unique(array_filter(array_map(fn($v) => trim((string)$v), $rawRoles), fn($v) => $v !== '')));

        if (!$rawRoles) {
            http_response_code(422);
            Session::flash('error', 'Select at least one role for the employee within this business unit.');
            $this->redirect('/sysadmin/roles' . $this->suffix($isSuper, $unitId));
        }

        $allowedRoles = AdminAccountService::assignableRolesForUnit($unitName);
        $allowedByName = [];
        $allowedById = [];
        foreach ($allowedRoles as $ar) {
            $allowedByName[strtoupper((string)$ar['role_name'])] = $ar;
            $allowedById[(string)$ar['role_id']] = $ar;
        }

        $resolvedIds = [];
        $resolvedNames = [];
        $forbiddenRoleIds = $this->db->query(
            "SELECT role_id FROM role WHERE role_name IN ('SUPER_ADMINISTRATOR', 'SYSTEM_ADMINISTRATOR')"
        )->fetchAll(\PDO::FETCH_COLUMN);
        $forbiddenRoleIdStrings = array_map('strval', $forbiddenRoleIds ?: []);
        $retiredInvRoleId = (string)($this->db->query(
            "SELECT role_id FROM role WHERE role_name = 'INVENTORY_MANAGER' LIMIT 1"
        )->fetchColumn() ?: '');

        foreach ($rawRoles as $rv) {
            $norm = AdminAccountService::normalizeRoleName($rv);
            if (
                in_array($norm, AdminAccountService::NON_ASSIGNABLE_ADMIN_ROLES, true)
                || in_array(strtoupper($rv), AdminAccountService::NON_ASSIGNABLE_ADMIN_ROLES, true)
                || (ctype_digit($rv) && in_array($rv, $forbiddenRoleIdStrings, true))
            ) {
                $this->forbidden('Global System Administrator authority cannot be assigned as a business-unit role.');
            }
            if (
                $norm === 'INVENTORY_MANAGER'
                || strtoupper($rv) === 'INVENTORY_MANAGER'
                || ($retiredInvRoleId !== '' && ctype_digit($rv) && $rv === $retiredInvRoleId)
            ) {
                $this->forbidden('The Inventory Manager role has been retired and cannot be assigned.');
            }
            $rObj = ctype_digit($rv) ? ($allowedById[$rv] ?? null) : ($allowedByName[$norm] ?? ($allowedByName[strtoupper($rv)] ?? null));
            if (!$rObj) {
                http_response_code(422);
                Session::flash('error', "Role '$rv' is not valid for $unitName.");
                $this->redirect('/sysadmin/roles' . $this->suffix($isSuper, $unitId));
            }
            $resolvedIds[] = (int)$rObj['role_id'];
            $resolvedNames[] = (string)$rObj['role_name'];
        }
        $resolvedNames = array_values(array_unique($resolvedNames));
        sort($resolvedNames);

        $this->db->beginTransaction();
        try {
            $cur = $this->db->prepare(
                'SELECT r.role_name FROM account_role ar JOIN role r ON r.role_id = ar.role_id
                 WHERE ar.user_account_id = ? AND ar.business_unit_id = ? ORDER BY r.role_name'
            );
            $cur->execute([$targetUid, $unitId]);
            $oldNames = $cur->fetchAll(\PDO::FETCH_COLUMN);

            $added = array_values(array_diff($resolvedNames, $oldNames));
            $removed = array_values(array_diff($oldNames, $resolvedNames));

            if ($added || $removed) {
                $this->db->prepare('DELETE FROM account_role WHERE user_account_id = ? AND business_unit_id = ?')
                    ->execute([$targetUid, $unitId]);
                $ins = $this->db->prepare('INSERT INTO account_role (user_account_id, role_id, business_unit_id) VALUES (?, ?, ?)');
                foreach (array_unique($resolvedIds) as $rid) {
                    $ins->execute([$targetUid, $rid, $unitId]);
                }

                $who = "{$emp['first_name']} {$emp['last_name']}";
                $oldList = $oldNames ? implode(', ', $oldNames) : 'none';
                $newList = implode(', ', $resolvedNames);
                foreach ($added as $name) {
                    Audit::record($this->db, 'role.assigned', "Assigned role $name to $who in $unitName.", $unitId, $actorUid, $employeeId, $oldList, $newList, 'employee', $employeeId);
                }
                foreach ($removed as $name) {
                    Audit::record($this->db, 'role.removed', "Removed role $name from $who in $unitName.", $unitId, $actorUid, $employeeId, $oldList, $newList, 'employee', $employeeId);
                }
            }
            $this->db->commit();
        } catch (\Throwable $e) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $e;
        }

        Session::flash('success', ($added || $removed)
            ? "Updated roles for {$emp['first_name']} {$emp['last_name']} in $unitName."
            : 'No role changes were made.');
        $this->redirect('/sysadmin/roles' . $this->suffix($isSuper, $unitId));
    }

    /** Activate / deactivate an employee profile (home-unit employees only; preserves customer account access). */
    public function updateEmployeeStatus(int $id): void
    {
        $employeeId = $id;
        [$actorUid, , $unitId, $unitName, $isSuper] = $this->requireSystemAdmin();
        CSRF::check();

        $emp = $this->verifyEmployeeInUnit($employeeId, $unitId);
        if ((int)$emp['business_unit_id'] !== $unitId) {
            $this->forbidden('Access denied: only employees assigned to this business unit can be activated or deactivated here.');
        }
        $back = '/sysadmin/employees' . $this->suffix($isSuper, $unitId);

        if ((int)$emp['user_account_id'] === $actorUid) {
            http_response_code(422);
            Session::flash('error', 'You cannot change the status of your own account.');
            $this->renderEmployeesPage($unitId, $unitName, $isSuper);
            return;
        }

        if (EmployeeInvitationService::isAccountBlockedByUnacceptedInvitation($this->db, (int)$emp['user_account_id'])) {
            http_response_code(409);
            Session::flash('error', 'Account activation status cannot be changed while the employee has an unaccepted invitation. Use invitation actions instead.');
            $this->renderEmployeesPage($unitId, $unitName, $isSuper);
            return;
        }

        if ((string)$emp['account_status'] === 'suspended') {
            http_response_code(409);
            Session::flash('error', 'This account is globally suspended by a System Administrator and cannot be changed here.');
            $this->renderEmployeesPage($unitId, $unitName, $isSuper);
            return;
        }

        $target = $this->post('employee_status') !== '' ? $this->post('employee_status') : $this->post('account_status');
        if (!in_array($target, ['active', 'inactive'], true)) {
            http_response_code(422);
            Session::flash('error', 'Invalid employee status.');
            $this->renderEmployeesPage($unitId, $unitName, $isSuper);
            return;
        }
        $currentEmpStatus = (string)$emp['employee_status'];
        if ($currentEmpStatus === $target) {
            Session::flash('info', 'The employee profile already has that status.');
            $this->redirect($back);
        }

        $code = $target === 'inactive' ? 'employee.deactivated' : 'employee.reactivated';
        $verb = $target === 'inactive' ? 'Deactivated' : 'Reactivated';

        $this->db->beginTransaction();
        try {
            $uaLock = $this->db->prepare('SELECT account_status FROM user_account WHERE user_account_id = ? FOR UPDATE');
            $uaLock->execute([(int)$emp['user_account_id']]);
            $lockedAccountStatus = (string)$uaLock->fetchColumn();

            $empLock = $this->db->prepare('SELECT employee_status FROM employee WHERE employee_id = ? FOR UPDATE');
            $empLock->execute([$employeeId]);
            $lockedEmpStatus = (string)$empLock->fetchColumn();

            if (EmployeeInvitationService::isAccountBlockedByUnacceptedInvitation($this->db, (int)$emp['user_account_id'])) {
                $this->db->rollBack();
                http_response_code(409);
                Session::flash('error', 'Account activation status cannot be changed while the employee has an unaccepted invitation. Use invitation actions instead.');
                $this->renderEmployeesPage($unitId, $unitName, $isSuper);
                return;
            }

            if ($lockedAccountStatus === 'suspended') {
                $this->db->rollBack();
                http_response_code(409);
                Session::flash('error', 'This account is globally suspended by a System Administrator and cannot be changed here.');
                $this->renderEmployeesPage($unitId, $unitName, $isSuper);
                return;
            }

            if ($lockedEmpStatus === $target) {
                $this->db->rollBack();
                Session::flash('info', 'The employee profile already has that status.');
                $this->redirect($back);
            }

            // Mutate ONLY employee.employee_status so user_account and customer access stay intact.
            $this->db->prepare('UPDATE employee SET employee_status = ? WHERE employee_id = ?')
                ->execute([$target, $employeeId]);
            Audit::record(
                $this->db,
                $code,
                "$verb employee profile of {$emp['first_name']} {$emp['last_name']} ({$emp['email']}) in $unitName.",
                $unitId,
                $actorUid,
                $employeeId,
                $lockedEmpStatus,
                $target,
                'employee',
                $employeeId
            );
            $this->db->commit();
        } catch (\Throwable $e) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $e;
        }

        Session::flash('success', "$verb employee access for {$emp['first_name']} {$emp['last_name']}. Customer account access remains unaffected.");
        $this->redirect($back);
    }

    /** Change an employee's default position (must be an active position of the same unit). */
    public function updateEmployeePosition(int $id): void
    {
        $employeeId = $id;
        [$actorUid, , $unitId, $unitName, $isSuper] = $this->requireSystemAdmin();
        CSRF::check();

        $emp = $this->verifyEmployeeInUnit($employeeId, $unitId);
        if ((int)$emp['business_unit_id'] !== $unitId) {
            $this->forbidden('Access denied: only employees assigned to this business unit can be changed here.');
        }
        $back = '/sysadmin/employees' . $this->suffix($isSuper, $unitId);

        if (EmployeeInvitationService::isAccountBlockedByUnacceptedInvitation($this->db, (int)$emp['user_account_id'])) {
            http_response_code(409);
            Session::flash('error', 'Default position cannot be changed while the employee has an unaccepted invitation.');
            $this->renderEmployeesPage($unitId, $unitName, $isSuper);
            return;
        }

        if ((string)$emp['account_status'] !== 'active' || (string)$emp['employee_status'] !== 'active') {
            http_response_code(409);
            Session::flash('error', 'Inactive employee accounts must be reactivated before changing their default position.');
            $this->renderEmployeesPage($unitId, $unitName, $isSuper);
            return;
        }

        $newPos = $this->post('position');
        $chk = $this->db->prepare('SELECT position_name FROM business_position WHERE business_unit_id = ? AND position_name = ? AND position_status = "active"');
        $chk->execute([$unitId, $newPos]);
        $matched = $chk->fetchColumn();
        if (!$matched) {
            http_response_code(422);
            Session::flash('error', "'$newPos' is not an active position in $unitName.");
            $this->redirect($back);
        }
        $oldPos = (string)$emp['position'];
        if ($oldPos === (string)$matched) {
            Session::flash('info', 'The employee already holds that default position.');
            $this->redirect($back);
        }

        $this->db->beginTransaction();
        try {
            $uaLock = $this->db->prepare('SELECT account_status FROM user_account WHERE user_account_id = ? FOR UPDATE');
            $uaLock->execute([(int)$emp['user_account_id']]);
            $lockedAccountStatus = $uaLock->fetchColumn();

            $empLock = $this->db->prepare('SELECT employee_status, position FROM employee WHERE employee_id = ? FOR UPDATE');
            $empLock->execute([$employeeId]);
            $lockedEmp = $empLock->fetch();

            if (EmployeeInvitationService::isAccountBlockedByUnacceptedInvitation($this->db, (int)$emp['user_account_id'])) {
                $this->db->rollBack();
                http_response_code(409);
                Session::flash('error', 'Default position cannot be changed while the employee has an unaccepted invitation.');
                $this->renderEmployeesPage($unitId, $unitName, $isSuper);
                return;
            }

            if (
                $lockedAccountStatus !== 'active' ||
                !$lockedEmp ||
                (string)$lockedEmp['employee_status'] !== 'active'
            ) {
                $this->db->rollBack();
                http_response_code(409);
                Session::flash('error', 'Inactive employee accounts must be reactivated before changing their default position.');
                $this->renderEmployeesPage($unitId, $unitName, $isSuper);
                return;
            }

            $oldPos = (string)$lockedEmp['position'];
            if ($oldPos === (string)$matched) {
                $this->db->rollBack();
                Session::flash('info', 'The employee already holds that default position.');
                $this->redirect($back);
            }

            $this->db->prepare('UPDATE employee SET position = ? WHERE employee_id = ?')->execute([$matched, $employeeId]);
            Audit::record(
                $this->db,
                'employee.position_changed',
                "Changed default position of {$emp['first_name']} {$emp['last_name']} in $unitName.",
                $unitId,
                $actorUid,
                $employeeId,
                $oldPos,
                (string)$matched,
                'employee',
                $employeeId
            );
            $this->db->commit();
        } catch (\Throwable $e) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $e;
        }

        Session::flash('success', "Default position updated for {$emp['first_name']} {$emp['last_name']}.");
        $this->redirect($back);
    }

    /** Resend a pending or unreplaced expired invitation by $invitationId within the authorized unit. */
    public function resendEmployeeInvitation(int $id): void
    {
        [$actorUid, , $unitId, $unitName, $isSuper] = $this->requireSystemAdmin();
        CSRF::check();

        $res = (new EmployeeInvitationService($this->db))->resendInvitation($actorUid, $id, $unitId);
        if (!$res['ok']) {
            $status = (int)($res['status'] ?? 409);
            if ($status === 403) {
                $this->forbidden((string)($res['error'] ?? 'You are not authorized to resend employee invitations for this business unit.'));
            }
            if ($status === 404) {
                $this->notFound();
            }
            http_response_code($status);
            Session::flash('error', (string)($res['error'] ?? 'Could not resend employee invitation.'));
            $this->renderEmployeesPage($unitId, $unitName, $isSuper);
            return;
        }

        $emailDisplay = (string)($res['invited_email'] ?? '');
        if (!empty($res['email_submitted'])) {
            Session::flash('success', "Replacement invitation created and email submitted for {$emailDisplay}.");
        } else {
            Session::flash('error', "Replacement invitation was created for {$emailDisplay}, but the invitation email could not be submitted right now. You can retry sending it later.");
        }
        $this->redirect('/sysadmin/employees' . $this->suffix($isSuper, $unitId));
    }

    /** Revoke a pending invitation by $invitationId without touching any customer/account record. */
    public function revokeEmployeeInvitation(int $id): void
    {
        [$actorUid, , $unitId, $unitName, $isSuper] = $this->requireSystemAdmin();
        CSRF::check();

        $res = (new EmployeeInvitationService($this->db))->revokeInvitation($actorUid, $id, $unitId, 'admin_revoked');
        if (!$res['ok']) {
            $status = (int)($res['status'] ?? 409);
            if ($status === 403) {
                $this->forbidden((string)($res['error'] ?? 'You are not authorized to revoke employee invitations for this business unit.'));
            }
            if ($status === 404) {
                $this->notFound();
            }
            http_response_code($status);
            Session::flash('error', (string)($res['error'] ?? 'Could not revoke employee invitation.'));
            $this->renderEmployeesPage($unitId, $unitName, $isSuper);
            return;
        }

        $emailDisplay = (string)($res['invited_email'] ?? '');
        Session::flash('success', "Pending invitation #{$id} revoked" . ($emailDisplay !== '' ? " for {$emailDisplay}" : '') . '.');
        $this->redirect('/sysadmin/employees' . $this->suffix($isSuper, $unitId));
    }

    public function positions(?int $routeUnitId = null): void
    {
        [, , $unitId, $unitName, $isSuper] = $this->requireSystemAdmin($routeUnitId);
        if ($this->isPetStore($unitName)) {
            // Pet Store: position management lives in the employee administration area.
            $this->redirect('/sysadmin/employees' . $this->suffix($isSuper, $unitId));
        }
        $this->render('sysadmin/positions', [
            'title' => "Positions · $unitName System Admin",
            'activeTab' => 'positions',
            'unitId' => $unitId,
            'unitName' => $unitName,
            'isSuper' => $isSuper,
            'isPetStore' => false,
            'allUnits' => $isSuper ? Units::all() : [],
            'positions' => AdminAccountService::positionsForUnit($unitId, false),
            'errors' => [],
            'old' => [],
        ]);
    }

    public function storePosition(?int $routeUnitId = null): void
    {
        [$actorUid, , $unitId, $unitName, $isSuper] = $this->requireSystemAdmin($routeUnitId);
        CSRF::check();

        $name = $this->post('position_name');
        $desc = $this->post('description');
        $errors = [];
        $petStore = $this->isPetStore($unitName);

        if ($name === '' || mb_strlen($name) > 100) {
            $errors['position_name'] = 'Enter a position title (1–100 characters).';
        }
        if (mb_strlen($desc) > 255) {
            $errors['description'] = 'Description must be at most 255 characters.';
        }

        if (!$errors) {
            $dup = $this->db->prepare('SELECT position_id FROM business_position WHERE business_unit_id = ? AND position_name = ?');
            $dup->execute([$unitId, $name]);
            if ($dup->fetchColumn()) {
                $errors['position_name'] = "Position '$name' already exists in $unitName.";
            }
        }

        if ($errors) {
            http_response_code(422);
            if ($petStore) {
                Session::flash('error', implode(' ', $errors));
                $this->renderEmployeesPage($unitId, $unitName, $isSuper);
                return;
            }
            $this->render('sysadmin/positions', [
                'title' => "Positions · $unitName System Admin",
                'activeTab' => 'positions',
                'unitId' => $unitId,
                'unitName' => $unitName,
                'isSuper' => $isSuper,
                'isPetStore' => false,
                'allUnits' => $isSuper ? Units::all() : [],
                'positions' => AdminAccountService::positionsForUnit($unitId, false),
                'errors' => $errors,
                'old' => ['position_name' => $name, 'description' => $desc],
            ]);
            return;
        }

        $this->db->beginTransaction();
        try {
            $this->db->prepare(
                'INSERT INTO business_position (business_unit_id, position_name, description, position_status) VALUES (?, ?, ?, "active")'
            )->execute([$unitId, $name, $desc !== '' ? $desc : null]);
            $pid = (int)$this->db->lastInsertId();
            Audit::record($this->db, 'sysadmin.position_created', "Created position '$name' in $unitName.", $unitId, $actorUid, null, null, 'active', 'business_position', $pid);
            $this->db->commit();
        } catch (\Throwable $e) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $e;
        }

        Session::flash('success', "Position '$name' added to $unitName.");
        $this->redirect(($petStore ? '/sysadmin/employees' : '/sysadmin/positions') . $this->suffix($isSuper, $unitId));
    }

    public function togglePosition(int $id): void
    {
        $positionId = $id;
        [$actorUid, , $unitId, $unitName, $isSuper] = $this->requireSystemAdmin();
        CSRF::check();

        $stmt = $this->db->prepare('SELECT * FROM business_position WHERE position_id = ?');
        $stmt->execute([$positionId]);
        $pos = $stmt->fetch() ?: $this->notFound();

        if ((int)$pos['business_unit_id'] !== $unitId) {
            $this->forbidden('Access denied: cannot modify a position belonging to another business unit.');
        }

        $next = $pos['position_status'] === 'active' ? 'inactive' : 'active';

        $this->db->beginTransaction();
        try {
            $this->db->prepare('UPDATE business_position SET position_status = ? WHERE position_id = ? AND business_unit_id = ?')
                ->execute([$next, $positionId, $unitId]);
            Audit::record(
                $this->db,
                'sysadmin.position_toggled',
                "Position '{$pos['position_name']}' in $unitName set to $next.",
                $unitId,
                $actorUid,
                null,
                (string)$pos['position_status'],
                $next,
                'business_position',
                $positionId
            );
            $this->db->commit();
        } catch (\Throwable $e) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $e;
        }

        Session::flash('success', "Position '{$pos['position_name']}' is now $next.");
        $this->redirect(($this->isPetStore($unitName) ? '/sysadmin/employees' : '/sysadmin/positions') . $this->suffix($isSuper, $unitId));
    }

    public function roles(?int $routeUnitId = null): void
    {
        [, , $unitId, $unitName, $isSuper] = $this->requireSystemAdmin($routeUnitId);
        $assignableRoles = AdminAccountService::assignableRolesForUnit($unitName);

        // Attach permission descriptions to each role
        $rolePermsStmt = $this->db->prepare(
            "SELECT p.permission_code, p.description
             FROM role_permission rp
             JOIN permission p ON p.permission_id = rp.permission_id
             WHERE rp.role_id = ?
             ORDER BY p.permission_code"
        );
        foreach ($assignableRoles as &$r) {
            $rolePermsStmt->execute([(int)$r['role_id']]);
            $r['permissions'] = $rolePermsStmt->fetchAll();
        }
        unset($r);

        $this->render('sysadmin/roles', [
            'title' => "Roles & Permissions · $unitName System Admin",
            'activeTab' => 'roles',
            'unitId' => $unitId,
            'unitName' => $unitName,
            'isSuper' => $isSuper,
            'isPetStore' => $this->isPetStore($unitName),
            'allUnits' => $isSuper ? Units::all() : [],
            'assignableRoles' => $assignableRoles,
            'employees' => $this->unitEmployees($unitId),
        ]);
    }

    /** Administrative Activity Log (Pet Store & Veterinary Clinic); always scoped to the authorized business unit. */
    public function activity(?int $routeUnitId = null): void
    {
        [, , $unitId, $unitName, $isSuper] = $this->requireSystemAdmin($routeUnitId);
        if (!$this->isPetStore($unitName)) {
            $this->notFound();
        }

        $filters = [
            'type' => isset($_GET['type']) && is_string($_GET['type']) ? $_GET['type'] : '',
            'employee_id' => isset($_GET['employee_id']) && ctype_digit((string)$_GET['employee_id']) ? (int)$_GET['employee_id'] : 0,
            'date_from' => isset($_GET['date_from']) && is_string($_GET['date_from']) ? $_GET['date_from'] : '',
            'date_to' => isset($_GET['date_to']) && is_string($_GET['date_to']) ? $_GET['date_to'] : '',
        ];
        $page = isset($_GET['page']) && ctype_digit((string)$_GET['page']) ? max(1, (int)$_GET['page']) : 1;
        $result = Audit::activityForUnit($unitId, $filters, $page, 15);

        if (isset($_GET['format']) && $_GET['format'] === 'json') {
            $labels = Audit::ADMIN_ACTIVITY_TYPES;
            $formattedRows = [];
            foreach ($result['rows'] as $row) {
                $actorName = trim((string)($row['actor_name'] ?? ''));
                $actorEmail = trim((string)($row['actor_email'] ?? ''));
                $affectedName = trim((string)($row['affected_name'] ?? ''));
                $actionCode = (string)($row['action_code'] ?? '');
                $formattedRows[] = [
                    'date_time' => date('M j, Y, g:i A', strtotime((string)$row['created_at'])),
                    'actor' => $actorName !== '' ? $actorName : ($actorEmail !== '' ? $actorEmail : 'System'),
                    'activity' => $labels[$actionCode] ?? $actionCode,
                    'affected' => $affectedName !== '' ? $affectedName : '—',
                    'summary' => (string)($row['summary'] ?? ''),
                    'old_value' => $row['old_value'] !== null ? (string)$row['old_value'] : null,
                    'new_value' => $row['new_value'] !== null ? (string)$row['new_value'] : null,
                ];
            }
            header('Content-Type: application/json; charset=utf-8');
            header('Cache-Control: no-store');
            echo json_encode([
                'ok' => true,
                'page' => (int)$result['page'],
                'pages' => (int)$result['pages'],
                'total' => (int)$result['total'],
                'rows' => $formattedRows,
            ], JSON_UNESCAPED_UNICODE);
            return;
        }

        $this->render('sysadmin/activity', [
            'title' => "Activity Log · $unitName System Admin",
            'activeTab' => 'activity',
            'unitId' => $unitId,
            'unitName' => $unitName,
            'isSuper' => $isSuper,
            'isPetStore' => true,
            'allUnits' => $isSuper ? Units::all() : [],
            'filters' => $filters,
            'result' => $result,
            'employeeOptions' => $this->unitEmployees($unitId),
        ]);
    }
}
