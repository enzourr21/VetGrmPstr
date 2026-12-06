<?php
declare(strict_types=1);

/**
 * Focused In-Process Regression Tests for Grooming SALON_WORKER RBAC & Workspace Wiring
 * (Stage 2, Checkpoint 1 Corrective Pass).
 *
 * Strictly database-free and server-free: uses direct class calls and a minimal in-memory
 * PDO test double (no MySQL connection, no .env dependency, no HTTP server).
 */

if (!defined('APP_ROOT')) {
    define('APP_ROOT', dirname(__DIR__));
}

require_once APP_ROOT . '/app/Core/Core.php';
require_once APP_ROOT . '/app/Models/Units.php';
require_once APP_ROOT . '/app/Models/AdminAccountService.php';
require_once APP_ROOT . '/app/Services/InterfaceSwitcherService.php';
require_once APP_ROOT . '/app/Services/GroomingWorkflowService.php';
require_once APP_ROOT . '/app/Controllers/StaffController.php';

use App\Controllers\StaffController;
use App\Models\AdminAccountService;
use App\Models\Units;
use App\Services\InterfaceSwitcherService;

$passed = 0;
$failed = 0;

function check(string $label, bool $ok, string $detail = ''): void
{
    global $passed, $failed;
    if ($ok) {
        $passed++;
        echo "PASS: {$label}\n";
    } else {
        $failed++;
        echo "FAIL: {$label}" . ($detail !== '' ? " [{$detail}]" : '') . "\n";
    }
}

final class InMemoryRbacStmt extends PDOStatement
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

final class InMemoryRbacPdo extends PDO
{
    private array $units = [
        1 => ['business_unit_id' => 1, 'business_unit_name' => Units::PET_STORE, 'business_unit_status' => 'active'],
        2 => ['business_unit_id' => 2, 'business_unit_name' => Units::VET_CLINIC, 'business_unit_status' => 'active'],
        3 => ['business_unit_id' => 3, 'business_unit_name' => Units::GROOMING, 'business_unit_status' => 'active'],
    ];

    private array $roles = [
        ['role_id' => 1, 'role_name' => 'SUPER_ADMINISTRATOR', 'description' => 'Super Admin'],
        ['role_id' => 2, 'role_name' => 'SYSTEM_ADMINISTRATOR', 'description' => 'Sys Admin'],
        ['role_id' => 3, 'role_name' => 'BUSINESS_MANAGER', 'description' => 'Business Manager'],
        ['role_id' => 4, 'role_name' => 'INVENTORY_MANAGER', 'description' => 'Inventory Manager'],
        ['role_id' => 5, 'role_name' => 'RECEPTIONIST', 'description' => 'Receptionist'],
        ['role_id' => 6, 'role_name' => 'DELIVERY_PERSONNEL', 'description' => 'Delivery Personnel'],
        ['role_id' => 7, 'role_name' => 'VETERINARIAN_WORKSPACE', 'description' => 'Veterinarian Workspace'],
        ['role_id' => 8, 'role_name' => 'VETERINARY_NURSE_WORKSPACE', 'description' => 'Vet Nurse Workspace'],
        ['role_id' => 9, 'role_name' => 'VETERINARY_TECHNICIAN_WORKSPACE', 'description' => 'Vet Tech Workspace'],
        ['role_id' => 10, 'role_name' => 'STYLIST_WORKSPACE', 'description' => 'Legacy Stylist'],
        ['role_id' => 11, 'role_name' => 'BATHER_WORKSPACE', 'description' => 'Legacy Bather'],
        ['role_id' => 12, 'role_name' => 'SALON_WORKER', 'description' => 'Salon Worker'],
        ['role_id' => 13, 'role_name' => 'VETERINARIAN', 'description' => 'Legacy Vet'],
        ['role_id' => 14, 'role_name' => 'NURSE', 'description' => 'Legacy Nurse'],
        ['role_id' => 15, 'role_name' => 'TECHNICIAN', 'description' => 'Legacy Tech'],
    ];

    private array $positions = [
        1 => ['Receptionist', 'Delivery Personnel', 'Inventory Manager', 'Business Manager — Pet Store', 'System Administrator'],
        2 => ['Lead Veterinarian', 'Associate Veterinarian', 'Veterinary Nurse', 'Veterinary Technician', 'Receptionist', 'Inventory Manager', 'Business Manager — Veterinary Clinic', 'System Administrator'],
        3 => ['Bather', 'Stylist', 'Master Stylist', 'Receptionist', 'Inventory Manager', 'Business Manager — Grooming Services', 'System Administrator'],
    ];

    public function __construct() {}

    public function query(string $query, ?int $fetchMode = null, mixed ...$fetchModeArgs): PDOStatement|false
    {
        if (stripos($query, 'FROM role') !== false) {
            $rows = $this->roles;
            if (stripos($query, "role_name NOT IN ('SUPER_ADMINISTRATOR', 'SYSTEM_ADMINISTRATOR')") !== false) {
                $rows = array_values(array_filter($rows, fn(array $r): bool => !in_array($r['role_name'], ['SUPER_ADMINISTRATOR', 'SYSTEM_ADMINISTRATOR'], true)));
            } elseif (stripos($query, "role_name <> 'SUPER_ADMINISTRATOR'") !== false) {
                $rows = array_values(array_filter($rows, fn(array $r): bool => $r['role_name'] !== 'SUPER_ADMINISTRATOR'));
            }
            return new InMemoryRbacStmt($rows);
        }
        return new InMemoryRbacStmt([]);
    }

    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        return new class($query, $this->units, $this->positions) extends PDOStatement {
            private array $rows = [];
            private int $idx = 0;

            public function __construct(
                private string $sql,
                private array $units,
                private array $positions
            ) {}

            public function execute(?array $params = null): bool
            {
                $this->idx = 0;
                $this->rows = [];
                $params = $params ?? [];

                if (stripos($this->sql, 'FROM business_unit') !== false) {
                    $uId = (int)($params[0] ?? 0);
                    if (isset($this->units[$uId])) {
                        $this->rows = [$this->units[$uId]];
                    }
                } elseif (stripos($this->sql, 'FROM business_position') !== false) {
                    $uId = (int)($params[0] ?? 0);
                    $posName = (string)($params[1] ?? '');
                    $unitPositions = $this->positions[$uId] ?? [];
                    $posIdx = array_search($posName, $unitPositions, true);
                    if ($posIdx !== false) {
                        $this->rows = [[
                            'position_id' => ($uId * 100) + $posIdx + 1,
                            'position_name' => $posName,
                        ]];
                    }
                }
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
        };
    }
}

function buildCtx(int $empUnitId, string $position, array $rolesByUnit, bool $isSuper = false): array
{
    return [
        'uid' => 101,
        'account_active' => true,
        'is_super_admin' => $isSuper,
        'employee_active' => true,
        'employee_id' => 201,
        'emp_unit_id' => $empUnitId,
        'emp_unit_name' => match ($empUnitId) {
            1 => Units::PET_STORE,
            2 => Units::VET_CLINIC,
            3 => Units::GROOMING,
            default => '',
        },
        'position' => $position,
        'first_name' => 'Test',
        'last_name' => 'Staff',
        'active_units' => [
            1 => ['id' => 1, 'name' => Units::PET_STORE],
            2 => ['id' => 2, 'name' => Units::VET_CLINIC],
            3 => ['id' => 3, 'name' => Units::GROOMING],
        ],
        'roles_by_unit' => $rolesByUnit,
        'role_rows' => [],
        'sysadmin_units' => [],
        'bm_units' => [],
        'im_units' => [],
    ];
}

function menuGroupsById(array $menu): array
{
    $out = [];
    foreach ($menu as $entry) {
        $out[(string)($entry['id'] ?? '')] = $entry;
    }
    return $out;
}

echo "=== 1. StaffController Grooming Operational Access Checks ===\n";

check('SALON_WORKER passes StaffController::hasGroomingOperationalAccess()', StaffController::hasGroomingOperationalAccess(['SALON_WORKER'], false) === true);
check('RECEPTIONIST retains Grooming operational access', StaffController::hasGroomingOperationalAccess(['RECEPTIONIST'], false) === true);
check('BUSINESS_MANAGER retains Grooming operational access', StaffController::hasGroomingOperationalAccess(['BUSINESS_MANAGER'], false) === true);
check('Super Admin retains Grooming operational access', StaffController::hasGroomingOperationalAccess([], true) === true);

check('Retired STYLIST_WORKSPACE alone is DENIED Grooming operational access', StaffController::hasGroomingOperationalAccess(['STYLIST_WORKSPACE'], false) === false);
check('Retired BATHER_WORKSPACE alone is DENIED Grooming operational access', StaffController::hasGroomingOperationalAccess(['BATHER_WORKSPACE'], false) === false);
check('Retired STYLIST_WORKSPACE + BATHER_WORKSPACE combined are DENIED Grooming operational access', StaffController::hasGroomingOperationalAccess(['STYLIST_WORKSPACE', 'BATHER_WORKSPACE'], false) === false);
check('SYSTEM_ADMINISTRATOR is DENIED Grooming operational access', StaffController::hasGroomingOperationalAccess(['SYSTEM_ADMINISTRATOR'], false) === false);
check('INVENTORY_MANAGER is DENIED Grooming operational access', StaffController::hasGroomingOperationalAccess(['INVENTORY_MANAGER'], false) === false);
check('Unrelated unit roles (VETERINARIAN_WORKSPACE, DELIVERY_PERSONNEL) are DENIED Grooming operational access', StaffController::hasGroomingOperationalAccess(['VETERINARIAN_WORKSPACE', 'DELIVERY_PERSONNEL'], false) === false);
check('Empty role set is DENIED Grooming operational access', StaffController::hasGroomingOperationalAccess([], false) === false);

// Verify StaffController::appointments() and appointment() invoke hasGroomingOperationalAccess() and do not accept retired roles directly
$staffSrc = (string)file_get_contents(APP_ROOT . '/app/Controllers/StaffController.php');
$extractMethod = static function (string $src, string $methodName): string {
    $pattern = '/public function ' . preg_quote($methodName, '/') . '\([^)]*\): void\s*\{(.*?)\n    \}/s';
    return preg_match($pattern, $src, $m) ? $m[1] : '';
};

foreach (['appointments', 'appointment'] as $methodName) {
    $body = $extractMethod($staffSrc, $methodName);
    check(
        "StaffController::{$methodName}() requires appointment.view, delegates to hasGroomingOperationalAccess(), and omits STYLIST_WORKSPACE/BATHER_WORKSPACE",
        $body !== ''
            && str_contains($body, "requireStaff('appointment.view', \$unit)")
            && str_contains($body, 'hasGroomingOperationalAccess($roles, $this->isSuperAdmin())')
            && !str_contains($body, 'STYLIST_WORKSPACE')
            && !str_contains($body, 'BATHER_WORKSPACE')
    );
}

echo "\n=== 2. Interface Switcher Authorization & Veterinary Preservation ===\n";

foreach (['Bather', 'Stylist', 'Master Stylist'] as $pos) {
    $ctx = buildCtx(3, $pos, [3 => ['SALON_WORKER' => true]]);
    $menuWs = menuGroupsById(InterfaceSwitcherService::buildAuthorizedMenu($ctx, '/staff/workspace', 'employee', true, 3, false, ''));
    $menuAppt = menuGroupsById(InterfaceSwitcherService::buildAuthorizedMenu($ctx, '/staff/appointments', 'employee', true, 3, false, 'grooming-salon-worker'));
    $unitNames = array_column($menuWs['grooming']['units'] ?? [], 'name');
    $unitKeys = array_column($menuWs['grooming']['units'] ?? [], 'key');
    check(
        "Grooming {$pos} (SALON_WORKER) receives shared Salon Worker switcher entry active on workspace and appointments",
        isset($menuWs['grooming'])
            && !isset($menuWs['vetclinic'])
            && !isset($menuWs['petstore'])
            && $unitNames === ['Salon Worker']
            && $unitKeys === ['grooming-salon-worker']
            && !empty($menuWs['grooming']['active'])
            && !empty($menuWs['grooming']['units'][0]['active'])
            && !empty($menuAppt['grooming']['units'][0]['active'])
    );
}

foreach ([
    'STYLIST_WORKSPACE only' => [3 => ['STYLIST_WORKSPACE' => true]],
    'BATHER_WORKSPACE only' => [3 => ['BATHER_WORKSPACE' => true]],
    'STYLIST_WORKSPACE + BATHER_WORKSPACE' => [3 => ['STYLIST_WORKSPACE' => true, 'BATHER_WORKSPACE' => true]],
] as $label => $roleMap) {
    $legacyCtx = buildCtx(3, 'Stylist', $roleMap);
    $legacyMenu = menuGroupsById(InterfaceSwitcherService::buildAuthorizedMenu($legacyCtx, '/staff/workspace', 'employee', true, 3, false, ''));
    check(
        "Retired {$label} identity receives NO Pet Grooming switcher group",
        !isset($legacyMenu['grooming']) && array_keys($legacyMenu) === ['customer'],
        'Actual groups: ' . implode(', ', array_keys($legacyMenu))
    );
}

$superCtx = buildCtx(1, 'Super Administrator', [], true);
$superMenu = menuGroupsById(InterfaceSwitcherService::buildAuthorizedMenu($superCtx, '/super-admin', 'employee', true, 1, false, ''));
check(
    'Super Admin sees consolidated Pet Grooming group plus unchanged Veterinary Clinic and Pet Store groups',
    array_column($superMenu['grooming']['units'] ?? [], 'name') === ['Business Manager', 'Receptionist', 'Inventory Manager', 'Salon Worker']
        && array_column($superMenu['vetclinic']['units'] ?? [], 'name') === ['Business Manager', 'Receptionist', 'Inventory Manager', 'Lead Vet', 'Associate Vet', 'Vet Nurse', 'Vet Assistant']
        && array_column($superMenu['petstore']['units'] ?? [], 'name') === ['Business Manager', 'Receptionist', 'Inventory Manager', 'Delivery Personnel']
);

foreach ([
    ['Lead Veterinarian', ['VETERINARIAN_WORKSPACE' => true], ['Lead Vet'], '/vetclinic/vet/overview'],
    ['Associate Veterinarian', ['VETERINARIAN_WORKSPACE' => true], ['Associate Vet'], '/vetclinic/vet/overview'],
    ['Associate Vet (legacy VETERINARIAN)', ['VETERINARIAN' => true], ['Associate Vet'], '/vetclinic/vet/overview'],
    ['Veterinary Nurse', ['VETERINARY_NURSE_WORKSPACE' => true], ['Vet Nurse'], '/staff/workspace'],
    ['Veterinary Nurse (legacy NURSE)', ['NURSE' => true], ['Vet Nurse'], '/staff/workspace'],
    ['Veterinary Technician', ['VETERINARY_TECHNICIAN_WORKSPACE' => true], ['Vet Assistant'], '/staff/workspace'],
    ['Veterinary Technician (legacy TECHNICIAN)', ['TECHNICIAN' => true], ['Vet Assistant'], '/staff/workspace'],
] as [$pos, $unitRoles, $expectedNames, $path]) {
    $vetCtx = buildCtx(2, $pos, [2 => $unitRoles]);
    $vetMenu = menuGroupsById(InterfaceSwitcherService::buildAuthorizedMenu($vetCtx, $path, 'employee', true, 2, false, ''));
    check(
        "Veterinary Clinic {$pos} switcher access remains unaffected",
        isset($vetMenu['vetclinic'])
            && !isset($vetMenu['grooming'])
            && array_column($vetMenu['vetclinic']['units'] ?? [], 'name') === $expectedNames,
        'Actual: ' . implode(', ', array_column($vetMenu['vetclinic']['units'] ?? [], 'name'))
    );
}

$deliveryCtx = buildCtx(1, 'Delivery Personnel', [1 => ['DELIVERY_PERSONNEL' => true]]);
$deliveryMenu = menuGroupsById(InterfaceSwitcherService::buildAuthorizedMenu($deliveryCtx, '/delivery/orders', 'employee', true, 1, false, ''));
check(
    'Pet Store Delivery Personnel switcher access remains unaffected',
    isset($deliveryMenu['petstore'])
        && !isset($deliveryMenu['grooming'])
        && array_column($deliveryMenu['petstore']['units'] ?? [], 'name') === ['Delivery Personnel']
);

echo "\n=== 3. AdminAccountService Legacy Normalization, Compatibility & Provisioning ===\n";

check(
    'Retained legacy Grooming role aliases normalize to SALON_WORKER',
    AdminAccountService::normalizeRoleName('SALON_WORKER') === 'SALON_WORKER'
        && AdminAccountService::normalizeRoleName('salon-worker') === 'SALON_WORKER'
        && AdminAccountService::normalizeRoleName('STYLIST') === 'SALON_WORKER'
        && AdminAccountService::normalizeRoleName('STYLIST_WORKSPACE') === 'SALON_WORKER'
        && AdminAccountService::normalizeRoleName('BATHER') === 'SALON_WORKER'
        && AdminAccountService::normalizeRoleName('BATHER_WORKSPACE') === 'SALON_WORKER'
);

check(
    'Veterinary legacy role aliases retain expected normalization',
    AdminAccountService::normalizeRoleName('VETERINARIAN') === 'VETERINARIAN_WORKSPACE'
        && AdminAccountService::normalizeRoleName('NURSE') === 'VETERINARY_NURSE_WORKSPACE'
        && AdminAccountService::normalizeRoleName('TECHNICIAN') === 'VETERINARY_TECHNICIAN_WORKSPACE'
);

check(
    'validateRoleCompatibility() permits SALON_WORKER only in Grooming Services and rejects retired legacy workspace roles everywhere',
    AdminAccountService::validateRoleCompatibility('SALON_WORKER', Units::GROOMING) === null
        && AdminAccountService::validateRoleCompatibility('SALON_WORKER', Units::VET_CLINIC) !== null
        && AdminAccountService::validateRoleCompatibility('SALON_WORKER', Units::PET_STORE) !== null
        && AdminAccountService::validateRoleCompatibility('STYLIST_WORKSPACE', Units::GROOMING) !== null
        && AdminAccountService::validateRoleCompatibility('STYLIST_WORKSPACE', Units::VET_CLINIC) !== null
        && AdminAccountService::validateRoleCompatibility('BATHER_WORKSPACE', Units::GROOMING) !== null
        && AdminAccountService::validateRoleCompatibility('BATHER_WORKSPACE', Units::PET_STORE) !== null
);

check(
    'validateRoleCompatibility() preserves Veterinary Clinic and Pet Store unit boundaries',
    AdminAccountService::validateRoleCompatibility('VETERINARIAN_WORKSPACE', Units::VET_CLINIC) === null
        && AdminAccountService::validateRoleCompatibility('VETERINARIAN_WORKSPACE', Units::GROOMING) !== null
        && AdminAccountService::validateRoleCompatibility('DELIVERY_PERSONNEL', Units::PET_STORE) === null
        && AdminAccountService::validateRoleCompatibility('DELIVERY_PERSONNEL', Units::VET_CLINIC) !== null
);

$fakePdo = new InMemoryRbacPdo();
$groomAssignable = array_column(AdminAccountService::assignableRolesForUnit(Units::GROOMING, $fakePdo), 'role_name');
sort($groomAssignable);
check(
    'Grooming assignableRolesForUnit() exposes exact 4 operational roles including SALON_WORKER (no legacy workspace or admin roles)',
    $groomAssignable === ['BUSINESS_MANAGER', 'INVENTORY_MANAGER', 'RECEPTIONIST', 'SALON_WORKER'],
    implode(', ', $groomAssignable)
);

$vetAssignable = array_column(AdminAccountService::assignableRolesForUnit(Units::VET_CLINIC, $fakePdo), 'role_name');
sort($vetAssignable);
check(
    'Veterinary Clinic assignableRolesForUnit() exposes exact 6 operational roles (no obsolete admin roles)',
    $vetAssignable === ['BUSINESS_MANAGER', 'INVENTORY_MANAGER', 'RECEPTIONIST', 'VETERINARIAN_WORKSPACE', 'VETERINARY_NURSE_WORKSPACE', 'VETERINARY_TECHNICIAN_WORKSPACE'],
    implode(', ', $vetAssignable)
);

$psAssignable = array_column(AdminAccountService::assignableRolesForUnit(Units::PET_STORE, $fakePdo), 'role_name');
sort($psAssignable);
check(
    'Pet Store assignableRolesForUnit() exposes exact 4 operational roles (no obsolete admin roles)',
    $psAssignable === ['BUSINESS_MANAGER', 'DELIVERY_PERSONNEL', 'INVENTORY_MANAGER', 'RECEPTIONIST'],
    implode(', ', $psAssignable)
);

foreach (['Bather', 'Stylist', 'Master Stylist'] as $pos) {
    $res = AdminAccountService::validateEmployeeProvisioningInput([
        'full_name' => 'Test Worker',
        'email' => strtolower(str_replace(' ', '.', $pos)) . '@test.invalid',
        'business_unit_id' => 3,
        'position' => $pos,
        'roles' => [],
    ], 3, $fakePdo, false);
    check(
        "Provisioning Grooming '{$pos}' preserves position and assigns sole SALON_WORKER role",
        $res['ok'] === true
            && ($res['clean']['position_name'] ?? '') === $pos
            && ($res['clean']['role_names'] ?? []) === ['SALON_WORKER']
            && count($res['clean']['role_ids'] ?? []) === 1
    );
}

$aliasRes = AdminAccountService::validateEmployeeProvisioningInput([
    'full_name' => 'Alias Worker',
    'email' => 'alias.worker@test.invalid',
    'business_unit_id' => 3,
    'position' => 'Master Stylist',
    'roles' => ['STYLIST_WORKSPACE', 'BATHER_WORKSPACE'],
], 3, $fakePdo, false);
check(
    'Provisioning with legacy role names normalizes and deduplicates to sole SALON_WORKER',
    $aliasRes['ok'] === true && ($aliasRes['clean']['role_names'] ?? []) === ['SALON_WORKER']
);

foreach (['10' => 'STYLIST_WORKSPACE', '11' => 'BATHER_WORKSPACE'] as $legacyRoleId => $legacyName) {
    $directLegacyIdRes = AdminAccountService::validateEmployeeProvisioningInput([
        'full_name' => 'Legacy Id',
        'email' => "legacy.{$legacyRoleId}@test.invalid",
        'business_unit_id' => 3,
        'position' => 'Stylist',
        'roles' => [$legacyRoleId],
    ], 3, $fakePdo, false);
    check(
        "Direct provisioning by retired {$legacyName} role_id ({$legacyRoleId}) is rejected",
        $directLegacyIdRes['ok'] === false && isset($directLegacyIdRes['errors']['roles'])
    );
}

echo "\nSUMMARY: {$passed} passed, {$failed} failed\n";
exit($failed > 0 ? 1 : 0);
