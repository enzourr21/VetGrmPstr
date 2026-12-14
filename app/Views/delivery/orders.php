<?php
$title = $title ?? 'Deliveries · Pet Store';
$activeTab = $activeTab ?? 'queue';
$q = $searchQuery ?? '';
$isCourier = !empty($isCourier);
$todayDate = $todayDate ?? date('Y-m-d');
$tabCounts = is_array($tabCounts ?? null) ? $tabCounts : [];
$dpTracker = is_array($dpTracker ?? null) ? $dpTracker : [
    'today_label' => date('M j, Y'),
    'total_collected_today' => 0.0,
    'total_count_today' => 0,
    'pending_remittance_total' => 0.0,
    'pending_remittance_count' => 0,
    'received_total' => 0.0,
    'received_count' => 0,
];

$tabs = [
    'queue' => 'Dispatch Queue',
    'active' => 'My Deliveries',
    'history' => 'Delivery History',
];

$buildTabUrl = function (string $t) use ($q): string {
    $params = ['tab' => $t];
    if ($q !== '') {
        $params['q'] = $q;
    }
    return '/delivery/orders?' . http_build_query($params);
};
?>
<div class="page-head" style="margin-bottom: 1.25rem; align-items: center; gap: 1rem; flex-wrap: wrap;">
  <div>
    <h1>Deliveries</h1>
    <p class="muted" style="margin: 0.2rem 0 0;">Dispatch, deliver, and track today's COD cash remittances across Pet Store, Veterinary Clinic, and Grooming Salon.</p>
  </div>
  <div class="row" style="gap: 0.75rem; align-items: center; flex-wrap: wrap;">
    <?php if (!$isCourier): ?>
      <span class="status info" title="Operational courier actions require an active Pet Store Delivery Personnel role assignment.">Administrative Oversight Mode (Read-Only)</span>
    <?php endif; ?>
    <form method="get"
          action="/delivery/orders"
          class="dlv-search-form"
          style="min-width: 260px; max-width: 340px;"
          data-async-form
          data-async-target="delivery-orders-results">
      <input type="hidden" name="tab" value="<?= e($activeTab) ?>" data-async-tab-input>
      <label for="delivery-search" class="sr">Search orders by order number, customer, phone, or city</label>
      <div class="search-input-wrap">
        <svg class="search-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
          <circle cx="11" cy="11" r="8"></circle>
          <line x1="21" y1="21" x2="16.65" y2="16.65"></line>
        </svg>
        <input id="delivery-search"
               type="search"
               name="q"
               value="<?= e($q) ?>"
               data-default-value=""
               placeholder="Search order #, customer, phone, or city…"
               class="search-input">
      </div>
    </form>
  </div>
</div>

<!-- DP Daily Remittance Tracker (Today in Asia/Manila — DP-Confirmed COD Deliveries Only) -->
<section class="card" style="margin-bottom: 1.5rem; padding: 1.15rem 1.35rem;" aria-label="Daily COD Remittance Tracker">
  <div style="display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 0.5rem; margin-bottom: 0.85rem;">
    <div>
      <h2 style="margin: 0; font-size: 1.05rem;">Daily COD Remittance Tracker</h2>
      <p class="caption muted" style="margin: 0.15rem 0 0;">Counts only DP-confirmed (Delivered) COD orders from today (Asia/Manila).</p>
    </div>
    <span class="meta-label"><?= e((string)($dpTracker['today_label'] ?? date('M j, Y'))) ?> · PHT</span>
  </div>
  <div style="display: grid; grid-template-columns: repeat(auto-fit, minmax(190px, 1fr)); gap: 0.85rem;">
    <div style="padding: 0.85rem 1rem; border-radius: 8px; border: 1px solid var(--line, #e2e8f0); background: var(--surface-subtle, #f8fafc);">
      <div class="caption muted" style="font-weight: 600;">Total COD Collected Today</div>
      <div class="tabular" style="font-size: 1.45rem; font-weight: 800; color: var(--ink-strong, #0f172a); margin-top: 0.25rem;" data-async-stat="dp_tracker_collected">₱<?= number_format((float)($dpTracker['total_collected_today'] ?? 0), 2) ?></div>
      <div class="caption muted tabular" data-async-stat="dp_tracker_collected_cnt"><?= (int)($dpTracker['total_count_today'] ?? 0) ?> order(s)</div>
    </div>
    <div style="padding: 0.85rem 1rem; border-radius: 8px; border: 1px solid #fde68a; background: #fffbeb;">
      <div class="caption" style="font-weight: 600; color: #92400e;">Pending Remittance</div>
      <div class="tabular" style="font-size: 1.45rem; font-weight: 800; color: #b45309; margin-top: 0.25rem;" data-async-stat="dp_tracker_pending">₱<?= number_format((float)($dpTracker['pending_remittance_total'] ?? 0), 2) ?></div>
      <div class="caption tabular" style="color: #92400e;" data-async-stat="dp_tracker_pending_cnt"><?= (int)($dpTracker['pending_remittance_count'] ?? 0) ?> order(s)</div>
    </div>
    <div style="padding: 0.85rem 1rem; border-radius: 8px; border: 1px solid #bbf7d0; background: #f0fdf4;">
      <div class="caption" style="font-weight: 600; color: #166534;">Received</div>
      <div class="tabular" style="font-size: 1.45rem; font-weight: 800; color: #15803d; margin-top: 0.25rem;" data-async-stat="dp_tracker_received">₱<?= number_format((float)($dpTracker['received_total'] ?? 0), 2) ?></div>
      <div class="caption tabular" style="color: #166534;" data-async-stat="dp_tracker_received_cnt"><?= (int)($dpTracker['received_count'] ?? 0) ?> order(s)</div>
    </div>
  </div>
</section>

<nav class="tabs" style="margin-bottom: 1.5rem;" role="tablist" aria-label="Delivery queue selector">
  <?php foreach ($tabs as $tabKey => $tabLabel): ?>
    <a href="<?= e($buildTabUrl($tabKey)) ?>"
       class="tab-link <?= $activeTab === $tabKey ? 'is-active' : '' ?>"
       role="tab"
       aria-selected="<?= $activeTab === $tabKey ? 'true' : 'false' ?>"
       data-async-link
       data-async-target="delivery-orders-results"
       data-async-tab="<?= e($tabKey) ?>">
      <?= e($tabLabel) ?> <span data-async-stat="tab_count_<?= e($tabKey) ?>">(<?= (int)($tabCounts[$tabKey] ?? 0) ?>)</span>
    </a>
  <?php endforeach; ?>
</nav>

<section class="card" style="margin-bottom: 2rem;">
  <div style="margin-bottom: 1rem;">
    <h2 class="dlv-list-heading" style="margin: 0;" data-async-stat="card_heading"><?= e($tabs[$activeTab] ?? 'Deliveries') ?></h2>
  </div>

  <div id="delivery-orders-results" data-async-region="delivery-orders-results">
    <?php require __DIR__ . '/_orders_results.php'; ?>
  </div>
</section>

<dialog class="modal" id="delivery-fail-modal" aria-labelledby="delivery-fail-modal-title" style="max-width: 460px;">
  <div class="modal-head">
    <h3 id="delivery-fail-modal-title">Mark Delivery Failed</h3>
    <button type="button" class="btn ghost btn-sm" data-modal-close aria-label="Close dialog">&times;</button>
  </div>
  <div class="modal-body" style="padding: 1.35rem 1.5rem 1.5rem;">
    <form method="post" id="delivery-fail-form" action="" data-async-mutate data-async-target="delivery-orders-results" data-async-pending="Recording failure..." class="dlv-action-stack">
      <div class="async-form-errors" data-async-form-errors hidden></div>
      <?= \App\Core\CSRF::field() ?>

      <p class="caption muted" style="margin: 0;" data-dlv-fail-subtitle>
        Select the reason why this delivery attempt could not be completed.
      </p>

      <div class="od-alert od-alert-err" role="status" data-dlv-fail-final-warning hidden>
        <div class="od-alert-body">
          <strong>Final Attempt Notice</strong>
          <p class="od-alert-sub">Failing this final attempt will automatically mark this order as Void.</p>
        </div>
      </div>

      <div class="field" style="margin: 0;">
        <label for="delivery-fail-reason-select" class="caption" style="display: block; font-weight: 600; margin-bottom: 0.35rem;">
          Failure reason <span class="dlv-req">*</span>
        </label>
        <select id="delivery-fail-reason-select" name="delivery_failure_reason" required style="width: 100%;">
          <option value="">Select a reason…</option>
          <option value="Customer unavailable">Customer unavailable</option>
          <option value="Address or location issue">Address or location issue</option>
          <option value="COD payment issue">COD payment issue</option>
        </select>
      </div>

      <div class="dlv-inline-form-row" style="justify-content: flex-end; margin-top: 0.25rem;">
        <button type="button" class="btn ghost btn-sm" data-modal-close>Cancel</button>
        <button type="submit" class="btn danger btn-sm" data-dlv-fail-submit disabled>Fail Delivery</button>
      </div>
    </form>
  </div>
</dialog>
