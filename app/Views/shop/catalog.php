<?php
$signedIn = (bool)\App\Core\Session::get('customer_id') || (bool)\App\Core\Session::get('user_id');
$buId = (int)$unit['business_unit_id'];
$unitName = (string)$unit['business_unit_name'];
$cartItems = $cartItems ?? [];
$cartTotal = (float)($cartTotal ?? 0.0);
$cartCount = (int)($cartCount ?? 0);
$isUnitUnsaved = !empty($isUnitUnsaved);
$paymentSettings = $paymentSettings ?? [
    'cod_enabled' => false,
    'gcash_enabled' => false,
    'maya_enabled' => false,
    'delivery_fee' => null,
    'delivery_fee_configured' => false,
];
$walletStatus = $walletStatus ?? [
    'gcash' => ['unit_registered' => false, 'customer_registered' => false, 'both_verified' => false],
    'maya' => ['unit_registered' => false, 'customer_registered' => false, 'both_verified' => false],
];
$addr = $addr ?? [];
$checkoutToken = (string)($checkoutToken ?? bin2hex(random_bytes(16)));

$codEnabled = !empty($paymentSettings['cod_enabled']);
$gcashEnabled = !empty($paymentSettings['gcash_enabled']);
$mayaEnabled = !empty($paymentSettings['maya_enabled']);
$gcashBothVerified = !empty($walletStatus['gcash']['both_verified']);
$mayaBothVerified = !empty($walletStatus['maya']['both_verified']);
$gcashAvailable = $gcashEnabled && $gcashBothVerified;
$mayaAvailable = $mayaEnabled && $mayaBothVerified;
$deliveryFeeConfigured = !empty($paymentSettings['delivery_fee_configured']) && $paymentSettings['delivery_fee'] !== null;
$deliveryFeeNum = $deliveryFeeConfigured ? (float)$paymentSettings['delivery_fee'] : 0.0;

$initialCartJson = [];
foreach ($cartItems as $ci) {
    $qty = max(0, (int)$ci['quantity']);
    $price = (float)$ci['selling_price'];
    $initialCartJson[] = [
        'cart_item_id' => (int)$ci['cart_item_id'],
        'business_product_id' => (int)$ci['business_product_id'],
        'product_name' => (string)$ci['product_name'],
        'image_url' => \App\Controllers\ShopController::productImageUrl($ci),
        'selling_price' => $price,
        'selling_price_formatted' => money($price),
        'quantity' => $qty,
        'subtotal_formatted' => money($price * $qty),
        'available' => (int)$ci['available'],
        'active' => ($ci['product_status'] === 'active'),
    ];
}
?>
<div
  class="unit-catalog-page"
  data-products-root
  data-signed-in="<?= $signedIn ? '1' : '0' ?>"
  data-unit-catalog-page="<?= $buId ?>"
  data-unit-name="<?= e($unitName) ?>"
  data-unit-count="<?= $cartCount ?>"
  data-unit-unsaved="<?= $isUnitUnsaved ? '1' : '0' ?>"
  data-delivery-fee-configured="<?= $deliveryFeeConfigured ? '1' : '0' ?>"
  data-delivery-fee="<?= $deliveryFeeConfigured ? e(number_format($deliveryFeeNum, 2, '.', '')) : '' ?>"
  data-checkout-token="<?= e($checkoutToken) ?>"
>
  <a class="breadcrumb-link" href="/products"><span class="arrow-back" aria-hidden="true">&larr;</span> Products &amp; Business Catalogs</a>
  <div class="page-header unit-catalog-header">
    <div>
      <h1><?= e($unitName) ?></h1>
    </div>
  </div>

  <?php if (!$products): ?>
    <div class="empty-subtle">No products are currently listed for <?= e($unitName) ?>.</div>
  <?php else: ?>
    <div class="grid">
    <?php foreach ($products as $p):
      $avail = (int)$p['available'];
      $in = $avail > 0;
      $bpId = (int)$p['business_product_id'];
      $imgUrl = \App\Controllers\ShopController::productImageUrl($p);
      $desc = trim((string)($p['description'] ?? ''));
    ?>
      <article class="card overview-card product-card"
               data-product-card
               data-bp-id="<?= $bpId ?>"
               data-unit-id="<?= $buId ?>"
               data-unit-name="<?= e($unitName) ?>"
               data-product-name="<?= e($p['product_name']) ?>"
               data-product-desc="<?= e($desc) ?>"
               data-product-price="<?= e(money($p['selling_price'])) ?>"
               data-product-image="<?= e($imgUrl) ?>"
               data-product-available="<?= $avail ?>"
               data-product-category="<?= e((string)($p['product_category'] ?? '')) ?>">
        <div class="product-card-media">
          <img src="<?= e($imgUrl) ?>" alt="<?= e($p['product_name']) ?>" loading="lazy">
        </div>
        <div class="product-card-body">
          <div class="product-card-meta">
            <span class="caption"><?= !empty($p['product_category']) ? e($p['product_category']) : e($unitName) ?></span>
            <?php if (!$in): ?>
              <span class="status err">Out of stock</span>
            <?php elseif ($avail <= 5): ?>
              <span class="status warn tabular">Only <?= $avail ?> left</span>
            <?php else: ?>
              <span class="status ok tabular">In stock</span>
            <?php endif; ?>
          </div>
          <h3 class="product-card-title">
            <a href="/shop/<?= $buId ?>/product/<?= $bpId ?>" data-product-open><?= e($p['product_name']) ?></a>
          </h3>
        </div>
        <div class="overview-card-footer product-card-footer">
          <span class="price tabular"><?= money($p['selling_price']) ?></span>
          <button type="button" class="btn btn-sm unit-add-cart-btn" data-product-open <?= $in ? '' : 'aria-label="View ' . e($p['product_name']) . ' (out of stock)"' ?>>
            <?php if ($in): ?>
              <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.1" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                <circle cx="9" cy="21" r="1"></circle>
                <circle cx="20" cy="21" r="1"></circle>
                <path d="M1 1h4l2.68 13.39a2 2 0 0 0 2 1.61h9.72a2 2 0 0 0 2-1.61L23 6H6"></path>
              </svg>
              <span>Add to cart</span>
            <?php else: ?>
              <span>Out of stock</span>
            <?php endif; ?>
          </button>
        </div>
      </article>
    <?php endforeach; ?>
    </div>
  <?php endif; ?>

  <div class="unit-checkout-dock" role="region" aria-label="Checkout" <?= $cartCount > 0 ? '' : 'hidden' ?>>
    <div class="unit-checkout-dock-inner">
      <div class="unit-checkout-dock-meta">
        <span class="unit-checkout-dock-count tabular" data-dock-count>
          <?= $cartCount > 0 ? ($cartCount . ' item' . ($cartCount === 1 ? '' : 's') . ' in cart') : 'No items in cart' ?>
        </span>
        <strong class="price tabular" data-dock-total <?= $cartCount > 0 ? '' : 'hidden' ?>><?= money($cartTotal) ?></strong>
      </div>
      <button
        type="button"
        class="btn unit-checkout-dock-btn"
        data-open-checkout-modal
        <?= $cartCount > 0 ? '' : 'disabled' ?>
      >
        Checkout
      </button>
    </div>
  </div>

  <script type="application/json" id="unit-cart-initial-data"><?= json_encode([
      'items' => $initialCartJson,
      'count' => $cartCount,
      'total' => $cartTotal,
      'total_formatted' => money($cartTotal),
  ], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?></script>

  <dialog class="modal modal-checkout-flow" id="unit-checkout-modal" aria-labelledby="co-modal-title">
    <div class="modal-head">
      <h3 id="co-modal-title" data-co-modal-title>Checkout &middot; <?= e($unitName) ?></h3>
      <button type="button" class="btn ghost btn-sm" data-modal-close aria-label="Close checkout">Close</button>
    </div>

    <div class="modal-body">
      <?= \App\Core\CSRF::field() ?>

      <!-- Step 1: Fulfillment Tabs + Cart Item List -->
      <div class="co-step" data-co-step="review">
        <div class="co-tabs" role="tablist" aria-label="Fulfillment method" data-co-active-tab="pickup">
          <button
            type="button"
            class="co-tab is-active"
            role="tab"
            aria-selected="true"
            data-co-tab="pickup"
          >
            Pick-up
          </button>
          <button
            type="button"
            class="co-tab"
            role="tab"
            aria-selected="false"
            data-co-tab="delivery"
          >
            Delivery
          </button>
        </div>

        <div class="flash flash-error" data-co-review-error role="alert" hidden></div>

        <div class="co-items-list" data-co-items-list></div>

        <?php
          $coDeliveryConfig = is_array($deliveryConfig ?? null) ? $deliveryConfig : [];
          $coSupportedBarangays = is_array($supportedBarangays ?? null) ? $supportedBarangays : [];
          $coByDistrict = ['District I' => [], 'District II' => []];
          $coBrgyMap = [];
          foreach ($coSupportedBarangays as $bItem) {
              $dLbl = (string)($bItem['district'] ?? 'District I');
              $coByDistrict[$dLbl][] = $bItem;
              $coBrgyMap[(string)$bItem['barangay_id']] = $bItem;
          }
          $coDeliveryUnitReady = $deliveryFeeConfigured && !empty($coSupportedBarangays);
          $prefillBarangayId = '';
          $prefillBarangayName = '';
          $prefillStreet = trim((string)($addr['address_street'] ?? ''));
          $prefillUnitNo = trim((string)($addr['address_unit'] ?? ''));

          if (!empty($addr['address_barangay_id']) && isset($coBrgyMap[(string)$addr['address_barangay_id']])) {
              $prefillBarangayId = (string)$addr['address_barangay_id'];
              $prefillBarangayName = (string)$coBrgyMap[$prefillBarangayId]['barangay_name'];
          } elseif (strcasecmp(trim((string)($addr['address_barangay_name'] ?? '')), 'Outside Supported Barangays') === 0) {
              $prefillBarangayId = \App\Services\DeliveryFeeCalculatorService::OUTSIDE_BARANGAY_VALUE;
              $prefillBarangayName = 'Outside Supported Barangays';
          }

          if ($prefillStreet === '') {
              $rawAddr1 = trim((string)($addr['address_line1'] ?? ''));
              $isZamboangaAddr = stripos((string)($addr['city'] ?? ''), 'zamboanga') !== false;
              if ($isZamboangaAddr && $rawAddr1 !== '') {
                  if (preg_match('/^(.*?),\s*(?:Brgy\.?|Barangay)\s+(.+)$/i', $rawAddr1, $m)) {
                      $prefillStreet = trim($m[1]);
                  } else {
                      $prefillStreet = $rawAddr1;
                  }
              }
          }
          if ($prefillUnitNo === '' && trim((string)($addr['address_line2'] ?? '')) !== '') {
              $prefillUnitNo = trim((string)$addr['address_line2']);
          }
        ?>
        <div
          class="co-delivery-panel<?= $coDeliveryUnitReady ? ' is-disabled' : '' ?>"
          data-co-delivery-panel
          data-co-delivery-ready="<?= $coDeliveryUnitReady ? '1' : '0' ?>"
          aria-disabled="<?= $coDeliveryUnitReady ? 'true' : 'false' ?>"
          <?= $coDeliveryUnitReady ? '' : 'hidden' ?>
        >
          <?php if (!$coDeliveryUnitReady): ?>
            <div class="flash flash-error" role="alert">
              Delivery is currently unavailable for <?= e($unitName) ?> because a delivery origin or active barangays are not configured.
            </div>
          <?php else: ?>
            <div class="flash flash-info" data-co-outside-notice role="status" style="margin-bottom: 0.75rem;" hidden>
              Delivery is only available within our 35 supported Zamboanga City barangays. Your order has been switched to Pick-up.
            </div>
            <div class="co-delivery-grid">
              <div class="field co-delivery-span-2">
                <label for="co-barangay">Barangay *</label>
                <div class="brgy-combo-wrap" data-brgy-combo data-co-barangay-combo>
                  <input type="hidden" value="<?= e($prefillBarangayId) ?>" data-brgy-hidden data-co-field="barangay_id">
                  <div class="brgy-combo-input-wrap">
                    <input
                      id="co-barangay"
                      type="text"
                      class="brgy-combo-input"
                      data-brgy-input
                      data-co-field="barangay"
                      value="<?= e($prefillBarangayName) ?>"
                      placeholder="Search Zamboanga City barangay (e.g. Tetuan, Tumaga, Ayala)…"
                      maxlength="100"
                      autocomplete="off"
                      role="combobox"
                      aria-autocomplete="list"
                      aria-expanded="false"
                      aria-controls="co-barangay-suggestions"
                      disabled
                    >
                    <svg class="brgy-combo-chevron" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><polyline points="6 9 12 15 18 9"></polyline></svg>
                  </div>
                  <div class="brgy-combo-dropdown" id="co-barangay-suggestions" role="listbox" aria-label="Zamboanga City barangays" data-brgy-dropdown>
                    <?php foreach (['District I', 'District II'] as $distLabel): ?>
                      <?php if (!empty($coByDistrict[$distLabel])): ?>
                        <div class="brgy-combo-group-label" data-brgy-group="<?= e($distLabel) ?>"><?= e($distLabel) ?></div>
                        <?php foreach ($coByDistrict[$distLabel] as $b): ?>
                          <div class="brgy-combo-option <?= $prefillBarangayId === (string)$b['barangay_id'] ? 'is-selected' : '' ?>"
                               role="option"
                               data-brgy-option
                               data-brgy-value="<?= (int)$b['barangay_id'] ?>"
                               data-brgy-name="<?= e($b['barangay_name']) ?>"
                               data-brgy-district="<?= e($distLabel) ?>"
                               data-brgy-km="<?= e(number_format((float)$b['estimated_km'], 2, '.', '')) ?>"
                               data-brgy-fee="<?= e(number_format((float)$b['delivery_fee'], 2, '.', '')) ?>"
                               data-brgy-same="<?= !empty($b['is_same_barangay']) ? '1' : '0' ?>">
                            <span><?= e($b['barangay_name']) ?></span>
                            <span class="caption muted tabular">₱<?= number_format((float)$b['delivery_fee'], 2) ?></span>
                          </div>
                        <?php endforeach; ?>
                      <?php endif; ?>
                    <?php endforeach; ?>
                    <div class="brgy-combo-option brgy-combo-option--outside <?= $prefillBarangayId === \App\Services\DeliveryFeeCalculatorService::OUTSIDE_BARANGAY_VALUE ? 'is-selected' : '' ?>"
                         role="option"
                         data-brgy-option
                         data-brgy-value="<?= e(\App\Services\DeliveryFeeCalculatorService::OUTSIDE_BARANGAY_VALUE) ?>"
                         data-brgy-name="Outside Supported Barangays"
                         data-outside="1">
                      <span>Outside Supported Barangays</span>
                    </div>
                    <div class="brgy-combo-empty" data-brgy-empty hidden>No matching barangay found.</div>
                  </div>
                </div>
              </div>
              <div class="field co-delivery-span-2">
                <label for="co-street">Drive / Street (Dr. / St.) *</label>
                <input id="co-street" type="text" data-co-field="street" value="<?= e($prefillStreet) ?>" placeholder="e.g. Don Alfaro St. or Santa Maria Dr." maxlength="255" disabled>
              </div>
              <div class="field co-delivery-span-2">
                <label for="co-unit-no">House No. / Apt No. / Room No. <span class="caption">(optional)</span></label>
                <input id="co-unit-no" type="text" data-co-field="unit_no" value="<?= e($prefillUnitNo) ?>" placeholder="e.g. House #12, Apt 3B, Room 204" maxlength="120" disabled>
              </div>
            </div>
          <?php endif; ?>
        </div>

        <div class="co-summary">
          <div class="co-summary-row">
            <span class="muted">Subtotal</span>
            <span class="tabular" data-co-subtotal><?= money($cartTotal) ?></span>
          </div>
          <div class="co-fee-collapse" data-co-fee-row aria-hidden="true">
            <div class="co-fee-collapse-inner">
              <div class="co-summary-row">
                <span class="muted">Delivery fee</span>
                <span class="tabular" data-co-fee><?= $deliveryFeeConfigured ? money($deliveryFeeNum) : 'Unavailable' ?></span>
              </div>
            </div>
          </div>
          <div class="co-summary-row co-summary-total">
            <strong>Total</strong>
            <strong class="price tabular" data-co-total><?= money($cartTotal) ?></strong>
          </div>
        </div>

        <div class="co-foot">
          <button type="button" class="btn co-primary-btn" data-co-next <?= $cartCount > 0 ? '' : 'disabled' ?>>
            Proceed to payment
          </button>
        </div>
      </div>

      <!-- Step 2: Payment Method & Confirm -->
      <div class="co-step" data-co-step="payment" hidden>
        <div class="co-pay-summary-bar">
          <span class="caption" data-co-pay-fulfillment-label>Pick-up</span>
          <strong class="price tabular" data-co-pay-total><?= money($cartTotal) ?></strong>
        </div>

        <p class="co-pay-prompt">Choose your payment method</p>

        <div class="co-pay-options" role="radiogroup" aria-label="Payment method">
          <?php if ($codEnabled): ?>
            <button
              type="button"
              class="co-pay-option"
              role="radio"
              aria-checked="false"
              data-co-pay-option="cod"
            >
              <span class="co-pay-option-main">
                <strong>Cash on Delivery / Pick-up</strong>
                <span class="caption">Pay in cash upon pick-up or delivery</span>
              </span>
              <span class="co-pay-radio-dot" aria-hidden="true"></span>
            </button>
          <?php endif; ?>

          <button
            type="button"
            class="co-pay-option <?= $gcashAvailable ? '' : 'is-disabled' ?>"
            role="radio"
            aria-checked="false"
            aria-disabled="<?= $gcashAvailable ? 'false' : 'true' ?>"
            data-co-pay-option="gcash"
            <?= $gcashAvailable ? '' : 'disabled' ?>
          >
            <span class="co-pay-option-main">
              <strong>GCash</strong>
              <?php if ($gcashAvailable): ?>
                <span class="caption">Online wallet payment link</span>
              <?php else: ?>
                <span class="co-pay-unregistered">No account registered</span>
              <?php endif; ?>
            </span>
            <span class="co-pay-radio-dot" aria-hidden="true"></span>
          </button>

          <button
            type="button"
            class="co-pay-option <?= $mayaAvailable ? '' : 'is-disabled' ?>"
            role="radio"
            aria-checked="false"
            aria-disabled="<?= $mayaAvailable ? 'false' : 'true' ?>"
            data-co-pay-option="maya"
            <?= $mayaAvailable ? '' : 'disabled' ?>
          >
            <span class="co-pay-option-main">
              <strong>Maya</strong>
              <?php if ($mayaAvailable): ?>
                <span class="caption">Online wallet payment link</span>
              <?php else: ?>
                <span class="co-pay-unregistered">No account registered</span>
              <?php endif; ?>
            </span>
            <span class="co-pay-radio-dot" aria-hidden="true"></span>
          </button>
        </div>

        <div class="flash flash-error" data-co-pay-error role="alert" hidden></div>

        <div class="co-foot co-foot-split">
          <button type="button" class="btn secondary" data-co-back>Back</button>
          <button type="button" class="btn co-primary-btn" data-co-confirm disabled>Confirm</button>
        </div>
      </div>
    </div>
  </dialog>

  <dialog class="modal modal-confirm-close" id="unit-leave-confirm" aria-labelledby="unit-leave-confirm-title">
    <div class="modal-head">
      <h3 id="unit-leave-confirm-title" data-unit-leave-title>Save your <?= e($unitName) ?> cart?</h3>
    </div>
    <div class="modal-body">
      <p class="muted unit-close-confirm-msg" data-unit-leave-message>
        Leaving this page will remove all items currently in your <?= e($unitName) ?> cart. Choose Save to cart to keep them in your general cart, or Confirm to remove them.
      </p>
      <div class="flash flash-error" data-unit-leave-error role="alert" hidden></div>
      <?= \App\Core\CSRF::field() ?>
      <div class="row unit-close-confirm-actions">
        <button type="button" class="btn danger" data-unit-leave-confirm>Confirm</button>
        <button type="button" class="btn" data-unit-leave-save>Save to cart</button>
      </div>
    </div>
  </dialog>

  <dialog class="modal" id="guest-checkout-signin-modal" aria-labelledby="guest-checkout-signin-title">
    <div class="modal-head">
      <h3 id="guest-checkout-signin-title" data-signin-modal-title>Sign in required</h3>
      <button type="button" class="btn ghost btn-sm" data-modal-close aria-label="Close">Close</button>
    </div>
    <div class="modal-body">
      <p class="muted" style="margin-bottom: 1.25rem;" data-signin-modal-message>
        Please sign in first to add items to your cart or proceed to checkout.
      </p>
      <div class="row" style="justify-content: flex-end; gap: 0.65rem;">
        <button type="button" class="btn secondary" data-modal-close data-continue-browsing>Continue Browsing</button>
        <a class="btn" href="/login" data-signin-proceed-link>Sign In</a>
      </div>
    </div>
  </dialog>

  <?php require APP_ROOT . '/app/Views/partials/product_detail_modal.php'; ?>
  <div class="cart-toast" data-products-toast role="status" aria-live="polite" hidden></div>
</div>
