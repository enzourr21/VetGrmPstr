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
<link rel="stylesheet" href="/assets/css/vetclinic_clinical.css?v=<?= file_exists(APP_ROOT . '/public/assets/css/vetclinic_clinical.css') ? filemtime(APP_ROOT . '/public/assets/css/vetclinic_clinical.css') : time() ?>">
<section class="vc-shell">
  <header class="vc-head">
    <div>
      <a href="/pets" class="vc-muted" style="text-decoration:none;">&larr; Back to My Pets</a>
      <h1 style="margin-top:0.35rem;"><?= e($pet['pet_name']) ?> — Medical History</h1>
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
              <th class="vc-row-link-arrow-col" aria-hidden="true"></th>
            </tr>
          </thead>
          <tbody>
            <?php foreach ($consultations as $c):
              [$label, $badgeCls] = $friendlyStatus($c);
              $recId = (int)$c['medical_record_id'];
              $rowUrl = '/customer/consultations/' . $recId;
            ?>
              <tr
                class="vc-row-link"
                data-href="<?= e($rowUrl) ?>"
                tabindex="0"
                role="link"
                aria-label="Open consultation <?= e($c['record_number']) ?>"
              >
                <td>
                  <strong class="vc-row-link-title"><?= e($c['record_number']) ?></strong>
                  <?php if ((int)$c['encounter_count'] > 1): ?>
                    <div class="vc-muted"><?= (int)$c['encounter_count'] ?> visit sessions</div>
                  <?php endif; ?>
                </td>
                <td><?= e(VetClinicalSettingsService::formatForClinic((string)$c['header_display_at'], $tz)) ?></td>
                <td><span class="vc-badge <?= $badgeCls ?>"><?= e($label) ?></span></td>
                <td><?= e($c['attending_name'] ?: 'Veterinary Clinic Team') ?></td>
                <td class="vc-row-link-arrow-cell" aria-hidden="true">
                  <span class="vc-row-link-arrow">
                    <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round">
                      <line x1="5" y1="12" x2="19" y2="12"></line>
                      <polyline points="12 5 19 12 12 19"></polyline>
                    </svg>
                  </span>
                </td>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    <?php endif; ?>
  </article>
</section>

<script>
(function () {
  document.querySelectorAll('tr.vc-row-link[data-href]').forEach(function (row) {
    function openRow(ev) {
      var url = row.getAttribute('data-href');
      if (!url) return;
      if (ev && (ev.metaKey || ev.ctrlKey)) {
        window.open(url, '_blank', 'noopener');
        return;
      }
      window.location.href = url;
    }

    row.addEventListener('click', function (ev) {
      if (ev.target && ev.target.closest('a, button')) return;
      openRow(ev);
    });

    row.addEventListener('keydown', function (ev) {
      if (ev.key === 'Enter' || ev.key === ' ') {
        ev.preventDefault();
        openRow(ev);
      }
    });
  });
})();
</script>
