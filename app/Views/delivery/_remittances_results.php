<?php
$q = $searchQuery ?? '';
$batches = $remittanceBatches ?? [];

$batchReceiptMeta = static function (array $batch): array {
    if (!empty($batch['is_historically_closed'])) {
        return ['label' => 'Closed (Legacy)', 'badge' => 'neutral'];
    }
    $openCount = (int)($batch['manager_received_count'] ?? 0) + (int)($batch['manager_not_received_count'] ?? 0);
    $notReceivedCount = (int)($batch['manager_not_received_count'] ?? 0);
    if ($openCount > 0 && $notReceivedCount === 0) {
        return ['label' => 'Received', 'badge' => 'ok'];
    }
    return ['label' => 'Not received', 'badge' => 'warn'];
};
?>
<?php if (empty($batches)): ?>
  <section class="card rmt-empty-card">
    <p class="muted" style="margin: 0;">
      No COD remittance records found<?= $q !== '' ? ' matching "' . e($q) . '"' : '' ?>.
    </p>
  </section>
<?php else: ?>
  <div class="dlv-rmt-list">
    <?php foreach ($batches as $batch):
      $remitId = (int)$batch['remittance_id'];
      $bMeta = $batchReceiptMeta($batch);
      $batchTotal = (float)$batch['expected_total'];
      $allocations = $batch['allocations'] ?? [];
      $totalAllocs = (int)($batch['allocation_count'] ?? count($allocations));
      $mgrReceivedAllocs = (int)($batch['manager_received_count'] ?? 0);
      $isBatchHistClosed = !empty($batch['is_historically_closed']);
      $isMultiOrder = count($allocations) > 1;
      $submittedTs = strtotime((string)$batch['submitted_at']);
      $submittedLabel = $submittedTs !== false
          ? date('M j, Y, g:i A', $submittedTs) . ' UTC'
          : (string)$batch['submitted_at'];
    ?>
      <article class="card dlv-rmt-card" id="remittance-batch-<?= $remitId ?>">
        <header class="dlv-rmt-head">
          <div class="dlv-rmt-primary">
            <div class="dlv-rmt-title-row">
              <h2 class="dlv-rmt-ref tabular"><?= e((string)$batch['remittance_reference']) ?></h2>
              <span class="status <?= e($bMeta['badge']) ?>"><?= e($bMeta['label']) ?></span>
            </div>
            <div class="dlv-rmt-meta caption muted">
              <span class="dlv-rmt-courier"><?= e((string)$batch['courier_name']) ?></span>
              <span class="dlv-rmt-sep" aria-hidden="true">&middot;</span>
              <span class="tabular"><?= e($submittedLabel) ?></span>
              <?php if (!$isBatchHistClosed && $totalAllocs > 1): ?>
                <span class="dlv-rmt-sep" aria-hidden="true">&middot;</span>
                <span class="tabular"><?= $mgrReceivedAllocs ?> of <?= $totalAllocs ?> received</span>
              <?php endif; ?>
            </div>
            <?php if (!empty($batch['notes'])): ?>
              <p class="caption muted dlv-rmt-notes"><?= e((string)$batch['notes']) ?></p>
            <?php endif; ?>
          </div>

          <div class="dlv-rmt-amount-block">
            <strong class="dlv-rmt-amount price tabular">₱<?= number_format($batchTotal, 2) ?></strong>
            <span class="dlv-rmt-amount-label caption muted">Remittable subtotal</span>
          </div>
        </header>

        <?php if (!empty($allocations)): ?>
          <div class="dlv-rmt-orders">
            <?php foreach ($allocations as $alloc):
              $allocId = (int)$alloc['allocation_id'];
              $ordId = (int)$alloc['order_id'];
              $allocAmt = (float)$alloc['allocated_amount'];
              $delivFee = (float)($alloc['delivery_fee'] ?? 0.0);
              $ordTs = strtotime((string)$alloc['order_date']);
              $ordDateLabel = $ordTs !== false ? date('M j, Y', $ordTs) : (string)$alloc['order_date'];
              $isHistClosed = !empty($alloc['is_historically_closed']);
              $recReceived = !empty($alloc['receptionist_received']);
              $mgrReceived = !empty($alloc['manager_received']);

              // Show per-order amount only when multi-order or genuinely different from card total.
              $showOrderAmount = $isMultiOrder || abs($allocAmt - $batchTotal) >= 0.005;
            ?>
              <div class="dlv-rmt-order-row" id="allocation-row-<?= $allocId ?>">
                <div class="dlv-rmt-order-main">
                  <div class="dlv-rmt-order-id-line">
                    <span class="dlv-rmt-order-id tabular">#ORD-<?= $ordId ?></span>
                    <span class="dlv-rmt-order-customer"><?= e((string)$alloc['customer_name']) ?></span>
                    <span class="dlv-rmt-order-date caption muted tabular"><?= e($ordDateLabel) ?></span>
                  </div>
                </div>

                <div class="dlv-rmt-order-trail">
                  <?php if ($isHistClosed): ?>
                    <span class="status neutral">Closed (Legacy)</span>
                  <?php else: ?>
                    <span class="caption muted">Receptionist:</span>
                    <span class="status <?= $recReceived ? 'ok' : 'warn' ?>"><?= $recReceived ? 'Received' : 'Not received' ?></span>
                    <span class="caption muted">Business Manager:</span>
                    <span class="status <?= $mgrReceived ? 'ok' : 'warn' ?>"><?= $mgrReceived ? 'Received' : 'Not received' ?></span>
                  <?php endif; ?>

                  <?php if ($showOrderAmount): ?>
                    <div class="dlv-rmt-order-figures tabular">
                      <span class="dlv-rmt-order-amt price">₱<?= number_format($allocAmt, 2) ?></span>
                      <?php if ($delivFee > 0): ?>
                        <span class="caption muted">Excl. ₱<?= number_format($delivFee, 2) ?> fee</span>
                      <?php endif; ?>
                    </div>
                  <?php elseif ($delivFee > 0): ?>
                    <div class="dlv-rmt-order-notes caption muted tabular">
                      <span>Excl. ₱<?= number_format($delivFee, 2) ?> delivery fee</span>
                    </div>
                  <?php endif; ?>
                </div>
              </div>
            <?php endforeach; ?>
          </div>
        <?php endif; ?>
      </article>
    <?php endforeach; ?>
  </div>
<?php endif; ?>
