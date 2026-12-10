<?php
declare(strict_types=1);

/**
 * PawCariño — Stage 1: COD Remittance Independent Receipt-Acknowledgment Service Verification Suite
 *
 * Targets only the explicitly allowlisted disposable test database (vetgrpet_test).
 * Requires Migration 045 (`045_cod_remittance_receipt_acknowledgments.sql`) to be applied on vetgrpet_test.
 *
 * Verifies:
 *  1. Schema invariants: append-only `courier_cod_remittance_receipt_event` and
 *     `courier_cod_remittance_legacy_lifecycle` exist; obsolete allocation lifecycle columns
 *     (`handover_status`, `verification_status`, etc.) and `business_settings.auto_verify_cod_remittance`
 *     are absent.
 *  2. Independent Receptionist receipt acknowledgment records employee, user_account, and UTC timestamp
 *     in `courier_cod_remittance_receipt_event`, writes `audit_log`, and does NOT auto-create a
 *     Business Manager receipt event.
 *  3. Independent Business Manager receipt acknowledgment records employee, user_account, and UTC timestamp,
 *     does NOT auto-create a Receptionist receipt event, and transitions batch header to `'received'`
 *     only once all open active allocations have a Business Manager receipt event (keeping legacy
 *     `verified_*` header columns NULL).
 *  4. Ordering rules: Receptionist-first followed by Business Manager succeeds, whereas
 *     Business Manager-first blocks subsequent Receptionist acknowledgment with ERR_CONFLICT (409)
 *     while keeping Receptionist state Not received (zero fabricated events), and
 *     `fetchRemittanceBatches()` exposes consistent receipt states without custody inference.
 *  5. Strict self-receipt prohibition for EVERY actor — including dual-role employees AND
 *     Global System Administrators who submitted the remittance (403 ERR_FORBIDDEN).
 *  6. Role, business-unit, account, employee, and System Admin authorization guards.
 *  7. Concurrency & idempotency protection: duplicate role acknowledgments and DB unique-constraint
 *     (`uk_cod_receipt_alloc_role`) races fail with ERR_CONFLICT (409) without partial mutation.
 *  8. Historically closed legacy archive records (`is_historically_closed = 1` or legacy `'verified'` batch)
 *     remain strictly read-only without fabricating receipt events, while open legacy rows (`is_historically_closed = 0`)
 *     preserve archive data and accept genuine new receipt acknowledgments.
 *  9. Full transaction rollback on mid-transaction failure (no orphaned receipt event or audit row).
 * 10. Customer order status, customer payment status, COD collection metadata, and allocation amounts remain untouched.
 */

require_once dirname(__DIR__) . '/app/bootstrap.php';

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

final class S3c2FaultInjector
{
    public ?Closure $beforeExecute = null;
}

final class S3c2FailureInjectingStatement extends PDOStatement
{
    private S3c2FaultInjector $injector;

    protected function __construct(S3c2FaultInjector $injector)
    {
        $this->injector = $injector;
    }

    public function execute(?array $params = null): bool
    {
        if ($this->injector->beforeExecute !== null) {
            ($this->injector->beforeExecute)($this->queryString, $params);
        }
        return parent::execute($params);
    }
}

$openIsolatedPdo = static function (): PDO {
    require APP_ROOT . '/config/database.php';
    /** @var PDO $pdo */
    return $pdo;
};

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

$unitId = OrderPaymentService::PET_STORE_UNIT_ID; // 1
$reservationService = new OrderReservationService($pdo);
$paymentService = new OrderPaymentService($pdo);
$suffix = bin2hex(random_bytes(4));

$cleanup = [
    'remittances' => [],
    'orders' => [],
    'products' => [],
    'branches' => [],
    'customers' => [],
    'employees' => [],
    'users' => [],
    'business_units' => [],
];

try {
    // =========================================================================
    // 0. Schema Foundation Check (Migration 045 archive-and-drop invariants)
    // =========================================================================
    $hasReceiptEventTbl = (int)$pdo->query(
        "SELECT COUNT(*) FROM information_schema.TABLES
         WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'courier_cod_remittance_receipt_event'"
    )->fetchColumn() === 1;
    $hasLegacyArchiveTbl = (int)$pdo->query(
        "SELECT COUNT(*) FROM information_schema.TABLES
         WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'courier_cod_remittance_legacy_lifecycle'"
    )->fetchColumn() === 1;
    $legacyColsRemaining = (int)$pdo->query(
        "SELECT COUNT(*) FROM information_schema.COLUMNS
         WHERE TABLE_SCHEMA = DATABASE()
           AND TABLE_NAME = 'courier_cod_remittance_allocation'
           AND COLUMN_NAME IN ('handover_status','completed_by_employee_id','completed_at','verification_status','verified_by_employee_id','verified_at','verification_mode')"
    )->fetchColumn();
    $autoVerifyColRemaining = (int)$pdo->query(
        "SELECT COUNT(*) FROM information_schema.COLUMNS
         WHERE TABLE_SCHEMA = DATABASE()
           AND TABLE_NAME = 'business_settings'
           AND COLUMN_NAME = 'auto_verify_cod_remittance'"
    )->fetchColumn();

    check(
        'Migration 045 schema invariants hold: receipt_event + legacy archive exist, obsolete allocation columns and auto_verify_cod_remittance are dropped',
        $hasReceiptEventTbl && $hasLegacyArchiveTbl && $legacyColsRemaining === 0 && $autoVerifyColRemaining === 0,
        "event={$hasReceiptEventTbl} archive={$hasLegacyArchiveTbl} legacyCols={$legacyColsRemaining} autoVerify={$autoVerifyColRemaining}"
    );

    // Foreign unit for cross-unit isolation checks
    $pdo->exec("INSERT INTO business_unit (business_unit_name, business_unit_status) VALUES ('ChkS3C2 Foreign Unit {$suffix}', 'active')");
    $foreignUnitId = (int)$pdo->lastInsertId();
    $cleanup['business_units'][] = $foreignUnitId;

    $pdo->exec("INSERT INTO branch (business_unit_id, branch_name, branch_status) VALUES ({$unitId}, 'ChkS3C2 Pet Store Branch {$suffix}', 'active')");
    $branchId = (int)$pdo->lastInsertId();
    $cleanup['branches'][] = $branchId;

    $roleIds = [];
    foreach (['DELIVERY_PERSONNEL', 'RECEPTIONIST', 'BUSINESS_MANAGER'] as $rName) {
        $rId = (int)$pdo->query("SELECT role_id FROM role WHERE role_name = '{$rName}' LIMIT 1")->fetchColumn();
        if ($rId <= 0) {
            throw new RuntimeException("Required role {$rName} missing in database.");
        }
        $roleIds[$rName] = $rId;
    }

    $createStaff = static function (
        string $tag,
        int $empUnitId,
        array $unitRoles,
        string $empStatus = 'active',
        string $accStatus = 'active',
        int $isSuperAdmin = 0
    ) use ($pdo, $suffix, $roleIds, &$cleanup): array {
        $email = "s3c2_{$tag}_{$suffix}@test.invalid";
        $pdo->prepare('INSERT INTO user_account (email, password_hash, account_status, is_super_admin) VALUES (?, ?, ?, ?)')
            ->execute([$email, 'hash', $accStatus, $isSuperAdmin]);
        $uid = (int)$pdo->lastInsertId();
        $cleanup['users'][] = $uid;

        $empId = 0;
        if ($empUnitId > 0) {
            $pdo->prepare(
                'INSERT INTO employee (user_account_id, business_unit_id, first_name, last_name, position, employee_status)
                 VALUES (?, ?, ?, ?, ?, ?)'
            )->execute([$uid, $empUnitId, 'S3C2', $tag, $tag, $empStatus]);
            $empId = (int)$pdo->lastInsertId();
            $cleanup['employees'][] = $empId;
        }

        foreach ($unitRoles as [$rName, $rUnitId]) {
            if (!isset($roleIds[$rName])) {
                continue;
            }
            $pdo->prepare('INSERT INTO account_role (user_account_id, role_id, business_unit_id) VALUES (?, ?, ?)')
                ->execute([$uid, $roleIds[$rName], $rUnitId]);
        }

        return [$uid, $empId];
    };

    // Customer
    $pdo->prepare('INSERT INTO user_account (email, password_hash, account_status) VALUES (?, ?, ?)')
        ->execute(["s3c2_cust_{$suffix}@test.invalid", 'hash', 'active']);
    $custUid = (int)$pdo->lastInsertId();
    $cleanup['users'][] = $custUid;
    $pdo->prepare('INSERT INTO customer (user_account_id, first_name, last_name) VALUES (?, ?, ?)')
        ->execute([$custUid, 'S3C2', 'Customer']);
    $custId = (int)$pdo->lastInsertId();
    $cleanup['customers'][] = $custId;

    // Staff actors
    [$courierUid, $courierEmpId] = $createStaff('courier_dual', $unitId, [
        ['DELIVERY_PERSONNEL', $unitId],
        ['RECEPTIONIST', $unitId],
        ['BUSINESS_MANAGER', $unitId],
    ]);
    [$courierOnlyUid, $courierOnlyEmpId] = $createStaff('courier_only', $unitId, [
        ['DELIVERY_PERSONNEL', $unitId],
    ]);
    [$rec1Uid, $rec1EmpId] = $createStaff('rec1', $unitId, [
        ['RECEPTIONIST', $unitId],
    ]);
    [$rec2Uid, $rec2EmpId] = $createStaff('rec2', $unitId, [
        ['RECEPTIONIST', $unitId],
    ]);
    [$bm1Uid, $bm1EmpId] = $createStaff('bm1', $unitId, [
        ['BUSINESS_MANAGER', $unitId],
    ]);
    [$bm2Uid, $bm2EmpId] = $createStaff('bm2', $unitId, [
        ['BUSINESS_MANAGER', $unitId],
    ]);
    [$foreignStaffUid] = $createStaff('foreign_staff', $foreignUnitId, [
        ['RECEPTIONIST', $unitId],
        ['BUSINESS_MANAGER', $unitId],
        ['RECEPTIONIST', $foreignUnitId],
        ['BUSINESS_MANAGER', $foreignUnitId],
    ]);
    [$inactiveEmpUid] = $createStaff('inactive_emp', $unitId, [
        ['RECEPTIONIST', $unitId],
        ['BUSINESS_MANAGER', $unitId],
    ], 'inactive', 'active');
    [$inactiveAccUid] = $createStaff('inactive_acc', $unitId, [
        ['RECEPTIONIST', $unitId],
        ['BUSINESS_MANAGER', $unitId],
    ], 'active', 'inactive');
    [$superNoEmpUid] = $createStaff('super_no_emp', 0, [], 'active', 'active', 1);
    [$superEmpUid, $superEmpId] = $createStaff('super_emp', $unitId, [], 'active', 'active', 1);

    // Product & Inventory
    $pdo->prepare("INSERT INTO product (product_name, product_category, sku) VALUES (?, 'Food', ?)")
        ->execute(["S3C2 Kibble {$suffix}", "SKU-S3C2-{$suffix}"]);
    $prodId = (int)$pdo->lastInsertId();
    $cleanup['products'][] = $prodId;
    $pdo->prepare("INSERT INTO business_product (business_unit_id, product_id, selling_price, requires_batch_tracking, product_status) VALUES (?, ?, 50.00, 0, 'active')")
        ->execute([$unitId, $prodId]);
    $bpId = (int)$pdo->lastInsertId();
    $pdo->prepare('INSERT INTO inventory (business_product_id, on_hand, committed, in_transit) VALUES (?, 500, 0, 0)')
        ->execute([$bpId]);

    /**
     * Create a completed delivery order with confirmed courier_cod payment.
     * Cleans any auto-created single-order remittance when `$forCustomBatch` is true so multi-allocation
     * batches can be assembled cleanly via `submitCourierCodRemittance()`.
     *
     * @return array{order_id:int, payment_id:int, auto_remittance_id:?int}
     */
    $createCollectedDeliveryOrder = static function (
        string $subtotal,
        string $fee,
        ?int $overrideCourierEmpId = null,
        ?int $overrideCourierUid = null,
        bool $forCustomBatch = true
    ) use (
        $pdo,
        $unitId,
        $branchId,
        $custId,
        $bpId,
        $courierEmpId,
        $courierUid,
        $rec1Uid,
        $reservationService,
        $paymentService,
        &$cleanup
    ): array {
        $cEmpId = $overrideCourierEmpId ?? $courierEmpId;
        $cUid = $overrideCourierUid ?? $courierUid;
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

        $reservationService->confirmDeliveryOrderAndReserve($orderId, $unitId, $rec1Uid);
        $reservationService->markDeliveryOrderProcessing($orderId, $unitId, $rec1Uid);
        $reservationService->dispatchDeliveryOrder($orderId, $unitId, $cEmpId, $cUid);

        $autoRemitId = null;
        $reservationService->completeDeliveryOrder(
            $orderId,
            $unitId,
            $cEmpId,
            $cUid,
            static function () use ($paymentService, $orderId, $unitId, $cEmpId, $cUid, &$autoRemitId): void {
                $colRes = $paymentService->collectDeliveryCodInTransaction($orderId, $unitId, $cEmpId, $cUid);
                if (!empty($colRes['remittance_id'])) {
                    $autoRemitId = (int)$colRes['remittance_id'];
                }
            }
        );

        if ($autoRemitId !== null && $forCustomBatch) {
            $pdo->exec("DELETE FROM audit_log WHERE target_type = 'courier_cod_remittance' AND target_id = {$autoRemitId}");
            $pdo->exec("DELETE FROM courier_cod_remittance_allocation WHERE remittance_id = {$autoRemitId}");
            $pdo->exec("DELETE FROM courier_cod_remittance WHERE remittance_id = {$autoRemitId}");
            $autoRemitId = null;
        } elseif ($autoRemitId !== null) {
            $cleanup['remittances'][] = $autoRemitId;
        }

        return ['order_id' => $orderId, 'payment_id' => $paymentId, 'auto_remittance_id' => $autoRemitId];
    };

    $createSubmittedBatch = static function (array $paymentIds, ?int $overrideCourierEmpId = null, ?int $overrideCourierUid = null) use (
        $pdo,
        $unitId,
        $courierEmpId,
        $courierUid,
        $paymentService,
        &$cleanup
    ): array {
        $res = $paymentService->submitCourierCodRemittance(
            $unitId,
            $overrideCourierEmpId ?? $courierEmpId,
            $overrideCourierUid ?? $courierUid,
            $paymentIds
        );
        $remitId = (int)$res['remittance_id'];
        $cleanup['remittances'][] = $remitId;

        $stmt = $pdo->prepare('SELECT allocation_id FROM courier_cod_remittance_allocation WHERE remittance_id = ? ORDER BY allocation_id ASC');
        $stmt->execute([$remitId]);
        $allocIds = array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));

        return ['remittance_id' => $remitId, 'remittance_reference' => (string)$res['remittance_reference'], 'allocation_ids' => $allocIds];
    };

    $expectCode = static function (callable $fn, int $expectedCode): bool {
        try {
            $fn();
            return false;
        } catch (RuntimeException $e) {
            return $e->getCode() === $expectedCode;
        }
    };

    // =========================================================================
    // 1. Independent Receptionist & Business Manager Receipt Acknowledgments
    //    (Receptionist-first ordering; zero auto-acknowledgment between roles)
    // =========================================================================
    $oA1 = $createCollectedDeliveryOrder('100.00', '50.00');
    $oA2 = $createCollectedDeliveryOrder('150.00', '50.00');
    $batchA = $createSubmittedBatch([$oA1['payment_id'], $oA2['payment_id']]);
    [$allocA1, $allocA2] = $batchA['allocation_ids'];
    $remitA = $batchA['remittance_id'];

    $resRecA1 = $paymentService->acknowledgeReceiptAsReceptionist($allocA1, $rec1Uid);
    $eventsA1 = $pdo->query("SELECT * FROM courier_cod_remittance_receipt_event WHERE allocation_id = {$allocA1}")->fetchAll(PDO::FETCH_ASSOC);
    $hdrAfterRecA1 = $pdo->query("SELECT remittance_status, verified_total, verified_by_employee_id, verified_at FROM courier_cod_remittance WHERE remittance_id = {$remitA}")->fetch(PDO::FETCH_ASSOC);
    $auditRecA1 = $pdo->query("SELECT action_code, actor_user_id, affected_employee_id FROM audit_log WHERE target_type = 'courier_cod_remittance_allocation' AND target_id = {$allocA1} ORDER BY audit_id DESC LIMIT 1")->fetch(PDO::FETCH_ASSOC);

    check(
        'Receptionist receipt acknowledgment writes one receptionist event (employee+user+timestamp), logs audit, does NOT create a manager event, and leaves batch submitted',
        count($eventsA1) === 1
            && $eventsA1[0]['acknowledgment_role'] === 'receptionist'
            && (int)$eventsA1[0]['acknowledged_by_employee_id'] === $rec1EmpId
            && (int)$eventsA1[0]['acknowledged_by_user_account_id'] === $rec1Uid
            && !empty($eventsA1[0]['acknowledged_at'])
            && $resRecA1['receptionist_received'] === true
            && $resRecA1['manager_received'] === false
            && $hdrAfterRecA1['remittance_status'] === 'submitted'
            && $hdrAfterRecA1['verified_total'] === null
            && $hdrAfterRecA1['verified_by_employee_id'] === null
            && $hdrAfterRecA1['verified_at'] === null
            && ($auditRecA1['action_code'] ?? '') === 'petstore_receptionist.cod_remittance_received'
            && (int)($auditRecA1['actor_user_id'] ?? 0) === $rec1Uid
            && (int)($auditRecA1['affected_employee_id'] ?? 0) === $rec1EmpId
    );

    // Business Manager acknowledges allocA1 -> both roles recorded independently; batch stays 'submitted' while allocA2 lacks manager receipt
    $resBmA1 = $paymentService->acknowledgeReceiptAsBusinessManager($allocA1, $bm1Uid);
    $hdrAfterBmA1 = $pdo->query("SELECT remittance_status, verified_total, verified_by_employee_id, verified_at FROM courier_cod_remittance WHERE remittance_id = {$remitA}")->fetch(PDO::FETCH_ASSOC);

    // Business Manager acknowledges allocA2 directly (WITHOUT Receptionist acknowledging allocA2) -> does NOT auto-create receptionist event, transitions batch to 'received'
    $resBmA2 = $paymentService->acknowledgeReceiptAsBusinessManager($allocA2, $bm2Uid);
    $eventsA2 = $pdo->query("SELECT * FROM courier_cod_remittance_receipt_event WHERE allocation_id = {$allocA2}")->fetchAll(PDO::FETCH_ASSOC);
    $hdrAfterBmA2 = $pdo->query("SELECT remittance_status, verified_total, verified_by_employee_id, verified_at FROM courier_cod_remittance WHERE remittance_id = {$remitA}")->fetch(PDO::FETCH_ASSOC);

    check(
        'Manager receipt acknowledgment is independent (never auto-creates Receptionist event) and transitions batch to received once all open allocations have manager receipt',
        $resBmA1['receptionist_received'] === true
            && $resBmA1['manager_received'] === true
            && $resBmA1['manager_acknowledged_by_employee_id'] === $bm1EmpId
            && $hdrAfterBmA1['remittance_status'] === 'submitted'
            && count($eventsA2) === 1
            && $eventsA2[0]['acknowledgment_role'] === 'business_manager'
            && (int)$eventsA2[0]['acknowledged_by_employee_id'] === $bm2EmpId
            && $resBmA2['receptionist_received'] === false
            && $resBmA2['manager_received'] === true
            && $hdrAfterBmA2['remittance_status'] === 'received'
            && $hdrAfterBmA2['verified_total'] === null
            && $hdrAfterBmA2['verified_by_employee_id'] === null
            && $hdrAfterBmA2['verified_at'] === null
    );

    // BM-first rule: once Business Manager has acknowledged allocA2, Receptionist must be blocked (409 ERR_CONFLICT)
    // and Receptionist state must remain Not received with zero fabricated Receptionist events.
    $recAfterBmBlocked = $expectCode(
        fn() => $paymentService->acknowledgeReceiptAsReceptionist($allocA2, $rec2Uid),
        OrderPaymentService::ERR_CONFLICT
    );
    $eventsA2AfterAttempt = $pdo->query("SELECT acknowledgment_role, acknowledged_by_employee_id FROM courier_cod_remittance_receipt_event WHERE allocation_id = {$allocA2}")->fetchAll(PDO::FETCH_ASSOC);
    $fetchedBatchesA = $paymentService->fetchRemittanceBatches($unitId, $batchA['remittance_reference']);
    $fetchedA = $fetchedBatchesA[0] ?? null;
    $fetchedAllocsById = [];
    if ($fetchedA !== null) {
        foreach ($fetchedA['allocations'] as $fa) {
            $fetchedAllocsById[(int)$fa['allocation_id']] = $fa;
        }
    }
    $fa1 = $fetchedAllocsById[$allocA1] ?? null;
    $fa2 = $fetchedAllocsById[$allocA2] ?? null;

    check(
        'BM-first blocks subsequent Receptionist acknowledgment with ERR_CONFLICT (409), keeps exactly one BM event, zero Receptionist events, and preserves Receptionist-first + consistent read model',
        $recAfterBmBlocked
            && count($eventsA2AfterAttempt) === 1
            && ($eventsA2AfterAttempt[0]['acknowledgment_role'] ?? '') === 'business_manager'
            && (int)($eventsA2AfterAttempt[0]['acknowledged_by_employee_id'] ?? 0) === $bm2EmpId
            && $fetchedA !== null
            && $fa1 !== null
            && $fa1['receptionist_received'] === true
            && $fa1['manager_received'] === true
            && $fa2 !== null
            && $fa2['manager_received'] === true
            && $fa2['receptionist_received'] === false
            && $fa2['receptionist_acknowledged_by_employee_id'] === null
            && $fa2['receptionist_acknowledged_at'] === null
            && (int)$fetchedA['receptionist_received_count'] === 1
            && (int)$fetchedA['receptionist_not_received_count'] === 1
            && (int)$fetchedA['manager_received_count'] === 2
            && (int)$fetchedA['manager_not_received_count'] === 0
            && $fetchedA['is_historically_closed'] === false
    );

    // =========================================================================
    // 2. Strict Self-Receipt Prevention (Regular Dual-Role AND Global System Admin)
    //    + Role, Unit, Account, and Employee Authorization Guards
    // =========================================================================
    $oF1 = $createCollectedDeliveryOrder('130.00', '40.00');
    $batchF = $createSubmittedBatch([$oF1['payment_id']]);
    [$allocF1] = $batchF['allocation_ids'];

    // Dual-role courier holding RECEPTIONIST + BUSINESS_MANAGER cannot acknowledge own remittance
    $selfRecBlocked = $expectCode(fn() => $paymentService->acknowledgeReceiptAsReceptionist($allocF1, $courierUid), OrderPaymentService::ERR_FORBIDDEN);
    $selfBmBlocked = $expectCode(fn() => $paymentService->acknowledgeReceiptAsBusinessManager($allocF1, $courierUid), OrderPaymentService::ERR_FORBIDDEN);

    // Global System Administrator who submitted a remittance MUST ALSO be blocked from self-receipt (no bypass!)
    $oSuperSelf = $createCollectedDeliveryOrder('115.00', '35.00', $superEmpId, $superEmpUid);
    $batchSuperSelf = $createSubmittedBatch([$oSuperSelf['payment_id']], $superEmpId, $superEmpUid);
    [$allocSuperSelf] = $batchSuperSelf['allocation_ids'];

    $superSelfRecBlocked = $expectCode(fn() => $paymentService->acknowledgeReceiptAsReceptionist($allocSuperSelf, $superEmpUid), OrderPaymentService::ERR_FORBIDDEN);
    $superSelfBmBlocked = $expectCode(fn() => $paymentService->acknowledgeReceiptAsBusinessManager($allocSuperSelf, $superEmpUid), OrderPaymentService::ERR_FORBIDDEN);

    // Role / unit / inactive / unlinked System Admin guards
    $bmCallingRecBlocked = $expectCode(fn() => $paymentService->acknowledgeReceiptAsReceptionist($allocF1, $bm1Uid), OrderPaymentService::ERR_FORBIDDEN);
    $recCallingBmBlocked = $expectCode(fn() => $paymentService->acknowledgeReceiptAsBusinessManager($allocF1, $rec1Uid), OrderPaymentService::ERR_FORBIDDEN);
    $courierOnlyBlocked = $expectCode(fn() => $paymentService->acknowledgeReceiptAsReceptionist($allocF1, $courierOnlyUid), OrderPaymentService::ERR_FORBIDDEN)
        && $expectCode(fn() => $paymentService->acknowledgeReceiptAsBusinessManager($allocF1, $courierOnlyUid), OrderPaymentService::ERR_FORBIDDEN);
    $foreignEmpBlocked = $expectCode(fn() => $paymentService->acknowledgeReceiptAsReceptionist($allocF1, $foreignStaffUid), OrderPaymentService::ERR_FORBIDDEN)
        && $expectCode(fn() => $paymentService->acknowledgeReceiptAsBusinessManager($allocF1, $foreignStaffUid), OrderPaymentService::ERR_FORBIDDEN);
    $inactiveEmpBlocked = $expectCode(fn() => $paymentService->acknowledgeReceiptAsReceptionist($allocF1, $inactiveEmpUid), OrderPaymentService::ERR_FORBIDDEN)
        && $expectCode(fn() => $paymentService->acknowledgeReceiptAsBusinessManager($allocF1, $inactiveEmpUid), OrderPaymentService::ERR_FORBIDDEN);
    $inactiveAccBlocked = $expectCode(fn() => $paymentService->acknowledgeReceiptAsReceptionist($allocF1, $inactiveAccUid), OrderPaymentService::ERR_FORBIDDEN)
        && $expectCode(fn() => $paymentService->acknowledgeReceiptAsBusinessManager($allocF1, $inactiveAccUid), OrderPaymentService::ERR_FORBIDDEN);
    $superNoEmpBlocked = $expectCode(fn() => $paymentService->acknowledgeReceiptAsReceptionist($allocF1, $superNoEmpUid), OrderPaymentService::ERR_FORBIDDEN)
        && $expectCode(fn() => $paymentService->acknowledgeReceiptAsBusinessManager($allocF1, $superNoEmpUid), OrderPaymentService::ERR_FORBIDDEN);
    $foreignUnitArgBlocked = $expectCode(fn() => $paymentService->acknowledgeReceiptAsReceptionist($allocF1, $rec1Uid, $foreignUnitId), OrderPaymentService::ERR_FORBIDDEN)
        && $expectCode(fn() => $paymentService->acknowledgeReceiptAsBusinessManager($allocF1, $bm1Uid, $foreignUnitId), OrderPaymentService::ERR_FORBIDDEN);

    // Active Global System Admin with employee record CAN acknowledge another courier's remittance
    $superOtherRec = $paymentService->acknowledgeReceiptAsReceptionist($allocF1, $superEmpUid);

    check(
        'Self-receipt is blocked (403) for BOTH dual-role couriers and Global System Administrators; unauthorized/cross-unit/inactive/unlinked actors are rejected; System Admin with employee can acknowledge other couriers',
        $selfRecBlocked
            && $selfBmBlocked
            && $superSelfRecBlocked
            && $superSelfBmBlocked
            && $bmCallingRecBlocked
            && $recCallingBmBlocked
            && $courierOnlyBlocked
            && $foreignEmpBlocked
            && $inactiveEmpBlocked
            && $inactiveAccBlocked
            && $superNoEmpBlocked
            && $foreignUnitArgBlocked
            && $superOtherRec['receptionist_received'] === true
            && $superOtherRec['acknowledged_by_employee_id'] === $superEmpId
    );

    // =========================================================================
    // 3. Concurrency, Idempotency & DB Unique Constraint Protection (409)
    // =========================================================================
    $dupRecSameActorBlocked = $expectCode(fn() => $paymentService->acknowledgeReceiptAsReceptionist($allocF1, $superEmpUid), OrderPaymentService::ERR_CONFLICT);
    $dupRecOtherActorBlocked = $expectCode(fn() => $paymentService->acknowledgeReceiptAsReceptionist($allocF1, $rec2Uid), OrderPaymentService::ERR_CONFLICT);

    $paymentService->acknowledgeReceiptAsBusinessManager($allocF1, $bm1Uid);
    $dupBmOtherActorBlocked = $expectCode(fn() => $paymentService->acknowledgeReceiptAsBusinessManager($allocF1, $bm2Uid), OrderPaymentService::ERR_CONFLICT);

    // Simulate a concurrent race hitting uk_cod_receipt_alloc_role right before INSERT executes
    $oRace = $createCollectedDeliveryOrder('95.00', '25.00');
    $batchRace = $createSubmittedBatch([$oRace['payment_id']]);
    [$allocRace] = $batchRace['allocation_ids'];

    $raceInjector = new S3c2FaultInjector();
    $racePdo = $openIsolatedPdo();
    $racePdo->setAttribute(PDO::ATTR_STATEMENT_CLASS, [S3c2FailureInjectingStatement::class, [$raceInjector]]);
    $raceService = new OrderPaymentService($racePdo);

    $raceInjector->beforeExecute = static function (string $sql) use ($racePdo, $allocRace, $batchRace, $unitId, $rec2EmpId, $rec2Uid): void {
        if (str_contains($sql, 'INSERT INTO courier_cod_remittance_receipt_event')) {
            $racePdo->exec(
                "INSERT INTO courier_cod_remittance_receipt_event
                 (allocation_id, remittance_id, business_unit_id, acknowledgment_role,
                  acknowledged_by_employee_id, acknowledged_by_user_account_id, acknowledged_at)
                 VALUES ({$allocRace}, {$batchRace['remittance_id']}, {$unitId}, 'receptionist', {$rec2EmpId}, {$rec2Uid}, UTC_TIMESTAMP())"
            );
        }
    };
    $concurrentRaceConflict = false;
    try {
        $raceService->acknowledgeReceiptAsReceptionist($allocRace, $rec1Uid);
    } catch (RuntimeException $e) {
        $concurrentRaceConflict = $e->getCode() === OrderPaymentService::ERR_CONFLICT;
    } finally {
        $raceInjector->beforeExecute = null;
        $racePdo = null;
    }
    $raceEventsAfterRollback = (int)$pdo->query("SELECT COUNT(*) FROM courier_cod_remittance_receipt_event WHERE allocation_id = {$allocRace}")->fetchColumn();

    check(
        'Duplicate acknowledgments and DB unique-constraint (uk_cod_receipt_alloc_role) races return ERR_CONFLICT (409) without partial writes',
        $dupRecSameActorBlocked
            && $dupRecOtherActorBlocked
            && $dupBmOtherActorBlocked
            && $concurrentRaceConflict
            && $raceEventsAfterRollback === 0
    );

    // =========================================================================
    // 4. Historically Closed Legacy Records Remain Read-Only (No Fabricated Events)
    // =========================================================================
    $oLegClosed = $createCollectedDeliveryOrder('85.00', '25.00');
    $batchLegClosed = $createSubmittedBatch([$oLegClosed['payment_id']]);
    [$allocLegClosed] = $batchLegClosed['allocation_ids'];
    $remitLegClosed = $batchLegClosed['remittance_id'];

    // Simulate archived pre-045 verified record
    $pdo->prepare(
        "UPDATE courier_cod_remittance
         SET remittance_status = 'verified', verified_total = expected_total, verified_by_employee_id = ?, verified_at = UTC_TIMESTAMP()
         WHERE remittance_id = ?"
    )->execute([$bm1EmpId, $remitLegClosed]);
    $pdo->prepare(
        "INSERT INTO courier_cod_remittance_legacy_lifecycle
         (allocation_id, remittance_id, business_unit_id, legacy_batch_status,
          legacy_handover_status, legacy_completed_by_employee_id, legacy_completed_at,
          legacy_verification_status, legacy_verified_by_employee_id, legacy_verified_at,
          legacy_verification_mode, is_historically_closed)
         VALUES (?, ?, ?, 'verified', 'completed', ?, UTC_TIMESTAMP(), 'verified', ?, UTC_TIMESTAMP(), 'manual', 1)"
    )->execute([$allocLegClosed, $remitLegClosed, $unitId, $rec1EmpId, $bm1EmpId]);

    $legClosedRecBlocked = $expectCode(fn() => $paymentService->acknowledgeReceiptAsReceptionist($allocLegClosed, $rec2Uid), OrderPaymentService::ERR_CONFLICT);
    $legClosedBmBlocked = $expectCode(fn() => $paymentService->acknowledgeReceiptAsBusinessManager($allocLegClosed, $bm2Uid), OrderPaymentService::ERR_CONFLICT);
    $legClosedEventsCount = (int)$pdo->query("SELECT COUNT(*) FROM courier_cod_remittance_receipt_event WHERE allocation_id = {$allocLegClosed}")->fetchColumn();
    $legClosedFetched = $paymentService->fetchRemittanceBatches($unitId, $batchLegClosed['remittance_reference'])[0] ?? null;

    // Simulate archived pre-045 open legacy handover (completed + pending, is_historically_closed = 0)
    $oLegOpen = $createCollectedDeliveryOrder('70.00', '20.00');
    $batchLegOpen = $createSubmittedBatch([$oLegOpen['payment_id']]);
    [$allocLegOpen] = $batchLegOpen['allocation_ids'];
    $remitLegOpen = $batchLegOpen['remittance_id'];

    $pdo->prepare("UPDATE courier_cod_remittance SET remittance_status = 'completed' WHERE remittance_id = ?")->execute([$remitLegOpen]);
    $pdo->prepare(
        "INSERT INTO courier_cod_remittance_legacy_lifecycle
         (allocation_id, remittance_id, business_unit_id, legacy_batch_status,
          legacy_handover_status, legacy_completed_by_employee_id, legacy_completed_at,
          legacy_verification_status, legacy_verified_by_employee_id, legacy_verified_at,
          legacy_verification_mode, is_historically_closed)
         VALUES (?, ?, ?, 'completed', 'completed', ?, UTC_TIMESTAMP(), 'pending', NULL, NULL, NULL, 0)"
    )->execute([$allocLegOpen, $remitLegOpen, $unitId, $rec1EmpId]);

    $legOpenBefore = $paymentService->fetchRemittanceBatches($unitId, $batchLegOpen['remittance_reference'])[0] ?? null;
    $legOpenRecBlocked = $expectCode(
        fn() => $paymentService->acknowledgeReceiptAsReceptionist($allocLegOpen, $rec2Uid),
        OrderPaymentService::ERR_CONFLICT
    );
    $legOpenEventsAfterRecAttempt = (int)$pdo->query("SELECT COUNT(*) FROM courier_cod_remittance_receipt_event WHERE allocation_id = {$allocLegOpen}")->fetchColumn();
    $legOpenBmRes = $paymentService->acknowledgeReceiptAsBusinessManager($allocLegOpen, $bm1Uid);
    $legOpenEventsAfterBm = $pdo->query("SELECT acknowledgment_role, acknowledged_by_employee_id FROM courier_cod_remittance_receipt_event WHERE allocation_id = {$allocLegOpen}")->fetchAll(PDO::FETCH_ASSOC);

    check(
        'Historically closed legacy rows stay read-only; legacy completed/pending rows block Receptionist with ERR_CONFLICT (0 Receptionist events) while still allowing Business Manager acknowledgment',
        $legClosedRecBlocked
            && $legClosedBmBlocked
            && $legClosedEventsCount === 0
            && $legClosedFetched !== null
            && $legClosedFetched['is_historically_closed'] === true
            && $legClosedFetched['allocations'][0]['is_historically_closed'] === true
            && $legClosedFetched['allocations'][0]['receptionist_received'] === false
            && $legOpenBefore !== null
            && $legOpenBefore['is_historically_closed'] === false
            && $legOpenBefore['allocations'][0]['is_legacy_completed_pending'] === true
            && $legOpenBefore['allocations'][0]['receptionist_received'] === false
            && $legOpenRecBlocked
            && $legOpenEventsAfterRecAttempt === 0
            && $legOpenBmRes['manager_received'] === true
            && $legOpenBmRes['receptionist_received'] === false
            && $legOpenBmRes['remittance_status'] === 'received'
            && count($legOpenEventsAfterBm) === 1
            && ($legOpenEventsAfterBm[0]['acknowledgment_role'] ?? '') === 'business_manager'
            && (int)($legOpenEventsAfterBm[0]['acknowledged_by_employee_id'] ?? 0) === $bm1EmpId
    );

    // =========================================================================
    // 5. Transaction Rollback on Mid-Transaction Failure
    // =========================================================================
    $rbInjector = new S3c2FaultInjector();
    $rbPdo = $openIsolatedPdo();
    $rbPdo->setAttribute(PDO::ATTR_STATEMENT_CLASS, [S3c2FailureInjectingStatement::class, [$rbInjector]]);
    $rbService = new OrderPaymentService($rbPdo);

    $rbInjector->beforeExecute = static function (string $sql): void {
        if (str_contains($sql, 'INSERT INTO audit_log')) {
            throw new PDOException('Injected failure during audit insert');
        }
    };

    $rbRecCaught = false;
    try {
        $rbService->acknowledgeReceiptAsReceptionist($allocRace, $rec1Uid);
    } catch (PDOException $e) {
        $rbRecCaught = str_contains($e->getMessage(), 'Injected failure during audit insert');
    }

    $rbBmCaught = false;
    try {
        $rbService->acknowledgeReceiptAsBusinessManager($allocRace, $bm1Uid);
    } catch (PDOException $e) {
        $rbBmCaught = str_contains($e->getMessage(), 'Injected failure during audit insert');
    } finally {
        $rbInjector->beforeExecute = null;
        $rbPdo = null;
    }

    $eventsAfterRb = (int)$pdo->query("SELECT COUNT(*) FROM courier_cod_remittance_receipt_event WHERE allocation_id = {$allocRace}")->fetchColumn();
    $hdrAfterRb = $pdo->query("SELECT remittance_status FROM courier_cod_remittance WHERE remittance_id = {$batchRace['remittance_id']}")->fetchColumn();
    $auditCountAfterRb = (int)$pdo->query("SELECT COUNT(*) FROM audit_log WHERE target_type = 'courier_cod_remittance_allocation' AND target_id = {$allocRace}")->fetchColumn();

    check(
        'Mid-transaction failure rolls back receipt event, batch header status, and audit_log completely',
        $rbRecCaught
            && $rbBmCaught
            && $eventsAfterRb === 0
            && $hdrAfterRb === 'submitted'
            && $auditCountAfterRb === 0
    );

    // =========================================================================
    // 6. Unchanged Customer Order Status, Payment Status, COD Metadata, & Amounts
    // =========================================================================
    $ordA1Final = $pdo->query("SELECT order_status, subtotal_amount, delivery_fee, total_amount FROM customer_order WHERE order_id = {$oA1['order_id']}")->fetch(PDO::FETCH_ASSOC);
    $payA1Final = $pdo->query("SELECT payment_status, amount, collection_channel, collected_by_employee_id, collected_at FROM payment WHERE payment_id = {$oA1['payment_id']}")->fetch(PDO::FETCH_ASSOC);
    $allocA1Final = $pdo->query("SELECT expected_amount, allocated_amount, allocation_status, active_payment_id FROM courier_cod_remittance_allocation WHERE allocation_id = {$allocA1}")->fetch(PDO::FETCH_ASSOC);

    check(
        'All receipt acknowledgments preserve customer order status, customer payment status, COD collection metadata, and allocation financial amounts',
        $ordA1Final['order_status'] === 'completed'
            && (string)$ordA1Final['subtotal_amount'] === '100.00'
            && (string)$ordA1Final['delivery_fee'] === '50.00'
            && (string)$ordA1Final['total_amount'] === '150.00'
            && $payA1Final['payment_status'] === 'completed'
            && (string)$payA1Final['amount'] === '150.00'
            && $payA1Final['collection_channel'] === 'courier_cod'
            && (int)$payA1Final['collected_by_employee_id'] === $courierEmpId
            && $payA1Final['collected_at'] !== null
            && (string)$allocA1Final['expected_amount'] === '100.00'
            && (string)$allocA1Final['allocated_amount'] === '100.00'
            && $allocA1Final['allocation_status'] === 'active'
            && (int)$allocA1Final['active_payment_id'] === $oA1['payment_id']
    );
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
        if ($cleanup['business_units']) {
            $buList = implode(',', array_map('intval', $cleanup['business_units']));
            $pdo->exec("DELETE FROM audit_log WHERE business_unit_id IN ({$buList})");
            $pdo->exec("DELETE FROM business_unit WHERE business_unit_id IN ({$buList})");
        }
    } catch (Throwable $cleanupErr) {
        fwrite(STDERR, "Cleanup warning: {$cleanupErr->getMessage()}\n");
    }
}

echo "\nResults: {$passed} passed, {$failed} failed\n";
exit($failed > 0 ? 1 : 0);
