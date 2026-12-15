<?php
$unitName = $unitName ?? 'Pet Store';
$ordersBaseUrl = $ordersBaseUrl ?? '/petstore/receptionist/orders';
$title = $title ?? "Orders · {$unitName} Receptionist";
$activeTab = $activeTab ?? 'queue';
$statusFilter = $statusFilter ?? 'all';
$paymentFilter = $paymentFilter ?? 'all';
$q = $searchQuery ?? '';
$tabCounts = is_array($tabCounts ?? null) ? $tabCounts : [];
$actionableRemit = is_array($actionableRemit ?? null) ? $actionableRemit : [
    'waiting_handover_total' => 0.0,
    'waiting_handover_count' => 0,
];
$waitingTotal = (float)($actionableRemit['waiting_handover_total'] ?? 0.0);
$waitingCount = (int)($actionableRemit['waiting_handover_count'] ?? 0);

$tabs = [
    'queue' => 'Order Queue',
    'delivery' => 'Delivery Orders',
    'pickup' => 'Pickup Orders',
];

$statusOptionsByTab = [
    'queue' => [
        'all' => 'All Queue',
        'pending' => 'Pending',
        'cancelled' => 'Cancelled',
        'void' => 'Void',
    ],
    'delivery' => [
        'all' => 'All Delivery',
        'ready' => 'Ready',
        'out_for_delivery' => 'Out for Delivery',
        'delivery_failed' => 'Delivery Failed',
        'waiting_handover' => 'Waiting Handover',
        'completed' => 'Completed',
    ],
    'pickup' => [
        'all' => 'All Pickup',
        'ready' => 'Ready',
        'ready_for_pickup' => 'Awaiting Customer',
        'completed' => 'Completed',
    ],
];
$currentStatusOptions = $statusOptionsByTab[$activeTab] ?? $statusOptionsByTab['queue'];

$buildUrl = static function (array $overrides = []) use ($ordersBaseUrl, $activeTab, $statusFilter, $paymentFilter, $q): string {
    $params = [
        'tab' => $overrides['tab'] ?? $activeTab,
    ];
    $st = array_key_exists('status', $overrides) ? $overrides['status'] : $statusFilter;
    if ($st !== 'all' && $st !== '') {
        $params['status'] = $st;
    }
    $pm = array_key_exists('payment', $overrides) ? $overrides['payment'] : $paymentFilter;
    if ($pm !== 'all' && $pm !== '') {
        $params['payment'] = $pm;
    }
    $search = array_key_exists('q', $overrides) ? $overrides['q'] : $q;
    if ($search !== '') {
        $params['q'] = $search;
    }
    return $ordersBaseUrl . '?' . http_build_query($params);
};
$waitingPillActive = ($activeTab === 'delivery' && $statusFilter === 'waiting_handover');
?>

<div class="page-head" style="display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 1rem; margin-bottom: 1.25rem;">
  <div>
    <h1>Orders</h1>
  </div>
</div>

<?php
$waitingHandoverOrders = is_array($waitingHandoverOrders ?? null) ? $waitingHandoverOrders : [];
$waitingHandoverTotal = 0.0;
foreach ($waitingHandoverOrders as $who) {
    $waitingHandoverTotal += (float)($who['remittable_amount'] ?? 0);
}
?>
<!-- Three Tabs: Order Queue (default), Delivery Orders, Pickup Orders -->
<div style="display: flex; align-items: center; justify-content: space-between; gap: 1rem; flex-wrap: wrap; border-bottom: 1px solid var(--line, #e5e7eb); margin-bottom: 1.25rem;">
  <nav class="tabs" style="margin-bottom: 0; border-bottom: 0;" role="tablist" aria-label="Order queue selector">
    <?php foreach ($tabs as $tabKey => $tabLabel): ?>
      <a href="<?= e($buildUrl(['tab' => $tabKey, 'status' => 'all'])) ?>"
         class="tab-link <?= $activeTab === $tabKey ? 'is-active' : '' ?>"
         role="tab"
         aria-selected="<?= $activeTab === $tabKey ? 'true' : 'false' ?>">
        <?= e($tabLabel) ?> <span data-async-stat="tab_count_<?= e($tabKey) ?>">(<?= (int)($tabCounts[$tabKey] ?? 0) ?>)</span>
      </a>
    <?php endforeach; ?>
  </nav>
  <?php if ($activeTab === 'delivery'): ?>
    <button type="button"
            class="btn primary btn-sm"
            id="recep-bulk-receive-btn"
            data-modal-open="recep-bulk-receive-modal"
            style="margin-bottom: 0.45rem;">
      Bulk Receive
    </button>
  <?php endif; ?>
</div>

<!-- Orders Table & Integrated Filter Bar -->
<section class="card" style="margin-bottom: 2rem;">
  <div style="margin-bottom: 1.25rem;">
    <form method="get"
          action="<?= e($ordersBaseUrl) ?>"
          style="display: flex; align-items: center; justify-content: space-between; gap: 0.75rem; flex-wrap: wrap;"
          data-async-form
          data-async-target="receptionist-orders-results">
      <input type="hidden" name="tab" value="<?= e($activeTab) ?>" data-async-tab-input>

      <div class="field" style="margin: 0; min-width: 220px; flex: 1; max-width: 380px;">
        <div class="search-input-wrap">
          <svg class="search-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
            <circle cx="11" cy="11" r="8"></circle>
            <line x1="21" y1="21" x2="16.65" y2="16.65"></line>
          </svg>
          <input id="order-search"
                 type="search"
                 name="q"
                 value="<?= e($q) ?>"
                 data-default-value=""
                 aria-label="Search Order #, Customer, Phone, or Email"
                 placeholder="Search Order ID, Customer Name, Phone..."
                 class="search-input">
        </div>
      </div>

      <div style="display: flex; align-items: center; gap: 0.75rem; flex-wrap: wrap;">
        <div class="field" style="margin: 0; width: 160px;">
          <select id="payment-filter" name="payment" data-default-value="all" aria-label="Filter by Payment Method" style="width: 100%;">
            <option value="all" <?= $paymentFilter === 'all' ? 'selected' : '' ?>>All Payments</option>
            <option value="cod" <?= $paymentFilter === 'cod' ? 'selected' : '' ?>>COD</option>
            <option value="online" <?= $paymentFilter === 'online' ? 'selected' : '' ?>>Online</option>
          </select>
        </div>

        <div class="field" style="margin: 0; width: 195px;">
          <select id="status-filter" name="status" data-default-value="all" aria-label="Filter by Status" style="width: 100%;">
            <?php foreach ($currentStatusOptions as $optVal => $optLabel): ?>
              <option value="<?= e($optVal) ?>" <?= $statusFilter === $optVal ? 'selected' : '' ?>><?= e($optLabel) ?></option>
            <?php endforeach; ?>
          </select>
        </div>
      </div>
    </form>
  </div>

  <div id="receptionist-orders-results" data-async-region="receptionist-orders-results">
    <?php require __DIR__ . '/_orders_results.php'; ?>
  </div>
</section>

<!-- Bulk Receive Remittance Modal -->
<dialog class="modal modal-wide" id="recep-bulk-receive-modal" aria-labelledby="recep-bulk-receive-title">
  <div class="modal-head">
    <h3 id="recep-bulk-receive-title" style="margin: 0;">Bulk Receive</h3>
    <button type="button" class="btn ghost btn-sm" data-modal-close aria-label="Close dialog">&times;</button>
  </div>
  <form method="post" action="<?= e($ordersBaseUrl) ?>/bulk-confirm-remittance" style="margin: 0;">
    <?= \App\Core\CSRF::field() ?>
    <div class="modal-body">
      <?php if ($waitingHandoverOrders === []): ?>
        <p class="muted" style="margin: 0;">There are currently no orders with status Waiting Handover.</p>
      <?php else: ?>
        <p style="margin: 0 0 1rem 0; font-weight: 600;">Have you received remittance for these orders?</p>
        <?php foreach ($waitingHandoverOrders as $who): ?>
          <input type="hidden" name="order_ids[]" value="<?= (int)$who['order_id'] ?>">
        <?php endforeach; ?>
        <div class="table-wrap" style="margin-bottom: 0.75rem;">
          <table>
            <thead>
              <tr>
                <th>Order</th>
                <th>Customer</th>
                <th>Delivery Personnel</th>
                <th>Status</th>
                <th style="text-align: right;">Remittance</th>
              </tr>
            </thead>
            <tbody>
              <?php foreach ($waitingHandoverOrders as $who): ?>
                <tr>
                  <td class="tabular"><strong>#ORD-<?= (int)$who['order_id'] ?></strong></td>
                  <td><?= e((string)$who['customer_name']) ?></td>
                  <td><?= e($who['delivery_employee_name'] !== '' ? (string)$who['delivery_employee_name'] : '—') ?></td>
                  <td><span class="status warn">Waiting Handover</span></td>
                  <td class="tabular" style="text-align: right;"><strong>₱<?= number_format((float)$who['remittable_amount'], 2) ?></strong></td>
                </tr>
              <?php endforeach; ?>
            </tbody>
          </table>
        </div>
        <div class="caption muted" style="text-align: right; font-weight: 600;">
          <?= count($waitingHandoverOrders) ?> order<?= count($waitingHandoverOrders) === 1 ? '' : 's' ?> &middot; Total: ₱<?= number_format($waitingHandoverTotal, 2) ?>
        </div>
      <?php endif; ?>
    </div>
    <div class="modal-foot" style="display: flex; justify-content: flex-end; gap: 0.5rem;">
      <button type="button" class="btn ghost btn-sm" data-modal-close>Cancel</button>
      <?php if ($waitingHandoverOrders !== []): ?>
        <button type="submit" class="btn primary btn-sm">Confirm</button>
      <?php endif; ?>
    </div>
  </form>
</dialog>

<style>
.orders-remit-pill {
  display: inline-flex;
  align-items: center;
  gap: 0.45rem;
  padding: 0.45rem 0.95rem;
  border-radius: 999px;
  font-size: 0.85rem;
  font-weight: 700;
  text-decoration: none;
  transition: transform 140ms ease, box-shadow 140ms ease, background-color 140ms ease;
  font-variant-numeric: tabular-nums;
  white-space: nowrap;
}
.orders-remit-pill--amber {
  background: #fef3c7;
  color: #92400e;
  border: 1px solid #f59e0b;
}
.orders-remit-pill--amber:hover,
.orders-remit-pill--amber.is-active {
  background: #fde68a;
  color: #78350f;
  box-shadow: 0 2px 8px rgba(217, 119, 6, 0.22);
}
.order-table-row:hover {
  background: var(--color-bg-subtle, #f9fafb);
}
.bulk-remit-bar {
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
.bulk-remit-bar[hidden] {
  display: none;
}
</style>
<script>
(function () {
  var formatPeso = function (v) {
    return '₱' + Number(v || 0).toLocaleString('en-PH', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
  };
  var syncBulkBar = function (root) {
    if (!root) return;
    var bar = root.querySelector('[data-bulk-remit-bar]');
    var selectAll = root.querySelector('[data-bulk-remit-all]');
    var boxes = Array.prototype.slice.call(root.querySelectorAll('[data-bulk-remit-item]'));
    var countEl = root.querySelector('[data-bulk-remit-summary]');
    var idsWrap = root.querySelector('[data-bulk-remit-inputs]');
    if (!bar || !idsWrap) return;

    var checked = boxes.filter(function (b) { return b.checked; });
    var total = checked.reduce(function (acc, b) {
      return acc + (parseFloat(b.getAttribute('data-remit-amount') || '0') || 0);
    }, 0);

    idsWrap.innerHTML = '';
    checked.forEach(function (b) {
      var inp = document.createElement('input');
      inp.type = 'hidden';
      inp.name = 'order_ids[]';
      inp.value = b.value;
      idsWrap.appendChild(inp);
    });

    if (countEl) {
      countEl.textContent = checked.length + ' order' + (checked.length === 1 ? '' : 's') + ' selected · Total: ' + formatPeso(total);
    }
    bar.hidden = checked.length === 0;
    if (selectAll) {
      selectAll.checked = boxes.length > 0 && checked.length === boxes.length;
      selectAll.indeterminate = checked.length > 0 && checked.length < boxes.length;
    }
  };

  document.addEventListener('change', function (ev) {
    var t = ev.target;
    if (!t) return;
    if (t.matches('[data-bulk-remit-all]')) {
      var region = t.closest('[data-bulk-remit-scope]');
      if (!region) return;
      region.querySelectorAll('[data-bulk-remit-item]').forEach(function (cb) {
        cb.checked = t.checked;
      });
      syncBulkBar(region);
    } else if (t.matches('[data-bulk-remit-item]')) {
      syncBulkBar(t.closest('[data-bulk-remit-scope]'));
    }
  });
})();
</script>
