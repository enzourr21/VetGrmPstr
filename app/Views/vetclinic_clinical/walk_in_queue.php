<?php
/** @var array $staff */
/** @var array $queue */
/** @var array $settings */
use App\Core\CSRF;
require __DIR__ . '/_nav.php';

$canClaim = !empty($staff['is_nurse']) || !empty($staff['is_vet']);
$isAssistantOnly = !empty($staff['is_assistant']) && !$canClaim;
?>
<section class="vet-shell vc-shell" data-vet-workspace>
  <header class="vet-page-head">
    <div class="vet-page-head-main">
      <p class="vet-eyebrow">Veterinary Clinic · Walk-In Arrivals</p>
      <h1>Walk-in Queue <span class="vc-badge <?= count($queue) > 0 ? 'vc-badge-warn' : '' ?>"><?= count($queue) ?> waiting</span></h1>
      <p class="vet-subtitle">Unclaimed Unit-2 walk-in arrivals ordered by arrival time (longest waiting first). Claiming a walk-in stamps the actual consultation start time and opens the consultation chart immediately.</p>
    </div>
  </header>

  <?php if ($queue === []): ?>
    <article class="vc-card">
      <p class="vc-empty">No walk-in patients are currently waiting in the queue.</p>
    </article>
  <?php else: ?>
    <div style="display: flex; flex-direction: column; gap: 1rem;">
      <?php foreach ($queue as $wi): ?>
        <article class="vc-card">
          <div style="display: flex; justify-content: space-between; align-items: flex-start; flex-wrap: wrap; gap: 0.75rem;">
            <div>
              <div style="display: flex; align-items: center; gap: 0.5rem; flex-wrap: wrap;">
                <strong style="font-size: 1.05rem;">Walk-in #<?= (int)$wi['appointment_id'] ?></strong>
                <span class="vc-badge vc-badge-warn"><?= e($wi['queue_status_label']) ?></span>
                <?php if (!empty($wi['is_guest'])): ?>
                  <span class="vc-badge">Guest Walk-in</span>
                <?php endif; ?>
              </div>
              <div class="vc-muted" style="margin-top: 0.25rem;">
                Arrived <?= e($wi['arrived_at_formatted']) ?> (<?= e($wi['timezone']) ?>) · <strong><?= e($wi['wait_label']) ?></strong>
              </div>
            </div>

            <?php
              $wiIntakeStarted = !empty($wi['intake_started']);
              $wiRecId = (int)($wi['medical_record_id'] ?? 0);
            ?>
            <?php if ($canClaim): ?>
              <button type="button"
                      class="vc-btn vc-btn-primary"
                      data-vet-claim-walkin-modal
                      data-appt-id="<?= (int)$wi['appointment_id'] ?>">Claim Attending Clinician</button>
            <?php elseif ($isAssistantOnly): ?>
              <?php if ($wiIntakeStarted && $wiRecId > 0): ?>
                <a href="/vet/clinical/consultations/<?= $wiRecId ?>" class="vc-btn vc-btn-secondary">Continue Intake</a>
              <?php else: ?>
                <form method="post" action="/vet/clinical/walk-ins/<?= (int)$wi['appointment_id'] ?>/start-intake">
                  <?= CSRF::field() ?>
                  <button type="submit" class="vc-btn vc-btn-primary">Start Intake</button>
                </form>
              <?php endif; ?>
            <?php else: ?>
              <a href="/vetclinic/receptionist/appointments?tab=walkins" class="vc-btn vc-btn-secondary">Manage at Reception Desk</a>
            <?php endif; ?>
          </div>

          <div style="display: grid; grid-template-columns: repeat(auto-fit, minmax(220px, 1fr)); gap: 1rem; margin-top: 0.9rem; padding-top: 0.85rem; border-top: 1px solid var(--line, #e5e7eb);">
            <div>
              <div class="vc-muted" style="font-size: 0.78rem; text-transform: uppercase; font-weight: 700;">Patient(s)</div>
              <?php foreach ($wi['pets'] as $pt): ?>
                <div style="font-weight: 600; margin-top: 0.2rem;">🐾 <?= e($pt['display']) ?></div>
              <?php endforeach; ?>
            </div>

            <div>
              <div class="vc-muted" style="font-size: 0.78rem; text-transform: uppercase; font-weight: 700;">Owner</div>
              <div style="font-weight: 600; margin-top: 0.2rem;"><?= e($wi['owner_name']) ?></div>
              <?php if (!empty($wi['owner_phone'])): ?>
                <div class="vc-muted"><?= e($wi['owner_phone']) ?></div>
              <?php endif; ?>
            </div>

            <div>
              <div class="vc-muted" style="font-size: 0.78rem; text-transform: uppercase; font-weight: 700;">Chief Complaint / Reason for Visit</div>
              <div style="margin-top: 0.2rem; white-space: pre-line;"><?= e($wi['chief_complaint'] !== '' ? $wi['chief_complaint'] : '—') ?></div>
            </div>
          </div>

          <?php if (!empty($wi['receptionist_notes'])): ?>
            <div class="vc-muted" style="margin-top: 0.75rem; font-size: 0.86rem;">
              <strong>Receptionist Notes:</strong> <?= e($wi['receptionist_notes']) ?>
            </div>
          <?php endif; ?>
        </article>
      <?php endforeach; ?>
    </div>
  <?php endif; ?>
  <?php if ($canClaim): ?>
    <?php require dirname(__DIR__) . '/vetclinic_vet/_start_consultation_modal.php'; ?>
  <?php endif; ?>
</section>
