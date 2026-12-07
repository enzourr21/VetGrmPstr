<?php
$title = $title ?? 'Orders · Pet Store Receptionist';
$activeTab = $activeTab ?? 'all';
$statusFilter = $statusFilter ?? 'all';
$q = $searchQuery ?? '';

$tabs = [
    'all' => 'All Orders',
    'delivery' => 'Delivery Orders',
    'pickup' => 'Pickup Orders',
    'void' => 'Voided Orders',
];

$buildTabUrl = function (string $t) use ($statusFilter, $q): string {
    $params = ['tab' => $t];
    if ($statusFilter !== 'all' && $statusFilter !== '') {
        $params['status'] = $statusFilter;
    }
    if ($q !== '') {
        $params['q'] = $q;
    }
    return '/petstore/receptionist/orders?' . http_build_query($params);
};
?>

<div class="page-head" style="margin-bottom: 1.5rem;">
  <div>
    <p class="eyebrow">Pet Store Workspace</p>
    <h1>Orders</h1>
    <p class="muted">Manage over-the-counter customer pickup orders and coordinate delivery rescheduling with customers.</p>
  </div>
</div>

<!-- Four Tabs: All Orders, Delivery Orders, Pickup Orders, Voided Orders -->
<nav class="tabs" style="margin-bottom: 1.5rem;" role="tablist" aria-label="Order fulfillment selector">
  <?php foreach ($tabs as $tabKey => $tabLabel): ?>
    <a href="<?= e($buildTabUrl($tabKey)) ?>"
       class="tab-link <?= $activeTab === $tabKey ? 'is-active' : '' ?>"
       role="tab"
       aria-selected="<?= $activeTab === $tabKey ? 'true' : 'false' ?>"
       data-async-link
       data-async-target="receptionist-orders-results"
       data-async-tab="<?= e($tabKey) ?>">
      <?= e($tabLabel) ?>
    </a>
  <?php endforeach; ?>
</nav>

<!-- Orders Table & Integrated Filter Bar -->
<section class="card" style="margin-bottom: 2rem;">
  <div class="row" style="justify-content: space-between; align-items: flex-end; gap: 1rem; margin-bottom: 1.25rem; flex-wrap: wrap;">
    <div>
      <h2 style="margin: 0; font-size: 1.25rem;" data-async-stat="tab_heading"><?= e(($tabs[$activeTab] ?? 'Pet Store Orders') . ' (' . count($orders) . ')') ?></h2>
    </div>

    <form method="get"
          action="/petstore/receptionist/orders"
          class="row"
          style="gap: 0.75rem; align-items: flex-end; flex-wrap: wrap; flex: 1 1 420px; justify-content: flex-end;"
          data-async-form
          data-async-target="receptionist-orders-results">
      <input type="hidden" name="tab" value="<?= e($activeTab) ?>" data-async-tab-input>

      <div class="field" style="margin: 0; min-width: 240px; flex: 1; max-width: 340px;">
        <label for="order-search" class="caption" style="display: block; margin-bottom: 0.25rem;">Search Order #, Customer, Phone, or Email</label>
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
                 placeholder="Search Order ID, Customer Name, Phone..."
                 class="search-input">
        </div>
      </div>

      <div class="field" style="margin: 0; width: 190px;">
        <label for="status-filter" class="caption" style="display: block; margin-bottom: 0.25rem;">Filter by Status</label>
        <select id="status-filter" name="status" data-default-value="all" style="width: 100%;">
          <option value="all" <?= $statusFilter === 'all' ? 'selected' : '' ?>>All Statuses</option>
          <option value="pending" <?= $statusFilter === 'pending' ? 'selected' : '' ?>>Pending</option>
          <option value="confirmed" <?= $statusFilter === 'confirmed' ? 'selected' : '' ?>>Confirmed</option>
          <option value="ready_for_pickup" <?= $statusFilter === 'ready_for_pickup' ? 'selected' : '' ?>>Ready for Pickup</option>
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
</style>
