<?php
$earnings = is_array($earnings ?? null) ? $earnings : [];
$period = (string)($earnings['period'] ?? '30d');
$unitFilter = (string)($earnings['unit_filter'] ?? 'all');
$summary = is_array($earnings['summary'] ?? null) ? $earnings['summary'] : [];
$trendSeries = is_array($earnings['trend_series'] ?? null) ? $earnings['trend_series'] : [];
$pendingHandover = is_array($earnings['pending_handover'] ?? null) ? $earnings['pending_handover'] : ['units' => [], 'total_amount' => 0.0, 'total_count' => 0];
$ledgerRows = is_array($earnings['ledger_rows'] ?? null) ? $earnings['ledger_rows'] : [];
$pagination = is_array($earnings['pagination'] ?? null) ? $earnings['pagination'] : ['page' => 1, 'pages' => 1, 'total' => 0, 'per_page' => 6];

$periodOptions = [
    '7d' => '7 Days',
    '30d' => '30 Days',
    'month' => 'This Month',
    'all' => 'All Time',
];
$unitOptions = [
    ['value' => 'all', 'label' => 'All Units'],
    ['value' => '1', 'label' => 'Pet Store'],
    ['value' => '2', 'label' => 'Veterinary Clinic'],
    ['value' => '3', 'label' => 'Grooming Salon'],
];

$periodHeadingLabel = match ($period) {
    '7d' => 'Last 7 Days',
    '30d' => 'Last 30 Days',
    'month' => 'This Month',
    default => 'All Time (Monthly)',
};

$buildFilterUrl = static function (string $targetPeriod, string $targetUnit): string {
    $params = [];
    if ($targetPeriod !== '30d') {
        $params['period'] = $targetPeriod;
    }
    if ($targetUnit !== 'all') {
        $params['unit'] = $targetUnit;
    }
    return '/delivery/earnings' . ($params !== [] ? ('?' . http_build_query($params)) : '');
};

$unitBadgeClass = static function (int $unitId): string {
    return match ($unitId) {
        1 => 'info',
        2 => 'ok',
        3 => 'warn',
        default => 'neutral',
    };
};

$formatPhDateTime = static function (?string $dt): string {
    if ($dt === null || trim($dt) === '') {
        return '—';
    }
    try {
        $d = new \DateTimeImmutable($dt, new \DateTimeZone('UTC'));
        return $d->setTimezone(new \DateTimeZone('Asia/Manila'))->format('M j, Y · g:i A');
    } catch (\Throwable) {
        return (string)$dt;
    }
};

$formatPaymentMethod = static function (?string $method): string {
    $m = strtolower(trim((string)$method));
    return match ($m) {
        'cod', 'cash' => 'COD',
        'gcash' => 'GCash',
        'maya' => 'Maya',
        'card' => 'Card',
        '' => '—',
        default => strtoupper($m),
    };
};

// SVG Chart geometry (matching BM1 Overview conventions)
$chartW = 760;
$chartH = 230;
$padL = 58;
$padR = 42;
$padT = 20;
$padB = 34;
$plotW = $chartW - $padL - $padR;
$plotH = $chartH - $padT - $padB;

$maxFee = 0.0;
$maxTrips = 0;
foreach ($trendSeries as $pt) {
    $maxFee = max($maxFee, (float)($pt['fees'] ?? 0));
    $maxTrips = max($maxTrips, (int)($pt['trips'] ?? 0));
}
$yMaxFee = $maxFee > 0 ? ceil($maxFee / 50) * 50 : 200.0;
$yMaxTrips = $maxTrips > 0 ? max(4, (int)(ceil($maxTrips / 2) * 2)) : 4;
$barCount = max(1, count($trendSeries));
$slotW = $plotW / $barCount;
$barW = max(6, min(32, $slotW * 0.54));

$linePoints = [];
foreach ($trendSeries as $idx => $pt) {
    $xCenter = $padL + ($idx + 0.5) * $slotW;
    $tripsVal = (int)($pt['trips'] ?? 0);
    $yTrip = $padT + $plotH - ($yMaxTrips > 0 ? ($tripsVal / $yMaxTrips) * $plotH : 0);
    $linePoints[] = number_format($xCenter, 1, '.', '') . ',' . number_format($yTrip, 1, '.', '');
}

$avgFee = $summary['avg_fee_per_trip'] ?? null;
$periodTrips = (int)($summary['period_trips'] ?? 0);
$periodEarnings = (float)($summary['period_earnings'] ?? 0);

$paginationBasePath = '/delivery/earnings';
$paginationQuery = [];
if ($period !== '30d') {
    $paginationQuery['period'] = $period;
}
if ($unitFilter !== 'all') {
    $paginationQuery['unit'] = $unitFilter;
}
$paginationAriaLabel = 'Earnings ledger pagination';
?>

<!-- A. Header & Filter Controls -->
<div class="page-head" style="display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 1rem; margin-bottom: 1.25rem;">
  <div>
    <h1 style="margin: 0;">Earnings</h1>
  </div>
  <div class="row" style="gap: 0.75rem; align-items: center; flex-wrap: wrap;">
    <div class="row" role="group" aria-label="Earnings period filter" style="gap: 0.35rem; flex-wrap: wrap;">
      <?php foreach ($periodOptions as $pKey => $pLabel): ?>
        <a href="<?= e($buildFilterUrl($pKey, $unitFilter)) ?>"
           class="btn btn-sm <?= $period === $pKey ? 'primary' : 'secondary' ?>">
          <?= e($pLabel) ?>
        </a>
      <?php endforeach; ?>
    </div>
    <form method="get" action="/delivery/earnings" style="margin: 0; display: inline-flex; align-items: center; gap: 0.4rem;">
      <?php if ($period !== '30d'): ?>
        <input type="hidden" name="period" value="<?= e($period) ?>">
      <?php endif; ?>
      <label for="dp-earnings-unit-filter" class="sr">Filter by business unit</label>
      <select id="dp-earnings-unit-filter" name="unit" onchange="this.form.submit()" style="min-width: 155px; height: 34px; padding: 0 0.65rem;">
        <?php foreach ($unitOptions as $uOpt): ?>
          <option value="<?= e($uOpt['value']) ?>" <?= $unitFilter === $uOpt['value'] ? 'selected' : '' ?>><?= e($uOpt['label']) ?></option>
        <?php endforeach; ?>
      </select>
    </form>
  </div>
</div>

<!-- B. Top Summary Strip (4 Compact Metric Cards) -->
<section class="grid grid-4" style="margin-bottom: 1.5rem;" aria-label="Earnings summary metrics">
  <article class="card stat-card">
    <span class="eyebrow">Today's Earnings</span>
    <strong class="stat-value tabular" style="color: #15803d;">₱<?= number_format((float)($summary['today_earnings'] ?? 0), 2) ?></strong>
  </article>
  <article class="card stat-card">
    <span class="eyebrow">This Week</span>
    <strong class="stat-value tabular">₱<?= number_format((float)($summary['week_earnings'] ?? 0), 2) ?></strong>
  </article>
  <article class="card stat-card">
    <span class="eyebrow">This Month</span>
    <strong class="stat-value tabular">₱<?= number_format((float)($summary['month_earnings'] ?? 0), 2) ?></strong>
  </article>
  <article class="card stat-card">
    <span class="eyebrow">Avg. Fee / Trip</span>
    <strong class="stat-value tabular"><?= $avgFee !== null ? ('₱' . number_format((float)$avgFee, 2)) : '—' ?></strong>
    <span class="caption muted tabular"><?= e($periodOptions[$period] ?? '30 Days') ?></span>
  </article>
</section>

<!-- C. Daily Earnings Trend Chart -->
<section class="card" style="margin-bottom: 1.5rem;">
  <div style="display: flex; justify-content: space-between; align-items: flex-start; flex-wrap: wrap; gap: 1rem; margin-bottom: 1rem;">
    <div>
      <h2 style="margin: 0; font-size: 1.1rem;">Earnings Trend (<?= e($periodHeadingLabel) ?>)</h2>
      <div class="caption muted" style="margin-top: 0.2rem;">
        Total Fees Earned: <strong class="tabular" style="color: #15803d;">₱<?= number_format($periodEarnings, 2) ?></strong>
        &middot; Completed Trips: <strong class="tabular"><?= $periodTrips ?></strong>
      </div>
    </div>
    <div style="display: flex; gap: 1rem; flex-wrap: wrap; align-items: center; font-size: 0.85rem;">
      <span style="display: inline-flex; align-items: center; gap: 0.35rem;">
        <span style="width: 10px; height: 10px; border-radius: 2px; background: #16a34a; display: inline-block;"></span>
        Delivery Fees (₱)
      </span>
      <span style="display: inline-flex; align-items: center; gap: 0.35rem;">
        <span style="width: 12px; height: 3px; border-radius: 2px; background: #2563eb; display: inline-block;"></span>
        Completed Trips
      </span>
    </div>
  </div>

  <div style="width: 100%; overflow-x: auto;">
    <svg viewBox="0 0 <?= $chartW ?> <?= $chartH ?>" style="width: 100%; height: auto; min-width: 520px; display: block;" role="img" aria-label="Delivery earnings and completed trips trend chart">
      <?php
      for ($g = 0; $g <= 4; $g++):
          $valFee = ($yMaxFee / 4) * $g;
          $valTrips = ($yMaxTrips / 4) * $g;
          $yPos = $padT + $plotH - ($plotH * ($g / 4));
      ?>
        <line x1="<?= $padL ?>" y1="<?= number_format($yPos, 1, '.', '') ?>" x2="<?= $chartW - $padR ?>" y2="<?= number_format($yPos, 1, '.', '') ?>" stroke="currentColor" stroke-opacity="0.1" stroke-dasharray="3 3" />
        <text x="<?= $padL - 8 ?>" y="<?= number_format($yPos + 4, 1, '.', '') ?>" text-anchor="end" fill="currentColor" fill-opacity="0.55" font-size="10">₱<?= number_format($valFee, 0) ?></text>
        <text x="<?= $chartW - $padR + 8 ?>" y="<?= number_format($yPos + 4, 1, '.', '') ?>" text-anchor="start" fill="#2563eb" fill-opacity="0.7" font-size="10"><?= number_format($valTrips, 0) ?></text>
      <?php endfor; ?>

      <?php foreach ($trendSeries as $idx => $pt):
        $xCenter = $padL + ($idx + 0.5) * $slotW;
        $xBar = $xCenter - ($barW / 2);
        $feeVal = (float)($pt['fees'] ?? 0);
        $tripVal = (int)($pt['trips'] ?? 0);
        $hBar = $yMaxFee > 0 ? ($feeVal / $yMaxFee) * $plotH : 0;
        $yBar = $padT + $plotH - $hBar;
        $tooltip = sprintf(
            '%s — Earned: ₱%s | Completed Trips: %d',
            (string)$pt['label'],
            number_format($feeVal, 2),
            $tripVal
        );
      ?>
        <g>
          <title><?= e($tooltip) ?></title>
          <?php if ($hBar > 0): ?>
            <rect x="<?= number_format($xBar, 1, '.', '') ?>" y="<?= number_format($yBar, 1, '.', '') ?>" width="<?= number_format($barW, 1, '.', '') ?>" height="<?= number_format(max(2, $hBar), 1, '.', '') ?>" rx="2.5" fill="#16a34a" fill-opacity="0.85" />
          <?php else: ?>
            <rect x="<?= number_format($xBar, 1, '.', '') ?>" y="<?= number_format($padT + $plotH - 1, 1, '.', '') ?>" width="<?= number_format($barW, 1, '.', '') ?>" height="1" fill="currentColor" fill-opacity="0.1" />
          <?php endif; ?>
          <?php if ((string)($pt['short_label'] ?? '') !== ''): ?>
            <text x="<?= number_format($xCenter, 1, '.', '') ?>" y="<?= $chartH - 10 ?>" text-anchor="middle" fill="currentColor" fill-opacity="0.65" font-size="10"><?= e((string)$pt['short_label']) ?></text>
          <?php endif; ?>
        </g>
      <?php endforeach; ?>

      <?php if (count($linePoints) > 1 && $maxTrips > 0): ?>
        <polyline fill="none" stroke="#2563eb" stroke-width="2" stroke-linejoin="round" stroke-linecap="round" points="<?= e(implode(' ', $linePoints)) ?>" />
      <?php endif; ?>
      <?php if ($maxTrips > 0): ?>
        <?php foreach ($trendSeries as $idx => $pt):
          $tripVal = (int)($pt['trips'] ?? 0);
          if ($tripVal <= 0) {
              continue;
          }
          $xCenter = $padL + ($idx + 0.5) * $slotW;
          $yTrip = $padT + $plotH - ($yMaxTrips > 0 ? ($tripVal / $yMaxTrips) * $plotH : 0);
          $dotTip = sprintf('%s — %d trip%s (₱%s)', (string)$pt['label'], $tripVal, $tripVal === 1 ? '' : 's', number_format((float)($pt['fees'] ?? 0), 2));
        ?>
          <circle cx="<?= number_format($xCenter, 1, '.', '') ?>" cy="<?= number_format($yTrip, 1, '.', '') ?>" r="3.2" fill="#2563eb" stroke="#ffffff" stroke-width="1.2">
            <title><?= e($dotTip) ?></title>
          </circle>
        <?php endforeach; ?>
      <?php endif; ?>
    </svg>
  </div>
</section>

<!-- D. Pending Handover Breakdown by Business Unit -->
<?php
$handoverUnits = is_array($pendingHandover['units'] ?? null) ? $pendingHandover['units'] : [];
$handoverGrandTotal = (float)($pendingHandover['total_amount'] ?? 0);
$handoverGrandCount = (int)($pendingHandover['total_count'] ?? 0);
?>
<section id="pending-handover" class="card" style="margin-bottom: 1.5rem; scroll-margin-top: 84px;">
  <div style="display: flex; justify-content: space-between; align-items: baseline; flex-wrap: wrap; gap: 0.75rem; margin-bottom: 1rem;">
    <div>
      <h2 style="margin: 0; font-size: 1.1rem;">Pending COD Handover by Business Unit</h2>
      <p class="caption muted" style="margin: 0.2rem 0 0;">COD cash collected from completed deliveries awaiting Receptionist confirmation at each branch counter.</p>
    </div>
    <div class="tabular" style="font-weight: 700; font-size: 0.95rem; color: <?= $handoverGrandTotal > 0 ? '#b45309' : '#15803d' ?>;">
      Total Pending: ₱<?= number_format($handoverGrandTotal, 2) ?>
      <span class="caption muted" style="font-weight: 500;">(<?= $handoverGrandCount ?> order<?= $handoverGrandCount === 1 ? '' : 's' ?>)</span>
    </div>
  </div>

  <div class="grid grid-3" style="gap: 1rem;">
    <?php foreach ($handoverUnits as $hu):
      $uId = (int)($hu['unit_id'] ?? 1);
      $uLabel = (string)($hu['unit_label'] ?? 'Business Unit');
      $uAmt = (float)($hu['pending_amount'] ?? 0);
      $uCnt = (int)($hu['order_count'] ?? 0);
      $hasPending = ($uAmt > 0 || $uCnt > 0);
    ?>
      <div style="padding: 1rem 1.1rem; border-radius: 10px; border: 1px solid <?= $hasPending ? '#f59e0b' : 'var(--line, #e2e8f0)' ?>; background: <?= $hasPending ? 'rgba(254, 243, 199, 0.28)' : 'var(--surface-subtle, #f8fafc)' ?>;">
        <div style="display: flex; justify-content: space-between; align-items: center; gap: 0.5rem; margin-bottom: 0.5rem;">
          <strong style="font-size: 0.95rem;"><?= e($uLabel) ?> <span class="caption muted">(Unit <?= $uId ?>)</span></strong>
          <?php if ($hasPending): ?>
            <span class="status warn">Handover Due</span>
          <?php else: ?>
            <span class="status ok">Cleared</span>
          <?php endif; ?>
        </div>
        <div class="tabular" style="font-size: 1.35rem; font-weight: 800; color: <?= $hasPending ? '#b45309' : 'var(--muted, #64748b)' ?>;">
          ₱<?= number_format($uAmt, 2) ?>
        </div>
        <div class="caption muted tabular" style="margin-top: 0.25rem;">
          <?php if ($hasPending): ?>
            <?= $uCnt ?> order<?= $uCnt === 1 ? '' : 's' ?> awaiting Receptionist handover
          <?php else: ?>
            No pending COD cash to remit
          <?php endif; ?>
        </div>
      </div>
    <?php endforeach; ?>
  </div>
</section>

<!-- E. Per-Trip Earnings Ledger (Paginated, 6 rows per page) -->
<section class="card" style="margin-bottom: 2rem;">
  <div style="margin-bottom: 1rem;">
    <h2 style="margin: 0; font-size: 1.1rem;">Per-Trip Earnings Ledger</h2>
  </div>

  <?php if (empty($ledgerRows)): ?>
    <div class="empty">No completed deliveries found for the selected period and business unit.</div>
  <?php else: ?>
    <div class="table-wrap">
      <table>
        <thead>
          <tr>
            <th>Date &amp; Time</th>
            <th>Order ID</th>
            <th>Business Unit</th>
            <th>Barangay</th>
            <th class="num">Est. Distance (km)</th>
            <th>Payment Method</th>
            <th class="num">Delivery Fee Earned (₱)</th>
          </tr>
        </thead>
        <tbody>
          <?php foreach ($ledgerRows as $row):
            $uId = (int)($row['business_unit_id'] ?? 1);
            $km = $row['estimated_delivery_km'] ?? null;
          ?>
            <tr>
              <td class="tabular caption"><?= e($formatPhDateTime((string)($row['completed_ts'] ?? ''))) ?></td>
              <td><strong class="tabular">#ORD-<?= (int)$row['order_id'] ?></strong></td>
              <td><span class="status <?= $unitBadgeClass($uId) ?>"><?= e((string)($row['unit_badge_label'] ?? 'Pet Store')) ?></span></td>
              <td><?= e((string)($row['barangay_name'] ?? 'Unspecified')) ?></td>
              <td class="num tabular"><?= $km !== null ? (number_format((float)$km, 2) . ' km') : '—' ?></td>
              <td><?= e($formatPaymentMethod((string)($row['payment_method'] ?? ''))) ?></td>
              <td class="num tabular"><strong style="color: #15803d;">₱<?= number_format((float)($row['delivery_fee'] ?? 0), 2) ?></strong></td>
            </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div>
    <?php require APP_ROOT . '/app/Views/partials/pagination.php'; ?>
  <?php endif; ?>
</section>
