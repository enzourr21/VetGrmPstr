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
      <p class="vet-eyebrow">Veterinary Clinic · Schedule &amp; Queue</p>
      <h1>Appointments</h1>
      <p class="vet-subtitle">View confirmed clinic appointments, start consultations, and manage your active schedule.</p>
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

  <section class="vet-panel" data-vet-stagger>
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
                    <a href="/vetclinic/vet/appointments/<?= (int)$a['appointment_id'] ?>" class="vet-btn vet-btn-secondary vet-btn-sm">Inspect</a>
                    <?php if (!$isAssistant): ?>
                      <?php
                        $petCount = count($a['pets'] ?? []);
                        $attEmpId = (int)($a['attending_employee_id'] ?? 0);
                        $canOneClickStart = ($recId === 0 && $petCount === 1 && $firstPetId > 0 && empty($openPetMap[$firstPetId]) && empty($vet['is_oversight']));
                      ?>
                      <?php if ($recId > 0 && $petCount <= 1): ?>
                        <?php if ($attEmpId > 0 && $myEmpId > 0 && $attEmpId !== $myEmpId): ?>
                          <a href="/vet/clinical/consultations/<?= $recId ?>" class="vet-btn vet-btn-primary vet-btn-sm">Join Consultation</a>
                        <?php else: ?>
                          <a href="/vet/clinical/consultations/<?= $recId ?>" class="vet-btn vet-btn-primary vet-btn-sm">Open Chart</a>
                        <?php endif; ?>
                      <?php elseif ($canOneClickStart): ?>
                        <form method="post" action="/vet/clinical/consultations/start" style="display:inline;">
                          <?= CSRF::field() ?>
                          <input type="hidden" name="appointment_id" value="<?= (int)$a['appointment_id'] ?>">
                          <input type="hidden" name="pet_id" value="<?= $firstPetId ?>">
                          <button type="submit" class="vet-btn vet-btn-primary vet-btn-sm">Start Consultation</button>
                        </form>
                      <?php elseif ($firstPetId > 0): ?>
                        <a href="/vet/clinical/check-in?appointment_id=<?= (int)$a['appointment_id'] ?><?= $petCount === 1 ? '&amp;pet_id=' . $firstPetId : '' ?>" class="vet-btn vet-btn-primary vet-btn-sm">Start Consultation</a>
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
    <?php endif; ?>
  </section>
</section>
