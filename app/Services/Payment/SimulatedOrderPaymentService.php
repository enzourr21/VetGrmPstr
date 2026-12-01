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
 *  - Explicit completion executes inside CheckoutHoldService::handleVerifiedPaymentCapture()'s single
 *    atomic database transaction (canonical lock order: inventory -> batch -> attempt -> hold ->
 *    hold_item -> online_payment_session -> payment) so session_status = 'completed' and consumed_at
 *    are NEVER committed unless the order, reservations, and payment commit together.
 *  - Explicit cancellation delegates to CheckoutHoldService's single atomic release transaction so
 *    session_status and inventory_hold stay consistent and recoverable across interruptions.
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

        if (($sessionStatus === 'completed' && $orderId !== null) || ($attemptStatus === 'completed' && $orderId !== null)) {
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

        if ($sessionStatus === 'completed' && $orderId === null) {
            return [
                'ok' => false,
                'status' => 409,
                'state' => 'failed',
                'session' => $this->presentSession($row, $items),
                'error' => 'This payment session is in an incomplete state and no order was confirmed. Please start a new checkout.',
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
     * Runs session locking/validation, CheckoutHoldService::handleVerifiedPaymentCapture() (hold conversion,
     * FEFO stock reservation, order/payment creation, cart clearing), and final session_status='completed' /
     * consumed_at update inside ONE atomic database transaction. Any error or process crash before COMMIT
     * rolls back all changes cleanly so the session remains pending and safely retryable without duplicates.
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
        $preRow = $this->fetchSessionJoined($tokenHash);
        if ($preRow === null) {
            return [
                'ok' => false,
                'status' => 404,
                'state' => 'invalid',
                'error' => 'This simulated payment session could not be found.',
            ];
        }

        if ((int)$preRow['customer_id'] !== $customerId || (int)($preRow['attempt_customer_id'] ?? 0) !== $customerId) {
            return [
                'ok' => false,
                'status' => 403,
                'state' => 'forbidden',
                'error' => 'You do not have permission to complete this payment session.',
            ];
        }

        $attemptId = (int)($preRow['attempt_id'] ?? 0);
        $businessUnitId = (int)$preRow['business_unit_id'];
        if (
            (string)$preRow['target_type'] !== 'order_attempt'
            || $attemptId <= 0
            || $businessUnitId !== (int)($preRow['attempt_business_unit_id'] ?? 0)
            || $businessUnitId !== Units::petStoreId()
        ) {
            return [
                'ok' => false,
                'status' => 422,
                'state' => 'failed',
                'error' => 'This payment session does not match a valid Pet Store checkout attempt.',
            ];
        }

        $wallet = (string)$preRow['payment_method'];
        $providerName = trim((string)$preRow['provider_name']);
        if ($providerName === '') {
            return [
                'ok' => false,
                'status' => 422,
                'state' => 'disabled',
                'error' => self::formatMethodLabel($wallet, $providerName) . ' is currently disabled for this shop.',
            ];
        }

        $walletSlug = UnitPaymentConfigService::isSupportedWallet($wallet) ? strtoupper($wallet) : 'ONLINE';
        $providerPaymentId = 'SIM-' . $walletSlug . '-' . bin2hex(random_bytes(12));
        $providerEventId = 'SIMEVT-' . bin2hex(random_bytes(12));
        $amount = round((float)$preRow['amount'], 2);

        /** @var array<string, mixed>|null $validatedSession */
        $validatedSession = null;

        try {
            $capture = $this->checkoutHoldService->handleVerifiedPaymentCapture(
                [
                    'attempt_id' => $attemptId,
                    'attempt_token' => (string)($preRow['attempt_token'] ?? ''),
                    'provider_name' => $providerName,
                    'provider_event_id' => $providerEventId,
                    'provider_session_id' => (string)$preRow['provider_session_id'],
                    'provider_payment_id' => $providerPaymentId,
                    'captured_amount' => $amount,
                    'payment_method' => $wallet,
                    'raw_payload' => json_encode([
                        'simulated' => true,
                        'session_id' => (int)$preRow['session_id'],
                        'attempt_id' => $attemptId,
                        'provider_name' => $providerName,
                        'provider_payment_id' => $providerPaymentId,
                        'payment_method' => $wallet,
                        'amount' => $amount,
                    ], JSON_THROW_ON_ERROR),
                ],
                function (PDO $txDb, array $attempt, array $hold) use (
                    $tokenHash,
                    $customerId,
                    &$validatedSession
                ): array {
                    return $this->validateAndLockSessionInsideCaptureTx(
                        $txDb,
                        $tokenHash,
                        $customerId,
                        $attempt,
                        $hold,
                        $validatedSession
                    );
                },
                function (PDO $txDb, array $outcome) use (
                    $actorUserId,
                    $providerPaymentId,
                    &$validatedSession
                ): void {
                    $this->finalizeSessionInsideCaptureTx(
                        $txDb,
                        $outcome,
                        $validatedSession,
                        $actorUserId,
                        $providerPaymentId
                    );
                }
            );
        } catch (Throwable $e) {
            // Single atomic transaction rolled back cleanly: session stays pending (never falsely completed)
            // and no order, payment, or inventory reservation was committed.
            return [
                'ok' => false,
                'status' => 500,
                'state' => 'failed',
                'attempt_id' => $attemptId,
                'error' => 'We could not complete your simulated payment right now. No order was confirmed. You may try again while your hold is still active.',
            ];
        }

        $captureStatus = (string)($capture['status'] ?? '');
        if ($captureStatus === 'aborted_by_guard') {
            $guardResp = is_array($capture['guard_response'] ?? null) ? $capture['guard_response'] : [];
            if ($guardResp !== []) {
                return $guardResp;
            }
            return [
                'ok' => false,
                'status' => 409,
                'state' => 'failed',
                'attempt_id' => $attemptId,
                'error' => 'This simulated payment session could not be finalized.',
            ];
        }

        $orderId = isset($capture['order_id']) && $capture['order_id'] !== null ? (int)$capture['order_id'] : null;

        if ($captureStatus === 'duplicate_ignored') {
            if ($orderId !== null && $orderId > 0) {
                return [
                    'ok' => false,
                    'status' => 409,
                    'state' => 'already_completed',
                    'order_id' => $orderId,
                    'attempt_id' => $attemptId,
                    'error' => 'This simulated payment has already been completed.',
                ];
            }
            if (!empty($capture['reconciliation_id'])) {
                return [
                    'ok' => false,
                    'status' => 409,
                    'state' => 'reconciliation_required',
                    'attempt_id' => $attemptId,
                    'error' => 'This checkout attempt has already been flagged for staff reconciliation.',
                ];
            }
        }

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
            return [
                'ok' => true,
                'status' => 200,
                'state' => 'completed',
                'order_id' => $orderId,
                'attempt_id' => $attemptId,
                'payment_method' => (string)($validatedSession['payment_method'] ?? $wallet),
                'provider_name' => (string)($validatedSession['provider_name'] ?? $providerName),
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
     * Explicitly cancel a pending simulated payment session and release its temporary checkout hold
     * atomically inside a single database transaction (canonical lock order via CheckoutHoldService).
     *
     * Any failure rolls back both session and hold updates so interrupted cancellations cannot leave
     * split states, and retries also reconcile any pre-existing session/hold mismatch cleanly.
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
        $row = $this->fetchSessionJoined($tokenHash);
        if ($row === null) {
            return [
                'ok' => false,
                'status' => 404,
                'state' => 'invalid',
                'error' => 'This simulated payment session could not be found.',
            ];
        }

        if ((int)$row['customer_id'] !== $customerId) {
            return [
                'ok' => false,
                'status' => 403,
                'state' => 'forbidden',
                'error' => 'You do not have permission to cancel this payment session.',
            ];
        }

        $attemptId = (int)($row['attempt_id'] ?? 0);
        $businessUnitId = (int)$row['business_unit_id'];
        if (
            (string)$row['target_type'] !== 'order_attempt'
            || $attemptId <= 0
            || $businessUnitId !== Units::petStoreId()
            || $row['attempt_business_unit_id'] === null
            || $businessUnitId !== (int)$row['attempt_business_unit_id']
        ) {
            return [
                'ok' => false,
                'status' => 422,
                'state' => 'failed',
                'error' => 'This payment session does not match a valid Pet Store checkout attempt.',
            ];
        }

        if ((int)($row['attempt_customer_id'] ?? 0) !== $customerId) {
            return [
                'ok' => false,
                'status' => 403,
                'state' => 'forbidden',
                'error' => 'You do not have permission to cancel this payment session.',
            ];
        }

        $existingOrderId = $row['order_id'] !== null ? (int)$row['order_id'] : null;

        if (
            (string)$row['attempt_status'] === 'completed'
            || $existingOrderId !== null
            || ((string)$row['session_status'] === 'completed' && $existingOrderId !== null)
        ) {
            return [
                'ok' => false,
                'status' => 409,
                'state' => 'completed',
                'order_id' => $existingOrderId,
                'business_unit_id' => $businessUnitId,
                'attempt_id' => $attemptId,
                'error' => 'This simulated payment has already been completed and cannot be cancelled here.',
            ];
        }

        try {
            $cancelRes = $this->checkoutHoldService->cancelActiveHoldByCustomer(
                $attemptId,
                $customerId,
                $actorUserId,
                'customer_cancelled_simulated_payment'
            );

            $resAttemptStatus = (string)($cancelRes['attempt_status'] ?? '');
            $resOrderId = isset($cancelRes['order_id']) && $cancelRes['order_id'] !== null
                ? (int)$cancelRes['order_id']
                : null;
            $businessUnitId = (int)($cancelRes['business_unit_id'] ?? $businessUnitId);

            if ($resAttemptStatus === 'completed' || $resOrderId !== null) {
                return [
                    'ok' => false,
                    'status' => 409,
                    'state' => 'completed',
                    'order_id' => $resOrderId,
                    'business_unit_id' => $businessUnitId,
                    'attempt_id' => $attemptId,
                    'error' => 'This simulated payment has already been completed and cannot be cancelled here.',
                ];
            }

            $cancelled = !empty($cancelRes['released']) || !empty($cancelRes['session_cancelled']);

            return [
                'ok' => true,
                'status' => 200,
                'state' => 'cancelled',
                'cancelled' => $cancelled,
                'business_unit_id' => $businessUnitId,
                'attempt_id' => $attemptId,
            ];
        } catch (RuntimeException $e) {
            if ($e->getCode() !== CheckoutHoldService::ERR_NOT_FOUND) {
                return [
                    'ok' => false,
                    'status' => 500,
                    'state' => 'failed',
                    'business_unit_id' => $businessUnitId,
                    'attempt_id' => $attemptId,
                    'error' => 'Could not cancel this simulated payment session right now. Please try again.',
                ];
            }
            // Hold row absent for validated Pet Store order_attempt: fall through to canonical-order fallback.
        } catch (Throwable $e) {
            return [
                'ok' => false,
                'status' => 500,
                'state' => 'failed',
                'business_unit_id' => $businessUnitId,
                'attempt_id' => $attemptId,
                'error' => 'Could not cancel this simulated payment session right now. Please try again.',
            ];
        }

        // Fallback only when no inventory_hold row exists for the validated Pet Store attempt.
        // Acquires locks in canonical order: checkout_attempt -> inventory_hold -> online_payment_session.
        $this->db->exec('SET TRANSACTION ISOLATION LEVEL READ COMMITTED');
        $this->db->beginTransaction();
        try {
            $attStmt = $this->db->prepare('SELECT * FROM checkout_attempt WHERE attempt_id = ? FOR UPDATE');
            $attStmt->execute([$attemptId]);
            $lockedAttempt = $attStmt->fetch(PDO::FETCH_ASSOC);

            if (!is_array($lockedAttempt) || (int)$lockedAttempt['business_unit_id'] !== Units::petStoreId()) {
                $this->db->commit();
                return [
                    'ok' => false,
                    'status' => 422,
                    'state' => 'failed',
                    'error' => 'This payment session does not match a valid Pet Store checkout attempt.',
                ];
            }

            if ((int)$lockedAttempt['customer_id'] !== $customerId) {
                $this->db->commit();
                return [
                    'ok' => false,
                    'status' => 403,
                    'state' => 'forbidden',
                    'error' => 'You do not have permission to cancel this payment session.',
                ];
            }

            $holdStmt = $this->db->prepare(
                'SELECT hold_id, hold_status FROM inventory_hold WHERE attempt_id = ? FOR UPDATE'
            );
            $holdStmt->execute([$attemptId]);
            $lockedHold = $holdStmt->fetch(PDO::FETCH_ASSOC);
            if (is_array($lockedHold) && (string)$lockedHold['hold_status'] === 'active') {
                $this->db->rollBack();
                return [
                    'ok' => false,
                    'status' => 500,
                    'state' => 'failed',
                    'business_unit_id' => $businessUnitId,
                    'attempt_id' => $attemptId,
                    'error' => 'Could not cancel this simulated payment session right now. Please try again.',
                ];
            }

            $sessStmt = $this->db->prepare(
                "SELECT session_id, target_type, attempt_id, business_unit_id, customer_id, session_status
                 FROM online_payment_session
                 WHERE session_token = ?
                 LIMIT 1
                 FOR UPDATE"
            );
            $sessStmt->execute([$tokenHash]);
            $lockedSession = $sessStmt->fetch(PDO::FETCH_ASSOC);

            if (!is_array($lockedSession)) {
                $this->db->commit();
                return [
                    'ok' => false,
                    'status' => 404,
                    'state' => 'invalid',
                    'error' => 'This simulated payment session could not be found.',
                ];
            }

            if ((int)$lockedSession['customer_id'] !== $customerId) {
                $this->db->commit();
                return [
                    'ok' => false,
                    'status' => 403,
                    'state' => 'forbidden',
                    'error' => 'You do not have permission to cancel this payment session.',
                ];
            }

            if (
                (string)$lockedSession['target_type'] !== 'order_attempt'
                || (int)($lockedSession['attempt_id'] ?? 0) !== $attemptId
                || (int)$lockedSession['business_unit_id'] !== Units::petStoreId()
                || (int)$lockedSession['business_unit_id'] !== (int)$lockedAttempt['business_unit_id']
            ) {
                $this->db->commit();
                return [
                    'ok' => false,
                    'status' => 422,
                    'state' => 'failed',
                    'error' => 'This payment session does not match a valid Pet Store checkout attempt.',
                ];
            }

            $lockedOrderId = $lockedAttempt['order_id'] !== null ? (int)$lockedAttempt['order_id'] : null;
            if ((string)$lockedAttempt['attempt_status'] === 'completed' || $lockedOrderId !== null) {
                $this->db->commit();
                return [
                    'ok' => false,
                    'status' => 409,
                    'state' => 'completed',
                    'order_id' => $lockedOrderId,
                    'business_unit_id' => $businessUnitId,
                    'attempt_id' => $attemptId,
                    'error' => 'This simulated payment has already been completed and cannot be cancelled here.',
                ];
            }

            $cancelledSession = false;
            if ((string)$lockedSession['session_status'] === 'pending') {
                $upd = $this->db->prepare(
                    "UPDATE online_payment_session
                     SET session_status = 'cancelled', updated_at = UTC_TIMESTAMP()
                     WHERE session_id = ? AND session_status = 'pending'"
                );
                $upd->execute([(int)$lockedSession['session_id']]);
                $cancelledSession = $upd->rowCount() > 0;
            }
            $this->db->commit();

            return [
                'ok' => true,
                'status' => 200,
                'state' => 'cancelled',
                'cancelled' => $cancelledSession,
                'business_unit_id' => $businessUnitId,
                'attempt_id' => $attemptId,
            ];
        } catch (Throwable $e) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            return [
                'ok' => false,
                'status' => 500,
                'state' => 'failed',
                'business_unit_id' => $businessUnitId,
                'attempt_id' => $attemptId,
                'error' => 'Could not cancel this simulated payment session right now. Please try again.',
            ];
        }
    }

    /**
     * Read-only verification that a raw token remembered in PHP $_SESSION still matches
     * an active, unexpired pending simulated payment session for the given customer attempt.
     */
    public function isRememberedTokenValidForAttempt(int $attemptId, int $customerId, string $rawToken): bool
    {
        if ($attemptId <= 0 || $customerId <= 0 || !self::isValidRawToken($rawToken)) {
            return false;
        }

        $stmt = $this->db->prepare(
            "SELECT 1
             FROM online_payment_session
             WHERE target_type = 'order_attempt'
               AND attempt_id = ?
               AND customer_id = ?
               AND session_token = ?
               AND session_status = 'pending'
               AND consumed_at IS NULL
               AND expires_at > UTC_TIMESTAMP()
             LIMIT 1"
        );
        $stmt->execute([$attemptId, $customerId, self::hashToken($rawToken)]);
        return $stmt->fetchColumn() !== false;
    }

    /**
     * Rotate and reissue a fresh raw simulated payment token for an authenticated customer's
     * still-active, unexpired checkout attempt when PHP $_SESSION no longer holds the original token.
     *
     * Security guarantees:
     *  - Raw tokens are NEVER stored in the database (only the new SHA-256 hash replaces the old hash).
     *  - Rotating in-place invalidates any previously lost token immediately.
     *  - Preserves original expires_at (never extends the 3-minute hold window).
     *  - Never creates duplicate checkout_attempts, inventory_holds, orders, or payments.
     *
     * @return array<string, mixed>
     */
    public function reissueTokenForCustomerAttempt(int $attemptId, int $customerId, int $actorUserId): array
    {
        if ($attemptId <= 0 || $customerId <= 0) {
            return [
                'ok' => false,
                'status' => 404,
                'state' => 'invalid',
                'error' => 'Online checkout session was not found.',
            ];
        }

        $this->db->exec('SET TRANSACTION ISOLATION LEVEL READ COMMITTED');
        $this->db->beginTransaction();
        try {
            $attStmt = $this->db->prepare('SELECT * FROM checkout_attempt WHERE attempt_id = ? FOR UPDATE');
            $attStmt->execute([$attemptId]);
            $attempt = $attStmt->fetch(PDO::FETCH_ASSOC);

            if (!is_array($attempt)) {
                $this->db->commit();
                return [
                    'ok' => false,
                    'status' => 404,
                    'state' => 'invalid',
                    'error' => 'Online checkout session was not found.',
                ];
            }

            if ((int)$attempt['customer_id'] !== $customerId) {
                $this->db->commit();
                return [
                    'ok' => false,
                    'status' => 403,
                    'state' => 'forbidden',
                    'error' => 'You do not have permission to access this checkout session.',
                ];
            }

            $businessUnitId = (int)$attempt['business_unit_id'];
            if ((string)$attempt['payment_channel'] !== 'online' || $businessUnitId !== Units::petStoreId()) {
                $this->db->commit();
                return [
                    'ok' => false,
                    'status' => 422,
                    'state' => 'failed',
                    'error' => 'This checkout attempt does not support simulated Pet Store online payment.',
                ];
            }

            $attemptStatus = (string)$attempt['attempt_status'];
            $existingOrderId = $attempt['order_id'] !== null ? (int)$attempt['order_id'] : null;

            if ($attemptStatus === 'completed' && $existingOrderId !== null) {
                $this->db->commit();
                return [
                    'ok' => false,
                    'status' => 409,
                    'state' => 'already_completed',
                    'order_id' => $existingOrderId,
                    'attempt_id' => $attemptId,
                    'error' => 'This simulated payment has already been completed.',
                ];
            }

            if ($attemptStatus === 'reconciliation_required') {
                $this->db->commit();
                return [
                    'ok' => false,
                    'status' => 409,
                    'state' => 'reconciliation_required',
                    'attempt_id' => $attemptId,
                    'error' => 'This checkout attempt is pending staff reconciliation.',
                ];
            }

            // Canonical lock order: checkout_attempt -> inventory_hold -> online_payment_session -> payment.
            $holdStmt = $this->db->prepare(
                "SELECT *, (expires_at > UTC_TIMESTAMP()) AS is_unexpired
                 FROM inventory_hold
                 WHERE attempt_id = ?
                 FOR UPDATE"
            );
            $holdStmt->execute([$attemptId]);
            $hold = $holdStmt->fetch(PDO::FETCH_ASSOC);

            if (!is_array($hold)) {
                $this->db->commit();
                return [
                    'ok' => false,
                    'status' => 409,
                    'state' => 'failed',
                    'attempt_id' => $attemptId,
                    'error' => 'This checkout hold is no longer active.',
                ];
            }

            $holdStatus = (string)$hold['hold_status'];
            if ($holdStatus === 'released') {
                $this->db->commit();
                return [
                    'ok' => false,
                    'status' => 409,
                    'state' => 'cancelled',
                    'attempt_id' => $attemptId,
                    'error' => 'This checkout hold was cancelled and can no longer be resumed.',
                ];
            }

            if ($holdStatus === 'expired' || empty($hold['is_unexpired']) || $attemptStatus === 'expired') {
                $this->db->prepare(
                    "UPDATE online_payment_session
                     SET session_status = 'expired', updated_at = UTC_TIMESTAMP()
                     WHERE target_type = 'order_attempt' AND attempt_id = ? AND session_status = 'pending'"
                )->execute([$attemptId]);
                $this->db->commit();
                return [
                    'ok' => false,
                    'status' => 410,
                    'state' => 'expired',
                    'attempt_id' => $attemptId,
                    'error' => 'This checkout hold has expired. Please start a new checkout.',
                ];
            }

            if ($attemptStatus !== 'awaiting_payment' || $holdStatus !== 'active') {
                $this->db->commit();
                return [
                    'ok' => false,
                    'status' => 409,
                    'state' => 'failed',
                    'attempt_id' => $attemptId,
                    'error' => 'This checkout hold is no longer awaiting payment.',
                ];
            }

            $sessStmt = $this->db->prepare(
                "SELECT session_id, customer_id, business_unit_id, payment_method, provider_name,
                        amount, session_status, consumed_at, expires_at,
                        (expires_at <= UTC_TIMESTAMP()) AS is_session_expired
                 FROM online_payment_session
                 WHERE target_type = 'order_attempt'
                   AND attempt_id = ?
                   AND session_status = 'pending'
                 LIMIT 1
                 FOR UPDATE"
            );
            $sessStmt->execute([$attemptId]);
            $session = $sessStmt->fetch(PDO::FETCH_ASSOC);

            $existingPayStmt = $this->db->prepare(
                "SELECT payment_id, order_id
                 FROM payment
                 WHERE attempt_id = ? AND payment_type = 'payment' AND payment_status = 'completed'
                 LIMIT 1
                 FOR UPDATE"
            );
            $existingPayStmt->execute([$attemptId]);
            $existingPayment = $existingPayStmt->fetch(PDO::FETCH_ASSOC);
            if (is_array($existingPayment)) {
                $resolvedOrderId = $existingOrderId
                    ?? ($existingPayment['order_id'] !== null ? (int)$existingPayment['order_id'] : null);
                $this->db->commit();
                return [
                    'ok' => false,
                    'status' => 409,
                    'state' => 'already_completed',
                    'order_id' => $resolvedOrderId,
                    'attempt_id' => $attemptId,
                    'error' => 'This simulated payment has already been completed.',
                ];
            }

            if (!is_array($session) || $session['consumed_at'] !== null) {
                $this->db->commit();
                return [
                    'ok' => false,
                    'status' => 409,
                    'state' => 'failed',
                    'attempt_id' => $attemptId,
                    'error' => 'No active simulated payment session exists for this hold. Cancel the hold or start a new checkout.',
                ];
            }

            if ((int)$session['customer_id'] !== $customerId || (int)$session['business_unit_id'] !== $businessUnitId) {
                $this->db->commit();
                return [
                    'ok' => false,
                    'status' => 403,
                    'state' => 'forbidden',
                    'error' => 'You do not have permission to resume this payment session.',
                ];
            }

            if (!empty($session['is_session_expired'])) {
                $this->db->prepare(
                    "UPDATE online_payment_session
                     SET session_status = 'expired', updated_at = UTC_TIMESTAMP()
                     WHERE session_id = ? AND session_status = 'pending'"
                )->execute([(int)$session['session_id']]);
                $this->db->commit();
                return [
                    'ok' => false,
                    'status' => 410,
                    'state' => 'expired',
                    'attempt_id' => $attemptId,
                    'error' => 'This simulated payment session has expired. Please start a new checkout.',
                ];
            }

            $expectedAmount = round((float)$attempt['expected_amount'], 2);
            $sessionAmount = round((float)$session['amount'], 2);
            if ($sessionAmount <= 0.0 || abs($expectedAmount - $sessionAmount) >= 0.01) {
                $this->db->commit();
                return [
                    'ok' => false,
                    'status' => 422,
                    'state' => 'failed',
                    'attempt_id' => $attemptId,
                    'error' => 'The checkout amount no longer matches this payment session. Please start a new checkout.',
                ];
            }

            $wallet = (string)$session['payment_method'];
            $expectedProvider = UnitPaymentConfigService::isSupportedWallet($wallet)
                ? UnitPaymentConfigService::simulatedProviderForWallet($wallet)
                : '';
            if (
                $expectedProvider === ''
                || (string)$session['provider_name'] !== $expectedProvider
                || !$this->configService->isWalletEnabled($businessUnitId, $wallet)
            ) {
                $this->db->commit();
                return [
                    'ok' => false,
                    'status' => 422,
                    'state' => 'disabled',
                    'attempt_id' => $attemptId,
                    'error' => self::formatMethodLabel($wallet, (string)$session['provider_name']) . ' is currently disabled for this shop.',
                ];
            }

            $newRawToken = bin2hex(random_bytes(32));
            $newTokenHash = self::hashToken($newRawToken);

            $rotStmt = $this->db->prepare(
                "UPDATE online_payment_session
                 SET session_token = ?, updated_at = UTC_TIMESTAMP()
                 WHERE session_id = ?
                   AND session_status = 'pending'
                   AND consumed_at IS NULL
                   AND expires_at > UTC_TIMESTAMP()"
            );
            $rotStmt->execute([$newTokenHash, (int)$session['session_id']]);
            if ($rotStmt->rowCount() !== 1) {
                $this->db->rollBack();
                return [
                    'ok' => false,
                    'status' => 409,
                    'state' => 'failed',
                    'attempt_id' => $attemptId,
                    'error' => 'Could not refresh the simulated payment session link. Please check your checkout hold.',
                ];
            }

            Audit::record(
                $this->db,
                'payment.simulated_session_token_reissued',
                sprintf(
                    'Rotated simulated %s payment session token for session #%d (checkout attempt #%d).',
                    UnitPaymentConfigService::labelForWallet($wallet),
                    (int)$session['session_id'],
                    $attemptId
                ),
                $businessUnitId,
                $actorUserId > 0 ? $actorUserId : null,
                null,
                'session_token:rotated',
                "provider:{$session['provider_name']}; status:pending",
                'online_payment_session',
                (int)$session['session_id']
            );

            $this->db->commit();

            return [
                'ok' => true,
                'status' => 200,
                'state' => 'pending',
                'attempt_id' => $attemptId,
                'session_id' => (int)$session['session_id'],
                'payment_method' => $wallet,
                'provider_name' => (string)$session['provider_name'],
                'raw_session_token' => $newRawToken,
                'redirect_url' => '/payments/simulate/' . $newRawToken,
            ];
        } catch (Throwable $e) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            return [
                'ok' => false,
                'status' => 500,
                'state' => 'failed',
                'attempt_id' => $attemptId,
                'error' => 'Could not refresh your simulated payment link right now. Please try again.',
            ];
        }
    }

    /**
     * Authoritatively lock and validate online_payment_session inside CheckoutHoldService's
     * single capture transaction (after inventory, batch, checkout_attempt, and inventory_hold locks).
     * Never marks the session completed prior to order and payment creation.
     *
     * @param array<string, mixed> $attempt
     * @param array<string, mixed> $hold
     * @param array<string, mixed>|null $validatedSession
     * @return array{proceed:bool, commit?:bool, response?:array<string, mixed>}
     */
    private function validateAndLockSessionInsideCaptureTx(
        PDO $txDb,
        string $tokenHash,
        int $customerId,
        array $attempt,
        array $hold,
        ?array &$validatedSession
    ): array {
        $stmt = $txDb->prepare(
            "SELECT session_id, target_type, attempt_id, business_unit_id,
                    customer_id, payment_method, provider_name,
                    provider_session_id, provider_payment_id, amount,
                    session_status, consumed_at, expires_at,
                    (expires_at <= UTC_TIMESTAMP()) AS is_session_expired
             FROM online_payment_session
             WHERE session_token = ?
             LIMIT 1
             FOR UPDATE"
        );
        $stmt->execute([$tokenHash]);
        $session = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!is_array($session)) {
            return [
                'proceed' => false,
                'commit' => false,
                'response' => [
                    'ok' => false,
                    'status' => 404,
                    'state' => 'invalid',
                    'error' => 'This simulated payment session could not be found.',
                ],
            ];
        }

        if ((int)$session['customer_id'] !== $customerId || (int)$attempt['customer_id'] !== $customerId) {
            return [
                'proceed' => false,
                'commit' => false,
                'response' => [
                    'ok' => false,
                    'status' => 403,
                    'state' => 'forbidden',
                    'error' => 'You do not have permission to complete this payment session.',
                ],
            ];
        }

        $attemptId = (int)$attempt['attempt_id'];
        $businessUnitId = (int)$session['business_unit_id'];
        if (
            (string)$session['target_type'] !== 'order_attempt'
            || (int)$session['attempt_id'] !== $attemptId
            || $businessUnitId !== (int)$attempt['business_unit_id']
            || $businessUnitId !== Units::petStoreId()
        ) {
            return [
                'proceed' => false,
                'commit' => false,
                'response' => [
                    'ok' => false,
                    'status' => 422,
                    'state' => 'failed',
                    'error' => 'This payment session does not match a valid Pet Store checkout attempt.',
                ],
            ];
        }

        $sessionStatus = (string)$session['session_status'];
        $attemptStatus = (string)($attempt['attempt_status'] ?? '');
        $holdStatus = (string)($hold['hold_status'] ?? '');
        $existingOrderId = $attempt['order_id'] !== null ? (int)$attempt['order_id'] : null;

        // Check for already-completed payment record under lock (idempotent duplicate protection)
        $existingPayStmt = $txDb->prepare(
            "SELECT payment_id, order_id
             FROM payment
             WHERE attempt_id = ? AND payment_type = 'payment' AND payment_status = 'completed'
             LIMIT 1
             FOR UPDATE"
        );
        $existingPayStmt->execute([$attemptId]);
        $existingPayment = $existingPayStmt->fetch(PDO::FETCH_ASSOC);

        $resolvedOrderId = $existingOrderId
            ?? (is_array($existingPayment) && $existingPayment['order_id'] !== null ? (int)$existingPayment['order_id'] : null);

        if (
            ($attemptStatus === 'completed' && $resolvedOrderId !== null)
            || is_array($existingPayment)
            || ($sessionStatus === 'completed' && $resolvedOrderId !== null)
        ) {
            return [
                'proceed' => false,
                'commit' => false,
                'response' => [
                    'ok' => false,
                    'status' => 409,
                    'state' => 'already_completed',
                    'order_id' => $resolvedOrderId,
                    'error' => 'This simulated payment has already been completed.',
                ],
            ];
        }

        if ($attemptStatus === 'reconciliation_required') {
            return [
                'proceed' => false,
                'commit' => false,
                'response' => [
                    'ok' => false,
                    'status' => 409,
                    'state' => 'reconciliation_required',
                    'attempt_id' => $attemptId,
                    'error' => 'This checkout attempt has already been flagged for staff reconciliation.',
                ],
            ];
        }

        if ($sessionStatus === 'completed' || $session['consumed_at'] !== null) {
            // Defensive: never report a corrupted/legacy session without an order or payment as already_completed.
            return [
                'proceed' => false,
                'commit' => false,
                'response' => [
                    'ok' => false,
                    'status' => 409,
                    'state' => 'failed',
                    'error' => 'This payment session is in an incomplete state and no order was confirmed. Please start a new checkout.',
                ],
            ];
        }

        if ($sessionStatus === 'cancelled' || $holdStatus === 'released') {
            return [
                'proceed' => false,
                'commit' => false,
                'response' => [
                    'ok' => false,
                    'status' => 409,
                    'state' => 'cancelled',
                    'error' => 'This simulated payment session was cancelled and can no longer be completed.',
                ],
            ];
        }

        if ($sessionStatus === 'failed' || $attemptStatus === 'failed') {
            return [
                'proceed' => false,
                'commit' => false,
                'response' => [
                    'ok' => false,
                    'status' => 409,
                    'state' => 'failed',
                    'error' => 'This simulated payment session is no longer active. Please start a new checkout.',
                ],
            ];
        }

        $isHoldExpired = ($holdStatus === 'expired' || empty($hold['is_unexpired']));
        if (
            $sessionStatus === 'expired'
            || !empty($session['is_session_expired'])
            || $isHoldExpired
            || $attemptStatus === 'expired'
        ) {
            $normalized = false;
            if ($sessionStatus === 'pending') {
                $txDb->prepare(
                    "UPDATE online_payment_session
                     SET session_status = 'expired', updated_at = UTC_TIMESTAMP()
                     WHERE session_id = ? AND session_status = 'pending'"
                )->execute([(int)$session['session_id']]);
                $normalized = true;
            }
            return [
                'proceed' => false,
                'commit' => $normalized,
                'response' => [
                    'ok' => false,
                    'status' => 410,
                    'state' => 'expired',
                    'error' => 'This simulated payment session has expired. Please start a new checkout.',
                ],
            ];
        }

        if ($sessionStatus !== 'pending' || $attemptStatus !== 'awaiting_payment' || $holdStatus !== 'active') {
            return [
                'proceed' => false,
                'commit' => false,
                'response' => [
                    'ok' => false,
                    'status' => 409,
                    'state' => 'failed',
                    'error' => 'This checkout hold is no longer awaiting payment.',
                ],
            ];
        }

        $expectedAmount = round((float)$attempt['expected_amount'], 2);
        $sessionAmount = round((float)$session['amount'], 2);
        if ($sessionAmount <= 0.0 || abs($expectedAmount - $sessionAmount) >= 0.01) {
            return [
                'proceed' => false,
                'commit' => false,
                'response' => [
                    'ok' => false,
                    'status' => 422,
                    'state' => 'failed',
                    'error' => 'The payment amount does not match the checkout total. Please start a new checkout.',
                ],
            ];
        }

        $wallet = (string)$session['payment_method'];
        $expectedProvider = UnitPaymentConfigService::isSupportedWallet($wallet)
            ? UnitPaymentConfigService::simulatedProviderForWallet($wallet)
            : '';
        if (
            $expectedProvider === ''
            || (string)$session['provider_name'] !== $expectedProvider
            || !$this->configService->isWalletEnabled($businessUnitId, $wallet)
        ) {
            return [
                'proceed' => false,
                'commit' => false,
                'response' => [
                    'ok' => false,
                    'status' => 422,
                    'state' => 'disabled',
                    'error' => self::formatMethodLabel($wallet, (string)$session['provider_name']) . ' is currently disabled for this shop.',
                ],
            ];
        }

        $validatedSession = [
            'session_id' => (int)$session['session_id'],
            'attempt_id' => $attemptId,
            'business_unit_id' => $businessUnitId,
            'payment_method' => $wallet,
            'provider_name' => (string)$session['provider_name'],
            'provider_session_id' => (string)$session['provider_session_id'],
            'amount' => $sessionAmount,
        ];

        return ['proceed' => true];
    }

    /**
     * Finalize online_payment_session atomically inside CheckoutHoldService's capture transaction
     * immediately before COMMIT so session_status='completed' and consumed_at only persist together
     * with the created customer_order, inventory_reservation, and payment rows.
     *
     * @param array<string, mixed> $outcome
     * @param array<string, mixed>|null $validatedSession
     */
    private function finalizeSessionInsideCaptureTx(
        PDO $txDb,
        array $outcome,
        ?array $validatedSession,
        int $actorUserId,
        string $providerPaymentId
    ): void {
        if ($validatedSession === null) {
            throw new RuntimeException('Missing validated payment session context during capture finalization.');
        }

        $sessionId = (int)$validatedSession['session_id'];
        $businessUnitId = (int)$validatedSession['business_unit_id'];
        $wallet = (string)$validatedSession['payment_method'];
        $providerName = (string)$validatedSession['provider_name'];
        $nowUtc = (string)($outcome['now_utc'] ?? '');
        $status = (string)($outcome['status'] ?? '');

        if ($status === 'reconciliation_required') {
            $upd = $txDb->prepare(
                "UPDATE online_payment_session
                 SET session_status = 'failed',
                     provider_payment_id = ?,
                     consumed_at = NULL,
                     updated_at = ?
                 WHERE session_id = ?
                   AND session_status = 'pending'
                   AND consumed_at IS NULL"
            );
            $upd->execute([$providerPaymentId, $nowUtc, $sessionId]);
            if ($upd->rowCount() !== 1) {
                throw new RuntimeException('Could not transition simulated payment session on reconciliation.');
            }
            return;
        }

        $orderId = isset($outcome['order_id']) && $outcome['order_id'] !== null ? (int)$outcome['order_id'] : 0;
        if ($orderId <= 0) {
            throw new RuntimeException('Cannot mark simulated payment session completed without a valid order ID.');
        }

        $upd = $txDb->prepare(
            "UPDATE online_payment_session
             SET session_status = 'completed',
                 provider_payment_id = ?,
                 consumed_at = ?,
                 updated_at = ?
             WHERE session_id = ?
               AND session_status = 'pending'
               AND consumed_at IS NULL"
        );
        $upd->execute([$providerPaymentId, $nowUtc, $nowUtc, $sessionId]);
        if ($upd->rowCount() !== 1) {
            throw new RuntimeException('Simulated payment session could not be finalized atomically.');
        }

        Audit::record(
            $txDb,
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
