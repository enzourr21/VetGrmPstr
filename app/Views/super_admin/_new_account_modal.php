<?php
/**
 * Consolidated System Administrator "New account" modal.
 * Supports creating: Employee, Customer, or Delivery Personnel.
 * System Administrator creation is intentionally excluded from UI and blocked server-side (403).
 */
$mOpen = !empty($modalOpen);
$mType = in_array((string)($modalAccountType ?? 'employee'), ['employee', 'customer', 'delivery'], true)
    ? (string)$modalAccountType
    : 'employee';
$mErrors = is_array($modalErrors ?? null) ? $modalErrors : [];
$mOld = is_array($modalOld ?? null) ? $modalOld : [];
$mUnits = is_array($modalUnits ?? null) ? $modalUnits : [];
$mPositions = is_array($positionsByUnit ?? null) ? $positionsByUnit : [];
$mRoles = is_array($assignableRoles ?? null) ? $assignableRoles : [];
$mReturnTo = (string)($modalReturnTo ?? '/system-admin/accounts');

$selectedUnitId = (int)($mOld['business_unit_id'] ?? 0);
$hasSelectedUnit = $selectedUnitId > 0;
$selectedUnitName = '';
foreach ($mUnits as $u) {
    if ((int)$u['business_unit_id'] === $selectedUnitId) {
        $selectedUnitName = (string)$u['business_unit_name'];
        break;
    }
}
$visibleRoleNames = array_column($mRoles, 'role_name');
$oldRoles = (array)($mOld['roles'] ?? []);
?>
<dialog class="modal modal-wide sa-new-account-modal"
        id="sa-new-account-modal"
        aria-labelledby="sa-new-account-title"
        <?= $mOpen ? 'data-open-on-load="true"' : '' ?>>
  <div class="modal-head">
    <h3 id="sa-new-account-title">New account</h3>
    <button type="button" class="btn ghost btn-sm" data-modal-close aria-label="Close dialog">&times;</button>
  </div>
  <div class="modal-body">
    <?php if (!empty($mErrors['general'])): ?>
      <div class="flash flash-error" role="alert"><?= e((string)$mErrors['general']) ?></div>
    <?php endif; ?>

    <form method="post"
          action="/system-admin/accounts"
          novalidate
          data-unit-position-form
          data-sa-account-form>
      <?= \App\Core\CSRF::field() ?>
      <input type="hidden" name="return_to" value="<?= e($mReturnTo) ?>">
      <input type="hidden" name="account_type" value="<?= e($mType) ?>" data-sa-account-type-input>

      <div class="sa-account-type-tabs" role="tablist" aria-label="Account type">
        <button type="button"
                class="sa-type-tab <?= $mType === 'employee' ? 'is-active' : '' ?>"
                role="tab"
                aria-selected="<?= $mType === 'employee' ? 'true' : 'false' ?>"
                data-sa-type-tab="employee">
          Employee
        </button>
        <button type="button"
                class="sa-type-tab <?= $mType === 'customer' ? 'is-active' : '' ?>"
                role="tab"
                aria-selected="<?= $mType === 'customer' ? 'true' : 'false' ?>"
                data-sa-type-tab="customer">
          Customer
        </button>
        <button type="button"
                class="sa-type-tab <?= $mType === 'delivery' ? 'is-active' : '' ?>"
                role="tab"
                aria-selected="<?= $mType === 'delivery' ? 'true' : 'false' ?>"
                data-sa-type-tab="delivery">
          Delivery Personnel
        </button>
      </div>

      <p class="caption sa-type-hint" data-sa-type-hint>
        <?php if ($mType === 'customer'): ?>
          Creates an active customer profile with email sign-in.
        <?php elseif ($mType === 'delivery'): ?>
          Creates a cross-unit Delivery Personnel account operating across all business units.
        <?php else: ?>
          Creates a business-unit employee account with scoped workspace role(s).
        <?php endif; ?>
      </p>

      <div class="form-grid-2">
        <div class="field">
          <label for="sa_acc_full_name">Full name</label>
          <input id="sa_acc_full_name"
                 name="full_name"
                 type="text"
                 required
                 placeholder="e.g. Jordan Rivera"
                 value="<?= e((string)($mOld['full_name'] ?? '')) ?>">
          <?php if (isset($mErrors['full_name'])): ?>
            <div class="field-error"><?= e((string)$mErrors['full_name']) ?></div>
          <?php endif; ?>
        </div>

        <div class="field">
          <label for="sa_acc_username">Username</label>
          <input id="sa_acc_username"
                 name="username"
                 type="text"
                 required
                 placeholder="e.g. jordan_rivera"
                 value="<?= e((string)($mOld['username'] ?? '')) ?>">
          <?php if (isset($mErrors['username'])): ?>
            <div class="field-error"><?= e((string)$mErrors['username']) ?></div>
          <?php endif; ?>
        </div>

        <div class="field">
          <label for="sa_acc_email">Email address <span class="label-optional">(Optional)</span></label>
          <input id="sa_acc_email"
                 name="email"
                 type="email"
                 placeholder="name@example.com"
                 value="<?= e((string)($mOld['email'] ?? '')) ?>">
          <?php if (isset($mErrors['email'])): ?>
            <div class="field-error"><?= e((string)$mErrors['email']) ?></div>
          <?php endif; ?>
        </div>

        <div class="field">
          <label for="sa_acc_phone">Phone <span class="label-optional">(Optional)</span></label>
          <input id="sa_acc_phone"
                 name="phone"
                 type="tel"
                 placeholder="e.g. 0917 123 4567"
                 value="<?= e((string)($mOld['phone'] ?? '')) ?>">
          <?php if (isset($mErrors['phone'])): ?>
            <div class="field-error"><?= e((string)$mErrors['phone']) ?></div>
          <?php endif; ?>
        </div>

        <div class="field" style="grid-column: 1 / -1;">
          <label for="sa_acc_password">Initial password <span class="label-optional">(Min 10 characters)</span></label>
          <div class="password-input-wrap">
            <input id="sa_acc_password"
                   name="password"
                   type="password"
                   required
                   minlength="10"
                   autocomplete="new-password"
                   placeholder="At least 10 characters">
            <button type="button" class="password-toggle-btn" data-pw-toggle="sa_acc_password" aria-label="Show password" aria-pressed="false">
              <svg class="icon-eye" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M2 12s3.5-7 10-7 10 7 10 7-3.5 7-10 7-10-7-10-7Z"/><circle cx="12" cy="12" r="3"/></svg>
              <svg class="icon-eye-off" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M17.94 17.94A10.4 10.4 0 0 1 12 19c-6.5 0-10-7-10-7a18.6 18.6 0 0 1 4.06-5.06"/><path d="M9.9 5.24A9.7 9.7 0 0 1 12 5c6.5 0 10 7 10 7a18.5 18.5 0 0 1-2.16 3.19"/><path d="M14.12 14.12a3 3 0 1 1-4.24-4.24"/><line x1="2" y1="2" x2="22" y2="22"/></svg>
            </button>
          </div>
          <?php if (isset($mErrors['password'])): ?>
            <div class="field-error"><?= e((string)$mErrors['password']) ?></div>
          <?php endif; ?>
        </div>
      </div>

      <!-- Employee-Only Fields -->
      <div class="sa-employee-fields" data-sa-employee-fields <?= $mType !== 'employee' ? 'hidden' : '' ?>>
        <div class="form-grid-2" style="margin-top: 0.75rem;">
          <div class="field">
            <label for="sa_acc_unit">Assigned business unit</label>
            <select id="sa_acc_unit" name="business_unit_id" data-unit-select <?= $mType === 'employee' ? 'required' : 'disabled' ?>>
              <option value="">Select business unit...</option>
              <?php foreach ($mUnits as $u): ?>
                <option value="<?= (int)$u['business_unit_id'] ?>"
                        data-unit-name="<?= e((string)$u['business_unit_name']) ?>"
                        <?= $selectedUnitId === (int)$u['business_unit_id'] ? 'selected' : '' ?>>
                  <?= e((string)$u['business_unit_name']) ?>
                </option>
              <?php endforeach; ?>
            </select>
            <?php if (isset($mErrors['business_unit_id'])): ?>
              <div class="field-error"><?= e((string)$mErrors['business_unit_id']) ?></div>
            <?php endif; ?>
          </div>

          <div class="field">
            <label for="sa_acc_position">Default position</label>
            <select id="sa_acc_position"
                    name="position"
                    data-position-select
                    <?= ($mType !== 'employee' || !$hasSelectedUnit) ? 'disabled' : 'required' ?>>
              <option value=""><?= $hasSelectedUnit ? 'Select default position...' : 'Select business unit first...' ?></option>
              <?php foreach ($mPositions as $p):
                $posUnitId = (int)$p['business_unit_id'];
                $posName = (string)$p['position_name'];
                $isSelectedPos = $hasSelectedUnit && $selectedUnitId === $posUnitId && ((string)($mOld['position'] ?? '')) === $posName;
                $mappedRoles = \App\Models\AdminAccountService::POSITION_INITIAL_ROLE_MAP[$posName] ?? [];
                $mappedRoles = is_array($mappedRoles) ? $mappedRoles : [$mappedRoles];
                $resolvedDefaultRoles = [];
                foreach ($mappedRoles as $mr) {
                    if (in_array($mr, $visibleRoleNames, true)) {
                        $resolvedDefaultRoles[] = $mr;
                    }
                }
                $resolvedDefaultRoles = array_values(array_unique($resolvedDefaultRoles));
              ?>
                <option value="<?= e($posName) ?>"
                        data-unit-id="<?= $posUnitId ?>"
                        data-default-roles="<?= e(implode(',', $resolvedDefaultRoles)) ?>"
                        <?= $isSelectedPos ? 'selected' : '' ?>>
                  <?= e($posName) ?>
                </option>
              <?php endforeach; ?>
            </select>
            <?php if (isset($mErrors['position'])): ?>
              <div class="field-error"><?= e((string)$mErrors['position']) ?></div>
            <?php endif; ?>
          </div>
        </div>

        <fieldset class="petblock" style="margin-top: 1rem;" data-roles-fieldset>
          <legend><strong>System role(s)</strong> <span class="caption">(Scoped to selected business unit)</span></legend>
          <div class="grid-3">
            <?php foreach ($mRoles as $r):
              $roleName = (string)$r['role_name'];
              $roleLabel = match ($roleName) {
                  'VETERINARIAN_WORKSPACE' => 'VETERINARIAN',
                  'VETERINARY_NURSE_WORKSPACE' => 'VETERINARY NURSE',
                  'VETERINARY_TECHNICIAN_WORKSPACE' => 'VETERINARY ASST',
                  default => str_replace('_', ' ', $roleName),
              };
              $roleDesc = match ($roleName) {
                  'VETERINARY_TECHNICIAN_WORKSPACE' => 'Veterinary Assistant — clinical support and diagnostic tasks.',
                  default => str_replace(' Workspace', '', (string)$r['description']),
              };
              $isClinical = in_array($roleName, \App\Models\AdminAccountService::CLINICAL_ROLES, true);
              $isPetStoreOnly = in_array($roleName, \App\Models\AdminAccountService::PET_STORE_ROLES, true);
              $isGroomingOnly = in_array($roleName, \App\Models\AdminAccountService::GROOMING_WORKSPACE_ROLES, true);
              $requiredUnit = $isClinical
                  ? \App\Models\Units::VET_CLINIC
                  : ($isPetStoreOnly
                      ? \App\Models\Units::PET_STORE
                      : ($isGroomingOnly ? \App\Models\Units::GROOMING : ''));
              $isDisabled = $mType !== 'employee' || !$hasSelectedUnit || ($requiredUnit !== '' && $selectedUnitName !== $requiredUnit);
              $checked = !$isDisabled && (in_array($roleName, $oldRoles, true) || in_array((string)$r['role_id'], $oldRoles, true));
            ?>
              <label class="check<?= $isDisabled ? ' is-disabled' : '' ?>"<?= $isDisabled ? ' aria-disabled="true"' : '' ?><?= $requiredUnit !== '' ? ' data-role-unit="' . e($requiredUnit) . '"' : '' ?><?= $isClinical ? ' data-clinical-role="1"' : '' ?>>
                <input type="checkbox" name="roles[]" value="<?= e($roleName) ?>" <?= $checked ? 'checked' : '' ?> <?= $isDisabled ? 'disabled' : '' ?>>
                <span>
                  <strong><?= e($roleLabel) ?></strong>
                  <?php if ($requiredUnit !== ''): ?>
                    <span class="caption" style="display:block;color:var(--brand)">(<?= e($requiredUnit) ?> only)</span>
                  <?php endif; ?>
                  <span class="caption" style="display:block"><?= e($roleDesc) ?></span>
                </span>
              </label>
            <?php endforeach; ?>
          </div>
          <?php if (isset($mErrors['roles'])): ?>
            <div class="field-error"><?= e((string)$mErrors['roles']) ?></div>
          <?php endif; ?>
        </fieldset>
      </div>

      <div class="modal-actions" style="display: flex; justify-content: flex-end; gap: 0.6rem; margin-top: 1.25rem; padding-top: 0.9rem; border-top: 1px solid var(--line);">
        <button type="button" class="btn ghost" data-modal-close>Cancel</button>
        <button type="submit" class="btn" data-sa-submit-btn>
          <?php if ($mType === 'customer'): ?>
            Create Customer Account
          <?php elseif ($mType === 'delivery'): ?>
            Create Delivery Personnel
          <?php else: ?>
            Create Employee Account
          <?php endif; ?>
        </button>
      </div>
    </form>
  </div>
</dialog>
