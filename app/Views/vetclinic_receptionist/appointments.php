<?php
$title = $title ?? 'Appointments · Veterinary Clinic Receptionist';
$activeTab = $activeTab ?? 'requests';
$reqList = $requests ?? [];
$walkInList = $walkInQueue ?? [];
$svcs = $medicalServices ?? [];
$cliniciansList = $clinicians ?? [];
$wkOffset = $weekOffset ?? 0;
$weekDays = $weekDays ?? [];
$rangeHeading = $rangeHeading ?? '7-Day Schedule';
$monthPickerValue = $monthPickerValue ?? date('Y-m');
$isCurrentWeek = $isCurrentWeek ?? true;
$prevWeekStart = $prevWeekStart ?? date('Y-m-d', strtotime('-7 days'));
$nextWeekStart = $nextWeekStart ?? date('Y-m-d', strtotime('+7 days'));
$todayWeekStart = $todayWeekStart ?? date('Y-m-d');
$gridStartHour = $gridStartHour ?? 8;
$gridEndHour = $gridEndHour ?? 20;
$gridHeightPx = $gridHeightPx ?? 720;
$appointmentsByDate = $appointmentsByDate ?? [];
$allVisibleAppointments = $allVisibleAppointments ?? [];
$selectedApptId = $selectedApptId ?? null;
$appointmentsBaseUrl = $appointmentsBaseUrl ?? '/vetclinic/receptionist/appointments';
$isBmViewer = !empty($isBmViewer);
$isSuperViewer = !empty($isSuper);
$viewerUnitId = (int)($unitId ?? 2);
$buildApptUrl = static function (array $params = []) use ($appointmentsBaseUrl, $isBmViewer, $isSuperViewer, $viewerUnitId): string {
    if ($isBmViewer && $isSuperViewer && !str_contains($appointmentsBaseUrl, '/units/')) {
        $params = array_merge(['unit_id' => $viewerUnitId], $params);
    }
    return $appointmentsBaseUrl . ($params !== [] ? '?' . http_build_query($params) : '');
};
?>

<div class="page-head" style="margin-bottom: 1.5rem;">
  <div>
    <h1>Appointments</h1>
  </div>
</div>

<!-- Navigation Tabs: Appointment Requests, Walk-in Queue, Appointments Calendar -->
<div class="tabs-nav" style="margin-bottom: 1.5rem;">
  <a href="<?= e($buildApptUrl(['tab' => 'requests'])) ?>"
     class="tab-link <?= $activeTab === 'requests' ? 'is-active' : '' ?>"
    >
    Appointment Requests
    <?php if (count($reqList) > 0): ?>
      <span class="status warn" style="margin-left: 0.4rem;">
        <?= count($reqList) ?>
      </span>
    <?php endif; ?>
  </a>
  <a href="<?= e($buildApptUrl(['tab' => 'walkins'])) ?>"
     class="tab-link <?= $activeTab === 'walkins' ? 'is-active' : '' ?>"
    >
    Walk-in Queue
    <span class="status <?= count($walkInList) > 0 ? 'warn' : 'neutral' ?>" style="margin-left: 0.4rem;">
      <?= count($walkInList) ?>
    </span>
  </a>
  <a href="<?= e($buildApptUrl(['tab' => 'calendar'])) ?>"
     class="tab-link <?= $activeTab === 'calendar' ? 'is-active' : '' ?>"
    >
    Appointments Calendar
  </a>
</div>

<?php if ($activeTab === 'requests'): ?>
  <!-- ========================================================================= -->
  <!-- TAB 1: APPOINTMENT REQUESTS                                                -->
  <!-- ========================================================================= -->
  <section class="card" style="padding: 1.5rem;">
    <div style="display: flex; justify-content: space-between; align-items: baseline; margin-bottom: 1rem;">
      <div>
        <h2 style="margin: 0; font-size: 1.25rem;">Incoming Appointment Requests (<?= count($reqList) ?>)</h2>
      </div>
    </div>

    <?php if (empty($reqList)): ?>
      <div class="empty" style="padding: 3rem 1rem; text-align: center;">
        <div style="font-size: 2.25rem; margin-bottom: 0.5rem;" aria-hidden="true">📬</div>
        <h3 style="margin: 0 0 0.35rem 0; font-size: 1.1rem; color: var(--color-text, #111827);">No Pending Requests</h3>
        <p class="muted" style="margin: 0; font-size: 0.9rem;">All customer booking requests have been processed. Switch to the Calendar tab to review current bookings.</p>
        <div style="margin-top: 1rem;">
          <a href="<?= e($buildApptUrl(['tab' => 'calendar'])) ?>" class="btn ghost btn-sm">Open Appointments Calendar</a>
        </div>
      </div>
    <?php else: ?>
      <div style="display: flex; flex-direction: column; gap: 1rem;">
        <?php foreach ($reqList as $req): ?>
          <div class="card" style="padding: 1.25rem; border: 1px solid var(--color-border, #e5e7eb); background: var(--color-bg-subtle, #f9fafb); border-radius: 8px;">
            <div style="display: flex; justify-content: space-between; align-items: flex-start; flex-wrap: wrap; gap: 0.75rem;">
              <div>
                <div style="display: flex; align-items: center; gap: 0.5rem;">
                  <span style="font-size: 1.15rem; font-weight: 700; color: var(--color-text, #111827);">
                    Request #<?= (int)$req['appointment_id'] ?>
                  </span>
                  <span class="status <?= e($req['status_badge_class'] ?? 'warn') ?>">
                    <?= e($req['display_status'] ?? 'Pending') ?>
                  </span>
                </div>
                <div class="caption muted" style="margin-top: 0.25rem;">
                  Submitted on <?= date('M j, Y g:i A', strtotime($req['created_at'])) ?>
                </div>
              </div>

              <div style="text-align: right;">
                <div style="font-size: 1.05rem; font-weight: 700; color: var(--brand, #0e8a75);">
                  ₱<?= number_format((float)$req['total_service_cost'], 2) ?>
                </div>
                <div class="caption muted">Est. Duration: ~<?= (int)$req['duration_minutes'] ?> mins</div>
              </div>
            </div>

            <!-- Details Grid -->
            <div style="display: grid; grid-template-columns: repeat(auto-fit, minmax(220px, 1fr)); gap: 1rem; margin-top: 1rem; padding-top: 0.75rem; border-top: 1px solid var(--color-border, #e5e7eb);">
              <div>
                <span class="caption muted" style="font-weight: 600; text-transform: uppercase;">Customer Information</span>
                <div style="font-weight: 600; color: var(--color-text, #111827); margin-top: 0.2rem;">
                  <?= e($req['customer_display_name']) ?>
                  <?php if (!empty($req['customer_id_display'])): ?>
                    <span class="caption muted">(#<?= (int)$req['customer_id_display'] ?>)</span>
                  <?php endif; ?>
                </div>
                <div class="caption muted">📞 <?= e($req['customer_phone'] ?: 'No phone') ?></div>
                <?php if (!empty($req['cust_email'])): ?>
                  <div class="caption muted">✉️ <?= e($req['cust_email']) ?></div>
                <?php endif; ?>
              </div>

              <div>
                <span class="caption muted" style="font-weight: 600; text-transform: uppercase;">Registered Pets</span>
                <div style="margin-top: 0.2rem; font-weight: 500;">
                  🐾 <?= e($req['pets_summary']) ?>
                </div>
              </div>

              <div>
                <?php if (!empty($req['service_list'])): ?>
                  <span class="caption muted" style="font-weight: 600; text-transform: uppercase;">Requested Medical Services</span>
                  <div style="margin-top: 0.2rem; display: flex; flex-direction: column; gap: 0.2rem;">
                    <?php foreach ($req['service_list'] as $sName): ?>
                      <div style="font-size: 0.85rem; color: var(--color-text, #374151);">
                        ✓ <?= e($sName) ?>
                      </div>
                    <?php endforeach; ?>
                  </div>
                <?php else: ?>
                  <span class="caption muted" style="font-weight: 600; text-transform: uppercase;">Reason for Visit</span>
                  <div style="margin-top: 0.2rem; display: flex; flex-direction: column; gap: 0.2rem;">
                    <?php if (!empty($req['pet_complaints']) && count($req['pet_complaints']) > 1): ?>
                      <?php foreach ($req['pet_complaints'] as $pc): ?>
                        <div style="font-size: 0.85rem; color: var(--color-text, #374151); white-space: pre-line;">
                          <strong><?= e($pc['pet_name']) ?>:</strong> <?= e($pc['chief_complaint']) ?>
                        </div>
                      <?php endforeach; ?>
                    <?php elseif (!empty($req['chief_complaint'])): ?>
                      <div style="font-size: 0.85rem; color: var(--color-text, #374151); white-space: pre-line;">
                        <?= e($req['chief_complaint']) ?>
                      </div>
                    <?php else: ?>
                      <div style="font-size: 0.85rem; color: var(--color-muted, #6b7280);">—</div>
                    <?php endif; ?>
                  </div>
                <?php endif; ?>
              </div>

              <div>
                <span class="caption muted" style="font-weight: 600; text-transform: uppercase;">Preferred Schedule</span>
                <div style="font-weight: 600; color: var(--color-text, #111827); margin-top: 0.2rem;">
                  📅 <?= date('M j, Y (D)', strtotime($req['preferred_date'])) ?>
                </div>
                <div style="font-size: 0.9rem; color: var(--color-text, #374151); margin-top: 0.15rem;">
                  🕒 <?= date('g:i A', strtotime($req['preferred_time'] ?: '09:00:00')) ?>
                </div>
              </div>
            </div>

            <?php if (!empty($req['display_notes'])): ?>
              <div style="margin-top: 0.75rem; padding: 0.65rem 0.85rem; background: #fff; border-radius: 6px; border: 1px solid var(--color-border, #e5e7eb); font-size: 0.85rem;">
                <span style="font-weight: 600; color: var(--color-muted, #4b5563);">Notes:</span>
                <span style="color: var(--color-text, #374151);"><?= nl2br(e($req['display_notes'])) ?></span>
              </div>
            <?php endif; ?>

            <!-- Action Buttons (Receptionist-scoped mutations) -->
            <?php if (!$isBmViewer): ?>
            <div style="display: flex; justify-content: flex-end; align-items: center; gap: 0.6rem; margin-top: 1rem; padding-top: 0.75rem; border-top: 1px solid var(--color-border, #e5e7eb);">
              <!-- Accept & Confirm Button (Opens Confirmation Modal) -->
              <button type="button"
                      class="btn primary btn-sm"
                      onclick="openAcceptConfirmModal(<?= (int)$req['appointment_id'] ?>, '<?= e($req['preferred_date'] ? date('M j, Y', strtotime($req['preferred_date'])) : '—') ?>', '<?= e(date('g:i A', strtotime($req['preferred_time'] ?: '09:00:00'))) ?>')">
                ✓ Accept &amp; Confirm
              </button>

              <!-- Propose Alternative Button (Opens Modal) -->
              <button type="button" class="btn ghost btn-sm" onclick="openProposeModal(<?= (int)$req['appointment_id'] ?>, '<?= e($req['preferred_date']) ?>', '<?= e($req['preferred_time'] ? substr($req['preferred_time'], 0, 5) : '09:00') ?>')">
                ⏱ Propose Alternative Time
              </button>

              <!-- Decline Form -->
              <form method="post" action="/vetclinic/receptionist/appointments/requests/<?= (int)$req['appointment_id'] ?>/reject" onsubmit="return confirm('Decline Veterinary Clinic appointment request #<?= (int)$req['appointment_id'] ?>?');">
                <?= \App\Core\CSRF::field() ?>
                <input type="hidden" name="reason" value="Clinical scheduling unavailability">
                <button type="submit" class="btn ghost btn-sm" style="color: #dc2626;">
                  ✕ Decline
                </button>
              </form>
            </div>
            <?php endif; ?>
          </div>
        <?php endforeach; ?>
      </div>
    <?php endif; ?>
  </section>

<?php elseif ($activeTab === 'walkins'): ?>
  <!-- ========================================================================= -->
  <!-- TAB 2: WALK-IN QUEUE (UNCLAIMED ARRIVALS ORDERED BY ARRIVAL TIME ASC)     -->
  <!-- ========================================================================= -->
  <section class="card" style="padding: 1.5rem;">
    <div style="display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 0.75rem; margin-bottom: 1.25rem;">
      <div>
        <h2 style="margin: 0; font-size: 1.25rem;">Walk-in Queue (<?= count($walkInList) ?> waiting)</h2>
        <p class="caption muted" style="margin: 0.25rem 0 0 0;">Ordered by arrival time (longest waiting first). Walk-ins remain off the scheduled calendar until claimed by a Veterinary Nurse or Veterinarian.</p>
      </div>
    </div>

    <?php if (empty($walkInList)): ?>
      <div class="empty" style="padding: 3rem 1rem; text-align: center;">
        <div style="font-size: 2.25rem; margin-bottom: 0.5rem;" aria-hidden="true">🩺</div>
        <h3 style="margin: 0 0 0.35rem 0; font-size: 1.1rem; color: var(--color-text, #111827);">No Walk-ins Waiting</h3>
        <p class="muted" style="margin: 0; font-size: 0.9rem;">New walk-in arrivals will appear here with automatic arrival timestamps until claimed by clinical staff.</p>
        <?php if (!$isBmViewer): ?>
        <div style="margin-top: 1rem;">
          <button type="button" class="btn primary btn-sm" onclick="openWalkinModal()">+ Register Walk-in</button>
        </div>
        <?php endif; ?>
      </div>
    <?php else: ?>
      <div style="display: flex; flex-direction: column; gap: 1rem;">
        <?php foreach ($walkInList as $wi): ?>
          <article class="card" style="padding: 1.25rem; border: 1px solid var(--color-border, #e5e7eb); background: var(--color-bg-subtle, #f9fafb); border-radius: 8px;">
            <div style="display: flex; justify-content: space-between; align-items: flex-start; flex-wrap: wrap; gap: 0.75rem;">
              <div>
                <div style="display: flex; align-items: center; gap: 0.5rem; flex-wrap: wrap;">
                  <span style="font-size: 1.1rem; font-weight: 700; color: var(--color-text, #111827);">
                    Walk-in #<?= (int)$wi['appointment_id'] ?>
                  </span>
                  <span class="status warn"><?= e($wi['queue_status_label']) ?></span>
                  <?php if (!empty($wi['is_guest'])): ?>
                    <span class="meta-label">Guest Walk-in</span>
                  <?php endif; ?>
                </div>
                <div class="caption muted" style="margin-top: 0.25rem;">
                  Arrived <?= e($wi['arrived_at_formatted']) ?> (<?= e($wi['timezone']) ?>)
                  · <strong><?= e($wi['wait_label']) ?></strong>
                </div>
              </div>
              <?php if (!$isBmViewer): ?>
              <div style="display: flex; align-items: center; gap: 0.5rem; flex-wrap: wrap;">
                <form method="post" action="/vetclinic/receptionist/appointments/walk-ins/<?= (int)$wi['appointment_id'] ?>/cancel" onsubmit="return confirm('Cancel waiting Walk-in #<?= (int)$wi['appointment_id'] ?>?');">
                  <?= \App\Core\CSRF::field() ?>
                  <input type="hidden" name="status" value="Cancelled">
                  <button type="submit" class="btn ghost btn-sm" style="color: #dc2626;">Cancel</button>
                </form>
              </div>
              <?php endif; ?>
            </div>

            <div style="display: grid; grid-template-columns: repeat(auto-fit, minmax(220px, 1fr)); gap: 1rem; margin-top: 1rem; padding-top: 0.75rem; border-top: 1px solid var(--color-border, #e5e7eb);">
              <div>
                <span class="caption muted" style="font-weight: 600; text-transform: uppercase;">Owner</span>
                <div style="font-weight: 600; color: var(--color-text, #111827); margin-top: 0.2rem;">
                  <?= e($wi['owner_name']) ?>
                  <?php if (!empty($wi['customer_id_display'])): ?>
                    <span class="caption muted">(#<?= (int)$wi['customer_id_display'] ?>)</span>
                  <?php endif; ?>
                </div>
                <?php if (!empty($wi['owner_phone'])): ?>
                  <div class="caption muted">📞 <?= e($wi['owner_phone']) ?></div>
                <?php endif; ?>
              </div>

              <div>
                <span class="caption muted" style="font-weight: 600; text-transform: uppercase;">Patient(s)</span>
                <div style="margin-top: 0.2rem; display: flex; flex-direction: column; gap: 0.2rem;">
                  <?php foreach ($wi['pets'] as $pt): ?>
                    <div style="font-weight: 500;">🐾 <?= e($pt['display']) ?></div>
                  <?php endforeach; ?>
                </div>
              </div>

              <div>
                <span class="caption muted" style="font-weight: 600; text-transform: uppercase;">Chief Complaint / Reason for Visit</span>
                <div style="margin-top: 0.2rem; color: var(--color-text, #111827); white-space: pre-line;">
                  <?= e($wi['chief_complaint'] !== '' ? $wi['chief_complaint'] : '—') ?>
                </div>
              </div>
            </div>

            <?php if (!empty($wi['receptionist_notes'])): ?>
              <div style="margin-top: 0.75rem; padding: 0.6rem 0.85rem; background: #fff; border-radius: 6px; border: 1px solid var(--color-border, #e5e7eb); font-size: 0.85rem;">
                <span style="font-weight: 600; color: var(--color-muted, #4b5563);">Receptionist Notes:</span>
                <span><?= nl2br(e($wi['receptionist_notes'])) ?></span>
              </div>
            <?php endif; ?>
          </article>
        <?php endforeach; ?>
      </div>
    <?php endif; ?>
  </section>

<?php else: ?>
  <!-- ========================================================================= -->
  <!-- TAB 3: APPOINTMENTS CALENDAR (7-Day Schedule with Overlap Layout)         -->
  <!-- ========================================================================= -->
  <!-- Calendar Navigation Toolbar Matching BM Structure -->
  <div class="card grooming-cal-toolbar" style="padding: 0.75rem 1.25rem; margin-bottom: 0.85rem;">
    <div class="grooming-cal-nav-row">
      <!-- Far Left: Previous 7-Day Range (arrow only: ‹) -->
      <a href="<?= e($buildApptUrl(['tab' => 'calendar', 'start' => $prevWeekStart])) ?>"
         class="btn secondary btn-sm grooming-cal-nav-btn"
         id="grooming-cal-prev"
         title="Previous 7 days"
         aria-label="Previous 7 days">&lsaquo;</a>

      <!-- Center: Today button, Active 7-Day Range Label, Max Overlap badge, and Month Picker -->
      <div class="grooming-cal-nav-center">
        <a href="<?= e($buildApptUrl(['tab' => 'calendar', 'start' => $todayWeekStart])) ?>"
           class="btn <?= $isCurrentWeek ? 'secondary' : 'ghost' ?> btn-sm grooming-cal-today-btn"
           id="grooming-cal-today">
          Today
        </a>

        <strong class="grooming-cal-range-label" id="grooming-cal-range-label">
          <?= e($rangeHeading) ?>
        </strong>
        <span class="meta-label" id="vet-cal-overlap-badge" title="Maximum allowed appointment overlap configured for Veterinary Clinic">
          Max Overlap: <?= (int)($maxOverlapMinutes ?? 15) ?>m
        </span>

        <form method="get" action="<?= e($appointmentsBaseUrl) ?>" class="grooming-cal-month-form" id="grooming-cal-month-form">
          <?php if ($isBmViewer && $isSuperViewer && !str_contains($appointmentsBaseUrl, '/units/')): ?>
            <input type="hidden" name="unit_id" value="<?= $viewerUnitId ?>">
          <?php endif; ?>
          <input type="hidden" name="tab" value="calendar">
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

      <!-- Far Right: Next 7-Day Range (arrow: ›) -->
      <div style="display: flex; align-items: center; gap: 0.75rem;">
        <a href="<?= e($buildApptUrl(['tab' => 'calendar', 'start' => $nextWeekStart])) ?>"
           class="btn secondary btn-sm grooming-cal-nav-btn"
           id="grooming-cal-next"
           title="Next 7 days"
           aria-label="Next 7 days">&rsaquo;</a>
      </div>
    </div>
  </div>

  <!-- Google Calendar-inspired 7-Day Weekly Calendar Matching BM -->
  <div class="card grooming-weekly-calendar-card" id="grooming-weekly-calendar-card">
    <!-- 7-Day Column Header Row -->
    <div class="grooming-cal-header-grid">
      <div class="grooming-cal-time-gutter-head">GMT+8</div>
      <?php foreach ($weekDays as $dayInfo): ?>
        <div class="grooming-cal-day-head <?= !empty($dayInfo['is_today']) ? 'is-today' : '' ?>" data-date="<?= e($dayInfo['date']) ?>">
          <span class="grooming-cal-day-name"><?= e($dayInfo['day_short'] ?? $dayInfo['day_name'] ?? '') ?></span>
          <strong class="grooming-cal-day-num <?= !empty($dayInfo['is_today']) ? 'is-today-num' : '' ?>">
            <?= e($dayInfo['day_label'] ?? (($dayInfo['month_short'] ?? '') . ' ' . ($dayInfo['day_num'] ?? ''))) ?>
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
                      aria-controls="grooming-speech-bubble-<?= $apptId ?>"
                      title="Appt #<?= $apptId ?>: <?= e($appt['customer_display_name']) ?> (<?= e($appt['time_coverage']) ?>)">
                <strong class="grooming-cal-block-id">#<?= $apptId ?><?= !empty($appt['customer_display_name']) ? ' · ' . e($appt['customer_display_name']) : '' ?></strong>
                <span class="grooming-cal-block-time"><?= e($appt['time_coverage']) ?></span>
                <?php if (!empty($appt['pets_summary']) && $appt['pets_summary'] !== 'No pet recorded'): ?>
                  <span class="grooming-cal-block-customer">🐾 <?= e($appt['pets_summary']) ?></span>
                <?php endif; ?>
              </button>
            <?php endforeach; ?>
          </div>
        <?php endforeach; ?>
      </div>

      <!-- Speech-Bubble Dialogue Boxes (One per appointment in the visible 7-day range, outside columns to avoid clipping) -->
      <?php foreach ($allVisibleAppointments as $appt): ?>
        <?php
          $apptId = (int)$appt['appointment_id'];
          $isSelected = ($selectedApptId === $apptId);
          $statusName = (string)$appt['status_name'];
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
              <span class="eyebrow" style="margin-bottom: 0.15rem;">Veterinary Medical Appointment</span>
              <h3 id="grooming-bubble-title-<?= $apptId ?>" style="margin: 0; font-size: 1.1rem;">
                Appointment #<?= $apptId ?>
              </h3>
            </div>
            <div style="display: flex; align-items: center; gap: 0.5rem;">
              <span class="status <?= e($appt['badge_class']) ?>"><?= e($appt['display_status'] ?? $statusName) ?></span>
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
                  <strong><?= e($appt['customer_display_name']) ?></strong>
                  <?php if (!empty($appt['customer_id_display'])): ?>
                    <span class="caption muted">(#<?= (int)$appt['customer_id_display'] ?>)</span>
                  <?php else: ?>
                    <span class="meta-label">Guest</span>
                  <?php endif; ?>
                  <?php if (!empty($appt['customer_phone'])): ?>
                    <div class="caption muted">📞 <?= e($appt['customer_phone']) ?></div>
                  <?php endif; ?>
                </dd>
              </div>
              <div>
                <dt>Patient (Pet)</dt>
                <dd>🐾 <?= e($appt['pets_summary']) ?></dd>
              </div>
              <?php if (!empty($appt['chief_complaint'])): ?>
                <div>
                  <dt>Reason for Visit / Chief Complaint</dt>
                  <dd style="white-space: pre-line;"><?= e($appt['chief_complaint']) ?></dd>
                </div>
              <?php endif; ?>
              <div>
                <dt>Medical Services</dt>
                <dd><?= e($appt['services_summary']) ?></dd>
              </div>
              <div>
                <dt>Attending Clinician</dt>
                <dd><strong>🩺 <?= e($appt['assigned_employee_display'] ?: 'Unassigned') ?></strong></dd>
              </div>
              <?php if (!empty($appt['display_notes'])): ?>
                <div>
                  <dt>Notes</dt>
                  <dd style="white-space: pre-line; font-size: 0.82rem;"><?= e($appt['display_notes']) ?></dd>
                </div>
              <?php endif; ?>
            </dl>

            <!-- Role-Appropriate Receptionist / BM Scoped Actions -->
            <div class="grooming-bubble-actions">
              <?php if ($statusName === 'Confirmed' && empty($appt['is_walk_in'])): ?>
                <?php
                  $checkInAction = $isBmViewer
                    ? '/manager/appointments/' . $apptId . '/status'
                    : '/vetclinic/receptionist/appointments/' . $apptId . '/check-in';
                  $noShowAction = $isBmViewer
                    ? '/manager/appointments/' . $apptId . '/status'
                    : '/vetclinic/receptionist/appointments/' . $apptId . '/no-show';
                ?>
                <div style="display: flex; justify-content: space-between; align-items: center; gap: 0.5rem; flex-wrap: wrap;">
                  <div style="display: flex; align-items: center; gap: 0.5rem; flex-wrap: wrap;">
                    <form method="post" action="<?= e($checkInAction) ?>" style="margin: 0; display: inline;">
                      <?= \App\Core\CSRF::field() ?>
                      <?php if ($isBmViewer): ?>
                        <input type="hidden" name="status" value="Checked-In">
                        <input type="hidden" name="return_start" value="<?= e($appt['preferred_date'] ?? '') ?>">
                      <?php endif; ?>
                      <button type="submit" class="btn primary btn-sm">Check In</button>
                    </form>
                    <button type="button"
                            class="btn ghost btn-sm"
                            style="color: #dc2626;"
                            onclick="openNoShowModal(<?= $apptId ?>, <?= e(json_encode((string)($appt['customer_display_name'] ?? 'Customer'))) ?>, <?= e(json_encode($noShowAction)) ?>, <?= $isBmViewer ? 'true' : 'false' ?>, <?= e(json_encode((string)($appt['preferred_date'] ?? ''))) ?>)">
                      Mark No-Show
                    </button>
                  </div>
                  <?php if (!$isBmViewer): ?>
                    <a href="/vetclinic/receptionist/billing" class="btn ghost btn-sm">💳 Billing</a>
                  <?php endif; ?>
                </div>
              <?php elseif ($statusName === 'Checked-In'): ?>
                <div style="display: flex; justify-content: space-between; align-items: center; gap: 0.5rem; flex-wrap: wrap;">
                  <span class="caption" style="color: #0369a1; font-weight: 600;">Patient checked in — ready for consultation</span>
                  <?php if (!$isBmViewer): ?>
                    <a href="/vetclinic/receptionist/billing" class="btn primary btn-sm">💳 View in Billing</a>
                  <?php endif; ?>
                </div>
              <?php elseif (in_array($statusName, ['Confirmed', 'In Progress', 'Completed'], true)): ?>
                <div style="display: flex; justify-content: space-between; align-items: center; gap: 0.5rem; flex-wrap: wrap;">
                  <span class="caption muted"><?= $statusName === 'Completed' ? 'Consultation completed' : 'Active clinic consultation' ?></span>
                  <?php if (!$isBmViewer): ?>
                    <a href="/vetclinic/receptionist/billing" class="btn primary btn-sm">💳 View in Billing</a>
                  <?php endif; ?>
                </div>
              <?php elseif (in_array($statusName, ['Pending', 'Awaiting Customer Response'], true)): ?>
                <div style="display: flex; justify-content: space-between; align-items: center; gap: 0.5rem; flex-wrap: wrap;">
                  <span class="caption" style="color: var(--warn, #b45309);">Pending customer booking request</span>
                  <a href="<?= e($buildApptUrl(['tab' => 'requests'])) ?>" class="btn ghost btn-sm">Review in Requests</a>
                </div>
              <?php else: ?>
                <div class="grooming-bubble-notice">
                  This appointment is in <strong><?= e($statusName) ?></strong> status and is archived as a permanent clinical record.
                </div>
              <?php endif; ?>
            </div>
          </div>
        </aside>
      <?php endforeach; ?>
    </div>
  </div>
<?php endif; ?>

<!-- ========================================================================= -->
<!-- MODAL: MARK NO-SHOW CONFIRMATION                                          -->
<!-- ========================================================================= -->
<dialog class="modal" id="vet-noshow-modal" aria-labelledby="vet-noshow-modal-title">
  <div class="modal-head">
    <div>
      <h3 id="vet-noshow-modal-title" style="margin: 0; font-size: 1.15rem;">Mark Appointment as No-Show</h3>
    </div>
    <button type="button" class="btn ghost btn-sm" onclick="closeNoShowModal()">&times;</button>
  </div>
  <form method="post" id="vet-noshow-form" action="">
    <?= \App\Core\CSRF::field() ?>
    <input type="hidden" name="status" id="vet-noshow-status-input" value="No-Show" disabled>
    <input type="hidden" name="return_start" id="vet-noshow-return-start" value="" disabled>
    <div class="modal-body" style="display: flex; flex-direction: column; gap: 0.85rem;">
      <p id="vet-noshow-summary" style="margin: 0; font-size: 0.92rem; color: var(--color-text, #111827);"></p>
      <p class="caption muted" style="margin: 0;">This is a terminal status. The appointment will be removed from the active upcoming queue and cannot be checked in or started as a consultation.</p>
      <div>
        <label for="vet-noshow-reason" style="display: block; font-size: 0.84rem; font-weight: 600; margin-bottom: 0.3rem;">Note / Reason (optional)</label>
        <textarea id="vet-noshow-reason" name="no_show_reason" rows="3" maxlength="255" placeholder="e.g., Patient did not arrive within grace period; unreachable by phone." style="width: 100%;"></textarea>
      </div>
    </div>
    <div class="modal-foot" style="display: flex; justify-content: flex-end; gap: 0.5rem;">
      <button type="button" class="btn ghost btn-sm" onclick="closeNoShowModal()">Cancel</button>
      <button type="submit" class="btn danger btn-sm">Confirm No-Show</button>
    </div>
  </form>
</dialog>
<script>
function openNoShowModal(apptId, customerName, actionUrl, isBm, returnStart) {
  var dlg = document.getElementById('vet-noshow-modal');
  var form = document.getElementById('vet-noshow-form');
  var summary = document.getElementById('vet-noshow-summary');
  var statusInput = document.getElementById('vet-noshow-status-input');
  var retInput = document.getElementById('vet-noshow-return-start');
  var reasonInput = document.getElementById('vet-noshow-reason');
  if (!dlg || !form) return;
  form.action = actionUrl;
  summary.textContent = 'Mark Appointment #' + apptId + ' (' + customerName + ') as No-Show?';
  statusInput.disabled = !isBm;
  retInput.disabled = !isBm;
  retInput.value = returnStart || '';
  if (reasonInput) reasonInput.value = '';
  if (typeof dlg.showModal === 'function') {
    dlg.showModal();
  } else {
    dlg.setAttribute('open', 'open');
  }
}
function closeNoShowModal() {
  var dlg = document.getElementById('vet-noshow-modal');
  if (!dlg) return;
  if (typeof dlg.close === 'function') {
    dlg.close();
  } else {
    dlg.removeAttribute('open');
  }
}
</script>

<!-- ========================================================================= -->
<!-- MODAL: + WALK-IN APPOINTMENT (3-STEP WIZARD)                              -->
<!-- ========================================================================= -->
<dialog class="modal modal-wide" id="walkin-modal" aria-labelledby="walkin-modal-title">
  <div class="modal-head">
    <div>
      <h3 id="walkin-modal-title" style="margin: 0; font-size: 1.25rem;">+ Walk-in Medical Appointment</h3>
    </div>
    <button type="button" class="btn ghost btn-sm" onclick="closeWalkinModal()">&times;</button>
  </div>

  <div class="modal-body" style="padding: 1.25rem;">
    <!-- Step Indicator (3 Steps) -->
    <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 1.5rem; position: relative;">
      <div class="step-indicator" id="step-ind-1" style="flex: 1; text-align: center; font-weight: 600; font-size: 0.85rem; color: var(--brand, #0e8a75); border-bottom: 3px solid var(--brand, #0e8a75); padding-bottom: 0.4rem;">
        1. Owner Info
      </div>
      <div class="step-indicator" id="step-ind-2" style="flex: 1; text-align: center; font-weight: 600; font-size: 0.85rem; color: var(--color-muted, #9ca3af); border-bottom: 3px solid #e5e7eb; padding-bottom: 0.4rem;">
        2. Pet Info
      </div>
      <div class="step-indicator" id="step-ind-3" style="flex: 1; text-align: center; font-weight: 600; font-size: 0.85rem; color: var(--color-muted, #9ca3af); border-bottom: 3px solid #e5e7eb; padding-bottom: 0.4rem;">
        3. Reason &amp; Confirm
      </div>
    </div>

    <form method="post" action="/vetclinic/receptionist/appointments/walk-in" id="walkin-form">
      <?= \App\Core\CSRF::field() ?>

      <!-- STEP 1: CUSTOMER / OWNER INFORMATION -->
      <div class="wizard-step" id="step-content-1">
        <h4 style="margin: 0 0 1rem 0; font-size: 1rem; color: var(--color-text, #111827);">Step 1: Customer / Owner Information</h4>

        <div style="margin-bottom: 1.25rem;">
          <span class="caption" style="display: block; margin-bottom: 0.5rem; font-weight: 600;">Customer Type:</span>
          <div style="display: flex; gap: 1.5rem;">
            <label style="display: flex; align-items: center; gap: 0.4rem; cursor: pointer;">
              <input type="radio" name="customer_type" value="guest" checked onchange="handleCustomerTypeChange('guest')">
              <span>Guest / Walk-in Customer</span>
            </label>
            <label style="display: flex; align-items: center; gap: 0.4rem; cursor: pointer;">
              <input type="radio" name="customer_type" value="registered" onchange="handleCustomerTypeChange('registered')">
              <span>Registered Customer</span>
            </label>
          </div>
        </div>

        <!-- Guest Fields -->
        <div id="guest-owner-section">
          <div class="field" style="margin-bottom: 1rem;">
            <label for="guest-name" class="caption" style="display: block; margin-bottom: 0.25rem; font-weight: 600;">Owner Full Name <span style="color: #dc2626;">*</span></label>
            <input id="guest-name" type="text" name="guest_name" placeholder="e.g. Maria Clara" style="width: 100%;">
          </div>
          <div class="field" style="margin-bottom: 1rem;">
            <label for="guest-phone" class="caption" style="display: block; margin-bottom: 0.25rem; font-weight: 600;">Contact Phone Number</label>
            <input id="guest-phone" type="tel" name="guest_phone" placeholder="e.g. 0917-123-4567" style="width: 100%;">
          </div>
          <p class="caption muted">Guest information is temporary visit info only. No permanent customer account will be created.</p>
        </div>

        <!-- Registered Customer Lookup -->
        <div id="registered-owner-section" style="display: none;">
          <div class="field" style="margin-bottom: 1rem; position: relative;">
            <label for="registered-search" class="caption" style="display: block; margin-bottom: 0.25rem; font-weight: 600;">Search Registered Customer <span style="color: #dc2626;">*</span></label>
            <input id="registered-search" type="text" placeholder="Type customer name or phone to search..." autocomplete="off" style="width: 100%;" oninput="debounceCustomerSearch(this.value)">
            <div id="customer-suggestions" class="dropdown-menu" style="display: none; position: absolute; top: 100%; left: 0; right: 0; background: #fff; border: 1px solid var(--color-border, #e5e7eb); border-radius: 6px; box-shadow: 0 4px 6px -1px rgba(0,0,0,0.1); max-height: 200px; overflow-y: auto; z-index: 50;"></div>
          </div>
          <div class="field" style="margin-bottom: 1rem;">
            <label for="selected-customer-id" class="caption" style="display: block; margin-bottom: 0.25rem; font-weight: 600;">Customer ID (Read-only)</label>
            <input id="selected-customer-id" type="text" name="customer_id" readonly style="width: 100%; background: var(--color-bg-subtle, #f3f4f6); cursor: not-allowed;" placeholder="Selected after clicking a suggestion">
          </div>
          <div id="selected-customer-display" class="status ok" style="margin-bottom: 1rem;"></div>
        </div>

        <div style="display: flex; justify-content: flex-end; margin-top: 1.5rem;">
          <button type="button" class="btn primary btn-sm" onclick="goToStep(2)">
            Next: Pet Information &rarr;
          </button>
        </div>
      </div>

      <!-- STEP 2: PET INFORMATION -->
      <div class="wizard-step" id="step-content-2" style="display: none;">
        <h4 style="margin: 0 0 1rem 0; font-size: 1rem; color: var(--color-text, #111827);">Step 2: Pet Information</h4>

        <div id="pets-container">
          <!-- Dynamically populated or rendered pet fields -->
        </div>

        <div style="margin-top: 1rem;">
          <button type="button" class="btn secondary btn-sm" id="add-another-pet-btn" onclick="addPetEntry()">
            + Add Another Pet
          </button>
        </div>

        <div style="display: flex; justify-content: space-between; margin-top: 1.5rem; padding-top: 1rem; border-top: 1px solid var(--color-border, #e5e7eb);">
          <button type="button" class="btn ghost btn-sm" onclick="goToStep(1)">
            &larr; Back to Owner Info
          </button>
          <button type="button" class="btn primary btn-sm" onclick="goToStep(3)">
            Next: Reason &amp; Confirm &rarr;
          </button>
        </div>
      </div>

      <!-- STEP 3: REASON FOR VISIT / CHIEF COMPLAINT & CONFIRM -->
      <div class="wizard-step" id="step-content-3" style="display: none;">
        <h4 style="margin: 0 0 1rem 0; font-size: 1rem; color: var(--color-text, #111827);">Step 3: Reason for Visit / Chief Complaint &amp; Confirm</h4>

        <div id="reason-per-pet-container">
          <!-- Dynamically populated chief complaint input for each pet from Step 2 -->
        </div>

        <!-- Summary Review Box -->
        <div style="background: var(--color-bg-subtle, #f9fafb); padding: 1rem; border-radius: 8px; border: 1px solid var(--color-border, #e5e7eb); margin-bottom: 1rem;">
          <span class="caption muted" style="font-weight: 600; text-transform: uppercase;">Appointment Summary</span>
          <div style="margin-top: 0.5rem; font-size: 0.875rem;" id="walkin-summary-content">
            <!-- Populated via JS -->
          </div>
        </div>

        <div style="display: flex; justify-content: space-between; margin-top: 1.5rem; padding-top: 1rem; border-top: 1px solid var(--color-border, #e5e7eb);">
          <button type="button" class="btn ghost btn-sm" onclick="goToStep(2)">
            &larr; Back to Pet Info
          </button>
          <button type="submit" class="btn primary btn-sm" id="submit-walkin-btn">
            ✓ Confirm Walk-in
          </button>
        </div>
      </div>
    </form>
  </div>
</dialog>

<!-- ========================================================================= -->
<!-- MODAL: CONFIRM APPOINTMENT ACCEPTANCE                                     -->
<!-- ========================================================================= -->
<dialog class="modal" id="accept-confirm-modal" aria-labelledby="accept-confirm-modal-title">
  <div class="modal-head">
    <h3 id="accept-confirm-modal-title" style="margin: 0; font-size: 1.15rem;">Confirm Appointment</h3>
    <button type="button" class="btn ghost btn-sm" onclick="closeAcceptConfirmModal()" aria-label="Close modal">&times;</button>
  </div>
  <div class="modal-body" style="padding: 1.25rem;">
    <p id="accept-confirm-message" style="margin: 0 0 1.25rem 0; line-height: 1.5; color: var(--ink, #111827);"></p>
    <form method="post" id="accept-confirm-form" action="">
      <?= \App\Core\CSRF::field() ?>
      <div style="display: flex; justify-content: flex-end; gap: 0.5rem;">
        <button type="button" class="btn ghost btn-sm" onclick="closeAcceptConfirmModal()">Cancel</button>
        <button type="submit" class="btn primary btn-sm">✓ Confirm Appointment</button>
      </div>
    </form>
  </div>
</dialog>

<!-- ========================================================================= -->
<!-- MODAL: PROPOSE ALTERNATIVE TIME                                           -->
<!-- ========================================================================= -->
<dialog class="modal" id="propose-modal" aria-labelledby="propose-modal-title">
  <div class="modal-head">
    <h3 id="propose-modal-title" style="margin: 0; font-size: 1.15rem;">Propose Alternative Schedule</h3>
    <button type="button" class="btn ghost btn-sm" onclick="closeProposeModal()">&times;</button>
  </div>
  <div class="modal-body" style="padding: 1.25rem;">
    <form method="post" id="propose-form" action="">
      <?= \App\Core\CSRF::field() ?>
      <div class="field" style="margin-bottom: 1rem;">
        <label for="proposed-date" class="caption" style="display: block; margin-bottom: 0.25rem; font-weight: 600;">Proposed Date</label>
        <input id="proposed-date" type="date" name="proposed_date" min="<?= date('Y-m-d') ?>" required style="width: 100%;">
      </div>
      <div class="field" style="margin-bottom: 1rem;">
        <label for="proposed-time" class="caption" style="display: block; margin-bottom: 0.25rem; font-weight: 600;">Proposed Start Time</label>
        <input id="proposed-time" type="time" name="proposed_time" required style="width: 100%;">
      </div>
      <div class="field" style="margin-bottom: 1rem;">
        <label for="proposal-note" class="caption" style="display: block; margin-bottom: 0.25rem; font-weight: 600;">Note to Customer</label>
        <textarea id="proposal-note" name="proposal_note" rows="2" placeholder="e.g. Lead Vet is performing surgery in the morning. Proposed 2:00 PM slot is open..." style="width: 100%;"></textarea>
      </div>
      <div style="display: flex; justify-content: flex-end; gap: 0.5rem; margin-top: 1rem;">
        <button type="button" class="btn ghost btn-sm" onclick="closeProposeModal()">Cancel</button>
        <button type="submit" class="btn primary btn-sm">Send Proposal</button>
      </div>
    </form>
  </div>
</dialog>

<script>
var currentCustomerType = 'guest';
var registeredPetsList = [];
var catalogServices = <?= json_encode($medicalServices, JSON_UNESCAPED_SLASHES) ?>;
var currentStep = 1;
var petCount = 0;

function openWalkinModal() {
  var dlg = document.getElementById('walkin-modal');
  if (dlg) {
    document.body.classList.add('has-modal-open');
    if (typeof dlg.showModal === 'function') {
      dlg.showModal();
    } else {
      dlg.setAttribute('open', '');
    }
    if (petCount === 0) {
      addPetEntry();
    }
    goToStep(1);
  }
}

function closeWalkinModal() {
  var dlg = document.getElementById('walkin-modal');
  if (dlg) {
    if (typeof dlg.close === 'function') {
      dlg.close();
    } else {
      dlg.removeAttribute('open');
    }
    document.body.classList.remove('has-modal-open');
  }
}

function openAcceptConfirmModal(apptId, displayDate, displayTime) {
  var form = document.getElementById('accept-confirm-form');
  var msgEl = document.getElementById('accept-confirm-message');
  if (form) {
    form.action = '/vetclinic/receptionist/appointments/requests/' + apptId + '/accept';
  }
  if (msgEl) {
    msgEl.textContent = 'Accept and confirm appointment #' + apptId + ' for ' + displayDate + ' at ' + displayTime + '?';
  }
  var dlg = document.getElementById('accept-confirm-modal');
  if (dlg) {
    document.body.classList.add('has-modal-open');
    if (typeof dlg.showModal === 'function') {
      dlg.showModal();
    } else {
      dlg.setAttribute('open', '');
    }
  }
}

function closeAcceptConfirmModal() {
  var dlg = document.getElementById('accept-confirm-modal');
  if (dlg) {
    if (typeof dlg.close === 'function') {
      dlg.close();
    } else {
      dlg.removeAttribute('open');
    }
    document.body.classList.remove('has-modal-open');
  }
}

(function () {
  var dlg = document.getElementById('accept-confirm-modal');
  if (!dlg) return;
  dlg.addEventListener('cancel', function () {
    document.body.classList.remove('has-modal-open');
  });
  dlg.addEventListener('click', function (ev) {
    if (ev.target === dlg) {
      closeAcceptConfirmModal();
    }
  });
})();

function openProposeModal(apptId, curDate, curTime) {
  var form = document.getElementById('propose-form');
  form.action = '/vetclinic/receptionist/appointments/requests/' + apptId + '/propose';
  document.getElementById('proposed-date').value = curDate;
  document.getElementById('proposed-time').value = curTime;

  var dlg = document.getElementById('propose-modal');
  if (dlg) {
    document.body.classList.add('has-modal-open');
    if (typeof dlg.showModal === 'function') {
      dlg.showModal();
    } else {
      dlg.setAttribute('open', '');
    }
  }
}

function closeProposeModal() {
  var dlg = document.getElementById('propose-modal');
  if (dlg) {
    if (typeof dlg.close === 'function') {
      dlg.close();
    } else {
      dlg.removeAttribute('open');
    }
    document.body.classList.remove('has-modal-open');
  }
}

function handleCustomerTypeChange(type) {
  currentCustomerType = type;
  var guestSec = document.getElementById('guest-owner-section');
  var regSec = document.getElementById('registered-owner-section');

  if (type === 'registered') {
    guestSec.style.display = 'none';
    regSec.style.display = 'block';
    document.getElementById('guest-name').value = '';
    document.getElementById('guest-phone').value = '';
  } else {
    guestSec.style.display = 'block';
    regSec.style.display = 'none';
    document.getElementById('registered-search').value = '';
    document.getElementById('selected-customer-id').value = '';
    document.getElementById('selected-customer-display').style.display = 'none';
    registeredPetsList = [];
  }
  rebuildPetEntries();
}

var searchDebounceTimer = null;
function debounceCustomerSearch(val) {
  clearTimeout(searchDebounceTimer);
  var term = val.trim();
  var box = document.getElementById('customer-suggestions');
  if (term.length < 2) {
    box.style.display = 'none';
    box.innerHTML = '';
    return;
  }
  searchDebounceTimer = setTimeout(function() {
    fetch('/vetclinic/receptionist/customers/search?q=' + encodeURIComponent(term))
      .then(function(res) { return res.json(); })
      .then(function(data) {
        if (!data.ok || !data.customers || data.customers.length === 0) {
          box.innerHTML = '<div style="padding: 0.5rem 0.75rem; color: #9ca3af; font-size: 0.85rem;">No matching registered customers found.</div>';
          box.style.display = 'block';
          return;
        }
        var html = '';
        data.customers.forEach(function(c) {
          html += '<div style="padding: 0.5rem 0.75rem; cursor: pointer; border-bottom: 1px solid #f3f4f6; font-size: 0.85rem;" onmouseover="this.style.background=\'#f9fafb\'" onmouseout="this.style.background=\'#fff\'" onclick="selectRegisteredCustomer(' + c.id + ', \'' + escapeHtml(c.name) + '\', \'' + escapeHtml(c.label) + '\')">' +
            '<strong>' + escapeHtml(c.label) + '</strong>' +
            (c.phone ? ' <span class="caption muted">(' + escapeHtml(c.phone) + ')</span>' : '') +
            '</div>';
        });
        box.innerHTML = html;
        box.style.display = 'block';
      });
  }, 250);
}

function selectRegisteredCustomer(id, name, label) {
  document.getElementById('selected-customer-id').value = id;
  document.getElementById('registered-search').value = label;
  document.getElementById('customer-suggestions').style.display = 'none';

  var badge = document.getElementById('selected-customer-display');
  badge.textContent = 'Selected: ' + label;
  badge.style.display = 'inline-block';

  // Load customer's registered pets
  fetch('/vetclinic/receptionist/customers/' + id + '/pets')
    .then(function(res) { return res.json(); })
    .then(function(data) {
      if (data.ok && data.pets) {
        registeredPetsList = data.pets;
      } else {
        registeredPetsList = [];
      }
      rebuildPetEntries();
    });
}

function buildManualPetFieldsHtml(pIdx, disabled) {
  var disAttr = disabled ? ' disabled' : '';
  return '<div class="grid grid-3" style="gap: 0.75rem; margin-bottom: 0.5rem;">' +
    '<div class="field">' +
    '<label class="caption" style="display: block; margin-bottom: 0.25rem; font-weight: 600;">Pet Name <span style="color: #dc2626;">*</span></label>' +
    '<input type="text" name="pets[' + pIdx + '][name]" placeholder="e.g. Bruno" style="width: 100%;"' + disAttr + '>' +
    '</div>' +
    '<div class="field">' +
    '<label class="caption" style="display: block; margin-bottom: 0.25rem; font-weight: 600;">Species <span style="color: #dc2626;">*</span></label>' +
    '<select name="pets[' + pIdx + '][species]" style="width: 100%;"' + disAttr + '>' +
    '<option value="Dog">Dog</option>' +
    '<option value="Cat">Cat</option>' +
    '<option value="Bird">Bird</option>' +
    '<option value="Other">Other</option>' +
    '</select>' +
    '</div>' +
    '<div class="field">' +
    '<label class="caption" style="display: block; margin-bottom: 0.25rem; font-weight: 600;">Breed / Mix</label>' +
    '<input type="text" name="pets[' + pIdx + '][breed]" placeholder="e.g. Golden Retriever" style="width: 100%;"' + disAttr + '>' +
    '</div>' +
    '</div>';
}

function addPetEntry() {
  petCount++;
  var container = document.getElementById('pets-container');
  var div = document.createElement('div');
  div.id = 'pet-card-' + petCount;
  div.setAttribute('data-pet-idx', String(petCount));
  div.className = 'card';
  div.style.cssText = 'padding: 1rem; border: 1px solid var(--color-border, #e5e7eb); background: var(--color-bg-subtle, #f9fafb); margin-bottom: 1rem; border-radius: 6px;';

  var pIdx = petCount;
  var html = '<div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 0.75rem;">' +
    '<strong style="font-size: 0.95rem; color: var(--color-text, #111827);">Patient / Pet #' + pIdx + '</strong>' +
    (pIdx > 1 ? '<button type="button" class="btn ghost btn-sm" style="color: #dc2626; padding: 0 0.4rem;" onclick="removePetEntry(' + pIdx + ')">&times; Remove</button>' : '') +
    '</div>';

  if (currentCustomerType === 'registered') {
    if (registeredPetsList.length === 0) {
      html += '<p class="caption muted" style="margin: 0 0 0.75rem 0;">This registered customer has no pets on file yet. Enter the pet&rsquo;s details below to register it under their profile.</p>' +
        '<input type="hidden" name="pets[' + pIdx + '][pet_id]" value="">' +
        buildManualPetFieldsHtml(pIdx, false);
    } else {
      html += '<div class="field" style="margin-bottom: 0.75rem;">' +
        '<label class="caption" style="display: block; margin-bottom: 0.25rem; font-weight: 600;">Choose Registered Pet or Enter New Pet <span style="color: #dc2626;">*</span></label>' +
        '<select name="pets[' + pIdx + '][pet_id]" class="registered-pet-select" style="width: 100%;" onchange="handlePetSelectChange(' + pIdx + ', this.value)">' +
        '<option value="">-- Select a registered pet --</option>';
      var blockedPets = [];
      registeredPetsList.forEach(function(pt) {
        var dName = pt.pet_name + ' (' + (pt.breed || pt.species) + ')';
        if (pt.has_open_visit) {
          blockedPets.push(pt.pet_name + ' (' + (pt.open_visit_status || 'In Progress') + ')');
          html += '<option value="' + pt.pet_id + '" disabled>' + escapeHtml(dName + ' — Unavailable: Open Visit (' + (pt.open_visit_status || 'In Progress') + ')') + '</option>';
        } else {
          html += '<option value="' + pt.pet_id + '">' + escapeHtml(dName) + '</option>';
        }
      });
      html += '<option value="__new__">+ Unregistered / New Pet (enter details below)</option>';
      html += '</select>';
      if (blockedPets.length > 0) {
        html += '<p class="caption" style="margin:0.45rem 0 0;padding:0.45rem 0.65rem;border-radius:6px;background:#fffbeb;border:1px solid #fde68a;color:#92400e;">' +
          '<strong>Unavailable due to open clinical visit:</strong> ' + escapeHtml(blockedPets.join(', ')) +
          '. Close or finalize the active visit before registering a new veterinary walk-in.' +
          '</p>';
      }
      html += '</div>';
      html += '<div id="unregistered-pet-fields-' + pIdx + '" style="display: none; padding-top: 0.5rem; border-top: 1px dashed var(--color-border, #e5e7eb);">' +
        '<p class="caption muted" style="margin: 0 0 0.6rem 0;">This unregistered pet will be saved under the customer&rsquo;s profile upon booking.</p>' +
        buildManualPetFieldsHtml(pIdx, true) +
        '</div>';
    }
  } else {
    html += buildManualPetFieldsHtml(pIdx, false);
  }

  div.innerHTML = html;
  container.appendChild(div);
}

function removePetEntry(pIdx) {
  var card = document.getElementById('pet-card-' + pIdx);
  if (card) {
    card.remove();
  }
}

function rebuildPetEntries() {
  var container = document.getElementById('pets-container');
  container.innerHTML = '';
  petCount = 0;
  addPetEntry();
}

function handlePetSelectChange(pIdx, petId) {
  var box = document.getElementById('unregistered-pet-fields-' + pIdx);
  if (!box) return;
  var isNew = (petId === '__new__');
  box.style.display = isNew ? 'block' : 'none';
  box.querySelectorAll('input, select').forEach(function(el) {
    el.disabled = !isNew;
  });
}

function goToStep(step) {
  // Validate Step 1
  if (currentStep === 1 && step > 1) {
    if (currentCustomerType === 'guest') {
      var gName = document.getElementById('guest-name').value.trim();
      if (!gName) {
        alert('Please enter guest owner name.');
        return;
      }
    } else {
      var rId = document.getElementById('selected-customer-id').value.trim();
      if (!rId) {
        alert('Please search and select a registered customer.');
        return;
      }
    }
  }

  // Validate Step 2
  if (currentStep === 2 && step > 2) {
    var petCards = document.querySelectorAll('#pets-container > div[data-pet-idx]');
    if (petCards.length === 0) {
      alert('Please add at least one pet.');
      return;
    }
    for (var c = 0; c < petCards.length; c++) {
      var card = petCards[c];
      if (currentCustomerType === 'guest') {
        var gPetName = card.querySelector('input[name*="[name]"]');
        if (!gPetName || !gPetName.value.trim()) {
          alert('Please provide a pet name for Pet #' + (c + 1) + '.');
          return;
        }
      } else {
        var sel = card.querySelector('select.registered-pet-select');
        if (sel) {
          if (!sel.value) {
            alert('Please select a registered pet or choose "+ Unregistered / New Pet" for Pet #' + (c + 1) + '.');
            return;
          }
          if (sel.value === '__new__') {
            var newNameInp = card.querySelector('input[name*="[name]"]');
            if (!newNameInp || !newNameInp.value.trim()) {
              alert('Please provide a name for the unregistered pet (Pet #' + (c + 1) + ').');
              return;
            }
          }
        } else {
          // Registered customer has no pets on file -> manual fields are active
          var regNewName = card.querySelector('input[name*="[name]"]');
          if (!regNewName || !regNewName.value.trim()) {
            alert('Please provide a pet name for Pet #' + (c + 1) + '.');
            return;
          }
        }
      }
    }
    buildReasonStep();
    buildSummaryStep();
  }

  // Show target step (3 steps total)
  for (var i = 1; i <= 3; i++) {
    var content = document.getElementById('step-content-' + i);
    var ind = document.getElementById('step-ind-' + i);
    if (content) {
      content.style.display = (i === step) ? 'block' : 'none';
    }
    if (ind) {
      if (i === step) {
        ind.style.color = 'var(--brand, #0e8a75)';
        ind.style.borderBottomColor = 'var(--brand, #0e8a75)';
      } else if (i < step) {
        ind.style.color = 'var(--color-text, #111827)';
        ind.style.borderBottomColor = '#10b981';
      } else {
        ind.style.color = 'var(--color-muted, #9ca3af)';
        ind.style.borderBottomColor = '#e5e7eb';
      }
    }
  }
  currentStep = step;
}

function getPetLabelFromCard(card, fallbackNum) {
  var sel = card.querySelector('select.registered-pet-select');
  if (currentCustomerType === 'registered' && sel && sel.value && sel.value !== '__new__' && sel.selectedIndex > 0) {
    return sel.options[sel.selectedIndex].text;
  }
  var nInp = card.querySelector('input[name*="[name]"]');
  if (nInp && nInp.value.trim()) {
    return nInp.value.trim();
  }
  return 'Pet #' + fallbackNum;
}

function buildReasonStep() {
  var container = document.getElementById('reason-per-pet-container');
  // Preserve already-entered complaints when stepping back and forward
  var prevValues = {};
  container.querySelectorAll('textarea[data-pet-idx]').forEach(function(ta) {
    prevValues[ta.getAttribute('data-pet-idx')] = ta.value;
  });
  container.innerHTML = '';

  var petCards = document.querySelectorAll('#pets-container > div[data-pet-idx]');
  petCards.forEach(function(card, idx) {
    var pIdx = card.getAttribute('data-pet-idx') || String(idx + 1);
    var petLabel = getPetLabelFromCard(card, idx + 1);
    var prevVal = prevValues[pIdx] || '';

    var div = document.createElement('div');
    div.style.cssText = 'background: var(--color-bg-subtle, #f9fafb); padding: 1rem; border-radius: 6px; border: 1px solid var(--color-border, #e5e7eb); margin-bottom: 1rem;';

    var header = document.createElement('label');
    header.className = 'caption';
    header.setAttribute('for', 'pet-complaint-' + pIdx);
    header.style.cssText = 'display: block; font-weight: 700; font-size: 0.92rem; color: var(--color-text, #111827); margin-bottom: 0.5rem;';
    header.innerHTML = '🐾 Reason for Visit / Chief Complaint for ' + escapeHtml(petLabel) + ' <span style="color: #dc2626;">*</span>';

    var ta = document.createElement('textarea');
    ta.id = 'pet-complaint-' + pIdx;
    ta.name = 'pets[' + pIdx + '][chief_complaint]';
    ta.setAttribute('data-pet-idx', pIdx);
    ta.rows = 3;
    ta.maxLength = 500;
    ta.required = true;
    ta.style.width = '100%';
    ta.placeholder = 'e.g. Lethargy and loss of appetite for 2 days, routine wellness check, limping on left hind leg...';
    ta.value = prevVal;
    ta.addEventListener('input', buildSummaryStep);

    div.appendChild(header);
    div.appendChild(ta);
    container.appendChild(div);
  });
}

function buildSummaryStep() {
  var box = document.getElementById('walkin-summary-content');
  if (!box) return;
  var custName = (currentCustomerType === 'guest')
    ? document.getElementById('guest-name').value.trim() + ' (Guest Walk-in)'
    : document.getElementById('registered-search').value.trim();

  var petCards = document.querySelectorAll('#pets-container > div[data-pet-idx]');
  var petSummaryRows = '';
  petCards.forEach(function(card, idx) {
    var pIdx = card.getAttribute('data-pet-idx') || String(idx + 1);
    var petLabel = getPetLabelFromCard(card, idx + 1);
    var ta = document.getElementById('pet-complaint-' + pIdx);
    var complaint = ta ? ta.value.trim() : '';
    petSummaryRows += '<div style="margin-bottom: 0.45rem; padding-top: 0.35rem; border-top: 1px dashed #e5e7eb;">' +
      '<div><strong>🐾 ' + escapeHtml(petLabel) + '</strong></div>' +
      '<div class="caption muted" style="margin-top: 0.15rem;">Chief Complaint: <span style="color: var(--color-text, #111827);">' + escapeHtml(complaint || 'Enter above') + '</span></div>' +
      '</div>';
  });

  var arrivalTimeStr = '';
  try {
    arrivalTimeStr = new Intl.DateTimeFormat('en-US', {
      timeZone: 'Asia/Manila',
      month: 'short',
      day: 'numeric',
      year: 'numeric',
      hour: 'numeric',
      minute: '2-digit',
      hour12: true
    }).format(new Date());
  } catch (e) {
    arrivalTimeStr = new Date().toLocaleString();
  }

  box.innerHTML = '<div style="display: flex; justify-content: space-between; margin-bottom: 0.35rem;"><span>Customer:</span> <strong>' + escapeHtml(custName) + '</strong></div>' +
    '<div style="display: flex; justify-content: space-between; margin-bottom: 0.35rem;"><span>Arrival Time:</span> <strong>' + escapeHtml(arrivalTimeStr) + '</strong></div>' +
    petSummaryRows;
}

(function bindWalkinSubmitValidation() {
  var wf = document.getElementById('walkin-form');
  if (!wf) return;
  wf.addEventListener('submit', function(ev) {
    var reasonFields = document.querySelectorAll('#reason-per-pet-container textarea[name*="[chief_complaint]"]');
    if (reasonFields.length === 0) {
      ev.preventDefault();
      alert('Please enter the reason for visit / chief complaint.');
      return;
    }
    for (var r = 0; r < reasonFields.length; r++) {
      if (!reasonFields[r].value.trim()) {
        ev.preventDefault();
        alert('Please enter the reason for visit / chief complaint for each pet.');
        reasonFields[r].focus();
        return;
      }
    }
  });
})();

document.addEventListener('click', function(e) {
  if (!e.target.closest('#registered-search') && !e.target.closest('#customer-suggestions')) {
    var cs = document.getElementById('customer-suggestions');
    if (cs) cs.style.display = 'none';
  }
});

function escapeHtml(str) {
  if (!str) return '';
  return String(str).replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;');
}
</script>
