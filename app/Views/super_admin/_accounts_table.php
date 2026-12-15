<?php if (empty($accounts)): ?>
  <div class="card">
    <p class="muted" style="margin: 0;">No accounts match the selected filters.</p>
  </div>
<?php else: ?>
  <div class="table-wrap sa-accounts-table-wrap">
    <table class="sa-accounts-table">
      <thead>
        <tr>
          <th>Account</th>
          <th>Type</th>
          <th>Business Unit</th>
          <th>Role / Position</th>
          <th>Status</th>
          <th class="sa-col-actions">Actions</th>
        </tr>
      </thead>
      <tbody>
        <?php foreach ($accounts as $acc):
          $isSysAdmin = !empty($acc['is_super_admin']);
          $accType = (string)($acc['account_type'] ?? 'customer');
          $isActive = ((string)$acc['account_status'] === 'active');
          $typeLabel = match ($accType) {
              'system_admin' => 'System Admin',
              'delivery' => 'Delivery Personnel',
              'employee' => 'Employee',
              default => 'Customer',
          };
          $typeClass = match ($accType) {
              'system_admin' => 'badge-purple',
              'delivery' => 'info',
              'employee' => 'ok',
              default => 'warn',
          };
          $unitLabel = $isSysAdmin
              ? 'All Units'
              : ($accType === 'delivery'
                  ? 'Cross-Unit'
                  : ($accType === 'customer'
                      ? '—'
                      : ((string)($acc['business_unit_name'] ?: 'Unassigned'))));
          $roleText = $isSysAdmin
              ? 'Global System Administrator'
              : ($accType === 'customer'
                  ? 'Customer'
                  : (trim((string)($acc['position'] ?? '')) !== ''
                      ? (string)$acc['position']
                      : str_replace('_', ' ', (string)($acc['roles'] ?: 'Staff'))));
          $rolesSub = (!$isSysAdmin && $accType !== 'customer' && !empty($acc['roles']))
              ? str_replace(
                  ['VETERINARIAN_WORKSPACE', 'VETERINARY_NURSE_WORKSPACE', 'VETERINARY_TECHNICIAN_WORKSPACE', '_'],
                  ['VETERINARIAN', 'VETERINARY NURSE', 'VETERINARY ASST', ' '],
                  (string)$acc['roles']
              )
              : '';
          $rawEmail = (string)($acc['email'] ?? '');
          $visibleEmail = str_ends_with($rawEmail, '@noemail.pawcarino.local') ? '' : $rawEmail;
          $nextStatus = $isActive ? 'inactive' : 'active';
          $actionLabel = $isActive ? 'Deactivate' : 'Reactivate';
        ?>
          <tr>
            <td class="sa-col-account">
              <strong><?= e((string)$acc['display_name']) ?></strong>
              <?php if ($visibleEmail !== ''): ?>
                <div class="caption muted tabular"><?= e($visibleEmail) ?></div>
              <?php endif; ?>
              <?php if (!empty($acc['username'])): ?>
                <div class="caption muted tabular">@<?= e((string)$acc['username']) ?></div>
              <?php endif; ?>
            </td>
            <td style="white-space: nowrap;">
              <span class="status <?= e($typeClass) ?>"><?= e($typeLabel) ?></span>
            </td>
            <td>
              <span class="meta-label"><?= e($unitLabel) ?></span>
            </td>
            <td class="sa-col-role">
              <div><?= e($roleText) ?></div>
              <?php if ($rolesSub !== ''): ?>
                <div class="caption muted"><?= e($rolesSub) ?></div>
              <?php endif; ?>
            </td>
            <td style="white-space: nowrap;">
              <span class="status <?= $isActive ? 'ok' : 'warn' ?>"><?= $isActive ? 'Active' : 'Inactive' ?></span>
            </td>
            <td class="sa-col-actions">
              <?php if ($isSysAdmin): ?>
                <span class="caption muted">Protected</span>
              <?php else: ?>
                <form method="post"
                      action="/system-admin/accounts/<?= (int)$acc['user_account_id'] ?>/status"
                      class="inline"
                      data-confirm-action="<?= e($actionLabel . ' account ' . (string)$acc['email'] . '?') ?>">
                  <?= \App\Core\CSRF::field() ?>
                  <input type="hidden" name="return_to" value="<?= e((string)$currentReturnUrl) ?>">
                  <input type="hidden" name="account_status" value="<?= e($nextStatus) ?>">
                  <button type="submit" class="btn <?= $isActive ? 'ghost' : 'secondary' ?> btn-sm">
                    <?= e($actionLabel) ?>
                  </button>
                </form>
              <?php endif; ?>
            </td>
          </tr>
        <?php endforeach; ?>
      </tbody>
    </table>
  </div>

  <?php require dirname(__DIR__) . '/partials/pagination.php'; ?>
<?php endif; ?>
