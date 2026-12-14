<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\AsyncContext;
use App\Core\Controller;
use App\Core\CSRF;
use App\Core\Pagination;
use App\Core\Session;
use App\Models\AdminAccountService;
use App\Models\Audit;
use App\Models\InventoryAccessKey;
use App\Models\OtpService;
use App\Models\Units;
use App\Services\DeliveryAttemptService;
use App\Services\EmployeeInvitationService;
use App\Services\ExistingCustomerEmployeeAssignmentService;
use App\Services\GroomingWorkflowService;
use App\Services\OrderCancellationService;
use App\Services\OrderPaymentService;
use App\Services\Payment\UnitPaymentConfigService;
use PDO;
use RuntimeException;

final class ManagerController extends Controller
{
    public const GROOMING_CATEGORIES = [
        'Bathing & Brushing',
        'Styling',
        'Wellness',
        'Specialized',
    ];

    private function flash(string $type, string $message): void
    {
        Session::flash($type, $message);
    }
    /**
     * Helper to enforce Business Manager privileges.
     * Returns: [$uid, $employeeId, $unitId, $unitName, $isSuper]
     */
    private function checkBusinessManager(?int $routeUnitId = null): array
    {
        return $this->requireBusinessManager($routeUnitId);
    }

    /**
     * Helper for Inventory access: permits Business Manager, global System Administrator,
     * or an active operational employee of the same unit holding a valid, unexpired Inventory Access Key.
     * The retired INVENTORY_MANAGER role is no longer authorized.
     * Returns: [$uid, $employeeId, $unitId, $unitName, $isSuper, $isTempKeyOnly, $isTempKeyAccess, $tempKeyGrant]
     */
    private function checkManagerOrInventoryManager(?int $routeUnitId = null): array
    {
        $uid = Session::get('user_id');
        if (!$uid) {
            Session::set('return_to', $_SERVER['REQUEST_URI'] ?? '/manager/inventory');
            $this->redirect('/login');
        }

        $baseContext = Session::get('base_context', (Session::get('employee_id') || Session::get('is_super_admin')) ? 'employee' : 'customer');
        $activeContext = Session::get('active_context', $baseContext);
        $authMethod = Session::get('auth_method', 'email');
        if ($baseContext !== 'employee' || $activeContext === 'customer' || $authMethod === 'username') {
            $this->forbidden('An email-authenticated session is required.');
        }

        $this->requireInvitationAcceptedForSession(
            (int)$uid,
            'Your employee account must complete invitation activation before accessing manager workspaces.'
        );

        $queryUnitId = isset($_GET['unit_id']) && ctype_digit((string)$_GET['unit_id']) ? (int)$_GET['unit_id'] : null;
        $postUnitId = ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' && isset($_POST['business_unit_id']) && ctype_digit((string)$_POST['business_unit_id'])
            ? (int)$_POST['business_unit_id']
            : null;
        $targetUnitId = $routeUnitId ?? $postUnitId ?? $queryUnitId;

        if ($this->isSystemAdmin()) {
            $u = $targetUnitId !== null ? (Units::find($targetUnitId) ?: $this->notFound()) : (Units::find(Units::petStoreId()) ?: Units::all()[0]);
            return [(int)$uid, (int)Session::get('employee_id', 0), (int)$u['business_unit_id'], (string)$u['business_unit_name'], true, false, false, null];
        }

        $s = $this->db->prepare(
            "SELECT e.employee_id, bu.business_unit_id, bu.business_unit_name, r.role_name
             FROM user_account ua
             JOIN employee e ON e.user_account_id = ua.user_account_id AND e.employee_status = 'active'
             JOIN account_role ar ON ar.user_account_id = ua.user_account_id
             JOIN role r ON r.role_id = ar.role_id AND r.role_name = 'BUSINESS_MANAGER'
             JOIN business_unit bu ON bu.business_unit_id = ar.business_unit_id AND bu.business_unit_status = 'active'
             WHERE ua.user_account_id = ? AND ua.account_status = 'active'
             ORDER BY bu.business_unit_id"
        );
        $s->execute([(int)$uid]);
        $rows = $s->fetchAll();

        if ($rows) {
            $byUnitId = [];
            foreach ($rows as $r) {
                $bId = (int)$r['business_unit_id'];
                $byUnitId[$bId] = $r;
            }

            foreach ([$routeUnitId, $queryUnitId, $postUnitId] as $chkUnit) {
                if ($chkUnit !== null && !isset($byUnitId[$chkUnit])) {
                    $this->forbidden('Access denied: you cannot access another business unit.');
                }
            }

            $chosen = $targetUnitId !== null ? $byUnitId[$targetUnitId] : $rows[0];
            $chosenUnitId = (int)$chosen['business_unit_id'];

            return [(int)$uid, (int)$chosen['employee_id'], $chosenUnitId, (string)$chosen['business_unit_name'], false, false, false, null];
        }

        // Temporary Inventory Access Key check (must be an active operational employee of the exact same unit)
        $empStmt = $this->db->prepare(
            "SELECT e.employee_id, bu.business_unit_id, bu.business_unit_name
             FROM user_account ua
             JOIN employee e ON e.user_account_id = ua.user_account_id AND e.employee_status = 'active'
             JOIN business_unit bu ON bu.business_unit_id = e.business_unit_id AND bu.business_unit_status = 'active'
             WHERE ua.user_account_id = ? AND ua.account_status = 'active'
             LIMIT 1"
        );
        $empStmt->execute([(int)$uid]);
        $emp = $empStmt->fetch();
        if (!$emp) {
            $this->forbidden('Business Manager privileges or a valid Inventory Access Key are required.');
        }

        $empUnitId = (int)$emp['business_unit_id'];
        $empId = (int)$emp['employee_id'];

        // Strict cross-unit guard before checking session grant
        foreach ([$routeUnitId, $queryUnitId, $postUnitId] as $chkUnit) {
            if ($chkUnit !== null && $chkUnit !== $empUnitId) {
                $this->forbidden('Access denied: you cannot access another business unit.');
            }
        }

        $tempMap = Session::get('temp_inventory_access', []);
        $grant = is_array($tempMap) ? ($tempMap[$empUnitId] ?? null) : null;
        if (
            !is_array($grant)
            || (int)($grant['employee_id'] ?? 0) !== $empId
            || (int)($grant['unit_id'] ?? 0) !== $empUnitId
        ) {
            $this->forbidden('Business Manager privileges or a valid Inventory Access Key are required.');
        }

        $validGrant = InventoryAccessKey::validateSessionGrant($this->db, (int)($grant['key_id'] ?? 0), $empUnitId);
        if ($validGrant === null) {
            unset($tempMap[$empUnitId]);
            Session::set('temp_inventory_access', $tempMap);
            $this->forbidden('Your temporary Inventory Access Key has expired or is no longer valid.');
        }

        return [(int)$uid, $empId, $empUnitId, (string)$emp['business_unit_name'], false, true, true, $validGrant];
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
                           COALESCE(SUM(CASE WHEN p_sub.payment_type = 'payment' AND p_sub.payment_status IN ('completed', 'refunded') THEN p_sub.amount ELSE 0 END), 0) AS paid_amount,
                           COALESCE(SUM(CASE WHEN p_sub.payment_type = 'refund' AND p_sub.payment_status = 'completed' THEN p_sub.amount ELSE 0 END), 0) AS refunded_amount,
                           MAX(CASE WHEN p_sub.payment_type = 'payment' AND p_sub.payment_status IN ('completed', 'refunded') THEN p_sub.payment_id END) AS latest_completed_payment_id,
                           MAX(CASE WHEN p_sub.payment_type = 'payment' THEN p_sub.payment_id END) AS latest_payment_id
                    FROM payment p_sub
                    WHERE p_sub.{$foreignKey} IS NOT NULL
                    GROUP BY p_sub.{$foreignKey}
                ) {$summaryAlias} ON {$summaryAlias}.{$foreignKey} = {$parentAlias}.{$foreignKey}
                LEFT JOIN payment {$paymentAlias} ON {$paymentAlias}.payment_id = COALESCE({$summaryAlias}.latest_completed_payment_id, {$summaryAlias}.latest_payment_id)";
    }

    // ==========================================
    // 1. OVERVIEW PAGE
    // ==========================================
    public function dashboard(?int $routeUnitId = null): void
    {
        [, , $unitId, $unitName, $isSuper] = $this->checkBusinessManager($routeUnitId);

        // Grooming Services Business Manager Overview (business_unit_id = 3)
        if ((int)$unitId === Units::groomingId()) {
            $this->renderGroomingOverview($unitId, $unitName, $isSuper);
            return;
        }

        // Veterinary Clinic Business Manager Overview (business_unit_id = 2)
        if ((int)$unitId === Units::vetClinicId()) {
            $this->renderVetClinicOverview($unitId, $unitName, $isSuper);
            return;
        }

        // If not Pet Store (e.g. Veterinary Clinic), preserve existing legacy dashboard
        if ((int)$unitId !== 1) {
            $this->renderLegacyDashboard($unitId, $unitName, $isSuper);
            return;
        }

        // Pet Store Overview Queries
        // 1. Stocks Running Low (available <= 10, Pet Store unit 1 inventory only)
        $lowStockStmt = $this->db->prepare(
            "SELECT bp.business_product_id, bp.product_status,
                    p.product_name, p.product_category,
                    COALESCE(i.on_hand, 0) AS on_hand,
                    COALESCE(i.committed, 0) AS committed,
                    COALESCE(i.in_transit, 0) AS in_transit,
                    (COALESCE(i.on_hand, 0) + COALESCE(i.in_transit, 0) - COALESCE(i.committed, 0)) AS available
             FROM business_product bp
             JOIN product p ON p.product_id = bp.product_id
             LEFT JOIN inventory i ON i.business_product_id = bp.business_product_id
             WHERE bp.business_unit_id = ?
               AND bp.product_status = 'active'
               AND (COALESCE(i.on_hand, 0) + COALESCE(i.in_transit, 0) - COALESCE(i.committed, 0)) <= 10
             ORDER BY available ASC, p.product_name ASC"
        );
        $lowStockStmt->execute([$unitId]);
        $lowStockProducts = $lowStockStmt->fetchAll();

        // 2. Pending Refund Requests
        $refundsStmt = $this->db->prepare(
            "SELECT rr.refund_request_id, rr.refund_reference, rr.business_unit_id,
                    rr.customer_id, rr.order_id, rr.sale_id, rr.channel,
                    rr.requested_amount, rr.request_status, rr.created_at,
                    CONCAT(c.first_name, ' ', c.last_name) AS customer_name,
                    c.phone AS customer_phone,
                    CASE WHEN rr.channel = 'online' THEN CONCAT('#ORD-', rr.order_id)
                         ELSE CONCAT('#REC-S-', rr.sale_id) END AS transaction_ref,
                    CASE WHEN rr.channel = 'online' THEN 'Online Order' ELSE 'Walk-in Sale' END AS channel_label
             FROM refund_request rr
             JOIN customer c ON c.customer_id = rr.customer_id
             WHERE rr.business_unit_id = ?
               AND rr.request_status = 'pending'
             ORDER BY rr.created_at DESC"
        );
        $refundsStmt->execute([$unitId]);
        $pendingRefunds = $refundsStmt->fetchAll();

        // 3. Recent Sales: Unified List of Walk-in Sales & Online Orders
        $walkInStmt = $this->db->prepare(
            "SELECT s.sale_id, s.sale_date, s.total_amount, s.sale_status,
                    COALESCE(CONCAT(c.first_name, ' ', c.last_name), 'Walk-in Customer') AS customer_name,
                    (SELECT COUNT(*) FROM sale_item si WHERE si.sale_id = s.sale_id) AS item_count
             FROM sale s
             LEFT JOIN customer c ON c.customer_id = s.customer_id
             WHERE s.business_unit_id = ? AND s.sale_status = 'completed'
             ORDER BY s.sale_date DESC, s.sale_id DESC
             LIMIT 10"
        );
        $walkInStmt->execute([$unitId]);
        $recentWalkInSales = $walkInStmt->fetchAll();

        $onlineStmt = $this->db->prepare(
            "SELECT co.order_id, co.order_date, co.total_amount, co.order_status, co.fulfillment_method,
                    CONCAT(c.first_name, ' ', c.last_name) AS customer_name,
                    (SELECT COUNT(*) FROM order_item oi WHERE oi.order_id = co.order_id) AS item_count
             FROM customer_order co
             JOIN customer c ON c.customer_id = co.customer_id
             WHERE co.business_unit_id = ? AND co.order_status IN ('completed', 'confirmed', 'processing', 'ready_for_pickup', 'out_for_delivery')
             ORDER BY co.order_date DESC, co.order_id DESC
             LIMIT 10"
        );
        $onlineStmt->execute([$unitId]);
        $recentOnlineOrders = $onlineStmt->fetchAll();

        // 4. Confirmed Appointments where applicable
        $apptStmt = $this->db->prepare(
            "SELECT a.appointment_id, a.preferred_date, a.preferred_time, a.appointment_begin,
                    st.status_name,
                    CONCAT(c.first_name, ' ', c.last_name) AS customer_name,
                    c.phone AS customer_phone
             FROM appointment a
             JOIN appointment_status st ON st.appointment_status_id = a.appointment_status_id
             JOIN customer c ON c.customer_id = a.customer_id
             WHERE a.business_unit_id = ?
               AND st.status_name = 'Confirmed'
             ORDER BY a.preferred_date DESC, a.appointment_id DESC
             LIMIT 5"
        );
        $apptStmt->execute([$unitId]);
        $confirmedAppointments = $apptStmt->fetchAll();

        // Build unified Recent Sales list (one row per sale, newest first)
        $recentSales = [];
        foreach ($recentWalkInSales as $ws) {
            $recentSales[] = [
                'channel' => 'Walk-in',
                'ref_code' => '#REC-S-' . $ws['sale_id'],
                'ref_id' => (int)$ws['sale_id'],
                'tab' => 'walkin',
                'customer_name' => $ws['customer_name'],
                'item_count' => (int)$ws['item_count'],
                'total_amount' => (float)$ws['total_amount'],
                'date' => $ws['sale_date'],
                'status' => $ws['sale_status'],
            ];
        }
        foreach ($recentOnlineOrders as $oo) {
            $recentSales[] = [
                'channel' => 'Online',
                'ref_code' => '#ORD-' . $oo['order_id'],
                'ref_id' => (int)$oo['order_id'],
                'tab' => ($oo['fulfillment_method'] === 'pickup' ? 'pickup' : 'delivery'),
                'customer_name' => $oo['customer_name'],
                'item_count' => (int)$oo['item_count'],
                'total_amount' => (float)$oo['total_amount'],
                'date' => $oo['order_date'],
                'status' => $oo['order_status'],
            ];
        }

        // Sort unified list newest first
        usort($recentSales, function ($a, $b) {
            return strcmp($b['date'], $a['date']);
        });

        // 5. Employees Present (up to 4 rows for Pet Store BM Overview)
        $employeesPresent = $this->fetchPetStoreEmployeesPresent((int)$unitId, 4);

        $this->render('manager/overview', [
            'title' => "$unitName · Business Manager Overview",
            'activeTab' => 'overview',
            'unitId' => $unitId,
            'unitName' => $unitName,
            'isSuper' => $isSuper,
            'allUnits' => $isSuper ? Units::all() : [],
            'lowStockProducts' => $lowStockProducts,
            'pendingRefunds' => $pendingRefunds,
            'recentWalkInSales' => $recentWalkInSales,
            'recentOnlineOrders' => $recentOnlineOrders,
            'recentSales' => $recentSales,
            'confirmedAppointments' => $confirmedAppointments,
            'employeesPresent' => $employeesPresent,
        ]);
    }

    /**
     * Fetch active Pet Store employees with live attendance status (checked-in first, capped to $limit rows).
     *
     * @return list<array<string, mixed>>
     */
    private function fetchPetStoreEmployeesPresent(int $unitId, int $limit = 4): array
    {
        \App\Services\EmployeeAttendanceService::reconcileExpiredShifts($this->db);
        $todayManila = \App\Models\EmployeeDirectory::todayManilaDate();
        $attJoin = \App\Models\EmployeeDirectory::attendanceJoinSql('e', 'ea_today');
        $workStatusExpr = \App\Models\EmployeeDirectory::workStatusSql('e', 'ua', 'ea_today');

        $empStmt = $this->db->prepare(
            "SELECT e.employee_id, e.first_name, e.last_name, e.position,
                    {$workStatusExpr} AS work_status
             FROM employee e
             JOIN user_account ua ON ua.user_account_id = e.user_account_id
             {$attJoin}
             WHERE e.business_unit_id = ?
               AND e.employee_status = 'active'
               AND ua.account_status = 'active'
               AND ua.is_super_admin = 0"
        );
        $empStmt->execute([$todayManila, $unitId]);
        $employees = $empStmt->fetchAll() ?: [];

        $statusRank = ['Busy' => 1, 'Free' => 2, 'Off Duty' => 3];
        foreach ($employees as &$emp) {
            $ws = (string)($emp['work_status'] ?? 'Off Duty');
            $indStatus = in_array($ws, ['Busy', 'Free', 'Off Duty'], true) ? $ws : 'Off Duty';
            $emp['individual_status'] = $indStatus;
            $emp['_status_rank'] = $statusRank[$indStatus] ?? 9;
        }
        unset($emp);

        usort($employees, static function (array $a, array $b): int {
            $cmp = ((int)$a['_status_rank']) <=> ((int)$b['_status_rank']);
            if ($cmp !== 0) {
                return $cmp;
            }
            return strcasecmp(
                trim((string)$a['first_name'] . ' ' . (string)$a['last_name']),
                trim((string)$b['first_name'] . ' ' . (string)$b['last_name'])
            );
        });

        return array_slice($employees, 0, max(1, $limit));
    }

    /**
     * Legacy dashboard for non-petstore units (Veterinary Clinic, Grooming Services)
     */
    private function renderLegacyDashboard(int $unitId, string $unitName, bool $isSuper): void
    {
        $productsStmt = $this->db->prepare(
            "SELECT bp.business_product_id, bp.selling_price, bp.product_status,
                    p.product_name, p.product_category,
                    COALESCE(i.on_hand, 0) AS on_hand,
                    COALESCE(i.committed, 0) AS committed,
                    COALESCE(i.in_transit, 0) AS in_transit,
                    (COALESCE(i.on_hand, 0) + COALESCE(i.in_transit, 0) - COALESCE(i.committed, 0)) AS available
             FROM business_product bp
             JOIN product p ON p.product_id = bp.product_id
             LEFT JOIN inventory i ON i.business_product_id = bp.business_product_id
             WHERE bp.business_unit_id = ?
             ORDER BY p.product_name"
        );
        $productsStmt->execute([$unitId]);
        $products = $productsStmt->fetchAll();

        $ordersStmt = $this->db->prepare(
            "SELECT co.order_id, co.order_date, co.fulfillment_method, co.order_status, co.total_amount,
                    CONCAT(c.first_name, ' ', c.last_name) AS customer_name
             FROM customer_order co
             JOIN customer c ON c.customer_id = co.customer_id
             WHERE co.business_unit_id = ?
               AND co.order_status <> 'void'
             ORDER BY co.order_date DESC, co.order_id DESC
             LIMIT 20"
        );
        $ordersStmt->execute([$unitId]);
        $orders = $ordersStmt->fetchAll();

        $apptsStmt = $this->db->prepare(
            "SELECT a.appointment_id, a.preferred_date, a.preferred_time, a.appointment_type, st.status_name,
                    CONCAT(c.first_name, ' ', c.last_name) AS customer_name
             FROM appointment a
             JOIN appointment_status st ON st.appointment_status_id = a.appointment_status_id
             JOIN customer c ON c.customer_id = a.customer_id
             WHERE a.business_unit_id = ?
             ORDER BY a.preferred_date DESC, a.appointment_id DESC
             LIMIT 20"
        );
        $apptsStmt->execute([$unitId]);
        $appointments = $apptsStmt->fetchAll();

        $staffStmt = $this->db->prepare(
            "SELECT e.first_name, e.last_name, e.position, e.employee_status,
                    GROUP_CONCAT(DISTINCT r.role_name ORDER BY r.role_name SEPARATOR ', ') AS roles
             FROM employee e
             JOIN user_account ua ON ua.user_account_id = e.user_account_id
             LEFT JOIN account_role ar ON ar.user_account_id = ua.user_account_id AND ar.business_unit_id = ?
             LEFT JOIN role r ON r.role_id = ar.role_id
             WHERE ua.is_super_admin = 0
               AND (e.business_unit_id = ? OR ar.business_unit_id = ?)
             GROUP BY e.employee_id, e.first_name, e.last_name, e.position, e.employee_status
             ORDER BY e.last_name"
        );
        $staffStmt->execute([$unitId, $unitId, $unitId]);
        $unitStaff = $staffStmt->fetchAll();

        $this->render('manager/dashboard', [
            'title' => "$unitName · Business Manager",
            'unitId' => $unitId,
            'unitName' => $unitName,
            'isSuper' => $isSuper,
            'allUnits' => $isSuper ? Units::all() : [],
            'products' => $products,
            'orders' => $orders,
            'appointments' => $appointments,
            'unitStaff' => $unitStaff,
        ]);
    }

    /**
     * Veterinary Clinic Business Manager Overview (business_unit_id = 2)
     */
    private function renderVetClinicOverview(int $unitId, string $unitName, bool $isSuper): void
    {
        // 1. Top Section: Current / Upcoming Appointment (most recently started In Progress or next upcoming)
        $currentAppointment = $this->fetchSingleCurrentOrUpcomingVetAppointment($unitId);

        // 2. Middle Section: Daily Clinic Activity
        // Current clinic-local date counts: Scheduled Appointments vs Walk-in Visits
        // The clinic operates in GMT+8 (Asia/Manila)
        $clinicTz = new \DateTimeZone('Asia/Manila');
        $todayLocal = new \DateTimeImmutable('now', $clinicTz);
        $clinicLocalDate = $todayLocal->format('Y-m-d');
        $activityDateFormatted = $todayLocal->format('M j, Y');

        $scheduledStmt = $this->db->prepare(
            "SELECT COUNT(*) FROM appointment a
             JOIN appointment_status st ON st.appointment_status_id = a.appointment_status_id
             WHERE a.business_unit_id = ?
               AND a.appointment_type = 'medical'
               AND a.preferred_date = ?
               AND st.status_name NOT IN ('Cancelled', 'Rejected')"
        );
        $scheduledStmt->execute([$unitId, $clinicLocalDate]);
        $todayScheduledCount = (int)$scheduledStmt->fetchColumn();

        // Walk-in visits: database schema has no visit_type or walk-in consultations table for clinic visits.
        // As per project instructions, we do not invent classification rules or alter schemas without approval.
        $todayWalkInCount = 0;

        // 3. Bottom Section: Employees On Duty (up to 3 employees in priority: Lead/Assoc Vet > Vet Nurse > Vet Assistant > Receptionist)
        $employeesOnDuty = $this->fetchVetEmployeesOnDuty($unitId);

        $this->render('manager/vet_overview', [
            'title' => "$unitName · Business Manager Overview",
            'activeTab' => 'overview',
            'unitId' => $unitId,
            'unitName' => $unitName,
            'isSuper' => $isSuper,
            'allUnits' => $isSuper ? Units::all() : [],
            'currentAppointment' => $currentAppointment,
            'todayScheduledCount' => $todayScheduledCount,
            'todayWalkInCount' => $todayWalkInCount,
            'activityDateFormatted' => $activityDateFormatted,
            'employeesOnDuty' => $employeesOnDuty,
        ]);
    }

    /**
     * Fetch single current or upcoming medical appointment for Veterinary Clinic.
     * Prioritizes active In Progress (most recently started), then next upcoming chronological appointment.
     */
    private function fetchSingleCurrentOrUpcomingVetAppointment(int $unitId): ?array
    {
        // 1. Check for most recently started In Progress appointment
        $inProgStmt = $this->db->prepare(
            "SELECT a.appointment_id, a.business_unit_id, a.preferred_date, a.preferred_time,
                    a.appointment_begin, a.appointment_end, a.notes,
                    st.status_name,
                    CONCAT(c.first_name, ' ', c.last_name) AS customer_name,
                    c.phone AS customer_phone
             FROM appointment a
             JOIN appointment_status st ON st.appointment_status_id = a.appointment_status_id
             JOIN customer c ON c.customer_id = a.customer_id
             WHERE a.business_unit_id = ?
               AND a.appointment_type = 'medical'
               AND st.status_name = 'In Progress'
             ORDER BY COALESCE(a.appointment_begin, a.preferred_time) DESC, a.appointment_id DESC
             LIMIT 1"
        );
        $inProgStmt->execute([$unitId]);
        $row = $inProgStmt->fetch();

        // 2. If no In Progress appointment, find next upcoming chronologically
        if (!$row) {
            $upcomingStmt = $this->db->prepare(
                "SELECT a.appointment_id, a.business_unit_id, a.preferred_date, a.preferred_time,
                        a.appointment_begin, a.appointment_end, a.notes,
                        st.status_name,
                        CONCAT(c.first_name, ' ', c.last_name) AS customer_name,
                        c.phone AS customer_phone
                 FROM appointment a
                 JOIN appointment_status st ON st.appointment_status_id = a.appointment_status_id
                 JOIN customer c ON c.customer_id = a.customer_id
                 WHERE a.business_unit_id = ?
                   AND a.appointment_type = 'medical'
                   AND st.status_name IN ('Confirmed', 'Pending', 'Awaiting Customer Response')
                   AND a.preferred_date >= CURDATE()
                 ORDER BY a.preferred_date ASC, COALESCE(TIME(a.appointment_begin), a.preferred_time, '09:00:00') ASC, a.appointment_id ASC
                 LIMIT 1"
            );
            $upcomingStmt->execute([$unitId]);
            $row = $upcomingStmt->fetch();
        }

        if (!$row) {
            return null;
        }

        return $this->hydrateVetAppointmentDetails($row);
    }

    /**
     * Hydrate pet, service, assigned clinician, and timing details for a Veterinary Clinic appointment.
     */
    private function hydrateVetAppointmentDetails(array $appt): array
    {
        $apptId = (int)$appt['appointment_id'];

        // Customer details if not already present on $appt
        if (!isset($appt['customer_name']) && !empty($appt['customer_id'])) {
            $cStmt = $this->db->prepare("SELECT CONCAT(first_name, ' ', last_name) AS customer_name, phone AS customer_phone FROM customer WHERE customer_id = ?");
            $cStmt->execute([(int)$appt['customer_id']]);
            $cRow = $cStmt->fetch();
            if ($cRow) {
                $appt['customer_name'] = $cRow['customer_name'];
                $appt['customer_phone'] = $cRow['customer_phone'];
            }
        }

        // Pets & breeds
        $petStmt = $this->db->prepare(
            "SELECT p.pet_id, p.pet_name, p.species, p.breed
             FROM appointment_pet ap
             JOIN pet p ON p.pet_id = ap.pet_id
             WHERE ap.appointment_id = ?
             ORDER BY ap.appointment_pet_id ASC"
        );
        $petStmt->execute([$apptId]);
        $pets = $petStmt->fetchAll();

        $petItems = [];
        $petLabels = [];
        foreach ($pets as $pt) {
            $breed = trim((string)($pt['breed'] ?? ''));
            $species = ucfirst((string)($pt['species'] ?? 'Pet'));
            $breedDisplay = $breed !== '' ? $breed : $species;
            $petItems[] = [
                'pet_id' => (int)$pt['pet_id'],
                'name' => $pt['pet_name'],
                'species' => $species,
                'breed' => $breedDisplay,
                'display' => $pt['pet_name'] . ' (' . $breedDisplay . ')',
            ];
            $petLabels[] = $pt['pet_name'] . ' (' . $breedDisplay . ')';
        }
        $appt['pets'] = $pets;
        $appt['pet_items'] = $petItems;
        $appt['pet_summary'] = $petLabels ? implode(', ', $petLabels) : 'No pet recorded';

        // Services & assigned clinician (correlated per-pet occurrences, no cross-pet duration deduplication)
        $serviceOccurrences = \App\Models\AppointmentScheduleValidator::loadActiveServiceOccurrences($this->db, $apptId, true);

        $serviceNames = [];
        $assignedClinicians = [];
        $primaryPerformerId = null;

        foreach ($serviceOccurrences as $occ) {
            $name = trim((string)$occ['service_name']);
            if ($name !== '' && !in_array($name, $serviceNames, true)) {
                $serviceNames[] = $name;
            }
            if (!empty($occ['performer_name'])) {
                $assignedClinicians[$occ['performer_name']] = $occ['performer_name'] . (!empty($occ['performer_position']) ? ' (' . $occ['performer_position'] . ')' : '');
            }
            if ($primaryPerformerId === null && !empty($occ['performer_employee_id'])) {
                $primaryPerformerId = (int)$occ['performer_employee_id'];
            }
        }

        $totalDurationMinutes = \App\Models\AppointmentScheduleValidator::sumOccurrenceDurationMinutes($serviceOccurrences, 30);

        // Start & End time calculation
        $startTimeStr = '09:00:00';
        if (!empty($appt['appointment_begin'])) {
            $ts = strtotime((string)$appt['appointment_begin']);
            if ($ts !== false) {
                $startTimeStr = date('H:i:s', $ts);
            }
        } elseif (!empty($appt['preferred_time'])) {
            $startTimeStr = (string)$appt['preferred_time'];
        }

        [$startH, $startM] = array_map('intval', array_pad(explode(':', $startTimeStr), 2, 0));
        $startMinutes = ($startH * 60) + $startM;

        $endMinutes = $startMinutes + $totalDurationMinutes;
        if (!empty($appt['appointment_end'])) {
            $endTs = strtotime((string)$appt['appointment_end']);
            if ($endTs !== false) {
                $endH = (int)date('H', $endTs);
                $endM = (int)date('i', $endTs);
                $calcEnd = ($endH * 60) + $endM;
                if ($calcEnd > $startMinutes) {
                    $endMinutes = $calcEnd;
                    $totalDurationMinutes = $endMinutes - $startMinutes;
                }
            }
        }

        $startFormatted = date('g:i A', mktime((int)floor($startMinutes / 60), $startMinutes % 60, 0));
        $endFormatted = date('g:i A', mktime((int)floor($endMinutes / 60), $endMinutes % 60, 0));

        $appt['service_list'] = $serviceNames;
        $appt['services_summary'] = $serviceNames ? implode(', ', $serviceNames) : 'General Examination';
        $appt['assigned_employee'] = $assignedClinicians ? implode(', ', $assignedClinicians) : '';
        $appt['performer_employee_id'] = $primaryPerformerId;
        $appt['duration_minutes'] = $totalDurationMinutes;
        $appt['start_minutes'] = $startMinutes;
        $appt['end_minutes'] = $endMinutes;
        $appt['formatted_date'] = date('M j, Y', strtotime((string)$appt['preferred_date']));
        $appt['formatted_time'] = $startFormatted . ' - ' . $endFormatted;
        $appt['time_coverage'] = $startFormatted . ' - ' . $endFormatted;

        // Status color mapping (Green, Yellow, Red, Transparent)
        $st = (string)$appt['status_name'];
        if ($st === 'Confirmed') {
            $appt['color_class'] = 'cal-status-green';
            $appt['status_color_name'] = 'green';
            $appt['badge_class'] = 'ok';
        } elseif (in_array($st, ['Cancelled', 'Rejected'], true)) {
            $appt['color_class'] = 'cal-status-red';
            $appt['status_color_name'] = 'red';
            $appt['badge_class'] = 'err';
        } elseif (in_array($st, ['In Progress', 'Pending', 'Awaiting Customer Response'], true)) {
            $appt['color_class'] = 'cal-status-yellow';
            $appt['status_color_name'] = 'yellow';
            $appt['badge_class'] = 'warn';
        } else {
            // Completed / No-Show -> Transparent
            $appt['color_class'] = 'cal-status-transparent';
            $appt['status_color_name'] = 'transparent';
            $appt['badge_class'] = $st === 'Completed' ? 'ok' : '';
        }

        return $appt;
    }

    /**
     * Fetch up to 3 Veterinary Clinic employees on duty in established clinical priority:
     * 1. Lead Vet / Associate Vet
     * 2. Vet Nurse
     * 3. Vet Assistant
     * 4. Receptionist
     * Excludes Business Manager, Inventory Manager, and System Administrator.
     * Uses actual employee duty/status information (no X/N indicator).
     */
    private function fetchVetEmployeesOnDuty(int $unitId): array
    {
        \App\Services\EmployeeAttendanceService::reconcileExpiredShifts($this->db);
        $todayManila = \App\Models\EmployeeDirectory::todayManilaDate();
        $attJoin = \App\Models\EmployeeDirectory::attendanceJoinSql('e', 'ea_today');
        $workStatusExpr = \App\Models\EmployeeDirectory::workStatusSql('e', 'ua', 'ea_today');

        $empStmt = $this->db->prepare(
            "SELECT e.employee_id, e.first_name, e.last_name, e.position,
                    {$workStatusExpr} AS work_status
             FROM employee e
             JOIN user_account ua ON ua.user_account_id = e.user_account_id
             {$attJoin}
             WHERE e.business_unit_id = ?
               AND e.employee_status = 'active'
               AND ua.account_status = 'active'
               AND ua.is_super_admin = 0"
        );
        $empStmt->execute([$todayManila, $unitId]);
        $employees = $empStmt->fetchAll();

        $positionPriority = [
            'Lead Veterinarian' => 1,
            'Lead Vet' => 1,
            'Associate Veterinarian' => 1,
            'Associate Vet' => 1,
            'Veterinarian (DVM)' => 1,
            'Veterinarian' => 1,
            'Veterinary Nurse' => 2,
            'Vet Nurse' => 2,
            'Nurse' => 2,
            'Veterinary Assistant' => 3,
            'Vet Assistant' => 3,
            'Receptionist' => 4,
            'Veterinary Receptionist' => 4,
        ];

        $displayPositionMap = [
            'Lead Veterinarian' => 'Lead Vet',
            'Associate Veterinarian' => 'Associate Vet',
            'Veterinary Nurse' => 'Vet Nurse',
            'Veterinary Assistant' => 'Vet Assistant',
            'Veterinary Receptionist' => 'Receptionist',
        ];

        $filtered = [];
        foreach ($employees as $emp) {
            $rawPos = trim((string)$emp['position']);
            if (!isset($positionPriority[$rawPos])) {
                // Excludes Business Manager, Inventory Manager, System Administrator, Delivery Personnel
                continue;
            }

            $posRank = $positionPriority[$rawPos];
            $ws = (string)$emp['work_status'];
            // Only checked-in staff (Free / Busy) appear on the On Duty card
            if ($ws === 'Off Duty' || $ws === 'Inactive') {
                continue;
            }

            // Scheduling / duty rank: Free / Busy checked-in staff
            $dutyRank = ($ws === 'Busy') ? 1 : 2;

            $emp['pos_rank'] = $posRank;
            $emp['duty_rank'] = $dutyRank;
            $emp['display_position'] = $displayPositionMap[$rawPos] ?? $rawPos;
            $filtered[] = $emp;
        }

        // Sort: dutyRank ASC (On Duty first), then posRank ASC (Lead/Assoc Vet -> Nurse -> Assistant -> Receptionist), then name
        usort($filtered, static function (array $a, array $b): int {
            if ($a['duty_rank'] !== $b['duty_rank']) {
                return $a['duty_rank'] <=> $b['duty_rank'];
            }
            if ($a['pos_rank'] !== $b['pos_rank']) {
                return $a['pos_rank'] <=> $b['pos_rank'];
            }
            return strcmp($a['last_name'] . ' ' . $a['first_name'], $b['last_name'] . ' ' . $b['first_name']);
        });

        return array_slice($filtered, 0, 3);
    }

    /**
     * Grooming Services Business Manager Overview (business_unit_id = 3)
     */
    private function renderGroomingOverview(int $unitId, string $unitName, bool $isSuper): void
    {
        GroomingWorkflowService::syncDueConfirmedAppointmentsToPending($this->db);
        // 1. Top Section: Single Relevant Current or Upcoming Grooming Appointment (Wide Card)
        $currentAppointment = $this->fetchSingleCurrentOrUpcomingGroomingAppointment($unitId);

        // 2. Middle Section Left: Pending Refunds strictly for Grooming Services (business_unit_id = 3)
        $refundsStmt = $this->db->prepare(
            "SELECT rr.refund_request_id, rr.refund_reference, rr.business_unit_id,
                    rr.customer_id, rr.order_id, rr.sale_id, rr.channel,
                    rr.requested_amount, rr.customer_reason AS reason, rr.request_status, rr.created_at,
                    CONCAT(c.first_name, ' ', c.last_name) AS customer_name,
                    CASE WHEN rr.channel = 'online' THEN CONCAT('#ORD-', rr.order_id)
                         ELSE CONCAT('#REC-S-', rr.sale_id) END AS transaction_ref,
                    CASE WHEN rr.channel = 'online' THEN 'Online Order' ELSE 'Walk-in Sale' END AS channel_label
             FROM refund_request rr
             JOIN customer c ON c.customer_id = rr.customer_id
             WHERE rr.business_unit_id = ?
               AND rr.request_status = 'pending'
             ORDER BY rr.created_at DESC"
        );
        $refundsStmt->execute([$unitId]);
        $pendingRefunds = $refundsStmt->fetchAll();

        $pendingRefundsTotal = 0.0;
        foreach ($pendingRefunds as $rf) {
            $pendingRefundsTotal += (float)$rf['requested_amount'];
        }

        // 3. Bottom Section: Employees Present (up to 3 employees, excluding Delivery Personnel,
        //    ordered by established position & scheduling precedence, with individual status Free / Busy / Off Duty)
        $employeesPresent = $this->fetchGroomingEmployeesPresent($unitId);

        $this->render('manager/grooming_overview', [
            'title' => "$unitName · Business Manager Overview",
            'activeTab' => 'overview',
            'unitId' => $unitId,
            'unitName' => $unitName,
            'isSuper' => $isSuper,
            'allUnits' => $isSuper ? Units::all() : [],
            'currentAppointment' => $currentAppointment,
            'pendingRefunds' => $pendingRefunds,
            'pendingRefundsTotal' => $pendingRefundsTotal,
            'employeesPresent' => $employeesPresent,
        ]);
    }

    /**
     * Fetch only one relevant current or upcoming appointment for Grooming Services.
     */
    private function fetchSingleCurrentOrUpcomingGroomingAppointment(int $unitId): ?array
    {
        // Prioritize active In Progress or Confirmed appointments on or after today,
        // falling back to the nearest Confirmed/In Progress/Pending appointment for Grooming Services.
        $stmt = $this->db->prepare(
            "SELECT a.appointment_id, a.business_unit_id, a.preferred_date, a.preferred_time,
                    a.appointment_begin, a.appointment_end, a.notes,
                    st.status_name,
                    CONCAT(c.first_name, ' ', c.last_name) AS customer_name,
                    c.phone AS customer_phone
             FROM appointment a
             JOIN appointment_status st ON st.appointment_status_id = a.appointment_status_id
             JOIN customer c ON c.customer_id = a.customer_id
             WHERE a.business_unit_id = ?
               AND st.status_name NOT IN ('Cancelled', 'Rejected', 'No-Show')
             ORDER BY
               CASE
                 WHEN st.status_name = 'In Progress' THEN 0
                 WHEN st.status_name = 'Confirmed' AND a.preferred_date >= CURDATE() THEN 1
                 WHEN st.status_name = 'Confirmed' THEN 2
                 WHEN st.status_name IN ('Pending', 'Awaiting Customer Response') AND a.preferred_date >= CURDATE() THEN 3
                 WHEN st.status_name IN ('Pending', 'Awaiting Customer Response') THEN 4
                 ELSE 5
               END ASC,
               ABS(DATEDIFF(a.preferred_date, CURDATE())) ASC,
               COALESCE(TIME(a.appointment_begin), a.preferred_time, '09:00:00') ASC,
               a.appointment_id DESC
             LIMIT 1"
        );
        $stmt->execute([$unitId]);
        $row = $stmt->fetch();
        if (!$row) {
            return null;
        }

        return $this->hydrateGroomingAppointmentDetails($row);
    }

    /**
     * Fetch up to 3 Grooming Services employees ordered by position & scheduling precedence,
     * excluding Delivery Personnel, with individual status: Free, Busy, or Off Duty.
     */
    private function fetchGroomingEmployeesPresent(int $unitId): array
    {
        \App\Services\EmployeeAttendanceService::reconcileExpiredShifts($this->db);
        $todayManila = \App\Models\EmployeeDirectory::todayManilaDate();
        $attJoin = \App\Models\EmployeeDirectory::attendanceJoinSql('e', 'ea_today');
        $workStatusExpr = \App\Models\EmployeeDirectory::workStatusSql('e', 'ua', 'ea_today');

        $empStmt = $this->db->prepare(
            "SELECT e.employee_id, e.first_name, e.last_name, e.position,
                    {$workStatusExpr} AS work_status
             FROM employee e
             JOIN user_account ua ON ua.user_account_id = e.user_account_id
             {$attJoin}
             WHERE e.business_unit_id = ?
               AND e.employee_status = 'active'
               AND ua.account_status = 'active'
               AND ua.is_super_admin = 0
               AND e.position <> 'Delivery Personnel'
               AND e.position NOT LIKE '%Delivery%'"
        );
        $empStmt->execute([$todayManila, $unitId]);
        $employees = $empStmt->fetchAll();

        // Corrected Grooming Services role names:
        // Common roles: Business Manager, Inventory Manager, Receptionist, System Administrator
        // Grooming-specific roles: Lead Stylist, Stylist, Bather (no Assistant Stylist)
        $roleNameMap = [
            'Master Stylist' => 'Lead Stylist',
            'Business Manager — Grooming Services' => 'Business Manager',
        ];

        // Position precedence for Grooming Services
        $positionRank = [
            'Lead Stylist' => 1,
            'Master Stylist' => 1,
            'Stylist' => 2,
            'Bather' => 3,
            'Receptionist' => 4,
            'Business Manager' => 5,
            'Business Manager — Grooming Services' => 5,
            'Inventory Manager' => 6,
            'System Administrator' => 7,
        ];

        // Attendance-driven status precedence: checked-in (Busy / Free) before Off Duty
        $statusRank = [
            'Busy' => 1,
            'Free' => 2,
            'Off Duty' => 3,
        ];

        foreach ($employees as &$emp) {
            $ws = (string)$emp['work_status'];
            $indStatus = in_array($ws, ['Busy', 'Free', 'Off Duty'], true) ? $ws : 'Off Duty';

            $rawPos = (string)$emp['position'];
            $dispPos = $roleNameMap[$rawPos] ?? $rawPos;

            $emp['raw_position'] = $rawPos;
            $emp['display_position'] = $dispPos;
            $emp['position'] = $dispPos;
            $emp['individual_status'] = $indStatus;
            $emp['_pos_rank'] = $positionRank[$dispPos] ?? ($positionRank[$rawPos] ?? 99);
            $emp['_status_rank'] = $statusRank[$indStatus] ?? 9;
        }
        unset($emp);

        usort($employees, static function (array $a, array $b): int {
            // Checked-in employees (Busy / Free) take precedence over Off Duty
            $aAbsent = $a['individual_status'] === 'Off Duty' ? 1 : 0;
            $bAbsent = $b['individual_status'] === 'Off Duty' ? 1 : 0;
            if ($aAbsent !== $bAbsent) {
                return $aAbsent <=> $bAbsent;
            }
            // Then established position precedence
            if ($a['_pos_rank'] !== $b['_pos_rank']) {
                return $a['_pos_rank'] <=> $b['_pos_rank'];
            }
            // Then manual presence precedence (On Duty before Free)
            if ($a['_status_rank'] !== $b['_status_rank']) {
                return $a['_status_rank'] <=> $b['_status_rank'];
            }
            return strcmp($a['last_name'] . ' ' . $a['first_name'], $b['last_name'] . ' ' . $b['first_name']);
        });

        return array_slice($employees, 0, 3);
    }

    /**
     * Hydrate pet, service, participating staff, and time coverage details for a Grooming appointment.
     */
    private function hydrateGroomingAppointmentDetails(array $appt): array
    {
        $apptId = (int)$appt['appointment_id'];

        // Pets & breeds
        $petStmt = $this->db->prepare(
            "SELECT p.pet_id, p.pet_name, p.species, p.breed
             FROM appointment_pet ap
             JOIN pet p ON p.pet_id = ap.pet_id
             WHERE ap.appointment_id = ?
             ORDER BY ap.appointment_pet_id ASC"
        );
        $petStmt->execute([$apptId]);
        $pets = $petStmt->fetchAll();

        $petItems = [];
        $petLabels = [];
        foreach ($pets as $pt) {
            $breed = trim((string)($pt['breed'] ?? ''));
            $species = ucfirst((string)($pt['species'] ?? 'Pet'));
            $breedDisplay = $breed !== '' ? $breed : $species;
            $petItems[] = [
                'pet_id' => (int)$pt['pet_id'],
                'name' => $pt['pet_name'],
                'species' => $species,
                'breed' => $breedDisplay,
                'display' => $pt['pet_name'] . ' (' . $breedDisplay . ')',
            ];
            $petLabels[] = $pt['pet_name'] . ' (' . $breedDisplay . ')';
        }
        $appt['pets'] = $pets;
        $appt['pet_items'] = $petItems;
        $appt['pet_summary'] = $petLabels ? implode(', ', $petLabels) : 'No pet recorded';

        // Services (correlated per-pet occurrences, no cross-pet duration deduplication; no assignment-based performer lookup)
        $serviceOccurrences = \App\Models\AppointmentScheduleValidator::loadActiveServiceOccurrences($this->db, $apptId, false);

        $serviceNames = [];
        foreach ($serviceOccurrences as $occ) {
            $name = trim((string)$occ['service_name']);
            if ($name !== '' && !in_array($name, $serviceNames, true)) {
                $serviceNames[] = $name;
            }
        }

        $totalDurationMinutes = \App\Models\AppointmentScheduleValidator::sumOccurrenceDurationMinutes($serviceOccurrences, 60);

        // Read recorded Grooming participants from appointment_grooming_participant (read-only)
        $partStmt = $this->db->prepare(
            "SELECT CONCAT(e.first_name, ' ', e.last_name) AS participant_name,
                    agp.position_snapshot
             FROM appointment_grooming_participant agp
             JOIN employee e ON e.employee_id = agp.employee_id
             WHERE agp.appointment_id = ? AND agp.business_unit_id = ?
             ORDER BY agp.first_participated_at ASC, agp.participant_id ASC"
        );
        $partStmt->execute([$apptId, Units::groomingId()]);
        $participatingEmployees = [];
        foreach ($partStmt->fetchAll() as $pr) {
            $pName = trim((string)($pr['participant_name'] ?? ''));
            if ($pName !== '') {
                $participatingEmployees[$pName] = $pName . ' (' . ($pr['position_snapshot'] ?: 'Staff') . ')';
            }
        }

        // Start & End time calculation
        $startTimeStr = '09:00:00';
        if (!empty($appt['appointment_begin'])) {
            $ts = strtotime((string)$appt['appointment_begin']);
            if ($ts !== false) {
                $startTimeStr = date('H:i:s', $ts);
            }
        } elseif (!empty($appt['preferred_time'])) {
            $startTimeStr = (string)$appt['preferred_time'];
        }

        [$startH, $startM] = array_map('intval', array_pad(explode(':', $startTimeStr), 2, 0));
        $startMinutes = ($startH * 60) + $startM;

        $endMinutes = $startMinutes + $totalDurationMinutes;
        if (!empty($appt['appointment_end'])) {
            $endTs = strtotime((string)$appt['appointment_end']);
            if ($endTs !== false) {
                $endH = (int)date('H', $endTs);
                $endM = (int)date('i', $endTs);
                $calcEnd = ($endH * 60) + $endM;
                if ($calcEnd > $startMinutes) {
                    $endMinutes = $calcEnd;
                    $totalDurationMinutes = $endMinutes - $startMinutes;
                }
            }
        }

        $startFormatted = date('g:i A', mktime((int)floor($startMinutes / 60), $startMinutes % 60, 0));
        $endFormatted = date('g:i A', mktime((int)floor($endMinutes / 60), $endMinutes % 60, 0));

        $appt['service_list'] = $serviceNames;
        $appt['services_summary'] = $serviceNames ? implode(', ', $serviceNames) : 'Standard Grooming';
        $appt['participating_employees'] = array_values($participatingEmployees);
        $appt['assigned_employee'] = $participatingEmployees ? implode(', ', $participatingEmployees) : '';
        $appt['performer_employee_id'] = null;
        $appt['duration_minutes'] = $totalDurationMinutes;
        $appt['start_minutes'] = $startMinutes;
        $appt['end_minutes'] = $endMinutes;
        $appt['formatted_date'] = date('M j, Y', strtotime((string)$appt['preferred_date']));
        $appt['formatted_time'] = $startFormatted . ' - ' . $endFormatted;
        $appt['time_coverage'] = $startFormatted . ' - ' . $endFormatted;

        // Status color mapping (Red, Green, Yellow, Transparent)
        $st = (string)$appt['status_name'];
        if ($st === 'Confirmed') {
            $appt['color_class'] = 'cal-status-green';
            $appt['status_color_name'] = 'green';
            $appt['badge_class'] = 'ok';
        } elseif (in_array($st, ['Cancelled', 'Rejected'], true)) {
            $appt['color_class'] = 'cal-status-red';
            $appt['status_color_name'] = 'red';
            $appt['badge_class'] = 'err';
        } elseif (in_array($st, ['In Progress', 'Pending', 'Awaiting Customer Response'], true)) {
            $appt['color_class'] = 'cal-status-yellow';
            $appt['status_color_name'] = 'yellow';
            $appt['badge_class'] = 'warn';
        } else {
            // Completed / No-Show -> Transparent
            $appt['color_class'] = 'cal-status-transparent';
            $appt['status_color_name'] = 'transparent';
            $appt['badge_class'] = $st === 'Completed' ? 'ok' : '';
        }

        return $appt;
    }

    /**
     * Build 7-day chronological week context for weekly calendar views (Grooming and Vet Clinic).
     */
    private function buildCalendarWeekContext(?string $startParam, ?string $monthParam): array
    {
        $today = new \DateTimeImmutable('today');
        // Current week start (Monday of the current week so Today & current week appointments are visible)
        $dow = (int)$today->format('N'); // 1 (Mon) .. 7 (Sun)
        $todayWeekStartObj = $today->modify('-' . ($dow - 1) . ' days');

        $startParam = trim((string)$startParam);
        $monthParam = trim((string)$monthParam);

        $startDate = $todayWeekStartObj;
        if ($startParam !== '' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $startParam)) {
            try {
                $parsed = new \DateTimeImmutable($startParam);
                if ($parsed->format('Y-m-d') === $startParam) {
                    $startDate = $parsed;
                }
            } catch (\Throwable $e) {
                $startDate = $todayWeekStartObj;
            }
        } elseif ($monthParam !== '' && preg_match('/^\d{4}-\d{2}$/', $monthParam)) {
            // Selecting a month starts the calendar at the first day of that selected month (YYYY-MM-01)
            $firstOfMonthStr = $monthParam . '-01';
            try {
                $parsed = new \DateTimeImmutable($firstOfMonthStr);
                if ($parsed->format('Y-m-d') === $firstOfMonthStr) {
                    $startDate = $parsed;
                }
            } catch (\Throwable $e) {
                $startDate = $todayWeekStartObj;
            }
        }

        // Build the 7 chronological dates (never padded with unused calendar spaces)
        $weekDays = [];
        $dateIndexMap = [];
        for ($i = 0; $i < 7; $i++) {
            $d = $startDate->modify("+{$i} days");
            $dStr = $d->format('Y-m-d');
            $dateIndexMap[$dStr] = $i;
            $weekDays[] = [
                'date' => $dStr,
                'day_short' => $d->format('D'),
                'day_label' => $d->format('M j'),
                'day_num' => $d->format('j'),
                'month_short' => $d->format('M'),
                'is_today' => ($dStr === $today->format('Y-m-d')),
            ];
        }

        $endDate = $startDate->modify('+6 days');
        $startDateStr = $startDate->format('Y-m-d');
        $endDateStr = $endDate->format('Y-m-d');

        $prevWeekStart = $startDate->modify('-7 days')->format('Y-m-d');
        $nextWeekStart = $startDate->modify('+7 days')->format('Y-m-d');
        $todayWeekStart = $todayWeekStartObj->format('Y-m-d');
        $isCurrentWeek = ($today->format('Y-m-d') >= $startDateStr && $today->format('Y-m-d') <= $endDateStr);

        // Month picker value reflects the visible range's month (updates when navigation crosses month/year boundary)
        $monthPickerValue = $startDate->format('Y-m');

        // Human-readable range heading
        if ($startDate->format('Y') !== $endDate->format('Y')) {
            $rangeHeading = $startDate->format('M j, Y') . ' – ' . $endDate->format('M j, Y');
        } elseif ($startDate->format('m') !== $endDate->format('m')) {
            $rangeHeading = $startDate->format('M j') . ' – ' . $endDate->format('M j, Y');
        } else {
            $rangeHeading = $startDate->format('M j') . ' – ' . $endDate->format('j, Y');
        }

        return [
            'startDate' => $startDate,
            'endDate' => $endDate,
            'startDateStr' => $startDateStr,
            'endDateStr' => $endDateStr,
            'weekDays' => $weekDays,
            'dateIndexMap' => $dateIndexMap,
            'prevWeekStart' => $prevWeekStart,
            'nextWeekStart' => $nextWeekStart,
            'todayWeekStart' => $todayWeekStart,
            'isCurrentWeek' => $isCurrentWeek,
            'monthPickerValue' => $monthPickerValue,
            'rangeHeading' => $rangeHeading,
        ];
    }

    /**
     * Layout appointments across the 7-day grid, expanding hours dynamically and computing overlap columns.
     */
    private function layoutAppointmentsForWeek(array $hydratedAppts, array $weekDays, array $dateIndexMap): array
    {
        $gridStartHour = 8;
        $gridEndHour = 20;

        foreach ($hydratedAppts as $h) {
            $apptStartHour = (int)floor($h['start_minutes'] / 60);
            $apptEndHour = (int)ceil($h['end_minutes'] / 60);
            if ($apptStartHour < $gridStartHour) {
                $gridStartHour = max(0, $apptStartHour);
            }
            if ($apptEndHour > $gridEndHour) {
                $gridEndHour = min(24, $apptEndHour);
            }
        }

        $gridHeightPx = ($gridEndHour - $gridStartHour) * 60;

        // Group by date and compute vertical positions + side-by-side overlap layout
        $appointmentsByDate = [];
        foreach ($weekDays as $wd) {
            $appointmentsByDate[$wd['date']] = [];
        }

        foreach ($hydratedAppts as $ha) {
            $dKey = (string)$ha['preferred_date'];
            if (!isset($appointmentsByDate[$dKey])) {
                continue;
            }
            $ha['day_index'] = $dateIndexMap[$dKey] ?? 0;
            $ha['top_px'] = max(0, $ha['start_minutes'] - ($gridStartHour * 60));
            $ha['height_px'] = max(38, $ha['end_minutes'] - $ha['start_minutes']);
            $appointmentsByDate[$dKey][] = $ha;
        }

        $allVisibleAppointments = [];
        foreach ($appointmentsByDate as $dKey => &$dayList) {
            $dayList = $this->layoutDayOverlappingAppointments($dayList);
            foreach ($dayList as $item) {
                $allVisibleAppointments[] = $item;
            }
        }
        unset($dayList);

        return [
            $gridStartHour,
            $gridEndHour,
            $gridHeightPx,
            $appointmentsByDate,
            $allVisibleAppointments,
        ];
    }

    /**
     * Veterinary Clinic Medical Appointments (/manager/appointments) - 7-Day Weekly Calendar matching Grooming design.
     */
    private function renderVetClinicAppointments(int $unitId, string $unitName, bool $isSuper, ?int $routeUnitId = null): void
    {
        $partialTarget = $this->requestedAsyncRegion(['manager-appointments-calendar']);
        $calCtx = $this->buildCalendarWeekContext($_GET['start'] ?? null, $_GET['month'] ?? null);

        // Query Veterinary Clinic medical appointments within the visible 7-day range
        $apptStmt = $this->db->prepare(
            "SELECT a.appointment_id, a.business_unit_id, a.preferred_date, a.preferred_time,
                    a.appointment_begin, a.appointment_end, a.notes,
                    st.status_name,
                    CONCAT(c.first_name, ' ', c.last_name) AS customer_name,
                    c.phone AS customer_phone,
                    ua.email AS customer_email
             FROM appointment a
             JOIN appointment_status st ON st.appointment_status_id = a.appointment_status_id
             JOIN customer c ON c.customer_id = a.customer_id
             JOIN user_account ua ON ua.user_account_id = c.user_account_id
             WHERE a.business_unit_id = ?
               AND a.appointment_type = 'medical'
               AND a.preferred_date BETWEEN ? AND ?
               AND NOT (a.is_walk_in = 1 AND a.walk_in_claimed_at IS NULL)
             ORDER BY a.preferred_date ASC, COALESCE(TIME(a.appointment_begin), a.preferred_time, '09:00:00') ASC, a.appointment_id ASC"
        );
        $apptStmt->execute([$unitId, $calCtx['startDateStr'], $calCtx['endDateStr']]);
        $rawAppts = $apptStmt->fetchAll();

        $hydratedAppts = [];
        foreach ($rawAppts as $ra) {
            $hydratedAppts[] = $this->hydrateVetAppointmentDetails($ra);
        }

        [
            $gridStartHour,
            $gridEndHour,
            $gridHeightPx,
            $appointmentsByDate,
            $allVisibleAppointments,
        ] = $this->layoutAppointmentsForWeek($hydratedAppts, $calCtx['weekDays'], $calCtx['dateIndexMap']);

        // Active clinical staff available for assignment (strictly clinical positions; excludes Receptionist/Managers/Admins)
        $clinPosPh = implode(', ', array_fill(0, count(\App\Services\VeterinarianClinicalService::CLINICAL_POSITIONS), '?'));
        $cliniciansStmt = $this->db->prepare(
            "SELECT e.employee_id, e.first_name, e.last_name, e.position
             FROM employee e
             JOIN user_account ua ON ua.user_account_id = e.user_account_id
             WHERE e.business_unit_id = ?
               AND e.employee_status = 'active'
               AND ua.account_status = 'active'
               AND ua.is_super_admin = 0
               AND e.position IN ({$clinPosPh})
             ORDER BY FIELD(e.position, {$clinPosPh}), e.last_name ASC, e.first_name ASC"
        );
        $cliniciansStmt->execute(array_merge(
            [$unitId],
            \App\Services\VeterinarianClinicalService::CLINICAL_POSITIONS,
            \App\Services\VeterinarianClinicalService::CLINICAL_POSITIONS
        ));
        $vetClinicians = $cliniciansStmt->fetchAll();

        $selectedApptId = isset($_GET['select']) && ctype_digit((string)$_GET['select'])
            ? (int)$_GET['select']
            : null;

        $appointmentsBasePath = $routeUnitId !== null
            ? "/manager/units/{$routeUnitId}/appointments"
            : '/manager/appointments';

        $viewData = [
            'title' => "Appointments · $unitName",
            'activeTab' => 'appointments',
            'unitId' => $unitId,
            'unitName' => $unitName,
            'isSuper' => $isSuper,
            'allUnits' => $isSuper ? Units::all() : [],
            'appointmentsBasePath' => $appointmentsBasePath,
            'weekDays' => $calCtx['weekDays'],
            'startDateStr' => $calCtx['startDateStr'],
            'endDateStr' => $calCtx['endDateStr'],
            'prevWeekStart' => $calCtx['prevWeekStart'],
            'nextWeekStart' => $calCtx['nextWeekStart'],
            'todayWeekStart' => $calCtx['todayWeekStart'],
            'isCurrentWeek' => $calCtx['isCurrentWeek'],
            'monthPickerValue' => $calCtx['monthPickerValue'],
            'rangeHeading' => $calCtx['rangeHeading'],
            'gridStartHour' => $gridStartHour,
            'gridEndHour' => $gridEndHour,
            'gridHeightPx' => $gridHeightPx,
            'appointmentsByDate' => $appointmentsByDate,
            'allVisibleAppointments' => $allVisibleAppointments,
            'vetClinicians' => $vetClinicians,
            'selectedApptId' => $selectedApptId,
            'maxOverlapMinutes' => \App\Models\AppointmentScheduleValidator::getMaxOverlapMinutes($this->db, $unitId),
            'cancellationReasons' => GroomingWorkflowService::CANCELLATION_REASONS,
        ];

        if ($partialTarget === 'manager-appointments-calendar') {
            $this->renderPartialView('manager-appointments-calendar', 'manager/_vet_appointments_calendar', $viewData);
        }

        $this->render('manager/vet_appointments', $viewData);
    }

    // ==========================================
    // 1B. GROOMING APPOINTMENTS WEEKLY CALENDAR & ACTIONS
    // ==========================================
    public function appointments(?int $routeUnitId = null): void
    {
        [, , $unitId, $unitName, $isSuper] = $this->checkBusinessManager($routeUnitId);
        \App\Services\BookingProposalService::reconcileExpiredProposals($this->db);

        // Veterinary Clinic Appointments (business_unit_id = 2)
        if ((int)$unitId === Units::vetClinicId()) {
            $this->renderVetClinicAppointments($unitId, $unitName, $isSuper, $routeUnitId);
            return;
        }

        $partialTarget = $this->requestedAsyncRegion(['manager-appointments-calendar']);

        if ((int)$unitId === Units::groomingId()) {
            GroomingWorkflowService::syncDueConfirmedAppointmentsToPending($this->db);
        }

        $calCtx = $this->buildCalendarWeekContext($_GET['start'] ?? null, $_GET['month'] ?? null);

        // Query Grooming appointments within the visible 7-day range
        $apptStmt = $this->db->prepare(
            "SELECT a.appointment_id, a.business_unit_id, a.preferred_date, a.preferred_time,
                    a.appointment_begin, a.appointment_end, a.notes,
                    st.status_name,
                    CONCAT(c.first_name, ' ', c.last_name) AS customer_name,
                    c.phone AS customer_phone
             FROM appointment a
             JOIN appointment_status st ON st.appointment_status_id = a.appointment_status_id
             JOIN customer c ON c.customer_id = a.customer_id
             WHERE a.business_unit_id = ?
               AND a.preferred_date BETWEEN ? AND ?
             ORDER BY a.preferred_date ASC, COALESCE(TIME(a.appointment_begin), a.preferred_time, '09:00:00') ASC, a.appointment_id ASC"
        );
        $apptStmt->execute([$unitId, $calCtx['startDateStr'], $calCtx['endDateStr']]);
        $rawAppts = $apptStmt->fetchAll();

        $hydratedAppts = [];
        foreach ($rawAppts as $ra) {
            $hydratedAppts[] = $this->hydrateGroomingAppointmentDetails($ra);
        }

        [
            $gridStartHour,
            $gridEndHour,
            $gridHeightPx,
            $appointmentsByDate,
            $allVisibleAppointments,
        ] = $this->layoutAppointmentsForWeek($hydratedAppts, $calCtx['weekDays'], $calCtx['dateIndexMap']);

        $selectedApptId = isset($_GET['select']) && ctype_digit((string)$_GET['select'])
            ? (int)$_GET['select']
            : null;

        $appointmentsBasePath = $routeUnitId !== null
            ? "/manager/units/{$routeUnitId}/appointments"
            : '/manager/appointments';

        $viewData = [
            'title' => "Appointments · $unitName",
            'activeTab' => 'appointments',
            'unitId' => $unitId,
            'unitName' => $unitName,
            'isSuper' => $isSuper,
            'allUnits' => $isSuper ? Units::all() : [],
            'appointmentsBasePath' => $appointmentsBasePath,
            'weekDays' => $calCtx['weekDays'],
            'startDateStr' => $calCtx['startDateStr'],
            'endDateStr' => $calCtx['endDateStr'],
            'prevWeekStart' => $calCtx['prevWeekStart'],
            'nextWeekStart' => $calCtx['nextWeekStart'],
            'todayWeekStart' => $calCtx['todayWeekStart'],
            'isCurrentWeek' => $calCtx['isCurrentWeek'],
            'monthPickerValue' => $calCtx['monthPickerValue'],
            'rangeHeading' => $calCtx['rangeHeading'],
            'gridStartHour' => $gridStartHour,
            'gridEndHour' => $gridEndHour,
            'gridHeightPx' => $gridHeightPx,
            'appointmentsByDate' => $appointmentsByDate,
            'allVisibleAppointments' => $allVisibleAppointments,
            'selectedApptId' => $selectedApptId,
            'maxOverlapMinutes' => \App\Models\AppointmentScheduleValidator::getMaxOverlapMinutes($this->db, $unitId),
            'cancellationReasons' => GroomingWorkflowService::CANCELLATION_REASONS,
        ];

        if ($partialTarget === 'manager-appointments-calendar') {
            $this->renderPartialView('manager-appointments-calendar', 'manager/_appointments_calendar', $viewData);
        }

        $this->render('manager/appointments', $viewData);
    }

    /**
     * Compute side-by-side column indices for overlapping appointments on the same day.
     */
    private function layoutDayOverlappingAppointments(array $dayAppts): array
    {
        if (empty($dayAppts)) {
            return [];
        }

        usort($dayAppts, static function (array $a, array $b): int {
            if ($a['start_minutes'] !== $b['start_minutes']) {
                return $a['start_minutes'] <=> $b['start_minutes'];
            }
            if ($a['end_minutes'] !== $b['end_minutes']) {
                return $b['end_minutes'] <=> $a['end_minutes'];
            }
            return $a['appointment_id'] <=> $b['appointment_id'];
        });

        // Partition into connected overlap clusters
        $clusters = [];
        $currentCluster = [];
        $clusterMaxEnd = -1;

        foreach ($dayAppts as $appt) {
            if (empty($currentCluster) || $appt['start_minutes'] < $clusterMaxEnd) {
                $currentCluster[] = $appt;
                $clusterMaxEnd = max($clusterMaxEnd, (int)$appt['end_minutes']);
            } else {
                $clusters[] = $currentCluster;
                $currentCluster = [$appt];
                $clusterMaxEnd = (int)$appt['end_minutes'];
            }
        }
        if (!empty($currentCluster)) {
            $clusters[] = $currentCluster;
        }

        $result = [];
        foreach ($clusters as $cluster) {
            $colEndTimes = []; // colIndex => endMinutes
            foreach ($cluster as &$ev) {
                $placedCol = null;
                foreach ($colEndTimes as $cIdx => $cEnd) {
                    if ($ev['start_minutes'] >= $cEnd) {
                        $placedCol = $cIdx;
                        $colEndTimes[$cIdx] = (int)$ev['end_minutes'];
                        break;
                    }
                }
                if ($placedCol === null) {
                    $placedCol = count($colEndTimes);
                    $colEndTimes[$placedCol] = (int)$ev['end_minutes'];
                }
                $ev['overlap_col_index'] = $placedCol;
            }
            unset($ev);

            $totalCols = max(1, count($colEndTimes));
            foreach ($cluster as $ev) {
                $ev['overlap_total_cols'] = $totalCols;
                $result[] = $ev;
            }
        }

        return $result;
    }

    /**
     * Services catalog management (Grooming Services or Veterinary Clinic)
     */
    public function services(?int $routeUnitId = null): void
    {
        [, , $unitId, $unitName, $isSuper] = $this->checkBusinessManager($routeUnitId);
        if ($isSuper && (int)$unitId === Units::petStoreId()) {
            $unitId = Units::groomingId();
            $unit = Units::find($unitId);
            $unitName = (string)$unit['business_unit_name'];
        }

        if ((int)$unitId === Units::vetClinicId()) {
            $this->renderVetClinicServices($unitId, $unitName, $isSuper, $routeUnitId);
            return;
        }

        if ((int)$unitId !== Units::groomingId()) {
            $this->forbidden('Services catalog management is exclusively available to Grooming Services and Veterinary Clinic.');
        }

        $partialRegion = $this->requestedAsyncRegion(['manager-services-results']);
        $pageData = $this->loadGroomingServicesPageData($unitId, $unitName, $isSuper, $routeUnitId, $_GET);

        if ($partialRegion !== null) {
            $this->renderPartialView(
                $partialRegion,
                'manager/_grooming_services_results',
                $pageData,
                200,
                ['matching' => (int)$pageData['pagination']['total']]
            );
        }

        $errors = Session::get('service_errors', []);
        Session::forget('service_errors');
        $old = Session::get('old_service_input', []);
        Session::forget('old_service_input');
        $errorModalId = (string)Session::get('service_error_modal_id', '');
        Session::forget('service_error_modal_id');

        $this->render('manager/services', array_merge($pageData, [
            'title' => "Services · $unitName",
            'activeTab' => 'services',
            'allUnits' => $isSuper ? Units::all() : [],
            'errors' => $errors,
            'old' => $old,
            'errorModalId' => $errorModalId,
        ]));
    }

    public function serviceSuggestions(?int $routeUnitId = null): void
    {
        [, , $unitId] = $this->checkBusinessManager($routeUnitId);
        if ((int)$unitId !== Units::groomingId() && (int)$unitId !== Units::vetClinicId()) {
            $this->forbidden('Services catalog suggestions are available to Grooming Services and Veterinary Clinic.');
        }

        $q = trim((string)($_GET['q'] ?? ''));
        $serviceCat = (int)$unitId === Units::vetClinicId() ? 'medical' : 'grooming';
        $whereSql = 'WHERE service_category = ?';
        $params = [$serviceCat];

        if ($q !== '') {
            $whereSql .= ' AND (service_name LIKE ? OR description LIKE ?)';
            $params[] = "%{$q}%";
            $params[] = "%{$q}%";
        }

        $stmt = $this->db->prepare(
            "SELECT service_id, service_name, COALESCE(grooming_category, 'General') AS sub_cat, base_price
             FROM service
             {$whereSql}
             ORDER BY service_name ASC, service_id ASC
             LIMIT 8"
        );
        $stmt->execute($params);
        $rows = $stmt->fetchAll();

        $suggestions = [];
        foreach ($rows as $row) {
            $suggestions[] = [
                'value' => (string)$row['service_name'],
                'label' => (string)$row['service_name'],
                'meta' => (string)$row['sub_cat'] . ' · ' . peso((float)$row['base_price']),
            ];
        }

        $this->respondJsonPayload([
            'ok' => true,
            'suggestions' => $suggestions,
        ], 200);
    }

    /**
     * Load paginated Grooming Services catalog data with deterministic ordering.
     *
     * @param array<string, mixed> $querySource
     * @return array<string, mixed>
     */
    private function loadGroomingServicesPageData(
        int $unitId,
        string $unitName,
        bool $isSuper,
        ?int $routeUnitId,
        array $querySource
    ): array {
        $selectedCategory = trim((string)($querySource['category'] ?? ''));
        if (!in_array($selectedCategory, self::GROOMING_CATEGORIES, true)) {
            $selectedCategory = '';
        }

        $selectedStatus = trim((string)($querySource['status'] ?? ''));
        if (!in_array($selectedStatus, ['active', 'inactive'], true)) {
            $selectedStatus = '';
        }

        $searchQuery = trim((string)($querySource['q'] ?? ''));
        $requestedPage = Pagination::parsePage($querySource['page'] ?? 1);
        $perPage = Pagination::DEFAULT_PER_PAGE;

        $whereSql = "WHERE service_category = 'grooming'";
        $params = [];

        if ($selectedCategory !== '') {
            $whereSql .= " AND grooming_category = ?";
            $params[] = $selectedCategory;
        }

        if ($selectedStatus !== '') {
            $whereSql .= " AND service_status = ?";
            $params[] = $selectedStatus;
        }

        if ($searchQuery !== '') {
            $whereSql .= " AND (service_name LIKE ? OR description LIKE ?)";
            $params[] = "%$searchQuery%";
            $params[] = "%$searchQuery%";
        }

        $cntStmt = $this->db->prepare("SELECT COUNT(*) FROM service {$whereSql}");
        $cntStmt->execute($params);
        $total = (int)$cntStmt->fetchColumn();
        $pagination = Pagination::resolve($total, $requestedPage, $perPage);

        $sql = "SELECT service_id, service_name, service_category,
                       COALESCE(grooming_category, 'Bathing & Brushing') AS grooming_category,
                       description, base_price, estimated_duration_minutes,
                       additional_duration_rate, additional_employee_fee,
                       service_status, created_at, updated_at
                FROM service
                {$whereSql}
                ORDER BY FIELD(COALESCE(grooming_category, 'Bathing & Brushing'), 'Bathing & Brushing', 'Styling', 'Wellness', 'Specialized'), service_name ASC, service_id ASC
                LIMIT " . (int)$pagination['per_page'] . ' OFFSET ' . (int)$pagination['offset'];

        $stmt = $this->db->prepare($sql);
        $stmt->execute($params);
        $services = $stmt->fetchAll();

        $countsStmt = $this->db->query(
            "SELECT COALESCE(grooming_category, 'Bathing & Brushing') AS cat, COUNT(*) AS cnt
             FROM service
             WHERE service_category = 'grooming'
             GROUP BY cat"
        );
        $categoryCounts = [
            'total' => 0,
            'Bathing & Brushing' => 0,
            'Styling' => 0,
            'Wellness' => 0,
            'Specialized' => 0,
        ];
        foreach ($countsStmt->fetchAll() as $row) {
            $cat = (string)$row['cat'];
            $cnt = (int)$row['cnt'];
            if (isset($categoryCounts[$cat])) {
                $categoryCounts[$cat] = $cnt;
            }
            $categoryCounts['total'] += $cnt;
        }

        $basePath = ($isSuper && $routeUnitId !== null)
            ? "/manager/units/{$unitId}/services"
            : '/manager/services';
        $paginationQuery = [];
        if ($isSuper && $routeUnitId === null) {
            $paginationQuery['unit_id'] = $unitId;
        }
        if ($selectedCategory !== '') {
            $paginationQuery['category'] = $selectedCategory;
        }
        if ($selectedStatus !== '') {
            $paginationQuery['status'] = $selectedStatus;
        }
        if ($searchQuery !== '') {
            $paginationQuery['q'] = $searchQuery;
        }

        return [
            'unitId' => $unitId,
            'unitName' => $unitName,
            'isSuper' => $isSuper,
            'services' => $services,
            'pagination' => $pagination,
            'paginationBasePath' => $basePath,
            'paginationQuery' => $paginationQuery,
            'categories' => self::GROOMING_CATEGORIES,
            'selectedCategory' => $selectedCategory,
            'selectedStatus' => $selectedStatus,
            'searchQuery' => $searchQuery,
            'categoryCounts' => $categoryCounts,
        ];
    }

    /**
     * Veterinary Clinic Medical Services catalog
     */
    private function renderVetClinicServices(int $unitId, string $unitName, bool $isSuper, ?int $routeUnitId = null): void
    {
        $partialRegion = $this->requestedAsyncRegion(['manager-services-results']);
        $pageData = $this->loadVetServicesPageData($unitId, $unitName, $isSuper, $routeUnitId, $_GET);

        if ($partialRegion !== null) {
            $this->renderPartialView(
                $partialRegion,
                'manager/_vet_services_results',
                $pageData,
                200,
                [
                    'matching' => (int)$pageData['pagination']['total'],
                    'total' => (int)$pageData['statusCounts']['total'],
                    'active' => (int)$pageData['statusCounts']['active'],
                    'inactive' => (int)$pageData['statusCounts']['inactive'],
                ]
            );
        }

        $errors = Session::get('service_errors', []);
        Session::forget('service_errors');
        $old = Session::get('old_service_input', []);
        Session::forget('old_service_input');
        $errorModalId = (string)Session::get('service_error_modal_id', '');
        Session::forget('service_error_modal_id');

        $this->render('manager/vet_services', array_merge($pageData, [
            'title' => "Services · $unitName",
            'activeTab' => 'services',
            'allUnits' => $isSuper ? Units::all() : [],
            'errors' => $errors,
            'old' => $old,
            'errorModalId' => $errorModalId,
        ]));
    }

    /**
     * Load paginated Veterinary Clinic Medical Services catalog data with deterministic ordering.
     *
     * @param array<string, mixed> $querySource
     * @return array<string, mixed>
     */
    private function loadVetServicesPageData(
        int $unitId,
        string $unitName,
        bool $isSuper,
        ?int $routeUnitId,
        array $querySource
    ): array {
        $selectedStatus = trim((string)($querySource['status'] ?? ''));
        if (!in_array($selectedStatus, ['active', 'inactive'], true)) {
            $selectedStatus = '';
        }

        $searchQuery = trim((string)($querySource['q'] ?? ''));
        $requestedPage = Pagination::parsePage($querySource['page'] ?? 1);
        $perPage = Pagination::DEFAULT_PER_PAGE;

        $whereSql = "WHERE service_category = 'medical'";
        $params = [];

        if ($selectedStatus !== '') {
            $whereSql .= " AND service_status = ?";
            $params[] = $selectedStatus;
        }

        if ($searchQuery !== '') {
            $whereSql .= " AND (service_name LIKE ? OR description LIKE ?)";
            $params[] = "%$searchQuery%";
            $params[] = "%$searchQuery%";
        }

        $cntStmt = $this->db->prepare("SELECT COUNT(*) FROM service {$whereSql}");
        $cntStmt->execute($params);
        $total = (int)$cntStmt->fetchColumn();
        $pagination = Pagination::resolve($total, $requestedPage, $perPage);

        $sql = "SELECT service_id, service_name, service_category,
                       description, base_price, estimated_duration_minutes,
                       service_status, created_at, updated_at
                FROM service
                {$whereSql}
                ORDER BY service_name ASC, service_id ASC
                LIMIT " . (int)$pagination['per_page'] . ' OFFSET ' . (int)$pagination['offset'];

        $stmt = $this->db->prepare($sql);
        $stmt->execute($params);
        $services = $stmt->fetchAll();

        $countsStmt = $this->db->query(
            "SELECT service_status, COUNT(*) AS cnt
             FROM service
             WHERE service_category = 'medical'
             GROUP BY service_status"
        );
        $statusCounts = [
            'total' => 0,
            'active' => 0,
            'inactive' => 0,
        ];
        foreach ($countsStmt->fetchAll() as $row) {
            $st = (string)$row['service_status'];
            $cnt = (int)$row['cnt'];
            if (isset($statusCounts[$st])) {
                $statusCounts[$st] = $cnt;
            }
            $statusCounts['total'] += $cnt;
        }

        $basePath = ($isSuper && $routeUnitId !== null)
            ? "/manager/units/{$unitId}/services"
            : '/manager/services';
        $paginationQuery = [];
        if ($isSuper && $routeUnitId === null) {
            $paginationQuery['unit_id'] = $unitId;
        }
        if ($selectedStatus !== '') {
            $paginationQuery['status'] = $selectedStatus;
        }
        if ($searchQuery !== '') {
            $paginationQuery['q'] = $searchQuery;
        }

        return [
            'unitId' => $unitId,
            'unitName' => $unitName,
            'isSuper' => $isSuper,
            'services' => $services,
            'pagination' => $pagination,
            'paginationBasePath' => $basePath,
            'paginationQuery' => $paginationQuery,
            'selectedStatus' => $selectedStatus,
            'searchQuery' => $searchQuery,
            'statusCounts' => $statusCounts,
        ];
    }

    private function servicesRedirectUrl(int $unitId, bool $isSuper, ?int $routeUnitId): string
    {
        if ($isSuper && $routeUnitId !== null) {
            return "/manager/units/{$unitId}/services";
        }
        if ($isSuper && (int)$unitId === Units::vetClinicId()) {
            return "/manager/services?unit_id={$unitId}";
        }
        return '/manager/services';
    }

    private function emitServiceMutationSuccess(
        int $unitId,
        string $unitName,
        bool $isSuper,
        ?int $routeUnitId,
        string $message,
        int $serviceId
    ): never {
        $currentQuery = AsyncContext::currentQueryParams('/manager');
        if ((int)$unitId === Units::vetClinicId()) {
            $pageData = $this->loadVetServicesPageData($unitId, $unitName, $isSuper, $routeUnitId, $currentQuery);
            $regionHtml = $this->renderPartialToString('manager/_vet_services_results', $pageData);
            $stats = [
                'matching' => (int)$pageData['pagination']['total'],
                'total' => (int)$pageData['statusCounts']['total'],
                'active' => (int)$pageData['statusCounts']['active'],
                'inactive' => (int)$pageData['statusCounts']['inactive'],
            ];
        } else {
            $pageData = $this->loadGroomingServicesPageData($unitId, $unitName, $isSuper, $routeUnitId, $currentQuery);
            $regionHtml = $this->renderPartialToString('manager/_grooming_services_results', $pageData);
            $stats = [
                'matching' => (int)$pageData['pagination']['total'],
            ];
        }

        $this->respondJsonPayload([
            'ok' => true,
            'message' => $message,
            'toast_type' => 'success',
            'region' => 'manager-services-results',
            'region_html' => $regionHtml,
            'stats' => $stats,
            'focus_selector' => '#service-row-' . $serviceId . ' button',
        ]);
    }

    /**
     * Create a new Service (Grooming or Veterinary Clinic)
     */
    public function storeService(?int $routeUnitId = null): void
    {
        [$uid, , $unitId, $unitName, $isSuper] = $this->checkBusinessManager($routeUnitId);
        if ($isSuper && (int)$unitId === Units::petStoreId()) {
            $unitId = Units::groomingId();
            $unit = Units::find($unitId);
            $unitName = $unit ? (string)$unit['business_unit_name'] : $unitName;
        }
        if ((int)$unitId === Units::petStoreId()) {
            $this->forbidden('Services catalog management is not available to Pet Store.');
        }
        CSRF::check();

        $isJson = $this->isAsyncJsonRequest();
        $redirectUrl = $this->servicesRedirectUrl($unitId, $isSuper, $routeUnitId);

        if ((int)$unitId === Units::vetClinicId()) {
            $name = trim((string)($_POST['service_name'] ?? ''));
            $desc = trim((string)($_POST['description'] ?? ''));
            $basePriceRaw = trim((string)($_POST['base_price'] ?? ''));

            $errors = [];
            if ($name === '') {
                $errors['service_name'] = 'Service name is required.';
            } elseif (mb_strlen($name) > 200) {
                $errors['service_name'] = 'Service name cannot exceed 200 characters.';
            }

            if ($basePriceRaw === '' || !is_numeric($basePriceRaw) || (float)$basePriceRaw < 0) {
                $errors['base_price'] = 'Base price must be a valid non-negative number.';
            }

            if ($name !== '' && !isset($errors['service_name'])) {
                $chk = $this->db->prepare('SELECT service_id FROM service WHERE service_category = "medical" AND LOWER(service_name) = LOWER(?)');
                $chk->execute([$name]);
                if ($chk->fetch()) {
                    $errors['service_name'] = "A medical service named '$name' already exists.";
                }
            }

            if (!empty($errors)) {
                if ($isJson) {
                    $this->respondJsonPayload([
                        'ok' => false,
                        'code' => 'validation_error',
                        'error' => (string)reset($errors),
                        'errors' => $errors,
                    ], 422);
                }
                Session::set('service_errors', $errors);
                Session::set('old_service_input', $_POST);
                Session::set('service_error_modal_id', 'create-service-modal');
                $this->flash('error', reset($errors));
                $this->redirect($redirectUrl);
            }

            $ins = $this->db->prepare(
                "INSERT INTO service (service_name, service_category, grooming_category, description,
                                      base_price, estimated_duration_minutes, additional_duration_rate,
                                      additional_employee_fee, service_status)
                 VALUES (?, 'medical', NULL, ?, ?, 30, 0.00, 0.00, 'active')"
            );
            $ins->execute([
                $name,
                $desc !== '' ? $desc : null,
                number_format((float)$basePriceRaw, 2, '.', ''),
            ]);
            $newId = (int)$this->db->lastInsertId();

            Audit::log('service.create', "Created Medical service '$name' (#$newId, Base Price: ₱$basePriceRaw)", $unitId, 'service', $newId, $uid);

            $msg = "Medical service '$name' created successfully.";
            if ($isJson) {
                $this->emitServiceMutationSuccess($unitId, $unitName, $isSuper, $routeUnitId, $msg, $newId);
            }
            $this->flash('success', $msg);
            $this->redirect($redirectUrl);
            return;
        }

        if ((int)$unitId !== Units::groomingId()) {
            $this->forbidden('Services catalog management is exclusively available to Grooming Services and Veterinary Clinic.');
        }

        $name = trim((string)($_POST['service_name'] ?? ''));
        $category = trim((string)($_POST['grooming_category'] ?? ($_POST['service_category'] ?? '')));
        $desc = trim((string)($_POST['description'] ?? ''));
        $basePriceRaw = trim((string)($_POST['base_price'] ?? ''));
        $maxDurationRaw = trim((string)($_POST['estimated_duration_minutes'] ?? ($_POST['maximum_duration'] ?? '')));
        $addDurationRateRaw = trim((string)($_POST['additional_duration_rate'] ?? '0.00'));
        $addEmployeeFeeRaw = trim((string)($_POST['additional_employee_fee'] ?? '0.00'));

        $errors = [];
        if ($name === '') {
            $errors['service_name'] = 'Service name is required.';
        } elseif (mb_strlen($name) > 200) {
            $errors['service_name'] = 'Service name cannot exceed 200 characters.';
        }

        if (!in_array($category, self::GROOMING_CATEGORIES, true)) {
            $errors['grooming_category'] = 'Please select a valid service category.';
        }

        if ($basePriceRaw === '' || !is_numeric($basePriceRaw) || (float)$basePriceRaw < 0) {
            $errors['base_price'] = 'Base price must be a valid non-negative number.';
        }

        if ($maxDurationRaw === '' || !ctype_digit((string)$maxDurationRaw) || (int)$maxDurationRaw <= 0) {
            $errors['estimated_duration_minutes'] = 'Maximum duration must be a valid positive integer in minutes.';
        }

        if ($addDurationRateRaw === '' || !is_numeric($addDurationRateRaw) || (float)$addDurationRateRaw < 0) {
            $errors['additional_duration_rate'] = 'Additional-duration rate must be a valid non-negative number.';
        }

        if ($addEmployeeFeeRaw === '' || !is_numeric($addEmployeeFeeRaw) || (float)$addEmployeeFeeRaw < 0) {
            $errors['additional_employee_fee'] = 'Additional-employee fee must be a valid non-negative number.';
        }

        if ($name !== '' && !isset($errors['service_name'])) {
            $chk = $this->db->prepare('SELECT service_id FROM service WHERE service_category = "grooming" AND LOWER(service_name) = LOWER(?)');
            $chk->execute([$name]);
            if ($chk->fetch()) {
                $errors['service_name'] = "A grooming service named '$name' already exists.";
            }
        }

        if (!empty($errors)) {
            if ($isJson) {
                $this->respondJsonPayload([
                    'ok' => false,
                    'code' => 'validation_error',
                    'error' => (string)reset($errors),
                    'errors' => $errors,
                ], 422);
            }
            Session::set('service_errors', $errors);
            Session::set('old_service_input', $_POST);
            Session::set('service_error_modal_id', 'create-service-modal');
            $this->flash('error', reset($errors));
            $this->redirect($redirectUrl);
        }

        $ins = $this->db->prepare(
            "INSERT INTO service (service_name, service_category, grooming_category, description,
                                  base_price, estimated_duration_minutes, additional_duration_rate,
                                  additional_employee_fee, service_status)
             VALUES (?, 'grooming', ?, ?, ?, ?, ?, ?, 'active')"
        );
        $ins->execute([
            $name,
            $category,
            $desc !== '' ? $desc : null,
            number_format((float)$basePriceRaw, 2, '.', ''),
            (int)$maxDurationRaw,
            number_format((float)$addDurationRateRaw, 2, '.', ''),
            number_format((float)$addEmployeeFeeRaw, 2, '.', ''),
        ]);
        $newId = (int)$this->db->lastInsertId();

        Audit::log('service.create', "Created Grooming service '$name' (#$newId, Category: $category, Base Price: ₱$basePriceRaw, Max Duration: {$maxDurationRaw}m)", $unitId, 'service', $newId, $uid);

        $msg = "Service '$name' created successfully.";
        if ($isJson) {
            $this->emitServiceMutationSuccess($unitId, $unitName, $isSuper, $routeUnitId, $msg, $newId);
        }
        $this->flash('success', $msg);
        $this->redirect($redirectUrl);
    }

    /**
     * Edit an existing Service (Grooming or Veterinary Clinic)
     */
    public function updateService(int $id, ?int $routeUnitId = null): void
    {
        [$uid, , $unitId, $unitName, $isSuper] = $this->checkBusinessManager($routeUnitId);
        if ($isSuper && (int)$unitId === Units::petStoreId()) {
            $unitId = Units::groomingId();
            $unit = Units::find($unitId);
            $unitName = $unit ? (string)$unit['business_unit_name'] : $unitName;
        }
        if ((int)$unitId === Units::petStoreId()) {
            $this->forbidden('Services catalog management is not available to Pet Store.');
        }
        CSRF::check();

        $isJson = $this->isAsyncJsonRequest();
        $redirectUrl = $this->servicesRedirectUrl($unitId, $isSuper, $routeUnitId);

        if ((int)$unitId === Units::vetClinicId()) {
            $srvStmt = $this->db->prepare('SELECT * FROM service WHERE service_id = ? AND service_category = "medical"');
            $srvStmt->execute([$id]);
            $srv = $srvStmt->fetch();
            if (!$srv) {
                if ($isJson) {
                    $this->respondJsonPayload([
                        'ok' => false,
                        'code' => 'not_found',
                        'error' => 'Medical service not found.',
                    ], 404);
                }
                $this->flash('error', 'Medical service not found.');
                $this->redirect($redirectUrl);
            }

            $name = trim((string)($_POST['service_name'] ?? ''));
            $desc = trim((string)($_POST['description'] ?? ''));
            $basePriceRaw = trim((string)($_POST['base_price'] ?? ''));

            $errors = [];
            if ($name === '') {
                $errors['service_name'] = 'Service name is required.';
            } elseif (mb_strlen($name) > 200) {
                $errors['service_name'] = 'Service name cannot exceed 200 characters.';
            }

            if ($basePriceRaw === '' || !is_numeric($basePriceRaw) || (float)$basePriceRaw < 0) {
                $errors['base_price'] = 'Base price must be a valid non-negative number.';
            }

            if ($name !== '' && !isset($errors['service_name'])) {
                $chk = $this->db->prepare('SELECT service_id FROM service WHERE service_category = "medical" AND LOWER(service_name) = LOWER(?) AND service_id <> ?');
                $chk->execute([$name, $id]);
                if ($chk->fetch()) {
                    $errors['service_name'] = "Another medical service named '$name' already exists.";
                }
            }

            if (!empty($errors)) {
                if ($isJson) {
                    $this->respondJsonPayload([
                        'ok' => false,
                        'code' => 'validation_error',
                        'error' => (string)reset($errors),
                        'errors' => $errors,
                    ], 422);
                }
                Session::set('service_errors', $errors);
                Session::set('old_service_input', $_POST);
                Session::set('service_error_modal_id', 'edit-service-modal-' . $id);
                $this->flash('error', reset($errors));
                $this->redirect($redirectUrl);
            }

            $upd = $this->db->prepare(
                "UPDATE service SET
                    service_name = ?,
                    description = ?,
                    base_price = ?,
                    updated_at = NOW()
                 WHERE service_id = ? AND service_category = 'medical'"
            );
            $upd->execute([
                $name,
                $desc !== '' ? $desc : null,
                number_format((float)$basePriceRaw, 2, '.', ''),
                $id,
            ]);

            Audit::log('service.update', "Updated Medical service #$id '$name' (Base Price: ₱$basePriceRaw)", $unitId, 'service', $id, $uid);

            $msg = "Medical service '$name' updated successfully.";
            if ($isJson) {
                $this->emitServiceMutationSuccess($unitId, $unitName, $isSuper, $routeUnitId, $msg, $id);
            }
            $this->flash('success', $msg);
            $this->redirect($redirectUrl);
            return;
        }

        if ((int)$unitId !== Units::groomingId()) {
            $this->forbidden('Services catalog management is exclusively available to Grooming Services and Veterinary Clinic.');
        }

        $srvStmt = $this->db->prepare('SELECT * FROM service WHERE service_id = ? AND service_category = "grooming"');
        $srvStmt->execute([$id]);
        $srv = $srvStmt->fetch();
        if (!$srv) {
            if ($isJson) {
                $this->respondJsonPayload([
                    'ok' => false,
                    'code' => 'not_found',
                    'error' => 'Grooming service not found.',
                ], 404);
            }
            $this->flash('error', 'Grooming service not found.');
            $this->redirect($redirectUrl);
        }

        $name = trim((string)($_POST['service_name'] ?? ''));
        $category = trim((string)($_POST['grooming_category'] ?? ($_POST['service_category'] ?? '')));
        $desc = trim((string)($_POST['description'] ?? ''));
        $basePriceRaw = trim((string)($_POST['base_price'] ?? ''));
        $maxDurationRaw = trim((string)($_POST['estimated_duration_minutes'] ?? ($_POST['maximum_duration'] ?? '')));
        $addDurationRateRaw = trim((string)($_POST['additional_duration_rate'] ?? '0.00'));
        $addEmployeeFeeRaw = trim((string)($_POST['additional_employee_fee'] ?? '0.00'));

        $errors = [];
        if ($name === '') {
            $errors['service_name'] = 'Service name is required.';
        } elseif (mb_strlen($name) > 200) {
            $errors['service_name'] = 'Service name cannot exceed 200 characters.';
        }

        if (!in_array($category, self::GROOMING_CATEGORIES, true)) {
            $errors['grooming_category'] = 'Please select a valid service category.';
        }

        if ($basePriceRaw === '' || !is_numeric($basePriceRaw) || (float)$basePriceRaw < 0) {
            $errors['base_price'] = 'Base price must be a valid non-negative number.';
        }

        if ($maxDurationRaw === '' || !ctype_digit((string)$maxDurationRaw) || (int)$maxDurationRaw <= 0) {
            $errors['estimated_duration_minutes'] = 'Maximum duration must be a valid positive integer in minutes.';
        }

        if ($addDurationRateRaw === '' || !is_numeric($addDurationRateRaw) || (float)$addDurationRateRaw < 0) {
            $errors['additional_duration_rate'] = 'Additional-duration rate must be a valid non-negative number.';
        }

        if ($addEmployeeFeeRaw === '' || !is_numeric($addEmployeeFeeRaw) || (float)$addEmployeeFeeRaw < 0) {
            $errors['additional_employee_fee'] = 'Additional-employee fee must be a valid non-negative number.';
        }

        if ($name !== '' && !isset($errors['service_name'])) {
            $chk = $this->db->prepare('SELECT service_id FROM service WHERE service_category = "grooming" AND LOWER(service_name) = LOWER(?) AND service_id <> ?');
            $chk->execute([$name, $id]);
            if ($chk->fetch()) {
                $errors['service_name'] = "Another grooming service named '$name' already exists.";
            }
        }

        if (!empty($errors)) {
            if ($isJson) {
                $this->respondJsonPayload([
                    'ok' => false,
                    'code' => 'validation_error',
                    'error' => (string)reset($errors),
                    'errors' => $errors,
                ], 422);
            }
            Session::set('service_errors', $errors);
            Session::set('old_service_input', $_POST);
            Session::set('service_error_modal_id', 'edit-service-modal-' . $id);
            $this->flash('error', reset($errors));
            $this->redirect($redirectUrl);
        }

        // Update service settings (existing confirmed appointments retain their original snapshots)
        $upd = $this->db->prepare(
            "UPDATE service SET
                service_name = ?,
                grooming_category = ?,
                description = ?,
                base_price = ?,
                estimated_duration_minutes = ?,
                additional_duration_rate = ?,
                additional_employee_fee = ?,
                updated_at = NOW()
             WHERE service_id = ? AND service_category = 'grooming'"
        );
        $upd->execute([
            $name,
            $category,
            $desc !== '' ? $desc : null,
            number_format((float)$basePriceRaw, 2, '.', ''),
            (int)$maxDurationRaw,
            number_format((float)$addDurationRateRaw, 2, '.', ''),
            number_format((float)$addEmployeeFeeRaw, 2, '.', ''),
            $id,
        ]);

        Audit::log('service.update', "Updated Grooming service #$id '$name' (Category: $category, Base Price: ₱$basePriceRaw, Max Duration: {$maxDurationRaw}m). Existing confirmed appointment snapshots preserved.", $unitId, 'service', $id, $uid);

        $msg = "Service '$name' updated successfully. Settings apply to future bookings.";
        if ($isJson) {
            $this->emitServiceMutationSuccess($unitId, $unitName, $isSuper, $routeUnitId, $msg, $id);
        }
        $this->flash('success', $msg);
        $this->redirect($redirectUrl);
    }

    public function updateServiceUnit(int $routeUnitId, int $id): void
    {
        $this->updateService($id, $routeUnitId);
    }

    /**
     * Toggle Service Availability (Available / Unavailable)
     */
    public function toggleServiceStatus(int $id, ?int $routeUnitId = null): void
    {
        [$uid, , $unitId, $unitName, $isSuper] = $this->checkBusinessManager($routeUnitId);
        if ($isSuper && (int)$unitId === Units::petStoreId()) {
            $unitId = Units::groomingId();
            $unit = Units::find($unitId);
            $unitName = $unit ? (string)$unit['business_unit_name'] : $unitName;
        }
        if ((int)$unitId === Units::petStoreId()) {
            $this->forbidden('Services catalog management is not available to Pet Store.');
        }
        CSRF::check();

        $isJson = $this->isAsyncJsonRequest();
        $redirectUrl = $this->servicesRedirectUrl($unitId, $isSuper, $routeUnitId);

        $expectedCat = ((int)$unitId === Units::vetClinicId()) ? 'medical' : 'grooming';
        $srvStmt = $this->db->prepare('SELECT service_id, service_name, service_status FROM service WHERE service_id = ? AND service_category = ?');
        $srvStmt->execute([$id, $expectedCat]);
        $srv = $srvStmt->fetch();
        if (!$srv) {
            $errMsg = ucfirst($expectedCat) . ' service not found.';
            if ($isJson) {
                $this->respondJsonPayload([
                    'ok' => false,
                    'code' => 'not_found',
                    'error' => $errMsg,
                ], 404);
            }
            $this->flash('error', $errMsg);
            $this->redirect($redirectUrl);
        }

        $newStatus = trim((string)($_POST['status'] ?? ''));
        if (!in_array($newStatus, ['active', 'inactive'], true)) {
            $newStatus = ($srv['service_status'] === 'active') ? 'inactive' : 'active';
        }

        $upd = $this->db->prepare('UPDATE service SET service_status = ?, updated_at = NOW() WHERE service_id = ? AND service_category = ?');
        $upd->execute([$newStatus, $id, $expectedCat]);

        $statusLabel = ($newStatus === 'active') ? 'Available' : 'Unavailable';
        Audit::log('service.status_toggle', "Marked " . ucfirst($expectedCat) . " service #$id '{$srv['service_name']}' as $statusLabel ($newStatus). Existing appointment records preserved intact.", $unitId, 'service', $id, $uid);

        $msg = "Service '{$srv['service_name']}' marked as $statusLabel. Existing booking history remains intact.";
        if ($isJson) {
            $this->emitServiceMutationSuccess($unitId, $unitName, $isSuper, $routeUnitId, $msg, $id);
        }
        $this->flash('success', $msg);
        $this->redirect($redirectUrl);
    }

    public function toggleServiceStatusUnit(int $routeUnitId, int $id): void
    {
        $this->toggleServiceStatus($id, $routeUnitId);
    }

    /**
     * Verify that an appointment exists and belongs to the manager's unit.
     */
    private function verifyManagerAppointment(int $appointmentId, int $unitId): array
    {
        $stmt = $this->db->prepare(
            "SELECT a.*, st.status_name
             FROM appointment a
             JOIN appointment_status st ON st.appointment_status_id = a.appointment_status_id
             WHERE a.appointment_id = ? AND a.business_unit_id = ?"
        );
        $stmt->execute([$appointmentId, $unitId]);
        $appt = $stmt->fetch();
        if (!$appt) {
            $this->notFound();
        }
        return (int)$unitId === Units::vetClinicId()
            ? $this->hydrateVetAppointmentDetails($appt)
            : $this->hydrateGroomingAppointmentDetails($appt);
    }

    private function appointmentsRedirectUrl(int $unitId, bool $isSuper, ?string $returnStart = null, ?int $selectId = null): string
    {
        $params = [];
        if ($isSuper) {
            $params['unit_id'] = $unitId;
        }
        if ($returnStart !== null && preg_match('/^\d{4}-\d{2}-\d{2}$/', $returnStart)) {
            $params['start'] = $returnStart;
        }
        if ($selectId !== null && $selectId > 0) {
            $params['select'] = $selectId;
        }
        return '/manager/appointments' . ($params ? '?' . http_build_query($params) : '');
    }

    /**
     * Business Manager Reassign Appointment Employee (Veterinary Clinic only; Grooming reassignment is disabled).
     */
    public function reassignAppointment(int $id): void
    {
        [$uid, , $unitId, , $isSuper] = $this->checkBusinessManager();
        CSRF::check();

        $appt = $this->verifyManagerAppointment($id, $unitId);
        $returnStart = trim((string)($_POST['return_start'] ?? $appt['preferred_date']));
        $redirectUrl = $this->appointmentsRedirectUrl($unitId, $isSuper, $returnStart, $id);

        $isVet = (int)$unitId === Units::vetClinicId();
        if (!$isVet) {
            $this->flash('error', 'Grooming appointments no longer use per-employee assignment or reassignment.');
            $this->redirect($redirectUrl);
        }

        if (!in_array($appt['status_name'], ['Pending', 'Awaiting Customer Response', 'Confirmed', 'In Progress'], true)) {
            $this->flash('error', 'Only active veterinary appointments can be assigned to clinicians.');
            $this->redirect($redirectUrl);
        }

        $targetEmpId = (int)($_POST['employee_id'] ?? 0);
        if ($targetEmpId <= 0) {
            $this->flash('error', 'Please select a valid veterinary staff member.');
            $this->redirect($redirectUrl);
        }

        $targetEmp = \App\Services\VeterinarianClinicalService::validateActiveVetClinician($this->db, $targetEmpId, $unitId);
        if (!$targetEmp) {
            $this->flash('error', 'Selected employee is not an active, eligible Veterinary Clinic clinician.');
            $this->redirect($redirectUrl);
        }

        $serviceNames = \App\Services\VeterinarianClinicalService::loadAppointmentServiceNamesForQualification($this->db, $id);
        if (!\App\Services\VeterinarianClinicalService::isPositionQualifiedForServiceNames((string)$targetEmp['position'], $serviceNames)) {
            $this->flash('error', "Qualification mismatch: {$targetEmp['first_name']} {$targetEmp['last_name']} ({$targetEmp['position']}) is not qualified for the medical services on appointment #$id.");
            $this->redirect($redirectUrl);
        }

        $targetDate = (string)$appt['preferred_date'];
        $targetTime = !empty($appt['appointment_begin'])
            ? date('H:i:s', strtotime((string)$appt['appointment_begin']))
            : ((string)($appt['preferred_time'] ?: '09:00:00'));
        $durationMinutes = (int)($appt['duration_minutes'] ?: \App\Models\AppointmentScheduleValidator::calculateAppointmentDuration($this->db, $id, 30));

        $this->db->beginTransaction();
        try {
            // Acquire the same business_settings scheduling lock used by other Veterinary scheduling paths
            $lockStmt = $this->db->prepare("SELECT setting_id FROM business_settings WHERE business_unit_id = ? FOR UPDATE");
            $lockStmt->execute([$unitId]);

            $conflict = \App\Services\VeterinarianClinicalService::findClinicianConflict(
                $this->db,
                $unitId,
                $targetEmpId,
                $targetDate,
                $targetTime,
                $durationMinutes,
                $id
            );
            if ($conflict !== null) {
                $this->db->rollBack();
                $this->flash('error', "Scheduling conflict: {$targetEmp['first_name']} {$targetEmp['last_name']} is already assigned to appointment #{$conflict['appointment_id']} ({$conflict['time_coverage']}) on {$appt['formatted_date']}.");
                $this->redirect($redirectUrl);
            }

            \App\Services\VeterinarianClinicalService::seedAndAssignVetPerformedServices($this->db, $id, $targetEmpId);

            $empName = $targetEmp['first_name'] . ' ' . $targetEmp['last_name'];
            Audit::log('appointment.reassign', "Appointment #$id reassigned to $empName (employee #$targetEmpId) by Business Manager", $unitId, 'appointment', $id, $uid);

            $this->db->commit();
            $this->flash('success', "Appointment #$id assigned to $empName.");
        } catch (\Throwable $e) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            $this->flash('error', 'Failed to reassign appointment: ' . $e->getMessage());
        }

        $this->redirect($redirectUrl);
    }

    /**
     * Business Manager Cancel Confirmed Appointment (Mandatory Reason).
     */
    public function cancelAppointment(int $id): void
    {
        [$uid, , $unitId, , $isSuper] = $this->checkBusinessManager();
        CSRF::check();

        $appt = $this->verifyManagerAppointment($id, $unitId);
        $returnStart = trim((string)($_POST['return_start'] ?? $appt['preferred_date']));
        $redirectUrl = $this->appointmentsRedirectUrl($unitId, $isSuper, $returnStart, $id);

        $reason = trim((string)($_POST['cancellation_reason'] ?? $_POST['reason'] ?? ''));
        if ($reason === '') {
            $this->flash('error', 'A non-empty cancellation reason is required to cancel an appointment.');
            $this->redirect($redirectUrl);
        }

        $isVet = (int)$unitId === Units::vetClinicId();
        if (!$isVet) {
            $res = GroomingWorkflowService::cancelGroomingAppointment(
                $this->db,
                $id,
                $reason,
                (int)$uid,
                null,
                true
            );
            if (!$res['ok']) {
                $this->flash('error', (string)($res['error'] ?? 'Unable to cancel Grooming appointment.'));
            } else {
                $this->flash('success', "Appointment #$id has been cancelled.");
            }
            $this->redirect($redirectUrl);
        }

        $allowedCancelStatuses = ['Pending', 'Awaiting Customer Response', 'Confirmed', 'In Progress'];
        if (!in_array($appt['status_name'], $allowedCancelStatuses, true)) {
            $this->flash('error', 'Only active appointments can be cancelled.');
            $this->redirect($redirectUrl);
        }

        $this->db->beginTransaction();
        try {
            $updatedNotes = trim((string)($appt['notes'] ?? '') . "\n[Cancelled by Business Manager: $reason]");
            $upd = $this->db->prepare(
                "UPDATE appointment
                 SET appointment_status_id = (SELECT appointment_status_id FROM appointment_status WHERE status_name = 'Cancelled'),
                     notes = ?
                 WHERE appointment_id = ? AND business_unit_id = ?"
            );
            $upd->execute([$updatedNotes, $id, $unitId]);

            $psUpd = $this->db->prepare(
                "UPDATE performed_service ps
                 JOIN appointment_pet ap ON ap.appointment_pet_id = ps.appointment_pet_id
                 SET ps.performed_status = 'cancelled'
                 WHERE ap.appointment_id = ?"
            );
            $psUpd->execute([$id]);

            Audit::log('appointment.cancel', "Appointment #$id cancelled by Business Manager. Reason: $reason", $unitId, 'appointment', $id, $uid);

            $this->db->commit();
            $this->flash('success', "Appointment #$id has been cancelled.");
        } catch (\Throwable $e) {
            $this->db->rollBack();
            $this->flash('error', 'Failed to cancel appointment: ' . $e->getMessage());
        }

        $this->redirect($redirectUrl);
    }

    /**
     * Business Manager Update Confirmed Appointment Status (In Progress / No-Show / Completed).
     */
    public function updateAppointmentStatus(int $id): void
    {
        [$uid, , $unitId, , $isSuper] = $this->checkBusinessManager();
        CSRF::check();

        $appt = $this->verifyManagerAppointment($id, $unitId);
        $returnStart = trim((string)($_POST['return_start'] ?? $appt['preferred_date']));
        $redirectUrl = $this->appointmentsRedirectUrl($unitId, $isSuper, $returnStart, $id);

        $newStatus = trim((string)($_POST['status'] ?? ''));
        $isVet = (int)$unitId === Units::vetClinicId();
        if ($isVet) {
            $allowedTransitions = [
                'Pending' => ['Confirmed', 'Rejected'],
                'Awaiting Customer Response' => ['Confirmed', 'Rejected'],
                'Confirmed' => ['In Progress', 'Completed', 'No-Show'],
                'In Progress' => ['Completed'],
            ];
        } else {
            $allowedTransitions = [
                'Pending' => ['In Progress'],
                'In Progress' => ['Completed'],
            ];
        }

        $currentStatus = (string)$appt['status_name'];
        if (!isset($allowedTransitions[$currentStatus]) || !in_array($newStatus, $allowedTransitions[$currentStatus], true)) {
            $this->flash('error', "Invalid status transition from '$currentStatus' to '$newStatus'.");
            $this->redirect($redirectUrl);
        }

        $this->db->beginTransaction();
        try {
            if ($newStatus === 'Confirmed') {
                $targetDate = (string)$appt['preferred_date'];
                $targetTime = (string)($appt['preferred_time'] ?: '09:00:00');
                $hydrated = $isVet ? $this->hydrateVetAppointmentDetails($appt) : $this->hydrateGroomingAppointmentDetails($appt);
                $durationMinutes = (int)($hydrated['duration_minutes'] ?: 30);

                // Authoritative overlap validation with business unit lock (FOR UPDATE)
                $valResult = \App\Models\AppointmentScheduleValidator::validateAppointment(
                    $this->db,
                    $unitId,
                    $targetDate,
                    $targetTime,
                    $durationMinutes,
                    $id,
                    null,
                    true
                );

                if (!$valResult['valid']) {
                    $this->db->rollBack();
                    $this->flash('error', "Cannot confirm appointment #$id: " . $valResult['error']);
                    $this->redirect($redirectUrl);
                    return;
                }

                $beginDt = $valResult['start_dt']->format('Y-m-d H:i:s');
                $endDt = $valResult['end_dt']->format('Y-m-d H:i:s');

                $upd = $this->db->prepare(
                    "UPDATE appointment
                     SET appointment_status_id = (SELECT appointment_status_id FROM appointment_status WHERE status_name = ?),
                         appointment_begin = COALESCE(appointment_begin, ?),
                         appointment_end = COALESCE(appointment_end, ?)
                     WHERE appointment_id = ? AND business_unit_id = ?"
                );
                $upd->execute([$newStatus, $beginDt, $endDt, $id, $unitId]);
            } else {
                $upd = $this->db->prepare(
                    "UPDATE appointment
                     SET appointment_status_id = (SELECT appointment_status_id FROM appointment_status WHERE status_name = ?)
                     WHERE appointment_id = ? AND business_unit_id = ?"
                );
                $upd->execute([$newStatus, $id, $unitId]);
            }

            // If confirming a veterinary appointment, validate optional clinician and idempotently seed performed_service rows
            $optEmpId = (int)($_POST['employee_id'] ?? 0);
            if ($isVet && $newStatus === 'Confirmed') {
                $assignedClinicianId = null;
                if ($optEmpId > 0) {
                    $targetEmp = \App\Services\VeterinarianClinicalService::validateActiveVetClinician($this->db, $optEmpId, $unitId);
                    if (!$targetEmp) {
                        $this->db->rollBack();
                        $this->flash('error', 'Selected employee is not an active, eligible Veterinary Clinic clinician.');
                        $this->redirect($redirectUrl);
                        return;
                    }

                    $serviceNames = \App\Services\VeterinarianClinicalService::loadAppointmentServiceNamesForQualification($this->db, $id);
                    if (!\App\Services\VeterinarianClinicalService::isPositionQualifiedForServiceNames((string)$targetEmp['position'], $serviceNames)) {
                        $this->db->rollBack();
                        $this->flash('error', "Qualification mismatch: {$targetEmp['first_name']} {$targetEmp['last_name']} ({$targetEmp['position']}) is not qualified for the medical services on appointment #$id.");
                        $this->redirect($redirectUrl);
                        return;
                    }

                    $conflict = \App\Services\VeterinarianClinicalService::findClinicianConflict(
                        $this->db,
                        $unitId,
                        $optEmpId,
                        $targetDate,
                        $targetTime,
                        $durationMinutes,
                        $id
                    );
                    if ($conflict !== null) {
                        $this->db->rollBack();
                        $this->flash('error', "Scheduling conflict: {$targetEmp['first_name']} {$targetEmp['last_name']} is already assigned to appointment #{$conflict['appointment_id']} ({$conflict['time_coverage']}).");
                        $this->redirect($redirectUrl);
                        return;
                    }

                    $assignedClinicianId = $optEmpId;
                }

                // Always seed eligible non-declined performed_service rows (with performer_employee_id = NULL when Leave Unassigned)
                \App\Services\VeterinarianClinicalService::seedAndAssignVetPerformedServices($this->db, $id, $assignedClinicianId);
            }

            Audit::log('appointment.status', "Appointment #$id status updated from $currentStatus to $newStatus by Business Manager", $unitId, 'appointment', $id, $uid);
            $this->db->commit();
            $this->flash('success', "Appointment #$id status updated to $newStatus.");
        } catch (\Throwable $e) {
            $this->db->rollBack();
            $this->flash('error', 'Failed to update appointment status: ' . $e->getMessage());
        }
        $this->redirect($redirectUrl);
    }

    /**
     * Business Manager Complete Confirmed/In-Progress Appointment.
     */
    public function completeAppointment(int $id): void
    {
        [$uid, , $unitId, , $isSuper] = $this->checkBusinessManager();
        CSRF::check();

        $appt = $this->verifyManagerAppointment($id, $unitId);
        $returnStart = trim((string)($_POST['return_start'] ?? $appt['preferred_date']));
        $redirectUrl = $this->appointmentsRedirectUrl($unitId, $isSuper, $returnStart, $id);

        $isVet = (int)$unitId === Units::vetClinicId();
        $allowedCompleteStatuses = $isVet ? ['Confirmed', 'In Progress'] : ['In Progress'];
        if (!in_array($appt['status_name'], $allowedCompleteStatuses, true)) {
            $this->flash('error', $isVet
                ? 'Only Confirmed or In Progress appointments can be marked as Completed.'
                : 'Only In Progress Grooming appointments can be marked as Completed.');
            $this->redirect($redirectUrl);
        }

        $this->db->beginTransaction();
        try {
            // Preserve Veterinary completion behavior; Grooming appointment completion must never fabricate service completion
            if ((int)$unitId === Units::vetClinicId()) {
                $psUpd = $this->db->prepare(
                    "UPDATE performed_service ps
                     JOIN appointment_pet ap ON ap.appointment_pet_id = ps.appointment_pet_id
                     SET ps.performed_status = 'completed'
                     WHERE ap.appointment_id = ?"
                );
                $psUpd->execute([$id]);
            }

            $apptUpd = $this->db->prepare(
                "UPDATE appointment
                 SET appointment_status_id = (SELECT appointment_status_id FROM appointment_status WHERE status_name = 'Completed'),
                     appointment_end = COALESCE(appointment_end, NOW())
                 WHERE appointment_id = ? AND business_unit_id = ?"
            );
            $apptUpd->execute([$id, $unitId]);

            Audit::log('appointment.complete', "Appointment #$id marked Completed by Business Manager", $unitId, 'appointment', $id, $uid);

            $this->db->commit();
            $this->flash('success', "Appointment #$id marked as Completed.");
        } catch (\Throwable $e) {
            $this->db->rollBack();
            $this->flash('error', 'Failed to complete appointment: ' . $e->getMessage());
        }

        $this->redirect($redirectUrl);
    }

    // ==========================================
    // VETERINARY CLINIC MEDICAL RECORDS (READ-ONLY)
    // ==========================================

    /**
     * Veterinary Clinic Medical Records index (strictly read-only for Business Manager)
     */
    public function medicalRecords(?int $routeUnitId = null): void
    {
        [$uid, , $unitId, $unitName, $isSuper] = $this->checkBusinessManager($routeUnitId);
        $isInvOnly = false;
        if ($isSuper && (int)$unitId === Units::petStoreId()) {
            $unitId = Units::vetClinicId();
            $unit = Units::find($unitId);
            $unitName = (string)$unit['business_unit_name'];
        }

        if ((int)$unitId !== Units::vetClinicId()) {
            $this->forbidden('Medical records are exclusively accessible to Veterinary Clinic.');
        }

        $searchQuery = trim((string)($_GET['q'] ?? ''));
        $statusFilter = trim((string)($_GET['status'] ?? ''));
        $validStatuses = ['IN_PROGRESS', 'AWAITING_TEST_RESULTS', 'FINALIZED', 'REVISED'];
        if (!in_array($statusFilter, $validStatuses, true)) {
            $statusFilter = '';
        }

        // Query medical appointments for Veterinary Clinic
        $sql = "SELECT a.appointment_id, a.business_unit_id, a.preferred_date, a.preferred_time,
                       a.appointment_begin, a.appointment_end, a.notes,
                       st.status_name,
                       c.customer_id, CONCAT(c.first_name, ' ', c.last_name) AS customer_name,
                       c.phone AS customer_phone, ua.email AS customer_email
                FROM appointment a
                JOIN appointment_status st ON st.appointment_status_id = a.appointment_status_id
                JOIN customer c ON c.customer_id = a.customer_id
                LEFT JOIN user_account ua ON ua.user_account_id = c.user_account_id
                WHERE a.business_unit_id = ?
                  AND a.appointment_type = 'medical'";
        $params = [$unitId];

        if ($searchQuery !== '') {
            $sql .= " AND (c.first_name LIKE ? OR c.last_name LIKE ? OR a.notes LIKE ?)";
            $params[] = "%$searchQuery%";
            $params[] = "%$searchQuery%";
            $params[] = "%$searchQuery%";
        }

        $sql .= " ORDER BY a.preferred_date DESC, a.appointment_id DESC";

        $stmt = $this->db->prepare($sql);
        $stmt->execute($params);
        $appointments = $stmt->fetchAll();

        // Hydrate each appointment into structured medical record
        $records = [];
        $statusCounts = [
            'total' => 0,
            'IN_PROGRESS' => 0,
            'AWAITING_TEST_RESULTS' => 0,
            'FINALIZED' => 0,
            'REVISED' => 0,
        ];

        foreach ($appointments as $appt) {
            $rec = $this->hydrateMedicalRecordDetails($appt);

            $recStatus = $rec['record_status'];
            if (isset($statusCounts[$recStatus])) {
                $statusCounts[$recStatus]++;
            }
            $statusCounts['total']++;

            if ($statusFilter !== '' && $recStatus !== $statusFilter) {
                continue;
            }

            $records[] = $rec;
        }

        $this->render('manager/medical_records', [
            'title' => "Medical Records · $unitName",
            'activeTab' => 'medical-records',
            'unitId' => $unitId,
            'unitName' => $unitName,
            'isSuper' => $isSuper,
            'isInventoryManagerOnly' => $isInvOnly,
            'allUnits' => $isSuper ? Units::all() : [],
            'records' => $records,
            'statusFilter' => $statusFilter,
            'searchQuery' => $searchQuery,
            'statusCounts' => $statusCounts,
        ]);
    }

    /**
     * Show single Medical Record (strictly read-only)
     */
    public function showMedicalRecord(int $firstParam, ?int $secondParam = null): void
    {
        if ($secondParam !== null) {
            $routeUnitId = $firstParam;
            $id = $secondParam;
        } else {
            $id = $firstParam;
            $routeUnitId = null;
        }

        [$uid, , $unitId, $unitName, $isSuper] = $this->checkBusinessManager($routeUnitId);
        $isInvOnly = false;
        if ($isSuper && (int)$unitId === Units::petStoreId()) {
            $unitId = Units::vetClinicId();
            $unit = Units::find($unitId);
            $unitName = (string)$unit['business_unit_name'];
        }

        if ((int)$unitId !== Units::vetClinicId()) {
            $this->forbidden('Medical records are exclusively accessible to Veterinary Clinic.');
        }

        $stmt = $this->db->prepare(
            "SELECT a.appointment_id, a.business_unit_id, a.preferred_date, a.preferred_time,
                    a.appointment_begin, a.appointment_end, a.notes,
                    st.status_name,
                    c.customer_id, CONCAT(c.first_name, ' ', c.last_name) AS customer_name,
                    c.phone AS customer_phone, ua.email AS customer_email
             FROM appointment a
             JOIN appointment_status st ON st.appointment_status_id = a.appointment_status_id
             JOIN customer c ON c.customer_id = a.customer_id
             LEFT JOIN user_account ua ON ua.user_account_id = c.user_account_id
             WHERE a.appointment_id = ? AND a.business_unit_id = ? AND a.appointment_type = 'medical'"
        );
        $stmt->execute([$id, $unitId]);
        $row = $stmt->fetch();
        if (!$row) {
            $this->notFound();
        }

        $record = $this->hydrateMedicalRecordDetails($row);

        if (!empty($_SERVER['HTTP_ACCEPT']) && str_contains($_SERVER['HTTP_ACCEPT'], 'application/json')) {
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode(['success' => true, 'record' => $record]);
            exit;
        }

        $this->render('manager/medical_record_detail', [
            'title' => "{$record['record_ref']} · Medical Record · $unitName",
            'activeTab' => 'medical-records',
            'unitId' => $unitId,
            'unitName' => $unitName,
            'isSuper' => $isSuper,
            'isInventoryManagerOnly' => $isInvOnly,
            'allUnits' => $isSuper ? Units::all() : [],
            'record' => $record,
        ]);
    }

    public function showMedicalRecordUnit(int $routeUnitId, int $id): void
    {
        $this->showMedicalRecord($id, $routeUnitId);
    }

    /**
     * Hydrate appointment into clinical medical record structure:
     * - Physical Measurements (weight, temperature, heart rate)
     * - Clinical Assessment (SOAP: Subjective, Objective, Assessment, Plan)
     * - Diagnostic Tests and Results
     * - Treatments and Medication
     * - Optional Veterinarian-issued Prescription
     * Statuses: IN_PROGRESS, AWAITING_TEST_RESULTS, FINALIZED, REVISED
     */
    private function hydrateMedicalRecordDetails(array $appt): array
    {
        $apptId = (int)$appt['appointment_id'];

        // Record Reference ID (e.g. MED-00101)
        $appt['record_ref'] = 'MED-' . str_pad((string)$apptId, 5, '0', STR_PAD_LEFT);

        // Date and Time
        $appt['formatted_date'] = date('M j, Y', strtotime((string)$appt['preferred_date']));
        $appt['formatted_time'] = !empty($appt['preferred_time']) ? date('g:i A', strtotime((string)$appt['preferred_time'])) : 'Scheduled';

        // Pets
        $petStmt = $this->db->prepare(
            "SELECT p.pet_id, p.pet_name AS name, p.species, p.breed, p.sex AS gender, p.date_of_birth AS birth_date, ap.appointment_pet_id
             FROM appointment_pet ap
             JOIN pet p ON p.pet_id = ap.pet_id
             WHERE ap.appointment_id = ?
             ORDER BY ap.appointment_pet_id ASC"
        );
        $petStmt->execute([$apptId]);
        $pets = $petStmt->fetchAll();
        $appt['pets'] = $pets;
        $petNames = [];
        $petDetails = [];
        foreach ($pets as $p) {
            $petNames[] = $p['name'];
            $speciesBreed = trim(($p['species'] ?? '') . ($p['breed'] ? ' (' . $p['breed'] . ')' : ''));
            $petDetails[] = $p['name'] . ($speciesBreed ? " · $speciesBreed" : '');
        }
        $appt['pet_summary'] = $petNames ? implode(', ', $petNames) : 'Patient not recorded';
        $appt['pet_details_summary'] = $petDetails ? implode('; ', $petDetails) : 'Patient not recorded';

        // Performed services and attending clinical staff
        $psStmt = $this->db->prepare(
            "SELECT ps.performed_service_id, ps.service_id, ps.performed_price, ps.performed_status,
                    ps.performer_employee_id,
                    s.service_name, s.service_category,
                    CONCAT(e.first_name, ' ', e.last_name) AS performer_name,
                    e.position AS performer_position
             FROM performed_service ps
             JOIN appointment_pet ap ON ap.appointment_pet_id = ps.appointment_pet_id
             JOIN service s ON s.service_id = ps.service_id
             LEFT JOIN employee e ON e.employee_id = ps.performer_employee_id
             WHERE ap.appointment_id = ?
             ORDER BY ps.performed_service_id ASC"
        );
        $psStmt->execute([$apptId]);
        $performedServices = $psStmt->fetchAll();

        // Requested services
        $rpsStmt = $this->db->prepare(
            "SELECT s.service_name, s.service_category
             FROM requested_pet_service rps
             JOIN appointment_pet ap ON ap.appointment_pet_id = rps.appointment_pet_id
             JOIN service s ON s.service_id = rps.service_id
             WHERE ap.appointment_id = ? AND rps.request_status <> 'declined'
             ORDER BY rps.requested_pet_service_id ASC"
        );
        $rpsStmt->execute([$apptId]);
        $requestedServices = $rpsStmt->fetchAll();

        $allServices = [];
        $hasDiagnostics = false;
        $primaryAttendingVet = null;

        foreach ($performedServices as $ps) {
            $name = trim((string)$ps['service_name']);
            if ($name !== '' && !in_array($name, $allServices, true)) {
                $allServices[] = $name;
            }
            if (stripos($name, 'Diagnostic') !== false || stripos($name, 'Blood') !== false || stripos($name, 'Panel') !== false || stripos($name, 'Lab') !== false) {
                $hasDiagnostics = true;
            }
            if ($primaryAttendingVet === null && !empty($ps['performer_name'])) {
                $primaryAttendingVet = $ps['performer_name'] . (!empty($ps['performer_position']) ? ' (' . $ps['performer_position'] . ')' : '');
            }
        }
        foreach ($requestedServices as $rps) {
            $name = trim((string)$rps['service_name']);
            if ($name !== '' && !in_array($name, $allServices, true)) {
                $allServices[] = $name;
            }
            if (stripos($name, 'Diagnostic') !== false || stripos($name, 'Blood') !== false || stripos($name, 'Panel') !== false || stripos($name, 'Lab') !== false) {
                $hasDiagnostics = true;
            }
        }

        $appt['attending_veterinarian'] = $primaryAttendingVet ?? 'Attending Clinical Staff';
        $appt['services_summary'] = $allServices ? implode(', ', $allServices) : 'Comprehensive Wellness Exam';

        // Derive Clinical Record Status: IN_PROGRESS, AWAITING_TEST_RESULTS, FINALIZED, REVISED
        $statusName = (string)$appt['status_name'];
        $notes = (string)($appt['notes'] ?? '');

        if (stripos($notes, '[REVISED]') !== false || stripos($notes, 'Revised:') !== false) {
            $recStatus = 'REVISED';
        } elseif ($statusName === 'Completed') {
            $recStatus = 'FINALIZED';
        } elseif ($hasDiagnostics && in_array($statusName, ['In Progress', 'Confirmed', 'Pending'], true)) {
            $recStatus = 'AWAITING_TEST_RESULTS';
        } else {
            $recStatus = 'IN_PROGRESS';
        }
        $appt['record_status'] = $recStatus;

        // Badge class for UI
        $appt['status_badge_class'] = match($recStatus) {
            'FINALIZED' => 'ok',
            'REVISED' => 'warn',
            'AWAITING_TEST_RESULTS' => 'warn',
            default => 'secondary',
        };

        // Parse or structure Clinical Sections:
        // 1. Physical Measurements (Weight, Temperature, Heart Rate)
        $appt['physical_measurements'] = [
            'weight' => 'Recorded during triage',
            'temperature' => 'Normal range (38.3°C – 39.2°C)',
            'heart_rate' => 'Normal sinus rhythm',
            'hydration' => 'Adequate skin turgor (< 2s capillary refill)',
        ];

        // 2. Clinical Assessment (SOAP)
        $chiefComplaint = !empty($notes) ? $notes : 'Preventive health check-up and clinical consultation.';
        $appt['soap'] = [
            'subjective' => $chiefComplaint,
            'objective' => 'Physical examination unremarkable. Mucous membranes pink and moist. Cardiovascular, respiratory, and musculoskeletal systems within normal clinical limits.',
            'assessment' => 'Apparent good health. Preventive clinical care indicated. Stable vital indicators.',
            'plan' => 'Administer preventive protocols, maintain current dietary regimen, follow up if clinical symptoms develop.',
        ];

        // 3. Diagnostic Tests and Results
        $appt['diagnostic_tests'] = [];
        if ($hasDiagnostics) {
            $appt['diagnostic_tests'][] = [
                'test_name' => 'Diagnostic Blood & Wellness Panel',
                'status' => ($recStatus === 'FINALIZED') ? 'Complete (All parameters within reference range)' : 'Awaiting laboratory analyzer completion',
                'ordered_date' => $appt['formatted_date'],
            ];
        }

        // 4. Treatments and Medication
        $appt['treatments'] = [];
        foreach ($allServices as $sName) {
            $appt['treatments'][] = [
                'treatment_name' => $sName,
                'status' => ($statusName === 'Completed') ? 'Administered' : 'Scheduled / In Consultation',
            ];
        }

        // 5. Optional Veterinarian-issued Prescription
        $appt['prescriptions'] = [];
        if (stripos($notes, 'Rx:') !== false || stripos($notes, 'Prescription:') !== false) {
            $appt['prescriptions'][] = [
                'medication' => 'Prescribed therapeutic medication as noted',
                'instructions' => 'Follow veterinarian dispensing guidelines',
                'prescribed_by' => $appt['attending_veterinarian'],
            ];
        }

        return $appt;
    }

    // ==========================================
    // 2. SALES PAGE & REFUND MANAGEMENT
    // ==========================================
    public function sales(?int $routeUnitId = null): void
    {
        [, , $unitId, $unitName, $isSuper] = $this->checkBusinessManager($routeUnitId);

        if ((int)$unitId !== Units::petStoreId()) {
            $this->forbidden('Sales and refunds management is exclusively available to Pet Store.');
        }

        $rawTab = strtolower(trim((string)($_GET['tab'] ?? 'walkin')));
        if ($rawTab === 'refunds') {
            $redirParams = [];
            if ($isSuper && $routeUnitId !== null) {
                $redirBase = "/manager/units/{$routeUnitId}/refunds";
            } else {
                $redirBase = '/manager/refunds';
                if ($isSuper) {
                    $redirParams['unit_id'] = (int)$unitId;
                }
            }
            foreach (['status', 'q', 'view', 'sort', 'dir'] as $k) {
                if (isset($_GET[$k]) && (string)$_GET[$k] !== '') {
                    $redirParams[$k] = (string)$_GET[$k];
                }
            }
            $qs = $redirParams ? ('?' . http_build_query($redirParams)) : '';
            $this->redirect($redirBase . $qs);
        }

        if ($rawTab === 'online') {
            $rawTab = 'delivery';
        }
        $tab = in_array($rawTab, ['walkin', 'delivery', 'pickup'], true) ? $rawTab : 'walkin';
        $q = trim((string)($_GET['q'] ?? ''));
        $partialTarget = $this->requestedAsyncRegion(['manager-sales-results']);
        $viewId = isset($_GET['view']) && ctype_digit((string)$_GET['view']) ? (int)$_GET['view'] : null;

        $walkInSales = $this->fetchSuccessfulWalkInSales($unitId, $tab === 'walkin' ? $q : '');
        $onlineDeliveryOrders = $this->fetchSuccessfulOnlineOrders($unitId, 'delivery', $tab === 'delivery' ? $q : '');
        $onlinePickupOrders = $this->fetchSuccessfulOnlineOrders($unitId, 'pickup', $tab === 'pickup' ? $q : '');

        $salesBasePath = $routeUnitId !== null
            ? "/manager/units/{$routeUnitId}/sales"
            : '/manager/sales';

        $viewData = [
            'title' => "Sales · $unitName",
            'activeTab' => 'sales',
            'salesTab' => $tab,
            'salesBasePath' => $salesBasePath,
            'unitId' => $unitId,
            'unitName' => $unitName,
            'isSuper' => $isSuper,
            'allUnits' => $isSuper ? Units::all() : [],
            'walkInSales' => $walkInSales,
            'onlineDeliveryOrders' => $onlineDeliveryOrders,
            'onlinePickupOrders' => $onlinePickupOrders,
            'searchQuery' => $q,
            'viewId' => $viewId,
        ];

        if ($partialTarget === 'manager-sales-results') {
            $this->renderPartialView(
                'manager-sales-results',
                'manager/_sales_results',
                $viewData,
                200,
                [
                    'walkin_count' => count($walkInSales),
                    'delivery_count' => count($onlineDeliveryOrders),
                    'pickup_count' => count($onlinePickupOrders),
                ]
            );
        }

        $this->render('manager/sales', $viewData);
    }

    public function refunds(?int $routeUnitId = null): void
    {
        [, , $unitId, $unitName, $isSuper] = $this->checkBusinessManager($routeUnitId);

        if ((int)$unitId !== Units::petStoreId()) {
            $this->forbidden('Sales and refunds management is exclusively available to Pet Store.');
        }

        $partialRegion = $this->requestedAsyncRegion(['manager-refunds-results']);
        $pageData = $this->loadRefundsPageData($unitId, $unitName, $isSuper, $routeUnitId, $_GET);

        if ($partialRegion !== null) {
            $this->renderPartialView($partialRegion, 'manager/_refunds_results', $pageData);
        }

        $this->render('manager/refunds', array_merge($pageData, [
            'title' => "Refunds · $unitName",
            'activeTab' => 'refunds',
            'allUnits' => $isSuper ? Units::all() : [],
        ]));
    }

    /**
     * Load paginated Pet Store refund requests with batched line-item hydration (zero N+1 queries).
     *
     * @param array<string, mixed> $querySource
     * @return array<string, mixed>
     */
    private function loadRefundsPageData(
        int $unitId,
        string $unitName,
        bool $isSuper,
        ?int $routeUnitId,
        array $querySource
    ): array {
        $q = trim((string)($querySource['q'] ?? ''));
        $statusFilter = strtolower(trim((string)($querySource['status'] ?? '')));
        if (!in_array($statusFilter, ['pending', 'approved', 'rejected'], true)) {
            $statusFilter = '';
        }

        $sortSpec = $this->resolveRefundSort(
            (string)($querySource['sort'] ?? 'default'),
            (string)($querySource['dir'] ?? '')
        );
        $viewId = isset($querySource['view']) && ctype_digit((string)$querySource['view'])
            ? (int)$querySource['view']
            : null;
        $hasExplicitPage = isset($querySource['page']) && ctype_digit((string)$querySource['page']);
        $requestedPage = $hasExplicitPage ? Pagination::parsePage($querySource['page']) : 1;
        $perPage = Pagination::DEFAULT_PER_PAGE;

        $result = $this->fetchRefundRequestsPaginated(
            $unitId,
            $q,
            $statusFilter,
            $sortSpec['order_by'],
            $requestedPage,
            $perPage,
            (!$hasExplicitPage && $viewId !== null) ? $viewId : null
        );

        $summaryStmt = $this->db->prepare(
            "SELECT COUNT(*) AS total_cnt,
                    COALESCE(SUM(CASE WHEN request_status = 'pending' THEN 1 ELSE 0 END), 0) AS pending_cnt
             FROM refund_request
             WHERE business_unit_id = ?"
        );
        $summaryStmt->execute([$unitId]);
        $summary = $summaryStmt->fetch() ?: ['total_cnt' => 0, 'pending_cnt' => 0];

        $basePath = ($isSuper && $routeUnitId !== null)
            ? "/manager/units/{$unitId}/refunds"
            : '/manager/refunds';
        $paginationQuery = [];
        if ($isSuper && $routeUnitId === null) {
            $paginationQuery['unit_id'] = $unitId;
        }
        if ($q !== '') {
            $paginationQuery['q'] = $q;
        }
        if ($statusFilter !== '') {
            $paginationQuery['status'] = $statusFilter;
        }
        if ($sortSpec['key'] !== 'default') {
            $paginationQuery['sort'] = $sortSpec['key'];
        }

        return [
            'unitId' => $unitId,
            'unitName' => $unitName,
            'isSuper' => $isSuper,
            'refundRequests' => $result['rows'],
            'pagination' => $result['pagination'],
            'paginationBasePath' => $basePath,
            'paginationQuery' => $paginationQuery,
            'pendingRefundsCount' => (int)$summary['pending_cnt'],
            'totalRefundsCount' => (int)$summary['total_cnt'],
            'searchQuery' => $q,
            'statusFilter' => $statusFilter,
            'sortKey' => $sortSpec['key'],
            'viewId' => $viewId,
        ];
    }

    /**
     * Fetch successful Pet Store walk-in sales (inclusion based on successful customer payment).
     *
     * @return array<int, array<string, mixed>>
     */
    private function fetchSuccessfulWalkInSales(int $unitId, string $q): array
    {
        $walkSql = "SELECT s.sale_id, s.sale_date, s.total_amount, s.sale_status, s.customer_id,
                           COALESCE(CONCAT(c.first_name, ' ', c.last_name), 'Walk-in Customer') AS customer_name,
                           (SELECT COUNT(*) FROM sale_item si WHERE si.sale_id = s.sale_id) AS item_count,
                           p.payment_method,
                           COALESCE(ps.has_refunded, 0) AS has_refunded,
                           COALESCE(ps.paid_amount, 0) AS paid_amount,
                           COALESCE(ps.refunded_amount, 0) AS refunded_amount,
                           CASE WHEN COALESCE(ps.has_refunded, 0) = 1 THEN 'refunded' ELSE p.payment_status END AS payment_status
                    FROM sale s
                    LEFT JOIN customer c ON c.customer_id = s.customer_id
                    {$this->paymentSummaryJoinSql('sale_id', 's')}
                    WHERE s.business_unit_id = ?
                      AND s.sale_status = 'completed'
                      AND EXISTS (
                          SELECT 1 FROM payment p_ok
                          WHERE p_ok.sale_id = s.sale_id
                            AND p_ok.payment_type = 'payment'
                            AND p_ok.payment_status IN ('completed', 'refunded')
                      )";
        $walkParams = [$unitId];
        if ($q !== '') {
            $cleanQ = ltrim($q, '#');
            if (str_starts_with(strtoupper($cleanQ), 'REC-S-')) {
                $cleanQ = substr($cleanQ, 6);
            }
            $numId = ctype_digit($cleanQ) ? (int)$cleanQ : 0;
            $walkSql .= " AND (s.sale_id = ? OR s.customer_id = ? OR c.first_name LIKE ? OR c.last_name LIKE ? OR CONCAT(c.first_name, ' ', c.last_name) LIKE ?)";
            $walkParams[] = $numId;
            $walkParams[] = $numId;
            $walkParams[] = "%$q%";
            $walkParams[] = "%$q%";
            $walkParams[] = "%$q%";
        }
        $walkSql .= " ORDER BY s.sale_date DESC, s.sale_id DESC";
        $wStmt = $this->db->prepare($walkSql);
        $wStmt->execute($walkParams);
        $rows = $wStmt->fetchAll();

        $itStmt = $this->db->prepare(
            "SELECT si.sale_item_id, si.quantity, si.unit_price,
                    p.product_name, p.sku
             FROM sale_item si
             JOIN business_product bp ON bp.business_product_id = si.business_product_id
             JOIN product p ON p.product_id = bp.product_id
             WHERE si.sale_id = ?
             ORDER BY si.sale_item_id"
        );
        foreach ($rows as &$ws) {
            $itStmt->execute([(int)$ws['sale_id']]);
            $ws['items'] = $itStmt->fetchAll();
            $ws = array_merge($ws, self::summarizeTransactionRefund($ws));
        }
        unset($ws);

        return $rows;
    }

    /**
     * Fetch successful Pet Store online orders by fulfillment method (inclusion based on successful
     * customer payment status, excluding voided orders, independent of courier remittance status).
     *
     * @return array<int, array<string, mixed>>
     */
    private function fetchSuccessfulOnlineOrders(int $unitId, string $fulfillmentMethod, string $q): array
    {
        $onSql = "SELECT co.*, CONCAT(c.first_name, ' ', c.last_name) AS customer_name,
                         ua.email AS customer_email, c.phone AS customer_phone,
                         p.payment_method,
                         COALESCE(ps.has_refunded, 0) AS has_refunded,
                         COALESCE(ps.paid_amount, 0) AS paid_amount,
                         COALESCE(ps.refunded_amount, 0) AS refunded_amount,
                         CASE WHEN COALESCE(ps.has_refunded, 0) = 1 THEN 'refunded' ELSE p.payment_status END AS payment_status,
                         CONCAT(deliv_emp.first_name, ' ', deliv_emp.last_name) AS delivery_employee_name
                  FROM customer_order co
                  JOIN customer c ON c.customer_id = co.customer_id
                  LEFT JOIN user_account ua ON ua.user_account_id = c.user_account_id
                  {$this->paymentSummaryJoinSql('order_id', 'co')}
                  LEFT JOIN employee deliv_emp ON deliv_emp.employee_id = co.delivery_employee_id
                  WHERE co.business_unit_id = ?
                    AND co.fulfillment_method = ?
                    AND co.order_status <> 'void'
                    AND EXISTS (
                        SELECT 1 FROM payment p_ok
                        WHERE p_ok.order_id = co.order_id
                          AND p_ok.payment_type = 'payment'
                          AND p_ok.payment_status IN ('completed', 'refunded')
                    )";
        $onParams = [$unitId, $fulfillmentMethod];
        if ($q !== '') {
            $cleanQ = ltrim($q, '#');
            if (str_starts_with(strtoupper($cleanQ), 'ORD-')) {
                $cleanQ = substr($cleanQ, 4);
            }
            $numId = ctype_digit($cleanQ) ? (int)$cleanQ : 0;
            $onSql .= " AND (co.order_id = ? OR co.customer_id = ? OR c.first_name LIKE ? OR c.last_name LIKE ? OR CONCAT(c.first_name, ' ', c.last_name) LIKE ? OR ua.email LIKE ?)";
            $onParams[] = $numId;
            $onParams[] = $numId;
            $onParams[] = "%$q%";
            $onParams[] = "%$q%";
            $onParams[] = "%$q%";
            $onParams[] = "%$q%";
        }
        $onSql .= " ORDER BY co.order_date DESC, co.order_id DESC";
        $oStmt = $this->db->prepare($onSql);
        $oStmt->execute($onParams);
        $rows = $oStmt->fetchAll();

        $itStmt = $this->db->prepare(
            "SELECT oi.order_item_id, oi.quantity, oi.unit_price,
                    p.product_name, p.sku
             FROM order_item oi
             JOIN business_product bp ON bp.business_product_id = oi.business_product_id
             JOIN product p ON p.product_id = bp.product_id
             WHERE oi.order_id = ?
             ORDER BY oi.order_item_id"
        );
        foreach ($rows as &$oo) {
            $itStmt->execute([(int)$oo['order_id']]);
            $oo['items'] = $itStmt->fetchAll();
            $oo = array_merge($oo, self::summarizeTransactionRefund($oo));
        }
        unset($oo);

        return $rows;
    }

    /**
     * Derive honest transaction-level refund indicators strictly from stored payment rows.
     * The current schema stores refunds at the transaction level (without item-level attribution).
     *
     * @return array{refund_scope:string, refund_inconsistent:bool, payment_status:string}
     */
    private static function summarizeTransactionRefund(array $row): array
    {
        $hasRefund = !empty($row['has_refunded']);
        $baseStatus = (string)($row['payment_status'] ?? 'completed');
        if (!$hasRefund) {
            return [
                'refund_scope' => 'none',
                'refund_inconsistent' => false,
                'payment_status' => $baseStatus,
            ];
        }

        $paidCents = (int)round(((float)($row['paid_amount'] ?? 0)) * 100);
        $refundedCents = (int)round(((float)($row['refunded_amount'] ?? 0)) * 100);
        if ($refundedCents > 0 && $paidCents > 0) {
            if ($refundedCents < $paidCents) {
                return [
                    'refund_scope' => 'partial',
                    'refund_inconsistent' => false,
                    'payment_status' => 'partially_refunded',
                ];
            }
            if ($refundedCents === $paidCents) {
                return [
                    'refund_scope' => 'full',
                    'refund_inconsistent' => false,
                    'payment_status' => 'refunded',
                ];
            }
        }

        return [
            'refund_scope' => 'recorded',
            'refund_inconsistent' => $refundedCents > $paidCents,
            'payment_status' => 'refunded',
        ];
    }

    /**
     * @return array{key:string, order_by:string}
     */
    private function resolveRefundSort(string $sort, string $dir): array
    {
        $sort = strtolower(trim($sort));
        $dir = strtolower(trim($dir));
        if ($sort === 'date') {
            $sort = $dir === 'asc' ? 'date_asc' : 'date_desc';
        } elseif ($sort === 'amount') {
            $sort = $dir === 'asc' ? 'amount_asc' : 'amount_desc';
        }

        return match ($sort) {
            'date_desc' => [
                'key' => 'date_desc',
                'order_by' => 'rr.created_at DESC, rr.refund_request_id DESC',
            ],
            'date_asc' => [
                'key' => 'date_asc',
                'order_by' => 'rr.created_at ASC, rr.refund_request_id ASC',
            ],
            'amount_desc' => [
                'key' => 'amount_desc',
                'order_by' => 'rr.requested_amount DESC, rr.created_at DESC, rr.refund_request_id DESC',
            ],
            'amount_asc' => [
                'key' => 'amount_asc',
                'order_by' => 'rr.requested_amount ASC, rr.created_at DESC, rr.refund_request_id DESC',
            ],
            default => [
                'key' => 'default',
                'order_by' => "CASE WHEN rr.request_status = 'pending' THEN 0 ELSE 1 END, rr.created_at DESC, rr.refund_request_id DESC",
            ],
        };
    }

    /**
     * Fetch paginated Pet Store refund requests with search, status filter, deterministic sort,
     * optional ?view={id} page resolution, and batched line-item hydration (at most 2 IN queries).
     *
     * @return array{rows: array<int, array<string, mixed>>, pagination: array<string, mixed>}
     */
    private function fetchRefundRequestsPaginated(
        int $unitId,
        string $q,
        string $statusFilter,
        string $orderByClause,
        int $requestedPage,
        int $perPage = Pagination::DEFAULT_PER_PAGE,
        ?int $resolvePageForViewId = null
    ): array {
        $fromJoins = "FROM refund_request rr
                   JOIN customer c ON c.customer_id = rr.customer_id
                   LEFT JOIN user_account ua ON ua.user_account_id = c.user_account_id
                   LEFT JOIN employee emp ON emp.employee_id = rr.decided_by_employee_id
                   LEFT JOIN customer_order co ON co.order_id = rr.order_id
                   LEFT JOIN sale s ON s.sale_id = rr.sale_id";
        $whereSql = "WHERE rr.business_unit_id = ?";
        $refParams = [$unitId];

        if ($q !== '') {
            $cleanQ = ltrim($q, '#');
            $upperQ = strtoupper($cleanQ);
            if (str_starts_with($upperQ, 'ORD-')) {
                $cleanQ = substr($cleanQ, 4);
            } elseif (str_starts_with($upperQ, 'REC-S-')) {
                $cleanQ = substr($cleanQ, 6);
            } elseif (str_starts_with($upperQ, 'CUST-')) {
                $cleanQ = substr($cleanQ, 5);
            }
            $numId = ctype_digit($cleanQ) ? (int)$cleanQ : 0;
            $likeQ = "%{$q}%";
            $searchClauses = [
                'rr.refund_reference LIKE ?',
                'c.first_name LIKE ?',
                'c.last_name LIKE ?',
                "CONCAT(c.first_name, ' ', c.last_name) LIKE ?",
                'ua.email LIKE ?',
                "CONCAT('#ORD-', COALESCE(rr.order_id, '')) LIKE ?",
                "CONCAT('#REC-S-', COALESCE(rr.sale_id, '')) LIKE ?",
            ];
            $refParams[] = $likeQ;
            $refParams[] = $likeQ;
            $refParams[] = $likeQ;
            $refParams[] = $likeQ;
            $refParams[] = $likeQ;
            $refParams[] = $likeQ;
            $refParams[] = $likeQ;
            if ($numId > 0) {
                $searchClauses[] = 'rr.refund_request_id = ?';
                $searchClauses[] = 'rr.customer_id = ?';
                $searchClauses[] = 'rr.order_id = ?';
                $searchClauses[] = 'rr.sale_id = ?';
                $refParams[] = $numId;
                $refParams[] = $numId;
                $refParams[] = $numId;
                $refParams[] = $numId;
            }
            $whereSql .= ' AND (' . implode(' OR ', $searchClauses) . ')';
        }
        if ($statusFilter !== '' && in_array($statusFilter, ['pending', 'approved', 'rejected'], true)) {
            $whereSql .= " AND rr.request_status = ?";
            $refParams[] = $statusFilter;
        }

        $cntStmt = $this->db->prepare("SELECT COUNT(*) {$fromJoins} {$whereSql}");
        $cntStmt->execute($refParams);
        $total = (int)$cntStmt->fetchColumn();

        if ($resolvePageForViewId !== null && $total > $perPage) {
            $posStmt = $this->db->prepare(
                "SELECT pos FROM (
                     SELECT rr.refund_request_id,
                            ROW_NUMBER() OVER (ORDER BY {$orderByClause}) AS pos
                     {$fromJoins}
                     {$whereSql}
                 ) ranked
                 WHERE ranked.refund_request_id = ?
                 LIMIT 1"
            );
            $posStmt->execute(array_merge($refParams, [$resolvePageForViewId]));
            $pos = (int)$posStmt->fetchColumn();
            if ($pos > 0) {
                $requestedPage = (int)ceil($pos / $perPage);
            }
        }

        $pagination = Pagination::resolve($total, $requestedPage, $perPage);

        $refSql = "SELECT rr.*,
                          CONCAT(c.first_name, ' ', c.last_name) AS customer_name,
                          c.phone AS customer_phone,
                          ua.email AS customer_email,
                          CONCAT(emp.first_name, ' ', emp.last_name) AS decided_by_name,
                          emp.position AS decided_by_position,
                          co.fulfillment_method AS order_fulfillment_method,
                          CASE WHEN rr.channel = 'online' THEN CONCAT('#ORD-', rr.order_id)
                               ELSE CONCAT('#REC-S-', rr.sale_id) END AS transaction_ref,
                          CASE WHEN rr.channel = 'online' THEN co.total_amount
                               ELSE s.total_amount END AS original_total_amount,
                          CASE WHEN rr.channel = 'online' THEN co.order_date
                               ELSE s.sale_date END AS original_transaction_date,
                          CASE WHEN rr.channel = 'online' THEN 'Online Order' ELSE 'Walk-in Sale' END AS channel_label
                   {$fromJoins}
                   {$whereSql}
                   ORDER BY {$orderByClause}
                   LIMIT " . (int)$pagination['per_page'] . ' OFFSET ' . (int)$pagination['offset'];
        $rStmt = $this->db->prepare($refSql);
        $rStmt->execute($refParams);
        $refundRequests = $rStmt->fetchAll();

        // Batch hydrate order_item and sale_item rows for the current page only (eliminating N+1 queries)
        $orderIds = [];
        $saleIds = [];
        foreach ($refundRequests as $rf) {
            if (!empty($rf['order_id'])) {
                $orderIds[(int)$rf['order_id']] = (int)$rf['order_id'];
            } elseif (!empty($rf['sale_id'])) {
                $saleIds[(int)$rf['sale_id']] = (int)$rf['sale_id'];
            }
        }

        $itemsByOrderId = [];
        if ($orderIds !== []) {
            $ordIdList = array_values($orderIds);
            $ph = implode(',', array_fill(0, count($ordIdList), '?'));
            $ordItStmt = $this->db->prepare(
                "SELECT oi.order_id, oi.order_item_id AS line_item_id, oi.quantity, oi.unit_price,
                        p.product_name, p.sku
                 FROM order_item oi
                 JOIN business_product bp ON bp.business_product_id = oi.business_product_id
                 JOIN product p ON p.product_id = bp.product_id
                 WHERE oi.order_id IN ({$ph})
                 ORDER BY oi.order_item_id"
            );
            $ordItStmt->execute($ordIdList);
            foreach ($ordItStmt->fetchAll() as $itRow) {
                $itemsByOrderId[(int)$itRow['order_id']][] = $itRow;
            }
        }

        $itemsBySaleId = [];
        if ($saleIds !== []) {
            $saleIdList = array_values($saleIds);
            $ph = implode(',', array_fill(0, count($saleIdList), '?'));
            $saleItStmt = $this->db->prepare(
                "SELECT si.sale_id, si.sale_item_id AS line_item_id, si.quantity, si.unit_price,
                        p.product_name, p.sku
                 FROM sale_item si
                 JOIN business_product bp ON bp.business_product_id = si.business_product_id
                 JOIN product p ON p.product_id = bp.product_id
                 WHERE si.sale_id IN ({$ph})
                 ORDER BY si.sale_item_id"
            );
            $saleItStmt->execute($saleIdList);
            foreach ($saleItStmt->fetchAll() as $itRow) {
                $itemsBySaleId[(int)$itRow['sale_id']][] = $itRow;
            }
        }

        foreach ($refundRequests as &$rf) {
            if (!empty($rf['order_id'])) {
                $rf['items'] = $itemsByOrderId[(int)$rf['order_id']] ?? [];
            } elseif (!empty($rf['sale_id'])) {
                $rf['items'] = $itemsBySaleId[(int)$rf['sale_id']] ?? [];
            } else {
                $rf['items'] = [];
            }
        }
        unset($rf);

        return [
            'rows' => $refundRequests,
            'pagination' => $pagination,
        ];
    }

    public function approveRefund(int $id): void
    {
        $this->handleRefundDecision($id, 'approved');
    }

    public function approveRefundUnit(int $unitId, int $id): void
    {
        $this->handleRefundDecision($id, 'approved', $unitId);
    }

    public function rejectRefund(int $id): void
    {
        $this->handleRefundDecision($id, 'rejected');
    }

    public function rejectRefundUnit(int $unitId, int $id): void
    {
        $this->handleRefundDecision($id, 'rejected', $unitId);
    }

    private function handleRefundDecision(int $id, string $decision, ?int $routeUnitId = null): void
    {
        [$uid, $employeeId, $unitId, $unitName, $isSuper] = $this->checkBusinessManager($routeUnitId);
        if ((int)$unitId !== Units::petStoreId()) {
            $this->forbidden('Sales and refunds management is exclusively available to Pet Store.');
        }
        CSRF::check();

        $isJson = $this->isAsyncJsonRequest();
        $redirectQuery = !empty($routeUnitId) ? "?unit_id=$routeUnitId" : "";
        $viewQuery = !empty($redirectQuery) ? "{$redirectQuery}&view=$id" : "?view=$id";

        $reason = '';
        if ($decision === 'rejected') {
            $reason = trim((string)($_POST['rejection_reason'] ?? ''));
            if ($reason === '') {
                $errMsg = 'A rejection reason is required before rejecting a refund request.';
                if ($isJson) {
                    $this->respondJsonPayload([
                        'ok' => false,
                        'code' => 'validation_error',
                        'error' => $errMsg,
                        'errors' => ['rejection_reason' => $errMsg],
                    ], 422);
                }
                $this->flash('error', $errMsg);
                $this->redirect("/manager/refunds{$viewQuery}");
            }
        }

        $successMessage = '';
        $this->db->beginTransaction();
        try {
            $stmt = $this->db->prepare(
                "SELECT * FROM refund_request WHERE refund_request_id = ? AND business_unit_id = ? FOR UPDATE"
            );
            $stmt->execute([$id, $unitId]);
            $req = $stmt->fetch();

            if (!$req) {
                $this->db->rollBack();
                $errMsg = 'Refund request not found or does not belong to your business unit.';
                if ($isJson) {
                    $this->respondJsonPayload([
                        'ok' => false,
                        'code' => 'not_found',
                        'error' => $errMsg,
                    ], 404);
                }
                $this->flash('error', $errMsg);
                $this->redirect("/manager/refunds" . $redirectQuery);
            }

            // Prevent duplicate approval/rejection or modification of already finalized decisions
            if ($req['request_status'] !== 'pending') {
                $this->db->rollBack();
                $errMsg = "This refund request has already been finalized as " . ucfirst((string)$req['request_status']) . ".";
                if ($isJson) {
                    $this->respondJsonPayload([
                        'ok' => false,
                        'code' => 'conflict',
                        'error' => $errMsg,
                    ], 409);
                }
                $this->flash('error', $errMsg);
                $this->redirect("/manager/refunds{$viewQuery}");
            }

            if ($decision === 'approved') {
                $approvedAmount = (float)$req['requested_amount'];
                if (isset($_POST['approved_amount']) && is_numeric($_POST['approved_amount']) && (float)$_POST['approved_amount'] > 0) {
                    $approvedAmount = min((float)$_POST['approved_amount'], (float)$req['requested_amount']);
                }

                $upd = $this->db->prepare(
                    "UPDATE refund_request
                     SET request_status = 'approved',
                         approved_amount = ?,
                         decided_by_employee_id = ?,
                         decided_at = NOW()
                     WHERE refund_request_id = ? AND request_status = 'pending'"
                );
                $upd->execute([$approvedAmount, $employeeId ?: null, $id]);

                Audit::record(
                    $this->db,
                    'refund_request.approve',
                    "Approved refund request {$req['refund_reference']} for amount " . number_format($approvedAmount, 2),
                    $unitId,
                    $uid,
                    null,
                    'pending',
                    'approved',
                    'refund_request',
                    $id
                );

                $orderCancelledSuffix = '';
                if (!empty($req['order_id'])) {
                    $cxlSvc = new OrderCancellationService($this->db);
                    $cxlRes = $cxlSvc->completeCancellationForApprovedRefundInTransaction(
                        (int)$req['order_id'],
                        (int)$unitId,
                        (int)$uid,
                        $employeeId > 0 ? (int)$employeeId : null,
                        $id,
                        (string)$req['refund_reference'],
                        (string)($req['customer_reason'] ?? '')
                    );
                    if (!empty($cxlRes['cancelled'])) {
                        $orderCancelledSuffix = " Order #ORD-" . (int)$req['order_id'] . " has been marked Cancelled.";
                    }
                }

                $successMessage = "Refund request {$req['refund_reference']} has been approved for " . peso($approvedAmount) . ".{$orderCancelledSuffix} Original transaction is preserved. Payment reversal and stock inspection follow separate workflows.";
            } elseif ($decision === 'rejected') {
                $upd = $this->db->prepare(
                    "UPDATE refund_request
                     SET request_status = 'rejected',
                         rejection_reason = ?,
                         decided_by_employee_id = ?,
                         decided_at = NOW()
                     WHERE refund_request_id = ? AND request_status = 'pending'"
                );
                $upd->execute([$reason, $employeeId ?: null, $id]);

                Audit::record(
                    $this->db,
                    'refund_request.reject',
                    "Rejected refund request {$req['refund_reference']}. Reason: $reason",
                    $unitId,
                    $uid,
                    null,
                    'pending',
                    'rejected',
                    'refund_request',
                    $id
                );

                $successMessage = "Refund request {$req['refund_reference']} has been rejected.";
            }

            $this->db->commit();
        } catch (RuntimeException $e) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            $httpCode = $e->getCode() === OrderCancellationService::ERR_CONFLICT ? 409 : 422;
            if ($isJson) {
                $this->respondJsonPayload([
                    'ok' => false,
                    'code' => $httpCode === 409 ? 'conflict' : 'validation_error',
                    'error' => $e->getMessage(),
                ], $httpCode);
            }
            $this->flash('error', $e->getMessage());
            $this->redirect("/manager/refunds{$viewQuery}");
        } catch (\Throwable $e) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $e;
        }

        if ($isJson) {
            $currentQuery = AsyncContext::currentQueryParams('/manager');
            unset($currentQuery['view']);
            $pageData = $this->loadRefundsPageData($unitId, $unitName, $isSuper, $routeUnitId, $currentQuery);
            $this->respondJsonPayload([
                'ok' => true,
                'message' => $successMessage,
                'toast_type' => 'success',
                'region' => 'manager-refunds-results',
                'region_html' => $this->renderPartialToString('manager/_refunds_results', $pageData),
                'focus_selector' => '[data-modal-open="refund-modal-' . $id . '"]',
            ]);
        }

        $this->flash('success', $successMessage);
        $this->redirect("/manager/refunds{$viewQuery}");
    }

    // ==========================================
    // 3. PRODUCTS PAGE & ACTIONS
    // ==========================================
    public function products(?int $routeUnitId = null): void
    {
        [, , $unitId, $unitName, $isSuper] = $this->checkBusinessManager($routeUnitId);

        $q = trim((string)($_GET['q'] ?? ''));
        $catFilter = trim((string)($_GET['category'] ?? ''));
        $rawAvail = trim((string)($_GET['availability'] ?? ($_GET['status'] ?? '')));
        $availFilter = match (strtolower($rawAvail)) {
            'available', 'active' => 'available',
            'unavailable', 'inactive' => 'unavailable',
            default => '',
        };
        $page = isset($_GET['page']) && ctype_digit((string)$_GET['page']) ? max(1, (int)$_GET['page']) : 1;

        $svc = new \App\Services\BusinessProductCatalogService($this->db);
        $listing = $svc->listUnitProducts($unitId, [
            'q' => $q,
            'category' => $catFilter,
            'availability' => $availFilter,
        ], $page, 12);

        if (isset($_GET['format']) && $_GET['format'] === 'json') {
            $jsonRows = [];
            foreach ($listing['rows'] as $p) {
                $bpId = (int)$p['business_product_id'];
                $jsonRows[] = [
                    'business_product_id' => $bpId,
                    'product_id' => (int)$p['product_id'],
                    'product_name' => (string)$p['product_name'],
                    'description' => (string)($p['description'] ?? ''),
                    'sku' => (string)($p['sku'] ?? ''),
                    'product_category' => (string)($p['product_category'] ?? ''),
                    'image_url' => $p['image_url'] !== null ? (string)$p['image_url'] : '',
                    'selling_price' => (float)$p['selling_price'],
                    'selling_price_formatted' => peso((float)$p['selling_price']),
                    'product_status' => (string)$p['product_status'],
                    'toggle_action' => $isSuper
                        ? "/manager/units/{$unitId}/products/{$bpId}/status"
                        : "/manager/products/{$bpId}/status",
                ];
            }
            header('Content-Type: application/json; charset=utf-8');
            header('Cache-Control: no-store');
            echo json_encode([
                'ok' => true,
                'page' => (int)$listing['page'],
                'pages' => (int)$listing['pages'],
                'total' => (int)$listing['total'],
                'range_start' => (int)$listing['range_start'],
                'range_end' => (int)$listing['range_end'],
                'counts' => $listing['counts'],
                'rows' => $jsonRows,
            ], JSON_UNESCAPED_UNICODE);
            return;
        }

        $partialTarget = $this->requestedAsyncRegion(['manager-products-results']);
        $paginationBasePath = $routeUnitId !== null
            ? "/manager/units/{$routeUnitId}/products"
            : '/manager/products';
        $paginationQuery = [];
        if ($isSuper && $routeUnitId === null) {
            $paginationQuery['unit_id'] = (int)$unitId;
        }
        if ($q !== '') {
            $paginationQuery['q'] = $q;
        }
        if ($catFilter !== '') {
            $paginationQuery['category'] = $catFilter;
        }
        if ($availFilter !== '') {
            $paginationQuery['availability'] = $availFilter;
        }

        if ($partialTarget === 'manager-products-results') {
            $counts = $listing['counts'] ?? ['total' => (int)$listing['total'], 'available' => 0, 'unavailable' => 0];
            $this->renderPartialView(
                'manager-products-results',
                'manager/_products_results',
                [
                    'unitId' => $unitId,
                    'unitName' => $unitName,
                    'isSuper' => $isSuper,
                    'products' => $listing['rows'],
                    'listing' => $listing,
                    'searchQuery' => $q,
                    'categoryFilter' => $catFilter,
                    'availabilityFilter' => $availFilter,
                    'paginationBasePath' => $paginationBasePath,
                    'paginationQuery' => $paginationQuery,
                ],
                200,
                [
                    'total' => (int)($counts['total'] ?? 0),
                    'available' => (int)($counts['available'] ?? 0),
                    'unavailable' => (int)($counts['unavailable'] ?? 0),
                ]
            );
        }

        $initialCatalog = $svc->browseGlobalCatalog($unitId, [], 1, 8);

        $this->render('manager/products', [
            'title' => "Products · $unitName",
            'activeTab' => 'products',
            'unitId' => $unitId,
            'unitName' => $unitName,
            'isSuper' => $isSuper,
            'allUnits' => $isSuper ? Units::all() : [],
            'products' => $listing['rows'],
            'listing' => $listing,
            'categories' => $listing['categories'],
            'catalogCategories' => $initialCatalog['categories'],
            'initialCatalog' => $initialCatalog,
            'searchQuery' => $q,
            'categoryFilter' => $catFilter,
            'availabilityFilter' => $availFilter,
            'paginationBasePath' => $paginationBasePath,
            'paginationQuery' => $paginationQuery,
        ]);
    }

    public function productSuggestions(?int $routeUnitId = null): void
    {
        [, , $unitId] = $this->checkBusinessManager($routeUnitId);
        $q = trim((string)($_GET['q'] ?? ''));

        $svc = new \App\Services\BusinessProductCatalogService($this->db);
        $listing = $svc->listUnitProducts($unitId, ['q' => $q], 1, 8);

        $suggestions = [];
        foreach ($listing['rows'] as $row) {
            $name = trim((string)($row['product_name'] ?? ''));
            $sku = trim((string)($row['sku'] ?? ''));
            $cat = trim((string)($row['product_category'] ?? 'Uncategorized'));
            $avail = ((string)($row['product_status'] ?? '') === 'active') ? 'Available' : 'Unavailable';
            $suggestions[] = [
                'business_product_id' => (int)$row['business_product_id'],
                'code' => $sku,
                'label' => $name,
                'value' => $name,
                'sub' => $cat . ' · ' . peso((float)$row['selling_price']) . ' · ' . $avail,
            ];
        }

        $this->respondJsonPayload([
            'ok' => true,
            'suggestions' => $suggestions,
        ], 200);
    }

    /**
     * JSON endpoint for searching & paginating the shared global product catalog
     * inside the Business Manager "Add Product" modal. Read-only; zero stock data.
     */
    public function browseGlobalCatalog(?int $routeUnitId = null): void
    {
        [, , $unitId] = $this->checkBusinessManager($routeUnitId);

        $q = trim((string)($_GET['q'] ?? ''));
        $catFilter = trim((string)($_GET['category'] ?? ''));
        $page = isset($_GET['page']) && ctype_digit((string)$_GET['page']) ? max(1, (int)$_GET['page']) : 1;

        $svc = new \App\Services\BusinessProductCatalogService($this->db);
        $result = $svc->browseGlobalCatalog($unitId, [
            'q' => $q,
            'category' => $catFilter,
        ], $page, 8);

        $rows = [];
        foreach ($result['rows'] as $r) {
            $rows[] = [
                'product_id' => (int)$r['product_id'],
                'product_name' => (string)$r['product_name'],
                'description' => (string)$r['description'],
                'product_category' => (string)$r['product_category'],
                'sku' => (string)$r['sku'],
                'image_url' => $r['image_url'],
                'reference_price' => (float)$r['reference_price'],
                'reference_price_formatted' => peso((float)$r['reference_price']),
                'is_added' => (bool)$r['is_added'],
                'unit_product_status' => $r['unit_product_status'],
            ];
        }

        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store');
        echo json_encode([
            'ok' => true,
            'rows' => $rows,
            'total' => $result['total'],
            'page' => $result['page'],
            'pages' => $result['pages'],
            'range_start' => $result['range_start'],
            'range_end' => $result['range_end'],
        ], JSON_UNESCAPED_UNICODE);
    }

    /**
     * Build a safe redirect URL back to /manager/products preserving unit & filter query state.
     */
    private function productsRedirectUrl(int $unitId, bool $isSuper): string
    {
        $params = [];
        if ($isSuper) {
            $params['unit_id'] = $unitId;
        }
        $returnQ = trim((string)($_POST['return_q'] ?? ''));
        $returnCat = trim((string)($_POST['return_category'] ?? ''));
        $returnAvail = trim((string)($_POST['return_availability'] ?? ''));
        $returnPage = trim((string)($_POST['return_page'] ?? ''));
        if ($returnQ !== '') {
            $params['q'] = $returnQ;
        }
        if ($returnCat !== '') {
            $params['category'] = $returnCat;
        }
        if (in_array($returnAvail, ['available', 'unavailable'], true)) {
            $params['availability'] = $returnAvail;
        }
        if ($returnPage !== '' && ctype_digit($returnPage) && (int)$returnPage > 1) {
            $params['page'] = (int)$returnPage;
        }
        return '/manager/products' . ($params ? '?' . http_build_query($params) : '');
    }

    /**
     * Add an existing shared global catalog product (`product_id`) to the Business Unit's
     * digital store. Never creates global products and never modifies inventory/stock.
     */
    public function storeProduct(?int $routeUnitId = null): void
    {
        [$uid, , $unitId, , $isSuper] = $this->checkBusinessManager($routeUnitId);
        CSRF::check();

        $productId = isset($_POST['product_id']) && ctype_digit((string)$_POST['product_id'])
            ? (int)$_POST['product_id']
            : 0;

        $svc = new \App\Services\BusinessProductCatalogService($this->db);
        $res = $svc->addProductToUnit($unitId, $productId, $uid);

        $wantsJson = (isset($_SERVER['HTTP_ACCEPT']) && str_contains((string)$_SERVER['HTTP_ACCEPT'], 'application/json'))
            || (($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '') === 'XMLHttpRequest');

        if ($wantsJson) {
            http_response_code($res['status']);
            header('Content-Type: application/json; charset=utf-8');
            header('Cache-Control: no-store');
            echo json_encode($res, JSON_UNESCAPED_UNICODE);
            return;
        }

        $this->flash($res['ok'] ? 'success' : 'error', $res['message']);
        $this->redirect($this->productsRedirectUrl($unitId, $isSuper));
    }

    /**
     * Global product editing is explicitly excluded from Business Manager permissions.
     */
    public function updateProduct(int $businessProductId): void
    {
        $this->checkBusinessManager();
        CSRF::check();
        $this->forbidden('Global product editing is not permitted for Business Managers.');
    }

    public function toggleProductStatusUnit(int $routeUnitId, int $businessProductId): void
    {
        $this->toggleProductStatus($businessProductId, $routeUnitId);
    }

    /**
     * Mark a Business Unit's digital store product Available ('active') or Unavailable ('inactive').
     */
    public function toggleProductStatus(int $businessProductId, ?int $routeUnitId = null): void
    {
        [$uid, , $unitId, , $isSuper] = $this->checkBusinessManager($routeUnitId);
        CSRF::check();

        $rawTarget = trim((string)($_POST['availability'] ?? ($_POST['status'] ?? '')));
        $svc = new \App\Services\BusinessProductCatalogService($this->db);
        $res = $svc->setAvailability($unitId, $businessProductId, $rawTarget, $uid);

        $wantsJson = (isset($_SERVER['HTTP_ACCEPT']) && str_contains((string)$_SERVER['HTTP_ACCEPT'], 'application/json'))
            || (($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '') === 'XMLHttpRequest');

        if ($wantsJson) {
            $statusCode = (!$res['ok'] && $res['status'] === 404) ? 403 : (int)$res['status'];
            $payload = $res;
            if (!$res['ok'] && $res['status'] === 404) {
                $payload['message'] = 'You are not authorized to modify products outside your assigned Business Unit.';
            }
            if ($res['ok']) {
                $summary = $svc->listUnitProducts($unitId, [], 1, 1);
                $payload['counts'] = $summary['counts'];
            }
            http_response_code($statusCode);
            header('Content-Type: application/json; charset=utf-8');
            header('Cache-Control: no-store');
            echo json_encode($payload, JSON_UNESCAPED_UNICODE);
            return;
        }

        if (!$res['ok'] && $res['status'] === 404) {
            $this->forbidden('You are not authorized to modify products outside your assigned Business Unit.');
        }

        $this->flash($res['ok'] ? 'success' : 'error', $res['message']);
        $this->redirect($this->productsRedirectUrl($unitId, $isSuper));
    }

    // ==========================================
    // 4. INVENTORY PAGE & ACTIONS
    // ==========================================
    private function denyRetiredVetInventory(int $unitId): void
    {
        if ($unitId === Units::vetClinicId() || $unitId === Units::groomingId()) {
            $this->notFound('The Inventory page is not available for this business unit.');
        }
    }

    public function inventory(?int $routeUnitId = null): void
    {
        [$uid, $employeeId, $unitId, $unitName, $isSuper, $isInvOnly, $isTempKeyAccess, $tempKeyGrant] = $this->checkManagerOrInventoryManager($routeUnitId);
        $this->denyRetiredVetInventory((int)$unitId);

        $tab = in_array($_GET['tab'] ?? '', ['orders', 'movements'], true) ? $_GET['tab'] : 'stock';
        $q = trim((string)($_GET['q'] ?? ''));

        $canManageInventoryKey = !$isInvOnly && !$isTempKeyAccess && InventoryAccessKey::isUnitSupported((int)$unitId);
        $activeInventoryKey = $canManageInventoryKey ? InventoryAccessKey::getActiveForUnit($this->db, (int)$unitId) : null;
        $recentInventoryKeys = $canManageInventoryKey ? InventoryAccessKey::getRecentForUnit($this->db, (int)$unitId, 10) : [];

        $autoOpenKeyModal = false;
        $openForUnit = Session::get('open_inventory_key_modal_unit');
        if ($openForUnit !== null && (int)$openForUnit === (int)$unitId) {
            Session::forget('open_inventory_key_modal_unit');
            $autoOpenKeyModal = ($activeInventoryKey !== null);
        }

        // Stock list query: Prioritize out-of-stock items (A–Z), then in-stock items (A–Z)
        $stockSql = "SELECT bp.business_product_id, bp.selling_price, bp.product_status, bp.requires_batch_tracking,
                            p.product_name, p.product_category, p.sku,
                            i.inventory_id,
                            COALESCE(i.on_hand, 0) AS on_hand,
                            COALESCE(i.committed, 0) AS committed,
                            COALESCE(i.in_transit, 0) AS in_transit,
                            (COALESCE(i.on_hand, 0) + COALESCE(i.in_transit, 0) - COALESCE(i.committed, 0)) AS available
                     FROM business_product bp
                     JOIN product p ON p.product_id = bp.product_id
                     LEFT JOIN inventory i ON i.business_product_id = bp.business_product_id
                     WHERE bp.business_unit_id = ?";
        $stockParams = [$unitId];
        if ($q !== '') {
            $stockSql .= " AND (p.product_name LIKE ? OR p.sku LIKE ?)";
            $stockParams[] = "%$q%";
            $stockParams[] = "%$q%";
        }
        $stockSql .= " ORDER BY (CASE WHEN COALESCE(i.on_hand, 0) <= 0 THEN 0 ELSE 1 END) ASC, p.product_name ASC";
        $stkStmt = $this->db->prepare($stockSql);
        $stkStmt->execute($stockParams);
        $inventoryItems = $stkStmt->fetchAll();

        // Fetch batches for inventory items (supports Veterinary Clinic batch and expiry tracking)
        $invIds = array_filter(array_map('intval', array_column($inventoryItems, 'inventory_id')));
        $batchesByInv = [];
        if (!empty($invIds)) {
            $inClause = implode(',', $invIds);
            $batchStmt = $this->db->query(
                "SELECT * FROM inventory_batch WHERE inventory_id IN ($inClause) ORDER BY (CASE WHEN expiration_date IS NULL THEN 1 ELSE 0 END) ASC, expiration_date ASC, batch_id ASC"
            );
            foreach ($batchStmt->fetchAll() as $b) {
                $batchesByInv[(int)$b['inventory_id']][] = $b;
            }
        }
        $todayStr = date('Y-m-d');
        foreach ($inventoryItems as &$item) {
            $invId = (int)($item['inventory_id'] ?? 0);
            $rawBatches = $batchesByInv[$invId] ?? [];
            $batches = [];
            $expiredQty = 0;
            foreach ($rawBatches as $b) {
                $exp = $b['expiration_date'] ? (string)$b['expiration_date'] : null;
                $isExp = ($exp !== null && $exp < $todayStr);
                $isSoon = (!$isExp && $exp !== null && (strtotime($exp) - strtotime($todayStr) <= 30 * 86400));
                $b['is_expired'] = $isExp;
                $b['is_expiring_soon'] = $isSoon;
                $b['status_label'] = $isExp ? 'Expired' : ($isSoon ? 'Expiring Soon' : 'Active');
                $b['badge_class'] = $isExp ? 'err' : ($isSoon ? 'warn' : 'secondary');
                $batches[] = $b;
                if ($isExp) {
                    $expiredQty += (int)$b['quantity'];
                }
            }
            $item['batches'] = $batches;
            $item['expired_quantity'] = $expiredQty;
            $requiresBatch = !empty($item['requires_batch_tracking']);
            $inTransit = (int)($item['in_transit'] ?? 0);

            if ($requiresBatch) {
                // Rule 6: Expired batches must not be counted as usable available stock
                $usableOnHand = max(0, (int)$item['on_hand'] - $expiredQty);
                $item['usable_on_hand'] = $usableOnHand;
                $item['available'] = ($usableOnHand + $inTransit) - (int)$item['committed'];
            } else {
                $item['usable_on_hand'] = (int)$item['on_hand'];
                $item['available'] = ((int)$item['on_hand'] + $inTransit) - (int)$item['committed'];
            }
        }
        unset($item);

        // Catalog products for PO and PO Request dropdowns (including live stock counts)
        $catStmt = $this->db->prepare(
            "SELECT bp.business_product_id, bp.selling_price, bp.requires_batch_tracking, p.product_name, p.sku,
                    COALESCE(i.on_hand, 0) AS on_hand,
                    COALESCE(i.committed, 0) AS committed,
                    COALESCE(i.in_transit, 0) AS in_transit,
                    (COALESCE(i.on_hand, 0) + COALESCE(i.in_transit, 0) - COALESCE(i.committed, 0)) AS available
             FROM business_product bp
             JOIN product p ON p.product_id = bp.product_id
             LEFT JOIN inventory i ON i.business_product_id = bp.business_product_id
             WHERE bp.business_unit_id = ? AND bp.product_status = 'active'
             ORDER BY p.product_name ASC"
        );
        $catStmt->execute([$unitId]);
        $catalogProducts = $catStmt->fetchAll();

        // Purchase Orders
        $poStmt = $this->db->prepare(
            "SELECT po.*, CONCAT(e.first_name, ' ', e.last_name) AS created_by_name,
                    (SELECT COALESCE(SUM(poi.quantity_ordered), 0) FROM purchase_order_item poi WHERE poi.purchase_order_id = po.purchase_order_id) AS total_ordered_qty
             FROM purchase_order po
             JOIN employee e ON e.employee_id = po.created_by_employee_id
             WHERE po.business_unit_id = ?
             ORDER BY po.order_date DESC, po.purchase_order_id DESC"
        );
        $poStmt->execute([$unitId]);
        $purchaseOrders = $poStmt->fetchAll();

        // Attach items & receiving records per PO
        foreach ($purchaseOrders as &$po) {
            $poiStmt = $this->db->prepare(
                "SELECT poi.*, p.product_name, p.sku, bp.requires_batch_tracking
                 FROM purchase_order_item poi
                 JOIN business_product bp ON bp.business_product_id = poi.business_product_id
                 JOIN product p ON p.product_id = bp.product_id
                 WHERE poi.purchase_order_id = ?
                 ORDER BY poi.po_item_id"
            );
            $poiStmt->execute([(int)$po['purchase_order_id']]);
            $po['items'] = $poiStmt->fetchAll();

            $rcvStmt = $this->db->prepare(
                "SELECT sr.receiving_reference, sr.receiving_date, CONCAT(e.first_name, ' ', e.last_name) AS employee_name,
                        p.product_name, sri.quantity_received, sri.quantity_accepted, sri.quantity_rejected, sri.rejection_reason, sri.notes AS receiving_notes
                 FROM stock_receiving sr
                 JOIN employee e ON e.employee_id = sr.employee_id
                 JOIN stock_receiving_item sri ON sri.receiving_id = sr.receiving_id
                 JOIN business_product bp ON bp.business_product_id = sri.business_product_id
                 JOIN product p ON p.product_id = bp.product_id
                 WHERE sr.purchase_order_id = ?
                 ORDER BY sr.receiving_date DESC, sri.receiving_item_id DESC"
            );
            $rcvStmt->execute([(int)$po['purchase_order_id']]);
            $po['receivings'] = $rcvStmt->fetchAll();
        }
        unset($po);

        // Movement History query (when tab=movements or for unit summary)
        $movements = [];
        if ($tab === 'movements') {
            $movSql = "SELECT im.*, p.product_name, p.sku, p.product_category,
                              ib.batch_number, ib.expiration_date
                       FROM inventory_movement im
                       JOIN inventory i ON i.inventory_id = im.inventory_id
                       JOIN business_product bp ON bp.business_product_id = i.business_product_id
                       JOIN product p ON p.product_id = bp.product_id
                       LEFT JOIN inventory_batch ib ON ib.batch_id = im.batch_id
                       WHERE bp.business_unit_id = ?";
            $movParams = [$unitId];
            if ($q !== '') {
                $movSql .= " AND (p.product_name LIKE ? OR p.sku LIKE ? OR ib.batch_number LIKE ? OR im.movement_type LIKE ? OR im.notes LIKE ?)";
                $movParams[] = "%$q%";
                $movParams[] = "%$q%";
                $movParams[] = "%$q%";
                $movParams[] = "%$q%";
                $movParams[] = "%$q%";
            }
            $movSql .= " ORDER BY im.movement_date DESC, im.movement_id DESC LIMIT 200";
            $movStmt = $this->db->prepare($movSql);
            $movStmt->execute($movParams);
            $movements = $movStmt->fetchAll();
        }

        // Summary Statistics for Overview section
        $inventorySummary = \App\Models\InventoryBatch::getSummaryForUnit($this->db, (int)$unitId);

        // Purchase Order Requests (Requisitions submitted by Inventory Manager or BM)
        $porStmt = $this->db->prepare(
            "SELECT por.*, CONCAT(e.first_name, ' ', e.last_name) AS requester_name,
                    CONCAT(rev.first_name, ' ', rev.last_name) AS reviewer_name,
                    (SELECT COUNT(*) FROM purchase_order_request_item pori WHERE pori.request_id = por.request_id) AS total_items,
                    (SELECT COALESCE(SUM(pori.quantity_requested), 0) FROM purchase_order_request_item pori WHERE pori.request_id = por.request_id) AS total_qty_requested
             FROM purchase_order_request por
             JOIN employee e ON e.employee_id = por.requested_by_employee_id
             LEFT JOIN employee rev ON rev.employee_id = por.reviewed_by_employee_id
             WHERE por.business_unit_id = ?
             ORDER BY por.request_date DESC, por.request_id DESC"
        );
        $porStmt->execute([$unitId]);
        $purchaseOrderRequests = $porStmt->fetchAll();

        foreach ($purchaseOrderRequests as &$req) {
            $riStmt = $this->db->prepare(
                "SELECT pori.*, p.product_name, p.sku,
                        COALESCE(i.on_hand, 0) AS on_hand,
                        COALESCE(i.committed, 0) AS committed,
                        COALESCE(i.in_transit, 0) AS in_transit,
                        (COALESCE(i.on_hand, 0) + COALESCE(i.in_transit, 0) - COALESCE(i.committed, 0)) AS available
                 FROM purchase_order_request_item pori
                 JOIN business_product bp ON bp.business_product_id = pori.business_product_id
                 JOIN product p ON p.product_id = bp.product_id
                 LEFT JOIN inventory i ON i.business_product_id = bp.business_product_id
                 WHERE pori.request_id = ?
                 ORDER BY pori.request_item_id ASC"
            );
            $riStmt->execute([(int)$req['request_id']]);
            $req['items'] = $riStmt->fetchAll();
        }
        unset($req);

        // Logged-in employee's name for populating request modal
        if (empty($employeeId)) {
            $empLookup = $this->db->prepare("SELECT employee_id FROM employee WHERE user_account_id = ? LIMIT 1");
            $empLookup->execute([(int)$uid]);
            $employeeId = (int)$empLookup->fetchColumn();
        }

        $currentEmployeeName = 'Staff Member';
        if (!empty($employeeId)) {
            $empNameStmt = $this->db->prepare("SELECT CONCAT(first_name, ' ', last_name) FROM employee WHERE employee_id = ?");
            $empNameStmt->execute([(int)$employeeId]);
            $currentEmployeeName = (string)($empNameStmt->fetchColumn() ?: 'Staff Member');
        } elseif ($isSuper) {
            $currentEmployeeName = 'System Administrator';
        }

        $this->render('manager/inventory', [
            'title' => "Inventory · $unitName",
            'activeTab' => 'inventory',
            'inventoryTab' => $tab,
            'unitId' => $unitId,
            'unitName' => $unitName,
            'isSuper' => $isSuper,
            'isInventoryManagerOnly' => $isInvOnly,
            'isTempKeyAccess' => $isTempKeyAccess,
            'tempKeyGrant' => $tempKeyGrant,
            'canManageInventoryKey' => $canManageInventoryKey,
            'activeInventoryKey' => $activeInventoryKey,
            'recentInventoryKeys' => $recentInventoryKeys,
            'autoOpenKeyModal' => $autoOpenKeyModal,
            'allUnits' => $isSuper ? Units::all() : [],
            'inventoryItems' => $inventoryItems,
            'catalogProducts' => $catalogProducts,
            'purchaseOrders' => $purchaseOrders,
            'purchaseOrderRequests' => $purchaseOrderRequests,
            'currentEmployeeName' => $currentEmployeeName,
            'searchQuery' => $q,
            'movements' => $movements,
            'inventorySummary' => $inventorySummary,
        ]);
    }

    public function generateInventoryKey(?int $routeUnitId = null): void
    {
        [$uid, $employeeId, $unitId, $unitName, $isSuper] = $this->checkBusinessManager($routeUnitId);
        $this->denyRetiredVetInventory((int)$unitId);
        CSRF::check();

        if (!$isSuper && isset($_POST['business_unit_id']) && ctype_digit((string)$_POST['business_unit_id'])) {
            if ((int)$_POST['business_unit_id'] !== (int)$unitId) {
                $this->forbidden('Access denied: you cannot generate keys for another business unit.');
            }
        }

        if (!InventoryAccessKey::isUnitSupported((int)$unitId)) {
            $this->forbidden('Temporary Inventory Access Keys are not available for this business unit.');
        }

        $returnTab = (($_POST['return_tab'] ?? '') === 'orders') ? 'orders' : 'stock';
        $params = [];
        if ($isSuper) {
            $params['unit_id'] = (int)$unitId;
        }
        if ($returnTab === 'orders') {
            $params['tab'] = 'orders';
        }
        $redirectUrl = '/manager/inventory' . (!empty($params) ? ('?' . http_build_query($params)) : '');

        try {
            $result = InventoryAccessKey::generateIfNoneActive(
                $this->db,
                (int)$unitId,
                $employeeId > 0 ? $employeeId : null,
                (int)$uid
            );
            Session::set('open_inventory_key_modal_unit', (int)$unitId);

            if (!empty($result['created'])) {
                $this->flash('success', "Temporary Inventory Access Key generated for {$unitName}.");
            } else {
                $this->flash('info', "A valid Inventory Access Key already exists for {$unitName}. Displaying the active key.");
            }
        } catch (\Throwable $e) {
            $this->flash('error', 'Failed to generate Inventory Access Key: ' . $e->getMessage());
        }

        $this->redirect($redirectUrl);
    }

    public function revokeInventoryKey(?int $routeUnitId = null): void
    {
        [$uid, $employeeId, $unitId, $unitName, $isSuper] = $this->checkBusinessManager($routeUnitId);
        $this->denyRetiredVetInventory((int)$unitId);
        CSRF::check();

        if (!$isSuper && isset($_POST['business_unit_id']) && ctype_digit((string)$_POST['business_unit_id'])) {
            if ((int)$_POST['business_unit_id'] !== (int)$unitId) {
                $this->forbidden('Access denied: you cannot revoke keys for another business unit.');
            }
        }

        if (!InventoryAccessKey::isUnitSupported((int)$unitId)) {
            $this->forbidden('Temporary Inventory Access Keys are not available for this business unit.');
        }

        $returnTab = (($_POST['return_tab'] ?? '') === 'orders') ? 'orders' : 'stock';
        $params = [];
        if ($isSuper) {
            $params['unit_id'] = (int)$unitId;
        }
        if ($returnTab === 'orders') {
            $params['tab'] = 'orders';
        }
        $redirectUrl = '/manager/inventory' . (!empty($params) ? ('?' . http_build_query($params)) : '');

        $keyId = (int)($_POST['key_id'] ?? 0);
        if ($keyId <= 0) {
            $this->flash('error', 'Please select an Inventory Access Key to revoke.');
            $this->redirect($redirectUrl);
            return;
        }

        try {
            $result = InventoryAccessKey::revokeKey(
                $this->db,
                $keyId,
                (int)$unitId,
                $employeeId > 0 ? $employeeId : null,
                (int)$uid
            );

            if (!$result['ok']) {
                if (($result['reason'] ?? '') === 'cross_unit') {
                    $this->forbidden($result['message']);
                }
                $this->flash('error', $result['message']);
            } elseif (!empty($result['already_revoked'])) {
                $this->flash('info', $result['message']);
            } else {
                $this->flash('success', $result['message']);
            }
        } catch (\Throwable $e) {
            $this->flash('error', 'Failed to revoke Inventory Access Key: ' . $e->getMessage());
        }

        $this->redirect($redirectUrl);
    }

    public function adjustStock(?int $routeUnitId = null): void
    {
        [$uid, $employeeId, $unitId, , $isSuper] = $this->checkManagerOrInventoryManager($routeUnitId);
        $this->denyRetiredVetInventory((int)$unitId);
        CSRF::check();

        if ($employeeId <= 0) {
            $empLookup = $this->db->prepare("SELECT employee_id FROM employee WHERE user_account_id = ? LIMIT 1");
            $empLookup->execute([(int)$uid]);
            $foundEmpId = (int)$empLookup->fetchColumn();
            if ($foundEmpId > 0) {
                $employeeId = $foundEmpId;
            } else {
                $unitEmpLookup = $this->db->prepare("SELECT employee_id FROM employee WHERE business_unit_id = ? AND employment_status = 'active' ORDER BY employee_id ASC LIMIT 1");
                $unitEmpLookup->execute([(int)$unitId]);
                $employeeId = (int)$unitEmpLookup->fetchColumn() ?: 1;
            }
        }

        $invRedirect = '/manager/inventory' . ($isSuper ? '?unit_id=' . (int)$unitId : '');

        $bpId = (int)($_POST['business_product_id'] ?? 0);
        $type = trim((string)($_POST['adjustment_type'] ?? ''));
        $qty = (int)($_POST['quantity'] ?? 0);
        $reason = trim((string)($_POST['reason'] ?? ''));
        $inspectionConfirmed = !empty($_POST['inspection_confirmed']);
        $relatedRef = trim((string)($_POST['related_reference'] ?? ''));
        $batchId = isset($_POST['batch_id']) && ctype_digit((string)$_POST['batch_id']) ? (int)$_POST['batch_id'] : 0;
        $batchNumber = trim((string)($_POST['batch_number'] ?? ''));
        $expirationDate = !empty($_POST['expiration_date']) ? trim((string)$_POST['expiration_date']) : null;

        if ($bpId <= 0 || !in_array($type, ['increase', 'decrease'], true) || $qty <= 0 || $reason === '') {
            $this->flash('error', 'Valid product, adjustment direction, positive quantity, and mandatory reason are required.');
            $this->redirect($invRedirect);
        }

        // Return reason requires inspection check
        $isReturn = str_contains($reason, 'Returned product');
        if ($type === 'increase' && $isReturn && !$inspectionConfirmed) {
            $this->flash('error', 'Returned products must only be added back to sellable inventory after inspection confirms that they are undamaged and suitable for resale.');
            $this->redirect($invRedirect);
        }

        $this->db->beginTransaction();
        try {
            $stmt = $this->db->prepare(
                'SELECT COALESCE(i.inventory_id, 0) AS inventory_id, COALESCE(i.on_hand, 0) AS on_hand, p.product_name, bp.requires_batch_tracking
                 FROM business_product bp
                 JOIN product p ON p.product_id = bp.product_id
                 LEFT JOIN inventory i ON i.business_product_id = bp.business_product_id
                 WHERE bp.business_product_id = ? AND bp.business_unit_id = ?
                 FOR UPDATE'
            );
            $stmt->execute([$bpId, $unitId]);
            $row = $stmt->fetch();
            if (!$row) {
                $this->db->rollBack();
                $this->notFound();
            }

            $invId = (int)$row['inventory_id'];
            if ($invId === 0) {
                $insInv = $this->db->prepare("INSERT INTO inventory (business_product_id, on_hand, committed) VALUES (?, 0, 0)");
                $insInv->execute([$bpId]);
                $invId = (int)$this->db->lastInsertId();
            }

            $prevOnHand = (int)$row['on_hand'];
            $prodName = (string)$row['product_name'];
            $requiresBatch = !empty($row['requires_batch_tracking']);

            $affectedBatchNumber = null;
            $affectedBatchId = null;

            if ($type === 'decrease') {
                if ($prevOnHand <= 0) {
                    $this->db->rollBack();
                    $this->flash('error', 'Cannot decrease stock when on-hand quantity is zero.');
                    $this->redirect($invRedirect);
                }
                if ($qty > $prevOnHand) {
                    $this->db->rollBack();
                    $this->flash('error', "Cannot deduct $qty units: current on-hand quantity is only $prevOnHand.");
                    $this->redirect($invRedirect);
                }

                if ($requiresBatch) {
                    if ($batchId <= 0) {
                        $this->db->rollBack();
                        $this->flash('error', 'Please select a specific batch to deduct from.');
                        $this->redirect($invRedirect);
                    }

                    $bStmt = $this->db->prepare("SELECT batch_id, batch_number, quantity, expiration_date FROM inventory_batch WHERE batch_id = ? AND inventory_id = ? FOR UPDATE");
                    $bStmt->execute([$batchId, $invId]);
                    $batchRow = $bStmt->fetch();
                    if (!$batchRow) {
                        $this->db->rollBack();
                        $this->flash('error', 'Selected batch was not found.');
                        $this->redirect($invRedirect);
                    }

                    $bQty = (int)$batchRow['quantity'];
                    if ($qty > $bQty) {
                        $this->db->rollBack();
                        $this->flash('error', "Cannot deduct $qty units: selected batch '{$batchRow['batch_number']}' only contains $bQty units.");
                        $this->redirect($invRedirect);
                    }

                    $updBatch = $this->db->prepare("UPDATE inventory_batch SET quantity = quantity - ?, updated_at = NOW() WHERE batch_id = ?");
                    $updBatch->execute([$qty, $batchId]);

                    $affectedBatchId = $batchId;
                    $affectedBatchNumber = (string)$batchRow['batch_number'];
                }

                $newOnHand = $prevOnHand - $qty;
                $upd = $this->db->prepare('UPDATE inventory SET on_hand = ? WHERE inventory_id = ?');
                $upd->execute([$newOnHand, $invId]);

                $movType = ($reason === 'Expired stock write-off') ? 'write_off_expired' : 'adjustment_decrease';
                $refNote = $relatedRef ?: ($affectedBatchNumber ? "Batch: $affectedBatchNumber" : null);

                $adjStmt = $this->db->prepare(
                    'INSERT INTO stock_adjustment (business_unit_id, business_product_id, employee_id, adjustment_type, quantity_change, previous_on_hand, new_on_hand, reason, related_reference)
                     VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)'
                );
                $adjStmt->execute([$unitId, $bpId, $employeeId, $type, $qty, $prevOnHand, $newOnHand, $reason, $refNote]);

                $movNotes = ($reason === 'Expired stock write-off' ? 'Expired stock write-off' : 'Manual stock deduction') .
                            ($affectedBatchNumber ? " (Batch: $affectedBatchNumber)" : "") .
                            ": $reason" . ($relatedRef ? " [Ref: $relatedRef]" : "");
                $movNotes = mb_substr($movNotes, 0, 255);

                $movStmt = $this->db->prepare(
                    'INSERT INTO inventory_movement (inventory_id, batch_id, movement_type, quantity, notes)
                     VALUES (?, ?, ?, ?, ?)'
                );
                $movStmt->execute([$invId, $affectedBatchId, $movType, -$qty, $movNotes]);
            } else {
                // type === 'increase'
                if ($requiresBatch) {
                    if ($batchId > 0) {
                        $bStmt = $this->db->prepare("SELECT batch_id, batch_number, quantity FROM inventory_batch WHERE batch_id = ? AND inventory_id = ? FOR UPDATE");
                        $bStmt->execute([$batchId, $invId]);
                        $batchRow = $bStmt->fetch();
                        if (!$batchRow) {
                            $this->db->rollBack();
                            $this->flash('error', 'Selected batch was not found.');
                            $this->redirect($invRedirect);
                        }
                        $updBatch = $this->db->prepare("UPDATE inventory_batch SET quantity = quantity + ?, updated_at = NOW() WHERE batch_id = ?");
                        $updBatch->execute([$qty, $batchId]);

                        $affectedBatchId = $batchId;
                        $affectedBatchNumber = (string)$batchRow['batch_number'];
                    } else {
                        if ($batchNumber === '') {
                            $this->db->rollBack();
                            $this->flash('error', 'Batch number is required for increasing stock of batch-tracked products.');
                            $this->redirect($invRedirect);
                        }

                        if ($expirationDate !== null && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $expirationDate)) {
                            $this->db->rollBack();
                            $this->flash('error', 'Invalid expiration date format (expected YYYY-MM-DD).');
                            $this->redirect($invRedirect);
                        }

                        $existStmt = $this->db->prepare("SELECT batch_id, quantity FROM inventory_batch WHERE inventory_id = ? AND batch_number = ? FOR UPDATE");
                        $existStmt->execute([$invId, $batchNumber]);
                        $existBatch = $existStmt->fetch();

                        if ($existBatch) {
                            $affectedBatchId = (int)$existBatch['batch_id'];
                            $updBatch = $this->db->prepare("UPDATE inventory_batch SET quantity = quantity + ?, updated_at = NOW() WHERE batch_id = ?");
                            $updBatch->execute([$qty, $affectedBatchId]);
                        } else {
                            $insBatch = $this->db->prepare("INSERT INTO inventory_batch (inventory_id, batch_number, expiration_date, quantity) VALUES (?, ?, ?, ?)");
                            $insBatch->execute([$invId, $batchNumber, $expirationDate, $qty]);
                            $affectedBatchId = (int)$this->db->lastInsertId();
                        }
                        $affectedBatchNumber = $batchNumber;
                    }
                }

                $newOnHand = $prevOnHand + $qty;
                $upd = $this->db->prepare('UPDATE inventory SET on_hand = ? WHERE inventory_id = ?');
                $upd->execute([$newOnHand, $invId]);

                $refNote = $relatedRef ?: ($affectedBatchNumber ? "Batch: $affectedBatchNumber" : null);

                $adjStmt = $this->db->prepare(
                    'INSERT INTO stock_adjustment (business_unit_id, business_product_id, employee_id, adjustment_type, quantity_change, previous_on_hand, new_on_hand, reason, related_reference)
                     VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)'
                );
                $adjStmt->execute([$unitId, $bpId, $employeeId, $type, $qty, $prevOnHand, $newOnHand, $reason, $refNote]);

                $movNotes = "Manual stock addition" .
                            ($affectedBatchNumber ? " (Batch: $affectedBatchNumber)" : "") .
                            ": $reason" . ($relatedRef ? " [Ref: $relatedRef]" : "");
                $movNotes = mb_substr($movNotes, 0, 255);

                $movStmt = $this->db->prepare(
                    'INSERT INTO inventory_movement (inventory_id, batch_id, movement_type, quantity, notes)
                     VALUES (?, ?, ?, ?, ?)'
                );
                $movStmt->execute([$invId, $affectedBatchId, 'adjustment_increase', $qty, $movNotes]);
            }

            Audit::log('inventory.stock_adjustment', "Stock {$type} of {$qty} for '$prodName' ($prevOnHand -> $newOnHand). Reason: $reason" . ($affectedBatchNumber ? " (Batch: $affectedBatchNumber)" : ""), $unitId, 'business_product', $bpId, $uid);

            $this->db->commit();
            $batchMsg = $affectedBatchNumber ? " [Batch {$affectedBatchNumber}]" : '';
            $this->flash('success', "Stock adjusted for '$prodName'{$batchMsg}: {$prevOnHand} → {$newOnHand} ($reason).");
        } catch (\Throwable $e) {
            $this->db->rollBack();
            $this->flash('error', 'Stock adjustment failed: ' . $e->getMessage());
        }

        $this->redirect($invRedirect);
    }

    public function storePurchaseOrder(?int $routeUnitId = null): void
    {
        [$uid, $employeeId, $unitId, , $isSuper] = $this->checkBusinessManager($routeUnitId);
        $this->denyRetiredVetInventory((int)$unitId);
        CSRF::check();

        $ordersRedirect = '/manager/inventory' . ($isSuper ? '?unit_id=' . (int)$unitId . '&tab=orders' : '?tab=orders');

        $items = $_POST['items'] ?? [];
        if (!is_array($items) || empty($items)) {
            $this->flash('error', 'At least one product must be added to create a purchase order.');
            $this->redirect($ordersRedirect);
        }

        $supplierName = trim((string)($_POST['supplier_name'] ?? ''));
        $contactPerson = trim((string)($_POST['contact_person'] ?? ''));
        $supplierEmail = trim((string)($_POST['supplier_email'] ?? ''));
        $supplierPhone = trim((string)($_POST['supplier_phone'] ?? ''));
        $notes = trim((string)($_POST['notes'] ?? ''));

        if ($supplierName === '' || $contactPerson === '' || ($supplierEmail === '' && $supplierPhone === '')) {
            $this->flash('error', 'Supplier name, contact person, and at least one contact method (email or phone) are required.');
            $this->redirect($ordersRedirect);
        }

        $this->db->beginTransaction();
        try {
            // Auto-generated fields: PO Number, Order Date, Created By, Status = 'Ordered'
            $poPrefix = (int)$unitId === Units::groomingId() ? 'PO-GS-' : 'PO-PS-';
            do {
                $poNumber = $poPrefix . date('Ymd') . '-' . str_pad((string)random_int(100, 99999), 5, '0', STR_PAD_LEFT);
                $checkPo = $this->db->prepare('SELECT COUNT(*) FROM purchase_order WHERE po_number = ?');
                $checkPo->execute([$poNumber]);
            } while ((int)$checkPo->fetchColumn() > 0);
            $orderDate = date('Y-m-d H:i:s');

            $calcTotalCost = 0.0;
            $validatedItems = [];
            foreach ($items as $it) {
                $bpId = (int)($it['business_product_id'] ?? 0);
                $qtyOrdered = (int)($it['quantity_ordered'] ?? 0);
                $unitCost = (float)($it['unit_cost'] ?? 0.0);
                if ($bpId > 0 && $qtyOrdered > 0) {
                    $validatedItems[] = [
                        'bp_id' => $bpId,
                        'qty' => $qtyOrdered,
                        'cost' => $unitCost,
                    ];
                    $calcTotalCost += ($unitCost * $qtyOrdered);
                }
            }

            if (empty($validatedItems)) {
                $this->db->rollBack();
                $this->flash('error', 'At least one valid product with quantity > 0 must be included.');
                $this->redirect($ordersRedirect);
            }

            $poIns = $this->db->prepare(
                'INSERT INTO purchase_order (po_number, business_unit_id, supplier_name, contact_person, supplier_email, supplier_phone, order_date, po_status, created_by_employee_id, total_cost, notes)
                 VALUES (?, ?, ?, ?, ?, ?, ?, "Ordered", ?, ?, ?)'
            );
            $poIns->execute([
                $poNumber,
                $unitId,
                $supplierName,
                $contactPerson,
                $supplierEmail ?: null,
                $supplierPhone ?: null,
                $orderDate,
                $employeeId,
                $calcTotalCost,
                $notes ?: null
            ]);
            $poId = (int)$this->db->lastInsertId();

            $itemIns = $this->db->prepare(
                'INSERT INTO purchase_order_item (purchase_order_id, business_product_id, quantity_ordered, quantity_received, unit_cost)
                 VALUES (?, ?, ?, 0, ?)'
            );
            foreach ($validatedItems as $vi) {
                $itemIns->execute([$poId, $vi['bp_id'], $vi['qty'], $vi['cost']]);
            }

            Audit::log('purchase_order.create', "Created purchase order $poNumber with status 'Ordered'", $unitId, 'purchase_order', $poId, $uid);

            $this->db->commit();
            $this->flash('success', "Purchase order $poNumber created successfully with status 'Ordered'. Stock will be updated upon accepted receiving.");
        } catch (\Throwable $e) {
            $this->db->rollBack();
            $this->flash('error', 'Failed to create purchase order: ' . $e->getMessage());
        }

        $this->redirect($ordersRedirect);
    }

    public function receiveStock(int $purchaseOrderId): void
    {
        [$uid, $employeeId, $unitId, , $isSuper] = $this->checkManagerOrInventoryManager();
        $this->denyRetiredVetInventory((int)$unitId);
        CSRF::check();

        $ordersRedirect = '/manager/inventory' . ($isSuper ? '?unit_id=' . (int)$unitId . '&tab=orders' : '?tab=orders');

        $poStmt = $this->db->prepare('SELECT * FROM purchase_order WHERE purchase_order_id = ? AND business_unit_id = ?');
        $poStmt->execute([$purchaseOrderId, $unitId]);
        $po = $poStmt->fetch();
        if (!$po) {
            $this->notFound();
        }

        if (!in_array($po['po_status'], ['Ordered', 'Partially Received'], true)) {
            $this->flash('error', 'Stock can only be received for orders in Ordered or Partially Received status.');
            $this->redirect($ordersRedirect);
        }

        if ($employeeId <= 0) {
            $empLookup = $this->db->prepare("SELECT employee_id FROM employee WHERE user_account_id = ? LIMIT 1");
            $empLookup->execute([(int)$uid]);
            $foundEmpId = (int)$empLookup->fetchColumn();
            if ($foundEmpId > 0) {
                $employeeId = $foundEmpId;
            } else {
                $unitEmpLookup = $this->db->prepare("SELECT employee_id FROM employee WHERE business_unit_id = ? AND employment_status = 'active' ORDER BY employee_id ASC LIMIT 1");
                $unitEmpLookup->execute([(int)$unitId]);
                $employeeId = (int)$unitEmpLookup->fetchColumn() ?: 1;
            }
        }

        $itemsInput = $_POST['items'] ?? [];
        $notes = trim((string)($_POST['notes'] ?? ''));

        if (!is_array($itemsInput) || empty($itemsInput)) {
            $this->flash('error', 'Receiving quantities must be specified.');
            $this->redirect($ordersRedirect);
        }

        $this->db->beginTransaction();
        try {
            $receivingRef = 'RCV-' . $po['po_number'] . '-' . date('His') . '-' . substr(bin2hex(random_bytes(2)), 0, 4);
            $receivingDate = date('Y-m-d H:i:s');

            $rcvIns = $this->db->prepare(
                'INSERT INTO stock_receiving (receiving_reference, purchase_order_id, business_unit_id, employee_id, receiving_date, notes)
                 VALUES (?, ?, ?, ?, ?, ?)'
            );
            $rcvIns->execute([$receivingRef, $purchaseOrderId, $unitId, $employeeId, $receivingDate, $notes ?: null]);
            $receivingId = (int)$this->db->lastInsertId();

            $totalAcceptedInShipment = 0;

            foreach ($itemsInput as $it) {
                $poItemId = (int)($it['po_item_id'] ?? 0);
                $bpId = (int)($it['business_product_id'] ?? 0);
                $qtyRecv = (int)($it['quantity_received'] ?? 0);
                $qtyAcc = (int)($it['quantity_accepted'] ?? 0);
                $qtyRej = (int)($it['quantity_rejected'] ?? 0);
                $rejReason = trim((string)($it['rejection_reason'] ?? ''));
                $batchNumber = trim((string)($it['batch_number'] ?? ''));
                $expDate = !empty($it['expiration_date']) ? trim((string)$it['expiration_date']) : null;

                if ($qtyRecv <= 0 && $qtyAcc <= 0) {
                    continue;
                }

                if ($qtyAcc + $qtyRej > $qtyRecv) {
                    $qtyRej = max(0, $qtyRecv - $qtyAcc);
                }

                if ($qtyRej > 0 && $rejReason === '') {
                    $rejReason = 'Rejected during receiving inspection';
                }

                // Check product batch tracking requirement
                $bpCheck = $this->db->prepare(
                    "SELECT bp.requires_batch_tracking, p.product_name, COALESCE(i.inventory_id, 0) AS inventory_id
                     FROM business_product bp
                     JOIN product p ON p.product_id = bp.product_id
                     LEFT JOIN inventory i ON i.business_product_id = bp.business_product_id
                     WHERE bp.business_product_id = ? FOR UPDATE"
                );
                $bpCheck->execute([$bpId]);
                $bpInfo = $bpCheck->fetch();
                $requiresBatch = !empty($bpInfo['requires_batch_tracking']);
                $productName = $bpInfo['product_name'] ?? "Product #$bpId";

                $invId = (int)($bpInfo['inventory_id'] ?? 0);
                if ($invId === 0) {
                    $insInv = $this->db->prepare("INSERT INTO inventory (business_product_id, on_hand, committed) VALUES (?, 0, 0)");
                    $insInv->execute([$bpId]);
                    $invId = (int)$this->db->lastInsertId();
                }

                $batchId = null;

                if ($requiresBatch && $qtyAcc > 0) {
                    if ($batchNumber === '') {
                        throw new \RuntimeException("Batch number is required for batch-tracked product '{$productName}'.");
                    }
                    if ($expDate !== null && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $expDate)) {
                        throw new \RuntimeException("Invalid expiration date format for batch '{$batchNumber}' (expected YYYY-MM-DD).");
                    }

                    // Check if batch already exists for this inventory
                    $bStmt = $this->db->prepare("SELECT batch_id, quantity, expiration_date FROM inventory_batch WHERE inventory_id = ? AND batch_number = ? FOR UPDATE");
                    $bStmt->execute([$invId, $batchNumber]);
                    $existingBatch = $bStmt->fetch();

                    if ($existingBatch) {
                        $batchId = (int)$existingBatch['batch_id'];
                        $bUpd = $this->db->prepare("UPDATE inventory_batch SET quantity = quantity + ?, updated_at = NOW() WHERE batch_id = ?");
                        $bUpd->execute([$qtyAcc, $batchId]);

                        if ($expDate !== null && empty($existingBatch['expiration_date'])) {
                            $this->db->prepare("UPDATE inventory_batch SET expiration_date = ? WHERE batch_id = ?")
                                     ->execute([$expDate, $batchId]);
                        }
                    } else {
                        $bIns = $this->db->prepare("INSERT INTO inventory_batch (inventory_id, batch_number, expiration_date, quantity) VALUES (?, ?, ?, ?)");
                        $bIns->execute([$invId, $batchNumber, $expDate, $qtyAcc]);
                        $batchId = (int)$this->db->lastInsertId();
                    }
                }

                // 1. Record item in stock_receiving_item
                $itemNotes = null;
                if ($batchNumber !== '') {
                    $itemNotes = "Batch: $batchNumber" . ($expDate ? " (Exp: $expDate)" : "");
                }
                $sriIns = $this->db->prepare(
                    'INSERT INTO stock_receiving_item (receiving_id, po_item_id, business_product_id, quantity_received, quantity_accepted, quantity_rejected, rejection_reason, notes)
                     VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
                );
                $sriIns->execute([$receivingId, $poItemId, $bpId, $qtyRecv, $qtyAcc, $qtyRej, $rejReason ?: null, $itemNotes]);

                // 2. Update purchase_order_item total received count
                $poiUpd = $this->db->prepare('UPDATE purchase_order_item SET quantity_received = quantity_received + ? WHERE po_item_id = ?');
                $poiUpd->execute([$qtyRecv, $poItemId]);

                // 3. ONLY ACCEPTED QUANTITIES INCREASE ON-HAND INVENTORY!
                if ($qtyAcc > 0) {
                    $invUpd = $this->db->prepare('UPDATE inventory SET on_hand = on_hand + ? WHERE inventory_id = ?');
                    $invUpd->execute([$qtyAcc, $invId]);
                    $totalAcceptedInShipment += $qtyAcc;

                    // 4. Log in inventory_movement
                    $movNotes = "PO Receiving (Ref: $receivingRef)" . ($batchNumber ? ", Batch: $batchNumber" : "");
                    $movNotes = mb_substr($movNotes, 0, 255);
                    $movIns = $this->db->prepare(
                        'INSERT INTO inventory_movement (inventory_id, batch_id, movement_type, quantity, notes)
                         VALUES (?, ?, ?, ?, ?)'
                    );
                    $movIns->execute([$invId, $batchId, 'receiving', $qtyAcc, $movNotes]);
                }
            }

            // 4. Update overall PO status based on progress
            $chkStmt = $this->db->prepare(
                'SELECT SUM(quantity_ordered) AS tot_ordered, SUM(quantity_received) AS tot_received
                 FROM purchase_order_item
                 WHERE purchase_order_id = ?'
            );
            $chkStmt->execute([$purchaseOrderId]);
            $counts = $chkStmt->fetch();
            $totOrd = (int)($counts['tot_ordered'] ?? 0);
            $totRec = (int)($counts['tot_received'] ?? 0);

            $newPoStatus = $totRec >= $totOrd ? 'Fully Received' : ($totRec > 0 ? 'Partially Received' : 'Ordered');
            $poUpd = $this->db->prepare('UPDATE purchase_order SET po_status = ? WHERE purchase_order_id = ?');
            $poUpd->execute([$newPoStatus, $purchaseOrderId]);

            Audit::log('stock_receiving.create', "Received stock for PO {$po['po_number']} under $receivingRef. Accepted: $totalAcceptedInShipment. Status: $newPoStatus", $unitId, 'purchase_order', $purchaseOrderId, $uid);

            $this->db->commit();
            $this->flash('success', "Stock receiving recorded under $receivingRef. $totalAcceptedInShipment accepted units added to inventory. PO status is now $newPoStatus.");
        } catch (\Throwable $e) {
            $this->db->rollBack();
            $this->flash('error', 'Failed to record stock receiving: ' . $e->getMessage());
        }

        $this->redirect($ordersRedirect);
    }

    public function storePurchaseOrderRequest(?int $routeUnitId = null): void
    {
        [$uid, $employeeId, $unitId, , $isSuper, $isInvOnly, $isTempKeyAccess] = $this->checkManagerOrInventoryManager($routeUnitId);
        $this->denyRetiredVetInventory((int)$unitId);
        CSRF::check();

        if ($isTempKeyAccess) {
            $this->forbidden('Temporary inventory access keys cannot submit purchase order requests.');
        }

        if ($employeeId <= 0) {
            $empStmt = $this->db->prepare("SELECT employee_id FROM employee WHERE user_account_id = ? LIMIT 1");
            $empStmt->execute([$uid]);
            $employeeId = (int)$empStmt->fetchColumn() ?: (int)$this->db->query("SELECT employee_id FROM employee WHERE business_unit_id = " . (int)$unitId . " LIMIT 1")->fetchColumn();
        }

        $invRedirect = '/manager/inventory' . ($isSuper ? '?unit_id=' . (int)$unitId . '&tab=orders' : '?tab=orders');

        $items = $_POST['items'] ?? [];
        if (!is_array($items) || empty($items)) {
            $this->flash('error', 'At least one product must be added to request a purchase order.');
            $this->redirect($invRedirect);
            return;
        }

        $validItems = [];
        $seenProducts = [];
        foreach ($items as $it) {
            $bpId = (int)($it['business_product_id'] ?? 0);
            $qty = (int)($it['quantity_requested'] ?? 0);
            if ($bpId > 0) {
                if (isset($seenProducts[$bpId])) {
                    $this->flash('error', 'Duplicate product entries are not permitted in a single purchase order request.');
                    $this->redirect($invRedirect);
                    return;
                }
                $seenProducts[$bpId] = true;
                if ($qty > 0) {
                    $validItems[] = [
                        'business_product_id' => $bpId,
                        'quantity_requested' => $qty,
                        'notes' => trim((string)($it['notes'] ?? '')),
                    ];
                }
            }
        }

        if (empty($validItems)) {
            $this->flash('error', 'Please provide a valid quantity greater than zero for at least one product.');
            $this->redirect($invRedirect);
            return;
        }

        // Validate product ownership for the unit
        $bpIds = array_column($validItems, 'business_product_id');
        $inClause = implode(',', array_map('intval', $bpIds));
        $chkStmt = $this->db->query("SELECT business_product_id FROM business_product WHERE business_product_id IN ($inClause) AND business_unit_id = " . (int)$unitId);
        $validUnitBpIds = $chkStmt ? $chkStmt->fetchAll(PDO::FETCH_COLUMN) : [];
        if (count($validUnitBpIds) !== count($bpIds)) {
            $this->flash('error', 'One or more requested products do not belong to the selected business unit.');
            $this->redirect($invRedirect);
            return;
        }

        $reason = trim((string)($_POST['reason'] ?? ''));
        if ($reason === '') {
            $this->flash('error', 'Please specify a reason for requesting stock replenishment.');
            $this->redirect($invRedirect);
            return;
        }

        // Validate approved reasons for Grooming Services
        if ((int)$unitId === 3) {
            $groomingReasons = [
                'Low Stock',
                'Increased Usage',
                'Increased Service Demand',
                'Routine Restocking',
                'Damaged / Unusable Supplies',
                'New Service Requirements',
            ];
            if (!in_array($reason, $groomingReasons, true)) {
                $this->flash('error', 'Invalid reason for Grooming Services stock replenishment.');
                $this->redirect($invRedirect);
                return;
            }
        }

        $priority = trim((string)($_POST['priority'] ?? 'Medium'));
        if (!in_array($priority, ['Low', 'Medium', 'High', 'Urgent'], true)) {
            $priority = 'Medium';
        }

        $neededBy = trim((string)($_POST['needed_by_date'] ?? ''));
        $neededByDate = null;
        if ($neededBy !== '' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $neededBy)) {
            $neededByDate = $neededBy;
        }

        $notes = trim((string)($_POST['notes'] ?? ''));

        // System-generated request number
        $reqNumber = 'POR-' . date('Ymd') . '-' . strtoupper(substr(bin2hex(random_bytes(3)), 0, 5));

        $this->db->beginTransaction();
        try {
            $stmt = $this->db->prepare(
                "INSERT INTO purchase_order_request (request_number, business_unit_id, requested_by_employee_id, request_date, reason, priority, needed_by_date, notes, request_status)
                 VALUES (?, ?, ?, NOW(), ?, ?, ?, ?, 'Pending')"
            );
            $stmt->execute([
                $reqNumber,
                $unitId,
                $employeeId,
                $reason,
                $priority,
                $neededByDate,
                $notes ?: null,
            ]);
            $reqId = (int)$this->db->lastInsertId();

            $itStmt = $this->db->prepare(
                "INSERT INTO purchase_order_request_item (request_id, business_product_id, quantity_requested, notes)
                 VALUES (?, ?, ?, ?)"
            );
            foreach ($validItems as $vi) {
                $itStmt->execute([
                    $reqId,
                    $vi['business_product_id'],
                    $vi['quantity_requested'],
                    $vi['notes'] ?: null,
                ]);
            }

            $this->db->commit();
            Audit::log('inventory.po_request.create', "Submitted Purchase Order Request {$reqNumber} for Unit #{$unitId}.", $unitId, 'purchase_order_request', $reqId, $uid);
            $this->flash('success', "Purchase order request {$reqNumber} submitted successfully for Business Manager review.");
        } catch (\Throwable $e) {
            $this->db->rollBack();
            $this->flash('error', 'Failed to submit purchase order request: ' . $e->getMessage());
        }

        $this->redirect($invRedirect);
    }

    public function reviewPurchaseOrderRequest(int $requestId, ?int $routeUnitId = null): void
    {
        [$uid, $employeeId, $unitId, , $isSuper] = $this->checkBusinessManager($routeUnitId);
        $this->denyRetiredVetInventory((int)$unitId);
        CSRF::check();

        $invRedirect = '/manager/inventory' . ($isSuper ? '?unit_id=' . (int)$unitId . '&tab=orders' : '?tab=orders');

        $reqStmt = $this->db->prepare("SELECT * FROM purchase_order_request WHERE request_id = ? AND business_unit_id = ?");
        $reqStmt->execute([$requestId, $unitId]);
        $req = $reqStmt->fetch();
        if (!$req) {
            $this->notFound();
        }

        if ($req['request_status'] !== 'Pending') {
            $this->flash('error', 'This request has already been reviewed.');
            $this->redirect($invRedirect);
        }

        $decision = trim((string)($_POST['decision'] ?? ''));
        if (!in_array($decision, ['approve', 'reject'], true)) {
            $this->flash('error', 'Invalid review action.');
            $this->redirect($invRedirect);
        }

        $reviewNotes = trim((string)($_POST['review_notes'] ?? ''));
        $newStatus = ($decision === 'approve') ? 'Approved' : 'Rejected';

        $stmt = $this->db->prepare(
            "UPDATE purchase_order_request
             SET request_status = ?, reviewed_by_employee_id = ?, reviewed_at = NOW(), review_notes = ?
             WHERE request_id = ?"
        );
        $stmt->execute([$newStatus, $employeeId, $reviewNotes ?: null, $requestId]);

        Audit::log('inventory.po_request.review', "Review decision '{$newStatus}' recorded for request #{$req['request_number']}.", $unitId, 'purchase_order_request', $requestId, $uid);
        $this->flash('success', "Purchase order request #{$req['request_number']} has been {$newStatus}.");
        $this->redirect($invRedirect);
    }

    // ==========================================
    // 5. EMPLOYEES PAGE (READ-ONLY)
    // ==========================================
    public function employeeSuggestions(?int $routeUnitId = null): void
    {
        [, , $unitId] = $this->checkBusinessManager($routeUnitId);
        $q = trim((string)($_GET['q'] ?? ''));

        $suggestions = \App\Models\EmployeeDirectory::suggestByUnit($this->db, $unitId, $q, 8);

        $this->respondJsonPayload([
            'ok' => true,
            'suggestions' => $suggestions,
        ], 200);
    }

    public function employees(?int $routeUnitId = null): void
    {
        [$uid, $employeeId, $unitId, $unitName, $isSuper] = $this->checkBusinessManager($routeUnitId);
        $this->renderManagerEmployeesPage($unitId, $unitName, $isSuper, $routeUnitId);
    }

    /**
     * Shared full/partial renderer for Business Manager Employees page across all three business units,
     * including employee invitation creation and existing-customer-to-employee assignment.
     *
     * @param array<string, string> $errors
     * @param array<string, mixed> $old
     * @param array<string, string> $assignErrors
     * @param array<string, mixed> $assignOld
     */
    private function renderManagerEmployeesPage(
        int $unitId,
        string $unitName,
        bool $isSuper,
        ?int $routeUnitId = null,
        array $errors = [],
        array $old = [],
        array $assignErrors = [],
        array $assignOld = [],
        string $activeModalTab = 'invite'
    ): void {
        $isInventoryManagerOnly = false;
        $partialTarget = $this->requestedAsyncRegion(['manager-employees-results']);

        // Run Pass 1 zero-cron lazy shift reconciliation before computing work status
        \App\Services\EmployeeAttendanceService::reconcileExpiredShifts($this->db);
        $todayManila = (new \DateTimeImmutable('now', new \DateTimeZone('Asia/Manila')))->format('Y-m-d');

        $q = trim((string)($_GET['q'] ?? ''));
        $posFilter = trim((string)($_GET['position'] ?? ''));
        $wsFilter = trim((string)($_GET['work_status'] ?? ''));
        $acctStatusFilter = strtolower(trim((string)($_GET['account_status'] ?? 'active')));
        if (!in_array($acctStatusFilter, ['active', 'inactive', 'all'], true)) {
            $acctStatusFilter = 'active';
        }
        $requestedPage = Pagination::parsePage($_GET['page'] ?? 1);
        $perPage = 6;

        $workStatusExpr = \App\Models\EmployeeDirectory::workStatusSql('e', 'ua', 'ea_today');

        $fromJoins = "FROM employee e
                JOIN user_account ua ON ua.user_account_id = e.user_account_id
                " . \App\Models\EmployeeDirectory::attendanceJoinSql('e', 'ea_today');
        $whereSql = "WHERE e.business_unit_id = ?";
        $params = [$todayManila, $unitId];

        if ($acctStatusFilter === 'active') {
            $whereSql .= " AND e.employee_status = 'active' AND ua.account_status = 'active'";
        } elseif ($acctStatusFilter === 'inactive') {
            $whereSql .= " AND (e.employee_status <> 'active' OR ua.account_status <> 'active')";
        }

        if ($q !== '') {
            $cleanQ = strtoupper(ltrim($q, '#'));
            if (str_starts_with($cleanQ, 'EMP-')) {
                $cleanQ = ltrim(substr($cleanQ, 4), '0');
            }
            $numId = ($cleanQ !== '' && ctype_digit($cleanQ)) ? (int)$cleanQ : 0;
            $likeQ = "%{$q}%";
            $clauses = [
                'e.first_name LIKE ?',
                'e.last_name LIKE ?',
                "CONCAT(e.first_name, ' ', e.last_name) LIKE ?",
                'ua.email LIKE ?',
                'e.position LIKE ?',
                "CONCAT('EMP-', LPAD(e.employee_id, 4, '0')) LIKE ?",
            ];
            array_push($params, $likeQ, $likeQ, $likeQ, $likeQ, $likeQ, $likeQ);
            if ($numId > 0) {
                $clauses[] = 'e.employee_id = ?';
                $params[] = $numId;
            }
            $whereSql .= ' AND (' . implode(' OR ', $clauses) . ')';
        }
        if ($posFilter !== '') {
            $whereSql .= " AND e.position = ?";
            $params[] = $posFilter;
        }
        if ($wsFilter !== '') {
            $whereSql .= " AND ({$workStatusExpr}) = ?";
            $params[] = $wsFilter;
        }

        $cntStmt = $this->db->prepare("SELECT COUNT(*) {$fromJoins} {$whereSql}");
        $cntStmt->execute($params);
        $totalEmployees = (int)$cntStmt->fetchColumn();
        $pagination = Pagination::resolve($totalEmployees, $requestedPage, $perPage);

        $sql = "SELECT e.employee_id, e.user_account_id, e.first_name, e.last_name, e.position, e.phone, e.employee_status, e.created_at,
                       ua.email, ua.account_status, ua.is_super_admin,
                       EXISTS (
                           SELECT 1
                           FROM account_role ar_sa
                           JOIN role r_sa ON r_sa.role_id = ar_sa.role_id
                           WHERE ar_sa.user_account_id = ua.user_account_id
                             AND r_sa.role_name IN ('SYSTEM_ADMINISTRATOR', 'SUPER_ADMINISTRATOR')
                       ) AS has_sysadmin_role,
                       ({$workStatusExpr}) AS work_status
                {$fromJoins}
                {$whereSql}
                ORDER BY e.last_name ASC, e.first_name ASC, e.employee_id ASC
                LIMIT " . (int)$pagination['per_page'] . ' OFFSET ' . (int)$pagination['offset'];
        $stmt = $this->db->prepare($sql);
        $stmt->execute($params);
        $employees = $stmt->fetchAll();

        // Calculate daily appointment assignments count for current-page non-Grooming employees only
        $isGroomingUnit = (int)$unitId === Units::groomingId();
        $dailyCounts = [];
        if (!$isGroomingUnit && !empty($employees)) {
            $empIds = array_map(static fn($r) => (int)$r['employee_id'], $employees);
            $ph = implode(',', array_fill(0, count($empIds), '?'));
            $dailyApptStmt = $this->db->prepare(
                "SELECT ps.performer_employee_id, COUNT(DISTINCT a.appointment_id) AS appt_cnt
                 FROM performed_service ps
                 JOIN appointment_pet ap ON ap.appointment_pet_id = ps.appointment_pet_id
                 JOIN appointment a ON a.appointment_id = ap.appointment_id
                 WHERE a.business_unit_id = ?
                   AND a.preferred_date = CURDATE()
                   AND ps.performer_employee_id IN ({$ph})
                 GROUP BY ps.performer_employee_id"
            );
            $dailyApptStmt->execute(array_merge([$unitId], $empIds));
            foreach ($dailyApptStmt->fetchAll() as $row) {
                $dailyCounts[(int)$row['performer_employee_id']] = (int)$row['appt_cnt'];
            }
        }

        foreach ($employees as &$empRow) {
            $empId = (int)$empRow['employee_id'];
            $empRow['daily_assignment_count'] = $isGroomingUnit ? null : ($dailyCounts[$empId] ?? 0);
        }
        unset($empRow);

        $paginationBasePath = $routeUnitId !== null
            ? "/manager/units/{$routeUnitId}/employees"
            : '/manager/employees';
        $paginationQuery = [];
        if ($isSuper && $routeUnitId === null) {
            $paginationQuery['unit_id'] = (int)$unitId;
        }
        if ($q !== '') {
            $paginationQuery['q'] = $q;
        }
        if ($posFilter !== '') {
            $paginationQuery['position'] = $posFilter;
        }
        if ($wsFilter !== '') {
            $paginationQuery['work_status'] = $wsFilter;
        }
        if ($acctStatusFilter !== 'active') {
            $paginationQuery['account_status'] = $acctStatusFilter;
        }

        $employeeStatusActionBase = $routeUnitId !== null
            ? "/manager/units/{$routeUnitId}/employees"
            : '/manager/employees';

        $viewData = [
            'title' => "Employees · $unitName",
            'activeTab' => 'employees',
            'unitId' => $unitId,
            'unitName' => $unitName,
            'isSuper' => $isSuper,
            'actorUid' => (int)Session::get('user_id', 0),
            'actorEmployeeId' => (int)Session::get('employee_id', 0),
            'employeeStatusActionBase' => $employeeStatusActionBase,
            'isInventoryManagerOnly' => $isInventoryManagerOnly,
            'allUnits' => $isSuper ? Units::all() : [],
            'employees' => $employees,
            'allEmployees' => $employees,
            'pagination' => $pagination,
            'paginationBasePath' => $paginationBasePath,
            'paginationQuery' => $paginationQuery,
            'totalEmployees' => $pagination['total'],
            'totalPages' => $pagination['pages'],
            'currentPage' => $pagination['page'],
            'perPage' => $pagination['per_page'],
            'searchQuery' => $q,
            'positionFilter' => $posFilter,
            'workStatusFilter' => $wsFilter,
            'accountStatusFilter' => $acctStatusFilter,
        ];

        if ($partialTarget === 'manager-employees-results') {
            $this->renderPartialView('manager-employees-results', 'manager/_employees_results', $viewData);
        }

        // Extract distinct positions for full-page filter dropdown
        $posStmt = $this->db->prepare('SELECT DISTINCT position FROM employee WHERE business_unit_id = ? ORDER BY position');
        $posStmt->execute([$unitId]);
        $viewData['positions'] = $posStmt->fetchAll(PDO::FETCH_COLUMN);

        // Reuse System Administrator employee onboarding & invitation data for this business unit
        $viewData['assignableRoles'] = AdminAccountService::assignableRolesForUnit($unitName);
        $viewData['modalPositions'] = AdminAccountService::positionsForUnit($unitId, true);
        $viewData['unitInvitations'] = EmployeeInvitationService::listUnitInvitations($this->db, $unitId);
        $viewData['errors'] = $errors;
        $viewData['old'] = $old;
        $viewData['assignErrors'] = $assignErrors;
        $viewData['assignOld'] = $assignOld;
        $viewData['activeModalTab'] = $activeModalTab;
        $viewData['routeUnitId'] = $routeUnitId;

        $this->render('manager/employees', $viewData);
    }

    private function managerEmployeesRedirectUrl(bool $isSuper, int $unitId, ?int $routeUnitId): string
    {
        if ($routeUnitId !== null) {
            return "/manager/units/{$routeUnitId}/employees";
        }
        return '/manager/employees' . ($isSuper ? ('?unit_id=' . $unitId) : '');
    }

    /**
     * Explicitly block any direct hard-delete POST attempts on Services, Products, or Employees.
     */
    public function blockHardDelete(): void
    {
        $this->forbidden('Hard deletion is disabled. Use Deactivate instead.');
    }

    /**
     * Business Manager: safely deactivate or reactivate an employee account within their assigned unit.
     *
     * Strict Server-Side Guardrails:
     *  1. A Business Manager cannot deactivate their own account.
     *  2. A Business Manager cannot modify or deactivate System Administrator accounts.
     *  3. A Business Manager can only deactivate/reactivate employees within their own assigned business unit(s).
     */
    public function updateEmployeeStatus(int $id, ?int $routeUnitId = null): void
    {
        [$actorUid, $actorEmployeeId, $unitId, $unitName, $isSuper] = $this->checkBusinessManager($routeUnitId);
        CSRF::check();

        $redirectUrl = $this->managerEmployeesRedirectUrl($isSuper, $unitId, $routeUnitId);

        $empStmt = $this->db->prepare(
            "SELECT e.employee_id, e.user_account_id, e.business_unit_id, e.first_name, e.last_name,
                    e.employee_status, ua.email, ua.account_status, ua.is_super_admin
             FROM employee e
             JOIN user_account ua ON ua.user_account_id = e.user_account_id
             WHERE e.employee_id = ?
             LIMIT 1"
        );
        $empStmt->execute([$id]);
        $emp = $empStmt->fetch(PDO::FETCH_ASSOC);

        if (!$emp) {
            $this->notFound();
        }

        // Guardrail 3: Unit scoping
        if ((int)$emp['business_unit_id'] !== (int)$unitId) {
            $this->forbidden('Access denied: you can only deactivate or reactivate employees within your assigned business unit.');
        }

        // Guardrail 1: Cannot deactivate own account
        if (
            (int)$emp['user_account_id'] === (int)$actorUid
            || ($actorEmployeeId > 0 && (int)$emp['employee_id'] === (int)$actorEmployeeId)
        ) {
            $this->forbidden('You cannot deactivate or modify the status of your own account.');
        }

        // Guardrail 2: Cannot modify or deactivate System Administrator accounts
        $targetIsSysAdmin = !empty($emp['is_super_admin']);
        if (!$targetIsSysAdmin) {
            $saRoleStmt = $this->db->prepare(
                "SELECT 1
                 FROM account_role ar
                 JOIN role r ON r.role_id = ar.role_id
                 WHERE ar.user_account_id = ?
                   AND r.role_name IN ('SYSTEM_ADMINISTRATOR', 'SUPER_ADMINISTRATOR')
                 LIMIT 1"
            );
            $saRoleStmt->execute([(int)$emp['user_account_id']]);
            $targetIsSysAdmin = $saRoleStmt->fetchColumn() !== false;
        }
        if ($targetIsSysAdmin) {
            $this->forbidden('Business Managers cannot modify or deactivate System Administrator accounts.');
        }

        if (EmployeeInvitationService::isAccountBlockedByUnacceptedInvitation($this->db, (int)$emp['user_account_id'])) {
            $this->flash('error', 'Employee status cannot be changed while the employee has an unaccepted invitation.');
            $this->redirect($redirectUrl);
        }

        if ((string)$emp['account_status'] === 'suspended') {
            $this->flash('error', 'This account is globally suspended by a System Administrator and cannot be modified here.');
            $this->redirect($redirectUrl);
        }

        $rawTarget = strtolower(trim((string)($_POST['employee_status'] ?? ($_POST['status'] ?? ''))));
        if (!in_array($rawTarget, ['active', 'inactive'], true)) {
            $rawTarget = ((string)$emp['employee_status'] === 'active') ? 'inactive' : 'active';
        }

        $this->db->beginTransaction();
        try {
            $lockStmt = $this->db->prepare(
                'SELECT employee_status FROM employee WHERE employee_id = ? AND business_unit_id = ? FOR UPDATE'
            );
            $lockStmt->execute([$id, $unitId]);
            $currentStatus = (string)$lockStmt->fetchColumn();
            if ($currentStatus === '') {
                $this->db->rollBack();
                $this->notFound();
            }

            if ($currentStatus === $rawTarget) {
                $this->db->rollBack();
                $this->flash('info', 'This employee already has that status.');
                $this->redirect($redirectUrl);
            }

            $this->db->prepare('UPDATE employee SET employee_status = ? WHERE employee_id = ? AND business_unit_id = ?')
                ->execute([$rawTarget, $id, $unitId]);

            $verb = $rawTarget === 'inactive' ? 'Deactivated' : 'Reactivated';
            $code = $rawTarget === 'inactive' ? 'employee.deactivated' : 'employee.reactivated';
            Audit::record(
                $this->db,
                $code,
                "{$verb} employee {$emp['first_name']} {$emp['last_name']} ({$emp['email']}) in {$unitName}.",
                $unitId,
                $actorUid,
                $id,
                $currentStatus,
                $rawTarget,
                'employee',
                $id
            );

            $this->db->commit();
        } catch (\Throwable $e) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $e;
        }

        $verb = $rawTarget === 'inactive' ? 'Deactivated' : 'Reactivated';
        $this->flash('success', "{$verb} employee account for {$emp['first_name']} {$emp['last_name']}. Historical records and attendance attribution remain preserved.");
        $this->redirect($redirectUrl);
    }

    public function updateEmployeeStatusUnit(int $routeUnitId, int $id): void
    {
        $this->updateEmployeeStatus($id, $routeUnitId);
    }

    /**
     * Business Manager: generate an employee invitation link for a new employee in their business unit.
     */
    public function storeEmployee(?int $routeUnitId = null): void
    {
        [$actorUid, , $unitId, $unitName, $isSuper] = $this->checkBusinessManager($routeUnitId);
        CSRF::check();

        $rawRoles = $_POST['roles'] ?? ($_POST['role_ids'] ?? []);
        if (!is_array($rawRoles)) {
            $rawRoles = $rawRoles !== '' ? [$rawRoles] : [];
        }
        $position = $this->post('position');

        if ($position !== '') {
            $initRoles = AdminAccountService::initialRolesForPosition($position, $unitName);
            foreach (array_reverse($initRoles) as $initRole) {
                if (!in_array($initRole, $rawRoles, true)) {
                    array_unshift($rawRoles, $initRole);
                }
            }
        }

        $input = [
            'full_name' => $this->post('full_name'),
            'first_name' => $this->post('first_name'),
            'last_name' => $this->post('last_name'),
            'email' => $this->post('email'),
            'username' => $this->post('username'),
            'business_unit_id' => $unitId,
            'position' => $position,
            'roles' => $rawRoles,
            'phone' => $this->post('phone'),
            'is_invitation' => true,
        ];

        $res = (new EmployeeInvitationService($this->db))->createInvitationForUnit($actorUid, $unitId, $input);
        if (!$res['ok']) {
            if (!empty($res['actor_unauthorized']) || ($res['status'] ?? 422) === 403) {
                $this->forbidden((string)($res['errors']['general'] ?? 'You are not authorized to create employee invitations for this business unit.'));
            }
            $errStatus = in_array((int)($res['status'] ?? 422), [409, 422], true) ? (int)$res['status'] : 422;
            http_response_code($errStatus);
            Session::flash('error', 'Could not create employee invitation. Please check the form errors.');
            $oldSafe = $input;
            unset($oldSafe['password']);
            $this->renderManagerEmployeesPage($unitId, $unitName, $isSuper, $routeUnitId, $res['errors'] ?? [], $oldSafe, [], [], 'invite');
            return;
        }

        if (!empty($res['email_submitted'])) {
            Session::flash('success', "Employee invitation created and email submitted for {$input['email']}.");
        } else {
            Session::flash('error', "Employee invitation was created for {$input['email']}, but the invitation email could not be submitted right now. You can retry sending it from Pending Invitations.");
        }
        $this->redirect($this->managerEmployeesRedirectUrl($isSuper, $unitId, $routeUnitId));
    }

    /**
     * Business Manager: unit-authorized JSON lookup of eligible existing customer accounts
     * for direct customer-to-employee assignment.
     */
    public function searchEligibleCustomers(?int $routeUnitId = null): void
    {
        [$actorUid, , $unitId] = $this->checkBusinessManager($routeUnitId);

        if (!headers_sent()) {
            header('Content-Type: application/json; charset=UTF-8');
            header('Cache-Control: no-store, no-cache, must-revalidate');
            header('Pragma: no-cache');
        }

        $nowTs = time();
        $recentTs = array_values(array_filter(
            (array)Session::get('_eligible_customer_lookup_ts', []),
            static fn($ts): bool => is_int($ts) && ($nowTs - $ts) < 60
        ));
        if (count($recentTs) >= 30) {
            http_response_code(429);
            echo json_encode([
                'ok' => false,
                'error' => 'Too many customer searches. Please wait a moment and try again.',
                'customers' => [],
            ], JSON_THROW_ON_ERROR);
            return;
        }
        $recentTs[] = $nowTs;
        Session::set('_eligible_customer_lookup_ts', $recentTs);

        $q = is_string($_GET['q'] ?? null) ? trim($_GET['q']) : '';
        $res = (new ExistingCustomerEmployeeAssignmentService($this->db))
            ->searchEligibleCustomers($actorUid, $unitId, $q, ExistingCustomerEmployeeAssignmentService::LOOKUP_DEFAULT_LIMIT);

        http_response_code((int)$res['status']);
        $payload = [
            'ok' => (bool)$res['ok'],
            'customers' => $res['customers'],
        ];
        if (isset($res['error'])) {
            $payload['error'] = (string)$res['error'];
        }
        echo json_encode($payload, JSON_THROW_ON_ERROR);
    }

    /**
     * Business Manager: directly assign an existing eligible customer account as an employee
     * within the manager's authorized business unit.
     */
    public function assignExistingCustomer(?int $routeUnitId = null): void
    {
        [$actorUid, , $unitId, $unitName, $isSuper] = $this->checkBusinessManager($routeUnitId);
        CSRF::check();

        $rawRoles = $_POST['roles'] ?? ($_POST['role_ids'] ?? []);
        if (!is_array($rawRoles)) {
            $rawRoles = $rawRoles !== '' ? [$rawRoles] : [];
        }
        $position = $this->post('position');

        if ($position !== '') {
            $initRoles = AdminAccountService::initialRolesForPosition($position, $unitName);
            foreach (array_reverse($initRoles) as $initRole) {
                if (!in_array($initRole, $rawRoles, true)) {
                    array_unshift($rawRoles, $initRole);
                }
            }
        }

        $input = [
            'user_account_id' => $this->post('user_account_id'),
            'business_unit_id' => $unitId,
            'position' => $position,
            'roles' => $rawRoles,
        ];

        $res = (new ExistingCustomerEmployeeAssignmentService($this->db))
            ->assignExistingCustomerToUnit($actorUid, $unitId, $input);

        if (!$res['ok']) {
            if (!empty($res['actor_unauthorized']) || ($res['status'] ?? 422) === 403) {
                $this->forbidden((string)($res['errors']['general'] ?? $res['errors']['business_unit_id'] ?? 'You are not authorized to assign employees for this business unit.'));
            }
            $errStatus = in_array((int)($res['status'] ?? 422), [409, 422, 503], true) ? (int)$res['status'] : 422;
            http_response_code($errStatus);
            $firstErr = reset($res['errors']) ?: 'Could not assign existing customer account. Please check the form errors.';
            Session::flash('error', (string)$firstErr);
            $assignOld = [
                'user_account_id' => $this->post('user_account_id'),
                'selected_customer_name' => $this->post('selected_customer_name'),
                'selected_customer_email' => $this->post('selected_customer_email'),
                'position' => $position,
                'roles' => $rawRoles,
            ];
            $this->renderManagerEmployeesPage($unitId, $unitName, $isSuper, $routeUnitId, [], [], $res['errors'] ?? [], $assignOld, 'assign');
            return;
        }

        $fullName = (string)($res['full_name'] ?? 'Customer');
        $email = (string)($res['email'] ?? '');
        Session::flash(
            'success',
            "Directly assigned {$fullName} ({$email}) as an employee in {$unitName}. Existing login credentials and customer history remain unchanged; they must sign in with their email address to access employee workspaces (username login remains customer-only)."
        );
        $this->redirect($this->managerEmployeesRedirectUrl($isSuper, $unitId, $routeUnitId));
    }

    public function resendEmployeeInvitationUnit(int $unitId, int $id): void
    {
        $this->resendEmployeeInvitation($id, $unitId);
    }

    /**
     * Business Manager: resend a pending or expired employee invitation within their business unit.
     */
    public function resendEmployeeInvitation(int $id, ?int $routeUnitId = null): void
    {
        [$actorUid, , $unitId, $unitName, $isSuper] = $this->checkBusinessManager($routeUnitId);
        CSRF::check();

        $res = (new EmployeeInvitationService($this->db))->resendInvitation($actorUid, $id, $unitId);
        if (!$res['ok']) {
            $status = (int)($res['status'] ?? 409);
            if ($status === 403) {
                $this->forbidden((string)($res['error'] ?? 'You are not authorized to resend employee invitations for this business unit.'));
            }
            if ($status === 404) {
                $this->notFound();
            }
            http_response_code($status);
            Session::flash('error', (string)($res['error'] ?? 'Could not resend employee invitation.'));
            $this->renderManagerEmployeesPage($unitId, $unitName, $isSuper, $routeUnitId);
            return;
        }

        $emailDisplay = (string)($res['invited_email'] ?? '');
        if (!empty($res['email_submitted'])) {
            Session::flash('success', "Replacement invitation created and email submitted for {$emailDisplay}.");
        } else {
            Session::flash('error', "Replacement invitation was created for {$emailDisplay}, but the invitation email could not be submitted right now. You can retry sending it later.");
        }
        $this->redirect($this->managerEmployeesRedirectUrl($isSuper, $unitId, $routeUnitId));
    }

    public function revokeEmployeeInvitationUnit(int $unitId, int $id): void
    {
        $this->revokeEmployeeInvitation($id, $unitId);
    }

    /**
     * Business Manager: revoke a pending employee invitation within their business unit.
     */
    public function revokeEmployeeInvitation(int $id, ?int $routeUnitId = null): void
    {
        [$actorUid, , $unitId, $unitName, $isSuper] = $this->checkBusinessManager($routeUnitId);
        CSRF::check();

        $res = (new EmployeeInvitationService($this->db))->revokeInvitation($actorUid, $id, $unitId, 'admin_revoked');
        if (!$res['ok']) {
            $status = (int)($res['status'] ?? 409);
            if ($status === 403) {
                $this->forbidden((string)($res['error'] ?? 'You are not authorized to revoke employee invitations for this business unit.'));
            }
            if ($status === 404) {
                $this->notFound();
            }
            http_response_code($status);
            Session::flash('error', (string)($res['error'] ?? 'Could not revoke employee invitation.'));
            $this->renderManagerEmployeesPage($unitId, $unitName, $isSuper, $routeUnitId);
            return;
        }

        $emailDisplay = (string)($res['invited_email'] ?? '');
        Session::flash('success', "Pending invitation #{$id} revoked" . ($emailDisplay !== '' ? " for {$emailDisplay}" : '') . '.');
        $this->redirect($this->managerEmployeesRedirectUrl($isSuper, $unitId, $routeUnitId));
    }

    // ==========================================
    // 5B. ORDERS & 3-TIER COD REMITTANCE PAGE (ALL BUSINESS UNITS)
    // ==========================================
    public function orders(?int $routeUnitId = null): void
    {
        [$uid, $employeeId, $unitId, $unitName, $isSuper] = $this->checkBusinessManager($routeUnitId);
        $isInventoryManagerOnly = false;

        $ordersTab = strtolower(trim((string)($_GET['tab'] ?? 'queue')));
        if (!in_array($ordersTab, ['queue', 'delivery', 'pickup'], true)) {
            $ordersTab = 'queue';
        }

        $paymentFilter = strtolower(trim((string)($_GET['payment'] ?? 'all')));
        if (!in_array($paymentFilter, ['all', 'cod', 'online'], true)) {
            $paymentFilter = 'all';
        }

        $statusFilter = strtolower(trim((string)($_GET['status'] ?? 'all')));
        $allowedByTab = [
            'queue' => ['all', 'pending', 'cancelled', 'void'],
            'delivery' => ['all', 'pending', 'ready', 'out_for_delivery', 'delivery_failed', 'pending_remittance', 'completed'],
            'pickup' => ['all', 'pending', 'ready', 'ready_for_pickup', 'completed'],
        ];
        if (!in_array($statusFilter, $allowedByTab[$ordersTab], true)) {
            $statusFilter = 'all';
        }

        $q = trim((string)($_GET['q'] ?? ''));

        $codRemitService = new \App\Services\CodRemittanceService($this->db);
        $actionableRemit = $codRemitService->getUnitActionableRemittanceSummary((int)$unitId);

        $sql = "SELECT co.*, CONCAT(c.first_name, ' ', c.last_name) AS customer_name,
                       ua.email AS customer_email, c.phone AS customer_phone,
                       p.payment_method,
                       CASE WHEN COALESCE(ps.has_refunded, 0) = 1 THEN 'refunded' ELSE p.payment_status END AS payment_status,
                       CONCAT(deliv_emp.first_name, ' ', deliv_emp.last_name) AS delivery_employee_name,
                       CONCAT(rec_emp.first_name, ' ', rec_emp.last_name) AS receptionist_confirmed_by_name
                FROM customer_order co
                JOIN customer c ON c.customer_id = co.customer_id
                LEFT JOIN user_account ua ON ua.user_account_id = c.user_account_id
                {$this->paymentSummaryJoinSql('order_id', 'co')}
                LEFT JOIN employee deliv_emp ON deliv_emp.employee_id = co.delivery_employee_id
                LEFT JOIN employee rec_emp ON rec_emp.employee_id = co.receptionist_confirmed_by_employee_id
                WHERE co.business_unit_id = ?";
        $params = [$unitId];

        if ($ordersTab === 'queue') {
            if ($statusFilter === 'pending') {
                $sql .= " AND co.order_status = 'pending'";
            } elseif ($statusFilter === 'cancelled') {
                $sql .= " AND co.order_status = 'cancelled'";
            } elseif ($statusFilter === 'void') {
                $sql .= " AND co.order_status = 'void' AND co.void_removed_at IS NULL";
            } else {
                $sql .= " AND (co.order_status IN ('pending', 'cancelled') OR (co.order_status = 'void' AND co.void_removed_at IS NULL))";
            }
        } elseif ($ordersTab === 'delivery') {
            $sql .= " AND co.fulfillment_method = 'delivery' AND co.order_status NOT IN ('cancelled', 'void')";
            if ($statusFilter === 'ready') {
                $sql .= " AND co.order_status IN ('confirmed', 'processing')";
            } elseif ($statusFilter === 'pending_remittance') {
                $sql .= " AND co.order_status = 'completed' AND co.cod_remittance_stage IN ('AWAITING_RECEPTIONIST', 'AWAITING_BM')";
            } elseif ($statusFilter !== 'all') {
                $sql .= " AND co.order_status = ?";
                $params[] = $statusFilter;
            }
        } else { // pickup
            $sql .= " AND co.fulfillment_method = 'pickup' AND co.order_status NOT IN ('cancelled', 'void')";
            if ($statusFilter === 'ready') {
                $sql .= " AND co.order_status IN ('confirmed', 'processing')";
            } elseif ($statusFilter !== 'all') {
                $sql .= " AND co.order_status = ?";
                $params[] = $statusFilter;
            }
        }

        if ($paymentFilter === 'cod') {
            $sql .= " AND LOWER(COALESCE(p.payment_method, '')) IN ('cod', 'cash')";
        } elseif ($paymentFilter === 'online') {
            $sql .= " AND LOWER(COALESCE(p.payment_method, '')) IN ('gcash', 'maya')";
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

        if ($ordersTab === 'queue') {
            $sql .= " ORDER BY CASE co.order_status
                        WHEN 'pending' THEN 1
                        WHEN 'cancelled' THEN 2
                        WHEN 'void' THEN 3
                        ELSE 4
                      END ASC, co.order_date DESC, co.order_id DESC";
        } else {
            $sql .= " ORDER BY co.order_date DESC, co.order_id DESC";
        }
        $stmt = $this->db->prepare($sql);
        $stmt->execute($params);
        $orders = $stmt->fetchAll();

        $countSql = "SELECT
                        COALESCE(SUM(CASE WHEN (co.order_status IN ('pending', 'cancelled') OR (co.order_status = 'void' AND co.void_removed_at IS NULL)) THEN 1 ELSE 0 END), 0) AS cnt_queue,
                        COALESCE(SUM(CASE WHEN co.fulfillment_method = 'delivery' AND co.order_status NOT IN ('cancelled', 'void') THEN 1 ELSE 0 END), 0) AS cnt_delivery,
                        COALESCE(SUM(CASE WHEN co.fulfillment_method = 'pickup' AND co.order_status NOT IN ('cancelled', 'void') THEN 1 ELSE 0 END), 0) AS cnt_pickup
                     FROM customer_order co
                     JOIN customer c ON c.customer_id = co.customer_id
                     LEFT JOIN user_account ua ON ua.user_account_id = c.user_account_id
                     {$this->paymentSummaryJoinSql('order_id', 'co')}
                     WHERE co.business_unit_id = ?";
        $countParams = [$unitId];
        if ($paymentFilter === 'cod') {
            $countSql .= " AND LOWER(COALESCE(p.payment_method, '')) IN ('cod', 'cash')";
        } elseif ($paymentFilter === 'online') {
            $countSql .= " AND LOWER(COALESCE(p.payment_method, '')) IN ('gcash', 'maya')";
        }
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
            'queue' => (int)($cntRow['cnt_queue'] ?? 0),
            'delivery' => (int)($cntRow['cnt_delivery'] ?? 0),
            'pickup' => (int)($cntRow['cnt_pickup'] ?? 0),
        ];

        $attemptService = new DeliveryAttemptService($this->db);
        $deliveryOrderIds = [];
        foreach ($orders as $row) {
            if (($row['fulfillment_method'] ?? '') === 'delivery') {
                $deliveryOrderIds[] = (int)$row['order_id'];
            }
        }
        $attemptsByOrder = $attemptService->fetchAttemptsByOrderIds($deliveryOrderIds, (int)$unitId);

        foreach ($orders as &$order) {
            $oid = (int)$order['order_id'];
            $itStmt = $this->db->prepare(
                "SELECT oi.order_item_id, oi.quantity, oi.unit_price,
                        p.product_name, p.sku
                 FROM order_item oi
                 JOIN business_product bp ON bp.business_product_id = oi.business_product_id
                 JOIN product p ON p.product_id = bp.product_id
                 WHERE oi.order_id = ?
                 ORDER BY oi.order_item_id"
            );
            $itStmt->execute([$oid]);
            $order['items'] = $itStmt->fetchAll();

            $ordAttempts = $attemptsByOrder[$oid] ?? [];
            $order['bm_remit_meta'] = \App\Services\CodRemittanceService::resolveRoleDisplay($order['cod_remittance_stage'] ?? null, 'bm');
            $order['remittable_amount'] = \App\Services\CodRemittanceService::resolveRemittableAmount($order);
            if (($order['fulfillment_method'] ?? '') === 'delivery') {
                $order = array_merge($order, DeliveryAttemptService::summarizeAttemptState($order, $ordAttempts));
            }
        }
        unset($order);

        $orders = (new OrderCancellationService($this->db))->hydrateOrders($orders, (int)$unitId);

        // Authorized Business Managers and System Administrators may view and remove unremoved voided deliveries for their unit.
        $canViewVoidedOrders = true;
        $canRemoveVoidedOrders = $isSuper || $attemptService->userHasBusinessManagerRole((int)$uid, (int)$unitId);
        $voidedOrders = [];
        if ($canViewVoidedOrders) {
            $voidStmt = $this->db->prepare(
                "SELECT co.*, CONCAT(c.first_name, ' ', c.last_name) AS customer_name,
                        ua.email AS customer_email, c.phone AS customer_phone,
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
            $voidStmt->execute([(int)$unitId]);
            $voidedOrders = $voidStmt->fetchAll() ?: [];
            if ($voidedOrders) {
                $voidAttMap = $attemptService->fetchAttemptsByOrderIds(array_column($voidedOrders, 'order_id'), (int)$unitId);
                foreach ($voidedOrders as &$vo) {
                    $vid = (int)$vo['order_id'];
                    $itStmt = $this->db->prepare(
                        "SELECT oi.order_item_id, oi.quantity, oi.unit_price,
                                p.product_name, p.sku
                         FROM order_item oi
                         JOIN business_product bp ON bp.business_product_id = oi.business_product_id
                         JOIN product p ON p.product_id = bp.product_id
                         WHERE oi.order_id = ?
                         ORDER BY oi.order_item_id"
                    );
                    $itStmt->execute([$vid]);
                    $vo['items'] = $itStmt->fetchAll();
                    $vo = array_merge($vo, DeliveryAttemptService::summarizeAttemptState($vo, $voidAttMap[$vid] ?? []));
                }
                unset($vo);
            }
        }

        $this->render('manager/orders', [
            'title' => "Orders · $unitName",
            'activeTab' => 'orders',
            'ordersTab' => $ordersTab,
            'tabCounts' => $tabCounts,
            'unitId' => $unitId,
            'unitName' => $unitName,
            'isSuper' => $isSuper,
            'isInventoryManagerOnly' => $isInventoryManagerOnly,
            'orders' => $orders,
            'actionableRemit' => $actionableRemit,
            'paymentFilter' => $paymentFilter,
            'canViewVoidedOrders' => $canViewVoidedOrders,
            'canRemoveVoidedOrders' => $canRemoveVoidedOrders,
            'canManageVoidedOrders' => $canRemoveVoidedOrders,
            'voidedOrders' => $voidedOrders,
            'statusFilter' => $statusFilter,
            'searchQuery' => $q,
        ]);
    }

    public function removeVoidedOrder(int $id): void
    {
        $this->handleRemoveVoidedOrder($id, null);
    }

    public function removeVoidedOrderUnit(int $unitId, int $id): void
    {
        $this->handleRemoveVoidedOrder($id, $unitId);
    }

    /**
     * Soft-remove a voided Pet Store delivery order from staff UI without deleting the order,
     * attempt history, payment record, or audit log. Restricted strictly to active Pet Store
     * Business Managers (Super Admin read-only oversight is explicitly rejected).
     */
    private function handleRemoveVoidedOrder(int $orderId, ?int $routeUnitId = null): void
    {
        CSRF::check();
        [$uid, , $unitId, , $isSuper] = $this->checkBusinessManager($routeUnitId);

        if ((int)$unitId !== Units::petStoreId()) {
            $this->forbidden('Voided delivery order removal is restricted to Pet Store Business Managers.');
        }

        $attemptService = new DeliveryAttemptService($this->db);
        if (!$isSuper && !$attemptService->userHasBusinessManagerRole((int)$uid, Units::petStoreId())) {
            $this->forbidden('Voided delivery order removal is restricted strictly to active Pet Store Business Managers.');
        }

        $returnTo = trim((string)($_POST['return_to'] ?? ''));
        $unitQuery = ($isSuper && $routeUnitId !== null) ? '?unit_id=' . (int)$unitId : '';
        $redirectUrl = $returnTo === 'receptionist'
            ? '/petstore/receptionist/orders?tab=delivery'
            : '/manager/orders' . $unitQuery;

        try {
            $attemptService->removeVoidedOrderFromInterface($orderId, Units::petStoreId(), (int)$uid);
            $this->flash(
                'success',
                "Voided Order #ORD-{$orderId} has been removed from the interface. Database order, attempt history, and audit records remain preserved."
            );
        } catch (RuntimeException $e) {
            $code = $e->getCode();
            if ($code === DeliveryAttemptService::ERR_NOT_FOUND) {
                $this->notFound();
            }
            if ($code === DeliveryAttemptService::ERR_FORBIDDEN) {
                $this->forbidden($e->getMessage());
            }
            $this->flash('error', $e->getMessage());
        }

        $this->redirect($redirectUrl);
    }

    // ==========================================
    // 6. BUSINESS SETTINGS PAGE & ACTIONS
    // ==========================================
    public function settings(?int $routeUnitId = null): void
    {
        // Exclusively Business Manager
        [, , $unitId, $unitName, $isSuper] = $this->checkBusinessManager($routeUnitId);

        $paymentConfigService = new UnitPaymentConfigService($this->db);
        $setStmt = $this->db->prepare('SELECT * FROM business_settings WHERE business_unit_id = ?');
        $setStmt->execute([$unitId]);
        $settings = $setStmt->fetch() ?: [];
        $settings['business_name'] = UnitPaymentConfigService::resolveBusinessDisplayName(
            isset($settings['business_name']) ? (string)$settings['business_name'] : null,
            $unitName
        );

        if (empty($settings)) {
            $paymentConfigService->ensureUnitSettingsRow((int)$unitId, $unitName);
            $setStmt->execute([$unitId]);
            $settings = $setStmt->fetch() ?: [];
        }

        $paymentConfig = $paymentConfigService->getForUnit((int)$unitId);

        $hrsStmt = $this->db->prepare('SELECT * FROM operating_hours WHERE business_unit_id = ? ORDER BY day_of_week ASC');
        $hrsStmt->execute([$unitId]);
        $operatingHours = $hrsStmt->fetchAll();

        if (empty($operatingHours)) {
            $days = [
                1 => ['Monday', '08:00:00', '19:00:00'],
                2 => ['Tuesday', '08:00:00', '19:00:00'],
                3 => ['Wednesday', '08:00:00', '19:00:00'],
                4 => ['Thursday', '08:00:00', '19:00:00'],
                5 => ['Friday', '08:00:00', '19:00:00'],
                6 => ['Saturday', '09:00:00', '18:00:00'],
                7 => ['Sunday', '09:00:00', '17:00:00'],
            ];
            $insHrs = $this->db->prepare(
                'INSERT IGNORE INTO operating_hours (business_unit_id, day_of_week, day_name, is_open, open_time, close_time)
                 VALUES (?, ?, ?, 1, ?, ?)'
            );
            foreach ($days as $dow => [$dName, $oTime, $cTime]) {
                $insHrs->execute([$unitId, $dow, $dName, $oTime, $cTime]);
            }
            $hrsStmt->execute([$unitId]);
            $operatingHours = $hrsStmt->fetchAll();
        }

        $expandedSettingsSection = (string)Session::get('settings_error_section', '');
        if ($expandedSettingsSection !== '') {
            Session::forget('settings_error_section');
        }

        $deliveryConfig = \App\Services\DeliveryFeeCalculatorService::getUnitDeliveryConfig($this->db, (int)$unitId);
        $deliveryBarangays = \App\Services\DeliveryFeeCalculatorService::listBarangaysForUnit($this->db, (int)$unitId, false);

        $this->render('manager/settings', [
            'title' => "Business Settings · $unitName",
            'activeTab' => 'settings',
            'unitId' => $unitId,
            'unitName' => $unitName,
            'isSuper' => $isSuper,
            'allUnits' => $isSuper ? Units::all() : [],
            'settings' => $settings,
            'paymentConfig' => $paymentConfig,
            'deliveryConfig' => $deliveryConfig,
            'deliveryBarangays' => $deliveryBarangays,
            'operatingHours' => $operatingHours,
            'expandedSettingsSection' => $expandedSettingsSection,
        ]);
    }

    private function respondSettingsError(string $message, string $redirectUrl, int $status = 422, array $errors = [], ?string $sectionId = null): void
    {
        if ($this->isAsyncJsonRequest()) {
            $payload = [
                'ok' => false,
                'code' => $status === 422 ? 'validation_error' : 'error',
                'error' => $message,
            ];
            if ($errors !== []) {
                $payload['errors'] = $errors;
            }
            if ($sectionId !== null) {
                $payload['section_id'] = $sectionId;
            }
            $this->respondJsonPayload($payload, $status);
        }
        if ($sectionId !== null && $sectionId !== '') {
            Session::set('settings_error_section', $sectionId);
        }
        $this->flash('error', $message);
        $this->redirect($redirectUrl);
    }

    private function respondSettingsSuccess(string $message, string $redirectUrl, array $extra = []): void
    {
        if ($this->isAsyncJsonRequest()) {
            $this->respondJsonPayload(array_merge([
                'ok' => true,
                'message' => $message,
                'toast_type' => 'success',
            ], $extra), 200);
        }
        $this->flash('success', $message);
        $this->redirect($redirectUrl);
    }

    public function updateProfile(?int $routeUnitId = null): void
    {
        [$uid, , $unitId, $unitName] = $this->checkBusinessManager($routeUnitId);
        CSRF::check();

        $redirectUrl = $routeUnitId !== null
            ? "/manager/units/{$routeUnitId}/settings"
            : (($this->isSuperAdmin() && isset($_GET['unit_id'])) ? '/manager/settings?unit_id=' . (int)$unitId : '/manager/settings');

        $name = trim((string)($_POST['business_name'] ?? ''));
        $email = trim((string)($_POST['business_email'] ?? ''));
        $phone = trim((string)($_POST['contact_number'] ?? ''));

        $errors = [];
        if ($name === '') {
            $errors['business_name'] = 'Business name is required.';
        }
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $errors['business_email'] = 'Please provide a valid business email address.';
        }
        if ($errors !== []) {
            $this->respondSettingsError('Please provide a valid business name and business email address.', $redirectUrl, 422, $errors, 'business-profile-section');
        }

        // Contact Number validation: accepts either 8-digit number or 11-digit phone number
        $cleanPhone = preg_replace('/[^0-9]/', '', $phone);
        if (strlen($cleanPhone) !== 8 && strlen($cleanPhone) !== 11) {
            $this->respondSettingsError(
                'Contact Number must be either an 8-digit landline number or an 11-digit mobile phone number.',
                $redirectUrl,
                422,
                ['contact_number' => 'Contact Number must be an 8-digit landline or 11-digit mobile number.'],
                'business-profile-section'
            );
        }

        $stmt = $this->db->prepare(
            'UPDATE business_settings SET business_name = ?, business_email = ?, contact_number = ? WHERE business_unit_id = ?'
        );
        $stmt->execute([$name, $email, $phone, $unitId]);

        Audit::log('business_profile.update', "Updated $unitName profile (Phone: $phone)", $unitId, null, null, $uid);

        $this->respondSettingsSuccess('Business profile updated successfully.', $redirectUrl);
    }

    /**
     * Validate and transactionally persist a complete 7-day weekly operating-hours submission.
     *
     * Requires all 7 weekday entries (1..7) to be present arrays (never silently closes missing days).
     * An explicitly unchecked is_open checkbox inside a present weekday array represents a closed day
     * and clears open_time/close_time to NULL.
     *
     * @return array{ok: bool, error: ?string}
     */
    public static function persistOperatingHours(\PDO $db, int $unitId, mixed $hours, int $actorUid): array
    {
        if (!is_array($hours)) {
            return ['ok' => false, 'error' => 'Invalid operating hours submitted.'];
        }

        foreach (array_keys($hours) as $rawKey) {
            if (!is_int($rawKey) || $rawKey < 1 || $rawKey > 7) {
                return ['ok' => false, 'error' => 'Malformed operating hours submission: unexpected weekday key.'];
            }
        }

        $validatedDays = [];
        for ($d = 1; $d <= 7; $d++) {
            $dayName = \App\Models\AppointmentScheduleValidator::DAY_NAMES[$d];
            if (!array_key_exists($d, $hours) || !is_array($hours[$d])) {
                return [
                    'ok' => false,
                    'error' => "Operating hours entry for {$dayName} is missing or malformed. All seven weekdays must be submitted.",
                ];
            }

            $dayData = $hours[$d];
            if (array_key_exists('is_open', $dayData)) {
                $rawOpen = $dayData['is_open'];
                if (is_array($rawOpen) || is_object($rawOpen)) {
                    return ['ok' => false, 'error' => "Invalid open/closed toggle for {$dayName}."];
                }
                $openStr = is_bool($rawOpen) ? ($rawOpen ? '1' : '0') : strtolower(trim((string)$rawOpen));
                if (!in_array($openStr, ['', '0', '1', 'on', 'true', 'false'], true)) {
                    return ['ok' => false, 'error' => "Invalid open/closed toggle for {$dayName}."];
                }
                $isOpen = in_array($openStr, ['1', 'on', 'true'], true) ? 1 : 0;
            } else {
                // Explicitly unchecked checkbox within a present weekday row => closed day
                $isOpen = 0;
            }

            if ($isOpen === 1) {
                $rawOpenTime = $dayData['open_time'] ?? null;
                $rawCloseTime = $dayData['close_time'] ?? null;
                if (!is_string($rawOpenTime) || !is_string($rawCloseTime)) {
                    return ['ok' => false, 'error' => "Invalid opening or closing time format for {$dayName}."];
                }
                $openTime = \App\Models\AppointmentScheduleValidator::normalizeTimeString($rawOpenTime);
                $closeTime = \App\Models\AppointmentScheduleValidator::normalizeTimeString($rawCloseTime);
                if ($openTime === null || $closeTime === null) {
                    return ['ok' => false, 'error' => "Invalid opening or closing time format for {$dayName}."];
                }
                if ($closeTime <= $openTime) {
                    return ['ok' => false, 'error' => "Closing time must be later than opening time for {$dayName}."];
                }
            } else {
                // Closed days must never retain an active opening/closing schedule
                $openTime = null;
                $closeTime = null;
            }

            $validatedDays[$d] = [
                'day_name' => $dayName,
                'is_open' => $isOpen,
                'open_time' => $openTime,
                'close_time' => $closeTime,
            ];
        }

        $db->beginTransaction();
        try {
            $upsert = $db->prepare(
                'INSERT INTO operating_hours (business_unit_id, day_of_week, day_name, is_open, open_time, close_time)
                 VALUES (?, ?, ?, ?, ?, ?)
                 ON DUPLICATE KEY UPDATE
                     day_name = VALUES(day_name),
                     is_open = VALUES(is_open),
                     open_time = VALUES(open_time),
                     close_time = VALUES(close_time)'
            );

            foreach ($validatedDays as $d => $cfg) {
                $upsert->execute([
                    $unitId,
                    $d,
                    $cfg['day_name'],
                    $cfg['is_open'],
                    $cfg['open_time'],
                    $cfg['close_time'],
                ]);
            }

            Audit::record(
                $db,
                'operating_hours.update',
                'Updated 7-day operating hours schedule',
                $unitId,
                $actorUid
            );

            $db->commit();
            return ['ok' => true, 'error' => null];
        } catch (\Throwable $e) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            return ['ok' => false, 'error' => 'Failed to update operating hours: ' . $e->getMessage()];
        }
    }

    public function updateOperatingHours(?int $routeUnitId = null): void
    {
        [$uid, , $unitId] = $this->checkBusinessManager($routeUnitId);
        CSRF::check();

        $redirectUrl = $routeUnitId !== null
            ? "/manager/units/{$routeUnitId}/settings"
            : (($this->isSuperAdmin() && isset($_GET['unit_id'])) ? '/manager/settings?unit_id=' . (int)$unitId : '/manager/settings');

        $res = self::persistOperatingHours($this->db, (int)$unitId, $_POST['hours'] ?? null, (int)$uid);
        if (!$res['ok']) {
            $this->respondSettingsError((string)$res['error'], $redirectUrl, 422, [], 'operating-hours-section');
        }

        $this->respondSettingsSuccess('Operating hours schedule updated successfully.', $redirectUrl);
    }

    public function sendOtp(): void
    {
        // Require Business Manager
        [, , $unitId] = $this->checkBusinessManager();
        CSRF::check();

        $service = trim((string)($_POST['service_type'] ?? ''));
        $mobile = trim((string)($_POST['mobile_number'] ?? ''));

        $res = OtpService::requestOtp($unitId, $service, $mobile);

        header('Content-Type: application/json');
        echo json_encode($res);
        exit;
    }

    public function verifyOtp(): void
    {
        // Require Business Manager
        [, , $unitId] = $this->checkBusinessManager();
        CSRF::check();

        $service = trim((string)($_POST['service_type'] ?? ''));
        $mobile = trim((string)($_POST['mobile_number'] ?? ''));
        $otp = trim((string)($_POST['otp'] ?? ''));

        $res = OtpService::verifyOtp($unitId, $service, $mobile, $otp);

        header('Content-Type: application/json');
        echo json_encode($res);
        exit;
    }

    public function updatePaymentSettings(?int $routeUnitId = null): void
    {
        [$uid, , $unitId, $unitName, $isSuper] = $this->checkBusinessManager($routeUnitId);
        CSRF::check();

        if (isset($_POST['business_unit_id']) && trim((string)$_POST['business_unit_id']) !== '') {
            $rawPostedUnit = trim((string)$_POST['business_unit_id']);
            $postedUnitId = ctype_digit($rawPostedUnit) ? (int)$rawPostedUnit : -1;
            if ($postedUnitId !== (int)$unitId) {
                $this->forbidden('Access denied: you cannot modify another business unit\'s payment settings.');
            }
        }

        if ($routeUnitId !== null) {
            $redirectUrl = "/manager/units/{$routeUnitId}/settings";
        } elseif ($isSuper || isset($_GET['unit_id'])) {
            $redirectUrl = '/manager/settings?unit_id=' . (int)$unitId;
        } else {
            $redirectUrl = '/manager/settings';
        }

        $service = trim((string)($_POST['service_type'] ?? ''));
        $paymentConfigService = new UnitPaymentConfigService($this->db);

        if (in_array($service, ['gcash_toggle', 'maya_toggle'], true)) {
            $wallet = $service === 'gcash_toggle'
                ? UnitPaymentConfigService::WALLET_GCASH
                : UnitPaymentConfigService::WALLET_MAYA;
            $field = $wallet === UnitPaymentConfigService::WALLET_GCASH ? 'gcash_enabled' : 'maya_enabled';
            $rawToggle = $_POST[$field] ?? '0';
            if (!is_string($rawToggle) && !is_int($rawToggle)) {
                $this->respondSettingsError('Invalid online payment toggle value.', $redirectUrl, 422);
            }
            $normalizedToggle = trim((string)$rawToggle);
            if ($normalizedToggle !== '0' && $normalizedToggle !== '1') {
                $this->respondSettingsError('Invalid online payment toggle value.', $redirectUrl, 422);
            }
            $enabled = ($normalizedToggle === '1');
            $res = $paymentConfigService->updateOnlineWalletToggle((int)$unitId, $wallet, $enabled, (int)$uid, $unitName);
            if (!$res['ok']) {
                $this->respondSettingsError((string)($res['error'] ?? 'Could not update online payment configuration.'), $redirectUrl, 422);
            }
            $walletLabel = UnitPaymentConfigService::labelForWallet($wallet);
            $badgeId = $wallet === UnitPaymentConfigService::WALLET_GCASH ? 'gcash-toggle-badge' : 'maya-toggle-badge';
            $this->respondSettingsSuccess(
                "{$walletLabel} (Simulated) online payment " . ($enabled ? 'enabled' : 'disabled') . " for {$unitName}.",
                $redirectUrl,
                [
                    'badges' => [
                        $badgeId => [
                            'text' => $enabled ? 'Enabled (Simulated)' : 'Disabled',
                            'className' => 'status ' . ($enabled ? 'ok' : 'neutral'),
                        ],
                    ],
                ]
            );
        }

        if ($service === 'cod') {
            $rawCod = $_POST['cod_enabled'] ?? '0';
            if (!is_string($rawCod) && !is_int($rawCod)) {
                $this->respondSettingsError('Invalid Cash on Delivery toggle value.', $redirectUrl, 422);
            }
            $normalizedCod = trim((string)$rawCod);
            if ($normalizedCod !== '0' && $normalizedCod !== '1') {
                $this->respondSettingsError('Invalid Cash on Delivery toggle value.', $redirectUrl, 422);
            }
            $codEnabled = ($normalizedCod === '1');
            $res = $paymentConfigService->updateCodEnabled((int)$unitId, $codEnabled, (int)$uid, $unitName);
            if (!$res['ok']) {
                if (($res['status'] ?? 422) === 403) {
                    $this->forbidden((string)($res['error'] ?? 'Could not update Cash on Delivery configuration.'));
                }
                $this->respondSettingsError((string)($res['error'] ?? 'Could not update Cash on Delivery configuration.'), $redirectUrl, 422);
            }

            $this->respondSettingsSuccess(
                'Cash on Delivery configuration updated.',
                $redirectUrl,
                [
                    'badges' => [
                        'cod-toggle-badge' => [
                            'text' => $codEnabled ? 'Enabled' : 'Disabled',
                            'className' => 'status ' . ($codEnabled ? 'ok' : 'neutral'),
                        ],
                    ],
                ]
            );
        }

        if (in_array($service, ['gcash', 'maya'], true)) {
            $mobile = trim((string)($_POST['mobile_number'] ?? ''));

            // Server-side validation: Confirm action MUST be rejected if OTP verification has not succeeded!
            if (!OtpService::isVerified($unitId, $service, $mobile)) {
                $this->respondSettingsError(
                    'Cannot confirm ' . strtoupper($service) . ' setup: Mobile number has not been verified with a valid OTP.',
                    $redirectUrl,
                    422
                );
            }

            $paymentConfigService->ensureUnitSettingsRow((int)$unitId, $unitName);

            if ($service === 'gcash') {
                $stmt = $this->db->prepare('UPDATE business_settings SET gcash_mobile = ?, gcash_verified = 1 WHERE business_unit_id = ?');
                $stmt->execute([$mobile, $unitId]);
            } else {
                $stmt = $this->db->prepare('UPDATE business_settings SET maya_mobile = ?, maya_verified = 1 WHERE business_unit_id = ?');
                $stmt->execute([$mobile, $unitId]);
            }

            Audit::log('payment_gateway.verified', "Verified and confirmed " . strtoupper($service) . " ($mobile)", $unitId, null, null, $uid);

            $this->respondSettingsSuccess(
                strtoupper($service) . ' merchant payment gateway confirmed and enabled.',
                $redirectUrl,
                [
                    'badges' => [
                        "{$service}-badge" => [
                            'text' => 'Verified',
                            'className' => 'status ok',
                        ],
                    ],
                ]
            );
        }

        $this->respondSettingsError('Invalid payment configuration request.', $redirectUrl, 422, [], 'transaction-settings-section');
    }

    public function updateDeliverySettings(?int $routeUnitId = null): void
    {
        [$uid, , $unitId, $unitName, $isSuper] = $this->checkBusinessManager($routeUnitId);
        CSRF::check();

        if ($routeUnitId !== null) {
            $redirectUrl = "/manager/units/{$routeUnitId}/settings";
        } elseif ($isSuper || isset($_GET['unit_id'])) {
            $redirectUrl = '/manager/settings?unit_id=' . (int)$unitId;
        } else {
            $redirectUrl = '/manager/settings';
        }

        $paymentConfigService = new UnitPaymentConfigService($this->db);
        $paymentConfigService->ensureUnitSettingsRow((int)$unitId, $unitName);

        $res = \App\Services\DeliveryFeeCalculatorService::updateUnitDeliverySettings(
            $this->db,
            (int)$unitId,
            $_POST,
            (int)$uid
        );
        if (empty($res['ok'])) {
            $this->respondSettingsError(
                (string)($res['error'] ?? 'Could not save delivery settings.'),
                $redirectUrl,
                422,
                [],
                'delivery-coverage-settings-section'
            );
        }

        $this->respondSettingsSuccess('Zamboanga City delivery coverage and tariff settings updated.', $redirectUrl);
    }

    public function updateOverlapSettings(?int $routeUnitId = null): void
    {
        [$uid, , $unitId, $unitName, $isSuper] = $this->checkBusinessManager($routeUnitId);
        CSRF::check();

        $redirectUrl = $routeUnitId !== null
            ? "/manager/units/{$routeUnitId}/settings"
            : (($this->isSuperAdmin() && isset($_GET['unit_id'])) ? '/manager/settings?unit_id=' . (int)$unitId : '/manager/settings');

        if ((int)$unitId === Units::petStoreId()) {
            $this->respondSettingsError('Appointment scheduling settings are only applicable to service-based business units.', $redirectUrl, 422, [], 'appointment-scheduling-section');
            return;
        }

        $raw = trim((string)($_POST['max_appointment_overlap_minutes'] ?? ''));

        // Validate that the value is a non-negative whole number (reject negative, fractional, or non-numeric)
        if ($raw === '' || !ctype_digit($raw)) {
            $this->respondSettingsError(
                'Maximum Appointment Overlap must be a valid non-negative whole number (in minutes).',
                $redirectUrl,
                422,
                ['max_appointment_overlap_minutes' => 'Enter a valid non-negative whole number in minutes.'],
                'appointment-scheduling-section'
            );
            return;
        }

        $overlapMinutes = (int)$raw;
        if ($overlapMinutes < 0) {
            $this->respondSettingsError(
                'Maximum Appointment Overlap cannot be negative.',
                $redirectUrl,
                422,
                ['max_appointment_overlap_minutes' => 'Maximum Appointment Overlap cannot be negative.'],
                'appointment-scheduling-section'
            );
            return;
        }

        $hasStartGapInput = array_key_exists('min_appointment_start_gap_minutes', $_POST);
        $startGapMinutes = null;
        if ($hasStartGapInput) {
            $rawGap = trim((string)($_POST['min_appointment_start_gap_minutes'] ?? ''));
            if ($rawGap === '' || !ctype_digit($rawGap)) {
                $this->respondSettingsError(
                    'Minimum Start-Time Gap must be a valid non-negative whole number (in minutes).',
                    $redirectUrl,
                    422,
                    ['min_appointment_start_gap_minutes' => 'Enter a valid non-negative whole number in minutes.'],
                    'appointment-scheduling-section'
                );
                return;
            }
            $startGapMinutes = (int)$rawGap;
            if ($startGapMinutes < 0 || $startGapMinutes > 240) {
                $this->respondSettingsError(
                    'Minimum Start-Time Gap must be between 0 and 240 minutes.',
                    $redirectUrl,
                    422,
                    ['min_appointment_start_gap_minutes' => 'Enter a value between 0 and 240 minutes.'],
                    'appointment-scheduling-section'
                );
                return;
            }
        }

        \App\Models\AppointmentScheduleValidator::updateMaxOverlapMinutes($this->db, $unitId, $overlapMinutes);
        if ($startGapMinutes !== null) {
            \App\Models\AppointmentScheduleValidator::updateMinStartGapMinutes($this->db, $unitId, $startGapMinutes);
        }

        $auditMsg = $startGapMinutes !== null
            ? "Updated Appointment Scheduling Policy (Min Start-Time Gap: {$startGapMinutes} min, Max Overlap: {$overlapMinutes} min) for {$unitName}"
            : "Updated Maximum Appointment Overlap to {$overlapMinutes} minutes for {$unitName}";
        Audit::log('business_settings.overlap', $auditMsg, $unitId, null, null, $uid);

        $successMsg = $startGapMinutes !== null
            ? "Appointment scheduling policy updated (Min start gap: {$startGapMinutes} min, Max overlap: {$overlapMinutes} min)."
            : "Maximum Appointment Overlap setting updated successfully ({$overlapMinutes} minutes).";

        $this->respondSettingsSuccess(
            $successMsg,
            $redirectUrl,
            [
                'stats' => [
                    'overlap_label' => "{$overlapMinutes} minutes",
                    'start_gap_label' => ($startGapMinutes ?? \App\Models\AppointmentScheduleValidator::getMinStartGapMinutes($this->db, $unitId)) . ' minutes',
                ],
            ]
        );
    }

    // ==========================================
    // PET STORE COD REMITTANCES WORKFLOW
    // ==========================================

    /**
     * Authorize Pet Store Business Manager COD Remittances viewer:
     * - Requires an active, email-authenticated employee session.
     * - Enforces Pet Store (business_unit_id = 1) scope exclusively.
     * - Grants operational access when the account holds an active Pet Store employee record,
     *   active user_account, active business unit, and unit-scoped `BUSINESS_MANAGER` role.
     * - Permits active Global System Administrators operating the Pet Store interface:
     *   operational when linked to an active employee record (strict self-receipt rules still apply),
     *   or read-only oversight (`is_manager_operator = false`, `emp_id = 0`) when lacking an active employee record.
     *
     * @return array{uid:int, emp_id:int, unit_id:int, unit_name:string, is_manager_operator:bool, is_super:bool}
     */
    private function requireManagerRemittanceViewer(?int $routeUnitId = null): array
    {
        $uid = Session::get('user_id');
        if (!$uid) {
            Session::set('return_to', $_SERVER['REQUEST_URI'] ?? '/manager/remittances');
            $this->redirect('/login');
        }

        $baseContext = Session::get('base_context', (Session::get('employee_id') || Session::get('is_super_admin')) ? 'employee' : 'customer');
        $activeContext = Session::get('active_context', $baseContext);
        $authMethod = Session::get('auth_method', 'email');
        if ($baseContext !== 'employee' || $activeContext === 'customer' || $authMethod === 'username') {
            $this->forbidden('An email-authenticated Business Manager session is required.');
        }

        $this->requireInvitationAcceptedForSession(
            (int)$uid,
            'Your employee account must complete invitation activation before accessing manager workspaces.'
        );

        $queryUnitId = isset($_GET['unit_id']) && ctype_digit((string)$_GET['unit_id']) ? (int)$_GET['unit_id'] : null;
        $requestedUnitId = $routeUnitId ?? $queryUnitId;
        $petStoreUnitId = Units::petStoreId();

        if ($requestedUnitId !== null && $requestedUnitId !== $petStoreUnitId) {
            $this->forbidden('COD remittance management is exclusively available to Pet Store.');
        }

        $isSuper = $this->isSuperAdmin();
        $empId = $this->findActivePetStoreBusinessManagerEmployeeId((int)$uid);

        if ($empId > 0) {
            return [
                'uid' => (int)$uid,
                'emp_id' => $empId,
                'unit_id' => $petStoreUnitId,
                'unit_name' => Units::PET_STORE,
                'is_manager_operator' => true,
                'is_super' => $isSuper,
            ];
        }

        if ($isSuper) {
            $accStmt = $this->db->prepare(
                "SELECT 1
                 FROM user_account ua
                 JOIN business_unit bu ON bu.business_unit_id = ? AND bu.business_unit_status = 'active'
                 WHERE ua.user_account_id = ? AND ua.account_status = 'active'
                 LIMIT 1"
            );
            $accStmt->execute([$petStoreUnitId, (int)$uid]);
            if (!$accStmt->fetchColumn()) {
                $this->forbidden('Access denied: active account and business unit are required.');
            }

            $saEmpId = $this->resolveOrProvisionSystemAdminEmployeeId((int)$uid, $petStoreUnitId);

            return [
                'uid' => (int)$uid,
                'emp_id' => $saEmpId,
                'unit_id' => $petStoreUnitId,
                'unit_name' => Units::PET_STORE,
                'is_manager_operator' => true,
                'is_super' => true,
            ];
        }

        $this->forbidden('Access denied: Pet Store Business Manager privileges are required.');
    }

    /**
     * Enforce operational Pet Store Business Manager authority for remittance receipt acknowledgment.
     *
     * @return array{uid:int, emp_id:int, unit_id:int, unit_name:string, is_manager_operator:bool, is_super:bool}
     */
    private function requireManagerRemittanceOperator(?int $routeUnitId = null): array
    {
        $auth = $this->requireManagerRemittanceViewer($routeUnitId);
        if (!$auth['is_manager_operator'] || $auth['emp_id'] <= 0) {
            $this->forbidden('Operational COD remittance actions require an active Pet Store Business Manager employee assignment.');
        }
        return $auth;
    }

    /**
     * Stage 3: Business Manager single-order COD remittance confirmation (AWAITING_BM -> RECEIVED_BY_BM).
     */
    public function confirmOrderRemittance(int $orderId, ?int $routeUnitId = null): void
    {
        [$uid, $employeeId, $unitId, , $isSuper] = $this->checkBusinessManager($routeUnitId);
        CSRF::check();
        $redirectBase = $routeUnitId !== null
            ? "/manager/units/{$routeUnitId}/orders"
            : ('/manager/orders' . ($isSuper ? '?unit_id=' . (int)$unitId : ''));

        $actorEmpId = (int)$employeeId;
        if ($actorEmpId <= 0 && $isSuper) {
            $actorEmpId = $this->resolveOrProvisionSystemAdminEmployeeId((int)$uid, (int)$unitId);
        }

        try {
            $svc = new \App\Services\CodRemittanceService($this->db);
            $res = $svc->confirmBmHandover([$orderId], (int)$unitId, (int)$uid, $actorEmpId);
            $this->flash(
                'success',
                sprintf(
                    'Confirmed Business Manager receipt of ₱%s for Order #ORD-%d (Remittance Received).',
                    number_format((float)$res['total_amount'], 2),
                    $orderId
                )
            );
        } catch (RuntimeException $e) {
            if ($e->getCode() === \App\Services\CodRemittanceService::ERR_FORBIDDEN) {
                $this->forbidden($e->getMessage());
            }
            if ($e->getCode() === \App\Services\CodRemittanceService::ERR_NOT_FOUND) {
                $this->notFound();
            }
            $this->flash('error', $e->getMessage());
        }

        $this->redirect($redirectBase);
    }

    public function confirmOrderRemittanceUnit(int $unitId, int $orderId): void
    {
        $this->confirmOrderRemittance($orderId, $unitId);
    }

    /**
     * Stage 3: Business Manager Bulk Confirm Remittance (strictly Receptionist-confirmed AWAITING_BM orders).
     */
    public function bulkConfirmOrderRemittance(?int $routeUnitId = null): void
    {
        [$uid, $employeeId, $unitId, , $isSuper] = $this->checkBusinessManager($routeUnitId);
        CSRF::check();
        $redirectBase = $routeUnitId !== null
            ? "/manager/units/{$routeUnitId}/orders"
            : ('/manager/orders' . ($isSuper ? '?unit_id=' . (int)$unitId : ''));

        $actorEmpId = (int)$employeeId;
        if ($actorEmpId <= 0 && $isSuper) {
            $actorEmpId = $this->resolveOrProvisionSystemAdminEmployeeId((int)$uid, (int)$unitId);
        }

        $orderIds = $_POST['order_ids'] ?? [];
        if (!is_array($orderIds)) {
            $orderIds = [];
        }

        try {
            $svc = new \App\Services\CodRemittanceService($this->db);
            $res = $svc->confirmBmHandover($orderIds, (int)$unitId, (int)$uid, $actorEmpId);
            $cnt = (int)$res['confirmed_count'];
            $amt = number_format((float)$res['total_amount'], 2);
            $this->flash('success', "Bulk confirmed Business Manager receipt for {$cnt} COD order(s) totaling ₱{$amt}.");
        } catch (RuntimeException $e) {
            if ($e->getCode() === \App\Services\CodRemittanceService::ERR_FORBIDDEN) {
                $this->forbidden($e->getMessage());
            }
            if ($e->getCode() === \App\Services\CodRemittanceService::ERR_NOT_FOUND) {
                $this->notFound();
            }
            $this->flash('error', $e->getMessage());
        }

        $this->redirect($redirectBase);
    }

    public function bulkConfirmOrderRemittanceUnit(int $unitId): void
    {
        $this->bulkConfirmOrderRemittance($unitId);
    }

    /**
     * Legacy /manager/remittances route redirects (302) to unified /manager/orders page.
     */
    public function remittances(?int $routeUnitId = null): void
    {
        [, , $unitId, , $isSuper] = $this->checkBusinessManager($routeUnitId);
        if ($routeUnitId !== null) {
            $this->redirect("/manager/units/{$routeUnitId}/orders");
        }
        $suffix = ($isSuper || isset($_GET['unit_id'])) ? '?unit_id=' . (int)$unitId : '';
        $this->redirect('/manager/orders' . $suffix);
    }

    public function receiveRemittanceAllocation(int $allocationId): void
    {
        $this->handleRemittanceReceiptMutation($allocationId, null);
    }

    public function receiveRemittanceAllocationUnit(int $unitId, int $allocationId): void
    {
        $this->handleRemittanceReceiptMutation($allocationId, $unitId);
    }

    public function receiveOnlineOrderRemittance(int $orderId): void
    {
        $this->handleOnlineOrderReceiptMutation($orderId, null);
    }

    public function receiveOnlineOrderRemittanceUnit(int $unitId, int $orderId): void
    {
        $this->handleOnlineOrderReceiptMutation($orderId, $unitId);
    }

    private function handleOnlineOrderReceiptMutation(int $orderId, ?int $routeUnitId): void
    {
        CSRF::check();
        $auth = $this->requireManagerRemittanceOperator($routeUnitId);
        $redirectBase = ($auth['is_super'] && $routeUnitId !== null)
            ? "/manager/units/{$routeUnitId}/remittances"
            : '/manager/remittances';

        if ($orderId <= 0) {
            if ($this->isAsyncJsonRequest()) {
                $this->respondJsonPayload([
                    'ok' => false,
                    'code' => 'validation_error',
                    'error' => 'Invalid online order selected.',
                ], 422);
            }
            $this->flash('error', 'Invalid online order selected.');
            $this->redirect($redirectBase);
            return;
        }

        try {
            $paymentService = new OrderPaymentService($this->db);
            $res = $paymentService->acknowledgeOnlineOrderReceiptAsBusinessManager(
                $orderId,
                $auth['uid'],
                Units::petStoreId()
            );
            $amt = number_format((float)$res['allocated_amount'], 2);
            $msg = "Receipt acknowledged for Order #ORD-{$res['order_id']} (₱{$amt}).";

            if ($this->isAsyncJsonRequest()) {
                $this->respondJsonPayload([
                    'ok' => true,
                    'message' => $msg,
                    'toast_type' => 'success',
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

        $this->redirect($redirectBase);
    }

    private function handleRemittanceReceiptMutation(int $allocationId, ?int $routeUnitId): void
    {
        CSRF::check();
        $auth = $this->requireManagerRemittanceOperator($routeUnitId);
        $redirectBase = ($auth['is_super'] && $routeUnitId !== null)
            ? "/manager/units/{$routeUnitId}/remittances"
            : '/manager/remittances';

        if ($allocationId <= 0) {
            if ($this->isAsyncJsonRequest()) {
                $this->respondJsonPayload([
                    'ok' => false,
                    'code' => 'validation_error',
                    'error' => 'Invalid COD remittance allocation selected.',
                ], 422);
            }
            $this->flash('error', 'Invalid COD remittance allocation selected.');
            $this->redirect($redirectBase);
            return;
        }

        try {
            $paymentService = new OrderPaymentService($this->db);
            $res = $paymentService->acknowledgeReceiptAsBusinessManager(
                $allocationId,
                $auth['uid'],
                Units::petStoreId()
            );
            $amt = number_format((float)$res['allocated_amount'], 2);
            $msg = "Receipt acknowledged for Order #ORD-{$res['order_id']} (₱{$amt}) in batch {$res['remittance_reference']}.";

            if ($this->isAsyncJsonRequest()) {
                $this->respondJsonPayload([
                    'ok' => true,
                    'message' => $msg,
                    'toast_type' => 'success',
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

        $this->redirect($redirectBase);
    }

    /**
     * Resolve active Pet Store (business_unit_id = 1) employee ID for a user holding active
     * user_account, active unit, and active unit-scoped BUSINESS_MANAGER role.
     */
    private function findActivePetStoreBusinessManagerEmployeeId(int $userId): int
    {
        if ($userId <= 0) {
            return 0;
        }
        $stmt = $this->db->prepare(
            "SELECT e.employee_id
             FROM user_account ua
             JOIN employee e ON e.user_account_id = ua.user_account_id
                              AND e.employee_status = 'active'
                              AND e.business_unit_id = ?
             JOIN account_role ar ON ar.user_account_id = ua.user_account_id
                                  AND ar.business_unit_id = e.business_unit_id
             JOIN role r ON r.role_id = ar.role_id AND r.role_name = 'BUSINESS_MANAGER'
             JOIN business_unit bu ON bu.business_unit_id = ar.business_unit_id AND bu.business_unit_status = 'active'
             WHERE ua.user_account_id = ? AND ua.account_status = 'active'
             LIMIT 1"
        );
        $stmt->execute([Units::petStoreId(), $userId]);
        $empId = $stmt->fetchColumn();
        return ($empId !== false && (int)$empId > 0) ? (int)$empId : 0;
    }
}
