<?php
$title = $title ?? 'Employees · Pet Store Receptionist';
$q = $searchQuery ?? '';
$wsFilter = $workStatusFilter ?? '';
$employeesBasePath = $employeesBasePath ?? '/petstore/receptionist/employees';
$employeesSuggestUrl = $employeesSuggestUrl ?? ($employeesBasePath . '/suggestions');
$employeesAsyncTarget = $employeesAsyncTarget ?? 'receptionist-employees-results';
$showDirectoryIntro = $showDirectoryIntro ?? true;
?>

<div class="page-head" style="margin-bottom: 1.5rem;">
  <div>
    <?php if ($showDirectoryIntro): ?>
      <p class="eyebrow"><?= e($unitName) ?> Personnel</p>
    <?php endif; ?>
    <h1>Employees</h1>
    <?php if ($showDirectoryIntro): ?>
      <p class="muted">Read-only personnel directory for <?= e($unitName) ?> staff, work presence, and active store coverage.</p>
    <?php endif; ?>
  </div>
</div>

<!-- Search & Filtering Bar -->
<section class="card" style="margin-bottom: 1.5rem; padding: 1rem 1.25rem;">
  <form method="get"
        action="<?= e($employeesBasePath) ?>"
        class="row"
        style="gap: 1rem; align-items: flex-end; flex-wrap: wrap;"
        data-async-form
        data-async-target="<?= e($employeesAsyncTarget) ?>">
    <div class="field" style="margin: 0; min-width: 240px; flex: 1;">
      <label for="emp-search" class="caption" style="display: block; margin-bottom: 0.25rem;">Search Name, Employee ID, Position, or Email</label>
      <div class="async-suggest-wrap">
        <div class="search-input-wrap">
          <svg class="search-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
            <circle cx="11" cy="11" r="8"></circle>
            <line x1="21" y1="21" x2="16.65" y2="16.65"></line>
          </svg>
          <input id="emp-search"
                 type="search"
                 name="q"
                 value="<?= e($q) ?>"
                 data-default-value=""
                 data-async-suggest-url="<?= e($employeesSuggestUrl) ?>"
                 autocomplete="off"
                 role="combobox"
                 aria-autocomplete="list"
                 aria-expanded="false"
                 placeholder="Search by employee name, EMP ID, or email..."
                 class="search-input">
        </div>
        <div class="async-suggest-list" role="listbox" hidden></div>
      </div>
    </div>

    <div class="field" style="margin: 0; width: 170px;">
      <label for="emp-ws" class="caption" style="display: block; margin-bottom: 0.25rem;">Work Status</label>
      <select id="emp-ws" name="work_status" data-default-value="" style="width: 100%;">
        <option value="">All Statuses</option>
        <option value="On Duty" <?= $wsFilter === 'On Duty' ? 'selected' : '' ?>>On Duty</option>
        <option value="Free" <?= $wsFilter === 'Free' ? 'selected' : '' ?>>Free</option>
        <option value="Not Present" <?= $wsFilter === 'Not Present' ? 'selected' : '' ?>>Not Present</option>
      </select>
    </div>
  </form>
</section>

<!-- Employee Roster Table (Read-Only) -->
<section class="card">
  <div id="<?= e($employeesAsyncTarget) ?>" data-async-region="<?= e($employeesAsyncTarget) ?>">
    <?php require __DIR__ . '/_employees_results.php'; ?>
  </div>
</section>
