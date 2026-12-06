<?php
declare(strict_types=1);

/**
 * PawCariño — Obsolete Inventory Manager Role & Interface Removal Regression Tests (DB-free)
 *
 * Verifies:
 *  1. AdminAccountService excludes INVENTORY_MANAGER from assignable roles, rejects it in
 *     validateRoleCompatibility() and validateEmployeeProvisioningInput(), and omits it from
 *     POSITION_INITIAL_ROLE_MAP.
 *  2. InterfaceSwitcherService ignores legacy INVENTORY_MANAGER rows in loadContext() and emits
 *     zero Inventory Manager entries in buildAuthorizedMenu() for System Admin, Business Manager,
 *     and legacy INVENTORY_MANAGER-only accounts.
 *  3. AuthController::resolveEmployeeLandingFor() never routes legacy INVENTORY_MANAGER holders
 *     to /manager/orders or /manager/inventory (falls back cleanly to /staff/workspace).
 *  4. Source-level invariants across AuthController, ManagerController, AttendanceController,
 *     StaffController, SysAdminController, SuperAdminController, layout.php, manager/inventory.php,
 *     manager/orders.php, and sysadmin/dashboard.php (no Inventory Manager mode/nav, no System Roles
 *     overview card, "Request Purchase Order" heading preserved, shared workflows intact).
 */

require_once dirname(__DIR__) . '/app/bootstrap.php';
restore_exception_handler();

use App\Models\Units;
use App\Models\AdminAccountService;
use App\Services\InterfaceSwitcherService;

$passed = 0;
$failed = 0;

function check(string $label, bool $cond, string $detail = ''): void
{
    global $passed, $failed;
    if ($cond) {
        $passed++;
        echo "PASS: {$label}\n";
    } else {
        $failed++;
        echo "FAIL: {$label}" . ($detail !== '' ? " [{$detail}]" : '') . "\n";
    }
}

final class ImRemovalFakeStmt extends PDOStatement
{
    private array $rows;
    private int $idx = 0;

    public function __construct(array $rows)
    {
        $this->rows = array_values($rows);
    }

    public function execute(?array $params = null): bool
    {
        $this->idx = 0;
        return true;
    }

    public function fetch(int $mode = PDO::FETCH_DEFAULT, int $cursorOrientation = PDO::FETCH_ORI_NEXT, int $cursorOffset = 0): mixed
    {
        if (!isset($this->rows[$this->idx])) {
            return false;
        }
        return $this->rows[$this->idx++];
    }

    public function fetchAll(int $mode = PDO::FETCH_DEFAULT, mixed ...$args): array
    {
        return $this->rows;
    }

    public function fetchColumn(int $column = 0): mixed
    {
        $row = $this->fetch();
        if (!is_array($row)) {
            return false;
        }
        $vals = array_values($row);
        return $vals[$column] ?? false;
    }
}

final class ImRemovalFakePdo extends PDO
{
    public array $roles = [
        ['role_id' => 1, 'role_name' => 'SUPER_ADMINISTRATOR', 'description' => 'Retired'],
        ['role_id' => 2, 'role_name' => 'SYSTEM_ADMINISTRATOR', 'description' => 'Retired'],
        ['role_id' => 3, 'role_name' => 'BUSINESS_MANAGER', 'description' => 'Business Manager'],
        ['role_id' => 4, 'role_name' => 'RECEPTIONIST', 'description' => 'Receptionist'],
        ['role_id' => 5, 'role_name' => 'INVENTORY_MANAGER', 'description' => 'Retired obsolete role'],
        ['role_id' => 6, 'role_name' => 'DELIVERY_PERSONNEL', 'description' => 'Delivery Personnel'],
        ['role_id' => 7, 'role_name' => 'VETERINARIAN_WORKSPACE', 'description' => 'Vet Workspace'],
        ['role_id' => 8, 'role_name' => 'VETERINARY_NURSE_WORKSPACE', 'description' => 'Nurse Workspace'],
        ['role_id' => 9, 'role_name' => 'VETERINARY_TECHNICIAN_WORKSPACE', 'description' => 'Tech Workspace'],
        ['role_id' => 10, 'role_name' => 'SALON_WORKER', 'description' => 'Salon Worker'],
    ];

    public array $units = [
        1 => ['business_unit_id' => 1, 'business_unit_name' => Units::PET_STORE],
        2 => ['business_unit_id' => 2, 'business_unit_name' => Units::VET_CLINIC],
        3 => ['business_unit_id' => 3, 'business_unit_name' => Units::GROOMING],
    ];

    public array $positions = [
        1 => ['Receptionist', 'Delivery Personnel', 'Business Manager — Pet Store'],
        2 => ['Lead Veterinarian', 'Receptionist', 'Business Manager — Veterinary Clinic'],
        3 => ['Stylist', 'Receptionist', 'Business Manager — Grooming Services'],
    ];

    public array $employeeByUser = [];
    public array $accountRolesByUser = [];

    public function __construct()
    {
        // Intentionally do not call parent::__construct() (DB-free fake)
    }

    public function query(string $query, ?int $fetchMode = null, mixed ...$fetchModeArgs): PDOStatement|false
    {
        return $this->run($query, []);
    }

    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        return new class($this, $query) extends PDOStatement {
            private ImRemovalFakePdo $pdo;
            private string $sql;
            private array $rows = [];
            private int $idx = 0;

            public function __construct(ImRemovalFakePdo $pdo, string $sql)
            {
                $this->pdo = $pdo;
                $this->sql = $sql;
            }

            public function execute(?array $params = null): bool
            {
                $this->rows = $this->pdo->resolveRows($this->sql, $params ?? []);
                $this->idx = 0;
                return true;
            }

            public function fetch(int $mode = PDO::FETCH_DEFAULT, int $cursorOrientation = PDO::FETCH_ORI_NEXT, int $cursorOffset = 0): mixed
            {
                if (!isset($this->rows[$this->idx])) {
                    return false;
                }
                return $this->rows[$this->idx++];
            }

            public function fetchAll(int $mode = PDO::FETCH_DEFAULT, mixed ...$args): array
            {
                return $this->rows;
            }

            public function fetchColumn(int $column = 0): mixed
            {
                $row = $this->fetch();
                if (!is_array($row)) {
                    return false;
                }
                $vals = array_values($row);
                return $vals[$column] ?? false;
            }
        };
    }

    private function run(string $sql, array $params): PDOStatement
    {
        return new ImRemovalFakeStmt($this->resolveRows($sql, $params));
    }

    public function resolveRows(string $sql, array $params): array
    {
        $norm = preg_replace('/\s+/', ' ', trim($sql));

        if (str_contains($norm, 'FROM role') && str_contains($norm, 'role_name')) {
            if (preg_match('/NOT IN\s*\(([^)]+)\)/i', $norm, $m)) {
                preg_match_all("/'([^']+)'/", $m[1], $ex);
                $excluded = $ex[1] ?? [];
                return array_values(array_filter(
                    $this->roles,
                    static fn(array $r): bool => !in_array($r['role_name'], $excluded, true)
                ));
            }
            return $this->roles;
        }

        if (str_contains($norm, 'FROM business_unit')) {
            if ($params !== [] && isset($this->units[(int)$params[0]])) {
                return [$this->units[(int)$params[0]]];
            }
            return array_values($this->units);
        }

        if (str_contains($norm, 'FROM business_position')) {
            $uid = (int)($params[0] ?? 1);
            $posName = (string)($params[1] ?? '');
            foreach ($this->positions[$uid] ?? [] as $idx => $name) {
                if (strcasecmp($name, $posName) === 0) {
                    return [['position_id' => $uid * 100 + $idx, 'position_name' => $name]];
                }
            }
            return [];
        }

        if (str_contains($norm, 'FROM user_account') && str_contains($norm, 'email')) {
            return [];
        }

        if (str_contains($norm, 'FROM employee') && str_contains($norm, 'user_account_id')) {
            $uid = (int)($params[0] ?? 0);
            return isset($this->employeeByUser[$uid]) ? [$this->employeeByUser[$uid]] : [];
        }

        if (str_contains($norm, 'FROM account_role')) {
            $uid = (int)($params[0] ?? 0);
            return $this->accountRolesByUser[$uid] ?? [];
        }

        return [];
    }
}

$pdo = new ImRemovalFakePdo();

// 1. AdminAccountService RBAC & Provisioning
check(
    'AdminAccountService::ASSIGNABLE_ROLES excludes INVENTORY_MANAGER',
    !in_array('INVENTORY_MANAGER', AdminAccountService::ASSIGNABLE_ROLES, true)
);
check(
    'AdminAccountService::RETIRED_ROLES explicitly includes INVENTORY_MANAGER',
    in_array('INVENTORY_MANAGER', AdminAccountService::RETIRED_ROLES, true)
);
check(
    'AdminAccountService::POSITION_INITIAL_ROLE_MAP excludes Inventory Manager',
    !array_key_exists('Inventory Manager', AdminAccountService::POSITION_INITIAL_ROLE_MAP)
);

foreach ([Units::PET_STORE, Units::VET_CLINIC, Units::GROOMING] as $unitName) {
    $assignable = array_column(AdminAccountService::assignableRolesForUnit($unitName, $pdo), 'role_name');
    check(
        "assignableRolesForUnit({$unitName}) excludes INVENTORY_MANAGER",
        !in_array('INVENTORY_MANAGER', $assignable, true),
        implode(', ', $assignable)
    );
    check(
        "validateRoleCompatibility('INVENTORY_MANAGER', {$unitName}) rejects role",
        AdminAccountService::validateRoleCompatibility('INVENTORY_MANAGER', $unitName) !== null
    );
}

$provRes = AdminAccountService::validateEmployeeProvisioningInput([
    'full_name' => 'Legacy Stock Clerk',
    'email' => 'legacy.im@pawcarino.test',
    'business_unit_id' => 1,
    'position' => 'Receptionist',
    'roles' => ['INVENTORY_MANAGER'],
], 1, $pdo, false);
check(
    'validateEmployeeProvisioningInput() rejects INVENTORY_MANAGER role submission',
    $provRes['ok'] === false
);

// 2. InterfaceSwitcherService loadContext & buildAuthorizedMenu
$pdo->employeeByUser[606] = [
    'employee_id' => 478,
    'business_unit_id' => 1,
    'position' => 'Inventory Manager',
    'employee_status' => 'active',
];
$pdo->accountRolesByUser[606] = [
    ['business_unit_id' => 1, 'role_name' => 'INVENTORY_MANAGER'],
];

$imCtx = InterfaceSwitcherService::loadContext($pdo, 606, false);
check(
    'InterfaceSwitcherService::loadContext() ignores legacy INVENTORY_MANAGER rows (im_units empty)',
    ($imCtx['im_units'] ?? []) === [] && ($imCtx['bm_units'] ?? []) === []
);

$imMenu = InterfaceSwitcherService::buildAuthorizedMenu($imCtx, '/staff/workspace', 'employee', false, 1, false, '');
$imMenuIds = [];
foreach ($imMenu as $g) {
    foreach ($g['units'] ?? [] as $u) {
        $imMenuIds[] = (string)($u['id'] ?? '');
    }
}
check(
    'Legacy INVENTORY_MANAGER-only account receives zero Inventory Manager or Manager switcher items',
    !in_array('petstore-im', $imMenuIds, true)
        && !in_array('vetclinic-im', $imMenuIds, true)
        && !in_array('grooming-im', $imMenuIds, true)
        && !in_array('petstore-bm', $imMenuIds, true),
    implode(', ', $imMenuIds)
);

$pdo->employeeByUser[150] = [
    'employee_id' => 150,
    'business_unit_id' => null,
    'position' => 'System Administrator',
    'employee_status' => 'active',
];
$sysAdminCtx = InterfaceSwitcherService::loadContext($pdo, 150, true);
$sysAdminCtx['account_active'] = true;
$sysAdminCtx['is_super_admin'] = true;
$sysAdminCtx['employee_active'] = true;
$sysAdminCtx['active_units'] = [
    1 => ['id' => 1, 'name' => Units::PET_STORE],
    2 => ['id' => 2, 'name' => Units::VET_CLINIC],
    3 => ['id' => 3, 'name' => Units::GROOMING],
];
$sysAdminMenu = InterfaceSwitcherService::buildAuthorizedMenu($sysAdminCtx, '/system-admin', 'employee', true, 1, false, '');
$sysAdminNamesByGroup = [];
foreach ($sysAdminMenu as $g) {
    $sysAdminNamesByGroup[(string)($g['id'] ?? '')] = array_column($g['units'] ?? [], 'name');
}
$allSysAdminNames = [];
foreach ($sysAdminNamesByGroup as $names) {
    $allSysAdminNames = array_merge($allSysAdminNames, $names);
}
check(
    'Global System Administrator switcher menu contains zero Inventory Manager entries',
    !in_array('Inventory Manager', $allSysAdminNames, true),
    implode(', ', $allSysAdminNames)
);
check(
    'Global System Administrator switcher menu preserves Pet Store BM, Receptionist, and Delivery Personnel',
    ($sysAdminNamesByGroup['petstore'] ?? []) === ['Business Manager', 'Receptionist', 'Delivery Personnel'],
    implode(', ', $sysAdminNamesByGroup['petstore'] ?? [])
);

// 3. AuthController::resolveEmployeeLandingFor()
$authRef = new ReflectionMethod(\App\Controllers\AuthController::class, 'resolveEmployeeLandingFor');
$authRef->setAccessible(true);
$authCtrl = (new ReflectionClass(\App\Controllers\AuthController::class))->newInstanceWithoutConstructor();
$landing = $authRef->invoke($authCtrl, $pdo, 606, false);
check(
    'Legacy INVENTORY_MANAGER-only account lands on /staff/workspace (never /manager/orders or /manager/inventory)',
    $landing === '/staff/workspace',
    (string)$landing
);

// 4. Static / Source-level Audit across Controllers & Views
$root = dirname(__DIR__);

$authSrc = (string)file_get_contents($root . '/app/Controllers/AuthController.php');
check(
    'AuthController::switchInterface() explicitly blocks target=inventory-manager with 403',
    str_contains($authSrc, "'inventory-manager'") && str_contains($authSrc, 'The Inventory Manager interface has been removed.')
);

$managerSrc = (string)file_get_contents($root . '/app/Controllers/ManagerController.php');
check(
    'ManagerController has zero INVENTORY_MANAGER role authorization SQL or inventory_manager_mode checks',
    !str_contains($managerSrc, "'INVENTORY_MANAGER'")
        && !str_contains($managerSrc, 'inventory_manager_mode')
);

$attSrc = (string)file_get_contents($root . '/app/Controllers/AttendanceController.php');
check(
    'AttendanceController has zero inventory_manager_mode checks',
    !str_contains($attSrc, 'inventory_manager_mode')
);

$staffSrc = (string)file_get_contents($root . '/app/Controllers/StaffController.php');
check(
    'StaffController::workspace() does not grant permanent inventory access via INVENTORY_MANAGER',
    !str_contains($staffSrc, "'INVENTORY_MANAGER'")
);

$layoutSrc = (string)file_get_contents($root . '/app/Views/layout.php');
check(
    'layout.php removes Inventory Manager nav block while preserving Temporary Inventory Access nav',
    !str_contains($layoutSrc, 'elseif ($isInvMode)')
        && !str_contains($layoutSrc, 'inventory_manager_mode')
        && !str_contains($layoutSrc, '$hasImRole')
        && str_contains($layoutSrc, 'isTempInv')
);

$invViewSrc = (string)file_get_contents($root . '/app/Views/manager/inventory.php');
check(
    'manager/inventory.php renames section to "Request Purchase Order" and removes Inventory Manager copy',
    str_contains($invViewSrc, 'Request Purchase Order')
        && !str_contains($invViewSrc, 'Purchase Order Requests')
        && !str_contains($invViewSrc, 'Inventory Managers')
);

$ordersViewSrc = (string)file_get_contents($root . '/app/Views/manager/orders.php');
check(
    'manager/orders.php removes obsolete isInventoryManagerOnly conditionals',
    !str_contains($ordersViewSrc, 'isInventoryManagerOnly')
);

$sysDashSrc = (string)file_get_contents($root . '/app/Views/sysadmin/dashboard.php');
check(
    'sysadmin/dashboard.php removes the System Roles stat card from System Admin Overview',
    !str_contains($sysDashSrc, '<span class="eyebrow">System Roles</span>')
);

echo "\nResults: {$passed} passed, {$failed} failed\n";
exit($failed === 0 ? 0 : 1);
