<?php
$title = $title ?? 'Deliveries · Pet Store';
$activeTab = $activeTab ?? 'queue';
$q = $searchQuery ?? '';
$isCourier = !empty($isCourier);
$todayDate = $todayDate ?? date('Y-m-d');
$tabCounts = is_array($tabCounts ?? null) ? $tabCounts : [];
$dpSummary = is_array($dpSummary ?? null) ? $dpSummary : [
    'pending_remittance_total' => 0.0,
    'pending_remittance_count' => 0,
    'all_time_earnings_total' => 0.0,
    'all_time_completed_count' => 0,
];

$tabs = [
    'queue' => 'Dispatch Queue',
    'active' => 'My Deliveries',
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
