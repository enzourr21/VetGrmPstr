<?php
$employees = $employees ?? [];
$pagination = $pagination ?? \App\Core\Pagination::resolve(count($employees), 1, 6);
$totalEmployees = (int)($pagination['total'] ?? count($employees));
$isGroomingUnit = (int)($unitId ?? 0) === \App\Models\Units::groomingId();
$paginationBasePath = $paginationBasePath ?? '/manager/employees';
$paginationQuery = $paginationQuery ?? [];
$paginationAriaLabel = 'Employee roster pagination';
$actorUid = (int)($actorUid ?? 0);
$actorEmployeeId = (int)($actorEmployeeId ?? 0);
$employeeStatusActionBase = (string)($employeeStatusActionBase ?? '/manager/employees');
?>
<div class="row" style="justify-content: space-between; align-items: baseline; margin-bottom: 1rem;">
  <div>
    <h2 style="margin: 0;"><?= e($unitName) ?> Employee Roster</h2>
  </div>
</div>

<?php if (empty($employees)): ?>
  <div class="empty">No employees found matching the specified filters.</div>
<?php else: ?>
  <div class="employees-table-wrap">
    <table class="employees-roster-table">
      <thead>
        <tr>
          <th class="emp-col-nowrap">Employee Name</th>
          <th class="emp-col-nowrap">Employee ID</th>
          <th class="emp-col-nowrap">Position</th>
          <th>Email</th>
          <th class="emp-col-nowrap">Work Status</th>
          <th class="emp-col-nowrap">Account Status</th>
        </tr>
      </thead>
      <tbody>
        <?php foreach ($employees as $emp):
          $ws = $emp['work_status'] ?? 'Off Duty';
          $wsBadgeClass = match ($ws) {
              'Free' => 'ok',
              'Busy' => 'warn',
              'Inactive' => 'err',
              default => 'secondary',
          };
          $empStatus = (string)($emp['employee_status'] ?? 'active');
          $isEmpActive = ($empStatus === 'active');
          $fullName = trim((string)$emp['first_name'] . ' ' . (string)$emp['last_name']);
        ?>
          <tr class="clickable-row"
              tabindex="0"
              role="button"
              data-modal-open="emp-detail-<?= (int)$emp['employee_id'] ?>"
              aria-label="View profile for <?= e($fullName) ?>">
            <td class="emp-col-nowrap">
              <strong><?= e($fullName) ?></strong>
              <?php if (!$isEmpActive): ?>
                <span class="caption muted">(Inactive)</span>
              <?php endif; ?>
            </td>
            <td class="emp-col-nowrap"><code>EMP-<?= str_pad((string)$emp['employee_id'], 4, '0', STR_PAD_LEFT) ?></code></td>
            <td class="emp-col-nowrap"><?= e($emp['position']) ?></td>
            <td class="emp-col-email" title="<?= e($emp['email']) ?>"><?= e($emp['email']) ?></td>
            <td class="emp-col-nowrap">
              <span class="status <?= $wsBadgeClass ?>">
                <?= e($ws) ?>
              </span>
            </td>
            <td class="emp-col-nowrap">
              <span class="status <?= $isEmpActive ? 'ok' : 'err' ?>">
                <?= $isEmpActive ? 'Active' : 'Inactive' ?>
              </span>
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
  $ws = $emp['work_status'] ?? 'Off Duty';
  $wsBadgeClass = match ($ws) {
      'Free' => 'ok',
      'Busy' => 'warn',
      'Inactive' => 'err',
      default => 'secondary',
  };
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
          <?php $modalEmpActive = ((string)($emp['employee_status'] ?? 'active') === 'active'); ?>
          <span class="status <?= $modalEmpActive ? 'ok' : 'err' ?>"><?= e(ucfirst((string)$emp['employee_status'])) ?></span>
        </div>
      </div>

      <?php
        $isSelfRow = ((int)($emp['user_account_id'] ?? 0) === $actorUid)
            || ($actorEmployeeId > 0 && (int)$emp['employee_id'] === $actorEmployeeId);
        $isSysAdminRow = !empty($emp['is_super_admin']) || !empty($emp['has_sysadmin_role']);
        $isSuspendedRow = ((string)($emp['account_status'] ?? 'active') === 'suspended');
        $targetNextStatus = $modalEmpActive ? 'inactive' : 'active';
      ?>
      <div style="margin-top: 1rem; padding-top: 1rem; border-top: 1px solid var(--border, #e5e7eb); display: flex; justify-content: space-between; align-items: center; gap: 0.75rem; flex-wrap: wrap;">
        <?php if ($isSelfRow): ?>
          <span class="caption muted">You cannot deactivate your own account.</span>
        <?php elseif ($isSysAdminRow): ?>
          <span class="caption muted">System Administrator accounts cannot be modified or deactivated by a Business Manager.</span>
        <?php elseif ($isSuspendedRow): ?>
          <span class="caption muted">Globally suspended accounts can only be updated by a System Administrator.</span>
        <?php else: ?>
          <span class="caption muted">
            <?= $modalEmpActive ? 'Deactivating immediately revokes employee access while preserving all historical records.' : 'Reactivating restores employee access for this business unit.' ?>
          </span>
          <form method="post" action="<?= e($employeeStatusActionBase . '/' . (int)$emp['employee_id'] . '/status') ?>" style="margin: 0;">
            <?= \App\Core\CSRF::field() ?>
            <input type="hidden" name="employee_status" value="<?= e($targetNextStatus) ?>">
            <button type="submit" class="btn <?= $modalEmpActive ? 'danger' : 'primary' ?> btn-sm">
              <?= $modalEmpActive ? 'Deactivate Employee' : 'Reactivate Employee' ?>
            </button>
          </form>
        <?php endif; ?>
      </div>
    </div>
  </dialog>
<?php endforeach; ?>
