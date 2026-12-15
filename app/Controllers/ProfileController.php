<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\Controller;
use App\Core\CSRF;
use App\Core\Session;
use App\Models\Audit;
use App\Services\EmployeeInvitationService;
use PDO;

final class ProfileController extends Controller
{
    /**
     * Determine whether the current authenticated session is in active Employee context.
     * Customer-only sessions, username logins, and employees currently viewing Customer Interface
     * all resolve to false and preserve existing customer profile behavior.
     *
     * @param array<string, mixed> $session
     */
    public static function isEmployeeProfileContext(array $session): bool
    {
        $uid = (int)($session['user_id'] ?? 0);
        if ($uid <= 0) {
            return false;
        }

        $baseContext = (string)($session['base_context'] ?? (!empty($session['employee_id']) ? 'employee' : 'customer'));
        $activeContext = (string)($session['active_context'] ?? $baseContext);
        $authMethod = (string)($session['auth_method'] ?? 'email');

        return $baseContext === 'employee'
            && $activeContext === 'employee'
            && $authMethod !== 'username';
    }

    /**
     * Validate editable employee self-service profile fields only.
     * Read-only fields (email, position, business unit, roles, statuses, IDs) are never accepted.
     *
     * @param array<string, mixed> $input
     * @return array{
     *   ok: bool,
     *   errors: array<string, string>,
     *   clean: array{first_name: string, last_name: string, phone: ?string},
     *   raw: array{first_name: string, last_name: string, phone: string}
     * }
     */
    public static function validateEmployeeProfileInput(array $input): array
    {
        $first = is_string($input['first_name'] ?? null) ? trim($input['first_name']) : '';
        $last = is_string($input['last_name'] ?? null) ? trim($input['last_name']) : '';
        $phone = is_string($input['phone'] ?? null) ? trim($input['phone']) : '';

        $errors = [];
        if ($first === '') {
            $errors['first_name'] = 'Enter your first name.';
        } elseif (mb_strlen($first) > 100) {
            $errors['first_name'] = 'Maximum 100 characters.';
        }

        if ($last === '') {
            $errors['last_name'] = 'Enter your last name.';
        } elseif (mb_strlen($last) > 100) {
            $errors['last_name'] = 'Maximum 100 characters.';
        }

        if ($phone !== '' && !preg_match('/^[0-9+()\-\s]{6,30}$/', $phone)) {
            $errors['phone'] = 'Enter a valid phone number.';
        }

        return [
            'ok' => $errors === [],
            'errors' => $errors,
            'clean' => [
                'first_name' => $first,
                'last_name' => $last,
                'phone' => $phone === '' ? null : $phone,
            ],
            'raw' => [
                'first_name' => $first,
                'last_name' => $last,
                'phone' => $phone,
            ],
        ];
    }

    /**
     * Load the authenticated employee's own profile strictly from the session user_account_id.
     * Enforces active account, active employee/business unit, and invitation acceptance checks.
     * Super Administrators without an active employee record are handled cleanly without fabricating one.
     *
     * @return array{
     *   ok: bool,
     *   code: int,
     *   error?: string,
     *   has_employee_record?: bool,
     *   is_super_admin?: bool,
     *   profile?: array<string, mixed>
     * }
     */
    public static function loadEmployeeProfile(PDO $db, int $userId): array
    {
        if ($userId <= 0) {
            return [
                'ok' => false,
                'code' => 403,
                'error' => 'An active employee account is required to view this profile.',
            ];
        }

        if (EmployeeInvitationService::isAccountBlockedByUnacceptedInvitation($db, $userId)) {
            return [
                'ok' => false,
                'code' => 403,
                'error' => 'Your employee account must complete invitation activation before accessing your employee profile.',
            ];
        }

        $stmt = $db->prepare(
            "SELECT ua.user_account_id,
                    ua.email,
                    ua.email_verified_at,
                    ua.account_status,
                    ua.is_super_admin,
                    e.employee_id,
                    e.first_name,
                    e.last_name,
                    e.phone,
                    e.position,
                    e.employee_status,
                    e.business_unit_id,
                    bu.business_unit_name,
                    bu.business_unit_status
             FROM user_account ua
             LEFT JOIN employee e ON e.user_account_id = ua.user_account_id
             LEFT JOIN business_unit bu ON bu.business_unit_id = e.business_unit_id
             WHERE ua.user_account_id = ?
             LIMIT 1"
        );
        $stmt->execute([$userId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$row || ($row['account_status'] ?? '') !== 'active') {
            return [
                'ok' => false,
                'code' => 403,
                'error' => 'Your account is not active.',
            ];
        }

        $isSuperAdmin = !empty($row['is_super_admin']);
        $employeeId = isset($row['employee_id']) && $row['employee_id'] !== null ? (int)$row['employee_id'] : 0;
        $hasActiveEmployeeRow = $employeeId > 0 && ($row['employee_status'] ?? '') === 'active';

        if (!$hasActiveEmployeeRow) {
            if (!$isSuperAdmin) {
                return [
                    'ok' => false,
                    'code' => 403,
                    'error' => $employeeId > 0
                        ? 'Your employee account is inactive.'
                        : 'No active employee record is associated with this account.',
                ];
            }

            return [
                'ok' => true,
                'code' => 200,
                'has_employee_record' => false,
                'is_system_admin' => true,
                'is_super_admin' => true,
                'profile' => [
                    'employee_id' => null,
                    'user_account_id' => (int)$row['user_account_id'],
                    'first_name' => 'System',
                    'last_name' => 'Administrator',
                    'phone' => null,
                    'email' => (string)($row['email'] ?? ''),
                    'email_verified_at' => $row['email_verified_at'] ?? null,
                    'position' => 'System Administrator',
                    'business_unit_id' => null,
                    'business_unit_name' => 'System-Wide',
                ],
            ];
        }

        $unitId = isset($row['business_unit_id']) && $row['business_unit_id'] !== null
            ? (int)$row['business_unit_id']
            : null;
        if (!$isSuperAdmin && $unitId !== null && ($row['business_unit_status'] ?? '') !== 'active') {
            return [
                'ok' => false,
                'code' => 403,
                'error' => 'Your assigned business unit is currently inactive.',
            ];
        }

        $unitName = trim((string)($row['business_unit_name'] ?? ''));
        if ($unitName === '') {
            $unitName = $isSuperAdmin ? 'System-Wide' : 'Unassigned';
        }

        $position = trim((string)($row['position'] ?? ''));
        if ($isSuperAdmin && strcasecmp($position, 'Super Administrator') === 0) {
            $position = 'System Administrator';
        }

        return [
            'ok' => true,
            'code' => 200,
            'has_employee_record' => true,
            'is_system_admin' => $isSuperAdmin,
            'is_super_admin' => $isSuperAdmin,
            'profile' => [
                'employee_id' => $employeeId,
                'user_account_id' => (int)$row['user_account_id'],
                'first_name' => (string)($row['first_name'] ?? ''),
                'last_name' => (string)($row['last_name'] ?? ''),
                'phone' => $row['phone'] !== null ? (string)$row['phone'] : null,
                'email' => (string)($row['email'] ?? ''),
                'email_verified_at' => $row['email_verified_at'] ?? null,
                'position' => $position,
                'business_unit_id' => $unitId,
                'business_unit_name' => $unitName,
            ],
        ];
    }

    /**
     * Update only allowed self-service fields (first_name, last_name, phone) on the authenticated
     * employee's own active employee record. Never modifies email, position, business unit, roles,
     * permissions, account/employee status, or another employee's record.
     *
     * @param array<string, mixed> $input
     * @return array{
     *   ok: bool,
     *   code: int,
     *   error?: string,
     *   errors?: array<string, string>,
     *   has_employee_record?: bool,
     *   is_super_admin?: bool,
     *   profile?: array<string, mixed>
     * }
     */
    public static function updateEmployeeProfile(PDO $db, int $userId, array $input): array
    {
        $loaded = self::loadEmployeeProfile($db, $userId);
        if (!$loaded['ok']) {
            return $loaded;
        }

        $profile = $loaded['profile'] ?? [];
        if (empty($loaded['has_employee_record'])) {
            return [
                'ok' => false,
                'code' => 422,
                'error' => 'This System Administrator account does not have an editable employee record.',
                'errors' => [],
                'has_employee_record' => false,
                'is_system_admin' => !empty($loaded['is_super_admin']),
                'is_super_admin' => !empty($loaded['is_super_admin']),
                'profile' => $profile,
            ];
        }

        $validation = self::validateEmployeeProfileInput($input);
        if (!$validation['ok']) {
            return [
                'ok' => false,
                'code' => 422,
                'error' => 'Please correct the highlighted fields.',
                'errors' => $validation['errors'],
                'has_employee_record' => true,
                'is_super_admin' => !empty($loaded['is_super_admin']),
                'profile' => array_merge($profile, $validation['raw']),
            ];
        }

        $clean = $validation['clean'];
        $employeeId = (int)$profile['employee_id'];

        // employee_id and user_account_id come strictly from the authenticated session + DB lookup
        $stmt = $db->prepare(
            "UPDATE employee
             SET first_name = ?, last_name = ?, phone = ?, updated_at = NOW()
             WHERE employee_id = ? AND user_account_id = ? AND employee_status = 'active'"
        );
        $stmt->execute([
            $clean['first_name'],
            $clean['last_name'],
            $clean['phone'],
            $employeeId,
            $userId,
        ]);

        $oldSummary = trim(($profile['first_name'] ?? '') . ' ' . ($profile['last_name'] ?? ''))
            . ' | ' . (($profile['phone'] ?? '') !== '' ? (string)$profile['phone'] : 'none');
        $newSummary = trim($clean['first_name'] . ' ' . $clean['last_name'])
            . ' | ' . ($clean['phone'] ?? 'none');
        $unitId = isset($profile['business_unit_id']) && $profile['business_unit_id'] !== null
            ? (int)$profile['business_unit_id']
            : 0;

        if ($unitId > 0) {
            Audit::record(
                $db,
                'employee.profile.updated',
                'Employee updated own profile contact details.',
                $unitId,
                $userId,
                $employeeId,
                $oldSummary,
                $newSummary,
                'employee',
                $employeeId
            );
        } else {
            $ip = $_SERVER['REMOTE_ADDR'] ?? null;
            $auditStmt = $db->prepare(
                'INSERT INTO audit_log (actor_user_id, business_unit_id, action_code, target_type, target_id, affected_employee_id, summary, old_value, new_value, ip_address)
                 VALUES (?, NULL, ?, ?, ?, ?, ?, ?, ?, ?)'
            );
            $auditStmt->execute([
                $userId,
                'employee.profile.updated',
                'employee',
                $employeeId,
                $employeeId,
                'Employee updated own profile contact details.',
                mb_substr($oldSummary, 0, 255),
                mb_substr($newSummary, 0, 255),
                is_string($ip) ? substr($ip, 0, 45) : null,
            ]);
        }

        return [
            'ok' => true,
            'code' => 200,
            'has_employee_record' => true,
            'is_super_admin' => !empty($loaded['is_super_admin']),
            'profile' => array_merge($profile, $clean),
        ];
    }

    public function show(): void
    {
        $uid = Session::get('user_id');
        if (!$uid) {
            Session::set('return_to', $_SERVER['REQUEST_URI'] ?? '/profile');
            $this->redirect('/login');
        }

        if (self::isEmployeeProfileContext($_SESSION)) {
            $res = self::loadEmployeeProfile($this->db, (int)$uid);
            if (!$res['ok']) {
                $this->forbidden((string)($res['error'] ?? 'Unable to load your employee profile.'));
            }
            $this->render('profile', [
                'title' => 'My Profile',
                'isEmployeeProfile' => true,
                'hasEmployeeRecord' => !empty($res['has_employee_record']),
                'isSuperAdminProfile' => !empty($res['is_super_admin']),
                'emp' => $res['profile'] ?? [],
                'errors' => [],
            ]);
            return;
        }

        [$uid, $cid] = $this->requireCustomer();
        $c = $this->load($uid, $cid);
        $isStaffOrAdmin = \App\Services\RiderApplicationService::isUserAlreadyStaffOrAdmin($this->db, (int)$uid);
        $isVerifiedCustomer = !empty($c['email_verified_at']);
        $riderApp = !$isStaffOrAdmin ? \App\Services\RiderApplicationService::getLatestForUser($this->db, (int)$uid) : null;
        $this->render('profile', [
            'title' => 'Profile',
            'c' => $c,
            'zamboangaBarangays' => $this->loadZamboangaBarangays(),
            'showRiderApplicationSection' => !$isStaffOrAdmin,
            'isVerifiedCustomer' => $isVerifiedCustomer,
            'riderApplication' => $riderApp,
            'riderVehicleTypes' => \App\Services\RiderApplicationService::ALLOWED_VEHICLE_TYPES,
            'errors' => [],
        ]);
    }

    public function submitRiderApplication(): void
    {
        $expectsJson = str_contains((string)($_SERVER['HTTP_ACCEPT'] ?? ''), 'application/json')
            || strtolower((string)($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '')) === 'xmlhttprequest';

        $uid = Session::get('user_id');
        if (!$uid) {
            if ($expectsJson) {
                http_response_code(401);
                header('Content-Type: application/json; charset=utf-8');
                echo json_encode(['ok' => false, 'error' => 'Please sign in to submit your application.']);
                exit;
            }
            $this->redirectUnauthenticated('/login', true, '/profile');
        }

        [$uid, $cid] = $this->requireCustomer();
        CSRF::check();

        try {
            $licenseFile = isset($_FILES['license_photo']) && is_array($_FILES['license_photo'])
                ? $_FILES['license_photo']
                : null;
            $result = \App\Services\RiderApplicationService::submit($this->db, (int)$uid, $_POST, $licenseFile);
            if ($expectsJson) {
                http_response_code(200);
                header('Content-Type: application/json; charset=utf-8');
                echo json_encode([
                    'ok' => true,
                    'application_id' => $result['application_id'],
                    'status' => 'Pending',
                    'message' => 'Your Delivery Personnel application has been submitted and is now pending System Administrator review.',
                ]);
                exit;
            }
            Session::flash('success', 'Your Delivery Personnel application has been submitted and is now pending System Administrator review.');
        } catch (\RuntimeException $e) {
            $code = (int)$e->getCode();
            $httpStatus = in_array($code, [403, 404, 409, 422], true) ? $code : 422;
            if ($expectsJson) {
                http_response_code($httpStatus);
                header('Content-Type: application/json; charset=utf-8');
                echo json_encode([
                    'ok' => false,
                    'error' => $e->getMessage(),
                ]);
                exit;
            }
            Session::flash('error', $e->getMessage());
        }
        $this->redirect('/profile#rider-application');
    }

    public function update(): void
    {
        $uid = Session::get('user_id');
        if (!$uid) {
            Session::set('return_to', '/profile');
            $this->redirect('/login');
        }

        if (self::isEmployeeProfileContext($_SESSION)) {
            CSRF::check();
            $res = self::updateEmployeeProfile($this->db, (int)$uid, $_POST);
            if (!$res['ok']) {
                if (($res['code'] ?? 500) === 403) {
                    $this->forbidden((string)($res['error'] ?? 'Unable to update your employee profile.'));
                }
                http_response_code(422);
                $this->render('profile', [
                    'title' => 'My Profile',
                    'isEmployeeProfile' => true,
                    'hasEmployeeRecord' => !empty($res['has_employee_record']),
                    'isSuperAdminProfile' => !empty($res['is_super_admin']),
                    'emp' => $res['profile'] ?? [],
                    'errors' => $res['errors'] ?? [],
                    'formError' => empty($res['has_employee_record']) ? ($res['error'] ?? null) : null,
                ]);
                return;
            }
            Session::flash('success', 'Employee profile updated.');
            $this->redirect('/profile');
        }

        [$uid, $cid] = $this->requireCustomer();
        CSRF::check();
        $f = [];
        foreach (['first_name', 'middle_name', 'last_name', 'phone', 'address_barangay_id', 'address_street', 'address_unit'] as $k) {
            $f[$k] = trim($this->post($k));
        }
        $errors = [];
        if ($f['first_name'] === '' || mb_strlen($f['first_name']) > 100) $errors['first_name'] = 'Enter your first name.';
        if ($f['middle_name'] !== '' && mb_strlen($f['middle_name']) > 100) $errors['middle_name'] = 'Maximum 100 characters.';
        if ($f['last_name'] === '' || mb_strlen($f['last_name']) > 100) $errors['last_name'] = 'Enter your last name.';
        if ($f['phone'] !== '' && !preg_match('/^[0-9+()\-\s]{6,30}$/', $f['phone'])) $errors['phone'] = 'Enter a valid phone number.';
        if (mb_strlen($f['address_street']) > 255) $errors['address_street'] = 'Maximum 255 characters.';
        if (mb_strlen($f['address_unit']) > 120) $errors['address_unit'] = 'Maximum 120 characters.';

        $rawBrgy = $f['address_barangay_id'];
        $hasAnyAddress = ($rawBrgy !== '' || $f['address_street'] !== '' || $f['address_unit'] !== '');
        $resolvedBrgyId = null;
        $resolvedBrgyName = null;

        if ($hasAnyAddress) {
            if ($rawBrgy === \App\Services\DeliveryFeeCalculatorService::OUTSIDE_BARANGAY_VALUE) {
                $resolvedBrgyId = null;
                $resolvedBrgyName = 'Outside Supported Barangays';
            } elseif ($rawBrgy !== '' && ctype_digit($rawBrgy) && (int)$rawBrgy > 0) {
                $bStmt = $this->db->prepare('SELECT barangay_id, barangay_name FROM zamboanga_barangay WHERE barangay_id = ? LIMIT 1');
                $bStmt->execute([(int)$rawBrgy]);
                $bRow = $bStmt->fetch(PDO::FETCH_ASSOC);
                if (!$bRow) {
                    $errors['address_barangay_id'] = 'Select a valid Zamboanga City barangay.';
                } else {
                    $resolvedBrgyId = (int)$bRow['barangay_id'];
                    $resolvedBrgyName = (string)$bRow['barangay_name'];
                }
            } else {
                $errors['address_barangay_id'] = 'Select your barangay.';
            }

            if ($f['address_street'] === '') {
                $errors['address_street'] = 'Enter your Drive / Street (Dr. / St.).';
            }
        }

        if ($errors) {
            http_response_code(422);
            $c = $this->load($uid, $cid);
            $merged = array_merge($c, [
                'first_name' => $f['first_name'],
                'middle_name' => $f['middle_name'],
                'last_name' => $f['last_name'],
                'phone' => $f['phone'],
                'address_barangay_id' => $rawBrgy,
                'address_barangay_name' => $resolvedBrgyName ?? $c['address_barangay_name'] ?? '',
                'address_street' => $f['address_street'],
                'address_unit' => $f['address_unit'],
            ]);
            $this->render('profile', [
                'title' => 'Profile',
                'c' => $merged,
                'zamboangaBarangays' => $this->loadZamboangaBarangays(),
                'errors' => $errors,
            ]);
            return;
        }

        $n = fn($v) => $v === '' ? null : $v;
        $legacyAddr1 = $hasAnyAddress
            ? ($f['address_street'] . ($resolvedBrgyName && $resolvedBrgyId !== null ? ', Brgy. ' . $resolvedBrgyName : ''))
            : null;
        $legacyAddr2 = $hasAnyAddress ? $n($f['address_unit']) : null;
        $legacyCity = $hasAnyAddress ? \App\Services\DeliveryFeeCalculatorService::DEFAULT_CITY : null;
        $legacyProv = $hasAnyAddress ? \App\Services\DeliveryFeeCalculatorService::DEFAULT_PROVINCE : null;
        $legacyZip = $hasAnyAddress ? '7000' : null;

        // customer_id comes from the session, never from the request
        $this->db->prepare(
            'UPDATE customer
             SET first_name=?, middle_name=?, last_name=?, phone=?,
                 address_barangay_id=?, address_barangay_name=?, address_street=?, address_unit=?,
                 address_line1=?, address_line2=?, city=?, province=?, postal_code=?
             WHERE customer_id=?'
        )->execute([
            $f['first_name'],
            $n($f['middle_name']),
            $f['last_name'],
            $n($f['phone']),
            $resolvedBrgyId,
            $resolvedBrgyName,
            $hasAnyAddress ? $f['address_street'] : null,
            $hasAnyAddress ? $n($f['address_unit']) : null,
            $legacyAddr1,
            $legacyAddr2,
            $legacyCity,
            $legacyProv,
            $legacyZip,
            $cid,
        ]);
        Session::flash('success', 'Profile updated.');
        $this->redirect('/profile');
    }

    public function updateWallets(): void
    {
        $uid = Session::get('user_id');
        if (!$uid) {
            Session::set('return_to', '/profile');
            $this->redirect('/login');
        }

        if (self::isEmployeeProfileContext($_SESSION)) {
            CSRF::check();
            $this->forbidden('Linked payment accounts are only available in the Customer interface.');
        }

        [, $cid] = $this->requireCustomer();
        CSRF::check();

        $service = strtolower(trim($this->post('wallet_service')));
        $action = strtolower(trim($this->post('wallet_action', 'save')));
        if (!in_array($service, ['gcash', 'maya'], true)) {
            Session::flash('error', 'Unsupported wallet type.');
            $this->redirect('/profile');
        }

        $label = $service === 'gcash' ? 'GCash' : 'Maya';
        $mobCol = $service . '_mobile';
        $verCol = $service . '_verified';

        if ($action === 'remove') {
            $this->db->prepare("UPDATE customer SET {$mobCol} = NULL, {$verCol} = 0 WHERE customer_id = ?")
                ->execute([$cid]);
            Session::flash('success', "{$label} account removed from your profile.");
            $this->redirect('/profile');
        }

        $rawMobile = trim($this->post('wallet_mobile'));
        $cleanMobile = preg_replace('/[^0-9+]/', '', $rawMobile) ?? '';
        if ($cleanMobile === '' || strlen($cleanMobile) < 10 || strlen($cleanMobile) > 15) {
            Session::flash('error', "Enter a valid {$label} mobile number (e.g. 09171234567).");
            $this->redirect('/profile');
        }

        $this->db->prepare("UPDATE customer SET {$mobCol} = ?, {$verCol} = 1 WHERE customer_id = ?")
            ->execute([$cleanMobile, $cid]);
        Session::flash('success', "{$label} account ({$cleanMobile}) registered and verified.");
        $this->redirect('/profile');
    }

    private function loadZamboangaBarangays(): array
    {
        try {
            $stmt = $this->db->query(
                "SELECT barangay_id, barangay_name, district
                 FROM zamboanga_barangay
                 WHERE is_active = 1
                 ORDER BY district ASC, barangay_name ASC"
            );
            return $stmt ? $stmt->fetchAll(PDO::FETCH_ASSOC) : [];
        } catch (\Throwable $e) {
            return [];
        }
    }

    private function load(int $uid, int $cid): array
    {
        $s = $this->db->prepare('SELECT c.*, ua.email, ua.email_verified_at FROM customer c JOIN user_account ua ON ua.user_account_id=c.user_account_id WHERE c.customer_id=? AND ua.user_account_id=?');
        $s->execute([$cid, $uid]);
        return $s->fetch() ?: $this->notFound();
    }
}
