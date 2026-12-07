<?php
$activeTab = $activeTab ?? 'all';
$statusFilter = $statusFilter ?? 'all';
$q = $searchQuery ?? '';
$orders = $orders ?? [];
$voidedOrders = $voidedOrders ?? [];
$canViewVoidedOrders = !empty($canViewVoidedOrders);
$canRemoveVoidedOrders = !empty($canRemoveVoidedOrders);
$tabs = [
    'all' => 'All Orders',
    'delivery' => 'Delivery Orders',
    'pickup' => 'Pickup Orders',
    'void' => 'Voided Orders',
];
?>
  <?php if (empty($orders)): ?>
    <div class="empty" style="padding: 3rem 1rem; text-align: center;">
      <p style="margin: 0; font-size: 1rem; color: var(--muted);">
        No orders found in <strong><?= e($tabs[$activeTab] ?? 'Orders') ?></strong> matching the specified criteria.
      </p>
    </div>
  <?php else: ?>
    <div style="overflow-x: auto; width: 100%;">
      <table style="width: 100%; border-collapse: collapse;">
        <thead>
          <tr style="border-bottom: 1px solid var(--line); text-align: left; background: var(--surface-raised);">
            <th style="padding: 0.75rem 1rem;">Order ID</th>
            <th style="padding: 0.75rem 1rem;">Customer</th>
            <th style="padding: 0.75rem 1rem;">Date &amp; Time</th>
            <th style="padding: 0.75rem 1rem;">Type</th>
            <th style="padding: 0.75rem 1rem; text-align: right;">Total Amount</th>
            <th style="padding: 0.75rem 1rem; text-align: center;">Status</th>
          </tr>
        </thead>
        <tbody>
          <?php foreach ($orders as $o): ?>
            <?php
            $st = (string)$o['order_status'];
            $badgeClass = 'neutral';
            if (in_array($st, ['completed', 'confirmed'], true)) {
                $badgeClass = 'ok';
            } elseif (in_array($st, ['ready_for_pickup', 'out_for_delivery', 'processing'], true)) {
                $badgeClass = 'info';
            } elseif ($st === 'pending') {
                $badgeClass = 'warn';
            } elseif (in_array($st, ['cancelled', 'delivery_failed', 'void'], true)) {
                $badgeClass = 'err';
            }
            $isDelivery = $o['fulfillment_method'] === 'delivery';
            ?>
            <tr style="border-bottom: 1px solid var(--line); cursor: pointer;"
                data-modal-open="order-modal-<?= (int)$o['order_id'] ?>"
                class="order-table-row clickable-row" tabindex="0" role="button">
              <td style="padding: 0.875rem 1rem; font-weight: 600; font-family: var(--font-mono, monospace);">
                #ORD-<?= (int)$o['order_id'] ?>
              </td>
              <td style="padding: 0.875rem 1rem;">
                <div style="font-weight: 500; color: var(--ink);">
                  <?= e($o['customer_name']) ?>
                </div>
                <div class="caption muted">
                  <?= e($o['customer_phone'] ?: $o['customer_email'] ?: 'No contact recorded') ?>
                </div>
              </td>
              <td style="padding: 0.875rem 1rem; white-space: nowrap;">
                <div><?= date('M j, Y', strtotime((string)$o['order_date'])) ?></div>
                <span class="caption muted"><?= date('g:i A', strtotime((string)$o['order_date'])) ?></span>
              </td>
              <td style="padding: 0.875rem 1rem;">
                <?php if ($isDelivery): ?>
                  <span class="meta-label">
                    🚚 Delivery
                  </span>
                <?php else: ?>
                  <span class="meta-label">
                    🛍️ Pickup
                  </span>
                <?php endif; ?>
              </td>
              <td style="padding: 0.875rem 1rem; text-align: right; font-weight: 700; color: var(--ink);">
                ₱<?= number_format((float)$o['total_amount'], 2) ?>
              </td>
              <td style="padding: 0.875rem 1rem; text-align: center;">
                <span class="status <?= $badgeClass ?>">
                  <?= e(ucwords(str_replace('_', ' ', $st))) ?>
                </span>
                <?php if ($isDelivery && !empty($o['display_attempt_number'])): ?>
                  <div class="caption muted" style="font-size: 0.75rem; margin-top: 0.2rem; font-weight: 600;">
                    Attempt <?= (int)$o['display_attempt_number'] ?> of <?= (int)($o['max_attempts'] ?? 4) ?>
                  </div>
                <?php endif; ?>
                <?php if ($st === 'delivery_failed' && !empty($o['rescheduled_date'])): ?>
                  <div class="caption muted" style="color: #0369a1; font-size: 0.75rem; margin-top: 0.15rem;">
                    Rescheduled: <?= date('M j', strtotime((string)$o['rescheduled_date'])) ?>
                  </div>
                <?php elseif ($st === 'delivery_failed'): ?>
                  <div class="caption muted" style="color: #b91c1c; font-size: 0.75rem; margin-top: 0.15rem;">
                    Needs Reschedule
                  </div>
                <?php endif; ?>
              </td>
            </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div>
  <?php endif; ?>

<!-- ======================================================== -->
<!-- ORDER DETAILS MODALS (One for each order or selected)    -->
<!-- ======================================================== -->
<?php
// Collect all orders that need modal dialogs rendered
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

<?php foreach ($ordersForModals as $orderModal): ?>
  <?php
  $ordId = (int)$orderModal['order_id'];
  $isAutoOpen = (!empty($selectedOrder) && (int)$selectedOrder['order_id'] === $ordId) ? 'true' : 'false';
  $st = (string)$orderModal['order_status'];
  $isDelivery = $orderModal['fulfillment_method'] === 'delivery';
  $isPickup = $orderModal['fulfillment_method'] === 'pickup';
  ?>
  <dialog class="modal modal-wide" id="order-modal-<?= $ordId ?>" data-open-on-load="<?= $isAutoOpen ?>" aria-labelledby="modal-title-<?= $ordId ?>">
    <div class="modal-head">
      <div>
        <h3 id="modal-title-<?= $ordId ?>" style="margin: 0; font-size: 1.25rem;">
          Order #ORD-<?= $ordId ?> Details
        </h3>
        <span class="caption muted">Placed on <?= date('M j, Y g:i A', strtotime((string)$orderModal['order_date'])) ?></span>
      </div>
      <button type="button" class="btn ghost btn-sm" data-modal-close aria-label="Close dialog">&times;</button>
    </div>
    <div class="modal-body" style="padding: 1.5rem;">

      <!-- Top Summary Grid: Customer Info, Fulfillment, Status -->
      <div class="grid grid-3" style="gap: 1rem; margin-bottom: 1.5rem;">
        <!-- Customer Info -->
        <div style="background: var(--color-bg-subtle, #f9fafb); padding: 1rem; border-radius: 8px; border: 1px solid var(--color-border, #e5e7eb);">
          <span class="caption muted" style="font-weight: 600; text-transform: uppercase;">Customer</span>
          <div style="font-weight: 600; font-size: 1rem; margin-top: 0.25rem; color: var(--color-text, #111827);">
            <?= e($orderModal['customer_name']) ?>
          </div>
          <div class="caption muted" style="margin-top: 0.25rem;">Customer ID: #<?= (int)$orderModal['customer_id'] ?></div>
          <?php if (!empty($orderModal['customer_phone'])): ?>
            <div class="caption" style="margin-top: 0.25rem;">📞 <?= e($orderModal['customer_phone']) ?></div>
          <?php endif; ?>
          <?php if (!empty($orderModal['customer_email'])): ?>
            <div class="caption" style="margin-top: 0.25rem;">✉️ <?= e($orderModal['customer_email']) ?></div>
          <?php endif; ?>
        </div>

        <!-- Fulfillment & Payment Info -->
        <div style="background: var(--color-bg-subtle, #f9fafb); padding: 1rem; border-radius: 8px; border: 1px solid var(--color-border, #e5e7eb);">
          <span class="caption muted" style="font-weight: 600; text-transform: uppercase;">Fulfillment &amp; Payment</span>
          <div style="font-weight: 600; font-size: 1rem; margin-top: 0.25rem;">
            <?= $isDelivery ? '🚚 Home Delivery' : '🛍️ In-Store Pickup' ?>
          </div>
          <div class="caption muted" style="margin-top: 0.25rem;">
            Method: <?= e($orderModal['payment_method'] ?? 'Pending') ?>
          </div>
          <div class="caption" style="margin-top: 0.25rem;">
            Payment Status:
            <span class="status <?= ($orderModal['payment_status'] ?? '') === 'completed' ? 'ok' : 'warn' ?>">
              <?= e(ucfirst($orderModal['payment_status'] ?? 'pending')) ?>
            </span>
          </div>
          <?php if (!empty($orderModal['collection_channel'])): ?>
            <div class="caption muted" style="margin-top: 0.25rem;">
              Collected via <strong><?= e((string)$orderModal['collection_channel']) ?></strong>
              <?php if (!empty($orderModal['collected_at'])): ?>
                (<?= e((string)$orderModal['collected_at']) ?> UTC)
              <?php endif; ?>
            </div>
          <?php endif; ?>
          <?php if (!empty($orderModal['refund_request_status'])): ?>
            <?php $modalRfSt = (string)$orderModal['refund_request_status']; ?>
            <div class="caption" style="margin-top: 0.35rem;">
              Refund Status:
              <span class="status <?= $modalRfSt === 'approved' ? 'ok' : ($modalRfSt === 'rejected' ? 'err' : 'warn') ?>">
                <?= e(ucfirst($modalRfSt)) ?>
              </span>
              <?php if (!empty($orderModal['refund_reference'])): ?>
                <span class="muted">(<?= e((string)$orderModal['refund_reference']) ?>)</span>
              <?php endif; ?>
            </div>
          <?php endif; ?>
        </div>

        <!-- Status Card -->
        <div style="background: var(--color-bg-subtle, #f9fafb); padding: 1rem; border-radius: 8px; border: 1px solid var(--color-border, #e5e7eb);">
          <span class="caption muted" style="font-weight: 600; text-transform: uppercase;">Current Status</span>
          <div style="margin-top: 0.25rem;">
            <span class="status <?= in_array($st, ['completed', 'confirmed'], true) ? 'ok' : (in_array($st, ['delivery_failed', 'cancelled', 'void'], true) ? 'err' : 'info') ?>">
              <?= e(ucwords(str_replace('_', ' ', $st))) ?>
            </span>
          </div>
          <?php if ($isDelivery && !empty($orderModal['display_attempt_number'])): ?>
            <div class="caption" style="margin-top: 0.35rem; font-weight: 600;">
              Attempt <?= (int)$orderModal['display_attempt_number'] ?> of <?= (int)($orderModal['max_attempts'] ?? 4) ?>
            </div>
          <?php elseif ($isDelivery && $st === 'processing'): ?>
            <div class="caption muted" style="margin-top: 0.35rem;">
              Not Dispatched (Attempt 0 of <?= (int)($orderModal['max_attempts'] ?? 4) ?>)
            </div>
          <?php endif; ?>
          <?php if ($isDelivery && !empty($orderModal['delivery_employee_name'])): ?>
            <div class="caption muted" style="margin-top: 0.4rem;">
              Assigned Courier: <strong><?= e($orderModal['delivery_employee_name']) ?></strong>
            </div>
          <?php endif; ?>
        </div>
      </div>

      <?php if ($st === 'cancelled'): ?>
        <?php $cxlRec = $orderModal['cancellation_record'] ?? null; ?>
        <div style="background: #fef2f2; border: 1px solid #fecaca; border-radius: 8px; padding: 1rem 1.25rem; margin-bottom: 1.5rem;">
          <h4 style="margin: 0 0 0.4rem 0; font-size: 0.95rem; color: #991b1b;">Cancellation Record (Read-Only)</h4>
          <?php if ($cxlRec): ?>
            <div class="caption" style="color: #7f1d1d; line-height: 1.5;">
              <strong>Reason:</strong> <?= e((string)$cxlRec['cancellation_reason']) ?><br>
              <strong>Cancelled By:</strong> <?= e((string)$cxlRec['cancelled_by_name']) ?>
              <?php if (!empty($cxlRec['cancelled_by_email'])): ?> (<?= e((string)$cxlRec['cancelled_by_email']) ?>)<?php endif; ?>
              &middot; <strong>Timestamp (UTC):</strong> <?= e((string)$cxlRec['cancelled_at']) ?>
            </div>
          <?php else: ?>
            <div class="caption muted">This order has been cancelled and is preserved as a read-only historical record.</div>
          <?php endif; ?>
          <div class="caption muted" style="margin-top: 0.35rem;">Cancelled orders cannot be reopened or restored. A new purchase requires creating a new order.</div>
        </div>
      <?php endif; ?>

      <!-- Delivery Details / Failure Notice (for Delivery Orders) -->
      <?php if ($isDelivery): ?>
        <div style="background: #f0fdf4; border: 1px solid #bbf7d0; border-radius: 8px; padding: 1rem 1.25rem; margin-bottom: 1.5rem;">
          <h4 style="margin: 0 0 0.5rem 0; font-size: 0.95rem; color: #166534;">Delivery Address &amp; Instructions</h4>
          <p style="margin: 0; font-size: 0.9rem; color: #1e293b;">
            <?= e(implode(', ', array_filter([
                $orderModal['delivery_address_line1'] ?? '',
                $orderModal['delivery_address_line2'] ?? '',
                $orderModal['delivery_city'] ?? '',
                $orderModal['delivery_province'] ?? '',
                $orderModal['delivery_postal_code'] ?? '',
            ]))) ?>
          </p>
          <?php if (!empty($orderModal['notes'])): ?>
            <p class="caption muted" style="margin: 0.4rem 0 0 0;">
              <strong>Delivery Notes:</strong> <?= e($orderModal['notes']) ?>
            </p>
          <?php endif; ?>
        </div>

        <?php
        $recAttempts = $orderModal['delivery_attempts'] ?? [];
        $recAttCount = (int)($orderModal['attempt_count'] ?? count($recAttempts));
        $recMaxAtt = (int)($orderModal['max_attempts'] ?? 4);
        $recRemaining = (int)($orderModal['remaining_attempts'] ?? max(0, $recMaxAtt - $recAttCount));
        ?>
        <?php if ($st === 'delivery_failed'): ?>
          <div style="background: #fef2f2; border: 1px solid #fecaca; border-radius: 8px; padding: 1.25rem; margin-bottom: 1.5rem;">
            <div style="display: flex; align-items: center; gap: 0.5rem; margin-bottom: 0.5rem;">
              <span style="font-size: 1.25rem;" aria-hidden="true">⚠️</span>
              <h4 style="margin: 0; font-size: 1rem; color: #991b1b;">
                Recorded Delivery Failure Information (Attempt <?= $recAttCount ?> of <?= $recMaxAtt ?> &middot; <?= $recRemaining ?> remaining)
              </h4>
            </div>
            <div class="grid grid-2" style="gap: 0.75rem; font-size: 0.9rem;">
              <div>
                <span class="caption muted" style="display: block;">Failure Reason:</span>
                <strong style="color: #b91c1c;"><?= e($orderModal['delivery_failure_reason'] ?: 'Customer unavailable / unreachable') ?></strong>
              </div>
              <div>
                <span class="caption muted" style="display: block;">Failed At (UTC):</span>
                <span><?= !empty($orderModal['delivery_failed_at']) ? e((string)$orderModal['delivery_failed_at']) : 'Recorded by Courier' ?></span>
              </div>
            </div>

            <?php if (!empty($orderModal['rescheduled_date'])): ?>
              <div style="margin-top: 0.75rem; padding-top: 0.75rem; border-top: 1px dashed #fca5a5;">
                <span class="caption muted">Current Rescheduled Date (Asia/Manila):</span>
                <strong style="color: #0369a1;"> <?= date('l, F j, Y', strtotime((string)$orderModal['rescheduled_date'])) ?></strong>
                <p class="caption muted" style="margin: 0.2rem 0 0 0;">
                  Order status remains Delivery Failed until an active Delivery Personnel employee re-dispatches the order with 3-point accuracy confirmation.
                </p>
              </div>
            <?php endif; ?>

            <?php if ($recAttCount < $recMaxAtt): ?>
              <!-- Receptionist Coordination: Reschedule Form (Max 2 Calendar Days, Asia/Manila) -->
              <form method="post" action="/petstore/receptionist/orders/<?= $ordId ?>/reschedule" data-async-mutate data-async-target="receptionist-orders-results" data-async-pending="Updating..." style="margin-top: 1rem; padding-top: 1rem; border-top: 1px solid #fecaca;"><div class="async-form-errors" data-async-form-errors hidden></div>
                <?= \App\Core\CSRF::field() ?>
                <label for="resched-date-<?= $ordId ?>" class="caption" style="display: block; font-weight: 600; color: #991b1b; margin-bottom: 0.35rem;">
                  Coordinate Customer Rescheduling (Required before retry &middot; Max 2 calendar days, Asia/Manila):
                </label>
                <div style="display: flex; gap: 0.75rem; align-items: center; flex-wrap: wrap;">
                  <?php
                  $phTodayStr = (string)($todayDate ?? \App\Services\DeliveryAttemptService::philippineTodayDate());
                  $phTodayObj = \DateTimeImmutable::createFromFormat('!Y-m-d', $phTodayStr, new \DateTimeZone('Asia/Manila'))
                      ?: new \DateTimeImmutable('today', new \DateTimeZone('Asia/Manila'));
                  $maxReschedDate = $phTodayObj->modify('+2 days')->format('Y-m-d');
                  ?>
                  <input type="date"
                         id="resched-date-<?= $ordId ?>"
                         name="rescheduled_date"
                         min="<?= e($phTodayStr) ?>"
                         max="<?= e($maxReschedDate) ?>"
                         value="<?= e($orderModal['rescheduled_date'] ?? $phTodayStr) ?>"
                         required
                         style="padding: 0.45rem 0.65rem; border: 1px solid #fca5a5; border-radius: 6px; font-size: 0.9rem;">
                  <button type="submit" class="btn primary btn-sm">
                    Save Rescheduled Date
                  </button>
                </div>
                <p class="caption muted" style="margin: 0.4rem 0 0 0; font-size: 0.8rem;">
                  Business rule: Rescheduling is required before Delivery Personnel can re-dispatch (up to 2 calendar days in Asia/Manila). Failing Attempt <?= $recMaxAtt ?> of <?= $recMaxAtt ?> automatically voids the order.
                </p>
              </form>
            <?php else: ?>
              <p class="caption" style="margin: 0.75rem 0 0 0; color: #991b1b; font-weight: 600;">
                All <?= $recMaxAtt ?> delivery attempts have been exhausted; rescheduling is not permitted.
              </p>
            <?php endif; ?>
          </div>
        <?php endif; ?>

        <?php if (!empty($recAttempts)): ?>
          <h4 style="margin: 0 0 0.75rem 0; font-size: 1rem;">Delivery Attempt History (<?= count($recAttempts) ?> of <?= $recMaxAtt ?>)</h4>
          <div style="border: 1px solid var(--color-border, #e5e7eb); border-radius: 6px; overflow-x: auto; margin-bottom: 1.5rem;">
            <table style="width: 100%; border-collapse: collapse; font-size: 0.875rem;">
              <thead>
                <tr style="background: var(--color-bg-subtle, #f9fafb); border-bottom: 1px solid var(--color-border, #e5e7eb); text-align: left;">
                  <th style="padding: 0.55rem 0.75rem;">Attempt</th>
                  <th style="padding: 0.55rem 0.75rem;">Courier</th>
                  <th style="padding: 0.55rem 0.75rem;">Dispatched (UTC)</th>
                  <th style="padding: 0.55rem 0.75rem;">Outcome</th>
                  <th style="padding: 0.55rem 0.75rem;">Failure Reason / Confirmation</th>
                </tr>
              </thead>
              <tbody>
                <?php foreach ($recAttempts as $att): ?>
                  <?php
                  $attNum = (int)$att['attempt_number'];
                  $attOutcome = (string)$att['outcome'];
                  $attBadge = $attOutcome === 'completed' ? 'ok' : ($attOutcome === 'failed' ? 'err' : 'info');
                  ?>
                  <tr style="border-bottom: 1px solid var(--color-border, #f3f4f6);">
                    <td style="padding: 0.55rem 0.75rem; font-weight: 600; white-space: nowrap;">Attempt <?= $attNum ?> of <?= $recMaxAtt ?></td>
                    <td style="padding: 0.55rem 0.75rem;"><?= e((string)($att['courier_name'] ?? ('Employee #' . (int)$att['courier_employee_id']))) ?></td>
                    <td style="padding: 0.55rem 0.75rem;" class="caption muted"><?= !empty($att['dispatched_at']) ? e((string)$att['dispatched_at']) : 'Unknown (legacy)' ?></td>
                    <td style="padding: 0.55rem 0.75rem;">
                      <span class="status <?= $attBadge ?>"><?= e(ucwords(str_replace('_', ' ', $attOutcome))) ?></span>
                      <?php if ($attOutcome === 'failed' && !empty($att['failed_at'])): ?>
                        <div class="caption muted"><?= e((string)$att['failed_at']) ?> UTC</div>
                      <?php elseif ($attOutcome === 'completed' && !empty($att['completed_at'])): ?>
                        <div class="caption muted"><?= e((string)$att['completed_at']) ?> UTC</div>
                      <?php endif; ?>
                    </td>
                    <td style="padding: 0.55rem 0.75rem;">
                      <?php if ($attOutcome === 'failed' && !empty($att['failure_reason'])): ?>
                        <div style="color: #b91c1c;"><?= e((string)$att['failure_reason']) ?></div>
                      <?php elseif ($attOutcome === 'completed'): ?>
                        <span class="caption" style="color: #166534;">Delivered successfully</span>
                      <?php else: ?>
                        <span class="caption muted">In progress</span>
                      <?php endif; ?>
                      <?php if ($attNum >= 2 && !empty($att['confirmed_items_match']) && !empty($att['confirmed_quantities_match']) && !empty($att['confirmed_no_damage'])): ?>
                        <div class="caption muted">&#10003; Confirmed by <?= e((string)($att['confirmed_by_name'] ?? 'Courier')) ?></div>
                      <?php endif; ?>
                    </td>
                  </tr>
                <?php endforeach; ?>
              </tbody>
            </table>
          </div>
        <?php endif; ?>
      <?php endif; ?>

      <!-- Ordered Products Table -->
      <h4 style="margin: 0 0 0.75rem 0; font-size: 1rem;">Ordered Products</h4>
      <div style="border: 1px solid var(--color-border, #e5e7eb); border-radius: 6px; overflow: hidden; margin-bottom: 1.5rem;">
        <table style="width: 100%; border-collapse: collapse;">
          <thead>
            <tr style="background: var(--color-bg-subtle, #f9fafb); border-bottom: 1px solid var(--color-border, #e5e7eb); text-align: left;">
              <th style="padding: 0.6rem 0.75rem; font-size: 0.8rem; font-weight: 600;">Product</th>
              <th style="padding: 0.6rem 0.75rem; font-size: 0.8rem; font-weight: 600;">SKU</th>
              <th style="padding: 0.6rem 0.75rem; font-size: 0.8rem; font-weight: 600; text-align: center;">Qty</th>
              <th style="padding: 0.6rem 0.75rem; font-size: 0.8rem; font-weight: 600; text-align: right;">Unit Price</th>
              <th style="padding: 0.6rem 0.75rem; font-size: 0.8rem; font-weight: 600; text-align: right;">Line Total</th>
            </tr>
          </thead>
          <tbody>
            <?php foreach (($orderModal['items'] ?? []) as $it): ?>
              <?php $lTot = (float)$it['unit_price'] * (int)$it['quantity']; ?>
              <tr style="border-bottom: 1px solid var(--color-border, #f3f4f6);">
                <td style="padding: 0.65rem 0.75rem; font-weight: 500; color: var(--color-text, #111827);">
                  <?= e($it['product_name']) ?>
                </td>
                <td style="padding: 0.65rem 0.75rem; font-family: var(--font-mono, monospace); font-size: 0.85rem;" class="muted">
                  <?= e($it['sku'] ?: '—') ?>
                </td>
                <td style="padding: 0.65rem 0.75rem; text-align: center; font-weight: 600;">
                  <?= (int)$it['quantity'] ?>
                </td>
                <td style="padding: 0.65rem 0.75rem; text-align: right;">
                  ₱<?= number_format((float)$it['unit_price'], 2) ?>
                </td>
                <td style="padding: 0.65rem 0.75rem; text-align: right; font-weight: 600;">
                  ₱<?= number_format($lTot, 2) ?>
                </td>
              </tr>
            <?php endforeach; ?>
          </tbody>
          <tfoot>
            <?php
            $rFee = (float)($orderModal['delivery_fee'] ?? 0.0);
            $rSub = isset($orderModal['subtotal_amount']) && $orderModal['subtotal_amount'] !== null
                ? (float)$orderModal['subtotal_amount']
                : max(0.0, (float)$orderModal['total_amount'] - $rFee);
            ?>
            <tr style="background: var(--color-bg-subtle, #f9fafb); border-top: 1px solid var(--color-border, #e5e7eb);">
              <th colspan="4" style="padding: 0.5rem 1rem; text-align: right; font-weight: 500;">Product Subtotal:</th>
              <th style="padding: 0.5rem 1rem; text-align: right; font-weight: 500;">₱<?= number_format($rSub, 2) ?></th>
            </tr>
            <tr style="background: var(--color-bg-subtle, #f9fafb);">
              <th colspan="4" style="padding: 0.5rem 1rem; text-align: right; font-weight: 500;">Delivery Fee<?= $isPickup ? ' (Pickup)' : '' ?>:</th>
              <th style="padding: 0.5rem 1rem; text-align: right; font-weight: 500;">₱<?= number_format($rFee, 2) ?></th>
            </tr>
            <tr style="background: var(--color-bg-subtle, #f9fafb); border-top: 2px solid var(--color-border, #e5e7eb);">
              <th colspan="4" style="padding: 0.75rem 1rem; text-align: right; font-weight: 700; font-size: 0.95rem;">
                Total Cost:
              </th>
              <th style="padding: 0.75rem 1rem; text-align: right; font-weight: 700; font-size: 1.15rem; color: var(--color-primary, #047857);">
                ₱<?= number_format((float)$orderModal['total_amount'], 2) ?>
              </th>
            </tr>
          </tfoot>
        </table>
      </div>

      <!-- Receptionist Action Bar: Pickup Status Progression -->
      <?php if ($isPickup): ?>
        <div style="background: #f8fafc; border: 1px solid #e2e8f0; border-radius: 8px; padding: 1rem 1.25rem;">
          <h4 style="margin: 0 0 0.5rem 0; font-size: 0.95rem; color: #1e293b;">
            Pickup Order Status Management
          </h4>
          <p class="caption muted" style="margin: 0 0 0.75rem 0;">
            Follow the established in-store pickup flow: <code>Pending &rarr; Confirmed &rarr; Ready for Pickup &rarr; Completed</code>
          </p>

          <div style="display: flex; gap: 0.75rem; align-items: center; flex-wrap: wrap;">
            <?php
            $isPickupPendingCod = in_array(strtolower(trim((string)($orderModal['payment_method'] ?? ''))), ['cod', 'cash'], true)
                && (string)($orderModal['payment_status'] ?? '') === 'pending';
            ?>
            <?php if ($st === 'pending'): ?>
              <form method="post" action="/petstore/receptionist/orders/<?= $ordId ?>/status" data-async-mutate data-async-target="receptionist-orders-results" data-async-pending="Updating..." style="margin: 0;"><div class="async-form-errors" data-async-form-errors hidden></div>
                <?= \App\Core\CSRF::field() ?>
                <input type="hidden" name="status" value="confirmed">
                <button type="submit" class="btn primary btn-sm">
                  ✓ Confirm Order
                </button>
              </form>
            <?php elseif ($st === 'confirmed'): ?>
              <form method="post" action="/petstore/receptionist/orders/<?= $ordId ?>/status" data-async-mutate data-async-target="receptionist-orders-results" data-async-pending="Updating..." style="margin: 0;"><div class="async-form-errors" data-async-form-errors hidden></div>
                <?= \App\Core\CSRF::field() ?>
                <input type="hidden" name="status" value="ready_for_pickup">
                <button type="submit" class="btn primary btn-sm">
                  🛍️ Mark Ready for Pickup
                </button>
              </form>
            <?php elseif ($st === 'ready_for_pickup'): ?>
              <form method="post" action="/petstore/receptionist/orders/<?= $ordId ?>/status" data-async-mutate data-async-target="receptionist-orders-results" data-async-pending="Updating..." style="margin: 0; display: flex; flex-direction: column; gap: 0.55rem; align-items: flex-start;"><div class="async-form-errors" data-async-form-errors hidden></div>
                <?= \App\Core\CSRF::field() ?>
                <input type="hidden" name="status" value="completed">
                <?php if ($isPickupPendingCod): ?>
                  <label class="caption" style="display: flex; align-items: center; gap: 0.45rem; cursor: pointer; font-weight: 600;">
                    <input type="checkbox" name="confirm_cod_collected" value="1">
                    Confirm COD cash collected in-store at handover (₱<?= number_format((float)$orderModal['total_amount'], 2) ?>)
                  </label>
                <?php endif; ?>
                <button type="submit" class="btn primary btn-sm">
                  🎉 Complete In-Store Pickup
                </button>
              </form>
            <?php elseif ($st === 'completed'): ?>
              <span class="status ok">
                ✓ Order has been completed and released to customer.
              </span>
              <?php if ($isPickupPendingCod): ?>
                <form method="post" action="/petstore/receptionist/orders/<?= $ordId ?>/collect-cod" data-async-mutate data-async-target="receptionist-orders-results" data-async-pending="Updating..." style="margin: 0;"><div class="async-form-errors" data-async-form-errors hidden></div>
                  <?= \App\Core\CSRF::field() ?>
                  <button type="submit" class="btn primary btn-sm">💵 Confirm In-Store COD Collected (₱<?= number_format((float)$orderModal['total_amount'], 2) ?>)</button>
                </form>
              <?php endif; ?>
            <?php elseif ($st === 'void'): ?>
              <span class="status err">Voided Order</span>
              <form method="post"
                    action="/petstore/receptionist/orders/<?= $ordId ?>/remove-void"
                    data-async-mutate
                    data-async-target="receptionist-orders-results"
                    data-async-pending="Removing..."
                    data-confirm="Remove voided Order #ORD-<?= $ordId ?> from the interface? Database order, attempt history, and audit records will be preserved."
                    style="margin: 0; display: inline-block;">
                <?= \App\Core\CSRF::field() ?>
                <div class="async-form-errors" data-async-form-errors hidden></div>
                <button type="submit" class="btn danger btn-sm">Remove from Interface</button>
              </form>
            <?php else: ?>
              <span class="caption muted">No further pickup transitions available for status: <?= e($st) ?></span>
            <?php endif; ?>
          </div>
        </div>
      <?php else: ?>
        <!-- Receptionist Store-Side Delivery Confirmation & Preparation -->
        <div style="background: #f8fafc; border: 1px solid #e2e8f0; border-radius: 8px; padding: 1rem 1.25rem;">
          <h4 style="margin: 0 0 0.5rem 0; font-size: 0.95rem; color: #1e293b;">
            Delivery Store Confirmation &amp; Preparation
          </h4>
          <p class="caption muted" style="margin: 0 0 0.75rem 0;">
            Store workflow before courier dispatch: <code>Pending &rarr; Confirmed (FEFO Reserved) &rarr; Out for Delivery</code>. Confirmed orders with reserved stock transition directly to <code>Out for Delivery</code>.
          </p>

          <div style="display: flex; gap: 0.75rem; align-items: center; flex-wrap: wrap;">
            <?php if ($st === 'pending'): ?>
              <form method="post" action="/petstore/receptionist/orders/<?= $ordId ?>/delivery-status" data-async-mutate data-async-target="receptionist-orders-results" data-async-pending="Updating..." style="margin: 0;"><div class="async-form-errors" data-async-form-errors hidden></div>
                <?= \App\Core\CSRF::field() ?>
                <input type="hidden" name="status" value="confirmed">
                <button type="submit" class="btn primary btn-sm">
                  ✓ Confirm Delivery Order
                </button>
              </form>
            <?php elseif ($st === 'confirmed'): ?>
              <form method="post" action="/petstore/receptionist/orders/<?= $ordId ?>/delivery-status" data-async-mutate data-async-target="receptionist-orders-results" data-async-pending="Updating..." style="margin: 0;"><div class="async-form-errors" data-async-form-errors hidden></div>
                <?= \App\Core\CSRF::field() ?>
                <input type="hidden" name="status" value="out_for_delivery">
                <button type="submit" class="btn primary btn-sm">
                  🚚 Mark Out for Delivery
                </button>
              </form>
            <?php elseif ($st === 'processing'): ?>
              <span class="status info">
                ✓ Stock reserved &amp; prepared — ready in Delivery Personnel Dispatch Queue.
              </span>
            <?php elseif ($st === 'void'): ?>
              <span class="status err">Voided Order</span>
              <form method="post"
                    action="/petstore/receptionist/orders/<?= $ordId ?>/remove-void"
                    data-async-mutate
                    data-async-target="receptionist-orders-results"
                    data-async-pending="Removing..."
                    data-confirm="Remove voided Order #ORD-<?= $ordId ?> from the interface? Database order, attempt history, and audit records will be preserved."
                    style="margin: 0; display: inline-block;">
                <?= \App\Core\CSRF::field() ?>
                <div class="async-form-errors" data-async-form-errors hidden></div>
                <button type="submit" class="btn danger btn-sm">Remove from Interface</button>
              </form>
            <?php elseif ($st === 'completed'): ?>
              <span class="status ok">
                ✓ Delivery completed by Delivery Personnel.
              </span>
            <?php else: ?>
              <span class="caption muted">
                Courier dispatch and delivery outcomes are managed by Delivery Personnel (current status: <?= e(ucwords(str_replace('_', ' ', $st))) ?>).
              </span>
            <?php endif; ?>
          </div>
        </div>
      <?php endif; ?>


      <?php if ($st !== 'void'): ?>
        <div style="background: #fff7ed; border: 1px solid #fed7aa; border-radius: 8px; padding: 1rem 1.25rem; margin-top: 1rem;">
          <h4 style="margin: 0 0 0.45rem 0; font-size: 0.95rem; color: #9a3412;">Order Cancellation</h4>
          <?php if ($st === 'cancelled'): ?>
            <p class="caption muted" style="margin: 0;">This order is permanently cancelled and read-only. No reopen or restore action is permitted.</p>
          <?php elseif (!empty($orderModal['can_cancel_unpaid'])): ?>
            <p class="caption muted" style="margin: 0 0 0.65rem 0;">
              Pre-dispatch unpaid order: authorized Receptionist/Cashier staff may cancel directly without Business Manager approval. Any pre-dispatch delivery assignment will be withdrawn.
            </p>
            <form method="post"
                  action="/petstore/receptionist/orders/<?= $ordId ?>/cancel"
                  data-async-mutate
                  data-async-target="receptionist-orders-results"
                  data-async-pending="Cancelling..."
                  data-confirm="Cancel unpaid Order #ORD-<?= $ordId ?>? Cancelled orders remain permanently visible in history and cannot be reopened."
                  style="margin: 0; display: flex; gap: 0.6rem; align-items: flex-end; flex-wrap: wrap;">
              <?= \App\Core\CSRF::field() ?>
              <div class="async-form-errors" data-async-form-errors hidden style="width: 100%;"></div>
              <div style="flex: 1; min-width: 220px;">
                <label for="cancel-reason-<?= $ordId ?>" class="caption" style="display: block; font-weight: 600; margin-bottom: 0.25rem;">Cancellation Reason (Required)</label>
                <input type="text" id="cancel-reason-<?= $ordId ?>" name="cancellation_reason" required maxlength="255" placeholder="e.g., Customer requested cancellation before dispatch" style="width: 100%;">
              </div>
              <button type="submit" class="btn danger btn-sm">Cancel Unpaid Order</button>
            </form>
          <?php elseif (!empty($orderModal['can_request_paid_cancellation'])): ?>
            <p class="caption muted" style="margin: 0 0 0.65rem 0;">
              Pre-dispatch paid online order: Receptionists cannot independently cancel or refund paid orders. Submit a cancellation &amp; refund request for Business Manager approval.
            </p>
            <form method="post"
                  action="/petstore/receptionist/orders/<?= $ordId ?>/cancel-refund-request"
                  data-async-mutate
                  data-async-target="receptionist-orders-results"
                  data-async-pending="Submitting..."
                  style="margin: 0; display: flex; gap: 0.6rem; align-items: flex-end; flex-wrap: wrap;">
              <?= \App\Core\CSRF::field() ?>
              <div class="async-form-errors" data-async-form-errors hidden style="width: 100%;"></div>
              <div style="flex: 1; min-width: 220px;">
                <label for="cancel-rf-reason-<?= $ordId ?>" class="caption" style="display: block; font-weight: 600; margin-bottom: 0.25rem;">Cancellation &amp; Refund Reason (Required)</label>
                <input type="text" id="cancel-rf-reason-<?= $ordId ?>" name="cancellation_reason" required maxlength="500" placeholder="e.g., Customer requested pre-dispatch cancellation and refund" style="width: 100%;">
              </div>
              <button type="submit" class="btn secondary btn-sm">Submit Cancellation &amp; Refund Request</button>
            </form>
          <?php elseif (($orderModal['refund_request_status'] ?? '') === 'pending'): ?>
            <p class="caption" style="margin: 0; color: #9a3412;">
              Cancellation &amp; refund request <strong><?= e((string)($orderModal['refund_reference'] ?? '')) ?></strong> is already <strong>Pending</strong> Business Manager review.
            </p>
          <?php else: ?>
            <p class="caption muted" style="margin: 0;">
              <?= e((string)($orderModal['cancellation_blocked_reason'] ?? 'Ordinary cancellation is not available for this order.')) ?>
            </p>
          <?php endif; ?>
        </div>
      <?php endif; ?>

    </div>
  </dialog>
<?php endforeach; ?>

