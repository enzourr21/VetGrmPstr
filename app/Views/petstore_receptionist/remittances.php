<?php
$title = $title ?? 'Remittances · Pet Store Receptionist';
$q = $searchQuery ?? '';
$isReceptionist = !empty($isReceptionist);
?>
<div class="rmt-page">
  <header class="page-header rmt-header">
    <div>
      <h1>COD Remittances</h1>
    </div>
    <?php if (!$isReceptionist): ?>
      <span class="status info" title="Operational COD remittance receipt acknowledgment requires an active Pet Store Receptionist employee assignment.">Administrative Oversight Mode (Read-Only)</span>
    <?php endif; ?>
  </header>

  <section class="card rmt-toolbar-card">
    <form method="get"
          action="/petstore/receptionist/remittances"
          class="rmt-search-form"
          data-async-form
          data-async-target="receptionist-remittances-results">
      <label for="remit-search" class="sr">Search batch reference, courier name, or order number</label>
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
               placeholder="Search batch reference, courier name, or #ORD-…"
               class="search-input">
      </div>
    </form>
  </section>

  <div id="receptionist-remittances-results" data-async-region="receptionist-remittances-results">
    <?php require __DIR__ . '/_remittances_results.php'; ?>
  </div>
</div>
