<?php
require __DIR__ . '/_nav.php';
$activeSalesTab = $salesTab ?? 'walkin';
$q = $searchQuery ?? '';
$walkInSales = $walkInSales ?? [];
$onlineDeliveryOrders = $onlineDeliveryOrders ?? [];
$onlinePickupOrders = $onlinePickupOrders ?? [];
$salesBasePath = $salesBasePath ?? '/manager/sales';
$baseQuerySep = (!empty($unitQuery) && !str_contains($salesBasePath, '/units/')) ? '&' : '?';
$salesBaseWithUnit = $salesBasePath . (!str_contains($salesBasePath, '/units/') ? $unitQuery : '');
?>

<div class="page-head">
  <div>
    <p class="eyebrow">Transaction Management</p>
    <h1>Sales</h1>
    <p class="muted">Successful customer transactions organized across Walk-in, Online — Delivery, and Online — Pick-up channels.</p>
  </div>
</div>

<!-- Segmented Control for Sales Categories -->
<div style="display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 1rem; margin-bottom: 1.5rem;">
  <div class="tabs" role="tablist" aria-label="Sales channel selector">
    <a href="<?= e($salesBaseWithUnit . $baseQuerySep . 'tab=walkin') ?>"
       class="tab-link <?= $activeSalesTab === 'walkin' ? 'is-active' : '' ?>"
       role="tab"
       aria-selected="<?= $activeSalesTab === 'walkin' ? 'true' : 'false' ?>"
       data-async-link
       data-async-target="manager-sales-results"
       data-async-tab="walkin">
      <span class="meta-label">Walk-in</span>
      <span data-async-stat="walkin_count" data-async-stat-template="Walk-in ({value})">Walk-in (<?= count($walkInSales) ?>)</span>
    </a>
    <a href="<?= e($salesBaseWithUnit . $baseQuerySep . 'tab=delivery') ?>"
       class="tab-link <?= $activeSalesTab === 'delivery' ? 'is-active' : '' ?>"
       role="tab"
       aria-selected="<?= $activeSalesTab === 'delivery' ? 'true' : 'false' ?>"
       data-async-link
       data-async-target="manager-sales-results"
       data-async-tab="delivery">
      <span class="meta-label">Delivery</span>
      <span data-async-stat="delivery_count" data-async-stat-template="Online — Delivery ({value})">Online — Delivery (<?= count($onlineDeliveryOrders) ?>)</span>
    </a>
    <a href="<?= e($salesBaseWithUnit . $baseQuerySep . 'tab=pickup') ?>"
       class="tab-link <?= $activeSalesTab === 'pickup' ? 'is-active' : '' ?>"
       role="tab"
       aria-selected="<?= $activeSalesTab === 'pickup' ? 'true' : 'false' ?>"
       data-async-link
       data-async-target="manager-sales-results"
       data-async-tab="pickup">
      <span class="meta-label">Pick-up</span>
      <span data-async-stat="pickup_count" data-async-stat-template="Online — Pick-up ({value})">Online — Pick-up (<?= count($onlinePickupOrders) ?>)</span>
    </a>
  </div>

  <!-- Search Controls -->
  <form method="get"
        action="<?= e($salesBasePath) ?>"
        class="row"
        style="gap: 0.5rem; align-items: center;"
        data-async-form
        data-async-target="manager-sales-results">
    <?php if (!empty($isSuper) && !str_contains($salesBasePath, '/units/')): ?>
      <input type="hidden" name="unit_id" value="<?= (int)$unitId ?>">
    <?php endif; ?>
    <input type="hidden" name="tab" value="<?= e($activeSalesTab) ?>" data-async-tab-input>

    <div class="search-input-wrap" style="width: 280px;">
      <svg class="search-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
        <circle cx="11" cy="11" r="8"></circle>
        <line x1="21" y1="21" x2="16.65" y2="16.65"></line>
      </svg>
      <input type="search"
             name="q"
             value="<?= e($q) ?>"
             data-default-value=""
             placeholder="Search reference, customer..."
             class="search-input"
             style="height: 36px;">
    </div>
  </form>
</div>

<div id="manager-sales-results" data-async-region="manager-sales-results">
  <?php require __DIR__ . '/_sales_results.php'; ?>
</div>
