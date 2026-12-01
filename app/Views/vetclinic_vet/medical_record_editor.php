<?php
/** @var array $vet */
/** @var array $detail */
/** @var array $errors */
/** @var array $old */
/** @var bool $openRevision */
use App\Core\CSRF;
use App\Services\VeterinarianClinicalService;

$r = $detail['record'];
$diagnostics = $detail['diagnostics'];
$treatments = $detail['treatments'];
$prescriptions = $detail['prescriptions'];
$revisions = $detail['revisions'];
$rid = (int)$r['medical_record_id'];
$status = (string)$r['record_status'];
$isFinalized = in_array($status, ['FINALIZED', 'REVISED'], true);
$isEditable = !$isFinalized;

$fval = static function (string $key) use ($r, $old): string {
    if (array_key_exists($key, $old) && is_string($old[$key])) {
        return $old[$key];
    }
    return $r[$key] !== null ? (string)$r[$key] : '';
};

$pendingDiagCount = 0;
foreach ($diagnostics as $dg) {
    if (in_array((string)$dg['status'], ['PENDING', 'IN_PROGRESS'], true)) {
        $pendingDiagCount++;
    }
}
?>
<section class="vet-shell vet-chart-shell" data-vet-workspace data-record-id="<?= $rid ?>">
  <div class="vet-breadcrumb" data-vet-stagger>
    <a href="/vetclinic/vet/medical-records">&larr; Back to Medical Records</a>
    <span aria-hidden="true">/</span>
    <a href="/vetclinic/vet/patients/<?= (int)$r['pet_id'] ?>"><?= e($r['pet_name']) ?></a>
  </div>

  <!-- Sticky Chart Header -->
  <header class="vet-chart-header" data-vet-stagger>
    <div class="vet-chart-header-main">
      <div class="vet-title-with-status">
        <span class="vet-code vet-code-lg tabular"><?= e($r['record_number']) ?></span>
        <h1><?= e($r['pet_name']) ?></h1>
        <span class="vet-status vet-status-<?= strtolower($status) ?>">
          <?= e(VeterinarianClinicalService::statusLabel($status)) ?>
        </span>
      </div>
      <p class="vet-subtitle">
        <?= e($r['species']) ?><?= !empty($r['breed']) ? ' · ' . e($r['breed']) : '' ?>
        · <?= e(ucfirst((string)($r['sex'] ?? 'unknown'))) ?> · <?= e($r['pet_age']) ?>
        · Owner: <strong><?= e($r['owner_name']) ?></strong>
        · Consulted <?= e(date('M j, Y', strtotime((string)$r['consultation_date']))) ?>
      </p>
      <p class="vet-chart-signline">
        Attending: <?= e($r['attending_name'] ?: $vet['vet_name']) ?>
        <?php if (!empty($r['finalized_at'])): ?>
          · Finalized <?= e(date('M j, Y g:i A', strtotime((string)$r['finalized_at']))) ?> by <?= e($r['finalized_by_name'] ?: 'Veterinarian') ?>
        <?php endif; ?>
        <?php if ((int)$r['revision_count'] > 0 && !empty($r['last_revised_at'])): ?>
          · Revised <?= (int)$r['revision_count'] ?>× (latest <?= e(date('M j, Y g:i A', strtotime((string)$r['last_revised_at']))) ?> by <?= e($r['revised_by_name'] ?: 'Veterinarian') ?>)
        <?php endif; ?>
      </p>
    </div>

    <div class="vet-page-actions">
      <a href="/vetclinic/vet/patients/<?= (int)$r['pet_id'] ?>" class="vet-btn vet-btn-ghost vet-btn-sm">Patient Profile</a>
      <?php if (!empty($r['appointment_id'])): ?>
        <a href="/vetclinic/vet/appointments/<?= (int)$r['appointment_id'] ?>" class="vet-btn vet-btn-ghost vet-btn-sm">Appt #<?= (int)$r['appointment_id'] ?></a>
      <?php endif; ?>
      <?php if ($isFinalized): ?>
        <button type="button" class="vet-btn vet-btn-brown" data-toggle-revision-mode aria-expanded="<?= $openRevision ? 'true' : 'false' ?>">
          Revise Finalized Record
        </button>
      <?php endif; ?>
    </div>
  </header>

  <?php if (!empty($r['pet_notes'])): ?>
    <div class="vet-clinical-banner" data-vet-stagger>
      <strong>Patient Care &amp; Allergy Notes:</strong> <?= e($r['pet_notes']) ?>
    </div>
  <?php endif; ?>

  <?php if ($isFinalized): ?>
    <div class="vet-lock-banner" data-vet-stagger>
      <div>
        <strong>Finalized Clinical Record<?= $status === 'REVISED' ? ' (Revised #' . (int)$r['revision_count'] . ')' : '' ?>.</strong>
        Direct overwrites are locked to protect clinical integrity. Original finalized entries and all revision diffs are permanently preserved in Revision History below.
      </div>
    </div>
  <?php endif; ?>

  <!-- Primary Clinical Form (Save / Awaiting Results / Finalize when Active; or Authorized Revision when Finalized) -->
  <form
    method="post"
    action="<?= $isEditable ? "/vetclinic/vet/medical-records/$rid/save" : "/vetclinic/vet/medical-records/$rid/revise" ?>"
    class="vet-chart-form"
    id="vet-clinical-chart-form"
    data-vet-form
    data-is-finalized="<?= $isFinalized ? '1' : '0' ?>"
    novalidate
  >
    <?= CSRF::field() ?>

    <?php if ($isFinalized): ?>
      <section class="vet-panel vet-revision-panel" id="revision-panel" <?= $openRevision ? '' : 'hidden' ?> data-revision-panel>
        <div class="vet-panel-head">
          <div>
            <h2>Authorized Finalized-Record Revision</h2>
            <p class="vet-panel-sub">State why this clinical chart is being revised, edit only the fields that require correction or addendum, and submit. The original finalized record remains preserved as Revision #0.</p>
          </div>
          <button type="button" class="vet-modal-close" data-cancel-revision-mode aria-label="Cancel revision mode">&times;</button>
        </div>
        <div class="vet-field <?= !empty($errors['revision_reason']) ? 'has-error' : '' ?>">
          <label for="revision_reason">Clinical Reason for Revision <span class="vet-req" aria-hidden="true">*</span></label>
          <textarea id="revision_reason" name="revision_reason" rows="2" class="vet-textarea" placeholder="e.g., Added delayed histopathology addendum and updated long-term management plan..." <?= $openRevision ? 'required' : '' ?>><?= e($old['revision_reason'] ?? '') ?></textarea>
          <?php if (!empty($errors['revision_reason'])): ?>
            <p class="vet-field-error" role="alert"><?= e($errors['revision_reason']) ?></p>
          <?php endif; ?>
        </div>
      </section>
    <?php endif; ?>

    <!-- Physical Measurements -->
    <section class="vet-panel" data-vet-stagger>
      <div class="vet-panel-head">
        <div>
          <h2>Physical Measurements</h2>
          <p class="vet-panel-sub">Weight, temperature, pulse, respiration, hydration, CRT, and mucous membranes</p>
        </div>
      </div>

      <div class="vet-form-grid vet-form-grid-4">
        <div class="vet-field <?= !empty($errors['weight_kg']) ? 'has-error' : '' ?>">
          <label for="weight_kg">Weight (kg)</label>
          <input type="number" id="weight_kg" name="weight_kg" step="0.01" min="0.05" max="250" class="vet-input tabular" value="<?= e($fval('weight_kg')) ?>" <?= ($isFinalized && !$openRevision) ? 'disabled' : '' ?> data-clinical-input>
          <?php if (!empty($errors['weight_kg'])): ?><p class="vet-field-error"><?= e($errors['weight_kg']) ?></p><?php endif; ?>
        </div>
        <div class="vet-field <?= !empty($errors['temperature_c']) ? 'has-error' : '' ?>">
          <label for="temperature_c">Temperature (°C)</label>
          <input type="number" id="temperature_c" name="temperature_c" step="0.1" min="32" max="44" class="vet-input tabular" value="<?= e($fval('temperature_c')) ?>" <?= ($isFinalized && !$openRevision) ? 'disabled' : '' ?> data-clinical-input>
          <?php if (!empty($errors['temperature_c'])): ?><p class="vet-field-error"><?= e($errors['temperature_c']) ?></p><?php endif; ?>
        </div>
        <div class="vet-field <?= !empty($errors['heart_rate_bpm']) ? 'has-error' : '' ?>">
          <label for="heart_rate_bpm">Heart Rate / Pulse (bpm)</label>
          <input type="number" id="heart_rate_bpm" name="heart_rate_bpm" min="20" max="350" class="vet-input tabular" value="<?= e($fval('heart_rate_bpm')) ?>" <?= ($isFinalized && !$openRevision) ? 'disabled' : '' ?> data-clinical-input>
          <?php if (!empty($errors['heart_rate_bpm'])): ?><p class="vet-field-error"><?= e($errors['heart_rate_bpm']) ?></p><?php endif; ?>
        </div>
        <div class="vet-field <?= !empty($errors['respiratory_rate_rpm']) ? 'has-error' : '' ?>">
          <label for="respiratory_rate_rpm">Respiratory Rate (rpm)</label>
          <input type="number" id="respiratory_rate_rpm" name="respiratory_rate_rpm" min="4" max="180" class="vet-input tabular" value="<?= e($fval('respiratory_rate_rpm')) ?>" <?= ($isFinalized && !$openRevision) ? 'disabled' : '' ?> data-clinical-input>
          <?php if (!empty($errors['respiratory_rate_rpm'])): ?><p class="vet-field-error"><?= e($errors['respiratory_rate_rpm']) ?></p><?php endif; ?>
        </div>
      </div>

      <div class="vet-form-grid vet-form-grid-4">
        <div class="vet-field">
          <label for="hydration_status">Hydration</label>
          <select id="hydration_status" name="hydration_status" class="vet-select" <?= ($isFinalized && !$openRevision) ? 'disabled' : '' ?> data-clinical-input>
            <option value="">Not recorded</option>
            <?php foreach (VeterinarianClinicalService::HYDRATION_OPTIONS as $opt): ?>
              <option value="<?= e($opt) ?>" <?= $fval('hydration_status') === $opt ? 'selected' : '' ?>><?= e($opt) ?></option>
            <?php endforeach; ?>
          </select>
        </div>
        <div class="vet-field">
          <label for="crt_seconds">CRT</label>
          <select id="crt_seconds" name="crt_seconds" class="vet-select" <?= ($isFinalized && !$openRevision) ? 'disabled' : '' ?> data-clinical-input>
            <option value="">Not recorded</option>
            <?php foreach (VeterinarianClinicalService::CRT_OPTIONS as $opt): ?>
              <option value="<?= e($opt) ?>" <?= $fval('crt_seconds') === $opt ? 'selected' : '' ?>><?= e($opt) ?></option>
            <?php endforeach; ?>
          </select>
        </div>
        <div class="vet-field">
          <label for="mucous_membranes">Mucous Membranes</label>
          <select id="mucous_membranes" name="mucous_membranes" class="vet-select" <?= ($isFinalized && !$openRevision) ? 'disabled' : '' ?> data-clinical-input>
            <option value="">Not recorded</option>
            <?php foreach (VeterinarianClinicalService::MUCOUS_MEMBRANE_OPTIONS as $opt): ?>
              <option value="<?= e($opt) ?>" <?= $fval('mucous_membranes') === $opt ? 'selected' : '' ?>><?= e($opt) ?></option>
            <?php endforeach; ?>
          </select>
        </div>
        <div class="vet-field <?= !empty($errors['body_condition_score']) ? 'has-error' : '' ?>">
          <label for="body_condition_score">BCS (1–9)</label>
          <input type="number" id="body_condition_score" name="body_condition_score" min="1" max="9" class="vet-input tabular" value="<?= e($fval('body_condition_score')) ?>" placeholder="5" <?= ($isFinalized && !$openRevision) ? 'disabled' : '' ?> data-clinical-input>
          <?php if (!empty($errors['body_condition_score'])): ?><p class="vet-field-error"><?= e($errors['body_condition_score']) ?></p><?php endif; ?>
        </div>
      </div>

      <details class="vet-disclosure vet-disclosure-subtle" <?= $fval('physical_notes') !== '' ? 'open' : '' ?>>
        <summary class="vet-disclosure-summary">Additional Physical Exam Notes</summary>
        <div class="vet-disclosure-body">
          <textarea id="physical_notes" name="physical_notes" rows="2" class="vet-textarea" placeholder="Lymph nodes, skin turgor, dental grade, posture, gait..." <?= ($isFinalized && !$openRevision) ? 'disabled' : '' ?> data-clinical-input><?= e($fval('physical_notes')) ?></textarea>
        </div>
      </details>
    </section>

    <!-- SOAP Clinical Assessment -->
    <section class="vet-panel" data-vet-stagger>
      <div class="vet-panel-head">
        <div>
          <h2>SOAP Clinical Assessment</h2>
          <p class="vet-panel-sub">Structured clinical reasoning required for record finalization</p>
        </div>
      </div>

      <div class="vet-field">
        <label for="chief_complaint">Chief Complaint</label>
        <input type="text" id="chief_complaint" name="chief_complaint" class="vet-input" maxlength="255" value="<?= e($fval('chief_complaint')) ?>" <?= ($isFinalized && !$openRevision) ? 'disabled' : '' ?> data-clinical-input>
      </div>

      <div class="vet-soap-grid">
        <div class="vet-field <?= !empty($errors['soap_subjective']) ? 'has-error' : '' ?>">
          <label for="soap_subjective"><span class="vet-soap-letter">S</span> Subjective</label>
          <textarea id="soap_subjective" name="soap_subjective" rows="4" class="vet-textarea" <?= ($isFinalized && !$openRevision) ? 'disabled' : '' ?> data-clinical-input><?= e($fval('soap_subjective')) ?></textarea>
          <?php if (!empty($errors['soap_subjective'])): ?><p class="vet-field-error" role="alert"><?= e($errors['soap_subjective']) ?></p><?php endif; ?>
        </div>
        <div class="vet-field">
          <label for="soap_objective"><span class="vet-soap-letter">O</span> Objective</label>
          <textarea id="soap_objective" name="soap_objective" rows="4" class="vet-textarea" <?= ($isFinalized && !$openRevision) ? 'disabled' : '' ?> data-clinical-input><?= e($fval('soap_objective')) ?></textarea>
        </div>
        <div class="vet-field <?= !empty($errors['soap_assessment']) ? 'has-error' : '' ?>">
          <label for="soap_assessment"><span class="vet-soap-letter">A</span> Assessment</label>
          <textarea id="soap_assessment" name="soap_assessment" rows="4" class="vet-textarea" <?= ($isFinalized && !$openRevision) ? 'disabled' : '' ?> data-clinical-input><?= e($fval('soap_assessment')) ?></textarea>
          <?php if (!empty($errors['soap_assessment'])): ?><p class="vet-field-error" role="alert"><?= e($errors['soap_assessment']) ?></p><?php endif; ?>
        </div>
        <div class="vet-field <?= !empty($errors['soap_plan']) ? 'has-error' : '' ?>">
          <label for="soap_plan"><span class="vet-soap-letter">P</span> Plan</label>
          <textarea id="soap_plan" name="soap_plan" rows="4" class="vet-textarea" <?= ($isFinalized && !$openRevision) ? 'disabled' : '' ?> data-clinical-input><?= e($fval('soap_plan')) ?></textarea>
          <?php if (!empty($errors['soap_plan'])): ?><p class="vet-field-error" role="alert"><?= e($errors['soap_plan']) ?></p><?php endif; ?>
        </div>
      </div>

      <?php if ($isEditable): ?>
        <div class="vet-form-footer vet-chart-action-bar">
          <div class="vet-action-group">
            <button type="submit" name="record_status" value="IN_PROGRESS" class="vet-btn vet-btn-secondary" data-vet-submit>
              Save Draft
            </button>
            <button type="submit" name="record_status" value="AWAITING_TEST_RESULTS" class="vet-btn vet-btn-ghost" data-vet-submit>
              Mark Awaiting Results
            </button>
          </div>
          <div class="vet-action-group">
            <button
              type="submit"
              formaction="/vetclinic/vet/medical-records/<?= $rid ?>/finalize"
              class="vet-btn vet-btn-primary"
              data-vet-submit
              data-confirm-finalize="<?= $pendingDiagCount > 0 ? 'There are still ' . $pendingDiagCount . ' pending diagnostic test(s) on this chart. Finalize anyway?' : '' ?>"
            >
              Finalize &amp; Sign Record
            </button>
          </div>
        </div>
      <?php else: ?>
        <div class="vet-form-footer vet-revision-submit-bar" <?= $openRevision ? '' : 'hidden' ?> data-revision-submit-bar>
          <button type="button" class="vet-btn vet-btn-ghost" data-cancel-revision-mode>Cancel Revision</button>
          <button type="submit" class="vet-btn vet-btn-brown" data-vet-submit>Record Authorized Revision</button>
        </div>
      <?php endif; ?>
    </section>
  </form>

  <!-- Diagnostic Tests & Results Section -->
  <section class="vet-panel" id="diagnostics-section" data-vet-stagger>
    <div class="vet-panel-head">
      <div>
        <h2>Diagnostic Tests &amp; Results</h2>
        <p class="vet-panel-sub">Ordered panels, imaging, cytology, and veterinarian-reviewed findings</p>
      </div>
      <?php if ($isEditable): ?>
        <button type="button" class="vet-btn vet-btn-secondary vet-btn-sm" data-open-modal="modal-order-diagnostic">
          + Order Diagnostic
        </button>
      <?php endif; ?>
    </div>

    <?php if ($diagnostics === []): ?>
      <div class="vet-empty vet-empty-compact">
        <p class="vet-empty-title">No diagnostic tests ordered for this chart</p>
        <p class="vet-empty-body"><?= $isEditable ? 'Order blood panels, urinalysis, imaging, or other diagnostics directly onto this record.' : 'No diagnostics were associated with this finalized record.' ?></p>
      </div>
    <?php else: ?>
      <div class="vet-card-stack">
        <?php foreach ($diagnostics as $dg):
          $dStatus = (string)$dg['status'];
        ?>
          <article class="vet-subcard <?= !empty($dg['is_abnormal']) ? 'is-abnormal' : '' ?>">
            <div class="vet-subcard-head">
              <div>
                <div class="vet-row-top">
                  <strong><?= e($dg['test_name']) ?></strong>
                  <span class="vet-subtle-meta"><?= e(VeterinarianClinicalService::DIAGNOSTIC_CATEGORIES[$dg['test_category']] ?? $dg['test_category']) ?></span>
                  <span class="vet-status vet-status-diag-<?= strtolower($dStatus) ?>">
                    <?= e(VeterinarianClinicalService::statusLabel($dStatus)) ?>
                  </span>
                  <?php if (!empty($dg['is_abnormal'])): ?>
                    <span class="vet-flag-abnormal">Abnormal</span>
                  <?php endif; ?>
                </div>
                <p class="vet-row-meta">
                  Ordered <?= e(date('M j, Y g:i A', strtotime((string)$dg['ordered_at']))) ?>
                  <?= !empty($dg['ordered_by_name']) ? ' by ' . e($dg['ordered_by_name']) : '' ?>
                  <?php if (!empty($dg['reviewed_at'])): ?>
                    · Reviewed <?= e(date('M j, g:i A', strtotime((string)$dg['reviewed_at']))) ?> by <?= e($dg['reviewed_by_name'] ?: 'Veterinarian') ?>
                  <?php endif; ?>
                </p>
              </div>
              <button
                type="button"
                class="vet-btn vet-btn-secondary vet-btn-sm"
                data-open-diag-modal
                data-diag-id="<?= (int)$dg['diagnostic_test_id'] ?>"
                data-diag-name="<?= e($dg['test_name']) ?>"
                data-diag-status="<?= e($dStatus) ?>"
                data-diag-summary="<?= e((string)($dg['result_summary'] ?? '')) ?>"
                data-diag-ref="<?= e((string)($dg['reference_range'] ?? '')) ?>"
                data-diag-interp="<?= e((string)($dg['clinical_interpretation'] ?? '')) ?>"
                data-diag-abnormal="<?= !empty($dg['is_abnormal']) ? '1' : '0' ?>"
              >
                <?= $dStatus === 'COMPLETED' ? 'Review / Update' : 'Enter Result' ?>
              </button>
            </div>
            <?php if (!empty($dg['result_summary']) || !empty($dg['clinical_interpretation'])): ?>
              <div class="vet-subcard-body">
                <?php if (!empty($dg['result_summary'])): ?>
                  <p><strong>Result:</strong> <?= nl2br(e($dg['result_summary'])) ?></p>
                <?php endif; ?>
                <?php if (!empty($dg['reference_range'])): ?>
                  <p class="vet-row-meta"><strong>Reference Range:</strong> <?= e($dg['reference_range']) ?></p>
                <?php endif; ?>
                <?php if (!empty($dg['clinical_interpretation'])): ?>
                  <p class="vet-row-meta"><strong>Interpretation:</strong> <?= nl2br(e($dg['clinical_interpretation'])) ?></p>
                <?php endif; ?>
              </div>
            <?php endif; ?>
          </article>
        <?php endforeach; ?>
      </div>
    <?php endif; ?>
  </section>

  <!-- Clinical Treatments & Medication Administered (No Billing Linkage) -->
  <section class="vet-panel" id="treatments-section" data-vet-stagger>
    <div class="vet-panel-head">
      <div>
        <h2>Treatments &amp; In-Clinic Medication</h2>
        <p class="vet-panel-sub">Clinical documentation only — treatments recorded here do not create or alter billing invoices</p>
      </div>
      <?php if ($isEditable): ?>
        <button type="button" class="vet-btn vet-btn-secondary vet-btn-sm" data-open-modal="modal-add-treatment">
          + Record Treatment
        </button>
      <?php endif; ?>
    </div>

    <?php if ($treatments === []): ?>
      <div class="vet-empty vet-empty-compact">
        <p class="vet-empty-title">No treatments logged on this chart</p>
        <p class="vet-empty-body">Document vaccines, procedures, fluids, wound care, or in-clinic injections administered during the consultation.</p>
      </div>
    <?php else: ?>
      <div class="vet-table-wrap">
        <table class="vet-table">
          <thead>
            <tr>
              <th>Treatment / Medication</th>
              <th>Type</th>
              <th>Dosage / Route</th>
              <th>Status</th>
              <th>Recorded By</th>
            </tr>
          </thead>
          <tbody>
            <?php foreach ($treatments as $tr): ?>
              <tr>
                <td data-label="Treatment">
                  <div class="vet-cell-primary"><?= e($tr['treatment_name']) ?></div>
                  <?php if (!empty($tr['clinical_notes'])): ?>
                    <div class="vet-cell-sub"><?= e($tr['clinical_notes']) ?></div>
                  <?php endif; ?>
                </td>
                <td data-label="Type"><?= e(VeterinarianClinicalService::TREATMENT_TYPES[$tr['treatment_type']] ?? $tr['treatment_type']) ?></td>
                <td data-label="Dosage / Route">
                  <?= e(trim(($tr['dosage_or_details'] ?: '—') . (!empty($tr['route']) ? ' · ' . $tr['route'] : ''))) ?>
                </td>
                <td data-label="Status">
                  <span class="vet-status vet-status-rx-<?= strtolower((string)$tr['status']) ?>">
                    <?= e(VeterinarianClinicalService::statusLabel((string)$tr['status'])) ?>
                  </span>
                </td>
                <td data-label="By">
                  <?= e($tr['administered_by_name'] ?: 'Veterinarian') ?>
                </td>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    <?php endif; ?>
  </section>

  <!-- Veterinarian-Issued Prescriptions -->
  <section class="vet-panel" id="prescriptions-section" data-vet-stagger>
    <div class="vet-panel-head">
      <div>
        <h2>Veterinarian-Issued Prescriptions</h2>
        <p class="vet-panel-sub">Take-home medications, dosage regimens, and owner administration instructions</p>
      </div>
      <?php if ($isEditable): ?>
        <button type="button" class="vet-btn vet-btn-secondary vet-btn-sm" data-open-modal="modal-issue-rx">
          + Issue Prescription
        </button>
      <?php endif; ?>
    </div>

    <?php if ($prescriptions === []): ?>
      <div class="vet-empty vet-empty-compact">
        <p class="vet-empty-title">No prescriptions issued on this chart</p>
        <p class="vet-empty-body">Prescriptions issued here automatically appear in the clinic Prescriptions ledger and patient history.</p>
      </div>
    <?php else: ?>
      <div class="vet-card-stack">
        <?php foreach ($prescriptions as $rx):
          $rxSt = (string)$rx['rx_status'];
        ?>
          <article class="vet-subcard">
            <div class="vet-subcard-head">
              <div>
                <div class="vet-row-top">
                  <span class="vet-code tabular"><?= e($rx['prescription_number']) ?></span>
                  <strong><?= e($rx['medication_name']) ?><?= !empty($rx['strength']) ? ' ' . e($rx['strength']) : '' ?></strong>
                  <span class="vet-status vet-status-rx-<?= strtolower($rxSt) ?>">
                    <?= e(VeterinarianClinicalService::statusLabel($rxSt)) ?>
                  </span>
                </div>
                <p class="vet-row-meta">
                  <?= e($rx['dosage']) ?> · <?= e($rx['route']) ?> · <?= e($rx['frequency']) ?> · <?= e($rx['duration']) ?>
                  <?= !empty($rx['quantity']) ? ' · Qty: ' . e($rx['quantity']) : '' ?>
                  · Refills: <?= (int)$rx['refills_allowed'] ?>
                </p>
              </div>
              <?php if ($rxSt === 'ACTIVE'): ?>
                <button
                  type="button"
                  class="vet-btn vet-btn-ghost vet-btn-sm"
                  data-open-rx-status-modal
                  data-rx-id="<?= (int)$rx['prescription_id'] ?>"
                  data-rx-label="<?= e($rx['prescription_number'] . ' · ' . $rx['medication_name']) ?>"
                  data-return-to="/vetclinic/vet/medical-records/<?= $rid ?>#prescriptions-section"
                >
                  Update Status
                </button>
              <?php endif; ?>
            </div>
            <div class="vet-subcard-body">
              <p><strong>Instructions:</strong> <?= nl2br(e($rx['instructions'])) ?></p>
              <p class="vet-row-meta">
                Prescribed by <?= e($rx['prescriber_name'] ?: 'Veterinarian') ?> on <?= e(date('M j, Y g:i A', strtotime((string)$rx['issued_at']))) ?>
                <?php if (!empty($rx['status_reason'])): ?>
                  · Status note: <?= e($rx['status_reason']) ?>
                <?php endif; ?>
              </p>
            </div>
          </article>
        <?php endforeach; ?>
      </div>
    <?php endif; ?>
  </section>

  <!-- Immutable Revision & Audit History -->
  <section class="vet-panel" id="revision-history" data-vet-stagger>
    <details class="vet-disclosure" <?= $revisions !== [] ? 'open' : '' ?>>
      <summary class="vet-disclosure-summary">
        <span>Finalization &amp; Revision Audit History <span class="vet-count-pill tabular"><?= count($revisions) ?></span></span>
      </summary>
      <div class="vet-disclosure-body">
        <?php if ($revisions === []): ?>
          <p class="vet-muted">This chart is not finalized yet. Once finalized, an immutable snapshot (Revision #0) and every subsequent authorized revision will be recorded here permanently.</p>
        <?php else: ?>
          <ol class="vet-revision-timeline">
            <?php foreach ($revisions as $rev):
              $isOrig = (int)$rev['revision_number'] === 0;
              $snap = $rev['snapshot'] ?? [];
              $diffs = $rev['changed_fields'] ?? [];
            ?>
              <li class="vet-rev-entry <?= $isOrig ? 'is-original' : '' ?>">
                <div class="vet-rev-head">
                  <span class="vet-code tabular"><?= $isOrig ? 'Original Finalized (Rev #0)' : 'Revision #' . (int)$rev['revision_number'] ?></span>
                  <span class="vet-rev-meta"><?= e($rev['actor_name']) ?> · <?= e(date('M j, Y g:i A', strtotime((string)$rev['created_at']))) ?></span>
                </div>
                <p class="vet-rev-reason"><?= e($rev['revision_reason']) ?></p>

                <?php if ($diffs !== []): ?>
                  <div class="vet-diff-list">
                    <?php foreach ($diffs as $diff): ?>
                      <div class="vet-diff-row">
                        <span class="vet-diff-field"><?= e($diff['label'] ?? 'Field') ?></span>
                        <span class="vet-diff-before"><?= e($diff['before'] ?? '(empty)') ?></span>
                        <span class="vet-diff-arrow" aria-hidden="true">&rarr;</span>
                        <span class="vet-diff-after"><?= e($diff['after'] ?? '(empty)') ?></span>
                      </div>
                    <?php endforeach; ?>
                  </div>
                <?php endif; ?>

                <details class="vet-disclosure vet-disclosure-nested">
                  <summary class="vet-disclosure-summary">Inspect preserved clinical snapshot</summary>
                  <div class="vet-disclosure-body vet-snapshot-box">
                    <?php $sSoap = $snap['soap'] ?? []; $sPhys = $snap['physical_measurements'] ?? []; ?>
                    <p><strong>Vitals:</strong>
                      Weight <?= e((string)($sPhys['weight_kg'] ?? '—')) ?> kg ·
                      Temp <?= e((string)($sPhys['temperature_c'] ?? '—')) ?> °C ·
                      HR <?= e((string)($sPhys['heart_rate_bpm'] ?? '—')) ?> bpm ·
                      RR <?= e((string)($sPhys['respiratory_rate_rpm'] ?? '—')) ?> rpm ·
                      Hydration: <?= e((string)($sPhys['hydration_status'] ?? '—')) ?>
                    </p>
                    <p><strong>Chief Complaint:</strong> <?= e((string)($sSoap['chief_complaint'] ?? '—')) ?></p>
                    <p><strong>S:</strong> <?= e((string)($sSoap['subjective'] ?? '—')) ?></p>
                    <p><strong>O:</strong> <?= e((string)($sSoap['objective'] ?? '—')) ?></p>
                    <p><strong>A:</strong> <?= e((string)($sSoap['assessment'] ?? '—')) ?></p>
                    <p><strong>P:</strong> <?= e((string)($sSoap['plan'] ?? '—')) ?></p>
                  </div>
                </details>
              </li>
            <?php endforeach; ?>
          </ol>
        <?php endif; ?>
      </div>
    </details>
  </section>

  <!-- Modal: Order Diagnostic Test -->
  <?php if ($isEditable): ?>
  <div class="vet-modal-backdrop" id="modal-order-diagnostic" hidden role="dialog" aria-modal="true" aria-labelledby="modal-order-diag-title">
    <div class="vet-modal">
      <div class="vet-modal-head">
        <h3 id="modal-order-diag-title">Order Diagnostic Test</h3>
        <button type="button" class="vet-modal-close" data-close-modal aria-label="Close modal">&times;</button>
      </div>
      <form method="post" action="/vetclinic/vet/medical-records/<?= $rid ?>/diagnostics" class="vet-modal-form" data-vet-form>
        <?= CSRF::field() ?>
        <div class="vet-field">
          <label for="ord_test_name">Test Name <span class="vet-req" aria-hidden="true">*</span></label>
          <input type="text" id="ord_test_name" name="test_name" class="vet-input" required maxlength="200" placeholder="e.g., Complete Blood Count (CBC), Thoracic Radiograph">
        </div>
        <div class="vet-form-grid vet-form-grid-2">
          <div class="vet-field">
            <label for="ord_test_category">Category</label>
            <select id="ord_test_category" name="test_category" class="vet-select">
              <?php foreach (VeterinarianClinicalService::DIAGNOSTIC_CATEGORIES as $k => $lbl): ?>
                <option value="<?= e($k) ?>"><?= e($lbl) ?></option>
              <?php endforeach; ?>
            </select>
          </div>
          <div class="vet-field">
            <label for="ord_ref_range">Reference Range (optional)</label>
            <input type="text" id="ord_ref_range" name="reference_range" class="vet-input" maxlength="255" placeholder="e.g., WBC 6.0–17.0 K/µL">
          </div>
        </div>
        <label class="vet-check-inline">
          <input type="checkbox" name="mark_awaiting" value="1" checked>
          <span>Set chart status to Awaiting Test Results</span>
        </label>
        <div class="vet-modal-actions">
          <button type="button" class="vet-btn vet-btn-ghost" data-close-modal>Cancel</button>
          <button type="submit" class="vet-btn vet-btn-primary" data-vet-submit>Order Test</button>
        </div>
      </form>
    </div>
  </div>

  <!-- Modal: Add Clinical Treatment -->
  <div class="vet-modal-backdrop" id="modal-add-treatment" hidden role="dialog" aria-modal="true" aria-labelledby="modal-add-tr-title">
    <div class="vet-modal">
      <div class="vet-modal-head">
        <h3 id="modal-add-tr-title">Record Clinical Treatment</h3>
        <button type="button" class="vet-modal-close" data-close-modal aria-label="Close modal">&times;</button>
      </div>
      <form method="post" action="/vetclinic/vet/medical-records/<?= $rid ?>/treatments" class="vet-modal-form" data-vet-form>
        <?= CSRF::field() ?>
        <div class="vet-field">
          <label for="tr_name">Treatment / Medication Name <span class="vet-req" aria-hidden="true">*</span></label>
          <input type="text" id="tr_name" name="treatment_name" class="vet-input" required maxlength="200" placeholder="e.g., Rabies 1-Year Vaccine, Lactated Ringer's Subcutaneous Fluids">
        </div>
        <div class="vet-form-grid vet-form-grid-2">
          <div class="vet-field">
            <label for="tr_type">Category</label>
            <select id="tr_type" name="treatment_type" class="vet-select">
              <?php foreach (VeterinarianClinicalService::TREATMENT_TYPES as $k => $lbl): ?>
                <option value="<?= e($k) ?>"><?= e($lbl) ?></option>
              <?php endforeach; ?>
            </select>
          </div>
          <div class="vet-field">
            <label for="tr_status">Status</label>
            <select id="tr_status" name="status" class="vet-select">
              <?php foreach (VeterinarianClinicalService::TREATMENT_STATUSES as $stOpt): ?>
                <option value="<?= e($stOpt) ?>" <?= $stOpt === 'ADMINISTERED' ? 'selected' : '' ?>><?= e(VeterinarianClinicalService::statusLabel($stOpt)) ?></option>
              <?php endforeach; ?>
            </select>
          </div>
        </div>
        <div class="vet-form-grid vet-form-grid-2">
          <div class="vet-field">
            <label for="tr_dosage">Dosage / Volume</label>
            <input type="text" id="tr_dosage" name="dosage_or_details" class="vet-input" maxlength="255" placeholder="e.g., 1.0 mL, 150 mL bolus">
          </div>
          <div class="vet-field">
            <label for="tr_route">Route</label>
            <input type="text" id="tr_route" name="route" class="vet-input" maxlength="80" placeholder="e.g., SC, IM, IV, Topical">
          </div>
        </div>
        <div class="vet-field">
          <label for="tr_notes">Clinical Notes</label>
          <textarea id="tr_notes" name="clinical_notes" rows="2" class="vet-textarea" placeholder="Site, lot number, patient tolerance..."></textarea>
        </div>
        <p class="vet-policy-note">Recorded strictly as clinical documentation; does not generate billing items.</p>
        <div class="vet-modal-actions">
          <button type="button" class="vet-btn vet-btn-ghost" data-close-modal>Cancel</button>
          <button type="submit" class="vet-btn vet-btn-primary" data-vet-submit>Save Treatment</button>
        </div>
      </form>
    </div>
  </div>

  <!-- Modal: Issue Prescription -->
  <div class="vet-modal-backdrop" id="modal-issue-rx" hidden role="dialog" aria-modal="true" aria-labelledby="modal-issue-rx-title">
    <div class="vet-modal vet-modal-lg">
      <div class="vet-modal-head">
        <h3 id="modal-issue-rx-title">Issue Prescription</h3>
        <button type="button" class="vet-modal-close" data-close-modal aria-label="Close modal">&times;</button>
      </div>
      <form method="post" action="/vetclinic/vet/medical-records/<?= $rid ?>/prescriptions" class="vet-modal-form" data-vet-form>
        <?= CSRF::field() ?>
        <div class="vet-form-grid vet-form-grid-2">
          <div class="vet-field">
            <label for="rx_med">Medication Name <span class="vet-req" aria-hidden="true">*</span></label>
            <input type="text" id="rx_med" name="medication_name" class="vet-input" required maxlength="200" placeholder="e.g., Amoxicillin-Clavulanate">
          </div>
          <div class="vet-field">
            <label for="rx_strength">Strength</label>
            <input type="text" id="rx_strength" name="strength" class="vet-input" maxlength="80" placeholder="e.g., 250 mg tablet">
          </div>
        </div>
        <div class="vet-form-grid vet-form-grid-3">
          <div class="vet-field">
            <label for="rx_dosage">Dosage <span class="vet-req" aria-hidden="true">*</span></label>
            <input type="text" id="rx_dosage" name="dosage" class="vet-input" required maxlength="120" placeholder="e.g., 1 tablet">
          </div>
          <div class="vet-field">
            <label for="rx_route">Route</label>
            <select id="rx_route" name="route" class="vet-select">
              <?php foreach (VeterinarianClinicalService::RX_ROUTES as $rt): ?>
                <option value="<?= e($rt) ?>"><?= e($rt) ?></option>
              <?php endforeach; ?>
            </select>
          </div>
          <div class="vet-field">
            <label for="rx_freq">Frequency <span class="vet-req" aria-hidden="true">*</span></label>
            <input type="text" id="rx_freq" name="frequency" class="vet-input" required maxlength="120" placeholder="e.g., Every 12 hours (BID)">
          </div>
        </div>
        <div class="vet-form-grid vet-form-grid-3">
          <div class="vet-field">
            <label for="rx_dur">Duration <span class="vet-req" aria-hidden="true">*</span></label>
            <input type="text" id="rx_dur" name="duration" class="vet-input" required maxlength="120" placeholder="e.g., 7 days">
          </div>
          <div class="vet-field">
            <label for="rx_qty">Quantity</label>
            <input type="text" id="rx_qty" name="quantity" class="vet-input" maxlength="80" placeholder="e.g., 14 tablets">
          </div>
          <div class="vet-field">
            <label for="rx_refills">Refills Allowed</label>
            <input type="number" id="rx_refills" name="refills_allowed" min="0" max="12" value="0" class="vet-input tabular">
          </div>
        </div>
        <div class="vet-field">
          <label for="rx_instr">Administration Instructions <span class="vet-req" aria-hidden="true">*</span></label>
          <textarea id="rx_instr" name="instructions" rows="3" class="vet-textarea" required placeholder="Give with food. Complete entire course even if symptoms improve..."></textarea>
        </div>
        <div class="vet-modal-actions">
          <button type="button" class="vet-btn vet-btn-ghost" data-close-modal>Cancel</button>
          <button type="submit" class="vet-btn vet-btn-primary" data-vet-submit>Issue Prescription</button>
        </div>
      </form>
    </div>
  </div>
  <?php endif; ?>

  <!-- Modal: Enter / Review Diagnostic Result -->
  <div class="vet-modal-backdrop" id="modal-diag-result" hidden role="dialog" aria-modal="true" aria-labelledby="modal-diag-result-title">
    <div class="vet-modal vet-modal-lg">
      <div class="vet-modal-head">
        <h3 id="modal-diag-result-title" data-diag-modal-title>Enter Diagnostic Result</h3>
        <button type="button" class="vet-modal-close" data-close-modal aria-label="Close modal">&times;</button>
      </div>
      <form method="post" action="/vetclinic/vet/diagnostics/0/result" class="vet-modal-form" data-diag-result-form data-vet-form>
        <?= CSRF::field() ?>
        <input type="hidden" name="return_to" value="/vetclinic/vet/medical-records/<?= $rid ?>#diagnostics-section">
        <div class="vet-form-grid vet-form-grid-2">
          <div class="vet-field">
            <label for="dr_status">Result Status</label>
            <select id="dr_status" name="status" class="vet-select" data-diag-field="status">
              <?php foreach (VeterinarianClinicalService::DIAGNOSTIC_STATUSES as $dst): ?>
                <option value="<?= e($dst) ?>"><?= e(VeterinarianClinicalService::statusLabel($dst)) ?></option>
              <?php endforeach; ?>
            </select>
          </div>
          <div class="vet-field">
            <label for="dr_ref">Reference Range</label>
            <input type="text" id="dr_ref" name="reference_range" class="vet-input" maxlength="255" data-diag-field="reference_range">
          </div>
        </div>
        <div class="vet-field">
          <label for="dr_summary">Result Summary / Findings <span class="vet-req" aria-hidden="true">*</span></label>
          <textarea id="dr_summary" name="result_summary" rows="3" class="vet-textarea" placeholder="Enter quantitative measurements or imaging findings..." data-diag-field="result_summary"></textarea>
        </div>
        <div class="vet-field">
          <label for="dr_interp">Clinical Interpretation</label>
          <textarea id="dr_interp" name="clinical_interpretation" rows="2" class="vet-textarea" placeholder="Clinical significance and recommended next steps..." data-diag-field="clinical_interpretation"></textarea>
        </div>
        <div class="vet-check-row">
          <label class="vet-check-inline">
            <input type="checkbox" name="is_abnormal" value="1" data-diag-field="is_abnormal">
            <span>Flag as clinically abnormal</span>
          </label>
          <label class="vet-check-inline">
            <input type="checkbox" name="mark_reviewed" value="1" checked>
            <span>Mark veterinarian-reviewed</span>
          </label>
        </div>
        <div class="vet-modal-actions">
          <button type="button" class="vet-btn vet-btn-ghost" data-close-modal>Cancel</button>
          <button type="submit" class="vet-btn vet-btn-primary" data-vet-submit>Save Result</button>
        </div>
      </form>
    </div>
  </div>

  <!-- Modal: Update Prescription Status -->
  <div class="vet-modal-backdrop" id="modal-rx-status" hidden role="dialog" aria-modal="true" aria-labelledby="modal-rx-status-title">
    <div class="vet-modal">
      <div class="vet-modal-head">
        <h3 id="modal-rx-status-title">Update Prescription Status</h3>
        <button type="button" class="vet-modal-close" data-close-modal aria-label="Close modal">&times;</button>
      </div>
      <form method="post" action="/vetclinic/vet/prescriptions/0/status" class="vet-modal-form" data-rx-status-form data-vet-form>
        <?= CSRF::field() ?>
        <input type="hidden" name="return_to" value="/vetclinic/vet/medical-records/<?= $rid ?>#prescriptions-section" data-rx-return>
        <p class="vet-modal-sub" data-rx-modal-label></p>
        <div class="vet-field">
          <label for="rx_new_status">New Status</label>
          <select id="rx_new_status" name="rx_status" class="vet-select">
            <option value="COMPLETED">Completed (Course finished)</option>
            <option value="DISCONTINUED">Discontinued (Stopped early)</option>
          </select>
        </div>
        <div class="vet-field">
          <label for="rx_status_reason">Clinical Reason (required when discontinuing)</label>
          <textarea id="rx_status_reason" name="status_reason" rows="2" class="vet-textarea" placeholder="e.g., Course completed as directed, or adverse GI reaction noted..."></textarea>
        </div>
        <div class="vet-modal-actions">
          <button type="button" class="vet-btn vet-btn-ghost" data-close-modal>Cancel</button>
          <button type="submit" class="vet-btn vet-btn-primary" data-vet-submit>Confirm Update</button>
        </div>
      </form>
    </div>
  </div>
</section>
