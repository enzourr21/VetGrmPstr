<?php
declare(strict_types=1);

namespace App\Services;

use DateInterval;
use DateTimeImmutable;
use DateTimeZone;
use PDO;

/**
 * Sales & Order Analytics Service for Pet Store (Unit 1) and shared Daily Total Sales.
 * All date windows are strictly anchored to Asia/Manila (PHT, UTC+8).
 */
final class PetStoreAnalyticsService
{
    /**
     * Compute Daily Total Sales for today (Asia/Manila) for a business unit:
     * Sums all successfully completed/delivered paid customer orders (Delivery + Pickup)
     * plus completed walk-in POS sales, excluding cancelled, void, and refunded transactions.
     *
     * @return array{
     *   today_sales_total:float,
     *   today_order_sales:float,
     *   today_pos_sales:float,
     *   orders_completed_today:int,
     *   pos_sales_today:int,
     *   pending_orders_count:int
     * }
     */
    public static function getTodaySummary(PDO $db, int $businessUnitId): array
    {
        $bounds = DeliveryAttemptService::philippineDayUtcBounds();
        $startUtc = $bounds['start_utc'];
        $endUtc = $bounds['end_utc'];

        // 1. Walk-in POS sales completed today (Asia/Manila)
        $posStmt = $db->prepare(
            "SELECT COUNT(*) AS cnt, COALESCE(SUM(s.total_amount), 0) AS amt
             FROM sale s
             WHERE s.business_unit_id = ?
               AND s.sale_status = 'completed'
               AND s.sale_date >= ?
               AND s.sale_date < ?
               AND NOT EXISTS (
                   SELECT 1 FROM payment pr
                   WHERE pr.sale_id = s.sale_id
                     AND ((pr.payment_type = 'refund' AND pr.payment_status = 'completed') OR pr.payment_status = 'refunded')
               )"
        );
        $posStmt->execute([$businessUnitId, $startUtc, $endUtc]);
        $posRow = $posStmt->fetch(PDO::FETCH_ASSOC) ?: [];
        $posTotal = round((float)($posRow['amt'] ?? 0), 2);
        $posCount = (int)($posRow['cnt'] ?? 0);

        // 2. Completed Delivery & Pickup orders paid/completed today (Asia/Manila)
        $ordStmt = $db->prepare(
            "SELECT COUNT(*) AS cnt,
                    COALESCE(SUM(COALESCE(NULLIF(co.subtotal_amount, 0), GREATEST(0, co.total_amount - COALESCE(co.delivery_fee, 0)))), 0) AS amt
             FROM customer_order co
             WHERE co.business_unit_id = ?
               AND co.order_status = 'completed'
               AND COALESCE(co.order_completed_at, co.cod_collected_at, co.updated_at, co.order_date) >= ?
               AND COALESCE(co.order_completed_at, co.cod_collected_at, co.updated_at, co.order_date) < ?
               AND EXISTS (
                   SELECT 1 FROM payment p
                   WHERE p.order_id = co.order_id
                     AND p.payment_type = 'payment'
                     AND p.payment_status = 'completed'
               )
               AND NOT EXISTS (
                   SELECT 1 FROM payment pr
                   WHERE pr.order_id = co.order_id
                     AND ((pr.payment_type = 'refund' AND pr.payment_status = 'completed') OR pr.payment_status = 'refunded')
               )"
        );
        $ordStmt->execute([$businessUnitId, $startUtc, $endUtc]);
        $ordRow = $ordStmt->fetch(PDO::FETCH_ASSOC) ?: [];
        $orderTotal = round((float)($ordRow['amt'] ?? 0), 2);
        $orderCount = (int)($ordRow['cnt'] ?? 0);

        // 3. Currently Pending / Active Orders (excluding completed, cancelled, void)
        $pendStmt = $db->prepare(
            "SELECT COUNT(*)
             FROM customer_order co
             WHERE co.business_unit_id = ?
               AND co.order_status IN ('pending', 'confirmed', 'processing', 'ready_for_pickup', 'out_for_delivery', 'delivery_failed')"
        );
        $pendStmt->execute([$businessUnitId]);
        $pendingOrdersCount = (int)$pendStmt->fetchColumn();

        return [
            'today_sales_total' => round($posTotal + $orderTotal, 2),
            'today_order_sales' => $orderTotal,
            'today_pos_sales' => $posTotal,
            'orders_completed_today' => $orderCount,
            'pos_sales_today' => $posCount,
            'pending_orders_count' => $pendingOrdersCount,
        ];
    }

    /**
     * Convenience wrapper for Daily Total Sales float amount.
     */
    public static function getDailyTotalSales(PDO $db, int $businessUnitId): float
    {
        return self::getTodaySummary($db, $businessUnitId)['today_sales_total'];
    }

    /**
     * Build complete BM1 Overview analytics payload for 7-day or 30-day period (Asia/Manila).
     * Strictly sales & order focused — zero inventory / low-stock queries.
     *
     * @return array<string, mixed>
     */
    public static function getOverviewAnalytics(PDO $db, int $businessUnitId, int $days = 7): array
    {
        $days = ($days === 30) ? 30 : 7;
        $phTz = new DateTimeZone('Asia/Manila');
        $utcTz = new DateTimeZone('UTC');
        $todayPh = new DateTimeImmutable('today', $phTz);
        $startPh = $todayPh->sub(new DateInterval('P' . ($days - 1) . 'D'));
        $endPh = $todayPh->add(new DateInterval('P1D'));

        $startUtc = $startPh->setTimezone($utcTz)->format('Y-m-d H:i:s');
        $endUtc = $endPh->setTimezone($utcTz)->format('Y-m-d H:i:s');

        // Seed empty day buckets in Asia/Manila
        $series = [];
        for ($i = 0; $i < $days; $i++) {
            $d = $startPh->add(new DateInterval("P{$i}D"));
            $key = $d->format('Y-m-d');
            $series[$key] = [
                'date' => $key,
                'label' => $days <= 7 ? $d->format('D, M j') : $d->format('M j'),
                'short_label' => $days <= 7 ? $d->format('M j') : ($i % 5 === 0 || $i === $days - 1 ? $d->format('M j') : ''),
                'delivery_revenue' => 0.0,
                'pickup_revenue' => 0.0,
                'pos_revenue' => 0.0,
                'total_revenue' => 0.0,
                'delivery_orders' => 0,
                'pickup_orders' => 0,
                'total_orders' => 0,
            ];
        }

        // 1. Completed orders grouped by Asia/Manila date and fulfillment_method
        $ordStmt = $db->prepare(
            "SELECT DATE(CONVERT_TZ(COALESCE(co.order_completed_at, co.cod_collected_at, co.updated_at, co.order_date), '+00:00', '+08:00')) AS ph_date,
                    co.fulfillment_method,
                    COUNT(*) AS order_cnt,
                    COALESCE(SUM(COALESCE(NULLIF(co.subtotal_amount, 0), GREATEST(0, co.total_amount - COALESCE(co.delivery_fee, 0)))), 0) AS rev_amt
             FROM customer_order co
             WHERE co.business_unit_id = ?
               AND co.order_status = 'completed'
               AND COALESCE(co.order_completed_at, co.cod_collected_at, co.updated_at, co.order_date) >= ?
               AND COALESCE(co.order_completed_at, co.cod_collected_at, co.updated_at, co.order_date) < ?
               AND EXISTS (
                   SELECT 1 FROM payment p
                   WHERE p.order_id = co.order_id
                     AND p.payment_type = 'payment'
                     AND p.payment_status = 'completed'
               )
               AND NOT EXISTS (
                   SELECT 1 FROM payment pr
                   WHERE pr.order_id = co.order_id
                     AND ((pr.payment_type = 'refund' AND pr.payment_status = 'completed') OR pr.payment_status = 'refunded')
               )
             GROUP BY ph_date, co.fulfillment_method"
        );
        $ordStmt->execute([$businessUnitId, $startUtc, $endUtc]);
        $deliveryTotalRev = 0.0;
        $pickupTotalRev = 0.0;
        $deliveryTotalCnt = 0;
        $pickupTotalCnt = 0;

        foreach ($ordStmt->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) {
            $k = (string)($row['ph_date'] ?? '');
            if (!isset($series[$k])) {
                continue;
            }
            $fm = strtolower(trim((string)($row['fulfillment_method'] ?? 'pickup')));
            $amt = round((float)($row['rev_amt'] ?? 0), 2);
            $cnt = (int)($row['order_cnt'] ?? 0);
            if ($fm === 'delivery') {
                $series[$k]['delivery_revenue'] = round($series[$k]['delivery_revenue'] + $amt, 2);
                $series[$k]['delivery_orders'] += $cnt;
                $deliveryTotalRev = round($deliveryTotalRev + $amt, 2);
                $deliveryTotalCnt += $cnt;
            } else {
                $series[$k]['pickup_revenue'] = round($series[$k]['pickup_revenue'] + $amt, 2);
                $series[$k]['pickup_orders'] += $cnt;
                $pickupTotalRev = round($pickupTotalRev + $amt, 2);
                $pickupTotalCnt += $cnt;
            }
            $series[$k]['total_revenue'] = round($series[$k]['total_revenue'] + $amt, 2);
            $series[$k]['total_orders'] += $cnt;
        }

        // 2. Walk-in POS sales grouped by Asia/Manila date
        $posStmt = $db->prepare(
            "SELECT DATE(CONVERT_TZ(s.sale_date, '+00:00', '+08:00')) AS ph_date,
                    COUNT(*) AS sale_cnt,
                    COALESCE(SUM(s.total_amount), 0) AS rev_amt
             FROM sale s
             WHERE s.business_unit_id = ?
               AND s.sale_status = 'completed'
               AND s.sale_date >= ?
               AND s.sale_date < ?
               AND NOT EXISTS (
                   SELECT 1 FROM payment pr
                   WHERE pr.sale_id = s.sale_id
                     AND ((pr.payment_type = 'refund' AND pr.payment_status = 'completed') OR pr.payment_status = 'refunded')
               )
             GROUP BY ph_date"
        );
        $posStmt->execute([$businessUnitId, $startUtc, $endUtc]);
        $posTotalRev = 0.0;
        foreach ($posStmt->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) {
            $k = (string)($row['ph_date'] ?? '');
            if (!isset($series[$k])) {
                continue;
            }
            $amt = round((float)($row['rev_amt'] ?? 0), 2);
            $series[$k]['pos_revenue'] = round($series[$k]['pos_revenue'] + $amt, 2);
            $series[$k]['total_revenue'] = round($series[$k]['total_revenue'] + $amt, 2);
            $posTotalRev = round($posTotalRev + $amt, 2);
        }

        // 3. Top-Selling Products for the selected period (completed orders + walk-in POS sales)
        $topStmt = $db->prepare(
            "SELECT t.product_name,
                    SUM(t.units_sold) AS units_sold,
                    SUM(t.total_revenue) AS total_revenue
             FROM (
                 SELECT p.product_name,
                        oi.quantity AS units_sold,
                        (oi.quantity * oi.unit_price) AS total_revenue
                 FROM order_item oi
                 JOIN customer_order co ON co.order_id = oi.order_id
                 JOIN business_product bp ON bp.business_product_id = oi.business_product_id
                 JOIN product p ON p.product_id = bp.product_id
                 WHERE co.business_unit_id = ?
                   AND co.order_status = 'completed'
                   AND COALESCE(co.order_completed_at, co.cod_collected_at, co.updated_at, co.order_date) >= ?
                   AND COALESCE(co.order_completed_at, co.cod_collected_at, co.updated_at, co.order_date) < ?
                   AND NOT EXISTS (
                       SELECT 1 FROM payment pr
                       WHERE pr.order_id = co.order_id
                         AND ((pr.payment_type = 'refund' AND pr.payment_status = 'completed') OR pr.payment_status = 'refunded')
                   )
                 UNION ALL
                 SELECT p.product_name,
                        si.quantity AS units_sold,
                        (si.quantity * si.unit_price) AS total_revenue
                 FROM sale_item si
                 JOIN sale s ON s.sale_id = si.sale_id
                 JOIN business_product bp ON bp.business_product_id = si.business_product_id
                 JOIN product p ON p.product_id = bp.product_id
                 WHERE s.business_unit_id = ?
                   AND s.sale_status = 'completed'
                   AND s.sale_date >= ?
                   AND s.sale_date < ?
                   AND NOT EXISTS (
                       SELECT 1 FROM payment pr
                       WHERE pr.sale_id = s.sale_id
                         AND ((pr.payment_type = 'refund' AND pr.payment_status = 'completed') OR pr.payment_status = 'refunded')
                   )
             ) t
             GROUP BY t.product_name
             ORDER BY total_revenue DESC, units_sold DESC
             LIMIT 8"
        );
        $topStmt->execute([$businessUnitId, $startUtc, $endUtc, $businessUnitId, $startUtc, $endUtc]);
        $topProducts = $topStmt->fetchAll(PDO::FETCH_ASSOC) ?: [];

        // 4. Payment Method Split (COD vs Online) for completed orders in the selected period
        $payStmt = $db->prepare(
            "SELECT CASE WHEN LOWER(TRIM(COALESCE(p.payment_method, ''))) IN ('cod', 'cash') THEN 'cod' ELSE 'online' END AS pay_bucket,
                    COUNT(*) AS order_cnt,
                    COALESCE(SUM(COALESCE(NULLIF(co.subtotal_amount, 0), GREATEST(0, co.total_amount - COALESCE(co.delivery_fee, 0)))), 0) AS rev_amt
             FROM customer_order co
             JOIN payment p ON p.payment_id = (
                 SELECT p2.payment_id
                 FROM payment p2
                 WHERE p2.order_id = co.order_id AND p2.payment_type = 'payment' AND p2.payment_status = 'completed'
                 ORDER BY p2.payment_id DESC
                 LIMIT 1
             )
             WHERE co.business_unit_id = ?
               AND co.order_status = 'completed'
               AND COALESCE(co.order_completed_at, co.cod_collected_at, co.updated_at, co.order_date) >= ?
               AND COALESCE(co.order_completed_at, co.cod_collected_at, co.updated_at, co.order_date) < ?
               AND NOT EXISTS (
                   SELECT 1 FROM payment pr
                   WHERE pr.order_id = co.order_id
                     AND ((pr.payment_type = 'refund' AND pr.payment_status = 'completed') OR pr.payment_status = 'refunded')
               )
             GROUP BY pay_bucket"
        );
        $payStmt->execute([$businessUnitId, $startUtc, $endUtc]);
        $codCnt = 0;
        $codRev = 0.0;
        $onlineCnt = 0;
        $onlineRev = 0.0;
        foreach ($payStmt->fetchAll(PDO::FETCH_ASSOC) ?: [] as $pr) {
            if (($pr['pay_bucket'] ?? '') === 'cod') {
                $codCnt = (int)($pr['order_cnt'] ?? 0);
                $codRev = round((float)($pr['rev_amt'] ?? 0), 2);
            } else {
                $onlineCnt = (int)($pr['order_cnt'] ?? 0);
                $onlineRev = round((float)($pr['rev_amt'] ?? 0), 2);
            }
        }
        $payTotalRev = round($codRev + $onlineRev, 2);
        $payTotalCnt = $codCnt + $onlineCnt;
        $codPct = $payTotalRev > 0 ? round(($codRev / $payTotalRev) * 100, 1) : ($payTotalCnt > 0 ? round(($codCnt / $payTotalCnt) * 100, 1) : 0.0);
        $onlinePct = $payTotalRev > 0 ? round(100.0 - $codPct, 1) : ($payTotalCnt > 0 ? round(100.0 - $codPct, 1) : 0.0);

        return [
            'days' => $days,
            'today' => self::getTodaySummary($db, $businessUnitId),
            'series' => array_values($series),
            'period_totals' => [
                'total_revenue' => round($deliveryTotalRev + $pickupTotalRev + $posTotalRev, 2),
                'delivery_revenue' => $deliveryTotalRev,
                'pickup_revenue' => $pickupTotalRev,
                'pos_revenue' => $posTotalRev,
                'delivery_orders' => $deliveryTotalCnt,
                'pickup_orders' => $pickupTotalCnt,
                'total_orders' => $deliveryTotalCnt + $pickupTotalCnt,
            ],
            'top_products' => $topProducts,
            'payment_split' => [
                'cod_count' => $codCnt,
                'cod_revenue' => $codRev,
                'cod_pct' => $codPct,
                'online_count' => $onlineCnt,
                'online_revenue' => $onlineRev,
                'online_pct' => $onlinePct,
                'total_count' => $payTotalCnt,
                'total_revenue' => $payTotalRev,
            ],
        ];
    }
}
