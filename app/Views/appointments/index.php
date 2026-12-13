<div class="page-header">
  <div>
    <h1>My appointment requests</h1>
    <p class="muted">Track your submitted veterinary and grooming appointment requests and receptionist confirmation status.</p>
  </div>
  <a class="btn" href="/appointments/new">New request</a>
</div>

<?php if (!$rows): ?>
  <div class="card">
    <h3>No requests yet</h3>
    <p class="muted" style="margin-bottom: 1rem;">Select your registered pets and veterinary or grooming services to submit your first appointment request.</p>
    <a class="btn" href="/appointments/new">Request an appointment</a>
  </div>
<?php else: ?>
<div class="table-wrap">
<table>
  <thead><tr><th>#</th><th>Service Unit</th><th>Pets</th><th>Preferred</th><th>Submitted</th><th>Status</th></tr></thead>
  <tbody>
  <?php foreach ($rows as $r):
    $apptId = (int)$r['appointment_id'];
    $apptHref = '/appointments/' . $apptId;
    $rawSt = (string)($r['status_name'] ?? 'Pending');
    $isProcessing = ($rawSt === 'Pending' && empty($r['appointment_begin']));
    $displaySt = match (true) {
        $isProcessing => 'Processing',
        $rawSt === 'Awaiting Customer Response' => 'Awaiting Confirmation',
        default => $rawSt,
    };
    $stCls = match ($rawSt) {
        'Confirmed', 'In Progress', 'Completed' => 'ok',
        'Rejected', 'Cancelled', 'No-Show', 'Expired' => 'err',
        default => 'warn',
    };
    $prefDisplay = !empty($r['proposed_start_at']) && $rawSt === 'Awaiting Customer Response'
        ? date('Y-m-d g:i A', strtotime((string)$r['proposed_start_at']))
        : trim((string)$r['preferred_date'] . ' ' . ($r['preferred_time'] ? date('g:i A', strtotime((string)$r['preferred_time'])) : 'Anytime'));
  ?>
    <tr class="clickable-row" data-detail-modal-url="<?= e($apptHref . '?modal=1') ?>" data-detail-modal-fallback="<?= e($apptHref) ?>" data-detail-modal-title="Appointment request #<?= $apptId ?>" tabindex="0">
      <td class="tabular"><a href="<?= e($apptHref) ?>" data-detail-modal-trigger>#<?= $apptId ?></a></td>
      <td><span class="meta-label"><?= e($r['business_unit_name'] ?? (($r['appointment_type'] ?? '') === 'medical' ? 'Veterinary Clinic' : 'Grooming Services')) ?></span></td>
      <td><strong><?= e($r['pets']) ?></strong></td>
      <td class="tabular"><?= e($prefDisplay) ?></td>
      <td class="tabular caption"><?= e($r['created_at']) ?></td>
      <td><span class="status <?= e($stCls) ?>"><?= e($displaySt) ?></span></td>
    </tr>
  <?php endforeach; ?>
  </tbody>
</table>
</div>
<?php endif; ?>

<dialog class="modal modal-detail-sheet" id="customer-detail-modal" aria-labelledby="customer-detail-modal-title">
  <div class="modal-head">
    <h3 id="customer-detail-modal-title" data-detail-modal-title-el>Details</h3>
    <button type="button" class="btn ghost btn-sm" data-modal-close aria-label="Close details">&times;</button>
  </div>
  <div class="modal-body" data-detail-modal-body></div>
</dialog>
