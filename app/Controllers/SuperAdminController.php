<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\AsyncContext;
use App\Core\Controller;
use App\Core\CSRF;
use App\Core\Pagination;
use App\Core\Session;
use App\Models\AdminAccountService;
use App\Models\Audit;
use App\Models\Units;

final class SuperAdminController extends Controller
{
    private function unitOverviews(): array
    {
        return $this->db->query(
            "SELECT bu.business_unit_id, bu.business_unit_name, bu.business_unit_status, bu.created_at,
                    (SELECT COUNT(*) FROM branch b WHERE b.business_unit_id = bu.business_unit_id AND b.branch_status = 'active') AS branch_count,
                    (SELECT COUNT(DISTINCT e.employee_id)
                     FROM employee e
                     JOIN user_account ua_emp ON ua_emp.user_account_id = e.user_account_id AND ua_emp.is_super_admin = 0
                     LEFT JOIN account_role ar ON ar.user_account_id = e.user_account_id
                     WHERE (e.business_unit_id = bu.business_unit_id OR ar.business_unit_id = bu.business_unit_id)
                       AND e.employee_status = 'active') AS employee_count,
                    (SELECT GROUP_CONCAT(DISTINCT CONCAT(e.first_name, ' ', e.last_name) ORDER BY e.last_name SEPARATOR ', ')
                     FROM account_role ar
                     JOIN role r ON r.role_id = ar.role_id AND r.role_name = 'BUSINESS_MANAGER'
                     JOIN employee e ON e.user_account_id = ar.user_account_id
                     WHERE ar.business_unit_id = bu.business_unit_id) AS manager_names,
                    (SELECT COUNT(*) FROM business_product bp WHERE bp.business_unit_id = bu.business_unit_id AND bp.product_status = 'active') AS product_count,
                    (SELECT COUNT(*) FROM appointment a WHERE a.business_unit_id = bu.business_unit_id) AS appointment_count,
                    (SELECT COUNT(*) FROM customer_order co WHERE co.business_unit_id = bu.business_unit_id AND co.order_status <> 'void') AS order_count,
                    (SELECT COALESCE(SUM(co.total_amount), 0) FROM customer_order co WHERE co.business_unit_id = bu.business_unit_id AND co.order_status NOT IN ('cancelled', 'void')) AS order_revenue
             FROM business_unit bu
             ORDER BY bu.business_unit_id"
        )->fetchAll();
    }

    private function fetchAssignableEmployeeRoles(): array
    {
        return $this->db->query(
            "SELECT role_id, role_name, description
             FROM role
             WHERE role_name NOT IN ('SUPER_ADMINISTRATOR', 'SYSTEM_ADMINISTRATOR', 'INVENTORY_MANAGER', 'DELIVERY_PERSONNEL', 'VETERINARIAN', 'NURSE', 'TECHNICIAN', 'STYLIST_WORKSPACE', 'BATHER_WORKSPACE')
             ORDER BY FIELD(role_name, 'BUSINESS_MANAGER', 'RECEPTIONIST', 'VETERINARIAN_WORKSPACE', 'VETERINARY_NURSE_WORKSPACE', 'VETERINARY_TECHNICIAN_WORKSPACE', 'SALON_WORKER'), role_id"
        )->fetchAll();
    }

    /**
     * Shared view data for the consolidated New account modal (Dashboard + Accounts).
     *
     * @return array<string, mixed>
     */
    private function newAccountModalData(
        string $returnTo,
        bool $modalOpen = false,
        string $modalAccountType = 'employee',
        array $modalErrors = [],
        array $modalOld = []
    ): array {
        $positions = array_values(array_filter(
            AdminAccountService::allPositionsByUnit(true),
            static fn(array $p): bool => strtolower(trim((string)($p['position_name'] ?? ''))) !== 'delivery personnel'
        ));

        return [
            'modalUnits' => Units::all(),
            'positionsByUnit' => $positions,
            'assignableRoles' => $this->fetchAssignableEmployeeRoles(),
            'modalOpen' => $modalOpen,
            'modalAccountType' => in_array($modalAccountType, ['employee', 'customer', 'delivery'], true) ? $modalAccountType : 'employee',
            'modalErrors' => $modalErrors,
            'modalOld' => $modalOld,
            'modalReturnTo' => $returnTo,
        ];
    }

    private function dashboardViewData(array $modalOverrides = []): array
    {
        $stats = [
            'customers' => (int)$this->db->query("SELECT COUNT(*) FROM customer WHERE customer_status = 'active'")->fetchColumn(),
            'employees' => (int)$this->db->query(
                "SELECT COUNT(*) FROM employee e
                 JOIN user_account ua ON ua.user_account_id = e.user_account_id
                 WHERE e.employee_status = 'active' AND ua.is_super_admin = 0"
            )->fetchColumn(),
            'sysadmins' => (int)$this->db->query(
                "SELECT COUNT(*) FROM user_account WHERE is_super_admin = 1 AND account_status = 'active'"
            )->fetchColumn(),
            'managers' => (int)$this->db->query(
                "SELECT COUNT(DISTINCT ar.user_account_id)
                 FROM account_role ar
                 JOIN role r ON r.role_id = ar.role_id AND r.role_name = 'BUSINESS_MANAGER'
                 JOIN user_account ua ON ua.user_account_id = ar.user_account_id AND ua.account_status = 'active'"
            )->fetchColumn(),
            'appointments' => (int)$this->db->query("SELECT COUNT(*) FROM appointment")->fetchColumn(),
            'orders' => (int)$this->db->query("SELECT COUNT(*) FROM customer_order WHERE order_status <> 'void'")->fetchColumn(),
            'sales' => (int)$this->db->query("SELECT COUNT(*) FROM sale WHERE sale_status = 'completed'")->fetchColumn(),
            'revenue' => (float)$this->db->query(
                "SELECT COALESCE((SELECT SUM(total_amount) FROM customer_order WHERE order_status NOT IN ('cancelled', 'void')), 0)
                      + COALESCE((SELECT SUM(total_amount) FROM sale WHERE sale_status = 'completed'), 0)"
            )->fetchColumn(),
        ];

        return array_merge([
            'title' => 'Dashboard · System Administrator',
            'activeTab' => 'dashboard',
            'stats' => $stats,
            'units' => $this->unitOverviews(),
            'recentActivity' => Audit::recent(10),
            'pendingRiderApplications' => \App\Services\RiderApplicationService::listPending($this->db),
            'activeDeliveryPersonnel' => \App\Services\RiderApplicationService::listActiveDeliveryPersonnel($this->db),
        ], $this->newAccountModalData(
            '/system-admin',
            (bool)($modalOverrides['modalOpen'] ?? false),
            (string)($modalOverrides['modalAccountType'] ?? 'employee'),
            (array)($modalOverrides['modalErrors'] ?? []),
            (array)($modalOverrides['modalOld'] ?? [])
        ));
    }

    public function dashboard(): void
    {
        $this->requireGlobalSystemAdmin();
        $this->render('super_admin/dashboard', $this->dashboardViewData());
    }

    /**
     * Query the unified Accounts directory (Employees, Delivery Personnel, Customers, Global SysAdmin).
     *
     * @param array{type:string,unit:?int,status:string,q:string} $filters
     * @return array{rows:array,pagination:array<string,mixed>}
     */
    private function fetchUnifiedAccounts(array $filters, int $page, int $perPage = 15): array
    {
        $isDeliveryExpr = "EXISTS (
            SELECT 1
            FROM account_role ar_dp
            JOIN role r_dp ON r_dp.role_id = ar_dp.role_id
            WHERE ar_dp.user_account_id = ua.user_account_id
              AND r_dp.role_name = 'DELIVERY_PERSONNEL'
        )";

        $where = [];
        $args = [];

        $type = $filters['type'];
        if ($type === 'employee') {
            $where[] = "e.employee_id IS NOT NULL AND ua.is_super_admin = 0 AND NOT ({$isDeliveryExpr})";
        } elseif ($type === 'delivery') {
            $where[] = "e.employee_id IS NOT NULL AND ({$isDeliveryExpr})";
        } elseif ($type === 'customer') {
            $where[] = "c.customer_id IS NOT NULL AND e.employee_id IS NULL AND ua.is_super_admin = 0";
        }

        $unitId = $filters['unit'];
        if ($unitId !== null && $unitId > 0) {
            $where[] = "(e.business_unit_id = ? OR EXISTS (SELECT 1 FROM account_role ar_u WHERE ar_u.user_account_id = ua.user_account_id AND ar_u.business_unit_id = ?))";
            $args[] = $unitId;
            $args[] = $unitId;
        }

        $status = $filters['status'];
        if ($status === 'active') {
            $where[] = "ua.account_status = 'active'";
        } elseif ($status === 'inactive') {
            $where[] = "ua.account_status IN ('inactive', 'suspended')";
        }

        $q = $filters['q'];
        if ($q !== '') {
            $like = '%' . $q . '%';
            $where[] = "(
                ua.email LIKE ?
                OR COALESCE(ua.username, '') LIKE ?
                OR TRIM(CONCAT(COALESCE(e.first_name, c.first_name, ''), ' ', COALESCE(e.last_name, c.last_name, ''))) LIKE ?
                OR COALESCE(e.position, '') LIKE ?
            )";
            array_push($args, $like, $like, $like, $like);
        }

        $fromJoin = "FROM user_account ua
                     LEFT JOIN employee e ON e.user_account_id = ua.user_account_id
                     LEFT JOIN customer c ON c.user_account_id = ua.user_account_id
                     LEFT JOIN business_unit bu ON bu.business_unit_id = e.business_unit_id";
        $whereSql = $where ? (' WHERE ' . implode(' AND ', $where)) : '';

        $cntStmt = $this->db->prepare("SELECT COUNT(*) {$fromJoin}{$whereSql}");
        $cntStmt->execute($args);
        $total = (int)$cntStmt->fetchColumn();

        $pagination = Pagination::resolve($total, $page, $perPage);

        $sql = "SELECT ua.user_account_id,
                       ua.email,
                       ua.username,
                       ua.account_status,
                       ua.is_super_admin,
                       ua.created_at,
                       e.employee_id,
                       e.position,
                       e.employee_status,
                       c.customer_id,
                       c.customer_status,
                       COALESCE(NULLIF(TRIM(CONCAT(COALESCE(e.first_name, ''), ' ', COALESCE(e.last_name, ''))), ''),
                                NULLIF(TRIM(CONCAT(COALESCE(c.first_name, ''), ' ', COALESCE(c.last_name, ''))), ''),
                                ua.email) AS display_name,
                       COALESCE(e.phone, c.phone) AS phone,
                       COALESCE(bu.business_unit_name,
                                (SELECT GROUP_CONCAT(DISTINCT bu2.business_unit_name ORDER BY bu2.business_unit_id SEPARATOR ', ')
                                 FROM account_role ar2
                                 JOIN business_unit bu2 ON bu2.business_unit_id = ar2.business_unit_id
                                 WHERE ar2.user_account_id = ua.user_account_id)) AS business_unit_name,
                       (SELECT GROUP_CONCAT(DISTINCT r.role_name ORDER BY r.role_name SEPARATOR ', ')
                        FROM account_role ar3
                        JOIN role r ON r.role_id = ar3.role_id
                        WHERE ar3.user_account_id = ua.user_account_id) AS roles,
                       CASE
                         WHEN ua.is_super_admin = 1 THEN 'system_admin'
                         WHEN e.employee_id IS NOT NULL AND ({$isDeliveryExpr}) THEN 'delivery'
                         WHEN e.employee_id IS NOT NULL THEN 'employee'
                         ELSE 'customer'
                       END AS account_type
                {$fromJoin}{$whereSql}
                ORDER BY ua.is_super_admin DESC, ua.user_account_id DESC
                LIMIT " . (int)$pagination['per_page'] . ' OFFSET ' . (int)$pagination['offset'];

        $stmt = $this->db->prepare($sql);
        $stmt->execute($args);

        return [
            'rows' => $stmt->fetchAll(),
            'pagination' => $pagination,
        ];
    }

    private function parseAccountFilters(): array
    {
        $rawType = strtolower(trim((string)($_GET['type'] ?? '')));
        $type = in_array($rawType, ['employee', 'delivery', 'customer'], true) ? $rawType : '';

        $rawUnit = $_GET['unit'] ?? ($_GET['unit_id'] ?? '');
        $unit = (is_scalar($rawUnit) && ctype_digit((string)$rawUnit) && (int)$rawUnit > 0) ? (int)$rawUnit : null;

        $rawStatus = strtolower(trim((string)($_GET['status'] ?? '')));
        $status = in_array($rawStatus, ['active', 'inactive'], true) ? $rawStatus : '';

        $q = trim((string)($_GET['q'] ?? ''));
        $page = Pagination::parsePage($_GET['page'] ?? 1);

        $queryParams = [];
        if ($type !== '') {
            $queryParams['type'] = $type;
        }
        if ($unit !== null) {
            $queryParams['unit'] = (string)$unit;
        }
        if ($status !== '') {
            $queryParams['status'] = $status;
        }
        if ($q !== '') {
            $queryParams['q'] = $q;
        }

        return [
            'filters' => [
                'type' => $type,
                'unit' => $unit,
                'status' => $status,
                'q' => $q,
            ],
            'page' => $page,
            'queryParams' => $queryParams,
        ];
    }

    private function accountsViewData(array $modalOverrides = []): array
    {
        $parsed = $this->parseAccountFilters();
        $result = $this->fetchUnifiedAccounts($parsed['filters'], $parsed['page'], 15);
        $currentReturnUrl = Pagination::buildPageUrl('/system-admin/accounts', $parsed['queryParams'], (int)$result['pagination']['page']);

        return array_merge([
            'title' => 'Accounts · System Administrator',
            'activeTab' => 'accounts',
            'accounts' => $result['rows'],
            'pagination' => $result['pagination'],
            'paginationBasePath' => '/system-admin/accounts',
            'paginationQuery' => $parsed['queryParams'],
            'paginationAriaLabel' => 'Accounts pagination',
            'units' => Units::all(),
            'filterType' => $parsed['filters']['type'],
            'filterUnit' => $parsed['filters']['unit'],
            'filterStatus' => $parsed['filters']['status'],
            'filterQuery' => $parsed['filters']['q'],
            'currentReturnUrl' => $currentReturnUrl,
        ], $this->newAccountModalData(
            $currentReturnUrl,
            (bool)($modalOverrides['modalOpen'] ?? false),
            (string)($modalOverrides['modalAccountType'] ?? 'employee'),
            (array)($modalOverrides['modalErrors'] ?? []),
            (array)($modalOverrides['modalOld'] ?? [])
        ));
    }

    public function accounts(): void
    {
        $this->requireGlobalSystemAdmin();
        $data = $this->accountsViewData();

        $region = AsyncContext::resolveAllowedRegion(['sa-accounts-list']);
        if ($region !== null) {
            $this->renderPartialView($region, 'super_admin/_accounts_table', $data);
        }

        $this->render('super_admin/accounts', $data);
    }

    public function accountSuggestions(): void
    {
        $this->requireGlobalSystemAdmin();
        $parsed = $this->parseAccountFilters();
        $q = $parsed['filters']['q'];
        if ($q === '') {
            AsyncContext::emitJson(['ok' => true, 'suggestions' => []]);
        }

        $result = $this->fetchUnifiedAccounts($parsed['filters'], 1, 8);
        $suggestions = [];
        foreach ($result['rows'] as $row) {
            $accType = (string)($row['account_type'] ?? 'customer');
            $typeLabel = match ($accType) {
                'system_admin' => 'System Admin',
                'delivery' => 'Delivery',
                'employee' => 'Employee',
                default => 'Customer',
            };
            $rawEmail = (string)($row['email'] ?? '');
            $visibleEmail = str_ends_with($rawEmail, '@noemail.pawcarino.local') ? '' : $rawEmail;
            $subParts = array_filter([
                $visibleEmail,
                !empty($row['username']) ? ('@' . (string)$row['username']) : '',
                (string)($row['business_unit_name'] ?? ''),
            ]);
            $suggestions[] = [
                'value' => $visibleEmail !== '' ? $visibleEmail : (string)($row['username'] ?? $row['display_name'] ?? ''),
                'label' => (string)($row['display_name'] ?? $row['username'] ?? $rawEmail),
                'code' => $typeLabel,
                'sub' => implode(' · ', $subParts),
            ];
        }

        AsyncContext::emitJson(['ok' => true, 'suggestions' => $suggestions]);
    }

    /**
     * Server-side guard: return true if a POST payload attempts to create or assign
     * a System Administrator / Super Administrator account or role.
     */
    private function isSystemAdminCreationAttempt(array $post): bool
    {
        $accountType = strtolower(trim((string)($post['account_type'] ?? '')));
        if (in_array($accountType, ['system_admin', 'system_administrator', 'super_admin', 'super_administrator', 'sysadmin', 'admin'], true)) {
            return true;
        }
        if (!empty($post['is_super_admin']) || !empty($post['is_system_admin']) || !empty($post['is_system_admin_provisioning'])) {
            return true;
        }

        $rawRoles = $post['roles'] ?? ($post['role_ids'] ?? ($post['role'] ?? []));
        if (!is_array($rawRoles)) {
            $rawRoles = $rawRoles !== '' && $rawRoles !== null ? [$rawRoles] : [];
        }

        if ($rawRoles) {
            $blockedIds = [];
            try {
                $stmt = $this->db->query("SELECT role_id FROM role WHERE role_name IN ('SYSTEM_ADMINISTRATOR', 'SUPER_ADMINISTRATOR')");
                foreach ($stmt->fetchAll(\PDO::FETCH_COLUMN) as $rid) {
                    $blockedIds[(string)$rid] = true;
                }
            } catch (\Throwable) {
                // Fallback to name-only checks below
            }

            foreach ($rawRoles as $rv) {
                $str = trim((string)$rv);
                if ($str === '') {
                    continue;
                }
                if (ctype_digit($str) && isset($blockedIds[$str])) {
                    return true;
                }
                $norm = AdminAccountService::normalizeRoleName($str);
                if (in_array($norm, AdminAccountService::NON_ASSIGNABLE_ADMIN_ROLES, true)) {
                    return true;
                }
            }
        }

        return false;
    }

    public function storeAccount(): void
    {
        $actorId = $this->requireGlobalSystemAdmin();
        CSRF::check();

        if ($this->isSystemAdminCreationAttempt($_POST)) {
            $this->forbidden('Creating or assigning System Administrator accounts is strictly prohibited.');
        }

        $accountType = strtolower(trim($this->post('account_type', 'employee')));
        if (!in_array($accountType, ['employee', 'customer', 'delivery'], true)) {
            $this->forbidden('Invalid account type.');
        }

        $returnTo = trim($this->post('return_to', '/system-admin/accounts'));
        $isDashboardOrigin = $returnTo === '/system-admin' || $returnTo === '/super-admin';
        $validReturn = str_starts_with($returnTo, '/system-admin') || str_starts_with($returnTo, '/super-admin');
        $redirectTarget = $validReturn ? $returnTo : '/system-admin/accounts';

        $rawRoles = $_POST['roles'] ?? ($_POST['role_ids'] ?? []);
        if (!is_array($rawRoles)) {
            $rawRoles = $rawRoles !== '' ? [$rawRoles] : [];
        }

        $input = [
            'account_type' => $accountType,
            'full_name' => $this->post('full_name'),
            'first_name' => $this->post('first_name'),
            'last_name' => $this->post('last_name'),
            'email' => $this->post('email'),
            'username' => $this->post('username'),
            'phone' => $this->post('phone'),
            'password' => $_POST['password'] ?? '',
            'business_unit_id' => (int)$this->post('business_unit_id'),
            'position' => $this->post('position'),
            'roles' => $rawRoles,
            'allow_optional_email' => true,
            'require_username' => true,
        ];

        if ($accountType === 'customer') {
            $res = AdminAccountService::createCustomerAccount($input, $actorId, $this->db);
            $successMsg = 'Customer account created.';
        } elseif ($accountType === 'delivery') {
            $res = AdminAccountService::createDeliveryPersonnelAccount($input, $actorId, $this->db);
            $successMsg = 'Delivery Personnel account created.';
        } else {
            $empErrors = [];
            if (strtolower(trim((string)$input['position'])) === 'delivery personnel') {
                $empErrors['position'] = 'Use the Delivery Personnel tab to create Delivery Personnel accounts.';
            }
            foreach ($rawRoles as $rv) {
                if (AdminAccountService::normalizeRoleName((string)$rv) === 'DELIVERY_PERSONNEL') {
                    $empErrors['roles'] = 'Use the Delivery Personnel tab to assign the Delivery Personnel role.';
                    break;
                }
            }
            if ($empErrors) {
                $res = ['ok' => false, 'status' => 422, 'errors' => $empErrors];
            } else {
                $res = AdminAccountService::createEmployeeAccount($input, null, $actorId, $this->db);
            }
            $successMsg = 'Employee account created and assigned.';
        }

        if (empty($res['ok'])) {
            http_response_code(422);
            $safeOld = $input;
            unset($safeOld['password']);
            $modalOverrides = [
                'modalOpen' => true,
                'modalAccountType' => $accountType,
                'modalErrors' => (array)($res['errors'] ?? []),
                'modalOld' => $safeOld,
            ];
            if ($isDashboardOrigin) {
                $this->render('super_admin/dashboard', $this->dashboardViewData($modalOverrides));
            } else {
                $this->render('super_admin/accounts', $this->accountsViewData($modalOverrides));
            }
            return;
        }

        Session::flash('success', $successMsg);
        $this->redirect($redirectTarget);
    }

    public function updateAccountStatus(int $userId): void
    {
        $actorId = $this->requireGlobalSystemAdmin();
        CSRF::check();

        $acctStmt = $this->db->prepare(
            "SELECT ua.user_account_id, ua.email, ua.account_status, ua.is_super_admin,
                    e.employee_id, e.business_unit_id,
                    c.customer_id
             FROM user_account ua
             LEFT JOIN employee e ON e.user_account_id = ua.user_account_id
             LEFT JOIN customer c ON c.user_account_id = ua.user_account_id
             WHERE ua.user_account_id = ?
             LIMIT 1"
        );
        $acctStmt->execute([$userId]);
        $acct = $acctStmt->fetch() ?: $this->notFound();

        if ((bool)$acct['is_super_admin']) {
            $this->forbidden('The global System Administrator account cannot be deactivated.');
        }

        $rawTarget = strtolower(trim($this->post('account_status')));
        if ($rawTarget === 'suspended') {
            $rawTarget = 'inactive';
        }
        if (!in_array($rawTarget, ['active', 'inactive'], true)) {
            http_response_code(422);
            Session::flash('error', 'Invalid account status.');
            $this->redirect('/system-admin/accounts');
        }

        $prevStatus = (string)$acct['account_status'];
        $empId = !empty($acct['employee_id']) ? (int)$acct['employee_id'] : null;
        $custId = !empty($acct['customer_id']) ? (int)$acct['customer_id'] : null;
        $unitId = !empty($acct['business_unit_id']) ? (int)$acct['business_unit_id'] : null;

        $actionCode = $rawTarget === 'active' ? 'account.reactivated' : 'account.deactivated';
        $verb = $rawTarget === 'active' ? 'Reactivated' : 'Deactivated';

        $this->db->beginTransaction();
        try {
            $this->db->prepare('UPDATE user_account SET account_status = ? WHERE user_account_id = ?')
                ->execute([$rawTarget, $userId]);
            if ($empId !== null) {
                $this->db->prepare('UPDATE employee SET employee_status = ? WHERE employee_id = ?')
                    ->execute([$rawTarget, $empId]);
            }
            if ($custId !== null) {
                $this->db->prepare('UPDATE customer SET customer_status = ? WHERE customer_id = ?')
                    ->execute([$rawTarget, $custId]);
            }

            Audit::record(
                $this->db,
                $actionCode,
                "{$verb} account {$acct['email']} ({$prevStatus} -> {$rawTarget}).",
                $unitId,
                $actorId,
                $empId,
                $prevStatus,
                $rawTarget,
                'user_account',
                $userId
            );
            $this->db->commit();
        } catch (\Throwable $e) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $e;
        }

        Session::flash('success', "{$verb} account {$acct['email']}.");
        $returnTo = $this->post('return_to', '/system-admin/accounts');
        $validReturn = str_starts_with($returnTo, '/system-admin') || str_starts_with($returnTo, '/super-admin');
        $this->redirect($validReturn ? $returnTo : '/system-admin/accounts');
    }

    public function businessUnits(): void
    {
        $this->requireGlobalSystemAdmin();
        $branches = $this->db->query(
            "SELECT b.*, bu.business_unit_name
             FROM branch b
             JOIN business_unit bu ON bu.business_unit_id = b.business_unit_id
             ORDER BY b.business_unit_id, b.branch_id"
        )->fetchAll();

        $this->render('super_admin/business_units', [
            'title' => 'Business Units · System Administrator',
            'activeTab' => 'business-units',
            'units' => $this->unitOverviews(),
            'branches' => $branches,
        ]);
    }

    public function updateBusinessUnitStatus(int $unitId): void
    {
        $actorId = $this->requireGlobalSystemAdmin();
        CSRF::check();

        $stmt = $this->db->prepare(
            'SELECT business_unit_id, business_unit_name, business_unit_status FROM business_unit WHERE business_unit_id = ? LIMIT 1'
        );
        $stmt->execute([$unitId]);
        $unit = $stmt->fetch() ?: $this->notFound();

        $targetStatus = strtolower(trim($this->post('business_unit_status')));
        if (!in_array($targetStatus, ['active', 'inactive'], true)) {
            http_response_code(422);
            Session::flash('error', 'Invalid business unit status.');
            $this->redirect('/system-admin/business-units');
        }

        $prevStatus = (string)$unit['business_unit_status'];
        $actionCode = $targetStatus === 'active' ? 'business_unit.reactivated' : 'business_unit.deactivated';
        $verb = $targetStatus === 'active' ? 'Reactivated' : 'Deactivated';

        $this->db->beginTransaction();
        try {
            $this->db->prepare('UPDATE business_unit SET business_unit_status = ? WHERE business_unit_id = ?')
                ->execute([$targetStatus, $unitId]);

            Audit::record(
                $this->db,
                $actionCode,
                "{$verb} business unit {$unit['business_unit_name']} ({$prevStatus} -> {$targetStatus}).",
                $unitId,
                $actorId,
                null,
                $prevStatus,
                $targetStatus,
                'business_unit',
                $unitId
            );
            $this->db->commit();
        } catch (\Throwable $e) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $e;
        }

        Session::flash('success', "{$verb} {$unit['business_unit_name']}.");
        $this->redirect('/system-admin/business-units');
    }

    public function activity(): void
    {
        $this->requireGlobalSystemAdmin();

        $rawUnit = $_GET['unit'] ?? ($_GET['unit_id'] ?? '');
        $filterUnit = null;
        if ($rawUnit === 'system') {
            $filterUnit = 'system';
        } elseif (is_scalar($rawUnit) && ctype_digit((string)$rawUnit) && (int)$rawUnit > 0) {
            $filterUnit = (int)$rawUnit;
        }

        $filterAction = trim((string)($_GET['action'] ?? ''));
        $allowedActions = [
            'account.',
            'employee.',
            'customer.',
            'delivery_personnel.',
            'business_unit.',
            'auth.',
            'role.',
            'order.',
            'appointment.',
        ];
        if (!in_array($filterAction, $allowedActions, true)) {
            $filterAction = '';
        }

        $filterQuery = trim((string)($_GET['q'] ?? ''));
        $page = Pagination::parsePage($_GET['page'] ?? 1);

        $result = Audit::paginated([
            'unit' => $filterUnit,
            'action' => $filterAction,
            'q' => $filterQuery,
        ], $page, 15);

        $queryParams = [];
        if ($filterUnit !== null) {
            $queryParams['unit'] = (string)$filterUnit;
        }
        if ($filterAction !== '') {
            $queryParams['action'] = $filterAction;
        }
        if ($filterQuery !== '') {
            $queryParams['q'] = $filterQuery;
        }

        $viewData = [
            'title' => 'System Activity · System Administrator',
            'activeTab' => 'activity',
            'logs' => $result['rows'],
            'pagination' => $result['pagination'],
            'paginationBasePath' => '/system-admin/activity',
            'paginationQuery' => $queryParams,
            'paginationAriaLabel' => 'System activity pagination',
            'units' => Units::all(),
            'filterUnit' => $filterUnit,
            'filterAction' => $filterAction,
            'filterQuery' => $filterQuery,
        ];

        $region = AsyncContext::resolveAllowedRegion(['sa-activity-list']);
        if ($region !== null) {
            $this->renderPartialView($region, 'super_admin/_activity_table', $viewData);
        }

        $this->render('super_admin/activity', $viewData);
    }

    public function activitySuggestions(): void
    {
        $this->requireGlobalSystemAdmin();
        $q = trim((string)($_GET['q'] ?? ''));
        if ($q === '') {
            AsyncContext::emitJson(['ok' => true, 'suggestions' => []]);
        }

        $rawUnit = $_GET['unit'] ?? ($_GET['unit_id'] ?? '');
        $filterUnit = null;
        if ($rawUnit === 'system') {
            $filterUnit = 'system';
        } elseif (is_scalar($rawUnit) && ctype_digit((string)$rawUnit) && (int)$rawUnit > 0) {
            $filterUnit = (int)$rawUnit;
        }

        $filterAction = trim((string)($_GET['action'] ?? ''));
        $result = Audit::paginated([
            'unit' => $filterUnit,
            'action' => $filterAction,
            'q' => $q,
        ], 1, 8);

        $suggestions = [];
        $seen = [];
        foreach ($result['rows'] as $row) {
            $actionCode = (string)($row['action_code'] ?? '');
            $actor = trim((string)($row['actor_name'] ?? '')) !== ''
                ? (string)$row['actor_name']
                : (string)($row['actor_email'] ?: 'System');
            $summary = (string)($row['summary'] ?? '');
            $key = $actionCode . '|' . $summary;
            if (isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;
            $suggestions[] = [
                'value' => $summary !== '' ? mb_substr($summary, 0, 80) : $actionCode,
                'label' => $summary !== '' ? $summary : $actionCode,
                'code' => $actionCode,
                'sub' => $actor . ' · ' . (string)($row['business_unit_name'] ?: 'System-Wide'),
            ];
        }

        AsyncContext::emitJson(['ok' => true, 'suggestions' => $suggestions]);
    }

    public function redirectLegacyEmployees(): void
    {
        $this->requireGlobalSystemAdmin();
        $params = [];
        $rawUnit = $_GET['unit'] ?? ($_GET['unit_id'] ?? '');
        if (is_scalar($rawUnit) && ctype_digit((string)$rawUnit) && (int)$rawUnit > 0) {
            $params['type'] = 'employee';
            $params['unit'] = (string)(int)$rawUnit;
        }
        $qs = $params ? ('?' . http_build_query($params)) : '';
        $this->redirect('/system-admin/accounts' . $qs);
    }

    public function redirectLegacyDashboard(): void
    {
        $this->requireGlobalSystemAdmin();
        $this->redirect('/system-admin');
    }

    public function blockSystemAdminCreation(): void
    {
        $this->requireGlobalSystemAdmin();
        $this->forbidden('Creating additional System Administrator accounts is strictly prohibited.');
    }

    public function blockRetiredUnitAdmin(): void
    {
        $this->forbidden('Per-unit System Administrator workspaces have been retired. Use the global System Administrator workspace instead.');
    }

    public function viewRiderLicense(string $id): void
    {
        $this->requireGlobalSystemAdmin();
        if (!ctype_digit($id) || (int)$id <= 0) {
            $this->notFound();
        }
        $app = \App\Services\RiderApplicationService::getById($this->db, (int)$id);
        if (!$app) {
            $this->notFound();
        }
        $path = \App\Services\RiderApplicationService::resolveSafeLicensePath($app['license_image_path'] ?? null);
        if ($path === null) {
            $this->notFound();
        }

        $mime = 'image/jpeg';
        if (class_exists(\finfo::class)) {
            $fi = new \finfo(FILEINFO_MIME_TYPE);
            $detected = $fi->file($path);
            if (is_string($detected) && in_array(strtolower($detected), ['image/jpeg', 'image/png'], true)) {
                $mime = strtolower($detected);
            }
        }

        header('Content-Type: ' . $mime);
        header('X-Content-Type-Options: nosniff');
        header('Cache-Control: private, no-store, max-age=0');
        header('Content-Length: ' . (string)filesize($path));
        readfile($path);
        exit;
    }

    public function approveRiderApplication(string $id): void
    {
        $adminUid = $this->requireGlobalSystemAdmin();
        CSRF::check();
        if (!ctype_digit($id) || (int)$id <= 0) {
            Session::flash('error', 'Invalid rider application ID.');
            $this->redirect('/system-admin#pending-rider-applications');
        }
        try {
            \App\Services\RiderApplicationService::approve(
                $this->db,
                (int)$id,
                $adminUid,
                (string)($_POST['review_notes'] ?? '')
            );
            Session::flash('success', "Approved Delivery Personnel application #{$id}.");
        } catch (\RuntimeException $e) {
            Session::flash('error', $e->getMessage());
        }
        $this->redirect('/system-admin#pending-rider-applications');
    }

    public function rejectRiderApplication(string $id): void
    {
        $adminUid = $this->requireGlobalSystemAdmin();
        CSRF::check();
        if (!ctype_digit($id) || (int)$id <= 0) {
            Session::flash('error', 'Invalid rider application ID.');
            $this->redirect('/system-admin#pending-rider-applications');
        }
        try {
            \App\Services\RiderApplicationService::reject(
                $this->db,
                (int)$id,
                $adminUid,
                (string)($_POST['review_notes'] ?? '')
            );
            Session::flash('success', "Rejected Delivery Personnel application #{$id}.");
        } catch (\RuntimeException $e) {
            Session::flash('error', $e->getMessage());
        }
        $this->redirect('/system-admin#pending-rider-applications');
    }
}
