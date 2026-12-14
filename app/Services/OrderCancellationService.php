<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\Database;
use App\Models\Audit;
use App\Models\Units;
use DateTimeImmutable;
use DateTimeZone;
use PDO;
use RuntimeException;
use Throwable;

/**
 * Pet Store Order Cancellation & Pre-Dispatch Refund Request Service.
 *
 * Enforces the Pet Store cancellation policy without modifying the existing stock lifecycle:
 * - Pre-dispatch unpaid orders may be cancelled by authorized Receptionist/Cashier staff
 *   without Business Manager approval and without creating unnecessary refund records.
 * - Pre-dispatch paid online orders may NOT be independently cancelled or refunded by
 *   Receptionists/Cashiers; they must be submitted as a refund_request for Business Manager
 *   approval. Upon Business Manager approval, the order transitions to `cancelled` atomically.
 * - An accepted/assigned courier (`delivery_employee_id`) does NOT constitute physical dispatch;
 *   physical dispatch is determined authoritatively by delivery_attempt records, in_transit/fulfilled
 *   inventory_reservation rows, or post-dispatch statuses (`out_for_delivery`, `delivery_failed`,
 *   `completed`, `void`). Completing pre-dispatch cancellation withdraws any `delivery_employee_id`.
 * - After physical collection/dispatch, ordinary cancellation is strictly blocked; failed deliveries
 *   continue through the existing failed-delivery/retry/return workflow.
 * - Cancelled orders remain permanently visible in order histories, are strictly read-only
 *   (no reopen/restore), and retain cancellation reason, responsible account, and timestamp in audit_log.
 * - Payment status, order status, and refund status remain separate.
 * - Stock/inventory tables (`inventory`, `inventory_batch`, `inventory_reservation`, `inventory_movement`)
 *   are intentionally NOT mutated by this service.
 */
final class OrderCancellationService
{
    public const PET_STORE_UNIT_ID = 1;
    public const ACTION_ORDER_CANCELLED = 'petstore.order.cancelled';
    public const ACTION_CANCELLATION_REFUND_REQUESTED = 'petstore.order.cancellation_refund_requested';
    public const CANCELLATION_REFUND_PREFIX = 'REF-CXL-';

    public const ERR_NOT_FOUND = 404;
    public const ERR_FORBIDDEN = 403;
    public const ERR_CONFLICT = 409;
    public const ERR_UNPROCESSABLE = 422;

    private const PRE_DISPATCH_STATUSES = ['pending'];
    private const POST_DISPATCH_RESERVATION_STATUSES = ['in_transit', 'returned_pending_inspection', 'fulfilled'];

    private PDO $db;

    public function __construct(?PDO $db = null)
    {
        $this->db = $db ?? Database::pdo();
    }

    /**
     * Cancel an eligible pre-dispatch UNPAID Pet Store order directly (Receptionist/Cashier).
     * Never cancels paid orders and never creates unnecessary refund records.
     *
     * @return array{order_id:int, order_status:string, previous_status:string, withdrawn_courier_employee_id:?int, cancelled_at:string, reason:string}
     */
    public function cancelUnpaidOrderByStaff(
        int $orderId,
        int $businessUnitId,
        int $actorUserId,
        ?int $actorEmployeeId,
        string $reason
    ): array {
        $this->assertPetStoreUnit($businessUnitId);
        $cleanReason = $this->validateReason($reason, 255);
        $this->assertTopLevelTransaction('Unpaid order cancellation');

        $this->db->beginTransaction();
        try {
            $order = $this->lockOrder($orderId, $businessUnitId);
            $dispatchState = $this->inspectPhysicalDispatchInTransaction($orderId, $order);
            $this->assertPreDispatchEligible($orderId, $order, $dispatchState);

            $paymentState = $this->inspectPaymentStateInTransaction($orderId);
            if ($paymentState['is_paid']) {
                throw new RuntimeException(
                    "Order #ORD-{$orderId} is already paid. Receptionists/Cashiers cannot independently cancel or refund paid orders — submit a cancellation & refund request for Business Manager approval instead.",
                    self::ERR_FORBIDDEN
                );
            }

            $oldStatus = (string)$order['order_status'];
            $withdrawnCourierId = $order['delivery_employee_id'] !== null ? (int)$order['delivery_employee_id'] : null;

            $upd = $this->db->prepare(
                "UPDATE customer_order
                 SET order_status = 'cancelled',
                     delivery_employee_id = NULL,
                     updated_at = NOW()
                 WHERE order_id = ? AND business_unit_id = ? AND order_status = ?"
            );
            $upd->execute([$orderId, $businessUnitId, $oldStatus]);
            if ($upd->rowCount() !== 1) {
                throw new RuntimeException("Order #ORD-{$orderId} could not be cancelled due to a concurrent update.", self::ERR_CONFLICT);
            }

            $courierNote = $withdrawnCourierId !== null
                ? " Pre-dispatch delivery assignment (Employee #{$withdrawnCourierId}) withdrawn."
                : '';
            $summary = "Cancelled unpaid Order #ORD-{$orderId}.{$courierNote} Reason: {$cleanReason}";
            $oldCourierLabel = $withdrawnCourierId !== null ? (string)$withdrawnCourierId : 'none';

            Audit::record(
                $this->db,
                self::ACTION_ORDER_CANCELLED,
                $summary,
                $businessUnitId,
                $actorUserId,
                $withdrawnCourierId ?? ($actorEmployeeId && $actorEmployeeId > 0 ? $actorEmployeeId : null),
                "status:{$oldStatus}; courier:{$oldCourierLabel}",
                'status:cancelled; courier:none',
                'customer_order',
                $orderId
            );

            CustomerNotificationService::notifyOrderCancelled(
                $this->db,
                (int)($order['customer_id'] ?? 0),
                $orderId,
                $businessUnitId,
                $cleanReason,
                CustomerNotificationService::TYPE_ORDER_CANCELLED
            );

            $cancelledAt = (new DateTimeImmutable('now', new DateTimeZone('UTC')))->format('Y-m-d H:i:s');
            $this->db->commit();

            return [
                'order_id' => $orderId,
                'order_status' => 'cancelled',
                'previous_status' => $oldStatus,
                'withdrawn_courier_employee_id' => $withdrawnCourierId,
                'cancelled_at' => $cancelledAt,
                'reason' => $cleanReason,
            ];
        } catch (Throwable $e) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $e;
        }
    }

    /**
     * Submit a cancellation & refund request for a pre-dispatch PAID online Pet Store order.
     * Routes to the existing Business Manager refund approval workflow without cancelling or
     * refunding the order prematurely.
     *
     * @return array{order_id:int, refund_request_id:int, refund_reference:string, requested_amount:float, request_status:string}
     */
    public function submitPaidCancellationRefundRequest(
        int $orderId,
        int $businessUnitId,
        int $actorUserId,
        ?int $actorEmployeeId,
        string $reason
    ): array {
        $this->assertPetStoreUnit($businessUnitId);
        $cleanReason = $this->validateReason($reason, 500);
        $this->assertTopLevelTransaction('Paid order cancellation refund request');

        $this->db->beginTransaction();
        try {
            $order = $this->lockOrder($orderId, $businessUnitId);
            $dispatchState = $this->inspectPhysicalDispatchInTransaction($orderId, $order);
            $this->assertPreDispatchEligible($orderId, $order, $dispatchState);

            $paymentState = $this->inspectPaymentStateInTransaction($orderId);
            if (!$paymentState['is_paid'] || $paymentState['completed_payment_id'] === null) {
                throw new RuntimeException(
                    "Order #ORD-{$orderId} has no completed payment. Cancel unpaid orders directly without creating a refund request.",
                    self::ERR_UNPROCESSABLE
                );
            }

            // Prevent duplicate pending or already-approved refund requests on the same order.
            $dupStmt = $this->db->prepare(
                "SELECT refund_request_id, refund_reference, request_status
                 FROM refund_request
                 WHERE order_id = ? AND business_unit_id = ? AND request_status IN ('pending', 'approved')
                 ORDER BY refund_request_id DESC
                 LIMIT 1
                 FOR UPDATE"
            );
            $dupStmt->execute([$orderId, $businessUnitId]);
            $existingReq = $dupStmt->fetch(PDO::FETCH_ASSOC);
            if ($existingReq) {
                $exStatus = ucfirst((string)$existingReq['request_status']);
                throw new RuntimeException(
                    "Order #ORD-{$orderId} already has a {$exStatus} refund request ({$existingReq['refund_reference']}). Duplicate cancellation/refund requests are not permitted.",
                    self::ERR_CONFLICT
                );
            }

            $refundRef = $this->generateCancellationRefundReference($orderId);
            $requestedAmount = (float)$paymentState['completed_payment_amount'];
            if ($requestedAmount <= 0) {
                $requestedAmount = (float)$order['total_amount'];
            }
            $evidence = "Pre-dispatch order cancellation & refund request submitted by staff (Account #{$actorUserId}"
                . ($actorEmployeeId && $actorEmployeeId > 0 ? ", Employee #{$actorEmployeeId}" : '')
                . ") for Order #ORD-{$orderId}. Requires Business Manager approval.";

            $ins = $this->db->prepare(
                "INSERT INTO refund_request
                 (refund_reference, business_unit_id, customer_id, order_id, sale_id, payment_id, channel, requested_amount, customer_reason, supporting_evidence, request_status)
                 VALUES (?, ?, ?, ?, NULL, ?, 'online', ?, ?, ?, 'pending')"
            );
            $ins->execute([
                $refundRef,
                $businessUnitId,
                (int)$order['customer_id'],
                $orderId,
                (int)$paymentState['completed_payment_id'],
                $requestedAmount,
                $cleanReason,
                $evidence,
            ]);
            $refundRequestId = (int)$this->db->lastInsertId();

            $oldStatus = (string)$order['order_status'];
            Audit::record(
                $this->db,
                self::ACTION_CANCELLATION_REFUND_REQUESTED,
                "Submitted paid-order cancellation & refund request {$refundRef} for Order #ORD-{$orderId} (Business Manager approval required). Reason: {$cleanReason}",
                $businessUnitId,
                $actorUserId,
                $actorEmployeeId && $actorEmployeeId > 0 ? $actorEmployeeId : null,
                "status:{$oldStatus}; refund:none",
                "status:{$oldStatus}; refund:pending:{$refundRef}",
                'customer_order',
                $orderId
            );

            $this->db->commit();

            return [
                'order_id' => $orderId,
                'refund_request_id' => $refundRequestId,
                'refund_reference' => $refundRef,
                'requested_amount' => $requestedAmount,
                'request_status' => 'pending',
            ];
        } catch (Throwable $e) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $e;
        }
    }

    /**
     * Complete pre-dispatch order cancellation atomically inside the Business Manager's
     * refund approval transaction (`ManagerController::handleRefundDecision`).
     *
     * - For pre-dispatch unfulfilled orders: transitions order_status -> 'cancelled',
     *   withdraws any pre-dispatch `delivery_employee_id`, and writes an `order.cancelled` audit record.
     * - For post-fulfillment orders (e.g. `completed` expired/unused product refunds):
     *   leaves `customer_order.order_status` untouched so existing refund exceptions remain preserved.
     * - If a pre-dispatch cancellation request (`REF-CXL-*`) was submitted but the order was
     *   physically dispatched before approval, throws ERR_CONFLICT to prevent conflicting state.
     * - Never modifies `payment.payment_status` or stock/inventory tables.
     *
     * @return array{cancelled:bool, order_id:int, previous_status:string, order_status:string, withdrawn_courier_employee_id:?int}
     */
    public function completeCancellationForApprovedRefundInTransaction(
        int $orderId,
        int $businessUnitId,
        int $actorUserId,
        ?int $actorEmployeeId,
        int $refundRequestId,
        string $refundReference,
        string $reason
    ): array {
        if (!$this->db->inTransaction()) {
            throw new RuntimeException('Approved-refund order cancellation requires an active database transaction.');
        }

        $order = $this->lockOrder($orderId, $businessUnitId);
        $oldStatus = (string)$order['order_status'];
        $isCancellationRequest = str_starts_with($refundReference, self::CANCELLATION_REFUND_PREFIX);
        $dispatchState = $this->inspectPhysicalDispatchInTransaction($orderId, $order);

        // Post-fulfillment or already-cancelled/void/failed orders:
        if (!in_array($oldStatus, self::PRE_DISPATCH_STATUSES, true) || $dispatchState['is_physically_dispatched']) {
            if ($isCancellationRequest && $oldStatus !== 'cancelled') {
                throw new RuntimeException(
                    "Order #ORD-{$orderId} can no longer be cancelled pre-dispatch because it is now '{$oldStatus}'"
                    . ($dispatchState['reason'] ? " ({$dispatchState['reason']})" : '')
                    . '. Reject this cancellation request or handle under the post-dispatch workflow.',
                    self::ERR_CONFLICT
                );
            }

            // Preserve existing post-fulfillment refund behavior (e.g. completed order refund).
            return [
                'cancelled' => false,
                'order_id' => $orderId,
                'previous_status' => $oldStatus,
                'order_status' => $oldStatus,
                'withdrawn_courier_employee_id' => null,
            ];
        }

        $withdrawnCourierId = $order['delivery_employee_id'] !== null ? (int)$order['delivery_employee_id'] : null;

        $upd = $this->db->prepare(
            "UPDATE customer_order
             SET order_status = 'cancelled',
                 delivery_employee_id = NULL,
                 updated_at = NOW()
             WHERE order_id = ? AND business_unit_id = ? AND order_status = ?"
        );
        $upd->execute([$orderId, $businessUnitId, $oldStatus]);
        if ($upd->rowCount() !== 1) {
            throw new RuntimeException("Order #ORD-{$orderId} could not be transitioned to cancelled during refund approval.", self::ERR_CONFLICT);
        }

        $cleanReason = trim($reason) !== '' ? trim($reason) : 'Approved cancellation & refund request';
        $courierNote = $withdrawnCourierId !== null
            ? " Pre-dispatch delivery assignment (Employee #{$withdrawnCourierId}) withdrawn."
            : '';
        $summary = "Cancelled paid Order #ORD-{$orderId} upon Business Manager approval of {$refundReference}.{$courierNote} Reason: {$cleanReason}";
        $oldCourierLabel = $withdrawnCourierId !== null ? (string)$withdrawnCourierId : 'none';

        Audit::record(
            $this->db,
            self::ACTION_ORDER_CANCELLED,
            $summary,
            $businessUnitId,
            $actorUserId,
            $withdrawnCourierId ?? ($actorEmployeeId && $actorEmployeeId > 0 ? $actorEmployeeId : null),
            "status:{$oldStatus}; courier:{$oldCourierLabel}",
            "status:cancelled; courier:none; refund:{$refundReference}",
            'customer_order',
            $orderId
        );

        CustomerNotificationService::notifyOrderCancelled(
            $this->db,
            (int)($order['customer_id'] ?? 0),
            $orderId,
            $businessUnitId,
            $cleanReason,
            CustomerNotificationService::TYPE_ORDER_CANCELLED
        );

        return [
            'cancelled' => true,
            'order_id' => $orderId,
            'previous_status' => $oldStatus,
            'order_status' => 'cancelled',
            'withdrawn_courier_employee_id' => $withdrawnCourierId,
        ];
    }

    /**
     * Batch-hydrate cancellation records, independent refund request states, and pre-dispatch
     * cancellation eligibility for a list of orders (eliminates N+1 queries across UI views).
     *
     * @param array<int, array<string, mixed>> $orders
     * @return array<int, array<string, mixed>>
     */
    public function hydrateOrders(array $orders, int $businessUnitId): array
    {
        if (empty($orders)) {
            return $orders;
        }

        $orderIds = array_values(array_unique(array_filter(array_map(
            static fn(array $row): int => (int)($row['order_id'] ?? 0),
            $orders
        ))));
        if (empty($orderIds)) {
            return $orders;
        }

        $ph = implode(',', array_fill(0, count($orderIds), '?'));

        // 1. Physical dispatch indicators: delivery_attempt rows + post-dispatch inventory_reservation rows
        $attemptStmt = $this->db->prepare(
            "SELECT order_id, COUNT(*) AS cnt FROM delivery_attempt WHERE order_id IN ({$ph}) GROUP BY order_id"
        );
        $attemptStmt->execute($orderIds);
        $attemptCounts = $attemptStmt->fetchAll(PDO::FETCH_KEY_PAIR) ?: [];

        $resStmt = $this->db->prepare(
            "SELECT oi.order_id, COUNT(*) AS cnt
             FROM order_item oi
             JOIN inventory_reservation ir ON ir.order_item_id = oi.order_item_id
             WHERE oi.order_id IN ({$ph})
               AND ir.reservation_status IN ('in_transit', 'returned_pending_inspection', 'fulfilled')
             GROUP BY oi.order_id"
        );
        $resStmt->execute($orderIds);
        $postDispatchResCounts = $resStmt->fetchAll(PDO::FETCH_KEY_PAIR) ?: [];

        // 2. Latest cancellation audit record per order
        $auditStmt = $this->db->prepare(
            "SELECT a.target_id AS order_id,
                    a.actor_user_id,
                    a.summary,
                    a.old_value,
                    a.new_value,
                    a.created_at,
                    ua.email AS actor_email,
                    CONCAT(e.first_name, ' ', e.last_name) AS actor_employee_name
             FROM audit_log a
             JOIN (
                 SELECT target_id, MAX(log_id) AS max_log_id
                 FROM audit_log
                 WHERE target_type = 'customer_order'
                   AND action_code = ?
                   AND target_id IN ({$ph})
                 GROUP BY target_id
             ) latest ON latest.max_log_id = a.log_id
             LEFT JOIN user_account ua ON ua.user_account_id = a.actor_user_id
             LEFT JOIN employee e ON e.user_account_id = a.actor_user_id AND e.business_unit_id = a.business_unit_id"
        );
        $auditStmt->execute(array_merge([self::ACTION_ORDER_CANCELLED], $orderIds));
        $cancellationsByOrder = [];
        foreach ($auditStmt->fetchAll(PDO::FETCH_ASSOC) as $aRow) {
            $oid = (int)$aRow['order_id'];
            $cancellationsByOrder[$oid] = [
                'cancelled_at' => (string)$aRow['created_at'],
                'cancelled_by_user_id' => $aRow['actor_user_id'] !== null ? (int)$aRow['actor_user_id'] : null,
                'cancelled_by_name' => trim((string)($aRow['actor_employee_name'] ?? '')) !== ''
                    ? trim((string)$aRow['actor_employee_name'])
                    : ((string)($aRow['actor_email'] ?? '') !== '' ? (string)$aRow['actor_email'] : 'Staff Account'),
                'cancelled_by_email' => (string)($aRow['actor_email'] ?? ''),
                'cancellation_reason' => self::extractReasonFromSummary((string)$aRow['summary']),
                'cancellation_summary' => (string)$aRow['summary'],
            ];
        }

        // 3. Latest refund_request per order (separate from order_status and payment_status)
        $rfStmt = $this->db->prepare(
            "SELECT rr.order_id,
                    rr.refund_request_id,
                    rr.refund_reference,
                    rr.request_status,
                    rr.requested_amount,
                    rr.approved_amount,
                    rr.customer_reason,
                    rr.rejection_reason,
                    rr.created_at,
                    rr.decided_at
             FROM refund_request rr
             JOIN (
                 SELECT order_id, MAX(refund_request_id) AS max_rr_id
                 FROM refund_request
                 WHERE order_id IN ({$ph}) AND business_unit_id = ?
                 GROUP BY order_id
             ) latest_rr ON latest_rr.max_rr_id = rr.refund_request_id"
        );
        $rfStmt->execute(array_merge($orderIds, [$businessUnitId]));
        $refundsByOrder = [];
        foreach ($rfStmt->fetchAll(PDO::FETCH_ASSOC) as $rRow) {
            $refundsByOrder[(int)$rRow['order_id']] = $rRow;
        }

        // 4. Authoritative payment completion check per order (independent of refund_request)
        $payStmt = $this->db->prepare(
            "SELECT order_id,
                    MAX(CASE WHEN payment_type = 'payment' AND payment_status = 'completed' THEN 1 ELSE 0 END) AS has_completed_payment
             FROM payment
             WHERE order_id IN ({$ph})
             GROUP BY order_id"
        );
        $payStmt->execute($orderIds);
        $paidByOrder = $payStmt->fetchAll(PDO::FETCH_KEY_PAIR) ?: [];

        foreach ($orders as &$o) {
            $oid = (int)($o['order_id'] ?? 0);
            $st = (string)($o['order_status'] ?? '');
            $hasAttempt = ((int)($attemptCounts[$oid] ?? 0)) > 0;
            $hasPostDispatchRes = ((int)($postDispatchResCounts[$oid] ?? 0)) > 0;
            $isPhysicallyDispatched = $hasAttempt
                || $hasPostDispatchRes
                || in_array($st, ['out_for_delivery', 'delivery_failed', 'completed', 'void'], true);
            $isPaid = ((int)($paidByOrder[$oid] ?? 0)) === 1;

            $rf = $refundsByOrder[$oid] ?? null;
            $rfStatus = $rf ? (string)$rf['request_status'] : null;
            $hasPendingRefund = $rfStatus === 'pending';
            $hasApprovedRefund = $rfStatus === 'approved';

            $canPreDispatchCancel = in_array($st, self::PRE_DISPATCH_STATUSES, true) && !$isPhysicallyDispatched;

            $blockedReason = null;
            if ($st === 'cancelled') {
                $blockedReason = 'This order is cancelled and read-only. Create a new order for a new purchase.';
            } elseif ($st === 'void') {
                $blockedReason = 'Voided delivery orders cannot be ordinarily cancelled.';
            } elseif ($st === 'delivery_failed') {
                $blockedReason = 'Failed deliveries cannot be ordinarily cancelled; follow the existing rescheduling and return workflow.';
            } elseif ($st === 'completed') {
                $blockedReason = 'Fulfilled orders cannot be ordinarily cancelled. Post-fulfillment refund exceptions are handled separately by the Business Manager.';
            } elseif ($isPhysicallyDispatched) {
                $blockedReason = 'Order has already been physically collected/dispatched for delivery and can no longer be ordinarily cancelled.';
            }

            $cxl = $cancellationsByOrder[$oid] ?? null;

            $o['is_physically_dispatched'] = $isPhysicallyDispatched;
            $o['is_paid_order'] = $isPaid;
            $o['can_cancel_unpaid'] = $canPreDispatchCancel && !$isPaid;
            $o['can_request_paid_cancellation'] = $canPreDispatchCancel && $isPaid && !$hasPendingRefund && !$hasApprovedRefund;
            $o['cancellation_blocked_reason'] = $blockedReason;

            $o['cancellation_record'] = $cxl;
            $o['refund_request'] = $rf;
            $o['refund_request_status'] = $rfStatus;
            $o['refund_reference'] = $rf ? (string)$rf['refund_reference'] : null;
        }
        unset($o);

        return $orders;
    }

    private function assertPetStoreUnit(int $businessUnitId): void
    {
        if ($businessUnitId !== Units::petStoreId()) {
            throw new RuntimeException('Order cancellation workflow is strictly scoped to Pet Store.', self::ERR_FORBIDDEN);
        }
    }

    private function assertTopLevelTransaction(string $operation): void
    {
        if ($this->db->inTransaction()) {
            throw new RuntimeException("{$operation} cannot run inside an already-open transaction.");
        }
    }

    private function validateReason(string $reason, int $maxLength): string
    {
        $clean = trim($reason);
        if ($clean === '') {
            throw new RuntimeException('A cancellation reason is required.', self::ERR_UNPROCESSABLE);
        }
        if (mb_strlen($clean) > $maxLength) {
            throw new RuntimeException("Cancellation reason must not exceed {$maxLength} characters.", self::ERR_UNPROCESSABLE);
        }
        return $clean;
    }

    /**
     * @return array<string, mixed>
     */
    private function lockOrder(int $orderId, int $businessUnitId): array
    {
        $stmt = $this->db->prepare(
            "SELECT order_id, customer_id, business_unit_id, fulfillment_method, order_status,
                    total_amount, subtotal_amount, delivery_fee, delivery_employee_id
             FROM customer_order
             WHERE order_id = ? AND business_unit_id = ?
             LIMIT 1
             FOR UPDATE"
        );
        $stmt->execute([$orderId, $businessUnitId]);
        $order = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$order) {
            throw new RuntimeException("Order #ORD-{$orderId} was not found in Pet Store.", self::ERR_NOT_FOUND);
        }
        return $order;
    }

    /**
     * Authoritatively determine whether an order has been physically collected/dispatched.
     * Note: `delivery_employee_id` alone does NOT indicate physical dispatch.
     *
     * @param array<string, mixed> $order
     * @return array{is_physically_dispatched:bool, reason:?string}
     */
    private function inspectPhysicalDispatchInTransaction(int $orderId, array $order): array
    {
        $attStmt = $this->db->prepare(
            "SELECT COUNT(*) FROM delivery_attempt WHERE order_id = ? FOR UPDATE"
        );
        $attStmt->execute([$orderId]);
        if ((int)$attStmt->fetchColumn() > 0) {
            return [
                'is_physically_dispatched' => true,
                'reason' => 'delivery personnel have physically collected/dispatched this order',
            ];
        }

        $resStmt = $this->db->prepare(
            "SELECT COUNT(*)
             FROM order_item oi
             JOIN inventory_reservation ir ON ir.order_item_id = oi.order_item_id
             WHERE oi.order_id = ?
               AND ir.reservation_status IN ('in_transit', 'returned_pending_inspection', 'fulfilled')
             FOR UPDATE"
        );
        $resStmt->execute([$orderId]);
        if ((int)$resStmt->fetchColumn() > 0) {
            return [
                'is_physically_dispatched' => true,
                'reason' => 'order stock has already left store custody (in-transit/fulfilled)',
            ];
        }

        $st = (string)$order['order_status'];
        if ($st === 'out_for_delivery') {
            return [
                'is_physically_dispatched' => true,
                'reason' => 'order is already Out for Delivery',
            ];
        }

        return [
            'is_physically_dispatched' => false,
            'reason' => null,
        ];
    }

    /**
     * @param array<string, mixed> $order
     * @param array{is_physically_dispatched:bool, reason:?string} $dispatchState
     */
    private function assertPreDispatchEligible(int $orderId, array $order, array $dispatchState): void
    {
        $st = (string)$order['order_status'];
        if ($st === 'cancelled') {
            throw new RuntimeException(
                "Order #ORD-{$orderId} is already cancelled and is read-only.",
                self::ERR_CONFLICT
            );
        }
        if ($st === 'void') {
            throw new RuntimeException(
                "Order #ORD-{$orderId} is voided and cannot be ordinarily cancelled.",
                self::ERR_CONFLICT
            );
        }
        if ($st === 'delivery_failed') {
            throw new RuntimeException(
                "Order #ORD-{$orderId} is marked Delivery Failed and cannot be ordinarily cancelled. Follow the existing failed-delivery rescheduling and return workflow.",
                self::ERR_CONFLICT
            );
        }
        if ($st === 'completed') {
            throw new RuntimeException(
                "Order #ORD-{$orderId} is already completed and cannot be ordinarily cancelled.",
                self::ERR_CONFLICT
            );
        }
        if ($dispatchState['is_physically_dispatched'] || !in_array($st, self::PRE_DISPATCH_STATUSES, true)) {
            $detail = $dispatchState['reason'] ? " ({$dispatchState['reason']})" : '';
            throw new RuntimeException(
                "Order #ORD-{$orderId} cannot be ordinarily cancelled after physical dispatch{$detail}.",
                self::ERR_CONFLICT
            );
        }
    }

    /**
     * @return array{is_paid:bool, completed_payment_id:?int, completed_payment_amount:float, payment_method:?string}
     */
    private function inspectPaymentStateInTransaction(int $orderId): array
    {
        $stmt = $this->db->prepare(
            "SELECT payment_id, payment_type, payment_method, payment_status, amount
             FROM payment
             WHERE order_id = ?
             ORDER BY payment_id ASC
             FOR UPDATE"
        );
        $stmt->execute([$orderId]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        foreach ($rows as $row) {
            if ((string)$row['payment_type'] === 'payment' && (string)$row['payment_status'] === 'completed') {
                return [
                    'is_paid' => true,
                    'completed_payment_id' => (int)$row['payment_id'],
                    'completed_payment_amount' => (float)$row['amount'],
                    'payment_method' => (string)$row['payment_method'],
                ];
            }
        }

        return [
            'is_paid' => false,
            'completed_payment_id' => null,
            'completed_payment_amount' => 0.0,
            'payment_method' => !empty($rows[0]['payment_method']) ? (string)$rows[0]['payment_method'] : null,
        ];
    }

    private function generateCancellationRefundReference(int $orderId): string
    {
        $datePart = (new DateTimeImmutable('now', new DateTimeZone('UTC')))->format('Ymd');
        $randPart = strtoupper(bin2hex(random_bytes(3)));
        return self::CANCELLATION_REFUND_PREFIX . "{$datePart}-{$orderId}-{$randPart}";
    }

    private static function extractReasonFromSummary(string $summary): string
    {
        $pos = strrpos($summary, 'Reason:');
        if ($pos !== false) {
            $extracted = trim(substr($summary, $pos + 7));
            if ($extracted !== '') {
                return $extracted;
            }
        }
        return $summary;
    }
}
