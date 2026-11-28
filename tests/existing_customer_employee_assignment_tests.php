<?php
declare(strict_types=1);

/**
 * Isolated Security, Concurrency, and Regression Tests for Stage 3:
 * Direct Employee Assignment for Eligible Existing Customer Accounts.
 *
 * Uses an in-memory FakeDirectAssignmentPdo double (no live MySQL 8.4, no HTTP server, no SMTP).
 */

if (!defined('APP_ROOT')) {
    define('APP_ROOT', dirname(__DIR__));
}
if (!function_exists('e')) {
    function e(mixed $v): string
    {
        return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
    }
}

require_once dirname(__DIR__) . '/app/Core/EnvConfig.php';
require_once dirname(__DIR__) . '/app/Core/Core.php';
require_once dirname(__DIR__) . '/app/Models/Audit.php';
require_once dirname(__DIR__) . '/app/Models/Units.php';
require_once dirname(__DIR__) . '/app/Models/AdminAccountService.php';
require_once dirname(__DIR__) . '/app/Services/EmployeeInvitationService.php';
require_once dirname(__DIR__) . '/app/Services/ExistingCustomerEmployeeAssignmentService.php';
require_once dirname(__DIR__) . '/app/Controllers/SysAdminController.php';

use App\Core\Database;
use App\Services\EmployeeInvitationService;
use App\Services\ExistingCustomerEmployeeAssignmentService;

final class FakeDirectAssignmentPdo extends PDO
{
    public array $businessUnits = [];
    public array $positions = [];
    public array $roles = [];
    public array $users = [];
    public array $customers = [];
    public array $employees = [];
    public array $accountRoles = [];
    public array $invitations = [];
    public array $auditLogs = [];
    public array $advisoryLocks = [];
    public array $lockLog = [];
    public array $sqlLog = [];

    public int $nextEmployeeId = 500;
    public int $nextAccountRoleId = 700;
    public int $nextAuditId = 1;
    public int $lastInsertIdVal = 0;

    public int $userAccountUpdates = 0;
    public int $customerUpdates = 0;
    public int $accountRoleDeletes = 0;
    public int $accountRoleUpdates = 0;

    public bool $inTx = false;
    public ?array $txSnapshot = null;
    public int $commitCount = 0;
    public int $rollbackCount = 0;

    public ?string $failOnSqlSubstring = null;
    public string $failSqlState = 'HY000';
    public ?string $forceLockBusyName = null;

    public function __construct() {}

    public function beginTransaction(): bool
    {
        if ($this->inTx) {
            throw new RuntimeException('Already in transaction');
        }
        $this->inTx = true;
        $this->txSnapshot = [
            'users' => $this->users,
            'customers' => $this->customers,
            'employees' => $this->employees,
            'accountRoles' => $this->accountRoles,
            'invitations' => $this->invitations,
            'auditLogs' => $this->auditLogs,
            'nextEmployeeId' => $this->nextEmployeeId,
            'nextAccountRoleId' => $this->nextAccountRoleId,
            'nextAuditId' => $this->nextAuditId,
        ];
        return true;
    }

    public function inTransaction(): bool
    {
        return $this->inTx;
    }

    public function commit(): bool
    {
        $this->inTx = false;
        $this->txSnapshot = null;
        $this->commitCount++;
        return true;
    }

    public function rollBack(): bool
    {
        if ($this->txSnapshot !== null) {
            $this->users = $this->txSnapshot['users'];
            $this->customers = $this->txSnapshot['customers'];
            $this->employees = $this->txSnapshot['employees'];
            $this->accountRoles = $this->txSnapshot['accountRoles'];
            $this->invitations = $this->txSnapshot['invitations'];
            $this->auditLogs = $this->txSnapshot['auditLogs'];
            $this->nextEmployeeId = $this->txSnapshot['nextEmployeeId'];
            $this->nextAccountRoleId = $this->txSnapshot['nextAccountRoleId'];
            $this->nextAuditId = $this->txSnapshot['nextAuditId'];
        }
        $this->inTx = false;
        $this->txSnapshot = null;
        $this->rollbackCount++;
        return true;
    }

    public function lastInsertId(?string $name = null): string|false
    {
        return (string)$this->lastInsertIdVal;
    }

    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        return new FakeDirectAssignmentStmt($this, $query);
    }

    public function query(string $query, ?int $fetchMode = null, mixed ...$fetchModeArgs): PDOStatement|false
    {
        $stmt = new FakeDirectAssignmentStmt($this, $query);
        $stmt->execute([]);
        return $stmt;
    }

    public function executeSql(string $sql, array $params): array
    {
        $norm = preg_replace('/\s+/', ' ', trim($sql)) ?? trim($sql);
        $this->sqlLog[] = $norm;

        if ($this->failOnSqlSubstring !== null && str_contains($norm, $this->failOnSqlSubstring)) {
            $e = new PDOException('Simulated DB error on: ' . $this->failOnSqlSubstring);
            $e->errorInfo = [$this->failSqlState, 1062, 'Simulated error'];
            $ref = new ReflectionProperty(Exception::class, 'code');
            $ref->setAccessible(true);
            $ref->setValue($e, $this->failSqlState);
            throw $e;
        }

        // Guard forbidden mutations
        if (preg_match('/^UPDATE\s+user_account\b/i', $norm)) {
            $this->userAccountUpdates++;
            return ['rows' => [], 'rowCount' => 1];
        }
        if (preg_match('/^UPDATE\s+customer\b/i', $norm)) {
            $this->customerUpdates++;
            return ['rows' => [], 'rowCount' => 1];
        }
        if (preg_match('/^DELETE\s+FROM\s+account_role\b/i', $norm)) {
            $this->accountRoleDeletes++;
            return ['rows' => [], 'rowCount' => 1];
        }
        if (preg_match('/^UPDATE\s+account_role\b/i', $norm)) {
            $this->accountRoleUpdates++;
            return ['rows' => [], 'rowCount' => 1];
        }

        // Advisory locks
        if (str_contains($norm, 'GET_LOCK(')) {
            $name = (string)$params[0];
            $this->lockLog[] = 'GET:' . $name;
            if ($this->forceLockBusyName !== null && ($this->forceLockBusyName === '*' || $this->forceLockBusyName === $name)) {
                return ['rows' => [[0]], 'rowCount' => 1];
            }
            if (isset($this->advisoryLocks[$name])) {
                return ['rows' => [[0]], 'rowCount' => 1];
            }
            $this->advisoryLocks[$name] = true;
            return ['rows' => [[1]], 'rowCount' => 1];
        }
        if (str_contains($norm, 'RELEASE_LOCK(')) {
            $name = (string)$params[0];
            $this->lockLog[] = 'RELEASE:' . $name;
            unset($this->advisoryLocks[$name]);
            return ['rows' => [[1]], 'rowCount' => 1];
        }

        // isAccountBlockedByUnacceptedInvitation
        if (str_contains($norm, 'AS has_any_invitation') && str_contains($norm, 'AS has_accepted_invitation')) {
            $uid = (int)$params[0];
            $hasAny = 0;
            $hasAcc = 0;
            foreach ($this->invitations as $inv) {
                if ((int)($inv['user_account_id'] ?? 0) === $uid) {
                    $hasAny = 1;
                    if (($inv['status'] ?? '') === 'accepted') {
                        $hasAcc = 1;
                    }
                }
            }
            return ['rows' => [['has_any_invitation' => $hasAny, 'has_accepted_invitation' => $hasAcc]], 'rowCount' => 1];
        }

        // Actor authorization check
        if (str_contains($norm, 'AS has_super_role') && str_contains($norm, 'AS has_unit_sysadmin_role')) {
            $unitId = (int)$params[0];
            $actorUid = (int)$params[1];
            $bu = $this->businessUnits[$unitId] ?? null;
            $ua = $this->users[$actorUid] ?? null;
            if (!$bu || !$ua) {
                return ['rows' => [], 'rowCount' => 0];
            }
            $emp = null;
            foreach ($this->employees as $e) {
                if ((int)$e['user_account_id'] === $actorUid) {
                    $emp = $e;
                    break;
                }
            }
            $hasSuper = 0;
            $hasUnitSys = 0;
            foreach ($this->accountRoles as $ar) {
                if ((int)$ar['user_account_id'] !== $actorUid) {
                    continue;
                }
                $rName = $this->roles[(int)$ar['role_id']]['role_name'] ?? '';
                if ($rName === 'SUPER_ADMINISTRATOR') {
                    $hasSuper = 1;
                }
                if ($rName === 'SYSTEM_ADMINISTRATOR' && (int)$ar['business_unit_id'] === $unitId) {
                    $hasUnitSys = 1;
                }
            }
            return ['rows' => [[
                'user_account_id' => $actorUid,
                'account_status' => $ua['account_status'],
                'is_super_admin' => $ua['is_super_admin'],
                'employee_id' => $emp['employee_id'] ?? null,
                'employee_status' => $emp['employee_status'] ?? null,
                'business_unit_id' => $unitId,
                'business_unit_status' => $bu['business_unit_status'],
                'has_super_role' => $hasSuper,
                'has_unit_sysadmin_role' => $hasUnitSys,
            ]], 'rowCount' => 1];
        }

        // searchEligibleCustomers query
        if (str_contains($norm, 'FROM user_account ua JOIN customer c ON c.user_account_id = ua.user_account_id')) {
            $nowUtc = (string)$params[0];
            $likeParam = (string)$params[1];
            $limit = 10;
            if (preg_match('/LIMIT\s+(\d+)/i', $norm, $m)) {
                $limit = (int)$m[1];
            }
            $needle = $this->extractLikeNeedle($likeParam);

            $rows = [];
            foreach ($this->users as $uid => $ua) {
                if (($ua['account_status'] ?? '') !== 'active' || !empty($ua['is_super_admin'])) {
                    continue;
                }
                $cust = null;
                foreach ($this->customers as $c) {
                    if ((int)$c['user_account_id'] === (int)$uid) {
                        $cust = $c;
                        break;
                    }
                }
                if (!$cust || ($cust['customer_status'] ?? '') !== 'active') {
                    continue;
                }
                // Exclude existing employee
                $hasEmp = false;
                foreach ($this->employees as $e) {
                    if ((int)$e['user_account_id'] === (int)$uid) {
                        $hasEmp = true;
                        break;
                    }
                }
                if ($hasEmp) {
                    continue;
                }
                // Exclude privileged roles
                $hasPriv = false;
                foreach ($this->accountRoles as $ar) {
                    if ((int)$ar['user_account_id'] === (int)$uid) {
                        $rName = $this->roles[(int)$ar['role_id']]['role_name'] ?? '';
                        if (in_array($rName, ExistingCustomerEmployeeAssignmentService::PRIVILEGED_ROLES, true)) {
                            $hasPriv = true;
                            break;
                        }
                    }
                }
                if ($hasPriv) {
                    continue;
                }
                // Exclude active unexpired pending invitation by email or unresolved linked invitation
                $emailLower = strtolower(trim((string)$ua['email']));
                $blockedInv = false;
                foreach ($this->invitations as $inv) {
                    if (
                        strtolower(trim((string)$inv['invited_email'])) === $emailLower
                        && ($inv['status'] ?? '') === 'pending'
                        && (string)($inv['expires_at'] ?? '') > $nowUtc
                    ) {
                        $blockedInv = true;
                        break;
                    }
                    if ((int)($inv['user_account_id'] ?? 0) === (int)$uid && ($inv['status'] ?? '') !== 'accepted') {
                        $blockedInv = true;
                        break;
                    }
                }
                if ($blockedInv) {
                    continue;
                }

                $first = (string)$cust['first_name'];
                $last = (string)$cust['last_name'];
                $full = $first . ' ' . $last;
                $email = (string)$ua['email'];
                $matched = $this->likeMatch($first, $needle)
                    || $this->likeMatch($last, $needle)
                    || $this->likeMatch($full, $needle)
                    || $this->likeMatch($email, $needle);
                if (!$matched) {
                    continue;
                }

                $rows[] = [
                    'user_account_id' => (int)$uid,
                    'email' => $email,
                    'customer_id' => (int)$cust['customer_id'],
                    'first_name' => $first,
                    'last_name' => $last,
                ];
            }

            usort($rows, static fn($a, $b) => [$a['first_name'], $a['last_name'], $a['user_account_id']] <=> [$b['first_name'], $b['last_name'], $b['user_account_id']]);
            $rows = array_slice($rows, 0, $limit);
            return ['rows' => $rows, 'rowCount' => count($rows)];
        }

        // business_unit lookup
        if (str_contains($norm, 'FROM business_unit') && str_contains($norm, 'WHERE business_unit_id = ?')) {
            $bu = $this->businessUnits[(int)$params[0]] ?? null;
            return ['rows' => $bu ? [$bu] : [], 'rowCount' => $bu ? 1 : 0];
        }

        // business_position lookup
        if (str_contains($norm, 'FROM business_position') && str_contains($norm, 'position_name = ?')) {
            $unitId = (int)$params[0];
            $posName = (string)$params[1];
            foreach ($this->positions as $p) {
                if ((int)$p['business_unit_id'] === $unitId && $p['position_name'] === $posName && $p['position_status'] === 'active') {
                    return ['rows' => [$p], 'rowCount' => 1];
                }
            }
            return ['rows' => [], 'rowCount' => 0];
        }

        // role table lookup (assignableRolesForUnit + all roles)
        if (preg_match('/^SELECT\s+role_id,\s*role_name/i', $norm) && str_contains($norm, 'FROM role')) {
            $rows = [];
            foreach ($this->roles as $r) {
                if (str_contains($norm, "<> 'SUPER_ADMINISTRATOR'") && $r['role_name'] === 'SUPER_ADMINISTRATOR') {
                    continue;
                }
                $rows[] = $r;
            }
            return ['rows' => $rows, 'rowCount' => count($rows)];
        }

        // user_account lookup by user_account_id (pre-read & FOR UPDATE)
        if (str_contains($norm, 'FROM user_account') && str_contains($norm, 'WHERE user_account_id = ?')) {
            $uid = (int)$params[0];
            $ua = $this->users[$uid] ?? null;
            return ['rows' => $ua ? [$ua] : [], 'rowCount' => $ua ? 1 : 0];
        }

        // customer FOR UPDATE by user_account_id
        if (str_contains($norm, 'FROM customer') && str_contains($norm, 'WHERE user_account_id = ?')) {
            $uid = (int)$params[0];
            foreach ($this->customers as $c) {
                if ((int)$c['user_account_id'] === $uid) {
                    return ['rows' => [$c], 'rowCount' => 1];
                }
            }
            return ['rows' => [], 'rowCount' => 0];
        }

        // employee FOR UPDATE by user_account_id
        if (str_contains($norm, 'FROM employee') && str_contains($norm, 'WHERE user_account_id = ?')) {
            $uid = (int)$params[0];
            foreach ($this->employees as $e) {
                if ((int)$e['user_account_id'] === $uid) {
                    return ['rows' => [$e], 'rowCount' => 1];
                }
            }
            return ['rows' => [], 'rowCount' => 0];
        }

        // employee_invitation FOR UPDATE by invited_email
        if (str_contains($norm, 'FROM employee_invitation') && str_contains($norm, 'WHERE invited_email = ?')) {
            $email = strtolower(trim((string)$params[0]));
            $rows = [];
            foreach ($this->invitations as $inv) {
                if (strtolower(trim((string)$inv['invited_email'])) === $email) {
                    $rows[] = $inv;
                }
            }
            usort($rows, static fn($a, $b) => (int)$b['invitation_id'] <=> (int)$a['invitation_id']);
            return ['rows' => $rows, 'rowCount' => count($rows)];
        }

        // account_role JOIN role FOR UPDATE by user_account_id
        if (str_contains($norm, 'FROM account_role ar JOIN role r') && str_contains($norm, 'WHERE ar.user_account_id = ?')) {
            $uid = (int)$params[0];
            $rows = [];
            foreach ($this->accountRoles as $ar) {
                if ((int)$ar['user_account_id'] === $uid) {
                    $rName = $this->roles[(int)$ar['role_id']]['role_name'] ?? '';
                    $rows[] = [
                        'account_role_id' => $ar['account_role_id'],
                        'role_id' => $ar['role_id'],
                        'business_unit_id' => $ar['business_unit_id'],
                        'role_name' => $rName,
                    ];
                }
            }
            return ['rows' => $rows, 'rowCount' => count($rows)];
        }

        // INSERT INTO employee
        if (str_starts_with($norm, 'INSERT INTO employee ')) {
            $uid = (int)$params[0];
            foreach ($this->employees as $e) {
                if ((int)$e['user_account_id'] === $uid) {
                    $ex = new PDOException('Duplicate entry for employee.user_account_id');
                    $ref = new ReflectionProperty(Exception::class, 'code');
                    $ref->setAccessible(true);
                    $ref->setValue($ex, '23000');
                    throw $ex;
                }
            }
            $eid = $this->nextEmployeeId++;
            $this->employees[$eid] = [
                'employee_id' => $eid,
                'user_account_id' => $uid,
                'business_unit_id' => (int)$params[1],
                'first_name' => (string)$params[2],
                'last_name' => (string)$params[3],
                'position' => (string)$params[4],
                'phone' => $params[5] !== null ? (string)$params[5] : null,
                'employee_status' => 'active',
            ];
            $this->lastInsertIdVal = $eid;
            return ['rows' => [], 'rowCount' => 1];
        }

        // INSERT INTO account_role
        if (str_starts_with($norm, 'INSERT INTO account_role ')) {
            $uid = (int)$params[0];
            $rid = (int)$params[1];
            $buId = (int)$params[2];
            foreach ($this->accountRoles as $ar) {
                if ((int)$ar['user_account_id'] === $uid && (int)$ar['role_id'] === $rid && (int)$ar['business_unit_id'] === $buId) {
                    $ex = new PDOException('Duplicate entry for uk_account_role');
                    $ref = new ReflectionProperty(Exception::class, 'code');
                    $ref->setAccessible(true);
                    $ref->setValue($ex, '23000');
                    throw $ex;
                }
            }
            $arid = $this->nextAccountRoleId++;
            $this->accountRoles[] = [
                'account_role_id' => $arid,
                'user_account_id' => $uid,
                'role_id' => $rid,
                'business_unit_id' => $buId,
            ];
            $this->lastInsertIdVal = $arid;
            return ['rows' => [], 'rowCount' => 1];
        }

        // INSERT INTO audit_log
        if (str_starts_with($norm, 'INSERT INTO audit_log ')) {
            $aid = $this->nextAuditId++;
            $this->auditLogs[] = [
                'log_id' => $aid,
                'actor_user_id' => $params[0],
                'business_unit_id' => $params[1],
                'action_code' => $params[2],
                'target_type' => $params[3],
                'target_id' => $params[4],
                'affected_employee_id' => $params[5],
                'summary' => $params[6],
                'old_value' => $params[7],
                'new_value' => $params[8],
                'ip_address' => $params[9],
            ];
            $this->lastInsertIdVal = $aid;
            return ['rows' => [], 'rowCount' => 1];
        }

        throw new RuntimeException('Unhandled FakeDirectAssignmentPdo SQL: ' . $norm);
    }

    private function extractLikeNeedle(string $like): string
    {
        $inner = $like;
        if (str_starts_with($inner, '%')) {
            $inner = substr($inner, 1);
        }
        if (str_ends_with($inner, '%')) {
            $inner = substr($inner, 0, -1);
        }
        return str_replace(['\\%', '\\_', '\\\\'], ['%', '_', '\\'], $inner);
    }

    private function likeMatch(string $haystack, string $needle): bool
    {
        if ($needle === '') {
            return false;
        }
        return stripos($haystack, $needle) !== false;
    }
}

final class FakeDirectAssignmentStmt extends PDOStatement
{
    private FakeDirectAssignmentPdo $pdo;
    private string $sql;
    private array $rows = [];
    private int $cursor = 0;
    private int $rc = 0;

    public function __construct(FakeDirectAssignmentPdo $pdo, string $sql)
    {
        $this->pdo = $pdo;
        $this->sql = $sql;
    }

    public function execute(?array $params = null): bool
    {
        $res = $this->pdo->executeSql($this->sql, $params ?? []);
        $this->rows = $res['rows'];
        $this->rc = $res['rowCount'];
        $this->cursor = 0;
        return true;
    }

    public function fetch(int $mode = PDO::FETCH_DEFAULT, int $cursorOrientation = PDO::FETCH_ORI_NEXT, int $cursorOffset = 0): mixed
    {
        if (!isset($this->rows[$this->cursor])) {
            return false;
        }
        return $this->rows[$this->cursor++];
    }

    public function fetchAll(int $mode = PDO::FETCH_DEFAULT, mixed ...$args): array
    {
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
        return $this->rc;
    }
}

function makeDirectAssignmentFixture(): FakeDirectAssignmentPdo
{
    $pdo = new FakeDirectAssignmentPdo();
    $pdo->businessUnits = [
        1 => ['business_unit_id' => 1, 'business_unit_name' => 'Pet Store', 'business_unit_status' => 'active'],
        2 => ['business_unit_id' => 2, 'business_unit_name' => 'Veterinary Clinic', 'business_unit_status' => 'active'],
        3 => ['business_unit_id' => 3, 'business_unit_name' => 'Grooming Services', 'business_unit_status' => 'inactive'],
    ];
    $pdo->positions = [
        ['position_id' => 10, 'business_unit_id' => 1, 'position_name' => 'Receptionist', 'position_status' => 'active'],
        ['position_id' => 11, 'business_unit_id' => 1, 'position_name' => 'Delivery Personnel', 'position_status' => 'active'],
        ['position_id' => 12, 'business_unit_id' => 1, 'position_name' => 'Inventory Manager', 'position_status' => 'active'],
        ['position_id' => 13, 'business_unit_id' => 1, 'position_name' => 'Retired Clerk', 'position_status' => 'inactive'],
        ['position_id' => 20, 'business_unit_id' => 2, 'position_name' => 'Veterinarian (DVM)', 'position_status' => 'active'],
    ];
    $pdo->roles = [
        1 => ['role_id' => 1, 'role_name' => 'SUPER_ADMINISTRATOR', 'description' => 'Super Admin'],
        2 => ['role_id' => 2, 'role_name' => 'SYSTEM_ADMINISTRATOR', 'description' => 'SysAdmin'],
        3 => ['role_id' => 3, 'role_name' => 'BUSINESS_MANAGER', 'description' => 'Business Manager'],
        4 => ['role_id' => 4, 'role_name' => 'RECEPTIONIST', 'description' => 'Receptionist'],
        5 => ['role_id' => 5, 'role_name' => 'INVENTORY_MANAGER', 'description' => 'Inventory Manager'],
        6 => ['role_id' => 6, 'role_name' => 'DELIVERY_PERSONNEL', 'description' => 'Delivery Personnel'],
        7 => ['role_id' => 7, 'role_name' => 'VETERINARIAN_WORKSPACE', 'description' => 'Vet Workspace'],
        90 => ['role_id' => 90, 'role_name' => 'CUSTOMER', 'description' => 'Customer role'],
        91 => ['role_id' => 91, 'role_name' => 'LOYALTY_MEMBER', 'description' => 'Loyalty member role'],
    ];

    // Actors
    $pdo->users = [
        // #1 Super Admin
        1 => ['user_account_id' => 1, 'email' => 'super@pawcarino.test', 'username' => 'super', 'password_hash' => '$2y$10$superhash', 'account_status' => 'active', 'is_super_admin' => 1, 'email_verified_at' => '2026-01-01 00:00:00'],
        // #2 Pet Store SysAdmin (unit 1)
        2 => ['user_account_id' => 2, 'email' => 'sysadmin.pet@pawcarino.test', 'username' => 'sys_pet', 'password_hash' => '$2y$10$pethash', 'account_status' => 'active', 'is_super_admin' => 0, 'email_verified_at' => '2026-01-01 00:00:00'],
        // #3 Vet Clinic SysAdmin (unit 2)
        3 => ['user_account_id' => 3, 'email' => 'sysadmin.vet@pawcarino.test', 'username' => 'sys_vet', 'password_hash' => '$2y$10$vethash', 'account_status' => 'active', 'is_super_admin' => 0, 'email_verified_at' => '2026-01-01 00:00:00'],
        // #4 Pet Store Business Manager (not SysAdmin)
        4 => ['user_account_id' => 4, 'email' => 'manager.pet@pawcarino.test', 'username' => 'mgr_pet', 'password_hash' => '$2y$10$mgrhash', 'account_status' => 'active', 'is_super_admin' => 0, 'email_verified_at' => '2026-01-01 00:00:00'],

        // Target accounts for testing
        // #20 Eligible active customer with existing CUSTOMER + LOYALTY_MEMBER roles
        20 => ['user_account_id' => 20, 'email' => 'maria.santos@example.com', 'username' => 'marias', 'password_hash' => '$2y$10$originalMariaHash', 'account_status' => 'active', 'is_super_admin' => 0, 'email_verified_at' => '2026-06-15 08:30:00'],
        // #21 Eligible active customer with an EXPIRED historical invitation (still eligible!)
        21 => ['user_account_id' => 21, 'email' => 'marco.reyes@example.com', 'username' => 'marcor', 'password_hash' => '$2y$10$originalMarcoHash', 'account_status' => 'active', 'is_super_admin' => 0, 'email_verified_at' => '2026-07-10 09:00:00'],
        // #22 Suspended customer account (ineligible)
        22 => ['user_account_id' => 22, 'email' => 'suspended.cust@example.com', 'username' => 'suspcust', 'password_hash' => '$2y$10$susphash', 'account_status' => 'suspended', 'is_super_admin' => 0, 'email_verified_at' => '2026-05-01 00:00:00'],
        // #23 Active user_account with INACTIVE customer profile (ineligible)
        23 => ['user_account_id' => 23, 'email' => 'inactive.cust@example.com', 'username' => 'inactcust', 'password_hash' => '$2y$10$inacthash', 'account_status' => 'active', 'is_super_admin' => 0, 'email_verified_at' => '2026-05-01 00:00:00'],
        // #24 Non-customer account (no customer row)
        24 => ['user_account_id' => 24, 'email' => 'nocustomer@example.com', 'username' => 'nocust', 'password_hash' => '$2y$10$nochash', 'account_status' => 'active', 'is_super_admin' => 0, 'email_verified_at' => '2026-05-01 00:00:00'],
        // #25 Privileged account (has BUSINESS_MANAGER role without employee row)
        25 => ['user_account_id' => 25, 'email' => 'privileged.acct@example.com', 'username' => 'privacct', 'password_hash' => '$2y$10$privhash', 'account_status' => 'active', 'is_super_admin' => 0, 'email_verified_at' => '2026-05-01 00:00:00'],
        // #26 Existing customer who ALREADY has an inactive employee row (ineligible)
        26 => ['user_account_id' => 26, 'email' => 'existing.emp@example.com', 'username' => 'exemp', 'password_hash' => '$2y$10$exemphash', 'account_status' => 'active', 'is_super_admin' => 0, 'email_verified_at' => '2026-05-01 00:00:00'],
        // #27 Existing customer who has an ACTIVE PENDING invitation in Pet Store (unit 1)
        27 => ['user_account_id' => 27, 'email' => 'pending.invite@example.com', 'username' => 'pendinv', 'password_hash' => '$2y$10$pendhash', 'account_status' => 'active', 'is_super_admin' => 0, 'email_verified_at' => '2026-05-01 00:00:00'],
        // #28 Super Admin account with a customer row (must still be rejected!)
        28 => ['user_account_id' => 28, 'email' => 'super.customer@example.com', 'username' => 'supercust', 'password_hash' => '$2y$10$supchash', 'account_status' => 'active', 'is_super_admin' => 1, 'email_verified_at' => '2026-05-01 00:00:00'],
        // #29 Eligible customer with literal percent/underscore in name for wildcard-escape test
        29 => ['user_account_id' => 29, 'email' => 'literal_user@example.com', 'username' => 'lituser', 'password_hash' => '$2y$10$lithash', 'account_status' => 'active', 'is_super_admin' => 0, 'email_verified_at' => '2026-05-01 00:00:00'],
    ];

    $pdo->customers = [
        20 => ['customer_id' => 20, 'user_account_id' => 20, 'first_name' => 'Maria', 'last_name' => 'Santos', 'phone' => '0917-123-4567', 'address_line1' => '42 Acacia St', 'customer_status' => 'active'],
        21 => ['customer_id' => 21, 'user_account_id' => 21, 'first_name' => 'Marco', 'last_name' => 'Reyes', 'phone' => '0917-222-3333', 'address_line1' => '18 Pine Rd', 'customer_status' => 'active'],
        22 => ['customer_id' => 22, 'user_account_id' => 22, 'first_name' => 'Suspended', 'last_name' => 'User', 'phone' => null, 'address_line1' => null, 'customer_status' => 'active'],
        23 => ['customer_id' => 23, 'user_account_id' => 23, 'first_name' => 'Inactive', 'last_name' => 'Customer', 'phone' => null, 'address_line1' => null, 'customer_status' => 'inactive'],
        25 => ['customer_id' => 25, 'user_account_id' => 25, 'first_name' => 'Privileged', 'last_name' => 'Person', 'phone' => null, 'address_line1' => null, 'customer_status' => 'active'],
        26 => ['customer_id' => 26, 'user_account_id' => 26, 'first_name' => 'Already', 'last_name' => 'Employee', 'phone' => null, 'address_line1' => null, 'customer_status' => 'active'],
        27 => ['customer_id' => 27, 'user_account_id' => 27, 'first_name' => 'Pending', 'last_name' => 'Invitee', 'phone' => null, 'address_line1' => null, 'customer_status' => 'active'],
        28 => ['customer_id' => 28, 'user_account_id' => 28, 'first_name' => 'Super', 'last_name' => 'Customer', 'phone' => null, 'address_line1' => null, 'customer_status' => 'active'],
        29 => ['customer_id' => 29, 'user_account_id' => 29, 'first_name' => 'A_B', 'last_name' => '100%Real', 'phone' => null, 'address_line1' => null, 'customer_status' => 'active'],
    ];

    $pdo->employees = [
        2 => ['employee_id' => 2, 'user_account_id' => 2, 'business_unit_id' => 1, 'first_name' => 'Pet', 'last_name' => 'SysAdmin', 'position' => 'System Administrator', 'phone' => null, 'employee_status' => 'active'],
        3 => ['employee_id' => 3, 'user_account_id' => 3, 'business_unit_id' => 2, 'first_name' => 'Vet', 'last_name' => 'SysAdmin', 'position' => 'System Administrator', 'phone' => null, 'employee_status' => 'active'],
        4 => ['employee_id' => 4, 'user_account_id' => 4, 'business_unit_id' => 1, 'first_name' => 'Pet', 'last_name' => 'Manager', 'position' => 'Business Manager — Pet Store', 'phone' => null, 'employee_status' => 'active'],
        26 => ['employee_id' => 26, 'user_account_id' => 26, 'business_unit_id' => 1, 'first_name' => 'Already', 'last_name' => 'Employee', 'position' => 'Receptionist', 'phone' => null, 'employee_status' => 'inactive'],
    ];

    $pdo->accountRoles = [
        ['account_role_id' => 1, 'user_account_id' => 1, 'role_id' => 1, 'business_unit_id' => 1],
        ['account_role_id' => 2, 'user_account_id' => 2, 'role_id' => 2, 'business_unit_id' => 1],
        ['account_role_id' => 3, 'user_account_id' => 3, 'role_id' => 2, 'business_unit_id' => 2],
        ['account_role_id' => 4, 'user_account_id' => 4, 'role_id' => 3, 'business_unit_id' => 1],
        // Customer #20 already holds CUSTOMER (90) + LOYALTY_MEMBER (91) + pre-existing RECEPTIONIST (4) in unit 1
        ['account_role_id' => 20, 'user_account_id' => 20, 'role_id' => 90, 'business_unit_id' => 1],
        ['account_role_id' => 21, 'user_account_id' => 20, 'role_id' => 91, 'business_unit_id' => 2],
        ['account_role_id' => 22, 'user_account_id' => 20, 'role_id' => 4, 'business_unit_id' => 1],
        // Account #25 holds privileged BUSINESS_MANAGER role
        ['account_role_id' => 25, 'user_account_id' => 25, 'role_id' => 3, 'business_unit_id' => 1],
    ];

    $pdo->invitations = [
        // Expired historical invitation for customer #21 (must NOT block direct assignment)
        301 => [
            'invitation_id' => 301,
            'user_account_id' => null,
            'employee_id' => null,
            'business_unit_id' => 1,
            'invited_email' => 'marco.reyes@example.com',
            'status' => 'expired',
            'expires_at' => '2026-11-10 00:00:00',
            'is_legacy_quarantined' => 0,
        ],
        // Active unexpired pending invitation for customer #27 in unit 1 (MUST block!)
        302 => [
            'invitation_id' => 302,
            'user_account_id' => null,
            'employee_id' => null,
            'business_unit_id' => 1,
            'invited_email' => 'pending.invite@example.com',
            'status' => 'pending',
            'expires_at' => '2026-11-25 12:00:00',
            'is_legacy_quarantined' => 0,
        ],
    ];

    return $pdo;
}

$passed = 0;
$failed = 0;

function assertTrue(bool $cond, string $msg): void
{
    if (!$cond) {
        throw new RuntimeException($msg);
    }
}

function test(string $name, callable $fn): void
{
    global $passed, $failed;
    try {
        $fn();
        $passed++;
        echo "[PASS] {$name}\n";
    } catch (Throwable $e) {
        $failed++;
        echo "[FAIL] {$name}: {$e->getMessage()}\n";
    }
}

$fixedNow = strtotime('2026-11-20 12:00:00 UTC');

echo "=== Stage 3: Existing-Customer Direct Assignment & Lookup Tests ===\n\n";

test('Eligible existing customer lookup returns minimal fields, filters ineligible accounts, bounds results, escapes wildcards, and avoids enumeration', function () use ($fixedNow) {
    $pdo = makeDirectAssignmentFixture();
    $svc = new ExistingCustomerEmployeeAssignmentService($pdo, fn(): int => $fixedNow);

    // Search by name & email finds eligible customer #20
    $byName = $svc->searchEligibleCustomers(2, 1, 'Maria Santos');
    assertTrue($byName['ok'] === true && $byName['status'] === 200 && count($byName['customers']) === 1, 'Must find eligible customer Maria Santos');
    $row = $byName['customers'][0];
    $keys = array_keys($row);
    sort($keys);
    assertTrue($keys === ['customer_id', 'email', 'full_name', 'user_account_id'], 'Lookup must expose ONLY minimal identifying keys, got: ' . json_encode($keys));
    assertTrue($row['user_account_id'] === 20 && $row['full_name'] === 'Maria Santos' && $row['email'] === 'maria.santos@example.com', 'Minimal fields must match');

    // Customer #21 with only an EXPIRED historical invitation is still eligible
    $byExpiredHist = $svc->searchEligibleCustomers(2, 1, 'marco.reyes@example.com');
    assertTrue($byExpiredHist['ok'] === true && count($byExpiredHist['customers']) === 1 && $byExpiredHist['customers'][0]['user_account_id'] === 21, 'Expired historical invitation must not hide eligible customer');

    // Ineligible accounts are excluded identically (non-enumerating empty results)
    foreach ([
        'suspended.cust@example.com',
        'inactive.cust@example.com',
        'nocustomer@example.com',
        'privileged.acct@example.com',
        'existing.emp@example.com',
        'pending.invite@example.com',
        'super.customer@example.com',
        'nonexistent.person@example.com',
    ] as $blockedQuery) {
        $res = $svc->searchEligibleCustomers(2, 1, $blockedQuery);
        assertTrue($res['ok'] === true && $res['status'] === 200 && $res['customers'] === [], "Query '{$blockedQuery}' must return non-enumerating empty list");
    }

    // Short query (< 2 chars) returns empty; overly long (> 100 chars) returns 422
    $short = $svc->searchEligibleCustomers(2, 1, 'a');
    assertTrue($short['ok'] === true && $short['customers'] === [], 'Single-char query must return empty');
    $tooLong = $svc->searchEligibleCustomers(2, 1, str_repeat('a', 101));
    assertTrue($tooLong['ok'] === false && $tooLong['status'] === 422, 'Query > 100 chars must return 422');

    // Wildcard escaping: searching "100%" only matches literal_user (#29), NOT every customer
    $wild = $svc->searchEligibleCustomers(2, 1, '100%');
    assertTrue($wild['ok'] === true && count($wild['customers']) === 1 && $wild['customers'][0]['user_account_id'] === 29, 'LIKE wildcards must be escaped');

    // Result count bounded to max 10 even if 15 eligible customers match
    for ($i = 1; $i <= 15; $i++) {
        $uid = 400 + $i;
        $pdo->users[$uid] = [
            'user_account_id' => $uid,
            'email' => "bulk.match{$i}@example.com",
            'username' => "bulk{$i}",
            'password_hash' => '$2y$10$h',
            'account_status' => 'active',
            'is_super_admin' => 0,
            'email_verified_at' => '2026-01-01 00:00:00',
        ];
        $pdo->customers[$uid] = [
            'customer_id' => $uid,
            'user_account_id' => $uid,
            'first_name' => 'BulkMatch',
            'last_name' => sprintf('User%02d', $i),
            'phone' => null,
            'customer_status' => 'active',
        ];
    }
    $bounded = $svc->searchEligibleCustomers(2, 1, 'BulkMatch', 50);
    assertTrue($bounded['ok'] === true && count($bounded['customers']) === 10, 'Lookup must cap results at 10');
});

test('Unauthorized actors and cross-unit business-unit requests are denied 403 on lookup and direct assignment', function () use ($fixedNow) {
    $pdo = makeDirectAssignmentFixture();
    $svc = new ExistingCustomerEmployeeAssignmentService($pdo, fn(): int => $fixedNow);

    // Cross-unit SysAdmin (#3 Vet Clinic targeting unit 1 Pet Store), Business Manager (#4), regular customer (#20)
    foreach ([3, 4, 20] as $badActor) {
        $l = $svc->searchEligibleCustomers($badActor, 1, 'Maria');
        assertTrue($l['ok'] === false && $l['status'] === 403, "Actor #{$badActor} lookup in unit 1 must return 403");

        $a = $svc->assignExistingCustomerToUnit($badActor, 1, [
            'user_account_id' => 20,
            'business_unit_id' => 1,
            'position' => 'Delivery Personnel',
            'roles' => ['DELIVERY_PERSONNEL'],
        ]);
        assertTrue($a['ok'] === false && $a['status'] === 403, "Actor #{$badActor} assign in unit 1 must return 403");
    }

    // Authorized Pet Store SysAdmin (#2) submitting mismatched business_unit_id = 2 -> 403
    $mismatch = $svc->assignExistingCustomerToUnit(2, 1, [
        'user_account_id' => 20,
        'business_unit_id' => 2,
        'position' => 'Delivery Personnel',
        'roles' => ['DELIVERY_PERSONNEL'],
    ]);
    assertTrue($mismatch['ok'] === false && $mismatch['status'] === 403, 'Submitted mismatched business_unit_id must return 403');
    assertTrue(count($pdo->auditLogs) === 0, 'Denied attempts must write zero audit logs');
});

test('Rejects suspended, inactive, non-customer, privileged/Super Admin, existing employee, active pending invitation, and invalid position/role inputs without mutations', function () use ($fixedNow) {
    $pdo = makeDirectAssignmentFixture();
    $svc = new ExistingCustomerEmployeeAssignmentService($pdo, fn(): int => $fixedNow);

    $origUsers = $pdo->users;
    $origCustomers = $pdo->customers;
    $origEmployees = $pdo->employees;
    $origRoles = $pdo->accountRoles;
    $origInvs = $pdo->invitations;

    // 1. Suspended account (#22) -> 409
    $rSusp = $svc->assignExistingCustomerToUnit(2, 1, ['user_account_id' => 22, 'position' => 'Receptionist', 'roles' => ['RECEPTIONIST']]);
    assertTrue(!$rSusp['ok'] && $rSusp['status'] === 409, 'Suspended account must fail 409');

    // 2. Inactive customer profile (#23) -> 422
    $rInact = $svc->assignExistingCustomerToUnit(2, 1, ['user_account_id' => 23, 'position' => 'Receptionist', 'roles' => ['RECEPTIONIST']]);
    assertTrue(!$rInact['ok'] && $rInact['status'] === 422, 'Inactive customer must fail 422');

    // 3. Non-customer account (#24) -> 422
    $rNoCust = $svc->assignExistingCustomerToUnit(2, 1, ['user_account_id' => 24, 'position' => 'Receptionist', 'roles' => ['RECEPTIONIST']]);
    assertTrue(!$rNoCust['ok'] && $rNoCust['status'] === 422, 'Non-customer account must fail 422');

    // 4. Privileged system/manager account (#25) and Super Admin (#1, #28) -> 422
    $rPriv = $svc->assignExistingCustomerToUnit(2, 1, ['user_account_id' => 25, 'position' => 'Receptionist', 'roles' => ['RECEPTIONIST']]);
    $rSuper1 = $svc->assignExistingCustomerToUnit(2, 1, ['user_account_id' => 1, 'position' => 'Receptionist', 'roles' => ['RECEPTIONIST']]);
    $rSuper28 = $svc->assignExistingCustomerToUnit(2, 1, ['user_account_id' => 28, 'position' => 'Receptionist', 'roles' => ['RECEPTIONIST']]);
    assertTrue(!$rPriv['ok'] && $rPriv['status'] === 422, 'Privileged account must fail 422');
    assertTrue(!$rSuper1['ok'] && $rSuper1['status'] === 422 && !$rSuper28['ok'] && $rSuper28['status'] === 422, 'Super Admin account must fail 422');

    // 5. Existing employee (#26, even inactive employee_status) -> 409
    $rEmp = $svc->assignExistingCustomerToUnit(2, 1, ['user_account_id' => 26, 'position' => 'Receptionist', 'roles' => ['RECEPTIONIST']]);
    assertTrue(!$rEmp['ok'] && $rEmp['status'] === 409, 'Existing employee must fail 409');

    // 6. Active pending invitation conflict (#27) -> 409
    $rPend = $svc->assignExistingCustomerToUnit(2, 1, ['user_account_id' => 27, 'position' => 'Receptionist', 'roles' => ['RECEPTIONIST']]);
    assertTrue(!$rPend['ok'] && $rPend['status'] === 409 && str_contains((string)($rPend['errors']['user_account_id'] ?? ''), 'pending employee invitation'), 'Active pending invitation must fail 409');

    // 7. Arbitrary typed email string instead of selected account ID -> 422
    $rRawEmail = $svc->assignExistingCustomerToUnit(2, 1, ['user_account_id' => 'maria.santos@example.com', 'position' => 'Receptionist', 'roles' => ['RECEPTIONIST']]);
    assertTrue(!$rRawEmail['ok'] && $rRawEmail['status'] === 422 && isset($rRawEmail['errors']['user_account_id']), 'Arbitrary email string must not be accepted as account selection');

    // 8. Inactive position, wrong-unit position, SUPER_ADMINISTRATOR role, cross-unit role -> 422
    $rBadPos1 = $svc->assignExistingCustomerToUnit(2, 1, ['user_account_id' => 20, 'position' => 'Retired Clerk', 'roles' => ['RECEPTIONIST']]);
    $rBadPos2 = $svc->assignExistingCustomerToUnit(2, 1, ['user_account_id' => 20, 'position' => 'Veterinarian (DVM)', 'roles' => ['RECEPTIONIST']]);
    $rSuperRole = $svc->assignExistingCustomerToUnit(2, 1, ['user_account_id' => 20, 'position' => 'Receptionist', 'roles' => ['SUPER_ADMINISTRATOR']]);
    $rSuperRoleId = $svc->assignExistingCustomerToUnit(2, 1, ['user_account_id' => 20, 'position' => 'Receptionist', 'roles' => ['1']]);
    $rCrossRole = $svc->assignExistingCustomerToUnit(2, 1, ['user_account_id' => 20, 'position' => 'Receptionist', 'roles' => ['VETERINARIAN_WORKSPACE']]);
    $rCrossRoleId = $svc->assignExistingCustomerToUnit(2, 1, ['user_account_id' => 20, 'position' => 'Receptionist', 'roles' => ['7']]);
    assertTrue(!$rBadPos1['ok'] && $rBadPos1['status'] === 422 && isset($rBadPos1['errors']['position']), 'Inactive position must fail 422');
    assertTrue(!$rBadPos2['ok'] && $rBadPos2['status'] === 422 && isset($rBadPos2['errors']['position']), 'Other-unit position must fail 422');
    assertTrue(!$rSuperRole['ok'] && $rSuperRole['status'] === 422 && isset($rSuperRole['errors']['roles']), 'SUPER_ADMINISTRATOR role must fail 422');
    assertTrue(!$rSuperRoleId['ok'] && $rSuperRoleId['status'] === 422 && isset($rSuperRoleId['errors']['roles']), 'SUPER_ADMINISTRATOR role ID must fail 422');
    assertTrue(!$rCrossRole['ok'] && $rCrossRole['status'] === 422 && isset($rCrossRole['errors']['roles']), 'Cross-unit role must fail 422');
    assertTrue(!$rCrossRoleId['ok'] && $rCrossRoleId['status'] === 422 && isset($rCrossRoleId['errors']['roles']), 'Cross-unit role ID must fail 422');

    // 9. Forged non-assignable existing roles (e.g., CUSTOMER / LOYALTY_MEMBER by name or role_id, solo or mixed with valid roles) -> 422
    $rForgedCustName = $svc->assignExistingCustomerToUnit(2, 1, ['user_account_id' => 20, 'position' => 'Receptionist', 'roles' => ['CUSTOMER']]);
    $rForgedCustId = $svc->assignExistingCustomerToUnit(2, 1, ['user_account_id' => 20, 'position' => 'Receptionist', 'roles' => ['90']]);
    $rForgedMixed = $svc->assignExistingCustomerToUnit(2, 1, ['user_account_id' => 20, 'position' => 'Receptionist', 'roles' => ['RECEPTIONIST', 'CUSTOMER']]);
    $rForgedLoyaltyName = $svc->assignExistingCustomerToUnit(2, 1, ['user_account_id' => 20, 'position' => 'Receptionist', 'roles' => ['LOYALTY_MEMBER']]);
    $rForgedLoyaltyId = $svc->assignExistingCustomerToUnit(2, 1, ['user_account_id' => 20, 'position' => 'Receptionist', 'roles' => ['91']]);
    assertTrue(!$rForgedCustName['ok'] && $rForgedCustName['status'] === 422 && isset($rForgedCustName['errors']['roles']), 'Forged CUSTOMER role name must be rejected 422');
    assertTrue(!$rForgedCustId['ok'] && $rForgedCustId['status'] === 422 && isset($rForgedCustId['errors']['roles']), 'Forged CUSTOMER role ID (90) must be rejected 422');
    assertTrue(!$rForgedMixed['ok'] && $rForgedMixed['status'] === 422 && isset($rForgedMixed['errors']['roles']), 'Mixed valid + forged CUSTOMER role must be rejected 422');
    assertTrue(!$rForgedLoyaltyName['ok'] && $rForgedLoyaltyName['status'] === 422 && isset($rForgedLoyaltyName['errors']['roles']), 'Forged LOYALTY_MEMBER role name must be rejected 422');
    assertTrue(!$rForgedLoyaltyId['ok'] && $rForgedLoyaltyId['status'] === 422 && isset($rForgedLoyaltyId['errors']['roles']), 'Forged LOYALTY_MEMBER role ID (91) must be rejected 422');

    // Assert zero mutations and zero leaked locks across all rejections
    assertTrue(
        $pdo->users === $origUsers
        && $pdo->customers === $origCustomers
        && $pdo->employees === $origEmployees
        && $pdo->accountRoles === $origRoles
        && $pdo->invitations === $origInvs
        && count($pdo->auditLogs) === 0
        && empty($pdo->advisoryLocks),
        'All rejected attempts must leave database state untouched and release all advisory locks'
    );
});

test('Successful direct assignment preserves user_account, customer, and all existing roles, inserts only missing roles, records audit, uses shared pc_em_ lock, and sends zero email', function () use ($fixedNow) {
    $pdo = makeDirectAssignmentFixture();
    $svc = new ExistingCustomerEmployeeAssignmentService($pdo, fn(): int => $fixedNow);

    // Structural confirmation: service has no MailService or invitation insert dependency
    $svcSrc = (string)file_get_contents(dirname(__DIR__) . '/app/Services/ExistingCustomerEmployeeAssignmentService.php');
    assertTrue(!str_contains($svcSrc, 'MailService') && !str_contains($svcSrc, 'INSERT INTO employee_invitation'), 'Direct assignment service must never reference MailService or insert employee_invitation');

    $origUser20 = $pdo->users[20];
    $origCust20 = $pdo->customers[20];
    $origUserCount = count($pdo->users);
    $origCustCount = count($pdo->customers);
    $origInvCount = count($pdo->invitations);

    // Customer #20 already holds CUSTOMER (90, unit 1), LOYALTY_MEMBER (91, unit 2), and RECEPTIONIST (4, unit 1)
    // Assign as Delivery Personnel with DELIVERY_PERSONNEL (6) + RECEPTIONIST (4, already present!)
    $res = $svc->assignExistingCustomerToUnit(2, 1, [
        'user_account_id' => 20,
        'business_unit_id' => 1,
        'position' => 'Delivery Personnel',
        'roles' => ['DELIVERY_PERSONNEL', 'RECEPTIONIST'],
    ]);

    assertTrue($res['ok'] === true && $res['status'] === 201, 'Direct assignment must succeed with 201');
    $eid = (int)$res['employee_id'];
    assertTrue($eid > 0 && isset($pdo->employees[$eid]), 'New employee row must be created');
    assertTrue(
        $pdo->employees[$eid]['user_account_id'] === 20
        && $pdo->employees[$eid]['business_unit_id'] === 1
        && $pdo->employees[$eid]['first_name'] === 'Maria'
        && $pdo->employees[$eid]['last_name'] === 'Santos'
        && $pdo->employees[$eid]['phone'] === '0917-123-4567'
        && $pdo->employees[$eid]['position'] === 'Delivery Personnel'
        && $pdo->employees[$eid]['employee_status'] === 'active',
        'Employee record must reflect customer identity and assigned unit/position'
    );

    // Zero mutations on user_account, customer, invitations, or existing roles
    assertTrue($pdo->userAccountUpdates === 0 && $pdo->customerUpdates === 0, 'Must issue zero UPDATE statements on user_account or customer');
    assertTrue($pdo->accountRoleDeletes === 0 && $pdo->accountRoleUpdates === 0, 'Must never DELETE or UPDATE existing account_role rows');
    assertTrue($pdo->users[20] === $origUser20, 'user_account password_hash, username, email, email_verified_at, account_status must be 100% unchanged');
    assertTrue($pdo->customers[20] === $origCust20, 'customer profile & history must be 100% unchanged');
    assertTrue(count($pdo->users) === $origUserCount && count($pdo->customers) === $origCustCount && count($pdo->invitations) === $origInvCount, 'Must not create new user_account, customer, or employee_invitation rows');

    // Verify existing CUSTOMER (90), LOYALTY_MEMBER (91), and RECEPTIONIST (4) preserved, plus DELIVERY_PERSONNEL (6) added once
    $roles20 = array_values(array_filter($pdo->accountRoles, static fn($ar) => (int)$ar['user_account_id'] === 20));
    $rolePairs = array_map(static fn($ar) => [(int)$ar['role_id'], (int)$ar['business_unit_id']], $roles20);
    assertTrue(in_array([90, 1], $rolePairs, true), 'Existing CUSTOMER role must be preserved');
    assertTrue(in_array([91, 2], $rolePairs, true), 'Other pre-existing legitimate role (LOYALTY_MEMBER) must be preserved');
    assertTrue(in_array([4, 1], $rolePairs, true), 'Existing RECEPTIONIST role must be preserved without duplicate insert');
    assertTrue(in_array([6, 1], $rolePairs, true), 'Missing DELIVERY_PERSONNEL role must be inserted');
    assertTrue(count($roles20) === 4 && $res['added_role_ids'] === [6], 'Only the missing role ID (6) should be newly inserted');

    // Audit event recorded inside transaction with non-sensitive details
    assertTrue(count($pdo->auditLogs) === 1, 'Exactly one audit_log entry must be recorded');
    $audit = $pdo->auditLogs[0];
    assertTrue(
        $audit['action_code'] === 'employee.assigned_existing_customer'
        && (int)$audit['actor_user_id'] === 2
        && (int)$audit['business_unit_id'] === 1
        && (int)$audit['affected_employee_id'] === $eid
        && str_contains((string)$audit['summary'], 'maria.santos@example.com')
        && str_contains((string)$audit['summary'], 'Delivery Personnel')
        && str_contains((string)$audit['summary'], 'DELIVERY_PERSONNEL')
        && !str_contains((string)$audit['summary'], '$2y$'),
        'Audit event must identify actor, account, employee, unit, position, and roles without leaking secrets'
    );

    // Advisory lock convention (pc_em_<md5(email)>) acquired & released cleanly
    $expectedLock = 'pc_em_' . md5('maria.santos@example.com');
    assertTrue($pdo->lockLog === ['GET:' . $expectedLock, 'RELEASE:' . $expectedLock] && empty($pdo->advisoryLocks), 'Must acquire and release shared pc_em_ lock on same PDO connection');

    // Canonical row-lock order verified: user_account -> customer -> employee -> employee_invitation -> account_role
    $forUpdateOrder = [];
    foreach ($pdo->sqlLog as $s) {
        if (!str_contains($s, 'FOR UPDATE')) {
            continue;
        }
        if (str_contains($s, 'FROM user_account')) {
            $forUpdateOrder[] = 'user_account';
        } elseif (str_contains($s, 'FROM customer')) {
            $forUpdateOrder[] = 'customer';
        } elseif (str_contains($s, 'FROM employee ')) {
            $forUpdateOrder[] = 'employee';
        } elseif (str_contains($s, 'FROM employee_invitation')) {
            $forUpdateOrder[] = 'employee_invitation';
        } elseif (str_contains($s, 'FROM account_role')) {
            $forUpdateOrder[] = 'account_role';
        }
    }
    assertTrue(
        $forUpdateOrder === ['user_account', 'customer', 'employee', 'employee_invitation', 'account_role'],
        'Row-lock order must follow canonical deadlock-free sequence, got: ' . json_encode($forUpdateOrder)
    );

    // Duplicate sequential assignment attempt immediately fails closed with 409
    $dup = $svc->assignExistingCustomerToUnit(2, 1, [
        'user_account_id' => 20,
        'position' => 'Receptionist',
        'roles' => ['RECEPTIONIST'],
    ]);
    assertTrue(!$dup['ok'] && $dup['status'] === 409, 'Second assignment attempt for same customer must fail 409');

    // Valid unit role submitted by numeric role_id ('5' = INVENTORY_MANAGER) plus auto position role (DELIVERY_PERSONNEL) succeeds on customer #21
    $byIdRes = $svc->assignExistingCustomerToUnit(2, 1, [
        'user_account_id' => 21,
        'business_unit_id' => 1,
        'position' => 'Delivery Personnel',
        'roles' => ['5'],
    ]);
    assertTrue(
        $byIdRes['ok'] === true
        && $byIdRes['status'] === 201
        && in_array('DELIVERY_PERSONNEL', $byIdRes['roles'], true)
        && in_array('INVENTORY_MANAGER', $byIdRes['roles'], true),
        'Valid assignable role ID (5) plus automatic position role (DELIVERY_PERSONNEL) must succeed'
    );
});

test('Transaction atomicity: failures during account_role insert or audit_log insert roll back all changes and release advisory lock', function () use ($fixedNow) {
    // 1. Fail on account_role insert -> rolls back employee row
    $pdo1 = makeDirectAssignmentFixture();
    $pdo1->failOnSqlSubstring = 'INSERT INTO account_role';
    $svc1 = new ExistingCustomerEmployeeAssignmentService($pdo1, fn(): int => $fixedNow);
    $empCountBefore1 = count($pdo1->employees);
    $roleCountBefore1 = count($pdo1->accountRoles);

    $r1 = $svc1->assignExistingCustomerToUnit(2, 1, [
        'user_account_id' => 21,
        'position' => 'Delivery Personnel',
        'roles' => ['DELIVERY_PERSONNEL'],
    ]);
    assertTrue(!$r1['ok'] && $r1['status'] === 500 && $pdo1->rollbackCount === 1 && !$pdo1->inTransaction(), 'Role insert failure must roll back cleanly');
    assertTrue(count($pdo1->employees) === $empCountBefore1 && count($pdo1->accountRoles) === $roleCountBefore1 && count($pdo1->auditLogs) === 0, 'No partial employee or role rows after role insert failure');
    assertTrue(empty($pdo1->advisoryLocks), 'Advisory lock must be released in finally after role insert failure');

    // 2. Fail on audit_log insert -> rolls back employee AND account_role rows
    $pdo2 = makeDirectAssignmentFixture();
    $pdo2->failOnSqlSubstring = 'INSERT INTO audit_log';
    $svc2 = new ExistingCustomerEmployeeAssignmentService($pdo2, fn(): int => $fixedNow);
    $empCountBefore2 = count($pdo2->employees);
    $roleCountBefore2 = count($pdo2->accountRoles);

    $r2 = $svc2->assignExistingCustomerToUnit(2, 1, [
        'user_account_id' => 21,
        'position' => 'Delivery Personnel',
        'roles' => ['DELIVERY_PERSONNEL'],
    ]);
    assertTrue(!$r2['ok'] && $r2['status'] === 500 && $pdo2->rollbackCount === 1 && !$pdo2->inTransaction(), 'Audit insert failure must roll back cleanly');
    assertTrue(count($pdo2->employees) === $empCountBefore2 && count($pdo2->accountRoles) === $roleCountBefore2 && count($pdo2->auditLogs) === 0, 'No partial employee or role rows after audit insert failure');
    assertTrue(empty($pdo2->advisoryLocks), 'Advisory lock must be released in finally after audit insert failure');
});

test('Concurrency protection: busy pc_em_ lock returns 503 and duplicate-key race (SQLSTATE 23000) rolls back cleanly with 409', function () use ($fixedNow) {
    // 1. Busy advisory lock (e.g. concurrent invitation creation or assignment)
    $pdoBusy = makeDirectAssignmentFixture();
    $pdoBusy->forceLockBusyName = 'pc_em_' . md5('marco.reyes@example.com');
    $svcBusy = new ExistingCustomerEmployeeAssignmentService($pdoBusy, fn(): int => $fixedNow);
    $resBusy = $svcBusy->assignExistingCustomerToUnit(2, 1, [
        'user_account_id' => 21,
        'position' => 'Receptionist',
        'roles' => ['RECEPTIONIST'],
    ]);
    assertTrue(!$resBusy['ok'] && $resBusy['status'] === 503, 'Busy pc_em_ advisory lock must fail closed with 503');
    assertTrue(count($pdoBusy->auditLogs) === 0 && !$pdoBusy->inTransaction(), 'No writes on busy lock');

    // 2. Concurrent unique constraint violation (SQLSTATE 23000) on INSERT INTO employee
    $pdoRace = makeDirectAssignmentFixture();
    $pdoRace->failOnSqlSubstring = 'INSERT INTO employee';
    $pdoRace->failSqlState = '23000';
    $svcRace = new ExistingCustomerEmployeeAssignmentService($pdoRace, fn(): int => $fixedNow);
    $resRace = $svcRace->assignExistingCustomerToUnit(2, 1, [
        'user_account_id' => 21,
        'position' => 'Receptionist',
        'roles' => ['RECEPTIONIST'],
    ]);
    assertTrue(!$resRace['ok'] && $resRace['status'] === 409 && $pdoRace->rollbackCount === 1 && empty($pdoRace->advisoryLocks), 'Unique constraint race must roll back, return 409, and release advisory lock');
});

test('Routes, controller authorization/CSRF/throttle contracts, and modal UI clearly separate Invite New Employee vs Assign Existing Customer', function () {
    $indexSrc = (string)file_get_contents(dirname(__DIR__) . '/public/index.php');
    foreach ([
        "'/sysadmin/employees/eligible-customers', 'SysAdminController', 'searchEligibleCustomers'",
        "'/sysadmin/units/{id}/employees/eligible-customers', 'SysAdminController', 'searchEligibleCustomers'",
        "'/sysadmin/employees/assign-existing', 'SysAdminController', 'assignExistingCustomer'",
        "'/sysadmin/units/{id}/employees/assign-existing', 'SysAdminController', 'assignExistingCustomer'",
    ] as $routeNeedle) {
        assertTrue(str_contains($indexSrc, $routeNeedle), "public/index.php missing route: {$routeNeedle}");
    }

    $ctrlSrc = (string)file_get_contents(dirname(__DIR__) . '/app/Controllers/SysAdminController.php');
    assertTrue(str_contains($ctrlSrc, 'function searchEligibleCustomers(') && str_contains($ctrlSrc, '_eligible_customer_lookup_ts') && str_contains($ctrlSrc, 'http_response_code(429)'), 'searchEligibleCustomers must enforce session throttling');
    assertTrue(str_contains($ctrlSrc, 'function assignExistingCustomer(') && str_contains($ctrlSrc, 'ExistingCustomerEmployeeAssignmentService'), 'assignExistingCustomer must delegate to ExistingCustomerEmployeeAssignmentService');

    // Live render of _pet_employee_modal.php verifying both tabs, disabled submits, CSRF, and non-email copy
    $pdo = makeDirectAssignmentFixture();
    $ref = new ReflectionProperty(Database::class, 'pdo');
    $ref->setAccessible(true);
    $ref->setValue(null, $pdo);
    $_SESSION = ['user_id' => 2, 'csrf' => 'modal-test-csrf'];

    try {
        $unitId = 1;
        $unitName = 'Pet Store';
        $unitQuery = '';
        $isSuper = false;
        $positions = [
            ['position_name' => 'Receptionist'],
            ['position_name' => 'Delivery Personnel'],
        ];
        $assignableRoles = [
            ['role_id' => 4, 'role_name' => 'RECEPTIONIST', 'description' => 'Receptionist'],
            ['role_id' => 6, 'role_name' => 'DELIVERY_PERSONNEL', 'description' => 'Delivery'],
        ];
        $old = [];
        $errors = [];
        $assignOld = [];
        $assignErrors = [];
        $activeModalTab = 'invite';

        ob_start();
        require dirname(__DIR__) . '/app/Views/sysadmin/_pet_employee_modal.php';
        $html = (string)ob_get_clean();

        assertTrue(str_contains($html, 'id="add-employee-modal"') && str_contains($html, 'id="add-employee-form"'), 'Existing invite modal/form IDs must be preserved');
        assertTrue(preg_match('/id="create-emp-submit-btn"[^>]*\bdisabled\b/i', $html) === 1, 'Invite submit button must remain initially disabled');
        assertTrue(str_contains($html, 'Invite New Employee') && str_contains($html, 'Assign Existing Customer'), 'Modal must clearly distinguish Invite New Employee vs Assign Existing Customer');
        assertTrue(str_contains($html, 'action="/sysadmin/employees/assign-existing"') && str_contains($html, 'data-customer-lookup-url="/sysadmin/employees/eligible-customers"'), 'Assign form must wire lookup & direct assignment endpoints');
        assertTrue(preg_match('/id="assign-emp-submit-btn"[^>]*\bdisabled\b/i', $html) === 1, 'Assign submit button must start disabled until customer, position, and role are selected');
        assertTrue(str_contains($html, 'No invitation email is sent'), 'Assign panel must explicitly explain no invitation email or password setup occurs');
        assertTrue(substr_count($html, 'name="csrf_token"') === 2, 'Both Invite and Assign forms must include CSRF hidden field');

        // Runtime execution of SysAdminController::searchEligibleCustomers throttle (30 allowed, 31st returns 429)
        $origGet = $_GET;
        $origServer = $_SERVER;
        try {
            $_SERVER['REQUEST_METHOD'] = 'GET';
            $_SESSION = [
                'user_id' => 2,
                'employee_id' => 2,
                'base_context' => 'employee',
                'active_context' => 'employee',
                'auth_method' => 'email',
                'is_super_admin' => false,
                '_eligible_customer_lookup_ts' => array_fill(0, 30, time()),
            ];
            $_GET = ['q' => 'Maria'];
            $sysCtrl = new \App\Controllers\SysAdminController();
            // Inject authorized-unit query handling via child process to verify live 429 status without header warnings
            $appRoot = dirname(__DIR__);
            $throttleChild = <<<'PHP'
declare(strict_types=1);
$appRoot = trim((string)stream_get_contents(STDIN));
define('APP_ROOT', $appRoot);
function e(mixed $v): string { return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8'); }
require_once APP_ROOT . '/app/Core/EnvConfig.php';
require_once APP_ROOT . '/app/Core/Core.php';
require_once APP_ROOT . '/app/Models/Audit.php';
require_once APP_ROOT . '/app/Models/Units.php';
require_once APP_ROOT . '/app/Models/AdminAccountService.php';
require_once APP_ROOT . '/app/Services/EmployeeInvitationService.php';
require_once APP_ROOT . '/app/Services/ExistingCustomerEmployeeAssignmentService.php';
require_once APP_ROOT . '/app/Controllers/SysAdminController.php';

final class ThrottleStubStmt extends PDOStatement {
    private array $rows;
    private int $i = 0;
    public function __construct(array $rows) { $this->rows = $rows; }
    public function execute(?array $params = null): bool { return true; }
    public function fetch(int $mode = PDO::FETCH_DEFAULT, int $o = PDO::FETCH_ORI_NEXT, int $off = 0): mixed { return $this->rows[$this->i++] ?? false; }
    public function fetchAll(int $mode = PDO::FETCH_DEFAULT, mixed ...$args): array { return $this->rows; }
    public function fetchColumn(int $c = 0): mixed { $r = $this->fetch(); return $r === false ? false : (array_values($r)[$c] ?? false); }
}
final class ThrottleStubPdo extends PDO {
    public function __construct() {}
    public function prepare(string $sql, array $opts = []): PDOStatement|false {
        if (str_contains($sql, 'AS has_any_invitation')) {
            return new ThrottleStubStmt([['has_any_invitation' => 0, 'has_accepted_invitation' => 0]]);
        }
        if (str_contains($sql, 'is_super_admin = 1')) {
            return new ThrottleStubStmt([]);
        }
        if (str_contains($sql, "r.role_name = 'SYSTEM_ADMINISTRATOR'")) {
            return new ThrottleStubStmt([['employee_id' => 2, 'business_unit_id' => 1, 'business_unit_name' => 'Pet Store']]);
        }
        return new ThrottleStubStmt([]);
    }
}
$ref = new ReflectionProperty(\App\Core\Database::class, 'pdo');
$ref->setAccessible(true);
$ref->setValue(null, new ThrottleStubPdo());
$_SERVER['REQUEST_METHOD'] = 'GET';
$_SESSION = [
    'user_id' => 2,
    'employee_id' => 2,
    'base_context' => 'employee',
    'active_context' => 'employee',
    'auth_method' => 'email',
    'is_super_admin' => false,
    '_eligible_customer_lookup_ts' => array_fill(0, 30, time()),
];
$_GET = ['q' => 'Maria'];
ob_start();
(new \App\Controllers\SysAdminController())->searchEligibleCustomers();
$body = (string)ob_get_clean();
echo json_encode(['status' => http_response_code(), 'body' => json_decode($body, true)], JSON_THROW_ON_ERROR);
PHP;
            $proc = proc_open([PHP_BINARY, '-d', 'display_errors=0', '-r', $throttleChild], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
            assertTrue(is_resource($proc), 'Throttle verification child process must start');
            fwrite($pipes[0], $appRoot);
            fclose($pipes[0]);
            $out = (string)stream_get_contents($pipes[1]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            $exitCode = proc_close($proc);
            $decoded = json_decode($out, true, 512, JSON_THROW_ON_ERROR);
            assertTrue($exitCode === 0 && (int)$decoded['status'] === 429 && ($decoded['body']['ok'] ?? true) === false, 'Lookup endpoint must enforce HTTP 429 when session search throttle is exceeded');
        } finally {
            $_GET = $origGet;
            $_SERVER = $origServer;
        }
    } finally {
        $_SESSION = [];
        $ref->setValue(null, null);
    }
});

test('Priority 3 guidance: main login view and direct assignment flash clarify email vs username behavior without altering credentials', function () {
    $origSession = $_SESSION;
    try {
        $_SESSION = ['csrf' => bin2hex(random_bytes(16))];
        $email = '';
        $emailUnlocked = false;
        $errors = [];

        ob_start();
        require dirname(__DIR__) . '/app/Views/auth/login.php';
        $loginHtml = (string)ob_get_clean();

        assertTrue(str_contains($loginHtml, '<section class="auth-shell">') && str_contains($loginHtml, '<div class="auth-card">'), 'Main login view must preserve .auth-shell and .auth-card structure');
        assertTrue(str_contains($loginHtml, '<p class="muted auth-lead">'), 'Main login view must use existing .muted.auth-lead helper styling');
        assertTrue(stripos($loginHtml, 'email address') !== false && stripos($loginHtml, 'authorized employee workspace') !== false, 'Main login view must explain that employees must sign in with email to access their authorized employee workspace');
        assertTrue(stripos($loginHtml, 'username') !== false && stripos($loginHtml, 'customer-only session') !== false, 'Main login view must explain that username login always creates a customer-only session');
        assertTrue(stripos($loginHtml, 'switch to the customer interface') !== false, 'Main login view must explain that employees can still access the customer interface after email login');
    } finally {
        $_SESSION = $origSession;
    }

    $sysCtrl = (string)file_get_contents(dirname(__DIR__) . '/app/Controllers/SysAdminController.php');
    assertTrue(
        str_contains($sysCtrl, 'Existing login credentials and customer history remain unchanged')
        && str_contains($sysCtrl, 'sign in with their email address to access employee workspaces')
        && str_contains($sysCtrl, 'username login remains customer-only'),
        'Direct existing-customer assignment success flash must state that existing credentials remain unchanged and employee access requires email login'
    );
});

echo "\nResults: {$passed} passed, {$failed} failed.\n";
exit($failed === 0 ? 0 : 1);
