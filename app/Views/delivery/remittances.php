<?php
$title = $title ?? 'Remittances · Pet Store Delivery';
$remitTab = $remitTab ?? 'all';
$q = $searchQuery ?? '';
$tabLabels = $tabLabels ?? [
    'all' => 'All',
    'received' => 'Received',
    'not_received' => 'Not Received',
];
$tabCounts = is_array($tabCounts ?? null) ? $tabCounts : [];
$cardHeading = $cardHeading ?? 'All Remittances';

$buildTabUrl = static function (string $t) use ($q): string {
    $params = ['tab' => $t];
    if ($q !== '') {
        $params['q'] = $q;
    }
    return '/delivery/remittances?' . http_build_query($params);
};
?>

<div class="page-head" style="margin-bottom: 1.5rem; align-items: center; gap: 1rem; flex-wrap: wrap;">
  <div>
    <h1>COD Remittances</h1>
  </div>
  <form method="get"
        action="/delivery/remittances"
        class="dlv-search-form"
        style="min-width: 260px; max-width: 340px;"
        data-async-form
        data-async-target="delivery-remittances-results">
    <input type="hidden" name="tab" value="<?= e($remitTab) ?>" data-async-tab-input>
    <label for="dlv-remit-search" class="sr">Search order number or customer</label>
    <div class="search-input-wrap">
      <svg class="search-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
        <circle cx="11" cy="11" r="8"></circle>
        <line x1="21" y1="21" x2="16.65" y2="16.65"></line>
      </svg>
      <input id="dlv-remit-search"
             type="search"
             name="q"
             value="<?= e($q) ?>"
             data-default-value=""
             placeholder="Search #ORD- or customer…"
             class="search-input">
    </div>
  </form>
</div>

<nav class="tabs" style="margin-bottom: 1.5rem;" role="tablist" aria-label="Remittance status filter">
  <?php foreach ($tabLabels as $tabKey => $tabLabel): ?>
    <a href="<?= e($buildTabUrl($tabKey)) ?>"
       class="tab-link <?= $remitTab === $tabKey ? 'is-active' : '' ?>"
       role="tab"
       aria-selected="<?= $remitTab === $tabKey ? 'true' : 'false' ?>"
       data-async-link
       data-async-target="delivery-remittances-results"
       data-async-tab="<?= e($tabKey) ?>">
      <?= e($tabLabel) ?> <span data-async-stat="tab_count_<?= e($tabKey) ?>">(<?= (int)($tabCounts[$tabKey] ?? 0) ?>)</span>
    </a>
  <?php endforeach; ?>
</nav>

<section class="card" style="margin-bottom: 2rem;">
  <div style="margin-bottom: 1rem;">
    <h2 class="dlv-list-heading" style="margin: 0;" data-async-stat="card_heading"><?= e($cardHeading) ?></h2>
  </div>

  <div id="delivery-remittances-results" data-async-region="delivery-remittances-results">
    <?php require __DIR__ . '/_remittances_results.php'; ?>
  </div>
</section>
