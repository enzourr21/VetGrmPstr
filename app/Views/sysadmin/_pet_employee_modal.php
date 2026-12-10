<?php
/** System Administrator: Add Employee modal dialog supporting (1) Invite New Employee and (2) Assign Existing Customer. */
$selectedRoles = $old['roles'] ?? [];
if (!is_array($selectedRoles)) {
    $selectedRoles = [$selectedRoles];
}
$selectedRoles = array_map('strval', $selectedRoles);

$assignErrors = $assignErrors ?? [];
$assignOld = $assignOld ?? [];
$assignSelectedRoles = $assignOld['roles'] ?? [];
if (!is_array($assignSelectedRoles)) {
    $assignSelectedRoles = [$assignSelectedRoles];
}
$assignSelectedRoles = array_map('strval', $assignSelectedRoles);

$activeModalTab = (string)($activeModalTab ?? (!empty($assignErrors) ? 'assign' : 'invite'));
if (!in_array($activeModalTab, ['invite', 'assign'], true)) {
    $activeModalTab = 'invite';
}
$shouldOpenModal = !empty($errors) || !empty($assignErrors);

$roleDescriptions = [];
foreach ($assignableRoles as $r) {
    $roleDescriptions[(string)$r['role_name']] = (string)$r['description'];
}

$modalPositionsList = $modalPositions ?? $positions ?? [];
$positionRoleMap = [];
foreach ($modalPositionsList as $pos) {
    $initRoles = \App\Models\AdminAccountService::initialRolesForPosition($pos['position_name'], $unitName);
    if (!empty($initRoles)) {
        $positionRoleMap[$pos['position_name']] = count($initRoles) === 1 ? $initRoles[0] : $initRoles;
    }
}
$selectedPos = $old['position'] ?? '';
$initialRolesForSelectedPos = \App\Models\AdminAccountService::initialRolesForPosition($selectedPos, $unitName);

$assignSelectedPos = $assignOld['position'] ?? '';
$initialRolesForAssignPos = \App\Models\AdminAccountService::initialRolesForPosition($assignSelectedPos, $unitName);
$selectedCustomerUid = trim((string)($assignOld['user_account_id'] ?? ''));
$selectedCustomerName = trim((string)($assignOld['selected_customer_name'] ?? ''));
$selectedCustomerEmail = trim((string)($assignOld['selected_customer_email'] ?? ''));
$empInviteAction = $empInviteAction ?? ('/sysadmin/employees' . ($unitQuery ?? ''));
$empAssignAction = $empAssignAction ?? ('/sysadmin/employees/assign-existing' . ($unitQuery ?? ''));
$lookupUrl = $empEligibleLookupUrl ?? ('/sysadmin/employees/eligible-customers' . ($unitQuery ?? ''));
?>
<dialog class="modal modal-wide" id="add-employee-modal" aria-labelledby="add-employee-modal-title" <?= $shouldOpenModal ? 'data-open-on-load="true"' : '' ?>>
  <div class="modal-head">
    <h3 id="add-employee-modal-title">Add Employee in <?= e($unitName) ?></h3>
    <button type="button" class="btn ghost btn-sm" data-modal-close aria-label="Close dialog">&times;</button>
  </div>
  <div class="modal-body">
    <div class="tabs modal-tabs" role="tablist" aria-label="Employee onboarding method">
      <button type="button"
              class="tab-link <?= $activeModalTab === 'invite' ? 'is-active' : '' ?>"
              role="tab"
              id="emp-tab-invite"
              aria-selected="<?= $activeModalTab === 'invite' ? 'true' : 'false' ?>"
              aria-controls="emp-panel-invite"
              data-emp-modal-tab="invite">
        Invite New Employee
      </button>
      <button type="button"
              class="tab-link <?= $activeModalTab === 'assign' ? 'is-active' : '' ?>"
              role="tab"
              id="emp-tab-assign"
              aria-selected="<?= $activeModalTab === 'assign' ? 'true' : 'false' ?>"
              aria-controls="emp-panel-assign"
              data-emp-modal-tab="assign">
        Assign Existing Customer
      </button>
    </div>

    <!-- Panel 1: Invite New Employee (Workflow A) -->
    <div id="emp-panel-invite" role="tabpanel" aria-labelledby="emp-tab-invite" <?= $activeModalTab !== 'invite' ? 'hidden' : '' ?>>
      <p class="caption" style="margin: 0 0 1rem;">For new recipients without a PawCariño account. Sends a single-use invitation link to create their password and activate employee access in <strong><?= e($unitName) ?></strong>.</p>

      <form method="post" action="<?= e($empInviteAction) ?>" novalidate id="add-employee-form" data-role-picker>
        <?= \App\Core\CSRF::field() ?>
        <input type="hidden" name="business_unit_id" value="<?= (int)$unitId ?>">

        <div class="field">
          <label for="sa-emp-name">1. Employee full name</label>
          <input id="sa-emp-name" name="full_name" type="text" required
                 value="<?= e($old['full_name'] ?? '') ?>"
                 placeholder="e.g. Carla Mendoza"
                 aria-invalid="<?= isset($errors['full_name']) ? 'true' : 'false' ?>">
          <?php if (isset($errors['full_name'])): ?>
            <div class="field-error"><?= e($errors['full_name']) ?></div>
          <?php endif; ?>
        </div>

        <div class="grid grid-2">
          <div class="field">
            <label for="sa-emp-email">2. Email address (Staff login)</label>
            <input id="sa-emp-email" name="email" type="email" required
                   value="<?= e($old['email'] ?? '') ?>"
                   placeholder="carla.mendoza@vetgrpet.local"
                   aria-invalid="<?= isset($errors['email']) ? 'true' : 'false' ?>">
            <?php if (isset($errors['email'])): ?>
              <div class="field-error"><?= e($errors['email']) ?></div>
            <?php endif; ?>
          </div>
          <div class="field">
            <label for="sa-emp-username">Username (Optional · Customer-only login)</label>
            <input id="sa-emp-username" name="username" type="text"
                   value="<?= e($old['username'] ?? '') ?>"
                   placeholder="Auto-generated if blank"
                   aria-invalid="<?= isset($errors['username']) ? 'true' : 'false' ?>">
            <?php if (isset($errors['username'])): ?>
              <div class="field-error"><?= e($errors['username']) ?></div>
            <?php endif; ?>
          </div>
        </div>

        <div class="grid grid-2">
          <div class="field">
            <label>3. Assigned business unit</label>
            <input type="text" value="<?= e($unitName) ?>" disabled>
            <div class="help">Locked to your assigned business unit.</div>
          </div>

          <div class="field">
            <label for="sa-emp-position">4. Default position</label>
            <select id="sa-emp-position" name="position" required
                    data-position-roles='<?= htmlspecialchars(json_encode($positionRoleMap), ENT_QUOTES, 'UTF-8') ?>'
                    aria-invalid="<?= isset($errors['position']) ? 'true' : 'false' ?>">
              <option value="">Select position in <?= e($unitName) ?>&hellip;</option>
              <?php foreach ($modalPositionsList as $pos): ?>
                <option value="<?= e($pos['position_name']) ?>"
                  <?= ($old['position'] ?? '') === $pos['position_name'] ? 'selected' : '' ?>>
                  <?= e($pos['position_name']) ?>
                </option>
              <?php endforeach; ?>
            </select>
            <?php if (isset($errors['position'])): ?>
              <div class="field-error"><?= e($errors['position']) ?></div>
            <?php endif; ?>
          </div>
        </div>

        <div class="field">
          <div class="field-label-row">
            <label style="margin:0">5. System roles in <?= e($unitName) ?></label>
            <button type="button" class="btn secondary btn-sm" data-role-add aria-haspopup="dialog">+ Add Role</button>
          </div>
          <div class="role-list" data-role-chips aria-live="polite">
            <?php foreach ($selectedRoles as $rn): if ($rn === '' || !isset($roleDescriptions[$rn])) continue; ?>
              <span class="role-item" data-role-chip="<?= e($rn) ?>" <?= in_array($rn, $initialRolesForSelectedPos, true) ? 'data-role-auto="true"' : '' ?>>
                <input type="hidden" name="roles[]" value="<?= e($rn) ?>">
                <span><?= e($rn) ?></span>
                <button type="button" class="role-item-remove" data-role-remove aria-label="Remove role <?= e($rn) ?>">&times;</button>
              </span>
            <?php endforeach; ?>
          </div>
          <div class="help" data-role-empty <?= array_filter($selectedRoles) ? 'hidden' : '' ?>>No roles selected yet. Selecting a default position automatically assigns its initial role, or use Add Role to choose roles.</div>
          <?php if (isset($errors['roles'])): ?>
            <div class="field-error"><?= e($errors['roles']) ?></div>
          <?php endif; ?>
        </div>

        <div class="field">
          <label for="sa-emp-phone">Phone (Optional)</label>
          <input id="sa-emp-phone" name="phone" type="text"
                 value="<?= e($old['phone'] ?? '') ?>"
                 placeholder="0917-555-0199"
                 aria-invalid="<?= isset($errors['phone']) ? 'true' : 'false' ?>">
          <?php if (isset($errors['phone'])): ?>
            <div class="field-error"><?= e($errors['phone']) ?></div>
          <?php endif; ?>
        </div>

        <div style="display: flex; gap: 0.75rem; justify-content: flex-end; margin-top: 1.25rem;">
          <button type="button" class="btn ghost" data-modal-close>Cancel</button>
          <button type="submit" class="btn" id="create-emp-submit-btn" disabled>Send Invite Link</button>
        </div>
      </form>
    </div>

    <!-- Panel 2: Assign Existing Customer (Direct Assignment) -->
    <div id="emp-panel-assign" role="tabpanel" aria-labelledby="emp-tab-assign" <?= $activeModalTab !== 'assign' ? 'hidden' : '' ?>>
      <p class="caption" style="margin: 0 0 1rem;">Directly grant employee access to an existing eligible PawCariño customer account in <strong><?= e($unitName) ?></strong>. No invitation email is sent, no password setup is required, and their existing login credentials and customer history remain unchanged.</p>

      <?php if (isset($assignErrors['general'])): ?>
        <div class="flash flash-error" role="alert" style="margin-bottom: 1rem;"><?= e($assignErrors['general']) ?></div>
      <?php endif; ?>

      <form method="post" action="<?= e($empAssignAction) ?>" novalidate id="assign-existing-customer-form" data-role-picker data-assign-existing-form>
        <?= \App\Core\CSRF::field() ?>
        <input type="hidden" name="business_unit_id" value="<?= (int)$unitId ?>">
        <input type="hidden" name="user_account_id" id="assign-cust-user-id" value="<?= e($selectedCustomerUid) ?>">
        <input type="hidden" name="selected_customer_name" id="assign-cust-name-hidden" value="<?= e($selectedCustomerName) ?>">
        <input type="hidden" name="selected_customer_email" id="assign-cust-email-hidden" value="<?= e($selectedCustomerEmail) ?>">

        <div class="field">
          <label for="assign-cust-search">1. Select existing customer account</label>

          <div id="assign-cust-lookup-wrap" class="customer-lookup-wrap" <?= $selectedCustomerUid !== '' ? 'hidden' : '' ?>>
            <input id="assign-cust-search"
                   type="search"
                   autocomplete="off"
                   placeholder="Search by customer name or email (min. 2 characters)..."
                   data-customer-lookup-url="<?= e($lookupUrl) ?>"
                   aria-controls="assign-cust-results"
                   aria-invalid="<?= isset($assignErrors['user_account_id']) ? 'true' : 'false' ?>">
            <div class="help customer-lookup-status" id="assign-cust-status" aria-live="polite">Type at least 2 characters to find eligible customer accounts. You must select a result from the list.</div>
            <div class="customer-lookup-results" id="assign-cust-results" role="listbox" aria-label="Eligible customer accounts" hidden></div>
          </div>

          <div class="selected-customer-card" id="assign-cust-selected" <?= $selectedCustomerUid === '' ? 'hidden' : '' ?>>
            <div class="selected-customer-meta">
              <strong id="assign-cust-selected-name"><?= e($selectedCustomerName !== '' ? $selectedCustomerName : ('Account #' . $selectedCustomerUid)) ?></strong>
              <span class="caption" id="assign-cust-selected-email"><?= e($selectedCustomerEmail) ?></span>
            </div>
            <button type="button" class="btn ghost btn-sm" id="assign-cust-clear">Change</button>
          </div>

          <?php if (isset($assignErrors['user_account_id'])): ?>
            <div class="field-error"><?= e($assignErrors['user_account_id']) ?></div>
          <?php endif; ?>
        </div>

        <div class="grid grid-2">
          <div class="field">
            <label>2. Assigned business unit</label>
            <input type="text" value="<?= e($unitName) ?>" disabled>
            <div class="help">Locked to your assigned business unit.</div>
          </div>

          <div class="field">
            <label for="assign-emp-position">3. Default position</label>
            <select id="assign-emp-position" name="position" required
                    data-position-roles='<?= htmlspecialchars(json_encode($positionRoleMap), ENT_QUOTES, 'UTF-8') ?>'
                    aria-invalid="<?= isset($assignErrors['position']) ? 'true' : 'false' ?>">
              <option value="">Select position in <?= e($unitName) ?>&hellip;</option>
              <?php foreach ($modalPositionsList as $pos): ?>
                <option value="<?= e($pos['position_name']) ?>"
                  <?= $assignSelectedPos === $pos['position_name'] ? 'selected' : '' ?>>
                  <?= e($pos['position_name']) ?>
                </option>
              <?php endforeach; ?>
            </select>
            <?php if (isset($assignErrors['position'])): ?>
              <div class="field-error"><?= e($assignErrors['position']) ?></div>
            <?php endif; ?>
          </div>
        </div>

        <div class="field">
          <div class="field-label-row">
            <label style="margin:0">4. System roles in <?= e($unitName) ?></label>
            <button type="button" class="btn secondary btn-sm" data-role-add aria-haspopup="dialog">+ Add Role</button>
          </div>
          <div class="role-list" data-role-chips aria-live="polite">
            <?php foreach ($assignSelectedRoles as $rn): if ($rn === '' || !isset($roleDescriptions[$rn])) continue; ?>
              <span class="role-item" data-role-chip="<?= e($rn) ?>" <?= in_array($rn, $initialRolesForAssignPos, true) ? 'data-role-auto="true"' : '' ?>>
                <input type="hidden" name="roles[]" value="<?= e($rn) ?>">
                <span><?= e($rn) ?></span>
                <button type="button" class="role-item-remove" data-role-remove aria-label="Remove role <?= e($rn) ?>">&times;</button>
              </span>
            <?php endforeach; ?>
          </div>
          <div class="help" data-role-empty <?= array_filter($assignSelectedRoles) ? 'hidden' : '' ?>>No roles selected yet. Selecting a default position automatically assigns its initial role, or use Add Role to choose roles.</div>
          <?php if (isset($assignErrors['roles'])): ?>
            <div class="field-error"><?= e($assignErrors['roles']) ?></div>
          <?php endif; ?>
        </div>

        <div style="display: flex; gap: 0.75rem; justify-content: flex-end; margin-top: 1.25rem;">
          <button type="button" class="btn ghost" data-modal-close>Cancel</button>
          <button type="submit" class="btn" id="assign-emp-submit-btn" disabled>Assign Employee Access</button>
        </div>
      </form>
    </div>
  </div>

  <dialog class="modal" id="role-modal" aria-labelledby="role-modal-title">
    <div class="modal-head">
      <h3 id="role-modal-title">Add system role</h3>
      <button type="button" class="btn ghost btn-sm" data-modal-close>Close</button>
    </div>
    <div class="modal-body">
      <p class="caption" style="margin-bottom: 0.75rem;">Roles control system access and permissions. They are separate from the default position.</p>
      <ul class="list-clean role-options">
        <?php foreach ($assignableRoles as $r): ?>
          <li>
            <button type="button" class="role-option" data-role-option="<?= e($r['role_name']) ?>">
              <strong><?= e($r['role_name']) ?></strong>
              <small><?= e($r['description']) ?></small>
            </button>
          </li>
        <?php endforeach; ?>
      </ul>
    </div>
  </dialog>
</dialog>
