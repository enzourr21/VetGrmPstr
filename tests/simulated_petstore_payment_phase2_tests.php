<?php
declare(strict_types=1);

/**
 * PawCariño — Phase 2 Isolated Regression Suite:
 * Pet Store Simulated Online Payments (GCash & Maya)
 *
 * Strictly database-free (in-memory FakePDO). Zero real DB connections, zero mutations,
 * zero external network calls, zero dependency on a live HTTP or MySQL server.
 */

// ---------------------------------------------------------------------------
// Test helper controller for Router::dispatch() verification
// ---------------------------------------------------------------------------
namespace App\Controllers {
    final class Phase2RouterProbeController
    {
        public static array $calls = [];
        public function showToken(string $token): void { self::$calls[] = ['showToken', $token, gettype($token)]; }
        public function showOrder(int $id): void { self::$calls[] = ['showOrder', $id, gettype($id)]; }
    }
}

namespace {
    define('APP_ROOT', dirname(__DIR__));
    function e(mixed $v): string { return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8'); }
    function money(mixed $v): string { return '₱' . number_format((float)$v, 2); }

    require_once APP_ROOT . '/app/Core/Core.php';
    spl_autoload_register(static function (string $class): void {
        if (str_starts_with($class, 'App\\')) {
            $file = APP_ROOT . '/app/' . str_replace('\\', '/', substr($class, 4)) . '.php';
            if (is_file($file)) {
                require_once $file;
            }
        }
    });

    use App\Controllers\OrderController;
    use App\Core\CSRF;
    use App\Core\Database;
    use App\Core\Router;
    use App\Models\Units;
    use App\Services\CheckoutHoldService;
    use App\Services\Payment\SimulatedEWalletGateway;
    use App\Services\Payment\SimulatedOrderPaymentService;
    use App\Services\Payment\UnitPaymentConfigService;

    $passed = 0;
    $failed = 0;
    $logLines = [];

    function assertTrue(bool $cond, string $message): void
    {
        if (!$cond) {
            throw new RuntimeException($message);
        }
    }

    function assertSame(mixed $expected, mixed $actual, string $message): void
    {
        if ($expected !== $actual) {
            throw new RuntimeException($message . ' (expected=' . var_export($expected, true) . ', actual=' . var_export($actual, true) . ')');
        }
    }

    function test(string $name, callable $fn): void
    {
        global $passed, $failed, $logLines;
        try {
            $fn();
            $passed++;
            $logLines[] = "[PASS] {$name}";
        } catch (Throwable $e) {
            $failed++;
            $logLines[] = "[FAIL] {$name}: {$e->getMessage()}";
        }
    }
    final class Phase2FakeStmt extends PDOStatement
    {
        private array $rows = [];
        private int $idx = 0;
        private int $affected = 0;

        public function __construct(private Phase2FakePdo $pdo, private string $sql) {}

        public function execute(?array $params = null): bool
        {
            $affected = 0;
            $this->rows = $this->pdo->runQuery($this->sql, $params ?? [], $affected);
            $this->affected = $affected;
            $this->idx = 0;
            return true;
        }

        public function fetch(int $mode = PDO::FETCH_DEFAULT, int $cursorOrientation = PDO::FETCH_ORI_NEXT, int $cursorOffset = 0): mixed
        {
            return $this->rows[$this->idx++] ?? false;
        }

        public function fetchAll(int $mode = PDO::FETCH_DEFAULT, mixed ...$args): array
        {
            if ($mode === PDO::FETCH_COLUMN) {
                $col = isset($args[0]) ? (int)$args[0] : 0;
                $out = [];
                foreach ($this->rows as $row) {
                    $vals = array_values($row);
                    $out[] = $vals[$col] ?? null;
                }
                return $out;
            }
            return $this->rows;
        }

        public function fetchColumn(int $column = 0): mixed
        {
            $row = $this->fetch();
            if ($row === false) {
                return false;
            }
            $vals = array_values($row);
            return $vals[$column] ?? false;
        }

        public function rowCount(): int
        {
            return $this->affected;
        }
    }

    final class Phase2FakePdo extends PDO
    {
        public array $businessUnits = [
            1 => ['business_unit_id' => 1, 'business_unit_name' => 'Pet Store', 'business_unit_status' => 'active'],
            2 => ['business_unit_id' => 2, 'business_unit_name' => 'Veterinary Clinic', 'business_unit_status' => 'active'],
            3 => ['business_unit_id' => 3, 'business_unit_name' => 'Grooming Services', 'business_unit_status' => 'active'],
        ];

        /** @var array<int, array<string, mixed>> keyed by business_unit_id */
        public array $businessSettings = [
            1 => [
                'setting_id' => 1,
                'business_unit_id' => 1,
                'cod_enabled' => 1,
                'delivery_fee' => 80.00,
                'gcash_mobile' => null,
                'gcash_verified' => 0,
                'gcash_enabled' => 0,
                'maya_mobile' => null,
                'maya_verified' => 0,
                'maya_enabled' => 0,
            ],
            2 => [
                'setting_id' => 2,
                'business_unit_id' => 2,
                'cod_enabled' => 0,
                'delivery_fee' => null,
                'gcash_mobile' => null,
                'gcash_verified' => 0,
                'gcash_enabled' => 1,
                'maya_mobile' => null,
                'maya_verified' => 0,
                'maya_enabled' => 1,
            ],
        ];

        /** @var array<int, array<string, mixed>> */
        public array $sessions = [];
        public int $nextSessionId = 100;

        /** @var array<int, array<string, mixed>> */
        public array $attempts = [];

        /** @var array<int, array<string, mixed>> */
        public array $holds = [];

        /** @var array<int, array<int, array<string, mixed>>> hold_id => items */
        public array $holdItems = [];

        /** @var array<int, array<string, mixed>> */
        public array $payments = [];
        public int $nextPaymentId = 500;

        /** @var array<int, array<string, mixed>> */
        public array $orders = [];
        public int $nextOrderId = 500;

        /** @var array<int, array<string, mixed>> */
        public array $orderItems = [];
        public int $nextOrderItemId = 700;

        /** @var array<int, array<string, mixed>> */
        public array $inventory = [
            10 => ['inventory_id' => 10, 'on_hand' => 20, 'committed' => 0, 'in_transit' => 0],
        ];

        /** @var array<int, array<string, mixed>> */
        public array $reservations = [];
        public int $nextReservationId = 800;

        /** @var array<int, array<string, mixed>> */
        public array $webhookEvents = [];
        public int $nextWebhookEventId = 300;

        /** @var array<int, array<string, mixed>> */
        public array $auditLogs = [];

        /** @var array<int, array<string, mixed>> */
        public array $customers = [
            42 => ['customer_id' => 42, 'user_account_id' => 420],
            99 => ['customer_id' => 99, 'user_account_id' => 990],
        ];

        public string $nowUtc = '2026-11-29 06:00:00';
        public bool $failNextPaymentInsert = false;
        public bool $failNextSessionFinalize = false;
        public bool $failNextHoldRelease = false;
        public int $paymentInsertCalls = 0;
        /** @var array<int, array<string, mixed>> */
        public array $reconciliations = [];
        public int $nextReconciliationId = 900;
        /** @var array<int, string> */
        public array $forUpdateLockLog = [];

        private bool $inTx = false;
        private ?array $txSnapshot = null;
        private int $lastInsertIdVal = 0;

        public function __construct() {}

        public function beginTransaction(): bool
        {
            $this->inTx = true;
            $this->txSnapshot = [
                'sessions' => $this->sessions,
                'attempts' => $this->attempts,
                'holds' => $this->holds,
                'payments' => $this->payments,
                'orders' => $this->orders,
                'orderItems' => $this->orderItems,
                'inventory' => $this->inventory,
                'reservations' => $this->reservations,
                'webhookEvents' => $this->webhookEvents,
                'reconciliations' => $this->reconciliations,
                'auditLogs' => $this->auditLogs,
                'nextSessionId' => $this->nextSessionId,
                'nextPaymentId' => $this->nextPaymentId,
                'nextOrderId' => $this->nextOrderId,
                'nextOrderItemId' => $this->nextOrderItemId,
                'nextReservationId' => $this->nextReservationId,
                'nextWebhookEventId' => $this->nextWebhookEventId,
                'nextReconciliationId' => $this->nextReconciliationId,
            ];
            return true;
        }

        public function commit(): bool
        {
            $this->inTx = false;
            $this->txSnapshot = null;
            return true;
        }

        public function rollBack(): bool
        {
            if ($this->txSnapshot !== null) {
                $this->sessions = $this->txSnapshot['sessions'];
                $this->attempts = $this->txSnapshot['attempts'];
                $this->holds = $this->txSnapshot['holds'];
                $this->payments = $this->txSnapshot['payments'];
                $this->orders = $this->txSnapshot['orders'];
                $this->orderItems = $this->txSnapshot['orderItems'];
                $this->inventory = $this->txSnapshot['inventory'];
                $this->reservations = $this->txSnapshot['reservations'];
                $this->webhookEvents = $this->txSnapshot['webhookEvents'];
                $this->reconciliations = $this->txSnapshot['reconciliations'];
                $this->auditLogs = $this->txSnapshot['auditLogs'];
                $this->nextSessionId = $this->txSnapshot['nextSessionId'];
                $this->nextPaymentId = $this->txSnapshot['nextPaymentId'];
                $this->nextOrderId = $this->txSnapshot['nextOrderId'];
                $this->nextOrderItemId = $this->txSnapshot['nextOrderItemId'];
                $this->nextReservationId = $this->txSnapshot['nextReservationId'];
                $this->nextWebhookEventId = $this->txSnapshot['nextWebhookEventId'];
                $this->nextReconciliationId = $this->txSnapshot['nextReconciliationId'];
            }
            $this->inTx = false;
            $this->txSnapshot = null;
            return true;
        }

        public function inTransaction(): bool
        {
            return $this->inTx;
        }

        public function exec(string $statement): int|false
        {
            return 0;
        }

        public function lastInsertId(?string $name = null): string|false
        {
            return (string)$this->lastInsertIdVal;
        }

        public function prepare(string $query, array $options = []): PDOStatement|false
        {
            return new Phase2FakeStmt($this, $query);
        }

        public function query(string $query, ?int $fetchMode = null, mixed ...$fetchModeArgs): PDOStatement|false
        {
            $stmt = new Phase2FakeStmt($this, $query);
            $stmt->execute([]);
            return $stmt;
        }

        public function seedOrderAttempt(
            int $attemptId = 50,
            int $holdId = 70,
            int $customerId = 42,
            int $buId = 1,
            float $amount = 450.00,
            string $holdExpiresAt = '2026-11-29 06:03:00',
            string $attemptStatus = 'awaiting_payment',
            string $holdStatus = 'active'
        ): void {
            $this->attempts[$attemptId] = [
                'attempt_id' => $attemptId,
                'attempt_token' => str_repeat('a', 64),
                'customer_id' => $customerId,
                'business_unit_id' => $buId,
                'branch_id' => 1,
                'cart_id' => null,
                'payment_channel' => 'online',
                'fulfillment_method' => 'pickup',
                'subtotal_amount' => $amount,
                'delivery_fee' => 0.00,
                'expected_amount' => $amount,
                'delivery_address_line1' => null,
                'delivery_address_line2' => null,
                'delivery_city' => null,
                'delivery_province' => null,
                'delivery_postal_code' => null,
                'notes' => '',
                'attempt_status' => $attemptStatus,
                'order_id' => null,
                'provider_name' => null,
                'provider_session_id' => null,
                'provider_checkout_url' => null,
                'provider_payment_id' => null,
                'failure_reason' => null,
                'created_at' => '2026-11-29 06:00:00',
                'updated_at' => '2026-11-29 06:00:00',
            ];
            $this->holds[$holdId] = [
                'hold_id' => $holdId,
                'attempt_id' => $attemptId,
                'customer_id' => $customerId,
                'business_unit_id' => $buId,
                'hold_status' => $holdStatus,
                'created_at' => '2026-11-29 06:00:00',
                'expires_at' => $holdExpiresAt,
                'released_at' => null,
                'release_reason' => null,
                'converted_at' => null,
                'converted_order_id' => null,
            ];
            $this->holdItems[$holdId] = [
                [
                    'hold_item_id' => $holdId * 10,
                    'inventory_id' => 10,
                    'business_product_id' => 101,
                    'business_unit_id' => $buId,
                    'product_status' => 'active',
                    'product_name' => 'Premium Dog Kibble 2kg',
                    'quantity' => 1,
                    'unit_price' => $amount,
                    'requires_batch_tracking' => 0,
                ],
            ];
        }

        public function runQuery(string $sql, array $params, int &$affected): array
        {
            $norm = preg_replace('/\s+/', ' ', trim($sql)) ?? trim($sql);

            // Track canonical row-lock acquisition order inside active transactions
            if ($this->inTx) {
                if (stripos($norm, 'FOR UPDATE') !== false) {
                    if (stripos($norm, 'FROM inventory WHERE') !== false) {
                        $this->forUpdateLockLog[] = 'inventory';
                    } elseif (stripos($norm, 'FROM checkout_attempt') !== false) {
                        $this->forUpdateLockLog[] = 'checkout_attempt';
                    } elseif (stripos($norm, 'FROM inventory_hold_item') !== false) {
                        $this->forUpdateLockLog[] = 'inventory_hold_item';
                    } elseif (stripos($norm, 'FROM inventory_hold') !== false) {
                        $this->forUpdateLockLog[] = 'inventory_hold';
                    } elseif (stripos($norm, 'FROM online_payment_session') !== false) {
                        $this->forUpdateLockLog[] = 'online_payment_session';
                    } elseif (stripos($norm, 'FROM payment ') !== false || stripos($norm, 'FROM payment WHERE') !== false) {
                        $this->forUpdateLockLog[] = 'payment';
                    }
                } elseif (stripos($norm, 'UPDATE online_payment_session') === 0) {
                    $this->forUpdateLockLog[] = 'online_payment_session';
                }
            }

            // Units::petStoreId()
            if (preg_match('/SELECT business_unit_id FROM business_unit WHERE business_unit_name\s*=\s*\?/i', $norm)) {
                $name = (string)($params[0] ?? '');
                foreach ($this->businessUnits as $bu) {
                    if ($bu['business_unit_name'] === $name && $bu['business_unit_status'] === 'active') {
                        return [['business_unit_id' => $bu['business_unit_id']]];
                    }
                }
                return [];
            }

            // Units::find()
            if (preg_match('/FROM business_unit WHERE business_unit_id\s*=\s*\?/i', $norm)) {
                $id = (int)($params[0] ?? 0);
                return isset($this->businessUnits[$id]) ? [$this->businessUnits[$id]] : [];
            }

            // UTC_TIMESTAMP() helper
            if (stripos($norm, 'SELECT DATE_FORMAT(UTC_TIMESTAMP()') === 0 || stripos($norm, 'SELECT UTC_TIMESTAMP()') === 0) {
                return [['now_utc' => $this->nowUtc]];
            }

            // business_settings lookup (UnitPaymentConfigService & CheckoutHoldService)
            if (preg_match('/FROM business_settings WHERE business_unit_id\s*=\s*\?/i', $norm)) {
                $buId = (int)($params[0] ?? 0);
                return isset($this->businessSettings[$buId]) ? [$this->businessSettings[$buId]] : [];
            }

            // Customer auth status check (Controller::requireCustomer)
            if (stripos($norm, 'FROM user_account ua JOIN customer c ON c.user_account_id=ua.user_account_id') !== false) {
                $uid = (int)($params[0] ?? 0);
                $cid = (int)($params[1] ?? 0);
                if (isset($this->customers[$cid]) && (int)$this->customers[$cid]['user_account_id'] === $uid) {
                    return [[1]];
                }
                return [];
            }

            // Customer user_account lookup
            if (preg_match('/SELECT user_account_id FROM customer WHERE customer_id\s*=\s*\?/i', $norm)) {
                $cid = (int)($params[0] ?? 0);
                return isset($this->customers[$cid]) ? [['user_account_id' => $this->customers[$cid]['user_account_id']]] : [];
            }

            // Cart lookups for OrderController::place() error re-render
            if (stripos($norm, 'FROM shopping_cart') !== false || stripos($norm, 'INSERT INTO shopping_cart') !== false) {
                return [['cart_id' => 1]];
            }
            if (stripos($norm, 'FROM cart_item') !== false) {
                return [];
            }

            // Active hold check for customer + unit
            if (stripos($norm, 'FROM inventory_hold ih JOIN checkout_attempt ca') !== false) {
                return [];
            }

            // Audit::record()
            if (stripos($norm, 'INSERT INTO audit_log') === 0) {
                $this->auditLogs[] = $params;
                $affected = 1;
                return [];
            }

            // INSERT INTO online_payment_session
            if (stripos($norm, 'INSERT INTO online_payment_session') === 0) {
                $id = ++$this->nextSessionId;
                $this->lastInsertIdVal = $id;
                $this->sessions[$id] = [
                    'session_id' => $id,
                    'session_token' => (string)$params[0],
                    'target_type' => 'order_attempt',
                    'attempt_id' => (int)$params[1],
                    'appointment_id' => null,
                    'business_unit_id' => (int)$params[2],
                    'customer_id' => (int)$params[3],
                    'payment_method' => (string)$params[4],
                    'provider_name' => (string)$params[5],
                    'provider_session_id' => (string)$params[6],
                    'provider_payment_id' => null,
                    'amount' => (float)$params[7],
                    'currency' => (string)$params[8],
                    'session_status' => 'pending',
                    'page_loaded_at' => null,
                    'expires_at' => (string)$params[9],
                    'consumed_at' => null,
                    'created_at' => $this->nowUtc,
                    'updated_at' => $this->nowUtc,
                ];
                $affected = 1;
                return [];
            }

            // UPDATE online_payment_session (various mutations)
            if (stripos($norm, 'UPDATE online_payment_session') === 0) {
                $affected = 0;
                // Expire stale pending sessions for attempt
                if (stripos($norm, "WHERE target_type = 'order_attempt' AND attempt_id = ? AND session_status = 'pending' AND expires_at <= UTC_TIMESTAMP()") !== false) {
                    $attemptId = (int)$params[0];
                    foreach ($this->sessions as &$s) {
                        if ($s['attempt_id'] === $attemptId && $s['session_status'] === 'pending' && $s['expires_at'] <= $this->nowUtc) {
                            $s['session_status'] = 'expired';
                            $affected++;
                        }
                    }
                    return [];
                }
                // Expire stale pending sessions for attempt (no expiry filter)
                if (stripos($norm, "SET session_status = 'expired'") !== false && stripos($norm, "WHERE target_type = 'order_attempt' AND attempt_id = ? AND session_status = 'pending'") !== false && stripos($norm, 'expires_at <=') === false) {
                    $attemptId = (int)$params[0];
                    foreach ($this->sessions as &$s) {
                        if ($s['attempt_id'] === $attemptId && $s['session_status'] === 'pending') {
                            $s['session_status'] = 'expired';
                            $affected++;
                        }
                    }
                    return [];
                }
                // releaseHoldInternal sync
                if (stripos($norm, "WHERE target_type = 'order_attempt' AND attempt_id = ? AND session_status = 'pending'") !== false) {
                    $targetStatus = (string)$params[0];
                    $attemptId = (int)$params[2];
                    foreach ($this->sessions as &$s) {
                        if ($s['attempt_id'] === $attemptId && $s['session_status'] === 'pending') {
                            $s['session_status'] = $targetStatus;
                            $affected++;
                        }
                    }
                    return [];
                }
                // Atomic finalize pending -> completed inside capture transaction
                if (stripos($norm, "SET session_status = 'completed', provider_payment_id = ?, consumed_at = ?") !== false) {
                    if ($this->failNextSessionFinalize) {
                        throw new RuntimeException('SQLSTATE[40001]: SimulatedSessionFinalizeFailure');
                    }
                    $provPayId = (string)$params[0];
                    $consumedAt = (string)$params[1];
                    $sid = (int)$params[3];
                    if (isset($this->sessions[$sid]) && $this->sessions[$sid]['session_status'] === 'pending' && $this->sessions[$sid]['consumed_at'] === null) {
                        $this->sessions[$sid]['session_status'] = 'completed';
                        $this->sessions[$sid]['provider_payment_id'] = $provPayId;
                        $this->sessions[$sid]['consumed_at'] = $consumedAt;
                        $affected = 1;
                    }
                    return [];
                }
                // Reconciliation finalize pending -> failed (consumed_at = NULL)
                if (stripos($norm, "SET session_status = 'failed', provider_payment_id = ?, consumed_at = NULL") !== false) {
                    $provPayId = (string)$params[0];
                    $sid = (int)$params[2];
                    if (isset($this->sessions[$sid]) && $this->sessions[$sid]['session_status'] === 'pending' && $this->sessions[$sid]['consumed_at'] === null) {
                        $this->sessions[$sid]['session_status'] = 'failed';
                        $this->sessions[$sid]['provider_payment_id'] = $provPayId;
                        $this->sessions[$sid]['consumed_at'] = null;
                        $affected = 1;
                    }
                    return [];
                }
                // In-place token rotation (lost PHP session token recovery)
                if (stripos($norm, 'SET session_token = ?, updated_at = UTC_TIMESTAMP()') !== false) {
                    $newHash = (string)$params[0];
                    $sid = (int)$params[1];
                    if (
                        isset($this->sessions[$sid])
                        && $this->sessions[$sid]['session_status'] === 'pending'
                        && $this->sessions[$sid]['consumed_at'] === null
                        && $this->sessions[$sid]['expires_at'] > $this->nowUtc
                    ) {
                        $this->sessions[$sid]['session_token'] = $newHash;
                        $this->sessions[$sid]['updated_at'] = $this->nowUtc;
                        $affected = 1;
                    }
                    return [];
                }
                // Mark expired by session_id
                if (stripos($norm, "SET session_status = 'expired'") !== false) {
                    $sid = (int)$params[0];
                    if (isset($this->sessions[$sid]) && $this->sessions[$sid]['session_status'] === 'pending') {
                        $this->sessions[$sid]['session_status'] = 'expired';
                        $affected = 1;
                    }
                    return [];
                }
                // Mark cancelled by session_id
                if (stripos($norm, "SET session_status = 'cancelled'") !== false) {
                    $sid = (int)$params[0];
                    if (isset($this->sessions[$sid]) && $this->sessions[$sid]['session_status'] === 'pending') {
                        $this->sessions[$sid]['session_status'] = 'cancelled';
                        $affected = 1;
                    }
                    return [];
                }
                // page_loaded_at telemetry
                if (stripos($norm, 'SET page_loaded_at = COALESCE(page_loaded_at, UTC_TIMESTAMP())') !== false) {
                    $sid = (int)$params[0];
                    if (isset($this->sessions[$sid]) && $this->sessions[$sid]['session_status'] === 'pending') {
                        $this->sessions[$sid]['page_loaded_at'] ??= $this->nowUtc;
                        $affected = 1;
                    }
                    return [];
                }
                return [];
            }

            // Read-only remembered token validity check
            if (stripos($norm, 'SELECT 1 FROM online_payment_session WHERE target_type = \'order_attempt\' AND attempt_id = ? AND customer_id = ? AND session_token = ?') !== false) {
                $aid = (int)$params[0];
                $cid = (int)$params[1];
                $hash = (string)$params[2];
                foreach ($this->sessions as $s) {
                    if (
                        $s['attempt_id'] === $aid
                        && $s['customer_id'] === $cid
                        && $s['session_token'] === $hash
                        && $s['session_status'] === 'pending'
                        && $s['consumed_at'] === null
                        && $s['expires_at'] > $this->nowUtc
                    ) {
                        return [[1]];
                    }
                }
                return [];
            }

            // Single-table SELECT online_payment_session by session_token (FOR UPDATE inside capture tx)
            if (stripos($norm, 'FROM online_payment_session WHERE session_token = ?') !== false) {
                $hash = (string)$params[0];
                foreach ($this->sessions as $s) {
                    if ($s['session_token'] === $hash) {
                        $s['is_session_expired'] = ($s['expires_at'] <= $this->nowUtc) ? 1 : 0;
                        return [$s];
                    }
                }
                return [];
            }

            // Single-table SELECT pending online_payment_session by attempt_id (token rotation)
            if (stripos($norm, "FROM online_payment_session WHERE target_type = 'order_attempt' AND attempt_id = ? AND session_status = 'pending'") !== false) {
                $aid = (int)$params[0];
                foreach ($this->sessions as $s) {
                    if ($s['attempt_id'] === $aid && $s['session_status'] === 'pending') {
                        $s['is_session_expired'] = ($s['expires_at'] <= $this->nowUtc) ? 1 : 0;
                        return [$s];
                    }
                }
                return [];
            }

            // SELECT online_payment_session by provider_session_id (SimulatedEWalletGateway::verifyPaymentCapture)
            if (stripos($norm, 'FROM online_payment_session WHERE provider_session_id = ?') !== false) {
                $psid = (string)$params[0];
                $pname = (string)$params[1];
                foreach ($this->sessions as $s) {
                    if ($s['provider_session_id'] === $psid && $s['provider_name'] === $pname) {
                        return [$s];
                    }
                }
                return [];
            }

            // Joined SELECT online_payment_session by session_token (load, claim, cancel)
            if (stripos($norm, 'FROM online_payment_session ops') !== false && stripos($norm, 'WHERE ops.session_token = ?') !== false) {
                $hash = (string)$params[0];
                foreach ($this->sessions as $s) {
                    if ($s['session_token'] !== $hash) {
                        continue;
                    }
                    $att = $this->attempts[$s['attempt_id']] ?? null;
                    $hold = null;
                    foreach ($this->holds as $h) {
                        if ($h['attempt_id'] === $s['attempt_id']) {
                            $hold = $h;
                            break;
                        }
                    }
                    $bu = $this->businessUnits[$s['business_unit_id']] ?? ['business_unit_name' => 'Pet Store'];
                    $secRem = max(0, strtotime($s['expires_at'] . ' UTC') - strtotime($this->nowUtc . ' UTC'));
                    return [[
                        'session_id' => $s['session_id'],
                        'target_type' => $s['target_type'],
                        'attempt_id' => $s['attempt_id'],
                        'business_unit_id' => $s['business_unit_id'],
                        'customer_id' => $s['customer_id'],
                        'payment_method' => $s['payment_method'],
                        'provider_name' => $s['provider_name'],
                        'provider_session_id' => $s['provider_session_id'],
                        'provider_payment_id' => $s['provider_payment_id'],
                        'amount' => $s['amount'],
                        'currency' => $s['currency'],
                        'session_status' => $s['session_status'],
                        'page_loaded_at' => $s['page_loaded_at'],
                        'expires_at' => $s['expires_at'],
                        'consumed_at' => $s['consumed_at'],
                        'is_session_expired' => ($s['expires_at'] <= $this->nowUtc) ? 1 : 0,
                        'seconds_remaining' => $secRem,
                        'attempt_token' => $att['attempt_token'] ?? '',
                        'attempt_customer_id' => $att['customer_id'] ?? null,
                        'attempt_business_unit_id' => $att['business_unit_id'] ?? null,
                        'fulfillment_method' => $att['fulfillment_method'] ?? 'pickup',
                        'subtotal_amount' => $att['subtotal_amount'] ?? $s['amount'],
                        'delivery_fee' => $att['delivery_fee'] ?? 0.0,
                        'expected_amount' => $att['expected_amount'] ?? $s['amount'],
                        'attempt_status' => $att['attempt_status'] ?? '',
                        'order_id' => $att['order_id'] ?? null,
                        'hold_id' => $hold['hold_id'] ?? null,
                        'hold_status' => $hold['hold_status'] ?? null,
                        'hold_expires_at' => $hold['expires_at'] ?? null,
                        'is_hold_expired' => ($hold !== null && $hold['expires_at'] <= $this->nowUtc) ? 1 : 0,
                        'business_unit_name' => $bu['business_unit_name'],
                    ]];
                }
                return [];
            }

            // Hold items lookup (loadHoldInventoryIdsForAttempt, loadHoldInventoryIdsByHoldId, and holdItems by hold_id)
            if (stripos($norm, 'SELECT DISTINCT ihi.inventory_id, bp.requires_batch_tracking FROM inventory_hold_item ihi') !== false) {
                $attemptId = (int)($params[0] ?? 0);
                foreach ($this->holds as $h) {
                    if ($h['attempt_id'] === $attemptId) {
                        return $this->holdItems[$h['hold_id']] ?? [];
                    }
                }
                return [];
            }
            if (stripos($norm, 'SELECT DISTINCT inventory_id FROM inventory_hold_item WHERE hold_id = ?') !== false) {
                $holdId = (int)($params[0] ?? 0);
                $out = [];
                foreach ($this->holdItems[$holdId] ?? [] as $it) {
                    $out[] = ['inventory_id' => (int)$it['inventory_id']];
                }
                return $out;
            }
            if (stripos($norm, 'FROM inventory_hold_item ihi') !== false) {
                $holdId = (int)($params[0] ?? 0);
                return $this->holdItems[$holdId] ?? [];
            }

            // Locate / lock checkout_attempt (CheckoutHoldService::handleVerifiedPaymentCapture)
            if (preg_match('/SELECT \* FROM checkout_attempt WHERE attempt_id\s*=\s*\?/i', $norm)) {
                $aid = (int)($params[0] ?? 0);
                return isset($this->attempts[$aid]) ? [$this->attempts[$aid]] : [];
            }
            if (preg_match('/SELECT \* FROM checkout_attempt WHERE attempt_token\s*=\s*\?/i', $norm)) {
                $tok = (string)($params[0] ?? '');
                foreach ($this->attempts as $a) {
                    if ($a['attempt_token'] === $tok) {
                        return [$a];
                    }
                }
                return [];
            }

            // Lock inventory rows
            if (stripos($norm, 'FROM inventory WHERE inventory_id IN') !== false) {
                $rows = [];
                foreach ($params as $id) {
                    $iid = (int)$id;
                    if (isset($this->inventory[$iid])) {
                        $rows[] = $this->inventory[$iid];
                    }
                }
                return $rows;
            }

            // Lock inventory_hold by attempt_id
            if (stripos($norm, 'FROM inventory_hold WHERE attempt_id = ? FOR UPDATE') !== false) {
                $aid = (int)($params[0] ?? 0);
                foreach ($this->holds as $h) {
                    if ($h['attempt_id'] === $aid) {
                        $h['is_unexpired'] = ($h['expires_at'] > $this->nowUtc) ? 1 : 0;
                        return [$h];
                    }
                }
                return [];
            }

            // Active held quantities for other holds
            if (stripos($norm, 'SUM(ihi.quantity) AS held_qty') !== false) {
                return [];
            }

            // Webhook event deduplication
            if (stripos($norm, 'INSERT IGNORE INTO payment_webhook_event') === 0) {
                $key = (string)$params[0] . '|' . (string)$params[1];
                if (isset($this->webhookEvents[$key])) {
                    $affected = 0;
                    return [];
                }
                $eid = ++$this->nextWebhookEventId;
                $this->lastInsertIdVal = $eid;
                $this->webhookEvents[$key] = ['event_id' => $eid];
                $affected = 1;
                return [];
            }
            if (stripos($norm, 'UPDATE payment_webhook_event') === 0) {
                $affected = 1;
                return [];
            }

            // Duplicate provider payment check
            if (stripos($norm, 'FROM payment WHERE provider_name = ? AND provider_payment_id = ?') !== false) {
                $pn = (string)$params[0];
                $ppid = (string)$params[1];
                foreach ($this->payments as $p) {
                    if ($p['provider_name'] === $pn && $p['provider_payment_id'] === $ppid && in_array($p['payment_status'], ['completed', 'refunded'], true)) {
                        return [$p];
                    }
                }
                return [];
            }

            // INSERT INTO customer_order
            if (stripos($norm, 'INSERT INTO customer_order') === 0) {
                $oid = ++$this->nextOrderId;
                $this->lastInsertIdVal = $oid;
                $this->orders[$oid] = ['order_id' => $oid, 'customer_id' => (int)$params[0], 'business_unit_id' => (int)$params[1], 'total_amount' => (float)$params[4]];
                $affected = 1;
                return [];
            }

            // INSERT INTO order_item
            if (stripos($norm, 'INSERT INTO order_item') === 0) {
                $oiid = ++$this->nextOrderItemId;
                $this->lastInsertIdVal = $oiid;
                $this->orderItems[$oiid] = ['order_item_id' => $oiid, 'order_id' => (int)$params[0], 'business_product_id' => (int)$params[1], 'quantity' => (int)$params[2]];
                $affected = 1;
                return [];
            }

            // INSERT INTO inventory_reservation
            if (stripos($norm, 'INSERT INTO inventory_reservation') === 0) {
                $rid = ++$this->nextReservationId;
                $this->lastInsertIdVal = $rid;
                $this->reservations[$rid] = ['reservation_id' => $rid, 'order_item_id' => (int)$params[0], 'inventory_id' => (int)$params[1], 'reserved_quantity' => (int)$params[3]];
                $affected = 1;
                return [];
            }

            // UPDATE inventory SET committed = committed + ?
            if (stripos($norm, 'UPDATE inventory SET committed = committed + ?') === 0) {
                $delta = (int)$params[0];
                $iid = (int)$params[1];
                if (isset($this->inventory[$iid])) {
                    $this->inventory[$iid]['committed'] += $delta;
                    $affected = 1;
                }
                return [];
            }

            // UPDATE inventory_hold SET hold_status = 'converted'
            if (stripos($norm, "UPDATE inventory_hold SET hold_status = 'converted'") === 0) {
                $hid = (int)$params[3];
                if (isset($this->holds[$hid])) {
                    $this->holds[$hid]['hold_status'] = 'converted';
                    $this->holds[$hid]['converted_at'] = (string)$params[0];
                    $this->holds[$hid]['converted_order_id'] = (int)$params[1];
                    $affected = 1;
                }
                return [];
            }

            // UPDATE checkout_attempt SET attempt_status = 'completed'
            if (stripos($norm, "UPDATE checkout_attempt SET attempt_status = 'completed'") === 0) {
                $aid = (int)$params[5];
                if (isset($this->attempts[$aid])) {
                    $this->attempts[$aid]['attempt_status'] = 'completed';
                    $this->attempts[$aid]['order_id'] = (int)$params[0];
                    $this->attempts[$aid]['provider_name'] = (string)$params[1];
                    $this->attempts[$aid]['provider_payment_id'] = (string)$params[2];
                    $affected = 1;
                }
                return [];
            }

            // Existing completed payment check
            if (stripos($norm, "FROM payment WHERE attempt_id = ? AND payment_type = 'payment' AND payment_status = 'completed'") !== false) {
                $attemptId = (int)$params[0];
                foreach ($this->payments as $p) {
                    if ($p['attempt_id'] === $attemptId && $p['payment_type'] === 'payment' && $p['payment_status'] === 'completed') {
                        return [$p];
                    }
                }
                return [];
            }

            // getAttemptDetailsForCustomer query (OrderController::checkoutSession)
            if (stripos($norm, 'FROM checkout_attempt ca JOIN business_unit bu ON bu.business_unit_id = ca.business_unit_id LEFT JOIN inventory_hold ih') !== false) {
                $attId = (int)$params[0];
                $cid = (int)$params[1];
                $att = $this->attempts[$attId] ?? null;
                if (!$att || $att['customer_id'] !== $cid) {
                    return [];
                }
                $hold = null;
                foreach ($this->holds as $h) {
                    if ($h['attempt_id'] === $attId) {
                        $hold = $h;
                        break;
                    }
                }
                $bu = $this->businessUnits[$att['business_unit_id']] ?? ['business_unit_name' => 'Pet Store'];
                $isActive = ($hold !== null && $hold['hold_status'] === 'active' && $hold['expires_at'] > $this->nowUtc) ? 1 : 0;
                $secRem = $hold !== null ? max(0, strtotime($hold['expires_at'] . ' UTC') - strtotime($this->nowUtc . ' UTC')) : 0;
                return [$att + [
                    'business_unit_name' => $bu['business_unit_name'],
                    'hold_id' => $hold['hold_id'] ?? null,
                    'hold_status' => $hold['hold_status'] ?? null,
                    'hold_created_at' => $hold['created_at'] ?? null,
                    'hold_expires_at' => $hold['expires_at'] ?? null,
                    'hold_converted_at' => $hold['converted_at'] ?? null,
                    'hold_released_at' => $hold['released_at'] ?? null,
                    'release_reason' => $hold['release_reason'] ?? null,
                    'is_hold_currently_active' => $isActive,
                    'seconds_remaining' => $secRem,
                ]];
            }

            // cancelActiveHoldByCustomer queries
            if (stripos($norm, 'FROM checkout_attempt ca LEFT JOIN inventory_hold ih ON ih.attempt_id = ca.attempt_id WHERE ca.attempt_id = ? AND ca.customer_id = ?') !== false) {
                $attId = (int)$params[0];
                $cid = (int)$params[1];
                $att = $this->attempts[$attId] ?? null;
                if (!$att || $att['customer_id'] !== $cid) {
                    return [];
                }
                $hold = null;
                foreach ($this->holds as $h) {
                    if ($h['attempt_id'] === $attId) {
                        $hold = $h;
                        break;
                    }
                }
                return [[
                    'attempt_id' => $att['attempt_id'],
                    'business_unit_id' => $att['business_unit_id'],
                    'attempt_status' => $att['attempt_status'],
                    'hold_id' => $hold['hold_id'] ?? null,
                    'hold_status' => $hold['hold_status'] ?? null,
                ]];
            }

            // releaseHoldInternal queries
            if (stripos($norm, 'SELECT attempt_id FROM inventory_hold WHERE hold_id = ?') !== false) {
                $hid = (int)$params[0];
                return isset($this->holds[$hid]) ? [['attempt_id' => $this->holds[$hid]['attempt_id']]] : [];
            }
            if (stripos($norm, 'SELECT attempt_id, attempt_status FROM checkout_attempt WHERE attempt_id = ? FOR UPDATE') !== false) {
                $aid = (int)$params[0];
                return isset($this->attempts[$aid]) ? [['attempt_id' => $aid, 'attempt_status' => $this->attempts[$aid]['attempt_status']]] : [];
            }
            if (stripos($norm, 'FROM inventory_hold WHERE hold_id = ? FOR UPDATE') !== false) {
                $hid = (int)$params[0];
                if (!isset($this->holds[$hid])) {
                    return [];
                }
                $h = $this->holds[$hid];
                $h['is_expired_now'] = ($h['expires_at'] <= $this->nowUtc) ? 1 : 0;
                return [$h];
            }
            if (stripos($norm, 'UPDATE inventory_hold SET hold_status = ?') === 0) {
                if ($this->failNextHoldRelease) {
                    throw new RuntimeException('SQLSTATE[HY000]: SecretHoldReleaseFailure');
                }
                $hid = (int)$params[3];
                if (isset($this->holds[$hid]) && $this->holds[$hid]['hold_status'] === 'active') {
                    $this->holds[$hid]['hold_status'] = (string)$params[0];
                    $this->holds[$hid]['released_at'] = (string)$params[1];
                    $this->holds[$hid]['release_reason'] = (string)$params[2];
                    $affected = 1;
                }
                return [];
            }
            if (stripos($norm, "UPDATE inventory_hold SET hold_status = 'expired'") === 0) {
                $hid = (int)$params[1];
                if (isset($this->holds[$hid]) && $this->holds[$hid]['hold_status'] === 'active') {
                    $this->holds[$hid]['hold_status'] = 'expired';
                    $this->holds[$hid]['released_at'] = (string)$params[0];
                    $affected = 1;
                }
                return [];
            }
            if (stripos($norm, "UPDATE checkout_attempt SET attempt_status = 'reconciliation_required'") === 0) {
                $aid = (int)$params[4];
                if (isset($this->attempts[$aid])) {
                    $this->attempts[$aid]['attempt_status'] = 'reconciliation_required';
                    $this->attempts[$aid]['provider_name'] = (string)$params[0];
                    $this->attempts[$aid]['provider_payment_id'] = (string)$params[1];
                    $this->attempts[$aid]['failure_reason'] = (string)$params[2];
                    $affected = 1;
                }
                return [];
            }
            if (stripos($norm, 'INSERT INTO payment_reconciliation') === 0) {
                $rid = ++$this->nextReconciliationId;
                $this->lastInsertIdVal = $rid;
                $this->reconciliations[$rid] = [
                    'reconciliation_id' => $rid,
                    'attempt_id' => (int)$params[0],
                    'hold_id' => (int)$params[1],
                    'payment_id' => (int)$params[2],
                ];
                $affected = 1;
                return [];
            }
            if (stripos($norm, 'SELECT reconciliation_id FROM payment_reconciliation WHERE attempt_id = ?') !== false) {
                $aid = (int)$params[0];
                foreach ($this->reconciliations as $rec) {
                    if ($rec['attempt_id'] === $aid) {
                        return [['reconciliation_id' => $rec['reconciliation_id']]];
                    }
                }
                return [];
            }
            if (stripos($norm, 'UPDATE checkout_attempt SET attempt_status = ?') === 0) {
                $aid = (int)$params[3];
                if (isset($this->attempts[$aid])) {
                    $this->attempts[$aid]['attempt_status'] = (string)$params[0];
                    $this->attempts[$aid]['failure_reason'] ??= (string)$params[1];
                    $affected = 1;
                }
                return [];
            }

            // Capture simulation support (payment insert check)
            if (stripos($norm, 'INSERT INTO payment') === 0) {
                $this->paymentInsertCalls++;
                if ($this->failNextPaymentInsert) {
                    throw new RuntimeException('SQLSTATE[HY000]: SecretDBDetail_SimulatedFailure');
                }
                $pid = ++$this->nextPaymentId;
                $this->lastInsertIdVal = $pid;
                $isNullOrder = stripos($norm, 'VALUES (NULL,') !== false;
                if ($isNullOrder) {
                    $this->payments[$pid] = [
                        'payment_id' => $pid,
                        'order_id' => null,
                        'attempt_id' => (int)$params[0],
                        'payment_type' => 'payment',
                        'amount' => (float)$params[1],
                        'payment_method' => (string)$params[2],
                        'payment_status' => 'completed',
                        'provider_name' => (string)$params[3],
                        'provider_payment_id' => (string)$params[4],
                        'collection_channel' => 'online_gateway',
                        'collected_by_employee_id' => null,
                        'collected_at' => $this->nowUtc,
                    ];
                } else {
                    $this->payments[$pid] = [
                        'payment_id' => $pid,
                        'order_id' => (int)$params[0],
                        'attempt_id' => (int)$params[1],
                        'payment_type' => 'payment',
                        'amount' => (float)$params[2],
                        'payment_method' => (string)$params[3],
                        'payment_status' => 'completed',
                        'provider_name' => (string)$params[4],
                        'provider_payment_id' => (string)$params[5],
                        'collection_channel' => 'online_gateway',
                        'collected_by_employee_id' => null,
                        'collected_at' => (string)($params[6] ?? $this->nowUtc),
                    ];
                }
                $affected = 1;
                return [];
            }

            return [];
        }
    }

    function injectFakeDb(PDO $pdo): void
    {
        $ref = new ReflectionProperty(Database::class, 'pdo');
        $ref->setValue(null, $pdo);
    }

    function resetUnitsCache(): void
    {
        // Units::petStoreId() queries business_unit dynamically through Database::pdo().
    }

    function renderViewFile(string $relativeView, array $data): string
    {
        extract($data, EXTR_SKIP);
        ob_start();
        require APP_ROOT . '/app/Views/' . $relativeView . '.php';
        return (string)ob_get_clean();
    }

    // -----------------------------------------------------------------------
    // 1. Router::dispatch() {token} string dispatch vs numeric {id}
    // -----------------------------------------------------------------------
    test('Router dispatches {token} as 64-hex string and keeps {id} as int', static function (): void {
        \App\Controllers\Phase2RouterProbeController::$calls = [];
        $router = new Router();
        $router->get('/payments/simulate/{token}', 'Phase2RouterProbeController', 'showToken');
        $router->get('/orders/{id}', 'Phase2RouterProbeController', 'showOrder');

        $token = bin2hex(random_bytes(32));
        $router->dispatch('/payments/simulate/' . $token, 'GET');
        $router->dispatch('/orders/42', 'GET');

        assertSame(2, count(\App\Controllers\Phase2RouterProbeController::$calls), 'Expected 2 dispatched routes');
        assertSame(['showToken', $token, 'string'], \App\Controllers\Phase2RouterProbeController::$calls[0], 'Token must dispatch intact as string');
        assertSame(['showOrder', 42, 'integer'], \App\Controllers\Phase2RouterProbeController::$calls[1], 'Numeric ID must dispatch as integer');
    });

    // -----------------------------------------------------------------------
    // 2. SimulatedEWalletGateway: disabled wallet, non-Pet-Store rejection,
    //    distinct providers, SHA-256 token hashing, zero raw-token persistence
    // -----------------------------------------------------------------------
    test('SimulatedEWalletGateway rejects disabled wallet and non-Pet-Store unit', static function (): void {
        $db = new Phase2FakePdo();
        injectFakeDb($db);
        resetUnitsCache();

        $cfg = new UnitPaymentConfigService($db);
        $gcashGw = new SimulatedEWalletGateway($db, 'gcash', $cfg);

        // Disabled GCash on Pet Store
        $threw = false;
        try {
            $gcashGw->createCheckoutSession([
                'attempt_id' => 50,
                'business_unit_id' => 1,
                'customer_id' => 42,
                'amount' => 450.00,
                'currency' => 'PHP',
                'expires_at_utc' => '2026-11-29 06:03:00',
            ]);
        } catch (RuntimeException $e) {
            $threw = str_contains($e->getMessage(), 'disabled');
        }
        assertTrue($threw, 'Disabled GCash must throw RuntimeException');
        assertSame(0, count($db->sessions), 'Disabled wallet must not insert online_payment_session');

        // Enabled GCash on Vet Clinic (Unit 2) must be rejected by Pet Store order gateway
        $threwNonPetStore = false;
        try {
            $gcashGw->createCheckoutSession([
                'attempt_id' => 51,
                'business_unit_id' => 2,
                'customer_id' => 42,
                'amount' => 450.00,
                'currency' => 'PHP',
                'expires_at_utc' => '2026-11-29 06:03:00',
            ]);
        } catch (RuntimeException $e) {
            $threwNonPetStore = str_contains($e->getMessage(), 'Pet Store');
        }
        assertTrue($threwNonPetStore, 'Non-Pet-Store unit must be rejected by Phase 2 order checkout gateway');
        assertSame(0, count($db->sessions), 'Non-Pet-Store attempt must not insert session');
    });

    test('SimulatedEWalletGateway stores only SHA-256 hash, uses distinct provider names, and makes no external calls', static function (): void {
        $db = new Phase2FakePdo();
        $db->businessSettings[1]['gcash_enabled'] = 1;
        $db->businessSettings[1]['maya_enabled'] = 1;
        injectFakeDb($db);
        resetUnitsCache();

        $cfg = new UnitPaymentConfigService($db);

        $gcashGw = new SimulatedEWalletGateway($db, 'gcash', $cfg);
        $gcashRes = $gcashGw->createCheckoutSession([
            'attempt_id' => 50,
            'business_unit_id' => 1,
            'customer_id' => 42,
            'amount' => 450.00,
            'currency' => 'PHP',
            'expires_at_utc' => '2026-11-29 06:03:00',
        ]);

        assertSame('simulated_gcash', $gcashRes['provider_name'], 'GCash provider must be simulated_gcash');
        assertTrue($gcashRes['skip_persisting_checkout_url'] === true, 'Must instruct CheckoutHoldService not to persist raw URL');
        $rawGcashToken = $gcashRes['raw_session_token'];
        assertTrue(SimulatedOrderPaymentService::isValidRawToken($rawGcashToken), 'Raw token must be 64-hex CSPRNG');
        assertSame('/payments/simulate/' . $rawGcashToken, $gcashRes['checkout_url'], 'Checkout URL must point to simulation route');

        $storedGcash = reset($db->sessions);
        assertSame(hash('sha256', $rawGcashToken), $storedGcash['session_token'], 'DB must store SHA-256 hash of token');
        assertTrue($storedGcash['session_token'] !== $rawGcashToken, 'Raw token must never be stored in DB');
        assertSame('gcash', $storedGcash['payment_method'], 'Stored payment_method must be gcash');
        assertSame('simulated_gcash', $storedGcash['provider_name'], 'Stored provider_name must be simulated_gcash');

        // Confirm raw token is not in audit logs
        $auditDump = json_encode($db->auditLogs);
        assertTrue(!str_contains((string)$auditDump, $rawGcashToken), 'Audit logs must never include raw token');

        // Verify Maya uses distinct simulated_maya provider
        $mayaGw = new SimulatedEWalletGateway($db, 'maya', $cfg);
        $mayaRes = $mayaGw->createCheckoutSession([
            'attempt_id' => 51,
            'business_unit_id' => 1,
            'customer_id' => 42,
            'amount' => 299.50,
            'currency' => 'PHP',
            'expires_at_utc' => '2026-11-29 06:03:00',
        ]);
        assertSame('simulated_maya', $mayaRes['provider_name'], 'Maya provider must be simulated_maya');
        assertTrue($mayaRes['raw_session_token'] !== $rawGcashToken, 'Each session must have a unique token');

        // Verify local-only capture verification & webhook rejection
        $verified = $gcashGw->verifyPaymentCapture($gcashRes['provider_session_id']);
        assertSame('pending', $verified['status'], 'Uncompleted session must verify as pending locally');
        $webhookRejected = false;
        try {
            $gcashGw->parseAndVerifyWebhook('{}', []);
        } catch (RuntimeException $e) {
            $webhookRejected = str_contains($e->getMessage(), 'external webhooks');
        }
        assertTrue($webhookRejected, 'Simulated gateway must reject external webhooks locally');
    });

    // -----------------------------------------------------------------------
    // 3. SimulatedOrderPaymentService::loadSessionForCustomer() (GET)
    // -----------------------------------------------------------------------
    test('GET loadSessionForCustomer enforces ownership, target, amount, expiry, wallet toggle, and never captures', static function (): void {
        $db = new Phase2FakePdo();
        $db->businessSettings[1]['gcash_enabled'] = 1;
        $db->seedOrderAttempt(50, 70, 42, 1, 450.00, '2026-11-29 06:03:00');
        injectFakeDb($db);
        resetUnitsCache();

        $cfg = new UnitPaymentConfigService($db);
        $holdService = new CheckoutHoldService($db);
        $gw = new SimulatedEWalletGateway($db, 'gcash', $cfg);
        $created = $gw->createCheckoutSession([
            'attempt_id' => 50,
            'business_unit_id' => 1,
            'customer_id' => 42,
            'amount' => 450.00,
            'currency' => 'PHP',
            'expires_at_utc' => '2026-11-29 06:03:00',
        ]);
        $rawToken = $created['raw_session_token'];
        $service = new SimulatedOrderPaymentService($db, $cfg, $holdService);

        // Invalid token format -> 404
        $badFmt = $service->loadSessionForCustomer('not-a-valid-token', 42);
        assertSame(404, $badFmt['status'], 'Malformed token must return 404');

        // Unknown valid-format token -> 404
        $unknown = $service->loadSessionForCustomer(str_repeat('f', 64), 42);
        assertSame(404, $unknown['status'], 'Unknown token must return 404');

        // Wrong customer -> 403
        $wrongOwner = $service->loadSessionForCustomer($rawToken, 99);
        assertSame(403, $wrongOwner['status'], 'Different customer must receive 403');
        assertSame('forbidden', $wrongOwner['state'], 'Wrong customer state must be forbidden');

        // Owner loads valid pending session -> 200 pending, records page_loaded_at, zero captures
        $loaded = $service->loadSessionForCustomer($rawToken, 42);
        assertSame(200, $loaded['status'], 'Owner GET must return 200');
        assertSame('pending', $loaded['state'], 'Active session must load as pending');
        assertSame('GCash (Simulated)', $loaded['session']['method_label'], 'Method label must identify GCash (Simulated)');
        assertSame(0, $db->paymentInsertCalls, 'GET must never trigger payment capture');
        $sid = array_key_first($db->sessions);
        assertTrue($db->sessions[$sid]['page_loaded_at'] !== null, 'GET should record page_loaded_at');
        assertSame('pending', $db->sessions[$sid]['session_status'], 'GET must leave session pending');

        // Amount mismatch -> 422
        $db->attempts[50]['expected_amount'] = 999.00;
        $mismatch = $service->loadSessionForCustomer($rawToken, 42);
        assertSame(422, $mismatch['status'], 'Amount mismatch must return 422');
        $db->attempts[50]['expected_amount'] = 450.00;

        // Wallet disabled after session creation -> disabled state
        $db->businessSettings[1]['gcash_enabled'] = 0;
        $disabled = $service->loadSessionForCustomer($rawToken, 42);
        assertSame('disabled', $disabled['state'], 'Disabling wallet must block pending session');
        $db->businessSettings[1]['gcash_enabled'] = 1;

        // Server-side UTC expiration -> transitions pending to expired
        $db->nowUtc = '2026-11-29 06:04:00';
        $expired = $service->loadSessionForCustomer($rawToken, 42);
        assertSame('expired', $expired['state'], 'Past UTC expiry must return expired');
        assertSame('expired', $db->sessions[$sid]['session_status'], 'Expired GET must normalize session_status to expired');
        assertSame(0, $db->paymentInsertCalls, 'Expired GET must never trigger capture');
    });

    // -----------------------------------------------------------------------
    // 4. SimulatedOrderPaymentService::completeSessionByCustomer()
    // -----------------------------------------------------------------------
    test('POST completeSessionByCustomer enforces ownership, expiry, wallet toggle, atomic single-capture, and replay protection', static function (): void {
        $db = new Phase2FakePdo();
        $db->businessSettings[1]['gcash_enabled'] = 1;
        $db->seedOrderAttempt(50, 70, 42, 1, 450.00, '2026-11-29 06:03:00');
        injectFakeDb($db);
        resetUnitsCache();

        $cfg = new UnitPaymentConfigService($db);
        $holdService = new CheckoutHoldService($db);
        $gw = new SimulatedEWalletGateway($db, 'gcash', $cfg);
        $created = $gw->createCheckoutSession([
            'attempt_id' => 50,
            'business_unit_id' => 1,
            'customer_id' => 42,
            'amount' => 450.00,
            'currency' => 'PHP',
            'expires_at_utc' => '2026-11-29 06:03:00',
        ]);
        $rawToken = $created['raw_session_token'];
        $service = new SimulatedOrderPaymentService($db, $cfg, $holdService);

        // Wrong customer cannot complete
        $forbid = $service->completeSessionByCustomer($rawToken, 99, 990);
        assertSame(403, $forbid['status'], 'Wrong customer completion must return 403');
        assertSame(0, $db->paymentInsertCalls, 'Wrong customer must not invoke capture');

        // Wallet disabled blocks completion
        $db->businessSettings[1]['gcash_enabled'] = 0;
        $dis = $service->completeSessionByCustomer($rawToken, 42, 420);
        assertSame(422, $dis['status'], 'Disabled wallet must return 422 on completion');
        assertSame(0, $db->paymentInsertCalls, 'Disabled wallet must not invoke capture');
        $db->businessSettings[1]['gcash_enabled'] = 1;

        // First valid completion succeeds atomically through REAL CheckoutHoldService::handleVerifiedPaymentCapture()
        $ok = $service->completeSessionByCustomer($rawToken, 42, 420);
        assertTrue($ok['ok'] === true, 'Valid explicit completion must succeed');
        assertSame(501, $ok['order_id'], 'Must return created order_id');
        assertSame('gcash', $ok['payment_method'], 'Must record payment_method = gcash');
        assertSame('simulated_gcash', $ok['provider_name'], 'Must record provider_name = simulated_gcash');
        assertSame(1, $db->paymentInsertCalls, 'Capture must insert payment exactly once');
        assertSame(1, $db->inventory[10]['committed'], 'Stock must be committed via real OrderReservationService');
        assertSame('converted', $db->holds[70]['hold_status'], 'Hold must transition to converted');
        assertSame('completed', $db->attempts[50]['attempt_status'], 'Attempt must transition to completed');

        // Verify payment row recorded with online_gateway and NULL employee
        $paymentRow = reset($db->payments);
        assertSame('online_gateway', $paymentRow['collection_channel'], 'Simulated payment must use online_gateway channel');
        assertSame(null, $paymentRow['collected_by_employee_id'], 'Online payment must have NULL collected_by_employee_id');
        assertTrue(!empty($paymentRow['collected_at']), 'Online payment must record collected_at');
        assertSame('simulated_gcash', $paymentRow['provider_name'], 'Payment row must store simulated_gcash');

        // Second (duplicate/replay) completion must return 409 already_completed and NEVER capture twice
        $replay = $service->completeSessionByCustomer($rawToken, 42, 420);
        assertTrue($replay['ok'] === false, 'Replay completion must not succeed a second time');
        assertSame(409, $replay['status'], 'Replay must return 409');
        assertSame('already_completed', $replay['state'], 'Replay state must be already_completed');
        assertSame(501, $replay['order_id'], 'Replay must resolve existing order_id');
        assertSame(1, $db->paymentInsertCalls, 'Replay must never invoke capture again');

        // Even a fresh pending session row for an already-paid attempt must be blocked by completed payment check
        $secondCreated = $gw->createCheckoutSession([
            'attempt_id' => 50,
            'business_unit_id' => 1,
            'customer_id' => 42,
            'amount' => 450.00,
            'currency' => 'PHP',
            'expires_at_utc' => '2026-11-29 06:03:00',
        ]);
        $secondAttempt = $service->completeSessionByCustomer($secondCreated['raw_session_token'], 42, 420);
        assertSame(409, $secondAttempt['status'], 'Second session for already-paid attempt must return 409');
        assertSame('already_completed', $secondAttempt['state'], 'Second session must report already_completed');
        assertSame(1, $db->paymentInsertCalls, 'Existing completed payment must prevent double capture');
    });

    test('POST completeSessionByCustomer rejects expired session with 410 and rolls back atomically on capture failure with safe recovery', static function (): void {
        $db = new Phase2FakePdo();
        $db->businessSettings[1]['maya_enabled'] = 1;
        $db->seedOrderAttempt(60, 80, 42, 1, 320.00, '2026-11-29 06:03:00');
        injectFakeDb($db);
        resetUnitsCache();

        $cfg = new UnitPaymentConfigService($db);
        $holdService = new CheckoutHoldService($db);
        $gw = new SimulatedEWalletGateway($db, 'maya', $cfg);
        $created = $gw->createCheckoutSession([
            'attempt_id' => 60,
            'business_unit_id' => 1,
            'customer_id' => 42,
            'amount' => 320.00,
            'currency' => 'PHP',
            'expires_at_utc' => '2026-11-29 06:03:00',
        ]);
        $rawToken = $created['raw_session_token'];
        $service = new SimulatedOrderPaymentService($db, $cfg, $holdService);

        // Expired session -> 410
        $db->nowUtc = '2026-11-29 06:05:00';
        $expRes = $service->completeSessionByCustomer($rawToken, 42, 420);
        assertSame(410, $expRes['status'], 'Expired session completion must return 410');
        assertSame('expired', $expRes['state'], 'Expired session state must be expired');
        assertSame(0, $db->paymentInsertCalls, 'Expired session must never invoke capture');

        // Fresh attempt where INSERT INTO payment throws inside real CheckoutHoldService:
        // single atomic transaction rolls back completely -> session remains pending (NEVER falsely completed),
        // consumed_at remains NULL, zero orders/payments/reservations, and retry succeeds cleanly without duplicates.
        $db->nowUtc = '2026-11-29 06:00:00';
        $db->seedOrderAttempt(61, 81, 42, 1, 320.00, '2026-11-29 06:03:00');
        $created2 = $gw->createCheckoutSession([
            'attempt_id' => 61,
            'business_unit_id' => 1,
            'customer_id' => 42,
            'amount' => 320.00,
            'currency' => 'PHP',
            'expires_at_utc' => '2026-11-29 06:03:00',
        ]);
        $db->failNextPaymentInsert = true;
        $failRes = $service->completeSessionByCustomer($created2['raw_session_token'], 42, 420);
        assertSame(500, $failRes['status'], 'Capture exception must return 500');
        assertSame('failed', $failRes['state'], 'Capture exception must report state=failed');
        assertTrue(!str_contains((string)$failRes['error'], 'SQLSTATE'), 'Must never leak SQLSTATE');
        assertTrue(!str_contains((string)$failRes['error'], 'SecretDBDetail'), 'Must never leak internal exception text');
        assertSame(0, count($db->orders), 'Rolled-back capture must leave zero orders');
        assertSame(0, count($db->payments), 'Rolled-back capture must leave zero payments');
        assertSame(0, count($db->reservations), 'Rolled-back capture must leave zero inventory reservations');
        assertSame(0, $db->inventory[10]['committed'], 'Rolled-back capture must leave committed inventory unchanged');
        assertSame('active', $db->holds[81]['hold_status'], 'Rolled-back capture must preserve active hold');
        assertSame('awaiting_payment', $db->attempts[61]['attempt_status'], 'Rolled-back capture must preserve awaiting_payment attempt');

        // Confirm session stayed pending with NULL consumed_at & NULL provider_payment_id (never prematurely completed)
        $lastSession = end($db->sessions);
        assertSame('pending', $lastSession['session_status'], 'Interrupted capture must leave session pending for safe recovery');
        assertSame(null, $lastSession['consumed_at'], 'Interrupted capture must leave consumed_at NULL');
        assertSame(null, $lastSession['provider_payment_id'], 'Interrupted capture must leave provider_payment_id NULL');

        // Safe recovery retry succeeds cleanly and creates exactly one order, payment, and reservation
        $db->failNextPaymentInsert = false;
        $recovered = $service->completeSessionByCustomer($created2['raw_session_token'], 42, 420);
        assertTrue($recovered['ok'] === true, 'Retry after interrupted capture must recover cleanly');
        assertSame(200, $recovered['status'], 'Recovered completion must return 200');
        assertSame('completed', $recovered['state'], 'Recovered completion must return completed');
        assertSame(1, count($db->orders), 'Recovery must create exactly 1 order');
        assertSame(1, count($db->payments), 'Recovery must create exactly 1 payment');
        assertSame(1, count($db->reservations), 'Recovery must create exactly 1 inventory reservation');
        assertSame(1, $db->inventory[10]['committed'], 'Recovery must commit inventory exactly once');
        $finalSession = end($db->sessions);
        assertSame('completed', $finalSession['session_status'], 'Session must be completed only after order/payment commit');
        assertTrue($finalSession['consumed_at'] !== null, 'Completed session must record consumed_at');

        // Subsequent retry after recovery must return 409 already_completed with zero duplicates
        $dupAfterRecover = $service->completeSessionByCustomer($created2['raw_session_token'], 42, 420);
        assertSame(409, $dupAfterRecover['status'], 'Duplicate after recovery must return 409');
        assertSame('already_completed', $dupAfterRecover['state'], 'Duplicate after recovery must report already_completed');
        assertSame($recovered['order_id'], $dupAfterRecover['order_id'], 'Duplicate must resolve committed order_id');
        assertSame(1, count($db->orders), 'Duplicate after recovery must not create a second order');
        assertSame(1, count($db->payments), 'Duplicate after recovery must not create a second payment');
        assertSame(1, count($db->reservations), 'Duplicate after recovery must not create a second reservation');
    });

    test('Crash/interruption during session finalization rolls back order, payment, and reservation atomically and recovers cleanly', static function (): void {
        $db = new Phase2FakePdo();
        $db->businessSettings[1]['gcash_enabled'] = 1;
        $db->seedOrderAttempt(62, 82, 42, 1, 510.00, '2026-11-29 06:03:00');
        injectFakeDb($db);
        resetUnitsCache();

        $cfg = new UnitPaymentConfigService($db);
        $holdService = new CheckoutHoldService($db);
        $gw = new SimulatedEWalletGateway($db, 'gcash', $cfg);
        $created = $gw->createCheckoutSession([
            'attempt_id' => 62,
            'business_unit_id' => 1,
            'customer_id' => 42,
            'amount' => 510.00,
            'currency' => 'PHP',
            'expires_at_utc' => '2026-11-29 06:03:00',
        ]);
        $rawToken = $created['raw_session_token'];
        $service = new SimulatedOrderPaymentService($db, $cfg, $holdService);

        // Simulate failure right at final UPDATE online_payment_session SET session_status='completed'
        $db->failNextSessionFinalize = true;
        $crashRes = $service->completeSessionByCustomer($rawToken, 42, 420);
        assertSame(500, $crashRes['status'], 'Finalization crash must return 500');
        assertSame(0, count($db->orders), 'Finalization crash must roll back inserted customer_order');
        assertSame(0, count($db->orderItems), 'Finalization crash must roll back inserted order_item');
        assertSame(0, count($db->payments), 'Finalization crash must roll back inserted payment');
        assertSame(0, count($db->reservations), 'Finalization crash must roll back inventory_reservation');
        assertSame(0, $db->inventory[10]['committed'], 'Finalization crash must roll back inventory.committed');
        assertSame('active', $db->holds[82]['hold_status'], 'Finalization crash must roll back hold status to active');
        assertSame('awaiting_payment', $db->attempts[62]['attempt_status'], 'Finalization crash must roll back attempt status');
        $sid = array_key_first($db->sessions);
        assertSame('pending', $db->sessions[$sid]['session_status'], 'Session must remain pending after rollback');
        assertSame(null, $db->sessions[$sid]['consumed_at'], 'Session consumed_at must remain NULL after rollback');

        // Retry after transient failure clears -> commits everything atomically once
        $db->failNextSessionFinalize = false;
        $ok = $service->completeSessionByCustomer($rawToken, 42, 420);
        assertTrue($ok['ok'] === true, 'Retry after session finalization crash must succeed');
        assertSame(1, count($db->orders), 'Must commit exactly 1 order');
        assertSame(1, count($db->payments), 'Must commit exactly 1 payment');
        assertSame(1, count($db->reservations), 'Must commit exactly 1 reservation');
        assertSame(1, $db->inventory[10]['committed'], 'Must commit inventory once');
        assertSame('completed', $db->sessions[$sid]['session_status'], 'Session must be completed after atomic commit');
        assertTrue($db->sessions[$sid]['consumed_at'] !== null, 'Session must have consumed_at after atomic commit');
    });

    test('Orphan completed session without order is never reported completed and reconciliation_required never marks session completed', static function (): void {
        $db = new Phase2FakePdo();
        $db->businessSettings[1]['gcash_enabled'] = 1;
        $db->seedOrderAttempt(63, 83, 42, 1, 250.00, '2026-11-29 06:03:00');
        injectFakeDb($db);
        resetUnitsCache();

        $cfg = new UnitPaymentConfigService($db);
        $holdService = new CheckoutHoldService($db);
        $gw = new SimulatedEWalletGateway($db, 'gcash', $cfg);
        $created = $gw->createCheckoutSession([
            'attempt_id' => 63,
            'business_unit_id' => 1,
            'customer_id' => 42,
            'amount' => 250.00,
            'currency' => 'PHP',
            'expires_at_utc' => '2026-11-29 06:03:00',
        ]);
        $rawToken = $created['raw_session_token'];
        $sid = array_key_first($db->sessions);
        $service = new SimulatedOrderPaymentService($db, $cfg, $holdService);

        // Simulate legacy corrupted row: session_status='completed' with NO order and NO payment
        $db->sessions[$sid]['session_status'] = 'completed';
        $db->sessions[$sid]['consumed_at'] = $db->nowUtc;
        $loadCorrupt = $service->loadSessionForCustomer($rawToken, 42);
        assertSame('failed', $loadCorrupt['state'], 'GET must not report completed when no order exists');
        assertSame(409, $loadCorrupt['status'], 'GET on orphan completed session must return 409');
        $completeCorrupt = $service->completeSessionByCustomer($rawToken, 42, 420);
        assertSame('failed', $completeCorrupt['state'], 'POST must not report already_completed when no order/payment exists');
        assertSame(0, count($db->orders), 'Corrupted session must not create an order');

        // Unfulfillable stock triggers reconciliation_required -> session marked failed (consumed_at=NULL), never completed
        $db->seedOrderAttempt(64, 84, 42, 1, 250.00, '2026-11-29 06:03:00');
        $db->inventory[10]['on_hand'] = 0;
        $createdRecon = $gw->createCheckoutSession([
            'attempt_id' => 64,
            'business_unit_id' => 1,
            'customer_id' => 42,
            'amount' => 250.00,
            'currency' => 'PHP',
            'expires_at_utc' => '2026-11-29 06:03:00',
        ]);
        $reconRes = $service->completeSessionByCustomer($createdRecon['raw_session_token'], 42, 420);
        assertSame(409, $reconRes['status'], 'Unfulfillable capture must return 409');
        assertSame('reconciliation_required', $reconRes['state'], 'Unfulfillable capture must return reconciliation_required');
        $reconSession = end($db->sessions);
        assertSame('failed', $reconSession['session_status'], 'Reconciliation path must mark session failed (not completed)');
        assertSame(null, $reconSession['consumed_at'], 'Reconciliation path must keep consumed_at NULL (satisfies chk_ops_consumed_state)');
        $loadRecon = $service->loadSessionForCustomer($createdRecon['raw_session_token'], 42);
        assertSame('reconciliation_required', $loadRecon['state'], 'GET after reconciliation must display reconciliation_required');
    });

    // -----------------------------------------------------------------------
    // 5. SimulatedOrderPaymentService::cancelSessionByCustomer()
    // -----------------------------------------------------------------------
    test('POST cancelSessionByCustomer enforces ownership, rolls back atomically on failure, recovers split states, and protects completed orders', static function (): void {
        $db = new Phase2FakePdo();
        $db->businessSettings[1]['gcash_enabled'] = 1;
        $db->seedOrderAttempt(55, 75, 42, 1, 199.00, '2026-11-29 06:03:00');
        injectFakeDb($db);
        resetUnitsCache();

        $cfg = new UnitPaymentConfigService($db);
        $gw = new SimulatedEWalletGateway($db, 'gcash', $cfg);
        $created = $gw->createCheckoutSession([
            'attempt_id' => 55,
            'business_unit_id' => 1,
            'customer_id' => 42,
            'amount' => 199.00,
            'currency' => 'PHP',
            'expires_at_utc' => '2026-11-29 06:03:00',
        ]);
        $rawToken = $created['raw_session_token'];
        $sid = array_key_first($db->sessions);
        $service = new SimulatedOrderPaymentService($db, $cfg, new CheckoutHoldService($db));

        // Wrong customer gets 403
        $forbid = $service->cancelSessionByCustomer($rawToken, 99, 990);
        assertSame(403, $forbid['status'], 'Wrong customer cannot cancel session');
        assertSame('active', $db->holds[75]['hold_status'], 'Hold must remain active after unauthorized cancel');

        // Failure during hold release rolls back atomically -> neither session nor hold enters split state
        $db->failNextHoldRelease = true;
        $interrupted = $service->cancelSessionByCustomer($rawToken, 42, 420);
        assertSame(false, $interrupted['ok'], 'Interrupted cancellation must return ok=false');
        assertSame(500, $interrupted['status'], 'Interrupted cancellation must return 500');
        assertTrue(!str_contains((string)$interrupted['error'], 'SecretHoldReleaseFailure'), 'Must never leak SQL/internal error');
        assertSame('pending', $db->sessions[$sid]['session_status'], 'Failed cancellation must keep session pending (no split state)');
        assertSame('active', $db->holds[75]['hold_status'], 'Failed cancellation must keep hold active');
        assertSame('awaiting_payment', $db->attempts[55]['attempt_status'], 'Failed cancellation must keep attempt awaiting_payment');

        // Retry after interruption succeeds atomically: both session cancelled & hold released
        $db->failNextHoldRelease = false;
        $cancelled = $service->cancelSessionByCustomer($rawToken, 42, 420);
        assertTrue($cancelled['ok'] === true, 'Owner cancel retry must succeed');
        assertTrue($cancelled['cancelled'] === true, 'Owner cancel retry must report cancelled=true');
        assertSame('cancelled', $cancelled['state'], 'Cancel state must be cancelled');
        assertSame('cancelled', $db->sessions[$sid]['session_status'], 'Session must transition to cancelled');
        assertSame('released', $db->holds[75]['hold_status'], 'Associated inventory hold must be released');
        assertSame('failed', $db->attempts[55]['attempt_status'], 'Attempt must transition to failed');

        // Recovery of pre-existing split state A: session='cancelled' while hold='active'
        $db->seedOrderAttempt(56, 76, 42, 1, 199.00, '2026-11-29 06:03:00');
        $createdSplitA = $gw->createCheckoutSession([
            'attempt_id' => 56,
            'business_unit_id' => 1,
            'customer_id' => 42,
            'amount' => 199.00,
            'currency' => 'PHP',
            'expires_at_utc' => '2026-11-29 06:03:00',
        ]);
        $sidA = array_key_last($db->sessions);
        $db->sessions[$sidA]['session_status'] = 'cancelled';
        $recoverA = $service->cancelSessionByCustomer($createdSplitA['raw_session_token'], 42, 420);
        assertTrue($recoverA['ok'] === true && $recoverA['cancelled'] === true, 'Split state A recovery must release lingering active hold');
        assertSame('released', $db->holds[76]['hold_status'], 'Lingering active hold must be released');
        assertSame('failed', $db->attempts[56]['attempt_status'], 'Lingering attempt must be transitioned to failed');

        // Recovery of pre-existing split state B: hold='released' while session='pending'
        $db->seedOrderAttempt(57, 77, 42, 1, 199.00, '2026-11-29 06:03:00', 'failed', 'released');
        $createdSplitB = $gw->createCheckoutSession([
            'attempt_id' => 57,
            'business_unit_id' => 1,
            'customer_id' => 42,
            'amount' => 199.00,
            'currency' => 'PHP',
            'expires_at_utc' => '2026-11-29 06:03:00',
        ]);
        $sidB = array_key_last($db->sessions);
        $recoverB = $service->cancelSessionByCustomer($createdSplitB['raw_session_token'], 42, 420);
        assertTrue($recoverB['ok'] === true && $recoverB['cancelled'] === true, 'Split state B recovery must normalize pending session');
        assertSame('cancelled', $db->sessions[$sidB]['session_status'], 'Lingering pending session must transition to cancelled');

        // Completed order cannot be cancelled
        $db->seedOrderAttempt(58, 78, 42, 1, 199.00, '2026-11-29 06:03:00');
        $createdDone = $gw->createCheckoutSession([
            'attempt_id' => 58,
            'business_unit_id' => 1,
            'customer_id' => 42,
            'amount' => 199.00,
            'currency' => 'PHP',
            'expires_at_utc' => '2026-11-29 06:03:00',
        ]);
        $done = $service->completeSessionByCustomer($createdDone['raw_session_token'], 42, 420);
        assertTrue($done['ok'] === true, 'Completion before cancel check must succeed');
        $cancelDone = $service->cancelSessionByCustomer($createdDone['raw_session_token'], 42, 420);
        assertSame(409, $cancelDone['status'], 'Cancelling completed payment must return 409');
        assertSame('completed', $cancelDone['state'], 'Cancelling completed payment must report state=completed');
        assertSame($done['order_id'], $cancelDone['order_id'], 'Must return existing order_id');
        assertSame('converted', $db->holds[78]['hold_status'], 'Completed hold must remain converted');
    });

    // -----------------------------------------------------------------------
    // 5a. Focused Correction Tests: Cancellation Pet Store target restrictions
    //     & Capture/Cancellation canonical lock ordering
    // -----------------------------------------------------------------------
    test('POST cancelSessionByCustomer enforces Pet Store order_attempt target restrictions without mutating state', static function (): void {
        $db = new Phase2FakePdo();
        $db->businessSettings[1]['gcash_enabled'] = 1;
        injectFakeDb($db);
        resetUnitsCache();

        $cfg = new UnitPaymentConfigService($db);
        $service = new SimulatedOrderPaymentService($db, $cfg, new CheckoutHoldService($db));

        $seedCustomSession = static function (array $overrides) use ($db): array {
            $raw = bin2hex(random_bytes(32));
            $sid = ++$db->nextSessionId;
            $db->sessions[$sid] = array_merge([
                'session_id' => $sid,
                'session_token' => hash('sha256', $raw),
                'target_type' => 'order_attempt',
                'attempt_id' => 50,
                'appointment_id' => null,
                'business_unit_id' => 1,
                'customer_id' => 42,
                'payment_method' => 'gcash',
                'provider_name' => 'simulated_gcash',
                'provider_session_id' => 'SIMSESS-TEST-' . $sid,
                'provider_payment_id' => null,
                'amount' => 250.00,
                'currency' => 'PHP',
                'session_status' => 'pending',
                'page_loaded_at' => null,
                'expires_at' => '2026-11-29 06:03:00',
                'consumed_at' => null,
                'created_at' => '2026-11-29 06:00:00',
                'updated_at' => '2026-11-29 06:00:00',
            ], $overrides);
            return [$sid, $raw];
        };

        // 1. Valid Pet Store order_attempt cancellation succeeds
        $db->seedOrderAttempt(501, 701, 42, 1, 250.00, '2026-11-29 06:03:00');
        [$sidValid, $tokValid] = $seedCustomSession(['attempt_id' => 501, 'business_unit_id' => 1, 'customer_id' => 42]);
        $resValid = $service->cancelSessionByCustomer($tokValid, 42, 420);
        assertTrue($resValid['ok'] === true && $resValid['cancelled'] === true, 'Valid Pet Store order_attempt cancel must succeed');
        assertSame('cancelled', $db->sessions[$sidValid]['session_status'], 'Valid session must transition to cancelled');
        assertSame('released', $db->holds[701]['hold_status'], 'Valid hold must be released');

        // 2. Non-Pet-Store target (Vet Clinic unit 2) rejected with 422, leaving session & hold unchanged
        $db->seedOrderAttempt(502, 702, 42, 2, 250.00, '2026-11-29 06:03:00');
        [$sidVet, $tokVet] = $seedCustomSession(['attempt_id' => 502, 'business_unit_id' => 2, 'customer_id' => 42]);
        $resVet = $service->cancelSessionByCustomer($tokVet, 42, 420);
        assertSame(422, $resVet['status'], 'Non-Pet-Store target must return 422');
        assertSame('failed', $resVet['state'], 'Non-Pet-Store target must return state=failed');
        assertSame('pending', $db->sessions[$sidVet]['session_status'], 'Rejected non-Pet-Store session must remain pending');
        assertSame('active', $db->holds[702]['hold_status'], 'Rejected non-Pet-Store hold must remain active');

        // 3. Unsupported target_type ('appointment') rejected with 422 without entering fallback or mutating session
        [$sidAppt, $tokAppt] = $seedCustomSession([
            'target_type' => 'appointment',
            'attempt_id' => null,
            'appointment_id' => 91,
            'business_unit_id' => 1,
            'customer_id' => 42,
        ]);
        $resAppt = $service->cancelSessionByCustomer($tokAppt, 42, 420);
        assertSame(422, $resAppt['status'], 'Unsupported appointment target_type must return 422');
        assertSame('failed', $resAppt['state'], 'Unsupported appointment target_type must return state=failed');
        assertSame('pending', $db->sessions[$sidAppt]['session_status'], 'Appointment session must remain pending');

        // 4. Joined attempt business_unit mismatch (session unit 1 vs attempt unit 2) rejected with 422
        $db->seedOrderAttempt(503, 703, 42, 2, 250.00, '2026-11-29 06:03:00');
        [$sidUnitMis, $tokUnitMis] = $seedCustomSession(['attempt_id' => 503, 'business_unit_id' => 1, 'customer_id' => 42]);
        $resUnitMis = $service->cancelSessionByCustomer($tokUnitMis, 42, 420);
        assertSame(422, $resUnitMis['status'], 'Attempt business_unit mismatch must return 422');
        assertSame('pending', $db->sessions[$sidUnitMis]['session_status'], 'Mismatched session must remain pending');
        assertSame('active', $db->holds[703]['hold_status'], 'Mismatched hold must remain active');

        // 5. Missing/invalid attempt_id (no matching checkout_attempt row) rejected with 422 (no fallback bypass)
        [$sidNoAtt, $tokNoAtt] = $seedCustomSession(['attempt_id' => 9999, 'business_unit_id' => 1, 'customer_id' => 42]);
        $resNoAtt = $service->cancelSessionByCustomer($tokNoAtt, 42, 420);
        assertSame(422, $resNoAtt['status'], 'Missing checkout_attempt target must return 422');
        assertSame('pending', $db->sessions[$sidNoAtt]['session_status'], 'Session with missing attempt must remain pending');

        // 6. Joined attempt customer mismatch (session customer 42 vs attempt customer 99) rejected with 403
        $db->seedOrderAttempt(504, 704, 99, 1, 250.00, '2026-11-29 06:03:00');
        [$sidCustMis, $tokCustMis] = $seedCustomSession(['attempt_id' => 504, 'business_unit_id' => 1, 'customer_id' => 42]);
        $resCustMis = $service->cancelSessionByCustomer($tokCustMis, 42, 420);
        assertSame(403, $resCustMis['status'], 'Joined attempt customer mismatch must return 403');
        assertSame('forbidden', $resCustMis['state'], 'Joined attempt customer mismatch must return forbidden');
        assertSame('pending', $db->sessions[$sidCustMis]['session_status'], 'Customer-mismatched session must remain pending');
        assertSame('active', $db->holds[704]['hold_status'], 'Customer-mismatched hold must remain active');
    });

    test('Missing hold prevents beforeCapture execution and capture/cancellation enforce consistent canonical lock order', static function (): void {
        $db = new Phase2FakePdo();
        $db->businessSettings[1]['gcash_enabled'] = 1;
        injectFakeDb($db);
        resetUnitsCache();

        $cfg = new UnitPaymentConfigService($db);
        $holdService = new CheckoutHoldService($db);
        $gw = new SimulatedEWalletGateway($db, 'gcash', $cfg);
        $service = new SimulatedOrderPaymentService($db, $cfg, $holdService);

        $canonicalRank = [
            'inventory' => 1,
            'checkout_attempt' => 2,
            'inventory_hold' => 3,
            'inventory_hold_item' => 4,
            'online_payment_session' => 5,
            'payment' => 6,
        ];
        $assertMonotonicLocks = static function (array $log, string $label) use ($canonicalRank): void {
            assertTrue(count($log) > 0, "{$label}: expected lock sequence to be recorded");
            // Check first-acquisition order per table (updating an already X-locked row does not acquire a new lock).
            $firstSeen = array_values(array_unique($log));
            $prevRank = 0;
            $prevTable = '';
            foreach ($firstSeen as $table) {
                $rank = $canonicalRank[$table] ?? 99;
                assertTrue(
                    $rank >= $prevRank,
                    "{$label}: canonical lock order violated ({$prevTable} -> {$table} in [" . implode(', ', $firstSeen) . '])'
                );
                $prevRank = $rank;
                $prevTable = $table;
            }
        };

        // 1. Missing inventory_hold throws ERR_CONFLICT BEFORE $beforeCapture ever runs
        $db->seedOrderAttempt(601, 801, 42, 1, 300.00, '2026-11-29 06:03:00');
        unset($db->holds[801]);
        $beforeCalled = false;
        $threwMissingHold = false;
        $db->forUpdateLockLog = [];
        try {
            $holdService->handleVerifiedPaymentCapture(
                [
                    'attempt_id' => 601,
                    'provider_name' => 'simulated_gcash',
                    'provider_payment_id' => 'SIM-GCASH-MISSINGHOLD',
                    'captured_amount' => 300.00,
                    'payment_method' => 'gcash',
                ],
                static function () use (&$beforeCalled): array {
                    $beforeCalled = true;
                    return ['proceed' => true];
                }
            );
        } catch (RuntimeException $e) {
            $threwMissingHold = ($e->getCode() === CheckoutHoldService::ERR_CONFLICT);
        }
        assertTrue($threwMissingHold, 'Missing inventory_hold must throw ERR_CONFLICT');
        assertTrue($beforeCalled === false, 'Missing inventory_hold must prevent $beforeCapture from executing');
        assertTrue(!$db->inTransaction(), 'Transaction must roll back cleanly on missing hold');
        assertTrue(!in_array('online_payment_session', $db->forUpdateLockLog, true), 'Missing hold must never lock online_payment_session');

        // 2. Empty inventory_hold_item also throws ERR_UNPROCESSABLE BEFORE $beforeCapture runs
        $db->seedOrderAttempt(602, 802, 42, 1, 300.00, '2026-11-29 06:03:00');
        $db->holdItems[802] = [];
        $beforeCalledItems = false;
        $threwMissingItems = false;
        try {
            $holdService->handleVerifiedPaymentCapture(
                [
                    'attempt_id' => 602,
                    'provider_name' => 'simulated_gcash',
                    'provider_payment_id' => 'SIM-GCASH-NOITEMS',
                    'captured_amount' => 300.00,
                    'payment_method' => 'gcash',
                ],
                static function () use (&$beforeCalledItems): array {
                    $beforeCalledItems = true;
                    return ['proceed' => true];
                }
            );
        } catch (RuntimeException $e) {
            $threwMissingItems = ($e->getCode() === CheckoutHoldService::ERR_UNPROCESSABLE);
        }
        assertTrue($threwMissingItems, 'Missing inventory_hold_item rows must throw ERR_UNPROCESSABLE');
        assertTrue($beforeCalledItems === false, 'Empty hold items must prevent $beforeCapture from executing');

        // 3. SimulatedOrderPaymentService::completeSessionByCustomer() follows canonical lock order
        $db->seedOrderAttempt(603, 803, 42, 1, 300.00, '2026-11-29 06:03:00');
        $createdCap = $gw->createCheckoutSession([
            'attempt_id' => 603,
            'business_unit_id' => 1,
            'customer_id' => 42,
            'amount' => 300.00,
            'currency' => 'PHP',
            'expires_at_utc' => '2026-11-29 06:03:00',
        ]);
        $db->forUpdateLockLog = [];
        $capOk = $service->completeSessionByCustomer($createdCap['raw_session_token'], 42, 420);
        assertTrue($capOk['ok'] === true, 'Valid capture must still succeed');
        $assertMonotonicLocks($db->forUpdateLockLog, 'Capture');
        assertTrue(
            array_search('checkout_attempt', $db->forUpdateLockLog, true) < array_search('online_payment_session', $db->forUpdateLockLog, true),
            'Capture must lock checkout_attempt before online_payment_session'
        );
        assertTrue(
            array_search('inventory_hold', $db->forUpdateLockLog, true) < array_search('online_payment_session', $db->forUpdateLockLog, true),
            'Capture must lock inventory_hold before online_payment_session'
        );

        // 4. Standard cancelSessionByCustomer() follows canonical lock order
        $db->seedOrderAttempt(604, 804, 42, 1, 300.00, '2026-11-29 06:03:00');
        $createdCan = $gw->createCheckoutSession([
            'attempt_id' => 604,
            'business_unit_id' => 1,
            'customer_id' => 42,
            'amount' => 300.00,
            'currency' => 'PHP',
            'expires_at_utc' => '2026-11-29 06:03:00',
        ]);
        $db->forUpdateLockLog = [];
        $canOk = $service->cancelSessionByCustomer($createdCan['raw_session_token'], 42, 420);
        assertTrue($canOk['ok'] === true && $canOk['cancelled'] === true, 'Standard cancellation must succeed');
        $assertMonotonicLocks($db->forUpdateLockLog, 'Standard cancellation');
        assertTrue(
            array_search('checkout_attempt', $db->forUpdateLockLog, true) < array_search('online_payment_session', $db->forUpdateLockLog, true),
            'Standard cancellation must lock checkout_attempt before online_payment_session'
        );

        // 5. Fallback cancelSessionByCustomer() (hold row absent on valid Pet Store attempt) follows canonical lock order
        $db->seedOrderAttempt(605, 805, 42, 1, 300.00, '2026-11-29 06:03:00');
        $createdFallback = $gw->createCheckoutSession([
            'attempt_id' => 605,
            'business_unit_id' => 1,
            'customer_id' => 42,
            'amount' => 300.00,
            'currency' => 'PHP',
            'expires_at_utc' => '2026-11-29 06:03:00',
        ]);
        unset($db->holds[805]); // force fallback path after ERR_NOT_FOUND
        $sidFallback = array_key_last($db->sessions);
        $db->forUpdateLockLog = [];
        $fbOk = $service->cancelSessionByCustomer($createdFallback['raw_session_token'], 42, 420);
        assertTrue($fbOk['ok'] === true && $fbOk['cancelled'] === true, 'Fallback cancellation for valid Pet Store attempt must succeed');
        assertSame('cancelled', $db->sessions[$sidFallback]['session_status'], 'Fallback cancellation must transition session to cancelled');
        $assertMonotonicLocks($db->forUpdateLockLog, 'Fallback cancellation');
        assertSame(
            ['checkout_attempt', 'inventory_hold', 'online_payment_session', 'online_payment_session'],
            $db->forUpdateLockLog,
            'Fallback cancellation must lock checkout_attempt -> inventory_hold -> online_payment_session'
        );
    });

    // -----------------------------------------------------------------------
    // 5b. Remembered-token loss recovery (in-place SHA-256 token rotation)
    // -----------------------------------------------------------------------
    test('Lost PHP session token recovery rotates hash in-place without storing raw tokens or extending expiry', static function (): void {
        $db = new Phase2FakePdo();
        $db->businessSettings[1]['gcash_enabled'] = 1;
        $db->seedOrderAttempt(70, 90, 42, 1, 375.00, '2026-11-29 06:03:00');
        $db->attempts[70]['provider_name'] = 'simulated_gcash';
        injectFakeDb($db);
        resetUnitsCache();

        $cfg = new UnitPaymentConfigService($db);
        $holdService = new CheckoutHoldService($db);
        $gw = new SimulatedEWalletGateway($db, 'gcash', $cfg);
        $created = $gw->createCheckoutSession([
            'attempt_id' => 70,
            'business_unit_id' => 1,
            'customer_id' => 42,
            'amount' => 375.00,
            'currency' => 'PHP',
            'expires_at_utc' => '2026-11-29 06:03:00',
        ]);
        $oldRawToken = $created['raw_session_token'];
        $sid = array_key_first($db->sessions);
        $originalExpiresAt = $db->sessions[$sid]['expires_at'];
        $service = new SimulatedOrderPaymentService($db, $cfg, $holdService);

        // Initial remembered token validates read-only
        assertTrue($service->isRememberedTokenValidForAttempt(70, 42, $oldRawToken), 'Original token must match pending session');
        assertTrue(!$service->isRememberedTokenValidForAttempt(70, 99, $oldRawToken), 'Wrong customer must not match pending session');

        // Wrong customer cannot reissue token
        $forbidReissue = $service->reissueTokenForCustomerAttempt(70, 99, 990);
        assertSame(403, $forbidReissue['status'], 'Wrong customer token recovery must return 403');

        // Disabled wallet blocks token recovery
        $db->businessSettings[1]['gcash_enabled'] = 0;
        $disabledReissue = $service->reissueTokenForCustomerAttempt(70, 42, 420);
        assertSame(422, $disabledReissue['status'], 'Disabled wallet must block token recovery');
        assertSame('disabled', $disabledReissue['state'], 'Disabled wallet recovery must report disabled');
        $db->businessSettings[1]['gcash_enabled'] = 1;

        // Owner recovers after losing PHP session token -> in-place hash rotation
        $reissued = $service->reissueTokenForCustomerAttempt(70, 42, 420);
        assertTrue($reissued['ok'] === true, 'Owner token recovery must succeed');
        assertSame(200, $reissued['status'], 'Token recovery must return 200');
        $newRawToken = (string)$reissued['raw_session_token'];
        assertTrue(SimulatedOrderPaymentService::isValidRawToken($newRawToken), 'Reissued token must be valid 64-hex CSPRNG');
        assertTrue($newRawToken !== $oldRawToken, 'Reissued token must differ from lost token');
        assertSame('/payments/simulate/' . $newRawToken, $reissued['redirect_url'], 'Redirect URL must use rotated token');

        // Security & invariant checks: no raw token in DB or audit logs, no extra session row, unchanged expiry
        assertSame(1, count($db->sessions), 'Token rotation must update existing session in-place (no duplicate rows)');
        assertSame(hash('sha256', $newRawToken), $db->sessions[$sid]['session_token'], 'DB must store ONLY SHA-256 hash of rotated token');
        assertTrue($db->sessions[$sid]['session_token'] !== $newRawToken, 'Raw rotated token must NEVER be stored in DB');
        assertSame($originalExpiresAt, $db->sessions[$sid]['expires_at'], 'Token recovery must NOT extend original hold expiry');
        $auditDump = (string)json_encode($db->auditLogs);
        assertTrue(!str_contains($auditDump, $newRawToken), 'Audit log must never contain raw rotated token');
        assertTrue(!str_contains($auditDump, $oldRawToken), 'Audit log must never contain old raw token');

        // Old lost token is immediately invalidated
        assertTrue(!$service->isRememberedTokenValidForAttempt(70, 42, $oldRawToken), 'Old token must be invalidated after rotation');
        assertSame(404, $service->loadSessionForCustomer($oldRawToken, 42)['status'], 'Old token GET must return 404');
        assertSame(404, $service->completeSessionByCustomer($oldRawToken, 42, 420)['status'], 'Old token POST complete must return 404');

        // New rotated token loads and completes the order cleanly
        assertTrue($service->isRememberedTokenValidForAttempt(70, 42, $newRawToken), 'New rotated token must validate');
        $loaded = $service->loadSessionForCustomer($newRawToken, 42);
        assertSame('pending', $loaded['state'], 'Rotated token GET must load pending session');
        $done = $service->completeSessionByCustomer($newRawToken, 42, 420);
        assertTrue($done['ok'] === true, 'Rotated token must complete order cleanly');
        assertSame(1, count($db->orders), 'Must create exactly 1 order');
        assertSame(1, count($db->payments), 'Must create exactly 1 payment');

        // Reissue after completion returns 409 already_completed with order_id
        $afterDone = $service->reissueTokenForCustomerAttempt(70, 42, 420);
        assertSame(409, $afterDone['status'], 'Reissue after completion must return 409');
        assertSame('already_completed', $afterDone['state'], 'Reissue after completion must report already_completed');
        assertSame($done['order_id'], $afterDone['order_id'], 'Reissue after completion must return existing order_id');

        // Expired hold blocks token recovery with 410
        $db->seedOrderAttempt(71, 91, 42, 1, 200.00, '2026-11-29 06:03:00');
        $gw->createCheckoutSession([
            'attempt_id' => 71,
            'business_unit_id' => 1,
            'customer_id' => 42,
            'amount' => 200.00,
            'currency' => 'PHP',
            'expires_at_utc' => '2026-11-29 06:03:00',
        ]);
        $db->nowUtc = '2026-11-29 06:05:00';
        $expReissue = $service->reissueTokenForCustomerAttempt(71, 42, 420);
        assertSame(410, $expReissue['status'], 'Expired hold token recovery must return 410');
        assertSame('expired', $expReissue['state'], 'Expired hold token recovery must report expired');

        // View contract: checkout_session renders direct link when token remembered, and CSRF-protected resume form when lost
        $_SESSION = $_SESSION ?? [];
        CSRF::token();
        $attemptView = [
            'attempt_id' => 70,
            'attempt_token' => str_repeat('a', 64),
            'business_unit_id' => 1,
            'business_unit_name' => 'Pet Store',
            'provider_name' => 'simulated_gcash',
            'fulfillment_method' => 'pickup',
            'attempt_status' => 'awaiting_payment',
            'hold_status' => 'active',
            'is_hold_currently_active' => 1,
            'seconds_remaining' => 120,
            'hold_created_at' => '2026-11-29 06:00:00',
            'hold_expires_at' => '2026-11-29 06:03:00',
            'subtotal_amount' => 375.00,
            'delivery_fee' => 0.00,
            'expected_amount' => 375.00,
        ];
        $itemsView = [['product_name' => 'Dog Kibble', 'unit_price' => 375.00, 'quantity' => 1]];

        $withTokenHtml = renderViewFile('shop/checkout_session', [
            'attempt' => $attemptView,
            'items' => $itemsView,
            'simulatedPaymentUrl' => '/payments/simulate/' . $newRawToken,
            'canResumeSimulatedPayment' => false,
        ]);
        assertTrue(str_contains($withTokenHtml, '/payments/simulate/' . $newRawToken), 'View with remembered token must link directly to simulation page');
        assertTrue(!str_contains($withTokenHtml, '/checkout/attempts/70/resume'), 'View with remembered token should not render resume POST form');

        $withoutTokenHtml = renderViewFile('shop/checkout_session', [
            'attempt' => $attemptView,
            'items' => $itemsView,
            'simulatedPaymentUrl' => null,
            'canResumeSimulatedPayment' => true,
        ]);
        assertTrue(str_contains($withoutTokenHtml, '/checkout/attempts/70/resume'), 'View without PHP session token must render POST resume form');
        assertTrue(str_contains($withoutTokenHtml, 'Resume GCash (Simulated) Payment'), 'View must label resume button clearly');
        assertTrue(str_contains($withoutTokenHtml, 'name="csrf_token"'), 'Resume form must be CSRF-protected');

        // OrderController::checkoutSession() evicts stale remembered token and renders resume form
        $db->nowUtc = '2026-11-29 06:00:00';
        $db->seedOrderAttempt(72, 92, 42, 1, 310.00, '2026-11-29 06:03:00');
        $db->attempts[72]['provider_name'] = 'simulated_gcash';
        $created72 = $gw->createCheckoutSession([
            'attempt_id' => 72,
            'business_unit_id' => 1,
            'customer_id' => 42,
            'amount' => 310.00,
            'currency' => 'PHP',
            'expires_at_utc' => '2026-11-29 06:03:00',
        ]);
        $_SESSION = [
            'user_id' => 420,
            'customer_id' => 42,
            'roles' => ['CUSTOMER'],
            'sim_payment_tokens' => [72 => str_repeat('e', 64)], // stale/wrong token
        ];
        ob_start();
        (new OrderController())->checkoutSession(72);
        $staleHtml = (string)ob_get_clean();
        assertTrue(str_contains($staleHtml, '/checkout/attempts/72/resume'), 'Stale remembered token must trigger resume form');
        assertTrue(!isset($_SESSION['sim_payment_tokens'][72]), 'Stale remembered token must be evicted from PHP session');

        // With valid remembered token, checkoutSession renders direct link without rotating
        $_SESSION['sim_payment_tokens'][72] = $created72['raw_session_token'];
        ob_start();
        (new OrderController())->checkoutSession(72);
        $validHtml = (string)ob_get_clean();
        assertTrue(str_contains($validHtml, '/payments/simulate/' . $created72['raw_session_token']), 'Valid remembered token must render direct continue link');
        assertTrue(!str_contains($validHtml, '/checkout/attempts/72/resume'), 'Valid remembered token must not render resume POST form');
    });

    // -----------------------------------------------------------------------
    // 6. OrderController::place() rejects disabled wallets, legacy 'online',
    //    and non-Pet-Store online checkout server-side
    // -----------------------------------------------------------------------
    test('OrderController::place rejects disabled wallets, legacy online, and non-Pet-Store unit with 422', static function (): void {
        $db = new Phase2FakePdo();
        $db->businessSettings[1]['cod_enabled'] = 1;
        $db->businessSettings[1]['gcash_enabled'] = 0;
        $db->businessSettings[1]['maya_enabled'] = 0;
        injectFakeDb($db);
        resetUnitsCache();

        $_SESSION = [
            'user_id' => 420,
            'customer_id' => 42,
            'roles' => ['CUSTOMER'],
        ];
        $csrf = CSRF::token();

        $runPlace = static function (int $bu, string $method) use ($csrf): array {
            $_POST = [
                'csrf_token' => $csrf,
                'fulfillment_method' => 'pickup',
                'payment_method' => $method,
                'checkout_token' => bin2hex(random_bytes(8)),
                'notes' => '',
            ];
            http_response_code(200);
            ob_start();
            $ctrl = new OrderController();
            $ctrl->place($bu);
            $html = (string)ob_get_clean();
            return [http_response_code(), $html];
        };

        // Crafted POST for disabled GCash on Pet Store
        [$code1, $html1] = $runPlace(1, 'gcash');
        assertSame(422, $code1, 'Disabled GCash POST must return 422');
        assertTrue(str_contains($html1, 'GCash (Simulated) online payment is not enabled'), 'Must show clear disabled GCash message');

        // Crafted POST for disabled Maya on Pet Store
        [$code2, $html2] = $runPlace(1, 'maya');
        assertSame(422, $code2, 'Disabled Maya POST must return 422');
        assertTrue(str_contains($html2, 'Maya (Simulated) online payment is not enabled'), 'Must show clear disabled Maya message');

        // Crafted POST for legacy 'online'
        [$code3, $html3] = $runPlace(1, 'online');
        assertSame(422, $code3, 'Legacy online payment_method must return 422');
        assertTrue(str_contains($html3, 'Choose a valid enabled payment method'), 'Legacy online must be rejected');

        // Crafted POST for Vet Clinic (Unit 2) even though Unit 2 has gcash_enabled=1
        [$code4, $html4] = $runPlace(2, 'gcash');
        assertSame(422, $code4, 'Non-Pet-Store online product checkout must return 422 in Phase 2');
        assertTrue(str_contains($html4, 'only available for Pet Store orders'), 'Non-Pet-Store error must explain Pet Store scope');
        assertSame(0, count($db->sessions), 'Rejected checkout POSTs must create zero payment sessions');
    });

    // -----------------------------------------------------------------------
    // 7. View contracts: checkout options, simulation disclosure, no fake QR,
    //    no auto-countdown, order labels
    // -----------------------------------------------------------------------
    test('Checkout view displays ONLY enabled payment methods with explicit simulation labeling', static function (): void {
        $_SESSION = $_SESSION ?? [];
        CSRF::token();

        $baseData = [
            'unit' => ['business_unit_id' => 1, 'business_unit_name' => 'Pet Store'],
            'items' => [['product_name' => 'Dog Toy', 'selling_price' => 150.0, 'quantity' => 1, 'available' => 10]],
            'subtotal' => 150.0,
            'total' => 150.0,
            'amounts' => ['subtotal_amount' => 150.0, 'delivery_fee' => 0.0, 'total_amount' => 150.0],
            'addr' => [],
            'errors' => [],
            'activeHold' => null,
            'checkoutToken' => 'tok123',
            'minStockThreshold' => 3,
            'holdMinutes' => 3,
            'old' => [],
        ];

        // COD only
        $htmlCodOnly = renderViewFile('shop/checkout', $baseData + [
            'paymentSettings' => ['cod_enabled' => true, 'gcash_enabled' => false, 'maya_enabled' => false, 'online_enabled' => false, 'delivery_fee' => 80.0, 'delivery_fee_configured' => true],
        ]);
        assertTrue(str_contains($htmlCodOnly, 'value="cod"'), 'COD-only must show cod radio');
        assertTrue(!str_contains($htmlCodOnly, 'value="gcash"'), 'COD-only must hide gcash radio');
        assertTrue(!str_contains($htmlCodOnly, 'value="maya"'), 'COD-only must hide maya radio');
        assertTrue(!str_contains($htmlCodOnly, 'value="online"'), 'Must never render legacy generic online radio');

        // COD + GCash enabled, Maya disabled
        $htmlGcash = renderViewFile('shop/checkout', $baseData + [
            'paymentSettings' => ['cod_enabled' => true, 'gcash_enabled' => true, 'maya_enabled' => false, 'online_enabled' => true, 'delivery_fee' => 80.0, 'delivery_fee_configured' => true],
        ]);
        assertTrue(str_contains($htmlGcash, 'value="gcash"'), 'Enabled GCash must render gcash radio');
        assertTrue(str_contains($htmlGcash, 'GCash (Simulated)'), 'Enabled GCash must label GCash (Simulated)');
        assertTrue(!str_contains($htmlGcash, 'value="maya"'), 'Disabled Maya must not render maya radio');

        // GCash + Maya enabled, COD disabled
        $htmlWallets = renderViewFile('shop/checkout', $baseData + [
            'paymentSettings' => ['cod_enabled' => false, 'gcash_enabled' => true, 'maya_enabled' => true, 'online_enabled' => true, 'delivery_fee' => 80.0, 'delivery_fee_configured' => true],
        ]);
        assertTrue(!str_contains($htmlWallets, 'value="cod"'), 'Disabled COD must not render cod radio');
        assertTrue(str_contains($htmlWallets, 'value="gcash"'), 'Must render gcash radio');
        assertTrue(str_contains($htmlWallets, 'value="maya"'), 'Must render maya radio');
        assertTrue(str_contains($htmlWallets, 'Maya (Simulated)'), 'Enabled Maya must label Maya (Simulated)');
    });

    test('Standalone GCash/Maya gateway view renders branded QR, 5s CSRF auto-refresh, and completed return prompt without leaking raw token', static function (): void {
        $_SESSION = $_SESSION ?? [];
        CSRF::token();
        $token = str_repeat('b', 64);

        $session = [
            'session_id' => 101,
            'attempt_id' => 50,
            'attempt_reference' => 'aaaaaaaaaaaaaaaa',
            'business_unit_id' => 1,
            'business_unit_name' => 'Pet Store',
            'payment_method' => 'gcash',
            'provider_name' => 'simulated_gcash',
            'method_label' => 'GCash (Simulated)',
            'fulfillment_method' => 'pickup',
            'subtotal_amount' => 450.00,
            'delivery_fee' => 0.00,
            'amount' => 450.00,
            'currency' => 'PHP',
            'session_status' => 'pending',
            'expires_at' => '2026-11-29 06:03:00',
            'seconds_remaining' => 170,
            'order_id' => null,
            'provider_payment_id' => null,
            'items' => [['product_name' => 'Dog Kibble', 'unit_price' => 450.00, 'quantity' => 1]],
        ];

        $pendingGcash = renderViewFile('payments/simulate', [
            'token' => $token,
            'state' => 'pending',
            'session' => $session,
            'orderId' => null,
            'errorMessage' => null,
        ]);

        assertTrue(str_contains($pendingGcash, '<!DOCTYPE html>'), 'Must render standalone gateway page');
        assertTrue(str_contains($pendingGcash, 'GCash'), 'Must render GCash branding');
        assertTrue(str_contains($pendingGcash, 'Log in to GCash and scan this QR with the QR Scanner.'), 'Must render GCash QR instruction');
        assertTrue(str_contains($pendingGcash, 'class="gw-qr-svg"'), 'Must render deterministic SVG QR code');
        assertTrue(str_contains($pendingGcash, 'Simulation only — no real money will be transferred.'), 'Must display explicit simulation disclosure');
        assertTrue(str_contains($pendingGcash, '/payments/simulate/' . $token . '/complete'), 'Must POST to /complete endpoint');
        assertTrue(str_contains($pendingGcash, '/payments/simulate/' . $token . '/cancel'), 'Must POST to /cancel endpoint');
        assertTrue(str_contains($pendingGcash, 'gw-auto-complete-form') && str_contains($pendingGcash, 'var totalSeconds = 5;'), 'Must auto-submit CSRF form after 5 seconds');

        // Maya variant adapts branding & colors
        $mayaSession = $session;
        $mayaSession['payment_method'] = 'maya';
        $mayaSession['provider_name'] = 'simulated_maya';
        $mayaSession['method_label'] = 'Maya (Simulated)';
        $pendingMaya = renderViewFile('payments/simulate', [
            'token' => $token,
            'state' => 'pending',
            'session' => $mayaSession,
            'orderId' => null,
            'errorMessage' => null,
        ]);
        assertTrue(str_contains($pendingMaya, 'data-gateway-wallet="maya"'), 'Maya view must activate Maya wallet theme');
        assertTrue(str_contains($pendingMaya, 'Log in to Maya and scan this QR with the QR Scanner.'), 'Must render Maya QR instruction');
        assertTrue(str_contains($pendingMaya, '#00d170'), 'Maya view must apply Maya green accent');

        // Completed state shows Payment Successful + Return to PawCariño CTA and NEVER auto-submits again
        $completedSession = $session;
        $completedSession['session_status'] = 'completed';
        $completedSession['order_id'] = 501;
        $completedSession['provider_payment_id'] = 'SIM-GCASH-ABCDEF';
        $completedHtml = renderViewFile('payments/simulate', [
            'token' => $token,
            'state' => 'completed',
            'session' => $completedSession,
            'orderId' => 501,
            'errorMessage' => null,
        ]);
        assertTrue(str_contains($completedHtml, 'Payment Successful!'), 'Completed state must show Payment Successful!');
        assertTrue(str_contains($completedHtml, 'Return to PawCariño (Order #501)'), 'Completed state must prompt user to return to PawCariño');
        assertTrue(str_contains($completedHtml, 'href="/orders/501"'), 'Completed CTA must link to confirmed order');
        assertTrue(!str_contains($completedHtml, 'gw-auto-complete-form'), 'Completed state must NOT render auto-complete form');

        // Other terminal states must never render the auto-complete form
        foreach (['expired', 'cancelled', 'failed', 'disabled'] as $terminal) {
            $termHtml = renderViewFile('payments/simulate', [
                'token' => $token,
                'state' => $terminal,
                'session' => $session,
                'orderId' => null,
                'errorMessage' => null,
            ]);
            assertTrue(!str_contains($termHtml, 'gw-auto-complete-form'), "State '{$terminal}' must not render auto-complete form");
            assertTrue(str_contains($termHtml, 'Return to PawCariño'), "State '{$terminal}' must offer return link");
        }
    });

    test('Order detail view clearly labels simulated GCash and Maya payments', static function (): void {
        $baseOrder = [
            'order_id' => 501,
            'business_unit_name' => 'Pet Store',
            'order_date' => '2026-11-29 06:01:00',
            'order_status' => 'confirmed',
            'fulfillment_method' => 'pickup',
            'subtotal_amount' => 450.0,
            'delivery_fee' => 0.0,
            'total_amount' => 450.0,
            'notes' => '',
            'payment_status' => 'completed',
        ];
        $lines = [['product_name' => 'Dog Kibble', 'unit_price' => 450.0, 'quantity' => 1]];

        $gcashHtml = renderViewFile('orders/show', [
            'o' => $baseOrder + ['payment_method' => 'gcash', 'provider_name' => 'simulated_gcash'],
            'lines' => $lines,
        ]);
        assertTrue(str_contains($gcashHtml, 'GCash (Simulated)'), 'Order detail must show GCash (Simulated)');
        assertTrue(str_contains($gcashHtml, 'Simulated online payment completed — no real money was transferred.'), 'Order detail must disclose simulated payment');

        $mayaHtml = renderViewFile('orders/show', [
            'o' => $baseOrder + ['payment_method' => 'maya', 'provider_name' => 'simulated_maya'],
            'lines' => $lines,
        ]);
        assertTrue(str_contains($mayaHtml, 'Maya (Simulated)'), 'Order detail must show Maya (Simulated)');
    });

    foreach ($logLines as $line) {
        echo $line . "\n";
    }
    echo "\n=== Phase 2 Simulated Pet Store Payment Summary: {$passed} passed, {$failed} failed ===\n";
    exit($failed > 0 ? 1 : 0);
}
