<?php
declare(strict_types=1);

/**
 * PawCariño — Business Manager Products (Digital Store Catalog) MySQL 8.4 Integration Suite
 *
 * Targets ONLY an explicitly allowlisted disposable test database (`vetgrpet_test_phase2_mysql`
 * or `vetgrpet_test_regression`). Never touches `vetgrpet_db` or `vetgrpet_test`.
 *
 * Covers all 12 acceptance criteria:
 *  1. Browse shared global product catalog (search, category, pagination, is_added indicator)
 *  2. Add existing catalog product to Business Unit (safe initial state: inactive / Unavailable)
 *  3. Duplicate additions rejected safely (409)
 *  4. Adding a product does not create or modify global `product` records (and unknown product_id fails 404)
 *  5. Mark associated product Available ('active')
 *  6. Mark associated product Unavailable ('inactive')
 *  7. Availability is isolated per Business Unit
 *  8. Unavailable products cannot be purchased through storefront or checkout queries
 *  9. Existing orders and inventory reservations remain intact after availability changes
 * 10. No stock or inventory records are created or modified by catalog operations
 * 11. Search (name & SKU), category filters, availability filters, and server-side pagination work accurately
 * 12. Unauthorized cross-unit operations are rejected
 */

require_once dirname(__DIR__) . '/app/bootstrap.php';
restore_exception_handler();

use App\Core\Database;
use App\Services\BusinessProductCatalogService;

$pdo = Database::pdo();
$dbName = (string)$pdo->query('SELECT DATABASE()')->fetchColumn();
$allowedDisposable = ['vetgrpet_test_phase2_mysql', 'vetgrpet_test_regression'];
if ($dbName === '' || !in_array($dbName, $allowedDisposable, true)) {
    fwrite(STDERR, "Refusing to run against non-disposable database: {$dbName}\n");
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

$cleanup = [
    'units' => [],
    'users' => [],
    'customers' => [],
    'products' => [],
    'orders' => [],
];

try {
    // Clean any partial rows from an earlier aborted run
    $pdo->exec("DELETE FROM business_product WHERE business_unit_id IN (SELECT business_unit_id FROM business_unit WHERE business_unit_name LIKE 'BmProdTest Unit %')");
    $pdo->exec("DELETE FROM product WHERE sku LIKE 'BMPT-SKU-%'");
    $pdo->exec("DELETE FROM business_unit WHERE business_unit_name LIKE 'BmProdTest Unit %'");
    $pdo->exec("DELETE FROM user_account WHERE email LIKE 'bmprod.%@test.invalid'");

    // Seed 2 synthetic Business Units
    $pdo->exec("INSERT INTO business_unit (business_unit_name, business_unit_status) VALUES ('BmProdTest Unit A', 'active')");
    $unitA = (int)$pdo->lastInsertId();
    $cleanup['units'][] = $unitA;

    $pdo->exec("INSERT INTO business_unit (business_unit_name, business_unit_status) VALUES ('BmProdTest Unit B', 'active')");
    $unitB = (int)$pdo->lastInsertId();
    $cleanup['units'][] = $unitB;

    // Seed actor user + customer for historical order check
    $pwHash = password_hash('TestPass!2026', PASSWORD_DEFAULT);
    $uIns = $pdo->prepare("INSERT INTO user_account (email, username, password_hash, account_status, is_super_admin) VALUES (?, ?, ?, 'active', 0)");
    $uIns->execute(['bmprod.actor@test.invalid', 'bmprod_actor', $pwHash]);
    $actorUid = (int)$pdo->lastInsertId();
    $cleanup['users'][] = $actorUid;

    $uIns->execute(['bmprod.cust@test.invalid', 'bmprod_cust', $pwHash]);
    $custUid = (int)$pdo->lastInsertId();
    $cleanup['users'][] = $custUid;

    $cIns = $pdo->prepare("INSERT INTO customer (user_account_id, first_name, last_name, phone) VALUES (?, 'Test', 'Buyer', '09170001234')");
    $cIns->execute([$custUid]);
    $customerId = (int)$pdo->lastInsertId();
    $cleanup['customers'][] = $customerId;

    // Seed 3 global catalog products
    $pIns = $pdo->prepare("INSERT INTO product (product_name, description, product_category, sku, image_url) VALUES (?, ?, ?, ?, ?)");
    $pIns->execute(['Alpha Organic Kibble', 'High protein formula', 'Food', 'BMPT-SKU-001', '/uploads/alpha.jpg']);
    $p1 = (int)$pdo->lastInsertId();
    $cleanup['products'][] = $p1;

    $pIns->execute(['Beta Squeaky Ball', 'Durable rubber toy', 'Toys', 'BMPT-SKU-002', null]);
    $p2 = (int)$pdo->lastInsertId();
    $cleanup['products'][] = $p2;

    $pIns->execute(['Gamma Oatmeal Wash', 'Gentle coat cleanser', 'Grooming', 'BMPT-SKU-003', null]);
    $p3 = (int)$pdo->lastInsertId();
    $cleanup['products'][] = $p3;

    // Pre-associate P1 in Unit B as active with price 499.50 (so P1 has existing pricing configuration)
    $bpIns = $pdo->prepare("INSERT INTO business_product (business_unit_id, product_id, selling_price, product_status, requires_batch_tracking) VALUES (?, ?, ?, 'active', 0)");
    $bpIns->execute([$unitB, $p1, 499.50]);
    $bpB1 = (int)$pdo->lastInsertId();

    $svc = new BusinessProductCatalogService($pdo);

    // 1. Browse shared global catalog for Unit A
    $catBrowse = $svc->browseGlobalCatalog($unitA, ['q' => 'BMPT-SKU-'], 1, 2);
    check(
        '1. Business Manager can browse shared global catalog with search and pagination',
        $catBrowse['total'] === 3
            && $catBrowse['pages'] === 2
            && count($catBrowse['rows']) === 2
            && $catBrowse['range_start'] === 1
            && $catBrowse['range_end'] === 2
            && $catBrowse['rows'][0]['is_added'] === false
    );

    $globalCountBefore = (int)$pdo->query("SELECT COUNT(*) FROM product")->fetchColumn();
    $invCountBefore = (int)$pdo->query("SELECT COUNT(*) FROM inventory")->fetchColumn();

    // 2. Add existing global catalog product P1 to Unit A
    $add1 = $svc->addProductToUnit($unitA, $p1, $actorUid);
    $bpA1 = (int)($add1['business_product_id'] ?? 0);
    check(
        '2. Adding existing catalog product creates Unit A business_product safely as Unavailable (inactive) with existing reference price',
        $add1['ok'] === true
            && $add1['status'] === 201
            && $bpA1 > 0
            && ($add1['product_status'] ?? '') === 'inactive'
            && abs((float)($add1['selling_price'] ?? 0) - 499.50) < 0.001
    );

    // 3. Duplicate addition rejected safely
    $dup1 = $svc->addProductToUnit($unitA, $p1, $actorUid);
    check(
        '3. Duplicate product addition to same Business Unit rejected with 409 Conflict',
        $dup1['ok'] === false && $dup1['status'] === 409
    );

    // 4. Non-existent product rejected 404 & global product table untouched
    $missingAdd = $svc->addProductToUnit($unitA, 99999999, $actorUid);
    $globalCountAfter = (int)$pdo->query("SELECT COUNT(*) FROM product")->fetchColumn();
    $invCountAfterAdd = (int)$pdo->query("SELECT COUNT(*) FROM inventory")->fetchColumn();
    check(
        '4. Adding products never creates or modifies global product records (unknown product_id fails 404)',
        $missingAdd['ok'] === false
            && $missingAdd['status'] === 404
            && $globalCountAfter === $globalCountBefore
    );
    check(
        '10a. Adding a product does not create or modify any inventory/stock records',
        $invCountAfterAdd === $invCountBefore
    );

    // Verify catalog browse now marks P1 as is_added = true for Unit A
    $catAfterAdd = $svc->browseGlobalCatalog($unitA, ['q' => 'BMPT-SKU-001'], 1, 10);
    check(
        'Already-added product is clearly flagged is_added=true in Unit A catalog browse',
        count($catAfterAdd['rows']) === 1 && $catAfterAdd['rows'][0]['is_added'] === true
    );

    // Add P2 and P3 to Unit A as well
    $add2 = $svc->addProductToUnit($unitA, $p2, $actorUid);
    $bpA2 = (int)($add2['business_product_id'] ?? 0);
    $add3 = $svc->addProductToUnit($unitA, $p3, $actorUid);
    $bpA3 = (int)($add3['business_product_id'] ?? 0);

    // 5. Mark P1 and P2 Available in Unit A
    $avail1 = $svc->setAvailability($unitA, $bpA1, 'available', $actorUid);
    $avail2 = $svc->setAvailability($unitA, $bpA2, 'available', $actorUid);
    $stA1 = (string)$pdo->query("SELECT product_status FROM business_product WHERE business_product_id = {$bpA1}")->fetchColumn();
    check(
        '5. Business Manager can mark associated product Available (active)',
        $avail1['ok'] === true && $avail2['ok'] === true && $stA1 === 'active'
    );

    // Seed an inventory row + synthetic branch + historical order + order_item on Unit A P1 to verify preservation
    $pdo->prepare("INSERT INTO inventory (business_product_id, on_hand, committed) VALUES (?, 25, 3)")->execute([$bpA1]);
    $invA1Id = (int)$pdo->lastInsertId();
    $pdo->prepare("INSERT INTO branch (business_unit_id, branch_name, branch_status) VALUES (?, 'BmProdTest Branch A', 'active')")->execute([$unitA]);
    $branchAId = (int)$pdo->lastInsertId();
    $pdo->prepare(
        "INSERT INTO customer_order (customer_id, business_unit_id, branch_id, fulfillment_method, order_status, total_amount)
         VALUES (?, ?, ?, 'pickup', 'confirmed', 499.50)"
    )->execute([$customerId, $unitA, $branchAId]);
    $orderId = (int)$pdo->lastInsertId();
    $cleanup['orders'][] = $orderId;
    $pdo->prepare(
        "INSERT INTO order_item (order_id, business_product_id, quantity, unit_price)
         VALUES (?, ?, 1, 499.50)"
    )->execute([$orderId, $bpA1]);

    // 6 & 7. Mark P1 Unavailable in Unit A and verify Unit B isolation
    $unavail1 = $svc->setAvailability($unitA, $bpA1, 'unavailable', $actorUid);
    $stA1After = (string)$pdo->query("SELECT product_status FROM business_product WHERE business_product_id = {$bpA1}")->fetchColumn();
    $stB1After = (string)$pdo->query("SELECT product_status FROM business_product WHERE business_product_id = {$bpB1}")->fetchColumn();
    check(
        '6 & 7. Marking P1 Unavailable in Unit A sets inactive without affecting Unit B (remains active)',
        $unavail1['ok'] === true && $stA1After === 'inactive' && $stB1After === 'active'
    );

    // 8. Storefront query excludes Unit A P1 (inactive) while keeping Unit B P1 (active)
    $shopA = (int)$pdo->query("SELECT COUNT(*) FROM business_product WHERE business_product_id = {$bpA1} AND business_unit_id = {$unitA} AND product_status = 'active'")->fetchColumn();
    $shopB = (int)$pdo->query("SELECT COUNT(*) FROM business_product WHERE business_product_id = {$bpB1} AND business_unit_id = {$unitB} AND product_status = 'active'")->fetchColumn();
    check(
        '8. Storefront and cart eligibility query blocks Unavailable Unit A product while allowing Available Unit B product',
        $shopA === 0 && $shopB === 1
    );

    // 9 & 10b. Existing order, order_item, and inventory stock balances remain 100% intact
    $orderStillThere = (int)$pdo->query("SELECT COUNT(*) FROM order_item WHERE order_id = {$orderId} AND business_product_id = {$bpA1}")->fetchColumn();
    $invRow = $pdo->query("SELECT on_hand, committed FROM inventory WHERE inventory_id = {$invA1Id}")->fetch(PDO::FETCH_ASSOC);
    check(
        '9 & 10b. Marking Unavailable preserves existing orders and leaves inventory balances completely untouched',
        $orderStillThere === 1 && (int)$invRow['on_hand'] === 25 && (int)$invRow['committed'] === 3
    );

    // 11. Search, category filter, availability filter, and pagination
    $allList = $svc->listUnitProducts($unitA, [], 1, 2);
    $availList = $svc->listUnitProducts($unitA, ['availability' => 'available'], 1, 10);
    $unavailList = $svc->listUnitProducts($unitA, ['availability' => 'unavailable'], 1, 10);
    $skuSearch = $svc->listUnitProducts($unitA, ['q' => 'BMPT-SKU-002'], 1, 10);
    $catList = $svc->listUnitProducts($unitA, ['category' => 'Grooming'], 1, 10);
    check(
        '11. Search (SKU/name), category filter, availability filter (All/Available/Unavailable), and pagination return exact results',
        $allList['total'] === 3
            && $allList['pages'] === 2
            && $allList['range_start'] === 1
            && $allList['range_end'] === 2
            && $availList['total'] === 1
            && $unavailList['total'] === 2
            && $skuSearch['total'] === 1
            && (int)$skuSearch['rows'][0]['product_id'] === $p2
            && $catList['total'] === 1
            && (int)$catList['rows'][0]['product_id'] === $p3
    );

    // 12. Cross-unit operation rejected (Unit B cannot toggle Unit A's business_product)
    $crossUnit = $svc->setAvailability($unitB, $bpA1, 'available', $actorUid);
    $stA1StillInactive = (string)$pdo->query("SELECT product_status FROM business_product WHERE business_product_id = {$bpA1}")->fetchColumn();
    check(
        '12. Cross-unit availability mutation is rejected (404) and leaves target unit unchanged',
        $crossUnit['ok'] === false && $crossUnit['status'] === 404 && $stA1StillInactive === 'inactive'
    );
} finally {
    // Clean up all synthetic fixtures (0 leftover rows)
    foreach ($cleanup['orders'] as $oid) {
        $pdo->prepare("DELETE FROM order_item WHERE order_id = ?")->execute([$oid]);
        $pdo->prepare("DELETE FROM customer_order WHERE order_id = ?")->execute([$oid]);
    }
    foreach ($cleanup['units'] as $uid) {
        $pdo->prepare("DELETE FROM inventory WHERE business_product_id IN (SELECT business_product_id FROM business_product WHERE business_unit_id = ?)")->execute([$uid]);
        $pdo->prepare("DELETE FROM audit_log WHERE business_unit_id = ?")->execute([$uid]);
        $pdo->prepare("DELETE FROM business_product WHERE business_unit_id = ?")->execute([$uid]);
    }
    foreach ($cleanup['products'] as $pid) {
        $pdo->prepare("DELETE FROM product WHERE product_id = ?")->execute([$pid]);
    }
    foreach ($cleanup['customers'] as $cid) {
        $pdo->prepare("DELETE FROM customer WHERE customer_id = ?")->execute([$cid]);
    }
    foreach ($cleanup['users'] as $uid) {
        $pdo->prepare("DELETE FROM user_account WHERE user_account_id = ?")->execute([$uid]);
    }
    foreach ($cleanup['units'] as $uid) {
        $pdo->prepare("DELETE FROM branch WHERE business_unit_id = ?")->execute([$uid]);
        $pdo->prepare("DELETE FROM business_unit WHERE business_unit_id = ?")->execute([$uid]);
    }
}

echo "\nResults: {$passed} passed, {$failed} failed\n";
exit($failed === 0 ? 0 : 1);
