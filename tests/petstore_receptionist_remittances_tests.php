<?php
declare(strict_types=1);

/**
 * PawCariño — Stage 2: Pet Store Receptionist COD Remittances (Receipt Acknowledgment) Regression Suite
 *
 * Targets only the explicitly allowlisted disposable test database (vetgrpet_test).
 * Requires Migration 045 (`045_cod_remittance_receipt_acknowledgments.sql`) to be applied on vetgrpet_test.
 *
 * Verifies:
 *  1. Navigation & Display:
 *     - Remittances link present in Pet Store Receptionist topbar (with Overview, Orders, Employees intact).
 *     - Shows batch reference, courier, submitted timestamp, expected subtotal (excluding delivery fees),
 *       active allocations, Receipt Status (`Not received` / `Received`), and one green `Received` button
 *       posting to `/petstore/receptionist/remittances/allocations/{id}/receive`.
 *     - No Handover Status, Verification Status, Complete Handover button, or cash-holder (`Received by`) wording.
 *     - No batch-wide receipt action exists.
 *  2. Authorization & Attendance Enforcement:
 *     - Unchecked-in active Pet Store Receptionist is blocked (403 `attendance_required` in async JSON mode)
 *       from acknowledging receipt until daily attendance is approved.
 *     - Unauthorized roles (DELIVERY_PERSONNEL, BUSINESS_MANAGER), cross-unit employees, inactive employees,
 *       and inactive accounts are blocked (403) on GET and POST.
 *     - Global System Administrator without an active employee record gets read-only oversight (200 GET, 403 POST).
 *     - Global System Administrator with an active employee record can acknowledge receipt for another courier's
 *       remittance without attendance, while still strictly blocked (403) from self-receipt.
 *  3. Independent Receipt Acknowledgment, Partial Batch Progress, & Async Partial Refresh:
 *     - Acknowledging 1 of 2 allocations records one `receptionist` receipt event (employee + user + UTC timestamp),
 *       creates ZERO `business_manager` receipt events, updates only that row to `Received`, and keeps batch `Not received` (`1 of 2 received`).
 *     - Async JSON mutation returns 200 JSON with refreshed `region_html` for `receptionist-remittances-results`.
 *     - Acknowledging 2 of 2 updates batch badge to `Received` (`2 of 2 received`) without changing `courier_cod_remittance` to `received` (Manager receipt remains independent).
 *  4. Duplicate / Idempotency Rejection (PRG redirect + Async 409 JSON) & Strict Self-Receipt Rejection:
 *     - Duplicate POST returns 409 `conflict` in async JSON mode and flashes conflict on standard POST without creating a second event.
 *     - Dual-role courier+receptionist AND System Admin courier see `Self-receipt blocked` in UI and get 403 on direct POST.
 *  5. Historically Closed Legacy Records:
 *     - Historically closed legacy rows render `Closed (Legacy)` + `Read-only`, hide `Received` button, and reject POST (409).
 *  6. Old `/complete` route no longer accepts mutations and Receptionist Orders page remains intact.
 */

require_once dirname(__DIR__) . '/app/bootstrap.php';
require_once __DIR__ . '/process_cleanup_helper.php';

use App\Core\Database;
use App\Services\DeliveryAttemptService;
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

final class ReceptionistRemitTestClient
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
            $cookieParts = [];
            foreach ($this->cookies as $k => $v) {
                $cookieParts[] = "{$k}={$v}";
            }
            $headers[] = 'Cookie: ' . implode('; ', $cookieParts);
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

$port = 18094;
[$serverProc, $serverPipes] = startBuiltInServer($port);
$baseUrl = "http://127.0.0.1:{$port}";
$suffix = bin2hex(random_bytes(4));
$pwPlain = 'RecRemitTest!2026';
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
    echo "PET STORE RECEPTIONIST REMITTANCES TEST SUITE (DB: {$dbName})\n";
    echo "====================================================================\n";

    $branchId = (int)$pdo->query("SELECT branch_id FROM branch WHERE business_unit_id = 1 LIMIT 1")->fetchColumn();
    if ($branchId <= 0) {
        $pdo->exec("INSERT INTO branch (business_unit_id, branch_name, city, phone) VALUES (1, 'Pet Store Remit Branch', 'Manila', '000-0000')");
        $branchId = (int)$pdo->lastInsertId();
        $cleanup['branches'][] = $branchId;
    }

    $roleIds = [];
    foreach (['DELIVERY_PERSONNEL', 'RECEPTIONIST', 'BUSINESS_MANAGER'] as $rName) {
        $roleIds[$rName] = (int)$pdo->query("SELECT role_id FROM role WHERE role_name = '{$rName}' LIMIT 1")->fetchColumn();
    }

    $createStaff = static function (
        string $tag,
        int $empUnitId,
        array $unitRoles,
        string $empStatus = 'active',
        string $accStatus = 'active',
        int $isSuperAdmin = 0
    ) use ($pdo, $suffix, $pwHash, $roleIds, &$cleanup): array {
        $email = "rrmt_{$tag}_{$suffix}@test.invalid";
        $pdo->prepare('INSERT INTO user_account (email, password_hash, account_status, is_super_admin, email_verified_at) VALUES (?, ?, ?, ?, NOW())')
            ->execute([$email, $pwHash, $accStatus, $isSuperAdmin]);
        $uid = (int)$pdo->lastInsertId();
        $cleanup['users'][] = $uid;

        $empId = 0;
        if ($empUnitId > 0) {
            $pdo->prepare(
                'INSERT INTO employee (user_account_id, business_unit_id, first_name, last_name, position, phone, employee_status)
                 VALUES (?, ?, ?, ?, ?, ?, ?)'
            )->execute([$uid, $empUnitId, 'Remit', ucfirst($tag), $tag, '0917-000-0000', $empStatus]);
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

    [$recUid, $recEmpId, $recEmail] = $createStaff('rec', 1, [['RECEPTIONIST', 1]]);
    [$courierUid, $courierEmpId, $courierEmail] = $createStaff('courier', 1, [['DELIVERY_PERSONNEL', 1]]);
    [$dualUid, $dualEmpId, $dualEmail] = $createStaff('dual', 1, [['DELIVERY_PERSONNEL', 1], ['RECEPTIONIST', 1]]);
    [$bmUid, $bmEmpId, $bmEmail] = $createStaff('bm', 1, [['BUSINESS_MANAGER', 1]]);
    [$vetRecUid, $vetRecEmpId, $vetRecEmail] = $createStaff('vetrec', 2, [['RECEPTIONIST', 2], ['RECEPTIONIST', 1]]);
    [$inactEmpUid, $inactEmpId, $inactEmpEmail] = $createStaff('inactemp', 1, [['RECEPTIONIST', 1]], 'inactive', 'active');
    [$superNoEmpUid, , $superNoEmpEmail] = $createStaff('super_noemp', 0, [], 'active', 'active', 1);
    [$superEmpUid, $superEmpId, $superEmpEmail] = $createStaff('super_emp', 1, [], 'active', 'active', 1);

    $approveAttendanceToday = static function (int $empId, int $empUid) use ($pdo, $todayPh, $superEmpUid, &$cleanup): void {
        $pdo->prepare(
            "INSERT INTO employee_attendance_request
             (employee_id, business_unit_id, attendance_date, request_status, requested_by_user_id, requested_at, decided_by_user_id, decided_at)
             VALUES (?, 1, ?, 'approved', ?, NOW(), ?, NOW())"
        )->execute([$empId, $todayPh, $empUid, $superEmpUid]);
        $reqId = (int)$pdo->lastInsertId();
        $cleanup['attendance_requests'][] = $reqId;

        $pdo->prepare(
            "INSERT INTO employee_attendance
             (employee_id, business_unit_id, attendance_date, attendance_status, checked_in_at, approved_by_user_id, source, request_id)
             VALUES (?, 1, ?, 'free', NOW(), ?, 'manager_approved', ?)"
        )->execute([$empId, $todayPh, $superEmpUid, $reqId]);
        $cleanup['attendance'][] = (int)$pdo->lastInsertId();
    };

    // Customer
    $pdo->prepare('INSERT INTO user_account (email, password_hash, account_status) VALUES (?, ?, ?)')
        ->execute(["rrmt_cust_{$suffix}@test.invalid", $pwHash, 'active']);
    $custUid = (int)$pdo->lastInsertId();
    $cleanup['users'][] = $custUid;
    $pdo->prepare('INSERT INTO customer (user_account_id, first_name, last_name, phone, customer_status) VALUES (?, ?, ?, ?, ?)')
        ->execute([$custUid, 'Clara', "Buyer{$suffix}", '0917-333-4444', 'active']);
    $custId = (int)$pdo->lastInsertId();
    $cleanup['customers'][] = $custId;

    // Product & Inventory
    $pdo->prepare("INSERT INTO product (product_name, product_category, sku) VALUES (?, 'Food', ?)")
        ->execute(["RRMT Kibble {$suffix}", "SKU-RRMT-{$suffix}"]);
    $prodId = (int)$pdo->lastInsertId();
    $cleanup['products'][] = $prodId;
    $pdo->prepare("INSERT INTO business_product (business_unit_id, product_id, selling_price, requires_batch_tracking, product_status) VALUES (1, ?, 60.00, 0, 'active')")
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

    // Batch 1 (2 allocations submitted by $courierEmpId): 120.00 + 80.00 = 200.00 expected_total (fees 50.00 each excluded)
    $ord1 = $createCollectedDeliveryOrder('120.00', '50.00', $courierEmpId, $courierUid);
    $ord2 = $createCollectedDeliveryOrder('80.00', '50.00', $courierEmpId, $courierUid);
    $batch1Res = $paymentService->submitCourierCodRemittance($unitId, $courierEmpId, $courierUid, [$ord1['payment_id'], $ord2['payment_id']], '200.00', "Batch 1 {$suffix}");
    $remit1Id = (int)$batch1Res['remittance_id'];
    $remit1Ref = (string)$batch1Res['remittance_reference'];
    $cleanup['remittances'][] = $remit1Id;
    $alloc1Ids = array_map('intval', $pdo->query("SELECT allocation_id FROM courier_cod_remittance_allocation WHERE remittance_id = {$remit1Id} ORDER BY allocation_id ASC")->fetchAll(PDO::FETCH_COLUMN));
    [$alloc1a, $alloc1b] = $alloc1Ids;

    // Batch 2 (1 allocation submitted by $courierEmpId for System Admin operational test)
    $ord3 = $createCollectedDeliveryOrder('150.00', '45.00', $courierEmpId, $courierUid);
    $batch2Res = $paymentService->submitCourierCodRemittance($unitId, $courierEmpId, $courierUid, [$ord3['payment_id']], '150.00', "Batch 2 {$suffix}");
    $remit2Id = (int)$batch2Res['remittance_id'];
    $cleanup['remittances'][] = $remit2Id;
    $alloc2a = (int)$pdo->query("SELECT allocation_id FROM courier_cod_remittance_allocation WHERE remittance_id = {$remit2Id} LIMIT 1")->fetchColumn();

    // Batch 3 (submitted by dual-role courier+receptionist $dualEmpId for self-receipt rejection test)
    $ordSelf = $createCollectedDeliveryOrder('90.00', '35.00', $dualEmpId, $dualUid);
    $batchSelfRes = $paymentService->submitCourierCodRemittance($unitId, $dualEmpId, $dualUid, [$ordSelf['payment_id']], '90.00', "Batch Self {$suffix}");
    $remitSelfId = (int)$batchSelfRes['remittance_id'];
    $cleanup['remittances'][] = $remitSelfId;
    $allocSelf = (int)$pdo->query("SELECT allocation_id FROM courier_cod_remittance_allocation WHERE remittance_id = {$remitSelfId} LIMIT 1")->fetchColumn();

    // Batch 4 (submitted by Global System Admin $superEmpId for System Admin self-receipt rejection test)
    $ordSuperSelf = $createCollectedDeliveryOrder('110.00', '30.00', $superEmpId, $superEmpUid);
    $batchSuperSelfRes = $paymentService->submitCourierCodRemittance($unitId, $superEmpId, $superEmpUid, [$ordSuperSelf['payment_id']], '110.00', "Batch SA Self {$suffix}");
    $remitSuperSelfId = (int)$batchSuperSelfRes['remittance_id'];
    $cleanup['remittances'][] = $remitSuperSelfId;
    $allocSuperSelf = (int)$pdo->query("SELECT allocation_id FROM courier_cod_remittance_allocation WHERE remittance_id = {$remitSuperSelfId} LIMIT 1")->fetchColumn();

    // Batch 5 (historically closed legacy record — read-only)
    $ordLeg = $createCollectedDeliveryOrder('75.00', '25.00', $courierEmpId, $courierUid);
    $batchLegRes = $paymentService->submitCourierCodRemittance($unitId, $courierEmpId, $courierUid, [$ordLeg['payment_id']], '75.00', "Batch Legacy {$suffix}");
    $remitLegId = (int)$batchLegRes['remittance_id'];
    $cleanup['remittances'][] = $remitLegId;
    $allocLeg = (int)$pdo->query("SELECT allocation_id FROM courier_cod_remittance_allocation WHERE remittance_id = {$remitLegId} LIMIT 1")->fetchColumn();
    $pdo->prepare("UPDATE courier_cod_remittance SET remittance_status = 'verified', verified_total = expected_total, verified_by_employee_id = ?, verified_at = UTC_TIMESTAMP() WHERE remittance_id = ?")
        ->execute([$bmEmpId, $remitLegId]);
    $pdo->prepare(
        "INSERT INTO courier_cod_remittance_legacy_lifecycle
         (allocation_id, remittance_id, business_unit_id, legacy_batch_status,
          legacy_handover_status, legacy_completed_by_employee_id, legacy_completed_at,
          legacy_verification_status, legacy_verified_by_employee_id, legacy_verified_at,
          legacy_verification_mode, is_historically_closed)
         VALUES (?, ?, 1, 'verified', 'completed', ?, UTC_TIMESTAMP(), 'verified', ?, UTC_TIMESTAMP(), 'manual', 1)"
    )->execute([$allocLeg, $remitLegId, $recEmpId, $bmEmpId]);

    // Batch 6 (Business Manager acknowledges first -> Receptionist must remain Not received & be blocked with 409)
    $ordBmFirst = $createCollectedDeliveryOrder('95.00', '30.00', $courierEmpId, $courierUid);
    $batchBmFirstRes = $paymentService->submitCourierCodRemittance($unitId, $courierEmpId, $courierUid, [$ordBmFirst['payment_id']], '95.00', "Batch BMFirst {$suffix}");
    $remitBmFirstId = (int)$batchBmFirstRes['remittance_id'];
    $cleanup['remittances'][] = $remitBmFirstId;
    $allocBmFirst = (int)$pdo->query("SELECT allocation_id FROM courier_cod_remittance_allocation WHERE remittance_id = {$remitBmFirstId} LIMIT 1")->fetchColumn();
    $paymentService->acknowledgeReceiptAsBusinessManager($allocBmFirst, $bmUid);

    // Batch 7 (legacy completed/pending archive -> Receptionist stays Not received, button suppressed, POST returns 409, BM still allowed)
    $ordLegPending = $createCollectedDeliveryOrder('85.00', '25.00', $courierEmpId, $courierUid);
    $batchLegPendingRes = $paymentService->submitCourierCodRemittance($unitId, $courierEmpId, $courierUid, [$ordLegPending['payment_id']], '85.00', "Batch LegPending {$suffix}");
    $remitLegPendingId = (int)$batchLegPendingRes['remittance_id'];
    $cleanup['remittances'][] = $remitLegPendingId;
    $allocLegPending = (int)$pdo->query("SELECT allocation_id FROM courier_cod_remittance_allocation WHERE remittance_id = {$remitLegPendingId} LIMIT 1")->fetchColumn();
    $pdo->prepare("UPDATE courier_cod_remittance SET remittance_status = 'completed' WHERE remittance_id = ?")
        ->execute([$remitLegPendingId]);
    $pdo->prepare(
        "INSERT INTO courier_cod_remittance_legacy_lifecycle
         (allocation_id, remittance_id, business_unit_id, legacy_batch_status,
          legacy_handover_status, legacy_completed_by_employee_id, legacy_completed_at,
          legacy_verification_status, legacy_verified_by_employee_id, legacy_verified_at,
          legacy_verification_mode, is_historically_closed)
         VALUES (?, ?, 1, 'completed', 'completed', ?, UTC_TIMESTAMP(), 'pending', NULL, NULL, NULL, 0)"
    )->execute([$allocLegPending, $remitLegPendingId, $recEmpId]);

    // Second employee record (unit 2) linked to $dualUid to verify user_account_id-based self-receipt matching
    $pdo->prepare(
        'INSERT INTO employee (user_account_id, business_unit_id, first_name, last_name, position, phone, employee_status)
         VALUES (?, 2, ?, ?, ?, ?, ?)'
    )->execute([$dualUid, 'Remit', 'DualAlt', 'dual_alt', '0917-000-0001', 'active']);
    $dualAltEmpId = (int)$pdo->lastInsertId();
    $cleanup['employees'][] = $dualAltEmpId;

    // Batch 8 (payment collector self-receipt case: batch courier & delivery assignee are $courierEmpId, collector is $dualEmpId)
    $ordCollectorSelf = $createCollectedDeliveryOrder('65.00', '20.00', $courierEmpId, $courierUid);
    $batchCollectorSelfRes = $paymentService->submitCourierCodRemittance($unitId, $courierEmpId, $courierUid, [$ordCollectorSelf['payment_id']], '65.00', "Batch CollectorSelf {$suffix}");
    $remitCollectorSelfId = (int)$batchCollectorSelfRes['remittance_id'];
    $cleanup['remittances'][] = $remitCollectorSelfId;
    $allocCollectorSelf = (int)$pdo->query("SELECT allocation_id FROM courier_cod_remittance_allocation WHERE remittance_id = {$remitCollectorSelfId} LIMIT 1")->fetchColumn();
    $pdo->prepare('UPDATE payment SET collected_by_employee_id = ? WHERE payment_id = ?')
        ->execute([$dualEmpId, $ordCollectorSelf['payment_id']]);

    // Batch 9 (delivery assignee self-receipt case: batch courier & collector are $courierEmpId, delivery_employee_id is $dualEmpId)
    $ordDeliverySelf = $createCollectedDeliveryOrder('70.00', '20.00', $courierEmpId, $courierUid);
    $batchDeliverySelfRes = $paymentService->submitCourierCodRemittance($unitId, $courierEmpId, $courierUid, [$ordDeliverySelf['payment_id']], '70.00', "Batch DeliverySelf {$suffix}");
    $remitDeliverySelfId = (int)$batchDeliverySelfRes['remittance_id'];
    $cleanup['remittances'][] = $remitDeliverySelfId;
    $allocDeliverySelf = (int)$pdo->query("SELECT allocation_id FROM courier_cod_remittance_allocation WHERE remittance_id = {$remitDeliverySelfId} LIMIT 1")->fetchColumn();
    $pdo->prepare('UPDATE customer_order SET delivery_employee_id = ? WHERE order_id = ?')
        ->execute([$dualEmpId, $ordDeliverySelf['order_id']]);

    // Batch 10 (linked user_account_id self-receipt case: delivery_employee_id is $dualAltEmpId, distinct from $dualEmpId but linked to $dualUid)
    $ordLinkedUserSelf = $createCollectedDeliveryOrder('72.00', '20.00', $courierEmpId, $courierUid);
    $batchLinkedUserSelfRes = $paymentService->submitCourierCodRemittance($unitId, $courierEmpId, $courierUid, [$ordLinkedUserSelf['payment_id']], '72.00', "Batch LinkedUserSelf {$suffix}");
    $remitLinkedUserSelfId = (int)$batchLinkedUserSelfRes['remittance_id'];
    $cleanup['remittances'][] = $remitLinkedUserSelfId;
    $allocLinkedUserSelf = (int)$pdo->query("SELECT allocation_id FROM courier_cod_remittance_allocation WHERE remittance_id = {$remitLinkedUserSelfId} LIMIT 1")->fetchColumn();
    $pdo->prepare('UPDATE customer_order SET delivery_employee_id = ? WHERE order_id = ?')
        ->execute([$dualAltEmpId, $ordLinkedUserSelf['order_id']]);

    // =========================================================================
    // 1. Authorized Receptionist Page Load, Navigation, & Receipt UI
    // =========================================================================
    $recClient = new ReceptionistRemitTestClient($baseUrl);
    $recClient->staffLogin($recEmail, $pwPlain);

    $remitPage = $recClient->get('/petstore/receptionist/remittances');
    $batch1Html = extractElementById($remitPage['body'], "remittance-batch-{$remit1Id}");
    $alloc1aHtml = extractElementById($remitPage['body'], "allocation-row-{$alloc1a}");
    $alloc1bHtml = extractElementById($remitPage['body'], "allocation-row-{$alloc1b}");
    $batchLegHtml = extractElementById($remitPage['body'], "remittance-batch-{$remitLegId}");
    $allocLegHtml = extractElementById($remitPage['body'], "allocation-row-{$allocLeg}");

    check(
        'Pet Store Receptionist topbar includes Remittances alongside Overview, Orders, and Employees',
        $remitPage['status'] === 200
            && str_contains($remitPage['body'], 'href="/petstore/receptionist/overview"')
            && str_contains($remitPage['body'], 'href="/petstore/receptionist/orders"')
            && str_contains($remitPage['body'], 'href="/petstore/receptionist/remittances" class="is-current"')
            && str_contains($remitPage['body'], 'href="/petstore/receptionist/employees"')
            && !str_contains($remitPage['body'], 'Administrative Oversight Mode')
    );

    check(
        'Remittances page displays Not received state, one green Received button per allocation (/receive), and NO Handover/Verification/custody labels',
        str_contains($batch1Html, $remit1Ref)
            && str_contains($batch1Html, 'Remit Courier')
            && str_contains($batch1Html, '₱200.00')
            && str_contains($batch1Html, '0 of 2 received')
            && str_contains($batch1Html, 'Not received')
            && str_contains($alloc1aHtml, "#ORD-{$ord1['order_id']}")
            && str_contains($alloc1aHtml, '₱120.00')
            && str_contains($alloc1aHtml, 'Excl. ₱50.00 fee')
            && str_contains($alloc1aHtml, "/petstore/receptionist/remittances/allocations/{$alloc1a}/receive")
            && str_contains($alloc1aHtml, '<button type="submit" class="btn primary btn-sm">Received</button>')
            && str_contains($alloc1bHtml, "/petstore/receptionist/remittances/allocations/{$alloc1b}/receive")
            && !str_contains($batch1Html, 'Handover')
            && !str_contains($batch1Html, 'Verification')
            && !str_contains($batch1Html, 'Received by')
            && !str_contains($remitPage['body'], '/complete')
    );

    check(
        'Historically closed legacy batch renders Closed (Legacy) and Read-only without a Received button',
        str_contains($batchLegHtml, 'Closed (Legacy)')
            && str_contains($allocLegHtml, 'Closed (Legacy)')
            && str_contains($allocLegHtml, 'Read-only')
            && !str_contains($allocLegHtml, "/petstore/receptionist/remittances/allocations/{$allocLeg}/receive")
    );

    // =========================================================================
    // 2. Receptionist Attendance Gate + Unauthorized Roles + System Admin
    // =========================================================================
    $recCsrf = $recClient->extractCsrf($remitPage['body']);

    // Unchecked-in regular Pet Store Receptionist MUST be blocked before attendance is approved
    $unattPost = $recClient->post(
        "/petstore/receptionist/remittances/allocations/{$alloc1a}/receive",
        ['csrf_token' => $recCsrf],
        ['X-PawCarino-Async: json', 'Accept: application/json']
    );
    $eventsAfterUnatt = (int)$pdo->query("SELECT COUNT(*) FROM courier_cod_remittance_receipt_event WHERE allocation_id = {$alloc1a}")->fetchColumn();
    check(
        'Unchecked-in Pet Store Receptionist is blocked (403 attendance_required) from acknowledging receipt',
        $unattPost['status'] === 403
            && ($unattPost['json']['code'] ?? '') === 'attendance_required'
            && $eventsAfterUnatt === 0
    );

    // Approve today's attendance for operational Receptionist and dual-role Receptionist
    $approveAttendanceToday($recEmpId, $recUid);
    $approveAttendanceToday($dualEmpId, $dualUid);

    foreach ([
        'Delivery Personnel only' => [$courierEmail, '/delivery/orders', true],
        'Pet Store Business Manager' => [$bmEmail, '/manager', true],
        'Cross-unit Vet Receptionist with unit-1 RECEPTIONIST role' => [$vetRecEmail, '/vetclinic/receptionist/overview', true],
        'Inactive Pet Store Receptionist' => [$inactEmpEmail, null, false],
    ] as $label => [$uEmail, $navCheckUrl, $canLogin]) {
        $c = new ReceptionistRemitTestClient($baseUrl);
        $c->staffLogin($uEmail, $pwPlain);
        $navHasRecRemit = false;
        if ($navCheckUrl !== null) {
            $ownPage = $c->get($navCheckUrl);
            $navHasRecRemit = str_contains($ownPage['body'], '/petstore/receptionist/remittances');
        }
        $home = $c->get('/');
        $csrfAttempt = preg_match('/name="csrf_token"\s+value="([^"]+)"/', $home['body'], $cm)
            ? $cm[1]
            : $c->extractCsrf($c->get('/staff/login')['body']);
        $g = $c->get('/petstore/receptionist/remittances');
        $p = $c->post("/petstore/receptionist/remittances/allocations/{$alloc1a}/receive", ['csrf_token' => $csrfAttempt]);
        $blockedOk = $canLogin
            ? ($g['status'] === 403 && $p['status'] === 403 && !$navHasRecRemit)
            : ($g['status'] === 302 && str_contains($g['location'], '/login')
                && $p['status'] === 302 && str_contains($p['location'], '/login'));
        check(
            "Unauthorized actor ({$label}) is blocked from GET/POST Receptionist Remittances and does not see Receptionist Remittances nav",
            $blockedOk
        );
    }

    // Mid-session deactivated employee receives 403 directly on GET and POST
    $midClient = new ReceptionistRemitTestClient($baseUrl);
    $midClient->staffLogin($recEmail, $pwPlain);
    $midCsrf = $midClient->extractCsrf($midClient->get('/petstore/receptionist/remittances')['body']);
    $pdo->prepare("UPDATE employee SET employee_status = 'inactive' WHERE employee_id = ?")->execute([$recEmpId]);
    $midGet = $midClient->get('/petstore/receptionist/remittances');
    $midPost = $midClient->post("/petstore/receptionist/remittances/allocations/{$alloc1a}/receive", ['csrf_token' => $midCsrf]);
    $pdo->prepare("UPDATE employee SET employee_status = 'active' WHERE employee_id = ?")->execute([$recEmpId]);
    check(
        'Mid-session deactivated Pet Store Receptionist receives 403 on GET and POST Remittances',
        $midGet['status'] === 403 && $midPost['status'] === 403
    );

    // Global System Administrator WITHOUT an active employee record gets read-only oversight (200 GET, 403 POST)
    $superNoEmpClient = new ReceptionistRemitTestClient($baseUrl);
    $superNoEmpClient->staffLogin($superNoEmpEmail, $pwPlain);
    $superNoEmpGet = $superNoEmpClient->get('/petstore/receptionist/remittances');
    $superNoEmpOv = $superNoEmpClient->get('/petstore/receptionist/overview');
    $superNoEmpCsrf = $superNoEmpClient->extractCsrf($superNoEmpOv['body']);
    $superNoEmpPost = $superNoEmpClient->post("/petstore/receptionist/remittances/allocations/{$alloc1a}/receive", ['csrf_token' => $superNoEmpCsrf]);
    $eventsAfterSuperNoEmp = (int)$pdo->query("SELECT COUNT(*) FROM courier_cod_remittance_receipt_event WHERE allocation_id = {$alloc1a}")->fetchColumn();

    check(
        'Global System Administrator without active employee record has read-only oversight on GET (200) and is blocked (403) on POST',
        $superNoEmpGet['status'] === 200
            && str_contains($superNoEmpGet['body'], 'Administrative Oversight Mode (Read-Only)')
            && !str_contains($superNoEmpGet['body'], "/petstore/receptionist/remittances/allocations/{$alloc1a}/receive")
            && $superNoEmpPost['status'] === 403
            && $eventsAfterSuperNoEmp === 0
    );

    // Global System Administrator WITH an active employee record:
    // - Can acknowledge another courier's remittance WITHOUT attendance
    // - Is STRICTLY blocked (UI + 403 POST) from self-receipt on their own submitted remittance
    $superEmpClient = new ReceptionistRemitTestClient($baseUrl);
    $superEmpClient->staffLogin($superEmpEmail, $pwPlain);
    $superEmpGet = $superEmpClient->get('/petstore/receptionist/remittances');
    $superSelfRowHtml = extractElementById($superEmpGet['body'], "allocation-row-{$allocSuperSelf}");
    $superEmpCsrf = $superEmpClient->extractCsrf($superEmpGet['body']);
    $superSelfPost = $superEmpClient->post("/petstore/receptionist/remittances/allocations/{$allocSuperSelf}/receive", ['csrf_token' => $superEmpCsrf]);
    $superOtherPost = $superEmpClient->post("/petstore/receptionist/remittances/allocations/{$alloc2a}/receive", ['csrf_token' => $superEmpCsrf]);
    $superSelfEvents = (int)$pdo->query("SELECT COUNT(*) FROM courier_cod_remittance_receipt_event WHERE allocation_id = {$allocSuperSelf}")->fetchColumn();
    $superOtherEvent = $pdo->query("SELECT acknowledgment_role, acknowledged_by_employee_id, acknowledged_by_user_account_id FROM courier_cod_remittance_receipt_event WHERE allocation_id = {$alloc2a}")->fetch(PDO::FETCH_ASSOC);

    check(
        'Global System Administrator with active employee is strictly blocked from self-receipt (UI + 403) but can acknowledge another courier without attendance',
        $superEmpGet['status'] === 200
            && str_contains($superSelfRowHtml, 'Self-receipt blocked')
            && !str_contains($superSelfRowHtml, "/petstore/receptionist/remittances/allocations/{$allocSuperSelf}/receive")
            && $superSelfPost['status'] === 403
            && $superSelfEvents === 0
            && $superOtherPost['status'] === 302
            && ($superOtherEvent['acknowledgment_role'] ?? '') === 'receptionist'
            && (int)($superOtherEvent['acknowledged_by_employee_id'] ?? 0) === $superEmpId
            && (int)($superOtherEvent['acknowledged_by_user_account_id'] ?? 0) === $superEmpUid
    );

    // =========================================================================
    // 3. Individual Receipt Acknowledgment, Partial Batch Progress, & Async JSON Refresh
    // =========================================================================
    $post1a = $recClient->post("/petstore/receptionist/remittances/allocations/{$alloc1a}/receive", ['csrf_token' => $recCsrf]);
    $after1aPage = $recClient->get('/petstore/receptionist/remittances');
    $batch1After1aHtml = extractElementById($after1aPage['body'], "remittance-batch-{$remit1Id}");
    $alloc1aAfterHtml = extractElementById($after1aPage['body'], "allocation-row-{$alloc1a}");
    $alloc1bAfterHtml = extractElementById($after1aPage['body'], "allocation-row-{$alloc1b}");
    $dbBatch1After1a = (string)$pdo->query("SELECT remittance_status FROM courier_cod_remittance WHERE remittance_id = {$remit1Id}")->fetchColumn();
    $dbEvents1a = $pdo->query("SELECT acknowledgment_role, acknowledged_by_employee_id, acknowledged_by_user_account_id, acknowledged_at FROM courier_cod_remittance_receipt_event WHERE allocation_id = {$alloc1a}")->fetchAll(PDO::FETCH_ASSOC);

    check(
        'Acknowledging first allocation records one receptionist event (zero manager events), shows Received on row 1, Not received on row 2, and 1 of 2 received on batch',
        $post1a['status'] === 302
            && $post1a['location'] === '/petstore/receptionist/remittances'
            && $dbBatch1After1a === 'submitted'
            && count($dbEvents1a) === 1
            && $dbEvents1a[0]['acknowledgment_role'] === 'receptionist'
            && (int)$dbEvents1a[0]['acknowledged_by_employee_id'] === $recEmpId
            && (int)$dbEvents1a[0]['acknowledged_by_user_account_id'] === $recUid
            && !empty($dbEvents1a[0]['acknowledged_at'])
            && str_contains($batch1After1aHtml, '1 of 2 received')
            && str_contains($batch1After1aHtml, 'Not received')
            && str_contains($alloc1aAfterHtml, 'Received')
            && !str_contains($alloc1aAfterHtml, 'Received by')
            && !str_contains($alloc1aAfterHtml, "/petstore/receptionist/remittances/allocations/{$alloc1a}/receive")
            && str_contains($alloc1bAfterHtml, 'Not received')
            && str_contains($alloc1bAfterHtml, "/petstore/receptionist/remittances/allocations/{$alloc1b}/receive")
    );

    // Acknowledge second allocation via async JSON mutation -> verifies preserved async partial refresh
    $post1bAsync = $recClient->post(
        "/petstore/receptionist/remittances/allocations/{$alloc1b}/receive",
        ['csrf_token' => $recCsrf],
        ['X-PawCarino-Async: json', 'Accept: application/json', 'X-PawCarino-Current-Url: /petstore/receptionist/remittances']
    );
    $regionHtml1b = (string)($post1bAsync['json']['region_html'] ?? '');
    $batch1After1bHtml = extractElementById($regionHtml1b, "remittance-batch-{$remit1Id}");
    $dbBatch1After1b = (string)$pdo->query("SELECT remittance_status FROM courier_cod_remittance WHERE remittance_id = {$remit1Id}")->fetchColumn();
    $mgrEventCountBatch1 = (int)$pdo->query("SELECT COUNT(*) FROM courier_cod_remittance_receipt_event WHERE remittance_id = {$remit1Id} AND acknowledgment_role = 'business_manager'")->fetchColumn();

    check(
        'Async JSON acknowledgment of remaining allocation returns 200 JSON with refreshed region_html (2 of 2 received, Received badge) without auto-creating manager receipt',
        $post1bAsync['status'] === 200
            && ($post1bAsync['json']['ok'] ?? false) === true
            && str_contains($batch1After1bHtml, '2 of 2 received')
            && str_contains($batch1After1bHtml, 'Received')
            && !str_contains($batch1After1bHtml, 'Not received')
            && $dbBatch1After1b === 'submitted'
            && $mgrEventCountBatch1 === 0
    );

    // =========================================================================
    // 4. Duplicate / Idempotency Rejection, Legacy Closed Rejection, & Dual-Role Self-Receipt
    // =========================================================================
    $dupAsyncPost = $recClient->post(
        "/petstore/receptionist/remittances/allocations/{$alloc1a}/receive",
        ['csrf_token' => $recCsrf],
        ['X-PawCarino-Async: json', 'Accept: application/json']
    );
    $dupPrgPost = $recClient->post("/petstore/receptionist/remittances/allocations/{$alloc1a}/receive", ['csrf_token' => $recCsrf]);
    $afterDupPage = $recClient->get('/petstore/receptionist/remittances');
    $eventCountAfterDup = (int)$pdo->query("SELECT COUNT(*) FROM courier_cod_remittance_receipt_event WHERE allocation_id = {$alloc1a} AND acknowledgment_role = 'receptionist'")->fetchColumn();

    check(
        'Duplicate receipt POST returns 409 conflict in async JSON mode and flashes conflict on PRG without creating duplicate receipt events',
        $dupAsyncPost['status'] === 409
            && ($dupAsyncPost['json']['code'] ?? '') === 'conflict'
            && $dupPrgPost['status'] === 302
            && str_contains($afterDupPage['body'], 'already been acknowledged')
            && $eventCountAfterDup === 1
    );

    // BM-first allocation: Receptionist UI shows Not received without a Received button, and direct POST returns 409
    $bmFirstPage = $recClient->get('/petstore/receptionist/remittances');
    $bmFirstRowHtml = extractElementById($bmFirstPage['body'], "allocation-row-{$allocBmFirst}");
    $bmFirstRecPost = $recClient->post(
        "/petstore/receptionist/remittances/allocations/{$allocBmFirst}/receive",
        ['csrf_token' => $recCsrf],
        ['X-PawCarino-Async: json', 'Accept: application/json']
    );
    $bmFirstEvents = $pdo->query("SELECT acknowledgment_role, acknowledged_by_employee_id FROM courier_cod_remittance_receipt_event WHERE allocation_id = {$allocBmFirst}")->fetchAll(PDO::FETCH_ASSOC);
    check(
        'BM-first allocation keeps Receptionist state Not received, hides Received button, rejects POST /receive with 409 conflict, and leaves exactly one BM event and zero Receptionist events',
        str_contains($bmFirstRowHtml, 'Not received')
            && !str_contains($bmFirstRowHtml, "/petstore/receptionist/remittances/allocations/{$allocBmFirst}/receive")
            && $bmFirstRecPost['status'] === 409
            && ($bmFirstRecPost['json']['code'] ?? '') === 'conflict'
            && count($bmFirstEvents) === 1
            && ($bmFirstEvents[0]['acknowledgment_role'] ?? '') === 'business_manager'
            && (int)($bmFirstEvents[0]['acknowledged_by_employee_id'] ?? 0) === $bmEmpId
    );

    // Legacy completed/pending allocation: Receptionist UI shows Not received without a Received button,
    // direct POST returns 409 with zero Receptionist events, and Business Manager can still acknowledge.
    $legPendingRowHtml = extractElementById($bmFirstPage['body'], "allocation-row-{$allocLegPending}");
    $legPendingRecPost = $recClient->post(
        "/petstore/receptionist/remittances/allocations/{$allocLegPending}/receive",
        ['csrf_token' => $recCsrf],
        ['X-PawCarino-Async: json', 'Accept: application/json']
    );
    $legPendingEventsBeforeBm = (int)$pdo->query("SELECT COUNT(*) FROM courier_cod_remittance_receipt_event WHERE allocation_id = {$allocLegPending}")->fetchColumn();
    $legPendingBmAck = $paymentService->acknowledgeReceiptAsBusinessManager($allocLegPending, $bmUid);
    $legPendingEventsAfterBm = $pdo->query("SELECT acknowledgment_role, acknowledged_by_employee_id FROM courier_cod_remittance_receipt_event WHERE allocation_id = {$allocLegPending}")->fetchAll(PDO::FETCH_ASSOC);

    check(
        'Legacy completed/pending allocation stays Not received in Receptionist UI without Received button, rejects Receptionist POST (409, 0 events), and still allows Business Manager acknowledgment',
        str_contains($legPendingRowHtml, 'Not received')
            && !str_contains($legPendingRowHtml, "/petstore/receptionist/remittances/allocations/{$allocLegPending}/receive")
            && !str_contains($legPendingRowHtml, 'Handover')
            && !str_contains($legPendingRowHtml, 'Verification')
            && $legPendingRecPost['status'] === 409
            && ($legPendingRecPost['json']['code'] ?? '') === 'conflict'
            && $legPendingEventsBeforeBm === 0
            && $legPendingBmAck['manager_received'] === true
            && $legPendingBmAck['receptionist_received'] === false
            && count($legPendingEventsAfterBm) === 1
            && ($legPendingEventsAfterBm[0]['acknowledgment_role'] ?? '') === 'business_manager'
            && (int)($legPendingEventsAfterBm[0]['acknowledged_by_employee_id'] ?? 0) === $bmEmpId
    );

    // Historically closed legacy allocation rejects direct POST (409 in async JSON)
    $legPost = $recClient->post(
        "/petstore/receptionist/remittances/allocations/{$allocLeg}/receive",
        ['csrf_token' => $recCsrf],
        ['X-PawCarino-Async: json', 'Accept: application/json']
    );
    $legEventCnt = (int)$pdo->query("SELECT COUNT(*) FROM courier_cod_remittance_receipt_event WHERE allocation_id = {$allocLeg}")->fetchColumn();
    check(
        'Historically closed legacy allocation rejects POST /receive with 409 conflict and writes no receipt event',
        $legPost['status'] === 409 && $legEventCnt === 0
    );

    // Dual-role courier+receptionist attempting self-receipt across all source identities:
    //  (a) Batch courier ($allocSelf)
    //  (b) Payment collector ($allocCollectorSelf)
    //  (c) Delivery assignee ($allocDeliverySelf)
    //  (d) Linked user_account_id via distinct employee_id ($allocLinkedUserSelf)
    $dualClient = new ReceptionistRemitTestClient($baseUrl);
    $dualClient->staffLogin($dualEmail, $pwPlain);
    $dualGet = $dualClient->get('/petstore/receptionist/remittances');
    $selfRowHtml = extractElementById($dualGet['body'], "allocation-row-{$allocSelf}");
    $collectorSelfRowHtml = extractElementById($dualGet['body'], "allocation-row-{$allocCollectorSelf}");
    $deliverySelfRowHtml = extractElementById($dualGet['body'], "allocation-row-{$allocDeliverySelf}");
    $linkedUserSelfRowHtml = extractElementById($dualGet['body'], "allocation-row-{$allocLinkedUserSelf}");
    $dualCsrf = $dualClient->extractCsrf($dualGet['body']);

    $selfPost = $dualClient->post("/petstore/receptionist/remittances/allocations/{$allocSelf}/receive", ['csrf_token' => $dualCsrf]);
    $collectorSelfPost = $dualClient->post("/petstore/receptionist/remittances/allocations/{$allocCollectorSelf}/receive", ['csrf_token' => $dualCsrf]);
    $deliverySelfPost = $dualClient->post("/petstore/receptionist/remittances/allocations/{$allocDeliverySelf}/receive", ['csrf_token' => $dualCsrf]);
    $linkedUserSelfPost = $dualClient->post("/petstore/receptionist/remittances/allocations/{$allocLinkedUserSelf}/receive", ['csrf_token' => $dualCsrf]);

    $selfEventCnt = (int)$pdo->query("SELECT COUNT(*) FROM courier_cod_remittance_receipt_event WHERE allocation_id IN ({$allocSelf}, {$allocCollectorSelf}, {$allocDeliverySelf}, {$allocLinkedUserSelf})")->fetchColumn();

    // Unrelated authorized Receptionist ($recClient) MUST still see the Received button on all four allocations
    $recSelfCheckPage = $recClient->get('/petstore/receptionist/remittances');
    $recCourierRowHtml = extractElementById($recSelfCheckPage['body'], "allocation-row-{$allocSelf}");
    $recCollectorRowHtml = extractElementById($recSelfCheckPage['body'], "allocation-row-{$allocCollectorSelf}");
    $recDeliveryRowHtml = extractElementById($recSelfCheckPage['body'], "allocation-row-{$allocDeliverySelf}");
    $recLinkedUserRowHtml = extractElementById($recSelfCheckPage['body'], "allocation-row-{$allocLinkedUserSelf}");

    check(
        'Dual-role courier+receptionist sees Self-receipt blocked (no Received button) and gets 403 on POST with 0 events for courier, collector, delivery-assignee, and linked-user cases',
        $dualGet['status'] === 200
            && str_contains($selfRowHtml, 'Self-receipt blocked')
            && !str_contains($selfRowHtml, "/petstore/receptionist/remittances/allocations/{$allocSelf}/receive")
            && str_contains($collectorSelfRowHtml, 'Self-receipt blocked')
            && !str_contains($collectorSelfRowHtml, "/petstore/receptionist/remittances/allocations/{$allocCollectorSelf}/receive")
            && str_contains($deliverySelfRowHtml, 'Self-receipt blocked')
            && !str_contains($deliverySelfRowHtml, "/petstore/receptionist/remittances/allocations/{$allocDeliverySelf}/receive")
            && str_contains($linkedUserSelfRowHtml, 'Self-receipt blocked')
            && !str_contains($linkedUserSelfRowHtml, "/petstore/receptionist/remittances/allocations/{$allocLinkedUserSelf}/receive")
            && $selfPost['status'] === 403
            && $collectorSelfPost['status'] === 403
            && $deliverySelfPost['status'] === 403
            && $linkedUserSelfPost['status'] === 403
            && $selfEventCnt === 0
    );

    check(
        'Unrelated authorized Receptionist still sees the green Received button on allocations blocked for courier, collector, delivery-assignee, and linked-user actors',
        str_contains($recCourierRowHtml, "/petstore/receptionist/remittances/allocations/{$allocSelf}/receive")
            && str_contains($recCollectorRowHtml, "/petstore/receptionist/remittances/allocations/{$allocCollectorSelf}/receive")
            && str_contains($recDeliveryRowHtml, "/petstore/receptionist/remittances/allocations/{$allocDeliverySelf}/receive")
            && str_contains($recLinkedUserRowHtml, "/petstore/receptionist/remittances/allocations/{$allocLinkedUserSelf}/receive")
    );

    // Old /complete endpoint is retired (404)
    $oldCompletePost = $recClient->post("/petstore/receptionist/remittances/allocations/{$alloc1a}/complete", ['csrf_token' => $recCsrf]);
    check(
        'Retired /petstore/receptionist/remittances/allocations/{id}/complete route returns 404',
        $oldCompletePost['status'] === 404
    );

    // =========================================================================
    // 5. Preservation of Existing Receptionist Orders Functionality
    // =========================================================================
    $recOrdersPage = $recClient->get('/petstore/receptionist/orders');
    check(
        'Existing Receptionist Orders page remains accessible and displays today completed orders without regression',
        $recOrdersPage['status'] === 200
            && str_contains($recOrdersPage['body'], '<h1>Orders</h1>')
            && str_contains($recOrdersPage['body'], "#ORD-{$ord1['order_id']}")
    );

    echo "\n====================================================================\n";
    echo "PET STORE RECEPTIONIST REMITTANCES RESULTS: {$passed} PASSED, {$failed} FAILED\n";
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
        if ($cleanup['attendance']) {
            $pdo->exec('DELETE FROM employee_attendance WHERE attendance_id IN (' . implode(',', array_map('intval', $cleanup['attendance'])) . ')');
        }
        if ($cleanup['attendance_requests']) {
            $pdo->exec('DELETE FROM employee_attendance_request WHERE request_id IN (' . implode(',', array_map('intval', $cleanup['attendance_requests'])) . ')');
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
