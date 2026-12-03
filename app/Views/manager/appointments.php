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
              <dd>
                <?php $bmParticipants = $appt['participants'] ?? []; ?>
                <?php if (!empty($bmParticipants)): ?>
                  <div style="display: flex; flex-direction: column; gap: 0.2rem;">
                    <?php foreach ($bmParticipants as $bp): ?>
                      <div>
                        <strong><?= e($bp['participant_name']) ?></strong>
                        <span class="caption muted">(<?= e($bp['position_snapshot']) ?>)</span>
                      </div>
                    <?php endforeach; ?>
                  </div>
                <?php else: ?>
                  <strong><?= e($appt['assigned_employee'] ?: 'No participants yet') ?></strong>
                <?php endif; ?>
              </dd>
            </div>
            <?php if (!empty($appt['notes'])): ?>
              <div>
                <dt>Notes</dt>
                <dd style="white-space: pre-line; font-size: 0.82rem;"><?= e($appt['notes']) ?></dd>
              </div>
            <?php endif; ?>
          </dl>

          <!-- Read-Only Service Progress & History Monitoring (Business Manager) -->
          <?php
            $bmServices = $appt['performed_services'] ?? [];
            $bmHistory = $appt['progress_history'] ?? [];
            $bmFormatPs = static function (?string $st): array {
                return match ($st) {
                    'in_progress' => ['In Progress', 'warn'],
                    'completed' => ['Completed', 'ok'],
                    'cancelled' => ['Cancelled', 'err'],
                    'pending' => ['Pending', ''],
                    default => [ucfirst((string)$st), ''],
                };
            };
          ?>
          <div class="grooming-progress-section" data-progress-monitor="manager-readonly">
            <h4 class="grooming-progress-heading">Service Progress (Read-Only)</h4>
            <?php if (empty($bmServices)): ?>
              <p class="caption muted" style="margin: 0;">No performed services seeded yet.</p>
            <?php else: ?>
              <div class="grooming-progress-list">
                <?php foreach ($bmServices as $bps): ?>
                  <?php [$bpsLabel, $bpsBadge] = $bmFormatPs((string)($bps['performed_status'] ?? 'pending')); ?>
                  <div class="grooming-progress-item">
                    <div class="grooming-progress-item-row">
                      <div>
                        <strong><?= e($bps['service_name']) ?></strong>
                        <?php if (!empty($bps['pet_name'])): ?>
                          <span class="caption muted"> &middot; <?= e($bps['pet_name']) ?></span>
                        <?php endif; ?>
                      </div>
                      <span class="status <?= e($bpsBadge) ?>"><?= e($bpsLabel) ?></span>
                    </div>
                  </div>
                <?php endforeach; ?>
              </div>
            <?php endif; ?>
          </div>

          <div class="grooming-progress-section" data-progress-history="manager-readonly">
            <h4 class="grooming-progress-heading">Progress History (<?= count($bmHistory) ?>)</h4>
            <?php if (empty($bmHistory)): ?>
              <p class="caption muted" style="margin: 0;">No service progress transitions recorded yet.</p>
            <?php else: ?>
              <div class="grooming-history-list">
                <?php foreach ($bmHistory as $bh): ?>
                  <?php
                    [$bPrevLabel] = $bmFormatPs($bh['previous_status'] ?? null);
                    [$bNewLabel, $bNewBadge] = $bmFormatPs($bh['new_status'] ?? 'pending');
                  ?>
                  <div class="grooming-history-item">
                    <div class="grooming-progress-item-row">
                      <span>
                        <strong><?= e($bh['service_name']) ?></strong>
                        <?php if (!empty($bh['pet_name'])): ?>
                          <span class="caption muted">(<?= e($bh['pet_name']) ?>)</span>
                        <?php endif; ?>
                      </span>
                      <span style="display: inline-flex; gap: 0.25rem; align-items: center;">
                        <?php if (!empty($bh['is_correction'])): ?>
                          <span class="status warn">Correction</span>
                        <?php endif; ?>
                        <span class="status <?= e($bNewBadge) ?>"><?= e($bNewLabel) ?></span>
                      </span>
                    </div>
                    <div class="grooming-history-meta tabular">
                      <?= $bh['previous_status'] !== null ? e($bPrevLabel) . ' &rarr; ' : '' ?><?= e($bNewLabel) ?>
                      &middot; <?= e($bh['actor_name']) ?> (<?= e($bh['actor_position_snapshot']) ?>)
                      <?php if (!empty($bh['created_at'])): ?>
                        &middot; <?= e($bh['created_at']) ?> UTC
                      <?php endif; ?>
                    </div>
                    <?php if (!empty($bh['correction_reason'])): ?>
                      <div class="grooming-history-reason">
                        <strong>Reason:</strong> <?= e($bh['correction_reason']) ?>
                      </div>
                    <?php endif; ?>
                    <?php if (!empty($bh['notes'])): ?>
                      <div class="grooming-history-reason">
                        <strong>Note:</strong> <?= e($bh['notes']) ?>
                      </div>
                    <?php endif; ?>
                  </div>
                <?php endforeach; ?>
              </div>
            <?php endif; ?>
          </div>

          <!-- Appointment Management Controls Scoped by Status & Permission Rules -->
          <div class="grooming-bubble-actions">
            <?php if ($isConfirmedManageable): ?>
              <!-- 1. Confirmed Appointment Status Progression -->
              <div style="display: flex; flex-wrap: wrap; gap: 0.4rem;">
                <?php if ($statusName === 'Confirmed'): ?>
                  <form method="post" action="/manager/appointments/<?= $apptId ?>/status<?= $unitQuery ?>" style="margin: 0;">
                    <?= \App\Core\CSRF::field() ?>
                    <input type="hidden" name="return_start" value="<?= e($startDateStr) ?>">
                    <input type="hidden" name="status" value="In Progress">
                    <button type="submit" class="btn secondary btn-sm">Start In Progress</button>
                  </form>
                  <form method="post" action="/manager/appointments/<?= $apptId ?>/status<?= $unitQuery ?>" style="margin: 0;">
                    <?= \App\Core\CSRF::field() ?>
                    <input type="hidden" name="return_start" value="<?= e($startDateStr) ?>">
                    <input type="hidden" name="status" value="No-Show">
                    <button type="submit" class="btn ghost btn-sm">Mark No-Show</button>
                  </form>
                <?php endif; ?>

                <form method="post" action="/manager/appointments/<?= $apptId ?>/complete<?= $unitQuery ?>" style="margin: 0;">
                  <?= \App\Core\CSRF::field() ?>
                  <input type="hidden" name="return_start" value="<?= e($startDateStr) ?>">
                  <button type="submit" class="btn btn-sm">Mark Completed</button>
                </form>
              </div>

              <!-- 3. Cancel Appointment (Mandatory Reason) -->
              <form method="post" action="/manager/appointments/<?= $apptId ?>/cancel<?= $unitQuery ?>" class="grooming-bubble-form" style="margin-top: 0.6rem; padding-top: 0.6rem; border-top: 1px solid var(--line);">
                <?= \App\Core\CSRF::field() ?>
                <input type="hidden" name="return_start" value="<?= e($startDateStr) ?>">
                <label for="cancel-reason-<?= $apptId ?>" class="caption" style="font-weight: 600; display: block; margin-bottom: 0.25rem; color: var(--err);">
                  Cancel Confirmed Appointment (Reason Required)
                </label>
                <div style="display: flex; gap: 0.4rem;">
                  <input type="text"
                         id="cancel-reason-<?= $apptId ?>"
                         name="cancellation_reason"
                         required
                         placeholder="Enter mandatory cancellation reason..."
                         style="flex: 1; font-size: 0.84rem; padding: 0.35rem 0.55rem;">
                  <button type="submit" class="btn ghost btn-sm" style="color: var(--err); border-color: var(--err);">Cancel</button>
                </div>
              </form>
            <?php elseif ($isPendingRequest): ?>
              <div class="grooming-bubble-notice">
                <strong>Pending Customer Request:</strong> Initial intake confirmation and rejection of pending requests are handled by the Grooming Receptionist. Once confirmed, the Business Manager can update appointment status or cancel the booking here.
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

