<?php
/** @var array $vet */
/** @var array $overview */
/** @var array $walkInQueue */
use App\Core\CSRF;
use App\Services\VeterinarianClinicalService;

$counts = $overview['counts'];
$todayAppts = $overview['today_appointments'];
$attention = $overview['attention_patients'];
$inProgress = $overview['in_progress_records'];
$pendingDiag = $overview['pending_diagnostics'];
$recentActivity = $overview['recent_activity'];
$walkInList = $walkInQueue ?? [];
$isOversight = !empty($vet['is_oversight']);
$isVet = !empty($vet['is_vet']);
$isNurse = !empty($vet['is_nurse']);
$isAssistant = !empty($vet['is_assistant']);
$myEmpId = (int)($vet['employee_id'] ?? 0);
$pendingDiagCount = (int)$counts['pending_diagnostics'];
?>
<section class="vet-shell vet-overview-shell" data-vet-workspace>
  <!-- Page Header -->
  <header class="vet-ov-head" data-vet-stagger>
    <div class="vet-ov-head-main">
      <h1>Clinical Overview</h1>
    </div>

    <?php if (!$isOversight && !$isAssistant): ?>
      <div class="vet-ov-actions" style="display:flex;gap:0.5rem;flex-wrap:wrap;">
        <a href="/vetclinic/vet/appointments" class="vet-btn vet-btn-primary">
          <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><line x1="12" y1="5" x2="12" y2="19"></line><line x1="5" y1="12" x2="19" y2="12"></line></svg>
          <span>Appointments</span>
        </a>
        <a href="/vetclinic/vet/appointments?view=walkins" class="vet-btn vet-btn-secondary">Walk-in Queue (<?= count($walkInList) ?>)</a>
      </div>
    <?php elseif ($isAssistant): ?>
      <div class="vet-ov-actions" style="display:flex;gap:0.5rem;flex-wrap:wrap;">
        <a href="/vetclinic/vet/appointments?view=walkins" class="vet-btn vet-btn-primary">Walk-in Queue (<?= count($walkInList) ?>)</a>
      </div>
    <?php endif; ?>
  </header>

  <!-- Summary Metrics -->
  <nav class="vet-ov-metrics <?= $isAssistant ? 'vet-ov-metrics-3' : '' ?>" aria-label="Clinical workload summary" data-vet-stagger>
    <?php if ($isAssistant): ?>
      <a href="/vetclinic/vet/appointments?range=today" class="vet-ov-metric">
        <span class="vet-ov-metric-label">Today's Involved Consultations</span>
        <span class="vet-ov-metric-val tabular"><?= (int)$counts['today_appointments'] ?></span>
      </a>
      <a href="/vetclinic/vet/appointments?range=today&amp;status=Confirmed" class="vet-ov-metric">
        <span class="vet-ov-metric-label">Awaiting Check-In</span>
        <span class="vet-ov-metric-val tabular"><?= (int)($counts['awaiting_check_in'] ?? 0) ?></span>
      </a>
      <a href="/vetclinic/vet/appointments?range=today&amp;status=In+Progress" class="vet-ov-metric <?= ((int)($counts['active_or_checked_in'] ?? 0)) > 0 ? 'is-alert' : '' ?>">
        <span class="vet-ov-metric-label">Active / Checked-In</span>
        <span class="vet-ov-metric-val tabular"><?= (int)($counts['active_or_checked_in'] ?? 0) ?></span>
      </a>
    <?php else: ?>
      <a href="/vetclinic/vet/appointments?range=today" class="vet-ov-metric">
        <span class="vet-ov-metric-label">Today's Consultations</span>
        <span class="vet-ov-metric-val tabular"><?= (int)$counts['today_appointments'] ?></span>
      </a>
      <a href="/vetclinic/vet/appointments?view=walkins" class="vet-ov-metric <?= count($walkInList) > 0 ? 'is-alert' : '' ?>">
        <span class="vet-ov-metric-label">Walk-in Queue</span>
        <span class="vet-ov-metric-val tabular"><?= count($walkInList) ?></span>
      </a>
      <a href="/vetclinic/vet/medical-records?status=IN_PROGRESS" class="vet-ov-metric">
        <span class="vet-ov-metric-label">In-Progress Charts</span>
        <span class="vet-ov-metric-val tabular"><?= (int)$counts['in_progress_records'] ?></span>
      </a>
      <a href="/vetclinic/vet/diagnostics?status=PENDING_ALL" class="vet-ov-metric <?= $pendingDiagCount > 0 ? 'is-alert' : '' ?>">
        <span class="vet-ov-metric-label">Pending Diagnostics</span>
        <span class="vet-ov-metric-val tabular"><?= $pendingDiagCount ?></span>
      </a>
    <?php endif; ?>
  </nav>

  <?php if ($walkInList !== []): ?>
    <!-- Unassigned Walk-in Queue (Waiting + Intake Started · Needs Clinician) -->
    <section class="vet-ov-card" data-vet-stagger aria-labelledby="ov-walkins-title" style="margin-bottom: 1.25rem;">
      <div class="vet-ov-card-head">
        <div class="vet-ov-card-title-wrap">
          <h2 id="ov-walkins-title">Walk-in Queue</h2>
          <span class="vet-ov-count is-urgent tabular"><?= count($walkInList) ?></span>
        </div>
        <a href="/vetclinic/vet/appointments?view=walkins" class="vet-link-action">View full queue &rarr;</a>
      </div>
      <div class="vet-ov-list" role="list">
        <?php foreach (array_slice($walkInList, 0, 5) as $wi):
          $wiIntakeStarted = !empty($wi['intake_started']);
          $wiRecId = (int)($wi['medical_record_id'] ?? 0);
        ?>
          <article class="vet-ov-row" role="listitem">
            <div class="vet-ov-time">
              <span class="vet-time-main tabular"><?= e($wi['arrived_time_short']) ?></span>
              <span class="vet-time-dur tabular"><?= e($wi['wait_label']) ?></span>
            </div>
            <div class="vet-row-body">
              <div class="vet-row-top">
                <span class="vet-row-title">Walk-in #<?= (int)$wi['appointment_id'] ?> · <?= e($wi['pets_summary']) ?></span>
                <span class="vet-status <?= $wiIntakeStarted ? 'vet-status-appt-in-progress' : 'vet-status-appt-pending' ?>">
                  <?= e($wi['queue_status_label']) ?>
                </span>
              </div>
              <p class="vet-row-meta">
                <?= e($wi['owner_name']) ?><?= !empty($wi['chief_complaint']) ? ' · ' . e($wi['chief_complaint']) : '' ?>
              </p>
            </div>
            <div class="vet-row-actions">
              <?php if ($isAssistant): ?>
                <?php if ($wiIntakeStarted && $wiRecId > 0): ?>
                  <a href="/vet/clinical/consultations/<?= $wiRecId ?>" class="vet-btn vet-btn-secondary vet-btn-sm">Continue Intake</a>
                <?php else: ?>
                  <form method="post" action="/vet/clinical/walk-ins/<?= (int)$wi['appointment_id'] ?>/start-intake" style="display:inline;">
                    <?= CSRF::field() ?>
                    <button type="submit" class="vet-btn vet-btn-primary vet-btn-sm">Start Intake</button>
                  </form>
                <?php endif; ?>
              <?php else: ?>
                <button type="button"
                        class="vet-btn vet-btn-primary vet-btn-sm"
                        data-vet-claim-walkin-modal
                        data-appt-id="<?= (int)$wi['appointment_id'] ?>">Claim Attending Clinician</button>
              <?php endif; ?>
            </div>
          </article>
        <?php endforeach; ?>
      </div>
    </section>
  <?php endif; ?>

  <!-- Band 1: 1. Today's Consultations + 2. Open Active Chart (Assistant) / Patients Requiring Attention (Vet/Nurse) -->
  <div class="vet-ov-band <?= $isAssistant ? 'vet-ov-band-assistant' : '' ?>">
    <section class="vet-ov-card" data-vet-stagger aria-labelledby="ov-consultations-title">
      <div class="vet-ov-card-head">
        <div class="vet-ov-card-title-wrap">
          <h2 id="ov-consultations-title"><?= $isAssistant ? "Today's Consultations" : "Today's Assigned Consultations" ?></h2>
          <?php if ($todayAppts !== []): ?>
            <span class="vet-ov-count tabular"><?= count($todayAppts) ?></span>
          <?php endif; ?>
        </div>
        <a href="/vetclinic/vet/appointments" class="vet-link-action"><?= $isAssistant ? 'My appointments' : 'Full schedule' ?> &rarr;</a>
      </div>

      <?php if ($todayAppts === []): ?>
        <p class="vet-empty-plain">
          <?= $isAssistant
            ? 'No consultations joined today. Enter an Appointment ID in Open Active Chart or start a walk-in intake to see it here.'
            : 'No consultations assigned today.' ?>
        </p>
      <?php else: ?>
        <div class="vet-ov-list" role="list">
          <?php foreach ($todayAppts as $appt):
            $st = (string)$appt['status_name'];
            $stSlug = strtolower(str_replace(' ', '-', $st));
            $recId = (int)($appt['medical_record_id'] ?? 0);
            $firstPetId = !empty($appt['pets'][0]['pet_id']) ? (int)$appt['pets'][0]['pet_id'] : 0;
          ?>
            <article class="vet-ov-row" role="listitem">
              <div class="vet-ov-time">
                <span class="vet-time-main tabular"><?= e($appt['formatted_time']) ?></span>
                <span class="vet-time-dur tabular"><?= (int)$appt['duration_minutes'] ?>m</span>
              </div>
              <div class="vet-row-body">
                <div class="vet-row-top">
                  <a href="/vetclinic/vet/appointments/<?= (int)$appt['appointment_id'] ?>" class="vet-row-title">
                    <?php if ($isAssistant): ?>
                      <span class="vet-code tabular">#<?= (int)$appt['appointment_id'] ?></span>
                    <?php endif; ?>
                    <span><?= e($appt['pet_summary']) ?></span>
                  </a>
                  <span class="vet-status vet-status-appt-<?= e($stSlug) ?>"><?= e($st) ?></span>
                </div>
                <p class="vet-row-meta">
                  <?= e($appt['customer_name']) ?> · <?= e($appt['services_summary']) ?>
                </p>
              </div>
              <div class="vet-row-actions">
                <?php
                  $apptPetCount = count($appt['pets'] ?? []);
                  $attEmpId = (int)($appt['attending_employee_id'] ?? 0);
                  $canStartSt = in_array($st, ['Checked-In', 'In Progress'], true);
                  $canOneClickStart = ($canStartSt && $recId === 0 && $apptPetCount === 1 && $firstPetId > 0 && empty($openConsultationPetIds[$firstPetId]) && !$isOversight);
                ?>
                <?php if ($st === 'Confirmed' && !$isOversight): ?>
                  <form method="post" action="/vetclinic/vet/appointments/<?= (int)$appt['appointment_id'] ?>/check-in" style="display:inline;">
                    <?= \App\Core\CSRF::field() ?>
                    <input type="hidden" name="return_to" value="/vetclinic/vet/overview">
                    <button type="submit" class="vet-btn vet-btn-primary vet-btn-sm">Check In</button>
                  </form>
                <?php elseif ($isAssistant): ?>
                  <?php if ($recId > 0 && $canStartSt): ?>
                    <a href="/vet/clinical/consultations/<?= $recId ?>" class="vet-btn vet-btn-primary vet-btn-sm">Open Chart</a>
                  <?php else: ?>
                    <a href="/vetclinic/vet/appointments/<?= (int)$appt['appointment_id'] ?>" class="vet-btn vet-btn-secondary vet-btn-sm">Inspect</a>
                  <?php endif; ?>
                <?php elseif ($recId > 0 && $apptPetCount <= 1): ?>
                  <?php if ($attEmpId > 0 && $myEmpId > 0 && $attEmpId !== $myEmpId): ?>
                    <a href="/vet/clinical/consultations/<?= $recId ?>" class="vet-btn vet-btn-secondary vet-btn-sm">Join</a>
                  <?php else: ?>
                    <a href="/vet/clinical/consultations/<?= $recId ?>" class="vet-btn vet-btn-secondary vet-btn-sm">Open Chart</a>
                  <?php endif; ?>
                <?php elseif ($canOneClickStart): ?>
                  <button type="button"
                          class="vet-btn vet-btn-primary vet-btn-sm"
                          data-vet-start-modal
                          data-appt-id="<?= (int)$appt['appointment_id'] ?>"
                          data-pet-id="<?= $firstPetId ?>">Start</button>
                <?php elseif ($firstPetId > 0): ?>
                  <a href="/vetclinic/vet/appointments/<?= (int)$appt['appointment_id'] ?>" class="vet-btn vet-btn-primary vet-btn-sm">Open Appointment</a>
                <?php else: ?>
                  <a href="/vetclinic/vet/appointments/<?= (int)$appt['appointment_id'] ?>" class="vet-btn vet-btn-secondary vet-btn-sm">Inspect</a>
                <?php endif; ?>
              </div>
            </article>
          <?php endforeach; ?>
        </div>
      <?php endif; ?>
    </section>

    <?php if ($isAssistant): ?>
    <!-- Vet Assistant Right Column: ID-only Open Active Chart Lookup -->
    <section class="vet-ov-card" data-vet-stagger aria-labelledby="ov-open-active-chart-title">
      <div class="vet-ov-card-head">
        <div class="vet-ov-card-title-wrap">
          <h2 id="ov-open-active-chart-title">Open Active Chart</h2>
        </div>
      </div>
      <form method="post" action="/vetclinic/vet/open-active-chart" style="display:flex;flex-direction:column;gap:0.65rem;">
        <?= CSRF::field() ?>
        <input type="hidden" name="return_to" value="/vetclinic/vet/overview">
        <input type="text" name="appointment_id" inputmode="numeric" pattern="[0-9# ]+" required placeholder="Enter Appointment ID (e.g., 104)" aria-label="Appointment ID" style="width: 100%;">
        <button type="submit" class="vet-btn vet-btn-primary" style="width: 100%; justify-content: center;">Open Active Chart</button>
      </form>
    </section>
    <?php else: ?>
    <section class="vet-ov-card <?= $attention !== [] ? 'is-attention-active' : '' ?>" data-vet-stagger aria-labelledby="ov-attention-title">
      <div class="vet-ov-card-head">
        <div class="vet-ov-card-title-wrap">
          <h2 id="ov-attention-title">Patients Requiring Attention</h2>
          <?php if ($attention !== []): ?>
            <span class="vet-ov-count is-urgent tabular"><?= count($attention) ?></span>
          <?php endif; ?>
        </div>
      </div>

      <?php if ($attention === []): ?>
        <p class="vet-empty-plain">No patients requiring attention.</p>
      <?php else: ?>
        <div class="vet-ov-list" role="list">
          <?php foreach ($attention as $item): ?>
            <div class="vet-ov-attention-row is-<?= e($item['priority']) ?>" role="listitem">
              <div class="vet-row-body">
                <div class="vet-row-top">
                  <span class="vet-row-title"><?= e($item['pet_name']) ?></span>
                  <?php if (!empty($item['record_number'])): ?>
                    <span class="vet-code tabular"><?= e($item['record_number']) ?></span>
                  <?php endif; ?>
                </div>
                <p class="vet-ov-attention-reason"><?= e($item['reason']) ?></p>
                <p class="vet-row-meta"><?= e($item['owner_name']) ?></p>
              </div>
              <a href="<?= e($item['url']) ?>" class="vet-btn vet-btn-secondary vet-btn-sm"><?= e($item['action_label']) ?></a>
            </div>
          <?php endforeach; ?>
        </div>
      <?php endif; ?>
    </section>
    <?php endif; ?>
  </div>

  <?php if (!$isAssistant): ?>
  <!-- Band 2: 3. Open Medical Records (Full Width) -->
  <div class="vet-ov-band" style="grid-template-columns: 1fr;">
    <section class="vet-ov-card" data-vet-stagger aria-labelledby="ov-records-title">
      <div class="vet-ov-card-head">
        <div class="vet-ov-card-title-wrap">
          <h2 id="ov-records-title">Open Medical Records</h2>
          <?php if ($inProgress !== []): ?>
            <span class="vet-ov-count tabular"><?= count($inProgress) ?></span>
          <?php endif; ?>
        </div>
        <a href="/vetclinic/vet/medical-records" class="vet-link-action">All records &rarr;</a>
      </div>

      <?php if ($inProgress === []): ?>
        <p class="vet-empty-plain">No open medical records.</p>
      <?php else: ?>
        <div class="vet-ov-list" role="list">
          <?php foreach ($inProgress as $rec):
            $recAttId = (int)($rec['attending_employee_id'] ?? 0);
            $recIsUnassignedWalkIn = ($recAttId === 0 && empty($rec['walk_in_claimed_at']) && !empty($rec['is_walk_in']) && !empty($rec['appointment_id']));
            $recIsColleague = ($recAttId > 0 && $myEmpId > 0 && $recAttId !== $myEmpId);
          ?>
            <article class="vet-ov-row" role="listitem">
              <div class="vet-row-body">
                <div class="vet-row-top">
                  <a href="/vet/clinical/consultations/<?= (int)$rec['medical_record_id'] ?>" class="vet-row-title">
                    <span class="vet-code tabular"><?= e($rec['record_number']) ?></span>
                    <span><?= e($rec['pet_name']) ?></span>
                  </a>
                  <?php if ($recIsUnassignedWalkIn): ?>
                    <span class="vet-status vet-status-appt-pending">Intake Started · Needs Clinician</span>
                  <?php else: ?>
                    <span class="vet-status vet-status-<?= strtolower((string)$rec['record_status']) ?>">
                      <?= e(VeterinarianClinicalService::statusLabel((string)$rec['record_status'])) ?>
                    </span>
                  <?php endif; ?>
                </div>
                <p class="vet-row-meta">
                  <?= e($rec['species']) ?><?= !empty($rec['breed']) ? ' · ' . e($rec['breed']) : '' ?>
                  · <?= e($rec['owner_name']) ?>
                  <?php if (!empty($rec['attending_name'])): ?>
                    · Attending: <?= e($rec['attending_name']) ?>
                  <?php endif; ?>
                  <?php if (!empty($rec['chief_complaint'])): ?>
                    · <?= e($rec['chief_complaint']) ?>
                  <?php endif; ?>
                </p>
              </div>
              <div class="vet-row-actions">
                <?php if ($recIsUnassignedWalkIn): ?>
                  <button type="button"
                          class="vet-btn vet-btn-primary vet-btn-sm"
                          data-vet-claim-walkin-modal
                          data-appt-id="<?= (int)$rec['appointment_id'] ?>">Claim Attending Clinician</button>
                <?php elseif ($recIsColleague): ?>
                  <a href="/vet/clinical/consultations/<?= (int)$rec['medical_record_id'] ?>" class="vet-btn vet-btn-secondary vet-btn-sm">Join</a>
                <?php else: ?>
                  <a href="/vet/clinical/consultations/<?= (int)$rec['medical_record_id'] ?>" class="vet-btn vet-btn-secondary vet-btn-sm">Continue</a>
                <?php endif; ?>
              </div>
            </article>
          <?php endforeach; ?>
        </div>
      <?php endif; ?>
    </section>
  </div>

  <!-- 5. Recent Clinical Activity -->
  <section class="vet-ov-activity" data-vet-stagger aria-labelledby="ov-activity-title">
    <div class="vet-ov-activity-head">
      <h2 id="ov-activity-title">Recent Clinical Activity</h2>
    </div>

    <?php if ($recentActivity === []): ?>
      <p class="vet-ov-activity-empty">No recent activity.</p>
    <?php else: ?>
      <ol class="vet-ov-activity-list">
        <?php foreach ($recentActivity as $act):
          $targetUrl = !empty($act['target_url']) ? (string)$act['target_url'] : null;
        ?>
          <li class="vet-ov-activity-row">
            <time class="vet-ov-activity-time tabular" datetime="<?= e((string)$act['created_at']) ?>">
              <?= e(date('M j, g:i A', strtotime((string)$act['created_at']))) ?>
            </time>
            <span class="vet-ov-activity-desc">
              <?php if ($targetUrl !== null): ?>
                <a href="<?= e($targetUrl) ?>" class="vet-ov-activity-link"><?= e($act['summary']) ?></a>
              <?php else: ?>
                <?= e($act['summary']) ?>
              <?php endif; ?>
            </span>
            <span class="vet-ov-activity-actor"><?= e($act['actor_name']) ?></span>
          </li>
        <?php endforeach; ?>
      </ol>
    <?php endif; ?>
  </section>
  <?php endif; ?>
  <?php if (!$isAssistant): ?>
    <?php require __DIR__ . '/_start_consultation_modal.php'; ?>
  <?php endif; ?>
</section>
