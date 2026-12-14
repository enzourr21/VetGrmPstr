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
        'pending' => 'Pending',
        'ready' => 'Ready',
        'out_for_delivery' => 'Out for Delivery',
        'delivery_failed' => 'Delivery Failed',
        'waiting_handover' => 'Waiting Handover',
        'completed' => 'Completed',
    ],
    'pickup' => [
        'all' => 'All Pickup',
        'pending' => 'Pending',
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
    <p class="eyebrow"><?= e($unitName) ?> Receptionist Workspace</p>
    <h1>Orders</h1>
    <p class="muted" style="margin: 0.2rem 0 0;">Manage retail pickup/delivery orders and confirm DP-delivered COD cash handovers for <?= e($unitName) ?>.</p>
  </div>
  <div>
    <a href="<?= e($buildUrl(['tab' => 'delivery', 'status' => 'waiting_handover', 'payment' => 'all', 'q' => ''])) ?>"
       class="orders-remit-pill orders-remit-pill--amber <?= $waitingPillActive ? 'is-active' : '' ?>"
       data-async-stat="rec_waiting_pill"
       title="View Delivery Orders waiting for DP COD cash handover">
      Waiting Handover: ₱<?= number_format($waitingTotal, 2) ?> (<?= $waitingCount ?>)
    </a>
  </div>
</div>

<!-- Three Tabs: Order Queue (default), Delivery Orders, Pickup Orders -->
<nav class="tabs" style="margin-bottom: 1.25rem;" role="tablist" aria-label="Order queue selector">
  <?php foreach ($tabs as $tabKey => $tabLabel): ?>
    <a href="<?= e($buildUrl(['tab' => $tabKey, 'status' => 'all'])) ?>"
       class="tab-link <?= $activeTab === $tabKey ? 'is-active' : '' ?>"
       role="tab"
       aria-selected="<?= $activeTab === $tabKey ? 'true' : 'false' ?>">
      <?= e($tabLabel) ?> <span data-async-stat="tab_count_<?= e($tabKey) ?>">(<?= (int)($tabCounts[$tabKey] ?? 0) ?>)</span>
    </a>
  <?php endforeach; ?>
</nav>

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
