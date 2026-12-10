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
use App\Services\DeliveryAttemptService;
use App\Services\OrderPaymentService;
use App\Services\OrderReservationService;
use RuntimeException;

final class DeliveryController extends Controller
{
    private const PET_STORE_UNIT_ID = 1;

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
            "SELECT e.employee_id
             FROM user_account ua
             JOIN employee e ON e.user_account_id = ua.user_account_id
                              AND e.employee_status = 'active'
                              AND e.business_unit_id = ?
             JOIN account_role ar ON ar.user_account_id = ua.user_account_id
                                  AND ar.business_unit_id = e.business_unit_id
             JOIN role r ON r.role_id = ar.role_id AND r.role_name = 'DELIVERY_PERSONNEL'
             JOIN business_unit bu ON bu.business_unit_id = ar.business_unit_id AND bu.business_unit_status = 'active'
             WHERE ua.user_account_id = ? AND ua.account_status = 'active'
             LIMIT 1"
        );
        $stmt->execute([self::PET_STORE_UNIT_ID, (int)$uid]);
        $empId = $stmt->fetchColumn();

        if ($empId !== false && (int)$empId > 0) {
            return [
                'uid' => (int)$uid,
                'emp_id' => (int)$empId,
                'unit_id' => self::PET_STORE_UNIT_ID,
                'is_courier' => true,
                'is_super' => $isSuper,
            ];
        }

        if ($isSuper) {
            $superEmpId = $this->resolveOrProvisionSystemAdminEmployeeId((int)$uid, self::PET_STORE_UNIT_ID);

            return [
                'uid' => (int)$uid,
                'emp_id' => $superEmpId,
                'unit_id' => self::PET_STORE_UNIT_ID,
                'is_courier' => true,
                'is_super' => true,
            ];
        }

        $this->forbidden('Access denied: Pet Store Delivery Personnel privileges are required.');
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
        $this->requireAttendanceForBusinessAction((int)$auth['emp_id'], (int)$auth['unit_id']);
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
        $partialTarget = $this->requestedAsyncRegion(['delivery-orders-results']);
        $viewData = $this->loadDeliveryOrdersData($auth, $_GET);

        $tabCounts = $viewData['tabCounts'] ?? ['queue' => 0, 'active' => 0, 'history' => 0];
        $tabLabels = [
            'queue' => 'Dispatch Queue',
            'active' => 'My Deliveries',
            'history' => 'Delivery History',
        ];
        $cardHeading = $tabLabels[$viewData['activeTab']] ?? 'Deliveries';
        if ($partialTarget === 'delivery-orders-results') {
            $this->renderPartialView(
                'delivery-orders-results',
                'delivery/_orders_results',
                $viewData,
                200,
                [
                    'card_heading' => $cardHeading,
                    'tab_count_queue' => '(' . (int)($tabCounts['queue'] ?? 0) . ')',
                    'tab_count_active' => '(' . (int)($tabCounts['active'] ?? 0) . ')',
                    'tab_count_history' => '(' . (int)($tabCounts['history'] ?? 0) . ')',
                ]
            );
        }

        $this->render('delivery/orders', $viewData);
    }

    /**
     * Strictly read-only COD Remittances view for the logged-in Delivery Personnel courier.
     * Shows only the logged-in courier's submitted COD remittance records and statuses.
     */
    public function remittances(): void
    {
        $auth = $this->requireDeliveryViewer('/delivery/remittances');
        $partialTarget = $this->requestedAsyncRegion(['delivery-remittances-results']);
        $q = trim((string)($_GET['q'] ?? ''));
        $remitTab = strtolower(trim((string)($_GET['tab'] ?? 'all')));
        if (!in_array($remitTab, ['all', 'received', 'not_received'], true)) {
            $remitTab = 'all';
        }

        $empId = (int)$auth['emp_id'];
        $paymentService = new OrderPaymentService($this->db);
        $remittanceBatches = !empty($auth['is_super'])
            ? $paymentService->fetchRemittanceBatches(self::PET_STORE_UNIT_ID, $q, null)
            : ($empId > 0 ? $paymentService->fetchRemittanceBatches(self::PET_STORE_UNIT_ID, $q, $empId) : []);
        $onlineOrderRows = !empty($auth['is_super'])
            ? $paymentService->fetchOnlineOrderRemittances(self::PET_STORE_UNIT_ID, $q, null)
            : ($empId > 0 ? $paymentService->fetchOnlineOrderRemittances(self::PET_STORE_UNIT_ID, $q, $empId) : []);

        // Flatten to 1:1 per-order rows, compute tab counts, and filter by Receptionist receipt status exclusively
        $candidateRows = [];
        foreach ($remittanceBatches as $batch) {
            foreach (($batch['allocations'] ?? []) as $alloc) {
                $candidateRows[] = [
                    'row_type' => 'cod_allocation',
                    'alloc' => $alloc,
                    'courier_name' => (string)($batch['courier_name'] ?? ''),
                    'submitted_at' => (string)($batch['submitted_at'] ?? ''),
                ];
            }
        }
        foreach ($onlineOrderRows as $oRow) {
            $candidateRows[] = $oRow;
        }

        $rows = [];
        $tabCounts = ['all' => 0, 'received' => 0, 'not_received' => 0];
        foreach ($candidateRows as $row) {
            $alloc = $row['alloc'];
            $isRecReceived = !empty($alloc['receptionist_received']);
            $isHistClosed = !empty($alloc['is_historically_closed']);
            $tabCounts['all']++;
            if (!$isHistClosed) {
                if ($isRecReceived) {
                    $tabCounts['received']++;
                } else {
                    $tabCounts['not_received']++;
                }
            }
            if ($remitTab === 'received' && (!$isRecReceived || $isHistClosed)) {
                continue;
            }
            if ($remitTab === 'not_received' && ($isRecReceived || $isHistClosed)) {
                continue;
            }
            $rows[] = $row;
        }

        usort($rows, static function (array $a, array $b): int {
            $aRank = !empty($a['alloc']['is_historically_closed']) ? 2 : (!empty($a['alloc']['receptionist_received']) ? 1 : 0);
            $bRank = !empty($b['alloc']['is_historically_closed']) ? 2 : (!empty($b['alloc']['receptionist_received']) ? 1 : 0);
            if ($aRank !== $bRank) {
                return $aRank <=> $bRank;
            }
            $cmpDate = strcmp((string)($b['submitted_at'] ?? ''), (string)($a['submitted_at'] ?? ''));
            if ($cmpDate !== 0) {
                return $cmpDate;
            }
            return (int)($b['alloc']['order_id'] ?? 0) <=> (int)($a['alloc']['order_id'] ?? 0);
        });

        $tabLabels = [
            'all' => 'All',
            'received' => 'Received',
            'not_received' => 'Not Received',
        ];
        $cardHeadings = [
            'all' => 'All Remittances',
            'received' => 'Received Remittances',
            'not_received' => 'Not Received Remittances',
        ];
        $cardHeading = $cardHeadings[$remitTab] ?? 'All Remittances';

        $viewData = [
            'title' => 'Remittances · Pet Store Delivery',
            'unitId' => self::PET_STORE_UNIT_ID,
            'unitName' => Units::PET_STORE,
            'isCourier' => $auth['is_courier'],
            'isSuper' => $auth['is_super'],
            'empId' => $empId,
            'remittanceBatches' => $remittanceBatches,
            'remittanceRows' => $rows,
            'remitTab' => $remitTab,
            'tabLabels' => $tabLabels,
            'tabCounts' => $tabCounts,
            'cardHeading' => $cardHeading,
            'searchQuery' => $q,
            'readOnlyMode' => true,
        ];

        if ($partialTarget === 'delivery-remittances-results') {
            $this->renderPartialView('delivery-remittances-results', 'delivery/_remittances_results', $viewData, 200, [
                'card_heading' => $cardHeading,
                'tab_count_all' => '(' . (int)$tabCounts['all'] . ')',
                'tab_count_received' => '(' . (int)$tabCounts['received'] . ')',
                'tab_count_not_received' => '(' . (int)$tabCounts['not_received'] . ')',
            ]);
        }

        $this->render('delivery/remittances', $viewData);
    }

    /**
     * Read-only Pet Store Employees directory for Delivery Personnel, reusing the shared directory view.
     */
    public function employees(): void
    {
        $auth = $this->requireDeliveryViewer('/delivery/employees');
        $partialTarget = $this->requestedAsyncRegion(['delivery-employees-results']);

        $q = trim((string)($_GET['q'] ?? ''));
        $posFilter = trim((string)($_GET['position'] ?? ''));
        $wsFilter = trim((string)($_GET['work_status'] ?? ''));
        $employees = EmployeeDirectory::listByUnit($this->db, self::PET_STORE_UNIT_ID, $q, $posFilter, $wsFilter);

        $viewData = [
            'title' => 'Employees · Pet Store Delivery',
            'unitId' => self::PET_STORE_UNIT_ID,
            'unitName' => Units::PET_STORE,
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

        $viewData['positions'] = EmployeeDirectory::distinctPositionsByUnit($this->db, self::PET_STORE_UNIT_ID);

        $this->render('petstore_receptionist/employees', $viewData);
    }

    /**
     * Autocomplete suggestions for the Delivery Personnel Employees directory.
     */
    public function employeeSuggestions(): void
    {
        $this->requireDeliveryViewer('/delivery/employees');
        $q = trim((string)($_GET['q'] ?? ''));

        $this->respondJsonPayload([
            'ok' => true,
            'suggestions' => EmployeeDirectory::suggestByUnit($this->db, self::PET_STORE_UNIT_ID, $q),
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
        if (!in_array($tab, ['queue', 'active', 'history'], true)) {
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
                       CONCAT(deliv_emp.first_name, ' ', deliv_emp.last_name) AS delivery_employee_name
                FROM customer_order co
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
                WHERE co.business_unit_id = ?
                  AND co.fulfillment_method = 'delivery'
                  AND co.order_status <> 'void'";
        $params = [self::PET_STORE_UNIT_ID];

        if ($isCourier && !$isSuper) {
            if ($tab === 'queue') {
                // Unclaimed prepared orders + failed deliveries with remaining attempts (< MAX_ATTEMPTS)
                // available for independent re-dispatch by any active Pet Store DELIVERY_PERSONNEL employee.
                $sql .= " AND (
                            (co.order_status = 'processing' AND co.delivery_employee_id IS NULL)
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
                $sql .= " AND co.order_status = 'out_for_delivery' AND (co.delivery_employee_id = ? OR co.delivery_employee_id IS NULL)";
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
                            co.order_status = 'processing'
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
                $sql .= " AND co.order_status = 'out_for_delivery'";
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
            self::PET_STORE_UNIT_ID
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
                $fetched = $attemptService->fetchAttemptsByOrderIds([$ordId], self::PET_STORE_UNIT_ID);
                $attempts = $fetched[$ordId] ?? [];
            }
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
                            CONCAT(deliv_emp.first_name, ' ', deliv_emp.last_name) AS delivery_employee_name
                     FROM customer_order co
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
                       AND co.business_unit_id = ?
                       AND co.fulfillment_method = 'delivery'
                       AND co.order_status <> 'void'
                     LIMIT 1"
                );
                $sOrd->execute([$viewOrderId, self::PET_STORE_UNIT_ID]);
                $candidate = $sOrd->fetch();
                if ($candidate) {
                    $candEmp = $candidate['delivery_employee_id'] !== null ? (int)$candidate['delivery_employee_id'] : null;
                    $candStatus = (string)$candidate['order_status'];
                    $candAttemptsMap = $attemptService->fetchAttemptsByOrderIds([(int)$candidate['order_id']], self::PET_STORE_UNIT_ID);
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

        // Compute live tab counts (Dispatch Queue, My Deliveries, Delivery History)
        $maxAtt = DeliveryAttemptService::MAX_ATTEMPTS;
        $cntWhere = "WHERE co.business_unit_id = ? AND co.fulfillment_method = 'delivery' AND co.order_status <> 'void'";
        $cntParams = [self::PET_STORE_UNIT_ID];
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
                SUM(CASE WHEN (co.order_status = 'processing' AND co.delivery_employee_id IS NULL)
                    OR (co.order_status = 'delivery_failed' AND (SELECT COALESCE(MAX(da_q.attempt_number), 0) FROM delivery_attempt da_q WHERE da_q.order_id = co.order_id AND da_q.business_unit_id = co.business_unit_id) < {$maxAtt})
                    THEN 1 ELSE 0 END) AS queue_cnt,
                SUM(CASE WHEN co.order_status = 'out_for_delivery' AND (co.delivery_employee_id = ? OR co.delivery_employee_id IS NULL)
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
                SUM(CASE WHEN co.order_status = 'processing'
                    OR (co.order_status = 'delivery_failed' AND (SELECT COALESCE(MAX(da_q.attempt_number), 0) FROM delivery_attempt da_q WHERE da_q.order_id = co.order_id AND da_q.business_unit_id = co.business_unit_id) < {$maxAtt})
                    THEN 1 ELSE 0 END) AS queue_cnt,
                SUM(CASE WHEN co.order_status = 'out_for_delivery' THEN 1 ELSE 0 END) AS active_cnt,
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
            'title' => 'Deliveries · Pet Store',
            'unitId' => self::PET_STORE_UNIT_ID,
            'unitName' => Units::PET_STORE,
            'isCourier' => $isCourier,
            'isSuper' => $auth['is_super'],
            'empId' => $empId,
            'orders' => $orders,
            'activeTab' => $tab,
            'tabCounts' => $tabCounts,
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
            $tabCounts = $viewData['tabCounts'] ?? ['queue' => 0, 'active' => 0, 'history' => 0];
            $tabLabels = [
                'queue' => 'Dispatch Queue',
                'active' => 'My Deliveries',
                'history' => 'Delivery History',
            ];
            $cardHeading = $tabLabels[$viewData['activeTab']] ?? 'Deliveries';
            $regionHtml = $this->renderPartialToString('delivery/_orders_results', $viewData);
            $this->respondJsonPayload([
                'ok' => true,
                'message' => $message,
                'toast_type' => 'success',
                'region_html' => $regionHtml,
                'stats' => [
                    'card_heading' => $cardHeading,
                    'tab_count_queue' => '(' . (int)($tabCounts['queue'] ?? 0) . ')',
                    'tab_count_active' => '(' . (int)($tabCounts['active'] ?? 0) . ')',
                    'tab_count_history' => '(' . (int)($tabCounts['history'] ?? 0) . ')',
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

        try {
            $reservationService = new OrderReservationService($this->db);
            $reservationService->dispatchDeliveryOrder(
                $orderId,
                self::PET_STORE_UNIT_ID,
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

    /**
     * Re-dispatch a rescheduled failed delivery order (Attempts #2-#4).
     * Requires active Pet Store DELIVERY_PERSONNEL role (any active courier may claim a retry),
     * valid CSRF token, mandatory receptionist reschedule date <= today (Asia/Manila),
     * and all three server-validated order-accuracy confirmations.
     */
    public function redispatch(int $orderId): void
    {
        CSRF::check();
        $auth = $this->requireCourierOperator();
        $uid = $auth['uid'];
        $empId = $auth['emp_id'];

        $confirmations = DeliveryAttemptService::parseAccuracyConfirmations($_POST);

        try {
            $attemptService = new DeliveryAttemptService($this->db);
            $result = $attemptService->redispatchFailedDeliveryOrder(
                $orderId,
                self::PET_STORE_UNIT_ID,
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
        $confirmCodCollected = !empty($_POST['confirm_cod_collected']);

        try {
            $reservationService = new OrderReservationService($this->db);
            $paymentService = new OrderPaymentService($this->db);
            $onCompleted = static function () use ($paymentService, $orderId, $empId, $uid, $confirmCodCollected): void {
                if ($confirmCodCollected) {
                    $paymentService->collectDeliveryCodInTransaction($orderId, self::PET_STORE_UNIT_ID, $empId, $uid);
                } else {
                    $paymentService->assertNoPendingDeliveryCodInTransaction($orderId);
                }
            };
            $reservationService->completeDeliveryOrder($orderId, self::PET_STORE_UNIT_ID, $empId, $uid, $onCompleted);

            $msg = $confirmCodCollected
                ? "Order #ORD-{$orderId} marked as Completed, COD cash collected, and remittance created for receptionist handover."
                : "Order #ORD-{$orderId} marked as Completed.";
            $this->respondDeliveryMutationSuccess($auth, $msg, '/delivery/orders?tab=history&view=' . $orderId);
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

        try {
            $paymentService = new OrderPaymentService($this->db);
            $result = $paymentService->confirmDeliveryCodCollection($orderId, self::PET_STORE_UNIT_ID, $empId, $uid);
            $this->respondDeliveryMutationSuccess(
                $auth,
                "Confirmed COD cash collection (₱" . number_format((float)$result['amount'], 2) . ") for Order #ORD-{$orderId} and created remittance for receptionist handover.",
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
             WHERE r.business_unit_id = ? AND r.courier_employee_id = ?
             GROUP BY r.remittance_id
             ORDER BY r.submitted_at DESC, r.remittance_id DESC
             LIMIT 20"
        );
        $batchStmt->execute([self::PET_STORE_UNIT_ID, $empId]);
        $batches = $batchStmt->fetchAll() ?: [];

        return ['unremitted' => [], 'batches' => $batches];
    }

    public function fail(int $orderId): void
    {
        CSRF::check();
        $auth = $this->requireCourierOperator();
        $uid = $auth['uid'];
        $empId = $auth['emp_id'];

        $reason = (string)($_POST['delivery_failure_reason'] ?? '');

        try {
            $attemptService = new DeliveryAttemptService($this->db);
            $result = $attemptService->failDeliveryAttempt(
                $orderId,
                self::PET_STORE_UNIT_ID,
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
