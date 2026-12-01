<?php
declare(strict_types=1);

namespace App\Models;

use App\Core\Database;
use App\Core\Session;
use App\Services\CheckoutHoldService;

final class Cart
{
    public const MAX_QTY = 99;

    /** One persistent cart per (customer, business unit). */
    public static function id(int $customerId, int $unitId): int
    {
        $db = Database::pdo();
        $db->prepare('INSERT IGNORE INTO cart (customer_id, business_unit_id) VALUES (?, ?)')->execute([$customerId, $unitId]);
        $s = $db->prepare('SELECT cart_id FROM cart WHERE customer_id=? AND business_unit_id=?');
        $s->execute([$customerId, $unitId]);
        return (int)$s->fetchColumn();
    }

    /** Add or increment a product quantity inside a customer's unit-scoped cart. */
    public static function addItem(int $customerId, int $unitId, int $bpId, int $qty): void
    {
        $cartId = self::id($customerId, $unitId);
        Database::pdo()->prepare(
            'INSERT INTO cart_item (cart_id, business_product_id, quantity) VALUES (?,?,?)
             ON DUPLICATE KEY UPDATE quantity = LEAST(' . self::MAX_QTY . ', quantity + VALUES(quantity))'
        )->execute([$cartId, $bpId, $qty]);
    }

    /** Stage a guest cart item in the session, isolated per business unit. */
    public static function addGuestItem(int $unitId, int $bpId, int $qty): void
    {
        $guestCarts = Session::get('guest_carts', []);
        if (!is_array($guestCarts)) {
            $guestCarts = [];
        }
        $unitCart = isset($guestCarts[$unitId]) && is_array($guestCarts[$unitId]) ? $guestCarts[$unitId] : [];
        $currentQty = (int)($unitCart[$bpId] ?? 0);
        $unitCart[$bpId] = min(self::MAX_QTY, max(1, $currentQty + $qty));
        $guestCarts[$unitId] = $unitCart;
        Session::set('guest_carts', $guestCarts);
    }

    /** Item counts per unit for unauthenticated guest sessions. */
    public static function guestCountsByUnit(): array
    {
        $guestCarts = Session::get('guest_carts', []);
        if (!is_array($guestCarts)) {
            return [];
        }
        $counts = [];
        foreach ($guestCarts as $unitId => $items) {
            if (!is_array($items)) {
                continue;
            }
            $sum = 0;
            foreach ($items as $qty) {
                $sum += max(0, (int)$qty);
            }
            if ($sum > 0) {
                $counts[(int)$unitId] = $sum;
            }
        }
        return $counts;
    }

    /** Merge any session-staged guest unit carts into the signed-in customer's DB carts. */
    public static function mergeGuestCarts(int $customerId): void
    {
        $guestCarts = Session::get('guest_carts', []);
        if (!is_array($guestCarts) || !$guestCarts) {
            Session::forget('guest_carts');
            return;
        }

        $check = Database::pdo()->prepare(
            "SELECT bp.business_product_id
             FROM business_product bp
             JOIN business_unit bu ON bu.business_unit_id = bp.business_unit_id
             WHERE bp.business_product_id = ?
               AND bp.business_unit_id = ?
               AND bp.product_status = 'active'
               AND bu.business_unit_status = 'active'"
        );

        foreach ($guestCarts as $unitId => $items) {
            $bu = (int)$unitId;
            if ($bu <= 0 || !is_array($items)) {
                continue;
            }
            foreach ($items as $bpIdRaw => $qtyRaw) {
                $bpId = (int)$bpIdRaw;
                $qty = min(self::MAX_QTY, max(0, (int)$qtyRaw));
                if ($bpId <= 0 || $qty <= 0) {
                    continue;
                }
                $check->execute([$bpId, $bu]);
                if ($check->fetchColumn()) {
                    self::addItem($customerId, $bu, $bpId, $qty);
                }
            }
        }

        Session::forget('guest_carts');
    }

    /** Cart lines with live price/availability from the database. */
    public static function items(int $cartId): array
    {
        $availSql = CheckoutHoldService::availableStockSql('i', 'bp');
        $s = Database::pdo()->prepare("SELECT ci.cart_item_id, ci.quantity, bp.business_product_id, bp.business_unit_id, bp.selling_price, bp.product_status,
                p.product_name, p.product_category, p.image_url, COALESCE(i.on_hand,0) AS on_hand, COALESCE(i.committed,0) AS committed, COALESCE(i.in_transit,0) AS in_transit,
                {$availSql} AS available
            FROM cart_item ci
            JOIN business_product bp ON bp.business_product_id = ci.business_product_id
            JOIN product p ON p.product_id = bp.product_id
            LEFT JOIN inventory i ON i.business_product_id = bp.business_product_id
            WHERE ci.cart_id=? ORDER BY ci.cart_item_id");
        $s->execute([$cartId]);
        return $s->fetchAll();
    }

    public static function total(array $items): float
    {
        $t = 0.0;
        foreach ($items as $i) {
            $t += (float)$i['selling_price'] * (int)$i['quantity'];
        }
        return round($t, 2);
    }

    /** item counts per unit for the nav/shop landing */
    public static function countsByUnit(int $customerId): array
    {
        $s = Database::pdo()->prepare('SELECT c.business_unit_id, COALESCE(SUM(ci.quantity),0) AS n FROM cart c LEFT JOIN cart_item ci ON ci.cart_id=c.cart_id WHERE c.customer_id=? GROUP BY c.business_unit_id');
        $s->execute([$customerId]);
        return array_column($s->fetchAll(), 'n', 'business_unit_id');
    }

    /** Business unit IDs explicitly saved to the customer's general cart in this session. */
    public static function generalSavedUnitIds(): array
    {
        $raw = Session::get('general_cart_saved_units', []);
        if (!is_array($raw)) {
            return [];
        }
        $ids = [];
        foreach ($raw as $val) {
            $id = (int)$val;
            if ($id > 0) {
                $ids[$id] = $id;
            }
        }
        return array_values($ids);
    }

    /** Business unit IDs that currently have unsaved additions from a unit products modal. */
    public static function unsavedModalUnitIds(): array
    {
        $raw = Session::get('unit_modal_unsaved_units', []);
        if (!is_array($raw)) {
            return [];
        }
        $ids = [];
        foreach ($raw as $val) {
            $id = (int)$val;
            if ($id > 0) {
                $ids[$id] = $id;
            }
        }
        return array_values($ids);
    }

    /** Explicitly save a business unit's cart into the general cart and clear its unsaved flag. */
    public static function markSavedToGeneral(int $unitId): void
    {
        if ($unitId <= 0) {
            return;
        }
        $saved = self::generalSavedUnitIds();
        if (!in_array($unitId, $saved, true)) {
            $saved[] = $unitId;
        }
        Session::set('general_cart_saved_units', array_values($saved));

        $unsaved = array_values(array_filter(
            self::unsavedModalUnitIds(),
            static fn(int $id): bool => $id !== $unitId
        ));
        Session::set('unit_modal_unsaved_units', $unsaved);
    }

    /** Mark a business unit's modal cart as having unsaved items awaiting Save to cart or Confirm. */
    public static function markUnitModalUnsaved(int $unitId): void
    {
        if ($unitId <= 0) {
            return;
        }
        $unsaved = self::unsavedModalUnitIds();
        if (!in_array($unitId, $unsaved, true)) {
            $unsaved[] = $unitId;
        }
        Session::set('unit_modal_unsaved_units', array_values($unsaved));
    }

    /** Remove a business unit from both saved general cart and unsaved modal trackers. */
    public static function unmarkUnit(int $unitId): void
    {
        if ($unitId <= 0) {
            return;
        }
        $saved = array_values(array_filter(
            self::generalSavedUnitIds(),
            static fn(int $id): bool => $id !== $unitId
        ));
        Session::set('general_cart_saved_units', $saved);

        $unsaved = array_values(array_filter(
            self::unsavedModalUnitIds(),
            static fn(int $id): bool => $id !== $unitId
        ));
        Session::set('unit_modal_unsaved_units', $unsaved);
    }

    /** Remove all items from a customer's unit-scoped cart and unmark it from general cart tracking. */
    public static function clearUnit(int $customerId, int $unitId): int
    {
        $stmt = Database::pdo()->prepare(
            'DELETE ci FROM cart_item ci
             JOIN cart c ON c.cart_id = ci.cart_id
             WHERE c.customer_id = ? AND c.business_unit_id = ?'
        );
        $stmt->execute([$customerId, $unitId]);
        $removed = $stmt->rowCount();
        self::unmarkUnit($unitId);
        return $removed;
    }

    /** Clear a guest's unit-scoped cart and unmark it. */
    public static function clearGuestUnit(int $unitId): void
    {
        $guestCarts = Session::get('guest_carts', []);
        if (is_array($guestCarts) && array_key_exists($unitId, $guestCarts)) {
            unset($guestCarts[$unitId]);
            Session::set('guest_carts', $guestCarts);
        }
        self::unmarkUnit($unitId);
    }

    /** Item counts per unit ONLY for stores explicitly saved to the general cart. */
    public static function savedGeneralCountsByUnit(?int $customerId): array
    {
        $savedIds = self::generalSavedUnitIds();
        if (!$savedIds) {
            return [];
        }
        $allCounts = ($customerId !== null && $customerId > 0)
            ? self::countsByUnit($customerId)
            : self::guestCountsByUnit();

        $result = [];
        $activeSavedIds = [];
        foreach ($savedIds as $unitId) {
            $cnt = max(0, (int)($allCounts[$unitId] ?? 0));
            if ($cnt > 0) {
                $result[$unitId] = $cnt;
                $activeSavedIds[] = $unitId;
            }
        }
        if (count($activeSavedIds) !== count($savedIds)) {
            Session::set('general_cart_saved_units', $activeSavedIds);
        }
        return $result;
    }

    /** Whether a business unit modal currently has items that require a close confirmation prompt. */
    public static function isUnitUnsaved(int $unitId, int $unitCount): bool
    {
        if ($unitCount <= 0) {
            return false;
        }
        if (in_array($unitId, self::unsavedModalUnitIds(), true)) {
            return true;
        }
        return !in_array($unitId, self::generalSavedUnitIds(), true);
    }
}

