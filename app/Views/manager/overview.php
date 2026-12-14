<?php require __DIR__ . '/_nav.php'; ?>

<div class="page-head">
  <div>
    <h1>Pet Store Overview</h1>
  </div>
</div>

<section class="grid grid-3" style="margin-bottom: 2rem;">
  <article class="card stat-card" id="petstore-stocks-running-low-stat">
    <span class="eyebrow">Stocks Running Low</span>
    <strong class="stat-value" style="<?= count($lowStockProducts) > 0 ? 'color: var(--danger, #dc2626);' : '' ?>">
      <?= count($lowStockProducts) ?>
    </strong>
  </article>
  <article class="card stat-card">
    <span class="eyebrow">Pending Refunds</span>
    <strong class="stat-value" style="<?= count($pendingRefunds) > 0 ? 'color: var(--danger, #dc2626);' : '' ?>">
      <?= count($pendingRefunds) ?>
    </strong>
  </article>
  <article class="card stat-card">
    <span class="eyebrow">Recent Sales</span>
    <strong class="stat-value"><?= count($recentSales) ?></strong>
  </article>
</section>

<?php if (!empty($confirmedAppointments)): ?>
  <section class="card" style="margin-bottom: 2rem;">
    <div class="row" style="justify-content: space-between; align-items: baseline; margin-bottom: 1rem;">
      <div>
        <h2 style="margin: 0;">Confirmed Appointments (<?= count($confirmedAppointments) ?>)</h2>
      </div>
      <span class="status ok"><?= count($confirmedAppointments) ?> Confirmed</span>
    </div>
    <div class="table-wrap">
      <table>
        <thead>
          <tr>
            <th>Appointment #</th>
            <th>Date &amp; Time</th>
            <th>Customer</th>
            <th>Contact</th>
            <th>Status</th>
          </tr>
        </thead>
        <tbody>
          <?php foreach ($confirmedAppointments as $ca): ?>
            <tr>
              <td><strong>#<?= (int)$ca['appointment_id'] ?></strong></td>
              <td><?= e(date('M j, Y', strtotime((string)$ca['preferred_date']))) ?> · <?= e((string)$ca['preferred_time']) ?></td>
              <td><strong><?= e($ca['customer_name']) ?></strong></td>
              <td class="caption"><?= e($ca['customer_phone'] ?: '—') ?></td>
              <td><span class="status ok"><?= e($ca['status_name']) ?></span></td>
            </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div>
  </section>
<?php endif; ?>

<div class="grid grid-2 petstore-overview-middle-grid" style="align-items: stretch; gap: 1.5rem; margin-bottom: 2rem;">
  <!-- 1. Recent Sales (placed in the former Stocks Running Low card slot) -->
  <section class="card petstore-overview-equal-card" id="petstore-recent-sales" style="overflow-x: hidden; display: flex; flex-direction: column; height: 100%;">
    <div style="margin-bottom: 1rem;">
      <h2 style="margin: 0;">Recent Sales</h2>
    </div>

    <?php if (empty($recentSales)): ?>
      <div class="empty" style="flex: 1 1 auto; display: flex; align-items: center; justify-content: center; padding: 1.5rem 1rem;">No recent sales or online orders recorded for Pet Store.</div>
    <?php else: ?>
      <div class="table-wrap" style="flex: 1 1 auto; min-height: 0; max-height: 420px; overflow-y: auto;">
        <table>
          <thead>
            <tr>
              <th>Ref / Channel</th>
              <th>Customer</th>
              <th style="text-align: right;">Total</th>
            </tr>
          </thead>
          <tbody>
            <?php foreach (array_slice($recentSales, 0, 4) as $sale):
              $saleDetailUrl = '/manager/sales' . $unitQuery . (!empty($unitQuery) ? '&' : '?') . 'tab=' . rawurlencode((string)$sale['tab']) . '&view=' . (int)$sale['ref_id'];
            ?>
              <tr class="clickable-row"
                  tabindex="0"
                  role="button"
                  onclick="if(!event.target.closest('a,button')){window.location.href=this.dataset.href;}"
                  onkeydown="if(event.key==='Enter'||event.key===' '){event.preventDefault();window.location.href=this.dataset.href;}"
                  data-href="<?= e($saleDetailUrl) ?>"
                  style="cursor: pointer;">
                <td>
                  <a href="<?= e($saleDetailUrl) ?>"><strong><?= e($sale['ref_code']) ?></strong></a>
                  <div class="caption">
                    <span class="meta-label"><?= $sale['channel'] === 'Walk-in' ? 'Walk-in' : 'Online Order' ?></span>
                  </div>
                </td>
                <td>
                  <div><?= e($sale['customer_name']) ?></div>
                  <div class="caption"><?= (int)$sale['item_count'] ?> item(s) &middot; <?= e(date('M j, g:i A', strtotime((string)$sale['date']))) ?></div>
                </td>
                <td class="tabular" style="text-align: right;">
                  <strong><?= peso((float)$sale['total_amount']) ?></strong>
                </td>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    <?php endif; ?>
    <div style="margin-top: auto; padding-top: 1rem;">
      <a href="/manager/sales<?= $unitQuery ?>" class="btn secondary btn-sm" style="width: 100%; text-align: center; justify-content: center;">
        All Sales &rarr;
      </a>
    </div>
  </section>

  <!-- 2. Pending Refund Requests -->
  <section class="card petstore-overview-equal-card" style="overflow-x: hidden; display: flex; flex-direction: column; height: 100%;">
    <div style="margin-bottom: 1rem;">
      <h2 style="margin: 0;">Pending Refund Requests</h2>
    </div>

    <?php if (empty($pendingRefunds)): ?>
      <div class="empty" style="flex: 1 1 auto; display: flex; align-items: center; justify-content: center; padding: 1.5rem 1rem;">No pending refund requests. All transactions are clear.</div>
    <?php else: ?>
      <div class="petstore-refund-list" style="flex: 1 1 auto; min-height: 0; max-height: 420px; overflow-y: auto; overflow-x: hidden; padding-right: 0.25rem;">
        <?php foreach ($pendingRefunds as $rf): ?>
          <div style="padding: 0.75rem 0.25rem; border-bottom: 1px solid var(--border, #e5e7eb); display: flex; flex-direction: column; gap: 0.4rem;">
            <div style="display: flex; justify-content: space-between; align-items: baseline; gap: 0.5rem; flex-wrap: wrap;">
              <div>
                <a href="/manager/refunds<?= $unitQuery ?><?= !empty($unitQuery) ? '&' : '?' ?>view=<?= (int)$rf['refund_request_id'] ?>">
                  <strong><?= e($rf['refund_reference']) ?></strong>
                </a>
                <span class="meta-label" style="margin-left: 0.35rem;"><?= e($rf['channel_label']) ?></span>
                <span class="caption" style="margin-left: 0.25rem;"><?= e($rf['transaction_ref']) ?></span>
              </div>
              <strong style="color: var(--danger, #dc2626); font-size: 1rem;"><?= peso((float)$rf['requested_amount']) ?></strong>
            </div>
            <div class="caption">
              <span><?= e($rf['customer_name']) ?></span>
              &bull;
              <span><?= e(date('M j, Y g:i A', strtotime((string)$rf['created_at']))) ?></span>
            </div>
          </div>
        <?php endforeach; ?>
      </div>
      <div style="margin-top: auto; padding-top: 1rem;">
        <a href="/manager/refunds<?= $unitQuery ?>" class="btn secondary btn-sm" style="width: 100%; text-align: center; justify-content: center;">
          Open Refund Requests Workspace &rarr;
        </a>
      </div>
    <?php endif; ?>
  </section>
</div>

<!-- 3. Employees Present (limited to 4 rows) -->
<?php $employeesPresentList = array_slice(is_array($employeesPresent ?? null) ? $employeesPresent : [], 0, 4); ?>
<section class="card" id="petstore-employees-present" style="margin-bottom: 2rem;" aria-label="Pet Store Employees Present">
  <div class="row" style="justify-content: space-between; align-items: baseline; margin-bottom: 1.25rem; gap: 0.75rem; flex-wrap: wrap;">
    <div>
      <h2 style="margin: 0;">Employees Present</h2>
    </div>
    <a href="/manager/employees<?= $unitQuery ?>" class="btn secondary btn-sm">Employees &rarr;</a>
  </div>

  <?php if (empty($employeesPresentList)): ?>
    <div class="empty">No active employees assigned to <?= e($unitName) ?>.</div>
  <?php else: ?>
    <div class="table-wrap">
      <table>
        <thead>
          <tr>
            <th>Employee</th>
            <th>Position</th>
            <th style="text-align: right; width: 140px;">Status</th>
          </tr>
        </thead>
        <tbody>
          <?php foreach ($employeesPresentList as $emp):
            $indStatus = (string)($emp['individual_status'] ?? 'Off Duty');
            $indBadgeClass = match ($indStatus) {
                'Free' => 'ok',
                'Busy' => 'warn',
                'Inactive' => 'err',
                default => 'neutral',
            };
          ?>
            <tr>
              <td><strong><?= e(trim((string)$emp['first_name'] . ' ' . (string)$emp['last_name'])) ?></strong></td>
              <td class="caption"><?= e((string)($emp['position'] ?? 'Staff')) ?></td>
              <td style="text-align: right;">
                <span class="status <?= e($indBadgeClass) ?>"><?= e($indStatus) ?></span>
              </td>
            </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div>
  <?php endif; ?>
</section>
