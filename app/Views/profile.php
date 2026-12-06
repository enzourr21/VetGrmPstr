<?php if (!empty($isEmployeeProfile)): ?>
  <?php
    $emp = is_array($emp ?? null) ? $emp : [];
    $hasEmployeeRecord = !empty($hasEmployeeRecord);
    $empEmail = (string)($emp['email'] ?? '');
    $empVerified = !empty($emp['email_verified_at']);
    $empPosition = (string)($emp['position'] ?? '');
    $empUnitName = (string)($emp['business_unit_name'] ?? '');
  ?>
  <div class="page-header">
    <div>
      <h1>My Profile</h1>
      <p class="muted">View your work assignment and manage your personal contact details.</p>
    </div>
  </div>

  <?php if (!empty($formError)): ?>
    <div class="flash error" role="alert" style="margin-bottom:1.15rem"><?= e((string)$formError) ?></div>
  <?php endif; ?>

  <section class="card" style="margin-bottom:1.15rem" aria-labelledby="employee-assignment-title">
    <div class="row" style="justify-content:space-between; align-items:flex-start; gap:0.75rem; margin-bottom:1rem">
      <div>
        <h2 id="employee-assignment-title" style="margin:0">Account &amp; Work Assignment</h2>
        <p class="caption" style="margin-top:0.25rem">Managed by your administrator and shown read-only here.</p>
      </div>
      <?php if ($empVerified): ?>
        <span class="status ok">Email verified</span>
      <?php else: ?>
        <span class="status warn">Email not verified</span>
      <?php endif; ?>
    </div>

    <div class="form-grid-3">
      <div class="field" style="margin-bottom:0">
        <div class="field-label-row"><span class="caption" style="font-weight:600">Email</span></div>
        <div style="font-weight:600; word-break:break-word"><?= e($empEmail) ?></div>
      </div>
      <div class="field" style="margin-bottom:0">
        <div class="field-label-row"><span class="caption" style="font-weight:600">Position</span></div>
        <div style="font-weight:600"><?= e($empPosition !== '' ? $empPosition : '—') ?></div>
      </div>
      <div class="field" style="margin-bottom:0">
        <div class="field-label-row"><span class="caption" style="font-weight:600">Business Unit</span></div>
        <div style="font-weight:600"><?= e($empUnitName !== '' ? $empUnitName : '—') ?></div>
      </div>
    </div>
  </section>

  <?php if ($hasEmployeeRecord): ?>
    <form method="post" action="/profile" class="card">
      <?= \App\Core\CSRF::field() ?>
      <h2 style="margin-top:0">Personal information</h2>
      <div class="form-grid-2">
        <div class="field">
          <div class="field-label-row"><label for="first_name" style="margin:0">First name</label></div>
          <input id="first_name" name="first_name" type="text" maxlength="100" required value="<?= e((string)($emp['first_name'] ?? '')) ?>">
          <?php if (isset($errors['first_name'])): ?><div class="field-error"><?= e($errors['first_name']) ?></div><?php endif; ?>
        </div>
        <div class="field">
          <div class="field-label-row"><label for="last_name" style="margin:0">Last name</label></div>
          <input id="last_name" name="last_name" type="text" maxlength="100" required value="<?= e((string)($emp['last_name'] ?? '')) ?>">
          <?php if (isset($errors['last_name'])): ?><div class="field-error"><?= e($errors['last_name']) ?></div><?php endif; ?>
        </div>
      </div>

      <div class="field" style="margin-top:0.85rem">
        <div class="field-label-row"><label for="phone" style="margin:0">Phone number</label><span class="label-optional">Optional</span></div>
        <input id="phone" name="phone" type="text" maxlength="30" value="<?= e((string)($emp['phone'] ?? '')) ?>">
        <?php if (isset($errors['phone'])): ?><div class="field-error"><?= e($errors['phone']) ?></div><?php endif; ?>
      </div>

      <div style="margin-top:1.25rem"><button class="btn" type="submit">Save changes</button></div>
    </form>
  <?php else: ?>
    <section class="card" aria-labelledby="systemadmin-profile-note-title">
      <h2 id="systemadmin-profile-note-title" style="margin-top:0">System Administrator Account</h2>
      <p class="muted" style="margin-bottom:0">
        This global System Administrator account does not have an assigned employee roster record, so employee contact details are not editable here.
        You can switch to the Customer Interface from your profile menu if you want to manage personal customer details.
      </p>
    </section>
  <?php endif; ?>
<?php else: ?>
<div class="page-header">
  <div>
    <h1>Your profile</h1>
    <p class="muted">Manage your personal contact information and default delivery address.</p>
  </div>
</div>

<div class="card" style="margin-bottom:1.15rem">
  <div class="row" style="justify-content:space-between">
    <div>
      <strong><?= e($c['email']) ?></strong>
      <?php if (!$c['email_verified_at']): ?>
        <p class="caption" style="margin-top:0.2rem">We have not sent a verification email in this version, so this address is unverified.</p>
      <?php endif; ?>
    </div>
    <?php if ($c['email_verified_at']): ?>
      <span class="status ok">Email verified</span>
    <?php else: ?>
      <span class="status warn">Email not verified</span>
    <?php endif; ?>
  </div>
</div>

<form method="post" action="/profile" class="card">
  <?= \App\Core\CSRF::field() ?>
  <h2 style="margin-top:0">Personal information</h2>
  <div class="form-grid-3">
    <div class="field">
      <div class="field-label-row"><label for="first_name" style="margin:0">First name</label></div>
      <input id="first_name" name="first_name" type="text" required value="<?= e($c['first_name'] ?? '') ?>">
      <?php if (isset($errors['first_name'])): ?><div class="field-error"><?= e($errors['first_name']) ?></div><?php endif; ?>
    </div>
    <div class="field">
      <div class="field-label-row"><label for="middle_name" style="margin:0">Middle name</label><span class="label-optional">Optional</span></div>
      <input id="middle_name" name="middle_name" type="text" value="<?= e($c['middle_name'] ?? '') ?>">
      <?php if (isset($errors['middle_name'])): ?><div class="field-error"><?= e($errors['middle_name']) ?></div><?php endif; ?>
    </div>
    <div class="field">
      <div class="field-label-row"><label for="last_name" style="margin:0">Last name</label></div>
      <input id="last_name" name="last_name" type="text" required value="<?= e($c['last_name'] ?? '') ?>">
      <?php if (isset($errors['last_name'])): ?><div class="field-error"><?= e($errors['last_name']) ?></div><?php endif; ?>
    </div>
  </div>

  <div class="field" style="margin-top:0.85rem">
    <div class="field-label-row"><label for="phone" style="margin:0">Phone</label><span class="label-optional">Optional</span></div>
    <input id="phone" name="phone" type="text" value="<?= e($c['phone'] ?? '') ?>">
    <?php if (isset($errors['phone'])): ?><div class="field-error"><?= e($errors['phone']) ?></div><?php endif; ?>
  </div>

  <h2>Default delivery address</h2>
  <div class="form-grid-2">
    <div class="field">
      <div class="field-label-row"><label for="address_line1" style="margin:0">Address line 1</label><span class="label-optional">Optional</span></div>
      <input id="address_line1" name="address_line1" type="text" value="<?= e($c['address_line1'] ?? '') ?>">
      <?php if (isset($errors['address_line1'])): ?><div class="field-error"><?= e($errors['address_line1']) ?></div><?php endif; ?>
    </div>
    <div class="field">
      <div class="field-label-row"><label for="address_line2" style="margin:0">Address line 2</label><span class="label-optional">Optional</span></div>
      <input id="address_line2" name="address_line2" type="text" value="<?= e($c['address_line2'] ?? '') ?>">
      <?php if (isset($errors['address_line2'])): ?><div class="field-error"><?= e($errors['address_line2']) ?></div><?php endif; ?>
    </div>
  </div>
  <div class="form-grid-3" style="margin-top:0.85rem">
    <div class="field">
      <div class="field-label-row"><label for="city" style="margin:0">City</label><span class="label-optional">Optional</span></div>
      <input id="city" name="city" type="text" value="<?= e($c['city'] ?? '') ?>">
      <?php if (isset($errors['city'])): ?><div class="field-error"><?= e($errors['city']) ?></div><?php endif; ?>
    </div>
    <div class="field">
      <div class="field-label-row"><label for="province" style="margin:0">Province / State</label><span class="label-optional">Optional</span></div>
      <input id="province" name="province" type="text" value="<?= e($c['province'] ?? '') ?>">
      <?php if (isset($errors['province'])): ?><div class="field-error"><?= e($errors['province']) ?></div><?php endif; ?>
    </div>
    <div class="field">
      <div class="field-label-row"><label for="postal_code" style="margin:0">Postal code</label><span class="label-optional">Optional</span></div>
      <input id="postal_code" name="postal_code" type="text" value="<?= e($c['postal_code'] ?? '') ?>">
      <?php if (isset($errors['postal_code'])): ?><div class="field-error"><?= e($errors['postal_code']) ?></div><?php endif; ?>
    </div>
  </div>

  <div style="margin-top:1.25rem"><button class="btn" type="submit">Save changes</button></div>
</form>

<section class="card" style="margin-top:1.25rem" aria-labelledby="profile-wallets-title">
  <h2 id="profile-wallets-title" style="margin-top:0">Linked Payment Accounts</h2>
  <p class="muted" style="margin-bottom:1rem">Register and verify your GCash or Maya account to use online wallet payments at checkout.</p>
  <div class="form-grid-2">
    <?php foreach (['gcash' => 'GCash', 'maya' => 'Maya'] as $wKey => $wLabel):
      $wMobile = trim((string)($c[$wKey . '_mobile'] ?? ''));
      $wVerified = $wMobile !== '' && !empty($c[$wKey . '_verified']);
    ?>
      <div class="card" style="padding:1rem; margin:0">
        <div class="row" style="justify-content:space-between; margin-bottom:0.75rem">
          <strong><?= e($wLabel) ?></strong>
          <span class="status <?= $wVerified ? 'ok' : 'neutral' ?>">
            <?= $wVerified ? 'Verified' : 'Not registered' ?>
          </span>
        </div>
        <form method="post" action="/profile/wallets">
          <?= \App\Core\CSRF::field() ?>
          <input type="hidden" name="wallet_service" value="<?= e($wKey) ?>">
          <div class="field">
            <label for="wallet_<?= e($wKey) ?>"><?= e($wLabel) ?> mobile number</label>
            <input id="wallet_<?= e($wKey) ?>" name="wallet_mobile" type="tel" value="<?= e($wMobile) ?>" placeholder="09171234567" required>
          </div>
          <div class="row" style="margin-top:0.75rem; justify-content:space-between; gap:0.5rem">
            <button class="btn btn-sm" type="submit" name="wallet_action" value="save">
              <?= $wVerified ? 'Update &amp; Verify' : 'Register &amp; Verify' ?>
            </button>
            <?php if ($wVerified): ?>
              <button class="btn ghost btn-sm" type="submit" name="wallet_action" value="remove" formnovalidate>Remove</button>
            <?php endif; ?>
          </div>
        </form>
      </div>
    <?php endforeach; ?>
  </div>
</section>
<?php endif; ?>
