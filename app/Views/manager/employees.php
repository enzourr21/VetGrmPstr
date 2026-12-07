<?php
require __DIR__ . '/_nav.php';
$q = $searchQuery ?? '';
$posFilter = $positionFilter ?? '';
$statusFilter = $workStatusFilter ?? '';
$isGroomingUnit = (int)($unitId ?? 0) === \App\Models\Units::groomingId();
$formAction = $paginationBasePath ?? '/manager/employees';
$suggestEndpoint = str_contains($formAction, '/units/')
    ? ($formAction . '/suggestions')
    : ('/manager/employees/suggestions' . (!empty($isSuper) ? ('?unit_id=' . (int)$unitId) : ''));
$resetUrl = $formAction . ((!empty($isSuper) && !str_contains($formAction, '/units/')) ? ('?unit_id=' . (int)$unitId) : '');
$hasActiveFilters = ($q !== '' || $posFilter !== '' || $statusFilter !== '');
?>

<div class="page-head">
  <div>
    <p class="eyebrow"><?= e($unitName) ?> Personnel</p>
    <h1>Employees</h1>
    <p class="muted"><?= $isGroomingUnit
      ? 'Read-only personnel roster for ' . e($unitName) . ' staff, employment details, and active work presence.'
      : 'Read-only personnel roster for ' . e($unitName) . ' staff, employment details, active work presence, and daily appointment assignments.' ?></p>
  </div>
</div>

<!-- Search & Filtering Bar (Instant Async Filtering + Suggestions) -->
<section class="card" style="margin-bottom: 1.5rem; padding: 1rem 1.25rem;">
  <form method="get"
        action="<?= e($formAction) ?>"
        class="row"
        style="gap: 1rem; align-items: flex-end; flex-wrap: wrap;"
        data-async-form
        data-async-target="manager-employees-results">
    <?php if (!empty($isSuper) && !str_contains($formAction, '/units/')): ?>
      <input type="hidden" name="unit_id" value="<?= (int)$unitId ?>">
    <?php endif; ?>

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
                 data-async-suggest-url="<?= e($suggestEndpoint) ?>"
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

    <div class="field" style="margin: 0; width: 200px;">
      <label for="emp-pos" class="caption" style="display: block; margin-bottom: 0.25rem;">Position</label>
      <select id="emp-pos" name="position" data-default-value="" style="width: 100%;">
        <option value="">All Positions</option>
        <?php foreach ($positions as $pos): ?>
          <option value="<?= e($pos) ?>" <?= $posFilter === $pos ? 'selected' : '' ?>><?= e($pos) ?></option>
        <?php endforeach; ?>
      </select>
    </div>

    <div class="field" style="margin: 0; width: 170px;">
      <label for="emp-ws" class="caption" style="display: block; margin-bottom: 0.25rem;">Work Status</label>
      <select id="emp-ws" name="work_status" data-default-value="" style="width: 100%;">
        <option value="">All Statuses</option>
        <option value="On Duty" <?= $statusFilter === 'On Duty' ? 'selected' : '' ?>>On Duty</option>
        <option value="Free" <?= $statusFilter === 'Free' ? 'selected' : '' ?>>Free</option>
        <option value="Not Present" <?= $statusFilter === 'Not Present' ? 'selected' : '' ?>>Not Present</option>
      </select>
    </div>

    <div class="row" style="align-items: center;">
      <a href="<?= e($resetUrl) ?>"
         class="btn ghost btn-sm"
         data-async-reset
         data-async-target="manager-employees-results"
         <?= $hasActiveFilters ? '' : 'hidden' ?>>Reset</a>
    </div>
  </form>
</section>

<!-- Employee Roster Table -->
<section class="card">
  <div id="manager-employees-results" data-async-region="manager-employees-results">
    <?php require __DIR__ . '/_employees_results.php'; ?>
  </div>
</section>
