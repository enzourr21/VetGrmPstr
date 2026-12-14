<?php
$title = $title ?? 'History · Delivery Portal';
$activeTab = $activeTab ?? 'deliveries';
$q = $searchQuery ?? '';
$tabCounts = is_array($tabCounts ?? null) ? $tabCounts : ['deliveries' => 0, 'remittances' => 0];

$tabs = [
    'deliveries' => 'Delivery History',
    'remittances' => 'Remittance History',
];

$buildTabUrl = static function (string $t) use ($q): string {
    $params = ['tab' => $t];
    if ($q !== '') {
        $params['q'] = $q;
    }
    return '/delivery/history?' . http_build_query($params);
};
?>
<div class="page-head" style="margin-bottom: 1.25rem; align-items: center; gap: 1rem; flex-wrap: wrap;">
  <div>
    <h1>History</h1>
  </div>
  <div class="row" style="gap: 0.75rem; align-items: center; flex-wrap: wrap;">
    <form method="get"
          action="/delivery/history"
          class="dlv-search-form"
          style="min-width: 260px; max-width: 340px;"
          data-async-form
          data-async-target="delivery-history-results">
      <input type="hidden" name="tab" value="<?= e($activeTab) ?>" data-async-tab-input>
      <label for="delivery-history-search" class="sr">Search order #, customer, barangay, or unit</label>
      <div class="search-input-wrap">
        <svg class="search-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
          <circle cx="11" cy="11" r="8"></circle>
          <line x1="21" y1="21" x2="16.65" y2="16.65"></line>
        </svg>
        <input id="delivery-history-search"
               type="search"
               name="q"
               value="<?= e($q) ?>"
               data-default-value=""
               placeholder="Search order #, customer, barangay…"
               class="search-input">
      </div>
    </form>
  </div>
</div>

<nav class="tabs" style="margin-bottom: 1.5rem;" role="tablist" aria-label="Delivery history selector">
  <?php foreach ($tabs as $tabKey => $tabLabel): ?>
    <a href="<?= e($buildTabUrl($tabKey)) ?>"
       class="tab-link <?= $activeTab === $tabKey ? 'is-active' : '' ?>"
       role="tab"
       aria-selected="<?= $activeTab === $tabKey ? 'true' : 'false' ?>"
       data-async-link
       data-async-target="delivery-history-results"
       data-async-tab="<?= e($tabKey) ?>">
      <?= e($tabLabel) ?> <span data-async-stat="tab_count_<?= e($tabKey) ?>">(<?= (int)($tabCounts[$tabKey] ?? 0) ?>)</span>
    </a>
  <?php endforeach; ?>
</nav>

<section class="card" style="margin-bottom: 2rem;">
  <div style="margin-bottom: 1rem;">
    <h2 class="dlv-list-heading" style="margin: 0;" data-async-stat="card_heading"><?= e($tabs[$activeTab] ?? 'Delivery History') ?></h2>
  </div>

  <div id="delivery-history-results" data-async-region="delivery-history-results">
    <?php require __DIR__ . '/_history_results.php'; ?>
  </div>
</section>
