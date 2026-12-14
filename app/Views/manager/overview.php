<?php
require __DIR__ . '/_nav.php';
$rangeDays = ((int)($rangeDays ?? 7) === 30) ? 30 : 7;
$analytics = is_array($analytics ?? null) ? $analytics : [];
$today = is_array($analytics['today'] ?? null) ? $analytics['today'] : [];
$series = is_array($analytics['series'] ?? null) ? $analytics['series'] : [];
$totals = is_array($analytics['period_totals'] ?? null) ? $analytics['period_totals'] : [];
$topProducts = is_array($analytics['top_products'] ?? null) ? $analytics['top_products'] : [];
$paySplit = is_array($analytics['payment_split'] ?? null) ? $analytics['payment_split'] : [];

$overviewBase = '/manager' . ($unitQuery !== '' ? $unitQuery . '&' : '?');

// Compute SVG chart geometry
$chartW = 760;
$chartH = 220;
$padL = 56;
$padR = 16;
$padT = 18;
$padB = 34;
$plotW = $chartW - $padL - $padR;
$plotH = $chartH - $padT - $padB;

$maxRev = 0.0;
foreach ($series as $pt) {
    $maxRev = max($maxRev, (float)($pt['total_revenue'] ?? 0));
}
$yMax = $maxRev > 0 ? ceil($maxRev / 100) * 100 : 1000.0;
$barCount = max(1, count($series));
$slotW = $plotW / $barCount;
$barW = max(6, min(32, $slotW * 0.58));
?>

<div class="page-head" style="display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 1rem; margin-bottom: 1.25rem;">
  <div>
    <h1>Pet Store Overview</h1>
  </div>
  <div class="row" style="gap: 0.4rem;">
    <a href="<?= e($overviewBase) ?>range=7" class="btn btn-sm <?= $rangeDays === 7 ? 'primary' : 'secondary' ?>">7 Days</a>
    <a href="<?= e($overviewBase) ?>range=30" class="btn btn-sm <?= $rangeDays === 30 ? 'primary' : 'secondary' ?>">30 Days</a>
  </div>
</div>

<!-- 1. Compact 3-Metric Top Strip -->
<section class="grid grid-3" style="margin-bottom: 1.5rem;">
  <article class="card stat-card">
    <span class="eyebrow">Today's Sales</span>
    <strong class="stat-value tabular" style="color: #15803d;">₱<?= number_format((float)($today['today_sales_total'] ?? 0), 2) ?></strong>
    <span class="caption muted tabular">
      Orders: ₱<?= number_format((float)($today['today_order_sales'] ?? 0), 2) ?> &middot; Walk-in: ₱<?= number_format((float)($today['today_pos_sales'] ?? 0), 2) ?>
    </span>
  </article>
  <article class="card stat-card">
    <span class="eyebrow">Orders Completed Today</span>
    <strong class="stat-value tabular"><?= (int)($today['orders_completed_today'] ?? 0) ?></strong>
    <span class="caption muted tabular"><?= (int)($today['pos_sales_today'] ?? 0) ?> walk-in POS sale(s) today</span>
  </article>
  <article class="card stat-card">
    <span class="eyebrow">Pending Orders</span>
    <strong class="stat-value tabular" style="<?= (int)($today['pending_orders_count'] ?? 0) > 0 ? 'color: #b45309;' : '' ?>">
      <?= (int)($today['pending_orders_count'] ?? 0) ?>
    </strong>
    <span class="caption muted"><a href="/manager/orders<?= $unitQuery ?>">View order queue &rarr;</a></span>
  </article>
</section>

<!-- 2. Revenue & Order Trend Chart (7-Day / 30-Day, Delivery vs. Pickup breakdown) -->
<section class="card" style="margin-bottom: 1.5rem;">
  <div style="display: flex; justify-content: space-between; align-items: flex-start; flex-wrap: wrap; gap: 1rem; margin-bottom: 1rem;">
    <div>
      <h2 style="margin: 0; font-size: 1.1rem;">Revenue &amp; Order Trend (Last <?= $rangeDays ?> Days)</h2>
      <div class="caption muted" style="margin-top: 0.2rem;">
        Total Revenue: <strong class="tabular">₱<?= number_format((float)($totals['total_revenue'] ?? 0), 2) ?></strong>
        &middot; Completed Orders: <strong class="tabular"><?= (int)($totals['total_orders'] ?? 0) ?></strong>
      </div>
    </div>
    <div style="display: flex; gap: 1rem; flex-wrap: wrap; align-items: center; font-size: 0.85rem;">
      <span style="display: inline-flex; align-items: center; gap: 0.35rem;">
        <span style="width: 10px; height: 10px; border-radius: 2px; background: #2563eb; display: inline-block;"></span>
        Delivery: <strong class="tabular">₱<?= number_format((float)($totals['delivery_revenue'] ?? 0), 2) ?></strong> (<?= (int)($totals['delivery_orders'] ?? 0) ?>)
      </span>
      <span style="display: inline-flex; align-items: center; gap: 0.35rem;">
        <span style="width: 10px; height: 10px; border-radius: 2px; background: #16a34a; display: inline-block;"></span>
        Pickup: <strong class="tabular">₱<?= number_format((float)($totals['pickup_revenue'] ?? 0), 2) ?></strong> (<?= (int)($totals['pickup_orders'] ?? 0) ?>)
      </span>
      <?php if ((float)($totals['pos_revenue'] ?? 0) > 0): ?>
        <span style="display: inline-flex; align-items: center; gap: 0.35rem;">
          <span style="width: 10px; height: 10px; border-radius: 2px; background: #94a3b8; display: inline-block;"></span>
          Walk-in POS: <strong class="tabular">₱<?= number_format((float)($totals['pos_revenue'] ?? 0), 2) ?></strong>
        </span>
      <?php endif; ?>
    </div>
  </div>

  <div style="width: 100%; overflow-x: auto;">
    <svg viewBox="0 0 <?= $chartW ?> <?= $chartH ?>" style="width: 100%; height: auto; min-width: 520px; display: block;" role="img" aria-label="Daily revenue trend chart">
      <?php
      for ($g = 0; $g <= 4; $g++):
          $val = ($yMax / 4) * $g;
          $yPos = $padT + $plotH - ($plotH * ($g / 4));
      ?>
        <line x1="<?= $padL ?>" y1="<?= number_format($yPos, 1, '.', '') ?>" x2="<?= $chartW - $padR ?>" y2="<?= number_format($yPos, 1, '.', '') ?>" stroke="currentColor" stroke-opacity="0.1" stroke-dasharray="3 3" />
        <text x="<?= $padL - 8 ?>" y="<?= number_format($yPos + 4, 1, '.', '') ?>" text-anchor="end" fill="currentColor" fill-opacity="0.55" font-size="10">₱<?= number_format($val, 0) ?></text>
      <?php endfor; ?>

      <?php foreach ($series as $idx => $pt):
        $xCenter = $padL + ($idx + 0.5) * $slotW;
        $xBar = $xCenter - ($barW / 2);
        $delivRev = (float)($pt['delivery_revenue'] ?? 0);
        $pickRev = (float)($pt['pickup_revenue'] ?? 0);
        $posRev = (float)($pt['pos_revenue'] ?? 0);

        $hDeliv = $yMax > 0 ? ($delivRev / $yMax) * $plotH : 0;
        $hPick = $yMax > 0 ? ($pickRev / $yMax) * $plotH : 0;
        $hPos = $yMax > 0 ? ($posRev / $yMax) * $plotH : 0;

        $yDeliv = $padT + $plotH - $hDeliv;
        $yPick = $yDeliv - $hPick;
        $yPosBar = $yPick - $hPos;

        $tooltip = sprintf(
            '%s — Total: ₱%s | Delivery: ₱%s (%d) | Pickup: ₱%s (%d)%s',
            (string)$pt['label'],
            number_format((float)$pt['total_revenue'], 2),
            number_format($delivRev, 2),
            (int)$pt['delivery_orders'],
            number_format($pickRev, 2),
            (int)$pt['pickup_orders'],
            $posRev > 0 ? ' | POS: ₱' . number_format($posRev, 2) : ''
        );
      ?>
        <g>
          <title><?= e($tooltip) ?></title>
          <?php if ($hDeliv > 0): ?>
            <rect x="<?= number_format($xBar, 1, '.', '') ?>" y="<?= number_format($yDeliv, 1, '.', '') ?>" width="<?= number_format($barW, 1, '.', '') ?>" height="<?= number_format(max(1.5, $hDeliv), 1, '.', '') ?>" rx="2" fill="#2563eb" />
          <?php endif; ?>
          <?php if ($hPick > 0): ?>
            <rect x="<?= number_format($xBar, 1, '.', '') ?>" y="<?= number_format($yPick, 1, '.', '') ?>" width="<?= number_format($barW, 1, '.', '') ?>" height="<?= number_format(max(1.5, $hPick), 1, '.', '') ?>" rx="2" fill="#16a34a" />
          <?php endif; ?>
          <?php if ($hPos > 0): ?>
            <rect x="<?= number_format($xBar, 1, '.', '') ?>" y="<?= number_format($yPosBar, 1, '.', '') ?>" width="<?= number_format($barW, 1, '.', '') ?>" height="<?= number_format(max(1.5, $hPos), 1, '.', '') ?>" rx="2" fill="#94a3b8" />
          <?php endif; ?>
          <?php if ((string)($pt['short_label'] ?? '') !== ''): ?>
            <text x="<?= number_format($xCenter, 1, '.', '') ?>" y="<?= $chartH - 10 ?>" text-anchor="middle" fill="currentColor" fill-opacity="0.65" font-size="10"><?= e((string)$pt['short_label']) ?></text>
          <?php endif; ?>
        </g>
      <?php endforeach; ?>
    </svg>
  </div>
</section>

<!-- 3. Top-Selling Products & Payment Method Split (2-column row) -->
<div class="grid grid-2" style="gap: 1.5rem; align-items: start; margin-bottom: 2rem;">
  <!-- Left: Top-Selling Products -->
  <section class="card" style="margin: 0;">
    <div style="display: flex; justify-content: space-between; align-items: baseline; margin-bottom: 1rem;">
      <h2 style="margin: 0; font-size: 1.05rem;">Top-Selling Products</h2>
      <span class="caption muted">Last <?= $rangeDays ?> Days</span>
    </div>
    <?php if (empty($topProducts)): ?>
      <div class="empty">No completed product sales in the last <?= $rangeDays ?> days.</div>
    <?php else: ?>
      <div class="table-wrap">
        <table>
          <thead>
            <tr>
              <th>Product Name</th>
              <th class="num">Units Sold</th>
              <th class="num">Total Revenue</th>
            </tr>
          </thead>
          <tbody>
            <?php foreach ($topProducts as $tp): ?>
              <tr>
                <td><strong><?= e((string)$tp['product_name']) ?></strong></td>
                <td class="num tabular"><?= (int)$tp['units_sold'] ?></td>
                <td class="num tabular"><strong>₱<?= number_format((float)$tp['total_revenue'], 2) ?></strong></td>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    <?php endif; ?>
  </section>

  <!-- Right: Payment Method Split (COD vs Online) -->
  <section class="card" style="margin: 0;">
    <div style="display: flex; justify-content: space-between; align-items: baseline; margin-bottom: 1rem;">
      <h2 style="margin: 0; font-size: 1.05rem;">Payment Method Split</h2>
      <span class="caption muted">Last <?= $rangeDays ?> Days</span>
    </div>
    <?php
    $codPct = (float)($paySplit['cod_pct'] ?? 0);
    $onlinePct = (float)($paySplit['online_pct'] ?? 0);
    $codCnt = (int)($paySplit['cod_count'] ?? 0);
    $onlineCnt = (int)($paySplit['online_count'] ?? 0);
    $codRev = (float)($paySplit['cod_revenue'] ?? 0);
    $onlineRev = (float)($paySplit['online_revenue'] ?? 0);
    $payTotalCnt = (int)($paySplit['total_count'] ?? 0);
    ?>
    <?php if ($payTotalCnt === 0): ?>
      <div class="empty">No completed orders in the last <?= $rangeDays ?> days.</div>
    <?php else: ?>
      <div style="height: 14px; border-radius: 999px; overflow: hidden; display: flex; background: var(--line, #e2e8f0); margin-bottom: 1.25rem;" role="img" aria-label="COD <?= $codPct ?>% vs Online <?= $onlinePct ?>%">
        <?php if ($codPct > 0): ?>
          <div style="width: <?= number_format($codPct, 1, '.', '') ?>%; background: #f59e0b;" title="COD: <?= $codPct ?>%"></div>
        <?php endif; ?>
        <?php if ($onlinePct > 0): ?>
          <div style="width: <?= number_format($onlinePct, 1, '.', '') ?>%; background: #2563eb;" title="Online: <?= $onlinePct ?>%"></div>
        <?php endif; ?>
      </div>

      <div style="display: grid; grid-template-columns: 1fr 1fr; gap: 1rem;">
        <div style="padding: 0.9rem 1rem; border-radius: 8px; border: 1px solid var(--line, #e2e8f0); background: var(--surface-subtle, #f8fafc);">
          <div style="display: flex; align-items: center; gap: 0.4rem; font-weight: 700; margin-bottom: 0.35rem;">
            <span style="width: 10px; height: 10px; border-radius: 50%; background: #f59e0b;"></span>
            <span>COD</span>
            <span class="caption muted tabular" style="margin-left: auto;"><?= number_format($codPct, 1) ?>%</span>
          </div>
          <div class="tabular" style="font-size: 1.25rem; font-weight: 800;">₱<?= number_format($codRev, 2) ?></div>
          <div class="caption muted tabular"><?= $codCnt ?> order(s)</div>
        </div>

        <div style="padding: 0.9rem 1rem; border-radius: 8px; border: 1px solid var(--line, #e2e8f0); background: var(--surface-subtle, #f8fafc);">
          <div style="display: flex; align-items: center; gap: 0.4rem; font-weight: 700; margin-bottom: 0.35rem;">
            <span style="width: 10px; height: 10px; border-radius: 50%; background: #2563eb;"></span>
            <span>Online</span>
            <span class="caption muted tabular" style="margin-left: auto;"><?= number_format($onlinePct, 1) ?>%</span>
          </div>
          <div class="tabular" style="font-size: 1.25rem; font-weight: 800;">₱<?= number_format($onlineRev, 2) ?></div>
          <div class="caption muted tabular"><?= $onlineCnt ?> order(s)</div>
        </div>
      </div>
    <?php endif; ?>
  </section>
</div>
