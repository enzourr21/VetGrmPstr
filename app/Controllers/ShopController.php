<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\Controller;
use App\Core\Session;
use App\Models\Cart;
use App\Models\Units;
use App\Services\CheckoutHoldService;
use App\Services\DeliveryFeeCalculatorService;
use App\Services\Payment\UnitPaymentConfigService;

final class ShopController extends Controller
{
    public static function productImageUrl(array $product): string
    {
        $raw = trim((string)($product['image_url'] ?? ''));
        if ($raw !== '') {
            return $raw;
        }
        $haystack = strtolower((string)($product['product_name'] ?? '') . ' ' . (string)($product['product_category'] ?? ''));
        if (str_contains($haystack, 'kibble') || str_contains($haystack, 'food') || str_contains($haystack, 'treat')) {
            return '/assets/images/products/dog-kibble.svg';
        }
        if (str_contains($haystack, 'shampoo') || str_contains($haystack, 'conditioner') || str_contains($haystack, 'spray')) {
            return '/assets/images/products/pet-shampoo.svg';
        }
        if (str_contains($haystack, 'brush') || str_contains($haystack, 'comb') || str_contains($haystack, 'shed')) {
            return '/assets/images/products/grooming-brush.svg';
        }
        if (str_contains($haystack, 'clipper') || str_contains($haystack, 'nail')) {
            return '/assets/images/products/nail-clippers.svg';
        }
        if (str_contains($haystack, 'toy') || str_contains($haystack, 'feather') || str_contains($haystack, 'wand')) {
            return '/assets/images/products/cat-toy.svg';
        }
        return '/assets/images/products/product-placeholder.svg';
    }

    public function index(): void
    {
        $cid = Session::get('customer_id');
        $counts = $cid ? Cart::countsByUnit((int)$cid) : Cart::guestCountsByUnit();
        $perPage = 12;

        $totalProducts = (int)$this->db->query(
            "SELECT COUNT(*)
             FROM business_product bp
             JOIN product p ON p.product_id = bp.product_id
             JOIN business_unit bu ON bu.business_unit_id = bp.business_unit_id
             WHERE bp.product_status='active' AND bu.business_unit_status='active'"
        )->fetchColumn();

        $totalPages = max(1, (int)ceil($totalProducts / $perPage));
        $rawPage = isset($_GET['page']) && ctype_digit((string)$_GET['page']) ? (int)$_GET['page'] : 1;
        $page = max(1, min($totalPages, $rawPage));
        $offset = ($page - 1) * $perPage;

        $availSql = CheckoutHoldService::availableStockSql('i', 'bp');
        $stmt = $this->db->prepare(
            "SELECT bp.business_product_id, bp.business_unit_id, bp.selling_price,
                    bu.business_unit_name, p.product_name, p.description, p.product_category, p.image_url,
                    {$availSql} AS available
             FROM business_product bp
             JOIN product p ON p.product_id = bp.product_id
             JOIN business_unit bu ON bu.business_unit_id = bp.business_unit_id
             LEFT JOIN inventory i ON i.business_product_id = bp.business_product_id
             WHERE bp.product_status='active' AND bu.business_unit_status='active'
             ORDER BY bu.business_unit_id, p.product_name
             LIMIT :limit OFFSET :offset"
        );
        $stmt->bindValue(':limit', $perPage, \PDO::PARAM_INT);
        $stmt->bindValue(':offset', $offset, \PDO::PARAM_INT);
        $stmt->execute();
        $allProducts = $stmt->fetchAll();

        $this->render('shop/index', [
            'title' => 'Products & Business Catalogs',
            'units' => Units::all(),
            'counts' => $counts,
            'allProducts' => $allProducts,
            'page' => $page,
            'totalPages' => $totalPages,
            'totalProducts' => $totalProducts,
            'perPage' => $perPage,
        ]);
    }

    public function catalog(int $bu): void
    {
        $cid = Session::get('customer_id');
        if (!$cid && Session::get('user_id')) {
            // Resolve customer profile if a signed-in employee/admin already has one
            $find = $this->db->prepare('SELECT customer_id FROM customer WHERE user_account_id = ? AND customer_status = "active"');
            $find->execute([(int)Session::get('user_id')]);
            $foundCid = (int)$find->fetchColumn();
            if ($foundCid > 0) {
                $cid = $foundCid;
            }
        }
        $unit = Units::find($bu) ?? $this->notFound();
        $availSql = CheckoutHoldService::availableStockSql('i', 'bp');
        $s = $this->db->prepare("SELECT bp.business_product_id, bp.business_unit_id, bp.selling_price,
                p.product_name, p.description, p.product_category, p.image_url,
                {$availSql} AS available
            FROM business_product bp JOIN product p ON p.product_id=bp.product_id
            LEFT JOIN inventory i ON i.business_product_id=bp.business_product_id
            WHERE bp.business_unit_id=? AND bp.product_status='active' ORDER BY p.product_name");
        $s->execute([$bu]);

        $cartItems = [];
        $cartTotal = 0.0;
        $cartCount = 0;
        if ($cid) {
            $cartItems = Cart::items(Cart::id((int)$cid, $bu));
            $cartTotal = Cart::total($cartItems);
            foreach ($cartItems as $ci) {
                $cartCount += max(0, (int)$ci['quantity']);
            }
        } else {
            $cartCount = (int)(Cart::guestCountsByUnit()[$bu] ?? 0);
        }

        $isUnitUnsaved = $cid ? Cart::isUnitUnsaved($bu, $cartCount) : false;
        $isUnitSaved = ($cartCount > 0 && !$isUnitUnsaved);

        $checkoutService = new CheckoutHoldService($this->db);
        $unitPayService = new UnitPaymentConfigService($this->db);
        $basePay = $checkoutService->getUnitPaymentSettings($bu);
        $unitCfg = $unitPayService->getForUnit($bu);
        $isPetStore = ($bu === Units::petStoreId());
        $paymentSettings = [
            'cod_enabled' => $isPetStore && !empty($unitCfg['cod_enabled']),
            'gcash_enabled' => !empty($unitCfg['gcash_enabled']),
            'maya_enabled' => !empty($unitCfg['maya_enabled']),
            'delivery_fee' => $basePay['delivery_fee'],
            'delivery_fee_configured' => $basePay['delivery_fee_configured'],
        ];
        $walletStatus = $unitPayService->getWalletVerificationStatus($bu, $cid ? (int)$cid : null);

        $deliveryConfig = DeliveryFeeCalculatorService::getUnitDeliveryConfig($this->db, $bu);
        $supportedBarangays = DeliveryFeeCalculatorService::listBarangaysForUnit($this->db, $bu, true);

        $addr = [];
        if ($cid) {
            $addrStmt = $this->db->prepare(
                'SELECT address_barangay_id, address_barangay_name, address_street, address_unit,
                        address_line1, address_line2, city, province, postal_code
                 FROM customer WHERE customer_id = ?'
            );
            $addrStmt->execute([(int)$cid]);
            $addr = $addrStmt->fetch() ?: [];
        }

        $this->render('shop/catalog', [
            'title' => $unit['business_unit_name'],
            'unit' => $unit,
            'products' => $s->fetchAll(),
            'cartItems' => $cartItems,
            'cartTotal' => $cartTotal,
            'cartCount' => $cartCount,
            'isUnitUnsaved' => $isUnitUnsaved,
            'isUnitSaved' => $isUnitSaved,
            'paymentSettings' => $paymentSettings,
            'walletStatus' => $walletStatus,
            'deliveryConfig' => $deliveryConfig,
            'supportedBarangays' => $supportedBarangays,
            'addr' => $addr,
            'checkoutToken' => bin2hex(random_bytes(16)),
        ]);
    }

    public function product(int $bu, int $id): void
    {
        $unit = Units::find($bu) ?? $this->notFound();
        $availSql = CheckoutHoldService::availableStockSql('i', 'bp');
        $s = $this->db->prepare("SELECT bp.business_product_id, bp.business_unit_id, bp.selling_price,
                p.product_name, p.description, p.product_category, p.image_url,
                {$availSql} AS available
            FROM business_product bp JOIN product p ON p.product_id=bp.product_id
            LEFT JOIN inventory i ON i.business_product_id=bp.business_product_id
            WHERE bp.business_product_id=? AND bp.business_unit_id=? AND bp.product_status='active'");
        $s->execute([$id, $bu]);
        $this->render('shop/product', [
            'title' => 'Product Details',
            'unit' => $unit,
            'p' => $s->fetch() ?: $this->notFound(),
        ]);
    }
}
