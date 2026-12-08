<?php
$q = $searchQuery ?? '';
$batches = $remittanceBatches ?? [];

$batchStatusMeta = static function (string $st): array {
    return match ($st) {
        'submitted' => ['label' => 'Awaiting Handover', 'badge' => 'warn'],
        'completed' => ['label' => 'Awaiting Verification', 'badge' => 'info'],
        'verified'  => ['label' => 'Verified', 'badge' => 'ok'],
        default     => ['label' => ucfirst($st), 'badge' => 'neutral'],
    };
};

$allocStateMeta = static function (string $hs, string $vs): array {
    if ($vs === 'verified') {
        return ['label' => 'Verified', 'badge' => 'ok', 'state' => 'verified'];
    }
    if ($hs === 'completed') {
        return ['label' => 'Awaiting Verification', 'badge' => 'info', 'state' => 'awaiting_verification'];
    }
    return ['label' => 'Awaiting Handover', 'badge' => 'warn', 'state' => 'awaiting_handover'];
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
      $bStatus = (string)$batch['remittance_status'];
      $bMeta = $batchStatusMeta($bStatus);
      $batchTotal = (float)$batch['expected_total'];
      $allocations = $batch['allocations'] ?? [];
      $totalAllocs = (int)($batch['allocation_count'] ?? count($allocations));
      $completedAllocs = (int)($batch['completed_handover_count'] ?? 0);
      $isMultiOrder = count($allocations) > 1;
      $submittedTs = strtotime((string)$batch['submitted_at']);
      $submittedLabel = $submittedTs !== false
          ? date('M j, Y, g:i A', $submittedTs) . ' UTC'
          : (string)$batch['submitted_at'];

      // Determine whether any allocation has a status genuinely distinct from the card header status.
      $hasDifferingAllocStatus = false;
      $resolvedAllocs = [];
      foreach ($allocations as $alloc) {
          $stateMeta = $allocStateMeta((string)$alloc['handover_status'], (string)$alloc['verification_status']);
          if ($stateMeta['label'] !== $bMeta['label']) {
              $hasDifferingAllocStatus = true;
          }
          $resolvedAllocs[] = ['alloc' => $alloc, 'stateMeta' => $stateMeta];
      }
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
              <?php if ($totalAllocs > 1): ?>
                <span class="dlv-rmt-sep" aria-hidden="true">&middot;</span>
                <span class="tabular"><?= $completedAllocs ?> of <?= $totalAllocs ?> handed over</span>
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

        <?php if (!empty($resolvedAllocs)): ?>
          <div class="dlv-rmt-orders">
            <?php foreach ($resolvedAllocs as $item):
              $alloc = $item['alloc'];
              $stateMeta = $item['stateMeta'];
              $allocId = (int)$alloc['allocation_id'];
              $ordId = (int)$alloc['order_id'];
              $allocAmt = (float)$alloc['allocated_amount'];
              $delivFee = (float)($alloc['delivery_fee'] ?? 0.0);
              $ordTs = strtotime((string)$alloc['order_date']);
              $ordDateLabel = $ordTs !== false ? date('M j, Y', $ordTs) : (string)$alloc['order_date'];

              // Show per-order amount only when multi-order or genuinely different from card total.
              $showOrderAmount = $isMultiOrder || abs($allocAmt - $batchTotal) >= 0.005;
              // Show per-order status pill only when allocation statuses genuinely differ from card status.
              $showOrderStatus = $hasDifferingAllocStatus;

              // Handover / verification attribution (distinct from status pill).
              $attribution = '';
              if ($stateMeta['state'] === 'awaiting_verification' && !empty($alloc['completed_by_name'])) {
                  $attribution = 'Received by ' . (string)$alloc['completed_by_name'];
              } elseif ($stateMeta['state'] === 'verified') {
                  if (($alloc['verification_mode'] ?? '') === 'auto_setting') {
                      $attribution = 'Auto-verified';
                  } elseif (!empty($alloc['verified_by_name'])) {
                      $attribution = 'Verified by ' . (string)$alloc['verified_by_name'];
                  } elseif (!empty($alloc['completed_by_name'])) {
                      $attribution = 'Received by ' . (string)$alloc['completed_by_name'];
                  }
              }

              $hasTrailing = $showOrderStatus || $showOrderAmount || $delivFee > 0 || $attribution !== '';
            ?>
              <div class="dlv-rmt-order-row" id="allocation-row-<?= $allocId ?>">
                <div class="dlv-rmt-order-main">
                  <div class="dlv-rmt-order-id-line">
                    <span class="dlv-rmt-order-id tabular">#ORD-<?= $ordId ?></span>
                    <span class="dlv-rmt-order-customer"><?= e((string)$alloc['customer_name']) ?></span>
                    <span class="dlv-rmt-order-date caption muted tabular"><?= e($ordDateLabel) ?></span>
                  </div>
                  <?php if ($attribution !== '' && $showOrderAmount): ?>
                    <div class="dlv-rmt-order-sub caption muted"><?= e($attribution) ?></div>
                  <?php endif; ?>
                </div>

                <?php if ($hasTrailing): ?>
                  <div class="dlv-rmt-order-trail">
                    <?php if ($showOrderStatus): ?>
                      <span class="status <?= e($stateMeta['badge']) ?>"><?= e($stateMeta['label']) ?></span>
                    <?php endif; ?>
                    <?php if ($showOrderAmount): ?>
                      <div class="dlv-rmt-order-figures tabular">
                        <span class="dlv-rmt-order-amt price">₱<?= number_format($allocAmt, 2) ?></span>
                        <?php if ($delivFee > 0): ?>
                          <span class="caption muted">Excl. ₱<?= number_format($delivFee, 2) ?> fee</span>
                        <?php endif; ?>
                      </div>
                    <?php elseif ($attribution !== '' || $delivFee > 0): ?>
                      <div class="dlv-rmt-order-notes caption muted tabular">
                        <?php if ($attribution !== ''): ?>
                          <span><?= e($attribution) ?></span>
                        <?php endif; ?>
                        <?php if ($delivFee > 0): ?>
                          <span>Excl. ₱<?= number_format($delivFee, 2) ?> delivery fee</span>
                        <?php endif; ?>
                      </div>
                    <?php endif; ?>
                  </div>
                <?php endif; ?>
              </div>
            <?php endforeach; ?>
          </div>
        <?php endif; ?>
      </article>
    <?php endforeach; ?>
  </div>
<?php endif; ?>
