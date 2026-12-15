<?php
if (!empty($GLOBALS['_paw_delivery_app_modal_rendered'])) {
    return;
}
$GLOBALS['_paw_delivery_app_modal_rendered'] = true;
/**
 * 3-Part Delivery Personnel Application Modal (Live Camera Capture Only).
 * Rendered only for eligible, email-verified customers without a pending application.
 * Strictly zero step numbers and strictly zero file-upload inputs.
 */
?>
<dialog class="modal delivery-app-modal" id="delivery-application-modal" aria-labelledby="delivery-app-modal-title">
  <div class="modal-head delivery-app-modal-head">
    <h3 id="delivery-app-modal-title">Delivery Personnel Application</h3>
    <button type="button" class="btn ghost btn-sm" data-modal-close aria-label="Close application modal">&times;</button>
  </div>

  <div class="modal-body delivery-app-modal-body"
       data-delivery-app-wizard
       data-submit-url="/profile/rider-application"
       data-csrf-token="<?= e(\App\Core\CSRF::token()) ?>">

    <div class="delivery-app-stage">
      <!-- Part: Personal Details -->
      <section class="delivery-app-panel is-active" data-da-panel="personal" aria-labelledby="da-heading-personal">
        <h4 class="delivery-app-heading" id="da-heading-personal">Personal Details</h4>
        <p class="caption muted delivery-app-sub">Enter your legal name and active mobile number as shown on your Professional Driver's License.</p>

        <div class="form-grid-2">
          <div class="field">
            <label for="da_last_name">Last Name</label>
            <input id="da_last_name" name="last_name" type="text" autocomplete="family-name" placeholder="e.g. Dela Cruz" data-da-field="last_name">
            <div class="field-error" data-da-error="last_name" hidden></div>
          </div>
          <div class="field">
            <label for="da_first_name">First Name</label>
            <input id="da_first_name" name="first_name" type="text" autocomplete="given-name" placeholder="e.g. Juan" data-da-field="first_name">
            <div class="field-error" data-da-error="first_name" hidden></div>
          </div>
        </div>

        <div class="form-grid-2">
          <div class="field">
            <div class="field-label-row">
              <label for="da_middle_name" style="margin:0">Middle Name</label>
              <span class="label-optional">Optional</span>
            </div>
            <input id="da_middle_name" name="middle_name" type="text" autocomplete="additional-name" placeholder="e.g. Santos" data-da-field="middle_name">
            <div class="field-error" data-da-error="middle_name" hidden></div>
          </div>
          <div class="field">
            <label for="da_phone_number">Phone Number</label>
            <input id="da_phone_number" name="phone_number" type="tel" autocomplete="tel" placeholder="e.g. 0917 123 4567" data-da-field="phone_number">
            <div class="field-error" data-da-error="phone_number" hidden></div>
          </div>
        </div>

        <div class="delivery-app-actions is-single">
          <button type="button" class="btn" data-da-confirm="personal">Confirm</button>
        </div>
      </section>

      <!-- Part: Your Plate no. -->
      <section class="delivery-app-panel" data-da-panel="plate" aria-labelledby="da-heading-plate" hidden>
        <h4 class="delivery-app-heading" id="da-heading-plate">Your Plate no.</h4>
        <p class="caption muted delivery-app-sub">Enter the vehicle plate number you will use for PawCariño deliveries (up to 6 characters).</p>

        <div class="field">
          <label for="da_plate_number">Plate Number</label>
          <input id="da_plate_number"
                 name="plate_number"
                 type="text"
                 autocomplete="off"
                 spellcheck="false"
                 placeholder="e.g. ABC123"
                 data-da-field="plate_number">
          <div class="field-error" data-da-error="plate_number" hidden></div>
        </div>

        <div class="delivery-app-actions">
          <button type="button" class="btn secondary" data-da-back="personal">Back</button>
          <button type="button" class="btn" data-da-confirm="plate">Confirm</button>
        </div>
      </section>

      <!-- Part: Upload your License (Live Camera Capture ONLY) -->
      <section class="delivery-app-panel" data-da-panel="license" aria-labelledby="da-heading-license" hidden>
        <h4 class="delivery-app-heading" id="da-heading-license">Upload your License</h4>
        <p class="caption muted delivery-app-sub">Position your Professional Driver's License clearly inside the camera frame and capture a live photo for verification.</p>

        <div class="delivery-app-camera-box" data-da-camera-box>
          <div class="delivery-app-camera-viewport">
            <video class="delivery-app-video" autoplay playsinline muted data-da-video></video>
            <img class="delivery-app-snapshot" alt="Captured Driver's License preview" data-da-snapshot hidden>
            <div class="delivery-app-camera-status" data-da-camera-status hidden>
              <p class="delivery-app-camera-msg" data-da-camera-msg></p>
              <button type="button" class="btn secondary btn-sm" data-da-retry-camera>Retry Camera</button>
            </div>
          </div>
          <div class="delivery-app-camera-controls">
            <button type="button" class="btn secondary" data-da-capture>Capture Photo</button>
          </div>
        </div>

        <div class="field-error" data-da-error="license_photo" hidden></div>
        <div class="field-error" data-da-error="submit" hidden></div>

        <div class="delivery-app-actions">
          <button type="button" class="btn secondary" data-da-back="plate">Back</button>
          <button type="button" class="btn" data-da-confirm="license">Confirm</button>
        </div>
      </section>

      <!-- Completion State -->
      <section class="delivery-app-panel delivery-app-done" data-da-panel="done" aria-live="polite" hidden>
        <div class="delivery-app-done-icon" aria-hidden="true">
          <svg width="28" height="28" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round">
            <path d="M22 11.08V12a10 10 0 1 1-5.93-9.14"></path>
            <polyline points="22 4 12 14.01 9 11.01"></polyline>
          </svg>
        </div>
        <h4 class="delivery-app-heading">Application Submitted</h4>
        <p class="muted delivery-app-done-text" data-da-done-message>Your Delivery Personnel application has been submitted and is now pending System Administrator review.</p>
        <div class="delivery-app-actions is-single">
          <button type="button" class="btn" data-modal-close>Done</button>
        </div>
      </section>
    </div>
  </div>
</dialog>
