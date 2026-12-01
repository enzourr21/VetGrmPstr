<?php
$storeCarts = $storeCarts ?? [];
$totalItems = (int)($totalItems ?? 0);
$storeCount = (int)($storeCount ?? count($storeCarts));
?>
<div class="general-cart-page">
  <div class="page-header general-cart-header">
    <div>
      <h1>Your Cart</h1>
      <?php if ($storeCarts): ?>
        <p class="muted tabular">
          <?= $totalItems ?> item<?= $totalItems === 1 ? '' : 's' ?> saved across <?= $storeCount ?> store<?= $storeCount === 1 ? '' : 's' ?> &middot; Checkout is completed separately per store.
        </p>
      <?php endif; ?>
    </div>
    <a class="btn secondary btn-sm" href="/products">Continue shopping</a>
  </div>

  <?php if (!$storeCarts): ?>
    <div class="card general-cart-empty">
      <div class="general-cart-empty-icon" aria-hidden="true">
        <svg width="28" height="28" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round">
          <circle cx="9" cy="21" r="1"></circle>
          <circle cx="20" cy="21" r="1"></circle>
          <path d="M1 1h4l2.68 13.39a2 2 0 0 0 2 1.61h9.72a2 2 0 0 0 2-1.61L23 6H6"></path>
        </svg>
      </div>
      <h3>Your cart is empty</h3>
      <p class="muted">Save items from a store catalog or add products from Products to view them here.</p>
      <a class="btn" href="/products">Browse products</a>
    </div>
  <?php else: ?>
    <div class="general-cart-stores">
      <?php foreach ($storeCarts as $group):
        $unit = $group['unit'];
        $buId = (int)$unit['business_unit_id'];
        $unitName = (string)$unit['business_unit_name'];
        $items = $group['items'];
        $unitTotal = (float)$group['total'];
        $unitQty = (int)$group['item_count'];
      ?>
        <section class="card general-cart-store" aria-labelledby="general-cart-store-<?= $buId ?>">
          <div class="general-cart-store-head">
            <div class="general-cart-store-title">
              <h2 id="general-cart-store-<?= $buId ?>"><?= e($unitName) ?></h2>
              <span class="caption tabular"><?= $unitQty ?> item<?= $unitQty === 1 ? '' : 's' ?></span>
            </div>
            <div class="row general-cart-store-actions">
              <a class="btn ghost btn-sm" href="/shop/<?= $buId ?>">Browse <?= e($unitName) ?></a>
              <form method="post" action="/cart/<?= $buId ?>/clear" class="inline">
                <?= \App\Core\CSRF::field() ?>
                <input type="hidden" name="return_to" value="/cart">
                <button class="btn ghost btn-sm" type="submit">Clear store</button>
              </form>
            </div>
          </div>

          <div class="table-wrap general-cart-table-wrap">
            <table class="general-cart-table">
              <thead>
                <tr>
                  <th>Product</th>
                  <th>Price</th>
                  <th>Quantity</th>
                  <th class="right">Subtotal</th>
                  <th class="right">Action</th>
                </tr>
              </thead>
              <tbody>
                <?php foreach ($items as $i):
                  $bpId = (int)$i['business_product_id'];
                  $imgUrl = \App\Controllers\ShopController::productImageUrl($i);
                  $lineSubtotal = (float)$i['selling_price'] * (int)$i['quantity'];
                ?>
                  <tr>
                    <td>
                      <div class="general-cart-item-cell">
                        <a class="general-cart-thumb" href="/shop/<?= $buId ?>/product/<?= $bpId ?>" tabindex="-1" aria-hidden="true">
                          <img src="<?= e($imgUrl) ?>" alt="" loading="lazy">
                        </a>
                        <div class="general-cart-item-info">
                          <a class="general-cart-item-name" href="/shop/<?= $buId ?>/product/<?= $bpId ?>">
                            <?= e($i['product_name']) ?>
                          </a>
                          <?php if ($i['product_status'] !== 'active'): ?>
                            <span class="status err">No longer available</span>
                          <?php elseif ((int)$i['available'] < (int)$i['quantity']): ?>
                            <span class="status warn tabular">Only <?= (int)$i['available'] ?> available</span>
                          <?php endif; ?>
                        </div>
                      </div>
                    </td>
                    <td class="tabular"><?= money($i['selling_price']) ?></td>
                    <td>
                      <form method="post" action="/cart/<?= $buId ?>/update" class="row general-cart-qty-form">
                        <?= \App\Core\CSRF::field() ?>
                        <input type="hidden" name="return_to" value="/cart">
                        <input type="hidden" name="cart_item_id" value="<?= (int)$i['cart_item_id'] ?>">
                        <input class="qty" type="number" name="quantity" value="<?= (int)$i['quantity'] ?>" min="1" max="99" aria-label="Quantity for <?= e($i['product_name']) ?>">
                        <button class="btn secondary btn-sm" type="submit">Update</button>
                      </form>
                    </td>
                    <td class="right price tabular"><?= money($lineSubtotal) ?></td>
                    <td class="right">
                      <form method="post" action="/cart/<?= $buId ?>/remove" class="inline">
                        <?= \App\Core\CSRF::field() ?>
                        <input type="hidden" name="return_to" value="/cart">
                        <input type="hidden" name="cart_item_id" value="<?= (int)$i['cart_item_id'] ?>">
                        <button class="btn danger btn-sm" type="submit">Remove</button>
                      </form>
                    </td>
                  </tr>
                <?php endforeach; ?>
              </tbody>
            </table>
          </div>

          <div class="general-cart-store-foot">
            <div class="general-cart-store-total">
              <span class="caption"><?= e($unitName) ?> subtotal</span>
              <strong class="price tabular"><?= money($unitTotal) ?></strong>
            </div>
            <a class="btn" href="/shop/<?= $buId ?>?checkout=review">Proceed to checkout</a>
          </div>
        </section>
      <?php endforeach; ?>
    </div>
  <?php endif; ?>
</div>
