<?php require __DIR__ . '/_nav.php'; ?>

<div class="page-head">
  <div>
    <p class="eyebrow"><?= e($unitName) ?> Schedule Management</p>
    <h1>Grooming Appointments Calendar</h1>
    <p class="muted">7-day chronological weekly schedule for <?= e($unitName) ?>. Select any appointment block to inspect details and manage confirmed bookings.</p>
  </div>
</div>

<div id="manager-appointments-calendar" data-async-region="manager-appointments-calendar">
  <?php require __DIR__ . '/_appointments_calendar.php'; ?>
</div>

<?php $mgrCancelReasons = $cancellationReasons ?? \App\Services\GroomingWorkflowService::CANCELLATION_REASONS; ?>
<dialog class="modal" id="mgr-cancel-dialog" aria-labelledby="mgr-cancel-dialog-title">
  <div class="modal-head">
    <h3 id="mgr-cancel-dialog-title" style="margin: 0;">Cancel Grooming Appointment</h3>
    <button type="button" class="btn ghost btn-sm" onclick="closeManagerCancelDialog()" aria-label="Close">&times;</button>
  </div>
  <form method="post" id="mgr-cancel-form" action="" style="padding: 1.25rem;">
    <?= \App\Core\CSRF::field() ?>
    <input type="hidden" name="return_start" id="mgr-cancel-return-start" value="">
    <p class="muted" style="margin-top: 0;">Select a cancellation reason and confirm cancelling <strong id="mgr-cancel-appt-label">this appointment</strong>.</p>
    <div class="field" style="margin-bottom: 1rem;">
      <label for="mgr-cancel-reason" style="display: block; font-weight: 600; margin-bottom: 0.35rem;">Cancellation Reason *</label>
      <select id="mgr-cancel-reason" name="cancellation_reason" required style="width: 100%;">
        <option value="">-- Select a reason --</option>
        <?php foreach ($mgrCancelReasons as $cr): ?>
          <option value="<?= e($cr) ?>"><?= e($cr) ?></option>
        <?php endforeach; ?>
      </select>
    </div>
    <div class="row" style="justify-content: flex-end; gap: 0.5rem;">
      <button type="button" class="btn ghost btn-sm" onclick="closeManagerCancelDialog()">Keep Appointment</button>
      <button type="submit" class="btn danger btn-sm">Confirm Cancellation</button>
    </div>
  </form>
</dialog>

<script>
function openManagerCancelDialog(apptId, returnStart) {
  var dlg = document.getElementById('mgr-cancel-dialog');
  var form = document.getElementById('mgr-cancel-form');
  var label = document.getElementById('mgr-cancel-appt-label');
  var rs = document.getElementById('mgr-cancel-return-start');
  var sel = document.getElementById('mgr-cancel-reason');
  if (!dlg || !form) return;
  form.action = '/manager/appointments/' + apptId + '/cancel<?= e($unitQuery) ?>';
  if (label) label.textContent = 'Appointment #' + apptId;
  if (rs) rs.value = returnStart || '';
  if (sel) sel.value = '';
  if (typeof dlg.showModal === 'function') dlg.showModal();
  else dlg.setAttribute('open', '');
}
function closeManagerCancelDialog() {
  var dlg = document.getElementById('mgr-cancel-dialog');
  if (!dlg) return;
  if (typeof dlg.close === 'function') dlg.close();
  else dlg.removeAttribute('open');
}
</script>
