<?php
/** @var array $staff */
/** @var array $settings */
use App\Core\CSRF;
require __DIR__ . '/_nav.php';
?>
<section class="vet-shell vc-shell" data-vet-workspace>
  <header class="vet-page-head">
    <div class="vet-page-head-main">
      <p class="vet-eyebrow">Veterinary Clinic · Administration</p>
      <h1>Clinical Workflow Settings</h1>
      <p class="vet-subtitle">Configure the official lab receiving email shown on Section 05 referral slips and the lost-to-follow-up threshold.</p>
    </div>
  </header>

  <article class="vet-panel">
    <form method="post" action="/vet/clinical/settings" class="vc-form">
      <?= CSRF::field() ?>
      <input type="hidden" name="redirect_to" value="/vet/clinical/settings">

      <div class="vc-grid-2">
        <div class="vc-field">
          <label for="vet_lab_receiving_email">Official Lab Receiving Email</label>
          <input
            id="vet_lab_receiving_email"
            name="vet_lab_receiving_email"
            type="email"
            maxlength="255"
            value="<?= e($settings['vet_lab_receiving_email'] ?? '') ?>"
            placeholder="e.g. labresults@pawcarinovet.com"
          >
          <small class="vc-help">Displayed on digital referral slips so external laboratories know where to email results.</small>
        </div>

        <div class="vc-field">
          <label for="vet_lost_to_followup_days">Lost-to-Follow-Up Threshold (Days) *</label>
          <input
            id="vet_lost_to_followup_days"
            name="vet_lost_to_followup_days"
            type="number"
            min="1"
            max="365"
            required
            value="<?= (int)($settings['vet_lost_to_followup_days'] ?? 14) ?>"
          >
          <small class="vc-help">Consultations in AWAITING_TEST_RESULTS older than this threshold appear in the Pending Follow-Up queue.</small>
        </div>
      </div>

      <div class="vc-actions-end">
        <button type="submit" class="vc-btn vc-btn-primary">Save Clinical Settings</button>
      </div>
    </form>
  </article>
</section>
