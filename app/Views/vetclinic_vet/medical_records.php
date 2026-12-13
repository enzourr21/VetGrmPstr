<?php
/** @var array $vet */
/** @var array $filters */
/** @var array $records */
/** @var array $counts */

$statusFilter = (string)($filters['status'] ?? '');
$q = (string)($filters['q'] ?? '');
?>
<section class="vet-shell" data-vet-workspace>
  <header class="vet-page-head" data-vet-stagger>
    <div class="vet-page-head-main">
      <h1>Medical Records</h1>
    </div>
  </header>

  <section class="vet-panel" data-vet-stagger>
    <form method="get"
          action="/vetclinic/vet/medical-records"
          class="vet-filter-bar"
          data-async-form
          data-async-target="vet-medical-records-results">
      <div class="vet-search-field">
        <svg class="vet-search-icon" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="11" cy="11" r="8"></circle><line x1="21" y1="21" x2="16.65" y2="16.65"></line></svg>
        <input type="search"
               name="q"
               value="<?= e($q) ?>"
               data-default-value=""
               autocomplete="off"
               placeholder="Search record #, patient, owner, complaint, or assessment..."
               aria-label="Search medical records">
      </div>
      <select name="status" data-default-value="" aria-label="Filter by status" class="vet-select">
        <option value="" <?= $statusFilter === '' ? 'selected' : '' ?>>All Records</option>
        <option value="IN_PROGRESS" <?= $statusFilter === 'IN_PROGRESS' ? 'selected' : '' ?>>In-Progress</option>
        <option value="AWAITING_TEST_RESULTS" <?= $statusFilter === 'AWAITING_TEST_RESULTS' ? 'selected' : '' ?>>Awaiting results</option>
        <option value="FINALIZED" <?= $statusFilter === 'FINALIZED' ? 'selected' : '' ?>>Finalized</option>
      </select>
    </form>

    <div id="vet-medical-records-results" data-async-region="vet-medical-records-results">
      <?php require __DIR__ . '/_medical_records_results.php'; ?>
    </div>
  </section>
</section>
