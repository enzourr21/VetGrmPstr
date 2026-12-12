<?php
/** @var array $staff */
/** @var array $detail */
/** @var array|null $activeEncounter */
/** @var array $hydrationOptions */
/** @var array $crtOptions */
/** @var array $mmOptions */
/** @var array $treatmentTypes */
/** @var array $diagnosticCategories */
/** @var array $rxRoutes */

use App\Core\CSRF;
use App\Services\VetClinicalSettingsService;
use App\Services\VetClinicalWorkflowService;

require __DIR__ . '/_nav.php';

$rec = $detail['record'];
$settings = $detail['settings'];
$tz = (string)($settings['timezone'] ?? 'Asia/Manila');
$recordId = (int)$rec['medical_record_id'];
$status = (string)$rec['record_status'];
$isOpen = in_array($status, VetClinicalWorkflowService::OPEN_RECORD_STATUSES, true);
$isSigned = in_array($status, VetClinicalWorkflowService::SIGNED_RECORD_STATUSES, true);
$isClosedIncomplete = ($status === 'CLOSED_INCOMPLETE');
$isLegacy034 = !empty($detail['is_legacy_034']);

$encounters = $detail['encounters'];
$assessmentTabs = $detail['assessment_tabs'];
$addenda = $detail['addenda'];
$treatments = $detail['treatments'];
$diagnostics = $detail['diagnostics'];
$prescriptions = $detail['prescriptions'];

$isVet = !empty($staff['is_vet']);
$isNurse = !empty($staff['is_nurse']);
$isRecep = !empty($staff['is_recep']);
$canWriteIntake = $isOpen && ($isNurse || $isVet);
$canWriteExam = $isOpen && $isVet;
$canWriteTreatment = $isOpen && ($isNurse || $isVet);
$canUploadReport = !$isClosedIncomplete && ($isNurse || $isVet);
$canAddEncounter = $isOpen && ($isRecep || $isNurse || $isVet);
$canUpdateCollection = ($isRecep || $isNurse || $isVet);

$activeEncLocked = $activeEncounter !== null && ((int)$activeEncounter['is_locked'] === 1 || !$isOpen);
$activeEncId = $activeEncounter !== null ? (int)$activeEncounter['encounter_id'] : 0;

$statusBadgeClass = match ($status) {
    'FINALIZED', 'REVISED' => 'vc-badge-ok',
    'AWAITING_TEST_RESULTS' => 'vc-badge-warn',
    'CLOSED_INCOMPLETE' => 'vc-badge-danger',
    default => 'vc-badge-info',
};
$statusBadgeLabel = $status;
if ($isSigned && !empty($rec['has_post_finalization_addendum'])) {
    $statusBadgeLabel = 'FINALIZED · Addendum Added';
}

// Group external referral tests by referral_reference_code for Digital Referral Slip preview
$referralGroups = [];
foreach ($diagnostics as $d) {
    if ((string)($d['testing_location'] ?? 'IN_HOUSE') === 'EXTERNAL_REFERRAL') {
        $code = trim((string)($d['referral_reference_code'] ?? 'UNGROUPED'));
        $referralGroups[$code][] = $d;
    }
}
?>
<section class="vc-shell" data-vc-consultation="<?= $recordId ?>">
  <!-- Consultation Header -->
  <header class="vc-card vc-head">
    <div>
      <div style="display:flex;align-items:center;gap:0.6rem;flex-wrap:wrap;">
        <h1 style="margin:0;"><?= e($rec['record_number']) ?></h1>
        <span class="vc-badge <?= $statusBadgeClass ?>"><?= e($statusBadgeLabel) ?></span>
        <span class="vc-badge"><?= e($rec['assessment_stage']) ?></span>
      </div>
      <p class="vc-muted" style="margin:0.35rem 0 0;">
        Patient: <strong><?= e($rec['pet_name']) ?></strong> (<?= e($rec['species']) ?><?= !empty($rec['breed']) ? ' · ' . e($rec['breed']) : '' ?>)
        · Owner: <strong><?= e($rec['owner_name']) ?></strong> (Customer #<?= (int)$rec['customer_id'] ?>)
      </p>
      <p class="vc-muted" style="margin:0.2rem 0 0;">
        Consultation Date: <strong><?= e($rec['header_display_formatted']) ?></strong> (<?= e($tz) ?>)
        <?php if (!empty($rec['attending_name'])): ?>
          · Attending: <strong><?= e($rec['attending_name']) ?></strong>
        <?php endif; ?>
      </p>
    </div>
  </header>

  <?php if ($isLegacy034): ?>
    <div class="vc-notice vc-notice-warn">
      <strong>Legacy Pre-048 Consultation Record (Read-Only Legacy Vitals/SOAP):</strong>
      This consultation predates visit-tab encounters. Preserved legacy vitals and SOAP notes are displayed read-only below without mirroring into new encounter rows.
    </div>
  <?php endif; ?>

  <?php if ($isClosedIncomplete): ?>
    <div class="vc-notice vc-notice-warn">
      <strong>Closed — Incomplete:</strong>
      <?= e($rec['closed_incomplete_reason'] ?? 'No reason recorded.') ?>
      <?php if (!empty($rec['closed_incomplete_at'])): ?>
        (Closed <?= e(VetClinicalSettingsService::formatForClinic((string)$rec['closed_incomplete_at'], $tz)) ?> by <?= e($rec['closed_incomplete_by_name'] ?? 'Veterinarian') ?>)
      <?php endif; ?>
    </div>
  <?php endif; ?>

  <!-- Chrome-Style Date Tabs (Sections 01, 02, 03) -->
  <?php if (!$isLegacy034): ?>
    <div class="vc-tabs-bar" role="tablist" aria-label="Consultation visit date tabs">
      <?php if (count($encounters) === 1): ?>
        <span class="vc-tab is-active" role="tab" aria-selected="true">
          <?= e($encounters[0]['tab_label']) ?>
          <?php if ((int)$encounters[0]['is_locked'] === 1): ?><span class="vc-muted">🔒</span><?php endif; ?>
        </span>
      <?php else: ?>
        <?php foreach ($encounters as $enc):
          $eId = (int)$enc['encounter_id'];
          $isCurrent = ($eId === $activeEncId);
        ?>
          <a
            href="/vet/clinical/consultations/<?= $recordId ?>?encounter_id=<?= $eId ?>"
            class="vc-tab <?= $isCurrent ? 'is-active' : '' ?>"
            role="tab"
            aria-selected="<?= $isCurrent ? 'true' : 'false' ?>"
          >
            <?= e($enc['tab_label']) ?>
            <?php if ((int)$enc['is_locked'] === 1): ?><span title="Locked">🔒</span><?php endif; ?>
          </a>
        <?php endforeach; ?>
      <?php endif; ?>

      <?php if ($canAddEncounter): ?>
        <form method="post" action="/vet/clinical/consultations/<?= $recordId ?>/encounters" style="display:inline;">
          <?= CSRF::field() ?>
          <button type="submit" class="vc-tab vc-tab-add" title="Add new visit / revisit date tab">+ New Visit Tab</button>
        </form>
      <?php endif; ?>
    </div>
  <?php endif; ?>

  <!-- SECTION 01: INITIAL ASSESSMENT -->
  <article class="vc-card" id="section-01">
    <div class="vc-section-head">
      <h2 class="vc-section-title">01 · Initial Assessment (Nurse Intake)</h2>
      <?php if ($isLegacy034): ?>
        <span class="vc-badge">Legacy 034</span>
      <?php elseif ($activeEncounter): ?>
        <span class="vc-badge <?= $activeEncounter['intake_status'] === 'COMPLETED' ? 'vc-badge-ok' : 'vc-badge-info' ?>">
          <?= e($activeEncounter['intake_status']) ?><?= $activeEncLocked ? ' · Locked' : '' ?>
        </span>
      <?php endif; ?>
    </div>

    <?php if ($isLegacy034): ?>
      <div class="vc-grid-4">
        <div><strong>Weight:</strong> <?= e($rec['weight_kg'] ?? '—') ?> kg</div>
        <div><strong>Temp:</strong> <?= e($rec['temperature_c'] ?? '—') ?> °C</div>
        <div><strong>Heart Rate:</strong> <?= e($rec['heart_rate_bpm'] ?? '—') ?> bpm</div>
        <div><strong>Resp Rate:</strong> <?= e($rec['respiratory_rate_rpm'] ?? '—') ?> rpm</div>
      </div>
      <p style="margin-top:0.75rem;"><strong>Chief Complaint:</strong> <?= e($rec['chief_complaint'] ?? '—') ?></p>
      <p><strong>Subjective:</strong> <?= e($rec['soap_subjective'] ?? '—') ?></p>
      <p><strong>Objective:</strong> <?= e($rec['soap_objective'] ?? '—') ?></p>
    <?php elseif ($activeEncounter): ?>
      <?php if ($activeEncLocked || !$canWriteIntake): ?>
        <div class="vc-grid-4">
          <div>
            <strong>Weight:</strong> <?= $activeEncounter['weight_kg'] !== null ? e($activeEncounter['weight_kg']) . ' kg' : '<em>Omitted: ' . e($activeEncounter['weight_omitted_reason'] ?? '—') . '</em>' ?>
          </div>
          <div>
            <strong>Temp:</strong> <?= $activeEncounter['temperature_c'] !== null ? e($activeEncounter['temperature_c']) . ' °C' : '<em>Omitted: ' . e($activeEncounter['temperature_omitted_reason'] ?? '—') . '</em>' ?>
          </div>
          <div>
            <strong>Heart Rate:</strong> <?= $activeEncounter['heart_rate_bpm'] !== null ? e($activeEncounter['heart_rate_bpm']) . ' bpm' : '<em>Omitted: ' . e($activeEncounter['heart_rate_omitted_reason'] ?? '—') . '</em>' ?>
          </div>
          <div>
            <strong>Resp Rate:</strong> <?= $activeEncounter['respiratory_rate_rpm'] !== null ? e($activeEncounter['respiratory_rate_rpm']) . ' rpm' : '<em>Omitted: ' . e($activeEncounter['respiratory_rate_omitted_reason'] ?? '—') . '</em>' ?>
          </div>
        </div>
        <p style="margin-top:0.75rem;"><strong>Presenting Complaint:</strong> <?= e($activeEncounter['presenting_complaint'] ?? '—') ?></p>
        <p><strong>Nursing Observations:</strong> <?= e($activeEncounter['nursing_observations'] ?? '—') ?></p>
        <?php if (!empty($activeEncounter['intake_recorded_by_name'])): ?>
          <p class="vc-muted">Recorded by <?= e($activeEncounter['intake_recorded_by_name']) ?><?= !empty($activeEncounter['intake_completed_at']) ? ' · Completed ' . e(VetClinicalSettingsService::formatForClinic((string)$activeEncounter['intake_completed_at'], $tz)) : '' ?></p>
        <?php endif; ?>
      <?php else: ?>
        <form method="post" action="/vet/clinical/encounters/<?= $activeEncId ?>/intake" data-vc-intake-form>
          <?= CSRF::field() ?>
          <input type="hidden" name="intake_status" value="<?= e($activeEncounter['intake_status'] ?? 'DRAFT') ?>">

          <div class="vc-grid-2">
            <div class="vc-field">
              <label for="presenting_complaint">Presenting Complaint</label>
              <textarea id="presenting_complaint" name="presenting_complaint" rows="2"><?= e($activeEncounter['presenting_complaint'] ?? '') ?></textarea>
            </div>
            <div class="vc-field">
              <label for="symptom_onset">Symptom Onset</label>
              <input id="symptom_onset" name="symptom_onset" type="text" value="<?= e($activeEncounter['symptom_onset'] ?? '') ?>">
            </div>
            <div class="vc-field">
              <label for="medical_history">Medical History</label>
              <textarea id="medical_history" name="medical_history" rows="2"><?= e($activeEncounter['medical_history'] ?? '') ?></textarea>
            </div>
            <div class="vc-field">
              <label for="current_medications">Current Medications / Allergies</label>
              <input id="current_medications" name="current_medications" type="text" placeholder="Current meds" value="<?= e($activeEncounter['current_medications'] ?? '') ?>">
              <input name="known_allergies" type="text" placeholder="Known allergies" value="<?= e($activeEncounter['known_allergies'] ?? '') ?>" style="margin-top:0.35rem;">
            </div>
          </div>

          <div class="vc-grid-4">
            <div class="vc-field">
              <label for="weight_kg">Weight (kg)</label>
              <input id="weight_kg" name="weight_kg" type="number" step="0.01" min="0.01" max="500" value="<?= e($activeEncounter['weight_kg'] ?? '') ?>">
              <div class="vc-omitted-wrap" data-omitted-wrap="weight_omitted_reason">
                <label for="weight_omitted_reason">Reason if weight omitted *</label>
                <input id="weight_omitted_reason" name="weight_omitted_reason" type="text" maxlength="255" value="<?= e($activeEncounter['weight_omitted_reason'] ?? '') ?>" placeholder="Required if blank on Complete">
              </div>
            </div>

            <div class="vc-field">
              <label for="temperature_c">Temperature (°C)</label>
              <input id="temperature_c" name="temperature_c" type="number" step="0.1" min="30" max="45" value="<?= e($activeEncounter['temperature_c'] ?? '') ?>">
              <div class="vc-omitted-wrap" data-omitted-wrap="temperature_omitted_reason">
                <label for="temperature_omitted_reason">Reason if temp omitted *</label>
                <input id="temperature_omitted_reason" name="temperature_omitted_reason" type="text" maxlength="255" value="<?= e($activeEncounter['temperature_omitted_reason'] ?? '') ?>" placeholder="Required if blank on Complete">
              </div>
            </div>

            <div class="vc-field">
              <label for="heart_rate_bpm">Heart Rate (bpm)</label>
              <input id="heart_rate_bpm" name="heart_rate_bpm" type="number" min="10" max="400" value="<?= e($activeEncounter['heart_rate_bpm'] ?? '') ?>">
              <div class="vc-omitted-wrap" data-omitted-wrap="heart_rate_omitted_reason">
                <label for="heart_rate_omitted_reason">Reason if HR omitted *</label>
                <input id="heart_rate_omitted_reason" name="heart_rate_omitted_reason" type="text" maxlength="255" value="<?= e($activeEncounter['heart_rate_omitted_reason'] ?? '') ?>" placeholder="Required if blank on Complete">
              </div>
            </div>

            <div class="vc-field">
              <label for="respiratory_rate_rpm">Respiratory Rate (rpm)</label>
              <input id="respiratory_rate_rpm" name="respiratory_rate_rpm" type="number" min="4" max="200" value="<?= e($activeEncounter['respiratory_rate_rpm'] ?? '') ?>">
              <div class="vc-omitted-wrap" data-omitted-wrap="respiratory_rate_omitted_reason">
                <label for="respiratory_rate_omitted_reason">Reason if RR omitted *</label>
                <input id="respiratory_rate_omitted_reason" name="respiratory_rate_omitted_reason" type="text" maxlength="255" value="<?= e($activeEncounter['respiratory_rate_omitted_reason'] ?? '') ?>" placeholder="Required if blank on Complete">
              </div>
            </div>
          </div>

          <div class="vc-grid-4">
            <div class="vc-field">
              <label for="hydration_status">Hydration</label>
              <select id="hydration_status" name="hydration_status">
                <option value="">-- Optional --</option>
                <?php foreach ($hydrationOptions as $opt): ?>
                  <option value="<?= e($opt) ?>" <?= ($activeEncounter['hydration_status'] ?? '') === $opt ? 'selected' : '' ?>><?= e($opt) ?></option>
                <?php endforeach; ?>
              </select>
            </div>
            <div class="vc-field">
              <label for="crt_seconds">CRT</label>
              <select id="crt_seconds" name="crt_seconds">
                <option value="">-- Optional --</option>
                <?php foreach ($crtOptions as $opt): ?>
                  <option value="<?= e($opt) ?>" <?= ($activeEncounter['crt_seconds'] ?? '') === $opt ? 'selected' : '' ?>><?= e($opt) ?></option>
                <?php endforeach; ?>
              </select>
            </div>
            <div class="vc-field">
              <label for="mucous_membranes">Mucous Membranes</label>
              <select id="mucous_membranes" name="mucous_membranes">
                <option value="">-- Optional --</option>
                <?php foreach ($mmOptions as $opt): ?>
                  <option value="<?= e($opt) ?>" <?= ($activeEncounter['mucous_membranes'] ?? '') === $opt ? 'selected' : '' ?>><?= e($opt) ?></option>
                <?php endforeach; ?>
              </select>
            </div>
            <div class="vc-field">
              <label for="body_condition_score">BCS (1-9)</label>
              <input id="body_condition_score" name="body_condition_score" type="number" min="1" max="9" value="<?= e($activeEncounter['body_condition_score'] ?? '') ?>">
            </div>
          </div>

          <div class="vc-field">
            <label for="nursing_observations">Nursing Observations</label>
            <textarea id="nursing_observations" name="nursing_observations" rows="2"><?= e($activeEncounter['nursing_observations'] ?? '') ?></textarea>
          </div>

          <div class="vc-actions-end">
            <button type="submit" class="vc-btn vc-btn-secondary" data-intake-submit-status="DRAFT">Save Draft</button>
            <button type="submit" class="vc-btn vc-btn-secondary" data-intake-submit-status="SKIPPED">Mark Skipped</button>
            <button type="submit" class="vc-btn vc-btn-primary" data-intake-submit-status="COMPLETED">Complete Intake &amp; Queue for Vet</button>
          </div>
        </form>
      <?php endif; ?>
    <?php endif; ?>
  </article>

  <!-- SECTION 02: VETERINARY EXAMINATION -->
  <article class="vc-card" id="section-02">
    <div class="vc-section-head">
      <h2 class="vc-section-title">02 · Veterinary Examination</h2>
      <?php if ($activeEncounter && !empty($activeEncounter['examined_at'])): ?>
        <span class="vc-badge vc-badge-ok">Examined</span>
      <?php endif; ?>
    </div>

    <?php if ($isLegacy034): ?>
      <p><?= e($rec['physical_notes'] ?? 'No legacy physical exam notes.') ?></p>
    <?php elseif ($activeEncounter): ?>
      <?php if ($activeEncLocked || !$canWriteExam): ?>
        <p><?= nl2br(e($activeEncounter['vet_exam_findings'] ?? 'No examination findings recorded for this visit yet.')) ?></p>
        <?php if (!empty($activeEncounter['examined_by_name'])): ?>
          <p class="vc-muted">Examined by <?= e($activeEncounter['examined_by_name']) ?> · <?= e(VetClinicalSettingsService::formatForClinic((string)$activeEncounter['examined_at'], $tz)) ?></p>
        <?php endif; ?>
      <?php else: ?>
        <form method="post" action="/vet/clinical/encounters/<?= $activeEncId ?>/exam">
          <?= CSRF::field() ?>
          <div class="vc-field">
            <label for="vet_exam_findings">Physical Examination Findings *</label>
            <textarea id="vet_exam_findings" name="vet_exam_findings" rows="4" required><?= e($activeEncounter['vet_exam_findings'] ?? '') ?></textarea>
          </div>
          <div class="vc-actions-end">
            <button type="submit" class="vc-btn vc-btn-primary">Save Vet Exam</button>
          </div>
        </form>
      <?php endif; ?>
    <?php endif; ?>
  </article>

  <!-- SECTION 03: CLINICAL ASSESSMENT & CARE PLAN -->
  <article class="vc-card" id="section-03">
    <div class="vc-section-head">
      <h2 class="vc-section-title">03 · Clinical Assessment &amp; Care Plan</h2>
      <span class="vc-badge vc-badge-info"><?= e($rec['assessment_stage']) ?></span>
    </div>

    <?php if ($isLegacy034): ?>
      <p><strong>Assessment:</strong> <?= nl2br(e($rec['soap_assessment'] ?? '—')) ?></p>
      <p><strong>Plan:</strong> <?= nl2br(e($rec['soap_plan'] ?? '—')) ?></p>
    <?php endif; ?>

    <?php if (!empty($rec['declined_diagnostics_notes'])): ?>
      <div class="vc-notice vc-notice-warn" style="margin-bottom:0.85rem;">
        <strong>Declined Diagnostics (Logged Here Only):</strong> <?= nl2br(e($rec['declined_diagnostics_notes'])) ?>
      </div>
    <?php endif; ?>

    <?php if ($assessmentTabs !== []): ?>
      <div class="vc-table-wrap" style="margin-bottom:1rem;">
        <table class="vc-table">
          <thead>
            <tr>
              <th>Stage</th>
              <th>Diagnosis / Assessment &amp; Care Plan</th>
              <th>Clinician &amp; Date (<?= e($tz) ?>)</th>
            </tr>
          </thead>
          <tbody>
            <?php foreach ($assessmentTabs as $tab):
              $ed = $tab['snapshot']['event_details'] ?? [];
            ?>
              <tr>
                <td><span class="vc-badge"><?= e($tab['assessment_stage'] ?? 'PRELIMINARY') ?></span></td>
                <td>
                  <?php if (!empty($ed['diagnosis_or_assessment'])): ?>
                    <div><strong>Assessment:</strong> <?= nl2br(e($ed['diagnosis_or_assessment'])) ?></div>
                  <?php endif; ?>
                  <?php if (!empty($ed['care_plan'])): ?>
                    <div><strong>Care Plan:</strong> <?= nl2br(e($ed['care_plan'])) ?></div>
                  <?php endif; ?>
                </td>
                <td class="vc-muted">
                  <?= e($tab['actor_name']) ?><br>
                  <?= e(VetClinicalSettingsService::formatForClinic((string)($ed['recorded_at_utc'] ?? $tab['created_at']), $tz)) ?>
                </td>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    <?php endif; ?>

    <?php if ($isOpen && $isVet): ?>
      <form method="post" action="/vet/clinical/consultations/<?= $recordId ?>/assessment">
        <?= CSRF::field() ?>
        <?php if ($activeEncId > 0): ?>
          <input type="hidden" name="encounter_id" value="<?= $activeEncId ?>">
        <?php endif; ?>
        <div class="vc-grid-2">
          <div class="vc-field">
            <label for="assessment_stage">Assessment Stage *</label>
            <select id="assessment_stage" name="assessment_stage">
              <?php foreach (VetClinicalWorkflowService::ASSESSMENT_STAGES as $st): ?>
                <option value="<?= e($st) ?>" <?= $rec['assessment_stage'] === $st ? 'selected' : '' ?>><?= e($st) ?></option>
              <?php endforeach; ?>
            </select>
          </div>
          <div class="vc-field">
            <label for="declined_diagnostics_notes">Declined Diagnostics Notes (Optional)</label>
            <input id="declined_diagnostics_notes" name="declined_diagnostics_notes" type="text" value="<?= e($rec['declined_diagnostics_notes'] ?? '') ?>" placeholder="Document tests refused by owner (never creates Section 05 rows)">
          </div>
        </div>
        <div class="vc-grid-2">
          <div class="vc-field">
            <label for="diagnosis_or_assessment">Clinical Assessment / Diagnosis</label>
            <textarea id="diagnosis_or_assessment" name="diagnosis_or_assessment" rows="3"></textarea>
          </div>
          <div class="vc-field">
            <label for="care_plan">Care Plan</label>
            <textarea id="care_plan" name="care_plan" rows="3"></textarea>
          </div>
        </div>
        <div class="vc-actions-end">
          <button type="submit" class="vc-btn vc-btn-primary">Append Assessment Entry</button>
        </div>
      </form>
    <?php endif; ?>
  </article>

  <!-- SECTION 04: TREATMENT & MEDICATION RECORD -->
  <article class="vc-card" id="section-04">
    <div class="vc-section-head">
      <h2 class="vc-section-title">04 · Treatment &amp; Medication Record (In-Clinic)</h2>
      <span class="vc-muted">Append-only clinical log (decoupled from billing)</span>
    </div>

    <?php if ($treatments === []): ?>
      <p class="vc-empty">No in-clinic treatments logged yet.</p>
    <?php else: ?>
      <div class="vc-table-wrap" style="margin-bottom:1rem;">
        <table class="vc-table">
          <thead>
            <tr>
              <th>Treatment</th>
              <th>Dosage / Route / Lot</th>
              <th>Status</th>
              <th>Administered By &amp; Time</th>
            </tr>
          </thead>
          <tbody>
            <?php foreach ($treatments as $t): ?>
              <tr>
                <td>
                  <strong><?= e($t['treatment_name']) ?></strong>
                  <div class="vc-muted"><?= e($t['treatment_type']) ?><?= !empty($t['owner_consent_logged']) ? ' · Consent Logged' : '' ?></div>
                  <?php if (!empty($t['clinical_notes'])): ?>
                    <div class="vc-muted"><?= e($t['clinical_notes']) ?></div>
                  <?php endif; ?>
                </td>
                <td>
                  <?= e($t['dosage_or_details'] ?? '—') ?>
                  <?= !empty($t['route']) ? ' · ' . e($t['route']) : '' ?>
                  <?= !empty($t['batch_lot_number']) ? '<br><span class="vc-muted">Lot: ' . e($t['batch_lot_number']) . '</span>' : '' ?>
                </td>
                <td>
                  <span class="vc-badge"><?= e($t['status']) ?></span>
                  <?php if ((int)$t['is_locked'] === 1): ?><span class="vc-muted" title="Locked">🔒</span><?php endif; ?>
                </td>
                <td class="vc-muted">
                  <?= e($t['administered_by_name'] ?? '—') ?><br>
                  <?= e(VetClinicalSettingsService::formatForClinic($t['administered_at'] ?? null, $tz)) ?>
                </td>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    <?php endif; ?>

    <?php if ($canWriteTreatment): ?>
      <form method="post" action="/vet/clinical/consultations/<?= $recordId ?>/treatments">
        <?= CSRF::field() ?>
        <?php if ($activeEncId > 0 && !$activeEncLocked): ?>
          <input type="hidden" name="encounter_id" value="<?= $activeEncId ?>">
        <?php endif; ?>
        <div class="vc-grid-4">
          <div class="vc-field">
            <label for="treatment_type">Type</label>
            <select id="treatment_type" name="treatment_type">
              <?php foreach ($treatmentTypes as $k => $lbl): ?>
                <option value="<?= e($k) ?>"><?= e($lbl) ?></option>
              <?php endforeach; ?>
            </select>
          </div>
          <div class="vc-field">
            <label for="treatment_name">Treatment / Medication Name *</label>
            <input id="treatment_name" name="treatment_name" type="text" required maxlength="200">
          </div>
          <div class="vc-field">
            <label for="dosage_or_details">Dosage / Details</label>
            <input id="dosage_or_details" name="dosage_or_details" type="text" maxlength="255">
          </div>
          <div class="vc-field">
            <label for="batch_lot_number">Batch / Lot Number</label>
            <input id="batch_lot_number" name="batch_lot_number" type="text" maxlength="80">
          </div>
        </div>
        <div class="vc-grid-2">
          <div class="vc-field">
            <label for="treatment_route">Route</label>
            <input id="treatment_route" name="route" type="text" maxlength="80" placeholder="e.g. SC, IV, IM, Oral">
          </div>
          <div class="vc-field">
            <label for="treatment_notes">Clinical Notes</label>
            <input id="treatment_notes" name="clinical_notes" type="text">
          </div>
        </div>
        <label style="display:inline-flex;align-items:center;gap:0.4rem;font-size:0.86rem;">
          <input type="checkbox" name="owner_consent_logged" value="1"> Owner consent documented
        </label>
        <div class="vc-actions-end">
          <button type="submit" class="vc-btn vc-btn-primary">Log Treatment</button>
        </div>
      </form>
    <?php endif; ?>
  </article>

  <!-- SECTION 05: DIAGNOSTIC TESTS & RESULTS -->
  <article class="vc-card" id="section-05">
    <div class="vc-section-head">
      <h2 class="vc-section-title">05 · Diagnostic Tests &amp; Results</h2>
      <span class="vc-muted"><?= count($diagnostics) ?> test(s)</span>
    </div>

    <?php if ($referralGroups !== []): ?>
      <div class="vc-referral-slip">
        <strong>Digital Referral Slip Preview</strong>
        <div class="vc-muted">
          Customer ID: #<?= (int)$rec['customer_id'] ?> · Patient: <?= e($rec['pet_name']) ?>
          <?php if (!empty($settings['vet_lab_receiving_email'])): ?>
            · Clinic Lab Email: <strong><?= e($settings['vet_lab_receiving_email']) ?></strong>
          <?php endif; ?>
        </div>
        <?php foreach ($referralGroups as $refCode => $gTests): $first = $gTests[0]; ?>
          <div style="margin-top:0.5rem;">
            <strong>Referral Code: <?= e($refCode) ?></strong>
            <?php if (!empty($first['suggested_facility_name'])): ?>
              — <?= e($first['suggested_facility_name']) ?><?= !empty($first['suggested_facility_address']) ? ' (' . e($first['suggested_facility_address']) . ')' : '' ?>
            <?php endif; ?>
            <?php if (!empty($first['prep_instructions'])): ?>
              <div class="vc-muted">Prep: <?= e($first['prep_instructions']) ?></div>
            <?php endif; ?>
            <div class="vc-muted">Tests: <?= e(implode(', ', array_column($gTests, 'test_name'))) ?></div>
          </div>
        <?php endforeach; ?>
      </div>
    <?php endif; ?>

    <?php if ($diagnostics !== []): ?>
      <div class="vc-table-wrap" style="margin-bottom:1rem;">
        <table class="vc-table">
          <thead>
            <tr>
              <th>Test &amp; Location</th>
              <th>Status</th>
              <th>Attached Report Versions</th>
              <th>Vet Interpretation</th>
            </tr>
          </thead>
          <tbody>
            <?php foreach ($diagnostics as $diag):
              $tid = (int)$diag['diagnostic_test_id'];
              $dStatus = (string)$diag['status'];
              $dBadge = match ($dStatus) {
                  'COMPLETED' => 'vc-badge-ok',
                  'RESULTS_SUBMITTED' => 'vc-badge-info',
                  'CANCELLED' => 'vc-badge-danger',
                  default => 'vc-badge-warn',
              };
            ?>
              <tr>
                <td>
                  <strong><?= e($diag['test_name']) ?></strong>
                  <div class="vc-muted"><?= e($diag['test_category']) ?> · <?= e($diag['testing_location']) ?></div>
                  <?php if (!empty($diag['referral_reference_code'])): ?>
                    <div class="vc-muted">Ref: <?= e($diag['referral_reference_code']) ?></div>
                  <?php endif; ?>
                </td>
                <td><span class="vc-badge <?= $dBadge ?>"><?= e($dStatus) ?></span></td>
                <td>
                  <?php if (empty($diag['report_files'])): ?>
                    <span class="vc-muted">No files uploaded</span>
                  <?php else: ?>
                    <?php foreach ($diag['report_files'] as $rf):
                      $rfId = (int)$rf['report_file_id'];
                      $rfActive = (int)$rf['is_active'] === 1;
                    ?>
                      <div style="margin-bottom:0.45rem;">
                        <a href="/vet/clinical/reports/<?= $rfId ?>/download" target="_blank" rel="noopener">
                          <?= e($rf['original_filename']) ?>
                        </a>
                        <span class="vc-badge <?= $rfActive ? 'vc-badge-ok' : '' ?>">
                          v<?= (int)$rf['version_number'] ?> <?= $rfActive ? 'Active' : 'Superseded' ?>
                        </span>
                        <?php if (!$rfActive && !empty($rf['superseded_reason'])): ?>
                          <div class="vc-muted">Superseded: <?= e($rf['superseded_reason']) ?></div>
                        <?php endif; ?>
                        <?php if ($rfActive && $canUploadReport): ?>
                          <details class="vc-inline-details" style="margin-top:0.25rem;">
                            <summary class="vc-btn vc-btn-secondary vc-btn-sm">Replace / Supersede</summary>
                            <form method="post" action="/vet/clinical/reports/<?= $rfId ?>/supersede" enctype="multipart/form-data" class="vc-inline-popover">
                              <?= CSRF::field() ?>
                              <label>Replacement File (PDF/JPG/PNG) *</label>
                              <input type="file" name="report_file" accept=".pdf,.jpg,.jpeg,.png" required>
                              <label>Reason for Superseding *</label>
                              <input type="text" name="superseded_reason" required maxlength="500" placeholder="e.g. Lab issued corrected report">
                              <button type="submit" class="vc-btn vc-btn-warn vc-btn-sm">Upload Replacement</button>
                            </form>
                          </details>
                        <?php endif; ?>
                      </div>
                    <?php endforeach; ?>
                  <?php endif; ?>
                </td>
                <td>
                  <?php if ($dStatus === 'COMPLETED'): ?>
                    <div><?= nl2br(e($diag['clinical_interpretation'] ?? '')) ?></div>
                    <?php if (!empty($diag['result_summary'])): ?>
                      <div class="vc-muted">Summary: <?= e($diag['result_summary']) ?></div>
                    <?php endif; ?>
                    <div class="vc-muted">Interpreted by <?= e($diag['reviewed_by_name'] ?? 'Veterinarian') ?></div>
                  <?php elseif ($isVet && !$isClosedIncomplete && $dStatus !== 'CANCELLED'): ?>
                    <form method="post" action="/vet/clinical/diagnostics/<?= $tid ?>/interpret">
                      <?= CSRF::field() ?>
                      <input type="text" name="result_summary" placeholder="Result summary (optional)" style="width:100%;margin-bottom:0.35rem;">
                      <textarea name="clinical_interpretation" rows="2" required placeholder="Enter Vet clinical interpretation..." style="width:100%;margin-bottom:0.35rem;"></textarea>
                      <label style="font-size:0.82rem;display:block;margin-bottom:0.35rem;">
                        <input type="checkbox" name="is_abnormal" value="1"> Flag Abnormal
                      </label>
                      <button type="submit" class="vc-btn vc-btn-primary vc-btn-sm">Mark Interpreted</button>
                    </form>
                  <?php else: ?>
                    <span class="vc-muted">Pending Vet interpretation</span>
                  <?php endif; ?>
                </td>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    <?php endif; ?>

    <!-- Upload Combined/Single Lab Report (Nurse / Vet) -->
    <?php if ($canUploadReport && $diagnostics !== []): ?>
      <div class="vc-subblock">
        <h3>Upload Diagnostic Report File (PDF / JPEG / PNG)</h3>
        <form method="post" action="/vet/clinical/consultations/<?= $recordId ?>/reports/upload" enctype="multipart/form-data">
          <?= CSRF::field() ?>
          <div class="vc-field">
            <label>Link to Ordered Test(s) *</label>
            <div style="display:flex;gap:0.75rem;flex-wrap:wrap;">
              <?php foreach ($diagnostics as $diag): ?>
                <label style="display:inline-flex;align-items:center;gap:0.35rem;font-weight:500;">
                  <input type="checkbox" name="test_ids[]" value="<?= (int)$diag['diagnostic_test_id'] ?>">
                  <?= e($diag['test_name']) ?> (<?= e($diag['status']) ?>)
                </label>
              <?php endforeach; ?>
            </div>
          </div>
          <div class="vc-grid-4">
            <div class="vc-field">
              <label for="report_file">Report File *</label>
              <input id="report_file" name="report_file" type="file" accept=".pdf,.jpg,.jpeg,.png" required>
            </div>
            <div class="vc-field">
              <label for="external_facility_name">Lab / Facility Name</label>
              <input id="external_facility_name" name="external_facility_name" type="text" maxlength="200">
            </div>
            <div class="vc-field">
              <label for="result_reported_date">Result Reported Date</label>
              <input id="result_reported_date" name="result_reported_date" type="date">
            </div>
            <div class="vc-field">
              <label for="report_series_key">Series Key (Optional)</label>
              <input id="report_series_key" name="report_series_key" type="text" maxlength="64" placeholder="Auto-generated if blank">
            </div>
          </div>
          <div class="vc-actions-end">
            <button type="submit" class="vc-btn vc-btn-secondary">Upload &amp; Link Report</button>
          </div>
        </form>
      </div>
    <?php endif; ?>

    <!-- Order New Diagnostic Test (Vet Only) -->
    <?php if ($isOpen && $isVet): ?>
      <div class="vc-subblock">
        <h3>Order Diagnostic Test</h3>
        <form method="post" action="/vet/clinical/consultations/<?= $recordId ?>/diagnostics">
          <?= CSRF::field() ?>
          <?php if ($activeEncId > 0): ?>
            <input type="hidden" name="encounter_id" value="<?= $activeEncId ?>">
          <?php endif; ?>
          <div class="vc-grid-4">
            <div class="vc-field">
              <label for="test_name">Test Name *</label>
              <input id="test_name" name="test_name" type="text" required maxlength="200">
            </div>
            <div class="vc-field">
              <label for="test_category">Category</label>
              <select id="test_category" name="test_category">
                <?php foreach ($diagnosticCategories as $k => $lbl): ?>
                  <option value="<?= e($k) ?>"><?= e($lbl) ?></option>
                <?php endforeach; ?>
              </select>
            </div>
            <div class="vc-field">
              <label for="testing_location">Testing Location</label>
              <select id="testing_location" name="testing_location">
                <option value="IN_HOUSE">In-House</option>
                <option value="EXTERNAL_REFERRAL">External Referral</option>
              </select>
            </div>
            <div class="vc-field">
              <label for="referral_reference_code">Referral Group Code</label>
              <input id="referral_reference_code" name="referral_reference_code" type="text" maxlength="40" placeholder="e.g. REF-2026-001">
            </div>
          </div>
          <div class="vc-grid-2">
            <div class="vc-field">
              <label for="suggested_facility_name">Suggested Facility Name</label>
              <input id="suggested_facility_name" name="suggested_facility_name" type="text" maxlength="200">
            </div>
            <div class="vc-field">
              <label for="suggested_facility_address">Suggested Facility Address</label>
              <input id="suggested_facility_address" name="suggested_facility_address" type="text" maxlength="300">
            </div>
          </div>
          <div class="vc-field">
            <label for="prep_instructions">Preparation Instructions</label>
            <input id="prep_instructions" name="prep_instructions" type="text" placeholder="e.g. Fast 8-12 hours prior to blood draw">
          </div>
          <div class="vc-actions-end">
            <button type="submit" class="vc-btn vc-btn-primary">Order Test</button>
          </div>
        </form>
      </div>

      <!-- Inline Confirm Final Diagnosis & Care Plan (Directly Beneath Section 05) -->
      <div class="vc-inline-confirm">
        <h3 style="margin-top:0;">Confirm Final Diagnosis &amp; Care Plan</h3>
        <p class="vc-muted">Appends a <strong>CONFIRMED</strong> assessment entry directly into Section 03 without leaving Section 05.</p>
        <form method="post" action="/vet/clinical/consultations/<?= $recordId ?>/assessment">
          <?= CSRF::field() ?>
          <input type="hidden" name="assessment_stage" value="CONFIRMED">
          <?php if ($activeEncId > 0): ?>
            <input type="hidden" name="encounter_id" value="<?= $activeEncId ?>">
          <?php endif; ?>
          <div class="vc-grid-2">
            <div class="vc-field">
              <label for="inline_confirmed_dx">Confirmed Diagnosis *</label>
              <textarea id="inline_confirmed_dx" name="diagnosis_or_assessment" rows="2" required></textarea>
            </div>
            <div class="vc-field">
              <label for="inline_confirmed_plan">Confirmed Care Plan *</label>
              <textarea id="inline_confirmed_plan" name="care_plan" rows="2" required></textarea>
            </div>
          </div>
          <div class="vc-actions-end">
            <button type="submit" class="vc-btn vc-btn-primary">Confirm Final Diagnosis &amp; Care Plan</button>
          </div>
        </form>
      </div>
    <?php endif; ?>
  </article>

  <!-- SECTION 06: PRESCRIPTIONS & DISCHARGE INSTRUCTIONS -->
  <article class="vc-card" id="section-06">
    <div class="vc-section-head">
      <h2 class="vc-section-title">06 · Prescriptions &amp; Discharge Instructions</h2>
      <span class="vc-muted"><?= count($prescriptions) ?> prescription(s)</span>
    </div>

    <!-- Discharge Instructions -->
    <div style="margin-bottom:1.25rem;">
      <h3>Consultation Discharge Guidance</h3>
      <?php if ($isOpen && $isVet): ?>
        <form method="post" action="/vet/clinical/consultations/<?= $recordId ?>/discharge">
          <?= CSRF::field() ?>
          <div class="vc-grid-2">
            <div class="vc-field">
              <label for="home_care_instructions">Home Care Instructions</label>
              <textarea id="home_care_instructions" name="home_care_instructions" rows="2"><?= e($rec['home_care_instructions'] ?? '') ?></textarea>
            </div>
            <div class="vc-field">
              <label for="warning_signs">Warning Signs (When to Return Immediately)</label>
              <textarea id="warning_signs" name="warning_signs" rows="2"><?= e($rec['warning_signs'] ?? '') ?></textarea>
            </div>
          </div>
          <div class="vc-grid-2">
            <div class="vc-field">
              <label for="follow_up_instructions">Follow-Up Instructions</label>
              <textarea id="follow_up_instructions" name="follow_up_instructions" rows="2"><?= e($rec['follow_up_instructions'] ?? '') ?></textarea>
            </div>
            <div class="vc-field">
              <label for="recommended_follow_up_date">Recommended Follow-Up Date</label>
              <input id="recommended_follow_up_date" name="recommended_follow_up_date" type="date" value="<?= e($rec['recommended_follow_up_date'] ?? '') ?>">
              <label style="display:inline-flex;align-items:center;gap:0.4rem;margin-top:0.5rem;font-weight:500;">
                <input type="checkbox" name="revisit_required" value="1" <?= !empty($rec['revisit_required']) ? 'checked' : '' ?>> Revisit required
              </label>
            </div>
          </div>
          <div class="vc-actions-end">
            <button type="submit" class="vc-btn vc-btn-primary">Save Discharge Instructions</button>
          </div>
        </form>
      <?php else: ?>
        <p><strong>Home Care:</strong> <?= nl2br(e($rec['home_care_instructions'] ?? '—')) ?></p>
        <p><strong>Warning Signs:</strong> <?= nl2br(e($rec['warning_signs'] ?? '—')) ?></p>
        <p><strong>Follow-Up:</strong> <?= nl2br(e($rec['follow_up_instructions'] ?? '—')) ?>
          <?= !empty($rec['recommended_follow_up_date']) ? ' (Recommended: ' . e($rec['recommended_follow_up_date']) . ')' : '' ?>
        </p>
      <?php endif; ?>
    </div>

    <!-- Take-Home Prescriptions & Independent Collection Status -->
    <div class="vc-subblock">
      <h3>Take-Home Prescriptions &amp; Medication Collection</h3>
      <?php if ($prescriptions === []): ?>
        <p class="vc-empty">No take-home prescriptions issued yet.</p>
      <?php else: ?>
        <div class="vc-table-wrap" style="margin-bottom:1rem;">
          <table class="vc-table">
            <thead>
              <tr>
                <th>Rx # &amp; Medication</th>
                <th>Sig / Instructions</th>
                <th>Collection Status (Independent of Billing)</th>
              </tr>
            </thead>
            <tbody>
              <?php foreach ($prescriptions as $rx):
                $rxId = (int)$rx['prescription_id'];
                $cStat = (string)$rx['collection_status'];
              ?>
                <tr>
                  <td>
                    <strong><?= e($rx['prescription_number']) ?></strong> · <?= e($rx['medication_name']) ?>
                    <?php if (!empty($rx['strength'])): ?><span class="vc-muted">(<?= e($rx['strength']) ?>)</span><?php endif; ?>
                    <?php if (!empty($rx['is_clinic_pickup_only'])): ?>
                      <div><span class="vc-badge vc-badge-warn">Clinic Pickup Only</span></div>
                    <?php endif; ?>
                  </td>
                  <td>
                    <?= e($rx['dosage']) ?> · <?= e($rx['route']) ?> · <?= e($rx['frequency']) ?> · <?= e($rx['duration']) ?>
                    <div class="vc-muted"><?= e($rx['instructions']) ?></div>
                  </td>
                  <td>
                    <span class="vc-badge <?= $cStat === 'COLLECTED' ? 'vc-badge-ok' : 'vc-badge-info' ?>"><?= e($cStat) ?></span>
                    <?php if (!empty($rx['collected_at'])): ?>
                      <div class="vc-muted">
                        Collected <?= e(VetClinicalSettingsService::formatForClinic((string)$rx['collected_at'], $tz)) ?>
                        <?= !empty($rx['collected_by_name']) ? ' by ' . e($rx['collected_by_name']) : '' ?>
                      </div>
                    <?php endif; ?>
                    <?php if ($canUpdateCollection): ?>
                      <form method="post" action="/vet/clinical/prescriptions/<?= $rxId ?>/collection" class="vc-inline-form" style="margin-top:0.4rem;">
                        <?= CSRF::field() ?>
                        <select name="collection_status" aria-label="Update collection status">
                          <?php foreach (VetClinicalWorkflowService::COLLECTION_STATUSES as $cs): ?>
                            <option value="<?= e($cs) ?>" <?= $cStat === $cs ? 'selected' : '' ?>><?= e($cs) ?></option>
                          <?php endforeach; ?>
                        </select>
                        <button type="submit" class="vc-btn vc-btn-secondary vc-btn-sm">Update</button>
                      </form>
                    <?php endif; ?>
                  </td>
                </tr>
              <?php endforeach; ?>
            </tbody>
          </table>
        </div>
      <?php endif; ?>

      <?php if (!$isClosedIncomplete && $isVet): ?>
        <form method="post" action="/vet/clinical/consultations/<?= $recordId ?>/prescriptions">
          <?= CSRF::field() ?>
          <div class="vc-grid-4">
            <div class="vc-field">
              <label for="medication_name">Medication *</label>
              <input id="medication_name" name="medication_name" type="text" required maxlength="200">
            </div>
            <div class="vc-field">
              <label for="rx_dosage">Dosage *</label>
              <input id="rx_dosage" name="dosage" type="text" required maxlength="120" placeholder="e.g. 1 tablet">
            </div>
            <div class="vc-field">
              <label for="rx_frequency">Frequency *</label>
              <input id="rx_frequency" name="frequency" type="text" required maxlength="120" placeholder="e.g. BID">
            </div>
            <div class="vc-field">
              <label for="rx_duration">Duration *</label>
              <input id="rx_duration" name="duration" type="text" required maxlength="120" placeholder="e.g. 7 days">
            </div>
          </div>
          <div class="vc-grid-4">
            <div class="vc-field">
              <label for="rx_strength">Strength</label>
              <input id="rx_strength" name="strength" type="text" maxlength="80">
            </div>
            <div class="vc-field">
              <label for="rx_route">Route</label>
              <select id="rx_route" name="route">
                <?php foreach ($rxRoutes as $rt): ?>
                  <option value="<?= e($rt) ?>"><?= e($rt) ?></option>
                <?php endforeach; ?>
              </select>
            </div>
            <div class="vc-field">
              <label for="rx_quantity">Quantity</label>
              <input id="rx_quantity" name="quantity" type="text" maxlength="80">
            </div>
            <div class="vc-field" style="justify-content:center;">
              <label style="display:inline-flex;align-items:center;gap:0.4rem;">
                <input type="checkbox" name="is_clinic_pickup_only" value="1"> Clinic Pickup Only
              </label>
            </div>
          </div>
          <div class="vc-field">
            <label for="rx_instructions">Instructions *</label>
            <textarea id="rx_instructions" name="instructions" rows="2" required></textarea>
          </div>
          <div class="vc-actions-end">
            <button type="submit" class="vc-btn vc-btn-primary">Issue Prescription</button>
          </div>
        </form>
      <?php endif; ?>
    </div>
  </article>

  <!-- POST-FINALIZATION ADDENDA LOG -->
  <?php if ($addenda !== []): ?>
    <article class="vc-card" id="addenda">
      <div class="vc-section-head">
        <h2 class="vc-section-title">Post-Finalization Addenda</h2>
        <span class="vc-badge vc-badge-info"><?= count($addenda) ?> addendum(s)</span>
      </div>
      <?php foreach ($addenda as $add): $ed = $add['snapshot']['event_details'] ?? []; ?>
        <div class="vc-subblock" style="margin-top:0.5rem;">
          <strong>Revision #<?= (int)$add['revision_number'] ?> — <?= e($add['revision_reason']) ?></strong>
          <?php if (!empty($ed['addendum_notes'])): ?>
            <p><?= nl2br(e($ed['addendum_notes'])) ?></p>
          <?php endif; ?>
          <div class="vc-muted">Appended by <?= e($add['actor_name']) ?> · <?= e(VetClinicalSettingsService::formatForClinic((string)($ed['recorded_at_utc'] ?? $add['created_at']), $tz)) ?></div>
        </div>
      <?php endforeach; ?>
    </article>
  <?php endif; ?>

  <!-- LIFECYCLE ACTION BAR (VETERINARIAN ONLY) -->
  <?php if ($isVet): ?>
    <section class="vc-lifecycle-bar" aria-label="Consultation Lifecycle Actions">
      <?php if ($isOpen): ?>
        <form method="post" action="/vet/clinical/consultations/<?= $recordId ?>/hold">
          <?= CSRF::field() ?>
          <button type="submit" class="vc-btn vc-btn-warn">Hold for Lab Results</button>
        </form>

        <form method="post" action="/vet/clinical/consultations/<?= $recordId ?>/finalize">
          <?= CSRF::field() ?>
          <button type="submit" class="vc-btn vc-btn-primary">Finalize Record</button>
        </form>

        <details class="vc-inline-details">
          <summary class="vc-btn vc-btn-danger">Close — Incomplete</summary>
          <form method="post" action="/vet/clinical/consultations/<?= $recordId ?>/close-incomplete" class="vc-inline-popover">
            <?= CSRF::field() ?>
            <label for="bar-close-reason">Mandatory Closure Reason *</label>
            <textarea id="bar-close-reason" name="closed_incomplete_reason" rows="2" required></textarea>
            <button type="submit" class="vc-btn vc-btn-danger vc-btn-sm">Confirm Close Incomplete</button>
          </form>
        </details>
      <?php elseif ($isSigned): ?>
        <details class="vc-inline-details">
          <summary class="vc-btn vc-btn-primary">Add Post-Finalization Addendum</summary>
          <form method="post" action="/vet/clinical/consultations/<?= $recordId ?>/addendum" enctype="multipart/form-data" class="vc-inline-popover">
            <?= CSRF::field() ?>
            <label for="addendum-reason">Reason *</label>
            <input id="addendum-reason" name="reason" type="text" required maxlength="500" placeholder="e.g. Late lab report received">
            <label for="addendum-notes">Addendum Notes</label>
            <textarea id="addendum-notes" name="addendum_notes" rows="3"></textarea>
            <?php if ($diagnostics !== []): ?>
              <label>Optional Late Lab File</label>
              <input type="file" name="report_file" accept=".pdf,.jpg,.jpeg,.png">
              <div style="font-size:0.8rem;">
                <?php foreach ($diagnostics as $diag): ?>
                  <label style="display:block;">
                    <input type="checkbox" name="test_ids[]" value="<?= (int)$diag['diagnostic_test_id'] ?>"> <?= e($diag['test_name']) ?>
                  </label>
                <?php endforeach; ?>
              </div>
            <?php endif; ?>
            <button type="submit" class="vc-btn vc-btn-primary vc-btn-sm">Append Addendum</button>
          </form>
        </details>
      <?php elseif ($isClosedIncomplete): ?>
        <details class="vc-inline-details">
          <summary class="vc-btn vc-btn-primary">Reopen Consultation</summary>
          <form method="post" action="/vet/clinical/consultations/<?= $recordId ?>/reopen" class="vc-inline-popover">
            <?= CSRF::field() ?>
            <label for="reopen-reason">Mandatory Reopen Reason *</label>
            <textarea id="reopen-reason" name="reason" rows="2" required></textarea>
            <label for="reopen-target">Target Status</label>
            <select id="reopen-target" name="target_status">
              <option value="AWAITING_TEST_RESULTS">Awaiting Test Results</option>
              <option value="IN_PROGRESS">In Progress</option>
            </select>
            <button type="submit" class="vc-btn vc-btn-primary vc-btn-sm">Confirm Reopen</button>
          </form>
        </details>
      <?php endif; ?>
    </section>
  <?php endif; ?>
</section>
<script src="/assets/js/vetclinic_clinical.js" defer></script>
