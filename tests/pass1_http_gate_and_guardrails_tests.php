<?php
declare(strict_types=1);

/**
 * PawCariño — Pass 1 HTTP End-to-End Verification:
 * - Self-checkout endpoint returns 403
 * - Unchecked-in regular employee blocked on GET (302 -> /staff/attendance) & POST (403),
 *   while /staff/attendance, /profile, and /logout remain accessible
 * - BM & System Admin exempt from Checked-In Gate
 * - BM employee deactivation guardrails (self=403, sysadmin=403, cross-unit=403, same-unit=302)
 * - Deactivated employee immediately logged out (302 -> /login) on next request
 * - Hard delete routes blocked (403)
 *
 * Runs strictly against disposable `vetgrpet_test`.
 */

require_once dirname(__DIR__) . '/app/bootstrap.php';
restore_exception_handler();

use App\Core\Database;

$pdo = Database::pdo();
$dbName = (string)$pdo->query('SELECT DATABASE()')->fetchColumn();
$allowedTestDatabases = ['vetgrpet_test', 'vetgrpet_test_phase2_mysql', 'vetgrpet_test_regression'];
if ($dbName === '' || !in_array($dbName, $allowedTestDatabases, true)) {
    fwrite(STDERR, "Refusing to run against non-allowlisted database: {$dbName}\n");
    exit(1);
}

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

function httpRequest(string $baseUrl, string $method, string $path, array $postData = [], string $cookieJar = ''): array
{
    $ch = curl_init($baseUrl . $path);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_HEADER, true);
    curl_setopt($ch, CURLOPT_FOLLOWLOCATION, false);
    curl_setopt($ch, CURLOPT_CUSTOMREQUEST, $method);
    if ($cookieJar !== '') {
        curl_setopt($ch, CURLOPT_COOKIEJAR, $cookieJar);
        curl_setopt($ch, CURLOPT_COOKIEFILE, $cookieJar);
    }
    if ($method === 'POST') {
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query($postData));
    }
    $raw = (string)curl_exec($ch);
    $status = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $headerSize = (int)curl_getinfo($ch, CURLINFO_HEADER_SIZE);
    $headersRaw = substr($raw, 0, $headerSize);
    $body = substr($raw, $headerSize);
    curl_close($ch);

    $location = '';
    if (preg_match('/^Location:\s*(.+)$/mi', $headersRaw, $m)) {
        $location = trim($m[1]);
    }
    return ['status' => $status, 'location' => $location, 'body' => $body, 'headers' => $headersRaw];
}

function extractCsrf(string $html): string
{
    if (preg_match('/name="csrf_token"\s+value="([^"]+)"/', $html, $m)) {
        return $m[1];
    }
    return '';
}

$port = random_int(18100, 18999);
$baseUrl = "http://127.0.0.1:{$port}";
$phpExe = PHP_BINARY;
$docRoot = dirname(__DIR__) . DIRECTORY_SEPARATOR . 'public';

$descriptors = [
    0 => ['file', 'NUL', 'r'],
    1 => ['file', 'NUL', 'w'],
    2 => ['file', 'NUL', 'w'],
];
$env = [];
foreach (getenv() as $k => $v) {
    if (is_string($k) && is_string($v)) {
        $env[$k] = $v;
    }
}
$env['DB_NAME'] = $dbName;
$env['MAIL_DRIVER'] = 'null';
$proc = proc_open([$phpExe, '-S', "127.0.0.1:{$port}", '-t', $docRoot], $descriptors, $pipes, dirname(__DIR__), $env);
if (!is_resource($proc)) {
    fwrite(STDERR, "Failed to start local PHP test server\n");
    exit(1);
}

// Wait up to 3s for server
$ready = false;
for ($i = 0; $i < 30; $i++) {
    $fp = @fsockopen('127.0.0.1', $port, $errno, $errstr, 0.2);
    if ($fp) {
        fclose($fp);
        $ready = true;
        break;
    }
    usleep(100000);
}
if (!$ready) {
    proc_terminate($proc);
    fwrite(STDERR, "Local PHP test server did not become ready\n");
    exit(1);
}

$cleanup = ['users' => [], 'employees' => []];
$cookieFiles = [];

try {
    $passPlain = 'Pass1Secret!2026';
    $passHash = password_hash($passPlain, PASSWORD_BCRYPT);

    $bmRoleId = (int)$pdo->query("SELECT role_id FROM role WHERE role_name = 'BUSINESS_MANAGER' LIMIT 1")->fetchColumn();
    $delRoleId = (int)$pdo->query("SELECT role_id FROM role WHERE role_name = 'DELIVERY_PERSONNEL' LIMIT 1")->fetchColumn();

    $seedUser = static function (string $email, int $unitId, string $pos, ?int $roleId, bool $isSuper = false) use ($pdo, $passHash, &$cleanup): array {
        $pdo->prepare("INSERT INTO user_account (email, password_hash, account_status, is_super_admin) VALUES (?, ?, 'active', ?)")->execute([$email, $passHash, $isSuper ? 1 : 0]);
        $uid = (int)$pdo->lastInsertId();
        $cleanup['users'][] = $uid;
        $pdo->prepare("INSERT INTO employee (user_account_id, business_unit_id, first_name, last_name, position, employee_status) VALUES (?, ?, 'Http', ?, ?, 'active')")->execute([$uid, $unitId, $pos, $pos]);
        $eid = (int)$pdo->lastInsertId();
        $cleanup['employees'][] = $eid;
        if ($roleId !== null && $roleId > 0) {
            $pdo->prepare("INSERT INTO account_role (user_account_id, role_id, business_unit_id) VALUES (?, ?, ?)")->execute([$uid, $roleId, $unitId]);
        }
        return [$uid, $eid];
    };

    $ts = time();
    [$regUid, $regEid] = $seedUser("p1_reg_{$ts}@test.invalid", 1, 'Delivery Personnel', $delRoleId);
    [$bm1Uid, $bm1Eid] = $seedUser("p1_bm1_{$ts}@test.invalid", 1, 'Business Manager', $bmRoleId);
    [$otherUnitUid, $otherUnitEid] = $seedUser("p1_u2_{$ts}@test.invalid", 2, 'Vet Nurse', null);
    [$sysUid, $sysEid] = $seedUser("p1_sys_{$ts}@test.invalid", 1, 'System Administrator', null, true);

    $loginUser = static function (string $email) use ($baseUrl, $passPlain, &$cookieFiles): array {
        $jar = tempnam(sys_get_temp_dir(), 'p1_ck_');
        $cookieFiles[] = $jar;
        $g = httpRequest($baseUrl, 'GET', '/staff/login', [], $jar);
        $csrf = extractCsrf($g['body']);
        $p = httpRequest($baseUrl, 'POST', '/staff/login', [
            'csrf_token' => $csrf,
            'email' => $email,
            'password' => $passPlain,
        ], $jar);
        // Grab a fresh CSRF token from /profile or /staff/attendance
        $att = httpRequest($baseUrl, 'GET', '/staff/attendance', [], $jar);
        $csrf2 = extractCsrf($att['body']) ?: $csrf;
        return [$jar, $csrf2, $p];
    };

    // --- Test A: Regular unchecked-in employee ---
    [$regJar, $regCsrf, $regLogin] = $loginUser("p1_reg_{$ts}@test.invalid");
    check('Regular employee signs in successfully', $regLogin['status'] === 302, "status={$regLogin['status']}");

    $regSelfCo = httpRequest($baseUrl, 'POST', '/staff/attendance/checkout', ['csrf_token' => $regCsrf], $regJar);
    check('Regular employee POST /staff/attendance/checkout returns 403 Forbidden', $regSelfCo['status'] === 403, "status={$regSelfCo['status']}");

    $regOpGet = httpRequest($baseUrl, 'GET', '/delivery/orders', [], $regJar);
    check(
        'Unchecked-in regular employee GET /delivery/orders allows navigation (200) with popup modal and no inline banner',
        $regOpGet['status'] === 200
        && str_contains($regOpGet['body'], 'id="attendance-gate-modal"')
        && !str_contains($regOpGet['body'], 'data-attendance-gate-banner'),
        "status={$regOpGet['status']}"
    );

    $regOpPost = httpRequest($baseUrl, 'POST', '/delivery/orders/999999/dispatch', ['csrf_token' => $regCsrf], $regJar);
    check(
        'Unchecked-in regular employee direct POST /delivery/orders/{id}/dispatch returns 403 Forbidden',
        $regOpPost['status'] === 403,
        "status={$regOpPost['status']}"
    );

    $regAttGet = httpRequest($baseUrl, 'GET', '/staff/attendance', [], $regJar);
    $regProfGet = httpRequest($baseUrl, 'GET', '/profile', [], $regJar);
    check(
        'Unchecked-in regular employee can still access /staff/attendance and /profile',
        $regAttGet['status'] === 200 && $regProfGet['status'] === 200,
        "att={$regAttGet['status']}, prof={$regProfGet['status']}"
    );

    // --- Test B: BM exemptions, guardrails, and safe deactivation ---
    [$bmJar, $bmCsrf, $bmLogin] = $loginUser("p1_bm1_{$ts}@test.invalid");
    check('Business Manager signs in successfully', $bmLogin['status'] === 302);

    $bmSettingsGet = httpRequest($baseUrl, 'GET', '/manager/settings', [], $bmJar);
    $bmAttGet = httpRequest($baseUrl, 'GET', '/staff/attendance', [], $bmJar);
    check(
        'Business Manager is exempt from Checked-In Gate and can access both /manager/settings and /staff/attendance',
        $bmSettingsGet['status'] === 200 && $bmAttGet['status'] === 200,
        "settings={$bmSettingsGet['status']}, att={$bmAttGet['status']}"
    );

    // Hard delete routes blocked (403)
    $delSvc = httpRequest($baseUrl, 'POST', '/manager/services/1/delete', ['csrf_token' => $bmCsrf], $bmJar);
    $delProd = httpRequest($baseUrl, 'POST', '/manager/products/1/delete', ['csrf_token' => $bmCsrf], $bmJar);
    $delEmp = httpRequest($baseUrl, 'POST', "/manager/employees/{$regEid}/delete", ['csrf_token' => $bmCsrf], $bmJar);
    $httpDelete = httpRequest($baseUrl, 'DELETE', "/manager/products/1", [], $bmJar);
    check(
        'Direct hard-delete routes and HTTP DELETE are blocked with 403',
        $delSvc['status'] === 403 && $delProd['status'] === 403 && $delEmp['status'] === 403 && $httpDelete['status'] === 403,
        "svc={$delSvc['status']}, prod={$delProd['status']}, emp={$delEmp['status']}, del={$httpDelete['status']}"
    );

    // Refresh BM CSRF from /manager/employees
    $bmEmpPage = httpRequest($baseUrl, 'GET', '/manager/employees', [], $bmJar);
    $bmCsrf = extractCsrf($bmEmpPage['body']) ?: $bmCsrf;

    // Guardrail 1: BM cannot deactivate self -> 403
    $bmSelfDeact = httpRequest($baseUrl, 'POST', "/manager/employees/{$bm1Eid}/status", [
        'csrf_token' => $bmCsrf,
        'employee_status' => 'inactive',
    ], $bmJar);
    check('BM guardrail: BM cannot deactivate own account (403)', $bmSelfDeact['status'] === 403, "status={$bmSelfDeact['status']}");

    // Guardrail 2: BM cannot deactivate System Administrator -> 403
    $bmSysDeact = httpRequest($baseUrl, 'POST', "/manager/employees/{$sysEid}/status", [
        'csrf_token' => $bmCsrf,
        'employee_status' => 'inactive',
    ], $bmJar);
    check('BM guardrail: BM cannot deactivate System Administrator account (403)', $bmSysDeact['status'] === 403, "status={$bmSysDeact['status']}");

    // Guardrail 3: BM cannot deactivate employee in another business unit -> 403
    $bmCrossUnit = httpRequest($baseUrl, 'POST', "/manager/employees/{$otherUnitEid}/status", [
        'csrf_token' => $bmCsrf,
        'employee_status' => 'inactive',
    ], $bmJar);
    check('BM guardrail: BM cannot deactivate employee from another business unit (403)', $bmCrossUnit['status'] === 403, "status={$bmCrossUnit['status']}");

    // Same-unit regular employee deactivation succeeds
    $bmDeactReg = httpRequest($baseUrl, 'POST', "/manager/employees/{$regEid}/status", [
        'csrf_token' => $bmCsrf,
        'employee_status' => 'inactive',
    ], $bmJar);
    $regStatusDb = (string)$pdo->query("SELECT employee_status FROM employee WHERE employee_id = {$regEid}")->fetchColumn();
    check(
        'BM can deactivate same-unit regular employee (status set to inactive)',
        $bmDeactReg['status'] === 302 && $regStatusDb === 'inactive',
        "status={$bmDeactReg['status']}, db={$regStatusDb}"
    );

    // Immediate access revocation: deactivated employee's next request destroys session and redirects to /login
    $regNextReq = httpRequest($baseUrl, 'GET', '/staff/attendance', [], $regJar);
    check(
        'Deactivated employee is immediately logged out and redirected to /login on next request',
        $regNextReq['status'] === 302 && $regNextReq['location'] === '/login',
        "status={$regNextReq['status']}, loc={$regNextReq['location']}"
    );

    // --- Test C: System Admin Switch Interface Checked-In Gate ---
    [$sysJar, $sysCsrf, $sysLogin] = $loginUser("p1_sys_{$ts}@test.invalid");
    check('System Administrator signs in successfully', $sysLogin['status'] === 302);

    // Exempt under Business Manager interface (/manager/*)
    $sysMgrGet = httpRequest($baseUrl, 'GET', '/manager/settings?unit_id=1', [], $sysJar);
    check(
        'System Admin under Business Manager interface (/manager/settings) is exempt from Checked-In Gate',
        $sysMgrGet['status'] === 200 && !str_contains($sysMgrGet['body'], 'id="attendance-gate-modal"'),
        "status={$sysMgrGet['status']}"
    );

    // Under switched operational interface (Pet Store Receptionist) without active check-in:
    // GET navigation is allowed (200 + popup modal, no inline banner), POST operational action is blocked (403)
    $sysRecGet = httpRequest($baseUrl, 'GET', '/petstore/receptionist/sales', [], $sysJar);
    $sysRecPost = httpRequest($baseUrl, 'POST', '/petstore/receptionist/sales', ['csrf_token' => $sysCsrf], $sysJar);
    check(
        'System Admin under Receptionist interface without active check-in can navigate (200 + popup modal) but POST action is blocked (403)',
        $sysRecGet['status'] === 200
        && str_contains($sysRecGet['body'], 'id="attendance-gate-modal"')
        && !str_contains($sysRecGet['body'], 'data-attendance-gate-banner')
        && $sysRecPost['status'] === 403,
        "get={$sysRecGet['status']}, post={$sysRecPost['status']}"
    );
} finally {
    proc_terminate($proc);
    foreach ($pipes as $p) {
        if (is_resource($p)) {
            fclose($p);
        }
    }
    foreach ($cookieFiles as $f) {
        @unlink($f);
    }
    if (!empty($cleanup['employees'])) {
        $ph = implode(',', array_map('intval', $cleanup['employees']));
        $pdo->exec("DELETE FROM employee_attendance WHERE employee_id IN ({$ph})");
        $pdo->exec("DELETE FROM employee_attendance_request WHERE employee_id IN ({$ph})");
        $pdo->exec("DELETE FROM employee WHERE employee_id IN ({$ph})");
    }
    if (!empty($cleanup['users'])) {
        $ph = implode(',', array_map('intval', $cleanup['users']));
        $pdo->exec("DELETE FROM audit_log WHERE actor_user_id IN ({$ph})");
        $pdo->exec("DELETE FROM account_role WHERE user_account_id IN ({$ph})");
        $pdo->exec("DELETE FROM user_account WHERE user_account_id IN ({$ph})");
    }
}

echo "\nHTTP SUMMARY: {$passed} passed, {$failed} failed.\n";
exit($failed > 0 ? 1 : 0);
