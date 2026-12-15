<?php
declare(strict_types=1);

namespace App\Models;

use App\Core\Database;
use App\Services\EmployeeInvitationService;
use PDO;
use Throwable;

final class AdminAccountService
{
    /** Clinical roles restricted strictly to Veterinary Clinic. */
    public const CLINICAL_ROLES = [
        'VETERINARIAN',
        'NURSE',
        'TECHNICIAN',
        'VETERINARIAN_WORKSPACE',
        'VETERINARY_NURSE_WORKSPACE',
        'VETERINARY_TECHNICIAN_WORKSPACE',
    ];

    /** Three veterinary-specific workspace roles. */
    public const VET_WORKSPACE_ROLES = [
        'VETERINARIAN_WORKSPACE',
        'VETERINARY_NURSE_WORKSPACE',
        'VETERINARY_TECHNICIAN_WORKSPACE',
    ];

    /** Roles that exist only for the Pet Store business unit. */
    public const PET_STORE_ROLES = [];
    public const GLOBAL_OPERATIONAL_ROLES = ['DELIVERY_PERSONNEL'];

    /** Workspace roles specific to Grooming Services (including retired legacy names for unit-isolation checks). */
    public const GROOMING_WORKSPACE_ROLES = [
        'SALON_WORKER',
        'STYLIST_WORKSPACE',
        'BATHER_WORKSPACE',
    ];

    /** Roles that cannot be assigned through business-unit employee provisioning or role management. */
    public const NON_ASSIGNABLE_ADMIN_ROLES = [
        'SUPER_ADMINISTRATOR',
        'SYSTEM_ADMINISTRATOR',
    ];

    /** Retired operational roles that can no longer be newly assigned. */
    public const RETIRED_ROLES = [
        'INVENTORY_MANAGER',
        'STYLIST_WORKSPACE',
        'BATHER_WORKSPACE',
    ];

    /** Explicit mapping of default position title to designated initial system role name(s). */
    public const POSITION_INITIAL_ROLE_MAP = [
        // Pet Store
        'Business Manager — Pet Store' => 'BUSINESS_MANAGER',
        'Receptionist' => 'RECEPTIONIST',
        'Delivery Personnel' => 'DELIVERY_PERSONNEL',
        // Veterinary Clinic
        'Veterinarian (DVM)' => 'VETERINARIAN_WORKSPACE',
        'Veterinary Nurse' => 'VETERINARY_NURSE_WORKSPACE',
        'Assistant Nurse' => 'VETERINARY_NURSE_WORKSPACE',
        'Veterinary Technician' => 'VETERINARY_TECHNICIAN_WORKSPACE',
        'Veterinary Receptionist' => 'RECEPTIONIST',
        'Lead Veterinarian' => 'VETERINARIAN_WORKSPACE',
        'Lead Vet' => 'VETERINARIAN_WORKSPACE',
        'Associate Veterinarian' => 'VETERINARIAN_WORKSPACE',
        'Associate Vet' => 'VETERINARIAN_WORKSPACE',
        'Business Manager — Veterinary Clinic' => 'BUSINESS_MANAGER',
        // Grooming Services
        'Business Manager — Grooming Services' => 'BUSINESS_MANAGER',
        'Stylist' => 'SALON_WORKER',
        'Bather' => 'SALON_WORKER',
        'Master Stylist' => 'SALON_WORKER',
    ];

    public static function systemAdminPositionForUnit(string $unitName): string
    {
        return match ($unitName) {
            Units::PET_STORE => 'Pet Store System Administrator',
            Units::VET_CLINIC => 'Veterinary Clinic System Administrator',
            Units::GROOMING => 'Grooming Services System Administrator',
            default => trim($unitName) !== '' ? trim($unitName) . ' System Administrator' : 'System Administrator',
        };
    }

    public static function isValidEmail(string $email): bool
    {
        if ($email === '' || strlen($email) > 255) {
            return false;
        }
        if (filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            return false;
        }
        return preg_match('/^[^\s@]+@[^\s@]+\.[a-z]{2,}$/i', $email) === 1;
    }

    public static function normalizeRoleName(string $role): string
    {
        $role = trim($role);
        $upper = strtoupper(str_replace([' ', '-'], '_', $role));
        return match ($upper) {
            'VETERINARIAN', 'VETERINARIAN_WORKSPACE' => 'VETERINARIAN_WORKSPACE',
            'NURSE', 'VETERINARY_NURSE', 'VETERINARY_NURSE_WORKSPACE' => 'VETERINARY_NURSE_WORKSPACE',
            'TECHNICIAN', 'VETERINARY_TECHNICIAN', 'VETERINARY_TECHNICIAN_WORKSPACE' => 'VETERINARY_TECHNICIAN_WORKSPACE',
            'SYSTEM_ADMINISTRATOR', 'SYSADMIN' => 'SYSTEM_ADMINISTRATOR',
            'BUSINESS_MANAGER' => 'BUSINESS_MANAGER',
            'RECEPTIONIST', 'VETERINARY_RECEPTIONIST' => 'RECEPTIONIST',
            'INVENTORY_MANAGER' => 'INVENTORY_MANAGER',
            'DELIVERY_PERSONNEL' => 'DELIVERY_PERSONNEL',
            'SALON_WORKER', 'STYLIST', 'STYLIST_WORKSPACE', 'BATHER', 'BATHER_WORKSPACE' => 'SALON_WORKER',
            default => $upper,
        };
    }

    public static function initialRolesForPosition(string $position, ?string $unitName = null, ?PDO $db = null): array
    {
        $roles = self::POSITION_INITIAL_ROLE_MAP[$position] ?? null;
        if ($roles === null) {
            return [];
        }
        $roles = is_array($roles) ? $roles : [$roles];
        if ($unitName !== null) {
            $allowed = self::assignableRolesForUnit($unitName, $db);
            $allowedNames = array_column($allowed, 'role_name');
            $roles = array_values(array_filter($roles, fn($r) => in_array($r, $allowedNames, true)));
        }
        return $roles;
    }

    public static function initialRoleForPosition(string $position, ?string $unitName = null, ?PDO $db = null): ?string
    {
        $roles = self::initialRolesForPosition($position, $unitName, $db);
        return $roles[0] ?? null;
    }

    /** Assignable business-unit employee roles (never SUPER_ADMINISTRATOR, SYSTEM_ADMINISTRATOR, or retired INVENTORY_MANAGER). */
    public const ASSIGNABLE_ROLES = [
        'BUSINESS_MANAGER',
        'RECEPTIONIST',
        'DELIVERY_PERSONNEL',
        'VETERINARIAN_WORKSPACE',
        'VETERINARY_NURSE_WORKSPACE',
        'VETERINARY_TECHNICIAN_WORKSPACE',
        'SALON_WORKER',
        'VETERINARIAN',
        'NURSE',
        'TECHNICIAN',
    ];

    public static function assignableRolesForUnit(string $unitName, ?PDO $db = null): array
    {
        $db = $db ?? Database::pdo();
        $rows = $db->query(
            "SELECT role_id, role_name, description
             FROM role
             WHERE role_name NOT IN ('SUPER_ADMINISTRATOR', 'SYSTEM_ADMINISTRATOR', 'INVENTORY_MANAGER')
             ORDER BY FIELD(role_name,
                'BUSINESS_MANAGER',
                'RECEPTIONIST',
                'VETERINARIAN_WORKSPACE',
                'VETERINARY_NURSE_WORKSPACE',
                'VETERINARY_TECHNICIAN_WORKSPACE',
                'SALON_WORKER',
                'DELIVERY_PERSONNEL',
                'VETERINARIAN',
                'NURSE',
                'TECHNICIAN'
             ), role_name"
        )->fetchAll();

        if ($unitName === Units::VET_CLINIC) {
            // Veterinary Clinic: retain applicable shared operational roles and the three veterinary-specific workspace roles
            $rows = array_values(array_filter(
                $rows,
                fn(array $r): bool => in_array($r['role_name'], [
                    'BUSINESS_MANAGER',
                    'RECEPTIONIST',
                    'VETERINARIAN_WORKSPACE',
                    'VETERINARY_NURSE_WORKSPACE',
                    'VETERINARY_TECHNICIAN_WORKSPACE',
                ], true)
            ));
        } elseif ($unitName === Units::PET_STORE) {
            $rows = array_values(array_filter(
                $rows,
                fn(array $r): bool => in_array($r['role_name'], [
                    'BUSINESS_MANAGER',
                    'RECEPTIONIST',
                    'DELIVERY_PERSONNEL',
                ], true)
            ));
        } elseif ($unitName === Units::GROOMING) {
            $rows = array_values(array_filter(
                $rows,
                fn(array $r): bool => in_array($r['role_name'], [
                    'BUSINESS_MANAGER',
                    'RECEPTIONIST',
                    'SALON_WORKER',
                ], true)
            ));
        } else {
            $rows = array_values(array_filter(
                $rows,
                fn(array $r): bool => in_array($r['role_name'], [
                    'BUSINESS_MANAGER',
                    'RECEPTIONIST',
                ], true)
            ));
        }
        return $rows;
    }

    public static function positionsForUnit(int $unitId, bool $activeOnly = true): array
    {
        $db = Database::pdo();
        $sql = 'SELECT position_id, business_unit_id, position_name, description, position_status
                FROM business_position
                WHERE business_unit_id = ?';
        if ($activeOnly) {
            $sql .= ' AND position_status = "active"';
        }
        $sql .= ' ORDER BY position_name';
        $stmt = $db->prepare($sql);
        $stmt->execute([$unitId]);
        return $stmt->fetchAll();
    }

    public static function allPositionsByUnit(bool $activeOnly = true): array
    {
        $db = Database::pdo();
        $sql = 'SELECT bp.position_id, bp.business_unit_id, bp.position_name, bp.description, bp.position_status, bu.business_unit_name
                FROM business_position bp
                JOIN business_unit bu ON bu.business_unit_id = bp.business_unit_id';
        if ($activeOnly) {
            $sql .= ' WHERE bp.position_status = "active"';
        }
        $sql .= ' ORDER BY bp.business_unit_id, bp.position_name';
        return $db->query($sql)->fetchAll();
    }

    /**
     * Validate normalized employee / invitation provisioning input without mutating database state.
     * Does not check user_account email/username uniqueness so invitation flows can enforce
     * authoritative locked eligibility checks inside EmployeeInvitationService.
     *
     * @return array{
     *   ok: bool,
     *   errors: array<string, string>,
     *   clean?: array{
     *     first_name: string,
     *     last_name: string,
     *     full_name: string,
     *     email: string,
     *     username: ?string,
     *     phone: ?string,
     *     business_unit_id: int,
     *     business_unit_name: string,
     *     position_id: ?int,
     *     position_name: string,
     *     role_ids: list<int>,
     *     role_names: list<string>,
     *     password: string
     *   }
     * }
     */
    public static function validateEmployeeProvisioningInput(
        array $input,
        ?int $enforcedUnitId = null,
        ?PDO $db = null,
        bool $requirePassword = true
    ): array {
        $db = $db ?? Database::pdo();
        $errors = [];

        // 1. Parse full name or first_name + last_name
        $fullName = trim((string)($input['full_name'] ?? ''));
        $firstName = trim((string)($input['first_name'] ?? ''));
        $lastName = trim((string)($input['last_name'] ?? ''));

        if ($fullName !== '' && ($firstName === '' || $lastName === '')) {
            $parts = preg_split('/\s+/u', $fullName, 2);
            $firstName = trim($parts[0] ?? '');
            $lastName = trim($parts[1] ?? '');
        } elseif ($fullName === '' && ($firstName !== '' || $lastName !== '')) {
            $fullName = trim($firstName . ' ' . $lastName);
        }

        if ($firstName === '' || $lastName === '') {
            $errors['full_name'] = 'Enter the employee\'s full name (both first and last name).';
        } elseif (mb_strlen($firstName) > 100 || mb_strlen($lastName) > 100) {
            $errors['full_name'] = 'First and last name must each be at most 100 characters.';
        }

        // 2. Email format & normalization (optional when allow_optional_email is set)
        $allowOptionalEmail = !empty($input['allow_optional_email']);
        $requireUsername = !empty($input['require_username']);
        $usernameRaw = trim((string)($input['username'] ?? ''));
        $username = $usernameRaw !== '' ? strtolower($usernameRaw) : null;
        if ($requireUsername && $username === null) {
            $errors['username'] = 'Enter a username (3–60 characters using letters, numbers, underscores, or dots).';
        } elseif ($username !== null && !preg_match('/^[a-z0-9_.]{3,60}$/', $username)) {
            $errors['username'] = 'Username must be 3–60 characters using only letters, numbers, underscores, or dots.';
        }

        $emailRaw = strtolower(trim((string)($input['email'] ?? '')));
        if ($emailRaw !== '') {
            if (!self::isValidEmail($emailRaw)) {
                $errors['email'] = 'Enter a valid email address (for example, name@pawcarino.local).';
            }
            $email = $emailRaw;
        } elseif ($allowOptionalEmail && $username !== null && !isset($errors['username'])) {
            $email = $username . '@noemail.pawcarino.local';
        } elseif (!$allowOptionalEmail) {
            $errors['email'] = 'Enter a valid email address (for example, name@vetgrpet.local).';
            $email = '';
        } else {
            $email = '';
        }

        // 4. Business unit validation
        $unitId = (int)($input['business_unit_id'] ?? 0);
        if ($enforcedUnitId !== null && $unitId !== $enforcedUnitId) {
            $errors['business_unit_id'] = 'You are only authorized to create accounts within your assigned business unit.';
        }
        $unit = null;
        if ($unitId > 0) {
            $buStmt = $db->prepare('SELECT business_unit_id, business_unit_name, business_unit_status FROM business_unit WHERE business_unit_id = ? AND business_unit_status = "active"');
            $buStmt->execute([$unitId]);
            $unit = $buStmt->fetch() ?: null;
        }
        if (!$unit) {
            $errors['business_unit_id'] = 'Select a valid business unit (Pet Store, Veterinary Clinic, or Grooming Services).';
        }

        // 5. Default position validation against the assigned business unit
        $isSysAdminProvisioning = !empty($input['is_system_admin_provisioning']);
        $positionId = null;
        if ($isSysAdminProvisioning) {
            $errors['roles'] = 'System Administrator authority is a global account designation and cannot be assigned as a business-unit employee role.';
            $position = '';
        } else {
            $position = trim((string)($input['position'] ?? ''));
            if ($position === '' || mb_strlen($position) > 100) {
                $errors['position'] = 'Select a valid default position for the assigned business unit.';
            } elseif ($unit) {
                $posChk = $db->prepare(
                    'SELECT position_id, position_name FROM business_position WHERE business_unit_id = ? AND position_name = ? AND position_status = "active"'
                );
                $posChk->execute([$unit['business_unit_id'], $position]);
                $matchedRow = $posChk->fetch();
                if (!$matchedRow) {
                    $errors['position'] = "The position '$position' is not an active position in {$unit['business_unit_name']}.";
                } else {
                    $positionId = isset($matchedRow['position_id']) ? (int)$matchedRow['position_id'] : null;
                    $position = (string)$matchedRow['position_name'];
                }
            }
        }

        // 6. System roles validation against business unit & global System Administrator exclusion
        if ($isSysAdminProvisioning) {
            $rawRoles = [];
        } else {
            $rawRoles = $input['roles'] ?? ($input['role_ids'] ?? []);
            if (!is_array($rawRoles)) {
                $rawRoles = $rawRoles !== '' && $rawRoles !== null ? [$rawRoles] : [];
            }
            $rawRoles = array_values(array_unique(array_filter(array_map(fn($v) => trim((string)$v), $rawRoles), fn($v) => $v !== '')));

            if ($position !== '' && $unit) {
                $initRoles = self::initialRolesForPosition($position, $unit['business_unit_name'], $db);
                foreach (array_reverse($initRoles) as $initRole) {
                    if (!in_array($initRole, $rawRoles, true)) {
                        array_unshift($rawRoles, $initRole);
                    }
                }
            }
        }

        $resolvedRoleIds = [];
        $resolvedRoleNames = [];
        if (!$rawRoles) {
            $errors['roles'] = 'Select at least one system role for this account.';
        } else {
            $allRoles = $db->query('SELECT role_id, role_name FROM role')->fetchAll();
            $byId = [];
            $byName = [];
            foreach ($allRoles as $r) {
                $byId[(string)$r['role_id']] = $r;
                $byName[strtoupper((string)$r['role_name'])] = $r;
            }
            foreach ($rawRoles as $rv) {
                $norm = self::normalizeRoleName($rv);
                $rObj = ctype_digit($rv) ? ($byId[$rv] ?? null) : ($byName[$norm] ?? ($byName[strtoupper($rv)] ?? null));
                if (!$rObj) {
                    $errors['roles'] = 'One or more selected roles do not exist.';
                    break;
                }
                $compatErr = self::validateRoleCompatibility((string)$rObj['role_name'], $unit['business_unit_name'] ?? null);
                if ($compatErr !== null) {
                    $errors['roles'] = $compatErr;
                    break;
                }
                $resolvedRoleIds[] = (int)$rObj['role_id'];
                $resolvedRoleNames[] = (string)$rObj['role_name'];
            }
            $resolvedRoleIds = array_values(array_unique($resolvedRoleIds));
            $resolvedRoleNames = array_values(array_unique($resolvedRoleNames));
        }

        // 7. Password validation (direct provisioning only)
        $password = is_string($input['password'] ?? null) ? $input['password'] : '';
        if ($requirePassword) {
            if (strlen($password) < 10) {
                $errors['password'] = 'Password must be at least 10 characters long.';
            } elseif (strlen($password) > 200) {
                $errors['password'] = 'Password must be at most 200 characters long.';
            }
        }

        // 8. Optional phone validation
        $phoneRaw = trim((string)($input['phone'] ?? ''));
        if ($phoneRaw !== '' && !preg_match('/^[0-9+()\-\s]{6,30}$/', $phoneRaw)) {
            $errors['phone'] = 'Enter a valid phone number.';
        }

        if ($errors) {
            return ['ok' => false, 'errors' => $errors];
        }

        return [
            'ok' => true,
            'errors' => [],
            'clean' => [
                'first_name' => $firstName,
                'last_name' => $lastName,
                'full_name' => trim($firstName . ' ' . $lastName),
                'email' => $email,
                'username' => $username,
                'phone' => $phoneRaw !== '' ? $phoneRaw : null,
                'business_unit_id' => (int)$unit['business_unit_id'],
                'business_unit_name' => (string)$unit['business_unit_name'],
                'position_id' => $positionId,
                'position_name' => $position,
                'role_ids' => $resolvedRoleIds,
                'role_names' => $resolvedRoleNames,
                'password' => $password,
            ],
        ];
    }

    /**
     * Validate a single role name against global administrator role exclusion and unit compatibility rules.
     */
    public static function validateRoleCompatibility(string $roleName, ?string $unitName): ?string
    {
        $normalized = self::normalizeRoleName($roleName);
        if (
            in_array($normalized, self::NON_ASSIGNABLE_ADMIN_ROLES, true)
            || in_array(strtoupper(trim($roleName)), self::NON_ASSIGNABLE_ADMIN_ROLES, true)
        ) {
            return 'System Administrator authority is a global account designation and cannot be assigned as a business-unit role.';
        }
        if ($normalized === 'INVENTORY_MANAGER' || strtoupper(trim($roleName)) === 'INVENTORY_MANAGER') {
            return 'The Inventory Manager role has been retired and cannot be assigned.';
        }
        if ($unitName === null || $unitName === '') {
            return null;
        }
        if ($unitName !== Units::VET_CLINIC && in_array($roleName, self::CLINICAL_ROLES, true)) {
            return "The clinical role {$roleName} can only be assigned in the Veterinary Clinic business unit.";
        }
        if ($unitName !== Units::PET_STORE && in_array($roleName, self::PET_STORE_ROLES, true)) {
            return "The role {$roleName} can only be assigned in the Pet Store business unit.";
        }
        if ($unitName !== Units::GROOMING && in_array($roleName, self::GROOMING_WORKSPACE_ROLES, true)) {
            return "The role {$roleName} can only be assigned in the Grooming Services business unit.";
        }
        if (in_array($roleName, ['STYLIST_WORKSPACE', 'BATHER_WORKSPACE'], true)) {
            return "The legacy role {$roleName} has been retired. Assign SALON_WORKER in Grooming Services instead.";
        }
        return null;
    }

    /**
     * Validate and provision a direct password-based employee / System Administrator account,
     * OR delegate unit-scoped invitation creation strictly without creating permanent account
     * or employee rows prior to acceptance.
     *
     * Direct Super Administrator provisioning ($enforcedUnitId === null) always requires a password
     * and creates the account directly without invitations.
     *
     * @param array $input [full_name, first_name, last_name, email, username, business_unit_id, position, roles (ids or names), password, phone, is_invitation]
     * @param int|null $enforcedUnitId If set (for System Admin), forces and validates business_unit_id === $enforcedUnitId
     * @param int|null $actorUserId User ID performing the creation
     * @param PDO|null $db Optional PDO connection override (defaults to Database::pdo())
     * @param EmployeeInvitationService|null $invitationService Optional invitation service override for testing
     * @return array<string, mixed>
     */
    public static function createEmployeeAccount(
        array $input,
        ?int $enforcedUnitId = null,
        ?int $actorUserId = null,
        ?PDO $db = null,
        ?EmployeeInvitationService $invitationService = null
    ): array {
        $db = $db ?? Database::pdo();
        $isInvitation = ($enforcedUnitId !== null) && !empty($input['is_invitation']);

        if ($isInvitation) {
            if ($actorUserId === null || $actorUserId <= 0) {
                return [
                    'ok' => false,
                    'status' => 422,
                    'errors' => [
                        'general' => 'An authorized System Administrator actor is required to create an employee invitation.',
                    ],
                ];
            }
            $invService = $invitationService ?? new EmployeeInvitationService($db);
            return $invService->createInvitationForUnit((int)$actorUserId, $enforcedUnitId, $input);
        }

        $validation = self::validateEmployeeProvisioningInput($input, $enforcedUnitId, $db, true);
        $errors = $validation['errors'];
        $clean = $validation['clean'] ?? null;

        if ($clean !== null) {
            $chk = $db->prepare('SELECT user_account_id FROM user_account WHERE email = ?');
            $chk->execute([$clean['email']]);
            if ($chk->fetchColumn()) {
                $errors['email'] = 'An account with this email address already exists.';
            }

            if ($clean['username'] !== null) {
                $uChk = $db->prepare('SELECT user_account_id FROM user_account WHERE username = ?');
                $uChk->execute([$clean['username']]);
                if ($uChk->fetchColumn()) {
                    $errors['username'] = 'This username is already taken.';
                }
            }
        } elseif (!empty($input['email'])) {
            $email = strtolower(trim((string)$input['email']));
            if (self::isValidEmail($email)) {
                $chk = $db->prepare('SELECT user_account_id FROM user_account WHERE email = ?');
                $chk->execute([$email]);
                if ($chk->fetchColumn()) {
                    $errors['email'] = 'An account with this email address already exists.';
                }
            }
        }

        if ($errors || $clean === null) {
            return ['ok' => false, 'status' => 422, 'errors' => $errors];
        }

        $firstName = $clean['first_name'];
        $lastName = $clean['last_name'];
        $email = $clean['email'];
        $username = $clean['username'];
        $phone = $clean['phone'];
        $unitId = $clean['business_unit_id'];
        $unitName = $clean['business_unit_name'];
        $position = $clean['position_name'];
        $resolvedRoleIds = $clean['role_ids'];
        $resolvedRoleNames = $clean['role_names'];
        $password = $clean['password'];

        try {
            $db->beginTransaction();

            $hash = password_hash($password, PASSWORD_DEFAULT);
            $emailVerified = gmdate('Y-m-d H:i:s');

            $insUa = $db->prepare(
                "INSERT INTO user_account (email, username, password_hash, account_status, is_super_admin, email_verified_at)
                 VALUES (?, ?, ?, 'active', 0, ?)"
            );
            $insUa->execute([$email, $username, $hash, $emailVerified]);
            $uid = (int)$db->lastInsertId();

            $insEmp = $db->prepare(
                "INSERT INTO employee (user_account_id, business_unit_id, first_name, last_name, position, phone, employee_status)
                 VALUES (?, ?, ?, ?, ?, ?, 'active')"
            );
            $insEmp->execute([$uid, $unitId, $firstName, $lastName, $position, $phone]);
            $eid = (int)$db->lastInsertId();

            // Linked customer profile so username login / customer interface context works seamlessly
            $insCust = $db->prepare(
                "INSERT INTO customer (user_account_id, first_name, last_name, phone, customer_status)
                 VALUES (?, ?, ?, ?, 'active')"
            );
            $insCust->execute([$uid, $firstName, $lastName, $phone]);

            $insRole = $db->prepare(
                'INSERT INTO account_role (user_account_id, role_id, business_unit_id) VALUES (?, ?, ?)'
            );
            foreach ($resolvedRoleIds as $rid) {
                $insRole->execute([$uid, $rid, $unitId]);
            }

            $roleListStr = implode(', ', $resolvedRoleNames);
            $actionCode = 'employee.created';
            $summary = "Created employee account $firstName $lastName ($email) in $unitName as '$position' with role(s): $roleListStr.";

            $db->prepare(
                'INSERT INTO audit_log (actor_user_id, business_unit_id, action_code, target_type, target_id, affected_employee_id, summary, new_value, ip_address)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)'
            )->execute([
                $actorUserId,
                $unitId,
                $actionCode,
                'employee',
                $eid,
                $eid,
                mb_substr($summary, 0, 500),
                mb_substr("Position: $position; Roles: $roleListStr", 0, 255),
                substr((string)($_SERVER['REMOTE_ADDR'] ?? ''), 0, 45) ?: null,
            ]);

            $db->commit();
        } catch (Throwable $e) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            return [
                'ok' => false,
                'errors' => ['general' => 'Could not save the account. No partial records were written.'],
            ];
        }

        return [
            'ok' => true,
            'errors' => [],
            'user_id' => $uid,
            'employee_id' => $eid,
            'is_invitation' => false,
        ];
    }

    /**
     * Provision a global System Administrator account (user_account.is_super_admin = 1).
     * Global System Administrators are system-wide identities and do NOT receive an employee
     * record or business-unit account_role assignments.
     *
     * @param array<string, mixed> $input [full_name|first_name+last_name, email, username?, password, phone?]
     * @return array<string, mixed>
     */
    public static function createGlobalSystemAdminAccount(
        array $input,
        ?int $actorUserId = null,
        ?PDO $db = null
    ): array {
        $db = $db ?? Database::pdo();
        $errors = [];

        $fullName = trim((string)($input['full_name'] ?? ''));
        $firstName = trim((string)($input['first_name'] ?? ''));
        $lastName = trim((string)($input['last_name'] ?? ''));

        if ($fullName !== '' && ($firstName === '' || $lastName === '')) {
            $parts = preg_split('/\s+/u', $fullName, 2);
            $firstName = trim($parts[0] ?? '');
            $lastName = trim($parts[1] ?? '');
        }
        if ($firstName === '' || $lastName === '') {
            $errors['full_name'] = 'Enter the System Administrator\'s full name (both first and last name).';
        } elseif (mb_strlen($firstName) > 100 || mb_strlen($lastName) > 100) {
            $errors['full_name'] = 'First and last name must each be at most 100 characters.';
        }

        $email = strtolower(trim((string)($input['email'] ?? '')));
        if (!self::isValidEmail($email)) {
            $errors['email'] = 'Enter a valid email address (for example, admin@vetgrpet.local).';
        } else {
            $chk = $db->prepare('SELECT user_account_id FROM user_account WHERE email = ?');
            $chk->execute([$email]);
            if ($chk->fetchColumn()) {
                $errors['email'] = 'An account with this email address already exists.';
            }
        }

        $usernameRaw = trim((string)($input['username'] ?? ''));
        $username = $usernameRaw !== '' ? strtolower($usernameRaw) : null;
        if ($username !== null) {
            if (!preg_match('/^[a-z0-9_.]{3,60}$/', $username)) {
                $errors['username'] = 'Username must be 3–60 characters using only letters, numbers, underscores, or dots.';
            } else {
                $uChk = $db->prepare('SELECT user_account_id FROM user_account WHERE username = ?');
                $uChk->execute([$username]);
                if ($uChk->fetchColumn()) {
                    $errors['username'] = 'This username is already taken.';
                }
            }
        }

        $password = is_string($input['password'] ?? null) ? $input['password'] : '';
        if (strlen($password) < 10) {
            $errors['password'] = 'Password must be at least 10 characters long.';
        } elseif (strlen($password) > 200) {
            $errors['password'] = 'Password must be at most 200 characters long.';
        }

        $phoneRaw = trim((string)($input['phone'] ?? ''));
        if ($phoneRaw !== '' && !preg_match('/^[0-9+()\-\s]{6,30}$/', $phoneRaw)) {
            $errors['phone'] = 'Enter a valid phone number.';
        }

        if ($errors) {
            return ['ok' => false, 'status' => 422, 'errors' => $errors];
        }

        try {
            $db->beginTransaction();

            $hash = password_hash($password, PASSWORD_DEFAULT);
            $emailVerified = gmdate('Y-m-d H:i:s');

            $insUa = $db->prepare(
                "INSERT INTO user_account (email, username, password_hash, account_status, is_super_admin, email_verified_at)
                 VALUES (?, ?, ?, 'active', 1, ?)"
            );
            $insUa->execute([$email, $username, $hash, $emailVerified]);
            $uid = (int)$db->lastInsertId();

            // Linked customer profile so Customer Interface switching works seamlessly
            $insCust = $db->prepare(
                "INSERT INTO customer (user_account_id, first_name, last_name, phone, customer_status)
                 VALUES (?, ?, ?, ?, 'active')"
            );
            $insCust->execute([$uid, $firstName, $lastName, $phoneRaw !== '' ? $phoneRaw : null]);

            $summary = "Created global System Administrator account $firstName $lastName ($email) with unrestricted system-wide authority.";
            $db->prepare(
                'INSERT INTO audit_log (actor_user_id, business_unit_id, action_code, target_type, target_id, affected_employee_id, summary, new_value, ip_address)
                 VALUES (?, NULL, ?, ?, ?, NULL, ?, ?, ?)'
            )->execute([
                $actorUserId,
                'system_admin.created',
                'user_account',
                $uid,
                mb_substr($summary, 0, 500),
                'Global System Administrator (is_super_admin=1)',
                substr((string)($_SERVER['REMOTE_ADDR'] ?? ''), 0, 45) ?: null,
            ]);

            $db->commit();
        } catch (Throwable $e) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            return [
                'ok' => false,
                'status' => 500,
                'errors' => ['general' => 'Could not save the System Administrator account. No partial records were written.'],
            ];
        }

        return [
            'ok' => true,
            'status' => 201,
            'errors' => [],
            'user_id' => $uid,
            'employee_id' => null,
        ];
    }

    /**
     * Provision a Customer account directly from the System Administrator workspace
     * without affecting the public customer self-signup email OTP flow.
     *
     * @param array<string, mixed> $input [full_name|first_name+last_name, email, username?, password, phone?]
     * @return array<string, mixed>
     */
    public static function createCustomerAccount(
        array $input,
        ?int $actorUserId = null,
        ?PDO $db = null
    ): array {
        $db = $db ?? Database::pdo();
        $errors = [];

        $fullName = trim((string)($input['full_name'] ?? ''));
        $firstName = trim((string)($input['first_name'] ?? ''));
        $lastName = trim((string)($input['last_name'] ?? ''));

        if ($fullName !== '' && ($firstName === '' || $lastName === '')) {
            $parts = preg_split('/\s+/u', $fullName, 2);
            $firstName = trim($parts[0] ?? '');
            $lastName = trim($parts[1] ?? '');
        }
        if ($firstName === '' || $lastName === '') {
            $errors['full_name'] = 'Enter the customer\'s full name (both first and last name).';
        } elseif (mb_strlen($firstName) > 100 || mb_strlen($lastName) > 100) {
            $errors['full_name'] = 'First and last name must each be at most 100 characters.';
        }

        $usernameRaw = trim((string)($input['username'] ?? ''));
        $username = $usernameRaw !== '' ? strtolower($usernameRaw) : null;
        if ($username === null) {
            $errors['username'] = 'Enter a username (3–60 characters using letters, numbers, underscores, or dots).';
        } elseif (!preg_match('/^[a-z0-9_.]{3,60}$/', $username)) {
            $errors['username'] = 'Username must be 3–60 characters using only letters, numbers, underscores, or dots.';
        } else {
            $uChk = $db->prepare('SELECT user_account_id FROM user_account WHERE username = ?');
            $uChk->execute([$username]);
            if ($uChk->fetchColumn()) {
                $errors['username'] = 'This username is already taken.';
            }
        }

        $emailRaw = strtolower(trim((string)($input['email'] ?? '')));
        if ($emailRaw !== '') {
            if (!self::isValidEmail($emailRaw)) {
                $errors['email'] = 'Enter a valid email address.';
            } else {
                $chk = $db->prepare('SELECT user_account_id FROM user_account WHERE email = ?');
                $chk->execute([$emailRaw]);
                if ($chk->fetchColumn()) {
                    $errors['email'] = 'An account with this email address already exists.';
                }
            }
            $email = $emailRaw;
        } elseif ($username !== null && !isset($errors['username'])) {
            $email = $username . '@noemail.pawcarino.local';
            $chk = $db->prepare('SELECT user_account_id FROM user_account WHERE email = ?');
            $chk->execute([$email]);
            if ($chk->fetchColumn()) {
                $errors['username'] = 'This username is already taken.';
            }
        } else {
            $email = '';
        }

        $password = is_string($input['password'] ?? null) ? $input['password'] : '';
        if (strlen($password) < 10) {
            $errors['password'] = 'Password must be at least 10 characters long.';
        } elseif (strlen($password) > 200) {
            $errors['password'] = 'Password must be at most 200 characters long.';
        }

        $phoneRaw = trim((string)($input['phone'] ?? ''));
        if ($phoneRaw !== '' && !preg_match('/^[0-9+()\-\s]{6,30}$/', $phoneRaw)) {
            $errors['phone'] = 'Enter a valid phone number.';
        }

        if ($errors) {
            return ['ok' => false, 'status' => 422, 'errors' => $errors];
        }

        try {
            $db->beginTransaction();

            $hash = password_hash($password, PASSWORD_DEFAULT);
            $emailVerified = gmdate('Y-m-d H:i:s');

            $insUa = $db->prepare(
                "INSERT INTO user_account (email, username, password_hash, account_status, is_super_admin, email_verified_at)
                 VALUES (?, ?, ?, 'active', 0, ?)"
            );
            $insUa->execute([$email, $username, $hash, $emailVerified]);
            $uid = (int)$db->lastInsertId();

            $insCust = $db->prepare(
                "INSERT INTO customer (user_account_id, first_name, last_name, phone, customer_status)
                 VALUES (?, ?, ?, ?, 'active')"
            );
            $insCust->execute([$uid, $firstName, $lastName, $phoneRaw !== '' ? $phoneRaw : null]);
            $cid = (int)$db->lastInsertId();

            $summary = "Created customer account {$firstName} {$lastName} ({$email}).";
            $db->prepare(
                'INSERT INTO audit_log (actor_user_id, business_unit_id, action_code, target_type, target_id, summary, new_value, ip_address)
                 VALUES (?, NULL, ?, ?, ?, ?, ?, ?)'
            )->execute([
                $actorUserId,
                'customer.created',
                'customer',
                $cid,
                mb_substr($summary, 0, 500),
                'active',
                substr((string)($_SERVER['REMOTE_ADDR'] ?? ''), 0, 45) ?: null,
            ]);

            $db->commit();
        } catch (Throwable $e) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            return [
                'ok' => false,
                'status' => 500,
                'errors' => ['general' => 'Could not save the customer account. No partial records were written.'],
            ];
        }

        return [
            'ok' => true,
            'status' => 201,
            'errors' => [],
            'user_id' => $uid,
            'customer_id' => $cid,
        ];
    }

    /**
     * Provision a cross-unit Delivery Personnel account directly from the System Administrator workspace.
     *
     * @param array<string, mixed> $input [full_name|first_name+last_name, email, username?, password, phone?]
     * @return array<string, mixed>
     */
    public static function createDeliveryPersonnelAccount(
        array $input,
        ?int $actorUserId = null,
        ?PDO $db = null
    ): array {
        $db = $db ?? Database::pdo();
        $errors = [];

        $fullName = trim((string)($input['full_name'] ?? ''));
        $firstName = trim((string)($input['first_name'] ?? ''));
        $lastName = trim((string)($input['last_name'] ?? ''));

        if ($fullName !== '' && ($firstName === '' || $lastName === '')) {
            $parts = preg_split('/\s+/u', $fullName, 2);
            $firstName = trim($parts[0] ?? '');
            $lastName = trim($parts[1] ?? '');
        }
        if ($firstName === '' || $lastName === '') {
            $errors['full_name'] = 'Enter the delivery personnel\'s full name (both first and last name).';
        } elseif (mb_strlen($firstName) > 100 || mb_strlen($lastName) > 100) {
            $errors['full_name'] = 'First and last name must each be at most 100 characters.';
        }

        $usernameRaw = trim((string)($input['username'] ?? ''));
        $username = $usernameRaw !== '' ? strtolower($usernameRaw) : null;
        if ($username === null) {
            $errors['username'] = 'Enter a username (3–60 characters using letters, numbers, underscores, or dots).';
        } elseif (!preg_match('/^[a-z0-9_.]{3,60}$/', $username)) {
            $errors['username'] = 'Username must be 3–60 characters using only letters, numbers, underscores, or dots.';
        } else {
            $uChk = $db->prepare('SELECT user_account_id FROM user_account WHERE username = ?');
            $uChk->execute([$username]);
            if ($uChk->fetchColumn()) {
                $errors['username'] = 'This username is already taken.';
            }
        }

        $emailRaw = strtolower(trim((string)($input['email'] ?? '')));
        if ($emailRaw !== '') {
            if (!self::isValidEmail($emailRaw)) {
                $errors['email'] = 'Enter a valid email address.';
            } else {
                $chk = $db->prepare('SELECT user_account_id FROM user_account WHERE email = ?');
                $chk->execute([$emailRaw]);
                if ($chk->fetchColumn()) {
                    $errors['email'] = 'An account with this email address already exists.';
                }
            }
            $email = $emailRaw;
        } elseif ($username !== null && !isset($errors['username'])) {
            $email = $username . '@noemail.pawcarino.local';
            $chk = $db->prepare('SELECT user_account_id FROM user_account WHERE email = ?');
            $chk->execute([$email]);
            if ($chk->fetchColumn()) {
                $errors['username'] = 'This username is already taken.';
            }
        } else {
            $email = '';
        }

        $password = is_string($input['password'] ?? null) ? $input['password'] : '';
        if (strlen($password) < 10) {
            $errors['password'] = 'Password must be at least 10 characters long.';
        } elseif (strlen($password) > 200) {
            $errors['password'] = 'Password must be at most 200 characters long.';
        }

        $phoneRaw = trim((string)($input['phone'] ?? ''));
        if ($phoneRaw !== '' && !preg_match('/^[0-9+()\-\s]{6,30}$/', $phoneRaw)) {
            $errors['phone'] = 'Enter a valid phone number.';
        }

        if ($errors) {
            return ['ok' => false, 'status' => 422, 'errors' => $errors];
        }

        try {
            $db->beginTransaction();

            $roleStmt = $db->prepare("SELECT role_id FROM role WHERE role_name = 'DELIVERY_PERSONNEL' LIMIT 1");
            $roleStmt->execute();
            $roleId = (int)$roleStmt->fetchColumn();
            if ($roleId <= 0) {
                $db->prepare("INSERT INTO role (role_name, description) VALUES ('DELIVERY_PERSONNEL', 'Cross-unit Delivery Personnel')")->execute();
                $roleId = (int)$db->lastInsertId();
            }

            $hash = password_hash($password, PASSWORD_DEFAULT);
            $emailVerified = gmdate('Y-m-d H:i:s');

            $insUa = $db->prepare(
                "INSERT INTO user_account (email, username, password_hash, account_status, is_super_admin, email_verified_at)
                 VALUES (?, ?, ?, 'active', 0, ?)"
            );
            $insUa->execute([$email, $username, $hash, $emailVerified]);
            $uid = (int)$db->lastInsertId();

            // Home unit 1 (Pet Store); Delivery Personnel operate cross-unit across Units 1–3
            $insEmp = $db->prepare(
                "INSERT INTO employee (user_account_id, business_unit_id, first_name, last_name, position, phone, employee_status)
                 VALUES (?, 1, ?, ?, 'Delivery Personnel', ?, 'active')"
            );
            $insEmp->execute([$uid, $firstName, $lastName, $phoneRaw !== '' ? $phoneRaw : null]);
            $eid = (int)$db->lastInsertId();

            $insCust = $db->prepare(
                "INSERT INTO customer (user_account_id, first_name, last_name, phone, customer_status)
                 VALUES (?, ?, ?, ?, 'active')"
            );
            $insCust->execute([$uid, $firstName, $lastName, $phoneRaw !== '' ? $phoneRaw : null]);

            $db->prepare(
                'INSERT INTO account_role (user_account_id, role_id, business_unit_id) VALUES (?, ?, 1)'
            )->execute([$uid, $roleId]);

            $summary = "Created Delivery Personnel account {$firstName} {$lastName} ({$email}).";
            $db->prepare(
                'INSERT INTO audit_log (actor_user_id, business_unit_id, action_code, target_type, target_id, affected_employee_id, summary, new_value, ip_address)
                 VALUES (?, 1, ?, ?, ?, ?, ?, ?, ?)'
            )->execute([
                $actorUserId,
                'delivery_personnel.created',
                'employee',
                $eid,
                $eid,
                mb_substr($summary, 0, 500),
                'Position: Delivery Personnel; Roles: DELIVERY_PERSONNEL',
                substr((string)($_SERVER['REMOTE_ADDR'] ?? ''), 0, 45) ?: null,
            ]);

            $db->commit();
        } catch (Throwable $e) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            return [
                'ok' => false,
                'status' => 500,
                'errors' => ['general' => 'Could not save the Delivery Personnel account. No partial records were written.'],
            ];
        }

        return [
            'ok' => true,
            'status' => 201,
            'errors' => [],
            'user_id' => $uid,
            'employee_id' => $eid,
        ];
    }
}

