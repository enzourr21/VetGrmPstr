<?php
$s = is_array($session ?? null) ? $session : null;
$curState = (string)($state ?? 'failed');
$buId = $s !== null ? (int)$s['business_unit_id'] : \App\Models\Units::petStoreId();
$attemptId = $s !== null ? (int)$s['attempt_id'] : 0;
$methodLabel = $s !== null ? (string)$s['method_label'] : 'Simulated Online Payment';
$walletCode = $s !== null ? (string)$s['payment_method'] : '';
$accentColor = $walletCode === 'gcash' ? '#005ce6' : ($walletCode === 'maya' ? '#16a34a' : 'var(--brand)');
$resolvedOrderId = isset($orderId) && $orderId !== null ? (int)$orderId : ($s !== null && $s['order_id'] !== null ? (int)$s['order_id'] : null);
?>
<a class="breadcrumb-link" href="/checkout/<?= $buId ?>"><span class="arrow-back" aria-hidden="true">&larr;</span> Back to checkout</a>

<div class="page-header">
  <div>
    <h1 style="color: <?= e($accentColor) ?>;"><?= e($methodLabel) ?></h1>
    <?php if ($s !== null): ?>
      <p class="muted tabular"><?= e($s['business_unit_name']) ?> · Checkout Attempt #<?= $attemptId ?> · Ref: <code><?= e($s['attempt_reference']) ?></code></p>
    <?php endif; ?>
  </div>
  <?php if ($curState === 'pending'): ?>
    <span class="status warn">Awaiting Confirmation</span>
  <?php elseif ($curState === 'completed'): ?>
    <span class="status ok">Simulated Payment Completed</span>
  <?php elseif ($curState === 'expired'): ?>
    <span class="status err">Session Expired</span>
  <?php elseif ($curState === 'cancelled'): ?>
    <span class="status err">Cancelled</span>
  <?php else: ?>
    <span class="status err">Unavailable</span>
  <?php endif; ?>
</div>

<div class="notice" role="status" style="margin-bottom: 1.25rem;">
  <strong>Simulation only — no real money will be transferred.</strong>
  No real GCash, Maya, or bank transaction is performed. Payment is recorded only when you explicitly confirm below.
</div>

<?php if (!empty($errorMessage)): ?>
  <div class="flash flash-error" role="alert"><?= e($errorMessage) ?></div>
<?php endif; ?>

<?php if ($s !== null): ?>
  <div class="card" style="margin-bottom: 1.5rem;">
    <p style="margin-top: 0;">
      <strong>Payment Method:</strong> <?= e($methodLabel) ?><br>
      <strong>Business Unit:</strong> <?= e($s['business_unit_name']) ?><br>
      <strong>Fulfillment:</strong> <?= e(ucfirst((string)$s['fulfillment_method'])) ?><br>
      <strong>Amount Due:</strong> <strong class="price"><?= money($s['amount']) ?></strong><br>
      <strong>Session Expires (UTC):</strong> <span class="tabular"><?= e($s['expires_at']) ?></span>
      <?php if ($curState === 'pending'): ?>
        <span class="caption muted">(<?= (int)$s['seconds_remaining'] ?>s remaining)</span>
      <?php endif; ?>
    </p>

    <?php if (!empty($s['items'])): ?>
      <table style="margin-top: 1rem;">
        <thead><tr><th>Product</th><th>Unit price</th><th>Qty</th><th class="right">Subtotal</th></tr></thead>
        <tbody>
          <?php foreach ($s['items'] as $item): ?>
            <tr>
              <td><strong><?= e($item['product_name']) ?></strong></td>
              <td class="tabular"><?= money($item['unit_price']) ?></td>
              <td class="tabular"><?= (int)$item['quantity'] ?></td>
              <td class="right price"><?= money((float)$item['unit_price'] * (int)$item['quantity']) ?></td>
            </tr>
          <?php endforeach; ?>
        </tbody>
        <tfoot>
          <tr><th colspan="3" class="right">Product subtotal</th><th class="right tabular"><?= money($s['subtotal_amount']) ?></th></tr>
          <tr><th colspan="3" class="right">Delivery fee</th><th class="right tabular"><?= money($s['delivery_fee']) ?></th></tr>
          <tr><th colspan="3" class="right">Total</th><th class="right price"><?= money($s['amount']) ?></th></tr>
        </tfoot>
      </table>
    <?php endif; ?>
  </div>
<?php endif; ?>

<?php if ($curState === 'pending' && $s !== null): ?>
  <div class="card">
    <h2 style="margin-top: 0;">Confirm Simulated Payment</h2>
    <p class="muted" style="margin-bottom: 1rem;">
      Clicking <strong>Complete Simulated Payment</strong> will confirm your order and reserve your held items in PawCariño using <strong><?= e($methodLabel) ?></strong>. Refreshing or revisiting this page later will never capture payment a second time.
    </p>
    <div class="row" style="justify-content: space-between; gap: 0.75rem; flex-wrap: wrap;">
      <form method="post" action="/payments/simulate/<?= e($token) ?>/cancel" class="inline">
        <?= \App\Core\CSRF::field() ?>
        <button type="submit" class="btn danger" id="sim-cancel-btn">Cancel &amp; Release Hold</button>
      </form>
      <form method="post" action="/payments/simulate/<?= e($token) ?>/complete" class="inline" data-prevent-double-submit>
        <?= \App\Core\CSRF::field() ?>
        <button type="submit" class="btn" id="sim-complete-btn">Complete Simulated Payment</button>
      </form>
    </div>
  </div>
<?php elseif ($curState === 'completed'): ?>
  <div class="card">
    <h2 style="margin-top: 0;">Simulated Payment Already Completed</h2>
    <p class="muted">This one-time simulated payment session has already been used. No additional payment will be captured.</p>
    <div class="row" style="margin-top: 1rem;">
      <?php if ($resolvedOrderId !== null): ?>
        <a class="btn" href="/orders/<?= $resolvedOrderId ?>">View Order #<?= $resolvedOrderId ?></a>
      <?php else: ?>
        <a class="btn" href="/orders">View My Orders</a>
      <?php endif; ?>
    </div>
  </div>
<?php elseif ($curState === 'expired'): ?>
  <div class="card">
    <h2 style="margin-top: 0;">Payment Session Expired</h2>
    <p class="muted">This temporary simulated payment session has expired and your held stock has been returned to available inventory. Your cart items remain available for a fresh checkout.</p>
    <div class="row" style="margin-top: 1rem;">
      <a class="btn" href="/checkout/<?= $buId ?>">Return to Checkout</a>
      <a class="btn secondary" href="/cart/<?= $buId ?>">View Cart</a>
    </div>
  </div>
<?php elseif ($curState === 'cancelled'): ?>
  <div class="card">
    <h2 style="margin-top: 0;">Payment Session Cancelled</h2>
    <p class="muted">This simulated payment session was cancelled and the temporary stock hold was released.</p>
    <div class="row" style="margin-top: 1rem;">
      <a class="btn" href="/checkout/<?= $buId ?>">Start New Checkout</a>
    </div>
  </div>
<?php else: ?>
  <div class="card">
    <h2 style="margin-top: 0;">Payment Session Unavailable</h2>
    <p class="muted">This simulated payment session cannot be completed. Return to checkout to review available payment options.</p>
    <div class="row" style="margin-top: 1rem;">
      <a class="btn" href="/checkout/<?= $buId ?>">Return to Checkout</a>
    </div>
  </div>
<?php endif; ?>
