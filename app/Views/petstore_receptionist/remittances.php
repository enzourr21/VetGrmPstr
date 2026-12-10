<?php
$title = $title ?? 'Remittances · Pet Store Receptionist';
$remitTab = $remitTab ?? 'all';
$q = $searchQuery ?? '';
$isReceptionist = !empty($isReceptionist);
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
    return '/petstore/receptionist/remittances?' . http_build_query($params);
};
?>

<div class="page-head" style="margin-bottom: 1.5rem; align-items: center; gap: 1rem; flex-wrap: wrap;">
  <div>
    <h1>COD Remittances</h1>
  </div>
  <div class="row" style="gap: 0.75rem; align-items: center; flex-wrap: wrap;">
    <?php if (!$isReceptionist): ?>
      <span class="status info" title="Operational COD remittance receipt acknowledgment requires an active Pet Store Receptionist employee assignment.">Administrative Oversight Mode (Read-Only)</span>
    <?php endif; ?>
    <form method="get"
          action="/petstore/receptionist/remittances"
          class="dlv-search-form"
          style="min-width: 260px; max-width: 340px;"
          data-async-form
          data-async-target="receptionist-remittances-results">
      <input type="hidden" name="tab" value="<?= e($remitTab) ?>" data-async-tab-input>
      <label for="remit-search" class="sr">Search courier name, customer, or order number</label>
      <div class="search-input-wrap">
        <svg class="search-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
          <circle cx="11" cy="11" r="8"></circle>
          <line x1="21" y1="21" x2="16.65" y2="16.65"></line>
        </svg>
        <input id="remit-search"
               type="search"
               name="q"
               value="<?= e($q) ?>"
               data-default-value=""
               placeholder="Search courier name, customer, or #ORD-…"
               class="search-input">
      </div>
    </form>
  </div>
</div>

<nav class="tabs" style="margin-bottom: 1.5rem;" role="tablist" aria-label="Remittance status filter">
  <?php foreach ($tabLabels as $tabKey => $tabLabel): ?>
    <a href="<?= e($buildTabUrl($tabKey)) ?>"
       class="tab-link <?= $remitTab === $tabKey ? 'is-active' : '' ?>"
       role="tab"
       aria-selected="<?= $remitTab === $tabKey ? 'true' : 'false' ?>"
       data-async-link
       data-async-target="receptionist-remittances-results"
       data-async-tab="<?= e($tabKey) ?>">
      <?= e($tabLabel) ?> <span data-async-stat="tab_count_<?= e($tabKey) ?>">(<?= (int)($tabCounts[$tabKey] ?? 0) ?>)</span>
    </a>
  <?php endforeach; ?>
</nav>

<section class="card" style="margin-bottom: 2rem;">
  <div style="margin-bottom: 1rem;">
    <h2 class="dlv-list-heading" style="margin: 0;" data-async-stat="card_heading"><?= e($cardHeading) ?></h2>
  </div>

  <div id="receptionist-remittances-results" data-async-region="receptionist-remittances-results">
    <?php require __DIR__ . '/_remittances_results.php'; ?>
  </div>
</section>
