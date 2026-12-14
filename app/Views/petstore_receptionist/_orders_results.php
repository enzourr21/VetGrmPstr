<?php
$ordersBaseUrl = $ordersBaseUrl ?? '/petstore/receptionist/orders';
$activeTab = $activeTab ?? 'all';
$statusFilter = $statusFilter ?? 'all';
$remitFilter = $remitFilter ?? 'all';
$riderFilter = (int)($riderFilter ?? 0);
$q = $searchQuery ?? '';
$orders = $orders ?? [];
$totalOrdersCount = (int)($totalOrdersCount ?? count($orders));
$currentPage = max(1, (int)($currentPage ?? 1));
$totalPages = max(1, (int)($totalPages ?? 1));
$voidedOrders = $voidedOrders ?? [];
$canViewVoidedOrders = !empty($canViewVoidedOrders);
$canRemoveVoidedOrders = !empty($canRemoveVoidedOrders);
$tabs = [
    'all' => 'All Orders',
    'delivery' => 'Delivery Orders',
    'pickup' => 'Pickup Orders',
    'void' => 'Voided Orders',
];

$resolveOrderMeta = static function (array $row): array {
    $st = strtolower(trim((string)($row['order_status'] ?? '')));
    $isDelivery = strtolower(trim((string)($row['fulfillment_method'] ?? ''))) === 'delivery';
    $attemptsList = is_array($row['delivery_attempts'] ?? null) ? $row['delivery_attempts'] : [];
    $attemptCount = (int)($row['attempt_count'] ?? count($attemptsList));
    $maxAttempts = max(1, (int)($row['max_attempts'] ?? 4));
    $displayAttempt = (int)($row['display_attempt_number'] ?? $attemptCount);

    $statusLabel = match ($st) {
        'pending' => 'Pending',
        'confirmed' => 'Ready',
        'processing' => 'Ready for dispatch',
        'ready_for_pickup' => 'Awaiting Customer',
        'out_for_delivery' => 'Out for delivery',
        'completed' => $isDelivery ? 'Delivered' : 'Completed',
        'delivery_failed' => 'Delivery failed',
        'cancelled' => 'Cancelled',
        'void' => 'Void',
        default => ucwords(str_replace('_', ' ', $st)),
    };

    $badgeClass = match ($st) {
        'completed', 'confirmed' => 'ok',
        'processing', 'ready_for_pickup' => 'info',
        'pending', 'out_for_delivery' => 'warn',
        'cancelled', 'delivery_failed', 'void' => 'err',
        default => 'neutral',
    };

    $attemptText = '';
    if ($isDelivery) {
        if ($st === 'processing') {
            $attemptText = 'Not yet dispatched';
        } elseif ($st === 'out_for_delivery') {
            $attemptText = 'Attempt ' . max(1, $displayAttempt) . ' of ' . $maxAttempts;
        } elseif ($st === 'delivery_failed') {
            $attemptText = 'Attempt ' . max(1, $attemptCount) . ' of ' . $maxAttempts . ' failed';
        } elseif ($st === 'completed' && $displayAttempt > 0) {
            $attemptText = 'Attempt ' . $displayAttempt . ' of ' . $maxAttempts;
        } elseif ($displayAttempt > 0) {
            $attemptText = 'Attempt ' . $displayAttempt . ' of ' . $maxAttempts;
        }
    }

    $payMethodRaw = strtolower(trim((string)($row['payment_method'] ?? '')));
    $payMethodLabel = match ($payMethodRaw) {
        'cod', 'cash' => 'Cash on Delivery',
        'gcash' => 'GCash',
        'maya' => 'Maya',
        '' => 'Pending',
        default => strtoupper($payMethodRaw),
    };

    return [
        'st' => $st,
        'isDelivery' => $isDelivery,
        'isPickup' => !$isDelivery,
        'statusLabel' => $statusLabel,
        'badgeClass' => $badgeClass,
        'attemptsList' => $attemptsList,
        'attemptCount' => $attemptCount,
        'maxAttempts' => $maxAttempts,
        'displayAttempt' => $displayAttempt,
        'attemptText' => $attemptText,
        'payMethodLabel' => $payMethodLabel,
    ];
};
?>
<?php if (empty($orders)): ?>
  <div class="dlv-empty">
    <p class="muted" style="margin: 0;">
      No orders found in <strong><?= e($tabs[$activeTab] ?? 'Orders') ?></strong> matching the specified criteria.
    </p>
  </div>
<?php else:
  $hasEligibleRemitRows = false;
  foreach ($orders as $chkOrd) {
      if (!empty($chkOrd['recep_remit_meta']['can_confirm'])) {
          $hasEligibleRemitRows = true;
          break;
      }
  }
?>
  <div data-bulk-remit-scope>
    <?php if ($hasEligibleRemitRows): ?>
      <form method="post"
            action="<?= e($ordersBaseUrl) ?>/bulk-confirm-remittance"
            class="bulk-remit-bar"
            data-bulk-remit-bar
            data-async-mutate
            data-async-target="receptionist-orders-results"
            data-async-pending="Confirming remittances..."
            hidden>
        <?= \App\Core\CSRF::field() ?>
        <div class="async-form-errors" data-async-form-errors hidden></div>
        <div data-bulk-remit-inputs></div>
        <div style="font-weight: 700; color: #115e59;" data-bulk-remit-summary>0 orders selected · Total: ₱0.00</div>
        <button type="submit" class="btn primary btn-sm">Bulk Confirm Remittance</button>
      </form>
    <?php endif; ?>

    <div class="table-wrap dlv-table-wrap">
      <table class="dlv-table">
        <thead>
          <tr>
            <th style="width: 36px; text-align: center;">
              <?php if ($hasEligibleRemitRows): ?>
                <input type="checkbox" data-bulk-remit-all aria-label="Select all Waiting Handover orders" title="Select all eligible Waiting Handover orders">
              <?php endif; ?>
            </th>
            <th>Order ID</th>
            <th>Customer</th>
            <th>Date &amp; Time</th>
            <th>Type</th>
            <th class="right">Total</th>
            <th>Status</th>
            <th>COD Remittance</th>
          </tr>
        </thead>
        <tbody>
          <?php foreach ($orders as $o):
            $ordId = (int)$o['order_id'];
            $m = $resolveOrderMeta($o);
            $orderDateTs = strtotime((string)$o['order_date']);
            $remitMeta = is_array($o['recep_remit_meta'] ?? null) ? $o['recep_remit_meta'] : ['label' => '', 'badge' => 'neutral', 'can_confirm' => false];
            $canConfirmRemit = !empty($remitMeta['can_confirm']);
            $remittableAmt = (float)($o['remittable_amount'] ?? \App\Services\CodRemittanceService::resolveRemittableAmount($o));
            $riderName = trim((string)($o['delivery_employee_name'] ?? ''));
          ?>
            <tr data-modal-open="order-modal-<?= $ordId ?>"
                class="order-table-row clickable-row"
                tabindex="0"
                role="button"
                aria-label="Open details for Order #ORD-<?= $ordId ?>">
              <td style="text-align: center;" onclick="event.stopPropagation();">
                <?php if ($canConfirmRemit): ?>
                  <input type="checkbox"
                         value="<?= $ordId ?>"
                         data-bulk-remit-item
                         data-remit-amount="<?= e(number_format($remittableAmt, 2, '.', '')) ?>"
                         aria-label="Select Order #ORD-<?= $ordId ?> for bulk remittance confirmation">
                <?php endif; ?>
              </td>
              <td class="tabular">
                <div class="dlv-cell-primary">#ORD-<?= $ordId ?></div>
              </td>
              <td>
                <div class="dlv-cell-primary"><?= e((string)$o['customer_name']) ?></div>
                <div class="caption muted"><?= e($o['customer_phone'] ?: $o['customer_email'] ?: 'No contact recorded') ?></div>
              </td>
              <td class="tabular" style="white-space: nowrap;">
                <div><?= $orderDateTs !== false ? date('M j, Y', $orderDateTs) : e((string)$o['order_date']) ?></div>
                <?php if ($orderDateTs !== false): ?>
                  <span class="caption muted"><?= date('g:i A', $orderDateTs) ?></span>
                <?php endif; ?>
              </td>
              <td>
                <span class="meta-label"><?= $m['isDelivery'] ? 'Delivery' : 'Pickup' ?></span>
                <?php if ($m['isDelivery'] && $riderName !== ''): ?>
                  <div class="caption muted" style="margin-top: 0.15rem;">DP: <?= e($riderName) ?></div>
                <?php endif; ?>
              </td>
              <td class="right price tabular">
                ₱<?= number_format((float)$o['total_amount'], 2) ?>
                <?php if (!empty($remitMeta['label'])): ?>
                  <div class="caption muted tabular">Remit: ₱<?= number_format($remittableAmt, 2) ?></div>
                <?php endif; ?>
              </td>
              <td>
                <div class="dlv-status-cell">
                  <span class="status <?= e($m['badgeClass']) ?>"><?= e($m['statusLabel']) ?></span>
                  <?php if ($m['attemptText'] !== ''): ?>
                    <div class="caption muted tabular dlv-attempt-meta"><?= e($m['attemptText']) ?></div>
                  <?php endif; ?>
                </div>
              </td>
              <td onclick="event.stopPropagation();">
                <?php if (!empty($remitMeta['label'])): ?>
                  <div style="display: flex; flex-direction: column; gap: 0.35rem; align-items: flex-start;">
                    <span class="status <?= e($remitMeta['badge']) ?>"><?= e($remitMeta['label']) ?></span>
                    <?php if ($canConfirmRemit): ?>
                      <form method="post"
                            action="<?= e($ordersBaseUrl) ?>/<?= $ordId ?>/confirm-remittance"
                            data-async-mutate
                            data-async-target="receptionist-orders-results"
                            data-async-pending="Confirming..."
                            style="margin: 0;">
                        <?= \App\Core\CSRF::field() ?>
                        <div class="async-form-errors" data-async-form-errors hidden></div>
                        <button type="submit" class="btn primary btn-sm" style="padding: 0.25rem 0.6rem; font-size: 0.78rem;">Confirm Remittance</button>
                      </form>
                    <?php endif; ?>
                  </div>
                <?php else: ?>
                  <span class="caption muted">—</span>
                <?php endif; ?>
              </td>
            </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div>
  </div>

  <?php if ($totalOrdersCount > 0): ?>
    <?php
    $buildOrdersPageUrl = static function (int $pageNum) use ($ordersBaseUrl, $activeTab, $statusFilter, $remitFilter, $riderFilter, $q): string {
        $params = ['tab' => $activeTab];
        if ($statusFilter !== 'all' && $statusFilter !== '') {
            $params['status'] = $statusFilter;
        }
        if ($remitFilter !== 'all' && $remitFilter !== '') {
            $params['remit_stage'] = $remitFilter;
        }
        if ($riderFilter > 0) {
            $params['rider_id'] = $riderFilter;
        }
        if ($q !== '') {
            $params['q'] = $q;
        }
        $params['page'] = $pageNum;
        return $ordersBaseUrl . '?' . http_build_query($params);
    };
    ?>
    <div class="pagination-bar" style="display: flex; justify-content: space-between; align-items: center; padding: 0.85rem 0.25rem 0.25rem; border-top: 1px solid var(--color-border, #e5e7eb); margin-top: 0.75rem; flex-wrap: wrap; gap: 0.75rem;">
      <span class="caption muted">
        Page <?= $currentPage ?> of <?= $totalPages ?> (<?= $totalOrdersCount ?> total orders)
      </span>
      <div style="display: flex; gap: 0.5rem; align-items: center;">
        <?php if ($currentPage > 1): ?>
          <a href="<?= e($buildOrdersPageUrl($currentPage - 1)) ?>"
             class="btn secondary btn-sm"
             id="orders-prev-btn"
             data-async-link
             data-async-target="receptionist-orders-results">&lsaquo; Previous</a>
        <?php else: ?>
          <button type="button" class="btn secondary btn-sm is-disabled" id="orders-prev-btn" disabled aria-disabled="true" style="opacity: 0.5; cursor: not-allowed;">&lsaquo; Previous</button>
        <?php endif; ?>

        <?php if ($currentPage < $totalPages): ?>
          <a href="<?= e($buildOrdersPageUrl($currentPage + 1)) ?>"
             class="btn secondary btn-sm"
             id="orders-next-btn"
             data-async-link
             data-async-target="receptionist-orders-results">Next &rsaquo;</a>
        <?php else: ?>
          <button type="button" class="btn secondary btn-sm is-disabled" id="orders-next-btn" disabled aria-disabled="true" style="opacity: 0.5; cursor: not-allowed;">Next &rsaquo;</button>
        <?php endif; ?>
      </div>
    </div>
  <?php endif; ?>
<?php endif; ?>

<?php
$ordersForModals = $orders;
if (!empty($selectedOrder)) {
    $found = false;
    foreach ($ordersForModals as $mo) {
        if ((int)$mo['order_id'] === (int)$selectedOrder['order_id']) {
            $found = true;
            break;
        }
    }
    if (!$found) {
        $ordersForModals[] = $selectedOrder;
    }
}
?>

<?php foreach ($ordersForModals as $orderModal):
  $ordId = (int)$orderModal['order_id'];
  $isAutoOpen = (!empty($selectedOrder) && (int)$selectedOrder['order_id'] === $ordId) ? 'true' : 'false';
  $m = $resolveOrderMeta($orderModal);
  $st = $m['st'];
  $isDelivery = $m['isDelivery'];
  $isPickup = $m['isPickup'];
  $recAttempts = $m['attemptsList'];
  $recAttCount = $m['attemptCount'];
  $recMaxAtt = $m['maxAttempts'];

  $orderDateTs = strtotime((string)$orderModal['order_date']);
  $orderDateLabel = $orderDateTs !== false ? date('M j, Y · g:i A', $orderDateTs) : (string)$orderModal['order_date'];

  $formatModalDateTime = static function (?string $raw): string {
      $val = trim((string)$raw);
      if ($val === '') {
          return '';
      }
      $ts = strtotime($val);
      return $ts !== false ? date('M j, Y · g:i A', $ts) : $val;
  };

  $formatModalDateTimeParts = static function (?string $raw): array {
      $val = trim((string)$raw);
      if ($val === '') {
          return ['date' => '', 'time' => ''];
      }
      $ts = strtotime($val);
      if ($ts === false) {
          return ['date' => $val, 'time' => ''];
      }
      return [
          'date' => date('M j, Y', $ts),
          'time' => date('g:i A', $ts),
      ];
  };

  $lastDispatchedAt = '';
  for ($i = count($recAttempts) - 1; $i >= 0; $i--) {
      if (!empty($recAttempts[$i]['dispatched_at'])) {
          $lastDispatchedAt = $formatModalDateTime((string)$recAttempts[$i]['dispatched_at']);
          break;
      }
  }
  if ($lastDispatchedAt === '' && !empty($orderModal['dispatched_at'])) {
      $lastDispatchedAt = $formatModalDateTime((string)$orderModal['dispatched_at']);
  }
  $courierDisplayName = trim((string)($orderModal['delivery_employee_name'] ?? ''));
  if ($courierDisplayName === '' && !empty($recAttempts)) {
      $lastAtt = $recAttempts[count($recAttempts) - 1];
      $courierDisplayName = trim((string)($lastAtt['courier_name'] ?? ''));
  }

  $fullAddress = implode(', ', array_filter([
      $orderModal['delivery_address_line1'] ?? '',
      $orderModal['delivery_address_line2'] ?? '',
      $orderModal['delivery_city'] ?? '',
      $orderModal['delivery_province'] ?? '',
      $orderModal['delivery_postal_code'] ?? '',
  ]));

  $rFee = (float)($orderModal['delivery_fee'] ?? 0.0);
  $rSub = isset($orderModal['subtotal_amount']) && $orderModal['subtotal_amount'] !== null
      ? (float)$orderModal['subtotal_amount']
      : max(0.0, (float)$orderModal['total_amount'] - $rFee);

  $modalItems = $orderModal['items'] ?? [];
  $modalItemCount = 0;
  foreach ($modalItems as $it) {
      $modalItemCount += max(0, (int)($it['quantity'] ?? 0));
  }

  $isPickupPendingCod = $isPickup
      && in_array(strtolower(trim((string)($orderModal['payment_method'] ?? ''))), ['cod', 'cash'], true)
      && (string)($orderModal['payment_status'] ?? '') === 'pending';

  $hasStatusAction = ($isPickup && in_array($st, ['pending', 'confirmed', 'ready_for_pickup', 'void'], true))
      || ($isPickup && $st === 'completed' && $isPickupPendingCod)
      || ($isDelivery && in_array($st, ['pending', 'confirmed', 'void'], true));

  $hasCancelAction = ($st !== 'void' && $st !== 'cancelled')
      && (!empty($orderModal['can_cancel_unpaid'])
          || !empty($orderModal['can_request_paid_cancellation'])
          || ($orderModal['refund_request_status'] ?? '') === 'pending');
?>
  <dialog class="modal modal-detail-sheet" id="order-modal-<?= $ordId ?>" data-open-on-load="<?= $isAutoOpen ?>" aria-labelledby="modal-title-<?= $ordId ?>">
    <div class="modal-head">
      <div>
        <h3 id="modal-title-<?= $ordId ?>">Order #ORD-<?= $ordId ?></h3>
      </div>
      <button type="button" class="btn ghost btn-sm" data-modal-close aria-label="Close dialog">&times;</button>
    </div>

    <div class="modal-body">
      <div class="od-page od-page-modal">
        <p class="muted tabular od-modal-meta">Placed <?= e($orderDateLabel) ?></p>

        <!-- Section 1: Order Status -->
        <section class="card od-progress-card">
          <div class="od-progress-head" style="margin-bottom: 0;">
            <div class="od-progress-title-row is-split">
              <div class="od-progress-title-left">
                <h4 class="od-section-title">Order status</h4>
                <span class="status neutral no-dot od-status-pill"><?= $isDelivery ? 'Home delivery' : 'In-store pickup' ?></span>
              </div>
              <span class="status <?= e($m['badgeClass']) ?> od-status-pill"><?= e($m['statusLabel']) ?></span>
            </div>
            <?php if ($isDelivery): ?>
              <div class="dlv-status-meta-row is-split tabular">
                <span>Courier: <strong><?= $courierDisplayName !== '' ? e($courierDisplayName) : 'Unassigned' ?></strong></span>
                <span class="dlv-status-meta-end">Last dispatched: <strong><?= $lastDispatchedAt !== '' ? e($lastDispatchedAt) : ($st === 'completed' ? '&mdash;' : 'Not yet dispatched') ?></strong></span>
              </div>
            <?php endif; ?>
          </div>

          <?php if ($isDelivery && $st === 'delivery_failed'): ?>
            <div class="dlv-attempt-summary" role="status">
              <div class="dlv-attempt-summary-grid">
                <div>
                  <span class="dlv-attempt-summary-label">Last attempt</span>
                  <div class="dlv-attempt-summary-val tabular">Attempt <?= max(1, $recAttCount) ?> of <?= $recMaxAtt ?></div>
                </div>
                <div>
                  <span class="dlv-attempt-summary-label">Reason</span>
                  <div class="dlv-attempt-summary-val"><?= e(\App\Services\DeliveryAttemptService::normalizeFailureReason($orderModal['delivery_failure_reason'] ?? null)) ?></div>
                </div>
                <?php if (!empty($orderModal['delivery_failed_at'])): ?>
                  <div>
                    <span class="dlv-attempt-summary-label">Recorded</span>
                    <div class="dlv-attempt-summary-val tabular"><?= e($formatModalDateTime((string)$orderModal['delivery_failed_at'])) ?></div>
                  </div>
                <?php endif; ?>
              </div>
            </div>
          <?php endif; ?>

          <?php if ($st === 'cancelled'): ?>
            <?php $cxlRec = $orderModal['cancellation_record'] ?? null; ?>
            <div class="dlv-attempt-summary" role="status">
              <div class="dlv-attempt-summary-grid">
                <?php if ($cxlRec): ?>
                  <div>
                    <span class="dlv-attempt-summary-label">Cancellation reason</span>
                    <div class="dlv-attempt-summary-val"><?= e((string)$cxlRec['cancellation_reason']) ?></div>
                  </div>
                  <div>
                    <span class="dlv-attempt-summary-label">Cancelled by</span>
                    <div class="dlv-attempt-summary-val"><?= e((string)$cxlRec['cancelled_by_name']) ?></div>
                  </div>
                  <?php if (!empty($cxlRec['cancelled_at'])): ?>
                    <div>
                      <span class="dlv-attempt-summary-label">Recorded</span>
                      <div class="dlv-attempt-summary-val tabular"><?= e($formatModalDateTime((string)$cxlRec['cancelled_at'])) ?></div>
                    </div>
                  <?php endif; ?>
                <?php else: ?>
                  <div>
                    <span class="dlv-attempt-summary-label">Status</span>
                    <div class="dlv-attempt-summary-val muted">This order was cancelled.</div>
                  </div>
                <?php endif; ?>
              </div>
            </div>
          <?php endif; ?>
        </section>

        <!-- Section 2: Customer & Fulfillment + Payment -->
        <div class="od-info-grid">
          <section class="card od-info-card">
            <div class="od-info-card-head">
              <span class="od-info-icon" aria-hidden="true">
                <?php if ($isDelivery): ?>
                  <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round"><rect x="1" y="3" width="15" height="13"/><polygon points="16 8 20 8 23 11 23 16 16 16 16 8"/><circle cx="5.5" cy="18.5" r="2.5"/><circle cx="18.5" cy="18.5" r="2.5"/></svg>
                <?php else: ?>
                  <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round"><path d="M3 9l9-7 9 7v11a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2z"/><polyline points="9 22 9 12 15 12 15 22"/></svg>
                <?php endif; ?>
              </span>
              <h4 class="od-section-title"><?= $isDelivery ? 'Customer & delivery' : 'Customer & pickup' ?></h4>
            </div>
            <dl class="od-meta-list">
              <div class="od-meta-row">
                <dt>Customer</dt>
                <dd><strong><?= e((string)$orderModal['customer_name']) ?></strong></dd>
              </div>
              <?php if (!empty($orderModal['customer_phone']) || !empty($orderModal['customer_email'])): ?>
                <div class="od-meta-row">
                  <dt>Contact</dt>
                  <dd class="tabular">
                    <?= e(implode(' · ', array_filter([(string)($orderModal['customer_phone'] ?? ''), (string)($orderModal['customer_email'] ?? '')]))) ?>
                  </dd>
                </div>
              <?php endif; ?>
              <div class="od-meta-row">
                <dt>Fulfillment</dt>
                <dd><?= $isDelivery ? 'Home delivery' : 'In-store pickup' ?></dd>
              </div>
              <?php if ($isDelivery): ?>
                <div class="od-meta-row">
                  <dt>Address</dt>
                  <dd><?= $fullAddress !== '' ? e($fullAddress) : '<span class="muted">Not provided</span>' ?></dd>
                </div>
              <?php endif; ?>
              <?php if (!empty($orderModal['notes'])): ?>
                <div class="od-meta-row">
                  <dt>Notes</dt>
                  <dd><?= e((string)$orderModal['notes']) ?></dd>
                </div>
              <?php endif; ?>
            </dl>
          </section>

          <section class="card od-info-card">
            <div class="od-info-card-head">
              <span class="od-info-icon" aria-hidden="true">
                <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round"><rect x="1" y="4" width="22" height="16" rx="2" ry="2"/><line x1="1" y1="10" x2="23" y2="10"/></svg>
              </span>
              <h4 class="od-section-title">Payment</h4>
            </div>
            <dl class="od-meta-list">
              <div class="od-meta-row">
                <dt>Method</dt>
                <dd><strong><?= e($m['payMethodLabel']) ?></strong></dd>
              </div>
              <div class="od-meta-row">
                <dt>Status</dt>
                <dd>
                  <span class="status <?= ($orderModal['payment_status'] ?? '') === 'completed' ? 'ok' : (($orderModal['payment_status'] ?? '') === 'refunded' ? 'info' : 'warn') ?>">
                    <?= e(ucfirst((string)($orderModal['payment_status'] ?? 'pending'))) ?>
                  </span>
                </dd>
              </div>
              <?php if (!empty($orderModal['collected_at'])): ?>
                <div class="od-meta-row">
                  <dt>Collected</dt>
                  <dd class="tabular"><?= e($formatModalDateTime((string)$orderModal['collected_at'])) ?></dd>
                </div>
              <?php endif; ?>
              <?php if (!empty($orderModal['refund_request_status'])): ?>
                <?php $modalRfSt = (string)$orderModal['refund_request_status']; ?>
                <div class="od-meta-row">
                  <dt>Refund</dt>
                  <dd>
                    <span class="status <?= $modalRfSt === 'approved' ? 'ok' : ($modalRfSt === 'rejected' ? 'err' : 'warn') ?>"><?= e(ucfirst($modalRfSt)) ?></span>
                  </dd>
                </div>
              <?php endif; ?>
            </dl>
          </section>
        </div>

        <!-- Section 4: Ordered Products & Totals -->
        <section class="card od-items-card">
          <div class="od-items-head">
            <h4 class="od-section-title">Items ordered</h4>
            <span class="caption muted tabular"><?= $modalItemCount ?> <?= $modalItemCount === 1 ? 'item' : 'items' ?></span>
          </div>
          <ul class="od-item-list">
            <?php foreach ($modalItems as $it):
              $qty = max(0, (int)($it['quantity'] ?? 0));
              $unitPrice = (float)($it['unit_price'] ?? 0.0);
              $lineTotal = $unitPrice * $qty;
              $imgUrl = \App\Controllers\ShopController::productImageUrl($it);
            ?>
              <li class="od-item-row">
                <div class="od-item-thumb">
                  <img src="<?= e($imgUrl) ?>" alt="<?= e((string)$it['product_name']) ?>" loading="lazy">
                </div>
                <div class="od-item-main">
                  <div class="od-item-name"><?= e((string)$it['product_name']) ?></div>
                  <div class="od-item-sub caption muted tabular">
                    <span>₱<?= number_format($unitPrice, 2) ?> &times; <?= $qty ?></span>
                  </div>
                </div>
                <div class="od-item-subtotal price tabular">₱<?= number_format($lineTotal, 2) ?></div>
              </li>
            <?php endforeach; ?>
          </ul>
          <div class="od-totals">
            <div class="od-total-row">
              <span class="muted">Product subtotal</span>
              <span class="tabular">₱<?= number_format($rSub, 2) ?></span>
            </div>
            <div class="od-total-row">
              <span class="muted">Delivery fee<?= $isPickup ? ' (Pickup)' : '' ?></span>
              <span class="tabular"><?= $rFee > 0 ? '₱' . number_format($rFee, 2) : ($isDelivery ? '₱0.00' : 'Free') ?></span>
            </div>
            <div class="od-total-row od-total-grand">
              <strong>Total</strong>
              <strong class="price tabular">₱<?= number_format((float)$orderModal['total_amount'], 2) ?></strong>
            </div>
          </div>
        </section>

        <!-- Section 5: Delivery Attempt History -->
        <?php if ($isDelivery): ?>
          <section class="card od-items-card">
            <div class="od-items-head">
              <h4 class="od-section-title">Delivery attempt history</h4>
              <span class="caption muted tabular"><?= count($recAttempts) ?> of <?= $recMaxAtt ?></span>
            </div>
            <?php if (!empty($recAttempts)): ?>
              <div class="table-wrap" style="border: 0; border-radius: 0;">
                <table>
                  <thead>
                    <tr>
                      <th>Attempt</th>
                      <th>Courier</th>
                      <th>Dispatched</th>
                      <th>Outcome</th>
                      <th>Details</th>
                    </tr>
                  </thead>
                  <tbody>
                    <?php foreach ($recAttempts as $att):
                      $attNum = (int)$att['attempt_number'];
                      $attOutcome = (string)$att['outcome'];
                      $attBadge = $attOutcome === 'completed' ? 'ok' : ($attOutcome === 'failed' ? 'err' : 'warn');
                      $attOutcomeLabel = match ($attOutcome) {
                          'in_progress' => 'In progress',
                          'completed' => 'Delivered',
                          'failed' => 'Failed',
                          default => ucwords(str_replace('_', ' ', $attOutcome)),
                      };
                    ?>
                      <tr>
                        <td class="tabular" style="white-space: nowrap;"><strong>Attempt <?= $attNum ?></strong></td>
                        <td><?= e((string)($att['courier_name'] ?? 'Courier')) ?></td>
                        <td class="caption muted tabular">
                          <?php if (!empty($att['dispatched_at'])):
                            $dispParts = $formatModalDateTimeParts((string)$att['dispatched_at']);
                          ?>
                            <div style="white-space: nowrap;"><?= e($dispParts['date']) ?></div>
                            <?php if ($dispParts['time'] !== ''): ?>
                              <div style="white-space: nowrap;"><?= e($dispParts['time']) ?></div>
                            <?php endif; ?>
                          <?php else: ?>
                            &mdash;
                          <?php endif; ?>
                        </td>
                        <td>
                          <span class="status <?= $attBadge ?>"><?= e($attOutcomeLabel) ?></span>
                          <?php if ($attOutcome === 'failed' && !empty($att['failed_at'])):
                            $outParts = $formatModalDateTimeParts((string)$att['failed_at']);
                          ?>
                            <div class="caption muted tabular" style="margin-top: 0.2rem;">
                              <div style="white-space: nowrap;"><?= e($outParts['date']) ?></div>
                              <?php if ($outParts['time'] !== ''): ?>
                                <div style="white-space: nowrap;"><?= e($outParts['time']) ?></div>
                              <?php endif; ?>
                            </div>
                          <?php elseif ($attOutcome === 'completed' && !empty($att['completed_at'])):
                            $outParts = $formatModalDateTimeParts((string)$att['completed_at']);
                          ?>
                            <div class="caption muted tabular" style="margin-top: 0.2rem;">
                              <div style="white-space: nowrap;"><?= e($outParts['date']) ?></div>
                              <?php if ($outParts['time'] !== ''): ?>
                                <div style="white-space: nowrap;"><?= e($outParts['time']) ?></div>
                              <?php endif; ?>
                            </div>
                          <?php endif; ?>
                        </td>
                        <td>
                          <?php if ($attOutcome === 'failed' && !empty($att['failure_reason'])): ?>
                            <div class="dlv-attempt-err"><?= e(\App\Services\DeliveryAttemptService::normalizeFailureReason((string)$att['failure_reason'])) ?></div>
                          <?php elseif ($attOutcome === 'completed'): ?>
                            <span class="caption muted">Delivered successfully</span>
                          <?php else: ?>
                            <span class="caption muted">Out for delivery</span>
                          <?php endif; ?>
                          <?php if ($attNum >= 2 && !empty($att['confirmed_items_match']) && !empty($att['confirmed_quantities_match']) && !empty($att['confirmed_no_damage'])): ?>
                            <div class="caption muted" style="margin-top: 0.2rem;">
                              Accuracy verified by <?= e((string)($att['confirmed_by_name'] ?? 'Courier')) ?>
                            </div>
                          <?php endif; ?>
                        </td>
                      </tr>
                    <?php endforeach; ?>
                  </tbody>
                </table>
              </div>
            <?php else: ?>
              <p class="caption muted" style="margin: 0.5rem 0 0;">No delivery attempts recorded yet.</p>
            <?php endif; ?>
          </section>
        <?php endif; ?>
      </div>
    </div>

    <?php if ($hasStatusAction || $hasCancelAction): ?>
      <div class="modal-foot ord-modal-footer-actions" aria-label="Order actions" style="display: flex; justify-content: flex-end; align-items: center; gap: 0.65rem; flex-wrap: wrap;">
        <?php if ($hasCancelAction): ?>
          <?php if (!empty($orderModal['can_cancel_unpaid'])): ?>
            <button type="button"
                    class="btn danger btn-sm"
                    data-modal-open="rec-cancel-order-modal-<?= $ordId ?>">
              Cancel Order
            </button>
          <?php elseif (!empty($orderModal['can_request_paid_cancellation'])): ?>
            <button type="button"
                    class="btn danger btn-sm"
                    data-modal-open="rec-cancel-refund-modal-<?= $ordId ?>">
              Cancel Order
            </button>
          <?php elseif (($orderModal['refund_request_status'] ?? '') === 'pending'): ?>
            <span class="caption muted" style="margin-right: auto;">Cancellation &amp; refund request pending Business Manager review.</span>
          <?php endif; ?>
        <?php endif; ?>

        <?php if ($isPickup): ?>
          <?php if ($st === 'pending'): ?>
            <form method="post" action="<?= e($ordersBaseUrl) ?>/<?= $ordId ?>/status" data-async-mutate data-async-target="receptionist-orders-results" data-async-pending="Confirming..." style="margin: 0;">
              <div class="async-form-errors" data-async-form-errors hidden></div>
              <?= \App\Core\CSRF::field() ?>
              <input type="hidden" name="status" value="confirmed">
              <button type="submit" class="btn primary btn-sm">Confirm Order</button>
            </form>
          <?php elseif ($st === 'confirmed'): ?>
            <form method="post" action="<?= e($ordersBaseUrl) ?>/<?= $ordId ?>/status" data-async-mutate data-async-target="receptionist-orders-results" data-async-pending="Updating..." style="margin: 0;">
              <div class="async-form-errors" data-async-form-errors hidden></div>
              <?= \App\Core\CSRF::field() ?>
              <input type="hidden" name="status" value="ready_for_pickup">
              <button type="submit" class="btn primary btn-sm">Mark Awaiting Customer</button>
            </form>
          <?php elseif ($st === 'ready_for_pickup'): ?>
            <form method="post" action="<?= e($ordersBaseUrl) ?>/<?= $ordId ?>/status" data-async-mutate data-async-target="receptionist-orders-results" data-async-pending="Completing..." class="dlv-complete-form" style="margin: 0; display: flex; align-items: center; gap: 0.75rem; flex-wrap: wrap;">
              <div class="async-form-errors" data-async-form-errors hidden></div>
              <?= \App\Core\CSRF::field() ?>
              <input type="hidden" name="status" value="completed">
              <?php if ($isPickupPendingCod): ?>
                <label class="dlv-check-row dlv-cod-confirm" style="margin: 0;">
                  <input type="checkbox" name="confirm_cod_collected" value="1">
                  <span>Confirm COD collected (₱<?= number_format((float)$orderModal['total_amount'], 2) ?>)</span>
                </label>
              <?php endif; ?>
              <button type="submit" class="btn primary btn-sm">Complete In-Store Pickup</button>
            </form>
          <?php elseif ($st === 'completed' && $isPickupPendingCod): ?>
            <form method="post" action="<?= e($ordersBaseUrl) ?>/<?= $ordId ?>/collect-cod" data-async-mutate data-async-target="receptionist-orders-results" data-async-pending="Confirming..." style="margin: 0;">
              <div class="async-form-errors" data-async-form-errors hidden></div>
              <?= \App\Core\CSRF::field() ?>
              <button type="submit" class="btn primary btn-sm">Confirm In-Store COD Collected (₱<?= number_format((float)$orderModal['total_amount'], 2) ?>)</button>
            </form>
          <?php elseif ($st === 'void'): ?>
            <form method="post"
                  action="<?= e($ordersBaseUrl) ?>/<?= $ordId ?>/remove-void"
                  data-async-mutate
                  data-async-target="receptionist-orders-results"
                  data-async-pending="Removing..."
                  data-confirm="Remove voided Order #ORD-<?= $ordId ?> from the interface?"
                  style="margin: 0;">
              <?= \App\Core\CSRF::field() ?>
              <div class="async-form-errors" data-async-form-errors hidden></div>
              <button type="submit" class="btn danger btn-sm">Remove from Interface</button>
            </form>
          <?php endif; ?>
        <?php else: ?>
          <?php if ($st === 'pending'): ?>
            <form method="post" action="<?= e($ordersBaseUrl) ?>/<?= $ordId ?>/delivery-status" data-async-mutate data-async-target="receptionist-orders-results" data-async-pending="Confirming..." style="margin: 0;">
              <div class="async-form-errors" data-async-form-errors hidden></div>
              <?= \App\Core\CSRF::field() ?>
              <input type="hidden" name="status" value="confirmed">
              <button type="submit" class="btn primary btn-sm">Confirm Order</button>
            </form>
          <?php elseif ($st === 'confirmed'): ?>
            <form method="post" action="<?= e($ordersBaseUrl) ?>/<?= $ordId ?>/delivery-status" data-async-mutate data-async-target="receptionist-orders-results" data-async-pending="Updating..." style="margin: 0;">
              <div class="async-form-errors" data-async-form-errors hidden></div>
              <?= \App\Core\CSRF::field() ?>
              <input type="hidden" name="status" value="out_for_delivery">
              <button type="submit" class="btn primary btn-sm">Mark Out for Delivery</button>
            </form>
          <?php elseif ($st === 'void'): ?>
            <form method="post"
                  action="<?= e($ordersBaseUrl) ?>/<?= $ordId ?>/remove-void"
                  data-async-mutate
                  data-async-target="receptionist-orders-results"
                  data-async-pending="Removing..."
                  data-confirm="Remove voided Order #ORD-<?= $ordId ?> from the interface?"
                  style="margin: 0;">
              <?= \App\Core\CSRF::field() ?>
              <div class="async-form-errors" data-async-form-errors hidden></div>
              <button type="submit" class="btn danger btn-sm">Remove from Interface</button>
            </form>
          <?php endif; ?>
        <?php endif; ?>
      </div>
    <?php endif; ?>
  </dialog>

  <?php if (!empty($orderModal['can_cancel_unpaid'])): ?>
    <dialog id="rec-cancel-order-modal-<?= $ordId ?>" class="modal" aria-labelledby="rec-cancel-order-title-<?= $ordId ?>">
      <div class="modal-head">
        <h3 id="rec-cancel-order-title-<?= $ordId ?>">Cancel Order #ORD-<?= $ordId ?></h3>
        <button type="button" class="btn ghost btn-sm" data-modal-close aria-label="Close dialog">&times;</button>
      </div>
      <div class="modal-body">
        <p class="caption muted" style="margin: 0 0 0.85rem;">
          Please provide a reason for cancelling this order. Reserved inventory (if any) will be released automatically.
        </p>
        <form method="post"
              action="<?= e($ordersBaseUrl) ?>/<?= $ordId ?>/cancel"
              data-async-mutate
              data-async-target="receptionist-orders-results"
              data-async-pending="Cancelling..."
              style="margin: 0;">
          <?= \App\Core\CSRF::field() ?>
          <div class="async-form-errors" data-async-form-errors hidden></div>
          <div class="field" style="margin-bottom: 1rem;">
            <label for="cancel-reason-<?= $ordId ?>" class="caption" style="display: block; margin-bottom: 0.25rem;">Cancellation Reason *</label>
            <textarea id="cancel-reason-<?= $ordId ?>" name="cancellation_reason" required maxlength="255" rows="3" placeholder="Enter reason for cancelling this order..." style="width: 100%;"></textarea>
          </div>
          <div class="row" style="gap: 0.5rem; justify-content: flex-end;">
            <button type="button" class="btn ghost btn-sm" data-modal-close>Keep Order</button>
            <button type="submit" class="btn danger btn-sm">Confirm Cancellation</button>
          </div>
        </form>
      </div>
    </dialog>
  <?php elseif (!empty($orderModal['can_request_paid_cancellation'])): ?>
    <dialog id="rec-cancel-refund-modal-<?= $ordId ?>" class="modal" aria-labelledby="rec-cancel-refund-title-<?= $ordId ?>">
      <div class="modal-head">
        <h3 id="rec-cancel-refund-title-<?= $ordId ?>">Cancel &amp; Request Refund — #ORD-<?= $ordId ?></h3>
        <button type="button" class="btn ghost btn-sm" data-modal-close aria-label="Close dialog">&times;</button>
      </div>
      <div class="modal-body">
        <p class="caption muted" style="margin: 0 0 0.85rem;">
          This order is already paid. Provide a required reason to submit a cancellation and refund request for Business Manager review.
        </p>
        <form method="post"
              action="<?= e($ordersBaseUrl) ?>/<?= $ordId ?>/cancel-refund-request"
              data-async-mutate
              data-async-target="receptionist-orders-results"
              data-async-pending="Submitting..."
              style="margin: 0;">
          <?= \App\Core\CSRF::field() ?>
          <div class="async-form-errors" data-async-form-errors hidden></div>
          <div class="field" style="margin-bottom: 1rem;">
            <label for="cancel-rf-reason-<?= $ordId ?>" class="caption" style="display: block; margin-bottom: 0.25rem;">Cancellation &amp; Refund Reason *</label>
            <textarea id="cancel-rf-reason-<?= $ordId ?>" name="cancellation_reason" required maxlength="500" rows="3" placeholder="Enter reason for cancellation &amp; refund request..." style="width: 100%;"></textarea>
          </div>
          <div class="row" style="gap: 0.5rem; justify-content: flex-end;">
            <button type="button" class="btn ghost btn-sm" data-modal-close>Keep Order</button>
            <button type="submit" class="btn danger btn-sm">Submit Cancellation Request</button>
          </div>
        </form>
      </div>
    </dialog>
  <?php endif; ?>
<?php endforeach; ?>
