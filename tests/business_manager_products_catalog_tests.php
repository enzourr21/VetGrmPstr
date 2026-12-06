<?php
declare(strict_types=1);

/**
 * PawCariño — Business Manager Products (Digital Store Catalog) DB-Free Regression Suite
 *
 * Verifies:
 *  - BusinessProductCatalogService availability normalization
 *  - Zero global `product` mutations and zero `inventory`/stock mutations in service & controller
 *  - Global product edit route (`updateProduct`) explicitly blocked with 403 Forbidden
 *  - Products view redesigned cleanly (renamed "Products", compact table, direct Mark Available /
 *    Mark Unavailable action, Add Product modal from shared catalog, search/category/availability
 *    filters, pagination, no stacked View/Edit/Deactivate buttons, no inventory tabs/stock fields)
 *  - Navigation renamed from "Products & Inventory" to "Products"
 *  - Storefront, Cart, and Checkout enforce `product_status = 'active'`
 */

require_once dirname(__DIR__) . '/app/bootstrap.php';
restore_exception_handler();

use App\Services\BusinessProductCatalogService;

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

// 1. Normalization checks
check(
    'normalizeAvailability() maps available/active -> active and unavailable/inactive -> inactive',
    BusinessProductCatalogService::normalizeAvailability('available') === 'active'
        && BusinessProductCatalogService::normalizeAvailability('Available') === 'active'
        && BusinessProductCatalogService::normalizeAvailability('active') === 'active'
        && BusinessProductCatalogService::normalizeAvailability('unavailable') === 'inactive'
        && BusinessProductCatalogService::normalizeAvailability('inactive') === 'inactive'
        && BusinessProductCatalogService::normalizeAvailability('all') === ''
        && BusinessProductCatalogService::normalizeAvailability('bogus') === ''
);

$root = dirname(__DIR__);

// 2. Service invariants: no global product writes, no inventory/stock reads or writes
$svcSrc = (string)file_get_contents($root . '/app/Services/BusinessProductCatalogService.php');
check(
    'BusinessProductCatalogService never inserts, updates, or deletes global `product` rows',
    !preg_match('/\b(INSERT\s+INTO|UPDATE|DELETE\s+FROM)\s+product\b/i', $svcSrc)
);
check(
    'BusinessProductCatalogService never reads or mutates `inventory` or `inventory_batch` tables',
    !preg_match('/\b(FROM|JOIN|INTO|UPDATE)\s+inventory(_batch|_movement|_reservation)?\b/i', $svcSrc)
);
check(
    'BusinessProductCatalogService initializes newly added business_product rows safely as inactive (Unavailable)',
    str_contains($svcSrc, "VALUES (?, ?, ?, 'inactive', 0)")
);

// 3. ManagerController invariants
$mcSrc = (string)file_get_contents($root . '/app/Controllers/ManagerController.php');
check(
    'ManagerController::products() works across any authorized Business Unit (not hardcoded to Pet Store)',
    !str_contains($mcSrc, 'Product catalog management is exclusively available to Pet Store.')
);
check(
    'ManagerController::updateProduct() blocks global product editing with 403 Forbidden',
    str_contains($mcSrc, 'Global product editing is not permitted for Business Managers.')
);
check(
    'ManagerController delegates product catalog operations to BusinessProductCatalogService',
    str_contains($mcSrc, 'BusinessProductCatalogService')
        && str_contains($mcSrc, 'function browseGlobalCatalog(')
        && str_contains($mcSrc, 'function toggleProductStatusUnit(')
);

// 4. Routes in public/index.php
$routesSrc = (string)file_get_contents($root . '/public/index.php');
check(
    'public/index.php registers global catalog browse and unit-scoped status routes',
    str_contains($routesSrc, "'/manager/products/catalog'")
        && str_contains($routesSrc, "'/manager/units/{id}/products/catalog'")
        && str_contains($routesSrc, "'/manager/units/{id}/products/{bp_id}/status'")
);

// 5. Products View redesign invariants
$viewSrc = (string)file_get_contents($root . '/app/Views/manager/products.php');
check(
    'manager/products.php is titled "Products" with zero "Products & Inventory" tabs or inventory links',
    str_contains($viewSrc, '<h1>Products</h1>')
        && !str_contains($viewSrc, 'Products &amp; Inventory')
        && !str_contains($viewSrc, '/manager/inventory')
        && !str_contains($viewSrc, 'Inventory &amp; Stock Control')
);
check(
    'manager/products.php removes stacked View/Edit/Deactivate buttons and global creation/edit forms',
    !str_contains($viewSrc, 'Create Product')
        && !str_contains($viewSrc, 'view-prod-')
        && !str_contains($viewSrc, 'edit-prod-')
        && !str_contains($viewSrc, 'name="product_image"')
);
check(
    'manager/products.php provides Add Product modal from shared catalog and direct Mark Available / Mark Unavailable actions',
    str_contains($viewSrc, '+ Add Product')
        && str_contains($viewSrc, 'Add Product from Shared Catalog')
        && str_contains($viewSrc, 'Already in Store')
        && str_contains($viewSrc, 'Mark Unavailable')
        && str_contains($viewSrc, 'Mark Available')
);
check(
    'manager/products.php includes search, category filter, availability filter, result range, and pagination',
    str_contains($viewSrc, 'name="q"')
        && str_contains($viewSrc, 'name="category"')
        && str_contains($viewSrc, 'name="availability"')
        && str_contains($viewSrc, 'pagination-centered')
        && str_contains($viewSrc, 'Showing ')
);

check(
    'manager/products.php omits SKU and Category table columns to prevent horizontal scroll while showing full details on row click',
    !str_contains($viewSrc, '<th>SKU</th>')
        && !str_contains($viewSrc, '<th>Category</th>')
        && str_contains($viewSrc, 'id="product-detail-modal"')
        && str_contains($viewSrc, 'bm-prod-row')
        && str_contains($viewSrc, 'availability-toggle-form')
);
check(
    'ManagerController::toggleProductStatus() supports non-reloading JSON responses with updated counts',
    str_contains($mcSrc, "\$payload['counts'] = \$summary['counts'];")
);

$appJsSrc = (string)file_get_contents($root . '/public/assets/js/app.js');
check(
    'public/assets/js/app.js provides universal no-reload pagination across all paginated views',
    str_contains($appJsSrc, 'Universal No-Reload Pagination Across All Views')
        && str_contains($appJsSrc, 'pawcarino:paginated')
        && str_contains($appJsSrc, 'history.pushState')
);

// 6. Topbar navigation renamed to "Products"
$layoutSrc = (string)file_get_contents($root . '/app/Views/layout.php');
check(
    'layout.php renames Business Manager nav item from "Products & Inventory" to "Products"',
    !str_contains($layoutSrc, 'Products &amp; Inventory')
        && str_contains($layoutSrc, '>Products</a>')
);

// 7. Storefront & Checkout enforcement checks
$shopSrc = (string)file_get_contents($root . '/app/Controllers/ShopController.php');
$cartSrc = (string)file_get_contents($root . '/app/Controllers/CartController.php');
$holdSrc = (string)file_get_contents($root . '/app/Services/CheckoutHoldService.php');
check(
    'ShopController, CartController, and CheckoutHoldService enforce bp.product_status = active',
    str_contains($shopSrc, "bp.product_status='active'")
        && str_contains($cartSrc, "bp.product_status='active'")
        && str_contains($holdSrc, "product_status'] !== 'active'")
);

echo "\nResults: {$passed} passed, {$failed} failed\n";
exit($failed === 0 ? 0 : 1);
