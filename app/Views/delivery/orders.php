<?php
$title = $title ?? 'Delivery Orders · Pet Store';
$activeTab = $activeTab ?? 'queue';
$q = $searchQuery ?? '';
$isCourier = !empty($isCourier);
$todayDate = $todayDate ?? date('Y-m-d');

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

<div class="page-head" style="margin-bottom: 1.5rem;">
  <div>
    <p class="eyebrow">Pet Store Delivery Portal</p>
    <h1>Delivery Orders</h1>
    <p class="muted">Claim available Pet Store delivery orders, track active deliveries, and record delivery outcomes.</p>
  </div>
</div>

<?php if (!$isCourier): ?>
  <div class="alert alert-info" style="margin-bottom: 1.25rem;">
    <strong>Administrative Oversight Mode (Read-Only):</strong> Operational courier actions (dispatching, completing, or reporting failures) require an active Pet Store <code>DELIVERY_PERSONNEL</code> role assignment.
  </div>
<?php endif; ?>

<nav class="tabs" style="margin-bottom: 1.5rem;" role="tablist" aria-label="Delivery queue selector">
  <?php foreach ($tabs as $tabKey => $tabLabel): ?>
    <a href="<?= e($buildTabUrl($tabKey)) ?>"
       class="tab-link <?= $activeTab === $tabKey ? 'is-active' : '' ?>"
       role="tab"
       aria-selected="<?= $activeTab === $tabKey ? 'true' : 'false' ?>"
       data-async-link
       data-async-target="delivery-orders-results"
       data-async-tab="<?= e($tabKey) ?>">
      <?= e($tabLabel) ?>
    </a>
  <?php endforeach; ?>
</nav>

<section class="card" style="margin-bottom: 2rem;">
  <div class="row" style="justify-content: space-between; align-items: flex-end; gap: 1rem; margin-bottom: 1.25rem; flex-wrap: wrap;">
    <div>
      <h2 style="margin: 0; font-size: 1.25rem;" data-async-stat="tab_heading"><?= e(($tabs[$activeTab] ?? 'Delivery Orders') . ' (' . count($orders) . ')') ?></h2>
    </div>

    <form method="get"
          action="/delivery/orders"
          class="row"
          style="gap: 0.75rem; align-items: flex-end; flex-wrap: wrap; flex: 1 1 280px; max-width: 440px;"
          data-async-form
          data-async-target="delivery-orders-results">
      <input type="hidden" name="tab" value="<?= e($activeTab) ?>" data-async-tab-input>
      <div class="field" style="margin: 0; min-width: 220px; flex: 1;">
        <label for="delivery-search" class="caption" style="display: block; margin-bottom: 0.25rem;">Search Order #, Customer, Phone, or City</label>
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
                 placeholder="Search Order ID, Customer Name, Phone, City..."
                 class="search-input">
        </div>
      </div>
    </form>
  </div>

  <div id="delivery-orders-results" data-async-region="delivery-orders-results">
    <?php require __DIR__ . '/_orders_results.php'; ?>
  </div>
</section>

<style>
.order-table-row:hover {
  background: var(--color-bg-subtle, #f9fafb);
}
</style>
