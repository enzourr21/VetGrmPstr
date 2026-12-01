<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\Controller;
use App\Core\CSRF;
use App\Core\Session;
use App\Models\Cart;
use App\Models\Units;
use App\Services\CheckoutHoldService;

final class CartController extends Controller
{
    private function cartRedirectTarget(int $bu): string
    {
        $ret = trim((string)$this->post('return_to', ''));
        if ($ret === '/cart' || $ret === "/shop/$bu") {
            return $ret;
        }
        return "/shop/$bu";
    }

    private function unitCartPayload(int $cid, int $bu): array
    {
        $items = Cart::items(Cart::id($cid, $bu));
        $formatted = [];
        foreach ($items as $it) {
            $qty = max(0, (int)$it['quantity']);
            $price = (float)$it['selling_price'];
            $formatted[] = [
                'cart_item_id' => (int)$it['cart_item_id'],
                'business_product_id' => (int)$it['business_product_id'],
                'product_name' => (string)$it['product_name'],
                'image_url' => ShopController::productImageUrl($it),
                'selling_price_formatted' => money($price),
                'quantity' => $qty,
                'subtotal_formatted' => money($price * $qty),
                'available' => (int)$it['available'],
                'active' => ($it['product_status'] === 'active'),
            ];
        }
        $total = Cart::total($items);
        return [
            'cart_items' => $formatted,
            'cart_total' => $total,
            'cart_total_formatted' => money($total),
        ];
    }

    public function index(): void
    {
        [, $cid] = $this->requireCustomer();
        $savedCounts = Cart::savedGeneralCountsByUnit((int)$cid);
        $units = Units::all();
        $storeCarts = [];
        $totalItems = 0;

        foreach ($units as $u) {
            $buId = (int)$u['business_unit_id'];
            if (empty($savedCounts[$buId])) {
                continue;
            }
            $items = Cart::items(Cart::id((int)$cid, $buId));
            if (!$items) {
                Cart::unmarkUnit($buId);
                continue;
            }
            $unitQty = 0;
            foreach ($items as $it) {
                $unitQty += max(0, (int)$it['quantity']);
            }
            $totalItems += $unitQty;
            $storeCarts[] = [
                'unit' => $u,
                'items' => $items,
                'total' => Cart::total($items),
                'item_count' => $unitQty,
            ];
        }

        $this->render('shop/cart_overview', [
            'title' => 'Your Cart',
            'storeCarts' => $storeCarts,
            'totalItems' => $totalItems,
            'storeCount' => count($storeCarts),
        ]);
    }

    private function wantsJson(): bool
    {
        $accept = $_SERVER['HTTP_ACCEPT'] ?? '';
        $xhr = $_SERVER['HTTP_X_REQUESTED_WITH'] ?? '';
        return str_contains($accept, 'application/json') || strtolower($xhr) === 'xmlhttprequest';
    }

    private function jsonResponse(array $payload, int $status = 200): never
    {
        $payload['csrf_token'] = CSRF::token();
        http_response_code($status);
        header('Content-Type: application/json; charset=UTF-8');
        echo json_encode($payload);
        exit;
    }

    private function qty(): int
    {
        $q = $this->post('quantity', '1');
        return (ctype_digit($q) && (int)$q >= 1 && (int)$q <= Cart::MAX_QTY) ? (int)$q : 0;
    }

    public function add(int $bu): void
    {
        $wantsJson = $this->wantsJson();
        if (!$wantsJson) {
            [, $cid] = $this->requireCustomer();
        } else {
            $cid = Session::get('user_id') ? $this->requireCustomer()[1] : null;
        }
        CSRF::check();
        $unit = Units::find($bu);
        if (!$unit) {
            if ($wantsJson) {
                $this->jsonResponse(['ok' => false, 'error' => 'Business unit not found.'], 404);
            }
            $this->notFound();
        }
        $bpId = (int)$this->post('business_product_id');
        $qty = $this->qty();
        if ($qty === 0) {
            $msg = 'Enter a quantity between 1 and ' . Cart::MAX_QTY . '.';
            if ($wantsJson) {
                $this->jsonResponse(['ok' => false, 'error' => $msg], 422);
            }
            Session::flash('error', $msg);
            $this->redirect("/shop/$bu");
        }
        // product must be active AND belong to this business unit
        $availSql = CheckoutHoldService::availableStockSql('i', 'bp');
        $s = $this->db->prepare("SELECT {$availSql} AS available
            FROM business_product bp LEFT JOIN inventory i ON i.business_product_id=bp.business_product_id
            WHERE bp.business_product_id=? AND bp.business_unit_id=? AND bp.product_status='active'");
        $s->execute([$bpId, $bu]);
        $row = $s->fetch();
        if (!$row) {
            $msg = 'That product is not available in this shop.';
            if ($wantsJson) {
                $this->jsonResponse(['ok' => false, 'error' => $msg], 422);
            }
            Session::flash('error', $msg);
            $this->redirect("/shop/$bu");
        }
        if ((int)$row['available'] < 1) {
            $msg = 'That product is currently out of stock.';
            if ($wantsJson) {
                $this->jsonResponse(['ok' => false, 'error' => $msg], 422);
            }
            Session::flash('error', $msg);
            $this->redirect("/shop/$bu");
        }
        $source = trim((string)$this->post('source', ''));
        $fromUnitCatalog = ($source === 'unit_page' || $source === 'unit_modal');

        if ($cid !== null) {
            Cart::addItem((int)$cid, $bu, $bpId, $qty);
            if ($fromUnitCatalog) {
                Cart::markUnitModalUnsaved($bu);
            } else {
                Cart::markSavedToGeneral($bu);
            }
            $counts = Cart::countsByUnit((int)$cid);
            $generalCounts = Cart::savedGeneralCountsByUnit((int)$cid);
        } else {
            Cart::addGuestItem($bu, $bpId, $qty);
            if ($fromUnitCatalog) {
                Cart::markUnitModalUnsaved($bu);
            } else {
                Cart::markSavedToGeneral($bu);
            }
            $counts = Cart::guestCountsByUnit();
            $generalCounts = Cart::savedGeneralCountsByUnit(null);
        }

        $generalTotal = 0;
        foreach ($generalCounts as $gc) {
            $generalTotal += max(0, (int)$gc);
        }

        if ($wantsJson) {
            $payload = [
                'ok' => true,
                'guest' => $cid === null,
                'business_unit_id' => $bu,
                'count' => (int)($counts[$bu] ?? 0),
                'counts' => $counts,
                'general_count' => $generalTotal,
                'general_counts' => $generalCounts,
                'unsaved_modal' => $fromUnitCatalog,
                'message' => 'Added to your ' . $unit['business_unit_name'] . ' cart.',
            ];
            if ($cid !== null) {
                $payload = array_merge($payload, $this->unitCartPayload((int)$cid, $bu));
            }
            $this->jsonResponse($payload);
        }
        Session::flash('success', 'Added to your cart. Items in a cart are not reserved.');
        $this->redirect("/shop/$bu");
    }

    public function save(int $bu): void
    {
        $wantsJson = $this->wantsJson();
        if ($wantsJson && !Session::get('user_id')) {
            $this->jsonResponse(['ok' => false, 'error' => 'Please sign in to save items to your cart.'], 401);
        }
        [, $cid] = $this->requireCustomer();
        CSRF::check();

        $unit = Units::find($bu);
        if (!$unit) {
            if ($wantsJson) {
                $this->jsonResponse(['ok' => false, 'error' => 'Business unit not found.'], 404);
            }
            $this->notFound();
        }

        $counts = Cart::countsByUnit((int)$cid);
        $unitCount = max(0, (int)($counts[$bu] ?? 0));
        if ($unitCount > 0) {
            Cart::markSavedToGeneral($bu);
        } else {
            Cart::unmarkUnit($bu);
        }

        $generalCounts = Cart::savedGeneralCountsByUnit((int)$cid);
        $generalTotal = 0;
        foreach ($generalCounts as $gc) {
            $generalTotal += max(0, (int)$gc);
        }

        $unitName = (string)$unit['business_unit_name'];
        $msg = $unitCount > 0
            ? ('Saved ' . $unitCount . ' item' . ($unitCount === 1 ? '' : 's') . ' from ' . $unitName . ' to your cart.')
            : ('No items to save from ' . $unitName . '.');

        if ($wantsJson) {
            if ($this->post('flash') === '1') {
                Session::flash('success', $msg);
            }
            $this->jsonResponse(array_merge([
                'ok' => true,
                'business_unit_id' => $bu,
                'count' => $unitCount,
                'counts' => $counts,
                'general_count' => $generalTotal,
                'general_counts' => $generalCounts,
                'saved' => $unitCount > 0,
                'message' => $msg,
            ], $this->unitCartPayload((int)$cid, $bu)));
        }
        Session::flash('success', $msg);
        $this->redirect($this->cartRedirectTarget($bu));
    }

    public function clear(int $bu): void
    {
        $wantsJson = $this->wantsJson();
        if ($wantsJson && !Session::get('user_id')) {
            $this->jsonResponse(['ok' => false, 'error' => 'Please sign in to update your cart.'], 401);
        }
        [, $cid] = $this->requireCustomer();
        CSRF::check();

        $unit = Units::find($bu);
        if (!$unit) {
            if ($wantsJson) {
                $this->jsonResponse(['ok' => false, 'error' => 'Business unit not found.'], 404);
            }
            $this->notFound();
        }

        Cart::clearUnit((int)$cid, $bu);
        $counts = Cart::countsByUnit((int)$cid);
        $generalCounts = Cart::savedGeneralCountsByUnit((int)$cid);
        $generalTotal = 0;
        foreach ($generalCounts as $gc) {
            $generalTotal += max(0, (int)$gc);
        }

        $msg = 'Removed all items from your ' . $unit['business_unit_name'] . ' cart.';
        if ($wantsJson) {
            if ($this->post('flash') === '1') {
                Session::flash('success', $msg);
            }
            $this->jsonResponse([
                'ok' => true,
                'business_unit_id' => $bu,
                'count' => 0,
                'counts' => $counts,
                'general_count' => $generalTotal,
                'general_counts' => $generalCounts,
                'cart_items' => [],
                'cart_total' => 0.0,
                'cart_total_formatted' => money(0),
                'cleared' => true,
                'message' => $msg,
            ]);
        }
        Session::flash('success', $msg);
        $this->redirect($this->cartRedirectTarget($bu));
    }

    public function update(int $bu): void
    {
        $wantsJson = $this->wantsJson();
        if ($wantsJson && !Session::get('user_id')) {
            $this->jsonResponse(['ok' => false, 'error' => 'Please sign in to update your cart.'], 401);
        }
        [, $cid] = $this->requireCustomer();
        CSRF::check();
        $redirectTo = $this->cartRedirectTarget($bu);
        $qty = $this->qty();
        if ($qty === 0) {
            $msg = 'Enter a quantity between 1 and ' . Cart::MAX_QTY . '. Use Remove to delete an item.';
            if ($wantsJson) {
                $this->jsonResponse(['ok' => false, 'error' => $msg], 422);
            }
            Session::flash('error', $msg);
            $this->redirect($redirectTo);
        }
        $cartItemId = (int)$this->post('cart_item_id');

        if ($wantsJson) {
            $availSql = CheckoutHoldService::availableStockSql('i', 'bp');
            $chk = $this->db->prepare(
                "SELECT {$availSql} AS available, bp.product_status
                 FROM cart_item ci
                 JOIN cart c ON c.cart_id = ci.cart_id
                 JOIN business_product bp ON bp.business_product_id = ci.business_product_id
                 LEFT JOIN inventory i ON i.business_product_id = bp.business_product_id
                 WHERE ci.cart_item_id = ? AND c.customer_id = ? AND c.business_unit_id = ?"
            );
            $chk->execute([$cartItemId, $cid, $bu]);
            $row = $chk->fetch();
            if (!$row) {
                $this->jsonResponse(['ok' => false, 'error' => 'Cart item not found.'], 404);
            }
            if ((string)$row['product_status'] !== 'active') {
                $this->jsonResponse(['ok' => false, 'error' => 'That product is no longer available.'], 422);
            }
            $avail = max(0, (int)$row['available']);
            if ($qty > $avail) {
                $this->jsonResponse(['ok' => false, 'error' => "Only {$avail} available in stock."], 422);
            }
        }

        $u = $this->db->prepare('UPDATE cart_item ci JOIN cart c ON c.cart_id=ci.cart_id SET ci.quantity=?
            WHERE ci.cart_item_id=? AND c.customer_id=? AND c.business_unit_id=?');
        $u->execute([$qty, $cartItemId, $cid, $bu]);

        if ($wantsJson) {
            $counts = Cart::countsByUnit((int)$cid);
            $generalCounts = Cart::savedGeneralCountsByUnit((int)$cid);
            $generalTotal = 0;
            foreach ($generalCounts as $gc) {
                $generalTotal += max(0, (int)$gc);
            }
            $this->jsonResponse(array_merge([
                'ok' => true,
                'business_unit_id' => $bu,
                'count' => (int)($counts[$bu] ?? 0),
                'counts' => $counts,
                'general_count' => $generalTotal,
                'general_counts' => $generalCounts,
                'message' => 'Cart updated.',
            ], $this->unitCartPayload((int)$cid, $bu)));
        }

        Session::flash('success', 'Cart updated.');
        $this->redirect($redirectTo);
    }

    public function remove(int $bu): void
    {
        $wantsJson = $this->wantsJson();
        if ($wantsJson && !Session::get('user_id')) {
            $this->jsonResponse(['ok' => false, 'error' => 'Please sign in to update your cart.'], 401);
        }
        [, $cid] = $this->requireCustomer();
        CSRF::check();
        $redirectTo = $this->cartRedirectTarget($bu);
        $d = $this->db->prepare('DELETE ci FROM cart_item ci JOIN cart c ON c.cart_id=ci.cart_id
            WHERE ci.cart_item_id=? AND c.customer_id=? AND c.business_unit_id=?');
        $d->execute([(int)$this->post('cart_item_id'), $cid, $bu]);

        $counts = Cart::countsByUnit((int)$cid);
        if ((int)($counts[$bu] ?? 0) <= 0) {
            Cart::unmarkUnit($bu);
        }

        if ($wantsJson) {
            $generalCounts = Cart::savedGeneralCountsByUnit((int)$cid);
            $generalTotal = 0;
            foreach ($generalCounts as $gc) {
                $generalTotal += max(0, (int)$gc);
            }
            $this->jsonResponse(array_merge([
                'ok' => true,
                'business_unit_id' => $bu,
                'count' => (int)($counts[$bu] ?? 0),
                'counts' => $counts,
                'general_count' => $generalTotal,
                'general_counts' => $generalCounts,
                'message' => 'Item removed.',
            ], $this->unitCartPayload((int)$cid, $bu)));
        }

        Session::flash('success', 'Item removed.');
        $this->redirect($redirectTo);
    }
}

