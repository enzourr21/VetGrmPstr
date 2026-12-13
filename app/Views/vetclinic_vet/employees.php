<?php
/** @var array $vet */
/** @var string $unitName */
/** @var array $employees */
/** @var string $searchQuery */
/** @var string $workStatusFilter */

$q = $searchQuery ?? '';
$wsFilter = $workStatusFilter ?? '';
$allEmployees = $employees ?? [];
$totalEmployees = count($allEmployees);
?>
<section class="vet-shell" data-vet-workspace>
  <header class="vet-page-head" data-vet-stagger>
    <div class="vet-page-head-main">
      <p class="vet-eyebrow"><?= e($unitName) ?> · Personnel Directory</p>
      <h1>Employees</h1>
      <p class="vet-subtitle">Read-only personnel directory for <?= e($unitName) ?> veterinarians, veterinary nurses, clinical assistants, and support staff.</p>
    </div>
  </header>

  <section class="vet-panel" data-vet-stagger>
    <form method="get" action="/vetclinic/vet/employees" class="vet-filter-bar">
      <div class="vet-search-field">
        <svg class="vet-search-icon" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="11" cy="11" r="8"></circle><line x1="21" y1="21" x2="16.65" y2="16.65"></line></svg>
        <input type="search" name="q" value="<?= e($q) ?>" placeholder="Search by employee name or email..." aria-label="Search employees">
      </div>
      <select name="work_status" aria-label="Filter by work presence" class="vet-select" onchange="this.form.submit()">
        <option value="">All Work Statuses</option>
        <option value="On Duty" <?= $wsFilter === 'On Duty' ? 'selected' : '' ?>>On Duty</option>
        <option value="Free" <?= $wsFilter === 'Free' ? 'selected' : '' ?>>Free</option>
        <option value="Not Present" <?= $wsFilter === 'Not Present' ? 'selected' : '' ?>>Not Present</option>
      </select>
      <button type="submit" class="vet-btn vet-btn-secondary">Filter</button>
      <?php if ($q !== '' || $wsFilter !== ''): ?>
        <a href="/vetclinic/vet/employees" class="vet-btn vet-btn-ghost">Reset</a>
      <?php endif; ?>
    </form>

    <?php if ($allEmployees === []): ?>
      <div class="vet-empty">
        <p class="vet-empty-title">No personnel found</p>
        <p class="vet-empty-body">No <?= e($unitName) ?> employees matched your search or work presence filters.</p>
      </div>
    <?php else: ?>
      <div class="vet-table-wrap">
        <table class="vet-table">
          <thead>
            <tr>
              <th>Employee</th>
              <th>Position</th>
              <th>Contact</th>
              <th>Work Presence</th>
              <th>Today's Assignments</th>
              <th>Status</th>
            </tr>
          </thead>
          <tbody>
            <?php foreach ($allEmployees as $emp):
              $ws = (string)($emp['work_status'] ?? 'Free');
              $wsClass = match ($ws) {
                  'On Duty' => 'vet-status-appt-in-progress',
                  'Not Present' => 'vet-status-appt-cancelled',
                  default => 'vet-status-appt-confirmed',
              };
            ?>
              <tr>
                <td data-label="Employee">
                  <div class="vet-cell-primary"><?= e($emp['first_name'] . ' ' . $emp['last_name']) ?></div>
                  <div class="vet-cell-sub tabular">ID #<?= (int)$emp['employee_id'] ?></div>
                </td>
                <td data-label="Position">
                  <span class="vet-cell-primary"><?= e($emp['position'] ?: 'Clinical Staff') ?></span>
                </td>
                <td data-label="Contact">
                  <div class="vet-cell-primary"><?= e($emp['email'] ?? '—') ?></div>
                  <div class="vet-cell-sub tabular"><?= e($emp['phone'] ?? '—') ?></div>
                </td>
                <td data-label="Work Presence">
                  <span class="vet-status <?= e($wsClass) ?>"><?= e($ws) ?></span>
                </td>
                <td data-label="Today's Assignments" class="tabular">
                  <?= (int)($emp['today_assignments'] ?? 0) ?>
                </td>
                <td data-label="Status">
                  <span class="vet-status <?= ($emp['employee_status'] ?? 'active') === 'active' ? 'vet-status-finalized' : 'vet-status-appt-cancelled' ?>">
                    <?= e(ucfirst((string)($emp['employee_status'] ?? 'active'))) ?>
                  </span>
                </td>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    <?php endif; ?>
  </section>
</section>
