<?php
require __DIR__ . '/_nav.php';
$q = $searchQuery ?? '';
$remitTab = $remitTab ?? 'all';
$isManagerOperator = !empty($isManagerOperator);
$tabLabels = $tabLabels ?? [
    'all' => 'All',
    'received' => 'Received',
    'not_received' => 'Not Received',
];
$tabCounts = is_array($tabCounts ?? null) ? $tabCounts : [];
$cardHeading = $cardHeading ?? 'All Remittances';

$isUnitRoute = !empty($isSuper) && !empty($_SERVER['REQUEST_URI']) && str_contains((string)$_SERVER['REQUEST_URI'], '/manager/units/');
$baseRemitUrl = $isUnitRoute ? ('/manager/units/' . (int)$unitId . '/remittances') : '/manager/remittances';

$buildTabUrl = static function (string $t) use ($baseRemitUrl, $q, $isSuper, $isUnitRoute, $unitId): string {
    $params = ['tab' => $t];
    if (!empty($isSuper) && !$isUnitRoute) {
        $params['unit_id'] = (int)$unitId;
    }
    if ($q !== '') {
        $params['q'] = $q;
    }
    return $baseRemitUrl . '?' . http_build_query($params);
};
?>

<div class="page-head" style="margin-bottom: 1.5rem; align-items: center; gap: 1rem; flex-wrap: wrap;">
  <div>
    <h1>COD Remittances</h1>
  </div>
  <div class="row" style="gap: 0.75rem; align-items: center; flex-wrap: wrap;">
    <?php if (!$isManagerOperator): ?>
      <span class="status info" title="Operational COD remittance receipt acknowledgment requires an active Pet Store Business Manager employee assignment.">Administrative Oversight Mode (Read-Only)</span>
    <?php endif; ?>
    <form method="get"
          action="<?= e($baseRemitUrl) ?>"
          class="dlv-search-form"
          style="min-width: 260px; max-width: 340px;"
          data-async-form
          data-async-target="manager-remittances-results">
      <input type="hidden" name="tab" value="<?= e($remitTab) ?>" data-async-tab-input>
      <?php if (!empty($isSuper) && !$isUnitRoute): ?>
        <input type="hidden" name="unit_id" value="<?= (int)$unitId ?>">
      <?php endif; ?>
      <label for="bm-remit-search" class="sr">Search courier name, customer, or order number</label>
      <div class="search-input-wrap">
        <svg class="search-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
          <circle cx="11" cy="11" r="8"></circle>
          <line x1="21" y1="21" x2="16.65" y2="16.65"></line>
        </svg>
        <input id="bm-remit-search"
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
       data-async-target="manager-remittances-results"
       data-async-tab="<?= e($tabKey) ?>">
      <?= e($tabLabel) ?> <span data-async-stat="tab_count_<?= e($tabKey) ?>">(<?= (int)($tabCounts[$tabKey] ?? 0) ?>)</span>
    </a>
  <?php endforeach; ?>
</nav>

<section class="card" style="margin-bottom: 2rem;">
  <div style="margin-bottom: 1rem;">
    <h2 class="dlv-list-heading" style="margin: 0;" data-async-stat="card_heading"><?= e($cardHeading) ?></h2>
  </div>

  <div id="manager-remittances-results" data-async-region="manager-remittances-results">
    <?php require __DIR__ . '/_remittances_results.php'; ?>
  </div>
</section>
