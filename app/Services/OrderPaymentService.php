<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\Database;
use App\Models\Audit;
use PDO;
use PDOException;
use RuntimeException;
use Throwable;

/**
 * Stage S3 / Remittance Receipt-Acknowledgment Service:
 * - COD/cash payment collection confirmation (delivery courier_cod & pickup in_store_pickup).
 * - Courier COD remittance batch submission (`submitted` + active per-payment allocations).
 * - Independent Receptionist & Business Manager receipt acknowledgments recorded in the
 *   append-only `courier_cod_remittance_receipt_event` table with strict self-receipt blocking.
 * - Shared read model for consistent receipt states across staff workspaces.
 */
final class OrderPaymentService
{
    public const PET_STORE_UNIT_ID = 1;
    public const RECEIPT_ROLE_RECEPTIONIST = 'receptionist';
    public const RECEIPT_ROLE_BUSINESS_MANAGER = 'business_manager';
    public const ERR_NOT_FOUND = 404;
    public const ERR_FORBIDDEN = 403;
    public const ERR_CONFLICT = 409;
    public const ERR_UNPROCESSABLE = 422;
    private const MAX_MONEY_CENTS = 999999999999; // DECIMAL(12,2) max: 9,999,999,999.99

    private PDO $db;

    public function __construct(?PDO $db = null)
    {
        $this->db = $db ?? Database::pdo();
    }

    /**
     * Confirm COD collection by the assigned courier after successful delivery completion.
     *
     * @return array{payment_id:int, order_id:int, amount:float, payment_status:string, collection_channel:string, collected_by_employee_id:int}
     */
    public function confirmDeliveryCodCollection(
        int $orderId,
        int $businessUnitId,
        int $courierEmployeeId,
        int $actorUserId
    ): array {
        return $this->runInTransaction(function () use ($orderId, $businessUnitId, $courierEmployeeId, $actorUserId): array {
            return $this->collectDeliveryCodInTransaction($orderId, $businessUnitId, $courierEmployeeId, $actorUserId);
        });
    }

    /**
     * Confirm COD/cash collection by authorized Pet Store staff after full pickup handover completion.
     *
     * @return array{payment_id:int, order_id:int, amount:float, payment_status:string, collection_channel:string, collected_by_employee_id:int}
     */
    public function confirmPickupCodCollection(
        int $orderId,
        int $businessUnitId,
        int $staffEmployeeId,
        int $actorUserId
    ): array {
        return $this->runInTransaction(function () use ($orderId, $businessUnitId, $staffEmployeeId, $actorUserId): array {
            return $this->collectPickupCodInTransaction($orderId, $businessUnitId, $staffEmployeeId, $actorUserId);
        });
    }

    /**
     * Record courier COD collection inside an already-open transaction (e.g. atomic delivery completion).
     *
     * @return array{payment_id:int, order_id:int, amount:float, payment_status:string, collection_channel:string, collected_by_employee_id:int}
     */
    public function collectDeliveryCodInTransaction(
        int $orderId,
        int $businessUnitId,
        int $courierEmployeeId,
        int $actorUserId
    ): array {
        $this->assertInTransaction('Delivery COD collection');
        return $this->collectOrderCodInTransaction(
            $orderId,
            $businessUnitId,
            $courierEmployeeId,
            $actorUserId,
            'delivery',
            'courier_cod',
            true,
            'payment.delivery_cod_collected'
        );
    }

    /**
     * Record pickup COD collection inside an already-open transaction (e.g. atomic pickup handover).
     *
     * @return array{payment_id:int, order_id:int, amount:float, payment_status:string, collection_channel:string, collected_by_employee_id:int}
     */
    public function collectPickupCodInTransaction(
        int $orderId,
        int $businessUnitId,
        int $staffEmployeeId,
        int $actorUserId
    ): array {
        $this->assertInTransaction('Pickup COD collection');
        return $this->collectOrderCodInTransaction(
            $orderId,
            $businessUnitId,
            $staffEmployeeId,
            $actorUserId,
            'pickup',
            'in_store_pickup',
            false,
            'payment.pickup_cod_collected'
        );
    }

    /**
     * Reject delivery completion without explicit COD confirmation when a pending COD/cash payment exists.
     */
    public function assertNoPendingDeliveryCodInTransaction(int $orderId): void
    {
        $this->assertInTransaction('Delivery payment verification');

        $payStmt = $this->db->prepare(
            "SELECT payment_id, payment_type, payment_method, payment_status
             FROM payment
             WHERE order_id = ?
             ORDER BY payment_id ASC
             FOR UPDATE"
        );
        $payStmt->execute([$orderId]);
        $payments = $payStmt->fetchAll(PDO::FETCH_ASSOC);

        $hasCompletedPayment = false;
        $hasPendingCod = false;
        foreach ($payments as $p) {
            if ((string)$p['payment_type'] !== 'payment') {
                continue;
            }
            $status = (string)$p['payment_status'];
            if ($status === 'completed') {
                $hasCompletedPayment = true;
                break;
            }
            if ($status === 'pending' && in_array(strtolower(trim((string)$p['payment_method'])), ['cod', 'cash'], true)) {
                $hasPendingCod = true;
            }
        }

        if (!$hasCompletedPayment && $hasPendingCod) {
            throw new RuntimeException(
                "COD cash collection confirmation is required before marking Order #ORD-{$orderId} as completed.",
                self::ERR_UNPROCESSABLE
            );
        }
    }

    /**
     * Submit an exact-amount courier COD remittance batch in 'submitted' status for collected
     * courier_cod payments owned by the submitting courier within the same business unit.
     * Remittable amounts use customer_order.subtotal_amount (excluding delivery_fee).
     *
     * @param array<int,int|string> $paymentIds
     * @return array{remittance_id:int, remittance_reference:string, remittance_status:string, expected_total:string, remitted_total:string, allocations_created:int}
     */
    public function submitCourierCodRemittance(
        int $businessUnitId,
        int $courierEmployeeId,
        int $actorUserId,
        array $paymentIds,
        ?string $declaredRemittedTotal = null,
        ?string $notes = null
    ): array {
        $sortedPaymentIds = self::validatePositivePaymentIds($paymentIds);

        $declaredCents = null;
        if ($declaredRemittedTotal !== null) {
            $declaredCents = $this->parseDecimalToCents($declaredRemittedTotal, 'Remitted total', true);
            if ($declaredCents <= 0) {
                throw new RuntimeException('Declared remitted total must be greater than zero.', self::ERR_UNPROCESSABLE);
            }
        }

        $cleanNotes = $notes !== null ? trim($notes) : null;
        if ($cleanNotes === '') {
            $cleanNotes = null;
        }
        if ($cleanNotes !== null && mb_strlen($cleanNotes) > 500) {
            throw new RuntimeException('Remittance notes cannot exceed 500 characters.', self::ERR_UNPROCESSABLE);
        }

        return $this->runInTransaction(function () use (
            $businessUnitId,
            $courierEmployeeId,
            $actorUserId,
            $sortedPaymentIds,
            $declaredCents,
            $cleanNotes
        ): array {
            $payPlaceholders = implode(',', array_fill(0, count($sortedPaymentIds), '?'));

            // Step 1: Resolve candidate order_ids so global lock order stays customer_order -> employee -> payment.
            $ordProbeStmt = $this->db->prepare(
                "SELECT DISTINCT order_id FROM payment WHERE payment_id IN ({$payPlaceholders}) AND order_id IS NOT NULL ORDER BY order_id ASC"
            );
            $ordProbeStmt->execute($sortedPaymentIds);
            $candidateOrderIds = array_map('intval', $ordProbeStmt->fetchAll(PDO::FETCH_COLUMN));

            $lockedOrders = [];
            if ($candidateOrderIds) {
                $ordPlaceholders = implode(',', array_fill(0, count($candidateOrderIds), '?'));
                $lockOrdStmt = $this->db->prepare(
                    "SELECT order_id, business_unit_id, fulfillment_method, order_status, delivery_employee_id,
                            subtotal_amount, delivery_fee, total_amount
                     FROM customer_order
                     WHERE order_id IN ({$ordPlaceholders})
                     ORDER BY order_id ASC
                     FOR UPDATE"
                );
                $lockOrdStmt->execute($candidateOrderIds);
                foreach ($lockOrdStmt->fetchAll(PDO::FETCH_ASSOC) as $ordRow) {
                    $lockedOrders[(int)$ordRow['order_id']] = $ordRow;
                }
            }

            // Step 2: Lock active employee strictly belonging to this business unit and actor user.
            $this->lockAuthorizedRemittanceEmployee($courierEmployeeId, $businessUnitId, $actorUserId);

            // Step 3: Lock payments (ASC), then any active allocations (ASC).
            $lockPayStmt = $this->db->prepare(
                "SELECT payment_id, order_id, sale_id, invoice_id, payment_type, amount, payment_method, payment_status,
                        collection_channel, collected_by_employee_id, collected_at
                 FROM payment
                 WHERE payment_id IN ({$payPlaceholders})
                 ORDER BY payment_id ASC
                 FOR UPDATE"
            );
            $lockPayStmt->execute($sortedPaymentIds);
            $lockedPayments = [];
            foreach ($lockPayStmt->fetchAll(PDO::FETCH_ASSOC) as $payRow) {
                $lockedPayments[(int)$payRow['payment_id']] = $payRow;
            }

            if (count($lockedPayments) !== count($sortedPaymentIds)) {
                throw new RuntimeException('One or more selected payments could not be found.', self::ERR_NOT_FOUND);
            }

            $allocLockStmt = $this->db->prepare(
                "SELECT allocation_id, payment_id, remittance_id
                 FROM courier_cod_remittance_allocation
                 WHERE payment_id IN ({$payPlaceholders}) AND allocation_status = 'active'
                 ORDER BY allocation_id ASC
                 FOR UPDATE"
            );
            $allocLockStmt->execute($sortedPaymentIds);
            $existingActiveAlloc = [];
            foreach ($allocLockStmt->fetchAll(PDO::FETCH_ASSOC) as $allocRow) {
                $existingActiveAlloc[(int)$allocRow['payment_id']] = $allocRow;
            }

            $refCheckStmt = $this->db->prepare(
                "SELECT payment_id
                 FROM payment
                 WHERE original_payment_id IN ({$payPlaceholders})
                   AND payment_type = 'refund'
                   AND payment_status = 'completed'
                 ORDER BY payment_id ASC
                 FOR UPDATE"
            );
            $refCheckStmt->execute($sortedPaymentIds);
            if ($refCheckStmt->fetchColumn() !== false) {
                throw new RuntimeException('Refunded payments cannot be allocated to a COD remittance batch.', self::ERR_CONFLICT);
            }

            $expectedCents = 0;
            $validatedRows = [];
            foreach ($sortedPaymentIds as $pid) {
                $pay = $lockedPayments[$pid];
                if (isset($existingActiveAlloc[$pid])) {
                    throw new RuntimeException(
                        "Payment #{$pid} is already allocated to remittance #{$existingActiveAlloc[$pid]['remittance_id']}.",
                        self::ERR_CONFLICT
                    );
                }

                if (
                    $pay['order_id'] === null
                    || $pay['sale_id'] !== null
                    || $pay['invoice_id'] !== null
                    || (string)$pay['payment_type'] !== 'payment'
                ) {
                    throw new RuntimeException("Payment #{$pid} is not a customer-order payment.", self::ERR_UNPROCESSABLE);
                }

                $orderId = (int)$pay['order_id'];
                $ord = $lockedOrders[$orderId] ?? null;
                if (!$ord) {
                    throw new RuntimeException("Order #{$orderId} for payment #{$pid} could not be locked.", self::ERR_NOT_FOUND);
                }
                if ((int)$ord['business_unit_id'] !== $businessUnitId) {
                    throw new RuntimeException("Payment #{$pid} does not belong to business unit #{$businessUnitId}.", self::ERR_FORBIDDEN);
                }
                if ((string)$ord['fulfillment_method'] !== 'delivery' || (string)$ord['order_status'] !== 'completed') {
                    throw new RuntimeException(
                        "Order #ORD-{$orderId} must be a completed delivery order before remittance.",
                        self::ERR_CONFLICT
                    );
                }
                if ((string)$pay['payment_status'] !== 'completed') {
                    throw new RuntimeException(
                        "Payment #{$pid} for Order #ORD-{$orderId} is not collected/completed.",
                        self::ERR_CONFLICT
                    );
                }
                if ((string)($pay['collection_channel'] ?? '') !== 'courier_cod' || $pay['collected_at'] === null) {
                    throw new RuntimeException(
                        "Payment #{$pid} was not collected through the courier_cod channel.",
                        self::ERR_UNPROCESSABLE
                    );
                }
                if (!in_array(strtolower(trim((string)$pay['payment_method'])), ['cod', 'cash'], true)) {
                    throw new RuntimeException("Payment #{$pid} is not a COD/cash payment.", self::ERR_UNPROCESSABLE);
                }
                if ((int)($pay['collected_by_employee_id'] ?? 0) !== $courierEmployeeId && !$this->isActiveSuperAdminUser($actorUserId)) {
                    throw new RuntimeException(
                        "Courier #{$courierEmployeeId} cannot remit payment #{$pid} collected by another employee.",
                        self::ERR_FORBIDDEN
                    );
                }

                if ($ord['subtotal_amount'] === null || trim((string)$ord['subtotal_amount']) === '') {
                    throw new RuntimeException("Order #ORD-{$orderId} is missing a valid purchase subtotal.", self::ERR_UNPROCESSABLE);
                }
                $subtotalCents = $this->parseDecimalToCents((string)$ord['subtotal_amount'], "Order #ORD-{$orderId} subtotal", true);
                if ($subtotalCents <= 0) {
                    throw new RuntimeException("Order #ORD-{$orderId} must have a positive purchase subtotal.", self::ERR_UNPROCESSABLE);
                }

                if ($ord['delivery_fee'] === null || trim((string)$ord['delivery_fee']) === '') {
                    throw new RuntimeException("Order #ORD-{$orderId} is missing delivery fee metadata.", self::ERR_UNPROCESSABLE);
                }
                $deliveryFeeCents = $this->parseDecimalToCents((string)$ord['delivery_fee'], "Order #ORD-{$orderId} delivery fee", true);
                if ($deliveryFeeCents < 0) {
                    throw new RuntimeException("Order #ORD-{$orderId} has a negative delivery fee.", self::ERR_UNPROCESSABLE);
                }

                if ($ord['total_amount'] === null || trim((string)$ord['total_amount']) === '') {
                    throw new RuntimeException("Order #ORD-{$orderId} is missing total amount.", self::ERR_UNPROCESSABLE);
                }
                $orderTotalCents = $this->parseDecimalToCents((string)$ord['total_amount'], "Order #ORD-{$orderId} total", true);
                if ($orderTotalCents <= 0) {
                    throw new RuntimeException("Order #ORD-{$orderId} must have a positive total amount.", self::ERR_UNPROCESSABLE);
                }

                if ($subtotalCents > self::MAX_MONEY_CENTS - $deliveryFeeCents || ($subtotalCents + $deliveryFeeCents) !== $orderTotalCents) {
                    throw new RuntimeException(
                        "Order #ORD-{$orderId} purchase subtotal plus delivery fee does not match order total.",
                        self::ERR_UNPROCESSABLE
                    );
                }

                $paymentCents = $this->parseDecimalToCents((string)$pay['amount'], "Payment #{$pid} amount", true);
                if ($paymentCents <= 0 || $paymentCents !== $orderTotalCents) {
                    throw new RuntimeException(
                        "Payment #{$pid} amount does not match Order #ORD-{$orderId} total.",
                        self::ERR_UNPROCESSABLE
                    );
                }

                if ($subtotalCents > self::MAX_MONEY_CENTS - $expectedCents) {
                    throw new RuntimeException('Remittance batch total exceeds maximum supported DECIMAL(12,2) limit.', self::ERR_UNPROCESSABLE);
                }
                $expectedCents += $subtotalCents;

                $validatedRows[] = [
                    'payment_id' => $pid,
                    'order_id' => $orderId,
                    'amount' => $this->formatCents($subtotalCents),
                ];
            }

            $expectedTotalFormatted = $this->formatCents($expectedCents);
            if ($declaredCents !== null && $declaredCents !== $expectedCents) {
                throw new RuntimeException(
                    "Remitted total must match the exact remittable purchase subtotal total ({$expectedTotalFormatted}, excluding delivery fees).",
                    self::ERR_UNPROCESSABLE
                );
            }
            $remittedTotalFormatted = $expectedTotalFormatted;

            $reference = 'RMT-' . gmdate('YmdHis') . '-' . strtoupper(bin2hex(random_bytes(4)));

            $insHeader = $this->db->prepare(
                "INSERT INTO courier_cod_remittance
                 (remittance_reference, business_unit_id, courier_employee_id, expected_total, remitted_total, verified_total,
                  remittance_status, submitted_at, verified_by_employee_id, verified_at, notes)
                 VALUES (?, ?, ?, ?, ?, NULL, 'submitted', UTC_TIMESTAMP(), NULL, NULL, ?)"
            );
            $insHeader->execute([
                $reference,
                $businessUnitId,
                $courierEmployeeId,
                $expectedTotalFormatted,
                $remittedTotalFormatted,
                $cleanNotes,
            ]);
            $remittanceId = (int)$this->db->lastInsertId();

            $insAlloc = $this->db->prepare(
                "INSERT INTO courier_cod_remittance_allocation
                 (remittance_id, payment_id, order_id, business_unit_id, expected_amount, allocated_amount, allocation_status)
                 VALUES (?, ?, ?, ?, ?, ?, 'active')"
            );
            foreach ($validatedRows as $row) {
                try {
                    $insAlloc->execute([
                        $remittanceId,
                        $row['payment_id'],
                        $row['order_id'],
                        $businessUnitId,
                        $row['amount'],
                        $row['amount'],
                    ]);
                } catch (PDOException $e) {
                    if ($this->isDuplicateEntryException($e)) {
                        throw new RuntimeException(
                            "Payment #{$row['payment_id']} already has an active COD remittance allocation.",
                            self::ERR_CONFLICT,
                            $e
                        );
                    }
                    throw $e;
                }
            }

            $auditTargetId = $remittanceId <= 4294967295 ? $remittanceId : null;
            Audit::record(
                $this->db,
                'courier.cod_remittance_submitted',
                "Courier employee #{$courierEmployeeId} submitted COD remittance {$reference} covering " . count($validatedRows) . " payment(s) totaling {$remittedTotalFormatted}.",
                $businessUnitId,
                $actorUserId,
                $courierEmployeeId,
                'remittance:none',
                "remittance:{$reference}; status:submitted; total:{$remittedTotalFormatted}",
                'courier_cod_remittance',
                $auditTargetId
            );

            return [
                'remittance_id' => $remittanceId,
                'remittance_reference' => $reference,
                'remittance_status' => 'submitted',
                'expected_total' => $expectedTotalFormatted,
                'remitted_total' => $remittedTotalFormatted,
                'allocations_created' => count($validatedRows),
            ];
        });
    }

    /**
     * Acknowledge receipt of an active COD remittance allocation as an authorized Pet Store Receptionist.
     * Does not automatically create a Business Manager receipt acknowledgment.
     *
     * @return array<string, mixed>
     */
    public function acknowledgeReceiptAsReceptionist(
        int $allocationId,
        int $actorUserId,
        int $businessUnitId = self::PET_STORE_UNIT_ID
    ): array {
        return $this->acknowledgeRemittanceReceipt(
            $allocationId,
            $actorUserId,
            self::RECEIPT_ROLE_RECEPTIONIST,
            $businessUnitId
        );
    }

    /**
     * Acknowledge receipt of an active COD remittance allocation as an authorized Pet Store Business Manager.
     * Does not automatically create a Receptionist receipt acknowledgment.
     *
     * @return array<string, mixed>
     */
    public function acknowledgeReceiptAsBusinessManager(
        int $allocationId,
        int $actorUserId,
        int $businessUnitId = self::PET_STORE_UNIT_ID
    ): array {
        return $this->acknowledgeRemittanceReceipt(
            $allocationId,
            $actorUserId,
            self::RECEIPT_ROLE_BUSINESS_MANAGER,
            $businessUnitId
        );
    }

    /**
     * Shared transactional receipt acknowledgment for a single active COD remittance allocation.
     *
     * Enforces:
     * - Pet Store (business_unit_id = 1) scope and active role authorization (`RECEPTIONIST` or `BUSINESS_MANAGER`,
     *   or active global System Administrator with an active employee record).
     * - Strict self-receipt prohibition for EVERY actor (including System Administrators): an employee cannot
     *   acknowledge receipt for a remittance they submitted, collected, or delivered.
     * - Append-only event recording in `courier_cod_remittance_receipt_event` with DB-enforced
     *   `UNIQUE (allocation_id, acknowledgment_role)` idempotency/race protection.
     * - Independent role acknowledgments: never automatically creates the other role's receipt event.
     * - BM-first guard: once a Business Manager has acknowledged an allocation, a Receptionist
     *   cannot acknowledge it afterward (rejected with ERR_CONFLICT; Receptionist stays Not received).
     *   Receptionist-first followed by Business Manager remains allowed.
     * - Legacy completed/pending guard: allocations archived with legacy_handover_status='completed'
     *   and legacy_verification_status='pending' reject new Receptionist acknowledgments (ERR_CONFLICT,
     *   keeping Receptionist Not received with zero fabricated events) while still allowing Business Manager
     *   acknowledgment.
     * - Read-only protection for historically closed legacy records.
     * - Atomic `Audit::record()` inside the same transaction.
     *
     * Lock hierarchy:
     *   customer_order -> employee -> payment (+ refund check) -> courier_cod_remittance
     *   -> courier_cod_remittance_allocation (ASC) -> courier_cod_remittance_legacy_lifecycle (ASC)
     *   -> courier_cod_remittance_receipt_event (ASC).
     *
     * @return array<string, mixed>
     */
    public function acknowledgeRemittanceReceipt(
        int $allocationId,
        int $actorUserId,
        string $acknowledgmentRole,
        int $businessUnitId = self::PET_STORE_UNIT_ID
    ): array {
        if ($allocationId <= 0) {
            throw new RuntimeException('Allocation ID must be a positive integer.', self::ERR_UNPROCESSABLE);
        }
        if ($businessUnitId !== self::PET_STORE_UNIT_ID) {
            throw new RuntimeException(
                'COD remittance receipt acknowledgments are restricted to Pet Store (business unit #1).',
                self::ERR_FORBIDDEN
            );
        }
        if ($actorUserId <= 0) {
            throw new RuntimeException('A valid authenticated user account is required.', self::ERR_FORBIDDEN);
        }
        if (!in_array($acknowledgmentRole, [self::RECEIPT_ROLE_RECEPTIONIST, self::RECEIPT_ROLE_BUSINESS_MANAGER], true)) {
            throw new RuntimeException("Unsupported receipt acknowledgment role: {$acknowledgmentRole}.", self::ERR_UNPROCESSABLE);
        }

        $requiredRole = $acknowledgmentRole === self::RECEIPT_ROLE_RECEPTIONIST
            ? 'RECEPTIONIST'
            : 'BUSINESS_MANAGER';
        $roleDisplayLabel = $acknowledgmentRole === self::RECEIPT_ROLE_RECEPTIONIST
            ? 'Receptionist'
            : 'Business Manager';

        return $this->runInTransaction(function () use (
            $allocationId,
            $actorUserId,
            $acknowledgmentRole,
            $businessUnitId,
            $requiredRole,
            $roleDisplayLabel
        ): array {
            // Probe target allocation PK to determine parent order_id, payment_id, and remittance_id for deterministic lock ordering.
            $probeStmt = $this->db->prepare(
                "SELECT allocation_id, remittance_id, payment_id, order_id, business_unit_id
                 FROM courier_cod_remittance_allocation
                 WHERE allocation_id = ?
                 LIMIT 1"
            );
            $probeStmt->execute([$allocationId]);
            $probe = $probeStmt->fetch(PDO::FETCH_ASSOC);

            if (!$probe) {
                $this->lockAuthorizedRemittanceActorByUser($actorUserId, $businessUnitId, $requiredRole);
                throw new RuntimeException("COD remittance allocation #{$allocationId} was not found.", self::ERR_NOT_FOUND);
            }

            $orderId = (int)$probe['order_id'];
            $paymentId = (int)$probe['payment_id'];
            $remittanceId = (int)$probe['remittance_id'];

            // 1. Lock customer_order row first.
            $ordStmt = $this->db->prepare(
                "SELECT order_id, business_unit_id, fulfillment_method, order_status, delivery_employee_id,
                        subtotal_amount, delivery_fee, total_amount
                 FROM customer_order
                 WHERE order_id = ?
                 FOR UPDATE"
            );
            $ordStmt->execute([$orderId]);
            $order = $ordStmt->fetch(PDO::FETCH_ASSOC);

            // 2. Lock and authorize active Pet Store employee record for $actorUserId and $requiredRole.
            $actorEmployeeId = $this->lockAuthorizedRemittanceActorByUser($actorUserId, $businessUnitId, $requiredRole);

            if (!$order) {
                throw new RuntimeException("Order #{$orderId} for allocation #{$allocationId} was not found.", self::ERR_NOT_FOUND);
            }
            if ((int)$probe['business_unit_id'] !== $businessUnitId) {
                throw new RuntimeException(
                    "Allocation #{$allocationId} does not belong to business unit #{$businessUnitId}.",
                    self::ERR_FORBIDDEN
                );
            }

            // 3. Lock payment row and verify no completed refund exists.
            $payStmt = $this->db->prepare(
                "SELECT payment_id, order_id, sale_id, invoice_id, payment_type, amount, payment_method, payment_status,
                        collection_channel, collected_by_employee_id, collected_at
                 FROM payment
                 WHERE payment_id = ?
                 FOR UPDATE"
            );
            $payStmt->execute([$paymentId]);
            $payment = $payStmt->fetch(PDO::FETCH_ASSOC);

            if (!$payment || (int)($payment['order_id'] ?? 0) !== $orderId) {
                throw new RuntimeException("Payment #{$paymentId} for allocation #{$allocationId} was not found.", self::ERR_NOT_FOUND);
            }

            $refCheckStmt = $this->db->prepare(
                "SELECT payment_id
                 FROM payment
                 WHERE original_payment_id = ?
                   AND payment_type = 'refund'
                   AND payment_status = 'completed'
                 ORDER BY payment_id ASC
                 FOR UPDATE"
            );
            $refCheckStmt->execute([$paymentId]);
            $hasRefund = $refCheckStmt->fetchColumn() !== false;

            // 4. Lock parent courier_cod_remittance batch header to serialize concurrent acknowledgments.
            $hdrStmt = $this->db->prepare(
                "SELECT remittance_id, remittance_reference, business_unit_id, courier_employee_id,
                        expected_total, remitted_total, verified_total, remittance_status,
                        submitted_at, verified_by_employee_id, verified_at, notes
                 FROM courier_cod_remittance
                 WHERE remittance_id = ?
                 FOR UPDATE"
            );
            $hdrStmt->execute([$remittanceId]);
            $header = $hdrStmt->fetch(PDO::FETCH_ASSOC);

            if (!$header) {
                throw new RuntimeException("Parent COD remittance batch #{$remittanceId} was not found.", self::ERR_NOT_FOUND);
            }
            if ((int)$header['business_unit_id'] !== $businessUnitId) {
                throw new RuntimeException(
                    "Remittance batch #{$remittanceId} does not belong to business unit #{$businessUnitId}.",
                    self::ERR_FORBIDDEN
                );
            }

            // 5. Lock all allocations for this batch in ascending allocation_id order.
            $allocLockStmt = $this->db->prepare(
                "SELECT allocation_id, remittance_id, payment_id, order_id, business_unit_id,
                        expected_amount, allocated_amount, allocation_status
                 FROM courier_cod_remittance_allocation
                 WHERE remittance_id = ?
                 ORDER BY allocation_id ASC
                 FOR UPDATE"
            );
            $allocLockStmt->execute([$remittanceId]);
            $batchAllocations = [];
            foreach ($allocLockStmt->fetchAll(PDO::FETCH_ASSOC) as $aRow) {
                $batchAllocations[(int)$aRow['allocation_id']] = $aRow;
            }

            $alloc = $batchAllocations[$allocationId] ?? null;
            if (!$alloc) {
                throw new RuntimeException("COD remittance allocation #{$allocationId} was not found in batch #{$remittanceId}.", self::ERR_NOT_FOUND);
            }

            // 6. Lock any archived legacy lifecycle records for this batch.
            $legacyLockStmt = $this->db->prepare(
                "SELECT allocation_id, legacy_handover_status, legacy_verification_status, is_historically_closed
                 FROM courier_cod_remittance_legacy_lifecycle
                 WHERE remittance_id = ?
                 ORDER BY allocation_id ASC
                 FOR UPDATE"
            );
            $legacyLockStmt->execute([$remittanceId]);
            $legacyByAlloc = [];
            foreach ($legacyLockStmt->fetchAll(PDO::FETCH_ASSOC) as $lRow) {
                $legacyByAlloc[(int)$lRow['allocation_id']] = $lRow;
            }

            // 7. Lock all existing receipt events for this batch in ascending receipt_event_id order.
            $eventLockStmt = $this->db->prepare(
                "SELECT receipt_event_id, allocation_id, acknowledgment_role,
                        acknowledged_by_employee_id, acknowledged_by_user_account_id, acknowledged_at
                 FROM courier_cod_remittance_receipt_event
                 WHERE remittance_id = ?
                 ORDER BY receipt_event_id ASC
                 FOR UPDATE"
            );
            $eventLockStmt->execute([$remittanceId]);
            $eventsByAllocRole = [];
            foreach ($eventLockStmt->fetchAll(PDO::FETCH_ASSOC) as $eRow) {
                $eventsByAllocRole[(int)$eRow['allocation_id']][(string)$eRow['acknowledgment_role']] = $eRow;
            }

            $courierEmpId = (int)$header['courier_employee_id'];
            $this->assertAllocationEligibleForReceiptAcknowledgment(
                $alloc,
                $order,
                $payment,
                $hasRefund,
                $businessUnitId,
                $actorUserId,
                $actorEmployeeId,
                $courierEmpId
            );

            $oldBatchStatus = (string)$header['remittance_status'];
            if (in_array($oldBatchStatus, ['verified', 'discrepancy', 'cancelled'], true)) {
                throw new RuntimeException(
                    "Remittance batch {$header['remittance_reference']} is historically closed ('{$oldBatchStatus}') and cannot be modified.",
                    self::ERR_CONFLICT
                );
            }

            if (!empty($legacyByAlloc[$allocationId]) && (int)$legacyByAlloc[$allocationId]['is_historically_closed'] === 1) {
                throw new RuntimeException(
                    "Allocation #{$allocationId} is historically closed and cannot accept new receipt acknowledgments.",
                    self::ERR_CONFLICT
                );
            }

            $isLegacyCompletedPending = !empty($legacyByAlloc[$allocationId])
                && (string)($legacyByAlloc[$allocationId]['legacy_handover_status'] ?? '') === 'completed'
                && (string)($legacyByAlloc[$allocationId]['legacy_verification_status'] ?? '') === 'pending';

            if ($acknowledgmentRole === self::RECEIPT_ROLE_RECEPTIONIST && $isLegacyCompletedPending) {
                throw new RuntimeException(
                    "Allocation #{$allocationId} already recorded a legacy completion prior to the receipt-acknowledgment workflow and cannot accept a new Receptionist receipt acknowledgment.",
                    self::ERR_CONFLICT
                );
            }

            if (isset($eventsByAllocRole[$allocationId][$acknowledgmentRole])) {
                throw new RuntimeException(
                    "Receipt has already been acknowledged for allocation #{$allocationId} by {$roleDisplayLabel}.",
                    self::ERR_CONFLICT
                );
            }

            if (
                $acknowledgmentRole === self::RECEIPT_ROLE_RECEPTIONIST
                && isset($eventsByAllocRole[$allocationId][self::RECEIPT_ROLE_BUSINESS_MANAGER])
            ) {
                throw new RuntimeException(
                    "Allocation #{$allocationId} has already been acknowledged by a Business Manager and can no longer be acknowledged by a Receptionist.",
                    self::ERR_CONFLICT
                );
            }

            // 8. Append receipt acknowledgment event (DB UNIQUE(allocation_id, acknowledgment_role) guards concurrency).
            try {
                $insEvent = $this->db->prepare(
                    "INSERT INTO courier_cod_remittance_receipt_event
                     (allocation_id, remittance_id, business_unit_id, acknowledgment_role,
                      acknowledged_by_employee_id, acknowledged_by_user_account_id, acknowledged_at)
                     VALUES (?, ?, ?, ?, ?, ?, UTC_TIMESTAMP())"
                );
                $insEvent->execute([
                    $allocationId,
                    $remittanceId,
                    $businessUnitId,
                    $acknowledgmentRole,
                    $actorEmployeeId,
                    $actorUserId,
                ]);
            } catch (PDOException $e) {
                if ($this->isDuplicateEntryException($e)) {
                    throw new RuntimeException(
                        "Receipt has already been acknowledged for allocation #{$allocationId} by {$roleDisplayLabel}.",
                        self::ERR_CONFLICT,
                        $e
                    );
                }
                throw $e;
            }

            $receiptEventId = (int)$this->db->lastInsertId();
            $freshEventStmt = $this->db->prepare(
                "SELECT receipt_event_id, allocation_id, acknowledgment_role,
                        acknowledged_by_employee_id, acknowledged_by_user_account_id, acknowledged_at
                 FROM courier_cod_remittance_receipt_event
                 WHERE receipt_event_id = ?"
            );
            $freshEventStmt->execute([$receiptEventId]);
            $insertedEvent = $freshEventStmt->fetch(PDO::FETCH_ASSOC);
            if (!$insertedEvent) {
                throw new RuntimeException('Receipt acknowledgment event could not be reloaded.', self::ERR_CONFLICT);
            }

            $eventsByAllocRole[$allocationId][$acknowledgmentRole] = $insertedEvent;

            // 9. Derive and persist batch header remittance_status without altering legacy verified columns.
            $batchState = $this->recalculateAndPersistReceiptBatchHeaderInTransaction(
                $remittanceId,
                $businessUnitId,
                $header,
                $batchAllocations,
                $legacyByAlloc,
                $eventsByAllocRole
            );

            $auditActionCode = $acknowledgmentRole === self::RECEIPT_ROLE_RECEPTIONIST
                ? 'petstore_receptionist.cod_remittance_received'
                : 'manager.cod_remittance_received';
            $oldStateSummary = "role:{$acknowledgmentRole}; receipt:not_received; batch:{$oldBatchStatus}";
            $newStateSummary = "role:{$acknowledgmentRole}; receipt:received; event:{$receiptEventId}; batch:{$batchState['remittance_status']}";
            $auditTargetId = $allocationId <= 4294967295 ? $allocationId : null;

            Audit::record(
                $this->db,
                $auditActionCode,
                "{$roleDisplayLabel} employee #{$actorEmployeeId} acknowledged receipt for COD remittance allocation #{$allocationId} (Order #ORD-{$orderId}, Batch {$header['remittance_reference']}).",
                $businessUnitId,
                $actorUserId,
                $actorEmployeeId,
                $oldStateSummary,
                $newStateSummary,
                'courier_cod_remittance_allocation',
                $auditTargetId
            );

            $recEvent = $eventsByAllocRole[$allocationId][self::RECEIPT_ROLE_RECEPTIONIST] ?? null;
            $mgrEvent = $eventsByAllocRole[$allocationId][self::RECEIPT_ROLE_BUSINESS_MANAGER] ?? null;

            return [
                'receipt_event_id' => $receiptEventId,
                'allocation_id' => $allocationId,
                'remittance_id' => $remittanceId,
                'payment_id' => $paymentId,
                'order_id' => $orderId,
                'business_unit_id' => $businessUnitId,
                'expected_amount' => (string)$alloc['expected_amount'],
                'allocated_amount' => (string)$alloc['allocated_amount'],
                'allocation_status' => (string)$alloc['allocation_status'],
                'acknowledgment_role' => $acknowledgmentRole,
                'acknowledged_by_employee_id' => $actorEmployeeId,
                'acknowledged_by_user_account_id' => $actorUserId,
                'acknowledged_at' => (string)$insertedEvent['acknowledged_at'],
                'receptionist_received' => $recEvent !== null,
                'receptionist_acknowledged_by_employee_id' => $recEvent !== null ? (int)$recEvent['acknowledged_by_employee_id'] : null,
                'receptionist_acknowledged_at' => $recEvent !== null ? (string)$recEvent['acknowledged_at'] : null,
                'manager_received' => $mgrEvent !== null,
                'manager_acknowledged_by_employee_id' => $mgrEvent !== null ? (int)$mgrEvent['acknowledged_by_employee_id'] : null,
                'manager_acknowledged_at' => $mgrEvent !== null ? (string)$mgrEvent['acknowledged_at'] : null,
                'remittance_reference' => (string)$batchState['remittance_reference'],
                'remittance_status' => (string)$batchState['remittance_status'],
                'batch' => $batchState,
            ];
        });
    }

    /**
     * @deprecated Pending Stage 3 Business Manager remittance redesign.
     * Directly collect and verify a single active submitted COD remittance allocation as an authorized
     * Pet Store Business Manager (`verification_mode = 'manager_collection'`).
     *
     * @return array<string, mixed>
     */
    public function collectRemittanceAllocation(
        int $allocationId,
        int $actorUserId,
        int $businessUnitId = self::PET_STORE_UNIT_ID
    ): array {
        return $this->transitionRemittanceAllocation(
            $allocationId,
            $actorUserId,
            $businessUnitId,
            'manager_collection'
        );
    }

    /**
     * @deprecated Pending Stage 3 Business Manager remittance redesign.
     * Alias for collectRemittanceAllocation().
     *
     * @return array<string, mixed>
     */
    public function collectAndVerifyRemittanceAllocation(
        int $allocationId,
        int $actorUserId,
        int $businessUnitId = self::PET_STORE_UNIT_ID
    ): array {
        return $this->collectRemittanceAllocation($allocationId, $actorUserId, $businessUnitId);
    }

    /**
     * @deprecated Pending Stage 3 Business Manager remittance redesign.
     * Manually verify a single active COD remittance allocation whose handover is already completed
     * (`handover_status = 'completed'`, `verification_status = 'pending'`) as an authorized Pet Store
     * Business Manager (`verification_mode = 'manual'`), preserving original completion metadata.
     *
     * @return array<string, mixed>
     */
    public function verifyRemittanceAllocation(
        int $allocationId,
        int $actorUserId,
        int $businessUnitId = self::PET_STORE_UNIT_ID
    ): array {
        return $this->transitionRemittanceAllocation(
            $allocationId,
            $actorUserId,
            $businessUnitId,
            'manager_manual_verify'
        );
    }

    /**
     * Atomically process all remaining eligible active allocations in a single COD remittance batch
     * within one database transaction as an authorized Pet Store Business Manager:
     * - `submitted + pending`: completes handover & verifies with `verification_mode = 'manager_collection'`.
     * - `completed + pending`: verifies manually with `verification_mode = 'manual'`, preserving original handover actor & timestamp.
     * - Already `completed + verified`: left unchanged.
     * Recalculates and persists the parent batch header at the end of the transaction.
     *
     * @return array{
     *     remittance_id:int,
     *     remittance_reference:string,
     *     remittance_status:string,
     *     collected_count:int,
     *     verified_count:int,
     *     unchanged_count:int,
     *     processed_count:int,
     *     expected_total:string,
     *     verified_total:?string,
     *     verified_by_employee_id:?int,
     *     verified_at:?string,
     *     batch:array<string, mixed>
     * }
     */
    public function processRemittanceBatch(
        int $remittanceId,
        int $actorUserId,
        int $businessUnitId = self::PET_STORE_UNIT_ID
    ): array {
        if ($remittanceId <= 0) {
            throw new RuntimeException('Remittance batch ID must be a positive integer.', self::ERR_UNPROCESSABLE);
        }
        if ($businessUnitId !== self::PET_STORE_UNIT_ID) {
            throw new RuntimeException(
                'COD remittance lifecycle operations are restricted to Pet Store (business unit #1).',
                self::ERR_FORBIDDEN
            );
        }
        if ($actorUserId <= 0) {
            throw new RuntimeException('A valid authenticated user account is required.', self::ERR_FORBIDDEN);
        }

        return $this->runInTransaction(function () use ($remittanceId, $actorUserId, $businessUnitId): array {
            $hdrProbeStmt = $this->db->prepare(
                "SELECT remittance_id, business_unit_id FROM courier_cod_remittance WHERE remittance_id = ? LIMIT 1"
            );
            $hdrProbeStmt->execute([$remittanceId]);
            $hdrProbe = $hdrProbeStmt->fetch(PDO::FETCH_ASSOC);

            if (!$hdrProbe) {
                $this->lockAuthorizedRemittanceActorByUser($actorUserId, $businessUnitId, 'BUSINESS_MANAGER');
                throw new RuntimeException("COD remittance batch #{$remittanceId} was not found.", self::ERR_NOT_FOUND);
            }

            $allocProbeStmt = $this->db->prepare(
                "SELECT allocation_id, order_id, payment_id
                 FROM courier_cod_remittance_allocation
                 WHERE remittance_id = ? AND allocation_status = 'active'
                 ORDER BY order_id ASC, payment_id ASC"
            );
            $allocProbeStmt->execute([$remittanceId]);
            $probeRows = $allocProbeStmt->fetchAll(PDO::FETCH_ASSOC);

            $candidateOrderIds = [];
            $candidatePaymentIds = [];
            foreach ($probeRows as $pr) {
                $candidateOrderIds[(int)$pr['order_id']] = (int)$pr['order_id'];
                $candidatePaymentIds[(int)$pr['payment_id']] = (int)$pr['payment_id'];
            }
            $candidateOrderIds = array_values($candidateOrderIds);
            sort($candidateOrderIds, SORT_NUMERIC);
            $candidatePaymentIds = array_values($candidatePaymentIds);
            sort($candidatePaymentIds, SORT_NUMERIC);

            // 1. Lock customer_order rows in ascending order_id order.
            $lockedOrders = [];
            if ($candidateOrderIds) {
                $ordPh = implode(',', array_fill(0, count($candidateOrderIds), '?'));
                $ordStmt = $this->db->prepare(
                    "SELECT order_id, business_unit_id, fulfillment_method, order_status, delivery_employee_id,
                            subtotal_amount, delivery_fee, total_amount
                     FROM customer_order
                     WHERE order_id IN ({$ordPh})
                     ORDER BY order_id ASC
                     FOR UPDATE"
                );
                $ordStmt->execute($candidateOrderIds);
                foreach ($ordStmt->fetchAll(PDO::FETCH_ASSOC) as $oRow) {
                    $lockedOrders[(int)$oRow['order_id']] = $oRow;
                }
            }

            // 2. Lock and authorize the active Pet Store Business Manager actor.
            $actorEmployeeId = $this->lockAuthorizedRemittanceActorByUser($actorUserId, $businessUnitId, 'BUSINESS_MANAGER');

            if ((int)$hdrProbe['business_unit_id'] !== $businessUnitId) {
                throw new RuntimeException(
                    "Remittance batch #{$remittanceId} does not belong to business unit #{$businessUnitId}.",
                    self::ERR_FORBIDDEN
                );
            }

            // 3. Lock payment rows and check refunds in ascending payment_id order.
            $lockedPayments = [];
            $refundedPaymentIds = [];
            if ($candidatePaymentIds) {
                $payPh = implode(',', array_fill(0, count($candidatePaymentIds), '?'));
                $payStmt = $this->db->prepare(
                    "SELECT payment_id, order_id, sale_id, invoice_id, payment_type, amount, payment_method, payment_status,
                            collection_channel, collected_by_employee_id, collected_at
                     FROM payment
                     WHERE payment_id IN ({$payPh})
                     ORDER BY payment_id ASC
                     FOR UPDATE"
                );
                $payStmt->execute($candidatePaymentIds);
                foreach ($payStmt->fetchAll(PDO::FETCH_ASSOC) as $pRow) {
                    $lockedPayments[(int)$pRow['payment_id']] = $pRow;
                }

                $refCheckStmt = $this->db->prepare(
                    "SELECT DISTINCT original_payment_id
                     FROM payment
                     WHERE original_payment_id IN ({$payPh})
                       AND payment_type = 'refund'
                       AND payment_status = 'completed'
                     ORDER BY original_payment_id ASC
                     FOR UPDATE"
                );
                $refCheckStmt->execute($candidatePaymentIds);
                foreach ($refCheckStmt->fetchAll(PDO::FETCH_COLUMN) as $rPid) {
                    $refundedPaymentIds[(int)$rPid] = true;
                }
            }

            // 4. Lock parent courier_cod_remittance batch header.
            $hdrStmt = $this->db->prepare(
                "SELECT remittance_id, remittance_reference, business_unit_id, courier_employee_id,
                        expected_total, remitted_total, verified_total, remittance_status,
                        submitted_at, verified_by_employee_id, verified_at, notes
                 FROM courier_cod_remittance
                 WHERE remittance_id = ?
                 FOR UPDATE"
            );
            $hdrStmt->execute([$remittanceId]);
            $header = $hdrStmt->fetch(PDO::FETCH_ASSOC);

            if (!$header) {
                throw new RuntimeException("COD remittance batch #{$remittanceId} was not found.", self::ERR_NOT_FOUND);
            }
            if ((int)$header['business_unit_id'] !== $businessUnitId) {
                throw new RuntimeException(
                    "Remittance batch #{$remittanceId} does not belong to business unit #{$businessUnitId}.",
                    self::ERR_FORBIDDEN
                );
            }

            $courierEmpId = (int)$header['courier_employee_id'];
            if ($actorEmployeeId === $courierEmpId) {
                throw new RuntimeException(
                    "Employee #{$actorEmployeeId} is the courier assigned to remittance batch {$header['remittance_reference']} and cannot collect or verify it.",
                    self::ERR_FORBIDDEN
                );
            }

            $oldBatchStatus = (string)$header['remittance_status'];
            if (!in_array($oldBatchStatus, ['submitted', 'completed'], true)) {
                throw new RuntimeException(
                    "Remittance batch {$header['remittance_reference']} is already '{$oldBatchStatus}' and cannot be processed.",
                    self::ERR_CONFLICT
                );
            }

            // 5. Lock all allocations for this batch in ascending allocation_id order.
            $allocStmt = $this->db->prepare(
                "SELECT allocation_id, remittance_id, payment_id, order_id, business_unit_id,
                        expected_amount, allocated_amount, allocation_status,
                        handover_status, completed_by_employee_id, completed_at,
                        verification_status, verified_by_employee_id, verified_at, verification_mode
                 FROM courier_cod_remittance_allocation
                 WHERE remittance_id = ?
                 ORDER BY allocation_id ASC
                 FOR UPDATE"
            );
            $allocStmt->execute([$remittanceId]);
            $allAllocations = $allocStmt->fetchAll(PDO::FETCH_ASSOC);

            $activeAllocations = array_values(array_filter(
                $allAllocations,
                static fn(array $row): bool => (string)$row['allocation_status'] === 'active'
            ));

            if (!$activeAllocations) {
                throw new RuntimeException(
                    "Remittance batch {$header['remittance_reference']} has no active allocations.",
                    self::ERR_UNPROCESSABLE
                );
            }

            // Validate every active allocation and determine transition operation before modifying any row.
            $plan = [];
            $collectedCount = 0;
            $verifiedCount = 0;
            $unchangedCount = 0;

            foreach ($activeAllocations as $alloc) {
                $allocId = (int)$alloc['allocation_id'];
                $oId = (int)$alloc['order_id'];
                $pId = (int)$alloc['payment_id'];
                $order = $lockedOrders[$oId] ?? null;
                $payment = $lockedPayments[$pId] ?? null;
                $hasRefund = isset($refundedPaymentIds[$pId]);

                $this->assertAllocationEligibleForLifecycleTransition(
                    $alloc,
                    $order,
                    $payment,
                    $hasRefund,
                    $businessUnitId,
                    $actorEmployeeId,
                    $courierEmpId
                );

                $hStatus = (string)$alloc['handover_status'];
                $vStatus = (string)$alloc['verification_status'];

                if ($hStatus === 'completed' && $vStatus === 'verified') {
                    if ($alloc['completed_by_employee_id'] === null || $alloc['completed_at'] === null || $alloc['verified_at'] === null || $alloc['verification_mode'] === null) {
                        throw new RuntimeException(
                            "Allocation #{$allocId} has inconsistent verified metadata.",
                            self::ERR_UNPROCESSABLE
                        );
                    }
                    $unchangedCount++;
                    continue;
                }

                if ($hStatus === 'submitted' && $vStatus === 'pending') {
                    $plan[] = [$alloc, 'manager_collection'];
                    $collectedCount++;
                } elseif ($hStatus === 'completed' && $vStatus === 'pending') {
                    $plan[] = [$alloc, 'manager_manual_verify'];
                    $verifiedCount++;
                } else {
                    throw new RuntimeException(
                        "Allocation #{$allocId} is in an invalid lifecycle state ({$hStatus}/{$vStatus}).",
                        self::ERR_UNPROCESSABLE
                    );
                }
            }

            if (!$plan) {
                throw new RuntimeException(
                    "Remittance batch {$header['remittance_reference']} has no remaining pending allocations to process.",
                    self::ERR_CONFLICT
                );
            }

            // 6. Execute guarded transitions sequentially inside the same transaction.
            foreach ($plan as [$alloc, $opType]) {
                $this->applyAllocationLifecycleTransition($alloc, $remittanceId, $businessUnitId, $actorEmployeeId, $opType, false);
            }

            // 7. Recalculate and persist parent batch header state from active allocations.
            $batchState = $this->recalculateAndPersistBatchHeaderInTransaction($remittanceId, $businessUnitId, $header);

            $processedCount = $collectedCount + $verifiedCount;
            $auditTargetId = $remittanceId <= 4294967295 ? $remittanceId : null;
            $verifierLabel = $batchState['verified_by_employee_id'] !== null ? (string)$batchState['verified_by_employee_id'] : 'none';
            Audit::record(
                $this->db,
                'manager.cod_remittance_batch_processed',
                "Business Manager employee #{$actorEmployeeId} processed COD remittance batch {$header['remittance_reference']} ({$collectedCount} collected, {$verifiedCount} verified, {$unchangedCount} already verified; verified total {$batchState['verified_total']}).",
                $businessUnitId,
                $actorUserId,
                $actorEmployeeId,
                "batch_status:{$oldBatchStatus}",
                "batch_status:{$batchState['remittance_status']}; collected:{$collectedCount}; verified:{$verifiedCount}; unchanged:{$unchangedCount}; batch_verifier:{$verifierLabel}",
                'courier_cod_remittance',
                $auditTargetId
            );

            return [
                'remittance_id' => $remittanceId,
                'remittance_reference' => (string)$batchState['remittance_reference'],
                'remittance_status' => (string)$batchState['remittance_status'],
                'collected_count' => $collectedCount,
                'verified_count' => $verifiedCount,
                'unchanged_count' => $unchangedCount,
                'processed_count' => $processedCount,
                'expected_total' => (string)$batchState['expected_total'],
                'verified_total' => $batchState['verified_total'],
                'verified_by_employee_id' => $batchState['verified_by_employee_id'],
                'verified_at' => $batchState['verified_at'],
                'batch' => $batchState,
            ];
        });
    }

    /**
     * Shared transactional implementation for per-allocation COD remittance lifecycle transitions.
     *
     * Lock hierarchy:
     *   customer_order -> employee -> payment -> business_settings (if receptionist handover)
     *   -> courier_cod_remittance (batch header) -> courier_cod_remittance_allocation (ASC).
     *
     * @return array<string, mixed>
     */
    private function transitionRemittanceAllocation(
        int $allocationId,
        int $actorUserId,
        int $businessUnitId,
        string $operationType
    ): array {
        if ($allocationId <= 0) {
            throw new RuntimeException('Allocation ID must be a positive integer.', self::ERR_UNPROCESSABLE);
        }
        if ($businessUnitId !== self::PET_STORE_UNIT_ID) {
            throw new RuntimeException(
                'COD remittance lifecycle operations are restricted to Pet Store (business unit #1).',
                self::ERR_FORBIDDEN
            );
        }
        if ($actorUserId <= 0) {
            throw new RuntimeException('A valid authenticated user account is required.', self::ERR_FORBIDDEN);
        }

        $requiredRole = 'BUSINESS_MANAGER';

        return $this->runInTransaction(function () use (
            $allocationId,
            $actorUserId,
            $businessUnitId,
            $operationType,
            $requiredRole
        ): array {
            // Probe target allocation PK to determine parent order_id, payment_id, and remittance_id for deterministic lock ordering.
            $probeStmt = $this->db->prepare(
                "SELECT allocation_id, remittance_id, payment_id, order_id, business_unit_id
                 FROM courier_cod_remittance_allocation
                 WHERE allocation_id = ?
                 LIMIT 1"
            );
            $probeStmt->execute([$allocationId]);
            $probe = $probeStmt->fetch(PDO::FETCH_ASSOC);

            if (!$probe) {
                $this->lockAuthorizedRemittanceActorByUser($actorUserId, $businessUnitId, $requiredRole);
                throw new RuntimeException("COD remittance allocation #{$allocationId} was not found.", self::ERR_NOT_FOUND);
            }

            $orderId = (int)$probe['order_id'];
            $paymentId = (int)$probe['payment_id'];
            $remittanceId = (int)$probe['remittance_id'];

            // 1. Lock customer_order row first.
            $ordStmt = $this->db->prepare(
                "SELECT order_id, business_unit_id, fulfillment_method, order_status, delivery_employee_id,
                        subtotal_amount, delivery_fee, total_amount
                 FROM customer_order
                 WHERE order_id = ?
                 FOR UPDATE"
            );
            $ordStmt->execute([$orderId]);
            $order = $ordStmt->fetch(PDO::FETCH_ASSOC);

            // 2. Lock and authorize the active Pet Store employee record for $actorUserId and $requiredRole.
            $actorEmployeeId = $this->lockAuthorizedRemittanceActorByUser($actorUserId, $businessUnitId, $requiredRole);

            if (!$order) {
                throw new RuntimeException("Order #{$orderId} for allocation #{$allocationId} was not found.", self::ERR_NOT_FOUND);
            }
            if ((int)$probe['business_unit_id'] !== $businessUnitId) {
                throw new RuntimeException(
                    "Allocation #{$allocationId} does not belong to business unit #{$businessUnitId}.",
                    self::ERR_FORBIDDEN
                );
            }

            // 3. Lock payment row and verify no completed refund exists.
            $payStmt = $this->db->prepare(
                "SELECT payment_id, order_id, sale_id, invoice_id, payment_type, amount, payment_method, payment_status,
                        collection_channel, collected_by_employee_id, collected_at
                 FROM payment
                 WHERE payment_id = ?
                 FOR UPDATE"
            );
            $payStmt->execute([$paymentId]);
            $payment = $payStmt->fetch(PDO::FETCH_ASSOC);

            if (!$payment || (int)($payment['order_id'] ?? 0) !== $orderId) {
                throw new RuntimeException("Payment #{$paymentId} for allocation #{$allocationId} was not found.", self::ERR_NOT_FOUND);
            }

            $refCheckStmt = $this->db->prepare(
                "SELECT payment_id
                 FROM payment
                 WHERE original_payment_id = ?
                   AND payment_type = 'refund'
                   AND payment_status = 'completed'
                 ORDER BY payment_id ASC
                 FOR UPDATE"
            );
            $refCheckStmt->execute([$paymentId]);
            $hasRefund = $refCheckStmt->fetchColumn() !== false;

            // 4. Auto-verify setting has been removed; never auto-verify or auto-acknowledge.
            $autoVerifyEnabled = false;

            // 5. Lock parent courier_cod_remittance batch header to serialize concurrent transitions on the same batch.
            $hdrStmt = $this->db->prepare(
                "SELECT remittance_id, remittance_reference, business_unit_id, courier_employee_id,
                        expected_total, remitted_total, verified_total, remittance_status,
                        submitted_at, verified_by_employee_id, verified_at, notes
                 FROM courier_cod_remittance
                 WHERE remittance_id = ?
                 FOR UPDATE"
            );
            $hdrStmt->execute([$remittanceId]);
            $header = $hdrStmt->fetch(PDO::FETCH_ASSOC);

            if (!$header) {
                throw new RuntimeException("Parent COD remittance batch #{$remittanceId} was not found.", self::ERR_NOT_FOUND);
            }
            if ((int)$header['business_unit_id'] !== $businessUnitId) {
                throw new RuntimeException(
                    "Remittance batch #{$remittanceId} does not belong to business unit #{$businessUnitId}.",
                    self::ERR_FORBIDDEN
                );
            }

            // 6. Lock all allocation rows for this batch in ascending allocation_id order.
            $allocLockStmt = $this->db->prepare(
                "SELECT allocation_id, remittance_id, payment_id, order_id, business_unit_id,
                        expected_amount, allocated_amount, allocation_status,
                        handover_status, completed_by_employee_id, completed_at,
                        verification_status, verified_by_employee_id, verified_at, verification_mode
                 FROM courier_cod_remittance_allocation
                 WHERE remittance_id = ?
                 ORDER BY allocation_id ASC
                 FOR UPDATE"
            );
            $allocLockStmt->execute([$remittanceId]);
            $batchAllocations = [];
            foreach ($allocLockStmt->fetchAll(PDO::FETCH_ASSOC) as $aRow) {
                $batchAllocations[(int)$aRow['allocation_id']] = $aRow;
            }

            $alloc = $batchAllocations[$allocationId] ?? null;
            if (!$alloc) {
                throw new RuntimeException("COD remittance allocation #{$allocationId} was not found in batch #{$remittanceId}.", self::ERR_NOT_FOUND);
            }

            $courierEmpId = (int)$header['courier_employee_id'];
            $this->assertAllocationEligibleForLifecycleTransition(
                $alloc,
                $order,
                $payment,
                $hasRefund,
                $businessUnitId,
                $actorEmployeeId,
                $courierEmpId
            );

            $batchStatus = (string)$header['remittance_status'];
            if (!in_array($batchStatus, ['submitted', 'completed'], true)) {
                throw new RuntimeException(
                    "Remittance batch {$header['remittance_reference']} is already '{$batchStatus}' and cannot be transitioned.",
                    self::ERR_CONFLICT
                );
            }

            $oldStateSummary = "handover:{$alloc['handover_status']}; verification:{$alloc['verification_status']}; batch:{$batchStatus}";
            $auditActionCode = $this->applyAllocationLifecycleTransition(
                $alloc,
                $remittanceId,
                $businessUnitId,
                $actorEmployeeId,
                $operationType,
                $autoVerifyEnabled
            );

            // 7. Recalculate and persist parent batch header state from all active allocations.
            $batchState = $this->recalculateAndPersistBatchHeaderInTransaction($remittanceId, $businessUnitId, $header);

            // 8. Fetch updated allocation snapshot.
            $freshAllocStmt = $this->db->prepare(
                "SELECT allocation_id, remittance_id, payment_id, order_id, business_unit_id,
                        expected_amount, allocated_amount, allocation_status,
                        handover_status, completed_by_employee_id, completed_at,
                        verification_status, verified_by_employee_id, verified_at, verification_mode
                 FROM courier_cod_remittance_allocation
                 WHERE allocation_id = ?"
            );
            $freshAllocStmt->execute([$allocationId]);
            $updatedAlloc = $freshAllocStmt->fetch(PDO::FETCH_ASSOC);

            $newMode = $updatedAlloc['verification_mode'] !== null ? (string)$updatedAlloc['verification_mode'] : 'none';
            $newStateSummary = "handover:{$updatedAlloc['handover_status']}; verification:{$updatedAlloc['verification_status']}; mode:{$newMode}; batch:{$batchState['remittance_status']}";
            $auditTargetId = $allocationId <= 4294967295 ? $allocationId : null;

            Audit::record(
                $this->db,
                $auditActionCode,
                "Updated COD remittance allocation #{$allocationId} (Order #ORD-{$orderId}, Batch {$header['remittance_reference']}) to {$newStateSummary}.",
                $businessUnitId,
                $actorUserId,
                $actorEmployeeId,
                $oldStateSummary,
                $newStateSummary,
                'courier_cod_remittance_allocation',
                $auditTargetId
            );

            return [
                'allocation_id' => (int)$updatedAlloc['allocation_id'],
                'remittance_id' => (int)$updatedAlloc['remittance_id'],
                'payment_id' => (int)$updatedAlloc['payment_id'],
                'order_id' => (int)$updatedAlloc['order_id'],
                'business_unit_id' => (int)$updatedAlloc['business_unit_id'],
                'expected_amount' => (string)$updatedAlloc['expected_amount'],
                'allocated_amount' => (string)$updatedAlloc['allocated_amount'],
                'allocation_status' => (string)$updatedAlloc['allocation_status'],
                'handover_status' => (string)$updatedAlloc['handover_status'],
                'completed_by_employee_id' => $updatedAlloc['completed_by_employee_id'] !== null ? (int)$updatedAlloc['completed_by_employee_id'] : null,
                'completed_at' => $updatedAlloc['completed_at'] !== null ? (string)$updatedAlloc['completed_at'] : null,
                'verification_status' => (string)$updatedAlloc['verification_status'],
                'verified_by_employee_id' => $updatedAlloc['verified_by_employee_id'] !== null ? (int)$updatedAlloc['verified_by_employee_id'] : null,
                'verified_at' => $updatedAlloc['verified_at'] !== null ? (string)$updatedAlloc['verified_at'] : null,
                'verification_mode' => $updatedAlloc['verification_mode'] !== null ? (string)$updatedAlloc['verification_mode'] : null,
                'remittance_reference' => (string)$batchState['remittance_reference'],
                'remittance_status' => (string)$batchState['remittance_status'],
                'batch_verified_total' => $batchState['verified_total'],
                'batch_verified_by_employee_id' => $batchState['verified_by_employee_id'],
                'batch_verified_at' => $batchState['verified_at'],
                'batch' => $batchState,
            ];
        });
    }

    /**
     * Validate parent order/payment/refund/unit, strict non-self receipt (for ALL actors including
     * System Administrators), and exact subtotal parity for a locked active allocation row.
     *
     * @param array<string, mixed> $alloc
     * @param array<string, mixed>|null $order
     * @param array<string, mixed>|null $payment
     */
    private function assertAllocationEligibleForReceiptAcknowledgment(
        array $alloc,
        ?array $order,
        ?array $payment,
        bool $hasRefund,
        int $businessUnitId,
        int $actorUserId,
        int $actorEmployeeId,
        int $courierEmpId
    ): void {
        $allocationId = (int)$alloc['allocation_id'];
        $orderId = (int)$alloc['order_id'];
        $paymentId = (int)$alloc['payment_id'];

        if ((int)$alloc['business_unit_id'] !== $businessUnitId) {
            throw new RuntimeException(
                "Allocation #{$allocationId} does not belong to business unit #{$businessUnitId}.",
                self::ERR_FORBIDDEN
            );
        }
        if ((string)$alloc['allocation_status'] !== 'active') {
            throw new RuntimeException(
                "Allocation #{$allocationId} is not active (current: {$alloc['allocation_status']}).",
                self::ERR_CONFLICT
            );
        }
        if (!$order) {
            throw new RuntimeException("Order #{$orderId} for allocation #{$allocationId} was not found.", self::ERR_NOT_FOUND);
        }
        if ((int)$order['business_unit_id'] !== $businessUnitId) {
            throw new RuntimeException(
                "Order #{$orderId} for allocation #{$allocationId} does not belong to business unit #{$businessUnitId}.",
                self::ERR_FORBIDDEN
            );
        }
        if (!$payment || (int)($payment['order_id'] ?? 0) !== $orderId) {
            throw new RuntimeException("Payment #{$paymentId} for allocation #{$allocationId} was not found.", self::ERR_NOT_FOUND);
        }
        if ($hasRefund || (string)$payment['payment_status'] === 'refunded') {
            throw new RuntimeException(
                "Payment #{$paymentId} has been refunded and its COD remittance allocation cannot be acknowledged.",
                self::ERR_CONFLICT
            );
        }
        if ((string)$order['fulfillment_method'] !== 'delivery' || (string)$order['order_status'] !== 'completed') {
            throw new RuntimeException(
                "Order #ORD-{$orderId} must remain a completed delivery order.",
                self::ERR_CONFLICT
            );
        }
        if (
            (string)$payment['payment_type'] !== 'payment'
            || (string)$payment['payment_status'] !== 'completed'
            || (string)($payment['collection_channel'] ?? '') !== 'courier_cod'
            || $payment['collected_at'] === null
        ) {
            throw new RuntimeException(
                "Payment #{$paymentId} is not a completed courier_cod payment.",
                self::ERR_CONFLICT
            );
        }

        // Strict self-receipt prohibition for EVERY actor (no System Administrator bypass).
        $collectorEmpId = (int)($payment['collected_by_employee_id'] ?? 0);
        $deliveryEmpId = (int)($order['delivery_employee_id'] ?? 0);
        if (
            $actorEmployeeId === $courierEmpId
            || $actorEmployeeId === $collectorEmpId
            || $actorEmployeeId === $deliveryEmpId
        ) {
            throw new RuntimeException(
                "Employee #{$actorEmployeeId} cannot acknowledge receipt for their own submitted COD remittance (Order #ORD-{$orderId}).",
                self::ERR_FORBIDDEN
            );
        }

        $sourceEmpIds = array_values(array_unique(array_filter(
            [$courierEmpId, $collectorEmpId, $deliveryEmpId],
            static fn(int $id): bool => $id > 0
        )));
        if ($sourceEmpIds) {
            $empPh = implode(',', array_fill(0, count($sourceEmpIds), '?'));
            $srcUserStmt = $this->db->prepare(
                "SELECT 1 FROM employee WHERE employee_id IN ({$empPh}) AND user_account_id = ? LIMIT 1"
            );
            $srcUserStmt->execute([...$sourceEmpIds, $actorUserId]);
            if ($srcUserStmt->fetchColumn() !== false) {
                throw new RuntimeException(
                    "User #{$actorUserId} cannot acknowledge receipt for their own submitted COD remittance (Order #ORD-{$orderId}).",
                    self::ERR_FORBIDDEN
                );
            }
        }

        $subtotalCents = $this->parseDecimalToCents((string)($order['subtotal_amount'] ?? ''), "Order #ORD-{$orderId} subtotal", true);
        $expectedAllocCents = $this->parseDecimalToCents((string)$alloc['expected_amount'], "Allocation #{$allocationId} expected amount", true);
        $allocatedCents = $this->parseDecimalToCents((string)$alloc['allocated_amount'], "Allocation #{$allocationId} allocated amount", true);
        if ($subtotalCents <= 0 || $expectedAllocCents !== $subtotalCents || $allocatedCents !== $expectedAllocCents) {
            throw new RuntimeException(
                "Allocation #{$allocationId} financial amounts do not match Order #ORD-{$orderId} purchase subtotal.",
                self::ERR_UNPROCESSABLE
            );
        }
    }

    /**
     * Derive and persist parent courier_cod_remittance header remittance_status from receipt events
     * without touching legacy verified_* columns.
     *
     * @param array<string, mixed> $lockedHeader
     * @param array<int, array<string, mixed>> $batchAllocations
     * @param array<int, array<string, mixed>> $legacyByAlloc
     * @param array<int, array<string, array<string, mixed>>> $eventsByAllocRole
     * @return array{remittance_id:int, remittance_reference:string, remittance_status:string, expected_total:string, remitted_total:string}
     */
    private function recalculateAndPersistReceiptBatchHeaderInTransaction(
        int $remittanceId,
        int $businessUnitId,
        array $lockedHeader,
        array $batchAllocations,
        array $legacyByAlloc,
        array $eventsByAllocRole
    ): array {
        $this->assertInTransaction('Remittance receipt batch header derivation');

        $activeAllocations = array_values(array_filter(
            $batchAllocations,
            static fn(array $row): bool => (string)$row['allocation_status'] === 'active'
        ));
        if (!$activeAllocations) {
            throw new RuntimeException(
                "Remittance batch #{$remittanceId} has no active allocations.",
                self::ERR_UNPROCESSABLE
            );
        }

        $headerExpectedCents = $this->parseDecimalToCents((string)$lockedHeader['expected_total'], "Batch #{$remittanceId} expected_total", true);
        $headerRemittedCents = $this->parseDecimalToCents((string)$lockedHeader['remitted_total'], "Batch #{$remittanceId} remitted_total", true);
        if ($headerExpectedCents <= 0 || $headerRemittedCents !== $headerExpectedCents) {
            throw new RuntimeException(
                "Remittance batch #{$remittanceId} header totals are inconsistent.",
                self::ERR_UNPROCESSABLE
            );
        }

        $sumExpectedCents = 0;
        $openAllocCount = 0;
        $managerReceivedOpenCount = 0;
        foreach ($activeAllocations as $a) {
            $aid = (int)$a['allocation_id'];
            $expCents = $this->parseDecimalToCents((string)$a['expected_amount'], "Allocation #{$aid} expected_amount", true);
            $allocCents = $this->parseDecimalToCents((string)$a['allocated_amount'], "Allocation #{$aid} allocated_amount", true);
            if ($expCents <= 0 || $allocCents !== $expCents) {
                throw new RuntimeException(
                    "Allocation #{$aid} in batch #{$remittanceId} has invalid amount bounds.",
                    self::ERR_UNPROCESSABLE
                );
            }
            if ($expCents > self::MAX_MONEY_CENTS - $sumExpectedCents) {
                throw new RuntimeException('Remittance batch total exceeds maximum supported DECIMAL(12,2) limit.', self::ERR_UNPROCESSABLE);
            }
            $sumExpectedCents += $expCents;

            $isLegacyClosed = !empty($legacyByAlloc[$aid]) && (int)$legacyByAlloc[$aid]['is_historically_closed'] === 1;
            if (!$isLegacyClosed) {
                $openAllocCount++;
                if (isset($eventsByAllocRole[$aid][self::RECEIPT_ROLE_BUSINESS_MANAGER])) {
                    $managerReceivedOpenCount++;
                }
            }
        }

        if ($sumExpectedCents !== $headerExpectedCents) {
            throw new RuntimeException(
                "Active allocation sum does not match Batch #{$remittanceId} expected_total.",
                self::ERR_UNPROCESSABLE
            );
        }

        $oldStatus = (string)$lockedHeader['remittance_status'];
        if ($openAllocCount > 0 && $managerReceivedOpenCount === $openAllocCount) {
            $derivedStatus = 'received';
        } else {
            $derivedStatus = $oldStatus;
        }

        if ($derivedStatus !== $oldStatus) {
            $updHdr = $this->db->prepare(
                "UPDATE courier_cod_remittance
                 SET remittance_status = ?,
                     updated_at = NOW()
                 WHERE remittance_id = ?
                   AND business_unit_id = ?"
            );
            $updHdr->execute([$derivedStatus, $remittanceId, $businessUnitId]);
        }

        return [
            'remittance_id' => $remittanceId,
            'remittance_reference' => (string)$lockedHeader['remittance_reference'],
            'remittance_status' => $derivedStatus,
            'expected_total' => $this->formatCents($headerExpectedCents),
            'remitted_total' => $this->formatCents($headerRemittedCents),
        ];
    }

    /**
     * @deprecated Pending Stage 3 Business Manager remittance redesign.
     * Validate parent order/payment/refund/unit/non-self courier and exact subtotal parity
     * for a locked active allocation row inside an open transaction.
     *
     * @param array<string, mixed> $alloc
     * @param array<string, mixed>|null $order
     * @param array<string, mixed>|null $payment
     */
    private function assertAllocationEligibleForLifecycleTransition(
        array $alloc,
        ?array $order,
        ?array $payment,
        bool $hasRefund,
        int $businessUnitId,
        int $actorEmployeeId,
        int $courierEmpId
    ): void {
        $allocationId = (int)$alloc['allocation_id'];
        $orderId = (int)$alloc['order_id'];
        $paymentId = (int)$alloc['payment_id'];

        if ((int)$alloc['business_unit_id'] !== $businessUnitId) {
            throw new RuntimeException(
                "Allocation #{$allocationId} does not belong to business unit #{$businessUnitId}.",
                self::ERR_FORBIDDEN
            );
        }
        if ((string)$alloc['allocation_status'] !== 'active') {
            throw new RuntimeException(
                "Allocation #{$allocationId} is not active (current: {$alloc['allocation_status']}).",
                self::ERR_CONFLICT
            );
        }
        if (!$order) {
            throw new RuntimeException("Order #{$orderId} for allocation #{$allocationId} was not found.", self::ERR_NOT_FOUND);
        }
        if ((int)$order['business_unit_id'] !== $businessUnitId) {
            throw new RuntimeException(
                "Order #{$orderId} for allocation #{$allocationId} does not belong to business unit #{$businessUnitId}.",
                self::ERR_FORBIDDEN
            );
        }
        if (!$payment || (int)($payment['order_id'] ?? 0) !== $orderId) {
            throw new RuntimeException("Payment #{$paymentId} for allocation #{$allocationId} was not found.", self::ERR_NOT_FOUND);
        }
        if ($hasRefund || (string)$payment['payment_status'] === 'refunded') {
            throw new RuntimeException(
                "Payment #{$paymentId} has been refunded and its COD remittance allocation cannot be transitioned.",
                self::ERR_CONFLICT
            );
        }
        if ((string)$order['fulfillment_method'] !== 'delivery' || (string)$order['order_status'] !== 'completed') {
            throw new RuntimeException(
                "Order #ORD-{$orderId} must remain a completed delivery order.",
                self::ERR_CONFLICT
            );
        }
        if (
            (string)$payment['payment_type'] !== 'payment'
            || (string)$payment['payment_status'] !== 'completed'
            || (string)($payment['collection_channel'] ?? '') !== 'courier_cod'
            || $payment['collected_at'] === null
        ) {
            throw new RuntimeException(
                "Payment #{$paymentId} is not a completed courier_cod payment.",
                self::ERR_CONFLICT
            );
        }

        $collectorEmpId = (int)($payment['collected_by_employee_id'] ?? 0);
        $deliveryEmpId = (int)($order['delivery_employee_id'] ?? 0);
        $actorIsSuper = $this->isActiveSuperAdminEmployee($actorEmployeeId);
        if (!$actorIsSuper && ($actorEmployeeId === $courierEmpId || $actorEmployeeId === $collectorEmpId || $actorEmployeeId === $deliveryEmpId)) {
            throw new RuntimeException(
                "Employee #{$actorEmployeeId} is the courier assigned to Order #ORD-{$orderId} and cannot complete or verify its COD remittance allocation.",
                self::ERR_FORBIDDEN
            );
        }

        $subtotalCents = $this->parseDecimalToCents((string)($order['subtotal_amount'] ?? ''), "Order #ORD-{$orderId} subtotal", true);
        $expectedAllocCents = $this->parseDecimalToCents((string)$alloc['expected_amount'], "Allocation #{$allocationId} expected amount", true);
        $allocatedCents = $this->parseDecimalToCents((string)$alloc['allocated_amount'], "Allocation #{$allocationId} allocated amount", true);
        if ($subtotalCents <= 0 || $expectedAllocCents !== $subtotalCents || $allocatedCents !== $expectedAllocCents) {
            throw new RuntimeException(
                "Allocation #{$allocationId} financial amounts do not match Order #ORD-{$orderId} purchase subtotal.",
                self::ERR_UNPROCESSABLE
            );
        }
    }

    /**
     * Execute the guarded single-allocation UPDATE for receptionist handover, manager direct collection,
     * or manager manual verification, returning the corresponding audit action code.
     *
     * @param array<string, mixed> $alloc
     */
    private function applyAllocationLifecycleTransition(
        array $alloc,
        int $remittanceId,
        int $businessUnitId,
        int $actorEmployeeId,
        string $operationType,
        bool $autoVerifyEnabled = false
    ): string {
        $this->assertInTransaction('Allocation lifecycle transition');

        $allocationId = (int)$alloc['allocation_id'];
        $curHandover = (string)$alloc['handover_status'];
        $curVerification = (string)$alloc['verification_status'];

        if ($operationType === 'manager_collection') {
            if ($curHandover !== 'submitted' || $curVerification !== 'pending' || $alloc['completed_by_employee_id'] !== null || $alloc['completed_at'] !== null) {
                throw new RuntimeException(
                    "Allocation #{$allocationId} is no longer awaiting handover and cannot use direct manager collection.",
                    self::ERR_CONFLICT
                );
            }

            $updStmt = $this->db->prepare(
                "UPDATE courier_cod_remittance_allocation
                 SET handover_status = 'completed',
                     completed_by_employee_id = ?,
                     completed_at = UTC_TIMESTAMP(),
                     verification_status = 'verified',
                     verified_by_employee_id = ?,
                     verified_at = UTC_TIMESTAMP(),
                     verification_mode = 'manager_collection',
                     updated_at = NOW()
                 WHERE allocation_id = ?
                   AND remittance_id = ?
                   AND business_unit_id = ?
                   AND allocation_status = 'active'
                   AND handover_status = 'submitted'
                   AND completed_by_employee_id IS NULL
                   AND completed_at IS NULL
                   AND verification_status = 'pending'
                   AND verified_by_employee_id IS NULL
                   AND verified_at IS NULL
                   AND verification_mode IS NULL"
            );
            $updStmt->execute([$actorEmployeeId, $actorEmployeeId, $allocationId, $remittanceId, $businessUnitId]);

            if ($updStmt->rowCount() !== 1) {
                throw new RuntimeException(
                    "Allocation #{$allocationId} could not be collected due to a concurrent state change.",
                    self::ERR_CONFLICT
                );
            }
            return 'manager.cod_remittance_allocation_collected';
        }

        if ($operationType === 'manager_manual_verify') {
            if ($curHandover !== 'completed' || $alloc['completed_by_employee_id'] === null || $alloc['completed_at'] === null) {
                throw new RuntimeException(
                    "Allocation #{$allocationId} must complete handover before manual verification.",
                    self::ERR_CONFLICT
                );
            }
            if ($curVerification !== 'pending' || $alloc['verified_by_employee_id'] !== null || $alloc['verified_at'] !== null || $alloc['verification_mode'] !== null) {
                throw new RuntimeException(
                    "Allocation #{$allocationId} has already been verified.",
                    self::ERR_CONFLICT
                );
            }

            $updStmt = $this->db->prepare(
                "UPDATE courier_cod_remittance_allocation
                 SET verification_status = 'verified',
                     verified_by_employee_id = ?,
                     verified_at = UTC_TIMESTAMP(),
                     verification_mode = 'manual',
                     updated_at = NOW()
                 WHERE allocation_id = ?
                   AND remittance_id = ?
                   AND business_unit_id = ?
                   AND allocation_status = 'active'
                   AND handover_status = 'completed'
                   AND completed_by_employee_id = ?
                   AND completed_at = ?
                   AND verification_status = 'pending'
                   AND verified_by_employee_id IS NULL
                   AND verified_at IS NULL
                   AND verification_mode IS NULL"
            );
            $updStmt->execute([
                $actorEmployeeId,
                $allocationId,
                $remittanceId,
                $businessUnitId,
                (int)$alloc['completed_by_employee_id'],
                (string)$alloc['completed_at'],
            ]);

            if ($updStmt->rowCount() !== 1) {
                throw new RuntimeException(
                    "Allocation #{$allocationId} could not be verified due to a concurrent state change.",
                    self::ERR_CONFLICT
                );
            }
            return 'manager.cod_remittance_allocation_verified';
        }

        throw new RuntimeException("Unsupported remittance operation: {$operationType}", self::ERR_UNPROCESSABLE);
    }

    /**
     * Derive and persist parent courier_cod_remittance header state from its active allocations.
     * Assumes parent header and active allocations are already locked FOR UPDATE in the current transaction.
     *
     * @param array<string, mixed> $lockedHeader
     * @return array{remittance_id:int, remittance_reference:string, remittance_status:string, expected_total:string, remitted_total:string, verified_total:?string, verified_by_employee_id:?int, verified_at:?string}
     */
    private function recalculateAndPersistBatchHeaderInTransaction(
        int $remittanceId,
        int $businessUnitId,
        array $lockedHeader
    ): array {
        $this->assertInTransaction('Remittance batch header derivation');

        $allocStmt = $this->db->prepare(
            "SELECT allocation_id, expected_amount, allocated_amount,
                    handover_status, completed_by_employee_id, completed_at,
                    verification_status, verified_by_employee_id, verified_at, verification_mode
             FROM courier_cod_remittance_allocation
             WHERE remittance_id = ?
               AND business_unit_id = ?
               AND allocation_status = 'active'
             ORDER BY allocation_id ASC
             FOR UPDATE"
        );
        $allocStmt->execute([$remittanceId, $businessUnitId]);
        $activeAllocations = $allocStmt->fetchAll(PDO::FETCH_ASSOC);

        if (!$activeAllocations) {
            throw new RuntimeException(
                "Remittance batch #{$remittanceId} has no active allocations.",
                self::ERR_UNPROCESSABLE
            );
        }

        $headerExpectedCents = $this->parseDecimalToCents((string)$lockedHeader['expected_total'], "Batch #{$remittanceId} expected_total", true);
        $headerRemittedCents = $this->parseDecimalToCents((string)$lockedHeader['remitted_total'], "Batch #{$remittanceId} remitted_total", true);
        if ($headerExpectedCents <= 0 || $headerRemittedCents !== $headerExpectedCents) {
            throw new RuntimeException(
                "Remittance batch #{$remittanceId} header totals are inconsistent.",
                self::ERR_UNPROCESSABLE
            );
        }

        $sumExpectedCents = 0;
        $submittedHandoverCount = 0;
        $completedHandoverCount = 0;
        $pendingVerificationCount = 0;
        $verifiedCount = 0;
        $hasNullVerifierOnVerified = false;
        $nonNullVerifierIds = [];
        $latestVerifiedAt = null;

        foreach ($activeAllocations as $a) {
            $aid = (int)$a['allocation_id'];
            $expCents = $this->parseDecimalToCents((string)$a['expected_amount'], "Allocation #{$aid} expected_amount", true);
            $allocCents = $this->parseDecimalToCents((string)$a['allocated_amount'], "Allocation #{$aid} allocated_amount", true);
            if ($expCents <= 0 || $allocCents !== $expCents) {
                throw new RuntimeException(
                    "Allocation #{$aid} in batch #{$remittanceId} has invalid amount bounds.",
                    self::ERR_UNPROCESSABLE
                );
            }
            if ($expCents > self::MAX_MONEY_CENTS - $sumExpectedCents) {
                throw new RuntimeException('Remittance batch total exceeds maximum supported DECIMAL(12,2) limit.', self::ERR_UNPROCESSABLE);
            }
            $sumExpectedCents += $expCents;

            $hStatus = (string)$a['handover_status'];
            $vStatus = (string)$a['verification_status'];

            if ($hStatus === 'submitted') {
                $submittedHandoverCount++;
            } elseif ($hStatus === 'completed') {
                $completedHandoverCount++;
            } else {
                throw new RuntimeException("Allocation #{$aid} has unsupported handover_status '{$hStatus}'.", self::ERR_UNPROCESSABLE);
            }

            if ($vStatus === 'pending') {
                $pendingVerificationCount++;
            } elseif ($vStatus === 'verified') {
                $verifiedCount++;
                if ($a['verified_by_employee_id'] === null) {
                    $hasNullVerifierOnVerified = true;
                } else {
                    $nonNullVerifierIds[(int)$a['verified_by_employee_id']] = true;
                }
                $vAt = $a['verified_at'] !== null ? (string)$a['verified_at'] : null;
                if ($vAt !== null && ($latestVerifiedAt === null || $vAt > $latestVerifiedAt)) {
                    $latestVerifiedAt = $vAt;
                }
            } else {
                throw new RuntimeException("Allocation #{$aid} has unsupported verification_status '{$vStatus}'.", self::ERR_UNPROCESSABLE);
            }
        }

        if ($sumExpectedCents !== $headerExpectedCents) {
            throw new RuntimeException(
                "Active allocation sum does not match Batch #{$remittanceId} expected_total.",
                self::ERR_UNPROCESSABLE
            );
        }

        $totalActive = count($activeAllocations);
        $expectedFormatted = $this->formatCents($headerExpectedCents);
        $remittedFormatted = $this->formatCents($headerRemittedCents);

        if ($submittedHandoverCount > 0) {
            $derivedStatus = 'submitted';
            $derivedVerifiedTotal = null;
            $derivedVerifiedByEmpId = null;
            $derivedVerifiedAt = null;
        } elseif ($completedHandoverCount === $totalActive && $pendingVerificationCount > 0) {
            $derivedStatus = 'completed';
            $derivedVerifiedTotal = null;
            $derivedVerifiedByEmpId = null;
            $derivedVerifiedAt = null;
        } elseif ($completedHandoverCount === $totalActive && $verifiedCount === $totalActive && $pendingVerificationCount === 0) {
            $derivedStatus = 'verified';
            $derivedVerifiedTotal = $expectedFormatted;
            if (!$hasNullVerifierOnVerified && count($nonNullVerifierIds) === 1) {
                $derivedVerifiedByEmpId = (int)array_key_first($nonNullVerifierIds);
                if ($derivedVerifiedByEmpId === (int)$lockedHeader['courier_employee_id']) {
                    throw new RuntimeException(
                        'Batch verifier cannot match the submitting courier employee.',
                        self::ERR_FORBIDDEN
                    );
                }
            } else {
                $derivedVerifiedByEmpId = null;
            }
            $derivedVerifiedAt = $latestVerifiedAt ?? gmdate('Y-m-d H:i:s');
        } else {
            throw new RuntimeException(
                "Inconsistent allocation lifecycle state in batch #{$remittanceId}.",
                self::ERR_UNPROCESSABLE
            );
        }

        $updHdr = $this->db->prepare(
            "UPDATE courier_cod_remittance
             SET remittance_status = ?,
                 verified_total = ?,
                 verified_by_employee_id = ?,
                 verified_at = ?,
                 updated_at = NOW()
             WHERE remittance_id = ?
               AND business_unit_id = ?"
        );
        $updHdr->execute([
            $derivedStatus,
            $derivedVerifiedTotal,
            $derivedVerifiedByEmpId,
            $derivedVerifiedAt,
            $remittanceId,
            $businessUnitId,
        ]);

        return [
            'remittance_id' => $remittanceId,
            'remittance_reference' => (string)$lockedHeader['remittance_reference'],
            'remittance_status' => $derivedStatus,
            'expected_total' => $expectedFormatted,
            'remitted_total' => $remittedFormatted,
            'verified_total' => $derivedVerifiedTotal,
            'verified_by_employee_id' => $derivedVerifiedByEmpId,
            'verified_at' => $derivedVerifiedAt,
        ];
    }

    /**
     * Resolve and lock the authenticated actor's active employee record in Pet Store (business_unit_id = 1)
     * and verify active user_account, active business_unit, and unit-scoped role assignment.
     * Never accepts an arbitrary employee_id from request parameters.
     */
    private function lockAuthorizedRemittanceActorByUser(
        int $actorUserId,
        int $businessUnitId,
        string $requiredRole
    ): int {
        if ($actorUserId <= 0) {
            throw new RuntimeException('A valid authenticated user account is required.', self::ERR_FORBIDDEN);
        }
        if ($businessUnitId !== self::PET_STORE_UNIT_ID) {
            throw new RuntimeException(
                'COD remittance lifecycle operations are restricted to Pet Store (business unit #1).',
                self::ERR_FORBIDDEN
            );
        }

        $empStmt = $this->db->prepare(
            "SELECT e.employee_id, e.user_account_id, e.business_unit_id, e.employee_status,
                    ua.account_status, COALESCE(ua.is_super_admin, 0) AS is_super_admin,
                    bu.business_unit_status
             FROM employee e
             LEFT JOIN user_account ua ON ua.user_account_id = e.user_account_id
             LEFT JOIN business_unit bu ON bu.business_unit_id = e.business_unit_id
             WHERE e.user_account_id = ?
             ORDER BY (e.business_unit_id = ?) DESC, e.employee_id ASC
             FOR UPDATE"
        );
        $empStmt->execute([$actorUserId, $businessUnitId]);
        $empRows = $empStmt->fetchAll(PDO::FETCH_ASSOC);

        if (!$empRows) {
            throw new RuntimeException(
                "User #{$actorUserId} does not have an employee record for COD remittance operations.",
                self::ERR_FORBIDDEN
            );
        }

        $isSuper = !empty($empRows[0]['is_super_admin']);
        $matchedEmp = null;
        foreach ($empRows as $row) {
            if ((int)($row['business_unit_id'] ?? 0) === $businessUnitId && (string)($row['employee_status'] ?? '') === 'active') {
                $matchedEmp = $row;
                break;
            }
        }
        if (!$matchedEmp && $isSuper) {
            foreach ($empRows as $row) {
                if ((string)($row['employee_status'] ?? '') === 'active') {
                    $matchedEmp = $row;
                    break;
                }
            }
        }

        if (!$matchedEmp) {
            throw new RuntimeException(
                "User #{$actorUserId} does not have an active employee assignment in business unit #{$businessUnitId}.",
                self::ERR_FORBIDDEN
            );
        }

        if ((string)($matchedEmp['account_status'] ?? '') !== 'active') {
            throw new RuntimeException("User account #{$actorUserId} is inactive or suspended.", self::ERR_FORBIDDEN);
        }

        if ($isSuper) {
            if (!$this->isBusinessUnitActive($businessUnitId)) {
                throw new RuntimeException("Business unit #{$businessUnitId} is inactive.", self::ERR_FORBIDDEN);
            }
            return (int)$matchedEmp['employee_id'];
        }

        if ((string)($matchedEmp['business_unit_status'] ?? '') !== 'active') {
            throw new RuntimeException("Business unit #{$businessUnitId} is inactive.", self::ERR_FORBIDDEN);
        }

        if (!$this->userHasUnitRole($actorUserId, $businessUnitId, $requiredRole)) {
            throw new RuntimeException(
                "This COD remittance action requires an active {$requiredRole} role assignment in business unit #{$businessUnitId}.",
                self::ERR_FORBIDDEN
            );
        }

        return (int)$matchedEmp['employee_id'];
    }

    /**
     * Shared transactional COD/cash collection confirmation for completed delivery and pickup orders.
     *
     * @return array{payment_id:int, order_id:int, amount:float, payment_status:string, collection_channel:string, collected_by_employee_id:int}
     */
    private function collectOrderCodInTransaction(
        int $orderId,
        int $businessUnitId,
        int $collectorEmployeeId,
        int $actorUserId,
        string $expectedMethod,
        string $collectionChannel,
        bool $requireAssignedCourier,
        string $auditActionCode
    ): array {
        // 1. Lock customer_order row and verify unit, fulfillment method, ownership, and completion status.
        $ordStmt = $this->db->prepare(
            "SELECT order_id, business_unit_id, fulfillment_method, order_status, delivery_employee_id,
                    subtotal_amount, delivery_fee, total_amount
             FROM customer_order
             WHERE order_id = ? AND business_unit_id = ?
             FOR UPDATE"
        );
        $ordStmt->execute([$orderId, $businessUnitId]);
        $order = $ordStmt->fetch(PDO::FETCH_ASSOC);

        if (!$order) {
            throw new RuntimeException("Order #{$orderId} was not found for business unit #{$businessUnitId}.", self::ERR_NOT_FOUND);
        }
        if ((string)$order['fulfillment_method'] !== $expectedMethod) {
            throw new RuntimeException(
                "Order #ORD-{$orderId} is a {$order['fulfillment_method']} order and cannot use the {$collectionChannel} collection workflow.",
                self::ERR_FORBIDDEN
            );
        }
        $assignedEmpId = (int)($order['delivery_employee_id'] ?? 0);
        if ($requireAssignedCourier && $assignedEmpId !== $collectorEmployeeId && !$this->isActiveSuperAdminUser($actorUserId)) {
            throw new RuntimeException(
                "Only the assigned courier may confirm COD collection for Order #ORD-{$orderId}.",
                self::ERR_FORBIDDEN
            );
        }
        if ((string)$order['order_status'] !== 'completed') {
            $requiredStage = $expectedMethod === 'delivery' ? 'Completed (delivered)' : 'Completed (handed over)';
            throw new RuntimeException(
                "Order #ORD-{$orderId} must reach {$requiredStage} before COD collection can be confirmed (current: {$order['order_status']}).",
                self::ERR_CONFLICT
            );
        }

        // 2. Lock employee record and verify active account, employee, business-unit, and role authorization.
        $this->lockAuthorizedCollectorEmployee($collectorEmployeeId, $businessUnitId, $actorUserId, $collectionChannel);

        // 3. Lock payment rows for this order in ascending payment_id order.
        $payStmt = $this->db->prepare(
            "SELECT payment_id, order_id, sale_id, invoice_id, payment_type, amount, payment_method, payment_status,
                    collection_channel, collected_by_employee_id, collected_at
             FROM payment
             WHERE order_id = ?
             ORDER BY payment_id ASC
             FOR UPDATE"
        );
        $payStmt->execute([$orderId]);
        $payments = $payStmt->fetchAll(PDO::FETCH_ASSOC);

        if (!$payments) {
            throw new RuntimeException("Order #ORD-{$orderId} has no payment record to collect.", self::ERR_UNPROCESSABLE);
        }

        $pendingCodPayments = [];
        foreach ($payments as $p) {
            $type = (string)$p['payment_type'];
            $status = (string)$p['payment_status'];

            if ($status === 'refunded' || ($type === 'refund' && $status === 'completed')) {
                throw new RuntimeException("Order #ORD-{$orderId} has been refunded and cannot be marked collected.", self::ERR_CONFLICT);
            }
            if ($type !== 'payment') {
                continue;
            }
            if ($status === 'completed' || $p['collection_channel'] !== null || $p['collected_at'] !== null) {
                throw new RuntimeException("Payment #{$p['payment_id']} for Order #ORD-{$orderId} has already been collected/completed.", self::ERR_CONFLICT);
            }
            if ($status === 'pending' && in_array(strtolower(trim((string)$p['payment_method'])), ['cod', 'cash'], true)) {
                $pendingCodPayments[] = $p;
            }
        }

        if (count($pendingCodPayments) === 0) {
            throw new RuntimeException("Order #ORD-{$orderId} does not have a pending COD/cash payment eligible for collection.", self::ERR_UNPROCESSABLE);
        }
        if (count($pendingCodPayments) > 1) {
            throw new RuntimeException("Order #ORD-{$orderId} has multiple pending COD payment rows.", self::ERR_CONFLICT);
        }

        $targetPay = $pendingCodPayments[0];
        $paymentId = (int)$targetPay['payment_id'];
        $amount = (float)$targetPay['amount'];

        if ($targetPay['sale_id'] !== null || $targetPay['invoice_id'] !== null) {
            throw new RuntimeException("Payment #{$paymentId} has inconsistent parent links.", self::ERR_UNPROCESSABLE);
        }

        $updPay = $this->db->prepare(
            "UPDATE payment
             SET payment_status = 'completed',
                 collection_channel = ?,
                 collected_by_employee_id = ?,
                 collected_at = UTC_TIMESTAMP(),
                 updated_at = NOW()
             WHERE payment_id = ?
               AND order_id = ?
               AND payment_type = 'payment'
               AND payment_status = 'pending'
               AND collection_channel IS NULL
               AND collected_at IS NULL
               AND collected_by_employee_id IS NULL"
        );
        $updPay->execute([$collectionChannel, $collectorEmployeeId, $paymentId, $orderId]);
        if ($updPay->rowCount() !== 1) {
            throw new RuntimeException("Payment #{$paymentId} could not be confirmed as collected due to a concurrent update.", self::ERR_CONFLICT);
        }

        Audit::record(
            $this->db,
            $auditActionCode,
            "Confirmed {$collectionChannel} COD collection of " . number_format($amount, 2, '.', '') . " for Order #ORD-{$orderId} (Payment #{$paymentId}).",
            $businessUnitId,
            $actorUserId,
            $collectorEmployeeId,
            'payment_status:pending; channel:none',
            "payment_status:completed; channel:{$collectionChannel}",
            'payment',
            $paymentId
        );

        $autoRemittance = null;
        if ($collectionChannel === 'courier_cod' && $businessUnitId === self::PET_STORE_UNIT_ID) {
            $autoRemittance = $this->createAutoCourierCodRemittanceInTransaction(
                $order,
                $paymentId,
                $collectorEmployeeId,
                $actorUserId
            );
        }

        return [
            'payment_id' => $paymentId,
            'order_id' => $orderId,
            'amount' => $amount,
            'payment_status' => 'completed',
            'collection_channel' => $collectionChannel,
            'collected_by_employee_id' => $collectorEmployeeId,
            'remittance_id' => $autoRemittance['remittance_id'] ?? null,
            'remittance_reference' => $autoRemittance['remittance_reference'] ?? null,
        ];
    }

    /**
     * Automatically create an outstanding courier COD remittance record & active allocation
     * inside the same transaction as confirmed courier_cod cash collection for a completed
     * Pet Store delivery order. Strictly idempotent per payment_id.
     *
     * @param array<string, mixed> $order
     * @return array{remittance_id:int, remittance_reference:string, remitted_total:string}|null
     */
    private function createAutoCourierCodRemittanceInTransaction(
        array $order,
        int $paymentId,
        int $courierEmployeeId,
        int $actorUserId
    ): ?array {
        $orderId = (int)$order['order_id'];
        $businessUnitId = (int)$order['business_unit_id'];

        $existingStmt = $this->db->prepare(
            "SELECT remittance_id
             FROM courier_cod_remittance_allocation
             WHERE payment_id = ? AND allocation_status = 'active'
             LIMIT 1
             FOR UPDATE"
        );
        $existingStmt->execute([$paymentId]);
        if ($existingStmt->fetchColumn() !== false) {
            return null;
        }

        $deliveryFee = (float)($order['delivery_fee'] ?? 0.0);
        $subtotal = isset($order['subtotal_amount']) && $order['subtotal_amount'] !== null && (float)$order['subtotal_amount'] > 0
            ? (float)$order['subtotal_amount']
            : max(0.0, (float)$order['total_amount'] - $deliveryFee);
        if ($subtotal <= 0.0) {
            $subtotal = max(0.0, (float)$order['total_amount']);
        }
        $remittableFormatted = number_format($subtotal, 2, '.', '');

        $reference = 'RMT-' . gmdate('YmdHis') . '-' . strtoupper(bin2hex(random_bytes(4)));

        $insHeader = $this->db->prepare(
            "INSERT INTO courier_cod_remittance
             (remittance_reference, business_unit_id, courier_employee_id, expected_total, remitted_total, verified_total,
              remittance_status, submitted_at, verified_by_employee_id, verified_at, notes)
             VALUES (?, ?, ?, ?, ?, NULL, 'submitted', UTC_TIMESTAMP(), NULL, NULL, ?)"
        );
        $insHeader->execute([
            $reference,
            $businessUnitId,
            $courierEmployeeId,
            $remittableFormatted,
            $remittableFormatted,
            null,
        ]);
        $remittanceId = (int)$this->db->lastInsertId();

        $insAlloc = $this->db->prepare(
            "INSERT INTO courier_cod_remittance_allocation
             (remittance_id, payment_id, order_id, business_unit_id, expected_amount, allocated_amount, allocation_status)
             VALUES (?, ?, ?, ?, ?, ?, 'active')"
        );
        $insAlloc->execute([
            $remittanceId,
            $paymentId,
            $orderId,
            $businessUnitId,
            $remittableFormatted,
            $remittableFormatted,
        ]);

        $auditTargetId = $remittanceId <= 4294967295 ? $remittanceId : null;
        Audit::record(
            $this->db,
            'courier.cod_remittance_submitted',
            "Automatically created COD remittance {$reference} for Order #ORD-{$orderId} totaling {$remittableFormatted} upon courier cash collection.",
            $businessUnitId,
            $actorUserId,
            $courierEmployeeId,
            'remittance:none',
            "remittance:{$reference}; status:submitted; total:{$remittableFormatted}",
            'courier_cod_remittance',
            $auditTargetId
        );

        return [
            'remittance_id' => $remittanceId,
            'remittance_reference' => $reference,
            'remitted_total' => $remittableFormatted,
        ];
    }

    private function lockAuthorizedCollectorEmployee(
        int $employeeId,
        int $businessUnitId,
        int $actorUserId,
        string $collectionChannel
    ): void {
        if ($employeeId <= 0) {
            throw new RuntimeException('A valid active staff employee record is required to record payment collection.', self::ERR_FORBIDDEN);
        }
        if ($actorUserId <= 0) {
            throw new RuntimeException('A valid authenticated user account is required to record payment collection.', self::ERR_FORBIDDEN);
        }
        if ($businessUnitId <= 0) {
            throw new RuntimeException('A valid business unit is required to record payment collection.', self::ERR_FORBIDDEN);
        }

        $empStmt = $this->db->prepare(
            "SELECT e.employee_id, e.user_account_id, e.business_unit_id, e.employee_status,
                    ua.account_status, COALESCE(ua.is_super_admin, 0) AS is_super_admin,
                    bu.business_unit_status
             FROM employee e
             LEFT JOIN user_account ua ON ua.user_account_id = e.user_account_id
             LEFT JOIN business_unit bu ON bu.business_unit_id = e.business_unit_id
             WHERE e.employee_id = ?
             FOR UPDATE"
        );
        $empStmt->execute([$employeeId]);
        $emp = $empStmt->fetch(PDO::FETCH_ASSOC);

        if (!$emp || (string)$emp['employee_status'] !== 'active') {
            throw new RuntimeException("Employee #{$employeeId} is missing or inactive.", self::ERR_FORBIDDEN);
        }

        $empUserId = $emp['user_account_id'] !== null ? (int)$emp['user_account_id'] : 0;
        if ($empUserId <= 0 || $empUserId !== $actorUserId) {
            throw new RuntimeException(
                "Employee #{$employeeId} does not belong to authenticated user #{$actorUserId}.",
                self::ERR_FORBIDDEN
            );
        }

        if ((string)($emp['account_status'] ?? '') !== 'active') {
            throw new RuntimeException("User account #{$actorUserId} is inactive or suspended.", self::ERR_FORBIDDEN);
        }

        $empBuId = $emp['business_unit_id'] !== null ? (int)$emp['business_unit_id'] : 0;

        $isSuper = !empty($emp['is_super_admin']);
        if ($isSuper) {
            if (!$this->isBusinessUnitActive($businessUnitId)) {
                throw new RuntimeException("Business unit #{$businessUnitId} is inactive.", self::ERR_FORBIDDEN);
            }
            return;
        }

        if ($collectionChannel === 'courier_cod') {
            if ($empBuId !== $businessUnitId) {
                throw new RuntimeException("Employee #{$employeeId} does not belong to business unit #{$businessUnitId}.", self::ERR_FORBIDDEN);
            }
            if ((string)($emp['business_unit_status'] ?? '') !== 'active') {
                throw new RuntimeException("Business unit #{$businessUnitId} is inactive.", self::ERR_FORBIDDEN);
            }
            if (!$this->userHasUnitRole($actorUserId, $businessUnitId, 'DELIVERY_PERSONNEL')) {
                throw new RuntimeException(
                    "Operational courier COD collection requires an active Delivery Personnel role assignment in business unit #{$businessUnitId}.",
                    self::ERR_FORBIDDEN
                );
            }
            return;
        }

        if ($empBuId !== $businessUnitId) {
            throw new RuntimeException("Employee #{$employeeId} does not belong to business unit #{$businessUnitId}.", self::ERR_FORBIDDEN);
        }
        if ((string)($emp['business_unit_status'] ?? '') !== 'active') {
            throw new RuntimeException("Business unit #{$businessUnitId} is inactive.", self::ERR_FORBIDDEN);
        }
        if (!$this->userHasUnitRole($actorUserId, $businessUnitId, 'RECEPTIONIST')) {
            throw new RuntimeException(
                "In-store pickup COD collection requires an active Receptionist role assignment in business unit #{$businessUnitId}.",
                self::ERR_FORBIDDEN
            );
        }
    }

    /**
     * Validate, normalize, deduplicate, and sort positive integer payment IDs without silent coercion.
     *
     * @param mixed $paymentIds
     * @return list<int>
     */
    public static function validatePositivePaymentIds(mixed $paymentIds): array
    {
        if (!is_array($paymentIds)) {
            throw new RuntimeException('Selected payment IDs must be provided as a list.', self::ERR_UNPROCESSABLE);
        }

        $normalizedIds = [];
        foreach ($paymentIds as $rawId) {
            if (is_int($rawId)) {
                $id = $rawId;
            } elseif (is_string($rawId) && preg_match('/^[1-9]\d*$/', $rawId) === 1 && (string)(int)$rawId === $rawId) {
                $id = (int)$rawId;
            } else {
                throw new RuntimeException('Every selected payment ID must be a valid positive integer.', self::ERR_UNPROCESSABLE);
            }

            if ($id <= 0) {
                throw new RuntimeException('Every selected payment ID must be a positive integer.', self::ERR_UNPROCESSABLE);
            }

            $normalizedIds[$id] = $id;
        }

        $sortedPaymentIds = array_values($normalizedIds);
        sort($sortedPaymentIds, SORT_NUMERIC);

        if (!$sortedPaymentIds) {
            throw new RuntimeException('Select at least one collected COD payment to remit.', self::ERR_UNPROCESSABLE);
        }

        return $sortedPaymentIds;
    }

    /**
     * Strict unit-scoped active employee ownership lock for remittance submission (no cross-unit Super Admin bypass).
     */
    private function lockAuthorizedRemittanceEmployee(int $employeeId, int $businessUnitId, int $actorUserId): void
    {
        if ($employeeId <= 0) {
            throw new RuntimeException('A valid active employee record is required for COD remittance submission.', self::ERR_FORBIDDEN);
        }
        if ($actorUserId <= 0) {
            throw new RuntimeException('A valid authenticated user account is required for COD remittance submission.', self::ERR_FORBIDDEN);
        }
        if ($businessUnitId <= 0) {
            throw new RuntimeException('A valid business unit is required for COD remittance submission.', self::ERR_FORBIDDEN);
        }

        $empStmt = $this->db->prepare(
            "SELECT e.employee_id, e.user_account_id, e.business_unit_id, e.employee_status,
                    ua.account_status, COALESCE(ua.is_super_admin, 0) AS is_super_admin,
                    bu.business_unit_status
             FROM employee e
             LEFT JOIN user_account ua ON ua.user_account_id = e.user_account_id
             LEFT JOIN business_unit bu ON bu.business_unit_id = e.business_unit_id
             WHERE e.employee_id = ?
             FOR UPDATE"
        );
        $empStmt->execute([$employeeId]);
        $emp = $empStmt->fetch(PDO::FETCH_ASSOC);

        if (!$emp || (string)$emp['employee_status'] !== 'active') {
            throw new RuntimeException("Employee #{$employeeId} is missing or inactive.", self::ERR_FORBIDDEN);
        }

        $empUserId = $emp['user_account_id'] !== null ? (int)$emp['user_account_id'] : 0;
        if ($empUserId <= 0 || $empUserId !== $actorUserId) {
            throw new RuntimeException(
                "Employee #{$employeeId} does not belong to authenticated user #{$actorUserId}.",
                self::ERR_FORBIDDEN
            );
        }

        if ((string)($emp['account_status'] ?? '') !== 'active') {
            throw new RuntimeException("User account #{$actorUserId} is inactive or suspended.", self::ERR_FORBIDDEN);
        }

        if (!empty($emp['is_super_admin'])) {
            if (!$this->isBusinessUnitActive($businessUnitId)) {
                throw new RuntimeException("Business unit #{$businessUnitId} is inactive.", self::ERR_FORBIDDEN);
            }
            return;
        }

        $empBuId = $emp['business_unit_id'] !== null ? (int)$emp['business_unit_id'] : 0;
        if ($empBuId !== $businessUnitId) {
            throw new RuntimeException("Employee #{$employeeId} does not belong to business unit #{$businessUnitId}.", self::ERR_FORBIDDEN);
        }

        if ((string)($emp['business_unit_status'] ?? '') !== 'active') {
            throw new RuntimeException("Business unit #{$businessUnitId} is inactive.", self::ERR_FORBIDDEN);
        }

        if (!$this->userHasUnitRole($actorUserId, $businessUnitId, 'DELIVERY_PERSONNEL')) {
            throw new RuntimeException(
                "COD remittance submission requires an active Delivery Personnel role assignment in business unit #{$businessUnitId}.",
                self::ERR_FORBIDDEN
            );
        }
    }

    private function isActiveSuperAdminUser(int $userId): bool
    {
        if ($userId <= 0) {
            return false;
        }
        $stmt = $this->db->prepare(
            "SELECT 1 FROM user_account WHERE user_account_id = ? AND account_status = 'active' AND is_super_admin = 1 LIMIT 1"
        );
        $stmt->execute([$userId]);
        return $stmt->fetchColumn() !== false;
    }

    private function isActiveSuperAdminEmployee(int $employeeId): bool
    {
        if ($employeeId <= 0) {
            return false;
        }
        $stmt = $this->db->prepare(
            "SELECT 1
             FROM employee e
             JOIN user_account ua ON ua.user_account_id = e.user_account_id
             WHERE e.employee_id = ?
               AND e.employee_status = 'active'
               AND ua.account_status = 'active'
               AND ua.is_super_admin = 1
             LIMIT 1"
        );
        $stmt->execute([$employeeId]);
        return $stmt->fetchColumn() !== false;
    }

    private function userHasUnitRole(int $userId, int $businessUnitId, string $roleName): bool
    {
        $stmt = $this->db->prepare(
            "SELECT 1
             FROM account_role ar
             JOIN role r ON r.role_id = ar.role_id
             JOIN business_unit bu ON bu.business_unit_id = ar.business_unit_id AND bu.business_unit_status = 'active'
             WHERE ar.user_account_id = ?
               AND ar.business_unit_id = ?
               AND r.role_name = ?
             LIMIT 1"
        );
        $stmt->execute([$userId, $businessUnitId, $roleName]);
        return (bool)$stmt->fetchColumn();
    }

    private function userHasAnyRole(int $userId, string $roleName): bool
    {
        $stmt = $this->db->prepare(
            "SELECT 1
             FROM account_role ar
             JOIN role r ON r.role_id = ar.role_id
             WHERE ar.user_account_id = ?
               AND r.role_name = ?
             LIMIT 1"
        );
        $stmt->execute([$userId, $roleName]);
        return (bool)$stmt->fetchColumn();
    }

    private function isBusinessUnitActive(int $businessUnitId): bool
    {
        $stmt = $this->db->prepare(
            "SELECT 1 FROM business_unit WHERE business_unit_id = ? AND business_unit_status = 'active' LIMIT 1"
        );
        $stmt->execute([$businessUnitId]);
        return (bool)$stmt->fetchColumn();
    }

    /**
     * Pure-PHP exact decimal-string parser converting DECIMAL(12,2) values to integer cents
     * without IEEE-754 floating-point conversions.
     */
    private function parseDecimalToCents(string $raw, string $fieldLabel, bool $allowNegative = false): int
    {
        $trimmed = trim($raw);
        if ($trimmed === '' || !preg_match('/^([+-])?(\d+)(?:\.(\d+))?$/', $trimmed, $m)) {
            throw new RuntimeException("{$fieldLabel} must be a valid decimal monetary value.", self::ERR_UNPROCESSABLE);
        }

        $sign = $m[1] ?? '';
        $wholeRaw = ltrim($m[2], '0');
        $wholeStr = $wholeRaw === '' ? '0' : $wholeRaw;
        $fracStr = $m[3] ?? '';

        if (strlen($fracStr) > 2) {
            throw new RuntimeException("{$fieldLabel} cannot exceed 2 decimal places.", self::ERR_UNPROCESSABLE);
        }

        $fracCents = (int)str_pad($fracStr, 2, '0', STR_PAD_RIGHT);
        if (strlen($wholeStr) > 10) {
            throw new RuntimeException("{$fieldLabel} exceeds supported DECIMAL(12,2) range.", self::ERR_UNPROCESSABLE);
        }

        $wholeInt = (int)$wholeStr;
        if ($wholeInt > intdiv(self::MAX_MONEY_CENTS - $fracCents, 100)) {
            throw new RuntimeException("{$fieldLabel} exceeds supported DECIMAL(12,2) range.", self::ERR_UNPROCESSABLE);
        }

        $cents = ($wholeInt * 100) + $fracCents;
        if ($sign === '-') {
            if (!$allowNegative && $cents > 0) {
                throw new RuntimeException("{$fieldLabel} cannot be negative.", self::ERR_UNPROCESSABLE);
            }
            $cents = -$cents;
        }

        return $cents;
    }

    /**
     * Pure-PHP integer-cent formatter producing exact 2-decimal SQL strings.
     */
    /**
     * Shared read-only query for COD remittance batches, active per-order allocations,
     * independent receipt acknowledgment events (`courier_cod_remittance_receipt_event`),
     * and archived legacy status markers (`courier_cod_remittance_legacy_lifecycle`).
     *
     * Reused across Pet Store Receptionist, Business Manager (Stage 3), and Delivery (Stage 4)
     * so receipt states remain consistent without implying physical cash custody.
     *
     * @return array<int, array<string, mixed>>
     */
    public function fetchRemittanceBatches(
        int $businessUnitId,
        string $searchQuery = '',
        ?int $courierEmployeeId = null,
        string $statusFilter = 'all'
    ): array {
        if ($courierEmployeeId !== null && $courierEmployeeId <= 0) {
            return [];
        }

        $q = trim($searchQuery);
        $normalizedFilter = strtolower(trim($statusFilter));
        $batchSql = "SELECT r.remittance_id, r.remittance_reference, r.business_unit_id,
                            r.courier_employee_id, ce.user_account_id AS courier_user_account_id,
                            r.expected_total, r.remitted_total,
                            r.verified_total, r.remittance_status, r.submitted_at,
                            r.verified_by_employee_id, r.verified_at, r.notes,
                            CONCAT(ce.first_name, ' ', ce.last_name) AS courier_name
                     FROM courier_cod_remittance r
                     JOIN employee ce ON ce.employee_id = r.courier_employee_id
                     WHERE r.business_unit_id = ?
                       AND r.remittance_status IN ('submitted', 'received', 'completed', 'verified')
                       AND EXISTS (
                           SELECT 1
                           FROM courier_cod_remittance_allocation a_ex
                           JOIN payment p_ex ON p_ex.payment_id = a_ex.payment_id
                           JOIN customer_order co_ex ON co_ex.order_id = a_ex.order_id
                                                    AND co_ex.business_unit_id = a_ex.business_unit_id
                           WHERE a_ex.remittance_id = r.remittance_id
                             AND a_ex.allocation_status = 'active'
                             AND LOWER(TRIM(p_ex.payment_method)) IN ('cod', 'cash')
                             AND co_ex.fulfillment_method = 'delivery'
                             AND co_ex.order_status = 'completed'
                       )";
        $batchParams = [$businessUnitId];

        if ($courierEmployeeId !== null) {
            $batchSql .= ' AND r.courier_employee_id = ?';
            $batchParams[] = $courierEmployeeId;
        }

        if ($normalizedFilter === 'not_received' || $normalizedFilter === 'open' || $normalizedFilter === 'submitted') {
            $batchSql .= " AND r.remittance_status IN ('submitted', 'completed')";
        } elseif ($normalizedFilter === 'received') {
            $batchSql .= " AND r.remittance_status = 'received'";
        } elseif ($normalizedFilter === 'legacy_closed' || $normalizedFilter === 'verified') {
            $batchSql .= " AND r.remittance_status = 'verified'";
        }

        if ($q !== '') {
            $cleanQ = ltrim($q, '#');
            if (str_starts_with(strtoupper($cleanQ), 'ORD-')) {
                $cleanQ = substr($cleanQ, 4);
            }
            $numId = ctype_digit($cleanQ) ? (int)$cleanQ : 0;
            $likeQ = "%{$q}%";
            $batchSql .= " AND (
                r.remittance_reference LIKE ?
                OR ce.first_name LIKE ?
                OR ce.last_name LIKE ?
                OR CONCAT(ce.first_name, ' ', ce.last_name) LIKE ?
                OR EXISTS (
                    SELECT 1
                    FROM courier_cod_remittance_allocation a_q
                    JOIN customer_order co_q ON co_q.order_id = a_q.order_id
                                            AND co_q.business_unit_id = a_q.business_unit_id
                    JOIN customer c_q ON c_q.customer_id = co_q.customer_id
                    WHERE a_q.remittance_id = r.remittance_id
                      AND a_q.allocation_status = 'active'
                      AND (
                          a_q.order_id = ?
                          OR c_q.first_name LIKE ?
                          OR c_q.last_name LIKE ?
                          OR CONCAT(c_q.first_name, ' ', c_q.last_name) LIKE ?
                      )
                )
            )";
            array_push($batchParams, $likeQ, $likeQ, $likeQ, $likeQ, $numId, $likeQ, $likeQ, $likeQ);
        }

        $batchSql .= " ORDER BY CASE r.remittance_status
                                    WHEN 'submitted' THEN 0
                                    WHEN 'completed' THEN 1
                                    WHEN 'received' THEN 2
                                    ELSE 3
                                END ASC,
                                r.submitted_at DESC,
                                r.remittance_id DESC";

        $batchStmt = $this->db->prepare($batchSql);
        $batchStmt->execute($batchParams);
        $batches = $batchStmt->fetchAll(PDO::FETCH_ASSOC) ?: [];

        if (!$batches) {
            return [];
        }

        $batchIds = array_map(static fn(array $b): int => (int)$b['remittance_id'], $batches);
        $placeholders = implode(',', array_fill(0, count($batchIds), '?'));

        $allocStmt = $this->db->prepare(
            "SELECT a.allocation_id, a.remittance_id, a.payment_id, a.order_id, a.business_unit_id,
                    a.expected_amount, a.allocated_amount, a.allocation_status,
                    co.order_date, co.subtotal_amount, co.delivery_fee, co.total_amount,
                    CONCAT(c.first_name, ' ', c.last_name) AS customer_name,
                    l.allocation_id AS legacy_allocation_id,
                    l.legacy_handover_status,
                    l.legacy_verification_status,
                    l.legacy_verification_mode,
                    COALESCE(l.is_historically_closed, 0) AS legacy_is_historically_closed
             FROM courier_cod_remittance_allocation a
             JOIN payment p ON p.payment_id = a.payment_id
             JOIN customer_order co ON co.order_id = a.order_id AND co.business_unit_id = a.business_unit_id
             JOIN customer c ON c.customer_id = co.customer_id
             LEFT JOIN courier_cod_remittance_legacy_lifecycle l ON l.allocation_id = a.allocation_id
             WHERE a.remittance_id IN ({$placeholders})
               AND a.business_unit_id = ?
               AND a.allocation_status = 'active'
               AND LOWER(TRIM(p.payment_method)) IN ('cod', 'cash')
               AND co.fulfillment_method = 'delivery'
               AND co.order_status = 'completed'
             ORDER BY a.allocation_id ASC"
        );
        $allocStmt->execute([...$batchIds, $businessUnitId]);
        $allocRows = $allocStmt->fetchAll(PDO::FETCH_ASSOC) ?: [];

        $eventStmt = $this->db->prepare(
            "SELECT re.receipt_event_id, re.allocation_id, re.remittance_id,
                    re.acknowledgment_role, re.acknowledged_by_employee_id,
                    re.acknowledged_by_user_account_id, re.acknowledged_at,
                    CONCAT(e.first_name, ' ', e.last_name) AS acknowledged_by_name
             FROM courier_cod_remittance_receipt_event re
             JOIN employee e ON e.employee_id = re.acknowledged_by_employee_id
             WHERE re.remittance_id IN ({$placeholders})
               AND re.business_unit_id = ?
             ORDER BY re.receipt_event_id ASC"
        );
        $eventStmt->execute([...$batchIds, $businessUnitId]);
        $eventsByAllocRole = [];
        foreach ($eventStmt->fetchAll(PDO::FETCH_ASSOC) as $eRow) {
            $eventsByAllocRole[(int)$eRow['allocation_id']][(string)$eRow['acknowledgment_role']] = $eRow;
        }

        $batchStatusById = [];
        foreach ($batches as $bRow) {
            $batchStatusById[(int)$bRow['remittance_id']] = (string)$bRow['remittance_status'];
        }

        $allocsByBatch = [];
        foreach ($allocRows as $aRow) {
            $aid = (int)$aRow['allocation_id'];
            $rid = (int)$aRow['remittance_id'];
            $recEv = $eventsByAllocRole[$aid][self::RECEIPT_ROLE_RECEPTIONIST] ?? null;
            $mgrEv = $eventsByAllocRole[$aid][self::RECEIPT_ROLE_BUSINESS_MANAGER] ?? null;
            $isHistClosed = (($batchStatusById[$rid] ?? '') === 'verified')
                || ((int)($aRow['legacy_is_historically_closed'] ?? 0) === 1);

            $aRow['receptionist_received'] = $recEv !== null;
            $aRow['receptionist_receipt_event_id'] = $recEv !== null ? (int)$recEv['receipt_event_id'] : null;
            $aRow['receptionist_acknowledged_by_employee_id'] = $recEv !== null ? (int)$recEv['acknowledged_by_employee_id'] : null;
            $aRow['receptionist_acknowledged_by_name'] = $recEv !== null ? (string)$recEv['acknowledged_by_name'] : null;
            $aRow['receptionist_acknowledged_at'] = $recEv !== null ? (string)$recEv['acknowledged_at'] : null;

            $aRow['manager_received'] = $mgrEv !== null;
            $aRow['manager_receipt_event_id'] = $mgrEv !== null ? (int)$mgrEv['receipt_event_id'] : null;
            $aRow['manager_acknowledged_by_employee_id'] = $mgrEv !== null ? (int)$mgrEv['acknowledged_by_employee_id'] : null;
            $aRow['manager_acknowledged_by_name'] = $mgrEv !== null ? (string)$mgrEv['acknowledged_by_name'] : null;
            $aRow['manager_acknowledged_at'] = $mgrEv !== null ? (string)$mgrEv['acknowledged_at'] : null;

            $aRow['is_historically_closed'] = $isHistClosed;
            $aRow['has_legacy_lifecycle'] = $aRow['legacy_allocation_id'] !== null;
            $aRow['is_legacy_completed_pending'] = !$isHistClosed
                && $aRow['legacy_allocation_id'] !== null
                && (string)($aRow['legacy_handover_status'] ?? '') === 'completed'
                && (string)($aRow['legacy_verification_status'] ?? '') === 'pending';

            $allocsByBatch[$rid][] = $aRow;
        }

        foreach ($batches as &$b) {
            $bAllocs = $allocsByBatch[(int)$b['remittance_id']] ?? [];
            $b['allocations'] = $bAllocs;
            $b['allocation_count'] = count($bAllocs);
            $recReceivedCnt = 0;
            $recNotReceivedCnt = 0;
            $mgrReceivedCnt = 0;
            $mgrNotReceivedCnt = 0;
            $histClosedCnt = 0;
            foreach ($bAllocs as $al) {
                if (!empty($al['is_historically_closed'])) {
                    $histClosedCnt++;
                    continue;
                }
                if (!empty($al['receptionist_received'])) {
                    $recReceivedCnt++;
                } else {
                    $recNotReceivedCnt++;
                }
                if (!empty($al['manager_received'])) {
                    $mgrReceivedCnt++;
                } else {
                    $mgrNotReceivedCnt++;
                }
            }
            $b['receptionist_received_count'] = $recReceivedCnt;
            $b['receptionist_not_received_count'] = $recNotReceivedCnt;
            $b['manager_received_count'] = $mgrReceivedCnt;
            $b['manager_not_received_count'] = $mgrNotReceivedCnt;
            $b['historically_closed_count'] = $histClosedCnt;
            $b['is_historically_closed'] = ((string)$b['remittance_status'] === 'verified')
                || ($b['allocation_count'] > 0 && $histClosedCnt === $b['allocation_count']);
        }
        unset($b);

        return $batches;
    }

    private function formatCents(int $cents): string
    {
        $sign = $cents < 0 ? '-' : '';
        $abs = abs($cents);
        return sprintf('%s%d.%02d', $sign, intdiv($abs, 100), $abs % 100);
    }

    /**
     * @template T
     * @param callable(): T $callback
     * @return T
     */
    private function runInTransaction(callable $callback): mixed
    {
        if ($this->db->inTransaction()) {
            throw new RuntimeException('Cannot start nested transaction inside OrderPaymentService.', self::ERR_CONFLICT);
        }

        $this->db->exec('SET TRANSACTION ISOLATION LEVEL READ COMMITTED');
        $this->db->beginTransaction();
        try {
            $result = $callback();
            $this->db->commit();
            return $result;
        } catch (Throwable $e) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $e;
        }
    }

    private function assertInTransaction(string $operation): void
    {
        if (!$this->db->inTransaction()) {
            throw new RuntimeException("{$operation} requires an active database transaction.", self::ERR_CONFLICT);
        }
    }

    private function isDuplicateEntryException(PDOException $e): bool
    {
        return (string)$e->getCode() === '23000'
            && isset($e->errorInfo[1])
            && (int)$e->errorInfo[1] === 1062;
    }
}
