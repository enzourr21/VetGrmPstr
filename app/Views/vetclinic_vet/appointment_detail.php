<?php
/** @var array $vet */
/** @var array $appointment */
use App\Core\CSRF;
use App\Services\VeterinarianClinicalService;

$a = $appointment;
$st = (string)$a['status_name'];
$stSlug = strtolower(str_replace(' ', '-', $st));
$pets = $a['pets'] ?? [];
$recordsByPet = $a['records_by_pet'] ?? [];
$isVet = !empty($vet['is_vet']);
$isNurse = !empty($vet['is_nurse']);
$isAssistant = !empty($vet['is_assistant']);
$myEmpId = (int)($vet['employee_id'] ?? 0);
?>
<section class="vet-shell" data-vet-workspace>
  <div class="vet-breadcrumb" data-vet-stagger>
    <a href="/vetclinic/vet/appointments">&larr; Back to Appointments</a>
  </div>

  <header class="vet-page-head" data-vet-stagger>
    <div class="vet-page-head-main">
      <p class="vet-eyebrow">Veterinary Consultation · #<?= (int)$a['appointment_id'] ?></p>
      <div class="vet-title-with-status">
        <h1><?= e($a['pet_summary']) ?></h1>
        <span class="vet-status vet-status-appt-<?= e($stSlug) ?>"><?= e($st) ?></span>
      </div>
      <p class="vet-subtitle">
        Scheduled <?= e($a['formatted_date']) ?> at <?= e($a['formatted_time']) ?> (<?= (int)$a['duration_minutes'] ?> min)
        · Owner: <?= e($a['customer_name']) ?>
      </p>
    </div>
    <?php if (empty($vet['is_oversight'])): ?>
      <div class="vet-page-actions">
        <?php if ($st === 'Confirmed'): ?>
          <form method="post" action="/vetclinic/vet/appointments/<?= (int)$a['appointment_id'] ?>/check-in" style="display:inline-flex;align-items:center;gap:0.65rem;flex-wrap:wrap;">
            <?= CSRF::field() ?>
            <button type="submit" class="vet-btn vet-btn-primary" data-vet-submit>Check In Patient</button>
            <span class="vet-muted" style="font-size:0.84rem;">Check in patient before starting consultation</span>
          </form>
        <?php elseif ($st === 'Checked-In' && !$isAssistant): ?>
          <?php
            $headerStartPetId = (count($pets) === 1 && !empty($pets[0]['pet_id']) && empty($recordsByPet[(int)$pets[0]['pet_id']]) && empty($openConsultationPetIds[(int)$pets[0]['pet_id']]))
              ? (int)$pets[0]['pet_id']
              : 0;
          ?>
          <button type="button"
                  class="vet-btn vet-btn-primary"
                  data-vet-start-modal
                  data-appt-id="<?= (int)$a['appointment_id'] ?>"
                  data-pet-id="<?= $headerStartPetId ?>">Start</button>
        <?php elseif ($st === 'In Progress' && $isVet): ?>
          <form method="post" action="/vetclinic/vet/appointments/<?= (int)$a['appointment_id'] ?>/status">
            <?= CSRF::field() ?>
            <input type="hidden" name="status" value="Completed">
            <button type="submit" class="vet-btn vet-btn-primary" data-vet-submit>Mark Consultation Completed</button>
          </form>
        <?php endif; ?>
      </div>
    <?php endif; ?>
  </header>

  <div class="vet-detail-grid">
    <div class="vet-col-primary">
      <!-- Patients & Clinical Chart Entry -->
      <section class="vet-panel" data-vet-stagger>
        <div class="vet-panel-head">
          <div>
            <h2>Patients in This Consultation</h2>
          </div>
        </div>

        <?php if ($pets === []): ?>
          <div class="vet-empty vet-empty-compact">
            <p class="vet-empty-title">No registered patient linked</p>
            <p class="vet-empty-body">You can still create a medical record directly from the Patients directory.</p>
          </div>
        <?php else: ?>
          <div class="vet-list" role="list">
            <?php foreach ($pets as $p):
              $pid = (int)$p['pet_id'];
              $existingMr = $recordsByPet[$pid] ?? null;
            ?>
              <article class="vet-list-row" role="listitem">
                <div class="vet-row-body">
                  <div class="vet-row-top">
                    <a href="/vetclinic/vet/patients/<?= $pid ?>" class="vet-row-title"><?= e($p['pet_name']) ?></a>
                    <span class="vet-subtle-meta"><?= e($p['species']) ?><?= !empty($p['breed']) ? ' · ' . e($p['breed']) : '' ?></span>
                  </div>
                  <p class="vet-row-meta">
                    <?= ucfirst((string)($p['sex'] ?? 'unknown')) ?>
                    · <?= e(VeterinarianClinicalService::formatAge($p['date_of_birth'] ?? null)) ?>
                    <?php if ($p['weight_kg'] !== null): ?>
                      · Baseline <?= e(number_format((float)$p['weight_kg'], 2)) ?> kg
                    <?php endif; ?>
                  </p>
                </div>
                <div class="vet-row-actions">
                  <a href="/vetclinic/vet/patients/<?= $pid ?>" class="vet-btn vet-btn-ghost vet-btn-sm">Profile</a>
                  <?php if (!$isAssistant): ?>
                    <?php if ($existingMr):
                      $mrAttId = (int)($existingMr['attending_employee_id'] ?? 0);
                      $isColleagueMr = ($mrAttId > 0 && $myEmpId > 0 && $mrAttId !== $myEmpId);
                    ?>
                      <a href="/vet/clinical/consultations/<?= (int)$existingMr['medical_record_id'] ?>" class="vet-btn vet-btn-primary vet-btn-sm">
                        <?= $isColleagueMr ? 'Join' : ('Open ' . e($existingMr['record_number'])) ?>
                      </a>
                    <?php elseif (in_array($st, ['Checked-In', 'In Progress'], true) && empty($openConsultationPetIds[$pid]) && empty($vet['is_oversight'])): ?>
                      <button type="button"
                              class="vet-btn vet-btn-primary vet-btn-sm"
                              data-vet-start-modal
                              data-appt-id="<?= (int)$a['appointment_id'] ?>"
                              data-pet-id="<?= $pid ?>">Start</button>
                    <?php elseif ($st === 'Confirmed' && empty($vet['is_oversight'])): ?>
                      <span class="vet-muted" style="font-size:0.8rem;">Check in patient before starting consultation</span>
                    <?php else: ?>
                      <a href="/vetclinic/vet/appointments" class="vet-btn vet-btn-secondary vet-btn-sm">
                        View Appointments
                      </a>
                    <?php endif; ?>
                  <?php endif; ?>
                </div>
              </article>
            <?php endforeach; ?>
          </div>
        <?php endif; ?>
      </section>

      <!-- Scheduled Medical Services -->
      <section class="vet-panel" data-vet-stagger>
        <div class="vet-panel-head">
          <div>
            <h2>Scheduled Clinical Services</h2>
          </div>
        </div>
        <?php if (empty($a['services'])): ?>
          <p class="vet-muted">No specific services itemized on this appointment.</p>
        <?php else: ?>
          <div class="vet-table-wrap">
            <table class="vet-table">
              <thead>
                <tr>
                  <th>Service</th>
                  <th>Assigned Clinician</th>
                  <th>Est. Duration</th>
                  <th>Service Status</th>
                </tr>
              </thead>
              <tbody>
                <?php foreach ($a['services'] as $sv): ?>
                  <tr>
                    <td data-label="Service"><span class="vet-cell-primary"><?= e($sv['service_name']) ?></span></td>
                    <td data-label="Assigned"><?= e($sv['performer_name'] ?: 'Clinic Team') ?></td>
                    <td data-label="Duration" class="tabular"><?= (int)($sv['estimated_duration_minutes'] ?: 30) ?> min</td>
                    <td data-label="Status">
                      <span class="vet-status vet-status-<?= strtolower((string)($sv['performed_status'] ?? 'pending')) ?>">
                        <?= e(ucfirst((string)($sv['performed_status'] ?? 'Pending'))) ?>
                      </span>
                    </td>
                  </tr>
                <?php endforeach; ?>
              </tbody>
            </table>
          </div>
        <?php endif; ?>

        <?php if (!empty($a['clinical_notes_clean'])): ?>
          <div class="vet-note-box">
            <span class="vet-note-label">Booking / Intake Notes</span>
            <p><?= nl2br(e($a['clinical_notes_clean'])) ?></p>
          </div>
        <?php endif; ?>
      </section>
    </div>

    <div class="vet-col-secondary">
      <section class="vet-panel" data-vet-stagger>
        <div class="vet-panel-head">
          <h2>Owner &amp; Administrative Info</h2>
        </div>
        <dl class="vet-kv-list">
          <div>
            <dt>Owner</dt>
            <dd><?= e($a['customer_name']) ?></dd>
          </div>
          <div>
            <dt>Phone</dt>
            <dd class="tabular"><?= e($a['customer_phone'] ?: 'Not on file') ?></dd>
          </div>
          <div>
            <dt>Email</dt>
            <dd><?= e($a['customer_email'] ?: 'Not on file') ?></dd>
          </div>
          <div>
            <dt>Billing Status</dt>
            <dd><?= !empty($a['invoice_status']) ? e(ucfirst((string)$a['invoice_status'])) : 'Managed by Reception' ?></dd>
          </div>
        </dl>
        <p class="vet-policy-note">
          Appointment scheduling, reassignments, and billing settlements are handled exclusively by the Veterinary Clinic reception team. Clinical treatments recorded on medical charts do not automatically modify invoices.
        </p>
      </section>
    </div>
  </div>
  <?php if (!$isAssistant): ?>
    <?php require __DIR__ . '/_start_consultation_modal.php'; ?>
  <?php endif; ?>
</section>
