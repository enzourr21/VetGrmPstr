<?php
$activeTab = $activeTab ?? 'queue';
$q = $searchQuery ?? '';
$isCourier = !empty($isCourier);
$todayDate = $todayDate ?? date('Y-m-d');
$orders = $orders ?? [];
$unremittedCodPayments = $unremittedCodPayments ?? [];
$courierRemittances = $courierRemittances ?? [];
$tabs = [
    'queue' => 'Dispatch Queue',
    'active' => 'My Deliveries',
    'history' => 'Delivery History',
];

$resolveDeliveryMeta = static function (array $row): array {
    $st = strtolower(trim((string)($row['order_status'] ?? '')));
    $attemptsList = is_array($row['delivery_attempts'] ?? null) ? $row['delivery_attempts'] : [];
    $attemptCount = (int)($row['attempt_count'] ?? count($attemptsList));
    $maxAttempts = max(1, (int)($row['max_attempts'] ?? 4));
    $displayAttempt = (int)($row['display_attempt_number'] ?? $attemptCount);
    $nextAttempt = $row['next_attempt_number'] ?? ($attemptCount < $maxAttempts ? $attemptCount + 1 : null);
    $remainingAttempts = (int)($row['remaining_attempts'] ?? max(0, $maxAttempts - $attemptCount));

    $statusLabel = match ($st) {
        'processing' => 'Ready for dispatch',
        'out_for_delivery' => 'Out for delivery',
        'completed' => 'Delivered',
        'delivery_failed' => 'Delivery failed',
        'confirmed' => 'Confirmed',
        'pending' => 'Pending',
        'cancelled' => 'Cancelled',
        default => ucwords(str_replace('_', ' ', $st)),
    };

    $badgeClass = match ($st) {
        'completed', 'confirmed' => 'ok',
        'processing' => 'info',
        'out_for_delivery', 'pending' => 'warn',
        'delivery_failed', 'cancelled' => 'err',
        default => 'neutral',
    };

    // Normalized, consistent attempt summary across table rows and detail modals
    if ($st === 'processing') {
        $attemptText = 'Not yet dispatched';
        $attemptSubtext = "0 of {$maxAttempts} attempts";
    } elseif ($st === 'out_for_delivery') {
        $activeNum = max(1, $displayAttempt);
        $attemptText = "Attempt {$activeNum} of {$maxAttempts}";
        $attemptSubtext = $activeNum === $maxAttempts ? 'Final attempt' : 'In transit';
    } elseif ($st === 'delivery_failed') {
        $failedNum = max(1, $attemptCount);
        $attemptText = "Attempt {$failedNum} of {$maxAttempts} failed";
        if (!empty($row['can_retry_now']) && $nextAttempt !== null) {
            $attemptSubtext = "Ready for Attempt {$nextAttempt}";
        } elseif (!empty($row['rescheduled_future']) && !empty($row['rescheduled_date'])) {
            $attemptSubtext = 'Rescheduled ' . date('M j, Y', strtotime((string)$row['rescheduled_date']));
        } elseif (!empty($row['awaiting_reschedule'])) {
            $attemptSubtext = 'Awaiting reschedule';
        } else {
            $attemptSubtext = "{$remainingAttempts} " . ($remainingAttempts === 1 ? 'retry' : 'retries') . ' remaining';
        }
    } elseif ($st === 'completed') {
        if ($displayAttempt > 0) {
            $attemptText = "Attempt {$displayAttempt} of {$maxAttempts}";
            $attemptSubtext = 'Completed';
        } else {
            $attemptText = 'Delivered';
            $attemptSubtext = '';
        }
    } else {
        $attemptText = $displayAttempt > 0 ? "Attempt {$displayAttempt} of {$maxAttempts}" : '—';
        $attemptSubtext = '';
    }

    $payMethodRaw = strtoupper(trim((string)($row['payment_method'] ?? '')));
    $payMethodLabel = match (strtolower(trim((string)($row['payment_method'] ?? '')))) {
        'cod', 'cash' => 'Cash on Delivery',
        'gcash' => 'GCash',
        'maya' => 'Maya',
        default => $payMethodRaw !== '' ? $payMethodRaw : 'Pending',
    };

    if (!empty($row['is_refunded'])) {
        $payBadgeText = 'Refunded';
        $payBadgeClass = 'err';
    } elseif (!empty($row['payment_status'])) {
        $pSt = strtolower((string)$row['payment_status']);
        $payBadgeText = ucfirst($pSt) . ' · ' . $payMethodLabel;
        $payBadgeClass = $pSt === 'completed' ? 'ok' : (!empty($row['payment_eligible']) ? 'warn' : 'err');
    } else {
        $payBadgeText = 'Unverified';
        $payBadgeClass = 'warn';
    }

    return [
        'st' => $st,
        'statusLabel' => $statusLabel,
        'badgeClass' => $badgeClass,
        'attemptsList' => $attemptsList,
        'attemptCount' => $attemptCount,
        'maxAttempts' => $maxAttempts,
        'displayAttempt' => $displayAttempt,
        'nextAttempt' => $nextAttempt,
        'remainingAttempts' => $remainingAttempts,
        'attemptText' => $attemptText,
        'attemptSubtext' => $attemptSubtext,
        'payMethodLabel' => $payMethodLabel,
        'payBadgeText' => $payBadgeText,
        'payBadgeClass' => $payBadgeClass,
    ];
};
?>
<?php if (empty($orders)): ?>
  <div class="dlv-empty">
    <p class="muted" style="margin: 0;">
      No delivery orders found in <strong><?= e($tabs[$activeTab] ?? 'this view') ?></strong>.
    </p>
  </div>
<?php else: ?>
  <div class="table-wrap dlv-table-wrap">
    <table class="dlv-table">
      <thead>
        <tr>
          <th>Order</th>
          <th>Customer</th>
          <th>Destination</th>
          <th>Payment</th>
          <th class="right">Total</th>
          <th>Status</th>
        </tr>
      </thead>
      <tbody>
        <?php foreach ($orders as $o):
          $ordId = (int)$o['order_id'];
          $m = $resolveDeliveryMeta($o);
          $orderDateTs = strtotime((string)$o['order_date']);
          $orderDateShort = $orderDateTs !== false ? date('M j, Y', $orderDateTs) : (string)$o['order_date'];
          $destLine2 = implode(', ', array_filter([$o['delivery_city'] ?? '', $o['delivery_province'] ?? '', $o['delivery_postal_code'] ?? '']));
        ?>
          <tr class="clickable-row order-table-row"
              data-modal-open="delivery-modal-<?= $ordId ?>"
              tabindex="0"
              aria-label="Open details for Order #ORD-<?= $ordId ?>">
            <td class="tabular">
              <div class="dlv-cell-primary">#ORD-<?= $ordId ?></div>
              <div class="caption muted"><?= e($orderDateShort) ?></div>
            </td>
            <td>
              <div class="dlv-cell-primary"><?= e((string)$o['customer_name']) ?></div>
              <div class="caption muted"><?= e($o['customer_phone'] ?: $o['customer_email'] ?: 'No contact') ?></div>
            </td>
            <td>
              <div class="dlv-dest-primary"><?= e((string)($o['delivery_address_line1'] ?? '')) ?></div>
              <?php if ($destLine2 !== ''): ?>
                <div class="caption muted"><?= e($destLine2) ?></div>
              <?php endif; ?>
            </td>
            <td>
              <span class="status <?= e($m['payBadgeClass']) ?>"><?= e($m['payBadgeText']) ?></span>
            </td>
            <td class="right price tabular">
              ₱<?= number_format((float)$o['total_amount'], 2) ?>
            </td>
            <td>
              <div class="dlv-status-cell">
                <span class="status <?= e($m['badgeClass']) ?>"><?= e($m['statusLabel']) ?></span>
                <div class="caption muted tabular dlv-attempt-meta">
                  <?= e($m['attemptText']) ?><?php if ($m['attemptSubtext'] !== ''): ?> &middot; <?= e($m['attemptSubtext']) ?><?php endif; ?>
                </div>
              </div>
            </td>
          </tr>
        <?php endforeach; ?>
      </tbody>
    </table>
  </div>
<?php endif; ?>

<?php if (!empty($isCourier) && ($activeTab ?? '') === 'history'): ?>
  <div class="dlv-remittance-stack">
    <section class="card dlv-remittance-card">
      <h3 class="od-section-title" style="margin-bottom: 0.75rem;">Unremitted Courier COD Collections</h3>
      <?php if (empty($unremittedCodPayments)): ?>
        <p class="caption muted" style="margin: 0;">All confirmed courier COD collections have been submitted for remittance.</p>
      <?php else: ?>
        <form method="post" action="/delivery/remittances" data-async-mutate data-async-target="delivery-orders-results" data-async-pending="Submitting..." style="margin: 0;">
          <div class="async-form-errors" data-async-form-errors hidden></div>
          <?= \App\Core\CSRF::field() ?>
          <div class="table-wrap" style="margin-bottom: 0.85rem;">
            <table>
              <thead>
                <tr>
                  <th>Include</th>
                  <th>Order</th>
                  <th>Customer</th>
                  <th>Collected (UTC)</th>
                  <th class="right">Collected</th>
                  <th class="right">Delivery fee</th>
                  <th class="right">Remittable</th>
                </tr>
              </thead>
              <tbody>
                <?php foreach ($unremittedCodPayments as $up): ?>
                  <tr>
                    <td><input type="checkbox" name="payment_ids[]" value="<?= (int)$up['payment_id'] ?>" checked></td>
                    <td class="tabular"><strong>#ORD-<?= (int)$up['order_id'] ?></strong></td>
                    <td><?= e((string)$up['customer_name']) ?></td>
                    <td class="caption muted tabular"><?= e((string)$up['collected_at']) ?></td>
                    <td class="right tabular">₱<?= number_format((float)$up['amount'], 2) ?></td>
                    <td class="right caption muted tabular">₱<?= number_format((float)($up['delivery_fee'] ?? 0), 2) ?></td>
                    <td class="right price tabular">
                      <?= $up['subtotal_amount'] !== null ? '₱' . number_format((float)$up['subtotal_amount'], 2) : 'Invalid' ?>
                    </td>
                  </tr>
                <?php endforeach; ?>
              </tbody>
            </table>
          </div>
          <div class="dlv-inline-form-row">
            <input type="text" name="notes" maxlength="500" placeholder="Optional remittance batch notes" class="dlv-text-input">
            <button type="submit" class="btn primary btn-sm">Submit COD Remittance Batch</button>
          </div>
        </form>
      <?php endif; ?>
    </section>

    <?php if (!empty($courierRemittances)): ?>
      <section class="card dlv-remittance-card">
        <h3 class="od-section-title" style="margin-bottom: 0.75rem;">Submitted COD Remittance Batches</h3>
        <div class="table-wrap">
          <table>
            <thead>
              <tr>
                <th>Reference</th>
                <th>Submitted (UTC)</th>
                <th class="right">Orders</th>
                <th class="right">Total Remitted</th>
                <th>Status</th>
              </tr>
            </thead>
            <tbody>
              <?php foreach ($courierRemittances as $rmt): ?>
                <tr>
                  <td class="tabular"><strong><?= e((string)$rmt['remittance_reference']) ?></strong></td>
                  <td class="caption muted tabular"><?= e((string)$rmt['submitted_at']) ?></td>
                  <td class="right tabular"><?= (int)$rmt['payment_count'] ?></td>
                  <td class="right price tabular">₱<?= number_format((float)$rmt['remitted_total'], 2) ?></td>
                  <td><span class="status info"><?= e(ucfirst((string)$rmt['remittance_status'])) ?></span></td>
                </tr>
              <?php endforeach; ?>
            </tbody>
          </table>
        </div>
      </section>
    <?php endif; ?>
  </div>
<?php endif; ?>

<?php
$ordersForModals = $orders;
if (!empty($selectedOrder)) {
    $found = false;
    foreach ($ordersForModals as $m) {
        if ((int)$m['order_id'] === (int)$selectedOrder['order_id']) {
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
  $m = $resolveDeliveryMeta($orderModal);
  $st = $m['st'];
  $attemptsList = $m['attemptsList'];
  $attemptCount = $m['attemptCount'];
  $maxAttempts = $m['maxAttempts'];
  $displayAttempt = $m['displayAttempt'];
  $nextAttempt = $m['nextAttempt'];
  $remainingAttempts = $m['remainingAttempts'];
  $isFinalAttemptActive = !empty($orderModal['is_final_attempt_active']);
  $isNextAttemptFinal = !empty($orderModal['is_next_attempt_final']);
  $awaitingReschedule = !empty($orderModal['awaiting_reschedule']);
  $rescheduledFuture = !empty($orderModal['rescheduled_future']);

  $canDispatch = $isCourier
      && $st === 'processing'
      && !empty($orderModal['payment_eligible'])
      && $attemptCount === 0;
  $canRetryDispatch = $isCourier
      && $st === 'delivery_failed'
      && !empty($orderModal['can_retry_now'])
      && !empty($orderModal['payment_eligible']);
  $assignedEmpId = (int)($orderModal['delivery_employee_id'] ?? 0);
  $canCompleteOrFail = $isCourier
      && $st === 'out_for_delivery'
      && ($assignedEmpId === (int)($empId ?? 0) || $assignedEmpId === 0 || !empty($isSuper));
  $isPendingCod = empty($orderModal['is_refunded'])
      && in_array(strtolower(trim((string)($orderModal['payment_method'] ?? ''))), ['cod', 'cash'], true)
      && (string)($orderModal['payment_status'] ?? '') === 'pending';

  $orderDateTs = strtotime((string)$orderModal['order_date']);
  $orderDateLabel = $orderDateTs !== false ? date('M j, Y · g:i A', $orderDateTs) : (string)$orderModal['order_date'];

  $fullAddress = implode(', ', array_filter([
      $orderModal['delivery_address_line1'] ?? '',
      $orderModal['delivery_address_line2'] ?? '',
      $orderModal['delivery_city'] ?? '',
      $orderModal['delivery_province'] ?? '',
      $orderModal['delivery_postal_code'] ?? '',
  ]));

  $dFee = (float)($orderModal['delivery_fee'] ?? 0.0);
  $dSub = isset($orderModal['subtotal_amount']) && $orderModal['subtotal_amount'] !== null
      ? (float)$orderModal['subtotal_amount']
      : max(0.0, (float)$orderModal['total_amount'] - $dFee);

  $modalItems = $orderModal['items'] ?? [];
  $modalItemCount = 0;
  foreach ($modalItems as $it) {
      $modalItemCount += max(0, (int)($it['quantity'] ?? 0));
  }
?>
  <dialog class="modal modal-detail-sheet dlv-modal" id="delivery-modal-<?= $ordId ?>" data-open-on-load="<?= $isAutoOpen ?>" aria-labelledby="delivery-modal-title-<?= $ordId ?>">
    <div class="modal-head">
      <div>
        <h3 id="delivery-modal-title-<?= $ordId ?>">Order #ORD-<?= $ordId ?></h3>
      </div>
      <button type="button" class="btn ghost btn-sm" data-modal-close aria-label="Close dialog">&times;</button>
    </div>

    <div class="modal-body">
      <div class="od-page od-page-modal">
        <p class="muted tabular od-modal-meta">Placed <?= e($orderDateLabel) ?></p>

        <!-- Section 1: Delivery Status & Progress -->
        <section class="card od-progress-card">
          <div class="od-progress-head" style="margin-bottom: 0;">
            <div class="od-progress-title-row">
              <h4 class="od-section-title">Delivery status</h4>
              <span class="status <?= e($m['badgeClass']) ?> od-status-pill"><?= e($m['statusLabel']) ?></span>
            </div>
            <div class="dlv-status-meta-row tabular">
              <span><strong><?= e($m['attemptText']) ?></strong><?php if ($m['attemptSubtext'] !== ''): ?> &middot; <?= e($m['attemptSubtext']) ?><?php endif; ?></span>
              <?php if (!empty($orderModal['delivery_employee_name'])): ?>
                <span>&middot; <?= $st === 'out_for_delivery' ? 'Courier:' : 'Last courier:' ?> <strong><?= e((string)$orderModal['delivery_employee_name']) ?></strong></span>
              <?php endif; ?>
              <?php if (!empty($orderModal['rescheduled_date'])): ?>
                <span>&middot; Scheduled (PH): <strong><?= date('M j, Y', strtotime((string)$orderModal['rescheduled_date'])) ?></strong></span>
              <?php endif; ?>
            </div>
          </div>

          <?php if ($st === 'delivery_failed'): ?>
            <div class="dlv-attempt-summary" role="status">
              <div class="dlv-attempt-summary-grid">
                <div>
                  <span class="dlv-attempt-summary-label">Last attempt</span>
                  <div class="dlv-attempt-summary-val tabular">
                    Attempt <?= max(1, $attemptCount) ?> of <?= $maxAttempts ?>
                  </div>
                </div>
                <div>
                  <span class="dlv-attempt-summary-label">Reason</span>
                  <div class="dlv-attempt-summary-val"><?= e(\App\Services\DeliveryAttemptService::normalizeFailureReason($orderModal['delivery_failure_reason'] ?? null)) ?></div>
                </div>
                <?php if (!empty($orderModal['delivery_failed_at'])): ?>
                  <div>
                    <span class="dlv-attempt-summary-label">Recorded</span>
                    <div class="dlv-attempt-summary-val tabular"><?= e((string)$orderModal['delivery_failed_at']) ?> UTC</div>
                  </div>
                <?php endif; ?>
              </div>
              <p class="caption muted" style="margin: 0.55rem 0 0;">Orders are automatically marked Void if Attempt <?= $maxAttempts ?> fails.</p>
            </div>
          <?php endif; ?>
        </section>

        <!-- Section 2: Courier Actions (Directly Accessible) -->
        <?php if ($isCourier): ?>
          <section class="card dlv-actions-card" aria-label="Courier actions">
            <h4 class="od-section-title" style="margin-bottom: 0.85rem;">Delivery actions</h4>

            <?php if ($st === 'processing'): ?>
              <?php if ($canDispatch): ?>
                <form method="post" action="/delivery/orders/<?= $ordId ?>/dispatch" data-async-mutate data-async-target="delivery-orders-results" data-async-pending="Dispatching..." style="margin: 0;">
                  <div class="async-form-errors" data-async-form-errors hidden></div>
                  <?= \App\Core\CSRF::field() ?>
                  <button type="submit" class="btn primary btn-sm">Claim &amp; Dispatch Delivery</button>
                </form>
              <?php else: ?>
                <p class="caption dlv-blocked-msg">
                  <?= !empty($orderModal['payment_ineligible_reason']) ? e((string)$orderModal['payment_ineligible_reason']) : 'This order is not currently eligible for dispatch.' ?>
                </p>
              <?php endif; ?>

            <?php elseif ($st === 'delivery_failed'): ?>
              <?php if ($canRetryDispatch && $nextAttempt !== null): ?>
                <form method="post" action="/delivery/orders/<?= $ordId ?>/redispatch" data-async-mutate data-async-target="delivery-orders-results" data-async-pending="Re-dispatching..." class="dlv-action-stack" data-dlv-redispatch-form>
                  <div class="async-form-errors" data-async-form-errors hidden></div>
                  <?= \App\Core\CSRF::field() ?>

                  <div data-dlv-redispatch-trigger>
                    <button type="button" class="btn primary btn-sm" data-dlv-open-redispatch>
                      Re-Dispatch Delivery
                    </button>
                  </div>

                  <div class="dlv-action-stack" data-dlv-redispatch-panel hidden>
                    <div>
                      <div class="dlv-action-subhead">Re-Dispatch Delivery &mdash; Attempt <?= (int)$nextAttempt ?> of <?= $maxAttempts ?></div>
                      <p class="caption muted" style="margin: 0.2rem 0 0;">Confirm all three order-accuracy checks below before confirming re-dispatch.</p>
                    </div>

                    <?php if ($isNextAttemptFinal): ?>
                      <div class="od-alert od-alert-err" role="status">
                        <div class="od-alert-body">
                          <strong>Final Attempt Notice (Attempt <?= $maxAttempts ?> of <?= $maxAttempts ?>)</strong>
                          <p class="od-alert-sub">A fourth failed delivery attempt will automatically mark this order Void.</p>
                        </div>
                      </div>
                    <?php endif; ?>

                    <div class="dlv-checklist">
                      <div class="dlv-checklist-title">Pre-dispatch accuracy checks <span class="dlv-req">*</span></div>
                      <label for="chk-items-<?= $ordId ?>" class="dlv-check-row">
                        <input type="checkbox" id="chk-items-<?= $ordId ?>" name="confirm_items_match" value="1" required>
                        <span>Items physically packed exactly match the ordered products below.</span>
                      </label>
                      <label for="chk-qty-<?= $ordId ?>" class="dlv-check-row">
                        <input type="checkbox" id="chk-qty-<?= $ordId ?>" name="confirm_quantities_match" value="1" required>
                        <span>Quantities for every line item exactly match the order.</span>
                      </label>
                      <label for="chk-dmg-<?= $ordId ?>" class="dlv-check-row">
                        <input type="checkbox" id="chk-dmg-<?= $ordId ?>" name="confirm_no_damage" value="1" required>
                        <span>No items are damaged, opened, expired, or defective.</span>
                      </label>
                    </div>

                    <div class="dlv-inline-form-row">
                      <button type="submit" class="btn primary btn-sm" data-dlv-confirm-redispatch disabled>Confirm &amp; Re-Dispatch</button>
                      <button type="button" class="btn ghost btn-sm" data-dlv-cancel-redispatch>Cancel</button>
                    </div>
                  </div>
                </form>
              <?php else: ?>
                <p class="caption dlv-blocked-msg">
                  <?php if ($attemptCount >= $maxAttempts): ?>
                    Maximum <?= $maxAttempts ?> delivery attempts reached. No further retries are permitted.
                  <?php elseif (empty($orderModal['payment_eligible'])): ?>
                    <?= e((string)($orderModal['payment_ineligible_reason'] ?? 'Order payment state is not eligible for re-dispatch.')) ?>
                  <?php else: ?>
                    Re-dispatch is currently unavailable for this order.
                  <?php endif; ?>
                </p>
              <?php endif; ?>

            <?php elseif ($canCompleteOrFail): ?>
              <div class="dlv-action-stack">
                <form method="post" action="/delivery/orders/<?= $ordId ?>/complete" data-async-mutate data-async-target="delivery-orders-results" data-async-pending="Completing..." class="dlv-complete-form">
                  <div class="async-form-errors" data-async-form-errors hidden></div>
                  <?= \App\Core\CSRF::field() ?>
                  <?php if ($isPendingCod): ?>
                    <label class="dlv-check-row dlv-cod-confirm">
                      <input type="checkbox" name="confirm_cod_collected" value="1" required>
                      <span>Confirm COD cash collected from customer (₱<?= number_format((float)$orderModal['total_amount'], 2) ?>) <span class="dlv-req">*</span></span>
                    </label>
                  <?php endif; ?>
                  <div class="dlv-inline-form-row">
                    <button type="submit" class="btn primary btn-sm">Mark Delivered (Completed)</button>
                    <button type="button"
                            class="btn danger btn-sm"
                            data-dlv-open-fail-modal
                            data-order-id="<?= $ordId ?>"
                            data-fail-attempt="<?= max(1, $displayAttempt) ?>"
                            data-fail-max="<?= $maxAttempts ?>"
                            data-fail-final="<?= $isFinalAttemptActive ? '1' : '0' ?>">
                      Mark Delivery Failed
                    </button>
                  </div>
                </form>
              </div>

            <?php elseif ($st === 'completed'): ?>
              <div class="dlv-completed-row">
                <span class="status ok">Delivery completed</span>
                <?php if ($isPendingCod): ?>
                  <form method="post" action="/delivery/orders/<?= $ordId ?>/collect-cod" data-async-mutate data-async-target="delivery-orders-results" data-async-pending="Confirming COD..." style="margin: 0;">
                    <div class="async-form-errors" data-async-form-errors hidden></div>
                    <?= \App\Core\CSRF::field() ?>
                    <button type="submit" class="btn primary btn-sm">Confirm COD Cash Collected (₱<?= number_format((float)$orderModal['total_amount'], 2) ?>)</button>
                  </form>
                <?php endif; ?>
              </div>
            <?php else: ?>
              <p class="caption muted" style="margin: 0;">No courier actions available for this order.</p>
            <?php endif; ?>
          </section>
        <?php else: ?>
          <section class="card dlv-actions-card" aria-label="Read-only oversight notice">
            <p class="caption muted" style="margin: 0;">
              <strong>Read-only oversight view:</strong> Sign in with an active Pet Store Delivery Personnel account to perform courier actions on this order.
            </p>
          </section>
        <?php endif; ?>

        <!-- Section 3: Customer & Destination + Payment -->
        <div class="od-info-grid">
          <section class="card od-info-card">
            <div class="od-info-card-head">
              <span class="od-info-icon" aria-hidden="true">
                <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round"><rect x="1" y="3" width="15" height="13"/><polygon points="16 8 20 8 23 11 23 16 16 16 16 8"/><circle cx="5.5" cy="18.5" r="2.5"/><circle cx="18.5" cy="18.5" r="2.5"/></svg>
              </span>
              <h4 class="od-section-title">Customer &amp; destination</h4>
            </div>
            <dl class="od-meta-list">
              <div class="od-meta-row">
                <dt>Recipient</dt>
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
                <dt>Address</dt>
                <dd><?= $fullAddress !== '' ? e($fullAddress) : '<span class="muted">Not provided</span>' ?></dd>
              </div>
              <?php if (!empty($orderModal['notes'])): ?>
                <div class="od-meta-row">
                  <dt>Delivery notes</dt>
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
              <?php if (!empty($orderModal['is_refunded'])): ?>
                <div class="od-meta-row">
                  <dt>Status</dt>
                  <dd><span class="status err">Refunded (Ineligible)</span></dd>
                </div>
              <?php elseif (!empty($orderModal['payment_status'])): ?>
                <div class="od-meta-row">
                  <dt>Method</dt>
                  <dd><strong><?= e($m['payMethodLabel']) ?></strong></dd>
                </div>
                <div class="od-meta-row">
                  <dt>Status</dt>
                  <dd><span class="status <?= !empty($orderModal['payment_eligible']) ? ((string)$orderModal['payment_status'] === 'completed' ? 'ok' : 'warn') : 'err' ?>"><?= e(ucfirst((string)$orderModal['payment_status'])) ?></span></dd>
                </div>
                <?php if (!empty($orderModal['collection_channel'])): ?>
                  <div class="od-meta-row">
                    <dt>Collection</dt>
                    <dd class="tabular">
                      <?= e(str_replace('_', ' ', ucfirst((string)$orderModal['collection_channel']))) ?>
                      <?php if (!empty($orderModal['collected_at'])): ?>
                        <span class="caption muted">(<?= e((string)$orderModal['collected_at']) ?> UTC)</span>
                      <?php endif; ?>
                    </dd>
                  </div>
                <?php endif; ?>
                <?php if (!empty($orderModal['active_remittance_reference'])): ?>
                  <div class="od-meta-row">
                    <dt>Remittance</dt>
                    <dd class="tabular">
                      <strong><?= e((string)$orderModal['active_remittance_reference']) ?></strong>
                      <span class="caption muted">(<?= e(ucfirst((string)($orderModal['active_remittance_status'] ?? 'submitted'))) ?>)</span>
                    </dd>
                  </div>
                <?php endif; ?>
              <?php else: ?>
                <div class="od-meta-row">
                  <dt>Status</dt>
                  <dd><span class="status warn">No payment record</span></dd>
                </div>
                <p class="od-payment-note muted">Blocked until payment or COD is verified.</p>
              <?php endif; ?>
            </dl>
          </section>
        </div>

        <!-- Section 4: Ordered Items & Total -->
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
              $sku = trim((string)($it['sku'] ?? ''));
            ?>
              <li class="od-item-row">
                <div class="od-item-thumb">
                  <img src="<?= e($imgUrl) ?>" alt="<?= e((string)$it['product_name']) ?>" loading="lazy">
                </div>
                <div class="od-item-main">
                  <div class="od-item-name"><?= e((string)$it['product_name']) ?></div>
                  <div class="od-item-sub caption muted tabular">
                    <?php if ($sku !== ''): ?>
                      <span>SKU <?= e($sku) ?></span>
                      <span aria-hidden="true">&middot;</span>
                    <?php endif; ?>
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
              <span class="tabular">₱<?= number_format($dSub, 2) ?></span>
            </div>
            <div class="od-total-row">
              <span class="muted">Delivery fee</span>
              <span class="tabular">₱<?= number_format($dFee, 2) ?></span>
            </div>
            <div class="od-total-row od-total-grand">
              <strong>Total</strong>
              <strong class="price tabular">₱<?= number_format((float)$orderModal['total_amount'], 2) ?></strong>
            </div>
          </div>
        </section>

        <!-- Section 5: Delivery Attempt History -->
        <?php if (!empty($attemptsList)): ?>
          <section class="card od-items-card">
            <div class="od-items-head">
              <h4 class="od-section-title">Delivery attempt history</h4>
              <span class="caption muted tabular"><?= count($attemptsList) ?> of <?= $maxAttempts ?></span>
            </div>
            <div class="table-wrap" style="border: 0; border-radius: 0;">
              <table>
                <thead>
                  <tr>
                    <th>Attempt</th>
                    <th>Courier</th>
                    <th>Dispatched (UTC)</th>
                    <th>Outcome</th>
                    <th>Details</th>
                  </tr>
                </thead>
                <tbody>
                  <?php foreach ($attemptsList as $att):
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
                      <td><?= e((string)($att['courier_name'] ?? ('Employee #' . (int)$att['courier_employee_id']))) ?></td>
                      <td class="caption muted tabular"><?= !empty($att['dispatched_at']) ? e((string)$att['dispatched_at']) : 'Unknown (legacy)' ?></td>
                      <td>
                        <span class="status <?= $attBadge ?>"><?= e($attOutcomeLabel) ?></span>
                        <?php if ($attOutcome === 'failed' && !empty($att['failed_at'])): ?>
                          <div class="caption muted tabular"><?= e((string)$att['failed_at']) ?> UTC</div>
                        <?php elseif ($attOutcome === 'completed' && !empty($att['completed_at'])): ?>
                          <div class="caption muted tabular"><?= e((string)$att['completed_at']) ?> UTC</div>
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
                            Accuracy verified by <?= e((string)($att['confirmed_by_name'] ?? ('Employee #' . (int)($att['confirmed_by_employee_id'] ?? 0)))) ?>
                            <?php if (!empty($att['confirmed_at'])): ?>
                              <span class="tabular">(<?= e((string)$att['confirmed_at']) ?> UTC)</span>
                            <?php endif; ?>
                          </div>
                        <?php endif; ?>
                      </td>
                    </tr>
                  <?php endforeach; ?>
                </tbody>
              </table>
            </div>
          </section>
        <?php endif; ?>
      </div>
    </div>
  </dialog>
<?php endforeach; ?>
