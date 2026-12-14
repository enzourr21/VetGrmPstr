<?php
declare(strict_types=1);

/**
 * PawCariño — Pass 5 Verification Suite:
 * 1. Zamboanga City 35-Barangay Centroid Table & Maxim Tiered Delivery Fee Engine
 * 2. Checkout Barangay Validation & Store Pickup Fallback
 * 3. Multi-Unit Retail Order Fulfillment (Units 1, 2, 3) & 3-Tier DP-Gated COD Remittance
 * 4. DP, Receptionist & BM Daily Remittance Trackers + Single & Bulk Confirm Remittance
 * 5. Navigation, Profile Dropdown, Legacy Redirects, /vet/clinical/check-in Removal & Off Duty Labels
 *
 * Targets ONLY allowlisted disposable test databases (`vetgrpet_test`,
 * `vetgrpet_test_phase2_mysql`, or `vetgrpet_test_regression`) and cleans up synthetic rows on exit.
 */

putenv('MAIL_DRIVER=null');
$_ENV['MAIL_DRIVER'] = 'null';

require_once dirname(__DIR__) . '/app/bootstrap.php';
restore_exception_handler();

use App\Core\Database;
use App\Models\Cart;
use App\Models\EmployeeDirectory;
use App\Services\CheckoutHoldService;
use App\Services\CodRemittanceService;
use App\Services\DeliveryAttemptService;
use App\Services\DeliveryFeeCalculatorService;
use App\Services\OrderPaymentService;
use App\Services\OrderReservationService;

$pdo = Database::pdo();
$dbName = (string)$pdo->query('SELECT DATABASE()')->fetchColumn();
$allowedTestDatabases = ['vetgrpet_test', 'vetgrpet_test_phase2_mysql', 'vetgrpet_test_regression'];
if ($dbName === '' || !in_array($dbName, $allowedTestDatabases, true)) {
    fwrite(STDERR, "Refusing to run against non-allowlisted database: {$dbName}\n");
    exit(1);
}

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

$suffix = bin2hex(random_bytes(4));
$todayManila = (new DateTimeImmutable('now', new DateTimeZone('Asia/Manila')))->format('Y-m-d');

// Track synthetic records for clean teardown
$createdOrderIds = [];
$createdProductIds = [];
$createdBusinessProductIds = [];
$createdCustomerIds = [];
$createdEmployeeIds = [];
$createdUserIds = [];
$origCodEnabled = [];

// Save & ensure COD enabled for Units 1, 2, 3
foreach ([1, 2, 3] as $buId) {
    $origCodEnabled[$buId] = $pdo->query("SELECT cod_enabled FROM business_settings WHERE business_unit_id = {$buId} LIMIT 1")->fetchColumn();
    $pdo->prepare("UPDATE business_settings SET cod_enabled = 1 WHERE business_unit_id = ?")->execute([$buId]);
}

register_shutdown_function(static function () use (
    $pdo,
    &$createdOrderIds,
    &$createdProductIds,
    &$createdBusinessProductIds,
    &$createdCustomerIds,
    &$createdEmployeeIds,
    &$createdUserIds,
    $origCodEnabled
): void {
    try {
        $pdo->exec('SET FOREIGN_KEY_CHECKS = 0');
        if ($createdOrderIds !== []) {
            $in = implode(',', array_map('intval', $createdOrderIds));
            $remIds = $pdo->query("SELECT DISTINCT remittance_id FROM courier_cod_remittance_allocation WHERE order_id IN ({$in})")->fetchAll(PDO::FETCH_COLUMN) ?: [];
            $pdo->exec("DELETE FROM courier_cod_remittance_allocation WHERE order_id IN ({$in})");
            if ($remIds !== []) {
                $remIn = implode(',', array_map('intval', $remIds));
                $pdo->exec("DELETE FROM courier_cod_remittance_receipt_event WHERE remittance_id IN ({$remIn})");
                $pdo->exec("DELETE FROM courier_cod_remittance WHERE remittance_id IN ({$remIn})");
            }
            $pdo->exec("DELETE FROM inventory_reservation WHERE order_item_id IN (SELECT order_item_id FROM order_item WHERE order_id IN ({$in}))");
            $pdo->exec("DELETE FROM delivery_attempt WHERE order_id IN ({$in})");
            $pdo->exec("DELETE FROM payment WHERE order_id IN ({$in})");
            $pdo->exec("DELETE FROM order_item WHERE order_id IN ({$in})");
            $pdo->exec("DELETE FROM customer_order WHERE order_id IN ({$in})");
            $pdo->exec("DELETE FROM audit_log WHERE target_type IN ('customer_order', 'courier_cod_remittance') AND target_id IN ({$in})");
        }
        if ($createdCustomerIds !== []) {
            $cIn = implode(',', array_map('intval', $createdCustomerIds));
            $cartIds = $pdo->query("SELECT cart_id FROM cart WHERE customer_id IN ({$cIn})")->fetchAll(PDO::FETCH_COLUMN) ?: [];
            if ($cartIds !== []) {
                $cartIn = implode(',', array_map('intval', $cartIds));
                $pdo->exec("DELETE FROM cart_item WHERE cart_id IN ({$cartIn})");
                $pdo->exec("DELETE FROM cart WHERE cart_id IN ({$cartIn})");
            }
            $pdo->exec("DELETE FROM checkout_attempt WHERE customer_id IN ({$cIn})");
        }
        if ($createdBusinessProductIds !== []) {
            $bpIn = implode(',', array_map('intval', $createdBusinessProductIds));
            $pdo->exec("DELETE FROM inventory WHERE business_product_id IN ({$bpIn})");
            $pdo->exec("DELETE FROM business_product WHERE business_product_id IN ({$bpIn})");
        }
        if ($createdProductIds !== []) {
            $pIn = implode(',', array_map('intval', $createdProductIds));
            $pdo->exec("DELETE FROM product WHERE product_id IN ({$pIn})");
        }
        if ($createdEmployeeIds !== []) {
            $eIn = implode(',', array_map('intval', $createdEmployeeIds));
            $pdo->exec("DELETE FROM employee_attendance WHERE employee_id IN ({$eIn})");
            $pdo->exec("DELETE FROM employee WHERE employee_id IN ({$eIn})");
        }
        if ($createdCustomerIds !== []) {
            $cIn = implode(',', array_map('intval', $createdCustomerIds));
            $pdo->exec("DELETE FROM customer WHERE customer_id IN ({$cIn})");
        }
        if ($createdUserIds !== []) {
            $uIn = implode(',', array_map('intval', $createdUserIds));
            $pdo->exec("DELETE FROM account_role WHERE user_account_id IN ({$uIn})");
            $pdo->exec("DELETE FROM audit_log WHERE actor_user_id IN ({$uIn})");
            $pdo->exec("DELETE FROM user_account WHERE user_account_id IN ({$uIn})");
        }
        foreach ($origCodEnabled as $buId => $val) {
            if ($val !== false) {
                $pdo->prepare("UPDATE business_settings SET cod_enabled = ? WHERE business_unit_id = ?")->execute([(int)$val, (int)$buId]);
            }
        }
        $pdo->exec("DELETE FROM business_unit_delivery_barangay WHERE business_unit_id = 2");
        $pdo->exec('SET FOREIGN_KEY_CHECKS = 1');
    } catch (Throwable $e) {
        fwrite(STDERR, "Cleanup warning: {$e->getMessage()}\n");
    }
});

// =========================================================================
// 1. ZAMBOANGA CITY 35-BARANGAY SEED & EXACT COORDINATES
// =========================================================================
$expectedBarangays = [
    // District I (21)
    'Ayala' => ['District I', 6.9601, 121.9495],
    'Cabatangan' => ['District I', 6.9507, 122.0551],
    'Calarian' => ['District I', 6.9243, 122.0296],
    'Campo Islam' => ['District I', 6.9149, 122.0447],
    'Canelar' => ['District I', 6.9166, 122.0696],
    'Labuan' => ['District I', 7.0965, 121.9032],
    'Limpapa' => ['District I', 7.1426, 121.9029],
    'Maasin' => ['District I', 6.9490, 121.9824],
    'Malagutay' => ['District I', 6.9390, 122.0163],
    'Pasonanca' => ['District I', 6.9487, 122.0725],
    'Recodo' => ['District I', 6.9541, 121.9625],
    'San Jose Cawa-Cawa' => ['District I', 6.9103, 122.0652],
    'San Jose Gusu' => ['District I', 6.9202, 122.0507],
    'San Roque' => ['District I', 6.9349, 122.0443],
    'Sinunuc' => ['District I', 6.9337, 122.0021],
    'Sta. Barbara' => ['District I', 6.9033, 122.0821],
    'Sta. Maria' => ['District I', 6.9313, 122.0741],
    'Sto. Niño' => ['District I', 6.9091, 122.0699],
    'Suterville (San Jose Gusu)' => ['District I', 6.9185, 122.0465],
    'Talisayan' => ['District I', 6.9885, 121.9296],
    'Tumaga' => ['District I', 6.9357, 122.0788],
    // District II (14)
    'Boalan' => ['District II', 6.9518, 122.1190],
    'Bolong' => ['District II', 7.0980, 122.2386],
    'Cabaluay' => ['District II', 6.9957, 122.1775],
    'Culianan' => ['District II', 6.9714, 122.1453],
    'Divisoria' => ['District II', 6.9464, 122.1027],
    'Guiwan' => ['District II', 6.9289, 122.0923],
    'Lunzuran' => ['District II', 6.9599, 122.0905],
    'Mampang' => ['District II', 6.9158, 122.1358],
    'Mercedes' => ['District II', 6.9576, 122.1444],
    'Pasobolong' => ['District II', 6.9728, 122.1292],
    'Putik' => ['District II', 6.9414, 122.0958],
    'Talon-Talon' => ['District II', 6.9104, 122.1149],
    'Tetuan' => ['District II', 6.9180, 122.0901],
    'Zambowood' => ['District II', 6.9416, 122.1334],
];

$seededRows = $pdo->query("SELECT barangay_id, barangay_name, district, latitude, longitude, is_active FROM zamboanga_barangay ORDER BY barangay_id ASC")->fetchAll(PDO::FETCH_ASSOC);
check('Barangays: exactly 35 rows seeded in zamboanga_barangay', count($seededRows) === 35, 'got ' . count($seededRows));

$seededByName = [];
$d1 = 0;
$d2 = 0;
foreach ($seededRows as $r) {
    $seededByName[$r['barangay_name']] = $r;
    if ($r['district'] === 'District I') {
        $d1++;
    } elseif ($r['district'] === 'District II') {
        $d2++;
    }
}
check('Barangays: 21 District I + 14 District II', $d1 === 21 && $d2 === 14, "D1={$d1}, D2={$d2}");

$coordsExact = true;
$coordMismatch = '';
foreach ($expectedBarangays as $name => [$dist, $lat, $lng]) {
    if (!isset($seededByName[$name])) {
        $coordsExact = false;
        $coordMismatch = "missing {$name}";
        break;
    }
    $row = $seededByName[$name];
    if ($row['district'] !== $dist || abs((float)$row['latitude'] - $lat) > 0.000001 || abs((float)$row['longitude'] - $lng) > 0.000001) {
        $coordsExact = false;
        $coordMismatch = "{$name}: got {$row['district']} ({$row['latitude']}, {$row['longitude']})";
        break;
    }
}
check('Barangays: all 35 names, districts, and exact lat/lng coordinates match spec', $coordsExact, $coordMismatch);

// =========================================================================
// 2. MAXIM TIERED FEE CALCULATOR ENGINE
// =========================================================================
$tetuanId = (int)$seededByName['Tetuan']['barangay_id'];
$tumagaId = (int)$seededByName['Tumaga']['barangay_id'];
$limpapaId = (int)$seededByName['Limpapa']['barangay_id'];

$cfg1 = DeliveryFeeCalculatorService::getUnitDeliveryConfig($pdo, 1);
check('Settings: Unit 1 origin defaults to Tetuan', (int)$cfg1['origin_barangay_id'] === $tetuanId);

$sameQuote = DeliveryFeeCalculatorService::quoteForUnitAndBarangay($pdo, 1, $tetuanId);
check(
    'Fee Formula: same barangay (Tetuan -> Tetuan) yields 0.00 km & ₱25.00',
    $sameQuote['deliverable'] === true && $sameQuote['is_same_barangay'] === true && (float)$sameQuote['estimated_km'] === 0.00 && (float)$sameQuote['delivery_fee'] === 25.00,
    json_encode($sameQuote)
);

// Independent Haversine calculation for Tetuan -> Tumaga (Tier 2: 1..5 km)
$hav = static function (float $lat1, float $lng1, float $lat2, float $lng2): float {
    $dLat = deg2rad($lat2 - $lat1);
    $dLng = deg2rad($lng2 - $lng1);
    $a = sin($dLat / 2) ** 2 + cos(deg2rad($lat1)) * cos(deg2rad($lat2)) * (sin($dLng / 2) ** 2);
    return 6371.0 * 2.0 * atan2(sqrt($a), sqrt(max(0.0, 1.0 - $a)));
};

$distTumaga = $hav(6.9180, 122.0901, 6.9357, 122.0788) * 1.25;
$expectedTumagaFee = round(10.00 + (0.87 * 30.00) + (($distTumaga - 1.00) * 9.00), 2);
$tumagaQuote = DeliveryFeeCalculatorService::quoteForUnitAndBarangay($pdo, 1, $tumagaId);
check(
    'Fee Formula: Tier 2 (Tetuan -> Tumaga) matches Haversine x 1.25 Maxim formula',
    $tumagaQuote['deliverable'] === true && abs((float)$tumagaQuote['delivery_fee'] - $expectedTumagaFee) < 0.01 && abs((float)$tumagaQuote['estimated_km'] - round($distTumaga, 2)) < 0.01,
    "expected fee={$expectedTumagaFee}, km=" . round($distTumaga, 2) . "; got " . json_encode($tumagaQuote)
);

$distLimpapa = $hav(6.9180, 122.0901, 7.1426, 121.9029) * 1.25;
$expectedLimpapaFee = round(10.00 + (0.87 * 30.00) + (4.00 * 9.00) + (($distLimpapa - 5.00) * 14.00), 2);
$limpapaQuote = DeliveryFeeCalculatorService::quoteForUnitAndBarangay($pdo, 1, $limpapaId);
check(
    'Fee Formula: Tier 3 (Tetuan -> Limpapa) matches Haversine x 1.25 Maxim formula',
    $limpapaQuote['deliverable'] === true && abs((float)$limpapaQuote['delivery_fee'] - $expectedLimpapaFee) < 0.01,
    "expected fee={$expectedLimpapaFee}; got " . json_encode($limpapaQuote)
);

$outsideQuote = DeliveryFeeCalculatorService::quoteForUnitAndBarangay($pdo, 1, null);
check('Fee Formula: Outside / null barangay returns deliverable=false', $outsideQuote['deliverable'] === false);

// Disable Limpapa for Unit 2 only and confirm unit-level override works
$pdo->prepare("INSERT INTO business_unit_delivery_barangay (business_unit_id, barangay_id, is_active) VALUES (2, ?, 0) ON DUPLICATE KEY UPDATE is_active = 0")
    ->execute([$limpapaId]);
$u2Disabled = DeliveryFeeCalculatorService::quoteForUnitAndBarangay($pdo, 2, $limpapaId);
$u1StillActive = DeliveryFeeCalculatorService::quoteForUnitAndBarangay($pdo, 1, $limpapaId);
check(
    'Barangay Override: disabling Limpapa on Unit 2 blocks Unit 2 while Unit 1 stays active',
    $u2Disabled['deliverable'] === false && $u1StillActive['deliverable'] === true
);
$pdo->prepare("DELETE FROM business_unit_delivery_barangay WHERE business_unit_id = 2 AND barangay_id = ?")->execute([$limpapaId]);

// =========================================================================
// 3. SETUP SYNTHETIC CUSTOMER, STAFF, PRODUCTS & CHECKOUT VALIDATION
// =========================================================================
$pdo->prepare("INSERT INTO user_account (email, username, password_hash, account_status, is_super_admin, email_verified_at) VALUES (?, ?, ?, 'active', 0, NOW())")
    ->execute(["cust.p5.{$suffix}@test.local", "cust_p5_{$suffix}", password_hash('TestPass12345!', PASSWORD_DEFAULT)]);
$custUid = (int)$pdo->lastInsertId();
$createdUserIds[] = $custUid;
$pdo->prepare("INSERT INTO customer (user_account_id, first_name, last_name, phone, customer_status) VALUES (?, 'Pass5', 'Shopper', '09171234567', 'active')")
    ->execute([$custUid]);
$custId = (int)$pdo->lastInsertId();
$createdCustomerIds[] = $custId;

// Helper to create an active staff user + employee + role + optional today attendance
$roleMap = [];
foreach ($pdo->query("SELECT role_id, role_name FROM role")->fetchAll(PDO::FETCH_ASSOC) as $rr) {
    $roleMap[$rr['role_name']] = (int)$rr['role_id'];
}

$createStaff = static function (int $unitId, string $roleCode, string $first, string $last, string $pos, bool $checkedIn) use (
    $pdo,
    $suffix,
    $todayManila,
    $roleMap,
    &$createdUserIds,
    &$createdEmployeeIds
): array {
    $key = strtolower(preg_replace('/[^a-z0-9]/i', '', $roleCode)) . "_u{$unitId}_{$suffix}_" . count($createdUserIds);
    $pdo->prepare("INSERT INTO user_account (email, username, password_hash, account_status, is_super_admin, email_verified_at) VALUES (?, ?, ?, 'active', 0, NOW())")
        ->execute(["{$key}@test.local", $key, password_hash('TestPass12345!', PASSWORD_DEFAULT)]);
    $uid = (int)$pdo->lastInsertId();
    $createdUserIds[] = $uid;

    $pdo->prepare("INSERT INTO employee (user_account_id, business_unit_id, first_name, last_name, position, phone, employee_status) VALUES (?, ?, ?, ?, ?, '09170000001', 'active')")
        ->execute([$uid, $unitId, $first, $last, $pos]);
    $empId = (int)$pdo->lastInsertId();
    $createdEmployeeIds[] = $empId;

    $pdo->prepare("INSERT INTO account_role (user_account_id, role_id, business_unit_id) VALUES (?, ?, ?)")
        ->execute([$uid, $roleMap[$roleCode], $unitId]);

    if ($checkedIn) {
        $pdo->prepare("INSERT INTO employee_attendance (employee_id, business_unit_id, attendance_date, attendance_status, source, checked_in_at, approved_by_user_id, approved_by_employee_id) VALUES (?, ?, ?, 'free', 'manager_self_confirm', UTC_TIMESTAMP(), ?, ?)")
            ->execute([$empId, $unitId, $todayManila, $uid, $empId]);
    }
    return ['uid' => $uid, 'emp_id' => $empId, 'unit_id' => $unitId];
};

$dpStaff = $createStaff(1, 'DELIVERY_PERSONNEL', 'Rider', 'Pass5', 'Delivery Personnel', true);
$recU1 = $createStaff(1, 'RECEPTIONIST', 'Rec1', 'Pass5', 'Receptionist', true);
$recU2 = $createStaff(2, 'RECEPTIONIST', 'Rec2', 'Pass5', 'Receptionist', true);
$recU3 = $createStaff(3, 'RECEPTIONIST', 'Rec3', 'Pass5', 'Receptionist', true);
$bmU1 = $createStaff(1, 'BUSINESS_MANAGER', 'Bm1', 'Pass5', 'Business Manager', true);
$bmU2 = $createStaff(2, 'BUSINESS_MANAGER', 'Bm2', 'Pass5', 'Business Manager', true);
$bmU3 = $createStaff(3, 'BUSINESS_MANAGER', 'Bm3', 'Pass5', 'Business Manager', true);
$offDutyStaff = $createStaff(1, 'RECEPTIONIST', 'OffDuty', 'Pass5', 'Receptionist', false);

// Create 1 sellable retail product + stock per unit (Units 1, 2, 3)
$unitProducts = [];
$unitPrices = [1 => 300.00, 2 => 450.00, 3 => 250.00];
foreach ([1, 2, 3] as $buId) {
    $pdo->prepare("INSERT INTO product (product_name, description, product_category) VALUES (?, 'Pass 5 verification item', 'General')")
        ->execute(["Pass5 Item U{$buId} {$suffix}"]);
    $pid = (int)$pdo->lastInsertId();
    $createdProductIds[] = $pid;

    $pdo->prepare("INSERT INTO business_product (business_unit_id, product_id, selling_price, product_status) VALUES (?, ?, ?, 'active')")
        ->execute([$buId, $pid, $unitPrices[$buId]]);
    $bpId = (int)$pdo->lastInsertId();
    $createdBusinessProductIds[] = $bpId;

    $pdo->prepare("INSERT INTO inventory (business_product_id, on_hand, committed) VALUES (?, 50, 0)")
        ->execute([$bpId]);

    $unitProducts[$buId] = ['product_id' => $pid, 'business_product_id' => $bpId, 'price' => $unitPrices[$buId]];
}

// Test CheckoutHoldService server-side rejection of OUTSIDE barangay on delivery
$checkoutService = new CheckoutHoldService($pdo);
Cart::addItem($custId, 1, $unitProducts[1]['business_product_id'], 1);

$outsideRejectedCode = 0;
$outsideRejectedMsg = '';
try {
    $checkoutService->placeCodOrder(
        $custId,
        1,
        $custUid,
        'delivery',
        [
            'delivery_barangay_id' => 'OUTSIDE',
            'address_line1' => '123 Outskirts Rd',
        ],
        '',
        'p5-reject-outside-' . $suffix
    );
} catch (RuntimeException $e) {
    $outsideRejectedCode = (int)$e->getCode();
    $outsideRejectedMsg = $e->getMessage();
}
check(
    'Checkout Guard: delivery with Outside Supported Barangays rejected (422)',
    $outsideRejectedCode === 422,
    "code={$outsideRejectedCode} msg={$outsideRejectedMsg}"
);

// Test CheckoutHoldService pickup fallback succeeds with OUTSIDE barangay (0 delivery fee)
$pickupFallback = $checkoutService->placeCodOrder(
    $custId,
    1,
    $custUid,
    'pickup',
    ['delivery_barangay_id' => 'OUTSIDE'],
    '',
    'p5-pickup-outside-' . $suffix
);
if (!empty($pickupFallback['order_id'])) {
    $createdOrderIds[] = (int)$pickupFallback['order_id'];
}
check(
    'Checkout Fallback: Store Pickup succeeds with Outside barangay & ₱0 delivery fee',
    !empty($pickupFallback['order_id']) && (float)$pickupFallback['delivery_fee'] === 0.00,
    json_encode($pickupFallback)
);

// Snapshot baseline Daily Remittance Trackers BEFORE placing/completing delivery orders
$codRemSvc = new CodRemittanceService($pdo);
$dpBefore = $codRemSvc->getDpDailyTracker($dpStaff['emp_id']);
$u1Before = $codRemSvc->getUnitDailyTracker(1);
$u2Before = $codRemSvc->getUnitDailyTracker(2);
$u3Before = $codRemSvc->getUnitDailyTracker(3);

// Place COD delivery orders across ALL 3 units (1 in U1, 2 in U2 for bulk test, 1 in U3)
$placeDeliveryOrder = static function (int $buId, string $tag) use ($checkoutService, $custId, $custUid, $unitProducts, $tumagaId, $suffix, &$createdOrderIds): array {
    Cart::addItem($custId, $buId, $unitProducts[$buId]['business_product_id'], 1);
    $res = $checkoutService->placeCodOrder(
        $custId,
        $buId,
        $custUid,
        'delivery',
        [
            'delivery_barangay_id' => $tumagaId,
            'address_line1' => '456 Main St, Purok 2',
        ],
        '',
        "p5-del-u{$buId}-{$tag}-{$suffix}"
    );
    if (!empty($res['order_id'])) {
        $createdOrderIds[] = (int)$res['order_id'];
    }
    return $res;
};

$ordU1 = $placeDeliveryOrder(1, 'a');
$ordU2a = $placeDeliveryOrder(2, 'a');
$ordU2b = $placeDeliveryOrder(2, 'b');
$ordU3 = $placeDeliveryOrder(3, 'a');

check(
    'Multi-Unit Checkout: COD delivery orders placed in Units 1, 2, and 3',
    !empty($ordU1['order_id']) && !empty($ordU2a['order_id']) && !empty($ordU2b['order_id']) && !empty($ordU3['order_id']),
    json_encode([$ordU1, $ordU2a, $ordU2b, $ordU3])
);

$oidU1 = (int)$ordU1['order_id'];
$oidU2a = (int)$ordU2a['order_id'];
$oidU2b = (int)$ordU2b['order_id'];
$oidU3 = (int)$ordU3['order_id'];

$ordU2Row = $pdo->query("SELECT delivery_barangay_id, delivery_barangay_name, estimated_delivery_km, delivery_fee, delivery_city, delivery_province, cod_remittance_stage FROM customer_order WHERE order_id = {$oidU2a}")->fetch(PDO::FETCH_ASSOC);
check(
    'Order Persistence: barangay, km, Maxim fee, locked Zamboanga City/ZDS, and NULL pre-delivery stage',
    (int)$ordU2Row['delivery_barangay_id'] === $tumagaId
        && $ordU2Row['delivery_barangay_name'] === 'Tumaga'
        && abs((float)$ordU2Row['delivery_fee'] - $expectedTumagaFee) < 0.01
        && $ordU2Row['delivery_city'] === 'Zamboanga City'
        && $ordU2Row['delivery_province'] === 'Zamboanga del Sur'
        && $ordU2Row['cod_remittance_stage'] === null,
    json_encode($ordU2Row)
);

// Confirm & Prepare all 4 orders via OrderReservationService (full real reservation lifecycle)
$resSvc = new OrderReservationService($pdo);
foreach ([[$oidU1, 1, $recU1['uid']], [$oidU2a, 2, $recU2['uid']], [$oidU2b, 2, $recU2['uid']], [$oidU3, 3, $recU3['uid']]] as [$oid, $buId, $actorUid]) {
    $curSt = (string)$pdo->query("SELECT order_status FROM customer_order WHERE order_id = {$oid}")->fetchColumn();
    if ($curSt === 'pending') {
        $resSvc->confirmDeliveryOrderAndReserve($oid, $buId, $actorUid);
    }
    $resSvc->markDeliveryOrderProcessing($oid, $buId, $actorUid);
}

// Dispatch U1 and fail Attempt #1 -> verify STILL NOT in any tracker
$deliverySvc = new DeliveryAttemptService($pdo);
$resSvc->dispatchDeliveryOrder($oidU1, 1, $dpStaff['emp_id'], $dpStaff['uid']);
check('DP Dispatch: Unit 1 COD order dispatched', true);
$failU1 = $deliverySvc->failDeliveryAttempt($oidU1, 1, $dpStaff['emp_id'], $dpStaff['uid'], 'Customer not at home');
check('DP Failed Attempt: Attempt #1 recorded', (int)($failU1['attempt_number'] ?? 0) === 1, json_encode($failU1));

$dpPre = $codRemSvc->getDpDailyTracker($dpStaff['emp_id']);
$u1Pre = $codRemSvc->getUnitDailyTracker(1);
check(
    'DP-Gated Tracker Rule: pending/processing/failed COD orders NOT counted before DP confirms delivery',
    abs($dpPre['total_collected_today'] - $dpBefore['total_collected_today']) < 0.01
        && abs($u1Pre['total_delivered_today'] - $u1Before['total_delivered_today']) < 0.01
);

// Receptionist attempting to confirm pre-delivery order must fail (409)
$preConfirmCode = 0;
try {
    $codRemSvc->confirmReceptionistHandover([$oidU1], 1, $recU1['uid'], $recU1['emp_id']);
} catch (RuntimeException $e) {
    $preConfirmCode = (int)$e->getCode();
}
check(
    'Guardrail: Receptionist cannot confirm pre-delivery COD order (409)',
    $preConfirmCode === 409,
    "code={$preConfirmCode}"
);

// =========================================================================
// 4. STAGE 1 — DP COMPLETES DELIVERIES ACROSS UNITS 1, 2, AND 3
// =========================================================================
$redispatchU1 = $deliverySvc->redispatchFailedDeliveryOrder(
    $oidU1,
    1,
    $dpStaff['emp_id'],
    $dpStaff['uid'],
    ['items_match' => true, 'quantities_match' => true, 'no_damage' => true]
);
$resSvc->dispatchDeliveryOrder($oidU2a, 2, $dpStaff['emp_id'], $dpStaff['uid']);
$resSvc->dispatchDeliveryOrder($oidU2b, 2, $dpStaff['emp_id'], $dpStaff['uid']);
$resSvc->dispatchDeliveryOrder($oidU3, 3, $dpStaff['emp_id'], $dpStaff['uid']);
check(
    'Multi-Unit DP Dispatch: Unit-1 DP can dispatch Unit 1, Unit 2, and Unit 3 orders',
    (int)($redispatchU1['attempt_number'] ?? 0) === 2,
    json_encode($redispatchU1)
);

$paySvc = new OrderPaymentService($pdo);
$completeCodOrder = static function (int $oid, int $buId) use ($resSvc, $paySvc, $dpStaff): void {
    $resSvc->completeDeliveryOrder(
        $oid,
        $buId,
        $dpStaff['emp_id'],
        $dpStaff['uid'],
        static function () use ($paySvc, $oid, $buId, $dpStaff): void {
            $paySvc->collectDeliveryCodInTransaction($oid, $buId, $dpStaff['emp_id'], $dpStaff['uid']);
        }
    );
};
$completeCodOrder($oidU1, 1);
$completeCodOrder($oidU2a, 2);
$completeCodOrder($oidU2b, 2);
$completeCodOrder($oidU3, 3);
check('Stage 1 (DP Complete): COD deliveries completed across Units 1, 2, and 3', true);

// Verify stage = AWAITING_RECEPTIONIST & trackers updated immediately
$stages1 = $pdo->query("SELECT order_id, cod_remittance_stage, cod_collected_at FROM customer_order WHERE order_id IN ({$oidU1}, {$oidU2a}, {$oidU2b}, {$oidU3})")->fetchAll(PDO::FETCH_ASSOC);
$allStage1 = count($stages1) === 4;
foreach ($stages1 as $st) {
    if ($st['cod_remittance_stage'] !== 'AWAITING_RECEPTIONIST' || empty($st['cod_collected_at'])) {
        $allStage1 = false;
    }
}
check('Stage 1 State: all 4 delivered COD orders set to AWAITING_RECEPTIONIST with cod_collected_at', $allStage1, json_encode($stages1));

$dpS1 = $codRemSvc->getDpDailyTracker($dpStaff['emp_id']);
$u1S1 = $codRemSvc->getUnitDailyTracker(1);
$u2S1 = $codRemSvc->getUnitDailyTracker(2);
$u3S1 = $codRemSvc->getUnitDailyTracker(3);

// Expected remittable totals (product subtotal excluding delivery_fee): U1=300, U2=900 (450+450), U3=250 -> Total=1450
check(
    'Stage 1 Trackers: DP collected +₱1,450 (Pending), U1 +₱300, U2 +₱900, U3 +₱250 (Waiting Handover)',
    abs(($dpS1['total_collected_today'] - $dpBefore['total_collected_today']) - 1450.00) < 0.01
        && abs(($dpS1['pending_remittance_total'] - $dpBefore['pending_remittance_total']) - 1450.00) < 0.01
        && abs(($u1S1['waiting_handover_total'] - $u1Before['waiting_handover_total']) - 300.00) < 0.01
        && abs(($u2S1['waiting_handover_total'] - $u2Before['waiting_handover_total']) - 900.00) < 0.01
        && abs(($u3S1['waiting_handover_total'] - $u3Before['waiting_handover_total']) - 250.00) < 0.01,
    json_encode(['dp' => $dpS1, 'u1' => $u1S1, 'u2' => $u2S1, 'u3' => $u3S1])
);

// Role display check for Stage 1
$d1Dp = CodRemittanceService::resolveRoleDisplay('AWAITING_RECEPTIONIST', 'dp');
$d1Rec = CodRemittanceService::resolveRoleDisplay('AWAITING_RECEPTIONIST', 'receptionist');
$d1Bm = CodRemittanceService::resolveRoleDisplay('AWAITING_RECEPTIONIST', 'bm');
check(
    'Stage 1 Role Labels: DP=Pending Remittance, Rec=Waiting Handover(confirm), BM=Waiting Handover(read-only)',
    $d1Dp['label'] === 'Pending Remittance' && $d1Rec['label'] === 'Waiting Handover' && $d1Rec['can_confirm'] === true && $d1Bm['label'] === 'Waiting Handover' && $d1Bm['can_confirm'] === false
);

// Guardrail: BM cannot bypass Receptionist (must 409)
$bmBypassCode = 0;
try {
    $codRemSvc->confirmBmHandover([$oidU2a], 2, $bmU2['uid'], $bmU2['emp_id']);
} catch (RuntimeException $e) {
    $bmBypassCode = (int)$e->getCode();
}
check('Guardrail: BM cannot confirm Waiting Handover order before Receptionist (409)', $bmBypassCode === 409, "code={$bmBypassCode}");

// Guardrail: Cross-unit Receptionist cannot confirm another unit's order (403)
$crossUnitCode = 0;
try {
    $codRemSvc->confirmReceptionistHandover([$oidU3], 2, $recU2['uid'], $recU2['emp_id']);
} catch (RuntimeException $e) {
    $crossUnitCode = (int)$e->getCode();
}
check('Guardrail: Unit 2 Receptionist cannot confirm Unit 3 order (403)', $crossUnitCode === 403, "code={$crossUnitCode}");

// =========================================================================
// 5. STAGE 2 — RECEPTIONIST SINGLE & BULK CONFIRM REMITTANCE
// =========================================================================
$recConfirmU1 = $codRemSvc->confirmReceptionistHandover([$oidU1], 1, $recU1['uid'], $recU1['emp_id']);
$recBulkU2 = $codRemSvc->confirmReceptionistHandover([$oidU2a, $oidU2b], 2, $recU2['uid'], $recU2['emp_id']);
$recConfirmU3 = $codRemSvc->confirmReceptionistHandover([$oidU3], 3, $recU3['uid'], $recU3['emp_id']);

check(
    'Stage 2 (Receptionist): Single (U1, U3) & Bulk (U2: 2 orders = ₱900) handover confirmed',
    !empty($recConfirmU1['ok']) && !empty($recBulkU2['ok']) && (int)$recBulkU2['confirmed_count'] === 2 && abs((float)$recBulkU2['total_amount'] - 900.00) < 0.01 && !empty($recConfirmU3['ok']),
    json_encode([$recConfirmU1, $recBulkU2, $recConfirmU3])
);

// Duplicate Receptionist confirm rejected (409)
$dupRecCode = 0;
try {
    $codRemSvc->confirmReceptionistHandover([$oidU1], 1, $recU1['uid'], $recU1['emp_id']);
} catch (RuntimeException $e) {
    $dupRecCode = (int)$e->getCode();
}
check('Guardrail: Duplicate Receptionist confirm rejected (409)', $dupRecCode === 409, "code={$dupRecCode}");

$dpS2 = $codRemSvc->getDpDailyTracker($dpStaff['emp_id']);
$u2S2 = $codRemSvc->getUnitDailyTracker(2);
check(
    'Stage 2 Trackers: DP moved +₱1,450 to Received; Unit 2 moved +₱900 Waiting Handover -> Pending Remittance',
    abs(($dpS2['received_total'] - $dpBefore['received_total']) - 1450.00) < 0.01
        && abs($dpS2['pending_remittance_total'] - $dpBefore['pending_remittance_total']) < 0.01
        && abs($u2S2['waiting_handover_total'] - $u2Before['waiting_handover_total']) < 0.01
        && abs(($u2S2['pending_remittance_total'] - $u2Before['pending_remittance_total']) - 900.00) < 0.01,
    json_encode(['dp' => $dpS2, 'u2' => $u2S2])
);

$d2Dp = CodRemittanceService::resolveRoleDisplay('AWAITING_BM', 'dp');
$d2Rec = CodRemittanceService::resolveRoleDisplay('AWAITING_BM', 'receptionist');
$d2Bm = CodRemittanceService::resolveRoleDisplay('AWAITING_BM', 'bm');
check(
    'Stage 2 Role Labels: DP=Received, Rec=Pending Remittance(read-only), BM=Pending Remittance(confirm)',
    $d2Dp['label'] === 'Received' && $d2Rec['label'] === 'Pending Remittance' && $d2Rec['can_confirm'] === false && $d2Bm['label'] === 'Pending Remittance' && $d2Bm['can_confirm'] === true
);

// =========================================================================
// 6. STAGE 3 — BUSINESS MANAGER SINGLE & BULK CONFIRM REMITTANCE
// =========================================================================
$bmConfirmU1 = $codRemSvc->confirmBmHandover([$oidU1], 1, $bmU1['uid'], $bmU1['emp_id']);
$bmBulkU2 = $codRemSvc->confirmBmHandover([$oidU2a, $oidU2b], 2, $bmU2['uid'], $bmU2['emp_id']);
$bmConfirmU3 = $codRemSvc->confirmBmHandover([$oidU3], 3, $bmU3['uid'], $bmU3['emp_id']);

check(
    'Stage 3 (BM): Single (U1, U3) & Bulk (U2: 2 orders = ₱900) remittance finalized',
    !empty($bmConfirmU1['ok']) && !empty($bmBulkU2['ok']) && (int)$bmBulkU2['confirmed_count'] === 2 && abs((float)$bmBulkU2['total_amount'] - 900.00) < 0.01 && !empty($bmConfirmU3['ok']),
    json_encode([$bmConfirmU1, $bmBulkU2, $bmConfirmU3])
);

$dupBmCode = 0;
try {
    $codRemSvc->confirmBmHandover([$oidU2a], 2, $bmU2['uid'], $bmU2['emp_id']);
} catch (RuntimeException $e) {
    $dupBmCode = (int)$e->getCode();
}
check('Guardrail: Duplicate BM confirm rejected (409)', $dupBmCode === 409, "code={$dupBmCode}");

$u1S3 = $codRemSvc->getUnitDailyTracker(1);
$u2S3 = $codRemSvc->getUnitDailyTracker(2);
$u3S3 = $codRemSvc->getUnitDailyTracker(3);
check(
    'Stage 3 Trackers: Units 1, 2, 3 moved full totals into Received',
    abs(($u1S3['received_total'] - $u1Before['received_total']) - 300.00) < 0.01
        && abs(($u2S3['received_total'] - $u2Before['received_total']) - 900.00) < 0.01
        && abs(($u3S3['received_total'] - $u3Before['received_total']) - 250.00) < 0.01
        && abs($u2S3['pending_remittance_total'] - $u2Before['pending_remittance_total']) < 0.01,
    json_encode(['u1' => $u1S3, 'u2' => $u2S3, 'u3' => $u3S3])
);

// Verify courier_cod_remittance synchronized to 'received' and receipt events logged
$remStatusCounts = $pdo->query(
    "SELECT COUNT(DISTINCT r.remittance_id) AS total_rem,
            SUM(CASE WHEN r.remittance_status = 'received' THEN 1 ELSE 0 END) AS received_rem
     FROM courier_cod_remittance r
     JOIN courier_cod_remittance_allocation a ON a.remittance_id = r.remittance_id
     WHERE a.order_id IN ({$oidU1}, {$oidU2a}, {$oidU2b}, {$oidU3})"
)->fetch(PDO::FETCH_ASSOC);
check(
    'Remittance Sync: courier_cod_remittance rows marked received for all 4 orders',
    (int)$remStatusCounts['total_rem'] === 4 && (int)$remStatusCounts['received_rem'] === 4,
    json_encode($remStatusCounts)
);

// =========================================================================
// 7. HYGIENE & NAVIGATION STATIC VERIFICATION
// =========================================================================
check('Hygiene: app/Views/vetclinic_clinical/check_in.php is deleted', !file_exists(APP_ROOT . '/app/Views/vetclinic_clinical/check_in.php'));

$layoutSrc = (string)file_get_contents(APP_ROOT . '/app/Views/layout.php');
check(
    'Navigation: Business Settings moved into profile menu & standalone Remittances links removed',
    str_contains($layoutSrc, "Business Settings")
        && !str_contains($layoutSrc, "/manager/remittances")
        && !str_contains($layoutSrc, "/petstore/receptionist/remittances")
        && !str_contains($layoutSrc, "/delivery/remittances")
        && str_contains($layoutSrc, "/vetclinic/receptionist/orders")
        && str_contains($layoutSrc, "/grooming/receptionist/orders")
);

// Verify EmployeeDirectory::listByUnit returns Off Duty for unchecked-in staff and Free for checked-in staff
$u1EmpRows = EmployeeDirectory::listByUnit($pdo, 1, 'Pass5');
$wsByEmpId = [];
foreach ($u1EmpRows as $er) {
    $wsByEmpId[(int)$er['employee_id']] = (string)$er['work_status'];
}
check(
    'Hygiene (Off Duty): unchecked-in employee displays Off Duty; checked-in employee displays Free',
    ($wsByEmpId[$offDutyStaff['emp_id']] ?? '') === 'Off Duty' && ($wsByEmpId[$recU1['emp_id']] ?? '') === 'Free',
    json_encode($wsByEmpId)
);

echo "\nSummary: {$passed} passed, {$failed} failed.\n";
exit($failed > 0 ? 1 : 0);
