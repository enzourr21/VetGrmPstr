<?php
$isWorkerView = !empty($isSalonWorker);
$cancelReasons = $cancellationReasons ?? \App\Services\GroomingWorkflowService::CANCELLATION_REASONS;
?>

<div class="page-header">
  <div>
    <h1><?= $isWorkerView ? 'Active Appointments' : 'Grooming appointment requests' ?></h1>
    <p class="muted">
      <?= $isWorkerView
        ? 'Pending and In Progress grooming appointments eligible for your position.'
        : 'Review incoming customer appointment requests and update booking statuses.' ?>
    </p>
  </div>
  <div class="row" style="gap: 0.6rem; flex-wrap: wrap;">
    <?php if (!$isWorkerView): ?>
      <a href="/staff/workspace" class="btn ghost btn-sm">Employee Workspace</a>
    <?php endif; ?>
    <form method="get" action="/staff/appointments" class="row" style="align-items: center; gap: 0.5rem; margin: 0;">
      <label for="status" style="margin: 0; white-space: nowrap;">Status</label>
      <select id="status" name="status" style="width: auto; min-width: 140px;" onchange="this.form.submit()">
        <option value=""><?= $isWorkerView ? 'All Active' : 'All' ?></option>
        <?php foreach ($statuses as $s): ?><option value="<?= e($s) ?>" <?= $filter === $s ? 'selected' : '' ?>><?= e($s) ?></option><?php endforeach; ?>
      </select>
    </form>
  </div>
</div>

<?php if (!$rows): ?>
  <div class="card"><p class="muted"><?= $isWorkerView ? 'No Pending or In Progress appointments found.' : 'No requests found.' ?></p></div>
<?php else: ?>
<style>
  .appt-clickable-row {
    cursor: pointer;
    transition: background-color 140ms ease;
  }
  .appt-clickable-row:hover {
    background: var(--surface-tint, #eef6f3);
  }
  .appt-clickable-row:focus-visible {
    outline: 2px solid var(--brand, #0d6e57);
    outline-offset: -2px;
  }
  .appt-actions-cell {
    text-align: right;
    white-space: nowrap;
  }
  .appt-actions-inline {
    display: inline-flex;
    align-items: center;
    justify-content: flex-end;
    gap: 0.45rem;
    flex-wrap: nowrap;
    white-space: nowrap;
  }
  .appt-actions-inline form {
    display: inline-flex;
    margin: 0;
  }
</style>

<div class="table-wrap">
<table>
  <thead>
    <tr>
      <th>#</th>
      <th>Customer</th>
      <th>Pets</th>
      <?php if ($isWorkerView): ?><th>Services</th><?php endif; ?>
      <th>Scheduled</th>
      <th>Status</th>
      <?php if ($isWorkerView): ?><th style="text-align: right;">Actions</th><?php endif; ?>
    </tr>
  </thead>
  <tbody>
  <?php foreach ($rows as $r): ?>
    <?php
      $aid = (int)$r['appointment_id'];
      $st = (string)$r['status_name'];
    ?>
    <tr
      class="appt-clickable-row"
      data-appointment-id="<?= $aid ?>"
      data-appointment-href="/staff/appointments/<?= $aid ?>"
      data-status="<?= e($st) ?>"
      tabindex="0"
    >
      <td class="tabular"><a href="/staff/appointments/<?= $aid ?>"><strong>#<?= $aid ?></strong></a></td>
      <td><strong><?= e($r['customer_name']) ?></strong></td>
      <td><?= e($r['pets']) ?></td>
      <?php if ($isWorkerView): ?><td><?= e($r['services_summary'] ?? '') ?></td><?php endif; ?>
      <td class="tabular"><?= e($r['preferred_date']) ?> <?= e($r['preferred_time'] ? substr((string)$r['preferred_time'], 0, 5) : '') ?></td>
      <td>
        <span class="status <?= $st === 'In Progress' ? 'ok' : ($st === 'Pending' ? 'warn' : ($st === 'Confirmed' ? 'ok' : ($st === 'Cancelled' ? 'err' : ''))) ?>">
          <?= e($st) ?>
        </span>
      </td>
      <?php if ($isWorkerView): ?>
        <td class="appt-actions-cell">
          <div class="appt-actions-inline">
            <?php if ($st === 'Pending'): ?>
              <form method="post" action="/staff/appointments/<?= $aid ?>/start">
                <?= \App\Core\CSRF::field() ?>
                <input type="hidden" name="return_to" value="/staff/appointments">
                <button type="submit" class="btn secondary btn-sm">Start</button>
              </form>
              <button type="button" class="btn ghost btn-sm" style="color: var(--err); border-color: var(--err);" onclick="openGroomingCancelDialog(<?= $aid ?>, '/staff/appointments/<?= $aid ?>/cancel')">Cancel</button>
            <?php elseif ($st === 'In Progress'): ?>
              <form method="post" action="/staff/appointments/<?= $aid ?>/complete">
                <?= \App\Core\CSRF::field() ?>
                <input type="hidden" name="return_to" value="/staff/appointments">
                <button type="submit" class="btn primary btn-sm">Complete</button>
              </form>
            <?php endif; ?>
          </div>
        </td>
      <?php endif; ?>
    </tr>
  <?php endforeach; ?>
  </tbody>
</table>
</div>
<?php
  $apptModalReturnTo = '/staff/appointments';
  require __DIR__ . '/_appointment_modal.php';
?>
<?php endif; ?>

<dialog class="modal" id="grooming-cancel-dialog" aria-labelledby="grooming-cancel-dialog-title">
  <div class="modal-head">
    <h3 id="grooming-cancel-dialog-title" style="margin: 0;">Cancel Appointment</h3>
    <button type="button" class="btn ghost btn-sm" onclick="closeGroomingCancelDialog()" aria-label="Close">&times;</button>
  </div>
  <form method="post" id="grooming-cancel-form" action="" style="padding: 1.25rem;">
    <?= \App\Core\CSRF::field() ?>
    <p class="muted" style="margin-top: 0;">Select a cancellation reason and confirm cancelling <strong id="grooming-cancel-appt-label">this appointment</strong>.</p>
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
function openGroomingCancelDialog(apptId, actionUrl) {
  var dlg = document.getElementById('grooming-cancel-dialog');
  var form = document.getElementById('grooming-cancel-form');
  var label = document.getElementById('grooming-cancel-appt-label');
  var sel = document.getElementById('grooming-cancel-reason');
  if (!dlg || !form) return;
  form.action = actionUrl;
  if (label) label.textContent = 'Appointment #' + apptId;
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
