<?php
/**
 * Shared Order Details modal for Remittance rows across Delivery Personnel,
 * Pet Store Receptionist, and Pet Store Business Manager.
 *
 * Expected local variables:
 * - $modalAlloc (array)
 * - $modalCourierName (string)
 * - $modalSubmittedAt (string)
 * - $modalId (string, optional)
 * - $modalViewerRole ('delivery'|'receptionist'|'manager', optional)
 */
$mIsOnlineOrder = !empty($modalAlloc['is_online_order']);
$mAllocId = (int)($modalAlloc['allocation_id'] ?? 0);
$mOrdId = (int)$modalAlloc['order_id'];
$mDialogId = isset($modalId) && is_string($modalId) && $modalId !== ''
    ? $modalId
    : ($mIsOnlineOrder ? ('remit-order-modal-order-' . $mOrdId) : ('remit-order-modal-' . $mAllocId));
$mViewerRole = isset($modalViewerRole) && in_array($modalViewerRole, ['delivery', 'receptionist', 'manager'], true)
    ? $modalViewerRole
    : (!empty($modalShowManagerStatus) ? 'manager' : 'delivery');

$mOrdTs = strtotime((string)($modalAlloc['order_date'] ?? ''));
$mOrdDateLabel = $mOrdTs !== false ? date('M j, Y · g:i A', $mOrdTs) : (string)($modalAlloc['order_date'] ?? '');
$mSubTs = strtotime($modalSubmittedAt);
$mSubLabel = $mSubTs !== false ? date('M j, Y · g:i A', $mSubTs) : $modalSubmittedAt;

$mIsHistClosed = !empty($modalAlloc['is_historically_closed']);
$mDpReceived = true;
$mRecReceived = $mIsOnlineOrder || !empty($modalAlloc['receptionist_received']);
$mMgrReceived = !empty($modalAlloc['manager_received']);

$mSubAmt = (float)($modalAlloc['allocated_amount'] ?? $modalAlloc['subtotal_amount'] ?? 0.0);
$mFeeAmt = (float)($modalAlloc['delivery_fee'] ?? 0.0);
$mTotalAmt = (float)($modalAlloc['total_amount'] ?? ($mSubAmt + $mFeeAmt));
$mPayMethodRaw = strtolower(trim((string)($modalAlloc['payment_method'] ?? 'cod')));
$mPayMethodLabel = match ($mPayMethodRaw) {
    'cod', 'cash' => 'COD',
    'gcash' => 'GCash',
    'maya' => 'Maya',
    default => strtoupper($mPayMethodRaw),
};

$mAddress = implode(', ', array_filter([
    trim((string)($modalAlloc['customer_address_line1'] ?? '')),
    trim((string)($modalAlloc['customer_city'] ?? '')),
    trim((string)($modalAlloc['customer_province'] ?? '')),
    trim((string)($modalAlloc['customer_postal_code'] ?? '')),
]));

$mItems = is_array($modalAlloc['items'] ?? null) ? $modalAlloc['items'] : [];
$mItemCount = 0;
foreach ($mItems as $it) {
    $mItemCount += max(0, (int)($it['quantity'] ?? 0));
}
?>
<dialog class="modal modal-detail-sheet dlv-modal"
        id="<?= e($mDialogId) ?>"
        aria-labelledby="<?= e($mDialogId) ?>-title">
  <div class="modal-head">
    <div>
      <h3 id="<?= e($mDialogId) ?>-title">Order #ORD-<?= $mOrdId ?></h3>
    </div>
    <button type="button" class="btn ghost btn-sm" data-modal-close aria-label="Close dialog">&times;</button>
  </div>

  <div class="modal-body">
    <div class="od-page od-page-modal">
      <p class="muted tabular od-modal-meta">Placed <?= e($mOrdDateLabel) ?></p>

      <!-- Role-specific Remittance Status -->
      <section class="card od-progress-card">
        <div class="od-progress-head" style="margin-bottom: 0;">
          <div class="od-progress-title-row">
            <h4 class="od-section-title">Remittance</h4>
            <?php if ($mIsHistClosed): ?>
              <span class="status neutral od-status-pill">Closed (Legacy)</span>
            <?php endif; ?>
          </div>

          <div class="dlv-status-meta-row tabular">
            <span>Courier: <strong><?= e($modalCourierName) ?></strong></span>
            <span>&middot; <?= $mIsOnlineOrder ? 'Completed' : 'Submitted' ?>: <strong><?= e($mSubLabel) ?></strong></span>
          </div>

          <?php if (!$mIsHistClosed): ?>
            <div class="dlv-status-meta-row" style="margin-top: 0.5rem;">
              <?php if ($mViewerRole === 'delivery'): ?>
                <span>Receptionist: <span class="status <?= $mRecReceived ? 'ok' : 'warn' ?>"><?= $mRecReceived ? 'Received' : 'Not received' ?></span></span>
              <?php else: ?>
                <span>Delivery Personnel: <span class="status <?= $mDpReceived ? 'ok' : 'warn' ?>"><?= $mDpReceived ? 'Received' : 'Not received' ?></span></span>
                <span>&middot; Receptionist: <span class="status <?= $mRecReceived ? 'ok' : 'warn' ?>"><?= $mRecReceived ? 'Received' : 'Not received' ?></span></span>
                <span>&middot; Business Manager: <span class="status <?= $mMgrReceived ? 'ok' : 'warn' ?>"><?= $mMgrReceived ? 'Received' : 'Not received' ?></span></span>
              <?php endif; ?>
            </div>
          <?php endif; ?>
        </div>
      </section>

      <!-- Customer & Delivery -->
      <section class="card od-detail-card">
        <h4 class="od-section-title">Customer</h4>
        <div class="od-detail-grid">
          <div>
            <span class="caption muted">Name</span>
            <div><strong><?= e((string)($modalAlloc['customer_name'] ?? '')) ?></strong></div>
          </div>
          <?php if (!empty($modalAlloc['customer_phone'])): ?>
            <div>
              <span class="caption muted">Phone</span>
              <div class="tabular"><?= e((string)$modalAlloc['customer_phone']) ?></div>
            </div>
          <?php endif; ?>
          <?php if ($mAddress !== ''): ?>
            <div style="grid-column: 1 / -1;">
              <span class="caption muted">Address</span>
              <div><?= e($mAddress) ?></div>
            </div>
          <?php endif; ?>
        </div>
      </section>

      <!-- Order Items & Totals -->
      <section class="card od-detail-card">
        <h4 class="od-section-title">Items<?= $mItemCount > 0 ? ' (' . $mItemCount . ')' : '' ?></h4>
        <?php if (!empty($mItems)): ?>
          <div class="table-wrap" style="margin-top: 0.5rem;">
            <table class="dlv-table">
              <thead>
                <tr>
                  <th>Product</th>
                  <th class="right">Qty</th>
                  <th class="right">Price</th>
                  <th class="right">Amount</th>
                </tr>
              </thead>
              <tbody>
                <?php foreach ($mItems as $it):
                  $qty = (int)($it['quantity'] ?? 0);
                  $uPrice = (float)($it['unit_price'] ?? 0.0);
                ?>
                  <tr>
                    <td><?= e((string)($it['product_name'] ?? 'Item')) ?></td>
                    <td class="right tabular"><?= $qty ?></td>
                    <td class="right tabular">₱<?= number_format($uPrice, 2) ?></td>
                    <td class="right tabular">₱<?= number_format($qty * $uPrice, 2) ?></td>
                  </tr>
                <?php endforeach; ?>
              </tbody>
            </table>
          </div>
        <?php endif; ?>

        <div class="od-totals" style="margin-top: 0.85rem; display: grid; gap: 0.35rem;">
          <div class="row" style="justify-content: space-between;">
            <span class="muted">Remittable subtotal</span>
            <strong class="price tabular">₱<?= number_format($mSubAmt, 2) ?></strong>
          </div>
          <?php if ($mFeeAmt > 0): ?>
            <div class="row" style="justify-content: space-between;">
              <span class="caption muted">Delivery fee</span>
              <span class="caption muted tabular">₱<?= number_format($mFeeAmt, 2) ?></span>
            </div>
          <?php endif; ?>
          <div class="row" style="justify-content: space-between; padding-top: 0.35rem; border-top: 1px solid var(--border, #e5e7eb);">
            <span>Order total (<?= e($mPayMethodLabel) ?>)</span>
            <strong class="tabular">₱<?= number_format($mTotalAmt, 2) ?></strong>
          </div>
        </div>
      </section>
    </div>
  </div>
</dialog>
