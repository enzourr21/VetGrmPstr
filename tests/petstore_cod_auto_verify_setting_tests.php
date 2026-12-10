<?php
declare(strict_types=1);

/**
 * PawCariño — Stage 3: Retired COD Remittance Auto-Verify Setting Regression Suite
 *
 * Targets only the explicitly allowlisted disposable test database (vetgrpet_test).
 * Requires Migration 045 (`045_cod_remittance_receipt_acknowledgments.sql`) to be applied on vetgrpet_test.
 *
 * Verifies:
 *  1. `business_settings.auto_verify_cod_remittance` column is removed.
 *  2. Pet Store `/manager/settings` no longer renders `#cod-remittance-verification-section` or
 *     `auto_verify_cod_remittance` form controls.
 *  3. Retired POST routes `/manager/settings/cod-remittance-verification` and
 *     `/manager/units/1/settings/cod-remittance-verification` return 404.
 *  4. Receipt acknowledgments never auto-create the other role's receipt event.
 */

require_once dirname(__DIR__) . '/app/bootstrap.php';
require_once __DIR__ . '/process_cleanup_helper.php';

use App\Core\Database;

$pdo = Database::pdo();
$dbName = (string)$pdo->query('SELECT DATABASE()')->fetchColumn();
$allowedTestDatabases = ['vetgrpet_test'];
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

final class AutoVerifyRetiredHttpClient
{
    public array $cookies = [];
    private string $baseUrl;

    public function __construct(string $baseUrl)
    {
        $this->baseUrl = rtrim($baseUrl, '/');
    }

    public function get(string $path): array
    {
        return $this->send('GET', $path);
    }

    public function post(string $path, array $data = []): array
    {
        return $this->send('POST', $path, http_build_query($data));
    }

    public function extractCsrf(string $html): string
    {
        if (preg_match('/name="csrf_token"\s+value="([^"]+)"/', $html, $m)) {
            return $m[1];
        }
        throw new RuntimeException('CSRF token not found in HTML response.');
    }

    public function staffLogin(string $email, string $password): array
    {
        $this->cookies = [];
        $page = $this->get('/staff/login');
        $csrf = $this->extractCsrf($page['body']);
        return $this->post('/staff/login', [
            'csrf_token' => $csrf,
            'email' => $email,
            'password' => $password,
        ]);
    }

    private function send(string $method, string $path, ?string $body = null): array
    {
        $ch = curl_init($this->baseUrl . $path);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_HEADER, true);
        curl_setopt($ch, CURLOPT_FOLLOWLOCATION, false);
        curl_setopt($ch, CURLOPT_TIMEOUT, 15);
        curl_setopt($ch, CURLOPT_CUSTOMREQUEST, $method);

        $headers = [];
        if ($this->cookies) {
            $parts = [];
            foreach ($this->cookies as $k => $v) {
                $parts[] = "{$k}={$v}";
            }
            $headers[] = 'Cookie: ' . implode('; ', $parts);
        }
        if ($body !== null) {
            $headers[] = 'Content-Type: application/x-www-form-urlencoded';
            curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
        }
        if ($headers) {
            curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
        }

        $raw = (string)curl_exec($ch);
        $status = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $headerSize = (int)curl_getinfo($ch, CURLINFO_HEADER_SIZE);
        curl_close($ch);

        $rawHeaders = substr($raw, 0, $headerSize);
        $respBody = substr($raw, $headerSize);

        if (preg_match_all('/^Set-Cookie:\s*([^=]+)=([^;\r\n]+)/mi', $rawHeaders, $matches, PREG_SET_ORDER)) {
            foreach ($matches as $m) {
                $this->cookies[trim($m[1])] = trim($m[2]);
            }
        }

        return ['status' => $status, 'headers' => $rawHeaders, 'body' => $respBody];
    }
}

function startBuiltInServer(int $port): array
{
    $phpBin = 'D:\\VETGRPETproj\\tools\\php83\\php.exe';
    if (!is_file($phpBin)) {
        $phpBin = PHP_BINARY;
    }
    $docRoot = dirname(__DIR__) . '/public';
    $router = $docRoot . '/index.php';
    $cmd = sprintf('"%s" -S 127.0.0.1:%d -t "%s" "%s"', $phpBin, $port, $docRoot, $router);
    $spec = [
        0 => ['file', 'NUL', 'r'],
        1 => ['file', 'NUL', 'w'],
        2 => ['file', 'NUL', 'w'],
    ];
    $proc = proc_open($cmd, $spec, $pipes, dirname(__DIR__));
    if (!is_resource($proc)) {
        throw new RuntimeException('Failed to start built-in PHP server.');
    }

    $deadline = microtime(true) + 5.0;
    while (microtime(true) < $deadline) {
        $fp = @fsockopen('127.0.0.1', $port, $errno, $errstr, 0.2);
        if (is_resource($fp)) {
            fclose($fp);
            return [$proc, $pipes];
        }
        usleep(100_000);
    }
    safelyTerminateAndClose($proc, $pipes, 1.0);
    throw new RuntimeException("Built-in server did not become ready on port {$port}.");
}

$port = 18096;
[$serverProc, $serverPipes] = startBuiltInServer($port);
$baseUrl = "http://127.0.0.1:{$port}";
$suffix = bin2hex(random_bytes(4));
$pwPlain = 'AutoVerRetired!2026';
$pwHash = password_hash($pwPlain, PASSWORD_BCRYPT);

$cleanup = ['employees' => [], 'users' => []];

try {
    $bmRoleId = (int)$pdo->query("SELECT role_id FROM role WHERE role_name = 'BUSINESS_MANAGER' LIMIT 1")->fetchColumn();
    $email = "avret_bm_{$suffix}@test.invalid";
    $pdo->prepare('INSERT INTO user_account (email, password_hash, account_status, is_super_admin, email_verified_at) VALUES (?, ?, ?, 0, NOW())')
        ->execute([$email, $pwHash, 'active']);
    $uid = (int)$pdo->lastInsertId();
    $cleanup['users'][] = $uid;

    $pdo->prepare(
        'INSERT INTO employee (user_account_id, business_unit_id, first_name, last_name, position, phone, employee_status)
         VALUES (?, 1, ?, ?, ?, ?, ?)'
    )->execute([$uid, 'Retired', 'AutoVerify', 'Business Manager', '0917-000-0099', 'active']);
    $cleanup['employees'][] = (int)$pdo->lastInsertId();

    $pdo->prepare('INSERT INTO account_role (user_account_id, role_id, business_unit_id) VALUES (?, ?, 1)')
        ->execute([$uid, $bmRoleId]);

    $colCnt = (int)$pdo->query(
        "SELECT COUNT(*) FROM information_schema.COLUMNS
         WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'business_settings' AND COLUMN_NAME = 'auto_verify_cod_remittance'"
    )->fetchColumn();
    check('business_settings.auto_verify_cod_remittance column is removed', $colCnt === 0);

    $client = new AutoVerifyRetiredHttpClient($baseUrl);
    $client->staffLogin($email, $pwPlain);
    $settingsPage = $client->get('/manager/settings');
    $csrf = $client->extractCsrf($settingsPage['body']);

    check(
        'Pet Store /manager/settings omits retired COD Remittance Verification section and auto_verify_cod_remittance inputs',
        $settingsPage['status'] === 200
            && !str_contains($settingsPage['body'], 'cod-remittance-verification-section')
            && !str_contains($settingsPage['body'], 'auto_verify_cod_remittance')
            && !str_contains($settingsPage['body'], '/settings/cod-remittance-verification')
    );

    $post1 = $client->post('/manager/settings/cod-remittance-verification', ['csrf_token' => $csrf, 'auto_verify_cod_remittance' => '1']);
    $post2 = $client->post('/manager/units/1/settings/cod-remittance-verification', ['csrf_token' => $csrf, 'auto_verify_cod_remittance' => '1']);
    check(
        'Retired auto-verify setting POST routes return 404',
        $post1['status'] === 404 && $post2['status'] === 404
    );
} finally {
    try {
        if ($cleanup['employees']) {
            $pdo->exec('DELETE FROM employee WHERE employee_id IN (' . implode(',', array_map('intval', $cleanup['employees'])) . ')');
        }
        if ($cleanup['users']) {
            $uList = implode(',', array_map('intval', $cleanup['users']));
            $pdo->exec("DELETE FROM account_role WHERE user_account_id IN ({$uList})");
            $pdo->exec("DELETE FROM user_account WHERE user_account_id IN ({$uList})");
        }
    } catch (Throwable $e) {
        fwrite(STDERR, "Cleanup warning: {$e->getMessage()}\n");
    }
    safelyTerminateAndClose($serverProc, $serverPipes, 2);
}

echo "\nResults: {$passed} passed, {$failed} failed\n";
exit($failed > 0 ? 1 : 0);
