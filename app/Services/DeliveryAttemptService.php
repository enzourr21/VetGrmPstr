<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\Database;
use App\Models\Audit;
use DateTimeImmutable;
use DateTimeZone;
use PDO;
use PDOException;
use RuntimeException;
use Throwable;

/**
 * Transactional Pet Store delivery-attempt lifecycle service (Task 4).
 *
 * Enforces:
 * - Maximum 4 total delivery attempts (Attempt #1 initial dispatch + Attempts #2-#4 retries).
 * - Persistent, non-overwriting per-attempt history in `delivery_attempt`.
 * - Any active Pet Store DELIVERY_PERSONNEL employee may take responsibility for an eligible retry.
 * - Mandatory server-side 3-point order-accuracy confirmation for Attempts #2-#4.
 * - Mandatory Pet Store Receptionist rescheduling (today to +2 days in Asia/Manila) before retry.
 * - Zero repeated stock/batch deductions or reservation mutations on retries or failure/voiding.
 * - Automatic transition to `void` when Attempt #4 fails (no 5th attempt, no auto-refund, no notifications).
 * - Soft UI removal of voided orders by an authorized Business Manager (no physical DELETE).
 *
 * Deliberate scope limitation:
 *   When a delivery order transitions to `void` after Attempt #4 fails, its existing `in_transit`
 *   inventory_reservation rows and inventory.in_transit / inventory.committed balances remain
 *   intentionally untouched so future return inspection and reconciliation workflows can be
 *   designed separately without risking unverified restocking.
 *
 * Attendance integration boundary:
 *   Attendance confirmation is NOT implemented here. Active employment/login does NOT imply
 *   confirmed attendance. Future attendance enforcement can be plugged into
 *   `assertEligibleCourierEmployeeInTransaction()` without rewriting attempt history or order statuses.
 */
final class DeliveryAttemptService
{
    public const PET_STORE_UNIT_ID = 1;
    public const MAX_ATTEMPTS = 4;
    public const MAX_RESCHEDULE_DAYS = 2;
    public const DELIVERY_TIMEZONE = 'Asia/Manila';

    public const ERR_NOT_FOUND = 404;
    public const ERR_FORBIDDEN = 403;
    public const ERR_CONFLICT = 409;
    public const ERR_UNPROCESSABLE = 422;

    private PDO $db;

    public function __construct(?PDO $db = null)
    {
        $this->db = $db ?? Database::pdo();
    }

    /**
     * Current calendar date (YYYY-MM-DD) in Philippine Standard Time (Asia/Manila).
     */
    public static function philippineTodayDate(?DateTimeImmutable $now = null): string
    {
        $tz = new DateTimeZone(self::DELIVERY_TIMEZONE);
        $instant = $now !== null ? $now->setTimezone($tz) : new DateTimeImmutable('now', $tz);
        return $instant->format('Y-m-d');
    }

    /**
     * Compute the current Asia/Manila calendar day and its exact UTC DATETIME half-open bounds
     * [start_utc, end_utc) for sargable comparisons against UTC-stored TIMESTAMP/DATETIME columns.
     *
     * @return array{today:string, start_utc:string, end_utc:string}
     */
    public static function philippineDayUtcBounds(?DateTimeImmutable $now = null): array
    {
        $phTz = new DateTimeZone(self::DELIVERY_TIMEZONE);
        $utcTz = new DateTimeZone('UTC');
        $today = self::philippineTodayDate($now);
        $dayStartPh = DateTimeImmutable::createFromFormat('!Y-m-d', $today, $phTz);
        if (!$dayStartPh) {
            throw new RuntimeException('Failed to resolve Asia/Manila day boundary.', self::ERR_UNPROCESSABLE);
        }
        $dayEndPh = $dayStartPh->modify('+1 day');

        return [
            'today' => $today,
            'start_utc' => $dayStartPh->setTimezone($utcTz)->format('Y-m-d H:i:s'),
            'end_utc' => $dayEndPh->setTimezone($utcTz)->format('Y-m-d H:i:s'),
        ];
    }

    /**
     * Current UTC DATETIME string (YYYY-MM-DD HH:MM:SS).
     */
    public static function utcNowString(?DateTimeImmutable $now = null): string
    {
        $utcTz = new DateTimeZone('UTC');
        $instant = $now !== null ? $now->setTimezone($utcTz) : new DateTimeImmutable('now', $utcTz);
        return $instant->format('Y-m-d H:i:s');
    }

    /** Canonical delivery failure reasons matching the courier dropdown. */
    public const ALLOWED_FAILURE_REASONS = [
        'Customer unavailable',
        'Address or location issue',
        'COD payment issue',
    ];

    /**
     * Normalize a stored or legacy delivery failure reason to one of the exact dropdown labels.
     */
    public static function normalizeFailureReason(?string $raw): string
    {
        $clean = trim((string)$raw);
        if ($clean === '') {
            return 'Not specified';
        }
        foreach (self::ALLOWED_FAILURE_REASONS as $allowed) {
            if (strcasecmp($clean, $allowed) === 0) {
                return $allowed;
            }
        }
        $lower = strtolower($clean);
        if (str_contains($lower, 'unavailable') || str_contains($lower, 'unreachable') || str_contains($lower, 'not home') || str_contains($lower, 'no answer')) {
            return 'Customer unavailable';
        }
        if (str_contains($lower, 'cod') || str_contains($lower, 'payment') || str_contains($lower, 'cash')) {
            return 'COD payment issue';
        }
        if (str_contains($lower, 'address') || str_contains($lower, 'location') || str_contains($lower, 'access')) {
            return 'Address or location issue';
        }
        return $clean;
    }

    /**
     * Validate a rescheduled delivery date (YYYY-MM-DD) against the Asia/Manila window [today, today + 2 days].
     */
    public static function validateRescheduledDate(string $rescheduledDateStr, ?DateTimeImmutable $now = null): DateTimeImmutable
    {
        $clean = trim($rescheduledDateStr);
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $clean)) {
            throw new RuntimeException(
                'Please enter a valid rescheduling date in YYYY-MM-DD format.',
                self::ERR_UNPROCESSABLE
            );
        }

        $phTz = new DateTimeZone(self::DELIVERY_TIMEZONE);
        $todayStr = self::philippineTodayDate($now);
        $today = DateTimeImmutable::createFromFormat('!Y-m-d', $todayStr, $phTz);
        $target = DateTimeImmutable::createFromFormat('!Y-m-d', $clean, $phTz);

        if (!$today || !$target || $target->format('Y-m-d') !== $clean) {
            throw new RuntimeException(
                'Please enter a valid calendar date in YYYY-MM-DD format.',
                self::ERR_UNPROCESSABLE
            );
        }

        $maxDate = $today->modify('+' . self::MAX_RESCHEDULE_DAYS . ' days');
        if ($target < $today || $target > $maxDate) {
            throw new RuntimeException(
                'Rescheduled date must be within ' . self::MAX_RESCHEDULE_DAYS
                . ' calendar days from today (between ' . $today->format('M j, Y')
                . ' and ' . $maxDate->format('M j, Y') . ', Asia/Manila).',
                self::ERR_UNPROCESSABLE
            );
        }

        return $target;
    }

    /**
     * Strictly normalize the three mandatory retry order-accuracy confirmations from POST or service input.
     * Supports either `confirm_*` form field names or canonical keys without silent truthy coercion.
     *
     * @param array<string,mixed> $input
     * @return array{items_match:bool, quantities_match:bool, no_damage:bool}
     */
    public static function parseAccuracyConfirmations(array $input): array
    {
        $rawItems = array_key_exists('confirm_items_match', $input)
            ? $input['confirm_items_match']
            : ($input['items_match'] ?? null);
        $rawQuantities = array_key_exists('confirm_quantities_match', $input)
            ? $input['confirm_quantities_match']
            : ($input['quantities_match'] ?? null);
        $rawNoDamage = array_key_exists('confirm_no_damage', $input)
            ? $input['confirm_no_damage']
            : ($input['no_damage'] ?? null);

        return [
            'items_match' => self::isExplicitlyConfirmed($rawItems),
            'quantities_match' => self::isExplicitlyConfirmed($rawQuantities),
            'no_damage' => self::isExplicitlyConfirmed($rawNoDamage),
        ];
    }

    private static function isExplicitlyConfirmed(mixed $value): bool
    {
        if (is_bool($value)) {
            return $value;
        }
        if (is_int($value)) {
            return $value === 1;
        }
        if (is_string($value)) {
            return in_array(strtolower(trim($value)), ['1', 'true', 'on', 'yes'], true);
        }
        return false;
    }

    /**
     * @param array<string,mixed> $input
     */
    private static function assertAllAccuracyConfirmations(array $input): void
    {
        $parsed = self::parseAccuracyConfirmations($input);
        $missing = [];
        if (!$parsed['items_match']) {
            $missing[] = 'items exactly match the order';
        }
        if (!$parsed['quantities_match']) {
            $missing[] = 'quantities match the order';
        }
        if (!$parsed['no_damage']) {
            $missing[] = 'no items are damaged or defective';
        }

        if ($missing !== []) {
            throw new RuntimeException(
                'All three order-accuracy confirmations are mandatory before re-dispatch. Missing: '
                . implode('; ', $missing) . '.',
                self::ERR_UNPROCESSABLE
            );
        }
    }

    /**
     * Guard invoked inside OrderReservationService::dispatchDeliveryOrder() so initial dispatch
     * cannot overwrite or duplicate existing attempt history.
     */
    public static function assertNoExistingAttemptsInTransaction(PDO $db, int $orderId): void
    {
        if (!$db->inTransaction()) {
            throw new RuntimeException('Delivery attempt check must run inside an active transaction.', self::ERR_CONFLICT);
        }

        $stmt = $db->prepare(
            "SELECT attempt_id, attempt_number, outcome
             FROM delivery_attempt
             WHERE order_id = ?
             ORDER BY attempt_number ASC
             FOR UPDATE"
        );
        $stmt->execute([$orderId]);
        $existing = $stmt->fetchAll(PDO::FETCH_ASSOC);

        if ($existing) {
            throw new RuntimeException(
                "Order #ORD-{$orderId} already has recorded delivery attempt(s). Use the retry re-dispatch workflow for failed deliveries.",
                self::ERR_CONFLICT
            );
        }
    }

    /**
     * Validate that a UTC DATETIME string is non-empty and a real calendar timestamp.
     */
    private static function assertValidUtcDatetime(string $timestamp, string $fieldLabel): void
    {
        $clean = trim($timestamp);
        if (!preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $clean)) {
            throw new RuntimeException(
                "A valid UTC {$fieldLabel} timestamp (YYYY-MM-DD HH:MM:SS) is required for newly created delivery attempts.",
                self::ERR_UNPROCESSABLE
            );
        }
        $parsed = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $clean, new DateTimeZone('UTC'));
        if (!$parsed || $parsed->format('Y-m-d H:i:s') !== $clean) {
            throw new RuntimeException(
                "Invalid UTC {$fieldLabel} timestamp value.",
                self::ERR_UNPROCESSABLE
            );
        }
    }

    /**
     * Insert Attempt #1 inside the same transaction as first dispatch (`processing -> out_for_delivery`).
     * Newly created attempts strictly require a valid non-null UTC `dispatched_at` timestamp.
     *
     * @return array{attempt_id:int, attempt_number:int, dispatched_at:string}
     */
    public static function insertInitialAttemptInTransaction(
        PDO $db,
        int $orderId,
        int $businessUnitId,
        int $courierEmployeeId,
        int $actorUserId,
        ?DateTimeImmutable $now = null
    ): array {
        if (!$db->inTransaction()) {
            throw new RuntimeException('Initial delivery attempt insert must run inside an active transaction.', self::ERR_CONFLICT);
        }

        $dispatchedAt = self::utcNowString($now);
        self::assertValidUtcDatetime($dispatchedAt, 'dispatched_at');
        $stmt = $db->prepare(
            "INSERT INTO delivery_attempt (
                order_id, business_unit_id, attempt_number, courier_employee_id,
                dispatched_by_user_id, dispatched_at, outcome,
                confirmed_items_match, confirmed_quantities_match, confirmed_no_damage,
                confirmed_by_employee_id, confirmed_at
             ) VALUES (?, ?, 1, ?, ?, ?, 'in_progress', 0, 0, 0, NULL, NULL)"
        );

        try {
            $stmt->execute([$orderId, $businessUnitId, $courierEmployeeId, $actorUserId, $dispatchedAt]);
        } catch (PDOException $e) {
            if (self::isDuplicateKeyException($e)) {
                throw new RuntimeException(
                    "Delivery attempt #1 already exists for Order #ORD-{$orderId}.",
                    self::ERR_CONFLICT,
                    $e
                );
            }
            throw $e;
        }

        return [
            'attempt_id' => (int)$db->lastInsertId(),
            'attempt_number' => 1,
            'dispatched_at' => $dispatchedAt,
        ];
    }

    /**
     * Lock and validate the single active (`in_progress`) delivery attempt inside an open transaction.
     * Legacy attempts may carry `dispatched_at = null` when the historical dispatch time is unknown.
     *
     * @return array{attempt_id:int, attempt_number:int, courier_employee_id:int, dispatched_at:?string}
     */
    public static function lockActiveAttemptInTransaction(
        PDO $db,
        int $orderId,
        int $businessUnitId,
        int $courierEmployeeId
    ): array {
        if (!$db->inTransaction()) {
            throw new RuntimeException('Active delivery attempt lock must run inside an active transaction.', self::ERR_CONFLICT);
        }

        $stmt = $db->prepare(
            "SELECT attempt_id, order_id, business_unit_id, attempt_number, courier_employee_id, outcome, dispatched_at
             FROM delivery_attempt
             WHERE order_id = ? AND business_unit_id = ? AND outcome = 'in_progress'
             ORDER BY attempt_number ASC
             FOR UPDATE"
        );
        $stmt->execute([$orderId, $businessUnitId]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        if (count($rows) === 0) {
            throw new RuntimeException(
                "Order #ORD-{$orderId} has no valid active delivery attempt in progress.",
                self::ERR_CONFLICT
            );
        }
        if (count($rows) > 1) {
            throw new RuntimeException(
                "Order #ORD-{$orderId} has conflicting active delivery attempts and cannot proceed.",
                self::ERR_CONFLICT
            );
        }

        $row = $rows[0];
        if ((int)$row['courier_employee_id'] !== $courierEmployeeId) {
            throw new RuntimeException(
                'Only the courier assigned to the active delivery attempt may complete or report a failure for this order.',
                self::ERR_FORBIDDEN
            );
        }

        $attemptNumber = (int)$row['attempt_number'];
        if ($attemptNumber < 1 || $attemptNumber > self::MAX_ATTEMPTS) {
            throw new RuntimeException(
                "Invalid active delivery attempt number ({$attemptNumber}) for Order #ORD-{$orderId}.",
                self::ERR_CONFLICT
            );
        }

        return [
            'attempt_id' => (int)$row['attempt_id'],
            'attempt_number' => $attemptNumber,
            'courier_employee_id' => (int)$row['courier_employee_id'],
            'dispatched_at' => $row['dispatched_at'] !== null ? (string)$row['dispatched_at'] : null,
        ];
    }

    /**
     * Mark the locked active delivery attempt as `completed` inside the same transaction as order completion.
     */
    public static function completeActiveAttemptInTransaction(
        PDO $db,
        int $attemptId,
        int $orderId,
        int $businessUnitId,
        int $courierEmployeeId,
        ?DateTimeImmutable $now = null
    ): string {
        if (!$db->inTransaction()) {
            throw new RuntimeException('Delivery attempt completion must run inside an active transaction.', self::ERR_CONFLICT);
        }

        $completedAt = self::utcNowString($now);
        $stmt = $db->prepare(
            "UPDATE delivery_attempt
             SET outcome = 'completed',
                 completed_at = ?,
                 updated_at = NOW()
             WHERE attempt_id = ?
               AND order_id = ?
               AND business_unit_id = ?
               AND courier_employee_id = ?
               AND outcome = 'in_progress'"
        );
        $stmt->execute([$completedAt, $attemptId, $orderId, $businessUnitId, $courierEmployeeId]);
        if ($stmt->rowCount() !== 1) {
            throw new RuntimeException(
                "Active delivery attempt #{$attemptId} for Order #ORD-{$orderId} could not be marked completed.",
                self::ERR_CONFLICT
            );
        }

        return $completedAt;
    }

    /**
     * Atomically re-dispatch a rescheduled `delivery_failed` order for Attempts #2-#4.
     *
     * CRITICAL stock invariant:
     *   First dispatch (`OrderReservationService::dispatchDeliveryOrder()`) already moved stock
     *   from `inventory.on_hand` (and pinned `inventory_batch.quantity`) into `inventory.in_transit`
     *   and transitioned `inventory_reservation` rows to `'in_transit'`. Retry attempts intentionally
     *   reuse those existing in-transit reservations and perform ZERO mutations to `inventory`,
     *   `inventory_batch`, `inventory_reservation`, or `inventory_movement`.
     *
     * @param array<string,mixed> $confirmations
     * @param callable():void|null $paymentEligibilityCheck
     * @return array{
     *   order_id:int,
     *   order_status:string,
     *   attempt_id:int,
     *   attempt_number:int,
     *   courier_employee_id:int,
     *   confirmed_by_employee_id:int,
     *   confirmed_at:string,
     *   dispatched_at:string,
     *   rescheduled_date:string
     * }
     */
    public function redispatchFailedDeliveryOrder(
        int $orderId,
        int $businessUnitId,
        int $courierEmployeeId,
        int $actorUserId,
        array $confirmations,
        ?callable $paymentEligibilityCheck = null,
        ?DateTimeImmutable $now = null
    ): array {
        $this->assertTopLevelTransaction('Delivery retry re-dispatch');

        $this->db->exec('SET TRANSACTION ISOLATION LEVEL READ COMMITTED');
        $this->db->beginTransaction();
        try {
            // 1. Verify active DELIVERY_PERSONNEL role assignment scoped to this business unit.
            //    Any active Pet Store DELIVERY_PERSONNEL employee may take responsibility for a retry.
            $this->assertEligibleCourierEmployeeInTransaction($courierEmployeeId, $actorUserId, $businessUnitId);

            // 2. Lock customer_order exclusively and validate scope, fulfillment method, and status.
            $order = $this->lockOrderForUpdate($orderId, $businessUnitId);
            if ((string)$order['fulfillment_method'] !== 'delivery') {
                throw new RuntimeException(
                    'Only delivery orders may be re-dispatched.',
                    self::ERR_FORBIDDEN
                );
            }

            $currentStatus = (string)$order['order_status'];
            if ($currentStatus === 'void') {
                throw new RuntimeException(
                    "Order #ORD-{$orderId} is void and cannot be re-dispatched.",
                    self::ERR_CONFLICT
                );
            }
            if ($currentStatus !== 'delivery_failed') {
                throw new RuntimeException(
                    "Order #ORD-{$orderId} must be in Delivery Failed status before re-dispatch (current status: '{$currentStatus}').",
                    self::ERR_CONFLICT
                );
            }

            // 3. Delivery Personnel may initiate retries (Attempts #2-#4) independently
            //    without requiring prior Receptionist rescheduling.
            $rescheduledDate = trim((string)($order['rescheduled_date'] ?? ''));

            // 4. Lock all prior delivery_attempt rows for this order to serialize attempt numbering.
            $attStmt = $this->db->prepare(
                "SELECT attempt_id, attempt_number, outcome, courier_employee_id
                 FROM delivery_attempt
                 WHERE order_id = ? AND business_unit_id = ?
                 ORDER BY attempt_number ASC
                 FOR UPDATE"
            );
            $attStmt->execute([$orderId, $businessUnitId]);
            $attempts = $attStmt->fetchAll(PDO::FETCH_ASSOC);

            $maxAttempt = 0;
            foreach ($attempts as $att) {
                if ((string)$att['outcome'] === 'in_progress') {
                    throw new RuntimeException(
                        "Order #ORD-{$orderId} already has an active delivery attempt in progress.",
                        self::ERR_CONFLICT
                    );
                }
                $num = (int)$att['attempt_number'];
                if ($num > $maxAttempt) {
                    $maxAttempt = $num;
                }
            }

            if ($maxAttempt < 1) {
                // Backfill legacy failed Attempt #1 (dispatched_at = NULL) for pre-lifecycle delivery_failed orders
                $legacyCourierId = (int)($order['delivery_employee_id'] ?? 0) > 0
                    ? (int)$order['delivery_employee_id']
                    : $courierEmployeeId;
                $legacyDispatchedByUserId = $actorUserId;
                if ($legacyCourierId !== $courierEmployeeId) {
                    $empUserStmt = $this->db->prepare(
                        "SELECT user_account_id FROM employee WHERE employee_id = ? LIMIT 1"
                    );
                    $empUserStmt->execute([$legacyCourierId]);
                    $empUserId = (int)($empUserStmt->fetchColumn() ?: 0);
                    if ($empUserId > 0) {
                        $legacyDispatchedByUserId = $empUserId;
                    }
                }
                $legacyFailedAt = trim((string)($order['delivery_failed_at'] ?? '')) !== ''
                    ? (string)$order['delivery_failed_at']
                    : self::utcNowString($now);
                $legacyReason = trim((string)($order['delivery_failure_reason'] ?? '')) !== ''
                    ? self::normalizeFailureReason((string)$order['delivery_failure_reason'])
                    : 'Customer unavailable';
                $bfStmt = $this->db->prepare(
                    "INSERT INTO delivery_attempt
                        (order_id, business_unit_id, attempt_number, courier_employee_id,
                         dispatched_by_user_id, outcome, failure_reason, dispatched_at, failed_at,
                         created_at, updated_at)
                     VALUES (?, ?, 1, ?, ?, 'failed', ?, NULL, ?, NOW(), NOW())"
                );
                $bfStmt->execute([
                    $orderId,
                    $businessUnitId,
                    $legacyCourierId,
                    $legacyDispatchedByUserId,
                    $legacyReason,
                    $legacyFailedAt,
                ]);
                $maxAttempt = 1;
            }
            if ($maxAttempt >= self::MAX_ATTEMPTS) {
                throw new RuntimeException(
                    "Order #ORD-{$orderId} has reached the maximum of " . self::MAX_ATTEMPTS
                    . ' delivery attempts. No fifth attempt is permitted.',
                    self::ERR_CONFLICT
                );
            }

            // 5. Enforce all three mandatory order-accuracy confirmations server-side.
            self::assertAllAccuracyConfirmations($confirmations);

            // 6. Verify payment eligibility (e.g. block refunded orders).
            if ($paymentEligibilityCheck !== null) {
                $paymentEligibilityCheck();
            }

            $nextAttempt = $maxAttempt + 1;
            $nowUtc = self::utcNowString($now);
            self::assertValidUtcDatetime($nowUtc, 'dispatched_at');
            $previousCourierLabel = $order['delivery_employee_id'] !== null
                ? (string)(int)$order['delivery_employee_id']
                : 'none';

            // 7. Insert the new retry attempt row. The confirming employee MUST equal the courier
            //    responsible for this new attempt (`courier_employee_id`).
            $insStmt = $this->db->prepare(
                "INSERT INTO delivery_attempt (
                    order_id, business_unit_id, attempt_number, courier_employee_id,
                    dispatched_by_user_id, dispatched_at, outcome,
                    confirmed_items_match, confirmed_quantities_match, confirmed_no_damage,
                    confirmed_by_employee_id, confirmed_at
                 ) VALUES (?, ?, ?, ?, ?, ?, 'in_progress', 1, 1, 1, ?, ?)"
            );
            try {
                $insStmt->execute([
                    $orderId,
                    $businessUnitId,
                    $nextAttempt,
                    $courierEmployeeId,
                    $actorUserId,
                    $nowUtc,
                    $courierEmployeeId,
                    $nowUtc,
                ]);
            } catch (PDOException $e) {
                if (self::isDuplicateKeyException($e)) {
                    throw new RuntimeException(
                        "Delivery attempt #{$nextAttempt} for Order #ORD-{$orderId} was already claimed concurrently.",
                        self::ERR_CONFLICT,
                        $e
                    );
                }
                throw $e;
            }
            $attemptId = (int)$this->db->lastInsertId();

            // 8. Transition customer_order back to out_for_delivery with the new responsible courier.
            //    Prior attempt history remains untouched in delivery_attempt.
            //    Inventory / batches / in_transit reservations are intentionally untouched.
            $updStmt = $this->db->prepare(
                "UPDATE customer_order
                 SET order_status = 'out_for_delivery',
                     delivery_employee_id = ?,
                     updated_at = NOW()
                 WHERE order_id = ?
                   AND business_unit_id = ?
                   AND order_status = 'delivery_failed'"
            );
            $updStmt->execute([$courierEmployeeId, $orderId, $businessUnitId]);
            if ($updStmt->rowCount() !== 1) {
                throw new RuntimeException(
                    "Order #ORD-{$orderId} status changed concurrently and could not be re-dispatched.",
                    self::ERR_CONFLICT
                );
            }

            $scheduleSuffix = $rescheduledDate !== '' ? "; scheduled {$rescheduledDate}" : '';
            Audit::record(
                $this->db,
                'delivery.redispatched',
                "Re-dispatched delivery order #ORD-{$orderId} for attempt #{$nextAttempt} of " . self::MAX_ATTEMPTS
                . " (courier employee #{$courierEmployeeId}; 3-point accuracy confirmation verified{$scheduleSuffix}).",
                $businessUnitId,
                $actorUserId,
                $courierEmployeeId,
                "status:delivery_failed; courier:{$previousCourierLabel}; attempt:{$maxAttempt}",
                "status:out_for_delivery; courier:{$courierEmployeeId}; attempt:{$nextAttempt}; confirmed:1,1,1",
                'customer_order',
                $orderId
            );

            $this->db->commit();

            return [
                'order_id' => $orderId,
                'order_status' => 'out_for_delivery',
                'attempt_id' => $attemptId,
                'attempt_number' => $nextAttempt,
                'courier_employee_id' => $courierEmployeeId,
                'confirmed_by_employee_id' => $courierEmployeeId,
                'confirmed_at' => $nowUtc,
                'dispatched_at' => $nowUtc,
                'rescheduled_date' => $rescheduledDate,
            ];
        } catch (Throwable $e) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $e;
        }
    }

    /**
     * Atomically record a failed delivery attempt for an `out_for_delivery` order.
     *
     * - Attempts #1-#3: closes attempt as `'failed'`, preserves prior attempts, transitions order to `'delivery_failed'`.
     * - Attempt #4: closes attempt as `'failed'`, transitions order directly to `'void'`, records `voided_at`
     *   and actor metadata. Does NOT modify inventory/reservations, does NOT auto-refund prepaid payments,
     *   and does NOT create or dispatch any customer notification.
     *
     * @return array{
     *   order_id:int,
     *   order_status:string,
     *   attempt_id:int,
     *   attempt_number:int,
     *   voided:bool,
     *   voided_at:?string,
     *   failed_at:string,
     *   failure_reason:string,
     *   remaining_attempts:int
     * }
     */
    public function failDeliveryAttempt(
        int $orderId,
        int $businessUnitId,
        int $courierEmployeeId,
        int $actorUserId,
        string $failureReason,
        ?DateTimeImmutable $now = null
    ): array {
        $cleanReason = trim($failureReason);
        if ($cleanReason === '' || mb_strlen($cleanReason) > 255) {
            throw new RuntimeException(
                'Please select a valid delivery failure reason.',
                self::ERR_UNPROCESSABLE
            );
        }
        $canonicalReason = self::normalizeFailureReason($cleanReason);
        $reasonToStore = $canonicalReason;
        $reasonAuditLabel = $canonicalReason;

        $this->assertTopLevelTransaction('Delivery failure recording');

        $this->db->exec('SET TRANSACTION ISOLATION LEVEL READ COMMITTED');
        $this->db->beginTransaction();
        try {
            $this->assertEligibleCourierEmployeeInTransaction($courierEmployeeId, $actorUserId, $businessUnitId);

            $order = $this->lockOrderForUpdate($orderId, $businessUnitId);
            if ((string)$order['fulfillment_method'] !== 'delivery') {
                throw new RuntimeException(
                    'Only delivery orders may be marked as delivery failed.',
                    self::ERR_FORBIDDEN
                );
            }

            $assignedEmpId = (int)($order['delivery_employee_id'] ?? 0);
            $isSuperAdmin = $this->isActiveSuperAdmin($actorUserId);
            if (!$isSuperAdmin && $assignedEmpId > 0 && $assignedEmpId !== $courierEmployeeId) {
                throw new RuntimeException(
                    'Only the assigned courier may report a delivery failure for this order.',
                    self::ERR_FORBIDDEN
                );
            }

            $currentStatus = (string)$order['order_status'];
            if ($currentStatus === 'void') {
                throw new RuntimeException(
                    "Order #ORD-{$orderId} is already void and cannot be marked failed again.",
                    self::ERR_CONFLICT
                );
            }
            if ($currentStatus !== 'out_for_delivery') {
                throw new RuntimeException(
                    "Order #ORD-{$orderId} must be Out for Delivery to report a delivery failure (current status: '{$currentStatus}').",
                    self::ERR_CONFLICT
                );
            }

            $nowUtc = self::utcNowString($now);
            $effectiveCourierId = $assignedEmpId > 0 ? $assignedEmpId : $courierEmployeeId;
            try {
                $activeAttempt = self::lockActiveAttemptInTransaction($this->db, $orderId, $businessUnitId, $effectiveCourierId);
            } catch (RuntimeException $e) {
                if ($assignedEmpId === 0 || $isSuperAdmin) {
                    $seeded = self::insertInitialAttemptInTransaction(
                        $this->db,
                        $orderId,
                        $businessUnitId,
                        $effectiveCourierId,
                        $actorUserId,
                        $now
                    );
                    $activeAttempt = [
                        'attempt_id' => (int)$seeded['attempt_id'],
                        'attempt_number' => (int)$seeded['attempt_number'],
                        'courier_employee_id' => $effectiveCourierId,
                    ];
                } else {
                    throw $e;
                }
            }
            $attemptId = $activeAttempt['attempt_id'];
            $attemptNumber = $activeAttempt['attempt_number'];

            // Close ONLY the currently active attempt row; previous attempt rows remain immutable.
            $updAtt = $this->db->prepare(
                "UPDATE delivery_attempt
                 SET outcome = 'failed',
                     failure_reason = ?,
                     failed_at = ?,
                     updated_at = NOW()
                 WHERE attempt_id = ?
                   AND order_id = ?
                   AND business_unit_id = ?
                   AND courier_employee_id = ?
                   AND outcome = 'in_progress'"
            );
            $updAtt->execute([$reasonToStore, $nowUtc, $attemptId, $orderId, $businessUnitId, $effectiveCourierId]);
            if ($updAtt->rowCount() !== 1) {
                throw new RuntimeException(
                    "Active delivery attempt #{$attemptNumber} for Order #ORD-{$orderId} could not be closed as failed.",
                    self::ERR_CONFLICT
                );
            }

            $isFinalAttempt = $attemptNumber >= self::MAX_ATTEMPTS;
            $newStatus = $isFinalAttempt ? 'void' : 'delivery_failed';

            if ($isFinalAttempt) {
                // Deliberate limitation: existing `in_transit` inventory_reservation rows and
                // inventory.in_transit / inventory.committed balances remain untouched here so
                // future return inspection & reconciliation can be implemented separately.
                // Prepaid payment records are preserved untouched (no automatic refunds).
                // No notifications are sent.
                $updOrd = $this->db->prepare(
                    "UPDATE customer_order
                     SET order_status = 'void',
                         delivery_failure_reason = ?,
                         delivery_failed_at = ?,
                         rescheduled_date = NULL,
                         voided_at = ?,
                         voided_by_user_id = ?,
                         voided_by_employee_id = ?,
                         updated_at = NOW()
                     WHERE order_id = ?
                       AND business_unit_id = ?
                       AND order_status = 'out_for_delivery'"
                );
                $updOrd->execute([
                    $reasonToStore,
                    $nowUtc,
                    $nowUtc,
                    $actorUserId,
                    $courierEmployeeId,
                    $orderId,
                    $businessUnitId,
                ]);
                if ($updOrd->rowCount() !== 1) {
                    throw new RuntimeException(
                        "Order #ORD-{$orderId} could not be transitioned to void.",
                        self::ERR_CONFLICT
                    );
                }

                Audit::record(
                    $this->db,
                    'delivery.voided',
                    "Delivery attempt #{$attemptNumber} of " . self::MAX_ATTEMPTS
                    . " failed for order #ORD-{$orderId}; order automatically transitioned to void. Reason: {$reasonAuditLabel}",
                    $businessUnitId,
                    $actorUserId,
                    $courierEmployeeId,
                    "status:out_for_delivery; courier:{$courierEmployeeId}; attempt:{$attemptNumber}",
                    "status:void; courier:{$courierEmployeeId}; attempt:{$attemptNumber}; reason:{$reasonAuditLabel}",
                    'customer_order',
                    $orderId
                );

                CustomerNotificationService::notifyOrderCancelled(
                    $this->db,
                    (int)($order['customer_id'] ?? 0),
                    $orderId,
                    $businessUnitId,
                    $reasonAuditLabel,
                    CustomerNotificationService::TYPE_ORDER_VOIDED
                );
            } else {
                $updOrd = $this->db->prepare(
                    "UPDATE customer_order
                     SET order_status = 'delivery_failed',
                         delivery_failure_reason = ?,
                         delivery_failed_at = ?,
                         rescheduled_date = NULL,
                         updated_at = NOW()
                     WHERE order_id = ?
                       AND business_unit_id = ?
                       AND order_status = 'out_for_delivery'"
                );
                $updOrd->execute([
                    $reasonToStore,
                    $nowUtc,
                    $orderId,
                    $businessUnitId,
                ]);
                if ($updOrd->rowCount() !== 1) {
                    throw new RuntimeException(
                        "Order #ORD-{$orderId} could not be transitioned to delivery_failed.",
                        self::ERR_CONFLICT
                    );
                }

                Audit::record(
                    $this->db,
                    'delivery.failed',
                    "Reported delivery failure for order #ORD-{$orderId} (attempt #{$attemptNumber} of " . self::MAX_ATTEMPTS
                    . "): {$reasonAuditLabel}",
                    $businessUnitId,
                    $actorUserId,
                    $courierEmployeeId,
                    "status:out_for_delivery; courier:{$courierEmployeeId}; attempt:{$attemptNumber}",
                    "status:delivery_failed; courier:{$courierEmployeeId}; attempt:{$attemptNumber}; reason:{$reasonAuditLabel}",
                    'customer_order',
                    $orderId
                );
            }

            $this->db->commit();

            return [
                'order_id' => $orderId,
                'order_status' => $newStatus,
                'attempt_id' => $attemptId,
                'attempt_number' => $attemptNumber,
                'voided' => $isFinalAttempt,
                'voided_at' => $isFinalAttempt ? $nowUtc : null,
                'failed_at' => $nowUtc,
                'failure_reason' => $cleanReason,
                'remaining_attempts' => max(0, self::MAX_ATTEMPTS - $attemptNumber),
            ];
        } catch (Throwable $e) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $e;
        }
    }

    /**
     * Atomically set or update `customer_order.rescheduled_date` for a failed delivery order.
     * Locks the order and its attempt rows `FOR UPDATE`, validates the Asia/Manila date window
     * [today, today + 2 days], rejects terminal/non-failed statuses (including void, completed,
     * cancelled), uses a conditional status-scoped UPDATE, and records an atomic audit entry.
     *
     * @return array{
     *   order_id:int,
     *   order_status:string,
     *   previous_rescheduled_date:?string,
     *   rescheduled_date:string,
     *   attempt_count:int
     * }
     */
    public function rescheduleFailedDelivery(
        int $orderId,
        int $businessUnitId,
        int $actorUserId,
        ?int $actorEmployeeId,
        string $rescheduledDateStr,
        ?DateTimeImmutable $now = null
    ): array {
        $targetDate = self::validateRescheduledDate($rescheduledDateStr, $now);
        $formattedDate = $targetDate->format('Y-m-d');

        $this->assertTopLevelTransaction('Delivery rescheduling');

        $this->db->exec('SET TRANSACTION ISOLATION LEVEL READ COMMITTED');
        $this->db->beginTransaction();
        try {
            $order = $this->lockOrderForUpdate($orderId, $businessUnitId);
            if ((string)$order['fulfillment_method'] !== 'delivery') {
                throw new RuntimeException('Only delivery orders can be rescheduled.', self::ERR_FORBIDDEN);
            }

            $currentStatus = (string)$order['order_status'];
            if ($currentStatus === 'void') {
                throw new RuntimeException(
                    "Order #ORD-{$orderId} is void and cannot be rescheduled.",
                    self::ERR_CONFLICT
                );
            }
            if (in_array($currentStatus, ['completed', 'cancelled'], true)) {
                throw new RuntimeException(
                    "Order #ORD-{$orderId} is {$currentStatus} and cannot be rescheduled.",
                    self::ERR_CONFLICT
                );
            }
            if ($currentStatus !== 'delivery_failed') {
                throw new RuntimeException(
                    "Only orders in Delivery Failed status can be rescheduled (current status: '{$currentStatus}').",
                    self::ERR_CONFLICT
                );
            }

            $attStmt = $this->db->prepare(
                "SELECT attempt_number, outcome
                 FROM delivery_attempt
                 WHERE order_id = ? AND business_unit_id = ?
                 ORDER BY attempt_number ASC
                 FOR UPDATE"
            );
            $attStmt->execute([$orderId, $businessUnitId]);
            $attempts = $attStmt->fetchAll(PDO::FETCH_ASSOC);

            $maxAttempt = 0;
            foreach ($attempts as $att) {
                if ((string)$att['outcome'] === 'in_progress') {
                    throw new RuntimeException(
                        "Order #ORD-{$orderId} already has an active delivery attempt and cannot be rescheduled.",
                        self::ERR_CONFLICT
                    );
                }
                $num = (int)$att['attempt_number'];
                if ($num > $maxAttempt) {
                    $maxAttempt = $num;
                }
            }

            if ($maxAttempt >= self::MAX_ATTEMPTS) {
                throw new RuntimeException(
                    "Order #ORD-{$orderId} has exhausted all " . self::MAX_ATTEMPTS . ' delivery attempts and cannot be rescheduled.',
                    self::ERR_CONFLICT
                );
            }

            $prevDate = $order['rescheduled_date'] !== null && $order['rescheduled_date'] !== ''
                ? (string)$order['rescheduled_date']
                : null;

            $updStmt = $this->db->prepare(
                "UPDATE customer_order
                 SET rescheduled_date = ?,
                     updated_at = NOW()
                 WHERE order_id = ?
                   AND business_unit_id = ?
                   AND order_status = 'delivery_failed'"
            );
            $updStmt->execute([$formattedDate, $orderId, $businessUnitId]);
            if ($updStmt->rowCount() !== 1) {
                throw new RuntimeException(
                    "Order #ORD-{$orderId} status changed concurrently and could not be rescheduled.",
                    self::ERR_CONFLICT
                );
            }

            Audit::record(
                $this->db,
                'petstore_receptionist.delivery.reschedule',
                "Coordinated delivery rescheduling for Order #ORD-{$orderId} to {$formattedDate} (Asia/Manila). Status remains Delivery Failed until re-dispatched by Delivery Personnel.",
                $businessUnitId,
                $actorUserId,
                $actorEmployeeId !== null && $actorEmployeeId > 0 ? $actorEmployeeId : null,
                'rescheduled_date:' . ($prevDate ?? 'none'),
                "rescheduled_date:{$formattedDate}; status:delivery_failed",
                'customer_order',
                $orderId
            );

            $this->db->commit();

            return [
                'order_id' => $orderId,
                'order_status' => 'delivery_failed',
                'previous_rescheduled_date' => $prevDate,
                'rescheduled_date' => $formattedDate,
                'attempt_count' => $maxAttempt,
            ];
        } catch (Throwable $e) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $e;
        }
    }

    /**
     * Soft-remove a voided delivery order from staff management interfaces without deleting
     * the order, delivery_attempt history, payment records, or audit log.
     *
     * Strictly verifies server-side that the acting user holds an active Pet Store BUSINESS_MANAGER
     * role for `PET_STORE_UNIT_ID` (unit 1). Rejects Super Administrators without that role,
     * Receptionists, Delivery Personnel, Inventory Managers, and users from other business units.
     * Sends NO notifications.
     *
     * @return array{
     *   order_id:int,
     *   order_status:string,
     *   void_removed_at:string,
     *   void_removed_by_user_id:int,
     *   void_removed_by_employee_id:int
     * }
     */
    public function removeVoidedOrderFromInterface(
        int $orderId,
        int $businessUnitId,
        int $actorUserId,
        ?DateTimeImmutable $now = null
    ): array {
        $this->assertTopLevelTransaction('Voided order interface removal');

        $this->db->exec('SET TRANSACTION ISOLATION LEVEL READ COMMITTED');
        $this->db->beginTransaction();
        try {
            $removerEmployeeId = $this->assertAuthorizedVoidRemoverInTransaction(
                $actorUserId,
                $businessUnitId
            );

            $order = $this->lockOrderForUpdate($orderId, $businessUnitId);
            if ((string)$order['fulfillment_method'] !== 'delivery') {
                throw new RuntimeException(
                    'Only voided delivery orders may be removed through this workflow.',
                    self::ERR_FORBIDDEN
                );
            }

            $currentStatus = (string)$order['order_status'];
            if ($currentStatus !== 'void') {
                throw new RuntimeException(
                    "Only voided orders can be removed from the interface (Order #ORD-{$orderId} is '{$currentStatus}').",
                    self::ERR_CONFLICT
                );
            }

            if (!empty($order['void_removed_at'])) {
                throw new RuntimeException(
                    "Voided Order #ORD-{$orderId} has already been removed from the interface.",
                    self::ERR_CONFLICT
                );
            }

            $nowUtc = self::utcNowString($now);
            $updStmt = $this->db->prepare(
                "UPDATE customer_order
                 SET void_removed_at = ?,
                     void_removed_by_user_id = ?,
                     void_removed_by_employee_id = ?,
                     updated_at = NOW()
                 WHERE order_id = ?
                   AND business_unit_id = ?
                   AND order_status = 'void'
                   AND void_removed_at IS NULL"
            );
            $updStmt->execute([
                $nowUtc,
                $actorUserId,
                $removerEmployeeId,
                $orderId,
                $businessUnitId,
            ]);
            if ($updStmt->rowCount() !== 1) {
                throw new RuntimeException(
                    "Voided Order #ORD-{$orderId} could not be removed from the interface (possibly already removed).",
                    self::ERR_CONFLICT
                );
            }

            // Never physically delete customer_order, delivery_attempt, payment, or audit records.
            // Never dispatch customer notifications on interface removal.
            Audit::record(
                $this->db,
                'delivery.void_removed_from_ui',
                "Removed voided delivery order #ORD-{$orderId} from management interface (soft-hidden; database order, attempt history, and payment records preserved).",
                $businessUnitId,
                $actorUserId,
                $removerEmployeeId,
                'status:void; void_removed_at:null',
                "status:void; void_removed_at:{$nowUtc}",
                'customer_order',
                $orderId
            );

            $this->db->commit();

            return [
                'order_id' => $orderId,
                'order_status' => 'void',
                'void_removed_at' => $nowUtc,
                'void_removed_by_user_id' => $actorUserId,
                'void_removed_by_employee_id' => $removerEmployeeId,
            ];
        } catch (Throwable $e) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $e;
        }
    }

    /**
     * Check whether a user currently holds an active BUSINESS_MANAGER role for `$businessUnitId`.
     */
    public function userHasBusinessManagerRole(int $userId, int $businessUnitId): bool
    {
        if ($userId <= 0 || $businessUnitId <= 0) {
            return false;
        }
        if ($this->isActiveSuperAdmin($userId)) {
            return true;
        }
        $stmt = $this->db->prepare(
            "SELECT e.employee_id
             FROM user_account ua
             JOIN employee e ON e.user_account_id = ua.user_account_id
                              AND e.employee_status = 'active'
             JOIN account_role ar ON ar.user_account_id = ua.user_account_id
                                  AND ar.business_unit_id = ?
             JOIN role r ON r.role_id = ar.role_id
                         AND r.role_name = 'BUSINESS_MANAGER'
             JOIN business_unit bu ON bu.business_unit_id = ar.business_unit_id
                                   AND bu.business_unit_status = 'active'
             WHERE ua.user_account_id = ?
               AND ua.account_status = 'active'
               AND (e.business_unit_id IS NULL OR e.business_unit_id = ?)
             LIMIT 1"
        );
        $stmt->execute([$businessUnitId, $userId, $businessUnitId]);
        return $stmt->fetchColumn() !== false;
    }

    /**
     * Batch-fetch persistent delivery attempt histories for a list of order IDs (avoids N+1 queries).
     *
     * @param array<int,int|string> $orderIds
     * @return array<int,list<array<string,mixed>>>
     */
    public function fetchAttemptsByOrderIds(array $orderIds, ?int $businessUnitId = null): array
    {
        $cleanIds = [];
        foreach ($orderIds as $id) {
            $intId = (int)$id;
            if ($intId > 0) {
                $cleanIds[$intId] = $intId;
            }
        }
        if ($cleanIds === []) {
            return [];
        }

        $idList = array_values($cleanIds);
        $placeholders = implode(',', array_fill(0, count($idList), '?'));
        $unitWhere = $businessUnitId !== null ? 'da.business_unit_id = ? AND ' : '';
        $sql = "SELECT da.attempt_id, da.order_id, da.business_unit_id, da.attempt_number,
                       da.courier_employee_id, da.dispatched_by_user_id, da.dispatched_at,
                       da.outcome, da.failure_reason, da.failed_at, da.completed_at,
                       da.confirmed_items_match, da.confirmed_quantities_match, da.confirmed_no_damage,
                       da.confirmed_by_employee_id, da.confirmed_at,
                       COALESCE(CONCAT(ce.first_name, ' ', ce.last_name), CONCAT('Employee #', da.courier_employee_id)) AS courier_name,
                       CASE WHEN da.confirmed_by_employee_id IS NOT NULL
                            THEN COALESCE(CONCAT(cfe.first_name, ' ', cfe.last_name), CONCAT('Employee #', da.confirmed_by_employee_id))
                            ELSE NULL END AS confirmed_by_name
                FROM delivery_attempt da
                LEFT JOIN employee ce ON ce.employee_id = da.courier_employee_id
                LEFT JOIN employee cfe ON cfe.employee_id = da.confirmed_by_employee_id
                WHERE {$unitWhere}da.order_id IN ({$placeholders})
                ORDER BY da.order_id ASC, da.attempt_number ASC";

        $stmt = $this->db->prepare($sql);
        $params = $businessUnitId !== null ? array_merge([$businessUnitId], $idList) : $idList;
        $stmt->execute($params);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $grouped = [];
        foreach ($idList as $id) {
            $grouped[$id] = [];
        }
        foreach ($rows as $row) {
            $oid = (int)$row['order_id'];
            $grouped[$oid][] = $row;
        }
        return $grouped;
    }

    /**
     * Derive display & retry-eligibility metadata from an order row and its ordered attempt history.
     *
     * @param array<string,mixed> $order
     * @param list<array<string,mixed>> $attempts
     * @return array<string,mixed>
     */
    public static function summarizeAttemptState(
        array $order,
        array $attempts,
        ?DateTimeImmutable $now = null
    ): array {
        $todayManila = self::philippineTodayDate($now);
        $status = (string)($order['order_status'] ?? '');
        $rescheduledDate = trim((string)($order['rescheduled_date'] ?? ''));

        $maxAttempt = 0;
        $activeAttemptNumber = null;
        foreach ($attempts as $att) {
            $num = (int)($att['attempt_number'] ?? 0);
            if ($num > $maxAttempt) {
                $maxAttempt = $num;
            }
            if ((string)($att['outcome'] ?? '') === 'in_progress') {
                $activeAttemptNumber = $num;
            }
        }

        if ($status === 'delivery_failed' && $maxAttempt === 0) {
            $maxAttempt = 1;
        }

        $nextAttempt = $maxAttempt < self::MAX_ATTEMPTS ? $maxAttempt + 1 : null;
        $remaining = max(0, self::MAX_ATTEMPTS - $maxAttempt);
        $awaitingReschedule = false;
        $rescheduledFuture = false;
        $canRetryNow = (
            $status === 'delivery_failed'
            && $activeAttemptNumber === null
            && $maxAttempt >= 1
            && $maxAttempt < self::MAX_ATTEMPTS
        );

        return [
            'delivery_attempts' => $attempts,
            'attempt_count' => $maxAttempt,
            'max_attempts' => self::MAX_ATTEMPTS,
            'active_attempt_number' => $activeAttemptNumber,
            'display_attempt_number' => $activeAttemptNumber ?? $maxAttempt,
            'next_attempt_number' => $nextAttempt,
            'remaining_attempts' => $remaining,
            'is_final_attempt_active' => ($activeAttemptNumber === self::MAX_ATTEMPTS),
            'is_next_attempt_final' => ($nextAttempt === self::MAX_ATTEMPTS),
            'awaiting_reschedule' => $awaitingReschedule,
            'rescheduled_future' => $rescheduledFuture,
            'can_retry_now' => $canRetryNow,
        ];
    }

    /**
     * Lock a single `customer_order` row strictly scoped to `$businessUnitId`.
     *
     * @return array<string,mixed>
     */
    private function lockOrderForUpdate(int $orderId, int $businessUnitId): array
    {
        $stmt = $this->db->prepare(
            "SELECT order_id, customer_id, business_unit_id, fulfillment_method, order_status,
                    delivery_employee_id, delivery_failure_reason, delivery_failed_at,
                    rescheduled_date, voided_at, void_removed_at
             FROM customer_order
             WHERE order_id = ? AND business_unit_id = ?
             FOR UPDATE"
        );
        $stmt->execute([$orderId, $businessUnitId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$row) {
            throw new RuntimeException(
                "Order #ORD-{$orderId} was not found for business unit #{$businessUnitId}.",
                self::ERR_NOT_FOUND
            );
        }

        return $row;
    }

    /**
     * Verify that `$actorUserId` / `$courierEmployeeId` represents an active employee assigned
     * the `DELIVERY_PERSONNEL` role in the target active business unit.
     *
     * Attendance boundary note:
     *   This method intentionally checks only account/employee/unit/role authorization.
     *   It does NOT assume that login or active employment equals confirmed attendance.
     *   A future attendance verification check may be added here without changing attempt schema
     *   or order status transitions.
     */
    private function isActiveSuperAdmin(int $actorUserId): bool
    {
        if ($actorUserId <= 0) {
            return false;
        }
        $stmt = $this->db->prepare(
            "SELECT 1
             FROM user_account
             WHERE user_account_id = ?
               AND account_status = 'active'
               AND is_super_admin = 1
             LIMIT 1"
        );
        $stmt->execute([$actorUserId]);
        return $stmt->fetchColumn() !== false;
    }

    private function assertEligibleCourierEmployeeInTransaction(
        int $courierEmployeeId,
        int $actorUserId,
        int $businessUnitId
    ): void {
        if ($actorUserId <= 0 || $businessUnitId <= 0) {
            throw new RuntimeException(
                'Operational courier actions require an active Pet Store Delivery Personnel role assignment.',
                self::ERR_FORBIDDEN
            );
        }

        if ($this->isActiveSuperAdmin($actorUserId)) {
            return;
        }

        if ($courierEmployeeId <= 0) {
            throw new RuntimeException(
                'Operational courier actions require an active Pet Store Delivery Personnel role assignment.',
                self::ERR_FORBIDDEN
            );
        }

        $stmt = $this->db->prepare(
            "SELECT e.employee_id
             FROM user_account ua
             JOIN employee e ON e.user_account_id = ua.user_account_id
                              AND e.employee_id = ?
                              AND e.employee_status = 'active'
             JOIN account_role ar ON ar.user_account_id = ua.user_account_id
             JOIN role r ON r.role_id = ar.role_id
                         AND r.role_name = 'DELIVERY_PERSONNEL'
             LEFT JOIN business_unit bu ON bu.business_unit_id = ar.business_unit_id
             WHERE ua.user_account_id = ?
               AND ua.account_status = 'active'
               AND (ar.business_unit_id IS NULL OR bu.business_unit_status = 'active')
             LIMIT 1"
        );
        $stmt->execute([$courierEmployeeId, $actorUserId]);
        if ($stmt->fetchColumn() === false) {
            throw new RuntimeException(
                'Operational courier actions require an active Delivery Personnel role assignment.',
                self::ERR_FORBIDDEN
            );
        }
    }

    /**
     * Verify server-side that `$actorUserId` is an active BUSINESS_MANAGER for `$businessUnitId`
     * (or an active Super Administrator).
     *
     * @return int Removing employee_id of the authorized Business Manager.
     */
    private function assertAuthorizedVoidRemoverInTransaction(
        int $actorUserId,
        int $businessUnitId
    ): int {
        if ($actorUserId <= 0 || $businessUnitId <= 0) {
            throw new RuntimeException(
                'Only an authorized Business Manager may remove a voided order from the interface.',
                self::ERR_FORBIDDEN
            );
        }

        if ($this->isActiveSuperAdmin($actorUserId)) {
            $saEmp = $this->db->prepare(
                "SELECT e.employee_id
                 FROM employee e
                 WHERE e.user_account_id = ? AND e.employee_status = 'active'
                 ORDER BY (e.business_unit_id = ?) DESC, e.employee_id ASC
                 LIMIT 1"
            );
            $saEmp->execute([$actorUserId, $businessUnitId]);
            return (int)($saEmp->fetchColumn() ?: 0);
        }

        $stmt = $this->db->prepare(
            "SELECT e.employee_id
             FROM user_account ua
             JOIN employee e ON e.user_account_id = ua.user_account_id
                              AND e.employee_status = 'active'
             JOIN account_role ar ON ar.user_account_id = ua.user_account_id
                                  AND ar.business_unit_id = ?
             JOIN role r ON r.role_id = ar.role_id
                         AND r.role_name = 'BUSINESS_MANAGER'
             JOIN business_unit bu ON bu.business_unit_id = ar.business_unit_id
                                   AND bu.business_unit_status = 'active'
             WHERE ua.user_account_id = ?
               AND ua.account_status = 'active'
               AND (e.business_unit_id IS NULL OR e.business_unit_id = ?)
             LIMIT 1"
        );
        $stmt->execute([$businessUnitId, $actorUserId, $businessUnitId]);
        $empId = $stmt->fetchColumn();
        if ($empId !== false && (int)$empId > 0) {
            return (int)$empId;
        }

        throw new RuntimeException(
            'Only an authorized Business Manager for this business unit may remove a voided order from the interface.',
            self::ERR_FORBIDDEN
        );
    }

    private function assertTopLevelTransaction(string $operation): void
    {
        if ($this->db->inTransaction()) {
            throw new RuntimeException(
                "{$operation} must start its own top-level transaction.",
                self::ERR_CONFLICT
            );
        }
    }

    private static function isDuplicateKeyException(PDOException $e): bool
    {
        $sqlState = (string)($e->errorInfo[0] ?? $e->getCode());
        $driverCode = (int)($e->errorInfo[1] ?? 0);
        return $sqlState === '23000' && ($driverCode === 1062 || $driverCode === 0);
    }
}
