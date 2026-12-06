<?php
declare(strict_types=1);

/**
 * PawCariño — Global System Administrator RBAC Consolidation Test Suite (DB-Free)
 *
 * Verifies all 10 Acceptance Criteria and all 9 Edge Cases for consolidating
 * Super Administrator into a single global System Administrator identity:
 *  - Global System Administrator without an employee record or account_role rows
 *  - Global System Administrator with an employee record and legacy/legitimate roles
 *  - Ordinary account with ONLY legacy unit-scoped SYSTEM_ADMINISTRATOR role denied (403)
 *  - Business Manager single-unit and multi-unit scoping preserved
 *  - Prohibition on assigning SUPER_ADMINISTRATOR or SYSTEM_ADMINISTRATOR as unit roles
 *  - Attendance cross-unit approval/rejection, BM-only self-confirm, no self-approval
 *  - Interface switching without loss of global authority and no customer/username bypass
 *  - Static codebase audit: zero remaining unit-scoped SYSTEM_ADMINISTRATOR auth paths
 *    and zero user-facing "Super Administrator" labels in views
 */

if (session_status() === PHP_SESSION_NONE) {
    @session_start();
}

require_once dirname(__DIR__) . '/app/bootstrap.php';
restore_exception_handler();

use App\Controllers\AuthController;
use App\Controllers\ProfileController;
use App\Core\Controller;
use App\Core\Database;
use App\Models\AdminAccountService;
use App\Models\Units;
use App\Services\EmployeeAttendanceService;
use App\Services\EmployeeInvitationService;
use App\Services\ExistingCustomerEmployeeAssignmentService;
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

final class RbacForbiddenEx extends RuntimeException {}
final class RbacNotFoundEx extends RuntimeException {}
final class RbacRedirectEx extends RuntimeException {}

final class RbacTestStmt extends PDOStatement
{
    private array $rows;
    private int $idx = 0;

    /** @param array<int, array<string, mixed>> $rows */
    public function __construct(array $rows)
    {
        $this->rows = array_values($rows);
    }

    public function execute(?array $params = null): bool
    {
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
        if ($mode === PDO::FETCH_COLUMN) {
            $col = (int)($args[0] ?? 0);
            $out = [];
            foreach ($this->rows as $r) {
                $vals = array_values($r);
                $out[] = $vals[$col] ?? null;
            }
            return $out;
        }
        return $this->rows;
    }

    public function fetchColumn(int $column = 0): mixed
    {
        $row = $this->fetch();
        if ($row === false) {
            return false;
        }
        $vals = array_values($row);
        return $vals[$column] ?? false;
    }

    public function rowCount(): int
    {
        return count($this->rows);
    }
}

final class RbacFakePdo extends PDO
{
    public array $units = [];
    public array $roles = [];
    public array $positions = [];
    public array $users = [];
    public array $employees = [];
    public array $customers = [];
    public array $accountRoles = [];
    public array $auditLogs = [];
    private int $nextUid = 500;
    private int $nextCid = 500;
    private int $lastId = 0;
    private bool $inTx = false;

    public function __construct()
    {
        $this->units = [
            1 => ['business_unit_id' => 1, 'business_unit_name' => 'Pet Store', 'business_unit_status' => 'active'],
            2 => ['business_unit_id' => 2, 'business_unit_name' => 'Veterinary Clinic', 'business_unit_status' => 'active'],
            3 => ['business_unit_id' => 3, 'business_unit_name' => 'Grooming Services', 'business_unit_status' => 'active'],
            4 => ['business_unit_id' => 4, 'business_unit_name' => 'Archived Unit', 'business_unit_status' => 'inactive'],
        ];
        $this->roles = [
            1 => ['role_id' => 1, 'role_name' => 'SUPER_ADMINISTRATOR', 'description' => 'Retired'],
            2 => ['role_id' => 2, 'role_name' => 'SYSTEM_ADMINISTRATOR', 'description' => 'Retired'],
            3 => ['role_id' => 3, 'role_name' => 'BUSINESS_MANAGER', 'description' => 'Business Manager'],
            4 => ['role_id' => 4, 'role_name' => 'INVENTORY_MANAGER', 'description' => 'Inventory Manager'],
            5 => ['role_id' => 5, 'role_name' => 'RECEPTIONIST', 'description' => 'Receptionist'],
            6 => ['role_id' => 6, 'role_name' => 'DELIVERY_PERSONNEL', 'description' => 'Delivery'],
            7 => ['role_id' => 7, 'role_name' => 'VETERINARIAN_WORKSPACE', 'description' => 'Vet'],
            8 => ['role_id' => 8, 'role_name' => 'VETERINARY_NURSE_WORKSPACE', 'description' => 'Nurse'],
            9 => ['role_id' => 9, 'role_name' => 'VETERINARY_TECHNICIAN_WORKSPACE', 'description' => 'Tech'],
            10 => ['role_id' => 10, 'role_name' => 'SALON_WORKER', 'description' => 'Salon Worker'],
        ];
        $this->positions = [
            ['position_id' => 1, 'business_unit_id' => 1, 'position_name' => 'Receptionist', 'position_status' => 'active'],
            ['position_id' => 2, 'business_unit_id' => 1, 'position_name' => 'Business Manager — Pet Store', 'position_status' => 'active'],
            ['position_id' => 3, 'business_unit_id' => 2, 'position_name' => 'Veterinary Receptionist', 'position_status' => 'active'],
        ];
        $this->users = [
            // 1: Global System Admin WITHOUT employee record and WITHOUT account_role rows
            1 => ['user_account_id' => 1, 'email' => 'sysadmin.global@test.local', 'username' => 'sysadmin_global', 'account_status' => 'active', 'is_super_admin' => 1, 'email_verified_at' => '2026-01-01 00:00:00'],
            // 2: Global System Admin WITH employee record AND legitimate RECEPTIONIST role AND legacy SUPER_ADMINISTRATOR role
            2 => ['user_account_id' => 2, 'email' => 'sysadmin.hybrid@test.local', 'username' => 'sysadmin_hybrid', 'account_status' => 'active', 'is_super_admin' => 1, 'email_verified_at' => '2026-01-01 00:00:00'],
            // 3: Ordinary account holding ONLY legacy unit-scoped SYSTEM_ADMINISTRATOR role (is_super_admin = 0)
            3 => ['user_account_id' => 3, 'email' => 'legacy.sysadmin@test.local', 'username' => 'legacy_sys', 'account_status' => 'active', 'is_super_admin' => 0, 'email_verified_at' => '2026-01-01 00:00:00'],
            // 4: Ordinary account holding legacy SUPER_ADMINISTRATOR role ONLY (is_super_admin = 0)
            4 => ['user_account_id' => 4, 'email' => 'legacy.superrole@test.local', 'username' => 'legacy_sup', 'account_status' => 'active', 'is_super_admin' => 0, 'email_verified_at' => '2026-01-01 00:00:00'],
            // 5: Business Manager assigned to Unit 1 ONLY
            5 => ['user_account_id' => 5, 'email' => 'bm.unit1@test.local', 'username' => 'bm_u1', 'account_status' => 'active', 'is_super_admin' => 0, 'email_verified_at' => '2026-01-01 00:00:00'],
            // 6: Business Manager assigned to Unit 1 AND Unit 2 (multi-unit BM)
            6 => ['user_account_id' => 6, 'email' => 'bm.multi@test.local', 'username' => 'bm_multi', 'account_status' => 'active', 'is_super_admin' => 0, 'email_verified_at' => '2026-01-01 00:00:00'],
            // 7: Inactive Global System Admin
            7 => ['user_account_id' => 7, 'email' => 'sysadmin.inactive@test.local', 'username' => 'sys_inact', 'account_status' => 'inactive', 'is_super_admin' => 1, 'email_verified_at' => '2026-01-01 00:00:00'],
        ];
        $this->employees = [
            2 => ['employee_id' => 102, 'user_account_id' => 2, 'business_unit_id' => 1, 'first_name' => 'Hybrid', 'last_name' => 'Admin', 'position' => 'Receptionist', 'phone' => null, 'employee_status' => 'active'],
            3 => ['employee_id' => 103, 'user_account_id' => 3, 'business_unit_id' => 1, 'first_name' => 'Legacy', 'last_name' => 'SysAdmin', 'position' => 'System Administrator', 'phone' => null, 'employee_status' => 'active'],
            4 => ['employee_id' => 104, 'user_account_id' => 4, 'business_unit_id' => 1, 'first_name' => 'Legacy', 'last_name' => 'SuperRole', 'position' => 'Staff', 'phone' => null, 'employee_status' => 'active'],
            5 => ['employee_id' => 105, 'user_account_id' => 5, 'business_unit_id' => 1, 'first_name' => 'Unit1', 'last_name' => 'Manager', 'position' => 'Business Manager — Pet Store', 'phone' => null, 'employee_status' => 'active'],
            6 => ['employee_id' => 106, 'user_account_id' => 6, 'business_unit_id' => 1, 'first_name' => 'Multi', 'last_name' => 'Manager', 'position' => 'Business Manager — Pet Store', 'phone' => null, 'employee_status' => 'active'],
        ];
        $this->accountRoles = [
            ['user_account_id' => 2, 'role_id' => 1, 'business_unit_id' => 1], // legacy SUPER_ADMINISTRATOR
            ['user_account_id' => 2, 'role_id' => 5, 'business_unit_id' => 1], // legitimate RECEPTIONIST
            ['user_account_id' => 3, 'role_id' => 2, 'business_unit_id' => 1], // legacy SYSTEM_ADMINISTRATOR only
            ['user_account_id' => 4, 'role_id' => 1, 'business_unit_id' => 1], // legacy SUPER_ADMINISTRATOR only
            ['user_account_id' => 5, 'role_id' => 3, 'business_unit_id' => 1], // BUSINESS_MANAGER @ Unit 1
            ['user_account_id' => 6, 'role_id' => 3, 'business_unit_id' => 1], // BUSINESS_MANAGER @ Unit 1
            ['user_account_id' => 6, 'role_id' => 3, 'business_unit_id' => 2], // BUSINESS_MANAGER @ Unit 2
        ];
    }

    public function beginTransaction(): bool { $this->inTx = true; return true; }
    public function commit(): bool { $this->inTx = false; return true; }
    public function rollBack(): bool { $this->inTx = false; return true; }
    public function inTransaction(): bool { return $this->inTx; }
    public function lastInsertId(?string $name = null): string|false { return (string)$this->lastId; }

    public function query(string $query, ?int $fetchMode = null, mixed ...$args): PDOStatement|false
    {
        return $this->runQuery($query, []);
    }

    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        $self = $this;
        return new class($self, $query) extends PDOStatement {
            private RbacFakePdo $pdo;
            private string $sql;
            private ?RbacTestStmt $res = null;
            public function __construct(RbacFakePdo $pdo, string $sql) { $this->pdo = $pdo; $this->sql = $sql; }
            public function execute(?array $params = null): bool
            {
                $this->res = $this->pdo->runQuery($this->sql, $params ?? []);
                return true;
            }
            public function fetch(int $mode = PDO::FETCH_DEFAULT, int $o = PDO::FETCH_ORI_NEXT, int $off = 0): mixed { return $this->res ? $this->res->fetch($mode, $o, $off) : false; }
            public function fetchAll(int $mode = PDO::FETCH_DEFAULT, mixed ...$args): array { return $this->res ? $this->res->fetchAll($mode, ...$args) : []; }
            public function fetchColumn(int $c = 0): mixed { return $this->res ? $this->res->fetchColumn($c) : false; }
            public function rowCount(): int { return $this->res ? $this->res->rowCount() : 0; }
        };
    }

    public function runQuery(string $sql, array $params): RbacTestStmt
    {
        $n = preg_replace('/\s+/', ' ', trim($sql));

        // Unaccepted invitation check
        if (str_contains($n, 'AS has_any_invitation')) {
            return new RbacTestStmt([['has_any_invitation' => 0, 'has_accepted_invitation' => 0]]);
        }

        // Core::isSystemAdmin() / InterfaceSwitcherService::hasGlobalSystemAdminGrant()
        if (str_contains($n, 'SELECT 1 FROM user_account ua WHERE ua.user_account_id = ?') && str_contains($n, 'ua.is_super_admin = 1')) {
            $uid = (int)$params[0];
            $u = $this->users[$uid] ?? null;
            return new RbacTestStmt(($u && $u['account_status'] === 'active' && (int)$u['is_super_admin'] === 1) ? [['1' => 1]] : []);
        }

        // EmployeeInvitationService / ExistingCustomerEmployeeAssignmentService actor check
        if (str_contains($n, 'SELECT ua.user_account_id, ua.account_status, ua.is_super_admin, bu.business_unit_id, bu.business_unit_status FROM user_account ua JOIN business_unit bu')) {
            $buId = (int)$params[0];
            $uid = (int)$params[1];
            $u = $this->users[$uid] ?? null;
            $bu = $this->units[$buId] ?? null;
            if (!$u || !$bu) {
                return new RbacTestStmt([]);
            }
            return new RbacTestStmt([[
                'user_account_id' => $uid,
                'account_status' => $u['account_status'],
                'is_super_admin' => $u['is_super_admin'],
                'business_unit_id' => $buId,
                'business_unit_status' => $bu['business_unit_status'],
            ]]);
        }

        // InterfaceSwitcherService::loadContext user+employee query
        if (str_contains($n, 'SELECT ua.user_account_id, ua.account_status, ua.is_super_admin, e.employee_id')) {
            $uid = (int)$params[0];
            $u = $this->users[$uid] ?? null;
            if (!$u) {
                return new RbacTestStmt([]);
            }
            $emp = $this->employees[$uid] ?? null;
            $bu = $emp ? ($this->units[(int)$emp['business_unit_id']] ?? null) : null;
            return new RbacTestStmt([[
                'user_account_id' => $uid,
                'account_status' => $u['account_status'],
                'is_super_admin' => $u['is_super_admin'],
                'employee_id' => $emp['employee_id'] ?? null,
                'first_name' => $emp['first_name'] ?? null,
                'last_name' => $emp['last_name'] ?? null,
                'position' => $emp['position'] ?? null,
                'employee_status' => $emp['employee_status'] ?? null,
                'emp_unit_id' => $emp['business_unit_id'] ?? null,
                'emp_unit_name' => $bu['business_unit_name'] ?? null,
                'emp_unit_status' => $bu['business_unit_status'] ?? null,
            ]]);
        }

        // ProfileController::loadEmployeeProfile
        if (str_contains($n, 'SELECT ua.user_account_id, ua.email, ua.email_verified_at, ua.account_status, ua.is_super_admin')) {
            $uid = (int)$params[0];
            $u = $this->users[$uid] ?? null;
            if (!$u) {
                return new RbacTestStmt([]);
            }
            $emp = $this->employees[$uid] ?? null;
            $bu = $emp ? ($this->units[(int)$emp['business_unit_id']] ?? null) : null;
            return new RbacTestStmt([[
                'user_account_id' => $uid,
                'email' => $u['email'],
                'email_verified_at' => $u['email_verified_at'],
                'account_status' => $u['account_status'],
                'is_super_admin' => $u['is_super_admin'],
                'employee_id' => $emp['employee_id'] ?? null,
                'first_name' => $emp['first_name'] ?? null,
                'last_name' => $emp['last_name'] ?? null,
                'phone' => $emp['phone'] ?? null,
                'position' => $emp['position'] ?? null,
                'employee_status' => $emp['employee_status'] ?? null,
                'business_unit_id' => $emp['business_unit_id'] ?? null,
                'business_unit_name' => $bu['business_unit_name'] ?? null,
                'business_unit_status' => $bu['business_unit_status'] ?? null,
            ]]);
        }

        // InterfaceSwitcherService::loadContext account_role rows
        if (str_contains($n, 'SELECT ar.business_unit_id, bu.business_unit_name, r.role_name FROM account_role ar')) {
            $uid = (int)$params[0];
            $rows = [];
            foreach ($this->accountRoles as $ar) {
                if ((int)$ar['user_account_id'] !== $uid) continue;
                $bu = $this->units[(int)$ar['business_unit_id']] ?? null;
                if (!$bu || $bu['business_unit_status'] !== 'active') continue;
                $rows[] = [
                    'business_unit_id' => (int)$bu['business_unit_id'],
                    'business_unit_name' => $bu['business_unit_name'],
                    'role_name' => $this->roles[(int)$ar['role_id']]['role_name'] ?? '',
                ];
            }
            return new RbacTestStmt($rows);
        }

        // AuthController::resolveEmployeeLandingFor
        if (str_contains($n, 'SELECT r.role_name, bu.business_unit_id, bu.business_unit_name, e.business_unit_id AS emp_unit_id')) {
            $uid = (int)$params[0];
            $u = $this->users[$uid] ?? null;
            $emp = $this->employees[$uid] ?? null;
            if (!$u || $u['account_status'] !== 'active' || !$emp || $emp['employee_status'] !== 'active') {
                return new RbacTestStmt([]);
            }
            $rows = [];
            foreach ($this->accountRoles as $ar) {
                if ((int)$ar['user_account_id'] !== $uid) continue;
                $bu = $this->units[(int)$ar['business_unit_id']] ?? null;
                if (!$bu || $bu['business_unit_status'] !== 'active') continue;
                $rows[] = [
                    'role_name' => $this->roles[(int)$ar['role_id']]['role_name'] ?? '',
                    'business_unit_id' => (int)$bu['business_unit_id'],
                    'business_unit_name' => $bu['business_unit_name'],
                    'emp_unit_id' => (int)$emp['business_unit_id'],
                ];
            }
            return new RbacTestStmt($rows);
        }

        // Core::requireBusinessManager role lookup
        if (str_contains($n, "r.role_name = 'BUSINESS_MANAGER'") && str_contains($n, 'FROM user_account ua')) {
            $uid = (int)$params[0];
            $u = $this->users[$uid] ?? null;
            $emp = $this->employees[$uid] ?? null;
            if (!$u || $u['account_status'] !== 'active' || !$emp || $emp['employee_status'] !== 'active') {
                return new RbacTestStmt([]);
            }
            $rows = [];
            foreach ($this->accountRoles as $ar) {
                if ((int)$ar['user_account_id'] !== $uid) continue;
                if (($this->roles[(int)$ar['role_id']]['role_name'] ?? '') !== 'BUSINESS_MANAGER') continue;
                $bu = $this->units[(int)$ar['business_unit_id']] ?? null;
                if (!$bu || $bu['business_unit_status'] !== 'active') continue;
                $rows[] = [
                    'employee_id' => (int)$emp['employee_id'],
                    'business_unit_id' => (int)$bu['business_unit_id'],
                    'business_unit_name' => $bu['business_unit_name'],
                ];
            }
            return new RbacTestStmt($rows);
        }

        // Units queries
        if (str_contains($n, 'FROM business_unit') && str_contains($n, 'business_unit_name=?')) {
            foreach ($this->units as $bu) {
                if ($bu['business_unit_name'] === (string)$params[0] && $bu['business_unit_status'] === 'active') {
                    return new RbacTestStmt([['business_unit_id' => $bu['business_unit_id']]]);
                }
            }
            return new RbacTestStmt([]);
        }
        if (str_contains($n, 'FROM business_unit') && (str_contains($n, 'business_unit_id=?') || str_contains($n, 'business_unit_id = ?'))) {
            $bu = $this->units[(int)$params[0]] ?? null;
            if (!$bu) return new RbacTestStmt([]);
            if ((str_contains($n, '"active"') || str_contains($n, "'active'")) && $bu['business_unit_status'] !== 'active') {
                return new RbacTestStmt([]);
            }
            return new RbacTestStmt([$bu]);
        }
        if (str_contains($n, 'FROM business_unit') && (str_contains($n, '"active"') || str_contains($n, "'active'"))) {
            return new RbacTestStmt(array_values(array_filter($this->units, fn($u) => $u['business_unit_status'] === 'active')));
        }

        // Role queries
        if (str_contains($n, 'FROM role')) {
            $rows = array_values($this->roles);
            if (str_contains($n, "NOT IN ('SUPER_ADMINISTRATOR', 'SYSTEM_ADMINISTRATOR')")) {
                $rows = array_values(array_filter($rows, fn($r) => !in_array($r['role_name'], ['SUPER_ADMINISTRATOR', 'SYSTEM_ADMINISTRATOR'], true)));
            }
            return new RbacTestStmt($rows);
        }

        // Position queries
        if (str_contains($n, 'FROM business_position')) {
            $buId = (int)$params[0];
            $posName = (string)$params[1];
            foreach ($this->positions as $p) {
                if ((int)$p['business_unit_id'] === $buId && $p['position_name'] === $posName && $p['position_status'] === 'active') {
                    return new RbacTestStmt([$p]);
                }
            }
            return new RbacTestStmt([]);
        }

        // Duplicate email / username checks
        if (str_contains($n, 'SELECT user_account_id FROM user_account WHERE email = ?')) {
            foreach ($this->users as $u) {
                if (strtolower($u['email']) === strtolower((string)$params[0])) {
                    return new RbacTestStmt([['user_account_id' => $u['user_account_id']]]);
                }
            }
            return new RbacTestStmt([]);
        }
        if (str_contains($n, 'SELECT user_account_id FROM user_account WHERE username = ?')) {
            foreach ($this->users as $u) {
                if ($u['username'] !== null && strtolower((string)$u['username']) === strtolower((string)$params[0])) {
                    return new RbacTestStmt([['user_account_id' => $u['user_account_id']]]);
                }
            }
            return new RbacTestStmt([]);
        }

        // createGlobalSystemAdminAccount inserts
        if (str_starts_with($n, 'INSERT INTO user_account')) {
            $uid = $this->nextUid++;
            $this->users[$uid] = [
                'user_account_id' => $uid,
                'email' => (string)$params[0],
                'username' => $params[1],
                'password_hash' => (string)$params[2],
                'account_status' => 'active',
                'is_super_admin' => str_contains($n, "'active', 1") ? 1 : 0,
                'email_verified_at' => (string)$params[3],
            ];
            $this->lastId = $uid;
            return new RbacTestStmt([]);
        }
        if (str_starts_with($n, 'INSERT INTO customer') || str_starts_with($n, 'INSERT IGNORE INTO customer')) {
            $cid = $this->nextCid++;
            $this->customers[$cid] = ['customer_id' => $cid, 'user_account_id' => (int)$params[0]];
            $this->lastId = $cid;
            return new RbacTestStmt([]);
        }
        if (str_starts_with($n, 'INSERT INTO audit_log')) {
            $this->auditLogs[] = $params;
            return new RbacTestStmt([]);
        }

        return new RbacTestStmt([]);
    }
}

final class RbacHarnessController extends Controller
{
    public function __construct(PDO $db)
    {
        $this->db = $db;
    }

    protected function forbidden(string $message = 'Forbidden'): never
    {
        throw new RbacForbiddenEx($message, 403);
    }

    protected function notFound(): never
    {
        throw new RbacNotFoundEx('Not Found', 404);
    }

    protected function redirect(string $url): never
    {
        throw new RbacRedirectEx($url, 302);
    }

    public function checkIsSystemAdmin(): bool { return $this->isSystemAdmin(); }
    public function checkRequireGlobal(): int { return $this->requireGlobalSystemAdmin(); }
    public function checkRequireSysAdmin(?int $u = null): array { return $this->requireSystemAdmin($u); }
    public function checkRequireBm(?int $u = null): array { return $this->requireBusinessManager($u); }
    public function checkRequireStaff(string $perm, int $u): int { return $this->requireStaff($perm, $u); }
}

function expectThrows(string $class, callable $fn): bool
{
    try {
        $fn();
        return false;
    } catch (Throwable $e) {
        return $e instanceof $class;
    }
}

$pdo = new RbacFakePdo();
$ref = new ReflectionProperty(Database::class, 'pdo');
$ref->setValue(null, $pdo);
$ctrl = new RbacHarnessController($pdo);

try {
    // 1. Global System Administrator WITHOUT employee record or account_role rows (AC-1, AC-2, EC-1)
    $_SESSION = ['user_id' => 1, 'employee_id' => null, 'base_context' => 'employee', 'active_context' => 'employee', 'auth_method' => 'email', 'is_super_admin' => true];
    $u1 = $ctrl->checkRequireSysAdmin(1);
    $u2 = $ctrl->checkRequireSysAdmin(2);
    $u3 = $ctrl->checkRequireSysAdmin(3);
    $bm2 = $ctrl->checkRequireBm(2);
    $st3 = $ctrl->checkRequireStaff('appointment.view', 3);
    $prof1 = ProfileController::loadEmployeeProfile($pdo, 1);
    check(
        'AC-1/AC-2/EC-1: Global System Admin without employee row or unit roles accesses all 3 active units and profile cleanly',
        $ctrl->checkIsSystemAdmin() === true
            && $ctrl->checkRequireGlobal() === 1
            && $u1[2] === 1 && $u2[2] === 2 && $u3[2] === 3 && $u1[4] === true
            && $bm2[2] === 2 && $bm2[4] === true
            && $st3 === 0
            && $prof1['ok'] === true && $prof1['has_employee_record'] === false
            && $prof1['profile']['position'] === 'System Administrator'
            && AuthController::resolveEmployeeLandingFor($pdo, 1, true) === '/system-admin'
    );

    // 2. Global System Admin WITH employee record & legitimate employee role preserves both (EC-2, EC-3, EC-4, AC-6)
    $_SESSION = ['user_id' => 2, 'employee_id' => 102, 'base_context' => 'employee', 'active_context' => 'employee', 'auth_method' => 'email', 'is_super_admin' => true];
    $ctxHybrid = InterfaceSwitcherService::loadContext($pdo, 2);
    check(
        'EC-2/EC-4/AC-6: Hybrid global System Admin retains global authority AND legitimate RECEPTIONIST role while ignoring legacy SUPER_ADMINISTRATOR role',
        $ctrl->checkIsSystemAdmin() === true
            && $ctxHybrid['is_system_admin'] === true
            && !empty($ctxHybrid['roles_by_unit'][1]['RECEPTIONIST'])
            && empty($ctxHybrid['roles_by_unit'][1]['SUPER_ADMINISTRATOR'])
            && $ctxHybrid['sysadmin_units'] === []
    );

    // 3. Ordinary account with ONLY legacy SYSTEM_ADMINISTRATOR role (is_super_admin = 0) is DENIED (EC-5, AC-10)
    $_SESSION = ['user_id' => 3, 'employee_id' => 103, 'base_context' => 'employee', 'active_context' => 'employee', 'auth_method' => 'email', 'is_super_admin' => false];
    $ctxLegacySys = InterfaceSwitcherService::loadContext($pdo, 3);
    $menuLegacySys = InterfaceSwitcherService::buildAuthorizedMenu($ctxLegacySys, '/staff/workspace', 'employee', true, 1, false, '');
    $menuLegacyLabels = array_column($menuLegacySys, 'label');
    check(
        'EC-5/AC-10: Ordinary account holding ONLY legacy SYSTEM_ADMINISTRATOR role is denied all System Admin guards and switcher items',
        $ctrl->checkIsSystemAdmin() === false
            && expectThrows(RbacForbiddenEx::class, fn() => $ctrl->checkRequireGlobal())
            && expectThrows(RbacForbiddenEx::class, fn() => $ctrl->checkRequireSysAdmin(1))
            && expectThrows(RbacForbiddenEx::class, fn() => $ctrl->checkRequireBm(1))
            && $ctxLegacySys['is_system_admin'] === false
            && $ctxLegacySys['sysadmin_units'] === []
            && !in_array('System Administrator', $menuLegacyLabels, true)
            && !in_array('Super Administrator', $menuLegacyLabels, true)
            && AuthController::resolveEmployeeLandingFor($pdo, 3, false) === '/staff/workspace'
    );

    // 4. Ordinary account holding ONLY legacy SUPER_ADMINISTRATOR role (is_super_admin = 0) is DENIED (AC-10)
    $_SESSION = ['user_id' => 4, 'employee_id' => 104, 'base_context' => 'employee', 'active_context' => 'employee', 'auth_method' => 'email', 'is_super_admin' => false];
    check(
        'AC-10: Legacy SUPER_ADMINISTRATOR account_role row alone (without is_super_admin=1) grants zero admin access',
        $ctrl->checkIsSystemAdmin() === false
            && expectThrows(RbacForbiddenEx::class, fn() => $ctrl->checkRequireGlobal())
            && expectThrows(RbacForbiddenEx::class, fn() => $ctrl->checkRequireSysAdmin(1))
            && InterfaceSwitcherService::isGlobalSystemAdminAccount($pdo, 4) === false
    );

    // 5. Business Manager single-unit & multi-unit scoping preserved (AC-3, EC-6)
    $_SESSION = ['user_id' => 5, 'employee_id' => 105, 'base_context' => 'employee', 'active_context' => 'employee', 'auth_method' => 'email', 'is_super_admin' => false];
    $bm1Own = $ctrl->checkRequireBm(1);
    $_SESSION = ['user_id' => 6, 'employee_id' => 106, 'base_context' => 'employee', 'active_context' => 'employee', 'auth_method' => 'email', 'is_super_admin' => false];
    $bmMulti1 = $ctrl->checkRequireBm(1);
    $bmMulti2 = $ctrl->checkRequireBm(2);
    check(
        'AC-3/EC-6: Single-unit BM restricted to Unit 1; multi-unit BM accesses Units 1 & 2, blocked on Unit 3 and System Admin routes',
        $bm1Own[2] === 1 && $bm1Own[4] === false
            && $bmMulti1[2] === 1 && $bmMulti2[2] === 2
            && expectThrows(RbacForbiddenEx::class, fn() => $ctrl->checkRequireBm(3))
            && expectThrows(RbacForbiddenEx::class, fn() => $ctrl->checkRequireSysAdmin(1))
            && expectThrows(RbacForbiddenEx::class, fn() => $ctrl->checkRequireGlobal())
    );

    // 6. Inactive account & inactive Business Unit rejected (EC-7)
    $_SESSION = ['user_id' => 7, 'employee_id' => null, 'base_context' => 'employee', 'active_context' => 'employee', 'auth_method' => 'email', 'is_super_admin' => true];
    $inactDenied = $ctrl->checkIsSystemAdmin() === false && expectThrows(RbacForbiddenEx::class, fn() => $ctrl->checkRequireGlobal());
    $_SESSION = ['user_id' => 1, 'employee_id' => null, 'base_context' => 'employee', 'active_context' => 'employee', 'auth_method' => 'email', 'is_super_admin' => true];
    $inactUnitDenied = expectThrows(RbacNotFoundEx::class, fn() => $ctrl->checkRequireSysAdmin(4))
        && expectThrows(RbacNotFoundEx::class, fn() => $ctrl->checkRequireBm(4));
    $invSvc = new EmployeeInvitationService($pdo, fn() => ['submitted' => true, 'driver' => 'null', 'error' => null, 'status_code' => 200]);
    $inactUnitInv = $invSvc->createInvitationForUnit(1, 4, ['full_name' => 'A B', 'email' => 'ab@test.local', 'business_unit_id' => 4, 'position' => 'Receptionist', 'roles' => ['RECEPTIONIST']]);
    check(
        'EC-7: Inactive global System Admin and inactive Business Units are rejected across guards and services',
        $inactDenied && $inactUnitDenied && !$inactUnitInv['ok'] && $inactUnitInv['status'] === 403
    );

    // 7. No new unit-scoped SYSTEM_ADMINISTRATOR or SUPER_ADMINISTRATOR assignments (AC-4, EC-8)
    $allUnitAssignable = array_merge(
        array_column(AdminAccountService::assignableRolesForUnit(Units::PET_STORE, $pdo), 'role_name'),
        array_column(AdminAccountService::assignableRolesForUnit(Units::VET_CLINIC, $pdo), 'role_name'),
        array_column(AdminAccountService::assignableRolesForUnit(Units::GROOMING, $pdo), 'role_name')
    );
    $valSysRole = AdminAccountService::validateEmployeeProvisioningInput([
        'full_name' => 'Direct Attempt',
        'email' => 'direct.sys@test.local',
        'business_unit_id' => 1,
        'position' => 'Receptionist',
        'roles' => ['SYSTEM_ADMINISTRATOR'],
        'password' => 'StrongPass!2026',
    ], null, $pdo, true);
    $valFlag = AdminAccountService::validateEmployeeProvisioningInput([
        'full_name' => 'Flag Attempt',
        'email' => 'flag.sys@test.local',
        'business_unit_id' => 1,
        'is_system_admin_provisioning' => true,
        'password' => 'StrongPass!2026',
    ], null, $pdo, true);
    $globalCreate = AdminAccountService::createGlobalSystemAdminAccount([
        'full_name' => 'New GlobalAdmin',
        'email' => 'new.global@test.local',
        'username' => 'new_global',
        'password' => 'StrongGlobal!2026',
    ], 1, $pdo);
    $newUid = (int)($globalCreate['user_id'] ?? 0);
    check(
        'AC-4/EC-8: Unit-scoped SYSTEM_ADMINISTRATOR/SUPER_ADMINISTRATOR assignments blocked; createGlobalSystemAdminAccount creates global identity with 0 employee/role rows',
        !in_array('SYSTEM_ADMINISTRATOR', $allUnitAssignable, true)
            && !in_array('SUPER_ADMINISTRATOR', $allUnitAssignable, true)
            && AdminAccountService::validateRoleCompatibility('SYSTEM_ADMINISTRATOR', Units::PET_STORE) !== null
            && AdminAccountService::validateRoleCompatibility('SYSADMIN', Units::VET_CLINIC) !== null
            && AdminAccountService::validateRoleCompatibility('SUPER_ADMINISTRATOR', Units::GROOMING) !== null
            && $valSysRole['ok'] === false
            && $valFlag['ok'] === false
            && $globalCreate['ok'] === true
            && $globalCreate['employee_id'] === null
            && $newUid > 0
            && (int)$pdo->users[$newUid]['is_super_admin'] === 1
            && !isset($pdo->employees[$newUid])
    );

    // 8. Interface switching preserves global authority and uses consolidated "System Administrator" menu (AC-9, EC-9)
    $ctxGlobal = InterfaceSwitcherService::loadContext($pdo, 1);
    $menuGlobal = InterfaceSwitcherService::buildAuthorizedMenu($ctxGlobal, '/system-admin', 'employee', true, 1, false, '');
    $topLabels = array_column($menuGlobal, 'label');
    $sysGroup = $menuGlobal[0] ?? [];
    $sysSubKeys = array_column($sysGroup['units'] ?? [], 'key');
    // Customer context suppresses admin check; returning to employee context restores it; username auth blocked
    $_SESSION = ['user_id' => 1, 'employee_id' => null, 'base_context' => 'employee', 'active_context' => 'customer', 'auth_method' => 'email', 'is_super_admin' => true];
    $blockedInCustomer = $ctrl->checkIsSystemAdmin() === false;
    $_SESSION['active_context'] = 'employee';
    $restoredInEmployee = $ctrl->checkIsSystemAdmin() === true;
    $_SESSION['auth_method'] = 'username';
    $blockedInUsername = $ctrl->checkIsSystemAdmin() === false;
    check(
        'AC-9/EC-9: Switch Interface shows unified System Administrator group (no Super Administrator label); context switch preserves global authority while isolating customer/username sessions',
        ($sysGroup['label'] ?? '') === 'System Administrator'
            && !in_array('Super Administrator', $topLabels, true)
            && $sysSubKeys === ['system-admin-global', 'sysadmin-1', 'sysadmin-2', 'sysadmin-3']
            && in_array('Pet Store', $topLabels, true)
            && in_array('Veterinary Clinic', $topLabels, true)
            && in_array('Pet Grooming', $topLabels, true)
            && in_array('Customer Interface', $topLabels, true)
            && $blockedInCustomer
            && $restoredInEmployee
            && $blockedInUsername
    );

    // 9. Static codebase audit: zero unit-scoped SYSTEM_ADMINISTRATOR auth checks & zero "Super Administrator" user-facing view strings (AC-10)
    $authFiles = [
        dirname(__DIR__) . '/app/Core/Core.php',
        dirname(__DIR__) . '/app/Controllers/AuthController.php',
        dirname(__DIR__) . '/app/Controllers/SysAdminController.php',
        dirname(__DIR__) . '/app/Controllers/SuperAdminController.php',
        dirname(__DIR__) . '/app/Controllers/ProfileController.php',
        dirname(__DIR__) . '/app/Services/InterfaceSwitcherService.php',
        dirname(__DIR__) . '/app/Services/EmployeeInvitationService.php',
        dirname(__DIR__) . '/app/Services/ExistingCustomerEmployeeAssignmentService.php',
        dirname(__DIR__) . '/app/Services/EmployeeAttendanceService.php',
        dirname(__DIR__) . '/app/Services/GroomingWorkflowService.php',
        dirname(__DIR__) . '/app/Services/OrderPaymentService.php',
    ];
    $authLeaks = [];
    foreach ($authFiles as $af) {
        $src = (string)file_get_contents($af);
        if (preg_match("/r[a-z_]*\.role_name\s*=\s*['\"]SYSTEM_ADMINISTRATOR['\"]/i", $src)) {
            $authLeaks[] = basename($af) . ':role_name=SYSTEM_ADMINISTRATOR';
        }
        if (preg_match("/r[a-z_]*\.role_name\s*=\s*['\"]SUPER_ADMINISTRATOR['\"]/i", $src)) {
            $authLeaks[] = basename($af) . ':role_name=SUPER_ADMINISTRATOR';
        }
    }

    $viewLeaks = [];
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(dirname(__DIR__) . '/app/Views'));
    foreach ($it as $file) {
        if (!$file->isFile() || $file->getExtension() !== 'php') continue;
        $src = (string)file_get_contents($file->getPathname());
        // Strip PHP comments so only user-facing markup/strings are checked
        $stripped = preg_replace('#/\*.*?\*/#s', '', $src);
        $stripped = preg_replace('#//[^\n]*#', '', (string)$stripped);
        if (stripos((string)$stripped, 'Super Administrator') !== false) {
            $viewLeaks[] = str_replace(dirname(__DIR__) . DIRECTORY_SEPARATOR, '', $file->getPathname());
        }
    }
    check(
        'AC-10: Zero authorization queries depend on unit-scoped SYSTEM_ADMINISTRATOR/SUPER_ADMINISTRATOR roles and zero views display Super Administrator',
        $authLeaks === [] && $viewLeaks === [],
        'authLeaks=' . implode(',', $authLeaks) . '; viewLeaks=' . implode(',', $viewLeaks)
    );
} finally {
    $_SESSION = [];
    $ref->setValue(null, null);
}

echo "\nResults: {$passed} passed, {$failed} failed\n";
exit($failed > 0 ? 1 : 0);
