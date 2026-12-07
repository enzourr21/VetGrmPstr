<?php
$recentSales = $recentSales ?? [];
$totalSalesCount = (int)($totalSalesCount ?? count($recentSales));
$currentPage = (int)($currentPage ?? 1);
$totalPages = max(1, (int)($totalPages ?? 1));
$salesBasePath = $salesBasePath ?? '/petstore/receptionist/overview';
?>
<?php if (empty($recentSales)): ?>
  <div class="empty" style="padding: 2.5rem 1rem; text-align: center;">
    <p style="margin: 0; font-size: 1rem; color: var(--color-muted, #6b7280);">
      No walk-in sales transactions recorded today yet.
    </p>
    <button type="button" class="btn primary btn-sm" data-modal-open="new-sale-modal" style="margin-top: 1rem;">
      New Sale
    </button>
  </div>
<?php else: ?>
  <div style="overflow-x: auto; width: 100%;">
    <table style="width: 100%; border-collapse: collapse;">
      <thead>
        <tr style="border-bottom: 1px solid var(--color-border, #e5e7eb); text-align: left;">
          <th style="padding: 0.75rem 1rem; font-size: 0.825rem; font-weight: 600; text-transform: uppercase;">Sale ID</th>
          <th style="padding: 0.75rem 1rem; font-size: 0.825rem; font-weight: 600; text-transform: uppercase;">Customer</th>
          <th style="padding: 0.75rem 1rem; font-size: 0.825rem; font-weight: 600; text-transform: uppercase;">Date &amp; Time</th>
          <th style="padding: 0.75rem 1rem; font-size: 0.825rem; font-weight: 600; text-transform: uppercase;">Items</th>
          <th style="padding: 0.75rem 1rem; font-size: 0.825rem; font-weight: 600; text-transform: uppercase;">Payment</th>
          <th style="padding: 0.75rem 1rem; font-size: 0.825rem; font-weight: 600; text-transform: uppercase; text-align: right;">Total Amount</th>
        </tr>
      </thead>
      <tbody>
        <?php foreach ($recentSales as $s): ?>
          <tr style="border-bottom: 1px solid var(--color-border, #f3f4f6);">
            <td style="padding: 0.875rem 1rem; font-weight: 600; font-family: var(--font-mono, monospace);">
              #SALE-<?= (int)$s['sale_id'] ?>
            </td>
            <td style="padding: 0.875rem 1rem;">
              <div style="font-weight: 500; color: var(--color-text, #111827);">
                <?= e($s['customer_name']) ?>
              </div>
              <?php if (!empty($s['customer_id'])): ?>
                <span class="caption muted">ID #<?= (int)$s['customer_id'] ?></span>
              <?php else: ?>
                <span class="caption muted" style="font-style: italic;">Walk-in</span>
              <?php endif; ?>
            </td>
            <td style="padding: 0.875rem 1rem; white-space: nowrap;">
              <div><?= date('M j, Y', strtotime((string)$s['sale_date'])) ?></div>
              <span class="caption muted"><?= date('g:i A', strtotime((string)$s['sale_date'])) ?></span>
            </td>
            <td style="padding: 0.875rem 1rem;">
              <span class="meta-label">
                <?= (int)($s['item_count'] ?? count($s['items'] ?? [])) ?> item(s)
              </span>
              <?php if (!empty($s['items'])): ?>
                <div class="caption muted" style="margin-top: 0.25rem; max-width: 220px; overflow: hidden; text-overflow: ellipsis; white-space: nowrap;">
                  <?= e(implode(', ', array_map(fn($it) => $it['quantity'] . '× ' . $it['product_name'], $s['items']))) ?>
                </div>
              <?php endif; ?>
            </td>
            <td style="padding: 0.875rem 1rem;">
              <span class="status ok">Completed</span>
              <div class="caption muted" style="margin-top: 0.2rem;"><?= e($s['payment_method'] ?? 'Cash') ?></div>
            </td>
            <td style="padding: 0.875rem 1rem; text-align: right; font-weight: 700; color: var(--color-text, #111827); font-size: 1.05rem;">
              ₱<?= number_format((float)$s['total_amount'], 2) ?>
            </td>
          </tr>
        <?php endforeach; ?>
      </tbody>
    </table>
  </div>

  <?php if ($totalSalesCount > 0): ?>
    <div class="pagination-bar" style="display: flex; justify-content: space-between; align-items: center; padding: 0.85rem 0.25rem 0.25rem; border-top: 1px solid var(--color-border, #e5e7eb); margin-top: 0.75rem; flex-wrap: wrap; gap: 0.75rem;">
      <span class="caption muted">
        Page <?= $currentPage ?> of <?= $totalPages ?> (<?= $totalSalesCount ?> total sales)
      </span>
      <div style="display: flex; gap: 0.5rem; align-items: center;">
        <?php if ($currentPage > 1): ?>
          <a href="<?= e($salesBasePath) ?>?page=<?= $currentPage - 1 ?>"
             class="btn secondary btn-sm"
             id="sales-prev-btn"
             data-async-link
             data-async-target="receptionist-recent-sales">&lsaquo; Previous</a>
        <?php else: ?>
          <button type="button" class="btn secondary btn-sm is-disabled" id="sales-prev-btn" disabled aria-disabled="true" style="opacity: 0.5; cursor: not-allowed;">&lsaquo; Previous</button>
        <?php endif; ?>

        <?php if ($currentPage < $totalPages): ?>
          <a href="<?= e($salesBasePath) ?>?page=<?= $currentPage + 1 ?>"
             class="btn secondary btn-sm"
             id="sales-next-btn"
             data-async-link
             data-async-target="receptionist-recent-sales">Next &rsaquo;</a>
        <?php else: ?>
          <button type="button" class="btn secondary btn-sm is-disabled" id="sales-next-btn" disabled aria-disabled="true" style="opacity: 0.5; cursor: not-allowed;">Next &rsaquo;</button>
        <?php endif; ?>
      </div>
    </div>
  <?php endif; ?>
<?php endif; ?>
