<?php
/** @var array $staff */
/** @var array $queue */
/** @var array $settings */
use App\Core\CSRF;
use App\Services\VetClinicalSettingsService;
require __DIR__ . '/_nav.php';

$tz = (string)($settings['timezone'] ?? 'Asia/Manila');
$records = $queue['records'] ?? [];
$daysThreshold = (int)($queue['threshold_days'] ?? 14);
$nowTs = time();
?>
<section class="vet-shell vc-shell" data-vet-workspace>
  <header class="vet-page-head">
    <div class="vet-page-head-main">
      <p class="vet-eyebrow">Veterinary Clinic · Clinical Follow-Up</p>
      <h1>Pending Follow-Up Queue</h1>
      <p class="vet-subtitle">
        Consultations in <strong>Awaiting Test Results</strong> older than <strong><?= $daysThreshold ?> days</strong>
        (cutoff: <?= e(VetClinicalSettingsService::formatForClinic((string)$queue['cutoff_utc'], $tz)) ?>).
      </p>
    </div>
  </header>

  <article class="vet-panel">
    <?php if ($records === []): ?>
      <p class="vc-empty">No overdue consultations in the Pending Follow-Up queue.</p>
    <?php else: ?>
      <div class="vc-table-wrap">
        <table class="vc-table">
          <thead>
            <tr>
              <th>Record</th>
              <th>Patient &amp; Owner</th>
              <th>Started (<?= e($tz) ?>)</th>
              <th>Days Waiting</th>
              <th>Pending Tests</th>
              <th>Actions</th>
            </tr>
          </thead>
          <tbody>
            <?php foreach ($records as $rec):
              $startedTs = strtotime((string)$rec['encounter_started_at'] . ' UTC') ?: $nowTs;
              $daysWaiting = max(0, (int)floor(($nowTs - $startedTs) / 86400));
              $recId = (int)$rec['medical_record_id'];
            ?>
              <tr>
                <td>
                  <strong><?= e($rec['record_number']) ?></strong>
                  <div class="vc-badge vc-badge-warn">Awaiting Results</div>
                </td>
                <td>
                  <strong><?= e($rec['pet_name']) ?></strong> <span class="vc-muted">(<?= e($rec['species']) ?>)</span><br>
                  <span class="vc-muted"><?= e($rec['owner_name']) ?><?= !empty($rec['owner_phone']) ? ' · ' . e($rec['owner_phone']) : '' ?></span>
                </td>
                <td><?= e(VetClinicalSettingsService::formatForClinic((string)$rec['header_display_at'], $tz)) ?></td>
                <td><strong><?= $daysWaiting ?>d</strong></td>
                <td><?= (int)$rec['pending_test_count'] ?></td>
                <td class="vc-row-actions">
                  <a href="/vet/clinical/consultations/<?= $recId ?>" class="vc-btn vc-btn-secondary vc-btn-sm">Open Consultation</a>
                  <?php if (!empty($staff['is_vet'])): ?>
                    <details class="vc-inline-details">
                      <summary class="vc-btn vc-btn-danger vc-btn-sm">Close — Incomplete</summary>
                      <form method="post" action="/vet/clinical/consultations/<?= $recId ?>/close-incomplete" class="vc-inline-popover">
                        <?= CSRF::field() ?>
                        <input type="hidden" name="redirect_to" value="/vet/clinical/pending-followup">
                        <label for="close-reason-<?= $recId ?>">Mandatory Closure Reason *</label>
                        <textarea id="close-reason-<?= $recId ?>" name="closed_incomplete_reason" rows="2" required placeholder="e.g. Lost to follow-up after 3 outreach attempts"></textarea>
                        <button type="submit" class="vc-btn vc-btn-danger vc-btn-sm">Confirm Close Incomplete</button>
                      </form>
                    </details>
                  <?php endif; ?>
                </td>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    <?php endif; ?>
  </article>
</section>
