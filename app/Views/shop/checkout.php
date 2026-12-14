<?php
use App\Services\DeliveryFeeCalculatorService;

$codEnabled = !empty($paymentSettings['cod_enabled']);
$gcashEnabled = !empty($paymentSettings['gcash_enabled']);
$mayaEnabled = !empty($paymentSettings['maya_enabled']);
$onlineEnabled = $gcashEnabled || $mayaEnabled;
$enabledMethods = [];
if ($codEnabled) {
    $enabledMethods[] = 'cod';
}
if ($gcashEnabled) {
    $enabledMethods[] = 'gcash';
}
if ($mayaEnabled) {
    $enabledMethods[] = 'maya';
}
$selectedFulfillment = $old['fulfillment_method'] ?? 'pickup';
$defaultPayment = $enabledMethods[0] ?? '';
$selectedPayment = (string)($old['payment_method'] ?? $defaultPayment);
if (!in_array($selectedPayment, $enabledMethods, true)) {
    $selectedPayment = $defaultPayment;
}
$minThreshold = (int)($minStockThreshold ?? 3);
$holdMins = (int)($holdMinutes ?? 3);
$subtotalAmount = isset($amounts['subtotal_amount']) ? (float)$amounts['subtotal_amount'] : (float)($subtotal ?? $total ?? 0);

$deliveryConfig = is_array($deliveryConfig ?? null) ? $deliveryConfig : [];
$supportedBarangays = is_array($supportedBarangays ?? null) ? $supportedBarangays : [];
$barangaysByDistrict = ['District I' => [], 'District II' => []];
$barangayMap = [];
foreach ($supportedBarangays as $b) {
    $dist = (string)($b['district'] ?? 'District I');
    $barangaysByDistrict[$dist][] = $b;
    $barangayMap[(string)$b['barangay_id']] = $b;
}

$deliveryAvailableForUnit = !empty($deliveryConfig['configured']) && !empty($supportedBarangays);
$selectedBarangayVal = (string)($old['delivery_barangay_id'] ?? ($addr['delivery_barangay_id'] ?? ''));
$isOutsideSelected = ($selectedBarangayVal === DeliveryFeeCalculatorService::OUTSIDE_BARANGAY_VALUE);
$selectedBarangayObj = (!$isOutsideSelected && isset($barangayMap[$selectedBarangayVal])) ? $barangayMap[$selectedBarangayVal] : null;

if ($isOutsideSelected || !$deliveryAvailableForUnit) {
    $selectedFulfillment = 'pickup';
}

$deliveryFee = 0.0;
if ($selectedFulfillment === 'delivery') {
    $deliveryFee = $selectedBarangayObj !== null ? (float)$selectedBarangayObj['delivery_fee'] : null;
}
$finalTotal = ($deliveryFee !== null) ? round($subtotalAmount + $deliveryFee, 2) : null;
$noPaymentAvailable = count($enabledMethods) === 0;
$submitBlocked = $noPaymentAvailable || ($selectedFulfillment === 'delivery' && $selectedBarangayObj === null);
?>
<a class="breadcrumb-link" href="/shop/<?= (int)$unit['business_unit_id'] ?>"><span class="arrow-back" aria-hidden="true">&larr;</span> Back to <?= e($unit['business_unit_name']) ?></a>
<div class="page-header">
  <div>
    <h1>Checkout · <?= e($unit['business_unit_name']) ?></h1>
    <p class="muted">Review your items, choose branch pickup or Zamboanga City delivery, and select a payment method.</p>
  </div>
</div>

<?php foreach ($errors as $er): ?><div class="flash flash-error" role="alert"><?= e($er) ?></div><?php endforeach; ?>

<?php if (!empty($activeHold)): ?>
  <div class="flash flash-info" role="status">
    You have an active online checkout hold (#<?= (int)$activeHold['attempt_id'] ?>) expiring at
    <strong class="tabular"><?= e($activeHold['expires_at']) ?> UTC</strong>.
    <a href="/checkout/attempts/<?= (int)$activeHold['attempt_id'] ?>">View pending payment hold &rarr;</a>
  </div>
<?php endif; ?>

<table>
  <thead><tr><th>Product</th><th>Price</th><th>Qty</th><th>Available</th><th class="right">Subtotal</th></tr></thead>
  <tbody>
  <?php foreach ($items as $i):
    $avail = (int)$i['available'];
    $qty = (int)$i['quantity'];
    $eligible = $avail >= $minThreshold && $avail >= $qty;
  ?>
    <tr>
      <td>
        <strong><?= e($i['product_name']) ?></strong>
        <?php if ($avail < $minThreshold): ?>
          <br><span class="status warn">Requires at least <?= $minThreshold ?> in stock (<?= $avail ?> available)</span>
        <?php elseif ($avail < $qty): ?>
          <br><span class="status err">Only <?= $avail ?> available</span>
        <?php endif; ?>
      </td>
      <td class="tabular"><?= money($i['selling_price']) ?></td>
      <td class="tabular"><?= $qty ?></td>
      <td class="tabular"><span class="status <?= $eligible ? 'ok' : 'warn' ?>"><?= $avail ?></span></td>
      <td class="right price"><?= money((float)$i['selling_price'] * $qty) ?></td>
    </tr>
  <?php endforeach; ?>
  </tbody>
  <tfoot data-checkout-summary>
    <tr>
      <th colspan="4" class="right">Product subtotal</th>
      <th class="right tabular" data-checkout-subtotal><?= money($subtotalAmount) ?></th>
    </tr>
    <tr>
      <th colspan="4" class="right">
        Delivery fee
        <span class="caption muted" data-checkout-delivery-note>
          <?php if ($selectedFulfillment === 'pickup'): ?>
            (Pickup — no delivery fee)
          <?php elseif ($selectedBarangayObj !== null): ?>
            (<?= e($selectedBarangayObj['barangay_name']) ?> · ~<?= number_format((float)$selectedBarangayObj['estimated_km'], 2) ?> km from <?= e($deliveryConfig['origin_barangay_name'] ?? 'Tetuan') ?>)
          <?php else: ?>
            (Select a supported Zamboanga City barangay)
          <?php endif; ?>
        </span>
      </th>
      <th class="right tabular" data-checkout-delivery-fee><?= $deliveryFee !== null ? money($deliveryFee) : 'Select barangay' ?></th>
    </tr>
    <tr>
      <th colspan="4" class="right">Total (recalculated on the server when you submit)</th>
      <th class="right price" data-checkout-total><?= $finalTotal !== null ? money($finalTotal) : money($subtotalAmount) ?></th>
    </tr>
  </tfoot>
</table>

<p class="notice">
  Online purchases require at least <strong><?= $minThreshold ?> units</strong> in available stock before checkout is accepted.
  <?php if ($onlineEnabled): ?>
    <strong>Simulated Online Payment</strong> places a <strong><?= $holdMins ?>-minute temporary stock hold</strong> and opens a simulated confirmation page (simulation only — no real money will be transferred);
  <?php else: ?>
    <strong>Online Payment</strong> is currently disabled for this shop;
  <?php endif; ?>
  <strong>Cash on Delivery (COD)</strong> immediately confirms your order and reserves stock without a temporary hold.
  Delivery covers our <strong><?= count($supportedBarangays) ?> supported Zamboanga City barangays</strong> (origin: <strong><?= e($deliveryConfig['origin_barangay_name'] ?? 'Tetuan') ?></strong>).
</p>

<form method="post" action="/checkout/<?= (int)$unit['business_unit_id'] ?>" class="card" data-checkout-form
      data-subtotal-raw="<?= e(number_format($subtotalAmount, 2, '.', '')) ?>"
      data-subtotal-formatted="<?= e(money($subtotalAmount)) ?>"
      data-pickup-fee-formatted="<?= e(money(0.0)) ?>"
      data-pickup-total-formatted="<?= e(money($subtotalAmount)) ?>"
      data-origin-barangay="<?= e($deliveryConfig['origin_barangay_name'] ?? 'Tetuan') ?>"
      data-delivery-unit-enabled="<?= $deliveryAvailableForUnit ? '1' : '0' ?>"
      data-delivery-fee-configured="<?= $deliveryAvailableForUnit ? '1' : '0' ?>"
      data-no-payment-available="<?= $noPaymentAvailable ? '1' : '0' ?>">
  <?= \App\Core\CSRF::field() ?>
  <input type="hidden" name="checkout_token" value="<?= e($checkoutToken ?? '') ?>">

  <fieldset style="border:0;padding:0;margin:0 0 1.25rem 0;">
    <legend style="font-weight: 700; margin-bottom: 0.45rem;">Fulfillment Method</legend>
    <div class="form-grid-2">
      <label class="check" style="margin: 0;">
        <input type="radio" name="fulfillment_method" value="pickup" id="fulfillment-pickup-radio" <?= $selectedFulfillment === 'pickup' ? 'checked' : '' ?>>
        <span>
          <strong>Store Pickup</strong><br>
          <span class="caption">Collect your order directly at <?= e($unit['business_unit_name']) ?> (no delivery fee)</span>
        </span>
      </label>
      <label class="check" style="margin: 0;" id="fulfillment-delivery-label">
        <input type="radio" name="fulfillment_method" value="delivery" id="fulfillment-delivery-radio" <?= $selectedFulfillment === 'delivery' ? 'checked' : '' ?> <?= (!$deliveryAvailableForUnit || $isOutsideSelected) ? 'disabled' : '' ?>>
        <span>
          <strong>Delivery (Zamboanga City)</strong>
          <span class="meta-label" id="delivery-unavailable-pill" <?= ($deliveryAvailableForUnit && !$isOutsideSelected) ? 'hidden' : '' ?>>Pickup Only</span><br>
          <span class="caption" id="delivery-radio-caption">
            <?php if ($selectedBarangayObj !== null): ?>
              <?= e($selectedBarangayObj['barangay_name']) ?> (~<?= number_format((float)$selectedBarangayObj['estimated_km'], 2) ?> km) &middot; <?= money((float)$selectedBarangayObj['delivery_fee']) ?> fee
            <?php elseif ($deliveryAvailableForUnit): ?>
              Available within <?= count($supportedBarangays) ?> supported Zamboanga City barangays (select barangay below)
            <?php else: ?>
              Currently unavailable for this shop
            <?php endif; ?>
          </span>
        </span>
      </label>
    </div>
    <div id="outside-barangay-notice"
         class="flash flash-info"
         role="status"
         style="margin: 0.75rem 0 0 0;"
         <?= $isOutsideSelected ? '' : 'hidden' ?>>
      Delivery is only available within our 35 supported Zamboanga City barangays. Your order has been set to Store Pickup.
    </div>
  </fieldset>

  <fieldset style="border:0;padding:0;margin:0 0 1.25rem 0;">
    <legend style="font-weight: 700; margin-bottom: 0.45rem;">Payment Method</legend>
    <div class="form-grid-2">
      <?php if ($codEnabled): ?>
        <label class="check" style="margin: 0;">
          <input type="radio" name="payment_method" value="cod" <?= $selectedPayment === 'cod' ? 'checked' : '' ?>>
          <span>
            <strong>Cash on Delivery (COD)</strong><br>
            <span class="caption">Confirm order immediately and reserve stock; pay cash upon handover</span>
          </span>
        </label>
      <?php endif; ?>
      <?php if ($gcashEnabled): ?>
        <label class="check" style="margin: 0;">
          <input type="radio" name="payment_method" value="gcash" <?= $selectedPayment === 'gcash' ? 'checked' : '' ?>>
          <span>
            <strong>GCash (Simulated)</strong> <span class="meta-label">Simulated</span><br>
            <span class="caption">Hold stock for <?= $holdMins ?> minutes and complete simulated GCash payment (simulation only — no real money will be transferred)</span>
          </span>
        </label>
      <?php endif; ?>
      <?php if ($mayaEnabled): ?>
        <label class="check" style="margin: 0;">
          <input type="radio" name="payment_method" value="maya" <?= $selectedPayment === 'maya' ? 'checked' : '' ?>>
          <span>
            <strong>Maya (Simulated)</strong> <span class="meta-label">Simulated</span><br>
            <span class="caption">Hold stock for <?= $holdMins ?> minutes and complete simulated Maya payment (simulation only — no real money will be transferred)</span>
          </span>
        </label>
      <?php endif; ?>
    </div>
    <?php if (!$codEnabled): ?>
      <p class="caption muted" style="margin-top: 0.45rem;">Cash on Delivery is currently disabled for <?= e($unit['business_unit_name']) ?>.</p>
    <?php endif; ?>
    <?php if (!$onlineEnabled): ?>
      <p class="caption muted" style="margin-top: 0.45rem;">Online wallets (GCash / Maya) are currently disabled for <?= e($unit['business_unit_name']) ?>.</p>
    <?php endif; ?>
    <?php if ($noPaymentAvailable): ?>
      <p class="flash flash-error" role="alert" style="margin-top: 0.65rem;">No payment method is currently available for this shop. Please contact the store.</p>
    <?php endif; ?>
  </fieldset>

  <div class="delivery-fields-wrap" data-delivery-fields>
    <div class="row" style="justify-content: space-between; align-items: center; margin-bottom: 0.65rem; flex-wrap: wrap; gap: 0.5rem;">
      <strong style="font-size: 0.95rem;">Zamboanga City Delivery Coverage &amp; Address</strong>
      <span class="caption" data-delivery-hint>Select your Zamboanga City barangay to calculate the exact delivery fee</span>
    </div>

    <div class="form-grid-2" style="margin-bottom: 0.85rem;">
      <div class="field" style="margin: 0;">
        <div class="field-label-row">
          <label for="barangay_search_filter" style="margin:0">Search Barangay</label>
          <span class="label-optional">Quick Filter</span>
        </div>
        <input id="barangay_search_filter" type="search" placeholder="Type barangay name (e.g. Tetuan, Tumaga, Ayala)…" autocomplete="off">
      </div>
      <div class="field" style="margin: 0;">
        <div class="field-label-row">
          <label for="delivery_barangay_id" style="margin:0">Zamboanga City Barangay</label>
        </div>
        <select id="delivery_barangay_id" name="delivery_barangay_id" data-barangay-select>
          <option value="">-- Select Barangay --</option>
          <?php foreach (['District I', 'District II'] as $distName): ?>
            <?php if (!empty($barangaysByDistrict[$distName])): ?>
              <optgroup label="<?= e($distName) ?>">
                <?php foreach ($barangaysByDistrict[$distName] as $b): ?>
                  <option value="<?= (int)$b['barangay_id'] ?>"
                          data-district="<?= e($distName) ?>"
                          data-name="<?= e($b['barangay_name']) ?>"
                          data-km="<?= e(number_format((float)$b['estimated_km'], 2, '.', '')) ?>"
                          data-fee="<?= e(number_format((float)$b['delivery_fee'], 2, '.', '')) ?>"
                          data-same="<?= !empty($b['is_same_barangay']) ? '1' : '0' ?>"
                          <?= $selectedBarangayVal === (string)$b['barangay_id'] ? 'selected' : '' ?>>
                    <?= e($b['barangay_name']) ?> — <?= !empty($b['is_same_barangay']) ? 'Same Barangay' : ('~' . number_format((float)$b['estimated_km'], 2) . ' km') ?> (₱<?= number_format((float)$b['delivery_fee'], 2) ?>)
                  </option>
                <?php endforeach; ?>
              </optgroup>
            <?php endif; ?>
          <?php endforeach; ?>
          <option value="<?= e(DeliveryFeeCalculatorService::OUTSIDE_BARANGAY_VALUE) ?>"
                  data-outside="1"
                  <?= $isOutsideSelected ? 'selected' : '' ?>>
            Outside Supported Barangays (Other Zamboanga City Barangay)
          </option>
        </select>
      </div>
    </div>

    <div id="barangay-quote-banner"
         style="padding: 0.65rem 0.9rem; border-radius: 8px; background: var(--surface-subtle, #f8fafc); border: 1px solid var(--line, #e2e8f0); margin-bottom: 0.85rem; font-size: 0.88rem;"
         <?= $selectedBarangayObj !== null ? '' : 'hidden' ?>>
      <div style="display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 0.5rem;">
        <span>
          Delivery to <strong data-quote-brgy><?= e($selectedBarangayObj['barangay_name'] ?? '') ?></strong>
          (<span data-quote-km><?= $selectedBarangayObj !== null ? ('~' . number_format((float)$selectedBarangayObj['estimated_km'], 2) . ' km') : '' ?></span> from <?= e($deliveryConfig['origin_barangay_name'] ?? 'Tetuan') ?>)
        </span>
        <strong style="color: var(--brand, #0e8a75);" data-quote-fee>
          <?= $selectedBarangayObj !== null ? money((float)$selectedBarangayObj['delivery_fee']) : '' ?>
        </strong>
      </div>
    </div>

    <div class="form-grid-2">
      <div class="field">
        <div class="field-label-row"><label for="address_line1" style="margin:0">Street / House No. / Landmark</label></div>
        <input id="address_line1" name="address_line1" type="text" value="<?= e($addr['address_line1'] ?? '') ?>" placeholder="House #, Street, Subdivision / Landmark">
      </div>
      <div class="field">
        <div class="field-label-row"><label for="address_line2" style="margin:0">Address line 2</label><span class="label-optional">Optional</span></div>
        <input id="address_line2" name="address_line2" type="text" value="<?= e($addr['address_line2'] ?? '') ?>" placeholder="Unit, Floor, Building (optional)">
      </div>
    </div>

    <div class="form-grid-3" style="margin-top: 0.85rem;">
      <div class="field">
        <div class="field-label-row"><label for="city" style="margin:0">City</label><span class="label-optional">Locked</span></div>
        <input id="city" name="city" type="text" value="<?= e(DeliveryFeeCalculatorService::DEFAULT_CITY) ?>" readonly style="background: var(--surface-subtle, #f1f5f9); cursor: not-allowed;">
      </div>
      <div class="field">
        <div class="field-label-row"><label for="province" style="margin:0">Province</label><span class="label-optional">Locked</span></div>
        <input id="province" name="province" type="text" value="<?= e(DeliveryFeeCalculatorService::DEFAULT_PROVINCE) ?>" readonly style="background: var(--surface-subtle, #f1f5f9); cursor: not-allowed;">
      </div>
      <div class="field">
        <div class="field-label-row"><label for="postal_code" style="margin:0">Postal code</label></div>
        <input id="postal_code" name="postal_code" type="text" value="<?= e($addr['postal_code'] ?? '7000') ?>">
      </div>
    </div>
  </div>

  <div class="field" style="margin-top: 1rem;">
    <div class="field-label-row">
      <label for="notes" style="margin:0">Notes</label>
      <span class="label-optional">Optional</span>
    </div>
    <textarea id="notes" name="notes" rows="2" placeholder="Delivery landmarks, rider contact notes, or pickup timing..."><?= e($old['notes'] ?? '') ?></textarea>
  </div>

  <div class="form-actions">
    <button type="submit" class="btn primary" data-checkout-submit <?= $submitBlocked ? 'disabled' : '' ?>>Place order</button>
    <a class="btn ghost" href="/shop/<?= (int)$unit['business_unit_id'] ?>">Back to catalog</a>
  </div>
</form>
