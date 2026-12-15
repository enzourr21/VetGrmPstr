<?php
/** @var array $detail */
/** @var array|null $branch */
/** @var array $visibleEncounters */
/** @var array|null $activeEncounter */
/** @var bool $canPrintDischarge */

use App\Services\VetClinicalSettingsService;

$rec = $detail['record'];
$settings = $detail['settings'];
$branch = $branch ?? null;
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

$isNurseProc = in_array($status, ['FINALIZED', 'REVISED'], true) && ((string)($rec['finalization_type'] ?? '') === \App\Services\VetClinicalWorkflowService::FINALIZATION_TYPE_NURSE_PROCEDURE);
[$statusLabel, $statusBadgeCls] = match (true) {
    $isNurseProc => ['Completed · Nurse Procedure', 'vc-badge-ok'],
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
    || !empty($rec['recommended_follow_up_date'])
    || !empty($rec['revisit_required']);
$hasSection06 = $hasDischarge || $prescriptions !== [];
$hasAnyDocument = $hasSection01 || $hasSection02 || $hasSection05 || $hasSection04 || $hasSection06;

// Group external referral tests by Facility & Address for Digital Referral Slip
$referralGroups = [];
foreach ($diagnostics as $d) {
    if ((string)($d['testing_location'] ?? 'IN_HOUSE') === 'EXTERNAL_REFERRAL' && strtoupper((string)($d['status'] ?? '')) !== 'CANCELLED') {
        $facLabel = trim((string)($d['suggested_facility_name'] ?? ''));
        if (!empty($d['suggested_facility_address'])) {
            $facLabel = $facLabel !== '' ? ($facLabel . ' (' . trim((string)$d['suggested_facility_address']) . ')') : trim((string)$d['suggested_facility_address']);
        }
        $grpKey = $facLabel !== '' ? $facLabel : 'External Laboratory';
        $referralGroups[$grpKey][] = $d;
    }
}

// Helper for accordion subtitle ("Clinician Name · Clinic-Timezone Time")
$buildDocSubtitle = static function (?string $clinicianName, ?string $utcTimestamp, string $fallbackLabel) use ($tz): string {
    $parts = [];
    if ($clinicianName !== null && trim($clinicianName) !== '') {
        $parts[] = trim($clinicianName);
    }
    if ($utcTimestamp !== null && trim($utcTimestamp) !== '') {
        $formatted = VetClinicalSettingsService::formatForClinic($utcTimestamp, $tz, 'M j, g:i A');
        if ($formatted !== '' && $formatted !== '—') {
            $parts[] = $formatted;
        }
    }
    return $parts !== [] ? implode(' · ', $parts) : $fallbackLabel;
};

// Build subtitles per document row
$sec01Subtitle = $isLegacy034
    ? $buildDocSubtitle($rec['attending_name'] ?? null, $rec['header_display_at'] ?? null, 'Recorded vitals and history')
    : $buildDocSubtitle(
        $activeEncounter['intake_by_name'] ?? ($rec['attending_name'] ?? null),
        $activeEncounter['intake_completed_at'] ?? ($activeEncounter['encounter_started_at'] ?? null),
        'Initial vitals and intake'
    );

$sec02Subtitle = $isLegacy034
    ? $buildDocSubtitle($rec['attending_name'] ?? null, $rec['header_display_at'] ?? null, 'Physical examination notes')
    : $buildDocSubtitle(
        $activeEncounter['examined_by_name'] ?? ($rec['attending_name'] ?? null),
        $activeEncounter['examined_at'] ?? ($activeEncounter['encounter_started_at'] ?? null),
        'Veterinary examination'
    );

$latestDiag = $diagnostics !== [] ? $diagnostics[count($diagnostics) - 1] : null;
$sec05Subtitle = $latestDiag !== null
    ? $buildDocSubtitle(
        $latestDiag['reviewed_by_name'] ?? ($latestDiag['ordered_by_name'] ?? ($rec['attending_name'] ?? null)),
        $latestDiag['reviewed_at'] ?? ($latestDiag['ordered_at'] ?? null),
        count($diagnostics) . ' diagnostic ' . (count($diagnostics) === 1 ? 'test' : 'tests')
    )
    : 'Laboratory & diagnostic results';

$latestTreatment = $treatments !== [] ? $treatments[count($treatments) - 1] : null;
$sec04Subtitle = $latestTreatment !== null
    ? $buildDocSubtitle(
        $latestTreatment['administered_by_name'] ?? ($rec['attending_name'] ?? null),
        $latestTreatment['administered_at'] ?? null,
        count($treatments) . ' recorded ' . (count($treatments) === 1 ? 'treatment' : 'treatments')
    )
    : 'In-clinic treatments';

$issuedAtUtc = $rec['finalized_at'] ?? $rec['discharge_issued_at'] ?? $rec['header_display_at'];
$finalizedByRole = !empty($rec['finalized_by_role'])
    ? (string)$rec['finalized_by_role']
    : (((string)($rec['finalization_type'] ?? '')) === 'NURSE_PROCEDURE' ? 'Vet Nurse' : 'Veterinarian');
$vetName = $rec['finalized_by_name'] ?? $rec['discharge_issued_by_name'] ?? $rec['attending_name'] ?? 'Attending Veterinarian';
$vetTitle = !empty($rec['finalized_by_name'])
    ? $finalizedByRole
    : ($rec['attending_position'] ?? 'Licensed Veterinarian (DVM)');
$sec06Subtitle = $buildDocSubtitle(
    $rec['discharge_issued_by_name'] ?? ($rec['attending_name'] ?? null),
    $rec['discharge_issued_at'] ?? ($rec['finalized_at'] ?? ($prescriptions[0]['issued_at'] ?? null)),
    'Home care & prescriptions'
);

// Assessment stage badge styling & latest assessment
$latestAssessmentTab = $assessmentTabs !== [] ? $assessmentTabs[count($assessmentTabs) - 1] : null;
$stageRaw = strtoupper((string)($latestAssessmentTab['assessment_stage'] ?? ($rec['assessment_stage'] ?? 'PRELIMINARY')));
[$stageLabel, $stageBadgeCls] = match ($stageRaw) {
    'CONFIRMED' => ['Confirmed', 'vc-badge-ok'],
    'INTERIM' => ['Interim', 'vc-badge-warn'],
    default => ['Preliminary', 'vc-badge-info'],
};
?>
<link rel="stylesheet" href="/assets/css/vetclinic_clinical.css?v=<?= file_exists(APP_ROOT . '/public/assets/css/vetclinic_clinical.css') ? filemtime(APP_ROOT . '/public/assets/css/vetclinic_clinical.css') : time() ?>">
<section class="vc-shell">
  <!-- Header -->
  <header class="vc-card vc-consult-head">
    <div class="vc-consult-head-top">
      <div>
        <a href="/pets/<?= (int)$rec['pet_id'] ?>/consultations" class="vc-back-link">&larr; Back to <?= e($rec['pet_name']) ?>'s Medical History</a>
        <div class="vc-consult-title-row">
          <h1><?= e($rec['record_number']) ?></h1>
          <span class="vc-badge <?= $statusBadgeCls ?>"><?= e($statusLabel) ?></span>
        </div>
      </div>

      <?php if ($canPrintDischarge):
        $hasPrescriptions = ($prescriptions !== []);
        $docDownloadLabel = $hasPrescriptions ? 'Medical Record/Digital Rx' : 'Medical Record';
      ?>
        <div class="vc-consult-head-actions">
          <button
            type="button"
            class="vc-btn vc-btn-primary"
            id="vc-open-digital-rx-btn"
            aria-haspopup="dialog"
            aria-controls="vc-digital-rx-modal"
          >
            <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
              <path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/>
              <polyline points="7 10 12 15 17 10"/>
              <line x1="12" y1="15" x2="12" y2="3"/>
            </svg>
            <?= e($docDownloadLabel) ?>
          </button>
        </div>
      <?php endif; ?>
    </div>

    <dl class="vc-meta-strip">
      <div class="vc-meta-cell">
        <dt>Patient</dt>
        <dd>
          <strong><?= e($rec['pet_name']) ?></strong>
          <span class="vc-meta-sub"><?= e($rec['species']) ?><?= !empty($rec['breed']) ? ' · ' . e($rec['breed']) : '' ?></span>
        </dd>
      </div>
      <div class="vc-meta-cell">
        <dt>Consultation Date</dt>
        <dd>
          <strong><?= e($rec['header_display_formatted']) ?></strong>
          <span class="vc-meta-sub"><?= e($tz) ?></span>
        </dd>
      </div>
      <?php if (!empty($rec['attending_name'])): ?>
        <div class="vc-meta-cell">
          <dt>Attending Veterinarian</dt>
          <dd><strong><?= e($rec['attending_name']) ?></strong></dd>
        </div>
      <?php endif; ?>
    </dl>
  </header>

  <!-- Read-Only Chrome-Style Date Tabs (Never renders + button) -->
  <?php if (!$isLegacy034 && $visibleEncounters !== []): ?>
    <div class="vc-tabs-bar vc-tabs-bar--flush" role="tablist" aria-label="Visit dates">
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

  <?php $staggerIndex = 0; ?>

  <!-- SINGLE TOP BLOCK: CLINICAL ASSESSMENT -->
  <?php if ($hasSection03):
    $latestEd = $latestAssessmentTab !== null ? ($latestAssessmentTab['snapshot']['event_details'] ?? []) : [];
    $assessmentText = $latestAssessmentTab !== null
        ? trim((string)($latestEd['diagnosis_or_assessment'] ?? ''))
        : ($isLegacy034 ? trim((string)($rec['soap_assessment'] ?? '')) : '');
    $carePlanText = $latestAssessmentTab !== null
        ? trim((string)($latestEd['care_plan'] ?? ''))
        : ($isLegacy034 ? trim((string)($rec['soap_plan'] ?? '')) : '');
    $assessmentPaneCount = ($assessmentText !== '' ? 1 : 0) + ($carePlanText !== '' ? 1 : 0);
  ?>
    <article class="vc-card vc-assessment-card vc-stagger-enter" id="section-03" style="--stagger-index: <?= $staggerIndex++ ?>;">
      <div class="vc-section-head">
        <h2 class="vc-section-title">Clinical Assessment</h2>
        <div class="vc-assessment-head-meta">
          <?php if ($latestAssessmentTab !== null): ?>
            <span class="vc-muted">
              Updated <?= e(VetClinicalSettingsService::formatForClinic((string)($latestEd['recorded_at_utc'] ?? $latestAssessmentTab['created_at']), $tz)) ?><?= !empty($latestAssessmentTab['actor_name']) ? ' · ' . e($latestAssessmentTab['actor_name']) : '' ?>
            </span>
          <?php endif; ?>
          <span class="vc-badge <?= $stageBadgeCls ?>"><?= e($stageLabel) ?></span>
        </div>
      </div>

      <div class="vc-assessment-body">
        <?php if ($assessmentPaneCount > 0): ?>
          <div class="vc-assessment-grid <?= $assessmentPaneCount === 1 ? 'vc-assessment-grid--single' : '' ?>">
            <?php if ($assessmentText !== ''): ?>
              <div class="vc-assessment-pane">
                <div class="vc-assessment-label">Assessment</div>
                <p class="vc-assessment-text"><?= nl2br(e($assessmentText)) ?></p>
              </div>
            <?php endif; ?>
            <?php if ($carePlanText !== ''): ?>
              <div class="vc-assessment-pane">
                <div class="vc-assessment-label">Care Plan</div>
                <p class="vc-assessment-text"><?= nl2br(e($carePlanText)) ?></p>
              </div>
            <?php endif; ?>
          </div>
        <?php endif; ?>

        <?php if (!empty($rec['declined_diagnostics_notes'])): ?>
          <div class="vc-assessment-note">
            <strong>Declined Diagnostics Noted:</strong> <?= nl2br(e($rec['declined_diagnostics_notes'])) ?>
          </div>
        <?php endif; ?>
      </div>
    </article>
  <?php endif; ?>

  <!-- MEDICAL DOCUMENTS — Collapsed-by-Default Smooth Inline Accordions -->
  <?php if ($hasAnyDocument): ?>
    <section class="vc-docs-section" aria-label="Medical Documents">
      <h2 class="vc-docs-heading vc-stagger-enter" style="--stagger-index: <?= $staggerIndex ?>;">Medical Documents</h2>
      <div class="vc-acc-list">

        <!-- SECTION 01: INITIAL ASSESSMENT (omitted if DRAFT or empty) -->
        <?php if ($hasSection01): ?>
          <article class="vc-acc-item vc-stagger-enter" id="section-01" style="--stagger-index: <?= $staggerIndex++ ?>;">
            <button
              type="button"
              class="vc-acc-trigger"
              aria-expanded="false"
              aria-controls="section-01-panel"
            >
              <span class="vc-acc-left">
                <span class="vc-acc-icon" aria-hidden="true">
                  <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                    <path d="M9 11l3 3L22 4"/><path d="M21 12v7a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h11"/>
                  </svg>
                </span>
                <span class="vc-acc-meta">
                  <span class="vc-acc-title">Initial Assessment</span>
                  <span class="vc-acc-subtitle"><?= e($sec01Subtitle) ?></span>
                </span>
              </span>
              <span class="vc-acc-chevron" aria-hidden="true">
                <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><polyline points="9 18 15 12 9 6"/></svg>
              </span>
            </button>
            <div class="vc-acc-panel" id="section-01-panel" aria-hidden="true">
              <div class="vc-acc-panel-inner">
                <div class="vc-acc-content">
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
                </div>
              </div>
            </div>
          </article>
        <?php endif; ?>

        <!-- SECTION 02: VETERINARY EXAMINATION (omitted if empty) -->
        <?php if ($hasSection02): ?>
          <article class="vc-acc-item vc-stagger-enter" id="section-02" style="--stagger-index: <?= $staggerIndex++ ?>;">
            <button
              type="button"
              class="vc-acc-trigger"
              aria-expanded="false"
              aria-controls="section-02-panel"
            >
              <span class="vc-acc-left">
                <span class="vc-acc-icon" aria-hidden="true">
                  <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                    <path d="M4.8 2.3A.3.3 0 1 0 5 2H4a2 2 0 0 0-2 2v5a6 6 0 0 0 6 6v0a6 6 0 0 0 6-6V4a2 2 0 0 0-2-2h-1a.2.2 0 1 0 .3.3"/>
                    <path d="M8 15v1a6 6 0 0 0 6 6v0a6 6 0 0 0 6-6v-4"/><circle cx="20" cy="10" r="2"/>
                  </svg>
                </span>
                <span class="vc-acc-meta">
                  <span class="vc-acc-title">Veterinary Examination</span>
                  <span class="vc-acc-subtitle"><?= e($sec02Subtitle) ?></span>
                </span>
              </span>
              <span class="vc-acc-chevron" aria-hidden="true">
                <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><polyline points="9 18 15 12 9 6"/></svg>
              </span>
            </button>
            <div class="vc-acc-panel" id="section-02-panel" aria-hidden="true">
              <div class="vc-acc-panel-inner">
                <div class="vc-acc-content">
                  <?php if ($isLegacy034): ?>
                    <?php if (!empty($rec['soap_objective'])): ?><p style="margin-top:0;"><?= nl2br(e($rec['soap_objective'])) ?></p><?php endif; ?>
                    <?php if (!empty($rec['physical_notes'])): ?><p style="margin-bottom:0;"><?= nl2br(e($rec['physical_notes'])) ?></p><?php endif; ?>
                  <?php elseif ($activeEncounter !== null): ?>
                    <p style="margin-top:0;"><?= nl2br(e($activeEncounter['vet_exam_findings'])) ?></p>
                    <?php if (!empty($activeEncounter['examined_by_name'])): ?>
                      <p class="vc-muted" style="margin-bottom:0;">Examined by <?= e($activeEncounter['examined_by_name']) ?><?= !empty($activeEncounter['examined_at']) ? ' · ' . e(VetClinicalSettingsService::formatForClinic((string)$activeEncounter['examined_at'], $tz)) : '' ?></p>
                    <?php endif; ?>
                  <?php endif; ?>
                </div>
              </div>
            </div>
          </article>
        <?php endif; ?>

        <!-- SECTION 05: DIAGNOSTIC RESULTS (omitted if empty) -->
        <?php if ($hasSection05): ?>
          <article class="vc-acc-item vc-stagger-enter" id="section-05" style="--stagger-index: <?= $staggerIndex++ ?>;">
            <button
              type="button"
              class="vc-acc-trigger"
              aria-expanded="false"
              aria-controls="section-05-panel"
            >
              <span class="vc-acc-left">
                <span class="vc-acc-icon" aria-hidden="true">
                  <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                    <path d="M9 3h6"/><path d="M10 3v6.5L5.5 18A2 2 0 0 0 7.2 21h9.6a2 2 0 0 0 1.7-3L14 9.5V3"/>
                  </svg>
                </span>
                <span class="vc-acc-meta">
                  <span class="vc-acc-title">Diagnostic Results</span>
                  <span class="vc-acc-subtitle"><?= e($sec05Subtitle) ?></span>
                </span>
              </span>
              <span class="vc-acc-chevron" aria-hidden="true">
                <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><polyline points="9 18 15 12 9 6"/></svg>
              </span>
            </button>
            <div class="vc-acc-panel" id="section-05-panel" aria-hidden="true">
              <div class="vc-acc-panel-inner">
                <div class="vc-acc-content">
                  <!-- Digital Referral Slip (always shown for ordered external tests) -->
                  <?php if ($referralGroups !== []): ?>
                    <div class="vc-referral-slip" style="margin-top:0;">
                      <strong>Digital Laboratory Referral Slip</strong>
                      <div class="vc-muted">
                        Customer ID: #<?= (int)$rec['customer_id'] ?> · Patient: <?= e($rec['pet_name']) ?>
                        <?php if (!empty($settings['vet_lab_receiving_email'])): ?>
                          · Clinic Receiving Email: <strong><?= e($settings['vet_lab_receiving_email']) ?></strong>
                        <?php endif; ?>
                      </div>
                      <?php foreach ($referralGroups as $facLabel => $gTests): $first = $gTests[0]; ?>
                        <div style="margin-top:0.5rem;">
                          <strong><?= e($facLabel) ?></strong>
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
                </div>
              </div>
            </div>
          </article>
        <?php endif; ?>

        <!-- SECTION 04: TREATMENT AND MEDICATION (omitted if empty) -->
        <?php if ($hasSection04): ?>
          <article class="vc-acc-item vc-stagger-enter" id="section-04" style="--stagger-index: <?= $staggerIndex++ ?>;">
            <button
              type="button"
              class="vc-acc-trigger"
              aria-expanded="false"
              aria-controls="section-04-panel"
            >
              <span class="vc-acc-left">
                <span class="vc-acc-icon" aria-hidden="true">
                  <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                    <path d="m10.5 20.5 10-10a4.95 4.95 0 1 0-7-7l-10 10a4.95 4.95 0 1 0 7 7Z"/><path d="m8.5 8.5 7 7"/>
                  </svg>
                </span>
                <span class="vc-acc-meta">
                  <span class="vc-acc-title">Treatment and Medication</span>
                  <span class="vc-acc-subtitle"><?= e($sec04Subtitle) ?></span>
                </span>
              </span>
              <span class="vc-acc-chevron" aria-hidden="true">
                <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><polyline points="9 18 15 12 9 6"/></svg>
              </span>
            </button>
            <div class="vc-acc-panel" id="section-04-panel" aria-hidden="true">
              <div class="vc-acc-panel-inner">
                <div class="vc-acc-content">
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
                </div>
              </div>
            </div>
          </article>
        <?php endif; ?>

        <!-- SECTION 06: DISCHARGE INSTRUCTIONS (omitted if no discharge and no visible prescriptions) -->
        <?php if ($hasSection06): ?>
          <article class="vc-acc-item vc-stagger-enter" id="section-06" style="--stagger-index: <?= $staggerIndex++ ?>;">
            <button
              type="button"
              class="vc-acc-trigger"
              aria-expanded="false"
              aria-controls="section-06-panel"
            >
              <span class="vc-acc-left">
                <span class="vc-acc-icon" aria-hidden="true">
                  <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                    <path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/>
                    <polyline points="14 2 14 8 20 8"/><line x1="16" y1="13" x2="8" y2="13"/><line x1="16" y1="17" x2="8" y2="17"/>
                  </svg>
                </span>
                <span class="vc-acc-meta">
                  <span class="vc-acc-title">Discharge Instructions</span>
                  <span class="vc-acc-subtitle"><?= e($sec06Subtitle) ?></span>
                </span>
              </span>
              <span class="vc-acc-chevron" aria-hidden="true">
                <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><polyline points="9 18 15 12 9 6"/></svg>
              </span>
            </button>
            <div class="vc-acc-panel" id="section-06-panel" aria-hidden="true">
              <div class="vc-acc-panel-inner">
                <div class="vc-acc-content">
                  <?php if ($hasDischarge): ?>
                    <?php if (!empty($rec['home_care_instructions'])): ?>
                      <p style="margin-top:0;"><strong>Home Care Instructions:</strong><br><?= nl2br(e($rec['home_care_instructions'])) ?></p>
                    <?php endif; ?>
                    <?php if (!empty($rec['warning_signs'])): ?>
                      <div class="vc-warn-box" style="margin:0.65rem 0;">
                        <strong>Warning Signs (Seek Immediate Care):</strong><br><?= nl2br(e($rec['warning_signs'])) ?>
                      </div>
                    <?php endif; ?>
                    <?php if (!empty($rec['follow_up_instructions']) || !empty($rec['recommended_follow_up_date']) || !empty($rec['revisit_required'])): ?>
                      <p>
                        <strong>Follow-Up:</strong>
                        <?= nl2br(e($rec['follow_up_instructions'] ?? '')) ?>
                        <?= !empty($rec['recommended_follow_up_date']) ? ' · Recommended Date: ' . e($rec['recommended_follow_up_date']) : '' ?>
                        <?php if (!empty($rec['revisit_required'])): ?>
                          <br><em>A follow-up revisit is recommended by your Veterinarian.</em>
                        <?php endif; ?>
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
                </div>
              </div>
            </div>
          </article>
        <?php endif; ?>

      </div>
    </section>
  <?php endif; ?>

  <!-- POST-FINALIZATION ADDENDA (omitted if empty) -->
  <?php if ($addenda !== []): ?>
    <article class="vc-card vc-stagger-enter" id="addenda" style="--stagger-index: <?= $staggerIndex++ ?>;">
      <div class="vc-section-head">
        <h2 class="vc-section-title">Post-Finalization Addenda</h2>
      </div>
      <div class="vc-addenda-list">
        <?php foreach ($addenda as $idx => $add):
          $seqNum = (int)($add['sequence_number'] ?? ($idx + 1));
          $authorRole = (string)($add['author_role'] ?? 'Veterinarian');
          $rolePillClass = $authorRole === 'Vet Nurse' ? 'vc-role-pill--nurse' : 'vc-role-pill--vet';
          $authorName = (string)($add['author_name'] ?? $authorRole);
          $timeManila = (string)($add['created_at_manila'] ?? VetClinicalSettingsService::formatForClinic((string)($add['created_at'] ?? ''), 'Asia/Manila', 'M j, Y · g:i A'));
        ?>
          <div class="vc-addendum-item">
            <div class="vc-addendum-head">
              <div class="vc-addendum-meta-left">
                <strong class="vc-addendum-seq">Addendum #<?= $seqNum ?></strong>
                <span class="vc-addendum-author"><?= e($authorName) ?></span>
                <span class="vc-role-pill <?= $rolePillClass ?>"><?= e($authorRole) ?></span>
              </div>
              <time class="vc-addendum-time vc-muted"><?= e($timeManila) ?></time>
            </div>
            <div class="vc-addendum-body"><?= nl2br(e((string)($add['note_body'] ?? ''))) ?></div>
          </div>
        <?php endforeach; ?>
      </div>
    </article>
  <?php endif; ?>
</section>

<?php if ($canPrintDischarge): ?>
  <!-- DIGITAL RX IN-PAGE MODAL (Customer Download Only — No Print Button) -->
  <div
    class="vc-modal-backdrop"
    id="vc-digital-rx-modal"
    role="dialog"
    aria-modal="true"
    aria-labelledby="vc-digital-rx-title"
    hidden
  >
    <div class="vc-modal-dialog">
      <header class="vc-modal-header">
        <div>
          <h2 id="vc-digital-rx-title"><?= e($settings['business_name']) ?> — <?= e($prescriptions !== [] ? 'Medical Record/Digital Rx' : 'Medical Record') ?></h2>
          <div class="vc-muted">
            <?php if ($branch): ?>
              <?= e($branch['branch_name']) ?><?= !empty($branch['city']) ? ' · ' . e($branch['city']) : '' ?>
            <?php endif; ?>
            <?= !empty($settings['contact_number']) ? ' · Tel: ' . e($settings['contact_number']) : '' ?>
            <?= !empty($settings['business_email']) ? ' · ' . e($settings['business_email']) : '' ?>
          </div>
        </div>
        <button type="button" class="vc-modal-close" data-vc-modal-close aria-label="Close modal">&times;</button>
      </header>

      <div class="vc-modal-body">
        <div class="vc-modal-meta">
          <div>
            <div><strong>Record:</strong> <?= e($rec['record_number']) ?></div>
            <div><strong>Patient:</strong> <?= e($rec['pet_name']) ?> (<?= e($rec['species']) ?><?= !empty($rec['breed']) ? ' · ' . e($rec['breed']) : '' ?>)</div>
            <div><strong>Owner:</strong> <?= e($rec['owner_name']) ?></div>
          </div>
          <div>
            <div><strong>Attending Vet:</strong> <?= e($vetName) ?></div>
            <div class="vc-muted"><?= e($vetTitle) ?></div>
            <div><strong>Issued:</strong> <?= e(VetClinicalSettingsService::formatForClinic((string)$issuedAtUtc, $tz)) ?> (<?= e($tz) ?>)</div>
          </div>
        </div>

        <?php if ($prescriptions !== []): ?>
          <div>
            <h3 style="margin:0 0 0.55rem;font-size:0.95rem;text-transform:uppercase;letter-spacing:0.03em;">Prescribed Medications</h3>
            <?php foreach ($prescriptions as $rx): ?>
              <div class="vc-rx-item">
                <div class="vc-rx-item-head">
                  <div>
                    <strong><?= e($rx['medication_name']) ?></strong>
                    <?= !empty($rx['strength']) ? ' (' . e($rx['strength']) . ')' : '' ?>
                    <span class="vc-muted"> · <?= e($rx['prescription_number']) ?></span>
                    <?php if (strtoupper((string)($rx['rx_status'] ?? 'ACTIVE')) === 'COMPLETED'): ?>
                      <span class="vc-badge">Completed</span>
                    <?php endif; ?>
                  </div>
                  <?php if (!empty($rx['is_clinic_pickup_only'])): ?>
                    <span class="vc-badge vc-badge-warn">Clinic Pickup Only</span>
                  <?php endif; ?>
                </div>
                <div style="font-size:0.88rem;">
                  <strong>Dosage &amp; Route:</strong> <?= e($rx['dosage']) ?> · <?= e($rx['route']) ?>
                  · <strong>Frequency:</strong> <?= e($rx['frequency']) ?>
                  · <strong>Duration:</strong> <?= e($rx['duration']) ?>
                </div>
                <?php if (!empty($rx['instructions'])): ?>
                  <div class="vc-muted" style="margin-top:0.3rem;"><strong>Instructions:</strong> <?= nl2br(e($rx['instructions'])) ?></div>
                <?php endif; ?>
              </div>
            <?php endforeach; ?>
          </div>
        <?php endif; ?>

        <?php if ($hasDischarge): ?>
          <div>
            <h3 style="margin:0 0 0.55rem;font-size:0.95rem;text-transform:uppercase;letter-spacing:0.03em;">Discharge &amp; Home Care Instructions</h3>
            <?php if (!empty($rec['home_care_instructions'])): ?>
              <p style="margin:0 0 0.5rem;"><strong>Home Care:</strong><br><?= nl2br(e($rec['home_care_instructions'])) ?></p>
            <?php endif; ?>
            <?php if (!empty($rec['warning_signs'])): ?>
              <div class="vc-warn-box" style="margin:0.5rem 0;">
                <strong>Warning Signs (Seek Immediate Care):</strong><br><?= nl2br(e($rec['warning_signs'])) ?>
              </div>
            <?php endif; ?>
            <?php if (!empty($rec['follow_up_instructions']) || !empty($rec['recommended_follow_up_date']) || !empty($rec['revisit_required'])): ?>
              <p style="margin:0.5rem 0 0;">
                <strong>Follow-Up:</strong> <?= nl2br(e($rec['follow_up_instructions'] ?? '')) ?>
                <?php if (!empty($rec['recommended_follow_up_date'])): ?>
                  <br><strong>Recommended Follow-Up Date:</strong> <?= e($rec['recommended_follow_up_date']) ?>
                <?php endif; ?>
                <?php if (!empty($rec['revisit_required'])): ?>
                  <br><em>A follow-up revisit is recommended by your Veterinarian.</em>
                <?php endif; ?>
              </p>
            <?php endif; ?>
          </div>
        <?php endif; ?>
      </div>

      <footer class="vc-modal-footer">
        <button type="button" class="vc-btn vc-btn-secondary" data-vc-modal-close>Close</button>
        <a href="/customer/consultations/<?= $recordId ?>/digital-rx/download" class="vc-btn vc-btn-primary">
          <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
            <path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/>
            <polyline points="7 10 12 15 17 10"/>
            <line x1="12" y1="15" x2="12" y2="3"/>
          </svg>
          Download PDF
        </a>
      </footer>
    </div>
  </div>
<?php endif; ?>

<script>
(function () {
  // Smooth inline accordion for Medical Documents (all rows start collapsed)
  document.querySelectorAll('.vc-acc-trigger').forEach(function (btn) {
    btn.addEventListener('click', function () {
      var item = btn.closest('.vc-acc-item');
      var panelId = btn.getAttribute('aria-controls');
      var panel = panelId ? document.getElementById(panelId) : null;
      var willOpen = btn.getAttribute('aria-expanded') !== 'true';
      btn.setAttribute('aria-expanded', willOpen ? 'true' : 'false');
      if (item) {
        item.classList.toggle('is-open', willOpen);
      }
      if (panel) {
        panel.setAttribute('aria-hidden', willOpen ? 'false' : 'true');
      }
    });
  });

  // Accessible Digital Rx modal (portaled to body so it always overlays the top nav)
  var openBtn = document.getElementById('vc-open-digital-rx-btn');
  var modal = document.getElementById('vc-digital-rx-modal');
  if (!openBtn || !modal) return;

  if (modal.parentNode !== document.body) {
    document.body.appendChild(modal);
  }

  function openModal() {
    modal.hidden = false;
    document.body.style.overflow = 'hidden';
    var closeBtn = modal.querySelector('[data-vc-modal-close]');
    if (closeBtn) closeBtn.focus();
  }

  function closeModal() {
    modal.hidden = true;
    document.body.style.overflow = '';
    openBtn.focus();
  }

  openBtn.addEventListener('click', openModal);
  modal.querySelectorAll('[data-vc-modal-close]').forEach(function (el) {
    el.addEventListener('click', closeModal);
  });
  modal.addEventListener('click', function (e) {
    if (e.target === modal) {
      closeModal();
    }
  });
  document.addEventListener('keydown', function (e) {
    if (e.key === 'Escape' && !modal.hidden) {
      closeModal();
    }
  });
})();
</script>
