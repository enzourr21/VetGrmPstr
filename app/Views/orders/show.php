<?php
$providerName = (string)($o['provider_name'] ?? '');
$isSimulatedPayment = str_starts_with($providerName, 'simulated_');
$payMethod = !empty($o['payment_method'])
    ? \App\Services\Payment\SimulatedOrderPaymentService::formatMethodLabel((string)$o['payment_method'], $providerName)
    : 'Pending';
$payStatus = !empty($o['payment_status']) ? ucfirst((string)$o['payment_status']) : 'Pending';
$deliveryFee = (float)($o['delivery_fee'] ?? 0.0);
$subtotalAmount = isset($o['subtotal_amount']) && $o['subtotal_amount'] !== null
    ? (float)$o['subtotal_amount']
    : max(0.0, (float)$o['total_amount'] - $deliveryFee);
?>
<a class="breadcrumb-link" href="/orders"><span class="arrow-back" aria-hidden="true">&larr;</span> Back to orders</a>
<div class="page-header">
  <div>
    <h1>Order #<?= (int)$o['order_id'] ?></h1>
    <p class="muted tabular"><?= e($o['business_unit_name']) ?> · <?= e($o['order_date']) ?></p>
  </div>
  <span class="status <?= strtolower((string)$o['order_status']) === 'cancelled' ? 'err' : (strtolower((string)$o['order_status']) === 'completed' ? 'ok' : 'warn') ?>"><?= e(str_replace('_', ' ', ucfirst($o['order_status']))) ?></span>
</div>

<div class="card" style="margin-bottom: 1.5rem;">
  <p>
    <strong><?= e($o['business_unit_name']) ?></strong> · <span class="tabular"><?= e($o['order_date']) ?></span><br>
    Status: <span class="status <?= strtolower((string)$o['order_status']) === 'cancelled' ? 'err' : (strtolower((string)$o['order_status']) === 'completed' ? 'ok' : 'warn') ?>"><?= e(str_replace('_', ' ', ucfirst($o['order_status']))) ?></span><br>
    Fulfillment: <strong><?= e(ucfirst($o['fulfillment_method'])) ?></strong><br>
    Payment: <strong><?= e($payMethod) ?></strong> (<span class="status <?= ($o['payment_status'] ?? '') === 'completed' ? 'ok' : 'neutral' ?>"><?= e($payStatus) ?></span>)
    <?php if (!empty($o['refund_request_status'])): ?>
      <?php $rfSt = (string)$o['refund_request_status']; ?>
      <br>Refund Status: <span class="status <?= $rfSt === 'approved' ? 'ok' : ($rfSt === 'rejected' ? 'err' : 'warn') ?>"><?= e(ucfirst($rfSt)) ?></span>
      <?php if (!empty($o['refund_reference'])): ?><span class="caption muted"> (<?= e((string)$o['refund_reference']) ?>)</span><?php endif; ?>
    <?php endif; ?>
  </p>
  <?php if (strtolower((string)$o['order_status']) === 'cancelled'): ?>
    <?php $cxl = $o['cancellation_record'] ?? null; ?>
    <div style="background: #fef2f2; border: 1px solid #fecaca; border-radius: 6px; padding: 0.75rem 1rem; margin: 0.75rem 0;">
      <strong style="color: #991b1b;">Order Cancelled</strong>
      <?php if ($cxl): ?>
        <div class="caption" style="margin-top: 0.25rem; color: #7f1d1d;">
          Reason: <?= e((string)$cxl['cancellation_reason']) ?>
          <?php if (!empty($cxl['cancelled_at'])): ?> &middot; <?= e((string)$cxl['cancelled_at']) ?> UTC<?php endif; ?>
        </div>
      <?php endif; ?>
      <div class="caption muted" style="margin-top: 0.25rem;">This cancelled order is read-only. Please place a new order if you wish to purchase these items again.</div>
    </div>
  <?php endif; ?>
  <?php if ($o['fulfillment_method'] === 'delivery'): ?>
    <p class="muted">Deliver to: <?= e(implode(', ', array_filter([$o['delivery_address_line1'], $o['delivery_address_line2'], $o['delivery_city'], $o['delivery_province'], $o['delivery_postal_code']]))) ?></p>
  <?php endif; ?>
  <?php if ($o['notes']): ?><p class="muted">Notes: <?= e($o['notes']) ?></p><?php endif; ?>
</div>

<table>
  <thead><tr><th>Product</th><th>Unit price</th><th>Qty</th><th class="right">Subtotal</th></tr></thead>
  <tbody>
  <?php foreach ($lines as $l): ?>
    <tr><td><strong><?= e($l['product_name']) ?></strong></td><td class="tabular"><?= money($l['unit_price']) ?></td><td class="tabular"><?= (int)$l['quantity'] ?></td><td class="right price"><?= money((float)$l['unit_price'] * (int)$l['quantity']) ?></td></tr>
  <?php endforeach; ?>
  </tbody>
  <tfoot>
    <tr><th colspan="3" class="right">Product subtotal</th><th class="right tabular"><?= money($subtotalAmount) ?></th></tr>
    <tr><th colspan="3" class="right">Delivery fee<?= $o['fulfillment_method'] === 'pickup' ? ' (Pickup)' : '' ?></th><th class="right tabular"><?= money($deliveryFee) ?></th></tr>
    <tr><th colspan="3" class="right">Total</th><th class="right price"><?= money($o['total_amount']) ?></th></tr>
  </tfoot>
</table>

<?php if (strtolower((string)$o['order_status']) !== 'cancelled'): ?>
<?php if (($o['payment_method'] ?? '') === 'cod' && ($o['payment_status'] ?? '') === 'pending'): ?>
  <p class="muted" style="margin-top: 1rem;">Stock is reserved for this Cash on Delivery order. Payment will be collected upon handover.</p>
<?php elseif (($o['payment_status'] ?? '') === 'completed' && $isSimulatedPayment): ?>
  <p class="muted" style="margin-top: 1rem;">Simulated online payment completed — no real money was transferred. Stock is reserved for fulfillment.</p>
<?php elseif (($o['payment_status'] ?? '') === 'completed'): ?>
  <p class="muted" style="margin-top: 1rem;">Payment has been verified and stock is reserved for fulfillment.</p>
<?php endif; ?>
<?php endif; ?>
