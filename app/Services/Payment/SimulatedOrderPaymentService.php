<?php
declare(strict_types=1);

namespace App\Services\Payment;

use App\Models\Audit;
use App\Models\Units;
use App\Services\CheckoutHoldService;
use PDO;
use RuntimeException;
use Throwable;

/**
 * Coordinates simulated Pet Store online payment session inspection, explicit customer completion,
 * and cancellation against Migration 031's online_payment_session table and CheckoutHoldService.
 *
 * Security & concurrency guarantees:
 *  - Customer-facing tokens are hashed with SHA-256 before lookup (raw tokens are never stored in DB).
 *  - Every read/write enforces customer ownership, target consistency, amount parity, per-unit wallet
 *    availability, and UTC server-side expiration.
 *  - Explicit completion claims the session atomically under FOR UPDATE before delegating to
 *    CheckoutHoldService::handleVerifiedPaymentCapture() so duplicate/concurrent requests cannot
 *    double-capture.
 */
final class SimulatedOrderPaymentService
{
    private UnitPaymentConfigService $configService;
    private CheckoutHoldService $checkoutHoldService;

    public function __construct(
        private PDO $db,
        ?UnitPaymentConfigService $configService = null,
        ?CheckoutHoldService $checkoutHoldService = null
    ) {
        $this->configService = $configService ?? new UnitPaymentConfigService($this->db);
        $this->checkoutHoldService = $checkoutHoldService ?? new CheckoutHoldService($this->db);
    }

    public static function isValidRawToken(string $rawToken): bool
    {
        return preg_match('/^[a-f0-9]{64}$/', $rawToken) === 1;
    }

    public static function hashToken(string $rawToken): string
    {
        return hash('sha256', $rawToken);
    }

    public static function formatMethodLabel(?string $paymentMethod, ?string $providerName = null): string
    {
        $method = strtolower(trim((string)$paymentMethod));
        $provider = strtolower(trim((string)$providerName));

        if ($provider === 'simulated_gcash' || ($method === 'gcash' && str_starts_with($provider, 'simulated_'))) {
            return 'GCash (Simulated)';
        }
        if ($provider === 'simulated_maya' || ($method === 'maya' && str_starts_with($provider, 'simulated_'))) {
            return 'Maya (Simulated)';
        }
        if ($method === 'gcash') {
            return 'GCash';
        }
        if ($method === 'maya') {
            return 'Maya';
        }
        if ($method === 'cod') {
            return 'COD';
        }
        return $method !== '' ? strtoupper($method) : 'Pending';
    }

    /**
     * Load and validate a simulated payment session for display on the customer simulation page.
     * Never completes or captures payment on GET.
     *
     * @return array<string, mixed>
     */
    public function loadSessionForCustomer(string $rawToken, int $customerId): array
    {
        if (!self::isValidRawToken($rawToken)) {
            return [
                'ok' => false,
                'status' => 404,
                'state' => 'invalid',
                'error' => 'This simulated payment session link is invalid or could not be found.',
            ];
        }

        $tokenHash = self::hashToken($rawToken);
        $row = $this->fetchSessionJoined($tokenHash);
        if ($row === null) {
            return [
                'ok' => false,
                'status' => 404,
                'state' => 'invalid',
                'error' => 'This simulated payment session link is invalid or could not be found.',
            ];
        }

        if ((int)$row['customer_id'] !== $customerId || (int)($row['attempt_customer_id'] ?? 0) !== $customerId) {
            return [
                'ok' => false,
                'status' => 403,
                'state' => 'forbidden',
                'error' => 'You do not have permission to view this payment session.',
            ];
        }

        if (
            (string)$row['target_type'] !== 'order_attempt'
            || (int)($row['attempt_id'] ?? 0) <= 0
            || (int)$row['business_unit_id'] !== (int)($row['attempt_business_unit_id'] ?? 0)
            || (int)$row['business_unit_id'] !== Units::petStoreId()
        ) {
            return [
                'ok' => false,
                'status' => 422,
                'state' => 'failed',
                'error' => 'This payment session does not match a valid Pet Store checkout attempt.',
            ];
        }

        $expectedAmount = round((float)$row['expected_amount'], 2);
        $sessionAmount = round((float)$row['amount'], 2);
        if (abs($expectedAmount - $sessionAmount) >= 0.01) {
            return [
                'ok' => false,
                'status' => 422,
                'state' => 'failed',
                'session' => $this->presentSession($row, []),
                'error' => 'The checkout amount no longer matches this payment session. Please start a new checkout.',
            ];
        }

        $items = $this->loadSessionHoldItems((int)($row['hold_id'] ?? 0));
        $sessionStatus = (string)$row['session_status'];
        $attemptStatus = (string)$row['attempt_status'];
        $holdStatus = (string)($row['hold_status'] ?? '');
        $orderId = $row['order_id'] !== null ? (int)$row['order_id'] : null;

        if ($sessionStatus === 'completed' || ($attemptStatus === 'completed' && $orderId !== null)) {
            return [
                'ok' => true,
                'status' => 200,
                'state' => 'completed',
                'order_id' => $orderId,
                'session' => $this->presentSession($row, $items),
            ];
        }

        if ($attemptStatus === 'reconciliation_required') {
            return [
                'ok' => true,
                'status' => 200,
                'state' => 'reconciliation_required',
                'session' => $this->presentSession($row, $items),
            ];
        }

        if ($sessionStatus === 'cancelled' || $holdStatus === 'released') {
            return [
                'ok' => true,
                'status' => 200,
                'state' => 'cancelled',
                'session' => $this->presentSession($row, $items),
            ];
        }

        if ($sessionStatus === 'failed' || $attemptStatus === 'failed') {
            return [
                'ok' => true,
                'status' => 200,
                'state' => 'failed',
                'session' => $this->presentSession($row, $items),
            ];
        }

        $isExpired = !empty($row['is_session_expired'])
            || !empty($row['is_hold_expired'])
            || $sessionStatus === 'expired'
            || $holdStatus === 'expired'
            || $attemptStatus === 'expired';

        if ($isExpired) {
            $this->markExpiredIfPending((int)$row['session_id']);
            $row['session_status'] = 'expired';
            return [
                'ok' => true,
                'status' => 200,
                'state' => 'expired',
                'session' => $this->presentSession($row, $items),
            ];
        }

        $wallet = (string)$row['payment_method'];
        if (!$this->configService->isWalletEnabled((int)$row['business_unit_id'], $wallet)) {
            return [
                'ok' => true,
                'status' => 200,
                'state' => 'disabled',
                'session' => $this->presentSession($row, $items),
                'error' => self::formatMethodLabel($wallet, (string)$row['provider_name']) . ' is currently disabled for this shop.',
            ];
        }

        // Record first page load timestamp (read-only telemetry; never marks session paid)
        if ($row['page_loaded_at'] === null) {
            $this->db->prepare(
                "UPDATE online_payment_session
                 SET page_loaded_at = COALESCE(page_loaded_at, UTC_TIMESTAMP()), updated_at = UTC_TIMESTAMP()
                 WHERE session_id = ? AND session_status = 'pending'"
            )->execute([(int)$row['session_id']]);
        }

        return [
            'ok' => true,
            'status' => 200,
            'state' => 'pending',
            'session' => $this->presentSession($row, $items),
        ];
    }

    /**
     * Explicitly complete a pending simulated payment session after customer confirmation.
     *
     * Atomically claims the session under FOR UPDATE, then delegates verified capture to
     * CheckoutHoldService::handleVerifiedPaymentCapture() so existing hold conversion, FEFO stock
     * reservation, cart clearing, and payment uniqueness protections apply uniformly.
     *
     * @return array<string, mixed>
     */
    public function completeSessionByCustomer(string $rawToken, int $customerId, int $actorUserId): array
    {
        if (!self::isValidRawToken($rawToken)) {
            return [
                'ok' => false,
                'status' => 404,
                'state' => 'invalid',
                'error' => 'This simulated payment session could not be found.',
            ];
        }

        $tokenHash = self::hashToken($rawToken);
        $claim = $this->claimPendingSessionAtomically($tokenHash, $customerId);
        if (!$claim['claimed']) {
            return $claim['response'];
        }

        $sessionId = (int)$claim['session_id'];
        $attemptId = (int)$claim['attempt_id'];
        $attemptToken = (string)$claim['attempt_token'];
        $businessUnitId = (int)$claim['business_unit_id'];
        $wallet = (string)$claim['payment_method'];
        $providerName = (string)$claim['provider_name'];
        $providerSessionId = (string)$claim['provider_session_id'];
        $providerPaymentId = (string)$claim['provider_payment_id'];
        $amount = (float)$claim['amount'];
        $providerEventId = 'SIMEVT-' . bin2hex(random_bytes(12));

        try {
            $capture = $this->checkoutHoldService->handleVerifiedPaymentCapture([
                'attempt_id' => $attemptId,
                'attempt_token' => $attemptToken,
                'provider_name' => $providerName,
                'provider_event_id' => $providerEventId,
                'provider_session_id' => $providerSessionId,
                'provider_payment_id' => $providerPaymentId,
                'captured_amount' => $amount,
                'payment_method' => $wallet,
                'raw_payload' => json_encode([
                    'simulated' => true,
                    'session_id' => $sessionId,
                    'attempt_id' => $attemptId,
                    'provider_name' => $providerName,
                    'provider_payment_id' => $providerPaymentId,
                    'payment_method' => $wallet,
                    'amount' => $amount,
                ], JSON_THROW_ON_ERROR),
            ]);
        } catch (Throwable $e) {
            // Capture transaction failed/rolled back: mark claimed session failed (consumed_at=NULL)
            // so the failed session cannot be replayed and no order is falsely claimed as paid.
            $this->markClaimedSessionFailedSafely($sessionId, $providerPaymentId);
            return [
                'ok' => false,
                'status' => 500,
                'state' => 'failed',
                'error' => 'We could not complete your simulated payment right now. No order was confirmed.',
            ];
        }

        $captureStatus = (string)($capture['status'] ?? '');
        $orderId = isset($capture['order_id']) && $capture['order_id'] !== null ? (int)$capture['order_id'] : null;

        if ($captureStatus === 'reconciliation_required') {
            return [
                'ok' => false,
                'status' => 409,
                'state' => 'reconciliation_required',
                'attempt_id' => $attemptId,
                'error' => 'Your checkout hold expired before stock could be confirmed. The attempt has been flagged for reconciliation.',
            ];
        }

        if ($orderId !== null && $orderId > 0) {
            Audit::record(
                $this->db,
                'payment.simulated_completed',
                sprintf(
                    'Completed simulated %s payment (%s) for Order #%d.',
                    UnitPaymentConfigService::labelForWallet($wallet),
                    $providerPaymentId,
                    $orderId
                ),
                $businessUnitId,
                $actorUserId > 0 ? $actorUserId : null,
                null,
                'session_status:pending',
                "session_status:completed; order_id:{$orderId}; provider:{$providerName}",
                'customer_order',
                $orderId
            );

            return [
                'ok' => true,
                'status' => 200,
                'state' => 'completed',
                'order_id' => $orderId,
                'attempt_id' => $attemptId,
                'payment_method' => $wallet,
                'provider_name' => $providerName,
                'provider_payment_id' => $providerPaymentId,
            ];
        }

        return [
            'ok' => false,
            'status' => 409,
            'state' => 'failed',
            'attempt_id' => $attemptId,
            'error' => 'This simulated payment session could not be finalized.',
        ];
    }

    /**
     * Explicitly cancel a pending simulated payment session and release its temporary checkout hold.
     *
     * @return array<string, mixed>
     */
    public function cancelSessionByCustomer(string $rawToken, int $customerId, int $actorUserId): array
    {
        if (!self::isValidRawToken($rawToken)) {
            return [
                'ok' => false,
                'status' => 404,
                'state' => 'invalid',
                'error' => 'This simulated payment session could not be found.',
            ];
        }

        $tokenHash = self::hashToken($rawToken);
        $attemptId = 0;
        $businessUnitId = Units::petStoreId();
        $cancelledSession = false;

        $this->db->beginTransaction();
        try {
            $lockStmt = $this->db->prepare(
                "SELECT ops.session_id, ops.customer_id, ops.attempt_id, ops.business_unit_id,
                        ops.session_status, ops.target_type,
                        ca.customer_id AS attempt_customer_id, ca.order_id, ca.attempt_status
                 FROM online_payment_session ops
                 LEFT JOIN checkout_attempt ca ON ca.attempt_id = ops.attempt_id
                 WHERE ops.session_token = ?
                 LIMIT 1
                 FOR UPDATE"
            );
            $lockStmt->execute([$tokenHash]);
            $row = $lockStmt->fetch(PDO::FETCH_ASSOC);

            if (!is_array($row)) {
                $this->db->commit();
                return [
                    'ok' => false,
                    'status' => 404,
                    'state' => 'invalid',
                    'error' => 'This simulated payment session could not be found.',
                ];
            }

            if ((int)$row['customer_id'] !== $customerId || (int)($row['attempt_customer_id'] ?? 0) !== $customerId) {
                $this->db->commit();
                return [
                    'ok' => false,
                    'status' => 403,
                    'state' => 'forbidden',
                    'error' => 'You do not have permission to cancel this payment session.',
                ];
            }

            $attemptId = (int)($row['attempt_id'] ?? 0);
            $businessUnitId = (int)$row['business_unit_id'];

            if ((string)$row['session_status'] === 'completed' || $row['order_id'] !== null) {
                $this->db->commit();
                return [
                    'ok' => false,
                    'status' => 409,
                    'state' => 'completed',
                    'order_id' => $row['order_id'] !== null ? (int)$row['order_id'] : null,
                    'business_unit_id' => $businessUnitId,
                    'error' => 'This simulated payment has already been completed and cannot be cancelled here.',
                ];
            }

            if ((string)$row['session_status'] === 'pending') {
                $upd = $this->db->prepare(
                    "UPDATE online_payment_session
                     SET session_status = 'cancelled', updated_at = UTC_TIMESTAMP()
                     WHERE session_id = ? AND session_status = 'pending'"
                );
                $upd->execute([(int)$row['session_id']]);
                $cancelledSession = $upd->rowCount() > 0;
            }

            $this->db->commit();
        } catch (Throwable $e) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            return [
                'ok' => false,
                'status' => 500,
                'state' => 'failed',
                'business_unit_id' => $businessUnitId,
                'error' => 'Could not cancel this simulated payment session right now.',
            ];
        }

        $holdReleased = false;
        if ($attemptId > 0) {
            try {
                $cancelRes = $this->checkoutHoldService->cancelActiveHoldByCustomer(
                    $attemptId,
                    $customerId,
                    $actorUserId,
                    'customer_cancelled_simulated_payment'
                );
                $holdReleased = !empty($cancelRes['released']);
                $businessUnitId = (int)($cancelRes['business_unit_id'] ?? $businessUnitId);
            } catch (RuntimeException $e) {
                // Hold may already be released or expired; session is already marked cancelled.
            }
        }

        return [
            'ok' => true,
            'status' => 200,
            'state' => 'cancelled',
            'cancelled' => $cancelledSession || $holdReleased,
            'business_unit_id' => $businessUnitId,
            'attempt_id' => $attemptId,
        ];
    }

    /**
     * Lock and validate the session under FOR UPDATE, then atomically transition pending -> completed
     * with a freshly generated provider_payment_id so concurrent requests cannot double-claim.
     *
     * @return array<string, mixed>
     */
    private function claimPendingSessionAtomically(string $tokenHash, int $customerId): array
    {
        $this->db->beginTransaction();
        try {
            $stmt = $this->db->prepare(
                "SELECT ops.session_id, ops.target_type, ops.attempt_id, ops.business_unit_id,
                        ops.customer_id, ops.payment_method, ops.provider_name,
                        ops.provider_session_id, ops.provider_payment_id, ops.amount,
                        ops.session_status, ops.consumed_at, ops.expires_at,
                        (ops.expires_at <= UTC_TIMESTAMP()) AS is_session_expired,
                        ca.attempt_token, ca.customer_id AS attempt_customer_id,
                        ca.business_unit_id AS attempt_business_unit_id,
                        ca.expected_amount, ca.attempt_status, ca.order_id,
                        ih.hold_id, ih.hold_status, ih.expires_at AS hold_expires_at,
                        (ih.expires_at <= UTC_TIMESTAMP()) AS is_hold_expired
                 FROM online_payment_session ops
                 LEFT JOIN checkout_attempt ca ON ca.attempt_id = ops.attempt_id
                 LEFT JOIN inventory_hold ih ON ih.attempt_id = ops.attempt_id
                 WHERE ops.session_token = ?
                 LIMIT 1
                 FOR UPDATE"
            );
            $stmt->execute([$tokenHash]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);

            if (!is_array($row)) {
                $this->db->commit();
                return [
                    'claimed' => false,
                    'response' => [
                        'ok' => false,
                        'status' => 404,
                        'state' => 'invalid',
                        'error' => 'This simulated payment session could not be found.',
                    ],
                ];
            }

            if ((int)$row['customer_id'] !== $customerId || (int)($row['attempt_customer_id'] ?? 0) !== $customerId) {
                $this->db->commit();
                return [
                    'claimed' => false,
                    'response' => [
                        'ok' => false,
                        'status' => 403,
                        'state' => 'forbidden',
                        'error' => 'You do not have permission to complete this payment session.',
                    ],
                ];
            }

            $attemptId = (int)($row['attempt_id'] ?? 0);
            $businessUnitId = (int)$row['business_unit_id'];
            if (
                (string)$row['target_type'] !== 'order_attempt'
                || $attemptId <= 0
                || $businessUnitId !== (int)($row['attempt_business_unit_id'] ?? 0)
                || $businessUnitId !== Units::petStoreId()
            ) {
                $this->db->commit();
                return [
                    'claimed' => false,
                    'response' => [
                        'ok' => false,
                        'status' => 422,
                        'state' => 'failed',
                        'error' => 'This payment session does not match a valid Pet Store checkout attempt.',
                    ],
                ];
            }

            $sessionStatus = (string)$row['session_status'];
            $attemptStatus = (string)($row['attempt_status'] ?? '');
            $holdStatus = (string)($row['hold_status'] ?? '');
            $existingOrderId = $row['order_id'] !== null ? (int)$row['order_id'] : null;

            // Check for already-completed session, attempt, or payment record (idempotent duplicate protection)
            $existingPayStmt = $this->db->prepare(
                "SELECT payment_id, order_id
                 FROM payment
                 WHERE attempt_id = ? AND payment_type = 'payment' AND payment_status = 'completed'
                 LIMIT 1"
            );
            $existingPayStmt->execute([$attemptId]);
            $existingPayment = $existingPayStmt->fetch(PDO::FETCH_ASSOC);

            if (
                $sessionStatus === 'completed'
                || $row['consumed_at'] !== null
                || ($attemptStatus === 'completed' && $existingOrderId !== null)
                || is_array($existingPayment)
            ) {
                $resolvedOrderId = $existingOrderId
                    ?? (is_array($existingPayment) && $existingPayment['order_id'] !== null ? (int)$existingPayment['order_id'] : null);
                $this->db->commit();
                return [
                    'claimed' => false,
                    'response' => [
                        'ok' => false,
                        'status' => 409,
                        'state' => 'already_completed',
                        'order_id' => $resolvedOrderId,
                        'error' => 'This simulated payment has already been completed.',
                    ],
                ];
            }

            if ($sessionStatus === 'cancelled' || $holdStatus === 'released') {
                $this->db->commit();
                return [
                    'claimed' => false,
                    'response' => [
                        'ok' => false,
                        'status' => 409,
                        'state' => 'cancelled',
                        'error' => 'This simulated payment session was cancelled and can no longer be completed.',
                    ],
                ];
            }

            if ($sessionStatus === 'failed' || $attemptStatus === 'failed') {
                $this->db->commit();
                return [
                    'claimed' => false,
                    'response' => [
                        'ok' => false,
                        'status' => 409,
                        'state' => 'failed',
                        'error' => 'This simulated payment session is no longer active. Please start a new checkout.',
                    ],
                ];
            }

            if (
                $sessionStatus === 'expired'
                || !empty($row['is_session_expired'])
                || $holdStatus === 'expired'
                || !empty($row['is_hold_expired'])
                || $attemptStatus === 'expired'
            ) {
                if ($sessionStatus === 'pending') {
                    $this->db->prepare(
                        "UPDATE online_payment_session
                         SET session_status = 'expired', updated_at = UTC_TIMESTAMP()
                         WHERE session_id = ? AND session_status = 'pending'"
                    )->execute([(int)$row['session_id']]);
                }
                $this->db->commit();
                return [
                    'claimed' => false,
                    'response' => [
                        'ok' => false,
                        'status' => 410,
                        'state' => 'expired',
                        'error' => 'This simulated payment session has expired. Please start a new checkout.',
                    ],
                ];
            }

            if ($sessionStatus !== 'pending' || $attemptStatus !== 'awaiting_payment' || $holdStatus !== 'active') {
                $this->db->commit();
                return [
                    'claimed' => false,
                    'response' => [
                        'ok' => false,
                        'status' => 409,
                        'state' => 'failed',
                        'error' => 'This checkout hold is no longer awaiting payment.',
                    ],
                ];
            }

            $expectedAmount = round((float)$row['expected_amount'], 2);
            $sessionAmount = round((float)$row['amount'], 2);
            if ($sessionAmount <= 0.0 || abs($expectedAmount - $sessionAmount) >= 0.01) {
                $this->db->commit();
                return [
                    'claimed' => false,
                    'response' => [
                        'ok' => false,
                        'status' => 422,
                        'state' => 'failed',
                        'error' => 'The payment amount does not match the checkout total. Please start a new checkout.',
                    ],
                ];
            }

            $wallet = (string)$row['payment_method'];
            $expectedProvider = UnitPaymentConfigService::isSupportedWallet($wallet)
                ? UnitPaymentConfigService::simulatedProviderForWallet($wallet)
                : '';
            if (
                $expectedProvider === ''
                || (string)$row['provider_name'] !== $expectedProvider
                || !$this->configService->isWalletEnabled($businessUnitId, $wallet)
            ) {
                $this->db->commit();
                return [
                    'claimed' => false,
                    'response' => [
                        'ok' => false,
                        'status' => 422,
                        'state' => 'disabled',
                        'error' => self::formatMethodLabel($wallet, (string)$row['provider_name']) . ' is currently disabled for this shop.',
                    ],
                ];
            }

            $providerPaymentId = 'SIM-' . strtoupper($wallet) . '-' . bin2hex(random_bytes(12));
            $claimStmt = $this->db->prepare(
                "UPDATE online_payment_session
                 SET session_status = 'completed',
                     provider_payment_id = ?,
                     consumed_at = UTC_TIMESTAMP(),
                     updated_at = UTC_TIMESTAMP()
                 WHERE session_id = ?
                   AND session_status = 'pending'
                   AND consumed_at IS NULL"
            );
            $claimStmt->execute([$providerPaymentId, (int)$row['session_id']]);
            if ($claimStmt->rowCount() !== 1) {
                $this->db->rollBack();
                return [
                    'claimed' => false,
                    'response' => [
                        'ok' => false,
                        'status' => 409,
                        'state' => 'already_completed',
                        'error' => 'This simulated payment session has already been processed.',
                    ],
                ];
            }

            $this->db->commit();

            return [
                'claimed' => true,
                'session_id' => (int)$row['session_id'],
                'attempt_id' => $attemptId,
                'attempt_token' => (string)$row['attempt_token'],
                'business_unit_id' => $businessUnitId,
                'payment_method' => $wallet,
                'provider_name' => (string)$row['provider_name'],
                'provider_session_id' => (string)$row['provider_session_id'],
                'provider_payment_id' => $providerPaymentId,
                'amount' => $sessionAmount,
            ];
        } catch (Throwable $e) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            return [
                'claimed' => false,
                'response' => [
                    'ok' => false,
                    'status' => 500,
                    'state' => 'failed',
                    'error' => 'We could not validate your simulated payment session right now.',
                ],
            ];
        }
    }

    private function markClaimedSessionFailedSafely(int $sessionId, string $providerPaymentId): void
    {
        try {
            $this->db->prepare(
                "UPDATE online_payment_session
                 SET session_status = 'failed', consumed_at = NULL, updated_at = UTC_TIMESTAMP()
                 WHERE session_id = ? AND provider_payment_id = ? AND session_status = 'completed'"
            )->execute([$sessionId, $providerPaymentId]);
        } catch (Throwable $ignored) {
            // Preserve original failure response without leaking internal errors.
        }
    }

    private function markExpiredIfPending(int $sessionId): void
    {
        try {
            $this->db->prepare(
                "UPDATE online_payment_session
                 SET session_status = 'expired', updated_at = UTC_TIMESTAMP()
                 WHERE session_id = ? AND session_status = 'pending'"
            )->execute([$sessionId]);
        } catch (Throwable $ignored) {
            // Best-effort status normalization on GET.
        }
    }

    /**
     * @return array<string, mixed>|null
     */
    private function fetchSessionJoined(string $tokenHash): ?array
    {
        $stmt = $this->db->prepare(
            "SELECT ops.session_id, ops.target_type, ops.attempt_id, ops.business_unit_id,
                    ops.customer_id, ops.payment_method, ops.provider_name,
                    ops.provider_session_id, ops.provider_payment_id, ops.amount, ops.currency,
                    ops.session_status, ops.page_loaded_at, ops.expires_at, ops.consumed_at,
                    (ops.expires_at <= UTC_TIMESTAMP()) AS is_session_expired,
                    GREATEST(0, TIMESTAMPDIFF(SECOND, UTC_TIMESTAMP(), ops.expires_at)) AS seconds_remaining,
                    ca.attempt_token, ca.customer_id AS attempt_customer_id,
                    ca.business_unit_id AS attempt_business_unit_id,
                    ca.fulfillment_method, ca.subtotal_amount, ca.delivery_fee,
                    ca.expected_amount, ca.attempt_status, ca.order_id,
                    ih.hold_id, ih.hold_status, ih.expires_at AS hold_expires_at,
                    (ih.expires_at <= UTC_TIMESTAMP()) AS is_hold_expired,
                    bu.business_unit_name
             FROM online_payment_session ops
             LEFT JOIN checkout_attempt ca ON ca.attempt_id = ops.attempt_id
             LEFT JOIN inventory_hold ih ON ih.attempt_id = ops.attempt_id
             LEFT JOIN business_unit bu ON bu.business_unit_id = ops.business_unit_id
             WHERE ops.session_token = ?
             LIMIT 1"
        );
        $stmt->execute([$tokenHash]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return is_array($row) ? $row : null;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function loadSessionHoldItems(int $holdId): array
    {
        if ($holdId <= 0) {
            return [];
        }
        $stmt = $this->db->prepare(
            "SELECT ihi.quantity, ihi.unit_price, p.product_name
             FROM inventory_hold_item ihi
             JOIN business_product bp ON bp.business_product_id = ihi.business_product_id
             JOIN product p ON p.product_id = bp.product_id
             WHERE ihi.hold_id = ?
             ORDER BY ihi.hold_item_id ASC"
        );
        $stmt->execute([$holdId]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
    }

    /**
     * @param array<string, mixed> $row
     * @param array<int, array<string, mixed>> $items
     * @return array<string, mixed>
     */
    private function presentSession(array $row, array $items): array
    {
        $wallet = (string)$row['payment_method'];
        $provider = (string)$row['provider_name'];
        return [
            'session_id' => (int)$row['session_id'],
            'attempt_id' => (int)($row['attempt_id'] ?? 0),
            'attempt_reference' => substr((string)($row['attempt_token'] ?? ''), 0, 16),
            'business_unit_id' => (int)$row['business_unit_id'],
            'business_unit_name' => (string)($row['business_unit_name'] ?? Units::PET_STORE),
            'fulfillment_method' => (string)($row['fulfillment_method'] ?? 'pickup'),
            'payment_method' => $wallet,
            'provider_name' => $provider,
            'method_label' => self::formatMethodLabel($wallet, $provider),
            'provider_session_id' => (string)$row['provider_session_id'],
            'provider_payment_id' => $row['provider_payment_id'] !== null ? (string)$row['provider_payment_id'] : null,
            'subtotal_amount' => round((float)($row['subtotal_amount'] ?? $row['amount']), 2),
            'delivery_fee' => round((float)($row['delivery_fee'] ?? 0.0), 2),
            'amount' => round((float)$row['amount'], 2),
            'currency' => (string)($row['currency'] ?? 'PHP'),
            'session_status' => (string)$row['session_status'],
            'expires_at' => (string)$row['expires_at'],
            'seconds_remaining' => max(0, (int)($row['seconds_remaining'] ?? 0)),
            'order_id' => $row['order_id'] !== null ? (int)$row['order_id'] : null,
            'items' => $items,
        ];
    }
}
