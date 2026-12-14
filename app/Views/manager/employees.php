<?php
require __DIR__ . '/_nav.php';
$q = $searchQuery ?? '';
$posFilter = $positionFilter ?? '';
$statusFilter = $workStatusFilter ?? '';
$acctStatusFilter = $accountStatusFilter ?? 'active';
$isGroomingUnit = (int)($unitId ?? 0) === \App\Models\Units::groomingId();
$formAction = $paginationBasePath ?? '/manager/employees';
$suggestEndpoint = str_contains($formAction, '/units/')
    ? ($formAction . '/suggestions')
    : ('/manager/employees/suggestions' . (!empty($isSuper) ? ('?unit_id=' . (int)$unitId) : ''));
$resetUrl = $formAction . ((!empty($isSuper) && !str_contains($formAction, '/units/')) ? ('?unit_id=' . (int)$unitId) : '');
$hasActiveFilters = ($q !== '' || $posFilter !== '' || $statusFilter !== '');
$unitQuery = (!empty($isSuper) && !str_contains($formAction, '/units/')) ? ('?unit_id=' . (int)$unitId) : '';
$empInviteAction = str_contains($formAction, '/units/') ? $formAction : ('/manager/employees' . $unitQuery);
$empAssignAction = str_contains($formAction, '/units/')
    ? ($formAction . '/assign-existing')
    : ('/manager/employees/assign-existing' . $unitQuery);
$empEligibleLookupUrl = str_contains($formAction, '/units/')
    ? ($formAction . '/eligible-customers')
    : ('/manager/employees/eligible-customers' . $unitQuery);
$invActionPrefix = str_contains($formAction, '/units/')
    ? ('/manager/units/' . (int)$unitId . '/invitations')
    : '/manager/invitations';
$unitInvitations = is_array($unitInvitations ?? null) ? $unitInvitations : [];
$assignableRoles = is_array($assignableRoles ?? null) ? $assignableRoles : [];
$modalPositions = is_array($modalPositions ?? null) ? $modalPositions : [];
$errors = is_array($errors ?? null) ? $errors : [];
$old = is_array($old ?? null) ? $old : [];
$assignErrors = is_array($assignErrors ?? null) ? $assignErrors : [];
$assignOld = is_array($assignOld ?? null) ? $assignOld : [];
?>

<div class="page-head" style="display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 1rem;">
  <div>
    <h1>Employees</h1>
  </div>
  <div class="page-head-actions">
    <button type="button" class="btn" data-modal-open="add-employee-modal">+ Add Employee</button>
  </div>
</div>

<?php
$pendingUnitInvitations = array_values(array_filter(
    is_array($unitInvitations ?? null) ? $unitInvitations : [],
    static function (array $inv): bool {
        $state = (string)($inv['action_state'] ?? (((string)($inv['invitation_state'] ?? '') === 'pending') ? 'pending_invitation' : 'expired_invitation'));
        return $state === 'pending_invitation';
    }
));
?>
<?php if (!empty($pendingUnitInvitations)): ?>
<section class="card roster-card" style="margin-bottom: 1.5rem;">
  <div class="row" style="justify-content: space-between; margin-bottom: 1.25rem; flex-wrap: wrap; gap: 0.75rem;">
    <div>
      <h2 style="margin: 0 0 0.25rem;">Pending Invitations (<?= count($pendingUnitInvitations) ?>)</h2>
    </div>
  </div>
  <div class="roster-list">
    <?php foreach ($pendingUnitInvitations as $inv):
      $invId = (int)$inv['invitation_id'];
      $invFullName = trim((string)$inv['first_name'] . ' ' . (string)$inv['last_name']);
      $invActionState = (string)($inv['action_state'] ?? (((string)($inv['invitation_state'] ?? '') === 'pending') ? 'pending_invitation' : 'expired_invitation'));
      $emailSubStatus = (string)($inv['email_submission_status'] ?? 'pending');
    ?>
      <article class="roster-item">
        <header class="roster-item-head">
          <div>
            <strong><?= e($invFullName) ?></strong>
          </div>
          <?php if ($invActionState === 'pending_invitation'): ?>
            <span class="status warn">Pending Invitation</span>
          <?php else: ?>
            <span class="status neutral">Invitation Expired</span>
          <?php endif; ?>
        </header>
        <dl class="roster-meta">
          <div><dt>Email</dt><dd><?= e($inv['invited_email']) ?></dd></div>
          <div><dt>Username</dt><dd><code><?= e($inv['username'] ?: '—') ?></code></dd></div>
          <div><dt>Intended position</dt><dd><?= e($inv['position_name']) ?></dd></div>
          <div><dt>Intended roles</dt><dd><?= e($inv['unit_roles'] ?: '—') ?></dd></div>
          <div>
            <dt>Invitation email</dt>
            <dd>
              <?php if ($emailSubStatus === 'submitted'): ?>
                <span class="status ok">Email sent</span>
              <?php elseif ($emailSubStatus === 'failed'): ?>
                <span class="status err">Delivery failed</span>
              <?php else: ?>
                <span class="status neutral">Pending delivery</span>
              <?php endif; ?>
            </dd>
          </div>
        </dl>
        <div class="roster-actions">
          <?php if ($invActionState === 'pending_invitation'): ?>
            <form method="post" action="<?= e($invActionPrefix) ?>/<?= $invId ?>/resend<?= $unitQuery ?>" data-confirm-action="Resend invitation to <?= e($invFullName) ?>? This will invalidate the previous invitation link." data-prevent-double-submit="Sending...">
              <?= \App\Core\CSRF::field() ?>
              <input type="hidden" name="business_unit_id" value="<?= (int)$unitId ?>">
              <button type="submit" class="btn secondary btn-sm">Resend Invitation</button>
            </form>
            <form method="post" action="<?= e($invActionPrefix) ?>/<?= $invId ?>/revoke<?= $unitQuery ?>" data-confirm-action="Revoke the pending invitation for <?= e($invFullName) ?>? The existing invitation link will no longer work." data-prevent-double-submit="Revoking...">
              <?= \App\Core\CSRF::field() ?>
              <input type="hidden" name="business_unit_id" value="<?= (int)$unitId ?>">
              <button type="submit" class="btn ghost btn-sm">Revoke Invitation</button>
            </form>
          <?php else: ?>
            <form method="post" action="<?= e($invActionPrefix) ?>/<?= $invId ?>/resend<?= $unitQuery ?>" data-confirm-action="Resend invitation to <?= e($invFullName) ?>? This will issue a new invitation link for the expired invitation." data-prevent-double-submit="Sending...">
              <?= \App\Core\CSRF::field() ?>
              <input type="hidden" name="business_unit_id" value="<?= (int)$unitId ?>">
              <button type="submit" class="btn secondary btn-sm">Resend Invitation</button>
            </form>
          <?php endif; ?>
        </div>
      </article>
    <?php endforeach; ?>
  </div>
</section>
<?php endif; ?>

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
        <option value="Free" <?= $statusFilter === 'Free' ? 'selected' : '' ?>>Free</option>
        <option value="Busy" <?= $statusFilter === 'Busy' ? 'selected' : '' ?>>Busy</option>
        <option value="Off Duty" <?= $statusFilter === 'Off Duty' ? 'selected' : '' ?>>Off Duty</option>
        <option value="Inactive" <?= $statusFilter === 'Inactive' ? 'selected' : '' ?>>Inactive</option>
      </select>
    </div>

    <div class="field" style="margin: 0; width: 160px;">
      <label for="emp-acct-status" class="caption" style="display: block; margin-bottom: 0.25rem;">Account Status</label>
      <select id="emp-acct-status" name="account_status" data-default-value="active" style="width: 100%;">
        <option value="active" <?= $acctStatusFilter === 'active' ? 'selected' : '' ?>>Active</option>
        <option value="inactive" <?= $acctStatusFilter === 'inactive' ? 'selected' : '' ?>>Inactive</option>
        <option value="all" <?= $acctStatusFilter === 'all' ? 'selected' : '' ?>>All</option>
      </select>
    </div>
  </form>
</section>

<!-- Employee Roster Table -->
<section class="card">
  <div id="manager-employees-results" data-async-region="manager-employees-results">
    <?php require __DIR__ . '/_employees_results.php'; ?>
  </div>
</section>

<!-- Reusable Employee Creation & Existing-Customer Assignment Modal -->
<?php require dirname(__DIR__) . '/sysadmin/_pet_employee_modal.php'; ?>
