<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\Database;
use App\Models\AdminAccountService;
use App\Models\Audit;
use PDO;
use PDOException;
use Throwable;

/**
 * Direct Employee Assignment Service for Eligible Existing Customer Accounts.
 *
 * Replaces the retired existing-customer invitation workflow with an authenticated,
 * business-unit-scoped System Administrator operation:
 *  - Searches only eligible existing active customer accounts (never exposing credentials,
 *    internal flags, or enumerating non-customer accounts).
 *  - Directly creates ONLY the employee row and missing unit-scoped account_role rows inside
 *    a single atomic transaction protected by the shared `pc_em_<md5(email)>` advisory lock
 *    and canonical row-lock order (`user_account -> customer -> employee -> employee_invitation -> account_role`).
 *  - Preserves 100% of existing user_account credentials/status, customer profile/history,
 *    and pre-existing account_role rows.
 *  - Never creates employee_invitation rows and never invokes any email transport.
 */
final class ExistingCustomerEmployeeAssignmentService
{
    /** Roles that disqualify an existing account from direct customer-to-employee onboarding. */
    public const PRIVILEGED_ROLES = [
        'SUPER_ADMINISTRATOR',
        'SYSTEM_ADMINISTRATOR',
        'BUSINESS_MANAGER',
    ];

    public const LOOKUP_MIN_QUERY_LEN = 2;
    public const LOOKUP_MAX_QUERY_LEN = 100;
    public const LOOKUP_DEFAULT_LIMIT = 10;
    public const LOOKUP_MAX_LIMIT = 10;

    private PDO $db;

    /** @var (callable(): int)|null */
    private $clock;

    /**
     * @param PDO|null $db Database connection (defaults to Database::pdo()).
     * @param callable|null $clock Optional UTC Unix timestamp provider for deterministic tests.
     */
    public function __construct(?PDO $db = null, ?callable $clock = null)
    {
        $this->db = $db ?? Database::pdo();
        $this->clock = $clock;
    }

    /**
     * Search eligible existing customer accounts by name or email within an authorized
     * System Administrator's business-unit context.
     *
     * Returns only minimal identifying fields (`user_account_id`, `customer_id`, `full_name`, `email`)
     * and never discloses whether arbitrary non-eligible emails exist.
     *
     * @return array{
     *   ok: bool,
     *   status: int,
     *   customers: list<array{user_account_id:int, customer_id:int, full_name:string, email:string}>,
     *   error?: string
     * }
     */
    public function searchEligibleCustomers(
        int $actorUserId,
        int $businessUnitId,
        string $query,
        int $limit = self::LOOKUP_DEFAULT_LIMIT
    ): array {
        if ($actorUserId <= 0 || $businessUnitId <= 0) {
            return [
                'ok' => false,
                'status' => 422,
                'customers' => [],
                'error' => 'Invalid actor or business unit identifier.',
            ];
        }

        $authErr = $this->assertAuthorizedSystemAdmin($actorUserId, $businessUnitId);
        if ($authErr !== null) {
            return [
                'ok' => false,
                'status' => 403,
                'customers' => [],
                'error' => $authErr['error'],
            ];
        }

        $cleanQuery = trim($query);
        $len = mb_strlen($cleanQuery);
        if ($len < self::LOOKUP_MIN_QUERY_LEN) {
            return [
                'ok' => true,
                'status' => 200,
                'customers' => [],
            ];
        }
        if ($len > self::LOOKUP_MAX_QUERY_LEN) {
            return [
                'ok' => false,
                'status' => 422,
                'customers' => [],
                'error' => 'Search query must be at most ' . self::LOOKUP_MAX_QUERY_LEN . ' characters.',
            ];
        }

        $boundedLimit = max(1, min(self::LOOKUP_MAX_LIMIT, $limit));
        $escaped = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $cleanQuery);
        $like = '%' . $escaped . '%';
        $nowUtc = gmdate('Y-m-d H:i:s', $this->nowUnix());

        $stmt = $this->db->prepare(
            "SELECT ua.user_account_id, ua.email, c.customer_id, c.first_name, c.last_name
             FROM user_account ua
             JOIN customer c ON c.user_account_id = ua.user_account_id
             WHERE ua.account_status = 'active'
               AND ua.is_super_admin = 0
               AND c.customer_status = 'active'
               AND NOT EXISTS (
                   SELECT 1
                   FROM employee e
                   WHERE e.user_account_id = ua.user_account_id
               )
               AND NOT EXISTS (
                   SELECT 1
                   FROM account_role ar_priv
                   JOIN role r_priv ON r_priv.role_id = ar_priv.role_id
                   WHERE ar_priv.user_account_id = ua.user_account_id
                     AND r_priv.role_name IN ('SUPER_ADMINISTRATOR', 'SYSTEM_ADMINISTRATOR', 'BUSINESS_MANAGER')
               )
               AND NOT EXISTS (
                   SELECT 1
                   FROM employee_invitation ei_pend
                   WHERE ei_pend.invited_email = ua.email
                     AND ei_pend.status = 'pending'
                     AND ei_pend.expires_at > ?
               )
               AND NOT EXISTS (
                   SELECT 1
                   FROM employee_invitation ei_q
                   WHERE ei_q.user_account_id = ua.user_account_id
                     AND ei_q.status <> 'accepted'
               )
               AND (
                   c.first_name LIKE ? ESCAPE '\\\\'
                   OR c.last_name LIKE ? ESCAPE '\\\\'
                   OR CONCAT(c.first_name, ' ', c.last_name) LIKE ? ESCAPE '\\\\'
                   OR ua.email LIKE ? ESCAPE '\\\\'
               )
             ORDER BY c.first_name ASC, c.last_name ASC, ua.user_account_id ASC
             LIMIT {$boundedLimit}"
        );
        $stmt->execute([$nowUtc, $like, $like, $like, $like]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $customers = [];
        foreach ($rows as $r) {
            $customers[] = [
                'user_account_id' => (int)$r['user_account_id'],
                'customer_id' => (int)$r['customer_id'],
                'full_name' => trim((string)$r['first_name'] . ' ' . (string)$r['last_name']),
                'email' => (string)$r['email'],
            ];
        }

        return [
            'ok' => true,
            'status' => 200,
            'customers' => $customers,
        ];
    }

    /**
     * Directly assign an eligible existing customer account as an employee within $businessUnitId.
     *
     * Never modifies user_account credentials/status, never modifies customer profile/history,
     * never deletes or replaces existing account_role records, never creates employee_invitation
     * rows, and never sends email.
     *
     * @param array<string, mixed> $input [user_account_id, business_unit_id?, position, roles/role_ids]
     * @return array<string, mixed>
     */
    public function assignExistingCustomerToUnit(
        int $actorUserId,
        int $businessUnitId,
        array $input
    ): array {
        if ($this->db->inTransaction()) {
            return [
                'ok' => false,
                'status' => 500,
                'errors' => ['general' => 'Direct employee assignment must not run inside an existing transaction.'],
            ];
        }

        if ($actorUserId <= 0 || $businessUnitId <= 0) {
            return [
                'ok' => false,
                'status' => 422,
                'errors' => ['general' => 'Invalid actor or business unit identifier.'],
            ];
        }

        $authErr = $this->assertAuthorizedSystemAdmin($actorUserId, $businessUnitId);
        if ($authErr !== null) {
            return [
                'ok' => false,
                'status' => 403,
                'actor_unauthorized' => true,
                'errors' => ['general' => $authErr['error']],
            ];
        }

        if (isset($input['business_unit_id']) && $input['business_unit_id'] !== '' && $input['business_unit_id'] !== null) {
            $submittedUnitId = is_int($input['business_unit_id'])
                ? $input['business_unit_id']
                : (is_string($input['business_unit_id']) && ctype_digit(trim($input['business_unit_id'])) ? (int)trim($input['business_unit_id']) : -1);
            if ($submittedUnitId !== $businessUnitId) {
                return [
                    'ok' => false,
                    'status' => 403,
                    'actor_unauthorized' => true,
                    'errors' => ['business_unit_id' => 'You are only authorized to assign employees within your assigned business unit.'],
                ];
            }
        }

        $rawTargetUid = $input['user_account_id'] ?? null;
        $targetUid = 0;
        if (is_int($rawTargetUid) && $rawTargetUid > 0) {
            $targetUid = $rawTargetUid;
        } elseif (is_string($rawTargetUid) && ctype_digit(trim($rawTargetUid))) {
            $targetUid = (int)trim($rawTargetUid);
        }

        $errors = [];
        if ($targetUid <= 0) {
            $errors['user_account_id'] = 'Search and select an eligible existing customer account.';
        }

        // Validate target business unit, active position, and unit-compatible assignable roles
        $buStmt = $this->db->prepare(
            "SELECT business_unit_id, business_unit_name, business_unit_status
             FROM business_unit
             WHERE business_unit_id = ?
             LIMIT 1"
        );
        $buStmt->execute([$businessUnitId]);
        $unit = $buStmt->fetch(PDO::FETCH_ASSOC);
        if (!$unit || (string)$unit['business_unit_status'] !== 'active') {
            $errors['business_unit_id'] = 'Target business unit is not active.';
        }

        $unitName = $unit ? (string)$unit['business_unit_name'] : '';
        $positionInput = trim((string)($input['position'] ?? ''));
        $positionName = '';
        if ($positionInput === '' || mb_strlen($positionInput) > 100) {
            $errors['position'] = 'Select a valid default position for the assigned business unit.';
        } elseif ($unit && (string)$unit['business_unit_status'] === 'active') {
            $posChk = $this->db->prepare(
                "SELECT position_id, position_name
                 FROM business_position
                 WHERE business_unit_id = ? AND position_name = ? AND position_status = 'active'
                 LIMIT 1"
            );
            $posChk->execute([$businessUnitId, $positionInput]);
            $matchedPos = $posChk->fetch(PDO::FETCH_ASSOC);
            if (!$matchedPos) {
                $errors['position'] = "The position '{$positionInput}' is not an active position in {$unitName}.";
            } else {
                $positionName = (string)$matchedPos['position_name'];
            }
        }

        $rawRoles = $input['roles'] ?? ($input['role_ids'] ?? []);
        if (!is_array($rawRoles)) {
            $rawRoles = ($rawRoles !== '' && $rawRoles !== null) ? [$rawRoles] : [];
        }
        $rawRoles = array_values(array_unique(array_filter(
            array_map(static fn($v): string => trim((string)$v), $rawRoles),
            static fn(string $v): bool => $v !== ''
        )));

        if ($positionName !== '' && $unitName !== '') {
            $initRoles = AdminAccountService::initialRolesForPosition($positionName, $unitName, $this->db);
            foreach (array_reverse($initRoles) as $initRole) {
                if (!in_array($initRole, $rawRoles, true)) {
                    array_unshift($rawRoles, $initRole);
                }
            }
        }

        $resolvedRoleIds = [];
        $resolvedRoleNames = [];
        if (!$rawRoles) {
            $errors['roles'] = 'Select at least one system role for this employee.';
        } elseif ($unitName !== '') {
            $assignableRoles = AdminAccountService::assignableRolesForUnit($unitName, $this->db);
            $allowedById = [];
            $allowedByName = [];
            foreach ($assignableRoles as $r) {
                $allowedById[(string)$r['role_id']] = $r;
                $allowedByName[strtoupper((string)$r['role_name'])] = $r;
            }
            foreach ($rawRoles as $rv) {
                $norm = AdminAccountService::normalizeRoleName($rv);
                $rObj = ctype_digit($rv)
                    ? ($allowedById[$rv] ?? null)
                    : ($allowedByName[$norm] ?? ($allowedByName[strtoupper($rv)] ?? null));
                if (!$rObj) {
                    $errors['roles'] = "The role '{$rv}' is not an assignable role for {$unitName}.";
                    break;
                }
                $rName = (string)$rObj['role_name'];
                $compatErr = AdminAccountService::validateRoleCompatibility($rName, $unitName);
                if ($compatErr !== null) {
                    $errors['roles'] = $compatErr;
                    break;
                }
                $resolvedRoleIds[] = (int)$rObj['role_id'];
                $resolvedRoleNames[] = $rName;
            }
            $resolvedRoleIds = array_values(array_unique($resolvedRoleIds));
            $resolvedRoleNames = array_values(array_unique($resolvedRoleNames));
        }

        if ($errors) {
            return [
                'ok' => false,
                'status' => 422,
                'errors' => $errors,
            ];
        }

        // Pre-read normalized email to acquire the shared pc_em_ advisory lock
        $preUaStmt = $this->db->prepare(
            'SELECT user_account_id, email FROM user_account WHERE user_account_id = ? LIMIT 1'
        );
        $preUaStmt->execute([$targetUid]);
        $preUa = $preUaStmt->fetch(PDO::FETCH_ASSOC);
        if (!$preUa || trim((string)$preUa['email']) === '') {
            return [
                'ok' => false,
                'status' => 422,
                'errors' => [
                    'user_account_id' => 'The selected customer account was not found or is not eligible for direct assignment.',
                ],
            ];
        }

        $normalizedEmail = strtolower(trim((string)$preUa['email']));
        $emailLock = $this->acquireEmailLock($normalizedEmail);
        if ($emailLock === null) {
            return [
                'ok' => false,
                'status' => 503,
                'errors' => [
                    'general' => 'Another assignment or invitation change is currently in progress for this account. Please try again.',
                ],
            ];
        }

        try {
            $this->db->beginTransaction();

            $authErrTx = $this->assertAuthorizedSystemAdmin($actorUserId, $businessUnitId);
            if ($authErrTx !== null) {
                $this->db->rollBack();
                return [
                    'ok' => false,
                    'status' => 403,
                    'actor_unauthorized' => true,
                    'errors' => ['general' => $authErrTx['error']],
                ];
            }

            // Canonical row-lock order matching EmployeeInvitationService & SysAdminController:
            // user_account -> customer -> employee -> employee_invitation -> account_role
            $uaStmt = $this->db->prepare(
                "SELECT user_account_id, email, username, account_status, is_super_admin, email_verified_at
                 FROM user_account
                 WHERE user_account_id = ?
                 FOR UPDATE"
            );
            $uaStmt->execute([$targetUid]);
            $ua = $uaStmt->fetch(PDO::FETCH_ASSOC);
            if (!$ua) {
                $this->db->rollBack();
                return [
                    'ok' => false,
                    'status' => 422,
                    'errors' => [
                        'user_account_id' => 'The selected customer account was not found or is not eligible for direct assignment.',
                    ],
                ];
            }

            $lockedEmail = strtolower(trim((string)$ua['email']));
            if ($lockedEmail !== $normalizedEmail) {
                $this->db->rollBack();
                return [
                    'ok' => false,
                    'status' => 409,
                    'errors' => [
                        'general' => 'The selected account email changed concurrently. Please re-select the customer and try again.',
                    ],
                ];
            }

            $custStmt = $this->db->prepare(
                "SELECT customer_id, user_account_id, first_name, last_name, phone, customer_status
                 FROM customer
                 WHERE user_account_id = ?
                 FOR UPDATE"
            );
            $custStmt->execute([$targetUid]);
            $cust = $custStmt->fetch(PDO::FETCH_ASSOC);

            $empStmt = $this->db->prepare(
                "SELECT employee_id, business_unit_id, employee_status
                 FROM employee
                 WHERE user_account_id = ?
                 FOR UPDATE"
            );
            $empStmt->execute([$targetUid]);
            $existingEmp = $empStmt->fetch(PDO::FETCH_ASSOC);

            $invStmt = $this->db->prepare(
                "SELECT invitation_id, user_account_id, business_unit_id, status, expires_at, is_legacy_quarantined
                 FROM employee_invitation
                 WHERE invited_email = ?
                 ORDER BY invitation_id DESC
                 FOR UPDATE"
            );
            $invStmt->execute([$lockedEmail]);
            $invRows = $invStmt->fetchAll(PDO::FETCH_ASSOC);

            $roleStmt = $this->db->prepare(
                "SELECT ar.account_role_id, ar.role_id, ar.business_unit_id, r.role_name
                 FROM account_role ar
                 JOIN role r ON r.role_id = ar.role_id
                 WHERE ar.user_account_id = ?
                 FOR UPDATE"
            );
            $roleStmt->execute([$targetUid]);
            $existingRoleRows = $roleStmt->fetchAll(PDO::FETCH_ASSOC);

            // Revalidate account eligibility under locks
            $hasPrivilegedRole = !empty($ua['is_super_admin']);
            $existingRoleIdsInUnit = [];
            foreach ($existingRoleRows as $er) {
                $rName = strtoupper((string)$er['role_name']);
                if (in_array($rName, self::PRIVILEGED_ROLES, true)) {
                    $hasPrivilegedRole = true;
                }
                if ((int)$er['business_unit_id'] === $businessUnitId) {
                    $existingRoleIdsInUnit[(int)$er['role_id']] = true;
                }
            }

            if ($hasPrivilegedRole) {
                $this->db->rollBack();
                return [
                    'ok' => false,
                    'status' => 422,
                    'errors' => [
                        'user_account_id' => 'Super Administrator and privileged system accounts cannot be assigned through existing-customer onboarding.',
                    ],
                ];
            }

            if ((string)$ua['account_status'] !== 'active') {
                $acctStatus = (string)$ua['account_status'];
                $this->db->rollBack();
                return [
                    'ok' => false,
                    'status' => 409,
                    'errors' => [
                        'user_account_id' => "This account is currently {$acctStatus} and cannot be assigned employee access.",
                    ],
                ];
            }

            if (!$cust || (string)$cust['customer_status'] !== 'active') {
                $this->db->rollBack();
                return [
                    'ok' => false,
                    'status' => 422,
                    'errors' => [
                        'user_account_id' => 'Only active existing customer accounts are eligible for direct employee assignment.',
                    ],
                ];
            }

            if ($existingEmp !== false) {
                $this->db->rollBack();
                return [
                    'ok' => false,
                    'status' => 409,
                    'errors' => [
                        'user_account_id' => 'This account already has an employee profile and cannot be assigned again.',
                    ],
                ];
            }

            if (EmployeeInvitationService::isAccountBlockedByUnacceptedInvitation($this->db, $targetUid)) {
                $this->db->rollBack();
                return [
                    'ok' => false,
                    'status' => 409,
                    'errors' => [
                        'user_account_id' => 'This account has an unresolved legacy invitation and cannot be assigned directly.',
                    ],
                ];
            }

            $nowUtc = gmdate('Y-m-d H:i:s', $this->nowUnix());
            foreach ($invRows as $inv) {
                if ((string)$inv['status'] === 'pending' && (string)$inv['expires_at'] > $nowUtc) {
                    $sameUnit = (int)$inv['business_unit_id'] === $businessUnitId;
                    $this->db->rollBack();
                    return [
                        'ok' => false,
                        'status' => 409,
                        'errors' => [
                            'user_account_id' => $sameUnit
                                ? 'This account already has an active pending employee invitation in this business unit. Revoke it before assigning employee access directly.'
                                : 'This account already has an active pending employee invitation in another business unit. The issuing business unit\'s administrator must resolve or revoke it before employee access can be assigned directly.',
                        ],
                    ];
                }
            }

            // Re-verify active business unit & active position inside transaction
            $buTx = $this->db->prepare(
                "SELECT business_unit_name, business_unit_status
                 FROM business_unit
                 WHERE business_unit_id = ?
                 LIMIT 1"
            );
            $buTx->execute([$businessUnitId]);
            $buRow = $buTx->fetch(PDO::FETCH_ASSOC);
            if (!$buRow || (string)$buRow['business_unit_status'] !== 'active') {
                $this->db->rollBack();
                return [
                    'ok' => false,
                    'status' => 409,
                    'errors' => ['business_unit_id' => 'Target business unit is no longer active.'],
                ];
            }
            $unitName = (string)$buRow['business_unit_name'];

            $posTx = $this->db->prepare(
                "SELECT position_id, position_name
                 FROM business_position
                 WHERE business_unit_id = ? AND position_name = ? AND position_status = 'active'
                 LIMIT 1"
            );
            $posTx->execute([$businessUnitId, $positionName]);
            $posRow = $posTx->fetch(PDO::FETCH_ASSOC);
            if (!$posRow) {
                $this->db->rollBack();
                return [
                    'ok' => false,
                    'status' => 409,
                    'errors' => ['position' => "The position '{$positionName}' is no longer active in {$unitName}."],
                ];
            }
            $positionName = (string)$posRow['position_name'];

            $firstName = trim((string)$cust['first_name']);
            $lastName = trim((string)$cust['last_name']);
            $phone = $cust['phone'] !== null && trim((string)$cust['phone']) !== ''
                ? trim((string)$cust['phone'])
                : null;
            $fullName = trim($firstName . ' ' . $lastName);

            // Provision ONLY the employee relationship (zero mutations on user_account or customer)
            $insEmp = $this->db->prepare(
                "INSERT INTO employee (user_account_id, business_unit_id, first_name, last_name, position, phone, employee_status)
                 VALUES (?, ?, ?, ?, ?, ?, 'active')"
            );
            $insEmp->execute([$targetUid, $businessUnitId, $firstName, $lastName, $positionName, $phone]);
            $employeeId = (int)$this->db->lastInsertId();

            // Insert ONLY missing unit-scoped account_role records; preserve all existing roles untouched
            $insRole = $this->db->prepare(
                'INSERT INTO account_role (user_account_id, role_id, business_unit_id) VALUES (?, ?, ?)'
            );
            $addedRoleIds = [];
            foreach ($resolvedRoleIds as $rid) {
                if (isset($existingRoleIdsInUnit[$rid])) {
                    continue;
                }
                $insRole->execute([$targetUid, $rid, $businessUnitId]);
                $addedRoleIds[] = $rid;
            }

            $roleListStr = implode(', ', $resolvedRoleNames);
            $summary = "Directly assigned existing customer {$fullName} ({$lockedEmail}, account #{$targetUid}) as employee #{$employeeId} in {$unitName} with position '{$positionName}' and role(s): {$roleListStr}.";

            Audit::record(
                $this->db,
                'employee.assigned_existing_customer',
                $summary,
                $businessUnitId,
                $actorUserId,
                $employeeId,
                "Existing customer account #{$targetUid}",
                "Position: {$positionName}; Roles: {$roleListStr}",
                'employee',
                $employeeId
            );

            $this->db->commit();

            return [
                'ok' => true,
                'status' => 201,
                'errors' => [],
                'user_account_id' => $targetUid,
                'customer_id' => (int)$cust['customer_id'],
                'employee_id' => $employeeId,
                'business_unit_id' => $businessUnitId,
                'business_unit_name' => $unitName,
                'full_name' => $fullName,
                'email' => $lockedEmail,
                'position' => $positionName,
                'roles' => $resolvedRoleNames,
                'added_role_ids' => $addedRoleIds,
            ];
        } catch (PDOException $e) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            if ((string)$e->getCode() === '23000') {
                return [
                    'ok' => false,
                    'status' => 409,
                    'errors' => [
                        'user_account_id' => 'This account already has an employee assignment or conflicting role record. Please refresh and try again.',
                    ],
                ];
            }
            return [
                'ok' => false,
                'status' => 500,
                'errors' => [
                    'general' => 'Could not assign employee access. No partial records were written.',
                ],
            ];
        } catch (Throwable $e) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            return [
                'ok' => false,
                'status' => 500,
                'errors' => [
                    'general' => 'Could not assign employee access. No partial records were written.',
                ],
            ];
        } finally {
            $this->releaseEmailLock($emailLock);
        }
    }

    /**
     * Verify that $actorUserId is authorized to manage employees for $businessUnitId.
     *
     * @return array{ok:false,status:int,error:string}|null
     */
    private function assertAuthorizedSystemAdmin(int $actorUserId, int $businessUnitId): ?array
    {
        if (EmployeeInvitationService::isAccountBlockedByUnacceptedInvitation($this->db, $actorUserId)) {
            return [
                'ok' => false,
                'status' => 403,
                'error' => 'Only an active Super Administrator or a System Administrator assigned to this business unit may assign employee access.',
            ];
        }

        $stmt = $this->db->prepare(
            "SELECT ua.user_account_id, ua.account_status, ua.is_super_admin,
                    e.employee_id, e.employee_status,
                    bu.business_unit_id, bu.business_unit_status,
                    EXISTS (
                        SELECT 1
                        FROM account_role ar_sa
                        JOIN role r_sa ON r_sa.role_id = ar_sa.role_id
                        WHERE ar_sa.user_account_id = ua.user_account_id
                          AND r_sa.role_name = 'SUPER_ADMINISTRATOR'
                    ) AS has_super_role,
                    EXISTS (
                        SELECT 1
                        FROM account_role ar_sys
                        JOIN role r_sys ON r_sys.role_id = ar_sys.role_id
                        WHERE ar_sys.user_account_id = ua.user_account_id
                          AND ar_sys.business_unit_id = bu.business_unit_id
                          AND r_sys.role_name = 'SYSTEM_ADMINISTRATOR'
                    ) AS has_unit_sysadmin_role
             FROM user_account ua
             JOIN business_unit bu ON bu.business_unit_id = ?
             LEFT JOIN employee e ON e.user_account_id = ua.user_account_id
             WHERE ua.user_account_id = ?
             LIMIT 1"
        );
        $stmt->execute([$businessUnitId, $actorUserId]);
        $actor = $stmt->fetch(PDO::FETCH_ASSOC);

        if (
            !$actor ||
            (string)$actor['account_status'] !== 'active' ||
            (string)$actor['business_unit_status'] !== 'active'
        ) {
            return [
                'ok' => false,
                'status' => 403,
                'error' => 'Only an active Super Administrator or a System Administrator assigned to this business unit may assign employee access.',
            ];
        }

        $isSuperAdmin = (bool)$actor['is_super_admin'] || (bool)$actor['has_super_role'];
        $isUnitSystemAdmin = $actor['employee_id'] !== null
            && (string)$actor['employee_status'] === 'active'
            && (bool)$actor['has_unit_sysadmin_role'];

        if (!$isSuperAdmin && !$isUnitSystemAdmin) {
            return [
                'ok' => false,
                'status' => 403,
                'error' => 'Only an active Super Administrator or a System Administrator assigned to this business unit may assign employee access.',
            ];
        }

        return null;
    }

    /**
     * Acquire the shared normalized-email advisory lock (`pc_em_<md5(email)>`) on the same PDO connection.
     */
    private function acquireEmailLock(string $normalizedEmail): ?string
    {
        $emailLock = 'pc_em_' . md5($normalizedEmail);
        $stmt = $this->db->prepare('SELECT GET_LOCK(?, 10)');
        $stmt->execute([$emailLock]);
        if ((int)$stmt->fetchColumn() !== 1) {
            return null;
        }
        return $emailLock;
    }

    /**
     * Release the advisory lock reliably in `finally`.
     */
    private function releaseEmailLock(string $lockName): void
    {
        try {
            $stmt = $this->db->prepare('SELECT RELEASE_LOCK(?)');
            $stmt->execute([$lockName]);
        } catch (Throwable $ignore) {
        }
    }

    private function nowUnix(): int
    {
        if ($this->clock !== null) {
            return (int)($this->clock)();
        }

        $stmt = $this->db->query('SELECT UNIX_TIMESTAMP(UTC_TIMESTAMP())');
        $ts = $stmt !== false ? $stmt->fetchColumn() : false;
        if ($ts === false || $ts === null) {
            return time();
        }
        return (int)$ts;
    }
}
