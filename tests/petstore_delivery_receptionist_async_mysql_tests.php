<?php
declare(strict_types=1);

/**
 * PawCariño — Pet Store Delivery Personnel & Receptionist Async Integration Suite
 *
 * Targets ONLY an explicitly allowlisted disposable test DB (`vetgrpet_test_phase2_mysql`
 * or `vetgrpet_test_regression`). Spawns an ephemeral local PHP server and cleans up all seeded rows.
 */

require_once dirname(__DIR__) . '/app/bootstrap.php';
restore_exception_handler();

use App\Core\Database;

$pdo = Database::pdo();
$dbName = (string)$pdo->query('SELECT DATABASE()')->fetchColumn();
$allowedDisposable = ['vetgrpet_test_phase2_mysql', 'vetgrpet_test_regression'];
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

final class PsRoleClient
{
    public array $cookies = [];
    public function __construct(private string $base) {}

    public function get(string $path, array $headers = []): array
    {
        return $this->send('GET', $path, null, $headers);
    }

    public function post(string $path, array $data, array $headers = []): array
    {
        return $this->send('POST', $path, http_build_query($data), $headers);
    }

    public function extractCsrf(string $html): string
    {
        if (preg_match('/name="csrf_token"\s+value="([^"]+)"/', $html, $m)) {
            return $m[1];
        }
        return '';
    }

    public function loginStaff(string $email, string $password): bool
    {
        $page = $this->get('/staff/login');
        $csrf = $this->extractCsrf($page['body']);
        $res = $this->post('/staff/login', [
            'csrf_token' => $csrf,
            'email' => $email,
            'password' => $password,
        ]);
        return $res['status'] === 302 && !str_contains($res['location'], '/login');
    }

    private function send(string $method, string $path, ?string $body = null, array $extraHeaders = []): array
    {
        $ch = curl_init($this->base . $path);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HEADER => true,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_TIMEOUT => 15,
        ]);
        $headers = ['Connection: close'];
        $hasAccept = false;
        foreach ($extraHeaders as $h) {
            if (stripos($h, 'Accept:') === 0) {
                $hasAccept = true;
            }
        }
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
                $parsedHeaders[strtolower(trim(substr($line, 0, $colon)))] = trim(substr($line, $colon + 1));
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

$root = dirname(__DIR__);
$phpBin = 'D:\\VETGRPETproj\\tools\\php83\\php.exe';
if (!is_file($phpBin)) {
    $phpBin = PHP_BINARY;
}
$port = 18096;
$nul = DIRECTORY_SEPARATOR === '\\' ? 'NUL' : '/dev/null';
$env = getenv();
if (!is_array($env)) {
    $env = [];
}
$env['PAWCARINO_TEST_DB'] = $dbName;
$env['MAIL_DRIVER'] = 'null';

$cmd = sprintf(
    '"%s" -S 127.0.0.1:%d -t "%s" "%s"',
    $phpBin,
    $port,
    $root . DIRECTORY_SEPARATOR . 'public',
    $root . DIRECTORY_SEPARATOR . 'public' . DIRECTORY_SEPARATOR . 'index.php'
);
$proc = proc_open($cmd, [0 => ['file', $nul, 'r'], 1 => ['file', $nul, 'w'], 2 => ['file', $nul, 'w']], $pipes, $root, $env);
if (!is_resource($proc)) {
    throw new RuntimeException('Failed to start test PHP server.');
}
$deadline = microtime(true) + 8.0;
while (microtime(true) < $deadline) {
    $fp = @fsockopen('127.0.0.1', $port, $errno, $errstr, 0.2);
    if (is_resource($fp)) {
        fclose($fp);
        break;
    }
    usleep(100000);
}

$baseUrl = "http://127.0.0.1:{$port}";
$suffix = bin2hex(random_bytes(3));
$pwPlain = 'RoleTest!2026';
$pwHash = password_hash($pwPlain, PASSWORD_BCRYPT);

$createdUsers = [];
$createdCustomers = [];
$createdProducts = [];
$createdBps = [];
$createdInventories = [];
$createdOrders = [];
$createdSales = [];

try {
    echo "====================================================================\n";
    echo "PET STORE DELIVERY & RECEPTIONIST ASYNC SUITE (DB: {$dbName})\n";
    echo "====================================================================\n\n";

    $branch1 = (int)$pdo->query("SELECT branch_id FROM branch WHERE business_unit_id = 1 LIMIT 1")->fetchColumn();
    $ensureRole = static function (string $roleName) use ($pdo): int {
        $stmt = $pdo->prepare('SELECT role_id FROM role WHERE role_name = ? LIMIT 1');
        $stmt->execute([$roleName]);
        $id = (int)$stmt->fetchColumn();
        if ($id <= 0) {
            $pdo->prepare('INSERT INTO role (role_name) VALUES (?)')->execute([$roleName]);
            $id = (int)$pdo->lastInsertId();
        }
        return $id;
    };
    $delivRoleId = $ensureRole('DELIVERY_PERSONNEL');
    $recRoleId = $ensureRole('RECEPTIONIST');

    $createStaff = static function (string $email, string $first, string $last, string $pos, int $roleId) use ($pdo, $pwHash, &$createdUsers): array {
        $pdo->prepare("INSERT INTO user_account (email, password_hash, account_status) VALUES (?, ?, 'active')")->execute([$email, $pwHash]);
        $uid = (int)$pdo->lastInsertId();
        $createdUsers[] = $uid;
        $pdo->prepare("INSERT INTO employee (user_account_id, business_unit_id, first_name, last_name, position, phone, employee_status) VALUES (?, 1, ?, ?, ?, '0917-555-2026', 'active')")
            ->execute([$uid, $first, $last, $pos]);
        $empId = (int)$pdo->lastInsertId();
        $pdo->prepare("INSERT INTO account_role (user_account_id, role_id, business_unit_id) VALUES (?, ?, 1)")->execute([$uid, $roleId]);
        return [$uid, $empId];
    };

    [$delUid, $delEmpId] = $createStaff("deliv_{$suffix}@test.invalid", 'Rico', "Courier{$suffix}", 'Delivery Personnel', $delivRoleId);
    [$recUid, $recEmpId] = $createStaff("recep_{$suffix}@test.invalid", 'Nina', "Frontdesk{$suffix}", 'Receptionist', $recRoleId);

    // Create a Global System Admin without any attendance record (to test Switch Interface exemption)
    $pdo->prepare("INSERT INTO user_account (email, password_hash, account_status, is_super_admin) VALUES (?, ?, 'active', 1)")
        ->execute(["sysadmin_{$suffix}@test.invalid", $pwHash]);
    $sysUid = (int)$pdo->lastInsertId();
    $createdUsers[] = $sysUid;

    // Ensure Pet Store timezone is set to Asia/Manila for attendance date checks
    $pdo->prepare("UPDATE business_settings SET timezone = 'Asia/Manila' WHERE business_unit_id = 1 AND (timezone IS NULL OR timezone = '')")->execute();
    $todayPh = (new DateTimeImmutable('now', new DateTimeZone('Asia/Manila')))->format('Y-m-d');
    $createdAttendanceIds = [];

    // Seed customer, product, inventory, delivery order (processing + paid), pickup order (pending + paid), and today's walk-in sale
    $pdo->prepare("INSERT INTO user_account (email, password_hash, account_status) VALUES (?, ?, 'active')")->execute(["pscust_{$suffix}@test.invalid", $pwHash]);
    $custUid = (int)$pdo->lastInsertId();
    $createdUsers[] = $custUid;
    $pdo->prepare("INSERT INTO customer (user_account_id, first_name, last_name, phone, customer_status) VALUES (?, ?, 'Client', '0917-888-9999', 'active')")
        ->execute([$custUid, "Mina{$suffix}"]);
    $custId = (int)$pdo->lastInsertId();
    $createdCustomers[] = $custId;

    $pdo->prepare("INSERT INTO product (product_name, product_category, sku) VALUES (?, 'Food', ?)")->execute(["Test Treats {$suffix}", "SKU-DR-{$suffix}"]);
    $prodId = (int)$pdo->lastInsertId();
    $createdProducts[] = $prodId;
    $pdo->prepare("INSERT INTO business_product (business_unit_id, product_id, selling_price, product_status) VALUES (1, ?, 150.00, 'active')")->execute([$prodId]);
    $bpId = (int)$pdo->lastInsertId();
    $createdBps[] = $bpId;
    $pdo->prepare("INSERT INTO inventory (business_product_id, on_hand, committed, in_transit) VALUES (?, 25, 0, 0)")->execute([$bpId]);
    $invId = (int)$pdo->lastInsertId();
    $createdInventories[] = $invId;

    // 1. Delivery order (start pending, then confirm+reserve & mark processing via real OrderReservationService)
    $pdo->prepare(
        "INSERT INTO customer_order (business_unit_id, branch_id, customer_id, order_date, fulfillment_method, order_status, subtotal_amount, delivery_fee, total_amount, delivery_address_line1, delivery_city)
         VALUES (1, ?, ?, NOW(), 'delivery', 'pending', 300.00, 50.00, 350.00, '123 Pet St', 'Makati')"
    )->execute([$branch1, $custId]);
    $delivOrderId = (int)$pdo->lastInsertId();
    $createdOrders[] = $delivOrderId;
    $pdo->prepare("INSERT INTO order_item (order_id, business_product_id, quantity, unit_price) VALUES (?, ?, 2, 150.00)")->execute([$delivOrderId, $bpId]);
    $pdo->prepare("INSERT INTO payment (order_id, payment_type, payment_method, amount, payment_status) VALUES (?, 'payment', 'gcash', 350.00, 'completed')")->execute([$delivOrderId]);
    $resSvc = new \App\Services\OrderReservationService($pdo);
    $resSvc->confirmDeliveryOrderAndReserve($delivOrderId, 1, $recUid);
    $resSvc->markDeliveryOrderProcessing($delivOrderId, 1, $recUid);

    // 2. Pickup order (status = 'pending', completed payment)
    $pdo->prepare(
        "INSERT INTO customer_order (business_unit_id, branch_id, customer_id, order_date, fulfillment_method, order_status, subtotal_amount, delivery_fee, total_amount)
         VALUES (1, ?, ?, NOW(), 'pickup', 'pending', 150.00, 0.00, 150.00)"
    )->execute([$branch1, $custId]);
    $pickupOrderId = (int)$pdo->lastInsertId();
    $createdOrders[] = $pickupOrderId;
    $pdo->prepare("INSERT INTO order_item (order_id, business_product_id, quantity, unit_price) VALUES (?, ?, 1, 150.00)")->execute([$pickupOrderId, $bpId]);
    $pdo->prepare("INSERT INTO payment (order_id, payment_type, payment_method, amount, payment_status) VALUES (?, 'payment', 'gcash', 150.00, 'completed')")->execute([$pickupOrderId]);

    // 2b. Confirmed Delivery order (to test confirmed -> out_for_delivery transition)
    $pdo->prepare(
        "INSERT INTO customer_order (business_unit_id, branch_id, customer_id, order_date, fulfillment_method, order_status, subtotal_amount, delivery_fee, total_amount, delivery_address_line1, delivery_city)
         VALUES (1, ?, ?, NOW(), 'delivery', 'pending', 150.00, 50.00, 200.00, '456 Paw Ave', 'Makati')"
    )->execute([$branch1, $custId]);
    $delivConfirmOrderId = (int)$pdo->lastInsertId();
    $createdOrders[] = $delivConfirmOrderId;
    $pdo->prepare("INSERT INTO order_item (order_id, business_product_id, quantity, unit_price) VALUES (?, ?, 1, 150.00)")->execute([$delivConfirmOrderId, $bpId]);
    $pdo->prepare("INSERT INTO payment (order_id, payment_type, payment_method, amount, payment_status) VALUES (?, 'payment', 'gcash', 200.00, 'completed')")->execute([$delivConfirmOrderId]);
    $resSvc->confirmDeliveryOrderAndReserve($delivConfirmOrderId, 1, $recUid);

    // 2c. Voided Delivery order (to test Remove from Interface soft-removal)
    $pdo->prepare(
        "INSERT INTO customer_order (business_unit_id, branch_id, customer_id, order_date, fulfillment_method, order_status, subtotal_amount, delivery_fee, total_amount, delivery_address_line1, delivery_city)
         VALUES (1, ?, ?, NOW(), 'delivery', 'void', 150.00, 50.00, 200.00, '789 Void Ln', 'Makati')"
    )->execute([$branch1, $custId]);
    $voidOrderId = (int)$pdo->lastInsertId();
    $createdOrders[] = $voidOrderId;
    $pdo->prepare("INSERT INTO order_item (order_id, business_product_id, quantity, unit_price) VALUES (?, ?, 1, 150.00)")->execute([$voidOrderId, $bpId]);
    $pdo->prepare("INSERT INTO payment (order_id, payment_type, payment_method, amount, payment_status) VALUES (?, 'payment', 'cod', 200.00, 'pending')")->execute([$voidOrderId]);

    // 3. Today's walk-in sale for Receptionist Overview recent sales partial test
    $pdo->prepare("INSERT INTO sale (business_unit_id, branch_id, customer_id, employee_id, sale_date, total_amount, sale_status) VALUES (1, ?, ?, ?, NOW(), 150.00, 'completed')")
        ->execute([$branch1, $custId, $recEmpId]);
    $saleId = (int)$pdo->lastInsertId();
    $createdSales[] = $saleId;
    $pdo->prepare("INSERT INTO sale_item (sale_id, business_product_id, quantity, unit_price) VALUES (?, ?, 1, 150.00)")->execute([$saleId, $bpId]);
    $pdo->prepare("INSERT INTO payment (sale_id, payment_type, payment_method, amount, payment_status) VALUES (?, 'payment', 'cash', 150.00, 'completed')")->execute([$saleId]);

    // --- 1. Unauthenticated 401 JSON contract ---
    $anon = new PsRoleClient($baseUrl);
    $anonDel = $anon->get('/delivery/orders', ['X-PawCarino-Async: partial', 'X-PawCarino-Target: delivery-orders-results']);
    check(
        'Unauthenticated partial GET /delivery/orders returns 401 JSON + X-PawCarino-Redirect',
        $anonDel['status'] === 401 && ($anonDel['json']['code'] ?? '') === 'unauthenticated' && !empty($anonDel['headers']['x-pawcarino-redirect'])
    );
    $anonRec = $anon->get('/petstore/receptionist/orders', ['X-PawCarino-Async: partial', 'X-PawCarino-Target: receptionist-orders-results']);
    check(
        'Unauthenticated partial GET /petstore/receptionist/orders returns 401 JSON + X-PawCarino-Redirect',
        $anonRec['status'] === 401 && ($anonRec['json']['code'] ?? '') === 'unauthenticated' && !empty($anonRec['headers']['x-pawcarino-redirect'])
    );
    $anonRem = $anon->get('/petstore/receptionist/remittances', ['X-PawCarino-Async: partial', 'X-PawCarino-Target: receptionist-remittances-results']);
    check(
        'Unauthenticated partial GET /petstore/receptionist/remittances returns 401 JSON',
        $anonRem['status'] === 401 && ($anonRem['json']['code'] ?? '') === 'unauthenticated'
    );

    // --- 2. Logins & Cross-Role RBAC Isolation ---
    $del = new PsRoleClient($baseUrl);
    $rec = new PsRoleClient($baseUrl);
    $sys = new PsRoleClient($baseUrl);
    check('Delivery Personnel logs in', $del->loginStaff("deliv_{$suffix}@test.invalid", $pwPlain));
    check('Pet Store Receptionist logs in', $rec->loginStaff("recep_{$suffix}@test.invalid", $pwPlain));
    check('System Admin logs in', $sys->loginStaff("sysadmin_{$suffix}@test.invalid", $pwPlain));

    // --- 2b. Attendance Gate & System Admin Switch Interface Exemption ---
    $delAttPage = $del->get('/staff/attendance');
    check(
        'Delivery Personnel /staff/attendance opens 200 and preserves Delivery Orders navbar',
        $delAttPage['status'] === 200 && str_contains($delAttPage['body'], 'href="/delivery/orders"')
    );
    $recAttPage = $rec->get('/staff/attendance');
    check(
        'Receptionist /staff/attendance opens 200 and preserves Receptionist Overview/Orders navbar',
        $recAttPage['status'] === 200
            && str_contains($recAttPage['body'], 'href="/petstore/receptionist/overview"')
            && str_contains($recAttPage['body'], 'href="/petstore/receptionist/orders"')
    );

    $sysAttPage = $sys->get('/staff/attendance');
    check(
        'System Admin /staff/attendance opens 200 cleanly in exempt oversight mode (no 403)',
        $sysAttPage['status'] === 200 && str_contains($sysAttPage['body'], 'System Administrator Access:')
    );
    $sysRecOverview = $sys->get('/petstore/receptionist/overview');
    check(
        'System Admin on Pet Store Receptionist hides Attendance nav link',
        $sysRecOverview['status'] === 200 && !str_contains($sysRecOverview['body'], 'href="/staff/attendance"')
    );

    // Unchecked-in regular employees MUST be blocked (403 attendance_required) before business actions
    $delPreDoc = $del->get('/delivery/orders');
    $delPreCsrf = $del->extractCsrf($delPreDoc['body']);
    $delBlockedNoAtt = $del->post("/delivery/orders/{$delivOrderId}/dispatch", [
        'csrf_token' => $delPreCsrf,
    ], ['X-PawCarino-Async: json', 'Accept: application/json']);
    check(
        'Unchecked-in Delivery Personnel is blocked (403 attendance_required) from dispatching',
        $delBlockedNoAtt['status'] === 403 && ($delBlockedNoAtt['json']['code'] ?? '') === 'attendance_required'
    );

    $recPreDoc = $rec->get('/petstore/receptionist/orders');
    $recPreCsrf = $rec->extractCsrf($recPreDoc['body']);
    $recBlockedNoAtt = $rec->post("/petstore/receptionist/orders/{$pickupOrderId}/status", [
        'csrf_token' => $recPreCsrf,
        'status' => 'confirmed',
    ], ['X-PawCarino-Async: json', 'Accept: application/json']);
    check(
        'Unchecked-in Pet Store Receptionist is blocked (403 attendance_required) from confirming order',
        $recBlockedNoAtt['status'] === 403 && ($recBlockedNoAtt['json']['code'] ?? '') === 'attendance_required'
    );

    // System Admin using Switch Interface on Pet Store Receptionist succeeds WITHOUT attendance
    $sysOrdDoc = $sys->get('/petstore/receptionist/orders');
    $sysCsrf = $sys->extractCsrf($sysOrdDoc['body']);
    $sysPickupConfirm = $sys->post("/petstore/receptionist/orders/{$pickupOrderId}/status", [
        'csrf_token' => $sysCsrf,
        'status' => 'confirmed',
    ], [
        'X-PawCarino-Async: json',
        'Accept: application/json',
        'X-PawCarino-Current-Url: /petstore/receptionist/orders?tab=pickup',
    ]);
    check(
        'System Admin on Pet Store Receptionist confirms pickup order WITHOUT attendance (200 JSON)',
        $sysPickupConfirm['status'] === 200 && ($sysPickupConfirm['json']['ok'] ?? false) === true,
        'status=' . $sysPickupConfirm['status'] . ' body=' . substr($sysPickupConfirm['body'], 0, 180)
    );

    // Now approve today's daily attendance for regular Delivery Personnel & Receptionist
    $createdAttReqIds = [];
    $insReq = $pdo->prepare(
        "INSERT INTO employee_attendance_request (employee_id, business_unit_id, attendance_date, request_status, requested_by_user_id, requested_at, decided_by_user_id, decided_at)
         VALUES (?, 1, ?, 'approved', ?, NOW(), ?, NOW())"
    );
    $insAtt = $pdo->prepare(
        "INSERT INTO employee_attendance (employee_id, business_unit_id, attendance_date, attendance_status, checked_in_at, approved_by_user_id, source, request_id)
         VALUES (?, 1, ?, 'free', NOW(), ?, 'manager_approved', ?)"
    );
    foreach ([[$delEmpId, $delUid], [$recEmpId, $recUid]] as [$eId, $uId]) {
        $insReq->execute([$eId, $todayPh, $uId, $sysUid]);
        $rId = (int)$pdo->lastInsertId();
        $createdAttReqIds[] = $rId;
        $insAtt->execute([$eId, $todayPh, $sysUid, $rId]);
        $createdAttendanceIds[] = (int)$pdo->lastInsertId();
    }

    $recBlockedDel = $rec->get('/delivery/orders', ['X-PawCarino-Async: partial', 'X-PawCarino-Target: delivery-orders-results']);
    check('Receptionist is forbidden (403 JSON) from Delivery Portal', $recBlockedDel['status'] === 403);
    $delBlockedRec = $del->get('/petstore/receptionist/orders', ['X-PawCarino-Async: partial', 'X-PawCarino-Target: receptionist-orders-results']);
    check('Delivery Personnel is forbidden (403 JSON) from Receptionist Orders', $delBlockedRec['status'] === 403);

    // --- 3. Delivery Personnel: Partial GET + Async Dispatch + Fail 422 + Complete + CSRF 419 ---
    $delDoc = $del->get('/delivery/orders');
    $delCsrf = $del->extractCsrf($delDoc['body']);
    check(
        'Delivery /delivery/orders renders async tabs, async search, and region wrapper',
        $delDoc['status'] === 200
            && str_contains($delDoc['body'], 'data-async-region="delivery-orders-results"')
            && str_contains($delDoc['body'], 'data-async-tab="queue"')
            && str_contains($delDoc['body'], "#ORD-{$delivOrderId}")
    );

    $delPartialQ = $del->get('/delivery/orders?tab=queue&q=' . urlencode("Mina{$suffix}"), [
        'X-PawCarino-Async: partial',
        'X-PawCarino-Target: delivery-orders-results',
    ]);
    check(
        'Delivery partial GET tab=queue&q=... returns 200 fragment with X-PawCarino-Partial & X-PawCarino-Stats',
        $delPartialQ['status'] === 200
            && ($delPartialQ['headers']['x-pawcarino-partial'] ?? '') === 'delivery-orders-results'
            && !empty($delPartialQ['headers']['x-pawcarino-stats'])
            && !str_contains($delPartialQ['body'], '<!DOCTYPE html>')
            && str_contains($delPartialQ['body'], "#ORD-{$delivOrderId}")
    );

    $badCsrf = $del->post("/delivery/orders/{$delivOrderId}/dispatch", ['csrf_token' => 'bad'], ['X-PawCarino-Async: json', 'Accept: application/json']);
    check('Delivery invalid CSRF in json mode returns 419 JSON', $badCsrf['status'] === 419 && ($badCsrf['json']['code'] ?? '') === 'csrf_mismatch');

    $dispatchOk = $del->post("/delivery/orders/{$delivOrderId}/dispatch", [
        'csrf_token' => $delCsrf,
    ], [
        'X-PawCarino-Async: json',
        'Accept: application/json',
        'X-PawCarino-Current-Url: /delivery/orders?tab=queue',
    ]);
    $statusAfterDispatch = (string)$pdo->query("SELECT order_status FROM customer_order WHERE order_id = {$delivOrderId}")->fetchColumn();
    check(
        'Delivery async dispatch returns 200 JSON with region_html and transitions order to out_for_delivery',
        $dispatchOk['status'] === 200
            && ($dispatchOk['json']['ok'] ?? false) === true
            && is_string($dispatchOk['json']['region_html'] ?? null)
            && $statusAfterDispatch === 'out_for_delivery',
        'status=' . $dispatchOk['status'] . ' db=' . $statusAfterDispatch . ' body=' . substr($dispatchOk['body'], 0, 180)
    );

    $failEmpty = $del->post("/delivery/orders/{$delivOrderId}/fail", [
        'csrf_token' => $delCsrf,
        'delivery_failure_reason' => '',
    ], ['X-PawCarino-Async: json', 'Accept: application/json']);
    check(
        'Delivery async fail with empty reason returns 422 JSON validation error',
        $failEmpty['status'] === 422 && ($failEmpty['json']['ok'] ?? true) === false
    );

    $completeOk = $del->post("/delivery/orders/{$delivOrderId}/complete", [
        'csrf_token' => $delCsrf,
    ], [
        'X-PawCarino-Async: json',
        'Accept: application/json',
        'X-PawCarino-Current-Url: /delivery/orders?tab=active',
    ]);
    $statusAfterComplete = (string)$pdo->query("SELECT order_status FROM customer_order WHERE order_id = {$delivOrderId}")->fetchColumn();
    check(
        'Delivery async complete returns 200 JSON with region_html and transitions order to completed',
        $completeOk['status'] === 200
            && ($completeOk['json']['ok'] ?? false) === true
            && $statusAfterComplete === 'completed',
        'status=' . $completeOk['status'] . ' db=' . $statusAfterComplete . ' body=' . substr($completeOk['body'], 0, 180)
    );

    // Verify zero phantom server flash after async JSON mutations
    $delAfterDoc = $del->get('/delivery/orders?tab=history');
    check('Delivery async mutations leave zero phantom flash toasts in session', !str_contains($delAfterDoc['body'], 'data-server-toast'));

    // --- 4. Pet Store Receptionist: Recent Sales Partial, Orders Partial & Async Mutations, Employees Partial, Remittances Partial ---
    $recSalesPartial = $rec->get('/petstore/receptionist/overview?page=1', [
        'X-PawCarino-Async: partial',
        'X-PawCarino-Target: receptionist-recent-sales',
    ]);
    check(
        'Receptionist Recent Sales partial GET returns 200 fragment with today sale and no full layout',
        $recSalesPartial['status'] === 200
            && ($recSalesPartial['headers']['x-pawcarino-partial'] ?? '') === 'receptionist-recent-sales'
            && !str_contains($recSalesPartial['body'], '<!DOCTYPE html>')
            && str_contains($recSalesPartial['body'], "#SALE-{$saleId}")
    );

    $recOrdDoc = $rec->get('/petstore/receptionist/orders');
    $recCsrf = $rec->extractCsrf($recOrdDoc['body']);
    $recOrdPartial = $rec->get('/petstore/receptionist/orders?tab=pickup&status=confirmed', [
        'X-PawCarino-Async: partial',
        'X-PawCarino-Target: receptionist-orders-results',
    ]);
    check(
        'Receptionist Orders partial GET tab=pickup&status=confirmed returns 200 fragment with X-PawCarino-Stats',
        $recOrdPartial['status'] === 200
            && ($recOrdPartial['headers']['x-pawcarino-partial'] ?? '') === 'receptionist-orders-results'
            && !empty($recOrdPartial['headers']['x-pawcarino-stats'])
            && str_contains($recOrdPartial['body'], "#ORD-{$pickupOrderId}")
    );

    $pickupReady = $rec->post("/petstore/receptionist/orders/{$pickupOrderId}/status", [
        'csrf_token' => $recCsrf,
        'status' => 'ready_for_pickup',
    ], [
        'X-PawCarino-Async: json',
        'Accept: application/json',
        'X-PawCarino-Current-Url: /petstore/receptionist/orders?tab=pickup',
    ]);
    $pickupStatusAfter = (string)$pdo->query("SELECT order_status FROM customer_order WHERE order_id = {$pickupOrderId}")->fetchColumn();
    check(
        'Checked-in Receptionist async pickup ready_for_pickup returns 200 JSON with region_html',
        $pickupReady['status'] === 200
            && ($pickupReady['json']['ok'] ?? false) === true
            && $pickupStatusAfter === 'ready_for_pickup',
        'status=' . $pickupReady['status'] . ' db=' . $pickupStatusAfter . ' body=' . substr($pickupReady['body'], 0, 180)
    );

    $pickupCompleted = $rec->post("/petstore/receptionist/orders/{$pickupOrderId}/status", [
        'csrf_token' => $recCsrf,
        'status' => 'completed',
    ], [
        'X-PawCarino-Async: json',
        'Accept: application/json',
        'X-PawCarino-Current-Url: /petstore/receptionist/orders?tab=pickup',
    ]);
    $pickupCompletedStatus = (string)$pdo->query("SELECT order_status FROM customer_order WHERE order_id = {$pickupOrderId}")->fetchColumn();
    check(
        'Checked-in Receptionist async pickup completion (ready_for_pickup -> completed) returns 200 JSON',
        $pickupCompleted['status'] === 200
            && ($pickupCompleted['json']['ok'] ?? false) === true
            && $pickupCompletedStatus === 'completed',
        'status=' . $pickupCompleted['status'] . ' db=' . $pickupCompletedStatus . ' body=' . substr($pickupCompleted['body'], 0, 180)
    );

    $badTransition = $rec->post("/petstore/receptionist/orders/{$pickupOrderId}/status", [
        'csrf_token' => $recCsrf,
        'status' => 'out_for_delivery',
    ], ['X-PawCarino-Async: json', 'Accept: application/json']);
    check(
        'Receptionist unsupported pickup transition returns 422 JSON error',
        $badTransition['status'] === 422 && ($badTransition['json']['ok'] ?? true) === false
    );

    // Delivery confirmed -> out_for_delivery (no Processing step)
    $delivOutForDelivery = $rec->post("/petstore/receptionist/orders/{$delivConfirmOrderId}/delivery-status", [
        'csrf_token' => $recCsrf,
        'status' => 'out_for_delivery',
    ], [
        'X-PawCarino-Async: json',
        'Accept: application/json',
        'X-PawCarino-Current-Url: /petstore/receptionist/orders?tab=delivery',
    ]);
    $delivConfirmStatusAfter = (string)$pdo->query("SELECT order_status FROM customer_order WHERE order_id = {$delivConfirmOrderId}")->fetchColumn();
    check(
        'Receptionist confirmed delivery order transitions directly to out_for_delivery (200 JSON)',
        $delivOutForDelivery['status'] === 200
            && ($delivOutForDelivery['json']['ok'] ?? false) === true
            && $delivConfirmStatusAfter === 'out_for_delivery',
        'status=' . $delivOutForDelivery['status'] . ' db=' . $delivConfirmStatusAfter . ' body=' . substr($delivOutForDelivery['body'], 0, 180)
    );

    $recEmpCode = 'EMP-' . str_pad((string)$recEmpId, 4, '0', STR_PAD_LEFT);
    $recEmpDoc = $rec->get('/petstore/receptionist/employees');
    check(
        'Receptionist Employees removes Today\'s Assignments & Account Status column, uses clickable profile rows, and wires suggestion search',
        $recEmpDoc['status'] === 200
            && !str_contains($recEmpDoc['body'], "Today's Assignments")
            && !str_contains($recEmpDoc['body'], '<th>Account Status</th>')
            && str_contains($recEmpDoc['body'], 'data-async-suggest-url="/petstore/receptionist/employees/suggestions"')
            && str_contains($recEmpDoc['body'], 'class="clickable-row"')
            && str_contains($recEmpDoc['body'], '<dialog class="modal" id="emp-detail-')
    );
    $recEmpSug = $rec->get('/petstore/receptionist/employees/suggestions?q=' . urlencode("Nina Frontdesk{$suffix}"), [
        'X-PawCarino-Async: json',
        'Accept: application/json',
    ]);
    check(
        'Receptionist Employees suggestions endpoint returns 200 JSON match',
        $recEmpSug['status'] === 200
            && ($recEmpSug['json']['ok'] ?? false) === true
            && !empty($recEmpSug['json']['suggestions'])
            && ($recEmpSug['json']['suggestions'][0]['label'] ?? '') === "Nina Frontdesk{$suffix}"
    );
    $recEmpPartial = $rec->get('/petstore/receptionist/employees?q=' . urlencode($recEmpCode), [
        'X-PawCarino-Async: partial',
        'X-PawCarino-Target: receptionist-employees-results',
    ]);
    check(
        'Receptionist Employees partial GET by EMP-XXXX returns 200 fragment with matching staff',
        $recEmpPartial['status'] === 200
            && ($recEmpPartial['headers']['x-pawcarino-partial'] ?? '') === 'receptionist-employees-results'
            && str_contains($recEmpPartial['body'], "Nina Frontdesk{$suffix}")
    );

    check(
        'Receptionist Orders removes View Details column, Processing status & red voided card, adds Void status & Voided Orders tab',
        $recOrdDoc['status'] === 200
            && !str_contains($recOrdDoc['body'], 'View Details')
            && !str_contains($recOrdDoc['body'], 'value="processing"')
            && str_contains($recOrdDoc['body'], 'value="void"')
            && str_contains($recOrdDoc['body'], 'data-async-tab="void"')
            && !str_contains($recOrdDoc['body'], 'Voided Delivery Orders')
    );
    $recVoidTab = $rec->get('/petstore/receptionist/orders?tab=void', [
        'X-PawCarino-Async: partial',
        'X-PawCarino-Target: receptionist-orders-results',
    ]);
    check(
        'Receptionist Orders Voided Orders tab partial GET shows voided order with Remove from Interface action',
        $recVoidTab['status'] === 200
            && ($recVoidTab['headers']['x-pawcarino-partial'] ?? '') === 'receptionist-orders-results'
            && !str_contains($recVoidTab['body'], '<!DOCTYPE html>')
            && str_contains($recVoidTab['body'], "#ORD-{$voidOrderId}")
            && str_contains($recVoidTab['body'], "/petstore/receptionist/orders/{$voidOrderId}/remove-void")
    );
    $removeVoidOk = $rec->post("/petstore/receptionist/orders/{$voidOrderId}/remove-void", [
        'csrf_token' => $recCsrf,
    ], [
        'X-PawCarino-Async: json',
        'Accept: application/json',
        'X-PawCarino-Current-Url: /petstore/receptionist/orders?tab=void',
    ]);
    $voidRemovedAt = $pdo->query("SELECT void_removed_at FROM customer_order WHERE order_id = {$voidOrderId}")->fetchColumn();
    check(
        'Receptionist Remove Voided Order returns 200 JSON and sets void_removed_at while preserving DB row',
        $removeVoidOk['status'] === 200
            && ($removeVoidOk['json']['ok'] ?? false) === true
            && !empty($voidRemovedAt),
        'status=' . $removeVoidOk['status'] . ' void_removed_at=' . var_export($voidRemovedAt, true) . ' body=' . substr($removeVoidOk['body'], 0, 180)
    );

    $recRemPartial = $rec->get('/petstore/receptionist/remittances', [
        'X-PawCarino-Async: partial',
        'X-PawCarino-Target: receptionist-remittances-results',
    ]);
    check(
        'Receptionist Remittances partial GET returns 200 fragment without PHP warnings',
        $recRemPartial['status'] === 200
            && ($recRemPartial['headers']['x-pawcarino-partial'] ?? '') === 'receptionist-remittances-results'
            && !str_contains($recRemPartial['body'], 'Undefined array key')
            && !str_contains($recRemPartial['body'], '<!DOCTYPE html>')
    );

} finally {
    if (is_resource($proc)) {
        proc_terminate($proc);
        proc_close($proc);
    }
    if (!empty($createdInventories)) {
        $ids = implode(',', $createdInventories);
        $pdo->exec("DELETE FROM inventory_movement WHERE inventory_id IN ({$ids})");
        $pdo->exec("DELETE FROM inventory_reservation WHERE inventory_id IN ({$ids})");
    }
    if (!empty($createdOrders)) {
        $ids = implode(',', $createdOrders);
        $pdo->exec("DELETE FROM delivery_attempt WHERE order_id IN ({$ids})");
        $pdo->exec("DELETE FROM payment WHERE order_id IN ({$ids})");
        $pdo->exec("DELETE FROM order_item WHERE order_id IN ({$ids})");
        $pdo->exec("DELETE FROM customer_order WHERE order_id IN ({$ids})");
    }
    if (!empty($createdSales)) {
        $ids = implode(',', $createdSales);
        $pdo->exec("DELETE FROM payment WHERE sale_id IN ({$ids})");
        $pdo->exec("DELETE FROM sale_item WHERE sale_id IN ({$ids})");
        $pdo->exec("DELETE FROM sale WHERE sale_id IN ({$ids})");
    }
    if (!empty($createdInventories)) {
        $ids = implode(',', $createdInventories);
        $pdo->exec("DELETE FROM inventory WHERE inventory_id IN ({$ids})");
    }
    if (!empty($createdBps)) {
        $pdo->exec('DELETE FROM business_product WHERE business_product_id IN (' . implode(',', $createdBps) . ')');
    }
    if (!empty($createdProducts)) {
        $pdo->exec('DELETE FROM product WHERE product_id IN (' . implode(',', $createdProducts) . ')');
    }
    if (!empty($createdCustomers)) {
        $pdo->exec('DELETE FROM customer WHERE customer_id IN (' . implode(',', $createdCustomers) . ')');
    }
    if (!empty($createdAttendanceIds)) {
        $pdo->exec('DELETE FROM employee_attendance WHERE attendance_id IN (' . implode(',', $createdAttendanceIds) . ')');
    }
    if (!empty($createdAttReqIds)) {
        $pdo->exec('DELETE FROM employee_attendance_request WHERE request_id IN (' . implode(',', $createdAttReqIds) . ')');
    }
    if (!empty($createdUsers)) {
        $ids = implode(',', $createdUsers);
        $pdo->exec("DELETE FROM account_role WHERE user_account_id IN ({$ids})");
        $pdo->exec("DELETE FROM employee WHERE user_account_id IN ({$ids})");
        $pdo->exec("DELETE FROM user_account WHERE user_account_id IN ({$ids})");
    }
}

echo "\n====================================================================\n";
echo "PET STORE DELIVERY & RECEPTIONIST RESULTS: {$passed} PASSED, {$failed} FAILED\n";
echo "====================================================================\n";
exit($failed > 0 ? 1 : 0);
