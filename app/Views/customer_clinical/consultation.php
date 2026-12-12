<?php
/** @var array $detail */
/** @var array $visibleEncounters */
/** @var array|null $activeEncounter */
/** @var bool $canPrintDischarge */

use App\Services\VetClinicalSettingsService;

$rec = $detail['record'];
$settings = $detail['settings'];
$tz = (string)($settings['timezone'] ?? 'Asia/Manila');
$recordId = (int)$rec['medical_record_id'];
$status = (string)$rec['record_status'];
$isLegacy034 = !empty($detail['is_legacy_034']);

$assessmentTabs = $detail['assessment_tabs'];
$addenda = $detail['addenda'];
$treatments = $detail['treatments'];
$diagnostics = $detail['diagnostics'];
$prescriptions = array_values(array_filter(
    $detail['prescriptions'] ?? [],
    static function (array $rx): bool {
        $st = strtoupper((string)($rx['rx_status'] ?? 'ACTIVE'));
        return $st !== 'DISCONTINUED' && $st !== 'CANCELLED';
    }
));

[$statusLabel, $statusBadgeCls] = match (true) {
    in_array($status, ['FINALIZED', 'REVISED'], true) && !empty($rec['has_post_finalization_addendum']) => ['Finalized · Addendum Added', 'vc-badge-ok'],
    in_array($status, ['FINALIZED', 'REVISED'], true) => ['Finalized', 'vc-badge-ok'],
    $status === 'AWAITING_TEST_RESULTS' => ['Awaiting Lab Results', 'vc-badge-warn'],
    $status === 'CLOSED_INCOMPLETE' => ['Closed — Incomplete', 'vc-badge-danger'],
    default => ['In Progress', 'vc-badge-info'],
};

$activeEncId = $activeEncounter !== null ? (int)$activeEncounter['encounter_id'] : 0;

// Determine non-empty sections (customer view strictly omits empty sections)
$hasSection01 = false;
if ($isLegacy034) {
    $hasSection01 = $rec['weight_kg'] !== null || $rec['temperature_c'] !== null
        || $rec['heart_rate_bpm'] !== null || $rec['respiratory_rate_rpm'] !== null
        || trim((string)($rec['chief_complaint'] ?? '')) !== ''
        || trim((string)($rec['soap_subjective'] ?? '')) !== '';
} elseif ($activeEncounter !== null && (string)($activeEncounter['intake_status'] ?? '') !== 'DRAFT') {
    $hasSection01 = (string)$activeEncounter['intake_status'] === 'COMPLETED'
        || $activeEncounter['weight_kg'] !== null || $activeEncounter['temperature_c'] !== null
        || $activeEncounter['heart_rate_bpm'] !== null || $activeEncounter['respiratory_rate_rpm'] !== null
        || trim((string)($activeEncounter['presenting_complaint'] ?? '')) !== '';
}

$hasSection02 = $isLegacy034
    ? (trim((string)($rec['physical_notes'] ?? '')) !== '' || trim((string)($rec['soap_objective'] ?? '')) !== '')
    : ($activeEncounter !== null && trim((string)($activeEncounter['vet_exam_findings'] ?? '')) !== '');

$hasSection03 = $assessmentTabs !== []
    || trim((string)($rec['declined_diagnostics_notes'] ?? '')) !== ''
    || ($isLegacy034 && (trim((string)($rec['soap_assessment'] ?? '')) !== '' || trim((string)($rec['soap_plan'] ?? '')) !== ''));

$hasSection04 = $treatments !== [];
$hasSection05 = $diagnostics !== [];

$hasDischarge = trim((string)($rec['home_care_instructions'] ?? '')) !== ''
    || trim((string)($rec['warning_signs'] ?? '')) !== ''
    || trim((string)($rec['follow_up_instructions'] ?? '')) !== ''
    || !empty($rec['recommended_follow_up_date']);
$hasSection06 = $hasDischarge || $prescriptions !== [];

// Group external referral tests for Digital Referral Slip
$referralGroups = [];
foreach ($diagnostics as $d) {
    if ((string)($d['testing_location'] ?? 'IN_HOUSE') === 'EXTERNAL_REFERRAL') {
        $code = trim((string)($d['referral_reference_code'] ?? 'REFERRAL'));
        $referralGroups[$code][] = $d;
    }
}
?>
<link rel="stylesheet" href="/assets/css/vetclinic_clinical.css">
<section class="vc-shell">
  <!-- Header -->
  <header class="vc-card vc-head">
    <div>
      <a href="/pets/<?= (int)$rec['pet_id'] ?>/consultations" class="vc-muted" style="text-decoration:none;">&larr; Back to <?= e($rec['pet_name']) ?>'s Medical History</a>
      <div style="display:flex;align-items:center;gap:0.6rem;flex-wrap:wrap;margin-top:0.35rem;">
        <h1 style="margin:0;"><?= e($rec['record_number']) ?></h1>
        <span class="vc-badge <?= $statusBadgeCls ?>"><?= e($statusLabel) ?></span>
      </div>
      <p class="vc-muted" style="margin:0.35rem 0 0;">
        Patient: <strong><?= e($rec['pet_name']) ?></strong> (<?= e($rec['species']) ?><?= !empty($rec['breed']) ? ' · ' . e($rec['breed']) : '' ?>)
        · Date: <strong><?= e($rec['header_display_formatted']) ?></strong> (<?= e($tz) ?>)
      </p>
      <?php if (!empty($rec['attending_name'])): ?>
        <p class="vc-muted" style="margin:0.2rem 0 0;">Attending Veterinarian: <strong><?= e($rec['attending_name']) ?></strong></p>
      <?php endif; ?>
    </div>

    <?php if ($canPrintDischarge): ?>
      <div>
        <a href="/customer/consultations/<?= $recordId ?>/discharge-summary" target="_blank" rel="noopener" class="vc-btn vc-btn-primary">
          Print / Save Digital Rx &amp; Discharge
        </a>
      </div>
    <?php endif; ?>
  </header>

  <!-- Read-Only Chrome-Style Date Tabs (Never renders + button) -->
  <?php if (!$isLegacy034 && $visibleEncounters !== []): ?>
    <div class="vc-tabs-bar" role="tablist" aria-label="Visit dates">
      <?php if (count($visibleEncounters) === 1): ?>
        <span class="vc-tab is-active" role="tab" aria-selected="true"><?= e($visibleEncounters[0]['tab_label']) ?></span>
      <?php else: ?>
        <?php foreach ($visibleEncounters as $enc):
          $eId = (int)$enc['encounter_id'];
          $isCurrent = ($eId === $activeEncId);
        ?>
          <a
            href="/customer/consultations/<?= $recordId ?>?encounter_id=<?= $eId ?>"
            class="vc-tab <?= $isCurrent ? 'is-active' : '' ?>"
            role="tab"
            aria-selected="<?= $isCurrent ? 'true' : 'false' ?>"
          >
            <?= e($enc['tab_label']) ?>
          </a>
        <?php endforeach; ?>
      <?php endif; ?>
    </div>
  <?php endif; ?>

  <!-- SECTION 01: INITIAL ASSESSMENT (omitted if empty) -->
  <?php if ($hasSection01): ?>
    <article class="vc-card" id="section-01">
      <div class="vc-section-head">
        <h2 class="vc-section-title">01 · Initial Assessment &amp; Vitals</h2>
      </div>
      <?php if ($isLegacy034): ?>
        <div class="vc-grid-4">
          <?php if ($rec['weight_kg'] !== null): ?><div><strong>Weight:</strong> <?= e($rec['weight_kg']) ?> kg</div><?php endif; ?>
          <?php if ($rec['temperature_c'] !== null): ?><div><strong>Temperature:</strong> <?= e($rec['temperature_c']) ?> °C</div><?php endif; ?>
          <?php if ($rec['heart_rate_bpm'] !== null): ?><div><strong>Heart Rate:</strong> <?= e($rec['heart_rate_bpm']) ?> bpm</div><?php endif; ?>
          <?php if ($rec['respiratory_rate_rpm'] !== null): ?><div><strong>Resp. Rate:</strong> <?= e($rec['respiratory_rate_rpm']) ?> rpm</div><?php endif; ?>
        </div>
        <?php if (!empty($rec['chief_complaint'])): ?>
          <p style="margin-top:0.75rem;"><strong>Presenting Concern:</strong> <?= e($rec['chief_complaint']) ?></p>
        <?php endif; ?>
        <?php if (!empty($rec['soap_subjective'])): ?>
          <p><strong>History:</strong> <?= nl2br(e($rec['soap_subjective'])) ?></p>
        <?php endif; ?>
      <?php elseif ($activeEncounter !== null): ?>
        <div class="vc-grid-4">
          <?php if ($activeEncounter['weight_kg'] !== null): ?><div><strong>Weight:</strong> <?= e($activeEncounter['weight_kg']) ?> kg</div><?php endif; ?>
          <?php if ($activeEncounter['temperature_c'] !== null): ?><div><strong>Temperature:</strong> <?= e($activeEncounter['temperature_c']) ?> °C</div><?php endif; ?>
          <?php if ($activeEncounter['heart_rate_bpm'] !== null): ?><div><strong>Heart Rate:</strong> <?= e($activeEncounter['heart_rate_bpm']) ?> bpm</div><?php endif; ?>
          <?php if ($activeEncounter['respiratory_rate_rpm'] !== null): ?><div><strong>Resp. Rate:</strong> <?= e($activeEncounter['respiratory_rate_rpm']) ?> rpm</div><?php endif; ?>
        </div>
        <?php if (!empty($activeEncounter['presenting_complaint'])): ?>
          <p style="margin-top:0.75rem;"><strong>Presenting Complaint:</strong> <?= nl2br(e($activeEncounter['presenting_complaint'])) ?></p>
        <?php endif; ?>
        <?php if (!empty($activeEncounter['symptom_onset'])): ?>
          <p><strong>Symptom Onset:</strong> <?= e($activeEncounter['symptom_onset']) ?></p>
        <?php endif; ?>
      <?php endif; ?>
    </article>
  <?php endif; ?>

  <!-- SECTION 02: VETERINARY EXAMINATION (omitted if empty) -->
  <?php if ($hasSection02): ?>
    <article class="vc-card" id="section-02">
      <div class="vc-section-head">
        <h2 class="vc-section-title">02 · Veterinary Examination</h2>
      </div>
      <?php if ($isLegacy034): ?>
        <?php if (!empty($rec['soap_objective'])): ?><p><?= nl2br(e($rec['soap_objective'])) ?></p><?php endif; ?>
        <?php if (!empty($rec['physical_notes'])): ?><p><?= nl2br(e($rec['physical_notes'])) ?></p><?php endif; ?>
      <?php elseif ($activeEncounter !== null): ?>
        <p><?= nl2br(e($activeEncounter['vet_exam_findings'])) ?></p>
        <?php if (!empty($activeEncounter['examined_by_name'])): ?>
          <p class="vc-muted">Examined by <?= e($activeEncounter['examined_by_name']) ?><?= !empty($activeEncounter['examined_at']) ? ' · ' . e(VetClinicalSettingsService::formatForClinic((string)$activeEncounter['examined_at'], $tz)) : '' ?></p>
        <?php endif; ?>
      <?php endif; ?>
    </article>
  <?php endif; ?>

  <!-- SECTION 03: CLINICAL ASSESSMENT & CARE PLAN (omitted if empty) -->
  <?php if ($hasSection03): ?>
    <article class="vc-card" id="section-03">
      <div class="vc-section-head">
        <h2 class="vc-section-title">03 · Clinical Assessment &amp; Care Plan</h2>
        <span class="vc-badge vc-badge-info"><?= e(ucfirst(strtolower((string)$rec['assessment_stage']))) ?></span>
      </div>
      <?php if ($isLegacy034): ?>
        <?php if (!empty($rec['soap_assessment'])): ?><p><strong>Assessment:</strong> <?= nl2br(e($rec['soap_assessment'])) ?></p><?php endif; ?>
        <?php if (!empty($rec['soap_plan'])): ?><p><strong>Care Plan:</strong> <?= nl2br(e($rec['soap_plan'])) ?></p><?php endif; ?>
      <?php endif; ?>
      <?php foreach ($assessmentTabs as $tab):
        $ed = $tab['snapshot']['event_details'] ?? [];
      ?>
        <div class="vc-subblock" style="margin-top:0.5rem;">
          <span class="vc-badge"><?= e($tab['assessment_stage'] ?? 'PRELIMINARY') ?></span>
          <span class="vc-muted"> · <?= e(VetClinicalSettingsService::formatForClinic((string)($ed['recorded_at_utc'] ?? $tab['created_at']), $tz)) ?></span>
          <?php if (!empty($ed['diagnosis_or_assessment'])): ?>
            <p style="margin:0.4rem 0 0.2rem;"><strong>Assessment:</strong> <?= nl2br(e($ed['diagnosis_or_assessment'])) ?></p>
          <?php endif; ?>
          <?php if (!empty($ed['care_plan'])): ?>
            <p style="margin:0;"><strong>Care Plan:</strong> <?= nl2br(e($ed['care_plan'])) ?></p>
          <?php endif; ?>
        </div>
      <?php endforeach; ?>
      <?php if (!empty($rec['declined_diagnostics_notes'])): ?>
        <p class="vc-muted" style="margin-top:0.75rem;"><strong>Declined Diagnostics Noted:</strong> <?= nl2br(e($rec['declined_diagnostics_notes'])) ?></p>
      <?php endif; ?>
    </article>
  <?php endif; ?>

  <!-- SECTION 04: IN-CLINIC TREATMENTS (omitted if empty) -->
  <?php if ($hasSection04): ?>
    <article class="vc-card" id="section-04">
      <div class="vc-section-head">
        <h2 class="vc-section-title">04 · In-Clinic Treatments &amp; Medications</h2>
      </div>
      <div class="vc-table-wrap">
        <table class="vc-table">
          <thead>
            <tr>
              <th>Treatment</th>
              <th>Details / Route</th>
              <th>Date (<?= e($tz) ?>)</th>
            </tr>
          </thead>
          <tbody>
            <?php foreach ($treatments as $t): ?>
              <tr>
                <td><strong><?= e($t['treatment_name']) ?></strong></td>
                <td><?= e($t['dosage_or_details'] ?? '—') ?><?= !empty($t['route']) ? ' · ' . e($t['route']) : '' ?></td>
                <td class="vc-muted"><?= e(VetClinicalSettingsService::formatForClinic($t['administered_at'] ?? null, $tz)) ?></td>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    </article>
  <?php endif; ?>

  <!-- SECTION 05: DIAGNOSTIC TESTS & RESULTS (omitted if empty) -->
  <?php if ($hasSection05): ?>
    <article class="vc-card" id="section-05">
      <div class="vc-section-head">
        <h2 class="vc-section-title">05 · Diagnostic Tests &amp; Results</h2>
      </div>

      <!-- Digital Referral Slip (always shown for ordered external tests) -->
      <?php if ($referralGroups !== []): ?>
        <div class="vc-referral-slip">
          <strong>Digital Laboratory Referral Slip</strong>
          <div class="vc-muted">
            Customer ID: #<?= (int)$rec['customer_id'] ?> · Patient: <?= e($rec['pet_name']) ?>
            <?php if (!empty($settings['vet_lab_receiving_email'])): ?>
              · Clinic Receiving Email: <strong><?= e($settings['vet_lab_receiving_email']) ?></strong>
            <?php endif; ?>
          </div>
          <?php foreach ($referralGroups as $refCode => $gTests): $first = $gTests[0]; ?>
            <div style="margin-top:0.5rem;">
              <strong>Referral Code: <?= e($refCode) ?></strong>
              <?php if (!empty($first['suggested_facility_name'])): ?>
                — <?= e($first['suggested_facility_name']) ?><?= !empty($first['suggested_facility_address']) ? ' (' . e($first['suggested_facility_address']) . ')' : '' ?>
              <?php endif; ?>
              <?php if (!empty($first['prep_instructions'])): ?>
                <div class="vc-muted">Preparation: <?= e($first['prep_instructions']) ?></div>
              <?php endif; ?>
              <div class="vc-muted">Ordered Tests: <?= e(implode(', ', array_column($gTests, 'test_name'))) ?></div>
            </div>
          <?php endforeach; ?>
        </div>
      <?php endif; ?>

      <div class="vc-table-wrap">
        <table class="vc-table">
          <thead>
            <tr>
              <th>Test</th>
              <th>Status</th>
              <th>Report &amp; Veterinarian Interpretation</th>
            </tr>
          </thead>
          <tbody>
            <?php foreach ($diagnostics as $diag):
              $dStatus = (string)$diag['status'];
              $isCompleted = ($dStatus === 'COMPLETED');
            ?>
              <tr>
                <td>
                  <strong><?= e($diag['test_name']) ?></strong>
                  <div class="vc-muted"><?= e($diag['testing_location'] === 'EXTERNAL_REFERRAL' ? 'External Lab Referral' : 'In-House') ?></div>
                </td>
                <td>
                  <span class="vc-badge <?= $isCompleted ? 'vc-badge-ok' : 'vc-badge-warn' ?>">
                    <?= $isCompleted ? 'Interpreted' : 'Awaiting Vet Review' ?>
                  </span>
                </td>
                <td>
                  <?php if ($isCompleted): ?>
                    <?php if (!empty($diag['clinical_interpretation'])): ?>
                      <div><?= nl2br(e($diag['clinical_interpretation'])) ?></div>
                    <?php endif; ?>
                    <?php if (!empty($diag['report_files'])): ?>
                      <div style="margin-top:0.4rem;">
                        <?php foreach ($diag['report_files'] as $rf): ?>
                          <a href="/vet/clinical/reports/<?= (int)$rf['report_file_id'] ?>/download" target="_blank" rel="noopener" class="vc-btn vc-btn-secondary vc-btn-sm">
                            Download <?= e($rf['original_filename']) ?>
                          </a>
                        <?php endforeach; ?>
                      </div>
                    <?php endif; ?>
                  <?php else: ?>
                    <span class="vc-muted">Results and report downloads will appear here once reviewed by your Veterinarian.</span>
                  <?php endif; ?>
                </td>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    </article>
  <?php endif; ?>

  <!-- SECTION 06: PRESCRIPTIONS & DISCHARGE INSTRUCTIONS (omitted if empty) -->
  <?php if ($hasSection06): ?>
    <article class="vc-card" id="section-06">
      <div class="vc-section-head">
        <h2 class="vc-section-title">06 · Prescriptions &amp; Discharge Instructions</h2>
        <?php if ($canPrintDischarge): ?>
          <a href="/customer/consultations/<?= $recordId ?>/discharge-summary" target="_blank" rel="noopener" class="vc-btn vc-btn-secondary vc-btn-sm">Printable Sheet</a>
        <?php endif; ?>
      </div>

      <?php if ($hasDischarge): ?>
        <?php if (!empty($rec['home_care_instructions'])): ?>
          <p><strong>Home Care Instructions:</strong><br><?= nl2br(e($rec['home_care_instructions'])) ?></p>
        <?php endif; ?>
        <?php if (!empty($rec['warning_signs'])): ?>
          <p><strong>Warning Signs (Seek Immediate Care):</strong><br><?= nl2br(e($rec['warning_signs'])) ?></p>
        <?php endif; ?>
        <?php if (!empty($rec['follow_up_instructions']) || !empty($rec['recommended_follow_up_date'])): ?>
          <p>
            <strong>Follow-Up:</strong>
            <?= nl2br(e($rec['follow_up_instructions'] ?? '')) ?>
            <?= !empty($rec['recommended_follow_up_date']) ? ' · Recommended Date: ' . e($rec['recommended_follow_up_date']) : '' ?>
          </p>
        <?php endif; ?>
      <?php endif; ?>

      <?php if ($prescriptions !== []): ?>
        <div class="vc-table-wrap" style="margin-top:0.75rem;">
          <table class="vc-table">
            <thead>
              <tr>
                <th>Medication</th>
                <th>Directions</th>
                <th>Collection</th>
              </tr>
            </thead>
            <tbody>
              <?php foreach ($prescriptions as $rx): ?>
                <tr>
                  <td>
                    <strong><?= e($rx['medication_name']) ?></strong>
                    <?= !empty($rx['strength']) ? ' (' . e($rx['strength']) . ')' : '' ?>
                    <div class="vc-muted"><?= e($rx['prescription_number']) ?></div>
                    <?php if (strtoupper((string)($rx['rx_status'] ?? 'ACTIVE')) === 'COMPLETED'): ?>
                      <span class="vc-badge">Completed</span>
                    <?php endif; ?>
                    <?php if (!empty($rx['is_clinic_pickup_only'])): ?>
                      <span class="vc-badge vc-badge-warn">Clinic Pickup Only</span>
                    <?php endif; ?>
                  </td>
                  <td>
                    <?= e($rx['dosage']) ?> · <?= e($rx['route']) ?> · <?= e($rx['frequency']) ?> · <?= e($rx['duration']) ?>
                    <div class="vc-muted"><?= nl2br(e($rx['instructions'])) ?></div>
                  </td>
                  <td>
                    <span class="vc-badge <?= $rx['collection_status'] === 'COLLECTED' ? 'vc-badge-ok' : 'vc-badge-info' ?>">
                      <?= e(str_replace('_', ' ', (string)$rx['collection_status'])) ?>
                    </span>
                  </td>
                </tr>
              <?php endforeach; ?>
            </tbody>
          </table>
        </div>
      <?php endif; ?>
    </article>
  <?php endif; ?>

  <!-- POST-FINALIZATION ADDENDA (omitted if empty) -->
  <?php if ($addenda !== []): ?>
    <article class="vc-card" id="addenda">
      <div class="vc-section-head">
        <h2 class="vc-section-title">Additional Clinical Notes (Post-Finalization Addenda)</h2>
      </div>
      <?php foreach ($addenda as $add): $ed = $add['snapshot']['event_details'] ?? []; ?>
        <div class="vc-subblock" style="margin-top:0.5rem;">
          <strong><?= e($add['revision_reason']) ?></strong>
          <?php if (!empty($ed['addendum_notes'])): ?>
            <p><?= nl2br(e($ed['addendum_notes'])) ?></p>
          <?php endif; ?>
          <div class="vc-muted"><?= e($add['actor_name']) ?> · <?= e(VetClinicalSettingsService::formatForClinic((string)($ed['recorded_at_utc'] ?? $add['created_at']), $tz)) ?></div>
        </div>
      <?php endforeach; ?>
    </article>
  <?php endif; ?>
</section>
