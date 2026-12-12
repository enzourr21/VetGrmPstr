<?php
/** @var array $staff */
/** @var array $settings */
/** @var array|null $appointment */
/** @var array $appointmentPets */
/** @var array $recentAppts */
use App\Core\CSRF;
use App\Services\VetClinicalSettingsService;
require __DIR__ . '/_nav.php';

$tz = (string)($settings['timezone'] ?? 'Asia/Manila');
?>
<section class="vc-shell">
  <header class="vc-head">
    <div>
      <h1>Clinical Check-In &amp; Revisit Linking</h1>
      <p class="vc-muted">Link returning patients to an open consultation or start a separate consultation for an unrelated clinical issue.</p>
    </div>
  </header>

  <article class="vc-card">
    <h2 class="vc-section-title">Select Medical Appointment</h2>
    <form method="get" action="/vet/clinical/check-in" class="vc-inline-form">
      <select name="appointment_id" aria-label="Select Veterinary Clinic Appointment">
        <option value="">-- Choose an appointment --</option>
        <?php foreach ($recentAppts as $ra): ?>
          <option value="<?= (int)$ra['appointment_id'] ?>" <?= ($appointment && (int)$appointment['appointment_id'] === (int)$ra['appointment_id']) ? 'selected' : '' ?>>
            #<?= (int)$ra['appointment_id'] ?> · <?= e($ra['preferred_date']) ?> · <?= e($ra['owner_name']) ?> (<?= (int)$ra['pet_count'] ?> pet<?= (int)$ra['pet_count'] === 1 ? '' : 's' ?>) — <?= e($ra['status_name']) ?>
          </option>
        <?php endforeach; ?>
      </select>
      <button type="submit" class="vc-btn vc-btn-secondary">Load Appointment</button>
    </form>
  </article>

  <?php if ($appointmentPets !== []): ?>
    <div class="vc-pet-grid">
      <?php foreach ($appointmentPets as $pet): ?>
        <article class="vc-card">
          <div class="vc-pet-head">
            <div>
              <h2><?= e($pet['pet_name']) ?> <span class="vc-muted">(<?= e($pet['species']) ?><?= !empty($pet['breed']) ? ' · ' . e($pet['breed']) : '' ?>)</span></h2>
              <?php if ($appointment): ?>
                <p class="vc-muted">Appointment #<?= (int)$appointment['appointment_id'] ?> · <?= e($appointment['status_name']) ?> (independent of clinical consultation status)</p>
              <?php endif; ?>
            </div>
          </div>

          <?php if (!empty($pet['linked_consultations'])): ?>
            <div class="vc-subblock">
              <h3>Consultations on This Appointment</h3>
              <ul class="vc-link-list">
                <?php foreach ($pet['linked_consultations'] as $lc): ?>
                  <li>
                    <a href="/vet/clinical/consultations/<?= (int)$lc['medical_record_id'] ?>"><strong><?= e($lc['record_number']) ?></strong></a>
                    <span class="vc-badge"><?= e($lc['record_status']) ?></span>
                    <?php if (!empty($lc['has_post_finalization_addendum'])): ?>
                      <span class="vc-badge vc-badge-info">Addendum Added</span>
                    <?php endif; ?>
                  </li>
                <?php endforeach; ?>
              </ul>
            </div>
          <?php endif; ?>

          <?php if (!empty($pet['open_consultations'])): ?>
            <div class="vc-subblock">
              <h3>Option 1: Link to an Open Consultation (Revisit / Same-Day Return)</h3>
              <?php foreach ($pet['open_consultations'] as $oc): ?>
                <div class="vc-open-consult-row">
                  <div>
                    <a href="/vet/clinical/consultations/<?= (int)$oc['medical_record_id'] ?>"><strong><?= e($oc['record_number']) ?></strong></a>
                    <span class="vc-badge vc-badge-warn"><?= e($oc['record_status']) ?></span>
                    <div class="vc-muted">
                      Started <?= e(VetClinicalSettingsService::formatForClinic((string)$oc['header_display_at'], $tz)) ?>
                      · <?= (int)$oc['encounter_count'] ?> visit tab(s)
                    </div>
                  </div>
                  <form method="post" action="/vet/clinical/consultations/<?= (int)$oc['medical_record_id'] ?>/encounters">
                    <?= CSRF::field() ?>
                    <?php if ($appointment): ?>
                      <input type="hidden" name="appointment_id" value="<?= (int)$appointment['appointment_id'] ?>">
                    <?php endif; ?>
                    <button type="submit" class="vc-btn vc-btn-primary vc-btn-sm">Add Revisit Tab</button>
                  </form>
                </div>
              <?php endforeach; ?>
            </div>
          <?php endif; ?>

          <div class="vc-subblock">
            <h3><?= !empty($pet['open_consultations']) ? 'Option 2: Start New Consultation (Unrelated Clinical Issue)' : 'Start New Consultation' ?></h3>
            <form method="post" action="/vet/clinical/consultations/start">
              <?= CSRF::field() ?>
              <input type="hidden" name="pet_id" value="<?= (int)$pet['pet_id'] ?>">
              <?php if ($appointment): ?>
                <input type="hidden" name="appointment_id" value="<?= (int)$appointment['appointment_id'] ?>">
              <?php endif; ?>
              <button type="submit" class="vc-btn vc-btn-secondary">Start New Consultation for <?= e($pet['pet_name']) ?></button>
            </form>
          </div>
        </article>
      <?php endforeach; ?>
    </div>
  <?php endif; ?>
</section>
