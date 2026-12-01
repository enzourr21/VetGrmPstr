<?php
/** @var array $vet */
/** @var array $filters */
/** @var array $schedule */
use App\Services\VeterinarianClinicalService;

$viewMode = $schedule['view_mode'];
$appointments = $schedule['appointments'];
$weekDays = $schedule['week_days'];
$byDate = $schedule['by_date'];
$range = $filters['range'] ?: 'upcoming';
$statusFilter = $filters['status'] ?? '';
$q = $filters['q'] ?? '';
?>
<section class="vet-shell" data-vet-workspace>
  <header class="vet-page-head" data-vet-stagger>
    <div class="vet-page-head-main">
      <p class="vet-eyebrow">Veterinary Clinic · Assigned Schedule</p>
      <h1>Appointments</h1>
      <p class="vet-subtitle">Inspect assigned consultations, review patient details, and open clinical charts.</p>
    </div>
    <div class="vet-page-actions">
      <div class="vet-segmented" role="tablist" aria-label="Schedule display mode">
        <a href="/vetclinic/vet/appointments?view=list&amp;range=<?= urlencode($range) ?>&amp;status=<?= urlencode($statusFilter) ?>&amp;q=<?= urlencode($q) ?>"
           class="vet-seg-item <?= $viewMode === 'list' ? 'is-active' : '' ?>" role="tab" aria-selected="<?= $viewMode === 'list' ? 'true' : 'false' ?>">
          List
        </a>
        <a href="/vetclinic/vet/appointments?view=calendar&amp;start=<?= urlencode($schedule['week_start']) ?>&amp;status=<?= urlencode($statusFilter) ?>&amp;q=<?= urlencode($q) ?>"
           class="vet-seg-item <?= $viewMode === 'calendar' ? 'is-active' : '' ?>" role="tab" aria-selected="<?= $viewMode === 'calendar' ? 'true' : 'false' ?>">
          Week Calendar
        </a>
      </div>
    </div>
  </header>

  <section class="vet-panel" data-vet-stagger>
    <form method="get" action="/vetclinic/vet/appointments" class="vet-filter-bar">
      <input type="hidden" name="view" value="<?= e($viewMode) ?>">
      <?php if ($viewMode === 'calendar'): ?>
        <input type="hidden" name="start" value="<?= e($schedule['week_start']) ?>">
      <?php endif; ?>

      <div class="vet-search-field">
        <svg class="vet-search-icon" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="11" cy="11" r="8"></circle><line x1="21" y1="21" x2="16.65" y2="16.65"></line></svg>
        <input type="search" name="q" value="<?= e($q) ?>" placeholder="Search patient, owner, or appointment #..." aria-label="Search assigned appointments">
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
        <?php foreach (['Confirmed', 'In Progress', 'Completed', 'Pending', 'No-Show', 'Cancelled'] as $stOpt): ?>
          <option value="<?= e($stOpt) ?>" <?= $statusFilter === $stOpt ? 'selected' : '' ?>><?= e($stOpt) ?></option>
        <?php endforeach; ?>
      </select>

      <button type="submit" class="vet-btn vet-btn-secondary" data-vet-submit>Apply</button>
      <?php if ($q !== '' || $statusFilter !== '' || ($viewMode === 'list' && $range !== 'upcoming')): ?>
        <a href="/vetclinic/vet/appointments?view=<?= e($viewMode) ?>" class="vet-btn vet-btn-ghost">Reset</a>
      <?php endif; ?>
    </form>

    <?php if ($viewMode === 'calendar'): ?>
      <div class="vet-cal-toolbar">
        <div class="vet-cal-nav">
          <a href="/vetclinic/vet/appointments?view=calendar&amp;start=<?= e($schedule['prev_week']) ?>&amp;status=<?= urlencode($statusFilter) ?>&amp;q=<?= urlencode($q) ?>" class="vet-btn vet-btn-ghost vet-btn-sm">&larr; Prev</a>
          <a href="/vetclinic/vet/appointments?view=calendar&amp;start=<?= e($schedule['today_week']) ?>&amp;status=<?= urlencode($statusFilter) ?>&amp;q=<?= urlencode($q) ?>" class="vet-btn vet-btn-secondary vet-btn-sm">This Week</a>
          <a href="/vetclinic/vet/appointments?view=calendar&amp;start=<?= e($schedule['next_week']) ?>&amp;status=<?= urlencode($statusFilter) ?>&amp;q=<?= urlencode($q) ?>" class="vet-btn vet-btn-ghost vet-btn-sm">Next &rarr;</a>
        </div>
        <h2 class="vet-cal-range"><?= e($schedule['range_label']) ?></h2>
      </div>

      <div class="vet-week-grid">
        <?php foreach ($weekDays as $day):
          $dayAppts = $byDate[$day['date']] ?? [];
        ?>
          <div class="vet-week-col <?= $day['is_today'] ? 'is-today' : '' ?>">
            <div class="vet-week-col-head">
              <span class="vet-week-dow"><?= e($day['dow']) ?></span>
              <span class="vet-week-num tabular"><?= e($day['month_short']) ?> <?= e($day['day_num']) ?></span>
            </div>
            <div class="vet-week-col-body">
              <?php if ($dayAppts === []): ?>
                <p class="vet-week-empty">No visits</p>
              <?php else: ?>
                <?php foreach ($dayAppts as $a):
                  $stSlug = strtolower(str_replace(' ', '-', (string)$a['status_name']));
                ?>
                  <a href="/vetclinic/vet/appointments/<?= (int)$a['appointment_id'] ?>" class="vet-week-card is-<?= e($stSlug) ?>">
                    <span class="vet-week-time tabular"><?= e($a['formatted_time']) ?></span>
                    <strong class="vet-week-pet"><?= e($a['pet_summary']) ?></strong>
                    <span class="vet-week-owner"><?= e($a['customer_name']) ?></span>
                    <span class="vet-week-svc"><?= e($a['services_summary']) ?></span>
                    <span class="vet-status vet-status-appt-<?= e($stSlug) ?>"><?= e($a['status_name']) ?></span>
                  </a>
                <?php endforeach; ?>
              <?php endif; ?>
            </div>
          </div>
        <?php endforeach; ?>
      </div>
    <?php else: ?>
      <?php if ($appointments === []): ?>
        <div class="vet-empty">
          <p class="vet-empty-title">No assigned veterinary appointments match these filters</p>
          <p class="vet-empty-body">Appointments assigned to you by the Veterinary Clinic reception desk appear here. Scheduling approvals and billing remain managed by the reception team.</p>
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
                <th>Medical Record</th>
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
                <tr>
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
                  <td data-label="Medical Record">
                    <?php if ($recId > 0): ?>
                      <a href="/vetclinic/vet/medical-records/<?= $recId ?>" class="vet-code-link tabular">
                        <?= e($a['record_number']) ?>
                      </a>
                      <div class="vet-cell-sub"><?= e(VeterinarianClinicalService::statusLabel((string)$a['record_status'])) ?></div>
                    <?php else: ?>
                      <span class="vet-muted">Not started</span>
                    <?php endif; ?>
                  </td>
                  <td class="vet-td-actions">
                    <a href="/vetclinic/vet/appointments/<?= (int)$a['appointment_id'] ?>" class="vet-btn vet-btn-secondary vet-btn-sm">Inspect</a>
                    <?php if ($recId > 0): ?>
                      <a href="/vetclinic/vet/medical-records/<?= $recId ?>" class="vet-btn vet-btn-primary vet-btn-sm">Chart</a>
                    <?php elseif ($firstPetId > 0): ?>
                      <a href="/vetclinic/vet/medical-records/new?appointment_id=<?= (int)$a['appointment_id'] ?>&amp;pet_id=<?= $firstPetId ?>" class="vet-btn vet-btn-primary vet-btn-sm">Start Chart</a>
                    <?php endif; ?>
                  </td>
                </tr>
              <?php endforeach; ?>
            </tbody>
          </table>
        </div>
      <?php endif; ?>
    <?php endif; ?>
  </section>
</section>
