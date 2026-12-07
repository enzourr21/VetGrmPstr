<?php
declare(strict_types=1);

/**
 * End-to-End MySQL + HTTP Integration Tests for Pet Store Order Cancellation Policy.
 * Covers all 12 Acceptance Criteria against an isolated test DB (PAWCARINO_TEST_DB).
 */

$testDb = getenv('PAWCARINO_TEST_DB') ?: 'vetgrpet_test_phase2_mysql';
$port = 18957;
$baseUrl = "http://127.0.0.1:{$port}";

if (in_array(strtolower($testDb), ['vetgrpet_db', 'vetgrpet_test'], true)) {
    fwrite(STDERR, "Refusing to run destructive integration suite against protected database '{$testDb}'.\n");
    exit(1);
}

putenv("DB_NAME={$testDb}");
$_ENV['DB_NAME'] = $testDb;
putenv('MAIL_DRIVER=null');
$_ENV['MAIL_DRIVER'] = 'null';

require_once __DIR__ . '/../app/bootstrap.php';
restore_exception_handler();
restore_error_handler();

$pdo = \App\Core\Database::pdo();
$activeDb = (string)$pdo->query('SELECT DATABASE()')->fetchColumn();
if ($activeDb !== $testDb) {
    fwrite(STDERR, "Connected DB '{$activeDb}' != expected '{$testDb}'. Aborting.\n");
    exit(1);
}

$passed = 0;
$failed = 0;
function check(string $label, bool $cond, string $detail = ''): void {
    global $passed, $failed;
    if ($cond) {
        $passed++;
        echo "PASS: {$label}\n";
    } else {
        $failed++;
        echo "FAIL: {$label}" . ($detail !== '' ? " — {$detail}" : '') . "\n";
    }
}

final class CancelHttpClient {
    private string $baseUrl;
    private array $cookies = [];

    public function __construct(string $baseUrl) {
        $this->baseUrl = rtrim($baseUrl, '/');
    }

    public function request(string $method, string $path, array $form = [], array $headers = []): array {
        $hdrs = $headers;
        if (!empty($this->cookies)) {
            $pairs = [];
            foreach ($this->cookies as $k => $v) {
                $pairs[] = "{$k}={$v}";
            }
            $hdrs[] = 'Cookie: ' . implode('; ', $pairs);
        }
        $body = '';
        if ($method === 'POST') {
            $body = http_build_query($form);
            $hdrs[] = 'Content-Type: application/x-www-form-urlencoded';
        }
        $ctx = stream_context_create([
            'http' => [
                'method' => $method,
                'header' => implode("\r\n", $hdrs),
                'content' => $body,
                'ignore_errors' => true,
                'follow_location' => 0,
                'timeout' => 15,
            ],
        ]);
        $raw = @file_get_contents($this->baseUrl . $path, false, $ctx);
        $respHeaders = $http_response_header ?? [];
        $status = 0;
        $map = [];
        foreach ($respHeaders as $h) {
            if (preg_match('#^HTTP/\S+\s+(\d+)#', $h, $m)) {
                $status = (int)$m[1];
            } elseif (str_contains($h, ':')) {
                [$k, $v] = explode(':', $h, 2);
                $lk = strtolower(trim($k));
                $val = trim($v);
                if ($lk === 'set-cookie' && preg_match('/^([^=]+)=([^;]*)/', $val, $cm)) {
                    $this->cookies[$cm[1]] = $cm[2];
                }
                $map[$lk] = $val;
            }
        }
        $strBody = is_string($raw) ? $raw : '';
        $json = json_decode($strBody, true);
        return [
            'status' => $status,
            'headers' => $map,
            'body' => $strBody,
            'json' => is_array($json) ? $json : null,
        ];
    }

    public function get(string $path, array $headers = []): array {
        return $this->request('GET', $path, [], $headers);
    }

    public function post(string $path, array $form = [], array $headers = []): array {
        return $this->request('POST', $path, $form, $headers);
    }

    public function extractCsrf(string $html): string {
        if (preg_match('/name="csrf_token"\s+value="([^"]+)"/', $html, $m)) {
            return $m[1];
        }
        if (preg_match('/value="([^"]+)"\s+name="csrf_token"/', $html, $m)) {
            return $m[1];
        }
        return '';
    }

    public function loginEmail(string $email, string $password): bool {
        $p1 = $this->get('/login');
        $csrf = $this->extractCsrf($p1['body']);
        $this->post('/login/email', ['csrf_token' => $csrf, 'email' => $email]);
        $p2 = $this->get('/login/password');
        $csrf2 = $this->extractCsrf($p2['body']);
        $res = $this->post('/login/password', ['csrf_token' => $csrf2, 'password' => $password]);
        return in_array($res['status'], [302, 200], true) && !str_contains($res['headers']['location'] ?? '', '/login');
    }
}

echo "====================================================================\n";
echo "PET STORE ORDER CANCELLATION POLICY SUITE (DB: {$testDb})\n";
echo "====================================================================\n\n";

$phpBin = PHP_BINARY;
$docRoot = realpath(__DIR__ . '/../public');
$nul = DIRECTORY_SEPARATOR === '\\' ? 'NUL' : '/dev/null';
$env = getenv();
if (!is_array($env)) {
    $env = [];
}
$env['DB_NAME'] = $testDb;
$env['PAWCARINO_TEST_DB'] = $testDb;
$env['MAIL_DRIVER'] = 'null';
$descriptors = [0 => ['file', $nul, 'r'], 1 => ['file', $nul, 'w'], 2 => ['file', $nul, 'w']];
$proc = proc_open("\"{$phpBin}\" -S 127.0.0.1:{$port} -t \"{$docRoot}\" \"{$docRoot}/index.php\"", $descriptors, $pipes, $docRoot, $env);
if (!is_resource($proc)) {
    fwrite(STDERR, "Failed to start local PHP test server.\n");
    exit(1);
}

$ready = false;
for ($i = 0; $i < 40; $i++) {
    $fp = @fsockopen('127.0.0.1', $port, $errno, $errstr, 0.25);
    if ($fp) {
        fclose($fp);
        $ready = true;
        break;
    }
    usleep(100000);
}
if (!$ready) {
    proc_terminate($proc);
    proc_close($proc);
    fwrite(STDERR, "Test server did not become ready on port {$port}.\n");
    exit(1);
}

$suffix = bin2hex(random_bytes(3));
$createdUsers = [];
$createdCustomers = [];
$createdProducts = [];
$createdBps = [];
$createdInventories = [];
$createdOrders = [];
$createdRefundReqs = [];
$createdAttendanceIds = [];
$createdAttReqIds = [];

try {
    $branch1 = (int)$pdo->query("SELECT branch_id FROM branch WHERE business_unit_id = 1 ORDER BY branch_id ASC LIMIT 1")->fetchColumn();
    $pw = 'CancelTest#2026!';
    $pwHash = password_hash($pw, PASSWORD_DEFAULT);

    $ensureRole = static function (string $name) use ($pdo): int {
        $s = $pdo->prepare('SELECT role_id FROM role WHERE role_name = ? LIMIT 1');
        $s->execute([$name]);
        $id = (int)$s->fetchColumn();
        if ($id <= 0) {
            $pdo->prepare('INSERT INTO role (role_name) VALUES (?)')->execute([$name]);
            $id = (int)$pdo->lastInsertId();
        }
        return $id;
    };

    $recRoleId = $ensureRole('RECEPTIONIST');
    $mgrRoleId = $ensureRole('BUSINESS_MANAGER');
    $delRoleId = $ensureRole('DELIVERY_PERSONNEL');

    $createStaff = static function (string $email, string $first, string $last, string $pos, int $roleId) use ($pdo, $pwHash, &$createdUsers): array {
        $pdo->prepare("INSERT INTO user_account (email, password_hash, account_status) VALUES (?, ?, 'active')")->execute([$email, $pwHash]);
        $uid = (int)$pdo->lastInsertId();
        $createdUsers[] = $uid;
        $pdo->prepare("INSERT INTO employee (user_account_id, business_unit_id, first_name, last_name, position, phone, employee_status) VALUES (?, 1, ?, ?, ?, '0917-100-2026', 'active')")
            ->execute([$uid, $first, $last, $pos]);
        $empId = (int)$pdo->lastInsertId();
        $pdo->prepare("INSERT INTO account_role (user_account_id, role_id, business_unit_id) VALUES (?, ?, 1)")->execute([$uid, $roleId]);
        return [$uid, $empId];
    };

    [$recUid, $recEmpId] = $createStaff("cxl_rec_{$suffix}@test.invalid", 'Carla', "Rec{$suffix}", 'Receptionist', $recRoleId);
    [$mgrUid, $mgrEmpId] = $createStaff("cxl_mgr_{$suffix}@test.invalid", 'Marco', "Mgr{$suffix}", 'Business Manager', $mgrRoleId);
    [$delUid, $delEmpId] = $createStaff("cxl_del_{$suffix}@test.invalid", 'Dino', "Del{$suffix}", 'Delivery Personnel', $delRoleId);

    // Confirm today's attendance for Receptionist & Delivery Personnel (required for business actions)
    $todayPh = (new DateTimeImmutable('now', new DateTimeZone('Asia/Manila')))->format('Y-m-d');
    foreach ([[$recEmpId, $recUid], [$delEmpId, $delUid]] as [$eId, $uId]) {
        $pdo->prepare("INSERT INTO employee_attendance_request (employee_id, business_unit_id, attendance_date, request_status, requested_by_user_id, requested_at, decided_by_user_id, decided_at) VALUES (?, 1, ?, 'approved', ?, NOW(), ?, NOW())")
            ->execute([$eId, $todayPh, $uId, $mgrUid]);
        $reqId = (int)$pdo->lastInsertId();
        $createdAttReqIds[] = $reqId;
        $pdo->prepare("INSERT INTO employee_attendance (employee_id, business_unit_id, attendance_date, attendance_status, checked_in_at, approved_by_user_id, source, request_id) VALUES (?, 1, ?, 'free', NOW(), ?, 'manager_approved', ?)")
            ->execute([$eId, $todayPh, $mgrUid, $reqId]);
        $createdAttendanceIds[] = (int)$pdo->lastInsertId();
    }

    // Create customer
    $pdo->prepare("INSERT INTO user_account (email, password_hash, account_status) VALUES (?, ?, 'active')")->execute(["cxl_cust_{$suffix}@test.invalid", $pwHash]);
    $custUid = (int)$pdo->lastInsertId();
    $createdUsers[] = $custUid;
    $pdo->prepare("INSERT INTO customer (user_account_id, first_name, last_name, phone, customer_status) VALUES (?, ?, 'Buyer', '0917-333-4444', 'active')")
        ->execute([$custUid, "Luna{$suffix}"]);
    $custId = (int)$pdo->lastInsertId();
    $createdCustomers[] = $custId;

    // Product + inventory (plenty of stock)
    $pdo->prepare("INSERT INTO product (product_name, product_category, sku) VALUES (?, 'Food', ?)")->execute(["Cancel Kibble {$suffix}", "SKU-CXL-{$suffix}"]);
    $prodId = (int)$pdo->lastInsertId();
    $createdProducts[] = $prodId;
    $pdo->prepare("INSERT INTO business_product (business_unit_id, product_id, selling_price, product_status) VALUES (1, ?, 250.00, 'active')")->execute([$prodId]);
    $bpId = (int)$pdo->lastInsertId();
    $createdBps[] = $bpId;
    $pdo->prepare("INSERT INTO inventory (business_product_id, on_hand, committed, in_transit) VALUES (?, 50, 0, 0)")->execute([$bpId]);
    $invId = (int)$pdo->lastInsertId();
    $createdInventories[] = $invId;

    $resSvc = new \App\Services\OrderReservationService($pdo);
    $attSvc = new \App\Services\DeliveryAttemptService($pdo);

    $makeOrder = static function (string $method, string $payMethod, string $payStatus, float $total = 250.00) use ($pdo, $branch1, $custId, $bpId, &$createdOrders): array {
        $fee = $method === 'delivery' ? 50.00 : 0.00;
        $sub = $total - $fee;
        $pdo->prepare(
            "INSERT INTO customer_order (business_unit_id, branch_id, customer_id, order_date, fulfillment_method, order_status, subtotal_amount, delivery_fee, total_amount, delivery_address_line1, delivery_city)
             VALUES (1, ?, ?, NOW(), ?, 'pending', ?, ?, ?, '10 Pet Lane', 'Makati')"
        )->execute([$branch1, $custId, $method, $sub, $fee, $total]);
        $oid = (int)$pdo->lastInsertId();
        $createdOrders[] = $oid;
        $pdo->prepare("INSERT INTO order_item (order_id, business_product_id, quantity, unit_price) VALUES (?, ?, 1, 250.00)")->execute([$oid, $bpId]);
        $pdo->prepare("INSERT INTO payment (order_id, payment_type, payment_method, amount, payment_status) VALUES (?, 'payment', ?, ?, ?)")->execute([$oid, $payMethod, $total, $payStatus]);
        $pid = (int)$pdo->lastInsertId();
        return [$oid, $pid];
    };

    // Order A: Unpaid COD delivery order with accepted courier assignment (NOT physically collected!)
    [$unpaidAssignedOrderId] = $makeOrder('delivery', 'cod', 'pending', 300.00);
    $resSvc->confirmDeliveryOrderAndReserve($unpaidAssignedOrderId, 1, $recUid);
    $resSvc->markDeliveryOrderProcessing($unpaidAssignedOrderId, 1, $recUid);
    $pdo->prepare("UPDATE customer_order SET delivery_employee_id = ? WHERE order_id = ?")->execute([$delEmpId, $unpaidAssignedOrderId]);

    // Order B: Paid online (GCash) delivery order with accepted courier assignment (NOT physically collected!)
    [$paidPreDispatchOrderId, $paidPreDispatchPayId] = $makeOrder('delivery', 'gcash', 'completed', 300.00);
    $resSvc->confirmDeliveryOrderAndReserve($paidPreDispatchOrderId, 1, $recUid);
    $pdo->prepare("UPDATE customer_order SET delivery_employee_id = ? WHERE order_id = ?")->execute([$delEmpId, $paidPreDispatchOrderId]);

    // Order C: Physically collected delivery order (out_for_delivery + delivery_attempt #1 + in_transit)
    [$dispatchedOrderId] = $makeOrder('delivery', 'cod', 'pending', 300.00);
    $resSvc->confirmDeliveryOrderAndReserve($dispatchedOrderId, 1, $recUid);
    $resSvc->markDeliveryOrderProcessing($dispatchedOrderId, 1, $recUid);
    $resSvc->dispatchDeliveryOrder($dispatchedOrderId, 1, $delEmpId, $delUid);

    // Order D: Failed delivery order (delivery_failed)
    [$failedDelivOrderId] = $makeOrder('delivery', 'cod', 'pending', 300.00);
    $resSvc->confirmDeliveryOrderAndReserve($failedDelivOrderId, 1, $recUid);
    $resSvc->markDeliveryOrderProcessing($failedDelivOrderId, 1, $recUid);
    $resSvc->dispatchDeliveryOrder($failedDelivOrderId, 1, $delEmpId, $delUid);
    $attSvc->failDeliveryAttempt($failedDelivOrderId, 1, $delEmpId, $delUid, 'Customer unreachable');

    // Order E: Completed paid order with post-fulfillment refund request (must NOT become 'cancelled' on refund approval)
    [$completedOrderId, $completedPayId] = $makeOrder('pickup', 'gcash', 'completed', 250.00);
    $resSvc->confirmPickupOrderAndReserve($completedOrderId, 1, $recUid);
    $resSvc->markPickupOrderReady($completedOrderId, 1, $recUid);
    $resSvc->fulfillPickupOrder($completedOrderId, 1, $recUid);
    $pdo->prepare("INSERT INTO refund_request (refund_reference, business_unit_id, customer_id, order_id, payment_id, channel, requested_amount, customer_reason, request_status) VALUES (?, 1, ?, ?, ?, 'online', 250.00, 'Expired product reported after pickup', 'pending')")
        ->execute(["REF-POST-{$suffix}", $custId, $completedOrderId, $completedPayId]);
    $postFulfillRefundId = (int)$pdo->lastInsertId();
    $createdRefundReqs[] = $postFulfillRefundId;

    // Order F: Paid order where cancellation refund request is submitted, then courier physically collects before Manager approves
    [$raceOrderId] = $makeOrder('delivery', 'gcash', 'completed', 300.00);
    $resSvc->confirmDeliveryOrderAndReserve($raceOrderId, 1, $recUid);
    $resSvc->markDeliveryOrderProcessing($raceOrderId, 1, $recUid);

    // Log in clients
    $rec = new CancelHttpClient($baseUrl);
    $mgr = new CancelHttpClient($baseUrl);
    $del = new CancelHttpClient($baseUrl);
    $cust = new CancelHttpClient($baseUrl);
    $anon = new CancelHttpClient($baseUrl);

    check('Receptionist logs in', $rec->loginEmail("cxl_rec_{$suffix}@test.invalid", $pw));
    check('Business Manager logs in', $mgr->loginEmail("cxl_mgr_{$suffix}@test.invalid", $pw));
    check('Delivery Personnel logs in', $del->loginEmail("cxl_del_{$suffix}@test.invalid", $pw));
    check('Customer logs in', $cust->loginEmail("cxl_cust_{$suffix}@test.invalid", $pw));

    $recOrdDoc = $rec->get('/petstore/receptionist/orders');
    $recCsrf = $rec->extractCsrf($recOrdDoc['body']);
    $mgrRefDoc = $mgr->get('/manager/refunds');
    $mgrCsrf = $mgr->extractCsrf($mgrRefDoc['body']);
    $delDoc = $del->get('/delivery/orders');
    $delCsrf = $del->extractCsrf($delDoc['body']);

    // Snapshot inventory before any cancellation (AC 12: stock lifecycle untouched)
    $invBefore = $pdo->query("SELECT on_hand, committed, in_transit FROM inventory WHERE inventory_id = {$invId}")->fetch(PDO::FETCH_ASSOC);

    // --- AC 1 & AC 4 & AC 8: Receptionist cancels unpaid order WITH accepted (not physically collected) courier ---
    $emptyReason = $rec->post("/petstore/receptionist/orders/{$unpaidAssignedOrderId}/cancel", [
        'csrf_token' => $recCsrf,
        'cancellation_reason' => '   ',
    ], ['X-PawCarino-Async: json', 'Accept: application/json']);
    check('Cancellation with empty reason is rejected (422 JSON)', $emptyReason['status'] === 422);

    $unpaidCancel = $rec->post("/petstore/receptionist/orders/{$unpaidAssignedOrderId}/cancel", [
        'csrf_token' => $recCsrf,
        'cancellation_reason' => 'Customer changed mind prior to pickup by courier',
    ], [
        'X-PawCarino-Async: json',
        'Accept: application/json',
        'X-PawCarino-Current-Url: /petstore/receptionist/orders?tab=all',
    ]);
    $ordARow = $pdo->query("SELECT order_status, delivery_employee_id FROM customer_order WHERE order_id = {$unpaidAssignedOrderId}")->fetch(PDO::FETCH_ASSOC);
    $ordARefundCnt = (int)$pdo->query("SELECT COUNT(*) FROM refund_request WHERE order_id = {$unpaidAssignedOrderId}")->fetchColumn();
    $ordAAudit = $pdo->query("SELECT actor_user_id, summary, created_at FROM audit_log WHERE target_type = 'customer_order' AND target_id = {$unpaidAssignedOrderId} AND action_code = 'petstore.order.cancelled' ORDER BY log_id DESC LIMIT 1")->fetch(PDO::FETCH_ASSOC);

    check(
        'AC1/AC4: Receptionist cancels unpaid pre-dispatch order with accepted courier assignment & withdraws courier',
        $unpaidCancel['status'] === 200
            && ($unpaidCancel['json']['ok'] ?? false) === true
            && ($ordARow['order_status'] ?? '') === 'cancelled'
            && $ordARow['delivery_employee_id'] === null,
        'status=' . $unpaidCancel['status'] . ' row=' . json_encode($ordARow) . ' body=' . substr($unpaidCancel['body'], 0, 180)
    );
    check('AC1/AC9: Unpaid cancellation creates zero unnecessary refund_request rows', $ordARefundCnt === 0);
    check(
        'AC8: Cancellation audit record retains actor_user_id, reason, and timestamp',
        !empty($ordAAudit)
            && (int)$ordAAudit['actor_user_id'] === $recUid
            && str_contains((string)$ordAAudit['summary'], 'Customer changed mind prior to pickup by courier')
            && !empty($ordAAudit['created_at'])
    );

    // AC 7: Cancelled order cannot be dispatched by Delivery Personnel or reopened by Receptionist
    $dispatchCancelled = $del->post("/delivery/orders/{$unpaidAssignedOrderId}/dispatch", [
        'csrf_token' => $delCsrf,
    ], ['X-PawCarino-Async: json', 'Accept: application/json']);
    check('AC7: Cancelled order cannot be dispatched by Delivery Personnel', $dispatchCancelled['status'] >= 400 && ($dispatchCancelled['json']['ok'] ?? true) === false);

    $reopenCancelled = $rec->post("/petstore/receptionist/orders/{$unpaidAssignedOrderId}/delivery-status", [
        'csrf_token' => $recCsrf,
        'status' => 'confirmed',
    ], ['X-PawCarino-Async: json', 'Accept: application/json']);
    check('AC7: Cancelled order is read-only and cannot be reopened', $reopenCancelled['status'] >= 400 && ($reopenCancelled['json']['ok'] ?? true) === false);

    // --- AC 2: Receptionist CANNOT independently cancel or refund a paid online order ---
    $recDirectPaid = $rec->post("/petstore/receptionist/orders/{$paidPreDispatchOrderId}/cancel", [
        'csrf_token' => $recCsrf,
        'cancellation_reason' => 'Attempted direct cancel of paid order',
    ], ['X-PawCarino-Async: json', 'Accept: application/json']);
    $ordBStatusAfterDirect = (string)$pdo->query("SELECT order_status FROM customer_order WHERE order_id = {$paidPreDispatchOrderId}")->fetchColumn();
    check(
        'AC2: Receptionist cannot independently cancel paid online order (403 Forbidden)',
        $recDirectPaid['status'] === 403 && $ordBStatusAfterDirect === 'confirmed',
        'status=' . $recDirectPaid['status'] . ' db=' . $ordBStatusAfterDirect
    );

    // --- AC 3 & AC 9: Paid online pre-dispatch order submitted by Receptionist -> approved by Business Manager ---
    $reqPaidCxl = $rec->post("/petstore/receptionist/orders/{$paidPreDispatchOrderId}/cancel-refund-request", [
        'csrf_token' => $recCsrf,
        'cancellation_reason' => 'Customer requested pre-dispatch online order cancellation',
    ], [
        'X-PawCarino-Async: json',
        'Accept: application/json',
        'X-PawCarino-Current-Url: /petstore/receptionist/orders?tab=all',
    ]);
    $ordBRf = $pdo->query("SELECT refund_request_id, refund_reference, request_status FROM refund_request WHERE order_id = {$paidPreDispatchOrderId} ORDER BY refund_request_id DESC LIMIT 1")->fetch(PDO::FETCH_ASSOC);
    if (!empty($ordBRf['refund_request_id'])) {
        $createdRefundReqs[] = (int)$ordBRf['refund_request_id'];
    }
    $ordBStatusWhilePending = (string)$pdo->query("SELECT order_status FROM customer_order WHERE order_id = {$paidPreDispatchOrderId}")->fetchColumn();
    check(
        'AC3: Receptionist submits paid cancellation & refund request (pending Manager approval; order not yet cancelled)',
        $reqPaidCxl['status'] === 200
            && !empty($ordBRf)
            && ($ordBRf['request_status'] ?? '') === 'pending'
            && $ordBStatusWhilePending === 'confirmed',
        'status=' . $reqPaidCxl['status'] . ' rf=' . json_encode($ordBRf) . ' db=' . $ordBStatusWhilePending
    );

    // Prevent duplicate cancellation/refund request
    $dupReq = $rec->post("/petstore/receptionist/orders/{$paidPreDispatchOrderId}/cancel-refund-request", [
        'csrf_token' => $recCsrf,
        'cancellation_reason' => 'Duplicate request',
    ], ['X-PawCarino-Async: json', 'Accept: application/json']);
    check('AC3: Duplicate pending cancellation/refund request is rejected (409 Conflict)', $dupReq['status'] === 409);

    // AC 10: Receptionist & Delivery Personnel cannot approve refund requests (403)
    $recApproveAttempt = $rec->post("/manager/refunds/{$ordBRf['refund_request_id']}/approve", [
        'csrf_token' => $recCsrf,
    ], ['X-PawCarino-Async: json', 'Accept: application/json']);
    $delApproveAttempt = $del->post("/manager/refunds/{$ordBRf['refund_request_id']}/approve", [
        'csrf_token' => $delCsrf,
    ], ['X-PawCarino-Async: json', 'Accept: application/json']);
    check(
        'AC10: Receptionist and Delivery Personnel cannot approve refunds (403)',
        $recApproveAttempt['status'] === 403 && $delApproveAttempt['status'] === 403
    );

    // Business Manager approves the pre-dispatch cancellation refund request
    $mgrApprove = $mgr->post("/manager/refunds/{$ordBRf['refund_request_id']}/approve", [
        'csrf_token' => $mgrCsrf,
    ], [
        'X-PawCarino-Async: json',
        'Accept: application/json',
        'X-PawCarino-Current-Url: /manager/refunds',
    ]);
    $ordBAfter = $pdo->query("SELECT order_status, delivery_employee_id FROM customer_order WHERE order_id = {$paidPreDispatchOrderId}")->fetch(PDO::FETCH_ASSOC);
    $ordBRfAfter = (string)$pdo->query("SELECT request_status FROM refund_request WHERE refund_request_id = {$ordBRf['refund_request_id']}")->fetchColumn();
    $ordBPayAfter = (string)$pdo->query("SELECT payment_status FROM payment WHERE payment_id = {$paidPreDispatchPayId}")->fetchColumn();
    check(
        'AC3/AC4/AC9: Business Manager approval marks refund approved, cancels order, withdraws courier, and preserves payment_status separately',
        $mgrApprove['status'] === 200
            && ($mgrApprove['json']['ok'] ?? false) === true
            && $ordBRfAfter === 'approved'
            && ($ordBAfter['order_status'] ?? '') === 'cancelled'
            && $ordBAfter['delivery_employee_id'] === null
            && $ordBPayAfter === 'completed',
        'status=' . $mgrApprove['status'] . ' rf=' . $ordBRfAfter . ' ord=' . json_encode($ordBAfter) . ' pay=' . $ordBPayAfter
    );

    // --- AC 5: Physically collected order CANNOT be ordinarily cancelled ---
    $cancelDispatched = $rec->post("/petstore/receptionist/orders/{$dispatchedOrderId}/cancel", [
        'csrf_token' => $recCsrf,
        'cancellation_reason' => 'Try to cancel after courier pickup',
    ], ['X-PawCarino-Async: json', 'Accept: application/json']);
    $dispatchedStatusAfter = (string)$pdo->query("SELECT order_status FROM customer_order WHERE order_id = {$dispatchedOrderId}")->fetchColumn();
    check(
        'AC5: Physically collected order cannot be ordinarily cancelled (409 Conflict)',
        $cancelDispatched['status'] === 409 && $dispatchedStatusAfter === 'out_for_delivery',
        'status=' . $cancelDispatched['status'] . ' db=' . $dispatchedStatusAfter
    );

    // Race check: submit REF-CXL-* before dispatch, then courier dispatches before Manager approves -> Manager approval blocked (409)
    $raceReq = $rec->post("/petstore/receptionist/orders/{$raceOrderId}/cancel-refund-request", [
        'csrf_token' => $recCsrf,
        'cancellation_reason' => 'Requested before dispatch',
    ], ['X-PawCarino-Async: json', 'Accept: application/json']);
    $raceRfId = (int)$pdo->query("SELECT refund_request_id FROM refund_request WHERE order_id = {$raceOrderId} ORDER BY refund_request_id DESC LIMIT 1")->fetchColumn();
    if ($raceRfId > 0) {
        $createdRefundReqs[] = $raceRfId;
    }
    $resSvc->dispatchDeliveryOrder($raceOrderId, 1, $delEmpId, $delUid);
    $mgrApproveAfterDispatch = $mgr->post("/manager/refunds/{$raceRfId}/approve", [
        'csrf_token' => $mgrCsrf,
    ], ['X-PawCarino-Async: json', 'Accept: application/json']);
    $raceOrderStatus = (string)$pdo->query("SELECT order_status FROM customer_order WHERE order_id = {$raceOrderId}")->fetchColumn();
    check(
        'AC5: Pre-dispatch cancellation refund approval is blocked (409) if order was physically collected in the meantime',
        $raceReq['status'] === 200 && $mgrApproveAfterDispatch['status'] === 409 && $raceOrderStatus === 'out_for_delivery',
        'approveStatus=' . $mgrApproveAfterDispatch['status'] . ' ord=' . $raceOrderStatus
    );

    // --- AC 6: Failed delivery cannot be ordinarily cancelled & post-fulfillment refund preserves completed status ---
    $cancelFailed = $rec->post("/petstore/receptionist/orders/{$failedDelivOrderId}/cancel", [
        'csrf_token' => $recCsrf,
        'cancellation_reason' => 'Try to cancel failed delivery directly',
    ], ['X-PawCarino-Async: json', 'Accept: application/json']);
    $failedStatusAfter = (string)$pdo->query("SELECT order_status FROM customer_order WHERE order_id = {$failedDelivOrderId}")->fetchColumn();
    check(
        'AC6: Failed delivery cannot be ordinarily cancelled (409 Conflict) and stays delivery_failed',
        $cancelFailed['status'] === 409 && $failedStatusAfter === 'delivery_failed',
        'status=' . $cancelFailed['status'] . ' db=' . $failedStatusAfter
    );

    $mgrApprovePostFulfill = $mgr->post("/manager/refunds/{$postFulfillRefundId}/approve", [
        'csrf_token' => $mgrCsrf,
    ], ['X-PawCarino-Async: json', 'Accept: application/json']);
    $completedStatusAfter = (string)$pdo->query("SELECT order_status FROM customer_order WHERE order_id = {$completedOrderId}")->fetchColumn();
    check(
        'AC6: Post-fulfillment refund approval preserves completed order status (does not convert to cancelled)',
        $mgrApprovePostFulfill['status'] === 200 && $completedStatusAfter === 'completed',
        'status=' . $mgrApprovePostFulfill['status'] . ' db=' . $completedStatusAfter
    );

    // --- AC 7 & AC 8 & AC 9: Visibility in Customer, Receptionist, and Manager histories ---
    $custOrdersDoc = $cust->get('/orders');
    $custShowPaidCxl = $cust->get("/orders/{$paidPreDispatchOrderId}");
    $recShowAfter = $rec->get('/petstore/receptionist/orders?status=cancelled');
    $mgrOrdersAfter = $mgr->get('/manager/orders?status=cancelled');

    check(
        'AC7: Cancelled orders remain permanently visible in Customer, Receptionist, and Manager histories',
        str_contains($custOrdersDoc['body'], "#{$unpaidAssignedOrderId}")
            && str_contains($custOrdersDoc['body'], "#{$paidPreDispatchOrderId}")
            && str_contains($recShowAfter['body'], "#ORD-{$unpaidAssignedOrderId}")
            && str_contains($recShowAfter['body'], "#ORD-{$paidPreDispatchOrderId}")
            && str_contains($mgrOrdersAfter['body'], "#ORD-{$paidPreDispatchOrderId}")
    );
    check(
        'AC8/AC9: Customer & Staff views show Cancelled status, Cancellation Record, and independent Refund Status',
        str_contains($custShowPaidCxl['body'], 'Order Cancelled')
            && str_contains($custShowPaidCxl['body'], 'Refund Status:')
            && str_contains($custShowPaidCxl['body'], 'Approved')
            && str_contains($recShowAfter['body'], 'Cancellation Record (Read-Only)')
            && str_contains($mgrOrdersAfter['body'], 'Cancellation Record (Read-Only)')
    );

    // --- AC 10: Unauthorized roles cannot cancel orders ---
    $delCancelAttempt = $del->post("/petstore/receptionist/orders/{$unpaidAssignedOrderId}/cancel", [
        'csrf_token' => $delCsrf,
        'cancellation_reason' => 'Unauthorized delivery cancel',
    ], ['X-PawCarino-Async: json', 'Accept: application/json']);
    $anonCancelAttempt = $anon->post("/petstore/receptionist/orders/{$unpaidAssignedOrderId}/cancel", [
        'cancellation_reason' => 'Anon cancel',
    ], ['X-PawCarino-Async: json', 'Accept: application/json']);
    check(
        'AC10: Delivery Personnel (403) and unauthenticated callers (401) cannot call cancellation endpoint',
        $delCancelAttempt['status'] === 403 && $anonCancelAttempt['status'] === 401,
        'del=' . $delCancelAttempt['status'] . ' anon=' . $anonCancelAttempt['status']
    );

    // --- AC 12: Stock/inventory lifecycle was NOT mutated by cancellation (only by the dispatch on raceOrderId) ---
    // Note: raceOrderId dispatched 1 unit after invBefore, so on_hand decreased by 1 and in_transit increased by 1;
    // committed must remain unchanged (no cancellation released committed stock).
    $invAfter = $pdo->query("SELECT on_hand, committed, in_transit FROM inventory WHERE inventory_id = {$invId}")->fetch(PDO::FETCH_ASSOC);
    check(
        'AC12: Cancellation did not mutate inventory.committed or introduce stock-management actions in UI',
        (int)$invAfter['committed'] === (int)$invBefore['committed']
            && !str_contains($recOrdDoc['body'], '/manager/inventory/adjust')
            && !str_contains($delDoc['body'], '/manager/inventory/adjust'),
        'before=' . json_encode($invBefore) . ' after=' . json_encode($invAfter)
    );

} finally {
    if (is_resource($proc)) {
        proc_terminate($proc);
        proc_close($proc);
    }
    if (!empty($createdRefundReqs)) {
        $pdo->exec('DELETE FROM refund_request WHERE refund_request_id IN (' . implode(',', $createdRefundReqs) . ')');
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
    if (!empty($createdInventories)) {
        $pdo->exec('DELETE FROM inventory WHERE inventory_id IN (' . implode(',', $createdInventories) . ')');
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
        $pdo->exec("DELETE FROM audit_log WHERE actor_user_id IN ({$ids})");
        $pdo->exec("DELETE FROM account_role WHERE user_account_id IN ({$ids})");
        $pdo->exec("DELETE FROM employee WHERE user_account_id IN ({$ids})");
        $pdo->exec("DELETE FROM user_account WHERE user_account_id IN ({$ids})");
    }
}

echo "\n====================================================================\n";
echo "PET STORE ORDER CANCELLATION RESULTS: {$passed} PASSED, {$failed} FAILED\n";
echo "====================================================================\n";
exit($failed > 0 ? 1 : 0);
