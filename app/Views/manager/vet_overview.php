<?php
require __DIR__ . '/_nav.php';
$unitQuery = !empty($isSuper) ? '?unit_id=' . (int)$unitId : '';
?>

<div class="page-head">
  <div>
    <h1><?= e($unitName) ?> Overview</h1>
  </div>
</div>

<!-- 1. TOP SECTION: Full-Width Current / Upcoming Appointment Card (Shared with Receptionist 2) -->
<?php
$curAppt = $currentAppointment ?? null;
$vetCalendarUrl = '/manager/appointments' . ($unitQuery !== '' ? ($unitQuery . '&tab=calendar') : '?tab=calendar');
$isBmOverview = true;
require APP_ROOT . '/app/Views/partials/vet_current_appointment_card.php';
?>

<!-- 2. MIDDLE SECTION: Daily Clinic Activity -->
<section class="card" id="vet-overview-daily-activity-card" style="margin-bottom: 1.5rem; padding: 1.35rem 1.5rem;">
  <div class="row" style="justify-content: space-between; align-items: baseline; margin-bottom: 1rem;">
    <h2 style="margin: 0; font-size: 1.15rem;">Daily Clinic Activity</h2>
    <span class="meta-label" id="vet-activity-date-badge"><?= e($activityDateFormatted) ?></span>
  </div>

  <div class="vet-activity-body" style="display: flex; flex-direction: column; justify-content: center;">
    <div class="vet-activity-stats-row">
      <!-- Walk-in Visits Box -->
      <div class="vet-activity-stat-box" id="vet-stat-walkins">
        <span class="caption" style="font-weight: 600; text-transform: uppercase; letter-spacing: 0.04em; color: var(--muted); margin-bottom: 0.35rem;">Walk-in Visits</span>
        <div class="vet-activity-stat-val" id="vet-stat-walkins-count"><?= (int)$todayWalkInCount ?></div>
      </div>

      <!-- Scheduled Appointments Box -->
      <div class="vet-activity-stat-box" id="vet-stat-scheduled">
        <span class="caption" style="font-weight: 600; text-transform: uppercase; letter-spacing: 0.04em; color: var(--muted); margin-bottom: 0.35rem;">Scheduled Appointments</span>
        <div class="vet-activity-stat-val" id="vet-stat-scheduled-count"><?= (int)$todayScheduledCount ?></div>
      </div>
    </div>
  </div>
</section>

<!-- 3. BOTTOM SECTION: Full-Width Employees On Duty Card -->
<section class="card" id="vet-overview-employees-duty-card" style="padding: 1.35rem 1.5rem;">
  <div class="row" style="justify-content: space-between; align-items: baseline; margin-bottom: 1rem;">
    <h2 style="margin: 0; font-size: 1.15rem;">Employees On Duty</h2>
    <a href="/manager/employees<?= $unitQuery ?>" class="caption" style="font-weight: 600;">View All Staff &rarr;</a>
  </div>

  <?php if (empty($employeesOnDuty)): ?>
    <div class="empty" style="padding: 2rem 1rem; text-align: center;">
      <p style="margin: 0; color: var(--muted);">No veterinary medical personnel are currently marked on duty.</p>
    </div>
  <?php else: ?>
    <div class="vet-employees-duty-grid">
      <?php foreach ($employeesOnDuty as $emp):
        $initials = strtoupper(substr((string)$emp['first_name'], 0, 1) . substr((string)$emp['last_name'], 0, 1));
        $ws = (string)($emp['work_status'] ?? 'Off Duty');
        $badgeClass = match ($ws) {
            'Free' => 'ok',
            'Busy' => 'warn',
            'Inactive' => 'err',
            default => 'secondary',
        };
      ?>
        <div class="vet-employee-duty-card">
          <div style="width: 44px; height: 44px; border-radius: 50%; background: #e0f2fe; color: #0369a1; display: flex; align-items: center; justify-content: center; font-weight: 700; font-size: 1rem; flex-shrink: 0;" aria-hidden="true">
            <?= e($initials) ?>
          </div>
          <div style="flex: 1; min-width: 0;">
            <strong style="display: block; font-size: 0.95rem; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; color: var(--ink);">
              <?= e($emp['first_name'] . ' ' . $emp['last_name']) ?>
            </strong>
            <span class="caption" style="display: block; color: var(--muted); margin-bottom: 0.25rem;">
              <?= e($emp['display_position']) ?>
            </span>
            <span class="status <?= $badgeClass ?>">
              <?= e($ws) ?>
            </span>
          </div>
        </div>
      <?php endforeach; ?>
    </div>
  <?php endif; ?>
</section>

