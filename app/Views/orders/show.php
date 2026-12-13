<?php
$providerName = (string)($o['provider_name'] ?? '');
$isSimulatedPayment = str_starts_with($providerName, 'simulated_');
$payMethod = !empty($o['payment_method'])
    ? \App\Services\Payment\SimulatedOrderPaymentService::formatMethodLabel((string)$o['payment_method'], $providerName)
    : 'Pending';
$payStatusRaw = strtolower((string)($o['payment_status'] ?? 'pending'));
$payStatus = $payStatusRaw !== '' ? ucfirst($payStatusRaw) : 'Pending';
$payStatusClass = match ($payStatusRaw) {
    'completed' => 'ok',
    'refunded' => 'info',
    'failed' => 'err',
    default => 'warn',
};

$deliveryFee = (float)($o['delivery_fee'] ?? 0.0);
$subtotalAmount = isset($o['subtotal_amount']) && $o['subtotal_amount'] !== null
    ? (float)$o['subtotal_amount']
    : max(0.0, (float)$o['total_amount'] - $deliveryFee);

$orderStatus = strtolower((string)($o['order_status'] ?? 'pending'));
$fulfillment = strtolower((string)($o['fulfillment_method'] ?? 'pickup'));
$isDelivery = ($fulfillment === 'delivery');

$statusLabelMap = [
    'pending' => 'Pending confirmation',
    'confirmed' => 'Ready',
    'processing' => 'Preparing order',
    'ready_for_pickup' => 'Awaiting Customer',
    'out_for_delivery' => 'Out for delivery',
    'completed' => $isDelivery ? 'Delivered' : 'Picked up',
    'delivery_failed' => 'Delivery failed',
    'cancelled' => 'Cancelled',
];
$statusLabel = $statusLabelMap[$orderStatus] ?? str_replace('_', ' ', ucfirst($orderStatus));
$statusClass = match ($orderStatus) {
    'completed' => 'ok',
    'cancelled', 'delivery_failed' => 'err',
    default => 'warn',
};

$orderDateRaw = (string)($o['order_date'] ?? '');
$orderTs = $orderDateRaw !== '' ? strtotime($orderDateRaw) : false;
$orderDateFormatted = $orderTs !== false ? date('M j, Y · g:i A', $orderTs) : $orderDateRaw;

// Build 4-step order tracking milestones tailored to delivery vs pickup
$steps = $isDelivery
    ? [
        ['key' => 'confirmed', 'label' => 'Ready'],
        ['key' => 'processing', 'label' => 'Preparing'],
        ['key' => 'out_for_delivery', 'label' => 'Out for delivery'],
        ['key' => 'completed', 'label' => 'Delivered'],
    ]
    : [
        ['key' => 'confirmed', 'label' => 'Ready'],
        ['key' => 'processing', 'label' => 'Preparing'],
        ['key' => 'ready_for_pickup', 'label' => 'Awaiting Customer'],
        ['key' => 'completed', 'label' => 'Picked up'],
    ];

$activeStepIdx = match ($orderStatus) {
    'pending' => 0,
    'confirmed' => 0,
    'processing' => 1,
    'ready_for_pickup', 'out_for_delivery', 'delivery_failed' => 2,
    'completed' => 3,
    default => -1,
};

$statusSummary = match ($orderStatus) {
    'pending' => 'Your order has been received and is awaiting confirmation.',
    'confirmed' => $isDelivery
        ? 'Your order is confirmed and queued for preparation.'
        : 'Your order is confirmed and queued for store pickup preparation.',
    'processing' => 'Our team is packing and preparing your items.',
    'ready_for_pickup' => 'Your items are packed and ready to be picked up at ' . (string)$o['business_unit_name'] . '.',
    'out_for_delivery' => 'Your order is on its way to your delivery address.',
    'completed' => $isDelivery
        ? 'Your order has been delivered. Thank you for shopping with PawCariño!'
        : 'Your order has been picked up. Thank you for shopping with PawCariño!',
    'delivery_failed' => 'The latest delivery attempt could not be completed. Our team will follow up regarding redelivery or next steps.',
    'cancelled' => 'This order was cancelled and will not be fulfilled.',
    default => 'Track the latest status of your order below.',
};

$deliveryAddress = implode(', ', array_filter([
    $o['delivery_address_line1'] ?? '',
    $o['delivery_address_line2'] ?? '',
    $o['delivery_city'] ?? '',
    $o['delivery_province'] ?? '',
    $o['delivery_postal_code'] ?? '',
]));

$totalItemCount = 0;
foreach ($lines as $l) {
    $totalItemCount += max(0, (int)($l['quantity'] ?? 0));
}
$isModal = !empty($isModal);
?>
<div class="od-page<?= $isModal ? ' od-page-modal' : '' ?>">
  <?php if (!$isModal): ?>
    <a class="breadcrumb-link" href="/orders"><span class="arrow-back" aria-hidden="true">&larr;</span> Back to orders</a>

    <header class="page-header od-header">
      <div>
        <h1>Order #<?= (int)$o['order_id'] ?></h1>
        <p class="muted tabular od-header-meta">
          <?= e((string)$o['business_unit_name']) ?> &middot; Placed <?= e($orderDateFormatted) ?>
        </p>
      </div>
    </header>
  <?php else: ?>
    <p class="muted tabular od-modal-meta">
      <?= e((string)$o['business_unit_name']) ?> &middot; Placed <?= e($orderDateFormatted) ?>
    </p>
  <?php endif; ?>

  <!-- Section 1: Order Progress -->
  <section class="card od-progress-card" aria-labelledby="od-progress-heading">
    <div class="od-progress-head">
      <div class="od-progress-title-row">
        <h2 id="od-progress-heading" class="od-section-title">Order progress</h2>
        <span class="status <?= e($statusClass) ?> od-status-pill"><?= e($statusLabel) ?></span>
      </div>
      <p class="od-progress-summary muted"><?= e($statusSummary) ?></p>
    </div>

    <?php if ($orderStatus === 'cancelled'): ?>
      <?php $cxl = $o['cancellation_record'] ?? null; ?>
      <div class="od-alert od-alert-err" role="status">
        <div class="od-alert-icon" aria-hidden="true">
          <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="10"/><line x1="15" y1="9" x2="9" y2="15"/><line x1="9" y1="9" x2="15" y2="15"/></svg>
        </div>
        <div class="od-alert-body">
          <strong>Order cancelled</strong>
          <?php if ($cxl): ?>
            <p class="od-alert-detail">
              Reason: <?= e((string)$cxl['cancellation_reason']) ?>
              <?php if (!empty($cxl['cancelled_at'])): ?>
                <span class="tabular">&middot; <?= e((string)$cxl['cancelled_at']) ?> UTC</span>
              <?php endif; ?>
            </p>
          <?php endif; ?>
          <p class="od-alert-sub">This cancelled order is read-only. Place a new order if you would like to purchase these items again.</p>
        </div>
      </div>
    <?php else: ?>
      <ol class="od-stepper" aria-label="Order tracking steps">
        <?php foreach ($steps as $idx => $step):
          $isDone = ($orderStatus === 'completed') ? true : ($idx < $activeStepIdx);
          $isCurrent = ($orderStatus !== 'completed') && ($idx === $activeStepIdx);
          $isIssue = $isCurrent && ($orderStatus === 'delivery_failed');
          $stepStateClass = $isIssue ? 'is-issue' : ($isCurrent ? 'is-current' : ($isDone ? 'is-done' : 'is-upcoming'));
        ?>
          <li class="od-step <?= $stepStateClass ?>"<?= $isCurrent ? ' aria-current="step"' : '' ?>>
            <div class="od-step-track" aria-hidden="true">
              <span class="od-step-node">
                <?php if ($isDone): ?>
                  <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.75" stroke-linecap="round" stroke-linejoin="round"><polyline points="20 6 9 17 4 12"/></svg>
                <?php elseif ($isIssue): ?>
                  <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><line x1="12" y1="8" x2="12" y2="12"/><line x1="12" y1="16" x2="12.01" y2="16"/></svg>
                <?php elseif ($isCurrent): ?>
                  <span class="od-step-dot"></span>
                <?php endif; ?>
              </span>
              <?php if ($idx < count($steps) - 1): ?>
                <span class="od-step-connector<?= $idx < $activeStepIdx || $orderStatus === 'completed' ? ' is-filled' : '' ?>"></span>
              <?php endif; ?>
            </div>
            <div class="od-step-label">
              <?= e($step['label']) ?>
            </div>
          </li>
        <?php endforeach; ?>
      </ol>

      <?php if ($orderStatus === 'delivery_failed'): ?>
        <div class="od-alert od-alert-warn" role="status" style="margin-top: 1rem;">
          <div class="od-alert-icon" aria-hidden="true">
            <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M10.29 3.86L1.82 18a2 2 0 0 0 1.71 3h16.94a2 2 0 0 0 1.71-3L13.71 3.86a2 2 0 0 0-3.42 0z"/><line x1="12" y1="9" x2="12" y2="13"/><line x1="12" y1="17" x2="12.01" y2="17"/></svg>
          </div>
          <div class="od-alert-body">
            <strong>Delivery attempt unsuccessful</strong>
            <p class="od-alert-sub">Our delivery team could not complete drop-off. Please keep your contact details reachable for redelivery coordination.</p>
          </div>
        </div>
      <?php endif; ?>
    <?php endif; ?>
  </section>

  <!-- Section 2: Fulfillment & Payment Info -->
  <div class="od-info-grid">
    <section class="card od-info-card" aria-labelledby="od-fulfillment-heading">
      <div class="od-info-card-head">
        <span class="od-info-icon" aria-hidden="true">
          <?php if ($isDelivery): ?>
            <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round"><rect x="1" y="3" width="15" height="13"/><polygon points="16 8 20 8 23 11 23 16 16 16 16 8"/><circle cx="5.5" cy="18.5" r="2.5"/><circle cx="18.5" cy="18.5" r="2.5"/></svg>
          <?php else: ?>
            <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round"><path d="M3 9l9-7 9 7v11a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2z"/><polyline points="9 22 9 12 15 12 15 22"/></svg>
          <?php endif; ?>
        </span>
        <h2 id="od-fulfillment-heading" class="od-section-title"><?= $isDelivery ? 'Delivery details' : 'Pickup details' ?></h2>
      </div>

      <dl class="od-meta-list">
        <div class="od-meta-row">
          <dt>Method</dt>
          <dd><strong><?= $isDelivery ? 'Delivery' : 'Store pickup' ?></strong></dd>
        </div>
        <?php if ($isDelivery): ?>
          <div class="od-meta-row">
            <dt>Address</dt>
            <dd><?= $deliveryAddress !== '' ? e($deliveryAddress) : '<span class="muted">Not provided</span>' ?></dd>
          </div>
        <?php else: ?>
          <div class="od-meta-row">
            <dt>Pickup location</dt>
            <dd><?= e((string)$o['business_unit_name']) ?></dd>
          </div>
        <?php endif; ?>
        <?php if (!empty($o['notes'])): ?>
          <div class="od-meta-row">
            <dt>Notes</dt>
            <dd><?= e((string)$o['notes']) ?></dd>
          </div>
        <?php endif; ?>
      </dl>
    </section>

    <section class="card od-info-card" aria-labelledby="od-payment-heading">
      <div class="od-info-card-head">
        <span class="od-info-icon" aria-hidden="true">
          <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round"><rect x="1" y="4" width="22" height="16" rx="2" ry="2"/><line x1="1" y1="10" x2="23" y2="10"/></svg>
        </span>
        <h2 id="od-payment-heading" class="od-section-title">Payment</h2>
      </div>

      <dl class="od-meta-list">
        <div class="od-meta-row">
          <dt>Method</dt>
          <dd><strong><?= e($payMethod) ?></strong></dd>
        </div>
        <div class="od-meta-row">
          <dt>Status</dt>
          <dd><span class="status <?= e($payStatusClass) ?>"><?= e($payStatus) ?></span></dd>
        </div>
        <?php if (!empty($o['refund_request_status'])): ?>
          <?php $rfSt = (string)$o['refund_request_status']; ?>
          <div class="od-meta-row">
            <dt>Refund</dt>
            <dd>
              <span class="status <?= $rfSt === 'approved' ? 'ok' : ($rfSt === 'rejected' ? 'err' : 'warn') ?>"><?= e(ucfirst($rfSt)) ?></span>
              <?php if (!empty($o['refund_reference'])): ?>
                <span class="caption muted tabular" style="margin-left: 0.35rem;"><?= e((string)$o['refund_reference']) ?></span>
              <?php endif; ?>
            </dd>
          </div>
        <?php endif; ?>
      </dl>

      <?php if ($orderStatus !== 'cancelled'): ?>
        <?php if (($o['payment_method'] ?? '') === 'cod' && $payStatusRaw === 'pending'): ?>
          <p class="od-payment-note muted">
            Payment will be collected in cash upon <?= $isDelivery ? 'delivery' : 'pickup' ?>.
          </p>
        <?php elseif ($payStatusRaw === 'completed' && $isSimulatedPayment): ?>
          <p class="od-payment-note muted">
            Simulated online payment completed — no real money was transferred.
          </p>
        <?php endif; ?>
      <?php endif; ?>
    </section>
  </div>

  <!-- Section 3: Ordered Products & Order Total -->
  <section class="card od-items-card" aria-labelledby="od-items-heading">
    <div class="od-items-head">
      <h2 id="od-items-heading" class="od-section-title">Items ordered</h2>
      <span class="caption muted tabular"><?= $totalItemCount ?> <?= $totalItemCount === 1 ? 'item' : 'items' ?></span>
    </div>

    <ul class="od-item-list">
      <?php foreach ($lines as $l):
        $qty = max(0, (int)($l['quantity'] ?? 0));
        $unitPrice = (float)($l['unit_price'] ?? 0.0);
        $lineTotal = $unitPrice * $qty;
        $imgUrl = \App\Controllers\ShopController::productImageUrl($l);
        $category = trim((string)($l['product_category'] ?? ''));
      ?>
        <li class="od-item-row">
          <div class="od-item-thumb">
            <img src="<?= e($imgUrl) ?>" alt="<?= e((string)$l['product_name']) ?>" loading="lazy">
          </div>
          <div class="od-item-main">
            <div class="od-item-name">
              <?= e((string)$l['product_name']) ?>
              <?php if (isset($l['product_status']) && (string)$l['product_status'] !== 'active'): ?>
                <span class="caption muted">(Inactive)</span>
              <?php endif; ?>
            </div>
            <div class="od-item-sub caption muted tabular">
              <?php if ($category !== ''): ?>
                <span><?= e($category) ?></span>
                <span aria-hidden="true">&middot;</span>
              <?php endif; ?>
              <span><?= money($unitPrice) ?> &times; <?= $qty ?></span>
            </div>
          </div>
          <div class="od-item-subtotal price tabular"><?= money($lineTotal) ?></div>
        </li>
      <?php endforeach; ?>
    </ul>

    <div class="od-totals">
      <div class="od-total-row">
        <span class="muted">Product subtotal</span>
        <span class="tabular"><?= money($subtotalAmount) ?></span>
      </div>
      <div class="od-total-row">
        <span class="muted">Delivery fee<?= !$isDelivery ? ' (Pickup)' : '' ?></span>
        <span class="tabular"><?= $deliveryFee > 0 ? money($deliveryFee) : ($isDelivery ? money(0.0) : 'Free') ?></span>
      </div>
      <div class="od-total-row od-total-grand">
        <strong>Total</strong>
        <strong class="price tabular"><?= money((float)$o['total_amount']) ?></strong>
      </div>
    </div>
  </section>
</div>
