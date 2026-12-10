<?php
declare(strict_types=1);

/**
 * PawCariño — Stage 3: Pet Store Business Manager COD Remittances (Receipt Acknowledgment) Regression Suite
 *
 * Targets only the explicitly allowlisted disposable test database (vetgrpet_test).
 * Requires Migration 045 (`045_cod_remittance_receipt_acknowledgments.sql`) to be applied on vetgrpet_test.
 *
 * Verifies:
 *  1. Navigation & Page:
 *     - `/manager/remittances` uses the shared `OrderPaymentService::fetchRemittanceBatches()` read model.
 *     - Displays Receptionist acknowledgment (`Received` / `Not received`), Business Manager Receipt Status
 *       (`Not received` / `Received` / `Closed (Legacy)`), and ONE green `Received` button posting to
 *       `/manager/remittances/allocations/{id}/receive` (or `/manager/units/1/remittances/allocations/{id}/receive`).
 *     - No separate Handover Status, Verification Status, Collect & Verify, Verify Handover, batch Process Remaining,
 *       or cash-holder (`Received by` / `Verified by`) copy.
 *     - `/manager/orders` remains read-only with no remittance mutations.
 *  2. Receptionist-first then Business Manager acknowledgment:
 *     - Receptionist column shows `Received`, BM clicks `Received` -> records `business_manager` receipt event
 *       (employee + user + UTC timestamp), preserves Receptionist event, keeps partial batch `'submitted'`.
 *  3. Business Manager-first acknowledgment (zero automatic acknowledgment):
 *     - BM clicks `Received` when Receptionist has NOT acknowledged -> records `business_manager` receipt event,
 *       creates ZERO `receptionist` receipt events, keeps Receptionist column `Not received`, transitions batch
 *       to `'received'` with legacy `verified_*` columns NULL, and blocks subsequent Receptionist acknowledgment (409).
 *  4. Legacy completed/pending & historically closed records:
 *     - Legacy `completed`/`pending` allocation shows Receptionist `Not received` (no fabricated event) and allows BM `Received`.
 *     - Historically closed legacy allocation shows `Closed (Legacy)` + `Read-only`, hides `Received` button, rejects POST (409).
 *  5. Duplicate acknowledgment rejection (409 conflict / PRG flash, exactly 1 BM event).
 *  6. Authorization & System Admin scoping:
 *     - Unauthorized roles, cross-unit staff, inactive accounts/employees, and `/manager/units/2/remittances` -> 403.
 *     - Global System Administrator without active employee record -> 200 read-only oversight, 403 POST.
 *     - Global System Administrator with active employee record -> operational via `/manager/units/1/remittances/allocations/{id}/receive`.
 *  7. Strict self-receipt blocking across ALL source identities + linked `user_account_id` + System Admin:
 *     - Batch courier, payment collector, delivery assignee, linked user_account_id, and System Admin courier
 *       all see `Self-receipt blocked` (no `Received` button) and receive 403 on direct POST with 0 events,
 *       while an unrelated Business Manager still sees the green `Received` button.
 *  8. Retired routes (`/collect`, `/verify`, `/process`) return 404.
 *  9. Customer order status, payment status, COD collection metadata, and allocation amounts remain untouched.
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

final class BmRemitHttpClient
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
    if (preg_match('#<(section|tr)\b[^>]*\bid="' . $quoted . '"[^>]*>(.*?)</\1>#s', $html, $m)) {
        return $m[0];
    }
    return '';
}

$port = 18095;
[$serverProc, $serverPipes] = startBuiltInServer($port);
$baseUrl = "http://127.0.0.1:{$port}";
$suffix = bin2hex(random_bytes(4));
$pwPlain = 'BmRemitTest!2026';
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
    echo "PET STORE BUSINESS MANAGER REMITTANCES TEST SUITE (DB: {$dbName})\n";
    echo "====================================================================\n";

    $branchId = (int)$pdo->query("SELECT branch_id FROM branch WHERE business_unit_id = 1 LIMIT 1")->fetchColumn();
    if ($branchId <= 0) {
        $pdo->exec("INSERT INTO branch (business_unit_id, branch_name, city, phone) VALUES (1, 'BM Remit Test Branch', 'Manila', '000-0000')");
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
        string $empStatus = 'active',
        string $accStatus = 'active',
        int $isSuperAdmin = 0
    ) use ($pdo, $suffix, $pwHash, $roleIds, &$cleanup): array {
        $email = "bmrmt_{$tag}_{$suffix}@test.invalid";
        $pdo->prepare('INSERT INTO user_account (email, password_hash, account_status, is_super_admin, email_verified_at) VALUES (?, ?, ?, ?, NOW())')
            ->execute([$email, $pwHash, $accStatus, $isSuperAdmin]);
        $uid = (int)$pdo->lastInsertId();
        $cleanup['users'][] = $uid;

        $empId = 0;
        if ($empUnitId > 0) {
            $pdo->prepare(
                'INSERT INTO employee (user_account_id, business_unit_id, first_name, last_name, position, phone, employee_status)
                 VALUES (?, ?, ?, ?, ?, ?, ?)'
            )->execute([$uid, $empUnitId, $first, $last, $tag, '0917-000-0000', $empStatus]);
            $empId = (int)$pdo->lastInsertId();
            $cleanup['employees'][] = $empId;
        }

        foreach ($unitRoles as [$rName, $rUnitId]) {
            if (empty($roleIds[$rName])) {
                continue;
            }
            $pdo->prepare('INSERT INTO account_role (user_account_id, role_id, business_unit_id) VALUES (?, ?, ?)')
                ->execute([$uid, $roleIds[$rName], $rUnitId]);
        }

        return [$uid, $empId, $email];
    };

    [$bm1Uid, $bm1EmpId, $bm1Email] = $createStaff('bm1', 'Beth', 'ManagerOne', 1, [['BUSINESS_MANAGER', 1]]);
    [$bm2Uid, $bm2EmpId, $bm2Email] = $createStaff('bm2', 'Ben', 'ManagerTwo', 1, [['BUSINESS_MANAGER', 1]]);
    [$recUid, $recEmpId, $recEmail] = $createStaff('rec', 'Rita', 'Recept', 1, [['RECEPTIONIST', 1]]);
    [$courierUid, $courierEmpId, $courierEmail] = $createStaff('courier', 'Carl', 'Courier', 1, [['DELIVERY_PERSONNEL', 1]]);
    [$dualBmUid, $dualBmEmpId, $dualBmEmail] = $createStaff('dual_bm', 'Dana', 'DualCourierBm', 1, [['DELIVERY_PERSONNEL', 1], ['BUSINESS_MANAGER', 1]]);
    [$vetOnlyUid, , $vetOnlyEmail] = $createStaff('vetonly', 'Vera', 'VetOnly', 2, [['BUSINESS_MANAGER', 2]]);
    [$vetBmUid, , $vetBmEmail] = $createStaff('vetbm', 'Vic', 'VetMgr', 2, [['BUSINESS_MANAGER', 2], ['BUSINESS_MANAGER', 1]]);
    [$inactEmpUid, , $inactEmpEmail] = $createStaff('inactemp', 'Ivy', 'InactEmp', 1, [['BUSINESS_MANAGER', 1]], 'inactive', 'active');
    [$inactAccUid, , $inactAccEmail] = $createStaff('inactacc', 'Ike', 'InactAcc', 1, [['BUSINESS_MANAGER', 1]], 'active', 'inactive');
    [$superNoEmpUid, , $superNoEmpEmail] = $createStaff('super_noemp', 'Sal', 'SuperNoEmp', 0, [], 'active', 'active', 1);
    [$superWithEmpUid, $superWithEmpId, $superWithEmpEmail] = $createStaff('super_emp', 'Sam', 'SuperEmp', 1, [], 'active', 'active', 1);

    // Second employee record (unit 2) linked to $dualBmUid for linked user_account_id self-receipt test
    $pdo->prepare(
        'INSERT INTO employee (user_account_id, business_unit_id, first_name, last_name, position, phone, employee_status)
         VALUES (?, 2, ?, ?, ?, ?, ?)'
    )->execute([$dualBmUid, 'Dana', 'DualAlt', 'dual_bm_alt', '0917-000-0002', 'active']);
    $dualBmAltEmpId = (int)$pdo->lastInsertId();
    $cleanup['employees'][] = $dualBmAltEmpId;

    // Customer
    $pdo->prepare('INSERT INTO user_account (email, password_hash, account_status) VALUES (?, ?, ?)')
        ->execute(["bmrmt_cust_{$suffix}@test.invalid", $pwHash, 'active']);
    $custUid = (int)$pdo->lastInsertId();
    $cleanup['users'][] = $custUid;
    $pdo->prepare('INSERT INTO customer (user_account_id, first_name, last_name, phone, customer_status) VALUES (?, ?, ?, ?, ?)')
        ->execute([$custUid, 'Mia', "Customer{$suffix}", '0917-444-5555', 'active']);
    $custId = (int)$pdo->lastInsertId();
    $cleanup['customers'][] = $custId;

    // Product & Inventory
    $pdo->prepare("INSERT INTO product (product_name, product_category, sku) VALUES (?, 'Food', ?)")
        ->execute(["BMRMT Kibble {$suffix}", "SKU-BMRMT-{$suffix}"]);
    $prodId = (int)$pdo->lastInsertId();
    $cleanup['products'][] = $prodId;
    $pdo->prepare("INSERT INTO business_product (business_unit_id, product_id, selling_price, requires_batch_tracking, product_status) VALUES (1, ?, 70.00, 0, 'active')")
        ->execute([$prodId]);
    $bpId = (int)$pdo->lastInsertId();
    $pdo->prepare('INSERT INTO inventory (business_product_id, on_hand, committed, in_transit) VALUES (?, 500, 0, 0)')
        ->execute([$bpId]);

    $createCollectedDeliveryOrder = static function (string $subtotal, string $fee, int $forCourierEmpId, int $forCourierUid) use (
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
        $reservationService->dispatchDeliveryOrder($orderId, $unitId, $forCourierEmpId, $forCourierUid);

        $autoRemitId = null;
        $reservationService->completeDeliveryOrder(
            $orderId,
            $unitId,
            $forCourierEmpId,
            $forCourierUid,
            static function () use ($paymentService, $orderId, $unitId, $forCourierEmpId, $forCourierUid, &$autoRemitId): void {
                $res = $paymentService->collectDeliveryCodInTransaction($orderId, $unitId, $forCourierEmpId, $forCourierUid);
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

    // Batch 1 (2 allocations):
    //   alloc1a: Receptionist Not received -> BM acknowledges first (BM-first, zero Receptionist auto-ack)
    //   alloc1b: Receptionist Received -> BM acknowledges afterward (Receptionist-first)
    $o1a = $createCollectedDeliveryOrder('110.00', '45.00', $courierEmpId, $courierUid);
    $o1b = $createCollectedDeliveryOrder('140.00', '45.00', $courierEmpId, $courierUid);
    $batch1Res = $paymentService->submitCourierCodRemittance($unitId, $courierEmpId, $courierUid, [$o1a['payment_id'], $o1b['payment_id']], '250.00', "BM Batch 1 {$suffix}");
    $remit1Id = (int)$batch1Res['remittance_id'];
    $remit1Ref = (string)$batch1Res['remittance_reference'];
    $cleanup['remittances'][] = $remit1Id;
    [$alloc1a, $alloc1b] = array_map('intval', $pdo->query("SELECT allocation_id FROM courier_cod_remittance_allocation WHERE remittance_id = {$remit1Id} ORDER BY allocation_id ASC")->fetchAll(PDO::FETCH_COLUMN));
    $paymentService->acknowledgeReceiptAsReceptionist($alloc1b, $recUid);

    // Batch 2 (1 allocation for System Admin operational test via /manager/units/1/remittances/allocations/{id}/receive)
    $o2a = $createCollectedDeliveryOrder('120.00', '40.00', $courierEmpId, $courierUid);
    $batch2Res = $paymentService->submitCourierCodRemittance($unitId, $courierEmpId, $courierUid, [$o2a['payment_id']], '120.00', "BM Batch 2 SA {$suffix}");
    $remit2Id = (int)$batch2Res['remittance_id'];
    $cleanup['remittances'][] = $remit2Id;
    $alloc2a = (int)$pdo->query("SELECT allocation_id FROM courier_cod_remittance_allocation WHERE remittance_id = {$remit2Id} LIMIT 1")->fetchColumn();

    // Batch 3 (legacy completed/pending archive -> Receptionist displays Not received, BM can still acknowledge)
    $oLegPending = $createCollectedDeliveryOrder('85.00', '25.00', $courierEmpId, $courierUid);
    $batchLegPendingRes = $paymentService->submitCourierCodRemittance($unitId, $courierEmpId, $courierUid, [$oLegPending['payment_id']], '85.00', "BM LegPending {$suffix}");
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

    // Batch 4 (historically closed legacy record -> read-only, no Received button, 409 on POST)
    $oLegClosed = $createCollectedDeliveryOrder('75.00', '25.00', $courierEmpId, $courierUid);
    $batchLegClosedRes = $paymentService->submitCourierCodRemittance($unitId, $courierEmpId, $courierUid, [$oLegClosed['payment_id']], '75.00', "BM LegClosed {$suffix}");
    $remitLegClosedId = (int)$batchLegClosedRes['remittance_id'];
    $cleanup['remittances'][] = $remitLegClosedId;
    $allocLegClosed = (int)$pdo->query("SELECT allocation_id FROM courier_cod_remittance_allocation WHERE remittance_id = {$remitLegClosedId} LIMIT 1")->fetchColumn();
    $pdo->prepare("UPDATE courier_cod_remittance SET remittance_status = 'verified', verified_total = expected_total, verified_by_employee_id = ?, verified_at = UTC_TIMESTAMP() WHERE remittance_id = ?")
        ->execute([$bm2EmpId, $remitLegClosedId]);
    $pdo->prepare(
        "INSERT INTO courier_cod_remittance_legacy_lifecycle
         (allocation_id, remittance_id, business_unit_id, legacy_batch_status,
          legacy_handover_status, legacy_completed_by_employee_id, legacy_completed_at,
          legacy_verification_status, legacy_verified_by_employee_id, legacy_verified_at,
          legacy_verification_mode, is_historically_closed)
         VALUES (?, ?, 1, 'verified', 'completed', ?, UTC_TIMESTAMP(), 'verified', ?, UTC_TIMESTAMP(), 'manual', 1)"
    )->execute([$allocLegClosed, $remitLegClosedId, $recEmpId, $bm2EmpId]);

    // Self-receipt batches for $dualBmEmpId / $dualBmUid & System Admin $superWithEmpId:
    // Batch 5: batch courier ($dualBmEmpId)
    $oSelfCourier = $createCollectedDeliveryOrder('95.00', '25.00', $dualBmEmpId, $dualBmUid);
    $batchSelfCourierRes = $paymentService->submitCourierCodRemittance($unitId, $dualBmEmpId, $dualBmUid, [$oSelfCourier['payment_id']], '95.00', "BM SelfCourier {$suffix}");
    $remitSelfCourierId = (int)$batchSelfCourierRes['remittance_id'];
    $cleanup['remittances'][] = $remitSelfCourierId;
    $allocSelfCourier = (int)$pdo->query("SELECT allocation_id FROM courier_cod_remittance_allocation WHERE remittance_id = {$remitSelfCourierId} LIMIT 1")->fetchColumn();

    // Batch 6: payment collector ($dualBmEmpId, distinct from batch courier $courierEmpId)
    $oSelfCollector = $createCollectedDeliveryOrder('65.00', '20.00', $courierEmpId, $courierUid);
    $batchSelfCollectorRes = $paymentService->submitCourierCodRemittance($unitId, $courierEmpId, $courierUid, [$oSelfCollector['payment_id']], '65.00', "BM SelfCollector {$suffix}");
    $remitSelfCollectorId = (int)$batchSelfCollectorRes['remittance_id'];
    $cleanup['remittances'][] = $remitSelfCollectorId;
    $allocSelfCollector = (int)$pdo->query("SELECT allocation_id FROM courier_cod_remittance_allocation WHERE remittance_id = {$remitSelfCollectorId} LIMIT 1")->fetchColumn();
    $pdo->prepare('UPDATE payment SET collected_by_employee_id = ? WHERE payment_id = ?')->execute([$dualBmEmpId, $oSelfCollector['payment_id']]);

    // Batch 7: delivery assignee ($dualBmEmpId, distinct from courier & collector)
    $oSelfDelivery = $createCollectedDeliveryOrder('70.00', '20.00', $courierEmpId, $courierUid);
    $batchSelfDeliveryRes = $paymentService->submitCourierCodRemittance($unitId, $courierEmpId, $courierUid, [$oSelfDelivery['payment_id']], '70.00', "BM SelfDelivery {$suffix}");
    $remitSelfDeliveryId = (int)$batchSelfDeliveryRes['remittance_id'];
    $cleanup['remittances'][] = $remitSelfDeliveryId;
    $allocSelfDelivery = (int)$pdo->query("SELECT allocation_id FROM courier_cod_remittance_allocation WHERE remittance_id = {$remitSelfDeliveryId} LIMIT 1")->fetchColumn();
    $pdo->prepare('UPDATE customer_order SET delivery_employee_id = ? WHERE order_id = ?')->execute([$dualBmEmpId, $oSelfDelivery['order_id']]);

    // Batch 8: linked user_account_id ($dualBmAltEmpId in unit 2 linked to $dualBmUid)
    $oSelfLinkedUser = $createCollectedDeliveryOrder('72.00', '20.00', $courierEmpId, $courierUid);
    $batchSelfLinkedUserRes = $paymentService->submitCourierCodRemittance($unitId, $courierEmpId, $courierUid, [$oSelfLinkedUser['payment_id']], '72.00', "BM SelfLinkedUser {$suffix}");
    $remitSelfLinkedUserId = (int)$batchSelfLinkedUserRes['remittance_id'];
    $cleanup['remittances'][] = $remitSelfLinkedUserId;
    $allocSelfLinkedUser = (int)$pdo->query("SELECT allocation_id FROM courier_cod_remittance_allocation WHERE remittance_id = {$remitSelfLinkedUserId} LIMIT 1")->fetchColumn();
    $pdo->prepare('UPDATE customer_order SET delivery_employee_id = ? WHERE order_id = ?')->execute([$dualBmAltEmpId, $oSelfLinkedUser['order_id']]);

    // Batch 9: Global System Admin courier ($superWithEmpId)
    $oSelfSuper = $createCollectedDeliveryOrder('105.00', '30.00', $superWithEmpId, $superWithEmpUid);
    $batchSelfSuperRes = $paymentService->submitCourierCodRemittance($unitId, $superWithEmpId, $superWithEmpUid, [$oSelfSuper['payment_id']], '105.00', "BM SelfSuper {$suffix}");
    $remitSelfSuperId = (int)$batchSelfSuperRes['remittance_id'];
    $cleanup['remittances'][] = $remitSelfSuperId;
    $allocSelfSuper = (int)$pdo->query("SELECT allocation_id FROM courier_cod_remittance_allocation WHERE remittance_id = {$remitSelfSuperId} LIMIT 1")->fetchColumn();

    // =========================================================================
    // 1. Authorized Pet Store BM Page Load, Navigation, & Consistent Receipt UI
    // =========================================================================
    $bm1Client = new BmRemitHttpClient($baseUrl);
    $bm1Client->staffLogin($bm1Email, $pwPlain);

    $remitPage = $bm1Client->get('/manager/remittances');
    $bmCsrf = $bm1Client->extractCsrf($remitPage['body']);
    $batch1Html = extractElementById($remitPage['body'], "bm-remittance-batch-{$remit1Id}");
    $alloc1aHtml = extractElementById($remitPage['body'], "bm-allocation-row-{$alloc1a}");
    $alloc1bHtml = extractElementById($remitPage['body'], "bm-allocation-row-{$alloc1b}");
    $allocLegPendingHtml = extractElementById($remitPage['body'], "bm-allocation-row-{$allocLegPending}");
    $allocLegClosedHtml = extractElementById($remitPage['body'], "bm-allocation-row-{$allocLegClosed}");
    $bmOrdersPage = $bm1Client->get('/manager/orders');

    check(
        'Pet Store BM topbar links Remittances cleanly while Manager Orders remains read-only',
        $remitPage['status'] === 200
            && str_contains($remitPage['body'], 'href="/manager/remittances" class="is-current"')
            && !str_contains($remitPage['body'], 'Administrative Oversight Mode')
            && $bmOrdersPage['status'] === 200
            && !str_contains($bmOrdersPage['body'], '/manager/remittances/')
    );

    check(
        'BM Remittances shows Receptionist Received/Not received, single green Received button (/receive), and NO Handover/Verification/batch-process/custody wording',
        str_contains($batch1Html, $remit1Ref)
            && str_contains($batch1Html, 'Carl Courier')
            && str_contains($batch1Html, '₱250.00')
            && str_contains($batch1Html, '0 of 2 received')
            && str_contains($alloc1aHtml, "#ORD-{$o1a['order_id']}")
            && str_contains($alloc1aHtml, '₱110.00')
            && str_contains($alloc1aHtml, 'Excl. ₱45.00 fee')
            && str_contains($alloc1aHtml, 'Not received')
            && str_contains($alloc1aHtml, "/manager/remittances/allocations/{$alloc1a}/receive")
            && str_contains($alloc1aHtml, '<button type="submit" class="btn primary btn-sm">Received</button>')
            && str_contains($alloc1bHtml, "#ORD-{$o1b['order_id']}")
            && str_contains($alloc1bHtml, 'Received')
            && str_contains($alloc1bHtml, 'Not received')
            && str_contains($alloc1bHtml, "/manager/remittances/allocations/{$alloc1b}/receive")
            && !str_contains($batch1Html, 'Handover')
            && !str_contains($batch1Html, 'Verification')
            && !str_contains($batch1Html, 'Verified')
            && !str_contains($batch1Html, 'Collect &amp; Verify')
            && !str_contains($batch1Html, 'Received by')
            && !str_contains($remitPage['body'], '/process')
            && !str_contains($remitPage['body'], '/collect')
            && !str_contains($remitPage['body'], '/verify')
    );

    check(
        'Legacy completed/pending shows Receptionist Not received + BM Received button; historically closed shows Closed (Legacy) + Read-only without button',
        str_contains($allocLegPendingHtml, 'Not received')
            && str_contains($allocLegPendingHtml, "/manager/remittances/allocations/{$allocLegPending}/receive")
            && str_contains($allocLegClosedHtml, 'Closed (Legacy)')
            && str_contains($allocLegClosedHtml, 'Read-only')
            && !str_contains($allocLegClosedHtml, "/manager/remittances/allocations/{$allocLegClosed}/receive")
    );

    // =========================================================================
    // 2. Receptionist-First then BM Acknowledgment + BM-First (No Auto-Ack)
    // =========================================================================
    $post1b = $bm1Client->post("/manager/remittances/allocations/{$alloc1b}/receive", ['csrf_token' => $bmCsrf]);
    $events1b = $pdo->query("SELECT acknowledgment_role, acknowledged_by_employee_id, acknowledged_by_user_account_id FROM courier_cod_remittance_receipt_event WHERE allocation_id = {$alloc1b} ORDER BY receipt_event_id ASC")->fetchAll(PDO::FETCH_ASSOC);
    $batch1MidStatus = (string)$pdo->query("SELECT remittance_status FROM courier_cod_remittance WHERE remittance_id = {$remit1Id}")->fetchColumn();

    check(
        'BM acknowledgment after Receptionist records business_manager event, preserves receptionist event, and keeps partial batch submitted',
        $post1b['status'] === 302
            && count($events1b) === 2
            && $events1b[0]['acknowledgment_role'] === 'receptionist'
            && (int)$events1b[0]['acknowledged_by_employee_id'] === $recEmpId
            && $events1b[1]['acknowledgment_role'] === 'business_manager'
            && (int)$events1b[1]['acknowledged_by_employee_id'] === $bm1EmpId
            && (int)$events1b[1]['acknowledged_by_user_account_id'] === $bm1Uid
            && $batch1MidStatus === 'submitted'
    );

    // BM acknowledges alloc1a directly (Receptionist has NOT acknowledged) -> zero Receptionist auto-ack; batch reaches 'received'
    $post1a = $bm1Client->post("/manager/remittances/allocations/{$alloc1a}/receive", ['csrf_token' => $bmCsrf]);
    $events1a = $pdo->query("SELECT acknowledgment_role, acknowledged_by_employee_id FROM courier_cod_remittance_receipt_event WHERE allocation_id = {$alloc1a}")->fetchAll(PDO::FETCH_ASSOC);
    $batch1Final = $pdo->query("SELECT remittance_status, verified_total, verified_by_employee_id, verified_at FROM courier_cod_remittance WHERE remittance_id = {$remit1Id}")->fetch(PDO::FETCH_ASSOC);
    $afterBatch1Page = $bm1Client->get('/manager/remittances');
    $alloc1aAfterHtml = extractElementById($afterBatch1Page['body'], "bm-allocation-row-{$alloc1a}");

    // Subsequent Receptionist attempt on BM-first alloc1a must be rejected with ERR_CONFLICT
    $recAfterBmConflict = false;
    try {
        $paymentService->acknowledgeReceiptAsReceptionist($alloc1a, $recUid);
    } catch (RuntimeException $e) {
        $recAfterBmConflict = $e->getCode() === OrderPaymentService::ERR_CONFLICT;
    }

    check(
        'BM-first acknowledgment records only business_manager event (no Receptionist auto-ack), keeps Receptionist Not received, sets batch received with NULL verified_* columns, and blocks later Receptionist ack',
        $post1a['status'] === 302
            && count($events1a) === 1
            && $events1a[0]['acknowledgment_role'] === 'business_manager'
            && (int)$events1a[0]['acknowledged_by_employee_id'] === $bm1EmpId
            && $batch1Final['remittance_status'] === 'received'
            && $batch1Final['verified_total'] === null
            && $batch1Final['verified_by_employee_id'] === null
            && $batch1Final['verified_at'] === null
            && str_contains($alloc1aAfterHtml, 'Not received')
            && str_contains($alloc1aAfterHtml, 'Received')
            && !str_contains($alloc1aAfterHtml, "/manager/remittances/allocations/{$alloc1a}/receive")
            && $recAfterBmConflict
    );

    // Legacy completed/pending can be acknowledged by BM; historically closed rejects with 409
    $postLegPending = $bm1Client->post("/manager/remittances/allocations/{$allocLegPending}/receive", ['csrf_token' => $bmCsrf]);
    $legPendingEvents = $pdo->query("SELECT acknowledgment_role FROM courier_cod_remittance_receipt_event WHERE allocation_id = {$allocLegPending}")->fetchAll(PDO::FETCH_COLUMN);
    $postLegClosed = $bm1Client->post(
        "/manager/remittances/allocations/{$allocLegClosed}/receive",
        ['csrf_token' => $bmCsrf],
        ['X-PawCarino-Async: json', 'Accept: application/json']
    );
    $legClosedEvents = (int)$pdo->query("SELECT COUNT(*) FROM courier_cod_remittance_receipt_event WHERE allocation_id = {$allocLegClosed}")->fetchColumn();

    check(
        'BM can acknowledge legacy completed/pending allocation (without fabricating Receptionist event) while historically closed returns 409 with 0 events',
        $postLegPending['status'] === 302
            && $legPendingEvents === ['business_manager']
            && $postLegClosed['status'] === 409
            && ($postLegClosed['json']['code'] ?? '') === 'conflict'
            && $legClosedEvents === 0
    );

    // Duplicate BM acknowledgment rejected (409 conflict in async JSON, 1 BM event remains)
    $dupBmPost = $bm1Client->post(
        "/manager/remittances/allocations/{$alloc1a}/receive",
        ['csrf_token' => $bmCsrf],
        ['X-PawCarino-Async: json', 'Accept: application/json']
    );
    $bmEventCount1a = (int)$pdo->query("SELECT COUNT(*) FROM courier_cod_remittance_receipt_event WHERE allocation_id = {$alloc1a} AND acknowledgment_role = 'business_manager'")->fetchColumn();
    check(
        'Duplicate BM receipt POST returns 409 conflict and leaves exactly one business_manager event',
        $dupBmPost['status'] === 409 && ($dupBmPost['json']['code'] ?? '') === 'conflict' && $bmEventCount1a === 1
    );

    // =========================================================================
    // 3. Authorization, Cross-Unit Isolation, & System Admin Scoping
    // =========================================================================
    foreach ([
        'Pet Store Receptionist only' => [$recEmail, '/petstore/receptionist/overview', true],
        'Delivery Personnel only' => [$courierEmail, '/delivery/orders', true],
        'Vet Clinic BM (unit 2 only)' => [$vetOnlyEmail, '/manager', true],
        'Cross-unit Vet Clinic BM (with unit-1 BM role but unit-2 employee)' => [$vetBmEmail, '/manager/units/2', true],
        'Inactive Pet Store BM employee' => [$inactEmpEmail, null, false],
        'Inactive Pet Store BM account' => [$inactAccEmail, null, false],
    ] as $label => [$uEmail, $navUrl, $canLogin]) {
        $c = new BmRemitHttpClient($baseUrl);
        $c->staffLogin($uEmail, $pwPlain);
        $navHasBmRemit = false;
        if ($navUrl !== null) {
            $own = $c->get($navUrl);
            $navHasBmRemit = str_contains($own['body'], 'href="/manager/remittances"');
        }
        $home = $c->get('/');
        $csrfAttempt = preg_match('/name="csrf_token"\s+value="([^"]+)"/', $home['body'], $cm)
            ? $cm[1]
            : $c->extractCsrf($c->get('/staff/login')['body']);
        $g = $c->get('/manager/remittances');
        $p = $c->post("/manager/remittances/allocations/{$alloc2a}/receive", ['csrf_token' => $csrfAttempt]);

        $blockedOk = $canLogin
            ? ($g['status'] === 403 && $p['status'] === 403 && !$navHasBmRemit)
            : (str_contains($g['location'], '/login') && str_contains($p['location'], '/login'));
        check("Unauthorized actor ({$label}) blocked from BM Remittances GET/POST and nav", $blockedOk);
    }

    $vetClient = new BmRemitHttpClient($baseUrl);
    $vetClient->staffLogin($vetBmEmail, $pwPlain);
    check(
        'Cross-unit request (/manager/units/2/remittances) rejected with 403',
        $vetClient->get('/manager/units/2/remittances')['status'] === 403
    );

    // Mid-session deactivated BM gets 403 on GET & POST
    $midBmClient = new BmRemitHttpClient($baseUrl);
    $midBmClient->staffLogin($bm2Email, $pwPlain);
    $midBmCsrf = $midBmClient->extractCsrf($midBmClient->get('/manager/remittances')['body']);
    $pdo->prepare("UPDATE employee SET employee_status = 'inactive' WHERE employee_id = ?")->execute([$bm2EmpId]);
    $midGet = $midBmClient->get('/manager/remittances');
    $midPost = $midBmClient->post("/manager/remittances/allocations/{$alloc2a}/receive", ['csrf_token' => $midBmCsrf]);
    $pdo->prepare("UPDATE employee SET employee_status = 'active' WHERE employee_id = ?")->execute([$bm2EmpId]);
    check('Mid-session deactivated BM receives 403 on GET and POST', $midGet['status'] === 403 && $midPost['status'] === 403);

    // Global System Administrator WITHOUT active employee record -> 200 read-only oversight, 403 POST
    $saNoEmpClient = new BmRemitHttpClient($baseUrl);
    $saNoEmpClient->staffLogin($superNoEmpEmail, $pwPlain);
    $saGet = $saNoEmpClient->get('/manager/remittances');
    $saSettings = $saNoEmpClient->get('/manager/settings?unit_id=1');
    $saCsrf = $saNoEmpClient->extractCsrf($saSettings['body']);
    $saPost = $saNoEmpClient->post("/manager/remittances/allocations/{$alloc2a}/receive", ['csrf_token' => $saCsrf]);
    check(
        'Global System Admin without active employee record gets read-only GET (200) and is blocked (403) on POST',
        $saGet['status'] === 200
            && str_contains($saGet['body'], 'Administrative Oversight Mode (Read-Only)')
            && !str_contains($saGet['body'], "/manager/remittances/allocations/{$alloc2a}/receive")
            && $saPost['status'] === 403
    );

    // Global System Administrator WITH active employee record:
    // - Strictly blocked from self-receipt ($allocSelfSuper) in UI + 403 POST
    // - Operational on another courier's allocation via /manager/units/1/remittances/allocations/{id}/receive
    $saWithEmpClient = new BmRemitHttpClient($baseUrl);
    $saWithEmpClient->staffLogin($superWithEmpEmail, $pwPlain);
    $saUnitGet = $saWithEmpClient->get('/manager/units/1/remittances');
    $saUnitCsrf = $saWithEmpClient->extractCsrf($saUnitGet['body']);
    $saSelfRowHtml = extractElementById($saUnitGet['body'], "bm-allocation-row-{$allocSelfSuper}");
    $saSelfPost = $saWithEmpClient->post("/manager/units/1/remittances/allocations/{$allocSelfSuper}/receive", ['csrf_token' => $saUnitCsrf]);
    $saOtherPost = $saWithEmpClient->post("/manager/units/1/remittances/allocations/{$alloc2a}/receive", ['csrf_token' => $saUnitCsrf]);
    $saSelfEvents = (int)$pdo->query("SELECT COUNT(*) FROM courier_cod_remittance_receipt_event WHERE allocation_id = {$allocSelfSuper}")->fetchColumn();
    $saOtherEvent = $pdo->query("SELECT acknowledgment_role, acknowledged_by_employee_id FROM courier_cod_remittance_receipt_event WHERE allocation_id = {$alloc2a}")->fetch(PDO::FETCH_ASSOC);

    check(
        'Global System Admin with active employee is strictly blocked from self-receipt (UI + 403) and can acknowledge another courier via /manager/units/1/remittances/allocations/{id}/receive',
        $saUnitGet['status'] === 200
            && str_contains($saSelfRowHtml, 'Self-receipt blocked')
            && !str_contains($saSelfRowHtml, "/manager/units/1/remittances/allocations/{$allocSelfSuper}/receive")
            && $saSelfPost['status'] === 403
            && $saSelfEvents === 0
            && $saOtherPost['status'] === 302
            && ($saOtherEvent['acknowledgment_role'] ?? '') === 'business_manager'
            && (int)($saOtherEvent['acknowledged_by_employee_id'] ?? 0) === $superWithEmpId
    );

    // =========================================================================
    // 4. Strict Self-Receipt Blocking Across All Source Identities (Dual-Role BM)
    // =========================================================================
    $dualClient = new BmRemitHttpClient($baseUrl);
    $dualClient->staffLogin($dualBmEmail, $pwPlain);
    $dualGet = $dualClient->get('/manager/remittances');
    $dualCsrf = $dualClient->extractCsrf($dualGet['body']);

    $dualCourierRow = extractElementById($dualGet['body'], "bm-allocation-row-{$allocSelfCourier}");
    $dualCollectorRow = extractElementById($dualGet['body'], "bm-allocation-row-{$allocSelfCollector}");
    $dualDeliveryRow = extractElementById($dualGet['body'], "bm-allocation-row-{$allocSelfDelivery}");
    $dualLinkedRow = extractElementById($dualGet['body'], "bm-allocation-row-{$allocSelfLinkedUser}");

    $pSelfCourier = $dualClient->post("/manager/remittances/allocations/{$allocSelfCourier}/receive", ['csrf_token' => $dualCsrf]);
    $pSelfCollector = $dualClient->post("/manager/remittances/allocations/{$allocSelfCollector}/receive", ['csrf_token' => $dualCsrf]);
    $pSelfDelivery = $dualClient->post("/manager/remittances/allocations/{$allocSelfDelivery}/receive", ['csrf_token' => $dualCsrf]);
    $pSelfLinked = $dualClient->post("/manager/remittances/allocations/{$allocSelfLinkedUser}/receive", ['csrf_token' => $dualCsrf]);
    $selfEventsAll = (int)$pdo->query("SELECT COUNT(*) FROM courier_cod_remittance_receipt_event WHERE allocation_id IN ({$allocSelfCourier}, {$allocSelfCollector}, {$allocSelfDelivery}, {$allocSelfLinkedUser})")->fetchColumn();

    $bm1SelfCheckPage = $bm1Client->get('/manager/remittances');
    $bm1CourierRow = extractElementById($bm1SelfCheckPage['body'], "bm-allocation-row-{$allocSelfCourier}");
    $bm1CollectorRow = extractElementById($bm1SelfCheckPage['body'], "bm-allocation-row-{$allocSelfCollector}");
    $bm1DeliveryRow = extractElementById($bm1SelfCheckPage['body'], "bm-allocation-row-{$allocSelfDelivery}");
    $bm1LinkedRow = extractElementById($bm1SelfCheckPage['body'], "bm-allocation-row-{$allocSelfLinkedUser}");

    check(
        'Dual-role BM sees Self-receipt blocked (no Received button) and gets 403 with 0 events for courier, collector, delivery-assignee, and linked-user cases',
        str_contains($dualCourierRow, 'Self-receipt blocked')
            && !str_contains($dualCourierRow, "/manager/remittances/allocations/{$allocSelfCourier}/receive")
            && str_contains($dualCollectorRow, 'Self-receipt blocked')
            && !str_contains($dualCollectorRow, "/manager/remittances/allocations/{$allocSelfCollector}/receive")
            && str_contains($dualDeliveryRow, 'Self-receipt blocked')
            && !str_contains($dualDeliveryRow, "/manager/remittances/allocations/{$allocSelfDelivery}/receive")
            && str_contains($dualLinkedRow, 'Self-receipt blocked')
            && !str_contains($dualLinkedRow, "/manager/remittances/allocations/{$allocSelfLinkedUser}/receive")
            && $pSelfCourier['status'] === 403
            && $pSelfCollector['status'] === 403
            && $pSelfDelivery['status'] === 403
            && $pSelfLinked['status'] === 403
            && $selfEventsAll === 0
    );

    check(
        'Unrelated authorized BM still sees the green Received button on allocations blocked for self-receipt actors',
        str_contains($bm1CourierRow, "/manager/remittances/allocations/{$allocSelfCourier}/receive")
            && str_contains($bm1CollectorRow, "/manager/remittances/allocations/{$allocSelfCollector}/receive")
            && str_contains($bm1DeliveryRow, "/manager/remittances/allocations/{$allocSelfDelivery}/receive")
            && str_contains($bm1LinkedRow, "/manager/remittances/allocations/{$allocSelfLinkedUser}/receive")
    );

    // =========================================================================
    // 5. Retired Routes Return 404 & Customer Order/Payment Metadata Preserved
    // =========================================================================
    $oldCollect = $bm1Client->post("/manager/remittances/allocations/{$alloc1a}/collect", ['csrf_token' => $bmCsrf]);
    $oldVerify = $bm1Client->post("/manager/remittances/allocations/{$alloc1a}/verify", ['csrf_token' => $bmCsrf]);
    $oldProcess = $bm1Client->post("/manager/remittances/{$remit1Id}/process", ['csrf_token' => $bmCsrf]);
    check(
        'Retired BM routes (/collect, /verify, /process) return 404',
        $oldCollect['status'] === 404 && $oldVerify['status'] === 404 && $oldProcess['status'] === 404
    );

    $ordCheck = $pdo->query("SELECT order_status, subtotal_amount, delivery_fee, total_amount FROM customer_order WHERE order_id = {$o1a['order_id']}")->fetch(PDO::FETCH_ASSOC);
    $payCheck = $pdo->query("SELECT payment_status, amount, collection_channel, collected_by_employee_id, collected_at FROM payment WHERE payment_id = {$o1a['payment_id']}")->fetch(PDO::FETCH_ASSOC);
    $allocCheck = $pdo->query("SELECT expected_amount, allocated_amount, allocation_status FROM courier_cod_remittance_allocation WHERE allocation_id = {$alloc1a}")->fetch(PDO::FETCH_ASSOC);

    check(
        'Manager receipt acknowledgment preserves customer order_status, payment_status, COD collection metadata, and allocation amounts',
        $ordCheck['order_status'] === 'completed'
            && (string)$ordCheck['subtotal_amount'] === '110.00'
            && (string)$ordCheck['delivery_fee'] === '45.00'
            && (string)$ordCheck['total_amount'] === '155.00'
            && $payCheck['payment_status'] === 'completed'
            && (string)$payCheck['amount'] === '155.00'
            && $payCheck['collection_channel'] === 'courier_cod'
            && (int)$payCheck['collected_by_employee_id'] === $courierEmpId
            && $payCheck['collected_at'] !== null
            && (string)$allocCheck['expected_amount'] === '110.00'
            && (string)$allocCheck['allocated_amount'] === '110.00'
            && $allocCheck['allocation_status'] === 'active'
    );

    echo "\n====================================================================\n";
    echo "PET STORE BM REMITTANCES RESULTS: {$passed} PASSED, {$failed} FAILED\n";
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
