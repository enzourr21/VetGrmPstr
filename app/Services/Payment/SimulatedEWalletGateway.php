<?php
declare(strict_types=1);

namespace App\Services\Payment;

use App\Models\Audit;
use App\Models\Units;
use InvalidArgumentException;
use PDO;
use RuntimeException;
use Throwable;

/**
 * Simulated GCash / Maya gateway adapter implementing OnlinePaymentGatewayInterface.
 *
 * Simulation only — never contacts GCash, Maya, banks, or any external API, and never transfers real money.
 * Stores only the SHA-256 hash of the customer-facing session token in online_payment_session.session_token.
 */
final class SimulatedEWalletGateway implements OnlinePaymentGatewayInterface
{
    private string $wallet;
    private string $providerName;
    private UnitPaymentConfigService $configService;

    public function __construct(
        private PDO $db,
        string $wallet,
        ?UnitPaymentConfigService $configService = null
    ) {
        $this->wallet = UnitPaymentConfigService::normalizeWallet($wallet);
        $this->providerName = UnitPaymentConfigService::simulatedProviderForWallet($this->wallet);
        $this->configService = $configService ?? new UnitPaymentConfigService($this->db);
    }

    public function wallet(): string
    {
        return $this->wallet;
    }

    public function providerName(): string
    {
        return $this->providerName;
    }

    public function isConfigured(): bool
    {
        return true;
    }

    /**
     * Create a one-time simulated payment session in online_payment_session for an active
     * Pet Store checkout attempt and temporary hold.
     *
     * @param array<string, mixed> $sessionContext
     * @return array{
     *   configured:bool,
     *   provider_name:string,
     *   provider_session_id:string,
     *   checkout_url:string,
     *   raw_session_token:string,
     *   skip_persisting_checkout_url:bool
     * }
     */
    public function createCheckoutSession(array $sessionContext): array
    {
        $attemptId = (int)($sessionContext['attempt_id'] ?? 0);
        $businessUnitId = (int)($sessionContext['business_unit_id'] ?? 0);
        $customerId = (int)($sessionContext['customer_id'] ?? 0);
        $amount = round((float)($sessionContext['amount'] ?? 0.0), 2);
        $currency = strtoupper(trim((string)($sessionContext['currency'] ?? 'PHP')));
        $expiresAtUtc = trim((string)($sessionContext['expires_at_utc'] ?? ''));

        if ($attemptId <= 0 || $businessUnitId <= 0 || $customerId <= 0 || $amount <= 0.0 || $expiresAtUtc === '') {
            throw new InvalidArgumentException('Incomplete checkout session context for simulated payment.');
        }

        if ($businessUnitId !== Units::petStoreId()) {
            throw new RuntimeException('Simulated order checkout is only available for Pet Store orders.');
        }

        // Server-side defense-in-depth: confirm wallet is enabled for this unit before creating session
        if (!$this->configService->isWalletEnabled($businessUnitId, $this->wallet)) {
            $label = UnitPaymentConfigService::labelForWallet($this->wallet);
            throw new RuntimeException("{$label} (Simulated) online payment is currently disabled for this shop.");
        }

        $rawToken = bin2hex(random_bytes(32));
        $tokenHash = hash('sha256', $rawToken);
        $providerSessionId = 'SIMSESS-' . strtoupper($this->wallet) . '-' . bin2hex(random_bytes(12));

        $startedTx = !$this->db->inTransaction();
        if ($startedTx) {
            $this->db->beginTransaction();
        }

        try {
            // Expire any stale pending session for this attempt before creating a fresh one
            $this->db->prepare(
                "UPDATE online_payment_session
                 SET session_status = 'expired', updated_at = UTC_TIMESTAMP()
                 WHERE target_type = 'order_attempt'
                   AND attempt_id = ?
                   AND session_status = 'pending'
                   AND expires_at <= UTC_TIMESTAMP()"
            )->execute([$attemptId]);

            $ins = $this->db->prepare(
                "INSERT INTO online_payment_session (
                    session_token,
                    target_type,
                    attempt_id,
                    appointment_id,
                    business_unit_id,
                    customer_id,
                    payment_method,
                    provider_name,
                    provider_session_id,
                    amount,
                    currency,
                    session_status,
                    expires_at,
                    created_at,
                    updated_at
                 ) VALUES (
                    ?, 'order_attempt', ?, NULL, ?, ?, ?, ?, ?, ?, ?, 'pending', ?, UTC_TIMESTAMP(), UTC_TIMESTAMP()
                 )"
            );
            $ins->execute([
                $tokenHash,
                $attemptId,
                $businessUnitId,
                $customerId,
                $this->wallet,
                $this->providerName,
                $providerSessionId,
                $amount,
                substr($currency, 0, 3),
                $expiresAtUtc,
            ]);
            $sessionId = (int)$this->db->lastInsertId();

            Audit::record(
                $this->db,
                'payment.simulated_session_created',
                sprintf(
                    'Created simulated %s payment session #%d for checkout attempt #%d (expires UTC %s).',
                    UnitPaymentConfigService::labelForWallet($this->wallet),
                    $sessionId,
                    $attemptId,
                    $expiresAtUtc
                ),
                $businessUnitId,
                null,
                null,
                null,
                "provider:{$this->providerName}; status:pending",
                'online_payment_session',
                $sessionId
            );

            if ($startedTx) {
                $this->db->commit();
            }
        } catch (Throwable $e) {
            if ($startedTx && $this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $e;
        }

        return [
            'configured' => true,
            'provider_name' => $this->providerName,
            'provider_session_id' => $providerSessionId,
            'checkout_url' => '/payments/simulate/' . $rawToken,
            'raw_session_token' => $rawToken,
            'skip_persisting_checkout_url' => true,
        ];
    }

    public function verifyPaymentCapture(string $providerSessionId, ?string $providerPaymentId = null): array
    {
        $stmt = $this->db->prepare(
            "SELECT session_id, provider_name, provider_session_id, provider_payment_id,
                    payment_method, amount, session_status
             FROM online_payment_session
             WHERE provider_session_id = ? AND provider_name = ?
             LIMIT 1"
        );
        $stmt->execute([$providerSessionId, $this->providerName]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row)) {
            throw new RuntimeException('Simulated payment session was not found.');
        }

        if ($providerPaymentId !== null && $row['provider_payment_id'] !== null && (string)$row['provider_payment_id'] !== $providerPaymentId) {
            throw new RuntimeException('Simulated payment identifier mismatch.');
        }

        $statusMap = [
            'completed' => 'captured',
            'pending' => 'pending',
            'expired' => 'failed',
            'cancelled' => 'failed',
            'failed' => 'failed',
        ];

        return [
            'status' => $statusMap[(string)$row['session_status']] ?? 'failed',
            'provider_name' => (string)$row['provider_name'],
            'provider_session_id' => (string)$row['provider_session_id'],
            'provider_payment_id' => $row['provider_payment_id'] !== null ? (string)$row['provider_payment_id'] : null,
            'captured_amount' => round((float)$row['amount'], 2),
            'payment_method' => (string)$row['payment_method'],
            'failure_reason' => (string)$row['session_status'] === 'completed' ? null : ('Simulated session status: ' . $row['session_status']),
        ];
    }

    public function parseAndVerifyWebhook(string $rawBody, array $headers): array
    {
        throw new RuntimeException('Simulated e-wallet gateway does not accept external webhooks.');
    }

    public function initiateRefund(array $refundContext): array
    {
        $providerPaymentId = trim((string)($refundContext['provider_payment_id'] ?? ''));
        if ($providerPaymentId === '') {
            throw new RuntimeException('Missing simulated provider payment reference for refund.');
        }

        return [
            'provider_refund_id' => 'SIMREF-' . strtoupper($this->wallet) . '-' . bin2hex(random_bytes(8)),
            'status' => 'simulated_refunded',
        ];
    }
}
