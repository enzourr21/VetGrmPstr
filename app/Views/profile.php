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

  <?php
    $zamboangaBarangays = is_array($zamboangaBarangays ?? null) ? $zamboangaBarangays : [];
    $profileByDistrict = ['District I' => [], 'District II' => []];
    $profileBrgyMap = [];
    foreach ($zamboangaBarangays as $zb) {
        $dist = (string)($zb['district'] ?? 'District I');
        $profileByDistrict[$dist][] = $zb;
        $profileBrgyMap[(string)$zb['barangay_id']] = (string)$zb['barangay_name'];
    }
    $savedBrgyId = (string)($c['address_barangay_id'] ?? '');
    $savedBrgyName = trim((string)($c['address_barangay_name'] ?? ''));
    if ($savedBrgyId !== '' && $savedBrgyId !== 'OUTSIDE' && isset($profileBrgyMap[$savedBrgyId])) {
        $savedBrgyDisplay = $profileBrgyMap[$savedBrgyId];
    } elseif ($savedBrgyId === 'OUTSIDE' || strcasecmp($savedBrgyName, 'Outside Supported Barangays') === 0) {
        $savedBrgyId = 'OUTSIDE';
        $savedBrgyDisplay = 'Outside Supported Barangays';
    } else {
        $savedBrgyDisplay = '';
    }
    $savedStreet = (string)($c['address_street'] ?? '');
    $savedUnit = (string)($c['address_unit'] ?? '');
  ?>
  <h2>Default delivery address</h2>
  <p class="caption muted" style="margin: -0.35rem 0 0.9rem 0;">Zamboanga City (7000) — saved address autofills automatically at Delivery checkout.</p>

  <div class="field">
    <div class="field-label-row"><label for="profile-barangay-input" style="margin:0">Barangay</label></div>
    <div class="brgy-combo-wrap" data-brgy-combo>
      <input type="hidden" name="address_barangay_id" value="<?= e($savedBrgyId) ?>" data-brgy-hidden>
      <div class="brgy-combo-input-wrap">
        <input id="profile-barangay-input"
               type="text"
               class="brgy-combo-input"
               value="<?= e($savedBrgyDisplay) ?>"
               placeholder="Search Zamboanga City barangay (e.g. Tetuan, Tumaga, Ayala)…"
               autocomplete="off"
               role="combobox"
               aria-autocomplete="list"
               aria-expanded="false"
               aria-controls="profile-barangay-list"
               data-brgy-input>
        <svg class="brgy-combo-chevron" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><polyline points="6 9 12 15 18 9"></polyline></svg>
      </div>
      <div class="brgy-combo-dropdown" id="profile-barangay-list" role="listbox" aria-label="Zamboanga City barangays" data-brgy-dropdown>
        <?php foreach (['District I', 'District II'] as $distLabel): ?>
          <?php if (!empty($profileByDistrict[$distLabel])): ?>
            <div class="brgy-combo-group-label" data-brgy-group="<?= e($distLabel) ?>"><?= e($distLabel) ?></div>
            <?php foreach ($profileByDistrict[$distLabel] as $zb): ?>
              <div class="brgy-combo-option <?= $savedBrgyId === (string)$zb['barangay_id'] ? 'is-selected' : '' ?>"
                   role="option"
                   data-brgy-option
                   data-brgy-value="<?= (int)$zb['barangay_id'] ?>"
                   data-brgy-name="<?= e($zb['barangay_name']) ?>"
                   data-brgy-district="<?= e($distLabel) ?>">
                <span><?= e($zb['barangay_name']) ?></span>
              </div>
            <?php endforeach; ?>
          <?php endif; ?>
        <?php endforeach; ?>
        <div class="brgy-combo-option brgy-combo-option--outside <?= $savedBrgyId === 'OUTSIDE' ? 'is-selected' : '' ?>"
             role="option"
             data-brgy-option
             data-brgy-value="OUTSIDE"
             data-brgy-name="Outside Supported Barangays"
             data-outside="1">
          <span>Outside Supported Barangays</span>
        </div>
        <div class="brgy-combo-empty" data-brgy-empty hidden>No matching barangay found.</div>
      </div>
    </div>
    <?php if (isset($errors['address_barangay_id'])): ?><div class="field-error"><?= e($errors['address_barangay_id']) ?></div><?php endif; ?>
  </div>

  <div class="form-grid-2" style="margin-top:0.85rem">
    <div class="field">
      <div class="field-label-row"><label for="address_street" style="margin:0">Drive / Street (Dr. / St.)</label><span class="caption muted">Required with Barangay</span></div>
      <input id="address_street" name="address_street" type="text" maxlength="255" value="<?= e($savedStreet) ?>" placeholder="e.g. Don Alfaro St. or Santa Maria Dr.">
      <?php if (isset($errors['address_street'])): ?><div class="field-error"><?= e($errors['address_street']) ?></div><?php endif; ?>
    </div>
    <div class="field">
      <div class="field-label-row"><label for="address_unit" style="margin:0">House No. / Apt No. / Room No.</label><span class="label-optional">Optional</span></div>
      <input id="address_unit" name="address_unit" type="text" maxlength="120" value="<?= e($savedUnit) ?>" placeholder="e.g. House #12, Apt 3B, Room 204">
      <?php if (isset($errors['address_unit'])): ?><div class="field-error"><?= e($errors['address_unit']) ?></div><?php endif; ?>
    </div>
  </div>

  <div style="margin-top:1.25rem"><button class="btn" type="submit">Save changes</button></div>
</form>

<section class="card" style="margin-top:1.25rem" aria-labelledby="profile-wallets-title">
  <h2 id="profile-wallets-title" style="margin-top:0">Linked Payment Accounts</h2>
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

<?php if (!empty($showRiderApplicationSection)):
  $ra = is_array($riderApplication ?? null) ? $riderApplication : null;
  $raStatus = strtoupper(trim((string)($ra['status'] ?? '')));
  $vehicleTypes = is_array($riderVehicleTypes ?? null) ? $riderVehicleTypes : ['Motorcycle', 'Scooter', 'Bicycle', 'E-Bike', 'Car / Van'];
?>
<section id="rider-application" class="card" style="max-width:560px; margin-top:1.5rem">
  <div class="row" style="justify-content: space-between; align-items: center; gap: 0.75rem; margin-bottom: 0.5rem;">
    <h2 style="margin:0">Apply as Delivery Rider</h2>
    <?php if ($raStatus === 'PENDING'): ?>
      <span class="status warn">Pending Review</span>
    <?php elseif ($raStatus === 'APPROVED'): ?>
      <span class="status ok">Approved</span>
    <?php elseif ($raStatus === 'REJECTED'): ?>
      <span class="status err">Rejected</span>
    <?php endif; ?>
  </div>
  <p class="muted" style="margin:0 0 1rem">Join the cross-unit PawCariño Delivery Fleet to fulfill orders across Pet Store, Veterinary Clinic, and Grooming Salon.</p>

  <?php if ($raStatus === 'PENDING'): ?>
    <div style="background: var(--surface-subtle, #f8fafc); border: 1px solid var(--line, #e2e8f0); border-radius: 8px; padding: 0.9rem 1rem;">
      <p style="margin: 0 0 0.5rem; font-weight: 600;">Application #<?= (int)$ra['application_id'] ?> is currently under review by System Administration.</p>
      <div class="caption muted">
        <strong>License:</strong> <?= e((string)$ra['license_number']) ?> &middot;
        <strong>Vehicle:</strong> <?= e((string)$ra['vehicle_type']) ?>
        <?php if (!empty($ra['plate_number'])): ?>
          &middot; <strong>Plate:</strong> <?= e((string)$ra['plate_number']) ?>
        <?php endif; ?>
      </div>
    </div>
  <?php elseif ($raStatus === 'APPROVED'): ?>
    <div style="background: #f0fdf4; border: 1px solid #bbf7d0; border-radius: 8px; padding: 0.9rem 1rem; color: #166534;">
      <p style="margin: 0; font-weight: 600;">Your Delivery Rider application was approved!</p>
      <p class="caption" style="margin: 0.35rem 0 0;">Sign out and sign back in with your email to access the Delivery Portal (<code>/delivery/orders</code>) and Attendance check-in.</p>
    </div>
  <?php else: ?>
    <?php if ($raStatus === 'REJECTED'): ?>
      <div style="background: #fef2f2; border: 1px solid #fecaca; border-radius: 8px; padding: 0.85rem 1rem; color: #991b1b; margin-bottom: 1rem;">
        <strong>Previous application was not approved.</strong>
        <?php if (!empty($ra['review_notes'])): ?>
          <p class="caption" style="margin: 0.3rem 0 0;">Reason: <?= e((string)$ra['review_notes']) ?></p>
        <?php endif; ?>
        <p class="caption" style="margin: 0.3rem 0 0;">You may update your details and re-apply below.</p>
      </div>
    <?php endif; ?>

    <form method="post" action="/profile/rider-application">
      <?= \App\Core\CSRF::field() ?>
      <div class="form-grid">
        <div class="field">
          <label for="rider_license_number">Driver's License Number *</label>
          <input id="rider_license_number" name="license_number" type="text" maxlength="60" required placeholder="e.g. N01-23-456789">
        </div>
        <div class="field">
          <label for="rider_vehicle_type">Vehicle Type *</label>
          <select id="rider_vehicle_type" name="vehicle_type" required>
            <option value="">Select vehicle type…</option>
            <?php foreach ($vehicleTypes as $vt): ?>
              <option value="<?= e($vt) ?>"><?= e($vt) ?></option>
            <?php endforeach; ?>
          </select>
        </div>
      </div>
      <div class="field">
        <label for="rider_plate_number">Plate Number (optional)</label>
        <input id="rider_plate_number" name="plate_number" type="text" maxlength="30" placeholder="e.g. 123-ABC (leave blank for Bicycle)">
      </div>
      <div class="field">
        <label for="rider_notes">Brief Notes (optional)</label>
        <textarea id="rider_notes" name="notes" rows="2" maxlength="1000" placeholder="Availability, delivery experience, or barangays you know well…"></textarea>
      </div>
      <button class="btn" type="submit"><?= $raStatus === 'REJECTED' ? 'Re-Apply as Delivery Rider' : 'Submit Rider Application' ?></button>
    </form>
  <?php endif; ?>
</section>
<?php endif; ?>
<?php endif; ?>
