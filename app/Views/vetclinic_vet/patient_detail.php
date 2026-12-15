<?php
/** @var array $vet */
/** @var array $profile */
use App\Services\VeterinarianClinicalService;

$pet = $profile['pet'];
$records = $profile['medical_records'];
$appointments = $profile['appointments'];
$diagnostics = $profile['diagnostics'];
$prescriptions = $profile['prescriptions'];
$latestVitals = $profile['latest_vitals'];
$pid = (int)$pet['pet_id'];
$initials = strtoupper(substr((string)$pet['pet_name'], 0, 2));
$isAssistant = !empty($vet['is_assistant']);
?>
<section class="vet-shell" data-vet-workspace>
  <div class="vet-breadcrumb" data-vet-stagger>
    <a href="/vetclinic/vet/patients">&larr; Back to Patients</a>
  </div>

  <!-- Patient Clinical Header -->
  <section class="vet-patient-hero" data-vet-stagger>
    <div class="vet-patient-hero-id">
      <?php if (!empty($pet['image_url'])): ?>
        <img src="<?= e($pet['image_url']) ?>" alt="<?= e($pet['pet_name']) ?>" class="vet-pet-photo-lg" width="72" height="72">
      <?php else: ?>
        <span class="vet-pet-avatar-lg" aria-hidden="true"><?= e($initials) ?></span>
      <?php endif; ?>
      <div>
        <p class="vet-eyebrow">Veterinary Clinic Patient · #<?= $pid ?></p>
        <h1><?= e($pet['pet_name']) ?></h1>
        <p class="vet-subtitle">
          <?= e($pet['species']) ?><?= !empty($pet['breed']) ? ' · ' . e($pet['breed']) : '' ?>
          · <?= e(ucfirst((string)($pet['sex'] ?? 'unknown'))) ?>
          · <?= e($profile['age_label']) ?>
          <?php if ($pet['weight_kg'] !== null): ?>
            · <?= e(number_format((float)$pet['weight_kg'], 2)) ?> kg
          <?php endif; ?>
        </p>
      </div>
    </div>
    <?php if (empty($vet['is_oversight']) && !$isAssistant):
      $activePatientRecordId = 0;
      foreach ($records as $recRow) {
        if (in_array((string)($recRow['record_status'] ?? ''), ['IN_PROGRESS', 'AWAITING_TEST_RESULTS'], true)) {
          $activePatientRecordId = (int)($recRow['medical_record_id'] ?? 0);
          break;
        }
      }
    ?>
      <div class="vet-page-actions">
        <?php if ($activePatientRecordId > 0): ?>
          <a href="/vet/clinical/consultations/<?= $activePatientRecordId ?>" class="vet-btn vet-btn-primary">
            <span>Open Active Consultation</span>
          </a>
        <?php else: ?>
          <a href="/vetclinic/vet/appointments" class="vet-btn vet-btn-primary">
            <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><line x1="12" y1="5" x2="12" y2="19"></line><line x1="5" y1="12" x2="19" y2="12"></line></svg>
            <span>Go to Appointments</span>
          </a>
        <?php endif; ?>
      </div>
    <?php endif; ?>
  </section>

  <!-- Unified Profile Metadata + Latest Vitals -->
  <div class="vet-detail-grid" <?= $isAssistant ? 'style="grid-template-columns: 1fr;"' : '' ?>>
    <?php if (!$isAssistant): ?>
    <div class="vet-col-primary">
      <!-- Medical Records History -->
      <section class="vet-panel" data-vet-stagger>
        <div class="vet-panel-head">
          <div>
            <h2>Medical Records</h2>
          </div>
          <a href="/vetclinic/vet/medical-records?pet_id=<?= $pid ?>" class="vet-link-action">Filter all charts &rarr;</a>
        </div>

        <?php if ($records === []): ?>
          <div class="vet-empty vet-empty-compact">
            <p class="vet-empty-title">No medical records recorded yet</p>
            <p class="vet-empty-body">Start this patient's first clinical chart to record measurements, SOAP findings, diagnostics, and prescriptions.</p>
            <div class="vet-empty-actions">
              <a href="/vetclinic/vet/appointments" class="vet-btn vet-btn-primary vet-btn-sm">Go to Appointments</a>
            </div>
          </div>
        <?php else: ?>
          <div class="vet-list" role="list">
            <?php foreach ($records as $r): ?>
              <article class="vet-list-row" role="listitem">
                <div class="vet-time-col">
                  <span class="vet-time-main tabular"><?= e(date('M j', strtotime((string)$r['consultation_date']))) ?></span>
                  <span class="vet-time-dur tabular"><?= e(date('Y', strtotime((string)$r['consultation_date']))) ?></span>
                </div>
                <div class="vet-row-body">
                  <div class="vet-row-top">
                    <a href="/vet/clinical/consultations/<?= (int)$r['medical_record_id'] ?>" class="vet-row-title">
                      <span class="vet-code tabular"><?= e($r['record_number']) ?></span>
                      <span><?= e($r['chief_complaint'] ?: 'Clinical Consultation') ?></span>
                    </a>
                    <span class="vet-status vet-status-<?= strtolower((string)$r['record_status']) ?>">
                      <?= e(VeterinarianClinicalService::statusLabel((string)$r['record_status'], $r['finalization_type'] ?? null)) ?>
                    </span>
                  </div>
                  <p class="vet-row-meta">
                    <?= e($r['attending_name'] ?: 'Awaiting Attending Clinician') ?>
                    · <?= (int)$r['diagnostic_count'] ?> lab<?= (int)$r['diagnostic_count'] === 1 ? '' : 's' ?>
                    · <?= (int)$r['prescription_count'] ?> Rx
                    <?php if ((int)$r['revision_count'] > 0): ?>
                      · <?= (int)$r['revision_count'] ?> revision<?= (int)$r['revision_count'] === 1 ? '' : 's' ?>
                    <?php endif; ?>
                  </p>
                </div>
                <div class="vet-row-actions">
                  <a href="/vet/clinical/consultations/<?= (int)$r['medical_record_id'] ?>" class="vet-btn vet-btn-secondary vet-btn-sm">Open Chart</a>
                </div>
              </article>
            <?php endforeach; ?>
          </div>
        <?php endif; ?>
      </section>

      <!-- Previous Veterinary Consultations -->
      <section class="vet-panel" data-vet-stagger>
        <div class="vet-panel-head">
          <div>
            <h2>Previous Veterinary Clinic Consultations</h2>
          </div>
        </div>
        <?php if ($appointments === []): ?>
          <p class="vet-muted">No scheduled Veterinary Clinic appointments on file for this patient.</p>
        <?php else: ?>
          <div class="vet-table-wrap">
            <table class="vet-table">
              <thead>
                <tr>
                  <th>Date</th>
                  <th>Services</th>
                  <th>Status</th>
                </tr>
              </thead>
              <tbody>
                <?php foreach ($appointments as $ap):
                  $stSlug = strtolower(str_replace(' ', '-', (string)$ap['status_name']));
                ?>
                  <tr>
                    <td data-label="Date" class="tabular"><?= e(date('M j, Y', strtotime((string)$ap['preferred_date']))) ?></td>
                    <td data-label="Services"><?= e($ap['services_summary'] ?: 'Clinical Consultation') ?></td>
                    <td data-label="Status"><span class="vet-status vet-status-appt-<?= e($stSlug) ?>"><?= e($ap['status_name']) ?></span></td>
                  </tr>
                <?php endforeach; ?>
              </tbody>
            </table>
          </div>
        <?php endif; ?>
      </section>

      <!-- Patient Diagnostics & Prescriptions Disclosures -->
      <section class="vet-panel" data-vet-stagger>
        <details class="vet-disclosure" <?= $diagnostics !== [] ? 'open' : '' ?>>
          <summary class="vet-disclosure-summary">
            <span>Diagnostic History <span class="vet-count-pill tabular"><?= count($diagnostics) ?></span></span>
          </summary>
          <div class="vet-disclosure-body">
            <?php if ($diagnostics === []): ?>
              <p class="vet-muted">No diagnostic tests ordered for this patient yet.</p>
            <?php else: ?>
              <div class="vet-compact-list">
                <?php foreach ($diagnostics as $dg): ?>
                  <a href="/vet/clinical/consultations/<?= (int)$dg['medical_record_id'] ?>" class="vet-compact-item">
                    <div>
                      <span class="vet-compact-title">
                        <?= e($dg['test_name']) ?>
                        <?php if (!empty($dg['is_abnormal'])): ?>
                          <span class="vet-flag-abnormal">Abnormal</span>
                        <?php endif; ?>
                      </span>
                      <span class="vet-compact-sub"><?= e($dg['record_number']) ?> · <?= e(date('M j, Y', strtotime((string)$dg['ordered_at']))) ?><?= !empty($dg['result_summary']) ? ' · ' . e(mb_strimwidth((string)$dg['result_summary'], 0, 90, '…')) : '' ?></span>
                    </div>
                    <span class="vet-status vet-status-diag-<?= strtolower((string)$dg['status']) ?>">
                      <?= e(VeterinarianClinicalService::statusLabel((string)$dg['status'])) ?>
                    </span>
                  </a>
                <?php endforeach; ?>
              </div>
            <?php endif; ?>
          </div>
        </details>

        <details class="vet-disclosure" <?= $prescriptions !== [] ? 'open' : '' ?>>
          <summary class="vet-disclosure-summary">
            <span>Prescription History <span class="vet-count-pill tabular"><?= count($prescriptions) ?></span></span>
          </summary>
          <div class="vet-disclosure-body">
            <?php if ($prescriptions === []): ?>
              <p class="vet-muted">No prescriptions issued for this patient yet.</p>
            <?php else: ?>
              <div class="vet-compact-list">
                <?php foreach ($prescriptions as $rx): ?>
                  <a href="/vet/clinical/consultations/<?= (int)$rx['medical_record_id'] ?>" class="vet-compact-item">
                    <div>
                      <span class="vet-compact-title">
                        <span class="vet-code tabular"><?= e($rx['prescription_number']) ?></span>
                        <?= e($rx['medication_name']) ?><?= !empty($rx['strength']) ? ' ' . e($rx['strength']) : '' ?>
                      </span>
                      <span class="vet-compact-sub"><?= e($rx['dosage']) ?> · <?= e($rx['frequency']) ?> · <?= e($rx['duration']) ?></span>
                    </div>
                    <span class="vet-status vet-status-rx-<?= strtolower((string)$rx['rx_status']) ?>">
                      <?= e(VeterinarianClinicalService::statusLabel((string)$rx['rx_status'])) ?>
                    </span>
                  </a>
                <?php endforeach; ?>
              </div>
            <?php endif; ?>
          </div>
        </details>
      </section>
    </div>
    <?php endif; ?>

    <!-- Right Column: Owner Info, Patient Notes, Latest Vitals -->
    <div class="vet-col-secondary">
      <section class="vet-panel" data-vet-stagger>
        <div class="vet-panel-head">
          <h2>Owner &amp; Patient Details</h2>
        </div>
        <dl class="vet-kv-list">
          <div>
            <dt>Owner</dt>
            <dd><?= e($pet['owner_name']) ?></dd>
          </div>
          <div>
            <dt>Phone</dt>
            <dd class="tabular"><?= e($pet['owner_phone'] ?: 'Not on file') ?></dd>
          </div>
          <div>
            <dt>Email</dt>
            <dd><?= e($pet['owner_email'] ?: 'Not on file') ?></dd>
          </div>
          <div>
            <dt>Coat / Markings</dt>
            <dd><?= e($pet['color_markings'] ?: 'Not recorded') ?></dd>
          </div>
          <div>
            <dt>Date of Birth</dt>
            <dd class="tabular"><?= !empty($pet['date_of_birth']) ? e(date('M j, Y', strtotime((string)$pet['date_of_birth']))) : 'Not recorded' ?></dd>
          </div>
        </dl>
        <?php if (!empty($pet['notes'])): ?>
          <div class="vet-note-box">
            <span class="vet-note-label">Owner / Care Notes &amp; Allergies</span>
            <p><?= nl2br(e($pet['notes'])) ?></p>
          </div>
        <?php endif; ?>
      </section>

      <?php if (!$isAssistant): ?>
      <section class="vet-panel" data-vet-stagger>
        <div class="vet-panel-head">
          <h2>Latest Recorded Vitals</h2>
        </div>
        <?php if (!$latestVitals): ?>
          <p class="vet-muted">No physical measurements recorded in a clinical chart yet.</p>
        <?php else: ?>
          <div class="vet-vitals-mini">
            <div>
              <span class="vet-vital-k">Weight</span>
              <span class="vet-vital-v tabular"><?= $latestVitals['weight_kg'] !== null ? e(number_format((float)$latestVitals['weight_kg'], 2)) . ' kg' : '—' ?></span>
            </div>
            <div>
              <span class="vet-vital-k">Temp</span>
              <span class="vet-vital-v tabular"><?= $latestVitals['temperature_c'] !== null ? e(number_format((float)$latestVitals['temperature_c'], 1)) . ' °C' : '—' ?></span>
            </div>
            <div>
              <span class="vet-vital-k">Heart Rate</span>
              <span class="vet-vital-v tabular"><?= $latestVitals['heart_rate_bpm'] !== null ? (int)$latestVitals['heart_rate_bpm'] . ' bpm' : '—' ?></span>
            </div>
            <div>
              <span class="vet-vital-k">Hydration</span>
              <span class="vet-vital-v"><?= e($latestVitals['hydration_status'] ?: '—') ?></span>
            </div>
          </div>
          <p class="vet-vital-stamp">Recorded <?= e(date('M j, Y', strtotime((string)$latestVitals['consultation_date']))) ?> (<?= e($latestVitals['record_number']) ?>)</p>
        <?php endif; ?>
      </section>
      <?php endif; ?>
    </div>
  </div>
</section>
