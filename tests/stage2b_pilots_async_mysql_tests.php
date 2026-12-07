<?php
declare(strict_types=1);

/**
 * PawCariño — Stage 2B Pilots (Manager Refunds & Manager Services) Disposable MySQL Integration Suite
 *
 * Targets ONLY allowlisted disposable databases (`vetgrpet_test_regression` or `vetgrpet_test_phase2_mysql`).
 * Usage:
 *   $env:PAWCARINO_TEST_DB = 'vetgrpet_test_regression'
 *   $env:MAIL_DRIVER = 'null'
 *   tools\php83\php.exe tests\stage2b_pilots_async_mysql_tests.php
 */

require_once dirname(__DIR__) . '/app/bootstrap.php';
require_once __DIR__ . '/process_cleanup_helper.php';
restore_exception_handler();

use App\Core\Database;

$pdo = Database::pdo();
$dbName = (string)$pdo->query('SELECT DATABASE()')->fetchColumn();
$allowedDisposable = ['vetgrpet_test_regression', 'vetgrpet_test_phase2_mysql'];
if ($dbName === '' || !in_array($dbName, $allowedDisposable, true)) {
    fwrite(STDERR, "Refusing to run against non-disposable database: {$dbName}\n");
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

final class Stage2bHttpClient
{
    public array $cookies = [];

    public function __construct(private string $baseUrl)
    {
        $this->baseUrl = rtrim($baseUrl, '/');
    }

    public function get(string $path, array $extraHeaders = []): array
    {
        return $this->send('GET', $path, null, $extraHeaders);
    }

    public function post(string $path, array $data = [], array $extraHeaders = []): array
    {
        return $this->send('POST', $path, http_build_query($data), $extraHeaders);
    }

    public function extractCsrf(string $html): string
    {
        if (preg_match('/name="csrf_token"\s+value="([^"]+)"/', $html, $m)) {
            return $m[1];
        }
        return '';
    }

    public function loginStaff(string $email, string $password): array
    {
        $this->cookies = [];
        $page = $this->get('/staff/login');
        return $this->post('/staff/login', [
            'csrf_token' => $this->extractCsrf($page['body']),
            'email' => $email,
            'password' => $password,
        ]);
    }

    private function send(string $method, string $path, ?string $body = null, array $extraHeaders = []): array
    {
        $ch = curl_init($this->baseUrl . $path);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_HEADER, true);
        curl_setopt($ch, CURLOPT_FOLLOWLOCATION, false);
        curl_setopt($ch, CURLOPT_TIMEOUT, 15);
        curl_setopt($ch, CURLOPT_CUSTOMREQUEST, $method);

        $hasAccept = false;
        foreach ($extraHeaders as $h) {
            if (stripos($h, 'Accept:') === 0) {
                $hasAccept = true;
                break;
            }
        }

        $headers = ['Connection: close'];
        if (!$hasAccept) {
            $headers[] = 'Accept: text/html';
        }
        if ($this->cookies) {
            $pairs = [];
            foreach ($this->cookies as $k => $v) {
                $pairs[] = "{$k}={$v}";
            }
            $headers[] = 'Cookie: ' . implode('; ', $pairs);
        }
        if ($method === 'POST') {
            curl_setopt($ch, CURLOPT_POSTFIELDS, $body ?? '');
            $headers[] = 'Content-Type: application/x-www-form-urlencoded';
        }
        foreach ($extraHeaders as $h) {
            $headers[] = $h;
        }
        curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);

        $raw = curl_exec($ch);
        if ($raw === false) {
            $err = curl_error($ch);
            curl_close($ch);
            throw new RuntimeException("HTTP {$method} {$path} failed: {$err}");
        }

        $headerSize = curl_getinfo($ch, CURLINFO_HEADER_SIZE);
        $status = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $headerText = substr($raw, 0, $headerSize);
        $resBody = substr($raw, $headerSize);
        curl_close($ch);

        preg_match_all('/^Set-Cookie:\s*([^=;]+)=([^;]+)/mi', $headerText, $matches, PREG_SET_ORDER);
        foreach ($matches as $m) {
            $this->cookies[trim($m[1])] = trim($m[2]);
        }

        $parsedHeaders = [];
        foreach (explode("\r\n", $headerText) as $line) {
            $colon = strpos($line, ':');
            if ($colon !== false) {
                $k = strtolower(trim(substr($line, 0, $colon)));
                $v = trim(substr($line, $colon + 1));
                $parsedHeaders[$k] = $v;
            }
        }

        return [
            'status' => $status,
            'headers' => $parsedHeaders,
            'location' => $parsedHeaders['location'] ?? '',
            'body' => $resBody,
            'json' => json_decode($resBody, true),
        ];
    }
}

function startStage2bServer(int $port, string $dbName): array
{
    $root = dirname(__DIR__);
    $phpBin = 'D:\\VETGRPETproj\\tools\\php83\\php.exe';
    if (!is_file($phpBin)) {
        $phpBin = PHP_BINARY;
    }
    $cmd = sprintf(
        '"%s" -S 127.0.0.1:%d -t "%s" "%s"',
        $phpBin,
        $port,
        $root . DIRECTORY_SEPARATOR . 'public',
        $root . DIRECTORY_SEPARATOR . 'public' . DIRECTORY_SEPARATOR . 'index.php'
    );
    $nul = DIRECTORY_SEPARATOR === '\\' ? 'NUL' : '/dev/null';
    $desc = [
        0 => ['file', $nul, 'r'],
        1 => ['file', $nul, 'w'],
        2 => ['file', $nul, 'w'],
    ];
    $env = getenv();
    if (!is_array($env)) {
        $env = [];
    }
    $env['PAWCARINO_TEST_DB'] = $dbName;
    $env['MAIL_DRIVER'] = 'null';

    $proc = proc_open($cmd, $desc, $pipes, $root, $env);
    if (!is_resource($proc)) {
        throw new RuntimeException('Failed to start built-in PHP server.');
    }

    $deadline = microtime(true) + 8.0;
    while (microtime(true) < $deadline) {
        $fp = @fsockopen('127.0.0.1', $port, $errno, $errstr, 0.25);
        if ($fp !== false) {
            fclose($fp);
            return [$proc, $pipes];
        }
        usleep(100000);
    }
    safelyTerminateAndClose($proc, $pipes, 2);
    throw new RuntimeException("Built-in server did not listen on port {$port} in time.");
}

$port = 18097;
[$serverProc, $serverPipes] = startStage2bServer($port, $dbName);
$baseUrl = "http://127.0.0.1:{$port}";
$suffix = bin2hex(random_bytes(4));
$pwPlain = 'Stage2bTest!2026';
$pwHash = password_hash($pwPlain, PASSWORD_BCRYPT);

$createdUserIds = [];
$createdCustomerIds = [];
$createdProductIds = [];
$createdBpIds = [];
$createdOrderIds = [];
$createdSaleIds = [];
$createdRefundIds = [];
$createdServiceIds = [];

try {
    echo "====================================================================\n";
    echo "STAGE 2B PILOTS — DISPOSABLE MYSQL INTEGRATION SUITE (DB: {$dbName})\n";
    echo "====================================================================\n\n";

    $branchId = (int)$pdo->query("SELECT branch_id FROM branch WHERE business_unit_id = 1 LIMIT 1")->fetchColumn();
    if ($branchId <= 0) {
        $pdo->exec("INSERT INTO branch (business_unit_id, branch_name, city, phone) VALUES (1, 'Stage2B Branch', 'Test City', '000-0000')");
        $branchId = (int)$pdo->lastInsertId();
    }

    $createStaff = static function (int $unitId, string $email, string $first, string $last, string $pos, string $roleName) use ($pdo, $pwHash, &$createdUserIds): array {
        $pdo->prepare("INSERT INTO user_account (email, password_hash, account_status) VALUES (?, ?, 'active')")->execute([$email, $pwHash]);
        $uid = (int)$pdo->lastInsertId();
        $createdUserIds[] = $uid;

        $pdo->prepare("INSERT INTO employee (user_account_id, business_unit_id, first_name, last_name, position, phone, employee_status) VALUES (?, ?, ?, ?, ?, '0917-000-2026', 'active')")
            ->execute([$uid, $unitId, $first, $last, $pos]);
        $empId = (int)$pdo->lastInsertId();

        $rId = (int)$pdo->query("SELECT role_id FROM role WHERE role_name = " . $pdo->quote($roleName) . " LIMIT 1")->fetchColumn();
        $pdo->prepare("INSERT INTO account_role (user_account_id, role_id, business_unit_id) VALUES (?, ?, ?)")->execute([$uid, $rId, $unitId]);
        return [$uid, $empId];
    };

    [$psBmUid, $psBmEmpId] = $createStaff(1, "s2b_psbm_{$suffix}@test.invalid", 'Pet', 'Manager', 'Business Manager — Pet Store', 'BUSINESS_MANAGER');
    [$vetBmUid, $vetBmEmpId] = $createStaff(2, "s2b_vetbm_{$suffix}@test.invalid", 'Vet', 'Manager', 'Business Manager — Veterinary Clinic', 'BUSINESS_MANAGER');
    [$grBmUid, $grBmEmpId] = $createStaff(3, "s2b_grbm_{$suffix}@test.invalid", 'Groom', 'Manager', 'Business Manager — Grooming Services', 'BUSINESS_MANAGER');

    // Create customer + product + order + sale for refund pagination & batched line-item tests
    $pdo->prepare("INSERT INTO user_account (email, password_hash, account_status) VALUES (?, ?, 'active')")
        ->execute(["s2b_cust_{$suffix}@test.invalid", $pwHash]);
    $custUid = (int)$pdo->lastInsertId();
    $createdUserIds[] = $custUid;
    $pdo->prepare("INSERT INTO customer (user_account_id, first_name, last_name, phone, customer_status) VALUES (?, ?, ?, '0917-123-4567', 'active')")
        ->execute([$custUid, "Alice{$suffix}", "Buyer"]);
    $custId = (int)$pdo->lastInsertId();
    $createdCustomerIds[] = $custId;

    $pdo->prepare("INSERT INTO product (product_name, product_category, sku) VALUES (?, 'Food', ?)")
        ->execute(["S2B Kibble {$suffix}", "S2B-SKU-{$suffix}"]);
    $prodId = (int)$pdo->lastInsertId();
    $createdProductIds[] = $prodId;

    $pdo->prepare("INSERT INTO business_product (business_unit_id, product_id, selling_price, product_status) VALUES (1, ?, 120.00, 'active')")
        ->execute([$prodId]);
    $bpId = (int)$pdo->lastInsertId();
    $createdBpIds[] = $bpId;

    $pdo->prepare("INSERT INTO customer_order (business_unit_id, branch_id, customer_id, order_date, fulfillment_method, order_status, subtotal_amount, delivery_fee, total_amount) VALUES (1, ?, ?, NOW(), 'delivery', 'completed', 240.00, 0.00, 240.00)")
        ->execute([$branchId, $custId]);
    $orderId = (int)$pdo->lastInsertId();
    $createdOrderIds[] = $orderId;
    $pdo->prepare("INSERT INTO order_item (order_id, business_product_id, quantity, unit_price) VALUES (?, ?, 2, 120.00)")
        ->execute([$orderId, $bpId]);

    $pdo->prepare("INSERT INTO sale (business_unit_id, branch_id, customer_id, employee_id, sale_date, total_amount, sale_status) VALUES (1, ?, ?, ?, NOW(), 120.00, 'completed')")
        ->execute([$branchId, $custId, $psBmEmpId]);
    $saleId = (int)$pdo->lastInsertId();
    $createdSaleIds[] = $saleId;
    $pdo->prepare("INSERT INTO sale_item (sale_id, business_product_id, quantity, unit_price) VALUES (?, ?, 1, 120.00)")
        ->execute([$saleId, $bpId]);

    // Seed 18 refund requests (spanning Page 1 and Page 2 with perPage = 15)
    for ($i = 1; $i <= 18; $i++) {
        $isOnline = ($i % 2 === 1);
        $status = $i <= 16 ? 'pending' : ($i === 17 ? 'approved' : 'rejected');
        $ref = sprintf('REF-S2B-%s-%02d', $suffix, $i);
        $amt = number_format(10 + $i, 2, '.', '');
        $pdo->prepare(
            "INSERT INTO refund_request
                (refund_reference, business_unit_id, customer_id, order_id, sale_id, channel, requested_amount, approved_amount, customer_reason, request_status, rejection_reason, created_at)
             VALUES (?, 1, ?, ?, ?, ?, ?, ?, ?, ?, ?, DATE_SUB(NOW(), INTERVAL ? MINUTE))"
        )->execute([
            $ref,
            $custId,
            $isOnline ? $orderId : null,
            $isOnline ? null : $saleId,
            $isOnline ? 'online' : 'walkin',
            $amt,
            $status === 'approved' ? $amt : null,
            "Reason #{$i} for {$suffix}",
            $status,
            $status === 'rejected' ? 'Past return window' : null,
            $i * 5,
        ]);
        $createdRefundIds[] = (int)$pdo->lastInsertId();
    }

    // -----------------------------------------------------------------
    // 1. Auth, RBAC & CSRF Contract Matrix across all 3 modes
    // -----------------------------------------------------------------
    $anon = new Stage2bHttpClient($baseUrl);
    $anonDoc = $anon->get('/manager/refunds');
    check('Unauthenticated document GET /manager/refunds redirects 302 -> /login', $anonDoc['status'] === 302 && str_contains($anonDoc['location'], '/login'));

    $anonPartial = $anon->get('/manager/refunds', ['X-PawCarino-Async: partial', 'X-PawCarino-Target: manager-refunds-results']);
    check(
        'Unauthenticated partial GET /manager/refunds returns 401 JSON + X-PawCarino-Redirect',
        $anonPartial['status'] === 401
            && ($anonPartial['json']['code'] ?? '') === 'unauthenticated'
            && ($anonPartial['headers']['x-pawcarino-redirect'] ?? '') === '/login'
    );

    $psBm = new Stage2bHttpClient($baseUrl);
    $psLogin = $psBm->loginStaff("s2b_psbm_{$suffix}@test.invalid", $pwPlain);
    check('Pet Store BM logs in', $psLogin['status'] === 302);

    $vetBm = new Stage2bHttpClient($baseUrl);
    $vetLogin = $vetBm->loginStaff("s2b_vetbm_{$suffix}@test.invalid", $pwPlain);
    check('Vet Clinic BM logs in', $vetLogin['status'] === 302);

    $grBm = new Stage2bHttpClient($baseUrl);
    $grLogin = $grBm->loginStaff("s2b_grbm_{$suffix}@test.invalid", $pwPlain);
    check('Grooming BM logs in', $grLogin['status'] === 302);

    // Cross-unit 403 JSON in partial/json modes
    $crossRefPartial = $vetBm->get('/manager/refunds', ['X-PawCarino-Async: partial', 'X-PawCarino-Target: manager-refunds-results']);
    check(
        'Cross-unit partial GET /manager/refunds by Vet BM returns 403 JSON',
        $crossRefPartial['status'] === 403 && ($crossRefPartial['json']['code'] ?? '') === 'forbidden'
    );

    $crossSvcJson = $psBm->post('/manager/services', ['csrf_token' => 'ignored'], ['X-PawCarino-Async: json', 'Accept: application/json']);
    check(
        'Cross-unit JSON POST /manager/services by Pet Store BM returns 403 JSON',
        $crossSvcJson['status'] === 403 && ($crossSvcJson['json']['code'] ?? '') === 'forbidden'
    );

    // Invalid partial target returns 400 JSON
    $badTarget = $psBm->get('/manager/refunds', ['X-PawCarino-Async: partial', 'X-PawCarino-Target: ../evil']);
    check(
        'Invalid X-PawCarino-Target returns 400 JSON invalid_region',
        $badTarget['status'] === 400 && ($badTarget['json']['code'] ?? '') === 'invalid_region'
    );

    // CSRF 419 JSON on invalid token (and existing token remains usable)
    $psRefDoc = $psBm->get('/manager/refunds');
    $psCsrf = $psBm->extractCsrf($psRefDoc['body']);
    $badCsrfRes = $psBm->post("/manager/sales/refunds/{$createdRefundIds[0]}/approve", ['csrf_token' => 'bad_token'], [
        'X-PawCarino-Async: json',
        'Accept: application/json',
    ]);
    check(
        'Invalid CSRF in json mode returns 419 JSON csrf_mismatch',
        $badCsrfRes['status'] === 419 && ($badCsrfRes['json']['code'] ?? '') === 'csrf_mismatch'
    );

    // -----------------------------------------------------------------
    // 2. Pilot 1: Manager Refunds — Partial GET, Pagination, Batched Items & JSON Mutations
    // -----------------------------------------------------------------
    $refPartial1 = $psBm->get('/manager/refunds?q=' . urlencode("Alice{$suffix}"), [
        'X-PawCarino-Async: partial',
        'X-PawCarino-Target: manager-refunds-results',
    ]);
    check(
        'Partial GET /manager/refunds returns 200 fragment with X-PawCarino-Partial, no-store, Vary, and no layout chrome',
        $refPartial1['status'] === 200
            && ($refPartial1['headers']['x-pawcarino-partial'] ?? '') === 'manager-refunds-results'
            && str_contains(strtolower($refPartial1['headers']['cache-control'] ?? ''), 'no-store')
            && str_contains(strtolower($refPartial1['headers']['vary'] ?? ''), 'x-pawcarino-async')
            && !str_contains($refPartial1['body'], '<!DOCTYPE html>')
            && !str_contains($refPartial1['body'], '<header class="topbar"')
            && str_contains($refPartial1['body'], "S2B Kibble {$suffix}")
            && str_contains($refPartial1['body'], 'Page 1 of 2')
    );

    $refPartial2 = $psBm->get('/manager/refunds?q=' . urlencode("Alice{$suffix}") . '&page=2', [
        'X-PawCarino-Async: partial',
        'X-PawCarino-Target: manager-refunds-results',
    ]);
    check(
        'Partial GET /manager/refunds page=2 renders remaining 3 rows with Page 2 of 2',
        $refPartial2['status'] === 200
            && str_contains($refPartial2['body'], 'Page 2 of 2')
            && str_contains($refPartial2['body'], "REF-S2B-{$suffix}-18")
    );

    // Deep-link ?view={id} on Page 2 item resolves Page 2 automatically
    $page2RefundId = $createdRefundIds[17]; // #18 is rejected -> last in default sort (Page 2)
    $deepLinkRes = $psBm->get('/manager/refunds?q=' . urlencode("Alice{$suffix}") . '&view=' . $page2RefundId);
    check(
        'Deep-linked ?view={id} on Page 2 auto-resolves Page 2 and marks modal data-open-on-load="true"',
        $deepLinkRes['status'] === 200
            && str_contains($deepLinkRes['body'], "id=\"refund-modal-{$page2RefundId}\"")
            && str_contains($deepLinkRes['body'], 'data-open-on-load="true"')
    );

    // Async reject with empty reason -> 422 JSON
    $rejEmpty = $psBm->post("/manager/sales/refunds/{$createdRefundIds[0]}/reject", [
        'csrf_token' => $psCsrf,
        'rejection_reason' => '   ',
    ], [
        'X-PawCarino-Async: json',
        'Accept: application/json',
    ]);
    check(
        'Async reject with empty reason returns 422 JSON with field error',
        $rejEmpty['status'] === 422
            && ($rejEmpty['json']['code'] ?? '') === 'validation_error'
            && !empty($rejEmpty['json']['errors']['rejection_reason'])
    );

    // Async approve -> 200 JSON, DB updated, audit_log written, order_status intact, zero leaked flash
    $approveTargetId = $createdRefundIds[0];
    $approveRes = $psBm->post("/manager/sales/refunds/{$approveTargetId}/approve", [
        'csrf_token' => $psCsrf,
    ], [
        'X-PawCarino-Async: json',
        'Accept: application/json',
        'X-PawCarino-Current-Url: /manager/refunds?q=' . urlencode("Alice{$suffix}"),
    ]);
    $dbRefStatus = (string)$pdo->query("SELECT request_status FROM refund_request WHERE refund_request_id = {$approveTargetId}")->fetchColumn();
    $dbOrdStatus = (string)$pdo->query("SELECT order_status FROM customer_order WHERE order_id = {$orderId}")->fetchColumn();
    $auditCnt = (int)$pdo->query("SELECT COUNT(*) FROM audit_log WHERE action_code = 'refund_request.approve' AND target_type = 'refund_request' AND target_id = {$approveTargetId}")->fetchColumn();
    check(
        'Async approve returns 200 JSON with region_html, commits audit_log atomically, and preserves order_status',
        $approveRes['status'] === 200
            && ($approveRes['json']['ok'] ?? false) === true
            && !empty($approveRes['json']['region_html'])
            && $dbRefStatus === 'approved'
            && $dbOrdStatus === 'completed'
            && $auditCnt === 1
    );

    // Duplicate approve -> 409 JSON conflict
    $dupApprove = $psBm->post("/manager/sales/refunds/{$approveTargetId}/approve", [
        'csrf_token' => $psCsrf,
    ], [
        'X-PawCarino-Async: json',
        'Accept: application/json',
    ]);
    check('Duplicate async approve returns 409 JSON conflict', $dupApprove['status'] === 409 && ($dupApprove['json']['code'] ?? '') === 'conflict');

    // Confirm zero leaked flash toast on subsequent full-document GET
    $afterAsyncDoc = $psBm->get('/manager/refunds');
    check(
        'Async JSON mutation leaves zero phantom server flash toasts in $_SESSION[_flash]',
        !str_contains($afterAsyncDoc['body'], 'data-server-toast')
    );

    // -----------------------------------------------------------------
    // 3. Pilot 2: Manager Services (Grooming & Veterinary Clinic)
    // -----------------------------------------------------------------
    // Seed 16 extra grooming services + 16 extra medical services to test pagination
    for ($i = 1; $i <= 16; $i++) {
        $gName = sprintf('S2B Groom %s %02d', $suffix, $i);
        $pdo->prepare("INSERT INTO service (service_name, service_category, grooming_category, base_price, estimated_duration_minutes, additional_duration_rate, additional_employee_fee, service_status) VALUES (?, 'grooming', 'Styling', 50.00, 30, 5.00, 10.00, 'active')")
            ->execute([$gName]);
        $createdServiceIds[] = (int)$pdo->lastInsertId();

        $mName = sprintf('S2B Med %s %02d', $suffix, $i);
        $pdo->prepare("INSERT INTO service (service_name, service_category, grooming_category, base_price, estimated_duration_minutes, additional_duration_rate, additional_employee_fee, service_status) VALUES (?, 'medical', NULL, 75.00, 30, 0.00, 0.00, 'active')")
            ->execute([$mName]);
        $createdServiceIds[] = (int)$pdo->lastInsertId();
    }

    // Grooming partial GET + pagination + no search bar constraint
    $grDoc = $grBm->get('/manager/services');
    $grCsrf = $grBm->extractCsrf($grDoc['body']);
    check(
        'Grooming /manager/services renders suggestive search bar, no reset button, icon actions, and pagination when > 15 rows',
        $grDoc['status'] === 200
            && str_contains($grDoc['body'], 'id="grooming-service-search"')
            && str_contains($grDoc['body'], 'data-async-suggest-url=')
            && !str_contains($grDoc['body'], 'id="btn-reset-filters"')
            && str_contains($grDoc['body'], 'class="btn-icon-action"')
            && str_contains($grDoc['body'], 'data-async-region="manager-services-results"')
            && str_contains($grDoc['body'], 'Page 1 of ')
    );

    $grPartial2 = $grBm->get('/manager/services?category=Styling&page=2', [
        'X-PawCarino-Async: partial',
        'X-PawCarino-Target: manager-services-results',
    ]);
    check(
        'Grooming partial GET ?category=Styling&page=2 returns 200 partial fragment with Page 2',
        $grPartial2['status'] === 200
            && ($grPartial2['headers']['x-pawcarino-partial'] ?? '') === 'manager-services-results'
            && !str_contains($grPartial2['body'], '<!DOCTYPE html>')
            && str_contains($grPartial2['body'], 'Page 2 of ')
    );

    // Grooming async create validation 422 -> valid 200 -> toggle 200
    $grBadCreate = $grBm->post('/manager/services', [
        'csrf_token' => $grCsrf,
        'service_name' => '',
        'grooming_category' => 'InvalidCat',
        'base_price' => '-1',
        'estimated_duration_minutes' => '0',
    ], ['X-PawCarino-Async: json', 'Accept: application/json']);
    check(
        'Grooming async create validation failure returns 422 JSON with field errors',
        $grBadCreate['status'] === 422
            && !empty($grBadCreate['json']['errors']['service_name'])
            && !empty($grBadCreate['json']['errors']['grooming_category'])
            && !empty($grBadCreate['json']['errors']['base_price'])
            && !empty($grBadCreate['json']['errors']['estimated_duration_minutes'])
    );

    $newGrName = "S2B Async Groom {$suffix}";
    $grCreateOk = $grBm->post('/manager/services', [
        'csrf_token' => $grCsrf,
        'service_name' => $newGrName,
        'grooming_category' => 'Wellness',
        'description' => 'Async created grooming service',
        'base_price' => '88.00',
        'estimated_duration_minutes' => '45',
        'additional_duration_rate' => '10.00',
        'additional_employee_fee' => '15.00',
    ], [
        'X-PawCarino-Async: json',
        'Accept: application/json',
        'X-PawCarino-Current-Url: /manager/services?category=Wellness',
    ]);
    $newGrId = (int)$pdo->query("SELECT service_id FROM service WHERE service_name = " . $pdo->quote($newGrName))->fetchColumn();
    if ($newGrId > 0) {
        $createdServiceIds[] = $newGrId;
    }
    check(
        'Grooming async create returns 200 JSON with updated region_html containing new service',
        $grCreateOk['status'] === 200
            && ($grCreateOk['json']['ok'] ?? false) === true
            && $newGrId > 0
            && str_contains((string)($grCreateOk['json']['region_html'] ?? ''), $newGrName)
    );

    $grToggle = $grBm->post("/manager/services/{$newGrId}/status", [
        'csrf_token' => $grCsrf,
        'status' => 'inactive',
    ], [
        'X-PawCarino-Async: json',
        'Accept: application/json',
        'X-PawCarino-Current-Url: /manager/services?category=Wellness',
    ]);
    $grStatusAfter = (string)$pdo->query("SELECT service_status FROM service WHERE service_id = {$newGrId}")->fetchColumn();
    check(
        'Grooming async toggle updates DB to inactive and returns 200 JSON',
        $grToggle['status'] === 200 && ($grToggle['json']['ok'] ?? false) === true && $grStatusAfter === 'inactive'
    );

    // Vet Clinic native <dialog> markup, partial GET with X-PawCarino-Stats, and async JSON create/update/toggle
    $vetDoc = $vetBm->get('/manager/services');
    $vetCsrf = $vetBm->extractCsrf($vetDoc['body']);
    check(
        'Vet Clinic /manager/services uses native <dialog class="modal"> (not <div class="modal">) and excludes duration inputs',
        $vetDoc['status'] === 200
            && str_contains($vetDoc['body'], '<dialog class="modal" id="create-service-modal"')
            && !str_contains($vetDoc['body'], '<div class="modal"')
            && !str_contains($vetDoc['body'], 'name="estimated_duration_minutes"')
    );

    $vetPartial = $vetBm->get('/manager/services?q=' . urlencode("S2B Med {$suffix}"), [
        'X-PawCarino-Async: partial',
        'X-PawCarino-Target: manager-services-results',
    ]);
    $vetStats = json_decode((string)($vetPartial['headers']['x-pawcarino-stats'] ?? ''), true);
    check(
        'Vet Clinic partial GET returns X-PawCarino-Partial + X-PawCarino-Stats JSON counts',
        $vetPartial['status'] === 200
            && ($vetPartial['headers']['x-pawcarino-partial'] ?? '') === 'manager-services-results'
            && is_array($vetStats)
            && isset($vetStats['total'], $vetStats['active'], $vetStats['inactive'])
            && str_contains($vetPartial['body'], 'Page 1 of 2')
    );

    $newVetName = "S2B Async Vet {$suffix}";
    $vetCreateOk = $vetBm->post('/manager/services', [
        'csrf_token' => $vetCsrf,
        'service_name' => $newVetName,
        'base_price' => '150.00',
        'description' => 'Async created medical panel',
    ], [
        'X-PawCarino-Async: json',
        'Accept: application/json',
        'X-PawCarino-Current-Url: /manager/services?q=' . urlencode($newVetName),
    ]);
    $newVetId = (int)$pdo->query("SELECT service_id FROM service WHERE service_name = " . $pdo->quote($newVetName))->fetchColumn();
    if ($newVetId > 0) {
        $createdServiceIds[] = $newVetId;
    }
    check(
        'Vet Clinic async create returns 200 JSON with region_html and stats',
        $vetCreateOk['status'] === 200
            && ($vetCreateOk['json']['ok'] ?? false) === true
            && $newVetId > 0
            && is_array($vetCreateOk['json']['stats'] ?? null)
            && str_contains((string)($vetCreateOk['json']['region_html'] ?? ''), $newVetName)
    );

    $vetDupCreate = $vetBm->post('/manager/services', [
        'csrf_token' => $vetCsrf,
        'service_name' => strtolower($newVetName),
        'base_price' => '150.00',
    ], ['X-PawCarino-Async: json', 'Accept: application/json']);
    check(
        'Vet Clinic async duplicate name returns 422 JSON validation_error',
        $vetDupCreate['status'] === 422 && !empty($vetDupCreate['json']['errors']['service_name'])
    );

    $vetAfterDoc = $vetBm->get('/manager/services');
    check(
        'Vet Clinic async mutations leave zero phantom flash toasts in session',
        !str_contains($vetAfterDoc['body'], 'data-server-toast')
    );

    echo "\n====================================================================\n";
    echo "STAGE 2B MYSQL INTEGRATION RESULTS: {$passed} PASSED, {$failed} FAILED\n";
    echo "====================================================================\n";
} finally {
    try {
        if ($createdRefundIds) {
            $ph = implode(',', array_map('intval', $createdRefundIds));
            $pdo->exec("DELETE FROM refund_request WHERE refund_request_id IN ({$ph})");
        }
        if ($createdServiceIds) {
            $ph = implode(',', array_map('intval', $createdServiceIds));
            $pdo->exec("DELETE FROM service WHERE service_id IN ({$ph})");
        }
        if ($createdSaleIds) {
            $ph = implode(',', array_map('intval', $createdSaleIds));
            $pdo->exec("DELETE FROM sale_item WHERE sale_id IN ({$ph})");
            $pdo->exec("DELETE FROM sale WHERE sale_id IN ({$ph})");
        }
        if ($createdOrderIds) {
            $ph = implode(',', array_map('intval', $createdOrderIds));
            $pdo->exec("DELETE FROM order_item WHERE order_id IN ({$ph})");
            $pdo->exec("DELETE FROM customer_order WHERE order_id IN ({$ph})");
        }
        if ($createdBpIds) {
            $ph = implode(',', array_map('intval', $createdBpIds));
            $pdo->exec("DELETE FROM business_product WHERE business_product_id IN ({$ph})");
        }
        if ($createdProductIds) {
            $ph = implode(',', array_map('intval', $createdProductIds));
            $pdo->exec("DELETE FROM product WHERE product_id IN ({$ph})");
        }
        if ($createdUserIds) {
            $ph = implode(',', array_map('intval', $createdUserIds));
            $pdo->exec("DELETE FROM audit_log WHERE actor_user_id IN ({$ph})");
            $pdo->exec("DELETE FROM account_role WHERE user_account_id IN ({$ph})");
            $pdo->exec("DELETE FROM customer WHERE user_account_id IN ({$ph})");
            $pdo->exec("DELETE FROM employee WHERE user_account_id IN ({$ph})");
            $pdo->exec("DELETE FROM user_account WHERE user_account_id IN ({$ph})");
        }
    } catch (Throwable $cleanupEx) {
        fwrite(STDERR, "Cleanup warning: {$cleanupEx->getMessage()}\n");
    }

    safelyTerminateAndClose($serverProc, $serverPipes, 2);
}

exit($failed === 0 ? 0 : 1);
