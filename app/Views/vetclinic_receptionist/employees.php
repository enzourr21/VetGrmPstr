<?php
$title = $title ?? 'Employees · Veterinary Clinic Receptionist';
$q = $searchQuery ?? '';
$wsFilter = $workStatusFilter ?? '';
$allEmployees = $employees ?? [];
$totalEmployees = (int)($totalEmployees ?? count($allEmployees));
?>

<div class="page-head" style="margin-bottom: 1.5rem;">
  <div>
    <p class="eyebrow"><?= e($unitName) ?> Personnel</p>
    <h1>Employees</h1>
    <p class="muted">Read-only personnel directory for <?= e($unitName) ?> veterinarians, nurses, clinical assistants, and support staff.</p>
  </div>
</div>

<!-- Search & Filtering Bar -->
<section class="card" style="margin-bottom: 1.5rem; padding: 1rem 1.25rem;">
  <form method="get"
        action="/vetclinic/receptionist/employees"
        class="row"
        style="gap: 1rem; align-items: flex-end; flex-wrap: wrap;"
        data-async-form
        data-async-target="vetclinic-receptionist-employees-results">
    <div class="field" style="margin: 0; min-width: 240px; flex: 1;">
      <label for="emp-search" class="caption" style="display: block; margin-bottom: 0.25rem;">Search Name or Email</label>
      <input id="emp-search"
             type="search"
             name="q"
             value="<?= e($q) ?>"
             data-default-value=""
             autocomplete="off"
             placeholder="Search by employee name or email..."
             class="search-input">
    </div>

    <div class="field" style="margin: 0; width: 170px;">
      <label for="emp-ws" class="caption" style="display: block; margin-bottom: 0.25rem;">Work Presence</label>
      <select id="emp-ws" name="work_status" data-default-value="" style="width: 100%;">
        <option value="">All Statuses</option>
        <option value="On Duty" <?= $wsFilter === 'On Duty' ? 'selected' : '' ?>>On Duty</option>
        <option value="Free" <?= $wsFilter === 'Free' ? 'selected' : '' ?>>Free</option>
        <option value="Not Present" <?= $wsFilter === 'Not Present' ? 'selected' : '' ?>>Not Present</option>
      </select>
    </div>
  </form>
</section>

<!-- Employee Directory Table (Read-Only) -->
<section class="card">
  <div id="vetclinic-receptionist-employees-results" data-async-region="vetclinic-receptionist-employees-results">
    <?php require __DIR__ . '/_employees_results.php'; ?>
  </div>
</section>

