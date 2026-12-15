<?php
require __DIR__ . '/_nav.php';

$expandedSettingsSection = trim((string)($expandedSettingsSection ?? ''));
$isExpanded = static fn(string $sectionId): bool => $expandedSettingsSection !== '' && $expandedSettingsSection === $sectionId;

$isPetStoreUnit = ((int)$unitId === \App\Models\Units::petStoreId());
$gcashEnabled = isset($paymentConfig)
    ? !empty($paymentConfig['gcash_enabled'])
    : !empty($settings['gcash_enabled']);
$mayaEnabled = isset($paymentConfig)
    ? !empty($paymentConfig['maya_enabled'])
    : !empty($settings['maya_enabled']);
$codEnabled = isset($paymentConfig)
    ? !empty($paymentConfig['cod_enabled'])
    : !empty($settings['cod_enabled']);
$paymentSettingAction = (!empty($isSuper) && !empty($_SERVER['REQUEST_URI']) && str_contains((string)$_SERVER['REQUEST_URI'], '/manager/units/'))
    ? '/manager/units/' . (int)$unitId . '/settings/payment'
    : '/manager/settings/payment' . $unitQuery;

$renderChevron = static function (): string {
    return '<svg class="settings-accordion-chevron" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.25" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><polyline points="9 18 15 12 9 6"></polyline></svg>';
};
?>

<div class="page-head">
  <div>
    <h1>Business Settings</h1>
  </div>
</div>

<!-- BUSINESS PROFILE -->
<?php $profOpen = $isExpanded('business-profile-section'); ?>
<section class="card settings-section-card" id="business-profile-section" data-settings-accordion>
  <div class="settings-card-head">
    <button type="button"
            class="settings-accordion-trigger"
            id="settings-trigger-profile"
            aria-expanded="<?= $profOpen ? 'true' : 'false' ?>"
            aria-controls="settings-panel-profile"
            data-settings-accordion-trigger>
      <span class="settings-accordion-heading">
        <?= $renderChevron() ?>
        <h2 class="settings-card-title">Business Profile</h2>
      </span>
    </button>
  </div>

  <div class="settings-accordion-body<?= $profOpen ? ' is-open' : '' ?>"
       id="settings-panel-profile"
       role="region"
       aria-labelledby="settings-trigger-profile"
       <?= $profOpen ? '' : 'inert' ?>>
    <div class="settings-accordion-inner"><div class="settings-accordion-content">
    <form method="post" action="/manager/settings/profile<?= $unitQuery ?>" data-async-mutate data-async-pending="Saving...">
      <?= \App\Core\CSRF::field() ?>
      <div class="async-form-errors" data-async-form-errors hidden></div>

      <div class="settings-profile-grid">
        <div class="field" style="margin: 0;">
          <label for="prof-biz-name" style="display: block; font-weight: 600; font-size: 0.88rem; margin-bottom: 0.35rem;">Business Name *</label>
          <input id="prof-biz-name" name="business_name" type="text" required value="<?= e($settings['business_name'] ?? ('PawCariño ' . $unitName)) ?>" style="width: 100%; height: 40px;">
        </div>

        <div class="field" style="margin: 0;">
          <label for="prof-biz-email" style="display: block; font-weight: 600; font-size: 0.88rem; margin-bottom: 0.35rem;">Business Email *</label>
          <input id="prof-biz-email" name="business_email" type="email" required value="<?= e($settings['business_email'] ?? (strtolower(str_replace(' ', '', $unitName)) . '@vetgrpet.local')) ?>" style="width: 100%; height: 40px;">
        </div>

        <div class="field" style="margin: 0;">
          <label for="prof-biz-phone" style="display: block; font-weight: 600; font-size: 0.88rem; margin-bottom: 0.35rem;">Contact Number *</label>
          <input id="prof-biz-phone" name="contact_number" type="text" required value="<?= e($settings['contact_number'] ?? '09175550100') ?>" placeholder="e.g. 81234567 or 09175550100" style="width: 100%; height: 40px;">
        </div>
      </div>

      <div style="margin-top: 1.25rem; display: flex; justify-content: flex-end;">
        <button type="submit" class="btn primary" style="height: 40px; padding: 0 1.25rem; font-weight: 600;">Save Profile Settings</button>
      </div>
    </form>
    </div></div>
  </div>
</section>

<!-- OPERATING HOURS -->
<?php $hoursOpen = $isExpanded('operating-hours-section'); ?>
<section class="card settings-section-card" id="operating-hours-section" data-settings-accordion>
  <div class="settings-card-head">
    <button type="button"
            class="settings-accordion-trigger"
            id="settings-trigger-hours"
            aria-expanded="<?= $hoursOpen ? 'true' : 'false' ?>"
            aria-controls="settings-panel-hours"
            data-settings-accordion-trigger>
      <span class="settings-accordion-heading">
        <?= $renderChevron() ?>
        <h2 class="settings-card-title">Operating Hours</h2>
      </span>
    </button>
  </div>

  <div class="settings-accordion-body<?= $hoursOpen ? ' is-open' : '' ?>"
       id="settings-panel-hours"
       role="region"
       aria-labelledby="settings-trigger-hours"
       <?= $hoursOpen ? '' : 'inert' ?>>
    <div class="settings-accordion-inner"><div class="settings-accordion-content">
    <form method="post" action="/manager/settings/hours<?= $unitQuery ?>" data-async-mutate data-async-pending="Updating...">
      <?= \App\Core\CSRF::field() ?>
      <div class="async-form-errors" data-async-form-errors hidden></div>

      <div class="table-wrap" style="overflow-x: auto; margin-bottom: 1.25rem;">
        <table style="width: 100%; border-collapse: collapse; margin: 0;">
          <thead>
            <tr style="background: var(--surface-raised); border-bottom: 1px solid var(--line);">
              <th style="padding: 0.75rem 1rem; width: 160px;">Day of Week</th>
              <th style="padding: 0.75rem 1rem; width: 140px;">Open / Closed</th>
              <th style="padding: 0.75rem 1rem;">Opening Time</th>
              <th style="padding: 0.75rem 1rem;">Closing Time</th>
            </tr>
          </thead>
          <tbody>
            <?php foreach ($operatingHours as $h):
              $d = (int)$h['day_of_week'];
              $isOpen = !empty($h['is_open']);

              $oParts = explode(':', (string)$h['open_time']);
              $oH24 = (int)($oParts[0] ?? 8);
              $oM = sprintf('%02d', (int)($oParts[1] ?? 0));
              $oAmPm = $oH24 >= 12 ? 'PM' : 'AM';
              $oH12 = $oH24 % 12 ?: 12;

              $cParts = explode(':', (string)$h['close_time']);
              $cH24 = (int)($cParts[0] ?? 19);
              $cM = sprintf('%02d', (int)($cParts[1] ?? 0));
              $cAmPm = $cH24 >= 12 ? 'PM' : 'AM';
              $cH12 = $cH24 % 12 ?: 12;
            ?>
              <tr style="border-bottom: 1px solid var(--line);">
                <td style="padding: 0.75rem 1rem; vertical-align: middle;">
                  <strong style="font-size: 0.92rem; color: var(--ink);"><?= e($h['day_name']) ?></strong>
                  <input type="hidden" name="hours[<?= $d ?>][day_of_week]" value="<?= $d ?>">
                  <input type="hidden" name="hours[<?= $d ?>][day_name]" value="<?= e($h['day_name']) ?>">
                </td>
                <td style="padding: 0.75rem 1rem; vertical-align: middle;">
                  <label style="display: inline-flex; align-items: center; gap: 0.5rem; cursor: pointer; user-select: none;">
                    <input type="checkbox" name="hours[<?= $d ?>][is_open]" value="1" <?= $isOpen ? 'checked' : '' ?> class="day-open-toggle" data-day="<?= $d ?>" style="width: 17px; height: 17px; accent-color: var(--brand-emerald, #10b981); cursor: pointer;">
                    <span class="day-status-label" style="font-weight: 650; font-size: 0.88rem; color: <?= $isOpen ? 'var(--ok, #059669)' : 'var(--muted, #6b7280)' ?>;"><?= $isOpen ? 'Open' : 'Closed' ?></span>
                  </label>
                </td>
                <td style="padding: 0.75rem 1rem; vertical-align: middle;">
                  <div class="custom-time-picker <?= !$isOpen ? 'is-disabled' : '' ?>" data-day="<?= $d ?>" data-type="open">
                    <select class="time-select time-hour" aria-label="Opening hour for <?= e($h['day_name']) ?>" <?= !$isOpen ? 'disabled' : '' ?>>
                      <?php for ($hr = 1; $hr <= 12; $hr++): ?>
                        <option value="<?= $hr ?>" <?= $oH12 === $hr ? 'selected' : '' ?>><?= sprintf('%02d', $hr) ?></option>
                      <?php endfor; ?>
                    </select>
                    <span class="time-colon">:</span>
                    <select class="time-select time-minute" aria-label="Opening minute for <?= e($h['day_name']) ?>" <?= !$isOpen ? 'disabled' : '' ?>>
                      <?php foreach (['00', '15', '30', '45'] as $min): ?>
                        <option value="<?= $min ?>" <?= $oM === $min ? 'selected' : '' ?>><?= $min ?></option>
                      <?php endforeach; ?>
                    </select>
                    <select class="time-select time-ampm" aria-label="Opening AM or PM for <?= e($h['day_name']) ?>" <?= !$isOpen ? 'disabled' : '' ?>>
                      <option value="AM" <?= $oAmPm === 'AM' ? 'selected' : '' ?>>AM</option>
                      <option value="PM" <?= $oAmPm === 'PM' ? 'selected' : '' ?>>PM</option>
                    </select>
                    <input type="hidden" name="hours[<?= $d ?>][open_time]" value="<?= e(substr((string)$h['open_time'], 0, 8)) ?>" class="day-time-input-<?= $d ?> time-hidden-val">
                  </div>
                </td>
                <td style="padding: 0.75rem 1rem; vertical-align: middle;">
                  <div class="custom-time-picker <?= !$isOpen ? 'is-disabled' : '' ?>" data-day="<?= $d ?>" data-type="close">
                    <select class="time-select time-hour" aria-label="Closing hour for <?= e($h['day_name']) ?>" <?= !$isOpen ? 'disabled' : '' ?>>
                      <?php for ($hr = 1; $hr <= 12; $hr++): ?>
                        <option value="<?= $hr ?>" <?= $cH12 === $hr ? 'selected' : '' ?>><?= sprintf('%02d', $hr) ?></option>
                      <?php endfor; ?>
                    </select>
                    <span class="time-colon">:</span>
                    <select class="time-select time-minute" aria-label="Closing minute for <?= e($h['day_name']) ?>" <?= !$isOpen ? 'disabled' : '' ?>>
                      <?php foreach (['00', '15', '30', '45'] as $min): ?>
                        <option value="<?= $min ?>" <?= $cM === $min ? 'selected' : '' ?>><?= $min ?></option>
                      <?php endforeach; ?>
                    </select>
                    <select class="time-select time-ampm" aria-label="Closing AM or PM for <?= e($h['day_name']) ?>" <?= !$isOpen ? 'disabled' : '' ?>>
                      <option value="AM" <?= $cAmPm === 'AM' ? 'selected' : '' ?>>AM</option>
                      <option value="PM" <?= $cAmPm === 'PM' ? 'selected' : '' ?>>PM</option>
                    </select>
                    <input type="hidden" name="hours[<?= $d ?>][close_time]" value="<?= e(substr((string)$h['close_time'], 0, 8)) ?>" class="day-time-input-<?= $d ?> time-hidden-val">
                  </div>
                </td>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>

      <div style="display: flex; justify-content: flex-end;">
        <button type="submit" class="btn primary" style="height: 40px; padding: 0 1.25rem; font-weight: 600;">Update Operating Hours</button>
      </div>
    </form>
    </div></div>
  </div>
</section>

<?php if ((int)$unitId !== \App\Models\Units::petStoreId()): ?>
<!-- APPOINTMENT SCHEDULING & OVERLAP POLICY -->
<?php $schedOpen = $isExpanded('appointment-scheduling-section'); ?>
<section class="card settings-section-card" id="appointment-scheduling-section" data-settings-accordion>
  <div class="settings-card-head">
    <button type="button"
            class="settings-accordion-trigger"
            id="settings-trigger-scheduling"
            aria-expanded="<?= $schedOpen ? 'true' : 'false' ?>"
            aria-controls="settings-panel-scheduling"
            data-settings-accordion-trigger>
      <span class="settings-accordion-heading">
        <?= $renderChevron() ?>
        <h2 class="settings-card-title">Appointment Scheduling &amp; Overlap Policy</h2>
      </span>
    </button>
  </div>

  <div class="settings-accordion-body<?= $schedOpen ? ' is-open' : '' ?>"
       id="settings-panel-scheduling"
       role="region"
       aria-labelledby="settings-trigger-scheduling"
       <?= $schedOpen ? '' : 'inert' ?>>
    <div class="settings-accordion-inner"><div class="settings-accordion-content">
    <form method="post" action="/manager/settings/overlap<?= $unitQuery ?>" id="appointment-overlap-form" data-async-mutate data-async-pending="Saving...">
      <?= \App\Core\CSRF::field() ?>
      <div class="async-form-errors" data-async-form-errors hidden></div>

      <div class="settings-profile-grid" style="grid-template-columns: repeat(auto-fit, minmax(260px, 1fr));">
        <div class="field" style="margin: 0;">
          <label for="min-appointment-start-gap-minutes" style="display: block; font-weight: 600; font-size: 0.88rem; margin-bottom: 0.35rem;">
            Minimum Start-Time Gap (Minutes) *
          </label>
          <div class="settings-overlap-input-group">
            <input type="number"
                   id="min-appointment-start-gap-minutes"
                   name="min_appointment_start_gap_minutes"
                   min="0"
                   max="240"
                   step="1"
                   required
                   value="<?= (int)($settings['min_appointment_start_gap_minutes'] ?? 15) ?>">
            <span class="caption muted" style="font-weight: 500;">minutes</span>
          </div>
          <p class="caption muted" style="margin: 0.4rem 0 0 0; font-size: 0.8rem;">
            Appointments cannot be booked if their starting time is within this many minutes before or after another appointment's start time (e.g. 30 min).
          </p>
        </div>

        <div class="field" style="margin: 0;">
          <label for="max-appointment-overlap-minutes" style="display: block; font-weight: 600; font-size: 0.88rem; margin-bottom: 0.35rem;">
            Maximum Appointment Overlap (Minutes) *
          </label>
          <div class="settings-overlap-input-group">
            <input type="number"
                   id="max-appointment-overlap-minutes"
                   name="max_appointment_overlap_minutes"
                   min="0"
                   max="240"
                   step="1"
                   required
                   value="<?= (int)($settings['max_appointment_overlap_minutes'] ?? 15) ?>">
            <span class="caption muted" style="font-weight: 500;">minutes</span>
          </div>
          <p class="caption muted" style="margin: 0.4rem 0 0 0; font-size: 0.8rem;">
            Maximum allowed end-to-start overlap between two appointments. Identical start times remain prohibited.
          </p>
        </div>
      </div>

      <div style="margin-top: 1.25rem; display: flex; justify-content: flex-end;">
        <button type="submit" class="btn primary" id="save-overlap-btn" style="height: 40px; padding: 0 1.25rem; font-weight: 600;">
          Save Scheduling Settings
        </button>
      </div>
    </form>
    </div></div>
  </div>
</section>
<?php endif; ?>

<!-- TRANSACTION SETTINGS -->
<?php $txOpen = $isExpanded('transaction-settings-section'); ?>
<section class="card settings-section-card" id="transaction-settings-section" data-settings-accordion>
  <div class="settings-card-head">
    <button type="button"
            class="settings-accordion-trigger"
            id="settings-trigger-transaction"
            aria-expanded="<?= $txOpen ? 'true' : 'false' ?>"
            aria-controls="settings-panel-transaction"
            data-settings-accordion-trigger>
      <span class="settings-accordion-heading">
        <?= $renderChevron() ?>
        <h2 class="settings-card-title">Transaction Settings</h2>
      </span>
    </button>
  </div>

  <div class="settings-accordion-body<?= $txOpen ? ' is-open' : '' ?>"
       id="settings-panel-transaction"
       role="region"
       aria-labelledby="settings-trigger-transaction"
       <?= $txOpen ? '' : 'inert' ?>>
    <div class="settings-accordion-inner"><div class="settings-accordion-content">
    <div class="settings-gateways-grid">
      <!-- GCASH ONLINE PAYMENT (SIMULATED) -->
      <div class="settings-gateway-card" id="gcash-settings-card">
        <div class="settings-gateway-card-inner">
          <div class="settings-gateway-head">
            <h3 style="margin: 0; font-size: 1.05rem; font-weight: 700; color: #005ce6;">GCash (Simulated)</h3>
            <span class="status <?= $gcashEnabled ? 'ok' : 'neutral' ?>" id="gcash-toggle-badge">
              <?= $gcashEnabled ? 'Enabled' : 'Disabled' ?>
            </span>
          </div>

          <form method="post" action="<?= e($paymentSettingAction) ?>" id="gcash-toggle-form" data-async-mutate data-async-pending="Updating..." style="display: flex; flex-direction: column; gap: 0.85rem;">
            <?= \App\Core\CSRF::field() ?>
            <div class="async-form-errors" data-async-form-errors hidden></div>
            <input type="hidden" name="service_type" value="gcash_toggle">
            <input type="hidden" name="business_unit_id" value="<?= (int)$unitId ?>">
            <input type="hidden" name="gcash_enabled" value="0">

            <label class="settings-gateway-toggle">
              <input type="checkbox" id="gcash-enabled-checkbox" name="gcash_enabled" value="1" <?= $gcashEnabled ? 'checked' : '' ?> style="width: 18px; height: 18px; accent-color: var(--brand-emerald, #10b981); cursor: pointer;">
              <span style="font-weight: 600; font-size: 0.88rem; color: var(--ink);">Enable GCash for <?= e($unitName) ?></span>
            </label>

            <button type="submit" class="btn primary" id="gcash-toggle-submit-btn" style="width: 100%; height: 40px; font-weight: 600;">
              Update GCash Status
            </button>
          </form>

          <div class="settings-gateway-otp" data-brgy-accordion>
            <button type="button"
                    class="brgy-accordion-trigger caption muted"
                    id="gcash-otp-trigger"
                    aria-expanded="false"
                    aria-controls="gcash-otp-panel"
                    data-brgy-accordion-trigger
                    style="font-weight: 600; font-size: 0.8rem;">
              <span style="display: inline-flex; align-items: center; gap: 0.45rem;">
                <svg class="brgy-accordion-chevron" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><polyline points="6 9 12 15 18 9"></polyline></svg>
                <span>Merchant Mobile OTP Setup (Optional)</span>
              </span>
              <span class="status <?= !empty($settings['gcash_verified']) ? 'ok' : 'neutral' ?>" id="gcash-badge">
                <?= !empty($settings['gcash_verified']) ? 'Verified' : 'Unverified' ?>
              </span>
            </button>
            <div class="brgy-accordion-panel" id="gcash-otp-panel" role="region" aria-labelledby="gcash-otp-trigger" data-brgy-accordion-panel inert>
              <div class="brgy-accordion-inner">
            <form method="post" action="<?= e($paymentSettingAction) ?>" id="gcash-setup-form" data-async-mutate data-async-pending="Confirming..." style="margin-top: 0.85rem;">
              <?= \App\Core\CSRF::field() ?>
              <div class="async-form-errors" data-async-form-errors hidden></div>
              <input type="hidden" name="service_type" value="gcash">
              <input type="hidden" name="business_unit_id" value="<?= (int)$unitId ?>">

              <div class="field" style="margin-bottom: 0.85rem;">
                <label for="gcash-mobile" style="display: block; font-weight: 600; font-size: 0.84rem; margin-bottom: 0.3rem;">GCash Mobile Number *</label>
                <div class="row" style="gap: 0.4rem; align-items: stretch; flex-wrap: nowrap;">
                  <input id="gcash-mobile" name="mobile_number" type="tel" value="<?= e($settings['gcash_mobile'] ?? '') ?>" placeholder="0917XXXXXXX" style="flex: 1 1 auto; min-width: 120px; height: 38px;" required>
                  <button type="button" class="btn secondary btn-sm" id="gcash-send-otp-btn" style="height: 38px; padding: 0 0.85rem; font-size: 0.82rem; font-weight: 600; white-space: nowrap; flex-shrink: 0;" disabled>Send OTP</button>
                </div>
                <div id="gcash-otp-notice" class="caption" style="margin-top: 0.35rem; color: var(--primary, #0284c7); font-size: 0.78rem; min-height: 1.15rem;"></div>
              </div>

              <div class="field" style="margin-bottom: 0;">
                <label for="gcash-otp" style="display: block; font-weight: 600; font-size: 0.84rem; margin-bottom: 0.3rem;">6-Digit OTP *</label>
                <div class="row" style="gap: 0.4rem; align-items: stretch; flex-wrap: nowrap;">
                  <input id="gcash-otp" name="otp" type="text" maxlength="6" placeholder="6-digit code" style="flex: 1 1 auto; min-width: 120px; height: 38px;" disabled autocomplete="off">
                  <button type="button" class="btn secondary btn-sm" id="gcash-verify-otp-btn" style="height: 38px; padding: 0 0.85rem; font-size: 0.82rem; font-weight: 600; white-space: nowrap; flex-shrink: 0;" disabled>Verify OTP</button>
                </div>
                <div id="gcash-verify-status" class="caption" style="margin-top: 0.35rem; font-size: 0.78rem; min-height: 1.15rem;"></div>
              </div>

              <!-- Hidden confirmation flag (server checks OTP verification table regardless) -->
              <input type="hidden" id="gcash-is-verified" name="is_verified" value="<?= !empty($settings['gcash_verified']) ? '1' : '0' ?>">

              <div style="margin-top: 1rem;">
                <button type="submit" class="btn secondary" id="gcash-confirm-btn" style="width: 100%; height: 38px; font-weight: 600;" <?= empty($settings['gcash_verified']) ? 'disabled' : '' ?>>
                  Confirm GCash Setup
                </button>
              </div>
            </form>
              </div>
            </div>
          </div>
        </div>
      </div>

      <!-- MAYA ONLINE PAYMENT (SIMULATED) -->
      <div class="settings-gateway-card" id="maya-settings-card">
        <div class="settings-gateway-card-inner">
          <div class="settings-gateway-head">
            <h3 style="margin: 0; font-size: 1.05rem; font-weight: 700; color: #16a34a;">Maya (Simulated)</h3>
            <span class="status <?= $mayaEnabled ? 'ok' : 'neutral' ?>" id="maya-toggle-badge">
              <?= $mayaEnabled ? 'Enabled' : 'Disabled' ?>
            </span>
          </div>

          <form method="post" action="<?= e($paymentSettingAction) ?>" id="maya-toggle-form" data-async-mutate data-async-pending="Updating..." style="display: flex; flex-direction: column; gap: 0.85rem;">
            <?= \App\Core\CSRF::field() ?>
            <div class="async-form-errors" data-async-form-errors hidden></div>
            <input type="hidden" name="service_type" value="maya_toggle">
            <input type="hidden" name="business_unit_id" value="<?= (int)$unitId ?>">
            <input type="hidden" name="maya_enabled" value="0">

            <label class="settings-gateway-toggle">
              <input type="checkbox" id="maya-enabled-checkbox" name="maya_enabled" value="1" <?= $mayaEnabled ? 'checked' : '' ?> style="width: 18px; height: 18px; accent-color: var(--brand-emerald, #10b981); cursor: pointer;">
              <span style="font-weight: 600; font-size: 0.88rem; color: var(--ink);">Enable Maya for <?= e($unitName) ?></span>
            </label>

            <button type="submit" class="btn primary" id="maya-toggle-submit-btn" style="width: 100%; height: 40px; font-weight: 600;">
              Update Maya Status
            </button>
          </form>

          <div class="settings-gateway-otp" data-brgy-accordion>
            <button type="button"
                    class="brgy-accordion-trigger caption muted"
                    id="maya-otp-trigger"
                    aria-expanded="false"
                    aria-controls="maya-otp-panel"
                    data-brgy-accordion-trigger
                    style="font-weight: 600; font-size: 0.8rem;">
              <span style="display: inline-flex; align-items: center; gap: 0.45rem;">
                <svg class="brgy-accordion-chevron" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><polyline points="6 9 12 15 18 9"></polyline></svg>
                <span>Merchant Mobile OTP Setup (Optional)</span>
              </span>
              <span class="status <?= !empty($settings['maya_verified']) ? 'ok' : 'neutral' ?>" id="maya-badge">
                <?= !empty($settings['maya_verified']) ? 'Verified' : 'Unverified' ?>
              </span>
            </button>
            <div class="brgy-accordion-panel" id="maya-otp-panel" role="region" aria-labelledby="maya-otp-trigger" data-brgy-accordion-panel inert>
              <div class="brgy-accordion-inner">
            <form method="post" action="<?= e($paymentSettingAction) ?>" id="maya-setup-form" data-async-mutate data-async-pending="Confirming..." style="margin-top: 0.85rem;">
              <?= \App\Core\CSRF::field() ?>
              <div class="async-form-errors" data-async-form-errors hidden></div>
              <input type="hidden" name="service_type" value="maya">
              <input type="hidden" name="business_unit_id" value="<?= (int)$unitId ?>">

              <div class="field" style="margin-bottom: 0.85rem;">
                <label for="maya-mobile" style="display: block; font-weight: 600; font-size: 0.84rem; margin-bottom: 0.3rem;">Maya Mobile Number *</label>
                <div class="row" style="gap: 0.4rem; align-items: stretch; flex-wrap: nowrap;">
                  <input id="maya-mobile" name="mobile_number" type="tel" value="<?= e($settings['maya_mobile'] ?? '') ?>" placeholder="0918XXXXXXX" style="flex: 1 1 auto; min-width: 120px; height: 38px;" required>
                  <button type="button" class="btn secondary btn-sm" id="maya-send-otp-btn" style="height: 38px; padding: 0 0.85rem; font-size: 0.82rem; font-weight: 600; white-space: nowrap; flex-shrink: 0;" disabled>Send OTP</button>
                </div>
                <div id="maya-otp-notice" class="caption" style="margin-top: 0.35rem; color: var(--primary, #0284c7); font-size: 0.78rem; min-height: 1.15rem;"></div>
              </div>

              <div class="field" style="margin-bottom: 0;">
                <label for="maya-otp" style="display: block; font-weight: 600; font-size: 0.84rem; margin-bottom: 0.3rem;">6-Digit OTP *</label>
                <div class="row" style="gap: 0.4rem; align-items: stretch; flex-wrap: nowrap;">
                  <input id="maya-otp" name="otp" type="text" maxlength="6" placeholder="6-digit code" style="flex: 1 1 auto; min-width: 120px; height: 38px;" disabled autocomplete="off">
                  <button type="button" class="btn secondary btn-sm" id="maya-verify-otp-btn" style="height: 38px; padding: 0 0.85rem; font-size: 0.82rem; font-weight: 600; white-space: nowrap; flex-shrink: 0;" disabled>Verify OTP</button>
                </div>
                <div id="maya-verify-status" class="caption" style="margin-top: 0.35rem; font-size: 0.78rem; min-height: 1.15rem;"></div>
              </div>

              <input type="hidden" id="maya-is-verified" name="is_verified" value="<?= !empty($settings['maya_verified']) ? '1' : '0' ?>">

              <div style="margin-top: 1rem;">
                <button type="submit" class="btn secondary" id="maya-confirm-btn" style="width: 100%; height: 38px; font-weight: 600;" <?= empty($settings['maya_verified']) ? 'disabled' : '' ?>>
                  Confirm Maya Setup
                </button>
              </div>
            </form>
              </div>
            </div>
          </div>
        </div>
      </div>

      <!-- CASH ON DELIVERY (COD — ALL BUSINESS UNITS) -->
      <div class="settings-gateway-card" id="cod-settings-card">
        <div class="settings-gateway-card-inner">
          <div class="settings-gateway-head">
            <h3 style="margin: 0; font-size: 1.05rem; font-weight: 700; color: var(--ink, #1f2937);">Cash on Delivery</h3>
            <span class="status <?= $codEnabled ? 'ok' : 'neutral' ?>" id="cod-toggle-badge">
              <?= $codEnabled ? 'Enabled' : 'Disabled' ?>
            </span>
          </div>

          <form method="post" action="<?= e($paymentSettingAction) ?>" id="cod-toggle-form" data-async-mutate data-async-pending="Updating..." style="display: flex; flex-direction: column; gap: 0.85rem;">
            <?= \App\Core\CSRF::field() ?>
            <div class="async-form-errors" data-async-form-errors hidden></div>
            <input type="hidden" name="service_type" value="cod">
            <input type="hidden" name="business_unit_id" value="<?= (int)$unitId ?>">
            <input type="hidden" name="cod_enabled" value="0">

            <label class="settings-gateway-toggle">
              <input type="checkbox" name="cod_enabled" value="1" <?= $codEnabled ? 'checked' : '' ?> style="width: 18px; height: 18px; accent-color: var(--brand-emerald, #10b981); cursor: pointer;">
              <span style="font-weight: 600; font-size: 0.88rem; color: var(--ink);">Enable Cash on Delivery for <?= e($unitName) ?></span>
            </label>

            <button type="submit" class="btn primary" style="width: 100%; height: 40px; font-weight: 600;">
              Update COD Status
            </button>
          </form>
        </div>
      </div>
    </div>
    </div></div>
  </div>
</section>

<!-- ZAMBOANGA CITY DELIVERY COVERAGE & MAXIM TIERED TARIFF -->
<?php
  $delivOpen = $isExpanded('delivery-coverage-settings-section');
  $delivCfg = is_array($deliveryConfig ?? null) ? $deliveryConfig : [];
  $delivBarangays = is_array($deliveryBarangays ?? null) ? $deliveryBarangays : [];
  $deliverySettingAction = (!empty($isSuper) && !empty($_SERVER['REQUEST_URI']) && str_contains((string)$_SERVER['REQUEST_URI'], '/manager/units/'))
      ? '/manager/units/' . (int)$unitId . '/settings/delivery'
      : '/manager/settings/delivery' . $unitQuery;
  $delivByDistrict = ['District I' => [], 'District II' => []];
  foreach ($delivBarangays as $dbItem) {
      $delivByDistrict[(string)$dbItem['district']][] = $dbItem;
  }
?>
<section class="card settings-section-card" id="delivery-coverage-settings-section" data-settings-accordion>
  <div class="settings-card-head">
    <button type="button"
            class="settings-accordion-trigger"
            id="settings-trigger-delivery"
            aria-expanded="<?= $delivOpen ? 'true' : 'false' ?>"
            aria-controls="settings-panel-delivery"
            data-settings-accordion-trigger>
      <span class="settings-accordion-heading">
        <?= $renderChevron() ?>
        <h2 class="settings-card-title">Zamboanga City Delivery Coverage &amp; Tariff</h2>
      </span>
    </button>
  </div>

  <div class="settings-accordion-body<?= $delivOpen ? ' is-open' : '' ?>"
       id="settings-panel-delivery"
       role="region"
       aria-labelledby="settings-trigger-delivery"
       <?= $delivOpen ? '' : 'inert' ?>>
    <div class="settings-accordion-inner"><div class="settings-accordion-content">
    <form method="post" action="<?= e($deliverySettingAction) ?>" id="delivery-coverage-form" data-async-mutate data-async-pending="Saving...">
      <?= \App\Core\CSRF::field() ?>
      <div class="async-form-errors" data-async-form-errors hidden></div>
      <input type="hidden" name="manage_barangay_toggles" value="1">

      <div class="settings-profile-grid" style="grid-template-columns: repeat(2, minmax(0, 1fr));">
        <div class="field" style="margin: 0;">
          <label for="origin-barangay-id" style="display: block; font-weight: 600; font-size: 0.88rem; margin-bottom: 0.35rem;">Branch Origin Barangay *</label>
          <select id="origin-barangay-id" name="origin_barangay_id" required style="width: 100%; height: 40px;">
            <?php foreach (['District I', 'District II'] as $dLabel): ?>
              <optgroup label="<?= e($dLabel) ?>">
                <?php foreach ($delivByDistrict[$dLabel] as $b): ?>
                  <option value="<?= (int)$b['barangay_id'] ?>" <?= ((int)($delivCfg['origin_barangay_id'] ?? 0) === (int)$b['barangay_id']) ? 'selected' : '' ?>>
                    <?= e($b['barangay_name']) ?>
                  </option>
                <?php endforeach; ?>
              </optgroup>
            <?php endforeach; ?>
          </select>
        </div>

        <div class="field" style="margin: 0;">
          <label for="same-barangay-fee" style="display: block; font-weight: 600; font-size: 0.88rem; margin-bottom: 0.35rem;">Same-Barangay Flat Fee (₱) *</label>
          <input id="same-barangay-fee" name="same_barangay_delivery_fee" type="number" step="0.01" min="0" required value="<?= e(number_format((float)($delivCfg['same_barangay_delivery_fee'] ?? 25.00), 2, '.', '')) ?>" style="width: 100%; height: 40px;">
        </div>
      </div>

      <p class="caption muted" style="margin: 0.65rem 0 0 0; font-size: 0.82rem;">
        Inter-barangay fees are auto-calculated from barangay center coordinates using Maxim Zamboanga City rates.
      </p>

      <?php $enabledBarangayCount = count(array_filter($delivBarangays, static fn($x) => !empty($x['is_active']))); ?>
      <div class="brgy-accordion" data-brgy-accordion>
        <button type="button"
                class="brgy-accordion-trigger"
                id="brgy-accordion-trigger"
                aria-expanded="false"
                aria-controls="brgy-accordion-panel"
                data-brgy-accordion-trigger>
          <span>Supported Zamboanga City Barangays (<?= $enabledBarangayCount ?> / <?= count($delivBarangays) ?> enabled)</span>
          <svg class="brgy-accordion-chevron" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><polyline points="6 9 12 15 18 9"></polyline></svg>
        </button>
        <div class="brgy-accordion-panel" id="brgy-accordion-panel" role="region" aria-labelledby="brgy-accordion-trigger" data-brgy-accordion-panel>
          <div class="brgy-accordion-inner">
            <div style="display: grid; grid-template-columns: repeat(auto-fit, minmax(240px, 1fr)); gap: 0.5rem; padding-top: 0.85rem;">
              <?php foreach ($delivBarangays as $b): ?>
                <label style="display: flex; align-items: center; justify-content: space-between; gap: 0.5rem; padding: 0.4rem 0.6rem; border: 1px solid var(--line, #e5e7eb); border-radius: 6px; font-size: 0.84rem; cursor: pointer;">
                  <span style="display: inline-flex; align-items: center; gap: 0.45rem;">
                    <input type="checkbox" name="enabled_barangay_ids[]" value="<?= (int)$b['barangay_id'] ?>" <?= !empty($b['is_active']) ? 'checked' : '' ?> style="width: 15px; height: 15px; accent-color: var(--brand-emerald, #10b981);">
                    <span><strong><?= e($b['barangay_name']) ?></strong> <span class="caption muted">(<?= e($b['district']) ?>)</span></span>
                  </span>
                  <span class="caption tabular muted">₱<?= number_format((float)$b['delivery_fee'], 2) ?></span>
                </label>
              <?php endforeach; ?>
            </div>
          </div>
        </div>
      </div>

      <div style="margin-top: 1.25rem; display: flex; justify-content: flex-end;">
        <button type="submit" class="btn primary" style="height: 40px; padding: 0 1.25rem; font-weight: 600;">Save Delivery Settings</button>
      </div>
    </form>
    </div></div>
  </div>
</section>

<?php if ((int)($unitId ?? 0) === 2): ?>
<!-- VETERINARY CLINIC CLINICAL WORKFLOW SETTINGS -->
<?php $vetClinOpen = $isExpanded('vet-clinical-settings-section'); ?>
<section class="card settings-section-card" id="vet-clinical-settings-section" data-settings-accordion>
  <div class="settings-card-head">
    <button type="button"
            class="settings-accordion-trigger"
            id="settings-trigger-vet-clinical"
            aria-expanded="<?= $vetClinOpen ? 'true' : 'false' ?>"
            aria-controls="settings-panel-vet-clinical"
            data-settings-accordion-trigger>
      <span class="settings-accordion-heading">
        <?= $renderChevron() ?>
        <h2 class="settings-card-title">Veterinary Clinic — Clinical Workflow Settings</h2>
      </span>
    </button>
  </div>

  <div class="settings-accordion-body<?= $vetClinOpen ? ' is-open' : '' ?>"
       id="settings-panel-vet-clinical"
       role="region"
       aria-labelledby="settings-trigger-vet-clinical"
       <?= $vetClinOpen ? '' : 'inert' ?>>
    <div class="settings-accordion-inner"><div class="settings-accordion-content">
    <?php
      $clinicalSettingsRedirect = (!empty($isSuper) && !empty($_SERVER['REQUEST_URI']) && str_contains((string)$_SERVER['REQUEST_URI'], '/manager/units/'))
          ? '/manager/units/2/settings'
          : '/manager/settings' . $unitQuery;
    ?>
    <form method="post" action="/vet/clinical/settings">
      <?= \App\Core\CSRF::field() ?>
      <input type="hidden" name="redirect_to" value="<?= e($clinicalSettingsRedirect) ?>">
      <div class="settings-profile-grid">
        <div class="field" style="margin: 0;">
          <label for="mgr-vet-lab-email" style="display: block; font-weight: 600; font-size: 0.88rem; margin-bottom: 0.35rem;">Official Lab Receiving Email</label>
          <input id="mgr-vet-lab-email" name="vet_lab_receiving_email" type="email" maxlength="255" value="<?= e($settings['vet_lab_receiving_email'] ?? '') ?>" placeholder="e.g. labresults@pawcarinovet.com" style="width: 100%; height: 40px;">
        </div>
        <div class="field" style="margin: 0;">
          <label for="mgr-vet-ltfu-days" style="display: block; font-weight: 600; font-size: 0.88rem; margin-bottom: 0.35rem;">Lost-to-Follow-Up Threshold (Days) *</label>
          <input id="mgr-vet-ltfu-days" name="vet_lost_to_followup_days" type="number" min="1" max="365" required value="<?= (int)($settings['vet_lost_to_followup_days'] ?? 14) ?>" style="width: 100%; height: 40px;">
        </div>
      </div>
      <div style="margin-top: 1.25rem; display: flex; justify-content: flex-end;">
        <button type="submit" class="btn primary" style="height: 40px; padding: 0 1.25rem; font-weight: 600;">Save Clinical Settings</button>
      </div>
    </form>
    </div></div>
  </div>
</section>
<?php endif; ?>

<!-- BUSINESS POLICIES (ALWAYS AT THE VERY BOTTOM) -->
<?php $policiesOpen = $isExpanded('business-policies-section'); ?>
<section class="card settings-section-card" id="business-policies-section" data-settings-accordion>
  <div class="settings-card-head">
    <button type="button"
            class="settings-accordion-trigger"
            id="settings-trigger-policies"
            aria-expanded="<?= $policiesOpen ? 'true' : 'false' ?>"
            aria-controls="settings-panel-policies"
            data-settings-accordion-trigger>
      <span class="settings-accordion-heading">
        <?= $renderChevron() ?>
        <h2 class="settings-card-title">Business Policies</h2>
      </span>
    </button>
  </div>

  <div class="settings-accordion-body<?= $policiesOpen ? ' is-open' : '' ?>"
       id="settings-panel-policies"
       role="region"
       aria-labelledby="settings-trigger-policies"
       <?= $policiesOpen ? '' : 'inert' ?>>
    <div class="settings-accordion-inner"><div class="settings-accordion-content">
    <div class="settings-policies-grid">
      <?php if ((int)$unitId === \App\Models\Units::vetClinicId()): ?>
        <article style="background: var(--surface-subtle, #f8fafc); border: 1px solid var(--line, #e2e8f0); border-radius: var(--radius-md, 8px); padding: 1rem 1.15rem; display: flex; flex-direction: column; gap: 0.35rem;">
          <strong style="display: flex; align-items: center; gap: 0.5rem; font-size: 0.92rem; font-weight: 650; color: var(--ink, #1e293b);">
            <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" style="color: var(--brand-emerald, #059669); flex-shrink: 0;" aria-hidden="true">
              <path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z"></path>
            </svg>
            Clinical Consultation &amp; Triage Policy
          </strong>
          <p class="caption" style="margin: 0; line-height: 1.5; color: var(--muted, #475569); font-size: 0.84rem;">
            Veterinary clinical consultations follow scheduled examination slots. Prior medical records and vaccination passports should be presented upon check-in. Critical emergency triage cases receive immediate clinical priority over routine consultations.
          </p>
        </article>

        <article style="background: var(--surface-subtle, #f8fafc); border: 1px solid var(--line, #e2e8f0); border-radius: var(--radius-md, 8px); padding: 1rem 1.15rem; display: flex; flex-direction: column; gap: 0.35rem;">
          <strong style="display: flex; align-items: center; gap: 0.5rem; font-size: 0.92rem; font-weight: 650; color: var(--ink, #1e293b);">
            <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" style="color: var(--brand-emerald, #059669); flex-shrink: 0;" aria-hidden="true">
              <path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z"></path>
            </svg>
            Prescription &amp; Medication Dispensing Policy
          </strong>
          <p class="caption" style="margin: 0; line-height: 1.5; color: var(--muted, #475569); font-size: 0.84rem;">
            Prescription animal pharmaceuticals and regulated biologics are dispensed exclusively upon authorization by a licensed veterinarian. To prevent animal cross-contamination and guarantee drug efficacy, dispensed pharmaceuticals cannot be returned for resale.
          </p>
        </article>

        <article style="background: var(--surface-subtle, #f8fafc); border: 1px solid var(--line, #e2e8f0); border-radius: var(--radius-md, 8px); padding: 1rem 1.15rem; display: flex; flex-direction: column; gap: 0.35rem;">
          <strong style="display: flex; align-items: center; gap: 0.5rem; font-size: 0.92rem; font-weight: 650; color: var(--ink, #1e293b);">
            <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" style="color: var(--brand-emerald, #059669); flex-shrink: 0;" aria-hidden="true">
              <path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z"></path>
            </svg>
            Cancellation &amp; Rescheduling Policy
          </strong>
          <p class="caption" style="margin: 0; line-height: 1.5; color: var(--muted, #475569); font-size: 0.84rem;">
            Medical appointments may be rescheduled or cancelled up to 24 hours prior to the scheduled time. Timely notice enables clinical staff to accommodate patients needing urgent consultation.
          </p>
        </article>

        <article style="background: var(--surface-subtle, #f8fafc); border: 1px solid var(--line, #e2e8f0); border-radius: var(--radius-md, 8px); padding: 1rem 1.15rem; display: flex; flex-direction: column; gap: 0.35rem;">
          <strong style="display: flex; align-items: center; gap: 0.5rem; font-size: 0.92rem; font-weight: 650; color: var(--ink, #1e293b);">
            <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" style="color: var(--brand-emerald, #059669); flex-shrink: 0;" aria-hidden="true">
              <path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z"></path>
            </svg>
            Diagnostic &amp; Procedure Consent Policy
          </strong>
          <p class="caption" style="margin: 0; line-height: 1.5; color: var(--muted, #475569); font-size: 0.84rem;">
            Specialized diagnostic blood panels, dental scaling, sedation, and minor surgical procedures require prior owner consultation and informed consent from the patient's guardian.
          </p>
        </article>
      <?php else: ?>
        <article style="background: var(--surface-subtle, #f8fafc); border: 1px solid var(--line, #e2e8f0); border-radius: var(--radius-md, 8px); padding: 1rem 1.15rem; display: flex; flex-direction: column; gap: 0.35rem;">
          <strong style="display: flex; align-items: center; gap: 0.5rem; font-size: 0.92rem; font-weight: 650; color: var(--ink, #1e293b);">
            <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" style="color: var(--brand-emerald, #059669); flex-shrink: 0;" aria-hidden="true">
              <path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z"></path>
            </svg>
            Return &amp; Refund Policy
          </strong>
          <p class="caption" style="margin: 0; line-height: 1.5; color: var(--muted, #475569); font-size: 0.84rem;">
            Pet retail items are eligible for refund or exchange within 7 days of purchase upon presentation of valid receipt. Returned items must be undamaged, unopened, and undergo physical inspection before being restored to sellable inventory.
          </p>
        </article>

        <article style="background: var(--surface-subtle, #f8fafc); border: 1px solid var(--line, #e2e8f0); border-radius: var(--radius-md, 8px); padding: 1rem 1.15rem; display: flex; flex-direction: column; gap: 0.35rem;">
          <strong style="display: flex; align-items: center; gap: 0.5rem; font-size: 0.92rem; font-weight: 650; color: var(--ink, #1e293b);">
            <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" style="color: var(--brand-emerald, #059669); flex-shrink: 0;" aria-hidden="true">
              <path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z"></path>
            </svg>
            Pet Safety &amp; Perishable Feeds Policy
          </strong>
          <p class="caption" style="margin: 0; line-height: 1.5; color: var(--muted, #475569); font-size: 0.84rem;">
            Perishable animal feeds, prescription veterinary supplements, and opened treats cannot be returned for resale to prevent pet cross-contamination. Damaged or expired inventory must be processed via decrease stock adjustment.
          </p>
        </article>

        <article style="background: var(--surface-subtle, #f8fafc); border: 1px solid var(--line, #e2e8f0); border-radius: var(--radius-md, 8px); padding: 1rem 1.15rem; display: flex; flex-direction: column; gap: 0.35rem;">
          <strong style="display: flex; align-items: center; gap: 0.5rem; font-size: 0.92rem; font-weight: 650; color: var(--ink, #1e293b);">
            <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" style="color: var(--brand-emerald, #059669); flex-shrink: 0;" aria-hidden="true">
              <path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z"></path>
            </svg>
            Store Order &amp; Cancellation Policy
          </strong>
          <p class="caption" style="margin: 0; line-height: 1.5; color: var(--muted, #475569); font-size: 0.84rem;">
            Online delivery and in-store pickup orders may be cancelled prior to dispatch. Cancelled orders automatically release reserved inventory allocations.
          </p>
        </article>

        <article style="background: var(--surface-subtle, #f8fafc); border: 1px solid var(--line, #e2e8f0); border-radius: var(--radius-md, 8px); padding: 1rem 1.15rem; display: flex; flex-direction: column; gap: 0.35rem;">
          <strong style="display: flex; align-items: center; gap: 0.5rem; font-size: 0.92rem; font-weight: 650; color: var(--ink, #1e293b);">
            <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" style="color: var(--brand-emerald, #059669); flex-shrink: 0;" aria-hidden="true">
              <path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z"></path>
            </svg>
            Payment &amp; Transaction Verification
          </strong>
          <p class="caption" style="margin: 0; line-height: 1.5; color: var(--muted, #475569); font-size: 0.84rem;">
            Electronic e-wallet settlements (GCash and Maya) require two-factor phone number verification before merchant receiving channels are activated.
          </p>
        </article>
      <?php endif; ?>
    </div>
    </div></div>
  </div>
</section>

<style>
.brgy-accordion {
  margin-top: 1.15rem;
  border: 1px solid var(--line, #e2e8f0);
  border-radius: 8px;
  padding: 0.75rem 1rem;
  background: var(--surface, #fff);
}
.brgy-accordion-trigger {
  width: 100%;
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 0.75rem;
  background: transparent;
  border: 0;
  padding: 0;
  cursor: pointer;
  font-weight: 600;
  font-size: 0.88rem;
  color: var(--ink, #1e293b);
  text-align: left;
}
.brgy-accordion-chevron {
  flex-shrink: 0;
  transition: transform 240ms ease;
}
.brgy-accordion-trigger[aria-expanded="true"] .brgy-accordion-chevron {
  transform: rotate(180deg);
}
.brgy-accordion-panel {
  display: grid;
  grid-template-rows: 0fr;
  opacity: 0;
  transition: grid-template-rows 240ms ease, opacity 200ms ease;
}
.brgy-accordion-panel.is-open {
  grid-template-rows: 1fr;
  opacity: 1;
}
.brgy-accordion-inner {
  overflow: hidden;
  min-height: 0;
}
</style>
<script>
(function () {
  var brgyAccs = document.querySelectorAll('[data-brgy-accordion]');
  brgyAccs.forEach(function (acc) {
    var trig = acc.querySelector('[data-brgy-accordion-trigger]');
    var pnl = acc.querySelector('[data-brgy-accordion-panel]');
    if (!trig || !pnl) return;
    trig.addEventListener('click', function () {
      var willOpen = trig.getAttribute('aria-expanded') !== 'true';
      trig.setAttribute('aria-expanded', willOpen ? 'true' : 'false');
      pnl.classList.toggle('is-open', willOpen);
      pnl.inert = !willOpen;
    });
  });

  var cards = document.querySelectorAll('[data-settings-accordion]');
  if (!cards.length) return;

  function setExpanded(card, expanded) {
    var trigger = card.querySelector('[data-settings-accordion-trigger]');
    if (!trigger) return;
    var panelId = trigger.getAttribute('aria-controls');
    var panel = panelId ? document.getElementById(panelId) : null;
    trigger.setAttribute('aria-expanded', expanded ? 'true' : 'false');
    if (panel) {
      panel.classList.toggle('is-open', expanded);
      panel.inert = !expanded;
    }
  }

  cards.forEach(function (card) {
    var trigger = card.querySelector('[data-settings-accordion-trigger]');
    if (!trigger) return;

    trigger.addEventListener('click', function () {
      var isOpen = trigger.getAttribute('aria-expanded') === 'true';
      setExpanded(card, !isOpen);
    });

    // Auto-expand card if HTML5 validation or async form errors appear inside it
    card.addEventListener('invalid', function () {
      setExpanded(card, true);
    }, true);

    var errBoxes = card.querySelectorAll('[data-async-form-errors]');
    if (errBoxes.length && typeof MutationObserver !== 'undefined') {
      errBoxes.forEach(function (box) {
        var obs = new MutationObserver(function () {
          if (!box.hidden && box.textContent.trim() !== '') {
            setExpanded(card, true);
          }
        });
        obs.observe(box, { attributes: true, attributeFilter: ['hidden'], childList: true, subtree: true });
      });
    }
  });
})();
</script>
