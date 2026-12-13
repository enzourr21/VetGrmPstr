<?php
$statusName = (string)($a['status_name'] ?? 'Pending');
$apptId = (int)$a['appointment_id'];
$parsed = is_array($parsedNotes ?? null)
    ? $parsedNotes
    : \App\Services\GroomingWorkflowService::parseCustomerAppointmentNotes($a['notes'] ?? null);
$customerNotes = (string)($parsed['customer_notes'] ?? '');
$proposal = is_array($parsed['proposal'] ?? null) ? $parsed['proposal'] : null;
$counterProposal = is_array($parsed['customer_counter_proposal'] ?? null) ? $parsed['customer_counter_proposal'] : null;
$decline = is_array($parsed['decline'] ?? null) ? $parsed['decline'] : null;
$canAccept = !empty($canAcceptProposal);
$durationMins = max(15, (int)($totalDurationMinutes ?? 60));

$statusClass = match ($statusName) {
    'Confirmed', 'In Progress', 'Completed' => 'ok',
    'Rejected', 'Cancelled', 'No-Show' => 'err',
    default => 'warn',
};

$prefDate = (string)($a['preferred_date'] ?? '');
$prefTime = (string)($a['preferred_time'] ?? '');
$prefDateLabel = $prefDate !== '' ? date('F j, Y', strtotime($prefDate)) : '—';
$prefTimeLabel = $prefTime !== '' ? date('g:i A', strtotime($prefTime)) : 'Time not specified';
$isConfirmedSchedule = !empty($a['appointment_begin']);
$isModal = !empty($isModal);
$createdRaw = (string)($a['created_at'] ?? '');
$createdTs = $createdRaw !== '' ? strtotime($createdRaw) : false;
$createdLabel = $createdTs !== false ? date('M j, Y · g:i A', $createdTs) : $createdRaw;
?>
<?php if (!$isModal): ?>
<a class="breadcrumb-link" href="/appointments"><span class="arrow-back" aria-hidden="true">&larr;</span> Back to my requests</a>
<div class="page-header">
  <div>
    <h1>Appointment request #<?= $apptId ?></h1>
    <p class="muted tabular">Submitted <?= e($createdLabel) ?></p>
  </div>
</div>
<?php else: ?>
<div class="appt-modal-meta">
  <p class="muted tabular" style="margin: 0;">Submitted <?= e($createdLabel) ?></p>
</div>
<?php endif; ?>

<?php if ($canAccept): ?>
<section class="card" style="margin-bottom: 1.5rem; border: 1.5px solid var(--brand, #0e8a75); background: var(--surface, #fff);" aria-labelledby="proposed-schedule-title" data-proposal-card>
  <div style="display: flex; justify-content: space-between; align-items: flex-start; flex-wrap: wrap; gap: 0.75rem; margin-bottom: 0.9rem;">
    <div>
      <p class="eyebrow" style="margin: 0 0 0.2rem 0;">Action Required</p>
      <h2 id="proposed-schedule-title" style="margin: 0; font-size: 1.2rem;">Proposed Alternative Schedule</h2>
      <p class="muted" style="margin: 0.25rem 0 0 0;">The receptionist suggested an alternative time for your grooming visit. Review the schedule below and confirm if it works for you.</p>
    </div>
    <span class="status warn">Awaiting Your Response</span>
  </div>

  <div style="display: grid; grid-template-columns: repeat(auto-fit, minmax(170px, 1fr)); gap: 0.85rem; padding: 0.95rem 1.05rem; border-radius: 10px; background: var(--surface-alt, #f9fafb); border: 1px solid var(--line, #e5e7eb); margin-bottom: 1rem;">
    <div>
      <div class="caption muted" style="font-weight: 600; text-transform: uppercase;">Proposed Date</div>
      <div style="font-weight: 700; font-size: 1rem; margin-top: 0.15rem;"><?= e($prefDateLabel) ?></div>
    </div>
    <div>
      <div class="caption muted" style="font-weight: 600; text-transform: uppercase;">Proposed Time</div>
      <div class="tabular" style="font-weight: 700; font-size: 1rem; margin-top: 0.15rem;"><?= e($prefTimeLabel) ?></div>
    </div>
    <div>
      <div class="caption muted" style="font-weight: 600; text-transform: uppercase;">Estimated Duration</div>
      <div class="tabular" style="font-weight: 700; font-size: 1rem; margin-top: 0.15rem;"><?= $durationMins ?> min</div>
    </div>
  </div>

  <?php if ($proposal && $proposal['explanation'] !== ''): ?>
    <div style="margin-bottom: 1.1rem; padding: 0.8rem 1rem; border-radius: 8px; background: var(--bg-subtle, #f3f7f5); border-left: 3px solid var(--brand, #0e8a75);">
      <div class="caption muted" style="font-weight: 600; margin-bottom: 0.2rem;">Message from Receptionist</div>
      <p style="margin: 0; white-space: pre-line;"><?= e($proposal['explanation']) ?></p>
    </div>
  <?php endif; ?>

  <div style="display: flex; align-items: center; justify-content: space-between; flex-wrap: wrap; gap: 0.75rem;">
    <p class="caption muted" style="margin: 0;">Availability is verified when you confirm or send a different time.</p>
    <div style="display: flex; align-items: center; gap: 0.55rem; flex-wrap: wrap;">
      <button type="button" class="btn secondary" id="toggle-counter-propose-btn" data-toggle-counter-propose aria-expanded="false" aria-controls="counter-propose-panel" onclick="toggleCounterProposePanel()">
        Propose a Different Time
      </button>
      <form method="post" action="/appointments/<?= $apptId ?>/accept-proposal" id="accept-proposal-form" style="margin: 0;">
        <?= \App\Core\CSRF::field() ?>
        <button type="submit" class="btn primary" id="accept-proposal-btn">Accept Proposed Schedule</button>
      </form>
    </div>
  </div>

  <div id="counter-propose-panel" hidden style="margin-top: 1.15rem; padding-top: 1.15rem; border-top: 1px dashed var(--line-strong, #d1d5db);">
    <h3 style="margin: 0 0 0.25rem 0; font-size: 1rem;">Propose a Different Schedule</h3>

    <form method="post" action="/appointments/<?= $apptId ?>/propose-schedule" id="counter-propose-form">
      <?= \App\Core\CSRF::field() ?>
      <div class="form-grid-2">
        <div class="field" style="margin-bottom: 0;">
          <div class="field-label-row"><label for="counter_proposed_date" style="margin: 0;">Preferred Date *</label></div>
          <input id="counter_proposed_date" name="proposed_date" type="date" required min="<?= e(date('Y-m-d')) ?>" value="<?= e($prefDate >= date('Y-m-d') ? $prefDate : date('Y-m-d')) ?>">
        </div>
        <div class="field" style="margin-bottom: 0;">
          <div class="field-label-row"><label for="counter_proposed_time" style="margin: 0;">Preferred Time *</label></div>
          <input id="counter_proposed_time" name="proposed_time" type="time" required value="<?= e($prefTime !== '' ? substr($prefTime, 0, 5) : '10:00') ?>">
        </div>
      </div>

      <div class="field" style="margin-top: 0.85rem; margin-bottom: 1rem;">
        <div class="field-label-row"><label for="counter_proposal_note" style="margin: 0;">Note for Receptionist</label><span class="label-optional">Optional</span></div>
        <input id="counter_proposal_note" name="proposal_note" type="text" maxlength="300" placeholder="e.g. Afternoon works better after 2 PM">
      </div>

      <div style="display: flex; justify-content: flex-end; gap: 0.5rem; flex-wrap: wrap;">
        <button type="button" class="btn ghost btn-sm" data-toggle-counter-propose="false" onclick="toggleCounterProposePanel(false)">Cancel</button>
        <button type="submit" class="btn primary btn-sm" id="counter-propose-submit-btn">Send Proposed Time</button>
      </div>
    </form>
  </div>
</section>
<script>
function toggleCounterProposePanel(forceState) {
  var panel = document.getElementById('counter-propose-panel');
  var btn = document.getElementById('toggle-counter-propose-btn');
  if (!panel || !btn) return;
  var shouldOpen = (typeof forceState === 'boolean') ? forceState : panel.hasAttribute('hidden');
  if (shouldOpen) {
    panel.removeAttribute('hidden');
    btn.setAttribute('aria-expanded', 'true');
    var dateInput = document.getElementById('counter_proposed_date');
    if (dateInput) dateInput.focus();
  } else {
    panel.setAttribute('hidden', '');
    btn.setAttribute('aria-expanded', 'false');
  }
}

document.addEventListener('DOMContentLoaded', function() {
  var f = document.getElementById('accept-proposal-form');
  var btn = document.getElementById('accept-proposal-btn');
  if (f && btn) {
    f.addEventListener('submit', function(e) {
      if (f._submitting) { e.preventDefault(); return false; }
      f._submitting = true;
      btn.setAttribute('disabled', 'disabled');
      btn.textContent = 'Confirming Schedule...';
    });
  }

  var cf = document.getElementById('counter-propose-form');
  var cbtn = document.getElementById('counter-propose-submit-btn');
  if (cf && cbtn) {
    cf.addEventListener('submit', function(e) {
      if (cf._submitting) { e.preventDefault(); return false; }
      cf._submitting = true;
      cbtn.setAttribute('disabled', 'disabled');
      cbtn.textContent = 'Sending Proposal...';
    });
  }
});
</script>
<?php endif; ?>

<?php if (!$canAccept || $customerNotes !== ''): ?>
<div class="card" style="margin-bottom: 1.5rem;">
  <?php if (!$canAccept): ?>
    <p style="margin-top: 0; margin-bottom: 0.5rem;">Status: <span class="status <?= e($statusClass) ?>"><?= e($statusName) ?></span></p>
    <?php if ($isConfirmedSchedule): ?>
      <p class="tabular" style="margin: 0 0 <?= $customerNotes !== '' ? '0.5rem' : '0' ?> 0;">
        <strong>Confirmed Schedule:</strong>
        <?= e(date('F j, Y', strtotime((string)$a['appointment_begin']))) ?> ·
        <?= e(date('g:i A', strtotime((string)$a['appointment_begin']))) ?>
        <?php if (!empty($a['appointment_end'])): ?>
          – <?= e(date('g:i A', strtotime((string)$a['appointment_end']))) ?>
        <?php endif; ?>
      </p>
    <?php elseif ($prefDate !== ''): ?>
      <p class="tabular" style="margin: 0 0 0.5rem 0;">
        <strong>Preferred Schedule:</strong>
        <?= e($prefDateLabel) ?> · <?= e($prefTimeLabel) ?>
      </p>
    <?php endif; ?>
  <?php endif; ?>
  <?php if ($customerNotes !== ''): ?>
    <p class="muted" style="white-space: pre-line; margin: <?= $canAccept ? '0' : '0.5rem 0 0 0' ?>;"><strong>Notes:</strong> <?= e($customerNotes) ?></p>
  <?php endif; ?>
  <?php if ($statusName === 'Rejected' && $decline && $decline['reason'] !== ''): ?>
    <p class="muted" style="margin: 0.5rem 0 0 0;"><strong>Receptionist note:</strong> <?= e($decline['reason']) ?></p>
  <?php elseif ($statusName === 'Pending' && !$isConfirmedSchedule): ?>
    <?php if ($counterProposal): ?>
      <p class="notice" style="margin: 0.75rem 0 0 0;">
        Your proposed schedule (<?= e($prefDateLabel) ?> at <?= e($prefTimeLabel) ?>) has been sent to the receptionist for review.
        <?php if ($counterProposal['note'] !== '' && $counterProposal['note'] !== 'Customer suggested a different schedule'): ?>
          Note: <?= e($counterProposal['note']) ?>
        <?php endif; ?>
      </p>
    <?php else: ?>
      <p class="notice" style="margin: 0.75rem 0 0 0;">This is a request, not a confirmed appointment. The receptionist will review it.</p>
    <?php endif; ?>
  <?php elseif ($statusName === 'Awaiting Customer Response' && !$canAccept): ?>
    <p class="notice" style="margin: 0.75rem 0 0 0;">The receptionist proposed an alternative schedule. Please contact the clinic to confirm.</p>
  <?php endif; ?>
</div>
<?php endif; ?>

<h2>Pets and services</h2>
<table>
  <thead><tr><th>Pet</th><th>Service</th><th>Duration</th><th class="right">Price</th></tr></thead>
  <tbody>
  <?php foreach ($lines as $l): ?>
    <tr>
      <td><strong><?= e($l['pet_name']) ?></strong></td>
      <td>
        <?= e($l['service_name']) ?>
        <?php if (isset($l['service_status']) && (string)$l['service_status'] !== 'active'): ?>
          <span class="caption muted">(Inactive)</span>
        <?php endif; ?>
      </td>
      <td class="tabular"><?= (int)$l['estimated_duration_minutes'] ?> min</td>
      <td class="right price"><?= money($l['requested_price']) ?></td>
    </tr>
  <?php endforeach; ?>
  </tbody>
</table>
