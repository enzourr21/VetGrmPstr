<?php
$q = $searchQuery ?? '';
$readOnlyMode = !empty($readOnlyMode);
$isReceptionist = !$readOnlyMode && !empty($isReceptionist);
$empId = (int)($empId ?? 0);
$batches = $remittanceBatches ?? [];
$emptyRemittancesLabel = $emptyRemittancesLabel ?? 'No courier COD remittance records found';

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
      <?= e($emptyRemittancesLabel) ?><?= $q !== '' ? ' matching "' . e($q) . '"' : '' ?>.
    </p>
  </section>
<?php else: ?>
  <div class="rmt-batch-list">
    <?php foreach ($batches as $batch):
      $remitId = (int)$batch['remittance_id'];
      $bStatus = (string)$batch['remittance_status'];
      $bMeta = $batchStatusMeta($bStatus);
      $courierEmpId = (int)$batch['courier_employee_id'];
      $isOwnCourierBatch = $isReceptionist && empty($isSuper) && $empId > 0 && $courierEmpId === $empId;
      $allocations = $batch['allocations'] ?? [];
      $totalAllocs = (int)($batch['allocation_count'] ?? count($allocations));
      $completedAllocs = (int)($batch['completed_handover_count'] ?? 0);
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
              <?php if ($totalAllocs > 1): ?>
                <span aria-hidden="true">&middot;</span>
                <span class="tabular"><?= $completedAllocs ?> of <?= $totalAllocs ?> handed over</span>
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
                <th>Status</th>
                <?php if (!$readOnlyMode): ?>
                  <th class="right">Action</th>
                <?php endif; ?>
              </tr>
            </thead>
            <tbody>
              <?php foreach ($allocations as $alloc):
                $allocId = (int)$alloc['allocation_id'];
                $ordId = (int)$alloc['order_id'];
                $hStatus = (string)$alloc['handover_status'];
                $vStatus = (string)$alloc['verification_status'];
                $stateMeta = $allocStateMeta($hStatus, $vStatus);
                $allocAmt = (float)$alloc['allocated_amount'];
                $delivFee = (float)($alloc['delivery_fee'] ?? 0.0);
                $ordTs = strtotime((string)$alloc['order_date']);
                $ordDateLabel = $ordTs !== false ? date('M j, Y', $ordTs) : (string)$alloc['order_date'];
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
                      <?php if ($stateMeta['state'] === 'awaiting_verification' && !empty($alloc['completed_by_name'])): ?>
                        <div class="caption muted">Received by <?= e((string)$alloc['completed_by_name']) ?></div>
                      <?php elseif ($stateMeta['state'] === 'verified'): ?>
                        <div class="caption muted">
                          <?php if (($alloc['verification_mode'] ?? '') === 'auto_setting'): ?>
                            Auto-verified
                          <?php elseif (!empty($alloc['verified_by_name'])): ?>
                            Verified by <?= e((string)$alloc['verified_by_name']) ?>
                          <?php elseif (!empty($alloc['completed_by_name'])): ?>
                            Received by <?= e((string)$alloc['completed_by_name']) ?>
                          <?php endif; ?>
                        </div>
                      <?php endif; ?>
                    </div>
                  </td>
                  <?php if (!$readOnlyMode): ?>
                    <td class="right">
                      <?php if ($stateMeta['state'] === 'awaiting_handover'): ?>
                        <?php if (!$isReceptionist): ?>
                          <span class="caption muted">Read-only</span>
                        <?php elseif ($isOwnCourierBatch): ?>
                          <span class="caption muted" title="Assigned courier cannot complete own handover">Self-handover blocked</span>
                        <?php else: ?>
                          <form method="post"
                                action="/petstore/receptionist/remittances/allocations/<?= $allocId ?>/complete"
                                data-async-mutate
                                data-async-target="receptionist-remittances-results"
                                data-async-pending="Completing..."
                                style="margin: 0; display: inline-block;">
                            <?= \App\Core\CSRF::field() ?>
                            <button type="submit" class="btn primary btn-sm">Complete Handover</button>
                          </form>
                        <?php endif; ?>
                      <?php elseif ($stateMeta['state'] === 'awaiting_verification'): ?>
                        <span class="caption muted">Pending manager verification</span>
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
