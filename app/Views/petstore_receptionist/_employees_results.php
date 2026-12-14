<?php
$allEmployees = $employees ?? [];
$totalEmployees = count($allEmployees);
$perPage = 6;
$requestedPage = \App\Core\Pagination::parsePage($_GET['page'] ?? 1);
$pagination = \App\Core\Pagination::resolve($totalEmployees, $requestedPage, $perPage);
$pageEmployees = array_slice($allEmployees, (int)$pagination['offset'], (int)$pagination['per_page']);
$paginationBasePath = $employeesBasePath ?? '/petstore/receptionist/employees';
$paginationQuery = [];
if (!empty($searchQuery)) $paginationQuery['q'] = $searchQuery;
if (!empty($workStatusFilter)) $paginationQuery['work_status'] = $workStatusFilter;
$paginationAriaLabel = 'Employee roster pagination';
?>
<div class="row" style="justify-content: space-between; align-items: baseline; margin-bottom: 1rem;">
  <div>
    <h2 style="margin: 0;"><?= e($unitName) ?> Employee Roster</h2>
  </div>
</div>

<?php if (empty($pageEmployees)): ?>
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
        <?php foreach ($pageEmployees as $emp): ?>
          <?php
          $ws = (string)($emp['work_status'] ?? 'Off Duty');
          $wsBadge = match ($ws) {
              'Free' => 'ok',
              'Busy' => 'warn',
              'Inactive' => 'err',
              default => 'secondary',
          };
          $empStatus = (string)($emp['employee_status'] ?? 'active');
          $isEmpActive = ($empStatus === 'active');
          $fullName = trim((string)$emp['first_name'] . ' ' . (string)$emp['last_name']);
          $empCode = 'EMP-' . str_pad((string)$emp['employee_id'], 4, '0', STR_PAD_LEFT);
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
            <td class="emp-col-nowrap"><code><?= e($empCode) ?></code></td>
            <td class="emp-col-nowrap"><?= e($emp['position'] ?: 'Staff') ?></td>
            <td class="emp-col-email" title="<?= e((string)$emp['email']) ?>"><?= e((string)$emp['email']) ?></td>
            <td class="emp-col-nowrap">
              <span class="status <?= $wsBadge ?>">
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

<!-- Employee Profile Modals -->
<?php foreach ($pageEmployees as $emp):
  $initials = strtoupper(substr((string)$emp['first_name'], 0, 1) . substr((string)$emp['last_name'], 0, 1));
  $ws = (string)($emp['work_status'] ?? 'Off Duty');
  $wsBadge = match ($ws) {
      'Free' => 'ok',
      'Busy' => 'warn',
      'Inactive' => 'err',
      default => 'secondary',
  };
  $fullName = trim((string)$emp['first_name'] . ' ' . (string)$emp['last_name']);
  $empCode = 'EMP-' . str_pad((string)$emp['employee_id'], 4, '0', STR_PAD_LEFT);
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
          <h4 style="margin: 0; font-size: 1.2rem;"><?= e($fullName) ?></h4>
          <div class="caption"><?= e($emp['position'] ?: 'Staff') ?> &middot; <?= e($unitName) ?></div>
          <div style="margin-top: 0.25rem;">
            <span class="status <?= $wsBadge ?>">Work Status: <?= e($ws) ?></span>
          </div>
        </div>
      </div>

      <h5 style="margin: 0 0 0.5rem 0; font-size: 0.95rem;">Personal Information</h5>
      <div style="background: var(--bg-subtle, #f9fafb); padding: 0.75rem 1rem; border-radius: 6px; margin-bottom: 1.25rem;">
        <div class="row" style="justify-content: space-between; margin-bottom: 0.35rem;">
          <span class="caption">Full Name:</span>
          <strong><?= e($fullName) ?></strong>
        </div>
        <div class="row" style="justify-content: space-between; margin-bottom: 0.35rem;">
          <span class="caption">Email Address:</span>
          <span><?= e((string)$emp['email']) ?></span>
        </div>
        <div class="row" style="justify-content: space-between;">
          <span class="caption">Contact Number:</span>
          <strong><?= e($emp['phone'] ?: 'None registered') ?></strong>
        </div>
      </div>

      <h5 style="margin: 0 0 0.5rem 0; font-size: 0.95rem;">Employment Information</h5>
      <div style="background: var(--bg-subtle, #f9fafb); padding: 0.75rem 1rem; border-radius: 6px;">
        <div class="row" style="justify-content: space-between; margin-bottom: 0.35rem;">
          <span class="caption">Employee ID:</span>
          <code><?= e($empCode) ?></code>
        </div>
        <div class="row" style="justify-content: space-between; margin-bottom: 0.35rem;">
          <span class="caption">Position:</span>
          <strong><?= e($emp['position'] ?: 'Staff') ?></strong>
        </div>
        <div class="row" style="justify-content: space-between; margin-bottom: 0.35rem;">
          <span class="caption">Date Hired:</span>
          <strong><?= !empty($emp['created_at']) ? e(date('F j, Y', strtotime((string)$emp['created_at']))) : '—' ?></strong>
        </div>
        <div class="row" style="justify-content: space-between;">
          <span class="caption">Account Status:</span>
          <span class="status <?= $emp['employee_status'] === 'active' ? 'ok' : 'neutral' ?>"><?= e(ucfirst((string)$emp['employee_status'])) ?></span>
        </div>
      </div>
    </div>
    <div class="modal-foot">
      <button type="button" class="btn ghost btn-sm" data-modal-close>Close</button>
    </div>
  </dialog>
<?php endforeach; ?>
