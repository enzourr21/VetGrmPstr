<?php
$title = $title ?? 'Remittances · Pet Store Delivery';
$q = $searchQuery ?? '';
?>
<div class="rmt-page">
  <header class="page-header rmt-header">
    <div>
      <h1>COD Remittances</h1>
    </div>
  </header>

  <section class="card rmt-toolbar-card">
    <form method="get"
          action="/delivery/remittances"
          class="rmt-search-form"
          data-async-form
          data-async-target="delivery-remittances-results">
      <label for="dlv-remit-search" class="sr">Search remittance reference, order number, or customer</label>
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
               placeholder="Search reference, #ORD-, or customer…"
               class="search-input">
      </div>
    </form>
  </section>

  <div id="delivery-remittances-results" data-async-region="delivery-remittances-results">
    <?php require __DIR__ . '/_remittances_results.php'; ?>
  </div>
</div>
