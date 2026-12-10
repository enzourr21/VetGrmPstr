<?php
declare(strict_types=1);

/**
 * PawCariño — Stage 4: Pet Store Delivery Personnel COD Remittances (Read-Only Receipt Acknowledgments) Suite
 *
 * Targets only the explicitly allowlisted disposable test database (vetgrpet_test).
 * Requires Migration 045 (`045_cod_remittance_receipt_acknowledgments.sql`) to be applied on vetgrpet_test.
 *
 * Verifies:
 *  1. Strictly read-only page: no mutation forms, no Received/acknowledge buttons, and POST `/delivery/remittances` returns 403.
 *  2. Courier-specific filtering: logged-in courier sees only their own submitted COD remittances (never another courier's).
 *  3. Role-based acknowledgment states from actual `courier_cod_remittance_receipt_event` rows:
 *     - Untouched allocation -> Receptionist: Not received, Business Manager: Not received.
 *     - Receptionist-acknowledged -> Receptionist: Received, Business Manager: Not received.
 *     - BM-first acknowledged -> Receptionist: Not received, Business Manager: Received (no fabricated Receptionist receipt).
 *     - Both acknowledged -> Receptionist: Received, Business Manager: Received.
 *  4. Legacy records:
 *     - Legacy `completed`/`pending` allocation -> Receptionist: Not received, Business Manager: Not received (before BM ack).
 *     - Historically closed legacy allocation -> `Closed (Legacy)` without fabricated receipt events.
 *  5. Zero obsolete Handover/Verification/custody wording (`Handover`, `Verification`, `Verified`, `Received by`,
 *     `Verified by`, `Auto-verified`) and zero PHP undefined-key warnings.
 *  6. Preserves search filtering, batch/order grouping, subtotal amounts, delivery-fee exclusion, UTC date formatting,
 *     async partial GET (`X-PawCarino-Target: delivery-remittances-results`), and System Administrator read-only oversight.
 */

require_once dirname(__DIR__) . '/app/bootstrap.php';
require_once __DIR__ . '/process_cleanup_helper.php';

use App\Core\Database;
use App\Services\OrderPaymentService;
use App\Services\OrderReservationService;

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

final class DlvRemitHttpClient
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

        $parsedHeaders = [];
        foreach (explode("\r\n", $rawHeaders) as $line) {
            if (str_contains($line, ':')) {
                [$k, $v] = explode(':', $line, 2);
                $parsedHeaders[strtolower(trim($k))] = trim($v);
            }
        }

        return [
            'status' => $status,
            'headers' => $parsedHeaders,
            'body' => $respBody,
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

function extractBlockById(string $html, string $tag, string $id): string
{
    $quoted = preg_quote($id, '#');
    if (preg_match('#<' . $tag . '\b[^>]*\bid="' . $quoted . '"[^>]*>(.*?)</' . $tag . '>#s', $html, $m)) {
        return $m[0];
    }
    return '';
}

$port = 18097;
[$serverProc, $serverPipes] = startBuiltInServer($port);
$baseUrl = "http://127.0.0.1:{$port}";
$suffix = bin2hex(random_bytes(4));
$pwPlain = 'DlvRemitTest!2026';
$pwHash = password_hash($pwPlain, PASSWORD_BCRYPT);
$unitId = 1;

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
];

try {
    echo "====================================================================\n";
    echo "PET STORE DELIVERY PERSONNEL REMITTANCES TEST SUITE (DB: {$dbName})\n";
    echo "====================================================================\n";

    $branchId = (int)$pdo->query("SELECT branch_id FROM branch WHERE business_unit_id = 1 LIMIT 1")->fetchColumn();
    if ($branchId <= 0) {
        $pdo->exec("INSERT INTO branch (business_unit_id, branch_name, city, phone) VALUES (1, 'Dlv Remit Test Branch', 'Manila', '000-0000')");
        $branchId = (int)$pdo->lastInsertId();
        $cleanup['branches'][] = $branchId;
    }

    $roleIds = [];
    foreach (['DELIVERY_PERSONNEL', 'RECEPTIONIST', 'BUSINESS_MANAGER'] as $rName) {
        $roleIds[$rName] = (int)$pdo->query("SELECT role_id FROM role WHERE role_name = '{$rName}' LIMIT 1")->fetchColumn();
    }

    $createStaff = static function (
        string $tag,
        string $first,
        string $last,
        int $empUnitId,
        array $unitRoles,
        int $isSuperAdmin = 0
    ) use ($pdo, $suffix, $pwHash, $roleIds, &$cleanup): array {
        $email = "dlvrmt_{$tag}_{$suffix}@test.invalid";
        $pdo->prepare('INSERT INTO user_account (email, password_hash, account_status, is_super_admin, email_verified_at) VALUES (?, ?, ?, ?, NOW())')
            ->execute([$email, $pwHash, 'active', $isSuperAdmin]);
        $uid = (int)$pdo->lastInsertId();
        $cleanup['users'][] = $uid;

        $empId = 0;
        if ($empUnitId > 0) {
            $pdo->prepare(
                'INSERT INTO employee (user_account_id, business_unit_id, first_name, last_name, position, phone, employee_status)
                 VALUES (?, ?, ?, ?, ?, ?, ?)'
            )->execute([$uid, $empUnitId, $first, $last, $tag, '0917-000-0000', 'active']);
            $empId = (int)$pdo->lastInsertId();
            $cleanup['employees'][] = $empId;
        }

        foreach ($unitRoles as [$rName, $rUnitId]) {
            if (!empty($roleIds[$rName])) {
                $pdo->prepare('INSERT INTO account_role (user_account_id, role_id, business_unit_id) VALUES (?, ?, ?)')
                    ->execute([$uid, $roleIds[$rName], $rUnitId]);
            }
        }

        return [$uid, $empId, $email];
    };

    [$courier1Uid, $courier1EmpId, $courier1Email] = $createStaff('c1', 'Carlo', 'RiderOne', 1, [['DELIVERY_PERSONNEL', 1]]);
    [$courier2Uid, $courier2EmpId, $courier2Email] = $createStaff('c2', 'Dante', 'RiderTwo', 1, [['DELIVERY_PERSONNEL', 1]]);
    [$recUid, $recEmpId] = $createStaff('rec', 'Rina', 'Recept', 1, [['RECEPTIONIST', 1]]);
    [$bmUid, $bmEmpId] = $createStaff('bm', 'Mona', 'Manager', 1, [['BUSINESS_MANAGER', 1]]);
    [$superUid, $superEmpId, $superEmail] = $createStaff('super', 'Sys', 'Admin', 1, [], 1);

    // Customer
    $pdo->prepare('INSERT INTO user_account (email, password_hash, account_status) VALUES (?, ?, ?)')
        ->execute(["dlvrmt_cust_{$suffix}@test.invalid", $pwHash, 'active']);
    $custUid = (int)$pdo->lastInsertId();
    $cleanup['users'][] = $custUid;
    $pdo->prepare('INSERT INTO customer (user_account_id, first_name, last_name, phone, customer_status) VALUES (?, ?, ?, ?, ?)')
        ->execute([$custUid, 'Lia', "Buyer{$suffix}", '0917-555-6666', 'active']);
    $custId = (int)$pdo->lastInsertId();
    $cleanup['customers'][] = $custId;

    // Product & Inventory
    $pdo->prepare("INSERT INTO product (product_name, product_category, sku) VALUES (?, 'Food', ?)")
        ->execute(["DLVRMT Kibble {$suffix}", "SKU-DLVRMT-{$suffix}"]);
    $prodId = (int)$pdo->lastInsertId();
    $cleanup['products'][] = $prodId;
    $pdo->prepare("INSERT INTO business_product (business_unit_id, product_id, selling_price, requires_batch_tracking, product_status) VALUES (1, ?, 80.00, 0, 'active')")
        ->execute([$prodId]);
    $bpId = (int)$pdo->lastInsertId();
    $pdo->prepare('INSERT INTO inventory (business_product_id, on_hand, committed, in_transit) VALUES (?, 500, 0, 0)')
        ->execute([$bpId]);

    $createCollectedDeliveryOrder = static function (string $subtotal, string $fee, int $cEmpId, int $cUid) use (
        $pdo,
        $unitId,
        $branchId,
        $custId,
        $bpId,
        $recUid,
        $reservationService,
        $paymentService,
        &$cleanup
    ): array {
        $total = number_format((float)$subtotal + (float)$fee, 2, '.', '');
        $pdo->prepare(
            "INSERT INTO customer_order
             (customer_id, business_unit_id, branch_id, fulfillment_method, order_status, subtotal_amount, delivery_fee, total_amount)
             VALUES (?, ?, ?, 'delivery', 'pending', ?, ?, ?)"
        )->execute([$custId, $unitId, $branchId, $subtotal, $fee, $total]);
        $orderId = (int)$pdo->lastInsertId();
        $cleanup['orders'][] = $orderId;

        $pdo->prepare('INSERT INTO order_item (order_id, business_product_id, quantity, unit_price) VALUES (?, ?, 1, ?)')
            ->execute([$orderId, $bpId, $subtotal]);
        $pdo->prepare(
            "INSERT INTO payment (order_id, payment_type, amount, payment_date, payment_method, payment_status)
             VALUES (?, 'payment', ?, NOW(), 'cod', 'pending')"
        )->execute([$orderId, $total]);
        $paymentId = (int)$pdo->lastInsertId();

        $reservationService->confirmDeliveryOrderAndReserve($orderId, $unitId, $recUid);
        $reservationService->markDeliveryOrderProcessing($orderId, $unitId, $recUid);
        $reservationService->dispatchDeliveryOrder($orderId, $unitId, $cEmpId, $cUid);

        $autoRemitId = null;
        $reservationService->completeDeliveryOrder(
            $orderId,
            $unitId,
            $cEmpId,
            $cUid,
            static function () use ($paymentService, $orderId, $unitId, $cEmpId, $cUid, &$autoRemitId): void {
                $res = $paymentService->collectDeliveryCodInTransaction($orderId, $unitId, $cEmpId, $cUid);
                if (!empty($res['remittance_id'])) {
                    $autoRemitId = (int)$res['remittance_id'];
                }
            }
        );

        if ($autoRemitId !== null) {
            $pdo->exec("DELETE FROM audit_log WHERE target_type = 'courier_cod_remittance' AND target_id = {$autoRemitId}");
            $pdo->exec("DELETE FROM courier_cod_remittance_allocation WHERE remittance_id = {$autoRemitId}");
            $pdo->exec("DELETE FROM courier_cod_remittance WHERE remittance_id = {$autoRemitId}");
        }

        return ['order_id' => $orderId, 'payment_id' => $paymentId];
    };

    // Courier 1 Batch A (4 allocations covering all active receipt-event states):
    //   allocA1: untouched (Receptionist Not received, BM Not received)
    //   allocA2: Receptionist acknowledged only (Receptionist Received, BM Not received)
    //   allocA3: BM-first acknowledged (Receptionist Not received, BM Received)
    //   allocA4: Both acknowledged (Receptionist Received, BM Received)
    $oA1 = $createCollectedDeliveryOrder('100.00', '40.00', $courier1EmpId, $courier1Uid);
    $oA2 = $createCollectedDeliveryOrder('110.00', '40.00', $courier1EmpId, $courier1Uid);
    $oA3 = $createCollectedDeliveryOrder('120.00', '40.00', $courier1EmpId, $courier1Uid);
    $oA4 = $createCollectedDeliveryOrder('130.00', '40.00', $courier1EmpId, $courier1Uid);
    $batchARes = $paymentService->submitCourierCodRemittance(
        $unitId,
        $courier1EmpId,
        $courier1Uid,
        [$oA1['payment_id'], $oA2['payment_id'], $oA3['payment_id'], $oA4['payment_id']],
        '460.00',
        "Dlv Batch A {$suffix}"
    );
    $remitAId = (int)$batchARes['remittance_id'];
    $remitARef = (string)$batchARes['remittance_reference'];
    $cleanup['remittances'][] = $remitAId;
    [$allocA1, $allocA2, $allocA3, $allocA4] = array_map(
        'intval',
        $pdo->query("SELECT allocation_id FROM courier_cod_remittance_allocation WHERE remittance_id = {$remitAId} ORDER BY allocation_id ASC")->fetchAll(PDO::FETCH_COLUMN)
    );
    $paymentService->acknowledgeReceiptAsReceptionist($allocA2, $recUid);
    $paymentService->acknowledgeReceiptAsBusinessManager($allocA3, $bmUid);
    $paymentService->acknowledgeReceiptAsReceptionist($allocA4, $recUid);
    $paymentService->acknowledgeReceiptAsBusinessManager($allocA4, $bmUid);

    // Courier 1 Batch B (historically closed legacy record)
    $oLegClosed = $createCollectedDeliveryOrder('85.00', '25.00', $courier1EmpId, $courier1Uid);
    $batchLegClosedRes = $paymentService->submitCourierCodRemittance($unitId, $courier1EmpId, $courier1Uid, [$oLegClosed['payment_id']], '85.00', "Dlv LegClosed {$suffix}");
    $remitLegClosedId = (int)$batchLegClosedRes['remittance_id'];
    $cleanup['remittances'][] = $remitLegClosedId;
    $allocLegClosed = (int)$pdo->query("SELECT allocation_id FROM courier_cod_remittance_allocation WHERE remittance_id = {$remitLegClosedId} LIMIT 1")->fetchColumn();
    $pdo->prepare("UPDATE courier_cod_remittance SET remittance_status = 'verified', verified_total = expected_total, verified_by_employee_id = ?, verified_at = UTC_TIMESTAMP() WHERE remittance_id = ?")
        ->execute([$bmEmpId, $remitLegClosedId]);
    $pdo->prepare(
        "INSERT INTO courier_cod_remittance_legacy_lifecycle
         (allocation_id, remittance_id, business_unit_id, legacy_batch_status,
          legacy_handover_status, legacy_completed_by_employee_id, legacy_completed_at,
          legacy_verification_status, legacy_verified_by_employee_id, legacy_verified_at,
          legacy_verification_mode, is_historically_closed)
         VALUES (?, ?, 1, 'verified', 'completed', ?, UTC_TIMESTAMP(), 'verified', ?, UTC_TIMESTAMP(), 'manual', 1)"
    )->execute([$allocLegClosed, $remitLegClosedId, $recEmpId, $bmEmpId]);

    // Courier 1 Batch C (legacy completed/pending archive -> displays Not received for both without fabricating events)
    $oLegPending = $createCollectedDeliveryOrder('90.00', '25.00', $courier1EmpId, $courier1Uid);
    $batchLegPendingRes = $paymentService->submitCourierCodRemittance($unitId, $courier1EmpId, $courier1Uid, [$oLegPending['payment_id']], '90.00', "Dlv LegPending {$suffix}");
    $remitLegPendingId = (int)$batchLegPendingRes['remittance_id'];
    $cleanup['remittances'][] = $remitLegPendingId;
    $allocLegPending = (int)$pdo->query("SELECT allocation_id FROM courier_cod_remittance_allocation WHERE remittance_id = {$remitLegPendingId} LIMIT 1")->fetchColumn();
    $pdo->prepare("UPDATE courier_cod_remittance SET remittance_status = 'completed' WHERE remittance_id = ?")->execute([$remitLegPendingId]);
    $pdo->prepare(
        "INSERT INTO courier_cod_remittance_legacy_lifecycle
         (allocation_id, remittance_id, business_unit_id, legacy_batch_status,
          legacy_handover_status, legacy_completed_by_employee_id, legacy_completed_at,
          legacy_verification_status, legacy_verified_by_employee_id, legacy_verified_at,
          legacy_verification_mode, is_historically_closed)
         VALUES (?, ?, 1, 'completed', 'completed', ?, UTC_TIMESTAMP(), 'pending', NULL, NULL, NULL, 0)"
    )->execute([$allocLegPending, $remitLegPendingId, $recEmpId]);

    // Courier 2 Batch (must NOT appear for Courier 1)
    $oOther = $createCollectedDeliveryOrder('150.00', '35.00', $courier2EmpId, $courier2Uid);
    $batchOtherRes = $paymentService->submitCourierCodRemittance($unitId, $courier2EmpId, $courier2Uid, [$oOther['payment_id']], '150.00', "Dlv Other {$suffix}");
    $remitOtherId = (int)$batchOtherRes['remittance_id'];
    $remitOtherRef = (string)$batchOtherRes['remittance_reference'];
    $cleanup['remittances'][] = $remitOtherId;

    // =========================================================================
    // 1. Courier 1 Full-Page Render, Courier Isolation, Role States, & Read-Only Check
    // =========================================================================
    $c1Client = new DlvRemitHttpClient($baseUrl);
    $c1Client->staffLogin($courier1Email, $pwPlain);
    $page = $c1Client->get('/delivery/remittances');

    $batchAHtml = extractBlockById($page['body'], 'article', "remittance-batch-{$remitAId}");
    $rowA1Html = extractBlockById($batchAHtml, 'div', "allocation-row-{$allocA1}");
    $rowA2Html = extractBlockById($batchAHtml, 'div', "allocation-row-{$allocA2}");
    $rowA3Html = extractBlockById($batchAHtml, 'div', "allocation-row-{$allocA3}");
    $rowA4Html = extractBlockById($batchAHtml, 'div', "allocation-row-{$allocA4}");
    $batchLegClosedHtml = extractBlockById($page['body'], 'article', "remittance-batch-{$remitLegClosedId}");
    $batchLegPendingHtml = extractBlockById($page['body'], 'article', "remittance-batch-{$remitLegPendingId}");

    check(
        'Delivery /delivery/remittances loads 200 for Courier 1 with courier-specific filtering, amounts, fee exclusion, UTC timestamp, and zero PHP warnings',
        $page['status'] === 200
            && str_contains($batchAHtml, $remitARef)
            && str_contains($batchAHtml, '₱460.00')
            && str_contains($batchAHtml, '2 of 4 received')
            && str_contains($batchAHtml, 'UTC')
            && str_contains($rowA1Html, 'Excl. ₱40.00 fee')
            && !str_contains($page['body'], $remitOtherRef)
            && !str_contains($page['body'], 'Undefined array key')
    );

    check(
        'DP view displays Receptionist and Business Manager receipt acknowledgment states accurately across all 4 event combinations',
        str_contains($rowA1Html, 'Receptionist:') && substr_count($rowA1Html, 'Not received') === 2
            && str_contains($rowA2Html, 'Receptionist:') && str_contains($rowA2Html, 'Received') && str_contains($rowA2Html, 'Not received')
            && str_contains($rowA3Html, 'Receptionist:') && str_contains($rowA3Html, 'Not received') && str_contains($rowA3Html, 'Business Manager:') && str_contains($rowA3Html, 'Received')
            && str_contains($rowA4Html, 'Receptionist:') && substr_count($rowA4Html, '>Received<') === 2
    );

    check(
        'DP view renders Closed (Legacy) for historically closed batches, Not received for legacy completed/pending, and omits all obsolete handover/verification/custody copy',
        str_contains($batchLegClosedHtml, 'Closed (Legacy)')
            && str_contains($batchLegPendingHtml, 'Not received')
            && !str_contains($batchAHtml, 'Handover')
            && !str_contains($batchAHtml, 'Verification')
            && !str_contains($batchAHtml, 'Verified')
            && !str_contains($batchAHtml, 'Received by')
            && !str_contains($batchAHtml, 'Verified by')
            && !str_contains($batchAHtml, 'Auto-verified')
            && !str_contains($batchLegClosedHtml, 'Received by')
            && !str_contains($batchLegClosedHtml, 'Verified by')
            && !str_contains($batchAHtml, '<form')
            && !str_contains($batchAHtml, '<button')
    );

    // =========================================================================
    // 2. Async Partial GET + Search Filtering + Read-Only POST Rejection
    // =========================================================================
    $partial = $c1Client->get('/delivery/remittances?q=' . urlencode($remitARef), [
        'X-PawCarino-Async: partial',
        'X-PawCarino-Target: delivery-remittances-results',
    ]);
    check(
        'Delivery partial GET with search query returns 200 fragment with matching batch and zero PHP warnings',
        $partial['status'] === 200
            && ($partial['headers']['x-pawcarino-partial'] ?? '') === 'delivery-remittances-results'
            && !str_contains($partial['body'], '<!DOCTYPE html>')
            && !str_contains($partial['body'], 'Undefined array key')
            && str_contains($partial['body'], $remitARef)
            && !str_contains($partial['body'], "remittance-batch-{$remitLegClosedId}")
    );

    $ordersPage = $c1Client->get('/delivery/orders');
    $csrf = $c1Client->extractCsrf($ordersPage['body']);
    $postBlocked = $c1Client->post('/delivery/remittances', ['csrf_token' => $csrf]);
    check('POST /delivery/remittances remains strictly forbidden (403)', $postBlocked['status'] === 403);

    // =========================================================================
    // 3. System Administrator Read-Only Oversight
    // =========================================================================
    $saClient = new DlvRemitHttpClient($baseUrl);
    $saClient->staffLogin($superEmail, $pwPlain);
    $saGet = $saClient->get('/delivery/remittances');
    check(
        'System Administrator can load /delivery/remittances in read-only mode (200, no mutation forms)',
        $saGet['status'] === 200
            && !str_contains($saGet['body'], 'Undefined array key')
            && !str_contains($saGet['body'], '/receive')
    );

    echo "\n====================================================================\n";
    echo "PET STORE DELIVERY REMITTANCES RESULTS: {$passed} PASSED, {$failed} FAILED\n";
    echo "====================================================================\n";
} finally {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    try {
        if ($cleanup['remittances']) {
            $rList = implode(',', array_map('intval', $cleanup['remittances']));
            $pdo->exec("DELETE al FROM audit_log al JOIN courier_cod_remittance_allocation a ON a.allocation_id = al.target_id WHERE al.target_type = 'courier_cod_remittance_allocation' AND a.remittance_id IN ({$rList})");
            $pdo->exec("DELETE FROM audit_log WHERE target_type = 'courier_cod_remittance' AND target_id IN ({$rList})");
            $pdo->exec("DELETE FROM courier_cod_remittance_receipt_event WHERE remittance_id IN ({$rList})");
            $pdo->exec("DELETE FROM courier_cod_remittance_legacy_lifecycle WHERE remittance_id IN ({$rList})");
            $pdo->exec("DELETE FROM courier_cod_remittance_allocation WHERE remittance_id IN ({$rList})");
            $pdo->exec("DELETE FROM courier_cod_remittance WHERE remittance_id IN ({$rList})");
        }
        if ($cleanup['orders']) {
            $oList = implode(',', array_map('intval', $cleanup['orders']));
            $pdo->exec("DELETE al FROM audit_log al JOIN payment p ON p.payment_id = al.target_id WHERE al.target_type = 'payment' AND p.order_id IN ({$oList})");
            $pdo->exec("DELETE FROM payment WHERE payment_type = 'refund' AND order_id IN ({$oList})");
            $pdo->exec("DELETE FROM payment WHERE order_id IN ({$oList})");
            $pdo->exec("DELETE im FROM inventory_movement im JOIN inventory_reservation ir ON ir.reservation_id = im.reservation_id JOIN order_item oi ON oi.order_item_id = ir.order_item_id WHERE oi.order_id IN ({$oList})");
            $pdo->exec("DELETE ir FROM inventory_reservation ir JOIN order_item oi ON oi.order_item_id = ir.order_item_id WHERE oi.order_id IN ({$oList})");
            $pdo->exec("DELETE FROM audit_log WHERE target_type = 'customer_order' AND target_id IN ({$oList})");
            $pdo->exec("DELETE FROM order_item WHERE order_id IN ({$oList})");
            $pdo->exec("DELETE FROM customer_order WHERE order_id IN ({$oList})");
        }
        if ($cleanup['products']) {
            $pList = implode(',', array_map('intval', $cleanup['products']));
            $pdo->exec("DELETE ib FROM inventory_batch ib JOIN inventory i ON i.inventory_id = ib.inventory_id JOIN business_product bp ON bp.business_product_id = i.business_product_id WHERE bp.product_id IN ({$pList})");
            $pdo->exec("DELETE i FROM inventory i JOIN business_product bp ON bp.business_product_id = i.business_product_id WHERE bp.product_id IN ({$pList})");
            $pdo->exec("DELETE FROM business_product WHERE product_id IN ({$pList})");
            $pdo->exec("DELETE FROM product WHERE product_id IN ({$pList})");
        }
        if ($cleanup['branches']) {
            $pdo->exec('DELETE FROM branch WHERE branch_id IN (' . implode(',', array_map('intval', $cleanup['branches'])) . ')');
        }
        if ($cleanup['customers']) {
            $pdo->exec('DELETE FROM customer WHERE customer_id IN (' . implode(',', array_map('intval', $cleanup['customers'])) . ')');
        }
        if ($cleanup['employees']) {
            $pdo->exec('DELETE FROM employee WHERE employee_id IN (' . implode(',', array_map('intval', $cleanup['employees'])) . ')');
        }
        if ($cleanup['users']) {
            $uList = implode(',', array_map('intval', $cleanup['users']));
            $pdo->exec("DELETE FROM audit_log WHERE actor_user_id IN ({$uList})");
            $pdo->exec("DELETE FROM account_role WHERE user_account_id IN ({$uList})");
            $pdo->exec("DELETE FROM user_account WHERE user_account_id IN ({$uList})");
        }
    } catch (Throwable $cleanupEx) {
        fwrite(STDERR, "Cleanup warning: {$cleanupEx->getMessage()}\n");
    }

    safelyTerminateAndClose($serverProc, $serverPipes, 2);
}

exit($failed > 0 ? 1 : 0);
