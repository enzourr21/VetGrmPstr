<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\Database;
use App\Models\Audit;
use PDO;
use RuntimeException;
use Throwable;

/**
 * Multi-Unit 3-Tier COD Remittance Service (Units 1, 2, 3).
 *
 * State Machine (strictly DP-gated — pre-delivery orders have cod_remittance_stage = NULL
 * and NEVER enter trackers or bulk confirmation pools):
 *   1. DP completes COD delivery -> AWAITING_RECEPTIONIST
 *        - DP sees:           Pending Remittance
 *        - Receptionist sees: Waiting Handover (+ Confirm Remittance)
 *        - BM sees:           Waiting Handover (read-only)
 *   2. Receptionist confirms handover -> AWAITING_BM
 *        - DP sees:           Received
 *        - Receptionist sees: Pending Remittance
 *        - BM sees:           Pending Remittance (+ Confirm Remittance)
 *   3. Business Manager confirms handover -> RECEIVED_BY_BM
 *        - DP sees:           Received
 *        - Receptionist sees: Received
 *        - BM sees:           Received
 *
 * Keeps `customer_order.cod_remittance_stage`, `courier_cod_remittance`,
 * `courier_cod_remittance_allocation`, `courier_cod_remittance_receipt_event`,
 * and per-order `Audit::record()` entries atomically synchronized.
 */
final class CodRemittanceService
{
    public const STAGE_AWAITING_RECEPTIONIST = 'AWAITING_RECEPTIONIST';
    public const STAGE_AWAITING_BM = 'AWAITING_BM';
    public const STAGE_RECEIVED_BY_BM = 'RECEIVED_BY_BM';

    public const ERR_FORBIDDEN = 403;
    public const ERR_NOT_FOUND = 404;
    public const ERR_CONFLICT = 409;
    public const ERR_UNPROCESSABLE = 422;

    private PDO $db;

    public function __construct(?PDO $db = null)
    {
        $this->db = $db ?? Database::pdo();
    }

    /**
     * Canonical SQL expression for a delivery order's remittable COD cash amount
     * (product subtotal excluding courier delivery_fee, matching OD-10).
     */
    public static function remittableAmountSql(string $alias = 'co'): string
    {
        return "COALESCE(NULLIF({$alias}.subtotal_amount, 0), GREATEST(0, {$alias}.total_amount - COALESCE({$alias}.delivery_fee, 0)))";
    }

    /**
     * Compute the remittable COD cash amount in PHP from an order row.
     *
     * @param array<string, mixed> $order
     */
    public static function resolveRemittableAmount(array $order): float
    {
        $subtotal = isset($order['subtotal_amount']) && is_numeric($order['subtotal_amount'])
            ? (float)$order['subtotal_amount']
            : 0.0;
        if ($subtotal > 0.0) {
            return round($subtotal, 2);
        }
        $total = isset($order['total_amount']) && is_numeric($order['total_amount']) ? (float)$order['total_amount'] : 0.0;
        $fee = isset($order['delivery_fee']) && is_numeric($order['delivery_fee']) ? (float)$order['delivery_fee'] : 0.0;
        $diff = max(0.0, $total - $fee);
        return round($diff > 0.0 ? $diff : $total, 2);
    }

    /**
     * Map an order's `cod_remittance_stage` to role-specific display status, badge class, and actionability.
     *
     * @return array{label:string, badge:string, can_confirm:bool, filter_key:string}
     */
    public static function resolveRoleDisplay(?string $stage, string $role): array
    {
        $st = strtoupper(trim((string)$stage));
        if ($st === '') {
            return ['label' => '', 'badge' => 'neutral', 'can_confirm' => false, 'filter_key' => ''];
        }

        if ($role === 'dp') {
            return match ($st) {
                self::STAGE_AWAITING_RECEPTIONIST => [
                    'label' => 'Pending Remittance',
                    'badge' => 'warn',
                    'can_confirm' => false,
                    'filter_key' => 'pending_remittance',
                ],
                self::STAGE_AWAITING_BM, self::STAGE_RECEIVED_BY_BM => [
                    'label' => 'Received',
                    'badge' => 'ok',
                    'can_confirm' => false,
                    'filter_key' => 'received',
                ],
                default => ['label' => '', 'badge' => 'neutral', 'can_confirm' => false, 'filter_key' => ''],
            };
        }

        if ($role === 'receptionist') {
            return match ($st) {
                self::STAGE_AWAITING_RECEPTIONIST => [
                    'label' => 'Waiting Handover',
                    'badge' => 'warn',
                    'can_confirm' => true,
                    'filter_key' => 'waiting_handover',
                ],
                self::STAGE_AWAITING_BM => [
                    'label' => 'Pending Remittance',
                    'badge' => 'info',
                    'can_confirm' => false,
                    'filter_key' => 'pending_remittance',
                ],
                self::STAGE_RECEIVED_BY_BM => [
                    'label' => 'Received',
                    'badge' => 'ok',
                    'can_confirm' => false,
                    'filter_key' => 'received',
                ],
                default => ['label' => '', 'badge' => 'neutral', 'can_confirm' => false, 'filter_key' => ''],
            };
        }

        // Business Manager ('bm')
        return match ($st) {
            self::STAGE_AWAITING_RECEPTIONIST => [
                'label' => 'Waiting Handover',
                'badge' => 'neutral',
                'can_confirm' => false,
                'filter_key' => 'waiting_handover',
            ],
            self::STAGE_AWAITING_BM => [
                'label' => 'Pending Remittance',
                'badge' => 'warn',
                'can_confirm' => true,
                'filter_key' => 'pending_remittance',
            ],
            self::STAGE_RECEIVED_BY_BM => [
                'label' => 'Received',
                'badge' => 'ok',
                'can_confirm' => false,
                'filter_key' => 'received',
            ],
            default => ['label' => '', 'badge' => 'neutral', 'can_confirm' => false, 'filter_key' => ''],
        };
    }

    /**
     * DP Daily Remittance Tracker (Today in Asia/Manila) across Units 1–3.
     * Strictly counts ONLY DP-confirmed (`completed`) COD deliveries from today.
     *
     * @return array{
     *   today_label:string,
     *   total_collected_today:float,
     *   total_count_today:int,
     *   pending_remittance_total:float,
     *   pending_remittance_count:int,
     *   received_total:float,
     *   received_count:int
     * }
     */
    public function getDpDailyTracker(int $courierEmployeeId, bool $isSuper = false): array
    {
        $bounds = DeliveryAttemptService::philippineDayUtcBounds();
        $amtExpr = self::remittableAmountSql('co');

        $whereCourier = ($isSuper || $courierEmployeeId <= 0) ? '' : ' AND co.delivery_employee_id = ?';
        $sql = "SELECT
                    COUNT(*) AS total_cnt,
                    COALESCE(SUM({$amtExpr}), 0) AS total_amt,
                    COALESCE(SUM(CASE WHEN co.cod_remittance_stage = 'AWAITING_RECEPTIONIST' THEN 1 ELSE 0 END), 0) AS pending_cnt,
                    COALESCE(SUM(CASE WHEN co.cod_remittance_stage = 'AWAITING_RECEPTIONIST' THEN {$amtExpr} ELSE 0 END), 0) AS pending_amt,
                    COALESCE(SUM(CASE WHEN co.cod_remittance_stage IN ('AWAITING_BM', 'RECEIVED_BY_BM') THEN 1 ELSE 0 END), 0) AS received_cnt,
                    COALESCE(SUM(CASE WHEN co.cod_remittance_stage IN ('AWAITING_BM', 'RECEIVED_BY_BM') THEN {$amtExpr} ELSE 0 END), 0) AS received_amt
                FROM customer_order co
                WHERE co.fulfillment_method = 'delivery'
                  AND co.order_status = 'completed'
                  AND co.cod_remittance_stage IS NOT NULL
                  AND co.cod_collected_at >= ?
                  AND co.cod_collected_at < ?
                  {$whereCourier}
                  AND NOT EXISTS (
                      SELECT 1 FROM payment pr
                      WHERE pr.order_id = co.order_id
                        AND ((pr.payment_type = 'refund' AND pr.payment_status = 'completed') OR pr.payment_status = 'refunded')
                  )";
        $params = [$bounds['start_utc'], $bounds['end_utc']];
        if ($whereCourier !== '') {
            $params[] = $courierEmployeeId;
        }
        $stmt = $this->db->prepare($sql);
        $stmt->execute($params);
        $row = $stmt->fetch(PDO::FETCH_ASSOC) ?: [];

        return [
            'today_label' => date('M j, Y', strtotime((string)($bounds['today'] ?? date('Y-m-d')))),
            'total_collected_today' => round((float)($row['total_amt'] ?? 0), 2),
            'total_count_today' => (int)($row['total_cnt'] ?? 0),
            'pending_remittance_total' => round((float)($row['pending_amt'] ?? 0), 2),
            'pending_remittance_count' => (int)($row['pending_cnt'] ?? 0),
            'received_total' => round((float)($row['received_amt'] ?? 0), 2),
            'received_count' => (int)($row['received_cnt'] ?? 0),
        ];
    }

    /**
     * Unit-scoped Daily Remittance Tracker for Receptionist and Business Manager (Today in Asia/Manila).
     * Strictly counts ONLY DP-confirmed (`completed`) COD deliveries for `$businessUnitId` today.
     *
     * @return array{
     *   today_label:string,
     *   total_delivered_today:float,
     *   total_count_today:int,
     *   waiting_handover_total:float,
     *   waiting_handover_count:int,
     *   pending_remittance_total:float,
     *   pending_remittance_count:int,
     *   received_total:float,
     *   received_count:int
     * }
     */
    public function getUnitDailyTracker(int $businessUnitId): array
    {
        $bounds = DeliveryAttemptService::philippineDayUtcBounds();
        $amtExpr = self::remittableAmountSql('co');

        $sql = "SELECT
                    COUNT(*) AS total_cnt,
                    COALESCE(SUM({$amtExpr}), 0) AS total_amt,
                    COALESCE(SUM(CASE WHEN co.cod_remittance_stage = 'AWAITING_RECEPTIONIST' THEN 1 ELSE 0 END), 0) AS waiting_cnt,
                    COALESCE(SUM(CASE WHEN co.cod_remittance_stage = 'AWAITING_RECEPTIONIST' THEN {$amtExpr} ELSE 0 END), 0) AS waiting_amt,
                    COALESCE(SUM(CASE WHEN co.cod_remittance_stage = 'AWAITING_BM' THEN 1 ELSE 0 END), 0) AS pending_cnt,
                    COALESCE(SUM(CASE WHEN co.cod_remittance_stage = 'AWAITING_BM' THEN {$amtExpr} ELSE 0 END), 0) AS pending_amt,
                    COALESCE(SUM(CASE WHEN co.cod_remittance_stage = 'RECEIVED_BY_BM' THEN 1 ELSE 0 END), 0) AS received_cnt,
                    COALESCE(SUM(CASE WHEN co.cod_remittance_stage = 'RECEIVED_BY_BM' THEN {$amtExpr} ELSE 0 END), 0) AS received_amt
                FROM customer_order co
                WHERE co.business_unit_id = ?
                  AND co.fulfillment_method = 'delivery'
                  AND co.order_status = 'completed'
                  AND co.cod_remittance_stage IS NOT NULL
                  AND co.cod_collected_at >= ?
                  AND co.cod_collected_at < ?
                  AND NOT EXISTS (
                      SELECT 1 FROM payment pr
                      WHERE pr.order_id = co.order_id
                        AND ((pr.payment_type = 'refund' AND pr.payment_status = 'completed') OR pr.payment_status = 'refunded')
                  )";
        $stmt = $this->db->prepare($sql);
        $stmt->execute([$businessUnitId, $bounds['start_utc'], $bounds['end_utc']]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC) ?: [];

        return [
            'today_label' => date('M j, Y', strtotime((string)($bounds['today'] ?? date('Y-m-d')))),
            'total_delivered_today' => round((float)($row['total_amt'] ?? 0), 2),
            'total_count_today' => (int)($row['total_cnt'] ?? 0),
            'waiting_handover_total' => round((float)($row['waiting_amt'] ?? 0), 2),
            'waiting_handover_count' => (int)($row['waiting_cnt'] ?? 0),
            'pending_remittance_total' => round((float)($row['pending_amt'] ?? 0), 2),
            'pending_remittance_count' => (int)($row['pending_cnt'] ?? 0),
            'received_total' => round((float)($row['received_amt'] ?? 0), 2),
            'received_count' => (int)($row['received_cnt'] ?? 0),
        ];
    }

    /**
     * Unit-scoped actionable COD remittance summary (DP-gated: completed COD deliveries
     * awaiting Receptionist handover or awaiting Business Manager confirmation).
     *
     * @return array{
     *   waiting_handover_total:float,
     *   waiting_handover_count:int,
     *   pending_remittance_total:float,
     *   pending_remittance_count:int
     * }
     */
    public function getUnitActionableRemittanceSummary(int $businessUnitId): array
    {
        $amtExpr = self::remittableAmountSql('co');
        $sql = "SELECT
                    COALESCE(SUM(CASE WHEN co.cod_remittance_stage = 'AWAITING_RECEPTIONIST' THEN 1 ELSE 0 END), 0) AS waiting_cnt,
                    COALESCE(SUM(CASE WHEN co.cod_remittance_stage = 'AWAITING_RECEPTIONIST' THEN {$amtExpr} ELSE 0 END), 0) AS waiting_amt,
                    COALESCE(SUM(CASE WHEN co.cod_remittance_stage IN ('AWAITING_RECEPTIONIST', 'AWAITING_BM') THEN 1 ELSE 0 END), 0) AS pending_cnt,
                    COALESCE(SUM(CASE WHEN co.cod_remittance_stage IN ('AWAITING_RECEPTIONIST', 'AWAITING_BM') THEN {$amtExpr} ELSE 0 END), 0) AS pending_amt
                FROM customer_order co
                WHERE co.business_unit_id = ?
                  AND co.fulfillment_method = 'delivery'
                  AND co.order_status = 'completed'
                  AND co.cod_remittance_stage IN ('AWAITING_RECEPTIONIST', 'AWAITING_BM')
                  AND NOT EXISTS (
                      SELECT 1 FROM payment pr
                      WHERE pr.order_id = co.order_id
                        AND ((pr.payment_type = 'refund' AND pr.payment_status = 'completed') OR pr.payment_status = 'refunded')
                  )";
        $stmt = $this->db->prepare($sql);
        $stmt->execute([$businessUnitId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC) ?: [];

        return [
            'waiting_handover_total' => round((float)($row['waiting_amt'] ?? 0), 2),
            'waiting_handover_count' => (int)($row['waiting_cnt'] ?? 0),
            'pending_remittance_total' => round((float)($row['pending_amt'] ?? 0), 2),
            'pending_remittance_count' => (int)($row['pending_cnt'] ?? 0),
        ];
    }

    /**
     * Compute the top-bar `Handover: ₱n` amount for DP, Receptionist (Units 1–3), or BM (Units 1–3).
     * Strictly DP-confirmed COD deliveries only:
     * - DP: AWAITING_RECEPTIONIST for this rider across Units 1–3 (or all units for Super Admin oversight).
     * - Receptionist: AWAITING_RECEPTIONIST + AWAITING_BM for this unit (only reduces when BM confirms RECEIVED_BY_BM).
     * - BM: AWAITING_RECEPTIONIST + AWAITING_BM for this unit (only reduces when BM confirms RECEIVED_BY_BM).
     */
    public static function getNavHandoverAmount(
        PDO $db,
        string $role,
        int $unitId = 0,
        int $empId = 0,
        bool $isSuper = false
    ): float {
        try {
            $amtExpr = self::remittableAmountSql('co');
            if ($role === 'dp') {
                $sql = "SELECT COALESCE(SUM({$amtExpr}), 0)
                        FROM customer_order co
                        WHERE co.business_unit_id IN (1, 2, 3)
                          AND co.fulfillment_method = 'delivery'
                          AND co.order_status = 'completed'
                          AND co.cod_remittance_stage = 'AWAITING_RECEPTIONIST'
                          AND NOT EXISTS (
                              SELECT 1 FROM payment pr
                              WHERE pr.order_id = co.order_id
                                AND ((pr.payment_type = 'refund' AND pr.payment_status = 'completed') OR pr.payment_status = 'refunded')
                          )";
                $params = [];
                if (!$isSuper && $empId > 0) {
                    $sql .= " AND co.delivery_employee_id = ?";
                    $params[] = $empId;
                }
                $st = $db->prepare($sql);
                $st->execute($params);
                return round((float)$st->fetchColumn(), 2);
            }

            if ($unitId <= 0) {
                return 0.0;
            }
            $st = $db->prepare(
                "SELECT COALESCE(SUM({$amtExpr}), 0)
                 FROM customer_order co
                 WHERE co.business_unit_id = ?
                   AND co.fulfillment_method = 'delivery'
                   AND co.order_status = 'completed'
                   AND co.cod_remittance_stage IN ('AWAITING_RECEPTIONIST', 'AWAITING_BM')
                   AND NOT EXISTS (
                       SELECT 1 FROM payment pr
                       WHERE pr.order_id = co.order_id
                         AND ((pr.payment_type = 'refund' AND pr.payment_status = 'completed') OR pr.payment_status = 'refunded')
                   )"
            );
            $st->execute([$unitId]);
            return round((float)$st->fetchColumn(), 2);
        } catch (\Throwable $e) {
            return 0.0;
        }
    }

    /**
     * DP summary metrics for /delivery/orders:
     * - pending_remittance_total & count: all DP-confirmed COD deliveries in AWAITING_RECEPTIONIST
     * - all_time_earnings_total & count: sum of delivery_fee across all completed deliveries for this DP across Units 1–3
     *
     * @return array{pending_remittance_total:float, pending_remittance_count:int, all_time_earnings_total:float, all_time_completed_count:int}
     */
    public function getDpSummaryMetrics(int $dpEmployeeId, bool $isSuperAdmin = false): array
    {
        $amtExpr = self::remittableAmountSql('co');
        $empFilter = (!$isSuperAdmin && $dpEmployeeId > 0) ? ' AND co.delivery_employee_id = ?' : '';
        $params = (!$isSuperAdmin && $dpEmployeeId > 0) ? [$dpEmployeeId] : [];

        $remStmt = $this->db->prepare(
            "SELECT COUNT(*) AS cnt, COALESCE(SUM({$amtExpr}), 0) AS amt
             FROM customer_order co
             WHERE co.business_unit_id IN (1, 2, 3)
               AND co.fulfillment_method = 'delivery'
               AND co.order_status = 'completed'
               AND co.cod_remittance_stage = 'AWAITING_RECEPTIONIST'
               {$empFilter}
               AND NOT EXISTS (
                   SELECT 1 FROM payment pr
                   WHERE pr.order_id = co.order_id
                     AND ((pr.payment_type = 'refund' AND pr.payment_status = 'completed') OR pr.payment_status = 'refunded')
               )"
        );
        $remStmt->execute($params);
        $remRow = $remStmt->fetch(PDO::FETCH_ASSOC) ?: [];

        $earnStmt = $this->db->prepare(
            "SELECT COUNT(*) AS cnt, COALESCE(SUM(COALESCE(co.delivery_fee, 0)), 0) AS fees
             FROM customer_order co
             WHERE co.business_unit_id IN (1, 2, 3)
               AND co.fulfillment_method = 'delivery'
               AND co.order_status = 'completed'
               {$empFilter}"
        );
        $earnStmt->execute($params);
        $earnRow = $earnStmt->fetch(PDO::FETCH_ASSOC) ?: [];

        return [
            'pending_remittance_total' => round((float)($remRow['amt'] ?? 0), 2),
            'pending_remittance_count' => (int)($remRow['cnt'] ?? 0),
            'all_time_earnings_total' => round((float)($earnRow['fees'] ?? 0), 2),
            'all_time_completed_count' => (int)($earnRow['cnt'] ?? 0),
        ];
    }

    /**
     * List distinct Delivery Personnel riders who have COD delivery orders for a unit (for Receptionist DP filter).
     *
     * @return list<array{employee_id:int, name:string}>
     */
    public function listUnitCodRiders(int $businessUnitId): array
    {
        $stmt = $this->db->prepare(
            "SELECT DISTINCT e.employee_id, CONCAT(e.first_name, ' ', e.last_name) AS name
             FROM customer_order co
             JOIN employee e ON e.employee_id = co.delivery_employee_id
             WHERE co.business_unit_id = ?
               AND co.fulfillment_method = 'delivery'
               AND co.cod_remittance_stage IS NOT NULL
             ORDER BY name ASC"
        );
        $stmt->execute([$businessUnitId]);
        return array_map(
            static fn(array $r): array => [
                'employee_id' => (int)$r['employee_id'],
                'name' => trim((string)$r['name']),
            ],
            $stmt->fetchAll(PDO::FETCH_ASSOC) ?: []
        );
    }

    /**
     * List all unit COD delivery orders eligible for Bulk Receive for the given role.
     * - Receptionist: AWAITING_RECEPTIONIST (Waiting Handover from Delivery Personnel)
     * - BM: AWAITING_BM (awaiting Business Manager receipt confirmation)
     *
     * @return list<array{order_id:int, customer_name:string, delivery_employee_name:string, total_amount:float, remittable_amount:float, cod_remittance_stage:string}>
     */
    public function listWaitingHandoverOrdersForUnit(int $businessUnitId, string $role): array
    {
        $targetStage = $role === 'bm'
            ? self::STAGE_AWAITING_BM
            : self::STAGE_AWAITING_RECEPTIONIST;

        $stmt = $this->db->prepare(
            "SELECT co.order_id, co.total_amount, co.delivery_fee, co.cod_remittance_stage,
                    CONCAT(c.first_name, ' ', c.last_name) AS customer_name,
                    CONCAT(COALESCE(e.first_name, ''), ' ', COALESCE(e.last_name, '')) AS delivery_employee_name
             FROM customer_order co
             JOIN customer c ON c.customer_id = co.customer_id
             LEFT JOIN employee e ON e.employee_id = co.delivery_employee_id
             WHERE co.business_unit_id = ?
               AND co.fulfillment_method = 'delivery'
               AND co.order_status = 'completed'
               AND co.cod_remittance_stage = ?
               AND NOT EXISTS (
                   SELECT 1 FROM payment pr
                   WHERE pr.order_id = co.order_id
                     AND ((pr.payment_type = 'refund' AND pr.payment_status = 'completed') OR pr.payment_status = 'refunded')
               )
             ORDER BY co.order_id DESC"
        );
        $stmt->execute([$businessUnitId, $targetStage]);
        $rows = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) ?: [] as $r) {
            $rows[] = [
                'order_id' => (int)$r['order_id'],
                'customer_name' => trim((string)($r['customer_name'] ?? '')),
                'delivery_employee_name' => trim((string)($r['delivery_employee_name'] ?? '')),
                'total_amount' => round((float)($r['total_amount'] ?? 0), 2),
                'remittable_amount' => self::resolveRemittableAmount($r),
                'cod_remittance_stage' => (string)($r['cod_remittance_stage'] ?? ''),
            ];
        }
        return $rows;
    }

    /**
     * Stage 2: Receptionist confirms COD cash handover from Delivery Personnel (single or bulk).
     * Strictly requires: matching `business_unit_id`, `order_status = 'completed'`, `cod_remittance_stage = 'AWAITING_RECEPTIONIST'`.
     * Atomically transitions all selected orders to `AWAITING_BM`, logs synchronized receipt events, and writes per-order Audit rows.
     *
     * @param array<int, int|string> $rawOrderIds
     * @return array{ok:bool, confirmed_count:int, total_amount:float, order_ids:list<int>}
     */
    public function confirmReceptionistHandover(
        array $rawOrderIds,
        int $businessUnitId,
        int $actorUserId,
        int $actorEmployeeId
    ): array {
        return $this->confirmStageTransition(
            $rawOrderIds,
            $businessUnitId,
            $actorUserId,
            $actorEmployeeId,
            self::STAGE_AWAITING_RECEPTIONIST,
            self::STAGE_AWAITING_BM,
            'receptionist'
        );
    }

    /**
     * Stage 3: Business Manager confirms COD cash handover from Receptionist (single or bulk).
     * Strictly requires: matching `business_unit_id`, `order_status = 'completed'`, `cod_remittance_stage = 'AWAITING_BM'`.
     * Rejects `AWAITING_RECEPTIONIST` (still with rider), pre-delivery, or already-received orders with 409 Conflict.
     * Atomically transitions all selected orders to `RECEIVED_BY_BM`, updates remittance batch & receipt event, and writes per-order Audit rows.
     *
     * @param array<int, int|string> $rawOrderIds
     * @return array{ok:bool, confirmed_count:int, total_amount:float, order_ids:list<int>}
     */
    public function confirmBmHandover(
        array $rawOrderIds,
        int $businessUnitId,
        int $actorUserId,
        int $actorEmployeeId
    ): array {
        return $this->confirmStageTransition(
            $rawOrderIds,
            $businessUnitId,
            $actorUserId,
            $actorEmployeeId,
            self::STAGE_AWAITING_BM,
            self::STAGE_RECEIVED_BY_BM,
            'business_manager'
        );
    }

    /**
     * @param array<int, int|string> $rawOrderIds
     * @return array{ok:bool, confirmed_count:int, total_amount:float, order_ids:list<int>}
     */
    private function confirmStageTransition(
        array $rawOrderIds,
        int $businessUnitId,
        int $actorUserId,
        int $actorEmployeeId,
        string $expectedStage,
        string $nextStage,
        string $ackRole
    ): array {
        $orderIds = [];
        foreach ($rawOrderIds as $raw) {
            if (is_int($raw) && $raw > 0) {
                $orderIds[$raw] = $raw;
            } elseif (is_string($raw) && ctype_digit(trim($raw)) && (int)trim($raw) > 0) {
                $id = (int)trim($raw);
                $orderIds[$id] = $id;
            }
        }
        $orderIds = array_values($orderIds);
        sort($orderIds);

        if ($orderIds === []) {
            throw new RuntimeException('Select at least one eligible COD order to confirm remittance.', self::ERR_UNPROCESSABLE);
        }
        if ($businessUnitId <= 0 || $actorUserId <= 0 || $actorEmployeeId <= 0) {
            throw new RuntimeException('Valid staff authentication and business unit scope are required.', self::ERR_FORBIDDEN);
        }

        $startedTx = !$this->db->inTransaction();
        if ($startedTx) {
            $this->db->exec('SET TRANSACTION ISOLATION LEVEL READ COMMITTED');
            $this->db->beginTransaction();
        }

        try {
            $ph = implode(',', array_fill(0, count($orderIds), '?'));
            $lockStmt = $this->db->prepare(
                "SELECT co.order_id, co.business_unit_id, co.fulfillment_method, co.order_status,
                        co.delivery_employee_id, co.subtotal_amount, co.delivery_fee, co.total_amount,
                        co.cod_remittance_stage, co.cod_collected_at,
                        p.payment_id, p.payment_method, p.payment_status, p.amount AS payment_amount,
                        EXISTS(
                            SELECT 1 FROM payment pr
                            WHERE pr.order_id = co.order_id
                              AND ((pr.payment_type = 'refund' AND pr.payment_status = 'completed') OR pr.payment_status = 'refunded')
                        ) AS is_refunded
                 FROM customer_order co
                 LEFT JOIN payment p ON p.payment_id = (
                     SELECT p2.payment_id
                     FROM payment p2
                     WHERE p2.order_id = co.order_id
                       AND p2.payment_type = 'payment'
                     ORDER BY (p2.payment_status = 'completed') DESC, p2.payment_id DESC
                     LIMIT 1
                 )
                 WHERE co.order_id IN ({$ph})
                 ORDER BY co.order_id ASC
                 FOR UPDATE"
            );
            $lockStmt->execute($orderIds);
            $lockedRows = [];
            foreach ($lockStmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
                $lockedRows[(int)$r['order_id']] = $r;
            }

            $totalRemitted = 0.0;
            $confirmedIds = [];

            foreach ($orderIds as $oid) {
                $order = $lockedRows[$oid] ?? null;
                if (!$order) {
                    throw new RuntimeException("Order #ORD-{$oid} was not found.", self::ERR_NOT_FOUND);
                }
                if ((int)$order['business_unit_id'] !== $businessUnitId) {
                    throw new RuntimeException(
                        "Order #ORD-{$oid} does not belong to your active business unit.",
                        self::ERR_FORBIDDEN
                    );
                }
                if ((string)$order['fulfillment_method'] !== 'delivery' || (string)$order['order_status'] !== 'completed') {
                    throw new RuntimeException(
                        "Order #ORD-{$oid} is not a DP-confirmed delivered order and cannot be remitted yet.",
                        self::ERR_CONFLICT
                    );
                }
                if (!empty($order['is_refunded'])) {
                    throw new RuntimeException(
                        "Order #ORD-{$oid} has been refunded and cannot be confirmed for COD remittance.",
                        self::ERR_CONFLICT
                    );
                }
                $payMethod = strtolower(trim((string)($order['payment_method'] ?? '')));
                $payStatus = strtolower(trim((string)($order['payment_status'] ?? '')));
                if (!in_array($payMethod, ['cod', 'cash'], true) || $payStatus !== 'completed') {
                    throw new RuntimeException(
                        "Order #ORD-{$oid} does not have a completed COD payment.",
                        self::ERR_CONFLICT
                    );
                }

                $curStage = strtoupper(trim((string)($order['cod_remittance_stage'] ?? '')));
                if ($curStage !== $expectedStage) {
                    if ($ackRole === 'business_manager' && $curStage === self::STAGE_AWAITING_RECEPTIONIST) {
                        throw new RuntimeException(
                            "Order #ORD-{$oid} is still Waiting Handover from Delivery Personnel. Receptionist must confirm handover before Business Manager.",
                            self::ERR_CONFLICT
                        );
                    }
                    if ($curStage === self::STAGE_RECEIVED_BY_BM || $curStage === $nextStage) {
                        throw new RuntimeException(
                            "Order #ORD-{$oid} has already been confirmed for this remittance step.",
                            self::ERR_CONFLICT
                        );
                    }
                    throw new RuntimeException(
                        "Order #ORD-{$oid} is not eligible for this remittance confirmation (current stage: " . ($curStage ?: 'NOT_DELIVERED') . ').',
                        self::ERR_CONFLICT
                    );
                }

                $remittableAmt = self::resolveRemittableAmount($order);
                $paymentId = (int)($order['payment_id'] ?? 0);

                if ($ackRole === 'receptionist') {
                    $upd = $this->db->prepare(
                        "UPDATE customer_order
                         SET cod_remittance_stage = 'AWAITING_BM',
                             receptionist_confirmed_by_employee_id = ?,
                             receptionist_confirmed_at = UTC_TIMESTAMP(),
                             updated_at = NOW()
                         WHERE order_id = ?
                           AND business_unit_id = ?
                           AND cod_remittance_stage = 'AWAITING_RECEPTIONIST'"
                    );
                    $upd->execute([$actorEmployeeId, $oid, $businessUnitId]);
                } else {
                    $upd = $this->db->prepare(
                        "UPDATE customer_order
                         SET cod_remittance_stage = 'RECEIVED_BY_BM',
                             bm_confirmed_by_employee_id = ?,
                             bm_confirmed_at = UTC_TIMESTAMP(),
                             updated_at = NOW()
                         WHERE order_id = ?
                           AND business_unit_id = ?
                           AND cod_remittance_stage = 'AWAITING_BM'"
                    );
                    $upd->execute([$actorEmployeeId, $oid, $businessUnitId]);
                }

                if ($upd->rowCount() !== 1) {
                    throw new RuntimeException(
                        "Order #ORD-{$oid} could not be confirmed due to a concurrent update.",
                        self::ERR_CONFLICT
                    );
                }

                // Synchronize with courier_cod_remittance, allocation, and receipt event tables
                if ($paymentId > 0) {
                    $this->syncRemittanceAuditRecordsInTransaction(
                        $order,
                        $paymentId,
                        $businessUnitId,
                        $remittableAmt,
                        $ackRole,
                        $actorEmployeeId,
                        $actorUserId
                    );
                }

                $auditAction = $ackRole === 'receptionist'
                    ? 'order.cod_remittance.receptionist_confirmed'
                    : 'order.cod_remittance.bm_confirmed';
                $roleLabel = $ackRole === 'receptionist' ? 'Receptionist' : 'Business Manager';

                Audit::record(
                    $this->db,
                    $auditAction,
                    sprintf(
                        '%s confirmed COD remittance handover of ₱%s for Order #ORD-%d (%s -> %s).',
                        $roleLabel,
                        number_format($remittableAmt, 2, '.', ''),
                        $oid,
                        $expectedStage,
                        $nextStage
                    ),
                    $businessUnitId,
                    $actorUserId,
                    $actorEmployeeId,
                    "cod_remittance_stage:{$expectedStage}",
                    "cod_remittance_stage:{$nextStage}",
                    'customer_order',
                    $oid
                );

                $totalRemitted += $remittableAmt;
                $confirmedIds[] = $oid;
            }

            if ($startedTx) {
                $this->db->commit();
            }

            return [
                'ok' => true,
                'confirmed_count' => count($confirmedIds),
                'total_amount' => round($totalRemitted, 2),
                'order_ids' => $confirmedIds,
            ];
        } catch (Throwable $e) {
            if ($startedTx && $this->db->inTransaction()) {
                $this->db->rollBack();
            }
            if ($e instanceof RuntimeException) {
                throw $e;
            }
            throw new RuntimeException('Failed to confirm COD remittance: ' . $e->getMessage(), 500, $e);
        }
    }

    /**
     * Keep courier_cod_remittance, courier_cod_remittance_allocation, and
     * courier_cod_remittance_receipt_event synchronized inside the active transaction.
     *
     * @param array<string, mixed> $order
     */
    private function syncRemittanceAuditRecordsInTransaction(
        array $order,
        int $paymentId,
        int $businessUnitId,
        float $remittableAmt,
        string $ackRole,
        int $actorEmployeeId,
        int $actorUserId
    ): void {
        $orderId = (int)$order['order_id'];
        $allocStmt = $this->db->prepare(
            "SELECT allocation_id, remittance_id
             FROM courier_cod_remittance_allocation
             WHERE payment_id = ? AND allocation_status = 'active'
             LIMIT 1
             FOR UPDATE"
        );
        $allocStmt->execute([$paymentId]);
        $alloc = $allocStmt->fetch(PDO::FETCH_ASSOC);

        if (!$alloc) {
            $courierEmpId = (int)($order['delivery_employee_id'] ?? $actorEmployeeId);
            $amtFormatted = number_format(max(0.01, $remittableAmt), 2, '.', '');
            $ref = 'RMT-' . gmdate('YmdHis') . '-' . strtoupper(bin2hex(random_bytes(4)));

            $insHdr = $this->db->prepare(
                "INSERT INTO courier_cod_remittance
                 (remittance_reference, business_unit_id, courier_employee_id, expected_total, remitted_total, verified_total,
                  remittance_status, submitted_at, verified_by_employee_id, verified_at, notes)
                 VALUES (?, ?, ?, ?, ?, NULL, 'submitted', UTC_TIMESTAMP(), NULL, NULL, ?)"
            );
            $insHdr->execute([
                $ref,
                $businessUnitId,
                $courierEmpId,
                $amtFormatted,
                $amtFormatted,
                "Synchronized COD remittance for Order #ORD-{$orderId}",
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
                $amtFormatted,
                $amtFormatted,
            ]);
            $allocationId = (int)$this->db->lastInsertId();
        } else {
            $allocationId = (int)$alloc['allocation_id'];
            $remittanceId = (int)$alloc['remittance_id'];
        }

        // Append-only receipt event (INSERT IGNORE prevents duplicate unique-key collision on legacy synced rows)
        $insEvt = $this->db->prepare(
            "INSERT IGNORE INTO courier_cod_remittance_receipt_event
             (allocation_id, remittance_id, business_unit_id, acknowledgment_role,
              acknowledged_by_employee_id, acknowledged_by_user_account_id, acknowledged_at)
             VALUES (?, ?, ?, ?, ?, ?, UTC_TIMESTAMP())"
        );
        $insEvt->execute([
            $allocationId,
            $remittanceId,
            $businessUnitId,
            $ackRole,
            $actorEmployeeId,
            $actorUserId,
        ]);

        if ($ackRole === 'business_manager') {
            $updHdr = $this->db->prepare(
                "UPDATE courier_cod_remittance
                 SET remittance_status = 'received',
                     updated_at = NOW()
                 WHERE remittance_id = ?
                   AND business_unit_id = ?
                   AND remittance_status = 'submitted'"
            );
            $updHdr->execute([$remittanceId, $businessUnitId]);
        }
    }
}
