<?php
declare(strict_types=1);

/**
 * PawCariño — Employee My Profile Access Acceptance & Regression Tests (DB-Free)
 *
 * Verifies:
 *  1. Context-aware routing logic (Employee vs Customer vs Switched Customer vs Username login)
 *  2. Employee profile loading from authenticated user_account + employee + business_unit
 *  3. Employee profile updates persist only first_name, last_name, phone to own record + audit_log
 *  4. Anti-spoofing: email, position, business_unit_id, roles, statuses, and other employee IDs cannot be modified
 *  5. Validation errors (422) reject blank/overlong names and invalid phone without DB writes
 *  6. Inactive accounts, inactive employees, inactive units, missing employee records, and unaccepted invitations rejected (403)
 *  7. Super Admin without an employee record handled cleanly without errors or fabricating an employee row
 *  8. Rendered profile.php (employee, Super Admin without employee record, and customer regression)
 *  9. Controller CSRF/unauth/wallet isolation and layout employee dropdown + InterfaceSwitcher behavior
 * 10. Strictly DB-free & server-free (asserts Database::$pdo === null at completion)
 */

define('APP_ROOT', dirname(__DIR__));

require_once APP_ROOT . '/app/Core/Core.php';
require_once APP_ROOT . '/app/Models/Audit.php';
require_once APP_ROOT . '/app/Services/EmployeeInvitationService.php';
require_once APP_ROOT . '/app/Services/InterfaceSwitcherService.php';
require_once APP_ROOT . '/app/Controllers/ProfileController.php';

if (!class_exists('App\\Models\\Units', false)) {
    eval('namespace App\\Models; final class Units { public const PET_STORE = "Pet Store"; public const VET_CLINIC = "Veterinary Clinic"; public const GROOMING = "Grooming Services"; public static function petStoreId(): int { return 1; } public static function vetClinicId(): int { return 2; } public static function groomingId(): int { return 3; } }');
}

if (!function_exists('e')) {
    function e(mixed $v): string
    {
        return htmlspecialchars((string)($v ?? ''), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}

use App\Controllers\ProfileController;
use App\Core\Database;
use App\Services\InterfaceSwitcherService;

$passed = 0;
$failed = 0;
$failures = [];

function assertTrue(bool $cond, string $label): void
{
    global $passed, $failed, $failures;
    if ($cond) {
        $passed++;
    } else {
        $failed++;
        $failures[] = $label;
        echo "FAIL: {$label}\n";
    }
}

function assertSame(mixed $expected, mixed $actual, string $label): void
{
    if ($expected === $actual) {
        assertTrue(true, $label);
        return;
    }
    assertTrue(
        false,
        $label . ' (expected ' . var_export($expected, true) . ', got ' . var_export($actual, true) . ')'
    );
}

final class ProfileFakeStmt extends PDOStatement
{
    private ProfileFakePdo $pdo;
    private string $sql;
    /** @var array<int, array<string, mixed>> */
    private array $rows = [];
    private int $index = 0;
    private int $affected = 0;

    public function __construct(ProfileFakePdo $pdo, string $sql)
    {
        $this->pdo = $pdo;
        $this->sql = $sql;
    }

    public function execute(?array $params = null): bool
    {
        $res = $this->pdo->handleQuery($this->sql, $params ?? []);
        $this->rows = $res['rows'] ?? [];
        $this->affected = $res['affected'] ?? count($this->rows);
        $this->index = 0;
        return true;
    }

    public function fetch(int $mode = PDO::FETCH_DEFAULT, int $cursorOrientation = PDO::FETCH_ORI_NEXT, int $cursorOffset = 0): mixed
    {
        if (!isset($this->rows[$this->index])) {
            return false;
        }
        return $this->rows[$this->index++];
    }

    public function fetchAll(int $mode = PDO::FETCH_DEFAULT, mixed ...$args): array
    {
        $out = array_slice($this->rows, $this->index);
        $this->index = count($this->rows);
        return $out;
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
        return $this->affected;
    }
}

final class ProfileFakePdo extends PDO
{
    /** @var array<int, array<string, mixed>> */
    public array $users = [];
    /** @var array<int, array<string, mixed>> */
    public array $employees = [];
    /** @var array<int, array<string, mixed>> */
    public array $units = [];
    /** @var array<int, array<int, string>> user_account_id => list of role_names */
    public array $rolesByUser = [];
    /** @var array<int, array<int, array{status: string}>> user_account_id => invitations */
    public array $invitationsByUser = [];
    /** @var array<int, array<string, mixed>> */
    public array $auditLogs = [];
    /** @var array<int, string> */
    public array $executedSql = [];
    public int $employeeInsertCount = 0;
    public int $employeeUpdateCount = 0;

    public function __construct()
    {
        // Do not call parent::__construct() — strictly DB-free
    }

    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        return new ProfileFakeStmt($this, $query);
    }

    /**
     * @param array<int, mixed> $params
     * @return array{rows?: array<int, array<string, mixed>>, affected?: int}
     */
    public function handleQuery(string $sql, array $params): array
    {
        $norm = preg_replace('/\s+/', ' ', trim($sql)) ?? trim($sql);
        $this->executedSql[] = $norm;

        // 1. Invitation block check
        if (str_contains($norm, 'FROM employee_invitation ei_any')) {
            $uid = (int)($params[0] ?? 0);
            $invs = $this->invitationsByUser[$uid] ?? [];
            $hasAny = count($invs) > 0 ? 1 : 0;
            $hasAccepted = 0;
            foreach ($invs as $inv) {
                if (($inv['status'] ?? '') === 'accepted') {
                    $hasAccepted = 1;
                    break;
                }
            }
            return ['rows' => [[
                'has_any_invitation' => $hasAny,
                'has_accepted_invitation' => $hasAccepted,
            ]]];
        }

        // 2. Load employee profile
        if (str_contains($norm, 'FROM user_account ua LEFT JOIN employee e')) {
            $uid = (int)($params[0] ?? 0);
            $u = $this->users[$uid] ?? null;
            if ($u === null) {
                return ['rows' => []];
            }
            $emp = null;
            foreach ($this->employees as $candidate) {
                if ((int)($candidate['user_account_id'] ?? 0) === $uid) {
                    $emp = $candidate;
                    break;
                }
            }
            $unit = ($emp !== null && isset($emp['business_unit_id']))
                ? ($this->units[(int)$emp['business_unit_id']] ?? null)
                : null;
            $hasSuperRole = in_array('SUPER_ADMINISTRATOR', $this->rolesByUser[$uid] ?? [], true) ? 1 : 0;

            return ['rows' => [[
                'user_account_id' => $uid,
                'email' => $u['email'],
                'email_verified_at' => $u['email_verified_at'] ?? null,
                'account_status' => $u['account_status'] ?? 'active',
                'is_super_admin' => $u['is_super_admin'] ?? 0,
                'has_super_admin_role' => $hasSuperRole,
                'employee_id' => $emp['employee_id'] ?? null,
                'first_name' => $emp['first_name'] ?? null,
                'last_name' => $emp['last_name'] ?? null,
                'phone' => $emp['phone'] ?? null,
                'position' => $emp['position'] ?? null,
                'employee_status' => $emp['employee_status'] ?? null,
                'business_unit_id' => $emp['business_unit_id'] ?? null,
                'business_unit_name' => $unit['business_unit_name'] ?? null,
                'business_unit_status' => $unit['business_unit_status'] ?? null,
            ]]];
        }

        // 3. Update employee self-service fields
        if (str_starts_with(strtoupper($norm), 'UPDATE EMPLOYEE ')) {
            $this->employeeUpdateCount++;
            [$first, $last, $phone, $eid, $uid] = [
                (string)$params[0],
                (string)$params[1],
                $params[2],
                (int)$params[3],
                (int)$params[4],
            ];
            if (
                isset($this->employees[$eid])
                && (int)$this->employees[$eid]['user_account_id'] === $uid
                && ($this->employees[$eid]['employee_status'] ?? '') === 'active'
            ) {
                $this->employees[$eid]['first_name'] = $first;
                $this->employees[$eid]['last_name'] = $last;
                $this->employees[$eid]['phone'] = $phone;
                return ['affected' => 1];
            }
            return ['affected' => 0];
        }

        // 4. Guard against any employee fabrication
        if (str_contains(strtoupper($norm), 'INSERT') && str_contains(strtoupper($norm), 'INTO EMPLOYEE ')) {
            $this->employeeInsertCount++;
            return ['affected' => 1];
        }

        // 5. Audit log insert
        if (str_starts_with(strtoupper($norm), 'INSERT INTO AUDIT_LOG')) {
            if (str_contains($norm, 'VALUES (?, NULL,')) {
                $this->auditLogs[] = [
                    'actor_user_id' => $params[0],
                    'business_unit_id' => null,
                    'action_code' => $params[1],
                    'target_type' => $params[2],
                    'target_id' => $params[3],
                    'affected_employee_id' => $params[4],
                    'summary' => $params[5],
                    'old_value' => $params[6],
                    'new_value' => $params[7],
                ];
            } else {
                $this->auditLogs[] = [
                    'actor_user_id' => $params[0],
                    'business_unit_id' => $params[1],
                    'action_code' => $params[2],
                    'target_type' => $params[3],
                    'target_id' => $params[4],
                    'affected_employee_id' => $params[5],
                    'summary' => $params[6],
                    'old_value' => $params[7],
                    'new_value' => $params[8],
                ];
            }
            return ['affected' => 1];
        }

        throw new RuntimeException('Unexpected SQL in ProfileFakePdo: ' . $norm);
    }
}

function buildSeededPdo(): ProfileFakePdo
{
    $db = new ProfileFakePdo();
    $db->units = [
        1 => ['business_unit_id' => 1, 'business_unit_name' => 'Pet Store', 'business_unit_status' => 'active'],
        2 => ['business_unit_id' => 2, 'business_unit_name' => 'Veterinary Clinic', 'business_unit_status' => 'active'],
        3 => ['business_unit_id' => 3, 'business_unit_name' => 'Grooming Services', 'business_unit_status' => 'active'],
        4 => ['business_unit_id' => 4, 'business_unit_name' => 'Archived Unit', 'business_unit_status' => 'inactive'],
    ];

    $db->users = [
        10 => ['email' => 'stylist.grooming@vetgrpet.local', 'email_verified_at' => '2026-01-01 00:00:00', 'account_status' => 'active', 'is_super_admin' => 0],
        11 => ['email' => 'bather.grooming@vetgrpet.local', 'email_verified_at' => '2026-01-01 00:00:00', 'account_status' => 'active', 'is_super_admin' => 0],
        12 => ['email' => 'inactive.user@vetgrpet.local', 'email_verified_at' => '2026-01-01 00:00:00', 'account_status' => 'inactive', 'is_super_admin' => 0],
        13 => ['email' => 'inactive.emp@vetgrpet.local', 'email_verified_at' => '2026-01-01 00:00:00', 'account_status' => 'active', 'is_super_admin' => 0],
        14 => ['email' => 'no.emp@vetgrpet.local', 'email_verified_at' => '2026-01-01 00:00:00', 'account_status' => 'active', 'is_super_admin' => 0],
        15 => ['email' => 'inactive.unit@vetgrpet.local', 'email_verified_at' => '2026-01-01 00:00:00', 'account_status' => 'active', 'is_super_admin' => 0],
        16 => ['email' => 'invited.emp@vetgrpet.local', 'email_verified_at' => null, 'account_status' => 'active', 'is_super_admin' => 0],
        99 => ['email' => 'systemadmin@vetgrpet.local', 'email_verified_at' => '2026-01-01 00:00:00', 'account_status' => 'active', 'is_super_admin' => 1],
        98 => ['email' => 'superadmin.with.emp@vetgrpet.local', 'email_verified_at' => '2026-01-01 00:00:00', 'account_status' => 'active', 'is_super_admin' => 1],
    ];

    $db->employees = [
        100 => ['employee_id' => 100, 'user_account_id' => 10, 'business_unit_id' => 3, 'first_name' => 'Elena', 'last_name' => 'Cruz', 'phone' => '09171112222', 'position' => 'Stylist', 'employee_status' => 'active'],
        101 => ['employee_id' => 101, 'user_account_id' => 11, 'business_unit_id' => 3, 'first_name' => 'Marco', 'last_name' => 'Reyes', 'phone' => '09173334444', 'position' => 'Bather', 'employee_status' => 'active'],
        102 => ['employee_id' => 102, 'user_account_id' => 12, 'business_unit_id' => 3, 'first_name' => 'Inactive', 'last_name' => 'User', 'phone' => '09170000001', 'position' => 'Bather', 'employee_status' => 'active'],
        103 => ['employee_id' => 103, 'user_account_id' => 13, 'business_unit_id' => 3, 'first_name' => 'Former', 'last_name' => 'Worker', 'phone' => '09170000002', 'position' => 'Bather', 'employee_status' => 'inactive'],
        105 => ['employee_id' => 105, 'user_account_id' => 15, 'business_unit_id' => 4, 'first_name' => 'Archived', 'last_name' => 'Staff', 'phone' => '09170000003', 'position' => 'Receptionist', 'employee_status' => 'active'],
        106 => ['employee_id' => 106, 'user_account_id' => 16, 'business_unit_id' => 3, 'first_name' => 'Pending', 'last_name' => 'Invite', 'phone' => '09170000004', 'position' => 'Stylist', 'employee_status' => 'active'],
        198 => ['employee_id' => 198, 'user_account_id' => 98, 'business_unit_id' => 1, 'first_name' => 'Admin', 'last_name' => 'Staff', 'phone' => '09179998888', 'position' => 'Operations Director', 'employee_status' => 'active'],
    ];

    $db->invitationsByUser[16] = [['status' => 'pending']];

    return $db;
}

// =========================================================================
// 1. Context Detection Tests
// =========================================================================
assertSame(false, ProfileController::isEmployeeProfileContext([]), 'Guest session is not employee profile context');
assertSame(false, ProfileController::isEmployeeProfileContext(['user_id' => 0, 'base_context' => 'employee']), 'Zero user_id is not employee profile context');
assertSame(false, ProfileController::isEmployeeProfileContext(['user_id' => 5, 'base_context' => 'customer', 'active_context' => 'customer', 'auth_method' => 'email']), 'Customer session stays in customer profile context');
assertSame(false, ProfileController::isEmployeeProfileContext(['user_id' => 10, 'employee_id' => 100, 'base_context' => 'employee', 'active_context' => 'customer', 'auth_method' => 'email']), 'Employee switched to Customer Interface uses customer profile context');
assertSame(false, ProfileController::isEmployeeProfileContext(['user_id' => 10, 'base_context' => 'customer', 'active_context' => 'customer', 'auth_method' => 'username']), 'Employee logged in via username uses customer profile context');
assertSame(false, ProfileController::isEmployeeProfileContext(['user_id' => 10, 'base_context' => 'employee', 'active_context' => 'employee', 'auth_method' => 'username']), 'Username auth_method is never treated as employee profile context');
assertSame(true, ProfileController::isEmployeeProfileContext(['user_id' => 10, 'employee_id' => 100, 'base_context' => 'employee', 'active_context' => 'employee', 'auth_method' => 'email']), 'Authenticated employee in employee context uses employee profile');
assertSame(true, ProfileController::isEmployeeProfileContext(['user_id' => 99, 'base_context' => 'employee', 'active_context' => 'employee', 'auth_method' => 'email', 'is_super_admin' => true]), 'Super Admin without employee_id in employee context uses employee profile handler');

// =========================================================================
// 2. Employee Profile Loading Tests
// =========================================================================
$db = buildSeededPdo();
$loaded = ProfileController::loadEmployeeProfile($db, 10);
assertSame(true, $loaded['ok'], 'Active employee profile loads cleanly');
assertSame(200, $loaded['code'], 'Active employee profile returns 200');
assertSame(true, $loaded['has_employee_record'], 'Active employee has_employee_record is true');
assertSame('Elena', $loaded['profile']['first_name'], 'Loaded first_name matches employee record');
assertSame('Cruz', $loaded['profile']['last_name'], 'Loaded last_name matches employee record');
assertSame('09171112222', $loaded['profile']['phone'], 'Loaded phone matches employee record');
assertSame('stylist.grooming@vetgrpet.local', $loaded['profile']['email'], 'Loaded email matches user_account record');
assertSame('Stylist', $loaded['profile']['position'], 'Loaded position matches employee record');
assertSame(3, $loaded['profile']['business_unit_id'], 'Loaded business_unit_id matches employee record');
assertSame('Grooming Services', $loaded['profile']['business_unit_name'], 'Loaded business_unit_name matches business_unit record');

// =========================================================================
// 3. Employee Profile Update & Anti-Spoofing Tests
// =========================================================================
$db = buildSeededPdo();
$updateRes = ProfileController::updateEmployeeProfile($db, 10, [
    'first_name' => '  Elena Marie  ',
    'last_name' => '  Cruz-Santos  ',
    'phone' => ' +63 (917) 555-6677 ',
    // Attempt to spoof read-only fields & target another employee:
    'employee_id' => '101',
    'user_account_id' => '11',
    'email' => 'hacked@evil.example',
    'position' => 'Master Stylist',
    'business_unit_id' => '1',
    'business_unit_name' => 'Pet Store',
    'employee_status' => 'inactive',
    'account_status' => 'suspended',
    'is_super_admin' => '1',
    'roles' => ['SUPER_ADMINISTRATOR'],
]);
assertSame(true, $updateRes['ok'], 'Valid employee self-service update succeeds even when spoofed fields are submitted');
assertSame(1, $db->employeeUpdateCount, 'Exactly one employee UPDATE executed');
assertSame('Elena Marie', $db->employees[100]['first_name'], 'Authenticated employee first_name updated and trimmed');
assertSame('Cruz-Santos', $db->employees[100]['last_name'], 'Authenticated employee last_name updated and trimmed');
assertSame('+63 (917) 555-6677', $db->employees[100]['phone'], 'Authenticated employee phone updated and trimmed');
assertSame('Stylist', $db->employees[100]['position'], 'Spoofed position did NOT overwrite employee position');
assertSame(3, $db->employees[100]['business_unit_id'], 'Spoofed business_unit_id did NOT overwrite assigned business unit');
assertSame('active', $db->employees[100]['employee_status'], 'Spoofed employee_status did NOT alter status');
assertSame('stylist.grooming@vetgrpet.local', $db->users[10]['email'], 'Spoofed email did NOT overwrite user_account email');
assertSame('stylist.grooming@vetgrpet.local', $updateRes['profile']['email'], 'Returned profile email remains DB email');
assertSame('Stylist', $updateRes['profile']['position'], 'Returned profile position remains DB position');
assertSame('Grooming Services', $updateRes['profile']['business_unit_name'], 'Returned business_unit_name remains DB unit');
assertSame('Marco', $db->employees[101]['first_name'], 'Another employee record (101) was NOT modified');
assertSame('Reyes', $db->employees[101]['last_name'], 'Another employee last_name (101) was NOT modified');
assertSame('09173334444', $db->employees[101]['phone'], 'Another employee phone (101) was NOT modified');
assertSame(1, count($db->auditLogs), 'Employee profile update records an audit_log entry');
assertSame('employee.profile.updated', $db->auditLogs[0]['action_code'], 'Audit log action_code is employee.profile.updated');
assertSame(10, $db->auditLogs[0]['actor_user_id'], 'Audit log actor_user_id matches authenticated user');
assertSame(3, $db->auditLogs[0]['business_unit_id'], 'Audit log business_unit_id matches employee unit');
assertSame(100, $db->auditLogs[0]['affected_employee_id'], 'Audit log affected_employee_id matches authenticated employee');

// Blank phone clears phone cleanly to NULL
$clearPhone = ProfileController::updateEmployeeProfile($db, 10, [
    'first_name' => 'Elena',
    'last_name' => 'Cruz',
    'phone' => '   ',
]);
assertSame(true, $clearPhone['ok'], 'Optional blank phone is accepted');
assertSame(null, $db->employees[100]['phone'], 'Blank phone persists as NULL');

// =========================================================================
// 4. Input Validation (422) Tests
// =========================================================================
$db = buildSeededPdo();
$bad1 = ProfileController::updateEmployeeProfile($db, 10, [
    'first_name' => '   ',
    'last_name' => str_repeat('X', 101),
    'phone' => 'bad!phone',
    'email' => 'spoof@evil.test',
    'position' => 'Director',
]);
assertSame(false, $bad1['ok'], 'Invalid input fails validation');
assertSame(422, $bad1['code'], 'Validation failure returns 422');
assertTrue(isset($bad1['errors']['first_name']), 'Blank first_name produces field error');
assertTrue(isset($bad1['errors']['last_name']), 'Over-100-char last_name produces field error');
assertTrue(isset($bad1['errors']['phone']), 'Invalid phone produces field error');
assertSame(0, $db->employeeUpdateCount, 'Failed validation executes zero UPDATE statements');
assertSame(0, count($db->auditLogs), 'Failed validation writes zero audit logs');
assertSame('stylist.grooming@vetgrpet.local', $bad1['profile']['email'], 'Validation failure preserves real DB email instead of spoofed email');
assertSame('Stylist', $bad1['profile']['position'], 'Validation failure preserves real DB position instead of spoofed position');

$bad2 = ProfileController::validateEmployeeProfileInput([
    'first_name' => str_repeat('A', 101),
    'last_name' => '',
    'phone' => '123',
]);
assertSame(false, $bad2['ok'], 'Over-100-char first_name, empty last_name, and short phone fail validation');
assertTrue(isset($bad2['errors']['first_name']), 'Over-100-char first_name flagged');
assertTrue(isset($bad2['errors']['last_name']), 'Blank last_name flagged');
assertTrue(isset($bad2['errors']['phone']), 'Too-short phone flagged');

// =========================================================================
// 5. Inactive / Invalid Employee & Unaccepted Invitation Rejection Tests
// =========================================================================
$db = buildSeededPdo();
$rInactiveUser = ProfileController::loadEmployeeProfile($db, 12);
assertSame(false, $rInactiveUser['ok'], 'Inactive user_account is rejected on load');
assertSame(403, $rInactiveUser['code'], 'Inactive user_account returns 403');

$rInactiveEmp = ProfileController::loadEmployeeProfile($db, 13);
assertSame(false, $rInactiveEmp['ok'], 'Inactive employee record is rejected on load');
assertSame(403, $rInactiveEmp['code'], 'Inactive employee returns 403');

$rNoEmp = ProfileController::loadEmployeeProfile($db, 14);
assertSame(false, $rNoEmp['ok'], 'Non-Super-Admin without employee record is rejected');
assertSame(403, $rNoEmp['code'], 'Missing employee record returns 403');
assertSame(0, $db->employeeInsertCount, 'Missing employee record does NOT fabricate an employee row');

$rInactiveUnit = ProfileController::loadEmployeeProfile($db, 15);
assertSame(false, $rInactiveUnit['ok'], 'Employee in inactive business unit is rejected');
assertSame(403, $rInactiveUnit['code'], 'Inactive business unit returns 403');

$rUnacceptedInv = ProfileController::loadEmployeeProfile($db, 16);
assertSame(false, $rUnacceptedInv['ok'], 'Employee blocked by unaccepted invitation is rejected on load');
assertSame(403, $rUnacceptedInv['code'], 'Unaccepted invitation returns 403');

$rUnacceptedInvUpd = ProfileController::updateEmployeeProfile($db, 16, [
    'first_name' => 'Hacked',
    'last_name' => 'Invite',
    'phone' => '09171234567',
]);
assertSame(false, $rUnacceptedInvUpd['ok'], 'Employee blocked by unaccepted invitation cannot update profile');
assertSame(403, $rUnacceptedInvUpd['code'], 'Unaccepted invitation update returns 403');
assertSame(0, $db->employeeUpdateCount, 'Rejected employee update runs zero UPDATE queries');

// =========================================================================
// 6. Super Administrator Without Employee Record (No Errors, No Fabrication)
// =========================================================================
$db = buildSeededPdo();
$saLoad = ProfileController::loadEmployeeProfile($db, 99);
assertSame(true, $saLoad['ok'], 'Super Admin without employee record loads without error');
assertSame(200, $saLoad['code'], 'Super Admin without employee record returns 200');
assertSame(false, $saLoad['has_employee_record'], 'Super Admin without employee record reports has_employee_record = false');
assertSame(true, $saLoad['is_super_admin'], 'Super Admin flag preserved');
assertSame('systemadmin@vetgrpet.local', $saLoad['profile']['email'], 'Super Admin email displayed from user_account');
assertSame('System Administrator', $saLoad['profile']['position'], 'System Admin displays System Administrator position label');
assertSame('System-Wide', $saLoad['profile']['business_unit_name'], 'Super Admin displays System-Wide business unit label');
assertSame(0, $db->employeeInsertCount, 'Loading Super Admin profile NEVER fabricates an employee row');

$saUpdate = ProfileController::updateEmployeeProfile($db, 99, [
    'first_name' => 'Attempt',
    'last_name' => 'Edit',
    'phone' => '09171234567',
]);
assertSame(false, $saUpdate['ok'], 'Super Admin without employee record cannot fabricate an employee row via POST');
assertSame(422, $saUpdate['code'], 'Super Admin without employee record update returns 422');
assertSame(0, $db->employeeInsertCount, 'Updating Super Admin without employee record performs ZERO employee inserts');
assertSame(0, $db->employeeUpdateCount, 'Updating Super Admin without employee record performs ZERO employee updates');

// Super Admin WITH an active employee record can still update their own employee record
$saEmpUpdate = ProfileController::updateEmployeeProfile($db, 98, [
    'first_name' => 'Lead',
    'last_name' => 'Director',
    'phone' => '09178887777',
]);
assertSame(true, $saEmpUpdate['ok'], 'Super Admin with an active employee record can update own employee profile');
assertSame('Lead', $db->employees[198]['first_name'], 'Super Admin employee record updated cleanly');

// =========================================================================
// 7. Rendered View Tests (app/Views/profile.php)
// =========================================================================
$_SESSION = ['csrf' => 'test-csrf-token-value'];

// 7a. Employee profile view
$renderView = static function (array $vars): string {
    extract($vars, EXTR_SKIP);
    ob_start();
    require APP_ROOT . '/app/Views/profile.php';
    return (string)ob_get_clean();
};

$empHtml = $renderView([
    'isEmployeeProfile' => true,
    'hasEmployeeRecord' => true,
    'emp' => $loaded['profile'],
    'errors' => [],
]);
assertTrue(str_contains($empHtml, '<h1>My Profile</h1>'), 'Employee profile view renders My Profile heading');
assertTrue(str_contains($empHtml, 'stylist.grooming@vetgrpet.local'), 'Employee profile view displays email');
assertTrue(str_contains($empHtml, 'Stylist'), 'Employee profile view displays position');
assertTrue(str_contains($empHtml, 'Grooming Services'), 'Employee profile view displays assigned business unit');
assertTrue(str_contains($empHtml, 'name="first_name"'), 'Employee profile view includes editable first_name');
assertTrue(str_contains($empHtml, 'name="last_name"'), 'Employee profile view includes editable last_name');
assertTrue(str_contains($empHtml, 'name="phone"'), 'Employee profile view includes editable phone');
assertTrue(str_contains($empHtml, 'name="csrf_token"'), 'Employee profile form includes CSRF hidden field');
assertTrue(!str_contains($empHtml, 'name="email"'), 'Employee profile view does NOT make email editable');
assertTrue(!str_contains($empHtml, 'name="position"'), 'Employee profile view does NOT make position editable');
assertTrue(!str_contains($empHtml, 'name="business_unit_id"'), 'Employee profile view does NOT make business_unit editable');
assertTrue(!str_contains($empHtml, 'Default delivery address'), 'Employee profile view does NOT show customer delivery address section');
assertTrue(!str_contains($empHtml, 'address_line1'), 'Employee profile view does NOT render delivery address inputs');
assertTrue(!str_contains($empHtml, 'Linked Payment Accounts'), 'Employee profile view does NOT show customer Linked Payment Accounts');
assertTrue(!str_contains($empHtml, '/profile/wallets'), 'Employee profile view does NOT render wallet update form');
assertTrue(!str_contains($empHtml, 'GCash') && !str_contains($empHtml, 'Maya'), 'Employee profile view does NOT expose GCash or Maya wallets');

// 7b. Super Admin without employee record view
$saHtml = $renderView([
    'isEmployeeProfile' => true,
    'hasEmployeeRecord' => false,
    'emp' => $saLoad['profile'],
    'errors' => [],
]);
assertTrue(str_contains($saHtml, 'systemadmin@vetgrpet.local'), 'Super Admin view displays email');
assertTrue(str_contains($saHtml, 'System Administrator'), 'System Admin view displays role label');
assertTrue(str_contains($saHtml, 'System-Wide'), 'Super Admin view displays System-Wide business unit');
assertTrue(!str_contains($saHtml, '<form method="post" action="/profile"'), 'Super Admin without employee record does NOT render employee edit form');
assertTrue(!str_contains($saHtml, 'Linked Payment Accounts'), 'Super Admin view does NOT render customer wallets');

// 7c. Customer profile view regression
$custHtml = $renderView([
    'c' => [
        'email' => 'customer@example.com',
        'email_verified_at' => '2026-01-01 00:00:00',
        'first_name' => 'Jane',
        'middle_name' => 'M',
        'last_name' => 'Doe',
        'phone' => '09171234567',
        'address_line1' => '123 Main St',
        'address_line2' => '',
        'city' => 'Manila',
        'province' => 'Metro Manila',
        'postal_code' => '1000',
        'gcash_mobile' => '09171234567',
        'gcash_verified' => 1,
        'maya_mobile' => null,
        'maya_verified' => 0,
    ],
    'errors' => [],
]);
assertTrue(str_contains($custHtml, '<h1>Your profile</h1>'), 'Customer profile view retains Your profile heading');
assertTrue(str_contains($custHtml, 'Default delivery address'), 'Customer profile view retains Default delivery address');
assertTrue(str_contains($custHtml, 'name="address_line1"'), 'Customer profile view retains address_line1 input');
assertTrue(str_contains($custHtml, 'Linked Payment Accounts'), 'Customer profile view retains Linked Payment Accounts');
assertTrue(str_contains($custHtml, 'action="/profile/wallets"'), 'Customer profile view retains wallet form');
assertTrue(str_contains($custHtml, 'GCash') && str_contains($custHtml, 'Maya'), 'Customer profile view retains GCash and Maya');

// =========================================================================
// 8. Layout & Interface Switcher Integration Checks
// =========================================================================
$multiRoleCtx = [
    'uid' => 10,
    'is_super_admin' => false,
    'account_active' => true,
    'employee_active' => true,
    'employee_id' => 100,
    'emp_unit_id' => 3,
    'emp_unit_name' => 'Grooming Services',
    'position' => 'Stylist',
    'first_name' => 'Elena',
    'last_name' => 'Cruz',
    'active_units' => [
        1 => ['id' => 1, 'name' => 'Pet Store'],
        2 => ['id' => 2, 'name' => 'Veterinary Clinic'],
        3 => ['id' => 3, 'name' => 'Grooming Services'],
    ],
    'roles_by_unit' => [
        3 => ['SALON_WORKER' => true, 'BUSINESS_MANAGER' => true],
    ],
    'sysadmin_units' => [],
    'bm_units' => [3],
    'im_units' => [],
    'role_rows' => [
        ['role_name' => 'SALON_WORKER', 'business_unit_id' => 3],
        ['role_name' => 'BUSINESS_MANAGER', 'business_unit_id' => 3],
    ],
];
$menuOnEmployeeProfile = InterfaceSwitcherService::buildAuthorizedMenu(
    $multiRoleCtx,
    '/profile',
    'employee',
    true, // $isWorkspaceRoute is true because $isEmployeeProfileRoute is true
    3,
    false,
    'grooming-salon-worker'
);
$customerEntry = null;
$groomingEntry = null;
foreach ($menuOnEmployeeProfile as $entry) {
    if (($entry['id'] ?? '') === 'customer') {
        $customerEntry = $entry;
    }
    if (($entry['id'] ?? '') === 'grooming') {
        $groomingEntry = $entry;
    }
}
assertTrue($customerEntry !== null && $customerEntry['active'] === false, 'Customer Interface is NOT falsely marked active when employee views /profile in employee context');
assertTrue($groomingEntry !== null && count($groomingEntry['units']) === 2, 'Multi-interface employee retains all authorized interfaces in Switch Interface on /profile');

$layoutSrc = file_get_contents(APP_ROOT . '/app/Views/layout.php') ?: '';
assertTrue(str_contains($layoutSrc, '$isEmployeeProfileRoute'), 'layout.php detects $isEmployeeProfileRoute');
assertTrue(str_contains($layoutSrc, '|| $isEmployeeProfileRoute;'), 'layout.php treats employee /profile as workspace route so Cart is hidden and My Pets is excluded');
assertTrue(str_contains($layoutSrc, '<span>My Profile</span>'), 'Employee profile dropdown preserves My Profile');
assertTrue(str_contains($layoutSrc, '<span>Switch Interface</span>'), 'Employee profile dropdown preserves Switch Interface');
assertTrue(str_contains($layoutSrc, 'Dark Mode'), 'Employee profile dropdown preserves Dark Mode');
assertTrue(str_contains($layoutSrc, '<span>Sign Out</span>'), 'Employee profile dropdown preserves Sign Out');

$controllerSrc = file_get_contents(APP_ROOT . '/app/Controllers/ProfileController.php') ?: '';
assertTrue(str_contains($controllerSrc, 'if (self::isEmployeeProfileContext($_SESSION))'), 'ProfileController branches on isEmployeeProfileContext');
assertTrue(str_contains($controllerSrc, 'Linked payment accounts are only available in the Customer interface.'), 'ProfileController::updateWallets blocks employee context');

// =========================================================================
// 9. Strict DB-Free Assertion
// =========================================================================
$dbRef = new ReflectionClass(Database::class);
$pdoProp = $dbRef->getProperty('pdo');
$pdoProp->setAccessible(true);
assertSame(null, $pdoProp->getValue(), 'Database::$pdo remains strictly null (zero live DB connections)');

echo "\nEmployee My Profile Tests: {$passed} passed, {$failed} failed.\n";
if ($failed > 0) {
    exit(1);
}
