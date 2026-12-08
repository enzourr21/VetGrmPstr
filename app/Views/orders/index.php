<?php
$confirmedOrders = $confirmedOrders ?? ($orders ?? []);
$pendingAttempts = $pendingAttempts ?? [];
$pendingOrders = $pendingOrders ?? [];
$confirmedCount = count($confirmedOrders);
$pendingCount = count($pendingAttempts) + count($pendingOrders);
$activeTab = (($activeTab ?? 'confirmed') === 'pending') ? 'pending' : 'confirmed';
?>
<div class="orders-page" data-orders-tabs>
  <div class="page-header">
    <div>
      <h1>My orders</h1>
      <p class="muted">Track your confirmed orders and resume any orders awaiting online payment.</p>
    </div>
    <a class="btn secondary btn-sm" href="/products">Browse products</a>
  </div>

  <div class="orders-tab-bar" role="tablist" aria-label="Order categories">
    <button
      type="button"
      class="orders-tab <?= $activeTab === 'confirmed' ? 'is-active' : '' ?>"
      role="tab"
      id="orders-tab-confirmed"
      aria-controls="orders-panel-confirmed"
      aria-selected="<?= $activeTab === 'confirmed' ? 'true' : 'false' ?>"
      data-orders-tab="confirmed"
    >
      <span>Confirmed Orders</span>
      <span class="orders-tab-count tabular"><?= $confirmedCount ?></span>
    </button>
    <button
      type="button"
      class="orders-tab <?= $activeTab === 'pending' ? 'is-active' : '' ?>"
      role="tab"
      id="orders-tab-pending"
      aria-controls="orders-panel-pending"
      aria-selected="<?= $activeTab === 'pending' ? 'true' : 'false' ?>"
      data-orders-tab="pending"
    >
      <span>Pending Payment</span>
      <span class="orders-tab-count tabular <?= $pendingCount > 0 ? 'has-pending' : '' ?>"><?= $pendingCount ?></span>
    </button>
  </div>

  <!-- Confirmed Orders Panel -->
  <section
    class="orders-tab-panel"
    id="orders-panel-confirmed"
    role="tabpanel"
    aria-labelledby="orders-tab-confirmed"
    data-orders-panel="confirmed"
    <?= $activeTab === 'confirmed' ? '' : 'hidden' ?>
  >
    <?php if (!$confirmedOrders): ?>
      <div class="card">
        <h3>No confirmed orders yet</h3>
        <p class="muted" style="margin-bottom: 1rem;">
          <?php if ($pendingCount > 0): ?>
            You have <?= $pendingCount ?> pending payment session<?= $pendingCount === 1 ? '' : 's' ?> waiting to be completed.
          <?php else: ?>
            Browse our business unit catalogs to place a pickup or delivery order.
          <?php endif; ?>
        </p>
        <?php if ($pendingCount > 0): ?>
          <button type="button" class="btn" data-orders-switch="pending">View Pending Payment (<?= $pendingCount ?>)</button>
        <?php else: ?>
          <a class="btn" href="/products">Explore catalogs</a>
        <?php endif; ?>
      </div>
    <?php else: ?>
      <div class="table-wrap">
        <table>
          <thead>
            <tr>
              <th>#</th>
              <th>Shop</th>
              <th>Date</th>
              <th>Fulfillment</th>
              <th>Payment</th>
              <th>Status</th>
              <th class="right">Total</th>
            </tr>
          </thead>
          <tbody>
          <?php foreach ($confirmedOrders as $o):
            $payMethod = !empty($o['payment_method'])
                ? \App\Services\Payment\SimulatedOrderPaymentService::formatMethodLabel((string)$o['payment_method'], $o['provider_name'] ?? null)
                : '—';
            $payStatus = $o['payment_status'] ? ucfirst((string)$o['payment_status']) : 'Pending';
            $stLower = strtolower((string)$o['order_status']);
            $stClass = in_array($stLower, ['completed', 'delivered', 'picked_up'], true)
                ? 'ok'
                : ($stLower === 'cancelled' ? 'err' : 'warn');
            $orderId = (int)$o['order_id'];
            $orderHref = '/orders/' . $orderId;
          ?>
            <tr class="clickable-row" data-detail-modal-url="<?= e($orderHref . '?modal=1') ?>" data-detail-modal-fallback="<?= e($orderHref) ?>" data-detail-modal-title="Order #<?= $orderId ?>" tabindex="0">
              <td class="tabular"><a href="<?= e($orderHref) ?>" data-detail-modal-trigger>#<?= $orderId ?></a></td>
              <td><strong><?= e($o['business_unit_name']) ?></strong></td>
              <td class="tabular caption"><?= e($o['order_date']) ?></td>
              <td><?= e(ucfirst((string)$o['fulfillment_method'])) ?></td>
              <td>
                <span class="meta-label"><?= e($payMethod) ?></span>
                <span class="caption muted"><?= e($payStatus) ?></span>
                <?php if (!empty($o['refund_request_status'])): ?>
                  <?php $rfSt = (string)$o['refund_request_status']; ?>
                  <br><span class="caption">Refund: <span class="status <?= $rfSt === 'approved' ? 'ok' : ($rfSt === 'rejected' ? 'err' : 'warn') ?>"><?= e(ucfirst($rfSt)) ?></span></span>
                <?php endif; ?>
              </td>
              <td><span class="status <?= $stClass ?>"><?= e(str_replace('_', ' ', ucfirst((string)$o['order_status']))) ?></span></td>
              <td class="right price tabular"><?= money($o['total_amount']) ?></td>
            </tr>
          <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    <?php endif; ?>
  </section>

  <!-- Pending Payment Panel -->
  <section
    class="orders-tab-panel"
    id="orders-panel-pending"
    role="tabpanel"
    aria-labelledby="orders-tab-pending"
    data-orders-panel="pending"
    <?= $activeTab === 'pending' ? '' : 'hidden' ?>
  >
    <?php if ($pendingCount === 0): ?>
      <div class="card">
        <h3>No pending payments</h3>
        <p class="muted" style="margin-bottom: 1rem;">You do not have any active online checkout sessions awaiting payment.</p>
        <a class="btn secondary" href="/products">Browse products</a>
      </div>
    <?php else: ?>
      <div class="table-wrap">
        <table>
          <thead>
            <tr>
              <th>Session / Order</th>
              <th>Shop</th>
              <th>Fulfillment</th>
              <th>Payment Method</th>
              <th>Status</th>
              <th class="right">Total</th>
              <th class="right">Action</th>
            </tr>
          </thead>
          <tbody>
          <?php foreach ($pendingAttempts as $att):
            $attId = (int)$att['attempt_id'];
            $provName = (string)($att['provider_name'] ?? '');
            $provLabel = str_starts_with($provName, 'simulated_')
                ? \App\Services\Payment\SimulatedOrderPaymentService::formatMethodLabel(null, $provName)
                : ($provName !== '' ? $provName : 'Online Payment');
            $secs = max(0, (int)($att['seconds_remaining'] ?? 0));
            $isRecon = ((string)($att['attempt_status'] ?? '')) === 'reconciliation_required';
            $itemCnt = max(0, (int)($att['item_count'] ?? 0));
            $attHref = '/checkout/attempts/' . $attId;
          ?>
            <tr class="clickable-row" data-row-href="<?= e($attHref) ?>" tabindex="0">
              <td>
                <a href="<?= e($attHref) ?>" class="tabular"><strong>Session #<?= $attId ?></strong></a>
                <?php if ($itemCnt > 0): ?>
                  <br><span class="caption tabular"><?= $itemCnt ?> item<?= $itemCnt === 1 ? '' : 's' ?></span>
                <?php endif; ?>
              </td>
              <td><strong><?= e($att['business_unit_name']) ?></strong></td>
              <td><?= e(ucfirst((string)$att['fulfillment_method'])) ?></td>
              <td><span class="meta-label"><?= e($provLabel) ?></span></td>
              <td>
                <?php if ($isRecon): ?>
                  <span class="status warn">Reconciliation pending</span>
                <?php else: ?>
                  <span class="status warn tabular">Awaiting payment (<?= (int)ceil($secs / 60) ?>m / <?= $secs ?>s left)</span>
                <?php endif; ?>
              </td>
              <td class="right price tabular"><?= money($att['expected_amount']) ?></td>
              <td class="right">
                <a class="btn btn-sm" href="/checkout/attempts/<?= $attId ?>">
                  <?= $isRecon ? 'View session' : 'Continue payment' ?>
                </a>
              </td>
            </tr>
          <?php endforeach; ?>

          <?php foreach ($pendingOrders as $po):
            $payMethod = !empty($po['payment_method'])
                ? \App\Services\Payment\SimulatedOrderPaymentService::formatMethodLabel((string)$po['payment_method'], $po['provider_name'] ?? null)
                : 'Online Payment';
            $poId = (int)$po['order_id'];
            $poHref = '/orders/' . $poId;
          ?>
            <tr class="clickable-row" data-detail-modal-url="<?= e($poHref . '?modal=1') ?>" data-detail-modal-fallback="<?= e($poHref) ?>" data-detail-modal-title="Order #<?= $poId ?>" tabindex="0">
              <td class="tabular"><a href="<?= e($poHref) ?>" data-detail-modal-trigger><strong>Order #<?= $poId ?></strong></a></td>
              <td><strong><?= e($po['business_unit_name']) ?></strong></td>
              <td><?= e(ucfirst((string)$po['fulfillment_method'])) ?></td>
              <td><span class="meta-label"><?= e($payMethod) ?></span></td>
              <td><span class="status warn">Pending payment</span></td>
              <td class="right price tabular"><?= money($po['total_amount']) ?></td>
              <td class="right">
                <a class="btn secondary btn-sm" href="<?= e($poHref) ?>" data-detail-modal-trigger>View order</a>
              </td>
            </tr>
          <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    <?php endif; ?>
  </section>
</div>

<dialog class="modal modal-detail-sheet" id="customer-detail-modal" aria-labelledby="customer-detail-modal-title">
  <div class="modal-head">
    <h3 id="customer-detail-modal-title" data-detail-modal-title-el>Details</h3>
    <button type="button" class="btn ghost btn-sm" data-modal-close aria-label="Close details">&times;</button>
  </div>
  <div class="modal-body" data-detail-modal-body></div>
</dialog>
