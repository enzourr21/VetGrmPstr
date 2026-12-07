<?php
$employees = $employees ?? [];
$pagination = $pagination ?? \App\Core\Pagination::resolve(count($employees), 1, 6);
$totalEmployees = (int)($pagination['total'] ?? count($employees));
$isGroomingUnit = (int)($unitId ?? 0) === \App\Models\Units::groomingId();
$paginationBasePath = $paginationBasePath ?? '/manager/employees';
$paginationQuery = $paginationQuery ?? [];
$paginationAriaLabel = 'Employee roster pagination';
?>
<div class="row" style="justify-content: space-between; align-items: baseline; margin-bottom: 1rem;">
  <div>
    <h2 style="margin: 0;"><?= e($unitName) ?> Employee Roster (<?= $totalEmployees ?>)</h2>
  </div>
  <span class="caption tabular"><?= $totalEmployees ?> staff <?= $totalEmployees === 1 ? 'member' : 'members' ?></span>
</div>

<?php if (empty($employees)): ?>
  <div class="empty">No employees found matching the specified filters.</div>
<?php else: ?>
  <div class="employees-table-wrap">
    <table class="employees-roster-table">
      <thead>
        <tr>
          <th style="width: 48px;">Photo</th>
          <th class="emp-col-nowrap">Employee Name</th>
          <th class="emp-col-nowrap">Employee ID</th>
          <th class="emp-col-nowrap">Position</th>
          <th>Email</th>
          <th class="emp-col-nowrap">Work Status</th>
          <?php if (!$isGroomingUnit): ?>
          <th class="emp-col-nowrap">Daily Appointments</th>
          <?php endif; ?>
          <th class="emp-col-nowrap" style="text-align: right;">Action</th>
        </tr>
      </thead>
      <tbody>
        <?php foreach ($employees as $emp):
          $initials = strtoupper(substr((string)$emp['first_name'], 0, 1) . substr((string)$emp['last_name'], 0, 1));
          $ws = $emp['work_status'] ?? 'Free';
          $wsBadgeClass = $ws === 'On Duty' ? 'ok' : ($ws === 'Free' ? 'secondary' : 'err');
          $dac = (int)($emp['daily_assignment_count'] ?? 0);
        ?>
          <tr>
            <td>
              <div style="width: 34px; height: 34px; border-radius: 50%; background: #e0f2fe; color: #0369a1; display: flex; align-items: center; justify-content: center; font-weight: 600; font-size: 0.82rem; flex-shrink: 0;" aria-hidden="true">
                <?= e($initials) ?>
              </div>
            </td>
            <td class="emp-col-nowrap">
              <strong><?= e($emp['first_name'] . ' ' . $emp['last_name']) ?></strong>
            </td>
            <td class="emp-col-nowrap"><code>EMP-<?= str_pad((string)$emp['employee_id'], 4, '0', STR_PAD_LEFT) ?></code></td>
            <td class="emp-col-nowrap"><?= e($emp['position']) ?></td>
            <td class="emp-col-email" title="<?= e($emp['email']) ?>"><?= e($emp['email']) ?></td>
            <td class="emp-col-nowrap">
              <span class="status <?= $wsBadgeClass ?>">
                <?= e($ws) ?>
              </span>
            </td>
            <?php if (!$isGroomingUnit): ?>
            <td class="emp-col-nowrap">
              <span class="meta-label">
                <?= $dac ?> <?= $dac === 1 ? 'appointment' : 'appointments' ?>
              </span>
            </td>
            <?php endif; ?>
            <td class="emp-col-nowrap" style="text-align: right;">
              <button type="button" class="btn secondary btn-sm" data-modal-open="emp-detail-<?= (int)$emp['employee_id'] ?>">
                View Profile
              </button>
            </td>
          </tr>
        <?php endforeach; ?>
      </tbody>
    </table>
  </div>

  <?php require APP_ROOT . '/app/Views/partials/pagination.php'; ?>
<?php endif; ?>

<!-- Employee Detail Modals (Current Page Rows Only) -->
<?php foreach ($employees as $emp):
  $initials = strtoupper(substr((string)$emp['first_name'], 0, 1) . substr((string)$emp['last_name'], 0, 1));
  $ws = $emp['work_status'] ?? 'Free';
  $wsBadgeClass = $ws === 'On Duty' ? 'ok' : ($ws === 'Free' ? 'secondary' : 'err');
?>
  <dialog class="modal" id="emp-detail-<?= (int)$emp['employee_id'] ?>" aria-labelledby="emp-title-<?= (int)$emp['employee_id'] ?>">
    <div class="modal-head">
      <h3 id="emp-title-<?= (int)$emp['employee_id'] ?>">Employee Profile</h3>
      <button type="button" class="btn ghost btn-sm" data-modal-close aria-label="Close">&times;</button>
    </div>
    <div class="modal-body">
      <div style="display: flex; gap: 1rem; align-items: center; margin-bottom: 1.5rem; padding-bottom: 1rem; border-bottom: 1px solid var(--border, #e5e7eb);">
        <div style="width: 56px; height: 56px; border-radius: 50%; background: #e0f2fe; color: #0369a1; display: flex; align-items: center; justify-content: center; font-weight: 700; font-size: 1.25rem; flex-shrink: 0;">
          <?= e($initials) ?>
        </div>
        <div>
          <h4 style="margin: 0; font-size: 1.2rem;"><?= e($emp['first_name'] . ' ' . $emp['last_name']) ?></h4>
          <div class="caption"><?= e($emp['position']) ?> &middot; <?= e($unitName) ?></div>
          <div style="margin-top: 0.25rem;">
            <span class="status <?= $wsBadgeClass ?>">Work Status: <?= e($ws) ?></span>
          </div>
        </div>
      </div>

      <h5 style="margin: 0 0 0.5rem 0; font-size: 0.95rem;">Personal Information</h5>
      <div style="background: var(--bg-subtle, #f9fafb); padding: 0.75rem 1rem; border-radius: 6px; margin-bottom: 1.25rem;">
        <div class="row" style="justify-content: space-between; margin-bottom: 0.35rem;">
          <span class="caption">Full Name:</span>
          <strong><?= e($emp['first_name'] . ' ' . $emp['last_name']) ?></strong>
        </div>
        <div class="row" style="justify-content: space-between; margin-bottom: 0.35rem;">
          <span class="caption">Email Address:</span>
          <span><?= e($emp['email']) ?></span>
        </div>
        <div class="row" style="justify-content: space-between;">
          <span class="caption">Contact Number:</span>
          <strong><?= e($emp['phone'] ?: 'None registered') ?></strong>
        </div>
      </div>

      <h5 style="margin: 0 0 0.5rem 0; font-size: 0.95rem;">Employment Information</h5>
      <div style="background: var(--bg-subtle, #f9fafb); padding: 0.75rem 1rem; border-radius: 6px; margin-bottom: 1.25rem;">
        <div class="row" style="justify-content: space-between; margin-bottom: 0.35rem;">
          <span class="caption">Employee ID:</span>
          <code>EMP-<?= str_pad((string)$emp['employee_id'], 4, '0', STR_PAD_LEFT) ?></code>
        </div>
        <div class="row" style="justify-content: space-between; margin-bottom: 0.35rem;">
          <span class="caption">Default Position:</span>
          <strong><?= e($emp['position']) ?></strong>
        </div>
        <?php if (!$isGroomingUnit): ?>
        <div class="row" style="justify-content: space-between; margin-bottom: 0.35rem;">
          <span class="caption">Daily Assignments:</span>
          <strong><?= (int)($emp['daily_assignment_count'] ?? 0) ?> appointments today</strong>
        </div>
        <?php endif; ?>
        <div class="row" style="justify-content: space-between; margin-bottom: 0.35rem;">
          <span class="caption">Date Hired:</span>
          <strong><?= e(date('F j, Y', strtotime((string)$emp['created_at']))) ?></strong>
        </div>
        <div class="row" style="justify-content: space-between;">
          <span class="caption">Employment Status:</span>
          <span class="status ok"><?= e(ucfirst((string)$emp['employee_status'])) ?></span>
        </div>
      </div>

      <p class="caption" style="margin: 0; font-style: italic;">
        Note: Employee profile, account, and role administration permissions are reserved for the System Administrator.
      </p>
    </div>
    <div class="modal-foot">
      <button type="button" class="btn ghost btn-sm" data-modal-close>Close</button>
    </div>
  </dialog>
<?php endforeach; ?>
