<?php
declare(strict_types=1);

namespace App\Core;

use App\Models\Units;
use App\Services\EmployeeInvitationService;
use PDO;

final class Database
{
    private static ?PDO $pdo = null;

    public static function pdo(): PDO
    {
        if (self::$pdo === null) {
            // config/database.php builds $pdo from .env (credentials never leave that file)
            require dirname(__DIR__, 2) . '/config/database.php';
            /** @var PDO $pdo */
            self::$pdo = $pdo;
        }
        return self::$pdo;
    }
}

final class Session
{
    public static function start(): void
    {
        if (session_status() !== PHP_SESSION_NONE) {
            return;
        }
        $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off');
        ini_set('session.use_strict_mode', '1');
        ini_set('session.use_only_cookies', '1');
        session_name('VETGRPETSESS');
        session_set_cookie_params([
            'lifetime' => 0,
            'path' => '/',
            'secure' => $https,
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
        session_start();
    }

    public static function get(string $k, mixed $d = null): mixed { return $_SESSION[$k] ?? $d; }
    public static function set(string $k, mixed $v): void { $_SESSION[$k] = $v; }
    public static function forget(string $k): void { unset($_SESSION[$k]); }

    public static function login(array $data): void
    {
        $flashes = $_SESSION['_flash'] ?? [];
        $returnTo = $_SESSION['return_to'] ?? null;
        $guestCarts = $_SESSION['guest_carts'] ?? null;
        session_regenerate_id(true);
        $_SESSION = [];
        if ($flashes) {
            $_SESSION['_flash'] = $flashes;
        }
        if ($returnTo !== null) {
            $_SESSION['return_to'] = $returnTo;
        }
        if ($guestCarts !== null) {
            $_SESSION['guest_carts'] = $guestCarts;
        }
        foreach ($data as $k => $v) {
            $_SESSION[$k] = $v;
        }
        $_SESSION['csrf'] = bin2hex(random_bytes(32));
    }

    public static function destroy(): void
    {
        $_SESSION = [];
        if (ini_get('session.use_cookies')) {
            $p = session_get_cookie_params();
            setcookie(session_name(), '', time() - 42000, $p['path'], $p['domain'], $p['secure'], $p['httponly']);
        }
        session_destroy();
    }

    public static function flash(string $type, string $msg): void { $_SESSION['_flash'][] = [$type, $msg]; }

    public static function pullFlash(): array
    {
        $f = $_SESSION['_flash'] ?? [];
        unset($_SESSION['_flash']);
        return $f;
    }
}

final class CSRF
{
    public static function token(): string
    {
        if (empty($_SESSION['csrf'])) {
            $_SESSION['csrf'] = bin2hex(random_bytes(32));
        }
        return $_SESSION['csrf'];
    }

    public static function field(): string
    {
        return '<input type="hidden" name="csrf_token" value="' . htmlspecialchars(self::token(), ENT_QUOTES, 'UTF-8') . '">';
    }

    public static function check(bool $isolateSessionChrome = false): void
    {
        $sent = $_POST['csrf_token'] ?? '';
        if (!is_string($sent) || !hash_equals(self::token(), $sent)) {
            if (AsyncContext::expectsJsonError()) {
                AsyncContext::emitJsonError(
                    'csrf_mismatch',
                    'Your form expired. Refresh the page and try again.',
                    419
                );
            }
            http_response_code(419);
            $data = ['code' => 419, 'message' => 'Your form expired. Go back, refresh the page and try again.'];
            if ($isolateSessionChrome) {
                $data['isolateSessionChrome'] = true;
            }
            Controller::renderStatic('errors/error', $data);
            exit;
        }
    }
}

final class Router
{
    private array $routes = [];

    public function get(string $p, string $c, string $m): void { $this->routes['GET'][] = [$p, $c, $m]; }
    public function post(string $p, string $c, string $m): void { $this->routes['POST'][] = [$p, $c, $m]; }

    public function dispatch(string $uri, string $method): void
    {
        $path = rtrim((string)parse_url($uri, PHP_URL_PATH), '/') ?: '/';

        // Block any direct HTTP DELETE attempts against catalog or employee resources (no hard deletes)
        if (strtoupper($method) === 'DELETE' && (
            str_contains($path, '/services')
            || str_contains($path, '/products')
            || str_contains($path, '/employees')
        )) {
            if (AsyncContext::expectsJsonError()) {
                AsyncContext::emitJsonError('hard_delete_disabled', 'Hard deletion is disabled. Use Deactivate instead.', 403);
            }
            http_response_code(403);
            Controller::renderStatic('errors/error', [
                'code' => 403,
                'message' => 'Hard deletion is disabled. Use Deactivate instead.',
            ]);
            return;
        }

        // Central middleware checks for authenticated sessions:
        // 1. Immediate access revocation for deactivated accounts/employees
        // 2. Checked-In Operational Gate for non-exempt operational employees
        $this->enforceSessionAndOperationalGates($path, strtoupper($method));

        foreach ($this->routes[$method] ?? [] as [$pattern, $class, $action]) {
            $re = '#^' . preg_replace_callback('/\{(\w+)\}/', static function (array $matches): string {
                $name = $matches[1];
                return $name === 'token' ? "(?P<{$name}>[A-Za-z0-9_-]+)" : "(?P<{$name}>[0-9]+)";
            }, $pattern) . '$#';
            if (preg_match($re, $path, $m)) {
                $args = [];
                foreach ($m as $key => $val) {
                    if (!is_string($key)) {
                        continue;
                    }
                    $args[] = $key === 'token' ? (string)$val : (int)$val;
                }
                $cls = "App\\Controllers\\$class";
                (new $cls())->$action(...$args);
                return;
            }
        }
        if (AsyncContext::expectsJsonError()) {
            AsyncContext::emitJsonError('not_found', 'That page does not exist.', 404);
        }
        http_response_code(404);
        Controller::renderStatic('errors/error', ['code' => 404, 'message' => 'That page does not exist.']);
    }

    /**
     * Central session-status verification and Checked-In Operational Gate.
     *
     * 1. Immediate Access Revocation: On every authenticated request, verifies the user's
     *    account (and employee profile when operating in employee context) is still active.
     *    If deactivated, destroys the session and redirects to login with a clear message.
     * 2. Checked-In Operational Gate: Blocks regular operational employees from operational
     *    routes and POST mutations unless they have an active open shift (after lazy auto-checkout
     *    reconciliation). Always allows Attendance, Profile, and Sign Out. Exempts Business Managers
     *    and System Administrators.
     */
    private function enforceSessionAndOperationalGates(string $path, string $method): void
    {
        $uid = Session::get('user_id');
        if (!$uid) {
            return;
        }

        // Never intercept sign-out or auth entry routes
        if (
            $path === '/logout'
            || str_starts_with($path, '/login')
            || $path === '/staff/login'
            || str_starts_with($path, '/register')
            || str_starts_with($path, '/invitations')
        ) {
            return;
        }

        $pdo = Database::pdo();
        $uidInt = (int)$uid;

        // 1. Verify account is still active
        $acctStmt = $pdo->prepare(
            'SELECT account_status, is_super_admin FROM user_account WHERE user_account_id = ? LIMIT 1'
        );
        $acctStmt->execute([$uidInt]);
        $acct = $acctStmt->fetch(PDO::FETCH_ASSOC);

        if (!$acct || (string)($acct['account_status'] ?? '') !== 'active') {
            $this->revokeDeactivatedSession('Your account has been deactivated. Please contact your Business Manager or System Administrator.');
        }

        $isSuperAdmin = !empty($acct['is_super_admin']);
        $baseContext = (string)Session::get('base_context', (Session::get('employee_id') || $isSuperAdmin) ? 'employee' : 'customer');
        $activeContext = (string)Session::get('active_context', $baseContext);
        $authMethod = (string)Session::get('auth_method', 'email');

        // Verify employee profile is still active when operating in employee context
        $empRow = null;
        if ($baseContext === 'employee' && $activeContext === 'employee' && $authMethod !== 'username' && !$isSuperAdmin) {
            $sessionEmpId = (int)Session::get('employee_id', 0);
            if ($sessionEmpId > 0) {
                $empStmt = $pdo->prepare(
                    'SELECT employee_id, business_unit_id, employee_status FROM employee WHERE employee_id = ? AND user_account_id = ? LIMIT 1'
                );
                $empStmt->execute([$sessionEmpId, $uidInt]);
                $empRow = $empStmt->fetch(PDO::FETCH_ASSOC) ?: null;
            } else {
                $empStmt = $pdo->prepare(
                    'SELECT employee_id, business_unit_id, employee_status FROM employee WHERE user_account_id = ? ORDER BY employee_id ASC LIMIT 1'
                );
                $empStmt->execute([$uidInt]);
                $empRow = $empStmt->fetch(PDO::FETCH_ASSOC) ?: null;
            }

            if (!$empRow || (string)($empRow['employee_status'] ?? '') !== 'active') {
                $this->revokeDeactivatedSession('Your employee account has been deactivated. Please contact your Business Manager or System Administrator.');
            }
        }

        // 2. Checked-In Operational Gate (only for employee-context operational routes)
        if ($baseContext !== 'employee' || $activeContext !== 'employee' || $authMethod === 'username') {
            return;
        }

        // Always-accessible routes (never blocked by the Checked-In Gate): Attendance, Profile, Sign Out, Switchers
        if (
            $path === '/staff/attendance'
            || str_starts_with($path, '/staff/attendance/')
            || $path === '/profile'
            || str_starts_with($path, '/profile/')
            || $path === '/switch-interface'
            || $path === '/customer-interface'
            || $path === '/workspace'
            || $path === '/session/context'
        ) {
            return;
        }

        // Only gate operational staff routes (Business Manager /manager/* and System Admin /sysadmin/*, /system-admin/*, /super-admin/* remain exempt)
        $operationalUnitId = null;
        if (str_starts_with($path, '/petstore/receptionist') || str_starts_with($path, '/delivery')) {
            $operationalUnitId = 1;
        } elseif (
            str_starts_with($path, '/vetclinic/receptionist')
            || str_starts_with($path, '/vetclinic/vet')
            || str_starts_with($path, '/vet/clinical')
        ) {
            $operationalUnitId = 2;
        } elseif (
            str_starts_with($path, '/grooming/receptionist')
            || $path === '/staff/workspace'
            || $path === '/staff/overview'
            || str_starts_with($path, '/staff/appointments')
            || str_starts_with($path, '/staff/inventory-access')
        ) {
            $operationalUnitId = (int)($empRow['business_unit_id'] ?? 3);
        }

        if ($operationalUnitId === null) {
            return;
        }

        // Exempt Role: Business Managers are exempt from the Checked-In Gate.
        // System Administrators are exempt in System Admin & Business Manager interfaces,
        // but ARE subject to the Checked-In Gate when operating any switched operational interface.
        $attendanceService = new \App\Services\EmployeeAttendanceService($pdo);
        if (!$isSuperAdmin && $attendanceService->userHasAnyActiveBusinessManagerRole($uidInt)) {
            return;
        }

        if ($isSuperAdmin) {
            $saEmpStmt = $pdo->prepare(
                "SELECT employee_id
                 FROM employee
                 WHERE user_account_id = ? AND employee_status = 'active'
                 ORDER BY (business_unit_id = ?) DESC, employee_id ASC
                 LIMIT 1"
            );
            $saEmpStmt->execute([$uidInt, $operationalUnitId]);
            $empId = (int)($saEmpStmt->fetchColumn() ?: 0);
            $unitId = $operationalUnitId;
        } else {
            $empId = (int)($empRow['employee_id'] ?? Session::get('employee_id', 0));
            $unitId = (int)($empRow['business_unit_id'] ?? $operationalUnitId);
        }

        $check = $attendanceService->hasApprovedAttendanceToday($empId, $unitId);
        if (!empty($check['checked_in'])) {
            return;
        }

        // Preserve active operational interface in session so /staff/attendance shows the right unit context
        if ($isSuperAdmin) {
            $detectedIface = null;
            if (str_starts_with($path, '/petstore/receptionist')) {
                $detectedIface = 'petstore-receptionist';
            } elseif (str_starts_with($path, '/delivery')) {
                $detectedIface = 'delivery-personnel';
            } elseif (str_starts_with($path, '/grooming/receptionist')) {
                $detectedIface = 'grooming-receptionist';
            } elseif (str_starts_with($path, '/vetclinic/receptionist')) {
                $detectedIface = 'vetclinic-receptionist';
            } elseif (str_starts_with($path, '/vetclinic/vet') || str_starts_with($path, '/vet/clinical')) {
                $curIface = (string)Session::get('active_workspace_interface', '');
                if (!in_array($curIface, ['vetclinic-lead-vet', 'vetclinic-associate-vet', 'vetclinic-vet-nurse', 'vetclinic-vet-assistant'], true)) {
                    $detectedIface = 'vetclinic-lead-vet';
                }
            } elseif (str_starts_with($path, '/staff/appointments') || $path === '/staff/overview' || $path === '/staff/workspace') {
                $detectedIface = 'grooming-salon-worker';
            }
            if ($detectedIface !== null) {
                Session::set('active_workspace_interface', $detectedIface);
            }
        }

        $msg = (string)($check['error'] ?? 'Daily attendance approval is required before performing operational actions. Please check in on the Attendance page.');

        // Allow basic GET/HEAD navigation of operational interfaces; show a non-blocking banner in layout.php
        if ($method === 'GET' || $method === 'HEAD') {
            $GLOBALS['_pawcarino_attendance_gate_banner'] = $msg;
            return;
        }

        // Block all mutating operational actions (POST/PUT/PATCH/DELETE) server-side
        if (AsyncContext::expectsJsonError()) {
            AsyncContext::emitJsonError(
                'attendance_required',
                $msg,
                403,
                ['redirect_url' => '/staff/attendance']
            );
        }

        http_response_code(403);
        Controller::renderStatic('errors/error', [
            'code' => 403,
            'message' => $msg,
        ]);
        exit;
    }

    private function revokeDeactivatedSession(string $message): never
    {
        Session::destroy();
        Session::start();
        if (AsyncContext::expectsJsonError()) {
            AsyncContext::emitJsonError(
                'account_inactive',
                $message,
                401,
                ['redirect_url' => '/login'],
                [AsyncContext::HEADER_REDIRECT => '/login']
            );
        }
        Session::flash('error', $message);
        header('Location: /login', true, 302);
        exit;
    }
}

abstract class Controller
{
    protected PDO $db;

    public function __construct()
    {
        $this->db = Database::pdo();
    }

    public static function renderStatic(string $view, array $data = []): void
    {
        extract($data, EXTR_SKIP);
        ob_start();
        require dirname(__DIR__) . "/Views/$view.php";
        $content = ob_get_clean();
        $flashes = !empty($isolateSessionChrome) ? [] : Session::pullFlash();
        $title = $title ?? 'PawCariño';
        require dirname(__DIR__) . '/Views/layout.php';
    }

    protected function render(string $view, array $data = []): void
    {
        self::renderStatic($view, $data);
    }

    protected function renderStandalone(string $view, array $data = []): void
    {
        extract($data, EXTR_SKIP);
        require dirname(__DIR__) . "/Views/$view.php";
    }

    protected function redirect(string $url): never
    {
        $code = http_response_code();
        $status = ($code && $code !== 200) ? $code : 302;
        header('Location: ' . $url, true, $status);
        exit;
    }

    protected function post(string $key, string $default = ''): string
    {
        $v = $_POST[$key] ?? $default;
        return is_string($v) ? trim($v) : $default;
    }

    protected function forbidden(string $message = 'You do not have access to this page.'): never
    {
        if (AsyncContext::expectsJsonError()) {
            AsyncContext::emitJsonError('forbidden', $message, 403);
        }
        http_response_code(403);
        self::renderStatic('errors/error', ['code' => 403, 'message' => $message]);
        exit;
    }

    protected function notFound(): never
    {
        if (AsyncContext::expectsJsonError()) {
            AsyncContext::emitJsonError('not_found', 'We could not find that.', 404);
        }
        http_response_code(404);
        self::renderStatic('errors/error', ['code' => 404, 'message' => 'We could not find that.']);
        exit;
    }

    /**
     * Resolve an allowlisted partial region when X-PawCarino-Async: partial is present.
     * Fails closed with HTTP 400 JSON if the requested target is missing, malformed, or disallowed.
     *
     * @param list<string> $allowedRegions
     */
    protected function requestedAsyncRegion(array $allowedRegions): ?string
    {
        if (!AsyncContext::isPartialMode()) {
            return null;
        }
        $region = AsyncContext::resolveAllowedRegion($allowedRegions);
        if ($region === null) {
            AsyncContext::emitJsonError('invalid_region', 'Invalid update target.', 400);
        }
        return $region;
    }

    protected function isAsyncJsonRequest(): bool
    {
        return AsyncContext::isJsonMode();
    }

    /**
     * @param array<string, mixed> $payload
     * @param array<string, string> $headers
     */
    protected function respondJsonPayload(array $payload, int $status = 200, array $headers = []): never
    {
        AsyncContext::emitJson($payload, $status, $headers);
    }

    /**
     * Render a server-owned partial PHP view into an HTML string without layout chrome.
     *
     * @param array<string, mixed> $data
     */
    protected function renderPartialToString(string $view, array $data = []): string
    {
        extract($data, EXTR_SKIP);
        ob_start();
        require dirname(__DIR__) . "/Views/$view.php";
        return (string)ob_get_clean();
    }

    /**
     * Emit a verified partial HTML response for an allowlisted region.
     *
     * @param array<string, mixed> $data
     * @param array<string, scalar> $stats
     */
    protected function renderPartialView(
        string $region,
        string $view,
        array $data = [],
        int $status = 200,
        array $stats = []
    ): never {
        $html = $this->renderPartialToString($view, $data);
        if (!headers_sent()) {
            http_response_code($status);
            header('Content-Type: text/html; charset=UTF-8');
            AsyncContext::sendNoStoreHeaders(true);
            header(AsyncContext::HEADER_PARTIAL . ': ' . $region);
            if ($stats !== []) {
                // Keep header strictly ASCII (\uXXXX escaped) because Fetch API decodes HTTP headers as ISO-8859-1.
                $encodedStats = json_encode($stats, JSON_UNESCAPED_SLASHES);
                if ($encodedStats !== false) {
                    header(AsyncContext::HEADER_STATS . ': ' . $encodedStats);
                }
            }
        }
        echo $html;
        exit;
    }

    /**
     * Handle unauthenticated access cleanly across document, partial, and json modes.
     */
    protected function redirectUnauthenticated(
        string $loginUrl = '/login',
        bool $saveReturnTo = true,
        string $fallbackReturnTo = '/'
    ): never {
        if (AsyncContext::expectsJsonError()) {
            AsyncContext::emitJsonError(
                'unauthenticated',
                'Your session has expired. Please sign in again.',
                401,
                ['redirect_url' => $loginUrl],
                [AsyncContext::HEADER_REDIRECT => $loginUrl]
            );
        }
        if ($saveReturnTo) {
            Session::set('return_to', $_SERVER['REQUEST_URI'] ?? $fallbackReturnTo);
        }
        $this->redirect($loginUrl);
    }

    /**
     * Resolve an active employee_id for a Global System Administrator, lazily provisioning
     * an active employee record when none exists so System Administrators operating any
     * switched workspace are never forced into read-only oversight mode.
     */
    protected function resolveOrProvisionSystemAdminEmployeeId(int $uid, int $businessUnitId): int
    {
        $stmt = $this->db->prepare(
            "SELECT e.employee_id
             FROM employee e
             WHERE e.user_account_id = ? AND e.employee_status = 'active'
             ORDER BY (e.business_unit_id = ?) DESC, e.employee_id ASC
             LIMIT 1"
        );
        $stmt->execute([$uid, $businessUnitId]);
        $existingId = (int)($stmt->fetchColumn() ?: 0);
        if ($existingId > 0) {
            return $existingId;
        }

        // Pull name from linked customer profile if available
        $nameStmt = $this->db->prepare(
            "SELECT first_name, last_name FROM customer WHERE user_account_id = ? ORDER BY customer_id ASC LIMIT 1"
        );
        $nameStmt->execute([$uid]);
        $cust = $nameStmt->fetch(\PDO::FETCH_ASSOC);
        $firstName = trim((string)($cust['first_name'] ?? ''));
        $lastName = trim((string)($cust['last_name'] ?? ''));
        if ($firstName === '') {
            $firstName = 'System';
        }
        if ($lastName === '') {
            $lastName = 'Administrator';
        }

        $ins = $this->db->prepare(
            "INSERT INTO employee (user_account_id, business_unit_id, first_name, last_name, position, employee_status)
             VALUES (?, ?, ?, ?, 'System Administrator', 'active')"
        );
        $ins->execute([$uid, $businessUnitId, $firstName, $lastName]);
        return (int)$this->db->lastInsertId();
    }

    /**
     * Require approved daily attendance before executing operational business actions.
     * Global System Administrators using Switch Interface are exempt from attendance submission.
     */
    protected function requireAttendanceForBusinessAction(
        int $employeeId,
        int $businessUnitId,
        string $fallbackRedirect = '/staff/attendance'
    ): void {
        $attendanceService = new \App\Services\EmployeeAttendanceService($this->db);
        $uid = (int)Session::get('user_id', 0);

        if (!$this->isSuperAdmin() && $uid > 0 && $attendanceService->userHasAnyActiveBusinessManagerRole($uid)) {
            return;
        }

        if ($this->isSuperAdmin() && $employeeId <= 0 && $uid > 0) {
            $employeeId = $this->resolveOrProvisionSystemAdminEmployeeId($uid, $businessUnitId);
        }

        $check = $attendanceService->hasApprovedAttendanceToday($employeeId, $businessUnitId);
        if (!empty($check['checked_in'])) {
            return;
        }

        $msg = (string)($check['error'] ?? 'Daily attendance approval is required before performing business actions.');
        if ($this->isAsyncJsonRequest() || AsyncContext::expectsJsonError()) {
            AsyncContext::emitJsonError(
                'attendance_required',
                $msg,
                403,
                ['redirect_url' => '/staff/attendance']
            );
        }

        if (strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET')) !== 'GET') {
            http_response_code(403);
            self::renderStatic('errors/error', ['code' => 403, 'message' => $msg]);
            exit;
        }

        Session::flash('error', $msg);
        $this->redirect($fallbackRedirect);
    }

    /**
     * Enforce that an authenticated account does not have unresolved, never-accepted
     * employee invitation history. Applies uniformly regardless of is_super_admin or roles.
     * Accounts with zero invitation records (direct-provisioned, legacy, customer-only) are unaffected.
     */
    protected function requireInvitationAcceptedForSession(
        int $uid,
        string $message = 'Your employee account must complete invitation activation before accessing workspaces.'
    ): void {
        if (EmployeeInvitationService::isAccountBlockedByUnacceptedInvitation($this->db, $uid)) {
            $this->forbidden($message);
        }
    }

    /**
     * Centralized backend verification of global System Administrator status in an active
     * email-authenticated session. Authority is derived strictly from user_account.is_super_admin = 1
     * (never from business-unit account_role assignments, employee rows, or customer/username sessions)
     * and never bypasses unresolved invitation history.
     */
    protected function isSystemAdmin(): bool
    {
        $uid = Session::get('user_id');
        if (!$uid) {
            return false;
        }
        // Must be an email-authenticated employee/admin session, not a customer-only or username session
        $baseContext = Session::get('base_context', (Session::get('employee_id') || Session::get('is_super_admin')) ? 'employee' : 'customer');
        $activeContext = Session::get('active_context', $baseContext);
        $authMethod = Session::get('auth_method', 'email');
        if ($baseContext !== 'employee' || $activeContext === 'customer' || $authMethod === 'username') {
            return false;
        }
        if (EmployeeInvitationService::isAccountBlockedByUnacceptedInvitation($this->db, (int)$uid)) {
            return false;
        }
        $s = $this->db->prepare(
            "SELECT 1
             FROM user_account ua
             WHERE ua.user_account_id = ?
               AND ua.account_status = 'active'
               AND ua.is_super_admin = 1
             LIMIT 1"
        );
        $s->execute([(int)$uid]);
        return (bool)$s->fetchColumn();
    }

    /**
     * Backwards-compatible alias for the consolidated global System Administrator check.
     */
    protected function isSuperAdmin(): bool
    {
        return $this->isSystemAdmin();
    }

    /**
     * Require global System Administrator authority (system-wide, no employee or business-unit role required).
     */
    protected function requireGlobalSystemAdmin(): int
    {
        $uid = Session::get('user_id');
        if (!$uid) {
            $this->redirectUnauthenticated('/login', true, '/system-admin');
        }
        $this->requireInvitationAcceptedForSession(
            (int)$uid,
            'Your account must complete invitation activation before accessing administrative workspaces.'
        );
        if (!$this->isSystemAdmin()) {
            $this->forbidden('System Administrator authorization is required to access this area.');
        }
        return (int)$uid;
    }

    /**
     * Backwards-compatible alias for requireGlobalSystemAdmin().
     */
    protected function requireSuperAdmin(): int
    {
        return $this->requireGlobalSystemAdmin();
    }

    /**
     * Require global System Administrator authority scoped to an active business unit view.
     * Obsolete unit-scoped SYSTEM_ADMINISTRATOR account_role assignments are no longer honored.
     *
     * @return array{0:int, 1:int, 2:int, 3:string, 4:bool} [user_id, employee_id, business_unit_id, business_unit_name, is_system_admin]
     */
    protected function requireSystemAdmin(?int $requestedUnitId = null): array
    {
        $uid = Session::get('user_id');
        if (!$uid) {
            $this->redirectUnauthenticated('/login', true, '/sysadmin');
        }

        $baseContext = Session::get('base_context', (Session::get('employee_id') || Session::get('is_super_admin')) ? 'employee' : 'customer');
        $activeContext = Session::get('active_context', $baseContext);
        $authMethod = Session::get('auth_method', 'email');
        if ($baseContext !== 'employee' || $activeContext === 'customer' || $authMethod === 'username') {
            $this->forbidden('An email-authenticated System Administrator session is required.');
        }

        $this->requireInvitationAcceptedForSession(
            (int)$uid,
            'Your account must complete invitation activation before accessing administrative workspaces.'
        );

        // Check if query or POST explicitly targets a business unit
        $queryUnitId = isset($_GET['unit_id']) && ctype_digit((string)$_GET['unit_id']) ? (int)$_GET['unit_id'] : null;
        $postUnitId = ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' && isset($_POST['business_unit_id']) && ctype_digit((string)$_POST['business_unit_id'])
            ? (int)$_POST['business_unit_id']
            : null;
        $targetUnitId = $requestedUnitId ?? $postUnitId ?? $queryUnitId;

        if (!$this->isSystemAdmin()) {
            $this->forbidden('System Administrator privileges are required.');
        }

        if ($targetUnitId !== null) {
            $u = Units::find($targetUnitId) ?: $this->notFound();
        } else {
            $defaultUnit = null;
            try {
                $defaultUnit = Units::find(Units::petStoreId());
            } catch (\Throwable $e) {
                $defaultUnit = null;
            }
            if (!$defaultUnit) {
                $allActive = Units::all();
                $defaultUnit = $allActive[0] ?? null;
            }
            $u = $defaultUnit ?: $this->notFound();
        }
        $eid = (int)Session::get('employee_id', 0);
        return [(int)$uid, $eid, (int)$u['business_unit_id'], (string)$u['business_unit_name'], true];
    }

    /**
     * Require Business Manager authority for a business unit (or global System Administrator).
     *
     * @return array{0:int, 1:int, 2:int, 3:string, 4:bool} [user_id, employee_id, business_unit_id, business_unit_name, is_system_admin]
     */
    protected function requireBusinessManager(?int $requestedUnitId = null): array
    {
        $uid = Session::get('user_id');
        if (!$uid) {
            $this->redirectUnauthenticated('/login', true, '/manager');
        }

        $baseContext = Session::get('base_context', (Session::get('employee_id') || Session::get('is_super_admin')) ? 'employee' : 'customer');
        $activeContext = Session::get('active_context', $baseContext);
        $authMethod = Session::get('auth_method', 'email');
        if ($baseContext !== 'employee' || $activeContext === 'customer' || $authMethod === 'username') {
            $this->forbidden('An email-authenticated Business Manager session is required.');
        }

        $queryUnitId = isset($_GET['unit_id']) && ctype_digit((string)$_GET['unit_id']) ? (int)$_GET['unit_id'] : null;
        $targetUnitId = $requestedUnitId ?? $queryUnitId;

        $this->requireInvitationAcceptedForSession(
            (int)$uid,
            'Your employee account must complete invitation activation before accessing manager workspaces.'
        );

        if ($this->isSystemAdmin()) {
            $u = $targetUnitId !== null
                ? (Units::find($targetUnitId) ?: $this->notFound())
                : (Units::find(Units::petStoreId()) ?: (Units::all()[0] ?? $this->notFound()));
            return [(int)$uid, (int)Session::get('employee_id', 0), (int)$u['business_unit_id'], (string)$u['business_unit_name'], true];
        }

        $s = $this->db->prepare(
            "SELECT e.employee_id, bu.business_unit_id, bu.business_unit_name
             FROM user_account ua
             JOIN employee e ON e.user_account_id = ua.user_account_id AND e.employee_status = 'active'
             JOIN account_role ar ON ar.user_account_id = ua.user_account_id
             JOIN role r ON r.role_id = ar.role_id AND r.role_name = 'BUSINESS_MANAGER'
             JOIN business_unit bu ON bu.business_unit_id = ar.business_unit_id AND bu.business_unit_status = 'active'
             WHERE ua.user_account_id = ? AND ua.account_status = 'active'
             ORDER BY bu.business_unit_id"
        );
        $s->execute([(int)$uid]);
        $authorizedUnits = $s->fetchAll();

        if (!$authorizedUnits) {
            $this->forbidden('Business Manager privileges are required.');
        }

        $byUnitId = [];
        foreach ($authorizedUnits as $au) {
            $byUnitId[(int)$au['business_unit_id']] = $au;
        }
        if ($targetUnitId !== null && !isset($byUnitId[$targetUnitId])) {
            $this->forbidden('Access denied: you cannot access another business unit.');
        }

        $chosen = $targetUnitId !== null ? $byUnitId[$targetUnitId] : $authorizedUnits[0];
        return [(int)$uid, (int)$chosen['employee_id'], (int)$chosen['business_unit_id'], (string)$chosen['business_unit_name'], false];
    }

    /**
     * Signed-in customer or redirect to login. Returns [user_id, customer_id].
     * Also allows authenticated employees / Super Admin to use the Customer interface
     * under customer-specific authorization rules without exposing employee privileges.
     */
    protected function requireCustomer(): array
    {
        $uid = Session::get('user_id');
        $cid = Session::get('customer_id');
        if (!$uid) {
            $this->redirectUnauthenticated('/login', true, '/');
        }

        if (!$cid) {
            // Look up existing customer profile or auto-provision one for an authenticated employee/admin
            $find = $this->db->prepare('SELECT customer_id FROM customer WHERE user_account_id = ? AND customer_status = "active"');
            $find->execute([(int)$uid]);
            $cid = (int)$find->fetchColumn();
            if (!$cid) {
                $empStmt = $this->db->prepare(
                    'SELECT e.first_name, e.last_name, e.phone
                     FROM employee e
                     JOIN user_account ua ON ua.user_account_id = e.user_account_id
                     WHERE ua.user_account_id = ? AND ua.account_status = "active"'
                );
                $empStmt->execute([(int)$uid]);
                $emp = $empStmt->fetch();
                if ($emp) {
                    $this->db->prepare(
                        'INSERT IGNORE INTO customer (user_account_id, first_name, last_name, phone, customer_status)
                         VALUES (?, ?, ?, ?, "active")'
                    )->execute([(int)$uid, $emp['first_name'], $emp['last_name'], $emp['phone']]);
                    $find->execute([(int)$uid]);
                    $cid = (int)$find->fetchColumn();
                } else {
                    $adminStmt = $this->db->prepare(
                        'SELECT 1 FROM user_account WHERE user_account_id = ? AND account_status = "active" AND is_super_admin = 1 LIMIT 1'
                    );
                    $adminStmt->execute([(int)$uid]);
                    if ($adminStmt->fetchColumn()) {
                        $this->db->prepare(
                            'INSERT IGNORE INTO customer (user_account_id, first_name, last_name, phone, customer_status)
                             VALUES (?, "System", "Administrator", NULL, "active")'
                        )->execute([(int)$uid]);
                        $find->execute([(int)$uid]);
                        $cid = (int)$find->fetchColumn();
                    }
                }
            }
            if ($cid) {
                Session::set('customer_id', $cid);
            } else {
                $this->redirectUnauthenticated('/login', true, '/');
            }
        }

        // Re-check account status on every protected request
        $s = $this->db->prepare('SELECT 1 FROM user_account ua JOIN customer c ON c.user_account_id=ua.user_account_id
            WHERE ua.user_account_id=? AND c.customer_id=? AND ua.account_status="active" AND c.customer_status="active"');
        $s->execute([$uid, $cid]);
        $blockedByInvitation = EmployeeInvitationService::isAccountBlockedByUnacceptedInvitation($this->db, (int)$uid);
        if (!$s->fetchColumn() || $blockedByInvitation) {
            Session::destroy();
            Session::start();
            $this->redirectUnauthenticated('/login', false);
        }
        return [(int)$uid, (int)$cid];
    }

    /**
     * Staff member holding $permission in $unitId (or Super Administrator), else redirect/403.
     */
    protected function requireStaff(string $permission, int $unitId): int
    {
        $uid = Session::get('user_id');
        if (!$uid) {
            $this->redirectUnauthenticated('/staff/login', false);
        }

        $rawEid = Session::get('employee_id');
        $eid = 0;
        if (is_int($rawEid) && $rawEid > 0) {
            $eid = $rawEid;
        } elseif (is_string($rawEid) && ctype_digit($rawEid)) {
            $normalizedEid = ltrim($rawEid, '0');
            $maxIntStr = (string)PHP_INT_MAX;
            if (
                $normalizedEid !== ''
                && (strlen($normalizedEid) < strlen($maxIntStr)
                    || (strlen($normalizedEid) === strlen($maxIntStr) && strcmp($normalizedEid, $maxIntStr) <= 0))
            ) {
                $eid = (int)$normalizedEid;
            }
        }

        $baseContext = Session::get('base_context', ($eid > 0 || Session::get('is_super_admin')) ? 'employee' : 'customer');
        $activeContext = Session::get('active_context', $baseContext);
        $authMethod = Session::get('auth_method', 'email');
        if ($baseContext !== 'employee' || $activeContext === 'customer' || $authMethod === 'username') {
            $this->forbidden('Customer interface context cannot access staff endpoints.');
        }

        $this->requireInvitationAcceptedForSession(
            (int)$uid,
            'Your employee account must complete invitation activation before accessing staff workspaces.'
        );

        // Reject malformed/tampered non-null employee_id values fail-closed before any DB lookup
        if ($rawEid !== null && $eid <= 0) {
            $this->forbidden('An active employee session is required to access staff endpoints.');
        }

        // Global System Administrator has unrestricted access even without an employee record ($rawEid === null)
        if ($this->isSystemAdmin()) {
            return $eid;
        }

        if ($eid <= 0) {
            $this->forbidden('An active employee session is required to access staff endpoints.');
        }

        $s = $this->db->prepare('SELECT 1 FROM user_account ua
            JOIN employee e ON e.user_account_id=ua.user_account_id AND e.employee_status="active"
            JOIN account_role ar ON ar.user_account_id=ua.user_account_id AND ar.business_unit_id=?
            JOIN role_permission rp ON rp.role_id=ar.role_id
            JOIN permission p ON p.permission_id=rp.permission_id AND p.permission_code=?
            WHERE ua.user_account_id=? AND ua.account_status="active" AND e.employee_id=? LIMIT 1');
        $s->execute([$unitId, $permission, $uid, $eid]);
        if (!$s->fetchColumn()) {
            $this->forbidden();
        }
        return $eid;
    }
}
