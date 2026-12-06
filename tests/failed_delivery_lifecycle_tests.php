<?php
declare(strict_types=1);

/**
 * PawCariño — Task 4: Complete Failed-Delivery Lifecycle Regression Suite (DB-Free)
 *
 * Uses an in-memory PDO test double with transactional snapshot/rollback support so every
 * service invariant, concurrency guard, authorization rule, timezone boundary, rollback path,
 * visibility filter, and view render can be verified deterministically without MySQL.
 *
 * Covers all 23 Task 4 Section 8 acceptance criteria.
 */

require_once dirname(__DIR__) . '/app/bootstrap.php';
restore_exception_handler();

use App\Services\DeliveryAttemptService;
use App\Services\OrderPaymentService;
use App\Services\OrderReservationService;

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

final class FailedDeliveryFakeStmt extends PDOStatement
{
    private FailedDeliveryFakePdo $db;
    private string $sql;
    /** @var list<array<string,mixed>> */
    private array $rows = [];
    private int $cursor = 0;
    private int $affected = 0;

    public function __construct(FailedDeliveryFakePdo $db, string $sql)
    {
        $this->db = $db;
        $this->sql = $sql;
    }

    public function execute(?array $params = null): bool
    {
        $res = $this->db->dispatch($this->sql, $params ?? []);
        $this->rows = $res['rows'];
        $this->affected = $res['affected'];
        $this->cursor = 0;
        return true;
    }

    public function fetch(int $mode = PDO::FETCH_DEFAULT, int $cursorOrientation = PDO::FETCH_ORI_NEXT, int $cursorOffset = 0): mixed
    {
        if (!isset($this->rows[$this->cursor])) {
            return false;
        }
        return $this->rows[$this->cursor++];
    }

    public function fetchAll(int $mode = PDO::FETCH_DEFAULT, mixed ...$args): array
    {
        if ($mode === PDO::FETCH_COLUMN) {
            $colIdx = (int)($args[0] ?? 0);
            $out = [];
            foreach (array_slice($this->rows, $this->cursor) as $r) {
                $vals = array_values($r);
                $out[] = $vals[$colIdx] ?? null;
            }
            $this->cursor = count($this->rows);
            return $out;
        }
        $out = array_slice($this->rows, $this->cursor);
        $this->cursor = count($this->rows);
        return $out;
    }

    public function fetchColumn(int $column = 0): mixed
    {
        $row = $this->fetch(PDO::FETCH_ASSOC);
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

final class FailedDeliveryFakePdo extends PDO
{
    private bool $txActive = false;
    /** @var ?array<string,mixed> */
    private ?array $txSnapshot = null;
    private int $lastId = 0;

    /** @var list<string> */
    public array $executedSql = [];
    /** @var ?Closure(string,array<int,mixed>,self):void */
    public ?Closure $beforeSql = null;
    /** @var ?Closure(string,array<int,mixed>,self):?int */
    public ?Closure $overrideAffected = null;

    /** @var array<string,mixed> */
    public array $state = [
        'business_unit' => [],
        'user_account' => [],
        'role' => [],
        'account_role' => [],
        'employee' => [],
        'customer' => [],
        'product' => [],
        'business_product' => [],
        'inventory' => [],
        'inventory_batch' => [],
        'customer_order' => [],
        'order_item' => [],
        'inventory_reservation' => [],
        'inventory_movement' => [],
        'delivery_attempt' => [],
        'payment' => [],
        'audit_log' => [],
        'seq' => [
            'attempt' => 100,
            'movement' => 200,
            'audit' => 300,
            'reservation' => 400,
        ],
    ];

    public function __construct()
    {
        // Bypass real PDO connection
    }

    public function snapshot(): array
    {
        return unserialize(serialize($this->state));
    }

    public function inTransaction(): bool
    {
        return $this->txActive;
    }

    public function beginTransaction(): bool
    {
        if ($this->txActive) {
            throw new PDOException('Already in transaction');
        }
        $this->txSnapshot = $this->snapshot();
        $this->txActive = true;
        return true;
    }

    public function commit(): bool
    {
        $this->txActive = false;
        $this->txSnapshot = null;
        return true;
    }

    public function rollBack(): bool
    {
        if ($this->txSnapshot !== null) {
            $this->state = $this->txSnapshot;
        }
        $this->txActive = false;
        $this->txSnapshot = null;
        return true;
    }

    public function exec(string $statement): int|false
    {
        $this->executedSql[] = $this->norm($statement);
        return 0;
    }

    public function lastInsertId(?string $name = null): string|false
    {
        return (string)$this->lastId;
    }

    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        return new FailedDeliveryFakeStmt($this, $query);
    }

    private function norm(string $sql): string
    {
        return trim((string)preg_replace('/\s+/', ' ', $sql));
    }

    /**
     * @param array<int,mixed> $params
     * @return array{rows:list<array<string,mixed>>, affected:int}
     */
    public function dispatch(string $sql, array $params): array
    {
        $norm = $this->norm($sql);
        $this->executedSql[] = $norm;

        if ($this->beforeSql !== null) {
            ($this->beforeSql)($norm, $params, $this);
        }

        // Reject any accidental physical DELETE (tests can assert zero deletes)
        if (str_starts_with($norm, 'DELETE ')) {
            throw new RuntimeException('Unexpected physical DELETE executed: ' . $norm);
        }

        // ---- ROLE & EMPLOYEE AUTHORIZATION SELECTS ----
        if (str_starts_with($norm, 'SELECT ') && str_contains($norm, "r.role_name = 'DELIVERY_PERSONNEL'")) {
            [$empId, $empUnitId, $roleUnitId, $uid] = [(int)$params[0], (int)$params[1], (int)$params[2], (int)$params[3]];
            $ua = $this->state['user_account'][$uid] ?? null;
            $emp = $this->state['employee'][$empId] ?? null;
            $bu = $this->state['business_unit'][$roleUnitId] ?? null;
            $hasRole = $this->hasRole($uid, 'DELIVERY_PERSONNEL', $roleUnitId);
            if (
                $ua && $ua['account_status'] === 'active'
                && $emp && (int)$emp['user_account_id'] === $uid
                && (int)$emp['business_unit_id'] === $empUnitId
                && $emp['employee_status'] === 'active'
                && $bu && $bu['business_unit_status'] === 'active'
                && $hasRole
            ) {
                return ['rows' => [['employee_id' => $empId]], 'affected' => 0];
            }
            return ['rows' => [], 'affected' => 0];
        }

        if (str_starts_with($norm, 'SELECT ') && str_contains($norm, "r.role_name = 'BUSINESS_MANAGER'")) {
            [$unitId, $uid, $empUnitId] = [(int)$params[0], (int)$params[1], (int)$params[2]];
            $ua = $this->state['user_account'][$uid] ?? null;
            $bu = $this->state['business_unit'][$unitId] ?? null;
            $emp = $this->findEmployeeByUser($uid);
            $hasRole = $this->hasRole($uid, 'BUSINESS_MANAGER', $unitId);
            if (
                $ua && $ua['account_status'] === 'active'
                && $bu && $bu['business_unit_status'] === 'active'
                && $emp && $emp['employee_status'] === 'active'
                && ($emp['business_unit_id'] === null || (int)$emp['business_unit_id'] === $empUnitId)
                && $hasRole
            ) {
                return ['rows' => [['employee_id' => (int)$emp['employee_id']]], 'affected' => 0];
            }
            return ['rows' => [], 'affected' => 0];
        }

        if (str_starts_with($norm, 'SELECT ') && str_contains($norm, 'ua.is_super_admin = 1')) {
            [$unitId, $uid] = [(int)$params[0], (int)$params[1]];
            $ua = $this->state['user_account'][$uid] ?? null;
            $bu = $this->state['business_unit'][$unitId] ?? null;
            if ($ua && $ua['account_status'] === 'active' && !empty($ua['is_super_admin']) && $bu && $bu['business_unit_status'] === 'active') {
                $emp = $this->findEmployeeByUser($uid);
                $eid = ($emp && $emp['employee_status'] === 'active') ? (int)$emp['employee_id'] : null;
                return ['rows' => [['employee_id' => $eid]], 'affected' => 0];
            }
            return ['rows' => [], 'affected' => 0];
        }

        // ---- MANAGER SALES (fetchSuccessfulOnlineOrders) SELECT ----
        if (str_starts_with($norm, 'SELECT ') && str_contains($norm, 'FROM customer_order co') && str_contains($norm, 'payment p_ok')) {
            [$unitId, $method] = [(int)$params[0], (string)$params[1]];
            $excludesVoid = str_contains($norm, "co.order_status <> 'void'");
            $out = [];
            foreach ($this->state['customer_order'] as $ord) {
                if ((int)$ord['business_unit_id'] !== $unitId) {
                    continue;
                }
                if ((string)$ord['fulfillment_method'] !== $method) {
                    continue;
                }
                if ($excludesVoid && (string)$ord['order_status'] === 'void') {
                    continue;
                }
                $hasOkPayment = false;
                $hasRefunded = 0;
                $paidAmount = 0.0;
                $refundedAmount = 0.0;
                $latestPay = null;
                foreach ($this->state['payment'] as $p) {
                    if ((int)$p['order_id'] !== (int)$ord['order_id']) {
                        continue;
                    }
                    if ($p['payment_type'] === 'payment' && in_array($p['payment_status'], ['completed', 'refunded'], true)) {
                        $hasOkPayment = true;
                        $paidAmount += (float)$p['amount'];
                        $latestPay = $p;
                    }
                    if (($p['payment_type'] === 'refund' && $p['payment_status'] === 'completed') || $p['payment_status'] === 'refunded') {
                        $hasRefunded = 1;
                        if ($p['payment_type'] === 'refund') {
                            $refundedAmount += (float)$p['amount'];
                        }
                    }
                }
                if (!$hasOkPayment) {
                    continue;
                }
                $row = $ord;
                $row['customer_name'] = 'Test Customer';
                $row['customer_email'] = 'cust@test.local';
                $row['customer_phone'] = '09170000000';
                $row['payment_method'] = $latestPay['payment_method'] ?? 'gcash';
                $row['has_refunded'] = $hasRefunded;
                $row['paid_amount'] = $paidAmount;
                $row['refunded_amount'] = $refundedAmount;
                $row['payment_status'] = $hasRefunded ? 'refunded' : ($latestPay['payment_status'] ?? 'completed');
                $row['delivery_employee_name'] = null;
                $out[] = $row;
            }
            usort($out, static fn(array $a, array $b): int => (int)$b['order_id'] <=> (int)$a['order_id']);
            return ['rows' => $out, 'affected' => 0];
        }

        if (str_starts_with($norm, 'SELECT oi.order_item_id, oi.quantity, oi.unit_price, p.product_name, p.sku FROM order_item oi')) {
            $orderId = (int)$params[0];
            $out = [];
            foreach ($this->state['order_item'] as $oi) {
                if ((int)$oi['order_id'] !== $orderId) {
                    continue;
                }
                $bp = $this->state['business_product'][(int)$oi['business_product_id']] ?? null;
                $prod = $bp ? ($this->state['product'][(int)$bp['product_id']] ?? ['product_name' => 'Item', 'sku' => 'SKU']) : ['product_name' => 'Item', 'sku' => 'SKU'];
                $out[] = [
                    'order_item_id' => (int)$oi['order_item_id'],
                    'quantity' => (int)$oi['quantity'],
                    'unit_price' => $oi['unit_price'] ?? 400.00,
                    'product_name' => $prod['product_name'],
                    'sku' => $prod['sku'] ?? 'SKU',
                ];
            }
            return ['rows' => $out, 'affected' => 0];
        }

        // ---- CUSTOMER ORDER LOCK SELECT ----
        if (str_starts_with($norm, 'SELECT ') && str_contains($norm, 'FROM customer_order WHERE order_id = ? AND business_unit_id = ? FOR UPDATE')) {
            [$orderId, $unitId] = [(int)$params[0], (int)$params[1]];
            $ord = $this->state['customer_order'][$orderId] ?? null;
            if ($ord && (int)$ord['business_unit_id'] === $unitId) {
                return ['rows' => [$ord], 'affected' => 0];
            }
            return ['rows' => [], 'affected' => 0];
        }

        // ---- DELIVERY ATTEMPT SELECTS ----
        if (str_starts_with($norm, 'SELECT ') && str_contains($norm, 'FROM delivery_attempt da')) {
            $unitId = (int)$params[0];
            $ids = array_map('intval', array_slice($params, 1));
            $out = [];
            foreach ($this->state['delivery_attempt'] as $att) {
                if ((int)$att['business_unit_id'] === $unitId && in_array((int)$att['order_id'], $ids, true)) {
                    $ce = $this->state['employee'][(int)$att['courier_employee_id']] ?? null;
                    $cfe = $att['confirmed_by_employee_id'] !== null
                        ? ($this->state['employee'][(int)$att['confirmed_by_employee_id']] ?? null)
                        : null;
                    $row = $att;
                    $row['courier_name'] = $ce ? ($ce['first_name'] . ' ' . $ce['last_name']) : ('Employee #' . (int)$att['courier_employee_id']);
                    $row['confirmed_by_name'] = $att['confirmed_by_employee_id'] !== null
                        ? ($cfe ? ($cfe['first_name'] . ' ' . $cfe['last_name']) : ('Employee #' . (int)$att['confirmed_by_employee_id']))
                        : null;
                    $out[] = $row;
                }
            }
            usort($out, static fn(array $a, array $b): int => ((int)$a['order_id'] <=> (int)$b['order_id']) ?: ((int)$a['attempt_number'] <=> (int)$b['attempt_number']));
            return ['rows' => $out, 'affected' => 0];
        }

        if (str_starts_with($norm, 'SELECT ') && str_contains($norm, 'FROM delivery_attempt WHERE order_id = ? AND business_unit_id = ? AND outcome = \'in_progress\'')) {
            [$orderId, $unitId] = [(int)$params[0], (int)$params[1]];
            $out = [];
            foreach ($this->state['delivery_attempt'] as $att) {
                if ((int)$att['order_id'] === $orderId && (int)$att['business_unit_id'] === $unitId && $att['outcome'] === 'in_progress') {
                    $out[] = $att;
                }
            }
            usort($out, static fn(array $a, array $b): int => (int)$a['attempt_number'] <=> (int)$b['attempt_number']);
            return ['rows' => $out, 'affected' => 0];
        }

        if (str_starts_with($norm, 'SELECT ') && str_contains($norm, 'FROM delivery_attempt WHERE order_id = ? AND business_unit_id = ? ORDER BY attempt_number ASC FOR UPDATE')) {
            [$orderId, $unitId] = [(int)$params[0], (int)$params[1]];
            $out = [];
            foreach ($this->state['delivery_attempt'] as $att) {
                if ((int)$att['order_id'] === $orderId && (int)$att['business_unit_id'] === $unitId) {
                    $out[] = $att;
                }
            }
            usort($out, static fn(array $a, array $b): int => (int)$a['attempt_number'] <=> (int)$b['attempt_number']);
            return ['rows' => $out, 'affected' => 0];
        }

        if (str_starts_with($norm, 'SELECT ') && str_contains($norm, 'FROM delivery_attempt WHERE order_id = ? ORDER BY attempt_number ASC FOR UPDATE')) {
            $orderId = (int)$params[0];
            $out = [];
            foreach ($this->state['delivery_attempt'] as $att) {
                if ((int)$att['order_id'] === $orderId) {
                    $out[] = $att;
                }
            }
            usort($out, static fn(array $a, array $b): int => (int)$a['attempt_number'] <=> (int)$b['attempt_number']);
            return ['rows' => $out, 'affected' => 0];
        }

        // ---- ORDER RESERVATION SERVICE SELECTS ----
        if (str_starts_with($norm, 'SELECT ') && str_contains($norm, 'FROM order_item WHERE order_id = ?')) {
            $orderId = (int)$params[0];
            $out = [];
            foreach ($this->state['order_item'] as $oi) {
                if ((int)$oi['order_id'] === $orderId) {
                    $out[] = $oi;
                }
            }
            usort($out, static fn(array $a, array $b): int => ((int)$a['business_product_id'] <=> (int)$b['business_product_id']) ?: ((int)$a['order_item_id'] <=> (int)$b['order_item_id']));
            return ['rows' => $out, 'affected' => 0];
        }

        if (str_starts_with($norm, 'SELECT ') && str_contains($norm, 'FROM business_product bp') && str_contains($norm, 'inventory i')) {
            $bpIds = array_map('intval', $params);
            $out = [];
            foreach ($bpIds as $bpId) {
                $bp = $this->state['business_product'][$bpId] ?? null;
                if (!$bp) {
                    continue;
                }
                $prod = $this->state['product'][(int)$bp['product_id']] ?? ['product_name' => 'Unknown'];
                $inv = null;
                foreach ($this->state['inventory'] as $iRow) {
                    if ((int)$iRow['business_product_id'] === $bpId) {
                        $inv = $iRow;
                        break;
                    }
                }
                $out[] = [
                    'business_product_id' => $bpId,
                    'business_unit_id' => (int)$bp['business_unit_id'],
                    'requires_batch_tracking' => (int)$bp['requires_batch_tracking'],
                    'product_status' => $bp['product_status'],
                    'product_name' => $prod['product_name'],
                    'inventory_id' => $inv ? (int)$inv['inventory_id'] : null,
                ];
            }
            return ['rows' => $out, 'affected' => 0];
        }

        if (str_starts_with($norm, 'SELECT ') && str_contains($norm, 'FROM inventory WHERE inventory_id IN')) {
            $invIds = array_map('intval', $params);
            $out = [];
            foreach ($invIds as $iid) {
                if (isset($this->state['inventory'][$iid])) {
                    $out[] = $this->state['inventory'][$iid];
                }
            }
            usort($out, static fn(array $a, array $b): int => (int)$a['inventory_id'] <=> (int)$b['inventory_id']);
            return ['rows' => $out, 'affected' => 0];
        }

        if (str_starts_with($norm, 'SELECT ') && str_contains($norm, 'FROM inventory_batch WHERE inventory_id IN')) {
            $invIds = array_map('intval', $params);
            $out = [];
            foreach ($this->state['inventory_batch'] as $b) {
                if (in_array((int)$b['inventory_id'], $invIds, true)) {
                    $out[] = $b;
                }
            }
            usort($out, static fn(array $a, array $b): int => (int)$a['batch_id'] <=> (int)$b['batch_id']);
            return ['rows' => $out, 'affected' => 0];
        }

        if (str_starts_with($norm, 'SELECT ') && str_contains($norm, 'FROM inventory_reservation')) {
            $oiIds = array_map('intval', $params);
            $out = [];
            foreach ($this->state['inventory_reservation'] as $r) {
                if (in_array((int)$r['order_item_id'], $oiIds, true)) {
                    $out[] = $r;
                }
            }
            usort($out, static fn(array $a, array $b): int => (int)$a['reservation_id'] <=> (int)$b['reservation_id']);
            return ['rows' => $out, 'affected' => 0];
        }

        if (str_starts_with($norm, 'SELECT ') && str_contains($norm, 'FROM inventory_movement')) {
            $filterType = null;
            if (str_contains($norm, 'AND movement_type = ?')) {
                $filterType = (string)array_pop($params);
            } elseif (str_contains($norm, "movement_type = 'order_dispatch'")) {
                $filterType = 'order_dispatch';
            } elseif (str_contains($norm, "movement_type = 'order_fulfillment'")) {
                $filterType = 'order_fulfillment';
            }
            $resIds = array_map('intval', $params);
            $out = [];
            foreach ($this->state['inventory_movement'] as $m) {
                if (!in_array((int)$m['reservation_id'], $resIds, true)) {
                    continue;
                }
                if ($filterType !== null && $m['movement_type'] !== $filterType) {
                    continue;
                }
                $out[] = $m;
            }
            return ['rows' => $out, 'affected' => 0];
        }

        // ---- PAYMENT SELECTS ----
        if (str_starts_with($norm, 'SELECT ') && str_contains($norm, 'FROM payment WHERE order_id = ?')) {
            $orderId = (int)$params[0];
            $out = [];
            foreach ($this->state['payment'] as $p) {
                if ((int)$p['order_id'] === $orderId) {
                    $out[] = $p;
                }
            }
            return ['rows' => $out, 'affected' => 0];
        }

        // ---- INSERTS ----
        if (str_starts_with($norm, 'INSERT INTO delivery_attempt')) {
            $isInitial = str_contains($norm, "VALUES (?, ?, 1, ?, ?, ?, 'in_progress', 0, 0, 0, NULL, NULL)");
            if ($isInitial) {
                [$orderId, $unitId, $courierId, $actorUid, $dispatchedAt] = [
                    (int)$params[0], (int)$params[1], (int)$params[2], (int)$params[3], (string)$params[4]
                ];
                $attemptNum = 1;
                $cItems = 0; $cQty = 0; $cDmg = 0; $cBy = null; $cAt = null;
            } else {
                [$orderId, $unitId, $attemptNum, $courierId, $actorUid, $dispatchedAt, $cBy, $cAt] = [
                    (int)$params[0], (int)$params[1], (int)$params[2], (int)$params[3],
                    (int)$params[4], (string)$params[5], (int)$params[6], (string)$params[7]
                ];
                $cItems = 1; $cQty = 1; $cDmg = 1;
            }

            // Enforce DB unique constraints (uk_da_order_attempt_num, uk_da_active_order),
            // attempt range 1..4, and chk_da_retry_dispatched_at (attempt_number = 1 OR dispatched_at IS NOT NULL).
            if ($attemptNum < 1 || $attemptNum > 4) {
                $e = new PDOException('Check constraint chk_da_attempt_number_range violated', 3819);
                $e->errorInfo = ['HY000', 3819, $e->getMessage()];
                throw $e;
            }
            if ($attemptNum >= 2 && ($dispatchedAt === '' || $params[5] === null)) {
                $e = new PDOException('Check constraint chk_da_retry_dispatched_at violated', 3819);
                $e->errorInfo = ['HY000', 3819, $e->getMessage()];
                throw $e;
            }
            foreach ($this->state['delivery_attempt'] as $existing) {
                if ((int)$existing['order_id'] === $orderId && (int)$existing['attempt_number'] === $attemptNum) {
                    $e = new PDOException('Duplicate entry for uk_da_order_attempt_num', 23000);
                    $e->errorInfo = ['23000', 1062, $e->getMessage()];
                    throw $e;
                }
                if ((int)$existing['order_id'] === $orderId && $existing['outcome'] === 'in_progress') {
                    $e = new PDOException('Duplicate entry for uk_da_active_order', 23000);
                    $e->errorInfo = ['23000', 1062, $e->getMessage()];
                    throw $e;
                }
            }

            $id = ++$this->state['seq']['attempt'];
            $this->lastId = $id;
            $this->state['delivery_attempt'][$id] = [
                'attempt_id' => $id,
                'order_id' => $orderId,
                'business_unit_id' => $unitId,
                'attempt_number' => $attemptNum,
                'courier_employee_id' => $courierId,
                'dispatched_by_user_id' => $actorUid,
                'dispatched_at' => $dispatchedAt,
                'outcome' => 'in_progress',
                'failure_reason' => null,
                'failed_at' => null,
                'completed_at' => null,
                'confirmed_items_match' => $cItems,
                'confirmed_quantities_match' => $cQty,
                'confirmed_no_damage' => $cDmg,
                'confirmed_by_employee_id' => $cBy,
                'confirmed_at' => $cAt,
            ];
            return ['rows' => [], 'affected' => 1];
        }

        if (str_starts_with($norm, 'INSERT INTO inventory_movement')) {
            $type = str_contains($norm, "'order_dispatch'") ? 'order_dispatch' : 'order_fulfillment';
            $id = ++$this->state['seq']['movement'];
            $this->lastId = $id;
            $this->state['inventory_movement'][$id] = [
                'movement_id' => $id,
                'inventory_id' => (int)$params[0],
                'batch_id' => $params[1] !== null ? (int)$params[1] : null,
                'reservation_id' => (int)$params[2],
                'movement_type' => $type,
                'quantity' => (int)$params[3],
                'notes' => (string)$params[4],
            ];
            return ['rows' => [], 'affected' => 1];
        }

        if (str_starts_with($norm, 'INSERT INTO audit_log')) {
            $id = ++$this->state['seq']['audit'];
            $this->lastId = $id;
            $this->state['audit_log'][$id] = [
                'audit_log_id' => $id,
                'actor_user_id' => $params[0],
                'business_unit_id' => $params[1],
                'action_code' => $params[2],
                'target_type' => $params[3],
                'target_id' => $params[4],
                'affected_employee_id' => $params[5] ?? null,
                'summary' => $params[6] ?? $params[5] ?? '',
                'old_value' => $params[7] ?? null,
                'new_value' => $params[8] ?? null,
            ];
            return ['rows' => [], 'affected' => 1];
        }

        // ---- UPDATES ----
        if ($this->overrideAffected !== null) {
            $forced = ($this->overrideAffected)($norm, $params, $this);
            if ($forced !== null) {
                return ['rows' => [], 'affected' => $forced];
            }
        }

        if (str_starts_with($norm, 'UPDATE inventory_batch SET quantity = quantity - ?')) {
            [$qty, $bid] = [(int)$params[0], (int)$params[1]];
            $this->state['inventory_batch'][$bid]['quantity'] -= $qty;
            return ['rows' => [], 'affected' => 1];
        }

        if (str_starts_with($norm, 'UPDATE inventory SET on_hand = on_hand - ?, in_transit = in_transit + ?')) {
            [$d1, $d2, $iid] = [(int)$params[0], (int)$params[1], (int)$params[2]];
            $this->state['inventory'][$iid]['on_hand'] -= $d1;
            $this->state['inventory'][$iid]['in_transit'] += $d2;
            return ['rows' => [], 'affected' => 1];
        }

        if (str_starts_with($norm, 'UPDATE inventory SET in_transit = in_transit - ?, committed = committed - ?')) {
            [$s1, $s2, $iid] = [(int)$params[0], (int)$params[1], (int)$params[2]];
            $this->state['inventory'][$iid]['in_transit'] -= $s1;
            $this->state['inventory'][$iid]['committed'] -= $s2;
            return ['rows' => [], 'affected' => 1];
        }

        if (str_starts_with($norm, "UPDATE inventory_reservation SET reservation_status = 'in_transit'")) {
            $rid = (int)$params[0];
            if (($this->state['inventory_reservation'][$rid]['reservation_status'] ?? '') === 'active') {
                $this->state['inventory_reservation'][$rid]['reservation_status'] = 'in_transit';
                return ['rows' => [], 'affected' => 1];
            }
            return ['rows' => [], 'affected' => 0];
        }

        if (str_starts_with($norm, "UPDATE inventory_reservation SET reservation_status = 'fulfilled'")) {
            $rid = (int)$params[0];
            if (($this->state['inventory_reservation'][$rid]['reservation_status'] ?? '') === 'in_transit') {
                $this->state['inventory_reservation'][$rid]['reservation_status'] = 'fulfilled';
                return ['rows' => [], 'affected' => 1];
            }
            return ['rows' => [], 'affected' => 0];
        }

        if (str_starts_with($norm, 'UPDATE delivery_attempt AS da SET dispatched_at = NULL')) {
            $mig038AppliedAt = $this->state['schema_migrations']['038_failed_delivery_attempt_lifecycle.sql'] ?? null;
            $updated = 0;
            foreach ($this->state['delivery_attempt'] as &$da) {
                if (
                    (int)$da['attempt_number'] !== 1
                    || (string)$da['outcome'] !== 'failed'
                    || $da['dispatched_at'] === null
                    || $da['failed_at'] === null
                    || (string)$da['dispatched_at'] !== (string)$da['failed_at']
                ) {
                    continue;
                }

                $oid = (int)$da['order_id'];
                $hasPost038Audit = false;
                $hasPre038FailAudit = false;
                foreach ($this->state['audit_log'] as $al) {
                    if (($al['target_type'] ?? null) !== 'customer_order' || (int)($al['target_id'] ?? 0) !== $oid) {
                        continue;
                    }
                    $code = (string)($al['action_code'] ?? '');
                    $nv = (string)($al['new_value'] ?? '');
                    if (
                        ($code === 'delivery.dispatched' && str_ends_with($nv, '; attempt:1'))
                        || ($code === 'delivery.failed' && str_contains($nv, '; attempt:1;'))
                    ) {
                        $hasPost038Audit = true;
                    }
                    if ($code === 'delivery.failed' && !str_contains($nv, '; attempt:1;')) {
                        $hasPre038FailAudit = true;
                    }
                }
                if ($hasPost038Audit) {
                    continue;
                }

                $createdAt = (string)($da['created_at'] ?? '');
                $hasBackfillProvenance = (
                    (string)($da['failure_reason'] ?? '') === 'Delivery failure recorded prior to attempt tracking'
                    || ($mig038AppliedAt !== null && $createdAt !== '' && $createdAt <= $mig038AppliedAt)
                    || ($createdAt !== '' && $createdAt > (string)$da['failed_at'])
                    || $hasPre038FailAudit
                );
                if (!$hasBackfillProvenance) {
                    continue;
                }

                $da['dispatched_at'] = null;
                $updated++;
            }
            unset($da);
            return ['rows' => [], 'affected' => $updated];
        }

        if (str_starts_with($norm, "UPDATE delivery_attempt SET outcome = 'completed'")) {
            [$completedAt, $attId, $orderId, $unitId, $courierId] = [
                (string)$params[0], (int)$params[1], (int)$params[2], (int)$params[3], (int)$params[4]
            ];
            $a = &$this->state['delivery_attempt'][$attId];
            if (
                $a
                && (int)$a['order_id'] === $orderId
                && (int)$a['business_unit_id'] === $unitId
                && (int)$a['courier_employee_id'] === $courierId
                && $a['outcome'] === 'in_progress'
            ) {
                $a['outcome'] = 'completed';
                $a['completed_at'] = $completedAt;
                return ['rows' => [], 'affected' => 1];
            }
            return ['rows' => [], 'affected' => 0];
        }

        if (str_starts_with($norm, "UPDATE delivery_attempt SET outcome = 'failed'")) {
            [$reason, $failedAt, $attId, $orderId, $unitId, $courierId] = [
                (string)$params[0], (string)$params[1], (int)$params[2], (int)$params[3], (int)$params[4], (int)$params[5]
            ];
            $a = &$this->state['delivery_attempt'][$attId];
            if (
                $a
                && (int)$a['order_id'] === $orderId
                && (int)$a['business_unit_id'] === $unitId
                && (int)$a['courier_employee_id'] === $courierId
                && $a['outcome'] === 'in_progress'
            ) {
                $a['outcome'] = 'failed';
                $a['failure_reason'] = $reason;
                $a['failed_at'] = $failedAt;
                return ['rows' => [], 'affected' => 1];
            }
            return ['rows' => [], 'affected' => 0];
        }

        if (str_starts_with($norm, "UPDATE customer_order SET order_status = 'out_for_delivery', delivery_employee_id = ?") && str_contains($norm, "order_status = 'processing'")) {
            [$courierId, $orderId] = [(int)$params[0], (int)$params[1]];
            if (($this->state['customer_order'][$orderId]['order_status'] ?? '') === 'processing') {
                $this->state['customer_order'][$orderId]['order_status'] = 'out_for_delivery';
                $this->state['customer_order'][$orderId]['delivery_employee_id'] = $courierId;
                return ['rows' => [], 'affected' => 1];
            }
            return ['rows' => [], 'affected' => 0];
        }

        if (str_starts_with($norm, "UPDATE customer_order SET order_status = 'out_for_delivery', delivery_employee_id = ?") && str_contains($norm, "order_status = 'delivery_failed'")) {
            [$courierId, $orderId, $unitId] = [(int)$params[0], (int)$params[1], (int)$params[2]];
            $o = &$this->state['customer_order'][$orderId];
            if ($o && (int)$o['business_unit_id'] === $unitId && $o['order_status'] === 'delivery_failed') {
                $o['order_status'] = 'out_for_delivery';
                $o['delivery_employee_id'] = $courierId;
                return ['rows' => [], 'affected' => 1];
            }
            return ['rows' => [], 'affected' => 0];
        }

        if (str_starts_with($norm, "UPDATE customer_order SET order_status = 'completed'")) {
            $orderId = (int)$params[0];
            $o = &$this->state['customer_order'][$orderId];
            if ($o && $o['order_status'] === 'out_for_delivery') {
                $o['order_status'] = 'completed';
                $o['order_completed_at'] = $o['order_completed_at'] ?? '2026-06-15 12:00:00';
                return ['rows' => [], 'affected' => 1];
            }
            return ['rows' => [], 'affected' => 0];
        }

        if (str_starts_with($norm, "UPDATE customer_order SET order_status = 'void'")) {
            [$reason, $failedAt, $voidedAt, $voidUid, $voidEmpId, $orderId, $unitId] = [
                (string)$params[0], (string)$params[1], (string)$params[2],
                (int)$params[3], (int)$params[4], (int)$params[5], (int)$params[6]
            ];
            $o = &$this->state['customer_order'][$orderId];
            if ($o && (int)$o['business_unit_id'] === $unitId && $o['order_status'] === 'out_for_delivery') {
                $o['order_status'] = 'void';
                $o['delivery_failure_reason'] = $reason;
                $o['delivery_failed_at'] = $failedAt;
                $o['rescheduled_date'] = null;
                $o['voided_at'] = $voidedAt;
                $o['voided_by_user_id'] = $voidUid;
                $o['voided_by_employee_id'] = $voidEmpId;
                return ['rows' => [], 'affected' => 1];
            }
            return ['rows' => [], 'affected' => 0];
        }

        if (str_starts_with($norm, "UPDATE customer_order SET order_status = 'delivery_failed'")) {
            [$reason, $failedAt, $orderId, $unitId] = [
                (string)$params[0], (string)$params[1], (int)$params[2], (int)$params[3]
            ];
            $o = &$this->state['customer_order'][$orderId];
            if ($o && (int)$o['business_unit_id'] === $unitId && $o['order_status'] === 'out_for_delivery') {
                $o['order_status'] = 'delivery_failed';
                $o['delivery_failure_reason'] = $reason;
                $o['delivery_failed_at'] = $failedAt;
                $o['rescheduled_date'] = null;
                return ['rows' => [], 'affected' => 1];
            }
            return ['rows' => [], 'affected' => 0];
        }

        if (str_starts_with($norm, 'UPDATE customer_order SET rescheduled_date = ?')) {
            [$rDate, $orderId, $unitId] = [(string)$params[0], (int)$params[1], (int)$params[2]];
            $o = &$this->state['customer_order'][$orderId];
            if ($o && (int)$o['business_unit_id'] === $unitId && $o['order_status'] === 'delivery_failed') {
                $o['rescheduled_date'] = $rDate;
                return ['rows' => [], 'affected' => 1];
            }
            return ['rows' => [], 'affected' => 0];
        }

        if (str_starts_with($norm, 'UPDATE customer_order SET void_removed_at = ?')) {
            [$remAt, $remUid, $remEmpId, $orderId, $unitId] = [
                (string)$params[0], (int)$params[1], $params[2] !== null ? (int)$params[2] : null,
                (int)$params[3], (int)$params[4]
            ];
            $o = &$this->state['customer_order'][$orderId];
            if ($o && (int)$o['business_unit_id'] === $unitId && $o['order_status'] === 'void' && $o['void_removed_at'] === null) {
                $o['void_removed_at'] = $remAt;
                $o['void_removed_by_user_id'] = $remUid;
                $o['void_removed_by_employee_id'] = $remEmpId;
                return ['rows' => [], 'affected' => 1];
            }
            return ['rows' => [], 'affected' => 0];
        }

        throw new RuntimeException('Unhandled SQL in FailedDeliveryFakePdo: ' . $norm);
    }

    private function hasRole(int $uid, string $roleName, int $unitId): bool
    {
        foreach ($this->state['account_role'] as $ar) {
            if ((int)$ar['user_account_id'] === $uid && (int)$ar['business_unit_id'] === $unitId && $ar['role_name'] === $roleName) {
                return true;
            }
        }
        return false;
    }

    private function findEmployeeByUser(int $uid): ?array
    {
        foreach ($this->state['employee'] as $emp) {
            if ((int)$emp['user_account_id'] === $uid) {
                return $emp;
            }
        }
        return null;
    }
}

function buildSeededDb(): FailedDeliveryFakePdo
{
    $db = new FailedDeliveryFakePdo();
    $db->state['business_unit'] = [
        1 => ['business_unit_id' => 1, 'business_unit_name' => 'Pet Store', 'business_unit_status' => 'active'],
        2 => ['business_unit_id' => 2, 'business_unit_name' => 'Veterinary Clinic', 'business_unit_status' => 'active'],
        3 => ['business_unit_id' => 3, 'business_unit_name' => 'Grooming Services', 'business_unit_status' => 'active'],
    ];

    $db->state['user_account'] = [
        1 => ['user_account_id' => 1, 'email' => 'courier1@test.local', 'account_status' => 'active', 'is_super_admin' => 0],
        2 => ['user_account_id' => 2, 'email' => 'courier2@test.local', 'account_status' => 'active', 'is_super_admin' => 0],
        3 => ['user_account_id' => 3, 'email' => 'courier3@test.local', 'account_status' => 'active', 'is_super_admin' => 0],
        4 => ['user_account_id' => 4, 'email' => 'recep1@test.local', 'account_status' => 'active', 'is_super_admin' => 0],
        5 => ['user_account_id' => 5, 'email' => 'bm1@test.local', 'account_status' => 'active', 'is_super_admin' => 0],
        6 => ['user_account_id' => 6, 'email' => 'inv1@test.local', 'account_status' => 'active', 'is_super_admin' => 0],
        7 => ['user_account_id' => 7, 'email' => 'super@test.local', 'account_status' => 'active', 'is_super_admin' => 1],
        8 => ['user_account_id' => 8, 'email' => 'bm2@test.local', 'account_status' => 'active', 'is_super_admin' => 0],
        9 => ['user_account_id' => 9, 'email' => 'courier_u2@test.local', 'account_status' => 'active', 'is_super_admin' => 0],
        10 => ['user_account_id' => 10, 'email' => 'inactive_courier@test.local', 'account_status' => 'active', 'is_super_admin' => 0],
        11 => ['user_account_id' => 11, 'email' => 'inactive_acct@test.local', 'account_status' => 'inactive', 'is_super_admin' => 0],
        12 => ['user_account_id' => 12, 'email' => 'cust@test.local', 'account_status' => 'active', 'is_super_admin' => 0],
    ];

    $db->state['employee'] = [
        101 => ['employee_id' => 101, 'user_account_id' => 1, 'business_unit_id' => 1, 'first_name' => 'Ana', 'last_name' => 'Courier', 'employee_status' => 'active'],
        102 => ['employee_id' => 102, 'user_account_id' => 2, 'business_unit_id' => 1, 'first_name' => 'Ben', 'last_name' => 'Rider', 'employee_status' => 'active'],
        103 => ['employee_id' => 103, 'user_account_id' => 3, 'business_unit_id' => 1, 'first_name' => 'Cara', 'last_name' => 'Driver', 'employee_status' => 'active'],
        104 => ['employee_id' => 104, 'user_account_id' => 4, 'business_unit_id' => 1, 'first_name' => 'Dana', 'last_name' => 'Desk', 'employee_status' => 'active'],
        105 => ['employee_id' => 105, 'user_account_id' => 5, 'business_unit_id' => 1, 'first_name' => 'Elena', 'last_name' => 'Manager', 'employee_status' => 'active'],
        106 => ['employee_id' => 106, 'user_account_id' => 6, 'business_unit_id' => 1, 'first_name' => 'Fran', 'last_name' => 'Stock', 'employee_status' => 'active'],
        108 => ['employee_id' => 108, 'user_account_id' => 8, 'business_unit_id' => 2, 'first_name' => 'Greg', 'last_name' => 'VetBM', 'employee_status' => 'active'],
        109 => ['employee_id' => 109, 'user_account_id' => 9, 'business_unit_id' => 2, 'first_name' => 'Hank', 'last_name' => 'Unit2Courier', 'employee_status' => 'active'],
        110 => ['employee_id' => 110, 'user_account_id' => 10, 'business_unit_id' => 1, 'first_name' => 'Iris', 'last_name' => 'Inactive', 'employee_status' => 'inactive'],
        111 => ['employee_id' => 111, 'user_account_id' => 11, 'business_unit_id' => 1, 'first_name' => 'Jude', 'last_name' => 'Disabled', 'employee_status' => 'active'],
    ];

    $db->state['account_role'] = [
        ['user_account_id' => 1, 'business_unit_id' => 1, 'role_name' => 'DELIVERY_PERSONNEL'],
        ['user_account_id' => 2, 'business_unit_id' => 1, 'role_name' => 'DELIVERY_PERSONNEL'],
        ['user_account_id' => 3, 'business_unit_id' => 1, 'role_name' => 'DELIVERY_PERSONNEL'],
        ['user_account_id' => 4, 'business_unit_id' => 1, 'role_name' => 'RECEPTIONIST'],
        ['user_account_id' => 5, 'business_unit_id' => 1, 'role_name' => 'BUSINESS_MANAGER'],
        ['user_account_id' => 6, 'business_unit_id' => 1, 'role_name' => 'INVENTORY_MANAGER'],
        ['user_account_id' => 8, 'business_unit_id' => 2, 'role_name' => 'BUSINESS_MANAGER'],
        ['user_account_id' => 9, 'business_unit_id' => 2, 'role_name' => 'DELIVERY_PERSONNEL'],
        ['user_account_id' => 10, 'business_unit_id' => 1, 'role_name' => 'DELIVERY_PERSONNEL'],
        ['user_account_id' => 11, 'business_unit_id' => 1, 'role_name' => 'DELIVERY_PERSONNEL'],
    ];

    $db->state['product'] = [
        1 => ['product_id' => 1, 'product_name' => 'Premium Dog Kibble 2kg', 'sku' => 'KIB-001'],
    ];
    $db->state['business_product'] = [
        10 => ['business_product_id' => 10, 'business_unit_id' => 1, 'product_id' => 1, 'requires_batch_tracking' => 1, 'product_status' => 'active'],
    ];
    $db->state['inventory'] = [
        20 => ['inventory_id' => 20, 'business_product_id' => 10, 'on_hand' => 10, 'committed' => 3, 'in_transit' => 0],
    ];
    $db->state['inventory_batch'] = [
        30 => ['batch_id' => 30, 'inventory_id' => 20, 'batch_number' => 'B-2026-01', 'expiration_date' => '2027-01-01', 'quantity' => 10, 'is_expired' => 0],
    ];

    $db->state['customer_order'][500] = [
        'order_id' => 500,
        'customer_id' => 50,
        'business_unit_id' => 1,
        'fulfillment_method' => 'delivery',
        'order_status' => 'processing',
        'total_amount' => '1200.00',
        'subtotal_amount' => '1100.00',
        'delivery_fee' => '100.00',
        'delivery_employee_id' => null,
        'delivery_failure_reason' => null,
        'delivery_failed_at' => null,
        'order_completed_at' => null,
        'rescheduled_date' => null,
        'voided_at' => null,
        'voided_by_user_id' => null,
        'voided_by_employee_id' => null,
        'void_removed_at' => null,
        'void_removed_by_user_id' => null,
        'void_removed_by_employee_id' => null,
    ];
    $db->state['order_item'][600] = [
        'order_item_id' => 600,
        'order_id' => 500,
        'business_product_id' => 10,
        'quantity' => 3,
    ];
    $db->state['inventory_reservation'][700] = [
        'reservation_id' => 700,
        'order_item_id' => 600,
        'inventory_id' => 20,
        'batch_id' => 30,
        'reserved_quantity' => 3,
        'reservation_status' => 'active',
    ];
    // Prepaid completed GCash payment (must NEVER be auto-refunded or altered on voiding)
    $db->state['payment'][800] = [
        'payment_id' => 800,
        'order_id' => 500,
        'sale_id' => null,
        'invoice_id' => null,
        'payment_type' => 'payment',
        'payment_method' => 'gcash',
        'payment_status' => 'completed',
        'amount' => '1200.00',
        'collection_channel' => 'online',
        'collected_by_employee_id' => null,
        'collected_at' => '2026-06-15 01:00:00',
    ];

    return $db;
}

function expectCode(callable $fn, int $expectedCode): bool
{
    try {
        $fn();
        return false;
    } catch (RuntimeException $e) {
        return $e->getCode() === $expectedCode;
    }
}

$t1 = new DateTimeImmutable('2026-06-15 02:00:00', new DateTimeZone('UTC')); // 2026-06-15 10:00 Manila
$t2 = new DateTimeImmutable('2026-06-15 04:00:00', new DateTimeZone('UTC')); // 2026-06-15 12:00 Manila
$t3 = new DateTimeImmutable('2026-06-16 02:00:00', new DateTimeZone('UTC')); // 2026-06-16 10:00 Manila
$t4 = new DateTimeImmutable('2026-06-16 05:00:00', new DateTimeZone('UTC')); // 2026-06-16 13:00 Manila
$t5 = new DateTimeImmutable('2026-06-17 02:00:00', new DateTimeZone('UTC')); // 2026-06-17 10:00 Manila
$t6 = new DateTimeImmutable('2026-06-17 05:00:00', new DateTimeZone('UTC')); // 2026-06-17 13:00 Manila
$t7 = new DateTimeImmutable('2026-06-18 02:00:00', new DateTimeZone('UTC')); // 2026-06-18 10:00 Manila
$t8 = new DateTimeImmutable('2026-06-18 06:00:00', new DateTimeZone('UTC')); // 2026-06-18 14:00 Manila

// =========================================================================
// 1. First dispatch creates Attempt #1 & performs stock transition once
// =========================================================================
$db = buildSeededDb();
$resSvc = new OrderReservationService($db);
$attSvc = new DeliveryAttemptService($db);
$paySvc = new OrderPaymentService($db);

$prepaidBefore = $db->state['payment'][800];
$disp1 = $resSvc->dispatchDeliveryOrder(500, 1, 101, 1);

$att1 = array_values($db->state['delivery_attempt'])[0] ?? null;
check(
    'AC-1: First dispatch creates Attempt #1 (in_progress) and transitions stock/batch/reservation once',
    $disp1['order_status'] === 'out_for_delivery'
        && $disp1['attempt_number'] === 1
        && $disp1['dispatched_quantity'] === 3
        && $db->state['inventory'][20]['on_hand'] === 7
        && $db->state['inventory'][20]['in_transit'] === 3
        && $db->state['inventory'][20]['committed'] === 3
        && $db->state['inventory_batch'][30]['quantity'] === 7
        && $db->state['inventory_reservation'][700]['reservation_status'] === 'in_transit'
        && count($db->state['inventory_movement']) === 1
        && count($db->state['delivery_attempt']) === 1
        && $att1 !== null
        && (int)$att1['attempt_number'] === 1
        && (int)$att1['courier_employee_id'] === 101
        && (int)$att1['dispatched_by_user_id'] === 1
        && $att1['outcome'] === 'in_progress'
        && !empty($att1['dispatched_at'])
        && count($db->state['audit_log']) === 1
        && array_values($db->state['audit_log'])[0]['action_code'] === 'delivery.dispatched'
);

check(
    'AC-1b: Duplicate first dispatch rejected with ERR_CONFLICT without side effects',
    expectCode(fn() => $resSvc->dispatchDeliveryOrder(500, 1, 102, 2), OrderReservationService::ERR_CONFLICT)
        && $db->state['inventory'][20]['on_hand'] === 7
        && count($db->state['delivery_attempt']) === 1
);

// =========================================================================
// 13 (part A). Unassigned courier cannot fail or complete active Attempt #1
// =========================================================================
check(
    'AC-13a: Unassigned active courier cannot report failure on Courier #1 active delivery',
    expectCode(fn() => $attSvc->failDeliveryAttempt(500, 1, 102, 2, 'Not my order', $t1), DeliveryAttemptService::ERR_FORBIDDEN)
);
check(
    'AC-13b: Unassigned active courier cannot complete Courier #1 active delivery',
    expectCode(fn() => $resSvc->completeDeliveryOrder(500, 1, 102, 2), OrderReservationService::ERR_FORBIDDEN)
);
check(
    'AC-13c: Blank or >255-char failure reason rejected with ERR_UNPROCESSABLE',
    expectCode(fn() => $attSvc->failDeliveryAttempt(500, 1, 101, 1, '   ', $t1), DeliveryAttemptService::ERR_UNPROCESSABLE)
        && expectCode(fn() => $attSvc->failDeliveryAttempt(500, 1, 101, 1, str_repeat('x', 256), $t1), DeliveryAttemptService::ERR_UNPROCESSABLE)
);

// =========================================================================
// 2. First failed attempt preserves history & sets order to delivery_failed
// =========================================================================
$stockSnapAfterDisp1 = [
    'inventory' => $db->state['inventory'],
    'batch' => $db->state['inventory_batch'],
    'reservation' => $db->state['inventory_reservation'],
    'movement' => $db->state['inventory_movement'],
];

$fail1 = $attSvc->failDeliveryAttempt(500, 1, 101, 1, 'Customer unavailable at address', $t1);
$att1AfterFail = $db->state['delivery_attempt'][$fail1['attempt_id']];
check(
    'AC-2: First failed attempt preserves Attempt #1 history, transitions to delivery_failed, and leaves stock untouched',
    $fail1['order_status'] === 'delivery_failed'
        && $fail1['attempt_number'] === 1
        && $fail1['voided'] === false
        && $fail1['remaining_attempts'] === 3
        && $db->state['customer_order'][500]['order_status'] === 'delivery_failed'
        && $db->state['customer_order'][500]['delivery_failure_reason'] === 'Customer unavailable at address'
        && $db->state['customer_order'][500]['delivery_failed_at'] === '2026-06-15 02:00:00'
        && $db->state['customer_order'][500]['rescheduled_date'] === null
        && $att1AfterFail['outcome'] === 'failed'
        && $att1AfterFail['failure_reason'] === 'Customer unavailable at address'
        && $att1AfterFail['failed_at'] === '2026-06-15 02:00:00'
        && $db->state['inventory'] === $stockSnapAfterDisp1['inventory']
        && $db->state['inventory_batch'] === $stockSnapAfterDisp1['batch']
        && $db->state['inventory_reservation'] === $stockSnapAfterDisp1['reservation']
        && $db->state['inventory_movement'] === $stockSnapAfterDisp1['movement']
        && end($db->state['audit_log'])['action_code'] === 'delivery.failed'
);

// =========================================================================
// 11. Mandatory reschedule & future rescheduled date blocking
// =========================================================================
$validConfirms = ['confirm_items_match' => '1', 'confirm_quantities_match' => '1', 'confirm_no_damage' => '1'];

check(
    'AC-11a: Retry rejected when Receptionist has not rescheduled the failed delivery yet',
    expectCode(fn() => $attSvc->redispatchFailedDeliveryOrder(500, 1, 102, 2, $validConfirms, null, $t2), DeliveryAttemptService::ERR_CONFLICT)
);

check(
    'AC-11b: Direct first-dispatch method rejects delivery_failed orders (cannot bypass retry confirmations)',
    expectCode(fn() => $resSvc->dispatchDeliveryOrder(500, 1, 101, 1), OrderReservationService::ERR_CONFLICT)
);

check(
    'AC-11c: Rescheduling rejects past dates, >+2 days, and invalid calendar dates in Asia/Manila',
    expectCode(fn() => $attSvc->rescheduleFailedDelivery(500, 1, 4, 104, '2026-06-14', $t2), DeliveryAttemptService::ERR_UNPROCESSABLE)
        && expectCode(fn() => $attSvc->rescheduleFailedDelivery(500, 1, 4, 104, '2026-06-18', $t2), DeliveryAttemptService::ERR_UNPROCESSABLE)
        && expectCode(fn() => $attSvc->rescheduleFailedDelivery(500, 1, 4, 104, '2026-02-30', $t2), DeliveryAttemptService::ERR_UNPROCESSABLE)
        && expectCode(fn() => $attSvc->rescheduleFailedDelivery(500, 1, 4, 104, 'not-a-date', $t2), DeliveryAttemptService::ERR_UNPROCESSABLE)
);

$resched1 = $attSvc->rescheduleFailedDelivery(500, 1, 4, 104, '2026-06-16', $t2);
check(
    'AC-11d: Receptionist reschedules to tomorrow (2026-06-16); status remains delivery_failed and early retry on 2026-06-15 is blocked',
    $resched1['rescheduled_date'] === '2026-06-16'
        && $resched1['order_status'] === 'delivery_failed'
        && $db->state['customer_order'][500]['order_status'] === 'delivery_failed'
        && end($db->state['audit_log'])['action_code'] === 'petstore_receptionist.delivery.reschedule'
        && expectCode(fn() => $attSvc->redispatchFailedDeliveryOrder(500, 1, 102, 2, $validConfirms, null, $t2), DeliveryAttemptService::ERR_CONFLICT)
);

// =========================================================================
// 3. Retry without all three mandatory confirmations is rejected
// =========================================================================
$snapBeforeConfirmChecks = $db->snapshot();
$badConfirmPayloads = [
    [],
    ['confirm_items_match' => '1', 'confirm_quantities_match' => '1'],
    ['confirm_items_match' => '1', 'confirm_no_damage' => '1'],
    ['confirm_quantities_match' => '1', 'confirm_no_damage' => '1'],
    ['items_match' => true, 'quantities_match' => false, 'no_damage' => true],
    ['confirm_items_match' => '0', 'confirm_quantities_match' => '1', 'confirm_no_damage' => '1'],
    ['confirm_items_match' => 'false', 'confirm_quantities_match' => '1', 'confirm_no_damage' => '1'],
    ['confirm_items_match' => ['1'], 'confirm_quantities_match' => '1', 'confirm_no_damage' => '1'],
];
$allBadRejected = true;
foreach ($badConfirmPayloads as $payload) {
    if (!expectCode(fn() => $attSvc->redispatchFailedDeliveryOrder(500, 1, 102, 2, $payload, null, $t3), DeliveryAttemptService::ERR_UNPROCESSABLE)) {
        $allBadRejected = false;
    }
}
check(
    'AC-3: Retry missing or falsy on any of the 3 mandatory accuracy confirmations rejected with zero mutation',
    $allBadRejected && $db->state === $snapBeforeConfirmChecks
);

// =========================================================================
// 13 (part B). Unauthorized employees cannot perform courier retry
// =========================================================================
check(
    'AC-13d: Unauthorized roles, Super Admin without courier role, cross-unit courier, inactive employee, and inactive account cannot retry',
    expectCode(fn() => $attSvc->redispatchFailedDeliveryOrder(500, 1, 104, 4, $validConfirms, null, $t3), DeliveryAttemptService::ERR_FORBIDDEN)
        && expectCode(fn() => $attSvc->redispatchFailedDeliveryOrder(500, 1, 105, 5, $validConfirms, null, $t3), DeliveryAttemptService::ERR_FORBIDDEN)
        && expectCode(fn() => $attSvc->redispatchFailedDeliveryOrder(500, 1, 106, 6, $validConfirms, null, $t3), DeliveryAttemptService::ERR_FORBIDDEN)
        && expectCode(fn() => $attSvc->redispatchFailedDeliveryOrder(500, 1, 0, 7, $validConfirms, null, $t3), DeliveryAttemptService::ERR_FORBIDDEN)
        && expectCode(fn() => $attSvc->redispatchFailedDeliveryOrder(500, 1, 109, 9, $validConfirms, null, $t3), DeliveryAttemptService::ERR_FORBIDDEN)
        && expectCode(fn() => $attSvc->redispatchFailedDeliveryOrder(500, 1, 110, 10, $validConfirms, null, $t3), DeliveryAttemptService::ERR_FORBIDDEN)
        && expectCode(fn() => $attSvc->redispatchFailedDeliveryOrder(500, 1, 111, 11, $validConfirms, null, $t3), DeliveryAttemptService::ERR_FORBIDDEN)
        && expectCode(fn() => $attSvc->redispatchFailedDeliveryOrder(500, 1, 101, 2, $validConfirms, null, $t3), DeliveryAttemptService::ERR_FORBIDDEN) // mismatched actor/employee
);

// =========================================================================
// 4 & 12. Different active Pet Store courier takes eligible retry (#2)
// =========================================================================
$redisp2 = $attSvc->redispatchFailedDeliveryOrder(500, 1, 102, 2, $validConfirms, null, $t3);
$att2Row = $db->state['delivery_attempt'][$redisp2['attempt_id']];
check(
    'AC-4 & AC-12: Courier #2 (different active Pet Store courier) claims Attempt #2 with all 3 confirmations persisted',
    $redisp2['order_status'] === 'out_for_delivery'
        && $redisp2['attempt_number'] === 2
        && $redisp2['courier_employee_id'] === 102
        && $redisp2['confirmed_by_employee_id'] === 102
        && $redisp2['confirmed_at'] === '2026-06-16 02:00:00'
        && (int)$db->state['customer_order'][500]['delivery_employee_id'] === 102
        && (int)$att2Row['confirmed_items_match'] === 1
        && (int)$att2Row['confirmed_quantities_match'] === 1
        && (int)$att2Row['confirmed_no_damage'] === 1
        && (int)$att2Row['confirmed_by_employee_id'] === 102
        && $att2Row['confirmed_at'] === '2026-06-16 02:00:00'
        && $att2Row['outcome'] === 'in_progress'
        && end($db->state['audit_log'])['action_code'] === 'delivery.redispatched'
);

// Original Courier #1 can no longer fail Attempt #2 because Courier #2 owns it
check(
    'AC-12b: Original Courier #1 cannot fail Attempt #2 while assigned to Courier #2',
    expectCode(fn() => $attSvc->failDeliveryAttempt(500, 1, 101, 1, 'Unauthorized override', $t4), DeliveryAttemptService::ERR_FORBIDDEN)
);

// =========================================================================
// 5, 6, 8, 9, 22, 23. Fail Attempts #2, #3, #4 -> Auto-void, stock untouched,
//                     prior attempts preserved, prepaid payment untouched, no notifications
// =========================================================================
$fail2 = $attSvc->failDeliveryAttempt(500, 1, 102, 2, 'Building closed on retry', $t4);
$attSvc->rescheduleFailedDelivery(500, 1, 4, 104, '2026-06-17', $t4);
$redisp3 = $attSvc->redispatchFailedDeliveryOrder(500, 1, 101, 1, $validConfirms, null, $t5);
$fail3 = $attSvc->failDeliveryAttempt(500, 1, 101, 1, 'Phone unreachable #3', $t6);
$attSvc->rescheduleFailedDelivery(500, 1, 4, 104, '2026-06-18', $t6);
$redisp4 = $attSvc->redispatchFailedDeliveryOrder(500, 1, 103, 3, $validConfirms, null, $t7);

// Check inventory BEFORE failing attempt #4 (after 3 retries dispatched)
check(
    'AC-5: Attempts #2-#4 perform ZERO inventory, batch, reservation, or movement mutations',
    $db->state['inventory'] === $stockSnapAfterDisp1['inventory']
        && $db->state['inventory_batch'] === $stockSnapAfterDisp1['batch']
        && $db->state['inventory_reservation'] === $stockSnapAfterDisp1['reservation']
        && $db->state['inventory_movement'] === $stockSnapAfterDisp1['movement']
        && $redisp3['attempt_number'] === 3
        && $redisp4['attempt_number'] === 4
);

$fail4 = $attSvc->failDeliveryAttempt(500, 1, 103, 3, 'Refused package on final attempt', $t8);
$allAttempts = array_values($db->state['delivery_attempt']);
usort($allAttempts, static fn(array $a, array $b): int => (int)$a['attempt_number'] <=> (int)$b['attempt_number']);

check(
    'AC-6: All 4 attempt rows preserve original courier, timestamps, reason, outcome, and confirmation fields immutably',
    count($allAttempts) === 4
        && (int)$allAttempts[0]['courier_employee_id'] === 101 && $allAttempts[0]['failure_reason'] === 'Customer unavailable at address' && $allAttempts[0]['failed_at'] === '2026-06-15 02:00:00' && (int)$allAttempts[0]['confirmed_items_match'] === 0
        && (int)$allAttempts[1]['courier_employee_id'] === 102 && $allAttempts[1]['failure_reason'] === 'Building closed on retry' && $allAttempts[1]['failed_at'] === '2026-06-16 05:00:00' && (int)$allAttempts[1]['confirmed_by_employee_id'] === 102
        && (int)$allAttempts[2]['courier_employee_id'] === 101 && $allAttempts[2]['failure_reason'] === 'Phone unreachable #3' && $allAttempts[2]['failed_at'] === '2026-06-17 05:00:00' && (int)$allAttempts[2]['confirmed_by_employee_id'] === 101
        && (int)$allAttempts[3]['courier_employee_id'] === 103 && $allAttempts[3]['failure_reason'] === 'Refused package on final attempt' && $allAttempts[3]['failed_at'] === '2026-06-18 06:00:00' && (int)$allAttempts[3]['confirmed_by_employee_id'] === 103
);

check(
    'AC-8: Fourth failed attempt transitions order directly to void with voided_at/actor metadata and audit delivery.voided',
    $fail4['order_status'] === 'void'
        && $fail4['voided'] === true
        && $fail4['remaining_attempts'] === 0
        && $db->state['customer_order'][500]['order_status'] === 'void'
        && $db->state['customer_order'][500]['voided_at'] === '2026-06-18 06:00:00'
        && (int)$db->state['customer_order'][500]['voided_by_user_id'] === 3
        && (int)$db->state['customer_order'][500]['voided_by_employee_id'] === 103
        && $db->state['customer_order'][500]['rescheduled_date'] === null
        && $db->state['inventory'] === $stockSnapAfterDisp1['inventory']
        && $db->state['inventory_reservation'][700]['reservation_status'] === 'in_transit'
        && end($db->state['audit_log'])['action_code'] === 'delivery.voided'
);

// =========================================================================
// 9 & 10. Fifth attempt impossible; void orders blocked from all 6 actions
// =========================================================================
$voidSnap = $db->snapshot();
check(
    'AC-10: Void order blocks dispatch, retry, reschedule, completion, failing again, and COD collection',
    expectCode(fn() => $resSvc->dispatchDeliveryOrder(500, 1, 103, 3), OrderReservationService::ERR_CONFLICT)
        && expectCode(fn() => $attSvc->redispatchFailedDeliveryOrder(500, 1, 103, 3, $validConfirms, null, $t8), DeliveryAttemptService::ERR_CONFLICT)
        && expectCode(fn() => $attSvc->rescheduleFailedDelivery(500, 1, 4, 104, '2026-06-18', $t8), DeliveryAttemptService::ERR_CONFLICT)
        && expectCode(fn() => $resSvc->completeDeliveryOrder(500, 1, 103, 3), OrderReservationService::ERR_CONFLICT)
        && expectCode(fn() => $attSvc->failDeliveryAttempt(500, 1, 103, 3, 'Retry fail', $t8), DeliveryAttemptService::ERR_CONFLICT)
        && expectCode(fn() => $paySvc->confirmDeliveryCodCollection(500, 1, 103, 3), OrderPaymentService::ERR_CONFLICT)
        && $db->state === $voidSnap
);

// Even if a legacy/corrupted row somehow stayed delivery_failed with 4 attempt rows, 5th attempt & reschedule are blocked
$dbFifth = buildSeededDb();
$dbFifth->state = unserialize(serialize($voidSnap));
$dbFifth->state['customer_order'][500]['order_status'] = 'delivery_failed';
$dbFifth->state['customer_order'][500]['rescheduled_date'] = '2026-06-18';
$attSvcFifth = new DeliveryAttemptService($dbFifth);
check(
    'AC-9: Fifth attempt and rescheduling after 4 attempts are blocked even if order_status were forced to delivery_failed',
    expectCode(fn() => $attSvcFifth->redispatchFailedDeliveryOrder(500, 1, 101, 1, $validConfirms, null, $t8), DeliveryAttemptService::ERR_CONFLICT)
        && expectCode(fn() => $attSvcFifth->rescheduleFailedDelivery(500, 1, 4, 104, '2026-06-18', $t8), DeliveryAttemptService::ERR_CONFLICT)
        && count($dbFifth->state['delivery_attempt']) === 4
);

// =========================================================================
// 22. Prepaid payment record untouched (no automatic refund)
// =========================================================================
check(
    'AC-22: Prepaid GCash payment is NOT automatically refunded or modified by voiding',
    count($db->state['payment']) === 1
        && $db->state['payment'][800] === $prepaidBefore
);

// =========================================================================
// 18, 19, 20. Business Manager soft UI removal vs unauthorized/cross-unit users
// =========================================================================
check(
    'AC-19: Unauthorized roles (Receptionist, Courier, Inventory Manager, Customer, Super Admin) & Unit 2 BM cannot remove voided order',
    expectCode(fn() => $attSvc->removeVoidedOrderFromInterface(500, 1, 4, $t8), DeliveryAttemptService::ERR_FORBIDDEN)
        && expectCode(fn() => $attSvc->removeVoidedOrderFromInterface(500, 1, 1, $t8), DeliveryAttemptService::ERR_FORBIDDEN)
        && expectCode(fn() => $attSvc->removeVoidedOrderFromInterface(500, 1, 6, $t8), DeliveryAttemptService::ERR_FORBIDDEN)
        && expectCode(fn() => $attSvc->removeVoidedOrderFromInterface(500, 1, 12, $t8), DeliveryAttemptService::ERR_FORBIDDEN)
        && expectCode(fn() => $attSvc->removeVoidedOrderFromInterface(500, 1, 7, $t8), DeliveryAttemptService::ERR_FORBIDDEN)
        && expectCode(fn() => $attSvc->removeVoidedOrderFromInterface(500, 1, 8, $t8), DeliveryAttemptService::ERR_FORBIDDEN)
        && expectCode(fn() => $attSvc->removeVoidedOrderFromInterface(500, 2, 8, $t8), DeliveryAttemptService::ERR_FORBIDDEN)
        && $db->state['customer_order'][500]['void_removed_at'] === null
);

$auditCountBeforeRemoval = count($db->state['audit_log']);
$remRes = $attSvc->removeVoidedOrderFromInterface(500, 1, 5, $t8);
check(
    'AC-18: Authorized Pet Store Business Manager soft-removes voided order and records removal metadata',
    $remRes['order_id'] === 500
        && $remRes['order_status'] === 'void'
        && $remRes['void_removed_at'] === '2026-06-18 06:00:00'
        && $remRes['void_removed_by_user_id'] === 5
        && $remRes['void_removed_by_employee_id'] === 105
        && $db->state['customer_order'][500]['void_removed_at'] === '2026-06-18 06:00:00'
        && (int)$db->state['customer_order'][500]['void_removed_by_user_id'] === 5
        && (int)$db->state['customer_order'][500]['void_removed_by_employee_id'] === 105
        && expectCode(fn() => $attSvc->removeVoidedOrderFromInterface(500, 1, 5, $t8), DeliveryAttemptService::ERR_CONFLICT)
);

$hadPhysicalDelete = false;
$hadNotificationQuery = false;
foreach ($db->executedSql as $qSql) {
    if (str_starts_with($qSql, 'DELETE ')) {
        $hadPhysicalDelete = true;
    }
    if (stripos($qSql, 'notification') !== false) {
        $hadNotificationQuery = true;
    }
}
check(
    'AC-20 & AC-23: Removal preserves order, all 4 attempts, payment, and audit history with zero DELETEs and zero notifications',
    !$hadPhysicalDelete
        && !$hadNotificationQuery
        && isset($db->state['customer_order'][500])
        && count($db->state['delivery_attempt']) === 4
        && $db->state['payment'][800] === $prepaidBefore
        && count($db->state['audit_log']) === $auditCountBeforeRemoval + 1
        && end($db->state['audit_log'])['action_code'] === 'delivery.void_removed_from_ui'
);

// Non-void and pickup orders cannot be soft-removed
$dbNonVoid = buildSeededDb();
$attNonVoid = new DeliveryAttemptService($dbNonVoid);
$dbNonVoid->state['customer_order'][501] = array_merge($dbNonVoid->state['customer_order'][500], [
    'order_id' => 501,
    'fulfillment_method' => 'pickup',
    'order_status' => 'void',
]);
check(
    'AC-18b: Soft UI removal rejects non-void orders (ERR_CONFLICT) and pickup orders (ERR_FORBIDDEN)',
    expectCode(fn() => $attNonVoid->removeVoidedOrderFromInterface(500, 1, 5, $t8), DeliveryAttemptService::ERR_CONFLICT)
        && expectCode(fn() => $attNonVoid->removeVoidedOrderFromInterface(501, 1, 5, $t8), DeliveryAttemptService::ERR_FORBIDDEN)
);

// Super Admin (even with active employee record) is strictly rejected from removing voided orders
$dbSup = buildSeededDb();
$dbSup->state['employee'][107] = [
    'employee_id' => 107,
    'user_account_id' => 7,
    'business_unit_id' => 1,
    'first_name' => 'Super',
    'last_name' => 'Admin',
    'employee_status' => 'active',
];
$dbSup->state['customer_order'][500]['order_status'] = 'void';
$dbSup->state['customer_order'][500]['voided_at'] = '2026-06-18 06:00:00';
$attSup = new DeliveryAttemptService($dbSup);
$supBlocked = expectCode(fn() => $attSup->removeVoidedOrderFromInterface(500, 1, 7, $t8), DeliveryAttemptService::ERR_FORBIDDEN);
$bmStillWorks = $attSup->removeVoidedOrderFromInterface(500, 1, 5, $t8);
check(
    'AC-18c: Super Admin (even with active unit-1 employee record) is rejected from soft removal; Pet Store Business Manager succeeds',
    $supBlocked
        && $bmStillWorks['void_removed_by_user_id'] === 5
        && $bmStillWorks['void_removed_by_employee_id'] === 105
        && $dbSup->state['customer_order'][500]['void_removed_at'] === '2026-06-18 06:00:00'
);

// =========================================================================
// Corrective Pass #2: Manager Sales excludes voided delivery & pickup orders
// =========================================================================
$dbSales = buildSeededDb();
// 500: paid delivery order that became void
$dbSales->state['customer_order'][500]['order_status'] = 'void';
$dbSales->state['customer_order'][500]['order_date'] = '2026-06-15 01:00:00';
// 501: paid non-void delivery order (completed)
$dbSales->state['customer_order'][501] = array_merge($dbSales->state['customer_order'][500], [
    'order_id' => 501,
    'fulfillment_method' => 'delivery',
    'order_status' => 'completed',
]);
$dbSales->state['payment'][801] = array_merge($dbSales->state['payment'][800], ['payment_id' => 801, 'order_id' => 501]);
// 502: paid pickup order marked void
$dbSales->state['customer_order'][502] = array_merge($dbSales->state['customer_order'][500], [
    'order_id' => 502,
    'fulfillment_method' => 'pickup',
    'order_status' => 'void',
]);
$dbSales->state['payment'][802] = array_merge($dbSales->state['payment'][800], ['payment_id' => 802, 'order_id' => 502]);
// 503: paid non-void pickup order (completed)
$dbSales->state['customer_order'][503] = array_merge($dbSales->state['customer_order'][500], [
    'order_id' => 503,
    'fulfillment_method' => 'pickup',
    'order_status' => 'completed',
]);
$dbSales->state['payment'][803] = array_merge($dbSales->state['payment'][800], ['payment_id' => 803, 'order_id' => 503]);

$mgrRefClass = new ReflectionClass(\App\Controllers\ManagerController::class);
$mgrInstance = $mgrRefClass->newInstanceWithoutConstructor();
$dbProp = $mgrRefClass->getProperty('db');
$dbProp->setAccessible(true);
$dbProp->setValue($mgrInstance, $dbSales);
$fetchSalesMethod = $mgrRefClass->getMethod('fetchSuccessfulOnlineOrders');
$fetchSalesMethod->setAccessible(true);

$salesDeliveryRows = $fetchSalesMethod->invoke($mgrInstance, 1, 'delivery', '');
$salesPickupRows = $fetchSalesMethod->invoke($mgrInstance, 1, 'pickup', '');
$salesDeliveryIds = array_map(static fn(array $r): int => (int)$r['order_id'], $salesDeliveryRows);
$salesPickupIds = array_map(static fn(array $r): int => (int)$r['order_id'], $salesPickupRows);

check(
    'Corrective-2a: Manager Sales excludes paid voided delivery orders while keeping eligible non-void paid delivery orders visible',
    $salesDeliveryIds === [501]
        && $salesDeliveryRows[0]['payment_status'] === 'completed'
        && $salesDeliveryRows[0]['refund_scope'] === 'none'
        && $dbSales->state['payment'][800]['payment_status'] === 'completed'
);
check(
    'Corrective-2b: Manager Sales excludes paid voided pickup orders while keeping eligible non-void paid pickup orders visible',
    $salesPickupIds === [503]
        && $salesPickupRows[0]['payment_status'] === 'completed'
        && $dbSales->state['payment'][802]['payment_status'] === 'completed'
);

// =========================================================================
// Corrective Pass #3: Legacy NULL dispatched_at preserved; new attempts require valid dispatched_at
// =========================================================================
$dbLegacy = buildSeededDb();
$dbLegacy->state['customer_order'][500]['order_status'] = 'delivery_failed';
$dbLegacy->state['customer_order'][500]['delivery_employee_id'] = 101;
$dbLegacy->state['customer_order'][500]['delivery_failure_reason'] = 'Legacy failure before attempt tracking';
$dbLegacy->state['customer_order'][500]['delivery_failed_at'] = '2026-06-10 08:30:00';
$dbLegacy->state['inventory'][20] = ['inventory_id' => 20, 'business_product_id' => 10, 'on_hand' => 7, 'committed' => 3, 'in_transit' => 3];
$dbLegacy->state['inventory_batch'][30]['quantity'] = 7;
$dbLegacy->state['inventory_reservation'][700]['reservation_status'] = 'in_transit';
$dbLegacy->state['delivery_attempt'][1] = [
    'attempt_id' => 1,
    'order_id' => 500,
    'business_unit_id' => 1,
    'attempt_number' => 1,
    'courier_employee_id' => 101,
    'dispatched_by_user_id' => 1,
    'dispatched_at' => null, // Unknown historical dispatch timestamp
    'outcome' => 'failed',
    'failure_reason' => 'Legacy failure before attempt tracking',
    'failed_at' => '2026-06-10 08:30:00',
    'completed_at' => null,
    'confirmed_items_match' => 0,
    'confirmed_quantities_match' => 0,
    'confirmed_no_damage' => 0,
    'confirmed_by_employee_id' => null,
    'confirmed_at' => null,
];
$attLegacy = new DeliveryAttemptService($dbLegacy);
$attLegacy->rescheduleFailedDelivery(500, 1, 4, 104, '2026-06-15', $t1);
$legacyRetry2 = $attLegacy->redispatchFailedDeliveryOrder(500, 1, 102, 2, $validConfirms, null, $t2);
$fetchedLegacy = $attLegacy->fetchAttemptsByOrderIds([500], 1)[500];

// Legacy active in_progress attempt with NULL dispatched_at can also be failed without inventing dispatched_at
$dbLegacyActive = buildSeededDb();
$dbLegacyActive->state['customer_order'][500]['order_status'] = 'out_for_delivery';
$dbLegacyActive->state['customer_order'][500]['delivery_employee_id'] = 101;
$dbLegacyActive->state['delivery_attempt'][1] = [
    'attempt_id' => 1,
    'order_id' => 500,
    'business_unit_id' => 1,
    'attempt_number' => 1,
    'courier_employee_id' => 101,
    'dispatched_by_user_id' => 1,
    'dispatched_at' => null,
    'outcome' => 'in_progress',
    'failure_reason' => null,
    'failed_at' => null,
    'completed_at' => null,
    'confirmed_items_match' => 0,
    'confirmed_quantities_match' => 0,
    'confirmed_no_damage' => 0,
    'confirmed_by_employee_id' => null,
    'confirmed_at' => null,
];
$attLegacyActive = new DeliveryAttemptService($dbLegacyActive);
$legacyActiveFail = $attLegacyActive->failDeliveryAttempt(500, 1, 101, 1, 'Legacy active failed', $t2);

// Verify application-level UTC timestamp validator rejects empty/malformed values for newly created attempts
$assertTsMethod = (new ReflectionClass(DeliveryAttemptService::class))->getMethod('assertValidUtcDatetime');
$assertTsMethod->setAccessible(true);
$emptyTsRejected = expectCode(fn() => $assertTsMethod->invoke(null, '', 'dispatched_at'), DeliveryAttemptService::ERR_UNPROCESSABLE);
$badTsRejected = expectCode(fn() => $assertTsMethod->invoke(null, '2026-02-30 10:00:00', 'dispatched_at'), DeliveryAttemptService::ERR_UNPROCESSABLE);

check(
    'Corrective-3a: Legacy attempts retain NULL dispatched_at and preserve historical failed_at while new Attempt #2 records real UTC dispatched_at',
    count($fetchedLegacy) === 2
        && $fetchedLegacy[0]['dispatched_at'] === null
        && $fetchedLegacy[0]['failed_at'] === '2026-06-10 08:30:00'
        && $fetchedLegacy[0]['failure_reason'] === 'Legacy failure before attempt tracking'
        && $fetchedLegacy[1]['attempt_number'] === 2
        && $fetchedLegacy[1]['dispatched_at'] === '2026-06-15 04:00:00'
        && $legacyRetry2['dispatched_at'] === '2026-06-15 04:00:00'
        && $legacyActiveFail['order_status'] === 'delivery_failed'
        && $dbLegacyActive->state['delivery_attempt'][1]['dispatched_at'] === null
        && $dbLegacyActive->state['delivery_attempt'][1]['failed_at'] === '2026-06-15 04:00:00'
        && $emptyTsRejected
        && $badTsRejected
);

// Payment-ineligible (e.g. refunded) retry rejected cleanly with zero attempt or status change
$dbRef = buildSeededDb();
(new OrderReservationService($dbRef))->dispatchDeliveryOrder(500, 1, 101, 1);
$attRef = new DeliveryAttemptService($dbRef);
$attRef->failDeliveryAttempt(500, 1, 101, 1, 'Before refund', $t1);
$attRef->rescheduleFailedDelivery(500, 1, 4, 104, '2026-06-15', $t2);
$snapRef = $dbRef->snapshot();
$refundRetryBlocked = expectCode(
    fn() => $attRef->redispatchFailedDeliveryOrder(
        500,
        1,
        102,
        2,
        $validConfirms,
        static function (): void {
            throw new RuntimeException('Order has been refunded.', DeliveryAttemptService::ERR_UNPROCESSABLE);
        },
        $t2
    ),
    DeliveryAttemptService::ERR_UNPROCESSABLE
);
check(
    'Retry rejects payment-ineligible/refunded orders without creating an attempt row or changing order status',
    $refundRetryBlocked && $dbRef->state === $snapRef
);

// =========================================================================
// 7. Successful completion closes active attempt & settles stock once
// =========================================================================
$dbComp = buildSeededDb();
$resComp = new OrderReservationService($dbComp);
$attComp = new DeliveryAttemptService($dbComp);

$resComp->dispatchDeliveryOrder(500, 1, 101, 1);
$attComp->failDeliveryAttempt(500, 1, 101, 1, 'First failure', $t1);
$attComp->rescheduleFailedDelivery(500, 1, 4, 104, '2026-06-15', $t2);
$attComp->redispatchFailedDeliveryOrder(500, 1, 102, 2, $validConfirms, null, $t2);
$compRes = $resComp->completeDeliveryOrder(500, 1, 102, 2);
$compAtts = array_values($dbComp->state['delivery_attempt']);
usort($compAtts, static fn(array $a, array $b): int => (int)$a['attempt_number'] <=> (int)$b['attempt_number']);

check(
    'AC-7a: Successful completion on Attempt #2 closes Attempt #2 (completed), preserves Attempt #1 (failed), and settles stock once',
    $compRes['order_status'] === 'completed'
        && $compRes['attempt_number'] === 2
        && $compRes['fulfilled_quantity'] === 3
        && $dbComp->state['inventory'][20]['on_hand'] === 7
        && $dbComp->state['inventory'][20]['in_transit'] === 0
        && $dbComp->state['inventory'][20]['committed'] === 0
        && $dbComp->state['inventory_batch'][30]['quantity'] === 7
        && $dbComp->state['inventory_reservation'][700]['reservation_status'] === 'fulfilled'
        && count($dbComp->state['inventory_movement']) === 2 // 1 order_dispatch + 1 order_fulfillment
        && $compAtts[0]['outcome'] === 'failed' && $compAtts[0]['failure_reason'] === 'First failure'
        && $compAtts[1]['outcome'] === 'completed' && !empty($compAtts[1]['completed_at']) && (int)$compAtts[1]['courier_employee_id'] === 102
        && expectCode(fn() => $resComp->completeDeliveryOrder(500, 1, 102, 2), OrderReservationService::ERR_CONFLICT)
        && expectCode(fn() => $attComp->rescheduleFailedDelivery(500, 1, 4, 104, '2026-06-15', $t2), DeliveryAttemptService::ERR_CONFLICT)
);

// Completion without an active in_progress attempt is rejected (ERR_CONFLICT)
$dbNoAtt = buildSeededDb();
$resNoAtt = new OrderReservationService($dbNoAtt);
$resNoAtt->dispatchDeliveryOrder(500, 1, 101, 1);
$dbNoAtt->state['delivery_attempt'] = []; // simulate missing active attempt row
$noAttSnap = $dbNoAtt->snapshot();
check(
    'AC-7b: Completion rejected when no active in_progress delivery attempt exists (zero stock mutation)',
    expectCode(fn() => $resNoAtt->completeDeliveryOrder(500, 1, 101, 1), OrderReservationService::ERR_CONFLICT)
        && $dbNoAtt->state === $noAttSnap
);

// Completion rejected when pending COD is unconfirmed — rolls back BOTH stock settlement and attempt completion
$dbCod = buildSeededDb();
$dbCod->state['payment'][800]['payment_method'] = 'cod';
$dbCod->state['payment'][800]['payment_status'] = 'pending';
$resCod = new OrderReservationService($dbCod);
$payCod = new OrderPaymentService($dbCod);
$resCod->dispatchDeliveryOrder(500, 1, 101, 1);
$codSnap = $dbCod->snapshot();
$codBlocked = expectCode(
    fn() => $resCod->completeDeliveryOrder(500, 1, 101, 1, static fn() => $payCod->assertNoPendingDeliveryCodInTransaction(500)),
    OrderPaymentService::ERR_UNPROCESSABLE
);
check(
    'AC-7c: Pending COD without confirmation rolls back stock settlement, order status, and active delivery attempt together',
    $codBlocked && $dbCod->state === $codSnap
);

// Rescheduling cancelled / pickup orders rejected
$dbTerm = buildSeededDb();
$attTerm = new DeliveryAttemptService($dbTerm);
$dbTerm->state['customer_order'][500]['order_status'] = 'cancelled';
$dbTerm->state['customer_order'][502] = array_merge($dbTerm->state['customer_order'][500], [
    'order_id' => 502,
    'fulfillment_method' => 'pickup',
    'order_status' => 'delivery_failed',
]);
check(
    'AC-11e: Rescheduling rejects cancelled orders (ERR_CONFLICT) and pickup orders (ERR_FORBIDDEN)',
    expectCode(fn() => $attTerm->rescheduleFailedDelivery(500, 1, 4, 104, '2026-06-15', $t1), DeliveryAttemptService::ERR_CONFLICT)
        && expectCode(fn() => $attTerm->rescheduleFailedDelivery(502, 1, 4, 104, '2026-06-15', $t1), DeliveryAttemptService::ERR_FORBIDDEN)
);

// =========================================================================
// 14. Concurrency guards: conditional UPDATE 0-row & duplicate attempt key race
// =========================================================================
$dbRace = buildSeededDb();
$resRace = new OrderReservationService($dbRace);
$attRace = new DeliveryAttemptService($dbRace);
$resRace->dispatchDeliveryOrder(500, 1, 101, 1);
$attRace->failDeliveryAttempt(500, 1, 101, 1, 'Race fail', $t1);
$raceSnap = $dbRace->snapshot();

$dbRace->overrideAffected = static function (string $sql): ?int {
    return str_starts_with($sql, 'UPDATE customer_order SET rescheduled_date = ?') ? 0 : null;
};
$reschedRaceBlocked = expectCode(
    fn() => $attRace->rescheduleFailedDelivery(500, 1, 4, 104, '2026-06-15', $t2),
    DeliveryAttemptService::ERR_CONFLICT
);
$dbRace->overrideAffected = null;
check(
    'AC-14a: Concurrent status change during rescheduling (rowCount === 0) throws ERR_CONFLICT and rolls back cleanly',
    $reschedRaceBlocked && $dbRace->state === $raceSnap
);

// Duplicate attempt insert race (SQLSTATE 23000 / 1062)
$attRace->rescheduleFailedDelivery(500, 1, 4, 104, '2026-06-15', $t2);
$dupSnap = $dbRace->snapshot();
$dbRace->beforeSql = static function (string $sql): void {
    if (str_starts_with($sql, 'INSERT INTO delivery_attempt')) {
        $e = new PDOException('Duplicate entry for key uk_da_order_attempt_num', 23000);
        $e->errorInfo = ['23000', 1062, 'Duplicate entry'];
        throw $e;
    }
};
$dupBlocked = expectCode(
    fn() => $attRace->redispatchFailedDeliveryOrder(500, 1, 102, 2, $validConfirms, null, $t2),
    DeliveryAttemptService::ERR_CONFLICT
);
$dbRace->beforeSql = null;
check(
    'AC-14b: Concurrent duplicate attempt insert (SQLSTATE 23000/1062) throws ERR_CONFLICT and rolls back cleanly',
    $dupBlocked && $dbRace->state === $dupSnap
);

// =========================================================================
// 15. Asia/Manila midnight boundary handling (UTC vs UTC+8)
// =========================================================================
$beforeMidnightPh = new DateTimeImmutable('2026-06-15 15:59:59', new DateTimeZone('UTC')); // 2026-06-15 23:59:59 Manila
$afterMidnightPh  = new DateTimeImmutable('2026-06-15 16:00:00', new DateTimeZone('UTC')); // 2026-06-16 00:00:00 Manila
$boundsBefore = DeliveryAttemptService::philippineDayUtcBounds($beforeMidnightPh);
$boundsAfter  = DeliveryAttemptService::philippineDayUtcBounds($afterMidnightPh);

$dbTz = buildSeededDb();
$resTz = new OrderReservationService($dbTz);
$attTz = new DeliveryAttemptService($dbTz);
$resTz->dispatchDeliveryOrder(500, 1, 101, 1);
$attTz->failDeliveryAttempt(500, 1, 101, 1, 'Late evening fail', $beforeMidnightPh);
$attTz->rescheduleFailedDelivery(500, 1, 4, 104, '2026-06-16', $beforeMidnightPh);

$blocked1SecBefore = expectCode(
    fn() => $attTz->redispatchFailedDeliveryOrder(500, 1, 102, 2, $validConfirms, null, $beforeMidnightPh),
    DeliveryAttemptService::ERR_CONFLICT
);
// At 16:00:00 UTC it is already 2026-06-16 in Asia/Manila even though UTC date is still 2026-06-15!
$pastDateAtAfterMidnight = expectCode(
    fn() => $attTz->rescheduleFailedDelivery(500, 1, 4, 104, '2026-06-15', $afterMidnightPh),
    DeliveryAttemptService::ERR_UNPROCESSABLE
);
$plusTwoAtAfterMidnight = DeliveryAttemptService::validateRescheduledDate('2026-06-18', $afterMidnightPh)->format('Y-m-d');
$allowedAtMidnight = $attTz->redispatchFailedDeliveryOrder(500, 1, 102, 2, $validConfirms, null, $afterMidnightPh);

check(
    'AC-15: Asia/Manila midnight boundary (15:59:59 UTC vs 16:00:00 UTC) computes exact UTC bounds, reschedule window, and retry unlock',
    $boundsBefore['today'] === '2026-06-15'
        && $boundsBefore['start_utc'] === '2026-06-14 16:00:00'
        && $boundsBefore['end_utc'] === '2026-06-15 16:00:00'
        && $boundsAfter['today'] === '2026-06-16'
        && $boundsAfter['start_utc'] === '2026-06-15 16:00:00'
        && $boundsAfter['end_utc'] === '2026-06-16 16:00:00'
        && $blocked1SecBefore
        && $pastDateAtAfterMidnight
        && $plusTwoAtAfterMidnight === '2026-06-18'
        && $allowedAtMidnight['attempt_number'] === 2
);

// =========================================================================
// 21. Transaction rollback leaves zero partial state on mid-tx fault
// =========================================================================
$runRollbackCheck = static function (string $targetSqlPrefix, callable $setup, callable $op): bool {
    $fdb = buildSeededDb();
    $setup($fdb);
    $snap = $fdb->snapshot();
    $fdb->beforeSql = static function (string $sql) use ($targetSqlPrefix): void {
        if (str_starts_with($sql, $targetSqlPrefix)) {
            throw new PDOException('Simulated mid-transaction crash at ' . $targetSqlPrefix);
        }
    };
    $caught = false;
    try {
        $op($fdb);
    } catch (PDOException) {
        $caught = true;
    }
    $fdb->beforeSql = null;
    return $caught && !$fdb->inTransaction() && $fdb->state === $snap;
};

$rbDispatch = $runRollbackCheck(
    'INSERT INTO delivery_attempt',
    static function (FailedDeliveryFakePdo $fdb): void {},
    static fn(FailedDeliveryFakePdo $fdb) => (new OrderReservationService($fdb))->dispatchDeliveryOrder(500, 1, 101, 1)
);
$rbRetry = $runRollbackCheck(
    "UPDATE customer_order SET order_status = 'out_for_delivery'",
    static function (FailedDeliveryFakePdo $fdb) use ($t1, $t2): void {
        (new OrderReservationService($fdb))->dispatchDeliveryOrder(500, 1, 101, 1);
        $a = new DeliveryAttemptService($fdb);
        $a->failDeliveryAttempt(500, 1, 101, 1, 'Fail 1', $t1);
        $a->rescheduleFailedDelivery(500, 1, 4, 104, '2026-06-15', $t2);
    },
    static fn(FailedDeliveryFakePdo $fdb) => (new DeliveryAttemptService($fdb))->redispatchFailedDeliveryOrder(500, 1, 102, 2, $validConfirms, null, $t2)
);
$rbFailVoid = $runRollbackCheck(
    'INSERT INTO audit_log',
    static function (FailedDeliveryFakePdo $fdb) use ($t1, $t2, $t3, $t4, $t5, $t6, $t7, $validConfirms): void {
        (new OrderReservationService($fdb))->dispatchDeliveryOrder(500, 1, 101, 1);
        $a = new DeliveryAttemptService($fdb);
        $a->failDeliveryAttempt(500, 1, 101, 1, 'F1', $t1);
        $a->rescheduleFailedDelivery(500, 1, 4, 104, '2026-06-16', $t2);
        $a->redispatchFailedDeliveryOrder(500, 1, 102, 2, $validConfirms, null, $t3);
        $a->failDeliveryAttempt(500, 1, 102, 2, 'F2', $t4);
        $a->rescheduleFailedDelivery(500, 1, 4, 104, '2026-06-17', $t4);
        $a->redispatchFailedDeliveryOrder(500, 1, 101, 1, $validConfirms, null, $t5);
        $a->failDeliveryAttempt(500, 1, 101, 1, 'F3', $t6);
        $a->rescheduleFailedDelivery(500, 1, 4, 104, '2026-06-18', $t6);
        $a->redispatchFailedDeliveryOrder(500, 1, 103, 3, $validConfirms, null, $t7);
    },
    static fn(FailedDeliveryFakePdo $fdb) => (new DeliveryAttemptService($fdb))->failDeliveryAttempt(500, 1, 103, 3, 'F4 crash', $t8)
);
$rbComplete = $runRollbackCheck(
    "UPDATE delivery_attempt SET outcome = 'completed'",
    static function (FailedDeliveryFakePdo $fdb): void {
        (new OrderReservationService($fdb))->dispatchDeliveryOrder(500, 1, 101, 1);
    },
    static fn(FailedDeliveryFakePdo $fdb) => (new OrderReservationService($fdb))->completeDeliveryOrder(500, 1, 101, 1)
);
$rbRemove = $runRollbackCheck(
    'INSERT INTO audit_log',
    static function (FailedDeliveryFakePdo $fdb) use ($t8): void {
        $fdb->state['customer_order'][500]['order_status'] = 'void';
        $fdb->state['customer_order'][500]['voided_at'] = '2026-06-18 06:00:00';
    },
    static fn(FailedDeliveryFakePdo $fdb) => (new DeliveryAttemptService($fdb))->removeVoidedOrderFromInterface(500, 1, 5, $t8)
);

check(
    'AC-21: Mid-transaction faults during dispatch, retry, 4th-attempt void, completion, and UI removal roll back completely',
    $rbDispatch && $rbRetry && $rbFailVoid && $rbComplete && $rbRemove
);

// =========================================================================
// Attempt hydration & summary helper checks
// =========================================================================
$batchAtts = $attSvc->fetchAttemptsByOrderIds([500], 1);
check(
    'Batch fetchAttemptsByOrderIds joins courier/confirmer names in ascending attempt order',
    count($batchAtts[500] ?? []) === 4
        && $batchAtts[500][0]['courier_name'] === 'Ana Courier'
        && $batchAtts[500][1]['courier_name'] === 'Ben Rider'
        && $batchAtts[500][1]['confirmed_by_name'] === 'Ben Rider'
        && $batchAtts[500][3]['courier_name'] === 'Cara Driver'
);

$sumRetry3 = DeliveryAttemptService::summarizeAttemptState(
    ['order_status' => 'delivery_failed', 'rescheduled_date' => '2026-06-18'],
    array_slice($batchAtts[500], 0, 3),
    $t7
);
check(
    'summarizeAttemptState accurately flags final retry (Attempt 4 of 4) eligibility',
    $sumRetry3['attempt_count'] === 3
        && $sumRetry3['next_attempt_number'] === 4
        && $sumRetry3['remaining_attempts'] === 1
        && $sumRetry3['is_next_attempt_final'] === true
        && $sumRetry3['can_retry_now'] === true
        && $sumRetry3['awaiting_reschedule'] === false
        && $sumRetry3['rescheduled_future'] === false
);

check(
    'userHasBusinessManagerRole returns true only for active Pet Store BUSINESS_MANAGER',
    $attSvc->userHasBusinessManagerRole(5, 1) === true
        && $attSvc->userHasBusinessManagerRole(4, 1) === false
        && $attSvc->userHasBusinessManagerRole(6, 1) === false
        && $attSvc->userHasBusinessManagerRole(8, 1) === false
        && $attSvc->userHasBusinessManagerRole(8, 2) === true
);

// =========================================================================
// 16 & 17. View rendering + Controller visibility SQL verification
// =========================================================================
if (!function_exists('e')) {
    function e(mixed $v): string {
        return htmlspecialchars((string)$v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
if (!function_exists('peso')) {
    function peso(float $v): string {
        return '₱' . number_format($v, 2);
    }
}
$_SESSION['csrf_token'] = 'test_csrf_token_value';

$renderView = static function (string $relPath, array $vars): string {
    extract($vars, EXTR_SKIP);
    ob_start();
    require dirname(__DIR__) . '/app/Views/' . $relPath;
    return (string)ob_get_clean();
};

// Delivery Personnel modal: eligible retry for Attempt 4 of 4 shows all 3 checkboxes, attempt history & final attempt void warning
$deliveryOrderFixture = array_merge([
    'order_id' => 500,
    'customer_id' => 50,
    'order_date' => '2026-06-15 01:00:00',
    'order_status' => 'delivery_failed',
    'fulfillment_method' => 'delivery',
    'customer_name' => 'Jane Doe',
    'customer_phone' => '09171234567',
    'customer_email' => 'jane@example.com',
    'delivery_address_line1' => '123 Pet St',
    'delivery_city' => 'Makati',
    'delivery_province' => 'Metro Manila',
    'delivery_postal_code' => '1200',
    'total_amount' => 1200.00,
    'subtotal_amount' => 1100.00,
    'delivery_fee' => 100.00,
    'payment_method' => 'gcash',
    'payment_status' => 'completed',
    'is_refunded' => 0,
    'payment_eligible' => true,
    'payment_ineligible_reason' => null,
    'delivery_employee_id' => 101,
    'delivery_employee_name' => 'Ana Courier',
    'delivery_failure_reason' => 'Phone unreachable #3',
    'delivery_failed_at' => '2026-06-17 05:00:00',
    'rescheduled_date' => '2026-06-18',
    'items' => [['product_name' => 'Premium Dog Kibble 2kg', 'sku' => 'KIB-001', 'quantity' => 3, 'unit_price' => 366.67]],
], $sumRetry3);

$deliveryHtml = $renderView('delivery/orders.php', [
    'title' => 'Delivery Orders',
    'activeTab' => 'queue',
    'searchQuery' => '',
    'isCourier' => true,
    'isSuper' => false,
    'empId' => 102,
    'orders' => [$deliveryOrderFixture],
    'selectedOrder' => $deliveryOrderFixture,
    'todayDate' => '2026-06-18',
    'unremittedCodPayments' => [],
    'courierRemittances' => [],
]);
check(
    'AC-17a: Delivery portal renders Attempt 3 of 4, history, 3 mandatory accuracy checkboxes, redispatch form, and Attempt 4 void warning',
    str_contains($deliveryHtml, 'Attempt 3 of 4')
        && str_contains($deliveryHtml, 'action="/delivery/orders/500/redispatch"')
        && str_contains($deliveryHtml, 'name="confirm_items_match"')
        && str_contains($deliveryHtml, 'name="confirm_quantities_match"')
        && str_contains($deliveryHtml, 'name="confirm_no_damage"')
        && str_contains($deliveryHtml, 'Final Attempt Notice')
        && str_contains($deliveryHtml, 'Customer unavailable at address')
        && str_contains($deliveryHtml, 'Ben Rider')
);

// Delivery portal: unrescheduled failed order hides retry form
$unreschedOrder = array_merge($deliveryOrderFixture, DeliveryAttemptService::summarizeAttemptState(
    ['order_status' => 'delivery_failed', 'rescheduled_date' => null],
    array_slice($batchAtts[500], 0, 1),
    $t2
), ['rescheduled_date' => null]);
$deliveryBlockedHtml = $renderView('delivery/orders.php', [
    'activeTab' => 'history',
    'isCourier' => true,
    'empId' => 102,
    'orders' => [$unreschedOrder],
    'selectedOrder' => $unreschedOrder,
    'todayDate' => '2026-06-15',
    'unremittedCodPayments' => [],
    'courierRemittances' => [],
]);
check(
    'AC-17b: Delivery portal hides retry form when failed order awaits Receptionist rescheduling',
    !str_contains($deliveryBlockedHtml, 'action="/delivery/orders/500/redispatch"')
        && str_contains($deliveryBlockedHtml, 'Receptionist must reschedule this failed delivery first')
);

// Receptionist view: ordinary receptionist NEVER gets voided orders section; BM DOES
$voidFixture = array_merge($deliveryOrderFixture, [
    'order_id' => 777,
    'order_status' => 'void',
    'voided_at' => '2026-06-18 06:00:00',
    'voided_by_name' => 'Cara Driver',
    'delivery_failure_reason' => 'Refused package on final attempt',
    'delivery_attempts' => $batchAtts[500],
    'attempt_count' => 4,
]);
$recepOrdinaryHtml = $renderView('petstore_receptionist/orders.php', [
    'orders' => [$deliveryOrderFixture],
    'selectedOrder' => $deliveryOrderFixture,
    'todayDate' => '2026-06-18',
    'canManageVoidedOrders' => false,
    'voidedOrders' => [],
]);
$recepBmHtml = $renderView('petstore_receptionist/orders.php', [
    'orders' => [$deliveryOrderFixture],
    'selectedOrder' => null,
    'todayDate' => '2026-06-18',
    'canManageVoidedOrders' => true,
    'voidedOrders' => [$voidFixture],
]);
check(
    'AC-17c: Receptionist view hides voided section for ordinary receptionists and exposes removal action only when authorized',
    !str_contains($recepOrdinaryHtml, 'Voided Delivery Orders')
        && !str_contains($recepOrdinaryHtml, '#ORD-777')
        && str_contains($recepOrdinaryHtml, 'Delivery Attempt History (3 of 4)')
        && str_contains($recepBmHtml, 'Voided Delivery Orders')
        && str_contains($recepBmHtml, '#ORD-777')
        && str_contains($recepBmHtml, 'action="/manager/orders/777/remove-void"')
        && str_contains($recepBmHtml, 'name="csrf_token"')
);

// Manager view: Inventory Manager-only sees NO voided section and NO failure reasons; Pet Store BM sees voided section + removal form
$invOnlyOrder = $deliveryOrderFixture;
$invOnlyOrder['delivery_failure_reason'] = null;
foreach ($invOnlyOrder['delivery_attempts'] as &$ia) {
    $ia['failure_reason'] = null;
}
unset($ia);

$mgrNavBackup = ['unitId' => 1, 'unitName' => 'Pet Store', 'activeTab' => 'orders', 'isSuper' => false, 'unitQuery' => '', 'allUnits' => []];
$mgrInvHtml = $renderView('manager/orders.php', array_merge($mgrNavBackup, [
    'isInventoryManagerOnly' => true,
    'orders' => [$invOnlyOrder],
    'canManageVoidedOrders' => false,
    'voidedOrders' => [],
]));
$mgrBmHtml = $renderView('manager/orders.php', array_merge($mgrNavBackup, [
    'isInventoryManagerOnly' => false,
    'orders' => [$deliveryOrderFixture],
    'canViewVoidedOrders' => true,
    'canRemoveVoidedOrders' => true,
    'voidedOrders' => [$voidFixture],
]));
$mgrSuperHtml = $renderView('manager/orders.php', array_merge($mgrNavBackup, [
    'isSuper' => true,
    'isInventoryManagerOnly' => false,
    'orders' => [$deliveryOrderFixture],
    'canViewVoidedOrders' => true,
    'canRemoveVoidedOrders' => false,
    'voidedOrders' => [$voidFixture],
]));
check(
    'AC-17d: Manager orders view hides voided section from Inventory Manager, gives Super Admin read-only oversight without Remove form, and renders CSRF removal for Pet Store BM',
    !str_contains($mgrInvHtml, 'Voided Delivery Orders')
        && !str_contains($mgrInvHtml, 'Phone unreachable #3')
        && str_contains($mgrInvHtml, 'Attempt 3 of 4')
        && str_contains($mgrSuperHtml, 'Voided Delivery Orders')
        && str_contains($mgrSuperHtml, '#ORD-777')
        && !str_contains($mgrSuperHtml, '/remove-void')
        && str_contains($mgrBmHtml, 'Voided Delivery Orders')
        && str_contains($mgrBmHtml, '#ORD-777')
        && str_contains($mgrBmHtml, 'action="/manager/orders/777/remove-void"')
        && str_contains($mgrBmHtml, 'name="csrf_token"')
);

// Verify legacy NULL dispatched_at renders honestly as Unknown (legacy) without fabricating a timestamp
$legacyFixture = $deliveryOrderFixture;
$legacyFixture['delivery_attempts'][0]['dispatched_at'] = null;
$legacyDeliveryHtml = $renderView('delivery/orders.php', [
    'activeTab' => 'queue',
    'isCourier' => true,
    'empId' => 102,
    'orders' => [$legacyFixture],
    'selectedOrder' => $legacyFixture,
    'todayDate' => '2026-06-18',
    'unremittedCodPayments' => [],
    'courierRemittances' => [],
]);
check(
    'Corrective-3b: Delivery history view renders Unknown (legacy) when legacy attempt dispatched_at is NULL',
    str_contains($legacyDeliveryHtml, 'Unknown (legacy)')
);

// Controller SQL-level void suppression & 404 verification across all controllers
$orderCtrlSrc = (string)file_get_contents(dirname(__DIR__) . '/app/Controllers/OrderController.php');
$delivCtrlSrc = (string)file_get_contents(dirname(__DIR__) . '/app/Controllers/DeliveryController.php');
$recepCtrlSrc = (string)file_get_contents(dirname(__DIR__) . '/app/Controllers/PetStoreReceptionistController.php');
$mgrCtrlSrc   = (string)file_get_contents(dirname(__DIR__) . '/app/Controllers/ManagerController.php');
$saCtrlSrc    = (string)file_get_contents(dirname(__DIR__) . '/app/Controllers/SuperAdminController.php');

check(
    'AC-16: Customer OrderController::index() and show() both filter order_status <> void (direct access triggers 404)',
    substr_count($orderCtrlSrc, "o.order_status <> 'void'") >= 2
        && str_contains($orderCtrlSrc, '$s->fetch() ?: $this->notFound()')
);

$recepOrdersSlice = substr($recepCtrlSrc, (int)strpos($recepCtrlSrc, 'public function orders('), 3200);
$recepOrdersCodeOnly = (string)preg_replace('/\/\/[^\r\n]*/', '', $recepOrdersSlice);
check(
    'AC-17e: Delivery, Receptionist (list/fallback/showOrder/daily stats), Manager, and SuperAdmin queries all exclude void orders and eliminate SQL CURDATE() on receptionist delivery orders',
    substr_count($delivCtrlSrc, "co.order_status <> 'void'") >= 2
        && substr_count($recepCtrlSrc, "co.order_status <> 'void'") >= 3
        && str_contains($recepCtrlSrc, "co.order_status NOT IN ('cancelled', 'void')")
        && !str_contains($recepOrdersCodeOnly, 'CURDATE()')
        && substr_count($mgrCtrlSrc, "co.order_status <> 'void'") >= 2
        && str_contains($saCtrlSrc, "order_status <> 'void'")
        && str_contains($saCtrlSrc, "order_status NOT IN ('cancelled', 'void')")
);

// Verify SQL migration 038 exists and encodes core relational constraints
$mig038 = (string)file_get_contents(dirname(__DIR__) . '/database/migrations/038_failed_delivery_attempt_lifecycle.sql');
$mig038Down = (string)file_get_contents(dirname(__DIR__) . '/database/migrations/down/038_failed_delivery_attempt_lifecycle.down.sql');
check(
    'Migration 038 defines void ENUM, delivery_attempt table, attempt 1..4 CHECK, unique constraints, composite FK, and rollback script',
    str_contains($mig038, "'delivery_failed','void'")
        && str_contains($mig038, 'CREATE TABLE IF NOT EXISTS delivery_attempt')
        && str_contains($mig038, 'UNIQUE KEY uk_da_order_attempt_num (order_id, attempt_number)')
        && str_contains($mig038, 'UNIQUE KEY uk_da_active_order (active_order_id)')
        && str_contains($mig038, 'CHECK (attempt_number BETWEEN 1 AND 4)')
        && str_contains($mig038, 'FOREIGN KEY (order_id, business_unit_id)')
        && str_contains($mig038, 'void_removed_by_employee_id')
        && str_contains($mig038Down, 'DROP TABLE IF EXISTS delivery_attempt')
);

// Verify forward migration 039 & rollback companion
$mig039 = (string)file_get_contents(dirname(__DIR__) . '/database/migrations/039_delivery_attempt_nullable_legacy_dispatched_at.sql');
$mig039Down = (string)file_get_contents(dirname(__DIR__) . '/database/migrations/down/039_delivery_attempt_nullable_legacy_dispatched_at.down.sql');
check(
    'Corrective-3c: Forward migration 039 makes dispatched_at nullable, adds retry CHECK constraint, avoids rewriting rows, and has safe rollback companion',
    str_contains($mig039, 'MODIFY COLUMN dispatched_at DATETIME NULL DEFAULT NULL')
        && str_contains($mig039, 'CHECK (attempt_number = 1 OR dispatched_at IS NOT NULL)')
        && !str_contains($mig039, 'UPDATE delivery_attempt')
        && str_contains($mig039Down, 'DROP CHECK chk_da_retry_dispatched_at')
        && str_contains($mig039Down, 'WHERE dispatched_at IS NULL')
);

// =========================================================================
// Migration 040: Behavioral verification of conservative legacy backfill correction
// =========================================================================
$mig040 = (string)file_get_contents(dirname(__DIR__) . '/database/migrations/040_correct_legacy_failed_attempt_dispatched_at.sql');
$mig040Down = (string)file_get_contents(dirname(__DIR__) . '/database/migrations/down/040_correct_legacy_failed_attempt_dispatched_at.down.sql');

// Extract the exact UPDATE statement from Migration 040 and execute it against seeded provenance scenarios
$upd040Pos = strpos($mig040, 'UPDATE delivery_attempt AS da');
$upd040Sql = $upd040Pos !== false ? trim(substr($mig040, $upd040Pos)) : '';
$upd040Sql = rtrim($upd040Sql, ';');

$db040 = buildSeededDb();
$db040->state['schema_migrations'] = [
    '038_failed_delivery_attempt_lifecycle.sql' => '2026-06-15 00:00:00',
];
$db040->state['delivery_attempt'] = [
    // 1. Legacy backfilled failed Attempt #1 (created during Migration 038, pre-038 failure) -> MUST be nulled
    1 => [
        'attempt_id' => 1, 'order_id' => 901, 'business_unit_id' => 1, 'attempt_number' => 1,
        'courier_employee_id' => 101, 'dispatched_by_user_id' => 1,
        'dispatched_at' => '2026-06-10 08:30:00', 'outcome' => 'failed',
        'failure_reason' => 'Customer unavailable', 'failed_at' => '2026-06-10 08:30:00',
        'completed_at' => null, 'confirmed_items_match' => 0, 'confirmed_quantities_match' => 0,
        'confirmed_no_damage' => 0, 'confirmed_by_employee_id' => null, 'confirmed_at' => null,
        'created_at' => '2026-06-15 00:00:00', 'updated_at' => '2026-06-15 00:00:00',
    ],
    // 2. Legacy backfilled failed Attempt #1 with Migration-038 sentinel failure reason (no schema_migrations needed) -> MUST be nulled
    2 => [
        'attempt_id' => 2, 'order_id' => 902, 'business_unit_id' => 1, 'attempt_number' => 1,
        'courier_employee_id' => 102, 'dispatched_by_user_id' => 2,
        'dispatched_at' => '2026-06-11 09:00:00', 'outcome' => 'failed',
        'failure_reason' => 'Delivery failure recorded prior to attempt tracking', 'failed_at' => '2026-06-11 09:00:00',
        'completed_at' => null, 'confirmed_items_match' => 0, 'confirmed_quantities_match' => 0,
        'confirmed_no_damage' => 0, 'confirmed_by_employee_id' => null, 'confirmed_at' => null,
        'created_at' => '2026-06-15 00:00:00', 'updated_at' => '2026-06-15 00:00:00',
    ],
    // 3. Genuine post-038 same-second dispatch & failure (has post-038 '; attempt:1' audit log) -> MUST be preserved
    3 => [
        'attempt_id' => 3, 'order_id' => 903, 'business_unit_id' => 1, 'attempt_number' => 1,
        'courier_employee_id' => 101, 'dispatched_by_user_id' => 1,
        'dispatched_at' => '2026-06-16 10:00:00', 'outcome' => 'failed',
        'failure_reason' => 'Immediate refusal', 'failed_at' => '2026-06-16 10:00:00',
        'completed_at' => null, 'confirmed_items_match' => 0, 'confirmed_quantities_match' => 0,
        'confirmed_no_damage' => 0, 'confirmed_by_employee_id' => null, 'confirmed_at' => null,
        'created_at' => '2026-06-16 10:00:00', 'updated_at' => '2026-06-16 10:00:00',
    ],
    // 4. Genuine post-038 Attempt #1 with dispatched_at < failed_at -> MUST be preserved
    4 => [
        'attempt_id' => 4, 'order_id' => 904, 'business_unit_id' => 1, 'attempt_number' => 1,
        'courier_employee_id' => 101, 'dispatched_by_user_id' => 1,
        'dispatched_at' => '2026-06-16 09:00:00', 'outcome' => 'failed',
        'failure_reason' => 'Not home', 'failed_at' => '2026-06-16 10:30:00',
        'completed_at' => null, 'confirmed_items_match' => 0, 'confirmed_quantities_match' => 0,
        'confirmed_no_damage' => 0, 'confirmed_by_employee_id' => null, 'confirmed_at' => null,
        'created_at' => '2026-06-16 09:00:00', 'updated_at' => '2026-06-16 10:30:00',
    ],
    // 5. Ambiguous post-038 row (created after 038, created_at == failed_at, no audit log, non-sentinel) -> conservatively preserved
    5 => [
        'attempt_id' => 5, 'order_id' => 905, 'business_unit_id' => 1, 'attempt_number' => 1,
        'courier_employee_id' => 101, 'dispatched_by_user_id' => 1,
        'dispatched_at' => '2026-06-17 11:00:00', 'outcome' => 'failed',
        'failure_reason' => 'Manual test row', 'failed_at' => '2026-06-17 11:00:00',
        'completed_at' => null, 'confirmed_items_match' => 0, 'confirmed_quantities_match' => 0,
        'confirmed_no_damage' => 0, 'confirmed_by_employee_id' => null, 'confirmed_at' => null,
        'created_at' => '2026-06-17 11:00:00', 'updated_at' => '2026-06-17 11:00:00',
    ],
    // 6. Retry Attempt #2 with same-second dispatched_at == failed_at -> MUST NEVER be nulled (retry constraint)
    6 => [
        'attempt_id' => 6, 'order_id' => 901, 'business_unit_id' => 1, 'attempt_number' => 2,
        'courier_employee_id' => 102, 'dispatched_by_user_id' => 2,
        'dispatched_at' => '2026-06-16 12:00:00', 'outcome' => 'failed',
        'failure_reason' => 'Retry failed immediately', 'failed_at' => '2026-06-16 12:00:00',
        'completed_at' => null, 'confirmed_items_match' => 1, 'confirmed_quantities_match' => 1,
        'confirmed_no_damage' => 1, 'confirmed_by_employee_id' => 102, 'confirmed_at' => '2026-06-16 12:00:00',
        'created_at' => '2026-06-16 12:00:00', 'updated_at' => '2026-06-16 12:00:00',
    ],
];
$db040->state['audit_log'] = [
    // Pre-038 failure audit for order 901 (no '; attempt:1;')
    1 => ['action_code' => 'delivery.failed', 'target_type' => 'customer_order', 'target_id' => 901, 'new_value' => 'status:delivery_failed; courier:101; reason:Customer unavailable'],
    // Post-038 dispatch & failure audit for order 903 (contains '; attempt:1')
    2 => ['action_code' => 'delivery.dispatched', 'target_type' => 'customer_order', 'target_id' => 903, 'new_value' => 'status:out_for_delivery; courier:101; attempt:1'],
    3 => ['action_code' => 'delivery.failed', 'target_type' => 'customer_order', 'target_id' => 903, 'new_value' => 'status:delivery_failed; courier:101; attempt:1; reason:Immediate refusal'],
];

$stmt040 = $db040->prepare($upd040Sql);
$stmt040->execute();
$firstRunAffected = $stmt040->rowCount();
// Re-running must be idempotent (0 rows affected)
$stmt040Again = $db040->prepare($upd040Sql);
$stmt040Again->execute();
$secondRunAffected = $stmt040Again->rowCount();

check(
    'Mig040-1: Backfilled legacy failed Attempt #1 rows are nulled while preserving failed_at, failure_reason, courier, and updated_at',
    $firstRunAffected === 2
        && $secondRunAffected === 0
        && $db040->state['delivery_attempt'][1]['dispatched_at'] === null
        && $db040->state['delivery_attempt'][1]['failed_at'] === '2026-06-10 08:30:00'
        && $db040->state['delivery_attempt'][1]['failure_reason'] === 'Customer unavailable'
        && (int)$db040->state['delivery_attempt'][1]['courier_employee_id'] === 101
        && $db040->state['delivery_attempt'][1]['updated_at'] === '2026-06-15 00:00:00'
        && $db040->state['delivery_attempt'][2]['dispatched_at'] === null
        && $db040->state['delivery_attempt'][2]['failed_at'] === '2026-06-11 09:00:00'
);

check(
    'Mig040-2: Genuine post-038 same-second Attempt #1, normal Attempt #1, ambiguous row, and Retry Attempt #2 are preserved intact',
    $db040->state['delivery_attempt'][3]['dispatched_at'] === '2026-06-16 10:00:00'
        && $db040->state['delivery_attempt'][4]['dispatched_at'] === '2026-06-16 09:00:00'
        && $db040->state['delivery_attempt'][5]['dispatched_at'] === '2026-06-17 11:00:00'
        && $db040->state['delivery_attempt'][6]['dispatched_at'] === '2026-06-16 12:00:00'
);

// Retry attempts (#2-#4) cannot be inserted with NULL dispatched_at (CHECK constraint enforcement)
$retryNullBlocked = false;
try {
    $insRetryNull = $db040->prepare(
        "INSERT INTO delivery_attempt (
            order_id, business_unit_id, attempt_number, courier_employee_id,
            dispatched_by_user_id, dispatched_at, outcome,
            confirmed_items_match, confirmed_quantities_match, confirmed_no_damage,
            confirmed_by_employee_id, confirmed_at
         ) VALUES (?, ?, ?, ?, ?, ?, 'in_progress', 1, 1, 1, ?, ?)"
    );
    $insRetryNull->execute([902, 1, 2, 102, 2, null, 102, '2026-06-18 10:00:00']);
} catch (PDOException $e) {
    $retryNullBlocked = str_contains($e->getMessage(), 'chk_da_retry_dispatched_at');
}
check(
    'Mig040-3: Retry attempts (#2-#4) cannot be inserted without a dispatch timestamp and Migration 040 rollback does not fabricate timestamps',
    $retryNullBlocked
        && str_contains($mig040, 'UPDATE delivery_attempt AS da')
        && str_contains($mig040, 'SET dispatched_at = NULL')
        && !str_contains($mig040, 'SET da.')
        && str_contains($mig040, "al.new_value LIKE '%; attempt:1'")
        && str_contains($mig040, '038_failed_delivery_attempt_lifecycle.sql')
        && !str_contains($mig040Down, 'UPDATE delivery_attempt')
        && str_contains($mig040Down, 'DO 0;')
);

$routesSrc = (string)file_get_contents(dirname(__DIR__) . '/public/index.php');
check(
    'Routes registered for courier retry redispatch and Business Manager voided-order soft removal',
    str_contains($routesSrc, "'/delivery/orders/{id}/redispatch', 'DeliveryController', 'redispatch'")
        && str_contains($routesSrc, "'/manager/orders/{id}/remove-void', 'ManagerController', 'removeVoidedOrder'")
        && str_contains($routesSrc, "'/manager/units/{unit_id}/orders/{id}/remove-void', 'ManagerController', 'removeVoidedOrderUnit'")
);

echo "\nResults: {$passed} passed, {$failed} failed\n";
exit($failed > 0 ? 1 : 0);
