<?php
$q = $searchQuery ?? '';
$readOnlyMode = !empty($readOnlyMode);
$isReceptionist = !$readOnlyMode && !empty($isReceptionist);
$empId = (int)($empId ?? 0);
$actorUserId = (int)($actorUserId ?? 0);
$batches = $remittanceBatches ?? [];
$emptyRemittancesLabel = $emptyRemittancesLabel ?? 'No courier COD remittance records found';

$batchReceiptMeta = static function (array $batch): array {
    if (!empty($batch['is_historically_closed'])) {
        return ['label' => 'Closed (Legacy)', 'badge' => 'neutral'];
    }
    $openCount = (int)($batch['receptionist_received_count'] ?? 0) + (int)($batch['receptionist_not_received_count'] ?? 0);
    $notReceivedCount = (int)($batch['receptionist_not_received_count'] ?? 0);
    if ($openCount > 0 && $notReceivedCount === 0) {
        return ['label' => 'Received', 'badge' => 'ok'];
    }
    return ['label' => 'Not received', 'badge' => 'warn'];
};

$allocReceiptMeta = static function (array $alloc): array {
    if (!empty($alloc['is_historically_closed'])) {
        return ['label' => 'Closed (Legacy)', 'badge' => 'neutral', 'state' => 'legacy_closed'];
    }
    if (!empty($alloc['receptionist_received'])) {
        return ['label' => 'Received', 'badge' => 'ok', 'state' => 'received'];
    }
    return ['label' => 'Not received', 'badge' => 'warn', 'state' => 'not_received'];
};
?>
<?php if (empty($batches)): ?>
  <section class="card rmt-empty-card">
    <p class="muted" style="margin: 0;">
      <?= e($emptyRemittancesLabel) ?><?= $q !== '' ? ' matching "' . e($q) . '"' : '' ?>.
    </p>
  </section>
<?php else: ?>
  <div class="rmt-batch-list">
    <?php foreach ($batches as $batch):
      $remitId = (int)$batch['remittance_id'];
      $bMeta = $batchReceiptMeta($batch);
      $courierEmpId = (int)$batch['courier_employee_id'];
      $courierUserId = (int)($batch['courier_user_account_id'] ?? 0);
      $allocations = $batch['allocations'] ?? [];
      $totalAllocs = (int)($batch['allocation_count'] ?? count($allocations));
      $receivedAllocs = (int)($batch['receptionist_received_count'] ?? 0);
      $isBatchHistClosed = !empty($batch['is_historically_closed']);
      $submittedTs = strtotime((string)$batch['submitted_at']);
      $submittedLabel = $submittedTs !== false ? date('M j, Y · g:i A', $submittedTs) . ' UTC' : (string)$batch['submitted_at'];
    ?>
      <section class="card rmt-batch-card" id="remittance-batch-<?= $remitId ?>">
        <header class="rmt-batch-head">
          <div class="rmt-batch-identity">
            <div class="rmt-batch-title-row">
              <h2 class="rmt-batch-ref tabular"><?= e((string)$batch['remittance_reference']) ?></h2>
              <span class="status <?= e($bMeta['badge']) ?>"><?= e($bMeta['label']) ?></span>
            </div>
            <div class="rmt-batch-meta caption muted">
              <span>Courier: <strong><?= e((string)$batch['courier_name']) ?></strong></span>
              <span aria-hidden="true">&middot;</span>
              <span class="tabular"><?= e($submittedLabel) ?></span>
              <?php if (!$isBatchHistClosed && $totalAllocs > 1): ?>
                <span aria-hidden="true">&middot;</span>
                <span class="tabular"><?= $receivedAllocs ?> of <?= $totalAllocs ?> received</span>
              <?php endif; ?>
            </div>
            <?php if (!empty($batch['notes'])): ?>
              <p class="caption muted rmt-batch-notes"><?= e((string)$batch['notes']) ?></p>
            <?php endif; ?>
          </div>

          <div class="rmt-batch-total">
            <span class="rmt-total-label caption muted">Remittable subtotal</span>
            <strong class="rmt-total-amount price tabular">₱<?= number_format((float)$batch['expected_total'], 2) ?></strong>
          </div>
        </header>

        <div class="table-wrap rmt-table-wrap">
          <table class="rmt-table">
            <thead>
              <tr>
                <th>Order</th>
                <th>Customer</th>
                <th class="right">Subtotal</th>
                <th>Receipt Status</th>
                <?php if (!$readOnlyMode): ?>
                  <th class="right">Action</th>
                <?php endif; ?>
              </tr>
            </thead>
            <tbody>
              <?php foreach ($allocations as $alloc):
                $allocId = (int)$alloc['allocation_id'];
                $ordId = (int)$alloc['order_id'];
                $stateMeta = $allocReceiptMeta($alloc);
                $allocAmt = (float)$alloc['allocated_amount'];
                $delivFee = (float)($alloc['delivery_fee'] ?? 0.0);
                $ordTs = strtotime((string)$alloc['order_date']);
                $ordDateLabel = $ordTs !== false ? date('M j, Y', $ordTs) : (string)$alloc['order_date'];
                $sourceEmpIds = array_filter([
                    $courierEmpId,
                    (int)($alloc['collected_by_employee_id'] ?? 0),
                    (int)($alloc['delivery_employee_id'] ?? 0),
                ], static fn(int $id): bool => $id > 0);
                $sourceUserIds = array_filter([
                    $courierUserId,
                    (int)($alloc['collected_by_user_account_id'] ?? 0),
                    (int)($alloc['delivery_user_account_id'] ?? 0),
                ], static fn(int $id): bool => $id > 0);
                $isSelfReceiptBlocked = $isReceptionist && (
                    ($empId > 0 && in_array($empId, $sourceEmpIds, true))
                    || ($actorUserId > 0 && in_array($actorUserId, $sourceUserIds, true))
                );
              ?>
                <tr id="allocation-row-<?= $allocId ?>">
                  <td class="tabular dlv-order-id">
                    <div class="dlv-cell-primary">#ORD-<?= $ordId ?></div>
                    <div class="caption muted"><?= e($ordDateLabel) ?></div>
                  </td>
                  <td>
                    <div class="dlv-cell-primary"><?= e((string)$alloc['customer_name']) ?></div>
                  </td>
                  <td class="right tabular">
                    <div class="rmt-alloc-amt price">₱<?= number_format($allocAmt, 2) ?></div>
                    <?php if ($delivFee > 0): ?>
                      <div class="caption muted">Excl. ₱<?= number_format($delivFee, 2) ?> fee</div>
                    <?php endif; ?>
                  </td>
                  <td>
                    <div class="dlv-status-cell">
                      <span class="status <?= e($stateMeta['badge']) ?>"><?= e($stateMeta['label']) ?></span>
                    </div>
                  </td>
                  <?php if (!$readOnlyMode): ?>
                    <td class="right">
                      <?php if ($stateMeta['state'] === 'not_received'): ?>
                        <?php if (!empty($alloc['manager_received']) || !empty($alloc['is_legacy_completed_pending'])): ?>
                          <span class="caption muted">&mdash;</span>
                        <?php elseif (!$isReceptionist): ?>
                          <span class="caption muted">Read-only</span>
                        <?php elseif ($isSelfReceiptBlocked): ?>
                          <span class="caption muted" title="You cannot acknowledge receipt for your own submitted remittance">Self-receipt blocked</span>
                        <?php else: ?>
                          <form method="post"
                                action="/petstore/receptionist/remittances/allocations/<?= $allocId ?>/receive"
                                data-async-mutate
                                data-async-target="receptionist-remittances-results"
                                data-async-pending="Saving..."
                                style="margin: 0; display: inline-block;">
                            <?= \App\Core\CSRF::field() ?>
                            <button type="submit" class="btn primary btn-sm">Received</button>
                          </form>
                        <?php endif; ?>
                      <?php elseif ($stateMeta['state'] === 'legacy_closed'): ?>
                        <span class="caption muted">Read-only</span>
                      <?php else: ?>
                        <span class="caption muted">&mdash;</span>
                      <?php endif; ?>
                    </td>
                  <?php endif; ?>
                </tr>
              <?php endforeach; ?>
            </tbody>
          </table>
        </div>
      </section>
    <?php endforeach; ?>
  </div>
<?php endif; ?>
