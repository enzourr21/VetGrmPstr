<?php
require __DIR__ . '/_nav.php';
$q = $searchQuery ?? '';
$ordersTab = $ordersTab ?? 'queue';
$status = $statusFilter ?? 'all';
$paymentFilter = $paymentFilter ?? 'all';
$tabCounts = is_array($tabCounts ?? null) ? $tabCounts : ['queue' => 0, 'delivery' => 0, 'pickup' => 0, 'voided' => 0];

$tabs = [
    'queue' => 'Order Queue',
    'delivery' => 'Delivery Orders',
    'pickup' => 'Pickup Orders',
    'voided' => 'Voided Orders',
];

$statusOptionsByTab = [
    'queue' => [
        'all' => 'All Queue',
        'pending' => 'Pending',
        'cancelled' => 'Cancelled',
    ],
    'delivery' => [
        'all' => 'All Delivery',
        'ready' => 'Ready',
        'out_for_delivery' => 'Out for Delivery',
        'delivery_failed' => 'Delivery Failed',
        'pending_remittance' => 'Pending Remittance',
        'completed' => 'Completed',
    ],
    'pickup' => [
        'all' => 'All Pickup',
        'ready' => 'Ready',
        'ready_for_pickup' => 'Awaiting Customer',
        'completed' => 'Completed',
    ],
    'voided' => [
        'all' => 'All Voided',
    ],
];
$currentStatusOptions = $statusOptionsByTab[$ordersTab] ?? $statusOptionsByTab['queue'];

$buildMgrOrdersUrl = static function (array $overrides = []) use ($isSuper, $unitId, $ordersTab, $status, $paymentFilter, $q): string {
    $params = [];
    if (!empty($isSuper)) {
        $params['unit_id'] = (int)$unitId;
    }
    $params['tab'] = $overrides['tab'] ?? $ordersTab;
    $st = array_key_exists('status', $overrides) ? $overrides['status'] : $status;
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
    return '/manager/orders' . ($params !== [] ? '?' . http_build_query($params) : '');
};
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
$bmBulkReceiveAction = ((!empty($isSuper) && str_contains((string)($_SERVER['REQUEST_URI'] ?? ''), '/manager/units/'))
    ? '/manager/units/' . (int)$unitId . '/orders/bulk-confirm-remittance'
    : '/manager/orders/bulk-confirm-remittance' . ($unitQuery ?? ''));
?>
<!-- Four Tabs: Order Queue (default), Delivery Orders, Pickup Orders, Voided Orders -->
<div style="display: flex; align-items: center; justify-content: space-between; gap: 1rem; flex-wrap: wrap; border-bottom: 1px solid var(--line, #e5e7eb); margin-bottom: 1.25rem;">
  <nav class="tabs" style="margin-bottom: 0; border-bottom: 0;" role="tablist" aria-label="Order queue selector">
    <?php foreach ($tabs as $tabKey => $tabLabel): ?>
      <a href="<?= e($buildMgrOrdersUrl(['tab' => $tabKey, 'status' => 'all'])) ?>"
         class="tab-link <?= $ordersTab === $tabKey ? 'is-active' : '' ?>"
         role="tab"
         aria-selected="<?= $ordersTab === $tabKey ? 'true' : 'false' ?>"
         data-mgr-orders-tab="<?= e($tabKey) ?>">
        <?= e($tabLabel) ?> <span data-mgr-tab-count="<?= e($tabKey) ?>">(<?= (int)($tabCounts[$tabKey] ?? 0) ?>)</span>
      </a>
    <?php endforeach; ?>
  </nav>
  <button type="button"
          class="btn primary btn-sm"
          id="mgr-bulk-receive-btn"
          data-modal-open="mgr-bulk-receive-modal"
          style="margin-bottom: 0.45rem;"
          <?= $ordersTab === 'delivery' ? '' : 'hidden' ?>>
    Bulk Receive
  </button>
</div>

<!-- Orders Table & Integrated Filter Bar -->
<section class="card">
  <div style="margin-bottom: 1.25rem;">
    <form method="get"
          action="/manager/orders"
          id="mgr-orders-filter-form"
          data-mgr-orders-filter-form
          style="display: flex; align-items: center; justify-content: space-between; gap: 0.75rem; flex-wrap: wrap;">
      <?php if (!empty($isSuper)): ?>
        <input type="hidden" name="unit_id" value="<?= (int)$unitId ?>">
      <?php endif; ?>
      <input type="hidden" name="tab" id="mgr-orders-tab-input" value="<?= e($ordersTab) ?>">

      <div class="field" style="margin: 0; min-width: 220px; flex: 1; max-width: 380px;">
        <div class="search-input-wrap">
          <svg class="search-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
            <circle cx="11" cy="11" r="8"></circle>
            <line x1="21" y1="21" x2="16.65" y2="16.65"></line>
          </svg>
          <input id="order-search" type="search" name="q" value="<?= e($q) ?>" aria-label="Search Order #, Customer, Phone, or Email" placeholder="Search Order ID, Customer Name, Phone..." class="search-input">
        </div>
      </div>

      <div style="display: flex; align-items: center; gap: 0.75rem; flex-wrap: wrap;">
        <div class="field" style="margin: 0; width: 160px;">
          <select id="payment-filter" name="payment" aria-label="Filter by Payment Method" style="width: 100%;">
            <option value="all" <?= $paymentFilter === 'all' ? 'selected' : '' ?>>All Payments</option>
            <option value="cod" <?= $paymentFilter === 'cod' ? 'selected' : '' ?>>COD</option>
            <option value="online" <?= $paymentFilter === 'online' ? 'selected' : '' ?>>Online</option>
          </select>
        </div>

        <div class="field" style="margin: 0; width: 195px;">
          <select id="order-status" name="status" aria-label="Filter by Status" style="width: 100%;">
            <?php foreach ($currentStatusOptions as $optVal => $optLabel): ?>
              <option value="<?= e($optVal) ?>" <?= $status === $optVal ? 'selected' : '' ?>><?= e($optLabel) ?></option>
            <?php endforeach; ?>
          </select>
        </div>
      </div>
    </form>
  </div>

  <div id="mgr-orders-results" data-mgr-orders-results style="transition: opacity 150ms ease;">
    <?php require __DIR__ . '/_orders_results.php'; ?>
  </div>
</section>

<!-- Bulk Receive Remittance Modal -->
<dialog class="modal modal-wide" id="mgr-bulk-receive-modal" aria-labelledby="mgr-bulk-receive-title">
  <div class="modal-head">
    <h3 id="mgr-bulk-receive-title" style="margin: 0;">Bulk Receive</h3>
    <button type="button" class="btn ghost btn-sm" data-modal-close aria-label="Close dialog">&times;</button>
  </div>
  <form method="post" action="<?= e($bmBulkReceiveAction) ?>" style="margin: 0;">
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
  var form = document.getElementById('mgr-orders-filter-form');
  var results = document.getElementById('mgr-orders-results');
  var tabInput = document.getElementById('mgr-orders-tab-input');
  var searchInput = document.getElementById('order-search');
  var paymentSelect = document.getElementById('payment-filter');
  var statusSelect = document.getElementById('order-status');
  var tabLinks = document.querySelectorAll('[data-mgr-orders-tab]');
  if (!form || !results || !tabInput) return;

  var statusOptionsByTab = <?= json_encode($statusOptionsByTab, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?>;
  var activeController = null;
  var searchTimer = null;

  var fmtPeso = function (v) {
    return '₱' + Number(v || 0).toLocaleString('en-PH', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
  };

  function syncBulkSelection() {
    var scope = results.querySelector('[data-bm-bulk-scope]');
    if (!scope) return;
    var bar = scope.querySelector('[data-bm-bulk-bar]');
    var selAll = scope.querySelector('[data-bm-bulk-all]');
    var sumEl = scope.querySelector('[data-bm-bulk-summary]');
    var inputsEl = scope.querySelector('[data-bm-bulk-inputs]');
    if (!bar || !inputsEl) return;

    var boxes = Array.prototype.slice.call(scope.querySelectorAll('[data-bm-bulk-item]'));
    var checked = boxes.filter(function (b) { return b.checked; });
    var total = checked.reduce(function (a, b) {
      return a + (parseFloat(b.getAttribute('data-remit-amount') || '0') || 0);
    }, 0);

    inputsEl.innerHTML = '';
    checked.forEach(function (b) {
      var i = document.createElement('input');
      i.type = 'hidden';
      i.name = 'order_ids[]';
      i.value = b.value;
      inputsEl.appendChild(i);
    });
    if (sumEl) {
      sumEl.textContent = checked.length + ' order' + (checked.length === 1 ? '' : 's') + ' selected · Total: ' + fmtPeso(total);
    }
    bar.hidden = checked.length === 0;
    if (selAll) {
      selAll.checked = boxes.length > 0 && checked.length === boxes.length;
      selAll.indeterminate = checked.length > 0 && checked.length < boxes.length;
    }
  }

  results.addEventListener('change', function (ev) {
    if (ev.target && ev.target.matches('[data-bm-bulk-all]')) {
      results.querySelectorAll('[data-bm-bulk-item]').forEach(function (b) {
        b.checked = ev.target.checked;
      });
      syncBulkSelection();
    } else if (ev.target && ev.target.matches('[data-bm-bulk-item]')) {
      syncBulkSelection();
    }
  });

  function rebuildStatusOptions(tabKey, selectedVal) {
    if (!statusSelect) return;
    var opts = statusOptionsByTab[tabKey] || statusOptionsByTab.queue || { all: 'All' };
    statusSelect.innerHTML = '';
    Object.keys(opts).forEach(function (val) {
      var opt = document.createElement('option');
      opt.value = val;
      opt.textContent = opts[val];
      if (val === selectedVal) opt.selected = true;
      statusSelect.appendChild(opt);
    });
  }

  function setActiveTabUI(tabKey) {
    tabLinks.forEach(function (a) {
      var isActive = a.getAttribute('data-mgr-orders-tab') === tabKey;
      a.classList.toggle('is-active', isActive);
      a.setAttribute('aria-selected', isActive ? 'true' : 'false');
    });
    var bulkReceiveBtn = document.getElementById('mgr-bulk-receive-btn');
    if (bulkReceiveBtn) {
      bulkReceiveBtn.hidden = (tabKey !== 'delivery');
    }
  }

  function buildUrl(includeAjax, pageOverride) {
    var params = new URLSearchParams();
    var unitEl = form.querySelector('input[name="unit_id"]');
    if (unitEl && unitEl.value) params.set('unit_id', unitEl.value);
    var t = tabInput.value || 'queue';
    params.set('tab', t);
    if (statusSelect && statusSelect.value && statusSelect.value !== 'all') {
      params.set('status', statusSelect.value);
    }
    if (paymentSelect && paymentSelect.value && paymentSelect.value !== 'all') {
      params.set('payment', paymentSelect.value);
    }
    if (searchInput && searchInput.value.trim() !== '') {
      params.set('q', searchInput.value.trim());
    }
    if (pageOverride && pageOverride > 1) {
      params.set('page', String(pageOverride));
    }
    if (includeAjax) {
      params.set('ajax', '1');
    }
    return '/manager/orders?' + params.toString();
  }

  function refreshOrdersInPlace(pageOverride) {
    var displayUrl = buildUrl(false, pageOverride);
    var ajaxUrl = buildUrl(true, pageOverride);

    if (activeController && typeof activeController.abort === 'function') {
      activeController.abort();
    }
    activeController = typeof AbortController !== 'undefined' ? new AbortController() : null;

    results.style.opacity = '0.55';
    results.setAttribute('aria-busy', 'true');

    fetch(ajaxUrl, {
      credentials: 'same-origin',
      headers: {
        'Accept': 'application/json',
        'X-Requested-With': 'XMLHttpRequest'
      },
      signal: activeController ? activeController.signal : undefined
    })
      .then(function (res) {
        if (!res.ok) throw new Error('HTTP ' + res.status);
        return res.json();
      })
      .then(function (data) {
        if (!data || !data.ok || typeof data.html !== 'string') {
          throw new Error('Invalid orders response');
        }
        results.innerHTML = data.html;
        results.style.opacity = '1';
        results.removeAttribute('aria-busy');

        if (data.tab) {
          tabInput.value = data.tab;
          setActiveTabUI(data.tab);
        }
        if (data.tab_counts) {
          Object.keys(data.tab_counts).forEach(function (k) {
            var span = document.querySelector('[data-mgr-tab-count="' + k + '"]');
            if (span) span.textContent = '(' + data.tab_counts[k] + ')';
          });
        }
        syncBulkSelection();

        if (window.history && typeof window.history.replaceState === 'function') {
          window.history.replaceState(null, '', displayUrl);
        }
      })
      .catch(function (err) {
        if (err && err.name === 'AbortError') return;
        results.style.opacity = '1';
        results.removeAttribute('aria-busy');
        window.location.href = displayUrl;
      });
  }

  tabLinks.forEach(function (link) {
    link.addEventListener('click', function (ev) {
      if (ev.metaKey || ev.ctrlKey || ev.shiftKey || ev.altKey || ev.button !== 0) return;
      ev.preventDefault();
      var nextTab = link.getAttribute('data-mgr-orders-tab') || 'queue';
      tabInput.value = nextTab;
      setActiveTabUI(nextTab);
      rebuildStatusOptions(nextTab, 'all');
      refreshOrdersInPlace();
    });
  });

  if (paymentSelect) {
    paymentSelect.addEventListener('change', function () {
      refreshOrdersInPlace();
    });
  }
  if (statusSelect) {
    statusSelect.addEventListener('change', function () {
      refreshOrdersInPlace();
    });
  }
  if (searchInput) {
    searchInput.addEventListener('input', function () {
      if (searchTimer) window.clearTimeout(searchTimer);
      searchTimer = window.setTimeout(function () {
        refreshOrdersInPlace();
      }, 280);
    });
  }
  results.addEventListener('click', function (ev) {
    var pgLink = ev.target && ev.target.closest('.pagination-bar a[href]');
    if (!pgLink || ev.metaKey || ev.ctrlKey || ev.shiftKey || ev.altKey || ev.button !== 0) return;
    ev.preventDefault();
    try {
      var u = new URL(pgLink.href, window.location.origin);
      var p = parseInt(u.searchParams.get('page') || '1', 10);
      refreshOrdersInPlace(isNaN(p) || p < 1 ? 1 : p);
    } catch (e) {
      window.location.href = pgLink.href;
    }
  });

  form.addEventListener('submit', function (ev) {
    ev.preventDefault();
    if (searchTimer) window.clearTimeout(searchTimer);
    refreshOrdersInPlace();
  });
})();
</script>
