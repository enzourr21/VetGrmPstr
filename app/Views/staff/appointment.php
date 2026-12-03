<?php
$apptId = (int)$a['appointment_id'];
$statusName = (string)$a['status_name'];
$isWorkerView = !empty($isSalonWorker);
$nextWorkerStatus = $allowedNextStatus ?? null;
$showCancelBtn = !empty($canCancel) && \App\Services\GroomingWorkflowService::isCancellableStatus($statusName);
$cancelReasons = $cancellationReasons ?? \App\Services\GroomingWorkflowService::CANCELLATION_REASONS;
$statusClass = match ($statusName) {
    'Confirmed', 'Completed', 'In Progress' => 'ok',
    'Pending', 'Awaiting Customer Response' => 'warn',
    'Cancelled', 'Rejected' => 'err',
    default => '',
};
?>
<a class="breadcrumb-link" href="/staff/appointments"><span class="arrow-back" aria-hidden="true">&larr;</span> Back to list</a>
<div class="page-header">
  <div>
    <h1>Appointment #<?= $apptId ?></h1>
    <p class="muted tabular">Requested at: <?= e($a['created_at']) ?></p>
  </div>
  <span class="status <?= e($statusClass) ?>"><?= e($statusName) ?></span>
</div>

<div class="grid-2" style="margin-bottom: 1.5rem;">
  <div class="card">
    <h2 style="margin-top:0">Customer</h2>
    <p><strong><?= e($a['first_name'] . ' ' . $a['last_name']) ?></strong><br><?= e($a['email']) ?><br><?= e($a['phone'] ?: 'No phone on file') ?></p>
  </div>
  <div class="card">
    <h2 style="margin-top:0">Appointment</h2>
    <p>
      Status: <span class="status <?= e($statusClass) ?>"><?= e($statusName) ?></span><br>
      Requested at: <span class="tabular"><?= e($a['created_at']) ?></span><br>
      Scheduled: <span class="tabular"><?= e($a['preferred_date']) ?> <?= e($a['preferred_time'] ? substr((string)$a['preferred_time'], 0, 5) : '(no time given)') ?></span>
    </p>
    <?php if (!empty($a['cancellation_reason'])): ?>
      <p class="muted"><strong>Cancellation Reason:</strong> <?= e($a['cancellation_reason']) ?><?php if (!empty($a['cancelled_at'])): ?> (<?= e($a['cancelled_at']) ?> UTC)<?php endif; ?></p>
    <?php endif; ?>
    <?php if (!empty($a['notes'])): ?><p class="muted" style="white-space: pre-line;">Notes: <?= e($a['notes']) ?></p><?php endif; ?>
  </div>
</div>

<h2>Pets</h2>
<table>
  <thead><tr><th>Name</th><th>Species</th><th>Breed</th><th>Sex</th><th>Weight</th><th>Notes</th></tr></thead>
  <tbody>
  <?php foreach ($pets as $p): ?>
    <tr><td><strong><?= e($p['pet_name']) ?></strong></td><td><?= e($p['species']) ?></td><td><?= e($p['breed']) ?></td><td><?= e(ucfirst((string)$p['sex'])) ?></td><td class="tabular"><?= !empty($p['weight_kg']) ? e($p['weight_kg']) . ' kg' : '' ?></td><td><?= e($p['notes']) ?></td></tr>
  <?php endforeach; ?>
  </tbody>
</table>

<h2>Grooming Services</h2>
<table>
  <thead>
    <tr>
      <th>Pet</th>
      <th>Service</th>
      <th>Duration</th>
      <?php if (!$isWorkerView): ?><th class="right">Price</th><?php endif; ?>
    </tr>
  </thead>
  <tbody>
  <?php foreach ($lines as $l): ?>
    <tr>
      <td><strong><?= e($l['pet_name']) ?></strong></td>
      <td><?= e($l['service_name']) ?></td>
      <td class="tabular"><?= (int)$l['estimated_duration_minutes'] ?> min</td>
      <?php if (!$isWorkerView): ?><td class="right price"><?= money($l['requested_price'] ?? ($l['price'] ?? 0)) ?></td><?php endif; ?>
    </tr>
  <?php endforeach; ?>
  </tbody>
</table>

<?php if ($isWorkerView): ?>
<div class="card" style="margin-top: 1.5rem;" data-salon-worker-actions>
  <h2 style="margin-top: 0;">Appointment Actions</h2>
  <div class="row" style="gap: 0.6rem; flex-wrap: wrap; align-items: center;">
    <?php if ($nextWorkerStatus === 'In Progress'): ?>
      <form method="post" action="/staff/appointments/<?= $apptId ?>/start" style="margin: 0;">
        <?= \App\Core\CSRF::field() ?>
        <button class="btn primary" type="submit">Start Appointment</button>
      </form>
    <?php elseif ($nextWorkerStatus === 'Completed'): ?>
      <form method="post" action="/staff/appointments/<?= $apptId ?>/complete" style="margin: 0;">
        <?= \App\Core\CSRF::field() ?>
        <button class="btn primary" type="submit">Mark Completed</button>
      </form>
    <?php else: ?>
      <p class="muted" style="margin: 0;">No further progress action available for this status.</p>
    <?php endif; ?>

    <?php if ($showCancelBtn): ?>
      <button type="button" class="btn danger" id="open-cancel-dialog-btn" onclick="openGroomingCancelDialog()">Cancel</button>
    <?php endif; ?>
  </div>
</div>
<?php else: ?>
<div class="card" style="margin-top: 1.5rem;">
  <h2 style="margin-top: 0;">Process appointment</h2>
  <div class="row" style="gap: 0.6rem; flex-wrap: wrap; align-items: center; margin-bottom: 0.75rem;">
    <?php
      $nonCancelNext = array_values(array_filter($next ?? [], static fn(string $n): bool => $n !== 'Cancelled' && $n !== 'No-Show'));
    ?>
    <?php if ($nonCancelNext): ?>
      <form method="post" action="/staff/appointments/<?= $apptId ?>/status" class="row" style="margin: 0;">
        <?= \App\Core\CSRF::field() ?>
        <?php foreach ($nonCancelNext as $n): ?>
          <button class="btn <?= $n === 'Rejected' ? 'danger' : '' ?>" type="submit" name="status" value="<?= e($n) ?>"><?= e($n) ?></button>
        <?php endforeach; ?>
      </form>
    <?php endif; ?>

    <?php if ($showCancelBtn): ?>
      <button type="button" class="btn danger" id="open-cancel-dialog-btn" onclick="openGroomingCancelDialog()">Cancel</button>
    <?php endif; ?>

    <?php if (!$nonCancelNext && !$showCancelBtn): ?>
      <p class="muted" style="margin: 0;">No further actions for this status.</p>
    <?php endif; ?>
  </div>
</div>
<?php endif; ?>

<?php if ($showCancelBtn): ?>
<dialog class="modal" id="grooming-cancel-dialog" aria-labelledby="grooming-cancel-dialog-title">
  <div class="modal-head">
    <h3 id="grooming-cancel-dialog-title" style="margin: 0;">Cancel Appointment #<?= $apptId ?></h3>
    <button type="button" class="btn ghost btn-sm" onclick="closeGroomingCancelDialog()" aria-label="Close">&times;</button>
  </div>
  <form method="post" action="/staff/appointments/<?= $apptId ?>/cancel" style="padding: 1.25rem;">
    <?= \App\Core\CSRF::field() ?>
    <p class="muted" style="margin-top: 0;">Select a cancellation reason and confirm to cancel this appointment.</p>
    <div class="field" style="margin-bottom: 1rem;">
      <label for="grooming-cancel-reason" style="display: block; font-weight: 600; margin-bottom: 0.35rem;">Cancellation Reason *</label>
      <select id="grooming-cancel-reason" name="cancellation_reason" required style="width: 100%;">
        <option value="">-- Select a reason --</option>
        <?php foreach ($cancelReasons as $cr): ?>
          <option value="<?= e($cr) ?>"><?= e($cr) ?></option>
        <?php endforeach; ?>
      </select>
    </div>
    <div class="row" style="justify-content: flex-end; gap: 0.5rem;">
      <button type="button" class="btn ghost btn-sm" onclick="closeGroomingCancelDialog()">Keep Appointment</button>
      <button type="submit" class="btn danger btn-sm">Confirm Cancellation</button>
    </div>
  </form>
</dialog>

<script>
function openGroomingCancelDialog() {
  var dlg = document.getElementById('grooming-cancel-dialog');
  var sel = document.getElementById('grooming-cancel-reason');
  if (!dlg) return;
  if (sel) sel.value = '';
  if (typeof dlg.showModal === 'function') dlg.showModal();
  else dlg.setAttribute('open', '');
}
function closeGroomingCancelDialog() {
  var dlg = document.getElementById('grooming-cancel-dialog');
  if (!dlg) return;
  if (typeof dlg.close === 'function') dlg.close();
  else dlg.removeAttribute('open');
}
</script>
<?php endif; ?>
