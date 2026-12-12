<?php
/** @var array $vet */
/** @var array $overview */
use App\Services\VeterinarianClinicalService;

$counts = $overview['counts'];
$todayAppts = $overview['today_appointments'];
$attention = $overview['attention_patients'];
$inProgress = $overview['in_progress_records'];
$pendingDiag = $overview['pending_diagnostics'];
$recentActivity = $overview['recent_activity'];
$isOversight = !empty($vet['is_oversight']);
$pendingDiagCount = (int)$counts['pending_diagnostics'];
?>
<section class="vet-shell vet-overview-shell" data-vet-workspace>
  <!-- Page Header -->
  <header class="vet-ov-head" data-vet-stagger>
    <div class="vet-ov-head-main">
      <h1>Clinical Overview</h1>
      <div class="vet-ov-identity">
        <?php if ($isOversight): ?>
          <span class="vet-ov-oversight" title="Viewing the Veterinarian Workspace with administrator oversight">
            <span class="vet-ov-oversight-dot" aria-hidden="true"></span>
            <span>Oversight view</span>
          </span>
          <span class="vet-ov-sep" aria-hidden="true">·</span>
          <span><?= e($vet['vet_name']) ?></span>
        <?php else: ?>
          <span class="vet-ov-clinician"><?= e($vet['vet_name']) ?></span>
          <?php if (!empty($vet['vet_title'])): ?>
            <span class="vet-ov-sep" aria-hidden="true">·</span>
            <span><?= e($vet['vet_title']) ?></span>
          <?php endif; ?>
        <?php endif; ?>
      </div>
    </div>

    <?php if (!$isOversight): ?>
      <div class="vet-ov-actions" style="display:flex;gap:0.5rem;flex-wrap:wrap;">
        <a href="/vet/clinical/check-in" class="vet-btn vet-btn-secondary">Clinical Check-In</a>
        <a href="/vet/clinical/pending-followup" class="vet-btn vet-btn-secondary">Pending Follow-Up</a>
        <a href="/vetclinic/vet/medical-records/new" class="vet-btn vet-btn-primary">
          <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><line x1="12" y1="5" x2="12" y2="19"></line><line x1="5" y1="12" x2="19" y2="12"></line></svg>
          <span>New Medical Record</span>
        </a>
      </div>
    <?php endif; ?>
  </header>

  <!-- Summary Metrics -->
  <nav class="vet-ov-metrics" aria-label="Clinical workload summary" data-vet-stagger>
    <a href="/vetclinic/vet/appointments?range=today" class="vet-ov-metric">
      <span class="vet-ov-metric-label">Today's Consultations</span>
      <span class="vet-ov-metric-val tabular"><?= (int)$counts['today_appointments'] ?></span>
    </a>
    <a href="/vetclinic/vet/medical-records?status=IN_PROGRESS" class="vet-ov-metric">
      <span class="vet-ov-metric-label">In-Progress Charts</span>
      <span class="vet-ov-metric-val tabular"><?= (int)$counts['in_progress_records'] ?></span>
    </a>
    <a href="/vetclinic/vet/diagnostics?status=PENDING_ALL" class="vet-ov-metric <?= $pendingDiagCount > 0 ? 'is-alert' : '' ?>">
      <span class="vet-ov-metric-label">Pending Diagnostics</span>
      <span class="vet-ov-metric-val tabular"><?= $pendingDiagCount ?></span>
    </a>
    <a href="/vetclinic/vet/prescriptions?status=ACTIVE" class="vet-ov-metric">
      <span class="vet-ov-metric-label">Active Prescriptions</span>
      <span class="vet-ov-metric-val tabular"><?= (int)$counts['active_prescriptions'] ?></span>
    </a>
  </nav>

  <!-- Band 1: 1. Today's Assigned Consultations + 2. Patients Requiring Attention -->
  <div class="vet-ov-band">
    <section class="vet-ov-card" data-vet-stagger aria-labelledby="ov-consultations-title">
      <div class="vet-ov-card-head">
        <div class="vet-ov-card-title-wrap">
          <h2 id="ov-consultations-title">Today's Assigned Consultations</h2>
          <?php if ($todayAppts !== []): ?>
            <span class="vet-ov-count tabular"><?= count($todayAppts) ?></span>
          <?php endif; ?>
        </div>
        <a href="/vetclinic/vet/appointments" class="vet-link-action">Full schedule &rarr;</a>
      </div>

      <?php if ($todayAppts === []): ?>
        <p class="vet-empty-plain">No consultations assigned today.</p>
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
                    <?= e($appt['pet_summary']) ?>
                  </a>
                  <span class="vet-status vet-status-appt-<?= e($stSlug) ?>"><?= e($st) ?></span>
                </div>
                <p class="vet-row-meta">
                  <?= e($appt['customer_name']) ?> · <?= e($appt['services_summary']) ?>
                </p>
              </div>
              <div class="vet-row-actions">
                <?php if ($recId > 0): ?>
                  <a href="/vetclinic/vet/medical-records/<?= $recId ?>" class="vet-btn vet-btn-secondary vet-btn-sm">Open Chart</a>
                <?php elseif ($firstPetId > 0): ?>
                  <a href="/vetclinic/vet/medical-records/new?appointment_id=<?= (int)$appt['appointment_id'] ?>&amp;pet_id=<?= $firstPetId ?>" class="vet-btn vet-btn-primary vet-btn-sm">Start Chart</a>
                <?php else: ?>
                  <a href="/vetclinic/vet/appointments/<?= (int)$appt['appointment_id'] ?>" class="vet-btn vet-btn-secondary vet-btn-sm">Inspect</a>
                <?php endif; ?>
              </div>
            </article>
          <?php endforeach; ?>
        </div>
      <?php endif; ?>
    </section>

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
  </div>

  <!-- Band 2: 3. Open Medical Records + 4. Pending Diagnostic Results -->
  <div class="vet-ov-band">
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
          <?php foreach ($inProgress as $rec): ?>
            <article class="vet-ov-row" role="listitem">
              <div class="vet-row-body">
                <div class="vet-row-top">
                  <a href="/vetclinic/vet/medical-records/<?= (int)$rec['medical_record_id'] ?>" class="vet-row-title">
                    <span class="vet-code tabular"><?= e($rec['record_number']) ?></span>
                    <span><?= e($rec['pet_name']) ?></span>
                  </a>
                  <span class="vet-status vet-status-<?= strtolower((string)$rec['record_status']) ?>">
                    <?= e(VeterinarianClinicalService::statusLabel((string)$rec['record_status'])) ?>
                  </span>
                </div>
                <p class="vet-row-meta">
                  <?= e($rec['species']) ?><?= !empty($rec['breed']) ? ' · ' . e($rec['breed']) : '' ?>
                  · <?= e($rec['owner_name']) ?>
                  <?php if (!empty($rec['chief_complaint'])): ?>
                    · <?= e($rec['chief_complaint']) ?>
                  <?php endif; ?>
                </p>
              </div>
              <div class="vet-row-actions">
                <a href="/vetclinic/vet/medical-records/<?= (int)$rec['medical_record_id'] ?>" class="vet-btn vet-btn-secondary vet-btn-sm">Continue</a>
              </div>
            </article>
          <?php endforeach; ?>
        </div>
      <?php endif; ?>
    </section>

    <section class="vet-ov-card" data-vet-stagger aria-labelledby="ov-diag-title">
      <div class="vet-ov-card-head">
        <div class="vet-ov-card-title-wrap">
          <h2 id="ov-diag-title">Pending Diagnostic Results</h2>
          <?php if ($pendingDiag !== []): ?>
            <span class="vet-ov-count tabular"><?= count($pendingDiag) ?></span>
          <?php endif; ?>
        </div>
        <a href="/vetclinic/vet/diagnostics?status=PENDING_ALL" class="vet-link-action">Open queue &rarr;</a>
      </div>

      <?php if ($pendingDiag === []): ?>
        <p class="vet-empty-plain">No pending diagnostic results.</p>
      <?php else: ?>
        <div class="vet-ov-list" role="list">
          <?php foreach ($pendingDiag as $dg): ?>
            <a href="/vetclinic/vet/diagnostics?status=PENDING_ALL&amp;q=<?= urlencode((string)$dg['record_number']) ?>" class="vet-ov-diag-row" role="listitem">
              <div class="vet-row-body">
                <span class="vet-compact-title"><?= e($dg['test_name']) ?></span>
                <span class="vet-compact-sub"><?= e($dg['pet_name']) ?> · <span class="tabular"><?= e($dg['record_number']) ?></span></span>
              </div>
              <span class="vet-status vet-status-diag-<?= strtolower((string)$dg['status']) ?>">
                <?= e(VeterinarianClinicalService::statusLabel((string)$dg['status'])) ?>
              </span>
            </a>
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
</section>
