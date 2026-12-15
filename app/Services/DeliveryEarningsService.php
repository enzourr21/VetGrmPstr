<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\Database;
use App\Core\Pagination;
use DateTimeImmutable;
use DateTimeZone;
use PDO;

/**
 * Delivery Personnel Earnings & Performance Analytics Service.
 *
 * Scopes all queries strictly to a single Delivery Personnel (`co.delivery_employee_id`)
 * across Business Units 1, 2, and 3 (or all riders for Super Admin oversight) using
 * Asia/Manila calendar boundaries converted to UTC half-open intervals.
 */
final class DeliveryEarningsService
{
    public const TIMEZONE = 'Asia/Manila';
    public const VALID_PERIODS = ['7d', '30d', 'month', 'all'];
    public const VALID_UNITS = ['all', '1', '2', '3'];

    public const UNIT_LABELS = [
        1 => 'Pet Store',
        2 => 'Veterinary Clinic',
        3 => 'Grooming Salon',
    ];

    private PDO $db;

    public function __construct(?PDO $db = null)
    {
        $this->db = $db ?? Database::pdo();
    }

    public static function normalizePeriod(string $raw): string
    {
        $clean = strtolower(trim($raw));
        return in_array($clean, self::VALID_PERIODS, true) ? $clean : '30d';
    }

    public static function normalizeUnitFilter(string $raw): string
    {
        $clean = strtolower(trim($raw));
        return in_array($clean, self::VALID_UNITS, true) ? $clean : 'all';
    }

    /**
     * Build the full dataset for `/delivery/earnings`.
     *
     * @return array<string, mixed>
     */
    public function getEarningsDashboard(
        int $dpEmployeeId,
        bool $isSuperAdmin,
        string $period = '30d',
        string $unitFilter = 'all',
        int $page = 1,
        int $perPage = 6,
        ?DateTimeImmutable $now = null
    ): array {
        $period = self::normalizePeriod($period);
        $unitFilter = self::normalizeUnitFilter($unitFilter);

        $phTz = new DateTimeZone(self::TIMEZONE);
        $utcTz = new DateTimeZone('UTC');
        $nowPh = $now !== null ? $now->setTimezone($phTz) : new DateTimeImmutable('now', $phTz);
        $todayStartPh = $nowPh->setTime(0, 0, 0);
        $tomorrowStartPh = $todayStartPh->modify('+1 day');

        // Today (Asia/Manila)
        $todayStartUtc = $todayStartPh->setTimezone($utcTz)->format('Y-m-d H:i:s');
        $tomorrowStartUtc = $tomorrowStartPh->setTimezone($utcTz)->format('Y-m-d H:i:s');

        // This Week (Mon–Sun, Asia/Manila)
        $isoDow = (int)$todayStartPh->format('N'); // 1 = Mon .. 7 = Sun
        $weekStartPh = $todayStartPh->modify('-' . ($isoDow - 1) . ' days');
        $weekEndPh = $weekStartPh->modify('+7 days');
        $weekStartUtc = $weekStartPh->setTimezone($utcTz)->format('Y-m-d H:i:s');
        $weekEndUtc = $weekEndPh->setTimezone($utcTz)->format('Y-m-d H:i:s');

        // This Month (Asia/Manila)
        $monthStartPh = $todayStartPh->modify('first day of this month');
        $monthEndPh = $monthStartPh->modify('+1 month');
        $monthStartUtc = $monthStartPh->setTimezone($utcTz)->format('Y-m-d H:i:s');
        $monthEndUtc = $monthEndPh->setTimezone($utcTz)->format('Y-m-d H:i:s');

        // Selected Period bounds (Asia/Manila -> UTC)
        $periodStartPh = null;
        $periodEndPh = $tomorrowStartPh;
        if ($period === '7d') {
            $periodStartPh = $todayStartPh->modify('-6 days');
        } elseif ($period === '30d') {
            $periodStartPh = $todayStartPh->modify('-29 days');
        } elseif ($period === 'month') {
            $periodStartPh = $monthStartPh;
        }

        $periodStartUtc = $periodStartPh !== null ? $periodStartPh->setTimezone($utcTz)->format('Y-m-d H:i:s') : null;
        $periodEndUtc = $periodStartPh !== null ? $periodEndPh->setTimezone($utcTz)->format('Y-m-d H:i:s') : null;

        $completedTsExpr = 'COALESCE(co.order_completed_at, co.updated_at, co.order_date)';

        $empWhereSql = (!$isSuperAdmin && $dpEmployeeId > 0) ? ' AND co.delivery_employee_id = ?' : '';
        $empParams = (!$isSuperAdmin && $dpEmployeeId > 0) ? [$dpEmployeeId] : [];

        $unitWhereSql = in_array($unitFilter, ['1', '2', '3'], true)
            ? ' AND co.business_unit_id = ?'
            : ' AND co.business_unit_id IN (1, 2, 3)';
        $unitParams = in_array($unitFilter, ['1', '2', '3'], true) ? [(int)$unitFilter] : [];

        $periodWhereSql = '';
        $periodParams = [];
        if ($periodStartUtc !== null && $periodEndUtc !== null) {
            $periodWhereSql = " AND {$completedTsExpr} >= ? AND {$completedTsExpr} < ?";
            $periodParams = [$periodStartUtc, $periodEndUtc];
        }

        // 1. Top Summary Strip: Today, This Week, This Month (respecting unit filter)
        $kpiStmt = $this->db->prepare(
            "SELECT
                COALESCE(SUM(CASE WHEN {$completedTsExpr} >= ? AND {$completedTsExpr} < ? THEN COALESCE(co.delivery_fee, 0) ELSE 0 END), 0) AS today_fees,
                COALESCE(SUM(CASE WHEN {$completedTsExpr} >= ? AND {$completedTsExpr} < ? THEN 1 ELSE 0 END), 0) AS today_trips,
                COALESCE(SUM(CASE WHEN {$completedTsExpr} >= ? AND {$completedTsExpr} < ? THEN COALESCE(co.delivery_fee, 0) ELSE 0 END), 0) AS week_fees,
                COALESCE(SUM(CASE WHEN {$completedTsExpr} >= ? AND {$completedTsExpr} < ? THEN 1 ELSE 0 END), 0) AS week_trips,
                COALESCE(SUM(CASE WHEN {$completedTsExpr} >= ? AND {$completedTsExpr} < ? THEN COALESCE(co.delivery_fee, 0) ELSE 0 END), 0) AS month_fees,
                COALESCE(SUM(CASE WHEN {$completedTsExpr} >= ? AND {$completedTsExpr} < ? THEN 1 ELSE 0 END), 0) AS month_trips
             FROM customer_order co
             WHERE co.fulfillment_method = 'delivery'
               AND co.order_status = 'completed'
               {$unitWhereSql}
               {$empWhereSql}"
        );
        $kpiStmt->execute([
            $todayStartUtc, $tomorrowStartUtc,
            $todayStartUtc, $tomorrowStartUtc,
            $weekStartUtc, $weekEndUtc,
            $weekStartUtc, $weekEndUtc,
            $monthStartUtc, $monthEndUtc,
            $monthStartUtc, $monthEndUtc,
            ...$unitParams,
            ...$empParams,
        ]);
        $kpiRow = $kpiStmt->fetch(PDO::FETCH_ASSOC) ?: [];

        // 2. Period Aggregates + Distance + First-Attempt Success Rate
        $aggStmt = $this->db->prepare(
            "SELECT
                COUNT(*) AS period_trips,
                COALESCE(SUM(COALESCE(co.delivery_fee, 0)), 0) AS period_fees,
                COALESCE(SUM(COALESCE(co.estimated_delivery_km, 0)), 0) AS total_km,
                COALESCE(SUM(CASE
                    WHEN EXISTS (
                        SELECT 1 FROM delivery_attempt da1
                        WHERE da1.order_id = co.order_id
                          AND da1.attempt_number = 1
                          AND da1.outcome = 'completed'
                    ) OR NOT EXISTS (
                        SELECT 1 FROM delivery_attempt da_any
                        WHERE da_any.order_id = co.order_id
                    ) THEN 1 ELSE 0
                END), 0) AS first_attempt_success_count
             FROM customer_order co
             WHERE co.fulfillment_method = 'delivery'
               AND co.order_status = 'completed'
               {$unitWhereSql}
               {$empWhereSql}
               {$periodWhereSql}"
        );
        $aggStmt->execute([...$unitParams, ...$empParams, ...$periodParams]);
        $aggRow = $aggStmt->fetch(PDO::FETCH_ASSOC) ?: [];

        $periodTrips = (int)($aggRow['period_trips'] ?? 0);
        $periodFees = round((float)($aggRow['period_fees'] ?? 0), 2);
        $totalKm = round((float)($aggRow['total_km'] ?? 0), 2);
        $firstAttemptCount = (int)($aggRow['first_attempt_success_count'] ?? 0);

        $avgFeePerTrip = $periodTrips > 0 ? round($periodFees / $periodTrips, 2) : null;
        $avgEarningsPerKm = $totalKm > 0.0 ? round($periodFees / $totalKm, 2) : null;
        $firstAttemptRate = $periodTrips > 0 ? round(($firstAttemptCount / $periodTrips) * 100, 1) : null;

        // 3. Daily (or Monthly for All Time) Earnings Trend Series
        $seriesStmt = $this->db->prepare(
            "SELECT {$completedTsExpr} AS completed_ts,
                    COALESCE(co.delivery_fee, 0) AS delivery_fee
             FROM customer_order co
             WHERE co.fulfillment_method = 'delivery'
               AND co.order_status = 'completed'
               {$unitWhereSql}
               {$empWhereSql}
               {$periodWhereSql}
             ORDER BY {$completedTsExpr} ASC"
        );
        $seriesStmt->execute([...$unitParams, ...$empParams, ...$periodParams]);
        $seriesRows = $seriesStmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
        $trendSeries = $this->buildTrendSeries($seriesRows, $period, $periodStartPh, $todayStartPh, $phTz, $utcTz);

        // 4. Pending Handover Breakdown by Business Unit (Always across Units 1–3, matches yellow top-bar pill)
        $amtExpr = CodRemittanceService::remittableAmountSql('co');
        $handoverStmt = $this->db->prepare(
            "SELECT co.business_unit_id,
                    COUNT(*) AS order_count,
                    COALESCE(SUM({$amtExpr}), 0) AS pending_amount
             FROM customer_order co
             WHERE co.business_unit_id IN (1, 2, 3)
               AND co.fulfillment_method = 'delivery'
               AND co.order_status = 'completed'
               AND co.cod_remittance_stage = 'AWAITING_RECEPTIONIST'
               {$empWhereSql}
               AND NOT EXISTS (
                   SELECT 1 FROM payment pr
                   WHERE pr.order_id = co.order_id
                     AND ((pr.payment_type = 'refund' AND pr.payment_status = 'completed') OR pr.payment_status = 'refunded')
               )
             GROUP BY co.business_unit_id"
        );
        $handoverStmt->execute($empParams);
        $handoverMap = [];
        foreach ($handoverStmt->fetchAll(PDO::FETCH_ASSOC) ?: [] as $hRow) {
            $handoverMap[(int)$hRow['business_unit_id']] = [
                'order_count' => (int)$hRow['order_count'],
                'pending_amount' => round((float)$hRow['pending_amount'], 2),
            ];
        }
        $pendingHandoverByUnit = [];
        $pendingHandoverTotal = 0.0;
        $pendingHandoverCount = 0;
        foreach (self::UNIT_LABELS as $uId => $uLabel) {
            $amt = $handoverMap[$uId]['pending_amount'] ?? 0.0;
            $cnt = $handoverMap[$uId]['order_count'] ?? 0;
            $pendingHandoverTotal += $amt;
            $pendingHandoverCount += $cnt;
            $pendingHandoverByUnit[] = [
                'unit_id' => $uId,
                'unit_label' => $uLabel,
                'pending_amount' => round($amt, 2),
                'order_count' => $cnt,
            ];
        }
        $pendingHandoverTotal = round($pendingHandoverTotal, 2);

        // 5. Earnings by Business Unit (for active period & unit filter)
        $unitEarnStmt = $this->db->prepare(
            "SELECT co.business_unit_id,
                    COUNT(*) AS trips,
                    COALESCE(SUM(COALESCE(co.delivery_fee, 0)), 0) AS fees
             FROM customer_order co
             WHERE co.fulfillment_method = 'delivery'
               AND co.order_status = 'completed'
               {$unitWhereSql}
               {$empWhereSql}
               {$periodWhereSql}
             GROUP BY co.business_unit_id"
        );
        $unitEarnStmt->execute([...$unitParams, ...$empParams, ...$periodParams]);
        $unitEarnMap = [];
        foreach ($unitEarnStmt->fetchAll(PDO::FETCH_ASSOC) ?: [] as $uRow) {
            $unitEarnMap[(int)$uRow['business_unit_id']] = [
                'trips' => (int)$uRow['trips'],
                'fees' => round((float)$uRow['fees'], 2),
            ];
        }
        $unitBreakdown = [];
        foreach (self::UNIT_LABELS as $uId => $uLabel) {
            $fees = $unitEarnMap[$uId]['fees'] ?? 0.0;
            $trips = $unitEarnMap[$uId]['trips'] ?? 0;
            $sharePct = $periodFees > 0.0 ? round(($fees / $periodFees) * 100, 1) : 0.0;
            $unitBreakdown[] = [
                'unit_id' => $uId,
                'unit_label' => $uLabel,
                'fees' => $fees,
                'trips' => $trips,
                'share_pct' => $sharePct,
            ];
        }

        // 6. Top 5 Earning Barangays (Zamboanga City)
        $brgyExpr = "COALESCE(NULLIF(TRIM(co.delivery_barangay_name), ''), zb.barangay_name, 'Unspecified')";
        $brgyStmt = $this->db->prepare(
            "SELECT {$brgyExpr} AS barangay_name,
                    COUNT(*) AS trips,
                    COALESCE(SUM(COALESCE(co.delivery_fee, 0)), 0) AS fees
             FROM customer_order co
             LEFT JOIN zamboanga_barangay zb ON zb.barangay_id = co.delivery_barangay_id
             WHERE co.fulfillment_method = 'delivery'
               AND co.order_status = 'completed'
               {$unitWhereSql}
               {$empWhereSql}
               {$periodWhereSql}
             GROUP BY {$brgyExpr}
             ORDER BY fees DESC, trips DESC, barangay_name ASC
             LIMIT 5"
        );
        $brgyStmt->execute([...$unitParams, ...$empParams, ...$periodParams]);
        $topBarangays = [];
        foreach ($brgyStmt->fetchAll(PDO::FETCH_ASSOC) ?: [] as $bRow) {
            $topBarangays[] = [
                'barangay_name' => (string)$bRow['barangay_name'],
                'trips' => (int)$bRow['trips'],
                'fees' => round((float)$bRow['fees'], 2),
            ];
        }

        // 7. Paginated Per-Trip Earnings Ledger
        $pagination = Pagination::resolve($periodTrips, $page, $perPage);
        $limit = (int)$pagination['per_page'];
        $offset = (int)$pagination['offset'];

        $ledgerStmt = $this->db->prepare(
            "SELECT co.order_id,
                    co.business_unit_id,
                    bu.business_unit_name,
                    {$completedTsExpr} AS completed_ts,
                    {$brgyExpr} AS barangay_name,
                    co.estimated_delivery_km,
                    COALESCE(co.delivery_fee, 0) AS delivery_fee,
                    p.payment_method
             FROM customer_order co
             JOIN business_unit bu ON bu.business_unit_id = co.business_unit_id
             LEFT JOIN zamboanga_barangay zb ON zb.barangay_id = co.delivery_barangay_id
             LEFT JOIN payment p ON p.payment_id = (
                 SELECT p2.payment_id
                 FROM payment p2
                 WHERE p2.order_id = co.order_id
                   AND p2.payment_type = 'payment'
                 ORDER BY (p2.payment_status = 'completed') DESC, p2.payment_id DESC
                 LIMIT 1
             )
             WHERE co.fulfillment_method = 'delivery'
               AND co.order_status = 'completed'
               {$unitWhereSql}
               {$empWhereSql}
               {$periodWhereSql}
             ORDER BY {$completedTsExpr} DESC, co.order_id DESC
             LIMIT {$limit} OFFSET {$offset}"
        );
        $ledgerStmt->execute([...$unitParams, ...$empParams, ...$periodParams]);
        $ledgerRows = [];
        foreach ($ledgerStmt->fetchAll(PDO::FETCH_ASSOC) ?: [] as $lRow) {
            $uId = (int)$lRow['business_unit_id'];
            $ledgerRows[] = [
                'order_id' => (int)$lRow['order_id'],
                'business_unit_id' => $uId,
                'unit_badge_label' => self::UNIT_LABELS[$uId] ?? (string)($lRow['business_unit_name'] ?? 'Business Unit #' . $uId),
                'completed_ts' => (string)($lRow['completed_ts'] ?? ''),
                'barangay_name' => (string)($lRow['barangay_name'] ?? 'Unspecified'),
                'estimated_delivery_km' => $lRow['estimated_delivery_km'] !== null ? round((float)$lRow['estimated_delivery_km'], 2) : null,
                'payment_method' => (string)($lRow['payment_method'] ?? ''),
                'delivery_fee' => round((float)($lRow['delivery_fee'] ?? 0), 2),
            ];
        }

        return [
            'period' => $period,
            'unit_filter' => $unitFilter,
            'summary' => [
                'today_earnings' => round((float)($kpiRow['today_fees'] ?? 0), 2),
                'today_trips' => (int)($kpiRow['today_trips'] ?? 0),
                'week_earnings' => round((float)($kpiRow['week_fees'] ?? 0), 2),
                'week_trips' => (int)($kpiRow['week_trips'] ?? 0),
                'month_earnings' => round((float)($kpiRow['month_fees'] ?? 0), 2),
                'month_trips' => (int)($kpiRow['month_trips'] ?? 0),
                'period_earnings' => $periodFees,
                'period_trips' => $periodTrips,
                'avg_fee_per_trip' => $avgFeePerTrip,
            ],
            'trend_series' => $trendSeries,
            'pending_handover' => [
                'units' => $pendingHandoverByUnit,
                'total_amount' => $pendingHandoverTotal,
                'total_count' => $pendingHandoverCount,
            ],
            'unit_breakdown' => $unitBreakdown,
            'performance' => [
                'total_distance_km' => $totalKm,
                'avg_earnings_per_km' => $avgEarningsPerKm,
                'first_attempt_success_rate' => $firstAttemptRate,
                'first_attempt_success_count' => $firstAttemptCount,
                'period_trips' => $periodTrips,
                'top_barangays' => $topBarangays,
            ],
            'ledger_rows' => $ledgerRows,
            'pagination' => $pagination,
        ];
    }

    /**
     * Build continuous daily (for 7d/30d/month) or monthly (for all) chart buckets in Asia/Manila.
     *
     * @param array<int, array<string, mixed>> $rows
     * @return list<array{key:string, label:string, short_label:string, fees:float, trips:int}>
     */
    private function buildTrendSeries(
        array $rows,
        string $period,
        ?DateTimeImmutable $periodStartPh,
        DateTimeImmutable $todayStartPh,
        DateTimeZone $phTz,
        DateTimeZone $utcTz
    ): array {
        $buckets = [];

        if ($period !== 'all' && $periodStartPh !== null) {
            $cursor = $periodStartPh;
            while ($cursor <= $todayStartPh) {
                $key = $cursor->format('Y-m-d');
                $buckets[$key] = [
                    'key' => $key,
                    'label' => $cursor->format('M j, Y'),
                    'short_label' => '',
                    'fees' => 0.0,
                    'trips' => 0,
                ];
                $cursor = $cursor->modify('+1 day');
            }

            foreach ($rows as $row) {
                $ts = trim((string)($row['completed_ts'] ?? ''));
                if ($ts === '') {
                    continue;
                }
                try {
                    $dtPh = (new DateTimeImmutable($ts, $utcTz))->setTimezone($phTz);
                } catch (\Throwable) {
                    continue;
                }
                $key = $dtPh->format('Y-m-d');
                if (isset($buckets[$key])) {
                    $buckets[$key]['fees'] = round($buckets[$key]['fees'] + (float)($row['delivery_fee'] ?? 0), 2);
                    $buckets[$key]['trips']++;
                }
            }

            $list = array_values($buckets);
            $count = count($list);
            $step = $count <= 10 ? 1 : ($count <= 20 ? 3 : 5);
            foreach ($list as $idx => &$pt) {
                if ($idx === 0 || $idx === $count - 1 || ($idx % $step === 0)) {
                    $d = DateTimeImmutable::createFromFormat('!Y-m-d', $pt['key'], $phTz);
                    $pt['short_label'] = $d ? $d->format('M j') : $pt['key'];
                }
            }
            unset($pt);
            return $list;
        }

        // All Time: group by calendar month (Asia/Manila)
        $earliestMonthPh = null;
        $monthlyAgg = [];
        foreach ($rows as $row) {
            $ts = trim((string)($row['completed_ts'] ?? ''));
            if ($ts === '') {
                continue;
            }
            try {
                $dtPh = (new DateTimeImmutable($ts, $utcTz))->setTimezone($phTz);
            } catch (\Throwable) {
                continue;
            }
            $mKey = $dtPh->format('Y-m');
            $mStart = $dtPh->modify('first day of this month')->setTime(0, 0, 0);
            if ($earliestMonthPh === null || $mStart < $earliestMonthPh) {
                $earliestMonthPh = $mStart;
            }
            if (!isset($monthlyAgg[$mKey])) {
                $monthlyAgg[$mKey] = ['fees' => 0.0, 'trips' => 0];
            }
            $monthlyAgg[$mKey]['fees'] = round($monthlyAgg[$mKey]['fees'] + (float)($row['delivery_fee'] ?? 0), 2);
            $monthlyAgg[$mKey]['trips']++;
        }

        $currentMonthPh = $todayStartPh->modify('first day of this month');
        $startMonthPh = $earliestMonthPh ?? $currentMonthPh->modify('-5 months');
        // Ensure at least 6 months of visual context if history is very short
        $minStartPh = $currentMonthPh->modify('-5 months');
        if ($startMonthPh > $minStartPh) {
            $startMonthPh = $minStartPh;
        }

        $cursor = $startMonthPh;
        while ($cursor <= $currentMonthPh) {
            $mKey = $cursor->format('Y-m');
            $buckets[] = [
                'key' => $mKey,
                'label' => $cursor->format('F Y'),
                'short_label' => $cursor->format('M Y'),
                'fees' => $monthlyAgg[$mKey]['fees'] ?? 0.0,
                'trips' => $monthlyAgg[$mKey]['trips'] ?? 0,
            ];
            $cursor = $cursor->modify('+1 month');
        }

        // Thin out X-axis labels if spanning more than 12 months
        $count = count($buckets);
        if ($count > 12) {
            $step = (int)ceil($count / 10);
            foreach ($buckets as $idx => &$pt) {
                if ($idx !== 0 && $idx !== $count - 1 && ($idx % $step !== 0)) {
                    $pt['short_label'] = '';
                }
            }
            unset($pt);
        }

        return $buckets;
    }
}
