<?php
$ov = $overview ?? [
    'completed_all_time' => 0,
    'pending_today' => 0,
    'completed_today' => 0,
    'active_appointments' => [],
    'timezone' => \App\Services\GroomingWorkflowService::DEFAULT_TIMEZONE,
    'today_local' => date('Y-m-d'),
];
$activeAppointments = $ov['active_appointments'] ?? [];
$cancelReasons = $cancellationReasons ?? \App\Services\GroomingWorkflowService::CANCELLATION_REASONS;
?>

<div class="page-head" style="margin-bottom: 1.5rem;">
  <div>
    <p class="eyebrow">Salon Worker Workspace</p>
    <h1>Overview</h1>
    <p class="muted">
      <?= e(($emp['first_name'] ?? 'Salon') . ' ' . ($emp['last_name'] ?? 'Worker')) ?>
      &middot; <strong><?= e($emp['position'] ?? 'Salon Worker') ?></strong>
    </p>
  </div>
</div>

<!-- Exactly 3 Overview Trackers -->
<section class="grid grid-3" style="margin-bottom: 1.5rem; gap: 1rem;" aria-label="Salon Worker Appointment Trackers" data-salon-worker-trackers>
  <article class="card" data-tracker="completed-all-time">
    <p class="caption muted" style="margin: 0 0 0.35rem 0; font-weight: 600; text-transform: uppercase;">Completed Appointments — All Time</p>
    <strong class="stat-value tabular" style="font-size: 2rem; line-height: 1.1; color: var(--ok);"><?= (int)$ov['completed_all_time'] ?></strong>
  </article>

  <article class="card" data-tracker="pending-today">
    <p class="caption muted" style="margin: 0 0 0.35rem 0; font-weight: 600; text-transform: uppercase;">Pending Appointments — Today</p>
    <strong class="stat-value tabular" style="font-size: 2rem; line-height: 1.1; color: var(--warn);"><?= (int)$ov['pending_today'] ?></strong>
  </article>

  <article class="card" data-tracker="completed-today">
    <p class="caption muted" style="margin: 0 0 0.35rem 0; font-weight: 600; text-transform: uppercase;">Completed Appointments — Today</p>
    <strong class="stat-value tabular" style="font-size: 2rem; line-height: 1.1; color: var(--brand);"><?= (int)$ov['completed_today'] ?></strong>
  </article>
</section>

<!-- Pending & In Progress Appointments Only -->
<section class="card" aria-label="Pending and In Progress Appointments" data-salon-worker-active-appointments>
  <div style="display: flex; justify-content: space-between; align-items: baseline; flex-wrap: wrap; gap: 0.75rem; margin-bottom: 1rem;">
    <div>
      <h2 style="margin: 0;">Pending &amp; In Progress Appointments</h2>
      <p class="caption muted" style="margin: 0.2rem 0 0 0;">Active grooming appointments ready for or currently in service.</p>
    </div>
    <a href="/staff/appointments" class="btn ghost btn-sm">Open Appointments &rarr;</a>
  </div>

  <?php if (empty($activeAppointments)): ?>
    <div class="empty" style="padding: 2rem 1rem;">No Pending or In Progress appointments right now.</div>
  <?php else: ?>
    <div class="table-wrap">
      <table>
        <thead>
          <tr>
            <th>Appointment</th>
            <th>Customer</th>
            <th>Pets</th>
            <th>Services</th>
            <th>Schedule</th>
            <th>Status</th>
            <th style="text-align: right;">Actions</th>
          </tr>
        </thead>
        <tbody>
          <?php foreach ($activeAppointments as $appt): ?>
            <?php
              $aid = (int)$appt['appointment_id'];
              $st = (string)$appt['status_name'];
              $isPending = ($st === 'Pending');
              $isInProgress = ($st === 'In Progress');
            ?>
            <tr data-appointment-id="<?= $aid ?>" data-status="<?= e($st) ?>">
              <td class="tabular"><a href="/staff/appointments/<?= $aid ?>"><strong>#<?= $aid ?></strong></a></td>
              <td><strong><?= e($appt['customer_name'] ?? '') ?></strong></td>
              <td><?= e($appt['pets'] ?? '') ?></td>
              <td><?= e($appt['services_summary'] ?? '') ?></td>
              <td class="tabular"><?= e($appt['preferred_date'] ?? '') ?> <?= e(!empty($appt['preferred_time']) ? substr((string)$appt['preferred_time'], 0, 5) : '') ?></td>
              <td><span class="status <?= $isInProgress ? 'ok' : 'warn' ?>"><?= e($st) ?></span></td>
              <td style="text-align: right;">
                <div class="row" style="justify-content: flex-end; gap: 0.4rem; flex-wrap: wrap;">
                  <?php if (empty($isSuper)): ?>
                    <?php if ($isPending): ?>
                      <form method="post" action="/staff/appointments/<?= $aid ?>/start" style="margin: 0;">
                        <?= \App\Core\CSRF::field() ?>
                        <button type="submit" class="btn secondary btn-sm">Start</button>
                      </form>
                      <button type="button" class="btn ghost btn-sm" style="color: var(--err); border-color: var(--err);" onclick="openGroomingCancelDialog(<?= $aid ?>, '/staff/appointments/<?= $aid ?>/cancel')">Cancel</button>
                    <?php elseif ($isInProgress): ?>
                      <form method="post" action="/staff/appointments/<?= $aid ?>/complete" style="margin: 0;">
                        <?= \App\Core\CSRF::field() ?>
                        <button type="submit" class="btn primary btn-sm">Complete</button>
                      </form>
                    <?php endif; ?>
                  <?php endif; ?>
                  <a href="/staff/appointments/<?= $aid ?>" class="btn ghost btn-sm">Open</a>
                </div>
              </td>
            </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div>
  <?php endif; ?>
</section>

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
