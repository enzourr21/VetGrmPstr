<?php
$unitName = $unitName ?? 'Pet Store';
$ordersBaseUrl = $ordersBaseUrl ?? '/petstore/receptionist/orders';
$title = $title ?? "Orders · {$unitName} Receptionist";
$activeTab = $activeTab ?? 'all';
$statusFilter = $statusFilter ?? 'all';
$remitFilter = $remitFilter ?? 'all';
$riderFilter = (int)($riderFilter ?? 0);
$codRiders = is_array($codRiders ?? null) ? $codRiders : [];
$q = $searchQuery ?? '';
$tabCounts = is_array($tabCounts ?? null) ? $tabCounts : [];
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

$tabs = [
    'all' => 'All Orders',
    'delivery' => 'Delivery Orders',
    'pickup' => 'Pickup Orders',
    'void' => 'Voided Orders',
];

$remitChips = [
    'all' => 'All Remittance',
    'waiting_handover' => 'Waiting Handover',
    'pending_remittance' => 'Pending Remittance',
    'received' => 'Received',
];

$buildUrl = static function (array $overrides = []) use ($ordersBaseUrl, $activeTab, $statusFilter, $remitFilter, $riderFilter, $q): string {
    $params = [
        'tab' => $overrides['tab'] ?? $activeTab,
    ];
    $st = $overrides['status'] ?? $statusFilter;
    if ($st !== 'all' && $st !== '') {
        $params['status'] = $st;
    }
    $rf = $overrides['remit_stage'] ?? $remitFilter;
    if ($rf !== 'all' && $rf !== '') {
        $params['remit_stage'] = $rf;
    }
    $rid = $overrides['rider_id'] ?? $riderFilter;
    if ((int)$rid > 0) {
        $params['rider_id'] = (int)$rid;
    }
    $search = $overrides['q'] ?? $q;
    if ($search !== '') {
        $params['q'] = $search;
    }
    return $ordersBaseUrl . '?' . http_build_query($params);
};
?>

<div class="page-head" style="margin-bottom: 1.25rem;">
  <div>
    <p class="eyebrow"><?= e($unitName) ?> Receptionist Workspace</p>
    <h1>Orders &amp; COD Remittances</h1>
    <p class="muted" style="margin: 0.2rem 0 0;">Manage retail pickup/delivery orders and confirm DP-delivered COD cash handovers for <?= e($unitName) ?>.</p>
  </div>
</div>

<!-- Receptionist Daily Remittance Tracker (Today in Asia/Manila — DP-Confirmed COD Deliveries Only) -->
<section class="card" style="margin-bottom: 1.5rem; padding: 1.15rem 1.35rem;" aria-label="Daily COD Remittance Tracker">
  <div style="display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 0.5rem; margin-bottom: 0.85rem;">
    <div>
      <h2 style="margin: 0; font-size: 1.05rem;">Daily COD Remittance Tracker</h2>
      <p class="caption muted" style="margin: 0.15rem 0 0;">Includes only DP-confirmed (Delivered) COD orders for <?= e($unitName) ?> today (Asia/Manila).</p>
    </div>
    <span class="meta-label"><?= e((string)($tracker['today_label'] ?? date('M j, Y'))) ?> · PHT</span>
  </div>
  <div style="display: grid; grid-template-columns: repeat(auto-fit, minmax(185px, 1fr)); gap: 0.85rem;">
    <div style="padding: 0.85rem 1rem; border-radius: 8px; border: 1px solid var(--line, #e2e8f0); background: var(--surface-subtle, #f8fafc);">
      <div class="caption muted" style="font-weight: 600;">Total COD Delivered Today</div>
      <div class="tabular" style="font-size: 1.35rem; font-weight: 800; color: var(--ink-strong, #0f172a); margin-top: 0.2rem;" data-async-stat="rec_tracker_delivered">₱<?= number_format((float)($tracker['total_delivered_today'] ?? 0), 2) ?></div>
      <div class="caption muted tabular" data-async-stat="rec_tracker_delivered_cnt"><?= (int)($tracker['total_count_today'] ?? 0) ?> order(s)</div>
    </div>
    <div style="padding: 0.85rem 1rem; border-radius: 8px; border: 1px solid #fde68a; background: #fffbeb;">
      <div class="caption" style="font-weight: 600; color: #92400e;">Waiting Handover (Pending from DP)</div>
      <div class="tabular" style="font-size: 1.35rem; font-weight: 800; color: #b45309; margin-top: 0.2rem;" data-async-stat="rec_tracker_waiting">₱<?= number_format((float)($tracker['waiting_handover_total'] ?? 0), 2) ?></div>
      <div class="caption tabular" style="color: #92400e;" data-async-stat="rec_tracker_waiting_cnt"><?= (int)($tracker['waiting_handover_count'] ?? 0) ?> order(s)</div>
    </div>
    <div style="padding: 0.85rem 1rem; border-radius: 8px; border: 1px solid #bfdbfe; background: #eff6ff;">
      <div class="caption" style="font-weight: 600; color: #1e40af;">Pending Remittance (Held for BM)</div>
      <div class="tabular" style="font-size: 1.35rem; font-weight: 800; color: #1d4ed8; margin-top: 0.2rem;" data-async-stat="rec_tracker_pending">₱<?= number_format((float)($tracker['pending_remittance_total'] ?? 0), 2) ?></div>
      <div class="caption tabular" style="color: #1e40af;" data-async-stat="rec_tracker_pending_cnt"><?= (int)($tracker['pending_remittance_count'] ?? 0) ?> order(s)</div>
    </div>
    <div style="padding: 0.85rem 1rem; border-radius: 8px; border: 1px solid #bbf7d0; background: #f0fdf4;">
      <div class="caption" style="font-weight: 600; color: #166534;">Received</div>
      <div class="tabular" style="font-size: 1.35rem; font-weight: 800; color: #15803d; margin-top: 0.2rem;" data-async-stat="rec_tracker_received">₱<?= number_format((float)($tracker['received_total'] ?? 0), 2) ?></div>
      <div class="caption tabular" style="color: #166534;" data-async-stat="rec_tracker_received_cnt"><?= (int)($tracker['received_count'] ?? 0) ?> order(s)</div>
    </div>
  </div>
</section>

<!-- Four Tabs: All Orders, Delivery Orders, Pickup Orders, Voided Orders -->
<nav class="tabs" style="margin-bottom: 1rem;" role="tablist" aria-label="Order fulfillment selector">
  <?php foreach ($tabs as $tabKey => $tabLabel): ?>
    <a href="<?= e($buildUrl(['tab' => $tabKey])) ?>"
       class="tab-link <?= $activeTab === $tabKey ? 'is-active' : '' ?>"
       role="tab"
       aria-selected="<?= $activeTab === $tabKey ? 'true' : 'false' ?>"
       data-async-link
       data-async-target="receptionist-orders-results"
       data-async-tab="<?= e($tabKey) ?>">
      <?= e($tabLabel) ?> <span data-async-stat="tab_count_<?= e($tabKey) ?>">(<?= (int)($tabCounts[$tabKey] ?? 0) ?>)</span>
    </a>
  <?php endforeach; ?>
</nav>

<!-- Quick COD Remittance Stage Filter Chips -->
<div class="row" style="gap: 0.5rem; margin-bottom: 1.25rem; flex-wrap: wrap; align-items: center;">
  <span class="caption muted" style="font-weight: 600;">COD Remittance:</span>
  <?php foreach ($remitChips as $chipKey => $chipLabel): ?>
    <a href="<?= e($buildUrl(['remit_stage' => $chipKey])) ?>"
       class="btn btn-sm <?= $remitFilter === $chipKey ? 'primary' : 'ghost' ?>"
       style="border-radius: 999px;">
      <?= e($chipLabel) ?>
    </a>
  <?php endforeach; ?>
</div>

<!-- Orders Table & Integrated Filter Bar -->
<section class="card" style="margin-bottom: 2rem;">
  <div class="row" style="justify-content: flex-end; align-items: center; gap: 0.75rem; margin-bottom: 1.25rem; flex-wrap: wrap;">
    <form method="get"
          action="<?= e($ordersBaseUrl) ?>"
          class="row"
          style="gap: 0.75rem; align-items: center; flex-wrap: wrap; flex: 1 1 520px; justify-content: flex-end;"
          data-async-form
          data-async-target="receptionist-orders-results">
      <input type="hidden" name="tab" value="<?= e($activeTab) ?>" data-async-tab-input>
      <input type="hidden" name="remit_stage" value="<?= e($remitFilter) ?>">

      <div class="field" style="margin: 0; min-width: 220px; flex: 1; max-width: 320px;">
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

      <?php if (!empty($codRiders)): ?>
      <div class="field" style="margin: 0; width: 195px;">
        <select id="rider-filter" name="rider_id" data-default-value="0" aria-label="Filter by Delivery Personnel" style="width: 100%;" onchange="this.form.submit()">
          <option value="0" <?= $riderFilter === 0 ? 'selected' : '' ?>>All Riders (DP)</option>
          <?php foreach ($codRiders as $rider): ?>
            <option value="<?= (int)$rider['employee_id'] ?>" <?= $riderFilter === (int)$rider['employee_id'] ? 'selected' : '' ?>>
              <?= e($rider['name']) ?>
            </option>
          <?php endforeach; ?>
        </select>
      </div>
      <?php endif; ?>

      <div class="field" style="margin: 0; width: 185px;">
        <select id="status-filter" name="status" data-default-value="all" aria-label="Filter by Status" style="width: 100%;">
          <option value="all" <?= $statusFilter === 'all' ? 'selected' : '' ?>>All Statuses</option>
          <option value="pending" <?= $statusFilter === 'pending' ? 'selected' : '' ?>>Pending</option>
          <option value="confirmed" <?= $statusFilter === 'confirmed' ? 'selected' : '' ?>>Ready</option>
          <option value="ready_for_pickup" <?= $statusFilter === 'ready_for_pickup' ? 'selected' : '' ?>>Awaiting Customer</option>
          <option value="out_for_delivery" <?= $statusFilter === 'out_for_delivery' ? 'selected' : '' ?>>Out for Delivery</option>
          <option value="delivery_failed" <?= $statusFilter === 'delivery_failed' ? 'selected' : '' ?>>Delivery Failed</option>
          <option value="completed" <?= $statusFilter === 'completed' ? 'selected' : '' ?>>Completed</option>
          <option value="cancelled" <?= $statusFilter === 'cancelled' ? 'selected' : '' ?>>Cancelled</option>
          <option value="void" <?= $statusFilter === 'void' ? 'selected' : '' ?>>Void</option>
        </select>
      </div>
    </form>
  </div>

  <div id="receptionist-orders-results" data-async-region="receptionist-orders-results">
    <?php require __DIR__ . '/_orders_results.php'; ?>
  </div>
</section>

<style>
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
