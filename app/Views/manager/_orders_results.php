<?php
$ordersTab = $ordersTab ?? 'queue';
$ordersList = $orders ?? [];
$totalOrders = count($ordersList);
$unitQuery = (string)($unitQuery ?? '');
$allowVoidRemoval = !empty($canRemoveVoidedOrders) || (!isset($canRemoveVoidedOrders) && !empty($canManageVoidedOrders));

$tabs = [
    'queue' => 'Order Queue',
    'delivery' => 'Delivery Orders',
    'pickup' => 'Pickup Orders',
    'voided' => 'Voided Orders',
];

$bmRemitBase = (!empty($isSuper) && str_contains((string)($_SERVER['REQUEST_URI'] ?? ''), '/manager/units/'))
    ? '/manager/units/' . (int)$unitId . '/orders'
    : '/manager/orders';
?>

<div class="row" style="justify-content: space-between; align-items: baseline; margin-bottom: 1rem;">
  <div>
    <h2 style="margin: 0;"><?= e($tabs[$ordersTab] ?? 'Orders') ?> (<?= $totalOrders ?>)</h2>
  </div>
  <span class="caption"><?= $totalOrders ?> order<?= $totalOrders === 1 ? '' : 's' ?> found</span>
</div>

<?php if ($ordersTab === 'voided'): ?>
  <?php if (empty($ordersList)): ?>
    <div class="empty">No voided orders found matching the selected criteria.</div>
  <?php else: ?>
    <div class="table-wrap">
      <table>
        <thead>
          <tr>
            <th>Order Number</th>
            <th>Customer</th>
            <th>Attempts</th>
            <th>Voided At (UTC)</th>
            <th>Final Failure Reason</th>
            <th>Payment</th>
            <th>Total Amount</th>
            <th>Actions</th>
          </tr>
        </thead>
        <tbody>
          <?php foreach ($ordersList as $vo):
            $vid = (int)$vo['order_id'];
          ?>
            <tr class="clickable-row"
                tabindex="0"
                role="button"
                data-modal-open="void-order-modal-<?= $vid ?>"
                aria-label="View details for Voided Order #ORD-<?= $vid ?>"
                style="cursor: pointer;">
              <td>
                <strong>#ORD-<?= $vid ?></strong>
                <div class="caption"><?= e(date('M j, Y', strtotime((string)$vo['order_date']))) ?></div>
              </td>
              <td>
                <strong><?= e((string)$vo['customer_name']) ?></strong>
                <?php if (!empty($vo['customer_phone'])): ?>
                  <div class="caption"><?= e((string)$vo['customer_phone']) ?></div>
                <?php elseif (!empty($vo['customer_email'])): ?>
                  <div class="caption"><?= e((string)$vo['customer_email']) ?></div>
                <?php endif; ?>
              </td>
              <td>
                <span class="status err">Void &middot; <?= (int)($vo['attempt_count'] ?? 4) ?> of 4</span>
              </td>
              <td class="caption tabular"><?= e((string)($vo['voided_at'] ?? '—')) ?></td>
              <td style="color: #b91c1c;"><?= e((string)($vo['delivery_failure_reason'] ?? '—')) ?></td>
              <td>
                <span class="meta-label"><?= e((string)($vo['payment_method'] ?? 'COD')) ?></span>
                <div class="caption"><?= e(ucfirst((string)($vo['payment_status'] ?? 'pending'))) ?></div>
              </td>
              <td><strong><?= peso((float)$vo['total_amount']) ?></strong></td>
              <td style="white-space: nowrap;" onclick="event.stopPropagation();">
                <div class="row" style="gap: 0.5rem; align-items: center;">
                  <button type="button" class="btn secondary btn-sm" data-modal-open="void-order-modal-<?= $vid ?>">
                    History
                  </button>
                  <?php if ($allowVoidRemoval): ?>
                    <form method="post" action="<?= e($bmRemitBase . '/' . $vid . '/remove-void' . ($bmRemitBase === '/manager/orders' ? $unitQuery : '')) ?>" style="margin: 0;">
                      <?= \App\Core\CSRF::field() ?>
                      <button type="submit" class="btn danger btn-sm" onclick="return confirm('Remove voided Order #ORD-<?= $vid ?> from the interface? Database order, attempt history, and audit records will remain preserved.');">
                        Remove from Interface
                      </button>
                    </form>
                  <?php else: ?>
                    <span class="caption muted">Read-only</span>
                  <?php endif; ?>
                </div>
              </td>
            </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div>

    <?php foreach ($ordersList as $vo):
      $vid = (int)$vo['order_id'];
      $voAttempts = $vo['delivery_attempts'] ?? [];
    ?>
      <dialog class="modal modal-wide" id="void-order-modal-<?= $vid ?>" aria-labelledby="void-order-title-<?= $vid ?>">
        <div class="modal-head">
          <div>
            <span class="meta-label" style="margin-bottom: 0.25rem;">Voided Order</span>
            <h3 id="void-order-title-<?= $vid ?>" style="margin: 0;">Order #ORD-<?= $vid ?></h3>
          </div>
          <button type="button" class="btn ghost btn-sm" data-modal-close aria-label="Close dialog">&times;</button>
        </div>
        <div class="modal-body">
          <div class="alert alert-warning" style="margin-bottom: 1rem; padding: 0.75rem 1rem;">
            <strong>Automatically Voided:</strong> Failed Attempt <?= (int)($vo['attempt_count'] ?? 4) ?> of 4 at <?= e((string)($vo['voided_at'] ?? '—')) ?> UTC
            <?php if (!empty($vo['voided_by_name'])): ?>
              (reported by <?= e((string)$vo['voided_by_name']) ?>)
            <?php endif; ?>.
            No notifications were sent. Prepaid payment records are preserved untouched (no auto-refund).
          </div>

          <h4 style="margin: 0 0 0.5rem 0;">Delivery Attempt History (<?= count($voAttempts) ?> of 4)</h4>
          <div class="table-wrap" style="margin-bottom: 1.25rem;">
            <table>
              <thead>
                <tr>
                  <th>Attempt</th>
                  <th>Courier</th>
                  <th>Dispatched (UTC)</th>
                  <th>Outcome</th>
                  <th>Failure Reason / Confirmation</th>
                </tr>
              </thead>
              <tbody>
                <?php foreach ($voAttempts as $att):
                  $attNum = (int)$att['attempt_number'];
                ?>
                  <tr>
                    <td><strong>Attempt <?= $attNum ?> of 4</strong></td>
                    <td><?= e((string)($att['courier_name'] ?? ('Employee #' . (int)$att['courier_employee_id']))) ?></td>
                    <td class="caption"><?= !empty($att['dispatched_at']) ? e((string)$att['dispatched_at']) : 'Unknown (legacy)' ?></td>
                    <td>
                      <span class="status err"><?= e(ucwords(str_replace('_', ' ', (string)$att['outcome']))) ?></span>
                      <?php if (!empty($att['failed_at'])): ?>
                        <div class="caption"><?= e((string)$att['failed_at']) ?> UTC</div>
                      <?php endif; ?>
                    </td>
                    <td>
                      <div style="color: #b91c1c;"><?= e((string)($att['failure_reason'] ?? '—')) ?></div>
                      <?php if ($attNum >= 2 && !empty($att['confirmed_items_match']) && !empty($att['confirmed_quantities_match']) && !empty($att['confirmed_no_damage'])): ?>
                        <div class="caption">&#10003; 3-point accuracy confirmed by <?= e((string)($att['confirmed_by_name'] ?? 'Courier')) ?> (<?= e((string)($att['confirmed_at'] ?? '')) ?> UTC)</div>
                      <?php endif; ?>
                    </td>
                  </tr>
                <?php endforeach; ?>
              </tbody>
            </table>
          </div>

          <h4 style="margin: 0 0 0.5rem 0;">Ordered Products (<?= count($vo['items'] ?? []) ?>)</h4>
          <div class="table-wrap">
            <table>
              <thead>
                <tr>
                  <th>Product</th>
                  <th>SKU</th>
                  <th>Unit Price</th>
                  <th>Quantity</th>
                  <th style="text-align: right;">Line Total</th>
                </tr>
              </thead>
              <tbody>
                <?php foreach (($vo['items'] ?? []) as $item): ?>
                  <tr>
                    <td><strong><?= e((string)$item['product_name']) ?></strong></td>
                    <td><code><?= e((string)($item['sku'] ?: '—')) ?></code></td>
                    <td><?= peso((float)$item['unit_price']) ?></td>
                    <td><?= (int)$item['quantity'] ?></td>
                    <td style="text-align: right;"><?= peso((float)$item['unit_price'] * (int)$item['quantity']) ?></td>
                  </tr>
                <?php endforeach; ?>
              </tbody>
            </table>
          </div>
        </div>
        <div class="modal-foot">
          <span class="caption" style="margin-right: auto;">
            <?= $allowVoidRemoval
                ? 'Soft removal preserves order, attempt history, payment, and audit records.'
                : 'Read-only oversight — only an active Business Manager may remove voided orders.' ?>
          </span>
          <?php if ($allowVoidRemoval): ?>
            <form method="post" action="<?= e($bmRemitBase . '/' . $vid . '/remove-void' . ($bmRemitBase === '/manager/orders' ? $unitQuery : '')) ?>" style="margin: 0;">
              <?= \App\Core\CSRF::field() ?>
              <button type="submit" class="btn danger btn-sm" onclick="return confirm('Remove voided Order #ORD-<?= $vid ?> from the interface?');">
                Remove from Interface
              </button>
            </form>
          <?php endif; ?>
        </div>
      </dialog>
    <?php endforeach; ?>
  <?php endif; ?>

<?php else: ?>
  <?php if (empty($ordersList)): ?>
    <div class="empty">No online orders found matching the selected criteria.</div>
  <?php else:
    $hasBmEligibleRows = false;
    foreach ($ordersList as $chkRow) {
        if (!empty($chkRow['bm_remit_meta']['can_confirm'])) {
            $hasBmEligibleRows = true;
            break;
        }
    }
  ?>
    <div data-bm-bulk-scope>
      <?php if ($hasBmEligibleRows): ?>
        <form method="post"
              action="<?= e($bmRemitBase) ?>/bulk-confirm-remittance<?= ($bmRemitBase === '/manager/orders' ? $unitQuery : '') ?>"
              class="bm-bulk-remit-bar"
              data-bm-bulk-bar
              hidden>
          <?= \App\Core\CSRF::field() ?>
          <div data-bm-bulk-inputs></div>
          <div style="font-weight: 700; color: #115e59;" data-bm-bulk-summary>0 orders selected · Total: ₱0.00</div>
          <button type="submit" class="btn primary btn-sm">Bulk Confirm Remittance</button>
        </form>
      <?php endif; ?>

      <div class="table-wrap">
        <table>
          <thead>
            <tr>
              <th style="width: 36px; text-align: center;">
                <?php if ($hasBmEligibleRows): ?>
                  <input type="checkbox" data-bm-bulk-all aria-label="Select all Pending Remittance orders" title="Select all Receptionist-confirmed orders awaiting BM">
                <?php endif; ?>
              </th>
              <th>Order Number</th>
              <th>Date &amp; Time</th>
              <th>Customer</th>
              <th>Order Type</th>
              <th>Total Amount</th>
              <th>Payment</th>
              <th>Order Status</th>
              <th>COD Remittance</th>
            </tr>
          </thead>
          <tbody>
            <?php foreach ($ordersList as $o):
              $oid = (int)$o['order_id'];
              $bmMeta = is_array($o['bm_remit_meta'] ?? null) ? $o['bm_remit_meta'] : ['label' => '', 'badge' => 'neutral', 'can_confirm' => false];
              $canBmConfirm = !empty($bmMeta['can_confirm']);
              $remittableAmt = (float)($o['remittable_amount'] ?? \App\Services\CodRemittanceService::resolveRemittableAmount($o));
            ?>
              <tr class="clickable-row"
                  tabindex="0"
                  role="button"
                  data-modal-open="order-modal-<?= $oid ?>"
                  aria-label="View details for Order #ORD-<?= $oid ?>"
                  style="cursor: pointer;">
                <td style="text-align: center;" onclick="event.stopPropagation();">
                  <?php if ($canBmConfirm): ?>
                    <input type="checkbox"
                           value="<?= $oid ?>"
                           data-bm-bulk-item
                           data-remit-amount="<?= e(number_format($remittableAmt, 2, '.', '')) ?>"
                           aria-label="Select Order #ORD-<?= $oid ?> for bulk BM confirmation">
                  <?php endif; ?>
                </td>
                <td>
                  <strong>#ORD-<?= $oid ?></strong>
                  <div class="caption">ID #<?= $oid ?></div>
                </td>
                <td>
                  <?= e(date('M j, Y', strtotime((string)$o['order_date']))) ?>
                  <div class="caption"><?= e(date('g:i A', strtotime((string)$o['order_date']))) ?></div>
                </td>
                <td>
                  <strong><?= e($o['customer_name']) ?></strong>
                  <?php if (!empty($o['customer_phone'])): ?>
                    <div class="caption"><?= e($o['customer_phone']) ?></div>
                  <?php elseif (!empty($o['customer_email'])): ?>
                    <div class="caption"><?= e($o['customer_email']) ?></div>
                  <?php endif; ?>
                </td>
                <td>
                  <span class="meta-label"><?= e(ucfirst((string)$o['fulfillment_method'])) ?></span>
                  <?php if (!empty($o['delivery_barangay_name'])): ?>
                    <div class="caption muted">Brgy. <?= e((string)$o['delivery_barangay_name']) ?></div>
                  <?php endif; ?>
                </td>
                <td>
                  <strong><?= peso((float)$o['total_amount']) ?></strong>
                  <?php if (!empty($bmMeta['label'])): ?>
                    <div class="caption muted tabular">Remit: ₱<?= number_format($remittableAmt, 2) ?></div>
                  <?php endif; ?>
                </td>
                <td>
                  <span class="meta-label"><?= e($o['payment_method'] ?? 'COD') ?></span>
                  <div class="caption"><?= e(ucfirst((string)($o['payment_status'] ?? 'Completed'))) ?></div>
                  <?php if (!empty($o['refund_request_status'])): ?>
                    <?php $rfSt = (string)$o['refund_request_status']; ?>
                    <div class="caption" style="margin-top: 0.2rem;">
                      Refund: <span class="status <?= $rfSt === 'approved' ? 'ok' : ($rfSt === 'rejected' ? 'err' : 'warn') ?>"><?= e(ucfirst($rfSt)) ?></span>
                    </div>
                  <?php endif; ?>
                </td>
                <td>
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
                  ?>
                  <span class="status <?= $badgeClass ?>">
                    <?= e(ucwords(str_replace('_', ' ', $st))) ?>
                  </span>
                  <?php if (($o['fulfillment_method'] ?? '') === 'delivery' && !empty($o['display_attempt_number'])): ?>
                    <div class="caption" style="margin-top: 0.2rem;">
                      Attempt <?= (int)$o['display_attempt_number'] ?> of <?= (int)($o['max_attempts'] ?? 4) ?>
                    </div>
                  <?php endif; ?>
                </td>
                <td onclick="event.stopPropagation();">
                  <?php if (!empty($bmMeta['label'])): ?>
                    <div style="display: flex; flex-direction: column; gap: 0.35rem; align-items: flex-start;">
                      <span class="status <?= e($bmMeta['badge']) ?>"><?= e($bmMeta['label']) ?></span>
                      <?php if ($canBmConfirm): ?>
                        <form method="post"
                              action="<?= e($bmRemitBase) ?>/<?= $oid ?>/confirm-remittance<?= ($bmRemitBase === '/manager/orders' ? $unitQuery : '') ?>"
                              style="margin: 0;">
                          <?= \App\Core\CSRF::field() ?>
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

    <!-- Read-Only Order Details Modals -->
    <?php foreach ($ordersList as $o): ?>
      <dialog class="modal modal-wide" id="order-modal-<?= (int)$o['order_id'] ?>" aria-labelledby="order-title-<?= (int)$o['order_id'] ?>">
        <div class="modal-head">
          <div>
            <span class="meta-label" style="margin-bottom: 0.25rem;">
              Online <?= e(ucfirst((string)$o['fulfillment_method'])) ?> Order
            </span>
            <h3 id="order-title-<?= (int)$o['order_id'] ?>" style="margin: 0;">Order #ORD-<?= (int)$o['order_id'] ?></h3>
          </div>
          <button type="button" class="btn ghost btn-sm" data-modal-close aria-label="Close dialog">&times;</button>
        </div>
        <div class="modal-body">
          <div class="grid grid-2" style="gap: 1rem; margin-bottom: 1.5rem; background: var(--bg-subtle, #f9fafb); padding: 1rem; border-radius: 6px;">
            <div>
              <p style="margin: 0 0 0.25rem 0;" class="caption">Order Reference</p>
              <strong>#ORD-<?= (int)$o['order_id'] ?></strong>

              <p style="margin: 0.5rem 0 0.25rem 0;" class="caption">Order Date &amp; Time</p>
              <div><?= e(date('F j, Y · g:i:s A', strtotime((string)$o['order_date']))) ?></div>

              <p style="margin: 0.5rem 0 0.25rem 0;" class="caption">Current Order Status</p>
              <div>
                <?php
                $st = (string)$o['order_status'];
                $badgeClass = 'neutral';
                if (in_array($st, ['completed', 'confirmed'], true)) {
                    $badgeClass = 'ok';
                } elseif (in_array($st, ['ready_for_pickup', 'out_for_delivery', 'processing'], true)) {
                    $badgeClass = 'info';
                } elseif ($st === 'pending') {
                    $badgeClass = 'warn';
                } elseif (in_array($st, ['cancelled', 'delivery_failed'], true)) {
                    $badgeClass = 'err';
                }
                ?>
                <span class="status <?= $badgeClass ?>">
                  <?= e(ucwords(str_replace('_', ' ', $st))) ?>
                </span>
              </div>
            </div>

            <div>
              <p style="margin: 0 0 0.25rem 0;" class="caption">Customer Details</p>
              <strong><?= e($o['customer_name']) ?></strong>
              <div class="caption"><?= e($o['customer_email'] ?? '') ?> · <?= e($o['customer_phone'] ?? '') ?></div>

              <p style="margin: 0.5rem 0 0.25rem 0;" class="caption">Order Type &amp; Fulfillment</p>
              <div><strong><?= e(ucfirst((string)$o['fulfillment_method'])) ?></strong></div>
              <?php if ($o['fulfillment_method'] === 'delivery'): ?>
                <div class="caption" style="margin-top: 0.25rem;">
                  <strong>Delivery Address:</strong><br>
                  <?= e($o['delivery_address_line1'] ?? '') ?>
                  <?= !empty($o['delivery_address_line2']) ? ', ' . e($o['delivery_address_line2']) : '' ?>
                  <?= !empty($o['delivery_city']) ? ', ' . e($o['delivery_city']) : '' ?>
                  <?= !empty($o['delivery_province']) ? ', ' . e($o['delivery_province']) : '' ?>
                  <?= !empty($o['delivery_postal_code']) ? ' ' . e($o['delivery_postal_code']) : '' ?>
                </div>
                <?php if (!empty($o['delivery_employee_name'])): ?>
                  <div class="caption" style="margin-top: 0.25rem;">
                    <strong>Assigned Courier:</strong> <?= e($o['delivery_employee_name']) ?>
                  </div>
                <?php endif; ?>
                <?php if ($st === 'delivery_failed'): ?>
                  <div class="alert alert-warning" style="margin-top: 0.5rem; padding: 0.5rem 0.75rem; font-size: 0.85rem;">
                    <strong>Status Notice:</strong> Delivery attempt failed. Customer contact and dispatch rescheduling are managed by store reception and delivery operations.
                  </div>
                <?php endif; ?>
              <?php else: ?>
                <div class="caption" style="margin-top: 0.25rem;">
                  <strong>Pickup Location:</strong> PawCariño Branch Counter<br>
                  Pickup preparation is managed by the front desk receptionist.
                </div>
              <?php endif; ?>

              <p style="margin: 0.5rem 0 0.25rem 0;" class="caption">Payment Information</p>
              <div>
                <span class="meta-label"><?= e($o['payment_method'] ?? 'COD') ?></span>
                <span class="status <?= ($o['payment_status'] ?? '') === 'completed' ? 'ok' : 'warn' ?>"><?= e(ucfirst((string)($o['payment_status'] ?? 'Pending'))) ?></span>
              </div>
              <?php if (!empty($o['refund_request_status'])): ?>
                <?php $rfSt = (string)$o['refund_request_status']; ?>
                <p style="margin: 0.5rem 0 0.25rem 0;" class="caption">Refund Status (Independent of Order Status)</p>
                <div>
                  <span class="status <?= $rfSt === 'approved' ? 'ok' : ($rfSt === 'rejected' ? 'err' : 'warn') ?>"><?= e(ucfirst($rfSt)) ?></span>
                  <?php if (!empty($o['refund_reference'])): ?>
                    <span class="caption muted"> &middot; <?= e((string)$o['refund_reference']) ?></span>
                  <?php endif; ?>
                  <?php if (!empty($o['refund_request']['refund_request_id'])): ?>
                    <a href="/manager/refunds<?= $unitQuery ?><?= !empty($unitQuery) ? '&' : '?' ?>view=<?= (int)$o['refund_request']['refund_request_id'] ?>" class="caption" style="margin-left: 0.4rem;">Review in Refunds &rarr;</a>
                  <?php endif; ?>
                </div>
              <?php endif; ?>
            </div>
          </div>

          <?php if ($st === 'cancelled'): ?>
            <?php $cxl = $o['cancellation_record'] ?? null; ?>
            <div style="background: #fef2f2; border: 1px solid #fecaca; border-radius: 6px; padding: 0.85rem 1rem; margin-bottom: 1.25rem;">
              <strong style="color: #991b1b;">Cancellation Record (Read-Only)</strong>
              <?php if ($cxl): ?>
                <div class="caption" style="margin-top: 0.35rem; color: #7f1d1d;">
                  <strong>Reason:</strong> <?= e((string)$cxl['cancellation_reason']) ?><br>
                  <strong>Cancelled By:</strong> <?= e((string)$cxl['cancelled_by_name']) ?>
                  <?php if (!empty($cxl['cancelled_by_email'])): ?> (<?= e((string)$cxl['cancelled_by_email']) ?>)<?php endif; ?>
                  &middot; <strong>Timestamp (UTC):</strong> <?= e((string)$cxl['cancelled_at']) ?>
                </div>
              <?php else: ?>
                <div class="caption muted" style="margin-top: 0.25rem;">Order was cancelled. Historical record preserved as read-only.</div>
              <?php endif; ?>
            </div>
          <?php endif; ?>

          <?php if (($o['fulfillment_method'] ?? '') === 'delivery' && !empty($o['delivery_attempts'])): ?>
            <?php $mgrAttempts = $o['delivery_attempts']; ?>
            <h4 style="margin: 1rem 0 0.5rem 0;">Delivery Attempt History (<?= count($mgrAttempts) ?> of <?= (int)($o['max_attempts'] ?? 4) ?>)</h4>
            <div class="table-wrap" style="margin-bottom: 1.5rem;">
              <table>
                <thead>
                  <tr>
                    <th>Attempt</th>
                    <th>Courier</th>
                    <th>Dispatched (UTC)</th>
                    <th>Outcome</th>
                    <th>Notes / Confirmation</th>
                  </tr>
                </thead>
                <tbody>
                  <?php foreach ($mgrAttempts as $att):
                    $attNum = (int)$att['attempt_number'];
                    $attOut = (string)$att['outcome'];
                    $attCls = $attOut === 'completed' ? 'ok' : ($attOut === 'failed' ? 'err' : 'info');
                  ?>
                    <tr>
                      <td><strong>Attempt <?= $attNum ?> of <?= (int)($o['max_attempts'] ?? 4) ?></strong></td>
                      <td><?= e((string)($att['courier_name'] ?? ('Employee #' . (int)$att['courier_employee_id']))) ?></td>
                      <td class="caption"><?= !empty($att['dispatched_at']) ? e((string)$att['dispatched_at']) : 'Unknown (legacy)' ?></td>
                      <td>
                        <span class="status <?= $attCls ?>"><?= e(ucwords(str_replace('_', ' ', $attOut))) ?></span>
                      </td>
                      <td>
                        <?php if ($attOut === 'failed' && !empty($att['failure_reason'])): ?>
                          <div style="color: #b91c1c;"><?= e((string)$att['failure_reason']) ?></div>
                        <?php elseif ($attOut === 'completed'): ?>
                          <span class="caption">Delivered</span>
                        <?php else: ?>
                          <span class="caption">In progress</span>
                        <?php endif; ?>
                        <?php if ($attNum >= 2 && !empty($att['confirmed_items_match']) && !empty($att['confirmed_quantities_match']) && !empty($att['confirmed_no_damage'])): ?>
                          <div class="caption">&#10003; 3-point accuracy confirmed</div>
                        <?php endif; ?>
                      </td>
                    </tr>
                  <?php endforeach; ?>
                </tbody>
              </table>
            </div>
          <?php endif; ?>

          <h4 style="margin: 1rem 0 0.5rem 0;">Ordered Products (<?= count($o['items'] ?? []) ?>)</h4>
          <div class="table-wrap" style="margin-bottom: 1.5rem;">
            <table>
              <thead>
                <tr>
                  <th>Product</th>
                  <th>SKU</th>
                  <th>Unit Price</th>
                  <th>Quantity</th>
                  <th style="text-align: right;">Line Total</th>
                </tr>
              </thead>
              <tbody>
                <?php
                $calcSubtotal = 0.0;
                foreach (($o['items'] ?? []) as $item):
                  $lineTotal = (float)$item['unit_price'] * (int)$item['quantity'];
                  $calcSubtotal += $lineTotal;
                ?>
                  <tr>
                    <td><strong><?= e($item['product_name']) ?></strong></td>
                    <td><code><?= e($item['sku'] ?: '—') ?></code></td>
                    <td><?= peso((float)$item['unit_price']) ?></td>
                    <td><?= (int)$item['quantity'] ?></td>
                    <td style="text-align: right;"><?= peso($lineTotal) ?></td>
                  </tr>
                <?php endforeach; ?>
              </tbody>
            </table>
          </div>

          <?php
          $mFee = (float)($o['delivery_fee'] ?? 0.0);
          $mSub = isset($o['subtotal_amount']) && $o['subtotal_amount'] !== null
              ? (float)$o['subtotal_amount']
              : ($calcSubtotal > 0 ? $calcSubtotal : max(0.0, (float)$o['total_amount'] - $mFee));
          ?>
          <div style="display: flex; justify-content: flex-end;">
            <div style="min-width: 240px; background: var(--bg-subtle, #f9fafb); padding: 1rem; border-radius: 6px;">
              <div class="row" style="justify-content: space-between; margin-bottom: 0.35rem;">
                <span class="caption">Product Subtotal:</span>
                <span><?= peso($mSub) ?></span>
              </div>
              <div class="row" style="justify-content: space-between; margin-bottom: 0.35rem;">
                <span class="caption">Delivery Fee<?= $o['fulfillment_method'] === 'pickup' ? ' (Pickup)' : '' ?>:</span>
                <span><?= peso($mFee) ?></span>
              </div>
              <div class="row" style="justify-content: space-between; margin-bottom: 0.35rem;">
                <span class="caption">Discount:</span>
                <span><?= peso(0.0) ?></span>
              </div>
              <hr style="margin: 0.5rem 0; border: 0; border-top: 1px solid var(--border, #e5e7eb);">
              <div class="row" style="justify-content: space-between;">
                <strong>Order Total:</strong>
                <strong style="font-size: 1.15rem; color: var(--primary, #0284c7);"><?= peso((float)$o['total_amount']) ?></strong>
              </div>
            </div>
          </div>
        </div>
        <div class="modal-foot">
          <span class="caption" style="margin-right: auto; color: var(--muted, #6b7280);">
            Read-only inspection view · No modifications permitted
          </span>
        </div>
      </dialog>
    <?php endforeach; ?>
  <?php endif; ?>
<?php endif; ?>
