<?php
$statusName = (string)($a['status_name'] ?? 'Pending');
$apptId = (int)$a['appointment_id'];
$parsed = is_array($parsedNotes ?? null)
    ? $parsedNotes
    : \App\Services\GroomingWorkflowService::parseCustomerAppointmentNotes($a['notes'] ?? null);
$customerNotes = (string)($parsed['customer_notes'] ?? '');
$proposal = is_array($parsed['proposal'] ?? null) ? $parsed['proposal'] : null;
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
?>
<a class="breadcrumb-link" href="/appointments"><span class="arrow-back" aria-hidden="true">&larr;</span> Back to my requests</a>
<div class="page-header">
  <div>
    <h1>Appointment request #<?= $apptId ?></h1>
    <p class="muted tabular">
      <?= $canAccept ? 'Proposed' : ($isConfirmedSchedule ? 'Scheduled' : 'Preferred') ?>:
      <?= e($prefDate) ?> <?= e($prefTime !== '' ? substr($prefTime, 0, 5) : '') ?> · Submitted: <?= e((string)$a['created_at']) ?>
    </p>
  </div>
  <span class="status <?= e($statusClass) ?>"><?= e($statusName) ?></span>
</div>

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

  <form method="post" action="/appointments/<?= $apptId ?>/accept-proposal" id="accept-proposal-form" style="display: flex; align-items: center; justify-content: space-between; flex-wrap: wrap; gap: 0.75rem;">
    <?= \App\Core\CSRF::field() ?>
    <p class="caption muted" style="margin: 0;">Availability will be verified when you confirm this schedule.</p>
    <button type="submit" class="btn primary" id="accept-proposal-btn">Accept Proposed Schedule</button>
  </form>
</section>
<script>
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
});
</script>
<?php endif; ?>

<div class="card" style="margin-bottom: 1.5rem;">
  <p style="margin-top: 0;">Status: <span class="status <?= e($statusClass) ?>"><?= e($statusName) ?></span></p>
  <?php if ($isConfirmedSchedule): ?>
    <p class="tabular" style="margin-bottom: 0.5rem;">
      <strong>Confirmed Schedule:</strong>
      <?= e(date('F j, Y', strtotime((string)$a['appointment_begin']))) ?> ·
      <?= e(date('g:i A', strtotime((string)$a['appointment_begin']))) ?>
      <?php if (!empty($a['appointment_end'])): ?>
        – <?= e(date('g:i A', strtotime((string)$a['appointment_end']))) ?>
      <?php endif; ?>
    </p>
  <?php endif; ?>
  <?php if ($customerNotes !== ''): ?>
    <p class="muted" style="white-space: pre-line;">Notes: <?= e($customerNotes) ?></p>
  <?php endif; ?>
  <?php if ($statusName === 'Rejected' && $decline && $decline['reason'] !== ''): ?>
    <p class="muted" style="margin-bottom: 0;"><strong>Receptionist note:</strong> <?= e($decline['reason']) ?></p>
  <?php elseif ($statusName === 'Pending' && !$isConfirmedSchedule): ?>
    <p class="notice" style="margin-bottom:0">This is a request, not a confirmed appointment. The receptionist will review it.</p>
  <?php elseif ($statusName === 'Awaiting Customer Response' && !$canAccept): ?>
    <p class="notice" style="margin-bottom:0">The receptionist proposed an alternative schedule. Please contact the clinic to confirm.</p>
  <?php endif; ?>
</div>

<h2>Pets and services</h2>
<table>
  <thead><tr><th>Pet</th><th>Service</th><th>Duration</th><th class="right">Price</th></tr></thead>
  <tbody>
  <?php foreach ($lines as $l): ?>
    <tr><td><strong><?= e($l['pet_name']) ?></strong></td><td><?= e($l['service_name']) ?></td><td class="tabular"><?= (int)$l['estimated_duration_minutes'] ?> min</td><td class="right price"><?= money($l['requested_price']) ?></td></tr>
  <?php endforeach; ?>
  </tbody>
</table>
