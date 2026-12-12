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
$backUrl = !empty($staff['is_recep']) && empty($staff['is_vet'])
    ? '/vetclinic/receptionist/appointments'
    : '/vetclinic/vet/appointments';
?>
<section class="vet-shell vc-shell" data-vet-workspace>
  <div class="vet-breadcrumb">
    <a href="<?= e($backUrl) ?>">&larr; Back to Appointments</a>
  </div>

  <header class="vet-page-head">
    <div class="vet-page-head-main">
      <p class="vet-eyebrow">Veterinary Clinic · Clinical Check-In</p>
      <h1>Clinical Check-In &amp; Revisit Linking</h1>
      <p class="vet-subtitle">Link returning patients to an open consultation or start a separate consultation for an unrelated clinical issue.</p>
    </div>
  </header>

  <?php if ($appointment): ?>
    <section class="vet-panel vc-appt-summary-bar">
      <div class="vc-appt-summary-row">
        <div>
          <span class="vet-eyebrow" style="margin-bottom:0.15rem;">Selected Appointment</span>
          <div style="font-weight:700;font-size:1rem;color:var(--vet-ink,#111827);">
            Appointment #<?= (int)$appointment['appointment_id'] ?>
            · <?= e($appointment['owner_name']) ?>
            <span class="vc-badge vc-badge-info" style="margin-left:0.35rem;"><?= e($appointment['status_name']) ?></span>
          </div>
          <div class="vet-cell-sub" style="margin-top:0.2rem;">
            Scheduled <?= e($appointment['preferred_date']) ?><?= !empty($appointment['preferred_time']) ? ' · ' . e(date('g:i A', strtotime((string)$appointment['preferred_time']))) : '' ?>
            · <?= count($appointmentPets) ?> patient<?= count($appointmentPets) === 1 ? '' : 's' ?>
          </div>
        </div>
        <details class="vc-change-appt-details">
          <summary class="vet-btn vet-btn-ghost vet-btn-sm">Change appointment</summary>
          <form method="get" action="/vet/clinical/check-in" class="vc-inline-form" style="margin-top:0.65rem;">
            <select name="appointment_id" aria-label="Select Veterinary Clinic Appointment" class="vet-select">
              <option value="">-- Choose an appointment --</option>
              <?php foreach ($recentAppts as $ra): ?>
                <option value="<?= (int)$ra['appointment_id'] ?>" <?= ((int)$appointment['appointment_id'] === (int)$ra['appointment_id']) ? 'selected' : '' ?>>
                  #<?= (int)$ra['appointment_id'] ?> · <?= e($ra['preferred_date']) ?> · <?= e($ra['owner_name']) ?> (<?= (int)$ra['pet_count'] ?> pet<?= (int)$ra['pet_count'] === 1 ? '' : 's' ?>) — <?= e($ra['status_name']) ?>
                </option>
              <?php endforeach; ?>
            </select>
            <button type="submit" class="vet-btn vet-btn-secondary vet-btn-sm">Load</button>
          </form>
        </details>
      </div>
    </section>
  <?php else: ?>
    <section class="vet-panel">
      <div class="vet-panel-head">
        <div>
          <h2>Select Medical Appointment</h2>
        </div>
      </div>
      <form method="get" action="/vet/clinical/check-in" class="vc-inline-form">
        <select name="appointment_id" aria-label="Select Veterinary Clinic Appointment" class="vet-select">
          <option value="">-- Choose an appointment --</option>
          <?php foreach ($recentAppts as $ra): ?>
            <option value="<?= (int)$ra['appointment_id'] ?>">
              #<?= (int)$ra['appointment_id'] ?> · <?= e($ra['preferred_date']) ?> · <?= e($ra['owner_name']) ?> (<?= (int)$ra['pet_count'] ?> pet<?= (int)$ra['pet_count'] === 1 ? '' : 's' ?>) — <?= e($ra['status_name']) ?>
            </option>
          <?php endforeach; ?>
        </select>
        <button type="submit" class="vet-btn vet-btn-primary">Load Appointment</button>
      </form>
    </section>
  <?php endif; ?>

  <?php if ($appointmentPets !== []): ?>
    <div class="vc-pet-grid">
      <?php foreach ($appointmentPets as $pet): ?>
        <article class="vet-panel">
          <div class="vc-pet-head">
            <div>
              <h2 style="margin:0 0 0.25rem;"><?= e($pet['pet_name']) ?> <span class="vc-muted">(<?= e($pet['species']) ?><?= !empty($pet['breed']) ? ' · ' . e($pet['breed']) : '' ?>)</span></h2>
              <?php if ($appointment): ?>
                <p class="vc-muted" style="margin:0;">Appointment #<?= (int)$appointment['appointment_id'] ?> · <?= e($appointment['status_name']) ?> (independent of clinical consultation status)</p>
              <?php endif; ?>
              <?php if (!empty($pet['chief_complaint'])): ?>
                <p style="margin: 0.45rem 0 0; font-size: 0.9rem;"><strong>Reason for Visit / Chief Complaint:</strong> <?= e($pet['chief_complaint']) ?></p>
              <?php endif; ?>
            </div>
          </div>

          <?php if (!empty($pet['linked_consultations'])): ?>
            <div class="vc-subblock">
              <h3>Consultations on This Appointment</h3>
              <ul class="vc-link-list">
                <?php foreach ($pet['linked_consultations'] as $lc): ?>
                  <li>
                    <a href="/vet/clinical/consultations/<?= (int)$lc['medical_record_id'] ?>" class="vet-inline-link"><strong><?= e($lc['record_number']) ?></strong></a>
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
                    <a href="/vet/clinical/consultations/<?= (int)$oc['medical_record_id'] ?>" class="vet-inline-link"><strong><?= e($oc['record_number']) ?></strong></a>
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
                    <button type="submit" class="vet-btn vet-btn-primary vet-btn-sm">Add Revisit Tab</button>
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
              <button type="submit" class="vet-btn <?= !empty($pet['open_consultations']) ? 'vet-btn-secondary' : 'vet-btn-primary' ?>">
                Start New Consultation for <?= e($pet['pet_name']) ?>
              </button>
            </form>
          </div>
        </article>
      <?php endforeach; ?>
    </div>
  <?php endif; ?>
</section>
