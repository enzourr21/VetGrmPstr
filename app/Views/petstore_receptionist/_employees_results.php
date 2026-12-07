<?php
$allEmployees = $employees ?? [];
$totalEmployees = count($allEmployees);
?>
<div class="row" style="justify-content: space-between; align-items: baseline; margin-bottom: 1rem;">
  <div>
    <h2 style="margin: 0; font-size: 1.25rem;"><?= e($unitName) ?> Employee Directory (<?= $totalEmployees ?>)</h2>
  </div>
  <span class="caption muted tabular"><?= $totalEmployees ?> staff <?= $totalEmployees === 1 ? 'member' : 'members' ?></span>
</div>

<?php if (empty($allEmployees)): ?>
  <div class="empty" style="padding: 2.5rem 1rem; text-align: center;">
    <p style="margin: 0; font-size: 1rem; color: var(--color-muted, #6b7280);">
      No employees found matching the specified filters.
    </p>
  </div>
<?php else: ?>
  <div class="employees-table-wrap">
    <table class="employees-roster-table">
      <thead>
        <tr>
          <th class="emp-col-nowrap">Employee Name</th>
          <th class="emp-col-nowrap">Employee ID</th>
          <th class="emp-col-nowrap">Position</th>
          <th>Contact Details</th>
          <th class="emp-col-nowrap" style="text-align: center;">Work Status</th>
        </tr>
      </thead>
      <tbody>
        <?php foreach ($allEmployees as $emp): ?>
          <?php
          $ws = (string)($emp['work_status'] ?? 'Free');
          $wsBadge = 'neutral';
          if ($ws === 'On Duty') {
              $wsBadge = 'ok';
          } elseif ($ws === 'Free') {
              $wsBadge = 'info';
          } elseif ($ws === 'Not Present') {
              $wsBadge = 'err';
          }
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
            </td>
            <td class="emp-col-nowrap"><code><?= e($empCode) ?></code></td>
            <td class="emp-col-nowrap">
              <span class="meta-label">
                <?= e($emp['position'] ?: 'Staff') ?>
              </span>
            </td>
            <td class="emp-col-email" title="<?= e((string)$emp['email']) ?>">
              <div><?= e((string)$emp['email']) ?></div>
              <?php if (!empty($emp['phone'])): ?>
                <span class="caption muted"><?= e((string)$emp['phone']) ?></span>
              <?php endif; ?>
            </td>
            <td class="emp-col-nowrap" style="text-align: center;">
              <span class="status <?= $wsBadge ?>">
                <?= e($ws) ?>
              </span>
            </td>
          </tr>
        <?php endforeach; ?>
      </tbody>
    </table>
  </div>
<?php endif; ?>

<!-- Employee Profile Modals -->
<?php foreach ($allEmployees as $emp):
  $initials = strtoupper(substr((string)$emp['first_name'], 0, 1) . substr((string)$emp['last_name'], 0, 1));
  $ws = (string)($emp['work_status'] ?? 'Free');
  $wsBadge = $ws === 'On Duty' ? 'ok' : ($ws === 'Free' ? 'info' : 'err');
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
