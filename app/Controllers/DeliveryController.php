<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\AsyncContext;
use App\Core\Controller;
use App\Core\CSRF;
use App\Core\Session;
use App\Models\Audit;
use App\Models\EmployeeDirectory;
use App\Models\Units;
use App\Services\CodRemittanceService;
use App\Services\DeliveryAttemptService;
use App\Services\DeliveryEarningsService;
use App\Services\OrderPaymentService;
use App\Services\OrderReservationService;
use RuntimeException;

final class DeliveryController extends Controller
{
    private const DEFAULT_UNIT_ID = 1;

    private static function unitBadgeLabel(int $unitId, string $unitName = ''): string
    {
        return match ($unitId) {
            1 => 'Pet Store',
            2 => 'Veterinary Clinic',
            3 => 'Grooming Salon',
            default => $unitName !== '' ? $unitName : 'Business Unit #' . $unitId,
        };
    }

    private function resolveOrderUnitId(int $orderId): int
    {
        $stmt = $this->db->prepare('SELECT business_unit_id FROM customer_order WHERE order_id = ? LIMIT 1');
        $stmt->execute([$orderId]);
        $unitId = $stmt->fetchColumn();
        if ($unitId === false || (int)$unitId <= 0) {
            $this->notFound();
        }
        return (int)$unitId;
    }

    private function flash(string $type, string $message): void
    {
        Session::flash($type, $message);
    }

    /**
     * Current calendar date in Philippine Standard Time (Asia/Manila) for delivery scheduling rules.
     */
    private function philippineTodayDate(): string
    {
        return DeliveryAttemptService::philippineTodayDate();
    }

    /**
     * Authorize Delivery Portal viewer:
     * - Permits active Pet Store employee with DELIVERY_PERSONNEL role (operational courier).
     * - Permits Super Administrator in read-only oversight mode if not holding DELIVERY_PERSONNEL.
     *
     * @return array{uid:int, emp_id:int, unit_id:int, is_courier:bool, is_super:bool}
     */
    private function requireDeliveryViewer(string $returnPath = '/delivery/orders'): array
    {
        $uid = Session::get('user_id');
        if (!$uid) {
            $this->redirectUnauthenticated($returnPath);
        }

        $baseContext = Session::get('base_context', Session::get('employee_id') ? 'employee' : 'customer');
        $activeContext = Session::get('active_context', $baseContext);
        $authMethod = Session::get('auth_method', 'email');

        if ($baseContext !== 'employee' || $activeContext === 'customer' || $authMethod === 'username') {
            $this->forbidden('An email-authenticated employee session is required.');
        }

        $this->requireInvitationAcceptedForSession(
            (int)$uid,
            'Your employee account must complete invitation activation before accessing the delivery workspace.'
        );

        $isSuper = $this->isSuperAdmin();

        $stmt = $this->db->prepare(
            "SELECT e.employee_id, e.business_unit_id
             FROM user_account ua
             JOIN employee e ON e.user_account_id = ua.user_account_id
                              AND e.employee_status = 'active'
             JOIN account_role ar ON ar.user_account_id = ua.user_account_id
             JOIN role r ON r.role_id = ar.role_id AND r.role_name = 'DELIVERY_PERSONNEL'
             LEFT JOIN business_unit bu ON bu.business_unit_id = ar.business_unit_id
             WHERE ua.user_account_id = ?
               AND ua.account_status = 'active'
               AND (ar.business_unit_id IS NULL OR bu.business_unit_status = 'active')
             ORDER BY e.employee_id ASC
             LIMIT 1"
        );
        $stmt->execute([(int)$uid]);
        $empRow = $stmt->fetch();

        if ($empRow && (int)$empRow['employee_id'] > 0) {
            return [
                'uid' => (int)$uid,
                'emp_id' => (int)$empRow['employee_id'],
                'unit_id' => (int)($empRow['business_unit_id'] ?: self::DEFAULT_UNIT_ID),
                'is_courier' => true,
                'is_super' => $isSuper,
            ];
        }

        if ($isSuper) {
            $superEmpId = $this->resolveOrProvisionSystemAdminEmployeeId((int)$uid, self::DEFAULT_UNIT_ID);

            return [
                'uid' => (int)$uid,
                'emp_id' => $superEmpId,
                'unit_id' => self::DEFAULT_UNIT_ID,
                'is_courier' => true,
                'is_super' => true,
            ];
        }

        $this->forbidden('Access denied: Delivery Personnel privileges are required.');
    }

    /**
     * Authorize operational courier mutations (dispatch, complete, fail).
     * Permits active Pet Store DELIVERY_PERSONNEL and System Administrators.
     *
     * @return array{uid:int, emp_id:int, unit_id:int, is_courier:bool, is_super:bool}
     */
    private function requireCourierOperator(): array
    {
        $auth = $this->requireDeliveryViewer();
        if (!empty($auth['is_super'])) {
            return $auth;
        }
        if (!$auth['is_courier'] || $auth['emp_id'] <= 0) {
            $this->forbidden('Operational courier actions require an active Pet Store Delivery Personnel role assignment.');
        }
        return $auth;
    }

    /**
     * Evaluate payment eligibility from already-fetched payment and refund state.
     * - Blocks any order with a completed refund or refunded payment status.
     * - Blocks orders with no payment row (cannot verify COD vs unpaid online).
     * - Permits completed payments or pending COD/cash payments.
     *
     * @return array{eligible:bool, reason:?string, payment_method:?string, payment_status:?string}
     */
    private function resolvePaymentEligibility(?string $method, ?string $status, bool $isRefunded): array
    {
        if ($isRefunded) {
            return [
                'eligible' => false,
                'reason' => 'This order has been refunded and cannot be dispatched.',
                'payment_method' => null,
                'payment_status' => 'refunded',
            ];
        }

        if ($status === null || $status === '') {
            return [
                'eligible' => false,
                'reason' => 'No payment record exists for this order; payment eligibility cannot be verified.',
                'payment_method' => null,
                'payment_status' => null,
            ];
        }

        $methodStr = (string)($method ?? '');
        $isCod = in_array(strtolower(trim($methodStr)), ['cod', 'cash'], true);

        if ($status === 'completed' || ($status === 'pending' && $isCod)) {
            return [
                'eligible' => true,
                'reason' => null,
                'payment_method' => $methodStr,
                'payment_status' => $status,
            ];
        }

        return [
            'eligible' => false,
            'reason' => "Order payment status is '{$status}' ({$methodStr}) and is not eligible for dispatch.",
            'payment_method' => $methodStr,
            'payment_status' => $status,
        ];
    }

    /**
     * Query and verify an order's payment state inside a transaction before dispatch.
     *
     * @return array{eligible:bool, reason:?string, payment_method:?string, payment_status:?string}
     */
    private function evaluatePaymentEligibility(int $orderId): array
    {
        $refStmt = $this->db->prepare(
            "SELECT 1
             FROM payment
             WHERE order_id = ?
               AND ((payment_type = 'refund' AND payment_status = 'completed') OR payment_status = 'refunded')
             LIMIT 1"
        );
        $refStmt->execute([$orderId]);
        $isRefunded = (bool)$refStmt->fetchColumn();

        if ($isRefunded) {
            return $this->resolvePaymentEligibility(null, 'refunded', true);
        }

        $payStmt = $this->db->prepare(
            "SELECT payment_method, payment_status
             FROM payment
             WHERE order_id = ? AND payment_type = 'payment'
             ORDER BY (payment_status = 'completed') DESC, payment_id DESC
             LIMIT 1"
        );
        $payStmt->execute([$orderId]);
        $payment = $payStmt->fetch();

        if (!$payment) {
            return $this->resolvePaymentEligibility(null, null, false);
        }

        return $this->resolvePaymentEligibility(
            $payment['payment_method'] !== null ? (string)$payment['payment_method'] : null,
            $payment['payment_status'] !== null ? (string)$payment['payment_status'] : null,
            false
        );
    }

    public function orders(): void
    {
        $auth = $this->requireDeliveryViewer();
        if (strtolower(trim((string)($_GET['tab'] ?? ''))) === 'history') {
            $q = trim((string)($_GET['q'] ?? ''));
            $this->redirect('/delivery/history' . ($q !== '' ? '?q=' . urlencode($q) : ''));
        }
        $partialTarget = $this->requestedAsyncRegion(['delivery-orders-results']);
        $viewData = $this->loadDeliveryOrdersData($auth, $_GET);

        $tabCounts = $viewData['tabCounts'] ?? ['queue' => 0, 'active' => 0];
        $tabLabels = [
            'queue' => 'Dispatch Queue',
            'active' => 'My Deliveries',
        ];
        $cardHeading = $tabLabels[$viewData['activeTab']] ?? 'Deliveries';
        $dpSummary = $viewData['dpSummary'] ?? [];
        if ($partialTarget === 'delivery-orders-results') {
            $pendingAmt = (float)($dpSummary['pending_remittance_total'] ?? 0);
            $this->renderPartialView(
                'delivery-orders-results',
                'delivery/_orders_results',
                $viewData,
                200,
                [
                    'card_heading' => $cardHeading,
                    'tab_count_queue' => '(' . (int)($tabCounts['queue'] ?? 0) . ')',
                    'tab_count_active' => '(' . (int)($tabCounts['active'] ?? 0) . ')',
                    'dp_nav_pending' => number_format($pendingAmt, 2),
                    'dp_nav_earnings' => number_format((float)($dpSummary['all_time_earnings_total'] ?? 0), 2),
                ]
            );
        }

        $this->render('delivery/orders', $viewData);
    }

    /**
     * 2-Tab History page for Delivery Personnel:
     * - Tab 1 (default): Delivery History (completed & failed deliveries across Units 1–3)
     * - Tab 2: Remittance History (chronological log of COD cash handovers across Units 1–3)
     */
    public function history(): void
    {
        $auth = $this->requireDeliveryViewer('/delivery/history');
        $partialTarget = $this->requestedAsyncRegion(['delivery-history-results']);
        $viewData = $this->loadDeliveryHistoryData($auth, $_GET);

        $tabCounts = $viewData['tabCounts'] ?? ['deliveries' => 0, 'remittances' => 0];
        $tabLabels = [
            'deliveries' => 'Delivery History',
            'remittances' => 'Remittance History',
        ];
        $cardHeading = $tabLabels[$viewData['activeTab']] ?? 'Delivery History';

        if ($partialTarget === 'delivery-history-results') {
            $this->renderPartialView(
                'delivery-history-results',
                'delivery/_history_results',
                $viewData,
                200,
                [
                    'card_heading' => $cardHeading,
                    'tab_count_deliveries' => '(' . (int)($tabCounts['deliveries'] ?? 0) . ')',
                    'tab_count_remittances' => '(' . (int)($tabCounts['remittances'] ?? 0) . ')',
                ]
            );
        }

        $this->render('delivery/history', $viewData);
    }

    /**
     * Dedicated Delivery Personnel Earnings & Performance page (GET /delivery/earnings).
     */
    public function earnings(): void
    {
        $auth = $this->requireDeliveryViewer('/delivery/earnings');
        $period = DeliveryEarningsService::normalizePeriod((string)($_GET['period'] ?? '30d'));
        $rawUnit = (string)($_GET['unit'] ?? $_GET['unit_id'] ?? $_GET['business_unit_id'] ?? 'all');
        $unitFilter = DeliveryEarningsService::normalizeUnitFilter($rawUnit);
        $page = \App\Core\Pagination::parsePage($_GET['page'] ?? 1);

        $service = new DeliveryEarningsService($this->db);
        $earningsData = $service->getEarningsDashboard(
            (int)$auth['emp_id'],
            !empty($auth['is_super']),
            $period,
            $unitFilter,
            $page,
            6
        );

        $this->render('delivery/earnings', [
            'title' => 'Earnings · Delivery Portal',
            'isSuper' => !empty($auth['is_super']),
            'earnings' => $earningsData,
        ]);
    }

    /**
     * Load paginated/searchable Delivery History & Remittance History for a DP across Units 1–3.
     *
     * @param array{uid:int, emp_id:int, unit_id:int, is_courier:bool, is_super:bool} $auth
     * @param array<string, mixed> $querySource
     * @return array<string, mixed>
     */
    private function loadDeliveryHistoryData(array $auth, array $querySource): array
    {
        $empId = (int)$auth['emp_id'];
        $isSuper = !empty($auth['is_super']);
        $tab = strtolower(trim((string)($querySource['tab'] ?? 'deliveries')));
        if (!in_array($tab, ['deliveries', 'remittances'], true)) {
            $tab = 'deliveries';
        }
        $q = trim((string)($querySource['q'] ?? ''));
        $amtExpr = CodRemittanceService::remittableAmountSql('co');

        // Search filter helper
        $searchSql = '';
        $searchParams = [];
        if ($q !== '') {
            $cleanQ = ltrim($q, '#');
            if (str_starts_with(strtoupper($cleanQ), 'ORD-')) {
                $cleanQ = substr($cleanQ, 4);
            }
            $numId = ctype_digit($cleanQ) ? (int)$cleanQ : 0;
            $like = "%{$q}%";
            $searchSql = " AND (co.order_id = ? OR c.first_name LIKE ? OR c.last_name LIKE ? OR CONCAT(c.first_name, ' ', c.last_name) LIKE ? OR COALESCE(co.delivery_barangay_name, '') LIKE ? OR COALESCE(co.delivery_city, '') LIKE ? OR bu.business_unit_name LIKE ?)";
            $searchParams = [$numId, $like, $like, $like, $like, $like, $like];
        }

        // Courier ownership filter
        $dpDeliveryWhere = $isSuper
            ? "co.order_status IN ('completed', 'delivery_failed', 'void')"
            : "(
                    (co.order_status IN ('completed', 'delivery_failed', 'void') AND (
                        co.delivery_employee_id = ?
                        OR EXISTS (
                            SELECT 1 FROM delivery_attempt da_h
                            WHERE da_h.order_id = co.order_id
                              AND da_h.business_unit_id = co.business_unit_id
                              AND da_h.courier_employee_id = ?
                        )
                    ))
               )";
        $dpDeliveryParams = $isSuper ? [] : [$empId, $empId];

        $dpRemitWhere = $isSuper
            ? "co.order_status = 'completed' AND co.cod_remittance_stage IS NOT NULL"
            : "co.order_status = 'completed' AND co.cod_remittance_stage IS NOT NULL AND co.delivery_employee_id = ?";
        $dpRemitParams = $isSuper ? [] : [$empId];

        // Tab counts
        $delivCntStmt = $this->db->prepare(
            "SELECT COUNT(*)
             FROM customer_order co
             JOIN business_unit bu ON bu.business_unit_id = co.business_unit_id
             JOIN customer c ON c.customer_id = co.customer_id
             WHERE co.business_unit_id IN (1, 2, 3)
               AND co.fulfillment_method = 'delivery'
               AND {$dpDeliveryWhere}
               {$searchSql}"
        );
        $delivCntStmt->execute([...$dpDeliveryParams, ...$searchParams]);
        $deliveriesCount = (int)$delivCntStmt->fetchColumn();

        $remitCntStmt = $this->db->prepare(
            "SELECT COUNT(*)
             FROM customer_order co
             JOIN business_unit bu ON bu.business_unit_id = co.business_unit_id
             JOIN customer c ON c.customer_id = co.customer_id
             WHERE co.business_unit_id IN (1, 2, 3)
               AND co.fulfillment_method = 'delivery'
               AND {$dpRemitWhere}
               AND NOT EXISTS (
                   SELECT 1 FROM payment pr
                   WHERE pr.order_id = co.order_id
                     AND ((pr.payment_type = 'refund' AND pr.payment_status = 'completed') OR pr.payment_status = 'refunded')
               )
               {$searchSql}"
        );
        $remitCntStmt->execute([...$dpRemitParams, ...$searchParams]);
        $remittancesCount = (int)$remitCntStmt->fetchColumn();

        $deliveryRows = [];
        $remittanceRows = [];

        if ($tab === 'deliveries') {
            $stmt = $this->db->prepare(
                "SELECT co.order_id,
                        co.business_unit_id,
                        bu.business_unit_name,
                        co.order_status,
                        co.order_date,
                        co.order_completed_at,
                        co.updated_at,
                        co.delivery_fee,
                        co.subtotal_amount,
                        co.total_amount,
                        co.delivery_barangay_name AS delivery_barangay,
                        co.delivery_city,
                        co.cod_remittance_stage,
                        co.cod_collected_at,
                        CONCAT(c.first_name, ' ', c.last_name) AS customer_name,
                        p.payment_method,
                        p.payment_status,
                        (SELECT MAX(COALESCE(da.completed_at, da.dispatched_at, da.created_at)) FROM delivery_attempt da WHERE da.order_id = co.order_id AND da.business_unit_id = co.business_unit_id) AS last_attempt_at
                 FROM customer_order co
                 JOIN business_unit bu ON bu.business_unit_id = co.business_unit_id
                 JOIN customer c ON c.customer_id = co.customer_id
                 LEFT JOIN payment p ON p.payment_id = (
                     SELECT p2.payment_id
                     FROM payment p2
                     WHERE p2.order_id = co.order_id AND p2.payment_type = 'payment'
                     ORDER BY (p2.payment_status = 'completed') DESC, p2.payment_id DESC
                     LIMIT 1
                 )
                 WHERE co.business_unit_id IN (1, 2, 3)
                   AND co.fulfillment_method = 'delivery'
                   AND {$dpDeliveryWhere}
                   {$searchSql}
                 ORDER BY COALESCE(co.order_completed_at, co.updated_at, co.order_date) DESC, co.order_id DESC"
            );
            $stmt->execute([...$dpDeliveryParams, ...$searchParams]);
            $deliveryRows = $stmt->fetchAll(\PDO::FETCH_ASSOC) ?: [];
            foreach ($deliveryRows as &$dr) {
                $dr['unit_badge_label'] = self::unitBadgeLabel((int)$dr['business_unit_id'], (string)($dr['business_unit_name'] ?? ''));
                $dr['remittable_amount'] = CodRemittanceService::resolveRemittableAmount($dr);
            }
            unset($dr);
        } else {
            $stmt = $this->db->prepare(
                "SELECT co.order_id,
                        co.business_unit_id,
                        bu.business_unit_name,
                        co.subtotal_amount,
                        co.total_amount,
                        co.delivery_fee,
                        {$amtExpr} AS remittable_amount,
                        co.cod_remittance_stage,
                        co.cod_collected_at,
                        co.receptionist_confirmed_at,
                        co.bm_confirmed_at,
                        CONCAT(c.first_name, ' ', c.last_name) AS customer_name,
                        CONCAT(rec_emp.first_name, ' ', rec_emp.last_name) AS receptionist_name
                 FROM customer_order co
                 JOIN business_unit bu ON bu.business_unit_id = co.business_unit_id
                 JOIN customer c ON c.customer_id = co.customer_id
                 LEFT JOIN employee rec_emp ON rec_emp.employee_id = co.receptionist_confirmed_by_employee_id
                 WHERE co.business_unit_id IN (1, 2, 3)
                   AND co.fulfillment_method = 'delivery'
                   AND {$dpRemitWhere}
                   AND NOT EXISTS (
                       SELECT 1 FROM payment pr
                       WHERE pr.order_id = co.order_id
                         AND ((pr.payment_type = 'refund' AND pr.payment_status = 'completed') OR pr.payment_status = 'refunded')
                   )
                   {$searchSql}
                 ORDER BY COALESCE(co.receptionist_confirmed_at, co.cod_collected_at, co.order_completed_at, co.order_date) DESC, co.order_id DESC"
            );
            $stmt->execute([...$dpRemitParams, ...$searchParams]);
            $remittanceRows = $stmt->fetchAll(\PDO::FETCH_ASSOC) ?: [];
            foreach ($remittanceRows as &$rr) {
                $rr['unit_badge_label'] = self::unitBadgeLabel((int)$rr['business_unit_id'], (string)($rr['business_unit_name'] ?? ''));
                $rr['dp_remit_meta'] = CodRemittanceService::resolveRoleDisplay($rr['cod_remittance_stage'] ?? null, 'dp');
            }
            unset($rr);
        }

        return [
            'title' => 'History · Delivery Portal',
            'activeTab' => $tab,
            'searchQuery' => $q,
            'tabCounts' => [
                'deliveries' => $deliveriesCount,
                'remittances' => $remittancesCount,
            ],
            'deliveryRows' => $deliveryRows,
            'remittanceRows' => $remittanceRows,
            'isSuper' => $isSuper,
        ];
    }

    /**
     * Legacy /delivery/remittances route redirects (302) to unified /delivery/orders page.
     */
    public function remittances(): void
    {
        $this->requireDeliveryViewer('/delivery/orders');
        $this->redirect('/delivery/orders');
    }

    /**
     * Read-only Employees directory for Delivery Personnel, reusing the shared directory view.
     */
    public function employees(): void
    {
        $auth = $this->requireDeliveryViewer('/delivery/employees');
        $partialTarget = $this->requestedAsyncRegion(['delivery-employees-results']);
        $viewerUnitId = (int)$auth['unit_id'];

        $q = trim((string)($_GET['q'] ?? ''));
        $posFilter = trim((string)($_GET['position'] ?? ''));
        $wsFilter = trim((string)($_GET['work_status'] ?? ''));
        $employees = EmployeeDirectory::listByUnit($this->db, $viewerUnitId, $q, $posFilter, $wsFilter);

        $viewData = [
            'title' => 'Employees · Delivery Portal',
            'unitId' => $viewerUnitId,
            'unitName' => self::unitBadgeLabel($viewerUnitId),
            'isSuper' => $auth['is_super'],
            'employees' => $employees,
            'searchQuery' => $q,
            'positionFilter' => $posFilter,
            'workStatusFilter' => $wsFilter,
            'employeesBasePath' => '/delivery/employees',
            'employeesSuggestUrl' => '/delivery/employees/suggestions',
            'employeesAsyncTarget' => 'delivery-employees-results',
            'showDirectoryIntro' => false,
        ];

        if ($partialTarget === 'delivery-employees-results') {
            $this->renderPartialView('delivery-employees-results', 'petstore_receptionist/_employees_results', $viewData);
        }

        $viewData['positions'] = EmployeeDirectory::distinctPositionsByUnit($this->db, $viewerUnitId);

        $this->render('petstore_receptionist/employees', $viewData);
    }

    /**
     * Autocomplete suggestions for the Delivery Personnel Employees directory.
     */
    public function employeeSuggestions(): void
    {
        $auth = $this->requireDeliveryViewer('/delivery/employees');
        $q = trim((string)($_GET['q'] ?? ''));
        $viewerUnitId = (int)$auth['unit_id'];

        $this->respondJsonPayload([
            'ok' => true,
            'suggestions' => EmployeeDirectory::suggestByUnit($this->db, $viewerUnitId, $q),
        ], 200);
    }

    /**
     * Load Delivery Orders dataset for full-page, partial GET, or post-mutation JSON refresh.
     * Batches order_item queries (eliminating N+1) while preserving all courier/oversight rules.
     *
     * @param array{uid:int, emp_id:int, unit_id:int, is_courier:bool, is_super:bool} $auth
     * @param array<string, mixed> $querySource
     * @return array<string, mixed>
     */
    private function loadDeliveryOrdersData(array $auth, array $querySource): array
    {
        $empId = $auth['emp_id'];
        $isCourier = $auth['is_courier'];
        $isSuper = !empty($auth['is_super']);

        $tab = strtolower(trim((string)($querySource['tab'] ?? 'queue')));
        if (!in_array($tab, ['queue', 'active'], true)) {
            $tab = 'queue';
        }

        $q = trim((string)($querySource['q'] ?? ''));
        $viewOrderId = isset($querySource['view']) && ctype_digit((string)$querySource['view']) ? (int)$querySource['view'] : null;

        $todayDate = $this->philippineTodayDate();
        $attemptService = new DeliveryAttemptService($this->db);

        $sql = "SELECT co.*,
                       CONCAT(c.first_name, ' ', c.last_name) AS customer_name,
                       c.phone AS customer_phone,
                       ua.email AS customer_email,
                       p.payment_id,
                       p.amount AS payment_amount,
                       p.payment_method,
                       p.payment_status,
                       p.collection_channel,
                       p.collected_by_employee_id,
                       p.collected_at,
                       active_alloc.remittance_id AS active_remittance_id,
                       active_rmt.remittance_reference AS active_remittance_reference,
                       active_rmt.remittance_status AS active_remittance_status,
                       EXISTS(
                           SELECT 1 FROM payment pr
                           WHERE pr.order_id = co.order_id
                             AND ((pr.payment_type = 'refund' AND pr.payment_status = 'completed') OR pr.payment_status = 'refunded')
                       ) AS is_refunded,
                       CONCAT(deliv_emp.first_name, ' ', deliv_emp.last_name) AS delivery_employee_name,
                       bu.business_unit_name
                FROM customer_order co
                JOIN business_unit bu ON bu.business_unit_id = co.business_unit_id
                JOIN customer c ON c.customer_id = co.customer_id
                LEFT JOIN user_account ua ON ua.user_account_id = c.user_account_id
                LEFT JOIN payment p ON p.payment_id = (
                    SELECT p2.payment_id
                    FROM payment p2
                    WHERE p2.order_id = co.order_id AND p2.payment_type = 'payment'
                    ORDER BY (p2.payment_status = 'completed') DESC, p2.payment_id DESC
                    LIMIT 1
                )
                LEFT JOIN courier_cod_remittance_allocation active_alloc ON active_alloc.active_payment_id = p.payment_id
                LEFT JOIN courier_cod_remittance active_rmt ON active_rmt.remittance_id = active_alloc.remittance_id
                LEFT JOIN employee deliv_emp ON deliv_emp.employee_id = co.delivery_employee_id
                WHERE co.business_unit_id IN (1, 2, 3)
                  AND co.fulfillment_method = 'delivery'
                  AND co.order_status <> 'void'";
        $params = [];

        if ($isCourier && !$isSuper) {
            if ($tab === 'queue') {
                // Unclaimed prepared/out-for-delivery orders + failed deliveries with remaining attempts (< MAX_ATTEMPTS)
                // available for independent dispatch by any active Delivery Personnel employee.
                $sql .= " AND (
                            (co.order_status IN ('processing', 'out_for_delivery') AND co.delivery_employee_id IS NULL)
                            OR (
                                co.order_status = 'delivery_failed'
                                AND (
                                    SELECT COALESCE(MAX(da_q.attempt_number), 0)
                                    FROM delivery_attempt da_q
                                    WHERE da_q.order_id = co.order_id
                                      AND da_q.business_unit_id = co.business_unit_id
                                ) < ?
                            )
                          )";
                $params[] = DeliveryAttemptService::MAX_ATTEMPTS;
            } elseif ($tab === 'active') {
                $sql .= " AND co.order_status = 'out_for_delivery' AND co.delivery_employee_id = ?";
                $params[] = $empId;
            } else {
                // Completed orders handled by this courier (final or earlier attempt) + open failed deliveries (< 4 attempts).
                // Voided orders are strictly excluded.
                $sql .= " AND (
                            (co.order_status = 'completed' AND (
                                co.delivery_employee_id = ?
                                OR EXISTS (
                                    SELECT 1 FROM delivery_attempt da_h
                                    WHERE da_h.order_id = co.order_id
                                      AND da_h.business_unit_id = co.business_unit_id
                                      AND da_h.courier_employee_id = ?
                                )
                            ))
                            OR (
                                co.order_status = 'delivery_failed'
                                AND (
                                    SELECT COALESCE(MAX(da_f.attempt_number), 0)
                                    FROM delivery_attempt da_f
                                    WHERE da_f.order_id = co.order_id
                                      AND da_f.business_unit_id = co.business_unit_id
                                ) < ?
                            )
                          )";
                $params[] = $empId;
                $params[] = $empId;
                $params[] = DeliveryAttemptService::MAX_ATTEMPTS;
            }
        } else {
            if ($tab === 'queue') {
                $sql .= " AND (
                            (co.order_status IN ('processing', 'out_for_delivery') AND co.delivery_employee_id IS NULL)
                            OR (
                                co.order_status = 'delivery_failed'
                                AND (
                                    SELECT COALESCE(MAX(da_q.attempt_number), 0)
                                    FROM delivery_attempt da_q
                                    WHERE da_q.order_id = co.order_id
                                      AND da_q.business_unit_id = co.business_unit_id
                                ) < ?
                            )
                          )";
                $params[] = DeliveryAttemptService::MAX_ATTEMPTS;
            } elseif ($tab === 'active') {
                $sql .= " AND co.order_status = 'out_for_delivery' AND co.delivery_employee_id IS NOT NULL";
            } else {
                $sql .= " AND co.order_status IN ('completed','delivery_failed')";
            }
        }

        if ($q !== '') {
            $cleanQ = ltrim($q, '#');
            if (str_starts_with(strtoupper($cleanQ), 'ORD-')) {
                $cleanQ = substr($cleanQ, 4);
            }
            $isNum = ctype_digit($cleanQ);
            $sql .= " AND (co.order_id = ? OR c.first_name LIKE ? OR c.last_name LIKE ? OR CONCAT(c.first_name, ' ', c.last_name) LIKE ? OR c.phone LIKE ? OR co.delivery_city LIKE ?)";
            $params[] = $isNum ? (int)$cleanQ : 0;
            $params[] = "%$q%";
            $params[] = "%$q%";
            $params[] = "%$q%";
            $params[] = "%$q%";
            $params[] = "%$q%";
        }

        $sql .= " ORDER BY co.order_date DESC, co.order_id DESC";
        $stmt = $this->db->prepare($sql);
        $stmt->execute($params);
        $orders = $stmt->fetchAll();

        $attemptsByOrder = $attemptService->fetchAttemptsByOrderIds(
            array_column($orders, 'order_id'),
            null
        );

        // Batch hydrate order_item rows for all visible orders (eliminating N+1)
        $itemsByOrder = [];
        $orderIds = array_values(array_unique(array_map(static fn($r) => (int)$r['order_id'], $orders)));
        if ($orderIds !== []) {
            $ph = implode(',', array_fill(0, count($orderIds), '?'));
            $batchItStmt = $this->db->prepare(
                "SELECT oi.order_id, oi.order_item_id, oi.quantity, oi.unit_price, p.product_name, p.product_category, p.image_url, p.sku
                 FROM order_item oi
                 JOIN business_product bp ON bp.business_product_id = oi.business_product_id
                 JOIN product p ON p.product_id = bp.product_id
                 WHERE oi.order_id IN ({$ph})
                 ORDER BY oi.order_item_id ASC"
            );
            $batchItStmt->execute($orderIds);
            foreach ($batchItStmt->fetchAll() as $itRow) {
                $itemsByOrder[(int)$itRow['order_id']][] = $itRow;
            }
        }

        $hydrateOrder = function (array $o, ?array $preloadedAttempts = null, ?array $preloadedItems = null) use ($attemptService): array {
            $ordId = (int)$o['order_id'];
            if ($preloadedItems !== null) {
                $o['items'] = $preloadedItems;
            } else {
                $itStmt = $this->db->prepare(
                    "SELECT oi.order_item_id, oi.quantity, oi.unit_price, p.product_name, p.product_category, p.image_url, p.sku
                     FROM order_item oi
                     JOIN business_product bp ON bp.business_product_id = oi.business_product_id
                     JOIN product p ON p.product_id = bp.product_id
                     WHERE oi.order_id = ?
                     ORDER BY oi.order_item_id ASC"
                );
                $itStmt->execute([$ordId]);
                $o['items'] = $itStmt->fetchAll();
            }

            $elig = $this->resolvePaymentEligibility(
                $o['payment_method'] !== null ? (string)$o['payment_method'] : null,
                $o['payment_status'] !== null ? (string)$o['payment_status'] : null,
                !empty($o['is_refunded'])
            );
            $o['payment_eligible'] = $elig['eligible'];
            $o['payment_ineligible_reason'] = $elig['reason'];

            $attempts = $preloadedAttempts;
            if ($attempts === null) {
                $fetched = $attemptService->fetchAttemptsByOrderIds([$ordId], null);
                $attempts = $fetched[$ordId] ?? [];
            }
            $o['unit_badge_label'] = self::unitBadgeLabel((int)($o['business_unit_id'] ?? 1), (string)($o['business_unit_name'] ?? ''));
            $o['dp_remit_meta'] = CodRemittanceService::resolveRoleDisplay($o['cod_remittance_stage'] ?? null, 'dp');
            $o['remittable_amount'] = CodRemittanceService::resolveRemittableAmount($o);
            $o = array_merge($o, DeliveryAttemptService::summarizeAttemptState($o, $attempts));
            return $o;
        };

        foreach ($orders as &$o) {
            $oid = (int)$o['order_id'];
            $o = $hydrateOrder($o, $attemptsByOrder[$oid] ?? [], $itemsByOrder[$oid] ?? []);
        }
        unset($o);

        $selectedOrder = null;
        if ($viewOrderId !== null) {
            foreach ($orders as $o) {
                if ((int)$o['order_id'] === $viewOrderId) {
                    $selectedOrder = $o;
                    break;
                }
            }
            if (!$selectedOrder) {
                $sOrd = $this->db->prepare(
                    "SELECT co.*,
                            CONCAT(c.first_name, ' ', c.last_name) AS customer_name,
                            c.phone AS customer_phone,
                            ua.email AS customer_email,
                            p.payment_id,
                            p.amount AS payment_amount,
                            p.payment_method,
                            p.payment_status,
                            p.collection_channel,
                            p.collected_by_employee_id,
                            p.collected_at,
                            active_alloc.remittance_id AS active_remittance_id,
                            active_rmt.remittance_reference AS active_remittance_reference,
                            active_rmt.remittance_status AS active_remittance_status,
                            EXISTS(
                                SELECT 1 FROM payment pr
                                WHERE pr.order_id = co.order_id
                                  AND ((pr.payment_type = 'refund' AND pr.payment_status = 'completed') OR pr.payment_status = 'refunded')
                            ) AS is_refunded,
                            CONCAT(deliv_emp.first_name, ' ', deliv_emp.last_name) AS delivery_employee_name,
                            bu.business_unit_name
                     FROM customer_order co
                     JOIN business_unit bu ON bu.business_unit_id = co.business_unit_id
                     JOIN customer c ON c.customer_id = co.customer_id
                     LEFT JOIN user_account ua ON ua.user_account_id = c.user_account_id
                     LEFT JOIN payment p ON p.payment_id = (
                         SELECT p2.payment_id
                         FROM payment p2
                         WHERE p2.order_id = co.order_id AND p2.payment_type = 'payment'
                         ORDER BY (p2.payment_status = 'completed') DESC, p2.payment_id DESC
                         LIMIT 1
                     )
                     LEFT JOIN courier_cod_remittance_allocation active_alloc ON active_alloc.active_payment_id = p.payment_id
                     LEFT JOIN courier_cod_remittance active_rmt ON active_rmt.remittance_id = active_alloc.remittance_id
                     LEFT JOIN employee deliv_emp ON deliv_emp.employee_id = co.delivery_employee_id
                     WHERE co.order_id = ?
                       AND co.business_unit_id IN (1, 2, 3)
                       AND co.fulfillment_method = 'delivery'
                       AND co.order_status <> 'void'
                     LIMIT 1"
                );
                $sOrd->execute([$viewOrderId]);
                $candidate = $sOrd->fetch();
                if ($candidate) {
                    $candEmp = $candidate['delivery_employee_id'] !== null ? (int)$candidate['delivery_employee_id'] : null;
                    $candStatus = (string)$candidate['order_status'];
                    $candAttemptsMap = $attemptService->fetchAttemptsByOrderIds([(int)$candidate['order_id']], null);
                    $candAttempts = $candAttemptsMap[(int)$candidate['order_id']] ?? [];
                    $courierParticipated = false;
                    foreach ($candAttempts as $ca) {
                        if ((int)($ca['courier_employee_id'] ?? 0) === $empId) {
                            $courierParticipated = true;
                            break;
                        }
                    }
                    $allowedView = !$isCourier || $isSuper
                        || ($candEmp === null && $candStatus === 'processing')
                        || ($candStatus === 'delivery_failed')
                        || (($candEmp === $empId || $candEmp === null) && $candStatus === 'out_for_delivery')
                        || ($candStatus === 'completed' && ($candEmp === $empId || $courierParticipated));
                    if ($allowedView) {
                        $selectedOrder = $hydrateOrder($candidate, $candAttempts);
                    }
                }
            }
        }

        $remittanceState = ($isCourier && $empId > 0)
            ? $this->loadCourierCodRemittanceState($empId)
            : ['unremitted' => [], 'batches' => []];

        $codRemitSvc = new CodRemittanceService($this->db);
        $dpSummary = $codRemitSvc->getDpSummaryMetrics($empId, !empty($auth['is_super']));

        // Compute live tab counts (Dispatch Queue, My Deliveries, Delivery History) across Units 1–3
        $maxAtt = DeliveryAttemptService::MAX_ATTEMPTS;
        $cntWhere = "WHERE co.business_unit_id IN (1, 2, 3) AND co.fulfillment_method = 'delivery' AND co.order_status <> 'void'";
        $cntParams = [];
        if ($q !== '') {
            $cleanQ = ltrim($q, '#');
            if (str_starts_with(strtoupper($cleanQ), 'ORD-')) {
                $cleanQ = substr($cleanQ, 4);
            }
            $numId = ctype_digit($cleanQ) ? (int)$cleanQ : 0;
            $like = "%{$q}%";
            $cntWhere .= " AND (co.order_id = ? OR c.first_name LIKE ? OR c.last_name LIKE ? OR CONCAT(c.first_name, ' ', c.last_name) LIKE ? OR c.phone LIKE ? OR c.city LIKE ?)";
            array_push($cntParams, $numId, $like, $like, $like, $like, $like);
        }
        if ($isCourier && !$isSuper) {
            $cntSql = "SELECT
                SUM(CASE WHEN (co.order_status IN ('processing', 'out_for_delivery') AND co.delivery_employee_id IS NULL)
                    OR (co.order_status = 'delivery_failed' AND (SELECT COALESCE(MAX(da_q.attempt_number), 0) FROM delivery_attempt da_q WHERE da_q.order_id = co.order_id AND da_q.business_unit_id = co.business_unit_id) < {$maxAtt})
                    THEN 1 ELSE 0 END) AS queue_cnt,
                SUM(CASE WHEN co.order_status = 'out_for_delivery' AND co.delivery_employee_id = ?
                    THEN 1 ELSE 0 END) AS active_cnt,
                SUM(CASE WHEN (co.order_status = 'completed' AND (co.delivery_employee_id = ? OR EXISTS (SELECT 1 FROM delivery_attempt da_h WHERE da_h.order_id = co.order_id AND da_h.business_unit_id = co.business_unit_id AND da_h.courier_employee_id = ?)))
                    OR (co.order_status = 'delivery_failed' AND (SELECT COALESCE(MAX(da_f.attempt_number), 0) FROM delivery_attempt da_f WHERE da_f.order_id = co.order_id AND da_f.business_unit_id = co.business_unit_id) < {$maxAtt})
                    THEN 1 ELSE 0 END) AS history_cnt
                FROM customer_order co
                JOIN customer c ON c.customer_id = co.customer_id
                {$cntWhere}";
            $cntExecParams = [$empId, $empId, $empId, ...$cntParams];
        } else {
            $cntSql = "SELECT
                SUM(CASE WHEN (co.order_status IN ('processing', 'out_for_delivery') AND co.delivery_employee_id IS NULL)
                    OR (co.order_status = 'delivery_failed' AND (SELECT COALESCE(MAX(da_q.attempt_number), 0) FROM delivery_attempt da_q WHERE da_q.order_id = co.order_id AND da_q.business_unit_id = co.business_unit_id) < {$maxAtt})
                    THEN 1 ELSE 0 END) AS queue_cnt,
                SUM(CASE WHEN co.order_status = 'out_for_delivery' AND co.delivery_employee_id IS NOT NULL THEN 1 ELSE 0 END) AS active_cnt,
                SUM(CASE WHEN co.order_status IN ('completed','delivery_failed') THEN 1 ELSE 0 END) AS history_cnt
                FROM customer_order co
                JOIN customer c ON c.customer_id = co.customer_id
                {$cntWhere}";
            $cntExecParams = $cntParams;
        }
        $cntStmt = $this->db->prepare($cntSql);
        $cntStmt->execute($cntExecParams);
        $cntRow = $cntStmt->fetch(\PDO::FETCH_ASSOC) ?: [];
        $tabCounts = [
            'queue' => (int)($cntRow['queue_cnt'] ?? 0),
            'active' => (int)($cntRow['active_cnt'] ?? 0),
            'history' => (int)($cntRow['history_cnt'] ?? 0),
        ];

        return [
            'title' => 'Deliveries · Multi-Unit Portal',
            'unitId' => (int)$auth['unit_id'],
            'unitName' => 'All Business Units',
            'isCourier' => $isCourier,
            'isSuper' => $auth['is_super'],
            'empId' => $empId,
            'orders' => $orders,
            'activeTab' => $tab,
            'tabCounts' => $tabCounts,
            'dpSummary' => $dpSummary,
            'searchQuery' => $q,
            'selectedOrder' => $selectedOrder,
            'todayDate' => $todayDate,
            'unremittedCodPayments' => $remittanceState['unremitted'],
            'courierRemittances' => $remittanceState['batches'],
        ];
    }

    /**
     * Emit either a Stage 2B async JSON region refresh or a standard flash+redirect response.
     *
     * @param array{uid:int, emp_id:int, unit_id:int, is_courier:bool, is_super:bool} $auth
     */
    private function respondDeliveryMutationSuccess(array $auth, string $message, string $fallbackRedirect): void
    {
        if ($this->isAsyncJsonRequest()) {
            $queryParams = AsyncContext::currentQueryParams('/delivery/orders');
            unset($queryParams['view']);
            $viewData = $this->loadDeliveryOrdersData($auth, $queryParams);
            $tabCounts = $viewData['tabCounts'] ?? ['queue' => 0, 'active' => 0];
            $dpSummary = $viewData['dpSummary'] ?? [];
            $tabLabels = [
                'queue' => 'Dispatch Queue',
                'active' => 'My Deliveries',
            ];
            $cardHeading = $tabLabels[$viewData['activeTab']] ?? 'Deliveries';
            $regionHtml = $this->renderPartialToString('delivery/_orders_results', $viewData);
            $pendingAmt = (float)($dpSummary['pending_remittance_total'] ?? 0);
            $this->respondJsonPayload([
                'ok' => true,
                'message' => $message,
                'toast_type' => 'success',
                'region_html' => $regionHtml,
                'stats' => [
                    'card_heading' => $cardHeading,
                    'tab_count_queue' => '(' . (int)($tabCounts['queue'] ?? 0) . ')',
                    'tab_count_active' => '(' . (int)($tabCounts['active'] ?? 0) . ')',
                    'dp_nav_pending' => number_format($pendingAmt, 2),
                    'dp_nav_earnings' => number_format((float)($dpSummary['all_time_earnings_total'] ?? 0), 2),
                ],
            ], 200);
        }
        $this->flash('success', $message);
        $this->redirect($fallbackRedirect);
    }

    public function dispatch(int $orderId): void
    {
        CSRF::check();
        $auth = $this->requireCourierOperator();
        $uid = $auth['uid'];
        $empId = $auth['emp_id'];
        $orderUnitId = $this->resolveOrderUnitId($orderId);

        try {
            $reservationService = new OrderReservationService($this->db);
            $reservationService->dispatchDeliveryOrder(
                $orderId,
                $orderUnitId,
                $empId,
                $uid,
                function () use ($orderId): void {
                    $eligibility = $this->evaluatePaymentEligibility($orderId);
                    if (!$eligibility['eligible']) {
                        throw new RuntimeException(
                            (string)$eligibility['reason'],
                            OrderReservationService::ERR_UNPROCESSABLE
                        );
                    }
                }
            );

            $this->respondDeliveryMutationSuccess(
                $auth,
                "Order #ORD-{$orderId} is now Out for Delivery (Attempt 1 of " . DeliveryAttemptService::MAX_ATTEMPTS . ').',
                '/delivery/orders?tab=active&view=' . $orderId
            );
        } catch (RuntimeException $e) {
            if (stripos($e->getMessage(), 'void') !== false) {
                $fallback = '/delivery/orders?tab=history';
            } else {
                $tab = str_contains($e->getMessage(), 'Delivery Failed') ? 'history' : 'queue';
                $fallback = "/delivery/orders?tab={$tab}&view=" . $orderId;
            }
            $this->handleServiceException($e, $fallback);
        }
    }

    public function redispatch(int $orderId): void
    {
        CSRF::check();
        $auth = $this->requireCourierOperator();
        $uid = $auth['uid'];
        $empId = $auth['emp_id'];
        $orderUnitId = $this->resolveOrderUnitId($orderId);

        $confirmations = DeliveryAttemptService::parseAccuracyConfirmations($_POST);

        try {
            $attemptService = new DeliveryAttemptService($this->db);
            $result = $attemptService->redispatchFailedDeliveryOrder(
                $orderId,
                $orderUnitId,
                $empId,
                $uid,
                $confirmations,
                function () use ($orderId): void {
                    $eligibility = $this->evaluatePaymentEligibility($orderId);
                    if (!$eligibility['eligible']) {
                        throw new RuntimeException(
                            (string)$eligibility['reason'],
                            DeliveryAttemptService::ERR_UNPROCESSABLE
                        );
                    }
                }
            );

            $attNum = (int)$result['attempt_number'];
            $finalNote = $attNum === DeliveryAttemptService::MAX_ATTEMPTS
                ? ' Final attempt — a failed delivery will automatically void this order.'
                : '';
            $this->respondDeliveryMutationSuccess(
                $auth,
                "Order #ORD-{$orderId} re-dispatched (Attempt {$attNum} of " . DeliveryAttemptService::MAX_ATTEMPTS . ").{$finalNote}",
                '/delivery/orders?tab=active&view=' . $orderId
            );
        } catch (RuntimeException $e) {
            $fallback = stripos($e->getMessage(), 'void') !== false
                ? '/delivery/orders?tab=history'
                : '/delivery/orders?tab=queue&view=' . $orderId;
            $this->handleServiceException($e, $fallback);
        }
    }

    public function complete(int $orderId): void
    {
        CSRF::check();
        $auth = $this->requireCourierOperator();
        $uid = $auth['uid'];
        $empId = $auth['emp_id'];
        $orderUnitId = $this->resolveOrderUnitId($orderId);
        $confirmCodCollected = !empty($_POST['confirm_cod_collected']);

        try {
            $reservationService = new OrderReservationService($this->db);
            $paymentService = new OrderPaymentService($this->db);
            $onCompleted = static function () use ($paymentService, $orderId, $orderUnitId, $empId, $uid, $confirmCodCollected): void {
                if ($confirmCodCollected) {
                    $paymentService->collectDeliveryCodInTransaction($orderId, $orderUnitId, $empId, $uid);
                } else {
                    $paymentService->assertNoPendingDeliveryCodInTransaction($orderId);
                }
            };
            $reservationService->completeDeliveryOrder($orderId, $orderUnitId, $empId, $uid, $onCompleted);

            $msg = $confirmCodCollected
                ? "Order #ORD-{$orderId} marked as Delivered, COD cash collected, and added to Pending Remittance for Receptionist handover."
                : "Order #ORD-{$orderId} marked as Delivered.";
            $this->respondDeliveryMutationSuccess($auth, $msg, '/delivery/history');
        } catch (RuntimeException $e) {
            $this->handleServiceException($e, '/delivery/orders?tab=active&view=' . $orderId);
        }
    }

    public function collectCod(int $orderId): void
    {
        CSRF::check();
        $auth = $this->requireCourierOperator();
        $uid = $auth['uid'];
        $empId = $auth['emp_id'];
        $orderUnitId = $this->resolveOrderUnitId($orderId);

        try {
            $paymentService = new OrderPaymentService($this->db);
            $result = $paymentService->confirmDeliveryCodCollection($orderId, $orderUnitId, $empId, $uid);
            $this->respondDeliveryMutationSuccess(
                $auth,
                "Confirmed COD cash collection (₱" . number_format((float)$result['amount'], 2) . ") for Order #ORD-{$orderId} and added to Pending Remittance.",
                '/delivery/orders?tab=history&view=' . $orderId
            );
        } catch (RuntimeException $e) {
            $this->handleServiceException($e, '/delivery/orders?tab=history&view=' . $orderId);
        }
    }

    public function submitRemittance(): void
    {
        CSRF::check();
        $this->requireDeliveryViewer('/delivery/remittances');
        $this->forbidden('Delivery Personnel cannot submit, edit, verify, or delete remittance records.');
    }

    /**
     * Validate and normalize submitted remittance payment_ids from POST payload without silent coercion.
     *
     * @return list<int>
     */
    private function extractSubmittedRemittancePaymentIds(): array
    {
        $rawIds = array_key_exists('payment_ids', $_POST) ? $_POST['payment_ids'] : [];
        return OrderPaymentService::validatePositivePaymentIds($rawIds);
    }

    private function handleServiceException(RuntimeException $e, string $fallbackRedirect): void
    {
        $code = $e->getCode();
        if ($code === OrderReservationService::ERR_NOT_FOUND) {
            $this->notFound();
        }
        if ($code === OrderReservationService::ERR_FORBIDDEN) {
            $this->forbidden($e->getMessage());
        }
        if ($this->isAsyncJsonRequest()) {
            $this->respondJsonPayload([
                'ok' => false,
                'code' => 'validation_error',
                'error' => $e->getMessage(),
            ], 422);
        }
        $this->flash('error', $e->getMessage());
        $this->redirect($fallbackRedirect);
    }

    /**
     * @return array{unremitted:array<int,array<string,mixed>>, batches:array<int,array<string,mixed>>}
     */
    private function loadCourierCodRemittanceState(int $empId): array
    {
        $batchStmt = $this->db->prepare(
            "SELECT r.remittance_id, r.remittance_reference, r.expected_total, r.remitted_total,
                    r.remittance_status, r.submitted_at, r.notes,
                    COUNT(a.allocation_id) AS payment_count
             FROM courier_cod_remittance r
             LEFT JOIN courier_cod_remittance_allocation a ON a.remittance_id = r.remittance_id AND a.allocation_status = 'active'
             WHERE r.business_unit_id IN (1, 2, 3) AND r.courier_employee_id = ?
             GROUP BY r.remittance_id
             ORDER BY r.submitted_at DESC, r.remittance_id DESC
             LIMIT 20"
        );
        $batchStmt->execute([$empId]);
        $batches = $batchStmt->fetchAll() ?: [];

        return ['unremitted' => [], 'batches' => $batches];
    }

    public function fail(int $orderId): void
    {
        CSRF::check();
        $auth = $this->requireCourierOperator();
        $uid = $auth['uid'];
        $empId = $auth['emp_id'];
        $orderUnitId = $this->resolveOrderUnitId($orderId);

        $reason = (string)($_POST['delivery_failure_reason'] ?? '');

        try {
            $attemptService = new DeliveryAttemptService($this->db);
            $result = $attemptService->failDeliveryAttempt(
                $orderId,
                $orderUnitId,
                $empId,
                $uid,
                $reason
            );

            if (!empty($result['voided'])) {
                $this->respondDeliveryMutationSuccess(
                    $auth,
                    "Order #ORD-{$orderId} failed on final attempt (" . DeliveryAttemptService::MAX_ATTEMPTS . ' of '
                    . DeliveryAttemptService::MAX_ATTEMPTS . ') and has been automatically marked Void. It is no longer visible in delivery queues.',
                    '/delivery/orders?tab=history'
                );
            }

            $attNum = (int)$result['attempt_number'];
            $remaining = (int)$result['remaining_attempts'];
            $this->respondDeliveryMutationSuccess(
                $auth,
                "Order #ORD-{$orderId} marked as Delivery Failed (Attempt {$attNum} of "
                . DeliveryAttemptService::MAX_ATTEMPTS . "; {$remaining} retry attempt(s) remaining).",
                '/delivery/orders?tab=history&view=' . $orderId
            );
        } catch (RuntimeException $e) {
            $fallback = stripos($e->getMessage(), 'void') !== false
                ? '/delivery/orders?tab=history'
                : '/delivery/orders?tab=active&view=' . $orderId;
            $this->handleServiceException($e, $fallback);
        }
    }
}
