<?php
/** @var array $vet */
/** @var string $unitName */
/** @var array $employees */
/** @var string $searchQuery */
/** @var string $workStatusFilter */

$q = $searchQuery ?? '';
$wsFilter = $workStatusFilter ?? '';
$allEmployees = $employees ?? [];
$totalEmployees = (int)($totalEmployees ?? count($allEmployees));
?>
<section class="vet-shell" data-vet-workspace>
  <header class="vet-page-head" data-vet-stagger>
    <div class="vet-page-head-main">
      <h1>Employees</h1>
    </div>
  </header>

  <section class="vet-panel" data-vet-stagger>
    <form method="get"
          action="/vetclinic/vet/employees"
          class="vet-filter-bar"
          data-async-form
          data-async-target="vet-employees-results">
      <div class="vet-search-field">
        <svg class="vet-search-icon" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="11" cy="11" r="8"></circle><line x1="21" y1="21" x2="16.65" y2="16.65"></line></svg>
        <input type="search"
               name="q"
               value="<?= e($q) ?>"
               data-default-value=""
               autocomplete="off"
               placeholder="Search by employee name or email..."
               aria-label="Search employees">
      </div>
      <select name="work_status" data-default-value="" aria-label="Filter by work presence" class="vet-select">
        <option value="">All Work Statuses</option>
        <option value="On Duty" <?= $wsFilter === 'On Duty' ? 'selected' : '' ?>>On Duty</option>
        <option value="Free" <?= $wsFilter === 'Free' ? 'selected' : '' ?>>Free</option>
        <option value="Not Present" <?= $wsFilter === 'Not Present' ? 'selected' : '' ?>>Not Present</option>
      </select>
    </form>

    <div id="vet-employees-results" data-async-region="vet-employees-results">
      <?php require __DIR__ . '/_employees_results.php'; ?>
    </div>
  </section>
</section>
