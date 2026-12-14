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
use App\Services\OrderCancellationService;
use App\Services\OrderPaymentService;
use App\Services\OrderReservationService;
use App\Services\PosSaleService;
use DateTime;
use DateTimeImmutable;
use DateTimeZone;
use PDO;
use RuntimeException;
use Throwable;

final class PetStoreReceptionistController extends Controller
{
    private const PET_STORE_UNIT_ID = 1;

    /**
     * Helper to flash messages to session.
     */
    private function flash(string $type, string $message): void
    {
        Session::flash($type, $message);
    }

    /**
     * Checks if current request expects JSON.
     */
    private function wantsJson(): bool
    {
        $accept = $_SERVER['HTTP_ACCEPT'] ?? '';
        $xhr = $_SERVER['HTTP_X_REQUESTED_WITH'] ?? '';
        return str_contains($accept, 'application/json') || strtolower($xhr) === 'xmlhttprequest';
    }

    /**
     * Strict Authorization Guard:
     * Permits Super Administrator OR an active employee assigned the RECEPTIONIST role for Pet Store (business_unit_id = 1).
     * Enforces email-authenticated session and employee active context.
     *
     * @return array{0:int, 1:int, 2:int, 3:string, 4:bool} [user_id, employee_id, business_unit_id, business_unit_name, is_super_admin]
     */
    private function checkPetStoreReceptionist(): array
    {
        $uid = Session::get('user_id');
        if (!$uid) {
            $this->redirectUnauthenticated('/petstore/receptionist/sales');
        }

        $baseContext = Session::get('base_context', Session::get('employee_id') ? 'employee' : 'customer');
        $activeContext = Session::get('active_context', $baseContext);
        $authMethod = Session::get('auth_method', 'email');

        if ($baseContext !== 'employee' || $activeContext === 'customer' || $authMethod === 'username') {
            $this->forbidden('An email-authenticated Pet Store Receptionist session is required.');
        }

        $this->requireInvitationAcceptedForSession(
            (int)$uid,
            'Your employee account must complete invitation activation before accessing receptionist workspaces.'
        );

        $unitId = self::PET_STORE_UNIT_ID;
        $unitName = Units::PET_STORE;

        if ($this->isSuperAdmin()) {
            $empId = (int)Session::get('employee_id', 9);
            if ($empId === 0) {
                $sEmp = $this->db->prepare('SELECT employee_id FROM employee WHERE user_account_id = ? LIMIT 1');
                $sEmp->execute([(int)$uid]);
                $empId = (int)($sEmp->fetchColumn() ?: 9);
            }
            return [(int)$uid, $empId, $unitId, $unitName, true];
        }

        // Verify active employee record and RECEPTIONIST role for Pet Store (unit 1)
        $stmt = $this->db->prepare(
            "SELECT e.employee_id, bu.business_unit_id, bu.business_unit_name
             FROM user_account ua
             JOIN employee e ON e.user_account_id = ua.user_account_id AND e.employee_status = 'active'
             JOIN account_role ar ON ar.user_account_id = ua.user_account_id
             JOIN role r ON r.role_id = ar.role_id AND r.role_name = 'RECEPTIONIST'
             JOIN business_unit bu ON bu.business_unit_id = ar.business_unit_id AND bu.business_unit_status = 'active'
             WHERE ua.user_account_id = ? AND ar.business_unit_id = ? AND ua.account_status = 'active'
             LIMIT 1"
        );
        $stmt->execute([(int)$uid, $unitId]);
        $row = $stmt->fetch();

        if (!$row) {
            $this->forbidden('Access denied: Pet Store Receptionist privileges are required.');
        }

        return [(int)$uid, (int)$row['employee_id'], $unitId, $unitName, false];
    }

    /**
     * Build a one-row-per-parent subquery join for `payment` so order/sale listings never duplicate parent rows
     * and never pick an arbitrary payment row when multiple payments or refunds exist.
     */
    private function paymentSummaryJoinSql(string $foreignKey, string $parentAlias, string $paymentAlias = 'p', string $summaryAlias = 'ps'): string
    {
        if (!in_array($foreignKey, ['order_id', 'sale_id'], true)) {
            throw new \InvalidArgumentException('Unsupported payment foreign key: ' . $foreignKey);
        }

        return "LEFT JOIN (
                    SELECT p_sub.{$foreignKey},
                           MAX(CASE WHEN (p_sub.payment_type = 'refund' AND p_sub.payment_status = 'completed') OR p_sub.payment_status = 'refunded' THEN 1 ELSE 0 END) AS has_refunded,
                           MAX(CASE WHEN p_sub.payment_type = 'payment' AND p_sub.payment_status = 'completed' THEN p_sub.payment_id END) AS latest_completed_payment_id,
                           MAX(CASE WHEN p_sub.payment_type = 'payment' THEN p_sub.payment_id END) AS latest_payment_id
                    FROM payment p_sub
                    WHERE p_sub.{$foreignKey} IS NOT NULL
                    GROUP BY p_sub.{$foreignKey}
                ) {$summaryAlias} ON {$summaryAlias}.{$foreignKey} = {$parentAlias}.{$foreignKey}
                LEFT JOIN payment {$paymentAlias} ON {$paymentAlias}.payment_id = COALESCE({$summaryAlias}.latest_completed_payment_id, {$summaryAlias}.latest_payment_id)";
    }

    // ==========================================
    // 1. SALES PAGE & ACTIONS
    // ==========================================

    /**
     * Sales Page:
     * - Daily Total Sales card
     * - Daily Pending Orders card
     * - Recent Sales card (3 newest successful sales with View More history)
     * - New Sale modal data
     */
    public function sales(): void
    {
        [$uid, $empId, $unitId, $unitName, $isSuper] = $this->checkPetStoreReceptionist();
        $partialTarget = $this->requestedAsyncRegion(['receptionist-recent-sales']);

        // 1. Daily Total Sales (successful sales today)
        $totStmt = $this->db->prepare(
            "SELECT COALESCE(SUM(s.total_amount), 0) AS daily_total
             FROM sale s
             WHERE s.business_unit_id = ?
               AND s.sale_status = 'completed'
               AND DATE(s.sale_date) = CURDATE()"
        );
        $totStmt->execute([$unitId]);
        $dailyTotalSales = (float)$totStmt->fetchColumn();

        // 2. Daily Sales Orders breakdown (orders placed today in Asia/Manila; excludes cancelled and void)
        $phBounds = DeliveryAttemptService::philippineDayUtcBounds();
        $ordStmt = $this->db->prepare(
            "SELECT 
                COALESCE(SUM(CASE WHEN co.order_status = 'pending' THEN 1 ELSE 0 END), 0) AS pending_count,
                COALESCE(SUM(CASE WHEN co.order_status = 'ready_for_pickup' THEN 1 ELSE 0 END), 0) AS ready_for_pickup_count,
                COALESCE(SUM(CASE WHEN co.order_status = 'out_for_delivery' THEN 1 ELSE 0 END), 0) AS out_for_delivery_count,
                COUNT(*) AS total_daily_orders
             FROM customer_order co
             WHERE co.business_unit_id = ?
               AND co.order_date >= ?
               AND co.order_date < ?
               AND co.order_status NOT IN ('cancelled', 'void')"
        );
        $ordStmt->execute([$unitId, $phBounds['start_utc'], $phBounds['end_utc']]);
        $orderCounts = $ordStmt->fetch(PDO::FETCH_ASSOC) ?: [
            'pending_count' => 0,
            'ready_for_pickup_count' => 0,
            'out_for_delivery_count' => 0,
            'total_daily_orders' => 0,
        ];

        $dailyPendingOrders = (int)$orderCounts['pending_count'];
        $dailyReadyPickupOrders = (int)$orderCounts['ready_for_pickup_count'];
        $dailyOutDeliveryOrders = (int)$orderCounts['out_for_delivery_count'];
        $totalDailyOrders = (int)$orderCounts['total_daily_orders'];

        // 3. Recent Sales (Today's walk-in sales only, paginated server-side, sorted newest first)
        $countStmt = $this->db->prepare(
            "SELECT COUNT(*) FROM sale s WHERE s.business_unit_id = ? AND s.sale_status = 'completed' AND DATE(s.sale_date) = CURDATE()"
        );
        $countStmt->execute([$unitId]);
        $totalSalesCount = (int)$countStmt->fetchColumn();

        $perPage = 5;
        $totalPages = max(1, (int)ceil($totalSalesCount / $perPage));
        $currentPage = max(1, (int)($_GET['page'] ?? 1));
        if ($currentPage > $totalPages) {
            $currentPage = $totalPages;
        }
        $offset = ($currentPage - 1) * $perPage;

        $recStmt = $this->db->prepare(
            "SELECT s.sale_id, s.sale_date, s.total_amount, s.sale_status, s.customer_id,
                    COALESCE(CONCAT(c.first_name, ' ', c.last_name), 'Walk-in Customer') AS customer_name,
                    c.phone AS customer_phone,
                    p.payment_method,
                    CASE WHEN COALESCE(ps.has_refunded, 0) = 1 THEN 'refunded' ELSE p.payment_status END AS payment_status,
                    (SELECT COUNT(*) FROM sale_item si WHERE si.sale_id = s.sale_id) AS item_count
             FROM sale s
             LEFT JOIN customer c ON c.customer_id = s.customer_id
             {$this->paymentSummaryJoinSql('sale_id', 's')}
             WHERE s.business_unit_id = ? AND s.sale_status = 'completed' AND DATE(s.sale_date) = CURDATE()
             ORDER BY s.sale_date DESC, s.sale_id DESC
             LIMIT ? OFFSET ?"
        );
        $recStmt->bindValue(1, $unitId, PDO::PARAM_INT);
        $recStmt->bindValue(2, $perPage, PDO::PARAM_INT);
        $recStmt->bindValue(3, $offset, PDO::PARAM_INT);
        $recStmt->execute();
        $recentSales = $recStmt->fetchAll();

        // Batch hydrate sale_item rows for current page (eliminating N+1)
        $saleIds = array_values(array_unique(array_map(static fn($r) => (int)$r['sale_id'], $recentSales)));
        $itemsBySale = [];
        if ($saleIds !== []) {
            $ph = implode(',', array_fill(0, count($saleIds), '?'));
            $itStmt = $this->db->prepare(
                "SELECT si.sale_id, si.sale_item_id, si.quantity, si.unit_price,
                        p.product_name, p.sku
                 FROM sale_item si
                 JOIN business_product bp ON bp.business_product_id = si.business_product_id
                 JOIN product p ON p.product_id = bp.product_id
                 WHERE si.sale_id IN ({$ph})
                 ORDER BY si.sale_item_id ASC"
            );
            $itStmt->execute($saleIds);
            foreach ($itStmt->fetchAll() as $itRow) {
                $itemsBySale[(int)$itRow['sale_id']][] = $itRow;
            }
        }
        foreach ($recentSales as &$sale) {
            $sale['items'] = $itemsBySale[(int)$sale['sale_id']] ?? [];
        }
        unset($sale);

        $reqPath = parse_url((string)($_SERVER['REQUEST_URI'] ?? '/petstore/receptionist/overview'), PHP_URL_PATH);
        $salesBasePath = is_string($reqPath) && str_starts_with($reqPath, '/petstore/receptionist')
            ? $reqPath
            : '/petstore/receptionist/overview';

        if ($partialTarget === 'receptionist-recent-sales') {
            $this->renderPartialView('receptionist-recent-sales', 'petstore_receptionist/_sales_recent', [
                'recentSales' => $recentSales,
                'totalSalesCount' => $totalSalesCount,
                'currentPage' => $currentPage,
                'totalPages' => $totalPages,
                'perPage' => $perPage,
                'salesBasePath' => $salesBasePath,
            ]);
        }

        // Available Pet Store products for the + New Sale modal
        $prodStmt = $this->db->prepare(
            "SELECT bp.business_product_id, bp.selling_price,
                    p.product_name, p.sku, p.product_category,
                    i.inventory_id, COALESCE(i.on_hand, 0) AS on_hand, COALESCE(i.committed, 0) AS committed,
                    COALESCE(i.in_transit, 0) AS in_transit,
                    (COALESCE(i.on_hand, 0) + COALESCE(i.in_transit, 0) - COALESCE(i.committed, 0)) AS available_stock
             FROM business_product bp
             JOIN product p ON p.product_id = bp.product_id
             LEFT JOIN inventory i ON i.business_product_id = bp.business_product_id
             WHERE bp.business_unit_id = ? AND bp.product_status = 'active'
             ORDER BY p.product_name ASC"
        );
        $prodStmt->execute([$unitId]);
        $availableProducts = $prodStmt->fetchAll();

        $this->render('petstore_receptionist/sales', [
            'title' => 'Overview · Pet Store Receptionist',
            'unitId' => $unitId,
            'unitName' => $unitName,
            'isSuper' => $isSuper,
            'dailyTotalSales' => $dailyTotalSales,
            'dailyPendingOrders' => $dailyPendingOrders,
            'dailyReadyPickupOrders' => $dailyReadyPickupOrders,
            'dailyOutDeliveryOrders' => $dailyOutDeliveryOrders,
            'totalDailyOrders' => $totalDailyOrders,
            'recentSales' => $recentSales,
            'totalSalesCount' => $totalSalesCount,
            'currentPage' => $currentPage,
            'totalPages' => $totalPages,
            'perPage' => $perPage,
            'salesBasePath' => $salesBasePath,
            'availableProducts' => $availableProducts,
        ]);
    }

    /**
     * AJAX Search for Pet Store products:
     * Returns JSON list of active Pet Store products with availability and stock.
     */
    public function searchProducts(): void
    {
        [$uid, $empId, $unitId] = $this->checkPetStoreReceptionist();

        $q = trim((string)($_GET['q'] ?? ''));

        $sql = "SELECT bp.business_product_id, bp.selling_price,
                       p.product_name, p.sku, p.product_category,
                       COALESCE(i.on_hand, 0) AS on_hand, COALESCE(i.committed, 0) AS committed,
                       COALESCE(i.in_transit, 0) AS in_transit,
                       (COALESCE(i.on_hand, 0) + COALESCE(i.in_transit, 0) - COALESCE(i.committed, 0)) AS available_stock
                FROM business_product bp
                JOIN product p ON p.product_id = bp.product_id
                LEFT JOIN inventory i ON i.business_product_id = bp.business_product_id
                WHERE bp.business_unit_id = ? AND bp.product_status = 'active'";
        $params = [$unitId];

        if ($q !== '') {
            $sql .= " AND (p.product_name LIKE ? OR p.product_category LIKE ? OR p.sku LIKE ?)";
            $params[] = "%$q%";
            $params[] = "%$q%";
            $params[] = "%$q%";
        }

        $sql .= " ORDER BY p.product_name ASC LIMIT 25";
        $stmt = $this->db->prepare($sql);
        $stmt->execute($params);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $results = [];
        foreach ($rows as $r) {
            $stock = (int)$r['available_stock'];
            $results[] = [
                'business_product_id' => (int)$r['business_product_id'],
                'product_name' => $r['product_name'],
                'product_category' => $r['product_category'] ?? '',
                'sku' => $r['sku'] ?? '',
                'selling_price' => (float)$r['selling_price'],
                'available_stock' => $stock,
                'in_stock' => $stock > 0,
            ];
        }

        header('Content-Type: application/json; charset=UTF-8');
        echo json_encode(['ok' => true, 'products' => $results]);
        exit;
    }

    /**
     * AJAX Search for registered customers:
     * Returns JSON list of customers formatted as: `Customer Name #CustomerID`
     */
    public function searchCustomers(): void
    {
        $this->checkPetStoreReceptionist();

        $q = trim((string)($_GET['q'] ?? ''));
        if ($q === '') {
            header('Content-Type: application/json; charset=UTF-8');
            echo json_encode(['ok' => true, 'customers' => []]);
            exit;
        }

        $cleanQ = ltrim($q, '#');
        $idNum = ctype_digit($cleanQ) ? (int)$cleanQ : 0;

        $stmt = $this->db->prepare(
            "SELECT c.customer_id, c.first_name, c.last_name, c.phone, ua.email
             FROM customer c
             LEFT JOIN user_account ua ON ua.user_account_id = c.user_account_id
             WHERE c.customer_status = 'active'
               AND (
                 c.first_name LIKE ?
                 OR c.last_name LIKE ?
                 OR CONCAT(c.first_name, ' ', c.last_name) LIKE ?
                 OR ua.email LIKE ?
                 OR c.phone LIKE ?
                 OR c.customer_id = ?
               )
             ORDER BY c.first_name ASC, c.last_name ASC
             LIMIT 10"
        );
        $likeQ = "%$q%";
        $stmt->execute([$likeQ, $likeQ, $likeQ, $likeQ, $likeQ, $idNum]);
        $rows = $stmt->fetchAll();

        $results = [];
        foreach ($rows as $r) {
            $name = trim($r['first_name'] . ' ' . $r['last_name']);
            $cid = (int)$r['customer_id'];
            $results[] = [
                'customer_id' => $cid,
                'customer_name' => $name,
                'label' => "{$name} #{$cid}",
                'email' => $r['email'] ?? '',
                'phone' => $r['phone'] ?? '',
            ];
        }

        header('Content-Type: application/json; charset=UTF-8');
        echo json_encode(['ok' => true, 'customers' => $results]);
        exit;
    }

    /**
     * Confirm and record a New Sale:
     * - Validates customer info (registered customer ID populated ONLY via search suggestion; walk-in customer_id = NULL)
     * - Validates product selection, positive quantities, business-unit ownership, stock availability
     * - Atomic transaction: inserts sale, sale_items, payment, updates inventory, logs inventory_movement
     */
    public function createSale(): void
    {
        [$uid, $empId, $unitId, $unitName, $isSuper] = $this->checkPetStoreReceptionist();
        CSRF::check();
        $this->requireAttendanceForBusinessAction((int)$empId, (int)$unitId);

        $customerType = trim((string)($this->post('customer_type') ?? 'walkin'));
        $rawCustId = trim((string)($this->post('customer_id') ?? ''));
        $customerName = trim((string)($this->post('customer_name') ?? ''));
        $paymentMethod = trim((string)($this->post('payment_method') ?? 'Cash'));
        if (!in_array($paymentMethod, ['Cash', 'Credit Card', 'Debit Card', 'GCash', 'Maya'], true)) {
            $paymentMethod = 'Cash';
        }

        // Customer ID resolution based on customer_type:
        $customerId = null;
        if ($customerType === 'registered') {
            if ($rawCustId === '' || !ctype_digit($rawCustId)) {
                $this->flash('error', 'Please search and select a valid registered customer before confirming the sale.');
                $this->redirect('/petstore/receptionist/overview');
                return;
            }
            $chkCust = $this->db->prepare("SELECT customer_id, first_name, last_name FROM customer WHERE customer_id = ? AND customer_status = 'active' LIMIT 1");
            $chkCust->execute([(int)$rawCustId]);
            $foundCust = $chkCust->fetch(PDO::FETCH_ASSOC);
            if (!$foundCust) {
                $this->flash('error', 'The selected registered customer could not be found or is inactive.');
                $this->redirect('/petstore/receptionist/overview');
                return;
            }
            $customerId = (int)$foundCust['customer_id'];
            $customerName = trim($foundCust['first_name'] . ' ' . $foundCust['last_name']);
        } else {
            // Walk-in customer: Customer ID must remain strictly NULL
            $customerId = null;
            if ($customerName === '') {
                $customerName = 'Walk-in Customer';
            }
            // Do NOT create permanent customer account or pet profile.
        }

        $productIds = $_POST['product_id'] ?? [];
        $quantities = $_POST['quantity'] ?? [];

        if (!is_array($productIds) || !is_array($quantities) || empty($productIds)) {
            $this->flash('error', 'Please add at least one product to the sale.');
            $this->redirect('/petstore/receptionist/overview');
            return;
        }

        $rawLines = [];
        foreach ($productIds as $idx => $rawBpId) {
            $bpId = (int)$rawBpId;
            $qty = isset($quantities[$idx]) ? (int)$quantities[$idx] : 0;

            if ($qty < 0) {
                $this->flash('error', 'Sale product quantities must be greater than zero.');
                $this->redirect('/petstore/receptionist/overview');
                return;
            }
            if ($bpId <= 0 || $qty === 0) {
                continue;
            }

            $rawLines[] = [
                'business_product_id' => $bpId,
                'quantity' => $qty,
            ];
        }

        if (empty($rawLines)) {
            $this->flash('error', 'At least one valid product line with quantity greater than zero is required.');
            $this->redirect('/petstore/receptionist/overview');
            return;
        }

        try {
            $posService = new PosSaleService($this->db);
            $result = $posService->recordSale(
                (int)$unitId,
                (int)$uid,
                (int)$empId,
                $customerId !== null ? (int)$customerId : null,
                (string)$paymentMethod,
                $rawLines
            );

            $saleId = (int)$result['sale_id'];
            $totalAmount = (float)$result['total_amount'];
            $this->flash('success', "Sale #{$saleId} confirmed successfully! Total: ₱" . number_format($totalAmount, 2));
        } catch (RuntimeException $e) {
            $this->flash('error', $e->getMessage());
        } catch (Throwable $e) {
            $this->flash('error', 'Failed to confirm sale: ' . $e->getMessage());
        }

        $this->redirect('/petstore/receptionist/overview');
    }

    // ==========================================
    // 2. ORDERS PAGE & ACTIONS
    // ==========================================

    /**
     * Orders Page:
     * - Exactly three tabs: All Orders, Delivery Orders, Pickup Orders
     * - Sorted newest first
     * - Detailed view for each order
     */
    /**
     * Resolve active unit ID, display name, and base orders URL from the request path so
     * Pet Store (Unit 1), Veterinary Clinic (Unit 2), and Grooming Salon (Unit 3) Receptionists
     * share one strictly unit-isolated order & 3-tier COD remittance workflow.
     *
     * @return array{unit_id:int, unit_name:string, base_url:string, label:string}
     */
    private function resolveOrdersRouteContext(): array
    {
        $path = rtrim((string)parse_url($_SERVER['REQUEST_URI'] ?? '/petstore/receptionist/orders', PHP_URL_PATH), '/');
        if (str_starts_with($path, '/vetclinic/receptionist')) {
            return [
                'unit_id' => Units::vetClinicId(),
                'unit_name' => Units::VET_CLINIC,
                'base_url' => '/vetclinic/receptionist/orders',
                'label' => 'Veterinary Clinic Receptionist',
            ];
        }
        if (str_starts_with($path, '/grooming/receptionist')) {
            return [
                'unit_id' => Units::groomingId(),
                'unit_name' => Units::GROOMING,
                'base_url' => '/grooming/receptionist/orders',
                'label' => 'Grooming Salon Receptionist',
            ];
        }
        return [
            'unit_id' => self::PET_STORE_UNIT_ID,
            'unit_name' => Units::PET_STORE,
            'base_url' => '/petstore/receptionist/orders',
            'label' => 'Pet Store Receptionist',
        ];
    }

    /**
     * Unit-scoped Receptionist authorization guard for Orders & COD Remittance actions across Units 1–3.
     *
     * @return array{0:int, 1:int, 2:int, 3:string, 4:bool, 5:string}
     */
    private function checkUnitReceptionistForOrders(): array
    {
        $ctx = $this->resolveOrdersRouteContext();
        $unitId = $ctx['unit_id'];
        $unitName = $ctx['unit_name'];
        $baseUrl = $ctx['base_url'];

        $uid = Session::get('user_id');
        if (!$uid) {
            $this->redirectUnauthenticated($baseUrl);
        }

        $baseContext = Session::get('base_context', Session::get('employee_id') ? 'employee' : 'customer');
        $activeContext = Session::get('active_context', $baseContext);
        $authMethod = Session::get('auth_method', 'email');

        if ($baseContext !== 'employee' || $activeContext === 'customer' || $authMethod === 'username') {
            $this->forbidden("An email-authenticated {$ctx['label']} session is required.");
        }

        $this->requireInvitationAcceptedForSession(
            (int)$uid,
            'Your employee account must complete invitation activation before accessing receptionist workspaces.'
        );

        if ($this->isSuperAdmin()) {
            $empId = $this->resolveOrProvisionSystemAdminEmployeeId((int)$uid, $unitId);
            return [(int)$uid, $empId, $unitId, $unitName, true, $baseUrl];
        }

        $stmt = $this->db->prepare(
            "SELECT e.employee_id, bu.business_unit_id, bu.business_unit_name
             FROM user_account ua
             JOIN employee e ON e.user_account_id = ua.user_account_id AND e.employee_status = 'active'
             JOIN account_role ar ON ar.user_account_id = ua.user_account_id
             JOIN role r ON r.role_id = ar.role_id AND r.role_name = 'RECEPTIONIST'
             JOIN business_unit bu ON bu.business_unit_id = ar.business_unit_id AND bu.business_unit_status = 'active'
             WHERE ua.user_account_id = ? AND ar.business_unit_id = ? AND ua.account_status = 'active'
             LIMIT 1"
        );
        $stmt->execute([(int)$uid, $unitId]);
        $row = $stmt->fetch();

        if (!$row) {
            $this->forbidden("Access denied: {$ctx['label']} privileges are required.");
        }

        return [(int)$uid, (int)$row['employee_id'], $unitId, $unitName, false, $baseUrl];
    }

    public function orders(): void
    {
        [$uid, $empId, $unitId, $unitName, $isSuper, $baseUrl] = $this->checkUnitReceptionistForOrders();
        $partialTarget = $this->requestedAsyncRegion(['receptionist-orders-results']);
        $viewData = $this->loadOrdersData($uid, $unitId, $unitName, $isSuper, $_GET, $baseUrl);

        $tabCounts = $viewData['tabCounts'] ?? ['all' => 0, 'delivery' => 0, 'pickup' => 0, 'void' => 0];
        $tracker = $viewData['unitTracker'] ?? [];
        $asyncStats = [
            'tab_count_all' => '(' . (int)($tabCounts['all'] ?? 0) . ')',
            'tab_count_delivery' => '(' . (int)($tabCounts['delivery'] ?? 0) . ')',
            'tab_count_pickup' => '(' . (int)($tabCounts['pickup'] ?? 0) . ')',
            'tab_count_void' => '(' . (int)($tabCounts['void'] ?? 0) . ')',
            'rec_tracker_delivered' => '₱' . number_format((float)($tracker['total_delivered_today'] ?? 0), 2),
            'rec_tracker_delivered_cnt' => (int)($tracker['total_count_today'] ?? 0) . ' order(s)',
            'rec_tracker_waiting' => '₱' . number_format((float)($tracker['waiting_handover_total'] ?? 0), 2),
            'rec_tracker_waiting_cnt' => (int)($tracker['waiting_handover_count'] ?? 0) . ' order(s)',
            'rec_tracker_pending' => '₱' . number_format((float)($tracker['pending_remittance_total'] ?? 0), 2),
            'rec_tracker_pending_cnt' => (int)($tracker['pending_remittance_count'] ?? 0) . ' order(s)',
            'rec_tracker_received' => '₱' . number_format((float)($tracker['received_total'] ?? 0), 2),
            'rec_tracker_received_cnt' => (int)($tracker['received_count'] ?? 0) . ' order(s)',
        ];

        if ($partialTarget === 'receptionist-orders-results') {
            $this->renderPartialView(
                'receptionist-orders-results',
                'petstore_receptionist/_orders_results',
                $viewData,
                200,
                $asyncStats
            );
        }

        $this->render('petstore_receptionist/orders', $viewData);
    }

    /**
     * Load Receptionist Orders dataset for Units 1–3 with DP-gated 3-tier COD remittance filters & tracker.
     *
     * @param array<string, mixed> $querySource
     * @return array<string, mixed>
     */
    private function loadOrdersData(int $uid, int $unitId, string $unitName, bool $isSuper, array $querySource, string $ordersBaseUrl = '/petstore/receptionist/orders'): array
    {
        $tab = strtolower(trim((string)($querySource['tab'] ?? 'all')));
        if (!in_array($tab, ['all', 'delivery', 'pickup', 'void'], true)) {
            $tab = 'all';
        }

        $q = trim((string)($querySource['q'] ?? ''));
        $statusFilter = strtolower(trim((string)($querySource['status'] ?? 'all')));
        $allowedStatuses = ['all', 'pending', 'confirmed', 'ready_for_pickup', 'out_for_delivery', 'delivery_failed', 'completed', 'cancelled', 'void'];
        if (!in_array($statusFilter, $allowedStatuses, true)) {
            $statusFilter = 'all';
        }

        $remitFilter = strtolower(trim((string)($querySource['remit_stage'] ?? 'all')));
        if (!in_array($remitFilter, ['all', 'waiting_handover', 'pending_remittance', 'received'], true)) {
            $remitFilter = 'all';
        }
        $riderFilter = isset($querySource['rider_id']) && ctype_digit((string)$querySource['rider_id'])
            ? (int)$querySource['rider_id']
            : 0;

        $viewOrderId = isset($querySource['view']) && ctype_digit((string)$querySource['view']) ? (int)$querySource['view'] : null;

        // Use Asia/Manila calendar-day bounds (converted to UTC DATETIME) instead of UTC CURDATE().
        $phBounds = DeliveryAttemptService::philippineDayUtcBounds();
        $todayPh = $phBounds['today'];
        $attemptService = new DeliveryAttemptService($this->db);
        $codRemitService = new CodRemittanceService($this->db);
        $unitTracker = $codRemitService->getUnitDailyTracker($unitId);
        $codRiders = $codRemitService->listUnitCodRiders($unitId);

        $sql = "SELECT co.*, CONCAT(c.first_name, ' ', c.last_name) AS customer_name,
                       c.phone AS customer_phone, ua.email AS customer_email,
                       p.payment_id, p.payment_method, p.collection_channel, p.collected_at,
                       CASE WHEN COALESCE(ps.has_refunded, 0) = 1 THEN 'refunded' ELSE p.payment_status END AS payment_status,
                       CONCAT(deliv_emp.first_name, ' ', deliv_emp.last_name) AS delivery_employee_name
                FROM customer_order co
                JOIN customer c ON c.customer_id = co.customer_id
                LEFT JOIN user_account ua ON ua.user_account_id = c.user_account_id
                {$this->paymentSummaryJoinSql('order_id', 'co')}
                LEFT JOIN employee deliv_emp ON deliv_emp.employee_id = co.delivery_employee_id
                WHERE co.business_unit_id = ?";

        if ($tab === 'void' || $statusFilter === 'void') {
            $sql .= " AND co.order_status = 'void' AND co.void_removed_at IS NULL";
            $params = [$unitId];
            if ($tab === 'delivery') {
                $sql .= " AND co.fulfillment_method = 'delivery'";
            } elseif ($tab === 'pickup') {
                $sql .= " AND co.fulfillment_method = 'pickup'";
            }
        } else {
            $sql .= " AND co.order_status <> 'void'";
            $params = [$unitId];

            if ($tab === 'delivery') {
                $sql .= " AND co.fulfillment_method = 'delivery'";
            } elseif ($tab === 'pickup') {
                $sql .= " AND co.fulfillment_method = 'pickup'";
            }

            if ($statusFilter !== 'all') {
                $sql .= " AND co.order_status = ?";
                $params[] = $statusFilter;
            }
        }

        if ($remitFilter === 'waiting_handover') {
            $sql .= " AND co.fulfillment_method = 'delivery' AND co.order_status = 'completed' AND co.cod_remittance_stage = 'AWAITING_RECEPTIONIST'";
        } elseif ($remitFilter === 'pending_remittance') {
            $sql .= " AND co.fulfillment_method = 'delivery' AND co.order_status = 'completed' AND co.cod_remittance_stage = 'AWAITING_BM'";
        } elseif ($remitFilter === 'received') {
            $sql .= " AND co.fulfillment_method = 'delivery' AND co.order_status = 'completed' AND co.cod_remittance_stage = 'RECEIVED_BY_BM'";
        }

        if ($riderFilter > 0) {
            $sql .= " AND co.delivery_employee_id = ?";
            $params[] = $riderFilter;
        }

        if ($q !== '') {
            $cleanQ = ltrim($q, '#');
            if (str_starts_with(strtoupper($cleanQ), 'ORD-')) {
                $cleanQ = substr($cleanQ, 4);
            }
            $isNum = ctype_digit($cleanQ);
            $sql .= " AND (co.order_id = ? OR c.first_name LIKE ? OR c.last_name LIKE ? OR CONCAT(c.first_name, ' ', c.last_name) LIKE ? OR ua.email LIKE ? OR c.phone LIKE ?)";
            $params[] = $isNum ? (int)$cleanQ : 0;
            $params[] = "%$q%";
            $params[] = "%$q%";
            $params[] = "%$q%";
            $params[] = "%$q%";
            $params[] = "%$q%";
        }

        if ($tab === 'all') {
            $sql .= " ORDER BY CASE co.order_status
                        WHEN 'pending' THEN 1
                        WHEN 'ready_for_pickup' THEN 2
                        WHEN 'out_for_delivery' THEN 2
                        WHEN 'confirmed' THEN 3
                        WHEN 'processing' THEN 3
                        WHEN 'delivery_failed' THEN 3
                        WHEN 'completed' THEN 4
                        WHEN 'cancelled' THEN 4
                        ELSE 5
                      END ASC, co.order_date DESC, co.order_id DESC";
        } else {
            $sql .= " ORDER BY co.order_date DESC, co.order_id DESC";
        }
        $stmt = $this->db->prepare($sql);
        $stmt->execute($params);
        $orders = $stmt->fetchAll();

        $countParams = [];
        if ($statusFilter === 'void') {
            $nonVoidCond = "co.order_status = 'void' AND co.void_removed_at IS NULL";
        } elseif ($statusFilter !== 'all') {
            $nonVoidCond = "co.order_status <> 'void' AND co.order_status = ?";
            $countParams[] = $statusFilter;
            $countParams[] = $statusFilter;
            $countParams[] = $statusFilter;
        } else {
            $nonVoidCond = "co.order_status <> 'void'";
        }
        $countSql = "SELECT
                        COALESCE(SUM(CASE WHEN {$nonVoidCond} THEN 1 ELSE 0 END), 0) AS cnt_all,
                        COALESCE(SUM(CASE WHEN {$nonVoidCond} AND co.fulfillment_method = 'delivery' THEN 1 ELSE 0 END), 0) AS cnt_delivery,
                        COALESCE(SUM(CASE WHEN {$nonVoidCond} AND co.fulfillment_method = 'pickup' THEN 1 ELSE 0 END), 0) AS cnt_pickup,
                        COALESCE(SUM(CASE WHEN co.order_status = 'void' AND co.void_removed_at IS NULL THEN 1 ELSE 0 END), 0) AS cnt_void
                     FROM customer_order co
                     JOIN customer c ON c.customer_id = co.customer_id
                     LEFT JOIN user_account ua ON ua.user_account_id = c.user_account_id
                     WHERE co.business_unit_id = ?";
        $countParams[] = $unitId;
        if ($q !== '') {
            $cleanQ = ltrim($q, '#');
            if (str_starts_with(strtoupper($cleanQ), 'ORD-')) {
                $cleanQ = substr($cleanQ, 4);
            }
            $isNum = ctype_digit($cleanQ);
            $countSql .= " AND (co.order_id = ? OR c.first_name LIKE ? OR c.last_name LIKE ? OR CONCAT(c.first_name, ' ', c.last_name) LIKE ? OR ua.email LIKE ? OR c.phone LIKE ?)";
            $countParams[] = $isNum ? (int)$cleanQ : 0;
            $countParams[] = "%$q%";
            $countParams[] = "%$q%";
            $countParams[] = "%$q%";
            $countParams[] = "%$q%";
            $countParams[] = "%$q%";
        }
        $cntStmt = $this->db->prepare($countSql);
        $cntStmt->execute($countParams);
        $cntRow = $cntStmt->fetch() ?: [];
        $tabCounts = [
            'all' => (int)($cntRow['cnt_all'] ?? 0),
            'delivery' => (int)($cntRow['cnt_delivery'] ?? 0),
            'pickup' => (int)($cntRow['cnt_pickup'] ?? 0),
            'void' => (int)($cntRow['cnt_void'] ?? 0),
        ];

        $totalOrdersCount = count($orders);
        $perPage = 8;
        $totalPages = max(1, (int)ceil($totalOrdersCount / $perPage));
        $currentPage = max(1, (int)($querySource['page'] ?? 1));
        if ($currentPage > $totalPages) {
            $currentPage = $totalPages;
        }
        $orders = array_slice($orders, ($currentPage - 1) * $perPage, $perPage);

        $deliveryOrderIds = [];
        foreach ($orders as $row) {
            if (($row['fulfillment_method'] ?? '') === 'delivery') {
                $deliveryOrderIds[] = (int)$row['order_id'];
            }
        }
        $attemptsByOrder = $attemptService->fetchAttemptsByOrderIds($deliveryOrderIds, $unitId);

        // Batch hydrate order_item rows (eliminating N+1)
        $allOrderIds = array_values(array_unique(array_map(static fn($r) => (int)$r['order_id'], $orders)));
        $itemsByOrder = [];
        if ($allOrderIds !== []) {
            $ph = implode(',', array_fill(0, count($allOrderIds), '?'));
            $batchItStmt = $this->db->prepare(
                "SELECT oi.order_id, oi.order_item_id, oi.quantity, oi.unit_price,
                        p.product_name, p.product_category, p.image_url, p.sku
                 FROM order_item oi
                 JOIN business_product bp ON bp.business_product_id = oi.business_product_id
                 JOIN product p ON p.product_id = bp.product_id
                 WHERE oi.order_id IN ({$ph})
                 ORDER BY oi.order_item_id ASC"
            );
            $batchItStmt->execute($allOrderIds);
            foreach ($batchItStmt->fetchAll() as $itRow) {
                $itemsByOrder[(int)$itRow['order_id']][] = $itRow;
            }
        }

        foreach ($orders as &$o) {
            $oid = (int)$o['order_id'];
            $o['items'] = $itemsByOrder[$oid] ?? [];
            $o['recep_remit_meta'] = CodRemittanceService::resolveRoleDisplay($o['cod_remittance_stage'] ?? null, 'receptionist');
            $o['remittable_amount'] = CodRemittanceService::resolveRemittableAmount($o);
            if (($o['fulfillment_method'] ?? '') === 'delivery') {
                $o = array_merge($o, DeliveryAttemptService::summarizeAttemptState($o, $attemptsByOrder[$oid] ?? []));
            }
        }
        unset($o);

        $cancellationService = new OrderCancellationService($this->db);
        $orders = $cancellationService->hydrateOrders($orders, $unitId);

        $selectedOrder = null;
        if ($viewOrderId !== null) {
            foreach ($orders as $o) {
                if ((int)$o['order_id'] === $viewOrderId) {
                    $selectedOrder = $o;
                    break;
                }
            }
            if (!$selectedOrder) {
                // Fetch directly if not in filtered list; strictly exclude voided orders from ordinary receptionist access.
                $sOrd = $this->db->prepare(
                    "SELECT co.*, CONCAT(c.first_name, ' ', c.last_name) AS customer_name,
                            c.phone AS customer_phone, ua.email AS customer_email,
                            p.payment_id, p.payment_method, p.collection_channel, p.collected_at,
                            CASE WHEN COALESCE(ps.has_refunded, 0) = 1 THEN 'refunded' ELSE p.payment_status END AS payment_status,
                            CONCAT(deliv_emp.first_name, ' ', deliv_emp.last_name) AS delivery_employee_name
                     FROM customer_order co
                     JOIN customer c ON c.customer_id = co.customer_id
                     LEFT JOIN user_account ua ON ua.user_account_id = c.user_account_id
                     {$this->paymentSummaryJoinSql('order_id', 'co')}
                     LEFT JOIN employee deliv_emp ON deliv_emp.employee_id = co.delivery_employee_id
                     WHERE co.order_id = ? AND co.business_unit_id = ? AND co.order_status <> 'void'
                     LIMIT 1"
                );
                $sOrd->execute([$viewOrderId, $unitId]);
                $selectedOrder = $sOrd->fetch() ?: null;
                if ($selectedOrder) {
                    $itStmt = $this->db->prepare(
                        "SELECT oi.order_item_id, oi.quantity, oi.unit_price,
                                p.product_name, p.product_category, p.image_url, p.sku
                         FROM order_item oi
                         JOIN business_product bp ON bp.business_product_id = oi.business_product_id
                         JOIN product p ON p.product_id = bp.product_id
                         WHERE oi.order_id = ?
                         ORDER BY oi.order_item_id ASC"
                    );
                    $itStmt->execute([$viewOrderId]);
                    $selectedOrder['items'] = $itStmt->fetchAll();
                    if (($selectedOrder['fulfillment_method'] ?? '') === 'delivery') {
                        $selAttMap = $attemptService->fetchAttemptsByOrderIds([$viewOrderId], $unitId);
                        $selectedOrder = array_merge(
                            $selectedOrder,
                            DeliveryAttemptService::summarizeAttemptState($selectedOrder, $selAttMap[$viewOrderId] ?? [])
                        );
                    }
                    $hydratedSelected = $cancellationService->hydrateOrders([$selectedOrder], $unitId);
                    $selectedOrder = $hydratedSelected[0] ?? $selectedOrder;
                }
            }
        }

        // Authorized Pet Store Business Managers and System Administrators may view and remove
        // unremoved voided delivery orders. Ordinary receptionists never receive voided orders.
        $canRemoveVoidedOrders = $isSuper || $attemptService->userHasBusinessManagerRole($uid, $unitId);
        $canViewVoidedOrders = $canRemoveVoidedOrders;
        $voidedOrders = [];
        if ($canViewVoidedOrders) {
            $voidStmt = $this->db->prepare(
                "SELECT co.*, CONCAT(c.first_name, ' ', c.last_name) AS customer_name,
                        c.phone AS customer_phone, ua.email AS customer_email,
                        p.payment_method,
                        CASE WHEN COALESCE(ps.has_refunded, 0) = 1 THEN 'refunded' ELSE p.payment_status END AS payment_status,
                        CONCAT(deliv_emp.first_name, ' ', deliv_emp.last_name) AS delivery_employee_name,
                        CONCAT(void_emp.first_name, ' ', void_emp.last_name) AS voided_by_name
                 FROM customer_order co
                 JOIN customer c ON c.customer_id = co.customer_id
                 LEFT JOIN user_account ua ON ua.user_account_id = c.user_account_id
                 {$this->paymentSummaryJoinSql('order_id', 'co')}
                 LEFT JOIN employee deliv_emp ON deliv_emp.employee_id = co.delivery_employee_id
                 LEFT JOIN employee void_emp ON void_emp.employee_id = co.voided_by_employee_id
                 WHERE co.business_unit_id = ?
                   AND co.fulfillment_method = 'delivery'
                   AND co.order_status = 'void'
                   AND co.void_removed_at IS NULL
                 ORDER BY co.voided_at DESC, co.order_id DESC"
            );
            $voidStmt->execute([$unitId]);
            $voidedOrders = $voidStmt->fetchAll() ?: [];
            if ($voidedOrders) {
                $voidAttMap = $attemptService->fetchAttemptsByOrderIds(array_column($voidedOrders, 'order_id'), $unitId);
                foreach ($voidedOrders as &$vo) {
                    $vid = (int)$vo['order_id'];
                    $vo = array_merge($vo, DeliveryAttemptService::summarizeAttemptState($vo, $voidAttMap[$vid] ?? []));
                }
                unset($vo);
            }
        }

        return [
            'title' => "Orders · {$unitName} Receptionist",
            'unitId' => $unitId,
            'unitName' => $unitName,
            'ordersBaseUrl' => $ordersBaseUrl,
            'isSuper' => $isSuper,
            'orders' => $orders,
            'totalOrdersCount' => $totalOrdersCount,
            'tabCounts' => $tabCounts,
            'unitTracker' => $unitTracker,
            'codRiders' => $codRiders,
            'remitFilter' => $remitFilter,
            'riderFilter' => $riderFilter,
            'currentPage' => $currentPage,
            'totalPages' => $totalPages,
            'perPage' => $perPage,
            'activeTab' => $tab,
            'statusFilter' => $statusFilter,
            'searchQuery' => $q,
            'selectedOrder' => $selectedOrder,
            'todayDate' => $todayPh,
            'canViewVoidedOrders' => $canViewVoidedOrders,
            'canRemoveVoidedOrders' => $canRemoveVoidedOrders,
            'canManageVoidedOrders' => $canRemoveVoidedOrders,
            'voidedOrders' => $voidedOrders,
        ];
    }

    private function respondOrdersMutationSuccess(string $message, string $fallbackRedirect): void
    {
        if ($this->isAsyncJsonRequest()) {
            [$uid, , $unitId, $unitName, $isSuper, $baseUrl] = $this->checkUnitReceptionistForOrders();
            $queryParams = AsyncContext::currentQueryParams($baseUrl);
            unset($queryParams['view']);
            $viewData = $this->loadOrdersData($uid, $unitId, $unitName, $isSuper, $queryParams, $baseUrl);
            $tabCounts = $viewData['tabCounts'] ?? ['all' => 0, 'delivery' => 0, 'pickup' => 0, 'void' => 0];
            $tracker = $viewData['unitTracker'] ?? [];
            $regionHtml = $this->renderPartialToString('petstore_receptionist/_orders_results', $viewData);
            $this->respondJsonPayload([
                'ok' => true,
                'message' => $message,
                'toast_type' => 'success',
                'region_html' => $regionHtml,
                'stats' => [
                    'tab_count_all' => '(' . (int)($tabCounts['all'] ?? 0) . ')',
                    'tab_count_delivery' => '(' . (int)($tabCounts['delivery'] ?? 0) . ')',
                    'tab_count_pickup' => '(' . (int)($tabCounts['pickup'] ?? 0) . ')',
                    'tab_count_void' => '(' . (int)($tabCounts['void'] ?? 0) . ')',
                    'rec_tracker_delivered' => '₱' . number_format((float)($tracker['total_delivered_today'] ?? 0), 2),
                    'rec_tracker_delivered_cnt' => (int)($tracker['total_count_today'] ?? 0) . ' order(s)',
                    'rec_tracker_waiting' => '₱' . number_format((float)($tracker['waiting_handover_total'] ?? 0), 2),
                    'rec_tracker_waiting_cnt' => (int)($tracker['waiting_handover_count'] ?? 0) . ' order(s)',
                    'rec_tracker_pending' => '₱' . number_format((float)($tracker['pending_remittance_total'] ?? 0), 2),
                    'rec_tracker_pending_cnt' => (int)($tracker['pending_remittance_count'] ?? 0) . ' order(s)',
                    'rec_tracker_received' => '₱' . number_format((float)($tracker['received_total'] ?? 0), 2),
                    'rec_tracker_received_cnt' => (int)($tracker['received_count'] ?? 0) . ' order(s)',
                ],
            ], 200);
        }
        $this->flash('success', $message);
        $this->redirect($fallbackRedirect);
    }

    /**
     * Stage 2: Receptionist single-order COD remittance confirmation (AWAITING_RECEPTIONIST -> AWAITING_BM).
     */
    public function confirmRemittance(int $orderId): void
    {
        [$uid, $empId, $unitId, , $isSuper, $baseUrl] = $this->checkUnitReceptionistForOrders();
        CSRF::check();
        if (!$isSuper) {
            $this->requireAttendanceForBusinessAction((int)$empId, (int)$unitId);
        }

        $this->runOrderTransitionAction(function () use ($orderId, $unitId, $uid, $empId): string {
            $svc = new CodRemittanceService($this->db);
            $res = $svc->confirmReceptionistHandover([$orderId], $unitId, $uid, $empId);
            return sprintf(
                'Confirmed COD remittance handover of ₱%s for Order #ORD-%d (now Pending Remittance for Business Manager).',
                number_format((float)$res['total_amount'], 2),
                $orderId
            );
        }, 'delivery', $orderId);
    }

    /**
     * Stage 2: Receptionist Bulk Confirm Remittance (strictly DP-confirmed AWAITING_RECEPTIONIST orders).
     */
    public function bulkConfirmRemittance(): void
    {
        [$uid, $empId, $unitId, , $isSuper, $baseUrl] = $this->checkUnitReceptionistForOrders();
        CSRF::check();
        if (!$isSuper) {
            $this->requireAttendanceForBusinessAction((int)$empId, (int)$unitId);
        }

        $orderIds = $_POST['order_ids'] ?? [];
        if (!is_array($orderIds)) {
            $orderIds = [];
        }

        try {
            $svc = new CodRemittanceService($this->db);
            $res = $svc->confirmReceptionistHandover($orderIds, $unitId, $uid, $empId);
            $cnt = (int)$res['confirmed_count'];
            $amt = number_format((float)$res['total_amount'], 2);
            $this->respondOrdersMutationSuccess(
                "Bulk confirmed COD remittance for {$cnt} order(s) totaling ₱{$amt}. Orders are now Pending Remittance for Business Manager.",
                $baseUrl . '?remit_stage=pending_remittance'
            );
        } catch (RuntimeException $e) {
            $code = $e->getCode();
            if ($code === CodRemittanceService::ERR_NOT_FOUND) {
                $this->notFound();
            }
            if ($code === CodRemittanceService::ERR_FORBIDDEN) {
                $this->forbidden($e->getMessage());
            }
            $httpStatus = $code === CodRemittanceService::ERR_CONFLICT ? 409 : 422;
            if ($this->isAsyncJsonRequest()) {
                $this->respondJsonPayload([
                    'ok' => false,
                    'code' => $httpStatus === 409 ? 'conflict' : 'validation_error',
                    'error' => $e->getMessage(),
                ], $httpStatus);
            }
            $this->flash('error', $e->getMessage());
            $this->redirect($baseUrl);
        }
    }

    /**
     * JSON / Modal endpoint to view an order's details.
     */
    public function showOrder(int $orderId): void
    {
        [$uid, , $unitId, , , $baseUrl] = $this->checkUnitReceptionistForOrders();

        $stmt = $this->db->prepare(
            "SELECT co.*, CONCAT(c.first_name, ' ', c.last_name) AS customer_name,
                    c.phone AS customer_phone, ua.email AS customer_email,
                    p.payment_id, p.payment_method, p.collection_channel, p.collected_at,
                    CASE WHEN COALESCE(ps.has_refunded, 0) = 1 THEN 'refunded' ELSE p.payment_status END AS payment_status,
                    CONCAT(deliv_emp.first_name, ' ', deliv_emp.last_name) AS delivery_employee_name
             FROM customer_order co
             JOIN customer c ON c.customer_id = co.customer_id
             LEFT JOIN user_account ua ON ua.user_account_id = c.user_account_id
             {$this->paymentSummaryJoinSql('order_id', 'co')}
             LEFT JOIN employee deliv_emp ON deliv_emp.employee_id = co.delivery_employee_id
             WHERE co.order_id = ? AND co.business_unit_id = ? AND co.order_status <> 'void'
             LIMIT 1"
        );
        $stmt->execute([$orderId, $unitId]);
        $order = $stmt->fetch();

        if (!$order) {
            if ($this->wantsJson()) {
                http_response_code(404);
                header('Content-Type: application/json; charset=UTF-8');
                echo json_encode(['ok' => false, 'error' => 'Order not found']);
                exit;
            }
            $this->notFound();
        }

        $itStmt = $this->db->prepare(
            "SELECT oi.order_item_id, oi.quantity, oi.unit_price,
                    p.product_name, p.product_category, p.image_url, p.sku
             FROM order_item oi
             JOIN business_product bp ON bp.business_product_id = oi.business_product_id
             JOIN product p ON p.product_id = bp.product_id
             WHERE oi.order_id = ?
             ORDER BY oi.order_item_id ASC"
        );
        $itStmt->execute([$orderId]);
        $order['items'] = $itStmt->fetchAll();
        if (($order['fulfillment_method'] ?? '') === 'delivery') {
            $attemptService = new DeliveryAttemptService($this->db);
            $attMap = $attemptService->fetchAttemptsByOrderIds([$orderId], $unitId);
            $order = array_merge($order, DeliveryAttemptService::summarizeAttemptState($order, $attMap[$orderId] ?? []));
        }
        $hydratedOrder = (new OrderCancellationService($this->db))->hydrateOrders([$order], $unitId);
        $order = $hydratedOrder[0] ?? $order;

        if ($this->wantsJson()) {
            header('Content-Type: application/json; charset=UTF-8');
            echo json_encode(['ok' => true, 'order' => $order]);
            exit;
        }

        $tab = $order['fulfillment_method'] === 'delivery' ? 'delivery' : 'pickup';
        $this->redirect("{$baseUrl}?tab={$tab}&view={$orderId}");
    }

    public function updatePickupStatus(int $orderId): void
    {
        [$uid, $empId, $unitId, , $isSuper] = $this->checkUnitReceptionistForOrders();
        CSRF::check();
        $this->requireAttendanceForBusinessAction((int)$empId, (int)$unitId);

        $targetStatus = strtolower(trim((string)($_POST['status'] ?? '')));

        if (in_array($targetStatus, ['confirmed', 'ready_for_pickup', 'completed'], true)) {
            $confirmCodCollected = $targetStatus === 'completed' && !empty($_POST['confirm_cod_collected']);
            $this->runOrderTransitionAction(function () use ($orderId, $unitId, $uid, $empId, $isSuper, $targetStatus, $confirmCodCollected): string {
                $service = new OrderReservationService($this->db);
                if ($targetStatus === 'confirmed') {
                    $result = $service->confirmPickupOrderAndReserve($orderId, $unitId, $uid);
                    return "Order #{$orderId} status updated to Ready ({$result['total_reserved_quantity']} unit(s) reserved).";
                }
                if ($targetStatus === 'ready_for_pickup') {
                    $service->markPickupOrderReady($orderId, $unitId, $uid);
                    return "Order #{$orderId} status updated to Awaiting Customer.";
                }

                $onCompleted = null;
                if ($confirmCodCollected) {
                    $staffEmpId = $this->resolveCollectorEmployeeId($uid, $empId, $isSuper);
                    $paymentService = new OrderPaymentService($this->db);
                    $onCompleted = static function () use ($paymentService, $orderId, $unitId, $staffEmpId, $uid): void {
                        $paymentService->collectPickupCodInTransaction($orderId, $unitId, $staffEmpId, $uid);
                    };
                }
                $result = $service->fulfillPickupOrder($orderId, $unitId, $uid, null, $onCompleted);
                $suffix = ($confirmCodCollected && empty($result['partial'])) ? ' COD payment confirmed as collected.' : '';
                return "Order #{$orderId} status updated to Completed ({$result['fulfilled_quantity']} unit(s) handed over).{$suffix}";
            }, 'pickup', $orderId);
            return;
        }

        $this->rejectUnsupportedOrderTransition(
            $orderId,
            $unitId,
            'pickup',
            $targetStatus,
            'pickup',
            'Only pickup orders may be updated by the receptionist. Delivery workflows belong to delivery personnel.',
            'Pending → Confirmed → Ready for Pickup → Completed'
        );
    }

    /**
     * Confirm COD cash collection on a completed in-store pickup order.
     */
    public function collectPickupCod(int $orderId): void
    {
        [$uid, $empId, $unitId, , $isSuper] = $this->checkUnitReceptionistForOrders();
        CSRF::check();
        $this->requireAttendanceForBusinessAction((int)$empId, (int)$unitId);

        $this->runOrderTransitionAction(function () use ($orderId, $unitId, $uid, $empId, $isSuper): string {
            $staffEmpId = $this->resolveCollectorEmployeeId($uid, $empId, $isSuper);
            $paymentService = new OrderPaymentService($this->db);
            $result = $paymentService->confirmPickupCodCollection($orderId, $unitId, $staffEmpId, $uid);
            return "Confirmed in-store pickup COD collection (₱" . number_format((float)$result['amount'], 2) . ") for Order #{$orderId}.";
        }, 'pickup', $orderId);
    }

    private function resolveCollectorEmployeeId(int $uid, int $empId, bool $isSuper): int
    {
        if (!$isSuper) {
            return $empId;
        }
        $stmt = $this->db->prepare("SELECT employee_id FROM employee WHERE user_account_id = ? AND employee_status = 'active' LIMIT 1");
        $stmt->execute([$uid]);
        $realEmpId = (int)($stmt->fetchColumn() ?: 0);
        if ($realEmpId <= 0) {
            throw new RuntimeException(
                'An active staff employee record is required to record payment collection.',
                OrderPaymentService::ERR_FORBIDDEN
            );
        }
        return $realEmpId;
    }

    /**
     * Delivery Order store-side status transitions:
     * Pending -> Confirmed (reserves FEFO stock) -> Processing (store preparation verified)
     * Strictly restricted to delivery orders.
     */
    public function updateDeliveryStatus(int $orderId): void
    {
        [$uid, $empId, $unitId] = $this->checkUnitReceptionistForOrders();
        CSRF::check();
        $this->requireAttendanceForBusinessAction((int)$empId, (int)$unitId);

        $targetStatus = strtolower(trim((string)($_POST['status'] ?? '')));

        if (in_array($targetStatus, ['confirmed', 'out_for_delivery', 'processing'], true)) {
            $this->runOrderTransitionAction(function () use ($orderId, $unitId, $uid, $targetStatus): string {
                $service = new OrderReservationService($this->db);
                if ($targetStatus === 'confirmed') {
                    $result = $service->confirmDeliveryOrderAndReserve($orderId, $unitId, $uid);
                    return "Delivery order #{$orderId} status updated to Ready ({$result['total_reserved_quantity']} unit(s) reserved).";
                }
                if ($targetStatus === 'out_for_delivery') {
                    $service->markDeliveryOrderOutForDelivery($orderId, $unitId, $uid);
                    return "Delivery order #{$orderId} marked as Out for Delivery.";
                }
                $service->markDeliveryOrderProcessing($orderId, $unitId, $uid);
                return "Delivery order #{$orderId} marked as Processing and ready for Delivery Personnel dispatch.";
            }, 'delivery', $orderId);
            return;
        }

        $this->rejectUnsupportedOrderTransition(
            $orderId,
            $unitId,
            'delivery',
            $targetStatus,
            'delivery',
            'Only delivery orders may use delivery confirmation and dispatch actions.',
            'Pending → Confirmed → Out for Delivery'
        );
    }

    /**
     * Execute a reservation-backed order status transition with uniform 404/403/flash handling.
     */
    private function runOrderTransitionAction(callable $action, string $tab, int $orderId): void
    {
        $baseUrl = $this->resolveOrdersRouteContext()['base_url'];
        try {
            $successMessage = (string)$action();
            $this->respondOrdersMutationSuccess($successMessage, "{$baseUrl}?tab={$tab}&view=" . $orderId);
        } catch (RuntimeException $e) {
            $code = $e->getCode();
            if ($code === OrderReservationService::ERR_NOT_FOUND) {
                $this->notFound();
            }
            if ($code === OrderReservationService::ERR_FORBIDDEN) {
                $this->forbidden($e->getMessage());
            }
            if ($this->isAsyncJsonRequest()) {
                $httpStatus = $code === OrderReservationService::ERR_CONFLICT ? 409 : 422;
                $errorCode = $httpStatus === 409 ? 'conflict' : 'validation_error';
                $this->respondJsonPayload([
                    'ok' => false,
                    'code' => $errorCode,
                    'error' => $e->getMessage(),
                ], $httpStatus);
            }
            $this->flash('error', $e->getMessage());
            $this->redirect("{$baseUrl}?tab={$tab}&view=" . $orderId);
        }
    }

    /**
     * Enforce existence, unit scope, and fulfillment method when an unsupported target status is posted.
     */
    private function rejectUnsupportedOrderTransition(
        int $orderId,
        int $unitId,
        string $expectedMethod,
        string $targetStatus,
        string $redirectTab,
        string $forbiddenMessage,
        string $flowDescription
    ): void {
        $stmt = $this->db->prepare("SELECT fulfillment_method, order_status FROM customer_order WHERE order_id = ? AND business_unit_id = ?");
        $stmt->execute([$orderId, $unitId]);
        $order = $stmt->fetch();

        if (!$order) {
            $this->notFound();
        }

        if ($order['fulfillment_method'] !== $expectedMethod) {
            $this->forbidden($forbiddenMessage);
        }

        $currentStatus = (string)$order['order_status'];
        $errMsg = "Invalid transition for {$expectedMethod} order from '{$currentStatus}' to '{$targetStatus}'. Permitted flow: {$flowDescription}.";
        if ($this->isAsyncJsonRequest()) {
            $this->respondJsonPayload([
                'ok' => false,
                'code' => 'validation_error',
                'error' => $errMsg,
            ], 422);
        }
        $baseUrl = $this->resolveOrdersRouteContext()['base_url'];
        $this->flash('error', $errMsg);
        $this->redirect("{$baseUrl}?tab={$redirectTab}&view=" . $orderId);
    }

    public function rescheduleDelivery(int $orderId): void
    {
        [$uid, $empId, $unitId, , , $baseUrl] = $this->checkUnitReceptionistForOrders();
        CSRF::check();
        $this->requireAttendanceForBusinessAction((int)$empId, (int)$unitId);

        $rescheduledDateStr = trim((string)($_POST['rescheduled_date'] ?? ''));

        try {
            $attemptService = new DeliveryAttemptService($this->db);
            $result = $attemptService->rescheduleFailedDelivery(
                $orderId,
                $unitId,
                $uid,
                $empId > 0 ? $empId : null,
                $rescheduledDateStr
            );

            $targetDate = DateTimeImmutable::createFromFormat(
                '!Y-m-d',
                $result['rescheduled_date'],
                new DateTimeZone(DeliveryAttemptService::DELIVERY_TIMEZONE)
            );
            $label = $targetDate ? $targetDate->format('M j, Y') : $result['rescheduled_date'];
            $this->respondOrdersMutationSuccess(
                "Order #ORD-{$orderId} delivery rescheduled to {$label} (Asia/Manila). Order status remains Delivery Failed until re-dispatched by Delivery Personnel.",
                $baseUrl . '?tab=delivery&view=' . $orderId
            );
        } catch (RuntimeException $e) {
            $code = $e->getCode();
            if ($code === DeliveryAttemptService::ERR_NOT_FOUND) {
                $this->notFound();
            }
            if ($code === DeliveryAttemptService::ERR_FORBIDDEN) {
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
            if (stripos($e->getMessage(), 'void') !== false) {
                $this->redirect($baseUrl . '?tab=delivery');
            }
            $this->redirect($baseUrl . '?tab=delivery&view=' . $orderId);
        }
    }

    // ==========================================
    // 3. EMPLOYEES PAGE (READ-ONLY)
    // ==========================================

    /**
     * Employees Page:
     * - Pet Store employees only (business_unit_id = 1)
     * - Read-only personnel roster
     * - No role, position, or status editing controls
     */
    /**
     * Soft-remove a voided Pet Store order from the Receptionist Orders interface
     * without deleting the database order, attempt history, payment, or audit log.
     */
    public function removeVoidedOrder(int $orderId): void
    {
        [$uid, $empId, $unitId] = $this->checkUnitReceptionistForOrders();
        CSRF::check();
        $this->requireAttendanceForBusinessAction((int)$empId, (int)$unitId);

        $this->runOrderTransitionAction(function () use ($orderId, $unitId, $uid, $empId): string {
            $this->db->beginTransaction();
            try {
                $lockStmt = $this->db->prepare(
                    "SELECT order_id, order_status, void_removed_at
                     FROM customer_order
                     WHERE order_id = ? AND business_unit_id = ?
                     LIMIT 1
                     FOR UPDATE"
                );
                $lockStmt->execute([$orderId, $unitId]);
                $order = $lockStmt->fetch(PDO::FETCH_ASSOC);
                if (!$order) {
                    throw new RuntimeException("Order #{$orderId} not found.", OrderReservationService::ERR_NOT_FOUND);
                }
                if ((string)$order['order_status'] !== 'void') {
                    throw new RuntimeException("Only voided orders can be removed from the interface.", OrderReservationService::ERR_CONFLICT);
                }
                if (!empty($order['void_removed_at'])) {
                    throw new RuntimeException("Voided Order #ORD-{$orderId} has already been removed from the interface.", OrderReservationService::ERR_CONFLICT);
                }

                $nowUtc = (new DateTimeImmutable('now', new DateTimeZone('UTC')))->format('Y-m-d H:i:s');
                $upd = $this->db->prepare(
                    "UPDATE customer_order
                     SET void_removed_at = ?, void_removed_by_user_id = ?, void_removed_by_employee_id = ?, updated_at = NOW()
                     WHERE order_id = ? AND business_unit_id = ? AND order_status = 'void' AND void_removed_at IS NULL"
                );
                $upd->execute([$nowUtc, $uid, $empId > 0 ? $empId : null, $orderId, $unitId]);

                Audit::record(
                    $this->db,
                    'petstore_receptionist.order.void_removed',
                    "Removed voided order #ORD-{$orderId} from Receptionist Orders interface (soft-hidden; database records preserved).",
                    $unitId,
                    $uid,
                    $empId > 0 ? $empId : null,
                    'status:void; void_removed_at:null',
                    "status:void; void_removed_at:{$nowUtc}",
                    'customer_order',
                    $orderId
                );

                $this->db->commit();
                return "Voided Order #ORD-{$orderId} has been removed from the interface.";
            } catch (Throwable $e) {
                if ($this->db->inTransaction()) {
                    $this->db->rollBack();
                }
                throw $e;
            }
        }, 'void', $orderId);
    }

    /**
     * Cancel an eligible pre-dispatch UNPAID Pet Store order directly without Business Manager approval.
     * Paid orders are rejected (403) and must be submitted via requestPaidOrderCancellation().
     */
    public function cancelOrder(int $orderId): void
    {
        [$uid, $empId, $unitId] = $this->checkUnitReceptionistForOrders();
        CSRF::check();
        $this->requireAttendanceForBusinessAction((int)$empId, (int)$unitId);

        $reason = trim((string)($_POST['cancellation_reason'] ?? $_POST['reason'] ?? ''));
        $this->runOrderTransitionAction(function () use ($orderId, $unitId, $uid, $empId, $reason): string {
            $svc = new OrderCancellationService($this->db);
            $res = $svc->cancelUnpaidOrderByStaff($orderId, $unitId, $uid, $empId > 0 ? $empId : null, $reason);
            $suffix = $res['withdrawn_courier_employee_id'] !== null
                ? ' Pre-dispatch delivery assignment has been withdrawn.'
                : '';
            return "Order #ORD-{$orderId} has been cancelled.{$suffix}";
        }, 'all', $orderId);
    }

    /**
     * Submit a pre-dispatch cancellation & refund request for a PAID online Pet Store order.
     * Routes to Business Manager approval on /manager/refunds without cancelling/refunding prematurely.
     */
    public function requestPaidOrderCancellation(int $orderId): void
    {
        [$uid, $empId, $unitId] = $this->checkUnitReceptionistForOrders();
        CSRF::check();
        $this->requireAttendanceForBusinessAction((int)$empId, (int)$unitId);

        $reason = trim((string)($_POST['cancellation_reason'] ?? $_POST['reason'] ?? ''));
        $this->runOrderTransitionAction(function () use ($orderId, $unitId, $uid, $empId, $reason): string {
            $svc = new OrderCancellationService($this->db);
            $res = $svc->submitPaidCancellationRefundRequest($orderId, $unitId, $uid, $empId > 0 ? $empId : null, $reason);
            return "Cancellation & refund request {$res['refund_reference']} submitted for Business Manager approval for Order #ORD-{$orderId}.";
        }, 'all', $orderId);
    }

    public function employeeSuggestions(): void
    {
        [, , $unitId] = $this->checkPetStoreReceptionist();
        $q = trim((string)($_GET['q'] ?? ''));

        $this->respondJsonPayload([
            'ok' => true,
            'suggestions' => EmployeeDirectory::suggestByUnit($this->db, $unitId, $q),
        ], 200);
    }

    public function employees(): void
    {
        [$uid, , $unitId, $unitName, $isSuper] = $this->checkPetStoreReceptionist();
        $partialTarget = $this->requestedAsyncRegion(['receptionist-employees-results']);

        $q = trim((string)($_GET['q'] ?? ''));
        $posFilter = trim((string)($_GET['position'] ?? ''));
        $wsFilter = trim((string)($_GET['work_status'] ?? ''));
        $employees = EmployeeDirectory::listByUnit($this->db, $unitId, $q, $posFilter, $wsFilter);

        $viewData = [
            'title' => 'Employees · Pet Store Receptionist',
            'unitId' => $unitId,
            'unitName' => $unitName,
            'isSuper' => $isSuper,
            'employees' => $employees,
            'searchQuery' => $q,
            'positionFilter' => $posFilter,
            'workStatusFilter' => $wsFilter,
        ];

        if ($partialTarget === 'receptionist-employees-results') {
            $this->renderPartialView('receptionist-employees-results', 'petstore_receptionist/_employees_results', $viewData);
        }

        $viewData['positions'] = EmployeeDirectory::distinctPositionsByUnit($this->db, $unitId);

        $this->render('petstore_receptionist/employees', $viewData);
    }

    // ==========================================
    // 4. COD REMITTANCES PAGE
    // ==========================================

    /**
     * Authorize Pet Store Receptionist Remittances viewer:
     * - Permits active Pet Store (unit 1) employee with active RECEPTIONIST role as operational receptionist.
     * - Permits active Global System Administrator operating the interface via Switch Interface:
     *   operational when linked to an active employee record (strict self-receipt rules still apply),
     *   or read-only oversight (`is_receptionist = false`, `emp_id = 0`) if lacking an active employee record.
     *
     * @return array{uid:int, emp_id:int, unit_id:int, unit_name:string, is_receptionist:bool, is_super:bool}
     */
    private function requireReceptionistRemittanceViewer(): array
    {
        $uid = Session::get('user_id');
        if (!$uid) {
            $this->redirectUnauthenticated('/petstore/receptionist/remittances');
        }

        $baseContext = Session::get('base_context', Session::get('employee_id') ? 'employee' : 'customer');
        $activeContext = Session::get('active_context', $baseContext);
        $authMethod = Session::get('auth_method', 'email');

        if ($baseContext !== 'employee' || $activeContext === 'customer' || $authMethod === 'username') {
            $this->forbidden('An email-authenticated Pet Store Receptionist session is required.');
        }

        $this->requireInvitationAcceptedForSession(
            (int)$uid,
            'Your employee account must complete invitation activation before accessing receptionist workspaces.'
        );

        if ($this->isSuperAdmin()) {
            $accStmt = $this->db->prepare(
                "SELECT 1
                 FROM user_account ua
                 JOIN business_unit bu ON bu.business_unit_id = ? AND bu.business_unit_status = 'active'
                 WHERE ua.user_account_id = ? AND ua.account_status = 'active'
                 LIMIT 1"
            );
            $accStmt->execute([self::PET_STORE_UNIT_ID, (int)$uid]);
            if (!$accStmt->fetchColumn()) {
                $this->forbidden('Access denied: active account and business unit are required.');
            }

            $saEmpId = $this->resolveOrProvisionSystemAdminEmployeeId((int)$uid, self::PET_STORE_UNIT_ID);

            return [
                'uid' => (int)$uid,
                'emp_id' => $saEmpId,
                'unit_id' => self::PET_STORE_UNIT_ID,
                'unit_name' => Units::PET_STORE,
                'is_receptionist' => true,
                'is_super' => true,
            ];
        }

        $stmt = $this->db->prepare(
            "SELECT e.employee_id
             FROM user_account ua
             JOIN employee e ON e.user_account_id = ua.user_account_id
                              AND e.employee_status = 'active'
                              AND e.business_unit_id = ?
             JOIN account_role ar ON ar.user_account_id = ua.user_account_id
                                  AND ar.business_unit_id = e.business_unit_id
             JOIN role r ON r.role_id = ar.role_id AND r.role_name = 'RECEPTIONIST'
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
                'unit_name' => Units::PET_STORE,
                'is_receptionist' => true,
                'is_super' => false,
            ];
        }

        $this->forbidden('Access denied: Pet Store Receptionist privileges are required.');
    }

    /**
     * Authorize operational Receptionist receipt acknowledgment mutations.
     * Requires an active employee record (either active Pet Store RECEPTIONIST or active Global System Admin with employee record).
     *
     * @return array{uid:int, emp_id:int, unit_id:int, unit_name:string, is_receptionist:bool, is_super:bool}
     */
    private function requireReceptionistOperator(): array
    {
        $auth = $this->requireReceptionistRemittanceViewer();
        if (!$auth['is_receptionist'] || $auth['emp_id'] <= 0) {
            $this->forbidden('Operational remittance receipt acknowledgment requires an active Pet Store Receptionist employee assignment.');
        }
        return $auth;
    }

    /**
     * Dedicated Pet Store Receptionist COD Remittances page:
     * Displays courier-submitted COD remittance batches and their active per-order allocations
     * (using remittable purchase subtotal excluding delivery fees) for independent receipt acknowledgment.
     */
    /**
     * Legacy /petstore/receptionist/remittances route redirects (302) to unified Orders page.
     */
    public function remittances(): void
    {
        $this->checkUnitReceptionistForOrders();
        $this->redirect('/petstore/receptionist/orders');
    }

    /**
     * @param array{uid:int, emp_id:int, unit_id:int, unit_name:string, is_receptionist:bool, is_super:bool} $auth
     * @param array<string, mixed> $querySource
     * @return array<string, mixed>
     */
    private function loadRemittancesData(array $auth, array $querySource): array
    {
        $unitId = $auth['unit_id'];
        $unitName = $auth['unit_name'];
        $q = trim((string)($querySource['q'] ?? ''));
        $remitTab = strtolower(trim((string)($querySource['tab'] ?? 'all')));
        if (!in_array($remitTab, ['all', 'received', 'not_received'], true)) {
            $remitTab = 'all';
        }

        $paymentService = new OrderPaymentService($this->db);
        $batches = $paymentService->fetchRemittanceBatches($unitId, $q, null);
        $onlineOrderRows = $paymentService->fetchOnlineOrderRemittances($unitId, $q, null);

        $candidateRows = [];
        foreach ($batches as $batch) {
            foreach (($batch['allocations'] ?? []) as $alloc) {
                $candidateRows[] = [
                    'row_type' => 'cod_allocation',
                    'alloc' => $alloc,
                    'courier_name' => (string)($batch['courier_name'] ?? ''),
                    'courier_employee_id' => (int)($batch['courier_employee_id'] ?? 0),
                    'courier_user_account_id' => (int)($batch['courier_user_account_id'] ?? 0),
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

        return [
            'title' => 'Remittances · Pet Store Receptionist',
            'unitId' => $unitId,
            'unitName' => $unitName,
            'isReceptionist' => $auth['is_receptionist'],
            'isSuper' => $auth['is_super'],
            'actorUserId' => $auth['uid'],
            'empId' => $auth['emp_id'],
            'remittanceBatches' => $batches,
            'remittanceRows' => $rows,
            'remitTab' => $remitTab,
            'tabLabels' => $tabLabels,
            'tabCounts' => $tabCounts,
            'cardHeading' => $cardHeadings[$remitTab] ?? 'All Remittances',
            'searchQuery' => $q,
        ];
    }

    /**
     * Acknowledge receipt of an individual COD remittance allocation as an authorized Pet Store Receptionist.
     */
    public function receiveRemittanceAllocation(int $allocationId): void
    {
        CSRF::check();
        $auth = $this->requireReceptionistOperator();
        if (empty($auth['is_super'])) {
            $this->requireAttendanceForBusinessAction((int)$auth['emp_id'], (int)$auth['unit_id']);
        }

        if ($allocationId <= 0) {
            if ($this->isAsyncJsonRequest()) {
                $this->respondJsonPayload([
                    'ok' => false,
                    'code' => 'validation_error',
                    'error' => 'Invalid COD remittance allocation selected.',
                ], 422);
            }
            $this->flash('error', 'Invalid COD remittance allocation selected.');
            $this->redirect('/petstore/receptionist/remittances');
            return;
        }

        try {
            $paymentService = new OrderPaymentService($this->db);
            $result = $paymentService->acknowledgeReceiptAsReceptionist(
                $allocationId,
                $auth['uid'],
                self::PET_STORE_UNIT_ID
            );

            $amtFormatted = number_format((float)$result['allocated_amount'], 2);
            $msg = "Receipt acknowledged for Order #ORD-{$result['order_id']} (₱{$amtFormatted}) in batch {$result['remittance_reference']}.";

            if ($this->isAsyncJsonRequest()) {
                $queryParams = AsyncContext::currentQueryParams('/petstore/receptionist/remittances');
                $viewData = $this->loadRemittancesData($auth, $queryParams);
                $regionHtml = $this->renderPartialToString('petstore_receptionist/_remittances_results', $viewData);
                $tc = $viewData['tabCounts'] ?? ['all' => 0, 'received' => 0, 'not_received' => 0];
                $this->respondJsonPayload([
                    'ok' => true,
                    'message' => $msg,
                    'toast_type' => 'success',
                    'region_html' => $regionHtml,
                    'stats' => [
                        'card_heading' => (string)($viewData['cardHeading'] ?? 'All Remittances'),
                        'tab_count_all' => '(' . (int)($tc['all'] ?? 0) . ')',
                        'tab_count_received' => '(' . (int)($tc['received'] ?? 0) . ')',
                        'tab_count_not_received' => '(' . (int)($tc['not_received'] ?? 0) . ')',
                    ],
                ], 200);
            }

            $this->flash('success', $msg);
        } catch (RuntimeException $e) {
            $code = $e->getCode();
            if ($code === OrderPaymentService::ERR_NOT_FOUND) {
                $this->notFound();
            }
            if ($code === OrderPaymentService::ERR_FORBIDDEN) {
                $this->forbidden($e->getMessage());
            }
            if ($this->isAsyncJsonRequest()) {
                $httpStatus = $code === OrderPaymentService::ERR_CONFLICT ? 409 : 422;
                $errorCode = $httpStatus === 409 ? 'conflict' : 'validation_error';
                $this->respondJsonPayload([
                    'ok' => false,
                    'code' => $errorCode,
                    'error' => $e->getMessage(),
                ], $httpStatus);
            }
            $this->flash('error', $e->getMessage());
        }

        $this->redirect('/petstore/receptionist/remittances');
    }
}
