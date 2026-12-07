<?php
$title = $title ?? 'Remittances · Pet Store Receptionist';
$q = $searchQuery ?? '';
$isReceptionist = !empty($isReceptionist);
?>

<div class="page-head" style="margin-bottom: 1.5rem;">
  <div>
    <p class="eyebrow">Pet Store Workspace</p>
    <h1>COD Remittances</h1>
    <p class="muted">Receive courier COD cash handovers per order allocation (using remittable purchase subtotals excluding delivery fees).</p>
  </div>
</div>

<?php if (!$isReceptionist): ?>
  <div class="alert alert-info" style="margin-bottom: 1.25rem;">
    <strong>Administrative Oversight Mode (Read-Only):</strong> Operational COD remittance handover actions require an active Pet Store <code>RECEPTIONIST</code> role assignment.
  </div>
<?php endif; ?>

<!-- Search Bar -->
<section class="card" style="margin-bottom: 1.5rem; padding: 1rem 1.25rem;">
  <form method="get"
        action="/petstore/receptionist/remittances"
        class="row"
        style="gap: 1rem; align-items: flex-end; flex-wrap: wrap;"
        data-async-form
        data-async-target="receptionist-remittances-results">
    <div class="field" style="margin: 0; min-width: 260px; flex: 1;">
      <label for="remit-search" class="caption" style="display: block; margin-bottom: 0.25rem;">Search Batch Reference, Courier Name, or Order #</label>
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
               placeholder="Search RMT-..., Courier Name, or #ORD-..."
               class="search-input">
      </div>
    </div>
  </form>
</section>

<div id="receptionist-remittances-results" data-async-region="receptionist-remittances-results">
  <?php require __DIR__ . '/_remittances_results.php'; ?>
</div>
