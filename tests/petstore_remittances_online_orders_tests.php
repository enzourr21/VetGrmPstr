<?php
declare(strict_types=1);

/**
 * PawCariño — Pet Store Remittances (Role-Specific Columns & Completed Online Orders) Regression Suite
 *
 * Targets only explicitly allowlisted local test databases (vetgrpet_test, vetgrpet_test_regression).
 * Requires Migration 045 & Migration 046.
 */

require_once dirname(__DIR__) . '/app/bootstrap.php';
require_once __DIR__ . '/process_cleanup_helper.php';

use App\Core\Database;
use App\Services\DeliveryAttemptService;
use App\Services\OrderPaymentService;
use App\Services\OrderReservationService;

$pdo = Database::pdo();
$dbName = (string)$pdo->query('SELECT DATABASE()')->fetchColumn();
$allowedTestDatabases = ['vetgrpet_test', 'vetgrpet_test_regression'];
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

final class RemitOnlineHttpClient
{
    public array $cookies = [];
    private string $baseUrl;

    public function __construct(string $baseUrl)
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

    private function send(string $method, string $path, ?string $body = null, array $extraHeaders = []): array
    {
        $ch = curl_init($this->baseUrl . $path);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_HEADER, true);
        curl_setopt($ch, CURLOPT_FOLLOWLOCATION, false);
        curl_setopt($ch, CURLOPT_TIMEOUT, 15);
        curl_setopt($ch, CURLOPT_CUSTOMREQUEST, $method);

        $headers = $extraHeaders;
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

        $location = '';
        if (preg_match('/^Location:\s*(\S+)/mi', $rawHeaders, $lm)) {
            $location = trim($lm[1]);
        }

        $decoded = json_decode($respBody, true);

        return [
            'status' => $status,
            'headers' => $rawHeaders,
            'body' => $respBody,
            'location' => $location,
            'json' => is_array($decoded) ? $decoded : null,
        ];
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

function extractElementById(string $html, string $id): string
{
    $quoted = preg_quote($id, '#');
    if (preg_match('#<(section|tr|dialog)\b[^>]*\bid="' . $quoted . '"[^>]*>(.*?)</\1>#s', $html, $m)) {
        return $m[0];
    }
    return '';
}

$port = 18098;
[$serverProc, $serverPipes] = startBuiltInServer($port);
$baseUrl = "http://127.0.0.1:{$port}";
$suffix = bin2hex(random_bytes(4));
$pwPlain = 'OnlineRemit!2026';
$pwHash = password_hash($pwPlain, PASSWORD_BCRYPT);
$unitId = 1;
$todayPh = DeliveryAttemptService::philippineTodayDate();

$reservationService = new OrderReservationService($pdo);
$paymentService = new OrderPaymentService($pdo);

$cleanup = [
    'remittances' => [],
    'orders' => [],
    'products' => [],
    'branches' => [],
    'customers' => [],
    'employees' => [],
    'users' => [],
    'attendance' => [],
    'attendance_requests' => [],
];

try {
    echo "====================================================================\n";
    echo "PET STORE REMITTANCES & ONLINE ORDERS TEST SUITE (DB: {$dbName})\n";
    echo "====================================================================\n";

    $branchId = (int)$pdo->query("SELECT branch_id FROM branch WHERE business_unit_id = 1 LIMIT 1")->fetchColumn();
    if ($branchId <= 0) {
        $pdo->exec("INSERT INTO branch (business_unit_id, branch_name, city, phone) VALUES (1, 'Remit Test Branch', 'Manila', '000-0000')");
        $branchId = (int)$pdo->lastInsertId();
        $cleanup['branches'][] = $branchId;
    }

    $roleIds = [];
    foreach (['DELIVERY_PERSONNEL', 'RECEPTIONIST', 'BUSINESS_MANAGER'] as $rName) {
        $roleIds[$rName] = (int)$pdo->query("SELECT role_id FROM role WHERE role_name = '{$rName}' LIMIT 1")->fetchColumn();
    }

    $createStaff = static function (string $tag, string $first, string $last, array $roles) use ($pdo, $suffix, $pwHash, $roleIds, &$cleanup): array {
        $email = "rmt_{$tag}_{$suffix}@test.local";
        $pdo->prepare("INSERT INTO user_account (email, password_hash, account_status, email_verified_at) VALUES (?, ?, 'active', NOW())")
            ->execute([$email, $pwHash]);
        $uid = (int)$pdo->lastInsertId();
        $cleanup['users'][] = $uid;

        $pdo->prepare("INSERT INTO employee (user_account_id, business_unit_id, first_name, last_name, position, employee_status) VALUES (?, 1, ?, ?, ?, 'active')")
            ->execute([$uid, $first, $last, $roles[0]]);
        $empId = (int)$pdo->lastInsertId();
        $cleanup['employees'][] = $empId;

        foreach ($roles as $rName) {
            $pdo->prepare("INSERT INTO account_role (user_account_id, role_id, business_unit_id) VALUES (?, ?, 1)")
                ->execute([$uid, $roleIds[$rName]]);
        }

        return [$uid, $empId, $email];
    };

    [$dpUid, $dpEmpId, $dpEmail] = $createStaff('dp', 'Dan', 'Courier', ['DELIVERY_PERSONNEL']);
    [$recUid, $recEmpId, $recEmail] = $createStaff('rec', 'Rina', 'Receptionist', ['RECEPTIONIST']);
    [$bmUid, $bmEmpId, $bmEmail] = $createStaff('bm', 'Ben', 'Manager', ['BUSINESS_MANAGER']);

    // Approve attendance for Receptionist so she can acknowledge COD remittance
    $pdo->prepare(
        "INSERT INTO employee_attendance_request
         (employee_id, business_unit_id, attendance_date, request_status, requested_by_user_id, requested_at, decided_by_user_id, decided_at)
         VALUES (?, 1, ?, 'approved', ?, NOW(), ?, NOW())"
    )->execute([$recEmpId, $todayPh, $recUid, $bmUid]);
    $reqId = (int)$pdo->lastInsertId();
    $cleanup['attendance_requests'][] = $reqId;

    $pdo->prepare(
        "INSERT INTO employee_attendance
         (employee_id, business_unit_id, attendance_date, attendance_status, checked_in_at, approved_by_user_id, source, request_id)
         VALUES (?, 1, ?, 'free', NOW(), ?, 'manager_approved', ?)"
    )->execute([$recEmpId, $todayPh, $bmUid, $reqId]);
    $cleanup['attendance'][] = (int)$pdo->lastInsertId();

    // Create customer & product
    $pdo->prepare("INSERT INTO user_account (email, password_hash, account_status) VALUES (?, ?, 'active')")
        ->execute(["cust_{$suffix}@test.local", $pwHash]);
    $custUid = (int)$pdo->lastInsertId();
    $cleanup['users'][] = $custUid;

    $pdo->prepare("INSERT INTO customer (user_account_id, first_name, last_name, phone, address_line1, city, customer_status) VALUES (?, 'Carla', ?, '09170000001', '123 Pet St', 'Manila', 'active')")
        ->execute([$custUid, "Buyer{$suffix}"]);
    $custId = (int)$pdo->lastInsertId();
    $cleanup['customers'][] = $custId;

    $pdo->prepare("INSERT INTO product (product_name, product_category, sku) VALUES (?, 'Food', ?)")
        ->execute(["Test Kibble {$suffix}", "SKU-ORM-{$suffix}"]);
    $prodId = (int)$pdo->lastInsertId();
    $cleanup['products'][] = $prodId;

    $pdo->prepare("INSERT INTO business_product (business_unit_id, product_id, selling_price, product_status, requires_batch_tracking) VALUES (1, ?, 250.00, 'active', 0)")
        ->execute([$prodId]);
    $bpId = (int)$pdo->lastInsertId();

    $pdo->prepare("INSERT INTO inventory (business_product_id, on_hand, committed, in_transit) VALUES (?, 50, 0, 0)")
        ->execute([$bpId]);

    // Helper: create completed COD delivery order + auto remittance
    $createCodDeliveryOrder = static function () use ($pdo, $custId, $branchId, $bpId, $dpEmpId, $dpUid, $recUid, $reservationService, $paymentService, &$cleanup): array {
        $pdo->prepare(
            "INSERT INTO customer_order (customer_id, business_unit_id, branch_id, fulfillment_method, order_status, subtotal_amount, delivery_fee, total_amount)
             VALUES (?, 1, ?, 'delivery', 'pending', 250.00, 50.00, 300.00)"
        )->execute([$custId, $branchId]);
        $ordId = (int)$pdo->lastInsertId();
        $cleanup['orders'][] = $ordId;

        $pdo->prepare("INSERT INTO order_item (order_id, business_product_id, quantity, unit_price) VALUES (?, ?, 1, 250.00)")
            ->execute([$ordId, $bpId]);
        $pdo->prepare("INSERT INTO payment (order_id, payment_type, amount, payment_method, payment_status) VALUES (?, 'payment', 300.00, 'cod', 'pending')")
            ->execute([$ordId]);

        $reservationService->confirmDeliveryOrderAndReserve($ordId, 1, $recUid);
        $reservationService->markDeliveryOrderProcessing($ordId, 1, $recUid);
        $reservationService->dispatchDeliveryOrder($ordId, 1, $dpEmpId, $dpUid);
        $reservationService->completeDeliveryOrder($ordId, 1, $dpEmpId, $dpUid, static function () use ($paymentService, $ordId, $dpEmpId, $dpUid): void {
            $paymentService->collectDeliveryCodInTransaction($ordId, 1, $dpEmpId, $dpUid);
        });

        $alloc = $pdo->query("SELECT allocation_id, remittance_id FROM courier_cod_remittance_allocation WHERE order_id = {$ordId} AND allocation_status = 'active'")->fetch(PDO::FETCH_ASSOC);
        $cleanup['remittances'][] = (int)$alloc['remittance_id'];
        return [$ordId, (int)$alloc['allocation_id'], (int)$alloc['remittance_id']];
    };

    // Helper: create completed online-paid delivery order (GCash)
    $createOnlineDeliveryOrder = static function () use ($pdo, $custId, $branchId, $bpId, $dpEmpId, $dpUid, $recUid, $reservationService, &$cleanup): int {
        $pdo->prepare(
            "INSERT INTO customer_order (customer_id, business_unit_id, branch_id, fulfillment_method, order_status, subtotal_amount, delivery_fee, total_amount)
             VALUES (?, 1, ?, 'delivery', 'pending', 500.00, 50.00, 550.00)"
        )->execute([$custId, $branchId]);
        $ordId = (int)$pdo->lastInsertId();
        $cleanup['orders'][] = $ordId;

        $pdo->prepare("INSERT INTO order_item (order_id, business_product_id, quantity, unit_price) VALUES (?, ?, 2, 250.00)")
            ->execute([$ordId, $bpId]);
        $pdo->prepare(
            "INSERT INTO payment (order_id, payment_type, amount, payment_method, payment_status, provider_name, provider_payment_id, collection_channel, collected_at)
             VALUES (?, 'payment', 550.00, 'gcash', 'completed', 'gcash', ?, 'online_gateway', UTC_TIMESTAMP())"
        )->execute([$ordId, "GCASH-TEST-{$ordId}"]);

        $reservationService->confirmDeliveryOrderAndReserve($ordId, 1, $recUid);
        $reservationService->markDeliveryOrderProcessing($ordId, 1, $recUid);
        $reservationService->dispatchDeliveryOrder($ordId, 1, $dpEmpId, $dpUid);
        $reservationService->completeDeliveryOrder($ordId, 1, $dpEmpId, $dpUid);
        return $ordId;
    };

    // Helper: create completed pickup online-paid order (Maya)
    $createOnlinePickupOrder = static function () use ($pdo, $custId, $branchId, $bpId, $recUid, $reservationService, &$cleanup): int {
        $pdo->prepare(
            "INSERT INTO customer_order (customer_id, business_unit_id, branch_id, fulfillment_method, order_status, subtotal_amount, delivery_fee, total_amount)
             VALUES (?, 1, ?, 'pickup', 'pending', 250.00, 0.00, 250.00)"
        )->execute([$custId, $branchId]);
        $ordId = (int)$pdo->lastInsertId();
        $cleanup['orders'][] = $ordId;

        $pdo->prepare("INSERT INTO order_item (order_id, business_product_id, quantity, unit_price) VALUES (?, ?, 1, 250.00)")
            ->execute([$ordId, $bpId]);
        $pdo->prepare(
            "INSERT INTO payment (order_id, payment_type, amount, payment_method, payment_status, provider_name, provider_payment_id, collection_channel, collected_at)
             VALUES (?, 'payment', 250.00, 'maya', 'completed', 'maya', ?, 'online_gateway', UTC_TIMESTAMP())"
        )->execute([$ordId, "MAYA-TEST-{$ordId}"]);

        $reservationService->confirmPickupOrderAndReserve($ordId, 1, $recUid);
        $reservationService->markPickupOrderReady($ordId, 1, $recUid);
        $reservationService->fulfillPickupOrder($ordId, 1, $recUid);
        return $ordId;
    };

    [$codOrdId, $codAllocId, $codRemitId] = $createCodDeliveryOrder();
    $onlineDelivOrdId = $createOnlineDeliveryOrder();
    $onlinePickupOrdId = $createOnlinePickupOrder();

    $dpClient = new RemitOnlineHttpClient($baseUrl);
    $recClient = new RemitOnlineHttpClient($baseUrl);
    $bmClient = new RemitOnlineHttpClient($baseUrl);

    $dpClient->staffLogin($dpEmail, $pwPlain);
    $recClient->staffLogin($recEmail, $pwPlain);
    $bmClient->staffLogin($bmEmail, $pwPlain);

    // 1. Check DP page: no "Receipt Status", shows "Receptionist" column; COD is Not received, online delivery order is Received, pickup order not listed
    $dpPage = $dpClient->get('/delivery/remittances');
    check('DP /delivery/remittances returns 200', $dpPage['status'] === 200);
    check(
        'DP page removes redundant Receipt Status header and shows Receptionist column',
        !str_contains($dpPage['body'], 'Receipt Status') && str_contains($dpPage['body'], '<th>Receptionist</th>')
    );
    $dpCodRow = extractElementById($dpPage['body'], "allocation-row-{$codAllocId}");
    $dpOnlineRow = extractElementById($dpPage['body'], "online-order-row-{$onlineDelivOrdId}");
    $dpPickupRow = extractElementById($dpPage['body'], "online-order-row-{$onlinePickupOrdId}");
    check('DP sees COD delivery remittance as Receptionist Not received initially', str_contains($dpCodRow, 'Not received'));
    check('DP always sees completed online delivery order as Receptionist Received', $dpOnlineRow !== '' && str_contains($dpOnlineRow, '>Received<') && !str_contains($dpOnlineRow, 'Not received'));
    check('DP does not see pickup online order assigned to no courier', $dpPickupRow === '');

    // 2. Check Receptionist page: no "Receipt Status", shows DP + Receptionist + Business Manager columns
    $recPage = $recClient->get('/petstore/receptionist/remittances');
    check('Receptionist /petstore/receptionist/remittances returns 200', $recPage['status'] === 200);
    check(
        'Receptionist page removes redundant Receipt Status header and shows DP, Receptionist, Business Manager columns',
        !str_contains($recPage['body'], 'Receipt Status')
        && str_contains($recPage['body'], '<th>Delivery Personnel</th>')
        && str_contains($recPage['body'], '<th>Receptionist</th>')
        && str_contains($recPage['body'], '<th>Business Manager</th>')
    );
    $recCodRow = extractElementById($recPage['body'], "allocation-row-{$codAllocId}");
    $recOnlineDelivRow = extractElementById($recPage['body'], "online-order-row-{$onlineDelivOrdId}");
    $recOnlinePickupRow = extractElementById($recPage['body'], "online-order-row-{$onlinePickupOrdId}");
    check(
        'Receptionist sees COD remittance with DP Received, Receptionist Not received, BM Not received, and Received button',
        str_contains($recCodRow, "/petstore/receptionist/remittances/allocations/{$codAllocId}/receive")
        && substr_count($recCodRow, '<span class="status ok">Received</span>') === 1
        && substr_count($recCodRow, '<span class="status warn">Not received</span>') === 2
    );
    check(
        'Receptionist sees completed online delivery order with DP Received, Receptionist Received, BM Not received, and NO button',
        $recOnlineDelivRow !== ''
        && substr_count($recOnlineDelivRow, '>Received<') === 2
        && substr_count($recOnlineDelivRow, '>Not received<') === 1
        && !str_contains($recOnlineDelivRow, '<form')
    );
    check(
        'Receptionist sees completed online pickup order with DP Received, Receptionist Received, BM Not received, and NO button',
        $recOnlinePickupRow !== ''
        && substr_count($recOnlinePickupRow, '>Received<') === 2
        && substr_count($recOnlinePickupRow, '>Not received<') === 1
        && !str_contains($recOnlinePickupRow, '<form')
    );

    // 3. Check BM page BEFORE any acknowledgments
    $bmPage = $bmClient->get('/manager/remittances');
    check('BM /manager/remittances returns 200', $bmPage['status'] === 200);
    check(
        'BM page removes redundant Receipt Status header and shows DP, Receptionist, Business Manager columns',
        !str_contains($bmPage['body'], 'Receipt Status')
        && str_contains($bmPage['body'], '<th>Delivery Personnel</th>')
        && str_contains($bmPage['body'], '<th>Receptionist</th>')
        && str_contains($bmPage['body'], '<th>Business Manager</th>')
    );
    $bmOnlineDelivRow = extractElementById($bmPage['body'], "bm-online-order-row-{$onlineDelivOrdId}");
    $bmOnlinePickupRow = extractElementById($bmPage['body'], "bm-online-order-row-{$onlinePickupOrdId}");
    check(
        'BM sees completed online delivery order with DP Received, Receptionist Received, BM Not received, and /orders/{id}/receive button',
        $bmOnlineDelivRow !== ''
        && substr_count($bmOnlineDelivRow, '<span class="status ok">Received</span>') === 2
        && substr_count($bmOnlineDelivRow, '<span class="status warn">Not received</span>') === 1
        && str_contains($bmOnlineDelivRow, "/manager/remittances/orders/{$onlineDelivOrdId}/receive")
    );
    check(
        'BM sees completed online pickup order with DP Received, Receptionist Received, BM Not received, and /orders/{id}/receive button',
        $bmOnlinePickupRow !== ''
        && substr_count($bmOnlinePickupRow, '<span class="status ok">Received</span>') === 2
        && substr_count($bmOnlinePickupRow, '<span class="status warn">Not received</span>') === 1
        && str_contains($bmOnlinePickupRow, "/manager/remittances/orders/{$onlinePickupOrdId}/receive")
    );

    // Check modal has NO duplicate top status pill (od-status-pill) for active rows
    $bmOnlineModal = extractElementById($bmPage['body'], "remit-order-modal-order-{$onlineDelivOrdId}");
    check(
        'Order details modal omits redundant top od-status-pill and shows role-specific statuses only',
        $bmOnlineModal !== ''
        && !str_contains($bmOnlineModal, 'od-status-pill')
        && str_contains($bmOnlineModal, 'Delivery Personnel:')
        && str_contains($bmOnlineModal, 'Receptionist:')
        && str_contains($bmOnlineModal, 'Business Manager:')
    );

    // 4. Receptionist marks COD remittance as Received (existing workflow preserved)
    $recCsrf = $recClient->extractCsrf($recPage['body']);
    $recPost = $recClient->post("/petstore/receptionist/remittances/allocations/{$codAllocId}/receive", ['csrf_token' => $recCsrf]);
    check('Receptionist COD receive POST succeeds (302 redirect)', $recPost['status'] === 302);

    $dpPageAfterRec = $dpClient->get('/delivery/remittances');
    $dpCodRowAfter = extractElementById($dpPageAfterRec['body'], "allocation-row-{$codAllocId}");
    check('DP now sees Receptionist Received for COD remittance', str_contains($dpCodRowAfter, '>Received<') && !str_contains($dpCodRowAfter, 'Not received'));

    // 5. BM marks completed online delivery order as Received
    $bmCsrf = $bmClient->extractCsrf($bmPage['body']);
    $bmOnlinePost = $bmClient->post("/manager/remittances/orders/{$onlineDelivOrdId}/receive", ['csrf_token' => $bmCsrf]);
    check('BM online order receive POST succeeds (302 redirect)', $bmOnlinePost['status'] === 302);

    // Verify DB row & audit record
    $receiptCnt = (int)$pdo->query("SELECT COUNT(*) FROM online_order_remittance_receipt WHERE order_id = {$onlineDelivOrdId}")->fetchColumn();
    check('online_order_remittance_receipt recorded exactly 1 row for online delivery order', $receiptCnt === 1);

    // Verify Receptionist now sees BM as Received for that online order
    $recPageAfterBm = $recClient->get('/petstore/receptionist/remittances');
    $recOnlineDelivAfter = extractElementById($recPageAfterBm['body'], "online-order-row-{$onlineDelivOrdId}");
    check(
        'Receptionist now sees BM Received on the acknowledged online order (3 Received badges, 0 Not received)',
        substr_count($recOnlineDelivAfter, '>Received<') === 3 && !str_contains($recOnlineDelivAfter, 'Not received')
    );

    // Verify BM sees 3 Received badges and no button on acknowledged online order
    $bmPageAfter = $bmClient->get('/manager/remittances');
    $bmOnlineDelivAfter = extractElementById($bmPageAfter['body'], "bm-online-order-row-{$onlineDelivOrdId}");
    check(
        'BM sees acknowledged online order as Received with no action button',
        substr_count($bmOnlineDelivAfter, '>Received<') === 3 && !str_contains($bmOnlineDelivAfter, '<form')
    );

    // 6. Duplicate BM online order receive returns 409 in async JSON mode
    $bmCsrf2 = $bmClient->extractCsrf($bmPageAfter['body']);
    $dupResp = $bmClient->post(
        "/manager/remittances/orders/{$onlineDelivOrdId}/receive",
        ['csrf_token' => $bmCsrf2],
        ['Accept: application/json', 'X-Requested-With: XMLHttpRequest']
    );
    check('Duplicate BM online order receipt returns 409 conflict', $dupResp['status'] === 409 && ($dupResp['json']['code'] ?? '') === 'conflict');

    // 7. Reject COD delivery order on /manager/remittances/orders/{id}/receive (409)
    $codWrongEndpoint = $bmClient->post(
        "/manager/remittances/orders/{$codOrdId}/receive",
        ['csrf_token' => $bmCsrf2],
        ['Accept: application/json', 'X-Requested-With: XMLHttpRequest']
    );
    check('Courier COD delivery order rejected on /orders/{id}/receive (409)', $codWrongEndpoint['status'] === 409);

    // 8. Unauthorized role (Receptionist) blocked from /manager/remittances/orders/{id}/receive (403)
    $recForbidden = $recClient->post("/manager/remittances/orders/{$onlinePickupOrdId}/receive", ['csrf_token' => $recCsrf]);
    check('Receptionist is forbidden (403) from BM online order receive endpoint', $recForbidden['status'] === 403);

    // 9. BM marks COD remittance as Received & legacy verification columns stay NULL (verification separate)
    $bmCodPost = $bmClient->post("/manager/remittances/allocations/{$codAllocId}/receive", ['csrf_token' => $bmCsrf2]);
    check('BM COD allocation receive POST succeeds (302 redirect)', $bmCodPost['status'] === 302);
    $hdrRow = $pdo->query("SELECT remittance_status, verified_total, verified_by_employee_id, verified_at FROM courier_cod_remittance WHERE remittance_id = {$codRemitId}")->fetch(PDO::FETCH_ASSOC);
    check(
        'Remittance verification stays separate (verified_total/verified_by/verified_at remain NULL)',
        $hdrRow['remittance_status'] === 'received'
        && $hdrRow['verified_total'] === null
        && $hdrRow['verified_by_employee_id'] === null
        && $hdrRow['verified_at'] === null
    );
} finally {
    safelyTerminateAndClose($serverProc, $serverPipes, 1.0);

    // Clean up test data in FK-safe order
    try {
        if ($cleanup['orders']) {
            $ordPh = implode(',', array_map('intval', $cleanup['orders']));
            $pdo->exec("DELETE FROM online_order_remittance_receipt WHERE order_id IN ({$ordPh})");
            $pdo->exec("DELETE FROM audit_log WHERE target_type = 'customer_order' AND target_id IN ({$ordPh})");
        }
        if ($cleanup['remittances']) {
            $rmtPh = implode(',', array_map('intval', $cleanup['remittances']));
            $pdo->exec("DELETE al FROM audit_log al JOIN courier_cod_remittance_allocation a ON a.allocation_id = al.target_id WHERE al.target_type = 'courier_cod_remittance_allocation' AND a.remittance_id IN ({$rmtPh})");
            $pdo->exec("DELETE FROM audit_log WHERE target_type = 'courier_cod_remittance' AND target_id IN ({$rmtPh})");
            $pdo->exec("DELETE FROM courier_cod_remittance_receipt_event WHERE remittance_id IN ({$rmtPh})");
            $pdo->exec("DELETE FROM courier_cod_remittance_allocation WHERE remittance_id IN ({$rmtPh})");
            $pdo->exec("DELETE FROM courier_cod_remittance WHERE remittance_id IN ({$rmtPh})");
        }
        if ($cleanup['orders']) {
            $ordPh = implode(',', array_map('intval', $cleanup['orders']));
            $pdo->exec("DELETE al FROM audit_log al JOIN payment p ON p.payment_id = al.target_id WHERE al.target_type = 'payment' AND p.order_id IN ({$ordPh})");
            $pdo->exec("DELETE FROM delivery_attempt WHERE order_id IN ({$ordPh})");
            $pdo->exec("DELETE im FROM inventory_movement im JOIN inventory_reservation ir ON ir.reservation_id = im.reservation_id JOIN order_item oi ON oi.order_item_id = ir.order_item_id WHERE oi.order_id IN ({$ordPh})");
            $pdo->exec("DELETE ir FROM inventory_reservation ir JOIN order_item oi ON oi.order_item_id = ir.order_item_id WHERE oi.order_id IN ({$ordPh})");
            $pdo->exec("DELETE FROM payment WHERE order_id IN ({$ordPh})");
            $pdo->exec("DELETE FROM order_item WHERE order_id IN ({$ordPh})");
            $pdo->exec("DELETE FROM customer_order WHERE order_id IN ({$ordPh})");
        }
        if ($cleanup['products']) {
            $pPh = implode(',', array_map('intval', $cleanup['products']));
            $pdo->exec("DELETE FROM inventory WHERE business_product_id IN (SELECT business_product_id FROM business_product WHERE product_id IN ({$pPh}))");
            $pdo->exec("DELETE FROM business_product WHERE product_id IN ({$pPh})");
            $pdo->exec("DELETE FROM product WHERE product_id IN ({$pPh})");
        }
        if ($cleanup['attendance']) {
            $aPh = implode(',', array_map('intval', $cleanup['attendance']));
            $pdo->exec("DELETE FROM employee_attendance WHERE attendance_id IN ({$aPh})");
        }
        if ($cleanup['attendance_requests']) {
            $arPh = implode(',', array_map('intval', $cleanup['attendance_requests']));
            $pdo->exec("DELETE FROM employee_attendance_request WHERE request_id IN ({$arPh})");
        }
        if ($cleanup['users']) {
            $uPh = implode(',', array_map('intval', $cleanup['users']));
            $pdo->exec("DELETE FROM audit_log WHERE actor_user_id IN ({$uPh})");
        }
        if ($cleanup['employees']) {
            $ePh = implode(',', array_map('intval', $cleanup['employees']));
            $pdo->exec("DELETE FROM employee WHERE employee_id IN ({$ePh})");
        }
        if ($cleanup['customers']) {
            $cPh = implode(',', array_map('intval', $cleanup['customers']));
            $pdo->exec("DELETE FROM customer WHERE customer_id IN ({$cPh})");
        }
        if ($cleanup['users']) {
            $uPh = implode(',', array_map('intval', $cleanup['users']));
            $pdo->exec("DELETE FROM account_role WHERE user_account_id IN ({$uPh})");
            $pdo->exec("DELETE FROM user_account WHERE user_account_id IN ({$uPh})");
        }
        if ($cleanup['branches']) {
            $bPh = implode(',', array_map('intval', $cleanup['branches']));
            $pdo->exec("DELETE FROM branch WHERE branch_id IN ({$bPh})");
        }
    } catch (Throwable $cleanupEx) {
        fwrite(STDERR, "Cleanup warning: {$cleanupEx->getMessage()}\n");
    }
}

echo "====================================================================\n";
echo "SUMMARY: {$passed} passed, {$failed} failed\n";
echo "====================================================================\n";
exit($failed > 0 ? 1 : 0);
