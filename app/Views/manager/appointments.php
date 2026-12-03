<?php require __DIR__ . '/_nav.php'; ?>

<div class="page-head">
  <div>
    <p class="eyebrow"><?= e($unitName) ?> Schedule Management</p>
    <h1>Grooming Appointments Calendar</h1>
    <p class="muted">7-day chronological weekly schedule for <?= e($unitName) ?>. Select any appointment block to inspect details and manage confirmed bookings.</p>
  </div>
</div>

<!-- Calendar Navigation Row: Previous and Next arrow buttons at opposite ends -->
<div class="card grooming-cal-toolbar" style="padding: 0.75rem 1.25rem; margin-bottom: 0.85rem;">
  <div class="grooming-cal-nav-row">
    <!-- Far Left: Previous 7-Day Range (arrow only: ‹) -->
    <a href="/manager/appointments<?= $unitQuery ?><?= !empty($unitQuery) ? '&' : '?' ?>start=<?= e($prevWeekStart) ?>"
       class="btn secondary btn-sm grooming-cal-nav-btn"
       id="grooming-cal-prev"
       title="Previous 7 days"
       aria-label="Previous 7 days">&lsaquo;</a>

    <!-- Center: Today button, Active 7-Day Range Label, and Month Picker -->
    <div class="grooming-cal-nav-center">
      <a href="/manager/appointments<?= $unitQuery ?><?= !empty($unitQuery) ? '&' : '?' ?>start=<?= e($todayWeekStart) ?>"
         class="btn <?= $isCurrentWeek ? 'secondary' : 'ghost' ?> btn-sm grooming-cal-today-btn"
         id="grooming-cal-today">
        Today
      </a>

      <strong class="grooming-cal-range-label" id="grooming-cal-range-label">
        <?= e($rangeHeading) ?>
      </strong>
      <span class="meta-label" id="grooming-cal-overlap-badge" title="Maximum allowed appointment overlap configured for <?= e($unitName) ?>">
        Max Overlap: <?= (int)($maxOverlapMinutes ?? 15) ?>m
      </span>

      <form method="get" action="/manager/appointments" class="grooming-cal-month-form" id="grooming-cal-month-form">
        <?php if (!empty($isSuper)): ?>
          <input type="hidden" name="unit_id" value="<?= (int)$unitId ?>">
        <?php endif; ?>
        <input type="month"
               id="grooming-cal-month-picker"
               name="month"
               value="<?= e($monthPickerValue) ?>"
               title="Select month to start calendar at first day"
               aria-label="Select month to start calendar at first day"
               class="grooming-cal-month-input">
        <noscript><button type="submit" class="btn ghost btn-sm">Go</button></noscript>
      </form>
    </div>

    <!-- Far Right: Next 7-Day Range (arrow only: ›) -->
    <a href="/manager/appointments<?= $unitQuery ?><?= !empty($unitQuery) ? '&' : '?' ?>start=<?= e($nextWeekStart) ?>"
       class="btn secondary btn-sm grooming-cal-nav-btn"
       id="grooming-cal-next"
       title="Next 7 days"
       aria-label="Next 7 days">&rsaquo;</a>
  </div>
</div>

<!-- Google Calendar-inspired 7-Day Weekly Calendar -->
<div class="card grooming-weekly-calendar-card" id="grooming-weekly-calendar-card">
  <!-- 7-Day Column Header Row -->
  <div class="grooming-cal-header-grid">
    <div class="grooming-cal-time-gutter-head">GMT+8</div>
    <?php foreach ($weekDays as $dayInfo): ?>
      <div class="grooming-cal-day-head <?= $dayInfo['is_today'] ? 'is-today' : '' ?>" data-date="<?= e($dayInfo['date']) ?>">
        <span class="grooming-cal-day-name"><?= e($dayInfo['day_short']) ?></span>
        <strong class="grooming-cal-day-num <?= $dayInfo['is_today'] ? 'is-today-num' : '' ?>">
          <?= e($dayInfo['day_label']) ?>
        </strong>
      </div>
    <?php endforeach; ?>
  </div>

  <!-- Vertical Time Grid + 7 Day Columns -->
  <div class="grooming-cal-body-wrap" id="grooming-cal-body-wrap">
    <div class="grooming-cal-body-grid" style="height: <?= (int)$gridHeightPx ?>px;">
      <!-- Left Time Axis Gutter -->
      <div class="grooming-cal-time-gutter">
        <?php for ($hour = $gridStartHour; $hour <= $gridEndHour; $hour++): ?>
          <?php
            $topPx = ($hour - $gridStartHour) * 60;
            $label = date('g A', mktime($hour, 0, 0));
          ?>
          <div class="grooming-cal-time-label" style="top: <?= (int)$topPx ?>px;">
            <span><?= e($label) ?></span>
          </div>
        <?php endfor; ?>
      </div>

      <!-- 7 Chronological Day Columns -->
      <?php foreach ($weekDays as $dayIndex => $dayInfo): ?>
        <?php
          $dateKey = $dayInfo['date'];
          $dayAppts = $appointmentsByDate[$dateKey] ?? [];
        ?>
        <div class="grooming-cal-day-col <?= $dayInfo['is_today'] ? 'is-today-col' : '' ?>"
             data-date="<?= e($dateKey) ?>"
             data-day-index="<?= (int)$dayIndex ?>">
          <!-- Hourly Horizontal Guide Lines -->
          <?php for ($hour = $gridStartHour; $hour < $gridEndHour; $hour++): ?>
            <div class="grooming-cal-hour-cell" style="top: <?= (int)(($hour - $gridStartHour) * 60) ?>px; height: 60px;"></div>
          <?php endfor; ?>

          <!-- Appointment Blocks Positioned by Time, Duration & Overlap Sub-Column -->
          <?php foreach ($dayAppts as $appt): ?>
            <?php
              $apptId = (int)$appt['appointment_id'];
              $isSelected = ($selectedApptId === $apptId);
              $totalCols = max(1, (int)$appt['overlap_total_cols']);
              $colIdx = (int)$appt['overlap_col_index'];
              $widthPct = round(100 / $totalCols, 4);
              $leftPct = round($colIdx * (100 / $totalCols), 4);
            ?>
            <button type="button"
                    class="grooming-cal-appt-block <?= e($appt['color_class']) ?> <?= $isSelected ? 'is-selected' : '' ?>"
                    id="grooming-appt-block-<?= $apptId ?>"
                    data-appt-id="<?= $apptId ?>"
                    data-day-index="<?= (int)$dayIndex ?>"
                    data-status="<?= e($appt['status_name']) ?>"
                    data-status-color="<?= e($appt['status_color_name']) ?>"
                    style="top: <?= (int)$appt['top_px'] ?>px; height: <?= (int)$appt['height_px'] ?>px; left: calc(<?= $leftPct ?>% + 2px); width: calc(<?= $widthPct ?>% - 4px);"
                    aria-expanded="<?= $isSelected ? 'true' : 'false' ?>"
                    aria-controls="grooming-speech-bubble-<?= $apptId ?>">
              <strong class="grooming-cal-block-id">#<?= $apptId ?></strong>
              <span class="grooming-cal-block-time"><?= e($appt['time_coverage']) ?></span>
            </button>
          <?php endforeach; ?>
        </div>
      <?php endforeach; ?>
    </div>

    <!-- Speech-Bubble Dialogue Boxes (One per appointment in the visible 7-day range) -->
    <?php foreach ($allVisibleAppointments as $appt): ?>
      <?php
        $apptId = (int)$appt['appointment_id'];
        $isSelected = ($selectedApptId === $apptId);
        $statusName = (string)$appt['status_name'];
        $isConfirmedManageable = in_array($statusName, ['Confirmed', 'In Progress'], true);
        $isPendingRequest = in_array($statusName, ['Pending', 'Awaiting Customer Response'], true);
        $tailSide = ((int)$appt['day_index'] >= 4) ? 'tail-right' : 'tail-left';
      ?>
      <aside class="grooming-speech-bubble <?= $tailSide ?> <?= $isSelected ? 'is-open' : '' ?>"
             id="grooming-speech-bubble-<?= $apptId ?>"
             data-bubble-for="<?= $apptId ?>"
             role="dialog"
             aria-modal="false"
             aria-labelledby="grooming-bubble-title-<?= $apptId ?>"
             <?= $isSelected ? '' : 'hidden' ?>>
        <!-- Speech-Bubble Pointer / Tail -->
        <div class="grooming-speech-bubble-tail" aria-hidden="true"></div>

        <div class="grooming-speech-bubble-header">
          <div>
            <span class="eyebrow" style="margin-bottom: 0.15rem;">Grooming Appointment</span>
            <h3 id="grooming-bubble-title-<?= $apptId ?>" style="margin: 0; font-size: 1.1rem;">
              Appointment #<?= $apptId ?>
            </h3>
          </div>
          <div style="display: flex; align-items: center; gap: 0.5rem;">
            <span class="status <?= e($appt['badge_class']) ?>"><?= e($statusName) ?></span>
            <button type="button"
                    class="grooming-bubble-close"
                    data-close-bubble="<?= $apptId ?>"
                    aria-label="Close appointment dialogue">&times;</button>
          </div>
        </div>

        <div class="grooming-speech-bubble-body">
          <dl class="grooming-bubble-dl">
            <div>
              <dt>Scheduled Date</dt>
              <dd><?= e($appt['formatted_date']) ?></dd>
            </div>
            <div>
              <dt>Time Coverage</dt>
              <dd class="tabular"><?= e($appt['time_coverage']) ?> (<?= (int)$appt['duration_minutes'] ?> mins)</dd>
            </div>
            <div>
              <dt>Customer</dt>
              <dd>
                <strong><?= e($appt['customer_name']) ?></strong>
                <?php if (!empty($appt['customer_phone'])): ?>
                  <span class="caption"> &middot; <?= e($appt['customer_phone']) ?></span>
                <?php endif; ?>
              </dd>
            </div>
            <div>
              <dt>Pet &amp; Breed</dt>
              <dd><?= e($appt['pet_summary']) ?></dd>
            </div>
            <div>
              <dt>Grooming Services</dt>
              <dd><?= e($appt['services_summary']) ?></dd>
            </div>
            <div>
              <dt>Participating Salon Workers</dt>
              <dd><strong><?= e($appt['assigned_employee'] ?: 'No participants yet') ?></strong></dd>
            </div>
            <?php if (!empty($appt['notes'])): ?>
              <div>
                <dt>Notes</dt>
                <dd style="white-space: pre-line; font-size: 0.82rem;"><?= e($appt['notes']) ?></dd>
              </div>
            <?php endif; ?>
          </dl>

          <!-- Appointment Management Controls Scoped by Status & Permission Rules -->
          <div class="grooming-bubble-actions">
            <?php
              $isScheduledPending = ($statusName === 'Pending' && !empty($appt['appointment_begin']));
              $isCancellable = ($statusName === 'Confirmed' || $isScheduledPending);
              $cancelReasons = $cancellationReasons ?? \App\Services\GroomingWorkflowService::CANCELLATION_REASONS;
            ?>
            <?php if ($statusName === 'In Progress'): ?>
              <div style="display: flex; flex-wrap: wrap; gap: 0.4rem;">
                <form method="post" action="/manager/appointments/<?= $apptId ?>/complete<?= $unitQuery ?>" style="margin: 0;">
                  <?= \App\Core\CSRF::field() ?>
                  <input type="hidden" name="return_start" value="<?= e($startDateStr) ?>">
                  <button type="submit" class="btn btn-sm">Mark Completed</button>
                </form>
              </div>
              <div class="grooming-bubble-notice" style="margin-top: 0.5rem;">
                In Progress appointments cannot be cancelled.
              </div>
            <?php elseif ($isCancellable): ?>
              <div style="display: flex; flex-wrap: wrap; gap: 0.4rem;">
                <?php if ($isScheduledPending): ?>
                  <form method="post" action="/manager/appointments/<?= $apptId ?>/status<?= $unitQuery ?>" style="margin: 0;">
                    <?= \App\Core\CSRF::field() ?>
                    <input type="hidden" name="return_start" value="<?= e($startDateStr) ?>">
                    <input type="hidden" name="status" value="In Progress">
                    <button type="submit" class="btn secondary btn-sm">Start In Progress</button>
                  </form>
                <?php endif; ?>
                <button type="button"
                        class="btn ghost btn-sm"
                        style="color: var(--err); border-color: var(--err);"
                        onclick="openManagerCancelDialog(<?= $apptId ?>, '<?= e($startDateStr) ?>')">Cancel</button>
              </div>
            <?php elseif ($isPendingRequest): ?>
              <div class="grooming-bubble-notice">
                <strong>Pending Customer Request:</strong> Initial intake confirmation and rejection of pending requests are handled by the Grooming Receptionist.
              </div>
            <?php else: ?>
              <div class="grooming-bubble-notice">
                This appointment is in <strong><?= e($statusName) ?></strong> status and is archived as a historical record.
              </div>
            <?php endif; ?>
          </div>
        </div>
      </aside>
    <?php endforeach; ?>
  </div>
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

