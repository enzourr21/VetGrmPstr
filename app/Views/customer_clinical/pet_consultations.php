<?php
/** @var array $pet */
/** @var array $consultations */
/** @var array $settings */
use App\Services\VetClinicalSettingsService;

$tz = (string)($settings['timezone'] ?? 'Asia/Manila');
$friendlyStatus = static function (array $c): array {
    $st = (string)$c['record_status'];
    if (in_array($st, ['FINALIZED', 'REVISED'], true)) {
        return !empty($c['has_post_finalization_addendum'])
            ? ['Finalized · Addendum Added', 'vc-badge-ok']
            : ['Finalized', 'vc-badge-ok'];
    }
    return match ($st) {
        'AWAITING_TEST_RESULTS' => ['Awaiting Lab Results', 'vc-badge-warn'],
        'CLOSED_INCOMPLETE' => ['Closed — Incomplete', 'vc-badge-danger'],
        default => ['In Progress', 'vc-badge-info'],
    };
};
?>
<link rel="stylesheet" href="/assets/css/vetclinic_clinical.css">
<section class="vc-shell">
  <header class="vc-head">
    <div>
      <a href="/pets" class="vc-muted" style="text-decoration:none;">&larr; Back to My Pets</a>
      <h1 style="margin-top:0.35rem;"><?= e($pet['pet_name']) ?> — Medical History</h1>
      <p class="vc-muted">
        <?= e($pet['species']) ?><?= !empty($pet['breed']) ? ' · ' . e($pet['breed']) : '' ?> · <?= e(ucfirst((string)$pet['sex'])) ?>
      </p>
    </div>
  </header>

  <article class="vc-card">
    <?php if ($consultations === []): ?>
      <p class="vc-empty">No veterinary clinic consultations recorded for <?= e($pet['pet_name']) ?> yet.</p>
    <?php else: ?>
      <div class="vc-table-wrap">
        <table class="vc-table">
          <thead>
            <tr>
              <th>Consultation</th>
              <th>Date (<?= e($tz) ?>)</th>
              <th>Status</th>
              <th>Attending Veterinarian</th>
              <th>Action</th>
            </tr>
          </thead>
          <tbody>
            <?php foreach ($consultations as $c):
              [$label, $badgeCls] = $friendlyStatus($c);
              $recId = (int)$c['medical_record_id'];
            ?>
              <tr>
                <td>
                  <strong><?= e($c['record_number']) ?></strong>
                  <?php if ((int)$c['encounter_count'] > 1): ?>
                    <div class="vc-muted"><?= (int)$c['encounter_count'] ?> visit sessions</div>
                  <?php endif; ?>
                </td>
                <td><?= e(VetClinicalSettingsService::formatForClinic((string)$c['header_display_at'], $tz)) ?></td>
                <td><span class="vc-badge <?= $badgeCls ?>"><?= e($label) ?></span></td>
                <td><?= e($c['attending_name'] ?: 'Veterinary Clinic Team') ?></td>
                <td>
                  <a href="/customer/consultations/<?= $recId ?>" class="vc-btn vc-btn-secondary vc-btn-sm">View Consultation</a>
                </td>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    <?php endif; ?>
  </article>
</section>
