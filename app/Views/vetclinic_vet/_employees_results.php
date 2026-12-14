<?php
/** @var string $unitName */
/** @var array $employees */
/** @var int $totalEmployees */
/** @var array $pagination */
/** @var string $paginationBasePath */
/** @var array $paginationQuery */
/** @var string $paginationAriaLabel */

$allEmployees = $employees ?? [];
$totalEmployees = (int)($totalEmployees ?? count($allEmployees));
?>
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
          $ws = (string)($emp['work_status'] ?? 'Off Duty');
          $wsClass = match ($ws) {
              'Free' => 'vet-status-finalized',
              'Busy' => 'vet-status-appt-in-progress',
              'Inactive' => 'vet-status-appt-cancelled',
              default => 'vet-status-rx-completed',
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
  <?php require APP_ROOT . '/app/Views/partials/pagination.php'; ?>
<?php endif; ?>
