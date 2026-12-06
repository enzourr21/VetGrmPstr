<?php require __DIR__ . '/_nav.php'; ?>

<div class="page-header">
  <div>
    <span class="section-kicker">Global Governance</span>
    <h1>System Administrators</h1>
    <p class="muted">View and provision global System Administrator accounts with unrestricted access across all Business Units.</p>
  </div>
</div>

<!-- Existing Global System Administrators Table -->
<section style="margin-bottom: 2.5rem;">
  <div class="section-header" style="margin-top: 0;">
    <div>
      <h2>Global System Administrators</h2>
      <p class="muted">System Administrators are global identities and do not require Business Unit employee or role assignments.</p>
    </div>
  </div>

  <?php if (!$sysadmins): ?>
    <div class="card"><p class="muted">No global System Administrator accounts have been created yet.</p></div>
  <?php else: ?>
    <table>
      <thead>
        <tr>
          <th>Administrator Name</th>
          <th>Email (Admin Sign-In)</th>
          <th>Username (Customer Context)</th>
          <th>Scope</th>
          <th>Account Status</th>
          <th>Created</th>
        </tr>
      </thead>
      <tbody>
        <?php foreach ($sysadmins as $sa): ?>
          <tr>
            <td><strong><?= e(trim(($sa['first_name'] ?? '') . ' ' . ($sa['last_name'] ?? '')) ?: 'System Administrator') ?></strong></td>
            <td class="tabular"><?= e($sa['email']) ?></td>
            <td class="tabular"><?= e($sa['username'] ?: '—') ?></td>
            <td><span class="meta-label">Global · All Business Units</span></td>
            <td>
              <span class="status <?= $sa['account_status'] === 'active' ? 'ok' : 'err' ?>">
                <?= e(ucfirst($sa['account_status'])) ?>
              </span>
            </td>
            <td class="tabular caption"><?= e((string)($sa['created_at'] ?? '—')) ?></td>
          </tr>
        <?php endforeach; ?>
      </tbody>
    </table>
  <?php endif; ?>
</section>

<!-- Create Global System Administrator Account Form -->
<section id="create-sysadmin-form">
  <div class="card">
    <span class="section-kicker">Provision Global Administrator</span>
    <h2 style="margin-top: 0.15rem;">Create Global System Administrator Account</h2>
    <p class="muted" style="margin-bottom: 1.25rem;">
      Provisions a global <strong>System Administrator</strong> identity with unrestricted system-wide access across all Business Units. Does not create a Business Unit employee assignment or <code>account_role</code> row. Passwords are hashed before storage and never recorded in plaintext.
    </p>

    <?php if (!empty($errors['general'])): ?>
      <div class="flash flash-error" role="alert"><?= e($errors['general']) ?></div>
    <?php endif; ?>

    <form method="post" action="/system-admin/administrators" novalidate>
      <?= \App\Core\CSRF::field() ?>

      <div class="form-grid-2">
        <div class="field">
          <label for="sa_full_name">1. Full name</label>
          <input id="sa_full_name" name="full_name" type="text" required placeholder="e.g. Evelyn Sterling" value="<?= e($old['full_name'] ?? '') ?>">
          <?php if (isset($errors['full_name'])): ?><div class="field-error"><?= e($errors['full_name']) ?></div><?php endif; ?>
        </div>

        <div class="field">
          <label for="sa_email">2. Email address <span class="label-optional">(Used for Admin Sign-In)</span></label>
          <input id="sa_email" name="email" type="email" autocomplete="email" required placeholder="sysadmin@vetgrpet.local" aria-describedby="sa_email_error" aria-invalid="<?= isset($errors['email']) ? 'true' : 'false' ?>" value="<?= e($old['email'] ?? '') ?>">
          <div class="field-error" id="sa_email_error" data-sa-email-error <?= isset($errors['email']) ? '' : 'hidden' ?>><?= e($errors['email'] ?? '') ?></div>
        </div>

        <div class="field">
          <label for="sa_username">3. Username <span class="label-optional">(Optional · Customer-Only Login)</span></label>
          <input id="sa_username" name="username" type="text" placeholder="e.g. evelyn_admin" value="<?= e($old['username'] ?? '') ?>">
          <?php if (isset($errors['username'])): ?><div class="field-error"><?= e($errors['username']) ?></div><?php endif; ?>
        </div>

        <div class="field">
          <label for="sa_phone">4. Phone number <span class="label-optional">(Optional)</span></label>
          <input id="sa_phone" name="phone" type="text" placeholder="555-0100" value="<?= e($old['phone'] ?? '') ?>">
          <?php if (isset($errors['phone'])): ?><div class="field-error"><?= e($errors['phone']) ?></div><?php endif; ?>
        </div>

        <div class="field">
          <label for="sa_password">5. Initial password <span class="label-optional">(Min 10 characters)</span></label>
          <div class="password-input-wrap">
            <input id="sa_password" name="password" type="password" required minlength="10" autocomplete="new-password" placeholder="At least 10 characters">
            <button type="button" class="password-toggle-btn" data-pw-toggle="sa_password" aria-label="Show password" aria-pressed="false"><svg class="icon-eye" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M2 12s3.5-7 10-7 10 7 10 7-3.5 7-10 7-10-7-10-7Z"/><circle cx="12" cy="12" r="3"/></svg><svg class="icon-eye-off" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M17.94 17.94A10.4 10.4 0 0 1 12 19c-6.5 0-10-7-10-7a18.6 18.6 0 0 1 4.06-5.06"/><path d="M9.9 5.24A9.7 9.7 0 0 1 12 5c6.5 0 10 7 10 7a18.5 18.5 0 0 1-2.16 3.19"/><path d="M14.12 14.12a3 3 0 1 1-4.24-4.24"/><line x1="2" y1="2" x2="22" y2="22"/></svg></button>
          </div>
          <?php if (isset($errors['password'])): ?><div class="field-error"><?= e($errors['password']) ?></div><?php endif; ?>
        </div>
      </div>

      <div class="stage-actions">
        <button type="submit" class="btn">Create Global System Administrator</button>
      </div>
    </form>
  </div>
</section>

