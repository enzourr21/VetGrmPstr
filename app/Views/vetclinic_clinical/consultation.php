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
$latestVitals = $detail['latest_visit_summary'] ?? null;

$isVet = !empty($staff['is_vet']);
$isNurse = !empty($staff['is_nurse']);
$isRecep = !empty($staff['is_recep']);
$isAssistant = !empty($staff['is_assistant']);
$isAssistantOnly = $isAssistant && !$isVet && !$isNurse && !$isRecep;
$canWriteIntake = $isOpen && ($isAssistant || $isNurse || $isVet);
$canWriteExam = $isOpen && $isVet;
$canWriteTreatment = $isOpen && ($isAssistant || $isNurse || $isVet);
$canUploadReport = $isOpen && ($isNurse || $isVet);
$canInterpretDiag = $isOpen && $isVet;
$canAddEncounter = false; // Pass 3: locked while current visit is open to prevent duplicate open visits
$canAddAddendum = $isSigned && ($isVet || $isNurse);
$canUpdateCollection = ($isRecep || $isNurse || $isVet);
$finalizationReadiness = $finalizationReadiness ?? [
    'can_finalize' => false,
    'prerequisites_met' => false,
    'blockers' => [],
    'clinical_blockers' => [],
];
$canFinalize = !empty($finalizationReadiness['can_finalize']);
$finalizationPrereqsMet = !empty($finalizationReadiness['prerequisites_met']);
$finalizationBlockers = is_array($finalizationReadiness['blockers'] ?? null) ? $finalizationReadiness['blockers'] : [];
$attendingEmpId = !empty($rec['attending_employee_id']) ? (int)$rec['attending_employee_id'] : null;
$attendingRoleType = (string)($rec['attending_role_type'] ?? 'none');
$isUnassignedWalkIn = ($attendingEmpId === null && empty($rec['walk_in_claimed_at']) && !empty($rec['is_walk_in']) && !empty($rec['appointment_id']) && $status === 'IN_PROGRESS');
$isVetJoiningNurse = ($isVet && $attendingRoleType === 'nurse' && $isOpen);
$careTrack = strtoupper((string)($rec['care_track'] ?? VetClinicalWorkflowService::CARE_TRACK_STANDARD));
$isNurseLed = ($careTrack === VetClinicalWorkflowService::CARE_TRACK_NURSE_LED);
$careTrackBlockingSections = is_array($careTrackBlockingSections ?? null) ? $careTrackBlockingSections : [];
$finalizedByRole = !empty($rec['finalized_by_role'])
    ? (string)$rec['finalized_by_role']
    : (((string)($rec['finalization_type'] ?? '')) === VetClinicalWorkflowService::FINALIZATION_TYPE_NURSE_PROCEDURE ? 'Vet Nurse' : 'Veterinarian');

$activeEncLocked = $activeEncounter !== null && ((int)$activeEncounter['is_locked'] === 1 || !$isOpen);
$activeEncId = $activeEncounter !== null ? (int)$activeEncounter['encounter_id'] : 0;
$sec01CompletedForActive = $activeEncounter !== null && strtoupper((string)($activeEncounter['intake_status'] ?? '')) === 'COMPLETED';
$sec02CompletedForActive = $activeEncounter !== null && (!empty($activeEncounter['examined_at']) || trim((string)($activeEncounter['vet_exam_findings'] ?? '')) !== '');
$sec06DischargeCompleted = !empty($rec['discharge_issued_at']);

// Human-readable consultation status & assessment stage
$statusBadgeClass = match ($status) {
    'FINALIZED', 'REVISED' => 'vc-badge-ok',
    'AWAITING_TEST_RESULTS' => 'vc-badge-warn',
    'CLOSED_INCOMPLETE' => 'vc-badge-danger',
    default => 'vc-badge-info',
};
$statusBadgeLabel = match ($status) {
    'FINALIZED' => 'Finalized',
    'REVISED' => 'Revised',
    'AWAITING_TEST_RESULTS' => 'Awaiting Test Results',
    'CLOSED_INCOMPLETE' => 'Closed (Incomplete)',
    default => 'In Progress',
};
if ($isSigned && !empty($rec['has_post_finalization_addendum'])) {
    $statusBadgeLabel = 'Finalized · Addendum Added';
}

$stageRaw = strtoupper((string)($rec['assessment_stage'] ?? 'PRELIMINARY'));
[$stageBadgeLabel, $stageBadgeClass] = match ($stageRaw) {
    'CONFIRMED' => ['Confirmed', 'vc-badge-ok'],
    'INTERIM' => ['Interim', 'vc-badge-warn'],
    default => ['Preliminary', 'vc-badge-info'],
};

// Compute pet age from date_of_birth when available
$petAgeLabel = null;
if (!empty($rec['date_of_birth'])) {
    try {
        $dob = new DateTimeImmutable((string)$rec['date_of_birth']);
        $nowDate = new DateTimeImmutable('today');
        if ($dob <= $nowDate) {
            $diff = $dob->diff($nowDate);
            if ($diff->y >= 1) {
                $petAgeLabel = $diff->y . ($diff->y === 1 ? ' yr' : ' yrs') . ($diff->m > 0 ? ' ' . $diff->m . 'm' : '');
            } elseif ($diff->m >= 1) {
                $petAgeLabel = $diff->m . ($diff->m === 1 ? ' mo' : ' mos');
            } else {
                $petAgeLabel = max(1, (int)$diff->d) . ' d';
            }
        }
    } catch (Throwable $e) {
        $petAgeLabel = null;
    }
}

$petSignalmentParts = array_values(array_filter([
    trim((string)($rec['species'] ?? '')),
    trim((string)($rec['breed'] ?? '')),
    trim((string)($rec['sex'] ?? '')),
    $petAgeLabel,
], static fn(?string $v): bool => $v !== null && $v !== ''));

// Group external referral tests by Facility & Address for Digital Referral Slip preview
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

// Sequential section completion & write-gating state (strictly scoped to the active Visit)
$sec01Done = $isLegacy034;
$sec02Done = $isLegacy034;
if (!$isLegacy034 && $activeEncounter !== null) {
    if (strtoupper((string)($activeEncounter['intake_status'] ?? '')) === 'COMPLETED') {
        $sec01Done = true;
    }
    if (!empty($activeEncounter['examined_at']) || trim((string)($activeEncounter['vet_exam_findings'] ?? '')) !== '') {
        $sec02Done = true;
    }
}
$sec03Done = $isLegacy034 || ($assessmentTabs !== []);

$sec01Unlocked = true;
$sec02Unlocked = $sec01Done && !$isNurseLed;
$sec03Unlocked = $sec02Done && !$isNurseLed;
$sec04Unlocked = $sec01Done; // Pass 3: Section 04 unlocks immediately after Section 01
$sec05Unlocked = true; // Section 05 is exempt from sequential locking
$sec06Unlocked = $sec03Done || ($isNurseLed && $sec01Done);

$canSwitchToNurseLed = (!$isLegacy034 && $isOpen && $status === 'IN_PROGRESS' && !$isNurseLed && $sec01Done && $careTrackBlockingSections === [] && ($isVet || $isNurse));
$canEscalateToVet = (!$isLegacy034 && $isOpen && $isNurseLed && ($isVet || $isNurse));
$showCareTrackBanner = (!$isAssistantOnly && ($canSwitchToNurseLed || $canEscalateToVet));

// Diagnostic state counts (two-state lifecycle: Awaiting Results vs Result Uploaded)
$diagTotal = 0;
$diagAwaiting = 0;
$diagUploaded = 0;
$pendingDiagnostics = [];
foreach ($diagnostics as $diagItem) {
    $ds = strtoupper((string)($diagItem['status'] ?? 'PENDING'));
    if ($ds === 'CANCELLED') {
        continue;
    }
    $diagTotal++;
    $hasReport = false;
    foreach (($diagItem['report_files'] ?? []) as $rfCheck) {
        if ((int)($rfCheck['is_active'] ?? 0) === 1) {
            $hasReport = true;
            break;
        }
    }
    if ($hasReport || $ds === 'RESULTS_SUBMITTED' || $ds === 'COMPLETED') {
        $diagUploaded++;
    } else {
        $diagAwaiting++;
        $pendingDiagnostics[] = [
            'id' => (int)$diagItem['diagnostic_test_id'],
            'name' => (string)$diagItem['test_name'],
            'location' => (string)($diagItem['testing_location'] ?? 'IN_HOUSE'),
        ];
    }
}
$todayManilaDate = (new DateTimeImmutable('now', new DateTimeZone('Asia/Manila')))->format('Y-m-d');

// Truncate helper for 1-line collapsed summaries
$snippet = static function (?string $text, int $max = 90): string {
    $clean = trim(preg_replace('/\s+/', ' ', (string)$text) ?? '');
    if ($clean === '') {
        return '';
    }
    return mb_strlen($clean) > $max ? mb_substr($clean, 0, $max - 1) . '…' : $clean;
};

// Section 01 status & summary
$sec01HasDraftData = $activeEncounter !== null && (
    trim((string)($activeEncounter['presenting_complaint'] ?? '')) !== ''
    || $activeEncounter['weight_kg'] !== null
    || $activeEncounter['temperature_c'] !== null
    || $activeEncounter['heart_rate_bpm'] !== null
    || $activeEncounter['respiratory_rate_rpm'] !== null
);
if ($isLegacy034 || $sec01Done) {
    $sec01StatusLabel = 'Completed';
    $sec01BadgeClass = 'vc-badge-ok';
} elseif ($sec01HasDraftData) {
    $sec01StatusLabel = 'In Progress';
    $sec01BadgeClass = 'vc-badge-info';
} else {
    $sec01StatusLabel = 'Not Started';
    $sec01BadgeClass = 'vc-badge-muted';
}
$sec01Attribution = '';
if (!$isLegacy034 && $activeEncounter && !empty($activeEncounter['intake_recorded_by_name'])) {
    $sec01Attribution = (string)$activeEncounter['intake_recorded_by_name'];
    if (!empty($activeEncounter['intake_completed_at'])) {
        $sec01Attribution .= ' · ' . VetClinicalSettingsService::formatForClinic((string)$activeEncounter['intake_completed_at'], $tz, 'M j, g:i A');
    }
}
$sec01VitalParts = [];
$vSrc = $isLegacy034 ? $rec : ($activeEncounter ?? []);
if (isset($vSrc['weight_kg']) && $vSrc['weight_kg'] !== null && $vSrc['weight_kg'] !== '') {
    $sec01VitalParts[] = $vSrc['weight_kg'] . ' kg';
}
if (isset($vSrc['temperature_c']) && $vSrc['temperature_c'] !== null && $vSrc['temperature_c'] !== '') {
    $sec01VitalParts[] = $vSrc['temperature_c'] . ' °C';
}
if (isset($vSrc['heart_rate_bpm']) && $vSrc['heart_rate_bpm'] !== null && $vSrc['heart_rate_bpm'] !== '') {
    $sec01VitalParts[] = 'HR ' . $vSrc['heart_rate_bpm'] . ' bpm';
}
if (isset($vSrc['respiratory_rate_rpm']) && $vSrc['respiratory_rate_rpm'] !== null && $vSrc['respiratory_rate_rpm'] !== '') {
    $sec01VitalParts[] = 'RR ' . $vSrc['respiratory_rate_rpm'] . ' rpm';
}
$sec01Summary = $sec01VitalParts !== []
    ? implode(' · ', $sec01VitalParts)
    : ($snippet($isLegacy034 ? ($rec['chief_complaint'] ?? '') : ($activeEncounter['presenting_complaint'] ?? '')) ?: 'Record owner intake history and vital measurements');

// Section 02 status & summary
if ($isNurseLed) {
    $sec02StatusLabel = 'Skipped · Nurse-Led Procedure';
    $sec02BadgeClass = 'vc-badge-skipped';
    $sec02Summary = $isOpen
        ? 'Skipped in Nurse-Led Procedure mode. Click Escalate to Veterinarian to unlock.'
        : 'Skipped · Nurse-Led Procedure';
} elseif (!$sec02Unlocked) {
    $sec02StatusLabel = 'Locked';
    $sec02BadgeClass = 'vc-badge-locked';
    $sec02Summary = 'Complete Section 01 (Initial Assessment) to unlock';
} elseif ($sec02Done) {
    $sec02StatusLabel = 'Completed';
    $sec02BadgeClass = 'vc-badge-ok';
    $sec02Summary = $snippet($isLegacy034 ? ($rec['physical_notes'] ?? '') : ($activeEncounter['vet_exam_findings'] ?? ''), 95) ?: 'Examination findings recorded';
} else {
    $sec02StatusLabel = 'Not Started';
    $sec02BadgeClass = 'vc-badge-muted';
    $sec02Summary = 'Ready for veterinarian physical examination notes';
}
$sec02Attribution = '';
if (!$isLegacy034 && $activeEncounter && !empty($activeEncounter['examined_by_name'])) {
    $sec02Attribution = (string)$activeEncounter['examined_by_name'];
    if (!empty($activeEncounter['examined_at'])) {
        $sec02Attribution .= ' · ' . VetClinicalSettingsService::formatForClinic((string)$activeEncounter['examined_at'], $tz, 'M j, g:i A');
    }
}

// Section 03 status & summary
$latestAssessmentTab = $assessmentTabs !== [] ? $assessmentTabs[count($assessmentTabs) - 1] : null;
$latestAssessmentDetails = $latestAssessmentTab !== null ? ($latestAssessmentTab['snapshot']['event_details'] ?? []) : [];
$latestConfirmedTab = null;
for ($i = count($assessmentTabs) - 1; $i >= 0; $i--) {
    if (strtoupper((string)($assessmentTabs[$i]['assessment_stage'] ?? '')) === 'CONFIRMED') {
        $latestConfirmedTab = $assessmentTabs[$i];
        break;
    }
}
$hasConfirmedAssessment = ($latestConfirmedTab !== null);
$confirmedDetails = $latestConfirmedTab !== null ? ($latestConfirmedTab['snapshot']['event_details'] ?? []) : [];
if ($isNurseLed) {
    $sec03StatusLabel = 'Skipped · Nurse-Led Procedure';
    $sec03BadgeClass = 'vc-badge-skipped';
    $sec03Summary = $isOpen
        ? 'Skipped in Nurse-Led Procedure mode. Click Escalate to Veterinarian to unlock.'
        : 'Skipped · Nurse-Led Procedure';
} elseif (!$sec03Unlocked) {
    $sec03StatusLabel = 'Locked';
    $sec03BadgeClass = 'vc-badge-locked';
    $sec03Summary = 'Complete Section 02 (Veterinary Examination) to unlock';
} elseif ($sec03Done) {
    $sec03StatusLabel = 'Completed';
    $sec03BadgeClass = 'vc-badge-ok';
    $dxSnap = $snippet($latestAssessmentDetails['diagnosis_or_assessment'] ?? ($isLegacy034 ? ($rec['soap_assessment'] ?? '') : ''), 80);
    $sec03Summary = $stageBadgeLabel . ($dxSnap !== '' ? ': ' . $dxSnap : ' clinical assessment recorded');
} else {
    $sec03StatusLabel = 'Not Started';
    $sec03BadgeClass = 'vc-badge-muted';
    $sec03Summary = 'Record preliminary or confirmed diagnosis and care plan';
}
$sec03Attribution = '';
if ($latestAssessmentTab !== null) {
    $sec03Attribution = (string)($latestAssessmentTab['actor_name'] ?? 'Veterinarian')
        . ' · ' . VetClinicalSettingsService::formatForClinic((string)($latestAssessmentDetails['recorded_at_utc'] ?? $latestAssessmentTab['created_at']), $tz, 'M j, g:i A');
}

// Section 04 status & summary
$latestTreatment = $treatments !== [] ? $treatments[count($treatments) - 1] : null;
if (!$sec04Unlocked) {
    $sec04StatusLabel = 'Locked';
    $sec04BadgeClass = 'vc-badge-locked';
    $sec04Summary = 'Complete Section 01 (Initial Assessment) to unlock';
} elseif ($treatments !== []) {
    $sec04StatusLabel = 'Completed';
    $sec04BadgeClass = 'vc-badge-ok';
    $sec04Summary = count($treatments) . (count($treatments) === 1 ? ' treatment logged' : ' treatments logged')
        . ($latestTreatment ? ' · Latest: ' . $snippet((string)$latestTreatment['treatment_name'], 55) : '');
} elseif ($isNurseLed) {
    $sec04StatusLabel = 'Required';
    $sec04BadgeClass = 'vc-badge-warn';
    $sec04Summary = 'Required: log at least 1 treatment, vaccine, or procedure to finalize';
} else {
    $sec04StatusLabel = 'Not Started';
    $sec04BadgeClass = 'vc-badge-muted';
    $sec04Summary = 'Optional: log in-clinic procedures or administered medications';
}
$sec04Attribution = '';
if ($latestTreatment !== null && !empty($latestTreatment['administered_by_name'])) {
    $sec04Attribution = (string)$latestTreatment['administered_by_name'];
    if (!empty($latestTreatment['administered_at'])) {
        $sec04Attribution .= ' · ' . VetClinicalSettingsService::formatForClinic((string)$latestTreatment['administered_at'], $tz, 'M j, g:i A');
    }
}

// Section 05 status & summary (always unlocked; two-state lifecycle)
$latestDiag = $diagnostics !== [] ? $diagnostics[count($diagnostics) - 1] : null;
if ($diagTotal === 0) {
    $sec05StatusLabel = 'Not Started';
    $sec05BadgeClass = 'vc-badge-muted';
    $sec05Summary = 'Order in-house or external referral diagnostic tests anytime';
} elseif ($diagAwaiting > 0) {
    $sec05StatusLabel = 'Awaiting Results';
    $sec05BadgeClass = 'vc-badge-warn';
    $sec05Summary = "{$diagTotal} ordered · {$diagAwaiting} awaiting results" . ($diagUploaded > 0 ? " · {$diagUploaded} uploaded" : '');
} else {
    $sec05StatusLabel = 'Result Uploaded';
    $sec05BadgeClass = 'vc-badge-ok';
    $sec05Summary = "{$diagUploaded} of {$diagTotal} diagnostic " . ($diagTotal === 1 ? 'report' : 'reports') . ' uploaded';
}
$sec05Attribution = '';
if ($latestDiag !== null) {
    $dActor = $latestDiag['ordered_by_name'] ?? '';
    $dTime = $latestDiag['ordered_at'] ?? null;
    if ($dActor !== '') {
        $sec05Attribution = (string)$dActor . ($dTime ? ' · ' . VetClinicalSettingsService::formatForClinic((string)$dTime, $tz, 'M j, g:i A') : '');
    }
}

// Section 06 status & summary
$hasDischargeGuidance = trim((string)($rec['home_care_instructions'] ?? '')) !== ''
    || trim((string)($rec['warning_signs'] ?? '')) !== ''
    || trim((string)($rec['follow_up_instructions'] ?? '')) !== '';
$sec06HasContent = ($prescriptions !== [] || $hasDischargeGuidance);
if (!$sec06Unlocked) {
    $sec06StatusLabel = 'Locked';
    $sec06BadgeClass = 'vc-badge-locked';
    $sec06Summary = 'Complete Section 03 (Clinical Assessment) to unlock';
} elseif ($sec06HasContent) {
    $sec06StatusLabel = 'Completed';
    $sec06BadgeClass = 'vc-badge-ok';
    $s6Parts = [];
    if ($prescriptions !== []) {
        $s6Parts[] = count($prescriptions) . (count($prescriptions) === 1 ? ' prescription' : ' prescriptions');
    }
    if ($hasDischargeGuidance) {
        $s6Parts[] = 'Discharge guidance recorded';
    }
    $sec06Summary = implode(' · ', $s6Parts);
} else {
    $sec06StatusLabel = 'Not Started';
    $sec06BadgeClass = 'vc-badge-muted';
    $sec06Summary = 'Take-home medications, home care, and follow-up plan.';
}
$sec06Attribution = '';
if (!empty($rec['discharge_issued_by_name'])) {
    $sec06Attribution = (string)$rec['discharge_issued_by_name'];
    if (!empty($rec['discharge_issued_at'])) {
        $sec06Attribution .= ' · ' . VetClinicalSettingsService::formatForClinic((string)$rec['discharge_issued_at'], $tz, 'M j, g:i A');
    }
}

// Horizontal 4-step Workflow Progress Strip (strictly backend-derived)
$progStep1 = $sec01Done ? 'done' : 'active';
if ($isNurseLed) {
    $progStep2 = 'skipped';
    $progStep2Note = 'Skipped (Nurse-Led)';
} else {
    $progStep2 = ($sec02Done && $sec03Done) ? 'done' : ($sec01Done ? 'active' : 'pending');
    $progStep2Note = ($sec02Done && $sec03Done) ? $stageBadgeLabel : ($sec02Done ? 'Needs Section 03' : 'Pending');
}
if ($diagTotal === 0 && $status !== 'AWAITING_TEST_RESULTS') {
    $progStep3 = 'neutral';
    $progStep3Note = 'Optional';
} elseif ($diagAwaiting > 0 || $status === 'AWAITING_TEST_RESULTS') {
    $progStep3 = 'active';
    $progStep3Note = 'Awaiting Results';
} else {
    $progStep3 = 'done';
    $progStep3Note = 'Result Uploaded';
}
if ($isSigned) {
    $progStep4 = 'done';
    $progStep4Note = 'Finalized';
} elseif ($isClosedIncomplete) {
    $progStep4 = 'warn';
    $progStep4Note = 'Closed Incomplete';
} elseif ($finalizationPrereqsMet) {
    $progStep4 = 'ready';
    $progStep4Note = 'Ready';
} else {
    $progStep4 = 'pending';
    $progStep4Note = 'Pending';
}

$chevronSvg = '<svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><polyline points="9 18 15 12 9 6"/></svg>';
$lockSvg = '<svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="3" y="11" width="18" height="11" rx="2" ry="2"/><path d="M7 11V7a5 5 0 0 1 10 0v4"/></svg>';
?>
<section class="vet-shell vc-shell vc-emr-shell" data-vet-workspace data-vc-consultation="<?= $recordId ?>">
  <div class="vet-breadcrumb">
    <?php if ($isAssistantOnly): ?>
      <a href="/vetclinic/vet/appointments">&larr; Back to Appointments</a>
    <?php elseif (!empty($staff['is_recep']) && empty($staff['is_vet']) && empty($staff['is_nurse'])): ?>
      <a href="/vetclinic/receptionist/records">&larr; Back to Medical Records</a>
    <?php else: ?>
      <a href="/vetclinic/vet/medical-records">&larr; Back to Medical Records</a>
    <?php endif; ?>
  </div>

  <!-- Compact EMR Consultation Header -->
  <header class="vc-card vc-emr-header">
    <div class="vc-emr-header-top">
      <div class="vc-consult-title-row">
        <h1><?= e($rec['record_number']) ?></h1>
        <span class="vc-badge <?= $statusBadgeClass ?>"><?= e($statusBadgeLabel) ?></span>
        <?php if ($isNurseLed): ?>
          <span class="vc-badge vc-badge-nurse-track">Nurse-Led Procedure</span>
        <?php else: ?>
          <span class="vc-badge <?= $stageBadgeClass ?>"><?= e($stageBadgeLabel) ?></span>
        <?php endif; ?>
        <?php if ($isUnassignedWalkIn): ?>
          <span class="vc-badge vc-badge-warn">Intake Started · Needs Clinician</span>
        <?php endif; ?>
      </div>
      <div class="vc-emr-header-meta-right">
        <span><strong><?= e($rec['header_display_formatted']) ?></strong> <span class="vc-muted">(<?= e($tz) ?>)</span></span>
        <?php if ($isSigned && !empty($rec['finalized_by_name'])): ?>
          <span class="vc-emr-sep" aria-hidden="true">|</span>
          <span>Finalized by <strong><?= e((string)$rec['finalized_by_name']) ?></strong> · <?= e($finalizedByRole) ?></span>
        <?php elseif (!empty($rec['attending_name'])): ?>
          <span class="vc-emr-sep" aria-hidden="true">|</span>
          <span>Attending: <strong><?= e($rec['attending_name']) ?></strong></span>
        <?php elseif ($isUnassignedWalkIn): ?>
          <span class="vc-emr-sep" aria-hidden="true">|</span>
          <span>Attending: <strong>Unassigned</strong></span>
          <?php if ($isVet || $isNurse): ?>
            <form method="post" action="/vet/clinical/walk-ins/<?= (int)$rec['appointment_id'] ?>/claim" style="display:inline;margin-left:0.5rem;">
              <?= CSRF::field() ?>
              <button type="submit" class="vc-btn vc-btn-primary vc-btn-sm">Claim Attending Clinician</button>
            </form>
          <?php endif; ?>
        <?php endif; ?>
      </div>
    </div>
    <?php if ($isVetJoiningNurse): ?>
      <div class="vc-muted" style="margin:0.5rem 0 0;padding:0.55rem 0.75rem;border-radius:6px;background:var(--surface-2, #f3f4f6);font-size:0.86rem;">
        Joining Vet Nurse consultation (Attending: <strong><?= e((string)$rec['attending_name']) ?></strong>). Saving an entry in <strong>Section 02, 03, 05, or 06</strong> will automatically promote you to Attending Veterinarian while preserving the Nurse's attribution on earlier entries.
      </div>
    <?php endif; ?>

    <dl class="vc-meta-strip vc-emr-meta-strip">
      <div class="vc-meta-cell">
        <dt>Patient</dt>
        <dd>
          <strong class="vc-emr-patient-name"><?= e($rec['pet_name']) ?></strong>
          <?php if ($petSignalmentParts !== []): ?>
            <span class="vc-meta-sub"><?= e(implode(' · ', $petSignalmentParts)) ?></span>
          <?php endif; ?>
        </dd>
      </div>
      <div class="vc-meta-cell">
        <dt>Owner &amp; Contact</dt>
        <dd>
          <strong><?= e($rec['owner_name']) ?></strong>
          <span class="vc-meta-sub">
            Customer #<?= (int)$rec['customer_id'] ?>
            <?= !empty($rec['owner_phone']) ? ' · ' . e($rec['owner_phone']) : '' ?>
            <?= !empty($rec['owner_email']) ? ' · ' . e($rec['owner_email']) : '' ?>
          </span>
        </dd>
      </div>
    </dl>
  </header>

  <!-- Compact Horizontal Workflow Progress Strip -->
  <ol class="vc-progress-strip" aria-label="Consultation workflow progress">
    <li class="vc-progress-step is-<?= $progStep1 ?>">
      <span class="vc-progress-dot" aria-hidden="true"><?= $progStep1 === 'done' ? '✓' : '1' ?></span>
      <span class="vc-progress-text">
        <span class="vc-progress-label">Initial Assessment</span>
        <span class="vc-progress-sub"><?= $sec01Done ? 'Completed' : 'In Progress' ?></span>
      </span>
    </li>
    <li class="vc-progress-step is-<?= $progStep2 ?>">
      <span class="vc-progress-dot" aria-hidden="true"><?= $progStep2 === 'done' ? '✓' : ($progStep2 === 'skipped' ? '–' : '2') ?></span>
      <span class="vc-progress-text">
        <span class="vc-progress-label">Exam &amp; Assessment</span>
        <span class="vc-progress-sub"><?= e($progStep2Note) ?></span>
      </span>
    </li>
    <li class="vc-progress-step is-<?= $progStep3 ?>">
      <span class="vc-progress-dot" aria-hidden="true"><?= $progStep3 === 'done' ? '✓' : '3' ?></span>
      <span class="vc-progress-text">
        <span class="vc-progress-label">Diagnostic Review</span>
        <span class="vc-progress-sub"><?= e($progStep3Note) ?></span>
      </span>
    </li>
    <li class="vc-progress-step is-<?= $progStep4 ?>">
      <span class="vc-progress-dot" aria-hidden="true"><?= ($progStep4 === 'done' || $progStep4 === 'ready') ? '✓' : '4' ?></span>
      <span class="vc-progress-text">
        <span class="vc-progress-label">Finalization &amp; Discharge</span>
        <span class="vc-progress-sub"><?= e($progStep4Note) ?></span>
      </span>
    </li>
  </ol>

  <?php if ($isLegacy034): ?>
    <div class="vc-notice vc-notice-warn">
      <strong>Legacy Pre-048 Consultation Record (Read-Only Legacy Vitals/SOAP):</strong>
      This consultation predates visit-tab encounters. Preserved legacy vitals and SOAP notes are displayed read-only below without mirroring into new encounter rows.
    </div>
  <?php endif; ?>

  <?php if ($isClosedIncomplete): ?>
    <div class="vc-notice vc-notice-warn">
      <strong>Closed (Incomplete):</strong>
      <?= e($rec['closed_incomplete_reason'] ?? 'No reason recorded.') ?>
      <?php if (!empty($rec['closed_incomplete_at'])): ?>
        (Closed <?= e(VetClinicalSettingsService::formatForClinic((string)$rec['closed_incomplete_at'], $tz)) ?> by <?= e($rec['closed_incomplete_by_name'] ?? 'Veterinarian') ?>)
      <?php endif; ?>
    </div>
  <?php endif; ?>

  <!-- Desktop 2-Column EMR Workspace (~70% Main / ~30% Sticky Rail) -->
  <div class="vc-emr-layout">
    <div class="vc-emr-main">
      <!-- Scalable Lifetime Visit Navigation (Hidden completely for Vet Assistants) -->
      <?php if (!$isLegacy034 && !$isAssistantOnly):
        $totalVisits = count($encounters);
        // Show the most recent 4 Visits as horizontal tabs; ensure the currently selected Visit is always visible
        $visibleTabs = $totalVisits > 4 ? array_slice($encounters, -4) : $encounters;
        $activeInVisible = false;
        foreach ($visibleTabs as $vt) {
            if ((int)$vt['encounter_id'] === $activeEncId) {
                $activeInVisible = true;
                break;
            }
        }
        if (!$activeInVisible && $activeEncounter !== null) {
            $visibleTabs = array_merge([$activeEncounter], array_slice($visibleTabs, -3));
        }
        $allVisitsDesc = array_reverse($encounters);
        $visitDotMeta = static function (string $st): array {
            return match ($st) {
                'FINALIZED' => ['class' => 'is-finalized', 'color' => '#16a34a', 'label' => 'Finalized'],
                'AWAITING_TEST_RESULTS' => ['class' => 'is-awaiting', 'color' => '#d97706', 'label' => 'Awaiting Lab Results'],
                'CLOSED_INCOMPLETE' => ['class' => 'is-closed', 'color' => '#6b7280', 'label' => 'Closed Incomplete'],
                default => ['class' => 'is-open', 'color' => '#2563eb', 'label' => 'In Progress'],
            };
        };
      ?>
        <div class="vc-tabs-bar vc-tabs-bar--flush" role="tablist" aria-label="Patient visit history" style="display:flex;align-items:center;justify-content:space-between;flex-wrap:wrap;gap:0.4rem;">
          <div style="display:flex;align-items:center;flex-wrap:wrap;gap:0.35rem;">
            <?php foreach ($visibleTabs as $enc):
              $eId = (int)$enc['encounter_id'];
              $isCurrent = ($eId === $activeEncId);
              $visitNum = (int)($enc['visit_number'] ?? 1);
              $vStatus = (string)($enc['visit_status'] ?? 'IN_PROGRESS');
              $dot = $visitDotMeta($vStatus);
              $encLocked = in_array($vStatus, ['FINALIZED', 'CLOSED_INCOMPLETE'], true);
              $shortDateManila = VetClinicalSettingsService::formatForClinic((string)$enc['encounter_started_at'], 'Asia/Manila', 'M j');
            ?>
              <div class="vc-tab vc-tab-item <?= $isCurrent ? 'is-active' : '' ?> <?= $encLocked ? 'is-readonly' : '' ?>">
                <a
                  href="/vet/clinical/consultations/<?= $recordId ?>?visit_id=<?= $eId ?>"
                  class="vc-tab-link"
                  role="tab"
                  aria-selected="<?= $isCurrent ? 'true' : 'false' ?>"
                  title="Visit <?= $visitNum ?> · <?= e($dot['label']) ?>"
                >
                  <span style="display:inline-block;width:7px;height:7px;border-radius:999px;background:<?= $dot['color'] ?>;margin-right:0.3rem;flex-shrink:0;" aria-hidden="true"></span>
                  <span class="vc-tab-visit">Visit <?= $visitNum ?></span>
                  <span class="vc-tab-time"><?= e($shortDateManila) ?></span>
                  <?php if ($encLocked): ?>
                    <span class="vc-lock-icon" title="<?= e($dot['label']) ?>"><?= $lockSvg ?></span>
                  <?php endif; ?>
                </a>
              </div>
            <?php endforeach; ?>
          </div>

          <?php if ($totalVisits > 1): ?>
            <div style="display:inline-flex;align-items:center;gap:0.4rem;margin-left:auto;padding-bottom:0.25rem;">
              <label for="vc-all-visits-select" class="sr-only">All Visits</label>
              <select
                id="vc-all-visits-select"
                aria-label="All Visits (<?= $totalVisits ?>)"
                onchange="if(this.value){window.location.href=this.value;}"
                style="font-size:0.8rem;padding:0.32rem 0.6rem;border-radius:6px;border:1px solid var(--vc-border, #d1d5db);background:#fff;color:#111827;font-weight:600;cursor:pointer;"
              >
                <option value="" disabled>All Visits (<?= $totalVisits ?>)</option>
                <?php foreach ($allVisitsDesc as $vOpt):
                  $vOptId = (int)$vOpt['encounter_id'];
                  $vOptNum = (int)($vOpt['visit_number'] ?? 1);
                  $vOptDate = VetClinicalSettingsService::formatForClinic((string)$vOpt['encounter_started_at'], 'Asia/Manila', 'M j, Y');
                  $vOptDot = $visitDotMeta((string)($vOpt['visit_status'] ?? 'IN_PROGRESS'));
                ?>
                  <option value="/vet/clinical/consultations/<?= $recordId ?>?visit_id=<?= $vOptId ?>" <?= $vOptId === $activeEncId ? 'selected' : '' ?>>
                    All Visits (<?= $totalVisits ?>) · Visit <?= $vOptNum ?> — <?= e($vOptDate) ?> (<?= e($vOptDot['label']) ?>)
                  </option>
                <?php endforeach; ?>
              </select>
            </div>
          <?php endif; ?>
        </div>
      <?php endif; ?>

      <!-- 6 COLLAPSIBLE CLINICAL SECTION CARDS -->
      <div class="vc-emr-sections">

        <!-- SECTION 01: INITIAL ASSESSMENT -->
        <article class="vc-card vc-sec-acc" id="section-01" data-vc-sec-acc data-locked="0">
          <button type="button" class="vc-sec-acc-trigger" data-vc-sec-trigger aria-expanded="false" aria-controls="section-01-body">
            <span class="vc-sec-acc-left">
              <span class="vc-sec-num" aria-hidden="true" title="Initial Assessment">
                <svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round">
                  <path d="M9 5H7a2 2 0 0 0-2 2v12a2 2 0 0 0 2 2h10a2 2 0 0 0 2-2V7a2 2 0 0 0-2-2h-2"/>
                  <rect x="9" y="3" width="6" height="4" rx="1"/>
                  <path d="M8 14h2l1.5-3 2 6 1.5-3H16"/>
                </svg>
              </span>
              <span class="vc-sec-acc-title-wrap">
                <span class="vc-sec-title-line">
                  <span class="vc-section-title">Initial Assessment</span>
                  <span class="vc-sec-role">Vet Nurse</span>
                  <?php if ($sec01Attribution !== ''): ?>
                    <span class="vc-sec-attrib"><?= e($sec01Attribution) ?></span>
                  <?php endif; ?>
                </span>
                <span class="vc-sec-summary"><?= e($sec01Summary) ?></span>
              </span>
            </span>
            <span class="vc-sec-acc-right">
              <span class="vc-badge <?= $sec01BadgeClass ?>"><?= e($sec01StatusLabel) ?></span>
              <span class="vc-acc-chevron" aria-hidden="true"><?= $chevronSvg ?></span>
            </span>
          </button>

          <div class="vc-sec-acc-panel" id="section-01-body" aria-hidden="true">
            <div class="vc-sec-acc-panel-inner">
              <div class="vc-sec-acc-content">
                <?php if ($isLegacy034): ?>
                  <div class="vc-emr-group">
                    <div class="vc-emr-group-label">Recorded Vitals (Legacy 034)</div>
                    <div class="vc-vitals-grid">
                      <div class="vc-vital-tile"><span>Weight</span><strong><?= e($rec['weight_kg'] ?? '—') ?> kg</strong></div>
                      <div class="vc-vital-tile"><span>Temperature</span><strong><?= e($rec['temperature_c'] ?? '—') ?> °C</strong></div>
                      <div class="vc-vital-tile"><span>Heart Rate</span><strong><?= e($rec['heart_rate_bpm'] ?? '—') ?> bpm</strong></div>
                      <div class="vc-vital-tile"><span>Resp Rate</span><strong><?= e($rec['respiratory_rate_rpm'] ?? '—') ?> rpm</strong></div>
                    </div>
                  </div>
                  <div class="vc-emr-group">
                    <div class="vc-emr-group-label">Legacy Intake &amp; SOAP Notes</div>
                    <p><strong>Chief Complaint:</strong> <?= e($rec['chief_complaint'] ?? '—') ?></p>
                    <p><strong>Subjective:</strong> <?= e($rec['soap_subjective'] ?? '—') ?></p>
                    <p><strong>Objective:</strong> <?= e($rec['soap_objective'] ?? '—') ?></p>
                  </div>
                <?php elseif ($activeEncounter): ?>
                  <?php if ($activeEncLocked || !$canWriteIntake || $sec01CompletedForActive): ?>
                    <div class="vc-emr-group">
                      <div class="vc-emr-group-label">Owner-Reported Intake</div>
                      <div class="vc-grid-2">
                        <div class="vc-note-box">
                          <div class="vc-note-label">Presenting Complaint</div>
                          <p><?= nl2br(e($activeEncounter['presenting_complaint'] ?? '—')) ?></p>
                        </div>
                        <div class="vc-note-box">
                          <div class="vc-note-label">Medical History</div>
                          <p><?= nl2br(e($activeEncounter['medical_history'] ?? '—')) ?></p>
                        </div>
                      </div>
                      <div class="vc-grid-3" style="margin-top:0.65rem;">
                        <div class="vc-kv-pill"><span>Symptom Onset</span><strong><?= e($activeEncounter['symptom_onset'] ?: '—') ?></strong></div>
                        <div class="vc-kv-pill"><span>Current Medications</span><strong><?= e($activeEncounter['current_medications'] ?: 'None') ?></strong></div>
                        <div class="vc-kv-pill"><span>Known Allergies</span><strong><?= e($activeEncounter['known_allergies'] ?: 'None') ?></strong></div>
                      </div>
                    </div>

                    <div class="vc-emr-group">
                      <div class="vc-emr-group-label">Nurse-Recorded Vitals</div>
                      <div class="vc-vitals-grid">
                        <div class="vc-vital-tile <?= $activeEncounter['weight_kg'] === null ? 'is-omitted' : '' ?>">
                          <span>Weight</span>
                          <?php if ($activeEncounter['weight_kg'] !== null): ?>
                            <strong><?= e($activeEncounter['weight_kg']) ?> kg</strong>
                          <?php else: ?>
                            <strong>Omitted</strong>
                            <small><?= e($activeEncounter['weight_omitted_reason'] ?? 'No reason recorded') ?></small>
                          <?php endif; ?>
                        </div>
                        <div class="vc-vital-tile <?= $activeEncounter['temperature_c'] === null ? 'is-omitted' : '' ?>">
                          <span>Temperature</span>
                          <?php if ($activeEncounter['temperature_c'] !== null): ?>
                            <strong><?= e($activeEncounter['temperature_c']) ?> °C</strong>
                          <?php else: ?>
                            <strong>Omitted</strong>
                            <small><?= e($activeEncounter['temperature_omitted_reason'] ?? 'No reason recorded') ?></small>
                          <?php endif; ?>
                        </div>
                        <div class="vc-vital-tile <?= $activeEncounter['heart_rate_bpm'] === null ? 'is-omitted' : '' ?>">
                          <span>Heart Rate</span>
                          <?php if ($activeEncounter['heart_rate_bpm'] !== null): ?>
                            <strong><?= e($activeEncounter['heart_rate_bpm']) ?> bpm</strong>
                          <?php else: ?>
                            <strong>Omitted</strong>
                            <small><?= e($activeEncounter['heart_rate_omitted_reason'] ?? 'No reason recorded') ?></small>
                          <?php endif; ?>
                        </div>
                        <div class="vc-vital-tile <?= $activeEncounter['respiratory_rate_rpm'] === null ? 'is-omitted' : '' ?>">
                          <span>Respiratory Rate</span>
                          <?php if ($activeEncounter['respiratory_rate_rpm'] !== null): ?>
                            <strong><?= e($activeEncounter['respiratory_rate_rpm']) ?> rpm</strong>
                          <?php else: ?>
                            <strong>Omitted</strong>
                            <small><?= e($activeEncounter['respiratory_rate_omitted_reason'] ?? 'No reason recorded') ?></small>
                          <?php endif; ?>
                        </div>
                        <div class="vc-vital-tile"><span>Hydration</span><strong><?= e($activeEncounter['hydration_status'] ?: '—') ?></strong></div>
                        <div class="vc-vital-tile"><span>CRT</span><strong><?= e($activeEncounter['crt_seconds'] ?: '—') ?></strong></div>
                        <div class="vc-vital-tile"><span>Mucous Membranes</span><strong><?= e($activeEncounter['mucous_membranes'] ?: '—') ?></strong></div>
                        <div class="vc-vital-tile"><span>BCS (1-9)</span><strong><?= e($activeEncounter['body_condition_score'] ?: '—') ?></strong></div>
                      </div>
                    </div>

                    <div class="vc-emr-group">
                      <div class="vc-emr-group-label">Nursing Observations</div>
                      <div class="vc-note-box">
                        <p><?= nl2br(e($activeEncounter['nursing_observations'] ?: 'No nursing observations recorded.')) ?></p>
                      </div>
                      <?php if (!empty($activeEncounter['intake_recorded_by_name'])): ?>
                        <p class="vc-muted" style="margin:0.5rem 0 0;">Recorded by <?= e($activeEncounter['intake_recorded_by_name']) ?><?= !empty($activeEncounter['intake_completed_at']) ? ' · Completed ' . e(VetClinicalSettingsService::formatForClinic((string)$activeEncounter['intake_completed_at'], $tz)) : '' ?></p>
                      <?php endif; ?>
                    </div>
                  <?php else: ?>
                    <form method="post" action="/vet/clinical/encounters/<?= $activeEncId ?>/intake" data-vc-intake-form>
                      <?= CSRF::field() ?>
                      <input type="hidden" name="intake_status" value="COMPLETED">

                      <div class="vc-emr-group">
                        <div class="vc-emr-group-label">Owner-Reported Intake</div>
                        <div class="vc-grid-2 vc-intake-row-1">
                          <div class="vc-field">
                            <label for="presenting_complaint">Presenting Complaint</label>
                            <textarea id="presenting_complaint" name="presenting_complaint" rows="3" class="vc-no-resize"><?= e($activeEncounter['presenting_complaint'] ?? '') ?></textarea>
                          </div>
                          <div class="vc-field">
                            <label for="medical_history">Medical History</label>
                            <textarea id="medical_history" name="medical_history" rows="3" class="vc-no-resize"><?= e($activeEncounter['medical_history'] ?? '') ?></textarea>
                          </div>
                        </div>
                        <div class="vc-grid-3">
                          <div class="vc-field">
                            <label for="symptom_onset">Symptom Onset</label>
                            <input id="symptom_onset" name="symptom_onset" type="text" placeholder="e.g., 2 days ago" value="<?= e($activeEncounter['symptom_onset'] ?? '') ?>">
                          </div>
                          <div class="vc-field">
                            <label for="current_medications">Current Medications</label>
                            <input id="current_medications" name="current_medications" type="text" placeholder="None" value="<?= e($activeEncounter['current_medications'] ?? '') ?>">
                          </div>
                          <div class="vc-field">
                            <label for="known_allergies">Known Allergies</label>
                            <input id="known_allergies" name="known_allergies" type="text" placeholder="None" value="<?= e($activeEncounter['known_allergies'] ?? '') ?>">
                          </div>
                        </div>
                      </div>

                      <div class="vc-emr-group">
                        <div class="vc-emr-group-label">Nurse-Recorded Vitals &amp; Physical Indicators</div>
                        <div class="vc-grid-4">
                          <div class="vc-field">
                            <label for="weight_kg">Weight (kg)</label>
                            <input id="weight_kg" name="weight_kg" type="number" step="0.01" min="0.01" max="500" value="<?= e($activeEncounter['weight_kg'] ?? '') ?>">
                          </div>
                          <div class="vc-field">
                            <label for="temperature_c">Temperature (°C)</label>
                            <input id="temperature_c" name="temperature_c" type="number" step="0.1" min="30" max="45" value="<?= e($activeEncounter['temperature_c'] ?? '') ?>">
                          </div>
                          <div class="vc-field">
                            <label for="heart_rate_bpm">Heart Rate (bpm)</label>
                            <input id="heart_rate_bpm" name="heart_rate_bpm" type="number" min="10" max="400" value="<?= e($activeEncounter['heart_rate_bpm'] ?? '') ?>">
                          </div>
                          <div class="vc-field">
                            <label for="respiratory_rate_rpm">Respiratory Rate (rpm)</label>
                            <input id="respiratory_rate_rpm" name="respiratory_rate_rpm" type="number" min="4" max="200" value="<?= e($activeEncounter['respiratory_rate_rpm'] ?? '') ?>">
                          </div>
                        </div>

                        <input type="hidden" name="weight_omitted_reason" value="<?= e($activeEncounter['weight_omitted_reason'] ?? '') ?>">
                        <input type="hidden" name="temperature_omitted_reason" value="<?= e($activeEncounter['temperature_omitted_reason'] ?? '') ?>">
                        <input type="hidden" name="heart_rate_omitted_reason" value="<?= e($activeEncounter['heart_rate_omitted_reason'] ?? '') ?>">
                        <input type="hidden" name="respiratory_rate_omitted_reason" value="<?= e($activeEncounter['respiratory_rate_omitted_reason'] ?? '') ?>">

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
                      </div>

                      <div class="vc-emr-group">
                        <div class="vc-emr-group-label">Nursing Observations</div>
                        <div class="vc-field">
                          <label for="nursing_observations">Observations &amp; Handling Notes</label>
                          <textarea id="nursing_observations" name="nursing_observations" rows="2" class="vc-no-resize"><?= e($activeEncounter['nursing_observations'] ?? '') ?></textarea>
                        </div>
                      </div>

                      <div class="vc-actions-end">
                        <button type="submit" class="vc-btn vc-btn-primary" data-intake-submit-status="COMPLETED">Complete Initial Assessment</button>
                      </div>
                    </form>
                  <?php endif; ?>
                <?php endif; ?>
              </div>
            </div>
          </div>
        </article>

        <?php if (!$isAssistantOnly): ?>
        <!-- SECTION 02: VETERINARY EXAMINATION -->
        <article class="vc-card vc-sec-acc <?= !$sec02Unlocked ? 'is-locked' : '' ?>" id="section-02" data-vc-sec-acc data-locked="<?= !$sec02Unlocked ? '1' : '0' ?>">
          <button
            type="button"
            class="vc-sec-acc-trigger"
            data-vc-sec-trigger
            aria-expanded="false"
            aria-controls="section-02-body"
            <?= !$sec02Unlocked ? 'disabled aria-disabled="true"' : '' ?>
          >
            <span class="vc-sec-acc-left">
              <span class="vc-sec-num" aria-hidden="true" title="Veterinary Examination">
                <svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round">
                  <path d="M4 3v5a5 5 0 0 0 10 0V3"/>
                  <path d="M9 13v2a5 5 0 0 0 10 0v-2"/>
                  <circle cx="19" cy="11" r="2"/>
                  <path d="M4 3h2M12 3h2"/>
                </svg>
              </span>
              <span class="vc-sec-acc-title-wrap">
                <span class="vc-sec-title-line">
                  <span class="vc-section-title">Veterinary Examination</span>
                  <span class="vc-sec-role">Veterinarian</span>
                  <?php if ($sec02Attribution !== ''): ?>
                    <span class="vc-sec-attrib"><?= e($sec02Attribution) ?></span>
                  <?php endif; ?>
                </span>
                <span class="vc-sec-summary"><?= e($sec02Summary) ?></span>
              </span>
            </span>
            <span class="vc-sec-acc-right">
              <span class="vc-badge <?= $sec02BadgeClass ?>"><?= e($sec02StatusLabel) ?></span>
              <?php if ($sec02Unlocked): ?>
                <span class="vc-acc-chevron" aria-hidden="true"><?= $chevronSvg ?></span>
              <?php endif; ?>
            </span>
          </button>

          <?php if ($sec02Unlocked): ?>
            <div class="vc-sec-acc-panel" id="section-02-body" aria-hidden="true">
              <div class="vc-sec-acc-panel-inner">
                <div class="vc-sec-acc-content">
                  <?php if ($isLegacy034): ?>
                    <div class="vc-clinical-note">
                      <p><?= nl2br(e($rec['physical_notes'] ?? 'No legacy physical exam notes.')) ?></p>
                    </div>
                  <?php elseif ($activeEncounter): ?>
                    <?php if ($activeEncLocked || !$canWriteExam || $sec02CompletedForActive): ?>
                      <div class="vc-clinical-note">
                        <p><?= nl2br(e($activeEncounter['vet_exam_findings'] ?? 'No examination findings recorded for this visit yet.')) ?></p>
                      </div>
                      <?php if (!empty($activeEncounter['examined_by_name'])): ?>
                        <p class="vc-muted" style="margin:0.5rem 0 0;">Examined by <?= e($activeEncounter['examined_by_name']) ?> · <?= e(VetClinicalSettingsService::formatForClinic((string)$activeEncounter['examined_at'], $tz)) ?></p>
                      <?php endif; ?>
                    <?php else: ?>
                      <form method="post" action="/vet/clinical/encounters/<?= $activeEncId ?>/exam">
                        <?= CSRF::field() ?>
                        <div class="vc-field">
                          <label for="vet_exam_findings">Physical Examination Findings *</label>
                          <textarea id="vet_exam_findings" name="vet_exam_findings" rows="10" class="vc-sec02-textarea" required><?= e($activeEncounter['vet_exam_findings'] ?? '') ?></textarea>
                        </div>
                        <div class="vc-actions-end">
                          <button type="submit" class="vc-btn vc-btn-primary">Save Vet Exam</button>
                        </div>
                      </form>
                    <?php endif; ?>
                  <?php endif; ?>
                </div>
              </div>
            </div>
          <?php endif; ?>
        </article>

        <!-- SECTION 03: CLINICAL ASSESSMENT & CARE PLAN -->
        <article class="vc-card vc-sec-acc <?= !$sec03Unlocked ? 'is-locked' : '' ?>" id="section-03" data-vc-sec-acc data-locked="<?= !$sec03Unlocked ? '1' : '0' ?>">
          <button
            type="button"
            class="vc-sec-acc-trigger"
            data-vc-sec-trigger
            aria-expanded="false"
            aria-controls="section-03-body"
            <?= !$sec03Unlocked ? 'disabled aria-disabled="true"' : '' ?>
          >
            <span class="vc-sec-acc-left">
              <span class="vc-sec-num" aria-hidden="true" title="Clinical Assessment &amp; Care Plan">
                <svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round">
                  <path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/>
                  <polyline points="14 2 14 8 20 8"/>
                  <path d="m9 15 2 2 4-4"/>
                </svg>
              </span>
              <span class="vc-sec-acc-title-wrap">
                <span class="vc-sec-title-line">
                  <span class="vc-section-title">Clinical Assessment &amp; Care Plan</span>
                  <span class="vc-sec-role">Veterinarian</span>
                  <?php if ($sec03Attribution !== ''): ?>
                    <span class="vc-sec-attrib"><?= e($sec03Attribution) ?></span>
                  <?php endif; ?>
                </span>
                <span class="vc-sec-summary"><?= e($sec03Summary) ?></span>
              </span>
            </span>
            <span class="vc-sec-acc-right">
              <span class="vc-badge <?= $sec03BadgeClass ?>"><?= e($sec03StatusLabel) ?></span>
              <?php if ($sec03Unlocked): ?>
                <span class="vc-acc-chevron" aria-hidden="true"><?= $chevronSvg ?></span>
              <?php endif; ?>
            </span>
          </button>

          <?php if ($sec03Unlocked): ?>
            <div class="vc-sec-acc-panel" id="section-03-body" aria-hidden="true">
              <div class="vc-sec-acc-panel-inner">
                <div class="vc-sec-acc-content">
                  <?php if ($isLegacy034): ?>
                    <div class="vc-assessment-grid" style="margin-bottom:0.85rem;">
                      <div class="vc-assessment-pane">
                        <div class="vc-assessment-label">Legacy Assessment</div>
                        <p class="vc-assessment-text"><?= nl2br(e($rec['soap_assessment'] ?? '—')) ?></p>
                      </div>
                      <div class="vc-assessment-pane">
                        <div class="vc-assessment-label">Legacy Plan</div>
                        <p class="vc-assessment-text"><?= nl2br(e($rec['soap_plan'] ?? '—')) ?></p>
                      </div>
                    </div>
                  <?php endif; ?>

                  <?php if (!empty($rec['declined_diagnostics_notes'])): ?>
                    <div class="vc-notice vc-notice-warn" style="margin-bottom:0.85rem;">
                      <strong>Declined Diagnostics:</strong> <?= nl2br(e($rec['declined_diagnostics_notes'])) ?>
                    </div>
                  <?php endif; ?>

                  <?php if ($assessmentTabs !== []): ?>
                    <div class="vc-entry-list" style="margin-bottom:1rem;">
                      <?php foreach ($assessmentTabs as $tab):
                        $ed = $tab['snapshot']['event_details'] ?? [];
                        $tabStageRaw = strtoupper((string)($tab['assessment_stage'] ?? 'PRELIMINARY'));
                        [$tabStageLbl, $tabStageCls] = match ($tabStageRaw) {
                            'CONFIRMED' => ['Confirmed', 'vc-badge-ok'],
                            'INTERIM' => ['Interim', 'vc-badge-warn'],
                            default => ['Preliminary', 'vc-badge-info'],
                        };
                      ?>
                        <div class="vc-entry-card">
                          <div class="vc-entry-head">
                            <span class="vc-badge <?= $tabStageCls ?>"><?= e($tabStageLbl) ?></span>
                            <span class="vc-muted vc-sec03-author-meta">
                              <span><?= e($tab['actor_name']) ?></span>
                              <span class="vc-role-pill <?= (($tab['actor_role'] ?? 'Veterinarian') === 'Vet Nurse') ? 'vc-role-pill--nurse' : 'vc-role-pill--vet' ?>"><?= e((string)($tab['actor_role'] ?? 'Veterinarian')) ?></span>
                              <span aria-hidden="true">·</span>
                              <span><?= e(VetClinicalSettingsService::formatForClinic((string)($ed['recorded_at_utc'] ?? $tab['created_at']), $tz)) ?></span>
                            </span>
                          </div>
                          <div class="vc-assessment-grid">
                            <?php if (!empty($ed['diagnosis_or_assessment'])): ?>
                              <div class="vc-assessment-pane">
                                <div class="vc-assessment-label">Assessment / Diagnosis</div>
                                <p class="vc-assessment-text"><?= nl2br(e($ed['diagnosis_or_assessment'])) ?></p>
                              </div>
                            <?php endif; ?>
                            <?php if (!empty($ed['care_plan'])): ?>
                              <div class="vc-assessment-pane">
                                <div class="vc-assessment-label">Care Plan</div>
                                <p class="vc-assessment-text"><?= nl2br(e($ed['care_plan'])) ?></p>
                              </div>
                            <?php endif; ?>
                          </div>
                        </div>
                      <?php endforeach; ?>
                    </div>
                  <?php endif; ?>

                  <?php if ($hasConfirmedAssessment): ?>
                    <div class="vc-confirmed-bar" data-vc-sec03-confirmed-summary>
                      <span class="vc-confirmed-bar-main">
                        <span class="vc-confirmed-bar-icon" aria-hidden="true">&#10003;</span>
                        <span>Final Diagnosis &amp; Care Plan confirmed</span>
                      </span>
                      <span class="vc-confirmed-bar-meta">
                        <?= e($latestConfirmedTab['actor_name'] ?? 'Veterinarian') ?>
                        <span class="vc-role-pill vc-role-pill--vet"><?= e((string)($latestConfirmedTab['actor_role'] ?? 'Veterinarian')) ?></span>
                        &middot; <?= e(VetClinicalSettingsService::formatForClinic((string)($confirmedDetails['recorded_at_utc'] ?? $latestConfirmedTab['created_at']), $tz)) ?>
                      </span>
                    </div>
                  <?php elseif ($isOpen && $isVet && $assessmentTabs !== []): ?>
                    <div class="vc-inline-confirm vc-sec03-confirm-pending" data-vc-sec03-quick-confirm>
                      <div class="vc-sec03-confirm-head">
                        <h3>Confirm Final Diagnosis &amp; Care Plan</h3>
                        <span class="vc-badge vc-badge-warn">Pending Finalization Prerequisite</span>
                      </div>
                      <form method="post" action="/vet/clinical/consultations/<?= $recordId ?>/assessment">
                        <?= CSRF::field() ?>
                        <input type="hidden" name="assessment_stage" value="CONFIRMED">
                        <?php if ($activeEncId > 0): ?>
                          <input type="hidden" name="encounter_id" value="<?= $activeEncId ?>">
                        <?php endif; ?>
                        <div class="vc-sec03-confirm-stack">
                          <div class="vc-field">
                            <label for="inline_confirmed_dx">Confirmed Diagnosis *</label>
                            <textarea id="inline_confirmed_dx" name="diagnosis_or_assessment" rows="11" class="vc-sec03-confirm-textarea" placeholder="Enter final confirmed diagnosis..." required></textarea>
                          </div>
                          <div class="vc-field" style="margin-bottom:0;">
                            <label for="inline_confirmed_plan">Confirmed Care Plan *</label>
                            <textarea id="inline_confirmed_plan" name="care_plan" rows="11" class="vc-sec03-confirm-textarea" placeholder="Enter final confirmed care plan..." required></textarea>
                          </div>
                        </div>
                        <div class="vc-actions-end">
                          <button type="submit" class="vc-btn vc-btn-confirm-amber">Confirm Final Diagnosis &amp; Care Plan</button>
                        </div>
                      </form>
                    </div>
                  <?php elseif ($isOpen && $isVet): ?>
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
                              <option value="<?= e($st) ?>" <?= $rec['assessment_stage'] === $st ? 'selected' : '' ?>><?= e(ucfirst(strtolower($st))) ?></option>
                            <?php endforeach; ?>
                          </select>
                        </div>
                        <div class="vc-field">
                          <label for="declined_diagnostics_notes">Declined Diagnostics Notes (Optional)</label>
                          <input id="declined_diagnostics_notes" name="declined_diagnostics_notes" type="text" value="<?= e($rec['declined_diagnostics_notes'] ?? '') ?>" placeholder="Document any tests declined by the owner...">
                        </div>
                      </div>
                      <div class="vc-grid-2">
                        <div class="vc-field">
                          <label for="diagnosis_or_assessment">Clinical Assessment / Diagnosis</label>
                          <textarea id="diagnosis_or_assessment" name="diagnosis_or_assessment" rows="11" class="vc-sec03-textarea"></textarea>
                        </div>
                        <div class="vc-field">
                          <label for="care_plan">Care Plan</label>
                          <textarea id="care_plan" name="care_plan" rows="11" class="vc-sec03-textarea"></textarea>
                        </div>
                      </div>
                      <div class="vc-actions-end">
                        <button type="submit" class="vc-btn vc-btn-primary">Save Assessment Entry</button>
                      </div>
                    </form>
                  <?php endif; ?>
                </div>
              </div>
            </div>
          <?php endif; ?>
        </article>
        <?php endif; // !$isAssistantOnly (Sections 02 & 03) ?>

        <!-- SECTION 04: TREATMENT & MEDICATION RECORD -->
        <article class="vc-card vc-sec-acc <?= !$sec04Unlocked ? 'is-locked' : '' ?> <?= ($isNurseLed && $isOpen && $treatments === []) ? 'vc-sec-acc--required' : '' ?>" id="section-04" data-vc-sec-acc data-locked="<?= !$sec04Unlocked ? '1' : '0' ?>">
          <button
            type="button"
            class="vc-sec-acc-trigger"
            data-vc-sec-trigger
            aria-expanded="false"
            aria-controls="section-04-body"
            <?= !$sec04Unlocked ? 'disabled aria-disabled="true"' : '' ?>
          >
            <span class="vc-sec-acc-left">
              <span class="vc-sec-num" aria-hidden="true" title="Treatment &amp; Medication Record">
                <svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round">
                  <path d="m18 2 4 4"/>
                  <path d="m17 7 3-3"/>
                  <path d="M19 9 8.7 19.3c-1 1-2.5 1-3.4 0l-.6-.6c-1-1-1-2.5 0-3.4L15 5"/>
                  <path d="m9 11 4 4"/>
                  <path d="m5 19-3 3"/>
                  <path d="m14 4 6 6"/>
                </svg>
              </span>
              <span class="vc-sec-acc-title-wrap">
                <span class="vc-sec-title-line">
                  <span class="vc-section-title">Treatment &amp; Medication Record (In-Clinic)</span>
                  <span class="vc-sec-role">Clinical Team</span>
                  <?php if ($sec04Attribution !== ''): ?>
                    <span class="vc-sec-attrib"><?= e($sec04Attribution) ?></span>
                  <?php endif; ?>
                </span>
                <span class="vc-sec-summary"><?= e($sec04Summary) ?></span>
              </span>
            </span>
            <span class="vc-sec-acc-right">
              <span class="vc-badge <?= $sec04BadgeClass ?>"><?= e($sec04StatusLabel) ?></span>
              <?php if ($sec04Unlocked): ?>
                <span class="vc-acc-chevron" aria-hidden="true"><?= $chevronSvg ?></span>
              <?php endif; ?>
            </span>
          </button>

          <?php if ($sec04Unlocked): ?>
            <div class="vc-sec-acc-panel" id="section-04-body" aria-hidden="true">
              <div class="vc-sec-acc-panel-inner">
                <div class="vc-sec-acc-content">
                  <div class="vc-subhead-row">
                    <div class="vc-emr-group-label" style="margin-bottom:0;">Logged Treatments &amp; Medications</div>
                    <?php if ($canWriteTreatment && !$activeEncLocked): ?>
                      <button type="button" class="vc-btn vc-btn-secondary vc-btn-sm" data-vc-treat-open>+ Add Treatment</button>
                    <?php endif; ?>
                  </div>

                  <?php if ($treatments === []): ?>
                    <div class="vc-rx-empty">No in-clinic treatments logged yet.</div>
                  <?php else: ?>
                    <div class="vc-tx-list">
                      <?php foreach ($treatments as $t):
                        $txMetaParts = [];
                        if (!empty($t['dosage_or_details'])) {
                            $txMetaParts[] = trim((string)$t['dosage_or_details']);
                        }
                        if (!empty($t['route'])) {
                            $txMetaParts[] = trim((string)$t['route']);
                        }
                        if (!empty($t['batch_lot_number'])) {
                            $txMetaParts[] = 'Lot: ' . trim((string)$t['batch_lot_number']);
                        }
                      ?>
                        <div class="vc-tx-item">
                          <div class="vc-tx-head">
                            <div class="vc-tx-title-wrap">
                              <strong class="vc-tx-name"><?= e($t['treatment_name']) ?></strong>
                              <span class="vc-tx-type"><?= e($treatmentTypes[$t['treatment_type']] ?? $t['treatment_type']) ?></span>
                            </div>
                            <div class="vc-tx-badges">
                              <?php if ((int)$t['is_locked'] === 1): ?>
                                <span class="vc-lock-icon" title="Locked"><?= $lockSvg ?></span>
                              <?php endif; ?>
                            </div>
                          </div>
                          <?php if ($txMetaParts !== []): ?>
                            <div class="vc-tx-details"><?= e(implode(' · ', $txMetaParts)) ?></div>
                          <?php endif; ?>
                          <?php if (!empty($t['clinical_notes'])): ?>
                            <div class="vc-tx-notes"><?= e($t['clinical_notes']) ?></div>
                          <?php endif; ?>
                          <div class="vc-tx-foot">
                            <?= e($t['administered_by_name'] ?? 'Clinical Staff') ?> &middot; <?= e(VetClinicalSettingsService::formatForClinic($t['administered_at'] ?? null, $tz)) ?>
                          </div>
                        </div>
                      <?php endforeach; ?>
                    </div>
                  <?php endif; ?>
                </div>
              </div>
            </div>
          <?php endif; ?>
        </article>

        <?php if (!$isAssistantOnly): ?>
        <!-- SECTION 05: DIAGNOSTIC TESTS & RESULTS -->
        <article class="vc-card vc-sec-acc" id="section-05" data-vc-sec-acc data-locked="0">
          <button type="button" class="vc-sec-acc-trigger" data-vc-sec-trigger aria-expanded="false" aria-controls="section-05-body">
            <span class="vc-sec-acc-left">
              <span class="vc-sec-num" aria-hidden="true" title="Diagnostic Tests &amp; Results">
                <svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round">
                  <path d="M9 3h6"/>
                  <path d="M10 3v6.2l-5.2 8.3A2 2 0 0 0 6.5 21h11a2 2 0 0 0 1.7-3.5L14 9.2V3"/>
                  <path d="M7.5 15h9"/>
                </svg>
              </span>
              <span class="vc-sec-acc-title-wrap">
                <span class="vc-sec-title-line">
                  <span class="vc-section-title">Diagnostic Tests &amp; Results</span>
                  <span class="vc-sec-role">Clinical Team</span>
                  <?php if ($sec05Attribution !== ''): ?>
                    <span class="vc-sec-attrib"><?= e($sec05Attribution) ?></span>
                  <?php endif; ?>
                </span>
                <span class="vc-sec-summary"><?= e($sec05Summary) ?></span>
              </span>
            </span>
            <span class="vc-sec-acc-right">
              <span class="vc-badge <?= $sec05BadgeClass ?>"><?= e($sec05StatusLabel) ?></span>
              <span class="vc-acc-chevron" aria-hidden="true"><?= $chevronSvg ?></span>
            </span>
          </button>

          <div class="vc-sec-acc-panel" id="section-05-body" aria-hidden="true">
            <div class="vc-sec-acc-panel-inner">
              <div class="vc-sec-acc-content">
                <!-- Ordered Tests Header + Order Modal Trigger (Vet Only) -->
                <div class="vc-subhead-row" style="margin-bottom:0.75rem;">
                  <div class="vc-emr-group-label" style="margin-bottom:0;">Ordered Diagnostic Tests</div>
                  <?php if ($isOpen && $isVet): ?>
                    <button type="button" class="vc-btn vc-btn-primary vc-btn-sm" data-vc-diag-order-open>
                      + Order Diagnostic Test
                    </button>
                  <?php endif; ?>
                </div>

                <!-- 1. Ordered Tests List (Always First) -->
                <?php if ($diagnostics === []): ?>
                  <div class="vc-diag-empty">
                    <p class="vc-empty" style="margin:0;">No diagnostic tests ordered yet.</p>
                  </div>
                <?php else: ?>
                  <div class="vc-entry-list vc-diag-list">
                    <?php foreach ($diagnostics as $diag):
                      $tid = (int)$diag['diagnostic_test_id'];
                      $dStatus = strtoupper((string)$diag['status']);
                      $isCancelled = ($dStatus === 'CANCELLED');
                      $activeFiles = [];
                      $supersededFiles = [];
                      foreach (($diag['report_files'] ?? []) as $rf) {
                          if ((int)$rf['is_active'] === 1) {
                              $activeFiles[] = $rf;
                          } else {
                              $supersededFiles[] = $rf;
                          }
                      }
                      $hasUploadedReport = ($activeFiles !== [] || $dStatus === 'RESULTS_SUBMITTED' || $dStatus === 'COMPLETED');
                      $hasAnyReport = ($activeFiles !== [] || $supersededFiles !== []);
                      if ($isCancelled) {
                          $dStatusLbl = 'Cancelled';
                          $dBadge = 'vc-badge-danger';
                      } elseif ($hasUploadedReport) {
                          $dStatusLbl = 'Result Uploaded';
                          $dBadge = 'vc-badge-ok';
                      } else {
                          $dStatusLbl = 'Awaiting Results';
                          $dBadge = 'vc-badge-warn';
                      }
                      $locRaw = strtoupper((string)($diag['testing_location'] ?? 'IN_HOUSE'));
                      $locLabel = $locRaw === 'EXTERNAL_REFERRAL' ? 'External Referral' : 'In-House';
                      $catLabel = $diagnosticCategories[$diag['test_category']] ?? $diag['test_category'];
                      $isAbnormal = !empty($diag['is_abnormal']);
                    ?>
                      <div class="vc-entry-card vc-diag-card <?= $isCancelled ? 'is-cancelled' : '' ?>">
                        <div class="vc-entry-head">
                          <div>
                            <div class="vc-diag-title-row">
                              <strong><?= e($diag['test_name']) ?></strong>
                              <?php if ($isAbnormal && !$isCancelled): ?>
                                <span class="vc-badge vc-badge-danger">Abnormal</span>
                              <?php endif; ?>
                            </div>
                            <div class="vc-muted vc-diag-meta">
                              <?= e($catLabel) ?> · <?= e($locLabel) ?>
                              <?php if ($locRaw === 'EXTERNAL_REFERRAL' && !empty($diag['suggested_facility_name'])): ?>
                                · <?= e($diag['suggested_facility_name']) ?>
                              <?php endif; ?>
                            </div>
                          </div>
                          <span class="vc-badge <?= $dBadge ?>"><?= e($dStatusLbl) ?></span>
                        </div>

                        <?php if (!$isCancelled): ?>
                          <div class="vc-diag-body">
                            <?php if ($activeFiles === [] && $supersededFiles === []): ?>
                              <div class="vc-diag-pending-row">
                                <span class="vc-muted">No report uploaded yet</span>
                                <div class="vc-diag-card-actions">
                                  <?php if ($canUploadReport): ?>
                                    <button
                                      type="button"
                                      class="vc-btn vc-btn-secondary vc-btn-sm"
                                      data-vc-report-open-upload
                                      data-test-id="<?= $tid ?>"
                                      data-test-name="<?= e($diag['test_name']) ?>"
                                      data-test-location="<?= e($locRaw) ?>"
                                      data-facility-name="<?= e((string)($diag['suggested_facility_name'] ?? '')) ?>"
                                    >Upload Report</button>
                                  <?php endif; ?>
                                  <?php if ($isOpen && $isVet && !$hasAnyReport): ?>
                                    <form method="post" action="/vet/clinical/diagnostics/<?= $tid ?>/cancel" data-vc-diag-cancel-form style="display:inline;">
                                      <?= CSRF::field() ?>
                                      <button type="submit" class="vc-btn vc-btn-ghost-danger vc-btn-sm">Cancel Order</button>
                                    </form>
                                  <?php endif; ?>
                                </div>
                              </div>
                            <?php else: ?>
                              <div class="vc-diag-files-wrap">
                                <?php foreach ($activeFiles as $rf):
                                  $rfId = (int)$rf['report_file_id'];
                                  $uRole = (string)($rf['uploaded_by_role'] ?? 'Veterinarian');
                                  $uRoleCls = $uRole === 'Vet Nurse' ? 'vc-role-pill--nurse' : 'vc-role-pill--vet';
                                  $uDateManila = (string)($rf['uploaded_at_manila'] ?? VetClinicalSettingsService::formatForClinic((string)($rf['uploaded_at'] ?? ''), 'Asia/Manila', 'M j, Y · g:i A'));
                                ?>
                                  <div class="vc-diag-file-chip">
                                    <div class="vc-diag-file-info">
                                      <div class="vc-diag-file-name-row">
                                        <span class="vc-diag-file-name"><?= e($rf['original_filename']) ?></span>
                                        <span class="vc-badge vc-badge-ok">v<?= (int)$rf['version_number'] ?></span>
                                      </div>
                                      <div class="vc-diag-file-meta vc-muted">
                                        <span><?= e($uDateManila) ?></span>
                                        <span aria-hidden="true">·</span>
                                        <span><?= e((string)($rf['uploaded_by_name'] ?? 'Clinical Staff')) ?></span>
                                        <span class="vc-role-pill <?= $uRoleCls ?>"><?= e($uRole) ?></span>
                                      </div>
                                    </div>
                                    <div class="vc-diag-file-actions">
                                      <a href="/vet/clinical/reports/<?= $rfId ?>/download" target="_blank" rel="noopener" class="vc-btn vc-btn-secondary vc-btn-sm">View</a>
                                      <?php if ($canUploadReport): ?>
                                        <button
                                          type="button"
                                          class="vc-btn vc-btn-secondary vc-btn-sm"
                                          data-vc-report-open-supersede
                                          data-report-id="<?= $rfId ?>"
                                          data-test-id="<?= $tid ?>"
                                          data-test-name="<?= e($diag['test_name']) ?>"
                                          data-test-location="<?= e($locRaw) ?>"
                                          data-facility-name="<?= e((string)($rf['external_facility_name'] ?? ($diag['suggested_facility_name'] ?? ''))) ?>"
                                        >Supersede</button>
                                      <?php endif; ?>
                                      <?php if ($isOpen && $isVet): ?>
                                        <form method="post" action="/vet/clinical/diagnostics/<?= $tid ?>/abnormal" style="display:inline;">
                                          <?= CSRF::field() ?>
                                          <input type="hidden" name="is_abnormal" value="<?= $isAbnormal ? '0' : '1' ?>">
                                          <button type="submit" class="vc-btn vc-btn-sm <?= $isAbnormal ? 'vc-btn-danger-outline' : 'vc-btn-secondary' ?>">
                                            <?= $isAbnormal ? 'Clear Abnormal' : 'Flag Abnormal' ?>
                                          </button>
                                        </form>
                                      <?php endif; ?>
                                    </div>
                                  </div>
                                <?php endforeach; ?>

                                <?php if ($supersededFiles !== []): ?>
                                  <details class="vc-superseded-details">
                                    <summary class="vc-superseded-summary">Historical superseded versions (<?= count($supersededFiles) ?>)</summary>
                                    <div class="vc-superseded-block">
                                      <?php foreach ($supersededFiles as $rf): $rfId = (int)$rf['report_file_id']; ?>
                                        <div class="vc-report-item is-superseded">
                                          <div class="vc-report-item-row">
                                            <a href="/vet/clinical/reports/<?= $rfId ?>/download" target="_blank" rel="noopener"><?= e($rf['original_filename']) ?></a>
                                            <span class="vc-badge vc-badge-muted">v<?= (int)$rf['version_number'] ?> Superseded</span>
                                          </div>
                                          <?php if (!empty($rf['superseded_reason'])): ?>
                                            <div class="vc-muted" style="font-size:0.78rem;">Reason: <?= e($rf['superseded_reason']) ?></div>
                                          <?php endif; ?>
                                        </div>
                                      <?php endforeach; ?>
                                    </div>
                                  </details>
                                <?php endif; ?>
                              </div>
                            <?php endif; ?>
                          </div>
                        <?php endif; ?>
                      </div>
                    <?php endforeach; ?>
                  </div>
                <?php endif; ?>

                <!-- Digital Referral Slip Preview (when external referrals exist) -->
                <?php if ($referralGroups !== []): ?>
                  <div class="vc-referral-slip" style="margin-top:0.85rem;">
                    <strong>Digital Referral Slip Preview</strong>
                    <div class="vc-muted">
                      Customer ID: #<?= (int)$rec['customer_id'] ?> · Patient: <?= e($rec['pet_name']) ?>
                      <?php if (!empty($settings['vet_lab_receiving_email'])): ?>
                        · Clinic Lab Email: <strong><?= e($settings['vet_lab_receiving_email']) ?></strong>
                      <?php endif; ?>
                    </div>
                    <?php foreach ($referralGroups as $facLabel => $gTests): $first = $gTests[0]; ?>
                      <div style="margin-top:0.5rem;">
                        <strong><?= e($facLabel) ?></strong>
                        <?php if (!empty($first['prep_instructions'])): ?>
                          <div class="vc-muted">Prep: <?= e($first['prep_instructions']) ?></div>
                        <?php endif; ?>
                        <div class="vc-muted">Tests: <?= e(implode(', ', array_column($gTests, 'test_name'))) ?></div>
                      </div>
                    <?php endforeach; ?>
                  </div>
                <?php endif; ?>
              </div>
            </div>
          </div>
        </article>

        <!-- SECTION 06: PRESCRIPTIONS & DISCHARGE INSTRUCTIONS -->
        <article class="vc-card vc-sec-acc <?= !$sec06Unlocked ? 'is-locked' : '' ?>" id="section-06" data-vc-sec-acc data-locked="<?= !$sec06Unlocked ? '1' : '0' ?>">
          <button
            type="button"
            class="vc-sec-acc-trigger"
            data-vc-sec-trigger
            aria-expanded="false"
            aria-controls="section-06-body"
            <?= !$sec06Unlocked ? 'disabled aria-disabled="true"' : '' ?>
          >
            <span class="vc-sec-acc-left">
              <span class="vc-sec-num" aria-hidden="true" title="Prescriptions &amp; Discharge Instructions">
                <svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round">
                  <path d="m10.5 20.5 10-10a4.95 4.95 0 1 0-7-7l-10 10a4.95 4.95 0 1 0 7 7Z"/>
                  <path d="m8.5 8.5 7 7"/>
                </svg>
              </span>
              <span class="vc-sec-acc-title-wrap">
                <span class="vc-sec-title-line">
                  <span class="vc-section-title">Prescriptions &amp; Discharge Instructions</span>
                  <span class="vc-sec-role">Veterinarian</span>
                  <?php if ($sec06Attribution !== ''): ?>
                    <span class="vc-sec-attrib"><?= e($sec06Attribution) ?></span>
                  <?php endif; ?>
                </span>
                <span class="vc-sec-summary"><?= e($sec06Summary) ?></span>
              </span>
            </span>
            <span class="vc-sec-acc-right">
              <span class="vc-badge <?= $sec06BadgeClass ?>"><?= e($sec06StatusLabel) ?></span>
              <?php if ($sec06Unlocked): ?>
                <span class="vc-acc-chevron" aria-hidden="true"><?= $chevronSvg ?></span>
              <?php endif; ?>
            </span>
          </button>

          <?php if ($sec06Unlocked): ?>
            <div class="vc-sec-acc-panel" id="section-06-body" aria-hidden="true">
              <div class="vc-sec-acc-panel-inner">
                <div class="vc-sec-acc-content">
                  <!-- Take-Home Prescriptions -->
                  <div class="vc-emr-group">
                    <div class="vc-subhead-row">
                      <div class="vc-emr-group-label" style="margin-bottom:0;">Prescriptions</div>
                      <?php if ($isOpen && $isVet): ?>
                        <button type="button" class="vc-btn vc-btn-secondary vc-btn-sm" data-vc-rx-open-add>+ Add Medication</button>
                      <?php endif; ?>
                    </div>
                    <?php if ($prescriptions === []): ?>
                      <div class="vc-rx-empty">
                        <?php if ($isOpen && $isVet): ?>
                          No take-home medications added. Leave blank if none are needed.
                        <?php else: ?>
                          No take-home medications added.
                        <?php endif; ?>
                      </div>
                    <?php else: ?>
                      <div class="vc-entry-list" style="margin-bottom:1rem;">
                        <?php foreach ($prescriptions as $rx):
                          $rxId = (int)$rx['prescription_id'];
                          $rxPayload = [
                              'prescription_id' => $rxId,
                              'prescription_number' => (string)$rx['prescription_number'],
                              'medication_name' => (string)$rx['medication_name'],
                              'quantity' => (string)($rx['quantity'] ?? ''),
                              'route' => (string)($rx['route'] ?? 'Oral (PO)'),
                              'dosage' => (string)$rx['dosage'],
                              'frequency' => (string)$rx['frequency'],
                              'duration' => (string)$rx['duration'],
                              'instructions' => (string)($rx['instructions'] ?? ''),
                              'is_clinic_pickup_only' => !empty($rx['is_clinic_pickup_only']) ? 1 : 0,
                          ];
                        ?>
                          <div
                            class="vc-rx-card vc-rx-card--clickable"
                            role="button"
                            tabindex="0"
                            data-vc-rx-card
                            data-rx-json="<?= e(json_encode($rxPayload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)) ?>"
                          >
                            <div class="vc-rx-card-head" style="margin-bottom:6px;">
                              <div class="vc-rx-med-title">
                                <strong><?= e($rx['medication_name']) ?></strong>
                                <?php if (!empty($rx['quantity'])): ?>
                                  <span class="vc-rx-qty">Qty: <?= e($rx['quantity']) ?></span>
                                <?php endif; ?>
                                <span class="vc-rx-number"><?= e($rx['prescription_number']) ?></span>
                              </div>
                              <?php if (!empty($rx['is_clinic_pickup_only'])): ?>
                                <span class="vc-badge vc-badge-pickup" style="margin-top:0;">Clinic Pickup Only</span>
                              <?php endif; ?>
                            </div>

                            <div class="vc-rx-summary-line" style="margin-bottom:0;">
                              <span><?= e($rx['dosage']) ?> · <?= e($rx['frequency']) ?> · <?= e($rx['duration']) ?></span>
                              <span class="vc-emr-sep" aria-hidden="true">|</span>
                              <span>Route: <strong><?= e($rx['route']) ?></strong></span>
                            </div>
                          </div>
                        <?php endforeach; ?>
                      </div>
                    <?php endif; ?>
                  </div>

                  <!-- Home Care & Warning Signs -->
                  <div class="vc-emr-group vc-subblock">
                    <div class="vc-emr-group-label">Home Care &amp; Warning Signs</div>
                    <?php if ($isOpen && $isVet && !$sec06DischargeCompleted): ?>
                      <?php
                        $currentFollowUpText = trim((string)($rec['follow_up_instructions'] ?? ''));
                        $isFollowUpRecommended = !empty($rec['revisit_required']) || $currentFollowUpText !== '';
                      ?>
                      <form method="post" action="/vet/clinical/consultations/<?= $recordId ?>/discharge">
                        <?= CSRF::field() ?>
                        <?php if ($activeEncId > 0): ?>
                          <input type="hidden" name="visit_id" value="<?= $activeEncId ?>">
                        <?php endif; ?>
                        <div class="vc-grid-2 vc-discharge-grid">
                          <div class="vc-field">
                            <label for="home_care_instructions">Home Care Instructions <span class="vc-opt-tag">(Optional)</span></label>
                            <textarea id="home_care_instructions" name="home_care_instructions" rows="4" class="vc-discharge-textarea" placeholder="e.g., Bland diet in small portions; rest indoors."><?= e($rec['home_care_instructions'] ?? '') ?></textarea>
                          </div>
                          <div class="vc-field">
                            <label for="warning_signs">Warning Signs <span class="vc-opt-tag">(Optional)</span></label>
                            <textarea id="warning_signs" name="warning_signs" rows="4" class="vc-discharge-textarea" placeholder="e.g., Vomiting, lethargy, or refusal to drink water."><?= e($rec['warning_signs'] ?? '') ?></textarea>
                          </div>
                        </div>
                        <div class="vc-discharge-footer">
                          <div class="vc-followup-toggle-wrap" data-vc-followup-toggle>
                            <label class="vc-followup-check-label">
                              <input type="checkbox" name="revisit_required" value="1" data-vc-followup-checkbox <?= $isFollowUpRecommended ? 'checked' : '' ?>>
                              <span>Recommend follow-up</span>
                            </label>
                            <div class="vc-followup-input-wrap" data-vc-followup-field <?= $isFollowUpRecommended ? '' : 'hidden' ?>>
                              <input
                                type="text"
                                id="follow_up_instructions"
                                name="follow_up_instructions"
                                maxlength="200"
                                value="<?= e($currentFollowUpText) ?>"
                                placeholder="e.g. 24 hrs, 2 days, 1 week, a month"
                                aria-label="Follow-up timeframe"
                                data-vc-followup-text
                                <?= $isFollowUpRecommended ? '' : 'disabled' ?>
                              >
                            </div>
                          </div>
                          <button type="submit" class="vc-btn vc-btn-primary">Save Discharge Instructions</button>
                        </div>
                      </form>
                    <?php else: ?>
                      <div class="vc-grid-2">
                        <div class="vc-note-box">
                          <div class="vc-note-label">Home Care Instructions</div>
                          <p><?= nl2br(e($rec['home_care_instructions'] ?: '—')) ?></p>
                        </div>
                        <div class="vc-note-box vc-note-box--warn">
                          <div class="vc-note-label">Warning Signs</div>
                          <p><?= nl2br(e($rec['warning_signs'] ?: '—')) ?></p>
                        </div>
                      </div>
                      <?php if (!empty($rec['follow_up_instructions']) || !empty($rec['recommended_follow_up_date']) || !empty($rec['revisit_required'])): ?>
                        <div class="vc-note-box" style="margin-top:0.65rem;">
                          <div class="vc-note-label">Recommended Follow-Up</div>
                          <p>
                            <?php if (!empty($rec['follow_up_instructions'])): ?>
                              <?= nl2br(e($rec['follow_up_instructions'])) ?>
                            <?php elseif (!empty($rec['recommended_follow_up_date'])): ?>
                              <?= e($rec['recommended_follow_up_date']) ?>
                            <?php else: ?>
                              Follow-up recommended
                            <?php endif; ?>
                          </p>
                        </div>
                      <?php endif; ?>
                    <?php endif; ?>
                  </div>
                </div>
              </div>
            </div>
          <?php endif; ?>
        </article>
        <?php endif; // !$isAssistantOnly (Sections 05 & 06) ?>

        <!-- POST-FINALIZATION ADDENDA LOG (Chronological Ledger Card) -->
        <?php if ($isSigned && $addenda !== []): ?>
          <article class="vc-card vc-addenda-card" id="addenda">
            <div class="vc-section-head">
              <h2 class="vc-section-title">Post-Finalization Addenda</h2>
              <span class="vc-badge vc-badge-info"><?= count($addenda) ?> <?= count($addenda) === 1 ? 'entry' : 'entries' ?></span>
            </div>
            <div class="vc-addenda-list">
              <?php foreach ($addenda as $idx => $add):
                $seqNum = (int)($add['sequence_number'] ?? ($idx + 1));
                $authorRole = (string)($add['author_role'] ?? 'Veterinarian');
                $rolePillClass = $authorRole === 'Vet Nurse' ? 'vc-role-pill--nurse' : 'vc-role-pill--vet';
                $authorName = (string)($add['author_name'] ?? $authorRole);
                $timeManila = (string)($add['created_at_manila'] ?? VetClinicalSettingsService::formatForClinic((string)($add['created_at'] ?? ''), 'Asia/Manila', 'M j, Y · g:i A'));
                $noteBody = (string)($add['note_body'] ?? '');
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
                  <div class="vc-addendum-body"><?= nl2br(e($noteBody)) ?></div>
                </div>
              <?php endforeach; ?>
            </div>
          </article>
        <?php endif; ?>
      </div>
    </div>

    <!-- RIGHT STICKY RAIL (~30%): Contextual Actions + Patient & Latest Vitals Snapshot -->
    <aside class="vc-emr-rail" aria-label="Consultation Actions and Patient Snapshot">
      <div class="vc-card vc-rail-card">
        <div class="vc-rail-head">
          <h2>Consultation Actions</h2>
        </div>

        <?php if ($showCareTrackBanner): ?>
          <form
            method="post"
            action="/vet/clinical/consultations/<?= $recordId ?>/care-track"
            class="vc-track-toggle-row <?= $isNurseLed ? 'is-on' : '' ?>"
            data-vc-care-track-form
          >
            <?= CSRF::field() ?>
            <?php if ($activeEncId > 0): ?>
              <input type="hidden" name="visit_id" value="<?= $activeEncId ?>">
            <?php endif; ?>
            <input
              type="hidden"
              name="care_track"
              value="<?= $isNurseLed ? VetClinicalWorkflowService::CARE_TRACK_STANDARD : VetClinicalWorkflowService::CARE_TRACK_NURSE_LED ?>"
              data-vc-care-track-input
            >
            <label class="vc-track-toggle-label" for="vc-nurse-led-toggle">
              <span class="vc-track-toggle-text">Nurse-Led Procedure</span>
              <span class="vc-switch">
                <input
                  id="vc-nurse-led-toggle"
                  type="checkbox"
                  role="switch"
                  class="vc-switch-input"
                  data-vc-care-track-toggle
                  <?= $isNurseLed ? 'checked' : '' ?>
                  aria-checked="<?= $isNurseLed ? 'true' : 'false' ?>"
                >
                <span class="vc-switch-slider" aria-hidden="true"></span>
              </span>
            </label>
          </form>
        <?php endif; ?>

        <?php if ($isVet):
          $awaitingLabCount = isset($awaitingLabTestsCount) ? (int)$awaitingLabTestsCount : (int)$diagAwaiting;
          $hasOrderedDiagnostics = false;
          foreach ($diagnostics as $diagCheck) {
              if (strtoupper((string)($diagCheck['status'] ?? '')) !== 'CANCELLED') {
                  $hasOrderedDiagnostics = true;
                  break;
              }
          }
          $canHoldForLab = ($hasOrderedDiagnostics && $awaitingLabCount > 0);
          $finalizeBlockers = is_array($finalizationReadiness['blockers'] ?? null) ? $finalizationReadiness['blockers'] : [];
          $finalizeBtnLabel = $isNurseLed ? 'Finalize Visit' : 'Finalize Record';
        ?>
          <div class="vc-rail-actions">
            <?php if ($isOpen): ?>
              <?php if ($canFinalize): ?>
                <form method="post" action="/vet/clinical/consultations/<?= $recordId ?>/finalize">
                  <?= CSRF::field() ?>
                  <?php if ($activeEncId > 0): ?>
                    <input type="hidden" name="visit_id" value="<?= $activeEncId ?>">
                  <?php endif; ?>
                  <button type="submit" class="vc-btn vc-btn-primary vc-btn-block" data-vc-finalize-btn><?= e($finalizeBtnLabel) ?></button>
                </form>
              <?php else: ?>
                <button
                  type="button"
                  class="vc-btn vc-btn-muted-disabled vc-btn-block"
                  disabled
                  aria-disabled="true"
                  data-vc-finalize-btn
                  title="<?= e(implode(' ', $finalizeBlockers)) ?>"
                ><?= e($finalizeBtnLabel) ?></button>
                <?php if ($finalizeBlockers !== []): ?>
                  <p class="vc-rail-hint" style="margin:0.35rem 0 0.25rem;color:#92400e;background:#fffbeb;border:1px solid #fde68a;border-radius:6px;padding:0.45rem 0.6rem;font-size:0.78rem;line-height:1.4;">
                    <?= e($finalizeBlockers[0]) ?>
                  </p>
                <?php endif; ?>
              <?php endif; ?>

              <?php if ($canHoldForLab): ?>
                <form method="post" action="/vet/clinical/consultations/<?= $recordId ?>/hold">
                  <?= CSRF::field() ?>
                  <?php if ($activeEncId > 0): ?>
                    <input type="hidden" name="visit_id" value="<?= $activeEncId ?>">
                  <?php endif; ?>
                  <button type="submit" class="vc-btn vc-btn-secondary vc-btn-block">Hold for Lab Results</button>
                </form>
              <?php else: ?>
                <button
                  type="button"
                  class="vc-btn vc-btn-muted-disabled vc-btn-block"
                  disabled
                  aria-disabled="true"
                  title="Order a diagnostic test in Section 05 on this visit first"
                >Hold for Lab Results</button>
              <?php endif; ?>
            <?php elseif ($isSigned): ?>
              <button type="button" class="vc-btn vc-btn-primary vc-btn-block" data-vc-addendum-open>+ Add Addendum</button>
            <?php elseif ($isClosedIncomplete): ?>
              <details class="vc-inline-details vc-details-block">
                <summary class="vc-btn vc-btn-primary vc-btn-block">Reopen Visit</summary>
                <form method="post" action="/vet/clinical/consultations/<?= $recordId ?>/reopen" class="vc-inline-popover vc-rail-popover">
                  <?= CSRF::field() ?>
                  <?php if ($activeEncId > 0): ?>
                    <input type="hidden" name="visit_id" value="<?= $activeEncId ?>">
                  <?php endif; ?>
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
          </div>
        <?php elseif ($isNurse):
          $nurseBlockers = is_array($finalizationReadiness['blockers'] ?? null) ? $finalizationReadiness['blockers'] : [];
          $nurseFinalizeBtnLabel = $isNurseLed ? 'Finalize Visit' : 'Finalize Record';
        ?>
          <div class="vc-rail-actions">
            <?php if ($isSigned): ?>
              <button type="button" class="vc-btn vc-btn-primary vc-btn-block" data-vc-addendum-open>+ Add Addendum</button>
            <?php elseif ($isOpen): ?>
              <?php if ($isNurseLed && $canFinalize): ?>
                <form method="post" action="/vet/clinical/consultations/<?= $recordId ?>/finalize">
                  <?= CSRF::field() ?>
                  <?php if ($activeEncId > 0): ?>
                    <input type="hidden" name="visit_id" value="<?= $activeEncId ?>">
                  <?php endif; ?>
                  <button type="submit" class="vc-btn vc-btn-primary vc-btn-block" data-vc-finalize-btn><?= e($nurseFinalizeBtnLabel) ?></button>
                </form>
              <?php else: ?>
                <button
                  type="button"
                  class="vc-btn vc-btn-muted-disabled vc-btn-block"
                  disabled
                  aria-disabled="true"
                  data-vc-finalize-btn
                  title="<?= e(implode(' ', $nurseBlockers)) ?>"
                ><?= e($nurseFinalizeBtnLabel) ?></button>
                <?php if ($nurseBlockers !== []): ?>
                  <p class="vc-rail-hint" style="margin:0.35rem 0 0.25rem;color:#92400e;background:#fffbeb;border:1px solid #fde68a;border-radius:6px;padding:0.45rem 0.6rem;font-size:0.78rem;line-height:1.4;">
                    <?= e($nurseBlockers[0]) ?>
                  </p>
                <?php endif; ?>
              <?php endif; ?>
            <?php else: ?>
              <p class="vc-rail-hint" style="margin-top:0;">Reopening a closed-incomplete visit requires a Veterinarian.</p>
            <?php endif; ?>
          </div>
        <?php else: ?>
          <p class="vc-rail-hint" style="margin-top:0;">Finalization is restricted to Veterinarians. Post-finalization addenda are restricted to Veterinarians and Vet Nurses.</p>
        <?php endif; ?>

        <?php if (!$isClosedIncomplete && !$isAssistantOnly): ?>
          <div class="vc-rail-divider"></div>
          <a href="/vet/clinical/consultations/<?= $recordId ?>/discharge-summary<?= $activeEncId > 0 ? '?visit_id=' . $activeEncId : '' ?>" target="_blank" rel="noopener" class="vc-btn vc-btn-secondary vc-btn-block">
            <?= $isSigned ? 'Print Visit Summary' : 'Preview Draft Summary' ?>
          </a>
        <?php endif; ?>

        <?php if ($isOpen && $isVet): ?>
          <div class="vc-rail-escape-hatch">
            <button type="button" class="vc-rail-danger-link" data-vc-close-incomplete-open>Close as Incomplete...</button>
          </div>
        <?php endif; ?>
      </div>

      <!-- Patient & Latest Vitals Snapshot -->
      <div class="vc-card vc-rail-card">
        <div class="vc-rail-head">
          <h2>Patient &amp; Latest Vitals</h2>
        </div>
        <div class="vc-rail-patient">
          <strong><?= e($rec['pet_name']) ?></strong>
          <?php if ($petSignalmentParts !== []): ?>
            <div class="vc-muted"><?= e(implode(' · ', $petSignalmentParts)) ?></div>
          <?php endif; ?>
        </div>
        <div class="vc-rail-vitals">
          <div class="vc-rail-vital">
            <span>Weight</span>
            <strong><?= isset($latestVitals['weight_kg']) && $latestVitals['weight_kg'] !== null ? e($latestVitals['weight_kg']) . ' kg' : '—' ?></strong>
          </div>
          <div class="vc-rail-vital">
            <span>Temp</span>
            <strong><?= isset($latestVitals['temperature_c']) && $latestVitals['temperature_c'] !== null ? e($latestVitals['temperature_c']) . ' °C' : '—' ?></strong>
          </div>
          <div class="vc-rail-vital">
            <span>Heart Rate</span>
            <strong><?= isset($latestVitals['heart_rate_bpm']) && $latestVitals['heart_rate_bpm'] !== null ? e($latestVitals['heart_rate_bpm']) . ' bpm' : '—' ?></strong>
          </div>
          <div class="vc-rail-vital">
            <span>Resp Rate</span>
            <strong><?= isset($latestVitals['respiratory_rate_rpm']) && $latestVitals['respiratory_rate_rpm'] !== null ? e($latestVitals['respiratory_rate_rpm']) . ' rpm' : '—' ?></strong>
          </div>
        </div>
        <?php if (!empty($latestVitals['visited_at_utc'])): ?>
          <p class="vc-muted" style="margin:0.65rem 0 0;font-size:0.78rem;">
            Latest visit: <?= e(VetClinicalSettingsService::formatForClinic((string)$latestVitals['visited_at_utc'], $tz, 'M j, g:i A')) ?>
          </p>
        <?php endif; ?>
      </div>
    </aside>
  </div>

  <?php if (!$isLegacy034 && $activeEncounter && !$activeEncLocked && $canWriteIntake && !$sec01CompletedForActive): ?>
    <!-- On-Demand Modal: Omitted Vital Measurements Reason Required -->
    <div
      id="vc-omission-modal"
      class="vc-modal-backdrop"
      role="dialog"
      aria-modal="true"
      aria-labelledby="vc-omission-modal-title"
      data-vc-omission-modal
      hidden
    >
      <div class="vc-modal-dialog" style="max-width: 540px;">
        <div class="vc-modal-header">
          <div>
            <h2 id="vc-omission-modal-title">Omitted Measurements: Reason Required</h2>
            <p class="vc-muted" style="margin: 0.25rem 0 0;">Provide a brief clinical reason for each vital sign left blank before completing intake.</p>
          </div>
          <button type="button" class="vc-modal-close" data-vc-omission-close aria-label="Close modal">&times;</button>
        </div>
        <div class="vc-modal-body">
          <div class="vc-warn-box" data-vc-omission-error hidden role="alert"></div>
          <div data-vc-omission-fields></div>
        </div>
        <div class="vc-modal-footer">
          <button type="button" class="vc-btn vc-btn-secondary" data-vc-omission-close>Cancel</button>
          <button type="button" class="vc-btn vc-btn-primary" data-vc-omission-confirm>Confirm &amp; Complete Intake</button>
        </div>
      </div>
    </div>
  <?php endif; ?>
  <!-- Medication Modal (Section 06: Add / View / Edit / Delete) -->
  <div
    id="vc-rx-modal"
    class="vc-modal-backdrop"
    role="dialog"
    aria-modal="true"
    aria-labelledby="vc-rx-modal-title"
    data-vc-rx-modal
    data-record-id="<?= $recordId ?>"
    data-can-edit="<?= ($isOpen && $isVet) ? '1' : '0' ?>"
    hidden
  >
    <div class="vc-modal-dialog" style="max-width: 640px;">
      <div class="vc-modal-header">
        <div>
          <h2 id="vc-rx-modal-title" data-vc-rx-modal-title>Add Medication</h2>
          <p class="vc-muted" style="margin: 0.25rem 0 0;" data-vc-rx-modal-subtitle>Prescribe take-home medication for <?= e($rec['pet_name']) ?>.</p>
        </div>
        <button type="button" class="vc-modal-close" data-vc-rx-close aria-label="Close modal">&times;</button>
      </div>
      <form method="post" action="/vet/clinical/consultations/<?= $recordId ?>/prescriptions" data-vc-rx-form>
        <?= CSRF::field() ?>
        <?php if ($activeEncId > 0): ?>
          <input type="hidden" name="visit_id" value="<?= $activeEncId ?>">
        <?php endif; ?>
        <div class="vc-modal-body">
          <div class="vc-grid-2">
            <div class="vc-field">
              <label for="vc-rx-medication-name">Medication Name *</label>
              <input id="vc-rx-medication-name" name="medication_name" type="text" required maxlength="200" placeholder="e.g. Amoxicillin-Clavulanate">
            </div>
            <div class="vc-field">
              <label for="vc-rx-quantity">Quantity *</label>
              <input id="vc-rx-quantity" name="quantity" type="text" required maxlength="80" placeholder="e.g. 14 tablets">
            </div>
          </div>

          <div class="vc-grid-2">
            <div class="vc-field">
              <label for="vc-rx-med-type">Medication Type</label>
              <select id="vc-rx-med-type" data-vc-rx-type>
                <option value="">-- Select Type --</option>
                <option value="Tablet / Pill">Tablet / Pill</option>
                <option value="Capsule">Capsule</option>
                <option value="Chewable">Chewable</option>
                <option value="Oral Liquid / Syrup">Oral Liquid / Syrup</option>
                <option value="Ointment / Cream">Ointment / Cream</option>
                <option value="Spot-On / Shampoo">Spot-On / Shampoo</option>
                <option value="Eye Drops">Eye Drops</option>
                <option value="Ear Drops">Ear Drops</option>
                <option value="Injection">Injection</option>
              </select>
            </div>
            <div class="vc-field">
              <label for="vc-rx-route">Route</label>
              <input id="vc-rx-route" name="route" type="text" maxlength="60" list="vc-rx-route-list" value="Oral (PO)" placeholder="e.g. Oral (PO)">
              <datalist id="vc-rx-route-list">
                <option value="Oral (PO)">
                <option value="Topical">
                <option value="Ophthalmic">
                <option value="Otic">
                <option value="Subcutaneous (SC)">
                <option value="Intramuscular (IM)">
                <option value="Intravenous (IV)">
                <option value="Inhaled">
              </datalist>
            </div>
          </div>

          <div class="vc-grid-3">
            <div class="vc-field">
              <label for="vc-rx-dosage">Dosage *</label>
              <input id="vc-rx-dosage" name="dosage" type="text" required maxlength="120" placeholder="e.g. 1 tablet">
            </div>
            <div class="vc-field">
              <label for="vc-rx-frequency">Frequency *</label>
              <input id="vc-rx-frequency" name="frequency" type="text" required maxlength="120" placeholder="e.g. Every 12 hours (BID)">
            </div>
            <div class="vc-field">
              <label for="vc-rx-duration">Duration *</label>
              <input id="vc-rx-duration" name="duration" type="text" required maxlength="120" placeholder="e.g. 7 days">
            </div>
          </div>

          <div class="vc-field">
            <label for="vc-rx-instructions">Special Instructions *</label>
            <textarea id="vc-rx-instructions" name="instructions" rows="3" required class="vc-no-resize" placeholder="e.g. Give with food; finish full course."></textarea>
          </div>

          <div class="vc-rx-checkbox-wrap">
            <label class="vc-rx-checkbox-label">
              <input type="checkbox" id="vc-rx-pickup-only" name="is_clinic_pickup_only" value="1">
              <span>Clinic Pickup Only</span>
            </label>
          </div>
        </div>

        <div class="vc-modal-footer vc-rx-modal-footer">
          <div class="vc-rx-footer-left">
            <button type="button" class="vc-btn vc-btn-danger-outline" data-vc-rx-delete hidden>Delete Medication</button>
          </div>
          <div class="vc-rx-footer-right">
            <button type="button" class="vc-btn vc-btn-secondary" data-vc-rx-close>Cancel</button>
            <button type="submit" class="vc-btn vc-btn-primary" data-vc-rx-submit>Add Medication</button>
          </div>
        </div>
      </form>
      <form method="post" action="" data-vc-rx-delete-form hidden>
        <?= CSRF::field() ?>
      </form>
    </div>
  </div>
  <?php if ($canWriteTreatment && !$activeEncLocked): ?>
    <!-- Modal: Section 04 Log In-Clinic Treatment(s) -->
    <div
      id="vc-treat-modal"
      class="vc-modal-backdrop"
      role="dialog"
      aria-modal="true"
      aria-labelledby="vc-treat-modal-title"
      data-vc-treat-modal
      hidden
    >
      <div class="vc-modal-dialog" style="max-width: 640px;">
        <div class="vc-modal-header">
          <div>
            <h2 id="vc-treat-modal-title">Log In-Clinic Treatment</h2>
            <p class="vc-muted" style="margin: 0.25rem 0 0;">Record procedures or medications administered during this visit.</p>
          </div>
          <button type="button" class="vc-modal-close" data-vc-treat-close aria-label="Close modal">&times;</button>
        </div>
        <form method="post" action="/vet/clinical/consultations/<?= $recordId ?>/treatments" data-vc-treat-builder>
          <?= CSRF::field() ?>
          <?php if ($activeEncId > 0): ?>
            <input type="hidden" name="encounter_id" value="<?= $activeEncId ?>">
          <?php endif; ?>
          <div class="vc-modal-body">
            <div class="vc-diag-rows" data-vc-treat-rows>
              <div class="vc-diag-order-row" data-vc-treat-row>
                <div class="vc-diag-row-head">
                  <span class="vc-diag-row-label" data-vc-treat-row-label>Treatment #1</span>
                  <button type="button" class="vc-diag-row-remove" data-vc-treat-remove hidden aria-label="Remove treatment">&times;</button>
                </div>
                <div class="vc-grid-2">
                  <div class="vc-field">
                    <label>Type</label>
                    <select name="treatments[0][treatment_type]">
                      <?php foreach ($treatmentTypes as $k => $lbl): ?>
                        <option value="<?= e($k) ?>"><?= e($lbl) ?></option>
                      <?php endforeach; ?>
                    </select>
                  </div>
                  <div class="vc-field">
                    <label>Treatment / Medication Name *</label>
                    <input name="treatments[0][treatment_name]" type="text" required maxlength="200" placeholder="e.g. Lactated Ringer's Solution">
                  </div>
                </div>
                <div class="vc-grid-3">
                  <div class="vc-field">
                    <label>Dosage / Details</label>
                    <input name="treatments[0][dosage_or_details]" type="text" maxlength="255" placeholder="e.g. 20 mL">
                  </div>
                  <div class="vc-field">
                    <label>Route</label>
                    <div class="vc-combo-wrap" data-vc-route-combo>
                      <input
                        name="treatments[0][route]"
                        type="text"
                        maxlength="80"
                        autocomplete="off"
                        role="combobox"
                        aria-autocomplete="list"
                        aria-expanded="false"
                        placeholder="Search route (e.g. SC, IV, PO)..."
                        class="vc-combo-input"
                        data-vc-route-input
                      >
                      <span class="vc-combo-chevron" aria-hidden="true">&#9662;</span>
                      <div class="vc-combo-menu" role="listbox" data-vc-route-menu hidden></div>
                    </div>
                  </div>
                  <div class="vc-field">
                    <label>Batch / Lot Number *</label>
                    <input name="treatments[0][batch_lot_number]" type="text" required maxlength="80" placeholder="e.g. LOT-2026-A" data-vc-uppercase>
                  </div>
                </div>
                <div class="vc-field" style="margin-bottom:0;">
                  <label>Clinical Notes</label>
                  <input name="treatments[0][clinical_notes]" type="text" placeholder="Optional notes">
                </div>
              </div>
            </div>
            <button type="button" class="vc-btn vc-btn-secondary vc-btn-sm" data-vc-treat-add>+ Add Another Row</button>
          </div>
          <div class="vc-modal-footer">
            <button type="button" class="vc-btn vc-btn-secondary" data-vc-treat-close>Cancel</button>
            <button type="submit" class="vc-btn vc-btn-primary">Save Treatment(s)</button>
          </div>
        </form>
      </div>
    </div>
  <?php endif; ?>
  <?php if ($isOpen && $isVet):
    $clinicLabEmail = trim((string)($settings['vet_lab_receiving_email'] ?? ''))
        ?: trim((string)($settings['business_email'] ?? ''));
  ?>
    <!-- Modal: Section 05 Two-Step Diagnostic Test Order -->
    <div
      id="vc-diag-order-modal"
      class="vc-modal-backdrop"
      role="dialog"
      aria-modal="true"
      aria-labelledby="vc-diag-order-modal-title"
      data-vc-diag-order-modal
      hidden
    >
      <div class="vc-modal-dialog" style="max-width: 580px;">
        <div class="vc-modal-header">
          <div>
            <h2 id="vc-diag-order-modal-title">Order Diagnostic Test</h2>
            <p class="vc-muted" style="margin: 0.25rem 0 0;" data-vc-diag-modal-subtitle>Step 1 of 2 · Select where the test(s) will be performed.</p>
          </div>
          <button type="button" class="vc-modal-close" data-vc-diag-order-close aria-label="Close modal">&times;</button>
        </div>

        <form method="post" action="/vet/clinical/consultations/<?= $recordId ?>/diagnostics" data-vc-diag-builder>
          <?= CSRF::field() ?>
          <?php if ($activeEncId > 0): ?>
            <input type="hidden" name="encounter_id" value="<?= $activeEncId ?>">
          <?php endif; ?>

          <div class="vc-modal-body">
            <!-- Step 1: Choose In-House vs External Referral -->
            <div data-vc-diag-step="1">
              <div class="vc-diag-loc-cards" role="radiogroup" aria-label="Testing Location">
                <label class="vc-diag-loc-card">
                  <input type="radio" name="testing_location" value="IN_HOUSE" checked data-vc-diag-order-location>
                  <span class="vc-diag-loc-card-body">
                    <strong>In-House</strong>
                    <span class="vc-muted">Performed directly at the Veterinary Clinic.</span>
                  </span>
                </label>
                <label class="vc-diag-loc-card">
                  <input type="radio" name="testing_location" value="EXTERNAL_REFERRAL" data-vc-diag-order-location>
                  <span class="vc-diag-loc-card-body">
                    <strong>External Referral</strong>
                    <span class="vc-muted">Referred to an external diagnostic laboratory.</span>
                  </span>
                </label>
              </div>
            </div>

            <!-- Step 2: Relevant Fields + Test Rows -->
            <div data-vc-diag-step="2" hidden>
              <div class="vc-diag-step2-badge-row">
                <span class="vc-badge vc-badge-info" data-vc-diag-selected-loc-badge>In-House</span>
              </div>

              <div class="vc-diag-referral-stack vc-diag-referral-fields" data-vc-diag-referral-fields hidden style="margin-bottom:0.85rem;padding-top:0;border-top:0;">
                <div class="vc-field">
                  <label for="vc-diag-facility-address">Facility &amp; Address *</label>
                  <input id="vc-diag-facility-address" name="facility_and_address" type="text" maxlength="200" data-vc-diag-facility placeholder="e.g. Zamboanga Vet Lab, 123 Mayor Jaldon St.">
                </div>
                <div class="vc-field" style="margin-bottom:0;">
                  <label for="vc-diag-clinic-email">Clinic Lab Results Email</label>
                  <input id="vc-diag-clinic-email" type="text" readonly class="vc-input-readonly" value="<?= e($clinicLabEmail !== '' ? $clinicLabEmail : 'Not configured by Business Manager') ?>" aria-label="Clinic Lab Results Email">
                </div>
              </div>

              <div class="vc-diag-rows" data-vc-diag-rows>
                <div class="vc-diag-order-row" data-vc-diag-row>
                  <div class="vc-diag-row-grid">
                    <div class="vc-field" style="margin-bottom:0;">
                      <label>Test Name *</label>
                      <input name="tests[0][test_name]" type="text" required maxlength="200" placeholder="e.g. Complete Blood Count (CBC)">
                    </div>
                    <div class="vc-field" style="margin-bottom:0;">
                      <label>Category</label>
                      <select name="tests[0][test_category]">
                        <?php foreach ($diagnosticCategories as $k => $lbl): ?>
                          <option value="<?= e($k) ?>"><?= e($lbl) ?></option>
                        <?php endforeach; ?>
                      </select>
                    </div>
                    <button type="button" class="vc-diag-row-remove" data-vc-diag-remove hidden aria-label="Remove row" title="Remove row">&times;</button>
                  </div>
                </div>
              </div>

              <button type="button" class="vc-btn vc-btn-secondary vc-btn-sm" data-vc-diag-add>+ Add Another Row</button>
            </div>
          </div>

          <div class="vc-modal-footer vc-rx-modal-footer">
            <div class="vc-rx-footer-left">
              <button type="button" class="vc-btn vc-btn-secondary" data-vc-diag-back hidden>&larr; Back</button>
            </div>
            <div class="vc-rx-footer-right">
              <button type="button" class="vc-btn vc-btn-secondary" data-vc-diag-order-close>Cancel</button>
              <button type="button" class="vc-btn vc-btn-primary" data-vc-diag-next>Next</button>
              <button type="submit" class="vc-btn vc-btn-primary" data-vc-diag-confirm hidden>Confirm</button>
            </div>
          </div>
        </form>
      </div>
    </div>
  <?php endif; ?>
  <?php if ($canUploadReport): ?>
    <!-- Modal: Section 05 Focused Report Upload / Supersede -->
    <div
      id="vc-report-modal"
      class="vc-modal-backdrop"
      role="dialog"
      aria-modal="true"
      aria-labelledby="vc-report-modal-title"
      data-vc-report-modal
      data-record-id="<?= $recordId ?>"
      data-today-manila="<?= e($todayManilaDate) ?>"
      data-pending-tests="<?= e(json_encode($pendingDiagnostics, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)) ?>"
      hidden
    >
      <div class="vc-modal-dialog" style="max-width: 540px;">
        <div class="vc-modal-header">
          <div>
            <h2 id="vc-report-modal-title" data-vc-report-modal-title>Upload Diagnostic Report</h2>
            <p class="vc-muted" style="margin: 0.25rem 0 0;" data-vc-report-modal-subtitle>Upload a PDF, JPEG, or PNG lab report.</p>
          </div>
          <button type="button" class="vc-modal-close" data-vc-report-close aria-label="Close modal">&times;</button>
        </div>
        <form method="post" action="/vet/clinical/consultations/<?= $recordId ?>/reports/upload" enctype="multipart/form-data" data-vc-report-form>
          <?= CSRF::field() ?>
          <input type="hidden" name="test_ids[]" value="" data-vc-report-primary-test>
          <div class="vc-modal-body">
            <div class="vc-field">
              <label for="vc-report-file">Report File (PDF / JPEG / PNG) *</label>
              <input id="vc-report-file" name="report_file" type="file" accept=".pdf,.jpg,.jpeg,.png" required>
            </div>
            <div class="vc-grid-2">
              <div class="vc-field">
                <label for="vc-report-date">Result Reported Date</label>
                <input id="vc-report-date" name="result_reported_date" type="date" value="<?= e($todayManilaDate) ?>">
              </div>
              <div class="vc-field" data-vc-report-facility-wrap>
                <label for="vc-report-facility">Lab / Facility Name</label>
                <input id="vc-report-facility" name="external_facility_name" type="text" maxlength="200" placeholder="e.g. In-House or External Lab">
              </div>
            </div>
            <div class="vc-field" data-vc-report-supersede-wrap hidden>
              <label for="vc-report-supersede-reason">Reason for Superseding *</label>
              <input id="vc-report-supersede-reason" name="superseded_reason" type="text" maxlength="500" placeholder="e.g. Lab issued corrected report">
            </div>
            <div class="vc-diag-extra-tests" data-vc-report-extra-wrap hidden>
              <div class="vc-diag-extra-label">Also link this file to other pending tests</div>
              <div class="vc-diag-extra-list" data-vc-report-extra-list></div>
            </div>
          </div>
          <div class="vc-modal-footer">
            <button type="button" class="vc-btn vc-btn-secondary" data-vc-report-close>Cancel</button>
            <button type="submit" class="vc-btn vc-btn-primary" data-vc-report-submit>Upload Report</button>
          </div>
        </form>
      </div>
    </div>
  <?php endif; ?>
  <?php if ($isOpen && $isVet): ?>
    <!-- Modal: Close Consultation as Incomplete (Mandatory Reason) -->
    <div
      id="vc-close-incomplete-modal"
      class="vc-modal-backdrop"
      role="dialog"
      aria-modal="true"
      aria-labelledby="vc-close-incomplete-modal-title"
      data-vc-close-incomplete-modal
      hidden
    >
      <div class="vc-modal-dialog" style="max-width: 500px;">
        <div class="vc-modal-header">
          <div>
            <h2 id="vc-close-incomplete-modal-title">Close Consultation as Incomplete</h2>
            <p class="vc-muted" style="margin: 0.25rem 0 0;">Provide a mandatory clinical or operational reason before closing <strong><?= e($rec['record_number']) ?></strong> as incomplete.</p>
          </div>
          <button type="button" class="vc-modal-close" data-vc-close-incomplete-close aria-label="Close modal">&times;</button>
        </div>
        <form method="post" action="/vet/clinical/consultations/<?= $recordId ?>/close-incomplete">
          <?= CSRF::field() ?>
          <?php if ($activeEncId > 0): ?>
            <input type="hidden" name="visit_id" value="<?= $activeEncId ?>">
          <?php endif; ?>
          <div class="vc-modal-body">
            <div class="vc-field" style="margin-bottom:0;">
              <label for="vc-close-incomplete-reason">Mandatory Closure Reason *</label>
              <textarea id="vc-close-incomplete-reason" name="closed_incomplete_reason" rows="4" required placeholder="e.g., Owner declined further workup / lost to follow-up after 3 outreach attempts..."></textarea>
            </div>
          </div>
          <div class="vc-modal-footer">
            <button type="button" class="vc-btn vc-btn-secondary" data-vc-close-incomplete-close>Cancel</button>
            <button type="submit" class="vc-btn vc-btn-danger">Confirm Close Incomplete</button>
          </div>
        </form>
      </div>
    </div>
  <?php endif; ?>
  <?php if ($canAddAddendum): ?>
    <!-- Modal: Append Immutable Post-Finalization Addendum -->
    <div
      id="vc-addendum-modal"
      class="vc-modal-backdrop"
      role="dialog"
      aria-modal="true"
      aria-labelledby="vc-addendum-modal-title"
      data-vc-addendum-modal
      hidden
    >
      <div class="vc-modal-dialog" style="max-width: 540px;">
        <div class="vc-modal-header">
          <div>
            <h2 id="vc-addendum-modal-title">Add Post-Finalization Addendum</h2>
            <p class="vc-muted" style="margin: 0.25rem 0 0;">Appends an immutable chronological note to <strong><?= e($rec['record_number']) ?></strong>. Saved addenda cannot be edited or deleted.</p>
          </div>
          <button type="button" class="vc-modal-close" data-vc-addendum-close aria-label="Close modal">&times;</button>
        </div>
        <form method="post" action="/vet/clinical/consultations/<?= $recordId ?>/addendum" data-vc-addendum-form>
          <?= CSRF::field() ?>
          <?php if ($activeEncId > 0): ?>
            <input type="hidden" name="visit_id" value="<?= $activeEncId ?>">
          <?php endif; ?>
          <div class="vc-modal-body">
            <div class="vc-field">
              <label for="vc-addendum-note-body">Clinical Addendum Note *</label>
              <textarea id="vc-addendum-note-body" name="note_body" rows="5" required placeholder="Enter follow-up clinical observation, clarification, or post-finalization note..."></textarea>
            </div>
          </div>
          <div class="vc-modal-footer">
            <button type="button" class="vc-btn vc-btn-secondary" data-vc-addendum-close>Cancel</button>
            <button type="submit" class="vc-btn vc-btn-primary">Submit Addendum</button>
          </div>
        </form>
      </div>
    </div>
  <?php endif; ?>
</section>
<script src="/assets/js/vetclinic_clinical.js?v=<?= file_exists(APP_ROOT . '/public/assets/js/vetclinic_clinical.js') ? filemtime(APP_ROOT . '/public/assets/js/vetclinic_clinical.js') : time() ?>" defer></script>
