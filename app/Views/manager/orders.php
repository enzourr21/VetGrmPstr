<?php
require __DIR__ . '/_nav.php';
$q = $searchQuery ?? '';
$type = $typeFilter ?? 'all';
$status = $statusFilter ?? 'all';
$remitFilter = $remitFilter ?? 'all';
$dateFromVal = $dateFrom ?? '';
$dateToVal = $dateTo ?? '';
$ordersList = $orders ?? [];
$totalOrders = count($ordersList);
$tracker = is_array($unitTracker ?? null) ? $unitTracker : [
    'today_label' => date('M j, Y'),
    'total_delivered_today' => 0.0,
    'total_count_today' => 0,
    'waiting_handover_total' => 0.0,
    'waiting_handover_count' => 0,
    'pending_remittance_total' => 0.0,
    'pending_remittance_count' => 0,
    'received_total' => 0.0,
    'received_count' => 0,
];
$remitChips = [
    'all' => 'All Remittance',
    'waiting_handover' => 'Waiting Handover',
    'pending_remittance' => 'Pending Remittance',
    'received' => 'Received',
];
$buildMgrOrdersUrl = static function (array $overrides = []) use ($isSuper, $unitId, $type, $status, $remitFilter, $dateFromVal, $dateToVal, $q): string {
    $params = [];
    if (!empty($isSuper)) {
        $params['unit_id'] = (int)$unitId;
    }
    $t = $overrides['type'] ?? $type;
    if ($t !== 'all') $params['type'] = $t;
    $st = $overrides['status'] ?? $status;
    if ($st !== 'all') $params['status'] = $st;
    $rf = $overrides['remit_stage'] ?? $remitFilter;
    if ($rf !== 'all') $params['remit_stage'] = $rf;
    if ($dateFromVal !== '') $params['date_from'] = $dateFromVal;
    if ($dateToVal !== '') $params['date_to'] = $dateToVal;
    if ($q !== '') $params['q'] = $q;
    return '/manager/orders' . ($params !== [] ? '?' . http_build_query($params) : '');
};
$bmRemitBase = (!empty($isSuper) && str_contains((string)($_SERVER['REQUEST_URI'] ?? ''), '/manager/units/'))
    ? '/manager/units/' . (int)$unitId . '/orders'
    : '/manager/orders';
?>

<div class="page-head" style="display: flex; justify-content: space-between; align-items: flex-start; flex-wrap: wrap; gap: 1rem;">
  <div>
    <p class="eyebrow"><?= e($unitName) ?> Orders &amp; COD Remittances</p>
    <h1>Orders</h1>
    <p class="muted">Monitor online pickup/delivery orders and confirm Receptionist-verified COD cash remittances for <?= e($unitName) ?>.</p>
  </div>
  <?php if ((int)$unitId === 1): ?>
  <div>
    <a href="/manager/sales<?= $unitQuery ?>" class="btn secondary btn-sm">Sales &rarr;</a>
  </div>
  <?php endif; ?>
</div>

<!-- BM Daily Remittance Tracker (Today in Asia/Manila — DP-Confirmed COD Deliveries Only) -->
<section class="card" style="margin-bottom: 1.5rem; padding: 1.15rem 1.35rem;" aria-label="Daily COD Remittance Tracker">
  <div style="display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 0.5rem; margin-bottom: 0.85rem;">
    <div>
      <h2 style="margin: 0; font-size: 1.05rem;">Daily COD Remittance Tracker</h2>
      <p class="caption muted" style="margin: 0.15rem 0 0;">Tracks only DP-confirmed (Delivered) COD orders for <?= e($unitName) ?> today (Asia/Manila).</p>
    </div>
    <span class="meta-label"><?= e((string)($tracker['today_label'] ?? date('M j, Y'))) ?> · PHT</span>
  </div>
  <div style="display: grid; grid-template-columns: repeat(auto-fit, minmax(185px, 1fr)); gap: 0.85rem;">
    <div style="padding: 0.85rem 1rem; border-radius: 8px; border: 1px solid var(--line, #e2e8f0); background: var(--surface-subtle, #f8fafc);">
      <div class="caption muted" style="font-weight: 600;">Total COD Delivered Today</div>
      <div class="tabular" style="font-size: 1.35rem; font-weight: 800; color: var(--ink-strong, #0f172a); margin-top: 0.2rem;">₱<?= number_format((float)($tracker['total_delivered_today'] ?? 0), 2) ?></div>
      <div class="caption muted tabular"><?= (int)($tracker['total_count_today'] ?? 0) ?> order(s)</div>
    </div>
    <div style="padding: 0.85rem 1rem; border-radius: 8px; border: 1px solid var(--line, #e2e8f0); background: var(--surface-subtle, #f1f5f9);">
      <div class="caption muted" style="font-weight: 600;">Waiting Handover (With DP)</div>
      <div class="tabular" style="font-size: 1.35rem; font-weight: 800; color: #475569; margin-top: 0.2rem;">₱<?= number_format((float)($tracker['waiting_handover_total'] ?? 0), 2) ?></div>
      <div class="caption muted tabular"><?= (int)($tracker['waiting_handover_count'] ?? 0) ?> order(s)</div>
    </div>
    <div style="padding: 0.85rem 1rem; border-radius: 8px; border: 1px solid #fde68a; background: #fffbeb;">
      <div class="caption" style="font-weight: 600; color: #92400e;">Pending Remittance (Awaiting BM)</div>
      <div class="tabular" style="font-size: 1.35rem; font-weight: 800; color: #b45309; margin-top: 0.2rem;">₱<?= number_format((float)($tracker['pending_remittance_total'] ?? 0), 2) ?></div>
      <div class="caption tabular" style="color: #92400e;"><?= (int)($tracker['pending_remittance_count'] ?? 0) ?> order(s)</div>
    </div>
    <div style="padding: 0.85rem 1rem; border-radius: 8px; border: 1px solid #bbf7d0; background: #f0fdf4;">
      <div class="caption" style="font-weight: 600; color: #166534;">Received</div>
      <div class="tabular" style="font-size: 1.35rem; font-weight: 800; color: #15803d; margin-top: 0.2rem;">₱<?= number_format((float)($tracker['received_total'] ?? 0), 2) ?></div>
      <div class="caption tabular" style="color: #166534;"><?= (int)($tracker['received_count'] ?? 0) ?> order(s)</div>
    </div>
  </div>
</section>

<!-- Quick COD Remittance Filter Chips -->
<div class="row" style="gap: 0.5rem; margin-bottom: 1.25rem; flex-wrap: wrap; align-items: center;">
  <span class="caption muted" style="font-weight: 600;">COD Remittance:</span>
  <?php foreach ($remitChips as $chipKey => $chipLabel): ?>
    <a href="<?= e($buildMgrOrdersUrl(['remit_stage' => $chipKey])) ?>"
       class="btn btn-sm <?= $remitFilter === $chipKey ? 'primary' : 'ghost' ?>"
       style="border-radius: 999px;">
      <?= e($chipLabel) ?>
    </a>
  <?php endforeach; ?>
</div>

<!-- Filtering & Search Bar -->
<section class="card" style="margin-bottom: 1.5rem; padding: 1rem 1.25rem;">
  <form method="get" action="/manager/orders" class="row" style="gap: 1rem; align-items: flex-end; flex-wrap: wrap;">
    <?php if (!empty($isSuper)): ?>
      <input type="hidden" name="unit_id" value="<?= (int)$unitId ?>">
    <?php endif; ?>
    <input type="hidden" name="remit_stage" value="<?= e($remitFilter) ?>">

    <div class="field" style="margin: 0; min-width: 220px; flex: 1;">
      <label for="order-search" class="caption" style="display: block; margin-bottom: 0.25rem;">Search Order # or Customer</label>
      <div class="search-input-wrap">
        <svg class="search-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
          <circle cx="11" cy="11" r="8"></circle>
          <line x1="21" y1="21" x2="16.65" y2="16.65"></line>
        </svg>
        <input id="order-search" type="search" name="q" value="<?= e($q) ?>" placeholder="Search Order #, Customer, Email... (Press Enter)" class="search-input">
      </div>
    </div>

    <div class="field" style="margin: 0; width: 170px;">
      <label for="order-type" class="caption" style="display: block; margin-bottom: 0.25rem;">Fulfillment Type</label>
      <select id="order-type" name="type" style="width: 100%;" onchange="this.form.submit()">
        <option value="all" <?= $type === 'all' ? 'selected' : '' ?>>All Types</option>
        <option value="pickup" <?= $type === 'pickup' ? 'selected' : '' ?>>Pickup Orders</option>
        <option value="delivery" <?= $type === 'delivery' ? 'selected' : '' ?>>Delivery Orders</option>
      </select>
    </div>

    <div class="field" style="margin: 0; width: 180px;">
      <label for="order-status" class="caption" style="display: block; margin-bottom: 0.25rem;">Order Status</label>
      <select id="order-status" name="status" style="width: 100%;" onchange="this.form.submit()">
        <option value="all" <?= $status === 'all' ? 'selected' : '' ?>>All Statuses</option>
        <option value="pending" <?= $status === 'pending' ? 'selected' : '' ?>>Pending</option>
        <option value="confirmed" <?= $status === 'confirmed' ? 'selected' : '' ?>>Ready</option>
        <option value="processing" <?= $status === 'processing' ? 'selected' : '' ?>>Processing</option>
        <option value="ready_for_pickup" <?= $status === 'ready_for_pickup' ? 'selected' : '' ?>>Awaiting Customer</option>
        <option value="out_for_delivery" <?= $status === 'out_for_delivery' ? 'selected' : '' ?>>Out for Delivery</option>
        <option value="completed" <?= $status === 'completed' ? 'selected' : '' ?>>Completed</option>
        <option value="delivery_failed" <?= $status === 'delivery_failed' ? 'selected' : '' ?>>Delivery Failed</option>
        <option value="cancelled" <?= $status === 'cancelled' ? 'selected' : '' ?>>Cancelled</option>
      </select>
    </div>

    <div class="field" style="margin: 0; width: 140px;">
      <label for="order-date-from" class="caption" style="display: block; margin-bottom: 0.25rem;">From Date</label>
      <input id="order-date-from" type="date" name="date_from" value="<?= e($dateFromVal) ?>" style="width: 100%;" onchange="this.form.submit()">
    </div>

    <div class="field" style="margin: 0; width: 140px;">
      <label for="order-date-to" class="caption" style="display: block; margin-bottom: 0.25rem;">To Date</label>
      <input id="order-date-to" type="date" name="date_to" value="<?= e($dateToVal) ?>" style="width: 100%;" onchange="this.form.submit()">
    </div>

    <?php if ($q !== '' || $type !== 'all' || $status !== 'all' || $dateFromVal !== '' || $dateToVal !== ''): ?>
      <div class="row" style="align-items: center;">
        <a href="/manager/orders<?= $unitQuery ?>" class="btn ghost">Reset</a>
      </div>
    <?php endif; ?>
  </form>
</section>

<!-- Orders Table -->
<section class="card">
  <div class="row" style="justify-content: space-between; align-items: baseline; margin-bottom: 1rem;">
    <div>
      <h2 style="margin: 0;">Online Orders (<?= $totalOrders ?>)</h2>
    </div>
    <span class="caption"><?= $totalOrders ?> orders found</span>
  </div>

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
                  } elseif (in_array($st, ['cancelled', 'delivery_failed'], true)) {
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
    <style>
      .bm-bulk-remit-bar {
        display: flex;
        align-items: center;
        justify-content: space-between;
        flex-wrap: wrap;
        gap: 0.75rem;
        padding: 0.75rem 1rem;
        margin-bottom: 1rem;
        border-radius: 8px;
        border: 1px solid #99f6e4;
        background: #f0fdfa;
      }
      .bm-bulk-remit-bar[hidden] { display: none; }
    </style>
    <script>
      (function () {
        var fmt = function (v) { return '₱' + Number(v || 0).toLocaleString('en-PH', { minimumFractionDigits: 2, maximumFractionDigits: 2 }); };
        var scope = document.querySelector('[data-bm-bulk-scope]');
        if (!scope) return;
        var bar = scope.querySelector('[data-bm-bulk-bar]');
        var selAll = scope.querySelector('[data-bm-bulk-all]');
        var sumEl = scope.querySelector('[data-bm-bulk-summary]');
        var inputsEl = scope.querySelector('[data-bm-bulk-inputs]');
        var sync = function () {
          if (!bar || !inputsEl) return;
          var boxes = Array.prototype.slice.call(scope.querySelectorAll('[data-bm-bulk-item]'));
          var checked = boxes.filter(function (b) { return b.checked; });
          var total = checked.reduce(function (a, b) { return a + (parseFloat(b.getAttribute('data-remit-amount') || '0') || 0); }, 0);
          inputsEl.innerHTML = '';
          checked.forEach(function (b) {
            var i = document.createElement('input');
            i.type = 'hidden';
            i.name = 'order_ids[]';
            i.value = b.value;
            inputsEl.appendChild(i);
          });
          if (sumEl) sumEl.textContent = checked.length + ' order' + (checked.length === 1 ? '' : 's') + ' selected · Total: ' + fmt(total);
          bar.hidden = checked.length === 0;
          if (selAll) {
            selAll.checked = boxes.length > 0 && checked.length === boxes.length;
            selAll.indeterminate = checked.length > 0 && checked.length < boxes.length;
          }
        };
        scope.addEventListener('change', function (ev) {
          if (ev.target && ev.target.matches('[data-bm-bulk-all]')) {
            scope.querySelectorAll('[data-bm-bulk-item]').forEach(function (b) { b.checked = ev.target.checked; });
            sync();
          } else if (ev.target && ev.target.matches('[data-bm-bulk-item]')) {
            sync();
          }
        });
      })();
    </script>
  <?php endif; ?>
</section>

<?php
$showVoidedSection = !empty($canViewVoidedOrders) || !empty($canManageVoidedOrders);
$allowVoidRemoval = !empty($canRemoveVoidedOrders) || (!isset($canRemoveVoidedOrders) && !empty($canManageVoidedOrders));
?>
<?php if ($showVoidedSection): ?>
  <?php
  $voidedList = $voidedOrders ?? [];
  $voidRemoveBase = '/manager/orders';
  ?>
  <section class="card" style="margin-top: 1.5rem; border-color: #fecaca;">
    <div class="row" style="justify-content: space-between; align-items: baseline; margin-bottom: 1rem; flex-wrap: wrap; gap: 0.75rem;">
      <div>
        <h2 style="margin: 0; color: #991b1b;">Voided Delivery Orders &mdash; Pending Removal (<?= count($voidedList) ?>)</h2>
      </div>
      <span class="caption"><?= count($voidedList) ?> active voided</span>
    </div>

    <?php if (empty($voidedList)): ?>
      <div class="empty">No unremoved voided delivery orders.</div>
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
            <?php foreach ($voidedList as $vo): ?>
              <?php $vid = (int)$vo['order_id']; ?>
              <tr>
                <td>
                  <strong>#ORD-<?= $vid ?></strong>
                  <div class="caption"><?= e(date('M j, Y', strtotime((string)$vo['order_date']))) ?></div>
                </td>
                <td>
                  <strong><?= e((string)$vo['customer_name']) ?></strong>
                  <?php if (!empty($vo['customer_phone'])): ?>
                    <div class="caption"><?= e((string)$vo['customer_phone']) ?></div>
                  <?php endif; ?>
                </td>
                <td>
                  <span class="status err">Void &middot; <?= (int)($vo['attempt_count'] ?? 4) ?> of 4</span>
                </td>
                <td class="caption"><?= e((string)($vo['voided_at'] ?? '—')) ?></td>
                <td style="color: #b91c1c;"><?= e((string)($vo['delivery_failure_reason'] ?? '—')) ?></td>
                <td>
                  <span class="meta-label"><?= e((string)($vo['payment_method'] ?? 'COD')) ?></span>
                  <div class="caption"><?= e(ucfirst((string)($vo['payment_status'] ?? 'pending'))) ?></div>
                </td>
                <td><strong><?= peso((float)$vo['total_amount']) ?></strong></td>
                <td style="white-space: nowrap;">
                  <div class="row" style="gap: 0.5rem; align-items: center;">
                    <button type="button" class="btn secondary btn-sm" data-modal-open="void-order-modal-<?= $vid ?>">
                      History
                    </button>
                    <?php if ($allowVoidRemoval): ?>
                      <form method="post" action="<?= e($voidRemoveBase . '/' . $vid . '/remove-void') ?>" style="margin: 0;">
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
    <?php endif; ?>
  </section>

  <?php foreach ($voidedList as $vo): ?>
    <?php
    $vid = (int)$vo['order_id'];
    $voAttempts = $vo['delivery_attempts'] ?? [];
    ?>
    <dialog class="modal modal-wide" id="void-order-modal-<?= $vid ?>" aria-labelledby="void-order-title-<?= $vid ?>">
      <div class="modal-head">
        <div>
          <span class="meta-label" style="margin-bottom: 0.25rem;">Voided Delivery Order</span>
          <h3 id="void-order-title-<?= $vid ?>" style="margin: 0;">Order #ORD-<?= $vid ?></h3>
        </div>
        <button type="button" class="btn ghost btn-sm" data-modal-close aria-label="Close dialog">&times;</button>
      </div>
      <div class="modal-body">
        <div class="alert alert-warning" style="margin-bottom: 1rem; padding: 0.75rem 1rem;">
          <strong>Automatically Voided:</strong> Failed Attempt 4 of 4 at <?= e((string)($vo['voided_at'] ?? '—')) ?> UTC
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
              <?php foreach ($voAttempts as $att): ?>
                <?php $attNum = (int)$att['attempt_number']; ?>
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
              : 'Read-only oversight — only an active Pet Store Business Manager may remove voided orders.' ?>
        </span>
        <?php if ($allowVoidRemoval): ?>
          <form method="post" action="<?= e($voidRemoveBase . '/' . $vid . '/remove-void') ?>" style="margin: 0;">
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
              <strong>Pickup Location:</strong> VETGRPET Pet Store (Main Branch)<br>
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
              <?php foreach ($mgrAttempts as $att): ?>
                <?php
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
            foreach ($o['items'] as $item):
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

