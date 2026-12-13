<?php
$allEmployees = $employees ?? [];
$totalEmployees = (int)($totalEmployees ?? count($allEmployees));
?>
<div class="row" style="justify-content: space-between; align-items: baseline; margin-bottom: 1rem;">
  <div>
    <h2 style="margin: 0; font-size: 1.25rem;"><?= e($unitName) ?> Personnel Directory (<?= $totalEmployees ?>)</h2>
  </div>
  <span class="caption muted"><?= $totalEmployees ?> staff members</span>
</div>

<?php if (empty($allEmployees)): ?>
  <div class="empty" style="padding: 2.5rem 1rem; text-align: center;">
    <p style="margin: 0; font-size: 1rem; color: var(--color-muted, #6b7280);">
      No personnel found matching the specified filters.
    </p>
  </div>
<?php else: ?>
  <div style="overflow-x: auto; width: 100%;">
    <table style="width: 100%; border-collapse: collapse;">
      <thead>
        <tr style="border-bottom: 1px solid var(--color-border, #e5e7eb); text-align: left; background: var(--color-bg-subtle, #f9fafb);">
          <th style="padding: 0.75rem 1rem; font-size: 0.8rem; font-weight: 600; text-transform: uppercase;">Employee Name</th>
          <th style="padding: 0.75rem 1rem; font-size: 0.8rem; font-weight: 600; text-transform: uppercase;">Position</th>
          <th style="padding: 0.75rem 1rem; font-size: 0.8rem; font-weight: 600; text-transform: uppercase;">Contact Details</th>
          <th style="padding: 0.75rem 1rem; font-size: 0.8rem; font-weight: 600; text-transform: uppercase; text-align: center;">Work Presence</th>
          <th style="padding: 0.75rem 1rem; font-size: 0.8rem; font-weight: 600; text-transform: uppercase; text-align: center;">Today's Assignments</th>
          <th style="padding: 0.75rem 1rem; font-size: 0.8rem; font-weight: 600; text-transform: uppercase; text-align: center;">Account Status</th>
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
          ?>
          <tr style="border-bottom: 1px solid var(--color-border, #f3f4f6);">
            <td style="padding: 0.875rem 1rem;">
              <div style="font-weight: 600; color: var(--color-text, #111827);">
                <?= e($emp['first_name'] . ' ' . $emp['last_name']) ?>
              </div>
              <span class="caption muted">ID #<?= (int)$emp['employee_id'] ?></span>
            </td>
            <td style="padding: 0.875rem 1rem;">
              <span class="meta-label">
                <?= e($emp['position'] ?: 'Clinical Staff') ?>
              </span>
            </td>
            <td style="padding: 0.875rem 1rem;">
              <div style="font-size: 0.9rem; color: var(--color-text, #374151);">
                <?= e($emp['email'] ?? '—') ?>
              </div>
              <div class="caption muted">
                <?= e($emp['phone'] ?? '—') ?>
              </div>
            </td>
            <td style="padding: 0.875rem 1rem; text-align: center;">
              <span class="status <?= $wsBadge ?>">
                <?= e($ws) ?>
              </span>
            </td>
            <td style="padding: 0.875rem 1rem; text-align: center; font-weight: 600; color: var(--color-text, #111827);">
              <?= (int)($emp['today_assignments'] ?? 0) ?>
            </td>
            <td style="padding: 0.875rem 1rem; text-align: center;">
              <span class="status <?= ($emp['employee_status'] ?? 'active') === 'active' ? 'ok' : 'err' ?>">
                <?= ucfirst((string)($emp['employee_status'] ?? 'active')) ?>
              </span>
            </td>
          </tr>
        <?php endforeach; ?>
      </tbody>
    </table>
  </div>
  <?php require APP_ROOT . '/app/Views/partials/pagination.php'; ?>
<?php endif; ?>
