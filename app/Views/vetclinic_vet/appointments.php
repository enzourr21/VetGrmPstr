<?php
/** @var array $vet */
/** @var array $filters */
/** @var array $schedule */
/** @var array $walkInQueue */
use App\Core\CSRF;
use App\Services\VeterinarianClinicalService;

$viewMode = $schedule['view_mode'];
$appointments = $schedule['appointments'];
$weekDays = $schedule['week_days'];
$byDate = $schedule['by_date'];
$walkInList = $walkInQueue ?? [];
$openPetMap = $openConsultationPetIds ?? [];
$range = $filters['range'] ?: 'upcoming';
$statusFilter = $filters['status'] ?? '';
$q = $filters['q'] ?? '';
$isAssistant = !empty($vet['is_assistant']);
$myEmpId = (int)($vet['employee_id'] ?? 0);
?>
<section class="vet-shell" data-vet-workspace>
  <header class="vet-page-head" data-vet-stagger>
    <div class="vet-page-head-main">
      <h1>Appointments</h1>
    </div>
    <div class="vet-page-actions">
      <div class="vet-segmented" id="vet-appts-tabs" role="tablist" aria-label="Schedule display mode">
        <a href="/vetclinic/vet/appointments?view=list&amp;range=<?= urlencode($range) ?>&amp;status=<?= urlencode($statusFilter) ?>&amp;q=<?= urlencode($q) ?>"
           class="vet-seg-item <?= $viewMode === 'list' ? 'is-active' : '' ?>" role="tab" aria-selected="<?= $viewMode === 'list' ? 'true' : 'false' ?>">
          List
        </a>
        <a href="/vetclinic/vet/appointments?view=calendar&amp;start=<?= urlencode($schedule['week_start']) ?>&amp;status=<?= urlencode($statusFilter) ?>&amp;q=<?= urlencode($q) ?>"
           class="vet-seg-item <?= $viewMode === 'calendar' ? 'is-active' : '' ?>" role="tab" aria-selected="<?= $viewMode === 'calendar' ? 'true' : 'false' ?>">
          Week Calendar
        </a>
        <a href="/vetclinic/vet/appointments?view=walkins"
           class="vet-seg-item <?= $viewMode === 'walkins' ? 'is-active' : '' ?>" role="tab" aria-selected="<?= $viewMode === 'walkins' ? 'true' : 'false' ?>">
          Walk-in Queue
          <span class="vet-status <?= count($walkInList) > 0 ? 'vet-status-appt-pending' : '' ?>" style="margin-left: 0.35rem;"><?= count($walkInList) ?></span>
        </a>
      </div>
    </div>
  </header>

  <?php if ($isAssistant): ?>
    <section class="vet-panel" data-vet-stagger style="margin-bottom: 1rem;">
      <div style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:0.75rem;">
        <div>
          <h2 style="margin:0;font-size:1.05rem;">Open Active Chart</h2>
          <p class="vet-muted" style="margin:0.2rem 0 0 0;font-size:0.88rem;">Enter an Appointment ID to assist an assigned clinician in Sections 01 &amp; 04, or reopen an active walk-in intake.</p>
        </div>
        <form method="post" action="/vetclinic/vet/open-active-chart" style="display:flex;gap:0.5rem;align-items:center;flex-wrap:wrap;">
          <?= CSRF::field() ?>
          <input type="hidden" name="return_to" value="/vetclinic/vet/appointments?view=<?= e($viewMode) ?>">
          <input type="text" name="appointment_id" inputmode="numeric" pattern="[0-9# ]+" required placeholder="Appointment ID" aria-label="Appointment ID" style="width: 170px;">
          <button type="submit" class="vet-btn vet-btn-primary vet-btn-sm">Open Active Chart</button>
        </form>
      </div>
    </section>
  <?php endif; ?>

  <section class="vet-panel" id="vet-appts-panel" data-vet-stagger>
    <?php if ($viewMode === 'walkins'): ?>
      <div style="display: flex; justify-content: space-between; align-items: baseline; flex-wrap: wrap; gap: 0.75rem; margin-bottom: 1rem;">
        <div>
          <h2 style="margin: 0; font-size: 1.15rem;">Walk-in Queue (<?= count($walkInList) ?> waiting)</h2>
          <p class="vet-muted" style="margin: 0.2rem 0 0 0;">
            <?php if ($isAssistant): ?>
              Start initial intake (Sections 01 &amp; 04) on waiting walk-ins. Cases remain on this queue with an <strong>Intake Started · Needs Clinician</strong> badge until a Veterinarian or Vet Nurse claims clinical ownership.
            <?php else: ?>
              Unassigned Unit-2 walk-in arrivals ordered by arrival time (longest waiting first). Claiming a walk-in assigns you as Attending Clinician and preserves any existing intake notes.
            <?php endif; ?>
          </p>
        </div>
      </div>

      <?php if ($walkInList === []): ?>
        <div class="vet-empty">
          <p class="vet-empty-title">No walk-in patients currently waiting</p>
          <p class="vet-empty-body">When the reception desk registers a walk-in arrival, it will appear here for intake or clinical takeover.</p>
        </div>
      <?php else: ?>
        <div style="display: flex; flex-direction: column; gap: 0.85rem;">
          <?php foreach ($walkInList as $wi):
            $wiIntakeStarted = !empty($wi['intake_started']);
            $wiRecId = (int)($wi['medical_record_id'] ?? 0);
          ?>
            <article class="card" style="padding: 1.1rem 1.25rem; border: 1px solid var(--vet-border, #e5e7eb); border-radius: 10px;">
              <div style="display: flex; justify-content: space-between; align-items: flex-start; flex-wrap: wrap; gap: 0.75rem;">
                <div>
                  <div style="display: flex; align-items: center; gap: 0.5rem; flex-wrap: wrap;">
                    <strong style="font-size: 1.02rem;">Walk-in #<?= (int)$wi['appointment_id'] ?></strong>
                    <span class="vet-status <?= $wiIntakeStarted ? 'vet-status-appt-in-progress' : 'vet-status-appt-pending' ?>"><?= e($wi['queue_status_label']) ?></span>
                    <?php if (!empty($wi['is_guest'])): ?>
                      <span class="vet-status">Guest Walk-in</span>
                    <?php endif; ?>
                  </div>
                  <div class="vet-cell-sub" style="margin-top: 0.2rem;">
                    Arrived <?= e($wi['arrived_at_formatted']) ?> (<?= e($wi['timezone']) ?>) · <strong><?= e($wi['wait_label']) ?></strong>
                  </div>
                </div>
                <?php if ($isAssistant): ?>
                  <?php if ($wiIntakeStarted && $wiRecId > 0): ?>
                    <a href="/vet/clinical/consultations/<?= $wiRecId ?>" class="vet-btn vet-btn-secondary">Continue Intake</a>
                  <?php else: ?>
                    <form method="post" action="/vet/clinical/walk-ins/<?= (int)$wi['appointment_id'] ?>/start-intake">
                      <?= CSRF::field() ?>
                      <button type="submit" class="vet-btn vet-btn-primary">Start Intake</button>
                    </form>
                  <?php endif; ?>
                <?php else: ?>
                  <form method="post" action="/vet/clinical/walk-ins/<?= (int)$wi['appointment_id'] ?>/claim">
                    <?= CSRF::field() ?>
                    <button type="submit" class="vet-btn vet-btn-primary">Claim Attending Clinician</button>
                  </form>
                <?php endif; ?>
              </div>
              <div style="display: grid; grid-template-columns: repeat(auto-fit, minmax(200px, 1fr)); gap: 0.85rem; margin-top: 0.85rem; padding-top: 0.75rem; border-top: 1px solid var(--vet-border, #e5e7eb);">
                <div>
                  <div class="vet-cell-sub">Patient(s)</div>
                  <?php foreach ($wi['pets'] as $pt): ?>
                    <div class="vet-cell-primary">🐾 <?= e($pt['display']) ?></div>
                  <?php endforeach; ?>
                </div>
                <div>
                  <div class="vet-cell-sub">Owner</div>
                  <div class="vet-cell-primary"><?= e($wi['owner_name']) ?></div>
                  <?php if (!empty($wi['owner_phone'])): ?>
                    <div class="vet-cell-sub"><?= e($wi['owner_phone']) ?></div>
                  <?php endif; ?>
                </div>
                <div>
                  <div class="vet-cell-sub">Chief Complaint / Reason for Visit</div>
                  <div class="vet-cell-primary" style="white-space: pre-line;"><?= e($wi['chief_complaint'] !== '' ? $wi['chief_complaint'] : '—') ?></div>
                </div>
              </div>
              <?php if (!empty($wi['receptionist_notes'])): ?>
                <div class="vet-cell-sub" style="margin-top: 0.65rem;">
                  <strong>Receptionist Notes:</strong> <?= e($wi['receptionist_notes']) ?>
                </div>
              <?php endif; ?>
            </article>
          <?php endforeach; ?>
        </div>
      <?php endif; ?>
    <?php else: ?>
    <form method="get" action="/vetclinic/vet/appointments" class="vet-filter-bar" id="vet-appts-filter-form" data-vet-dynamic-filter>
      <input type="hidden" name="view" value="<?= e($viewMode) ?>">
      <?php if ($viewMode === 'calendar'): ?>
        <input type="hidden" name="start" value="<?= e($schedule['week_start']) ?>">
      <?php endif; ?>

      <div class="vet-search-field">
        <svg class="vet-search-icon" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="11" cy="11" r="8"></circle><line x1="21" y1="21" x2="16.65" y2="16.65"></line></svg>
        <input type="search" name="q" value="<?= e($q) ?>" placeholder="Search patient, owner, or appointment #..." aria-label="Search assigned appointments" autocomplete="off">
      </div>

      <?php if ($viewMode === 'list'): ?>
        <select name="range" aria-label="Date range" class="vet-select">
          <option value="today" <?= $range === 'today' ? 'selected' : '' ?>>Today</option>
          <option value="upcoming" <?= $range === 'upcoming' ? 'selected' : '' ?>>Today &amp; Upcoming</option>
          <option value="past" <?= $range === 'past' ? 'selected' : '' ?>>Past Consultations</option>
          <option value="all" <?= $range === 'all' ? 'selected' : '' ?>>All Dates</option>
        </select>
      <?php endif; ?>

      <select name="status" aria-label="Consultation status" class="vet-select">
        <option value="">All statuses</option>
        <?php foreach (['Confirmed', 'Checked-In', 'In Progress', 'Completed', 'Pending', 'No-Show', 'Cancelled'] as $stOpt): ?>
          <option value="<?= e($stOpt) ?>" <?= $statusFilter === $stOpt ? 'selected' : '' ?>><?= e($stOpt) ?></option>
        <?php endforeach; ?>
      </select>
      <noscript><button type="submit" class="vet-btn vet-btn-secondary">Filter</button></noscript>
    </form>

    <div id="vet-appts-results" data-vet-appts-results>

    <?php if ($viewMode === 'calendar'):
      $gridStartHour = (int)($schedule['grid_start_hour'] ?? 8);
      $gridEndHour = (int)($schedule['grid_end_hour'] ?? 20);
      $gridHeightPx = (int)($schedule['grid_height_px'] ?? 720);
      $isCurrentWeek = !empty($schedule['is_current_week']);
      $monthPickerValue = (string)($schedule['month_picker_value'] ?? date('Y-m'));
      $calExtraQuery = ($statusFilter !== '' ? '&status=' . urlencode($statusFilter) : '')
          . ($q !== '' ? '&q=' . urlencode($q) : '');
    ?>
      <!-- Calendar Navigation Toolbar Matching Pet Salon Weekly Calendar -->
      <div class="card grooming-cal-toolbar" style="padding: 0.75rem 1.25rem; margin-bottom: 0.85rem;">
        <div class="grooming-cal-nav-row">
          <a href="/vetclinic/vet/appointments?view=calendar&amp;start=<?= e($schedule['prev_week']) ?><?= e($calExtraQuery) ?>"
             class="btn secondary btn-sm grooming-cal-nav-btn"
             id="grooming-cal-prev"
             title="Previous 7 days"
             aria-label="Previous 7 days">&lsaquo;</a>

          <div class="grooming-cal-nav-center">
            <a href="/vetclinic/vet/appointments?view=calendar&amp;start=<?= e($schedule['today_week']) ?><?= e($calExtraQuery) ?>"
               class="btn <?= $isCurrentWeek ? 'secondary' : 'ghost' ?> btn-sm grooming-cal-today-btn"
               id="grooming-cal-today">
              Today
            </a>

            <strong class="grooming-cal-range-label" id="grooming-cal-range-label">
              <?= e($schedule['range_label']) ?>
            </strong>

            <form method="get" action="/vetclinic/vet/appointments" class="grooming-cal-month-form" id="grooming-cal-month-form">
              <input type="hidden" name="view" value="calendar">
              <?php if ($statusFilter !== ''): ?>
                <input type="hidden" name="status" value="<?= e($statusFilter) ?>">
              <?php endif; ?>
              <?php if ($q !== ''): ?>
                <input type="hidden" name="q" value="<?= e($q) ?>">
              <?php endif; ?>
              <input type="month"
                     id="grooming-cal-month-picker"
                     name="month"
                     value="<?= e($monthPickerValue) ?>"
                     onchange="this.form.submit()"
                     title="Select month to start calendar at first day"
                     aria-label="Select month to start calendar at first day"
                     class="grooming-cal-month-input">
              <noscript><button type="submit" class="btn ghost btn-sm">Go</button></noscript>
            </form>
          </div>

          <a href="/vetclinic/vet/appointments?view=calendar&amp;start=<?= e($schedule['next_week']) ?><?= e($calExtraQuery) ?>"
             class="btn secondary btn-sm grooming-cal-nav-btn"
             id="grooming-cal-next"
             title="Next 7 days"
             aria-label="Next 7 days">&rsaquo;</a>
        </div>
      </div>

      <!-- Google Calendar-inspired 7-Day Weekly Calendar Matching Pet Salon -->
      <div class="card grooming-weekly-calendar-card" id="grooming-weekly-calendar-card">
        <div class="grooming-cal-header-grid">
          <div class="grooming-cal-time-gutter-head">GMT+8</div>
          <?php foreach ($weekDays as $day): ?>
            <div class="grooming-cal-day-head <?= !empty($day['is_today']) ? 'is-today' : '' ?>" data-date="<?= e($day['date']) ?>">
              <span class="grooming-cal-day-name"><?= e($day['day_short'] ?? $day['dow'] ?? '') ?></span>
              <strong class="grooming-cal-day-num <?= !empty($day['is_today']) ? 'is-today-num' : '' ?>">
                <?= e($day['day_label'] ?? (($day['month_short'] ?? '') . ' ' . ($day['day_num'] ?? ''))) ?>
              </strong>
            </div>
          <?php endforeach; ?>
        </div>

        <div class="grooming-cal-body-wrap" id="grooming-cal-body-wrap">
          <div class="grooming-cal-body-grid" style="height: <?= $gridHeightPx ?>px;">
            <div class="grooming-cal-time-gutter">
              <?php for ($hour = $gridStartHour; $hour <= $gridEndHour; $hour++):
                $topPx = ($hour - $gridStartHour) * 60;
                $label = date('g A', mktime($hour, 0, 0));
              ?>
                <div class="grooming-cal-time-label" style="top: <?= (int)$topPx ?>px;">
                  <span><?= e($label) ?></span>
                </div>
              <?php endfor; ?>
            </div>

            <?php foreach ($weekDays as $dayIndex => $day):
              $dateKey = $day['date'];
              $dayAppts = $byDate[$dateKey] ?? [];
            ?>
              <div class="grooming-cal-day-col <?= !empty($day['is_today']) ? 'is-today-col' : '' ?>"
                   data-date="<?= e($dateKey) ?>"
                   data-day-index="<?= (int)$dayIndex ?>">
                <?php for ($hour = $gridStartHour; $hour < $gridEndHour; $hour++): ?>
                  <div class="grooming-cal-hour-cell" style="top: <?= (int)(($hour - $gridStartHour) * 60) ?>px; height: 60px;"></div>
                <?php endfor; ?>

                <?php foreach ($dayAppts as $a):
                  $apptId = (int)$a['appointment_id'];
                  $totalCols = max(1, (int)($a['overlap_total_cols'] ?? 1));
                  $colIdx = (int)($a['overlap_col_index'] ?? 0);
                  $widthPct = round(100 / $totalCols, 4);
                  $leftPct = round($colIdx * (100 / $totalCols), 4);
                  $colorClass = (string)($a['color_class'] ?? 'cal-status-green');
                  $timeCov = (string)($a['time_coverage'] ?? $a['formatted_time']);
                ?>
                  <button type="button"
                          class="grooming-cal-appt-block <?= e($colorClass) ?>"
                          id="grooming-appt-block-<?= $apptId ?>"
                          data-appt-id="<?= $apptId ?>"
                          data-day-index="<?= (int)$dayIndex ?>"
                          data-status="<?= e($a['status_name']) ?>"
                          style="top: <?= (int)($a['top_px'] ?? 0) ?>px; height: <?= (int)($a['height_px'] ?? 45) ?>px; left: calc(<?= $leftPct ?>% + 2px); width: calc(<?= $widthPct ?>% - 4px);"
                          aria-expanded="false"
                          aria-controls="grooming-speech-bubble-<?= $apptId ?>"
                          title="Appt #<?= $apptId ?>: <?= e($a['customer_name']) ?> (<?= e($timeCov) ?>)">
                    <strong class="grooming-cal-block-id">#<?= $apptId ?><?= !empty($a['customer_name']) ? ' · ' . e($a['customer_name']) : '' ?></strong>
                    <span class="grooming-cal-block-time"><?= e($timeCov) ?></span>
                    <?php if (!empty($a['pet_summary']) && $a['pet_summary'] !== 'No pet recorded'): ?>
                      <span class="grooming-cal-block-customer">🐾 <?= e($a['pet_summary']) ?></span>
                    <?php endif; ?>
                  </button>
                <?php endforeach; ?>
              </div>
            <?php endforeach; ?>
          </div>

          <!-- Speech-Bubble Dialogue Boxes (Matching Vet Receptionist & Pet Salon Calendars) -->
          <?php foreach ($weekDays as $dayIndex => $day):
            $dayAppts = $byDate[$day['date']] ?? [];
            foreach ($dayAppts as $a):
              $apptId = (int)$a['appointment_id'];
              $statusName = (string)($a['status_name'] ?? 'Pending');
              $badgeClass = (string)($a['badge_class'] ?? 'warn');
              $timeCov = (string)($a['time_coverage'] ?? $a['formatted_time']);
              $tailSide = ((int)$dayIndex >= 4) ? 'tail-right' : 'tail-left';
              $recId = (int)($a['medical_record_id'] ?? 0);
              $firstPetId = !empty($a['pets'][0]['pet_id']) ? (int)$a['pets'][0]['pet_id'] : 0;
              $petCount = count($a['pets'] ?? []);
              $attEmpId = (int)($a['attending_employee_id'] ?? 0);
              $canStartConsultStatus = in_array($statusName, ['Checked-In', 'In Progress'], true);
              $canOneClickStart = ($canStartConsultStatus && $recId === 0 && $petCount === 1 && $firstPetId > 0 && empty($openPetMap[$firstPetId]) && empty($vet['is_oversight']));
          ?>
            <aside class="grooming-speech-bubble <?= $tailSide ?>"
                   id="grooming-speech-bubble-<?= $apptId ?>"
                   data-bubble-for="<?= $apptId ?>"
                   role="dialog"
                   aria-modal="false"
                   aria-labelledby="grooming-bubble-title-<?= $apptId ?>"
                   hidden>
              <div class="grooming-speech-bubble-tail" aria-hidden="true"></div>
              <div class="grooming-speech-bubble-header">
                <div>
                  <span class="eyebrow" style="margin-bottom: 0.15rem;">Veterinary Medical Appointment</span>
                  <h3 id="grooming-bubble-title-<?= $apptId ?>" style="margin: 0; font-size: 1.1rem;">
                    Appointment #<?= $apptId ?>
                  </h3>
                </div>
                <div style="display: flex; align-items: center; gap: 0.5rem;">
                  <span class="status <?= e($badgeClass) ?>"><?= e($statusName) ?></span>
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
                    <dd><?= e($a['formatted_date']) ?></dd>
                  </div>
                  <div>
                    <dt>Time Coverage</dt>
                    <dd class="tabular"><?= e($timeCov) ?> (<?= (int)($a['duration_minutes'] ?? 30) ?> mins)</dd>
                  </div>
                  <div>
                    <dt>Customer</dt>
                    <dd>
                      <strong><?= e($a['customer_name']) ?></strong>
                      <?php if (!empty($a['customer_phone'])): ?>
                        <div class="caption muted">📞 <?= e($a['customer_phone']) ?></div>
                      <?php endif; ?>
                    </dd>
                  </div>
                  <div>
                    <dt>Patient (Pet)</dt>
                    <dd>🐾 <?= e($a['pet_summary']) ?></dd>
                  </div>
                  <div>
                    <dt>Medical Services</dt>
                    <dd><?= e($a['services_summary']) ?></dd>
                  </div>
                  <?php if (!$isAssistant): ?>
                    <div>
                      <dt>Medical Record</dt>
                      <dd>
                        <?php if ($recId > 0): ?>
                          <a href="/vet/clinical/consultations/<?= $recId ?>" class="vet-code-link tabular"><?= e($a['record_number']) ?></a>
                          <span class="caption muted"> · <?= e(VeterinarianClinicalService::statusLabel((string)$a['record_status'], $a['finalization_type'] ?? null)) ?></span>
                        <?php else: ?>
                          <span class="caption muted">Not started</span>
                        <?php endif; ?>
                      </dd>
                    </div>
                  <?php endif; ?>
                </dl>

                <div class="grooming-bubble-actions">
                  <div style="display: flex; justify-content: flex-end; align-items: center; gap: 0.5rem; flex-wrap: wrap;">
                    <button type="button" class="vet-btn vet-btn-secondary vet-btn-sm" data-vet-open-inspect="<?= $apptId ?>">Inspect</button>
                    <?php if ($statusName === 'Confirmed' && empty($vet['is_oversight'])): ?>
                      <form method="post" action="/vetclinic/vet/appointments/<?= $apptId ?>/check-in" style="margin:0;display:inline;">
                        <?= CSRF::field() ?>
                        <input type="hidden" name="return_to" value="/vetclinic/vet/appointments">
                        <button type="submit" class="vet-btn vet-btn-primary vet-btn-sm">Check In</button>
                      </form>
                      <span class="caption muted" style="flex-basis:100%;text-align:right;">Check in patient before starting consultation</span>
                    <?php elseif (!$isAssistant): ?>
                      <?php if ($recId > 0 && $petCount <= 1): ?>
                        <?php if ($canStartConsultStatus && $attEmpId > 0 && $myEmpId > 0 && $attEmpId !== $myEmpId): ?>
                          <a href="/vet/clinical/consultations/<?= $recId ?>" class="vet-btn vet-btn-primary vet-btn-sm">Join Consultation</a>
                        <?php else: ?>
                          <a href="/vet/clinical/consultations/<?= $recId ?>" class="vet-btn vet-btn-primary vet-btn-sm">Open Chart</a>
                        <?php endif; ?>
                      <?php elseif ($canStartConsultStatus && $firstPetId > 0 && empty($vet['is_oversight'])): ?>
                        <button type="button" class="vet-btn vet-btn-primary vet-btn-sm" data-vet-open-start="<?= $apptId ?>" data-vet-start-pet="<?= $petCount === 1 ? $firstPetId : 0 ?>">Start Consultation</button>
                      <?php endif; ?>
                    <?php endif; ?>
                  </div>
                </div>
              </div>
            </aside>
          <?php endforeach; endforeach; ?>
        </div>
      </div>
    <?php else: ?>
      <?php if ($appointments === []): ?>
        <div class="vet-empty">
          <p class="vet-empty-title">No veterinary appointments match these filters</p>
          <p class="vet-empty-body">Confirmed clinic appointments and your active consultations appear here. Walk-in arrivals awaiting takeover appear in the Walk-in Queue tab.</p>
        </div>
      <?php else: ?>
        <div class="vet-table-wrap">
          <table class="vet-table">
            <thead>
              <tr>
                <th>Schedule</th>
                <th>Patient &amp; Owner</th>
                <th>Consultation &amp; Services</th>
                <th>Status</th>
                <?php if (!$isAssistant): ?>
                  <th>Medical Record</th>
                <?php endif; ?>
                <th class="vet-th-actions">Actions</th>
              </tr>
            </thead>
            <tbody>
              <?php foreach ($appointments as $a):
                $st = (string)$a['status_name'];
                $stSlug = strtolower(str_replace(' ', '-', $st));
                $recId = (int)($a['medical_record_id'] ?? 0);
                $firstPetId = !empty($a['pets'][0]['pet_id']) ? (int)$a['pets'][0]['pet_id'] : 0;
              ?>
                <tr class="vet-clickable-row" data-row-href="/vetclinic/vet/appointments/<?= (int)$a['appointment_id'] ?>" tabindex="0" role="link" aria-label="Inspect appointment #<?= (int)$a['appointment_id'] ?>">
                  <td data-label="Schedule">
                    <div class="vet-cell-primary tabular"><?= e($a['formatted_date']) ?></div>
                    <div class="vet-cell-sub tabular"><?= e($a['formatted_time']) ?> · <?= (int)$a['duration_minutes'] ?> min</div>
                  </td>
                  <td data-label="Patient &amp; Owner">
                    <div class="vet-cell-primary">
                      <?php if ($firstPetId > 0): ?>
                        <a href="/vetclinic/vet/patients/<?= $firstPetId ?>" class="vet-inline-link"><?= e($a['pet_summary']) ?></a>
                      <?php else: ?>
                        <?= e($a['pet_summary']) ?>
                      <?php endif; ?>
                    </div>
                    <div class="vet-cell-sub"><?= e($a['customer_name']) ?><?= !empty($a['customer_phone']) ? ' · ' . e($a['customer_phone']) : '' ?></div>
                  </td>
                  <td data-label="Services">
                    <div class="vet-cell-primary"><?= e($a['services_summary']) ?></div>
                    <div class="vet-cell-sub">Appt #<?= (int)$a['appointment_id'] ?></div>
                  </td>
                  <td data-label="Status">
                    <span class="vet-status vet-status-appt-<?= e($stSlug) ?>"><?= e($st) ?></span>
                  </td>
                  <?php if (!$isAssistant): ?>
                  <td data-label="Medical Record">
                    <?php if ($recId > 0): ?>
                      <a href="/vet/clinical/consultations/<?= $recId ?>" class="vet-code-link tabular">
                        <?= e($a['record_number']) ?>
                      </a>
                      <div class="vet-cell-sub"><?= e(VeterinarianClinicalService::statusLabel((string)$a['record_status'], $a['finalization_type'] ?? null)) ?></div>
                    <?php else: ?>
                      <span class="vet-muted">Not started</span>
                    <?php endif; ?>
                  </td>
                  <?php endif; ?>
                  <td class="vet-td-actions">
                    <?php
                      $petCount = count($a['pets'] ?? []);
                      $attEmpId = (int)($a['attending_employee_id'] ?? 0);
                      $canStartConsultStatus = in_array($st, ['Checked-In', 'In Progress'], true);
                    ?>
                    <?php if ($st === 'Confirmed' && empty($vet['is_oversight'])): ?>
                      <form method="post" action="/vetclinic/vet/appointments/<?= (int)$a['appointment_id'] ?>/check-in" style="margin:0;display:inline;">
                        <?= CSRF::field() ?>
                        <input type="hidden" name="return_to" value="/vetclinic/vet/appointments?view=list">
                        <button type="submit" class="vet-btn vet-btn-primary vet-btn-sm">Check In</button>
                      </form>
                    <?php elseif (!$isAssistant): ?>
                      <?php if ($recId > 0 && $petCount <= 1): ?>
                        <?php if ($canStartConsultStatus && $attEmpId > 0 && $myEmpId > 0 && $attEmpId !== $myEmpId): ?>
                          <a href="/vet/clinical/consultations/<?= $recId ?>" class="vet-btn vet-btn-primary vet-btn-sm">Join Consultation</a>
                        <?php else: ?>
                          <a href="/vet/clinical/consultations/<?= $recId ?>" class="vet-btn vet-btn-primary vet-btn-sm">Open Chart</a>
                        <?php endif; ?>
                      <?php elseif ($canStartConsultStatus && $firstPetId > 0 && empty($vet['is_oversight'])): ?>
                        <button type="button" class="vet-btn vet-btn-primary vet-btn-sm" data-vet-open-start="<?= (int)$a['appointment_id'] ?>" data-vet-start-pet="<?= $petCount === 1 ? $firstPetId : 0 ?>">Start Consultation</button>
                      <?php endif; ?>
                    <?php endif; ?>
                  </td>
                </tr>
              <?php endforeach; ?>
            </tbody>
          </table>
        </div>
      <?php endif; ?>
    <?php endif; ?>
    </div>
    <?php endif; ?>
  </section>

  <script>
  (function () {
    var panel = document.getElementById('vet-appts-panel');
    var tabsHost = document.getElementById('vet-appts-tabs');
    if (!panel) return;

    var timer = null;
    var activeController = null;

    function getForm() {
      return panel.querySelector('#vet-appts-filter-form');
    }

    function getResultsHost() {
      return panel.querySelector('#vet-appts-results');
    }

    function buildFilterUrl() {
      var form = getForm();
      if (!form) return window.location.href;
      var params = new URLSearchParams(new FormData(form));
      return form.action + '?' + params.toString();
    }

    function syncHeaderTabLinks() {
      if (!tabsHost) return;
      var form = getForm();
      if (!form) return;
      var qVal = (form.querySelector('input[name="q"]') || {}).value || '';
      var statusVal = (form.querySelector('select[name="status"]') || {}).value || '';
      var rangeVal = (form.querySelector('select[name="range"]') || {}).value || '';
      tabsHost.querySelectorAll('a.vet-seg-item').forEach(function (link) {
        try {
          var u = new URL(link.href, window.location.origin);
          var v = u.searchParams.get('view') || '';
          if (v === 'list') {
            if (rangeVal) u.searchParams.set('range', rangeVal);
            u.searchParams.set('status', statusVal);
            u.searchParams.set('q', qVal);
            link.href = u.pathname + '?' + u.searchParams.toString();
          } else if (v === 'calendar') {
            u.searchParams.set('status', statusVal);
            u.searchParams.set('q', qVal);
            link.href = u.pathname + '?' + u.searchParams.toString();
          }
        } catch (e) {}
      });
    }

    function loadUrl(url, mode, historyMode) {
      if (activeController && typeof activeController.abort === 'function') {
        activeController.abort();
      }
      activeController = typeof AbortController === 'function' ? new AbortController() : null;
      var targetEl = (mode === 'results' && getResultsHost()) ? getResultsHost() : panel;
      targetEl.style.opacity = '0.6';

      fetch(url, {
        method: 'GET',
        credentials: 'same-origin',
        signal: activeController ? activeController.signal : undefined,
        headers: { 'X-Requested-With': 'XMLHttpRequest' }
      })
        .then(function (resp) { return resp.text(); })
        .then(function (html) {
          var doc = new DOMParser().parseFromString(html, 'text/html');
          if (mode === 'panel') {
            var freshPanel = doc.getElementById('vet-appts-panel');
            var freshTabs = doc.getElementById('vet-appts-tabs');
            if (freshPanel) {
              panel.innerHTML = freshPanel.innerHTML;
            }
            if (tabsHost && freshTabs) {
              tabsHost.innerHTML = freshTabs.innerHTML;
            }
            var retInput = document.querySelector('form[action="/vetclinic/vet/open-active-chart"] input[name="return_to"]');
            var freshRetInput = doc.querySelector('form[action="/vetclinic/vet/open-active-chart"] input[name="return_to"]');
            if (retInput && freshRetInput) {
              retInput.value = freshRetInput.value;
            }
          } else {
            var resultsHost = getResultsHost();
            var freshResults = doc.getElementById('vet-appts-results');
            if (resultsHost && freshResults) {
              var curCalWrap = document.getElementById('grooming-cal-body-wrap');
              var freshCalWrap = doc.getElementById('grooming-cal-body-wrap');
              var curCalToolbar = resultsHost.querySelector('.grooming-cal-toolbar');
              var freshCalToolbar = freshResults.querySelector('.grooming-cal-toolbar');
              if (curCalWrap && freshCalWrap) {
                if (curCalToolbar && freshCalToolbar) {
                  curCalToolbar.innerHTML = freshCalToolbar.innerHTML;
                }
                curCalWrap.innerHTML = freshCalWrap.innerHTML;
              } else {
                resultsHost.innerHTML = freshResults.innerHTML;
              }
            }
            syncHeaderTabLinks();
          }

          if (window.history) {
            if (historyMode === 'push' && typeof window.history.pushState === 'function') {
              window.history.pushState(null, '', url);
            } else if (historyMode === 'replace' && typeof window.history.replaceState === 'function') {
              window.history.replaceState(null, '', url);
            }
          }
        })
        .catch(function (err) {
          if (err && err.name === 'AbortError') return;
        })
        .finally(function () {
          targetEl.style.opacity = '';
          panel.style.opacity = '';
        });
    }

    function applyDynamicFilter() {
      loadUrl(buildFilterUrl(), 'results', 'replace');
    }

    if (tabsHost) {
      tabsHost.addEventListener('click', function (ev) {
        var link = ev.target.closest('a.vet-seg-item');
        if (!link || ev.metaKey || ev.ctrlKey || ev.shiftKey || ev.altKey) return;
        ev.preventDefault();
        if (timer) window.clearTimeout(timer);
        loadUrl(link.href, 'panel', 'push');
      });
    }

    panel.addEventListener('submit', function (ev) {
      var form = ev.target;
      if (!form || form.id !== 'vet-appts-filter-form') return;
      ev.preventDefault();
      if (timer) window.clearTimeout(timer);
      applyDynamicFilter();
    });

    panel.addEventListener('input', function (ev) {
      var target = ev.target;
      if (!target || target.name !== 'q' || !target.closest('#vet-appts-filter-form')) return;
      if (timer) window.clearTimeout(timer);
      timer = window.setTimeout(applyDynamicFilter, 220);
    });

    panel.addEventListener('search', function (ev) {
      var target = ev.target;
      if (!target || target.name !== 'q' || !target.closest('#vet-appts-filter-form')) return;
      if (timer) window.clearTimeout(timer);
      applyDynamicFilter();
    });

    panel.addEventListener('change', function (ev) {
      var target = ev.target;
      if (!target) return;
      if (target.tagName === 'SELECT' && target.closest('#vet-appts-filter-form')) {
        if (timer) window.clearTimeout(timer);
        applyDynamicFilter();
      }
    });

    panel.addEventListener('click', function (ev) {
      var startBtn = ev.target.closest('[data-vet-open-start]');
      if (startBtn) {
        ev.preventDefault();
        var sApptId = parseInt(startBtn.getAttribute('data-vet-open-start') || '0', 10);
        var sPetId = parseInt(startBtn.getAttribute('data-vet-start-pet') || '0', 10);
        if (sApptId > 0 && window.VetApptModal) {
          window.VetApptModal.open(sApptId, sPetId > 0 ? sPetId : null);
        }
        return;
      }
      var inspBtn = ev.target.closest('[data-vet-open-inspect]');
      if (inspBtn) {
        ev.preventDefault();
        var iApptId = parseInt(inspBtn.getAttribute('data-vet-open-inspect') || '0', 10);
        if (iApptId > 0 && window.VetApptModal) {
          window.VetApptModal.open(iApptId, null);
        }
        return;
      }
      if (ev.target.closest('a, button, form, input, select, textarea, label')) return;
      var row = ev.target.closest('tr[data-row-href]');
      if (!row) return;
      var href = row.getAttribute('data-row-href') || '';
      var m = href.match(/\/appointments\/(\d+)/);
      if (m && window.VetApptModal) {
        ev.preventDefault();
        window.VetApptModal.open(parseInt(m[1], 10), null);
      } else if (href) {
        window.location.href = href;
      }
    });

    panel.addEventListener('keydown', function (ev) {
      if (ev.key !== 'Enter' && ev.key !== ' ') return;
      if (ev.target.closest('a, button, form, input, select, textarea, label')) return;
      var row = ev.target.closest('tr[data-row-href]');
      if (!row) return;
      ev.preventDefault();
      var href = row.getAttribute('data-row-href') || '';
      var m = href.match(/\/appointments\/(\d+)/);
      if (m && window.VetApptModal) {
        window.VetApptModal.open(parseInt(m[1], 10), null);
      } else if (href) {
        window.location.href = href;
      }
    });

    window.addEventListener('popstate', function () {
      if (window.location.pathname === '/vetclinic/vet/appointments') {
        loadUrl(window.location.href, 'panel', 'none');
      }
    });
  })();
  </script>

  <!-- In-Place Appointment Details & Start Consultation Modal (2-Step) -->
  <div id="vet-appt-inspect-modal" class="vet-modal-backdrop" role="dialog" aria-modal="true" aria-labelledby="vet-appt-modal-title" hidden>
    <div class="vet-modal-dialog vet-appt-modal-dialog">
      <div class="vet-modal-header">
        <div class="vet-modal-head-main">
          <button type="button" class="vet-modal-back-btn" id="vet-appt-modal-back" hidden>&larr; Back to Details</button>
          <div id="vet-appt-modal-eyebrow" class="vet-modal-eyebrow">Appointment Details</div>
          <div class="vet-modal-title-row">
            <h2 id="vet-appt-modal-title">Appointment</h2>
            <span id="vet-appt-modal-status" class="vet-status" hidden></span>
          </div>
          <p id="vet-appt-modal-subtitle" class="vet-modal-subtitle"></p>
        </div>
        <button type="button" class="vet-modal-close" data-vet-modal-close aria-label="Close modal">&times;</button>
      </div>

      <div class="vet-modal-body">
        <div id="vet-appt-modal-error" class="vet-modal-alert" role="alert" hidden></div>
        <div id="vet-appt-modal-loading" class="vet-modal-loading" hidden>Loading appointment details...</div>

        <!-- STEP 1: APPOINTMENT DETAILS -->
        <div id="vet-appt-modal-step1" hidden>
          <div id="vet-appt-modal-checkin-bar" style="display:flex;align-items:center;justify-content:space-between;gap:0.75rem;flex-wrap:wrap;padding:0.75rem 0.9rem;margin-bottom:1rem;border-radius:8px;background:#f0f9ff;border:1px solid #bae6fd;" hidden>
            <span style="font-size:0.86rem;color:#0c4a6e;font-weight:600;">Check in patient before starting consultation</span>
            <button type="button" id="vet-appt-modal-checkin-btn" class="vet-btn vet-btn-primary vet-btn-sm">Check In Patient</button>
          </div>
          <div class="vet-modal-section">
            <h3 class="vet-modal-section-title">Owner &amp; Contact</h3>
            <dl id="vet-appt-modal-owner" class="vet-modal-kv-grid"></dl>
          </div>

          <div class="vet-modal-section">
            <h3 class="vet-modal-section-title">Scheduled Clinical Services</h3>
            <div id="vet-appt-modal-services"></div>
          </div>

          <div id="vet-appt-modal-notes-wrap" class="vet-modal-section" hidden>
            <h3 class="vet-modal-section-title">Booking / Intake Notes</h3>
            <div id="vet-appt-modal-notes" class="vet-modal-note-box"></div>
          </div>

          <div class="vet-modal-section" style="margin-bottom:0;">
            <h3 class="vet-modal-section-title">Patients in This Appointment</h3>
            <div id="vet-appt-modal-patients" class="vet-modal-patient-list"></div>
          </div>
        </div>

        <!-- STEP 2: START CONSULTATION (EMPLOYEES INVOLVED) -->
        <form id="vet-appt-modal-step2" method="post" action="" hidden>
          <?= CSRF::field() ?>
          <input type="hidden" name="pet_id" id="vet-start-pet-id" value="">

          <!-- Optional Add Employees Involved (Animated Searchable Multi-Select Combobox) -->
          <div class="vet-modal-section" style="margin-bottom:0;">
            <h3 class="vet-modal-section-title">Add Employees Involved <span class="vet-modal-opt">(Optional)</span></h3>
            <p class="vet-modal-helper">Search and add any currently checked-in clinical team members assisting with this visit. Leave blank if working solo.</p>
            <div id="vet-start-staff-chips" class="vet-staff-chips" hidden></div>
            <div id="vet-start-staff-hidden"></div>
            <div class="vet-staff-combo" id="vet-start-staff-combo">
              <input
                type="text"
                id="vet-start-staff-search"
                class="vet-staff-combo-input"
                placeholder="Search by employee name or ID..."
                autocomplete="off"
                role="combobox"
                aria-autocomplete="list"
                aria-expanded="false"
                aria-controls="vet-start-staff-listbox"
              >
              <div id="vet-start-staff-listbox" class="vet-staff-combo-menu" role="listbox" aria-label="Checked-in clinical staff"></div>
            </div>
          </div>

          <div class="vet-modal-footer">
            <button type="button" class="vet-btn vet-btn-secondary" data-vet-modal-close>Cancel</button>
            <button type="submit" class="vet-btn vet-btn-primary" id="vet-start-confirm-btn">Confirm &amp; Open Chart</button>
          </div>
        </form>
      </div>
    </div>
  </div>

  <script>
  (function () {
    var modal = document.getElementById('vet-appt-inspect-modal');
    if (!modal) return;
    var csrfToken = (modal.querySelector('input[name="csrf_token"]') || {}).value || '';
    var titleEl = document.getElementById('vet-appt-modal-title');
    var eyebrowEl = document.getElementById('vet-appt-modal-eyebrow');
    var statusEl = document.getElementById('vet-appt-modal-status');
    var subtitleEl = document.getElementById('vet-appt-modal-subtitle');
    var errorEl = document.getElementById('vet-appt-modal-error');
    var loadingEl = document.getElementById('vet-appt-modal-loading');
    var step1El = document.getElementById('vet-appt-modal-step1');
    var step2Form = document.getElementById('vet-appt-modal-step2');
    var ownerEl = document.getElementById('vet-appt-modal-owner');
    var servicesEl = document.getElementById('vet-appt-modal-services');
    var notesWrap = document.getElementById('vet-appt-modal-notes-wrap');
    var notesEl = document.getElementById('vet-appt-modal-notes');
    var patientsEl = document.getElementById('vet-appt-modal-patients');
    var backBtn = document.getElementById('vet-appt-modal-back');
    var startPetInput = document.getElementById('vet-start-pet-id');
    var staffChipsEl = document.getElementById('vet-start-staff-chips');
    var staffHiddenEl = document.getElementById('vet-start-staff-hidden');
    var staffComboWrap = document.getElementById('vet-start-staff-combo');
    var staffSearchInput = document.getElementById('vet-start-staff-search');
    var staffListboxEl = document.getElementById('vet-start-staff-listbox');
    var confirmBtn = document.getElementById('vet-start-confirm-btn');

    var currentData = null;
    var selectedStaff = [];
    var comboMatches = [];
    var comboActiveIdx = -1;
    var comboOpen = false;

    function esc(s) {
      var d = document.createElement('div');
      d.textContent = s == null ? '' : String(s);
      return d.innerHTML;
    }

    function showError(msg, openVisit) {
      if (!msg) { errorEl.hidden = true; errorEl.innerHTML = ''; return; }
      var html = esc(msg);
      if (openVisit && openVisit.url) {
        html += ' <a href="' + esc(openVisit.url) + '" style="font-weight:700;text-decoration:underline;margin-left:0.35rem;">Open Active Visit &rarr;</a>';
      }
      errorEl.innerHTML = html;
      errorEl.hidden = false;
    }

    function closeModal() {
      modal.hidden = true;
      document.body.style.overflow = '';
    }

    function renderStep1(data) {
      showError('');
      step2Form.hidden = true;
      step1El.hidden = false;
      if (backBtn) backBtn.hidden = true;
      eyebrowEl.hidden = false;
      var a = data.appointment;
      eyebrowEl.textContent = 'Appointment #' + a.appointment_id;
      titleEl.textContent = data.patients.length > 0 ? data.patients.map(function (p) { return p.pet_name; }).join(', ') : ('Appointment #' + a.appointment_id);
      statusEl.className = 'vet-status vet-status-appt-' + a.status_slug;
      statusEl.textContent = a.status_name;
      statusEl.hidden = false;
      subtitleEl.textContent = a.formatted_date + ' at ' + a.formatted_time + ' · ' + a.duration_minutes + ' min';

      var checkInBar = document.getElementById('vet-appt-modal-checkin-bar');
      var checkInBtn = document.getElementById('vet-appt-modal-checkin-btn');
      if (checkInBar && checkInBtn) {
        if (data.permissions && data.permissions.can_check_in && data.permissions.check_in_url) {
          checkInBar.hidden = false;
          checkInBtn.disabled = false;
          checkInBtn.textContent = 'Check In Patient';
          checkInBtn.setAttribute('data-checkin-url', data.permissions.check_in_url);
          checkInBtn.setAttribute('data-checkin-appt', String(a.appointment_id));
        } else {
          checkInBar.hidden = true;
        }
      }

      ownerEl.innerHTML =
        '<div><dt>Owner</dt><dd>' + esc(a.owner.name) + '</dd></div>' +
        '<div><dt>Phone</dt><dd class="tabular">' + esc(a.owner.phone) + '</dd></div>' +
        '<div><dt>Email</dt><dd>' + esc(a.owner.email) + '</dd></div>' +
        '<div><dt>Billing</dt><dd>' + esc(a.owner.billing_status) + '</dd></div>';

      if (!a.services || a.services.length === 0) {
        servicesEl.innerHTML = '<p class="vet-muted" style="margin:0;">No specific services itemized on this appointment.</p>';
      } else {
        servicesEl.innerHTML = '<ul class="vet-modal-svc-list">' + a.services.map(function (sv) {
          return '<li><div><strong>' + esc(sv.service_name) + '</strong><span class="vet-modal-svc-meta">' + esc(sv.performer_name) + ' · ' + esc(sv.duration_minutes) + ' min</span></div><span class="vet-status vet-status-' + esc(sv.status_label.toLowerCase()) + '">' + esc(sv.status_label) + '</span></li>';
        }).join('') + '</ul>';
      }

      if (a.clinical_notes_clean) {
        notesEl.textContent = a.clinical_notes_clean;
        notesWrap.hidden = false;
      } else {
        notesWrap.hidden = true;
      }

      if (!data.patients || data.patients.length === 0) {
        patientsEl.innerHTML = '<p class="vet-muted" style="margin:0;">No registered patient linked.</p>';
      } else {
        patientsEl.innerHTML = data.patients.map(function (p) {
          var metaParts = [p.species, p.breed, p.sex, p.age, p.weight_kg].filter(Boolean);
          var actionHtml = '';
          var blockedNoteHtml = '';
          if (p.action) {
            if (p.action.type === 'start_modal_step2') {
              actionHtml = '<button type="button" class="vet-btn vet-btn-primary vet-btn-sm" data-modal-go-step2="' + p.pet_id + '">' + esc(p.action.label) + '</button>';
            } else if (p.action.type === 'link') {
              actionHtml = '<a href="' + esc(p.action.url) + '" class="vet-btn vet-btn-primary vet-btn-sm">' + esc(p.action.label) + '</a>';
            } else if (p.action.type === 'post') {
              actionHtml = '<form method="post" action="' + esc(p.action.url) + '" style="margin:0;display:inline;"><input type="hidden" name="csrf_token" value="' + esc(csrfToken) + '"><button type="submit" class="vet-btn vet-btn-primary vet-btn-sm">' + esc(p.action.label) + '</button></form>';
            } else if (p.action.type === 'needs_check_in') {
              actionHtml = '<span class="caption muted" style="font-size:0.78rem;">Check in patient first</span>';
            } else if (p.action.type === 'blocked_open_visit') {
              var ov = p.action.open_visit || null;
              if (ov && ov.url) {
                actionHtml = '<a href="' + esc(ov.url) + '" class="vet-btn vet-btn-secondary vet-btn-sm">' + esc(p.action.label || 'Open Active Visit') + '</a>';
              } else {
                actionHtml = '<span class="vet-status vet-status-appt-pending">Active Visit Open</span>';
              }
              blockedNoteHtml = '<div style="margin-top:0.5rem;padding:0.5rem 0.65rem;border-radius:6px;background:#fffbeb;border:1px solid #fde68a;color:#92400e;font-size:0.8rem;line-height:1.45;">' + esc(p.action.message || 'This patient already has an open clinical visit.') + '</div>';
            }
          }
          return '<div class="vet-modal-patient-card" style="flex-wrap:wrap;">' +
            '<div><div class="vet-modal-patient-name">' + esc(p.pet_name) + '</div><div class="vet-modal-patient-meta">' + esc(metaParts.join(' · ')) + '</div></div>' +
            '<div class="vet-modal-patient-actions"><a href="' + esc(p.profile_url) + '" class="vet-btn vet-btn-ghost vet-btn-sm">Profile</a>' + actionHtml + '</div>' +
            (blockedNoteHtml ? '<div style="flex-basis:100%;">' + blockedNoteHtml + '</div>' : '') +
          '</div>';
        }).join('');
      }
    }

    function renderStep2(petId) {
      if (!currentData) return;
      var patient = (currentData.patients || []).find(function (p) { return p.pet_id === petId; }) || (currentData.patients || [])[0];
      if (!patient) return;

      showError('');
      step1El.hidden = true;
      step2Form.hidden = false;
      var a = currentData.appointment;
      if (backBtn) backBtn.hidden = false;
      eyebrowEl.hidden = true;
      statusEl.hidden = true;
      titleEl.textContent = 'Start Consultation';
      var petLabel = patient.pet_name + (patient.species ? ' (' + patient.species + ')' : '');
      subtitleEl.textContent = 'Appt #' + a.appointment_id + ' · ' + petLabel + ' · ' + a.formatted_date + ', ' + a.formatted_time;

      step2Form.action = '/vetclinic/vet/appointments/' + a.appointment_id + '/start-consultation';
      startPetInput.value = String(patient.pet_id);

      // Reset searchable multi-select combobox for checked-in clinical staff (empty by default)
      selectedStaff = [];
      if (staffSearchInput) staffSearchInput.value = '';
      renderSelectedStaffChips();
      closeStaffDropdown();
    }

    function renderSelectedStaffChips() {
      if (!staffChipsEl || !staffHiddenEl) return;
      if (selectedStaff.length === 0) {
        staffChipsEl.hidden = true;
        staffChipsEl.innerHTML = '';
        staffHiddenEl.innerHTML = '';
        return;
      }
      staffChipsEl.hidden = false;
      staffChipsEl.innerHTML = selectedStaff.map(function (st) {
        return '<span class="vet-staff-chip" data-chip-emp="' + st.employee_id + '">' +
          '<span>' + esc(st.full_name) + ' &middot; ' + esc(st.role_label) + '</span>' +
          '<button type="button" class="vet-staff-chip-remove" data-remove-emp="' + st.employee_id + '" aria-label="Remove ' + esc(st.full_name) + '">&times;</button>' +
        '</span>';
      }).join('');
      staffHiddenEl.innerHTML = selectedStaff.map(function (st) {
        return '<input type="hidden" name="participant_employee_ids[]" value="' + st.employee_id + '">';
      }).join('');
    }

    function renderStaffDropdown() {
      if (!staffListboxEl || !staffSearchInput) return;
      var allStaff = (currentData && currentData.checked_in_staff) ? currentData.checked_in_staff : [];
      var selectedIds = selectedStaff.map(function (s) { return s.employee_id; });
      var q = String(staffSearchInput.value || '').trim().toLowerCase();

      comboMatches = allStaff.filter(function (st) {
        if (selectedIds.indexOf(st.employee_id) !== -1) return false;
        if (q === '') return true;
        var nameMatch = String(st.full_name || '').toLowerCase().indexOf(q) !== -1;
        var codeMatch = String(st.employee_code || '').toLowerCase().indexOf(q) !== -1;
        var idMatch = String(st.employee_id).indexOf(q) !== -1;
        return nameMatch || codeMatch || idMatch;
      });

      if (comboMatches.length === 0) {
        comboActiveIdx = -1;
        var emptyText = allStaff.length === 0
          ? 'No other clinical staff are currently checked in.'
          : 'No matching checked-in staff found';
        staffListboxEl.innerHTML = '<div class="vet-staff-combo-empty">' + esc(emptyText) + '</div>';
      } else {
        if (comboActiveIdx >= comboMatches.length) comboActiveIdx = 0;
        staffListboxEl.innerHTML = comboMatches.map(function (st, idx) {
          var badgeCls = st.role_tier === 'vet' ? 'vet-role-pill--vet' : (st.role_tier === 'nurse' ? 'vet-role-pill--nurse' : 'vet-role-pill--asst');
          var activeCls = idx === comboActiveIdx ? ' is-active' : '';
          return '<button type="button" role="option" class="vet-staff-combo-opt' + activeCls + '" data-select-emp-idx="' + idx + '" aria-selected="' + (idx === comboActiveIdx ? 'true' : 'false') + '">' +
            '<span class="vet-staff-combo-opt-main">' +
              '<span class="vet-staff-combo-opt-name">' + esc(st.full_name) + '</span>' +
              '<span class="vet-staff-combo-opt-id">' + esc(st.employee_code || ('#' + st.employee_id)) + '</span>' +
            '</span>' +
            '<span class="vet-role-pill ' + badgeCls + '">' + esc(st.role_label) + '</span>' +
          '</button>';
        }).join('');
      }
    }

    function openStaffDropdown() {
      if (!staffListboxEl || !staffSearchInput) return;
      renderStaffDropdown();
      comboOpen = true;
      staffListboxEl.classList.add('is-open');
      staffSearchInput.setAttribute('aria-expanded', 'true');
    }

    function closeStaffDropdown() {
      if (!staffListboxEl || !staffSearchInput) return;
      comboOpen = false;
      comboActiveIdx = -1;
      staffListboxEl.classList.remove('is-open');
      staffSearchInput.setAttribute('aria-expanded', 'false');
    }

    function selectStaffOption(idx) {
      var st = comboMatches[idx];
      if (!st) return;
      if (!selectedStaff.some(function (x) { return x.employee_id === st.employee_id; })) {
        selectedStaff.push(st);
      }
      renderSelectedStaffChips();
      if (staffSearchInput) staffSearchInput.value = '';
      renderStaffDropdown();
      if (staffSearchInput) staffSearchInput.focus();
    }

    if (staffSearchInput) {
      staffSearchInput.addEventListener('focus', openStaffDropdown);
      staffSearchInput.addEventListener('input', function () {
        comboActiveIdx = 0;
        openStaffDropdown();
      });
      staffSearchInput.addEventListener('keydown', function (ev) {
        if (ev.key === 'ArrowDown') {
          ev.preventDefault();
          if (!comboOpen) { openStaffDropdown(); return; }
          if (comboMatches.length > 0) {
            comboActiveIdx = (comboActiveIdx + 1) % comboMatches.length;
            renderStaffDropdown();
          }
        } else if (ev.key === 'ArrowUp') {
          ev.preventDefault();
          if (!comboOpen) { openStaffDropdown(); return; }
          if (comboMatches.length > 0) {
            comboActiveIdx = comboActiveIdx <= 0 ? (comboMatches.length - 1) : (comboActiveIdx - 1);
            renderStaffDropdown();
          }
        } else if (ev.key === 'Enter' && comboOpen) {
          ev.preventDefault();
          if (comboActiveIdx >= 0 && comboMatches[comboActiveIdx]) {
            selectStaffOption(comboActiveIdx);
          } else if (comboMatches.length === 1) {
            selectStaffOption(0);
          }
        } else if (ev.key === 'Escape' && comboOpen) {
          ev.preventDefault();
          ev.stopPropagation();
          closeStaffDropdown();
        }
      });
    }

    if (staffListboxEl) {
      staffListboxEl.addEventListener('click', function (ev) {
        var opt = ev.target.closest('[data-select-emp-idx]');
        if (!opt) return;
        var idx = parseInt(opt.getAttribute('data-select-emp-idx') || '-1', 10);
        if (idx >= 0) selectStaffOption(idx);
      });
    }

    if (staffChipsEl) {
      staffChipsEl.addEventListener('click', function (ev) {
        var rm = ev.target.closest('[data-remove-emp]');
        if (!rm) return;
        var empId = parseInt(rm.getAttribute('data-remove-emp') || '0', 10);
        selectedStaff = selectedStaff.filter(function (x) { return x.employee_id !== empId; });
        renderSelectedStaffChips();
        if (comboOpen) renderStaffDropdown();
      });
    }

    document.addEventListener('click', function (ev) {
      if (comboOpen && staffComboWrap && !staffComboWrap.contains(ev.target)) {
        closeStaffDropdown();
      }
    });

    patientsEl.addEventListener('click', function (ev) {
      var btn = ev.target.closest('[data-modal-go-step2]');
      if (!btn) return;
      var pid = parseInt(btn.getAttribute('data-modal-go-step2') || '0', 10);
      renderStep2(pid);
    });

    var checkInBtnEl = document.getElementById('vet-appt-modal-checkin-btn');
    if (checkInBtnEl) {
      checkInBtnEl.addEventListener('click', function () {
        var url = checkInBtnEl.getAttribute('data-checkin-url') || '';
        var apptId = parseInt(checkInBtnEl.getAttribute('data-checkin-appt') || '0', 10);
        if (!url || !apptId) return;
        checkInBtnEl.disabled = true;
        checkInBtnEl.textContent = 'Checking in...';
        showError('');
        var fd = new FormData();
        fd.append('csrf_token', csrfToken);
        fetch(url, {
          method: 'POST',
          headers: { 'X-Requested-With': 'XMLHttpRequest', 'Accept': 'application/json' },
          body: fd
        })
          .then(function (r) { return r.json().then(function (j) { return { ok: r.ok, body: j }; }); })
          .then(function (res) {
            if (!res.ok || !res.body || !res.body.ok) {
              checkInBtnEl.disabled = false;
              checkInBtnEl.textContent = 'Check In Patient';
              showError((res.body && res.body.error) ? res.body.error : 'Could not check in appointment.');
              return;
            }
            // Reload modal data so Start Consultation immediately becomes available
            openModal(apptId, 'inspect', 0);
          })
          .catch(function () {
            checkInBtnEl.disabled = false;
            checkInBtnEl.textContent = 'Check In Patient';
            showError('Network error while checking in appointment.');
          });
      });
    }

    if (backBtn) {
      backBtn.addEventListener('click', function () {
        if (currentData) renderStep1(currentData);
      });
    }

    step2Form.addEventListener('submit', function (ev) {
      ev.preventDefault();
      if (step2Form.dataset.submitting === '1') return;
      step2Form.dataset.submitting = '1';
      confirmBtn.disabled = true;
      confirmBtn.textContent = 'Opening Chart...';
      showError('');

      fetch(step2Form.action, {
        method: 'POST',
        body: new FormData(step2Form),
        credentials: 'same-origin',
        headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' }
      })
        .then(function (resp) {
          return resp.json().catch(function () { return { ok: false, error: 'Unexpected server response.' }; });
        })
        .then(function (res) {
          if (!res || !res.ok || !res.redirect_url) {
            showError((res && res.error) ? res.error : 'Could not start consultation.', res && res.open_visit ? res.open_visit : null);
            step2Form.dataset.submitting = '0';
            confirmBtn.disabled = false;
            confirmBtn.textContent = 'Confirm & Open Chart';
            return;
          }
          window.location.href = res.redirect_url;
        })
        .catch(function () {
          showError('Network error while starting consultation. Please try again.');
          step2Form.dataset.submitting = '0';
          confirmBtn.disabled = false;
          confirmBtn.textContent = 'Confirm & Open Chart';
        });
    });

    modal.querySelectorAll('[data-vet-modal-close]').forEach(function (b) {
      b.addEventListener('click', closeModal);
    });
    modal.addEventListener('click', function (ev) {
      if (ev.target === modal) closeModal();
    });
    document.addEventListener('keydown', function (ev) {
      if (ev.key === 'Escape' && !modal.hidden) closeModal();
    });

    window.VetApptModal = {
      open: function (apptId, directStep2PetId) {
        currentData = null;
        showError('');
        step1El.hidden = true;
        step2Form.hidden = true;
        statusEl.hidden = true;
        eyebrowEl.textContent = 'Appointment #' + apptId;
        titleEl.textContent = 'Loading...';
        subtitleEl.textContent = '';
        loadingEl.hidden = false;
        modal.hidden = false;
        document.body.style.overflow = 'hidden';

        fetch('/vetclinic/vet/appointments/' + apptId + '/modal-data', {
          method: 'GET',
          credentials: 'same-origin',
          headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' }
        })
          .then(function (resp) { return resp.json(); })
          .then(function (data) {
            loadingEl.hidden = true;
            if (!data || !data.ok) {
              showError((data && data.error) ? data.error : 'Could not load appointment details.');
              return;
            }
            currentData = data;
            if (directStep2PetId && data.permissions && data.permissions.can_start_scheduled) {
              renderStep2(directStep2PetId);
            } else {
              renderStep1(data);
            }
          })
          .catch(function () {
            loadingEl.hidden = true;
            showError('Failed to load appointment details.');
          });
      }
    };
  })();
  </script>
</section>
